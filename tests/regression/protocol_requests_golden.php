<?php
declare(strict_types=1);

namespace YangSheep\YSCartPaynow\Shipping\Paynow {
    class YSPaynowShipping {
        public string $service = '01';
        public string $type = 'cvs';
        public function get_id(): string { return 'ys_ec_paynow_ship_711'; }
        public function get_service_code(): string { return $this->service; }
        public function get_type(): string { return $this->type; }
        public function get_temperature_code(): string { return '0003'; }
        public ?string $parcel_weight = null;
        public function get_parcel_weight(): string { return $this->parcel_weight ?? '5'; }
        public function get_user_account(): string { return 'synthetic-account'; }
        public function get_apicode(): string { return 'synthetic-api-123'; }
        public function get_api_base_url(): string { return 'https://testlogistic.paynow.com.tw'; }
        public function encrypt_request(array $v): array { return []; }
    }
}
namespace YangSheep\Ecommerce\Models {
    class YSOrder {
        public static array $orders = [];
        public function __construct(public int $id) {}
        public static function find(int $id): ?object { return isset(self::$orders[$id]) ? (object)self::$orders[$id] : null; }
        public function get_total() { return self::$orders[$this->id]['total']; }
    }
}
namespace YangSheep\Ecommerce\Utils { class YSLogger { public static array $events=[]; public static function __callStatic($n,$a){self::$events[]=[$n,$a];} } }
// 1.1.24 起只有核心宣告人工作廢政策（merchant_manual:v1，核心 3.0.5 起）才送出作廢（CHANGELOG 1.1.24「從 1.1.19 升級前先看」第 2 條）。
// 這裡照核心的公開靜態方法放同名類別；政策缺、非公開、非靜態、回傳不對時不送出，由 v149 逐種測。
namespace YangSheep\Ecommerce\Services\Shipping { final class YSOrderShippingCancellation { public static function provider_cancellation_policy(): string { return 'merchant_manual:v1'; } } }
namespace YangSheep\Ecommerce { class YSEcommerce { public static function get_instance(){return new self();} public function get_setting($key,$default=''){return $key==='shipping_paynow_sender_email'?'sender@example.invalid':$default;} } }
namespace {
define('ABSPATH',__DIR__.'/');
define('YS_ECOMMERCE_TABLE_PREFIX','ys_ec_');
define('MINUTE_IN_SECONDS',60);
class WP_Error { public function __construct(public string $code,public string $message=''){} public function get_error_message(){return $this->message;} }
class WP_REST_Request { public function __construct(public array $params=[]){} public function get_param($k){return $this->params[$k]??null;} }
class WP_REST_Response { public function __construct(public $data=null,public int $status=200,public array $headers=[]){} }
$GLOBALS['calls']=[];$GLOBALS['responses']=[];$GLOBALS['transients']=[];$GLOBALS['uid']=7;$GLOBALS['allowed']=true;
function __($s,$d=null){return $s;}
function sanitize_text_field($v){return trim(strip_tags((string)$v));}
function absint($v){return abs((int)$v);}
function wp_json_encode($v,$flags=0){return json_encode($v,$flags);}
function apply_filters($n,$v,...$args){return $v;}
function is_wp_error($v){return $v instanceof WP_Error;}
function wp_remote_request($url,$args=[]){$GLOBALS['calls'][]=[$url,$args];return array_shift($GLOBALS['responses'])??new WP_Error('no_stub','No response stub');}
function wp_remote_post($url,$args=[]){$args['method']='POST';return wp_remote_request($url,$args);}
function wp_remote_get($url,$args=[]){$args['method']='GET';return wp_remote_request($url,$args);}
function wp_remote_retrieve_body($r){return $r['body']??'';}
function wp_remote_retrieve_response_code($r){return $r['response']['code']??0;}
function get_current_user_id(){return $GLOBALS['uid'];}
function current_user_can($v){return $GLOBALS['allowed'];}
function wp_create_nonce($a){return 'synthetic-rest-nonce';}
function wp_verify_nonce($v,$a){return $v==='synthetic-rest-nonce';}
function wp_generate_password($l,$s=true,$x=false){return str_repeat('a',$l);}
function set_transient($k,$v,$ttl){$GLOBALS['transients'][$k]=$v;return true;}
function get_transient($k){return $GLOBALS['transients'][$k]??false;}
function delete_transient($k){unset($GLOBALS['transients'][$k]);return true;}
function rest_url($p){return 'https://offline.invalid/wp-json/'.$p;}
function add_query_arg($a,$u){return $u.'?'.http_build_query($a);}
function esc_url($s){return htmlspecialchars($s,ENT_QUOTES,'UTF-8');}
function esc_attr($s){return htmlspecialchars((string)$s,ENT_QUOTES,'UTF-8');}
function esc_html($s){return htmlspecialchars((string)$s,ENT_QUOTES,'UTF-8');}
function wp_parse_url($u,$c=-1){return parse_url($u,$c);}
class OfflineWpdb {
    public string $prefix='wp_'; public string $last_error=''; public array $labels=[];
    public function prepare($sql,...$args){return ['sql'=>$sql,'args'=>$args];}
    public function get_results($q){
        if(!is_array($q)||!str_contains($q['sql'],'shipping_labels')||!str_contains($q['sql'],'provider_trade_no')||!str_contains($q['sql'],'provider'))return [];
        $id=(string)($q['args'][0]??'');
        return array_values(array_map(fn($v)=>(object)$v,array_filter($this->labels,fn($v)=>$v['provider_trade_no']===$id&&$v['provider']==='paynow'&&$v['shipping_method']==='ys_ec_paynow_ship_711'&&!$v['is_cancelled'])));
    }
}
$GLOBALS['wpdb']=new OfflineWpdb();
// 物流單列帶建單時存下的服務碼與 PayNow 收到的訂單編號、金額（同下方 create 的 'core persistence fields preserve sent facts'）；1.1.24 作廢要核對這些原建單資料。
$GLOBALS['wpdb']->labels=[['id'=>1,'order_id'=>42,'provider'=>'paynow','provider_trade_no'=>'LOG-42','merchant_trade_no'=>'SHOP-42-2','shipping_method'=>'ys_ec_paynow_ship_711','logistics_subtype'=>'01','raw_response'=>'{"OrderNo":"SHOP-42-2","TotalAmount":"123.40"}','is_cancelled'=>0,'status'=>'created']];
\YangSheep\Ecommerce\Models\YSOrder::$orders=[42=>['total'=>'123.40','billing_email'=>'model@example.invalid','cvs_store_id'=>'S001','cvs_store_name'=>'模型門市','cvs_store_addr'=>'模型門市地址']];
$root=dirname(__DIR__,2);
if(isset($argv[1]))$root=$argv[1];
spl_autoload_register(function($c)use($root){$p='YangSheep\\YSCartPaynow\\';if(str_starts_with($c,$p)){ $f=$root.'/src/'.str_replace('\\','/',substr($c,strlen($p))).'.php';if(is_file($f))require $f; }});
use YangSheep\YSCartPaynow\Shipping\Paynow\YSPaynowProtocol as P;
use YangSheep\YSCartPaynow\Shipping\Paynow\YSPaynowShipping as S;
use YangSheep\YSCartPaynow\Shipping\Paynow\YSPaynowShippingRequester as R;
$pass=0;$fail=0;
function check($n,$ok){global $pass,$fail;echo($ok?'PASS ':'FAIL ').$n.PHP_EOL;$ok?++$pass:++$fail;}
function stub($body,$code=200){$GLOBALS['responses']=[['body'=>$body,'response'=>['code'=>$code]]];}
function guarded($n,$f){try{$f();}catch(\Throwable $e){check($n.' callable without exception',false);echo 'DIAG '.get_class($e).' '.preg_replace('/[^A-Za-z0-9 \\:_-]/','?', $e->getMessage()).PHP_EOL;}}
function sent_payload():array { $v=end($GLOBALS['calls']);$key=(new ReflectionClass(P::class))->getConstant('PROTOCOL_KEY');$plain=openssl_decrypt(base64_decode($v[1]['body']['JsonOrder'],true),'DES-EDE3',$key,OPENSSL_NO_PADDING);return json_decode(rtrim($plain,"\0"),true); }
$fixture=json_decode(file_get_contents(__DIR__.'/fixtures/paynow_protocol_golden.json'),true);
check('pure protocol helper available',class_exists(P::class));
if(class_exists(P::class)){
 foreach($fixture['orders'] as $i=>$v){check('WC byte golden order '.$i,P::encrypt_order($v['input'])===$v['ciphertext']);}
 check('WC byte golden map',P::encrypt_map_apicode($fixture['map']['input'])===$fixture['map']['ciphertext']);
 // 非 8 倍數輸入照 TripleDES ECB + PaddingMode.Zeros 補 NUL；向量由 .NET 獨立算出。
 check('map zero-pads a non-block input like the reference TripleDES',P::encrypt_map_apicode('synthetic-api-123')==='ijO/61KcGrRJ3FkBO4S2FLqfiTi6bfFs');
 check('PassCode preserves amount string',P::pass_code('synthetic-account','SHOP-42-2','123.40','synthetic-api-123')===$fixture['pass_new']);
 // 1.1.24 作廢 7-ELEVEN、萊爾富改用商家訂單編號與建單金額算驗證碼（CHANGELOG 1.1.24 修正第 3 條）；1.1.19 用物流單號算的向量留著，確認兩者不同，下面作廢只認前者。
 check('cancel PassCode vectors: merchant order (PayNow doc) differs from the 1.1.19 logistic number',P::pass_code('synthetic-account','LOG-42','123.40','synthetic-api-123')===$fixture['pass_cancel']&&$fixture['pass_new']!==$fixture['pass_cancel']);
}
$s=new S();$r=new R($s);
$input=['order_id'=>42,'order_number'=>'SHOP-42-2','sender_name'=>'合成寄件人','sender_phone'=>'0000000000','sender_email'=>'sender@example.invalid','sender_zipcode'=>'100','sender_address'=>'合成寄件地址','receiver_name'=>'合成收件人','receiver_phone'=>'0000000001','receiver_email'=>'receiver@example.invalid','receiver_store_id'=>'S001','receiver_store_name'=>'合成門市','receiver_address'=>'合成門市地址','product_name'=>'合成 商品！','product_amount'=>'123.40','is_cod'=>true];
guarded('create',function()use($r,$input,$fixture){
 stub('{"Status":"S","LogisticNumber":"LOG-42","paymentno":"PAY-42","validationno":"VAL-42","LogisticService":"01","ReturnMsg":"ok"}');$v=$r->create_order($input);$c=end($GLOBALS['calls']);
 check('create uses exact Add_Order endpoint',$c[0]==='https://testlogistic.paynow.com.tw/api/Orderapi/Add_Order');
 check('create uses form JsonOrder only',($c[1]['method']??'')==='POST'&&array_keys($c[1]['body']??[])===['JsonOrder']);
 check('create HTTP settings preserved (timeout 30 seconds since 1.1.20)',($c[1]['timeout']??0)===30&&($c[1]['httpversion']??'')==='1.0'&&($c[1]['blocking']??false)===true);
 check('create payload matches WC reference bytes',($c[1]['body']['JsonOrder']??null)===$fixture['request_ciphertext']);
 check('core label and callback identities returned',($v['success']??false)&&($v['label_id']??'')==='LOG-42'&&($v['merchant_trade_no']??'')==='SHOP-42-2'&&($v['raw']['OrderNo']??'')==='SHOP-42-2'&&($v['raw']['LogisticNumber']??'')==='LOG-42');
 check('payment and validation fields returned',($v['cvs_payment_no']??'')==='PAY-42'&&($v['cvs_validation_no']??'')==='VAL-42');
 check('core persistence fields preserve sent facts',($v['provider_trade_no']??'')==='LOG-42'&&($v['logistics_subtype']??'')==='01'&&($v['raw_response']['OrderNo']??'')==='SHOP-42-2'&&($v['raw_response']['TotalAmount']??'')==='123.40');
 stub('{"Status":"F","ErrorMsg":"synthetic failure"}');check('create F rejected',!$r->create_order($input)['success']);
 stub('{"Status":"S"}');check('create without logistic number rejected',!$r->create_order($input)['success']);
});
guarded('home fields',function()use($s,$r,$input){$s->service='36';$s->type='home';stub('{"Status":"S","LogisticNumber":"HOME-42"}');$v=$r->create_order($input+['delivery_type'=>'0002']);check('TCAT home create supported',$v['success']??false);$p=sent_payload();check('TCAT fields and defaults exact',array_intersect_key($p,array_flip(['DeliveryType','Weight','Length','Width','Height','Deadline']))===['DeliveryType'=>'0002','Weight'=>'5','Length'=>'5','Width'=>'5','Height'=>'4','Deadline'=>'3']);check('home fields clear store identity',$p['receiver_storeid']===''&&$p['receiver_storename']===''&&$p['return_storeid']==='');$s->service='01';$s->type='cvs';});
guarded('core grant and COD',function()use($r,$input){$data=$input;unset($data['is_cod']);$data['merchant_trade_no']='SERVER-GRANT-42';$data['payment_method']='ys_ec_cod';stub('{"Status":"S","LogisticNumber":"LOG-42"}');$v=$r->create_order($data);$p=sent_payload();check('server grant is wire merchant identity',$p['OrderNo']==='SERVER-GRANT-42'&&$v['merchant_trade_no']==='SERVER-GRANT-42');check('core COD payment method is collected',$p['DeliverMode']==='01');$data['collection_mode']='prepaid';stub('{"Status":"S","LogisticNumber":"LOG-42"}');$r->create_order($data);check('snapshot prepaid overrides legacy COD',sent_payload()['DeliverMode']==='02');$data['payment_method']='ys_ec_card';$data['collection_mode']='collect';stub('{"Status":"S","LogisticNumber":"LOG-42"}');$r->create_order($data);check('snapshot collect selects COD',sent_payload()['DeliverMode']==='01');});
guarded('real core generator',function()use($r,$input,$fixture){$grant=$fixture['core_grant']['merchant_trade_no'];stub('{"Status":"S","LogisticNumber":"LOG-42"}');$v=$r->create_order(array_merge($input,['merchant_trade_no'=>$grant]));$p=sent_payload();check('real Core twenty-byte alphanumeric grant is exact',strlen($grant)===20&&1===preg_match('/^[A-Z0-9]{20}$/D',$grant)&&$p['OrderNo']===$grant&&$v['merchant_trade_no']===$grant&&$v['raw_response']['OrderNo']===$grant);});
guarded('core supplementary data',function()use($r,$input){$data=$input;unset($data['receiver_store_name'],$data['receiver_address'],$data['receiver_email'],$data['sender_email']);$data['product_amount']='99.00';stub('{"Status":"S","LogisticNumber":"LOG-42"}');$r->create_order($data);$p=sent_payload();check('missing matching-store display fields filled',$p['receiver_storename']==='模型門市'&&$p['Receiver_address']==='模型門市地址');check('missing emails filled from model and setting',$p['Receiver_Email']==='model@example.invalid'&&$p['Sender_Email']==='sender@example.invalid');check('prepared amount wins model and same PassCode input',$p['TotalAmount']==='99.00'&&$p['PassCode']===P::pass_code('synthetic-account','SHOP-42-2','99.00','synthetic-api-123'));$data['receiver_store_id']='DIFFERENT';stub('{"Status":"S","LogisticNumber":"LOG-42"}');$r->create_order($data);$p=sent_payload();check('model different-store fields never mixed',$p['receiver_storename']===''&&$p['Receiver_address']==='');unset($data['product_amount']);stub('{"Status":"S","LogisticNumber":"LOG-42"}');$r->create_order($data);check('model amount used only when absent',sent_payload()['TotalAmount']==='123.40');});
guarded('response secrets',function()use($r,$input){stub('{"Status":"S","LogisticNumber":"LOG-42","apicode":"synthetic-api-123","nested":{"password":"reflected-secret"},"ReturnMsg":"echo synthetic-api-123"}');$v=$r->create_order($input);$raw=wp_json_encode($v['raw']??[]);check('raw response omits secret keys and reflected API code',!str_contains($raw,'synthetic-api-123')&&!str_contains($raw,'reflected-secret'));});
guarded('TCAT platform data',function()use($s,$r,$input){$s->service='36';$s->type='home';$data=$input+['temperature_code'=>'0002','goods_weight'=>2.5];stub('{"Status":"S","LogisticNumber":"HOME-42"}');$r->create_order($data);$p=sent_payload();check('core cold temperature survives and weight is the reference fixed setting',$p['DeliveryType']==='0002'&&$p['Weight']==='5');unset($data['temperature_code'],$data['goods_weight']);stub('{"Status":"S","LogisticNumber":"HOME-42"}');$r->create_order($data);check('method frozen temperature is default',sent_payload()['DeliveryType']==='0003');$s->parcel_weight='12.5';foreach([['goods_weight'=>null],['goods_weight'=>1.2345],['goods_weight'=>25],['weight'=>0],['weight'=>'bad','goods_weight'=>3]] as $i=>$extra){stub('{"Status":"S","LogisticNumber":"HOME-42"}');$v=$r->create_order($data+$extra);check('per-order weight case '.$i.' ignored and configured weight sent',($v['success']??false)&&sent_payload()['Weight']==='12.5');}$s->parcel_weight=null;$s->service='01';$s->type='cvs';});
guarded('core int amount',function()use($r,$input,$fixture){$data=$input;$data['product_amount']=150;$data['product_name']='合成 商品x1';stub('{"Status":"S","LogisticNumber":"LOG-42"}');$v=$r->create_order($data);$c=end($GLOBALS['calls']);check('core int 150 JsonOrder byte-identical to reference string 150',($c[1]['body']['JsonOrder']??null)===$fixture['core_int_amount']['request_ciphertext']);$p=sent_payload();check('core int 150 TotalAmount sent as JSON string',($p['TotalAmount']??null)==='150');check('core int 150 PassCode equals reference',($p['PassCode']??'')===$fixture['core_int_amount']['pass_new']);check('core int 150 stored label amount is the sent string',($v['success']??false)&&($v['raw_response']['TotalAmount']??null)==='150'&&($v['raw']['TotalAmount']??null)==='150');});
guarded('cancel original amount',function()use($r,$fixture){$GLOBALS['wpdb']->labels[0]['raw_response']=wp_json_encode(['OrderNo'=>'SHOP-42-2','TotalAmount'=>'123.40']);\YangSheep\Ecommerce\Models\YSOrder::$orders[42]['total']='999';stub('{"Status":"0"}');$v=$r->cancel_order('LOG-42');$c=end($GLOBALS['calls']);check('cancel uses merchant order and originally sent label amount',$v&&$c[1]['body']['PassCode']===$fixture['pass_new']);\YangSheep\Ecommerce\Models\YSOrder::$orders[42]['total']='123.40';});
guarded('query',function()use($r){stub('{"Status":"0","LogisticNumber":"LOG-42","Delivery_Status":"配送中","Detail_Status_Description":"運送中","PayNowLogisticCode":"2"}');$v=$r->query_status('LOG-42');$c=end($GLOBALS['calls']);check('query exact GET endpoint',$c[0]==='https://testlogistic.paynow.com.tw/api/Orderapi/Get_Order_Info?LogisticNumber=LOG-42&sno=1'&&$c[1]['method']==='GET');check('query response field mapping',($v['success']??false)&&($v['status_text']??'')==='配送中'&&($v['status']??'')==='2');check('query exposes core-readable status data',($v['data']??null)===['ShipStatus'=>'2','ShipStatusMsg'=>'配送中']);stub('{"Status":"0","LogisticNumber":"LOG-42","Delivery_Status":"已到店","PayNowLogisticCode":"5000"}');$v=$r->query_status('LOG-42');check('query data carries logistic code, never the query validity status',($v['data']??null)===['ShipStatus'=>'5000','ShipStatusMsg'=>'已到店']);});
guarded('cancel context',function()use($r,$fixture){stub('{"Status":"S"}');$v=$r->cancel_order(['label_id'=>1,'order_id'=>42,'provider'=>'paynow','provider_trade_no'=>'LOG-42','merchant_trade_no'=>'SHOP-42-2','shipping_method'=>'ys_ec_paynow_ship_711']);$c=end($GLOBALS['calls']);check('cancel uses DELETE and WC fields',$c[0]==='https://testlogistic.paynow.com.tw/api/Orderapi/CancelOrder'&&$c[1]['method']==='DELETE'&&$c[1]['body']===['LogisticNumber'=>'LOG-42','sno'=>'1','PassCode'=>$fixture['pass_new']]);check('cancel core outcome terminal',$v['success']&&$v['outcome']==='terminal_cancelled');});
guarded('cancel safety',function()use($r){$n=count($GLOBALS['calls']);check('unbound cancel zero request',false===$r->cancel_order('UNKNOWN')&&count($GLOBALS['calls'])===$n);stub('取消成功');check('legacy cancel plain success recognized',true===$r->cancel_order('LOG-42'));stub('{"Status":"F"}');check('cancel F not acknowledged',false===$r->cancel_order('LOG-42'));});
guarded('context and remote failure',function()use($r,$input){$n=count($GLOBALS['calls']);$v=$r->cancel_order(['provider_trade_no'=>'LOG-42','order_id'=>43]);check('cancel mismatched order rejected before HTTP',!$v['success']&&count($GLOBALS['calls'])===$n);$v=$r->get_print_url('LOG-42',['labels'=>[['provider_trade_no'=>'OTHER','shipping_method'=>'ys_ec_paynow_ship_711']]]);check('print mismatched context zero request',$v===''&&count($GLOBALS['calls'])===$n);stub('{"Status":"S","LogisticNumber":"LOG-42"}',503);check('HTTP error never acknowledged as create',!$r->create_order($input)['success']);stub('not-json');check('malformed create fails closed',!$r->create_order($input)['success']);stub('{"Status":"S","LogisticNumber":"OTHER","Delivery_Status":"delivery"}');check('query another label refused',!$r->query_status('LOG-42')['success']);});
guarded('C2C print',function()use($r){stub('"5,https://testlogistic.paynow.com.tw/print/synthetic"');$v=$r->get_print_url('LOG-42');$c=end($GLOBALS['calls']);check('C2C uses merchant order not logistic ID',$c[0]==='https://testlogistic.paynow.com.tw/api/Order711?orderNumberStr=SHOP-42-2&user_account=synthetic-account'&&$c[1]['method']==='GET');check('C2C validated print URL',$v==='https://testlogistic.paynow.com.tw/print/synthetic');stub('S,https://untrusted.invalid/print');check('C2C foreign host rejected',$r->get_print_url('LOG-42')==='');});
guarded('TCAT print bridge',function()use($s,$r){$s->service='36';$p=$r->print_form_payload('LOG-42');check('TCAT exact browser POST payload',$p===['action'=>'https://testlogistic.paynow.com.tw/Member/Order/PrintBlackCatLabel','fields'=>['LogisticNumbers'=>'LOG-42_1']]);$n=count($GLOBALS['calls']);$u=$r->get_print_url('LOG-42');check('TCAT returns same-origin nonce URL without HTTP',str_starts_with($u,'https://offline.invalid/wp-json/ys-ecommerce/v1/paynow/print?')&&str_contains($u,'_wpnonce=synthetic-rest-nonce')&&count($GLOBALS['calls'])===$n);parse_str(parse_url($u,PHP_URL_QUERY),$q);$GLOBALS['uid']=8;$bad=R::render_print_page(new WP_REST_Request($q));check('print bridge rejects another user',$bad instanceof WP_Error);$GLOBALS['uid']=7;$out=R::render_print_page(new WP_REST_Request($q));$html=$out instanceof WP_REST_Response?$out->data:'';check('print bridge contains exact form action',str_contains($html,'PrintBlackCatLabel')&&str_contains($html,'name="LogisticNumbers"')&&str_contains($html,'LOG-42_1'));check('print bridge one-time replay rejected',R::render_print_page(new WP_REST_Request($q)) instanceof WP_Error);});
// 1.1.15 起建單送出後沒確認成功會寫一筆去機密的回應摘要（F、缺物流單號、HTTP 503、非 JSON 共 4 次）。
// 1.1.20 起建單、查詢、取消每次送出都寫一筆結果摘要（成功 info、查詢與取消失敗 warning）；error 仍只有這 4 次建單失敗，任何記錄都不含密碼、完整帳號、密文或個資。
$ev=\YangSheep\Ecommerce\Utils\YSLogger::$events;$blob=(string)json_encode($ev,JSON_UNESCAPED_UNICODE);
$errors=array_values(array_map(fn($e)=>[$e[0],$e[1][0]??'',$e[1][2]['reason']??''],array_filter($ev,fn($e)=>'error'===$e[0])));
check('only redacted summaries are logged on paynow_shipping, create failures are the only errors, never payload or credentials',count($ev)>4&&[]===array_filter($ev,fn($e)=>'paynow_shipping'!==($e[1][0]??''))&&$errors===[['error','paynow_shipping','status_f'],['error','paynow_shipping','missing_logistic_number'],['error','paynow_shipping','http_status'],['error','paynow_shipping','non_json']]&&!array_filter(['synthetic-api-123','synthetic-account','JsonOrder','合成收件人','0000000001','receiver@example.invalid','合成寄件人','0000000000','sender@example.invalid'],fn($s)=>str_contains($blob,$s)));
echo "protocol requests golden PASS=$pass FAIL=$fail\n";exit($fail?1:0);
}
