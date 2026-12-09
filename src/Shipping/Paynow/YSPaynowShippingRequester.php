<?php

namespace YangSheep\YSCartPaynow\Shipping\Paynow;

defined( 'ABSPATH' ) || exit;

use YangSheep\Ecommerce\Models\YSOrder;
use YangSheep\Ecommerce\Utils\YSLogger;
use YangSheep\Ecommerce\YSEcommerce;

/** PayNow 物流的建單、查詢、取消與列印；拒絕時寫訂單歷程，不改訂單／標籤狀態。 */
class YSPaynowShippingRequester {
	private const PRINT_PATHS = [
		'01' => '/api/Order711', '03' => '/api/OrderFamiC2C', '05' => '/api/OrderHiLife',
		'02' => '/Member/Order/Print711bulkLabel', '21' => '/Member/Order/Print711FreezingC2CLabel',
		'22' => '/Member/Order/Print711FreezingB2CLabel', '04' => '/Member/Order/PrintFamiB2CLabel',
		'23' => '/Member/Order/PrintFamiFreezingC2CLabel', '24' => '/Member/Order/PrintFamiFreezingB2CLabel',
		'06' => '/Member/Order/PrintBlackCatLabel', '36' => '/Member/Order/PrintBlackCatLabel',
	];

	/**
	 * 核心 YSShippingHandler::OUTCOME_PROVIDER_FAILED 的值：供應商明確拒絕、什麼都沒建立。
	 * 核心只認這一個字串；沒帶 outcome 的失敗一律當結果未知（indeterminate），要人工裁決才能再建。
	 */
	private const OUTCOME_PROVIDER_FAILED = 'provider_failed';

	/** 只會送到這兩個 PayNow 物流網域。 */
	private const API_BASES = [ 'https://logistic.paynow.com.tw', 'https://testlogistic.paynow.com.tw' ];

	/**
	 * 回覆裡代表 PayNow 可能已配號的欄位（鍵名比對不分大小寫 => 記錄用的名稱）。
	 * Add_Order 文件 1.9 第 9 頁有 LogisticNumber、paymentno、validationno；正式站實際的 F 回覆另有 ShipmentNo。
	 */
	private const PROVIDER_NUMBER_KEYS = [ 'logisticnumber' => 'LogisticNumber', 'paymentno' => 'paymentno', 'validationno' => 'validationno', 'shipmentno' => 'ShipmentNo' ];

	/** 最後一次送出的回應中繼資料，只給建單失敗記錄用，不回傳、不存檔。 */
	private array $last_http = [];

	public function __construct( private YSPaynowShipping $shipping ) {}

	/**
	 * 核心在記下「已送出」之前呼叫（核心 3.0.2.1 YSShippingHandler legacy 建單的 preflight 接縫）。
	 * 本機就能確定送不出去時丟例外，核心會記成 rejected_before_send／not_sent 並放開建單鎖，
	 * 店家補好資料後可以直接再按「建立物流單」，不必人工裁決。只檢查、不送出、不寫紀錄；訊息是固定字串，不含設定值或個資。
	 */
	public function preflight( array $order_data ): void {
		$prepared = $this->prepare( self::supplement_order_data( $order_data ) );
		if ( is_string( $prepared ) ) { throw new \RuntimeException( $prepared ); }
	}

	public function create_order( array $order_data ): array {
		$order_data = self::supplement_order_data( $order_data );
		// 和 preflight() 同一份檢查；走到這裡還不通過，表示 preflight 之後設定或資料變了，一樣什麼都沒送出。
		$prepared = $this->prepare( $order_data );
		if ( is_string( $prepared ) ) { return self::not_sent( $prepared ); }
		[ 'account' => $account, 'api' => $api, 'order_no' => $order_no, 'amount' => $amount, 'service' => $service, 'description' => $description, 'sender_email' => $sender_email ] = $prepared;
		// 收件人 Email 只用訂單的 Email。PayNow 會照收件人 Email 寄通知信，訂單沒有 Email 就送空字串，不拿商店或寄件人的信箱頂替。
		// PayNow 宅配文件 1.9 第 7 頁 Receiver_Email 的「必須」欄是 Y、備註空白，所以鍵照送；WC 版與參考實作也是直接帶訂單 Email、不另補。
		$receiver_email = self::text( $order_data['receiver_email'] ?? '' );
		$params = [
			'user_account' => $account, 'apicode' => $api, 'OrderNo' => $order_no,
			'Logistic_service' => $service, 'Description' => mb_substr( $description, 0, 25 ),
			'DeliverMode' => self::is_cod( $order_data ) ? '01' : '02', 'TotalAmount' => $amount,
			'PassCode' => YSPaynowProtocol::pass_code( $account, $order_no, $amount, $api ), 'EC' => 'WooCommerce',
			'Receiver_Name' => self::text( $order_data['receiver_name'] ?? '' ),
			'Receiver_Phone' => self::text( $order_data['receiver_phone'] ?? '' ),
			'Receiver_Email' => $receiver_email,
			'Sender_Name' => self::text( $order_data['sender_name'] ?? '' ),
			'Sender_Phone' => self::text( $order_data['sender_phone'] ?? '' ),
			'Sender_Email' => $sender_email,
			'Sender_address' => self::text( $order_data['sender_zipcode'] ?? '' ) . self::text( $order_data['sender_address'] ?? '' ), 'Remark' => '',
		];
		if ( 'cvs' === $this->shipping->get_type() ) {
			$params['receiver_storeid'] = self::text( $order_data['receiver_store_id'] ?? '' );
			$params['receiver_storename'] = self::text( $order_data['receiver_store_name'] ?? '' );
			$params['Receiver_address'] = self::text( $order_data['receiver_store_address'] ?? $order_data['receiver_address'] ?? '' );
			$params['return_storeid'] = '';
			if ( '23' === $service && '' !== self::text( $order_data['ReservedNo'] ?? '' ) ) { $params['ReservedNo'] = self::text( $order_data['ReservedNo'] ); }
		} else {
			$params['Receiver_address'] = self::text( $order_data['receiver_zipcode'] ?? '' ) . self::text( $order_data['receiver_address'] ?? '' );
			$params['receiver_storeid'] = ''; $params['receiver_storename'] = ''; $params['return_storeid'] = '';
		}
		if ( in_array( $service, [ '06', '36' ], true ) ) {
			$temperature = $order_data['delivery_type'] ?? $order_data['temperature_code'] ?? ( method_exists( $this->shipping, 'get_temperature_code' ) ? $this->shipping->get_temperature_code() : '0001' );
			$params['DeliveryType'] = self::text( $temperature );
			// 照參考實作：黑貓 Weight 固定用 PayNow 設定頁的預設包裹重量（預設 5 公斤），不用商品重量。
			$params['Weight'] = self::text( method_exists( $this->shipping, 'get_parcel_weight' ) ? $this->shipping->get_parcel_weight() : '5' );
			foreach ( [ 'Length' => [ 'length', '5' ], 'Width' => [ 'width', '5' ], 'Height' => [ 'height', '4' ], 'Deadline' => [ 'deadline', '3' ] ] as $key => $spec ) { $params[ $key ] = self::text( $order_data[ $spec[0] ] ?? $spec[1] ); }
		}
		$params = apply_filters( 'ys_ec_paynow_shipping_create_params', $params, $order_data );
		if ( ! is_array( $params ) || ( $params['OrderNo'] ?? null ) !== $order_no || ( $params['TotalAmount'] ?? null ) !== $amount || ( $params['Logistic_service'] ?? null ) !== $service ) { return self::not_sent( __( '物流建單識別或金額已變更，未送出。', 'ys-cart-paynow' ) ); }
		$encrypted = YSPaynowProtocol::encrypt_order( $params );
		if ( '' === $encrypted ) { return self::not_sent( __( '物流請求加密失敗。', 'ys-cart-paynow' ) ); }
		$response = $this->request( '/api/Orderapi/Add_Order', 'POST', [ 'JsonOrder' => $encrypted ] );
		// request() 一進來就清空回應暫存，送出後一定會寫入；失敗而暫存仍是空的，表示在送出前就擋下了。
		if ( ! $response['success'] && [] === $this->last_http ) { return self::not_sent( (string) $response['message'] ); }
		// 建單只送一次；失敗寫去機密摘要，明確拒絕時也讓店家看到原因。
		if ( ! $response['success'] ) { $this->log_create_failure( isset( $this->last_http['transport_error'] ) ? 'transport_error' : 'http_status', null, $order_data, $params, $encrypted ); return $response; }
		$data = json_decode( $response['body'], true );
		if ( ! is_array( $data ) || 'F' === ( $data['Status'] ?? null ) || '' === self::text( $data['LogisticNumber'] ?? '' ) ) {
			$this->log_create_failure( ! is_array( $data ) ? 'non_json' : ( 'F' === ( $data['Status'] ?? null ) ? 'status_f' : 'missing_logistic_number' ), is_array( $data ) ? $data : null, $order_data, $params, $encrypted );
			if ( is_array( $data ) && 'F' === ( $data['Status'] ?? null ) ) {
				$reason = self::diagnostic_text( is_scalar( $data['ErrorMsg'] ?? null ) ? (string) $data['ErrorMsg'] : '', self::diagnostic_secrets( $params, $encrypted ), $account, 100, $encrypted );
				$definite = '' !== $reason && self::is_definite_rejection( $data, $order_no );
				if ( '' === $reason ) { $reason = __( '未提供失敗原因。', 'ys-cart-paynow' ); }
				self::record_create_rejection( (int) ( $order_data['order_id'] ?? 0 ), $reason, $definite );
				// 核心訂單頁會在訊息前加「建立失敗：」，這裡不再自己加。
				if ( $definite ) {
					return [ 'success' => false, 'outcome' => self::OUTCOME_PROVIDER_FAILED, 'automatic_retry_allowed' => false, 'message' => sprintf( __( 'PayNow 回覆：%s', 'ys-cart-paynow' ), $reason ) ];
				}
				return self::failure( sprintf( __( 'PayNow 回覆：%s（無法確認 PayNow 沒有建立物流單，請先到 PayNow 後台核對）', 'ys-cart-paynow' ), $reason ) );
			}
			return self::failure( __( 'PayNow 未確認物流單建立成功。', 'ys-cart-paynow' ) );
		}
		if ( self::order_no_mismatch( $data, $order_no ) ) { $this->log_create_failure( 'order_no_mismatch', $data, $order_data, $params, $encrypted ); return self::failure( __( '物流回覆的訂單編號不符。', 'ys-cart-paynow' ) ); }
		$data = self::without_secrets( $data, $api );
		$data['OrderNo'] = $order_no;
		$data['TotalAmount'] = $amount;
		return [ 'success' => true, 'label_id' => self::text( $data['LogisticNumber'] ), 'provider_trade_no' => self::text( $data['LogisticNumber'] ), 'tracking_no' => self::text( $data['paymentno'] ?? $data['LogisticNumber'] ), 'merchant_trade_no' => $order_no, 'logistics_subtype' => $service, 'cvs_payment_no' => self::text( $data['paymentno'] ?? '' ), 'cvs_validation_no' => self::text( $data['validationno'] ?? '' ), 'status' => 'created', 'raw_response' => $data, 'raw' => $data ];
	}

	public function query_status( string $label_id, array $context = [] ): array {
		if ( '' === $label_id || ( isset( $context['provider_trade_no'] ) && $context['provider_trade_no'] !== $label_id ) || ( isset( $context['provider'] ) && 'paynow' !== $context['provider'] ) ) { return self::failure( __( '物流查詢資料不符。', 'ys-cart-paynow' ) ); }
		$response = $this->request( '/api/Orderapi/Get_Order_Info?LogisticNumber=' . rawurlencode( $label_id ) . '&sno=1', 'GET' );
		if ( ! $response['success'] ) { return $response; }
		$data = json_decode( $response['body'], true );
		if ( ! is_array( $data ) || ! empty( $data['ErrorMsg'] ) || 'F' === ( $data['Status'] ?? null ) ) { return self::failure( __( 'PayNow 未確認物流查詢結果。', 'ys-cart-paynow' ) ); }
		$home = in_array( $this->shipping->get_service_code(), [ '06', '36' ], true );
		$text = $home ? ( $data['Detail_Status_Description'] ?? $data['Delivery_Status'] ?? '' ) : ( $data['Delivery_Status'] ?? $data['Detail_Status_Description'] ?? '' );
		if ( '' === self::text( $text ) && ! array_key_exists( 'LogisticNumber', $data ) ) { return self::failure( __( '物流查詢回覆缺少狀態。', 'ys-cart-paynow' ) ); }
		if ( isset( $data['LogisticNumber'] ) && self::text( $data['LogisticNumber'] ) !== $label_id ) { return self::failure( __( '物流查詢回覆的單號不符。', 'ys-cart-paynow' ) ); }
		$code = self::text( $data['PayNowLogisticCode'] ?? '' );
		// 核心手動查詢只讀 data.ShipStatus；放物流代碼，不放回覆本身 S/F 的 Status。
		return [ 'success' => true, 'status' => $code, 'status_text' => self::text( $text ), 'tracking_no' => self::text( $data['paymentno'] ?? $label_id ), 'data' => [ 'ShipStatus' => $code, 'ShipStatusMsg' => self::text( $text ) ], 'raw' => self::without_secrets( $data, $this->shipping->get_apicode() ) ];
	}

	/** 新核心傳完整標籤 context；舊介面傳物流號時仍回 bool。 */
	public function cancel_order( string|array $input ): bool|array {
		$context = is_array( $input ) ? $input : [];
		$number = self::text( is_array( $input ) ? ( $input['provider_trade_no'] ?? '' ) : $input );
		$label = $this->bound_label( $number, $context );
		$order = $label && class_exists( YSOrder::class ) ? YSOrder::find( (int) $label->order_id ) : null;
		$original = $label && is_string( $label->raw_response ?? null ) ? json_decode( $label->raw_response, true ) : null;
		$amount = is_array( $original ) && array_key_exists( 'TotalAmount', $original ) ? $original['TotalAmount'] : ( $order->total ?? null ); $ok = false;
		if ( $label && is_scalar( $amount ) && is_numeric( $amount ) && (float) $amount >= 0 ) {
			$response = $this->request( '/api/Orderapi/CancelOrder', 'DELETE', [ 'LogisticNumber' => $number, 'sno' => '1', 'PassCode' => YSPaynowProtocol::pass_code( $this->shipping->get_user_account(), $number, $amount, $this->shipping->get_apicode() ) ] );
			if ( $response['success'] ) { $data = json_decode( $response['body'], true ); $ok = is_array( $data ) ? in_array( $data['Status'] ?? null, [ 'S', '0' ], true ) : 1 === preg_match( '/^(取消成功|訂單已取消)/u', trim( $response['body'] ) ); }
		}
		return is_array( $input ) ? [ 'success' => $ok, 'outcome' => $ok ? 'terminal_cancelled' : 'indeterminate', 'message' => $ok ? '' : __( '尚未確認物流單取消，請核對後再操作。', 'ys-cart-paynow' ) ] : $ok;
	}

	public function get_print_url( string|array $label_ids, array $context = [] ): string {
		$ids = is_array( $label_ids ) ? array_values( $label_ids ) : [ $label_ids ]; $service = $this->shipping->get_service_code();
		if ( ! isset( self::PRINT_PATHS[ $service ] ) || empty( $ids ) ) { return ''; }
		if ( ! in_array( $service, [ '01', '03', '05' ], true ) ) {
			$form = $this->print_form_payload( $ids, $context );
			if ( empty( $form ) || ! current_user_can( 'manage_options' ) || get_current_user_id() <= 0 ) { return ''; }
			$token = wp_generate_password( 40, false, false );
			if ( ! set_transient( 'ys_ec_paynow_print_' . hash( 'sha256', $token ), [ 'owner' => get_current_user_id(), 'form' => $form ], 5 * MINUTE_IN_SECONDS ) ) { return ''; }
			return add_query_arg( [ 'print_token' => $token, '_wpnonce' => wp_create_nonce( 'wp_rest' ) ], rest_url( 'ys-ecommerce/v1/paynow/print' ) );
		}
		$orders = [];
		foreach ( $ids as $id ) { if ( ! is_string( $id ) ) { return ''; } $label = $this->bound_label( $id, $this->print_context( $id, $context ) ); if ( ! $label || '' === self::text( $label->merchant_trade_no ?? '' ) ) { return ''; } $orders[] = (string) $label->merchant_trade_no; }
		$response = $this->request( self::PRINT_PATHS[ $service ] . '?orderNumberStr=' . rawurlencode( implode( ',', $orders ) ) . '&user_account=' . rawurlencode( $this->shipping->get_user_account() ), 'GET', [], 30 );
		if ( ! $response['success'] ) { return ''; }
		$url = trim( $response['body'], '"' );
		if ( str_starts_with( $url, '5,' ) || str_starts_with( $url, 'S,' ) ) { $url = substr( $url, 2 ); }
		return self::valid_supplier_url( $url ) ? $url : '';
	}

	/** B2C／冷凍／黑貓維持瀏覽器 POST。 */
	public function print_form_payload( string|array $label_ids, array $context = [] ): array {
		$service = $this->shipping->get_service_code();
		if ( ! isset( self::PRINT_PATHS[ $service ] ) || in_array( $service, [ '01', '03', '05' ], true ) ) { return []; }
		$ids = is_array( $label_ids ) ? $label_ids : [ $label_ids ]; if ( empty( $ids ) ) { return []; } $numbers = [];
		foreach ( $ids as $id ) { if ( ! is_string( $id ) || ! $this->bound_label( $id, $this->print_context( $id, $context ) ) ) { return []; } $numbers[] = $id . '_1'; }
		return [ 'action' => $this->shipping->get_api_base_url() . self::PRINT_PATHS[ $service ], 'fields' => [ 'LogisticNumbers' => implode( ',', $numbers ) ] ];
	}

	public static function render_print_page( \WP_REST_Request $request ) {
		$token = $request->get_param( 'print_token' );
		if ( ! current_user_can( 'manage_options' ) || get_current_user_id() <= 0 || ! is_string( $token ) || ! preg_match( '/^[A-Za-z0-9]{40}$/D', $token ) || ! is_string( $request->get_param( '_wpnonce' ) ) || ! wp_verify_nonce( $request->get_param( '_wpnonce' ), 'wp_rest' ) ) { return new \WP_Error( 'paynow_print_forbidden', __( '列印連結驗證失敗，請重新操作。', 'ys-cart-paynow' ), [ 'status' => 403 ] ); }
		$key = 'ys_ec_paynow_print_' . hash( 'sha256', $token ); $stored = get_transient( $key );
		if ( ! is_array( $stored ) || ( $stored['owner'] ?? null ) !== get_current_user_id() || ! is_array( $stored['form'] ?? null ) ) { return new \WP_Error( 'paynow_print_expired', __( '列印連結已失效，請重新操作。', 'ys-cart-paynow' ), [ 'status' => 403 ] ); }
		$form = $stored['form']; $path = wp_parse_url( $form['action'] ?? '', PHP_URL_PATH );
		if ( ! self::valid_supplier_url( $form['action'] ?? '' ) || ! in_array( $path, array_values( array_diff_key( self::PRINT_PATHS, array_flip( [ '01', '03', '05' ] ) ) ), true ) || array_keys( $form['fields'] ?? [] ) !== [ 'LogisticNumbers' ] || ! is_string( $form['fields']['LogisticNumbers'] ) || ! delete_transient( $key ) ) { return new \WP_Error( 'paynow_print_invalid', __( '列印資料不完整，請重新操作。', 'ys-cart-paynow' ), [ 'status' => 400 ] ); }
		$html = '<!doctype html><html><head><meta charset="UTF-8"><meta name="referrer" content="no-referrer"><title>' . esc_html( __( '開啟 PayNow 物流標籤', 'ys-cart-paynow' ) ) . '</title></head><body><form id="ys-paynow-print" method="post" action="' . esc_url( $form['action'] ) . '"><input type="hidden" name="LogisticNumbers" value="' . esc_attr( $form['fields']['LogisticNumbers'] ) . '"><button type="submit">' . esc_html( __( '前往列印物流標籤', 'ys-cart-paynow' ) ) . '</button></form><script>document.getElementById("ys-paynow-print").submit();</script></body></html>';
		return new \WP_REST_Response( $html, 200, [ 'Content-Type' => 'text/html; charset=UTF-8', 'Cache-Control' => 'no-store, private', 'Referrer-Policy' => 'no-referrer' ] );
	}

	private function request( string $path, string $method, #[\SensitiveParameter] array $body = [], int $timeout = 45 ): array {
		// 先清掉上一筆回應暫存：這次沒送出時，建單失敗記錄不能拿上一筆的回應來寫。
		$this->last_http = [];
		$base = $this->shipping->get_api_base_url();
		if ( ! in_array( $base, self::API_BASES, true ) || '' === $this->shipping->get_user_account() || '' === $this->shipping->get_apicode() ) { return self::failure( __( 'PayNow 商店設定不完整。', 'ys-cart-paynow' ) ); }
		$args = [ 'method' => $method, 'timeout' => $timeout, 'httpversion' => '1.0', 'blocking' => true, 'headers' => [ 'Content-Type' => 'application/x-www-form-urlencoded' ] ];
		if ( 'GET' !== $method ) { $args['body'] = $body; }
		$response = wp_remote_request( $base . $path, $args );
		if ( is_wp_error( $response ) ) {
			$this->last_http = [ 'transport_error' => $response ];
		} else {
			$type = function_exists( 'wp_remote_retrieve_header' ) ? wp_remote_retrieve_header( $response, 'content-type' ) : '';
			$this->last_http = [ 'http_status' => wp_remote_retrieve_response_code( $response ), 'content_type' => is_array( $type ) ? implode( ', ', array_filter( $type, 'is_string' ) ) : ( is_string( $type ) ? $type : '' ), 'body' => wp_remote_retrieve_body( $response ) ];
		}
		if ( is_wp_error( $response ) || 200 !== wp_remote_retrieve_response_code( $response ) ) { return self::failure( __( 'PayNow 連線未完成，請核對物流單狀態後再操作。', 'ys-cart-paynow' ) ); }
		return [ 'success' => true, 'body' => wp_remote_retrieve_body( $response ) ];
	}

	/**
	 * 送出前就能確定的檢查，preflight() 與 create_order() 共用同一份。
	 * 通過時回傳組請求要用的值；不通過時回傳給店家看的固定訊息（不含設定值或個資）。不送出、不寫紀錄。
	 */
	private function prepare( array $order_data ): array|string {
		$account = $this->shipping->get_user_account();
		$api = $this->shipping->get_apicode();
		$order_no = self::text( $order_data['merchant_trade_no'] ?? $order_data['order_number'] ?? '' );
		$amount = $order_data['product_amount'] ?? null;
		$service = $this->shipping->get_service_code();
		if ( '' === $account || '' === $api || '' === $order_no || ! is_scalar( $amount ) || ! is_numeric( $amount ) || (float) $amount < 0 || ! isset( self::PRINT_PATHS[ $service ] ) ) { return __( '物流建單資料或商店設定不完整。', 'ys-cart-paynow' ); }
		if ( ! in_array( $this->shipping->get_api_base_url(), self::API_BASES, true ) ) { return __( 'PayNow 商店設定不完整。', 'ys-cart-paynow' ); }
		$description = preg_replace( '/[^A-Za-z0-9 \p{Han}]+/u', '', self::text( $order_data['product_name'] ?? '' ) );
		if ( null === $description || ! function_exists( 'mb_substr' ) ) { return __( '物流商品描述無法編碼。', 'ys-cart-paynow' ); }
		// 寄件人 Email 是店家自己的設定：用 PayNow 物流設定的寄件人電子郵件，留空用商店資訊的電子郵件，兩個都沒有就不送。
		$sender_email = self::text( $order_data['sender_email'] ?? '' );
		if ( '' === $sender_email ) { $sender_email = self::shop_email(); }
		if ( '' === $sender_email ) { return __( '請先在 PayNow 物流設定填寫寄件人電子郵件。', 'ys-cart-paynow' ); }
		// 核心傳整數金額；PayNow 文件與參考實作的 TotalAmount 都是字串，建單 JSON、PassCode、標籤紀錄一律用同一個字串。
		return [ 'account' => $account, 'api' => $api, 'order_no' => $order_no, 'amount' => (string) $amount, 'service' => $service, 'description' => $description, 'sender_email' => $sender_email ];
	}

	/**
	 * 還沒送出就停下：PayNow 什麼都沒收到。回 provider_failed，核心把這次建單記為失敗並放開建單鎖，店家補好資料後可以直接再建；
	 * 同樣的資料自動重送也不會過，所以不要求自動重試。
	 */
	private static function not_sent( string $message ): array {
		return [ 'success' => false, 'outcome' => self::OUTCOME_PROVIDER_FAILED, 'automatic_retry_allowed' => false, 'message' => $message ];
	}

	/**
	 * Status＝F 的這份回覆能不能證明 PayNow 沒有建立物流單（呼叫端已確認 HTTP 200、JSON 物件、Status 恰為 F）。
	 *
	 * 這是我們這一次 HTTPS 請求的直接回應（主機固定為 PayNow 兩個網域），PayNow 文件定義 F＝失敗；
	 * 另外還要：錯誤訊息是非空字串；LogisticNumber、paymentno、validationno、ShipmentNo（鍵名不分大小寫）都是空值或沒有；
	 * 回覆若帶訂單編號（任何大小寫的 orderno）就必須是這次送出的編號；錯誤或回傳訊息沒有提到「重複」「已存在」這類字眼。
	 * 任何一項不符都不算明確拒絕。
	 */
	private static function is_definite_rejection( array $data, string $order_no ): bool {
		$error = $data['ErrorMsg'] ?? null;
		if ( ! is_string( $error ) || '' === trim( $error ) ) { return false; }
		if ( in_array( true, self::provider_numbers_present( $data ), true ) ) { return false; }
		foreach ( $data as $key => $value ) {
			$name = is_string( $key ) ? strtolower( $key ) : '';
			if ( 'orderno' === $name && ! self::is_blank( $value ) && ( ! is_scalar( $value ) || trim( (string) $value ) !== $order_no ) ) { return false; }
			if ( in_array( $name, [ 'errormsg', 'returnmsg' ], true ) && is_scalar( $value ) && self::mentions_existing_order( (string) $value ) ) { return false; }
		}
		return true;
	}

	/** 四種編號各自有沒有值（鍵名不分大小寫；null 與空白字串算沒有，其他都算有）。只回有無，不回值。 */
	private static function provider_numbers_present( array $data ): array {
		$present = array_fill_keys( array_values( self::PROVIDER_NUMBER_KEYS ), false );
		foreach ( $data as $key => $value ) {
			$name = self::PROVIDER_NUMBER_KEYS[ is_string( $key ) ? strtolower( $key ) : '' ] ?? null;
			if ( null !== $name && ! self::is_blank( $value ) ) { $present[ $name ] = true; }
		}
		return $present;
	}

	/** 訊息像「訂單編號重複」「已存在」「已建立」這類：PayNow 那邊可能已經有同編號的單，不能當成沒建立。 */
	private static function mentions_existing_order( string $text ): bool {
		return 1 === preg_match( '/重複|重覆|已存在|已建立|已成立|duplicat|already/iu', $text );
	}

	/**
	 * 成功回覆帶回的商家訂單編號和這次送出的不同（核對不過就不算成功，維持結果未知）。
	 *
	 * PayNow 宅配文件 1.9 的 Add_Order 回傳範例與實際回覆，鍵都是小寫 orderno，所以鍵名不分大小寫；
	 * 每個帶值的編號鍵都要等於這次送出的編號。值是 null 當成沒帶、不核對（同舊版 isset）；空字串、陣列都算不符。
	 */
	private static function order_no_mismatch( array $data, string $order_no ): bool {
		foreach ( $data as $key => $value ) {
			if ( is_string( $key ) && 'orderno' === strtolower( $key ) && null !== $value && self::text( $value ) !== $order_no ) { return true; }
		}
		return false;
	}

	/** 沒有值：null 或只有空白的字串。0、false、陣列都不算沒有值。 */
	private static function is_blank( $value ): bool { return null === $value || ( is_string( $value ) && '' === trim( $value ) ); }

	/** 只記已去機密的拒絕原因；無法確認 PayNow 沒建單時，提醒店家先到 PayNow 後台核對。歷程寫入失敗也不重送請求。 */
	private static function record_create_rejection( int $order_id, string $reason, bool $definite ): void {
		try {
			if ( $order_id > 0 && class_exists( '\\YangSheep\\Ecommerce\\Admin\\YSOrderAdmin' ) ) {
				$message = $definite
					? sprintf( __( '建立物流單失敗：%s', 'ys-cart-paynow' ), $reason )
					: sprintf( __( '建立物流單失敗：%s（無法確認 PayNow 沒有建立物流單，請到 PayNow 後台核對）', 'ys-cart-paynow' ), $reason );
				\YangSheep\Ecommerce\Admin\YSOrderAdmin::log_order_event( $order_id, 'shipping_failed', [ 'message' => $message ] );
			}
		} catch ( \Throwable $e ) { unset( $e ); }
	}

	/** 回應摘要、店家訊息與訂單歷程共用的遮罩值。 */
	private static function diagnostic_secrets( #[\SensitiveParameter] array $params, #[\SensitiveParameter] string $encrypted ): array {
		$secrets = [ $encrypted, rawurlencode( $encrypted ), urlencode( $encrypted ) ];
		foreach ( [ 'apicode', 'PassCode', 'Receiver_Name', 'Receiver_Phone', 'Receiver_Email', 'Receiver_address', 'Sender_Name', 'Sender_Phone', 'Sender_Email', 'Sender_address' ] as $field ) {
			if ( is_scalar( $params[ $field ] ?? null ) ) { $secrets[] = (string) $params[ $field ]; }
		}
		foreach ( [ 'Receiver_address', 'Sender_address' ] as $field ) {
			if ( is_scalar( $params[ $field ] ?? null ) ) { $secrets[] = self::without_postcode( (string) $params[ $field ] ); }
		}
		return $secrets;
	}

	/**
	 * 建單送出後沒確認成功時，寫一筆回應摘要到外掛記錄（channel paynow_shipping）。
	 * 不寫 API 密碼、JsonOrder 密文、PassCode、完整會員帳號（只留末 2 碼）與收件人、寄件人資料；
	 * 非 JSON 回應只記長度、Content-Type 和去機密後的前 200 字。JSON 回應另記 LogisticNumber、paymentno、validationno、
	 * ShipmentNo 各自有沒有值（只記 true／false，不記值）。記錄失敗不影響建單結果。
	 */
	private function log_create_failure( string $reason, ?array $data, array $order_data, #[\SensitiveParameter] array $params, #[\SensitiveParameter] string $encrypted ): void {
		try {
			if ( [] === $this->last_http || ! class_exists( YSLogger::class ) ) { return; }
			$account = is_string( $params['user_account'] ?? null ) ? $params['user_account'] : '';
			$secrets = self::diagnostic_secrets( $params, $encrypted );
			$empty = [];
			foreach ( $params as $field => $value ) { if ( is_string( $field ) && '' === $value ) { $empty[] = $field; } }
			$context = [
				'reason' => $reason, 'order_id' => (int) ( $order_data['order_id'] ?? 0 ), 'order_no' => self::text( $params['OrderNo'] ?? '' ),
				'service' => self::text( $params['Logistic_service'] ?? '' ), 'deliver_mode' => self::text( $params['DeliverMode'] ?? '' ),
				'user_account_tail' => self::account_tail( $account ), 'empty_fields' => $empty,
			];
			if ( isset( $this->last_http['transport_error'] ) ) {
				$error = $this->last_http['transport_error'];
				$context['transport_code'] = self::diagnostic_text( method_exists( $error, 'get_error_code' ) ? (string) $error->get_error_code() : '', $secrets, $account, 60, $encrypted );
				$context['transport_message'] = self::diagnostic_text( method_exists( $error, 'get_error_message' ) ? (string) $error->get_error_message() : '', $secrets, $account, 200, $encrypted );
			} else {
				$body = is_string( $this->last_http['body'] ?? null ) ? $this->last_http['body'] : '';
				$context['http_status'] = (int) ( $this->last_http['http_status'] ?? 0 );
				$context['content_type'] = substr( (string) preg_replace( '/[^\x20-\x7E]/', '', (string) ( $this->last_http['content_type'] ?? '' ) ), 0, 100 );
				$context['body_length'] = strlen( $body );
				if ( null === $data ) {
					// 整段回應能解成 JSON 字串時，用解開後的字串（裡面的 \uXXXX、\/ 都已還原）。
					$decoded = json_decode( $body );
					$context['body_excerpt'] = self::diagnostic_text( is_string( $decoded ) ? $decoded : $body, $secrets, $account, 200, $encrypted );
				} else {
					$fields = array_change_key_case( $data, CASE_LOWER );
					foreach ( [ 'paynow_status' => 'status', 'paynow_error_code' => 'errorcode', 'paynow_error_msg' => 'errormsg', 'paynow_return_msg' => 'returnmsg' ] as $key => $field ) {
						if ( is_scalar( $fields[ $field ] ?? null ) ) { $context[ $key ] = self::diagnostic_text( (string) $fields[ $field ], $secrets, $account, 200, $encrypted ); }
					}
					$context['response_fields'] = array_slice( array_values( array_filter( array_keys( $data ), static fn( $field ) => is_string( $field ) && 1 === preg_match( '/^[A-Za-z0-9_]{1,40}$/D', $field ) ) ), 0, 30 );
					// 四種編號只記有沒有值（true／false），不記值。
					$context['numbers_present'] = self::provider_numbers_present( $data );
				}
			}
			YSLogger::error( 'paynow_shipping', 'PayNow 建立物流單沒有確認成功，已記下回應摘要。', $context );
		} catch ( \Throwable $e ) {
			unset( $e );
		}
	}

	/** 去機密後的單行文字：拿掉 HTML 與控制字元，遮掉密碼、密文（含 8 字以上的片段）、PassCode、個資，會員帳號只留末 2 碼，最多 $limit 字。 */
	private static function diagnostic_text( string $text, #[\SensitiveParameter] array $secrets, #[\SensitiveParameter] string $account, int $limit = 200, #[\SensitiveParameter] string $cipher = '' ): string {
		// 先還原 %XX、JSON 的 \/ 與 \uXXXX，被切開或被跳脫的密文、個資才會變回原樣，下面才遮得到。
		$text = self::unescape_unicode( str_replace( '\\/', '/', rawurldecode( $text ) ) );
		$text = function_exists( 'mb_scrub' ) ? mb_scrub( $text, 'UTF-8' ) : (string) preg_replace( '/[^\x09\x0A\x0D\x20-\x7E]/', '?', $text );
		$text = (string) preg_replace( '#<(script|style)\b[^>]*>.*?</\1\s*>#is', ' ', $text );
		$text = html_entity_decode( strip_tags( $text ), ENT_QUOTES | ENT_HTML5, 'UTF-8' );
		$text = (string) preg_replace( '/[\p{Cc}\p{Cf}]+/u', ' ', $text );
		usort( $secrets, static fn( $a, $b ) => strlen( (string) $b ) <=> strlen( (string) $a ) );
		foreach ( $secrets as $secret ) {
			$secret = (string) $secret;
			if ( ( function_exists( 'mb_strlen' ) ? mb_strlen( $secret, 'UTF-8' ) : strlen( $secret ) ) >= 2 ) { $text = str_ireplace( $secret, '[redacted]', $text ); }
		}
		$text = self::mask_cipher_fragments( $text, $cipher );
		if ( '' !== $account ) { $text = str_ireplace( $account, self::account_tail( $account ), $text ); }
		$text = (string) preg_replace( '/[A-Z0-9._%+\-]+@[A-Z0-9.\-]+\.[A-Z]{2,}/i', '[email]', $text );
		$text = (string) preg_replace( '/(?:\+?886[\s\-]?|0)9(?:[\s\-]?\d){8}/', '[phone]', $text );
		$text = (string) preg_replace( '#[A-Za-z0-9+/]{24,}={0,2}#', '[redacted]', $text );
		$text = trim( (string) preg_replace( '/\s+/u', ' ', $text ) );
		return function_exists( 'mb_substr' ) ? mb_substr( $text, 0, $limit, 'UTF-8' ) : substr( $text, 0, $limit );
	}

	private static function account_tail( #[\SensitiveParameter] string $account ): string { return '' === $account ? '' : '**' . substr( $account, -2 ); }

	/** 把 JSON 的 \uXXXX 還原成 UTF-8；單獨的代理字元換成 ?。 */
	private static function unescape_unicode( string $text ): string {
		return (string) preg_replace_callback( '/(?:\\\\u[0-9a-fA-F]{4})+/', static function ( array $run ): string {
			$decoded = json_decode( '"' . $run[0] . '"' );
			if ( is_string( $decoded ) ) { return $decoded; }
			return (string) preg_replace_callback( '/\\\\u([0-9a-fA-F]{4})/', static function ( array $unit ): string {
				$code = hexdec( $unit[1] );
				return ( $code >= 0xD800 && $code <= 0xDFFF ) ? '?' : (string) json_decode( '"\\u' . $unit[1] . '"' );
			}, $run[0] );
		}, $text );
	}

	/** 8 字以上、而且含本次密文 8 字子字串的英數片段一律遮掉（密文被切成不到 24 字的片段時，上面的整段比對與 24 字規則都抓不到）。 */
	private static function mask_cipher_fragments( string $text, #[\SensitiveParameter] string $cipher ): string {
		if ( strlen( $cipher ) < 8 ) { return $text; }
		$grams = [];
		for ( $i = 0, $n = strlen( $cipher ) - 8; $i <= $n; $i++ ) { $grams[ substr( $cipher, $i, 8 ) ] = true; }
		return (string) preg_replace_callback( '#[A-Za-z0-9+/=]{8,}#', static function ( array $run ) use ( $grams ): string {
			for ( $i = 0, $n = strlen( $run[0] ) - 8; $i <= $n; $i++ ) { if ( isset( $grams[ substr( $run[0], $i, 8 ) ] ) ) { return '[redacted]'; } }
			return $run[0];
		}, $text );
	}

	/** 去掉地址前面的郵遞區號（3 碼、3+2 或 3+3 碼）。 */
	private static function without_postcode( string $address ): string { return (string) preg_replace( '/^\s*\d{3}(?:-?\d{2,3})?\s*/u', '', $address ); }

	/** 核心「商店資訊」的商店 Email（設定鍵 shop_email）。 */
	private static function shop_email(): string { return class_exists( YSEcommerce::class ) ? self::text( YSEcommerce::get_instance()->get_setting( 'shop_email', '' ) ) : ''; }

	private function bound_label( string $number, array $context = [] ): ?object {
		global $wpdb;
		if ( '' === $number || ! isset( $wpdb ) || ! defined( 'YS_ECOMMERCE_TABLE_PREFIX' ) ) { return null; }
		$table = $wpdb->prefix . YS_ECOMMERCE_TABLE_PREFIX . 'shipping_labels';
		$rows = $wpdb->get_results( $wpdb->prepare( "SELECT * FROM {$table} WHERE provider_trade_no = %s AND provider = %s AND shipping_method = %s AND is_cancelled = 0 AND status <> 'cancelled' LIMIT 2", $number, 'paynow', $this->shipping->get_id() ) );
		if ( '' !== (string) ( $wpdb->last_error ?? '' ) || ! is_array( $rows ) || 1 !== count( $rows ) ) { return null; }
		$row = $rows[0];
		foreach ( [ 'label_id' => 'id', 'order_id' => 'order_id', 'provider' => 'provider', 'provider_trade_no' => 'provider_trade_no', 'merchant_trade_no' => 'merchant_trade_no', 'shipping_method' => 'shipping_method' ] as $key => $column ) { if ( isset( $context[ $key ] ) && (string) $context[ $key ] !== (string) ( $row->$column ?? '' ) ) { return null; } }
		return $row;
	}

	private function print_context( string $number, array $context ): array {
		if ( ! isset( $context['labels'] ) ) { return $context; }
		if ( ! is_array( $context['labels'] ) ) { return [ 'provider_trade_no' => '' ]; }
		$matches = array_values( array_filter( $context['labels'], static fn( $row ) => is_array( $row ) && ( $row['provider_trade_no'] ?? null ) === $number ) );
		return 1 === count( $matches ) ? $matches[0] : [ 'provider_trade_no' => '' ];
	}

	private static function valid_supplier_url( string $url ): bool {
		return false !== filter_var( $url, FILTER_VALIDATE_URL ) && 'https' === wp_parse_url( $url, PHP_URL_SCHEME ) && in_array( wp_parse_url( $url, PHP_URL_HOST ), [ 'logistic.paynow.com.tw', 'testlogistic.paynow.com.tw' ], true ) && null === wp_parse_url( $url, PHP_URL_USER ) && null === wp_parse_url( $url, PHP_URL_PASS );
	}

	private static function text( $value ): string { return is_scalar( $value ) ? sanitize_text_field( (string) $value ) : ''; }
	private static function supplement_order_data( array $data ): array {
		$order = ! empty( $data['order_id'] ) && class_exists( YSOrder::class ) ? YSOrder::find( (int) $data['order_id'] ) : null;
		if ( $order ) {
			if ( ! array_key_exists( 'product_amount', $data ) ) { $data['product_amount'] = $order->total ?? null; }
			if ( ! array_key_exists( 'receiver_email', $data ) ) { $data['receiver_email'] = $order->billing_email ?? ''; }
			if ( '' !== self::text( $data['receiver_store_id'] ?? '' ) && self::text( $data['receiver_store_id'] ) === (string) ( $order->cvs_store_id ?? '' ) ) {
				if ( ! array_key_exists( 'receiver_store_name', $data ) ) { $data['receiver_store_name'] = $order->cvs_store_name ?? ''; }
				if ( ! array_key_exists( 'receiver_store_address', $data ) && ! array_key_exists( 'receiver_address', $data ) ) { $data['receiver_store_address'] = $order->cvs_store_addr ?? ''; }
			}
		}
		// 寄件人 Email 由商店設定決定，不接受個別訂單覆寫。
		$data['sender_email'] = class_exists( YSEcommerce::class ) ? YSEcommerce::get_instance()->get_setting( 'shipping_paynow_sender_email', '' ) : '';
		return $data;
	}
	private static function without_secrets( array $data, #[\SensitiveParameter] string $api ): array {
		$out = [];
		foreach ( $data as $key => $value ) {
			if ( is_string( $key ) && preg_match( '/(?:api.?code|password|passcode|hash.?key|hash.?iv|token|secret|credential|encryptdata|hashdata)/i', $key ) ) { continue; }
			$out[ $key ] = is_array( $value ) ? self::without_secrets( $value, $api ) : ( is_string( $value ) && '' !== $api ? str_replace( $api, '[redacted]', $value ) : $value );
		}
		return $out;
	}
	private static function is_cod( array $data ): bool {
		if ( isset( $data['collection_mode'] ) ) { return 'collect' === $data['collection_mode']; }
		if ( isset( $data['payment_method'] ) ) { return 'ys_ec_cod' === $data['payment_method']; }
		return ! empty( $data['is_cod'] );
	}
	private static function failure( string $message ): array { return [ 'success' => false, 'message' => $message ]; }
}
