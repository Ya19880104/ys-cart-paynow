# YS CART - PayNow

External PayNow logistics provider for YS CART.

**v1.1.15 | Bundled YS Plugin Hub Client 2.0.7**

## Requirements

- WordPress 6.0+
- PHP 8.2+
- YS CART 3.0.2.1+

## Provider contract

- Shipping method IDs:
  - `ys_ec_paynow_ship_711`
  - `ys_ec_paynow_ship_family`
  - `ys_ec_paynow_ship_hilife`
  - `ys_ec_paynow_ship_tcat`
- Admin page slug: `ys-provider-paynow`
- Store map route: `/wp-json/ys-ecommerce-headless/v1/stores/paynow/map-url`
- Store callback route: `/wp-json/ys-ecommerce/v1/paynow/store-callback`
- Shipping status callback route: `/wp-json/ys-ecommerce/v1/paynow/status-callback` (copy the complete URL from settings)

## Headless use

Use YS CART checkout APIs as usual. If the selected shipping method is a PayNow convenience-store method, request the store-map URL from the route above and send the customer to PayNow store selection.

The map request payload uses the YS CART shipping method ID:

```json
{
  "shipping_id": "ys_ec_paynow_ship_711",
  "return_url": "https://example.com/checkout"
}
```

The callback route receives PayNow store selection data and stores it in the YS CART cart/order context.
The callback route is provider-facing and should not be called by browser UI.

## YS Hub updates

This provider bundles the YS Plugin Hub Client runtime under `vendor/yangsheep/ys-plugin-hub-client`.
YS CART can install the provider from YS Hub, and the provider can then receive updates through YS Hub without adding the PayNow/JKoPay runtime back into YS CART core.
Production defaults to `https://yangsheep.com.tw`; staging may override the Hub URL with `YS_CART_HUB_URL` or the `ys_cart_hub_url` option.

## Included user files

- `docs/headless.md`: headless store-map integration notes
- `sdk/ys-cart-paynow-headless.js`: lightweight storefront helper
- `skills/ys-cart-paynow-headless.md`: storefront integration guidance
- `vendor/yangsheep/ys-plugin-hub-client`: YS Hub install/update runtime

## PayNow configuration

Enter the PayNow member account and API password in the provider settings. Old merchant/hash settings are not used. Copy the two merchant callback URLs from settings; the shipping-status URL contains a private site token and must not be put in logs or public code. The store-map URL returned by the headless API opens a local page that posts the reference form to PayNow.
