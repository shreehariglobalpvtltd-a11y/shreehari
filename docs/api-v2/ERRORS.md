# API v2 error codes

Every failure is `{"ok":false,"error":{"code","msg_ne","msg_en","fields?"},"req_id"}` with the HTTP status below.
`code` is the stable key an app switches on; the messages may change wording. `req_id` is also the `X-Request-Id`
header and is written to `logs/api.log` — quote it when reporting a problem.
Source of truth: `ApiV2::ERRORS` in `includes/apiv2.php` (tests/av1-contract-test.php keeps this table in step).

| code | HTTP | Nepali | English |
|---|---|---|---|
| `API_OFF` | 404 | यो सेवा अहिले बन्द छ। | This API is switched off. |
| `NOT_FOUND` | 404 | भेटिएन। | Not found. |
| `METHOD_NOT_ALLOWED` | 405 | यो तरिका मिलेन। | Method not allowed. |
| `BAD_REQUEST` | 400 | अनुरोध मिलेन। | Bad request. |
| `VALIDATION` | 422 | रातो देखिएका ठाउँ जाँच्नुहोस्। | Please check the highlighted fields. |
| `AUTH_REQUIRED` | 401 | पहिले लगइन गर्नुहोस्। | Please sign in first. |
| `TOKEN_INVALID` | 401 | लगइन पुरानो भयो, फेरि लगइन गर्नुहोस्। | Sign-in token is not valid. Sign in again. |
| `TOKEN_EXPIRED` | 401 | लगइन समय सकियो, नवीकरण गर्नुहोस्। | Access token expired. Refresh it. |
| `REFRESH_REUSED` | 401 | सुरक्षाका लागि यो फोनको लगइन बन्द गरियो। | An old refresh token was reused; this sign-in was ended for safety. |
| `DEVICE_REVOKED` | 401 | यो फोन हटाइएको छ, फेरि लगइन गर्नुहोस्। | This device was removed. Sign in again. |
| `CSRF` | 419 | पृष्ठ पुरानो भयो, रिफ्रेस गर्नुहोस्। | Security token expired. Refresh and try again. |
| `FORBIDDEN` | 403 | यो काम गर्ने अनुमति छैन। | You do not have permission to do that. |
| `PASSWORD_CHANGE_REQUIRED` | 403 | पहिले अस्थायी पासवर्ड बदल्नुहोस्। | Change your temporary password first. |
| `ROLE_NOT_ALLOWED` | 403 | यो भूमिकाले एपबाट लगइन गर्न मिल्दैन। | This role cannot sign in with an app token yet. |
| `ACCOUNT_INACTIVE` | 403 | खाता बन्द छ, कार्यालयसँग सम्पर्क गर्नुहोस्। | This account is not active. Contact the office. |
| `RATE_LIMITED` | 429 | धेरै पटक भयो, केही बेरपछि फेरि गर्नुहोस्। | Too many requests. Try again shortly. |
| `OTP_INVALID` | 422 | कोड मिलेन। | That code is not right. |
| `OTP_EXPIRED` | 422 | कोडको समय सकियो, नयाँ माग्नुहोस्। | That code expired. Ask for a new one. |
| `OTP_UNAVAILABLE` | 503 | अहिले कोड पठाउन सकिएन। | A code cannot be sent right now. |
| `PICK_REQUIRED` | 409 | कुन खाता खोल्ने हो, छान्नुहोस्। | This number has several accounts: pick one. |
| `PIN_INVALID` | 422 | PIN मिलेन। | That PIN is not right. |
| `PIN_LOCKED` | 429 | धेरै गलत PIN, केही बेर पर्खनुहोस्। | Too many wrong PINs. Wait a while. |
| `DEVICE_NOT_TRUSTED` | 403 | यो फोन अझै विश्वसनीय छैन, कोडबाट लगइन गर्नुहोस्। | This device is not trusted yet. Sign in with a code. |
| `SEAT_TAKEN` | 409 | यो सिट अरूले लिइसके। | That seat was just taken. |
| `IDEMPOTENCY_KEY_REQUIRED` | 400 | Idempotency-Key चाहिन्छ। | This request needs an Idempotency-Key header. |
| `IDEMPOTENCY_MISMATCH` | 409 | एउटै key अर्को अनुरोधमा प्रयोग भयो। | This Idempotency-Key was used with a different body. |
| `IDEMPOTENCY_IN_PROGRESS` | 409 | यो अनुरोध चलिरहेको छ। | This request is still being processed. |
| `HANDOFF_INVALID` | 401 | यो लिंक पुरानो वा प्रयोग भइसकेको छ। | This hand-off link is used or expired. |
| `DRIVER_OFF` | 503 | ड्राइभर एप कार्यालयले बन्द गरेको छ। | The driver app is switched off by the office. |
| `CONFLICT` | 409 | यो अहिले मिलेन (अर्को फोन / अवस्था)। | Conflict with the current state. |
| `TOO_LARGE` | 413 | धेरै ठूलो भयो। | That is too large to send. |
| `UNSUPPORTED_ENCODING` | 415 | यो ढाँचा मिलेन। | Send this without gzip. |
| `UNAVAILABLE` | 503 | सेवा अहिले उपलब्ध छैन। | Service unavailable. |
| `INTERNAL` | 500 | हाम्रो तर्फबाट समस्या भयो, फेरि प्रयास गर्नुहोस्। | Something went wrong at our end. Please try again. |
| `BOOKING_RULE` | 409 | बुकिङको नियमले यो मिलेन। | A booking rule refused this. Read the message. |
| `UTR_USED` | 409 | यो UTR पहिले नै प्रयोग भइसकेको छ। | This UTR has already been used. |
| `PAY_NOT_OPEN` | 409 | यो बुकिङमा अहिले भुक्तानी लिन मिल्दैन। | This booking takes no payment now (paid, cancelled or expired). |
| `WRONG_PAY_METHOD` | 409 | यो बुकिङका लागि यो भुक्तानी तरिका होइन। | This way to pay is not for this booking (Nepal = Fonepay QR, India = UPI). |
| `GATEWAY_OFF` | 503 | कार्ड / नेट बैंकिङ अहिले बन्द छ। | Card / net banking is switched off. |
| `TICKET_NOT_READY` | 409 | बुकिङ पक्का भएपछि मात्र टिकट आउँछ। | The ticket is ready once the booking is confirmed. |
| `CANCEL_REFUSED` | 409 | यो अनुरोध अहिले पठाउन मिलेन। | This request cannot be sent now. Read the message. |
| `COD_OTP_REQUIRED` | 409 | बसमा तिर्न पहिले मोबाइल कोड चाहिन्छ। | Pay at boarding needs the mobile code first. |
| `SALE_REFUSED` | 409 | यो टिकट अहिले बेच्न मिलेन। | This ticket cannot be sold right now. (Part 3: `msg_en` carries the desk rule's own bilingual text) |
| `PLAN_CHANGED` | 409 | बस, सिट वा भाडा बदलियो, फेरि हेर्नुहोस्। | The bus, seat or fare shown has changed. Plan again. (Part 3 sell with `expect`) |
| `SEAT_NOT_SELLABLE` | 409 | यो सिट यो यात्रीलाई यो बसमा मिल्दैन। | That seat cannot be sold for this passenger on this bus. (Part 3 chosen seats: women-only, other bus slot, gender lock) |
| `FEATURE_OFF` | 409 | यो सुविधा कार्यालयले बन्द गरेको छ। | The office has switched this feature off. (Part 3: counter_shift_on, offline_queue_on, day close, KYC / deposits not set up) |
| `REQUEST_REFUSED` | 422 | यो अनुरोध अहिले लिन मिलेन। | This request cannot be accepted right now. (Part 3 deposit / payout / KYC / shift rule; `msg_en` = the rule's text) |
| `SCAN_REFUSED` | 409 | यो टिकट अहिले चढाउन मिल्दैन। | This ticket cannot be boarded now. (Part 3 board: `fields` says note / id_checked / cash_collected / outcome) |
| `OFFLINE_PAID_REFUSED` | 422 | भुक्तानी भएको वा अनलाइन तिरेको टिकट अफलाइनबाट लिइँदैन। | A paid or online-payment booking is never taken through offline sync. (Part 3: a per-item `code` inside a 200 `results[]`) |
| `MODULE_OFF` | 404 | यो सेवा अहिले बन्द छ, छिट्टै आउँदैछ। | This service is not open yet. |
| `PARCEL_RATES_MISSING` | 503 | पार्सलको दर अझै राखिएको छैन। | Parcel rates are not set yet. |
| `PARCEL_TERMS_MISSING` | 503 | पार्सलका नियम अझै राखिएका छैनन्, छिट्टै आउँदैछ। | Parcel terms are not published yet. Coming soon. |
| `TERMS_NOT_ACCEPTED` | 422 | नियम पढेर स्वीकार गर्नुहोस्। | Please read and accept the terms. |
| `ORDER_STATUS_INVALID` | 409 | यो अवस्थामा त्यो काम मिल्दैन। | That is not allowed in the order's current status. |
| `PAYMENT_REF_USED` | 409 | यो कारोबार नम्बर पहिले नै प्रयोग भइसकेको छ। | This transaction number was already used. |
| `PAYMENT_METHOD_UNAVAILABLE` | 503 | यो भुक्तानी तरिका अहिले खुला छैन। | This payment method is not set up yet. |
| `ADMIN_2FA_REQUIRED` | 403 | एपको लागि दोस्रो जाँच चाहिन्छ (WhatsApp कोड वा पासकी)। | Office accounts need a second step (WhatsApp code or passkey) for an app token. (sec1) |
| `ASSISTANT_UNAVAILABLE` | 503 | सहायक अहिले जवाफ दिन सक्दैन। | The assistant cannot answer right now. (sec1) |

## Notes for app builders

- `TOKEN_EXPIRED` on a normal call: call `POST /auth/refresh` once, then repeat the call. `TOKEN_EXPIRED` from `/auth/refresh` itself = sign in again.
- `REFRESH_REUSED`, `DEVICE_REVOKED`, `ACCOUNT_INACTIVE` (401): drop both tokens and show the sign-in screen.
- `ROLE_NOT_ALLOWED` from `/auth/refresh` (401, sec1): the account is fine but its role may no longer hold an app token (an office `admin2fa` token after `api_v2_admin_bearer_on` was switched OFF). Drop both tokens; office accounts sign in on the web.
- `RATE_LIMITED` (429) carries `Retry-After` (seconds).
- `IDEMPOTENCY_*`: money / booking POSTs (Part 2) need an `Idempotency-Key` header. Retry with the SAME key and SAME body after a network error: you get the stored answer, never a second booking.
- `/driver/*` failures keep the old driver-app message text in `msg_ne` / `msg_en` (the v1 text, already bilingual) and map the status: 409 `CONFLICT` (trip is with another phone / ended), 503 `DRIVER_OFF`.
- `CSRF` (419): only for cookie sessions (web). Send the page's `SHG_BOOT.csrf` as `X-CSRF-Token` on every write.
- `MODULE_OFF` (Part 5): `modules_on` is on but this module (parcel / tour / truck) is closed in `service_modules` - show "छिट्टै आउँदैछ · coming soon". `PARCEL_RATES_MISSING` / `PARCEL_TERMS_MISSING`: the owner has not filled the parcel rates / customs text yet - same "coming soon" screen, never a made-up price or text.
