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
}
