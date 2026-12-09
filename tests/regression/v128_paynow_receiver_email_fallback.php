<?php
/**
 * 收件人 Email 只用訂單的 Email（1.1.19 起）：訂單沒有 Email 時 Receiver_Email 送空字串，不拿商店 Email（shop_email）
 * 或寄件人 Email 頂替。PayNow 會照收件人 Email 寄通知信，訂單沒有 Email 就不該有人收到信。
 * PayNow 宅配文件 1.9 第 7 頁 Receiver_Email 的「必須」欄是 Y、備註空白（同表 Remark、Sender_Email 也是 Y 但註明可填空字串），
 * 所以鍵照送、值是空字串；WC 版與參考實作一樣直接帶訂單 Email、不另補。
 * 寄件人 Email 是店家自己的設定，規則不變（設定值優先，留空用商店 Email），另由 v130 驗證；其他欄位與 PassCode 不變。
 * 檔名沿用 1.1.15 的 v128，方便新舊版逐檔對照。離線執行，所有值都是合成值。
 * 用法：php tests/regression/v128_paynow_receiver_email_fallback.php [外掛根目錄]
 */
declare(strict_types=1);

namespace YangSheep\YSCartPaynow\Shipping\Paynow {
	class YSPaynowShipping {
		public function get_id(): string { return 'ys_ec_paynow_ship_711'; }
		public function get_service_code(): string { return '01'; }
		public function get_type(): string { return 'cvs'; }
		public function get_user_account(): string { return 'synthetic-merchant-77'; }
		public function get_apicode(): string { return 'Syn14apicode!x'; }
		public function get_api_base_url(): string { return 'https://testlogistic.paynow.com.tw'; }
	}
}
namespace YangSheep\Ecommerce\Models { class YSOrder { public static array $orders = []; public static function find( int $id ): ?object { return isset( self::$orders[ $id ] ) ? (object) self::$orders[ $id ] : null; } } }
namespace YangSheep\Ecommerce\Utils { class YSLogger { public static array $events = []; public static function __callStatic( $n, $a ) { self::$events[] = [ $n, $a ]; } } }
namespace YangSheep\Ecommerce {
	// 預設：寄件人設定與商店 Email 都有，而且彼此不同，才分得出是哪個欄位用了哪個值。
	class YSEcommerce { public static array $settings = [ 'shop_email' => 'shop@example.invalid', 'shipping_paynow_sender_email' => 'sender@example.invalid' ]; public static function get_instance() { return new self(); } public function get_setting( $k, $d = '' ) { return self::$settings[ $k ] ?? $d; } }
}

namespace {
	define( 'ABSPATH', __DIR__ . '/' );
	define( 'YS_ECOMMERCE_TABLE_PREFIX', 'ys_ec_' );
	class WP_Error { public function __construct( public string $code = '', public string $message = '' ) {} public function get_error_message() { return $this->message; } }
	$GLOBALS['calls'] = []; $GLOBALS['filtered'] = [];
	function __( $s, $d = null ) { return $s; }
	function sanitize_text_field( $v ) { return trim( strip_tags( (string) $v ) ); }
	function wp_json_encode( $v, $f = 0 ) { return json_encode( $v, $f ); }
	// 記下送進建單參數濾鏡的明文參數，另外核對一次（不只看密文解開的結果）。
	function apply_filters( $n, $v, ...$a ) { if ( 'ys_ec_paynow_shipping_create_params' === $n ) { $GLOBALS['filtered'][] = $v; } return $v; }
	function is_wp_error( $v ) { return $v instanceof WP_Error; }
	function wp_remote_request( $u, $a = [] ) { $GLOBALS['calls'][] = [ $u, $a ]; return [ 'body' => '{"Status":"S","LogisticNumber":"LN1"}', 'response' => [ 'code' => 200 ] ]; }
	function wp_remote_retrieve_body( $r ) { return $r['body'] ?? ''; }
	function wp_remote_retrieve_response_code( $r ) { return $r['response']['code'] ?? 0; }

	$root = isset( $argv[1] ) ? rtrim( $argv[1], '/\\' ) : dirname( __DIR__, 2 );
	spl_autoload_register( function ( $c ) use ( $root ) { $p = 'YangSheep\\YSCartPaynow\\'; if ( str_starts_with( $c, $p ) ) { $f = $root . '/src/' . str_replace( '\\', '/', substr( $c, strlen( $p ) ) ) . '.php'; if ( is_file( $f ) ) { require $f; } } } );

	use YangSheep\YSCartPaynow\Shipping\Paynow\YSPaynowProtocol as P;
	use YangSheep\YSCartPaynow\Shipping\Paynow\YSPaynowShipping as S;
	use YangSheep\YSCartPaynow\Shipping\Paynow\YSPaynowShippingRequester as R;
	use YangSheep\Ecommerce\YSEcommerce as E;

	$pass = 0; $fail = 0;
	function check( string $n, bool $ok ): void { global $pass, $fail; echo ( $ok ? 'PASS ' : 'FAIL ' ) . $n . PHP_EOL; $ok ? ++$pass : ++$fail; }
	/** 最後一次送出的 POST body 與解開的建單參數。 */
	function sent(): array { $c = end( $GLOBALS['calls'] ); if ( ! is_array( $c ) ) { return [ [], [] ]; } $plain = openssl_decrypt( base64_decode( $c[1]['body']['JsonOrder'], true ), 'DES-EDE3', '123456789070828783123456', OPENSSL_NO_PADDING ); return [ $c[1]['body'], json_decode( rtrim( (string) $plain, "\0" ), true ) ?? [] ]; }
	/** 整份送出的內容（明文參數、濾鏡看到的參數、POST body）裡有沒有出現這個字串（不分大小寫）。 */
	function anywhere( string $needle ): bool {
		[ $body, $params ] = sent();
		$blob = json_encode( [ $body, $params, $GLOBALS['filtered'] ], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES );
		return false !== stripos( (string) $blob, $needle );
	}
	function create_with( string $billing_email, ?string $passed_email = null ): array {
		$GLOBALS['calls'] = []; $GLOBALS['filtered'] = [];
		\YangSheep\Ecommerce\Models\YSOrder::$orders = [ 4 => [ 'total' => 150, 'billing_email' => $billing_email, 'cvs_store_id' => 'S001', 'cvs_store_name' => '合成門市', 'cvs_store_addr' => '合成門市地址' ] ];
		// 形狀照核心 07531de0：不帶 receiver_email、也不帶 sender_email，由 requester 從訂單與設定補。
		$data = [ 'order_id' => 4, 'merchant_trade_no' => 'YSLABCDEF0123456789A', 'sender_name' => '合成寄件人', 'sender_phone' => '0987654321', 'sender_zipcode' => '100', 'sender_address' => '合成寄件地址',
			'receiver_name' => '合成收件人', 'receiver_phone' => '0912345678', 'receiver_store_id' => 'S001', 'product_name' => '合成商品', 'product_amount' => 150, 'collection_mode' => 'collect' ];
		if ( null !== $passed_email ) { $data['receiver_email'] = $passed_email; }
		$r = ( new R( new S() ) )->create_order( $data );
		[ , $p ] = sent();
		return [ $r, $p, count( $GLOBALS['calls'] ) ];
	}

	// ── 1. 有 Email 的訂單維持原樣 ──
	[ $r, $p, $n ] = create_with( 'buyer@example.invalid' );
	check( 'order email present: Receiver_Email is the order email, sent once', ( $r['success'] ?? false ) && 1 === $n && 'buyer@example.invalid' === ( $p['Receiver_Email'] ?? null ) );
	check( 'order email present: Sender_Email is the configured sender email', 'sender@example.invalid' === ( $p['Sender_Email'] ?? null ) );
	$with_email = $p;

	// ── 2. 沒有 Email 的訂單：收件人 Email 空白，整份送出內容都沒有商店 Email ──
	[ $r, $p, $n ] = create_with( '' );
	check( 'order without email: request is still sent once and created', ( $r['success'] ?? false ) && 1 === $n );
	check( 'order without email: Receiver_Email key is sent with an empty value', array_key_exists( 'Receiver_Email', $p ) && '' === $p['Receiver_Email'] );
	check( 'order without email: the shop email appears nowhere in what is sent', ! anywhere( 'shop@example.invalid' ) );
	check( 'order without email: the sender email is not reused as Receiver_Email', 'sender@example.invalid' === ( $p['Sender_Email'] ?? null ) && '' === ( $p['Receiver_Email'] ?? null ) );
	check( 'order without email: params seen by the create filter also carry an empty Receiver_Email', 1 === count( $GLOBALS['filtered'] ) && '' === ( $GLOBALS['filtered'][0]['Receiver_Email'] ?? null ) );
	$diff = array_keys( array_diff_assoc( $p, $with_email ) );
	check( 'order without email: only Receiver_Email differs from the order-email request', [ 'Receiver_Email' ] === $diff );
	check( 'order without email: PassCode and amount unchanged', ( $p['PassCode'] ?? '' ) === P::pass_code( 'synthetic-merchant-77', 'YSLABCDEF0123456789A', '150', 'Syn14apicode!x' ) && '150' === ( $p['TotalAmount'] ?? null ) );
	check( 'order without email: field list and order unchanged', array_keys( $p ) === array_keys( $with_email ) );

	[ $r, $p ] = create_with( 'model@example.invalid', '   ' );
	check( 'blank passed email: sent as empty, not replaced by the order model or shop email', '' === ( $p['Receiver_Email'] ?? null ) && ! anywhere( 'shop@example.invalid' ) && ! anywhere( 'model@example.invalid' ) );
	[ $r, $p ] = create_with( 'model@example.invalid', '<b></b>' );
	check( 'markup-only passed email: sent as empty', '' === ( $p['Receiver_Email'] ?? null ) && ! anywhere( 'shop@example.invalid' ) );

	[ $r, $p ] = create_with( 'model@example.invalid', 'passed@example.invalid' );
	check( 'passed email wins over the order model', 'passed@example.invalid' === ( $p['Receiver_Email'] ?? null ) );
	[ $r, $p ] = create_with( 'model@example.invalid' );
	check( 'order model email is used when none is passed', 'model@example.invalid' === ( $p['Receiver_Email'] ?? null ) );

	// ── 3. 寄件人 Email 留空時用商店 Email（1.1.16 的寄件人規則，不在本次範圍）：只影響 Sender_Email，不會跑到收件人 ──
	E::$settings['shipping_paynow_sender_email'] = '';
	[ $r, $p, $n ] = create_with( '' );
	check( 'blank sender setting: Sender_Email uses the shop email, Receiver_Email stays empty', ( $r['success'] ?? false ) && 1 === $n && 'shop@example.invalid' === ( $p['Sender_Email'] ?? null ) && '' === ( $p['Receiver_Email'] ?? null ) );
	[ $r, $p ] = create_with( 'buyer@example.invalid' );
	check( 'blank sender setting: order email still goes to Receiver_Email only', 'buyer@example.invalid' === ( $p['Receiver_Email'] ?? null ) && 'shop@example.invalid' === ( $p['Sender_Email'] ?? null ) );
	E::$settings['shipping_paynow_sender_email'] = 'sender@example.invalid';

	// ── 4. 商店 Email 怎麼變都不影響沒有 Email 的訂單 ──
	foreach ( [ '', '  <b>shop2@example.invalid</b> ', 'shop3@example.invalid' ] as $shop ) {
		E::$settings['shop_email'] = $shop;
		[ $r, $p, $n ] = create_with( '' );
		check( 'shop email setting "' . trim( strip_tags( $shop ) ) . '": Receiver_Email stays empty', ( $r['success'] ?? false ) && 1 === $n && '' === ( $p['Receiver_Email'] ?? null ) && ( '' === trim( strip_tags( $shop ) ) || ! anywhere( trim( strip_tags( $shop ) ) ) ) );
	}
	E::$settings['shop_email'] = 'shop@example.invalid';

	echo "v128 paynow receiver email PASS=$pass FAIL=$fail\n";
	exit( $fail ? 1 : 0 );
}
