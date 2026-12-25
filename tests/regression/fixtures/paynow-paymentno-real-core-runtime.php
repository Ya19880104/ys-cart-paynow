<?php
/** Real Gate fixture: actual callee topology/engine admission, finite DB/Fence/custody, real Model and recording outbox. */
declare(strict_types=1);

namespace {
    $GLOBALS['flow_real_model']=true;
    define('ABSPATH', __DIR__ . '/');
    define('YS_ECOMMERCE_TABLE_PREFIX', 'ys_ec_');
    function wp_json_encode($value, int $flags = 0) { return json_encode($value, $flags); }
    function current_time(string $type): string { return '2026-12-11 16:00:00'; }
    function do_action(string $name, ...$args): void { $GLOBALS['flow_hooks'][] = [$name, $args]; }
    final class FlowDb {
        public string $prefix = 'wp_';
        public string $dbname = 'flow_offline';
        public string $last_error = '';
        public object $dbh;
        public function __construct(){ $this->dbh=(object)['handle'=>'original']; }
        public bool $ready=true;
        public string $owner_nonce='aaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaa';
        public string $connection_id='1';
        public bool $close_fail=false;
        public bool $close_throw=false;
        public int $release_lock_calls=0;
        public array $orders = [];
        public array $labels = [];
        public array $logs = [];
        public array $queries = [];
        public array $gate_touches=[],$gate_metadata=[];
        public ?string $bad_engine_role=null,$temporary_role=null;
        public bool $transaction = false;
        public bool $commit_fail = false;
        public bool $read_fail = false;
        public bool $write_fail = false;
        public bool $silent_noop = false;
        public bool $custody_ok = true;
        public bool $transition_fail = false;
        public bool $transition_lose = false;
        public bool $savepoint_fail=false;
        public bool $transaction_lost=false;
        public bool $rollback_fail=false;
        public bool $note_fail=false;
        public int $closed=0;
        public int $rollbacks=0;
        public $on_begin = null;
        public int $status_events = 0;
        public array $transition_calls = [];
        private array $prepared = [];
        private ?array $before = null;
        public function prepare(string $sql, ...$args): string {
            if (count($args) === 1 && is_array($args[0])) { $args = $args[0]; }
            if(preg_match_all('/(?<!%)%[sdf]/',$sql)!==count($args)){throw new \RuntimeException('HARNESS_REAL_GATE_BIND_ARITY');}
            $key = $sql . ' /*flow-bind-' . count($this->prepared) . '*/';
            $this->prepared[$key] = [$sql, $args];
            return $key;
        }
        public function bound(string $query): array { return $this->prepared[$query] ?? [$query, []]; }
        public function get_row(string $query) {
            [$sql, $args] = $this->bound($query); $this->queries[] = [$sql, $args];
            if ($this->read_fail) { $this->last_error = 'offline read fault'; return null; }
            $this->last_error = '';
            if (str_starts_with($sql,'SHOW CREATE TABLE ')) {
                preg_match('/`([^`]+)`\.`([^`]+)`/',$sql,$m);$name=$m[2]??'';$role=substr($name,strlen($this->prefix.'ys_ec_'));$this->gate_metadata[]=['kind'=>'definition','role'=>$role,'transaction'=>$this->transaction];
                return (object)['Create Table'=>'CREATE '.($this->temporary_role===$role?'TEMPORARY ':'').'TABLE `'.$name.'` (`id` bigint) ENGINE=InnoDB'];
            }
            if (str_contains($sql,'information_schema.TABLES')) {
                $name=$args[1]??'';$role=substr($name,strlen($this->prefix.'ys_ec_'));$this->gate_metadata[]=['kind'=>'engine','role'=>$role,'transaction'=>$this->transaction];
                return (object)['table_schema'=>$args[0]??null,'table_name'=>$name,'table_type'=>'BASE TABLE','engine'=>$this->bad_engine_role===$role?'MyISAM':'InnoDB'];
            }
            if (str_starts_with($sql,'SELECT 1 AS touched FROM ')) {
                preg_match('/`([^`]+)`\.`([^`]+)`/',$sql,$m);$role=substr($m[2]??'',strlen($this->prefix.'ys_ec_'));$this->gate_touches[]=['role'=>$role,'transaction'=>$this->transaction];return null;
            }
            if (str_starts_with($sql,'SELECT id, status, payment_detail FROM ')) {
                $row=$this->orders[(int)($args[0]??0)]??null;return $row?(object)array_intersect_key($row,array_flip(['id','status','payment_detail'])):null;
            }
            if (str_contains($sql, 'shipping_label_attempts')) { return (object)['id'=>1,'order_id'=>7,'state'=>'created','label_id'=>17,'attempt'=>1,'active_order_key'=>'order:7']; }
            if (str_contains($sql, 'order_logs')) {
                foreach ($this->logs as $row) {
                    if ((int)$row['order_id'] === (int)($args[0] ?? 0) && $row['action'] === ($args[1] ?? '') && $row['idempotency_key'] === ($args[2] ?? '')) { return (object)$row; }
                }
                return null;
            }
            if (str_contains($sql, 'shipping_labels')) {
                if (str_contains($sql, 'ORDER BY')) {
                    $rows = array_filter($this->labels, fn($x) => (int)$x['order_id'] === (int)($args[0] ?? 0) && (int)$x['is_cancelled'] === 0 && $x['status'] !== 'cancelled');
                    usort($rows, fn($a,$b) => $b['id'] <=> $a['id']);
                    return $rows ? (object)$rows[0] : null;
                }
                $row = $this->labels[(int)($args[0] ?? 0)] ?? null;
                return $row ? (object)$row : null;
            }
            if (str_contains($sql, 'orders')) { $row = $this->orders[(int)($args[0] ?? 0)] ?? null; return $row ? (object)$row : null; }
            throw new \RuntimeException('Unhandled offline read: ' . $sql);
        }
        public function get_results(string $query, $output = null): array { $row = $this->get_row($query); return null === $row ? [] : [ $output === ARRAY_A ? (array)$row : $row ]; }
        public function get_var(string $query) { [$sql,$args]=$this->bound($query);if(str_contains($sql,'GET_LOCK')){return '1';}if(str_contains($sql,'RELEASE_LOCK')){++$this->release_lock_calls;return $this->ready?'1':null;}if(str_starts_with($sql,"SHOW TABLES LIKE '")){return substr($sql,18,-1);}if(str_contains($sql,'COUNT(*)')&&str_contains($sql,'order_logs')){$this->last_error='';return (string)count(array_filter($this->logs,static fn($x)=>(int)$x['order_id']===(int)$args[0]&&$x['action']===$args[1]&&$x['idempotency_key']===$args[2]));}if(str_contains($sql,'COUNT(*)')&&str_contains($sql,'email_logs')){$this->last_error='';return '0';}$row = $this->get_row($query); $values=(array)$row;return $row ? reset($values) : null; }
        public function get_col(string $query):array{[$sql]=$this->bound($query);if(!str_contains($sql,'email_logs')){throw new \RuntimeException('Unhandled offline column: '.$sql);}$this->last_error='';return [];}
        public function update(string $table,array $data,array $where) {
            $rows = str_contains($table,'shipping_labels') ? 'labels' : 'orders';
            $id=(int)($where['id']??0);$row=$this->{$rows}[$id]??null;
            if(!$row||$this->write_fail){return false;}
            foreach($where as $key=>$value){if(($row[$key]??null)!=$value){return 0;}}
            if(!$this->silent_noop){$this->{$rows}[$id]=array_merge($row,$data);}return 1;
        }
        public function query(string $query) {
            [$sql,$args]=$this->bound($query);$this->queries[] = [$sql,$args]; $this->last_error = '';
            if(str_contains($sql,'shipping_delivery_paid_at')){
                $row=$this->orders[(int)$args[2]]??null;if(!$row||$row['status']!==$args[3]){return 0;}$at=4;
                foreach(['payment_detail','paid_at','gateway_id','payment_method','gateway_trade_no','refunded_amount','total','currency']as$key){if($row[$key]===null){if(!str_contains($sql,'`'.$key.'` IS NULL')){return 0;}}elseif($row[$key]!==$args[$at++]){return 0;}}
                if(!$this->silent_noop){$this->orders[(int)$args[2]]['paid_at']=$args[0];$this->orders[(int)$args[2]]['updated_at']=$args[1];}return 1;
            }
            if ($query === 'START TRANSACTION') {
                $this->before = [$this->orders, $this->labels, $this->logs, $this->status_events];
                $this->transaction = true;
                if (is_callable($this->on_begin)) { ($this->on_begin)($this); $this->on_begin = null; }
                return 0;
            }
            if (str_starts_with($query, 'SAVEPOINT ')) { if($this->savepoint_fail){$this->last_error='savepoint fault';return false;}if($this->transaction_lost){$this->custody_ok=false;$this->dbh=(object)['handle'=>'replacement'];}return 0; }
            if ($query === 'ROLLBACK') {
                ++$this->rollbacks;
                if($this->rollback_fail){$this->last_error='rollback fault';return false;}
                if ($this->before) { [$this->orders, $this->labels, $this->logs, $this->status_events] = $this->before; }
                $this->transaction = false; $this->before = null; return 0;
            }
            if ($query === 'COMMIT') {
                if ($this->commit_fail) { $this->last_error = 'offline commit fault'; return false; }
                $this->transaction = false; $this->before = null; return 0;
            }
            throw new \RuntimeException('Unhandled offline control: ' . $query);
        }
        public function close(): bool { ++$this->closed;if($this->close_throw){throw new \RuntimeException('close fault');}if($this->close_fail){return false;}if($this->before){[$this->orders,$this->labels,$this->logs,$this->status_events]=$this->before;}$this->transaction=false;$this->before=null;$this->custody_ok = false;$this->ready=false;return true; }
    }
}

namespace YangSheep\Ecommerce\Utils {
    final class YSLogger { public static function __callStatic($name,$args): void { $GLOBALS['flow_logs'][] = [$name,$args]; } }
}
namespace YangSheep\Ecommerce\Services\Checkout {
    final class YSCheckoutTransactionFence {
        public const OWNER_CONTEXT_CHECKOUT='checkout',OWNER_CONTEXT_RENEWAL='renewal';
        public static function transaction_marker($fence): ?string { $marker=$fence['transaction_savepoint']??null;return is_string($marker)&&preg_match('/\Ays_checkout_tx_[a-f0-9]{32}\z/D',$marker)===1?$marker:null; }
        public static function request_slot_matches($db): bool { return ($GLOBALS['wpdb']??null)===$db; }
        public static function session_matches($db,$fence,$slot=false): bool { return $db->custody_ok && (!$slot||$GLOBALS['wpdb'] === $db)&&$db->owner_nonce===($fence['owner_nonce']??'')&&$db->connection_id===($fence['connection_id']??'')&&$db->dbname===($fence['database']??''); }
        public static function idle_session_matches($db,$fence,$slot=false): bool { return self::session_matches($db,$fence,$slot) && !$db->transaction; }
        public static function original_transaction_proof($db,$fence): bool { return self::session_matches($db,$fence) && $db->transaction && 1===preg_match('/\Ays_checkout_tx_[a-f0-9]{32}\z/D',$fence['transaction_savepoint']??''); }
        public static function effect_time($fence): ?string { return $fence['effect_time'] ?? null; }
        public static function values($fence): ?array { return ['1','flow_offline',str_repeat('a',32)]; }
        public static function sql($fence): string { return 'flow_connection_id = %s AND flow_database = %s AND flow_owner = %s'; }
        public static function read_one($db,$table,$where,$fence,$lock=false) { return $db->custody_ok && isset($db->orders[$where['id']]) ? (object)$db->orders[$where['id']] : null; }
    }
    final class YSExternalEffectCustody {
        public static int $acquisitions=0;
        private $db;
        private function __construct($db) { $this->db=$db; }
        public static function acquire(): ?self { ++self::$acquisitions; $db=$GLOBALS['wpdb']; return !$db->transaction && $db->custody_ok ? new self($db) : null; }
        public function primary(): object { return $this->db; }
        public function primary_fence(): array { return ['table_prefix'=>'wp_','owner_context'=>'checkout','connection_id'=>'1','database'=>'flow_offline','owner_nonce'=>str_repeat('a',32),'effect_time'=>'2026-12-11 16:00:00']; }
        public function is_idle(): bool { return $this->db->custody_ok && !$this->db->transaction; }
        public function close(): void {}
    }
}
namespace YangSheep\Ecommerce\Services\Shipping {
    if(empty($GLOBALS['flow_real_authority'])) {
    final class YSShippingDispatchAuthority {
        public static $before_complete=null;
        public static int $depth=0;
        public static array $abandon_calls=[];
        /** YS CART 3.0.7 起的站別判斷；空字串＝一般網站，merchant_site_clone＝從正式站複製過來的站。 */
        public static function merchant_site_state(object $db): string { return $GLOBALS['flow_site_state']??''; }
        public static function with_order_serialization($id,$fn): array {
            if (is_callable(self::$before_complete)) { (self::$before_complete)($GLOBALS['wpdb']); self::$before_complete=null; }
            ++self::$depth;try{return ['guard'=>true,'result'=>$fn(),'serialization_release'=>'released'];}finally{--self::$depth;}
        }
        public static function with_order_serialization_exact($id,$db,$fence,$fn):array{$reentrant=self::$depth>0;++self::$depth;try{return ['guard'=>true,'reason'=>$reentrant?'reentrant_serialization':'ok','result'=>$fn(),'serialization_release'=>$reentrant?'reentrant':'released'];}finally{--self::$depth;}}
        // 核心 3.0.5 起多第 3 個參數，以參考傳回目前有效的物流單編號，查詢靠它判斷有沒有有效單；替身照真核心的簽章，舊核心只傳 2 個參數也相容。
        public static function label_callback_authority($order_id,$label_id,?int &$current_label_id=null): string {
            $current_label_id=self::newest_active_label_id($order_id);
            $db=$GLOBALS['wpdb']; $ids=[];
            foreach($db->labels as $x){ if((int)$x['order_id']===$order_id && !$x['is_cancelled'] && $x['status']!=='cancelled'){$ids[]=(int)$x['id'];} }
            return $ids && max($ids)===$label_id ? 'current' : 'stale';
        }
        public static function newest_active_label_id($order_id): ?int { $ids=[];foreach($GLOBALS['wpdb']->labels as$x){if((int)$x['order_id']===$order_id&&!$x['is_cancelled']&&$x['status']!=='cancelled'){$ids[]=(int)$x['id'];}}return $ids?max($ids):0; }
        public static function abandon_owned_serialization_session($order_id,$db,$fence,$handle,$isolate_only=false):array{self::$abandon_calls[]=['order_id'=>$order_id,'db'=>$db,'isolate_only'=>$isolate_only];if($isolate_only){return ['outcome'=>'listener_transaction_preserved','closed'=>false];}if($db->dbh!==$handle||!\YangSheep\Ecommerce\Services\Checkout\YSCheckoutTransactionFence::session_matches($db,$fence,false)){return ['outcome'=>'foreign_session_untouched'];}try{$closed=$db->close();}catch(\Throwable){$closed=false;}if(!$closed){$db->ready=false;}return ['outcome'=>$closed?'closed_owned':'close_unconfirmed'];}
    }
    }
    final class FlowAdapter {
        public function map_to_pipeline_state(string $code): ?string { return in_array($code,['8000','8500','500','11','2067'],true)?'delivered':(in_array($code,['returned','5008'],true)?'returned':null); }
        public function can_transition($from,$to,$type):bool{return $from!=='returned';}
    }
    // flow_real_pipeline＝載入真的核心物流歷程；預設是替身。
    if(empty($GLOBALS['flow_real_pipeline'])) {
    final class YSShippingPipelineService {
        private static array $published=[];
        public static function publish_advance_hook(array $event):bool{$GLOBALS['pn_pipeline_hooks'][]=$event;return true;}
        /** 同真核心（3.0.2 起）：同一個事件代號已經寫在物流歷程裡的，不再推進，只發布一次。 */
        private static function recorded(int $id,string $to,string $reason,array $extra):?array{
            $detail=json_decode((string)($GLOBALS['wpdb']->orders[$id]['shipping_status_detail']??''),true);
            foreach(array_reverse(is_array($detail['history']??null)?$detail['history']:[]) as $row){if(''!==($extra['event_id']??'')&&($row['extra']['event_id']??null)===($extra['event_id']??'')&&$row['to']===$to&&$row['reason']===$reason){return ['order_id'=>$id,'from'=>$row['from'],'to'=>$to,'reason'=>$reason,'extra'=>$row['extra'],'event_id'=>$extra['event_id']];}}
            return null;
        }
        public static function recover_pending_hook(...$args):void{}
        public static function get_adapter($provider): FlowAdapter { return new FlowAdapter(); }
        public static function get_current_state($order): string { return (string)$order->shipping_status; }
        public static function get_method_type($order): string{return 'cvs';}
        public static function advance($id,$to,$reason,$extra=[]):array{$event=self::recorded($id,$to,$reason,$extra);if($event!==null){$once=spl_object_id($GLOBALS['wpdb']).':'.$event['event_id'];$first=!isset(self::$published[$once]);self::$published[$once]=true;if($first){self::publish_advance_hook($event);}return ['success'=>true,'from'=>$event['from'],'to'=>$to,'hook_published'=>$first];}
            $db=$GLOBALS['wpdb'];$from=$db->orders[$id]['shipping_status'];$db->orders[$id]['shipping_status']=$to;return ['success'=>true,'persisted'=>true,'from'=>$from,'to'=>$to];}
    }
    }
}
namespace YangSheep\Ecommerce\Models {
    if(empty($GLOBALS['flow_real_model'])) {
    final class YSOrder {
        public const TRANSITION_WON='won',TRANSITION_LOST='lost',TRANSITION_ERROR='error';
        public static function forget($id): void {}
        public static function find($id) { $x=$GLOBALS['wpdb']->orders[$id]??null; return $x?(object)$x:null; }
        public static function table(): string { return 'wp_ys_ec_orders'; }
        public static function paid_at_now($order,$now=null): string { return $now??'2026-12-11 16:00:00'; }
        public static function transition_with_detail_fenced_exact($id,$from,$to,$before,$after,$columns,$total,$expected,$db,$fence,$hooks): string {
            $db->transition_calls[]=func_get_args();
            if ($hooks || !$db->transaction || !$db->custody_ok) { throw new \RuntimeException('unfenced/premature hook transition'); }
            if ($db->transition_fail) { return self::TRANSITION_ERROR; }
            if ($db->transition_lose) { return self::TRANSITION_LOST; }
            $x=$db->orders[$id]??null;
            if(!$x || $x['status']!==$from || $x['payment_detail']!==$before || ($total!==null && $x['total']!==$total)){return self::TRANSITION_LOST;}
            foreach($expected as $k=>$v){if(!array_key_exists($k,$x)||$x[$k]!==$v){return self::TRANSITION_LOST;}}
            if(!$db->silent_noop){$db->orders[$id]=array_merge($x,['status'=>$to,'payment_detail'=>$after],$columns);if($from!==$to){++$db->status_events;}}
            return self::TRANSITION_WON;
        }
        public static function complete_shipping_delivery_fenced_exact($id,$from,$financial,$new_paid_at,$db,$fence): string {
            return self::transition_with_detail_fenced_exact($id,$from,'completed',$financial['payment_detail'],$financial['payment_detail'],null===$new_paid_at?[]:['paid_at'=>$new_paid_at],$financial['total'],$financial,$db,$fence,false);
        }
        public static function fire_post_commit_status_hooks($id,$from,$to,$order=null): void {
            if($GLOBALS['wpdb']->transaction){throw new \RuntimeException('hook before commit');}
            $GLOBALS['flow_hooks'][]=[$id,$from,$to];
            if(is_callable($GLOBALS['flow_on_status_hook']??null)){($GLOBALS['flow_on_status_hook'])();}
        }
    }
    }
}
namespace YangSheep\Ecommerce\Admin {
    final class YSOrderAdmin {
        public static function log_order_event_once_fenced_exact($id,$action,$key,$data,$db,$fence):bool{if(!$db->transaction){throw new \RuntimeException('note outside owned transaction');}if($db->note_fail){return false;}foreach($db->logs as$x){if($x['order_id']===$id&&$x['action']===$action&&$x['idempotency_key']===$key){return true;}}$db->logs[]=['order_id'=>$id,'action'=>$action,'idempotency_key'=>$key,'meta'=>json_encode($data['meta']??[]),'message'=>$data['message']??''];if(is_callable($GLOBALS['flow_on_fenced_note']??null)){($GLOBALS['flow_on_fenced_note'])($db,$id,$action);}return true;}
        public static function log_order_event_once($id,$action,$key,$data): bool {
            $db=$GLOBALS['wpdb'];foreach($db->logs as $x){if($x['order_id']===$id&&$x['action']===$action&&$x['idempotency_key']===$key){return true;}}
            $db->logs[]=['order_id'=>$id,'action'=>$action,'idempotency_key'=>$key,'meta'=>json_encode($data['meta']??[]),'message'=>$data['message']??''];return true;
        }
    }
}

namespace YangSheep\Ecommerce\Services\Order {
    /** Recording persistence seam executes the fresh guard on every CAS retry. It authors no event JSON. */
    final class YSOrderStatusEventStore {
        public const OUTCOME_ENQUEUED='enqueued',OUTCOME_IDEMPOTENT='idempotent';
        public static array $calls=[];public static $race=null;
        private $db;private function __construct($db){$this->db=$db;}
        public static function for_checkout_wpdb($db,$fence):self{return new self($db);}
        public static function for_wpdb($db):self{return new self($db);}
        public function webhook_v3_sources_ready():bool{return false;}
        public function atomic_append_status($id,$from,$to,$source,$context=[],$mutation=[],$plan=[],$participation=[],$fingerprint=null,$guard=null,$detail_write=null,...$extra):array{
            $db=$this->db;self::$calls[]=['id'=>$id,'from'=>$from,'to'=>$to,'source'=>$source,'mutation'=>$mutation,'plan'=>$plan,'detail_write'=>$detail_write,'guard_calls'=>0];$index=array_key_last(self::$calls);
            if($detail_write!==null){throw new \RuntimeException('shipping bridge must preserve raw detail without detail_write');}
            if(is_callable(self::$race)){(self::$race)($db);self::$race=null;}
            if($guard===null){
                if($db->orders[$id]['status']!==$from){return ['outcome'=>'error','reason'=>'status_changed'];}
                $db->orders[$id]=array_merge($db->orders[$id],['status'=>$to],$mutation);++$db->status_events;return ['outcome'=>'enqueued'];
            }
            ++self::$calls[$index]['guard_calls'];
            if(true!==$guard($db->orders[$id])){return ['outcome'=>'error','reason'=>'guard_refused'];}
            // Simulate queue contention and require a second fresh pre-write check.
            ++self::$calls[$index]['guard_calls'];
            if(true!==$guard($db->orders[$id])||$db->transition_fail){return ['outcome'=>'error','reason'=>'guard_refused'];}
            if(!$db->silent_noop){$db->orders[$id]=array_merge($db->orders[$id],['status'=>$to],$mutation);++$db->status_events;}
            return ['outcome'=>'enqueued'];
        }
    }
}
namespace {
    function apply_filters($name,$value,...$args){
        if($name==='ys_ec_shipping_carrier_adapter'&&!empty($GLOBALS['flow_real_pipeline'])&&($args[0]??'')==='paynow'){
            if(!empty($GLOBALS['flow_adapter_fault'])){throw new \RuntimeException('synthetic adapter filter failure');}
            return new \YangSheep\YSCartPaynow\Services\Shipping\Adapters\YSPaynowAdapter();
        }
        return $name==='ys_ec_shipping_requester'?$GLOBALS['flow_requester']:$value;
    }
    function wp_timezone(){return new \DateTimeZone('Asia/Taipei');}
    function get_option($name,$default=false){return $default;}
    final class FlowMethod {public function __construct(private string $provider){}public function get_provider():string{return $this->provider;}public function get_id():string{return 'method_'.$this->provider;}public function get_type():string{return 'cvs';}}
    final class FlowRequester {public int $calls=0;public function query_status($trade,array $ctx=[]):array{++$this->calls;return ['success'=>true,'data'=>['ShipStatus'=>$GLOBALS['flow_code'],'ShipStatusMsg'=>'query verified']];}}
}
namespace YangSheep\Ecommerce\Core\Provider {final class YSProviderLifecycleState {public static function is_method_enabled(...$a):bool{return true;}}}
namespace YangSheep\Ecommerce\Shipping {final class YSShippingRegistry {public static function get_operable($id){return new \FlowMethod($GLOBALS['flow_provider']);}public static function get($id){return new \FlowMethod($GLOBALS['flow_provider']);}}}
namespace {
    $gate_source_root='';foreach($argv as$arg){if(str_starts_with($arg,'--core-root=')){$gate_source_root=substr($arg,12);}}if($gate_source_root===''||!is_file($gate_source_root.'/src/Services/Shipping/YSShippingDeliveryCompletion.php')){throw new \RuntimeException('HARNESS core-root required');}
    spl_autoload_register(static function($class)use($gate_source_root):void{$prefix='YangSheep\\Ecommerce\\';if(str_starts_with($class,$prefix)){$p=$gate_source_root.'/src/'.str_replace('\\','/',substr($class,strlen($prefix))).'.php';if(is_file($p)){require_once$p;}}});
    function gate_seed(string $provider='paynow',?string $paid=null):FlowDb{
        $db=new FlowDb();$GLOBALS['wpdb']=$db;$GLOBALS['flow_provider']=$provider;$GLOBALS['flow_code']=$provider==='paynow'?'8000':'11';$GLOBALS['flow_requester']=new FlowRequester();$GLOBALS['flow_hooks']=[];$GLOBALS['flow_logs']=[];
        $db->orders[7]=['id'=>7,'status'=>'processing','shipping_status'=>'delivered','shipping_status_detail'=>'{"pipeline":"delivered","history":[]}','shipping_method_id'=>'method_'.$provider,'shipping_provider'=>$provider,'payment_detail'=>null,'paid_at'=>$paid,'gateway_id'=>null,'payment_method'=>'ys_ec_cod','gateway_trade_no'=>'KEEP-TRADE','refunded_amount'=>'0.00','total'=>'360.00','currency'=>'TWD','fulfillment_snapshot'=>null];
        $db->labels[17]=['id'=>17,'order_id'=>7,'provider'=>$provider,'shipping_method'=>'method_'.$provider,'logistics_subtype'=>'TYPE','merchant_trade_no'=>'M-7','provider_trade_no'=>'P-7','status'=>'delivered','status_detail'=>json_encode(['ShipStatus'=>$GLOBALS['flow_code']]),'status_code'=>$GLOBALS['flow_code'],'is_cancelled'=>0,'created_at'=>'2026-12-10 01:00:00'];
        \YangSheep\Ecommerce\Models\YSOrder::forget(7);\YangSheep\Ecommerce\Services\Order\YSOrderStatusEventStore::$calls=[];return$db;
    }
    $gate_pass=0;$gate_fail=0;
    function gate_check(string $name,bool $ok):void{if($ok){++$GLOBALS['gate_pass'];echo "PASS $name\n";}else{++$GLOBALS['gate_fail'];echo "FAIL $name\n";}}
    function gate_summary():never{echo 'SUMMARY passed='.$GLOBALS['gate_pass'].' failed='.$GLOBALS['gate_fail'].' true_gate=true true_completion=true true_model=true outbox_recording_seam=true finite_db_fence=true native_db=NOT_RUN child_php=0'."\n";exit($GLOBALS['gate_fail']?1:0);}
}

namespace {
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
namespace YangSheep\Ecommerce\Services\Database {
    final class YSMysqliNativeSqlDriver { public static function from_handle($handle) { return $handle; } }
    final class YSNativeTransactionTransport {
        public static array $seed=[]; public static ?self $last=null; public static string $fault=''; public static $on_lookup=null,$before_label_cas=null;
        public object $source_db; public array $order,$labels,$logs,$snapshot; public array $reads=[],$writes=[],$lookup_ids=[]; public bool $committed=false,$rolled=false;
        public int $rollback_calls=0;
        public static function admit($driver,$nonce) { $t=new self(); $t->source_db=self::$seed['db']; $t->order=self::$seed['order']; $t->labels=self::$seed['labels']; $t->logs=self::$seed['logs']??[]; $t->snapshot=[$t->order,$t->labels,$t->logs]; return self::$last=$t; }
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
                if (self::$fault==='order_cas'||$args[4]!==7||$args[5]!==$this->order['shipping_status']||$args[6]!==$this->order['shipping_status_detail']||$args[7]!==$this->order['shipping_method_id']||$args[8]!==$this->order['shipping_provider']) { return $this->result(false); }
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
            if (str_contains($sql,'paynow_receipt_insert')) { $this->logs[$args[6]]=['id'=>'1','order_id'=>$args[0],'action'=>$args[1],'idempotency_key'=>$args[6],'meta'=>self::$fault==='receipt'?'{}':$args[5]]; return $this->result(true,[],1); }
            \PaymentNoHarness::reject('unmodelled native write');
        }
        public function commit() { if (self::$fault==='commit') { return $this->result(false); } $this->source_db->orders[7]=$this->order; $this->source_db->labels=$this->labels; $this->source_db->logs=array_values($this->logs); $this->committed=true; return $this->result(); }
        public function rollback() { ++$this->rollback_calls; if (self::$fault==='rollback') { return $this->result(false); } [$this->order,$this->labels,$this->logs]=$this->snapshot; $this->rolled=true; return $this->result(); }
    }
}
namespace {
    function __($value,$domain=''){return $value;}
    function sanitize_text_field($value){return trim(strip_tags((string)$value));}
    final class WP_REST_Request {
        public function __construct(public array $fields){}
        public function get_query_params(){return ['token'=>'synthetic-token'];}
        public function get_body_params(){return $this->fields;}
        public function get_json_params(){return null;}
        public function get_body(){return '';}
    }
    final class WP_REST_Response {public function __construct(public mixed $data,public int $status=200,public array $headers=[]){} }
}
namespace YangSheep\YSCartPaynow {
    final class Plugin {public static function is_callback_processing_enabled():bool{return true;} public static function check_failed_callback_verification(string $context):?\WP_Error{return null;} }
}
namespace YangSheep\YSCartPaynow\Shipping\Paynow {
    final class YSPaynowCredentials {public static function status_token():string{return 'synthetic-token';} }
}
