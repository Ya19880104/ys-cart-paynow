<?php
/**
 * PayNow 貨態通知：驗證、物流單繫結、狀態 CAS 與持久事件紀錄。
 *
 * @package YangSheep\YSCartPaynow
 */

namespace YangSheep\YSCartPaynow\Shipping\Paynow;

use YangSheep\Ecommerce\Enums\YSShippingPipelineState;
use YangSheep\Ecommerce\Models\YSOrder;
use YangSheep\Ecommerce\Services\Database\YSMysqliNativeSqlDriver;
use YangSheep\Ecommerce\Services\Database\YSNativeTransactionTransport;
use YangSheep\Ecommerce\Services\Shipping\YSShippingPipelineService;
use YangSheep\Ecommerce\Utils\YSLogger;
use YangSheep\YSCartPaynow\Plugin;
use YangSheep\YSCartPaynow\Services\Shipping\Adapters\YSPaynowAdapter;

defined( 'ABSPATH' ) || exit;

final class YSPaynowStatusCallback {

	// 取貨完成處理（YSPaynowPickupCompletion）以同一份收據動作、物流方式與欄位順序核對持久收據，所以公開。
	public const ACTION = 'paynow_shipping_status';
	public const METHODS = [ 'ys_ec_paynow_ship_711', 'ys_ec_paynow_ship_family', 'ys_ec_paynow_ship_hilife', 'ys_ec_paynow_ship_tcat' ];
	public const FIELDS = [ 'orderno', 'OriginOrderno', 'PayNowLogisticCode', 'Detail_Status_Description', 'paymentno', 'StoreDate', 'StoreTime', 'LogisticNumber' ];
	public const PAYMENT_METHODS = [ 'ys_ec_paynow_ship_711' => '01', 'ys_ec_paynow_ship_family' => '03', 'ys_ec_paynow_ship_hilife' => '05', 'ys_ec_paynow_ship_tcat' => '36' ];
	public const PAYMENT_RECEIPT_VERSION = 'paynow-paymentno-v1';
	public const PAYMENT_RECEIPT_KEYS = [ 'label_id', 'orderno', 'OriginOrderno', 'PayNowLogisticCode', 'Detail_Status_Description', 'paymentno', 'StoreDate', 'StoreTime', 'receipt_version', 'vendor_logistic_number_present', 'vendor_optional_fields_mask', 'binding_provenance', 'bound_provider', 'bound_shipping_method', 'bound_logistics_subtype', 'bound_merchant_trade_no', 'bound_provider_trade_no', 'bound_paymentno' ];

	public static function handle( \WP_REST_Request $request ): \WP_REST_Response {
		if ( ! Plugin::is_callback_processing_enabled() ) {
			YSLogger::info( 'paynow_shipping', 'PayNow 物流未啟用，已接收並忽略貨態通知。' );
			return self::reply( 200 );
		}

		$query  = $request->get_query_params();
		$token  = $query['token'] ?? null;
		$stored = YSPaynowCredentials::status_token();
		if ( ! is_string( $token ) || '' === $stored || '' === $token || ! hash_equals( $stored, $token ) ) {
			if ( null !== Plugin::check_failed_callback_verification( 'paynow_status_callback' ) ) { return self::reply( 429 ); }
			if ( null === $token || '' === $token ) {
				$reason = 'token_missing';
			} elseif ( ! is_string( $token ) ) {
				$reason = 'invalid_type';
			} elseif ( '' === $stored ) {
				$reason = 'token_not_configured';
			} else {
				$reason = 'token_mismatch';
			}
			YSLogger::warning( 'paynow_shipping', 'PayNow 貨態通知驗證失敗。', [ 'stage' => 'query_token', 'reason' => $reason ] );
			return self::reply( 403 );
		}

		$shape = null;
		$fields = self::fields( $request, $shape );
		$payment_bound = is_array( $shape ) && false === $shape['logistic_number_present'];
		if ( null === $fields || '' === $fields['orderno'] || ( ! $payment_bound && '' === $fields['LogisticNumber'] ) || '' === $fields['PayNowLogisticCode'] ) {
			YSLogger::warning( 'paynow_shipping', 'PayNow 貨態通知欄位不完整或格式不符。', [ 'stage' => 'payload_validation', 'reason' => 'required_fields_missing_or_invalid' ] );
			return self::reply( 400 );
		}
		// 不記錄完整網址、token、API 密碼或原始請求。
		YSLogger::info( 'paynow_shipping', '已接收通過驗證的 PayNow 貨態通知。' );
		// WordPress 時區／翻譯可觸發外部 filter；先在交易外準備，交易內只走固定 native SQL。
		$now     = current_time( 'mysql' );
		$message = sprintf( __( 'PayNow 貨態更新：物流代碼 %1$s，狀態 %2$s。', 'ys-cart-paynow' ), $fields['PayNowLogisticCode'], $fields['Detail_Status_Description'] );

		global $wpdb;
		$db = $wpdb;
		$completion_service = '\YangSheep\Ecommerce\Services\Shipping\YSShippingDeliveryCompletion';
		$completion_scope = class_exists( $completion_service ) ? $completion_service::capture_source_scope( $db ) : null;
		$tx = null;
		try {
			$prefix = is_object( $db ) ? (string) ( $db->prefix ?? '' ) . YS_ECOMMERCE_TABLE_PREFIX : '';
			if ( '' === $prefix || 1 !== preg_match( '/\A[a-zA-Z0-9_]+\z/D', $prefix )
				|| ! class_exists( YSMysqliNativeSqlDriver::class ) || ! class_exists( YSNativeTransactionTransport::class )
				|| ! class_exists( YSOrder::class ) || ! class_exists( YSShippingPipelineService::class ) ) {
				return self::reply( 503 );
			}
			// 借用已開啟的原 handle；不依 wpdb 類名判斷，也不觸發連線或透明重連。
			$property = ( new \ReflectionObject( $db ) )->getProperty( 'dbh' );
			$driver   = YSMysqliNativeSqlDriver::from_handle( $property->getValue( $db ) );
			if ( null === $driver ) {
				return self::reply( 503 );
			}
			$tx = YSNativeTransactionTransport::admit( $driver, bin2hex( random_bytes( 32 ) ) );
			if ( null === $tx || ! $tx->begin()->success ) {
				return self::reply( 503 );
			}
			$orders = $prefix . 'orders';
			$labels = $prefix . 'shipping_labels';
			$logs   = $prefix . 'order_logs';
			if ( ! self::schema_ready( $tx, $orders, $labels, $logs, $payment_bound ) ) {
				throw new \RuntimeException( 'schema_unavailable' );
			}

			// C2C 2.5 貨態欄表沒有 LogisticNumber。只有原 body 真正缺這個鍵時，才核對已落盤的雙編號；不先篩掉取消單或空供方編號來製造唯一性。
			$lookup = $payment_bound
				? self::read( $tx, "SELECT /* paynow_paymentno_lookup */ * FROM `{$labels}` WHERE provider = 'paynow' AND CAST(merchant_trade_no AS BINARY) = CAST(? AS BINARY) AND CAST(cvs_payment_no AS BINARY) = CAST(? AS BINARY) LIMIT 2", 'ss', [ $fields['orderno'], $fields['paymentno'] ] )
				: self::read( $tx, "SELECT /* paynow_label_lookup */ * FROM `{$labels}` WHERE provider = 'paynow' AND CAST(merchant_trade_no AS BINARY) = CAST(? AS BINARY) AND CAST(provider_trade_no AS BINARY) = CAST(? AS BINARY) LIMIT 2", 'ss', [ $fields['orderno'], $fields['LogisticNumber'] ] );
			if ( 1 !== count( $lookup ) ) {
				// 沒有物流單：可能是核心已經放掉的那次建單（店家按「重新建立物流單」或物流商明確拒絕，沒有物流單）。
				// 讀取失敗會丟例外走 503，不會回 200；沒有建單紀錄表的舊核心照舊 403。
				$attempt = ! $payment_bound && 0 === count( $lookup ) ? self::released_attempt( $tx, $prefix . 'shipping_label_attempts', $fields['orderno'] ) : null;
				// 交易確定收掉才寫記錄（記錄走同一個資料庫連線）。
				if ( empty( $tx->rollback()->success ) ) { return self::reply( 403 ); }
				if ( null !== $attempt ) {
					self::log_unapplied( 'info', 'released_attempt', __( 'PayNow 貨態通知的訂單編號是這張訂單已經放掉、沒有物流單的那次建單，只記錄，不更新訂單與目前的物流單。', 'ys-cart-paynow' ), $fields, (int) ( $attempt['order_id'] ?? 0 ), '' );
					return self::reply( 200 );
				}
				self::log_unapplied( 'warning', 'unknown_label', __( 'PayNow 貨態通知找不到對應的物流單，沒有更新任何訂單。', 'ys-cart-paynow' ), $fields, 0, '' );
				return self::reply( 403 );
			}
			if ( $payment_bound && ! self::payment_label( $lookup[0], $fields ) ) {
				return self::reply( ! empty( $tx->rollback()->success ) ? 403 : 503 );
			}
			$order_id = (int) $lookup[0]['order_id'];
			$order_rows = self::read( $tx, "SELECT /* paynow_order_lock */ id, shipping_provider, shipping_method_id, shipping_status, shipping_status_detail, tracking_number FROM `{$orders}` WHERE id = ? FOR UPDATE", 'i', [ $order_id ] );
			$facts = $payment_bound ? self::payment_facts( $fields, $lookup[0], $shape['optional_mask'] ) : array_merge( [ 'label_id' => (string) $lookup[0]['id'] ], $fields );
			$meta  = self::encode( $facts );
			$key   = hash( 'sha256', $meta );
			$seen  = self::receipt( $tx, $logs, $order_id, $key );
			if ( [] !== $seen ) {
				if ( 1 !== count( $seen ) || ! self::same_meta( $seen[0]['meta'] ?? null, $facts ) ) {
					throw new \RuntimeException( 'receipt_unproven' );
				}
				$current = self::core_settles_events() ? self::current_progress( $tx, $labels, $order_rows[0] ?? null, $lookup[0], $fields, $payment_bound ) : null;
				if ( ! $tx->commit()->success ) {
					throw new \RuntimeException( 'receipt_unproven' );
				}
				// 此事件早已處理；之後換單或取消不能令舊事件重新施作。
				// 具備 pending 管理的核心可核對真 history，補發尚未完成的 hook。
				YSOrder::forget( $order_id );
				$recovered = null;
				if ( [] !== $order_rows && method_exists( YSShippingPipelineService::class, 'recover_pending_hook' ) ) {
					$recovered = YSShippingPipelineService::recover_pending_hook( $order_id, $key, true );
				}
				// 這次沒有補發的（先前發過，或進度沒變、沒有轉換可發）：還是目前的進度就請核心再看一次訂單狀態。
				if ( null !== $current && in_array( $recovered['status'] ?? '', [ 'already_published', 'not_found' ], true ) ) {
					self::settle_in_core( $order_id, $current, self::event_extra( $lookup[0], $fields, $key ), false );
				}
				self::resume_completion( $order_id, $key, $db, $completion_scope );
				return self::reply( 200 );
			}
			$order = $order_rows[0] ?? null;
			$label = self::current_label( $tx, $labels, $order_id );
			if ( ! is_array( $order ) || ! is_array( $label ) || ! self::bound( $order, $label, $lookup[0], $fields, $payment_bound ) ) {
				// 物流重新建立＝放掉舊單：已取消或已被新物流單取代的舊單，回呼只記錄、回 OK，不改訂單、不改目前的物流單。
				$released = self::released( $lookup[0], $label );
				if ( empty( $tx->rollback()->success ) ) { return self::reply( 403 ); }
				if ( $released ) {
					self::log_unapplied( 'info', 'released_label', __( 'PayNow 貨態通知是已取消或已重新建立的舊物流單，只記錄，不更新訂單與目前的物流單。', 'ys-cart-paynow' ), $fields, $order_id, is_array( $label ) ? (string) ( $label['merchant_trade_no'] ?? '' ) : '' );
					return self::reply( 200 );
				}
				return self::reply( 403 );
			}

			$adapter = new YSPaynowAdapter();
			$raw     = $order['shipping_status'] ?? null;
			$from    = in_array( $raw, YSShippingPipelineState::all_states(), true ) ? $raw : ( $adapter->map_to_pipeline_state( (string) $raw ) ?? YSShippingPipelineState::ORDER_PLACED );
			$target  = $adapter->map_to_pipeline_state( $fields['PayNowLogisticCode'] );
			$type    = 'ys_ec_paynow_ship_tcat' === $label['shipping_method'] ? 'home' : 'cvs';
			$advance = null !== $target && ( $target === $from || $adapter->can_transition( $from, $target, $type ) );
			$hook    = [];
			if ( $advance ) {
				$detail_raw = $order['shipping_status_detail'] ?? null;
				if ( is_string( $detail_raw ) && strlen( $detail_raw ) > 262144 ) {
					throw new \RuntimeException( 'detail_too_large' );
				}
				$detail     = null === $detail_raw || '' === $detail_raw ? [] : json_decode( $detail_raw, true, 64, JSON_THROW_ON_ERROR );
				if ( ! is_array( $detail ) || ( isset( $detail['history'] ) && ! is_array( $detail['history'] ) ) ) {
					throw new \RuntimeException( 'detail_invalid' );
				}
				$extra = self::event_extra( $label, $fields, $key );
				if ( $from !== $target ) {
					$transition = [ 'from' => $from, 'to' => $target, 'reason' => 'webhook_paynow', 'extra' => $extra, 'time' => $now ];
					if ( method_exists( YSShippingPipelineService::class, 'recover_pending_hook' ) ) {
						$transition['hook_state'] = 'pending';
					}
					$detail['history'][] = $transition;
					$hook = [ 'order_id' => $order_id, 'from' => $from, 'to' => $target, 'reason' => 'webhook_paynow', 'extra' => $extra, 'event_id' => $key ];
				}
				$detail['pipeline']   = $target;
				$detail['updated_at'] = $now;
				$detail['paynow_last'] = $payment_bound ? $facts : $fields;
				$encoded = self::encode( $detail );
				$tracking = '' !== $fields['paymentno'] ? $fields['paymentno'] : (string) ( $order['tracking_number'] ?? '' );
				// 狀態與原 detail 必須同時吻合；最新有效物流單亦必須仍是同一張。
				// CAS 的目前單判斷沿用相同日期／id 順序，避免只改 SELECT 後仍被較大 id 的舊單擋住。
				$sql = "UPDATE /* paynow_order_cas */ `{$orders}` SET shipping_status = ?, shipping_status_detail = ?, shipping_updated_at = ?, tracking_number = ? WHERE id = ? AND CAST(`shipping_status` AS BINARY) <=> CAST(? AS BINARY) AND CAST(`shipping_status_detail` AS BINARY) <=> CAST(? AS BINARY) AND CAST(shipping_method_id AS BINARY) = CAST(? AS BINARY) AND CAST(shipping_provider AS BINARY) <=> CAST(? AS BINARY) AND NOT EXISTS (SELECT 1 FROM `{$labels}` newer_label INNER JOIN `{$labels}` current_label ON current_label.order_id = newer_label.order_id WHERE newer_label.order_id = ? AND current_label.id = ? AND newer_label.is_cancelled = 0 AND newer_label.status <> 'cancelled' AND ((newer_label.created_at IS NOT NULL AND current_label.created_at IS NULL) OR newer_label.created_at > current_label.created_at OR (newer_label.created_at <=> current_label.created_at AND newer_label.id > current_label.id)))";
				self::write( $tx, $sql, 'ssssissssii', [ $target, $encoded, $now, $tracking, $order_id, $raw, $detail_raw, $order['shipping_method_id'], $order['shipping_provider'] ?? null, $order_id, (int) $label['id'] ] );
				$label_status = match ( $target ) {
					YSShippingPipelineState::PREPARING => 'label_created',
					YSShippingPipelineState::ARRIVED_AT_STORE => 'arrived',
					default => $target,
				};
				$label_sql = "UPDATE /* paynow_label_cas */ `{$labels}` SET status = ?, status_code = ?, status_detail = ?, tracking_number = ?, status_updated_at = ?, updated_at = ? WHERE id = ? AND order_id = ? AND provider = 'paynow' AND CAST(merchant_trade_no AS BINARY) = CAST(? AS BINARY) AND CAST(provider_trade_no AS BINARY) = CAST(? AS BINARY) AND CAST(status AS BINARY) = CAST(? AS BINARY) AND is_cancelled = 0";
				$label_values = [ $label_status, $fields['PayNowLogisticCode'], $meta, $tracking, $now, $now, (int) $label['id'], $order_id, $fields['orderno'], $payment_bound ? $facts['bound_provider_trade_no'] : $fields['LogisticNumber'], $label['status'] ];
				$label_types = 'ssssssiisss';
				if ( $payment_bound ) {
					$label_sql .= ' AND CAST(shipping_method AS BINARY) = CAST(? AS BINARY) AND CAST(logistics_subtype AS BINARY) = CAST(? AS BINARY) AND CAST(cvs_payment_no AS BINARY) = CAST(? AS BINARY)';
					array_push( $label_values, $facts['bound_shipping_method'], $facts['bound_logistics_subtype'], $facts['bound_paymentno'] );
					$label_types .= 'sss';
				}
				self::write( $tx, $label_sql, $label_types, $label_values );
				$after = self::read( $tx, "SELECT /* paynow_order_read */ shipping_status, shipping_status_detail, tracking_number FROM `{$orders}` WHERE id = ?", 'i', [ $order_id ] );
				$label_after = self::read( $tx, "SELECT /* paynow_label_read */ * FROM `{$labels}` WHERE id = ? AND order_id = ?", 'ii', [ (int) $label['id'], $order_id ] );
				if ( 1 !== count( $after ) || $target !== ( $after[0]['shipping_status'] ?? null ) || $encoded !== ( $after[0]['shipping_status_detail'] ?? null ) || $tracking !== ( $after[0]['tracking_number'] ?? null )
					|| 1 !== count( $label_after ) || ! self::bound( $order, $label_after[0], $label, $fields, $payment_bound ) || $label_status !== ( $label_after[0]['status'] ?? null ) || $fields['PayNowLogisticCode'] !== ( $label_after[0]['status_code'] ?? null ) || $meta !== ( $label_after[0]['status_detail'] ?? null ) || $tracking !== ( $label_after[0]['tracking_number'] ?? null ) ) {
					throw new \RuntimeException( 'projection_unproven' );
				}
			}

			// 未知或倒序貨態也持久留存，不能借此覆寫已完成／已退回狀態。
			self::write( $tx, "INSERT /* paynow_receipt_insert */ INTO `{$logs}` (order_id, action, status_from, status_to, message, actor, meta, idempotency_key) VALUES (?, ?, ?, ?, ?, 'system', ?, ?)", 'issssss', [ $order_id, self::ACTION, $from, $advance ? $target : $from, $message, $meta, $key ] );
			$receipt = self::receipt( $tx, $logs, $order_id, $key );
			if ( 1 !== count( $receipt ) || ! self::same_meta( $receipt[0]['meta'] ?? null, $facts ) ) {
				throw new \RuntimeException( 'receipt_unproven' );
			}
			if ( ! $tx->commit()->success ) {
				// COMMIT 結果不明不可宣稱成功；下次會以持久 receipt 判斷是否已完成。
				return self::reply( 503 );
			}
			YSOrder::forget( $order_id );
			if ( $advance && self::core_settles_events() ) {
				self::settle_in_core( $order_id, $target, $extra, [] !== $hook );
			} elseif ( [] !== $hook ) {
				YSShippingPipelineService::publish_advance_hook( $hook );
			}
			if ( [] === $hook || class_exists( '\YangSheep\Ecommerce\Services\Shipping\YSShippingDeliveryCompletion' ) ) {
				self::resume_completion( $order_id, $key, $db, $completion_scope );
			}
			return self::reply( 200 );
		} catch ( \Throwable $error ) {
			unset( $error );
			if ( null !== $tx && ! $tx->is_poisoned() ) {
				$tx->rollback();
			}
			// 原 session 可能已失權或 rollback 未能證實；不能再透過 wpdb 寫日誌。
			error_log( '[YS-EC] [warning] [paynow_shipping] PayNow 貨態通知這次沒有處理完成，已回覆 503 讓 PayNow 重送。' );
			return self::reply( 503 );
		}
	}

	/** 核心的 advance() 能不能認出已經寫在物流歷程裡的同一個事件（3.0.2 起，和補發入口同一版加入）。不能就照舊只請它發布。 */
	private static function core_settles_events(): bool {
		return method_exists( YSShippingPipelineService::class, 'advance' ) && method_exists( YSShippingPipelineService::class, 'recover_pending_hook' );
	}

	/** 物流歷程上這個事件的附加資料；交給核心時要完全相同，核心才認得出是同一筆。 */
	private static function event_extra( array $label, array $fields, string $key ): array {
		return [ 'label_id' => (int) $label['id'], 'raw_carrier_status' => $fields['PayNowLogisticCode'], 'event_id' => $key ];
	}

	/**
	 * 訂單、物流單、收據都寫好之後，帶同一個事件代號交給核心：進度剛改變的由核心發布；進度沒變的，訂單還停在等待出貨時由核心補正。
	 * 核心不會再寫一次進度。核心丟例外、或讀不到剛寫好的那一筆時往外丟：回 503，PayNow 重送時從同一個事件接著做。
	 */
	private static function settle_in_core( int $order_id, string $target, array $extra, bool $changed ): void {
		$result = YSShippingPipelineService::advance( $order_id, $target, 'webhook_paynow', $extra );
		if ( $changed && ( ! isset( $result['hook_published'] ) || isset( $result['hook_publish_status'] ) ) ) {
			throw new \RuntimeException( 'advance_unconfirmed' );
		}
	}

	/** 重送的通知講的還是訂單目前的物流進度、目前的物流單時，回那個進度；不是就回 null。 */
	private static function current_progress( $tx, string $labels, ?array $order, array $bound_label, array $fields, bool $payment_bound ): ?string {
		$target = ( new YSPaynowAdapter() )->map_to_pipeline_state( $fields['PayNowLogisticCode'] );
		if ( null === $order || null === $target || $target !== ( $order['shipping_status'] ?? null ) ) {
			return null;
		}
		$label = self::current_label( $tx, $labels, (int) $order['id'] );
		return null !== $label && self::bound( $order, $label, $bound_label, $fields, $payment_bound ) ? $target : null;
	}

	/** 訂單目前的物流單。與核心相同：建立時間優先、同時間以 id 決勝，NULL 視為最舊。 */
	private static function current_label( $tx, string $labels, int $order_id ): ?array {
		return self::read( $tx, "SELECT /* paynow_label_lock */ * FROM `{$labels}` WHERE order_id = ? AND is_cancelled = 0 AND status <> 'cancelled' ORDER BY created_at DESC, id DESC LIMIT 1 FOR UPDATE", 'i', [ $order_id ] )[0] ?? null;
	}

	/** 已提交收據的觀察可續辦完成訂單；同狀態回傳不偽造 pipeline 轉換，重送也不重做狀態效果。 */
	private static function resume_completion( int $order_id, string $event_id, object $verified_db, ?array $source_scope ): void {
		if ( class_exists( YSPaynowPickupCompletion::class ) ) {
			YSPaynowPickupCompletion::observe_committed_callback( $order_id, $event_id, $verified_db, $source_scope );
		}
	}

	/** @return array<string,string>|null */
	private static function fields( \WP_REST_Request $request, ?array &$shape = null ): ?array {
		if ( strlen( $request->get_body() ) > 65536 ) {
			return null;
		}
		$input = $request->get_body_params();
		if ( empty( $input ) ) {
			$input = $request->get_json_params();
		}
		if ( empty( $input ) ) {
			// 參考實作：表單參數為空時（text/plain、未帶型別），原始內容先試 JSON，再試表單字串。
			$input = self::raw_body_fields( (string) $request->get_body() );
		}
		if ( ! is_array( $input ) ) {
			return null;
		}
		$shape = [ 'logistic_number_present' => array_key_exists( 'LogisticNumber', $input ), 'optional_mask' => ( array_key_exists( 'StoreDate', $input ) ? 1 : 0 ) | ( array_key_exists( 'StoreTime', $input ) ? 2 : 0 ) ];
		if ( ! $shape['logistic_number_present'] ) {
			foreach ( [ 'orderno', 'OriginOrderno', 'PayNowLogisticCode', 'Detail_Status_Description', 'paymentno' ] as $required ) {
				if ( ! array_key_exists( $required, $input ) || ! is_string( $input[ $required ] ) ) { return null; }
			}
			foreach ( [ 'orderno', 'PayNowLogisticCode', 'paymentno' ] as $identity ) {
				if ( '' === $input[ $identity ] || sanitize_text_field( $input[ $identity ] ) !== $input[ $identity ] ) { return null; }
			}
		}
		$fields = [];
		foreach ( self::FIELDS as $key ) {
			$value = $input[ $key ] ?? '';
			if ( ! is_string( $value ) && ! is_int( $value ) ) {
				return null;
			}
			if ( strlen( (string) $value ) > ( 'Detail_Status_Description' === $key ? 2000 : 100 ) ) {
				return null;
			}
			$fields[ $key ] = sanitize_text_field( (string) $value );
		}
		return $fields;
	}

	/** @return array<mixed>|null */
	private static function raw_body_fields( string $body ): ?array {
		if ( '' === $body ) {
			return null;
		}
		$json = json_decode( $body, true, 16 );
		if ( JSON_ERROR_NONE === json_last_error() && is_array( $json ) ) {
			return $json;
		}
		$parsed = [];
		parse_str( $body, $parsed );
		return [] === $parsed ? null : $parsed;
	}

	private static function schema_ready( $tx, string $orders, string $labels, string $logs, bool $payment_bound = false ): bool {
		$rows = self::read( $tx, 'SELECT /* paynow_schema */ TABLE_NAME, ENGINE FROM information_schema.TABLES WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME IN (?, ?, ?)', 'sss', [ $orders, $labels, $logs ] );
		$found = [];
		foreach ( $rows as $row ) {
			if ( 'innodb' !== strtolower( (string) ( $row['ENGINE'] ?? '' ) ) ) {
				return false;
			}
			$found[] = $row['TABLE_NAME'] ?? '';
		}
		sort( $found );
		$expected = [ $orders, $labels, $logs ];
		sort( $expected );
		if ( $found !== $expected ) {
			return false;
		}
		$indexes = self::read( $tx, "SELECT /* paynow_unique */ NON_UNIQUE, GROUP_CONCAT(COLUMN_NAME ORDER BY SEQ_IN_INDEX SEPARATOR ',') AS columns_list FROM information_schema.STATISTICS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = ? AND INDEX_NAME = 'uk_order_event_idempotency' GROUP BY INDEX_NAME, NON_UNIQUE HAVING COUNT(*) = 3 AND SUM(SUB_PART IS NOT NULL) = 0", 's', [ $logs ] );
		if ( 1 !== count( $indexes ) || '0' !== (string) ( $indexes[0]['NON_UNIQUE'] ?? '' ) || 'order_id,action,idempotency_key' !== ( $indexes[0]['columns_list'] ?? '' ) ) { return false; }
		if ( $payment_bound ) {
			$columns = self::read( $tx, "SELECT /* paynow_paymentno_columns */ COLUMN_NAME FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = ? AND COLUMN_NAME = 'cvs_payment_no'", 's', [ $labels ] );
			return 1 === count( $columns ) && 'cvs_payment_no' === ( $columns[0]['COLUMN_NAME'] ?? null );
		}
		return true;
	}

	private static function bound( array $order, array $label, array $expected, array $fields, bool $payment_bound = false ): bool {
		if ( $payment_bound ) {
			if ( ! self::payment_label( $label, $fields ) ) { return false; }
			foreach ( [ 'provider', 'shipping_method', 'logistics_subtype', 'merchant_trade_no', 'provider_trade_no', 'cvs_payment_no' ] as $field ) {
				if ( ( $label[ $field ] ?? null ) !== ( $expected[ $field ] ?? null ) ) { return false; }
			}
		}
		return (string) ( $label['id'] ?? '' ) === (string) ( $expected['id'] ?? '' )
			&& (string) ( $label['order_id'] ?? '' ) === (string) ( $order['id'] ?? '' )
			&& 'paynow' === ( $label['provider'] ?? '' )
			&& in_array( $label['shipping_method'] ?? '', self::METHODS, true )
			&& $label['shipping_method'] === ( $order['shipping_method_id'] ?? '' )
			&& in_array( $order['shipping_provider'] ?? '', [ '', null, 'paynow' ], true )
			&& '0' === (string) ( $label['is_cancelled'] ?? '' ) && 'cancelled' !== ( $label['status'] ?? '' )
			&& $fields['orderno'] === ( $label['merchant_trade_no'] ?? null )
			&& ( $payment_bound || $fields['LogisticNumber'] === ( $label['provider_trade_no'] ?? null ) );
	}

	/** Stored identities are server evidence, never inserted into the vendor LogisticNumber field. */
	private static function payment_label( array $label, array $fields ): bool {
		$method = $label['shipping_method'] ?? null;
		return is_string( $method ) && isset( self::PAYMENT_METHODS[ $method ] )
			&& self::PAYMENT_METHODS[ $method ] === ( $label['logistics_subtype'] ?? null )
			&& 'paynow' === ( $label['provider'] ?? null )
			&& is_string( $label['provider_trade_no'] ?? null ) && '' !== $label['provider_trade_no'] && strlen( $label['provider_trade_no'] ) <= 100
			&& sanitize_text_field( $label['provider_trade_no'] ) === $label['provider_trade_no']
			&& $fields['orderno'] === ( $label['merchant_trade_no'] ?? null )
			&& $fields['paymentno'] === ( $label['cvs_payment_no'] ?? null )
			&& is_string( $label['id'] ?? null ) && ctype_digit( $label['id'] ) && (int) $label['id'] > 0;
	}

	private static function payment_facts( array $fields, array $label, int $optional_mask ): array {
		return [ 'label_id' => $label['id'], 'orderno' => $fields['orderno'], 'OriginOrderno' => $fields['OriginOrderno'], 'PayNowLogisticCode' => $fields['PayNowLogisticCode'], 'Detail_Status_Description' => $fields['Detail_Status_Description'], 'paymentno' => $fields['paymentno'], 'StoreDate' => $fields['StoreDate'], 'StoreTime' => $fields['StoreTime'], 'receipt_version' => self::PAYMENT_RECEIPT_VERSION, 'vendor_logistic_number_present' => false, 'vendor_optional_fields_mask' => $optional_mask, 'binding_provenance' => 'stored_cvs_payment_no', 'bound_provider' => 'paynow', 'bound_shipping_method' => $label['shipping_method'], 'bound_logistics_subtype' => $label['logistics_subtype'], 'bound_merchant_trade_no' => $label['merchant_trade_no'], 'bound_provider_trade_no' => $label['provider_trade_no'], 'bound_paymentno' => $label['cvs_payment_no'] ];
	}

	/** 回呼的物流單（用 orderno＋LogisticNumber 找到的那張）已取消，或這張訂單目前的物流單已經是另一張。 */
	private static function released( array $callback_label, $active_label ): bool {
		if ( '0' !== (string) ( $callback_label['is_cancelled'] ?? '' ) || 'cancelled' === ( $callback_label['status'] ?? '' ) ) { return true; }
		return ! is_array( $active_label ) || (string) ( $active_label['id'] ?? '' ) !== (string) ( $callback_label['id'] ?? '' );
	}

	/**
	 * 回呼的訂單編號在核心建單紀錄表（shipping_label_attempts）裡，最新一列是不是已經放掉的建單：
	 * provider 是 paynow、編號逐位元組相等的最新一列，state 是 terminal_failed、label_id 空或不大於 0、物流方式是 PayNow 四種之一。
	 * 條件同核心 PayUni 物流通知的判斷。只讀不鎖、不寫。是就回傳那一列，否則回 null；沒有這張表（舊核心）回 null。讀取失敗丟例外。
	 */
	private static function released_attempt( $tx, string $table, string $merchant_trade_no ): ?array {
		if ( [] === self::read( $tx, 'SELECT /* paynow_attempts_schema */ TABLE_NAME FROM information_schema.TABLES WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = ?', 's', [ $table ] ) ) {
			return null;
		}
		$rows = self::read( $tx, "SELECT /* paynow_released_attempt */ order_id, state, label_id, shipping_method FROM `{$table}` WHERE provider = 'paynow' AND CAST(merchant_trade_no AS BINARY) = CAST(? AS BINARY) ORDER BY id DESC LIMIT 1", 's', [ $merchant_trade_no ] );
		$row  = $rows[0] ?? null;
		if ( ! is_array( $row ) || 'terminal_failed' !== ( $row['state'] ?? null ) || ! in_array( $row['shipping_method'] ?? null, self::METHODS, true ) ) {
			return null;
		}
		$label_id = $row['label_id'] ?? null;
		return null === $label_id || ( is_numeric( $label_id ) && (int) $label_id <= 0 ) ? $row : null;
	}

	/** 沒有套用的回呼寫一筆外掛記錄：訂單編號、物流單號、物流代碼與狀態文字（回呼欄位沒有個資；不記網址與 token）。 */
	private static function log_unapplied( string $level, string $outcome, string $message, array $fields, int $order_id, string $active_order_no ): void {
		try {
			$context = [ 'event' => 'status_callback', 'outcome' => $outcome, 'order_id' => $order_id, 'order_no' => $fields['orderno'], 'logistic_number' => $fields['LogisticNumber'], 'paynow_logistic_code' => $fields['PayNowLogisticCode'], 'status_text' => function_exists( 'mb_substr' ) ? mb_substr( $fields['Detail_Status_Description'], 0, 200, 'UTF-8' ) : substr( $fields['Detail_Status_Description'], 0, 200 ) ];
			if ( '' !== $active_order_no ) { $context['active_order_no'] = $active_order_no; }
			if ( 'info' === $level ) { YSLogger::info( 'paynow_shipping', $message, $context ); } else { YSLogger::warning( 'paynow_shipping', $message, $context ); }
		} catch ( \Throwable $e ) {
			unset( $e );
		}
	}

	private static function receipt( $tx, string $table, int $order_id, string $key ): array {
		return self::read( $tx, "SELECT /* paynow_receipt_read */ id, meta FROM `{$table}` WHERE order_id = ? AND action = ? AND idempotency_key = ? FOR UPDATE", 'iss', [ $order_id, self::ACTION, $key ] );
	}

	private static function read( $tx, string $sql, string $types, array $values ): array {
		$result = $tx->prepared_read( $sql, $types, $values );
		if ( ! $result->success ) {
			throw new \RuntimeException( 'read_failed' );
		}
		return $result->rows;
	}

	private static function write( $tx, string $sql, string $types, array $values ): void {
		if ( ! $tx->prepared_write( $sql, $types, $values, 1 )->success ) {
			throw new \RuntimeException( 'cas_failed' );
		}
	}

	private static function same_meta( mixed $raw, array $facts ): bool {
		if ( ! is_string( $raw ) || strlen( $raw ) > 8192 ) {
			return false;
		}
		$decoded = json_decode( $raw, true, 16 );
		if ( ! is_array( $decoded ) ) {
			return false;
		}
		ksort( $decoded );
		ksort( $facts );
		return $decoded === $facts;
	}

	private static function encode( array $value ): string {
		$encoded = wp_json_encode( $value, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES );
		if ( ! is_string( $encoded ) ) {
			throw new \RuntimeException( 'encoding_failed' );
		}
		return $encoded;
	}

	private static function reply( int $status ): \WP_REST_Response {
		return new \WP_REST_Response( 200 === $status ? 'OK' : 'ERROR', $status, [ 'Content-Type' => 'text/plain; charset=utf-8' ] );
	}
}
