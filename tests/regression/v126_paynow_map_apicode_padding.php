<?php
/**
 * 選店地圖 apicode 加密：PayNow TripleDES 為 ECB + PaddingMode.Zeros，長度不是 8 的倍數要補 NUL。
 * 向量由獨立實作（.NET TripleDES，ECB、PaddingMode.Zeros）算出後寫死，不從被測函式產生。離線執行。
 * 用法：php v126_paynow_map_apicode_padding.php [外掛根目錄]
 */
declare(strict_types=1);

namespace YangSheep\Ecommerce\Utils {
	class YSLogger { public static array $events = []; public static function __callStatic($n, $a) { self::$events[] = [$n, $a]; } }
	class YSCrypto { public static function decrypt_from_storage($s) { return str_starts_with((string) $s, 'enc:') ? substr((string) $s, 4) : ''; } }
}
namespace YangSheep\Ecommerce {
	class YSEcommerce { public static array $settings = []; public static function get_instance() { return new self(); } public function get_setting($k, $d = '') { return self::$settings[$k] ?? $d; } }
}
namespace YangSheep\YSCartPaynow\Shipping\Paynow {
	/** 故障注入：只在旗標開啟時讓加密失敗，其餘原樣交給全域 openssl_encrypt。 */
	function openssl_encrypt(...$args) { return empty($GLOBALS['ys_force_openssl_failure']) ? \openssl_encrypt(...$args) : false; }
}
namespace {
	define('ABSPATH', __DIR__ . '/');
	define('MINUTE_IN_SECONDS', 60);
	$root = isset($argv[1]) ? rtrim($argv[1], '/\\') : dirname(__DIR__, 2);
	$GLOBALS['transients'] = [];
	function __($s, $d = null) { return $s; }
	function sanitize_key($s) { return preg_replace('/[^a-z0-9_\-]/', '', strtolower((string) $s)); }
	function sanitize_text_field($s) { return trim(strip_tags((string) $s)); }
	function wp_unslash($s) { return $s; }
	function get_current_user_id() { return 7; }
	function wp_generate_uuid4() { return '11111111-2222-4333-8444-555555555555'; }
	function set_transient($k, $v, $t) { $GLOBALS['transients'][$k] = $v; return true; }
	function get_transient($k) { return $GLOBALS['transients'][$k] ?? false; }
	function rest_url($p) { return 'https://offline.invalid/wp-json/' . $p; }
	function home_url($p = '') { return 'https://offline.invalid' . $p; }
	function esc_url_raw($s) { return $s; }
	function wp_validate_redirect($u, $d) { return str_starts_with($u, 'https://offline.invalid/') ? $u : $d; }
	function add_query_arg($a, $b = null, $c = null) { $args = is_array($a) ? $a : [$a => $b]; $url = is_array($a) ? $b : $c; return $url . (str_contains($url, '?') ? '&' : '?') . http_build_query($args); }
	spl_autoload_register(static function ($c) use ($root) { $p = 'YangSheep\\YSCartPaynow\\'; if (str_starts_with($c, $p)) { $f = $root . '/src/' . str_replace('\\', '/', substr($c, strlen($p))) . '.php'; if (is_file($f)) { require_once $f; } } });

	use YangSheep\YSCartPaynow\Shipping\Paynow\YSPaynowProtocol as P;
	use YangSheep\YSCartPaynow\Shipping\Paynow\YSPaynowStoreSelector as S;
	use YangSheep\Ecommerce\Utils\YSLogger as L;
	use YangSheep\Ecommerce\YSEcommerce as E;

	$pass = 0; $fail = 0;
	function check(string $name, bool $ok): void { global $pass, $fail; echo ($ok ? 'PASS ' : 'FAIL ') . $name . PHP_EOL; $ok ? ++$pass : ++$fail; }

	// PayNow 公開的協定金鑰：「1234567890」＋8 碼＋「123456」。
	const YS_TEST_MAP_KEY = '123456789070828783123456';
	// .NET TripleDES ECB + PaddingMode.Zeros 算出的已知向量（輸入全是合成值）。
	const YS_TEST_MAP_VECTORS = [
		'x'                        => 'homPbVC0IUU=',
		'Syn7cde'                  => 'wqutki3v/TY=',
		'Syn8code'                 => '5zxc8pGjpew=',
		'Syn9codes'                => '435oQAosicArNaRwyiA57w==',
		'0123456789ABcd'           => 'C8bqDcANKOfjamUlQ8HJLQ==',
		'Syn15code-abcde'          => '+xhL87tQHUssg5O+fZ3c2Q==',
		'Syn16code-abcdef'         => '1BvgUGWBPPnBPnITD2LQ6g==',
		'synthetic-api-12'         => 'ijO/61KcGrRJ3FkBO4S2FA==',
		'synthetic-api-123'        => 'ijO/61KcGrRJ3FkBO4S2FLqfiTi6bfFs',
		'Syn24code-abcdefghijklmn' => 'mCwwEF4dQfjBPnITD2LQ6jePbyOD2I9w',
	];

	/** 官方方式還原：des-ede3 不補位解密，再去掉結尾的 NUL。 */
	function ys_test_official_decrypt(string $b64): ?string {
		$raw = base64_decode($b64, true);
		if (!is_string($raw) || '' === $raw || 0 !== strlen($raw) % 8) { return null; }
		$plain = \openssl_decrypt($raw, 'des-ede3', YS_TEST_MAP_KEY, OPENSSL_RAW_DATA | OPENSSL_ZERO_PADDING);
		return is_string($plain) ? rtrim($plain, "\0") : null;
	}

	check('protocol helper available', class_exists(P::class));
	if (class_exists(P::class)) {
		L::$events = [];
		foreach (YS_TEST_MAP_VECTORS as $input => $expected) {
			$out = P::encrypt_map_apicode($input);
			echo 'OUT ' . $input . ' len=' . strlen($input) . ' ' . ('' === $out ? '(empty)' : $out) . PHP_EOL;
			check($input . ' (len ' . strlen($input) . ') matches the TripleDES ECB zero-padding vector', $out === $expected);
		}
		foreach (['Syn8code', 'Syn16code-abcdef', 'synthetic-api-12', 'Syn24code-abcdefghijklmn'] as $aligned) {
			$raw = base64_decode(P::encrypt_map_apicode($aligned), true);
			check($aligned . ' (len ' . strlen($aligned) . ', block multiple) adds no extra block', is_string($raw) && strlen($raw) === strlen($aligned));
		}

		$fourteen = '0123456789ABcd';
		$out14 = P::encrypt_map_apicode($fourteen);
		check('14-char code is encrypted (not empty)', '' !== $out14);
		check('14-char ciphertext is two blocks', 16 === strlen((string) base64_decode($out14, true)));
		check('14-char code decrypts back with the reference NUL padding', ys_test_official_decrypt($out14) === $fourteen);
		check('surrounding whitespace is still trimmed before padding', P::encrypt_map_apicode(" {$fourteen} \n") === YS_TEST_MAP_VECTORS[$fourteen]);
		check('aligned code with whitespace keeps its current output', P::encrypt_map_apicode(' Syn8code ') === YS_TEST_MAP_VECTORS['Syn8code']);
		check('blank code still returns an empty string', '' === P::encrypt_map_apicode('') && '' === P::encrypt_map_apicode("  \t"));
		check('successful encryption writes no log', [] === L::$events);

		L::$events = [];
		$GLOBALS['ys_force_openssl_failure'] = true;
		$failed = P::encrypt_map_apicode($fourteen);
		$GLOBALS['ys_force_openssl_failure'] = false;
		$logged = json_encode(L::$events, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_PARTIAL_OUTPUT_ON_ERROR);
		check('encryption failure returns an empty string', '' === $failed);
		check('encryption failure writes one plugin error log', 1 === count(L::$events) && 'error' === (L::$events[0][0] ?? ''));
		check('failure log never contains the API code or its ciphertext', is_string($logged) && !str_contains($logged, $fourteen) && !str_contains($logged, YS_TEST_MAP_VECTORS[$fourteen]) && !str_contains($logged, '0123456789'));
	}

	if (class_exists(S::class)) {
		E::$settings = ['shipping_paynow_user_account' => 'offline-account', 'shipping_paynow_apicode' => 'enc:0123456789ABcd', 'shipping_paynow_testmode' => '1', 'shipping_ys_ec_paynow_ship_711_enabled' => '1', 'paynow_enabled' => '1'];
		L::$events = [];
		$map = S::build_map_form_data('ys_ec_paynow_ship_711');
		check('store map URL builds with a 14-char API code', is_array($map) && str_contains((string) ($map['map_url'] ?? ''), '/paynow/store-map'));
		$form = is_array($map) ? S::get_map_request((string) $map['temp_id']) : false;
		check('store map form posts the NUL-padded ciphertext', is_array($form) && ($form['fields']['apicode'] ?? '') === YS_TEST_MAP_VECTORS['0123456789ABcd']);
		$GLOBALS['ys_force_openssl_failure'] = true;
		check('store map still fails closed when encryption fails', false === S::build_map_form_data('ys_ec_paynow_ship_711'));
		$GLOBALS['ys_force_openssl_failure'] = false;
	}

	$plugin = (string) file_get_contents($root . '/src/Plugin.php');
	check('storefront message stays plain language', str_contains($plugin, "YSRestResponder::error( 'map_url_failed', 'PayNow API 設定尚未完成。' )"));

	echo "v126 PayNow map apicode padding PASS={$pass} FAIL={$fail}\n";
	exit($fail ? 1 : 0);
}
