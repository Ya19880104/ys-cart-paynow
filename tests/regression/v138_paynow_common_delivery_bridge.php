<?php
/** Production PayNow adapter -> common Core delivery completion, offline, single PHP. */
declare(strict_types=1);
namespace {
    define('ABSPATH', __DIR__.'/'); define('YS_ECOMMERCE_TABLE_PREFIX','ys_ec_'); define('ARRAY_A','ARRAY_A');
    function wp_json_encode($v,$f=0,$d=512){return json_encode($v,$f,$d);}
    final class BridgeDb {
        public string $prefix='wp_';public string $dbname='offline';public object $dbh;public array $reads=[];public function __construct(){$this->dbh=(object)[];}public string $last_error='';public array $logs=[];public array $labels=[];
        public function prepare($sql,...$args){return json_encode([$sql,$args]);}
        public function get_results($prepared,$format=null){$this->reads[]=$prepared;[$sql,$args]=json_decode($prepared,true);if(str_contains($sql,'order_logs')){return array_values(array_map(fn($x)=>['id'=>'1','meta'=>$x['meta']],array_filter($this->logs,fn($x)=>$x['order_id']===$args[0]&&$x['action']===$args[1]&&$x['idempotency_key']===$args[2])));}if(str_contains($sql,'shipping_labels')){return array_values(array_filter($this->labels,fn($x)=>(int)$x['order_id']===$args[0]));}throw new \RuntimeException('unexpected bridge read');}
    }
}
namespace YangSheep\YSCartPaynow {final class Plugin{public static function is_callback_processing_enabled():bool{return true;}}}
namespace YangSheep\Ecommerce\Utils {final class YSLogger{public static function __callStatic($n,$a):void{}}}
namespace YangSheep\Ecommerce\Admin {final class YSOrderAdmin{public static function log_order_event_once(...$a):bool{++$GLOBALS['legacy_notes'];return true;}}}
namespace YangSheep\Ecommerce\Models {
    final class YSOrder{
        public const TRANSITION_WON='won',TRANSITION_LOST='lost',TRANSITION_ERROR='error';public static $order;
        public static function forget($id):void{} public static function find($id){return self::$order;}
        public static function transition_status(...$a):string{++$GLOBALS['legacy_status_writes'];return self::TRANSITION_WON;}
        public static function get_status_label($s):string{return $s;}
    }
}
namespace YangSheep\Ecommerce\Services\Shipping {
    final class YSShippingDeliveryCompletion {
        public static array $calls=[];public static function capture_source_scope(?object$db):?array{return$db?['db'=>$db,'prefix'=>$db->prefix,'dbname'=>$db->dbname,'handle'=>$db->dbh]:null;}
        public static function observe_callback(int $order_id,int $label_id,array $binding,string $code,array $receipt,?object $verified_db=null,?array $source_scope=null):array{self::$calls[]=func_get_args();return ['success'=>true,'completed'=>true,'outcome'=>'completed'];}
    }
}

namespace {
    $root=dirname(__DIR__,2);foreach($argv as $arg){if(str_starts_with($arg,'--source-root=')){$root=substr($arg,14);}}
    $pass=0;$fail=0;$check=static function($name,$ok)use(&$pass,&$fail):void{if($ok){++$pass;echo "PASS $name\n";}else{++$fail;echo "FAIL $name\n";}};
    $GLOBALS['legacy_status_writes']=0;$GLOBALS['legacy_notes']=0;
    // Load the real callback constant surface; this declaration performs no request or I/O.
    require_once $root.'/src/Shipping/Paynow/YSPaynowStatusCallback.php';
    require_once $root.'/src/Shipping/Paynow/YSPaynowPickupCompletion.php';
    $callback=\YangSheep\YSCartPaynow\Shipping\Paynow\YSPaynowStatusCallback::class;
    $consumer=\YangSheep\YSCartPaynow\Shipping\Paynow\YSPaynowPickupCompletion::class;
    $service=\YangSheep\Ecommerce\Services\Shipping\YSShippingDeliveryCompletion::class;
    $facts=['label_id'=>'17','orderno'=>'M-7','OriginOrderno'=>'7','PayNowLogisticCode'=>'8000','Detail_Status_Description'=>'已取貨','paymentno'=>'PICKUP','StoreDate'=>'','StoreTime'=>'','LogisticNumber'=>'P-7'];
    $event=hash('sha256',wp_json_encode($facts,JSON_UNESCAPED_UNICODE|JSON_UNESCAPED_SLASHES));
    $db=new BridgeDb();$GLOBALS['wpdb']=$db;
    $db->logs[]=['order_id'=>7,'action'=>$callback::ACTION,'idempotency_key'=>$event,'meta'=>wp_json_encode($facts)];
    $db->labels[]=['id'=>'17','order_id'=>'7','provider'=>'paynow','shipping_method'=>'ys_ec_paynow_ship_711','logistics_subtype'=>'711','merchant_trade_no'=>'M-7','provider_trade_no'=>'P-7','is_cancelled'=>'0','status'=>'delivered','status_code'=>'8000','status_detail'=>wp_json_encode($facts)];
    $order=(object)['id'=>7,'status'=>'processing','paid_at'=>'2026-12-10 01:00:00','shipping_method_id'=>'ys_ec_paynow_ship_711','shipping_provider'=>'paynow','shipping_status'=>'delivered','shipping_status_detail'=>wp_json_encode(['pipeline'=>'delivered','history'=>[],'paynow_last'=>array_diff_key($facts,['label_id'=>true])]),'payment_method'=>'card','gateway_id'=>'card','fulfillment_snapshot'=>null];
    \YangSheep\Ecommerce\Models\YSOrder::$order=$order;
    $consumer::observe_committed_callback(7,$event,$db,$service::capture_source_scope($db));
    $check('new Core capability routes committed receipt to common service',count($service::$calls)===1);
    $check('new Core avoids PayNow-local status/payment writer',$GLOBALS['legacy_status_writes']===0&&$GLOBALS['legacy_notes']===0);
    if($service::$calls){$call=$service::$calls[0];$check('common bridge pins order and exact durable label',$call[0]===7&&$call[1]===17);$check('common bridge preserves provider/method/dual trade tuple',$call[2]['provider']==='paynow'&&$call[2]['shipping_method']==='ys_ec_paynow_ship_711'&&$call[2]['merchant_trade_no']==='M-7'&&$call[2]['provider_trade_no']==='P-7');$check('common bridge includes durable receipt reference',$call[3]==='8000'&&$call[4]['kind']==='order_log'&&$call[4]['event_id']===$event&&$call[4]['action']===$callback::ACTION&&$call[4]['facts']===$facts);}
    $count=count($service::$calls);$db->logs[0]['meta']='{}';$consumer::observe_committed_callback(7,$event,$db,$service::capture_source_scope($db));$check('tampered or absent receipt never reaches common writer',count($service::$calls)===$count);
    $db->logs[0]['meta']=wp_json_encode($facts);$db->labels[0]['provider_trade_no']='OTHER';$consumer::observe_committed_callback(7,$event,$db,$service::capture_source_scope($db));$check('changed durable tuple never reaches common writer',count($service::$calls)===$count);
    $db->labels[0]['provider_trade_no']='P-7';$consumer::handle(7,'delivered','in_transit','webhook_paynow',['event_id'=>str_repeat('b',64),'label_id'=>17,'raw_carrier_status'=>'8000'],str_repeat('b',64));$check('arbitrary public hook lacks genuine receipt and cannot complete',count($service::$calls)===$count);
    $count=count($service::$calls);$consumer::observe_committed_callback(7,$event);$check('new Core dedicated lane without original db cannot delegate',count($service::$calls)===$count);
    $replacement=clone $db;$GLOBALS['wpdb']=$replacement;$consumer::observe_committed_callback(7,$event,$db,$service::capture_source_scope($db));$check('same-looking replacement cannot replace committed source db',count($service::$calls)===$count);$GLOBALS['wpdb']=$db;
    $consumer::handle(7,'delivered','in_transit','webhook_paynow',['event_id'=>$event,'label_id'=>17,'raw_carrier_status'=>'8000'],$event);$check('public pipeline hook with genuine receipt still lacks committed source db',count($service::$calls)===$count);
    $check('common bridge passes exact committed source db',$service::$calls&&$service::$calls[0][5]===$db);
    foreach(['prefix','dbname','dbh']as$drift){$scope=$service::capture_source_scope($db);$original=$db->$drift;$db->$drift=$drift==='dbh'?(object)[]:'changed';$reads=count($db->reads);$consumer::observe_committed_callback(7,$event,$db,$scope);$check('same-object '.$drift.' source drift rejects before receipt read',count($service::$calls)===$count&&count($db->reads)===$reads);$db->$drift=$original;}
    echo "SUMMARY passed=$pass failed=$fail no_child_php=true native_db=NOT_RUN\n";exit($fail?1:0);
}
