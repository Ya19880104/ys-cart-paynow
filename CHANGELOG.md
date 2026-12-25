# Changelog

## [1.1.25] - 2026-12-26

### 升級前請注意

- 以前在 YS CART「物流設置」填過黑貓宅配的運費，那一格沒有作用，結帳一直照溫層收：常溫 100 元、冷藏 150 元、冷凍 180 元。更新後會照你填的金額收。更新後請到「物流設置」看一次黑貓那一格，不是你要的金額就改掉。
- 更新前就開著的「物流設置」頁，請先重新整理再儲存。舊的那一頁黑貓運費多半顯示 0，直接儲存會變成不收基本運費。

### 黑貓宅配運費

- 「物流設置」填的基本運費，就是結帳收的基本運費。免運門檻照舊。
- 更新時會整理一次那一格：存成 0 或空白的，改成現在實際在收的金額，收費不變；以前另外存過溫層運費的，以那個金額為準。整理過之後，填 0 就是不收基本運費。
- PayNow 物流設定新增一格「預設溫層」：常溫、冷藏、冷凍，沒有改過的是常溫。建立黑貓物流單時用這個溫層。「物流設置」還沒有存過黑貓宅配的運費時，換溫層後基本運費會跟著變；存過的不會變。

### 貨態通知

- 物流進度沒有變的通知，訂單還停在「等待出貨」時也會改成「運送中」（YS CART 3.0.6 以上），例如更新前就已經在配送中的訂單。這樣補改的不寄「已出貨」信。以前要等物流進度再往前一步才會改。
- YS CART 接著處理時出錯，已經記下的物流進度與物流單會留著，外掛回覆 PayNow 沒有處理完成；PayNow 再送同一則通知時接著做，「已出貨」信與完成訂單不會重做。
- 配送中、到店這類還沒取貨的通知，系統日誌不再寫「PayNow 取貨通知對不上這張訂單的貨態收據，沒有自動完成訂單。」。取貨通知真的對不上時照舊寫。

### 更換取貨門市

- 在訂單頁更換取貨門市時，選好的門市只會交回原本那一張訂單。選門市的時候，原本那一頁已經換成別張訂單的，不會存到別張訂單上。
- 沒有選到門市就回來時，視窗寫「門市沒有改成功，請回訂單頁再選一次。」，不再出現一段錯誤代碼。
- YS CART 3.0.7 以上，訂單頁收下門市之後，視窗才寫選擇完成並關閉。
- 顧客在結帳頁選門市和以前一樣。

## [1.1.24] - 2026-12-16

### 從 1.1.19 升級前先看

- 升級後「免運門檻」開始生效。7-ELEVEN、全家、萊爾富、黑貓四種方式都一樣，訂單小計達到物流設定填的免運門檻，就不收運費；1.1.19 達到門檻仍照收。升級前先看物流設定的免運門檻是不是你要的金額，0 表示不啟用。
- 在 YS CART 裡作廢 PayNow 物流單，需要 YS CART 核心 3.0.5 以上。請先更新核心，再更新這個外掛。核心版本較舊時，外掛不會送出作廢，請到 PayNow 後台作廢物流單；建立、查詢、列印與貨態通知照常。
- PayNow 物流單的「重新取單」與「重選超商」需要 YS CART 核心 3.0.5 以上。核心還在 3.0.2.1.6 時，這兩項會被擋下，請先更新核心。
- 下面 1.1.20 到 1.1.22 各段的改動會一起生效。其中作廢物流單、重新取單、重選超商與取消訂單連動以這一段為準：作廢物流單、重新取單與重選超商需要核心 3.0.5；取消訂單不會自動作廢 PayNow 物流單，7-ELEVEN、萊爾富物流單要作廢請在物流資訊卡按「作廢物流單」，全家、黑貓請到 PayNow 後台作廢。

### 修正

- 訂單沒有顧客電子郵件時，建立物流單會在送出前擋下，提示「這張訂單沒有收件人 Email，PayNow 要求必填。請在訂單補上顧客 Email，再建立物流單」。1.1.19 會把空白的電子郵件送給 PayNow。
- 商店開放訪客不填電子信箱時，顧客選擇 PayNow 物流，結帳仍要填收件人 Email（YS CART 核心 3.0.5 以上）。
- 作廢 7-ELEVEN、萊爾富物流單時，改用商家訂單編號與建單時的金額計算驗證碼，和 PayNow 文件一致。PayNow 回覆取消成功，才標示為已作廢。
- 全家、黑貓物流單不能在 YS CART 作廢，畫面會寫明請到 PayNow 後台作廢。
- 查詢物流狀態時，PayNow 回覆沒有帶 Status，但物流單號相符而且有貨態代碼，就視為查詢成功；有帶 Status 時只認 0。建立物流單的判斷不變，PayNow 要回覆 Status=S 並帶物流單號才算成功。
- PayNow 的貨態通知沒有帶物流單號時，改用訂單編號加貨運編號（paymentno）核對，只對到一張物流單才更新訂單。1.1.19 會拒收這種通知，訂單的物流狀態不會更新。取貨與配達通知也適用，會照樣自動完成訂單，重送不會重複處理。
- 訂單有多張物流單時，目前的物流單改以建立時間最新、沒有取消的那一張為準。編號較大的舊物流單或已取消的物流單，不會擋住目前物流單的通知。
- 貨態通知的網址驗證失敗時，記錄會寫出原因，例如沒有帶 token 或 token 不符；通知欄位不完整另外記錄。
- 7-ELEVEN、全家、萊爾富沒有存過基本運費時，物流設定會顯示實際收取的 60 元，不再顯示 0 元（YS CART 核心 3.0.2 以上）。收費不變，已經存過的金額照舊，包括 0 元。
- 貨態回傳網址沒有產生、門市沒有存到、取貨後自動完成訂單沒有成功時，提示與記錄改寫成發生什麼事和下一步。

## [1.1.22] - 2026-12-11

### 修正

- 查詢附帶的物流單識別必須符合本次請求；明確 Status=1 回報帶有單號綁定的無效結果，供核心保存與更新物流卡片。不以回覆殘留的等待寄件文字蓋掉無效結果。
- 已驗證取貨通知的持久收據，在核心後續正常查詢更新標籤資料後仍可安全續辦訂單完成；保留當前物流單、貨態與收據完整比對。
- 接上核心提供的驗證失敗限流。合法貨態通知與有效選店流程不消耗錯誤驗證額度，舊核心保持相容。
- 搭配核心 3.0.2.1.6 以上使用無效狀態更新、未交寄重新取單、手動取消物流與取消訂單連動功能（3.0.2.1.5 沒有單獨公開發布，這些核心功能隨 3.0.2.1.6 提供）。作廢物流單、未交寄重新取單與取消訂單連動，以 1.1.24 段為準。

## [1.1.21] - 2026-12-11

### 修正

- 物流免運門檻讀取核心傳入的 `line_total` 整列金額，保留單價乘數量的相容輸入。修正結帳及物流卡片達門檻仍收費；核心折扣免運與物流門檻各自生效，同時成立不重加運費。
- 建單必須收到 `Status=S` 與物流單號才視為建立成功。查詢依文件使用 `Status=0`、相符物流單號及貨態碼；`Status=1` 回報無效訂單，不當作已取消。
- 取消回覆的 JSON 字串與純文字使用相同的完整成功字句判斷，含糊回覆維持結果未明。
- 查詢先到已取貨、之後收到同貨態通知時，從已提交的通知收據核對最新物流單與投影，再續辦完成訂單；重送不重複處理，正常通知沿用原有事件時序。
- 設定頁依核心元件能力宣告新版後台路由，表格使用核心 body/row 元件；保留原有受權限與 nonce 保護的儲存流程及舊核心外觀。

## [1.1.20] - 2026-12-10

### 修正

- PayNow 回覆失敗（F）、有失敗原因，而且物流單號、貨運編號、驗證碼、ShipmentNo 都沒有值時，一律記為建立失敗，畫面顯示「PayNow 回覆：{原因}」。不再要求回覆帶的訂單編號和送出的相同。原因或回傳訊息提到重複或已存在時仍記為結果未知，這項判斷看 PayNow 回覆的全文，不受記錄的 200 字上限與遮罩影響。判斷前先還原 %XX、HTML 實體與 \uXXXX，和畫面顯示的文字相同；原文或還原後的文字提到重複都算。原因還原後只剩空白（例如 %20、&nbsp;）時算沒有原因，記為結果未知。
- 結果未知時，畫面與訂單紀錄只寫 PayNow 回了什麼，例如「PayNow 回覆：會員額度不足（回覆帶有貨運編號 P0001）」「PayNow 回覆狀態 S，但沒有物流單號。」「PayNow 回覆的內容不是預期的格式：…」。不再寫「請到 PayNow 後台核對」。
- 連線沒有拿到回覆時寫「PayNow 沒有回應（原因）」，例如連線逾時、無法連線。PayNow 回覆的 HTTP 狀態不是 200 時寫狀態碼，例如「PayNow 回覆 HTTP 503」。不再寫「PayNow 連線未完成，請核對物流單狀態後再操作。」
- 查詢、取消物流單沒有成功時，訊息改寫 PayNow 回了什麼，例如「PayNow 回覆：查無此物流單」「PayNow 回覆失敗，沒有提供原因。」「PayNow 回覆 HTTP 503」「PayNow 沒有回應（連線逾時）」「沒有送出（找不到對應的 PayNow 物流單或金額）。」。不再寫「PayNow 未確認物流查詢結果。」「尚未確認物流單取消，請核對後再操作。」。查詢、取消成功與否的判斷不變。取消物流單時，PayNow 回覆內容裡這張訂單的收件人姓名、電話、地址會遮掉，畫面與記錄都一樣。
- 整理建單記錄時出錯，不影響建單結果：成功照樣成功，建立失敗與結果未知的判斷不變。這時畫面只寫固定的說明，例如「PayNow 回覆失敗（狀態 F），外掛整理回覆內容時出錯，沒有記下原因。」，記錄只留結果、訊息、訂單 ID 與送出的訂單編號。
- PayNow API 連線等候時間由 45 秒改為 30 秒。列印的等候時間原本就是 30 秒，不變。
- PayNow 送來已取消的物流單，或已被新物流單取代的舊物流單的貨態時，只寫記錄，不改訂單，也不改目前的物流單，並回覆 PayNow 已收到。
- 核心記為建立失敗、沒有物流單的建單（例如店家按「重新建立物流單」放掉的那次），PayNow 之後用那個訂單編號送來的貨態也只寫記錄，不改訂單、不改新的物流單、不寫訂單紀錄，並回覆 PayNow 已收到。還沒裁決的結果未知建單不算，照舊回覆錯誤。讀不到核心的建單紀錄時回覆 HTTP 503，不回覆已收到。其他找不到對應物流單的貨態也會寫記錄，回覆不變。
- PayNow 物流設定頁的提示改用一般灰色說明文字，不再用黃色警告框，文字內容不變。包括缺少會員帳號或 API 密碼、供應商未啟用、貨態回傳密鑰尚未就緒，以及黑貓包裹重量或寄件人電子郵件這次沒有變更。「設定已儲存。」不變。

### 新增

- 每次呼叫 PayNow 建立物流單都寫一筆記錄（頻道 paynow_shipping），成功也寫。記錄帶 HTTP 狀態碼、Content-Type、送出的訂單編號，以及 PayNow 回覆的狀態、錯誤訊息、各種編號等欄位的值。查詢與取消物流單也各寫一筆結果。不記 API 密碼、完整會員帳號、加密內容、PassCode 或收件人、寄件人資料。
- YS CART 核心提供 ys_ec_shipment_failure_reason 時，PayNow 訂單的建單失敗原因改用記錄寫出 PayNow 實際的回覆。1.1.15 到 1.1.19 寫下的記錄也讀得到。沒有記錄的舊建單，原因寫「PayNow 已收到建單請求並回覆，但當時的外掛版本沒有記下回覆內容。」或「PayNow 沒有回應，或回覆的 HTTP 狀態不是 200（當時的外掛版本沒有記下是哪一種）」。核心沒有這個 filter 時不影響。
- 升級前已記為結果未知的建單不會自動改變。已存的訂單編號、物流單號不改寫。

## [1.1.19] - 2026-12-09

### 修正

- 訂單沒有電子郵件時，送給 PayNow 的收件人電子郵件改為空白，不再帶商店的電子郵件。有電子郵件的訂單照舊帶訂單的電子郵件。寄件人電子郵件的規則不變。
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
