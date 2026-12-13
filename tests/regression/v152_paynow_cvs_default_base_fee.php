<?php
/**
 * 超商三種方式的 default_base_fee()：只給核心物流設定頁顯示用，實際收費不變。
 *
 * 載入外掛真實的物流方式類別；只有核心的設定讀取是替身（沒存過就回呼叫端給的預設值，與核心相同）。
 * 用法：php v152_paynow_cvs_default_base_fee.php [外掛根目錄]
 * 最後一行 MATRIX 是每一格 calculate_cost() 的結果；換成舊版外掛的根目錄再跑一次，兩行必須逐字相同。
 */
declare(strict_types=1);

namespace YangSheep\Ecommerce {
	final class YSEcommerce {
		public static array $settings = [];
		public static array $writes = [];
		public static function get_instance(): self { return new self(); }
		public function get_setting( string $key, $default = null ) { return array_key_exists( $key, self::$settings ) ? self::$settings[ $key ] : $default; }
		public function update_setting( string $key, $value ): void { self::$writes[] = [ $key, $value ]; }
	}
}
namespace YangSheep\Ecommerce\Shipping {
	interface YSShippingInterface {}
}
namespace {
	use YangSheep\Ecommerce\YSEcommerce;

	define( 'ABSPATH', __DIR__ . '/' );
	$root = isset( $argv[1] ) ? rtrim( $argv[1], '/\\' ) : dirname( __DIR__, 2 );
	foreach ( [ 'YSPaynowShipping', 'YSPaynowShipping711', 'YSPaynowShippingFamily', 'YSPaynowShippingHilife', 'YSPaynowShippingTcat' ] as $class ) {
		require $root . '/src/Shipping/Paynow/' . $class . '.php';
	}
	$pass = 0;
	$fail = 0;
	$check = static function ( string $name, bool $ok, $actual = null ) use ( &$pass, &$fail ): void {
		$ok ? ++$pass : ++$fail;
		echo ( $ok ? 'PASS ' : 'FAIL ' ) . $name . ( $ok ? '' : ' ' . json_encode( $actual ) ) . "\n";
	};
	$prefix  = '\\YangSheep\\YSCartPaynow\\Shipping\\Paynow\\YSPaynowShipping';
	$methods = [];
	foreach ( [ '711', 'Family', 'Hilife', 'Tcat' ] as $suffix ) {
		$class = $prefix . $suffix;
		$methods[ $suffix ] = new $class();
	}
	// 基本運費欄的存檔狀態 => 超商未達免運門檻時的實收（1.1.19 起就是這個結果）。
	$stored = [ 'missing' => [ null, 60.0 ], 'zero' => [ '0', 0.0 ], 'other' => [ '85', 85.0 ], 'blank' => [ '', 0.0 ] ];
	$matrix = [];
	foreach ( $methods as $suffix => $method ) {
		$id = $method->get_id();
		foreach ( $stored as $state => [ $value, $expected ] ) {
			YSEcommerce::$settings = [ 'shipping_' . $id . '_free_threshold' => '1000' ];
			if ( null !== $value ) { YSEcommerce::$settings[ 'shipping_' . $id . '_base_fee' ] = $value; }
			$under = $method->calculate_cost( [ [ 'line_total' => 999 ] ] );
			$over  = $method->calculate_cost( [ [ 'line_total' => 1000 ] ] );
			$matrix[ $suffix ][ $state ] = [ $under, $over ];
			if ( 'Tcat' === $suffix ) {
				// 黑貓照舊只看溫層運費，基本運費欄存了什麼都不影響。
				$expected = 100.0;
			}
			$check( $suffix . ' base fee ' . $state . ' keeps the charged amount', $expected === $under && 0.0 === $over, [ $under, $over ] );
		}
		YSEcommerce::$settings = [];
		$charged = $method->calculate_cost( [ [ 'line_total' => 500 ] ] );
		if ( 'Tcat' !== $suffix ) {
			$check( $suffix . ' exposes the unsaved default fee to the core settings page', method_exists( $method, 'default_base_fee' ) && 60.0 === $method->default_base_fee() );
		}
		// 核心只在沒存過時顯示 default_base_fee()，所以有這個方法就必須等於沒存過時的實收，畫面和收費才會一致。
		$check( $suffix . ' displayed default never differs from the charged default', ! method_exists( $method, 'default_base_fee' ) || $charged === $method->default_base_fee(), $charged );
	}
	$check( 'no setting is written', [] === YSEcommerce::$writes, YSEcommerce::$writes );
	echo 'MATRIX ' . json_encode( $matrix, JSON_PRESERVE_ZERO_FRACTION ) . "\n";
	echo "v152 paynow cvs default base fee PASS=$pass FAIL=$fail\n";
	exit( $fail ? 1 : 0 );
}
