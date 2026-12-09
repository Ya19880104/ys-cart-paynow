# YS CART - PayNow

External PayNow logistics provider for YS CART.

**v1.1.19 | Bundled YS Plugin Hub Client 2.0.7**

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

在 PayNow 物流設定的「寄件人資料」填寫寄件人電子郵件並儲存。留空時使用核心「商店資訊」的電子郵件；兩者皆未填寫時，建立物流單會提示先填寫，不會送出請求。格式不正確的設定不會覆蓋原值。

收件人電子郵件只用訂單的電子郵件。訂單沒有電子郵件時，收件人電子郵件送空白，不會改用商店或寄件人的電子郵件。

寄件人電子郵件未填、PayNow 帳號或 API 密碼未填、訂單資料不完整這類送出前就能確定的問題，會在送出前擋下並記為未送出。補好資料後可以直接再按「建立物流單」。

PayNow 拒絕建立物流單時，畫面與訂單紀錄會顯示去除機密與控制字元後的失敗原因，最多 100 字。以下條件都符合時，這次建單記為失敗，排除原因後可以再按「建立物流單」：

- 回覆是失敗（F），而且有失敗原因。
- 沒有物流單號、貨運編號（paymentno）、驗證碼（validationno）或 ShipmentNo。
- 回覆帶的訂單編號和送出的相同（沒帶也可以）。
- 原因沒有提到重複或已存在。

其他沒有確認成功的情況記為結果未知，要先到 PayNow 後台核對。回覆是失敗（F）但不符合上面條件時，畫面與訂單紀錄會提示先到 PayNow 後台核對。

PayNow 回傳顧客已取貨或宅配已送達（物流代碼 8000、8500、500）時，處理中、待出貨、出貨中或已出貨的訂單會自動改為「訂單完成」，並寫一筆訂單紀錄；貨到付款訂單沒有付款時間時，一併記錄收到回傳的時間。其他狀態的訂單不變更，只寫訂單紀錄。

Enter the PayNow member account and API password in the provider settings. Old merchant/hash settings are not used. Copy the two merchant callback URLs from settings; the shipping-status URL contains a private site token and must not be put in logs or public code. The store-map URL returned by the headless API opens a local page that posts the reference form to PayNow.
