<?php
/** PayNow logistics settings, rendered through the core admin components. */
namespace YangSheep\YSCartPaynow\Admin;

use YangSheep\Ecommerce\Admin\YSAdminApp;
use YangSheep\Ecommerce\Admin\YSAdminAssets;
use YangSheep\Ecommerce\Admin\Ui\YSAdminUi;
use YangSheep\Ecommerce\Admin\Partials\YSAdminButtonPartial;
use YangSheep\Ecommerce\Admin\Partials\YSAdminFieldPartial;
use YangSheep\Ecommerce\Admin\Partials\YSAdminFormPartial;
use YangSheep\Ecommerce\Admin\Partials\YSAdminKpiPartial;
use YangSheep\Ecommerce\Admin\Partials\YSAdminLayoutPartial;
use YangSheep\Ecommerce\Admin\Partials\YSAdminNoticePartial;
use YangSheep\Ecommerce\Admin\Partials\YSAdminSurfacePartial;
use YangSheep\Ecommerce\Admin\Partials\YSAdminTablePartial;
use YangSheep\Ecommerce\Admin\Partials\YSAdminTextPartial;
use YangSheep\Ecommerce\Utils\YSCrypto;
use YangSheep\Ecommerce\YSEcommerce;
use YangSheep\YSCartPaynow\Plugin;
use YangSheep\YSCartPaynow\Shipping\Paynow\YSPaynowCredentials;
use YangSheep\YSCartPaynow\Shipping\Paynow\YSPaynowShippingTcat;

defined( 'ABSPATH' ) || exit;

final class PaynowSettings {
	private const NONCE_ACTION = 'ys_cart_paynow_save_settings';
	private const FORM_ID = 'ys-cart-paynow-settings-form';
	private const HANDBOOK_URL = 'https://doc-yscart.wppro.cloud/ys-cart-paynow/';
	/** 黑貓宅配預設溫層的存檔鍵，和核心「物流設置」的運費、免運門檻同一組。 */
	private const TCAT_TEMPERATURE_KEY = 'shipping_ys_ec_paynow_ship_tcat_temperature';
	private const METHODS = [
		'ys_ec_paynow_ship_711', 'ys_ec_paynow_ship_family', 'ys_ec_paynow_ship_hilife', 'ys_ec_paynow_ship_tcat',
	];

	public static function register(): void {
		add_action( 'admin_post_ys_cart_paynow_save_settings', [ self::class, 'handle_save' ] );
		add_filter( 'ys_ec_admin_kh_addon_routes', [ self::class, 'register_admin_ui_routes' ] );
	}

	/** 宣告已具備中央元件能力的設定頁；舊核心沿用原本外觀與表單。 */
	public static function register_admin_ui_routes( $routes ): array {
		$routes = is_array( $routes ) ? $routes : [];
		if ( self::admin_ui_ready() ) {
			$routes['ys-provider-paynow'] = [ '' ];
		}
		return $routes;
	}

	private static function admin_ui_ready(): bool {
		return class_exists( YSAdminAssets::class )
			&& method_exists( YSAdminAssets::class, 'is_rebuilt_request' )
			&& class_exists( YSAdminUi::class )
			&& method_exists( YSAdminUi::class, 'supports' )
			&& YSAdminUi::supports( 'table.row_open' )
			&& YSAdminUi::supports( 'page_head.save' );
	}

	public static function handle_save(): void {
		if ( ! current_user_can( 'manage_options' ) ) {
			wp_die( esc_html__( '您沒有足夠的權限儲存此設定。', 'ys-cart-paynow' ), '', [ 'response' => 403 ] );
		}
		check_admin_referer( self::NONCE_ACTION );
		$ec = YSEcommerce::get_instance();
		$ec->update_setting( 'shipping_paynow_testmode', isset( $_POST['shipping_paynow_testmode'] ) ? '1' : '0' );
		$ec->update_setting( 'shipping_paynow_user_account', sanitize_text_field( wp_unslash( $_POST['shipping_paynow_user_account'] ?? '' ) ) );
		foreach ( [ 'name', 'phone', 'zipcode', 'address' ] as $field ) {
			$key = 'shipping_paynow_sender_' . $field;
			$ec->update_setting( $key, sanitize_text_field( wp_unslash( $_POST[ $key ] ?? '' ) ) );
		}
		self::save_apicode( trim( (string) wp_unslash( $_POST['shipping_paynow_apicode'] ?? '' ) ) );
		$sender_email_kept = ! self::save_sender_email( $_POST['shipping_paynow_sender_email'] ?? '' );
		$weight_kept = isset( $_POST['shipping_paynow_tcat_weight'] ) && ! self::save_tcat_weight( sanitize_text_field( wp_unslash( $_POST['shipping_paynow_tcat_weight'] ) ) );
		$temperature_kept = ! self::save_tcat_temperature();
		wp_safe_redirect( admin_url( 'admin.php?page=ys-provider-paynow&updated=1' . ( $weight_kept ? '&tcat_weight_kept=1' : '' ) . ( $sender_email_kept ? '&sender_email_kept=1' : '' ) . ( $temperature_kept ? '&tcat_temperature_kept=1' : '' ) ) );
		exit;
	}

	/** 留空可改用商店電子郵件；格式錯誤時保留原值並提示。 */
	private static function save_sender_email( $value ): bool {
		if ( ! is_string( $value ) ) { return false; }
		$value = trim( wp_unslash( $value ) );
		if ( '' === $value ) {
			YSEcommerce::get_instance()->update_setting( 'shipping_paynow_sender_email', '' );
			return true;
		}
		$email = sanitize_email( $value );
		if ( '' === $email || ! is_email( $email ) ) { return false; }
		YSEcommerce::get_instance()->update_setting( 'shipping_paynow_sender_email', $email );
		return true;
	}

	private static function save_apicode( #[\SensitiveParameter] string $apicode ): void {
		if ( '' !== $apicode ) {
			YSEcommerce::get_instance()->update_setting( 'shipping_paynow_apicode', YSCrypto::encrypt_for_storage( $apicode ) );
		}
	}

	/** 留空＝用預設 5 公斤；PayNow 規定最多 5 個字元、不超過 20 公斤，不符就保留原值並回 false。 */
	private static function save_tcat_weight( string $weight ): bool {
		$weight = trim( $weight );
		if ( '' !== $weight && ( 1 !== preg_match( '/^\d{1,2}(?:\.\d{1,2})?$/D', $weight ) || (float) $weight <= 0 || (float) $weight > 20 ) ) {
			return false;
		}
		YSEcommerce::get_instance()->update_setting( 'shipping_paynow_tcat_weight', $weight );
		return true;
	}

	/** 存黑貓宅配的預設溫層；不是常溫、冷藏、冷凍時保留原本的值並回 false。欄位沒有送、或不是字串時不動。 */
	private static function save_tcat_temperature(): bool {
		if ( ! isset( $_POST[ self::TCAT_TEMPERATURE_KEY ] ) || ! is_string( $_POST[ self::TCAT_TEMPERATURE_KEY ] ) ) {
			return true;
		}
		$value = trim( sanitize_text_field( wp_unslash( $_POST[ self::TCAT_TEMPERATURE_KEY ] ) ) );
		if ( ! isset( YSPaynowShippingTcat::get_temperature_labels()[ $value ] ) ) {
			return false;
		}
		YSEcommerce::get_instance()->update_setting( self::TCAT_TEMPERATURE_KEY, $value );
		return true;
	}

	/** 黑貓宅配的預設溫層。重量加價與離島加價在一般結帳不會收，這一頁不放。 */
	private static function render_tcat_temperature( bool $kept ): void {
		$method = new YSPaynowShippingTcat();
		$labels = YSPaynowShippingTcat::get_temperature_labels();
		$amount = static fn ( string $temperature ): string => (string) $method->default_base_fee( $temperature );
		$hint   = null !== $method->stored_base_fee()
			? __( '建立黑貓物流單時用這個溫層。基本運費照「物流設置」那一格收，換溫層不會變。', 'ys-cart-paynow' )
			: sprintf( __( '建立黑貓物流單時用這個溫層。「物流設置」還沒有存過黑貓宅配的運費，現在常溫收 %1$s 元、冷藏 %2$s 元、冷凍 %3$s 元。', 'ys-cart-paynow' ), $amount( YSPaynowShippingTcat::TEMP_NORMAL ), $amount( YSPaynowShippingTcat::TEMP_CHILLED ), $amount( YSPaynowShippingTcat::TEMP_FROZEN ) );
		$key    = self::TCAT_TEMPERATURE_KEY;
		YSAdminFieldPartial::open( [ 'label' => __( '預設溫層', 'ys-cart-paynow' ), 'for' => $key, 'hint' => $hint, 'error' => $kept ? __( '這一格沒有儲存。請選常溫、冷藏或冷凍。', 'ys-cart-paynow' ) : '', 'control' => [ 'type' => 'select', 'name' => $key, 'options' => $labels, 'value' => $method->get_current_temperature() ] ] );
		YSAdminFieldPartial::close();
	}

	/** 預設溫層沒有存：核心有浮出通知就用它，沒有就在頁首寫一行灰字；原因寫在那一格下面。 */
	private static function render_partial_save(): void {
		$text = __( '其他設定已儲存。「預設溫層」沒有儲存，請改選後再按一次「儲存 PayNow 設定」。', 'ys-cart-paynow' );
		if ( method_exists( YSAdminNoticePartial::class, 'feedback' ) ) {
			YSAdminNoticePartial::feedback( [ 'tone' => 'danger', 'text' => $text, 'query_keys' => [ 'updated', 'tcat_temperature_kept' ] ] );
			return;
		}
		self::render_note( $text, true );
	}

	public static function render_page(): void {
		if ( ! current_user_can( 'manage_options' ) ) {
			wp_die( esc_html__( '您沒有足夠的權限存取此頁面。', 'ys-cart-paynow' ), '', [ 'response' => 403 ] );
		}
		$ec = YSEcommerce::get_instance();
		$enabled = self::is_provider_enabled();
		$account = YSPaynowCredentials::user_account();
		$has_apicode = '' !== YSPaynowCredentials::apicode();
		$missing = [];
		if ( '' === $account ) { $missing[] = __( '會員帳號', 'ys-cart-paynow' ); }
		if ( ! $has_apicode ) { $missing[] = __( 'API 密碼', 'ys-cart-paynow' ); }
		$missing_notice = $missing ? sprintf( __( '缺少：%s。PayNow 物流不會出現在結帳頁，請填妥後儲存。', 'ys-cart-paynow' ), implode( '、', $missing ) ) : '';
		$token = YSPaynowCredentials::ensure_status_token();
		$store_callback = rest_url( 'ys-ecommerce/v1/paynow/store-callback' );
		$status_callback = '' !== $token ? add_query_arg( 'token', $token, rest_url( 'ys-ecommerce/v1/paynow/status-callback' ) ) : '';
		$map_url = rest_url( 'ys-ecommerce-headless/v1/stores/paynow/map-url' );

		// 存檔鈕照核心慣例放頁首右上，用 form= 綁內容區的表單；不另加底部儲存列。
		YSAdminApp::open( __( 'PayNow 物流設定', 'ys-cart-paynow' ), __( '金物流 / PayNow', 'ys-cart-paynow' ), [ [ 'label' => __( '前往物流設定', 'ys-cart-paynow' ), 'href' => admin_url( 'admin.php?page=ys-ec-shipping' ), 'variant' => 'secondary' ] ], '', [ 'save' => [ 'form' => self::FORM_ID, 'label' => __( '儲存 PayNow 設定', 'ys-cart-paynow' ) ] ] );
		YSAdminLayoutPartial::stack_open( [ 'gap' => 'section' ] );
		$temperature_kept = isset( $_GET['updated'], $_GET['tcat_temperature_kept'] );
		if ( $temperature_kept ) {
			self::render_partial_save();
		} elseif ( isset( $_GET['updated'] ) ) {
			YSAdminNoticePartial::render( [ 'text' => __( '設定已儲存。', 'ys-cart-paynow' ), 'tone' => 'success', 'dashicon' => 'yes-alt', 'attrs' => [ 'role' => 'status' ] ] );
		}
		if ( isset( $_GET['tcat_weight_kept'] ) ) {
			self::render_note( __( '黑貓預設包裹重量需在 20 公斤以內、最多 5 個字元，這次沒有變更，沿用原本的值。', 'ys-cart-paynow' ), true );
		}
		if ( isset( $_GET['sender_email_kept'] ) ) {
			self::render_note( __( '寄件人電子郵件格式不正確，這次沒有變更，請確認後再儲存。', 'ys-cart-paynow' ), true );
		}
		if ( '' !== $missing_notice ) { self::render_note( $missing_notice ); }
		if ( ! $enabled ) {
			self::render_note( __( 'PayNow 物流供應商尚未啟用；請至供應商管理啟用，再到物流設定開啟需要的通道。', 'ys-cart-paynow' ) );
		}
		YSAdminLayoutPartial::cluster_open( [ 'gap' => 1 ] );
		YSAdminTextPartial::render( [ 'text' => __( '各項設定的操作步驟與畫面說明：', 'ys-cart-paynow' ), 'tone' => 'muted', 'size' => 13 ] );
		YSAdminTextPartial::render( [ 'text' => __( '操作手冊（另開新視窗）', 'ys-cart-paynow' ), 'href' => self::HANDBOOK_URL, 'target' => '_blank', 'rel' => 'noopener noreferrer', 'size' => 13 ] );
		YSAdminTextPartial::render( [ 'text' => __( '請以本頁的會員帳號與 API 密碼欄位為準。', 'ys-cart-paynow' ), 'tone' => 'muted', 'size' => 13 ] );
		YSAdminLayoutPartial::cluster_close();
		YSAdminKpiPartial::grid_open();
		self::render_status_card( __( '供應商狀態', 'ys-cart-paynow' ), $enabled ? __( '已啟用', 'ys-cart-paynow' ) : __( '未啟用', 'ys-cart-paynow' ) );
		self::render_status_card( __( 'API 模式', 'ys-cart-paynow' ), YSPaynowCredentials::testmode() ? __( '測試環境', 'ys-cart-paynow' ) : __( '正式環境', 'ys-cart-paynow' ) );
		self::render_status_card( __( 'API 憑證', 'ys-cart-paynow' ), YSPaynowCredentials::ready() ? __( '完成', 'ys-cart-paynow' ) : __( '待完成', 'ys-cart-paynow' ) );
		self::render_status_card( __( '物流方法', 'ys-cart-paynow' ), sprintf( __( '%d 個', 'ys-cart-paynow' ), count( self::METHODS ) ) );
		YSAdminKpiPartial::grid_close();
		YSAdminFormPartial::render( [
			'id' => self::FORM_ID, 'action' => admin_url( 'admin-post.php' ),
			'hidden' => [ 'action' => 'ys_cart_paynow_save_settings' ],
			'body' => static function () use ( $ec, $account, $has_apicode, $missing_notice, $store_callback, $status_callback, $map_url, $temperature_kept ): void {
				wp_nonce_field( self::NONCE_ACTION );
				YSAdminSurfacePartial::open( [ 'title' => __( 'API 基本設定', 'ys-cart-paynow' ) ] );
				YSAdminLayoutPartial::stack_open();
				if ( '' !== $missing_notice ) { self::render_note( $missing_notice ); }
				YSAdminFieldPartial::open( [ 'label' => __( '測試模式', 'ys-cart-paynow' ), 'for' => 'paynow-testmode', 'hint' => __( '測試完成後關閉，才會使用 PayNow 正式環境。', 'ys-cart-paynow' ), 'control' => [ 'type' => 'toggle', 'name' => 'shipping_paynow_testmode', 'checked' => YSPaynowCredentials::testmode() ] ] );
				YSAdminFieldPartial::close();
				self::render_input( 'shipping_paynow_user_account', __( '會員帳號', 'ys-cart-paynow' ), $account, __( 'PayNow 後台提供的會員帳號（user_account）。', 'ys-cart-paynow' ) );
				self::render_input( 'shipping_paynow_apicode', __( 'API 密碼', 'ys-cart-paynow' ), '', $has_apicode ? __( '已設定；留空保留原密碼。', 'ys-cart-paynow' ) : __( '請填入 PayNow 後台提供的 API 密碼（apicode）。', 'ys-cart-paynow' ), 'password', [ 'autocomplete' => 'new-password' ] );
				YSAdminLayoutPartial::stack_close();
				YSAdminSurfacePartial::close();
				YSAdminSurfacePartial::open( [ 'title' => __( '寄件人資料', 'ys-cart-paynow' ) ] );
				YSAdminLayoutPartial::stack_open();
				foreach ( [ 'name' => __( '寄件人姓名', 'ys-cart-paynow' ), 'phone' => __( '寄件人電話', 'ys-cart-paynow' ), 'email' => __( '寄件人電子郵件', 'ys-cart-paynow' ), 'zipcode' => __( '寄件郵遞區號', 'ys-cart-paynow' ), 'address' => __( '寄件地址', 'ys-cart-paynow' ) ] as $field => $label ) {
					$key = 'shipping_paynow_sender_' . $field;
					self::render_input( $key, $label, (string) $ec->get_setting( $key, '' ), 'email' === $field ? __( '留空時使用商店資訊的電子郵件；兩者皆未填寫時無法建立物流單。', 'ys-cart-paynow' ) : '', 'email' === $field ? 'email' : 'text' );
				}
				YSAdminLayoutPartial::stack_close();
				YSAdminSurfacePartial::close();
				YSAdminSurfacePartial::open( [ 'title' => __( '黑貓宅配', 'ys-cart-paynow' ) ] );
				YSAdminLayoutPartial::stack_open();
				self::render_input( 'shipping_paynow_tcat_weight', __( '預設包裹重量（公斤）', 'ys-cart-paynow' ), (string) $ec->get_setting( 'shipping_paynow_tcat_weight', '5' ), __( '黑貓建單一律送這個重量，不使用商品重量。留空為 5 公斤；PayNow 上限 20 公斤。', 'ys-cart-paynow' ), 'number', [ 'min' => '0.01', 'max' => '20', 'step' => '0.01', 'inputmode' => 'decimal' ] );
				self::render_tcat_temperature( $temperature_kept );
				YSAdminLayoutPartial::stack_close();
				YSAdminSurfacePartial::close();
				self::render_methods();
				YSAdminSurfacePartial::open( [ 'title' => __( 'PayNow 後台要填的網址', 'ys-cart-paynow' ) ] );
				YSAdminLayoutPartial::stack_open();
				self::render_copy_url( 'paynow-store-callback-url', __( '店號回傳網址', 'ys-cart-paynow' ), $store_callback, __( '貼到 PayNow 後台 → 分店物流服務設定 → 店號回傳網址。', 'ys-cart-paynow' ) );
				if ( '' === $status_callback ) {
					self::render_note( __( '貨態回傳網址沒有產生。請重新整理本頁，網址出現後再填到 PayNow 後台。', 'ys-cart-paynow' ) );
				} else {
					self::render_copy_url( 'paynow-status-callback-url', __( '貨態回傳網址', 'ys-cart-paynow' ), $status_callback, __( '貼到 PayNow 後台 → 分店物流服務設定 → 物流回傳網址。請複製含 token 的完整網址。', 'ys-cart-paynow' ) );
				}
				YSAdminLayoutPartial::stack_close();
				YSAdminSurfacePartial::close();
				YSAdminSurfacePartial::open( [ 'title' => __( 'Headless 開發者', 'ys-cart-paynow' ) ] );
				YSAdminLayoutPartial::stack_open();
				self::render_copy_url( 'paynow-map-url', __( '選店 API（POST）', 'ys-cart-paynow' ), $map_url, __( '給自建前台呼叫，不要貼到 PayNow 後台。', 'ys-cart-paynow' ) );
				YSAdminTextPartial::render( [ 'text' => __( '搭配 sdk/ys-cart-paynow-headless.js 與 skills/ys-cart-paynow-headless.md 使用。', 'ys-cart-paynow' ), 'tone' => 'muted' ] );
				YSAdminLayoutPartial::stack_close();
				YSAdminSurfacePartial::close();
			},
		] );
		self::render_copy_script();
		YSAdminLayoutPartial::stack_close();
		YSAdminApp::close();
	}

	/**
	 * 提示一律用一般說明文字：中央 Text 元件的灰色小字段落，無框、無底色、靠左，不做成帶色框的警告。
	 * 儲存後才出現的說明帶 aria-live，讓螢幕閱讀器讀到。
	 */
	private static function render_note( string $text, bool $live = false ): void {
		$args = [ 'text' => $text, 'tag' => 'p', 'tone' => 'muted', 'size' => 13 ];
		if ( $live ) { $args['live'] = 'polite'; }
		YSAdminTextPartial::render( $args );
	}

	private static function render_methods(): void {
		$kh = self::admin_ui_ready() && YSAdminAssets::is_rebuilt_request();
		YSAdminTablePartial::open( [ 'title' => __( '物流方法', 'ys-cart-paynow' ), 'description' => __( '通道開關、運費、免運門檻與排序請到物流設定管理。', 'ys-cart-paynow' ) ] );
		YSAdminTablePartial::head( [ __( '物流方式', 'ys-cart-paynow' ), __( '用途', 'ys-cart-paynow' ) ] );
		if ( $kh ) { YSAdminTablePartial::body_open(); } else { echo '<tbody>'; }
		foreach ( [
			[ __( 'PayNow 7-ELEVEN 超商取貨', 'ys-cart-paynow' ), __( '超商取貨與選店', 'ys-cart-paynow' ) ],
			[ __( 'PayNow 全家超商取貨', 'ys-cart-paynow' ), __( '超商取貨與選店', 'ys-cart-paynow' ) ],
			[ __( 'PayNow 萊爾富超商取貨', 'ys-cart-paynow' ), __( '超商取貨與選店', 'ys-cart-paynow' ) ],
			[ __( 'PayNow 黑貓宅配', 'ys-cart-paynow' ), __( '宅配到府', 'ys-cart-paynow' ) ],
		] as $method ) {
			if ( $kh ) { YSAdminTablePartial::row_open(); } else { echo '<tr>'; }
			foreach ( $method as $text ) {
				YSAdminTablePartial::cell_open();
				echo esc_html( $text );
				YSAdminTablePartial::cell_close();
			}
			if ( $kh ) { YSAdminTablePartial::row_close(); } else { echo '</tr>'; }
		}
		if ( $kh ) { YSAdminTablePartial::body_close(); } else { echo '</tbody>'; }
		YSAdminTablePartial::close();
	}

	private static function render_input( string $name, string $label, string $value, string $hint = '', string $type = 'text', array $attrs = [] ): void {
		YSAdminFieldPartial::open( [ 'label' => $label, 'for' => $name, 'hint' => $hint, 'control' => [ 'type' => 'input', 'input_type' => $type, 'name' => $name, 'value' => $value, 'attrs' => $attrs ] ] );
		YSAdminFieldPartial::close();
	}

	private static function render_copy_url( string $id, string $label, string $url, string $hint ): void {
		YSAdminFieldPartial::open( [ 'label' => $label, 'for' => $id, 'hint' => $hint, 'control' => [ 'type' => 'input', 'unnamed' => true, 'value' => $url, 'attrs' => [ 'readonly' => true, 'autocomplete' => 'off' ] ] ] );
		YSAdminFieldPartial::close();
		YSAdminLayoutPartial::cluster_open();
		YSAdminButtonPartial::render( [ 'label' => __( '複製', 'ys-cart-paynow' ), 'variant' => 'secondary', 'a11y' => [ 'aria_label' => sprintf( __( '複製%s', 'ys-cart-paynow' ), $label ) ], 'attrs' => [ 'data-paynow-copy-target' => $id, 'aria-describedby' => $id . '-feedback' ] ] );
		YSAdminTextPartial::render( [ 'text' => '', 'tag' => 'span', 'id' => $id . '-feedback', 'live' => 'polite', 'attrs' => [ 'role' => 'status', 'aria-atomic' => 'true' ] ] );
		YSAdminLayoutPartial::cluster_close();
	}

	private static function render_copy_script(): void {
		$messages = [ 'copied' => __( '已複製', 'ys-cart-paynow' ), 'failed' => __( '複製失敗，請選取網址後手動複製。', 'ys-cart-paynow' ) ];
		?>
		<script>
		(function () {
			'use strict';
			var messages = <?php echo wp_json_encode( $messages, JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT ); ?>;
			document.querySelectorAll('[data-paynow-copy-target]').forEach(function (button) {
				button.addEventListener('click', function () {
					var id = button.getAttribute('data-paynow-copy-target');
					var input = document.getElementById(id);
					var feedback = document.getElementById(id + '-feedback');
					if (!input || !feedback) { return; }
					function done(ok) { feedback.textContent = ok ? messages.copied : messages.failed; button.focus(); }
					function fallback() {
						input.focus(); input.select(); input.setSelectionRange(0, input.value.length);
						var ok = false;
						try { ok = document.execCommand('copy'); } catch (error) { ok = false; }
						done(ok);
					}
					if (navigator.clipboard && typeof navigator.clipboard.writeText === 'function' && window.isSecureContext) {
						try { navigator.clipboard.writeText(input.value).then(function () { done(true); }).catch(fallback); }
						catch (error) { fallback(); }
					} else { fallback(); }
				});
			});
		})();
		</script>
		<?php
	}

	private static function render_status_card( string $label, string $value ): void {
		YSAdminKpiPartial::card( [ 'label' => $label, 'value' => $value ] );
	}

	private static function is_provider_enabled(): bool {
		if ( class_exists( '\\YangSheep\\Ecommerce\\Core\\Provider\\YSProviderLifecycleState' ) ) {
			return \YangSheep\Ecommerce\Core\Provider\YSProviderLifecycleState::is_provider_enabled( 'ys_paynow', Plugin::manifest() );
		}
		return (bool) YSEcommerce::get_instance()->get_setting( 'paynow_enabled', '0' );
	}
}
