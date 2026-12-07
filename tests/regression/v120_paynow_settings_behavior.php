<?php
/** Offline settings rendering and credential persistence behavior. */
declare(strict_types=1);

namespace {
	define('ABSPATH', __DIR__);
	$GLOBALS['pn_settings'] = [];
	$GLOBALS['pn_allowed'] = true;
	$GLOBALS['pn_nonce'] = 0;
	$GLOBALS['pn_token_calls'] = 0;
	$GLOBALS['pn_plain_rest'] = false;
	function current_user_can($cap): bool { return $GLOBALS['pn_allowed'] && $cap === 'manage_options'; }
	function __($s, $domain = ''): string { return (string) $s; }
	function esc_html__($s, $domain = ''): string { return esc_html(__($s, $domain)); }
	function esc_attr__($s, $domain = ''): string { return esc_attr(__($s, $domain)); }
	function esc_html_e($s, $domain = ''): void { echo esc_html(__($s, $domain)); }
	function esc_attr_e($s, $domain = ''): void { echo esc_attr(__($s, $domain)); }
	function esc_html($s): string { return htmlspecialchars((string) $s, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8'); }
	function esc_attr($s): string { return esc_html($s); }
	function esc_url($s): string { return esc_attr($s); }
	function wp_unslash($s) { return is_array($s) ? array_map('wp_unslash', $s) : stripslashes((string) $s); }
	function sanitize_text_field($s): string { return trim(strip_tags((string) $s)); }
	function wp_die($s, $title = '', $args = []): void { throw new \RuntimeException('denied'); }
	function check_admin_referer($action): void { ++$GLOBALS['pn_nonce']; if ($GLOBALS['pn_nonce_bad'] ?? false) { throw new \RuntimeException('nonce'); } }
	function wp_nonce_field($action, $name = '_wpnonce'): void { echo '<input type="hidden" name="' . esc_attr($name) . '" value="synthetic-nonce">'; }
	function admin_url($path = ''): string { return 'https://example.invalid/wp-admin/' . $path; }
	function rest_url($path = ''): string { return $GLOBALS['pn_plain_rest'] ? 'https://example.invalid/?rest_route=/' . $path : 'https://example.invalid/wp-json/' . $path; }
	function add_query_arg($key, $value, $url): string { return $url . (str_contains($url, '?') ? '&' : '?') . rawurlencode($key) . '=' . rawurlencode($value); }
	function wp_safe_redirect($url): void { $GLOBALS['pn_redirect'] = $url; throw new \RuntimeException('redirect'); }
	function checked($a, $b = true, $echo = true): string { $s = $a == $b ? ' checked="checked"' : ''; if ($echo) { echo $s; } return $s; }
	function add_action(...$args): void {}
	function wp_json_encode($data, $flags = 0): string { return json_encode($data, $flags | JSON_THROW_ON_ERROR); }
}

namespace YangSheep\Ecommerce {
	final class YSEcommerce {
		public static function get_instance(): self { return new self(); }
		public function get_setting($key, $default = '') { return $GLOBALS['pn_settings'][$key] ?? $default; }
		public function update_setting($key, $value): void { $GLOBALS['pn_settings'][$key] = $value; }
	}
}
namespace YangSheep\Ecommerce\Utils {
	final class YSCrypto {
		public static function encrypt_for_storage(#[\SensitiveParameter] string $value): string { return 'test-encrypted:' . base64_encode($value); }
	}
}
namespace YangSheep\YSCartPaynow {
	final class Plugin { public static function manifest(): array { return []; } }
}
namespace YangSheep\YSCartPaynow\Shipping\Paynow {
	final class YSPaynowCredentials {
		public static function user_account(): string { return (string) ($GLOBALS['pn_settings']['shipping_paynow_user_account'] ?? ''); }
		public static function apicode(): string { $s = (string) ($GLOBALS['pn_settings']['shipping_paynow_apicode'] ?? ''); return str_starts_with($s, 'test-encrypted:') ? (string) base64_decode(substr($s, 15)) : ''; }
		public static function testmode(): bool { return !empty($GLOBALS['pn_settings']['shipping_paynow_testmode']); }
		public static function ready(): bool { return self::user_account() !== '' && self::apicode() !== ''; }
		public static function ensure_status_token(): string { ++$GLOBALS['pn_token_calls']; return ($GLOBALS['pn_token_unavailable'] ?? false) ? '' : str_repeat('t', 48); }
	}
}
namespace YangSheep\Ecommerce\Admin {
	final class YSAdminApp { public static function open(...$args): void { echo '<main>'; } public static function close(): void { echo '</main>'; } }
}
namespace YangSheep\Ecommerce\Admin\Partials {
	final class YSAdminKpiPartial { public static function grid_open(): void { echo '<div data-central="kpi-grid">'; } public static function grid_close(): void { echo '</div>'; } public static function card(array $a): void { echo '<div data-central="kpi-card">' . \esc_html($a['label']) . ':' . \esc_html($a['value']) . '</div>'; } }
	final class YSAdminTablePartial { public static function open(array $a = []): void { echo '<section><h2>' . \esc_html($a['title'] ?? '') . '</h2><table>'; } public static function head(array $a): void { echo '<thead><tr>'; foreach ($a as $v) { echo '<th>' . \esc_html($v) . '</th>'; } echo '</tr></thead>'; } public static function cell_open(array $a = []): void { echo '<td>'; } public static function cell_close(): void { echo '</td>'; } public static function close(array $a = []): void { echo '</table></section>'; } }
	final class YSAdminNoticePartial { public static function render(array $a = []): void { echo '<div data-central="notice" role="status">' . \esc_html($a['text'] ?? '') . '</div>'; } }
	final class YSAdminSurfacePartial { public static function open(array $a = []): void { echo '<section data-central="surface"><h2>' . \esc_html($a['title'] ?? '') . '</h2>'; } public static function close(): void { echo '</section>'; } }
	final class YSAdminLayoutPartial {
		public static function stack_open(array $a = []): void { echo '<div data-central="stack">'; } public static function stack_close(): void { echo '</div>'; }
		public static function cluster_open(array $a = []): void { echo '<div data-central="cluster">'; } public static function cluster_close(): void { echo '</div>'; }
		public static function row_open(array $a = []): void { echo '<div data-central="row">'; } public static function row_close(): void { echo '</div>'; }
		public static function col_open(array $a = []): void { echo '<div>'; } public static function col_close(): void { echo '</div>'; }
	}
	final class YSAdminTextPartial { public static function render(array $a = []): void { if (($a['text'] ?? '') === '' && ($a['live'] ?? '') === '') { echo '<!-- text required -->'; return; } $tag = isset($a['href']) ? 'a' : ($a['tag'] ?? 'p'); echo '<' . $tag; foreach (['href', 'target', 'rel', 'id'] as $k) { if (isset($a[$k])) { echo ' ' . $k . '="' . \esc_attr($a[$k]) . '"'; } } if (isset($a['live'])) { echo ' aria-live="' . \esc_attr($a['live']) . '"'; } foreach (($a['attrs'] ?? []) as $k => $v) { echo ' ' . \esc_attr($k) . '="' . \esc_attr($v) . '"'; } echo '>' . \esc_html($a['text'] ?? '') . '</' . $tag . '>'; } }
	final class YSAdminButtonPartial { public static function render(array $a = []): void { echo '<button data-central="button" type="' . \esc_attr($a['type'] ?? 'button') . '"'; if (isset($a['a11y']['aria_label'])) { echo ' aria-label="' . \esc_attr($a['a11y']['aria_label']) . '"'; } foreach (($a['attrs'] ?? []) as $k => $v) { echo ' ' . \esc_attr($k) . '="' . \esc_attr($v) . '"'; } echo '>' . \esc_html($a['label'] ?? '') . '</button>'; } }
	final class YSAdminFieldPartial {
		public static function open(array $a = []): void {
			$c = $a['control'] ?? []; echo '<div data-central="field"><label for="' . \esc_attr($a['for'] ?? '') . '">' . \esc_html($a['label'] ?? '') . '</label>';
			if ($c) { echo '<input id="' . \esc_attr($a['for'] ?? '') . '" type="' . \esc_attr($c['input_type'] ?? ($c['type'] === 'toggle' ? 'checkbox' : 'text')) . '" name="' . \esc_attr($c['name'] ?? '') . '" value="' . \esc_attr($c['value'] ?? '') . '"'; foreach (($c['attrs'] ?? []) as $k => $v) { echo ' ' . \esc_attr($k) . '="' . \esc_attr($v) . '"'; } echo '>'; }
			echo '<small>' . \esc_html($a['hint'] ?? '') . '</small>';
		}
		public static function close(): void { echo '</div>'; }
	}
	final class YSAdminFormPartial { public static function render(array $a): void { echo '<form data-central="form" method="post" action="' . \esc_attr($a['action'] ?? '') . '">'; foreach (($a['hidden'] ?? []) as $k => $v) { echo '<input type="hidden" name="' . \esc_attr($k) . '" value="' . \esc_attr($v) . '">'; } ($a['body'])(); echo '</form>'; } }
}
namespace {
	$root = dirname(__DIR__, 2);
	require $root . '/src/Admin/PaynowSettings.php';
	$pass = 0; $failed = [];
	function pn_check(string $label, bool $ok): void { global $pass, $failed; if ($ok) { ++$pass; echo '[PASS] ' . $label . "\n"; } else { $failed[] = $label; echo '[FAIL] ' . $label . "\n"; } }
	function pn_render(): string { ob_start(); \YangSheep\YSCartPaynow\Admin\PaynowSettings::render_page(); return (string) ob_get_clean(); }
	$html = pn_render();
	pn_check('only PayNow account and API password fields', str_contains($html, 'name="shipping_paynow_user_account"') && str_contains($html, 'name="shipping_paynow_apicode"'));
	pn_check('legacy merchant and hashes removed from output', !preg_match('/name="shipping_paynow_(?:merchant_id|hash_key|hash_iv)"/', $html));
	pn_check('missing credentials warning at top and credentials card', substr_count($html, '缺少：會員帳號、API 密碼') === 2 && substr_count($html, 'PayNow 物流不會出現在結帳頁') >= 2);
	pn_check('missing warning before credentials card', strpos($html, '缺少：會員帳號、API 密碼') !== false && strpos($html, 'API 基本設定') !== false && strpos($html, '缺少：會員帳號、API 密碼') < strpos($html, 'API 基本設定'));
	pn_check('missing warnings use central notices', substr_count($html, 'data-central="notice"') >= 2);
	pn_check('callback card separate from headless developer section', strpos($html, 'PayNow 後台要填的網址') < strpos($html, 'Headless 開發者'));
	pn_check('store callback fixed route', str_contains($html, '/wp-json/ys-ecommerce/v1/paynow/store-callback'));
	pn_check('status callback contains complete token', str_contains($html, '/wp-json/ys-ecommerce/v1/paynow/status-callback?token=' . str_repeat('t', 48)));
	pn_check('callback setup destination includes store and status fields', str_contains($html, '分店物流服務設定') && str_contains($html, '店號回傳網址') && str_contains($html, '物流回傳網址'));
	pn_check('map-url developer warning', str_contains($html, '給自建前台呼叫，不要貼到 PayNow 後台'));
	pn_check('three accessible copy buttons', substr_count($html, 'data-paynow-copy-target=') === 3 && substr_count($html, 'aria-label="複製') === 3);
	pn_check('copy-only URLs do not become submitted setting fields', !preg_match('/name="paynow-(?:store-callback-url|status-callback-url|map-url)"/', $html));
	preg_match('/var messages = (\{.*?\});/', $html, $copy_json);
	$copy_messages = json_decode($copy_json[1] ?? '{}', true);
	pn_check('copy feedback is polite live status', substr_count($html, 'aria-live="polite"') === 3 && ($copy_messages['copied'] ?? '') === '已複製' && str_contains($copy_messages['failed'] ?? '', '複製失敗'));
	pn_check('manual uses verified local PayNow page and safe new window', str_contains($html, 'https://doc-yscart.wppro.cloud/ys-cart-paynow/') && str_contains($html, '操作手冊（另開新視窗）') && str_contains($html, 'target="_blank" rel="noopener noreferrer"'));
	pn_check('manual link clarifies active credential fields', str_contains($html, '請以本頁的會員帳號與 API 密碼欄位為準。'));
	pn_check('four status cards use central KPI component', substr_count($html, 'data-central="kpi-card"') === 4);
	pn_check('all sender labels precede controls', preg_match('/<label[^>]*>寄件地址<\/label>.*?<input[^>]*name="shipping_paynow_sender_address"/s', $html) === 1);
	pn_check('central form and save row', str_contains($html, 'data-central="form"') && str_contains($html, 'data-central="cluster"') && str_contains($html, 'type="submit"') && str_contains($html, '儲存 PayNow 設定'));
	pn_check('save row follows all settings cards', strpos($html, '儲存 PayNow 設定') > strpos($html, 'Headless 開發者'));
	pn_check('all four shipping methods remain documented', str_contains($html, 'PayNow 7-ELEVEN 超商取貨') && str_contains($html, 'PayNow 全家超商取貨') && str_contains($html, 'PayNow 萊爾富超商取貨') && str_contains($html, 'PayNow 黑貓宅配'));
	pn_check('no inline CSS', !preg_match('/\sstyle=|\.style\./', $html));
	pn_check('no native dialogs or network in copy glue', !preg_match('/\b(?:fetch|alert|prompt|confirm)\s*\(/', $html));
	$GLOBALS['pn_plain_rest'] = true; $html = pn_render();
	pn_check('plain permalink callback appends token with ampersand', str_contains(html_entity_decode($html), 'rest_route=/ys-ecommerce/v1/paynow/status-callback&token='));
	$GLOBALS['pn_plain_rest'] = false;
	$GLOBALS['pn_token_unavailable'] = true; $html = pn_render();
	pn_check('unavailable durable token does not offer incomplete status URL', !str_contains($html, 'id="paynow-status-callback-url"') && str_contains($html, '貨態回傳密鑰尚未就緒'));
	$GLOBALS['pn_token_unavailable'] = false;
	$GLOBALS['pn_settings'] = ['shipping_paynow_user_account' => 'test-account', 'shipping_paynow_apicode' => 'test-encrypted:' . base64_encode('fixture-only-api')];
	$html = pn_render();
	pn_check('ready credentials remove missing warning', !str_contains($html, '缺少：'));
	pn_check('stored password and ciphertext are never rendered', !str_contains($html, 'fixture-only-api') && !str_contains($html, 'test-encrypted:'));
	$GLOBALS['pn_settings']['shipping_paynow_apicode'] = 'unreadable-ciphertext'; $html = pn_render();
	pn_check('unreadable API password fails readiness', substr_count($html, '缺少：API 密碼') === 2);
	$GLOBALS['pn_settings'] = []; $_POST = ['shipping_paynow_user_account' => ' account ', 'shipping_paynow_apicode' => 'fixture-only-api', 'shipping_paynow_testmode' => '1', 'shipping_paynow_merchant_id' => 'ignore', 'shipping_paynow_hash_key' => 'ignore'];
	try { \YangSheep\YSCartPaynow\Admin\PaynowSettings::handle_save(); } catch (\RuntimeException $e) { pn_check('save completes through redirect', $e->getMessage() === 'redirect'); }
	pn_check('account saved under correct setting key', ($GLOBALS['pn_settings']['shipping_paynow_user_account'] ?? '') === 'account');
	pn_check('API password is encrypted for storage', ($GLOBALS['pn_settings']['shipping_paynow_apicode'] ?? '') === 'test-encrypted:' . base64_encode('fixture-only-api'));
	pn_check('legacy posted credentials not saved', !isset($GLOBALS['pn_settings']['shipping_paynow_merchant_id']) && !isset($GLOBALS['pn_settings']['shipping_paynow_hash_key']) && !isset($GLOBALS['pn_settings']['shipping_paynow_hash_iv']));
	pn_check('nonce is checked before save', $GLOBALS['pn_nonce'] === 1);
	$encrypted = $GLOBALS['pn_settings']['shipping_paynow_apicode'] ?? ''; $_POST['shipping_paynow_apicode'] = '';
	try { \YangSheep\YSCartPaynow\Admin\PaynowSettings::handle_save(); } catch (\RuntimeException $e) {}
	pn_check('blank password preserves stored ciphertext', ($GLOBALS['pn_settings']['shipping_paynow_apicode'] ?? '') === $encrypted && $encrypted !== '');
	$before = $GLOBALS['pn_settings']; $GLOBALS['pn_nonce_bad'] = true; $_POST['shipping_paynow_user_account'] = 'changed';
	try { \YangSheep\YSCartPaynow\Admin\PaynowSettings::handle_save(); } catch (\RuntimeException $e) {}
	pn_check('invalid nonce causes zero setting writes', $before === $GLOBALS['pn_settings']); $GLOBALS['pn_nonce_bad'] = false;
	$GLOBALS['pn_allowed'] = false; $calls = $GLOBALS['pn_token_calls'];
	try { pn_render(); } catch (\RuntimeException $e) { while (ob_get_level()) { ob_end_clean(); } }
	pn_check('unauthorized render does not access status token', $calls === $GLOBALS['pn_token_calls']);
	try { \YangSheep\YSCartPaynow\Admin\PaynowSettings::handle_save(); } catch (\RuntimeException $e) {}
	pn_check('unauthorized save causes zero setting writes', $before === $GLOBALS['pn_settings']);
	echo json_encode(['pass' => $pass, 'failed' => $failed], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES), "\n";
	exit($failed ? 1 : 0);
}
