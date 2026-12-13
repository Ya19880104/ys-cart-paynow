<?php
/** Actual PayNow callback + pickup consumer + Core completion + Gate + Model; finite DB/Fence/Authority/outbox. */
declare(strict_types=1);
define('ARRAY_A','ARRAY_A');
require __DIR__.'/fixtures/paynow-paymentno-real-core-runtime.php';

use YangSheep\YSCartPaynow\Shipping\Paynow\YSPaynowStatusCallback as Callback;
use YangSheep\YSCartPaynow\Shipping\Paynow\YSPaynowPickupCompletion as Consumer;
use YangSheep\Ecommerce\Services\Database\YSNativeTransactionTransport as Native;
use YangSheep\Ecommerce\Services\Shipping\YSShippingDeliveryCompletion as Completion;
use YangSheep\Ecommerce\Services\Order\YSOrderAuthorityGate as Gate;
use YangSheep\Ecommerce\Services\Order\YSOrderStatusEventStore as EventStore;
use YangSheep\Ecommerce\Models\YSOrder as Order;
use YangSheep\Ecommerce\Handlers\YSShippingHandler as Handler;

$addon_root=dirname(__DIR__,2);
foreach($argv as$arg){if(str_starts_with($arg,'--source-root=')){$addon_root=substr($arg,14);}}
require $addon_root.'/src/Services/Shipping/Adapters/YSPaynowAdapter.php';
require $addon_root.'/src/Shipping/Paynow/YSPaynowStatusCallback.php';
require $addon_root.'/src/Shipping/Paynow/YSPaynowPickupCompletion.php';

gate_check('the public completion is the actual chosen Core source, not a recording replacement',str_ends_with(str_replace('\\','/',(new ReflectionClass(Completion::class))->getFileName()),'/src/Services/Shipping/YSShippingDeliveryCompletion.php'));
gate_check('the callee Gate and Model are real production methods',str_ends_with(str_replace('\\','/',(new ReflectionClass(Gate::class))->getFileName()),'/src/Services/Order/YSOrderAuthorityGate.php')&&str_ends_with(str_replace('\\','/',(new ReflectionClass(Order::class))->getFileName()),'/src/Models/YSOrder.php'));

function pn_seed(string $subtype='01',bool $cod=true,?string $paid=null):FlowDb {
    $db=gate_seed('paynow',$paid);
    $suffix=['01'=>'711','03'=>'family','05'=>'hilife','36'=>'tcat'][$subtype];
    $method='ys_ec_paynow_ship_'.$suffix;
    $db->orders[7]['shipping_method_id']=$method;
    $db->orders[7]['shipping_status']='preparing';
    $db->orders[7]['shipping_status_detail']='{"pipeline":"preparing","history":[]}';
    $db->orders[7]['tracking_number']='P-7';
    $db->orders[7]['payment_method']=$cod?'ys_ec_cod':'card';
    $db->orders[7]['gateway_id']=$cod?null:'card';
    $db->labels[17]=array_replace($db->labels[17],['shipping_method'=>$method,'logistics_subtype'=>$subtype,'cvs_payment_no'=>'000PAY-7','status'=>'label_created','status_code'=>'','status_detail'=>'','tracking_number'=>'P-7']);
    $GLOBALS['pn_pipeline_hooks']=[]; Native::$fault='';Native::$last=null;Native::$on_lookup=null;Native::$before_label_cas=null;
    Order::forget(7); return$db;
}
function pn_native_seed(FlowDb $db):void {
    // This exactly mirrors the production native driver's scalar→string/null output normalization.
    $strings=static function(array $row):array{foreach($row as$key=>$value){if($value!==null&&!is_string($value)){if(is_bool($value)){$row[$key]=$value?'1':'0';}elseif(is_int($value)||is_float($value)){$row[$key]=(string)$value;}else{PaymentNoHarness::reject('native scalar seed');}}}return$row;};
    $labels=[];foreach($db->labels as$id=>$row){$labels[$id]=$strings($row);}
    $logs=[];foreach($db->logs as$row){$logs[$row['idempotency_key']]=$row;}
    Native::$seed=['db'=>$db,'order'=>$strings($db->orders[7]),'labels'=>$labels,'logs'=>$logs];
}
function pn_vendor():array{return ['orderno'=>'M-7','OriginOrderno'=>'SOURCE-7','PayNowLogisticCode'=>'8000','Detail_Status_Description'=>'picked up','paymentno'=>'000PAY-7'];}
function pn_callback(FlowDb $db,?array $vendor=null):WP_REST_Response{pn_native_seed($db);return Callback::handle(new WP_REST_Request($vendor??pn_vendor()));}
function pn_receipt(FlowDb $db):?array{foreach($db->logs as$row){if($row['action']===Callback::ACTION){return$row;}}return null;}
function pn_financial(FlowDb $db):array{return array_intersect_key($db->orders[7],array_flip(['payment_detail','gateway_id','payment_method','gateway_trade_no','refunded_amount','total','currency']));}

foreach(['01','03','05']as$subtype){
    $db=pn_seed($subtype);$financial=pn_financial($db);$reply=pn_callback($db);$receipt=pn_receipt($db);$facts=$receipt?json_decode($receipt['meta'],true):null;
    gate_check("$subtype real callback acknowledges its committed receipt",$reply->status===200&&Native::$last?->committed===true&&is_array($facts)&&count($facts)===18&&!array_key_exists('LogisticNumber',$facts));
    gate_check("$subtype actual consumer and Core writer complete COD with paid time",$db->orders[7]['status']==='completed'&&$db->orders[7]['paid_at']==='2026-12-11 16:00:00'&&$db->status_events===1);
    gate_check("$subtype actual Model preserves the financial preimage and appends one guarded outbox",pn_financial($db)===$financial&&count(EventStore::$calls)===1&&EventStore::$calls[0]['guard_calls']===2);
    gate_check("$subtype real Gate checks the delivery logs table inside its owned transaction",count(array_filter($db->gate_metadata,static fn($row)=>$row['kind']==='engine'&&$row['role']==='order_logs'&&$row['transaction']))===1);
    $first_hooks=$GLOBALS['pn_pipeline_hooks'];$first_events=$db->status_events;$reply=pn_callback($db);
    gate_check("$subtype exact callback replay leaves one receipt and one order completion",$reply->status===200&&Native::$last->writes===[]&&$db->status_events===$first_events&&count(array_filter($db->logs,static fn($row)=>$row['action']===Callback::ACTION))===1&&count(array_filter($db->logs,static fn($row)=>$row['action']==='shipping_delivery_completion'))===1&&$GLOBALS['pn_pipeline_hooks']===$first_hooks);
}

// Callback was already committed, but the recording outbox refused Core's guarded Model mutation.
// A real Handler query then refreshes the label projection; exact callback replay must still finish once.
$db=pn_seed();$db->transition_fail=true;$reply=pn_callback($db);$receipt=pn_receipt($db);
gate_check('first callback keeps real receipt while actual Model guarded persistence is refused',$reply->status===200&&$receipt!==null&&$db->orders[7]['status']==='processing'&&$db->orders[7]['paid_at']===null&&$db->status_events===0);
$db->transition_fail=false;$db->orders[7]['payment_method']='card';$db->orders[7]['gateway_id']='card';
$query=Handler::query_shipping_status(17);
gate_check('real Handler query replaces label with its canonical query-shaped projection',$GLOBALS['flow_requester']->calls===1&&$db->labels[17]['status_code']==='8000'&&is_array(json_decode($db->labels[17]['status_detail'],true))&&array_key_exists('ShipStatus',json_decode($db->labels[17]['status_detail'],true))&&$db->orders[7]['status']==='processing');
// Record a genuine later prepayment, then replay the original supplier callback without inventing a pipeline event.
$db->orders[7]['paid_at']='2026-12-11 15:59:00';Order::forget(7);$before_hooks=$GLOBALS['pn_pipeline_hooks'];$reply=pn_callback($db);
gate_check('exact replay after real query resumes actual completion once',$reply->status===200&&Native::$last->writes===[]&&$db->orders[7]['status']==='completed'&&$db->orders[7]['paid_at']==='2026-12-11 15:59:00'&&$db->status_events===1&&$GLOBALS['pn_pipeline_hooks']===$before_hooks);

foreach([['missing payment',false,null],['paid prepaid',false,'2026-12-11 15:30:00']]as[$name,$cod,$paid]){
    $db=pn_seed('01',$cod,$paid);$financial=pn_financial($db);$reply=pn_callback($db);
    gate_check("$name keeps the genuine prepayment completion policy",$reply->status===200&&$db->orders[7]['status']===($paid===null?'processing':'completed')&&$db->orders[7]['paid_at']===$paid&&pn_financial($db)===$financial&&$db->status_events===($paid===null?0:1));
}

// Recheck postcommit evidence through the real consumer and real Core, rather than trusting a seed shape.
$db=pn_seed();$db->transition_fail=true;pn_callback($db);$receipt=pn_receipt($db);$db->transition_fail=false;
if($receipt!==null){
    $key=$receipt['idempotency_key'];$scope=Completion::capture_source_scope($db);$db->labels[17]['cvs_payment_no']='CHANGED';
    Consumer::observe_committed_callback(7,$key,$db,$scope);
    gate_check('postcommit payment binding drift never reaches financial completion',$db->orders[7]['status']==='processing'&&$db->orders[7]['paid_at']===null&&$db->status_events===0);
    $db->labels[17]['cvs_payment_no']='000PAY-7';$db->prefix='other_';$queries=count($db->queries);Consumer::observe_committed_callback(7,$key,$db,$scope);
    gate_check('physical source scope drift refuses before any subsequent Core or addon read',$db->orders[7]['status']==='processing'&&count($db->queries)===$queries);
}else{gate_check('postcommit payment binding drift never reaches financial completion',false);gate_check('physical source scope drift refuses before any subsequent Core or addon read',false);}

gate_check('all finite native parameter seams have zero HARNESS diagnostics',PaymentNoHarness::$diagnostics===[]);
echo 'BOUNDARY callback=ACTUAL pickup=ACTUAL core_completion=ACTUAL gate=ACTUAL model=ACTUAL native_transport=FINITE custody=FINITE authority=FINITE outbox=RECORDING native_db=NOT_RUN http=NOT_RUN'."\n";

$homeVendor=['orderno'=>'M-7','OriginOrderno'=>'SOURCE-7','PayNowLogisticCode'=>'500','Detail_Status_Description'=>'delivered','paymentno'=>'000PAY-7'];
foreach([['Home36 COD',true,null],['Home36 paid prepaid',false,'2026-12-11 15:30:00'],['Home36 unpaid prepaid',false,null]]as[$name,$cod,$paid]){
 $db=pn_seed('36',$cod,$paid);$GLOBALS['flow_code']='500';$financial=pn_financial($db);$reply=pn_callback($db,$homeVendor);$receipt=pn_receipt($db);$facts=$receipt?json_decode($receipt['meta'],true):null;$done=$cod||$paid!==null;
 gate_check($name.' genuine five-field callback persists exact Home36 facts',$reply->status===200&&Native::$last?->committed===true&&is_array($facts)&&count($facts)===18&&!array_key_exists('LogisticNumber',$facts)&&$facts['bound_shipping_method']==='ys_ec_paynow_ship_tcat'&&$facts['bound_logistics_subtype']==='36'&&$facts['PayNowLogisticCode']==='500'&&$facts['vendor_logistic_number_present']===false);
 gate_check($name.' actual common Gate/Model preserve payment policy',$db->orders[7]['status']===($done?'completed':'processing')&&$db->orders[7]['paid_at']===($cod?'2026-12-11 16:00:00':$paid)&&pn_financial($db)===$financial&&$db->status_events===($done?1:0));
 $before=$db->status_events;$beforeHooks=$GLOBALS['pn_pipeline_hooks'];$reply=pn_callback($db,$homeVendor);
 gate_check($name.' exact replay does not duplicate completion/outbox/pipeline',$reply->status===200&&Native::$last->writes===[]&&$db->status_events===$before&&$GLOBALS['pn_pipeline_hooks']===$beforeHooks&&count(array_filter($db->logs,static fn($row)=>$row['action']===Callback::ACTION))===1);
}
$db=pn_seed('36',false,null);$GLOBALS['flow_code']='500';$db->transition_fail=true;$reply=pn_callback($db,$homeVendor);$receipt=pn_receipt($db);$db->transition_fail=false;
gate_check('Home36 admitted unpaid callback keeps receipt without inventing payment',$reply->status===200&&$receipt!==null&&$db->orders[7]['status']==='processing'&&$db->orders[7]['paid_at']===null&&$db->status_events===0);
$query=Handler::query_shipping_status(17);
gate_check('Home36 actual verified query preserves code500 and leaves unpaid order processing',$GLOBALS['flow_requester']->calls===1&&$db->labels[17]['status_code']==='500'&&array_key_exists('ShipStatus',json_decode($db->labels[17]['status_detail'],true))&&$db->orders[7]['status']==='processing'&&$db->orders[7]['paid_at']===null);
$db->orders[7]['paid_at']='2026-12-11 15:59:00';Order::forget(7);$beforeHooks=$GLOBALS['pn_pipeline_hooks'];$reply=pn_callback($db,$homeVendor);
gate_check('Home36 exact replay after real query resumes the same common completion once',$reply->status===200&&Native::$last->writes===[]&&$db->orders[7]['status']==='completed'&&$db->orders[7]['paid_at']==='2026-12-11 15:59:00'&&$db->status_events===1&&$GLOBALS['pn_pipeline_hooks']===$beforeHooks);
gate_check('Home36 real-Core bridge leaves no HARNESS diagnostics',PaymentNoHarness::$diagnostics===[]);

gate_summary();
