<?php
declare(strict_types=1);
namespace YangSheep\YSCartPaynow\Shipping\Paynow {
 class YSPaynowShipping {
  // 預設黑貓宅配（建單、查詢的案例都用它）；作廢的回覆判讀改用 7-ELEVEN（$GLOBALS['svc']='01'），見檔尾。
  public string $service; public string $type;
  function __construct(){$this->service=$GLOBALS['svc']??'36';$this->type='01'===$this->service?'cvs':'home';}
  function get_id():string{return '01'===$this->service?'ys_ec_paynow_ship_711':'ys_ec_paynow_ship_tcat';}
  function get_service_code():string{return $this->service;}
  function get_type():string{return $this->type;}
  function get_user_account():string{return 'SYNTHETIC77';}
  function get_apicode():string{return 'Demo0000';}
  function get_api_base_url():string{return 'https://testlogistic.paynow.com.tw';}
  function get_parcel_weight():string{return '5';}
  function get_temperature_code():string{return '0001';}
 }
}
namespace YangSheep\Ecommerce { class YSEcommerce { static function get_instance(){return new self();} function get_setting($k,$d=''){return ['shipping_paynow_sender_email'=>'sender@example.invalid','shop_email'=>'shop@example.invalid'][$k]??$d;} } }
namespace YangSheep\Ecommerce\Utils {
 class YSLogger {static array $rows=[]; static function __callStatic($m,$a){self::$rows[]=[$m,$a];}}
}
// 1.1.24 起核心宣告人工作廢政策（核心 3.0.5 起）才送出 7-ELEVEN、萊爾富作廢（CHANGELOG 1.1.24「從 1.1.19 升級前先看」第 2 條）；政策本身由 v149 測。
namespace YangSheep\Ecommerce\Services\Shipping { final class YSOrderShippingCancellation { public static function provider_cancellation_policy(): string { return 'merchant_manual:v1'; } } }
namespace {
 define('ABSPATH',__DIR__.'/'); define('YS_ECOMMERCE_TABLE_PREFIX','ys_ec_');
 class WP_Error {function __construct(private string $code='',private string $message=''){}function get_error_code(){return $this->code;}function get_error_message(){return $this->message;}}
 function __($s,$d=''){return $s;}
 function sanitize_text_field($s){return trim(strip_tags((string)$s));}
 function apply_filters($hook,$value,...$args){return $value;}
 function wp_json_encode($v,$f=0){return json_encode($v,$f);}
 function is_wp_error($v){return $v instanceof WP_Error;}
 function wp_remote_request($u,$a){$GLOBALS['wire'][]=[$u,$a];return ['response'=>['code'=>200],'headers'=>['content-type'=>'application/json'],'body'=>$GLOBALS['reply']];}
 function wp_remote_retrieve_response_code($r){return $r['response']['code'];}
 function wp_remote_retrieve_header($r,$k){return $r['headers'][$k]??'';}
 function wp_remote_retrieve_body($r){return $r['body'];}
 // 物流單列帶建單時存下的服務碼與 PayNow 收到的訂單編號、金額；1.1.24 作廢要核對這些原建單資料（CHANGELOG 1.1.24 修正第 3 條）。
 class FixtureWpdb {public string $prefix='wp_';function prepare($s,...$a){return $s;}function get_results($s){$m=new \YangSheep\YSCartPaynow\Shipping\Paynow\YSPaynowShipping();return [(object)['id'=>1,'order_id'=>0,'provider_trade_no'=>'SYNTHETIC-L1','merchant_trade_no'=>'DEMO001','shipping_method'=>$m->get_id(),'logistics_subtype'=>$m->get_service_code(),'provider'=>'paynow','is_cancelled'=>0,'status'=>'created','raw_response'=>'{"TotalAmount":"100","OrderNo":"DEMO001"}']];}}
 $GLOBALS['wpdb']=new FixtureWpdb();
 $source=$argv[1]??dirname(__DIR__,2);
 require $source.'/src/Shipping/Paynow/YSPaynowProtocol.php';
 require $source.'/src/Shipping/Paynow/YSPaynowShippingRequester.php';
 use YangSheep\YSCartPaynow\Shipping\Paynow\YSPaynowShipping as S;
 use YangSheep\YSCartPaynow\Shipping\Paynow\YSPaynowShippingRequester as R;
 use YangSheep\YSCartPaynow\Shipping\Paynow\YSPaynowProtocol as P;
 $input=['order_id'=>0,'merchant_trade_no'=>'DEMO001','product_amount'=>100,'product_name'=>'Synthetic sample','sender_name'=>'Demo Sender','sender_phone'=>'0900000000','sender_email'=>'sender@example.invalid','sender_zipcode'=>'100','sender_address'=>'Demo address','receiver_name'=>'Demo Receiver','receiver_phone'=>'0900000001','receiver_email'=>'receiver@example.invalid','receiver_zipcode'=>'100','receiver_address'=>'Demo address','payment_method'=>'ys_ec_bank_transfer'];
 $rows=[];
 function run_case(string $id,string $operation,mixed $reply,array $expected,array $input=[]):array{
  $GLOBALS['reply']=is_string($reply)?$reply:json_encode($reply);$GLOBALS['wire']=[];
  $r=new R(new S());
  $result=match($operation){'create'=>$r->create_order($input),'query'=>$r->query_status('SYNTHETIC-L1',['provider'=>'paynow']),'cancel'=>$r->cancel_order(['provider_trade_no'=>'SYNTHETIC-L1','provider'=>'paynow','order_id'=>0,'shipping_method'=>'ys_ec_paynow_ship_tcat'])};
  $ok=true;foreach($expected as $key=>$v){if(($result[$key]??null)!==$v)$ok=false;}
  $row=['id'=>$id,'operation'=>$operation,'expected'=>$expected,'actual'=>array_intersect_key($result,array_flip(['success','outcome','message','status','label_id'])),'contract_pass'=>$ok,'network_calls_intercepted'=>count($GLOBALS['wire'])];
  return $row;
 }

 $pass=0;$fail=0;
 function contract_case(string $name,string $operation,mixed $reply,callable $expect,array $input=[],int $requests=1):void {
  global $pass,$fail;
  $GLOBALS['reply']=is_string($reply)?$reply:json_encode($reply);$GLOBALS['wire']=[];
  $method=new S();$requester=new R($method);
  $actual=match($operation){'create'=>$requester->create_order($input),'query'=>$requester->query_status('SYNTHETIC-L1',['provider'=>'paynow']),'cancel'=>$requester->cancel_order(['provider_trade_no'=>'SYNTHETIC-L1','provider'=>'paynow','order_id'=>0,'shipping_method'=>$method->get_id()])};
  $ok=$expect($actual) && $requests===count($GLOBALS['wire']);$ok?$pass++:$fail++;
  echo ($ok?'PASS ':'FAIL ').$name.' '.json_encode(array_intersect_key($actual,array_flip(['success','outcome','message','status','label_id'])),JSON_UNESCAPED_UNICODE|JSON_UNESCAPED_SLASHES)."\n";
 }
 $good=['Status'=>'S','LogisticNumber'=>'SYNTHETIC-L1','paymentno'=>'SHIP1','orderno'=>'DEMO001','ErrorMsg'=>''];
 $ok=fn($r)=>true===($r['success']??null);
 $unknown=fn($r)=>false===($r['success']??null) && 'provider_failed'!==($r['outcome']??null) && ''!==($r['message']??'');
 contract_case('create explicit S remains valid','create',$good,$ok,$input);
 foreach(['X','0','',true,1] as $status) contract_case('create rejects non-S '.json_encode($status),'create',array_replace($good,['Status'=>$status]),$unknown,$input);
 $missing=$good;unset($missing['Status']);contract_case('create missing Status is indeterminate','create',$missing,$unknown,$input);
 contract_case('create explicit F without numbers remains definite failure','create',['Status'=>'F','ErrorMsg'=>'Synthetic quota rejected'],fn($r)=>false===($r['success']??null)&&'provider_failed'===($r['outcome']??null),$input);
 contract_case('create F with provider number remains indeterminate','create',array_replace($good,['Status'=>'F','ErrorMsg'=>'Synthetic rejection']),$unknown,$input);
 $query=['Status'=>'0','LogisticNumber'=>'SYNTHETIC-L1','PayNowLogisticCode'=>'500','Detail_Status_Description'=>'Synthetic delivered','ErrorMsg'=>''];
 contract_case('query valid Status0 with carrier code','query',$query,fn($r)=>true===($r['success']??null)&&'500'===($r['data']['ShipStatus']??null));
 contract_case('query invalid Status1 is typed and not cancelled','query',array_replace($query,['Status'=>'1']),fn($r)=>false===($r['success']??null)&&'provider_invalid'===($r['outcome']??null)&&'invalid'===($r['status']??null)&&'paynow'===($r['provider']??null)&&'SYNTHETIC-L1'===($r['provider_trade_no']??null));
 contract_case('query production-shaped Status1 overrides old waiting carrier text','query',array_replace($query,['Status'=>'1','ErrorMsg'=>null,'PayNowLogisticCode'=>'0000','Delivery_Status'=>'等待寄件','Detail_Status_Description'=>'訂單已成立 等待出貨']),fn($r)=>false===($r['success']??null)&&'provider_invalid'===($r['outcome']??null)&&'1'===($r['data']['ProviderQueryStatus']??null));
 contract_case('query invalid may omit echoed number','query',['Status'=>'1','ErrorMsg'=>null],fn($r)=>'provider_invalid'===($r['outcome']??null));
 contract_case('query invalid accepts matching LogNo','query',['Status'=>'1','LogNo'=>'SYNTHETIC-L1'],fn($r)=>'provider_invalid'===($r['outcome']??null));
 foreach(['OTHER-LABEL','',null,['SYNTHETIC-L1']] as $number) contract_case('query invalid rejects mismatched LogNo '.json_encode($number),'query',['Status'=>'1','LogNo'=>$number],fn($r)=>false===($r['success']??null)&&'provider_invalid'!==($r['outcome']??null));
 contract_case('query invalid rejects mismatched LogisticNumber','query',array_replace($query,['Status'=>'1','LogisticNumber'=>'OTHER-LABEL']),fn($r)=>false===($r['success']??null)&&'provider_invalid'!==($r['outcome']??null));
 foreach(['S','F','X','',true] as $status) contract_case('query nonzero status is not success '.json_encode($status),'query',array_replace($query,['Status'=>$status]),fn($r)=>false===($r['success']??null));
 $missing=$query;unset($missing['Status']);contract_case('query absent Status retains original H4 success with matching number and carrier code','query',$missing,fn($r)=>true===($r['success']??null)&&'500'===($r['data']['ShipStatus']??null));
 foreach(['PayNowLogisticCode','LogisticNumber'] as $key){$missing=$query;unset($missing[$key]);contract_case('query requires '.$key,'query',$missing,fn($r)=>false===($r['success']??null));}
 contract_case('query empty carrier code is not success','query',array_replace($query,['PayNowLogisticCode'=>'']),fn($r)=>false===($r['success']??null));
 contract_case('query mismatch label is not success','query',array_replace($query,['LogisticNumber'=>'OTHER-LABEL']),fn($r)=>false===($r['success']??null));
 contract_case('query valid status still rejects mismatched optional LogNo','query',array_replace($query,['LogNo'=>'OTHER-LABEL']),fn($r)=>false===($r['success']??null));
 contract_case('query unknown nonempty carrier code remains observable','query',array_replace($query,['PayNowLogisticCode'=>'9999']),fn($r)=>true===($r['success']??null)&&'9999'===($r['data']['ShipStatus']??null));
 // 作廢回覆的判讀照舊，但 1.1.24 只對 7-ELEVEN、萊爾富送出作廢（CHANGELOG 1.1.24 修正第 3 條），所以這段改用 7-ELEVEN，每個案例都要真的送出 1 次。
 $GLOBALS['svc']='01';
 foreach(['取消成功','訂單已取消'] as $message){
  contract_case('cancel plain '.$message,'cancel',$message,$ok);
  contract_case('cancel JSON string '.$message,'cancel',json_encode($message,JSON_UNESCAPED_UNICODE),$ok);
 }
 foreach(['取消成功但其實失敗','未取消成功','取消失敗','not cancelled','true','0'] as $reply) contract_case('cancel ambiguous scalar not accepted '.$reply,'cancel',json_encode($reply,JSON_UNESCAPED_UNICODE),fn($r)=>false===($r['success']??null)&&'indeterminate'===($r['outcome']??null));
 contract_case('cancel JSON bool not accepted','cancel','true',fn($r)=>false===($r['success']??null));
 contract_case('cancel known object S remains valid','cancel',['Status'=>'S','ErrorMsg'=>''],$ok);
 contract_case('cancel known object F remains unresolved','cancel',['Status'=>'F','ErrorMsg'=>'Synthetic failure'],fn($r)=>false===($r['success']??null));
 // 黑貓不能在 YS CART 作廢（CHANGELOG 1.1.24 修正第 4 條）：不論 PayNow 會回什麼都不送出，回「請到 PayNow 後台作廢」的事實句。
 $GLOBALS['svc']='36';
 foreach(['取消成功',['Status'=>'S','ErrorMsg'=>'']] as $reply) contract_case('TCAT cancel is not sent and says to void it in the PayNow back office '.json_encode($reply,JSON_UNESCAPED_UNICODE),'cancel',$reply,fn($r)=>false===($r['success']??null)&&'unsupported'===($r['outcome']??null)&&'這個物流方式請到 PayNow 後台作廢物流單。'===($r['message']??null),[],0);
 echo json_encode(['pass'=>$pass,'fail'=>$fail,'boundary'=>'actual requester; intercepted HTTP only; no network/database'],JSON_UNESCAPED_SLASHES)."\n";
 exit($fail>0?1:0);
}
