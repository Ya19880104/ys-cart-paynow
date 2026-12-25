<?php

namespace YangSheep\YSCartPaynow;

use YangSheep\Ecommerce\Api\Storefront\YSRequestParser;
use YangSheep\Ecommerce\Api\Storefront\YSRestAuth;
use YangSheep\Ecommerce\Api\Storefront\YSRestResponder;
use YangSheep\Ecommerce\Security\YSInboundPermission;
use YangSheep\Ecommerce\Shipping\YSShippingRegistry;
use YangSheep\Ecommerce\YSEcommerce;
use YangSheep\YSCartPaynow\Admin\PaynowSettings;
use YangSheep\YSCartPaynow\Services\Shipping\Adapters\YSPaynowAdapter;
use YangSheep\YSCartPaynow\Shipping\Paynow\YSPaynowShipping;
use YangSheep\YSCartPaynow\Shipping\Paynow\YSPaynowCredentials;
use YangSheep\YSCartPaynow\Shipping\Paynow\YSPaynowFailureReason;
use YangSheep\YSCartPaynow\Shipping\Paynow\YSPaynowPickupCompletion;
use YangSheep\YSCartPaynow\Shipping\Paynow\YSPaynowStatusCallback;
use YangSheep\YSCartPaynow\Shipping\Paynow\YSPaynowShipping711;
use YangSheep\YSCartPaynow\Shipping\Paynow\YSPaynowShippingFamily;
use YangSheep\YSCartPaynow\Shipping\Paynow\YSPaynowShippingHilife;
use YangSheep\YSCartPaynow\Shipping\Paynow\YSPaynowShippingRequester;
use YangSheep\YSCartPaynow\Shipping\Paynow\YSPaynowShippingTcat;
use YangSheep\YSCartPaynow\Shipping\Paynow\YSPaynowStoreSelector;

defined( 'ABSPATH' ) || exit;

final class Plugin {
	private const SHIPPING_METHOD_IDS = [
		'ys_ec_paynow_ship_711',
		'ys_ec_paynow_ship_family',
		'ys_ec_paynow_ship_hilife',
		'ys_ec_paynow_ship_tcat',
	];

	private static ?self $instance = null;

	public static function instance(): self {
		if ( null === self::$instance ) {
			self::$instance = new self();
		}

		return self::$instance;
	}

	public function init(): void {
		PaynowSettings::register();
		YSPaynowCredentials::ensure_status_token();
		// 後台儲存與結帳都在 init 之後，所以黑貓的運費欄一定先接手好。
		add_action( 'init', [ $this, 'take_over_tcat_base_fee' ] );
		add_filter( 'rest_pre_serve_request', [ self::class, 'serve_callback_response' ], 10, 4 );

		add_filter( 'ys_ec_provider_manifests', [ $this, 'register_manifest' ], 10, 1 );
		add_action( 'ys_ec_register_shipping_methods', [ $this, 'register_shipping_methods' ] );
		add_action( 'ys_ec_register_storefront_routes', [ $this, 'register_storefront_routes' ] );
		add_action( 'rest_api_init', [ $this, 'register_legacy_store_callback_route' ] );
		add_filter( 'ys_ec_shipping_requester', [ $this, 'register_shipping_requester' ], 10, 2 );
		add_filter( 'ys_ec_guest_email_required_shipping_methods', [ $this, 'email_required_shipping_methods' ], 10, 1 );
		add_filter( 'ys_ec_before_create_shipment', [ $this, 'add_tcat_temperature_code' ], 10, 3 );
		add_filter( 'ys_ec_shipping_carrier_adapter', [ $this, 'register_carrier_adapter' ], 10, 2 );
		add_filter( 'ys_ec_shipping_provider_labels', [ $this, 'register_shipping_provider_label' ] );
		// PayNow 取貨／配達完成（物流已落盤後）才用核心狀態 CAS 自動完成訂單；只認 PayNow 自己的回傳事件。
		add_action( 'ys_ec_pipeline_state_advanced', [ YSPaynowPickupCompletion::class, 'handle' ], 10, 6 );
		// 核心 3.0.2.1.3 起訂單頁顯示「上次建立物流單失敗：{原因}」；PayNow 的單從外掛記錄寫出 PayNow 回了什麼。舊核心沒有這個 filter，不會被呼叫。
		add_filter( 'ys_ec_shipment_failure_reason', [ YSPaynowFailureReason::class, 'filter' ], 10, 3 );
	}

	/** 黑貓宅配啟用時，把「物流設置」的運費欄接手成實收金額，只做一次。沒有啟用時那一欄不會出現，等啟用再做。 */
	public function take_over_tcat_base_fee(): void {
		if ( $this->is_paynow_method_enabled( 'ys_ec_paynow_ship_tcat' ) ) {
			YSPaynowShippingTcat::take_over_base_fee();
		}
	}

	/** 登記物流必填顧客 Email 的方式；保留其他外掛已登記的 ID。 */
	public function email_required_shipping_methods( $methods ): array {
		$methods = is_array( $methods ) ? $methods : [];
		if ( ! $this->is_paynow_shipping_enabled() ) { return $methods; }
		foreach ( self::SHIPPING_METHOD_IDS as $method_id ) {
			if ( $this->is_paynow_method_enabled( $method_id ) && ! in_array( $method_id, $methods, true ) ) {
				$methods[] = $method_id;
			}
		}
		return $methods;
	}

	/**
	 * @param array<int,array<string,mixed>> $manifests
	 * @return array<int,array<string,mixed>>
	 */
	public function register_manifest( array $manifests ): array {
		$manifests[] = self::manifest();

		return $manifests;
	}

	/**
	 * @return array<string,mixed>
	 */
	public static function manifest(): array {
		static $manifest = null;

		if ( null === $manifest ) {
			$manifest = require YS_CART_PAYNOW_DIR . 'manifest.php';
		}

		return $manifest;
	}

	public function register_shipping_methods(): void {
		if ( ! class_exists( YSShippingRegistry::class ) || ! $this->has_enabled_paynow_shipping_methods() ) {
			return;
		}

		$methods = [
			'ys_ec_paynow_ship_711'    => YSPaynowShipping711::class,
			'ys_ec_paynow_ship_family' => YSPaynowShippingFamily::class,
			'ys_ec_paynow_ship_hilife' => YSPaynowShippingHilife::class,
			'ys_ec_paynow_ship_tcat'   => YSPaynowShippingTcat::class,
		];

		foreach ( $methods as $method_id => $method_class ) {
			if ( $this->is_paynow_method_enabled( $method_id ) ) {
				YSShippingRegistry::register( new $method_class() );
			}
		}
	}

	public function register_storefront_routes( string $namespace ): void {
		if ( ! $this->has_enabled_paynow_shipping_methods() ) {
			return;
		}

		register_rest_route(
			$namespace,
			'/stores/paynow/map-url',
			[
				'methods'             => 'POST',
				'callback'            => [ $this, 'paynow_map_url' ],
				'permission_callback' => [ YSRestAuth::class, 'permission_customer_or_guest_write' ],
			]
		);
	}

	public function register_legacy_store_callback_route(): void {
		register_rest_route( 'ys-ecommerce/v1', '/paynow/store-callback', [ 'methods' => 'POST', 'callback' => [ YSPaynowStoreSelector::class, 'handle_store_callback' ], 'permission_callback' => [ self::class, 'store_callback_permission' ] ] );
		register_rest_route( 'ys-ecommerce/v1', '/paynow/status-callback', [ 'methods' => 'POST', 'callback' => [ YSPaynowStatusCallback::class, 'handle' ], 'permission_callback' => [ self::class, 'status_callback_permission' ] ] );
		register_rest_route( 'ys-ecommerce/v1', '/paynow/store-map', [ 'methods' => 'GET', 'callback' => [ YSPaynowStoreSelector::class, 'render_map_page' ], 'permission_callback' => [ self::class, 'map_page_permission' ] ] );
		register_rest_route( 'ys-ecommerce/v1', '/paynow/print', [ 'methods' => 'GET', 'callback' => [ YSPaynowShippingRequester::class, 'render_print_page' ], 'permission_callback' => [ self::class, 'print_page_permission' ] ] );
	}

	public static function is_callback_processing_enabled(): bool { return self::instance()->has_enabled_paynow_shipping_methods(); }
	public static function map_page_permission( \WP_REST_Request $request ): bool { return true; }
	public static function print_page_permission( \WP_REST_Request $request ) {
		return current_user_can( 'manage_options' ) ? true : new \WP_Error( 'paynow_print_forbidden', __( '沒有列印物流單的權限。', 'ys-cart-paynow' ), [ 'status' => 403 ] );
	}

	/** Serve only provider acknowledgements as literal OK, not a JSON string. */
	public static function serve_callback_response( $served, $response, $request, $server ) {
		if ( ! $served && $response instanceof \WP_REST_Response && '/ys-ecommerce/v1/paynow/print' === $request->get_route() && 200 === $response->get_status() && is_string( $response->get_data() ) && str_starts_with( $response->get_headers()['Content-Type'] ?? '', 'text/html' ) ) {
			header( 'Content-Type: text/html; charset=UTF-8' );
			header( 'Cache-Control: no-store, private' );
			header( 'Referrer-Policy: no-referrer' );
			echo $response->get_data();
			return true;
		}
		if ( $served || ! $response instanceof \WP_REST_Response || ! in_array( $request->get_route(), [ '/ys-ecommerce/v1/paynow/status-callback', '/ys-ecommerce/v1/paynow/store-callback' ], true ) || 200 !== $response->get_status() || 'OK' !== $response->get_data() ) { return $served; }
		header( 'Content-Type: text/plain; charset=UTF-8' );
		header( 'Cache-Control: no-store' );
		echo 'OK';
		return true;
	}

	public static function manifest_paynow_map_url( \WP_REST_Request $request ): \WP_REST_Response {
		return self::instance()->paynow_map_url( $request );
	}

	/** 選店回傳照參考實作只讀表單欄位（PHP 會填 $_POST 的兩種型別）。 */
	public static function store_callback_permission( \WP_REST_Request $request ) { return self::callback_permission( $request, 'paynow_store_callback', [ 'application/x-www-form-urlencoded', 'multipart/form-data' ] ); }
	/** 貨態回傳照參考實作不限 Content-Type（空清單＝核心不檢查型別，大小照查）；內容由 handler 依序解析。 */
	public static function status_callback_permission( \WP_REST_Request $request ) { return self::callback_permission( $request, 'paynow_status_callback', [] ); }

	/** Count only failed callback authentication; older cores retain their ordinary rejection. */
	public static function check_failed_callback_verification( string $context ): ?\WP_Error {
		if ( ! method_exists( YSInboundPermission::class, 'check_failed_verification' ) ) { return null; }
		return YSInboundPermission::check_failed_verification( $context, [ 300, 60 ] );
	}

	private static function callback_permission( \WP_REST_Request $request, string $context, array $types ) {
		// WordPress calls endpoint permissions with the original OPTIONS request to build Allow metadata.
		if ( 'OPTIONS' === $request->get_method() ) { return true; }
		if ( ! self::is_callback_processing_enabled() ) { return true; }
		// Older core versions count every request in build(); use only shape checks there.
		if ( method_exists( YSInboundPermission::class, 'check_failed_verification' ) ) {
			$guard = YSInboundPermission::build( $context, [ 'body_max_bytes' => 65536, 'rate_limit' => [ 300, 60 ], 'rate_limit_failed_verification_only' => true, 'allowed_types' => $types, 'verify_ip' => false ] );
			return $guard( $request );
		}
		if ( strlen( $request->get_body() ) > 65536 ) { return new \WP_Error( 'ys_ec_body_too_large', __( '回傳資料過大。', 'ys-cart-paynow' ), [ 'status' => 413 ] ); }
		if ( [] === $types ) { return true; }
		$parsed = $request->get_content_type();
		$type = strtolower( trim( (string) ( $parsed['value'] ?? '' ) ) );
		if ( '' === $type ) { $type = trim( explode( ';', strtolower( (string) $request->get_header( 'content-type' ) ), 2 )[0] ); }
		if ( ! in_array( $type, $types, true ) ) { return new \WP_Error( 'ys_ec_unsupported_media_type', __( '回傳資料格式不支援。', 'ys-cart-paynow' ), [ 'status' => 415 ] ); }
		return true;
	}

	public function paynow_map_url( \WP_REST_Request $request ): \WP_REST_Response {
		if ( ! $this->has_enabled_paynow_shipping_methods() ) {
			return YSRestResponder::error( 'paynow_disabled', 'PayNow 物流尚未啟用。' );
		}

		$params      = YSRequestParser::params( $request );
		$shipping_id = sanitize_key( (string) ( $params['shipping_id'] ?? '' ) );
		$cart_scope  = self::sanitize_cart_scope( (string) ( $params['cart_scope'] ?? 'default' ) );
		$return_url  = esc_url_raw( (string) ( $params['return_url'] ?? '' ) );
		$in_admin    = 'admin' === ( $params['context'] ?? '' );

		if ( '' === $shipping_id ) {
			return YSRestResponder::error( 'missing_shipping_id', '缺少物流方式 ID。' );
		}

		if ( ! $this->is_paynow_method_enabled( $shipping_id ) ) {
			return YSRestResponder::error( 'shipping_method_disabled', 'PayNow 物流方式尚未啟用。' );
		}

		$result = YSPaynowStoreSelector::build_map_form_data( $shipping_id, $cart_scope, $return_url, $in_admin ? 'admin' : '', $in_admin ? self::store_map_order_id( $request, $params ) : 0 );

		if ( $result ) {
			return YSRestResponder::success( 'map_url_ready', '', $result );
		}

		return YSRestResponder::error( 'map_url_failed', 'PayNow API 設定尚未完成。' );
	}

	/**
	 * 後台訂單頁更換門市，是替哪一張訂單開的地圖。請求沒有帶訂單編號時，從按下去的那一頁的網址取。
	 * 這個編號只跟著門市交回訂單頁，讓它核對還是不是同一張訂單；不拿來讀寫訂單。取不到時是 0。
	 *
	 * @param array<string,mixed> $params
	 */
	private static function store_map_order_id( \WP_REST_Request $request, array $params ): int {
		if ( is_scalar( $params['order_id'] ?? null ) && absint( $params['order_id'] ) > 0 ) {
			return absint( $params['order_id'] );
		}

		parse_str( (string) wp_parse_url( (string) $request->get_header( 'referer' ), PHP_URL_QUERY ), $page );
		return 'ys-ec-orders' === ( $page['page'] ?? '' ) && is_string( $page['id'] ?? null ) ? absint( $page['id'] ) : 0;
	}

	private static function sanitize_cart_scope( string $scope ): string {
		$scope = sanitize_key( $scope );
		if ( '' === $scope || ! preg_match( '/^[a-z0-9_]{1,32}$/', $scope ) ) {
			return 'default';
		}

		return $scope;
	}

	public function register_shipping_requester( $requester, $method ) {
		if ( null !== $requester ) {
			return $requester;
		}

		if ( ! $this->has_enabled_paynow_shipping_methods() ) {
			return $requester;
		}

		if ( $method instanceof YSPaynowShipping ) {
			return new YSPaynowShippingRequester( $method );
		}

		return $requester;
	}

	/**
	 * @param array<string,mixed> $order_data
	 * @return array<string,mixed>
	 */
	public function add_tcat_temperature_code( array $order_data, int $order_id, $method ): array {
		unset( $order_id );

		if ( ! $this->has_enabled_paynow_shipping_methods() ) {
			return $order_data;
		}

		if ( $method instanceof YSPaynowShippingTcat ) {
			$order_data['temperature_code'] = $method->get_temperature_code();
		}

		return $order_data;
	}

	public function register_carrier_adapter( $adapter, string $provider_key ) {
		if ( null !== $adapter ) {
			return $adapter;
		}

		if ( ! $this->has_enabled_paynow_shipping_methods() ) {
			return $adapter;
		}

		if ( 'paynow' === $provider_key ) {
			return new YSPaynowAdapter();
		}

		return $adapter;
	}

	/**
	 * @param array<string,string> $labels
	 * @return array<string,string>
	 */
	public function register_shipping_provider_label( array $labels ): array {
		if ( ! $this->has_enabled_paynow_shipping_methods() ) {
			return $labels;
		}

		$labels['paynow'] = 'PayNow';

		return $labels;
	}

	private function is_paynow_enabled(): bool {
		if ( class_exists( '\YangSheep\Ecommerce\Core\Provider\YSProviderLifecycleState' ) ) {
			return \YangSheep\Ecommerce\Core\Provider\YSProviderLifecycleState::is_provider_enabled( 'ys_paynow', self::manifest() );
		}

		if ( ! class_exists( YSEcommerce::class ) ) {
			return false;
		}

		return '1' === (string) YSEcommerce::get_instance()->get_setting( 'paynow_enabled', '0' );
	}

	private function is_paynow_shipping_enabled(): bool {
		if ( class_exists( '\YangSheep\Ecommerce\Core\Provider\YSProviderLifecycleState' ) ) {
			return \YangSheep\Ecommerce\Core\Provider\YSProviderLifecycleState::is_capability_enabled( 'ys_paynow', 'shipping', self::manifest() );
		}

		return $this->is_paynow_enabled();
	}

	private function is_paynow_method_enabled( string $method_id ): bool {
		if ( class_exists( '\YangSheep\Ecommerce\Core\Provider\YSProviderLifecycleState' ) ) {
			return \YangSheep\Ecommerce\Core\Provider\YSProviderLifecycleState::is_method_enabled( 'shipping', $method_id, self::manifest() );
		}

		if ( ! class_exists( YSEcommerce::class ) ) {
			return false;
		}

		return $this->is_paynow_enabled()
			&& '1' === (string) YSEcommerce::get_instance()->get_setting( 'shipping_' . sanitize_key( $method_id ) . '_enabled', '0' );
	}

	private function has_enabled_paynow_shipping_methods(): bool {
		if ( ! $this->is_paynow_shipping_enabled() ) {
			return false;
		}

		foreach ( self::SHIPPING_METHOD_IDS as $method_id ) {
			if ( $this->is_paynow_method_enabled( $method_id ) ) {
				return true;
			}
		}

		return false;
	}
}
