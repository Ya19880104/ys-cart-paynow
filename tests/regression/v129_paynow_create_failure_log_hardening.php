<?php
/**
 * 建單失敗回應摘要的去機密補強（1.1.15 審查後）：
 * - 回應把個資用 JSON 的 \uXXXX 形式回顯（例如 ErrorMsg 夾 wp_json_encode($params)）時，先還原成 UTF-8 再比對，記錄裡不能留下任何形式的個資；
 * - 回應整段是 JSON 字串時，用解開後的字串做摘要；
 * - JsonOrder 密文被切成不到 24 字的片段時，長度 8 字以上、而且是本次密文子字串的片段一律遮掉；
 * - 地址去掉郵遞區號前綴的版本也要遮；
 * - request() 一進來就清掉上一筆回應暫存，沒送出的請求不能寫出上一筆的摘要。
 * 回傳值、判定與請求次數都不變。離線執行，所有值都是合成值。
 * 用法：php tests/regression/v129_paynow_create_failure_log_hardening.php [外掛根目錄]
 */
declare(strict_types=1);

namespace YangSheep\YSCartPaynow\Shipping\Paynow {
	class YSPaynowShipping {
		public string $base = 'https://testlogistic.paynow.com.tw';
		public string $type = 'cvs';
		public string $service = '01';
		public function get_id(): string { return 'ys_ec_paynow_ship_711'; }
		public function get_service_code(): string { return $this->service; }
		public function get_type(): string { return $this->type; }
		public function get_user_account(): string { return 'synthetic-merchant-77'; }
		public function get_apicode(): string { return 'Syn14apicode!x'; }
		public function get_api_base_url(): string { return $this->base; }
	}
}
namespace YangSheep\Ecommerce\Models { class YSOrder { public static array $orders = []; public static function find( int $id ): ?object { return isset( self::$orders[ $id ] ) ? (object) self::$orders[ $id ] : null; } } }
namespace YangSheep\Ecommerce\Utils { class YSLogger { public static array $events = []; public static function __callStatic( $n, $a ) { self::$events[] = [ $n, $a ]; } } }
namespace YangSheep\Ecommerce { class YSEcommerce { public static function get_instance() { return new self(); } public function get_setting( $k, $d = '' ) { return 'shop_email' === $k ? 'shop@example.invalid' : $d; } } }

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

	use YangSheep\YSCartPaynow\Shipping\Paynow\YSPaynowShipping as S;
	use YangSheep\YSCartPaynow\Shipping\Paynow\YSPaynowShippingRequester as R;
	use YangSheep\Ecommerce\Utils\YSLogger as L;

	$pass = 0; $fail = 0;
	function check( string $n, bool $ok ): void { global $pass, $fail; echo ( $ok ? 'PASS ' : 'FAIL ' ) . $n . PHP_EOL; $ok ? ++$pass : ++$fail; }

	const MSG_UNCONFIRMED = 'PayNow 未確認物流單建立成功。';
	const PERSONAL_KEYS = [ 'Receiver_Name', 'Receiver_Phone', 'Receiver_Email', 'Receiver_address', 'Sender_Name', 'Sender_Phone', 'Sender_Email', 'Sender_address' ];
	$personal = [ '合成收件人甲', '0912345678', 'rcv@example.invalid', '合成門市地址九號', '合成寄件人乙', '0987654321', '合成寄件地址', '100合成寄件地址' ];
	\YangSheep\Ecommerce\Models\YSOrder::$orders = [ 42 => [ 'total' => 150, 'billing_email' => 'rcv@example.invalid', 'cvs_store_id' => 'S001', 'cvs_store_name' => '合成門市', 'cvs_store_addr' => '合成門市地址九號' ] ];
	$input = [ 'order_id' => 42, 'merchant_trade_no' => 'YSLABCDEF0123456789A', 'sender_name' => '合成寄件人乙', 'sender_phone' => '0987654321', 'sender_zipcode' => '100', 'sender_address' => '合成寄件地址',
		'receiver_name' => '合成收件人甲', 'receiver_phone' => '0912345678', 'receiver_store_id' => 'S001', 'product_name' => '合成商品', 'product_amount' => 150, 'collection_mode' => 'collect' ];

	function resp( string $body, int $code = 200, string $type = 'application/json; charset=utf-8' ): array { return [ 'body' => $body, 'response' => [ 'code' => $code ], 'headers' => [ 'content-type' => $type ] ]; }
	/** 送出的建單參數（解密 JsonOrder；照 PayNow 協定金鑰，與 WC 版相同）。 */
	function sent_params( array $args ): array { $plain = openssl_decrypt( base64_decode( (string) $args['body']['JsonOrder'], true ), 'DES-EDE3', '123456789070828783123456', OPENSSL_NO_PADDING ); return json_decode( rtrim( (string) $plain, "\0" ), true ) ?? []; }
	function run_create( $response, array $input, ?S $shipping = null, ?R $requester = null ): array {
		$GLOBALS['responses'] = [ $response ]; $GLOBALS['calls'] = []; L::$events = [];
		$result = ( $requester ?? new R( $shipping ?? new S() ) )->create_order( $input );
		$sent = end( $GLOBALS['calls'] );
		return [ $result, count( $GLOBALS['calls'] ), L::$events, is_array( $sent ) ? (string) ( $sent[1]['body']['JsonOrder'] ?? '' ) : '' ];
	}
	function ctx_of( array $events ): array { return is_array( $events[0][1][2] ?? null ) ? $events[0][1][2] : []; }
	/** 記錄裡所有字串（含巢狀）。 */
	function strings_of( $value ): array { if ( is_string( $value ) ) { return [ $value ]; } if ( ! is_array( $value ) ) { return []; } $out = []; foreach ( $value as $v ) { $out = array_merge( $out, strings_of( $v ) ); } return $out; }
	/** 個資的原樣與 JSON \uXXXX 形式都不能出現；回傳找到的項目。 */
	function leaks( array $events, array $values ): array {
		$found = [];
		foreach ( strings_of( $events ) as $s ) {
			foreach ( $values as $v ) {
				$escaped = trim( (string) json_encode( $v ), '"' );
				if ( str_contains( $s, $v ) || str_contains( $s, $escaped ) || str_contains( $s, str_replace( '\\', '\\\\', $escaped ) ) ) { $found[] = $v; }
			}
		}
		return array_values( array_unique( $found ) );
	}
	/** 記錄文字裡有沒有任何 8 字長、而且是密文子字串的片段。 */
	function cipher_windows( array $events, string $cipher ): int {
		$hits = 0;
		foreach ( strings_of( $events ) as $s ) { for ( $i = 0, $n = strlen( $s ) - 8; $i <= $n; $i++ ) { if ( false !== strpos( $cipher, substr( $s, $i, 8 ) ) ) { ++$hits; } } }
		return $hits;
	}

	// 1. ErrorMsg 夾個資欄位的 wp_json_encode 明文（中文是 \uXXXX）：還原後要遮掉。
	$personal_first = function ( $u, $a ) { $p = sent_params( $a ); return resp( json_encode( [ 'Status' => 'F', 'ErrorMsg' => 'invalid ' . wp_json_encode( array_intersect_key( $p, array_flip( PERSONAL_KEYS ) ) ) ] ) ); };
	[ $r, $n, $ev ] = run_create( $personal_first, $input );
	$found = leaks( $ev, $personal );
	if ( [] !== $found ) { echo 'DIAG leaked ' . count( $found ) . ' personal value(s)' . PHP_EOL; }
	check( 'unicode-escaped personal echo: no personal data in raw or \\u form', 1 === count( $ev ) && [] === $found );
	check( 'unicode-escaped personal echo: message still readable', str_contains( (string) ( ctx_of( $ev )['paynow_error_msg'] ?? '' ), 'invalid' ) );
	check( 'unicode-escaped personal echo: return value unchanged and sent once', $r === [ 'success' => false, 'message' => MSG_UNCONFIRMED ] && 1 === $n );

	// 2. ErrorMsg 夾整包 wp_json_encode($params) 明文回顯。
	$full_echo = function ( $u, $a ) { return resp( json_encode( [ 'Status' => 'F', 'ErrorMsg' => wp_json_encode( sent_params( $a ) ) ] ) ); };
	[ $r, $n, $ev ] = run_create( $full_echo, $input );
	check( 'full params echo: no personal data, API code or full account in any form', 1 === count( $ev ) && [] === leaks( $ev, array_merge( $personal, [ 'Syn14apicode!x', 'synthetic-merchant-77' ] ) ) );
	// 同一份明文不截 200 字直接過去機密函式：後段欄位也要遮到。
	$GLOBALS['responses'] = []; $GLOBALS['calls'] = []; L::$events = [];
	$redact = new \ReflectionMethod( R::class, 'diagnostic_text' );
	$plain = wp_json_encode( [ 'user_account' => 'synthetic-merchant-77', 'OrderNo' => 'YSLABCDEF0123456789A', 'Receiver_Name' => '合成收件人甲', 'Receiver_Phone' => '0912345678', 'Receiver_Email' => 'rcv@example.invalid', 'Receiver_address' => '合成門市地址九號', 'Sender_Name' => '合成寄件人乙', 'Sender_Phone' => '0987654321', 'Sender_address' => '100合成寄件地址', 'Remark' => '' ] );
	$out = (string) $redact->invoke( null, 'echo ' . $plain, [ '合成收件人甲', '0912345678', 'rcv@example.invalid', '合成門市地址九號', '合成寄件人乙', '0987654321', '100合成寄件地址' ], 'synthetic-merchant-77', 5000 );
	check( 'redactor: \\u-escaped values are decoded before matching, nothing left in any form', [] === leaks( [ $out ], $personal ) && str_contains( $out, 'YSLABCDEF0123456789A' ) );

	// 3. 回應整段是 JSON 字串：用解開後的字串做摘要。
	$json_string = json_encode( '<html><body><p>收件人 合成收件人甲 電話 0912345678 門市 合成門市地址九號</p></body></html>' );
	[ $r, $n, $ev ] = run_create( resp( $json_string ), $input );
	$ex = (string) ( ctx_of( $ev )['body_excerpt'] ?? '' );
	check( 'JSON string body: excerpt is the decoded text with personal data removed', 'non_json' === ( ctx_of( $ev )['reason'] ?? '' ) && str_starts_with( $ex, '收件人 [redacted]' ) && [] === leaks( $ev, $personal ) );
	check( 'JSON string body: return value unchanged', $r === [ 'success' => false, 'message' => MSG_UNCONFIRMED ] && 1 === $n );

	// 4. 密文被切成 9～12 字的片段回顯：8 字以上的密文片段都要遮。
	foreach ( [ 'space-12' => [ 12, ' ' ], 'dash-9' => [ 9, '-' ] ] as $label => [ $size, $sep ] ) {
		$chunks = function ( $u, $a ) use ( $size, $sep ) { $c = (string) $a['body']['JsonOrder']; return resp( json_encode( [ 'Status' => 'F', 'ErrorMsg' => 'Validation ' . implode( $sep, str_split( $c, $size ) ) ] ) ); };
		[ $r, $n, $ev, $cipher ] = run_create( $chunks, $input );
		$hits = cipher_windows( $ev, $cipher );
		if ( $hits > 0 ) { echo "DIAG {$label} cipher windows left={$hits}" . PHP_EOL; }
		check( 'chunked ciphertext (' . $label . '): no 8-character ciphertext fragment left', '' !== $cipher && 1 === count( $ev ) && 0 === $hits );
		check( 'chunked ciphertext (' . $label . '): ordinary words kept', str_starts_with( (string) ( ctx_of( $ev )['paynow_error_msg'] ?? '' ), 'Validation ' ) );
	}

	// 5. 地址去掉郵遞區號前綴也要遮（寄件地址；宅配收件地址）。
	[ $r, $n, $ev ] = run_create( resp( json_encode( [ 'Status' => 'F', 'ErrorMsg' => '寄件地址 合成寄件地址 格式錯誤' ], JSON_UNESCAPED_UNICODE ) ), $input );
	check( 'sender address without postcode is redacted', 1 === count( $ev ) && [] === leaks( $ev, [ '合成寄件地址' ] ) && str_contains( (string) ( ctx_of( $ev )['paynow_error_msg'] ?? '' ), '格式錯誤' ) );
	$home = new S(); $home->type = 'home'; $home->service = '36';
	$home_input = $input; unset( $home_input['receiver_store_id'] ); $home_input['receiver_zipcode'] = '114'; $home_input['receiver_address'] = '合成收件地址七號';
	[ $r, $n, $ev ] = run_create( function ( $u, $a ) { return resp( json_encode( [ 'Status' => 'F', 'ErrorMsg' => '收件地址 合成收件地址七號 無法配送' ], JSON_UNESCAPED_UNICODE ) ); }, $home_input, $home );
	check( 'home delivery: receiver address without postcode is redacted', 1 === count( $ev ) && [] === leaks( $ev, [ '合成收件地址七號' ] ) && str_contains( (string) ( ctx_of( $ev )['paynow_error_msg'] ?? '' ), '無法配送' ) );

	// 6. 同一個 requester：上一筆失敗留下的回應暫存，不能被下一筆「沒送出」的請求拿去寫摘要。
	$shipping = new S(); $requester = new R( $shipping );
	[ $r, $n, $ev ] = run_create( resp( '{"Status":"F","ErrorMsg":"first"}' ), $input, null, $requester );
	check( 'stale state: first failure logged once', 1 === count( $ev ) && 1 === $n );
	$shipping->base = 'https://not-paynow.example.invalid';
	[ $r, $n, $ev ] = run_create( resp( '{"Status":"F","ErrorMsg":"second"}' ), $input, null, $requester );
	check( 'stale state: request not sent with an unknown host', 0 === $n && false === ( $r['success'] ?? true ) );
	check( 'stale state: no summary written from the previous response', [] === $ev );

	echo "v129 paynow create failure log hardening PASS=$pass FAIL=$fail\n";
	exit( $fail ? 1 : 0 );
}
