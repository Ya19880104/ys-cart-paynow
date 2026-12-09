# Changelog

## [1.1.19] - 2026-12-09

### 修正

- 訂單沒有電子郵件時，送給 PayNow 的收件人電子郵件改為空白，不再帶商店的電子郵件。PayNow 會依收件人電子郵件寄通知信，所以這類訂單不會再有人收到 PayNow 的信。有電子郵件的訂單照舊帶訂單的電子郵件。寄件人電子郵件的規則不變。
- 送出前就能確定送不出去的情況，改在送出前擋下，不再記為結果未知而鎖住訂單。例如寄件人電子郵件未填、PayNow 帳號或 API 密碼未填、訂單資料不完整、商品描述無法轉換、請求無法加密。補好資料後可以直接再按「建立物流單」。
- PayNow 回覆失敗（F）但帶有貨運編號（paymentno）、驗證碼（validationno）或 ShipmentNo 時，比照帶物流單號的情況，記為結果未知，要先到 PayNow 後台核對。
- PayNow 回覆失敗（F）的原因或回傳訊息提到重複或已存在（例如訂單編號重複）時，記為結果未知。
- PayNow 回覆失敗但記為結果未知時，訂單紀錄會加上「請到 PayNow 後台核對」。
- 建立物流單沒有確認成功時寫的記錄，多記 LogisticNumber、paymentno、validationno、ShipmentNo 各自有沒有值，不記值本身。
- 升級前已記為結果未知的建單不會自動改變。

## [1.1.18] - 2026-12-09

### 修正

- PayNow 明確回覆建立失敗時（例如「會員額度不足」），這次建單改記為失敗，不再記為結果未知；排除原因後可以直接再按「建立物流單」。
- 記為失敗要同時符合：PayNow 正常回覆（HTTP 200、JSON 格式）、狀態是失敗（F）、有失敗原因、沒有物流單號；回覆帶訂單編號時，必須和這次送出的編號相同。
- 其他沒有確認成功的情況仍記為結果未知，例如連線錯誤、回覆格式不對、回覆帶有物流單號、沒有失敗原因或訂單編號不符。這時畫面會提示先到 PayNow 後台核對。
- 升級前已記為結果未知的建單不會自動改變。
- 建立失敗的訊息不再重複「建立失敗：」，例如畫面顯示「建立失敗：PayNow 回覆：會員額度不足」。
- PayNow 回覆建立成功時，會核對回覆帶回的訂單編號。先前只核對其中一種欄位寫法，PayNow 實際回覆用的寫法沒有核對到。編號和這次送出的不同時，不記為成功，改記為結果未知，畫面顯示「物流回覆的訂單編號不符。」
- PayNow 回傳取貨或配達時，訂單若已是「訂單完成」，訂單紀錄只寫訂單已是訂單完成，不再寫「所以不變更訂單狀態」。
- 訂單紀錄裡較舊的「已付款」狀態改顯示中文名稱，不再顯示英文代碼。

## [1.1.17] - 2026-12-09

### 新增

- PayNow 回傳顧客已取貨或宅配已送達（物流代碼 8000、8500、500）後，處理中、待出貨、出貨中或已出貨的訂單會自動改為「訂單完成」，並寫一筆訂單紀錄。
- 自動完成前會核對這筆回傳的紀錄、訂單的物流歷程和目前有效的 PayNow 物流單。已作廢或已更換的物流單、其他訂單或其他物流商的通知，不會改動訂單。
- 貨到付款訂單沒有付款時間時，一併記錄收到這筆回傳的時間。預付訂單的付款時間不變；預付訂單沒有付款時間時不自動完成，只寫訂單紀錄。
- 訂單已是訂單完成、已取消、已退款、付款失敗、在垃圾桶或其他狀態時，不變更狀態，只寫訂單紀錄說明原因。
- 同一筆回傳重送時只處理一次。改狀態前會比對訂單目前的狀態；狀態剛被其他操作改過時，依新狀態重新判斷，不覆寫。
- 自動完成沒有成功時只記錄警告，已寫入的物流狀態不受影響，可在訂單頁手動改狀態。PayNow 物流停用時不處理。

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

- Send the core store email setting (`shop_email`) as `Receiver_Email` when the order has no email. The value stays empty only when neither is set. (Removed in 1.1.19: an order without an email now sends an empty `Receiver_Email`.)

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
