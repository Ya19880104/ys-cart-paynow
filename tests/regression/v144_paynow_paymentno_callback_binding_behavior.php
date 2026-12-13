<?php
/**
 * Actual callback + actual pickup consumer, finite SQL/transaction/Core boundary only.
 * Source may be selected with --source-root=...; no native DB, HTTP, child or process launch.
 * Official C2C v2.5 p23 omits LogisticNumber; persisted subtype comes from Requester::$service.
 */
declare(strict_types=1);
namespace {
    define('ABSPATH', __DIR__.'/'); define('YS_ECOMMERCE_TABLE_PREFIX','ys_ec_'); define('ARRAY_A','ARRAY_A');
    function __($value,$domain='') { return $value; }
    function sanitize_text_field($value) { return trim(strip_tags((string)$value)); }
    function wp_json_encode($value,$flags=0,$depth=512) { return json_encode($value,$flags,$depth); }
    function current_time($type) { return '2026-12-12 02:30:00'; }
    function wp_remote_request(...$args) { ++PaymentNoHarness::$http_calls; PaymentNoHarness::reject('unexpected supplier HTTP'); }
    final class WP_REST_Request {
        public function __construct(public array $fields,public mixed $token='synthetic-token',public string $raw='',public string $format='form') {}
        public function get_query_params() { return ['token'=>$this->token]; }
        public function get_body_params() { return $this->format==='form'?$this->fields:[]; }
        public function get_json_params() { return $this->format==='json'?$this->fields:null; }
        public function get_body() { return $this->raw; }
    }
    final class WP_REST_Response { public function __construct(public mixed $data,public int $status=200,public array $headers=[]) {} }
    final class PaymentNoHarness {
        public static array $diagnostics=[];
        public static int $http_calls=0;
        public static function reject(string $why): never { self::$diagnostics[]=$why; throw new \RuntimeException('HARNESS '.$why); }
        public static function native_arity(string $sql,string $types,array $args): void {
            if (substr_count($sql,'?')!==count($args)||strlen($types)!==count($args)) { self::reject('native placeholder/type/value arity'); }
            foreach ($args as $i=>$arg) {
                if (($types[$i]==='i'&&!is_int($arg))||($types[$i]==='s'&&!is_string($arg)&&$arg!==null)||!in_array($types[$i],['s','i'],true)) { self::reject('native bound type'); }
            }
        }
        public static function active(array $row,int $order): bool { return (int)$row['order_id']===$order&&(string)$row['is_cancelled']==='0'&&$row['status']!=='cancelled'; }
        public static function newer(array $a,array $b): bool {
            if ($a['created_at']!==null&&$b['created_at']===null) { return true; }
            if ($a['created_at']===null&&$b['created_at']!==null) { return false; }
            return strcmp((string)$a['created_at'],(string)$b['created_at'])>0||($a['created_at']===$b['created_at']&&(int)$a['id']>(int)$b['id']);
        }
        public static function current(array $labels,int $order,string $sql): array {
            if (!str_contains($sql,'is_cancelled = 0')||!str_contains($sql,"status <> 'cancelled'")||!str_contains($sql,'ORDER BY created_at DESC, id DESC')) { self::reject('current label SQL contract'); }
            $rows=array_values(array_filter($labels,static fn($row)=>self::active($row,$order)));
            usort($rows,static fn($a,$b)=>self::newer($a,$b)?-1:(self::newer($b,$a)?1:0)); return array_slice($rows,0,1);
        }
    }
}
namespace YangSheep\YSCartPaynow {
    final class Plugin { public static function is_callback_processing_enabled(): bool { return true; } public static function check_failed_callback_verification(string $context): ?\WP_Error { return null; } }
}
namespace YangSheep\YSCartPaynow\Shipping\Paynow {
    final class YSPaynowCredentials { public static function status_token(): string { return 'synthetic-token'; } }
}
namespace YangSheep\Ecommerce\Utils { final class YSLogger { public static array $entries=[]; public static function __callStatic($name,$args): void { self::$entries[]=[$name,$args]; } } }
namespace YangSheep\Ecommerce\Enums {
    final class YSShippingPipelineState {
        public const ORDER_PLACED='order_placed',PREPARING='preparing',IN_TRANSIT='in_transit',ARRIVED_AT_STORE='arrived_at_store',DELIVERED='delivered',RETURNED='returned',FAILED='failed';
        public static function all_states(): array { return ['order_placed','preparing','in_transit','arrived_at_store','delivered','returned','failed']; }
    }
}
namespace YangSheep\Ecommerce\Services\Shipping {
    class YSCarrierAdapter { public function can_transition(string $from,string $to,string $type): bool { return !in_array($from,['delivered','returned','failed'],true); } }
    final class YSShippingPipelineService {
        public static array $hooks=[]; public static $on_hook=null;
        public static function publish_advance_hook(array $event): bool { self::$hooks[]=$event; if (is_callable(self::$on_hook)) { (self::$on_hook)(); } return true; }
        public static function recover_pending_hook(...$args): void { if (is_callable(self::$on_hook)) { (self::$on_hook)(); } }
    }
    /** Common writer is deliberately a recording boundary, not a financial/state completion simulation. */
    final class YSShippingDeliveryCompletion {
        public static array $calls=[];
        public static function capture_source_scope(?object $db): ?array { return $db?['db'=>$db,'prefix'=>$db->prefix,'dbname'=>$db->dbname,'handle'=>$db->dbh]:null; }
        public static function observe_callback(int $order,int $label,array $binding,string $code,array $receipt,?object $db=null,?array $scope=null): array {
            self::$calls[]=['args'=>func_get_args(),'committed'=>\YangSheep\Ecommerce\Services\Database\YSNativeTransactionTransport::$last->committed]; return ['success'=>true];
        }
    }
}
namespace YangSheep\Ecommerce\Models {
    final class YSOrder {
        public static int $legacy_writes=0;
        public static function forget($id): void {}
        public static function find($id) { return (object)array_merge(\YangSheep\Ecommerce\Services\Database\YSNativeTransactionTransport::$last->order,['status'=>'processing','paid_at'=>'2026-12-10 01:00:00','payment_method'=>'card','gateway_id'=>'card','fulfillment_snapshot'=>null]); }
        public static function transition_status(...$args): string { ++self::$legacy_writes; return 'unexpected'; }
    }
}
namespace YangSheep\Ecommerce\Admin { final class YSOrderAdmin { public static function log_order_event_once(...$args): bool { return false; } } }
namespace YangSheep\Ecommerce\Services\Database {
    final class YSMysqliNativeSqlDriver { public static function from_handle($handle) { return $handle; } }
    final class YSNativeTransactionTransport {
        public static array $seed=[]; public static ?self $last=null; public static string $fault=''; public static $on_lookup=null,$before_label_cas=null;
        public array $order,$labels,$logs,$snapshot; public array $reads=[],$writes=[],$lookup_ids=[]; public bool $committed=false,$rolled=false;
        public int $rollback_calls=0;
        public static function admit($driver,$nonce) { $t=new self(); $t->order=self::$seed['order']; $t->labels=self::$seed['labels']; $t->logs=self::$seed['logs']??[]; $t->snapshot=[$t->order,$t->labels,$t->logs]; return self::$last=$t; }
        private function result(bool $ok=true,array $rows=[],int $affected=0) { return (object)['success'=>$ok,'rows'=>$rows,'affected_rows'=>$affected]; }
        public function begin() { return $this->result(); }
        public function is_poisoned(): bool { return false; }
        public function prepared_read($sql,$types,$args) {
            \PaymentNoHarness::native_arity($sql,$types,$args); $this->reads[]=$sql;
            if (str_contains($sql,'paynow_schema')) { return $this->result(true,array_map(static fn($name)=>['TABLE_NAME'=>$name,'ENGINE'=>'InnoDB'],$args)); }
            if (str_contains($sql,'paynow_unique')) { return $this->result(true,[['NON_UNIQUE'=>'0','columns_list'=>'order_id,action,idempotency_key']]); }
            if (str_contains($sql,'paynow_paymentno_columns')) { return $this->result(true,self::$fault==='missing_payment_column'?[]:[['COLUMN_NAME'=>'cvs_payment_no']]); }
            if (str_contains($sql,'paynow_label_lookup')||str_contains($sql,'paynow_paymentno_lookup')) {
                if (!str_contains($sql,"provider = 'paynow'")||!str_contains($sql,'LIMIT 2')) { \PaymentNoHarness::reject('lookup provider/limit'); }
                preg_match_all('/CAST\((merchant_trade_no|provider_trade_no|cvs_payment_no) AS BINARY\) = CAST\(\? AS BINARY\)/',$sql,$matches);
                if (count($matches[1])!==count($args)) { \PaymentNoHarness::reject('lookup predicate/argument shape'); }
                $rows=array_values(array_filter($this->labels,static function($row)use($matches,$args,$sql){
                    if ($row['provider']!=='paynow') { return false; }
                    foreach ($matches[1] as $i=>$key) { if (($row[$key]??null)!==$args[$i]) { return false; } }
                    if (str_contains($sql,'is_cancelled = 0')&&(string)$row['is_cancelled']!=='0') { return false; }
                    if (str_contains($sql,"status <> 'cancelled'")&&$row['status']==='cancelled') { return false; }
                    if (str_contains($sql,"provider_trade_no <> ''")&&$row['provider_trade_no']==='') { return false; }
                    return true;
                }));
                $rows=array_slice($rows,0,2); $this->lookup_ids=array_column($rows,'id');
                if (is_callable(self::$on_lookup)) { (self::$on_lookup)($this); }
                return $this->result(true,$rows);
            }
            if (str_contains($sql,'paynow_order_lock')||str_contains($sql,'paynow_order_read')) { return $this->result(true,[$this->order]); }
            if (str_contains($sql,'paynow_label_lock')) { return $this->result(true,\PaymentNoHarness::current($this->labels,$args[0],$sql)); }
            if (str_contains($sql,'paynow_label_read')) { return $this->result(true,isset($this->labels[$args[0]])&&(int)$this->labels[$args[0]]['order_id']===$args[1]?[$this->labels[$args[0]]]:[]); }
            if (str_contains($sql,'paynow_receipt_read')) { return $this->result(true,isset($this->logs[$args[2]])?[$this->logs[$args[2]]]:[]); }
            if (str_contains($sql,'paynow_attempts_schema')) { return $this->result(true,[]); }
            \PaymentNoHarness::reject('unmodelled native read');
        }
        public function prepared_write($sql,$types,$args,$expected=null) {
            \PaymentNoHarness::native_arity($sql,$types,$args); $this->writes[]=$sql;
            if (self::$fault==='write') { return $this->result(false); }
            if (str_contains($sql,'paynow_order_cas')) {
                if (self::$fault==='order_cas'||$args[4]!==41||$args[5]!==$this->order['shipping_status']||$args[6]!==$this->order['shipping_status_detail']||$args[7]!==$this->order['shipping_method_id']||$args[8]!==$this->order['shipping_provider']) { return $this->result(false); }
                $current=$this->labels[$args[10]]??null;
                if ($current===null||!str_contains($sql,'newer_label.is_cancelled = 0')||!str_contains($sql,"newer_label.status <> 'cancelled'")||!str_contains($sql,'newer_label.created_at <=> current_label.created_at')) { \PaymentNoHarness::reject('order CAS current-label shape'); }
                foreach ($this->labels as $row) { if (\PaymentNoHarness::active($row,$args[9])&&\PaymentNoHarness::newer($row,$current)) { return $this->result(false); } }
                [$this->order['shipping_status'],$this->order['shipping_status_detail'],$updated,$this->order['tracking_number']]=$args; return $this->result(true,[],1);
            }
            if (str_contains($sql,'paynow_label_cas')) {
                if (is_callable(self::$before_label_cas)) { (self::$before_label_cas)($this); }
                $row=$this->labels[$args[6]]??null; if ($row===null) { return $this->result(false); }
                $where=substr($sql,strpos($sql,' WHERE ')+7);
                preg_match_all('/(?<![a-z_])(id|order_id) = \?|CAST\((merchant_trade_no|provider_trade_no|shipping_method|logistics_subtype|cvs_payment_no|status) AS BINARY\) = CAST\(\? AS BINARY\)/',$where,$matches,PREG_SET_ORDER);
                if (count($matches)!==count($args)-6) { \PaymentNoHarness::reject('label CAS predicate/argument shape'); }
                foreach ($matches as $i=>$m) { $key=$m[1]!==''?$m[1]:$m[2]; $value=$args[$i+6]; if (in_array($key,['id','order_id'],true)?(int)$row[$key]!==$value:$row[$key]!==$value) { return $this->result(false); } }
                if ($row['provider']!=='paynow'||(string)$row['is_cancelled']!=='0'||self::$fault==='label_cas') { return $this->result(false); }
                [$row['status'],$row['status_code'],$row['status_detail'],$row['tracking_number']]=$args;
                if (self::$fault==='projection') { $row['status_detail']='{}'; }
                $this->labels[$args[6]]=$row; return $this->result(true,[],1);
            }
            if (str_contains($sql,'paynow_receipt_insert')) { $this->logs[$args[6]]=['id'=>'1','meta'=>self::$fault==='receipt'?'{}':$args[5]]; return $this->result(true,[],1); }
            \PaymentNoHarness::reject('unmodelled native write');
        }
        public function commit() { if (self::$fault==='commit') { return $this->result(false); } $this->committed=true; return $this->result(); }
        public function rollback() { ++$this->rollback_calls; if (self::$fault==='rollback') { return $this->result(false); } [$this->order,$this->labels,$this->logs]=$this->snapshot; $this->rolled=true; return $this->result(); }
    }
}
namespace {
    final class PaymentNoDb {
        public string $prefix='wp_',$dbname='offline',$last_error=''; public object $dbh; public array $reads=[];
        public function __construct() { $this->dbh=(object)[]; }
        public function prepare($sql,...$args) {
            if (preg_match_all('/(?<!%)%[ds]/',$sql)!==count($args)) { PaymentNoHarness::reject('wpdb placeholder/value arity'); }
            return json_encode([$sql,$args],JSON_THROW_ON_ERROR);
        }
        public function get_results($prepared,$format=null) {
            [$sql,$args]=json_decode($prepared,true,512,JSON_THROW_ON_ERROR); $this->reads[]=$sql; $tx=\YangSheep\Ecommerce\Services\Database\YSNativeTransactionTransport::$last;
            if (str_contains($sql,'paynow_pickup_receipt')) { return isset($tx->logs[$args[2]])?[$tx->logs[$args[2]]]:[]; }
            if (str_contains($sql,'paynow_pickup_label')) { return PaymentNoHarness::current($tx->labels,$args[0],$sql); }
            PaymentNoHarness::reject('unmodelled completion read');
        }
    }
    $root=dirname(__DIR__,2); foreach ($argv as $arg) { if (str_starts_with($arg,'--source-root=')) { $root=substr($arg,14); } }
    require $root.'/src/Services/Shipping/Adapters/YSPaynowAdapter.php'; require $root.'/src/Shipping/Paynow/YSPaynowStatusCallback.php'; require $root.'/src/Shipping/Paynow/YSPaynowPickupCompletion.php';
    $callback=\YangSheep\YSCartPaynow\Shipping\Paynow\YSPaynowStatusCallback::class; $consumer=\YangSheep\YSCartPaynow\Shipping\Paynow\YSPaynowPickupCompletion::class;
    $tx=\YangSheep\Ecommerce\Services\Database\YSNativeTransactionTransport::class; $common=\YangSheep\Ecommerce\Services\Shipping\YSShippingDeliveryCompletion::class; $pipeline=\YangSheep\Ecommerce\Services\Shipping\YSShippingPipelineService::class;
    $pass=0; $fail=0; $check=static function(string $name,bool $ok)use(&$pass,&$fail):void { $ok?++$pass:++$fail; echo ($ok?'PASS ':'FAIL ').$name."\n"; };
    $base=['orderno'=>'ORDER41','OriginOrderno'=>'SOURCE41','PayNowLogisticCode'=>'8000','Detail_Status_Description'=>'picked up','paymentno'=>'000P001'];
    $legacy=$base+['StoreDate'=>'','StoreTime'=>'','LogisticNumber'=>'L001'];
    $label=['id'=>'7','order_id'=>'41','provider'=>'paynow','shipping_method'=>'ys_ec_paynow_ship_711','logistics_subtype'=>'01','merchant_trade_no'=>'ORDER41','provider_trade_no'=>'L001','cvs_payment_no'=>'000P001','status'=>'label_created','status_code'=>'','status_detail'=>'','tracking_number'=>'L001','is_cancelled'=>'0','created_at'=>'2026-12-11 09:00:00'];
    $seed=static function(array $labels=[],string $method='ys_ec_paynow_ship_711')use($tx,$common,$pipeline,$label):PaymentNoDb {
        $db=new PaymentNoDb(); $GLOBALS['wpdb']=$db; $tx::$last=null; $tx::$fault=''; $tx::$on_lookup=null; $tx::$before_label_cas=null; $common::$calls=[]; $pipeline::$hooks=[]; $pipeline::$on_hook=null;
        \YangSheep\Ecommerce\Models\YSOrder::$legacy_writes=0;
        $tx::$seed=['order'=>['id'=>'41','shipping_provider'=>'paynow','shipping_method_id'=>$method,'shipping_status'=>'preparing','shipping_status_detail'=>'{}','tracking_number'=>'L001'],'labels'=>$labels?:[7=>$label]]; return $db;
    };
    $facts_for=static function(array $vendor,array $row)use($base):array {
        return ['label_id'=>$row['id'],'orderno'=>$vendor['orderno'],'OriginOrderno'=>$vendor['OriginOrderno'],'PayNowLogisticCode'=>$vendor['PayNowLogisticCode'],'Detail_Status_Description'=>$vendor['Detail_Status_Description'],'paymentno'=>$vendor['paymentno'],'StoreDate'=>$vendor['StoreDate']??'','StoreTime'=>$vendor['StoreTime']??'','receipt_version'=>'paynow-paymentno-v1','vendor_logistic_number_present'=>false,'vendor_optional_fields_mask'=>(array_key_exists('StoreDate',$vendor)?1:0)|(array_key_exists('StoreTime',$vendor)?2:0),'binding_provenance'=>'stored_cvs_payment_no','bound_provider'=>'paynow','bound_shipping_method'=>$row['shipping_method'],'bound_logistics_subtype'=>$row['logistics_subtype'],'bound_merchant_trade_no'=>$row['merchant_trade_no'],'bound_provider_trade_no'=>$row['provider_trade_no'],'bound_paymentno'=>$row['cvs_payment_no']];
    };
    $assert_success=static function(string $name,array $vendor,array $row)use($seed,$callback,$tx,$common,$check,$facts_for):void {
        $db=$seed([7=>$row],$row['shipping_method']); $response=$callback::handle(new WP_REST_Request($vendor)); $t=$tx::$last;
        $facts=$facts_for($vendor,$row); $meta=json_encode($facts,JSON_UNESCAPED_UNICODE|JSON_UNESCAPED_SLASHES); $key=hash('sha256',$meta); $entry=$common::$calls[0]??null;
        $check($name.' actual DOC callback commits/ACKs',$response->status===200&&$response->data==='OK'&&$t?->committed===true);
        $check($name.' exact 18-key vendor/bound receipt hash',isset($t->logs[$key])&&$t->logs[$key]['meta']===$meta&&count($facts)===18&&!array_key_exists('LogisticNumber',$facts));
        $detail=$t?json_decode($t->order['shipping_status_detail'],true):null;
        $check($name.' both projections preserve versioned facts',$t!==null&&$t->labels[7]['status_detail']===$meta&&($detail['paynow_last']??null)===$facts);
        $check($name.' actual consumer delegates stored identity without inventing vendor ID',$entry!==null&&$entry['committed']&&$entry['args'][2]===array_intersect_key($row,array_flip(['provider','shipping_method','logistics_subtype','merchant_trade_no','provider_trade_no']))&&$entry['args'][4]['facts']===$facts&&$entry['args'][4]['identity_map']['provider_trade_no']==='bound_provider_trade_no');
        $check($name.' original DB/scope and single writer boundary',$entry!==null&&$entry['args'][5]===$db&&$entry['args'][6]===$common::capture_source_scope($db)&&\YangSheep\Ecommerce\Models\YSOrder::$legacy_writes===0);
    };
    foreach (['01'=>'711','03'=>'family','05'=>'hilife'] as $subtype=>$suffix) {
        $row=array_replace($label,['shipping_method'=>'ys_ec_paynow_ship_'.$suffix,'logistics_subtype'=>(string)$subtype]);
        $assert_success('official '.(string)$subtype.' missing ID',$base,$row);
        $assert_success('official '.(string)$subtype.' optional date/time',$base+['StoreDate'=>'2026/12/11','StoreTime'=>'12:30:00'],$row);
    }
    // The legacy path, including its exact original nine-key event hash, remains a real entry control.
    $seed(); $r=$callback::handle(new WP_REST_Request($legacy)); $t=$tx::$last;
    $oldfacts=['label_id'=>'7']+array_replace(array_fill_keys($callback::FIELDS,''),$legacy); $oldmeta=json_encode($oldfacts,JSON_UNESCAPED_UNICODE|JSON_UNESCAPED_SLASHES); $oldkey=hash('sha256',$oldmeta);
    $check('legacy explicit ID retains original nine-key bytes/hash',$r->status===200&&isset($t->logs[$oldkey])&&$t->logs[$oldkey]['meta']===$oldmeta&&count($oldfacts)===9);
    $check('legacy consumer retains original identity map',count($common::$calls)===1&&$common::$calls[0]['args'][4]['identity_map']['provider_trade_no']==='LogisticNumber');
    foreach (['blank'=>'','null'=>null,'array'=>[],'mismatch'=>'WRONG'] as $name=>$value) {
        $seed(); $r=$callback::handle(new WP_REST_Request($base+['LogisticNumber'=>$value]));
        $check('explicit '.$name.' ID never falls back to known payment',in_array($r->status,[400,403],true)&&($tx::$last===null||$tx::$last->writes===[])&&$common::$calls===[]);
    }
    foreach (['missing'=>null,'blank'=>'','array'=>[],'integer'=>123,'whitespace'=>' 000P001','case'=>'000p001','leading zero'=>'P001'] as $name=>$value) {
        $seed(); $fields=$base; if ($name==='missing') { unset($fields['paymentno']); } else { $fields['paymentno']=$value; }
        $r=$callback::handle(new WP_REST_Request($fields)); $check('payment '.$name.' is not silently rebound',in_array($r->status,[400,403],true)&&($tx::$last===null||$tx::$last->writes===[])&&$common::$calls===[]);
    }
    foreach (['cancelled duplicate'=>['status'=>'cancelled','is_cancelled'=>'1'],'empty-provider duplicate'=>['provider_trade_no'=>'']] as $name=>$delta) {
        $duplicate=array_replace($label,['id'=>'88'],$delta); $seed([7=>$label,88=>$duplicate]); $r=$callback::handle(new WP_REST_Request($base));
        $check($name.' counts before eligibility filters',$r->status===403&&$tx::$last!==null&&$tx::$last->lookup_ids===['7','88']&&$tx::$last->writes===[]&&$common::$calls===[]);
    }
    $other=array_replace($label,['id'=>'88','merchant_trade_no'=>'OTHER','created_at'=>'2026-12-10 00:00:00']); $seed([7=>$label,88=>$other]); $r=$callback::handle(new WP_REST_Request($base));
    $check('same payment on a different merchant order is not an ambiguity',$r->status===200&&$tx::$last->lookup_ids===['7']&&count($common::$calls)===1);
    foreach (['empty stored ID'=>['provider_trade_no'=>''],'wrong subtype'=>['logistics_subtype'=>'03'],'home36 documented scope'=>['shipping_method'=>'ys_ec_paynow_ship_tcat','logistics_subtype'=>'36']] as $name=>$delta) {
        $row=array_replace($label,$delta); $seed([7=>$row],$row['shipping_method']);
        $payload=$name==='home36 documented scope'?array_replace($base,['PayNowLogisticCode'=>'500','Detail_Status_Description'=>'delivered']):$base;
        $r=$callback::handle(new WP_REST_Request($payload));
        if($name==='home36 documented scope'){
            $check('home36 documented code500 admits omitted-ID lane',$r->status===200&&$tx::$last?->committed===true&&count($common::$calls)===1);
        }else{
            $check($name.' cannot admit omitted-ID lane',in_array($r->status,[400,403],true)&&$tx::$last!==null&&$tx::$last->writes===[]&&$common::$calls===[]);
        }
    }
    $home=array_replace($label,['shipping_method'=>'ys_ec_paynow_ship_tcat','logistics_subtype'=>'36']); $seed([7=>$home],$home['shipping_method']); $r=$callback::handle(new WP_REST_Request($legacy));
    $check('home36 explicit-ID legacy callback remains supported',$r->status===200&&count($common::$calls)===1);
    $unknownHome=array_replace($home,['logistics_subtype'=>'06']);
    $seed([7=>$unknownHome],$unknownHome['shipping_method']); $tx::$fault='rollback'; $r=$callback::handle(new WP_REST_Request($base));
    $check('matched unknown06 with unconfirmed rollback returns retryable503',$r->status===503&&$tx::$last?->rollback_calls===1&&$tx::$last->rolled===false&&$tx::$last->writes===[]&&$common::$calls===[]);
    // Server-only fields supplied by a client must not become authoritative.
    $assert_success('client fake provenance ignored',$base+['receipt_version'=>'forged','bound_provider_trade_no'=>'FORGED','binding_provenance'=>'forged','vendor_logistic_number_present'=>true],$label);
    foreach (['cvs_payment_no'=>'CHANGED','provider_trade_no'=>'CHANGED','shipping_method'=>'ys_ec_paynow_ship_family','logistics_subtype'=>'03'] as $column=>$value) {
        $seed(); $tx::$on_lookup=static function($t)use($column,$value):void { $t->labels[7][$column]=$value; }; $r=$callback::handle(new WP_REST_Request($base));
        $check('lookup-to-lock '.$column.' drift cannot write',$r->status===403&&$tx::$last->writes===[]&&$common::$calls===[]);
    }
    foreach (['order_cas','label_cas','projection','receipt','commit'] as $fault) {
        $seed(); $tx::$fault=$fault; $r=$callback::handle(new WP_REST_Request($base));
        $check($fault.' failure never ACKs or delegates',$r->status===503&&$common::$calls===[]);
    }
    foreach (['cvs_payment_no'=>'CHANGED','provider_trade_no'=>'CHANGED','shipping_method'=>'ys_ec_paynow_ship_family','logistics_subtype'=>'03'] as $column=>$value) {
        $seed(); $tx::$before_label_cas=static function($t)use($column,$value):void { $t->labels[7][$column]=$value; }; $r=$callback::handle(new WP_REST_Request($base));
        $check('label CAS '.$column.' preimage drift fails closed',$r->status===503&&$tx::$last?->rolled===true&&$common::$calls===[]);
    }
    $seed(); $tx::$fault='missing_payment_column'; $r=$callback::handle(new WP_REST_Request($base));
    $check('new payment-column evidence missing denies only omitted-ID lane',$r->status===503&&$tx::$last?->writes===[]&&$common::$calls===[]);
    $seed(); $tx::$fault='missing_payment_column'; $r=$callback::handle(new WP_REST_Request($legacy));
    $check('new payment-column proof does not gate legacy callback',$r->status===200&&count($common::$calls)===1);
    $seed(); $r=$callback::handle(new WP_REST_Request($base,'wrong-token'));
    $check('unchanged query token guard runs before any lookup',$r->status===403&&$tx::$last===null&&$common::$calls===[]);
    foreach (['json','raw-json','raw-form'] as $format) {
        $seed(); $raw=$format==='raw-json'?json_encode($base):($format==='raw-form'?http_build_query($base):'');
        $r=$callback::handle(new WP_REST_Request($format==='json'?$base:[],'synthetic-token',$raw,$format));
        $check($format.' parser preserves genuine absent-ID presence',$r->status===200&&count($common::$calls)===1);
    }
    $db=$seed(); $r=$callback::handle(new WP_REST_Request($base)); $t=$tx::$last;
    if ($t!==null&&$t->committed) {
        $key=array_key_first($t->logs); $facts=json_decode($t->logs[$key]['meta'],true);
        $tx::$seed=['order'=>$t->order,'labels'=>$t->labels,'logs'=>$t->logs]; $common::$calls=[]; $r=$callback::handle(new WP_REST_Request($base));
        $check('exact versioned replay resumes without another write',$r->status===200&&$tx::$last->writes===[]&&count($common::$calls)===1);
        $tx::$last->labels[7]['status_detail']=json_encode(['ShipStatus'=>'8000','ShipStatusMsg'=>'query verified']); $common::$calls=[];
        $consumer::observe_committed_callback(41,$key,$db,$common::capture_source_scope($db));
        $check('exact replay after genuine query-shaped label projection can resume',count($common::$calls)===1);
        $tx::$last->labels[7]['cvs_payment_no']='CHANGED'; $common::$calls=[];
        $consumer::observe_committed_callback(41,$key,$db,$common::capture_source_scope($db));
        $check('consumer rechecks payment tuple after commit',$common::$calls===[]);
        $tx::$last->labels[7]['cvs_payment_no']='000P001';
        foreach (['empty'=>'{}','wrong completion code'=>json_encode(['ShipStatus'=>'8500','ShipStatusMsg'=>'different code']),'extra query key'=>json_encode(['ShipStatus'=>'8000','ShipStatusMsg'=>'query verified','unverified'=>true])] as $name=>$projection) {
            $tx::$last->labels[7]['status_detail']=$projection; $common::$calls=[];
            $consumer::observe_committed_callback(41,$key,$db,$common::capture_source_scope($db));
            $check('consumer rejects '.$name.' label projection beside a genuine receipt',$common::$calls===[]);
        }
        $tx::$last->labels[7]['status_detail']=json_encode($facts,JSON_UNESCAPED_UNICODE|JSON_UNESCAPED_SLASHES);
        $good_detail=$tx::$last->order['shipping_status_detail']; $changed=json_decode($good_detail,true); $changed['paynow_last']['paymentno']='OTHER';
        $tx::$last->order['shipping_status_detail']=json_encode($changed); $common::$calls=[];
        $consumer::observe_committed_callback(41,$key,$db,$common::capture_source_scope($db));
        $check('consumer rejects a changed order-only paynow_last projection',$common::$calls===[]);
        $tx::$last->order['shipping_status_detail']=$good_detail;
        $changed_facts=$facts; $changed_facts['Detail_Status_Description']='changed without a new event'; $changed_meta=json_encode($changed_facts,JSON_UNESCAPED_UNICODE|JSON_UNESCAPED_SLASHES);
        $tx::$last->logs[$key]['meta']=$changed_meta; $tx::$last->labels[7]['status_detail']=$changed_meta;
        $changed=json_decode($good_detail,true); $changed['paynow_last']=$changed_facts; $tx::$last->order['shipping_status_detail']=json_encode($changed); $common::$calls=[];
        $consumer::observe_committed_callback(41,$key,$db,$common::capture_source_scope($db));
        $check('consumer rejects matched projections whose content no longer hashes to the event',$common::$calls===[]);
        $tx::$last->logs[$key]['meta']=json_encode($facts,JSON_UNESCAPED_UNICODE|JSON_UNESCAPED_SLASHES); $tx::$last->order['shipping_status_detail']=$good_detail;
        foreach (['receipt_version'=>'unknown','vendor_logistic_number_present'=>true,'vendor_optional_fields_mask'=>'0','bound_provider_trade_no'=>'OTHER','binding_provenance'=>'client'] as $column=>$value) {
            $bad=$facts; $bad[$column]=$value; $badmeta=json_encode($bad,JSON_UNESCAPED_UNICODE|JSON_UNESCAPED_SLASHES); $badkey=hash('sha256',$badmeta);
            $tx::$last->logs[$badkey]=['id'=>'2','meta'=>$badmeta]; $tx::$last->labels[7]['status_detail']=$badmeta;
            $detail=json_decode($tx::$last->order['shipping_status_detail'],true); $detail['paynow_last']=$bad; $tx::$last->order['shipping_status_detail']=json_encode($detail);
            $common::$calls=[]; $consumer::observe_committed_callback(41,$badkey,$db,$common::capture_source_scope($db));
            $check('self-hashed receipt '.$column.' tamper cannot delegate',$common::$calls===[]);
        }
    } else {
        foreach (['exact versioned replay resumes without another write','exact replay after genuine query-shaped label projection can resume','consumer rechecks payment tuple after commit'] as $name) { $check($name,false); }
        foreach (['receipt_version','vendor_logistic_number_present','vendor_optional_fields_mask','bound_provider_trade_no','binding_provenance'] as $column) { $check('self-hashed receipt '.$column.' tamper cannot delegate',false); }
        foreach (['empty','wrong completion code','extra query key'] as $name) { $check('consumer rejects '.$name.' label projection beside a genuine receipt',false); }
        $check('consumer rejects a changed order-only paynow_last projection',false);
        $check('consumer rejects matched projections whose content no longer hashes to the event',false);
    }
    $check('all finite SQL/type/placeholder seams were reached without HARNESS diagnostics',PaymentNoHarness::$diagnostics===[]);
    $check('callback handling never calls supplier business API',PaymentNoHarness::$http_calls===0);
    echo 'TRACE '.json_encode(['harness_diagnostics'=>PaymentNoHarness::$diagnostics,'source_root'=>$root],JSON_UNESCAPED_SLASHES)."\n";
    echo "SUMMARY passed=$pass failed=$fail actual_callback=true actual_consumer=true common_writer=RECORDING_STUB finite_sql=true native_db=NOT_RUN http=NOT_RUN child_php=0\n";
    exit($fail?1:0);
}
