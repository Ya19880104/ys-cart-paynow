<?php

namespace YangSheep\YSCartPaynow\Shipping\Paynow;

defined( 'ABSPATH' ) || exit;

/** PayNow 既有 DES-EDE3 通訊格式；固定協定金鑰不是商店 API 密碼。 */
final class YSPaynowProtocol {
	private const PROTOCOL_KEY = '123456789070828783123456';

	public static function encrypt_map_apicode( #[\SensitiveParameter] string $apicode ): string {
		if ( ! function_exists( 'openssl_encrypt' ) ) { return ''; }
		$value = openssl_encrypt( trim( $apicode ), 'DES-EDE3', self::PROTOCOL_KEY, OPENSSL_ZERO_PADDING );
		return is_string( $value ) ? $value : '';
	}

	/** JSON 保留鍵順序／型別，以 NUL 補到 8 bytes 後按既有格式加密。 */
	public static function encrypt_order( #[\SensitiveParameter] array $args ): string {
		if ( ! function_exists( 'openssl_encrypt' ) ) { return ''; }
		$json = wp_json_encode( $args );
		if ( ! is_string( $json ) ) { return ''; }
		if ( strlen( $json ) % 8 ) { $json = str_pad( $json, strlen( $json ) + 8 - strlen( $json ) % 8, "\0" ); }
		$value = openssl_encrypt( $json, 'DES-EDE3', self::PROTOCOL_KEY, OPENSSL_NO_PADDING );
		return is_string( $value ) ? base64_encode( $value ) : '';
	}

	/** 取消的 identifier 是 LogisticNumber；金額字串不自行四捨五入。 */
	public static function pass_code( string $account, string $identifier, string|int|float $amount, #[\SensitiveParameter] string $apicode ): string {
		return strtoupper( hash( 'sha1', $account . $identifier . $amount . $apicode ) );
	}
}
