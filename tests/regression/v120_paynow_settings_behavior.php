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
	function sanitize_email($s): string { return (string) filter_var($s, FILTER_SANITIZE_EMAIL); }
	function is_email($s) { return filter_var($s, FILTER_VALIDATE_EMAIL); }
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
namespace YangSheep\Ecommerce\Shipping { interface YSShippingInterface {} }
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
	final class YSAdminApp {
		public static array $args = [];
		public static function open(...$args): void {
			self::$args = $args;
			echo '<main><header data-central="page-head">';
			foreach (($args[2] ?? []) as $a) { echo '<a data-head-action href="' . \esc_attr($a['href'] ?? '') . '">' . \esc_html($a['label'] ?? '') . '</a>'; }
			if (isset($args[4]['save']['form'])) { echo '<button data-head-save type="submit" form="' . \esc_attr($args[4]['save']['form']) . '">' . \esc_html($args[4]['save']['label'] ?? '') . '</button>'; }
			echo '</header>';
		}
		public static function close(): void { echo '</main>'; }
	}
}
namespace YangSheep\Ecommerce\Core\Provider {
	final class YSProviderLifecycleState { public static bool $enabled = true; public static function is_provider_enabled($id, $manifest = []): bool { return self::$enabled && 'ys_paynow' === $id; } }
}
namespace YangSheep\Ecommerce\Admin\Partials {
	final class YSAdminKpiPartial { public static function grid_open(): void { echo '<div data-central="kpi-grid">'; } public static function grid_close(): void { echo '</div>'; } public static function card(array $a): void { echo '<div data-central="kpi-card">' . \esc_html($a['label']) . ':' . \esc_html($a['value']) . '</div>'; } }
	final class YSAdminTablePartial { public static function open(array $a = []): void { echo '<section><h2>' . \esc_html($a['title'] ?? '') . '</h2><table>'; } public static function head(array $a): void { echo '<thead><tr>'; foreach ($a as $v) { echo '<th>' . \esc_html($v) . '</th>'; } echo '</tr></thead>'; } public static function cell_open(array $a = []): void { echo '<td>'; } public static function cell_close(): void { echo '</td>'; } public static function close(array $a = []): void { echo '</table></section>'; } }
	final class YSAdminNoticePartial { public static function render(array $a = []): void { echo '<div data-central="notice" role="status">' . \esc_html($a['text'] ?? '') . '</div>'; } public static function feedback(array $a): void { echo '<span data-feedback="' . \esc_attr($a['tone'] ?? 'success') . '" data-query="' . \esc_attr(implode(' ', $a['query_keys'] ?? [])) . '">' . \esc_html($a['text'] ?? '') . '</span>'; } }
	final class YSAdminSurfacePartial { public static function open(array $a = []): void { echo '<section data-central="surface"><h2>' . \esc_html($a['title'] ?? '') . '</h2>'; } public static function close(): void { echo '</section>'; } }
	final class YSAdminLayoutPartial {
		public static function stack_open(array $a = []): void { echo '<div data-central="stack">'; } public static function stack_close(): void { echo '</div>'; }
		public static function cluster_open(array $a = []): void { echo '<div data-central="cluster">'; } public static function cluster_close(): void { echo '</div>'; }
		public static function row_open(array $a = []): void { echo '<div data-central="row">'; } public static function row_close(): void { echo '</div>'; }
		public static function col_open(array $a = []): void { echo '<div>'; } public static function col_close(): void { echo '</div>'; }
	}
	final class YSAdminTextPartial { public static function render(array $a = []): void { if (($a['text'] ?? '') === '' && ($a['live'] ?? '') === '') { echo '<!-- text required -->'; return; } $tag = isset($a['href']) ? 'a' : ($a['tag'] ?? 'p'); echo '<' . $tag; foreach (['href', 'target', 'rel', 'id'] as $k) { if (isset($a[$k])) { echo ' ' . $k . '="' . \esc_attr($a[$k]) . '"'; } } if (isset($a['live'])) { echo ' aria-live="' . \esc_attr($a['live']) . '"'; } foreach (($a['attrs'] ?? []) as $k => $v) { echo ' ' . \esc_attr($k) . '="' . \esc_attr($v) . '"'; } foreach (['tone', 'size'] as $k) { if (isset($a[$k])) { echo ' data-text-' . $k . '="' . \esc_attr((string) $a[$k]) . '"'; } } echo '>' . \esc_html($a['text'] ?? '') . '</' . $tag . '>'; } }
	final class YSAdminButtonPartial { public static function render(array $a = []): void { echo '<button data-central="button" type="' . \esc_attr($a['type'] ?? 'button') . '"'; if (isset($a['a11y']['aria_label'])) { echo ' aria-label="' . \esc_attr($a['a11y']['aria_label']) . '"'; } foreach (($a['attrs'] ?? []) as $k => $v) { echo ' ' . \esc_attr($k) . '="' . \esc_attr($v) . '"'; } echo '>' . \esc_html($a['label'] ?? '') . '</button>'; } }
	final class YSAdminFieldPartial {
		public static function open(array $a = []): void {
			$c = $a['control'] ?? []; echo '<div data-central="field"><label for="' . \esc_attr($a['for'] ?? '') . '">' . \esc_html($a['label'] ?? '') . '</label>';
			if ('select' === ($c['type'] ?? '')) { echo '<select id="' . \esc_attr($a['for'] ?? '') . '" name="' . \esc_attr($c['name'] ?? '') . '">'; foreach ($c['options'] as $k => $v) { echo '<option value="' . \esc_attr($k) . '"' . ((string) $k === (string) ($c['value'] ?? '') ? ' selected' : '') . '>' . \esc_html($v) . '</option>'; } echo '</select>'; }
			elseif ($c) { echo '<input id="' . \esc_attr($a['for'] ?? '') . '" type="' . \esc_attr($c['input_type'] ?? ($c['type'] === 'toggle' ? 'checkbox' : 'text')) . '" name="' . \esc_attr($c['name'] ?? '') . '" value="' . \esc_attr($c['value'] ?? '') . '"'; foreach (($c['attrs'] ?? []) as $k => $v) { echo ' ' . \esc_attr($k) . '="' . \esc_attr($v) . '"'; } echo '>' . (isset($c['suffix']) ? '<span data-unit>' . \esc_html($c['suffix']) . '</span>' : ''); }
			if (($a['error'] ?? '') !== '') { echo '<div role="alert">' . \esc_html($a['error']) . '</div>'; }
			echo '<small>' . \esc_html($a['hint'] ?? '') . '</small>';
		}
		public static function close(): void { echo '</div>'; }
	}
	final class YSAdminFormPartial { public static function render(array $a): void { echo '<form id="' . \esc_attr($a['id'] ?? '') . '" data-central="form" method="post" action="' . \esc_attr($a['action'] ?? '') . '">'; foreach (($a['hidden'] ?? []) as $k => $v) { echo '<input type="hidden" name="' . \esc_attr($k) . '" value="' . \esc_attr($v) . '">'; } ($a['body'])(); echo '</form>'; } }
}
namespace {
	$root = $argv[1] ?? dirname(__DIR__, 2);
	require $root . '/src/Admin/PaynowSettings.php';
	require $root . '/src/Shipping/Paynow/YSPaynowShipping.php';
	require $root . '/src/Shipping/Paynow/YSPaynowShippingTcat.php';
	$pass = 0; $failed = [];
	function pn_check(string $label, bool $ok): void { global $pass, $failed; if ($ok) { ++$pass; echo '[PASS] ' . $label . "\n"; } else { $failed[] = $label; echo '[FAIL] ' . $label . "\n"; } }
	function pn_render(): string { ob_start(); \YangSheep\YSCartPaynow\Admin\PaynowSettings::render_page(); return (string) ob_get_clean(); }
	/** 1.1.20 起後台提示一律是一般說明文字：中央 Text 元件的灰色 13px 段落，不是帶色框的 Notice。 */
	function pn_note(string $text, bool $live = false): string { return '<p' . ($live ? ' aria-live="polite"' : '') . ' data-text-tone="muted" data-text-size="13">' . esc_html($text) . '</p>'; }
	$settings_source = (string) file_get_contents($root . '/src/Admin/PaynowSettings.php');
	pn_check('settings page has no warning-tone notice or warning icon', !str_contains($settings_source, "'tone' => 'warning'") && !str_contains($settings_source, "'dashicon' => 'warning'"));
	pn_check('the only notice left is the green save confirmation', 1 === substr_count($settings_source, 'YSAdminNoticePartial::render(') && str_contains($settings_source, "YSAdminNoticePartial::render( [ 'text' => __( '設定已儲存。', 'ys-cart-paynow' ), 'tone' => 'success'"));
	$html = pn_render();
	pn_check('only PayNow account and API password fields', str_contains($html, 'name="shipping_paynow_user_account"') && str_contains($html, 'name="shipping_paynow_apicode"'));
	pn_check('legacy merchant and hashes removed from output', !preg_match('/name="shipping_paynow_(?:merchant_id|hash_key|hash_iv)"/', $html));
	pn_check('missing credentials warning at top and credentials card', substr_count($html, '缺少：會員帳號、API 密碼') === 2 && substr_count($html, 'PayNow 物流不會出現在結帳頁') >= 2);
	pn_check('missing warning before credentials card', strpos($html, '缺少：會員帳號、API 密碼') !== false && strpos($html, 'API 基本設定') !== false && strpos($html, '缺少：會員帳號、API 密碼') < strpos($html, 'API 基本設定'));
	pn_check('missing credentials are plain muted text, not notices', 2 === substr_count($html, pn_note('缺少：會員帳號、API 密碼。PayNow 物流不會出現在結帳頁，請填妥後儲存。')) && !str_contains($html, 'data-central="notice"'));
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
	$form_html = preg_match('/<form\b.*?<\/form>/s', $html, $form_match) ? $form_match[0] : '';
	$head = \YangSheep\Ecommerce\Admin\YSAdminApp::$args;
	pn_check('page-head save is bound to the central settings form', ($head[4]['save']['form'] ?? '') === 'ys-cart-paynow-settings-form' && ($head[4]['save']['label'] ?? '') === '儲存 PayNow 設定' && str_contains($html, '<form id="ys-cart-paynow-settings-form" data-central="form"'));
	pn_check('no second save row inside the settings form', $form_html !== '' && !str_contains($form_html, 'type="submit"') && !str_contains($form_html, '儲存 PayNow 設定') && !str_contains($form_html, '<h2>儲存設定</h2>'));
	pn_check('shipping settings link moved to page-head actions', 1 === count(array_filter($head[2] ?? [], static fn($a) => is_array($a) && ($a['label'] ?? '') === '前往物流設定' && ($a['href'] ?? '') === 'https://example.invalid/wp-admin/admin.php?page=ys-ec-shipping')) && !str_contains($form_html, '前往物流設定'));
	pn_check('provider status card reads core lifecycle state', str_contains($html, '供應商狀態:已啟用') && !str_contains($html, 'PayNow 物流供應商尚未啟用'));
	pn_check('TCAT parcel weight field defaults to reference 5 kg', preg_match('/<input id="shipping_paynow_tcat_weight" type="number" name="shipping_paynow_tcat_weight" value="5"[^>]*max="20"/', $html) === 1);
	pn_check('all four shipping methods remain documented', str_contains($html, 'PayNow 7-ELEVEN 超商取貨') && str_contains($html, 'PayNow 全家超商取貨') && str_contains($html, 'PayNow 萊爾富超商取貨') && str_contains($html, 'PayNow 黑貓宅配'));
	pn_check('no inline CSS', !preg_match('/\sstyle=|\.style\./', $html));
	pn_check('no native dialogs or network in copy glue', !preg_match('/\b(?:fetch|alert|prompt|confirm)\s*\(/', $html));
	\YangSheep\Ecommerce\Core\Provider\YSProviderLifecycleState::$enabled = false; $GLOBALS['pn_settings']['paynow_enabled'] = '1'; $html = pn_render();
	pn_check('core lifecycle disabled wins over legacy enabled key', str_contains($html, '供應商狀態:未啟用') && str_contains($html, 'PayNow 物流供應商尚未啟用'));
	pn_check('provider-disabled hint is plain muted text, not a notice', str_contains($html, pn_note('PayNow 物流供應商尚未啟用；請至供應商管理啟用，再到物流設定開啟需要的通道。')) && !str_contains($html, 'data-central="notice"'));
	\YangSheep\Ecommerce\Core\Provider\YSProviderLifecycleState::$enabled = true; unset($GLOBALS['pn_settings']['paynow_enabled']);
	$GLOBALS['pn_plain_rest'] = true; $html = pn_render();
	pn_check('plain permalink callback appends token with ampersand', str_contains(html_entity_decode($html), 'rest_route=/ys-ecommerce/v1/paynow/status-callback&token='));
	$GLOBALS['pn_plain_rest'] = false;
	$GLOBALS['pn_token_unavailable'] = true; $html = pn_render();
	pn_check('unavailable durable token does not offer incomplete status URL', !str_contains($html, 'id="paynow-status-callback-url"') && str_contains($html, '貨態回傳網址沒有產生'));
	pn_check('unavailable token hint is plain muted text, not a notice', str_contains($html, pn_note('貨態回傳網址沒有產生。請重新整理本頁，網址出現後再填到 PayNow 後台。')) && !str_contains($html, 'data-central="notice"'));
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
	$_POST['shipping_paynow_tcat_weight'] = '2.5';
	try { \YangSheep\YSCartPaynow\Admin\PaynowSettings::handle_save(); } catch (\RuntimeException $e) {}
	pn_check('valid TCAT parcel weight saved', ($GLOBALS['pn_settings']['shipping_paynow_tcat_weight'] ?? null) === '2.5' && !str_contains($GLOBALS['pn_redirect'] ?? '', 'tcat_weight_kept'));
	foreach (['25', '20.5', '1.2345', '0', '-1', 'abc'] as $bad_weight) {
		$_POST['shipping_paynow_tcat_weight'] = $bad_weight;
		try { \YangSheep\YSCartPaynow\Admin\PaynowSettings::handle_save(); } catch (\RuntimeException $e) {}
		pn_check('out-of-contract TCAT parcel weight ' . $bad_weight . ' keeps saved value and tells the operator', ($GLOBALS['pn_settings']['shipping_paynow_tcat_weight'] ?? null) === '2.5' && str_contains($GLOBALS['pn_redirect'] ?? '', 'updated=1&tcat_weight_kept=1'));
	}
	$_GET['tcat_weight_kept'] = '1'; $kept_html = pn_render(); unset($_GET['tcat_weight_kept']);
	pn_check('kept TCAT parcel weight is explained in plain muted text', str_contains($kept_html, pn_note('黑貓預設包裹重量需在 20 公斤以內、最多 5 個字元，這次沒有變更，沿用原本的值。', true)) && !str_contains($kept_html, 'data-central="notice"') && substr_count($kept_html, 'value="2.5"') === 1);
	$_POST['shipping_paynow_tcat_weight'] = '';
	try { \YangSheep\YSCartPaynow\Admin\PaynowSettings::handle_save(); } catch (\RuntimeException $e) {}
	pn_check('blank TCAT parcel weight returns to reference default', ($GLOBALS['pn_settings']['shipping_paynow_tcat_weight'] ?? null) === '');
	unset($_POST['shipping_paynow_tcat_weight']);

	// 黑貓宅配的預設溫層。重量加價、離島加價在一般結帳不會收，設定頁不放這三格；已經存的值不動，計算照舊。
	$tcat = 'shipping_ys_ec_paynow_ship_tcat_';
	$field = static fn(string $html, string $name): string => preg_match('~<div data-central="field"><label for="' . $name . '">.*?</small></div>~s', $html, $m) ? $m[0] : '';
	$save = static function(array $post): string { $keep = $_POST; $_POST = $post + $_POST; try { \YangSheep\YSCartPaynow\Admin\PaynowSettings::handle_save(); } catch (\RuntimeException $e) {} $_POST = $keep; return $GLOBALS['pn_redirect'] ?? ''; };
	$html = pn_render();
	pn_check('TCAT temperature is a select showing the current layer', str_contains($field($html, $tcat . 'temperature'), '<option value="normal" selected>常溫</option><option value="chilled">冷藏</option><option value="frozen">冷凍</option>'));
	pn_check('surcharges that checkout does not charge are not offered', !str_contains($html, 'surcharge') && !str_contains($html, '加價'));
	pn_check('TCAT temperature hint lists the unsaved base fees', str_contains($field($html, $tcat . 'temperature'), '現在常溫收 100 元、冷藏 150 元、冷凍 180 元'));
	$GLOBALS['pn_settings'][$tcat . 'base_fee'] = '120'; $one = $field(pn_render(), $tcat . 'temperature');
	pn_check('TCAT temperature hint says a saved base fee does not follow the layer', str_contains($one, '換溫層不會變') && !str_contains($one, '150 元'));
	unset($GLOBALS['pn_settings'][$tcat . 'base_fee']);
	$url = $save([]);
	pn_check('a form without the TCAT temperature leaves it untouched', [] === array_filter(array_keys($GLOBALS['pn_settings']), static fn($k) => str_starts_with($k, $tcat)) && !str_contains($url, 'tcat_temperature_kept'));
	$stored = [$tcat . 'weight_surcharge_threshold' => '10.5', $tcat . 'weight_surcharge_per_kg' => '20', $tcat . 'island_surcharge' => '80'];
	$GLOBALS['pn_settings'] = $stored + $GLOBALS['pn_settings'];
	$url = $save([$tcat . 'temperature' => 'chilled', $tcat . 'weight_surcharge_threshold' => '1', $tcat . 'weight_surcharge_per_kg' => '1', $tcat . 'island_surcharge' => '1']);
	pn_check('TCAT temperature is saved', 'chilled' === ($GLOBALS['pn_settings'][$tcat . 'temperature'] ?? null) && !str_contains($url, 'tcat_temperature_kept'));
	pn_check('saving this page never changes stored surcharges', $stored === array_intersect_key($GLOBALS['pn_settings'], $stored));
	$method = new \YangSheep\YSCartPaynow\Shipping\Paynow\YSPaynowShippingTcat();
	pn_check('stored surcharges are still calculated when weight and address are given', 190.0 === $method->calculate_cost([['line_total' => 500, 'weight' => 12, 'qty' => 1]]) && 270.0 === $method->calculate_cost([['line_total' => 500, 'weight' => 12, 'qty' => 1]], ['city' => '澎湖縣']));
	foreach (['hot', ''] as $bad) {
		$url = $save([$tcat . 'temperature' => $bad, 'shipping_paynow_sender_name' => 'name-' . $bad]);
		pn_check('TCAT temperature rejects ' . json_encode($bad) . ', keeps the old value and saves the rest', 'chilled' === $GLOBALS['pn_settings'][$tcat . 'temperature'] && 'name-' . $bad === $GLOBALS['pn_settings']['shipping_paynow_sender_name'] && str_ends_with($url, '&tcat_temperature_kept=1'));
	}
	$_GET = ['updated' => '1', 'tcat_temperature_kept' => '1']; $html = pn_render(); $_GET = [];
	pn_check('the rejected TCAT temperature shows one red line under itself', 1 === substr_count($html, 'role="alert"') && str_contains($field($html, $tcat . 'temperature'), '<div role="alert">這一格沒有儲存。請選常溫、冷藏或冷凍。</div>'));
	pn_check('a partial save is one failure toast, not a success message', str_contains($html, '<span data-feedback="danger" data-query="updated tcat_temperature_kept">其他設定已儲存。「預設溫層」沒有儲存，請改選後再按一次「儲存 PayNow 設定」。</span>') && !str_contains($html, '>設定已儲存。<'));
	foreach (array_keys($GLOBALS['pn_settings']) as $k) { if (str_starts_with($k, $tcat) || 'shipping_paynow_sender_name' === $k) { unset($GLOBALS['pn_settings'][$k]); } }
	$_POST['shipping_paynow_sender_email'] = '  sen\ der+shop@example.invalid  ';
	try { \YangSheep\YSCartPaynow\Admin\PaynowSettings::handle_save(); } catch (\RuntimeException $e) {}
	pn_check('sender email is sanitized and saved under the correct key', ($GLOBALS['pn_settings']['shipping_paynow_sender_email'] ?? null) === 'sender+shop@example.invalid');
	$email_html = pn_render();
	pn_check('sender email reads saved value through the central email field in sender section', preg_match('/寄件人資料.*?data-central="field".*?<label[^>]*>寄件人電子郵件<\/label>.*?<input[^>]*type="email"[^>]*name="shipping_paynow_sender_email"[^>]*value="sender\+shop@example.invalid"/s', $email_html) === 1);
	foreach (['broken-address', ['bad@example.invalid']] as $bad_email) {
		$_POST['shipping_paynow_sender_email'] = $bad_email;
		try { \YangSheep\YSCartPaynow\Admin\PaynowSettings::handle_save(); } catch (\RuntimeException $e) {}
		pn_check('invalid or array sender email preserves saved value and warns', ($GLOBALS['pn_settings']['shipping_paynow_sender_email'] ?? null) === 'sender+shop@example.invalid' && str_contains($GLOBALS['pn_redirect'] ?? '', 'sender_email_kept=1'));
	}
	$_GET['sender_email_kept'] = '1'; $email_html = pn_render(); unset($_GET['sender_email_kept']);
	pn_check('invalid sender email is explained in plain muted text', str_contains($email_html, pn_note('寄件人電子郵件格式不正確，這次沒有變更，請確認後再儲存。', true)) && !str_contains($email_html, 'data-central="notice"'));
	$_GET['updated'] = '1'; $saved_html = pn_render(); unset($_GET['updated']);
	pn_check('save confirmation stays a single status notice', 1 === substr_count($saved_html, 'data-central="notice"') && str_contains($saved_html, '設定已儲存。'));
	$_POST['shipping_paynow_sender_email'] = '';
	try { \YangSheep\YSCartPaynow\Admin\PaynowSettings::handle_save(); } catch (\RuntimeException $e) {}
	pn_check('blank sender email is saved empty to permit shop fallback', ($GLOBALS['pn_settings']['shipping_paynow_sender_email'] ?? null) === '' && !str_contains($GLOBALS['pn_redirect'] ?? '', 'sender_email_kept'));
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
