<?php
/** Actual committed-callback consumer; finite SQL-aware storage, no native DB/network/child process. */
declare(strict_types=1);

namespace {
    define('ABSPATH', __DIR__ . '/');
    define('YS_ECOMMERCE_TABLE_PREFIX', 'ys_ec_');
    define('ARRAY_A', 'ARRAY_A');
    function wp_json_encode($value, $flags = 0, $depth = 512) { return json_encode($value, $flags, $depth); }

    final class CurrentLabelDb {
        public string $prefix = 'wp_';
        public string $dbname = 'offline';
        public object $dbh;
        public string $last_error = '';
        public array $labels = [];
        public array $logs = [];
        public array $label_reads = [];
        public function __construct() { $this->dbh = (object) []; }
        public function prepare($sql, ...$args) { return json_encode([$sql, $args]); }
        public function get_results($prepared, $format = null) {
            [$sql, $args] = json_decode($prepared, true);
            if (str_contains($sql, 'order_logs')) {
                return array_values(array_filter($this->logs, static fn($row) => $row['order_id'] === $args[0] && $row['action'] === $args[1] && $row['idempotency_key'] === $args[2]));
            }
            if (!str_contains($sql, 'shipping_labels')) { throw new \RuntimeException('unexpected read'); }
            // Apply only filters actually requested by the production query. Missing ACTIVE guards must be observable.
            $rows = array_values(array_filter($this->labels, static function($row) use ($sql, $args) {
                return (!str_contains($sql, 'order_id = %d') || (int) $row['order_id'] === $args[0])
                    && (!str_contains($sql, 'is_cancelled = 0') || (int) $row['is_cancelled'] === 0)
                    && (!str_contains($sql, "status <> 'cancelled'") || $row['status'] !== 'cancelled');
            }));
            if (str_contains($sql, 'ORDER BY created_at DESC, id DESC')) {
                // Finite storage model of MySQL DESC: dated rows before NULL; equal dates (including two NULLs) use id.
                usort($rows, static function($left, $right) {
                    if ($left['created_at'] === null && $right['created_at'] !== null) { return 1; }
                    if ($left['created_at'] !== null && $right['created_at'] === null) { return -1; }
                    $date = strcmp((string) $right['created_at'], (string) $left['created_at']);
                    return $date !== 0 ? $date : ((int) $right['id'] <=> (int) $left['id']);
                });
            } elseif (str_contains($sql, 'ORDER BY id DESC')) {
                usort($rows, static fn($left, $right) => (int) $right['id'] <=> (int) $left['id']);
            } else { throw new \RuntimeException('unmodelled current-label ordering'); }
            if (str_contains($sql, 'LIMIT 1')) { $rows = array_slice($rows, 0, 1); }
            $this->label_reads[] = ['sql' => $sql, 'selected' => $rows[0]['id'] ?? null];
            return $rows;
        }
    }
}
namespace YangSheep\YSCartPaynow {
    final class Plugin { public static function is_callback_processing_enabled(): bool { return true; } }
}
namespace YangSheep\Ecommerce\Utils {
    final class YSLogger { public static function __callStatic($name, $args): void {} }
}
namespace YangSheep\Ecommerce\Admin {
    final class YSOrderAdmin { public static int $notes = 0; public static function log_order_event_once(...$args): bool { ++self::$notes; return true; } }
}
namespace YangSheep\Ecommerce\Models {
    final class YSOrder {
        public static object $order;
        public static int $writes = 0;
        public static function forget($id): void {}
        public static function find($id) { return self::$order; }
        public static function transition_status(...$args): string { ++self::$writes; return 'unexpected'; }
    }
}
namespace YangSheep\Ecommerce\Services\Shipping {
    final class YSShippingDeliveryCompletion {
        public static array $calls = [];
        public static function capture_source_scope(?object $db): ?array { return $db ? ['db' => $db, 'prefix' => $db->prefix, 'dbname' => $db->dbname, 'handle' => $db->dbh] : null; }
        public static function observe_callback(int $order_id, int $label_id, array $binding, string $code, array $receipt, ?object $verified_db = null, ?array $source_scope = null): array {
            self::$calls[] = func_get_args();
            return ['success' => true, 'completed' => true, 'outcome' => 'completed'];
        }
    }
}

namespace {
    $source_root = dirname(__DIR__, 2);
    foreach ($argv as $arg) { if (str_starts_with($arg, '--source-root=')) { $source_root = substr($arg, 14); } }
    // Load the real callback constant surface; keep every original input and assertion.
    require_once $source_root . '/src/Shipping/Paynow/YSPaynowStatusCallback.php';
    require_once $source_root . '/src/Shipping/Paynow/YSPaynowPickupCompletion.php';
    $consumer = \YangSheep\YSCartPaynow\Shipping\Paynow\YSPaynowPickupCompletion::class;
    $service = \YangSheep\Ecommerce\Services\Shipping\YSShippingDeliveryCompletion::class;
    $model = \YangSheep\Ecommerce\Models\YSOrder::class;
    $callback = \YangSheep\YSCartPaynow\Shipping\Paynow\YSPaynowStatusCallback::class;
    $pass = 0; $fail = 0;
    $check = static function(string $name, bool $ok) use (&$pass, &$fail): void {
        if ($ok) { ++$pass; echo "PASS $name\n"; } else { ++$fail; echo "FAIL $name\n"; }
    };
    $label = static fn(int $id, ?string $created_at, array $extra = []): array => array_replace([
        'id' => (string) $id, 'order_id' => '7', 'provider' => 'paynow', 'shipping_method' => 'ys_ec_paynow_ship_711',
        'logistics_subtype' => '711', 'merchant_trade_no' => 'M-7', 'provider_trade_no' => 'P-7',
        'is_cancelled' => '0', 'status' => 'delivered', 'status_code' => '8000', 'created_at' => $created_at,
    ], $extra);
    $run = static function(string $name, array $rows, int $receipt_label, bool $expected, int $replays = 1) use ($consumer, $service, $model, $callback, $check): void {
        $facts = ['label_id' => (string) $receipt_label, 'orderno' => 'M-7', 'OriginOrderno' => '7', 'PayNowLogisticCode' => '8000',
            'Detail_Status_Description' => '已取貨', 'paymentno' => 'PICKUP', 'StoreDate' => '', 'StoreTime' => '', 'LogisticNumber' => 'P-7'];
        $event = hash('sha256', wp_json_encode($facts, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES));
        $db = new CurrentLabelDb(); $GLOBALS['wpdb'] = $db;
        foreach ($rows as $row) { $row['status_detail'] = wp_json_encode($facts); $db->labels[] = $row; }
        $db->logs[] = ['id' => '1', 'order_id' => 7, 'action' => $callback::ACTION, 'idempotency_key' => $event, 'meta' => wp_json_encode($facts)];
        $model::$order = (object) ['id' => 7, 'status' => 'processing', 'paid_at' => '2026-12-10 01:00:00',
            'shipping_method_id' => 'ys_ec_paynow_ship_711', 'shipping_provider' => 'paynow', 'shipping_status' => 'delivered',
            'shipping_status_detail' => wp_json_encode(['pipeline' => 'delivered', 'history' => [], 'paynow_last' => array_diff_key($facts, ['label_id' => true])]),
            'payment_method' => 'card', 'gateway_id' => 'card', 'fulfillment_snapshot' => null];
        $service::$calls = []; $model::$writes = 0;
        for ($i = 0; $i < $replays; ++$i) { $consumer::observe_committed_callback(7, $event, $db, $service::capture_source_scope($db)); }
        $check($name . ' committed consumer decision', count($service::$calls) === ($expected ? $replays : 0));
        if ($expected) {
            $check($name . ' both current-label reads select receipt label', count($db->label_reads) === 2 * $replays && count(array_filter($db->label_reads, static fn($read) => $read['selected'] === (string) $receipt_label)) === 2 * $replays);
            $call = $service::$calls[0] ?? [];
            $check($name . ' receipt tuple and source fence survive bridge', count($call) === 7 && $call[1] === $receipt_label && $call[2]['provider_trade_no'] === 'P-7'
                && $call[4]['event_id'] === $event && $call[4]['facts'] === $facts && $call[5] === $db && $call[6] === $service::capture_source_scope($db));
        }
        $check($name . ' no duplicate legacy writer', $model::$writes === 0 && \YangSheep\Ecommerce\Admin\YSOrderAdmin::$notes === 0);
    };
    $run('newer timestamp beats higher id', [$label(17, '2026-12-11 09:00:00'), $label(88, '2026-12-10 09:00:00')], 17, true);
    $run('equal timestamps choose higher id', [$label(17, '2026-12-11 09:00:00'), $label(88, '2026-12-11 09:00:00')], 88, true);
    $run('dated row beats NULL higher id', [$label(17, '2026-12-11 09:00:00'), $label(88, null)], 17, true);
    $run('two NULL timestamps choose higher id', [$label(17, null), $label(88, null)], 88, true);
    $run('cancel flag excludes newer row', [$label(17, '2026-12-11 09:00:00'), $label(88, '2026-12-12 09:00:00', ['is_cancelled' => '1'])], 17, true);
    $run('cancel status excludes newer row', [$label(17, '2026-12-11 09:00:00'), $label(88, '2026-12-12 09:00:00', ['status' => 'cancelled'])], 17, true);
    $run('other order excludes newer row', [$label(17, '2026-12-11 09:00:00'), $label(88, '2026-12-12 09:00:00', ['order_id' => '8'])], 17, true);
    $run('older receipt cannot complete newer active label', [$label(17, '2026-12-10 09:00:00'), $label(88, '2026-12-11 09:00:00')], 17, false);
    $run('latest label tuple mismatch remains rejected', [$label(17, '2026-12-11 09:00:00', ['provider_trade_no' => 'OTHER'])], 17, false);
    $run('exact receipt replay still delegates same current label', [$label(17, '2026-12-11 09:00:00'), $label(88, '2026-12-10 09:00:00')], 17, true, 2);
    echo "SUMMARY passed=$pass failed=$fail native_db=NOT_RUN network=NOT_RUN child_processes=0\n";
    exit($fail ? 1 : 0);
}
