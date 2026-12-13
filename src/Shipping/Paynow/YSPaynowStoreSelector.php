<?php

namespace YangSheep\YSCartPaynow\Shipping\Paynow;

defined( 'ABSPATH' ) || exit;

use YangSheep\Ecommerce\Utils\YSLogger;
use YangSheep\Ecommerce\Services\Setup\YSPageResolver;
use YangSheep\YSCartPaynow\Plugin;

class YSPaynowStoreSelector {

	private const CVS_TYPES = [
		'ys_ec_paynow_ship_711'    => '01',
		'ys_ec_paynow_ship_family' => '03',
		'ys_ec_paynow_ship_hilife' => '05',
	];

	public static function init(): void {
		// REST routes are registered by the provider plugin.
	}

	/**
	 * @return array{map_url:string,temp_id:string}|false
	 */
	public static function build_map_form_data( string $shipping_id, string $cart_scope = 'default', string $return_url = '' ) {
		$shipping_id = sanitize_key( $shipping_id );
		if ( ! isset( self::CVS_TYPES[ $shipping_id ] ) || ! self::is_method_enabled( $shipping_id ) || ! YSPaynowCredentials::ready() ) { return false; }
		if ( '' === YSPaynowProtocol::encrypt_map_apicode( YSPaynowCredentials::apicode() ) ) { return false; }
		$cart_scope = self::sanitize_cart_scope( $cart_scope );
		$return_url = self::sanitize_return_url( $return_url, $cart_scope );
		$temp_id = wp_generate_uuid4();
		$stored = set_transient( 'ys_ec_paynow_map_' . $temp_id, [
			'shipping_id'  => $shipping_id,
			'service_code' => self::CVS_TYPES[ $shipping_id ],
			'user_id' => get_current_user_id(),
			'cart_scope'  => $cart_scope,
			'return_url'   => $return_url,
		], 30 * MINUTE_IN_SECONDS );
		if ( false === $stored ) { return false; }
		return [ 'map_url' => add_query_arg( 'temp_id', $temp_id, rest_url( 'ys-ecommerce/v1/paynow/store-map' ) ), 'temp_id' => $temp_id ];
	}

	/** Preserve the reference POST protocol behind the existing map_url contract. */
	public static function get_map_request( string $temp_id ) {
		$context = get_transient( 'ys_ec_paynow_map_' . $temp_id );
		$shipping_id = is_array( $context ) && is_string( $context['shipping_id'] ?? null ) ? $context['shipping_id'] : '';
		if ( ! isset( self::CVS_TYPES[ $shipping_id ] ) || ! self::is_method_enabled( $shipping_id ) || ! YSPaynowCredentials::ready() ) { return false; }
		$encrypted = YSPaynowProtocol::encrypt_map_apicode( YSPaynowCredentials::apicode() );
		if ( '' === $encrypted ) { return false; }
		$action = YSPaynowCredentials::base_url() . '/Member/Order/Choselogistics';
		return [ 'action' => $action, 'fields' => [
			'source' => 'shipping_choose_cvs',
			'methods' => $context['shipping_id'],
			'Logistic_serviceID' => self::CVS_TYPES[ $shipping_id ],
			'is_paynow_cvs' => true,
			'user_account' => YSPaynowCredentials::user_account(),
			'orderno' => '',
			'apicode' => $encrypted,
			'returnUrl' => add_query_arg( 'temp_id', $temp_id, rest_url( 'ys-ecommerce/v1/paynow/store-callback' ) ),
			'ajax_url' => $action,
		] ];
	}

	public static function render_map_page( \WP_REST_Request $request ): void {
		$form = self::get_map_request( self::scalar( $request->get_param( 'temp_id' ) ) );
		if ( false === $form || ! Plugin::is_callback_processing_enabled() ) { wp_die( esc_html__( '選店連結已失效，請重新選擇門市。', 'ys-cart-paynow' ), '', [ 'response' => 400 ] ); }
		header( 'Content-Type: text/html; charset=UTF-8' );
		header( 'Cache-Control: no-store, private' );
		header( 'Referrer-Policy: no-referrer' );
		echo '<!doctype html><html><head><meta charset="UTF-8"><meta name="referrer" content="no-referrer"><title>' . esc_html__( '開啟 PayNow 選店地圖', 'ys-cart-paynow' ) . '</title></head><body><form id="ys-paynow-map" method="post" action="' . esc_url( $form['action'] ) . '">';
		foreach ( $form['fields'] as $key => $value ) { echo '<input type="hidden" name="' . esc_attr( $key ) . '" value="' . esc_attr( is_bool( $value ) ? ( $value ? 'true' : 'false' ) : (string) $value ) . '">'; }
		echo '<button type="submit">' . esc_html__( '前往選擇門市', 'ys-cart-paynow' ) . '</button></form><script>document.getElementById("ys-paynow-map").submit();</script></body></html>';
		exit;
	}

	/** Parse only the reference lowercase fields, bound to our opaque map context. */
	public static function parse_store_callback( \WP_REST_Request $request ) {
		$params = $request->get_params();
		$temp_id = self::scalar( $params['temp_id'] ?? '' );
		$map_data = get_transient( 'ys_ec_paynow_map_' . $temp_id );
		if ( ! is_array( $map_data ) ) { return new \WP_Error( 'paynow_map_context_missing', __( '選店連結已失效，請重新選擇門市。', 'ys-cart-paynow' ), [ 'status' => 400 ] ); }
		$shipping_id = sanitize_key( (string) ( $map_data['shipping_id'] ?? '' ) );
		if ( ! isset( self::CVS_TYPES[ $shipping_id ] ) || ! self::is_method_enabled( $shipping_id ) ) { return new \WP_Error( 'paynow_method_disabled', __( '物流方式已停用。', 'ys-cart-paynow' ), [ 'status' => 400 ] ); }
		$store_id = self::scalar( $params['storeid'] ?? '' );
		$store_name = self::scalar( $params['storename'] ?? '' );
		if ( '' === $store_id || '' === $store_name ) { return new \WP_Error( 'paynow_store_missing', __( '選店回傳缺少門市資料。', 'ys-cart-paynow' ), [ 'status' => 400 ] ); }
		return [
			'provider' => 'paynow', 'store_id' => $store_id, 'store_name' => $store_name,
			'store_address' => self::scalar( $params['storeaddress'] ?? '' ),
			'store_phone' => self::scalar( $params['storetel'] ?? '' ),
			'service_code' => self::CVS_TYPES[ $shipping_id ], 'shipping_id' => $shipping_id,
			'cart_scope' => self::sanitize_cart_scope( (string) ( $map_data['cart_scope'] ?? 'default' ) ),
			'return_url' => self::sanitize_return_url( (string) ( $map_data['return_url'] ?? '' ), (string) ( $map_data['cart_scope'] ?? 'default' ) ),
			'selected_at' => current_time( 'mysql' ),
		];
	}

	public static function handle_store_callback( \WP_REST_Request $request ) {
		if ( ! Plugin::is_callback_processing_enabled() ) { YSLogger::info( 'paynow_store', 'PayNow store callback ignored because shipping is disabled.' ); return new \WP_REST_Response( 'OK', 200 ); }
		$store_info = self::parse_store_callback( $request );
		if ( $store_info instanceof \WP_Error ) {
			if ( 'paynow_map_context_missing' === $store_info->get_error_code() ) {
				$limited = Plugin::check_failed_callback_verification( 'paynow_store_callback' );
				if ( null !== $limited ) { return $limited; }
			}
			YSLogger::warning( 'paynow_store', 'PayNow store callback rejected.', [ 'reason' => $store_info->get_error_code() ] );
			return $store_info;
		}
		$temp_id = self::scalar( $request->get_param( 'temp_id' ) );
		if ( false === set_transient( 'ys_ec_paynow_store_' . $temp_id, $store_info, 30 * MINUTE_IN_SECONDS ) ) { return new \WP_Error( 'paynow_store_save_failed', __( '門市沒有存到，請再選一次。', 'ys-cart-paynow' ), [ 'status' => 503 ] ); }
		delete_transient( 'ys_ec_paynow_map_' . $temp_id );
		YSLogger::info( 'paynow_store', 'PayNow store selection received.' );
		self::render_callback_page( $store_info );
	}

	private static function scalar( $value ): string { return is_scalar( $value ) ? sanitize_text_field( wp_unslash( (string) $value ) ) : ''; }

	private static function render_callback_page( array $store_info ): void {
		header( 'Content-Type: text/html; charset=UTF-8' );
		header( 'Cache-Control: no-store, private' );
		header( 'Referrer-Policy: no-referrer' );
		$json_data = wp_json_encode( $store_info, JSON_UNESCAPED_UNICODE | JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT );
		$checkout_url = esc_url_raw( $store_info['return_url'] ?? self::checkout_url() );
		?>
		<!DOCTYPE html>
		<html>
		<head><meta charset="UTF-8"><title><?php echo esc_html__( 'PayNow 門市已選擇', 'ys-cart-paynow' ); ?></title></head>
		<body>
		<script>
		(function() {
			var storeData = <?php echo $json_data; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped ?>;
			storeData._timestamp = Date.now();
			var serialized = JSON.stringify(storeData);
			try {
				localStorage.setItem('ys_ec_selected_store', serialized);
			} catch (e) {
				try { sessionStorage.setItem('ys_ec_selected_store', serialized); } catch (e2) {}
			}
			if (window.opener) {
				window.opener.postMessage({
					type: 'ys_ec_store_selected',
					action: 'ys_ec_store_selected',
					provider: 'paynow',
					data: storeData
				}, '<?php echo esc_js( home_url() ); ?>');
				window.close();
				return;
			}
			window.location.replace(<?php echo wp_json_encode( $checkout_url, JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT ); ?>);
		})();
		</script>
		</body>
		</html>
		<?php
		exit;
	}

	private static function sanitize_cart_scope( string $scope ): string {
		$scope = sanitize_key( $scope );
		if ( '' === $scope || ! preg_match( '/^[a-z0-9_]{1,32}$/', $scope ) ) {
			return 'default';
		}

		return $scope;
	}

	private static function sanitize_return_url( string $return_url, string $cart_scope = 'default' ): string {
		$fallback = self::checkout_url();
		if ( 'default' !== $cart_scope ) {
			$fallback = add_query_arg( [ 'cart_scope' => $cart_scope ], $fallback );
		}

		$return_url = trim( $return_url );
		if ( '' === $return_url ) {
			return $fallback;
		}

		$return_url = wp_validate_redirect( esc_url_raw( $return_url ), $fallback );
		if ( 'default' !== $cart_scope ) {
			$return_url = add_query_arg( [ 'cart_scope' => $cart_scope ], $return_url );
		}

		return $return_url ?: $fallback;
	}

	private static function checkout_url(): string {
		if ( class_exists( YSPageResolver::class ) ) {
			return YSPageResolver::checkout_url();
		}

		return home_url( '/checkout/' );
	}

	private static function setting( string $key ): string {
		return (string) \YangSheep\Ecommerce\YSEcommerce::get_instance()->get_setting( $key, '' );
	}

	private static function is_method_enabled( string $shipping_id ): bool {
		if ( class_exists( '\YangSheep\Ecommerce\Core\Provider\YSProviderLifecycleState' ) ) {
			return \YangSheep\Ecommerce\Core\Provider\YSProviderLifecycleState::is_method_enabled( 'shipping', $shipping_id, Plugin::manifest() );
		}

		return '1' === self::setting( 'shipping_' . sanitize_key( $shipping_id ) . '_enabled' );
	}
}
