# API v1: current state (audit, 2 Dec 2026)

Read-only audit of every `api/*.php` file, taken on branch `a-p1-20261202` from base **release-20261202-cc2b `30db2883`**. Nothing in `api/` was changed by the audit. This page is the "before" picture that `/api/v2` (see `openapi.yaml`, `ERRORS.md`, `ROLES.md`) wraps.

## 1. Summary

| | |
|---|---|
| Date | 2 Dec 2026 |
| Base | release-20261202-cc2b `30db2883` |
| Endpoint files (`api/*.php`) | **112** |
| Verdict `wrap` (v2 should call the same classes) | **43** |
| Verdict `keep` (stays v1, not a v2 route) | **61** |
| Verdict `retire-later` (no caller / stub / superseded) | **8** |
| Tables defined in `database/` | 74 (all used); about 150 more used with no CREATE in this branch |
| Settings switches read in code | 394 keys (38 on `admin/easy-settings.php`) |

Verdict meaning: **wrap** = a v2 route should call the same v1 classes; **keep** = stays as a v1 file (webhook, page helper, beacon, include) and is not a v2 route; **retire-later** = no live caller found, a stub, or superseded. Nothing is removed by this document.

## 2. Endpoint table

Cells are shortened (an ellipsis marks a cut). "RL" = `Security::rateLimit` / `requireRateLimit` bucket, hits/window seconds.

| file | methods / actions | auth | CSRF | rate bucket | switch | in -> out | verdict | why |
|---|---|---|---|---|---|---|---|---|
| `api/_init.php` | n/a (include) | n/a | n/a | none | none | Bootstrap only: define SHG_APP, includes/bootstrap.php + fare/seats/qr/pdf/ticket/booking/notify. No output. | **keep** | Shared v1 bootstrap; v2 router should have its own equivalent (or require this), not a route. |
| `api/agent-directory.php` | GET (405 otherwise) | public | none (GET) | requireRateLimit 'agent_directory' per IP 60/60s | SHG_STATELESS (api_stateless_on), HttpCache::optIn (api_etag_on) | none -&gt; {ok,count,items[{name,kind,area,phone(masked\|full),verified,signed,addr,photo,logo,wa}]}; public cache 120s + ETag | **wrap** | Public agent list used by home hub/roles JS (35-homehub.js, 34-roles.js); v2 'agent'/'home' should call AgentApplications::directory()+ApWeb::merge() with the … |
| `api/agent-photo.php` | GET; photo \| logo (v=logo) | public (random 20-hex web_key) | none | requireRateLimit 'agent_photo' per IP 300/60s | none | ?k=&lt;web_key&gt;&v=logo\|photo -&gt; raw image bytes (Cache public 3600) or 404 text | **keep** | Binary image server for directory cards; v2 JSON can just return these URLs. No logic to wrap. |
| `api/agentpro-card.php` | GET; card side PNG/SVG \| pdf=1 four-face PDF \| sheet=a4 print sheet \| pay=&lt;amount&gt; UPI QR | mixed: HMAC-signed link (m,e,k via ApCard::checkSig), public card token ?u= … | none (GET) | requireRateLimit 'apcard_ip' per IP 120/60s; 'apcard_pdf' per IP 20/300s for … | ap_card_prerender (default on, post-response cache warm) | ?m\|member,s\|kind+side,f\|format png/svg/pdf,variant,sheet=a4,pay=&lt;amt&gt; -&gt; PNG/SVG/PDF binary (pay= is a framed UPI QR PNG) | **keep** | Binary renderer hit by WhatsApp signed links and admin print pages; does not use _init.php (own bootstrap). v2 agent route should only emit ApCard::signedUrl … |
| `api/agentpro.php` | GET+POST, ?a=&lt;action&gt; (~45 actions); start get save otp_send otp_verify phone_check … | mixed: JOIN = public draft key (32-hex) or office (office=1 + … | requireCsrf on every POST except a=csrf; GET … | 'apapi_ip' per IP 240/300s (all); 'apjoin_office_start' per office id 300/3600 … | ap_deposit_legacy_on (deposit path), ap_phone_max_accounts … | JSON envelope Response::success; JOIN: key/draft view (masked); ME: member, cards URLs, wallet, statement, pay_ways, csrf; login_*: session … | **wrap** | Core agent onboarding + agent portal + agent OTP/passkey login + wallet/withdraw/deposit; v2 'agent' and 'auth' routes should call … |
| `api/agreement-apply.php` | GET (csrf token / ?challenge=1 WebAuthn challenge) + POST (apply); csrf \| challenge \| … | public (honeypot 'website'; Auth::isAdmin skips one IP limit) | requireCsrf on POST; GET hands out … | GET: requireRateLimit 'agr_token' per IP 60/300s. POST: 'agr_apply_ip' per IP … | DocVerify::mode() (strict/off), WaVerify::ready() | POST {type,lang,fields{},photo,doc,signature,geo,public_ok,logo,reg_cert,tax_cert,thumb,edu_cert,webauthn,role_category,parent_agent_code} … | **wrap** | Agent/partner application create = agent onboarding; v2 'agent' apply should call AgentApplications::validate/create + DocVerify. Session-coupled bits … |
| `api/agreement-doccheck.php` | POST | public | requireCsrf | 'agr_doccheck_ip' per IP 15/3600; 'agr_doccheck_all' global 300/86400 (shared … | DocVerify::mode() (off -&gt; auto pass) | {doc dataURI,name,idno,idtype} (&lt;=900KB) -&gt; {ok,status pass\|fail\|unavailable,name_ok,number_ok,is_doc,seen_name,seen_number,message} | **retire-later** | No caller found in agreements/, assets/js or anywhere outside api/ (apply.html uses agreement-docread.php; agreement-apply.php re-runs DocVerify itself in … |
| `api/agreement-docread.php` | POST | public | requireCsrf | 'agr_docread_ip' per IP 15/3600; 'agr_doccheck_all' global 300/86400 | DocVerify::mode() (off -&gt; unavailable) | {doc dataURI} (&lt;=900KB) -&gt; {ok,status,fields{}} prefill values | **keep** | Niche OCR prefill for /agreements/apply.html; AI-cost tool, stays v1. |
| `api/agreement-points.php` | GET | public | none | requireRateLimit 'agr_points' per IP 120/60s | none | ?doc=agent\|partner&lang=ne\|hi\|en\|gu -&gt; {ok,v,points{},added[],facts{}}; public cache 60s | **keep** | Content feed for static agreement pages (assets/js/agreement-live.js); not an app flow. |
| `api/agreement-scan.php` | POST | public | requireCsrf | 'agr_scan_ip' per IP 10/3600; 'agr_scan_all' global 120/86400 | FormScan::on() (off -&gt; unavailable) | {pages[] dataURIs,kind ind\|org\|staff,form cv\|apply\|sa} (&lt;=2.6MB) -&gt; {ok,status read\|partial\|notform\|unavailable,fields{},pages}; stores … | **keep** | Niche paper-form OCR for apply pages; session-bound handoff to agreement-apply/staff-apply. |
| `api/agreement-terms.php` | GET | public | none | requireRateLimit 'agr_terms' per IP 120/300s | none | ?kind=staff\|agent\|partner&lang= -&gt; {ok,kind,lang,langs[],title,url,sections[{no,title,points[{num,html}]}]}; Cache public 300 | **keep** | Read-only legal text feed for bio-kit.js forms; content, not an app flow. |
| `api/ai-chat.php` | POST; chat \| reset | mixed: guest / OTP customer (Auth::user) / agent / office staff, resolved by … | requireCsrf | requireRateLimit 'ai_chat_web' per IP 30/300s; 'ai_chat_web_day' per IP … | ai_travel_guide_on (default OFF), ai_web_agent_on (default ON … | {message,lang?,reset?,src?} -&gt; {ok,data{text,media,charts[],actions[],role,name,local?}}; 503 when unconfigured, 502 busy | **wrap** | The live assistant behind website chat, nav guide and admin copilot; v2 'home' (help/chat) should call TravelHelp/WaLocal/AiAgent::handleWeb with the same … |
| `api/ai-proxy.php` | POST | public | requireCsrf | requireRateLimit 'ai_chat' per IP 8/300s; 'ai_chat_day' per IP 60/86400 | AiBrain::configured(); AiMaster brief (own switch, off by default) | {messages[{role,content}]} (last 20, 2000 chars each) -&gt; {ok,data{text}}; 503 unconfigured, 502 busy | **retire-later** | Superseded by ai-chat.php (same widget, tool-capable agent); only remaining caller is the 'old path' fallback in assets/js/16-lazy.js:1817 for a MISS. Retire … |
| `api/alert-ack.php` | POST; ack one \| ack ids \| ack all (upto) | mixed: staff session Auth::admin + CSRF (panel), or signed push token … | Security::verifyCsrf for panel door; token … | token door: requireRateLimit 'alert_ack_t' per IP 120/60s; both: rateLimit … | alert_ack_token_strict (default ON, AlertBus::ackStrictOn) | {id} \| {ids[&lt;=20]} \| {all:1,upto} (+ t/admin/ep for push) -&gt; {ok,data{acked:n}} | **keep** | Staff ring/notification telemetry hit by sw.js and admin-ring.js; not part of booking/agent v2 surface. |
| `api/alert-feed.php` | GET; poll; AlertBus::sweepThrottled; after fastcgi_finish_request AlertBus::afterPoll | staff (Auth::admin + bookings.view OR payments.view) | none (read-only GET) | 'alert_feed' admin:&lt;id&gt; 60/60s | alert_bus_on (AlertBus::on) | no input -&gt; {on, ring, now, seconds, repeat, max, rings[], ringCount, soft[], sound, volume, quiet, push:{on}} via AlertBus::feed | **keep** | Staff-panel 15 s ring poll for admin-ring.js; niche telemetry/notification feed, not a v2 domain. |
| `api/alert-push.php` | GET, POST; subscribe, unsubscribe, status, test, setup_skip | staff (Auth::admin, not role viewer, bookings.view OR payments.view); colleague … | Security::requireCsrf on every POST | GET ?setup: 'alert_push_get' admin:&lt;id&gt; 120/60s; POST: 'alert_push' admin:&lt;id&gt; … | alert_bus_on, alert_push_on, WebPush::enabled, alert_push_host_check … | GET -&gt; {enabled, publicKey[, setup]}; POST action=subscribe\|unsubscribe\|status\|test\|setup_skip -&gt; {id,ring}\|{stopped}\|{ring}\|test … | **keep** | Staff phone-ring web-push enrolment tied to admin panel/phone-setup page; niche admin tool, no v2 client. |
| `api/ap-photo.php` | GET | public (HMAC key k) | n/a (GET) | 'ap_photo' clientIp 300/60s (requireRateLimit) | none (ApWeb visibility rules) | ?k=&lt;20 hex&gt; -&gt; image/jpeg &lt;=400px with ETag/304, or 404 text | **keep** | Binary image endpoint for agent directory cards; cacheable asset, not JSON API. |
| `api/app-version.php` | GET; single; also library mode (AppVersions class) for admin/driver-app.php | public (SHG_STATELESS, no session) | n/a | 'app_version' clientIp 120/60s | settings app_ver_&lt;app&gt;_*; api_stateless_on, api_etag_on (HttpCache) | ?app=driver\|travel\|manage -&gt; {ok, app, version, versionCode, url, sha256, notes, minVersionCode, updatedAt}; cache 300s | **wrap** | Native apps (driver/travel/manage) update check; v2 home/driver boot should call AppVersions::get. Already referenced by api/driver.php. |
| `api/application-import.php` | POST | public | Security::requireCsrf | 'application_import_ip' clientIp 20/3600s; 'application_import_day' global … | none | {kind:'id'\|'form', doc:&lt;base64 file&lt;=6MB&gt;} -&gt; {ok, status, fields{...}} (AI-extracted form fields) | **retire-later** | Only caller is assets/js/application-import.js, which no page/HTML loads (grep finds no include); costly AI path appears unused. |
| `api/application-status.php` | GET, POST | public | none (POST also accepted without CSRF) | 'app_status_track' clientIp 30/60s | none | query\|q\|phone\|ref -&gt; {found, ref, masked name, role_category, status, status_label/class, correction_notes/fields, kyc_status … | **keep** | Public applicant tracker used by agreements/apply.html; recruitment niche, not a v2 app domain. |
| `api/asset-map.php` | GET | public | n/a | 'asset_map' clientIp 60/60s | asset_pipe_on (empty map when off) | no input (cookie shg_lang) -&gt; {ok, pipe, map{src-&gt;hashed url}}; no-store | **keep** | Service-worker precache helper (sw.js); infrastructure, not an app domain. |
| `api/book.php` | POST; single create (customer or counter sale) | mixed: public guest / customer (Auth::user binds contact phone) / staff counter … | Security::requireCsrf | 'book_create' clientIp 12/300s public, 120/300s for selling staff | cod_otp_on (CodOtp gate), pay_one_page_on/pay_checkout_book_first_on … | {routeId, travelDate, scheduleId, seats[], passengers[], contact{phone,email,idType,idNum,country,altPhone,altCountry} … | **wrap** | Core booking create; v2 booking route must call BookingService::create with the same counter/customer/agent rules. |
| `api/cancel.php` | POST | customer (Auth::customerMayOpen: own-PNR session or OTP-proven) OR staff with … | Security::requireCsrf | 'cancel' clientIp 10/300s | none | {pnr, reason?} -&gt; {pnr, status:'cancelled', refundAmount, refundPct, message}; 403 code needs_otp | **wrap** | Customer self-cancel from 07-checkout.js; v2 booking route should call BookingService::cancel with same auth gate. |
| `api/cod-otp.php` | POST; request, verify | public (session-bound pending number from CodOtp::gate) | Security::requireCsrf | verify: 'cod_otp_verify_ip' clientIp 30/900s; request (in CodOtp::send) … | cod_otp_on (default OFF; 404 when off) | {action:'request', phone?, country?} -&gt; {sent, resendIn, phone_masked}; {action:'verify', phone, country, code} -&gt; {verified} + 10-min … | **wrap** | Step of the cash-booking flow (26-codotp.js); v2 booking/auth should expose CodOtp send/verify alongside booking create. |
| `api/counter-form.php` | GET, POST; bs, pdf, autofill, get, ho, save, remove, ho_save, ho_check, ho_approve … | mixed: public for bs/pdf; morning link k=&lt;token&gt; (CounterForm::parseLink, no … | admin POST: Security::verifyCsrf (419); link … | 'cform_bs' ip 120/60s; 'cform_pdf' ip 20/60s; 'cform_link' ip 60/60s … | none (CounterForm::ready table check) | GET action=bs\|pdf\|autofill\|get\|ho; POST action=save\|remove\|pdf\|ho_save\|ho_check\|ho_approve\|link_reset; 64 KB cap -&gt; {ok,data} / … | **keep** | Owner's paper-form tool for counters/head office with its own link auth; niche ops tool, own envelope (bootstrap not _init). |
| `api/csrf.php` | GET (any) | public (session-bound) | n/a (issues token) | 'csrf_refresh' clientIp 30/300s | none | -&gt; {csrf}; no-store | **wrap** | shgApi 419 retry (02-config.js) depends on it; v2 auth should expose the same token refresh (or v2 must be CSRF-compatible). |
| `api/customer-login.php` | POST; wa-start, wa-check, email-request, email-verify, pk-login-options, pk-login … | public; pk-reg-options/pk-register/pk-list/pk-remove need proven customer … | Security::requireCsrf | wa-start: 'cust_wa_ip' ip 8/600s + 'cust_wa_phone' phone 4/600s; wa-check … | WaVerify::ready, Passkeys::ready (config readiness, no x_on switch) | action=wa-start\|wa-check\|email-request\|email-verify\|pk-login-options\|pk-login\|pk-reg-options\|pk-register\|pk-list\|pk-remove -&gt; token/qr … | **wrap** | Customer sign-in doors (08-signin.js); v2 auth route should call WaVerify/Auth OTP/Passkeys the same way. |
| `api/day-close.php` | GET, POST; save, submit, line_add, line_remove, verify, approve, return | staff (Auth::requireAdmin; bookings.view OR BranchCash::mayCheck … | POST: Security::verifyCsrf (419) | GET 'day_close_get' admin:&lt;id&gt; 120/60s; POST 'day_close' admin:&lt;id&gt; 60/60s | none (BranchCash::ready table check) | GET ?day&desk -&gt; {state}; POST action=save\|submit\|line_add\|line_remove\|verify\|approve\|return (64 KB) -&gt; {result\|row\|line\|removed\|status … | **wrap** | Counter/agent day cash account used from phones (offline draft); v2 agent route should call BranchCash for the same flow. |
| `api/devices.php` | GET; POST; GET list \| POST revoke, revoke_all, forget_this | customer: only a verified session (CustomerProfile::verifiedUserId &gt; 0, i.e. … | POST only: requirePost + requireCsrf. GET … | devices_get ip 60/60s; devices_post ip 30/300s | none blocks it. The 'on' flag in the reply = OtpService::masterOn … | GET -&gt; {devices[{id,label,app,country,first,last,expires,current,active}], history(LoginEvents last 10), trustDays, on}; POST {action,id?} … | **wrap** | Customer account/security surface. A v2 auth route should call TrustedDevices + LoginEvents directly; the logic already lives in classes |
| `api/driver.php` | GET (me, trip); POST (everything else); pair, login, logout, me, trip, start, busping … | driver: X-Driver-Token via DriverAuth::requestToken/current for every action … | none by design: no session cookie … | driver_pair ip 10/600; driver_login ip 10/600; driver_login_phone 5/900 (lock … | driver_app_on (LiveTrips::enabled), driver_gzip_in_on … | JSON {action,...} -&gt; login/pair {token,driver}; me {driver,trip,trips[],pingSec,crew{...net},alerts,netTimeoutSec,clockFix,nowMs?}; ping … | **wrap** | The core driver API. Every action already delegates to classes (DriverAuth, LiveTrips, TripEvents, JourneyNotify, TripExpense, CrewInbox, CrewDuty), so a v2 … |
| `api/enquiry.php` | POST; one create; source in quick_booking \| complaint \| agent_apply \| callback \| tour \| … | public | requirePost + requireCsrf; honeypot … | enquiry_create ip 20/300 | helpdesk_on (HelpDesk::on) only for the help-desk ticket made from … | {name, phone, gender?, nationality?, age?, travelDate?, seats?, note?, source?, service?, lang?} -&gt; {id, travelDate, seats … | **keep** | Low-friction lead/complaint inbox form with inline SQL and no service class. Not part of the booking/seat flow; leave it on v1 |
| `api/eta.php` | GET; ?route=&lt;code\|id&gt; | public | none (read-only GET) | eta ip 60/60 | map_public_feed_on (NavLive::publicFeedOn); off -&gt; live:false reason … | ?route -&gt; {live, stops[{name,key,eta(min, rounded up to 5),km}], reason?}; any error returns live:false | **retire-later** | No client calls it any more. assets/js/16-lazy.js:130 says the banner moved to /api/whereis.php (per ticket); the only other caller is … |
| `api/events.php` | POST (any other method gets a silent 204); beacon (name on allow-list: view, search … | public. Stores the Auth::user id if a customer is signed in | none (sendBeacon); allow-listed names/props … | beacon ip 240/60 (silent drop) | events_beacon_on (default true) | raw JSON &lt;=4000 B {name, sid, props{allow-listed keys}, path} -&gt; always 204, no body | **keep** | Telemetry beacon, deliberately minimal (bootstrap only, not _init). Must stay a cheap v1 endpoint |
| `api/explore.php` | GET only (405 otherwise); what=featured \| timeline | public | none (read-only) | explore ip 120/60 | api_stateless_on (SHG_STATELESS), api_etag_on (HttpCache::optIn) … | ?what=featured&lang -&gt; {places[], packages[]}; ?what=timeline&limit -&gt; {events[], reviewed, url} | **wrap** | Home-page teaser data from a class (ContentPages::featured/timeline). A v2 home route should call it directly |
| `api/face-check.php` | POST (405 otherwise); one selfie liveness/match check | public (an applicant session); the result is kept in the session and attached … | requireCsrf (token from GET /api/agreement-ap … | face_check_ip ip 6/600; face_check_day global 400/86400 (soft: over the limit … | none at the endpoint | {frames[3 x data:image/jpeg], doc?, consent:true} (&lt;=1.5 MB) -&gt; {ok, status pass\|review\|unavailable, live, match, summary} | **keep** | Niche KYC helper for the staff/agent apply forms. Not in a v2 domain |
| `api/facebook-webhook.php` | GET (verify challenge); POST (events); Meta hub verify; Page messaging events | webhook-signature: X-Hub-Signature-256 HMAC with the app secret … | n/a (signature) | none | fb_msgr_on (plus fb_msgr_sell, fb_msgr_form_on) inside FbMessenger | raw JSON &lt;=512 KB -&gt; 200 'EVENT_RECEIVED' first (fastcgi_finish_request), then FbMessenger::handle per event | **keep** | Third-party webhook. The URL is registered with Meta and must stay v1 |
| `api/fb-login.php` | GET; start, code (callback), error, action=name | public. Facebook OAuth; the account is still the WhatsApp-code-verified mobile … | OAuth state param checked in … | fb_login_name ip 60/300; fb_login_start ip 20/600; fb_login_cb ip 20/600 (the … | fb_login_on (FbLogin::on); off -&gt; redirect ?fb=off | ?start=1&back -&gt; 302 to facebook.com (host-canonical first); ?code&state -&gt; 302 back ?fb=ok\|err; ?action=name -&gt; {name} | **keep** | Browser redirect OAuth flow tied to a registered redirect URI and the session. Not a JSON API; a v2 auth route could at most expose action=name |
| `api/feedback.php` | POST in practice (no requirePost; CSRF enforced); one rating per booking | customer or ticket holder: HMAC ticket key k (Ticket::checkDownloadToken) OR a … | requireCsrf (no requirePost) | feedback ip 10/600 (manual 429) | none | {pnr, k?, rating 1-5, comfort?, punctuality?, staff?, comment?} -&gt; {pnr, rating, saved:true}; 409 if not arrived or already rated | **wrap** | Ticket-domain action (07-checkout.js:2483 calls it). SQL is inline, so extract a small FeedbackService first, then let v2 ticket call it. Also uses plain … |
| `api/friend-ref.php` | GET (mine); POST (claim); mine, claim | customer: Auth::user() whose id == CustomerProfile::verifiedUserId … | claim: requirePost + requireCsrf (rate limit … | friend_ref_get ip 30/300; friend_ref_claim ip 10/600 | friend_ref_on (off -&gt; {on:false}); friend_ref_reward_text (text only) | mine&lang -&gt; {on, code, link, shareText, ui, rewardText, counts{pending,due,paid}, invited}; claim {code} -&gt; {ok, why, msg} | **wrap** | Customer home/account feature backed by the FriendRef class (40-promo.js calls it). A v2 home route can call FriendRef directly |
| `api/gps.php` | GET or POST (query, form or JSON; OsmAnd/Traccar); one position ingest | device: the tracker uid is the credential (+ forward key for an IMEI box) … | none (device; the session is destroyed and … | gps_ip ip 600/60; gps_uid sha256(uid)[0:32] 120/60 | gps_trackers_on (GpsTrackers::enabled); tableReady -&gt; 503 | id/lat/lon/timestamp/speed/bearing[/key] -&gt; plain text 200 OK \| 400 \| 403 \| 413 \| 429 \| 503 | **keep** | Telemetry ingest for third-party Traccar/OsmAnd clients with a fixed URL and plain-text protocol. Must stay v1 |
| `api/gpslogger-profile.php` | GET; download a .properties profile | signed expiring link (HMAC APP_KEY via GpsLoggerProfile::authorizedTracker) … | none (signed GET link) | gps_profile ip 30/60 | none | signed query -&gt; attachment SHG-&lt;bus&gt;.properties (device uid config) or 404 text | **keep** | Niche admin setup download for the GPSLogger app. Stays v1 |
| `api/helpdesk.php` | POST; open, status, reply | public; a ticket is visible only to the phone it was opened from (ref + phone … | requirePost + requireCsrf; honeypot … | helpdesk_open ip 8/3600; helpdesk_open_phone phone 5/3600; helpdesk_look ip … | helpdesk_on (gates 'open' only; status/reply work regardless) | open {name,phone,country,category,message,pnr?,lang?,via?} -&gt; {ref,token,status,duplicate,acked,url}; status/reply {ref,phone,message?} -&gt; … | **keep** | Customer-support desk. Not one of the v2 domains; already class-backed (HelpDesk) if it is wanted later |
| `api/kv.php` | GET (action=mget batch / action=get single), POST action=set; mget, get, set | mixed: public read for KV_PUBLIC_READ (routes, settings, delays, livetrips … | POST only: Security::requireCsrf … | 'kv_get' 240/60s per IP (reads); 'kv_set' 30/60s per IP (writes) | map_public_feed_on (via NavLive::publicFeedOn, hides … | GET keys=routes,settings,... -&gt; {values:{key:json\|null}} or {found,value}; POST {key,value(json string, &lt;=4MB)} -&gt; {saved,key} | **keep** | Legacy window.storage bridge for the single-file UI (index.php, 02-config.js, admin/map.php). Generic blob store, not a domain class; v2 should expose real … |
| `api/lang.php` | POST (no requirePost; reads body field lang); single (set preferred language) | customer optional (Auth::user); guest = success stored:false, no write | Security::requireCsrf | 'lang_pref' 30/300s per IP (only applied for signed-in users) | none | {lang:'en'\|'hi'\|'ne'} -&gt; {lang, stored:bool} | **wrap** | Customer profile preference; v2 auth/home 'me' route should call the same write (users.preferred_lang + CustomerDirectory::setLang). Small, live (04-i18n.js). |
| `api/lock.php` | POST; hold (default), release, releaseAll | public (visitor identified by Auth::lockToken session token) | Security::requirePost + Security::requireCsrf | 'seat_lock' 120/60s per IP (hold/release; releaseAll is before the limiter = … | none | {action:hold\|release\|releaseAll, routeId\|routeCode, date, seats[], bookingMode?: sharing\|private, scheduleId?} -&gt; Seats::lock result \| … | **wrap** | Core seat-hold path (05-router.js). v2 seats route should call Seats::scheduleFor/lock/release/releaseAll directly. Note releaseAll bypasses rate limit. |
| `api/my-application.php` | POST (else 405); open, close | public, but number must be WhatsApp-verified in this session … | Security::requireCsrf (token from GET … | 'my_app_ip' 20/600s per IP | none | {action:'open', phone, cc:91\|977} -&gt; {ok, kind staff\|ind\|org, ref, values{}, have[], public_ok} (ApplyEdit::prefill); {action:'close'} -&gt; … | **retire-later** | No caller found anywhere in the worktree (php/js/html grep for 'my-application' only hits itself); ApplyEdit is also used by api/staff-apply.php, which likely … |
| `api/my-bookings.php` | GET; single list (tab/page filters) | customer (Auth::user, else 401); full list only if … | none (GET read) | 'my_bookings' 30/60s per IP | api_early_unlock_on (session_write_close early) | ?tab=all\|upcoming\|completed\|cancelled&page=N -&gt; {phone,name,tab,page,perPage:20,total,hasMore,bookings[shg_customer_payload],verified,needsO … | **wrap** | Customer home/ticket list; v2 booking/home route should call the same ownership rule + BookingService::detail + shg_customer_payload. Live (08-signin.js). |
| `api/nav-ai.php` | GET ?facts=1; POST question; facts (GET), ask (POST) | public; any signed-in role demoted to customer (role/admin cleared); POST … | none by design (static navigate.html) … | 'nav_ai' 30/300s per IP AND 'nav_ai_day' 600/86400s per IP; 'nav_guide' … | ai_web_agent_on (AiAgent::webEnabled; off -&gt; 503 'off') … | GET facts -&gt; flat {ok, office{phone,tel,wa}, company, routeKm, journeyHours, ai, v}; POST {message&lt;=400, lang, me, to, route, country} -&gt; … | **keep** | SHARI NAV chat for navigate.html only; flat non-envelope shape, AI cost/abuse controls specific to this page. Niche tool, stays v1. |
| `api/nav-attrs.php` | POST | public | none (requirePost only) | 'nav_attrs' 12/60s per IP | engine URL settings nav_valhalla_url / nav_engine_url … | {shape: encoded polyline6 (&lt;=200KB), costing auto\|bus\|motorcycle} -&gt; {toll{km}, narrow{km, at[&lt;=5 {lat,lng,name}]}, rough{km}} | **keep** | Navigation niche tool (Valhalla trace_attributes road check) for nav-more.js; not a booking/app domain. |
| `api/nav-buses.php` | GET (any) | public | none | 'nav_buses' 60/60s per IP | map_public_feed_on (inside NavLive::buses: off -&gt; empty snapshot) … | no input -&gt; NavLive::buses() snapshot {t, buses[position, from-&gt;to, next stop, minutes]} | **wrap** | Same NavLive::buses snapshot feeds customer tracking (app.template.html, 10-track.js) as well as the map; a v2 home/ticket 'live coach' route should call … |
| `api/nav-elevation.php` | POST (else 405) | public | none | 'nav_elev' 20/60s per IP (Security::rateLimit, manual 429) | engine URL settings nav_valhalla_url / nav_engine_url … | raw JSON {shape:[[lat,lon]x2..300]} (&lt;=30KB, India/Nepal box) -&gt; flat {ok, h:[m\|null]}; header X-SHG-Nav | **keep** | Bike/walk elevation profile for SHARI NAV; niche nav tool, flat non-envelope response. |
| `api/nav-explore.php` | GET | public (SHG_STATELESS: no session when api_stateless_on) | none | 'nav_explore' 40/60s per IP | api_stateless_on (bootstrap), api_etag_on (HttpCache::optIn) | ?lat&lng (India/Nepal box) -&gt; {ours[&lt;=6 travel_places within 80 km, en/hi/ne], spots[&lt;=12 nav_places sights within 15 km]}; public cache 1 h | **keep** | Explore-near-destination for the navigator (nav-more.js only); travel-guide niche, not a v2 domain. |
| `api/nav-features.php` | GET | public (SHG_STATELESS) | none | 'nav_features' 60/60s per IP | api_stateless_on, api_etag_on | ?bbox=minLng,minLat,maxLng,maxLat (&lt;=2.5 deg, India/Nepal)&kinds=speed_camera,school,ev,cng,lpg -&gt; {features:[{k,lat,lng,n,ms?,x?}] &lt;=600} … | **keep** | Road-feature overlay for SHARI NAV (nav-more.js); niche map data. |
| `api/nav-limits.php` | POST (else 405) | public | none | 'nav_limits' 30/60s per IP (Security::rateLimit, manual 429) | engine URL settings nav_valhalla_url / nav_engine_url … | raw JSON {shape:[[lat,lon]x2..1500] (&lt;=120KB), costing auto\|motorcycle\|bus} -&gt; flat {ok, km, limits:[[fromKm,toKm,kmh]]} | **keep** | Speed-limit strip for the navigator (navigate.html); niche nav tool with flat shape. |
| `api/nav-live.php` | GET (long-poll up to ~4-5 s); channels: share:&lt;token&gt;, bus, rep | public; share channel needs 32-hex token | none | 'nav_live_poll' 90/60s per IP | map_track_links_on (NavLive::followLinksOn for share:) … | ?ch=share:&lt;token&gt;,bus,rep&since=ms[&lat&lng] -&gt; {now, ev:[{ch,d,t}]} | **keep** | Long-poll fallback for the WebSocket live channel (nav-live.js); transport plumbing, holds a PHP worker, should stay v1 only. |
| `api/nav-near.php` | GET | public | none | 'nav_near' 120/60s per IP (Security::rateLimit, manual 429 + Retry-After 30) | none | ?q (&lt;=160 chars)&lat&lng&lang ne\|hi\|en\|gu -&gt; flat {ok, cat, mood, ask, at{lat,lng,src,name?}, km, results[&lt;=12]}; public cache 120-300 s | **keep** | 'Near me' place search for the SHARI NAV guide (navigate.html, NavCats); niche, flat shape, no AI. |
| `api/nav-offices.php` | GET; list public offices with map pins | public | none (read-only) | nav_offices 120/60s per IP (fails open on limiter error) | map_satellite_on (default true, returned as satellite flag) | no params -&gt; {ok, offices:[{code,name,name_ne,name_hi,kind,address,hours,phone,whatsapp,lat,lng}], satellite}; Cache-Control private 60s | **keep** | SHARI NAV map layer feed (bootstrap.php, not _init.php; raw echo, not Response::success). Map niche tool, not one of the core v2 domains. |
| `api/nav-reports.php` | GET, POST; add, vote (+ GET list) | public; POST identified by X-SHG-Dev device hash (NavLive::device), no login | none (no cookie auth; device header instead) | GET nav_rep_get 60/60s IP; add: nav_rep_add 10/3600s per device + … | none | GET ?lat&lng -&gt; {reports, ttl, now}; POST {action:add,kind,lat,lng,hd?,note?} -&gt; {report, merged}; POST {action:vote,id,v:up\|down} -&gt; … | **keep** | Waze-style crowd road reports for SHARI NAV; telemetry-like niche feature with its own device identity, outside booking/auth/driver v2 scope. |
| `api/nav-route.php` | GET; route proxy | public | none (read-only) | nav_route 90/60s per IP | none in file (nav_valhalla_url / nav_fallback_url read inside … | ?json={Valhalla route request: locations&lt;=5, costing, directions_options.language, alternates, format=osrm, costing_options} -&gt; raw … | **keep** | Routing-engine proxy returning engine-native JSON (not Response envelope); map tool, not a v2 domain. |
| `api/nav-search.php` | GET, POST (JSON body for rev/city); search, reverse-geocode, city label | public | none (read-only; POST only to keep position … | nav_search 120/60s per IP (429 -&gt; {"results":[]}) | none | ?q&lat&lng&limit -&gt; places; ?rev=lat,lng or POST {rev} -&gt; nearest named place/road; ?city=lat,lng or POST {city} -&gt; {name:'Area · Town'} … | **keep** | Self-hosted geocoder for map/navigator; niche map tool with its own result shape. |
| `api/nav-share.php` | GET, POST; start, pos, stop, watch (+ GET follow) | public; pos/stop authorized by 128-bit share secret (sha256 stored), follow by … | none (by design, nothing rides on cookie) | GET nav_share_get 120/60s IP; start nav_share_new 20/3600s IP; watch … | map_track_links_on (NavLive::followLinksOn kill switch for … | POST start{dest,mode,route,left,eta} -&gt; {token,secret,url,expires}; pos{token,secret,lat,lng,kmh,hd,left,eta,arrived,route?} -&gt; {status} … | **keep** | Live trip-share for the navigator (Google share-ETA clone); token-auth niche feature, not a v2 domain. |
| `api/nav-sync.php` | GET, POST; get, merge | mixed: staff (Auth::admin active) or customer (Auth::user with … | POST Security::requireCsrf | nav_sync 60/60s per IP; write nav_sync_w 30/60s per user key | none | GET -&gt; {signedIn,name,phone(masked),items,t}; POST {items:{key:{t,v\|del}}} -&gt; merged {items,t}; caps 400 items / 256 KB | **keep** | Navigator saved-places sync; session/CSRF-bound map feature. Could later sit under v2 home/profile but no shared class beyond NavLive::syncMerge. |
| `api/nav-temples.php` | GET; bbox, near | public | none (read-only) | nav_temples 60/60s per IP (fails open; 429 + Retry-After 60) | none | ?bbox=S,W,N,E&limit (span&lt;=2.5 deg) or ?near=lat,lng&r&limit -&gt; {results:[{name,nameEn,lat,lng,rel,(km)}]}; public cache 600s | **keep** | Map temple layer; testable handler (nav_temples_handle) but niche map tool. |
| `api/nav-weather.php` | GET; hourly, daily | public | none (read-only) | nav_wx 20/60s per IP, checked only on cache miss (stale copy served when … | none (nav_weather_url setting = upstream override) | ?lat&lng -&gt; {ok, now, hours[], rain}; ?lat&lng&day=YYYY-MM-DD -&gt; {ok, day:{date,min,max,sym,label}, credit}; point rounded to 2 dp | **keep** | Cached third-party weather proxy used by map and ticket weather box; utility, not a v2 domain. |
| `api/occupancy.php` | GET (also reads Response::field); date fill chart | public | none (read-only) | occupancy 60/60s per IP | daily_service_on (default true); api_stateless_on (SHG_STATELESS) … | ?from&to&start&days(1-14) -&gt; {from,to,start,days:[{date,total,booked,left,pct,sellable,soldOut,off}]}; public cache 120s + ETag | **wrap** | Uses the core seat engine (Seats::availability, Boarding::servesTown/routeSellable) and mirrors search.php matching; belongs with v2 seats/booking search. |
| `api/offline-sync.php` | POST; ping, sync | staff (Auth::admin + Auth::isSellingStaff); ping answers anyone | Security::requireCsrf | offline_sync 30/60s per 'admin:&lt;id&gt;' | offline_queue_on (default false) | {action:'ping'} -&gt; {on, staff}; {items:[{uuid,name,phone,country,gender,seats,direction,date,boarding,pay,cash,note,takenAt}] max 20} -&gt; … | **wrap** | Creates real bookings through OfflineQueue::sync; a v2 booking/agent (counter) route should call the same class for offline desks. |
| `api/otp.php` | POST; logout, quick, device, request, verify | public (customer login door); establishes Auth::user session | Security::requireCsrf | quick: login_quick 30/300s IP; device: otp_device_ip 30/300s IP; request … | otp_on (via OtpService::activeFor), customer_otp_skip (default true) … | {action: logout\|quick\|device\|request\|verify, phone, country?, code?, name?, purpose?} -&gt; signedOut / user+session / {trusted} / … | **wrap** | Core customer auth (Auth::issueOtp/verifyOtp/loginUser, OtpService, TrustedDevices); v2 auth must call the same classes. Note verify has no per-IP rateLimit … |
| `api/owntracks-profile.php` | GET; download profile | signed setup link (GpsLoggerProfile::authorizedTracker($_GET)); 404 if expired | none | owntracks_profile 30/60s per IP | none in file | ?&lt;signed link params&gt; -&gt; .otrc JSON download (OwnTracksGateway::profile) for one bus tracker | **keep** | Device-provisioning file for the OwnTracks GPS app; hardware/telemetry setup, v1 only. |
| `api/owntracks.php` | POST (others 405); ingest location | HTTP Basic per tracker (OwnTracksGateway::authenticatedTracker), no session … | none (device ingest) | owntracks_ip 300/60s per IP; owntracks_tracker 120/60s per tracker id | gps_trackers_on (default true) + table-ready check | OwnTracks JSON {_type:location,...} -&gt; '[]' with status code; non-location types ack 200 | **keep** | Telemetry ingest from OwnTracks phones; protocol fixed by the third-party app, stays v1. |
| `api/paybeacon.php` | POST (anything else -&gt; 204); beacon | public; PNR + ticket key k (or the booking session) | none (sendBeacon, always 204) | paybeacon 120/60s per IP (inside PayEvents::beacon); per-booking cap … | pay3_beacon_on (default true) | JSON {pnr,k,kind(sheet_open\|app_tap\|...\|hold_end),meta{app,pl,sf,ms,act}} -&gt; 204 no body | **keep** | Fire-and-forget pay-funnel telemetry, deliberately bypasses _init.php for cost; stays v1. |
| `api/paylive.php` | POST only (JSON); actions status \| upi \| open (upi with prefetch:1); status (polls the … | customer-owner, not role: the browser's own PNRs (Auth::ownPnrs) or … | Security::requireCsrf (X-CSRF-Token) | 'paylive_status' 200/300s; 'paylive_open' 30/600s; 'paylive_pre' 20/600s … | payment_gateway contains 'icici' (PaymentAdapters::enabledKeys) … | {action,pnr,k?,ref?,prefetch?,app?,again?} -&gt; status:{status,proof,expiresIn,paid,held,uat,intent}; upi:{upi,qr(dataURI … | **wrap** | Core payment-sheet logic, already split into PayIntents, ICICI helpers and HoldRelease. A v2 payment route should call the same functions. The paylive_* … |
| `api/payment.php` | POST (multipart when a screenshot is attached, else JSON); one action: submit payment … | customer-owner: own PNR in the session, or the signed-in user's user_id or … | Security::requireCsrf | 'payment_proof' 20/300s per IP | none (verify_time_text is copy only) | {pnr, utr?, payerName?, method?, amount?, phone?, k?, screenshot(file)?} -&gt; {pnr, status, screenshot, verifyTime}. 409 when the UTR is … | **wrap** | Main payment-proof path used by SmartBook and smartpay. The logic is already in BookingService plus WaPayProof. The inline ownership check should move into a … |
| `api/profile.php` | GET (profile; ?photo=1 returns a JPEG); POST actions save \| name \| photo (multipart) \| … | customer (Auth::user, 401 otherwise). Address, photo, other passengers and … | POST only: Security::requireCsrf | GET 'profile_get' 60/60s; POST 'profile_post' 20/300s. Both per IP. The … | none | GET -&gt; {profile:{...CustomerProfile::forApp, phone, name, country}, others[]}; POST {action, name, address, gender, location, email … | **wrap** | The customer account or profile is a core v2 auth/home concern and the logic already lives in CustomerProfile. Serving the binary photo can stay a plain GET |
| `api/promo-prefs.php` | POST only; action status \| set; status, set | public for push and voice choices (keyed by a push endpoint that must already … | Security::requireCsrf (checked after the … | 'promo_prefs' 30/300s per IP | promo_prefs_on (default false). When off it returns {on:false} and … | {action, endpoint?, push?, wa?, voice?, lang?} -&gt; {on, push, pushSub, wa:'on'\|'off'\|'stop'\|'signin', voice, signedIn, ui[8 strings]} | **keep** | Niche marketing-consent toggle, switched off by default, with inline SQL and no domain class. It sits outside the v2 core domains. Move it later if a v2 … |
| `api/promos.php` | GET ?c=IN\|NP | public | none (read-only GET) | none (public cache 300s via Response::$publicCacheSeconds) | promo_strip_on (PromoStrip::on, default false). When off it returns … | ?c -&gt; {on, items:[{id,kind,text{ne,hi,en},until,untilBs,cta,dir,town,offer\|null}]} | **wrap** | Home-screen offers strip. A thin call to PromoStrip::active, so it fits a v2 home route directly |
| `api/push.php` | GET or POST action=key; POST actions subscribe \| unsubscribe \| resubscribe \| status \| … | key: public. resubscribe: public, but only works if the old endpoint is already … | Required for every action except key and … | 'push' 40/300s per IP (all POST actions; key is public-cached for 300s) | WebPush::enabled() (VAPID keys configured). Returns 503 for the … | key -&gt; {enabled,key}; subscribe {subscription,pnr?,k?,lang?} -&gt; {id,phone(masked)}; unsubscribe {endpoint} -&gt; {ok}; resubscribe … | **keep** | Web Push plumbing tied to sw.js (CSRF-free resubscribe) and the browser subscription format. Device telemetry rather than a domain call, so it stays v1. … |
| `api/quick-ticket.php` | POST only (JSON). Customer actions: customer_plan, customer_sell, customer_undo. Staff … | mixed. Customer actions: guest or customer (refused 403 for selling staff) … | Security::requireCsrf | Customer: 'quick_ticket_plan' 240/300s (every customer action) plus … | quick_ticket_customer_on (default true) gates the customer door. … | plan/customer_plan {direction?,date?,boarding?,seats?,gender?,prefer[]?,text?} -&gt; plan … | **wrap** | The main one-tap and desk sale engine (QuickTicket, TicketBot, TicketBrain). v2 booking and agent routes should call the same QuickTicket::sell, sellCustomer … |
| `api/quote.php` | POST or GET (fields via Response::field; no requirePost); price quote; returnCheck | public (loyalty points read when Auth::userRecord is present) | none | 'quote' 120/60s per IP; 'quote_return' 20/600s (the returnCheck branch) … | return_discount_pct &gt; 0 (returnCheck branch only) | {routeId, seats[], bookingMode?, cabinType?, scheduleId?, couponCode?, pointsRequested?, phone?, boarding?, drop?, travelDate?} -&gt; … | **wrap** | The checkout's authoritative price preview. The fare branching (fare override, cabin or stop fare, base fare) is inline and duplicates … |
| `api/reminders.php` | GET [?pnr=&k=] | customer session (verified number = all its bookings, else the PNRs this … | none (read-only GET) | 'reminders' 30/60s per IP | voice_remind_on (VoiceFeed::on, default false). When off it returns … | ?pnr&k -&gt; {on, now, poll, items:[{id,ev,pnr4,age,urgent,v:{stop,t,d,min,basis,text}}]} (no names, phones or amounts) | **keep** | Niche speaking-assistant poll feed (wc1 B3), switched off by default. Its own polling contract makes it telemetry-like. Fold it into v2 home only if the voice … |
| `api/report-fake.php` | GET (returns a CSRF token); POST (multipart or JSON); GET csrf; POST report | public | POST: Security::requireCsrf (a shg_csrf … | GET 'csrf_refresh' 30/300s; POST 'fake_report' 5/3600s (soft … | none | POST {pnr?, phone, message, source?, lang?, photo(file)?, website(honeypot)} -&gt; {ok, ref, data:{ref}, photo}. The same answer whether or … | **keep** | Niche anti-fraud intake used by verify-ticket.php and the app. A help-desk feature outside the v2 core domains |
| `api/routine.php` | GET ?days=1..30 | public | none | 'routine' 120/60s per IP | SHG_STATELESS: no session while api_stateless_on is on. … | ?days -&gt; {on, today, departures:[{date,line,toNepal,from,to,depTime,busNumber}]} (a bus that has already left today is dropped) | **wrap** | Public home-page 'which bus which day' box. A thin call to BusRoutine::departures, so it fits a v2 home route |
| `api/search.php` | POST or GET (fields via Response::field; no requirePost); one search | public, with staff extras: agentMode when a valid agentCode is given by … | none | 'search' 60/60s per IP (checked after the date validation) | daily_service_on (off = empty board plus daily_service_note). … | {from, to, date, agentCode?\|referralCode?} -&gt; {date, requestedDate, nextAvailable, nextAvailableStop, nextAvailableTime, from, to, count … | **wrap** | Core bus search. The 552-line result builder is inline closures, so extract it to a SearchService first; then v2 booking/search and this v1 file both call it |
| `api/seat-events.php` | GET only (Server-Sent Events stream, at most 3..60s, default seat_events_seconds 25) … | public | none | 'seat_events' 40/60s per IP (soft Security::rateLimit, deny 429) | seat_events_on (default false, otherwise 404); seat_events_seconds | ?scheduleId \| ?routeId\|routeCode&date [&ver\|Last-Event-ID][&max] -&gt; text/event-stream: 'event: seats {ver,scheduleId}', ': ping', 'event … | **keep** | SSE transport, not a JSON request/response, so it cannot fit a v2 JSON router. Switched off by default. Clients then re-fetch seats.php/v2 seats |
| `api/seats.php` | GET or POST (fields via Response::field) | public ('extra' EX seats only for signed-in selling staff, decided inside … | none | 'seats' 300/60s per IP | none | {routeId\|routeCode\|scheduleId, date, bookingMode?, ver?} -&gt; {unchanged:true,ver,scheduleId} when ver matches, else … | **wrap** | Core seat map. A thin call to Seats::availability plus SeatVersion, so it maps directly onto the v2 seats route |
| `api/smartbook.php` | POST (Security::requirePost); boot, quote, seats, status, payinfo, regulars, who, agents … | mixed: mode from session via SmartBook::sessionMode … | Security::requireCsrf on all | smartbook_read ip 300/300s (all actions); smartbook_who ip 90/300s … | allow_cod, customer_currency_choice_on, cod_verify_on … | {action: boot\|quote\|seats\|status\|payinfo\|regulars\|who\|agents\|parse\|guess\|book, ...} -&gt; Response::success payload (boot defaults/points … | **wrap** | The single booking engine (SmartBook class) for every face; v2 booking/seats routes should call SmartBook::boot/quote/book and Seats directly. |
| `api/split-pay.php` | POST (requirePost); plan, claim, status | plan: Auth::user() whose phone matches booking OR typed booking phone OR … | Security::requireCsrf | split_pay ip 40/300s | split_pay_enabled (default true) | {action plan\|claim\|status, pnr, phone?, s, k, name, utr} -&gt; plan {pnr,total,n,perHead,shares[{n,amount,status,payerName,utr,claimedAt,link}] … | **keep** | Niche informational split-pay checklist for pay-share.php (never confirms money); small public share-link surface, no need for a v2 route. |
| `api/staff-apply.php` | GET, POST (JSON actions or multipart form); GET config; otp, verify, challenge, sign … | public (applicant); Auth::isAdmin() bypasses staff_apply_ok_ip; OTP/WaVerify … | GET issues token; POST Security::requireCsrf | GET: staff_token ip 60/300s; POST: staff_apply_ip ip 40/3600s; otp … | staff_apply_on (StaffApps::applyOpen), staff_doc_verify … | GET -&gt; {csrf,open,docVerify,biometric,agreementVersion,officePhone,officeWa}; JSON {action otp\|verify\|challenge\|sign}; multipart form … | **keep** | Recruitment form + agreement sign box for /agreements/*; not part of the booking/app v2 surface. |
| `api/staff-list.php` | GET; list | public (SHG_STATELESS, no session) | n/a (GET) | staff_list ip 60/60s | home_staff_list_on (only for ?for=home); staff_public_fields via … | ?for=home? -&gt; {ok,count,roles[],items[{name,role,roleEn,roleNe,district,photo,phone,tel}]}; 60s public cache + ETag | **wrap** | Feeds the customer home 'Bus crew' card (34-roles.js, app.template.html); a v2 home route should call StaffApps::directory + ApWeb::merge. |
| `api/staff-photo.php` | GET; get photo | public; random 20-hex web_key, approved + show_on_website only | n/a (GET) | staff_photo ip 300/60s | staff_public_fields (photo_path must be public) | ?k=&lt;web_key&gt; -&gt; raw 240px thumbnail image (Cache-Control public 3600) or 404 text | **keep** | Binary image server referenced by staff-list URLs; v2 can keep pointing at it. |
| `api/staff-positions.php` | any (no method check; effectively GET); list | public, no session check | none | none | team_staff_positions (setting array of required fields per role) | -&gt; {ok, positions[{key,label,required[]}]} | **keep** | Tiny public config read for agreements/staff.html (team-positions.js); no rate limit but read-only. |
| `api/team-card-send.php` | POST; send/resend card | staff: Auth::admin() and (Auth::isSuperadmin() or role manager or … | Security::requireCsrf | none | none directly (CardDelivery reads team_card_template + Cloud API … | {ref, force?} -&gt; {ok,status,detail,manual} | **retire-later** | No caller found: admin/id-card.php and approve hooks call CardDelivery::send directly. Also catch-all returns $e-&gt;getMessage() with 500 (leaks internals) … |
| `api/team-design-preview.php` | POST (manual 405 check); preview | staff: TeamRegistry::actor() = Auth::admin() + TeamManager::allowed + … | Security::requireCsrf | none | none | {ref, config{}, doc 'id', side 'front'} (max 50 KB) -&gt; image/png preview | **keep** | Admin ID-card designer preview (admin/team-design.php); niche admin tool. |
| `api/team-docread.php` | POST (manual 405 check); ocr read | staff: TeamRegistry::actor() (staff.manage) | Security::requireCsrf | team_ocr_admin admin id 20/3600s | none | {person key, doc base64 JPEG/PNG/WEBP/PDF &lt;=6 MB} -&gt; {ok,status,fields,uncertain_fields,import_id} | **keep** | Admin OCR workbench helper (team-workbench.js); niche tool. |
| `api/team-draft.php` | GET, POST; get, save | staff: TeamRegistry::actor() (staff.manage) | Security::requireCsrf on POST only | none | none | GET ?person -&gt; {ok,fields}; POST {person, fields{whitelisted}} -&gt; {ok} (sealed with CompanyDocs::seal) | **keep** | Per-admin encrypted draft store for the team workbench; admin-only niche. |
| `api/team-face-login.php` | any; none (410) | public | none | none | none | always 410 'Use a registered Passkey, password or verified WhatsApp recovery...' | **retire-later** | Tombstone that always answers 410; team-face.js (its only caller) is not loaded by any page. |
| `api/team-passkey.php` | GET (login-options, reg-options), POST (login, register, remove); login-options … | login-options/login: public (WebAuthn assertion opens admin/team session via … | Security::requireCsrf on every POST | team_passkey ip 60/300s (all ops); login: team_passkey_login ip … | Passkeys::ready(), TeamPortal::ready(), Auth::oneDoorOn() | GET ?op=... -&gt; {ok, publicKey{challenge,rpId,...}}; POST {op, cred, label?, id?} -&gt; login {ok,kind,next} \| register {ok,...} \| remove {ok} | **wrap** | Passkey sign-in is an auth door (admin/login.php, team/index.php, pin-setup); v2 auth route should call Passkeys/TeamPortal/ApPasskey. |
| `api/team-photo-replace.php` | POST (manual 405 check); replace photo | staff: TeamRegistry::actor() (staff.manage) | Security::requireCsrf | none | none | {ref STF-/AGR-, photo dataURI &lt;=2.5 MB, &gt;=240x300} -&gt; {ok,message} | **keep** | Admin photo studio (photo-studio.js on admin/id-card.php); niche admin tool. |
| `api/team-services.php` | GET (readiness), any other (submit); readiness, submit (always refused) | staff: TeamRegistry::actor() (staff.manage) | Security::requireCsrf on non-GET | none | none (hard-coded readiness all false) | GET -&gt; {ok, readiness{recharge_IN,recharge_NP,partner_transfer_NP,reason}}; POST -&gt; validate then always 503 'Service transactions are … | **retire-later** | Stub with no caller; TeamServices::submit always throws (no provider adapter), so the endpoint can never do work. |
| `api/ticket-live.php` | GET (405 otherwise); read-only | mixed: ticket key k (Ticket::checkDownloadToken) OR Auth::customerMayOpen OR … | none (GET) | 'ticket_live' per IP 120/60s (requireRateLimit) | ticket_live_code_on (TicketLive::on) | ?pnr,&k -&gt; {pnr,status(confirmed\|void\|...),boarded,live,code(30s rotating),step,validFor,serverTime,serverMs,securityCode}; Cache-Control … | **wrap** | Core passenger ticket screen (anti-fake live band); v2 ticket route should call BookingService::findByPnr + TicketLive. |
| `api/ticket-request.php` | POST (requirePost); create ticket_requests row | public with ticket key k (Ticket::checkDownloadToken); PNR alone refused … | requireCsrf | 'ticket_request' per IP TicketRequests::RL_IP=10/3600s; 'ticket_request_bk' per … | none | {pnr,k,kind:change_date\|cancel_seats\|change_seat,wanted_date?,seats?,whole?,wanted_seats?,note?,contact_phone?} -&gt; {id,kind,status:'open'} … | **wrap** | Passenger self-service change/cancel request on a ticket; v2 ticket route should call TicketRequests::create. |
| `api/timetable.php` | GET (any method accepted, no check); read-only | public (SHG_STATELESS, no session) | none | 'timetable' per IP 120/60s | daily_service_on (+ daily_service_note) reported as serviceOff … | ?date=YYYY-MM-DD (default today) -&gt; {date,serviceOff,note,cutoffMinutes,routes:[{routeId,routeCode,from,to,depTime,arrTime,boarding[],drop[] … | **wrap** | Public schedule/stop data feeding home + booking; v2 home/booking route should reuse Boarding::journeyLine/journeySummary. |
| `api/top-people.php` | GET (405 otherwise); read-only | public (SHG_STATELESS) | none | 'top_people' per IP 60/60s | none directly (api_etag_on via HttpCache) | -&gt; {ok,staff[3],agent[3],partner[3]} each {name,role,area,photo,phone,tel,wa,metric}; public cache 120s | **wrap** | Home page content block; v2 home route can call ApWeb::list/merge + StaffApps::top + AgentApplications::top. |
| `api/tour-enquiry.php` | GET (CSRF token handout) + POST; insert enquiries (source='tour') + set ref | public (Auth::isAdmin only skips trv_ip_ok budget) | requireCsrf on POST; GET returns … | GET 'trv_token' IP 60/300s; POST 'trv_ip' IP 30/3600s; 'trv_ip_ok' IP 10/3600s … | none | {package,name,phone,adults,children,month,date,from_city,message,lang,website(honeypot)} -&gt; {ok,ref:'TRV-000123',message,duplicate}; 422 … | **keep** | Niche tours lead form (CMS /tours pages), no booking/money; stays v1. |
| `api/track-map.php` | GET; read-only | WhereIs::authorised: track/download key k OR customerMayOpen (staff via same … | none | 'trackmap' per IP 60/60s | map_track_links_on (WhereIs::linksOn), map_satellite_on (sat) … | ?pnr,&k -&gt; {v,km,onRoad,stops[],mineMissing,places,unplaced,sat,walk,pos{live,lat,lng,etaMin,...}}; &part=line&v=N -&gt; encoded polyline6 … | **wrap** | Passenger live-tracking map; v2 ticket/track route should call WhereIs + TrackMap + RouteGeo. Bootstraps itself (not _init.php) and emits raw JSON, not … |
| `api/track-walk.php` | POST only; read-only (position never stored/logged) | WhereIs::authorised (key k / owner) + booking status confirmed | none (ticket key is the gate) | 'trackwalk' per IP 12/60s; 'trackwalk_pnr' per PNR 20/600s; 'trackwalk_all' … | track_walk_on (TrackMap::walkOn; 404 when off) | JSON/form {pnr,k,lat,lng,acc} -&gt; {ok,data:{route/walk result..., to:{name,lat,lng}}} or {weak:true,acc} when acc&gt;WEAK_ACC_M; 422 no road … | **keep** | Niche nav tool on own routing engine (NavEngine), single-thread shared with navigator; v1 helper for track map only. |
| `api/track.php` | GET or POST (no method check); read-only (rate_limits read/write) | public partial; full detail if phone matches contact_phone … | none | 'track' per IP 40/60s; miss throttles 'track_phone_miss' (phone\|IP) 8/3600s … | none | {pnr,phone?} -&gt; partial {pnr,status,live_status,partial,hint} or full shg_customer_payload + wa, fxCurrency/fxTotal/fxRate … | **wrap** | Core PNR lookup used by app ticket/My Bookings; v2 booking/ticket route should call BookingService::detail + shg_customer_payload. Note: no CSRF/method gate. |
| `api/twilio-status.php` | POST (non-POST -&gt; 204); update message_logs by provider_ref | webhook-signature (X-Twilio-Signature HMAC-SHA1, twilio_auth_token; fails … | none (signature) | none | twilio_status_callback_url (URL override for signature); relevant … | Twilio form {MessageSid,MessageStatus,ErrorCode} -&gt; 204 always; updates message_logs status sent/failed with error text | **keep** | Provider delivery-status webhook; stays v1 (low use now that sending is Meta/AiSensy, but still wired via Notify::statusCallbackUrl). |
| `api/verify-id.php` | GET only; read-only + audit | public (no login/token), CORS * | none | 'idcard_verify_api' per IP 30/60s; audit log throttle 'idcard_verify_log' … | none | ?c=&lt;REF&gt;.&lt;12hex&gt; or ?ref=AGR-..&tail=1234 -&gt; {ok,state:valid\|invalid\|forged\|gone\|nomatch\|wait\|empty,person{photo,name,role,standing,card,val … | **keep** | Niche public ID-card QR verifier (also verify-id.php page); not part of v2 app domains. |
| `api/wa-request.php` | POST intent but no requirePost (relies on requireCsrf); HelpDesk::open ticket, audit | public | requireCsrf | 'wa_request' per IP 5/600s; 'wa_request_phone' per phone 3/1800s | wa_request_to (target), admin_whatsapp fallback … | {type:booking\|help,name,phone,direction?,date?,point?,pax?,note?,lang?} -&gt; {sent,ticket(HD ref)} | **keep** | Website lead/help form to office WhatsApp + HelpDesk ticket; niche contact channel, not a booking flow. Uses plain require (not require_once), no strict_types. |
| `api/wa-verify.php` | POST only; create/poll verification row | public | requireCsrf | start: 'wa_verify_ip' IP 12/600s, 'wa_verify_phone' phone 6/600s; check … | none in file (WaVerify::FORM_PURPOSES) | action=start {purpose,cc,phone} -&gt; {ok,token,to,text,qr,...}; action=check {token} -&gt; {ok,status} | **wrap** | Phone-ownership check ('send hi on WhatsApp') for forms/onboarding; v2 auth route should call WaVerify::start/check. Leaks exception message on 500. |
| `api/whatsapp-webhook.php` | POST (GET -&gt; greeting TwiML); WaTemplates::noteInbound (24h window), WaBot reply | webhook-signature (X-Twilio-Signature, twilio_auth_token, fails closed 403) | none (signature) | 'wa_bot' per sender digits (fallback IP) 20/60s | twilio_webhook_url (signature URL override) | Twilio form {From,Body} -&gt; TwiML &lt;Response&gt;&lt;Message&gt; from WaBot::reply (status/ticket PDF media) | **keep** | Inbound Twilio bot webhook; shares WaBot with Meta whatsapp/webhook.php. Candidate to retire if Twilio sender stays dead, but webhook class stays v1. |
| `api/whereis.php` | GET; read-only | WhereIs::authorised (track/download key k, owner, staff); else 404 | none | 'whereis' per IP 120/60s | map_track_links_on (linksOn), track_stale_sec (0=off, 30..600) | ?pnr,&k -&gt; {ok,data:WhereIs::status() + staleSec} (state, live pos, eta/km to pickup, last known) | **wrap** | 'Where is my bus' poll for track page/app; v2 ticket/track route should call WhereIs::status. Overlaps track-map.php pos block but lighter, keep both under one … |

## 3. Tables: really used vs defined

- **This branch has no `database/schema.sql`.** `database/` holds only upgrade files (112 `.sql`, 11 `.php`). They `CREATE TABLE` **74 real tables**, and **all 74 are referenced** by PHP code. A `schema.sql` exists only in the other git lineage (`5b0cc3f7` / `fad1ddcb`) and creates 42 core tables.
- The scan covered 738 PHP files in `includes/`, `api/`, `admin/`, `cron/` and the root (`FROM`, `INTO`, `UPDATE`, `JOIN`, `TABLE`). Counts include comment lines and are approximate; tables named through constants (`self::TABLE`) are missed.

**Top tables by code references** ("CREATE in database/": yes / no = only in old lineage `schema.sql` / **no** = no CREATE anywhere / runtime = created by PHP on first use):

| Table | Refs / files | Main owner | CREATE in database/ |
|---|---|---|---|
| `bookings` | 692 / 191 | includes/booking.php | no (old schema.sql) |
| `admins` | 601 / 178 | includes/agentpro.php, agentwallet.php | no (old schema.sql) |
| `routes` | 343 / 157 | admin/routes.php | no (old schema.sql) |
| `schedules` | 321 / 141 | includes/booking.php, seats.php | no (old schema.sql) |
| `booking_legs` | 258 / 121 | includes/booking.php | no (old schema.sql) |
| `payments` | 203 / 77 | includes/paycredits.php | no (old schema.sql) |
| `booking_passengers` | 187 / 96 | includes/customerbook.php | no (old schema.sql) |
| `booking_seats` | 149 / 69 | includes/seats.php | no (old schema.sql) |
| `kv_store` | 144 / 52 | includes/wabooking.php, wainbox.php | no (old schema.sql) |
| `buses` | 140 / 78 | admin/buses.php, includes/fleet.php | no (old schema.sql) |
| `agent_ledger` | 122 / 44 | includes/agentwallet.php | **no** |
| `admin_profiles` | 98 / 47 | includes/agentwallet.php | **no** |
| `message_logs` | 80 / 29 | cron/whatsapp-retry.php | no (old schema.sql) |
| `route_stops` | 71 / 40 | admin/routes.php | no (old schema.sql) |
| `drivers` | 62 / 31 | includes/driverauth.php | no (old schema.sql) |
| `users` | 52 / 24 | api/otp.php | no (old schema.sql) |
| `wa_ticket_queue` | 43 / 11 | includes/waqueue.php | **no** |
| `agent_applications` | 41 / 18 | includes/agentapplications.php | **no** |
| `support_tickets` | 41 / 14 | includes/helpdesk.php | no (old schema.sql) |
| `coupons` | 38 / 12 | includes/aiops.php | no (old schema.sql) |
| `ap_members` | 36 / 15 | includes/agentpro.php | yes (agent-pro) |
| `live_trips` | 36 / 13 | includes/livetrips.php | no (old schema.sql) |
| `user_profiles` | 34 / 6 | includes/gemvault.php | **no** |
| `payment_screenshots` | 32 / 16 | includes/paymentrisk.php | no (old schema.sql) |
| `delivery_log` | 31 / 3 | includes/waagentroute.php | **no** |
| `bank_credits` | 30 / 4 | includes/paycredits.php | yes (mp1) |
| `tickets` | 30 / 15 | includes/ticket.php | no (old schema.sql) |
| `staff_applications` | 29 / 11 | includes/staffapplications.php | **no** |
| `msg_ledger` | 29 / 8 | includes/msgledger.php | **no** |
| `wa_outbox` | 29 / 3 | includes/wasend.php | runtime |
| `agent_payout_requests` | 28 / 10 | includes/agentwallet.php | **no** |
| `wa_inbound` | 25 / 6 | includes/wainbox.php | **no** |
| `alert_events` | 22 / 4 | includes/alertbus.php | yes (fx1) |
| `ap_applications` | 22 / 7 | includes/agentpro.php | yes |
| `counter_shifts` | 22 / 6 | includes/countershift.php | **no** |
| `staff_threads` | 22 / 2 | includes/staffmsg.php | **no** |
| `agent_deposits` | 20 / 5 | includes/agentdeposits.php | yes (bank1) |
| `audit_logs` | 19 / 16 | admin/activity-log.php | no (old schema.sql) |
| `login_recovery_requests` | 18 / 3 | includes/codelogin.php | yes |
| `counter_day_close` | 18 / 5 | includes/branchcash.php | yes (u10) |

**Other tables created in `database/`, by area (all used):**

| Area | Tables |
|---|---|
| AgentPro | ap_deposit_requests, ap_jobs, ap_wa_examples, ap_wa_state, ap_wa_links, ap_passkeys, ap_invites, ap_card_design, ap_ai_calls, ap_ai_practice (1 ref) |
| Money | bank_mail_accounts, bank_mail_log, pay_intents, pay_qr_codes, trip_expenses, agent_targets, challan_locks, counter_day_lines, counter_forms, counter_ho_reports, counter_shift_expenses |
| Alerts and ops | alert_bus_state, alert_deliveries, alert_push_optin, office_tasks, ticket_requests, staff_phone_ready, hook_outbox, crew_alerts (via `self::TABLE`) |
| Trips and GPS | bus_crew_fix, staff_locations, staff_location_trail, trip_events, journey_notices, trip_announcements, driver_events, eta_alert_steps, route_stop_learned, trip_stop_times, trip_geo_events, pickup_call_tasks, pickup_call_marks, parcels |
| AI and WhatsApp | ai_usage, ai_turns, ai_reviews, ai_feedback_log, wa_trip_reviews, wa_customer_notes, personal_vault, contact_lang |
| Login | admin_sessions, customer_sessions, login_events, otp_log, trusted_devices |
| Marketing and content | fb_inbound, fb_comments, social_posts, festival_days, friend_refs, friend_ref_claims, promo_items, promo_push_log, promo_push_optin, travel_guide_places, company_locations |

**Defined but never used:** none. Lightly used: `ap_ai_practice` (1 ref), `parcels` (2), `eta_alert_steps`, `journey_notices`, `trip_announcements` (2 each). The old lineage `schema.sql` also creates `app_logs`, `messages`, `payout_requests`, `waitlist`; none is referenced in this branch.

**Used in code with no CREATE in `database/` (about 150):**

- Only in the old lineage `schema.sql` (core): bookings, admins, routes, schedules, booking_legs, payments, booking_passengers, booking_seats, kv_store, buses, message_logs, route_stops, drivers, users, support_tickets, coupons, live_trips, payment_screenshots, tickets, audit_logs, settings, trip_locations, seat_locks, rate_limits, automation_log, enquiries, otp_codes, feedback, notifications, schedule_unit_locks, seat_blocks, support_messages, coupon_redemptions, commissions, loyalty_transactions, pnr_counters, backups.
- Created at runtime by PHP only: wa_outbox, wa_contacts (wasend.php), wa_group_log (wagroup.php), booking_collections, booking_fines (opshub.php), booking_ad_source (adattribution.php), agent_lessons (waonboard.php). ai_kb_articles, ai_kb_versions, ai_unanswered_questions, ai_agent_calls are created only in `tests/`.
- No CREATE anywhere in this branch (presumably exist in the live DB from earlier or hand-run migrations): agent_ledger, admin_profiles, wa_ticket_queue, agent_applications, user_profiles, delivery_log, staff_applications, msg_ledger, agent_payout_requests, wa_inbound, counter_shifts, staff_threads, staff_thread_reads, staff_messages, staff_presence, mk_recipients, mk_campaigns, mk_optout, mk_optin, gps_trackers, nav_places, nav_reports, nav_share_watch, nav_sync, nav_shares, nav_features, agent_settlements, push_subscriptions, wa_verify, staff_advances, staff_members, staff_salary_payments, ticket_edit_audit, team_card_jobs, team_card_events, payment_shares, smartbook_requests, brain_predictions, brain_drafts, brain_alerts, counter_locations, route_geometry, travel_places, team_identity, offline_requests, wa_marketing_consents, wa_marketing_recipients, wa_marketing_campaigns, tour_packages, route_halts, health_incidents, app_events, agreement_points, agreement_signatures, wa_habits, wa_agent_presence, wa_windows, agent_loans, payment_reviews, company_documents, company_document_versions, company_document_access, ai_name_gender, payment_events, passenger_documents, wa_tpl_library, wa_identity_links, ticket_links, challan_reports, wa_logins, driver_devices, agent_route_permissions, wam_credit, trip_status, team_passkeys, team_code_history, team_sequences, team_terms, team_reviews, team_drafts, team_withdrawal_approvals, team_notices, admin_devices, admin_login_events, offline_tickets, wa_share_links, customer_dup_dismissed, cron_runs, trip_eta_alerts, agent_deposit_txns.
- Worth checking against the live DB: `fleet_trips` (only `includes/agentpro-wa.php:3368`, defined nowhere; other code uses live_trips and schedules); `wa_verify`, `agent_deposit_txns`, `trip_eta_alerts` (single owner, no CREATE anywhere).

## 4. Every login path

Constants (`config/config.local.php:48-55`): `ADMIN_SESSION_KEY=shg_admin`, `USER_SESSION_KEY=shg_user`, `OTP_LENGTH=6`, `OTP_EXPIRY_MINUTES=10`, `OTP_RESEND_SECONDS=60`.

### 4.1 Customers (`users`, session `shg_user`)

Common sink `Auth::loginUser` (`includes/auth.php:3119`): upsert `users` (new: `phone_verified=$proven`; existing + unproven: only `last_login_at`; existing + proven: may rename and set country), blocked user throws, `GemVault::upsert`, `CustomerProfile::forgetIfOther`, `session_regenerate_id`. Proof marker `$_SESSION['shg_cust_otp']` (`CustomerProfile::markVerified`, `customerprofile.php:64`) gates `Auth::customerMayOpen` and `api/devices.php`.

| Door | Entry | Factor | Key switches |
|---|---|---|---|
| WhatsApp/SMS code | `api/otp.php` `request` :151 -> `Auth::issueOtp` :222, `OtpService::deliver` :246; `verify` :300 -> `verifyOtp` :304, `loginUser`, `markVerified` :320, `TrustedDevices::trust` :330 | 6-digit OTP | otp_on, otp_customer_on, otp_test_phones, otp_channel_order, sms_send_otp (default true, :272), otp_global_*_cap |
| Trusted device, no code | `api/otp.php` `device` :144 or `request` while OTP on -> `isTrusted` :162 -> `loginUser` (proven, typed name) | cookie `shg_dev` only | otp_on / otp_customer_on / test phones, otp_trust_days |
| Quick (unproven) | `api/otp.php` `quick` :89 -> `loginUser(...,false)` :110 | none (name + phone) | customer_otp_skip (default true) |
| WhatsApp "hi" | `api/customer-login.php` `wa-start` :72, `wa-check` :88 -> `WaVerify` -> `loginUser`, `markVerified` | inbound WhatsApp | `WaVerify::ready()` |
| E-mail code | `api/customer-login.php` `email-request` :107, `email-verify` :131 (`issueOtp('email:'.$phone10)`) | 6-digit OTP | limit `cust_email_ip` |
| Passkey | `api/customer-login.php` `pk-login-options` / `pk-login` :144-177 -> `Passkeys::assert` (`includes/passkeys.php:200`) | WebAuthn (UV) | `Passkeys::ready()` |
| Remember-me resume | `includes/bootstrap.php:253-260` -> `CustomerProfile::resume()` :515 (cookie `shg_crm` + `shg_dev`, rotation, 120 s grace) | cookies | customer_remember_days (365) |
| COD OTP (side door) | `includes/codotp.php` :155/:219/:249 | OTP | cod_otp_on (off) |

Sign out: `api/otp.php` `logout` :42. Devices: `api/devices.php` (needs `verifiedUserId()>0`; list, `revoke`, `revoke_all`, `forget_this`).

### 4.2 Staff (`admins`, session `shg_admin`)

Every door ends in private `Auth::finishAdminSession` (`auth.php:1098`): `clearDoorState()` :1060 -> `holdForNewDevice()` :1444 (new-device OTP; `otp_fail_open` default true opens anyway if undeliverable) -> `holdForDeviceLimit()` :1523 (`device_limit_<role>`) -> `admins` update + `session_regenerate_id` -> session write -> `LoginLog::record` (`admin_login_events`, `admin_devices`) -> `LoginEvents::record` -> `AdminSessions::open` (`admin_sessions`) -> `AdminSessions::remember` :538 (cookie `shg_rm`) -> `Logger::audit('admin.login')`.

Per request: `Auth::admin()` :2544 (lock, idle timeout, 30 s re-read of `admins`, pw stamp, `AdminSessions::stillOpen`). `requireAdmin` :2885 adds the must-change-pw gate, `pinSetupNeeded` :2864, viewer read-only and `can()`. Resume: `bootstrap.php:246` -> `AdminSessions::resume()` (`adminsessions.php:626`) -> `Auth::resumeSession` :1245. Relock: `Auth::relock` :1324 / `unlockSession` :1341.

| Door | Entry | Factor | Key switches |
|---|---|---|---|
| Username/mobile + password | `admin/login.php` POST :357 / `OneDoor::password` :181 -> `Auth::adminLogin` :595 (RL `admin_login`) | password (+2FA if opted in) | admin_2fa_ids, otp_* |
| Office 2FA | `begin2fa` :723, `trustedSkips2fa` :788, `sendStaffCode` :813, `adminLogin2faVerify` :886 (RL `admin_2fa_verify` 10/600), resend :966 | password/PIN + OTP | admin_2fa_ids, otp_trust_skips_2fa (default false) |
| Agent/door WhatsApp code | `admin/login.php:1677/1685`, `api/agentpro.php:724/729/746`, `OneDoor::codeSend` :334 / `codeVerify` :360 -> `agentLoginStart` :1840 / verify :1911 / pick :2183; `trustedNumberOnly` :2124 | mobile + OTP (or trusted device) | otp_door_roles, login_password_free_on, otp_trusted_skip_roles |
| WhatsApp "hi" (staff) | `OneDoor::waStart` :400, `waFinish` :477 -> `Auth::otpDoorOpen` :2052 | inbound WhatsApp | login_one_door_hi_on |
| Code, then PIN/pattern | `admin/login.php:260-272` -> `CodeLogin::enter` :197, `unlock` :401, `open()` :509 -> `Auth::openAfterQuick` :851; WA variant `waLoginSend` :618 / `waLoginCheck` :711 | code + PIN/pattern (+2FA) | login_code_first_on, quick_unlock_on, login_pin_required, code_login_wa_on (off) |
| One-door PIN / remembered device | `OneDoor::quick` :214, `quickDevice` :250 (cookie `shg_qk`) -> `QuickUnlock::match` (`quickunlock.php:356`) -> `Auth::openAdminWithoutPassword` :2362 | PIN/pattern | quick_unlock_on |
| Easy door | `admin/login.php:173` -> `admin/_easy-door.php` -> `EasyLogin::attempt` (`includes/easylogin.php:340`) | password or default `FirstName@2026` | login_easy_on, login_default_pw_on, login_lock_by_account_on |
| Team portal mobile + password / reset | `OneDoor::mobilePassword` :272 -> `TeamPortal::login` (`teamportal.php:270`); reset :389 / :500 / :607 -> `Auth::teamOpenSession` :2394 | password; WA OTP for reset | office_reset_by_whatsapp |
| Agent e-mail + username + password | `admin/login.php:350` -> `Auth::agentPasswordLogin` :2222 | password | - |
| Passkeys (team) | `api/team-passkey.php` `login-options` / `login` -> `ApPasskey::loginVerify` or `Passkeys::assert` + `TeamPortal::passkeyLogin` :1007 -> `openAdminWithoutPassword` | WebAuthn | `Passkeys::ready()` |
| Passkeys (AgentPro) | `api/agentpro.php:756` `pk_login_verify` -> `ApPasskey::startSession` (`agentpro-passkey.php:178`, reflection into `finishAdminSession`) | WebAuthn | - |
| Face / facts login | `api/team-face-login.php` (always 410); `TeamPortal::faceLogin`/`factsLogin` :997/:1002 refuse | - | - |
| WhatsApp bot login (no HTTP session) | `includes/wabot.php:222` -> `WaLogin::handle` (`walogin.php:135`) -> `wa_logins` row | password + OTP | wa_login_on (default off) |

Sign out: `Auth::adminLogout` :2519. Session admin: `AdminSessions::end`/`endAll`/`endDevice` (`adminsessions.php:243/261/285`).

### 4.3 Crew (`drivers`, token auth, no PHP session)

| Door | Entry | Factor |
|---|---|---|
| Phone/ID + PIN/password | `api/driver.php:118` `login` -> `DriverAuth::login` (RL `driver_login` 10/600 + per-account lock) | PIN or default `FirstName@2026` |
| Pair link/QR | `api/driver.php:103` `pair` -> `DriverAuth::pairRedeem` (`kv_store` scope `driver_pair`, single use, 86400 s) | possession of the link |
| SSO from /me/ | `api/agentpro.php:831` -> `DriverAuth::issue` | existing staff session |

Per request: `DriverAuth::requestToken()` (`X-Driver-Token` or `Authorization: Bearer`, 48 hex) and `DriverAuth::current()` (`driver_devices` + `drivers`, touches `last_seen` every 120 s). `setPin()` revokes every device.

### 4.4 OTP generation and verification

- `Auth::issueOtp` (`auth.php:3002`): limits `otp_send_<purpose>` 1/60 s, `otp_hourly_<purpose>` 6/h, `otp_send_any` 8/h; older codes marked used; `Security::numericCode` (`security.php:459`); stored as bcrypt in `otp_codes`.
- `Auth::verifyOtp` (`auth.php:3055`): limit `otp_verify` 10/600 per identifier; newest unused row; expiry and `max_attempts`; **the only verifier, no fixed or bypass code exists.**
- Identifiers: customer `<phone10>`, `email:<phone10>`, staff `admin:<id>`, agent `agent:<10d>` / `agent:977…`, code door `wl:<aid>`, PIN reset `pin:<aid>`, team reset `team:<intl>`, bot `walogin:<registered>`.
- Delivery: `OtpService::deliver` (`otpservice.php:333`) when `OtpService::activeFor()` (`:100`) is true (`otp_on` + audience switch, or `isTestPhone()`), channel order `otp_channel_order` (default `aisensy,meta,free`), then SMS if `sms_send_otp`. Otherwise legacy `Notify::whatsapp`/`Notify::sms`. `otp_log` never stores the code.
- `otp_test_phones` (`admin/otp.php:73-79`, superadmin, max 10): only makes `activeFor()` true for those numbers; adds no door roles and skips no codes.

## 5. `.in` vs `.network`

One webroot, one database, one codebase. Host detection lives only in `OpsHub::onStaffHost()` (`includes/opshub.php:748-756`); `api/*.php` never calls it.

| Topic | shreehariglobal.in (S Hari Travel) | shreehariglobal.network (S Hari Manage) |
|---|---|---|
| Redirects | GET/HEAD of a staff path (`/admin*` except `/admin/api/`, `/team*`, `/me*`, join pages) -> 302 to .network (`OpsHub::enforceStaffDoor`, opshub.php:791-826, switch `staff_door_only`). POST, XHR, `/api/*`, `/admin/api/*`, `/driver/` are not redirected. | Bare `/` or `/index.php` (no query) -> 302 `/admin/login.php` (`enforceStaffRoot`, :835-857, switch `staff_root_lock`). No redirect back to .in; customer pages are served here too. |
| Session and cookies | Host-only `SHGSESSID`, `shg_rm`, `shg_crm`, `shg_dev`, `shg_qk` (path /admin/), `shg_easy_mode`, `shg_lang` (bootstrap.php:212-219) | Same names, separate values: sessions, CSRF tokens and `lock_token` never cross hosts |
| `SHG_BOOT.door` (index.php:476-487) | `customer` | `staff`; only the manifest is swapped to `/admin/app-manifest.php` (index.php:879-881); theme-color, iOS title and `<title>` stay customer-branded |
| Manifest | `manifest.webmanifest`, id `/`, "S Hari Travel", theme `#0C306C` | `admin/manifest.webmanifest`, id `/admin/`, "S Hari Manage", start `/admin/login.php?app=1`, theme `#0B1220` |
| Service worker | cache prefix `shg-` | `sw.js:20-27` hard-codes `/(^\|\.)shreehariglobal\.network$/` -> prefix `shm-` (ignores `staff_domain`) |
| Robots / SEO | `robots.txt` and `sitemap.xml` list .in only; canonical and og:url from `APP_URL` | Same `robots.txt` served; no per-host noindex; SPA canonical points to .in |
| Pay page | split-payment option shown (`paypage-view.php:27,246`) | `PayPage::staffMode`: home links point to .in, "Back to desk", `keep()` 403 (`paypage.php:267-280,551`) |
| Passkeys | rpId = registrable domain of `APP_URL` | rpId = request host when different (`passkeys.php:50-72`); AgentPro passkeys always use `HTTP_HOST` |
| Absolute links | `appUrl()`, `shg_pay_url()`, smartbook payUrl, counter-form WhatsApp links, "View site" | `staffBase()`/`staffUrl()`: chalani-live links, Gmail OAuth redirect (only when `APP_URL` is the live .in) |

Switches: `staff_domain` (default `shreehariglobal.network`), `staff_door_only` (true), `staff_root_lock` (true), `fb_login_base`, `twilio_webhook_url`, `twilio_status_callback_url`, `google_oauth_redirect`.

Cross-host handoff in v1: **none.** `api/fb-login.php:34-39` is a host switch before OAuth, not a session handoff. `tests/two-apps-test.php:53-61` requires the session cookie domain to stay `''` and fails if `includes/opshub.php`, `includes/auth.php`, `includes/onedoor.php`, `admin/login.php` or `index.php` matches `~(sso|handoff|cross_?login|login_token)\s*=~i`. (The v2 route table now adds `POST /auth/handoff` + `GET /auth/handoff/{code}` in `api/v2/h/auth.php` via `ApiTokens::handoffCreate`/`handoffRedeem`, outside those files.)

Other host-related API code: `api/nav-ai.php:116-122` same-origin check accepts both; `api/verify-id.php:28` is the only `Access-Control-Allow-Origin: *`; `api/whatsapp-webhook.php:76-82` and `api/twilio-status.php:52-58` build the Twilio signature URL from `HTTP_HOST` unless the URL setting is set; `live/shg-live.php:47-48` WebSocket origins allow both hosts.

## 6. Switches per area

Scan of `Settings::get|getBool|getInt|getString('<literal>', default)` in all `*.php` (tests excluded) for keys ending in `_on` plus `whatsapp_driver`, `payment_gateway`, `otp_*`, `api_etag_on`, `api_stateless_on`: **394 keys**. Keys built from variables are not caught. "default" = code fallback when no DB row exists (the live value can differ). "easy" = Y: row on `admin/easy-settings.php`. Paths: `i/` = `includes/`, `a/` = `admin/`.

#### Booking / seats / tickets (33)
| key | default | easy | file(s) |
|---|---|---|---|
| cancel_fine_on | true | | i/aiops.php, i/opshub.php |
| customer_currency_choice_on | true | | api/book.php, api/smartbook.php, i/booking.php, i/smartbook.php, index.php |
| daily_service_on | true | | a/buses.php, a/calendar.php, api/occupancy.php, api/search.php, api/timetable.php, database/upgrade-2026-09-daily-service.php, i/booking.php, i/quickticket.php |
| desk_fast_entry_on | true | | a/smartbook.php |
| desk_gender_two_btn_on | true | | a/smartbook.php |
| desk_npr_first_on | true | | a/smartbook.php |
| desk_one_way_on | true | | i/booking.php, i/smartbook.php |
| desk_print80_touch_on | false | | a/smartbook.php |
| family_share_btn_on | true | | index.php |
| group_discount_on | false | | a/offers.php |
| infant_seat_on | false | | a/quick-ticket.php, a/smartbook.php, i/booking.php |
| loyalty_tier_discount_on | false | | a/offers.php |
| normal_fare_on | false | | i/normalfare.php |
| parcel_book_on | true | | a/parcels.php, a/_guard.php, i/parcels.php |
| passenger_docs_on | true | | a/booking-view.php, i/passengerdocs.php |
| pax_id_field_on | true | | i/paxid.php |
| quick_ticket_customer_on | true | | api/quick-ticket.php, i/quickticket.php |
| sales_clock_warn_on | true | | i/smartbook.php |
| sb_np_pickup_choice_on | true | | i/smartbook.php |
| seat_events_on | false | | a/seatmap.php, api/seat-events.php |
| seat_hold_autorelease_on | true | | i/holdrelease.php |
| sharing_short_run_on | false | | a/offers.php |
| ticket_bus_line_on | false | | i/sitefacts.php, index.php |
| ticket_bus_phone_on | true | | i/ticketclean.php |
| ticket_clean_v2_on | true | Y | i/ticketclean.php, index.php |
| ticket_due_state_on | true | | i/ticket.php |
| ticket_extras_sale_currency_on | true | | i/ticket.php |
| ticket_magic_on | true | | index.php |
| ticket_paid_to_on | true | | i/ticketclean.php |
| ticket_pdf_due_box_on | true | | i/ticket.php |
| ticket_places_on | true | | i/ticket.php |
| ticket_rules_on | true | | a/ticket-80mm.php, i/ticketclean.php, ticket/view.php |
| ticket_web_bs_date_on | true | | ticket/view.php, verify-ticket.php |

#### Payment (21)
| key | default | easy | file(s) |
|---|---|---|---|
| bankapi_on | false | | i/bankapi.php, i/payauto.php, i/paycredits.php |
| bankmail_on | false | | a/payment-center.php, i/bankmail.php, i/bankmailaccounts.php, i/payauto.php, i/paycredits.php |
| cod_verify_on | true | | api/smartbook.php, i/smartbook.php |
| gateway_hold_extend_on | true | | i/holdrelease.php |
| icici_strict_fields_on | true | Y | payment/icici_booking.php |
| icici_upi_qr_on | true | | a/pay-lab.php, api/paylive.php, smartpay.php |
| pay3_beacon_on | true | | i/payevents.php |
| pay_app_chooser_on | false | Y | pay.php |
| pay_bankmail_autoconfirm_on | false | | i/payauto.php, i/paycredits.php |
| pay_bankmail_claim_ref_on | true | Y | i/paycredits.php |
| pay_checkout_book_first_on | false | Y | i/paypage.php, index.php |
| pay_claim_screenshot_on | true | Y | i/paypage-view.php, pay.php |
| pay_journey_on | false | | i/payjourney.php |
| pay_nepal_chooser_on | true | | pay.php |
| pay_one_page_on | false | Y | api/smartbook.php, i/helpers.php, i/notify.php, i/paypage.php, i/smartbook.php, index.php, pay.php, smartpay.php |
| pay_pending_proof_on | true | | pay.php |
| pay_provider_autoconfirm_on | true | Y | i/payauto.php |
| pay_two_step_on | false | | i/paymentrisk.php |
| payment_gateway (getString) | '' | | i/payadapter.php |
| ticket_live_code_on | true | | i/paymentrisk.php |
| upi_link_bankqr_on | false | | i/helpers.php, i/upilinkcheck.php |

#### Auth / OTP / login (36)
| key | default | easy | file(s) |
|---|---|---|---|
| changepw_easy_needs_current_on | true | | a/change-password.php |
| changepw_rate_limit_on | true | | a/change-password.php |
| cod_otp_on | false | | i/codotp.php |
| code_login_wa_on | false | | i/codelogin.php |
| default_pw_nudge_on | true | | a/_guard.php |
| fb_login_on | false | | i/fblogin.php |
| geo_cf_header_on | false | | i/loginevents.php |
| login_code_first_on | true | | i/codelogin.php |
| login_default_pw_on | true | | i/easylogin.php |
| login_easy_on | true | | i/easylogin.php |
| login_lock_by_account_on | true | | i/easylogin.php |
| login_mobile_first_on | false | Y | a/login-requests.php, i/codelogin.php, i/onedoor.php |
| login_mode_cards_on | true | Y | a/login.php |
| login_one_door_hi_on | true | | i/notify.php, i/onedoor.php |
| login_one_door_on | true | | i/auth.php |
| login_password_free_on | false | | a/otp.php, i/auth.php |
| login_password_link_on | false | | a/login.php |
| login_phone_id_on | true | Y | i/auth.php |
| otp_aisensy_on | true | | a/otp.php, i/otpservice.php |
| otp_bot_code_on | true | | a/otp.php, i/waverify.php, index.php |
| otp_channel_order (getString) | '' / `OtpService::DEFAULT_ORDER` = 'aisensy,meta,free' | | a/otp.php, i/otpservice.php |
| otp_customer_on | true | | i/otpservice.php |
| otp_expiry_min (getInt) | 5 | | i/otpservice.php |
| otp_fail_open | true | | a/otp.php, i/auth.php |
| otp_global_daily_cap (getInt) | 800 | | api/otp.php, api/staff-apply.php, i/codotp.php, i/fbmessenger.php, i/teamportal.php |
| otp_global_hourly_cap (getInt) | 150 | | same 5 files |
| otp_on | false | | i/otpservice.php |
| otp_staff_on | true | | i/otpservice.php |
| otp_test_phones (getString) | '' | | i/otpservice.php |
| otp_trust_days (getInt) | 0 | | i/trusteddevices.php |
| otp_trust_skips_2fa | false | | a/otp.php, i/auth.php |
| quick_unlock_on | true | | i/quickunlock.php |
| staff_credentials_lock_on | true | Y | i/auth.php |
| twofa_off_needs_pw_on | true | | a/change-password.php |
| wa_auth_otp_on | true | | a/login-requests.php, a/otp.php, i/otpservice.php, i/waauthotp.php |
| wa_edit_otp_on | true | | i/waedit.php |

#### WhatsApp / notify / alerts (147)
| key | default | easy | file(s) |
|---|---|---|---|
| whatsapp_driver (getString) | 'click_to_chat' (some callers use '') | | a/api/wa-send.php, a/quick-ticket.php, a/settings.php, a/wa-compose.php, cron/wa-reminders.php, cron/whatsapp-retry.php, i/aitools.php, i/dayaccount.php, i/notify.php, i/quickticket.php, i/wamarketing.php |
| aisensy_auto_on | true | | i/aisensyauto.php |
| aisensy_notices_on | true | | whatsapp/aisensy.php |
| alert_bus_on | true | | a/alert-settings.php, a/_guard.php, i/alertbus.php |
| alert_gps_escalate_on | true | | i/adminalerts.php |
| alert_online_booking_on | true | | i/adminalerts.php |
| alert_proof_waiting_on | true | | i/adminalerts.php |
| alert_push_on | true | | a/alert-settings.php, a/phone-setup.php, api/alert-push.php, i/alertbus.php |
| alert_ring_nonstop_on | false | | i/alertbus.php |
| alert_ring_on | true | | a/alert-settings.php, a/_guard.php, i/alertbus.php |
| alert_ring_tone_files_on | false | | a/alert-settings.php, i/alertbus.php |
| alert_wa_on | false | | a/alert-settings.php, i/alertbus.php |
| alert_whatsapp_on | false | | a/notifications.php, i/adminalerts.php |
| ap_wa_admin_on | true | | i/agentpro-wa.php |
| ap_wa_answer_first_on | true | | i/agentpro-wa.php |
| ap_wa_cloud_fallback_on | true | | i/agentpro-wa.php |
| ap_wa_edit_yield_on | true | | i/agentpro-wa.php |
| ap_wa_honest_fallback_on | true | | i/agentpro-wa.php |
| ap_wa_on | true | | i/agentpro-wa.php, whatsapp/webhook.php |
| board_1h_on | true | | i/journeynotify.php |
| booking_channel_messenger_on | true | | i/wabooking.php |
| bus_swap_notify_on | true | | i/busswap.php |
| crew_alerts_on | true | | i/crewinbox.php |
| day_acct_form_wa_on | true | | i/dayaccount.php |
| day_acct_wa_on | true | | i/dayaccount.php |
| desk_resend_email_on | false | | i/desktools.php |
| desk_resend_sms_on | false | | i/desktools.php |
| fb_comment_ai_on | false | | i/fbcomments.php |
| fb_comments_on | false | | i/fbcomments.php |
| fb_msgr_form_on | false | Y | i/fbmessenger.php |
| fb_msgr_on | false | | a/facebook.php, i/aihub.php, i/fbmessenger.php |
| hold_expiry_notice_on | false | | a/smart-rules.php, i/holdrelease.php |
| journey_border_on | true | | i/journeynotify.php |
| journey_drop_on | true | | i/journeynotify.php |
| journey_halt_on | true | | i/journeynotify.php |
| journey_late_on | true | | i/journeynotify.php |
| journey_night_silent_on | true | | i/journeynotify.php |
| journey_notify_on | false | | i/journeynotify.php |
| journey_started_on | true | | i/journeynotify.php |
| journey_wa_fallback_on | true | | i/journeynotify.php |
| new_ticket_alert_on | true | | a/_guard.php |
| promo_push_on | false | | i/promopush.php |
| push_host_check_on | true | | i/alertbus.php, i/webpush.php |
| reminder_map_link_on | true | | i/tripnotify.php |
| reminder_retry_on | true | | i/tripnotify.php |
| seat_status_wa_on | false | | i/events.php, i/seatstatuspng.php |
| seller_day_push_on | true | | i/sellerday.php |
| seller_day_wa_on | true | | i/agentpro-wa.php, i/sellerday.php |
| staffmsg_attach_on | true | | a/staff-chat.php, i/staffmsg.php |
| staffmsg_on | true | | i/staffmsg.php |
| staffmsg_push_on | true | | a/api/push.php, a/staff-chat.php, i/staffmsg.php |
| staffmsg_wa_nudge_on | false | | i/staffmsg.php |
| trip_alert_agents_on | false | | i/tripevents.php |
| trip_announce_on | true | | i/journeynotify.php |
| viasocket_on | false | | a/viasocket.php, i/viasocket.php |
| viasocket_pii_on | true | | i/viasocket.php |
| voice_remind_customer_on | false | | i/voicefeed.php |
| voice_remind_on | false | | i/voicefeed.php |
| voice_remind_staff_on | false | | i/voicefeed.php |
| wa_agent_on | false | | a/wa-manager.php, i/aiagent.php, i/wabot.php |
| wa_agent_settle_cod_on | false | | i/aitools.php |
| wa_agent_ticket_copy_on | true | | i/notify.php |
| wa_answer_first_on | true | | i/waanswer.php, i/wafaq.php |
| wa_auto_cheapest_on | false | | a/wa-manager.php, i/waroute.php |
| wa_auto_sender_guard_on | true | | i/waanswer.php |
| wa_billing_hold_on | true | | i/wahealth.php |
| wa_book_combo_on | true | | a/wa-manager.php, i/wabooking.php, i/wafaq.php |
| wa_booking_on | true | | a/wa-manager.php, i/wabooking.php, i/wafaq.php |
| wa_bulk_on | false | | i/aitools.php, i/wabot.php, i/wabulk.php, i/walogin.php, i/waorder.php |
| wa_buttons_on | true | | i/waagentroute.php, whatsapp/webhook.php |
| wa_change_words_on | true | | i/wabot.php, i/waedit.php |
| wa_cloud_fallback_on | true | | i/wasend.php |
| wa_cod_pay_link_on | true in one file, false in the other | | i/wabooking.php, i/wabot.php |
| wa_confirm_super_only_on | true | | i/aitools.php |
| wa_customer_words_on | true | Y | i/wabot.php |
| wa_dir_ceo_public_on | true | | i/aiagent.php, i/wadirectory.php |
| wa_directory_on | true | | i/aiagent.php, i/aitools.php, i/wadirectory.php |
| wa_draft_only_bookings_on | true | | i/wabot.php |
| wa_driver_phone_on | true | | i/walocal.php |
| wa_fail_alert_on | true | | cron/wa-fail-alert.php |
| wa_faq_on | false | | i/wafaq.php |
| wa_find_resend_on | true | Y | i/wabot.php |
| wa_flow_on | false | Y | i/waflow.php |
| wa_free_window_guard_on | true | | i/wahealth.php |
| wa_good_morning_on | true | | i/waagentroute.php |
| wa_good_morning_tpl_on | false | | i/waagentroute.php |
| wa_group_correct_on | false | | i/wagroup.php |
| wa_group_reply_on | false | | i/wagroup.php |
| wa_habits_on | true | | i/wahabit.php |
| wa_handoff_msg_on | false | | i/wainbox.php |
| wa_hi_queue_on | true | | i/waqueue.php |
| wa_human_ask_on | true | | i/waanswer.php |
| wa_inbound_replay_on | true | | a/wa-manager.php, cron/wa-inbound.php |
| wa_inbox_promo_link_on | false | | i/wainbox.php |
| wa_keepalive_on | true | | i/wakeepalive.php |
| wa_local_brain_on | true | | i/wabot.php, i/walocal.php |
| wa_login_on | false | | a/ai-activity.php, i/aiagent.php, i/aitools.php, i/wabot.php, i/walogin.php |
| wa_lookup_on | true | | i/aitools.php, i/walookup.php |
| wa_marketing_on | false | | i/aitools.php, i/wabot.php, i/wamarketing.php, whatsapp/webhook.php |
| wa_memory_on | false | | i/wamemory.php |
| wa_meta_health_on | true | | i/wahealth.php |
| wa_meta_templates_on | false | | cron/whatsapp-retry.php, i/waroute.php |
| wa_nepal_no_upi_qr_on | true | | i/aitools.php, i/payqr.php |
| wa_noreply_alert_on | false | | cron/wa-inbound.php |
| wa_np_journey_on | true | | i/notify.php |
| wa_np_saver_on | true | | i/waroute.php |
| wa_office_ask_on | true | | i/waoffice.php |
| wa_office_ask_verify_on | false | | i/waoffice.php |
| wa_office_words_on | true | Y | i/wabot.php, i/waoffice.php |
| wa_onboard_on | false | | a/wa-inbox.php, i/waonboard.php |
| wa_ops_docs_on | false | | a/company-docs.php, i/companydocs.php |
| wa_ops_handoff_on | false | | i/aihandoff.php |
| wa_ops_media_on | false | | i/wamedia.php |
| wa_ops_stepup_on | false | | i/aiverify.php |
| wa_ops_voice_on | false | | i/wamedia.php |
| wa_order_menu_on | true | | i/wabot.php, i/wafaq.php |
| wa_order_staff_on | true | | i/wabot.php, whatsapp/webhook.php |
| wa_pay_cta_on | true | Y | i/notify.php, i/wabooking.php |
| wa_pay_nudge_on | false | | i/wapaynudge.php |
| wa_pay_ocr_on | false | | a/wa-inbox.php, i/wapayproof.php |
| wa_pay_text_on | true | | i/wapayproof.php |
| wa_pickup_map_link_on | true | | i/notify.php |
| wa_pnr_last4_on | true | | i/walookup.php |
| wa_queue_meta_on | true | Y | i/waqueue.php |
| wa_reply_pdf_doc_on | true | Y | whatsapp/webhook.php |
| wa_report_chart_on | false in 2 files, true in 1 | | i/officereport.php, i/wafaq.php, i/walocal.php |
| wa_review_on | false | | i/wareview.php |
| wa_route_admin_tpl_on | false | | i/waagentroute.php |
| wa_route_on | true | | a/wa-manager.php, i/waagentroute.php |
| wa_saver_all_on | false | | i/waroute.php |
| wa_seat_photo_on | false | | i/wabooking.php, i/wafaq.php, i/walocal.php |
| wa_seller_copy_on | true | | i/waqueue.php |
| wa_seller_template_on | true | | i/waqueue.php |
| wa_stmt_pdf_doc_on | true | Y | i/agentpro-wa.php |
| wa_teach_on | true | | i/wateach.php |
| wa_thread_block_on | true | | i/wahealth.php |
| wa_ticket_alt_on | true | Y | i/notify.php, i/waqueue.php |
| wa_ticket_buttons_on | true | | i/waedit.php |
| wa_ticket_rescue_on | true | | i/waroute.php |
| wa_ticket_text_fix_on | true | | i/wasend.php |
| wa_ticket_word_link_on | true | Y | i/wabot.php |
| wa_tpl_meta_on | true | Y | i/watplmeta.php |
| wa_typing_on | false | | whatsapp/webhook.php |
| wa_vault_on | true | | i/wavault.php |
| wa_voice_on | false | | i/wavoice.php |
| wa_welcome_menu_on | true | | i/wabot.php |
| wam_on | true | | i/msgledger.php |

#### Agent (21)
| key | default | easy | file(s) |
|---|---|---|---|
| agent_chalani_on | true | | a/manifest.php |
| agent_credit_block_on | true | | i/agentcredit.php |
| agent_credit_parent_hold_on | true | | i/agentcredit.php |
| agent_earn_preview_on | false | | a/api/agent-earn.php |
| agent_earnings_on | false | | i/agentearnings.php |
| agent_followups_on | false | | a/agent.php |
| agent_home_on | true | | a/agent-home.php, a/agent.php |
| agent_leads_on | false | | i/agentleads.php |
| agent_list_verified_first_on | true | | a/agents.php, a/people.php |
| agent_loc_on | true | | i/stafflocation.php |
| agent_loc_trail_on | true | | i/stafflocation.php |
| agent_pay_card_on | true | | a/agent-home.php |
| agent_payout_tell_on | false | | i/agentearnings.php |
| agent_payouts_page_on | false | | a/agent-earnings.php, a/agent-payouts.php, a/_ah-card-20-payout.php, i/agentearnings.php |
| agent_subagent_office_approve_on | true | | a/agent.php |
| ap_deposit_legacy_on | false | | i/agentdeposits.php |
| ap_learn_on | true | | i/agentpro-learn.php |
| ap_ocr_on | true | | i/agentpro-docs.php |
| ap_practice_on | true | | cron/agentpro-practice.php |
| bus_control_agent_scope_on | true | | a/bus-control.php |
| np_agent_desk_on | false | Y | i/agentpro.php |

#### Driver / GPS / map / tracking (37)
| key | default | easy | file(s) |
|---|---|---|---|
| booking_geo_on | true | | i/bookgeo.php |
| driver_actions_on | true | | i/tripevents.php |
| driver_app_on | true | | i/livetrips.php |
| driver_auto_nav_on | true | | i/tripevents.php |
| driver_auto_trip_on | true | | i/livetrips.php |
| driver_battery_save_on | false | | api/driver.php |
| driver_busping_on | true | | api/driver.php |
| driver_clock_fix_on | true | | api/driver.php |
| driver_collect_on | true | | i/tripevents.php |
| driver_expense_on | true | | i/tripevents.php, i/tripexpense.php |
| driver_gzip_in_on | false | | api/driver.php, i/response.php |
| driver_list_on | true | Y | i/driverlist.php |
| driver_net_backoff_on | false | | api/driver.php |
| driver_sos_whatsapp_on | true | | i/tripevents.php |
| driver_update_card_on | false | | api/driver.php |
| eta_alert_on | false | | i/etaalerts.php, i/notify.php |
| eta_depart_guard_on | true | | i/etaalerts.php |
| eta_learned_on | false | Y | i/etaalerts.php |
| eta_push_steps_on | false | | i/etaalerts.php |
| geo_direction_on | true | | i/smartbook.php |
| geo_shadow_on | true | | i/tripgeo.php |
| gps_parked_keep_on | true | | i/gpstrackers.php, i/livetrips.php |
| gps_trackers_on | true | | i/gpstrackers.php |
| map_hide_placeholder_buses_on | true | | i/navlive.php |
| map_public_feed_on | true | | i/navlive.php |
| map_satellite_on | true | | api/nav-offices.php, i/counterdesk.php, i/locationmaps.php, i/trackmap.php |
| map_track_links_on | true | | i/navlive.php, i/whereis.php |
| place_directions_on | false | | i/sitefacts.php, index.php |
| road_line_auto_on | true | | cron/road-line.php |
| stop_learn_on | true | Y | i/stoptiming.php |
| track_actual_on | true | | i/whereis.php |
| track_delay_why_on | true | | i/whereis.php |
| track_push_on | true | | i/navlive.php |
| track_simple_on | true | | track.php |
| track_simple_pics_on | true | | track.php |
| track_walk_on | true | | i/trackmap.php |
| trip_expenses_on | true | | i/tripexpense.php |

#### Admin / ops: chalani, counter, staff (48)
| key | default | easy | file(s) |
|---|---|---|---|
| admin_brand_font_on | true | | a/_guard.php |
| admin_fast_nav_on | true | Y | a/_guard.php |
| backup_offsite_on | false | | i/offsitebackup.php |
| branch_cash_alert_on | true | | i/branchcash.php |
| branch_cash_on | true | | i/branchcash.php |
| bus_swap_v2_on | true | | i/busswap.php |
| chalani_bs_date_on | true | | i/chalanipng.php |
| chalani_counter_totals_on | true | | i/chalanistrip.php |
| chalani_crew_on | true | Y | i/opshub.php |
| chalani_dl_redraw_on | true | | download-chalan.php |
| chalani_export_perm_on | true | Y | i/chalanistrip.php |
| chalani_link_agent_block_on | true | | a/bus-control.php, i/opshub.php |
| chalani_live_poll_on | true | | i/chalanistrip.php |
| chalani_money_strip_on | true | Y | i/chalanistrip.php |
| chalani_png_v20_on | true | | i/chalanipng.php |
| chalani_public_on | true | | i/opshub.php |
| chalani_thermal_on | true | | i/chalanistrip.php |
| counter_day_close_on | true | Y | i/countershift.php |
| counter_day_report_on | true | Y | cron/office-report.php, i/sellerday.php |
| counter_form_bot_on | true | | i/counterform.php, i/dayaccount.php |
| counter_form_link_autofill_on | true | | i/counterform.php |
| counter_form_link_on | true | | i/counterform.php |
| counter_form_on | true | | i/counterform.php |
| counter_shift_on | false | | i/countershift.php |
| data_audit_on | true | | cron/data-audit.php |
| data_retention_on | false | | a/wa-inbox.php, cron/rotate.php |
| day_acct_on | true | | i/dayaccount.php |
| day_acct_receipt_on | true | | i/dayaccount.php |
| day_acct_remind_on | true | | i/dayaccount.php |
| day_acct_report_on | true | | i/dayaccount.php |
| desk_day_clerk_on | true | | a/desk-day.php, a/nepal-counter.php |
| helpdesk_on | true | | i/helpdesk.php |
| office_report_on | false | | cron/office-report.php |
| payslip_reports_gate_on | true | | a/payslip.php |
| phone_setup_on | true | | a/phone-setup.php |
| pickup_call_escalate_on | true | | i/pickupcalls.php |
| pickup_call_office_fallback_on | true | | i/pickupcalls.php |
| pickup_call_on | true | | a/pickup-calls.php, i/pickupcalls.php |
| pickup_call_pax_push_on | true | | i/pickupcalls.php |
| seller_day_numbers_on | true | | i/sellerday.php |
| seller_day_report_on | true | Y | i/sellerday.php |
| staff_apply_on | true | | i/staffapplications.php |
| staff_avatar_on | true | Y | i/staffavatar.php |
| staff_biometric_on | false | | i/staffapplications.php |
| staff_boot_scene_on | true | | a/_guard.php |
| staff_phone_min_on | true | | a/smartbook.php, a/_guard.php |
| staff_problem_report_on | true | | a/report-problem.php, a/_guard.php |
| ticket_requests_on | true | | i/ticketrequests.php |

#### API / caching (5)
| key | default | easy | file(s) |
|---|---|---|---|
| api_early_unlock_on | false | | api/my-bookings.php, api/search.php |
| api_etag_on | false | | i/httpcache.php |
| api_retry_after_on | false | | i/security.php |
| api_stateless_on | false | | i/bootstrap.php |
| events_beacon_on | true | | api/events.php |

#### AI (20)
| key | default | easy | file(s) |
|---|---|---|---|
| ai_answer_asked_rule_on | true | | i/aiagent.php, i/aiprompt.php |
| ai_bot_on | true | | i/ticketbot.php |
| ai_cancel_request_all_on | true | | i/aitools.php |
| ai_change_wa_on | false | | i/aiops.php |
| ai_claude_cache_on | true | | a/ai-center.php, i/aiagent.php, i/aibrain.php |
| ai_governor_on | true | | i/aigovernor.php |
| ai_kb_on | false | | a/ai-knowledge.php, i/aiagent.php, i/aiknowledge.php, i/ailearn.php, i/aitools.php, i/wafaq.php |
| ai_learn_on | true | | a/ai-marketing.php, i/ailearn.php |
| ai_local_backup_on | true | Y | i/aiagent.php, i/aihub.php |
| ai_master_prompt_on | false | | i/aimaster.php |
| ai_name_guess_on | true | | i/nameguess.php |
| ai_review_on | true | Y | a/ai-center.php, i/aireview.php |
| ai_teach_on | true | | i/aiteach.php |
| ai_travel_guide_on | false | | a/travel-places.php, api/ai-chat.php, i/aiagent.php, i/travelhelp.php |
| ai_trip_delay_on | false | | i/aiops.php |
| ai_web_agent_on | false in 2 files, true in 1 | | a/ai-copilot.php, i/aiagent.php, index.php |
| ai_web_research_on | false | | a/ai-center.php, i/aiagent.php |
| ap_ai_on | false | | a/ai-local.php, i/agentpro-ai.php |
| brain_digest_on | true | | cron/brain-digest.php |
| brain_on | true | | i/ticketbrain.php |

#### Other: site, app shell, marketing (26)
| key | default | file(s) |
|---|---|---|
| app_boot_bus_on | true | index.php |
| app_boot_v2_on | false | index.php |
| app_perm_card_on | true | index.php |
| festival_cal_on | false | i/festivals.php, i/mkautopilot.php, i/promostrip.php |
| festival_theme_on | false | a/themes.php, i/themetokens.php, index.php |
| friend_ref_on | false | i/friendref.php |
| home_bus_lines_on | true | i/sitefacts.php |
| home_office_incharge_on | true | i/contentpages.php, i/counterdesk.php |
| home_office_photo_fallback_on | true | i/counterdesk.php, i/sitefacts.php, track.php |
| home_office_photo_on | true | i/counterdesk.php, i/sitefacts.php, track.php |
| home_pickup_dedupe_on | true | i/sitefacts.php |
| home_pickup_maps_on | true | i/sitefacts.php |
| home_staff_list_on | true | api/staff-list.php |
| install_guide_v2_on | false | index.php |
| mk_touch_guard_on | false | i/mktouch.php |
| motion_countup_on | false | a/agent-home.php |
| np_journey_steps_on | true | i/travelguide.php |
| office_brand_title_on | true | i/sitefacts.php, travel-info.php |
| offline_callback_on | false | index.php |
| offline_queue_on | false | i/offlinequeue.php |
| promo_prefs_on | false | api/promo-prefs.php |
| promo_strip_on | false | i/promostrip.php |
| site_minimal_on | true | index.php |
| social_publish_on | false | i/socialposts.php |
| travel_npj_only_on | true | i/travelguide.php |
| travel_onward_on | true | i/travelguide.php |

None of the "Other" keys is on easy-settings.

Also read by v2 (added on this branch, default off): `api_v2_on`, `api_v2_auth_on`, `api_v2_home_on` (see `api/v2/routes.php`).

Not on `admin/easy-settings.php`: `otp_on`, `login_password_free_on`, `otp_*`, `wa_auth_otp_on`, `whatsapp_driver`, `payment_gateway`, `api_etag_on`, `api_stateless_on`, `bankmail_on`, `aisensy_auto_on`, `wa_saver_all_on`, `wa_np_saver_on`.

**Outbound send chokepoints** (for a future send kill switch; `SHG_SEND_DISABLED` does not exist yet): `Notify::whatsapp()` (`includes/notify.php:395`; "skipped" rows at :412/:433/:563 via `logMessage()` :2600), `Notify::email()` :93, `Notify::sms()` :2056, `WaSend::fallback()` :645 / `process()` :916 / `graph()` :1228, `WaAuthOtp::send()` :230 / `graph()` :74, `AiSensyAPI::postNow()` :405 / `request()` :1402, `waGraphPost()` (`whatsapp/api.php:152`), `gupshupPost()` (`whatsapp/gupshup.php:81`).

## 7. Retire-later list and notes worth flagging

### 7.1 Retire-later (8)

| file | reason |
|---|---|
| `api/agreement-doccheck.php` | No caller found in agreements/, assets/js or anywhere outside api/ (apply.html uses agreement-docread.php; agreement-apply.php re-runs DocVerify itself in strict mode). Looks orphaned. |
| `api/ai-proxy.php` | Superseded by ai-chat.php (same widget, tool-capable agent); only remaining caller is the 'old path' fallback in assets/js/16-lazy.js:1817 for a MISS. Retire once the widget stops falling back. |
| `api/application-import.php` | Only caller is assets/js/application-import.js, which no page/HTML loads (grep finds no include); costly AI path appears unused. |
| `api/eta.php` | No client calls it any more. assets/js/16-lazy.js:130 says the banner moved to /api/whereis.php (per ticket); the only other caller is tests/map0-wave0-test.php. EtaAlerts stays in use through the cron and whereis |
| `api/my-application.php` | No caller found anywhere in the worktree (php/js/html grep for 'my-application' only hits itself); ApplyEdit is also used by api/staff-apply.php, which likely superseded it. Confirm the live apply form does not call it before removing. |
| `api/team-card-send.php` | No caller found: admin/id-card.php and approve hooks call CardDelivery::send directly. Also catch-all returns $e-&gt;getMessage() with 500 (leaks internals) instead of Response::serverError. |
| `api/team-face-login.php` | Tombstone that always answers 410; team-face.js (its only caller) is not loaded by any page. |
| `api/team-services.php` | Stub with no caller; TeamServices::submit always throws (no provider adapter), so the endpoint can never do work. |

### 7.2 Notes worth flagging

From the endpoint audit:

- `api/otp.php`: `verify` has no per-IP rate-limit bucket in the endpoint (only the `Auth::verifyOtp` per-identifier limit).
- `api/lock.php`: `releaseAll` bypasses the rate limit.
- `api/track.php`: no CSRF / method gate.
- `api/team-card-send.php`: catch-all returns `$e->getMessage()` with 500 instead of `Response::serverError`.
- `api/wa-verify.php`: leaks the exception message on 500.
- `api/kv.php`: mirrors `settings.mainFares` into `settings.main_fares` (duplicate source of truth).

Logins:

- Customer OTP key ignores the country: `issueOtp`/`verifyOtp` use the bare 10-digit phone (`api/otp.php:222,304`), so +91 and +977 twins share one code slot and one account.
- The trusted-device customer path calls `loginUser($phone,$name,$country)` with `proven=true` and the typed name (`api/otp.php:164`), so a trusted device can rename the account or change its country.
- `via_otp=true` for doors that did not prove WhatsApp: `openAdminWithoutPassword` uses `viaOtpFor($how)` (`auth.php:1711`), true for `easy` and `passkey`; `ApPasskey::startSession` passes it explicitly. `via_otp` lets change-password skip the old password.
- `APP_DEBUG` exposes codes: `api/otp.php:291` returns `debugCode`; `codelogin.php:639,955` stores the code in `$_SESSION['code_login']['debug']`.
- Defaults that open without the full factor: `otp_fail_open` (true, `auth.php:1482`), `customer_otp_skip` (true), `login_default_pw_on` (`FirstName@2026` for admins on the easy door and for drivers).
- Trusted-device checks rest only on the `shg_dev` cookie; staff `trustedNumberOnly` and the customer `device` action open a session with phone + cookie.
- `ApPasskey` calls private `Auth::finishAdminSession` via `ReflectionMethod` (`agentpro-passkey.php:180`); a signature change would silently break AgentPro passkey login.

Hosts:

- `sw.js:26` hard-codes `.network` instead of reading `staff_domain`.
- On the staff door `index.php:877-881` swaps only the manifest; theme-color, iOS title and `<title>` stay customer-branded.
- `enforceStaffDoor` skips POST and XHR, so a staff session can still be created or used on .in through POST `/admin/login.php`, `/admin/api/*` or `/api/*`.
- .network serves the customer SPA, the customer `robots.txt` and no noindex; it relies only on the canonical pointing to .in. `admin_header()` emits no robots meta.

For v2 wrappers:

- `Seats::schedule()` writes (`insertIgnore` into `schedules`); `availability()` reaches it when no `scheduleId` is given. `availabilityForSchedule()` is the purely read-only path.
- `availabilityCore` depends on the session token (`Auth::lockToken()`); under `SHG_STATELESS` the caller's own holds show as `locked` and `extra` stays null. `lock()`/`release()` need an explicit stable token when stateless; `lock()` also runs `expireLocks()` (a DELETE).
- The bootstrap must-change-password 403 gate (`bootstrap.php:316-346`) only covers scripts whose directory is exactly `ROOT_PATH/api`, so `api/v2/` is not covered by it.
- `api/_init.php` defines `SHG_APP` with no `defined()` guard: define `SHG_STATELESS` before requiring it, never `SHG_APP`.
- `api/driver.php` `me` and `busping` run `$runningTrip()`, which can end an off-duty trip and auto-start one, so neither is a pure read.
- `api/my-bookings.php` orders `upcoming` by `created_at`, not travel date, so its first row is not necessarily the next trip.
- Tables to check against the live DB: `fleet_trips` (referenced, defined nowhere), `wa_verify`, `agent_deposit_txns`, `trip_eta_alerts`.

## 8. How v2 maps onto this

From `api/v2/routes.php` (front controller `api/v2/index.php`, handlers in `api/v2/h/`). Master switch `api_v2_on`; extra switch per route where shown.

| v2 route | auth / switch | wraps (v1 code) |
|---|---|---|
| `GET /health` | public | `Database::scalar`, `OpsHub::onStaffHost` (system.php) |
| `GET /routes` | public | `routes` query + `Fare::dirFares`/`routeDir`, `Boarding::stopsFor` (like `api/timetable.php`) |
| `GET /stops` | public | `Boarding::bootLocations`, `Boarding::stopsFor`, `Boarding::allStopsFor(...,'drop')` |
| `GET /schedules` | public | schedules query + `Seats::availabilityForSchedule`, `Boarding::routeSellable` |
| `GET /seats` | public | `Seats::availability`, `SeatVersion::of`, `HoldRelease::lockMinutes` (= `api/seats.php`) |
| `GET /fares` | public | `Fare::board` |
| `GET /me` | any | session/bearer subject, `users` row, `CustomerProfile::verifiedUserId` |
| `GET /me/bookings` | customer | owner clause of `api/my-bookings.php` + `Auth::ownPnrs`, `BookingService::detail` |
| `GET /me/devices` | any / api_v2_auth_on | `TrustedDevices::listFor`, `trustDays` (like `api/devices.php`) |
| `DELETE /me/devices/{id}` | any / api_v2_auth_on | `TrustedDevices::revoke`, `ApiTokens::revokeDevice` |
| `POST /auth/otp/request` | public / api_v2_auth_on | staff: `Auth::agentLoginStart` or `otpDoorAccountsFor` + `issueOtp(agentOtpKey)` + `OtpService::deliver`; customer: `Auth::issueOtp` + `OtpService::deliver` (like `api/otp.php` `request`) |
| `POST /auth/otp/verify` | public / api_v2_auth_on | staff: `Auth::agentLoginVerify` or `verifyOtp` + `ApiTokens::issue`; customer: `Auth::verifyOtp`, `Auth::loginUser`, `CustomerProfile::markVerified`/`finishProven`, `TrustedDevices::trust`, `ApiTokens::issue` |
| `POST /auth/pick` | public / api_v2_auth_on | `Auth::agentLoginPick` or `kv_store` scope `v2_pick` + `otpDoorAccountsFor` |
| `POST /auth/pin` | public / api_v2_auth_on | `TrustedDevices::isTrusted`, `QuickUnlock::match`, `Auth::openAdminWithoutPassword` |
| `POST /auth/refresh` | public / api_v2_auth_on | `ApiTokens::refresh` (+ `admins`/`users` still-active check) |
| `POST /auth/logout` | any / api_v2_auth_on | `ApiTokens::revoke`, `Auth::adminLogout`, `Auth::logoutUser` |
| `GET /auth/accounts` | staff / api_v2_auth_on | `TeamPortal::intlFor`, `Auth::otpDoorAccountsFor` |
| `POST /auth/handoff` | staff / api_v2_auth_on | `ApiTokens::handoffCreate`, `OpsHub::staffBase` (new; no v1 equivalent) |
| `GET /auth/handoff/{code}` | public / api_v2_auth_on | `ApiTokens::handoffRedeem`, `Auth::openAdminWithoutPassword(...,'handoff')` |
| `GET /home` | any / api_v2_home_on | `HomeFeed::for` -> `TicketRequests::nextDeparture`, `AgentEarnings::span`/`commissionBetween`, `AgentWallet::netPosition`, `CounterShift::current`/`live`/`totals`, `TripEvents::nav`, `EtaAlerts::fixForTrip`/`stopEtas` |
| `GET /admin/today` | staff, perm dashboard.view / api_v2_home_on | `HomeFeed::office` -> `CommandCenter::revenue`, `ReportChart::data`, `AgentPro::counts`/`liveBuses`, `Health::summary` |
| `GET /driver/me` | driver | `api/driver.php` action `me`, run in-process with the v1 answer re-wrapped |
| `GET /driver/trip` | driver | `api/driver.php` action `trip` |
| `POST /driver/ping` | driver | `api/driver.php` action `ping` |
| `POST /driver/event` | driver | `api/driver.php` action `event` |

_Generated from the audit data (112 files); see section 2 for per-file detail._
