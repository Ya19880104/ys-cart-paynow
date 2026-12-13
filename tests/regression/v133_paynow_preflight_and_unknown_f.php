<?php
/**
 * PayNow 1.1.19：送出前就失敗的不再鎖單；Status F 帶其他編號或「重複」類原因時判結果未知；訂單紀錄與失敗摘要補強。
 *
 * 核心 3.0.2.1（07531de0）YSShippingHandler 的 legacy 建單：
 * - 第 1143～1164 行：requester 有 preflight() 時，在記下「已送出」之前呼叫；丟任何例外都放開這次授權，
 *   回 rejected_before_send／not_sent，店家可以直接再建。下面 core_legacy() 照這段模擬。
 * - 第 1393～1430 行：create_order() 回 outcome＝provider_failed 才記為終局失敗並放開鎖；沒帶 outcome 一律結果未知、鎖單。
 * 所以：本機就能確定送不出去的情況在 preflight() 丟例外；preflight 之後才變卦、create_order() 自己又擋下時，
 * 什麼都沒送出，回 provider_failed（不自動重試）。
 * 離線執行，所有值都是合成值。用法：php tests/regression/v133_paynow_preflight_and_unknown_f.php [外掛根目錄]
 */
declare(strict_types=1);

namespace YangSheep\YSCartPaynow\Shipping\Paynow {
	class YSPaynowShipping {
		public string $account = 'synthetic-merchant-77';
		public string $api = 'SyntheticApi!23';
		public string $service = '01';
		public string $type = 'cvs';
		/** 依序回傳的 API 網址；用完後一直回最後一個。 */
		public array $bases = [ 'https://testlogistic.paynow.com.tw' ];
		public int $base_reads = 0;
		public function get_id(): string { return 'ys_ec_paynow_ship_711'; }
		public function get_service_code(): string { return $this->service; }
		public function get_type(): string { return $this->type; }
		public function get_user_account(): string { return $this->account; }
		public function get_apicode(): string { return $this->api; }
		public function get_api_base_url(): string { $i = min( $this->base_reads++, count( $this->bases ) - 1 ); return $this->bases[ $i ]; }
	}
}
namespace YangSheep\Ecommerce\Models { class YSOrder { public static array $orders = []; public static function find( int $id ): ?object { return isset( self::$orders[ $id ] ) ? (object) self::$orders[ $id ] : null; } } }
namespace YangSheep\Ecommerce {
	class YSEcommerce {
		public static array $settings = [];
		public static function get_instance() { return new self(); }
		public function get_setting( $k, $d = '' ) { return self::$settings[ $k ] ?? $d; }
	}
}
namespace YangSheep\Ecommerce\Admin {
	class YSOrderAdmin {
		public static array $events = [];
		public static function log_order_event( int $id, string $action, array $data = [] ): void { self::$events[] = [ $id, $action, $data ]; }
	}
}
namespace YangSheep\Ecommerce\Utils {
	class YSLogger { public static array $events = []; public static function __callStatic( $n, $a ) { self::$events[] = [ $n, $a ]; } }
}
namespace {
	define( 'ABSPATH', __DIR__ . '/' );
	define( 'YS_ECOMMERCE_TABLE_PREFIX', 'ys_ec_' );
	class WP_Error { public function __construct( public string $code = '', public string $message = '' ) {} public function get_error_message() { return $this->message; } public function get_error_code() { return $this->code; } }
	$GLOBALS['calls'] = []; $GLOBALS['response'] = null; $GLOBALS['param_filter'] = null; $GLOBALS['json_fails'] = false;
	function __( $s, $d = '' ) { return $s; }
	function sanitize_text_field( $v ) { return trim( strip_tags( (string) $v ) ); }
	function apply_filters( $k, $v, ...$args ) { return ( 'ys_ec_paynow_shipping_create_params' === $k && $GLOBALS['param_filter'] instanceof \Closure ) ? ( $GLOBALS['param_filter'] )( $v ) : $v; }
	function wp_json_encode( $v, $f = 0 ) { return $GLOBALS['json_fails'] ? false : json_encode( $v, $f ); }
	function is_wp_error( $v ) { return $v instanceof WP_Error; }
	function wp_remote_request( $url, $args ) { $GLOBALS['calls'][] = [ $url, $args ]; $r = $GLOBALS['response']; return $r instanceof \Closure ? $r( $args ) : $r; }
	function wp_remote_retrieve_body( $r ) { return $r['body'] ?? ''; }
	function wp_remote_retrieve_response_code( $r ) { return $r['response']['code'] ?? 0; }
	function wp_remote_retrieve_header( $r, $k ) { return $r['headers'][ strtolower( $k ) ] ?? ''; }

	$root = isset( $argv[1] ) ? rtrim( $argv[1], '/\\' ) : dirname( __DIR__, 2 );
	spl_autoload_register( function ( $class ) use ( $root ) {
		$prefix = 'YangSheep\\YSCartPaynow\\';
		if ( str_starts_with( $class, $prefix ) ) { $f = $root . '/src/' . str_replace( '\\', '/', substr( $class, strlen( $prefix ) ) ) . '.php'; if ( is_file( $f ) ) { require $f; } }
	} );
	use YangSheep\Ecommerce\Admin\YSOrderAdmin as A;
	use YangSheep\Ecommerce\Utils\YSLogger as L;
	use YangSheep\Ecommerce\YSEcommerce as E;
	use YangSheep\YSCartPaynow\Shipping\Paynow\YSPaynowShipping as S;
	use YangSheep\YSCartPaynow\Shipping\Paynow\YSPaynowShippingRequester as R;

	$pass = 0; $fail = 0;
	function check( string $name, bool $ok ): void { global $pass, $fail; echo ( $ok ? 'PASS ' : 'FAIL ' ) . $name . "\n"; $ok ? ++$pass : ++$fail; }

	const ORDER_NO = 'YSLABCDEF0123456789A';
	const PROVIDER_FAILED = 'provider_failed';
	const MSG_SENDER = '請先在 PayNow 物流設定填寫寄件人電子郵件。';
	const MSG_INCOMPLETE = '物流建單資料或商店設定不完整。';
	const MSG_SETTINGS = 'PayNow 商店設定不完整。';
	const MSG_DESCRIPTION = '物流商品描述無法編碼。';
	const MSG_FILTER = '物流建單識別或金額已變更，未送出。';
	const MSG_ENCRYPT = '物流請求加密失敗。';
	const HINT = '請到 PayNow 後台核對';

	function reset_world(): void {
		$GLOBALS['calls'] = []; $GLOBALS['response'] = resp( [ 'Status' => 'S', 'LogisticNumber' => 'LN42', 'orderno' => ORDER_NO ] );
		$GLOBALS['param_filter'] = null; $GLOBALS['json_fails'] = false; A::$events = []; L::$events = [];
		E::$settings = [ 'shipping_paynow_sender_email' => 'sender@example.invalid', 'shop_email' => 'shop@example.invalid' ];
		\YangSheep\Ecommerce\Models\YSOrder::$orders = [];
	}
	function resp( $body, int $code = 200 ): array { return [ 'body' => is_string( $body ) ? $body : json_encode( $body, JSON_UNESCAPED_UNICODE ), 'response' => [ 'code' => $code ], 'headers' => [ 'content-type' => 'application/json; charset=utf-8' ] ]; }
	/** 照 PayNow 正式站實際回過的 F 回覆欄位（13 個欄位名），其餘值空白。 */
	function real_f( array $override = [] ): array {
		return array_replace( [ 'Status' => 'F', 'LogisticNumber' => '', 'LogisticService' => '', 'LogisticServiceID' => '', 'paymentno' => '', 'validationno' => '', 'ReturnMsg' => '', 'orderno' => ORDER_NO, 'ShipmentNo' => '', 'ErrorMsg' => '會員額度不足', 'ErrorCode' => '', 'SenderPostName' => '', 'SenderAddr' => '' ], $override );
	}
	function input( array $override = [] ): array {
		return array_replace( [ 'order_id' => 6, 'merchant_trade_no' => ORDER_NO, 'product_amount' => 360, 'product_name' => '合成商品',
			'sender_name' => '合成寄件人', 'sender_phone' => '0987654321', 'sender_address' => '合成地址', 'sender_zipcode' => '100',
			'receiver_name' => '合成收件人', 'receiver_phone' => '0912345678', 'receiver_email' => 'buyer@example.invalid', 'receiver_store_id' => 'S001',
			'payment_method' => 'ys_ec_cod', 'collection_mode' => 'collect' ], $override );
	}
	/** 跑一次 preflight：回傳丟出的例外（沒丟就是 null）。 */
	function preflight_of( R $r, array $data ): ?\Throwable { try { $r->preflight( $data ); return null; } catch ( \Throwable $e ) { return $e; } }
	/** 核心 legacy 建單（07531de0 第 1143～1164、1393～1430 行）的結果分類。 */
	function core_legacy( R $r, array $data ): array {
		if ( method_exists( $r, 'preflight' ) ) {
			try { $r->preflight( $data ); } catch ( \Throwable $e ) {
				return [ 'outcome' => 'rejected_before_send', 'provider_effect' => 'not_sent', 'lock_released' => true, 'message' => $e->getMessage() ];
			}
		}
		$result = $r->create_order( $data );
		if ( ! empty( $result['success'] ) ) { return [ 'outcome' => 'created', 'provider_effect' => 'created', 'lock_released' => true, 'message' => '' ]; }
		$failed = PROVIDER_FAILED === ( $result['outcome'] ?? '' );
		return [ 'outcome' => $failed ? 'terminal_failed' : 'indeterminate', 'provider_effect' => $failed ? 'not_created' : 'unknown', 'lock_released' => $failed, 'message' => (string) ( $result['message'] ?? '' ) ];
	}
	/** 送出前擋下：回 provider_failed、不自動重試；不寫訂單紀錄，也不寫 PayNow 回應摘要。 */
	function not_sent( array $r, string $message ): bool { return $r === [ 'success' => false, 'outcome' => PROVIDER_FAILED, 'automatic_retry_allowed' => false, 'message' => $message ] && [] === A::$events && [] === L::$events; }
	function indeterminate( array $r ): bool { return false === ( $r['success'] ?? null ) && ! array_key_exists( 'outcome', $r ); }
	function definite( array $r ): bool { return false === ( $r['success'] ?? null ) && PROVIDER_FAILED === ( $r['outcome'] ?? null ) && false === ( $r['automatic_retry_allowed'] ?? null ); }
	function create( array $data, ?S $s = null ): array { $r = ( new R( $s ?? new S() ) )->create_order( $data ); return [ $r, count( $GLOBALS['calls'] ) ]; }
	function log_ctx(): array { $last = end( L::$events ); return is_array( $last ) && is_array( $last[1][2] ?? null ) ? $last[1][2] : []; }

	// ── 1. preflight() 存在、公開，核心才會呼叫 ──
	reset_world();
	$m = method_exists( R::class, 'preflight' ) ? new \ReflectionMethod( R::class, 'preflight' ) : null;
	check( 'requester exposes a public preflight(array) the core can call', null !== $m && $m->isPublic() && ! $m->isStatic() && 1 === $m->getNumberOfRequiredParameters() );

	// ── 2. 資料齊全：preflight 不丟、不送出、不寫紀錄 ──
	reset_world();
	$e = preflight_of( new R( new S() ), input() );
	check( 'complete data: preflight passes without sending or writing anything', null === $e && 0 === count( $GLOBALS['calls'] ) && [] === A::$events && [] === L::$events );
	reset_world();
	$e = preflight_of( new R( new S() ), input( [ 'receiver_email' => '' ] ) );
	check( 'order without customer email: preflight rejects locally with the actionable customer-email message', $e instanceof \RuntimeException && '這張訂單沒有收件人 Email，PayNow 要求必填。請在訂單補上顧客 Email，再建立物流單' === $e->getMessage() && 0 === count( $GLOBALS['calls'] ) && [] === A::$events && [] === L::$events );

	// ── 3. 送出前就能確定送不出去：preflight 丟例外，訊息是固定字串 ──
	$cases = [
		'sender and shop email both empty' => [ MSG_SENDER, static function ( S $s ) { E::$settings = [ 'shipping_paynow_sender_email' => '', 'shop_email' => '' ]; }, [] ],
		'member account empty' => [ MSG_INCOMPLETE, static function ( S $s ) { $s->account = ''; }, [] ],
		'API password empty' => [ MSG_INCOMPLETE, static function ( S $s ) { $s->api = ''; }, [] ],
		'merchant order number empty' => [ MSG_INCOMPLETE, null, [ 'merchant_trade_no' => '' ] ],
		'amount not numeric' => [ MSG_INCOMPLETE, null, [ 'product_amount' => 'abc' ] ],
		'amount negative' => [ MSG_INCOMPLETE, null, [ 'product_amount' => -1 ] ],
		'unsupported service code' => [ MSG_INCOMPLETE, static function ( S $s ) { $s->service = '99'; }, [] ],
		'API host not PayNow' => [ MSG_SETTINGS, static function ( S $s ) { $s->bases = [ 'https://not-paynow.example.invalid' ]; }, [] ],
		'description cannot be encoded' => [ MSG_DESCRIPTION, null, [ 'product_name' => "\xff\xfe合成" ] ],
	];
	foreach ( $cases as $label => [ $message, $setup, $override ] ) {
		reset_world(); $s = new S(); if ( $setup ) { $setup( $s ); }
		$e = preflight_of( new R( $s ), input( $override ) );
		check( 'preflight rejects before sending: ' . $label, $e instanceof \Throwable && $message === $e->getMessage() && 0 === count( $GLOBALS['calls'] ) && [] === A::$events && [] === L::$events );
		reset_world(); $s = new S(); if ( $setup ) { $setup( $s ); }
		$core = core_legacy( new R( $s ), input( $override ) );
		check( 'core records it as not sent and releases the lock: ' . $label, 'rejected_before_send' === $core['outcome'] && 'not_sent' === $core['provider_effect'] && true === $core['lock_released'] && $message === $core['message'] && 0 === count( $GLOBALS['calls'] ) );
	}
	reset_world(); $s = new S(); $s->api = 'SyntheticApi!23'; $s->bases = [ 'https://not-paynow.example.invalid' ];
	$e = preflight_of( new R( $s ), input() );
	check( 'preflight message carries no account or API password', $e instanceof \Throwable && ! str_contains( $e->getMessage(), 'synthetic-merchant-77' ) && ! str_contains( $e->getMessage(), 'SyntheticApi!23' ) );

	// ── 4. 店家補好資料後可以直接重建 ──
	reset_world(); E::$settings = [ 'shipping_paynow_sender_email' => '', 'shop_email' => '' ];
	$first = core_legacy( new R( new S() ), input() );
	E::$settings['shipping_paynow_sender_email'] = 'sender@example.invalid';
	$second = core_legacy( new R( new S() ), input() );
	check( 'missing sender email: first try is not sent, second try after the fix is sent once and created', 'rejected_before_send' === $first['outcome'] && 'created' === $second['outcome'] && 1 === count( $GLOBALS['calls'] ) );

	// ── 5. 沒經過 preflight、create_order 自己在送出前擋下：回 provider_failed（不自動重試），不是結果未知 ──
	reset_world(); E::$settings = [ 'shipping_paynow_sender_email' => '', 'shop_email' => '' ];
	[ $r, $n ] = create( input() );
	check( 'create_order without preflight: missing sender email is not sent and not locked', not_sent( $r, MSG_SENDER ) && 0 === $n );
	reset_world(); $s = new S(); $s->account = '';
	[ $r, $n ] = create( input(), $s );
	check( 'create_order without preflight: incomplete settings are not sent and not locked', not_sent( $r, MSG_INCOMPLETE ) && 0 === $n );
	reset_world();
	[ $r, $n ] = create( input( [ 'product_name' => "\xff合成" ] ) );
	check( 'create_order without preflight: description encoding failure is not sent and not locked', not_sent( $r, MSG_DESCRIPTION ) && 0 === $n );
	reset_world(); $GLOBALS['param_filter'] = static function ( array $p ): array { $p['OrderNo'] = 'YSLOTHER000000000000'; return $p; };
	[ $r, $n ] = create( input() );
	check( 'create_order: a filter that changes the order number stops before sending and is not locked', not_sent( $r, MSG_FILTER ) && 0 === $n );
	reset_world(); $GLOBALS['param_filter'] = static fn( $p ) => 'not-an-array';
	[ $r, $n ] = create( input() );
	check( 'create_order: a filter that breaks the params stops before sending and is not locked', not_sent( $r, MSG_FILTER ) && 0 === $n );
	reset_world(); $GLOBALS['json_fails'] = true;
	[ $r, $n ] = create( input() );
	check( 'create_order: encryption failure stops before sending and is not locked', not_sent( $r, MSG_ENCRYPT ) && 0 === $n );
	// preflight 時 API 網址還是 PayNow，之後才變：create_order() 自己的檢查（第 2 次讀）或 request()（第 3 次讀）擋下，都沒送出，也回 provider_failed。
	foreach ( [ 'create_order check' => 1, 'request() check' => 2 ] as $label => $valid_reads ) {
		reset_world(); $s = new S(); $s->bases = array_merge( array_fill( 0, $valid_reads, 'https://testlogistic.paynow.com.tw' ), [ 'https://not-paynow.example.invalid' ] );
		$core = core_legacy( new R( $s ), input() );
		check( 'settings changed after preflight (' . $label . '): not sent and the attempt is released', 'terminal_failed' === $core['outcome'] && true === $core['lock_released'] && MSG_SETTINGS === $core['message'] && 0 === count( $GLOBALS['calls'] ) && [] === L::$events && [] === A::$events && $s->base_reads === $valid_reads + 1 );
	}

	// 送出之後才失敗的照舊是結果未知（對照組）。
	// 迴圈變數不能叫 $response：全域範圍的 $response 就是 $GLOBALS['response']，會被 reset_world() 蓋掉。
	foreach ( [ 'transport error' => new WP_Error( 'http_request_failed', 'cURL error 28' ), 'HTTP 503' => resp( real_f(), 503 ), 'non-JSON' => resp( 'oops' ) ] as $label => $reply ) {
		reset_world(); $GLOBALS['response'] = $reply;
		[ $r, $n ] = create( input() );
		check( 'sent then failed stays indeterminate: ' . $label, indeterminate( $r ) && 1 === $n );
	}

	// ── 6. F 回覆帶了物流單號以外的編號：可能已配號，判結果未知 ──
	reset_world(); $GLOBALS['response'] = resp( real_f() );
	[ $r ] = create( input() );
	check( 'real F shape with every number empty is still a definite rejection', definite( $r ) && 'PayNow 回覆：會員額度不足' === ( $r['message'] ?? null ) );
	$numbers = [
		'paymentno' => [ 'paymentno' => 'P0001' ], 'validationno' => [ 'validationno' => 'V0001' ], 'ShipmentNo' => [ 'ShipmentNo' => 'SN0001' ],
		'uppercase PAYMENTNO' => [ 'PAYMENTNO' => 'P0001' ], 'mixed-case ValidationNo' => [ 'ValidationNo' => 'V0001' ], 'lowercase shipmentno' => [ 'shipmentno' => 'SN0001' ],
		'paymentno "0"' => [ 'paymentno' => '0' ], 'numeric validationno' => [ 'validationno' => 0 ], 'boolean ShipmentNo' => [ 'ShipmentNo' => false ], 'array paymentno' => [ 'paymentno' => [ 'P1' ] ],
	];
	foreach ( $numbers as $label => $override ) {
		reset_world(); $GLOBALS['response'] = resp( array_replace( real_f(), $override ) );
		[ $r, $n ] = create( input() );
		// 1.1.20：訊息只寫事實（回覆帶有哪個編號），不再叫店家到 PayNow 後台核對。
		check( 'F with ' . $label . ' stays indeterminate', indeterminate( $r ) && 1 === $n && str_contains( (string) ( $r['message'] ?? '' ), '回覆帶有' ) && ! str_contains( (string) ( $r['message'] ?? '' ), 'PayNow 後台' ) );
	}
	foreach ( [ 'null' => null, 'blank' => '   ' ] as $label => $value ) {
		reset_world(); $GLOBALS['response'] = resp( real_f( [ 'paymentno' => $value, 'validationno' => $value, 'ShipmentNo' => $value ] ) );
		[ $r ] = create( input() );
		check( 'F with ' . $label . ' paymentno, validationno and ShipmentNo is still definite', definite( $r ) );
	}

	// ── 7. 原因是「訂單編號重複」這類：PayNow 那邊可能已有同編號的單，判結果未知 ──
	$duplicates = [ '訂單編號重複', '訂單編號重覆，請確認', '此訂單編號已存在', '物流單已建立', 'Duplicate OrderNo', 'OrderNo already used' ];
	foreach ( $duplicates as $message ) {
		reset_world(); $GLOBALS['response'] = resp( real_f( [ 'ErrorMsg' => $message ] ) );
		[ $r, $n ] = create( input() );
		check( 'F reason "' . $message . '" stays indeterminate', indeterminate( $r ) && 1 === $n );
	}
	reset_world(); $GLOBALS['response'] = resp( real_f( [ 'ReturnMsg' => '訂單編號重複' ] ) );
	[ $r ] = create( input() );
	check( 'F whose ReturnMsg says the order number is duplicated stays indeterminate', indeterminate( $r ) );
	foreach ( [ '會員額度不足', '請帶入寄件人電子郵件', '門市不存在' ] as $message ) {
		reset_world(); $GLOBALS['response'] = resp( real_f( [ 'ErrorMsg' => $message ] ) );
		[ $r ] = create( input() );
		check( 'F reason "' . $message . '" is still a definite rejection', definite( $r ) );
	}

	// ── 8. 訂單紀錄：結果未知的 F 只寫 PayNow 回覆的事實（1.1.20 起不再寫「請到 PayNow 後台核對」），明確拒絕照舊 ──
	reset_world(); $GLOBALS['response'] = resp( real_f( [ 'paymentno' => 'P0001' ] ) );
	create( input() );
	$note = (string) ( A::$events[0][2]['message'] ?? '' );
	check( 'indeterminate F: one order note with the reason and the number PayNow returned, no check hint', 1 === count( A::$events ) && 6 === A::$events[0][0] && 'shipping_failed' === A::$events[0][1] && '建立物流單時 PayNow 回覆：會員額度不足（回覆帶有貨運編號 P0001）' === $note && ! str_contains( $note, HINT ) );
	reset_world(); $GLOBALS['response'] = resp( [ 'Status' => 'F' ] );
	create( input() );
	$note = (string) ( A::$events[0][2]['message'] ?? '' );
	check( 'F without a reason: order note says none was given, no check hint', 1 === count( A::$events ) && '建立物流單時 PayNow 回覆失敗，沒有提供原因。' === $note && ! str_contains( $note, HINT ) );
	reset_world(); $GLOBALS['response'] = resp( real_f() );
	create( input() );
	check( 'definite F: order note unchanged and without the check hint', 1 === count( A::$events ) && '建立物流單失敗：會員額度不足' === ( A::$events[0][2]['message'] ?? null ) );

	// ── 9. 失敗摘要：numbers_present 記四種編號有沒有值；1.1.20 起編號的值也記在 response（編號不是個資，記下才查得到 PayNow 回了哪一張） ──
	$secret_numbers = [ 'LogisticNumber' => 'LNSECRET0001', 'paymentno' => 'PNSECRET0002', 'validationno' => 'VNSECRET0003', 'ShipmentNo' => 'SNSECRET0004' ];
	reset_world(); $GLOBALS['response'] = resp( real_f() );
	create( input() );
	check( 'F with every number empty: summary records all four as absent', [ 'LogisticNumber' => false, 'paymentno' => false, 'validationno' => false, 'ShipmentNo' => false ] === ( log_ctx()['numbers_present'] ?? null ) );
	reset_world(); $GLOBALS['response'] = resp( real_f( $secret_numbers ) );
	create( input() );
	check( 'F with every number filled: summary records all four as present', [ 'LogisticNumber' => true, 'paymentno' => true, 'validationno' => true, 'ShipmentNo' => true ] === ( log_ctx()['numbers_present'] ?? null ) );
	$blob = (string) json_encode( L::$events, JSON_UNESCAPED_UNICODE );
	check( 'F with every number filled: each number value is recorded in the reply fields', 1 === count( L::$events ) && $secret_numbers === array_intersect_key( (array) ( log_ctx()['response'] ?? [] ), $secret_numbers ) );
	reset_world(); $GLOBALS['response'] = resp( [ 'Status' => 'F', 'ErrorMsg' => 'x', 'PAYMENTNO' => 'PNSECRET0002', 'shipmentNO' => 'SNSECRET0004' ] );
	create( input() );
	check( 'summary matches number keys in any letter case', [ 'LogisticNumber' => false, 'paymentno' => true, 'validationno' => false, 'ShipmentNo' => true ] === ( log_ctx()['numbers_present'] ?? null ) );
	reset_world(); $GLOBALS['response'] = resp( [ 'Status' => 'S', 'paymentno' => 'PNSECRET0002', 'validationno' => '  ' ] );
	create( input() );
	check( 'S without LogisticNumber: summary records which numbers came back', 'missing_logistic_number' === ( log_ctx()['reason'] ?? null ) && [ 'LogisticNumber' => false, 'paymentno' => true, 'validationno' => false, 'ShipmentNo' => false ] === ( log_ctx()['numbers_present'] ?? null ) && 'PNSECRET0002' === ( log_ctx()['response']['paymentno'] ?? null ) );
	reset_world(); $GLOBALS['response'] = resp( [ 'Status' => 'S', 'LogisticNumber' => 'LNSECRET0001', 'orderno' => 'YSLOTHER000000000000' ] );
	create( input() );
	check( 'order number mismatch: summary records the LogisticNumber and the returned order number', 'order_no_mismatch' === ( log_ctx()['reason'] ?? null ) && true === ( log_ctx()['numbers_present']['LogisticNumber'] ?? null ) && 'LNSECRET0001' === ( log_ctx()['response']['LogisticNumber'] ?? null ) && 'YSLOTHER000000000000' === ( log_ctx()['response']['orderno'] ?? null ) );
	reset_world(); $GLOBALS['response'] = resp( 'not json' );
	create( input() );
	check( 'non-JSON reply: no number flags are invented', 'non_json' === ( log_ctx()['reason'] ?? null ) && ! array_key_exists( 'numbers_present', log_ctx() ) );

	echo "v133 paynow preflight and unknown F PASS=$pass FAIL=$fail\n";
	exit( $fail ? 1 : 0 );
}
