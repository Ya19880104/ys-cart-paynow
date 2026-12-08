<?php

namespace YangSheep\YSCartPaynow\Shipping\Paynow;

defined( 'ABSPATH' ) || exit;

use YangSheep\Ecommerce\Utils\YSLogger;

/** PayNow 既有 DES-EDE3 通訊格式；固定協定金鑰不是商店 API 密碼。 */
final class YSPaynowProtocol {
	private const PROTOCOL_KEY = '123456789070828783123456';

	/**
	 * 選店地圖的 apicode：TripleDES ECB + PaddingMode.Zeros。
	 * OPENSSL_ZERO_PADDING 在 PHP 是「不補位」，所以長度不是 8 的倍數時先自行補 NUL；剛好是 8 的倍數不多補區塊。
	 */
	public static function encrypt_map_apicode( #[\SensitiveParameter] string $apicode ): string {
		if ( ! function_exists( 'openssl_encrypt' ) ) {
			self::log_map_failure( 'openssl_unavailable' );
			return '';
		}
		$plain = trim( $apicode );
		if ( '' === $plain ) { return ''; }
		if ( strlen( $plain ) % 8 ) { $plain = str_pad( $plain, strlen( $plain ) + 8 - strlen( $plain ) % 8, "\0" ); }
		$value = openssl_encrypt( $plain, 'DES-EDE3', self::PROTOCOL_KEY, OPENSSL_ZERO_PADDING );
		if ( is_string( $value ) && '' !== $value ) { return $value; }
		self::log_map_failure( 'openssl_encrypt_failed' );
		return '';
	}

	/** 只記錄原因與 OpenSSL 錯誤字串，不記錄 API 密碼、長度或密文。 */
	private static function log_map_failure( string $reason ): void {
		$errors = [];
		while ( count( $errors ) < 5 && function_exists( 'openssl_error_string' ) ) {
			$message = openssl_error_string();
			if ( ! is_string( $message ) ) { break; }
			$errors[] = $message;
		}
		if ( class_exists( YSLogger::class ) ) {
			YSLogger::error( 'paynow_store', 'PayNow 選店地圖的 API 密碼加密失敗。', [ 'reason' => $reason, 'openssl_errors' => $errors ] );
		}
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
