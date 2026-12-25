<?php
/** FLOW-01: actual callback/consumer and finite synthetic Core/DB fixture.
 * Query post-state is seeded from pinned Core query behavior; no real query/DB/network. */
/**
 * PayNow 取貨／配達完成後自動完成訂單（1.1.17）：離線測具，不連資料庫、不連網，只用合成值。
 *
 * 用真的貨態回傳處理（YSPaynowStatusCallback::handle）寫出持久收據、物流歷程與 hook 事件，再照核心 3.0.2.1 的
 * dispatch 方式（六參數、listener 例外被接住）交給取貨完成處理。核心以有限替身代表，規則照 07531de0 讀碼：
 *   - YSOrder::transition_status：狀態不符回 lost；目標 completed 且 paid_at 空時補 paid_at（同 writes_paid_at）。
 *   - YSOrderAdmin::log_order_event_once：(order_id, action, idempotency_key) 唯一。
 *   - YSOrder::get_status_label：照核心 get_all_statuses() 的狀態名稱（completed＝訂單完成、shipped＝運送中；舊值 paid、shipping 不在表內）。
 * 1.1.18 補：同一物流單換號、物流單不再是 delivered 兩格；訂單已是訂單完成時紀錄用中性句；核心狀態 hook 執行中又收到同一事件。
 */
namespace {
	define( 'ABSPATH', __DIR__ . '/' );
	define( 'YS_ECOMMERCE_TABLE_PREFIX', 'ys_ec_' );
	define( 'ARRAY_A', 'ARRAY_A' );
	function __( $s, $domain = '' ) { return $s; }
	function sanitize_text_field( $s ) { return trim( strip_tags( (string) $s ) ); }
	function wp_json_encode( $v, $flags = 0, $depth = 512 ) { return json_encode( $v, $flags, $depth ); }
	function current_time( $type ) { return '2026-12-09 13:00:00'; }
	function add_action( $hook, $callback, $priority = 10, $accepted = 1 ) { Hooks::$actions[ $hook ][] = [ $callback, $accepted ]; return true; }

	/** 共用的假資料表：訂單、物流單、訂單紀錄（含貨態收據）。 */
	final class Db {
		public static array $orders = [];
		public static array $labels = [];
		public static array $logs = [];
		public static string $read_error = '';
		public static array $unexpected = [];
		public static int $next_log = 1;
		public static function reset(): void { self::$orders = []; self::$labels = []; self::$logs = []; self::$read_error = ''; self::$unexpected = []; self::$next_log = 1; }
		public static function latest_active_label( int $order_id ): ?array {
			$found = null;
			foreach ( self::$labels as $label ) {
				if ( (int) $label['order_id'] === $order_id && '0' === (string) $label['is_cancelled'] && 'cancelled' !== $label['status'] && ( null === $found || (int) $label['id'] > (int) $found['id'] ) ) { $found = $label; }
			}
			return $found;
		}
		public static function notes( int $order_id ): array {
			return array_values( array_filter( self::$logs, static fn( $l ) => (int) $l['order_id'] === $order_id && 'paynow_pickup_completion' === $l['action'] ) );
		}
		public static function insert_log( array $row ): void { $row['id'] = (string) self::$next_log++; self::$logs[] = $row; }
	}

	/** 照核心 do_action：依 accepted_args 截參數；核心 dispatch 會接住 listener 例外，這裡記下來斷言為 0。 */
	final class Hooks {
		public static array $actions = [];
		public static array $published = [];
		public static array $listener_errors = [];
		public static bool $defer = false;
		public static array $deferred = [];
		public static function dispatch( array $event ): bool {
			$args = [ $event['order_id'], $event['to'], $event['from'], $event['reason'], $event['extra'], $event['event_id'] ];
			$ok = true;
			foreach ( self::$actions['ys_ec_pipeline_state_advanced'] ?? [] as [ $callback, $accepted ] ) {
				try { $callback( ...array_slice( $args, 0, $accepted ) ); } catch ( \Throwable $e ) { self::$listener_errors[] = get_class( $e ) . ': ' . $e->getMessage(); $ok = false; }
			}
			return $ok;
		}
	}

	/** $wpdb 替身：只認取貨完成處理的兩句唯讀查詢；其他方法一律記成意外呼叫。 */
	final class FakeWpdb {
		public string $prefix = 'wp_';
		public object $dbh;
		public string $last_error = '';
		public function __construct() { $this->dbh = (object) []; }
		public function prepare( $sql, ...$args ) { return json_encode( [ 'sql' => $sql, 'args' => $args ] ); }
		public function get_results( $prepared, $output = 'OBJECT' ) {
			$q = json_decode( $prepared, true );
			$this->last_error = Db::$read_error;
			if ( '' !== Db::$read_error ) { return null; }
			if ( str_contains( $q['sql'], 'paynow_pickup_receipt' ) && str_contains( $q['sql'], 'wp_ys_ec_order_logs' ) ) {
				[ $order_id, $action, $key ] = $q['args'];
				$rows = [];
				foreach ( Db::$logs as $log ) {
					if ( (int) $log['order_id'] === (int) $order_id && $log['action'] === $action && $log['idempotency_key'] === $key ) { $rows[] = [ 'id' => $log['id'], 'meta' => $log['meta'] ]; }
				}
				return $rows;
			}
			if ( str_contains( $q['sql'], 'paynow_pickup_label' ) && str_contains( $q['sql'], 'wp_ys_ec_shipping_labels' ) ) {
				$label = Db::latest_active_label( (int) $q['args'][0] );
				return null === $label ? [] : [ $label ];
			}
			Db::$unexpected[] = 'get_results:' . $q['sql'];
			return [];
		}
		public function __call( $name, $args ) { Db::$unexpected[] = $name; return false; }
	}

	class WP_REST_Request {
		public function __construct( public array $fields = [], public mixed $token = 'synthetic-token', public string $body = '' ) {}
		public function get_query_params() { return [ 'token' => $this->token ]; }
		public function get_body_params() { return $this->fields; }
		public function get_json_params() { return $this->fields; }
		public function get_body() { return $this->body; }
	}
	class WP_REST_Response {
		public function __construct( public mixed $data, public int $status = 200, public array $headers = [] ) {}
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
	class YSLogger {
		public static array $entries = [];
		public static function __callStatic( $level, $args ) { self::$entries[] = [ $level, $args[0] ?? '', $args[1] ?? '', $args[2] ?? [] ]; }
	}
}
namespace YangSheep\Ecommerce\Models {
	class YSOrder {
		const TRANSITION_WON = 'won', TRANSITION_LOST = 'lost', TRANSITION_ERROR = 'error';
		public static array $calls = [];
		public static ?\Closure $race = null;
		/** CAS 已贏、核心同步狀態 hook 還在跑時要執行的動作（例如同一事件再被發一次）。 */
		public static ?\Closure $after = null;
		public static string $force = '';
		public static function forget( $id ): void {}
		public static function find( int $id ): ?object { $row = \Db::$orders[ $id ] ?? null; return null === $row ? null : (object) $row; }
		public static function transition_status( int $id, string $expected, string $status ): string {
			self::$calls[] = [ $id, $expected, $status ];
			if ( null !== self::$race ) { $race = self::$race; self::$race = null; $race( $id ); }
			if ( 'error' === self::$force ) { return self::TRANSITION_ERROR; }
			if ( $expected === $status ) { return self::TRANSITION_WON; }
			if ( ! isset( \Db::$orders[ $id ] ) || \Db::$orders[ $id ]['status'] !== $expected ) { return self::TRANSITION_LOST; }
			$paid = \Db::$orders[ $id ]['paid_at'] ?? null;
			if ( ( null === $paid || '' === $paid ) && in_array( $status, [ 'processing', 'completed' ], true ) ) { \Db::$orders[ $id ]['paid_at'] = \current_time( 'mysql' ); }
			\Db::$orders[ $id ]['status'] = $status;
			if ( null !== self::$after ) { $after = self::$after; self::$after = null; $after(); }
			// 核心在 CAS 成立後才同步發 ys_ec_order_status_changed；第三方監聽丟例外時會從這裡冒出來。
			if ( 'throw_after' === self::$force ) { throw new \RuntimeException( 'synthetic status listener failure' ); }
			return self::TRANSITION_WON;
		}
		/** 照核心 07531de0 YSOrder::get_all_statuses()；不在表內的狀態回原字（同核心 get_status_label）。 */
		public static function get_status_label( string $status ): string {
			return [ 'pending' => '待付款', 'offline_payment' => '等候付款完成', 'remit_reported' => '已付款待確認', 'processing' => '已付款，處理中', 'awaiting_ship' => '等待出貨', 'shipped' => '運送中', 'completed' => '訂單完成', 'cancelled' => '已取消', 'timeout' => '逾時取消', 'failed' => '付款失敗', 'abnormal' => '訂單異常', 'refunded' => '已退款', 'trash' => '已刪除' ][ $status ] ?? $status;
		}
	}
}
namespace YangSheep\Ecommerce\Admin {
	class YSOrderAdmin {
		public static bool $fail = false;
		public static function log_order_event_once( int $order_id, string $action, string $idempotency_key, array $data = [] ): bool {
			if ( self::$fail ) { return false; }
			foreach ( \Db::$logs as $log ) {
				if ( (int) $log['order_id'] === $order_id && $log['action'] === $action && $log['idempotency_key'] === $idempotency_key ) { return true; }
			}
			\Db::insert_log( [ 'order_id' => $order_id, 'action' => $action, 'idempotency_key' => $idempotency_key, 'message' => (string) ( $data['message'] ?? '' ), 'status_from' => $data['status_from'] ?? null, 'status_to' => $data['status_to'] ?? null, 'actor' => $data['actor'] ?? 'unset', 'meta' => json_encode( $data['meta'] ?? [] ) ] );
			return true;
		}
	}
}
namespace YangSheep\Ecommerce\Enums {
	class YSShippingPipelineState {
		const ORDER_PLACED = 'order_placed', PREPARING = 'preparing', IN_TRANSIT = 'in_transit', ARRIVED_AT_STORE = 'arrived_at_store', DELIVERED = 'delivered', RETURNED = 'returned', FAILED = 'failed';
		public static function all_states(): array { return [ 'order_placed', 'preparing', 'in_transit', 'arrived_at_store', 'delivered', 'returned', 'failed' ]; }
	}
}
namespace YangSheep\Ecommerce\Services\Shipping {
	class YSCarrierAdapter {
		public function can_transition( string $from, string $to, string $type ): bool {
			$all = \YangSheep\Ecommerce\Enums\YSShippingPipelineState::all_states();
			return ! in_array( $from, [ 'delivered', 'returned', 'failed' ], true ) && ( in_array( $to, [ 'delivered', 'returned', 'failed' ], true ) || array_search( $to, $all, true ) > array_search( $from, $all, true ) );
		}
	}
	/** 照核心：至少一次；同一 event_id 已標 published 時 recover 不再發，pending 才補發。 */
	class YSShippingPipelineService {
		public static function publish_advance_hook( array $event ): bool {
			\Hooks::$published[ $event['event_id'] ] = [ 'event' => $event, 'state' => 'pending' ];
			if ( \Hooks::$defer ) { \Hooks::$deferred[] = $event; return true; }
			$ok = \Hooks::dispatch( $event );
			\Hooks::$published[ $event['event_id'] ]['state'] = 'published';
			return $ok;
		}
		public static function recover_pending_hook( int $order_id, string $event_id, bool $execute ): array {
			$record = \Hooks::$published[ $event_id ] ?? null;
			if ( null === $record || 'pending' !== $record['state'] || ! $execute ) { return [ 'status' => null === $record ? 'not_found' : 'already_published' ]; }
			\Hooks::dispatch( $record['event'] );
			\Hooks::$published[ $event_id ]['state'] = 'published';
			return [ 'status' => 'published' ];
		}
	}
}
namespace YangSheep\Ecommerce\Services\Database {
	class YSMysqliNativeSqlDriver { public static function from_handle( $h ) { return $h; } }
	/** 貨態回傳用的原生交易替身：直接讀寫 Db，rollback 還原進交易前的快照。 */
	class YSNativeTransactionTransport {
		private array $snapshot = [];
		public static function admit( $driver, $nonce ) { return new self(); }
		private function result( bool $ok = true, array $rows = [], int $affected = 0 ) { return (object) [ 'success' => $ok, 'rows' => $rows, 'affected_rows' => $affected ]; }
		public function begin() { $this->snapshot = [ \Db::$orders, \Db::$labels, \Db::$logs ]; return $this->result(); }
		public function is_poisoned() { return false; }
		public function prepared_read( $sql, $types, $args ) {
			if ( str_contains( $sql, 'paynow_schema' ) ) { return $this->result( true, array_map( fn( $t ) => [ 'TABLE_NAME' => $t, 'ENGINE' => 'InnoDB' ], $args ) ); }
			if ( str_contains( $sql, 'paynow_unique' ) ) { return $this->result( true, [ [ 'NON_UNIQUE' => '0', 'columns_list' => 'order_id,action,idempotency_key' ] ] ); }
			if ( str_contains( $sql, 'paynow_label_lookup' ) ) { return $this->result( true, array_values( array_filter( \Db::$labels, fn( $l ) => 'paynow' === $l['provider'] && $l['merchant_trade_no'] === $args[0] && $l['provider_trade_no'] === $args[1] ) ) ); }
			if ( str_contains( $sql, 'paynow_order_lock' ) || str_contains( $sql, 'paynow_order_read' ) ) { $o = \Db::$orders[ (int) $args[0] ] ?? null; return $this->result( true, null === $o ? [] : [ $o ] ); }
			if ( str_contains( $sql, 'paynow_label_lock' ) ) { $l = \Db::latest_active_label( (int) $args[0] ); return $this->result( true, null === $l ? [] : [ $l ] ); }
			if ( str_contains( $sql, 'paynow_label_read' ) ) { return $this->result( true, array_values( array_filter( \Db::$labels, fn( $l ) => (int) $l['id'] === (int) $args[0] && (int) $l['order_id'] === (int) $args[1] ) ) ); }
			if ( str_contains( $sql, 'paynow_receipt_read' ) ) { return $this->result( true, array_values( array_map( fn( $l ) => [ 'id' => $l['id'], 'meta' => $l['meta'] ], array_filter( \Db::$logs, fn( $l ) => (int) $l['order_id'] === (int) $args[0] && $l['action'] === $args[1] && $l['idempotency_key'] === $args[2] ) ) ) ); }
			throw new \RuntimeException( 'Unknown read marker: ' . $sql );
		}
		public function prepared_write( $sql, $types, $args, $expected = null ) {
			if ( str_contains( $sql, 'paynow_order_cas' ) ) {
				[ $status, $detail, $updated, $tracking, $id, $raw, $detail_raw ] = $args;
				$o = \Db::$orders[ $id ] ?? null;
				if ( null === $o || $o['shipping_status'] !== $raw || $o['shipping_status_detail'] !== $detail_raw ) { return $this->result( false ); }
				\Db::$orders[ $id ]['shipping_status'] = $status; \Db::$orders[ $id ]['shipping_status_detail'] = $detail; \Db::$orders[ $id ]['tracking_number'] = $tracking;
				return $this->result( true, [], 1 );
			}
			if ( str_contains( $sql, 'paynow_label_cas' ) ) {
				[ $status, $code, $detail, $tracking, , , $id ] = $args;
				\Db::$labels[ (int) $id ]['status'] = $status; \Db::$labels[ (int) $id ]['status_code'] = $code; \Db::$labels[ (int) $id ]['status_detail'] = $detail; \Db::$labels[ (int) $id ]['tracking_number'] = $tracking;
				return $this->result( true, [], 1 );
			}
			if ( str_contains( $sql, 'paynow_receipt_insert' ) ) {
				[ $order_id, $action, $from, $to, $message, $meta, $key ] = $args;
				\Db::insert_log( [ 'order_id' => $order_id, 'action' => $action, 'idempotency_key' => $key, 'message' => $message, 'status_from' => $from, 'status_to' => $to, 'actor' => 'system', 'meta' => $meta ] );
				return $this->result( true, [], 1 );
			}
			throw new \RuntimeException( 'Unknown write marker: ' . $sql );
		}
		public function commit() { return $this->result(); }
		public function rollback() { [ \Db::$orders, \Db::$labels, \Db::$logs ] = $this->snapshot; return $this->result(); }
	}
}
namespace {
	use YangSheep\YSCartPaynow\Shipping\Paynow\YSPaynowStatusCallback as Callback;
	use YangSheep\Ecommerce\Models\YSOrder;
	use YangSheep\Ecommerce\Admin\YSOrderAdmin;
	use YangSheep\Ecommerce\Utils\YSLogger;

	$root = $argv[1] ?? dirname( __DIR__, 2 );
	$pass = 0;
	$fail = 0;
	function check( bool $ok, string $name ): void { global $pass, $fail; $ok ? $pass++ : $fail++; echo ( $ok ? 'PASS ' : 'FAIL ' ) . $name . "\n"; }

	require $root . '/src/Services/Shipping/Adapters/YSPaynowAdapter.php';
	require $root . '/src/Shipping/Paynow/YSPaynowStatusCallback.php';
	$consumer_file = $root . '/src/Shipping/Paynow/YSPaynowPickupCompletion.php';
	$consumer      = 'YangSheep\\YSCartPaynow\\Shipping\\Paynow\\YSPaynowPickupCompletion';
	$has_consumer  = is_file( $consumer_file );
	check( $has_consumer, 'pickup completion consumer exists' );
	if ( $has_consumer ) {
		require $consumer_file;
		// 與 Plugin::init 相同的註冊（六參數）；Plugin.php 的註冊另以原始碼檢查。
		add_action( 'ys_ec_pipeline_state_advanced', [ $consumer, 'handle' ], 10, 6 );
	}

	$GLOBALS['wpdb'] = new FakeWpdb();
	const COD = 'ys_ec_cod';
	const ORIGINAL_PAID = '2026-12-01 09:00:00';

	function order_row( int $id, array $overrides = [] ): array {
		return array_merge( [ 'id' => $id, 'status' => 'processing', 'paid_at' => ORIGINAL_PAID, 'payment_method' => COD, 'gateway_id' => COD, 'shipping_provider' => 'paynow', 'shipping_method_id' => 'ys_ec_paynow_ship_711', 'shipping_status' => 'arrived_at_store', 'shipping_status_detail' => '{}', 'tracking_number' => 'L00' . $id, 'fulfillment_snapshot' => null ], $overrides );
	}
	function label_row( int $id, int $order_id, string $orderno, string $lnum, array $overrides = [] ): array {
		return array_merge( [ 'id' => (string) $id, 'order_id' => (string) $order_id, 'provider' => 'paynow', 'shipping_method' => 'ys_ec_paynow_ship_711', 'merchant_trade_no' => $orderno, 'provider_trade_no' => $lnum, 'status' => 'arrived', 'status_code' => '5000', 'status_detail' => '', 'tracking_number' => $lnum, 'is_cancelled' => '0' ], $overrides );
	}
	function seed( array $order = [], array $label = [] ): void {
		Db::reset();
		Db::$orders[41] = order_row( 41, $order );
		Db::$labels[7]  = label_row( 7, 41, 'ORDER41', 'L001', array_merge( [ 'shipping_method' => Db::$orders[41]['shipping_method_id'] ], $label ) );
		Hooks::$published = []; Hooks::$listener_errors = []; Hooks::$defer = false; Hooks::$deferred = [];
		YSOrder::$calls = []; YSOrder::$race = null; YSOrder::$after = null; YSOrder::$force = '';
		YSOrderAdmin::$fail = false; YSLogger::$entries = [];
		\YangSheep\YSCartPaynow\Plugin::$enabled = true;
	}
	function deliver( string $code = '8000', string $orderno = 'ORDER41', string $lnum = 'L001' ): \WP_REST_Response {
		return Callback::handle( new WP_REST_Request( [ 'orderno' => $orderno, 'OriginOrderno' => '', 'LogisticNumber' => $lnum, 'PayNowLogisticCode' => $code, 'Detail_Status_Description' => '合成取貨說明', 'paymentno' => 'P' . $lnum, 'StoreDate' => '20261208', 'StoreTime' => '153000' ] ) );
	}
	function warnings(): array { return array_values( array_filter( YSLogger::$entries, static fn( $e ) => 'warning' === $e[0] ) ); }
	function note_text( int $order_id ): string { return implode( "\n", array_column( Db::notes( $order_id ), 'message' ) ); }
	function clean_run(): bool { return [] === Hooks::$listener_errors && [] === Db::$unexpected; }


	function query_delivered_seed(string $method, string $code, string $status='processing', ?string $paid=null, string $payment=COD):void {
		$history=['pipeline'=>'delivered','updated_at'=>current_time('mysql'),'history'=>[['from'=>'arrived_at_store','to'=>'delivered','reason'=>'query_paynow','extra'=>['label_id'=>7,'raw_carrier_status'=>$code,'provider'=>'paynow'],'time'=>current_time('mysql')]]];
		seed(['status'=>$status,'paid_at'=>$paid,'payment_method'=>$payment,'gateway_id'=>$payment,'shipping_method_id'=>$method,'shipping_status'=>'delivered','shipping_status_detail'=>json_encode($history)],['status'=>'delivered','status_code'=>$code]);
	}
	function receipt_rows():array {return array_values(array_filter(Db::$logs,fn($l)=>'paynow_shipping_status'===$l['action']));}
	seed(['paid_at'=>null]);$r=deliver('8000');
	check(200===$r->status && 'completed'===Db::$orders[41]['status'] && null!==Db::$orders[41]['paid_at'], 'control: direct delivery callback completes COD');
	check(1===count(YSOrder::$calls) && 1===count(Db::notes(41)), 'control: exactly one status transition and completion note');
	foreach([
		['name'=>'cvs_cod','method'=>'ys_ec_paynow_ship_711','code'=>'8000','status'=>'processing','paid'=>null,'payment'=>COD],
		['name'=>'home_cod','method'=>'ys_ec_paynow_ship_tcat','code'=>'500','status'=>'processing','paid'=>null,'payment'=>COD],
		['name'=>'home_prepaid','method'=>'ys_ec_paynow_ship_tcat','code'=>'8500','status'=>'shipped','paid'=>ORIGINAL_PAID,'payment'=>'ys_ec_card'],
	] as $c){
		query_delivered_seed($c['method'],$c['code'],$c['status'],$c['paid'],$c['payment']);
		$r=deliver($c['code']);$replay=deliver($c['code']);
		check(200===$r->status && 200===$replay->status && 1===count(receipt_rows()), $c['name'].': callback/replay ACK and one receipt');
		check('completed'===Db::$orders[41]['status'] && 1===count(YSOrder::$calls), $c['name'].': query-delivered callback completes exactly once');
		check(null===$c['paid'] ? current_time('mysql')===Db::$orders[41]['paid_at'] : $c['paid']===Db::$orders[41]['paid_at'], $c['name'].': records COD payment time or preserves prepaid time');
		check(1===count(Db::notes(41)) && []===Hooks::$published, $c['name'].': one idempotent note without a fake pipeline transition');
		$d=json_decode(Db::$orders[41]['shipping_status_detail'],true);
		check(1===count($d['history']) && 'query_paynow'===$d['history'][0]['reason'], $c['name'].': existing query history is not forged as webhook transition');
		check(clean_run(),$c['name'].': no unexpected reads or listener errors');
	}
	// Failure after the callback receipt/projections were committed must be resumable by exact replay.
	query_delivered_seed('ys_ec_paynow_ship_711','8000');YSOrder::$force='error';deliver();
	check('processing'===Db::$orders[41]['status'] && 1===count(receipt_rows()),'failed completion retains durable callback receipt');
	YSOrder::$force='';$r=deliver();
	check(200===$r->status && 'completed'===Db::$orders[41]['status'] && 1===count(Db::notes(41)), 'exact replay resumes completion after transient order-CAS error');
	$before=YSOrder::$calls;deliver();check($before===YSOrder::$calls && 1===count(Db::notes(41)), 'completed replay does not enqueue status effects twice');
	// Durable receipt alone is insufficient after label identity or projection changes.
	foreach(['label_replaced','order_method_changed','label_projection_tampered','order_observation_tampered'] as $change){
		query_delivered_seed('ys_ec_paynow_ship_711','8000');YSOrder::$force='error';deliver();YSOrder::$force='';
		if('label_replaced'===$change){Db::$labels[7]['is_cancelled']='1';Db::$labels[8]=label_row(8,41,'NEW41','NEW-L',['status'=>'delivered']);}
		if('order_method_changed'===$change)Db::$orders[41]['shipping_method_id']='ys_ec_paynow_ship_family';
		if('label_projection_tampered'===$change)Db::$labels[7]['status_detail']='{}';
		if('order_observation_tampered'===$change){$d=json_decode(Db::$orders[41]['shipping_status_detail'],true);$d['paynow_last']['LogisticNumber']='OTHER';Db::$orders[41]['shipping_status_detail']=json_encode($d);}
		$before=count(YSOrder::$calls);$r=deliver();
		check('processing'===Db::$orders[41]['status'] && $before===count(YSOrder::$calls), $change.': receipt replay cannot bypass current tuple and applied observation');
	}
	query_delivered_seed('ys_ec_paynow_ship_711','8000','processing',null,'ys_ec_card');deliver();
	check('processing'===Db::$orders[41]['status'] && null===Db::$orders[41]['paid_at'], 'query-delivered prepaid order without payment proof stays unpaid');
	$observer='YangSheep\\YSCartPaynow\\Shipping\\Paynow\\YSPaynowPickupCompletion';
	check(method_exists($observer,'observe_committed_callback'),'committed observation entry exists');
	if(method_exists($observer,'observe_committed_callback')){
		query_delivered_seed('ys_ec_paynow_ship_711','8000');$observer::observe_committed_callback(41,str_repeat('a',64));
		check([]===YSOrder::$calls && 'processing'===Db::$orders[41]['status'], 'arbitrary event id without verified receipt cannot complete order');
	}
	// 還沒到取貨的貨態不寫「對不上收據」；收據真的對不上才寫。
	$unmatched=static fn():int=>count(array_filter(YSLogger::$entries,static fn($e)=>str_contains((string)$e[2],'對不上這張訂單的貨態收據')));
	seed(['shipping_status'=>'arrived_at_store']);$r=deliver('5000');$replay=deliver('5000');
	check(200===$r->status && 200===$replay->status && 0===$unmatched() && 'processing'===Db::$orders[41]['status'], 'arrived at store: no unmatched-receipt entry, order untouched');
	if(method_exists($observer,'observe_committed_callback')){
		$observer::observe_committed_callback(41,str_repeat('a',64));
		check(1===$unmatched(), 'an event without a matching receipt is still reported');
	}
	echo json_encode(['pass'=>$pass,'fail'=>$fail,'boundary'=>'actual callback/consumer; finite synthetic Core/DB; query post-state seeded'],JSON_UNESCAPED_SLASHES)."\n";
	exit($fail>0?1:0);
}
