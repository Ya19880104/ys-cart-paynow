<?php
/** Real callback/consumer; SQL-aware finite transport/storage. No native DB/network/child PHP. */
declare(strict_types=1);
namespace {
    define('ABSPATH', __DIR__ . '/'); define('YS_ECOMMERCE_TABLE_PREFIX', 'ys_ec_'); define('ARRAY_A', 'ARRAY_A');
    function __($text, $domain = '') { return $text; }
    function sanitize_text_field($text) { return trim(strip_tags((string) $text)); }
    function wp_json_encode($value, $flags = 0, $depth = 512) { return json_encode($value, $flags, $depth); }
    function current_time($type) { return '2026-12-11 19:30:00'; }
    final class WP_REST_Request {
        public function __construct(private array $fields) {}
        public function get_query_params() { return ['token' => 'synthetic-token']; }
        public function get_body_params() { return $this->fields; }
        public function get_json_params() { return $this->fields; }
        public function get_body() { return ''; }
    }
    final class WP_REST_Response {
        public function __construct(public mixed $data, public int $status = 200, public array $headers = []) {}
    }
    final class Low2Storage {
        public static function active(array $row, int $order_id): bool { return (int) $row['order_id'] === $order_id && (int) $row['is_cancelled'] === 0 && $row['status'] !== 'cancelled'; }
        public static function newer(array $left, array $right): bool {
            if ($left['created_at'] !== null && $right['created_at'] === null) { return true; }
            if ($left['created_at'] === null && $right['created_at'] !== null) { return false; }
            $date = strcmp((string) $left['created_at'], (string) $right['created_at']);
            return $date > 0 || ($date === 0 && (int) $left['id'] > (int) $right['id']);
        }
        public static function select(array $rows, int $order_id, string $sql): array {
            $rows = array_values(array_filter($rows, static fn($row) => self::active($row, $order_id)));
            if (str_contains($sql, 'ORDER BY created_at DESC, id DESC')) {
                usort($rows, static fn($a, $b) => self::newer($a, $b) ? -1 : (self::newer($b, $a) ? 1 : 0));
            } elseif (str_contains($sql, 'ORDER BY id DESC')) {
                usort($rows, static fn($a, $b) => (int) $b['id'] <=> (int) $a['id']);
            } else { throw new \RuntimeException('unmodelled label selection'); }
            return array_slice($rows, 0, 1);
        }
    }
}
namespace YangSheep\YSCartPaynow {
    final class Plugin { public static function is_callback_processing_enabled(): bool { return true; } public static function check_failed_callback_verification(string $context): ?\WP_Error { return null; } }
}
namespace YangSheep\YSCartPaynow\Shipping\Paynow {
    final class YSPaynowCredentials { public static function status_token(): string { return 'synthetic-token'; } }
}
namespace YangSheep\Ecommerce\Utils { final class YSLogger { public static function __callStatic($name, $args): void {} } }
namespace YangSheep\Ecommerce\Enums {
    final class YSShippingPipelineState {
        public const ORDER_PLACED='order_placed', PREPARING='preparing', IN_TRANSIT='in_transit', ARRIVED_AT_STORE='arrived_at_store', DELIVERED='delivered', RETURNED='returned', FAILED='failed';
        public static function all_states(): array { return ['order_placed','preparing','in_transit','arrived_at_store','delivered','returned','failed']; }
    }
}
namespace YangSheep\Ecommerce\Services\Shipping {
    class YSCarrierAdapter { public function can_transition(string $from, string $to, string $type): bool { return !in_array($from, ['delivered','returned','failed'], true); } }
    final class YSShippingPipelineService { public static array $hooks=[]; public static function publish_advance_hook(array $event): bool { self::$hooks[]=$event; return true; } }
    final class YSShippingDeliveryCompletion {
        public static array $calls=[];
        public static function capture_source_scope(?object $db): ?array { return $db ? ['db'=>$db,'prefix'=>$db->prefix,'dbname'=>$db->dbname,'handle'=>$db->dbh] : null; }
        public static function observe_callback(int $order_id, int $label_id, array $binding, string $code, array $receipt, ?object $verified_db=null, ?array $scope=null): array {
            self::$calls[]=['args'=>func_get_args(),'committed'=>\YangSheep\Ecommerce\Services\Database\YSNativeTransactionTransport::$last->committed];
            return ['success'=>true];
        }
    }
}
namespace YangSheep\Ecommerce\Models {
    final class YSOrder {
        public static int $legacy_writes=0;
        public static function forget($id): void {}
        public static function find($id) { return (object) array_merge(\YangSheep\Ecommerce\Services\Database\YSNativeTransactionTransport::$last->order, ['status'=>'processing','paid_at'=>'2026-12-10 01:00:00','payment_method'=>'card','gateway_id'=>'card','fulfillment_snapshot'=>null]); }
        public static function transition_status(...$args): string { ++self::$legacy_writes; return 'unexpected'; }
    }
}
namespace YangSheep\Ecommerce\Admin { final class YSOrderAdmin { public static function log_order_event_once(...$args): bool { return false; } } }
namespace YangSheep\Ecommerce\Services\Database {
    final class YSMysqliNativeSqlDriver { public static function from_handle($handle) { return $handle; } }
    final class YSNativeTransactionTransport {
        public static array $seed=[]; public static ?self $last=null;
        public array $order; public array $labels; public array $logs=[]; public array $snapshot; public array $label_reads=[];
        public array $cas_cancelled_excluded=[]; public ?int $cas_blocker_id=null;
        public bool $committed=false; public bool $rolled=false; public bool $order_cas_seen=false; public bool $order_cas_accepted=false;
        public static function admit($driver, $nonce) { $t=new self(); $t->order=self::$seed['order']; $t->labels=self::$seed['labels']; $t->snapshot=[$t->order,$t->labels,$t->logs]; return self::$last=$t; }
        private function result(bool $ok=true, array $rows=[], int $affected=0) { return (object) ['success'=>$ok,'rows'=>$rows,'affected_rows'=>$affected]; }
        public function begin() { return $this->result(); }
        public function is_poisoned(): bool { return false; }
        public function prepared_read($sql, $types, $args) {
            if (str_contains($sql,'paynow_schema')) { return $this->result(true,array_map(static fn($table)=>['TABLE_NAME'=>$table,'ENGINE'=>'InnoDB'],$args)); }
            if (str_contains($sql,'paynow_unique')) { return $this->result(true,[['NON_UNIQUE'=>'0','columns_list'=>'order_id,action,idempotency_key']]); }
            if (str_contains($sql,'paynow_label_lookup')) { return $this->result(true,array_values(array_filter($this->labels,static fn($row)=>$row['provider']==='paynow'&&$row['merchant_trade_no']===$args[0]&&$row['provider_trade_no']===$args[1]))); }
            if (str_contains($sql,'paynow_order_lock') || str_contains($sql,'paynow_order_read')) { return $this->result(true,[$this->order]); }
            if (str_contains($sql,'paynow_label_lock')) {
                $rows=\Low2Storage::select($this->labels,$args[0],$sql); $this->label_reads[]=$rows[0]['id']??null; return $this->result(true,$rows);
            }
            if (str_contains($sql,'paynow_label_read')) { return $this->result(true,isset($this->labels[$args[0]])&&$this->labels[$args[0]]['order_id']===(string)$args[1]?[$this->labels[$args[0]]]:[]); }
            if (str_contains($sql,'paynow_receipt_read')) { return $this->result(true,isset($this->logs[$args[2]])?[$this->logs[$args[2]]]:[]); }
            throw new \RuntimeException('unmodelled native read');
        }
        public function prepared_write($sql, $types, $args, $expected=null) {
            if (str_contains($sql,'paynow_order_cas')) {
                $this->order_cas_seen=true;
                if ($args[4] !== (int)$this->order['id'] || $args[5] !== $this->order['shipping_status'] || $args[6] !== $this->order['shipping_status_detail'] || $args[7] !== $this->order['shipping_method_id'] || $args[8] !== $this->order['shipping_provider']) { return $this->result(false); }
                $current=$this->labels[$args[10]]??null; if ($current===null || $current['order_id']!==(string)$args[9]) { return $this->result(false); }
                if (str_contains($sql,'newer.id > ?')) {
                    $is_newer=static fn($row)=> (int)$row['id']>(int)$current['id'];
                } elseif (str_contains($sql,'newer_label.created_at IS NOT NULL AND current_label.created_at IS NULL')
                    && str_contains($sql,'newer_label.created_at > current_label.created_at')
                    && str_contains($sql,'newer_label.created_at <=> current_label.created_at AND newer_label.id > current_label.id')
                    && str_contains($sql,'current_label.order_id = newer_label.order_id') && str_contains($sql,'current_label.id = ?')) {
                    $is_newer=static fn($row)=>\Low2Storage::newer($row,$current);
                } else { return $this->result(false); }
                // Model only the ACTIVE predicates actually present in the CAS, rather than silently adding them.
                $alias=str_contains($sql,'newer_label.')?'newer_label':'newer';
                $filters_cancelled_flag=str_contains($sql,$alias.'.is_cancelled = 0');
                $filters_cancelled_status=str_contains($sql,$alias.".status <> 'cancelled'");
                foreach ($this->labels as $row) {
                    if ((int)$row['order_id']!==$args[9]) { continue; }
                    if (($filters_cancelled_flag&&(int)$row['is_cancelled']!==0)||($filters_cancelled_status&&$row['status']==='cancelled')) {
                        $this->cas_cancelled_excluded[]=(string)$row['id']; continue;
                    }
                    if ($is_newer($row)) { $this->cas_blocker_id=(int)$row['id']; return $this->result(false); }
                }
                [$status,$detail,$updated,$tracking]=$args; $this->order['shipping_status']=$status; $this->order['shipping_status_detail']=$detail; $this->order['tracking_number']=$tracking;
                $this->order_cas_accepted=true; return $this->result(true,[],1);
            }
            if (str_contains($sql,'paynow_label_cas')) {
                $row=$this->labels[$args[6]]??null;
                if ($row===null || $row['order_id']!==(string)$args[7] || $row['merchant_trade_no']!==$args[8] || $row['provider_trade_no']!==$args[9] || $row['status']!==$args[10] || $row['is_cancelled']!=='0') { return $this->result(false); }
                [$row['status'],$row['status_code'],$row['status_detail'],$row['tracking_number']]=$args; $this->labels[$args[6]]=$row; return $this->result(true,[],1);
            }
            if (str_contains($sql,'paynow_receipt_insert')) { $this->logs[$args[6]]=['id'=>'1','meta'=>$args[5]]; return $this->result(true,[],1); }
            throw new \RuntimeException('unmodelled native write');
        }
        public function commit() { $this->committed=true; return $this->result(); }
        public function rollback() { [$this->order,$this->labels,$this->logs]=$this->snapshot; $this->rolled=true; return $this->result(); }
    }
}
namespace {
    final class Low2Db {
        public string $prefix='wp_'; public string $dbname='offline'; public object $dbh; public string $last_error='';
        public function __construct() { $this->dbh=(object)[]; }
        public function prepare($sql,...$args) { return json_encode([$sql,$args]); }
        public function get_results($query,$format=null) {
            [$sql,$args]=json_decode($query,true); $tx=\YangSheep\Ecommerce\Services\Database\YSNativeTransactionTransport::$last;
            if (str_contains($sql,'order_logs')) { return isset($tx->logs[$args[2]])?[$tx->logs[$args[2]]]:[]; }
            if (str_contains($sql,'shipping_labels')) { return Low2Storage::select($tx->labels,$args[0],$sql); }
            throw new \RuntimeException('unmodelled completion read');
        }
    }
    $root=dirname(__DIR__,2); foreach ($argv as $arg) { if (str_starts_with($arg,'--source-root=')) { $root=substr($arg,14); } }
    require $root.'/src/Services/Shipping/Adapters/YSPaynowAdapter.php';
    require $root.'/src/Shipping/Paynow/YSPaynowStatusCallback.php';
    require $root.'/src/Shipping/Paynow/YSPaynowPickupCompletion.php';
    $callback=\YangSheep\YSCartPaynow\Shipping\Paynow\YSPaynowStatusCallback::class;
    $tx=\YangSheep\Ecommerce\Services\Database\YSNativeTransactionTransport::class;
    $service=\YangSheep\Ecommerce\Services\Shipping\YSShippingDeliveryCompletion::class;
    $model=\YangSheep\Ecommerce\Models\YSOrder::class;
    $pass=0; $fail=0;
    $check=static function(string $name,bool $ok) use (&$pass,&$fail): void { $ok?++$pass:++$fail; echo ($ok?'PASS ':'FAIL ').$name."\n"; };
    $target=['id'=>'7','order_id'=>'41','provider'=>'paynow','shipping_method'=>'ys_ec_paynow_ship_711','logistics_subtype'=>'711','merchant_trade_no'=>'ORDER41','provider_trade_no'=>'L001','status'=>'label_created','status_code'=>'','status_detail'=>'','tracking_number'=>'L001','is_cancelled'=>'0','created_at'=>'2026-12-11 09:00:00'];
    $older=array_replace($target,['id'=>'88','merchant_trade_no'=>'ORDER41-OLD','provider_trade_no'=>'L-OLD','created_at'=>'2026-12-10 09:00:00']);
    $cancelled_newer=array_replace($older,['created_at'=>'2026-12-12 09:00:00','status'=>'cancelled','is_cancelled'=>'1']);
    foreach (['single-label control'=>[7=>$target],'newer date with lower id'=>[7=>$target,88=>$older],'newer cancelled label is ignored'=>[7=>$target,88=>$cancelled_newer]] as $name=>$labels) {
        $db=new Low2Db(); $GLOBALS['wpdb']=$db; $service::$calls=[]; $model::$legacy_writes=0;
        $tx::$seed=['order'=>['id'=>'41','shipping_provider'=>'paynow','shipping_method_id'=>'ys_ec_paynow_ship_711','shipping_status'=>'preparing','shipping_status_detail'=>'{}','tracking_number'=>'L001'],'labels'=>$labels];
        $response=$callback::handle(new WP_REST_Request(['orderno'=>'ORDER41','LogisticNumber'=>'L001','PayNowLogisticCode'=>'8000','Detail_Status_Description'=>'picked up','paymentno'=>'P001','StoreDate'=>'','StoreTime'=>'']));
        $t=$tx::$last; $entry=$service::$calls[0]??null;
        $check($name.' real callback commits before ACK',$response->status===200&&$t->committed);
        $check($name.' SELECT locks the date-current label',$t->label_reads===['7']);
        $check($name.' current-label CAS actually accepts',$t->order_cas_seen&&$t->order_cas_accepted);
        $check($name.' callback projections and receipt are durable',$t->order['shipping_status']==='delivered'&&$t->labels[7]['status']==='delivered'&&count($t->logs)===1);
        $check($name.' actual consumer bridges this committed label',count($service::$calls)===1&&$entry['committed']&&$entry['args'][1]===7&&$entry['args'][4]['facts']['label_id']==='7');
        $check($name.' original DB and scope reach common completion',$entry!==null&&$entry['args'][5]===$db&&$entry['args'][6]===$service::capture_source_scope($db));
        $other_label=$name==='newer cancelled label is ignored'?'cancelled newer':'unrelated older';
        $check($name.' '.$other_label.' label stays byte-identical',!isset($labels[88])||$t->labels[88]===$labels[88]);
        $check($name.' common lane avoids a second legacy writer',$model::$legacy_writes===0);
        if ($name==='newer cancelled label is ignored') {
            $check($name.' preserves the established 200 OK reply',$response->status===200&&$response->data==='OK');
            $check($name.' CAS excludes that cancelled row instead of blocking the active label',$t->order_cas_seen&&$t->cas_cancelled_excluded===['88']&&$t->cas_blocker_id===null);
            echo 'TRACE '.json_encode(['case'=>'cancelled_newer','selected_ids'=>$t->label_reads,'cas_seen'=>$t->order_cas_seen,'cas_accepted'=>$t->order_cas_accepted,'excluded_cancelled_ids'=>$t->cas_cancelled_excluded,'cas_blocker_id'=>$t->cas_blocker_id,'http_status'=>$response->status])."\n";
        }
    }
    echo "SUMMARY passed=$pass failed=$fail actual_callback=true actual_consumer=true finite_sql_storage=true native_db=NOT_RUN child_php=0\n";
    exit($fail?1:0);
}
