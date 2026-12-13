<?php
/** Offline sender-email selection and merchant-visible rejection; synthetic data only. */
declare(strict_types=1);
namespace YangSheep\YSCartPaynow\Shipping\Paynow {
	class YSPaynowShipping {
		public string $type = 'cvs'; public string $service = '01';
		public function get_id(): string { return 'ys_ec_paynow_ship_711'; }
		public function get_service_code(): string { return $this->service; }
		public function get_type(): string { return $this->type; }
		public function get_user_account(): string { return 'synthetic-merchant-77'; }
		public function get_apicode(): string { return 'SyntheticApi!23'; }
		public function get_api_base_url(): string { return 'https://testlogistic.paynow.com.tw'; }
	}
}
namespace YangSheep\Ecommerce {
	class YSEcommerce {
		public static array $settings = [];
		public static function get_instance() { return new self(); }
		public function get_setting($k, $d = '') { return self::$settings[$k] ?? $d; }
	}
}
namespace YangSheep\Ecommerce\Admin {
	class YSOrderAdmin {
		public static array $events = []; public static bool $throw = false;
		public static function log_order_event(int $id, string $action, array $data = []): void {
			if (self::$throw) { throw new \RuntimeException('synthetic note failure'); }
			self::$events[] = [$id, $action, $data];
		}
	}
}
namespace YangSheep\Ecommerce\Utils {
	class YSLogger { public static array $events = []; public static function error(...$a) { self::$events[] = $a; } }
}
namespace {
	define('ABSPATH', __DIR__ . '/');
	function __($s, $d = '') { return $s; }
	function sanitize_text_field($v) { return trim(strip_tags((string) $v)); }
	function apply_filters($k, $v, ...$args) { return $v; }
	function wp_json_encode($v, $f = 0) { return json_encode($v, $f); }
	function is_wp_error($v) { return false; }
	function wp_remote_request($url, $args) {
		$GLOBALS['calls'][] = [$url, $args];
		$body = $GLOBALS['response'];
		if ($body instanceof \Closure) { $body = $body($args); }
		return ['body' => $body, 'response' => ['code' => 200], 'headers' => ['content-type' => 'application/json']];
	}
	function wp_remote_retrieve_body($r) { return $r['body']; }
	function wp_remote_retrieve_response_code($r) { return $r['response']['code']; }
	function wp_remote_retrieve_header($r, $k) { return $r['headers'][$k] ?? ''; }
	$root = $argv[1] ?? dirname(__DIR__, 2);
	spl_autoload_register(function($class) use ($root) {
		$prefix = 'YangSheep\\YSCartPaynow\\';
		if (str_starts_with($class, $prefix)) { require $root . '/src/' . str_replace('\\', '/', substr($class, strlen($prefix))) . '.php'; }
	});
	use YangSheep\Ecommerce\YSEcommerce as E;
	use YangSheep\Ecommerce\Admin\YSOrderAdmin as A;
	use YangSheep\YSCartPaynow\Shipping\Paynow\YSPaynowShipping as S;
	use YangSheep\YSCartPaynow\Shipping\Paynow\YSPaynowShippingRequester as R;
	use YangSheep\YSCartPaynow\Shipping\Paynow\YSPaynowProtocol as P;
	$pass = 0; $fail = 0;
	function check($name, $ok) { global $pass, $fail; echo ($ok ? 'PASS ' : 'FAIL ') . $name . "\n"; $ok ? ++$pass : ++$fail; }
	function payload($args): array { return json_decode(rtrim((string) openssl_decrypt(base64_decode($args['body']['JsonOrder']), 'DES-EDE3', '123456789070828783123456', OPENSSL_NO_PADDING), "\0"), true) ?? []; }
	function create($response = '{"Status":"S","LogisticNumber":"LN1"}', array $extra = [], ?S $shipping = null): array {
		$GLOBALS['calls'] = []; $GLOBALS['response'] = $response; A::$events = [];
		$input = ['order_id' => 5, 'merchant_trade_no' => 'YSLABCDEF0123456789A', 'product_amount' => 150,
			'product_name' => '合成商品', 'sender_name' => '合成寄件人', 'sender_phone' => '0987654321',
			'sender_address' => '合成地址', 'sender_zipcode' => '100', 'receiver_email' => 'buyer@example.invalid'];
		$r = (new R($shipping ?? new S()))->create_order(array_replace($input, $extra));
		$c = end($GLOBALS['calls']);
		return [$r, $c ? payload($c[1]) : [], count($GLOBALS['calls']), A::$events];
	}
	E::$settings = ['shipping_paynow_sender_email' => 'sender@example.invalid', 'shop_email' => 'shop@example.invalid'];
	[$r,$p,$n,$notes] = create();
	check('configured sender email is sent once', ($r['success'] ?? false) && $n === 1 && ($p['Sender_Email'] ?? '') === 'sender@example.invalid');
	check('success does not add failure note', $notes === []);
	[$r,$p] = create(extra: ['sender_email' => 'override@example.invalid']);
	check('saved sender email wins over per-order override', ($p['Sender_Email'] ?? '') === 'sender@example.invalid');
	foreach (['', '   '] as $blank) {
		E::$settings['shipping_paynow_sender_email'] = $blank;
		[$r,$p,$n] = create();
		check('blank sender falls back to shop email ' . strlen($blank), ($r['success'] ?? false) && $n === 1 && ($p['Sender_Email'] ?? '') === 'shop@example.invalid');
	}
	E::$settings['shop_email'] = '';
	[$r,$p,$n] = create(extra: ['sender_email' => 'override@example.invalid']);
	// 1.1.19：沒送出就停下時回 provider_failed（核心記為失敗並放開建單鎖，補好設定可直接再建），不再是結果未知。
	check('both sources empty: no HTTP and plain actionable error', $n === 0 && $r === ['success' => false, 'outcome' => 'provider_failed', 'automatic_retry_allowed' => false, 'message' => '請先在 PayNow 物流設定填寫寄件人電子郵件。']);
	E::$settings['shipping_paynow_sender_email'] = 'sender@example.invalid';
	[$r,$p,$n,$notes] = create('{"Status":"F","ErrorMsg":"請帶入寄件人電子郵件"}');
	check('Status F exposes readable provider reason once', $n === 1 && $r === ['success' => false, 'outcome' => 'provider_failed', 'automatic_retry_allowed' => false, 'message' => 'PayNow 回覆：請帶入寄件人電子郵件']);
	check('Status F writes one note bound to order', count($notes) === 1 && $notes[0][0] === 5 && $notes[0][1] === 'shipping_failed' && ($notes[0][2]['message'] ?? '') === '建立物流單失敗：請帶入寄件人電子郵件');
	$secret_echo = function($a) {
		$p = payload($a);
		return json_encode(['Status' => 'F', 'ErrorMsg' => "<b>驗證失敗</b>\x00\r\n API=" . $p['apicode'] . ' PassCode=' . $p['PassCode'] . ' ' . rawurlencode($p['apicode']) . ' ' . $a['body']['JsonOrder'] . ' ' . $p['Sender_Email'] . ' ' . str_repeat('補充', 80)]);
	};
	[$r,$p,$n,$notes] = create($secret_echo);
	$blob = json_encode([$r,$notes], JSON_UNESCAPED_UNICODE);
	$pc = P::pass_code('synthetic-merchant-77', 'YSLABCDEF0123456789A', '150', 'SyntheticApi!23');
	check('merchant error and order note hide API password and PassCode', !str_contains($blob, 'SyntheticApi!23') && !str_contains($blob, rawurlencode('SyntheticApi!23')) && !str_contains(strtolower($blob), strtolower($pc)));
	check('merchant error hides ciphertext and personal email', !str_contains($blob, $GLOBALS['calls'][0][1]['body']['JsonOrder']) && !str_contains($blob, 'sender@example.invalid'));
	$reason = substr($r['message'] ?? '', strlen('PayNow 回覆：'));
	check('provider reason is readable plain text without controls and capped at 100 characters', str_starts_with($reason, '驗證失敗') && mb_strlen($reason, 'UTF-8') === 100 && !preg_match('/[\x00-\x1F\x7F<>]/', $reason));
	check('order note uses the same capped redacted reason', count($notes) === 1 && ($notes[0][2]['message'] ?? '') === '建立物流單失敗：' . $reason);
	// 1.1.20 起訊息寫 PayNow 回了什麼，不再是「PayNow 未確認物流單建立成功。」；一樣結果未知、不寫訂單紀錄。
	foreach (['not-json' => 'PayNow 回覆的內容不是預期的格式：not-json', '{"Status":"S"}' => 'PayNow 回覆狀態 S，但沒有物流單號。'] as $body => $expected) {
		[$r,$p,$n,$notes] = create($body);
		check('non-JSON or missing number states the reply and stays indeterminate ' . $body, $r === ['success' => false, 'message' => $expected] && $n === 1 && $notes === []);
	}
	foreach (['{"Status":"F"}', '{"Status":"F","ErrorMsg":[]}'] as $body) {
		[$r,$p,$n,$notes] = create($body);
		check('missing or non-scalar ErrorMsg remains safe', !($r['success'] ?? true) && $n === 1 && count($notes) === 1 && !str_contains($r['message'] ?? '', 'Array'));
	}
	A::$throw = true; [$r,$p,$n] = create('{"Status":"F","ErrorMsg":"拒絕"}'); A::$throw = false;
	check('note failure preserves rejection and does not resend', ($r['message'] ?? '') === 'PayNow 回覆：拒絕' && ($r['outcome'] ?? null) === 'provider_failed' && $n === 1);
	foreach (['01','03','05','23','36','06'] as $service) {
		$s = new S(); $s->service = $service; $s->type = in_array($service, ['36','06'], true) ? 'home' : 'cvs';
		[$r,$p] = create(extra: ['ReservedNo' => 'RES1'], shipping: $s);
		check('WC blank fields parity ' . $service, ($r['success'] ?? false) && ($p['Remark'] ?? null) === '' && ($p['return_storeid'] ?? null) === '' && ($s->type !== 'home' || ($p['receiver_storeid'] === '' && $p['receiver_storename'] === '')));
		if ($service === '23') { check('optional frozen reservation is passed like WC', ($p['ReservedNo'] ?? null) === 'RES1'); }
	}
	echo "v130 sender email and rejection PASS=$pass FAIL=$fail\n";
	exit($fail ? 1 : 0);
}
