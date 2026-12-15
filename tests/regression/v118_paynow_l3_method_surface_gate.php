<?php
/**
 * v1.1.8 PayNow L3 method-surface gate regression.
 */

declare(strict_types=1);

$root    = dirname( __DIR__, 2 );
$plugin  = (string) file_get_contents( $root . '/ys-cart-paynow.php' );
$runtime = (string) file_get_contents( $root . '/src/Plugin.php' );

$pass = 0;
$fail = 0;

function v118_check( string $label, bool $ok ): void {
	global $pass, $fail;
	if ( $ok ) {
		++$pass;
		echo "[PASS] {$label}\n";
		return;
	}

	++$fail;
	echo "[FAIL] {$label}\n";
}

preg_match( '/Version:\s*([0-9.]+)/', $plugin, $version_match );
preg_match( "/YS_CART_PAYNOW_VERSION', '([0-9.]+)'/", $plugin, $constant_match );
$version = (string) ( $version_match[1] ?? '' );

v118_check(
	'Plugin version bumped to 1.1.8+ and header/constant match',
	version_compare( $version, '1.1.8', '>=' )
		&& $version === (string) ( $constant_match[1] ?? '' )
);

v118_check(
	'PayNow declares one canonical method id set for L3 gating',
	str_contains( $runtime, 'private const SHIPPING_METHOD_IDS' )
		&& str_contains( $runtime, "'ys_ec_paynow_ship_711'" )
		&& str_contains( $runtime, "'ys_ec_paynow_ship_family'" )
		&& str_contains( $runtime, "'ys_ec_paynow_ship_hilife'" )
		&& str_contains( $runtime, "'ys_ec_paynow_ship_tcat'" )
);

v118_check(
	'L3 helper requires provider shipping capability and at least one method',
	str_contains( $runtime, 'private function has_enabled_paynow_shipping_methods(): bool' )
		&& str_contains( $runtime, 'if ( ! $this->is_paynow_shipping_enabled() )' )
		&& str_contains( $runtime, 'foreach ( self::SHIPPING_METHOD_IDS as $method_id )' )
		&& str_contains( $runtime, '$this->is_paynow_method_enabled( $method_id )' )
);

foreach (
	[
		'register_shipping_methods'             => 'return;',
		'register_storefront_routes'            => 'return;',
		'register_shipping_requester'           => 'return $requester;',
		'add_tcat_temperature_code'             => 'return $order_data;',
		'register_carrier_adapter'              => 'return $adapter;',
		'register_shipping_provider_label'      => 'return $labels;',
	] as $method => $return
) {
	v118_check(
		"{$method} is gated by at least one enabled PayNow method",
		preg_match( '/public function ' . preg_quote( $method, '/' ) . '\(.*?if \( ! \$this->has_enabled_paynow_shipping_methods\(\) \) \{.*?' . preg_quote( $return, '/' ) . '/s', $runtime ) === 1
	);
}

v118_check(
	'Provider callbacks remain registered while methods are disabled',
	preg_match( '/public function register_legacy_store_callback_route\\(\\): void \\{(.*?)public static function is_callback_processing_enabled/s', $runtime, $callbacks ) === 1
		&& ! str_contains( $callbacks[1], 'has_enabled_paynow_shipping_methods' )
		&& str_contains( $callbacks[1], '/paynow/store-callback' )
		&& str_contains( $callbacks[1], '/paynow/status-callback' )
);

v118_check(
	'PayNow map URL endpoint itself stays fail-closed when all methods are off',
	preg_match( '/public function paynow_map_url\(.*?if \( ! \$this->has_enabled_paynow_shipping_methods\(\) \) \{.*?paynow_disabled/s', $runtime ) === 1
);

// 能力開關只准出現在兩處：L3 共用判斷本身，以及 1.1.24 新增的訪客 Email 必填登記（CHANGELOG 1.1.24 修正第 2 條）。
// 後者先看能力開關，再逐個方式看 is_paynow_method_enabled()，只登記啟用中的 PayNow 方式，所以也不是只看能力開關。
preg_match( '/private function has_enabled_paynow_shipping_methods\(\): bool \{(.*?)\n\t\}/s', $runtime, $helper_body );
preg_match( '/public function email_required_shipping_methods\( \$methods \): array \{(.*?)\n\t\}/s', $runtime, $email_body );
v118_check(
	'No runtime surface uses provider capability alone after L3 gate',
	substr_count( $runtime, 'has_enabled_paynow_shipping_methods()' ) >= 8
		&& substr_count( $runtime, 'if ( ! $this->is_paynow_shipping_enabled() )' ) === 2
		&& substr_count( (string) ( $helper_body[1] ?? '' ), 'if ( ! $this->is_paynow_shipping_enabled() )' ) === 1
		&& substr_count( (string) ( $email_body[1] ?? '' ), 'if ( ! $this->is_paynow_shipping_enabled() )' ) === 1
);

v118_check(
	'Guest Email requirement registers only enabled PayNow methods',
	preg_match( '/if \( ! \$this->is_paynow_shipping_enabled\(\) \) \{ return \$methods; \}\s*foreach \( self::SHIPPING_METHOD_IDS as \$method_id \) \{\s*if \( \$this->is_paynow_method_enabled\( \$method_id \) && ! in_array\( \$method_id, \$methods, true \) \) \{\s*\$methods\[\] = \$method_id;\s*\}\s*\}\s*return \$methods;\s*$/s', (string) ( $email_body[1] ?? '' ) ) === 1
);

echo "v1.1.8 PayNow L3 method-surface gate regression: PASS={$pass} FAIL={$fail}\n";
exit( $fail > 0 ? 1 : 0 );
