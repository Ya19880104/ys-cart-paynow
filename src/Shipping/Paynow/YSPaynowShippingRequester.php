<?php

namespace YangSheep\YSCartPaynow\Shipping\Paynow;

defined( 'ABSPATH' ) || exit;

use YangSheep\Ecommerce\Models\YSOrder;
use YangSheep\Ecommerce\Services\Shipping\YSOrderDestination;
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

	/** 四種編號在店家訊息裡的名稱。 */
	private const NUMBER_LABELS = [ 'LogisticNumber' => '物流單號', 'paymentno' => '貨運編號', 'validationno' => '驗證碼', 'ShipmentNo' => 'ShipmentNo' ];

	/**
	 * 外掛記錄要記下的回覆欄位（鍵名小寫 => 類型）。只記這些鍵；寄件人、收件人等其他鍵一律不記。
	 * text：去機密的文字（同 diagnostic_text）；id：編號類，只留英數與 _ . -，不套電話、長字串規則，才不會把單號遮掉。
	 * 建單：PayNow 宅配文件 1.9 第 9～10 頁 Add_Order 回傳欄位，加上正式站 F 回覆實際帶的 ShipmentNo、ErrorCode。
	 * 查詢：第 11 頁 Get_Order_Info 回傳欄位中與貨態有關的。取消：回覆的狀態與訊息。
	 */
	private const CREATE_REPLY_FIELDS = [ 'status' => 'text', 'errormsg' => 'text', 'errorcode' => 'text', 'returnmsg' => 'text', 'logisticservice' => 'text', 'logisticnumber' => 'id', 'paymentno' => 'id', 'validationno' => 'id', 'shipmentno' => 'id', 'orderno' => 'id', 'logisticserviceid' => 'id' ];
	private const QUERY_REPLY_FIELDS = [ 'status' => 'text', 'errormsg' => 'text', 'delivery_status' => 'text', 'detail_status_description' => 'text', 'logistic_serviece' => 'text', 'logisticnumber' => 'id', 'logno' => 'id', 'sno' => 'id', 'paynowlogisticcode' => 'id', 'paymentno' => 'id' ];
	private const CANCEL_REPLY_FIELDS = [ 'status' => 'text', 'errormsg' => 'text', 'returnmsg' => 'text' ];

	/** 建單記錄的 message 都用這個開頭（1.1.15～1.1.19 的舊記錄也是），訂單頁補正失敗原因時用它篩選。 */
	public const CREATE_LOG_PREFIX = 'PayNow 建立物流單';

	/** 最後一次送出的回應中繼資料，只給外掛記錄用，不回傳、不存檔。 */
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
		// 收件人 Email 只用顧客資料；缺值由共用 prepare() 在送出前拒絕，不拿商店或寄件人的信箱頂替。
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
		// 建單只送一次。送出之後不論結果，都把 PayNow 回了什麼寫一筆去機密的記錄；店家訊息與訂單紀錄只寫 PayNow 回覆的事實。
		$data = null;
		if ( ! $response['success'] ) {
			$reason = isset( $this->last_http['transport_error'] ) ? 'transport_error' : 'http_status';
		} else {
			$decoded = json_decode( $response['body'], true );
			$data = is_array( $decoded ) ? $decoded : null;
			if ( null === $data ) { $reason = 'non_json'; }
			elseif ( 'F' === ( $data['Status'] ?? null ) ) { $reason = 'status_f'; }
			elseif ( 'S' !== ( $data['Status'] ?? null ) ) { $reason = 'unexpected_status'; }
			elseif ( '' === self::text( $data['LogisticNumber'] ?? '' ) ) { $reason = 'missing_logistic_number'; }
			elseif ( self::order_no_mismatch( $data, $order_no ) ) { $reason = 'order_no_mismatch'; }
			else { $reason = 'created'; }
		}
		// 結果判定只看 PayNow 的原始回覆（未遮罩、未截斷），在組記錄之前做完；組記錄、寫記錄出錯都不改判定。
		$duplicate = 'status_f' === $reason && null !== $data && self::mentions_duplicate( $data );
		$definite = 'status_f' === $reason && null !== $data && self::is_definite_rejection( $data, $duplicate );
		$outcome = 'created' === $reason ? 'created' : ( $definite ? self::OUTCOME_PROVIDER_FAILED : 'indeterminate' );
		$level = 'created' === $reason ? 'info' : 'error';
		try {
			$context = $this->create_log_context( $reason, $data, $order_data, $params, $encrypted );
			$message = 'created' === $reason ? '' : self::reply_message( $context, $duplicate );
			$error = self::reply_error( $context['response'] ?? [] );
			$context['outcome'] = $outcome;
			if ( '' !== $message ) { $context['result_message'] = $message; }
		} catch ( \Throwable $e ) {
			unset( $e );
			// 店家訊息改用固定字句（不碰回覆內容），記錄只留結果與訂單編號。
			$message = 'created' === $reason ? '' : self::unlogged_message( $reason, $response );
			$error = '';
			$context = [ 'event' => 'add_order', 'reason' => $reason, 'order_id' => (int) ( $order_data['order_id'] ?? 0 ), 'order_no' => $order_no, 'outcome' => $outcome ];
			if ( '' !== $message ) { $context['result_message'] = $message; }
		}
		self::write_log( $level, self::CREATE_LOG_PREFIX . '：' . ( '' !== $message ? $message : __( '成功。', 'ys-cart-paynow' ) ), $context );
		if ( 'status_f' === $reason ) {
			self::record_create_rejection( (int) ( $order_data['order_id'] ?? 0 ), $definite && '' !== $error ? sprintf( __( '建立物流單失敗：%s', 'ys-cart-paynow' ), $error ) : sprintf( __( '建立物流單時 %s', 'ys-cart-paynow' ), $message ) );
		}
		// 核心訂單頁會在訊息前加「建立失敗：」，這裡不再自己加。
		if ( $definite ) { return [ 'success' => false, 'outcome' => self::OUTCOME_PROVIDER_FAILED, 'automatic_retry_allowed' => false, 'message' => $message ]; }
		if ( 'created' !== $reason || null === $data ) { return self::failure( $message ); }
		$data = self::without_secrets( $data, $api );
		$data['OrderNo'] = $order_no;
		$data['TotalAmount'] = $amount;
		return [ 'success' => true, 'label_id' => self::text( $data['LogisticNumber'] ), 'provider_trade_no' => self::text( $data['LogisticNumber'] ), 'tracking_no' => self::text( $data['paymentno'] ?? $data['LogisticNumber'] ), 'merchant_trade_no' => $order_no, 'logistics_subtype' => $service, 'cvs_payment_no' => self::text( $data['paymentno'] ?? '' ), 'cvs_validation_no' => self::text( $data['validationno'] ?? '' ), 'status' => 'created', 'raw_response' => $data, 'raw' => $data ];
	}

	public function query_status( string $label_id, array $context = [] ): array {
		if ( '' === $label_id || ( isset( $context['provider_trade_no'] ) && $context['provider_trade_no'] !== $label_id ) || ( isset( $context['provider'] ) && 'paynow' !== $context['provider'] ) ) { return self::failure( __( '物流查詢資料不符。', 'ys-cart-paynow' ) ); }
		$response = $this->request( '/api/Orderapi/Get_Order_Info?LogisticNumber=' . rawurlencode( $label_id ) . '&sno=1', 'GET' );
		// 沒送出（設定不完整）不記；送出之後不論結果都記一筆結果摘要。
		if ( ! $response['success'] && [] === $this->last_http ) { return $response; }
		$data = $response['success'] ? json_decode( $response['body'], true ) : null;
		$result = $response['success'] ? $this->query_result( $data, $label_id, (string) $response['body'] ) : $response;
		try {
			$log = [ 'event' => 'get_order_info', 'outcome' => $result['success'] ? 'ok' : ( $response['success'] ? 'failed' : $this->unanswered_outcome() ), 'order_id' => (int) ( is_numeric( $context['order_id'] ?? null ) ? $context['order_id'] : 0 ), 'order_no' => self::text( $context['merchant_trade_no'] ?? '' ), 'logistic_number' => self::text( $label_id ) ]
				+ $this->reply_context( is_array( $data ) ? $data : null, self::QUERY_REPLY_FIELDS, [ $this->shipping->get_apicode() ], $this->shipping->get_user_account(), '' );
			if ( ! $result['success'] ) { $log['result_message'] = (string) $result['message']; }
			self::write_log( $result['success'] ? 'info' : 'warning', __( 'PayNow 查詢物流單', 'ys-cart-paynow' ) . '：' . ( $result['success'] ? __( '成功。', 'ys-cart-paynow' ) : (string) $result['message'] ), $log );
		} catch ( \Throwable $e ) { unset( $e ); }
		return $result;
	}

	/** 查詢回覆轉成核心要的結果（1.1.19 起的判斷不變；失敗訊息只寫 PayNow 回了什麼）。 */
	private function query_result( $data, string $label_id, string $body ): array {
		if ( ! is_array( $data ) ) { return self::failure( $this->unexpected_reply_message( $body, [ $this->shipping->get_apicode() ], true ) ); }
		// Every echoed identifier belongs to this request, including an optional LogNo.
		foreach ( [ 'LogNo', 'LogisticNumber' ] as $field ) {
			if ( array_key_exists( $field, $data ) && ( ! is_string( $data[ $field ] ) || $label_id !== $data[ $field ] ) ) {
				return self::failure( __( '物流查詢回覆的單號不符。', 'ys-cart-paynow' ) );
			}
		}
		// Get_Order_Info 的 Status 與 Add_Order 不同：0 是有效訂單，1 是無效訂單；無效不代表已取消，不能據此放掉建單。
		if ( '1' === ( $data['Status'] ?? null ) ) {
			// 無效回覆有時只有 Status，仍由請求本身的物流編號綁定。
			return [
				'success' => false, 'outcome' => 'provider_invalid', 'provider' => 'paynow',
				'provider_trade_no' => $label_id, 'status' => 'invalid',
				'message' => $this->reply_error_message( $data, [ $this->shipping->get_apicode() ], __( 'PayNow 回覆此物流單為無效訂單。', 'ys-cart-paynow' ) ),
				'data' => [ 'ProviderQueryStatus' => '1', 'ProviderQueryReply' => self::without_secrets(
					array_intersect_key( $data, array_flip( [ 'Status', 'ErrorMsg', 'LogNo', 'LogisticNumber', 'PayNowLogisticCode', 'Delivery_Status', 'Detail_Status_Description', 'paymentno' ] ) ),
					$this->shipping->get_apicode()
				) ],
			];
		}
		if ( ! empty( $data['ErrorMsg'] ) || 'F' === ( $data['Status'] ?? null ) ) { return self::failure( $this->reply_error_message( $data, [ $this->shipping->get_apicode() ], __( 'PayNow 回覆失敗，沒有提供原因。', 'ys-cart-paynow' ) ) ); }
		// 既有有效查詢可省略 Status；有帶時只接受字串 0，仍須通過下方單號與物流狀態檢查。
		if ( array_key_exists( 'Status', $data ) && '0' !== $data['Status'] ) { return self::failure( __( 'PayNow 查詢回覆沒有有效的訂單狀態。', 'ys-cart-paynow' ) ); }
		$home = in_array( $this->shipping->get_service_code(), [ '06', '36' ], true );
		$text = $home ? ( $data['Detail_Status_Description'] ?? $data['Delivery_Status'] ?? '' ) : ( $data['Delivery_Status'] ?? $data['Detail_Status_Description'] ?? '' );
		if ( '' === self::text( $data['LogisticNumber'] ?? '' ) || self::text( $data['LogisticNumber'] ) !== $label_id ) { return self::failure( __( '物流查詢回覆的單號不符。', 'ys-cart-paynow' ) ); }
		$code = self::text( $data['PayNowLogisticCode'] ?? '' );
		if ( '' === $code ) { return self::failure( __( '物流查詢回覆缺少狀態。', 'ys-cart-paynow' ) ); }
		// 核心手動查詢只讀 data.ShipStatus；放物流代碼，不放回覆本身 S/F 的 Status。
		return [ 'success' => true, 'status' => $code, 'status_text' => self::text( $text ), 'tracking_no' => self::text( $data['paymentno'] ?? $label_id ), 'data' => [ 'ShipStatus' => $code, 'ShipStatusMsg' => self::text( $text ) ], 'raw' => self::without_secrets( $data, $this->shipping->get_apicode() ) ];
	}

	/** 官方 C2C 2.5 的取消能力；全家不支援，其他服務未據此文件開放。 */
	public static function cancellation_capability( string $service ): array {
		if ( in_array( $service, [ '01', '05' ], true ) ) {
			if ( ! self::core_manual_cancellation_ready() ) {
				return [
					'supported' => false,
					'message' => __( '請先更新 YS CART 核心，再使用系統作廢物流單；也可以到 PayNow 後台作廢物流單。', 'ys-cart-paynow' ),
				];
			}
			return [ 'supported' => true, 'message' => '' ];
		}
		return [
			'supported' => false,
			'message' => '03' === $service
				? __( 'PayNow 全家店到店不支援系統作廢，請到 PayNow 後台作廢物流單。', 'ys-cart-paynow' )
				: __( '這個物流方式請到 PayNow 後台作廢物流單。', 'ys-cart-paynow' ),
		];
	}

	/** 只對新取消 API 驗明核心的人工處置政策；不以版本、事件名稱或未知 manifest 欄位推定。 */
	private static function core_manual_cancellation_ready(): bool {
		$core = '\\YangSheep\\Ecommerce\\Services\\Shipping\\YSOrderShippingCancellation';
		try {
			if ( ! class_exists( $core ) || ! method_exists( $core, 'provider_cancellation_policy' )
				|| ! is_callable( [ $core, 'provider_cancellation_policy' ] ) ) {
				return false;
			}
			$method = new \ReflectionMethod( $core, 'provider_cancellation_policy' );
			if ( ! $method->isPublic() || ! $method->isStatic() ) {
				return false;
			}
			return 'merchant_manual:v1' === $core::provider_cancellation_policy();
		} catch ( \Throwable $error ) {
			return false;
		}
	}

	/** 新核心傳完整標籤 context；舊介面傳物流號時仍回 bool。 */
	public function cancel_order( string|array $input ): bool|array {
		$context = is_array( $input ) ? $input : [];
		$number = self::text( is_array( $input ) ? ( $input['provider_trade_no'] ?? '' ) : $input );
		$service = $this->shipping->get_service_code();
		$capability = self::cancellation_capability( $service );
		if ( ! $capability['supported'] ) {
			$this->log_cancel( $number, $context, null, null, null, false, [], $capability['message'] );
			return is_array( $input ) ? [ 'success' => false, 'outcome' => 'unsupported', 'message' => $capability['message'] ] : false;
		}
		$label = $this->bound_label( $number, $context );
		$order = $label && class_exists( YSOrder::class ) ? YSOrder::find( (int) $label->order_id ) : null;
		$original = $label && is_string( $label->raw_response ?? null ) ? json_decode( $label->raw_response, true ) : null;
		// 使用原建單金額與商家編號，不能用後來可能更改的 order.total 或 PayNow 物流號重建 PassCode。
		$amount = is_array( $original ) && array_key_exists( 'TotalAmount', $original ) ? $original['TotalAmount'] : null;
		$merchant = $label->merchant_trade_no ?? null;
		$original_matches = is_array( $original ) && is_string( $merchant ) && '' !== $merchant
			&& strlen( $merchant ) <= 30 && self::text( $merchant ) === $merchant;
		if ( $original_matches ) {
			foreach ( $original as $key => $value ) {
				if ( is_string( $key ) && 'orderno' === strtolower( $key ) && ( ! is_string( $value ) || ! hash_equals( $merchant, $value ) ) ) {
					$original_matches = false;
				}
			}
		}
		$bound_service = $label && 'paynow' === ( $label->provider ?? null )
			&& $this->shipping->get_id() === ( $label->shipping_method ?? null )
			&& $service === ( $label->logistics_subtype ?? null )
			&& $number === ( $label->provider_trade_no ?? null )
			&& ( ! array_key_exists( 'logistics_subtype', $context ) || $service === $context['logistics_subtype'] );
		$amount_valid = ( is_string( $amount ) || is_int( $amount ) || is_float( $amount ) )
			&& strlen( (string) $amount ) <= 64 && 1 === preg_match( '/\A[0-9]+(?:\.[0-9]+)?\z/D', (string) $amount )
			&& is_finite( (float) $amount );
		$ok = false;
		$response = null; $data = null; $secrets = [];
		if ( $bound_service && $original_matches && $amount_valid ) {
			$pass = YSPaynowProtocol::pass_code( $this->shipping->get_user_account(), $merchant, $amount, $this->shipping->get_apicode() );
			// 回覆內容（店家訊息與記錄）要遮的值：API 密碼、PassCode，以及這張訂單收件人的姓名、電話、地址。
			$secrets = array_merge( [ $this->shipping->get_apicode(), $pass ], self::recipient_secrets( $order ) );
			$response = $this->request( '/api/Orderapi/CancelOrder', 'DELETE', [ 'LogisticNumber' => $number, 'sno' => '1', 'PassCode' => $pass ] );
			if ( $response['success'] ) {
				$data = json_decode( $response['body'], true );
				// 延續既有取消回覆的成功字句；JSON 字串與純文字用同一個完整比對，不把「取消成功但失敗」等前綴當成功。
				$text_reply = JSON_ERROR_NONE === json_last_error() ? ( is_string( $data ) ? $data : null ) : $response['body'];
				$ok = is_array( $data ) ? in_array( $data['Status'] ?? null, [ 'S', '0' ], true ) && empty( $data['ErrorMsg'] )
					: is_string( $text_reply ) && 1 === preg_match( '/\A(?:S,訂單已取消|取消成功|訂單已取消)[。！!]?\z/u', trim( $text_reply ) );
			}
		}
		$message = $ok ? '' : $this->cancel_failure_message( $response, $data, $secrets, null !== $label );
		$this->log_cancel( $number, $context, $label, $response, $data, $ok, $secrets, $message );
		return is_array( $input ) ? [ 'success' => $ok, 'outcome' => $ok ? 'terminal_cancelled' : 'indeterminate', 'message' => $message ] : $ok;
	}

	/**
	 * 取消沒有成功時給店家看的事實，記錄也寫同一句：沒有送出、PayNow 沒有回應或回覆的 HTTP 狀態、PayNow 回覆的錯誤訊息或內容。
	 * 回覆內容去掉 $secrets（API 密碼、PassCode、收件人資料）與會員帳號；整理內容時出錯就用固定字句。
	 */
	private function cancel_failure_message( ?array $response, $data, #[\SensitiveParameter] array $secrets, bool $has_bound_label = false ): string {
		if ( null === $response ) {
			return $has_bound_label
				? __( '原建單資料不完整或與這張物流單不符，未送出作廢。請到 PayNow 後台作廢物流單。', 'ys-cart-paynow' )
				: __( '沒有送出（找不到對應的 PayNow 物流單或金額）。', 'ys-cart-paynow' );
		}
		// 設定不完整沒送出、沒有回應、HTTP 不是 200：request() 已經寫好事實。
		if ( empty( $response['success'] ) ) { return (string) ( $response['message'] ?? '' ); }
		$not_cancelled = __( 'PayNow 回覆的不是取消成功。', 'ys-cart-paynow' );
		if ( is_array( $data ) ) { return $this->reply_error_message( $data, $secrets, $not_cancelled ); }
		// 純文字回覆（取消成功也是純文字）：照 PayNow 回的內容寫。
		return $this->unexpected_reply_message( (string) ( $response['body'] ?? '' ), $secrets, false );
	}

	/**
	 * 這張訂單收件人的姓名、電話、地址（遮罩用，不記錄、不回傳）：訂單的收件那組與帳單那組欄位；
	 * 核心有 YSOrderDestination（3.0.2 起）時，另加它解析的收件段（有快照的單，建單送出的就是這份）。
	 * 地址除了路段本身，也加上縣市區與郵遞區號組成的整串；路段是空的就不組，不單獨遮縣市區。少於 2 個字的不收。
	 */
	private static function recipient_secrets( ?object $order ): array {
		if ( null === $order ) { return []; }
		$sets = [];
		foreach ( [ 'shipping_', 'billing_' ] as $prefix ) {
			$set = [];
			foreach ( [ 'name', 'phone', 'postcode', 'state', 'city', 'district', 'address', 'address2' ] as $key ) { $set[ $key ] = $order->{$prefix . $key} ?? ''; }
			$sets[] = $set;
		}
		if ( class_exists( YSOrderDestination::class ) ) {
			try {
				$resolved = YSOrderDestination::resolve( $order );
				$set = [ 'name' => $resolved['recipient_name'] ?? '', 'phone' => $resolved['recipient_phone'] ?? '' ];
				foreach ( [ 'postcode', 'state', 'city', 'district', 'address', 'address2' ] as $key ) { $set[ $key ] = $resolved[ $key ] ?? ''; }
				$sets[] = $set;
			} catch ( \Throwable $e ) { unset( $e ); }
		}
		$values = [];
		foreach ( $sets as $set ) {
			$set = array_map( static fn( $value ) => is_scalar( $value ) ? trim( (string) $value ) : '', $set );
			array_push( $values, $set['name'], $set['phone'], $set['address'], $set['address2'] );
			if ( '' === $set['address'] ) { continue; }
			$street = $set['city'] . $set['district'] . $set['address'];
			$full = $set['state'] . $street . $set['address2'];
			array_push( $values, $street, $full, $set['postcode'] . $street, $set['postcode'] . $full );
		}
		$values = array_filter( $values, static fn( string $value ) => ( function_exists( 'mb_strlen' ) ? mb_strlen( $value, 'UTF-8' ) : strlen( $value ) ) >= 2 );
		return array_values( array_unique( $values ) );
	}

	/** 取消的結果摘要寫進外掛記錄：沒送出、PayNow 沒有回應、回覆不是取消成功、取消成功都記。不記 PassCode、API 密碼、完整帳號與收件人資料。 */
	private function log_cancel( string $number, array $context, ?object $label, ?array $response, $data, bool $ok, #[\SensitiveParameter] array $secrets, string $message ): void {
		try {
			$sent = null !== $response && [] !== $this->last_http;
			$outcome = ! $sent ? 'not_sent' : ( $ok ? 'cancelled' : ( empty( $response['success'] ) ? $this->unanswered_outcome() : 'not_cancelled' ) );
			$order_id = $label ? ( $label->order_id ?? 0 ) : ( $context['order_id'] ?? 0 );
			$log = [ 'event' => 'cancel_order', 'outcome' => $outcome, 'order_id' => (int) ( is_numeric( $order_id ) ? $order_id : 0 ), 'order_no' => self::text( $label ? ( $label->merchant_trade_no ?? '' ) : ( $context['merchant_trade_no'] ?? '' ) ), 'logistic_number' => $number ];
			if ( $sent ) { $log += $this->reply_context( is_array( $data ) ? $data : null, self::CANCEL_REPLY_FIELDS, $secrets, $this->shipping->get_user_account(), '' ); }
			self::write_log( $ok ? 'info' : 'warning', __( 'PayNow 取消物流單', 'ys-cart-paynow' ) . '：' . ( $ok ? __( '成功。', 'ys-cart-paynow' ) : $message ), $log );
		} catch ( \Throwable $e ) { unset( $e ); }
	}

	/** 送出後沒有拿到 200 的回覆：連線失敗記 no_response，有 HTTP 狀態碼記 http_status（查詢、取消的記錄用）。 */
	private function unanswered_outcome(): string {
		return isset( $this->last_http['transport_error'] ) ? 'no_response' : 'http_status';
	}

	/**
	 * PayNow 回覆的錯誤訊息（ErrorMsg，鍵名不分大小寫）去機密後最多 100 字，寫成「PayNow 回覆：…」；
	 * 沒有可顯示的錯誤訊息，或整理內容時出錯，就回 $fallback。查詢、取消共用。
	 */
	private function reply_error_message( array $data, #[\SensitiveParameter] array $secrets, string $fallback ): string {
		try {
			$error = self::field( $data, 'errormsg' );
			$error = is_string( $error ) || is_int( $error ) || is_float( $error ) ? self::clip( self::diagnostic_text( (string) $error, $secrets, $this->shipping->get_user_account() ), 100 ) : '';
			if ( '' !== $error ) { return sprintf( __( 'PayNow 回覆：%s', 'ys-cart-paynow' ), $error ); }
		} catch ( \Throwable $e ) { unset( $e ); }
		return $fallback;
	}

	/**
	 * 回覆不是 JSON 物件時給店家看的事實：內容是空的，或去機密後的前 100 字。
	 * $unexpected：查詢要的是 JSON，寫「不是預期的格式」；取消本來就可能回純文字，直接寫「PayNow 回覆：…」。整理內容時出錯就不帶內容。
	 */
	private function unexpected_reply_message( string $body, #[\SensitiveParameter] array $secrets, bool $unexpected ): string {
		if ( '' === $body ) { return __( 'PayNow 回覆的內容是空的。', 'ys-cart-paynow' ); }
		$excerpt = '';
		try {
			$decoded = json_decode( $body );
			$excerpt = self::clip( self::diagnostic_text( is_string( $decoded ) ? $decoded : $body, $secrets, $this->shipping->get_user_account() ), 100 );
		} catch ( \Throwable $e ) { unset( $e ); }
		if ( ! $unexpected ) { return '' !== $excerpt ? sprintf( __( 'PayNow 回覆：%s', 'ys-cart-paynow' ), $excerpt ) : __( 'PayNow 回覆的不是取消成功。', 'ys-cart-paynow' ); }
		return '' !== $excerpt ? sprintf( __( 'PayNow 回覆的內容不是預期的格式：%s', 'ys-cart-paynow' ), $excerpt ) : __( 'PayNow 回覆的內容不是預期的格式。', 'ys-cart-paynow' );
	}

	/** 組建單記錄時出錯的店家訊息：只用固定字句與 request() 已寫好的連線結果，不碰回覆內容。 */
	private static function unlogged_message( string $reason, array $response ): string {
		return match ( $reason ) {
			'transport_error', 'http_status' => (string) ( $response['message'] ?? '' ),
			'status_f' => __( 'PayNow 回覆失敗（狀態 F），外掛整理回覆內容時出錯，沒有記下原因。', 'ys-cart-paynow' ),
			'unexpected_status' => __( 'PayNow 沒有回覆建立成功的狀態 S，外掛整理回覆內容時出錯。', 'ys-cart-paynow' ),
			'non_json' => __( 'PayNow 回覆的內容不是預期的格式。', 'ys-cart-paynow' ),
			'missing_logistic_number' => __( 'PayNow 回覆沒有物流單號。', 'ys-cart-paynow' ),
			'order_no_mismatch' => __( '物流回覆的訂單編號不符。', 'ys-cart-paynow' ),
			default => __( 'PayNow 有回覆，外掛整理回覆內容時出錯。', 'ys-cart-paynow' ),
		};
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

	/** PayNow API 逾時 30 秒（多數外掛的做法；1.1.19 以前建單、查詢、取消是 45 秒，列印網址原本就是 30 秒）。 */
	private const HTTP_TIMEOUT = 30;

	private function request( string $path, string $method, #[\SensitiveParameter] array $body = [], int $timeout = self::HTTP_TIMEOUT ): array {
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
		if ( is_wp_error( $response ) ) {
			return self::failure( sprintf( __( 'PayNow 沒有回應（%s）', 'ys-cart-paynow' ), self::transport_type( method_exists( $response, 'get_error_code' ) ? (string) $response->get_error_code() : '', method_exists( $response, 'get_error_message' ) ? (string) $response->get_error_message() : '' ) ) );
		}
		$status = wp_remote_retrieve_response_code( $response );
		// 有 HTTP 狀態碼就是 PayNow 有回覆，只是不是 200；只有連線沒有拿到回覆（上面）才寫「沒有回應」。
		if ( 200 !== $status ) { return self::failure( sprintf( __( 'PayNow 回覆 HTTP %d', 'ys-cart-paynow' ), is_numeric( $status ) ? (int) $status : 0 ) ); }
		return [ 'success' => true, 'body' => wp_remote_retrieve_body( $response ) ];
	}

	/**
	 * 連線沒有拿到回覆時的原因（固定字串）：cURL 錯誤碼優先，其次看錯誤訊息的關鍵字；都對不上就寫連線錯誤加錯誤代碼（只留英數與 _ . -）。
	 * 建單記錄、訂單頁補正舊記錄的原因共用這一份。
	 */
	public static function transport_type( string $code, string $message ): string {
		$curl = 1 === preg_match( '/cURL error (\d+)/i', $message, $match ) ? (int) $match[1] : 0;
		$by_code = [ 28 => '連線逾時', 6 => '找不到 PayNow 主機', 7 => '無法連線', 52 => '回傳內容是空的', 55 => '連線中斷', 56 => '連線中斷' ];
		if ( isset( $by_code[ $curl ] ) ) { return $by_code[ $curl ]; }
		if ( in_array( $curl, [ 35, 51, 53, 54, 58, 59, 60, 64, 66, 77, 80, 82, 83, 90, 91 ], true ) ) { return 'SSL 連線失敗'; }
		foreach ( [ '/timed out|timeout/i' => '連線逾時', '/resolve host|name or service not known|getaddrinfo/i' => '找不到 PayNow 主機', '/failed to connect|connection refused|couldn\'t connect/i' => '無法連線', '/\bSSL\b|certificate/i' => 'SSL 連線失敗', '/empty reply/i' => '回傳內容是空的', '/connection reset|recv failure|send failure/i' => '連線中斷' ] as $pattern => $type ) {
			if ( 1 === preg_match( $pattern, $message ) ) { return $type; }
		}
		$code = substr( (string) preg_replace( '/[^A-Za-z0-9_.\-]/', '', $code ), 0, 40 );
		return '' !== $code ? '連線錯誤 ' . $code : '連線錯誤';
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
		if ( '' === self::text( $order_data['receiver_email'] ?? '' ) ) {
			return __( '這張訂單沒有收件人 Email，PayNow 要求必填。請在訂單補上顧客 Email，再建立物流單', 'ys-cart-paynow' );
		}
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
	 * Status 恰為 F 的這份回覆是不是 PayNow 明確拒絕、什麼都沒建立。$data 是 PayNow 的原始回覆（未遮罩、未截斷），不是記錄的內容。
	 *
	 * 這是我們這一次 HTTPS 請求的直接回應（主機固定為 PayNow 兩個網域），PayNow 文件定義 F＝失敗。其餘條件：
	 * 錯誤訊息（ErrorMsg，鍵名不分大小寫）是字串，還原 %XX、HTML 實體、字面 \uXXXX 並去掉標籤後還有空白以外的字（同畫面顯示）；
	 * LogisticNumber、paymentno、validationno、ShipmentNo（鍵名不分大小寫）都是空值或沒有；
	 * 錯誤或回傳訊息沒有提到「重複」「已存在」這類字眼（$duplicate，原文與還原後的文字都看）。
	 * 都符合就一律算明確拒絕。回覆帶任何編號表示 PayNow 那邊可能已經建立了東西；提到重複表示 PayNow 那邊已經有這個訂單編號的物流單，這兩種都不算。
	 */
	private static function is_definite_rejection( array $data, bool $duplicate ): bool {
		$error = self::field( $data, 'errormsg' );
		if ( ! is_string( $error ) || ! self::has_text( $error ) ) { return false; }
		return ! in_array( true, self::provider_numbers_present( $data ), true ) && ! $duplicate;
	}

	/**
	 * 錯誤或回傳訊息（鍵名不分大小寫）提到重複、已存在這類字眼：原文或還原 %XX、HTML 實體、字面 \uXXXX 後的文字有提到就算。
	 * 建單判定時傳 PayNow 的原始回覆；補正舊記錄時只有記錄裡的欄位可看。
	 */
	private static function mentions_duplicate( array $fields ): bool {
		foreach ( $fields as $key => $value ) {
			if ( ! is_string( $key ) || ! in_array( strtolower( $key ), [ 'errormsg', 'returnmsg' ], true ) || ! is_scalar( $value ) ) { continue; }
			if ( self::mentions_existing_order( (string) $value ) || self::mentions_existing_order( self::decoded_text( (string) $value ) ) ) { return true; }
		}
		return false;
	}

	/**
	 * 判定與畫面共用的文字還原：%XX、JSON 的 \/ 與字面 \uXXXX、HTML 實體，拿掉 script／style 與標籤。不遮罩、不截斷。
	 * diagnostic_text() 先做這一步再遮罩，判定看到的字和店家看到的字是同一段。
	 */
	private static function decoded_text( string $text ): string {
		$text = self::unescape_unicode( str_replace( '\\/', '/', rawurldecode( $text ) ) );
		$text = function_exists( 'mb_scrub' ) ? mb_scrub( $text, 'UTF-8' ) : (string) preg_replace( '/[^\x09\x0A\x0D\x20-\x7E]/', '?', $text );
		$text = (string) preg_replace( '#<(script|style)\b[^>]*>.*?</\1\s*>#is', ' ', $text );
		return html_entity_decode( strip_tags( $text ), ENT_QUOTES | ENT_HTML5, 'UTF-8' );
	}

	/** 還原後去掉控制字元與空白（含 NBSP、全形空白）還有字。只有 %20、&nbsp; 這類空白的錯誤訊息算沒有原因。 */
	private static function has_text( string $text ): bool {
		return '' !== trim( (string) preg_replace( '/[\p{Cc}\p{Cf}\s]+/u', ' ', self::decoded_text( $text ) ) );
	}

	/**
	 * 給店家看的建單結果（只寫 PayNow 回了什麼），$context 是建單記錄的內容。
	 * 建單當下與訂單頁補正舊記錄（YSPaynowFailureReason）共用這一份，兩邊寫出來的字一樣。成功或認不得的記錄回空字串。
	 * $duplicate：建單當下由原始回覆判斷的「提到重複」；補正舊記錄時不傳（null），改看記錄裡的欄位。
	 */
	public static function reply_message( array $context, ?bool $duplicate = null ): string {
		$fields = is_array( $context['response'] ?? null ) ? $context['response'] : [];
		switch ( $context['reason'] ?? null ) {
			case 'transport_error':
				$type = is_string( $context['transport_type'] ?? null ) && '' !== $context['transport_type'] ? self::clip( $context['transport_type'], 60 ) : self::transport_type( is_scalar( $context['transport_code'] ?? null ) ? (string) $context['transport_code'] : '', is_scalar( $context['transport_message'] ?? null ) ? (string) $context['transport_message'] : '' );
				return sprintf( __( 'PayNow 沒有回應（%s）', 'ys-cart-paynow' ), $type );
			case 'http_status':
				// 有 HTTP 狀態碼就是 PayNow 有回覆，只是不是 200。
				return sprintf( __( 'PayNow 回覆 HTTP %d', 'ys-cart-paynow' ), is_numeric( $context['http_status'] ?? null ) ? (int) $context['http_status'] : 0 );
			case 'non_json':
				$excerpt = is_string( $context['body_excerpt'] ?? null ) ? self::clip( $context['body_excerpt'], 100 ) : '';
				if ( '' !== $excerpt ) { return sprintf( __( 'PayNow 回覆的內容不是預期的格式：%s', 'ys-cart-paynow' ), $excerpt ); }
				return 0 === ( $context['body_length'] ?? null ) ? __( 'PayNow 回覆的內容是空的。', 'ys-cart-paynow' ) : __( 'PayNow 回覆的內容不是預期的格式。', 'ys-cart-paynow' );
			case 'status_f':
				$error = self::reply_error( $fields );
				$facts = [];
				$numbers = self::numbers_text( $fields );
				if ( '' !== $numbers ) { $facts[] = sprintf( __( '回覆帶有%s', 'ys-cart-paynow' ), $numbers ); }
				if ( null === $duplicate ? self::mentions_duplicate( $fields ) : $duplicate ) { $facts[] = __( 'PayNow 表示這個訂單編號已有物流單', 'ys-cart-paynow' ); }
				$head = '' !== $error ? sprintf( __( 'PayNow 回覆：%s', 'ys-cart-paynow' ), $error ) : __( 'PayNow 回覆失敗，沒有提供原因', 'ys-cart-paynow' );
				if ( [] !== $facts ) { return $head . '（' . implode( '；', $facts ) . '）'; }
				return '' !== $error ? $head : $head . '。';
			case 'missing_logistic_number':
				$error = self::reply_error( $fields );
				$status = self::field( $fields, 'status' );
				$status = is_string( $status ) || is_int( $status ) ? self::clip( (string) $status, 20 ) : '';
				$numbers = self::numbers_text( $fields );
				if ( '' !== $error ) {
					$facts = array_values( array_filter( [ '' !== $status ? sprintf( __( '狀態 %s', 'ys-cart-paynow' ), $status ) : '', __( '沒有物流單號', 'ys-cart-paynow' ), '' !== $numbers ? sprintf( __( '回覆帶有%s', 'ys-cart-paynow' ), $numbers ) : '' ] ) );
					return sprintf( __( 'PayNow 回覆：%s', 'ys-cart-paynow' ), $error ) . '（' . implode( '，', $facts ) . '）';
				}
				$head = '' !== $status ? sprintf( __( 'PayNow 回覆狀態 %s，但沒有物流單號', 'ys-cart-paynow' ), $status ) : __( 'PayNow 回覆沒有狀態，也沒有物流單號', 'ys-cart-paynow' );
				return $head . ( '' !== $numbers ? '，' . sprintf( __( '回覆帶有%s', 'ys-cart-paynow' ), $numbers ) : '' ) . '。';
			case 'order_no_mismatch':
				return __( '物流回覆的訂單編號不符。', 'ys-cart-paynow' );
			case 'unexpected_status':
				$status = self::field( $fields, 'status' );
				$status = is_string( $status ) || is_int( $status ) ? self::clip( (string) $status, 20 ) : '';
				return '' !== $status ? sprintf( __( 'PayNow 回覆狀態 %s（建立成功應為 S）。', 'ys-cart-paynow' ), $status ) : __( 'PayNow 回覆沒有建立結果狀態。', 'ys-cart-paynow' );
		}
		return '';
	}

	/** 回覆的錯誤訊息（ErrorMsg，鍵名不分大小寫），最多 100 字；沒有或不是文字、數字時回空字串。 */
	private static function reply_error( $fields ): string {
		$error = is_array( $fields ) ? self::field( $fields, 'errormsg' ) : null;
		return is_string( $error ) || is_int( $error ) || is_float( $error ) ? self::clip( (string) $error, 100 ) : '';
	}

	/** 回覆帶有的編號：「貨運編號 P0001、驗證碼 V0001」；值不是可顯示的編號（例如 true、陣列、已遮掉）時只寫名稱。 */
	private static function numbers_text( array $fields ): string {
		$parts = [];
		foreach ( self::number_details( $fields ) as $name => $value ) { $parts[] = self::NUMBER_LABELS[ $name ] . ( '' !== $value ? ' ' . $value : '' ); }
		return implode( '、', $parts );
	}

	/** 有值的編號（名稱 => 可顯示的值，不能顯示時是空字串），順序固定為 LogisticNumber、paymentno、validationno、ShipmentNo。 */
	private static function number_details( array $fields ): array {
		$out = [];
		foreach ( self::PROVIDER_NUMBER_KEYS as $lower => $name ) {
			foreach ( $fields as $key => $value ) {
				if ( ! is_string( $key ) || strtolower( $key ) !== $lower || self::is_blank( $value ) ) { continue; }
				$out[ $name ] = is_int( $value ) || ( is_string( $value ) && 1 === preg_match( '/^[A-Za-z0-9_.\-]{1,50}$/D', $value ) ) ? (string) $value : '';
				break;
			}
		}
		return $out;
	}

	/** 鍵名不分大小寫取欄位：先取第一個有值的，都沒值就取第一個出現的，沒有這個鍵回 null。 */
	private static function field( array $fields, string $lower ) {
		$first = null; $found = false;
		foreach ( $fields as $key => $value ) {
			if ( ! is_string( $key ) || strtolower( $key ) !== $lower ) { continue; }
			if ( ! self::is_blank( $value ) ) { return $value; }
			if ( ! $found ) { $first = $value; $found = true; }
		}
		return $first;
	}

	/** 單行、去控制字元與標籤、最多 $limit 字。 */
	private static function clip( string $text, int $limit ): string {
		$text = trim( (string) preg_replace( '/[\p{Cc}\p{Cf}\s]+/u', ' ', strip_tags( $text ) ) );
		return trim( function_exists( 'mb_substr' ) ? mb_substr( $text, 0, $limit, 'UTF-8' ) : substr( $text, 0, $limit ) );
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

	/** PayNow 回覆失敗（F）時寫一筆訂單紀錄，內容是已去機密的店家訊息。歷程寫入失敗也不重送請求。 */
	private static function record_create_rejection( int $order_id, string $message ): void {
		try {
			if ( $order_id > 0 && class_exists( '\\YangSheep\\Ecommerce\\Admin\\YSOrderAdmin' ) ) {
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
	 * 建單送出後的記錄內容（channel paynow_shipping，每次送出都記一筆，成功也記）。
	 * 記：訂單 ID、送出的 OrderNo、服務、取貨付款、帳號末 2 碼、送出時是空值的欄位名、HTTP 狀態、Content-Type、回覆長度，
	 * 以及 PayNow 回覆的 CREATE_REPLY_FIELDS 欄位與值（去機密）；非 JSON 回覆記去機密的前 200 字；連線失敗記錯誤代碼、訊息與原因。
	 * 不記 API 密碼、PassCode、JsonOrder 密文、完整會員帳號與收件人、寄件人的姓名、電話、Email、地址。
	 */
	private function create_log_context( string $reason, ?array $data, array $order_data, #[\SensitiveParameter] array $params, #[\SensitiveParameter] string $encrypted ): array {
		$account = is_string( $params['user_account'] ?? null ) ? $params['user_account'] : '';
		$empty = [];
		foreach ( $params as $field => $value ) { if ( is_string( $field ) && '' === $value ) { $empty[] = $field; } }
		$context = [
			'event' => 'add_order', 'reason' => $reason, 'order_id' => (int) ( $order_data['order_id'] ?? 0 ), 'order_no' => self::text( $params['OrderNo'] ?? '' ),
			'service' => self::text( $params['Logistic_service'] ?? '' ), 'deliver_mode' => self::text( $params['DeliverMode'] ?? '' ),
			'user_account_tail' => self::account_tail( $account ), 'empty_fields' => $empty,
		];
		$context += $this->reply_context( $data, self::CREATE_REPLY_FIELDS, self::diagnostic_secrets( $params, $encrypted ), $account, $encrypted );
		// 四種編號各自有沒有值（true／false），值記在 response 裡。
		if ( null !== $data ) { $context['numbers_present'] = self::provider_numbers_present( $data ); }
		return $context;
	}

	/** 這次送出拿到的回覆摘要（建單、查詢、取消共用）：連線失敗的原因，或 HTTP 狀態、Content-Type、長度加上白名單欄位或去機密的前 200 字。 */
	private function reply_context( ?array $data, array $spec, #[\SensitiveParameter] array $secrets, #[\SensitiveParameter] string $account, #[\SensitiveParameter] string $cipher ): array {
		if ( isset( $this->last_http['transport_error'] ) ) {
			$error = $this->last_http['transport_error'];
			$code = method_exists( $error, 'get_error_code' ) ? (string) $error->get_error_code() : '';
			$message = method_exists( $error, 'get_error_message' ) ? (string) $error->get_error_message() : '';
			return [ 'transport_code' => self::diagnostic_text( $code, $secrets, $account, 60, $cipher ), 'transport_message' => self::diagnostic_text( $message, $secrets, $account, 200, $cipher ), 'transport_type' => self::transport_type( $code, $message ) ];
		}
		$body = is_string( $this->last_http['body'] ?? null ) ? $this->last_http['body'] : '';
		$out = [
			'http_status' => (int) ( is_numeric( $this->last_http['http_status'] ?? null ) ? $this->last_http['http_status'] : 0 ),
			'content_type' => substr( (string) preg_replace( '/[^\x20-\x7E]/', '', (string) ( $this->last_http['content_type'] ?? '' ) ), 0, 100 ),
			'body_length' => strlen( $body ),
		];
		if ( null === $data ) {
			// 整段回應能解成 JSON 字串時，用解開後的字串（裡面的 \uXXXX、\/ 都已還原）。
			$decoded = json_decode( $body );
			$out['body_excerpt'] = self::diagnostic_text( is_string( $decoded ) ? $decoded : $body, $secrets, $account, 200, $cipher );
			return $out;
		}
		$out['response'] = [];
		foreach ( $data as $key => $value ) {
			if ( is_string( $key ) && isset( $spec[ strtolower( $key ) ] ) && count( $out['response'] ) < 40 ) { $out['response'][ $key ] = self::reply_value( $value, $spec[ strtolower( $key ) ], $secrets, $account, $cipher ); }
		}
		$out['response_fields'] = array_slice( array_values( array_filter( array_keys( $data ), static fn( $field ) => is_string( $field ) && 1 === preg_match( '/^[A-Za-z0-9_]{1,40}$/D', $field ) ) ), 0, 30 );
		return $out;
	}

	/**
	 * 一個回覆欄位的記錄值：null、true／false 原樣；文字去機密；編號只留英數與 _ . -；
	 * 陣列、物件記空陣列（不記內容；仍算「有值」，也不會被當成文字原因）。
	 */
	private static function reply_value( $value, string $type, #[\SensitiveParameter] array $secrets, #[\SensitiveParameter] string $account, #[\SensitiveParameter] string $cipher ) {
		if ( null === $value || is_bool( $value ) ) { return $value; }
		if ( ! is_scalar( $value ) ) { return []; }
		$text = (string) $value;
		$clean = 'text' === $type ? self::diagnostic_text( $text, $secrets, $account, 200, $cipher ) : self::identifier( $text, $secrets, $account, $cipher );
		return ! is_string( $value ) && $clean === $text ? $value : $clean;
	}

	/**
	 * 編號類欄位的記錄值：只留英數與 _ . -，最多 50 字。含 API 密碼、PassCode、密文片段、會員帳號或這張單的寄件人、收件人資料時整個遮掉；
	 * 原本有值、清完卻是空的也記成 [redacted]，有沒有值的判斷才不會變。
	 */
	private static function identifier( string $value, #[\SensitiveParameter] array $secrets, #[\SensitiveParameter] string $account, #[\SensitiveParameter] string $cipher ): string {
		if ( '' === trim( $value ) ) { return ''; }
		foreach ( array_merge( $secrets, [ $account ] ) as $secret ) {
			$secret = (string) $secret;
			if ( strlen( $secret ) >= 4 && false !== stripos( $value, $secret ) ) { return '[redacted]'; }
		}
		if ( self::mask_cipher_fragments( $value, $cipher ) !== $value ) { return '[redacted]'; }
		$clean = substr( (string) preg_replace( '/[^A-Za-z0-9_.\-]/', '', $value ), 0, 50 );
		return '' !== $clean ? $clean : '[redacted]';
	}

	/** 寫外掛記錄（channel paynow_shipping）；核心沒有記錄工具或寫入失敗都不影響物流結果。 */
	private static function write_log( string $level, string $message, array $context ): void {
		try {
			if ( class_exists( YSLogger::class ) && in_array( $level, [ 'info', 'warning', 'error' ], true ) ) { YSLogger::$level( 'paynow_shipping', $message, $context ); }
		} catch ( \Throwable $e ) {
			unset( $e );
		}
	}

	/** 去機密後的單行文字：拿掉 HTML 與控制字元，遮掉密碼、密文（含 8 字以上的片段）、PassCode、個資，會員帳號只留末 2 碼，最多 $limit 字。 */
	private static function diagnostic_text( string $text, #[\SensitiveParameter] array $secrets, #[\SensitiveParameter] string $account, int $limit = 200, #[\SensitiveParameter] string $cipher = '' ): string {
		// 先還原 %XX、JSON 的 \/ 與 \uXXXX、HTML 實體，被切開或被跳脫的密文、個資才會變回原樣，下面才遮得到（判定也用同一份還原）。
		$text = self::decoded_text( $text );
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
