<?php

namespace YangSheep\YSCartPaynow\Shipping\Paynow;

defined( 'ABSPATH' ) || exit;

use YangSheep\Ecommerce\Models\YSOrder;

/**
 * 訂單頁「上次建立物流單失敗：{原因}」的原因補正（核心 3.0.2.1.3 起的 filter ys_ec_shipment_failure_reason）。
 *
 * 只處理用 PayNow 物流方式的建單紀錄：從外掛記錄（channel paynow_shipping、同一張訂單）找送出編號等於這次建單
 * merchant_trade_no 的最新一筆建單記錄，照記錄寫出 PayNow 回了什麼；1.1.15～1.1.19 的舊記錄格式也讀得懂。
 * 找不到記錄時，只把 1.1.14 與更早版本留下的固定字句換成事實說明，其他原因原樣回傳。
 * 只讀不寫；舊核心沒有這個 filter 時不會被呼叫，什麼都不變。
 */
class YSPaynowFailureReason {
	/** 1.1.14 與更早版本：PayNow 有回覆、但沒有確認建立成功時的字句（當時不記回覆內容）。 */
	private const LEGACY_UNCONFIRMED = 'PayNow 未確認物流單建立成功。';

	/** 1.1.19 與更早版本：連線失敗或 HTTP 不是 200 時的字句。 */
	private const LEGACY_NO_RESPONSE = 'PayNow 連線未完成，請核對物流單狀態後再操作。';

	/** 一張訂單最多看幾筆建單記錄（新到舊）。 */
	private const MAX_ROWS = 50;

	/**
	 * @param mixed $reason   核心整理過的原因字串。
	 * @param mixed $order_id 訂單 ID。
	 * @param mixed $attempt  核心的建單紀錄（物件；也接受陣列）。
	 * @return mixed 補正後的原因；不處理時原樣回傳。
	 */
	public static function filter( $reason, $order_id = 0, $attempt = null ) {
		if ( ! is_string( $reason ) ) { return $reason; }
		try {
			$order_id = is_int( $order_id ) || ( is_string( $order_id ) && ctype_digit( $order_id ) ) ? (int) $order_id : 0;
			$attempt = is_object( $attempt ) ? get_object_vars( $attempt ) : ( is_array( $attempt ) ? $attempt : null );
			if ( $order_id <= 0 || null === $attempt ) { return $reason; }
			$attempt_order = $attempt['order_id'] ?? null;
			if ( is_numeric( $attempt_order ) && (int) $attempt_order > 0 && (int) $attempt_order !== $order_id ) { return $reason; }
			if ( ! self::is_paynow( $order_id, $attempt ) ) { return $reason; }

			$trade_no = is_scalar( $attempt['merchant_trade_no'] ?? null ) ? trim( (string) $attempt['merchant_trade_no'] ) : '';
			$context = '' !== $trade_no ? self::latest_create_log( $order_id, $trade_no ) : null;
			if ( null !== $context ) {
				if ( 'created' === ( $context['reason'] ?? null ) ) { return $reason; }
				$message = is_string( $context['result_message'] ?? null ) ? trim( $context['result_message'] ) : '';
				if ( '' === $message ) { $message = YSPaynowShippingRequester::reply_message( self::with_legacy_fields( $context ) ); }
				return '' !== $message ? $message : $reason;
			}

			$note = is_scalar( $attempt['note'] ?? null ) ? (string) $attempt['note'] : '';
			foreach ( [ $note, $reason ] as $text ) {
				$text = trim( (string) preg_replace( '/^建立物流單失敗[:：]\s*/u', '', trim( $text ) ) );
				if ( self::LEGACY_UNCONFIRMED === $text ) { return __( 'PayNow 已收到建單請求並回覆，但當時的外掛版本沒有記下回覆內容。', 'ys-cart-paynow' ); }
				// 這句在舊版連線失敗與 HTTP 不是 200 時都會寫，沒有記錄就分不出是哪一種，兩種都寫出來。
				if ( self::LEGACY_NO_RESPONSE === $text ) { return __( 'PayNow 沒有回應，或回覆的 HTTP 狀態不是 200（當時的外掛版本沒有記下是哪一種）', 'ys-cart-paynow' ); }
			}
		} catch ( \Throwable $e ) {
			unset( $e );
		}
		return $reason;
	}

	/** 建單紀錄的物流方式是 PayNow 的四種之一（同貨態通知用的 METHODS）；紀錄沒寫方式才看供應商，兩個都沒寫才看訂單的物流方式。 */
	private static function is_paynow( int $order_id, array $attempt ): bool {
		$method = is_string( $attempt['shipping_method'] ?? null ) ? trim( $attempt['shipping_method'] ) : '';
		if ( '' !== $method ) { return in_array( $method, YSPaynowStatusCallback::METHODS, true ); }
		$provider = is_string( $attempt['provider'] ?? null ) ? trim( $attempt['provider'] ) : '';
		if ( '' !== $provider ) { return 'paynow' === strtolower( $provider ); }
		if ( ! class_exists( YSOrder::class ) ) { return false; }
		$order = YSOrder::find( $order_id );
		$method = is_object( $order ) && is_string( $order->shipping_method_id ?? null ) ? trim( $order->shipping_method_id ) : '';
		return in_array( $method, YSPaynowStatusCallback::METHODS, true );
	}

	/**
	 * 這張訂單送出編號為 $trade_no 的最新一筆建單記錄內容；沒有記錄表、查詢失敗或找不到都回 null。
	 * SQL 只用 prepare 帶入頻道、訂單 ID 與 message 開頭；送出編號在 PHP 比對（記錄的 context 是 JSON 欄位，資料庫讀回時格式會重排）。
	 */
	private static function latest_create_log( int $order_id, string $trade_no ): ?array {
		global $wpdb;
		if ( ! isset( $wpdb ) || ! is_object( $wpdb ) || ! defined( 'YS_ECOMMERCE_TABLE_PREFIX' ) ) { return null; }
		$table = $wpdb->prefix . YS_ECOMMERCE_TABLE_PREFIX . 'logs';
		$suppress = method_exists( $wpdb, 'suppress_errors' ) ? $wpdb->suppress_errors( true ) : null;
		try {
			if ( $table !== $wpdb->get_var( $wpdb->prepare( 'SHOW TABLES LIKE %s', $wpdb->esc_like( $table ) ) ) ) { return null; }
			// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- 表名由 $wpdb->prefix 與核心常數組成。
			$rows = $wpdb->get_results( $wpdb->prepare( "SELECT id, context FROM {$table} WHERE channel = %s AND order_id = %d AND message LIKE %s ORDER BY id DESC LIMIT " . self::MAX_ROWS, 'paynow_shipping', $order_id, $wpdb->esc_like( YSPaynowShippingRequester::CREATE_LOG_PREFIX ) . '%' ) );
		} finally {
			if ( null !== $suppress ) { $wpdb->suppress_errors( $suppress ); }
		}
		if ( ! is_array( $rows ) || '' !== (string) ( $wpdb->last_error ?? '' ) ) { return null; }
		foreach ( $rows as $row ) {
			$context = is_object( $row ) && is_string( $row->context ?? null ) ? json_decode( $row->context, true ) : null;
			if ( is_array( $context ) && is_scalar( $context['order_no'] ?? null ) && (string) $context['order_no'] === $trade_no ) { return $context; }
		}
		return null;
	}

	/** 1.1.15～1.1.19 的記錄沒有 response，把當時的 paynow_* 欄位與 numbers_present（只有有無）換成同樣的形狀。 */
	private static function with_legacy_fields( array $context ): array {
		if ( is_array( $context['response'] ?? null ) ) { return $context; }
		$fields = [];
		foreach ( [ 'paynow_status' => 'Status', 'paynow_error_msg' => 'ErrorMsg', 'paynow_error_code' => 'ErrorCode', 'paynow_return_msg' => 'ReturnMsg' ] as $legacy => $name ) {
			if ( is_scalar( $context[ $legacy ] ?? null ) ) { $fields[ $name ] = (string) $context[ $legacy ]; }
		}
		foreach ( is_array( $context['numbers_present'] ?? null ) ? $context['numbers_present'] : [] as $name => $present ) {
			if ( is_string( $name ) && true === $present ) { $fields[ $name ] = true; }
		}
		$context['response'] = $fields;
		return $context;
	}
}
