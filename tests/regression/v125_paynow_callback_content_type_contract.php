<?php
/** PayNow callback routes pass the reference content-type contract to the core inbound guard; offline. */
declare(strict_types=1);

namespace YangSheep\Ecommerce\Security {
	/** Core with failed-verification opt-in: record the options each route hands to build(). */
	final class YSInboundPermission {
		public static array $built = [];
		public static function check_failed_verification(string $context, array $rate = []): ?\WP_Error { return null; }
		public static function build(string $context, array $opts = []): callable { self::$built[$context] = $opts; return static fn($request) => true; }
	}
}
namespace YangSheep\Ecommerce {
	class YSEcommerce { public static array $settings = []; public static function get_instance() { return new self(); } public function get_setting($k, $d = '') { return self::$settings[$k] ?? $d; } }
}
namespace {
	define('ABSPATH', __DIR__ . '/');
	define('YS_CART_PAYNOW_DIR', dirname(__DIR__, 2) . '/');
	class WP_Error { public function __construct(public $code = '', public $message = '', public $data = []) {} }
	class WP_REST_Request { public function get_method(): string { return 'POST'; } public function get_body() { return ''; } public function get_content_type() { return ['value' => 'text/plain']; } public function get_header($k) { return 'text/plain'; } }
	function __($s, $d = null) { return $s; }
	function sanitize_key($s) { return preg_replace('/[^a-z0-9_\-]/', '', strtolower((string) $s)); }
	spl_autoload_register(static function ($c) { $p = 'YangSheep\\YSCartPaynow\\'; if (str_starts_with($c, $p)) { $f = YS_CART_PAYNOW_DIR . 'src/' . str_replace('\\', '/', substr($c, strlen($p))) . '.php'; if (is_file($f)) { require_once $f; } } });
	use YangSheep\Ecommerce\Security\YSInboundPermission as G;
	use YangSheep\YSCartPaynow\Plugin as P;
	$pass = 0; $fail = 0;
	function check(string $name, bool $ok): void { global $pass, $fail; echo ($ok ? 'PASS ' : 'FAIL ') . $name . PHP_EOL; $ok ? ++$pass : ++$fail; }
	\YangSheep\Ecommerce\YSEcommerce::$settings = ['paynow_enabled' => '1', 'shipping_ys_ec_paynow_ship_711_enabled' => '1'];
	check('status permission allows the request through the core guard', true === P::status_callback_permission(new WP_REST_Request()));
	check('store permission allows the request through the core guard', true === P::store_callback_permission(new WP_REST_Request()));
	$status = G::$built['paynow_status_callback'] ?? null;
	$store = G::$built['paynow_store_callback'] ?? null;
	check('status callback passes an empty type list so core skips the type check', is_array($status) && array_key_exists('allowed_types', $status) && [] === $status['allowed_types']);
	check('status callback keeps body cap and verification-only rate limit', is_array($status) && 65536 === ($status['body_max_bytes'] ?? null) && true === ($status['rate_limit_failed_verification_only'] ?? null) && false === ($status['verify_ip'] ?? null));
	check('store callback accepts urlencoded and multipart form posts', is_array($store) && ['application/x-www-form-urlencoded', 'multipart/form-data'] === ($store['allowed_types'] ?? null));
	check('store callback keeps body cap and verification-only rate limit', is_array($store) && 65536 === ($store['body_max_bytes'] ?? null) && true === ($store['rate_limit_failed_verification_only'] ?? null));
	echo "v125 PayNow callback content-type contract PASS={$pass} FAIL={$fail}\n";
	exit($fail ? 1 : 0);
}
