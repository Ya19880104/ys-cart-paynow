<?php
declare(strict_types=1);
namespace YangSheep\Ecommerce { class YSEcommerce { public static array $settings=[]; public static function get_instance(){return new self;} public function get_setting($k,$d=''){return self::$settings[$k]??$d;} } }
namespace YangSheep\Ecommerce\Utils { class YSCrypto { public static function decrypt_from_storage($s){return str_starts_with($s,'enc:')?substr($s,4):'';} } class YSLogger {public static array $events=[]; public static function __callStatic($n,$a){self::$events[]=[$n,$a];}} }
namespace YangSheep\Ecommerce\Shipping { interface YSShippingInterface {} }
namespace YangSheep\Ecommerce\Security { class YSInboundPermission {public static int $calls=0;public static function build($c,$o=[]){++self::$calls;return static fn($r)=>true;}} }
namespace YangSheep\YSCartPaynow\Shipping\Paynow { function header($s){echo '<!-- '.htmlspecialchars($s,ENT_QUOTES).' -->';} }
namespace { define('ABSPATH',__DIR__.'/'); define('YS_CART_PAYNOW_DIR',dirname(__DIR__,2).'/'); define('MINUTE_IN_SECONDS',60); define('YS_ECOMMERCE_TABLE_PREFIX','ys_ec_');
class WP_Error {public function __construct(public $code,public $message='',public $data=[]){} public function get_error_code(){return $this->code;}}
class WP_REST_Response {public function __construct(public $data=null,public $status=200,public $headers=[]){} public function get_status(){return $this->status;}public function get_data(){return $this->data;}public function get_headers(){return $this->headers;}}
class WP_REST_Request { public function get_method(): string { return 'POST'; }public function __construct(public array $params=[]){} public string $ctype="application/x-www-form-urlencoded";public function get_route(){return $this->params["route"]??"";} public function get_params(){return $this->params;} public function get_param($k){return $this->params[$k]??null;} public function get_query_params(){return $this->params;} public function get_body_params(){return $this->params;} public function get_body(){return '';} public function get_content_type(){return ['value'=>$this->ctype];} public function get_header($k){return '';}}
$GLOBALS['options']=[];$GLOBALS['transients']=[];$GLOBALS['routes']=[];
function esc_html__($s,$d=null){return htmlspecialchars($s,ENT_QUOTES);} function esc_attr($s){return htmlspecialchars((string)$s,ENT_QUOTES);}function esc_url($s){return str_replace('&','&#038;',$s);} function esc_js($s){return addslashes($s);} function __($s,$d=null){return $s;} function sanitize_key($s){return preg_replace('/[^a-z0-9_\-]/','',strtolower($s));} function sanitize_text_field($s){return trim(strip_tags((string)$s));} function wp_unslash($s){return $s;} function get_current_user_id(){return 7;} function current_time($v){return $v==='mysql'?'2026-12-07 00:00:00':1796601600;} function wp_generate_uuid4(){return '11111111-2222-4333-8444-555555555555';} function wp_generate_password($l,$s=true,$x=false){return str_repeat('p',$l);} function get_option($k,$d=false){return $GLOBALS['options'][$k]??$d;} function add_option($k,$v,$x='',$a=false){if(isset($GLOBALS['options'][$k]))return false;$GLOBALS['options'][$k]=$v;return true;} function set_transient($k,$v,$t){$GLOBALS['transients'][$k]=$v;return true;} function get_transient($k){return $GLOBALS['transients'][$k]??false;} function delete_transient($k){unset($GLOBALS['transients'][$k]);return true;} function rest_url($p){return 'https://offline.invalid/wp-json/'.$p;} function home_url($p=''){return 'https://offline.invalid'.$p;} function esc_url_raw($s){return $s;} function wp_validate_redirect($u,$d){return str_starts_with($u,'https://offline.invalid/')?$u:$d;} function add_query_arg($a,$b=null,$c=null){$args=is_array($a)?$a:[$a=>$b];$url=is_array($a)?$b:$c;return $url.(str_contains($url,'?')?'&':'?').http_build_query($args);} function register_rest_route($ns,$route,$args){$GLOBALS['routes'][$route]=$args;} function wp_json_encode($v,$flags=0){return json_encode($v,$flags);} function is_wp_error($x){return $x instanceof WP_Error;}
spl_autoload_register(function($c){$p='YangSheep\\YSCartPaynow\\';if(str_starts_with($c,$p)){$f=YS_CART_PAYNOW_DIR.'src/'.str_replace('\\','/',substr($c,strlen($p))).'.php';if(is_file($f))require_once $f;}});
if(in_array('--ack',$argv,true)){ob_start();$ok=\YangSheep\YSCartPaynow\Plugin::serve_callback_response(false,new WP_REST_Response('OK',200),new WP_REST_Request(['route'=>'/ys-ecommerce/v1/paynow/status-callback']),null);$out=ob_get_clean();echo $ok&&$out==='OK'?'ACK-OK':'ACK-BAD';exit;}
if(in_array('--map',$argv,true)){\YangSheep\Ecommerce\YSEcommerce::$settings=['shipping_paynow_user_account'=>'offline-account','shipping_paynow_apicode'=>'enc:12345678','shipping_paynow_testmode'=>'1','shipping_ys_ec_paynow_ship_711_enabled'=>'1','paynow_enabled'=>'1'];$m=\YangSheep\YSCartPaynow\Shipping\Paynow\YSPaynowStoreSelector::build_map_form_data('ys_ec_paynow_ship_711');\YangSheep\YSCartPaynow\Shipping\Paynow\YSPaynowStoreSelector::render_map_page(new WP_REST_Request(['temp_id'=>$m['temp_id']]));exit;}
if(in_array('--callback',$argv,true)){\YangSheep\Ecommerce\YSEcommerce::$settings=['shipping_paynow_user_account'=>'offline-account','shipping_paynow_apicode'=>'enc:12345678','shipping_paynow_testmode'=>'1','shipping_ys_ec_paynow_ship_711_enabled'=>'1','paynow_enabled'=>'1'];$m=\YangSheep\YSCartPaynow\Shipping\Paynow\YSPaynowStoreSelector::build_map_form_data('ys_ec_paynow_ship_711','group_a','https://offline.invalid/one-page/?flow=1&keep=2');\YangSheep\YSCartPaynow\Shipping\Paynow\YSPaynowStoreSelector::handle_store_callback(new WP_REST_Request(['temp_id'=>$m['temp_id'],'storeid'=>'991001','storename'=>'離線測試門市','storeaddress'=>'合成地址']));exit;}
$fail=0;$pass=0;function check($n,$ok){global $fail,$pass;echo ($ok?'PASS ':'FAIL ').$n.PHP_EOL;$ok?++$pass:++$fail;}
use YangSheep\YSCartPaynow\Shipping\Paynow\YSPaynowCredentials as C;
use YangSheep\YSCartPaynow\Shipping\Paynow\YSPaynowStoreSelector as S;
use YangSheep\YSCartPaynow\Plugin as P;
use YangSheep\Ecommerce\YSEcommerce as E;
check('central credentials exists',class_exists(C::class));
P::instance()->register_legacy_store_callback_route();
check('disabled store callback still registered',isset($GLOBALS['routes']['/paynow/store-callback']));
check('disabled status callback still registered',isset($GLOBALS['routes']['/paynow/status-callback']));
check('map bridge route registered',isset($GLOBALS['routes']['/paynow/store-map']));
if(class_exists(C::class)){
 E::$settings=['shipping_paynow_merchant_id'=>'legacy-account','shipping_paynow_hash_key'=>'enc:12345678','shipping_paynow_hash_iv'=>'enc:12345678'];check('old credentials are not accepted',!C::ready());
 $t=C::ensure_status_token();check('token generated before callbacks',strlen($t)>=32);check('token stable across calls',$t===C::ensure_status_token());
 E::$settings=['shipping_paynow_user_account'=>'offline-account','shipping_paynow_apicode'=>'enc:12345678','shipping_paynow_testmode'=>'1','shipping_ys_ec_paynow_ship_711_enabled'=>'1','shipping_ys_ec_paynow_ship_family_enabled'=>'1','paynow_enabled'=>'1'];
 check('new two credentials ready',C::ready()); P::store_callback_permission(new WP_REST_Request()); check('old core does not count valid callbacks before verification',\YangSheep\Ecommerce\Security\YSInboundPermission::$calls===0); $badType=new WP_REST_Request();$badType->ctype='application/octet-stream';check('shape guard still rejects invalid content type',P::store_callback_permission($badType) instanceof WP_Error);
 foreach(['text/plain','','multipart/form-data','application/json','application/x-www-form-urlencoded'] as $ct){$st=new WP_REST_Request();$st->ctype=$ct;check('status callback accepts '.(''===$ct?'missing content type':$ct).' like reference',true===P::status_callback_permission($st));}
 $sm=new WP_REST_Request();$sm->ctype='multipart/form-data';check('store callback accepts multipart form posts',true===P::store_callback_permission($sm));$sm->ctype='';check('store callback still requires a form content type',P::store_callback_permission($sm) instanceof WP_Error);check('test environment domain',C::base_url()==='https://testlogistic.paynow.com.tw');
 if(method_exists(S::class,'get_map_request')){
  $map=S::build_map_form_data('ys_ec_paynow_ship_711','group_a','https://offline.invalid/one-page/');
  check('map URL is local POST bridge',is_array($map)&&str_contains($map['map_url'],'/paynow/store-map'));
  $form=is_array($map)?S::get_map_request($map['temp_id']):false;
  check('supplier map action follows reference',is_array($form)&&$form['action']==='https://testlogistic.paynow.com.tw/Member/Order/Choselogistics');
  check('supplier map form uses exact account/service fields',is_array($form)&&$form['fields']['user_account']==='offline-account'&&$form['fields']['Logistic_serviceID']==='01'&&$form['fields']['source']==='shipping_choose_cvs');
  check('callback path remains fixed',is_array($form)&&str_contains($form['fields']['returnUrl'],'/paynow/store-callback'));
  check('callback binds map context',is_array($form)&&str_contains($form['fields']['returnUrl'],$map['temp_id']));
  check('map never uses old envelope',is_array($form)&&!isset($form['fields']['HashData'])&&!isset($form['fields']['EncryptData']));
  $req=new WP_REST_Request(['temp_id'=>$map['temp_id'],'storeid'=>'991001','storename'=>'離線測試門市','storeaddress'=>'合成地址','storetel'=>'00000000']);
  $info=S::parse_store_callback($req);
  check('reference lowercase fields fill store',is_array($info)&&$info['store_id']==='991001'&&$info['store_name']==='離線測試門市');
  check('reference address and phone fields fill store',is_array($info)&&$info['store_address']==='合成地址'&&$info['store_phone']==='00000000');
  check('return page and scope survive',is_array($info)&&$info['cart_scope']==='group_a'&&str_contains($info['return_url'],'/one-page/'));
  check('unbound callback rejected',S::parse_store_callback(new WP_REST_Request(['temp_id'=>'unknown','storeid'=>'991001'])) instanceof WP_Error);
  check('unsupported service rejected',false===S::build_map_form_data('unrelated'));
  $oldTransients=$GLOBALS['transients'];E::$settings['paynow_enabled']='0';$ignored=S::handle_store_callback(new WP_REST_Request());check('disabled store callback ACK without writing', $ignored instanceof WP_REST_Response&&$ignored->get_status()===200&&$GLOBALS['transients']===$oldTransients);
  $args=[PHP_BINARY,'-n','-d','sys_temp_dir='.sys_get_temp_dir(),'-d','extension_dir='.dirname(PHP_BINARY).'/ext','-d','extension=openssl','-d','extension=mbstring',__FILE__];
  foreach(['--ack','--map','--callback'] as $mode){$pipes=[];$p=proc_open(array_merge($args,[$mode]),[1=>['pipe','w'],2=>['pipe','w']],$pipes);$body=stream_get_contents($pipes[1]);$err=stream_get_contents($pipes[2]);fclose($pipes[1]);fclose($pipes[2]);$rc=proc_close($p);check($mode.' real response output',$rc===0&&$err===''&&($mode==='--ack'?$body==='ACK-OK':($mode==='--callback'?str_contains($body,'Content-Type: text/html')&&str_contains($body,'flow=1\\u0026keep=2\\u0026cart_scope=group_a')&&!str_contains($body,'#038'):str_contains($body,'method="post"')&&str_contains($body,'name="is_paynow_cvs" value="true"')&&str_contains($body,'/Member/Order/Choselogistics'))));}
 }else{check('map supports exact POST payload',false);check('callback lowercase parser exists',false);}
 $tcat=new \YangSheep\YSCartPaynow\Shipping\Paynow\YSPaynowShippingTcat();
 E::$settings=[];check('TCAT parcel weight defaults to reference 5 kg',method_exists($tcat,'get_parcel_weight')&&$tcat->get_parcel_weight()==='5');
 E::$settings=['shipping_paynow_tcat_weight'=>'12.5'];check('TCAT parcel weight reads the PayNow setting',method_exists($tcat,'get_parcel_weight')&&$tcat->get_parcel_weight()==='12.5');
 E::$settings=['shipping_paynow_tcat_weight'=>''];check('blank TCAT parcel weight uses reference default',method_exists($tcat,'get_parcel_weight')&&$tcat->get_parcel_weight()==='5');
}
echo "protocol store flow PASS=$pass FAIL=$fail\n";exit($fail?1:0);
}
