<?php
/**
 * PayNow 取貨／配達完成後自動完成訂單。
 *
 * 監聽核心既有的 `ys_ec_pipeline_state_advanced`（六參數）。只處理 PayNow 貨態回傳寫下、轉到 delivered 的事件，
 * 而且三份持久證據都要對得上：這張訂單的貨態收據（訂單紀錄，內容重算後等於事件代號）、訂單物流歷程裡同一筆轉換、
 * 目前仍有效的同一張 PayNow 物流單。訂單狀態只走核心狀態 CAS（YSOrder::transition_status），不設時間鎖，
 * 也不直接寫訂單狀態或付款時間；付款時間空白時由核心在同一次 CAS 補上。PayNow 回傳沒有取貨時間欄位
 * （StoreDate／StoreTime 是到店日期與時間），所以補上的是收到回傳、處理這筆通知的時間。
 *
 * 呼叫時物流狀態已經落盤；這裡任何失敗只記 warning，不丟例外，不影響物流狀態，也不擋其他監聽者。
 *
 * @package YangSheep\YSCartPaynow
 */

namespace YangSheep\YSCartPaynow\Shipping\Paynow;

use YangSheep\Ecommerce\Admin\YSOrderAdmin;
use YangSheep\Ecommerce\Models\YSOrder;
use YangSheep\Ecommerce\Utils\YSLogger;
use YangSheep\YSCartPaynow\Plugin;

defined( 'ABSPATH' ) || exit;

final class YSPaynowPickupCompletion {

	/** 取貨（超商）與配達（宅配）完成碼：轉接器對到 delivered 的代碼，也是 WC 版改成已完成的代碼。 */
	public const COMPLETION_CODES = [ '8000', '8500', '500' ];

	/** 可自動完成的核心「處理中類」狀態：已付款、還沒完成。舊值 paid 照核心列印自動改狀態的慣例不收。 */
	public const COMPLETABLE_STATUSES = [ 'processing', 'awaiting_ship', 'shipping', 'shipped' ];

	private const REASON       = 'webhook_paynow';
	private const DELIVERED    = 'delivered';
	private const COMPLETED    = 'completed';
	private const NOTE_ACTION  = 'paynow_pickup_completion';
	private const COD_GATEWAY  = 'ys_ec_cod';
	private const CAS_ATTEMPTS = 3;
	private const CHANNEL      = 'paynow_shipping';

	/**
	 * 參數照核心 dispatch 的順序：訂單、目標物流狀態、原物流狀態、原因、附加資料、事件代號。
	 * 參數不加型別：型別不符時直接略過，不讓 TypeError 擋到其他監聽者。
	 *
	 * @param mixed $order_id
	 * @param mixed $to
	 * @param mixed $from
	 * @param mixed $reason
	 * @param mixed $extra
	 * @param mixed $event_id
	 */
	public static function handle( $order_id, $to, $from = '', $reason = '', $extra = [], $event_id = '' ): void {
		unset( $from );
		// 別的物流商或不是取貨完成：不讀資料、不記錄。
		if ( self::REASON !== $reason || self::DELIVERED !== $to ) {
			return;
		}
		$order_id = is_int( $order_id ) ? $order_id : 0;
		try {
			self::complete( $order_id, is_array( $extra ) ? $extra : [], is_string( $event_id ) ? $event_id : '' );
		} catch ( \Throwable $error ) {
			// 核心改狀態後才發的其他掛鉤也可能丟例外，這時狀態可能已改；訊息不假設結果。
			self::log( 'warning', 'PayNow 取貨後自動完成訂單途中發生錯誤，請到訂單頁確認訂單狀態。', [ 'order_id' => $order_id, 'error' => get_class( $error ) ] );
		}
	}

	private static function complete( int $order_id, array $extra, string $event_id ): void {
		if ( ! Plugin::is_callback_processing_enabled() ) {
			return;
		}
		$code     = $extra['raw_carrier_status'] ?? null;
		$label_id = $extra['label_id'] ?? null;
		if ( $order_id <= 0 || 1 !== preg_match( '/\A[a-f0-9]{64}\z/', $event_id ) || ( $extra['event_id'] ?? null ) !== $event_id
			|| ! is_string( $code ) || ! in_array( $code, self::COMPLETION_CODES, true ) || ! is_int( $label_id ) || $label_id <= 0 ) {
			self::log( 'info', 'PayNow 取貨通知沒有可核對的事件資料，沒有自動完成訂單。', [ 'order_id' => $order_id ] );
			return;
		}
		if ( ! defined( 'YS_ECOMMERCE_TABLE_PREFIX' ) || ! method_exists( YSOrder::class, 'transition_status' ) || ! method_exists( YSOrderAdmin::class, 'log_order_event_once' ) ) {
			self::log( 'info', 'YS CART 核心版本不支援取貨後自動完成訂單，訂單狀態沒有變更。', [ 'order_id' => $order_id ] );
			return;
		}

		global $wpdb;
		$context = [ 'order_id' => $order_id, 'event_id' => $event_id, 'code' => $code ];
		$facts   = self::receipt_facts( $wpdb, $order_id, $event_id );
		if ( null === $facts || $facts['label_id'] !== (string) $label_id || $facts['PayNowLogisticCode'] !== $code ) {
			self::log( 'info', 'PayNow 取貨通知對不上這張訂單的貨態收據，沒有自動完成訂單。', $context );
			return;
		}

		for ( $attempt = 1; $attempt <= self::CAS_ATTEMPTS; ++$attempt ) {
			// 每一輪都重讀並重新核對物流證據；狀態 CAS 輸了就照新狀態再判斷，不覆寫、不等待。
			YSOrder::forget( $order_id );
			$order = YSOrder::find( $order_id );
			if ( ! is_object( $order ) || ! self::is_paynow_order( $order ) ) {
				self::log( 'info', '訂單不存在或不是 PayNow 物流，沒有自動完成。', $context );
				return;
			}
			if ( ! self::delivered_by_event( $order, $event_id, $label_id, $code ) || ! self::label_is_current( $wpdb, $order, $label_id, $facts ) ) {
				self::log( 'info', 'PayNow 取貨通知已不是這張訂單目前的物流狀態或物流單，沒有自動完成。', $context );
				return;
			}

			$status = is_string( $order->status ?? null ) ? $order->status : '';
			if ( ! in_array( $status, self::COMPLETABLE_STATUSES, true ) ) {
				// 已是訂單完成時用中性句：同一事件重送剛好撞上前一次正在完成時，留下的這一句才不會被讀成「這次沒處理」。
				$message = self::COMPLETED === $status
					? sprintf( 'PayNow 回傳顧客已取貨（物流代碼 %1$s），訂單已是「%2$s」。', $code, self::status_label( $status ) )
					: sprintf( 'PayNow 回傳顧客已取貨（物流代碼 %1$s），訂單目前是「%2$s」，所以不變更訂單狀態。', $code, self::status_label( $status ) );
				self::note( $order_id, $event_id, $code, $label_id, $status, $status, $message );
				return;
			}

			$paid = self::has_paid_at( $order );
			if ( ! $paid && ! self::collects_on_delivery( $order ) ) {
				self::note( $order_id, $event_id, $code, $label_id, $status, $status, sprintf( 'PayNow 回傳顧客已取貨（物流代碼 %s），但這張預付訂單沒有付款時間，所以不自動完成；請確認收款後再手動改狀態。', $code ) );
				return;
			}

			$outcome = YSOrder::transition_status( $order_id, $status, self::COMPLETED );
			if ( YSOrder::TRANSITION_WON === $outcome ) {
				YSOrder::forget( $order_id );
				$after   = YSOrder::find( $order_id );
				$message = sprintf( 'PayNow 回傳顧客已取貨（物流代碼 %1$s），訂單自動改為「%2$s」。', $code, self::status_label( self::COMPLETED ) );
				if ( ! $paid && is_object( $after ) && self::has_paid_at( $after ) ) {
					$message .= '貨到付款已記錄付款時間。';
				}
				self::note( $order_id, $event_id, $code, $label_id, $status, self::COMPLETED, $message );
				self::log( 'info', 'PayNow 取貨後已自動完成訂單。', $context + [ 'from' => $status ] );
				return;
			}
			if ( YSOrder::TRANSITION_LOST !== $outcome ) {
				self::log( 'warning', 'PayNow 取貨後自動完成訂單沒有寫入成功，訂單狀態沒有變更，請手動確認。', $context + [ 'from' => $status ] );
				return;
			}
		}
		self::log( 'warning', 'PayNow 取貨後自動完成訂單一直遇到同時改動，訂單狀態沒有變更，請手動確認。', $context );
	}

	/**
	 * 讀這次事件的貨態收據，照回傳處理的欄位順序重組後重算雜湊，必須等於事件代號。
	 * 收據欄是 JSON 型別時資料庫會重排鍵與空白，所以比的是重組後的內容，不是原字串。
	 *
	 * @return array<string,string>|null 對不上回 null；讀取失敗丟例外。
	 */
	private static function receipt_facts( $db, int $order_id, string $event_id ): ?array {
		$table = self::table( $db, 'order_logs' );
		$rows  = self::read( $db, $db->prepare( "SELECT /* paynow_pickup_receipt */ id, meta FROM `{$table}` WHERE order_id = %d AND action = %s AND idempotency_key = %s LIMIT 2", $order_id, YSPaynowStatusCallback::ACTION, $event_id ) );
		$raw   = $rows[0]['meta'] ?? null;
		if ( 1 !== count( $rows ) || ! is_string( $raw ) || strlen( $raw ) > 8192 ) {
			return null;
		}
		$decoded = json_decode( $raw, true, 16 );
		$keys    = array_merge( [ 'label_id' ], YSPaynowStatusCallback::FIELDS );
		if ( ! is_array( $decoded ) || count( $decoded ) !== count( $keys ) ) {
			return null;
		}
		$facts = [];
		foreach ( $keys as $key ) {
			if ( ! is_string( $decoded[ $key ] ?? null ) ) {
				return null;
			}
			$facts[ $key ] = $decoded[ $key ];
		}
		$encoded = wp_json_encode( $facts, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES );
		return is_string( $encoded ) && hash_equals( $event_id, hash( 'sha256', $encoded ) ) ? $facts : null;
	}

	/** 與回傳處理相同：PayNow 物流方式，物流商欄是 PayNow 或舊單的空值。 */
	private static function is_paynow_order( object $order ): bool {
		return in_array( $order->shipping_method_id ?? null, YSPaynowStatusCallback::METHODS, true )
			&& in_array( $order->shipping_provider ?? null, [ '', null, 'paynow' ], true );
	}

	/** 訂單現在仍是 delivered，而且物流歷程裡恰好一筆是這個事件、由 PayNow 回傳寫下、同一張物流單與代碼。 */
	private static function delivered_by_event( object $order, string $event_id, int $label_id, string $code ): bool {
		$raw = $order->shipping_status_detail ?? null;
		if ( self::DELIVERED !== ( $order->shipping_status ?? null ) || ! is_string( $raw ) || strlen( $raw ) > 262144 ) {
			return false;
		}
		$detail  = json_decode( $raw, true, 64 );
		$history = is_array( $detail ) ? ( $detail['history'] ?? null ) : null;
		if ( ! is_array( $history ) ) {
			return false;
		}
		$matches = 0;
		$valid   = false;
		foreach ( $history as $entry ) {
			$extra = is_array( $entry ) ? ( $entry['extra'] ?? null ) : null;
			if ( ! is_array( $extra ) || $event_id !== ( $extra['event_id'] ?? null ) ) {
				continue;
			}
			++$matches;
			$valid = self::DELIVERED === ( $entry['to'] ?? null ) && self::REASON === ( $entry['reason'] ?? null )
				&& $label_id === ( $extra['label_id'] ?? null ) && $code === ( $extra['raw_carrier_status'] ?? null );
		}
		return 1 === $matches && $valid;
	}

	/** 這張訂單目前最新的有效物流單（與回傳處理同一個查法）就是收據上的那一張，而且已是 delivered。 */
	private static function label_is_current( $db, object $order, int $label_id, array $facts ): bool {
		$table = self::table( $db, 'shipping_labels' );
		$rows  = self::read( $db, $db->prepare( "SELECT /* paynow_pickup_label */ * FROM `{$table}` WHERE order_id = %d AND is_cancelled = 0 AND status <> 'cancelled' ORDER BY id DESC LIMIT 1", (int) ( $order->id ?? 0 ) ) );
		$label = $rows[0] ?? null;
		return is_array( $label )
			&& (string) $label_id === (string) ( $label['id'] ?? '' )
			&& (string) ( $order->id ?? '' ) === (string) ( $label['order_id'] ?? '' )
			&& 'paynow' === ( $label['provider'] ?? null )
			&& ( $order->shipping_method_id ?? null ) === ( $label['shipping_method'] ?? null )
			&& '0' === (string) ( $label['is_cancelled'] ?? '' )
			&& self::DELIVERED === ( $label['status'] ?? null )
			&& $facts['orderno'] === ( $label['merchant_trade_no'] ?? null )
			&& $facts['LogisticNumber'] === ( $label['provider_trade_no'] ?? null );
	}

	/** 與建立物流單相同：先看履約快照的收款方式，沒有再看付款方式是不是貨到付款。 */
	private static function collects_on_delivery( object $order ): bool {
		$snapshot = $order->fulfillment_snapshot ?? null;
		if ( is_array( $snapshot ) && 2 === ( $snapshot['snapshot_version'] ?? null ) ) {
			$snapshot = $snapshot['shipping'] ?? null;
		}
		$mode = is_array( $snapshot ) && is_array( $snapshot['service'] ?? null ) ? ( $snapshot['service']['collection_mode'] ?? null ) : null;
		if ( 'collect' === $mode || 'prepaid' === $mode ) {
			return 'collect' === $mode;
		}
		return self::COD_GATEWAY === ( $order->payment_method ?? null ) || self::COD_GATEWAY === ( $order->gateway_id ?? null );
	}

	/** 與核心退款判斷相同：非空白、非全零的付款時間。 */
	private static function has_paid_at( object $order ): bool {
		$paid_at = $order->paid_at ?? null;
		return is_string( $paid_at ) && '' !== trim( $paid_at ) && '0000-00-00 00:00:00' !== $paid_at;
	}

	/** 狀態名稱用核心的 get_status_label()；核心表內沒有的舊值 paid 補中文名，其他沒有名稱的照原字。 */
	private static function status_label( string $status ): string {
		$label = method_exists( YSOrder::class, 'get_status_label' ) ? (string) YSOrder::get_status_label( $status ) : $status;
		if ( 'paid' === $status && 'paid' === $label ) {
			$label = '已付款';
		}
		return '' !== $label ? $label : '未知';
	}

	/** 同一事件只寫一筆訂單紀錄（核心以訂單、動作、事件代號唯一）。 */
	private static function note( int $order_id, string $event_id, string $code, int $label_id, string $from, string $to, string $message ): void {
		$written = YSOrderAdmin::log_order_event_once( $order_id, self::NOTE_ACTION, $event_id, [
			'status_from' => '' !== $from ? $from : null,
			'status_to'   => '' !== $to ? $to : null,
			'message'     => $message,
			'actor'       => 'system',
			'actor_id'    => 0,
			'meta'        => [ 'event_id' => $event_id, 'logistic_code' => $code, 'label_id' => $label_id ],
		] );
		if ( ! $written ) {
			self::log( 'warning', 'PayNow 取貨後的訂單紀錄沒有寫入。', [ 'order_id' => $order_id, 'event_id' => $event_id ] );
		}
	}

	private static function table( $db, string $name ): string {
		$table = ( is_object( $db ) ? (string) ( $db->prefix ?? '' ) : '' ) . YS_ECOMMERCE_TABLE_PREFIX . $name;
		if ( 1 !== preg_match( '/\A[a-zA-Z0-9_]+\z/D', $table ) ) {
			throw new \RuntimeException( 'table_invalid' );
		}
		return $table;
	}

	/** @return list<array<string,mixed>> */
	private static function read( $db, $sql ): array {
		if ( ! is_object( $db ) || ! is_string( $sql ) || '' === $sql ) {
			throw new \RuntimeException( 'read_unavailable' );
		}
		$db->last_error = '';
		$rows = $db->get_results( $sql, ARRAY_A );
		if ( '' !== (string) ( $db->last_error ?? '' ) || ! is_array( $rows ) ) {
			throw new \RuntimeException( 'read_failed' );
		}
		return $rows;
	}

	/** 只記訂單編號、事件代號與物流代碼，不記回傳網址、token 或個資。 */
	private static function log( string $level, string $message, array $context ): void {
		try {
			if ( ! class_exists( YSLogger::class ) ) {
				return;
			}
			if ( 'warning' === $level ) {
				YSLogger::warning( self::CHANNEL, $message, $context );
			} else {
				YSLogger::info( self::CHANNEL, $message, $context );
			}
		} catch ( \Throwable $error ) {
			unset( $error );
		}
	}
}
