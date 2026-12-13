<?php
/**
 * 建單失敗回應摘要的去機密補強（1.1.15 審查後）：
 * - 回應把個資用 JSON 的 \uXXXX 形式回顯（例如 ErrorMsg 夾 wp_json_encode($params)）時，先還原成 UTF-8 再比對，記錄裡不能留下任何形式的個資；
 * - 回應整段是 JSON 字串時，用解開後的字串做摘要；
 * - JsonOrder 密文被切成不到 24 字的片段時，長度 8 字以上、而且是本次密文子字串的片段一律遮掉；
 * - 地址去掉郵遞區號前綴的版本也要遮；
 * - request() 一進來就清掉上一筆回應暫存，沒送出的請求不能寫出上一筆的摘要。
 * 外洩判定先把記錄裡任何層數的 \uXXXX（大小寫十六進位都收）還原再比對，並要求遮罩後不得殘留 \u 加 4 碼十六進位；
 * 另有大寫十六進位（.NET 會輸出這種）的輸入，只還原一種大小寫的實作會被抓到。
 * Status F 會顯示去機密的原因，請求次數不變。離線執行，所有值都是合成值。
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

	// 1.1.20 起 JSON 字串、HTML 這類回覆，店家訊息寫出去機密後的回覆開頭；錯誤訊息記在 context.response.ErrorMsg。
	const MSG_NOT_EXPECTED = 'PayNow 回覆的內容不是預期的格式：';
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
	/** 判定用：把文字裡任何層數的 \uXXXX（大小寫十六進位都收）還原成 UTF-8；單獨的代理字元換成 ?。 */
	function decode_escapes( string $s ): string {
		$s = (string) preg_replace( '/\\\\+u([0-9a-fA-F]{4})/', '\\\\u$1', $s );
		return (string) preg_replace_callback( '/(?:\\\\u[0-9a-fA-F]{4})+/', static function ( array $m ): string {
			$d = json_decode( '"' . $m[0] . '"' );
			if ( is_string( $d ) ) { return $d; }
			return (string) preg_replace_callback( '/\\\\u([0-9a-fA-F]{4})/', static function ( array $u ): string { $c = hexdec( $u[1] ); return ( $c >= 0xD800 && $c <= 0xDFFF ) ? '?' : (string) json_decode( '"\\u' . $u[1] . '"' ); }, $m[0] );
		}, $s );
	}
	/** 把 \uxxxx 的十六進位改成大寫（.NET 的 JSON 會輸出這種）。 */
	function upper_hex( string $s ): string { return (string) preg_replace_callback( '/\\\\u([0-9a-fA-F]{4})/', static fn( array $m ): string => '\\u' . strtoupper( $m[1] ), $s ); }
	/** 文字裡殘留的 \u 加 4 碼十六進位（任何層數、任何大小寫）個數。 */
	function residual_escapes( array $strings ): int { $n = 0; foreach ( $strings as $s ) { $n += (int) preg_match_all( '/\\\\u[0-9a-fA-F]{4}/', $s ); } return $n; }
	/** 個資的原樣、JSON \uXXXX 形式，以及把記錄裡的跳脫全部還原後，都不能出現；回傳找到的項目。 */
	function leaks( array $events, array $values ): array {
		$found = [];
		foreach ( strings_of( $events ) as $s ) {
			$decoded = decode_escapes( $s );
			foreach ( $values as $v ) {
				$escaped = trim( (string) json_encode( $v ), '"' );
				if ( str_contains( $s, $v ) || str_contains( $s, $escaped ) || str_contains( $s, str_replace( '\\', '\\\\', $escaped ) ) || str_contains( $decoded, $v ) ) { $found[] = $v; }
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
	check( 'unicode-escaped personal echo: message still readable', str_contains( (string) ( ctx_of( $ev )['response']['ErrorMsg'] ?? '' ), 'invalid' ) );
	check( 'unicode-escaped personal echo: redacted merchant message and sent once', false === $r['success'] && str_starts_with( $r['message'], 'PayNow 回覆：invalid ' ) && [] === leaks( [ $r['message'] ], $personal ) && 1 === $n );
	check( 'unicode-escaped personal echo: no \\u escape left after redaction', 1 === count( $ev ) && 0 === residual_escapes( strings_of( $ev ) ) );

	// 1U. 同樣的個資回顯，但 \u 後面的十六進位是大寫（.NET 風格）。
	$sample = upper_hex( wp_json_encode( [ 'n' => '合成收件人甲' ] ) );
	check( 'uppercase input really uses uppercase A-F hex and no lowercase hex', 1 === preg_match( '/\\\\u[0-9A-F]*[A-F]/', $sample ) && 0 === preg_match( '/\\\\u[0-9a-fA-F]{0,3}[a-f]/', $sample ) );
	$upper_echo = function ( $u, $a ) { $p = sent_params( $a ); return resp( json_encode( [ 'Status' => 'F', 'ErrorMsg' => 'invalid ' . upper_hex( wp_json_encode( array_intersect_key( $p, array_flip( PERSONAL_KEYS ) ) ) ) ] ) ); };
	[ $r, $n, $ev ] = run_create( $upper_echo, $input );
	$found = leaks( $ev, $personal );
	if ( [] !== $found ) { echo 'DIAG uppercase leaked ' . count( $found ) . ' personal value(s)' . PHP_EOL; }
	check( 'uppercase-hex personal echo: no personal data in any form and no \\u escape left', 1 === count( $ev ) && [] === $found && 0 === residual_escapes( strings_of( $ev ) ) && str_contains( (string) ( ctx_of( $ev )['response']['ErrorMsg'] ?? '' ), 'invalid' ) );
	$html_upper = '<html><body><p>收件人 ' . upper_hex( trim( wp_json_encode( '合成收件人甲' ), '"' ) ) . ' 門市 ' . upper_hex( trim( wp_json_encode( '合成門市地址九號' ), '"' ) ) . '</p></body></html>';
	[ $r, $n, $ev ] = run_create( resp( $html_upper, 200, 'text/html; charset=utf-8' ), $input );
	check( 'HTML body with uppercase \\u escapes: excerpt has no personal data and no \\u escape left', 'non_json' === ( ctx_of( $ev )['reason'] ?? '' ) && [] === leaks( $ev, $personal ) && 0 === residual_escapes( strings_of( $ev ) ) && str_starts_with( (string) ( ctx_of( $ev )['body_excerpt'] ?? '' ), '收件人 [redacted]' ) );

	// 2. ErrorMsg 夾整包 wp_json_encode($params) 明文回顯。
	$full_echo = function ( $u, $a ) { return resp( json_encode( [ 'Status' => 'F', 'ErrorMsg' => wp_json_encode( sent_params( $a ) ) ] ) ); };
	[ $r, $n, $ev ] = run_create( $full_echo, $input );
	check( 'full params echo: no personal data, API code or full account in any form', 1 === count( $ev ) && [] === leaks( $ev, array_merge( $personal, [ 'Syn14apicode!x', 'synthetic-merchant-77' ] ) ) );
	check( 'full params echo: no \\u escape left after redaction', 1 === count( $ev ) && 0 === residual_escapes( strings_of( $ev ) ) );
	// 同一份明文不截 200 字直接過去機密函式：後段欄位也要遮到。
	$GLOBALS['responses'] = []; $GLOBALS['calls'] = []; L::$events = [];
	$redact = new \ReflectionMethod( R::class, 'diagnostic_text' );
	$plain = wp_json_encode( [ 'user_account' => 'synthetic-merchant-77', 'OrderNo' => 'YSLABCDEF0123456789A', 'Receiver_Name' => '合成收件人甲', 'Receiver_Phone' => '0912345678', 'Receiver_Email' => 'rcv@example.invalid', 'Receiver_address' => '合成門市地址九號', 'Sender_Name' => '合成寄件人乙', 'Sender_Phone' => '0987654321', 'Sender_address' => '100合成寄件地址', 'Remark' => '' ] );
	$out = (string) $redact->invoke( null, 'echo ' . $plain, [ '合成收件人甲', '0912345678', 'rcv@example.invalid', '合成門市地址九號', '合成寄件人乙', '0987654321', '100合成寄件地址' ], 'synthetic-merchant-77', 5000 );
	check( 'redactor: \\u-escaped values are decoded before matching, nothing left in any form', [] === leaks( [ $out ], $personal ) && str_contains( $out, 'YSLABCDEF0123456789A' ) );
	check( 'redactor: no \\u escape left after redaction', 0 === residual_escapes( [ $out ] ) );
	$out_upper = (string) $redact->invoke( null, 'echo ' . upper_hex( $plain ), [ '合成收件人甲', '0912345678', 'rcv@example.invalid', '合成門市地址九號', '合成寄件人乙', '0987654321', '100合成寄件地址' ], 'synthetic-merchant-77', 5000 );
	check( 'redactor: uppercase-hex \\u values are decoded too, nothing left in any form', [] === leaks( [ $out_upper ], $personal ) && 0 === residual_escapes( [ $out_upper ] ) && str_contains( $out_upper, 'YSLABCDEF0123456789A' ) );

	// 3. 回應整段是 JSON 字串：用解開後的字串做摘要。
	$json_string = json_encode( '<html><body><p>收件人 合成收件人甲 電話 0912345678 門市 合成門市地址九號</p></body></html>' );
	[ $r, $n, $ev ] = run_create( resp( $json_string ), $input );
	$ex = (string) ( ctx_of( $ev )['body_excerpt'] ?? '' );
	check( 'JSON string body: excerpt is the decoded text with personal data removed', 'non_json' === ( ctx_of( $ev )['reason'] ?? '' ) && str_starts_with( $ex, '收件人 [redacted]' ) && [] === leaks( $ev, $personal ) );
	check( 'JSON string body: message shows the decoded, redacted reply', false === ( $r['success'] ?? null ) && ! array_key_exists( 'outcome', $r ) && str_starts_with( (string) ( $r['message'] ?? '' ), MSG_NOT_EXPECTED . '收件人 [redacted]' ) && [] === leaks( [ $r['message'] ?? '' ], $personal ) && 1 === $n );

	// 4. 密文被切成 9～12 字的片段回顯：8 字以上的密文片段都要遮。
	foreach ( [ 'space-12' => [ 12, ' ' ], 'dash-9' => [ 9, '-' ] ] as $label => [ $size, $sep ] ) {
		$chunks = function ( $u, $a ) use ( $size, $sep ) { $c = (string) $a['body']['JsonOrder']; return resp( json_encode( [ 'Status' => 'F', 'ErrorMsg' => 'Validation ' . implode( $sep, str_split( $c, $size ) ) ] ) ); };
		[ $r, $n, $ev, $cipher ] = run_create( $chunks, $input );
		$hits = cipher_windows( $ev, $cipher );
		if ( $hits > 0 ) { echo "DIAG {$label} cipher windows left={$hits}" . PHP_EOL; }
		check( 'chunked ciphertext (' . $label . '): no 8-character ciphertext fragment left', '' !== $cipher && 1 === count( $ev ) && 0 === $hits );
		check( 'chunked ciphertext (' . $label . '): ordinary words kept', str_starts_with( (string) ( ctx_of( $ev )['response']['ErrorMsg'] ?? '' ), 'Validation ' ) );
	}

	// 5. 地址去掉郵遞區號前綴也要遮（寄件地址；宅配收件地址）。
	[ $r, $n, $ev ] = run_create( resp( json_encode( [ 'Status' => 'F', 'ErrorMsg' => '寄件地址 合成寄件地址 格式錯誤' ], JSON_UNESCAPED_UNICODE ) ), $input );
	check( 'sender address without postcode is redacted', 1 === count( $ev ) && [] === leaks( $ev, [ '合成寄件地址' ] ) && str_contains( (string) ( ctx_of( $ev )['response']['ErrorMsg'] ?? '' ), '格式錯誤' ) );
	$home = new S(); $home->type = 'home'; $home->service = '36';
	$home_input = $input; unset( $home_input['receiver_store_id'] ); $home_input['receiver_zipcode'] = '114'; $home_input['receiver_address'] = '合成收件地址七號';
	[ $r, $n, $ev ] = run_create( function ( $u, $a ) { return resp( json_encode( [ 'Status' => 'F', 'ErrorMsg' => '收件地址 合成收件地址七號 無法配送' ], JSON_UNESCAPED_UNICODE ) ); }, $home_input, $home );
	check( 'home delivery: receiver address without postcode is redacted', 1 === count( $ev ) && [] === leaks( $ev, [ '合成收件地址七號' ] ) && str_contains( (string) ( ctx_of( $ev )['response']['ErrorMsg'] ?? '' ), '無法配送' ) );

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
