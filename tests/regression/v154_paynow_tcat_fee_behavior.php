<?php
/**
 * 黑貓宅配：「物流設置」那一格就是實收的基本運費，升級時接手舊資料一次。
 *
 * 載入外掛真實的物流方式類別；只有核心的設定讀寫是替身（沒存過就回呼叫端給的預設值、存過空白就回空字串，與核心相同）。
 * 用法：php v154_paynow_tcat_fee_behavior.php [外掛根目錄]
 * ROW 開頭的每一行是一種舊資料的實收金額；換成舊版外掛的根目錄再跑一次，就是升級前的金額。
 */
declare(strict_types=1);

namespace YangSheep\Ecommerce {
	final class YSEcommerce {
		/** @var array<string,string> */
		public static array $settings = [];
		public static array $writes = [];
		/** 模擬核心的條件寫入：'' 照常、'failed' 寫不進去、'raced' 別的請求剛好先存了 120。 */
		public static string $cas = '';
		public static function get_instance(): self { return new self(); }
		public function get_setting( string $key, $default = null ) { return array_key_exists( $key, self::$settings ) ? self::$settings[ $key ] : $default; }
		public function update_setting( string $key, $value ): bool { self::$writes[] = $key; self::$settings[ $key ] = (string) $value; return true; }
		public function compare_and_set_setting( string $key, ?string $expected, string $value ): string {
			if ( 'failed' === self::$cas ) { return 'failed'; }
			if ( 'raced' === self::$cas ) { self::$settings[ $key ] = '120'; }
			if ( ( self::$settings[ $key ] ?? null ) !== $expected ) { return 'lost'; }
			self::$writes[] = $key;
			self::$settings[ $key ] = $value;
			return 'written';
		}
	}
}
namespace YangSheep\Ecommerce\Shipping {
	interface YSShippingInterface {}
}
namespace {
	use YangSheep\Ecommerce\YSEcommerce as Store;
	use YangSheep\YSCartPaynow\Shipping\Paynow\YSPaynowShippingTcat as Tcat;

	define( 'ABSPATH', __DIR__ . '/' );
	$root = isset( $argv[1] ) ? rtrim( $argv[1], '/\\' ) : dirname( __DIR__, 2 );
	foreach ( [ 'YSPaynowShipping', 'YSPaynowShippingTcat' ] as $class ) {
		require $root . '/src/Shipping/Paynow/' . $class . '.php';
	}
	const KEY = 'shipping_ys_ec_paynow_ship_tcat_';
	$pass = 0;
	$fail = 0;
	$check = static function ( string $name, bool $ok, $actual = null ) use ( &$pass, &$fail ): void {
		$ok ? ++$pass : ++$fail;
		echo ( $ok ? 'PASS ' : 'FAIL ' ) . $name . ( $ok ? '' : ' ' . json_encode( $actual, JSON_UNESCAPED_UNICODE ) ) . "\n";
	};
	$seed = static function ( array $options ): void {
		Store::$settings = [];
		Store::$writes   = [];
		Store::$cas      = '';
		foreach ( $options as $key => $value ) { Store::$settings[ KEY . $key ] = $value; }
	};
	// 一次請求：外掛在 init 接手（舊版沒有這一步）。
	$request = static function (): Tcat {
		if ( method_exists( Tcat::class, 'take_over_base_fee' ) ) { Tcat::take_over_base_fee(); }
		return new Tcat();
	};
	$charge = static fn ( Tcat $method, float $subtotal = 500, float $weight = 0, string $city = '' ): float =>
		$method->calculate_cost( [ [ 'line_total' => $subtotal, 'weight' => $weight, 'qty' => 1 ] ], '' === $city ? [] : [ 'city' => $city ] );
	// 核心「物流設置」那一格的顯示規則：存過就顯示存的，沒存過或空白時顯示 default_base_fee()，外掛沒有這個方法就顯示 0。
	$shown = static function ( Tcat $method ): float {
		$raw = Store::$settings[ KEY . 'base_fee' ] ?? '';
		return '' === $raw ? ( method_exists( $method, 'default_base_fee' ) ? (float) $method->default_base_fee() : 0.0 ) : (float) $raw;
	};

	$three = [ 'base_fee_normal' => '110', 'base_fee_chilled' => '160', 'base_fee_frozen' => '190' ];
	// 舊資料 => [ 存過的設定, 升級前實收, 升級後實收 ]
	$cases = [
		'沒存過'                         => [ [], 100, 100 ],
		'存成空白'                       => [ [ 'base_fee' => '' ], 100, 100 ],
		'存成 0'                         => [ [ 'base_fee' => '0' ], 100, 100 ],
		'存成 120'                       => [ [ 'base_fee' => '120' ], 100, 120 ],
		'冷藏、存成 0'                   => [ [ 'base_fee' => '0', 'temperature' => 'chilled' ], 150, 150 ],
		'冷凍、存成空白'                 => [ [ 'base_fee' => '', 'temperature' => 'frozen' ], 180, 180 ],
		'冷藏、存成 120'                 => [ [ 'base_fee' => '120', 'temperature' => 'chilled' ], 150, 120 ],
		'三個溫層都存過、那一格沒存'     => [ $three, 110, 110 ],
		'三個溫層都存過、那一格 0'       => [ $three + [ 'base_fee' => '0' ], 110, 110 ],
		'三個溫層都存過、那一格 120'     => [ $three + [ 'base_fee' => '120' ], 110, 110 ],
		'三個溫層都存過、冷藏、那一格 0' => [ $three + [ 'base_fee' => '0', 'temperature' => 'chilled' ], 160, 160 ],
		'只存過冷藏、目前常溫、那一格 0' => [ [ 'base_fee_chilled' => '160', 'base_fee' => '0' ], 100, 100 ],
		'只存過冷藏、目前常溫、120'      => [ [ 'base_fee_chilled' => '160', 'base_fee' => '120' ], 100, 120 ],
		'常溫存成 0（本來就免運費）'     => [ [ 'base_fee_normal' => '0', 'base_fee' => '0' ], 0, 0 ],
	];
	foreach ( $cases as $name => [ $options, $before, $after ] ) {
		$seed( $options );
		$method = $request();
		$first  = [ $charge( $method ), $charge( $method, 500, 7.2 ), $charge( $method, 500, 7.2, '金門縣' ), $shown( $method ) ];
		echo 'ROW ' . json_encode( [ $name, $first ], JSON_UNESCAPED_UNICODE ) . "\n";
		$check( $name . '：實收', (float) $after === $first[0], $first );
		$check( $name . '：超過 5 公斤照舊每公斤加 15 元', $after + 45.0 === $first[1] && $first[1] === $first[2], $first );
		$check( $name . '：後台那一格就是實收', $first[3] === $first[0], $first );
		// 升級前的金額只差在「填過大於 0、沒有生效」的兩種。
		$check( $name . '：升級前後一樣，或照店家填的 120', $before === $after || 120 === $after, [ $before, $after ] );

		$saved         = Store::$settings;
		Store::$writes = [];
		$method        = $request();
		$check( $name . '：第二次請求什麼都不寫、金額相同', [] === Store::$writes && $saved === Store::$settings && $first[0] === $charge( $method ), Store::$writes );
		// 接手過之後，店家填什麼就收什麼。
		foreach ( [ '0' => 0.0, '85' => 85.0 ] as $typed => $expected ) {
			Store::$settings[ KEY . 'base_fee' ] = (string) $typed;
			$method = $request();
			$check( $name . "：之後店家填 $typed 就收 $typed", $expected === $charge( $method ) && $expected === $shown( $method ), [ $charge( $method ), $shown( $method ) ] );
		}
	}

	// 寫不進去、或別的請求先存了：這一次照同一個規則收，不寫記號，下次再接手。
	$seed( [ 'base_fee' => '0' ] );
	Store::$cas = 'failed';
	$method = $request();
	$check( '接手時資料庫寫不進去，仍收現在的 100 元', 100.0 === $charge( $method ), $charge( $method ) );
	$check( '沒寫進去就不算接手過', [ KEY . 'base_fee' => '0' ] === Store::$settings, Store::$settings );
	Store::$cas = '';
	$method = $request();
	$check( '下一次請求接手完成', '100' === ( Store::$settings[ KEY . 'base_fee' ] ?? null ) && 100.0 === $charge( $method ), Store::$settings );
	$seed( [ 'base_fee' => '0' ] );
	Store::$cas = 'raced';
	$request();
	Store::$cas = '';
	$method = $request();
	$check( '接手的同時店家存了 120，留店家的 120', 120.0 === $charge( $method ) && 120.0 === $shown( $method ), Store::$settings );

	// 免運、離島、重量加價。
	$seed( [ 'free_threshold' => '1000', 'island_surcharge' => '80', 'base_fee' => '120' ] );
	$method = $request();
	$check( '滿免運只收離島加價', 80.0 === $charge( $method, 1000, 9, '澎湖縣' ), $charge( $method, 1000, 9, '澎湖縣' ) );
	$check( '滿免運、不是離島就是 0', 0.0 === $charge( $method, 1000, 9, '臺北市' ), $charge( $method, 1000, 9, '臺北市' ) );
	$check( '沒滿免運：基本運費、重量、離島都加', 120.0 + 60.0 + 80.0 === $charge( $method, 999, 9, '連江縣' ), $charge( $method, 999, 9, '連江縣' ) );
	$seed( [ 'weight_surcharge_threshold' => '2.5', 'weight_surcharge_per_kg' => '20' ] );
	$method = $request();
	$check( '重量門檻與每公斤加價照設定，未滿一公斤算一公斤', 120.0 === $charge( $method, 500, 3 ) && 100.0 === $charge( $method, 500, 2.5 ), [ $charge( $method, 500, 3 ), $charge( $method, 500, 2.5 ) ] );

	$fields = ( new Tcat() )->get_settings_fields();
	$check( '欄位清單只留一個基本運費', isset( $fields['base_fee'] ) && ! isset( $fields['base_fee_normal'] ) && ! isset( $fields['base_fee_chilled'] ) && ! isset( $fields['base_fee_frozen'] ), array_keys( $fields ) );
	echo "RESULT PASS=$pass FAIL=$fail\n";
	exit( $fail ? 1 : 0 );
}
