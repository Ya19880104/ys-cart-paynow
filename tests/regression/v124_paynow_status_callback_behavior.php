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
    class YSOrder { public static function forget($id): void {} }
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
    class YSShippingPipelineService { public static array $hooks=[]; public static function publish_advance_hook(array $event): bool { self::$hooks[]=$event; return true; } }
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
namespace {
    use YangSheep\YSCartPaynow\Shipping\Paynow\YSPaynowStatusCallback as Callback;
    use YangSheep\YSCartPaynow\Services\Shipping\Adapters\YSPaynowAdapter;
    use YangSheep\Ecommerce\Services\Database\YSNativeTransactionTransport as Tx;
    $root=$argv[1]??dirname(__DIR__,2); $pass=0; $fail=0;
    function check($ok,$name) { global $pass,$fail; $ok?$pass++:$fail++; echo ($ok?'PASS ':'FAIL ').$name."\n"; }
    require $root.'/src/Services/Shipping/Adapters/YSPaynowAdapter.php';
    $map=['0000'=>'preparing','100'=>'preparing','0101'=>'in_transit','0102'=>'in_transit','200'=>'in_transit','300'=>'in_transit','5202'=>'in_transit','4500'=>'in_transit','4060'=>'in_transit','5505'=>'in_transit','5500'=>'in_transit','5000'=>'arrived_at_store','400'=>'arrived_at_store','8000'=>'delivered','8500'=>'delivered','500'=>'delivered','0103'=>'returned','4031'=>'returned','4032'=>'returned','5001'=>'returned','600'=>'returned','700'=>'returned','900'=>'returned','8520'=>'returned'];
    foreach($map as $code=>$state) check((new YSPaynowAdapter())->map_to_pipeline_state((string)$code)===$state,'mapping '.$code);
    check((new YSPaynowAdapter())->map_to_pipeline_state('5201')===null,'unmapped return code remains unknown');
    $handler=$root.'/src/Shipping/Paynow/YSPaynowStatusCallback.php';
    check(is_file($handler),'status callback exists');
    if(is_file($handler)) {
        require $handler;
        function seed(): void { global $wpdb; $wpdb=(object)['prefix'=>'wp_','dbh'=>(object)[]]; Tx::$seed=['order'=>['id'=>'41','shipping_provider'=>'paynow','shipping_method_id'=>'ys_ec_paynow_ship_711','shipping_status'=>'preparing','shipping_status_detail'=>'{}','tracking_number'=>'L001'], 'label'=>['id'=>'7','order_id'=>'41','provider'=>'paynow','shipping_method'=>'ys_ec_paynow_ship_711','merchant_trade_no'=>'ORDER41','provider_trade_no'=>'L001','status'=>'label_created','status_code'=>'','status_detail'=>'','tracking_number'=>'L001','is_cancelled'=>'0']]; Tx::$fail=''; \YangSheep\YSCartPaynow\Plugin::$enabled=true; }
        function request($code='5202',$token='synthetic-token'): WP_REST_Request { return new WP_REST_Request(['orderno'=>'ORDER41','LogisticNumber'=>'L001','PayNowLogisticCode'=>$code,'Detail_Status_Description'=>'安全文字','paymentno'=>'P001','StoreDate'=>'20261207','StoreTime'=>'120000'],$token); }
        seed(); \YangSheep\YSCartPaynow\Plugin::$enabled=false; $r=Callback::handle(request('5202','wrong')); check($r->status===200 && $r->data==='OK' && Tx::$last===null,'disabled ignores token and does no DB');
        foreach([null,'','wrong',['x']] as $token) { seed(); $old=Tx::$last; $r=Callback::handle(request('5202',$token)); check($r->status===403 && Tx::$last===$old,'invalid token zero DB'); }
        seed(); $r=Callback::handle(request()); check($r->status===200 && Tx::$last->committed,'verified callback commits then ACK'); check(Tx::$last->order['shipping_status']==='in_transit','status advances'); check(count(Tx::$last->logs)===1,'one durable business receipt'); check(count(\YangSheep\Ecommerce\Services\Shipping\YSShippingPipelineService::$hooks)===1,'hook only after commit');
        Tx::$seed=['order'=>Tx::$last->order,'label'=>Tx::$last->label,'logs'=>Tx::$last->logs]; $r=Callback::handle(request()); check($r->status===200 && count(Tx::$last->writes)===0 && count(Tx::$last->logs)===1,'replay zero writes and one receipt');
        $applied=['order'=>Tx::$last->order,'label'=>Tx::$last->label,'logs'=>Tx::$last->logs]; Tx::$seed=$applied; Tx::$seed['label']['is_cancelled']='1'; $r=Callback::handle(request()); check($r->status===200 && count(Tx::$last->writes)===0,'already recorded callback ACK after label cancellation without reapplying');
        Tx::$seed=$applied; Tx::$seed['lookup']=$applied['label']; Tx::$seed['label']['id']='8'; Tx::$seed['label']['merchant_trade_no']='ORDER41-NEW'; Tx::$seed['label']['provider_trade_no']='L002'; $r=Callback::handle(request()); check($r->status===200 && count(Tx::$last->writes)===0,'already recorded callback ACK after label replacement without touching successor');
        foreach(['engine','unique','write','cas','readback','commit'] as $failure) { seed(); Tx::$fail=$failure; $hooks=count(\YangSheep\Ecommerce\Services\Shipping\YSShippingPipelineService::$hooks); $r=Callback::handle(request()); check($r->status===503 && count(\YangSheep\Ecommerce\Services\Shipping\YSShippingPipelineService::$hooks)===$hooks,'failure retry no hook '.$failure); if($failure!=='commit') check(Tx::$last->order['shipping_status']==='preparing','rollback preserves status '.$failure); }
        seed(); \YangSheep\Ecommerce\Utils\YSLogger::$entries=[]; $bad=request(); $bad->fields['LogisticNumber']='OTHER'; $r=Callback::handle($bad); check($r->status===403 && count(Tx::$last->writes)===0,'logistic binding mismatch zero writes');
        $unknown=array_values(array_filter(\YangSheep\Ecommerce\Utils\YSLogger::$entries,fn($e)=>($e[1][2]['outcome']??null)==='unknown_label'));
        check(1===count($unknown) && 'warning'===$unknown[0][0] && 'ORDER41'===($unknown[0][1][2]['order_no']??null) && 'OTHER'===($unknown[0][1][2]['logistic_number']??null),'1.1.20 callback with no matching label is logged with its order number and logistic number');
        // 1.1.20：物流重新建立＝放掉舊單。已取消或已被新物流單取代的舊單，回呼只記錄、回 OK，不改訂單、不改目前的物流單。
        seed(); \YangSheep\Ecommerce\Utils\YSLogger::$entries=[]; Tx::$seed['label']['is_cancelled']='1'; $r=Callback::handle(request()); check($r->status===200 && $r->data==='OK' && count(Tx::$last->writes)===0 && Tx::$last->order['shipping_status']==='preparing' && Tx::$last->logs===[],'cancelled label cannot receive state; callback ACKed and only logged');
        $released=array_values(array_filter(\YangSheep\Ecommerce\Utils\YSLogger::$entries,fn($e)=>($e[1][2]['outcome']??null)==='released_label'));
        check(1===count($released) && 'info'===$released[0][0] && 'paynow_shipping'===$released[0][1][0] && 41===($released[0][1][2]['order_id']??null) && 'ORDER41'===($released[0][1][2]['order_no']??null) && 'L001'===($released[0][1][2]['logistic_number']??null) && '5202'===($released[0][1][2]['paynow_logistic_code']??null),'cancelled label callback logged with order id, numbers and code');
        seed(); \YangSheep\Ecommerce\Utils\YSLogger::$entries=[]; Tx::$seed['lookup']=Tx::$seed['label']; Tx::$seed['label']=array_merge(Tx::$seed['label'],['id'=>'8','merchant_trade_no'=>'ORDER41-1','provider_trade_no'=>'L002','status'=>'label_created']); $before=Tx::$seed;
        $r=Callback::handle(request()); check($r->status===200 && count(Tx::$last->writes)===0 && Tx::$last->order===$before['order'] && Tx::$last->label===$before['label'] && Tx::$last->logs===[],'released old label callback (newer label exists) changes neither the order nor the new label');
        $released=array_values(array_filter(\YangSheep\Ecommerce\Utils\YSLogger::$entries,fn($e)=>($e[1][2]['outcome']??null)==='released_label'));
        check(1===count($released) && 'ORDER41'===($released[0][1][2]['order_no']??null) && 'ORDER41-1'===($released[0][1][2]['active_order_no']??null),'released old label callback logged with the current order number');
        // 1.1.20：核心「重新建立物流單」放掉的那次建單（結果未知→店家裁決沒有建立；或物流商明確拒絕）沒有物流單，只在建單紀錄表留一列
        // terminal_failed、label_id 空。PayNow 之後用那個舊編號送來的貨態只記錄、回 OK，不改訂單、不改新物流單、不寫訂單紀錄、不發 hook。
        $attempt=fn(array $o=[])=>array_merge(['id'=>'1','order_id'=>'41','provider'=>'paynow','shipping_method'=>'ys_ec_paynow_ship_711','merchant_trade_no'=>'ORDER41','state'=>'terminal_failed','label_id'=>null],$o);
        $successor=['id'=>'2','order_id'=>'41','provider'=>'paynow','shipping_method'=>'ys_ec_paynow_ship_711','merchant_trade_no'=>'ORDER41-1','state'=>'created','label_id'=>'8'];
        // 物流單表只有新單（ORDER41-1／L002）；回呼用舊編號 ORDER41，所以物流單 0 列。
        $released_seed=function(array $attempts) { seed(); Tx::$seed['label']=array_merge(Tx::$seed['label'],['id'=>'8','merchant_trade_no'=>'ORDER41-1','provider_trade_no'=>'L002']); Tx::$seed['attempts']=$attempts; \YangSheep\Ecommerce\Utils\YSLogger::$entries=[]; };
        $outcomes=fn(string $o)=>array_values(array_filter(\YangSheep\Ecommerce\Utils\YSLogger::$entries,fn($e)=>($e[1][2]['outcome']??null)===$o));
        $hooks_now=fn()=>count(\YangSheep\Ecommerce\Services\Shipping\YSShippingPipelineService::$hooks);
        $released_seed([$attempt(),$successor]); $before=Tx::$seed; $hooks=$hooks_now(); $r=Callback::handle(request());
        check($r->status===200 && $r->data==='OK' && count(Tx::$last->writes)===0 && Tx::$last->order===$before['order'] && Tx::$last->label===$before['label'] && Tx::$last->logs===[] && $hooks_now()===$hooks && Tx::$last->rolled && !Tx::$last->committed,'released attempt (terminal_failed, no label): callback ACKed; order, new label and order notes untouched, no hook');
        $rel=$outcomes('released_attempt');
        check(1===count($rel) && 'info'===$rel[0][0] && 'paynow_shipping'===$rel[0][1][0] && 41===($rel[0][1][2]['order_id']??null) && 'ORDER41'===($rel[0][1][2]['order_no']??null) && 'L001'===($rel[0][1][2]['logistic_number']??null) && '5202'===($rel[0][1][2]['paynow_logistic_code']??null) && []===$outcomes('unknown_label'),'released attempt callback logged as info released_attempt with the order id, numbers and code');
        check([['schema',['wp_ys_ec_shipping_label_attempts']],['attempt',['ORDER41']]]===Tx::$last->attempt_reads,'released attempt is read from the prefixed attempts table by the callback order number');
        $released_seed([$attempt(),$successor]); $q=request(); $q->fields['LogisticNumber']='L002'; $r=Callback::handle($q); check($r->status===200 && count(Tx::$last->writes)===0 && Tx::$last->label['status']==='label_created' && 1===count($outcomes('released_attempt')),'released order number carrying the new label number still only logged');
        $released_seed([$attempt(['label_id'=>'0']),$successor]); $r=Callback::handle(request()); check($r->status===200 && count(Tx::$last->writes)===0,'released attempt whose label_id is 0 counts as no label');
        foreach(['indeterminate','submitted','reserved','created'] as $state) { $released_seed([$attempt(['state'=>$state]),$successor]); $r=Callback::handle(request()); check($r->status===403 && count(Tx::$last->writes)===0 && 1===count($outcomes('unknown_label')) && []===$outcomes('released_attempt'),'attempt in state '.$state.' is not released: still 403 and logged as unknown label'); }
        $released_seed([$attempt(['label_id'=>'5']),$successor]); $r=Callback::handle(request()); check($r->status===403 && count(Tx::$last->writes)===0 && []===$outcomes('released_attempt'),'terminal_failed attempt that has a label id is not released: 403');
        $released_seed([$successor]); $r=Callback::handle(request()); check($r->status===403 && 1===count($outcomes('unknown_label')),'no attempt with that order number: 403');
        $released_seed([$attempt(['provider'=>'payuni']),$successor]); $r=Callback::handle(request()); check($r->status===403 && []===$outcomes('released_attempt'),'attempt of another provider is not read: 403');
        $released_seed([$attempt(['shipping_method'=>'ys_ec_payuni_ship_711']),$successor]); $r=Callback::handle(request()); check($r->status===403 && []===$outcomes('released_attempt'),'attempt whose shipping method is not a PayNow method: 403');
        $released_seed([$attempt(),$attempt(['id'=>'3','state'=>'indeterminate'])]); $r=Callback::handle(request()); check($r->status===403,'the latest attempt with the order number decides: a newer unresolved attempt keeps 403');
        $released_seed([$attempt(['state'=>'indeterminate']),$attempt(['id'=>'3'])]); $r=Callback::handle(request()); check($r->status===200 && count(Tx::$last->writes)===0,'the latest attempt with the order number decides: newer released attempt ACKed');
        $released_seed([$attempt(),$successor]); $q=request(); $q->fields['orderno']='order41'; $r=Callback::handle($q); check($r->status===403,'order number compared exactly (case differs): 403');
        foreach(['attempts','attempts_schema'] as $failure) { $released_seed([$attempt(),$successor]); Tx::$fail=$failure; $hooks=$hooks_now(); $r=Callback::handle(request()); check($r->status===503 && count(Tx::$last->writes)===0 && $hooks_now()===$hooks && []===$outcomes('released_attempt'),'attempts read failure ('.$failure.') never ACKs: 503 so PayNow retries'); }
        $released_seed([$attempt(),$successor]); Tx::$seed['attempts_table']=false; $r=Callback::handle(request()); check($r->status===403 && 1===count($outcomes('unknown_label')) && [['schema',['wp_ys_ec_shipping_label_attempts']]]===Tx::$last->attempt_reads,'older core without the attempts table: 403 as before, attempts never queried');
        $released_seed([$attempt(),$successor]); Tx::$fail='rollback'; $r=Callback::handle(request()); check($r->status===403 && []===$outcomes('released_attempt'),'released attempt but rollback not confirmed: 403, nothing logged');
        seed(); $r=Callback::handle(request()); check($r->status===200 && Tx::$last->committed && []===Tx::$last->attempt_reads,'callback that matches its label never reads the attempts table');
        seed(); Tx::$seed['order']['shipping_method_id']='ys_ec_paynow_ship_family'; $r=Callback::handle(request()); check($r->status===403 && count(Tx::$last->writes)===0,'active label whose order changed method is still refused');
        seed(); Tx::$seed['order']['shipping_status']='delivered'; $r=Callback::handle(request()); check($r->status===200 && Tx::$last->order['shipping_status']==='delivered' && count(Tx::$last->logs)===1,'out of order callback logged without regression');
        seed(); $r=Callback::handle(request('5201')); check($r->status===200 && Tx::$last->order['shipping_status']==='preparing' && count(Tx::$last->logs)===1,'unknown code recorded without invented transition');
        $raw_fields=['orderno'=>'ORDER41','LogisticNumber'=>'L001','PayNowLogisticCode'=>'5202','Detail_Status_Description'=>'安全文字','paymentno'=>'P001','StoreDate'=>'20261207','StoreTime'=>'120000'];
        seed(); $r=Callback::handle(new RawBodyRequest([],'synthetic-token',http_build_query($raw_fields))); check($r->status===200 && Tx::$last->committed && Tx::$last->order['shipping_status']==='in_transit','text/plain or untyped form body parsed like reference');
        seed(); $r=Callback::handle(new RawBodyRequest([],'synthetic-token',json_encode($raw_fields,JSON_UNESCAPED_UNICODE))); check($r->status===200 && Tx::$last->committed && Tx::$last->order['shipping_status']==='in_transit','text/plain or untyped JSON body parsed before form decoding like reference');
        seed(); $old=Tx::$last; $r=Callback::handle(new RawBodyRequest([],'synthetic-token','"not-an-object"')); check($r->status===400 && Tx::$last===$old,'non-object raw body falls back to form decoding and still needs fields');
        seed(); $old=Tx::$last; $r=Callback::handle(new RawBodyRequest([],'synthetic-token','')); check($r->status===400 && Tx::$last===$old,'empty raw body rejected without DB');
        seed(); $old=Tx::$last; $r=Callback::handle(new RawBodyRequest([],'wrong',http_build_query($raw_fields))); check($r->status===403 && Tx::$last===$old,'raw body still needs the token');
        $all=json_encode(\YangSheep\Ecommerce\Utils\YSLogger::$entries); check(!str_contains($all,'synthetic-token') && !str_contains($all,'wrong'),'logs contain neither token nor callback URL');
    }
    echo "RESULT {$pass} PASS / {$fail} FAIL\n"; exit($fail?1:0);
}
