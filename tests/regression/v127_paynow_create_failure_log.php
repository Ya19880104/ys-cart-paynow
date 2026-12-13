<?php
/**
 * 建立物流單沒有確認成功時，外掛記錄要寫下 PayNow 回應摘要（HTTP 狀態碼、Content-Type、Status、錯誤代碼與訊息），
 * 但不寫 API 密碼、JsonOrder 密文、PassCode、完整會員帳號（只留末 2 碼）與收件人、寄件人個資。
 * Status F 會顯示去機密的原因；只送一次、不重送、未確認不當成功。離線執行，所有值都是合成值。
 * 用法：php tests/regression/v127_paynow_create_failure_log.php [外掛根目錄]
 */
declare(strict_types=1);

namespace YangSheep\YSCartPaynow\Shipping\Paynow {
	class YSPaynowShipping {
		public string $account = 'synthetic-merchant-77';
		public function get_id(): string { return 'ys_ec_paynow_ship_711'; }
		public function get_service_code(): string { return '01'; }
		public function get_type(): string { return 'cvs'; }
		public function get_user_account(): string { return $this->account; }
		public function get_apicode(): string { return 'Syn14apicode!x'; }
		public function get_api_base_url(): string { return 'https://testlogistic.paynow.com.tw'; }
	}
}
namespace YangSheep\Ecommerce\Models { class YSOrder { public static array $orders = []; public static function find( int $id ): ?object { return isset( self::$orders[ $id ] ) ? (object) self::$orders[ $id ] : null; } } }
namespace YangSheep\Ecommerce\Utils {
	class YSLogger {
		public static array $events = [];
		public static bool $throw = false;
		public static function __callStatic( $n, $a ) { if ( self::$throw ) { throw new \RuntimeException( 'synthetic logger failure' ); } self::$events[] = [ $n, $a ]; }
	}
}
namespace YangSheep\Ecommerce { class YSEcommerce { public static function get_instance() { return new self(); } public function get_setting( $k, $d = '' ) { return 'shipping_paynow_sender_email' === $k ? 'snd@example.invalid' : $d; } } }

namespace {
	define( 'ABSPATH', __DIR__ . '/' );
	define( 'YS_ECOMMERCE_TABLE_PREFIX', 'ys_ec_' );
	class WP_Error { public function __construct( public string $code = '', public string $message = '' ) {} public function get_error_message() { return $this->message; } public function get_error_code() { return $this->code; } }
	$GLOBALS['calls'] = []; $GLOBALS['responses'] = [];
	function __( $s, $d = null ) { return $s; }
	function sanitize_text_field( $v ) { return trim( strip_tags( (string) $v ) ); }
	function wp_json_encode( $v, $f = 0 ) { return json_encode( $v, $f ); }
	function apply_filters( $n, $v, ...$a ) { return $v; }
	function is_wp_error( $v ) { return $v instanceof WP_Error; }
	function wp_remote_request( $u, $a = [] ) { $GLOBALS['calls'][] = [ $u, $a ]; $r = array_shift( $GLOBALS['responses'] ) ?? new WP_Error( 'no_stub', 'No response stub' ); return $r instanceof \Closure ? $r( $u, $a ) : $r; }
	function wp_remote_retrieve_body( $r ) { return $r['body'] ?? ''; }
	function wp_remote_retrieve_response_code( $r ) { return $r['response']['code'] ?? 0; }
	function wp_remote_retrieve_header( $r, $h ) { return $r['headers'][ strtolower( $h ) ] ?? ''; }

	$root = isset( $argv[1] ) ? rtrim( $argv[1], '/\\' ) : dirname( __DIR__, 2 );
	spl_autoload_register( function ( $c ) use ( $root ) { $p = 'YangSheep\\YSCartPaynow\\'; if ( str_starts_with( $c, $p ) ) { $f = $root . '/src/' . str_replace( '\\', '/', substr( $c, strlen( $p ) ) ) . '.php'; if ( is_file( $f ) ) { require $f; } } } );

	use YangSheep\YSCartPaynow\Shipping\Paynow\YSPaynowProtocol as P;
	use YangSheep\YSCartPaynow\Shipping\Paynow\YSPaynowShipping as S;
	use YangSheep\YSCartPaynow\Shipping\Paynow\YSPaynowShippingRequester as R;
	use YangSheep\Ecommerce\Utils\YSLogger as L;

	$pass = 0; $fail = 0;
	function check( string $n, bool $ok ): void { global $pass, $fail; echo ( $ok ? 'PASS ' : 'FAIL ' ) . $n . PHP_EOL; $ok ? ++$pass : ++$fail; }

	const ACCOUNT = 'synthetic-merchant-77';
	const APICODE = 'Syn14apicode!x';
	const ORDER_NO = 'YSLABCDEF0123456789A';
	// 1.1.20 起訊息只寫 PayNow 回了什麼（v134 驗證全部字句）；舊的「未確認物流單建立成功」「連線未完成」不再使用。
	const MSG_MISSING_NUMBER = 'PayNow 回覆狀態 S，但沒有物流單號。';
	const MSG_HTTP_503 = 'PayNow 回覆 HTTP 503';
	const MSG_TIMEOUT = 'PayNow 沒有回應（連線逾時）';
	const MSG_NOT_EXPECTED = 'PayNow 回覆的內容不是預期的格式：';
	// 1.1.19 起 JSON 回應多記 numbers_present（四種編號各自有沒有值，只有 true／false），由 v133 驗證內容。
	// 1.1.20 起改記 event、outcome、response（白名單回覆欄位與值）、transport_type、result_message，不再記 paynow_* 扁平欄位。
	const ALLOWED_CONTEXT = [ 'event', 'outcome', 'reason', 'order_id', 'order_no', 'service', 'deliver_mode', 'user_account_tail', 'empty_fields', 'http_status', 'content_type', 'body_length', 'body_excerpt', 'response', 'response_fields', 'numbers_present', 'transport_code', 'transport_message', 'transport_type', 'result_message' ];
	$personal = [ '合成收件人甲', '0912345678', 'rcv@example.invalid', '合成門市地址九號', '合成寄件人乙', '0987654321', 'snd@example.invalid', '合成寄件地址' ];
	\YangSheep\Ecommerce\Models\YSOrder::$orders = [ 42 => [ 'total' => 150, 'billing_email' => 'rcv@example.invalid', 'cvs_store_id' => 'S001', 'cvs_store_name' => '合成門市', 'cvs_store_addr' => '合成門市地址九號' ] ];
	$input = [ 'order_id' => 42, 'order_number' => 'EC20261208001', 'merchant_trade_no' => ORDER_NO, 'sender_name' => '合成寄件人乙', 'sender_phone' => '0987654321', 'sender_zipcode' => '100', 'sender_address' => '合成寄件地址',
		'receiver_name' => '合成收件人甲', 'receiver_phone' => '0912345678', 'receiver_store_id' => 'S001', 'product_name' => '合成商品', 'product_amount' => 150, 'payment_method' => 'ys_ec_cod', 'collection_mode' => 'collect' ];

	function resp( string $body, int $code = 200, string $type = 'application/json; charset=utf-8' ): array { return [ 'body' => $body, 'response' => [ 'code' => $code ], 'headers' => [ 'content-type' => $type ] ]; }
	/** 跑一次建單，回傳 [回傳值, 送出次數, 記錄事件, 送出的 JsonOrder]。 */
	function run_create( $response, array $input, ?S $shipping = null ): array {
		$GLOBALS['responses'] = [ $response ]; $GLOBALS['calls'] = []; L::$events = [];
		$result = ( new R( $shipping ?? new S() ) )->create_order( $input );
		$sent = end( $GLOBALS['calls'] );
		return [ $result, count( $GLOBALS['calls'] ), L::$events, is_array( $sent ) ? (string) ( $sent[1]['body']['JsonOrder'] ?? '' ) : '' ];
	}
	function ctx_of( array $events ): array { return is_array( $events[0][1][2] ?? null ) ? $events[0][1][2] : []; }
	function no_secrets( string $blob, array $extra = [] ): bool {
		global $personal;
		foreach ( array_merge( [ APICODE, ACCOUNT, 'JsonOrder' ], $personal, $extra ) as $s ) { if ( '' !== $s && str_contains( $blob, $s ) ) { echo 'DIAG leaked marker found' . PHP_EOL; return false; } }
		return true;
	}
	function one_error_event( string $label, array $events ): void {
		check( $label . ': exactly one plugin log event', 1 === count( $events ) );
		check( $label . ': event is an error on channel paynow_shipping', 'error' === ( $events[0][0] ?? '' ) && 'paynow_shipping' === ( $events[0][1][0] ?? '' ) );
		$ctx = ctx_of( $events );
		check( $label . ': context only uses the diagnostic field list', [] !== $ctx && [] === array_diff( array_keys( $ctx ), ALLOWED_CONTEXT ) );
		check( $label . ': context carries order id, order number, service and masked account', 42 === ( $ctx['order_id'] ?? null ) && ORDER_NO === ( $ctx['order_no'] ?? null ) && '01' === ( $ctx['service'] ?? null ) && '01' === ( $ctx['deliver_mode'] ?? null ) && '**77' === ( $ctx['user_account_tail'] ?? null ) );
		check( $label . ': context is JSON-encodable', false !== json_encode( $events, JSON_UNESCAPED_UNICODE ) );
	}

	// 1. Status=F：記下狀態、錯誤代碼、去機密的錯誤訊息。
	$body = json_encode( [ 'Status' => 'F', 'ErrorCode' => 'E01', 'ErrorMsg' => '驗證失敗 apicode=' . APICODE . ' 帳號 ' . ACCOUNT . ' 收件人 合成收件人甲 0912345678 rcv@example.invalid', 'ReturnMsg' => '<b>請洽客服</b>' ], JSON_UNESCAPED_UNICODE );
	[ $r, $n, $ev ] = run_create( resp( $body ), $input );
	check( 'status F: merchant sees redacted reason', false === $r['success'] && str_starts_with( $r['message'], 'PayNow 回覆：驗證失敗' ) && no_secrets( $r['message'] ) );
	check( 'status F: sent exactly once, no resend', 1 === $n );
	one_error_event( 'status F', $ev );
	$ctx = ctx_of( $ev );
	check( 'status F: reason, HTTP status and content type recorded', 'status_f' === ( $ctx['reason'] ?? '' ) && 200 === ( $ctx['http_status'] ?? null ) && 'application/json; charset=utf-8' === ( $ctx['content_type'] ?? '' ) && strlen( $body ) === ( $ctx['body_length'] ?? null ) );
	check( 'status F: Status and error code recorded', 'F' === ( $ctx['response']['Status'] ?? null ) && 'E01' === ( $ctx['response']['ErrorCode'] ?? null ) );
	check( 'status F: error message kept but secrets and personal data removed', str_contains( (string) ( $ctx['response']['ErrorMsg'] ?? '' ), '驗證失敗' ) && str_contains( (string) ( $ctx['response']['ErrorMsg'] ?? '' ), '**77' ) && no_secrets( (string) ( $ctx['response']['ErrorMsg'] ?? '' ) ) );
	check( 'status F: return message recorded without markup', '請洽客服' === ( $ctx['response']['ReturnMsg'] ?? null ) );
	check( 'status F: response field names recorded', [ 'Status', 'ErrorCode', 'ErrorMsg', 'ReturnMsg' ] === ( $ctx['response_fields'] ?? null ) );
	check( 'status F: empty request fields listed by name only', [ 'Remark', 'return_storeid' ] === ( $ctx['empty_fields'] ?? null ) );
	check( 'status F: JSON reply has no raw body excerpt', ! array_key_exists( 'body_excerpt', $ctx ) );
	check( 'status F: whole log has no API code, full account or personal data', no_secrets( (string) json_encode( $ev, JSON_UNESCAPED_UNICODE ) ) );

	// 2. Status=S 但沒有 LogisticNumber。
	[ $r, $n, $ev ] = run_create( resp( '{"Status":"S","ReturnMsg":"ok","orderno":"' . ORDER_NO . '"}' ), $input );
	check( 'missing number: indeterminate with the factual message', $r === [ 'success' => false, 'message' => MSG_MISSING_NUMBER ] && 1 === $n );
	one_error_event( 'missing number', $ev );
	$ctx = ctx_of( $ev );
	check( 'missing number: reason, Status and field names recorded', 'missing_logistic_number' === ( $ctx['reason'] ?? '' ) && 'S' === ( $ctx['response']['Status'] ?? null ) && [ 'Status', 'ReturnMsg', 'orderno' ] === ( $ctx['response_fields'] ?? null ) );

	// 3. HTTP 200 回 HTML：只記長度、Content-Type、去機密後的前 200 字。
	$html = '<!DOCTYPE html><html><head><title>Runtime Error</title><style>.x{color:red}</style><script>var k="' . APICODE . '";</script></head><body><h1>Server Error in Application</h1><p>user ' . ACCOUNT . ' phone 0912345678 mail rcv@example.invalid name 合成收件人甲 store 合成門市地址九號</p>' . str_repeat( '<p>填充說明文字 filler text</p>', 60 ) . '</body></html>';
	[ $r, $n, $ev ] = run_create( resp( $html, 200, 'text/html; charset=utf-8' ), $input );
	check( 'HTML: indeterminate, message shows the redacted start of the reply', false === ( $r['success'] ?? null ) && ! array_key_exists( 'outcome', $r ) && str_starts_with( (string) ( $r['message'] ?? '' ), MSG_NOT_EXPECTED . 'Runtime Error' ) && no_secrets( (string) ( $r['message'] ?? '' ) ) && 1 === $n );
	one_error_event( 'HTML', $ev );
	$ctx = ctx_of( $ev );
	$ex = (string) ( $ctx['body_excerpt'] ?? '' );
	check( 'HTML: reason, length and content type recorded', 'non_json' === ( $ctx['reason'] ?? '' ) && strlen( $html ) === ( $ctx['body_length'] ?? null ) && 'text/html; charset=utf-8' === ( $ctx['content_type'] ?? '' ) && 200 === ( $ctx['http_status'] ?? null ) );
	check( 'HTML: excerpt is at most 200 characters and was cut', 200 === mb_strlen( $ex, 'UTF-8' ) );
	check( 'HTML: excerpt is readable text without markup or script', str_contains( $ex, 'Runtime Error' ) && str_contains( $ex, 'Server Error in Application' ) && ! str_contains( $ex, '<' ) && ! str_contains( $ex, 'color:red' ) );
	check( 'HTML: excerpt keeps the masked account tail only', str_contains( $ex, '**77' ) );
	check( 'HTML: no API code, full account or personal data anywhere in the log', no_secrets( (string) json_encode( $ev, JSON_UNESCAPED_UNICODE ) ) );
	check( 'HTML: no Status or error fields invented', ! array_key_exists( 'response', $ctx ) && ! array_key_exists( 'paynow_status', $ctx ) && ! array_key_exists( 'paynow_error_msg', $ctx ) );

	// 4. JSON 但不是物件（純字串）也算非 JSON 物件。
	[ $r, $n, $ev ] = run_create( resp( '"Error"' ), $input );
	check( 'scalar JSON: unconfirmed and logged as non_json', $r === [ 'success' => false, 'message' => MSG_NOT_EXPECTED . 'Error' ] && 'non_json' === ( ctx_of( $ev )['reason'] ?? '' ) && 1 === count( $ev ) );

	// 5. 回應原樣回顯 JsonOrder 密文（含 urlencode）與 PassCode：都要遮掉。
	$echo = function ( $u, $a ) { $c = (string) $a['body']['JsonOrder']; $pc = P::pass_code( ACCOUNT, ORDER_NO, '150', APICODE ); return resp( json_encode( [ 'Status' => 'F', 'ErrorMsg' => 'bad ' . $c . ' / ' . rawurlencode( $c ) . ' / ' . $pc . ' / ' . strtolower( $pc ) ] ) ); };
	[ $r, $n, $ev, $cipher ] = run_create( $echo, $input );
	$blob = (string) json_encode( $ev, JSON_UNESCAPED_UNICODE );
	$pc = P::pass_code( ACCOUNT, ORDER_NO, '150', APICODE );
	check( 'echo: ciphertext, url-encoded ciphertext and PassCode never logged', '' !== $cipher && no_secrets( $blob, [ $cipher, rawurlencode( $cipher ), substr( $cipher, 0, 32 ), $pc, strtolower( $pc ) ] ) );
	check( 'echo: rejected once with redacted reason', false === $r['success'] && str_starts_with( $r['message'], 'PayNow 回覆：bad ' ) && no_secrets( $r['message'], [ $cipher, P::pass_code( ACCOUNT, ORDER_NO, '150', APICODE ) ] ) && 1 === $n );
	// 5b. HTML 回顯被 urlencode（+ / = 變 %2B %2F %3D）或 JSON 跳脫（\/）切開的密文：片段也不能留下。
	$echo_html = function ( $u, $a ) { $c = (string) $a['body']['JsonOrder']; return resp( '<html><body>v=' . urlencode( $c ) . ' j=' . str_replace( '/', '\\/', $c ) . '</body></html>', 200, 'text/html' ); };
	[ $r, $n, $ev, $cipher ] = run_create( $echo_html, $input );
	$ex = (string) ( ctx_of( $ev )['body_excerpt'] ?? '' );
	$leak = false;
	foreach ( preg_split( '#[+/=]#', $cipher ) ?: [] as $piece ) { if ( strlen( $piece ) >= 8 && str_contains( $ex, $piece ) ) { $leak = true; } }
	check( 'echo HTML: url-encoded or JSON-escaped ciphertext leaves no 8+ character fragment', '' !== $cipher && '' !== $ex && ! $leak );
	// 5c. 決定性檢查：每 10 字就有一個 / 或 + 的合成 base64，經 JSON 跳脫或 urlencode 後，任何 8 字以上的片段都不能留在記錄文字裡。
	$redact = new \ReflectionMethod( R::class, 'diagnostic_text' );
	$synthetic = 'Q1w2E3r4T5/y6U7i8O9p0/A1s2D3f4G5/h6J7k8L9z0/X1c2V3b4N5+m6Q7w8E9r0/Z9x8C7v6B5==';
	foreach ( [ 'JSON-escaped' => str_replace( '/', '\\/', $synthetic ), 'urlencode' => urlencode( $synthetic ), 'rawurlencode' => rawurlencode( $synthetic ) ] as $form => $variant ) {
		$out = (string) $redact->invoke( null, 'echo ' . $variant . ' end', [], '' );
		$frag = array_filter( preg_split( '#[+/=]#', $synthetic ) ?: [], static fn( $p ) => strlen( $p ) >= 8 && str_contains( $out, $p ) );
		check( 'redactor: ' . $form . ' base64 leaves no fragment and keeps surrounding text', [] === $frag && str_starts_with( $out, 'echo ' ) && str_ends_with( $out, ' end' ) );
	}

	// 6. 非 200：記 HTTP 狀態碼與內容摘要，回傳不變。
	[ $r, $n, $ev ] = run_create( resp( '<html><body><h1>Service Unavailable</h1></body></html>', 503, 'text/html' ), $input );
	check( 'HTTP 503: indeterminate with the status code and sent once', $r === [ 'success' => false, 'message' => MSG_HTTP_503 ] && 1 === $n );
	one_error_event( 'HTTP 503', $ev );
	$ctx = ctx_of( $ev );
	check( 'HTTP 503: status code, content type and excerpt recorded', 'http_status' === ( $ctx['reason'] ?? '' ) && 503 === ( $ctx['http_status'] ?? null ) && 'text/html' === ( $ctx['content_type'] ?? '' ) && 'Service Unavailable' === ( $ctx['body_excerpt'] ?? '' ) );

	// 7. 連線錯誤：記錯誤碼與訊息，沒有 HTTP 狀態碼。
	[ $r, $n, $ev ] = run_create( new WP_Error( 'http_request_failed', 'cURL error 28: Operation timed out after 45001 milliseconds' ), $input );
	check( 'transport: indeterminate with the connection error type and sent once', $r === [ 'success' => false, 'message' => MSG_TIMEOUT ] && 1 === $n );
	one_error_event( 'transport', $ev );
	$ctx = ctx_of( $ev );
	check( 'transport: error code and message recorded without HTTP status', 'transport_error' === ( $ctx['reason'] ?? '' ) && 'http_request_failed' === ( $ctx['transport_code'] ?? '' ) && str_contains( (string) ( $ctx['transport_message'] ?? '' ), 'timed out' ) && ! array_key_exists( 'http_status', $ctx ) );

	// 8. 回覆的訂單編號不符。
	[ $r, $n, $ev ] = run_create( resp( '{"Status":"S","LogisticNumber":"LN1","OrderNo":"OTHER1"}' ), $input );
	check( 'order mismatch: return value unchanged', $r === [ 'success' => false, 'message' => '物流回覆的訂單編號不符。' ] && 1 === $n );
	check( 'order mismatch: logged with reason', 1 === count( $ev ) && 'order_no_mismatch' === ( ctx_of( $ev )['reason'] ?? '' ) );

	// 9. 成功也寫一筆 info 記錄（1.1.20 起每次送出都記）。
	[ $r, $n, $ev ] = run_create( resp( '{"Status":"S","LogisticNumber":"LN1"}' ), $input );
	check( 'success: still created and writes one info log', ( $r['success'] ?? false ) && 'LN1' === ( $r['provider_trade_no'] ?? '' ) && 1 === count( $ev ) && 'info' === ( $ev[0][0] ?? '' ) && 'created' === ( ctx_of( $ev )['reason'] ?? '' ) && 'LN1' === ( ctx_of( $ev )['response']['LogisticNumber'] ?? '' ) && 1 === $n );

	// 10. 非 UTF-8 與控制字元。
	[ $r, $n, $ev ] = run_create( resp( "\xff\xfe<html>bad\x00\x07 bytes \xc3</html>", 200, "text/html\r\nX-Injected: 1" ), $input );
	$ctx = ctx_of( $ev );
	check( 'binary body: log stays JSON-encodable and excerpt has no control characters', false !== json_encode( $ev ) && 1 === preg_match( '/^[^\x00-\x1F\x7F]*$/u', (string) ( $ctx['body_excerpt'] ?? "\x00" ) ) && str_contains( (string) ( $ctx['body_excerpt'] ?? '' ), 'bad' ) );
	check( 'binary body: content type has no line breaks', ! preg_match( '/[\r\n]/', (string) ( $ctx['content_type'] ?? "\n" ) ) );

	// 11. 記錄本身失敗也不能改變回傳或流程。
	L::$throw = true;
	try { [ $r, $n ] = run_create( resp( '{"Status":"F","ErrorMsg":"x"}' ), $input ); $threw = false; } catch ( \Throwable $e ) { $threw = true; }
	L::$throw = false;
	check( 'logger failure: create still returns the provider rejection', ! $threw && $r === [ 'success' => false, 'outcome' => 'provider_failed', 'automatic_retry_allowed' => false, 'message' => 'PayNow 回覆：x' ] && 1 === $n );

	// 12. 沒送出（商店設定不完整）就不寫 PayNow 回應記錄。
	$s = new S(); $s->account = '';
	[ $r, $n, $ev ] = run_create( resp( '{"Status":"F"}' ), $input, $s );
	check( 'not sent: no request and no response log', false === ( $r['success'] ?? true ) && 0 === $n && [] === $ev );

	echo "v127 paynow create failure log PASS=$pass FAIL=$fail\n";
	exit( $fail ? 1 : 0 );
}
