<?php

namespace YangSheep\YSCartPaynow\Shipping\Paynow;

defined( 'ABSPATH' ) || exit;

class YSPaynowShippingTcat extends YSPaynowShipping {
	protected string $id           = 'ys_ec_paynow_ship_tcat';
	protected string $title        = 'PayNow 黑貓宅配';
	protected string $type         = 'home';
	protected string $service_code = '36';

	public const TEMP_NORMAL  = 'normal';
	public const TEMP_CHILLED = 'chilled';
	public const TEMP_FROZEN  = 'frozen';

	private const TEMP_LABELS = [
		self::TEMP_NORMAL  => '常溫',
		self::TEMP_CHILLED => '冷藏',
		self::TEMP_FROZEN  => '冷凍',
	];

	private const TEMP_CODES = [
		self::TEMP_NORMAL  => '0001',
		self::TEMP_CHILLED => '0002',
		self::TEMP_FROZEN  => '0003',
	];

	/** 沒有存過運費時，各溫層收的基本運費。 */
	private const DEFAULT_BASE_FEES = [
		self::TEMP_NORMAL  => '100',
		self::TEMP_CHILLED => '150',
		self::TEMP_FROZEN  => '180',
	];

	/**
	 * 重量加價門檻（公斤）、每公斤加價、離島加價：沒有存過時的值。
	 * 核心把商品重量與收件地址交給 calculate_cost() 時才會加（訂閱的續約報價）；一般結帳只交商品小計，不會加，所以設定頁不放這三格。
	 */
	private const SURCHARGE_DEFAULTS = [
		'weight_surcharge_threshold' => '5',
		'weight_surcharge_per_kg'    => '15',
		'island_surcharge'           => '0',
	];

	/** 記號：「物流設置」的運費欄已經接手，欄裡的數字就是實收。1.1.24 以前那一欄存了什麼都不影響收費。 */
	private const BASE_FEE_TAKEN_OVER = 'base_fee_taken_over';

	public function calculate_cost( array $cart_items, array $address = [] ): float {
		$subtotal       = $this->calculate_subtotal( $cart_items );
		$free_threshold = $this->get_free_threshold();
		if ( $free_threshold > 0 && $subtotal >= $free_threshold ) {
			return $this->get_island_surcharge( $address );
		}

		$weight_surcharge = $this->calculate_weight_surcharge( $cart_items );
		$island_surcharge = $this->get_island_surcharge( $address );

		return round( $this->base_fee() + $weight_surcharge + $island_surcharge, 0 );
	}

	/**
	 * 沒有存過基本運費時的實收金額，核心「物流設置」也顯示這個數字。
	 * 以前直接存過這個溫層的運費（base_fee_normal／chilled／frozen）就是那個金額，沒有就用預設。
	 */
	public function default_base_fee( string $temperature = '' ): float {
		if ( ! isset( self::DEFAULT_BASE_FEES[ $temperature ] ) ) {
			$temperature = $this->get_current_temperature();
		}

		return round( (float) $this->get_option( 'base_fee_' . $temperature, self::DEFAULT_BASE_FEES[ $temperature ] ), 0 );
	}

	/**
	 * 「物流設置」那一格算數的金額；沒有存過或是空白時回 null，照 default_base_fee() 收。
	 *
	 * 還沒接手時（見 take_over_base_fee()），那一格的 0 是舊版畫面自己顯示出來的，不是店家要免運費；
	 * 直接存過目前溫層的運費時，實收的是那個金額。兩種也回 null，和接手後寫進去的金額相同，接手前後收的不會變。
	 */
	public function stored_base_fee(): ?float {
		$stored = $this->get_option( 'base_fee', null );
		if ( ! is_scalar( $stored ) || '' === trim( (string) $stored ) ) {
			return null;
		}
		if ( ! $this->base_fee_taken_over()
			&& ( (float) $stored <= 0 || null !== $this->get_option( 'base_fee_' . $this->get_current_temperature(), null ) ) ) {
			return null;
		}

		return (float) $stored;
	}

	/** 實收的基本運費。 */
	private function base_fee(): float {
		return $this->stored_base_fee() ?? $this->default_base_fee();
	}

	private function base_fee_taken_over(): bool {
		return '1' === (string) $this->get_option( self::BASE_FEE_TAKEN_OVER, '0' );
	}

	/**
	 * 升級時接手「物流設置」的運費欄，只做一次：存成 0、空白，或另外存過溫層運費的，把現在實收的金額寫進那一格；
	 * 填過大於 0 的留著。做完寫記號，之後店家填 0 就是 0。寫不進去、或別的請求剛好改了那一格時不寫記號，下次再做。
	 */
	public static function take_over_base_fee(): void {
		$method = new self();
		if ( $method->base_fee_taken_over() ) {
			return;
		}

		$store  = \YangSheep\Ecommerce\YSEcommerce::get_instance();
		$prefix = 'shipping_' . $method->id . '_';
		$stored = $method->get_option( 'base_fee', null );
		$fee    = (string) (int) $method->base_fee();
		if ( is_scalar( $stored ) && $fee !== (string) $stored ) {
			$written = method_exists( $store, 'compare_and_set_setting' )
				? 'written' === $store->compare_and_set_setting( $prefix . 'base_fee', (string) $stored, $fee )
				: false !== $store->update_setting( $prefix . 'base_fee', $fee );
			if ( ! $written ) {
				return;
			}
		}
		$store->update_setting( $prefix . self::BASE_FEE_TAKEN_OVER, '1' );
	}

	public function supports_cvs_selection(): bool {
		return false;
	}

	public function supports_cod(): bool {
		return true;
	}

	public function get_current_temperature(): string {
		$temp = $this->get_option( 'temperature', self::TEMP_NORMAL );

		return array_key_exists( $temp, self::TEMP_LABELS ) ? $temp : self::TEMP_NORMAL;
	}

	public function get_temperature_code( string $temperature = '' ): string {
		if ( '' === $temperature ) {
			$temperature = $this->get_current_temperature();
		}

		return self::TEMP_CODES[ $temperature ] ?? self::TEMP_CODES[ self::TEMP_NORMAL ];
	}

	/** 黑貓建單的 Weight：PayNow 設定頁的預設包裹重量，未填為 5 公斤（與參考實作相同）。 */
	public function get_parcel_weight(): string {
		$weight = trim( (string) $this->get_paynow_option( 'tcat_weight', '' ) );

		return '' === $weight ? '5' : $weight;
	}

	public static function get_temperature_labels(): array {
		return self::TEMP_LABELS;
	}

	public function get_settings_fields(): array {
		$fields = parent::get_settings_fields();
		$fields['base_fee']['default'] = (string) (int) $this->default_base_fee();

		$fields['temperature'] = [
			'type'    => 'select',
			'label'   => '預設溫層',
			'default' => self::TEMP_NORMAL,
			'options' => self::TEMP_LABELS,
			'desc'    => '此物流方法預設使用的宅配溫層。',
		];
		$fields['weight_surcharge_threshold'] = [
			'type'    => 'number',
			'label'   => '重量加價門檻（kg）',
			'default' => self::SURCHARGE_DEFAULTS['weight_surcharge_threshold'],
			'desc'    => '超過此重量後開始加收運費。',
		];
		$fields['weight_surcharge_per_kg'] = [
			'type'    => 'number',
			'label'   => '每公斤加價',
			'default' => self::SURCHARGE_DEFAULTS['weight_surcharge_per_kg'],
			'desc'    => '超過重量門檻後，每公斤加收的金額。',
		];
		$fields['island_surcharge'] = [
			'type'    => 'number',
			'label'   => '離島加價運費',
			'default' => self::SURCHARGE_DEFAULTS['island_surcharge'],
			'desc'    => '離島地址額外加收的運費。',
		];

		return $fields;
	}

	/** 重量加價門檻、每公斤加價、離島加價目前的值（沒有存過時是預設）。 */
	private function get_surcharge( string $option ): float {
		return (float) $this->get_option( $option, self::SURCHARGE_DEFAULTS[ $option ] );
	}

	private function calculate_weight_surcharge( array $cart_items ): float {
		$total_weight = $this->calculate_total_weight( $cart_items );
		$threshold    = $this->get_surcharge( 'weight_surcharge_threshold' );
		$per_kg       = $this->get_surcharge( 'weight_surcharge_per_kg' );

		if ( $total_weight <= $threshold || $per_kg <= 0 ) {
			return 0.0;
		}

		return ceil( $total_weight - $threshold ) * $per_kg;
	}

	private function get_island_surcharge( array $address ): float {
		if ( empty( $address ) ) {
			return 0.0;
		}

		$island_cities = [ '澎湖縣', '金門縣', '連江縣' ];
		$city          = (string) ( $address['city'] ?? '' );
		$is_island     = false;

		foreach ( $island_cities as $island ) {
			if ( str_contains( $city, $island ) ) {
				$is_island = true;
				break;
			}
		}

		if ( ! $is_island ) {
			$island_postcodes = [ '880', '881', '882', '883', '884', '885', '890', '891', '892', '893', '894', '209', '210', '211', '212' ];
			$postcode         = substr( (string) ( $address['postcode'] ?? '' ), 0, 3 );
			$is_island        = in_array( $postcode, $island_postcodes, true );
		}

		return $is_island ? $this->get_surcharge( 'island_surcharge' ) : 0.0;
	}
}
