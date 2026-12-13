<?php
/**
 * PayNow shipping thresholds and core automatic/coupon free shipping together.
 * Real core checkout/discount engine and PayNow shipping methods; WP/SQL/settings
 * use the core L3 fixture. No native DB, provider call or order write.
 * Run with --core-root=<ys-cart checkout> [--addon-root=<pristine addon>].
 */
declare(strict_types=1);

use YangSheep\Ecommerce\Handlers\YSCheckoutHandler;
use YangSheep\Ecommerce\Services\Checkout\YSCheckoutAvailabilityService;
use YangSheep\Ecommerce\Shipping\YSShippingRegistry;

$options = getopt('', ['core-root:', 'addon-root:']);
$core = rtrim((string)($options['core-root'] ?? ''), '/\\');
$addon = rtrim((string)($options['addon-root'] ?? dirname(__DIR__, 2)), '/\\');
if (!is_file($core . '/tests/regression/v30000_l3_coupon_state_checkout_behavior.php')) {
    throw new RuntimeException('Pass --core-root with the core L3 fixture.');
}

final class PaynowFeeRegistry {
    public static array $methods = [];
    public static function get(string $id): ?object { return self::$methods[$id] ?? null; }
}
class_alias(PaynowFeeRegistry::class, YSShippingRegistry::class);
$fixture = str_replace("\r\n", "\n", (string)file_get_contents($core . '/tests/regression/v30000_l3_coupon_state_checkout_behavior.php'));
$fixture = preg_replace('~^namespace YangSheep\\\\Ecommerce\\\\Shipping \{\n.*?^\}\n~ms', '', $fixture, -1, $count);
if (!is_string($fixture) || $count !== 1) { throw new RuntimeException('L3 registry fixture boundary changed.'); }
$fixture = str_replace("\$GLOBALS['l3_repo_root'] = dirname( __DIR__, 2 );", "\$GLOBALS['l3_repo_root'] = " . var_export($core, true) . ';', $fixture, $count);
if ($count !== 1) { throw new RuntimeException('L3 root fixture boundary changed.'); }
// __DIR__ in this eval is the addon test directory, so use the fixture's core helper explicitly.
$fixture = str_replace("__DIR__ . '/../Support/owned-test-temp.php'", var_export($core . '/tests/Support/owned-test-temp.php', true), $fixture);
$boundary = strpos($fixture, "\n\t// ── --fixture：");
if ($boundary === false) { throw new RuntimeException('L3 case boundary changed.'); }
eval(substr($fixture, 5, $boundary - 5) . "\n}\n");

require_once $core . '/src/Shipping/YSShippingInterface.php';
require_once $addon . '/src/Shipping/Paynow/YSPaynowShipping.php';
foreach (['711','Family','Hilife','Tcat'] as $suffix) {
    require_once $addon . '/src/Shipping/Paynow/YSPaynowShipping' . $suffix . '.php';
}
trait PaynowFeeSettings {
    protected function get_option(string $key, $default = '') {
        return $GLOBALS['pn_fee_settings'][$this->get_id()][$key] ?? $default;
    }
}
final class Fee711 extends \YangSheep\YSCartPaynow\Shipping\Paynow\YSPaynowShipping711 { use PaynowFeeSettings; }
final class FeeFamily extends \YangSheep\YSCartPaynow\Shipping\Paynow\YSPaynowShippingFamily { use PaynowFeeSettings; }
final class FeeHilife extends \YangSheep\YSCartPaynow\Shipping\Paynow\YSPaynowShippingHilife { use PaynowFeeSettings; }
final class FeeTcat extends \YangSheep\YSCartPaynow\Shipping\Paynow\YSPaynowShippingTcat { use PaynowFeeSettings; }
$methods = [new Fee711(), new FeeFamily(), new FeeHilife(), new FeeTcat()];
foreach ($methods as $method) { PaynowFeeRegistry::$methods[$method->get_id()] = $method; }
$GLOBALS['wp4_physical'] = true;
$GLOBALS['l3_discount_rows'][991] = l3_discount_row(991, '免運活動', 'free_shipping', ['min_amount'=>'700.00']);
$GLOBALS['l3_coupon_rows'][990] = l3_coupon_row(990, 'PN-FREE', ['discount_type'=>'free_shipping', 'discount_value'=>'0.00', 'min_amount'=>'700.00']);
$pass = $fail = 0;
$check = static function(string $name, bool $ok, mixed $actual): void {
    global $pass, $fail;
    $ok ? ++$pass : ++$fail;
    echo ($ok ? 'PASS ' : 'FAIL ') . $name . ($ok ? '' : ' ' . json_encode($actual, JSON_UNESCAPED_UNICODE)) . "\n";
};
$quote = static function(object $method, float $amount, array $discounts = [], string $coupon = ''): array {
    $cart = ['line'=>array_replace(l3_line(101, $amount, 1), ['requires_shipping'=>true])];
    l3_state($cart, $coupon, null, $discounts);
    $GLOBALS['wpdb']->settings = ['discount_apply_mode'=>'2', 'discount_threshold_shipping_all'=>'subtotal'];
    return YSCheckoutHandler::calculate_order_totals_public($cart, ['shipping_method'=>$method->get_id()], $coupon);
};
foreach ($methods as $method) {
    $id = $method->get_id();
    $fee = $method instanceof FeeTcat ? 100.0 : 60.0;
    $GLOBALS['pn_fee_settings'][$id] = ['free_threshold'=>800, 'base_fee'=>60, 'base_fee_normal'=>100];
    foreach ([799.0=>$fee, 800.0=>0.0, 801.0=>0.0] as $amount=>$expected) {
        $totals = $quote($method, (float)$amount);
        $check($id . ' checkout threshold ' . $amount, $expected === (float)$totals['shipping_total'] && (float)$amount + $expected === (float)$totals['total'], $totals);
        $cost = YSCheckoutAvailabilityService::checkout_shipping_cost($method, (float)$amount, []);
        $check($id . ' other card threshold ' . $amount, $expected === $cost, $cost);
    }
    // Core line_total already is the row amount; never multiply it by qty again.
    $cost = $method->calculate_cost([['line_total'=>400, 'price'=>999, 'qty'=>2]]);
    $check($id . ' authoritative line amount no double qty', $fee === $cost, $cost);
    $cost = $method->calculate_cost([['price'=>400, 'qty'=>2]]);
    $check($id . ' price qty compatibility', 0.0 === $cost, $cost);
    $cost = $method->calculate_cost([['unit_price'=>400, 'quantity'=>2]]);
    $check($id . ' unit price quantity compatibility', 0.0 === $cost, $cost);
    // Independent source 1: core activity, including its own eligibility boundary.
    $GLOBALS['pn_fee_settings'][$id]['free_threshold'] = 0;
    foreach ([699.0=>$fee, 700.0=>0.0] as $amount=>$expected) {
        $totals = $quote($method, (float)$amount, [991]);
        $check($id . ' core promotion only ' . $amount, $expected === (float)$totals['shipping_total'], $totals);
    }
    $totals = $quote($method, 700, [], 'PN-FREE');
    $check($id . ' core coupon only', 0.0 === (float)$totals['shipping_total'] && 990 === (int)$totals['coupon_id'], $totals);
    // Both sources: no negative fee and no fee reintroduced; coupon stays available.
    $GLOBALS['pn_fee_settings'][$id]['free_threshold'] = 800;
    $totals = $quote($method, 800, [991]);
    $check($id . ' both sources', 0.0 === (float)$totals['shipping_total'] && 800.0 === (float)$totals['total'], $totals);
    $totals = $quote($method, 800, [], 'PN-FREE');
    $check($id . ' threshold plus kept coupon', 0.0 === (float)$totals['shipping_total'] && 800.0 === (float)$totals['total'] && 'kept' === ($totals['coupon_notice']['status'] ?? null), $totals);
    $GLOBALS['pn_fee_settings'][$id]['free_threshold'] = 0;
    $totals = $quote($method, 1000);
    $check($id . ' disabled threshold retains fee', $fee === (float)$totals['shipping_total'], $totals);
}
$check('fixture no database writes', [] === $GLOBALS['wpdb']->writes, $GLOBALS['wpdb']->writes);
echo "RESULT pass=$pass fail=$fail\n";
exit($fail ? 1 : 0);
