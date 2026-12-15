<?php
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

	// ── 1. 貨到付款：取貨回傳 → completed＋paid_at ──
	seed( [ 'paid_at' => null ] );
	$r = deliver( '8000' );
	check( 200 === $r->status && 'delivered' === Db::$orders[41]['shipping_status'], 'COD pickup callback still records delivered and ACKs' );
	check( 'completed' === Db::$orders[41]['status'], 'COD pickup completes the order' );
	check( '2026-12-09 13:00:00' === Db::$orders[41]['paid_at'], 'COD pickup with empty paid_at records the time the callback was received' );
	check( [ [ 41, 'processing', 'completed' ] ] === YSOrder::$calls, 'COD completion goes through one core status CAS from the observed status' );
	check( 1 === count( Db::notes( 41 ) ) && str_contains( note_text( 41 ), '自動改為「訂單完成」' ) && str_contains( note_text( 41 ), '付款時間' ) && str_contains( note_text( 41 ), '8000' ), 'COD completion writes one plain order note with the core status name and the payment time' );
	check( 'system' === ( Db::notes( 41 )[0]['actor'] ?? null ) && 'processing' === ( Db::notes( 41 )[0]['status_from'] ?? null ) && 'completed' === ( Db::notes( 41 )[0]['status_to'] ?? null ), 'order note is a system entry with the status change' );
	check( clean_run() && [] === warnings(), 'COD completion: no listener exception, no direct write, no warning' );

	seed( [ 'paid_at' => ORIGINAL_PAID ] );
	deliver( '500' );
	check( 'completed' === Db::$orders[41]['status'] && ORIGINAL_PAID === Db::$orders[41]['paid_at'], 'COD order with an existing paid_at completes and keeps paid_at' );
	check( ! str_contains( note_text( 41 ), '付款時間' ), 'existing paid_at is not reported as newly recorded' );

	seed( [ 'paid_at' => null, 'payment_method' => 'ys_ec_other', 'gateway_id' => 'ys_ec_other', 'fulfillment_snapshot' => [ 'service' => [ 'collection_mode' => 'collect' ] ] ] );
	deliver( '8000' );
	check( 'completed' === Db::$orders[41]['status'] && null !== Db::$orders[41]['paid_at'], 'collect-on-delivery snapshot is treated like the shipment request (completes and records paid_at)' );

	// ── 2. 預付單：completed，paid_at 不動 ──
	seed( [ 'status' => 'shipped', 'payment_method' => 'ys_ec_card', 'gateway_id' => 'ys_ec_card' ] );
	deliver( '8000' );
	check( 'completed' === Db::$orders[41]['status'] && ORIGINAL_PAID === Db::$orders[41]['paid_at'], 'prepaid shipped order completes with paid_at unchanged' );
	check( [ [ 41, 'shipped', 'completed' ] ] === YSOrder::$calls && clean_run(), 'prepaid completion uses the observed shipped status as CAS expectation' );

	seed( [ 'status' => 'awaiting_ship', 'payment_method' => 'ys_ec_card', 'gateway_id' => 'ys_ec_card', 'shipping_method_id' => 'ys_ec_paynow_ship_tcat', 'shipping_status' => 'in_transit' ] );
	deliver( '8500' );
	check( 'completed' === Db::$orders[41]['status'] && ORIGINAL_PAID === Db::$orders[41]['paid_at'], 'home delivery 8500 completes a prepaid awaiting-shipment order' );

	seed( [ 'payment_method' => 'ys_ec_card', 'gateway_id' => 'ys_ec_card', 'paid_at' => null, 'fulfillment_snapshot' => [ 'service' => [ 'collection_mode' => 'prepaid' ] ] ] );
	deliver( '8000' );
	check( 'processing' === Db::$orders[41]['status'] && null === Db::$orders[41]['paid_at'] && [] === YSOrder::$calls, 'prepaid order without paid_at is not completed and paid_at is not invented' );
	check( 1 === count( Db::notes( 41 ) ) && str_contains( note_text( 41 ), '付款' ), 'prepaid order without paid_at gets one plain note' );

	// ── 3. 已取消／已退款／付款失敗／垃圾桶／已完成／舊值已付款／待付款：不動＋紀錄 ──
	// 狀態名稱照核心（舊值 paid 核心沒有中文名，由外掛補「已付款」）。
	foreach ( [ 'cancelled' => '已取消', 'refunded' => '已退款', 'failed' => '付款失敗', 'trash' => '已刪除', 'completed' => '訂單完成', 'paid' => '已付款', 'pending' => '待付款', 'timeout' => '逾時取消', 'abnormal' => '訂單異常', 'offline_payment' => '等候付款完成', 'remit_reported' => '已付款待確認' ] as $status => $label ) {
		seed( [ 'status' => $status ] );
		deliver( '8000' );
		check( $status === Db::$orders[41]['status'] && ORIGINAL_PAID === Db::$orders[41]['paid_at'] && [] === YSOrder::$calls, "{$status} order is not changed" );
		check( 1 === count( Db::notes( 41 ) ) && str_contains( note_text( 41 ), '「' . $label . '」' ) && 'delivered' === Db::$orders[41]['shipping_status'], "{$status} order gets one plain note with the status name and logistics still recorded" );
		if ( 'completed' === $status ) {
			check( str_contains( note_text( 41 ), '訂單已是「訂單完成」' ) && ! str_contains( note_text( 41 ), '不變更' ), 'already completed order gets the neutral note (no "not changed" wording)' );
		} else {
			check( str_contains( note_text( 41 ), '訂單目前是「' . $label . '」，所以不變更訂單狀態' ), "{$status} order note explains the status was kept" );
		}
	}

	// ── 4. 重送：冪等 ──
	seed( [ 'paid_at' => null ] );
	deliver( '8000' );
	$first = [ Db::$orders[41], count( Db::notes( 41 ) ), count( YSOrder::$calls ) ];
	$event = array_values( Hooks::$published )[0]['event'];
	Hooks::dispatch( $event );
	Hooks::dispatch( $event );
	check( $first[0] === Db::$orders[41] && 1 === count( Db::notes( 41 ) ) && $first[2] === count( YSOrder::$calls ), 'same event published again does not write twice' );
	Hooks::$published[ $event['event_id'] ]['state'] = 'pending';
	$r = deliver( '8000' );
	check( 200 === $r->status && $first[0] === Db::$orders[41] && 1 === count( Db::notes( 41 ) ) && $first[2] === count( YSOrder::$calls ) && clean_run(), 'provider resend through the receipt path republishes pending hook without a second write' );

	// 同一事件在第一次「CAS 已贏、核心狀態 hook 還在跑」時又被發一次（核心註解：兩個呼叫端都可能發）。
	// 只留一筆紀錄；不論哪一次先寫，留下的那句都不能說「這次沒處理」。
	seed( [ 'paid_at' => null ] );
	Hooks::$defer = true;
	deliver( '8000' );
	Hooks::$defer = false;
	$event = Hooks::$deferred[0];
	YSOrder::$after = static function () use ( $event ): void { Hooks::dispatch( $event ); };
	Hooks::dispatch( $event );
	$race_notes = Db::notes( 41 );
	check( 'completed' === Db::$orders[41]['status'] && 1 === count( YSOrder::$calls ) && 1 === count( $race_notes ), 're-dispatch while core status hooks run: completes once with one note' );
	check( 1 === count( $race_notes ) && ! str_contains( $race_notes[0]['message'], '不變更' ) && ( str_contains( $race_notes[0]['message'], '自動改為「訂單完成」' ) || str_contains( $race_notes[0]['message'], '訂單已是「訂單完成」' ) ), 're-dispatch while core status hooks run: the surviving note is not misleading' );

	// ── 5. 舊物流單或別張單的事件：不動 ──
	seed();
	Hooks::$defer = true;
	deliver( '8000' );
	Hooks::$defer = false;
	$event = Hooks::$deferred[0];
	Db::$labels[7]['is_cancelled'] = '1';
	Db::$labels[8] = label_row( 8, 41, 'ORDER41-R1', 'L009' );
	Hooks::dispatch( $event );
	check( 'processing' === Db::$orders[41]['status'] && [] === YSOrder::$calls && clean_run(), 'event of a replaced shipping label does not complete the order' );

	seed();
	Hooks::$defer = true;
	deliver( '8000' );
	Hooks::$defer = false;
	$event = Hooks::$deferred[0];
	Db::$orders[42] = order_row( 42, [ 'shipping_status' => 'delivered', 'shipping_status_detail' => Db::$orders[41]['shipping_status_detail'] ] );
	Db::$labels[9]  = label_row( 9, 42, 'ORDER42', 'L042', [ 'status' => 'delivered' ] );
	$other = $event; $other['order_id'] = 42;
	Hooks::dispatch( $other );
	check( 'processing' === Db::$orders[42]['status'] && 'processing' === Db::$orders[41]['status'] && [] === YSOrder::$calls && [] === Db::notes( 42 ) && clean_run(), 'event of another order does not complete either order' );

	$forged = $event; $forged['extra']['label_id'] = 8;
	Hooks::dispatch( $forged );
	$forged = $event; $forged['event_id'] = str_repeat( 'a', 64 ); $forged['extra']['event_id'] = $forged['event_id'];
	Hooks::dispatch( $forged );
	$forged = $event; $forged['extra']['raw_carrier_status'] = '500';
	Hooks::dispatch( $forged );
	check( 'processing' === Db::$orders[41]['status'] && [] === YSOrder::$calls && clean_run(), 'event with altered label, id or code is not accepted as pickup evidence' );

	seed();
	Db::$logs = [];
	Hooks::$defer = true;
	deliver( '8000' );
	Hooks::$defer = false;
	$event = Hooks::$deferred[0];
	foreach ( Db::$logs as $i => $log ) { if ( 'paynow_shipping_status' === $log['action'] ) { $meta = json_decode( $log['meta'], true ); $meta['StoreDate'] = '20261209'; Db::$logs[ $i ]['meta'] = json_encode( $meta ); } }
	Hooks::dispatch( $event );
	check( 'processing' === Db::$orders[41]['status'] && [] === YSOrder::$calls, 'receipt that no longer hashes to the event id is rejected' );

	seed();
	Hooks::$defer = true;
	deliver( '8000' );
	Hooks::$defer = false;
	$event = Hooks::$deferred[0];
	foreach ( Db::$logs as $i => $log ) { if ( 'paynow_shipping_status' === $log['action'] ) { $meta = json_decode( $log['meta'], true ); ksort( $meta ); Db::$logs[ $i ]['meta'] = json_encode( $meta, JSON_PRETTY_PRINT ); } }
	Hooks::dispatch( $event );
	check( 'completed' === Db::$orders[41]['status'], 'receipt stored with reordered keys and whitespace (JSON column) still verifies' );

	// 同一列物流單被換號（merchant_trade_no／provider_trade_no 改了）：舊事件不完成。
	seed();
	Hooks::$defer = true;
	deliver( '8000' );
	Hooks::$defer = false;
	$event = Hooks::$deferred[0];
	Db::$labels[7]['merchant_trade_no'] = 'ORDER41-R2';
	Db::$labels[7]['provider_trade_no'] = 'L777';
	Hooks::dispatch( $event );
	check( 'processing' === Db::$orders[41]['status'] && [] === YSOrder::$calls && clean_run(), 'renumbered label row: the old event does not complete the order' );

	seed();
	Hooks::$defer = true;
	deliver( '8000' );
	Hooks::$defer = false;
	$event = Hooks::$deferred[0];
	Db::$labels[7]['merchant_trade_no'] = 'ORDER41-R2';
	Hooks::dispatch( $event );
	check( 'processing' === Db::$orders[41]['status'] && [] === YSOrder::$calls, 'label row with a different merchant number does not complete the order' );

	seed();
	Hooks::$defer = true;
	deliver( '8000' );
	Hooks::$defer = false;
	$event = Hooks::$deferred[0];
	Db::$labels[7]['provider_trade_no'] = 'L777';
	Hooks::dispatch( $event );
	check( 'processing' === Db::$orders[41]['status'] && [] === YSOrder::$calls, 'label row with a different PayNow number does not complete the order' );

	// 物流單本身不再是 delivered（例如被改回到店），訂單仍是 delivered：不完成。
	seed();
	Hooks::$defer = true;
	deliver( '8000' );
	Hooks::$defer = false;
	$event = Hooks::$deferred[0];
	Db::$labels[7]['status'] = 'arrived';
	Hooks::dispatch( $event );
	check( 'processing' === Db::$orders[41]['status'] && [] === YSOrder::$calls && clean_run(), 'label no longer delivered: the event does not complete the order' );

	// ── 6. 非 PayNow 物流／非取貨事件：不動 ──
	seed();
	Hooks::dispatch( [ 'order_id' => 41, 'to' => 'delivered', 'from' => 'arrived_at_store', 'reason' => 'webhook_payuni', 'extra' => [ 'label_id' => 7, 'raw_carrier_status' => '8000', 'event_id' => str_repeat( 'b', 64 ) ], 'event_id' => str_repeat( 'b', 64 ) ] );
	check( 'processing' === Db::$orders[41]['status'] && [] === YSOrder::$calls && [] === Db::$unexpected && [] === YSLogger::$entries, 'another provider delivered event is ignored without reading anything' );

	seed();
	Hooks::$defer = true;
	deliver( '8000' );
	Hooks::$defer = false;
	$event = Hooks::$deferred[0];
	Db::$orders[41]['shipping_method_id'] = 'ys_ec_payuni_ship_711';
	Hooks::dispatch( $event );
	check( 'processing' === Db::$orders[41]['status'] && [] === YSOrder::$calls && [] === Db::notes( 41 ), 'order whose shipping method is not PayNow is not completed' );

	seed();
	Hooks::$defer = true;
	deliver( '8000' );
	Hooks::$defer = false;
	$event = Hooks::$deferred[0];
	Db::$orders[41]['shipping_provider'] = 'payuni';
	Hooks::dispatch( $event );
	check( 'processing' === Db::$orders[41]['status'] && [] === YSOrder::$calls, 'order whose shipping provider is not PayNow is not completed' );

	seed( [ 'shipping_status' => 'preparing' ] );
	deliver( '5202' );
	check( 'in_transit' === Db::$orders[41]['shipping_status'] && 'processing' === Db::$orders[41]['status'] && [] === YSOrder::$calls && [] === Db::notes( 41 ), 'non-delivered PayNow event does not touch the order status' );

	seed();
	deliver( '700' );
	check( 'returned' === Db::$orders[41]['shipping_status'] && 'processing' === Db::$orders[41]['status'] && [] === YSOrder::$calls, 'returned PayNow event does not complete the order' );

	seed();
	Hooks::$defer = true;
	deliver( '8000' );
	Hooks::$defer = false;
	$event = Hooks::$deferred[0];
	Db::$orders[41]['shipping_status'] = 'returned';
	Hooks::dispatch( $event );
	check( 'processing' === Db::$orders[41]['status'] && [] === YSOrder::$calls, 'order whose shipping status was corrected after pickup is not completed' );

	// ── 7. 狀態 CAS 輸了：不覆寫 ──
	seed( [ 'paid_at' => null ] );
	YSOrder::$race = static function ( int $id ): void { \Db::$orders[ $id ]['status'] = 'cancelled'; };
	deliver( '8000' );
	check( 'cancelled' === Db::$orders[41]['status'] && null === Db::$orders[41]['paid_at'], 'lost CAS against a concurrent cancellation does not overwrite it' );
	check( 1 === count( YSOrder::$calls ) && 1 === count( Db::notes( 41 ) ) && str_contains( note_text( 41 ), '已取消' ) && ! str_contains( note_text( 41 ), '自動改為' ), 'after losing, the order is re-read and the note reflects the winner' );

	seed();
	YSOrder::$race = static function ( int $id ): void { \Db::$orders[ $id ]['status'] = 'shipped'; };
	deliver( '8000' );
	check( 'completed' === Db::$orders[41]['status'] && [ [ 41, 'processing', 'completed' ], [ 41, 'shipped', 'completed' ] ] === YSOrder::$calls, 'lost CAS against another processing-type status is re-judged from the new status' );

	// ── 8. 寫入失敗：記 warning，不影響物流狀態，不丟例外；之後重發可完成 ──
	seed();
	YSOrder::$force = 'error';
	$r = deliver( '8000' );
	check( 200 === $r->status && 'delivered' === Db::$orders[41]['shipping_status'] && 'processing' === Db::$orders[41]['status'], 'status write error leaves logistics state and order status intact' );
	check( 1 === count( warnings() ) && [] === Db::notes( 41 ) && clean_run(), 'status write error logs one warning, no order note and no exception' );
	YSOrder::$force = '';
	$event = array_values( Hooks::$published )[0]['event'];
	Hooks::dispatch( $event );
	check( 'completed' === Db::$orders[41]['status'] && 1 === count( Db::notes( 41 ) ), 'the same event dispatched again after the error completes the order once' );

	seed();
	YSOrder::$force = 'throw_after';
	$r = deliver( '8000' );
	// 1.1.24 把這句改寫成發生什麼事和下一步（CHANGELOG 1.1.24 修正第 10 條）；整句比對，不假設訂單狀態有沒有改。
	check( 200 === $r->status && 'completed' === Db::$orders[41]['status'] && 1 === count( warnings() ) && [] === Hooks::$listener_errors && 'PayNow 取貨後自動完成訂單時發生錯誤，訂單狀態以訂單頁為準。要完成訂單請到訂單頁改狀態。' === (string) ( warnings()[0][2] ?? '' ), 'exception from a later core status hook is contained with a neutral warning' );

	seed();
	YSOrderAdmin::$fail = true;
	deliver( '8000' );
	check( 'completed' === Db::$orders[41]['status'] && 1 === count( warnings() ) && clean_run(), 'order note failure only logs a warning' );

	seed();
	Hooks::$defer = true;
	deliver( '8000' );
	Hooks::$defer = false;
	$event = Hooks::$deferred[0];
	Db::$read_error = 'synthetic read failure';
	Hooks::dispatch( $event );
	Db::$read_error = '';
	check( 'processing' === Db::$orders[41]['status'] && [] === YSOrder::$calls && 1 === count( warnings() ) && [] === Hooks::$listener_errors, 'database read error logs a warning without throwing' );

	// ── 9. 停用時不處理 ──
	seed();
	Hooks::$defer = true;
	deliver( '8000' );
	Hooks::$defer = false;
	$event = Hooks::$deferred[0];
	\YangSheep\YSCartPaynow\Plugin::$enabled = false;
	Hooks::dispatch( $event );
	check( 'processing' === Db::$orders[41]['status'] && [] === YSOrder::$calls && [] === Db::$unexpected, 'disabled PayNow shipping leaves the order alone' );

	// ── 10. 原始碼契約 ──
	$plugin_src   = (string) file_get_contents( $root . '/src/Plugin.php' );
	$consumer_src = $has_consumer ? (string) file_get_contents( $consumer_file ) : '';
	check( 1 === preg_match( "/add_action\\(\\s*'ys_ec_pipeline_state_advanced'\\s*,\\s*\\[\\s*YSPaynowPickupCompletion::class\\s*,\\s*'handle'\\s*\\]\\s*,\\s*10\\s*,\\s*6\\s*\\)/", $plugin_src ), 'Plugin registers the existing six-argument pipeline hook' );
	check( '' !== $consumer_src && ! preg_match( '/\\$wpdb->(query|update|insert|replace|delete)\\b|YSOrder::update(_status)?\\(|set_transient|sleep\\(|GET_LOCK|\\bUPDATE\\b/', $consumer_src ), 'consumer has no direct order write, time lock or sleep' );
	check( '' !== $consumer_src && str_contains( $consumer_src, 'YSOrder::transition_status(' ), 'consumer uses the core status CAS' );
	if ( $has_consumer ) {
		$adapter   = new \YangSheep\YSCartPaynow\Services\Shipping\Adapters\YSPaynowAdapter();
		$delivered = array_values( array_filter( [ '0000', '100', '0101', '0102', '200', '300', '5202', '4500', '4060', '5505', '5500', '5000', '400', '8000', '8500', '500', '0103', '4031', '4032', '5001', '600', '700', '900', '8520' ], static fn( $c ) => 'delivered' === $adapter->map_to_pipeline_state( $c ) ) );
		check( $delivered === $consumer::COMPLETION_CODES, 'completion codes equal the adapter delivered codes (8000, 8500, 500)' );
		check( [ 'processing', 'awaiting_ship', 'shipping', 'shipped' ] === $consumer::COMPLETABLE_STATUSES, 'only processing-type statuses are completable' );
	} else {
		check( false, 'completion codes equal the adapter delivered codes (8000, 8500, 500)' );
		check( false, 'only processing-type statuses are completable' );
	}
	$all_logs = json_encode( YSLogger::$entries, JSON_UNESCAPED_UNICODE );
	check( ! str_contains( (string) $all_logs, 'synthetic-token' ), 'logs never contain the callback token' );

	echo "RESULT {$pass} PASS / {$fail} FAIL\n";
	exit( $fail ? 1 : 0 );
}
