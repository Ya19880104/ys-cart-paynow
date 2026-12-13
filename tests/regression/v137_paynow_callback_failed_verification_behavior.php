<?php
/** Actual addon callback entry points with a finite in-memory core limiter; no DB, HTTP or subprocesses. */
declare(strict_types=1);

namespace YangSheep\Ecommerce\Security {
    if (($GLOBALS['argv'][2] ?? '') === 'legacy-core') {
        final class YSInboundPermission {
            public static array $built = [];
            public static function build(string $context, array $opts = []): callable {
                self::$built[$context] = $opts;
                return static fn($request) => true;
            }
        }
    } else {
        final class YSInboundPermission {
            public static array $calls = [];
            public static array $built = [];
            public static bool $limited = false;
            public static function check_failed_verification(string $context, array $rate = []): ?\WP_Error {
                self::$calls[] = [$context, $rate];
                return self::$limited ? new \WP_Error('ys_ec_rate_limited', 'Too many requests.', ['status' => 429]) : null;
            }
            public static function build(string $context, array $opts = []): callable {
                self::$built[$context] = $opts;
                return static fn($request) => true;
            }
        }
    }
}
namespace YangSheep\Ecommerce {
    final class YSEcommerce {
        public static array $settings = [];
        public static function get_instance(): self { return new self(); }
        public function get_setting($key, $default = '') { return self::$settings[$key] ?? $default; }
    }
}
namespace YangSheep\Ecommerce\Utils {
    final class YSLogger {
        public static array $entries = [];
        public static function __callStatic($level, $args): void { self::$entries[] = [$level, $args]; }
    }
}
namespace {
    define('ABSPATH', __DIR__ . '/');
    define('MINUTE_IN_SECONDS', 60);
    define('YS_ECOMMERCE_TABLE_PREFIX', 'ys_ec_');
    $root = $argv[1] ?? dirname(__DIR__, 2);
    define('YS_CART_PAYNOW_DIR', rtrim($root, '/\\') . '/');
    $legacy = ($argv[2] ?? '') === 'legacy-core';
    $pass = 0; $fail = 0; $results = []; $transients = []; $transient_writes = []; $transient_deletes = [];
    $syntheticToken = str_repeat('S', 64);
    class WP_Error {
        public function __construct(private string $code = '', private string $message = '', private array $data = []) {}
        public function get_error_code(): string { return $this->code; }
        public function get_error_data(): array { return $this->data; }
    }
    class WP_REST_Request { public function get_method(): string { return 'POST'; }
        public function __construct(public array $params = [], public mixed $token = null) {}
        public function get_query_params(): array { return null === $this->token ? [] : ['token' => $this->token]; }
        public function get_params(): array { return $this->params; }
        public function get_param($key) { return $this->params[$key] ?? null; }
        public function get_body_params(): array { return $this->params; }
        public function get_json_params(): array { return []; }
        public function get_body(): string { return ''; }
        public function get_content_type(): array { return ['value' => 'application/x-www-form-urlencoded']; }
        public function get_header($key): string { return 'application/x-www-form-urlencoded'; }
    }
    class WP_REST_Response {
        public function __construct(private mixed $data, private int $status = 200, private array $headers = []) {}
        public function get_status(): int { return $this->status; }
        public function get_data(): mixed { return $this->data; }
    }
    final class NoBusinessDatabase {
        public string $prefix = 'offline_';
        public int $calls = 0;
        public function __call($name, $args) { ++$this->calls; throw new RuntimeException('Unexpected database access'); }
    }
    $wpdb = new NoBusinessDatabase();
    function __($text, $domain = ''): string { return $text; }
    function esc_html__($text, $domain = ''): string { return htmlspecialchars($text, ENT_QUOTES); }
    function sanitize_text_field($text): string { return trim(strip_tags((string)$text)); }
    function sanitize_key($text): string { return (string)preg_replace('/[^a-z0-9_\-]/', '', strtolower((string)$text)); }
    function wp_unslash($value) { return $value; }
    function wp_json_encode($value, $flags = 0) { return json_encode($value, $flags); }
    function current_time($type): string { return '2026-12-11 06:00:00'; }
    function get_option($key, $default = false) { global $syntheticToken; return 'ys_cart_paynow_status_token' === $key ? $syntheticToken : $default; }
    function get_transient($key) { global $transients; return $transients[$key] ?? false; }
    function set_transient($key, $value, $ttl): bool { global $transients, $transient_writes; $transient_writes[] = [$key, $ttl]; $transients[$key] = $value; return true; }
    function delete_transient($key): bool { global $transients, $transient_deletes; $transient_deletes[] = $key; unset($transients[$key]); return true; }
    function esc_url_raw($url): string { return (string)$url; }
    function esc_js($value): string { return (string)$value; }
    function home_url($path = ''): string { return 'https://offline.invalid' . $path; }
    function add_query_arg($args, $url): string { return $url . '?' . http_build_query($args); }
    function wp_validate_redirect($url, $fallback): string { return str_starts_with($url, 'https://offline.invalid/') ? $url : $fallback; }
    spl_autoload_register(static function(string $class): void {
        $prefix = 'YangSheep\\YSCartPaynow\\';
        if (str_starts_with($class, $prefix)) {
            $path = YS_CART_PAYNOW_DIR . 'src/' . str_replace('\\', '/', substr($class, strlen($prefix))) . '.php';
            if (is_file($path)) { require_once $path; }
        }
    });
    use YangSheep\Ecommerce\Security\YSInboundPermission as Guard;
    use YangSheep\Ecommerce\YSEcommerce;
    use YangSheep\YSCartPaynow\Plugin;
    use YangSheep\YSCartPaynow\Shipping\Paynow\YSPaynowStatusCallback as Status;
    use YangSheep\YSCartPaynow\Shipping\Paynow\YSPaynowStoreSelector as Store;
    function check(string $name, bool $ok): void {
        global $pass, $fail, $results;
        $ok ? ++$pass : ++$fail;
        $results[] = ($ok ? 'PASS ' : 'FAIL ') . $name;
    }
    function reset_case(bool $limited = false): void {
        global $legacy, $transients, $transient_writes, $transient_deletes, $wpdb;
        YSEcommerce::$settings = ['paynow_enabled' => '1', 'shipping_ys_ec_paynow_ship_711_enabled' => '1'];
        if (!$legacy) { Guard::$calls = []; Guard::$limited = $limited; }
        Guard::$built = [];
        $transients = []; $transient_writes = []; $transient_deletes = [];
        $wpdb->calls = 0;
    }
    function calls_are(string $context): bool {
        global $legacy;
        return $legacy || Guard::$calls === [[$context, [300, 60]]];
    }
    function no_calls(): bool { global $legacy; return $legacy || [] === Guard::$calls; }
    function no_business_writes(): bool {
        global $wpdb, $transient_writes, $transient_deletes;
        return 0 === $wpdb->calls && [] === $transient_writes && [] === $transient_deletes;
    }
    check('runtime is PHP 8.5', PHP_VERSION_ID >= 80500 && PHP_VERSION_ID < 80600);
    foreach ([null, '', 'unit-invalid-token'] as $token) {
        reset_case();
        $response = Status::handle(new WP_REST_Request([], $token));
        check('status token rejected with original 403 before limit', 403 === $response->get_status());
        check('status failure debits correct context once', calls_are('paynow_status_callback'));
        check('status failure never touches order label receipt or transient', no_business_writes());
    }
    reset_case(true);
    $response = Status::handle(new WP_REST_Request([], 'unit-invalid-token'));
    check('limited status failure returns 429; legacy keeps 403', ($legacy ? 403 : 429) === $response->get_status());
    check('limited status failure debits once and stays before business access', calls_are('paynow_status_callback') && no_business_writes());
    reset_case(true);
    $response = Status::handle(new WP_REST_Request([], $syntheticToken));
    check('valid token plus empty fields remains 400 without spending failure bucket', 400 === $response->get_status() && no_calls() && no_business_writes());
    reset_case(true);
    YSEcommerce::$settings['paynow_enabled'] = '0';
    $response = Status::handle(new WP_REST_Request([], 'unit-invalid-token'));
    check('disabled status callback still ignores without counting or business access', 200 === $response->get_status() && no_calls() && no_business_writes());
    reset_case();
    $response = Store::handle_store_callback(new WP_REST_Request());
    check('missing store context keeps ordinary 400', $response instanceof WP_Error && 400 === ($response->get_error_data()['status'] ?? null));
    check('missing store context debits correct bucket once', calls_are('paynow_store_callback'));
    check('missing store context never touches order label receipt or transient writes', no_business_writes());
    reset_case(true);
    $response = Store::handle_store_callback(new WP_REST_Request());
    check('limited missing store context returns 429; legacy keeps 400', $response instanceof WP_Error && ($legacy ? 400 : 429) === ($response->get_error_data()['status'] ?? null));
    check('limited store failure debits once and has no business writes', calls_are('paynow_store_callback') && no_business_writes());
    reset_case(true);
    $transients['ys_ec_paynow_map_unit-context'] = ['shipping_id' => 'ys_ec_paynow_ship_711'];
    $response = Store::handle_store_callback(new WP_REST_Request(['temp_id' => 'unit-context']));
    check('valid context with missing store fields is not an authentication failure', $response instanceof WP_Error && 'paynow_store_missing' === $response->get_error_code() && no_calls() && no_business_writes());
    reset_case(true);
    YSEcommerce::$settings['paynow_enabled'] = '0';
    $response = Store::handle_store_callback(new WP_REST_Request());
    check('disabled store callback ignores without spending failure bucket', $response instanceof WP_REST_Response && 200 === $response->get_status() && no_calls() && no_business_writes());
    reset_case();
    $status_permission = Plugin::status_callback_permission(new WP_REST_Request());
    $store_permission = Plugin::store_callback_permission(new WP_REST_Request());
    check('status permission preserves modern options or legacy local guard', $legacy ? (true === $status_permission && [] === Guard::$built) : (65536 === (Guard::$built['paynow_status_callback']['body_max_bytes'] ?? null) && [] === (Guard::$built['paynow_status_callback']['allowed_types'] ?? null) && false === (Guard::$built['paynow_status_callback']['verify_ip'] ?? null)));
    check('store permission preserves modern options or legacy local guard', $legacy ? (true === $store_permission && [] === Guard::$built) : (65536 === (Guard::$built['paynow_store_callback']['body_max_bytes'] ?? null) && ['application/x-www-form-urlencoded', 'multipart/form-data'] === (Guard::$built['paynow_store_callback']['allowed_types'] ?? null) && false === (Guard::$built['paynow_store_callback']['verify_ip'] ?? null)));
    // The real successful store handler exits after emitting HTML. Validate its final effects at shutdown,
    // in the same PHP process; no child process or source rewriting is used to bypass that exit.
    reset_case(true);
    $transients['ys_ec_paynow_map_unit-context'] = ['shipping_id' => 'ys_ec_paynow_ship_711', 'cart_scope' => 'default', 'return_url' => 'https://offline.invalid/checkout'];
    register_shutdown_function(static function(): void {
        global $pass, $fail, $results, $legacy, $transients, $transient_writes, $transient_deletes, $wpdb;
        $html = ob_get_clean();
        check('successful actual store callback does not debit even when failure bucket limited', no_calls());
        check('successful store callback preserves selected-store transient and consumes map context', isset($transients['ys_ec_paynow_store_unit-context']) && !isset($transients['ys_ec_paynow_map_unit-context']) && [['ys_ec_paynow_store_unit-context', 1800]] === $transient_writes && ['ys_ec_paynow_map_unit-context'] === $transient_deletes);
        check('successful store callback renders existing HTML without order label or receipt access', is_string($html) && str_contains($html, 'ys_ec_store_selected') && 0 === $wpdb->calls);
        echo implode(PHP_EOL, $results), PHP_EOL;
        echo 'v137 callback failed verification ', $legacy ? 'LEGACY' : 'MODERN', ' PASS=', $pass, ' FAIL=', $fail, PHP_EOL;
        exit($fail ? 1 : 0);
    });
    ob_start();
    Store::handle_store_callback(new WP_REST_Request(['temp_id' => 'unit-context', 'storeid' => 'UNIT001', 'storename' => 'Offline store']));
    throw new RuntimeException('Successful store handler unexpectedly returned');
}
