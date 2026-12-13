<?php
/** PayNow opts into the central admin UI only when its required APIs are available. */
declare( strict_types=1 );

namespace {
	define( 'ABSPATH', __DIR__ . '/' );
	$GLOBALS['pn135_hooks'] = [];
	function add_action( $hook, $callback, $priority = 10, $accepted_args = 1 ): void { $GLOBALS['pn135_hooks'][ $hook ][] = $callback; }
	function add_filter( $hook, $callback, $priority = 10, $accepted_args = 1 ): void { $GLOBALS['pn135_hooks'][ $hook ][] = $callback; }
	function __( $text, $domain = '' ): string { return $text; }
	function esc_html( $text ): string { return htmlspecialchars( (string) $text, ENT_QUOTES, 'UTF-8' ); }
}
namespace YangSheep\Ecommerce\Admin {
	final class YSAdminAssets {
		public static bool $rebuilt = true;
		public static function is_rebuilt_request(): bool { return self::$rebuilt; }
	}
}
namespace YangSheep\Ecommerce\Admin\Ui {
	final class YSAdminUi {
		public static array $features = [ 'table.row_open' => true, 'page_head.save' => true ];
		public static function supports( string $feature ): bool { return self::$features[ $feature ] ?? false; }
	}
}
namespace YangSheep\Ecommerce\Admin\Partials {
	final class YSAdminTablePartial {
		public static array $calls = [];
		public static function open( array $args ): void { echo '<table>'; }
		public static function head( array $args ): void { echo '<thead><tr><th>物流方式</th><th>用途</th></tr></thead>'; }
		public static function close(): void { echo '</table>'; }
		public static function body_open(): void { self::$calls[] = 'body_open'; echo '<tbody>'; }
		public static function body_close(): void { self::$calls[] = 'body_close'; echo '</tbody>'; }
		public static function row_open(): void { self::$calls[] = 'row_open'; echo '<tr>'; }
		public static function row_close(): void { self::$calls[] = 'row_close'; echo '</tr>'; }
		public static function cell_open(): void { echo '<td>'; }
		public static function cell_close(): void { echo '</td>'; }
	}
}
namespace {
	use YangSheep\Ecommerce\Admin\YSAdminAssets;
	use YangSheep\Ecommerce\Admin\Ui\YSAdminUi;
	use YangSheep\Ecommerce\Admin\Partials\YSAdminTablePartial;
	use YangSheep\YSCartPaynow\Admin\PaynowSettings;

	$root = $argv[1] ?? dirname( __DIR__, 2 );
	require $root . '/src/Admin/PaynowSettings.php';
	$pass = 0;
	$fail = 0;
	$check = static function ( string $label, bool $ok ) use ( &$pass, &$fail ): void {
		$ok ? ++$pass : ++$fail;
		echo ( $ok ? '[PASS] ' : '[FAIL] ' ) . $label . "\n";
	};
	PaynowSettings::register();
	$check( 'register preserves the protected classic settings save action', [ [ PaynowSettings::class, 'handle_save' ] ] === ( $GLOBALS['pn135_hooks']['admin_post_ys_cart_paynow_save_settings'] ?? [] ) );
	$check( 'register declares UI routes during the existing plugin init', [ [ PaynowSettings::class, 'register_admin_ui_routes' ] ] === ( $GLOBALS['pn135_hooks']['ys_ec_admin_kh_addon_routes'] ?? [] ) );
	$other = [ 'ys-provider-other' => [ '', 'edit' ] ];
	$check( 'ready core adds only the default PayNow screen and preserves another provider', $other + [ 'ys-provider-paynow' => [ '' ] ] === PaynowSettings::register_admin_ui_routes( $other ) );
	$check( 'a malformed incoming route list produces a valid declaration', [ 'ys-provider-paynow' => [ '' ] ] === PaynowSettings::register_admin_ui_routes( null ) );
	$render = new ReflectionMethod( PaynowSettings::class, 'render_methods' );
	ob_start(); $render->invoke( null ); $kh = (string) ob_get_clean();
	$check( 'rebuilt table delegates all body and row boundaries to core', [ 'body_open', 'row_open', 'row_close', 'row_open', 'row_close', 'row_open', 'row_close', 'row_open', 'row_close', 'body_close' ] === YSAdminTablePartial::$calls );
	$check( 'four methods and eight content cells remain present', 4 === substr_count( $kh, '<tr>' ) - 1 && 8 === substr_count( $kh, '<td>' ) );
	foreach ( [ 'table.row_open', 'page_head.save' ] as $feature ) {
		YSAdminUi::$features[ $feature ] = false;
		$check( $feature . ' unavailable leaves other declarations untouched', $other === PaynowSettings::register_admin_ui_routes( $other ) );
		YSAdminTablePartial::$calls = [];
		ob_start(); $render->invoke( null ); $fallback = (string) ob_get_clean();
		$check( $feature . ' unavailable uses the existing table bytes without new API calls', $kh === $fallback && [] === YSAdminTablePartial::$calls );
		YSAdminUi::$features[ $feature ] = true;
	}
	YSAdminAssets::$rebuilt = false;
	YSAdminTablePartial::$calls = [];
	ob_start(); $render->invoke( null ); $legacy = (string) ob_get_clean();
	$check( 'a non-rebuilt request retains the existing table bytes without new API calls', $kh === $legacy && [] === YSAdminTablePartial::$calls );
	echo "PayNow central admin UI opt-in: PASS={$pass} FAIL={$fail}\n";
	exit( $fail > 0 ? 1 : 0 );
}
