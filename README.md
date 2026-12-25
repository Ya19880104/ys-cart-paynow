# YS CART - PayNow

External PayNow logistics provider for YS CART.

**v1.1.25 | Bundled YS Plugin Hub Client 2.0.7**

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

黑貓宅配的基本運費在 YS CART 的「物流設置」填，預設溫層在 PayNow 物流設定選。

在 PayNow 物流設定的「寄件人資料」填寫寄件人電子郵件並儲存。留空時使用核心「商店資訊」的電子郵件；兩者皆未填寫時，建立物流單會提示先填寫，不會送出請求。格式不正確的設定不會覆蓋原值。

收件人電子郵件只用訂單的電子郵件，不會改用商店或寄件人的電子郵件。訂單沒有電子郵件時，建立物流單會在送出前擋下，畫面顯示「這張訂單沒有收件人 Email，PayNow 要求必填。請在訂單補上顧客 Email，再建立物流單」。

寄件人電子郵件未填、PayNow 帳號或 API 密碼未填、訂單資料不完整這類送出前就能確定的問題，會在送出前擋下並記為未送出。補好資料後可以直接按「重新建立物流單」。

PayNow 拒絕建立物流單時，畫面與訂單紀錄會顯示去除機密與控制字元後的失敗原因，最多 100 字，例如「PayNow 回覆：會員額度不足」。以下條件都符合時，這次建單記為失敗，排除原因後可以按「重新建立物流單」：

- 回覆是失敗（F），而且有失敗原因。原因先還原 %XX、HTML 實體與 \uXXXX，還原後只剩空白（例如 %20、&nbsp;）算沒有原因。
- 物流單號、貨運編號（paymentno）、驗證碼（validationno）、ShipmentNo 都沒有值。
- 原因與回傳訊息都沒有提到重複或已存在（看 PayNow 回覆的全文，原文與還原後的文字都看）。

其他沒有確認成功的情況記為結果未知，畫面只寫 PayNow 回了什麼，例如「PayNow 回覆：會員額度不足（回覆帶有貨運編號 P0001）」「PayNow 回覆狀態 S，但沒有物流單號。」「PayNow 回覆 HTTP 503」「PayNow 沒有回應（連線逾時）」。連線沒有拿到回覆時才寫「沒有回應」。

查詢、取消物流單沒有成功時也一樣只寫 PayNow 回了什麼，例如「PayNow 回覆：查無此物流單」「PayNow 回覆 HTTP 503」「PayNow 沒有回應（連線逾時）」。取消時，回覆內容裡這張訂單的收件人姓名、電話、地址會遮掉。

每次呼叫 PayNow 建立、查詢、取消物流單，都會在核心記錄（頻道 `paynow_shipping`）寫一筆結果，帶訂單編號、送出的訂單編號、HTTP 狀態碼、Content-Type 和 PayNow 回覆的欄位與值。不記 API 密碼、完整會員帳號、加密內容、PassCode 或收件人、寄件人資料。PayNow API 連線等候時間是 30 秒。

YS CART 核心提供 `ys_ec_shipment_failure_reason` 時，訂單頁的建單失敗原因會改用這份記錄寫出 PayNow 實際的回覆。舊版外掛沒有留下回覆內容的建單，原因寫「當時的外掛版本沒有記下回覆內容」。

物流單重新建立後，原本那張物流單就放掉了。PayNow 再送來舊物流單或已取消物流單的貨態，只寫記錄，不改訂單，也不改新的物流單。核心記為建立失敗、沒有物流單的建單（例如店家按「重新建立物流單」放掉的那次），PayNow 之後用那個訂單編號送來的貨態也一樣只寫記錄，並回覆 PayNow 已收到。還沒裁決的結果未知建單不算。

PayNow 回傳顧客已取貨或宅配已送達（物流代碼 8000、8500、500）時，處理中、待出貨、出貨中或已出貨的訂單會自動改為「訂單完成」，並寫一筆訂單紀錄；貨到付款訂單沒有付款時間時，一併記錄收到回傳的時間。其他狀態的訂單不變更，只寫訂單紀錄。

Enter the PayNow member account and API password in the provider settings. Old merchant/hash settings are not used. Copy the two merchant callback URLs from settings; the shipping-status URL contains a private site token and must not be put in logs or public code. The store-map URL returned by the headless API opens a local page that posts the reference form to PayNow.
