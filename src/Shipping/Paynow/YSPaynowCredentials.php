<?php
namespace YangSheep\YSCartPaynow\Shipping\Paynow;
use YangSheep\Ecommerce\YSEcommerce;
use YangSheep\Ecommerce\Utils\YSCrypto;
defined('ABSPATH') || exit;
/** Shared credentials; API secrets are never included in diagnostics. */
final class YSPaynowCredentials {
 private const TOKEN_OPTION = 'ys_cart_paynow_status_token';
 public static function user_account(): string { return trim(self::setting('shipping_paynow_user_account')); }
 public static function apicode(): string {
  $stored=self::setting('shipping_paynow_apicode');
  if(''===$stored)return '';
  try { return trim((string)YSCrypto::decrypt_from_storage($stored)); } catch(\Throwable $e) { return ''; }
 }
 public static function testmode(): bool { return '1'===self::setting('shipping_paynow_testmode'); }
 public static function ready(): bool { return ''!==self::user_account() && ''!==self::apicode() && function_exists('openssl_encrypt'); }
 public static function base_url(): string { return self::testmode()?'https://testlogistic.paynow.com.tw':'https://logistic.paynow.com.tw'; }
 public static function status_token(): string { $value=get_option(self::TOKEN_OPTION,'');return is_string($value)&&preg_match('/^[A-Za-z0-9]{32,128}$/D',$value)?$value:''; }
 public static function ensure_status_token(): string {
  $value=self::status_token();if(''!==$value)return $value;
  // add_option is atomic on option_name: concurrent requests keep the winner.
  // Never overwrite an existing malformed value or generate a request-only token.
  if(false!==get_option(self::TOKEN_OPTION,false))return '';
  $candidate=wp_generate_password(64,false,false);
  if(!is_string($candidate)||!preg_match('/^[A-Za-z0-9]{64}$/D',$candidate))return '';
  add_option(self::TOKEN_OPTION,$candidate,'',false);
  return self::status_token();
 }
 private static function setting(string $key): string { return class_exists(YSEcommerce::class)?(string)YSEcommerce::get_instance()->get_setting($key,''):''; }
}
