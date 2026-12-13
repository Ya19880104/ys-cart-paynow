<?php
/**
 * PayNow 1.1.20：每一次建單、查詢、取消都把 PayNow 回了什麼記下來（不記個資與機密）；
 * Status F、有原因、四個單號都沒有值就一律明確拒絕；訊息只寫事實；
 * 掛核心 filter ys_ec_shipment_failure_reason，從外掛記錄補正物流卡上的失敗原因（含 1.1.14～1.1.19 的舊記錄）。
 *
 * 離線執行，所有值都是合成值；$wpdb 是記憶體假物件，不開資料庫、不連網。
 * 用法：php tests/regression/v134_paynow_reply_log_and_failure_reason.php [外掛根目錄]
 */
declare(strict_types=1);

namespace YangSheep\YSCartPaynow\Shipping\Paynow {
	class YSPaynowShipping {
		public string $service = '01';
		public string $type = 'cvs';
		public string $account = 'synthetic-merchant-77';
		public function get_id(): string { return 'ys_ec_paynow_ship_711'; }
		public function get_service_code(): string { return $this->service; }
		public function get_type(): string { return $this->type; }
		public function get_user_account(): string { return $this->account; }
		public function get_apicode(): string { return 'SyntheticApi!23'; }
		public function get_api_base_url(): string { return 'https://testlogistic.paynow.com.tw'; }
	}
}
namespace YangSheep\Ecommerce\Models { class YSOrder { public static array $orders = []; public static function find( int $id ): ?object { return isset( self::$orders[ $id ] ) ? (object) self::$orders[ $id ] : null; } } }
namespace YangSheep\Ecommerce\Services\Shipping {
	/** 核心 3.0.2 的收件段解析替身：訂單帶 _destination（快照的收件段）就回它；$throw 時丟例外。 */
	final class YSOrderDestination {
		public static bool $throw = false;
		public static function resolve( object $order ): array {
			if ( self::$throw ) { throw new \RuntimeException( 'synthetic destination failure' ); }
			$d = is_array( $order->_destination ?? null ) ? $order->_destination : [];
			return $d + [ 'source' => 'legacy', 'type' => '', 'recipient_name' => '', 'recipient_phone' => '', 'store_id' => '', 'store_name' => '', 'store_address' => '', 'postcode' => '', 'state' => '', 'city' => '', 'district' => '', 'address' => '', 'address2' => '' ];
		}
	}
}
namespace YangSheep\Ecommerce {
	class YSEcommerce {
		public static function get_instance() { return new self(); }
		public function get_setting( $k, $d = '' ) { return [ 'shipping_paynow_sender_email' => 'snd@example.invalid', 'shop_email' => 'shop@example.invalid' ][ $k ] ?? $d; }
	}
}
namespace YangSheep\Ecommerce\Admin {
	class YSOrderAdmin { public static array $events = []; public static function log_order_event( int $id, string $action, array $data = [] ): void { self::$events[] = [ $id, $action, $data ]; } }
}
namespace YangSheep\Ecommerce\Utils {
	class YSLogger { public static array $events = []; public static bool $throw = false; public static function __callStatic( $n, $a ) { if ( self::$throw ) { throw new \RuntimeException( 'synthetic logger failure' ); } self::$events[] = [ $n, $a ]; } }
}
namespace {
	define( 'ABSPATH', __DIR__ . '/' );
	define( 'YS_ECOMMERCE_TABLE_PREFIX', 'ys_ec_' );
	class WP_Error { public function __construct( public string $code = '', public string $message = '' ) {} public function get_error_message() { return $this->message; } public function get_error_code() { return $this->code; } }
	$GLOBALS['calls'] = []; $GLOBALS['responses'] = [];
	function __( $s, $d = '' ) { return $s; }
	// R3：$GLOBALS['throw_on_text'] 等於這個值時丟例外，用來模擬「組建單記錄時出錯」；$GLOBALS['filters'] 讓測具改 create params。
	function sanitize_text_field( $v ) { if ( isset( $GLOBALS['throw_on_text'] ) && $GLOBALS['throw_on_text'] === (string) $v ) { throw new \RuntimeException( 'synthetic failure while building the log' ); } return trim( strip_tags( (string) $v ) ); }
	function apply_filters( $k, $v, ...$args ) { return isset( $GLOBALS['filters'][ $k ] ) ? ( $GLOBALS['filters'][ $k ] )( $v, ...$args ) : $v; }
	function wp_json_encode( $v, $f = 0 ) { return json_encode( $v, $f ); }
	function is_wp_error( $v ) { return $v instanceof WP_Error; }
	function wp_remote_request( $url, $args ) { $GLOBALS['calls'][] = [ $url, $args ]; $r = array_shift( $GLOBALS['responses'] ) ?? new WP_Error( 'no_stub', 'No response stub' ); return $r instanceof \Closure ? $r( $args ) : $r; }
	function wp_remote_retrieve_body( $r ) { return $r['body'] ?? ''; }
	function wp_remote_retrieve_response_code( $r ) { return $r['response']['code'] ?? 0; }
	function wp_remote_retrieve_header( $r, $k ) { return $r['headers'][ strtolower( $k ) ] ?? ''; }

	/** 記憶體裡的 $wpdb：物流標籤（取消用）與外掛記錄表（filter 用）；記下每一條查詢，方便核對都走 prepare。 */
	class FakeWpdb {
		public string $prefix = 'wp_';
		public string $last_error = '';
		public array $labels = [];
		public array $logs = [];
		public bool $logs_table = true;
		public bool $throw = false;
		public bool $null_results = false;
		public array $queries = [];
		public array $prepared = [];
		private bool $suppress = false;
		public function prepare( $sql, ...$args ) { if ( 1 === count( $args ) && is_array( $args[0] ) ) { $args = $args[0]; } $this->prepared[] = [ $sql, $args ]; return [ 'sql' => $sql, 'args' => $args ]; }
		public function esc_like( $text ) { return addcslashes( (string) $text, '_%\\' ); }
		public function suppress_errors( $suppress = true ) { $old = $this->suppress; $this->suppress = (bool) $suppress; return $old; }
		public function get_var( $q ) {
			$this->queries[] = [ 'get_var', $q ];
			if ( $this->throw ) { throw new \RuntimeException( 'synthetic db failure' ); }
			if ( is_array( $q ) && str_starts_with( $q['sql'], 'SHOW TABLES LIKE %s' ) ) { return $this->logs_table && [ $this->esc_like( 'wp_ys_ec_logs' ) ] === $q['args'] ? 'wp_ys_ec_logs' : null; }
			return null;
		}
		public function get_results( $q ) {
			$this->queries[] = [ 'get_results', $q ];
			if ( $this->throw ) { throw new \RuntimeException( 'synthetic db failure' ); }
			if ( ! is_array( $q ) ) { return []; }
			if ( str_contains( $q['sql'], 'shipping_labels' ) ) {
				$id = (string) ( $q['args'][0] ?? '' );
				return array_values( array_map( static fn( $v ) => (object) $v, array_filter( $this->labels, static fn( $v ) => $v['provider_trade_no'] === $id && 'paynow' === $v['provider'] && 'ys_ec_paynow_ship_711' === $v['shipping_method'] && ! $v['is_cancelled'] ) ) );
			}
			if ( $this->null_results ) { return null; }
			$sql = $q['sql'];
			$shape = str_contains( $sql, 'FROM wp_ys_ec_logs' ) && str_contains( $sql, 'channel = %s' ) && str_contains( $sql, 'order_id = %d' ) && str_contains( $sql, 'message LIKE %s' ) && str_contains( $sql, 'ORDER BY id DESC' );
			[ $channel, $order_id, $like ] = array_pad( $q['args'], 3, null );
			if ( ! $shape || 'paynow_shipping' !== $channel || ! is_int( $order_id ) || $this->esc_like( 'PayNow 建立物流單' ) . '%' !== $like ) { return []; }
			$rows = array_filter( $this->logs, static fn( $r ) => 'paynow_shipping' === $r['channel'] && $order_id === $r['order_id'] && str_starts_with( $r['message'], 'PayNow 建立物流單' ) );
			usort( $rows, static fn( $a, $b ) => $b['id'] <=> $a['id'] );
			return array_map( static fn( $r ) => (object) [ 'id' => $r['id'], 'context' => $r['context'] ], array_slice( $rows, 0, 50 ) );
		}
		/** 照核心 YSLogger 寫入：context 以 JSON_UNESCAPED_UNICODE 存。 */
		public function add_log( int $order_id, string $message, array $context, string $channel = 'paynow_shipping' ): void {
			$this->logs[] = [ 'id' => count( $this->logs ) + 1, 'channel' => $channel, 'order_id' => $order_id, 'message' => $message, 'context' => json_encode( $context, JSON_UNESCAPED_UNICODE ) ];
		}
		public function log_selects(): int { return count( array_filter( $this->queries, static fn( $q ) => 'get_results' === $q[0] && is_array( $q[1] ) && str_contains( $q[1]['sql'], 'logs' ) ) ); }
	}
	$GLOBALS['wpdb'] = new FakeWpdb();

	$root = isset( $argv[1] ) ? rtrim( $argv[1], '/\\' ) : dirname( __DIR__, 2 );
	spl_autoload_register( function ( $class ) use ( $root ) {
		$prefix = 'YangSheep\\YSCartPaynow\\';
		if ( str_starts_with( $class, $prefix ) ) { $f = $root . '/src/' . str_replace( '\\', '/', substr( $class, strlen( $prefix ) ) ) . '.php'; if ( is_file( $f ) ) { require $f; } }
	} );
	use YangSheep\Ecommerce\Admin\YSOrderAdmin as A;
	use YangSheep\Ecommerce\Utils\YSLogger as L;
	use YangSheep\YSCartPaynow\Shipping\Paynow\YSPaynowProtocol as P;
	use YangSheep\YSCartPaynow\Shipping\Paynow\YSPaynowShipping as S;
	use YangSheep\YSCartPaynow\Shipping\Paynow\YSPaynowShippingRequester as R;

	$pass = 0; $fail = 0;
	function check( string $name, bool $ok ): void { global $pass, $fail; echo ( $ok ? 'PASS ' : 'FAIL ' ) . $name . "\n"; $ok ? ++$pass : ++$fail; }
	/** 呼叫可能還不存在的東西：不存在或丟例外都算失敗，不中斷整支測具。 */
	function guarded( string $name, \Closure $f ): void { try { $f(); } catch ( \Throwable $e ) { check( $name . ' ran without exception', false ); echo 'DIAG ' . get_class( $e ) . ' ' . preg_replace( '/[^A-Za-z0-9 :_\\\\.-]/', '?', $e->getMessage() ) . "\n"; } }

	const ORDER_NO = 'EC20261209006';
	const ACCOUNT = 'synthetic-merchant-77';
	const APICODE = 'SyntheticApi!23';
	const FILTER_CLASS = 'YangSheep\\YSCartPaynow\\Shipping\\Paynow\\YSPaynowFailureReason';
	const PERSONAL = [ '合成收件人甲', '0912345678', 'rcv@example.invalid', '合成門市地址九號', '合成寄件人乙', '0987654321', 'snd@example.invalid', '合成寄件地址' ];
	const FORBIDDEN_PHRASES = [ '無法確認', '後台核對', '請核對', '未確認物流單建立成功', '連線未完成' ];

	function resp( $body, int $code = 200, string $type = 'application/json; charset=utf-8' ): array { return [ 'body' => is_string( $body ) ? $body : json_encode( $body, JSON_UNESCAPED_UNICODE ), 'response' => [ 'code' => $code ], 'headers' => [ 'content-type' => $type ] ]; }
	/** 照 PayNow 正式站實際回過的 F 回覆欄位（13 個欄位名）。SenderPostName／SenderAddr 是寄件人資料，不能進記錄。 */
	function real_f( array $override = [] ): array {
		return array_replace( [ 'Status' => 'F', 'LogisticNumber' => '', 'LogisticService' => '', 'LogisticServiceID' => '', 'paymentno' => '', 'validationno' => '', 'ReturnMsg' => '', 'orderno' => ORDER_NO, 'ShipmentNo' => '', 'ErrorMsg' => '會員額度不足', 'ErrorCode' => '', 'SenderPostName' => '合成寄件人乙', 'SenderAddr' => '合成寄件地址' ], $override );
	}
	/** PayNow 宅配文件 1.9 第 10 頁 Add_Order 回傳範例的形狀。 */
	function doc_s( array $override = [] ): array {
		return array_replace( [ 'Status' => 'S', 'LogisticNumber' => 'ABCD123456', 'LogisticService' => '黑貓宅急便', 'LogisticServiceID' => '06', 'paymentno' => '12345678', 'ReturnMsg' => '', 'orderno' => ORDER_NO, 'ErrorMsg' => '' ], $override );
	}
	function input( array $override = [] ): array {
		return array_replace( [ 'order_id' => 6, 'merchant_trade_no' => ORDER_NO, 'product_amount' => 360, 'product_name' => '合成商品',
			'sender_name' => '合成寄件人乙', 'sender_phone' => '0987654321', 'sender_address' => '合成寄件地址', 'sender_zipcode' => '100',
			'receiver_name' => '合成收件人甲', 'receiver_phone' => '0912345678', 'receiver_email' => 'rcv@example.invalid', 'receiver_store_id' => 'S001', 'receiver_store_name' => '合成門市', 'receiver_store_address' => '合成門市地址九號',
			'payment_method' => 'ys_ec_cod', 'collection_mode' => 'collect' ], $override );
	}
	function reset_world(): void { $GLOBALS['calls'] = []; $GLOBALS['responses'] = []; A::$events = []; L::$events = []; $GLOBALS['wpdb'] = new FakeWpdb(); \YangSheep\Ecommerce\Models\YSOrder::$orders = []; unset( $GLOBALS['throw_on_text'], $GLOBALS['filters'] ); L::$throw = false; \YangSheep\Ecommerce\Services\Shipping\YSOrderDestination::$throw = false; }
	/** 跑一次建單：[結果, 送出次數, 記錄事件, 訂單紀錄, 送出的 JsonOrder]。 */
	function create( $response, array $override = [], ?S $shipping = null ): array {
		$GLOBALS['calls'] = []; $GLOBALS['responses'] = [ $response ]; A::$events = []; L::$events = [];
		$r = ( new R( $shipping ?? new S() ) )->create_order( input( $override ) );
		$sent = end( $GLOBALS['calls'] );
		return [ $r, count( $GLOBALS['calls'] ), L::$events, A::$events, is_array( $sent ) ? (string) ( $sent[1]['body']['JsonOrder'] ?? '' ) : '' ];
	}
	function sent_params(): array { $v = end( $GLOBALS['calls'] ); $plain = openssl_decrypt( base64_decode( (string) ( $v[1]['body']['JsonOrder'] ?? '' ), true ), 'DES-EDE3', '123456789070828783123456', OPENSSL_NO_PADDING ); return json_decode( rtrim( (string) $plain, "\0" ), true ) ?? []; }
	function ctx( array $events, int $i = 0 ): array { return is_array( $events[ $i ][1][2] ?? null ) ? $events[ $i ][1][2] : []; }
	function definite( array $r ): bool { return false === ( $r['success'] ?? null ) && 'provider_failed' === ( $r['outcome'] ?? null ) && false === ( $r['automatic_retry_allowed'] ?? null ); }
	function indeterminate( array $r ): bool { return false === ( $r['success'] ?? null ) && ! array_key_exists( 'outcome', $r ); }
	/** 記錄裡所有字串（含巢狀鍵與值）。 */
	function strings_of( $value ): array { if ( is_string( $value ) ) { return [ $value ]; } if ( ! is_array( $value ) ) { return []; } $out = []; foreach ( $value as $k => $v ) { if ( is_string( $k ) ) { $out[] = $k; } $out = array_merge( $out, strings_of( $v ) ); } return $out; }
	function leaked( array $events, array $values ): array { $found = []; $blob = implode( "\n", strings_of( $events ) ); foreach ( $values as $v ) { if ( '' !== $v && ( str_contains( $blob, $v ) || str_contains( $blob, trim( (string) json_encode( $v ), '"' ) ) ) ) { $found[] = $v; } } return $found; }
	function attempt( array $override = [] ): object { return (object) array_replace( [ 'id' => 1, 'order_id' => 6, 'shipping_method' => 'ys_ec_paynow_ship_711', 'provider' => 'paynow', 'merchant_trade_no' => ORDER_NO, 'state' => 'indeterminate', 'note' => '' ], $override ); }
	function reason_for( string $default, int $order_id, $attempt ) { return call_user_func( [ FILTER_CLASS, 'filter' ], $default, $order_id, $attempt ); }
	/** 1.1.15～1.1.19 的建單失敗記錄格式（YSLogger::error 寫的 message 與 context 鍵）。 */
	function legacy_log( array $context ): array { return array_replace( [ 'reason' => 'status_f', 'order_id' => 6, 'order_no' => ORDER_NO, 'service' => '01', 'deliver_mode' => '01', 'user_account_tail' => '**77', 'empty_fields' => [ 'Remark', 'return_storeid' ], 'http_status' => 200, 'content_type' => 'application/json; charset=utf-8', 'body_length' => 200 ], $context ); }
	const LEGACY_MESSAGE = 'PayNow 建立物流單沒有確認成功，已記下回應摘要。';

	$all_messages = []; $all_notes = [];

	// ── A. 每一次 Add_Order 都記一筆 ──
	guarded( 'A1 success log', function () use ( &$all_messages ) {
		reset_world();
		[ $r, $n, $ev ] = create( resp( doc_s() ) );
		$c = ctx( $ev );
		check( 'A1 success: created, sent once, exactly one log event', true === ( $r['success'] ?? null ) && 1 === $n && 1 === count( $ev ) );
		check( 'A1 success: info on channel paynow_shipping, message starts with the create prefix', 'info' === ( $ev[0][0] ?? '' ) && 'paynow_shipping' === ( $ev[0][1][0] ?? '' ) && str_starts_with( (string) ( $ev[0][1][1] ?? '' ), 'PayNow 建立物流單' ) );
		check( 'A1 success: event, outcome, order id and sent OrderNo', 'add_order' === ( $c['event'] ?? null ) && 'created' === ( $c['outcome'] ?? null ) && 6 === ( $c['order_id'] ?? null ) && ORDER_NO === ( $c['order_no'] ?? null ) );
		check( 'A1 success: HTTP status and content type', 200 === ( $c['http_status'] ?? null ) && 'application/json; charset=utf-8' === ( $c['content_type'] ?? null ) );
		check( 'A1 success: every reply field value recorded as PayNow sent it', doc_s() === ( $c['response'] ?? null ) );
	} );
	guarded( 'A2 real F log', function () use ( &$all_messages ) {
		reset_world();
		[ $r, $n, $ev ] = create( resp( real_f() ) );
		$all_messages[] = $r['message'] ?? '';
		$c = ctx( $ev );
		check( 'A2 real F: one error event with outcome provider_failed and the merchant message', 1 === count( $ev ) && 'error' === ( $ev[0][0] ?? '' ) && 'provider_failed' === ( $c['outcome'] ?? null ) && 'PayNow 回覆：會員額度不足' === ( $c['result_message'] ?? null ) );
		$expected = array_diff_key( real_f(), [ 'SenderPostName' => 1, 'SenderAddr' => 1 ] );
		check( 'A2 real F: the 11 listed reply fields recorded with their values, sender fields not', $expected === ( $c['response'] ?? null ) );
		check( 'A2 real F: ErrorMsg value is in the log', '會員額度不足' === ( $c['response']['ErrorMsg'] ?? null ) );
		check( 'A2 real F: SenderPostName and SenderAddr values never logged', [] === leaked( $ev, [ '合成寄件人乙', '合成寄件地址' ] ) );
	} );
	guarded( 'A3 numbers logged with values', function () {
		reset_world();
		$numbers = [ 'LogisticNumber' => 'LNVAL0001', 'paymentno' => 'PNVAL0002', 'validationno' => 'VNVAL0003', 'ShipmentNo' => 'SNVAL0004' ];
		[ $r, $n, $ev ] = create( resp( real_f( $numbers ) ) );
		$c = ctx( $ev );
		check( 'A3 F with numbers: each number value is recorded', array_intersect_key( (array) ( $c['response'] ?? [] ), $numbers ) === $numbers );
		[ $r, $n, $ev ] = create( resp( doc_s( [ 'paymentno' => '0955123456', 'validationno' => '1234' ] ) ) );
		check( 'A3 phone-looking carrier number is recorded unchanged (not masked as a phone)', '0955123456' === ( ctx( $ev )['response']['paymentno'] ?? null ) && '1234' === ( ctx( $ev )['response']['validationno'] ?? null ) );
	} );
	guarded( 'A4 key case', function () {
		reset_world();
		[ $r, $n, $ev ] = create( resp( [ 'Status' => 'F', 'ERRORMSG' => '門市不存在', 'PaymentNo' => '', 'LOGISTICSERVICEID' => '01', 'orderNO' => ORDER_NO, 'errorcode' => 'E9' ] ) );
		$c = ctx( $ev );
		check( 'A4 reply keys in any letter case are recorded under the key PayNow sent', [ 'Status' => 'F', 'ERRORMSG' => '門市不存在', 'PaymentNo' => '', 'LOGISTICSERVICEID' => '01', 'orderNO' => ORDER_NO, 'errorcode' => 'E9' ] === ( $c['response'] ?? null ) );
		check( 'A4 lowercase-key ErrorMsg with F and no numbers is a definite rejection', definite( $r ) && 'PayNow 回覆：門市不存在' === ( $r['message'] ?? null ) );
	} );
	guarded( 'A5 transport', function () use ( &$all_messages ) {
		reset_world();
		[ $r, $n, $ev ] = create( new WP_Error( 'http_request_failed', 'cURL error 28: Operation timed out after 45001 milliseconds' ) );
		$all_messages[] = $r['message'] ?? '';
		$c = ctx( $ev );
		check( 'A5 transport: indeterminate, sent once, message says PayNow did not respond and why', indeterminate( $r ) && 1 === $n && 'PayNow 沒有回應（連線逾時）' === ( $r['message'] ?? null ) );
		check( 'A5 transport: one error event whose message says PayNow did not respond', 1 === count( $ev ) && 'error' === ( $ev[0][0] ?? '' ) && str_contains( (string) ( $ev[0][1][1] ?? '' ), 'PayNow 沒有回應' ) );
		check( 'A5 transport: error type, code and message recorded, no HTTP status', '連線逾時' === ( $c['transport_type'] ?? null ) && 'http_request_failed' === ( $c['transport_code'] ?? null ) && str_contains( (string) ( $c['transport_message'] ?? '' ), 'timed out' ) && ! array_key_exists( 'http_status', $c ) && ORDER_NO === ( $c['order_no'] ?? null ) );
		foreach ( [ 'cURL error 6: Could not resolve host' => '找不到 PayNow 主機', 'cURL error 7: Failed to connect' => '無法連線', 'cURL error 60: SSL certificate problem' => 'SSL 連線失敗', 'cURL error 56: Recv failure' => '連線中斷', 'A valid URL was not provided.' => '連線錯誤 http_request_failed' ] as $msg => $type ) {
			[ $r, $n, $ev ] = create( new WP_Error( 'http_request_failed', $msg ) );
			check( 'A5 transport type for "' . $msg . '"', 'PayNow 沒有回應（' . $type . '）' === ( $r['message'] ?? null ) && $type === ( ctx( $ev )['transport_type'] ?? null ) );
		}
	} );
	guarded( 'A6 HTTP 503', function () use ( &$all_messages ) {
		reset_world();
		[ $r, $n, $ev ] = create( resp( '<html><body><h1>Service Unavailable</h1></body></html>', 503, 'text/html' ) );
		$all_messages[] = $r['message'] ?? '';
		$c = ctx( $ev );
		// R3：PayNow 有回 HTTP 狀態碼就是有回覆，寫「PayNow 回覆 HTTP 503」，不寫「沒有回應」。
		check( 'A6 HTTP 503: indeterminate, message says PayNow replied with HTTP 503', indeterminate( $r ) && 'PayNow 回覆 HTTP 503' === ( $r['message'] ?? null ) );
		check( 'A6 HTTP 503: logged with status, content type and excerpt', 1 === count( $ev ) && 503 === ( $c['http_status'] ?? null ) && 'text/html' === ( $c['content_type'] ?? null ) && 'Service Unavailable' === ( $c['body_excerpt'] ?? null ) && 'indeterminate' === ( $c['outcome'] ?? null ) );
	} );
	guarded( 'A7 non-JSON', function () use ( &$all_messages ) {
		reset_world();
		[ $r, $n, $ev ] = create( resp( '<html><body>Runtime Error</body></html>', 200, 'text/html' ) );
		$all_messages[] = $r['message'] ?? '';
		check( 'A7 non-JSON: message shows what PayNow returned', indeterminate( $r ) && 'PayNow 回覆的內容不是預期的格式：Runtime Error' === ( $r['message'] ?? null ) );
		check( 'A7 non-JSON: logged with excerpt and no invented reply fields', 1 === count( $ev ) && 'Runtime Error' === ( ctx( $ev )['body_excerpt'] ?? null ) && ! array_key_exists( 'response', ctx( $ev ) ) );
		[ $r ] = create( resp( '' ) );
		$all_messages[] = $r['message'] ?? '';
		check( 'A7 empty body: says the reply was empty', indeterminate( $r ) && 'PayNow 回覆的內容是空的。' === ( $r['message'] ?? null ) );
	} );
	guarded( 'A8 no personal data or secrets', function () {
		reset_world();
		$echo = function ( $a ) {
			$p = sent_params();
			$c = (string) $a['body']['JsonOrder'];
			return resp( [ 'Status' => 'F', 'ErrorMsg' => '驗證失敗 ' . $p['apicode'] . ' ' . $p['PassCode'] . ' ' . $c . ' ' . ACCOUNT . ' ' . implode( ' ', PERSONAL ), 'ReturnMsg' => wp_json_encode( array_intersect_key( $p, array_flip( [ 'Receiver_Name', 'Receiver_Phone', 'Receiver_Email', 'Sender_Name' ] ) ) ), 'LogisticService' => '合成收件人甲 0912345678', 'Receiver_Name' => '合成收件人甲', 'Receiver_Phone' => '0912345678', 'Sender_Email' => 'snd@example.invalid', 'apicode' => APICODE, 'PassCode' => $p['PassCode'], 'orderno' => ORDER_NO ] );
		};
		[ $r, $n, $ev, $notes, $cipher ] = create( $echo );
		$pc = P::pass_code( ACCOUNT, ORDER_NO, '360', APICODE );
		$found = leaked( $ev, array_merge( PERSONAL, [ APICODE, ACCOUNT, $pc, strtolower( $pc ), $cipher, substr( $cipher, 0, 24 ) ] ) );
		if ( [] !== $found ) { echo 'DIAG leaked ' . count( $found ) . " value(s)\n"; }
		check( 'A8 echoed personal data, API code, PassCode, ciphertext and full account never reach the log', '' !== $cipher && 1 === count( $ev ) && [] === $found );
		check( 'A8 reply keys holding personal data or secrets are not recorded at all', [] === array_intersect( array_keys( (array) ( ctx( $ev )['response'] ?? [] ) ), [ 'Receiver_Name', 'Receiver_Phone', 'Sender_Email', 'apicode', 'PassCode' ] ) );
		check( 'A8 masked account tail kept', '**77' === ( ctx( $ev )['user_account_tail'] ?? null ) );
		check( 'A8 merchant message and order note carry no personal data or secrets', [] === leaked( [ $r, $notes ], array_merge( PERSONAL, [ APICODE, ACCOUNT, $pc ] ) ) );
	} );
	guarded( 'A9 not sent', function () {
		reset_world(); $s = new S(); $s->account = '';
		[ $r, $n, $ev ] = create( resp( doc_s() ), [], $s );
		check( 'A9 not sent: no request and no log', 0 === $n && [] === $ev && 'provider_failed' === ( $r['outcome'] ?? null ) );
	} );

	// ── B. 明確拒絕與事實句 ──
	guarded( 'B definite rejection', function () use ( &$all_messages, &$all_notes ) {
		reset_world();
		[ $r, $n, $ev, $notes ] = create( resp( real_f() ) );
		$all_messages[] = $r['message'] ?? ''; $all_notes = array_merge( $all_notes, $notes );
		check( 'B1 F with ErrorMsg and every number empty is a definite rejection', definite( $r ) && 'PayNow 回覆：會員額度不足' === ( $r['message'] ?? null ) && 1 === $n );
		check( 'B1 order note unchanged for a definite rejection', 1 === count( $notes ) && '建立物流單失敗：會員額度不足' === ( $notes[0][2]['message'] ?? null ) );
		foreach ( [ 'another orderno' => real_f( [ 'orderno' => 'EC20991231999' ] ), 'another OrderNo key' => [ 'Status' => 'F', 'ErrorMsg' => '會員額度不足', 'OrderNo' => 'EC20991231999' ], 'uppercase ORDERNO of another order' => [ 'Status' => 'F', 'ErrorMsg' => '會員額度不足', 'ORDERNO' => 'EC20991231999' ], 'array orderno' => real_f( [ 'orderno' => [ ORDER_NO ] ] ), 'no orderno' => [ 'Status' => 'F', 'ErrorMsg' => '會員額度不足' ] ] as $label => $body ) {
			[ $r ] = create( resp( $body ) );
			$all_messages[] = $r['message'] ?? '';
			check( 'B2 F with ' . $label . ' and every number empty is a definite rejection', definite( $r ) && 'PayNow 回覆：會員額度不足' === ( $r['message'] ?? null ) );
		}
		foreach ( [ '請帶入寄件人電子郵件', '門市不存在' ] as $msg ) {
			[ $r ] = create( resp( real_f( [ 'ErrorMsg' => $msg ] ) ) );
			check( 'B2 F reason "' . $msg . '" is a definite rejection', definite( $r ) && 'PayNow 回覆：' . $msg === ( $r['message'] ?? null ) );
		}
	} );
	guarded( 'B3 numbers', function () use ( &$all_messages, &$all_notes ) {
		reset_world();
		$cases = [
			'LogisticNumber' => [ [ 'LogisticNumber' => 'LN0001' ], '物流單號 LN0001' ],
			'paymentno' => [ [ 'paymentno' => 'P0001' ], '貨運編號 P0001' ],
			'validationno' => [ [ 'validationno' => 'V0001' ], '驗證碼 V0001' ],
			'ShipmentNo' => [ [ 'ShipmentNo' => 'SN0001' ], 'ShipmentNo SN0001' ],
			'uppercase PAYMENTNO' => [ [ 'PAYMENTNO' => 'P0002' ], '貨運編號 P0002' ],
			'two numbers' => [ [ 'paymentno' => 'P0003', 'validationno' => 'V0003' ], '貨運編號 P0003、驗證碼 V0003' ],
			'boolean ShipmentNo' => [ [ 'ShipmentNo' => false ], 'ShipmentNo' ],
		];
		foreach ( $cases as $label => [ $override, $detail ] ) {
			[ $r, $n, $ev, $notes ] = create( resp( real_f( $override ) ) );
			$all_messages[] = $r['message'] ?? ''; $all_notes = array_merge( $all_notes, $notes );
			check( 'B3 F with ' . $label . ' is not a rejection and the message names what came back', indeterminate( $r ) && 1 === $n && 'PayNow 回覆：會員額度不足（回覆帶有' . $detail . '）' === ( $r['message'] ?? null ) );
		}
		[ $r, $n, $ev, $notes ] = create( resp( real_f( [ 'paymentno' => 'P0001' ] ) ) );
		check( 'B3 order note states the facts for F with a number', 1 === count( $notes ) && '建立物流單時 PayNow 回覆：會員額度不足（回覆帶有貨運編號 P0001）' === ( $notes[0][2]['message'] ?? null ) );
	} );
	guarded( 'B4 duplicate', function () use ( &$all_messages, &$all_notes ) {
		reset_world();
		foreach ( [ '訂單編號重複', '此訂單編號已存在', 'Duplicate OrderNo' ] as $msg ) {
			[ $r, $n, $ev, $notes ] = create( resp( real_f( [ 'ErrorMsg' => $msg ] ) ) );
			$all_messages[] = $r['message'] ?? ''; $all_notes = array_merge( $all_notes, $notes );
			check( 'B4 F "' . $msg . '" stays indeterminate with a factual sentence', indeterminate( $r ) && 'PayNow 回覆：' . $msg . '（PayNow 表示這個訂單編號已有物流單）' === ( $r['message'] ?? null ) );
		}
		[ $r ] = create( resp( real_f( [ 'ReturnMsg' => '訂單編號重複' ] ) ) );
		check( 'B4 duplicate wording in ReturnMsg also stays indeterminate', indeterminate( $r ) && 'PayNow 回覆：會員額度不足（PayNow 表示這個訂單編號已有物流單）' === ( $r['message'] ?? null ) );
	} );
	guarded( 'B5 other failures', function () use ( &$all_messages, &$all_notes ) {
		reset_world();
		[ $r, $n, $ev, $notes ] = create( resp( [ 'Status' => 'F' ] ) );
		$all_messages[] = $r['message'] ?? ''; $all_notes = array_merge( $all_notes, $notes );
		check( 'B5 F without a reason says so plainly', indeterminate( $r ) && 'PayNow 回覆失敗，沒有提供原因。' === ( $r['message'] ?? null ) && '建立物流單時 PayNow 回覆失敗，沒有提供原因。' === ( $notes[0][2]['message'] ?? null ) );
		[ $r ] = create( resp( [ 'Status' => 'S', 'orderno' => ORDER_NO ] ) );
		$all_messages[] = $r['message'] ?? '';
		check( 'B6 S without LogisticNumber says what PayNow returned', indeterminate( $r ) && 'PayNow 回覆狀態 S，但沒有物流單號。' === ( $r['message'] ?? null ) );
		[ $r ] = create( resp( doc_s( [ 'orderno' => 'EC20991231999' ] ) ) );
		check( 'B6 success with another order number stays indeterminate (unchanged message)', indeterminate( $r ) && '物流回覆的訂單編號不符。' === ( $r['message'] ?? null ) );
	} );
	guarded( 'B7 no ambiguous wording', function () use ( &$all_messages, &$all_notes ) {
		$texts = array_merge( $all_messages, array_map( static fn( $e ) => (string) ( $e[2]['message'] ?? '' ), $all_notes ) );
		$bad = array_values( array_filter( $texts, static function ( $t ) { foreach ( FORBIDDEN_PHRASES as $p ) { if ( str_contains( $t, $p ) ) { return true; } } return false; } ) );
		if ( [] !== $bad ) { echo 'DIAG ambiguous texts: ' . count( $bad ) . "\n"; }
		check( 'B7 no merchant message or order note asks to check PayNow or says it cannot confirm', count( $texts ) >= 20 && [] === $bad );
		$source = (string) file_get_contents( $GLOBALS['root'] . '/src/Shipping/Paynow/YSPaynowShippingRequester.php' );
		check( 'B7 requester source no longer has the ambiguous sentences', ! str_contains( $source, '無法確認 PayNow 沒有建立物流單' ) && ! str_contains( $source, '請到 PayNow 後台核對' ) && ! str_contains( $source, '請先到 PayNow 後台核對' ) && ! str_contains( $source, 'PayNow 連線未完成' ) );
		// R3：查詢、取消的訊息也不再有「未確認」「請核對」。
		check( 'B7 requester source has no "未確認" or "請核對" anywhere (create, query and cancel)', ! str_contains( $source, '未確認' ) && ! str_contains( $source, '請核對' ) );
	} );

	// ── C. 送出的 OrderNo 就是核心給的 merchant_trade_no ──
	guarded( 'C OrderNo', function () {
		reset_world();
		foreach ( [ 'EC20261210001', 'EC20261210001-1', 'EC20261210001-2' ] as $no ) {
			[ $r, $n ] = create( resp( doc_s( [ 'orderno' => $no ] ) ), [ 'merchant_trade_no' => $no ] );
			$p = sent_params();
			check( 'C1 OrderNo ' . $no . ' is sent as given and used in PassCode', true === ( $r['success'] ?? null ) && $no === ( $p['OrderNo'] ?? null ) && P::pass_code( ACCOUNT, $no, '360', APICODE ) === ( $p['PassCode'] ?? null ) && $no === ( $r['merchant_trade_no'] ?? null ) );
		}
		$src = '';
		foreach ( new RecursiveIteratorIterator( new RecursiveDirectoryIterator( $GLOBALS['root'] . '/src', FilesystemIterator::SKIP_DOTS ) ) as $f ) { if ( str_ends_with( (string) $f, '.php' ) ) { $src .= (string) file_get_contents( (string) $f ); } }
		check( 'C2 add-on source has no hard-coded YSL prefix', ! str_contains( $src, "'YSL" ) && ! str_contains( $src, '"YSL' ) );
	} );

	// ── D. 核心 filter：從外掛記錄補正物流卡的失敗原因 ──
	guarded( 'D filter exists', function () {
		check( 'D0 filter class and static filter() exist', class_exists( FILTER_CLASS ) && method_exists( FILTER_CLASS, 'filter' ) && ( new \ReflectionMethod( FILTER_CLASS, 'filter' ) )->isStatic() );
		$plugin = (string) file_get_contents( $GLOBALS['root'] . '/src/Plugin.php' );
		check( 'D0 plugin registers the core filter with three arguments', 1 === preg_match( "/add_filter\(\s*'ys_ec_shipment_failure_reason',\s*\[\s*YSPaynowFailureReason::class,\s*'filter'\s*\],\s*10,\s*3\s*\)/", $plugin ) );
		$all = '';
		foreach ( new RecursiveIteratorIterator( new RecursiveDirectoryIterator( $GLOBALS['root'] . '/src', FilesystemIterator::SKIP_DOTS ) ) as $f ) { if ( str_ends_with( (string) $f, '.php' ) ) { $all .= (string) file_get_contents( (string) $f ); } }
		check( 'D0 add-on never applies the filter itself (old core without the filter: nothing runs)', ! preg_match( "/apply_filters\(\s*'ys_ec_shipment_failure_reason'/", $all ) );
	} );
	guarded( 'D legacy logs', function () {
		reset_world(); $db = $GLOBALS['wpdb'];
		$db->add_log( 6, LEGACY_MESSAGE, legacy_log( [ 'paynow_status' => 'F', 'paynow_error_code' => '', 'paynow_error_msg' => '會員額度不足', 'paynow_return_msg' => '', 'response_fields' => [ 'Status', 'ErrorMsg' ] ] ) );
		check( 'D1 1.1.16-style log with paynow_error_msg -> PayNow 回覆：{訊息}', 'PayNow 回覆：會員額度不足' === reason_for( 'PayNow 回覆：會員額度不足', 6, attempt( [ 'note' => 'PayNow 回覆：會員額度不足' ] ) ) );
		reset_world(); $db = $GLOBALS['wpdb'];
		$db->add_log( 5, LEGACY_MESSAGE, legacy_log( [ 'order_id' => 5, 'paynow_status' => 'F', 'paynow_error_msg' => '請帶入寄件人電子郵件' ] ) );
		check( 'D2 1.1.15-style log on order 5 -> PayNow 回覆：請帶入寄件人電子郵件', 'PayNow 回覆：請帶入寄件人電子郵件' === reason_for( 'PayNow 未確認物流單建立成功。', 5, attempt( [ 'order_id' => 5, 'note' => 'PayNow 未確認物流單建立成功。' ] ) ) );
		reset_world(); $db = $GLOBALS['wpdb'];
		$db->add_log( 6, LEGACY_MESSAGE, legacy_log( [ 'paynow_status' => 'F', 'paynow_error_msg' => '會員額度不足', 'numbers_present' => [ 'LogisticNumber' => false, 'paymentno' => true, 'validationno' => false, 'ShipmentNo' => false ] ] ) );
		check( 'D3 1.1.19-style log with a number flag drops the ambiguous hint and names the number', 'PayNow 回覆：會員額度不足（回覆帶有貨運編號）' === reason_for( 'PayNow 回覆：會員額度不足（無法確認 PayNow 沒有建立物流單，請先到 PayNow 後台核對）', 6, attempt() ) );
		reset_world(); $db = $GLOBALS['wpdb'];
		$db->add_log( 6, LEGACY_MESSAGE, legacy_log( [ 'paynow_status' => 'F', 'paynow_error_msg' => '訂單編號重複' ] ) );
		check( 'D3 legacy duplicate log -> factual duplicate sentence', 'PayNow 回覆：訂單編號重複（PayNow 表示這個訂單編號已有物流單）' === reason_for( 'x', 6, attempt() ) );
		reset_world(); $db = $GLOBALS['wpdb'];
		$db->add_log( 6, LEGACY_MESSAGE, legacy_log( [ 'reason' => 'transport_error', 'transport_code' => 'http_request_failed', 'transport_message' => 'cURL error 28: Operation timed out after 45001 milliseconds', 'http_status' => null, 'content_type' => null ] ) );
		check( 'D5 legacy transport log -> PayNow 沒有回應（連線逾時）', 'PayNow 沒有回應（連線逾時）' === reason_for( 'PayNow 連線未完成，請核對物流單狀態後再操作。', 6, attempt() ) );
		reset_world(); $db = $GLOBALS['wpdb'];
		$db->add_log( 6, LEGACY_MESSAGE, legacy_log( [ 'reason' => 'http_status', 'http_status' => 502, 'content_type' => 'text/html', 'body_excerpt' => 'Bad Gateway' ] ) );
		check( 'D5 legacy HTTP 502 log -> PayNow 回覆 HTTP 502', 'PayNow 回覆 HTTP 502' === reason_for( 'x', 6, attempt() ) );
		reset_world(); $db = $GLOBALS['wpdb'];
		$db->add_log( 6, LEGACY_MESSAGE, legacy_log( [ 'reason' => 'non_json', 'content_type' => 'text/html', 'body_excerpt' => 'Runtime Error' ] ) );
		check( 'D5 legacy non-JSON log -> shows the excerpt', 'PayNow 回覆的內容不是預期的格式：Runtime Error' === reason_for( 'PayNow 未確認物流單建立成功。', 6, attempt() ) );
		reset_world(); $db = $GLOBALS['wpdb'];
		$db->add_log( 6, LEGACY_MESSAGE, legacy_log( [ 'reason' => 'missing_logistic_number', 'paynow_status' => 'S' ] ) );
		check( 'D5 legacy S-without-number log -> factual sentence', 'PayNow 回覆狀態 S，但沒有物流單號。' === reason_for( 'PayNow 未確認物流單建立成功。', 6, attempt() ) );
		reset_world(); $db = $GLOBALS['wpdb'];
		$db->add_log( 6, LEGACY_MESSAGE, legacy_log( [ 'paynow_status' => 'F' ] ) );
		check( 'D5 legacy F-without-reason log -> says no reason was given', 'PayNow 回覆失敗，沒有提供原因。' === reason_for( 'x', 6, attempt() ) );
	} );
	guarded( 'D4 new logs round trip', function () {
		$cases = [ 'definite' => resp( real_f() ), 'numbers' => resp( real_f( [ 'paymentno' => 'P0001' ] ) ), 'duplicate' => resp( real_f( [ 'ErrorMsg' => '訂單編號重複' ] ) ), 'no reason' => resp( [ 'Status' => 'F' ] ), 'S without number' => resp( [ 'Status' => 'S' ] ), 'non-JSON' => resp( 'oops', 200, 'text/plain' ), 'HTTP 503' => resp( 'x', 503 ), 'transport' => new WP_Error( 'http_request_failed', 'cURL error 28: timed out' ) ];
		foreach ( $cases as $label => $reply ) {
			reset_world();
			[ $r, $n, $ev ] = create( $reply );
			$GLOBALS['wpdb']->add_log( 6, (string) ( $ev[0][1][1] ?? '' ), ctx( $ev ) );
			check( 'D4 ' . $label . ': filter returns exactly what the merchant saw at creation', '' !== (string) ( $r['message'] ?? '' ) && ( $r['message'] ?? null ) === reason_for( 'core default', 6, attempt( [ 'note' => (string) ( $r['message'] ?? '' ) ] ) ) );
		}
	} );
	guarded( 'D no log', function () {
		reset_world();
		check( 'D6 no log and the 1.1.14 note -> PayNow received and replied, old version kept no reply', 'PayNow 已收到建單請求並回覆，但當時的外掛版本沒有記下回覆內容。' === reason_for( 'PayNow 未確認物流單建立成功。', 4, attempt( [ 'order_id' => 4, 'note' => 'PayNow 未確認物流單建立成功。' ] ) ) );
		check( 'D6 note read from the reason when the attempt has no note', 'PayNow 已收到建單請求並回覆，但當時的外掛版本沒有記下回覆內容。' === reason_for( 'PayNow 未確認物流單建立成功。', 4, attempt( [ 'order_id' => 4, 'note' => '' ] ) ) );
		// R3：1.1.19 以前連線失敗與 HTTP 不是 200 都寫這句，沒有記錄就分不出是哪一種，兩種都寫出來，不說成一定沒有回應。
		check( 'D7 no log and the old connection note -> no response or a non-200 HTTP reply, old version kept no detail', 'PayNow 沒有回應，或回覆的 HTTP 狀態不是 200（當時的外掛版本沒有記下是哪一種）' === reason_for( 'PayNow 連線未完成，請核對物流單狀態後再操作。', 4, attempt( [ 'order_id' => 4, 'note' => 'PayNow 連線未完成，請核對物流單狀態後再操作。' ] ) ) );
		check( 'D8 no log and any other note -> reason unchanged', '供應商結果已返回' === reason_for( '供應商結果已返回', 4, attempt( [ 'order_id' => 4, 'note' => '供應商結果已返回' ] ) ) );
	} );
	guarded( 'D matching', function () {
		reset_world(); $db = $GLOBALS['wpdb'];
		$db->add_log( 6, LEGACY_MESSAGE, legacy_log( [ 'order_no' => 'EC20261209006-1', 'paynow_status' => 'F', 'paynow_error_msg' => '別次建單的原因' ] ) );
		check( 'D9 log of another attempt (different order_no) is not used', 'PayNow 已收到建單請求並回覆，但當時的外掛版本沒有記下回覆內容。' === reason_for( 'PayNow 未確認物流單建立成功。', 6, attempt( [ 'note' => 'PayNow 未確認物流單建立成功。' ] ) ) );
		$db->add_log( 6, LEGACY_MESSAGE, legacy_log( [ 'paynow_status' => 'F', 'paynow_error_msg' => '較舊' ] ) );
		$db->add_log( 6, 'PayNow 查詢物流單：成功。', [ 'event' => 'get_order_info', 'order_id' => 6, 'order_no' => ORDER_NO ] );
		$db->add_log( 6, LEGACY_MESSAGE, legacy_log( [ 'paynow_status' => 'F', 'paynow_error_msg' => '較新' ] ) );
		$db->add_log( 7, LEGACY_MESSAGE, legacy_log( [ 'order_id' => 7, 'paynow_status' => 'F', 'paynow_error_msg' => '別張訂單' ] ) );
		$db->add_log( 6, LEGACY_MESSAGE, legacy_log( [ 'paynow_status' => 'F', 'paynow_error_msg' => '別的頻道' ] ), 'shipping_handler' );
		check( 'D10 newest matching create log of this order wins; other orders, channels and query logs ignored', 'PayNow 回覆：較新' === reason_for( 'x', 6, attempt() ) );
		reset_world(); $db = $GLOBALS['wpdb'];
		[ $r, $n, $ev ] = create( resp( doc_s() ) );
		$db->add_log( 6, (string) ( $ev[0][1][1] ?? '' ), ctx( $ev ) );
		check( 'D18 a successful create log leaves the reason unchanged', 'core default' === reason_for( 'core default', 6, attempt() ) );
	} );
	guarded( 'D scope', function () {
		reset_world(); $db = $GLOBALS['wpdb'];
		$db->add_log( 6, LEGACY_MESSAGE, legacy_log( [ 'paynow_status' => 'F', 'paynow_error_msg' => '會員額度不足' ] ) );
		check( 'D11 non-PayNow attempt: reason unchanged and no log query', 'ECPay default' === reason_for( 'ECPay default', 6, attempt( [ 'shipping_method' => 'ys_ec_ecpay_ship_711', 'provider' => 'ecpay' ] ) ) && 0 === $db->log_selects() );
		check( 'D11 PayNow provider but another method id: reason unchanged', 'other default' === reason_for( 'other default', 6, attempt( [ 'shipping_method' => 'ys_ec_hct_home', 'provider' => 'paynow' ] ) ) && 0 === $db->log_selects() );
		\YangSheep\Ecommerce\Models\YSOrder::$orders = [ 6 => [ 'shipping_method_id' => 'ys_ec_paynow_ship_family' ], 8 => [ 'shipping_method_id' => 'ys_ec_ecpay_ship_711' ] ];
		check( 'D12 attempt without method or provider: falls back to the PayNow order', 'PayNow 回覆：會員額度不足' === reason_for( 'x', 6, attempt( [ 'shipping_method' => '', 'provider' => '' ] ) ) );
		$before = $db->log_selects();
		check( 'D12 attempt without method or provider on a non-PayNow order: unchanged', 'y' === reason_for( 'y', 8, attempt( [ 'order_id' => 8, 'shipping_method' => '', 'provider' => '' ] ) ) && $before === $db->log_selects() );
		check( 'D16 attempt given as an array works the same', 'PayNow 回覆：會員額度不足' === reason_for( 'x', 6, (array) attempt() ) );
		check( 'D17 missing or foreign attempt / order id leaves the reason unchanged', 'x' === call_user_func( [ FILTER_CLASS, 'filter' ], 'x' ) && 'x' === reason_for( 'x', 0, attempt() ) && 'x' === reason_for( 'x', 9, attempt() ) && 'x' === reason_for( 'x', 6, 'not-an-attempt' ) );
		check( 'D17 non-string reason passes through untouched', [ 'a' ] === call_user_func( [ FILTER_CLASS, 'filter' ], [ 'a' ], 6, attempt() ) );
		reset_world(); $db = $GLOBALS['wpdb']; $db->logs_table = false;
		$db->add_log( 6, LEGACY_MESSAGE, legacy_log( [ 'paynow_status' => 'F', 'paynow_error_msg' => '會員額度不足' ] ) );
		check( 'D13 logs table missing: reason unchanged (note fallback still applies) and no select on the table', 'z' === reason_for( 'z', 6, attempt() ) && 0 === $db->log_selects() );
		reset_world(); $db = $GLOBALS['wpdb']; $db->throw = true;
		check( 'D14 database error: reason unchanged, no exception', 'z' === reason_for( 'z', 6, attempt() ) );
		reset_world(); $db = $GLOBALS['wpdb']; $db->null_results = true;
		check( 'D14 select returns null: reason unchanged', 'z' === reason_for( 'z', 6, attempt() ) );
		reset_world(); $db = $GLOBALS['wpdb'];
		$evil = "EC1' OR '1'='1";
		$db->add_log( 6, LEGACY_MESSAGE, legacy_log( [ 'order_no' => $evil, 'paynow_status' => 'F', 'paynow_error_msg' => '會員額度不足' ] ) );
		$out = reason_for( 'x', 6, attempt( [ 'merchant_trade_no' => $evil ] ) );
		$sqls = array_map( static fn( $p ) => (string) $p[0], $db->prepared );
		$raw = array_filter( $db->queries, static fn( $q ) => ! is_array( $q[1] ) );
		check( 'D15 every query goes through prepare with placeholders; the order number never enters SQL', 'PayNow 回覆：會員額度不足' === $out && [] === $raw && [] === array_filter( $sqls, static fn( $s ) => str_contains( $s, 'EC1' ) || str_contains( $s, "'6'" ) ) && in_array( true, array_map( static fn( $s ) => str_contains( $s, 'order_id = %d' ), $sqls ), true ) );
	} );

	// ── E. 查詢與取消也記結果摘要 ──
	guarded( 'E query', function () {
		reset_world();
		$GLOBALS['responses'] = [ resp( [ 'LogisticNumber' => 'LOG-42', 'sno' => '1', 'Logistic_Serviece' => '01', 'Status' => '0', 'Delivery_Status' => '配送中', 'PayNowLogisticCode' => '4000', 'Detail_Status_Description' => '運送中', 'paymentno' => 'PAY-42', 'ErrorMsg' => '', 'Receiver_Name' => '合成收件人甲', 'Receiver_Phone' => '0912345678' ] ) ];
		$r = ( new R( new S() ) )->query_status( 'LOG-42', [ 'label_id' => 1, 'order_id' => 42, 'provider' => 'paynow', 'provider_trade_no' => 'LOG-42', 'merchant_trade_no' => 'EC20261209042' ] );
		$ev = L::$events; $c = ctx( $ev );
		check( 'E1 query success unchanged and one info log', true === ( $r['success'] ?? null ) && '4000' === ( $r['status'] ?? null ) && 1 === count( $ev ) && 'info' === ( $ev[0][0] ?? '' ) && 'paynow_shipping' === ( $ev[0][1][0] ?? '' ) );
		check( 'E1 query log: event, order id, order number, logistic number, HTTP status', 'get_order_info' === ( $c['event'] ?? null ) && 42 === ( $c['order_id'] ?? null ) && 'EC20261209042' === ( $c['order_no'] ?? null ) && 'LOG-42' === ( $c['logistic_number'] ?? null ) && 200 === ( $c['http_status'] ?? null ) );
		check( 'E1 query log: status fields recorded, personal fields not', '4000' === ( $c['response']['PayNowLogisticCode'] ?? null ) && '配送中' === ( $c['response']['Delivery_Status'] ?? null ) && 'PAY-42' === ( $c['response']['paymentno'] ?? null ) && [] === leaked( $ev, [ '合成收件人甲', '0912345678' ] ) && ! isset( $c['response']['Receiver_Name'] ) );
		reset_world();
		$GLOBALS['responses'] = [ resp( [ 'ErrorMsg' => '查無此物流單', 'Status' => '1' ] ) ];
		$r = ( new R( new S() ) )->query_status( 'LOG-42', [ 'order_id' => 42, 'provider_trade_no' => 'LOG-42', 'merchant_trade_no' => 'EC20261209042' ] );
		check( 'E2 query failure logged as a warning with the PayNow message', false === ( $r['success'] ?? null ) && 1 === count( L::$events ) && 'warning' === ( L::$events[0][0] ?? '' ) && '查無此物流單' === ( ctx( L::$events )['response']['ErrorMsg'] ?? null ) );
		reset_world();
		$GLOBALS['responses'] = [ new WP_Error( 'http_request_failed', 'cURL error 28: timed out' ) ];
		$r = ( new R( new S() ) )->query_status( 'LOG-42', [ 'order_id' => 42, 'provider_trade_no' => 'LOG-42' ] );
		check( 'E3 query without a response: message and log say PayNow did not respond', 'PayNow 沒有回應（連線逾時）' === ( $r['message'] ?? null ) && 1 === count( L::$events ) && str_contains( (string) ( L::$events[0][1][1] ?? '' ), 'PayNow 沒有回應' ) && '連線逾時' === ( ctx( L::$events )['transport_type'] ?? null ) );
		reset_world();
		$r = ( new R( new S() ) )->query_status( 'LOG-42', [ 'provider_trade_no' => 'OTHER' ] );
		check( 'E3 query refused before sending: no request, no log', 0 === count( $GLOBALS['calls'] ) && [] === L::$events && false === ( $r['success'] ?? null ) );
	} );
	guarded( 'E cancel', function () {
		$label = [ 'id' => 1, 'order_id' => 42, 'provider' => 'paynow', 'provider_trade_no' => 'LOG-42', 'merchant_trade_no' => 'EC20261209042', 'shipping_method' => 'ys_ec_paynow_ship_711', 'logistics_subtype' => '01', 'is_cancelled' => 0, 'status' => 'created', 'raw_response' => json_encode( [ 'OrderNo' => 'EC20261209042', 'TotalAmount' => '360' ] ) ];
		$context = [ 'label_id' => 1, 'order_id' => 42, 'provider' => 'paynow', 'provider_trade_no' => 'LOG-42', 'merchant_trade_no' => 'EC20261209042', 'shipping_method' => 'ys_ec_paynow_ship_711' ];
		$pc = P::pass_code( ACCOUNT, 'EC20261209042', '360', APICODE );
		reset_world(); $GLOBALS['wpdb']->labels = [ $label ];
		$GLOBALS['responses'] = [ resp( [ 'Status' => 'S' ] ) ];
		$r = ( new R( new S() ) )->cancel_order( $context );
		$c = ctx( L::$events );
		check( 'E4 cancel success unchanged and one info log with order and logistic numbers', true === ( $r['success'] ?? null ) && 1 === count( L::$events ) && 'info' === ( L::$events[0][0] ?? '' ) && 'cancel_order' === ( $c['event'] ?? null ) && 42 === ( $c['order_id'] ?? null ) && 'EC20261209042' === ( $c['order_no'] ?? null ) && 'LOG-42' === ( $c['logistic_number'] ?? null ) && 'S' === ( $c['response']['Status'] ?? null ) );
		reset_world(); $GLOBALS['wpdb']->labels = [ $label ];
		$GLOBALS['responses'] = [ resp( '取消成功', 200, 'text/plain' ) ];
		$r = ( new R( new S() ) )->cancel_order( 'LOG-42' );
		check( 'E5 plain-text cancel success logged with the excerpt', true === $r && 1 === count( L::$events ) && '取消成功' === ( ctx( L::$events )['body_excerpt'] ?? null ) && 42 === ( ctx( L::$events )['order_id'] ?? null ) );
		reset_world(); $GLOBALS['wpdb']->labels = [ $label ];
		$GLOBALS['responses'] = [ resp( [ 'Status' => 'F', 'ErrorMsg' => '已出貨無法取消 ' . APICODE . ' ' . $pc ] ) ];
		$r = ( new R( new S() ) )->cancel_order( $context );
		check( 'E6 cancel refused: warning log with the PayNow message, API code and PassCode masked', false === ( $r['success'] ?? null ) && 1 === count( L::$events ) && 'warning' === ( L::$events[0][0] ?? '' ) && str_starts_with( (string) ( ctx( L::$events )['response']['ErrorMsg'] ?? '' ), '已出貨無法取消' ) && [] === leaked( L::$events, [ APICODE, $pc, strtolower( $pc ), ACCOUNT ] ) );
		reset_world();
		$r = ( new R( new S() ) )->cancel_order( $context );
		check( 'E7 cancel with no matching label: nothing sent, one warning log saying so', 0 === count( $GLOBALS['calls'] ) && false === ( $r['success'] ?? null ) && 1 === count( L::$events ) && 'warning' === ( L::$events[0][0] ?? '' ) && 'not_sent' === ( ctx( L::$events )['outcome'] ?? null ) && 42 === ( ctx( L::$events )['order_id'] ?? null ) );
	} );

	// ── F. PayNow API 逾時 30 秒（建單、查詢、取消都一樣） ──
	guarded( 'F timeout', function () {
		reset_world();
		create( resp( doc_s() ) );
		$create = (int) ( $GLOBALS['calls'][0][1]['timeout'] ?? 0 );
		reset_world();
		$GLOBALS['responses'] = [ resp( [ 'LogisticNumber' => 'LOG-42', 'Delivery_Status' => '配送中', 'PayNowLogisticCode' => '4000' ] ) ];
		( new R( new S() ) )->query_status( 'LOG-42', [ 'order_id' => 42, 'provider_trade_no' => 'LOG-42' ] );
		$query = (int) ( $GLOBALS['calls'][0][1]['timeout'] ?? 0 );
		reset_world();
		$GLOBALS['wpdb']->labels = [ [ 'id' => 1, 'order_id' => 42, 'provider' => 'paynow', 'provider_trade_no' => 'LOG-42', 'merchant_trade_no' => 'EC20261209042', 'shipping_method' => 'ys_ec_paynow_ship_711', 'logistics_subtype' => '01', 'is_cancelled' => 0, 'status' => 'created', 'raw_response' => json_encode( [ 'TotalAmount' => '360' ] ) ] ];
		$GLOBALS['responses'] = [ resp( [ 'Status' => 'S' ] ) ];
		( new R( new S() ) )->cancel_order( 'LOG-42' );
		$cancel = (int) ( $GLOBALS['calls'][0][1]['timeout'] ?? 0 );
		check( 'F1 create, query and cancel requests use a 30-second timeout', [ 30, 30, 30 ] === [ $create, $query, $cancel ] );
	} );

	// ── H. R3：重複字眼看原始回覆、記錄出錯不改判定、HTTP 狀態碼與查詢／取消的字句 ──
	const DUP_FACT = '（PayNow 表示這個訂單編號已有物流單）';
	const LOG_THROW = 'ZZ-LOG-THROW';
	/** 讓組建單記錄時丟例外：DeliverMode 換成哨兵值，記錄組裝對它做 sanitize 時丟出（送出前、成功回傳都不會碰到這個值）。 */
	function break_log_assembly(): void {
		$GLOBALS['filters']['ys_ec_paynow_shipping_create_params'] = static fn( $p ) => array_replace( $p, [ 'DeliverMode' => LOG_THROW ] );
		$GLOBALS['throw_on_text'] = LOG_THROW;
	}
	function cancel_label(): array { return [ 'id' => 1, 'order_id' => 42, 'provider' => 'paynow', 'provider_trade_no' => 'LOG-42', 'merchant_trade_no' => 'EC20261209042', 'shipping_method' => 'ys_ec_paynow_ship_711', 'logistics_subtype' => '01', 'is_cancelled' => 0, 'status' => 'created', 'raw_response' => json_encode( [ 'OrderNo' => 'EC20261209042', 'TotalAmount' => '360' ] ) ]; }
	function cancel_ctx(): array { return [ 'label_id' => 1, 'order_id' => 42, 'provider' => 'paynow', 'provider_trade_no' => 'LOG-42', 'merchant_trade_no' => 'EC20261209042', 'shipping_method' => 'ys_ec_paynow_ship_711' ]; }
	/** 跑一次取消：[結果, 記錄事件]。$order 是訂單 42 的欄位（收件人資料用）。 */
	function cancel( $reply, bool $with_label = true, ?array $order = null ): array {
		reset_world();
		if ( $with_label ) { $GLOBALS['wpdb']->labels = [ cancel_label() ]; }
		if ( null !== $order ) { \YangSheep\Ecommerce\Models\YSOrder::$orders[42] = $order; }
		$GLOBALS['responses'] = [ $reply ];
		$r = ( new R( new S() ) )->cancel_order( cancel_ctx() );
		return [ $r, L::$events ];
	}
	/** 跑一次查詢：[結果, 記錄事件]。 */
	function query( $reply ): array {
		reset_world();
		$GLOBALS['responses'] = [ $reply ];
		$r = ( new R( new S() ) )->query_status( 'LOG-42', [ 'order_id' => 42, 'provider_trade_no' => 'LOG-42', 'merchant_trade_no' => 'EC20261209042' ] );
		return [ $r, L::$events ];
	}
	function has_forbidden( string $text ): bool { foreach ( array_merge( FORBIDDEN_PHRASES, [ '未確認' ] ) as $p ) { if ( str_contains( $text, $p ) ) { return true; } } return false; }

	guarded( 'H1 duplicate from the raw reply', function () {
		reset_world();
		// P1：「重複」在第 200 字以後（記錄的文字截到 200 字，看不到）。
		[ $r, $n, $ev ] = create( resp( real_f( [ 'ErrorMsg' => str_repeat( '甲', 210 ) . '訂單編號重複' ] ) ) );
		check( 'H1 P1 F whose ErrorMsg says 重複 only after 200 characters stays indeterminate and says so', indeterminate( $r ) && 1 === $n && str_ends_with( (string) ( $r['message'] ?? '' ), DUP_FACT ) && 'indeterminate' === ( ctx( $ev )['outcome'] ?? null ) );
		// P2：沒有空白的英文長字串（記錄裡整串被遮成 [redacted]）。
		[ $r, $n, $ev ] = create( resp( real_f( [ 'ErrorMsg' => 'DuplicateOrderNumberAlreadyExists' ] ) ) );
		check( 'H1 P2 F with ErrorMsg DuplicateOrderNumberAlreadyExists stays indeterminate and says so', indeterminate( $r ) && str_ends_with( (string) ( $r['message'] ?? '' ), DUP_FACT ) && 'indeterminate' === ( ctx( $ev )['outcome'] ?? null ) );
		[ $r ] = create( resp( real_f( [ 'ReturnMsg' => str_repeat( 'x ', 120 ) . 'already exists' ] ) ) );
		check( 'H1 duplicate wording after 200 characters of ReturnMsg also stays indeterminate', indeterminate( $r ) && str_ends_with( (string) ( $r['message'] ?? '' ), DUP_FACT ) );
		[ $r, $n, $ev, $notes ] = create( resp( real_f( [ 'ErrorMsg' => str_repeat( '乙', 210 ) ] ) ) );
		check( 'H1 a long ErrorMsg without duplicate wording is still a definite rejection', definite( $r ) && 'PayNow 回覆：' . str_repeat( '乙', 100 ) === ( $r['message'] ?? null ) && '建立物流單失敗：' . str_repeat( '乙', 100 ) === ( $notes[0][2]['message'] ?? null ) );
	} );
	guarded( 'H2 created, log assembly fails', function () {
		reset_world(); break_log_assembly();
		[ $r, $n ] = create( resp( doc_s() ) );
		check( 'H2 success reply: still created with the logistic number when building the log throws', true === ( $r['success'] ?? null ) && 'ABCD123456' === ( $r['label_id'] ?? null ) && 'ABCD123456' === ( $r['provider_trade_no'] ?? null ) && ORDER_NO === ( $r['merchant_trade_no'] ?? null ) && 1 === $n );
	} );
	guarded( 'H2 definite, log assembly fails', function () {
		reset_world(); break_log_assembly();
		[ $r, $n, $ev, $notes ] = create( resp( real_f() ) );
		check( 'H2 definite F: still provider_failed when building the log throws', definite( $r ) && 1 === $n );
		check( 'H2 definite F: factual fixed message and order note, nothing from the reply', 'PayNow 回覆失敗（狀態 F），外掛整理回覆內容時出錯，沒有記下原因。' === ( $r['message'] ?? null ) && 1 === count( $notes ) && '建立物流單時 PayNow 回覆失敗（狀態 F），外掛整理回覆內容時出錯，沒有記下原因。' === ( $notes[0][2]['message'] ?? null ) );
		$c = ctx( $ev );
		check( 'H2 definite F: a short log is still written with the outcome, the message and the order number', 1 === count( $ev ) && 'error' === ( $ev[0][0] ?? '' ) && 'provider_failed' === ( $c['outcome'] ?? null ) && ( $r['message'] ?? null ) === ( $c['result_message'] ?? null ) && ORDER_NO === ( $c['order_no'] ?? null ) && 6 === ( $c['order_id'] ?? null ) && ! array_key_exists( 'response', $c ) );
		check( 'H2 definite F: the short log carries no personal data or secrets', [] === leaked( [ $ev, $r, $notes ], array_merge( PERSONAL, [ APICODE, ACCOUNT ] ) ) );
	} );
	guarded( 'H2 indeterminate, log assembly fails', function () {
		foreach ( [ 'duplicate' => resp( real_f( [ 'ErrorMsg' => '訂單編號重複' ] ) ), 'number' => resp( real_f( [ 'paymentno' => 'P0001' ] ) ), 'no reason' => resp( [ 'Status' => 'F' ] ), 'S without number' => resp( [ 'Status' => 'S', 'orderno' => ORDER_NO ] ), 'non-JSON' => resp( 'oops', 200, 'text/plain' ), 'another order number' => resp( doc_s( [ 'orderno' => 'EC20991231999' ] ) ) ] as $label => $reply ) {
			reset_world(); break_log_assembly();
			[ $r ] = create( $reply );
			check( 'H2 ' . $label . ': still indeterminate when building the log throws, with a non-empty factual message', indeterminate( $r ) && '' !== (string) ( $r['message'] ?? '' ) && ! has_forbidden( (string) ( $r['message'] ?? '' ) ) );
		}
		reset_world(); break_log_assembly();
		[ $r ] = create( resp( 'x', 503 ) );
		check( 'H2 HTTP 503: still indeterminate with the HTTP message when building the log throws', indeterminate( $r ) && 'PayNow 回覆 HTTP 503' === ( $r['message'] ?? null ) );
		reset_world(); break_log_assembly();
		[ $r ] = create( new WP_Error( 'http_request_failed', 'cURL error 28: timed out' ) );
		check( 'H2 timeout: still indeterminate with the no-response message when building the log throws', indeterminate( $r ) && 'PayNow 沒有回應（連線逾時）' === ( $r['message'] ?? null ) );
	} );
	guarded( 'H2 logger throws', function () {
		reset_world(); L::$throw = true;
		[ $r ] = create( resp( doc_s() ) );
		check( 'H2 logger throws on success: still created', true === ( $r['success'] ?? null ) && 'ABCD123456' === ( $r['label_id'] ?? null ) );
		reset_world(); L::$throw = true;
		[ $r ] = create( resp( real_f() ) );
		check( 'H2 logger throws on a definite F: still provider_failed with the PayNow message', definite( $r ) && 'PayNow 回覆：會員額度不足' === ( $r['message'] ?? null ) );
	} );
	guarded( 'H3 HTTP status wording', function () {
		reset_world();
		foreach ( [ 500, 502, 503, 404 ] as $code ) {
			[ $r, $n, $ev ] = create( resp( 'x', $code, 'text/html' ) );
			check( 'H3 create HTTP ' . $code . ': message says PayNow replied with that status, not that it did not respond', indeterminate( $r ) && 'PayNow 回覆 HTTP ' . $code === ( $r['message'] ?? null ) && ! str_contains( (string) ( $ev[0][1][1] ?? '' ), '沒有回應' ) );
		}
		[ $r, $ev ] = query( resp( 'x', 503, 'text/html' ) );
		check( 'H3 query HTTP 503: message and log say PayNow replied HTTP 503; log outcome http_status', 'PayNow 回覆 HTTP 503' === ( $r['message'] ?? null ) && 'http_status' === ( ctx( $ev )['outcome'] ?? null ) && 'PayNow 查詢物流單：PayNow 回覆 HTTP 503' === ( $ev[0][1][1] ?? null ) );
		[ $r, $ev ] = query( new WP_Error( 'http_request_failed', 'cURL error 7: Failed to connect' ) );
		check( 'H3 query cannot connect: no response; log outcome no_response', 'PayNow 沒有回應（無法連線）' === ( $r['message'] ?? null ) && 'no_response' === ( ctx( $ev )['outcome'] ?? null ) );
		[ $r, $ev ] = cancel( resp( 'x', 503, 'text/html' ) );
		check( 'H3 cancel HTTP 503: message and log say PayNow replied HTTP 503; log outcome http_status', false === ( $r['success'] ?? null ) && 'indeterminate' === ( $r['outcome'] ?? null ) && 'PayNow 回覆 HTTP 503' === ( $r['message'] ?? null ) && 'http_status' === ( ctx( $ev )['outcome'] ?? null ) && 'PayNow 取消物流單：PayNow 回覆 HTTP 503' === ( $ev[0][1][1] ?? null ) );
		[ $r, $ev ] = cancel( new WP_Error( 'http_request_failed', 'cURL error 28: timed out' ) );
		check( 'H3 cancel timeout: no response; log outcome no_response', 'PayNow 沒有回應（連線逾時）' === ( $r['message'] ?? null ) && 'no_response' === ( ctx( $ev )['outcome'] ?? null ) );
	} );
	guarded( 'H4 query messages', function () {
		$texts = [];
		[ $r, $ev ] = query( resp( [ 'ErrorMsg' => '查無此物流單', 'Status' => '1' ] ) );
		$texts[] = (string) ( $r['message'] ?? '' );
		check( 'H4 query with ErrorMsg: message is what PayNow replied, and the log says the same', false === ( $r['success'] ?? null ) && 'PayNow 回覆：查無此物流單' === ( $r['message'] ?? null ) && 'PayNow 查詢物流單：PayNow 回覆：查無此物流單' === ( $ev[0][1][1] ?? null ) && ( $r['message'] ?? null ) === ( ctx( $ev )['result_message'] ?? null ) );
		[ $r ] = query( resp( [ 'Status' => 'F', 'LogisticNumber' => 'LOG-42' ] ) );
		$texts[] = (string) ( $r['message'] ?? '' );
		check( 'H4 query F without a reason: says no reason was given', false === ( $r['success'] ?? null ) && 'PayNow 回覆失敗，沒有提供原因。' === ( $r['message'] ?? null ) );
		[ $r ] = query( resp( '<html><body>Runtime Error</body></html>', 200, 'text/html' ) );
		$texts[] = (string) ( $r['message'] ?? '' );
		check( 'H4 query non-JSON: shows what PayNow returned', false === ( $r['success'] ?? null ) && 'PayNow 回覆的內容不是預期的格式：Runtime Error' === ( $r['message'] ?? null ) );
		[ $r ] = query( resp( '' ) );
		$texts[] = (string) ( $r['message'] ?? '' );
		check( 'H4 query empty body: says the reply was empty', false === ( $r['success'] ?? null ) && 'PayNow 回覆的內容是空的。' === ( $r['message'] ?? null ) );
		[ $r, $ev ] = query( resp( [ 'ErrorMsg' => '帳號 ' . ACCOUNT . ' 密碼 ' . APICODE . ' 收件人 0912345678', 'Status' => 'F' ] ) );
		$texts[] = (string) ( $r['message'] ?? '' );
		check( 'H4 query ErrorMsg echoing the account, API code and a phone: masked in the message and the log', str_starts_with( (string) ( $r['message'] ?? '' ), 'PayNow 回覆：帳號 **77' ) && [] === leaked( [ $r, $ev ], [ ACCOUNT, APICODE, '0912345678' ] ) );
		// R4：非 JSON 的前 100 字也要去機密（API 密碼、帳號只留末 2 碼、手機）。
		[ $r, $ev ] = query( resp( 'Runtime Error ' . APICODE . ' 帳號 ' . ACCOUNT . ' 0912345678', 200, 'text/html' ) );
		$texts[] = (string) ( $r['message'] ?? '' );
		check( 'H4 query non-JSON echoing the API code, account and a phone: masked in the message and the log, account shown as **77', str_starts_with( (string) ( $r['message'] ?? '' ), 'PayNow 回覆的內容不是預期的格式：Runtime Error ' ) && str_contains( (string) ( $r['message'] ?? '' ), '**77' ) && [] === leaked( [ $r, $ev ], [ APICODE, ACCOUNT, '0912345678' ] ) );
		[ $r, $ev ] = query( resp( str_repeat( '甲', 95 ) . APICODE . ACCOUNT, 200, 'text/html' ) );
		$texts[] = (string) ( $r['message'] ?? '' );
		check( 'H4 query non-JSON with the API code from character 96: masked before the 100-character cut, no part of it shows', str_starts_with( (string) ( $r['message'] ?? '' ), 'PayNow 回覆的內容不是預期的格式：' . str_repeat( '甲', 95 ) ) && false === stripos( (string) ( $r['message'] ?? '' ), 'syn' ) && [] === leaked( [ $r, $ev ], [ APICODE, ACCOUNT ] ) );
		[ $r ] = query( resp( [ 'LogisticNumber' => 'LOG-42', 'Delivery_Status' => '配送中', 'PayNowLogisticCode' => '4000' ] ) );
		check( 'H4 query success unchanged', true === ( $r['success'] ?? null ) && '4000' === ( $r['status'] ?? null ) );
		check( 'H4 no query message says unconfirmed or asks to check', [] === array_filter( $texts, 'has_forbidden' ) && 7 === count( $texts ) );
	} );
	guarded( 'H5 cancel messages', function () {
		$texts = [];
		$pc = P::pass_code( ACCOUNT, 'EC20261209042', '360', APICODE );
		[ $r, $ev ] = cancel( resp( [ 'Status' => 'F', 'ErrorMsg' => '已出貨無法取消 ' . APICODE . ' ' . $pc ] ) );
		$texts[] = (string) ( $r['message'] ?? '' );
		check( 'H5 cancel refused with ErrorMsg: indeterminate, message is what PayNow replied with secrets masked', false === ( $r['success'] ?? null ) && 'indeterminate' === ( $r['outcome'] ?? null ) && str_starts_with( (string) ( $r['message'] ?? '' ), 'PayNow 回覆：已出貨無法取消' ) && [] === leaked( [ $r ], [ APICODE, $pc, strtolower( $pc ), ACCOUNT ] ) );
		check( 'H5 cancel refused: the log message is the same sentence', 'PayNow 取消物流單：' . ( $r['message'] ?? '' ) === ( $ev[0][1][1] ?? null ) );
		[ $r ] = cancel( resp( [ 'Status' => 'F' ] ) );
		$texts[] = (string) ( $r['message'] ?? '' );
		check( 'H5 cancel F without a reason: says the reply was not a cancellation', 'PayNow 回覆的不是取消成功。' === ( $r['message'] ?? null ) && 'indeterminate' === ( $r['outcome'] ?? null ) );
		[ $r ] = cancel( resp( '已出貨', 200, 'text/plain' ) );
		$texts[] = (string) ( $r['message'] ?? '' );
		check( 'H5 cancel plain-text reply that is not a cancellation: shows what PayNow returned', 'PayNow 回覆：已出貨' === ( $r['message'] ?? null ) );
		[ $r ] = cancel( resp( '' ) );
		$texts[] = (string) ( $r['message'] ?? '' );
		check( 'H5 cancel empty reply: says the reply was empty', 'PayNow 回覆的內容是空的。' === ( $r['message'] ?? null ) );
		[ $r, $ev ] = cancel( resp( [ 'Status' => 'S' ] ), false );
		$texts[] = (string) ( $r['message'] ?? '' );
		check( 'H5 cancel with no matching label: nothing sent and the message says so', 0 === count( $GLOBALS['calls'] ) && '沒有送出（找不到對應的 PayNow 物流單或金額）。' === ( $r['message'] ?? null ) && 'PayNow 取消物流單：沒有送出（找不到對應的 PayNow 物流單或金額）。' === ( $ev[0][1][1] ?? null ) );
		// R4：純文字回覆的前 100 字也要去機密（PassCode、API 密碼、帳號只留末 2 碼）。
		[ $r, $ev ] = cancel( resp( '已出貨 ' . $pc . ' ' . APICODE . ' ' . ACCOUNT, 200, 'text/plain' ) );
		$texts[] = (string) ( $r['message'] ?? '' );
		check( 'H5 cancel plain-text reply echoing the PassCode, API code and account: masked in the message and the log, account shown as **77', str_starts_with( (string) ( $r['message'] ?? '' ), 'PayNow 回覆：已出貨 ' ) && str_contains( (string) ( $r['message'] ?? '' ), '**77' ) && [] === leaked( [ $r, $ev ], [ $pc, strtolower( $pc ), APICODE, ACCOUNT ] ) );
		[ $r ] = cancel( resp( [ 'Status' => 'S' ] ) );
		check( 'H5 cancel success unchanged', true === ( $r['success'] ?? null ) && 'terminal_cancelled' === ( $r['outcome'] ?? null ) && '' === ( $r['message'] ?? null ) );
		check( 'H5 no cancel message says unconfirmed or asks to check', [] === array_filter( $texts, 'has_forbidden' ) && 6 === count( $texts ) );
	} );
	guarded( 'H7 cancel masks the recipient', function () {
		// R4：取消時把這張訂單收件人（與帳單那組、核心解析的收件段）的姓名、電話、地址加進遮罩清單。市話不會被手機規則遮到。
		$order = [ 'total' => 360, 'shipping_name' => '合成收件人丙', 'shipping_phone' => '0223456789', 'shipping_postcode' => '100', 'shipping_city' => '臺北市', 'shipping_district' => '中正區', 'shipping_address' => '合成路一段九號', 'shipping_address2' => '三樓之二',
			'billing_name' => '合成帳單人丁', 'billing_phone' => '0287654321', 'billing_address' => '帳單路十號',
			'_destination' => [ 'source' => 'snapshot', 'type' => 'home', 'recipient_name' => '合成快照收件人戊', 'recipient_phone' => '0377788899', 'postcode' => '300', 'city' => '新竹市', 'district' => '東區', 'address' => '快照街八號', 'address2' => '' ] ];
		$columns = [ '合成收件人丙', '0223456789', '合成路一段九號', '三樓之二', '合成帳單人丁', '0287654321', '帳單路十號' ];
		$snapshot = [ '合成快照收件人戊', '0377788899', '快照街八號' ];
		$echo = '收件人合成收件人丙 0223456789 100臺北市中正區合成路一段九號三樓之二 帳單合成帳單人丁 0287654321 帳單路十號 快照合成快照收件人戊 0377788899 300新竹市東區快照街八號 無法取消';
		[ $r, $ev ] = cancel( resp( [ 'Status' => 'F', 'ErrorMsg' => $echo ] ), true, $order );
		check( 'H7 cancel ErrorMsg echoing the recipient: names, phones and addresses masked in the message and the log', str_starts_with( (string) ( $r['message'] ?? '' ), 'PayNow 回覆：收件人[redacted]' ) && [] === leaked( [ $r, $ev ], array_merge( $columns, $snapshot ) ) && 'indeterminate' === ( $r['outcome'] ?? null ) );
		$shown = (string) ( $r['message'] ?? '' ) . json_encode( $ev, JSON_UNESCAPED_UNICODE );
		check( 'H7 a full address (postcode, city, district, street) is masked as one piece, not just the street', ! str_contains( $shown, '中正區' ) && ! str_contains( $shown, '東區' ) && 0 === preg_match( '/\d{3}\[redacted\]/', $shown ) && str_contains( (string) ( $r['message'] ?? '' ), '[redacted] 帳單' ) );
		[ $r, $ev ] = cancel( resp( $echo, 200, 'text/plain' ), true, $order );
		check( 'H7 cancel plain-text reply echoing the recipient: masked in the message and the log', str_starts_with( (string) ( $r['message'] ?? '' ), 'PayNow 回覆：收件人' ) && [] === leaked( [ $r, $ev ], array_merge( $columns, $snapshot ) ) );
		reset_world(); $GLOBALS['wpdb']->labels = [ cancel_label() ]; \YangSheep\Ecommerce\Models\YSOrder::$orders[42] = $order; \YangSheep\Ecommerce\Services\Shipping\YSOrderDestination::$throw = true;
		$GLOBALS['responses'] = [ resp( [ 'Status' => 'F', 'ErrorMsg' => $echo ] ) ];
		$r = ( new R( new S() ) )->cancel_order( cancel_ctx() );
		check( 'H7 core destination lookup throws: cancel still returns, the order columns are still masked', 'indeterminate' === ( $r['outcome'] ?? null ) && [] === leaked( [ $r, L::$events ], $columns ) );
		[ $r ] = cancel( resp( [ 'Status' => 'F', 'ErrorMsg' => '已出貨無法取消' ] ), true, $order );
		check( 'H7 a reply without recipient data is shown unchanged', 'PayNow 回覆：已出貨無法取消' === ( $r['message'] ?? null ) );
	} );
	guarded( 'H6 decoded reply', function () {
		// R4：判定（重複、有沒有原因）用還原後（%XX、HTML 實體、字面 \uXXXX）、不遮罩、不截斷的文字，和畫面顯示一致。
		reset_world();
		$dup = '訂單編號重複';
		foreach ( [ '%XX' => rawurlencode( $dup ), 'HTML entities' => mb_encode_numericentity( $dup, [ 0x80, 0x10FFFF, 0, 0x1FFFFF ], 'UTF-8' ), 'literal \\uXXXX' => substr( (string) json_encode( $dup ), 1, -1 ) ] as $label => $text ) {
			[ $r, $n, $ev ] = create( resp( real_f( [ 'ErrorMsg' => $text ] ) ) );
			check( 'H6 F whose ErrorMsg is 訂單編號重複 as ' . $label . ': indeterminate, the message shows the decoded reason and the duplicate fact', indeterminate( $r ) && 'PayNow 回覆：訂單編號重複' . DUP_FACT === ( $r['message'] ?? null ) && 'indeterminate' === ( ctx( $ev )['outcome'] ?? null ) );
		}
		[ $r ] = create( resp( real_f( [ 'ReturnMsg' => rawurlencode( '此訂單編號已存在' ) ] ) ) );
		check( 'H6 %XX-encoded duplicate wording in ReturnMsg also stays indeterminate', indeterminate( $r ) && 'PayNow 回覆：會員額度不足' . DUP_FACT === ( $r['message'] ?? null ) );
		// 原文也照看（同 1.1.19）：重複字眼只在角括號裡、還原時被當成標籤拿掉，仍算提到重複。
		[ $r ] = create( resp( real_f( [ 'ErrorMsg' => '會員額度不足 <已存在>' ] ) ) );
		check( 'H6 duplicate wording only in the raw text (inside angle brackets, stripped once decoded) still stays indeterminate', indeterminate( $r ) && 'PayNow 回覆：會員額度不足' . DUP_FACT === ( $r['message'] ?? null ) );
		foreach ( [ '%20%20', '&nbsp;', '&#12288;', '\\u00a0', '%26nbsp%3B', '<br>' ] as $blank ) {
			[ $r, $n, $ev, $notes ] = create( resp( real_f( [ 'ErrorMsg' => $blank ] ) ) );
			check( 'H6 F whose ErrorMsg is only "' . $blank . '" (blank once decoded): no reason, so indeterminate; message and order note say no reason was given', indeterminate( $r ) && 'PayNow 回覆失敗，沒有提供原因。' === ( $r['message'] ?? null ) && '建立物流單時 PayNow 回覆失敗，沒有提供原因。' === ( $notes[0][2]['message'] ?? null ) );
		}
		[ $r, $n, $ev, $notes ] = create( resp( real_f( [ 'ErrorMsg' => rawurlencode( '會員額度不足' ) ] ) ) );
		check( 'H6 F whose ErrorMsg is an encoded reason without duplicate wording: definite, with the decoded reason', definite( $r ) && 'PayNow 回覆：會員額度不足' === ( $r['message'] ?? null ) && '建立物流單失敗：會員額度不足' === ( $notes[0][2]['message'] ?? null ) );
	} );

	// ── G. 本次整合版本號 1.1.24：標頭、常數、README、CHANGELOG 第一筆一致 ──
	guarded( 'G version', function () use ( $root ) {
		$main = (string) file_get_contents( $root . '/ys-cart-paynow.php' );
		$readme = (string) file_get_contents( $root . '/README.md' );
		$changelog = (string) file_get_contents( $root . '/CHANGELOG.md' );
		check( 'G1 plugin header and constant are 1.1.24', 1 === preg_match( '/^ \* Version: 1\.1\.24\r?$/m', $main ) && str_contains( $main, "define( 'YS_CART_PAYNOW_VERSION', '1.1.24' );" ) );
		check( 'G2 README shows v1.1.24', str_contains( $readme, '**v1.1.24 |' ) );
		check( 'G3 CHANGELOG first entry is 1.1.24', 1 === preg_match( '/^## \[([0-9.]+)\]/m', $changelog, $m ) && '1.1.24' === $m[1] );
		check( 'G4 README no longer tells merchants to check the PayNow back office', ! str_contains( $readme, 'PayNow 後台核對' ) && ! str_contains( $readme, '未確認物流單建立成功' ) );
	} );

	echo "v134 paynow reply log and failure reason PASS=$pass FAIL=$fail\n";
	exit( $fail ? 1 : 0 );
}
