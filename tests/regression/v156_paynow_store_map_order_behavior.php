<?php
/**
 * 後台訂單頁更換門市：地圖要記得是替哪一張訂單開的，選完把訂單編號一起交回訂單頁。
 *
 * 用真的 Plugin::paynow_map_url() 與 YSPaynowStoreSelector；YS CART 與 WordPress 是替身，不連網路、不連資料庫。
 *   M1 請求帶的訂單編號優先；沒有帶就從按下去的那一頁（訂單頁）的網址取
 *   M2 不是訂單頁、網址沒有編號、編號不是數字：0
 *   M3 結帳頁開的地圖不記訂單編號，回來的那一頁和以前一樣
 *   M4 後台選完回來的那一頁：帶訂單編號，不寫進顧客的選店暫存；YS CART 3.0.7 起等訂單頁回覆
 *   M5 後台沒有選到門市就回來：寫沒有改成功，不是一段錯誤代碼
 *
 * 用法：php v156_paynow_store_map_order_behavior.php [外掛根目錄]
 */
declare( strict_types = 1 );

namespace YangSheep\Ecommerce {
	class YSEcommerce {
		public static array $settings = [ 'shipping_paynow_user_account' => 'offline-account', 'shipping_paynow_apicode' => 'enc:12345678', 'shipping_paynow_testmode' => '1', 'shipping_ys_ec_paynow_ship_711_enabled' => '1', 'paynow_enabled' => '1' ];
		public static function get_instance(): self { return new self(); }
		public function get_setting( $key, $default = '' ) { return self::$settings[ $key ] ?? $default; }
	}
}
namespace YangSheep\Ecommerce\Utils {
	class YSCrypto { public static function decrypt_from_storage( $value ) { return str_starts_with( $value, 'enc:' ) ? substr( $value, 4 ) : ''; } }
	class YSLogger { public static function __callStatic( $name, $args ) {} }
}
namespace YangSheep\Ecommerce\Shipping { interface YSShippingInterface {} }
namespace YangSheep\Ecommerce\Api\Storefront {
	class YSRequestParser { public static function params( $request ) { return $request->get_params(); } }
	class YSRestResponder {
		public static function success( $code, $message = '', $data = [] ) { return new \WP_REST_Response( [ 'code' => $code, 'data' => $data ] ); }
		public static function error( $code, $message = '' ) { return new \WP_REST_Response( [ 'code' => $code ], 400 ); }
	}
}
namespace YangSheep\YSCartPaynow\Shipping\Paynow {
	function header( $line ) { echo '<!-- ' . htmlspecialchars( $line, ENT_QUOTES ) . ' -->'; }
}
namespace {
	$mode = '';
	$root = dirname( __DIR__, 2 );
	foreach ( array_slice( $argv, 1 ) as $arg ) {
		str_starts_with( $arg, '--page=' ) ? $mode = substr( $arg, 7 ) : $root = rtrim( str_replace( '\\', '/', $arg ), '/' );
	}
	define( 'ABSPATH', __DIR__ . '/' );
	define( 'YS_CART_PAYNOW_DIR', $root . '/' );
	define( 'MINUTE_IN_SECONDS', 60 );
	define( 'YS_ECOMMERCE_VERSION', 'admin-old' === $mode ? '3.0.6' : '3.0.7' );

	class WP_Error {
		public function __construct( public $code, public $message = '', public $data = [] ) {}
		public function get_error_code() { return $this->code; }
	}
	class WP_REST_Response {
		public function __construct( public $data = null, public $status = 200 ) {}
		public function get_data() { return $this->data; }
	}
	class WP_REST_Request {
		public function __construct( public array $params = [], public string $referer = '' ) {}
		public function get_params() { return $this->params; }
		public function get_param( $key ) { return $this->params[ $key ] ?? null; }
		public function get_header( $key ) { return 'referer' === $key ? $this->referer : ''; }
	}
	$GLOBALS['transients'] = [];
	function __( $text, $domain = null ) { return $text; }
	function esc_html__( $text, $domain = null ) { return htmlspecialchars( $text, ENT_QUOTES ); }
	function esc_js( $text ) { return addslashes( $text ); }
	function esc_url( $url ) { return $url; }
	function esc_url_raw( $url ) { return $url; }
	function absint( $value ) { return abs( (int) $value ); }
	function sanitize_key( $key ) { return preg_replace( '/[^a-z0-9_\-]/', '', strtolower( $key ) ); }
	function sanitize_text_field( $text ) { return trim( strip_tags( (string) $text ) ); }
	function wp_unslash( $value ) { return $value; }
	function get_current_user_id() { return 7; }
	function current_time( $type ) { return '2026-12-07 00:00:00'; }
	function wp_generate_uuid4() { return '11111111-2222-4333-8444-555555555555'; }
	function set_transient( $key, $value, $ttl ) { $GLOBALS['transients'][ $key ] = $value; return true; }
	function get_transient( $key ) { return $GLOBALS['transients'][ $key ] ?? false; }
	function delete_transient( $key ) { unset( $GLOBALS['transients'][ $key ] ); return true; }
	function get_option( $key, $default = false ) { return $default; }
	function rest_url( $path ) { return 'https://offline.invalid/wp-json/' . $path; }
	function home_url( $path = '' ) { return 'https://offline.invalid' . $path; }
	function wp_validate_redirect( $url, $fallback ) { return str_starts_with( $url, 'https://offline.invalid/' ) ? $url : $fallback; }
	function wp_parse_url( $url, $part = -1 ) { return parse_url( $url, $part ); }
	function wp_json_encode( $value, $flags = 0 ) { return json_encode( $value, $flags ); }
	function add_query_arg( $args, $value = null, $url = null ) {
		$query = is_array( $args ) ? $args : [ $args => $value ];
		$url   = is_array( $args ) ? $value : $url;
		return $url . ( str_contains( $url, '?' ) ? '&' : '?' ) . http_build_query( $query );
	}
	spl_autoload_register( static function ( $class ) {
		$prefix = 'YangSheep\\YSCartPaynow\\';
		$file   = YS_CART_PAYNOW_DIR . 'src/' . str_replace( '\\', '/', substr( $class, strlen( $prefix ) ) ) . '.php';
		if ( str_starts_with( $class, $prefix ) && is_file( $file ) ) { require_once $file; }
	} );

	/** 開一次地圖，回傳記下來的那一筆。 */
	function open_map( array $params, string $referer = '' ): array {
		$GLOBALS['transients'] = [];
		$reply = \YangSheep\YSCartPaynow\Plugin::manifest_paynow_map_url( new WP_REST_Request( $params + [ 'shipping_id' => 'ys_ec_paynow_ship_711' ], $referer ) );
		$temp  = (string) ( $reply->get_data()['data']['temp_id'] ?? '' );
		return (array) get_transient( 'ys_ec_paynow_map_' . $temp ) + [ 'temp_id' => $temp ];
	}
	const ORDER_PAGE = 'https://offline.invalid/wp-admin/admin.php?page=ys-ec-orders&action=view&id=57';

	if ( '' !== $mode ) {
		// 子行程：真的把回來的那一頁印出來（印完就 exit）。
		$map  = 'checkout' === $mode ? open_map( [ 'return_url' => 'https://offline.invalid/one-page/' ], ORDER_PAGE ) : open_map( [ 'context' => 'admin', 'order_id' => '57' ] );
		$back = [ 'temp_id' => $map['temp_id'] ] + ( 'admin-empty' === $mode ? [] : [ 'storeid' => '991001', 'storename' => '離線</script>門市', 'storeaddress' => '合成地址' ] );
		$out  = \YangSheep\YSCartPaynow\Shipping\Paynow\YSPaynowStoreSelector::handle_store_callback( new WP_REST_Request( $back ) );
		echo 'RETURNED ' . ( $out instanceof WP_Error ? $out->get_error_code() : 'response' );
		exit;
	}

	$pass = 0;
	$fail = 0;
	$check = static function ( string $name, bool $ok, $seen = null ) use ( &$pass, &$fail ): void {
		$ok ? ++$pass : ++$fail;
		echo ( $ok ? 'PASS ' : 'FAIL ' ) . $name . ( $ok ? '' : ' ' . substr( (string) json_encode( $seen, JSON_UNESCAPED_UNICODE ), 0, 400 ) ) . "\n";
	};
	$print = static function ( string $page ) use ( $root ): string {
		$pipes = [];
		$child = proc_open( [ PHP_BINARY, '-n', '-d', 'extension_dir=' . dirname( PHP_BINARY ) . '/ext', '-d', 'extension=openssl', '-d', 'extension=mbstring', __FILE__, $root, '--page=' . $page ], [ 1 => [ 'pipe', 'w' ], 2 => [ 'pipe', 'w' ] ], $pipes );
		$body  = stream_get_contents( $pipes[1] ) . stream_get_contents( $pipes[2] );
		proc_close( $child );
		return $body;
	};

	$map = open_map( [ 'context' => 'admin', 'order_id' => '57' ], str_replace( 'id=57', 'id=58', ORDER_PAGE ) );
	$check( 'M1 the order number of the request is used', 'admin' === ( $map['context'] ?? '' ) && 57 === ( $map['order_id'] ?? null ), $map );
	$map = open_map( [ 'context' => 'admin' ], ORDER_PAGE );
	$check( 'M1 without it the order page the button was pressed on tells the order', 57 === ( $map['order_id'] ?? null ), $map );
	foreach ( [ 'no referer' => '', 'another admin page' => 'https://offline.invalid/wp-admin/admin.php?page=ys-ec-products&id=57', 'the list of orders' => 'https://offline.invalid/wp-admin/admin.php?page=ys-ec-orders', 'an array' => 'https://offline.invalid/wp-admin/admin.php?page=ys-ec-orders&id[]=57', 'not a number' => 'https://offline.invalid/wp-admin/admin.php?page=ys-ec-orders&id=abc' ] as $label => $referer ) {
		$map = open_map( [ 'context' => 'admin', 'order_id' => [ '57' ] ], $referer );
		$check( "M2 {$label}: the order is not known", 'admin' === ( $map['context'] ?? '' ) && 0 === ( $map['order_id'] ?? null ), $map );
	}
	$map = open_map( [ 'order_id' => '57', 'return_url' => 'https://offline.invalid/one-page/' ], ORDER_PAGE );
	$check( 'M3 a map opened from checkout keeps no order number', 0 === ( $map['order_id'] ?? 0 ) && '' === ( $map['context'] ?? '' ) && 'https://offline.invalid/one-page/' === ( $map['return_url'] ?? '' ), $map );

	$page = $print( 'checkout' );
	$check( 'M3 the page after checkout is as before: saved for the buyer, no order number', str_contains( $page, 'ys_ec_selected_store' ) && str_contains( $page, 'window.location.replace("https:\/\/offline.invalid\/one-page\/")' ) && ! str_contains( $page, 'order_id' ) && ! str_contains( $page, 'ys-ec-store-result' ), $page );
	$page = $print( 'admin' );
	$check( 'M4 back from the map for an order: the order number goes with the store', str_contains( $page, 'Content-Type: text/html' ) && str_contains( $page, '"order_id":57' ) && str_contains( $page, '"store_id":"991001"' ) && str_contains( $page, "provider: 'paynow'" ) && ! str_contains( $page, 'ys_ec_selected_store' ), $page );
	$check( 'M4 the store name cannot end the script', 1 === substr_count( $page, '</script>' ), $page );
	$check( 'M4 YS CART 3.0.7 answers, older versions do not', str_contains( $page, 'var replies = true;' ) && str_contains( $print( 'admin-old' ), 'var replies = false;' ), $page );
	$page = $print( 'admin-empty' );
	$check( 'M5 no store was chosen: the page says it was not changed', str_contains( $page, 'var hasStore = false;' ) && ! str_contains( $page, 'RETURNED' ), $page );

	echo "RESULT pass={$pass} fail={$fail}\n";
	exit( $fail ? 1 : 0 );
}
