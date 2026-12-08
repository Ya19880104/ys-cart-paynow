<?php
/**
 * PayNow 建單文件把 Receiver_Email 列為必填（沒有「可填空字串」的註記），WC 版一律帶訂單 Email。
 * YS CART 訪客 Email 可以是選填，訂單沒有 Email 時改帶商店在 PayNow 設定的寄件人 Email；
 * 訂單有 Email 照舊帶訂單 Email；兩個都沒有就維持空字串，不自己編。其他欄位與 PassCode 不變。
 * 離線執行，所有值都是合成值。用法：php tests/regression/v128_paynow_receiver_email_fallback.php [外掛根目錄]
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
namespace YangSheep\Ecommerce { class YSEcommerce { public static string $sender = 'snd@example.invalid'; public static function get_instance() { return new self(); } public function get_setting( $k, $d = '' ) { return 'shipping_paynow_sender_email' === $k ? self::$sender : $d; } } }

namespace {
	define( 'ABSPATH', __DIR__ . '/' );
	define( 'YS_ECOMMERCE_TABLE_PREFIX', 'ys_ec_' );
	class WP_Error { public function __construct( public string $code = '', public string $message = '' ) {} public function get_error_message() { return $this->message; } }
	$GLOBALS['calls'] = [];
	function __( $s, $d = null ) { return $s; }
	function sanitize_text_field( $v ) { return trim( strip_tags( (string) $v ) ); }
	function wp_json_encode( $v, $f = 0 ) { return json_encode( $v, $f ); }
	function apply_filters( $n, $v, ...$a ) { return $v; }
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
	function sent(): array { $c = end( $GLOBALS['calls'] ); $plain = openssl_decrypt( base64_decode( $c[1]['body']['JsonOrder'], true ), 'DES-EDE3', '123456789070828783123456', OPENSSL_NO_PADDING ); return json_decode( rtrim( (string) $plain, "\0" ), true ) ?? []; }
	function create_with( string $billing_email, ?string $passed_email = null ): array {
		\YangSheep\Ecommerce\Models\YSOrder::$orders = [ 4 => [ 'total' => 150, 'billing_email' => $billing_email, 'cvs_store_id' => 'S001', 'cvs_store_name' => '合成門市', 'cvs_store_addr' => '合成門市地址' ] ];
		// 形狀照核心 07531de0：不帶 receiver_email，由 requester 從訂單補。
		$data = [ 'order_id' => 4, 'merchant_trade_no' => 'YSLABCDEF0123456789A', 'sender_name' => '合成寄件人', 'sender_phone' => '0987654321', 'sender_zipcode' => '100', 'sender_address' => '合成寄件地址',
			'receiver_name' => '合成收件人', 'receiver_phone' => '0912345678', 'receiver_store_id' => 'S001', 'product_name' => '合成商品', 'product_amount' => 150, 'collection_mode' => 'collect' ];
		if ( null !== $passed_email ) { $data['receiver_email'] = $passed_email; }
		$r = ( new R( new S() ) )->create_order( $data );
		return [ $r, sent() ];
	}

	[ $r, $p ] = create_with( 'buyer@example.invalid' );
	check( 'order email present: Receiver_Email is the order email', ( $r['success'] ?? false ) && 'buyer@example.invalid' === ( $p['Receiver_Email'] ?? null ) && 'snd@example.invalid' === ( $p['Sender_Email'] ?? null ) );
	$with_email = $p;

	[ $r, $p ] = create_with( '' );
	check( 'order without email: Receiver_Email falls back to the PayNow sender email', ( $r['success'] ?? false ) && 'snd@example.invalid' === ( $p['Receiver_Email'] ?? null ) );
	check( 'order without email: Sender_Email unchanged', 'snd@example.invalid' === ( $p['Sender_Email'] ?? null ) );
	$diff = array_keys( array_diff_assoc( $p, $with_email ) );
	check( 'order without email: only Receiver_Email differs from the order-email request', [ 'Receiver_Email' ] === $diff );
	check( 'order without email: PassCode and amount unchanged', ( $p['PassCode'] ?? '' ) === P::pass_code( 'synthetic-merchant-77', 'YSLABCDEF0123456789A', '150', 'Syn14apicode!x' ) && '150' === ( $p['TotalAmount'] ?? null ) );
	check( 'order without email: field list and order unchanged', array_keys( $p ) === array_keys( $with_email ) );

	[ $r, $p ] = create_with( 'model@example.invalid', '   ' );
	check( 'blank passed email: treated as empty and falls back to sender email', 'snd@example.invalid' === ( $p['Receiver_Email'] ?? null ) );

	[ $r, $p ] = create_with( 'model@example.invalid', 'passed@example.invalid' );
	check( 'passed email wins over model and sender', 'passed@example.invalid' === ( $p['Receiver_Email'] ?? null ) );

	E::$sender = '';
	[ $r, $p ] = create_with( '' );
	check( 'no order email and no sender email: stays empty, nothing invented', '' === ( $p['Receiver_Email'] ?? null ) && '' === ( $p['Sender_Email'] ?? null ) && ( $r['success'] ?? false ) );
	E::$sender = 'snd@example.invalid';

	echo "v128 paynow receiver email fallback PASS=$pass FAIL=$fail\n";
	exit( $fail ? 1 : 0 );
}
