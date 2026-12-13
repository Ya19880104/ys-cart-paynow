<?php

namespace YangSheep\YSCartPaynow\Shipping\Paynow;

defined( 'ABSPATH' ) || exit;

use YangSheep\Ecommerce\Shipping\YSShippingInterface;
use YangSheep\YSCartPaynow\Plugin;

abstract class YSPaynowShipping implements YSShippingInterface {
	protected string $id = '';
	protected string $title = '';
	protected string $type = 'cvs';
	protected string $service_code = '';


	public function get_id(): string {
		return $this->id;
	}

	public function get_title(): string {
		return $this->title;
	}

	public function get_provider(): string {
		return 'paynow';
	}

	public function get_type(): string {
		return $this->type;
	}

	public function get_service_code(): string {
		return $this->service_code;
	}

	/** 可選的後台作廢能力；不更動核心物流 interface。實際送出仍由 requester 重新核對。 */
	public function get_label_cancellation_capability(): array {
		return YSPaynowShippingRequester::cancellation_capability( $this->get_service_code() );
	}

	public function is_enabled(): bool {
		if ( class_exists( '\YangSheep\Ecommerce\Core\Provider\YSProviderLifecycleState' ) ) {
			return \YangSheep\Ecommerce\Core\Provider\YSProviderLifecycleState::is_method_enabled( 'shipping', $this->id, Plugin::manifest() );
		}

		return '1' === $this->get_option( 'enabled', '0' );
	}

	public function is_available( array $order_data ): bool {
		if ( ! $this->is_enabled() ) {
			return false;
		}

		if ( ! YSPaynowCredentials::ready() ) {
			return false;
		}

		$max_amount = (float) $this->get_option( 'max_amount', 0 );
		if ( $max_amount > 0 ) {
			$subtotal = $this->calculate_subtotal( $order_data['cart_items'] ?? [] );
			if ( $subtotal > $max_amount ) {
				return false;
			}
		}

		$max_weight = (float) $this->get_option( 'max_weight', 0 );
		if ( $max_weight > 0 ) {
			$total_weight = $this->calculate_total_weight( $order_data['cart_items'] ?? [] );
			if ( $total_weight > $max_weight ) {
				return false;
			}
		}

		return true;
	}

	public function get_free_threshold(): float {
		return (float) $this->get_option( 'free_threshold', 0 );
	}

	public function get_settings_fields(): array {
		return [
			'enabled'        => [
				'type'    => 'checkbox',
				'label'   => '啟用',
				'default' => '0',
			],
			'base_fee'       => [
				'type'    => 'number',
				'label'   => '基本運費',
				'default' => '60',
				'desc'    => '此物流方法的基本運費。',
			],
			'free_threshold' => [
				'type'    => 'number',
				'label'   => '免運門檻',
				'default' => '0',
				'desc'    => '訂單小計達此金額免運，0 表示不啟用。',
			],
			'max_amount'     => [
				'type'    => 'number',
				'label'   => '最高訂單金額',
				'default' => '0',
				'desc'    => '超過此金額不可使用，0 表示不限。',
			],
			'max_weight'     => [
				'type'    => 'number',
				'label'   => '最高重量（kg）',
				'default' => '0',
				'desc'    => '超過此重量不可使用，0 表示不限。',
			],
		];
	}

	public function supports_cod(): bool {
		return 'cvs' === $this->type;
	}

	public function get_supported_countries(): array {
		return [ 'TW' ];
	}

	public function get_user_account(): string { return YSPaynowCredentials::user_account(); }
	public function get_apicode(): string { return YSPaynowCredentials::apicode(); }
	public function get_api_base_url(): string { return YSPaynowCredentials::base_url(); }
	protected function is_testmode(): bool { return YSPaynowCredentials::testmode(); }

	protected function get_option( string $key, $default = '' ) {
		return \YangSheep\Ecommerce\YSEcommerce::get_instance()->get_setting( 'shipping_' . $this->id . '_' . $key, $default );
	}

	protected function get_paynow_option( string $key, $default = '' ) {
		return \YangSheep\Ecommerce\YSEcommerce::get_instance()->get_setting( 'shipping_paynow_' . $key, $default );
	}

	protected function calculate_total_weight( array $cart_items ): float {
		$total = 0.0;
		foreach ( $cart_items as $item ) {
			$total += (float) ( $item['weight'] ?? 0 ) * (int) ( $item['qty'] ?? $item['quantity'] ?? 1 );
		}

		return $total;
	}

	protected function calculate_subtotal( array $cart_items ): float {
		$subtotal = 0.0;
		foreach ( $cart_items as $item ) {
			// 核心結帳與物流卡片會用 line_total 傳入已核算的小計；這是整列金額，不能再乘數量。
			if ( isset( $item['line_total'] ) ) {
				$subtotal += (float) $item['line_total'];
				continue;
			}
			$price    = (float) ( $item['price'] ?? $item['unit_price'] ?? 0 );
			$quantity = (int) ( $item['qty'] ?? $item['quantity'] ?? 1 );
			$subtotal += $price * $quantity;
		}

		return $subtotal;
	}
}
