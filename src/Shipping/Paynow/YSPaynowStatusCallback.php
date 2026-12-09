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

	public static function handle( \WP_REST_Request $request ): \WP_REST_Response {
		if ( ! Plugin::is_callback_processing_enabled() ) {
			YSLogger::info( 'paynow_shipping', 'PayNow 物流未啟用，已接收並忽略貨態通知。' );
			return self::reply( 200 );
		}

		$query  = $request->get_query_params();
		$token  = $query['token'] ?? null;
		$stored = YSPaynowCredentials::status_token();
		if ( ! is_string( $token ) || '' === $stored || '' === $token || ! hash_equals( $stored, $token ) ) {
			YSLogger::warning( 'paynow_shipping', 'PayNow 貨態通知驗證失敗。' );
			return self::reply( 403 );
		}

		$fields = self::fields( $request );
		if ( null === $fields || '' === $fields['orderno'] || '' === $fields['LogisticNumber'] || '' === $fields['PayNowLogisticCode'] ) {
			return self::reply( 400 );
		}
		// 不記錄完整網址、token、API 密碼或原始請求。
		YSLogger::info( 'paynow_shipping', '已接收通過驗證的 PayNow 貨態通知。' );
		// WordPress 時區／翻譯可觸發外部 filter；先在交易外準備，交易內只走固定 native SQL。
		$now     = current_time( 'mysql' );
		$message = sprintf( __( 'PayNow 貨態更新：物流代碼 %1$s，狀態 %2$s。', 'ys-cart-paynow' ), $fields['PayNowLogisticCode'], $fields['Detail_Status_Description'] );

		global $wpdb;
		$db = $wpdb;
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
			if ( ! self::schema_ready( $tx, $orders, $labels, $logs ) ) {
				throw new \RuntimeException( 'schema_unavailable' );
			}

			$lookup = self::read( $tx, "SELECT /* paynow_label_lookup */ * FROM `{$labels}` WHERE provider = 'paynow' AND CAST(merchant_trade_no AS BINARY) = CAST(? AS BINARY) AND CAST(provider_trade_no AS BINARY) = CAST(? AS BINARY) LIMIT 2", 'ss', [ $fields['orderno'], $fields['LogisticNumber'] ] );
			if ( 1 !== count( $lookup ) ) {
				$tx->rollback();
				return self::reply( 403 );
			}
			$order_id = (int) $lookup[0]['order_id'];
			$order_rows = self::read( $tx, "SELECT /* paynow_order_lock */ id, shipping_provider, shipping_method_id, shipping_status, shipping_status_detail, tracking_number FROM `{$orders}` WHERE id = ? FOR UPDATE", 'i', [ $order_id ] );
			$facts = array_merge( [ 'label_id' => (string) $lookup[0]['id'] ], $fields );
			$meta  = self::encode( $facts );
			$key   = hash( 'sha256', $meta );
			$seen  = self::receipt( $tx, $logs, $order_id, $key );
			if ( [] !== $seen ) {
				if ( 1 !== count( $seen ) || ! self::same_meta( $seen[0]['meta'] ?? null, $facts ) || ! $tx->commit()->success ) {
					throw new \RuntimeException( 'receipt_unproven' );
				}
				// 此事件早已處理；之後換單或取消不能令舊事件重新施作。
				// 具備 pending 管理的核心可核對真 history，補發尚未完成的 hook。
				YSOrder::forget( $order_id );
				if ( [] !== $order_rows && method_exists( YSShippingPipelineService::class, 'recover_pending_hook' ) ) {
					YSShippingPipelineService::recover_pending_hook( $order_id, $key, true );
				}
				return self::reply( 200 );
			}
			$label_rows = self::read( $tx, "SELECT /* paynow_label_lock */ * FROM `{$labels}` WHERE order_id = ? AND is_cancelled = 0 AND status <> 'cancelled' ORDER BY id DESC LIMIT 1 FOR UPDATE", 'i', [ $order_id ] );
			$order = $order_rows[0] ?? null;
			$label = $label_rows[0] ?? null;
			if ( ! is_array( $order ) || ! is_array( $label ) || ! self::bound( $order, $label, $lookup[0], $fields ) ) {
				$tx->rollback();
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
				$extra = [ 'label_id' => (int) $label['id'], 'raw_carrier_status' => $fields['PayNowLogisticCode'], 'event_id' => $key ];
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
				$detail['paynow_last'] = $fields;
				$encoded = self::encode( $detail );
				$tracking = '' !== $fields['paymentno'] ? $fields['paymentno'] : (string) ( $order['tracking_number'] ?? '' );
				// 狀態與原 detail 必須同時吻合；最新有效物流單亦必須仍是同一張。
				$sql = "UPDATE /* paynow_order_cas */ `{$orders}` SET shipping_status = ?, shipping_status_detail = ?, shipping_updated_at = ?, tracking_number = ? WHERE id = ? AND CAST(`shipping_status` AS BINARY) <=> CAST(? AS BINARY) AND CAST(`shipping_status_detail` AS BINARY) <=> CAST(? AS BINARY) AND CAST(shipping_method_id AS BINARY) = CAST(? AS BINARY) AND CAST(shipping_provider AS BINARY) <=> CAST(? AS BINARY) AND NOT EXISTS (SELECT 1 FROM `{$labels}` newer WHERE newer.order_id = ? AND newer.id > ? AND newer.is_cancelled = 0 AND newer.status <> 'cancelled')";
				self::write( $tx, $sql, 'ssssissssii', [ $target, $encoded, $now, $tracking, $order_id, $raw, $detail_raw, $order['shipping_method_id'], $order['shipping_provider'] ?? null, $order_id, (int) $label['id'] ] );
				$label_status = match ( $target ) {
					YSShippingPipelineState::PREPARING => 'label_created',
					YSShippingPipelineState::ARRIVED_AT_STORE => 'arrived',
					default => $target,
				};
				$label_sql = "UPDATE /* paynow_label_cas */ `{$labels}` SET status = ?, status_code = ?, status_detail = ?, tracking_number = ?, status_updated_at = ?, updated_at = ? WHERE id = ? AND order_id = ? AND provider = 'paynow' AND CAST(merchant_trade_no AS BINARY) = CAST(? AS BINARY) AND CAST(provider_trade_no AS BINARY) = CAST(? AS BINARY) AND CAST(status AS BINARY) = CAST(? AS BINARY) AND is_cancelled = 0";
				self::write( $tx, $label_sql, 'ssssssiisss', [ $label_status, $fields['PayNowLogisticCode'], $meta, $tracking, $now, $now, (int) $label['id'], $order_id, $fields['orderno'], $fields['LogisticNumber'], $label['status'] ] );
				$after = self::read( $tx, "SELECT /* paynow_order_read */ shipping_status, shipping_status_detail, tracking_number FROM `{$orders}` WHERE id = ?", 'i', [ $order_id ] );
				$label_after = self::read( $tx, "SELECT /* paynow_label_read */ * FROM `{$labels}` WHERE id = ? AND order_id = ?", 'ii', [ (int) $label['id'], $order_id ] );
				if ( 1 !== count( $after ) || $target !== ( $after[0]['shipping_status'] ?? null ) || $encoded !== ( $after[0]['shipping_status_detail'] ?? null ) || $tracking !== ( $after[0]['tracking_number'] ?? null )
					|| 1 !== count( $label_after ) || ! self::bound( $order, $label_after[0], $label, $fields ) || $label_status !== ( $label_after[0]['status'] ?? null ) || $fields['PayNowLogisticCode'] !== ( $label_after[0]['status_code'] ?? null ) || $meta !== ( $label_after[0]['status_detail'] ?? null ) || $tracking !== ( $label_after[0]['tracking_number'] ?? null ) ) {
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
			if ( [] !== $hook ) {
				YSShippingPipelineService::publish_advance_hook( $hook );
			}
			return self::reply( 200 );
		} catch ( \Throwable $error ) {
			unset( $error );
			if ( null !== $tx && ! $tx->is_poisoned() ) {
				$tx->rollback();
			}
			// 原 session 可能已失權或 rollback 未能證實；不能再透過 wpdb 寫日誌。
			error_log( '[YS-EC] [warning] [paynow_shipping] PayNow 貨態通知尚未能確認持久寫入，請供應商重送。' );
			return self::reply( 503 );
		}
	}

	/** @return array<string,string>|null */
	private static function fields( \WP_REST_Request $request ): ?array {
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

	private static function schema_ready( $tx, string $orders, string $labels, string $logs ): bool {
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
		return 1 === count( $indexes ) && '0' === (string) ( $indexes[0]['NON_UNIQUE'] ?? '' ) && 'order_id,action,idempotency_key' === ( $indexes[0]['columns_list'] ?? '' );
	}

	private static function bound( array $order, array $label, array $expected, array $fields ): bool {
		return (string) ( $label['id'] ?? '' ) === (string) ( $expected['id'] ?? '' )
			&& (string) ( $label['order_id'] ?? '' ) === (string) ( $order['id'] ?? '' )
			&& 'paynow' === ( $label['provider'] ?? '' )
			&& in_array( $label['shipping_method'] ?? '', self::METHODS, true )
			&& $label['shipping_method'] === ( $order['shipping_method_id'] ?? '' )
			&& in_array( $order['shipping_provider'] ?? '', [ '', null, 'paynow' ], true )
			&& '0' === (string) ( $label['is_cancelled'] ?? '' ) && 'cancelled' !== ( $label['status'] ?? '' )
			&& $fields['orderno'] === ( $label['merchant_trade_no'] ?? null )
			&& $fields['LogisticNumber'] === ( $label['provider_trade_no'] ?? null );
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
