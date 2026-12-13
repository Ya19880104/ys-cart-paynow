<?php
/** Real methods/Requester/Protocol and optional real Core service; finite DB/HTTP, one process, no child. */
declare(strict_types=1);

namespace YangSheep\Ecommerce\Utils {
    final class YSLogger {
        public static array $rows = [];
        public static function __callStatic(string $level, array $args): void { self::$rows[] = [$level, $args]; }
    }
}
namespace YangSheep\Ecommerce\Models {
    final class YSOrder {
        public static function find(int $id): ?object { return (object) ['id' => $id, 'total' => '999.99']; }
    }
}
namespace YangSheep\YSCartPaynow\Shipping\Paynow {
    final class YSPaynowCredentials {
        public static function user_account(): string { return '28229955'; }
        public static function apicode(): string { return '12345678'; }
        public static function base_url(): string { return 'https://testlogistic.paynow.com.tw'; }
    }
}
namespace {
    define('ABSPATH', __DIR__ . '/');
    define('YS_ECOMMERCE_TABLE_PREFIX', 'ys_ec_');
    function __($value, $domain = '') { return $value; }
    function sanitize_text_field($value) { return trim(strip_tags((string) $value)); }
    function wp_json_encode($value, $flags = 0) { return json_encode($value, $flags); }
    function is_wp_error($value): bool { return $value instanceof WP_Error; }
    final class WP_Error {
        public function get_error_code(): string { return 'synthetic'; }
        public function get_error_message(): string { return 'synthetic'; }
    }
    function wp_remote_request($url, $args): array {
        $GLOBALS['wire'][] = [$url, $args];
        return ['response' => ['code' => 200], 'body' => 'S,訂單已取消', 'headers' => ['content-type' => 'text/plain']];
    }
    function wp_remote_retrieve_response_code($reply) { return $reply['response']['code']; }
    function wp_remote_retrieve_header($reply, $key) { return $reply['headers'][$key] ?? ''; }
    function wp_remote_retrieve_body($reply) { return $reply['body']; }
    final class PolicyGateDb {
        public string $prefix = 'wp_', $last_error = '';
        public array $rows = [], $queries = [];
        public function prepare(string $sql, ...$args): string {
            $key = 'policy-query-' . count($this->queries);
            $this->queries[$key] = [$sql, $args];
            return $key;
        }
        public function get_results(string $key): array {
            [$sql, $args] = $this->queries[$key];
            if (!str_contains($sql, 'WHERE provider_trade_no = %s AND provider = %s AND shipping_method = %s')
                || count($args) !== 3 || $args[1] !== 'paynow') {
                throw new \RuntimeException('HARNESS: unexpected bound-label SQL ABI');
            }
            $rows = array_filter($this->rows, static fn(array $row): bool =>
                $row['provider_trade_no'] === $args[0] && $row['provider'] === $args[1]
                && $row['shipping_method'] === $args[2] && $row['is_cancelled'] === 0 && $row['status'] !== 'cancelled');
            return array_map(static fn(array $row): object => (object) $row, array_slice(array_values($rows), 0, 2));
        }
    }
    $source = $argv[1] ?? dirname(__DIR__, 2);
    $mode = 'absent';
    $coreRoot = '';
    $policySource = '';
    $ready = false;
    foreach ($argv as $argument) {
        if (str_starts_with($argument, '--mode=')) { $mode = substr($argument, 7); }
        if (str_starts_with($argument, '--core-root=')) { $coreRoot = substr($argument, 12); }
        if (str_starts_with($argument, '--policy-source=')) { $policySource = substr($argument, 16); }
        if ($argument === '--expect-ready') { $ready = true; }
    }
    $modes = ['source', 'absent', 'private', 'protected', 'private-magic', 'protected-magic', 'nonstatic', 'magic', 'throw', 'true', 'false', 'integer', 'null', 'array', 'wrong', 'correct'];
    if (!in_array($mode, $modes, true) || !is_file($coreRoot . '/src/Shipping/YSShippingInterface.php')
        || ($mode === 'source' && !is_file($policySource))) {
        fwrite(STDERR, "HARNESS: fixed core interface and valid policy mode/source required\n");
        exit(2);
    }
    $GLOBALS['policy_mode'] = $mode;
    $GLOBALS['policy_calls'] = 0;
    require $coreRoot . '/src/Shipping/YSShippingInterface.php';
    if ($mode === 'source') { require $policySource; }
}
namespace YangSheep\Ecommerce\Services\Shipping {
    if (in_array($GLOBALS['policy_mode'], ['throw', 'true', 'false', 'integer', 'null', 'array', 'wrong', 'correct'], true)) {
        final class YSOrderShippingCancellation {
            public static function provider_cancellation_policy(): mixed {
                ++$GLOBALS['policy_calls'];
                return match ($GLOBALS['policy_mode']) {
                    'throw' => throw new \RuntimeException('synthetic policy failure'),
                    'true' => true, 'false' => false, 'integer' => 1, 'null' => null,
                    'array' => ['policy' => 'merchant_manual:v1'], 'wrong' => 'merchant_manual:v2',
                    default => 'merchant_manual:v1',
                };
            }
        }
    } elseif ($GLOBALS['policy_mode'] === 'private') {
        final class YSOrderShippingCancellation { private static function provider_cancellation_policy(): string { return 'merchant_manual:v1'; } }
    } elseif ($GLOBALS['policy_mode'] === 'protected') {
        final class YSOrderShippingCancellation { protected static function provider_cancellation_policy(): string { return 'merchant_manual:v1'; } }
    } elseif ($GLOBALS['policy_mode'] === 'private-magic') {
        final class YSOrderShippingCancellation {
            private static function provider_cancellation_policy(): string { return 'merchant_manual:v1'; }
            public static function __callStatic($name, $arguments): string { return 'merchant_manual:v1'; }
        }
    } elseif ($GLOBALS['policy_mode'] === 'protected-magic') {
        final class YSOrderShippingCancellation {
            protected static function provider_cancellation_policy(): string { return 'merchant_manual:v1'; }
            public static function __callStatic($name, $arguments): string { return 'merchant_manual:v1'; }
        }
    } elseif ($GLOBALS['policy_mode'] === 'nonstatic') {
        final class YSOrderShippingCancellation { public function provider_cancellation_policy(): string { return 'merchant_manual:v1'; } }
    } elseif ($GLOBALS['policy_mode'] === 'magic') {
        final class YSOrderShippingCancellation { public static function __callStatic($name, $arguments): string { return 'merchant_manual:v1'; } }
    }
}
namespace {
    use YangSheep\YSCartPaynow\Shipping\Paynow\YSPaynowShipping711;
    use YangSheep\YSCartPaynow\Shipping\Paynow\YSPaynowShippingHilife;
    use YangSheep\YSCartPaynow\Shipping\Paynow\YSPaynowShippingFamily;
    use YangSheep\YSCartPaynow\Shipping\Paynow\YSPaynowShippingTcat;
    use YangSheep\YSCartPaynow\Shipping\Paynow\YSPaynowShippingRequester as Requester;
    foreach (['YSPaynowShipping', 'YSPaynowShipping711', 'YSPaynowShippingHilife', 'YSPaynowShippingFamily', 'YSPaynowShippingTcat', 'YSPaynowProtocol', 'YSPaynowShippingRequester'] as $class) {
        require $source . '/src/Shipping/Paynow/' . $class . '.php';
    }
    $pass = 0;
    $fail = 0;
    $policyClass = 'YangSheep\\Ecommerce\\Services\\Shipping\\YSOrderShippingCancellation';
    echo 'TRACE ' . json_encode(['mode' => $mode, 'core_class_file' => class_exists($policyClass, false)
        ? (new \ReflectionClass($policyClass))->getFileName() : null], JSON_UNESCAPED_SLASHES) . "\n";
    function policy_check(string $name, bool $ok): void {
        $ok ? ++$GLOBALS['pass'] : ++$GLOBALS['fail'];
        echo ($ok ? 'PASS ' : 'FAIL ') . $name . "\n";
    }
    function policy_seed(object $method, bool $withLabel = true): array {
        $row = ['id' => 7, 'order_id' => 42, 'provider' => 'paynow', 'shipping_method' => $method->get_id(),
            'logistics_subtype' => $method->get_service_code(), 'merchant_trade_no' => '211202115804',
            'provider_trade_no' => 'MIJA0027C22112026083', 'is_cancelled' => 0, 'status' => 'created',
            'raw_response' => '{"TotalAmount":"200","OrderNo":"211202115804"}'];
        $db = new PolicyGateDb();
        $db->rows = $withLabel ? [$row] : [];
        $GLOBALS['wpdb'] = $db;
        $GLOBALS['wire'] = [];
        return array_intersect_key($row, array_flip(['order_id', 'provider', 'shipping_method', 'logistics_subtype', 'merchant_trade_no', 'provider_trade_no'])) + ['label_id' => 7];
    }
    foreach ([new YSPaynowShipping711(), new YSPaynowShippingHilife()] as $method) {
        $service = $method->get_service_code();
        $capability = $method->get_label_cancellation_capability();
        policy_check($mode . ' service' . $service . ' capability is exact two-key ABI and readiness',
            array_keys($capability) === ['supported', 'message'] && $capability['supported'] === $ready
            && is_string($capability['message']) && ($ready || str_contains($capability['message'], 'PayNow 後台')));
        $context = policy_seed($method);
        $result = (new Requester($method))->cancel_order($context);
        echo 'TRACE ' . json_encode(['mode' => $mode, 'service' => $service, 'phase' => 'valid_bound_tuple',
            'success' => $result['success'] ?? null, 'outcome' => $result['outcome'] ?? null,
            'http_count' => count($GLOBALS['wire']), 'bound_query_count' => count($GLOBALS['wpdb']->queries)], JSON_UNESCAPED_SLASHES) . "\n";
        $ok = $ready
            ? ($result['success'] ?? null) === true && ($result['outcome'] ?? null) === 'terminal_cancelled' && count($GLOBALS['wire']) === 1
            : ($result['success'] ?? null) === false && ($result['outcome'] ?? null) === 'unsupported'
                && $GLOBALS['wire'] === [] && $GLOBALS['wpdb']->queries === [] && str_contains($result['message'] ?? '', 'PayNow 後台');
        policy_check($mode . ' service' . $service . ' valid bound tuple hits required pre-DELETE barrier', $ok);
        if ($ready) {
            [$url, $args] = $GLOBALS['wire'][0] ?? [null, []];
            policy_check($mode . ' service' . $service . ' allowed DELETE preserves original public DOC wire',
                $url === 'https://testlogistic.paynow.com.tw/api/Orderapi/CancelOrder' && ($args['method'] ?? null) === 'DELETE'
                && ($args['body'] ?? null) === ['LogisticNumber' => 'MIJA0027C22112026083', 'sno' => '1', 'PassCode' => '02EC87F0331316C0BC5373F4BFD35FA52208B67B']);
        }
        $context = policy_seed($method);
        $legacy = (new Requester($method))->cancel_order($context['provider_trade_no']);
        policy_check($mode . ' service' . $service . ' legacy bool ABI rechecks policy',
            $legacy === $ready && count($GLOBALS['wire']) === ($ready ? 1 : 0) && ($ready || $GLOBALS['wpdb']->queries === []));
        $context = policy_seed($method, false);
        $missing = (new Requester($method))->cancel_order($context);
        policy_check($mode . ' service' . $service . ' missing label cannot bypass readiness or send', $GLOBALS['wire'] === []
            && ($ready ? ($missing['outcome'] ?? null) === 'indeterminate' : ($missing['outcome'] ?? null) === 'unsupported' && $GLOBALS['wpdb']->queries === []));
    }
    $before = $GLOBALS['policy_calls'];
    foreach ([new YSPaynowShippingFamily(), new YSPaynowShippingTcat()] as $method) {
        $expected = $method->get_service_code() === '03'
            ? 'PayNow 全家店到店不支援系統作廢，請到 PayNow 後台作廢物流單。' : '這個物流方式請到 PayNow 後台作廢物流單。';
        $capability = $method->get_label_cancellation_capability();
        $context = policy_seed($method);
        $result = (new Requester($method))->cancel_order($context);
        policy_check('unsupported service' . $method->get_service_code() . ' keeps exact message and no DB/HTTP',
            $capability === ['supported' => false, 'message' => $expected] && ($result['outcome'] ?? null) === 'unsupported'
            && ($result['message'] ?? null) === $expected && $GLOBALS['wire'] === [] && $GLOBALS['wpdb']->queries === []);
    }
    policy_check('03/36 never ask new Core policy', $GLOBALS['policy_calls'] === $before);
    echo json_encode(['pass' => $pass, 'fail' => $fail, 'mode' => $mode, 'ready' => $ready,
        'boundary' => 'actual methods/Requester/Protocol and source-mode real Core class; finite bound-label DB/HTTP; no after_cancel DB integration/native/site/provider/child'], JSON_UNESCAPED_SLASHES) . "\n";
    exit($fail ? 1 : 0);
}
