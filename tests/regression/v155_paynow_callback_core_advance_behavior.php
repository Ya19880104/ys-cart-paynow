<?php
/**
 * PayNow 貨態通知寫好之後，交給 YS CART 接著做：發布、把訂單改成運送中、寄信、完成訂單各只做一次。
 *
 * 真的：PayNow 貨態通知與取貨完成處理，YS CART 的物流歷程、訂單狀態連動、完成服務、訂單模型。
 * 替身：資料庫、交易、訂單鎖、狀態事件的寫入端（一個事件＝一封信）。不連資料庫、不連網路。
 *
 *   A 升級前就在配送中、訂單還停在等待出貨：同樣進度的通知來了，訂單改成運送中，不寄信；重送、再來一次都不重做
 *   B 升級前已經收過的通知，PayNow 重送時一樣補得上
 *   C 剛出門：一次發布、一個寄信的狀態事件；重送與同樣進度的別則通知都不重做
 *   D 接著到店、取貨：訂單只完成一次，貨到付款只記一次付款時間
 *   E YS CART 接手時丟例外：已寫好的物流歷程、物流單、收據都還在，回 503；重送補得上，而且只做一次
 *   F 店家把訂單改回等待出貨：同一次出貨不再自動改
 *   G 已經換了新的物流單：舊單的通知重送不會多寫訂單紀錄
 *   H 從正式站複製過來的站（YS CART 3.0.7 以上）：物流進度照記，不改訂單狀態、不寄信、不完成訂單
 *
 * 用法：php v155_paynow_callback_core_advance_behavior.php --core-root=<YS CART 根目錄> [--source-root=<外掛根目錄>]
 * YS CART 3.0.6 以前沒有「物流進度帶動訂單狀態」，那幾格改成驗訂單狀態不動。
 */
declare( strict_types = 1 );

define( 'ARRAY_A', 'ARRAY_A' );
$GLOBALS['flow_real_pipeline'] = true;
require __DIR__ . '/fixtures/paynow-paymentno-real-core-runtime.php';

use YangSheep\Ecommerce\Models\YSOrder as Order;
use YangSheep\Ecommerce\Services\Order\YSOrderStatusEventStore as Events;
use YangSheep\Ecommerce\Services\Shipping\YSShippingOrderStatusLink as Link;
use YangSheep\Ecommerce\Services\Shipping\YSShippingPipelineService as Pipeline;
use YangSheep\Ecommerce\Services\Database\YSNativeTransactionTransport as Native;
use YangSheep\YSCartPaynow\Shipping\Paynow\YSPaynowStatusCallback as Callback;

$addon_root = dirname( __DIR__, 2 );
foreach ( $argv as $arg ) {
	if ( str_starts_with( $arg, '--source-root=' ) ) {
		$addon_root = substr( $arg, 14 );
	}
}
require $addon_root . '/src/Services/Shipping/Adapters/YSPaynowAdapter.php';
require $addon_root . '/src/Shipping/Paynow/YSPaynowStatusCallback.php';
require $addon_root . '/src/Shipping/Paynow/YSPaynowPickupCompletion.php';

$links = class_exists( Link::class );
gate_check( '用的是真的 YS CART 物流歷程', str_ends_with( str_replace( '\\', '/', (string) ( new ReflectionClass( Pipeline::class ) )->getFileName() ), '/src/Services/Shipping/YSShippingPipelineService.php' ) );

/** 一張等待出貨的貨到付款超商訂單；$history 是已經寫好的物流歷程。 */
function s_seed( string $state, array $history = [], string $status = 'awaiting_ship' ): FlowDb {
	$db = gate_seed( 'paynow', null );
	$db->orders[7]  = array_replace( $db->orders[7], [
		'status' => $status, 'shipping_method_id' => 'ys_ec_paynow_ship_711', 'shipping_status' => $state, 'tracking_number' => 'P-7', 'cvs_store_id' => '012345',
		'shipping_status_detail' => json_encode( [ 'history' => $history, 'pipeline' => $state, 'updated_at' => '2026-12-01 09:00:00' ] ), 'shipping_updated_at' => '2026-12-01 09:00:00', 'created_at' => '2026-12-01 08:00:00',
	] );
	$db->labels[17] = array_replace( $db->labels[17], [ 'shipping_method' => 'ys_ec_paynow_ship_711', 'logistics_subtype' => '01', 'cvs_payment_no' => '000PAY-7', 'status' => 'label_created', 'status_code' => '', 'status_detail' => '', 'tracking_number' => 'P-7' ] );
	Native::$fault = ''; Native::$last = null; Native::$on_lookup = null; Native::$before_label_cas = null;
	$GLOBALS['flow_adapter_fault'] = false;
	Order::forget( 7 );
	return $db;
}
/** 一則貨態通知；同樣的內容就是 PayNow 重送。 */
function s_notify( FlowDb $db, string $code, string $lnum = 'P-7', string $orderno = 'M-7' ): int {
	$strings = static fn ( array $row ): array => array_map( static fn ( $v ) => is_int( $v ) || is_float( $v ) ? (string) $v : $v, $row );
	$logs    = [];
	foreach ( $db->logs as $row ) { $logs[ $row['idempotency_key'] ] = $row; }
	Native::$seed = [ 'db' => $db, 'order' => $strings( $db->orders[7] ), 'labels' => array_map( $strings, $db->labels ), 'logs' => $logs ];
	return Callback::handle( new WP_REST_Request( [ 'orderno' => $orderno, 'OriginOrderno' => 'S-7', 'LogisticNumber' => $lnum, 'PayNowLogisticCode' => $code, 'Detail_Status_Description' => '貨態 ' . $code, 'paymentno' => '000PAY-7', 'StoreDate' => '20261201', 'StoreTime' => '090000' ] ) )->status;
}
/** @return list<array{0:string,1:string,2:string}> 每個狀態事件的 [從, 到, 來源] */
function s_events(): array { return array_map( static fn ( array $call ): array => [ $call['from'], $call['to'], $call['source'] ], Events::$calls ); }
function s_actions( FlowDb $db, string $action ): int { return count( array_filter( $db->logs, static fn ( array $row ): bool => $row['action'] === $action ) ); }
/** @return list<string> 每一次物流進度發布的目標 */
function s_published(): array { return array_map( static fn ( array $hook ): string => (string) $hook[1][1], array_values( array_filter( $GLOBALS['flow_hooks'], static fn ( array $hook ): bool => 'ys_ec_pipeline_state_advanced' === $hook[0] ) ) ); }
/** @return list<array{0:string,1:string,2:string}> 每一筆物流歷程的 [從, 到, 發布狀態] */
function s_history( FlowDb $db ): array { return array_map( static fn ( array $row ): array => [ $row['from'], $row['to'], $row['hook_state'] ?? '' ], json_decode( $db->orders[7]['shipping_status_detail'], true )['history'] ?? [] ); }
function s_last_code( FlowDb $db ): string { return (string) ( json_decode( $db->orders[7]['shipping_status_detail'], true )['paynow_last']['PayNowLogisticCode'] ?? '' ); }

const BEFORE_UPGRADE = [ 'from' => 'preparing', 'to' => 'in_transit', 'reason' => 'webhook_paynow', 'extra' => [ 'label_id' => 17, 'raw_carrier_status' => '0101', 'event_id' => 'bbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbb' ], 'time' => '2026-12-01 09:00:00', 'hook_state' => 'published' ];
$silent = 'shipping_progress_silent';
$mailed = 'shipping_progress';
if ( $links ) {
	$silent = \YangSheep\Ecommerce\Services\Order\YSOrderStatusSets::SHIPPING_PROGRESS_SILENT_EVENT_SOURCE;
	$mailed = \YangSheep\Ecommerce\Services\Order\YSOrderStatusSets::SHIPPING_PROGRESS_EVENT_SOURCE;
}
$moved_status = $links ? 'shipped' : 'awaiting_ship';

// ── A 升級前就在配送中，同樣進度的通知
$db = s_seed( 'in_transit', [ BEFORE_UPGRADE ] );
$rc = s_notify( $db, '4060' );
gate_check( 'A 同樣進度的通知來了，訂單' . ( $links ? '改成運送中' : '狀態不動' ), 200 === $rc && $moved_status === $db->orders[7]['status'] );
gate_check( 'A 這種補正不寄信', ( $links ? [ [ 'awaiting_ship', 'shipped', $silent ] ] : [] ) === s_events() );
gate_check( 'A 物流歷程不多一筆，也不再發布', [ [ 'preparing', 'in_transit', 'published' ] ] === s_history( $db ) && [] === s_published() );
gate_check( 'A 這則通知的代碼有記在訂單上', '4060' === s_last_code( $db ) && '4060' === $db->labels[17]['status_code'] );
$events = s_events(); $logs = count( $db->logs );
$rc = [ s_notify( $db, '4060' ), s_notify( $db, '4060' ) ];
gate_check( 'A 重送兩次：沒有多一個狀態事件、沒有多一筆訂單紀錄', [ 200, 200 ] === $rc && $events === s_events() && $logs === count( $db->logs ) );
s_notify( $db, '300' );
gate_check( 'A 同樣進度的另一則：訂單狀態只改過一次', $events === s_events() && $moved_status === $db->orders[7]['status'] );

// ── B 升級前已經收過的通知，重送時補上
$db = s_seed( 'in_transit', [ BEFORE_UPGRADE ], 'shipped' );
s_notify( $db, '4060' );
$db->orders[7]['status'] = 'awaiting_ship';
$db->logs = array_values( array_filter( $db->logs, static fn ( array $row ): bool => Callback::ACTION === $row['action'] ) );
Events::$calls = [];
Order::forget( 7 );
$rc = s_notify( $db, '4060' );
gate_check( 'B 升級前收過的通知重送：訂單' . ( $links ? '改成運送中，不寄信' : '狀態不動' ), 200 === $rc && $moved_status === $db->orders[7]['status'] && ( $links ? [ [ 'awaiting_ship', 'shipped', $silent ] ] : [] ) === s_events() );
gate_check( 'B 收據還是一份', 1 === s_actions( $db, Callback::ACTION ) );

// ── C 剛出門
$db = s_seed( 'preparing' );
$rc = s_notify( $db, '0101' );
gate_check( 'C 剛出門：訂單' . ( $links ? '改成運送中，一個寄信的狀態事件' : '狀態不動' ), 200 === $rc && $moved_status === $db->orders[7]['status'] && ( $links ? [ [ 'awaiting_ship', 'shipped', $mailed ] ] : [] ) === s_events() );
gate_check( 'C 發布一次，物流歷程標成已發布', [ 'in_transit' ] === s_published() && [ [ 'preparing', 'in_transit', 'published' ] ] === s_history( $db ) );
$events = s_events();
s_notify( $db, '0101' ); s_notify( $db, '0101' ); s_notify( $db, '4060' );
gate_check( 'C 重送兩次、再來一則同樣進度：發布、狀態事件都還是一次', [ 'in_transit' ] === s_published() && $events === s_events() );

// ── D 接著到店、取貨
$rc = [ s_notify( $db, '5000' ), s_notify( $db, '5000' ) ];
gate_check( 'D 到店：再發布一次，訂單狀態沒有再改', [ 200, 200 ] === $rc && [ 'in_transit', 'arrived_at_store' ] === s_published() && $events === s_events() );
$rc = [ s_notify( $db, '8000' ), s_notify( $db, '8000' ), s_notify( $db, '8000' ) ];
gate_check( 'D 取貨並重送兩次：訂單完成一次，付款時間記好', [ 200, 200, 200 ] === $rc && 'completed' === $db->orders[7]['status'] && null !== $db->orders[7]['paid_at'] && 1 === count( array_filter( s_events(), static fn ( array $event ): bool => 'completed' === $event[1] ) ) );
gate_check( 'D 三個進度各發布一次，完成的紀錄一筆', [ 'in_transit', 'arrived_at_store', 'delivered' ] === s_published() && 1 === s_actions( $db, 'shipping_delivery_completion' ) );

// ── E YS CART 接手時丟例外
$db = s_seed( 'preparing' );
$GLOBALS['flow_adapter_fault'] = true;
$rc = s_notify( $db, '0101' );
gate_check( 'E 剛出門時丟例外：回 503 讓 PayNow 重送', 503 === $rc );
gate_check( 'E 已寫好的物流歷程、物流單、收據都還在', 'in_transit' === $db->orders[7]['shipping_status'] && [ [ 'preparing', 'in_transit', 'pending' ] ] === s_history( $db ) && 'in_transit' === $db->labels[17]['status'] && 1 === s_actions( $db, Callback::ACTION ) );
gate_check( 'E 這時還沒有發布、沒有改訂單狀態', [] === s_published() && [] === s_events() );
$GLOBALS['flow_adapter_fault'] = false;
$rc = [ s_notify( $db, '0101' ), s_notify( $db, '0101' ) ];
gate_check( 'E 重送補得上：發布一次' . ( $links ? '、改成運送中並寄信一次' : '' ), [ 200, 200 ] === $rc && [ 'in_transit' ] === s_published() && $moved_status === $db->orders[7]['status'] && ( $links ? [ [ 'awaiting_ship', 'shipped', $mailed ] ] : [] ) === s_events() );
$db = s_seed( 'in_transit', [ BEFORE_UPGRADE ] );
$GLOBALS['flow_adapter_fault'] = true;
$rc = s_notify( $db, '4060' );
gate_check( 'E 進度沒變時丟例外：回 503，通知內容已經寫好', 503 === $rc && '4060' === s_last_code( $db ) && 1 === s_actions( $db, Callback::ACTION ) && [] === s_events() );
$GLOBALS['flow_adapter_fault'] = false;
$rc = s_notify( $db, '4060' );
gate_check( 'E 進度沒變的重送也補得上', 200 === $rc && $moved_status === $db->orders[7]['status'] && ( $links ? 1 : 0 ) === count( s_events() ) );

// ── F 店家改回等待出貨
$db = s_seed( 'preparing' );
s_notify( $db, '0101' );
$db->orders[7]['status'] = 'awaiting_ship';
Order::forget( 7 );
$events = s_events();
s_notify( $db, '4060' ); s_notify( $db, '0101' );
gate_check( 'F 店家改回等待出貨：同一次出貨不再自動改', 'awaiting_ship' === $db->orders[7]['status'] && $events === s_events() );

// ── G 已經換了新的物流單
$db = s_seed( 'preparing' );
s_notify( $db, '100' );
$db->labels[17]['is_cancelled'] = 1;
$db->labels[18] = array_replace( $db->labels[17], [ 'id' => 18, 'merchant_trade_no' => 'M-8', 'provider_trade_no' => 'P-8', 'is_cancelled' => 0, 'created_at' => '2026-12-11 01:00:00' ] );
$logs = count( $db->logs );
$rc   = s_notify( $db, '100' );
gate_check( 'G 舊物流單的通知重送：照舊回收到，沒有多寫訂單紀錄', 200 === $rc && $logs === count( $db->logs ) );

// ── H 從正式站複製過來的站
if ( class_exists( \YangSheep\Ecommerce\Services\Shipping\YSShippingStatusSyncCloneCutoff::class ) ) {
	$GLOBALS['flow_site_state'] = 'merchant_site_clone';
	$db = s_seed( 'preparing' );
	$rc = [ s_notify( $db, '0101' ), s_notify( $db, '4060' ), s_notify( $db, '0101' ), s_notify( $db, '8000' ), s_notify( $db, '8000' ) ];
	gate_check( 'H 複製站：物流進度照記，訂單狀態不動，沒有狀態事件', [ 200, 200, 200, 200, 200 ] === $rc && 'delivered' === $db->orders[7]['shipping_status'] && 'awaiting_ship' === $db->orders[7]['status'] && [] === s_events() );
	unset( $GLOBALS['flow_site_state'] );
}

gate_check( '資料庫替身沒有收到不認得的查詢', [] === PaymentNoHarness::$diagnostics );
echo 'BOUNDARY callback=ACTUAL pickup=ACTUAL pipeline=ACTUAL order_status_link=' . ( $links ? 'ACTUAL' : 'ABSENT' ) . ' completion=ACTUAL model=ACTUAL db=FINITE outbox=RECORDING' . "\n";
gate_summary();
