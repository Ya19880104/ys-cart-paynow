# Changelog

## [1.1.16] - 2026-12-09

### 修正

- PayNow 物流設定新增「寄件人電子郵件」，儲存時會清理輸入並檢查格式；格式錯誤時保留原值並提示。
- 建立物流單優先使用設定的寄件人電子郵件，未填時使用商店資訊的電子郵件；兩者皆未填寫時，提示先填寫並停止送出。
- PayNow 回覆建立失敗時，畫面會顯示失敗原因，並新增一筆訂單紀錄。原因會先去除機密、個資及控制字元，再保留最多 100 字。

## [1.1.15] - 2026-12-09

### Added

- Write one error log entry (channel `paynow_shipping`) when a shipment creation request was sent but PayNow did not confirm it: non-200 HTTP status, transport error, non-JSON response, Status F, missing LogisticNumber or a mismatched OrderNo. The entry records the reason, HTTP status, Content-Type, body length, and the response Status, error code and messages; a non-JSON response records only its first 200 characters after redaction. The API code, request ciphertext, PassCode and recipient and sender details are not logged, and the member account keeps only its last 2 characters. The creation result is unchanged and the request is not resent.
- Redaction in that entry first decodes JSON `\uXXXX` escapes and uses the decoded text when the whole response is a JSON string. It also masks request-ciphertext fragments of 8 or more characters and addresses echoed without their postal code. A request that is not sent no longer reuses the previous response in the entry.

### Fixed

- Send the core store email setting (`shop_email`) as `Receiver_Email` when the order has no email. The value stays empty only when neither is set.

## [1.1.14] - 2026-12-08

### Fixed

- Pad the store-map API code with NUL bytes to a multiple of 8 before Triple DES encryption, so a code whose length is not a multiple of 8 no longer fails to open the store map; an encryption failure is logged without the code.

## [1.1.13] - 2026-12-07

### Fixed

- Correct PayNow logistics credentials, production/test hosts, store-map POST, Triple DES encryption, PassCode, shipment creation, cancellation, inquiry and label printing to match the existing shipping integration.
- Receive shipping-status callbacks with a persistent site token, shipment binding, status CAS and durable replay protection. Keep callback routes available while logistics methods are disabled without changing orders.
- Show the two merchant callback URLs separately from headless API documentation, with accessible copy controls, credential notices and central admin form components.
- Preserve the store-selection return context and serve callback HTML and provider acknowledgements with their required content types.
- Send TotalAmount as a string in the shipment request, PassCode and request log, so an integer order total produces the same request as the existing shipping integration.
- Accept shipping-status callbacks with any content type (the body-size limit still applies) and read form fields first, then a JSON or form-encoded raw body. Accept multipart/form-data on the store-selection return.
- Return `data.ShipStatus` from the manual shipment status inquiry so the order shipping status can advance.
- Send the TCAT parcel weight from a new default parcel weight setting on the PayNow settings page (blank uses 5 kg, up to 20 kg) instead of product weights, matching the existing shipping integration.
- Move the settings save button to the page header, bound to the settings form, and move the shipping settings link into the header actions.
- Read the provider status card from the core provider lifecycle class in its correct namespace.

## [1.1.12] - 2026-09-13

### Changed

- Upgrade the bundled YS Plugin Hub Client to 2.0.7 and replace its legacy
  Ajax admin controller with capability-checked REST routes.
- Raise the supported PHP minimum to 8.2 to match the bundled runtime.

## [1.1.11] - 2026-07-28

### Fixed

- Stop the bundled YS Hub Client library from registering an invalid
  WooCommerce HPOS declaration from its vendor path.
