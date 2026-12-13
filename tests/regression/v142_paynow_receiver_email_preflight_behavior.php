<?php
/**
 * A missing customer email stops before the PayNow create request.
 * Real requester/protocol; finite order/settings/HTTP seams, synthetic data only.
 * PHP 8.5 + mbstring + OpenSSL. No DB, HTTP, child process or WordPress bootstrap.
 * Usage: php this-file.php [exact-addon-source-root]
 */
declare(strict_types=1);

namespace YangSheep\YSCartPaynow\Shipping\Paynow {
    final class YSPaynowShipping {
        public function __construct(private string $service = '01') {}
        public function get_id(): string {
            return ['01'=>'ys_ec_paynow_ship_711', '03'=>'ys_ec_paynow_ship_family', '05'=>'ys_ec_paynow_ship_hilife', '06'=>'ys_ec_paynow_ship_tcat'][$this->service];
        }
        public function get_service_code(): string { return $this->service; }
        public function get_type(): string { return '06' === $this->service ? 'home' : 'cvs'; }
        public function get_user_account(): string { return 'synthetic-merchant-77'; }
        public function get_apicode(): string { return 'Syn14apicode!x'; }
        public function get_api_base_url(): string { return 'https://testlogistic.paynow.com.tw'; }
    }
}

namespace YangSheep\Ecommerce\Models {
    final class YSOrder {
        public static array $orders = [];
        public static function find(int $id): ?object {
            return isset(self::$orders[$id]) ? (object) self::$orders[$id] : null;
        }
    }
}

namespace YangSheep\Ecommerce\Utils {
    final class YSLogger {
        public static array $events = [];
        public static function __callStatic($name, $args): void { self::$events[] = [$name, $args]; }
    }
}

namespace YangSheep\Ecommerce {
    final class YSEcommerce {
        public static array $settings = [];
        public static function get_instance(): self { return new self(); }
        public function get_setting($key, $default = '') { return self::$settings[$key] ?? $default; }
    }
}

namespace {
    use YangSheep\Ecommerce\Models\YSOrder;
    use YangSheep\Ecommerce\Utils\YSLogger;
    use YangSheep\Ecommerce\YSEcommerce;
    use YangSheep\YSCartPaynow\Shipping\Paynow\YSPaynowProtocol;
    use YangSheep\YSCartPaynow\Shipping\Paynow\YSPaynowShipping;
    use YangSheep\YSCartPaynow\Shipping\Paynow\YSPaynowShippingRequester;

    define('ABSPATH', __DIR__ . '/');
    define('YS_ECOMMERCE_TABLE_PREFIX', 'ys_ec_');
    const REQUIRED_EMAIL_MESSAGE = '這張訂單沒有收件人 Email，PayNow 要求必填。請在訂單補上顧客 Email，再建立物流單';
    $root = isset($argv[1]) ? rtrim($argv[1], '/\\') : dirname(__DIR__, 2);
    $pass = 0;
    $fail = 0;
    $calls = [];
    $filtered = [];
    $encoded = 0;

    final class WP_Error {
        public function __construct(public string $code = '', public string $message = '') {}
        public function get_error_message(): string { return $this->message; }
    }
    function __($text, $domain = null) { return $text; }
    function sanitize_text_field($value): string { return trim(strip_tags((string) $value)); }
    function is_email($value) { return is_string($value) && false !== filter_var($value, FILTER_VALIDATE_EMAIL) ? $value : false; }
    function sanitize_email($value): string { return (string) filter_var((string) $value, FILTER_SANITIZE_EMAIL); }
    function wp_json_encode($value, $flags = 0) {
        ++$GLOBALS['encoded'];
        return json_encode($value, $flags);
    }
    function apply_filters($hook, $value, ...$args) {
        if ('ys_ec_paynow_shipping_create_params' === $hook) { $GLOBALS['filtered'][] = $value; }
        return $value;
    }
    function is_wp_error($value): bool { return $value instanceof WP_Error; }
    function wp_remote_request($url, $args = []): array {
        $GLOBALS['calls'][] = [$url, $args];
        return ['body'=>'{"Status":"S","LogisticNumber":"SYNTHETIC-LN-1"}', 'response'=>['code'=>200], 'headers'=>['content-type'=>'application/json']];
    }
    function wp_remote_retrieve_body($reply): string { return $reply['body'] ?? ''; }
    function wp_remote_retrieve_response_code($reply): int { return $reply['response']['code'] ?? 0; }
    function wp_remote_retrieve_header($reply, $key): string { return $reply['headers'][strtolower($key)] ?? ''; }

    function check(string $name, bool $ok): void {
        global $pass, $fail;
        echo ($ok ? 'PASS ' : 'FAIL ') . $name . PHP_EOL;
        $ok ? ++$pass : ++$fail;
    }
    function reset_world($model_email = ''): void {
        $GLOBALS['calls'] = [];
        $GLOBALS['filtered'] = [];
        $GLOBALS['encoded'] = 0;
        YSLogger::$events = [];
        YSEcommerce::$settings = ['shipping_paynow_sender_email'=>'sender@example.invalid', 'shop_email'=>'shop@example.invalid'];
        YSOrder::$orders = [7=>['id'=>7, 'total'=>'360.50', 'billing_email'=>$model_email,
            'cvs_store_id'=>'SYN001', 'cvs_store_name'=>'合成門市', 'cvs_store_addr'=>'合成門市地址']];
    }
    function input(array $extra = []): array {
        return array_replace(['order_id'=>7, 'merchant_trade_no'=>'SYNTHETIC-ORDER-7', 'product_amount'=>'360.50',
            'product_name'=>'合成商品', 'sender_name'=>'合成寄件人', 'sender_phone'=>'0900000000',
            'sender_zipcode'=>'100', 'sender_address'=>'合成寄件地址', 'receiver_name'=>'合成顧客',
            'receiver_phone'=>'0900000001', 'receiver_zipcode'=>'100', 'receiver_address'=>'合成收件地址',
            'receiver_store_id'=>'SYN001', 'collection_mode'=>'collect'], $extra);
    }
    function preflight_result(YSPaynowShippingRequester $requester, array $data): array {
        try {
            $requester->preflight($data);
            return ['rejected'=>false, 'message'=>''];
        } catch (\RuntimeException $error) {
            return ['rejected'=>true, 'message'=>$error->getMessage()];
        }
    }
    function not_sent(array $result): bool {
        return false === ($result['success'] ?? null)
            && 'provider_failed' === ($result['outcome'] ?? null)
            && false === ($result['automatic_retry_allowed'] ?? null)
            && REQUIRED_EMAIL_MESSAGE === ($result['message'] ?? null);
    }
    function sent_params(): array {
        $call = end($GLOBALS['calls']);
        if (!is_array($call)) { return []; }
        $body = $call[1]['body']['JsonOrder'] ?? '';
        $decoded = is_string($body) ? base64_decode($body, true) : false;
        $plain = false !== $decoded ? openssl_decrypt($decoded, 'DES-EDE3', '123456789070828783123456', OPENSSL_NO_PADDING) : false;
        return is_string($plain) ? (json_decode(rtrim($plain, "\0"), true) ?? []) : [];
    }

    if (!function_exists('mb_substr') || !function_exists('openssl_encrypt')) {
        fwrite(STDERR, "HARNESS_PREREQUISITE mbstring/OpenSSL required\n");
        exit(2);
    }
    require $root . '/src/Shipping/Paynow/YSPaynowProtocol.php';
    require $root . '/src/Shipping/Paynow/YSPaynowShippingRequester.php';

    foreach (['01','03','05','06'] as $service) {
        reset_world();
        $requester = new YSPaynowShippingRequester(new YSPaynowShipping($service));
        $result = preflight_result($requester, input());
        check($service . ' missing customer email: public preflight rejects with the actionable customer-email message',
            true === $result['rejected'] && REQUIRED_EMAIL_MESSAGE === $result['message']);
        check($service . ' missing customer email: preflight performs no HTTP, create filter, encryption or result log',
            [] === $calls && [] === $filtered && 0 === $encoded && [] === YSLogger::$events);
        $result = $requester->create_order(input());
        check($service . ' missing customer email: direct create is not_sent, not an uncertain provider outcome', not_sent($result));
        check($service . ' missing customer email: direct create never sends or prepares a provider payload',
            [] === $calls && [] === $filtered && 0 === $encoded && [] === YSLogger::$events);
    }

    foreach (['empty'=>'', 'spaces'=>'   ', 'markup-only'=>'<b></b>', 'null'=>null, 'array'=>['buyer@example.invalid']] as $name=>$value) {
        reset_world('model@example.invalid');
        $requester = new YSPaynowShippingRequester(new YSPaynowShipping());
        $data = input(['receiver_email'=>$value]);
        $pre = preflight_result($requester, $data);
        $result = $requester->create_order($data);
        check('explicit ' . $name . ' receiver email is not replaced by model/shop/sender/admin data',
            $pre['rejected'] && REQUIRED_EMAIL_MESSAGE === $pre['message'] && not_sent($result)
            && [] === $calls && [] === $filtered);
    }

    foreach (['missing'=>'', 'different'=>'different-shop@example.invalid'] as $name=>$shop) {
        reset_world();
        YSEcommerce::$settings['shop_email'] = $shop;
        $result = (new YSPaynowShippingRequester(new YSPaynowShipping()))->create_order(input());
        check($name . ' shop email cannot supply a missing customer email', not_sent($result) && [] === $calls);
    }

    foreach (['01','03','05','06'] as $service) {
        reset_world('buyer@example.invalid');
        $requester = new YSPaynowShippingRequester(new YSPaynowShipping($service));
        $pre = preflight_result($requester, input());
        check($service . ' valid customer email: preflight is read-only and passes', !$pre['rejected'] && [] === $calls && [] === $filtered);
        $result = $requester->create_order(input());
        $params = sent_params();
        check($service . ' valid customer email: real protocol sends once with the original customer and sender emails',
            true === ($result['success'] ?? null) && 1 === count($calls) && 1 === count($filtered)
            && 'buyer@example.invalid' === ($params['Receiver_Email'] ?? null)
            && 'sender@example.invalid' === ($params['Sender_Email'] ?? null));
        check($service . ' valid customer email: merchant number, decimal amount, collection mode and pass code remain exact',
            'SYNTHETIC-ORDER-7' === ($params['OrderNo'] ?? null) && '360.50' === ($params['TotalAmount'] ?? null)
            && $service === ($params['Logistic_service'] ?? null) && '01' === ($params['DeliverMode'] ?? null)
            && YSPaynowProtocol::pass_code('synthetic-merchant-77', 'SYNTHETIC-ORDER-7', '360.50', 'Syn14apicode!x') === ($params['PassCode'] ?? null));
    }

    reset_world('buyer@example.invalid');
    YSEcommerce::$settings['shipping_paynow_sender_email'] = '';
    $result = (new YSPaynowShippingRequester(new YSPaynowShipping()))->create_order(input());
    $params = sent_params();
    check('sender fallback remains shop-only while the receiver remains the customer', true === ($result['success'] ?? null)
        && 'shop@example.invalid' === ($params['Sender_Email'] ?? null) && 'buyer@example.invalid' === ($params['Receiver_Email'] ?? null));

    reset_world('model@example.invalid');
    $requester = new YSPaynowShippingRequester(new YSPaynowShipping());
    $result = $requester->create_order(input(['receiver_email'=>'passed@example.invalid']));
    check('explicit nonempty customer email keeps precedence over the model', true === ($result['success'] ?? null)
        && 'passed@example.invalid' === (sent_params()['Receiver_Email'] ?? null));

    reset_world('buyer@example.invalid');
    $requester = new YSPaynowShippingRequester(new YSPaynowShipping());
    $before = preflight_result($requester, input());
    YSOrder::$orders[7]['billing_email'] = '';
    $result = $requester->create_order(input());
    check('email removed after preflight: direct create rechecks before any request', !$before['rejected'] && not_sent($result) && [] === $calls);

    reset_world();
    $requester = new YSPaynowShippingRequester(new YSPaynowShipping());
    $first = preflight_result($requester, input());
    YSOrder::$orders[7]['billing_email'] = 'fixed-customer@example.invalid';
    $second = preflight_result($requester, input());
    $result = $requester->create_order(input());
    check('the same order can be retried after the merchant fills the customer email', $first['rejected'] && !$second['rejected']
        && true === ($result['success'] ?? null) && 1 === count($calls)
        && 'fixed-customer@example.invalid' === (sent_params()['Receiver_Email'] ?? null));

    echo "v142 receiver email preflight PASS=$pass FAIL=$fail\n";
    exit($fail ? 1 : 0);
}
