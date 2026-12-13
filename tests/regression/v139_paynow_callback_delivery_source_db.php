<?php
/** Offline PayNow status callback contract; no database or network. */
namespace {
    define('ABSPATH', __DIR__ . '/');
    define('YS_ECOMMERCE_TABLE_PREFIX', 'ys_ec_');
    function __($s, $domain = '') { return $s; }
    function sanitize_text_field($s) { return trim(strip_tags((string)$s)); }
    function wp_json_encode($v, $flags = 0) { return json_encode($v, $flags); }
    function current_time($type) { return '2026-12-07 10:00:00'; }
    class WP_REST_Request {
        public function __construct(public array $fields = [], public mixed $token = 'synthetic-token', public string $body = '') {}
        public function get_param($key) { return $key === 'token' ? $this->token : ($this->fields[$key] ?? null); }
        public function get_query_params() { return ['token' => $this->token]; }
        public function get_body_params() { return $this->fields; }
        public function get_json_params() { return $this->fields; }
        public function get_body() { return $this->body; }
    }
    /** WordPress fills neither body nor JSON params for text/plain or untyped posts; only the raw body is available. */
    class RawBodyRequest extends WP_REST_Request {
        public function get_body_params() { return []; }
        public function get_json_params() { return null; }
    }
    class WP_REST_Response {
        public function __construct(public mixed $data, public int $status = 200, public array $headers = []) {}
        public function get_status() { return $this->status; }
        public function get_data() { return $this->data; }
    }
}
namespace YangSheep\YSCartPaynow {
    // Legacy-core seam; v137 exercises the actual Plugin and limiter dispatch.
    class Plugin { public static bool $enabled = true; public static function is_callback_processing_enabled(): bool { return self::$enabled; } public static function check_failed_callback_verification(string $context): ?\WP_Error { return null; } }
}
namespace YangSheep\YSCartPaynow\Shipping\Paynow {
    class YSPaynowCredentials { public static function status_token(): string { return 'synthetic-token'; } }
}
namespace YangSheep\Ecommerce\Utils {
    class YSLogger { public static array $entries = []; public static function __callStatic($n, $a) { self::$entries[] = [$n, $a]; } }
}
namespace YangSheep\Ecommerce\Models {
    class YSOrder { public static function forget($id): void {} public static function transition_status(...$a):string{return 'unexpected';} public static function find($id){$o=\YangSheep\Ecommerce\Services\Database\YSNativeTransactionTransport::$last->order;return(object)array_merge($o,['status'=>'processing','paid_at'=>'2026-12-10 01:00:00','payment_method'=>'card','gateway_id'=>'card','fulfillment_snapshot'=>null]);} }
}
namespace YangSheep\Ecommerce\Enums {
    class YSShippingPipelineState {
        const ORDER_PLACED='order_placed', PREPARING='preparing', IN_TRANSIT='in_transit', ARRIVED_AT_STORE='arrived_at_store', DELIVERED='delivered', RETURNED='returned', FAILED='failed';
        public static function all_states(): array { return ['order_placed','preparing','in_transit','arrived_at_store','delivered','returned','failed']; }
        public static function is_terminal($s): bool { return in_array($s, ['delivered','returned','failed'], true); }
        public static function get_state_index($s, $type): int { return (int)array_search($s, self::all_states(), true); }
    }
}
namespace YangSheep\Ecommerce\Services\Shipping {
    class YSCarrierAdapter {
        public function can_transition(string $from, string $to, string $type): bool { return !in_array($from,['delivered','returned','failed'],true) && (in_array($to,['delivered','returned','failed'],true) || array_search($to, \YangSheep\Ecommerce\Enums\YSShippingPipelineState::all_states(),true)>array_search($from,\YangSheep\Ecommerce\Enums\YSShippingPipelineState::all_states(),true)); }
    }
    class YSShippingPipelineService { public static array $hooks=[]; public static $on_hook=null; public static function publish_advance_hook(array $event): bool { self::$hooks[]=$event;if(is_callable(self::$on_hook)){(self::$on_hook)();}return true; } public static function recover_pending_hook(...$args):void{if(is_callable(self::$on_hook)){(self::$on_hook)();}} }
}
namespace YangSheep\Ecommerce\Services\Database {
    class YSMysqliNativeSqlDriver { public static function from_handle($h) { return $h; } }
    class YSNativeTransactionTransport {
        public static ?self $last=null;
        public static array $seed=[];
        public static string $fail='';
        public array $order; public array $label; public array $lookup; public array $logs=[]; public array $writes=[]; public bool $committed=false; public bool $rolled=false; public array $snapshot=[];
        // 核心的建單紀錄表（shipping_label_attempts）：attempts 是表內的列，attempts_table=false 表示舊核心沒有這張表；attempt_reads 記下讀了什麼。
        public array $attempts=[]; public bool $attempts_table=true; public array $attempt_reads=[];
        public static function admit($driver, $nonce) { $t=new self(); $t->order=self::$seed['order']; $t->label=self::$seed['label']; $t->lookup=self::$seed['lookup']??$t->label; $t->logs=self::$seed['logs']??[]; $t->attempts=self::$seed['attempts']??[]; $t->attempts_table=self::$seed['attempts_table']??true; $t->snapshot=[$t->order,$t->label,$t->logs]; return self::$last=$t; }
        private function result(bool $ok=true,array $rows=[],int $affected=0) { return (object)['success'=>$ok,'rows'=>$rows,'affected_rows'=>$affected]; }
        public function begin() { return $this->result(self::$fail!=='begin'); }
        public function is_poisoned() { return false; }
        public function prepared_read($sql,$types,$args) {
            if (str_contains($sql,'paynow_schema')) return $this->result(true,array_map(fn($t)=>['TABLE_NAME'=>$t,'ENGINE'=>self::$fail==='engine'?'MyISAM':'InnoDB'],$args));
            if (str_contains($sql,'paynow_unique')) return $this->result(true,self::$fail==='unique'?[]:[['NON_UNIQUE'=>'0','columns_list'=>'order_id,action,idempotency_key']]);
            if (str_contains($sql,'paynow_label_lookup')) return $this->result(true,($args[0]===$this->lookup['merchant_trade_no']&&$args[1]===$this->lookup['provider_trade_no'])?[$this->lookup]:[]);
            if (str_contains($sql,'paynow_order_lock') || str_contains($sql,'paynow_order_read')) return $this->result(true,[$this->order]);
            if (str_contains($sql,'paynow_label_lock') || str_contains($sql,'paynow_label_read')) return $this->result(true,[$this->label]);
            if (str_contains($sql,'paynow_receipt_read')) { $key=$args[2]; return $this->result(true,isset($this->logs[$key])?[$this->logs[$key]]:[]); }
            if (str_contains($sql,'paynow_attempts_schema')) { $this->attempt_reads[]=['schema',$args]; if(self::$fail==='attempts_schema') return $this->result(false); return $this->result(true,$this->attempts_table?[['TABLE_NAME'=>$args[0]]]:[]); }
            if (str_contains($sql,'paynow_released_attempt')) {
                // 唯讀、編號逐位元組相等；沒有這張表時讀取失敗。provider 條件、排序、筆數照 SQL 實際寫的套用。
                $this->attempt_reads[]=['attempt',$args];
                if (self::$fail==='attempts' || !$this->attempts_table || !str_contains($sql,'CAST(merchant_trade_no AS BINARY) = CAST(? AS BINARY)') || str_contains($sql,'FOR UPDATE')) return $this->result(false);
                $rows=array_values(array_filter($this->attempts,fn($a)=>$a['merchant_trade_no']===$args[0] && (!str_contains($sql,"provider = 'paynow'") || $a['provider']==='paynow')));
                if (str_contains($sql,'ORDER BY id DESC')) usort($rows,fn($a,$b)=>(int)$b['id']<=>(int)$a['id']);
                return $this->result(true,str_contains($sql,'LIMIT 1')?array_slice($rows,0,1):$rows);
            }
            throw new \RuntimeException('Unknown read marker: '.$sql);
        }
        public function prepared_write($sql,$types,$args,$expected=null) {
            $this->writes[]=$sql;
            if (self::$fail==='write') return $this->result(false);
            if (str_contains($sql,'paynow_order_cas')) {
                if (!str_contains($sql,'CAST(`shipping_status` AS BINARY) <=> CAST(? AS BINARY)') || !str_contains($sql,'CAST(`shipping_status_detail` AS BINARY) <=> CAST(? AS BINARY)') || !str_contains($sql,'NOT EXISTS')) return $this->result(false);
                if (self::$fail==='cas') return $this->result(false);
                [$status,$detail,$updated,$tracking]=$args;
                if ($args[5]!==$this->order['shipping_status'] || $args[6]!==$this->order['shipping_status_detail']) return $this->result(false);
                $this->order['shipping_status']=$status; $this->order['shipping_status_detail']=$detail; $this->order['tracking_number']=$tracking;
                return $this->result(true,[],1);
            }
            if (str_contains($sql,'paynow_label_cas')) { [$status,$code,$detail,$tracking]=$args; $this->label['status']=$status; $this->label['status_code']=$code; $this->label['status_detail']=$detail; $this->label['tracking_number']=$tracking; return $this->result(true,[],1); }
            if (str_contains($sql,'paynow_receipt_insert')) { [$id,$action,$from,$to,$message,$meta,$key]=$args; $this->logs[$key]=['id'=>'1','meta'=>$meta]; if(self::$fail==='readback') $this->logs[$key]['meta']='{}'; return $this->result(true,[],1); }
            throw new \RuntimeException('Unknown write marker: '.$sql);
        }
        public function commit() { if(self::$fail==='commit') return $this->result(false); $this->committed=true; return $this->result(); }
        public function rollback() { if(self::$fail==='rollback') return $this->result(false); [$this->order,$this->label,$this->logs]=$this->snapshot; $this->rolled=true; return $this->result(); }
    }
}
namespace YangSheep\Ecommerce\Admin {class YSOrderAdmin{public static function log_order_event_once(...$a):bool{return false;}}}
namespace YangSheep\Ecommerce\Services\Shipping {
    final class YSShippingDeliveryCompletion{public static array $calls=[];public static function capture_source_scope(?object$db):?array{return$db?['db'=>$db,'prefix'=>$db->prefix,'dbname'=>$db->dbname,'handle'=>$db->dbh]:null;}public static function observe_callback(int $order_id,int $label_id,array $binding,string $code,array $receipt,?object $verified_db=null,?array $source_scope=null):array{self::$calls[]=func_get_args();return ['success'=>true];}}
}
namespace {
    define('ARRAY_A','ARRAY_A');
    final class CallbackBridgeDb{
        public string $prefix='wp_';public string $dbname='offline';public object $dbh;public string $last_error='';public array $reads=[];
        public function __construct(){$this->dbh=(object)[];}
        public function prepare($sql,...$args){return json_encode([$sql,$args]);}
        public function get_results($query,$format=null){[$sql,$args]=json_decode($query,true);$this->reads[]=$sql;$tx=\YangSheep\Ecommerce\Services\Database\YSNativeTransactionTransport::$last;if(str_contains($sql,'order_logs')){return isset($tx->logs[$args[2]])?[$tx->logs[$args[2]]]:[];}if(str_contains($sql,'shipping_labels')){return[$tx->label];}throw new \RuntimeException('unexpected callback bridge read');}
    }
    $root=dirname(__DIR__,2);foreach($argv as$arg){if(str_starts_with($arg,'--source-root=')){$root=substr($arg,14);}}
    require $root.'/src/Services/Shipping/Adapters/YSPaynowAdapter.php';require $root.'/src/Shipping/Paynow/YSPaynowStatusCallback.php';require $root.'/src/Shipping/Paynow/YSPaynowPickupCompletion.php';
    $callback=\YangSheep\YSCartPaynow\Shipping\Paynow\YSPaynowStatusCallback::class;$consumer=\YangSheep\YSCartPaynow\Shipping\Paynow\YSPaynowPickupCompletion::class;$tx=\YangSheep\Ecommerce\Services\Database\YSNativeTransactionTransport::class;$service=\YangSheep\Ecommerce\Services\Shipping\YSShippingDeliveryCompletion::class;$pipeline=\YangSheep\Ecommerce\Services\Shipping\YSShippingPipelineService::class;
    $pass=0;$fail=0;$check=static function($n,$ok)use(&$pass,&$fail){$ok?++$pass:++$fail;echo($ok?'PASS ':'FAIL ').$n."\n";};
    $seed=static function()use($tx,$service,$pipeline){$db=new CallbackBridgeDb();$GLOBALS['wpdb']=$db;$tx::$seed=['order'=>['id'=>'41','shipping_provider'=>'paynow','shipping_method_id'=>'ys_ec_paynow_ship_711','shipping_status'=>'preparing','shipping_status_detail'=>'{}','tracking_number'=>'L001'],'label'=>['id'=>'7','order_id'=>'41','provider'=>'paynow','shipping_method'=>'ys_ec_paynow_ship_711','logistics_subtype'=>'711','merchant_trade_no'=>'ORDER41','provider_trade_no'=>'L001','status'=>'label_created','status_code'=>'','status_detail'=>'','tracking_number'=>'L001','is_cancelled'=>'0']];$tx::$fail='';$service::$calls=[];$pipeline::$hooks=[];$pipeline::$on_hook=null;return$db;};
    $request=static fn()=>new WP_REST_Request(['orderno'=>'ORDER41','LogisticNumber'=>'L001','PayNowLogisticCode'=>'8000','Detail_Status_Description'=>'picked up','paymentno'=>'P001','StoreDate'=>'','StoreTime'=>'']);
    $db=$seed();$response=$callback::handle($request());$check('actual callback commits projections before actual consumer bridge',$response->status===200&&$tx::$last->committed&&count($service::$calls)===1);$check('actual callback passes original DB through dedicated consumer',count($service::$calls)===1&&$service::$calls[0][5]===$db);
    $tx::$seed=['order'=>$tx::$last->order,'label'=>$tx::$last->label,'logs'=>$tx::$last->logs];$service::$calls=[];$response=$callback::handle($request());$check('actual exact replay resumes with original callback source DB',$response->status===200&&count($service::$calls)===1&&$service::$calls[0][5]===$db&&$tx::$last->writes===[]);
    $db=$seed();$tx::$seed['order']['shipping_status']='delivered';$response=$callback::handle($request());$check('actual same-state callback resumes without invented pipeline hook',$response->status===200&&count($service::$calls)===1&&count($pipeline::$hooks)===0);
    $db=$seed();$replacement=new CallbackBridgeDb();$pipeline::$on_hook=static function()use($replacement){$GLOBALS['wpdb']=$replacement;};$response=$callback::handle($request());$check('actual post-commit hook rebind cannot admit replacement DB',$response->status===200&&$tx::$last->committed&&count($service::$calls)===0&&$replacement->reads===[]);
    $db=$seed();$callback::handle($request());$tx::$seed=['order'=>$tx::$last->order,'label'=>$tx::$last->label,'logs'=>$tx::$last->logs];$service::$calls=[];$replacement=new CallbackBridgeDb();$pipeline::$on_hook=static function()use($replacement){$GLOBALS['wpdb']=$replacement;};$response=$callback::handle($request());$check('actual replay recovery hook rebind cannot admit replacement DB',$response->status===200&&count($service::$calls)===0&&$replacement->reads===[]&&$tx::$last->writes===[]);
    foreach(['prefix','dbname','dbh']as$drift){$db=$seed();$pipeline::$on_hook=static function()use($db,$drift){$db->$drift=$drift==='dbh'?(object)[]:'changed';};$response=$callback::handle($request());$check('actual hook same-object '.$drift.' drift stops dedicated bridge before SQL',$response->status===200&&$tx::$last->committed&&$service::$calls===[]&&$db->reads===[]);}
    $db=$seed();$tx::$fail='commit';$response=$callback::handle($request());$check('unconfirmed native-transport seam commit never reaches common service',$response->status===503&&$service::$calls===[]);
    echo "SUMMARY passed=$pass failed=$fail actual_callback=true actual_consumer=true common_service_stub=true native_db=NOT_RUN no_child_php=true\n";exit($fail?1:0);
}
