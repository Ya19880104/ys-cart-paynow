<?php
/**
 * PayNow 建立物流單：明確拒絕要回核心的終局失敗（outcome＝provider_failed），其他一律維持結果未知；店家訊息不重複「建立失敗：」。
 *
 * 核心 3.0.2.1（07531de0）YSShippingHandler：requester 回 outcome＝provider_failed 才記成終局失敗、放開建單鎖、可再建；
 * 沒有這個欄位一律當結果未知（indeterminate），要人工裁決。核心訂單頁腳本會在訊息前加「建立失敗：」。
 *
 * 只有同時符合以下全部才算明確拒絕：HTTP 200、JSON 物件、Status 恰為 F、沒有物流單號、有錯誤訊息、
 * 回覆若帶訂單編號就必須是這次送出的編號。離線執行，所有值都是合成值。
 * 用法：php tests/regression/v132_paynow_definite_rejection.php [外掛根目錄]
 */
declare(strict_types=1);

namespace YangSheep\YSCartPaynow\Shipping\Paynow {
	class YSPaynowShipping {
		public function get_id(): string { return 'ys_ec_paynow_ship_711'; }
		public function get_service_code(): string { return '01'; }
		public function get_type(): string { return 'cvs'; }
		public function get_user_account(): string { return 'synthetic-merchant-77'; }
		public function get_apicode(): string { return 'SyntheticApi!23'; }
		public function get_api_base_url(): string { return 'https://testlogistic.paynow.com.tw'; }
	}
}
namespace YangSheep\Ecommerce {
	class YSEcommerce {
		public static function get_instance() { return new self(); }
		public function get_setting( $k, $d = '' ) { return [ 'shipping_paynow_sender_email' => 'sender@example.invalid', 'shop_email' => 'shop@example.invalid' ][ $k ] ?? $d; }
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
	class WP_Error { public function __construct( public string $code = '', public string $message = '' ) {} public function get_error_message() { return $this->message; } public function get_error_code() { return $this->code; } }
	function __( $s, $d = '' ) { return $s; }
	function sanitize_text_field( $v ) { return trim( strip_tags( (string) $v ) ); }
	function apply_filters( $k, $v, ...$args ) { return $v; }
	function wp_json_encode( $v, $f = 0 ) { return json_encode( $v, $f ); }
	function is_wp_error( $v ) { return $v instanceof WP_Error; }
	function wp_remote_request( $url, $args ) {
		$GLOBALS['calls'][] = [ $url, $args ];
		$r = $GLOBALS['response'];
		return $r instanceof \Closure ? $r( $args ) : $r;
	}
	function wp_remote_retrieve_body( $r ) { return $r['body'] ?? ''; }
	function wp_remote_retrieve_response_code( $r ) { return $r['response']['code'] ?? 0; }
	function wp_remote_retrieve_header( $r, $k ) { return $r['headers'][ strtolower( $k ) ] ?? ''; }

	$root = isset( $argv[1] ) ? rtrim( $argv[1], '/\\' ) : dirname( __DIR__, 2 );
	spl_autoload_register( function ( $class ) use ( $root ) {
		$prefix = 'YangSheep\\YSCartPaynow\\';
		if ( str_starts_with( $class, $prefix ) ) { $f = $root . '/src/' . str_replace( '\\', '/', substr( $class, strlen( $prefix ) ) ) . '.php'; if ( is_file( $f ) ) { require $f; } }
	} );
	use YangSheep\Ecommerce\Admin\YSOrderAdmin as A;
	use YangSheep\YSCartPaynow\Shipping\Paynow\YSPaynowShipping as S;
	use YangSheep\YSCartPaynow\Shipping\Paynow\YSPaynowShippingRequester as R;

	$pass = 0; $fail = 0;
	function check( string $name, bool $ok ): void { global $pass, $fail; echo ( $ok ? 'PASS ' : 'FAIL ' ) . $name . "\n"; $ok ? ++$pass : ++$fail; }

	const ORDER_NO = 'YSLABCDEF0123456789A';
	/** 核心 YSShippingHandler::OUTCOME_PROVIDER_FAILED 的值；核心只認這一個字串。 */
	const PROVIDER_FAILED = 'provider_failed';
	/** 核心訂單頁腳本（assets/js/admin/ys-ec-order-admin.js）建立失敗時自己加的前綴。 */
	const CORE_PREFIX = '建立失敗：';

	function resp( $body, int $code = 200, string $type = 'application/json; charset=utf-8' ): array { return [ 'body' => is_string( $body ) ? $body : json_encode( $body, JSON_UNESCAPED_UNICODE ), 'response' => [ 'code' => $code ], 'headers' => [ 'content-type' => $type ] ]; }
	/** 照 PayNow 正式站實際回過的 F 回覆欄位（13 個欄位名），其餘值空白。 */
	function real_f( array $override = [] ): array {
		return array_replace( [ 'Status' => 'F', 'LogisticNumber' => '', 'LogisticService' => '', 'LogisticServiceID' => '', 'paymentno' => '', 'validationno' => '', 'ReturnMsg' => '', 'orderno' => ORDER_NO, 'ShipmentNo' => '', 'ErrorMsg' => '會員額度不足', 'ErrorCode' => '', 'SenderPostName' => '', 'SenderAddr' => '' ], $override );
	}
	/** 跑一次建單：回傳 [結果, 送出次數, 訂單紀錄]。 */
	function create( $response ): array {
		$GLOBALS['calls'] = []; $GLOBALS['response'] = $response; A::$events = []; \YangSheep\Ecommerce\Utils\YSLogger::$events = [];
		$input = [ 'order_id' => 6, 'merchant_trade_no' => ORDER_NO, 'product_amount' => 360, 'product_name' => '合成商品',
			'sender_name' => '合成寄件人', 'sender_phone' => '0987654321', 'sender_address' => '合成地址', 'sender_zipcode' => '100',
			'receiver_email' => 'buyer@example.invalid', 'receiver_store_id' => 'S001', 'payment_method' => 'ys_ec_cod', 'collection_mode' => 'collect' ];
		$r = ( new R( new S() ) )->create_order( $input );
		return [ $r, count( $GLOBALS['calls'] ), A::$events ];
	}
	function definite( array $r ): bool { return false === ( $r['success'] ?? null ) && PROVIDER_FAILED === ( $r['outcome'] ?? null ); }
	/** 核心處理：只有 provider_failed 是終局失敗，其他（含沒帶 outcome）一律結果未知。 */
	function core_outcome( array $r ): string { return PROVIDER_FAILED === ( $r['outcome'] ?? '' ) ? 'terminal_failed' : 'indeterminate'; }

	$messages = [];

	// ── 1. 明確拒絕：可安全重建 ──
	[ $r, $n, $notes ] = create( resp( [ 'Status' => 'F', 'ErrorMsg' => '會員額度不足' ] ) );
	$messages[] = $r['message'] ?? '';
	check( 'F with ErrorMsg and no LogisticNumber key is a definite rejection (provider_failed)', definite( $r ) && 'terminal_failed' === core_outcome( $r ) );
	check( 'definite rejection does not ask for an automatic retry', false === ( $r['automatic_retry_allowed'] ?? null ) );
	check( 'definite rejection message names PayNow and the reason without the core prefix', 'PayNow 回覆：會員額度不足' === ( $r['message'] ?? null ) );
	check( 'core page prefix + message shows the prefix exactly once', 1 === substr_count( CORE_PREFIX . ( $r['message'] ?? '' ), CORE_PREFIX ) && CORE_PREFIX . 'PayNow 回覆：會員額度不足' === CORE_PREFIX . ( $r['message'] ?? '' ) );
	check( 'definite rejection is sent once and writes one order note', 1 === $n && 1 === count( $notes ) && 6 === $notes[0][0] && 'shipping_failed' === $notes[0][1] && '建立物流單失敗：會員額度不足' === ( $notes[0][2]['message'] ?? null ) );
	check( 'definite rejection result carries no provider number', ! isset( $r['provider_trade_no'] ) && ! isset( $r['label_id'] ) && ! isset( $r['tracking_no'] ) );

	[ $r ] = create( resp( real_f() ) );
	$messages[] = $r['message'] ?? '';
	check( 'real PayNow F shape (13 fields, empty LogisticNumber, echoed orderno) is a definite rejection', definite( $r ) && 'PayNow 回覆：會員額度不足' === ( $r['message'] ?? null ) );
	[ $r ] = create( resp( real_f( [ 'LogisticNumber' => null, 'orderno' => null ] ) ) );
	check( 'null LogisticNumber and null orderno still count as absent', definite( $r ) );
	[ $r ] = create( resp( real_f( [ 'LogisticNumber' => '   ', 'orderno' => '' ] ) ) );
	check( 'blank LogisticNumber and empty orderno still count as absent', definite( $r ) );
	[ $r ] = create( resp( real_f( [ 'orderno' => ' ' . ORDER_NO . ' ' ] ) ) );
	check( 'echoed orderno with surrounding spaces equals the sent number', definite( $r ) );

	// ── 2. 仍是結果未知 ──
	$indeterminate = [
		'F with a LogisticNumber' => resp( real_f( [ 'LogisticNumber' => 'LN0001' ] ) ),
		'F with LogisticNumber "0"' => resp( real_f( [ 'LogisticNumber' => '0' ] ) ),
		'F with numeric LogisticNumber' => resp( real_f( [ 'LogisticNumber' => 12345 ] ) ),
		'F with boolean LogisticNumber' => resp( real_f( [ 'LogisticNumber' => false ] ) ),
		'F with array LogisticNumber' => resp( real_f( [ 'LogisticNumber' => [ 'LN0001' ] ] ) ),
		'F with lowercase logisticnumber key' => resp( [ 'Status' => 'F', 'ErrorMsg' => '會員額度不足', 'logisticnumber' => 'LN0001' ] ),
		'F without ErrorMsg' => resp( [ 'Status' => 'F' ] ),
		'F with empty ErrorMsg' => resp( real_f( [ 'ErrorMsg' => '' ] ) ),
		'F with blank ErrorMsg' => resp( real_f( [ 'ErrorMsg' => "  \t " ] ) ),
		'F with null ErrorMsg' => resp( real_f( [ 'ErrorMsg' => null ] ) ),
		'F with array ErrorMsg' => resp( real_f( [ 'ErrorMsg' => [ '會員額度不足' ] ] ) ),
		'F with numeric ErrorMsg' => resp( real_f( [ 'ErrorMsg' => 500 ] ) ),
		'F whose ErrorMsg is only markup' => resp( real_f( [ 'ErrorMsg' => '<b></b>' ] ) ),
		'lowercase f status' => resp( real_f( [ 'Status' => 'f' ] ) ),
		'padded F status' => resp( real_f( [ 'Status' => ' F' ] ) ),
		'status N without number' => resp( real_f( [ 'Status' => 'N' ] ) ),
		'status S without number' => resp( real_f( [ 'Status' => 'S' ] ) ),
		'missing Status' => resp( [ 'ErrorMsg' => '會員額度不足' ] ),
		'lowercase status key only' => resp( [ 'status' => 'F', 'ErrorMsg' => '會員額度不足' ] ),
		'non-JSON body' => resp( 'Status=F&ErrorMsg=會員額度不足', 200, 'text/html' ),
		'JSON string body' => resp( json_encode( '{"Status":"F","ErrorMsg":"會員額度不足"}' ) ),
		'JSON list body' => resp( json_encode( [ real_f() ], JSON_UNESCAPED_UNICODE ) ),
		'empty body' => resp( '' ),
		'HTTP 503 with an F body' => resp( real_f(), 503 ),
		'HTTP 201 with an F body' => resp( real_f(), 201 ),
		'HTTP 202 with an F body' => resp( real_f(), 202 ),
		'transport error' => new WP_Error( 'http_request_failed', 'cURL error 28: Operation timed out' ),
	];
	foreach ( $indeterminate as $label => $response ) {
		[ $r, $n ] = create( $response );
		$messages[] = $r['message'] ?? '';
		check( $label . ' stays indeterminate (no provider_failed)', false === ( $r['success'] ?? null ) && 'indeterminate' === core_outcome( $r ) && ! array_key_exists( 'outcome', $r ) && 1 === $n );
	}
	// 1.1.20：Status F、有原因、四個編號都沒有值就一律明確拒絕，不再要求回覆帶的訂單編號相同。
	foreach ( [
		'F with another orderno' => resp( real_f( [ 'orderno' => 'YSLOTHER000000000000' ] ) ),
		'F with another OrderNo' => resp( [ 'Status' => 'F', 'ErrorMsg' => '會員額度不足', 'OrderNo' => 'YSLOTHER000000000000' ] ),
		'F with uppercase ORDERNO of another order' => resp( [ 'Status' => 'F', 'ErrorMsg' => '會員額度不足', 'ORDERNO' => 'YSLOTHER000000000000' ] ),
		'F with array orderno' => resp( real_f( [ 'orderno' => [ ORDER_NO ] ] ) ),
	] as $label => $response ) {
		[ $r, $n ] = create( $response );
		$messages[] = $r['message'] ?? '';
		check( $label . ' and every number empty is a definite rejection', definite( $r ) && 'PayNow 回覆：會員額度不足' === ( $r['message'] ?? null ) && 1 === $n );
	}
	// 1.1.20：結果未知的訊息只寫 PayNow 回覆的事實，不再叫店家到 PayNow 後台核對。
	[ $r ] = create( resp( real_f( [ 'LogisticNumber' => 'LN0001' ] ) ) );
	check( 'F with a LogisticNumber states the reason and the number PayNow returned', 'PayNow 回覆：會員額度不足（回覆帶有物流單號 LN0001）' === ( $r['message'] ?? null ) );
	[ $r ] = create( resp( [ 'Status' => 'F' ] ) );
	check( 'F without a reason says PayNow gave none', 'PayNow 回覆失敗，沒有提供原因。' === ( $r['message'] ?? null ) );
	[ $r ] = create( resp( real_f( [ 'ErrorMsg' => [ '會員額度不足' ] ] ) ) );
	check( 'F with array ErrorMsg is not taken as a reason', 'PayNow 回覆失敗，沒有提供原因。' === ( $r['message'] ?? null ) );

	// ── 3. 成功路徑不受影響 ──
	[ $r, $n ] = create( resp( [ 'Status' => 'S', 'LogisticNumber' => 'LN42', 'orderno' => ORDER_NO, 'paymentno' => 'P42', 'validationno' => 'V42' ] ) );
	check( 'success still returns the created label and no rejection outcome', true === ( $r['success'] ?? null ) && 'LN42' === ( $r['provider_trade_no'] ?? null ) && PROVIDER_FAILED !== ( $r['outcome'] ?? null ) && 1 === $n );

	// ── 3b. 成功回覆的訂單編號：鍵名不分大小寫都核對，不符就不算成功（結果未知） ──
	// 形狀照 PayNow 宅配文件 1.9 第 10 頁 Add_Order「回傳範例」：鍵是小寫 orderno。
	/** PayNow 文件的成功回覆形狀，訂單編號換成這次送出的編號。 */
	function doc_s( array $override = [] ): array {
		return array_replace( [ 'Status' => 'S', 'LogisticNumber' => 'ABCD123456', 'LogisticService' => '黑貓宅急便', 'LogisticServiceID' => '06', 'paymentno' => '12345678', 'ReturnMsg' => '', 'orderno' => ORDER_NO, 'ErrorMsg' => '' ], $override );
	}
	/** 最後一筆建單失敗日誌記下的原因代碼。 */
	function log_reason(): ?string {
		$last = end( \YangSheep\Ecommerce\Utils\YSLogger::$events );
		return is_array( $last ) ? ( $last[1][2]['reason'] ?? null ) : null;
	}
	function created_ok( array $r ): bool { return true === ( $r['success'] ?? null ) && 'ABCD123456' === ( $r['provider_trade_no'] ?? null ) && ORDER_NO === ( $r['merchant_trade_no'] ?? null ); }
	function order_no_blocked( array $r ): bool { return false === ( $r['success'] ?? null ) && ! array_key_exists( 'outcome', $r ) && '物流回覆的訂單編號不符。' === ( $r['message'] ?? null ) && 'order_no_mismatch' === log_reason(); }

	[ $r, $n ] = create( resp( doc_s() ) );
	// 1.1.20 起成功也寫一筆記錄（reason created）。
	check( 'documented success with lowercase orderno equal to the sent number is created', created_ok( $r ) && 1 === $n && 'created' === log_reason() );
	[ $r ] = create( resp( doc_s( [ 'orderno' => ' ' . ORDER_NO . ' ' ] ) ) );
	check( 'lowercase orderno with surrounding spaces still equals the sent number', created_ok( $r ) );
	[ $r ] = create( resp( array_diff_key( doc_s( [ 'OrderNo' => ORDER_NO ] ), [ 'orderno' => 1 ] ) ) );
	check( 'uppercase OrderNo equal to the sent number is created', created_ok( $r ) );
	[ $r ] = create( resp( array_diff_key( doc_s(), [ 'orderno' => 1 ] ) ) );
	check( 'success without any order number field is still created (unchanged)', created_ok( $r ) );
	[ $r ] = create( resp( doc_s( [ 'orderno' => null ] ) ) );
	check( 'null orderno counts as not returned and is still created (unchanged)', created_ok( $r ) );
	[ $r ] = create( resp( doc_s( [ 'OrderNo' => ORDER_NO ] ) ) );
	check( 'both OrderNo and orderno equal to the sent number is created', created_ok( $r ) );

	[ $r, $n ] = create( resp( doc_s( [ 'orderno' => 'YSLOTHER000000000000' ] ) ) );
	check( 'lowercase orderno of another order is blocked as indeterminate (no outcome)', order_no_blocked( $r ) && 1 === $n );
	[ $r ] = create( resp( array_diff_key( doc_s( [ 'OrderNo' => 'YSLOTHER000000000000' ] ), [ 'orderno' => 1 ] ) ) );
	check( 'uppercase OrderNo of another order is blocked as indeterminate (unchanged)', order_no_blocked( $r ) );
	[ $r ] = create( resp( array_diff_key( doc_s( [ 'ORDERNO' => 'YSLOTHER000000000000' ] ), [ 'orderno' => 1 ] ) ) );
	check( 'any-case ORDERNO of another order is blocked as indeterminate', order_no_blocked( $r ) );
	[ $r ] = create( resp( doc_s( [ 'OrderNo' => ORDER_NO, 'orderno' => 'YSLOTHER000000000000' ] ) ) );
	check( 'matching OrderNo does not hide a different lowercase orderno', order_no_blocked( $r ) );
	[ $r ] = create( resp( [ 'Status' => 'S', 'LogisticNumber' => 'ABCD123456', 'OrderNo' => ORDER_NO, 'orderno' => 'YSLOTHER000000000000' ] ) );
	check( 'matching OrderNo listed first does not hide a later different orderno', order_no_blocked( $r ) );
	[ $r ] = create( resp( doc_s( [ 'orderno' => '' ] ) ) );
	check( 'empty lowercase orderno does not equal the sent number and is blocked', order_no_blocked( $r ) );
	[ $r ] = create( resp( doc_s( [ 'orderno' => [ ORDER_NO ] ] ) ) );
	check( 'array lowercase orderno is blocked', order_no_blocked( $r ) );

	// ── 4. 任何建單失敗訊息都不自帶「建立失敗：」（核心頁面會加一次） ──
	$doubled = array_values( array_filter( $messages, static fn( $m ) => str_contains( (string) $m, CORE_PREFIX ) ) );
	check( 'no create failure message carries the core prefix itself', [] === $doubled && count( $messages ) > 30 );

	echo "v132 paynow definite rejection PASS=$pass FAIL=$fail\n";
	exit( $fail ? 1 : 0 );
}
