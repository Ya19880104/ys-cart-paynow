<?php
/**
 * True fixed WP OPTIONS/Allow functions + true Core inbound permission + addon entries.
 * Finite REST request/response/server, settings/limiter/orderless seams. No HTTP/DB/child.
 * Usage: php this-file.php [addon-root] --core-root=[exact-core-root]
 */
declare(strict_types=1);

namespace YangSheep\Ecommerce {
    final class YSEcommerce {
        public static int $reads = 0;
        public static array $settings = [];
        public static function get_instance(): self { return new self(); }
        public function get_setting($key, $default = '') {
            ++self::$reads;
            return self::$settings[$key] ?? $default;
        }
    }
}
namespace YangSheep\Ecommerce\Utils {
    final class YSLogger {
        public static array $entries = [];
        public static function __callStatic($level, $args): void { self::$entries[] = [$level, $args]; }
    }
}
namespace YangSheep\Ecommerce\Security {
    final class YSRateLimiter {
        public static int $calls = 0;
        public static function check($key, $limit, $window): bool { ++self::$calls; return true; }
    }
}
namespace {
    use YangSheep\Ecommerce\Security\YSRateLimiter;
    use YangSheep\Ecommerce\Utils\YSLogger;
    use YangSheep\Ecommerce\YSEcommerce;
    use YangSheep\YSCartPaynow\Plugin;
    use YangSheep\YSCartPaynow\Shipping\Paynow\YSPaynowStatusCallback;
    use YangSheep\YSCartPaynow\Shipping\Paynow\YSPaynowStoreSelector;

    define('ABSPATH', __DIR__.'/');
    define('MINUTE_IN_SECONDS', 60);
    $root = isset($argv[1]) ? rtrim($argv[1], '/\\') : dirname(__DIR__, 2);
    $core = '';
    foreach ($argv as $arg) { if (str_starts_with($arg, '--core-root=')) { $core = substr($arg, 12); } }
    if ('' === $core || !is_file($core.'/src/Security/YSInboundPermission.php')) {
        fwrite(STDERR, "HARNESS_PREREQUISITE exact --core-root required\n"); exit(2);
    }
    $pass=0; $fail=0; $routes=[]; $transients=[];
    $status_token = str_repeat('S', 64);
    final class WP_Error {
        public function __construct(private string $code='', private string $message='', private array $data=[]) {}
        public function get_error_code(): string { return $this->code; }
        public function get_error_data(): array { return $this->data; }
    }
    final class WP_REST_Response {
        private $data; private int $status; private array $headers; private string $matched='';
        public function __construct($data=null, int $status=200, array $headers=[]) { $this->data=$data; $this->status=$status; $this->headers=$headers; }
        public function set_data($data): void { $this->data=$data; }
        public function get_data() { return $this->data; }
        public function get_status(): int { return $this->status; }
        public function set_matched_route($route): void { $this->matched=$route; }
        public function get_matched_route(): string { return $this->matched; }
        public function header($name,$value): void { $this->headers[$name]=$value; }
        public function get_headers(): array { return $this->headers; }
    }
    final class WP_REST_Request {
        public int $body_reads=0; public int $type_reads=0;
        private array $attributes=[]; private array $url_params=[];
        public function __construct(private string $method='POST', private string $route='', private string $body='', private string $ctype='', private array $query=[]) {}
        public function get_method(): string { return $this->method; }
        public function get_route(): string { return $this->route; }
        public function get_body(): string { ++$this->body_reads; return $this->body; }
        public function get_content_type(): array { ++$this->type_reads; return ['value'=>strtolower(trim(explode(';',$this->ctype,2)[0]))]; }
        public function get_header($key): string { return 'content-type'===strtolower($key) ? $this->ctype : ''; }
        public function get_body_params(): array { $params=[]; if (str_starts_with($this->ctype,'application/x-www-form-urlencoded')) { parse_str($this->body,$params); } return $params; }
        public function get_json_params() { return str_starts_with($this->ctype,'application/json') ? json_decode($this->body,true) : null; }
        public function get_query_params(): array { return $this->query; }
        public function get_params(): array { return array_replace($this->url_params,$this->query,$this->get_body_params()); }
        public function get_param($key) { return $this->get_params()[$key] ?? null; }
        public function set_url_params($params): void { $this->url_params=$params; }
        public function set_attributes($attrs): void { $this->attributes=$attrs; }
        public function get_attributes(): array { return $this->attributes; }
    }
    final class FixedMetadataServer {
        public int $handler_calls=0;
        public function __construct(private array $routes) {
            foreach ($this->routes as &$endpoints) {
                foreach ($endpoints as &$endpoint) {
                    $callee=$endpoint['callback'];
                    $endpoint['callback']=function(...$args) use($callee) {
                        ++$this->handler_calls;
                        return call_user_func($callee,...$args);
                    };
                }
                unset($endpoint);
            }
            unset($endpoints);
        }
        public function get_routes(): array { return $this->routes; }
        public function dispatch_registered(string $route,WP_REST_Request $request) {
            return call_user_func($this->routes[$route][0]['callback'],$request);
        }
        public function get_data_for_route($route,$endpoints,$context): array {
            // Finite metadata projection only; the two real WP functions below own permission/Allow calls.
            return ['route'=>$route,'context'=>$context,'methods'=>array_keys($endpoints[0]['methods'])];
        }
    }
    function __($text,$domain=null) { return $text; }
    function sanitize_key($value): string { return preg_replace('/[^a-z0-9_\-]/','',strtolower((string)$value)); }
    function sanitize_text_field($value): string { return trim(strip_tags((string)$value)); }
    function wp_unslash($value) { return is_string($value) ? stripslashes($value) : $value; }
    function current_time($format): string { return '2026-12-11 16:00:00'; }
    function is_wp_error($value): bool { return $value instanceof WP_Error; }
    function get_option($key,$default=false) { return 'ys_cart_paynow_status_token'===$key ? $GLOBALS['status_token'] : $default; }
    function get_transient($key) { return $GLOBALS['transients'][$key] ?? false; }
    function wp_parse_url($url,$component=-1) { return parse_url($url,$component); }
    function esc_url_raw($url): string { return (string)$url; }
    function wp_validate_redirect($url,$fallback=''): string { return is_string($url) && str_starts_with($url,'https://synthetic.example.invalid/') ? $url : $fallback; }
    function home_url($path=''): string { return 'https://synthetic.example.invalid'.$path; }
    function register_rest_route($namespace,$route,$args): void {
        $args['methods']=array_fill_keys(explode(',',str_replace(' ','',$args['methods'])),true);
        $GLOBALS['routes']['/'.$namespace.$route]=[$args];
    }
    function check(string $name,bool $ok): void { global $pass,$fail; echo ($ok?'PASS ':'FAIL ').$name.PHP_EOL; $ok?++$pass:++$fail; }
    function reset_effects(): void { YSEcommerce::$reads=0; YSLogger::$entries=[]; YSRateLimiter::$calls=0; }
    function metadata_request(string $route,string $body=''): array {
        $request=new WP_REST_Request('OPTIONS',$route,$body,'');
        $server=new FixedMetadataServer([$route=>$GLOBALS['routes'][$route]]);
        $response=rest_handle_options_request(null,$server,$request);
        $response=rest_send_allow_header($response,$server,$request);
        return [$response,$request,$server];
    }
    spl_autoload_register(static function($class) use($root): void {
        $prefix='YangSheep\\YSCartPaynow\\';
        if (str_starts_with($class,$prefix)) {
            $file=$root.'/src/'.str_replace('\\','/',substr($class,strlen($prefix))).'.php';
            if (is_file($file)) { require_once $file; }
        }
    });
    require $core.'/src/Security/YSInboundPermission.php';
    require __DIR__.'/fixtures/paynow-wp-rest-options-functions.php';
    Plugin::instance()->register_legacy_store_callback_route();
    YSEcommerce::$settings=['paynow_enabled'=>'1','shipping_ys_ec_paynow_ship_711_enabled'=>'1'];

    foreach (['store','status'] as $kind) {
        $route='/ys-ecommerce/v1/paynow/'.$kind.'-callback';
        check($kind.' callback registration remains POST-only', ['POST'=>true] === $routes[$route][0]['methods']);
        reset_effects();
        [$response,$request,$server]=metadata_request($route);
        check($kind.' real WP OPTIONS remains 200 and exposes POST in Allow',200===$response->get_status() && 'POST'===($response->get_headers()['Allow']??''));
        check($kind.' OPTIONS has zero settings/body/type/guard/rate/handler effects',0===YSEcommerce::$reads && 0===$request->body_reads && 0===$request->type_reads
            && []===YSLogger::$entries && 0===YSRateLimiter::$calls && 0===$server->handler_calls);
        reset_effects();
        [$response,$request]=metadata_request($route,str_repeat('x',65537));
        check($kind.' OPTIONS metadata does not parse or cap a synthetic body',200===$response->get_status() && 'POST'===($response->get_headers()['Allow']??'')
            && 0===$request->body_reads && []===YSLogger::$entries);
    }

    reset_effects();
    $route='/ys-ecommerce/v1/paynow/status-callback';
    $server=new FixedMetadataServer([$route=>$routes[$route]]);
    $request=new WP_REST_Request('POST',$route,'','application/x-www-form-urlencoded',['token'=>$status_token]);
    $response=$server->dispatch_registered($route,$request);
    check('handler counter is live: the registered real POST callee reaches safe payload-400 without DB or HTTP',
        1===$server->handler_calls && $response instanceof WP_REST_Response && 400===$response->get_status() && 0===YSRateLimiter::$calls);

    reset_effects();
    $request=new WP_REST_Request('POST','/ys-ecommerce/v1/paynow/store-callback','','');
    $result=Plugin::store_callback_permission($request);
    check('empty-type store POST stays 415 with a normalized empty content-type diagnostic',$result instanceof WP_Error
        && 415===($result->get_error_data()['status']??null) && ''===(YSLogger::$entries[0][1][2]['content_type']??null));
    reset_effects();
    $request=new WP_REST_Request('POST','/ys-ecommerce/v1/paynow/store-callback',str_repeat('x',65537),'application/x-www-form-urlencoded');
    $result=Plugin::store_callback_permission($request);
    check('oversize POST remains 413',$result instanceof WP_Error && 413===($result->get_error_data()['status']??null));

    $fields=['orderno'=>'SYN-7','OriginOrderno'=>'SYN-7','PayNowLogisticCode'=>'5202','Detail_Status_Description'=>'合成運送狀態','paymentno'=>'SYN-P7',
        'StoreDate'=>'20261211','StoreTime'=>'160000','LogisticNumber'=>'SYN-L7'];
    $request=new WP_REST_Request('POST','/ys-ecommerce/v1/paynow/status-callback',http_build_query($fields),'application/x-www-form-urlencoded',['token'=>$status_token]);
    reset_effects();
    $permission=Plugin::status_callback_permission($request);
    $parsed=(new ReflectionMethod(YSPaynowStatusCallback::class,'fields'))->invoke(null,$request);
    check('documented HTTP form status fields pass true Core guard and real bounded parser',true===$permission && is_array($parsed)
        && $fields===$parsed && 0===YSRateLimiter::$calls && []===YSLogger::$entries);

    foreach ([
        'missing'=>[null,'token_missing'], 'empty'=>['','token_missing'],
        'mismatch'=>['synthetic-wrong-token','token_mismatch'],
        'array'=>[['synthetic-value'],'invalid_type'], 'boolean'=>[false,'invalid_type'], 'integer'=>[7,'invalid_type'],
    ] as $name=>[$token,$reason]) {
        reset_effects();
        $query=null===$token?[]:['token'=>$token];
        $request=new WP_REST_Request('POST','/ys-ecommerce/v1/paynow/status-callback',http_build_query($fields),'application/x-www-form-urlencoded',$query);
        $permission=Plugin::status_callback_permission($request);
        $before=$request->body_reads;
        $response=YSPaynowStatusCallback::handle($request);
        check($name.' token remains 403 before payload parsing and consumes only the failed-verification limiter',true===$permission
            && 403===$response->get_status() && 1===YSRateLimiter::$calls && $before===$request->body_reads
            && 'PayNow 貨態通知驗證失敗。'===(YSLogger::$entries[0][1][1]??null));
        check($name.' token diagnostic contains only a safe verification stage and reason',
            ['stage'=>'query_token','reason'=>$reason]===(YSLogger::$entries[0][1][2]??null));
    }
    reset_effects();
    $status_token='';
    $request=new WP_REST_Request('POST','/ys-ecommerce/v1/paynow/status-callback','must-not-be-logged','application/x-www-form-urlencoded',['token'=>str_repeat('S',64)]);
    $response=YSPaynowStatusCallback::handle($request);
    check('unconfigured local token remains 403 before payload parsing with one failed-verification check',
        403===$response->get_status() && 0===$request->body_reads && 1===YSRateLimiter::$calls);
    check('unconfigured local token diagnostic contains no supplied token, body or URL',
        ['stage'=>'query_token','reason'=>'token_not_configured']===(YSLogger::$entries[0][1][2]??null));
    $status_token=str_repeat('S',64);
    reset_effects();
    $request=new WP_REST_Request('POST','/ys-ecommerce/v1/paynow/status-callback','','application/x-www-form-urlencoded',['token'=>$status_token]);
    $response=YSPaynowStatusCallback::handle($request);
    check('authenticated empty payload stays 400 and does not spend the verification-failure bucket',400===$response->get_status() && 0===YSRateLimiter::$calls);
    check('payload validation diagnostic is distinct from authentication and contains only a safe reason',
        1===count(YSLogger::$entries) && ['stage'=>'payload_validation','reason'=>'required_fields_missing_or_invalid']===(YSLogger::$entries[0][1][2]??null));

    $transients['ys_ec_paynow_map_synthetic-map']=['shipping_id'=>'ys_ec_paynow_ship_711','cart_scope'=>'default','return_url'=>'https://synthetic.example.invalid/checkout/'];
    $request=new WP_REST_Request('POST','/ys-ecommerce/v1/paynow/store-callback',http_build_query(['storeid'=>'SYN001','storename'=>'合成門市','storeaddress'=>'合成地址','storetel'=>'0900000000']),
        'application/x-www-form-urlencoded',['temp_id'=>'synthetic-map']);
    reset_effects();
    $permission=Plugin::store_callback_permission($request);
    $parsed=YSPaynowStoreSelector::parse_store_callback($request);
    check('reference store form still passes true guard and actual opaque-context parser',true===$permission && is_array($parsed)
        && 'SYN001'===($parsed['store_id']??null) && '合成門市'===($parsed['store_name']??null) && 0===YSRateLimiter::$calls);

    echo "v143 OPTIONS and callback boundaries PASS=$pass FAIL=$fail\n";
    exit($fail?1:0);
}
