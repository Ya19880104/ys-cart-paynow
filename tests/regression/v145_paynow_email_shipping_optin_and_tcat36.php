<?php
/** Actual addon init, actual Core policy and actual TCAT service36/requester/protocol. Finite settings/HTTP only. */
declare(strict_types=1);
namespace YangSheep\Ecommerce {
    final class YSEcommerce {
        public static array $settings=[];
        public static function get_instance(): self { return new self(); }
        public function get_setting($key,$default='') { return self::$settings[$key]??$default; }
        public function update_setting($key,$value): bool { self::$settings[$key]=(string)$value;return true; }
    }
}
namespace YangSheep\Ecommerce\Settings {
    final class YSSettingsRepository {
        public static function get($key,$default=null) { return \YangSheep\Ecommerce\YSEcommerce::$settings[$key]??$default; }
    }
}
namespace YangSheep\Ecommerce\Invoice {
    final class YSInvoiceRegistry { public static function get_enabled(): array { return []; } }
}
namespace YangSheep\Ecommerce\Utils {
    final class YSCrypto { public static function decrypt_from_storage($value): string { return str_starts_with($value,'enc:')?substr($value,4):''; } }
    final class YSLogger { public static function __callStatic($name,$args): void {} }
}
namespace YangSheep\Ecommerce\Models {
    final class YSOrder {
        public static string $email='';
        public static function find(int $id): ?object { return (object)['id'=>$id,'total'=>'360','billing_email'=>self::$email]; }
    }
}
namespace YangSheep\YSCartPaynow\Admin {
    final class PaynowSettings { public static function register(): void {} }
}
namespace {
    use YangSheep\Ecommerce\YSEcommerce as EC;
    use YangSheep\Ecommerce\Models\YSOrder;
    use YangSheep\Ecommerce\Services\Checkout\YSGuestEmailPolicy as Policy;
    use YangSheep\YSCartPaynow\Plugin;
    use YangSheep\YSCartPaynow\Shipping\Paynow\YSPaynowShippingTcat;
    use YangSheep\YSCartPaynow\Shipping\Paynow\YSPaynowShippingRequester as Requester;
    define('ABSPATH',__DIR__.'/');
    define('YS_ECOMMERCE_TABLE_PREFIX','ys_ec_');
    $source=$argv[1]??dirname(__DIR__,2);$core='';$tcat_only=in_array('--tcat-only',$argv,true);
    foreach($argv as $arg) { if(str_starts_with($arg,'--core-root='))$core=substr($arg,12); }
    if(!is_file($core.'/src/Services/Checkout/YSGuestEmailPolicy.php')) { fwrite(STDERR,"HARNESS_PREREQUISITE --core-root required\n");exit(2); }
    $filters=[];$actions=[];$calls=[];$pass=0;$fail=0;
    final class WP_Error { public function __construct(public string $code='',public string $message='') {} }
    function __($value,$domain=null) { return $value; }
    function sanitize_text_field($value): string { return trim(strip_tags((string)$value)); }
    function sanitize_key($value): string { return preg_replace('/[^a-z0-9_\-]/','',strtolower((string)$value)); }
    function get_option($key,$default=false) { return 'ys_cart_paynow_status_token'===$key?str_repeat('S',64):$default; }
    function add_filter($hook,$callback,$priority=10,$accepted=1): bool { $GLOBALS['filters'][$hook][]=$callback;return true; }
    function add_action($hook,$callback,$priority=10,$accepted=1): bool { $GLOBALS['actions'][$hook][]=$callback;return true; }
    function apply_filters($hook,$value,...$args) { foreach($GLOBALS['filters'][$hook]??[] as $fn)$value=$fn($value,...$args);return $value; }
    function wp_json_encode($value,$flags=0) { return json_encode($value,$flags); }
    function is_wp_error($value): bool { return $value instanceof WP_Error; }
    function wp_remote_request($url,$args=[]): array { $GLOBALS['calls'][]=[$url,$args];return ['body'=>'{"Status":"S","LogisticNumber":"SYN-TCAT-36"}','response'=>['code'=>200],'headers'=>[]]; }
    function wp_remote_retrieve_body($reply): string { return $reply['body']??''; }
    function wp_remote_retrieve_response_code($reply): int { return $reply['response']['code']??0; }
    function wp_remote_retrieve_header($reply,$name): string { return ''; }
    function check(string $name,bool $ok): void { global $pass,$fail;echo ($ok?'PASS ':'FAIL ').$name.PHP_EOL;$ok?++$pass:++$fail; }
    spl_autoload_register(static function($class) use($source): void {
        $prefix='YangSheep\\YSCartPaynow\\';
        if(str_starts_with($class,$prefix)) { $p=$source.'/src/'.str_replace('\\','/',substr($class,strlen($prefix))).'.php';if(is_file($p))require_once $p; }
    });
    require $core.'/src/Shipping/YSShippingInterface.php';
    require $core.'/src/Services/Checkout/YSGuestEmailPolicy.php';
    EC::$settings=['ys_ec_guest_email_optional'=>'1','paynow_enabled'=>'1','shipping_paynow_user_account'=>'synthetic-account','shipping_paynow_apicode'=>'enc:synthetic-api-code',
        'shipping_paynow_testmode'=>'1','shipping_paynow_sender_email'=>'sender@example.invalid','shop_email'=>'shop@example.invalid'];
    $ids=['ys_ec_paynow_ship_711','ys_ec_paynow_ship_family','ys_ec_paynow_ship_hilife','ys_ec_paynow_ship_tcat'];
    foreach($ids as $id)EC::$settings['shipping_'.$id.'_enabled']='1';
    Plugin::instance()->init();
    // 黑貓的「物流設置」運費欄在 init 接手一次；沒有啟用時不動。
    $fee='shipping_ys_ec_paynow_ship_tcat_base_fee';$on='shipping_ys_ec_paynow_ship_tcat_enabled';
    $wp_init=static function() use(&$actions): void { foreach($actions['init']??[] as $fn)$fn(); };
    $kept=EC::$settings;EC::$settings[$fee]='0';EC::$settings[$on]='0';$wp_init();
    check('WordPress init leaves the TCAT base fee alone while the method is off',$kept===array_diff_key(array_replace(EC::$settings,[$on=>'1']),[$fee=>1]) && '0'===EC::$settings[$fee]);
    EC::$settings[$on]='1';$wp_init();
    check('WordPress init takes the TCAT base fee over once the method is on','100'===EC::$settings[$fee]);
    EC::$settings[$fee]='0';$wp_init();
    check('a zero typed after the takeover stays zero','0'===EC::$settings[$fee]);
    EC::$settings=$kept;
    if(!$tcat_only) {
        $registered=apply_filters('ys_ec_guest_email_required_shipping_methods',['ys_ec_third_party_ship']);
        check('actual plugin init preserves another extension and registers four current PayNow IDs',array_merge(['ys_ec_third_party_ship'],$ids)===$registered);
        foreach($ids as $id)check($id.' actual Core policy becomes required through the registered addon hook',true===Policy::email_requirement(true,'ys_ec_payuni_credit',$id)['required']);
        $old=Policy::projection(true,['ys_ec_payuni_credit']);
        check('old two-argument Core projection retains its original keys',array_keys($old)===['optional','payment_methods','messages']);
        EC::$settings['shipping_'.$ids[1].'_enabled']='0';
        check('disabled PayNow method is not opted into the shipping requirement',false===Policy::email_requirement(true,'ys_ec_payuni_credit',$ids[1])['required']);
        EC::$settings['paynow_enabled']='0';
        check('disabled provider preserves only the other extension IDs',['ys_ec_third_party_ship']===apply_filters('ys_ec_guest_email_required_shipping_methods',['ys_ec_third_party_ship']));
        EC::$settings['paynow_enabled']='1';
    }
    $shipping=new YSPaynowShippingTcat();
    check('actual TCAT class identifies the currently configured service 36','ys_ec_paynow_ship_tcat'===$shipping->get_id() && '36'===$shipping->get_service_code() && 'home'===$shipping->get_type());
    $requester=new Requester($shipping);
    $input=['order_id'=>7,'merchant_trade_no'=>'SYN-TCAT-ORDER','product_amount'=>'360','product_name'=>'Synthetic goods',
        'sender_name'=>'Synthetic Sender','sender_phone'=>'0900000000','sender_address'=>'Synthetic origin','sender_zipcode'=>'100',
        'receiver_name'=>'Synthetic Buyer','receiver_phone'=>'0900000001','receiver_address'=>'Synthetic destination','receiver_zipcode'=>'100','collection_mode'=>'collect'];
    $missing=false;$message='';
    try{$requester->preflight($input);}catch(RuntimeException $e){$missing=true;$message=$e->getMessage();}
    check('true service36 preflight rejects missing customer email before any HTTP',$missing && []===$calls && '這張訂單沒有收件人 Email，PayNow 要求必填。請在訂單補上顧客 Email，再建立物流單'===$message);
    $result=$requester->create_order($input);
    check('true service36 direct create also remains not_sent',false===($result['success']??null) && false===($result['automatic_retry_allowed']??null) && []===$calls);
    $calls=[];YSOrder::$email='customer@example.invalid';
    $requester->preflight($input);$result=$requester->create_order($input);
    $body=$calls[0][1]['body']['JsonOrder']??'';
    $plain=openssl_decrypt(base64_decode($body,true),'DES-EDE3','123456789070828783123456',OPENSSL_NO_PADDING);
    $params=is_string($plain)?json_decode(rtrim($plain,"\0"),true):[];
    check('true service36 sends exactly once with customer email and original decimal/amount protocol',true===($result['success']??null) && 1===count($calls)
        && '36'===($params['Logistic_service']??null) && 'customer@example.invalid'===($params['Receiver_Email']??null)
        && 'sender@example.invalid'===($params['Sender_Email']??null) && '360'===($params['TotalAmount']??null));
    echo "v145 shipping email opt-in and actual TCAT36 PASS=$pass FAIL=$fail\n";
    exit($fail?1:0);
}
