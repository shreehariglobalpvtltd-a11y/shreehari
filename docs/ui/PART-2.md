# Part 2 — customer app (S Hari Travel) · draft rev 1 (3 Dec 2026, Session B)

Status: **draft for the owner's "भाग 2 सुरु गर"**. Nothing here is built. Base = `release-20261202-cc2b` 30db2883.
Real data only: Gujarat (Surat … Nana Chiloda/Ahmedabad) ⇄ Rupaidiha/Nepalgunj, r2 out 13:00 / r7 back 18:00, bus GJ-02-T-5580,
money in ₹ with an `≈ NPR` estimate (`SHGSajilo.npr()`). Phone numbers come only from `FACTS` / `SHG_BOOT`.

## 0. Rules for every item below
- **Extend, never rebuild.** Every feature already exists in the classic SPA; Part 2 is a sajilo skin + shortcuts on top.
- **Switches:** master `sajilo_ui_on` (contract §1) AND one item switch, each a `settings` row, `is_public=1`, **default 0**,
  read as `S[k] === true || S[k] === 1 || S[k] === '1'` (37-motion.js pattern). Rows + admin toggles = **Requests → A**.
  OFF = the served page byte-identical to the base (diff in B's log), 0 extra bytes, 0 extra requests.
- **Files:** new customer renderers go in a new `assets/js/43-sajilo-cust.js` (≤ 15 KB raw) and `assets/css/sajilo-cust.css`
  (≤ 8 KB raw) — `sajilo.css` is already 11,973 B of its 12 KB budget and `41-sajilo.js` 8,982 B of 15 KB. Both tags sit inside
  `<!--sajilo-->…<!--/sajilo-->` in `app.template.html`; if loaded late they need `AssetPipe::LAZY` (**Requests → A**).
- ES5 IIFE, kit only (`SHGSajilo.h/t/add/money/npr/cta/sheet/toast/seatGrid/steps`), no `innerHTML` with data, strings in a
  `{ne,hi,en}` table inside 43 (never `04-i18n.js`), transform/opacity animation only, `data-motion="reduced"` +
  `prefers-reduced-motion` = no movement. One saffron `.sj-cta` per screen, text on saffron = `--sj-on-accent`.
- Images: real bus + logo only — `assets/img/hd/bus-cutout*.webp`, `assets/img/bus-shg-sm.webp`, `assets/img/logo-mark*.webp`.
- **Refund / cancel = a request button + its status only.** The owner settles by hand. Sajilo never calls a path that
  cancels or refunds by itself (see open issue O1: today `07-checkout.js:2347-2356` posts `/cancel.php` →
  `BookingService::cancel` with refund-slab math).
- **Never queue a paid booking offline** (no Background Sync, no IndexedDB/localStorage copy of a sale body, `sw.js` never
  caches `/api/`). Offline = the CTA is disabled with "नेटवर्क छैन — टिकट बनेको छैन, पैसा नतिर्नुहोस्".

### Common acceptance (every item)
360×740 and 320×640 · light / dark / AMOLED · `ne` + `en` (+ `hi` spot check) · `scrollWidth <= innerWidth` on each route ·
no `{placeholder}` in `document.body.innerText` · touch ≥ 44 px, text ≥ 14 px, WCAG AA (`python tests/fx1-contrast-check.py`
with any new pair added) · LCP < 2.5 s on DevTools "Fast 4G" + 4× CPU, CLS < 0.1 (PerformanceObserver in the preview, SW
unregistered + caches cleared) · budgets above · the Part 1 must-pass list (prompt) + new `tests/sajilo2-*.{php,js}` ·
switch OFF diff = identical.

---

## 1. 10-second booking · "छिटो टिकट · 10 सेकेन्डमा"
**Today.** The one-click customer card already exists: `assets/js/05-router.js:1690-1700` calls
`api/quick-ticket.php` `customer_plan` (read-only, next catchable bus / pickup / seat / fare, default pickup
`quick_ticket_customer_boarding`, verified passenger's own history fills blanks) and `:1899` `customer_sell` with `expect{}`
(drifted plan → `409 plan_changed`). Same `BookingService::create()` as checkout (`app.template.html:1769-1771`, `:2540-2542`).
Server switch `quick_ticket_customer_on` (default 1), buckets 240/300 s plan, 12/300 s sell. SmartBook one-card
(`27-smartbook.js`, `smartbook.php` at `:92`) stays the staff/full path.

**Plan (3 taps for a returning passenger).**
1. Home card (sajilo customer home) already holds the plan from one `customer_plan` on view: "Surat → Rupaidiha · आज 13:00 ·
   S Hari Parking · ₹X ≈ NPR Y". Direction chips "Gujarat → Rupaidiha" / "Rupaidiha → Gujarat", date chips आज / भोलि / मिति.
2. "कति जना?" chips 1-4 (re-plan on tap, debounced 300 ms; skeleton, no spinner). Name + mobile prefilled from the verified
   session / `shg_cust_contact`; country chip 🇮🇳/🇳🇵 decides where the WhatsApp ticket goes.
3. CTA "टिकट पक्का गर्नुहोस् · 2 सिट · ₹X" → `customer_sell` with `expect` = what the card showed. `409` → re-plan + toast
   "भाडा/सिट बदलियो — फेरि हेर्नुहोस्". Response CONFIRMED → ticket screen (`#/ticket/<PNR>`); PENDING → pay (item 3).
   Pay-at-counter vs pay-now is the **server's** answer (`allow_cod`, Nepal = Fonepay QR) — JS never decides.
- "सिट आफैं छान्ने" link → the classic `#/seats` flow (item 2), never a second seat engine.
- Undo stays the server's `customer_undo` (free, unpaid only, inside `quick_ticket_undo_min`); paid tickets → request only.

**Measure** (no new library): `performance.mark('sj2:book:0')` on the card's first tap, `…:1` when the ticket screen paints;
taps counted in the same object. Ship the two numbers + `ok|409|err` through an existing event sink if one accepts custom
names (`27-smartbook.js:114` uses `events.php`), else **Requests → A** (`POST /api/v2/metrics`, no personal data).
Targets: returning verified passenger median ≤ 10 s / ≤ 3 taps; new passenger ≤ 25 s; 409 rate < 2 %; sell errors < 1 %.

- **Files B:** `43-sajilo-cust.js` (card + sheet), `sajilo-cust.css`, `app.template.html` (sajilo block), `index.php` (boot line).
- **Requests → A:** `sj2_book10_on` row; metrics sink; `customer_plan` to return `free`/`total` for the badge (if missing).
- **Switch:** `sj2_book10_on` (0).
- **Accept:** returning passenger books in ≤ 3 taps on `shari_test`; 409 path re-plans; offline → CTA disabled, no request
  queued; staff session never sees the card (server already refuses `customer_*` to selling staff).
- **Risks:** a stale plan sold → guarded by `expect` + 409; shared family phone shows another person's prefill → prefill only
  from a WhatsApp-verified session (server rule, 8 Oct 2026); rate bucket hit on carrier NAT → plan only on view + chip.

## 2. Animated seat map · "सिट छान्नुहोस्"
**Today.** `renderSeats()` `06-results.js:1142`; seat button `:1308-1350` with classes `seat slpr reserved bkd off xmode hold sel
fem pvt u-fem u-male`, `aria-pressed`, spoken label `seatAriaText()` `:824`. Floors: deck tabs + `shg:deckPref` `:629-660`,
labels A1–F6 तल्लो तला (1F) / A7–F12 माथिल्लो तला (2F) `seatLabel()` `:487`. Private cabin = bed pair (`cabinOfBedJS` `:508`,
`reservedSeatsForMode` `:545`); women-only / women-cabin berth (`femaleBookedSeats` `:381`, `unitGenderLocksFor` `:566`,
Seat AI `:688-868`). Holds `SeatLock` `05-router.js:2973`, live SSE `seat-events.php` (`:3251`). Animation today:
`app.css:823-824` `seatPop` (scale), `:728` `seatSuggestPulse`. `ds.css:222` `.sg-seat` transitions background-color (not used here).

**Plan — a skin, not a new map.** `html.sj2-seat` class + rules in `sajilo-cust.css` only:
- Pick: `transform: scale(.94)→1` 160 ms + a ✓ glyph fading in (`opacity`); unpick reverses. Existing colours stay.
- Floor switch 1F ⇄ 2F: outgoing block `opacity 0 + translateX(±12px)`, incoming the reverse, 200 ms; block heights reserved
  (`min-height` from the first paint) so CLS stays 0.
- Live change (SSE: someone else took a seat): only seats whose class **changed** animate — keep a `{id: classString}` map
  before re-render and add `.sj2-just` to the diff (fade to booked + 1 shake ≤ 3 px); no replay of the whole grid.
- Private / Sharing toggle "निजी केबिन · Private" / "साझा · Sharing": cabin pair outline via `::after` with opacity; 🔒 stays.
- Women-cabin berth "महिला केबिन": existing `fem`/`u-fem` colours + 👩 glyph (colour is never the only sign); a man/unknown
  passenger tapping it gets the existing rule message, animated as a toast, never a silent no-op.
- Seat AI suggestion: stagger 40 ms per seat, max 6, opacity only.
- Reduced motion: every rule above under `html:not([data-motion="reduced"])` and `@media (prefers-reduced-motion: no-preference)`.

- **Files B:** `sajilo-cust.css`, a ≤ 1 KB diff hook in `06-results.js` (class map before/after render), `app.template.html`.
- **Requests → A:** `sj2_seat_anim_on` row. No server change.
- **Switch:** `sj2_seat_anim_on` (0).
- **Accept:** 6-berth row still ≈ 42 px/berth at 360 (no new padding); counter wrapper `14-counter.js:1208-1210` unaffected;
  Performance panel shows no layout/paint from the animation (composited only); private + sharing + women rules identical to
  OFF (same `data-id`s chosen by Seat AI on `shari_test`); screen reader text unchanged.
- **Risks:** specificity fights (`views.css:4118` vs `:4039-4040`, rescued by `depth.css:1058`) — scope every rule under
  `html.sj2-seat #view-seats`; SSE bursts → throttle `.sj2-just` to one frame; low-end phones → `will-change` only while animating.

## 3. Pay animation · "भुक्तानी" (reuse pj5)
**Today.** `PayJourney` (`assets/js/payjourney.js`, `assets/css/payjourney.css`, `includes/payjourney.php`, one hook
`smartpay.php:469-470`) decorates `PaySheet` on the ONE pay page `/pay.php` — states open / confirm / ok / held / fail,
banks `np` "नेपाल QR (Fonepay)", `upi`, `icici`, `gibl`; switch `pay_journey_on` (ON on live since 1 Dec), `pay_journey_np_bank`,
demo `admin/pay-journey.php`. SPA checkout: one-page pay `07-checkout.js:444-463` (`pay_one_page_on`,
`pay_checkout_book_first_on`), UPI panel + per-app buttons `:1370-1387`, Nepal QR `:451`, `:1390-1401`; ticket pay link `:2831-2835`.
ICICI is still UAT → `payment_gateway` empty = QR only.

**Plan — no second pay screen.**
1. Book first (item 1 or checkout) → a 250 ms SPA "handoff" (`opacity` + the pj saffron stage, "सुरक्षित भुक्तानी पेज खुल्दैछ")
   → `/pay.php?pnr=…&k=…`; PayJourney does everything there (Fonepay QR for Nepal, UPI intent/QR for India).
2. Back to `#/ticket/<PNR>`: the existing ticket reveal (`ticket_magic_on`, `27-smartbook.js:3104`) — sajilo only adds a status
   chip "भुक्तानी जाँच हुँदैछ / पक्का भयो / अफिसले हेर्दैछ" from the server's pay state; JS never marks money paid.
3. "held" (bank has money, booking failed) shows "फेरि नतिर्नुहोस् — अफिसलाई सम्पर्क गर्नुहोस्" + the help link from `FACTS`.
4. Offline at any step → no request, no queue; the CTA says why.

- **Files B:** `43-sajilo-cust.js` (handoff + chip), `sajilo-cust.css`. Nothing in pay files (they are A's).
- **Requests → A:** `sj2_pay_anim_on` row; `/pay.php` return URL `#/ticket/<PNR>` (if not already); pay state on the
  `track.php` payload the ticket screen polls (`TicketPoll` `07-checkout.js:3336-3388`).
- **Switch:** `sj2_pay_anim_on` (0); `pay_journey_on` stays the owner's.
- **Accept:** `tests/pj1-pay-journey-test.php` + `tests/pay1-js-test.js` unchanged and green; no money state in localStorage;
  a 2nd tap on CTA while busy does nothing (`.is-busy`); Nepal booking never shows a card form, India never Fonepay.
- **Risks:** ICICI UAT shown to customers (never — QR only until owner saves production keys); double booking on back-button
  → server idempotency of the PNR; two animations stacking (handoff + pj) → handoff ends before navigation.

## 4. Tickets offline · "मेरा टिकट · नेट नभए पनि"
**Today.** `sw.js:56-66` `TICKET_CACHE = 'shg-tickets-v1'` — fixed name, spared in `activate` (`:230-231`); only the ticket
**image** `/download-ticket.php?img` (not PDF, not invoice) `:436-438`; key drops the HMAC `:441-449`; network-first, saved copy
after `TICKET_WAIT_MS` 4 s `:81`; `MAX_TICKETS` 10 `:82`; filled only by message `shg-cache-ticket` (`:760-781`, sent from
`11-pdf-ticket.js:495`); wiped on sign-out `shg-clear-tickets` (`:788`, `08-signin.js:37`). Tests: `tests/offline-ticket-test.js`,
`tests/speed1-sw-cache-test.js:297-310`, `tests/two-apps-test.php:84`.

**Gaps (to verify first, then fix).**
- G1: the **list** on `#/my` (`renderMyBookings()` `08-signin.js:1338`) comes from `my-bookings.php`; offline the passenger may
  see an empty list although the image is cached. Fix: sajilo "मेरा टिकट" card lists the cache's own keys
  (`caches.open('shg-tickets-v1').keys()` → PNRs) and opens the image as a blob — no new store of personal data.
- G2: a ticket is cached only when its screen ran `11-pdf-ticket.js`; a WhatsApp-link-only passenger has nothing. Fix: on the
  ticket screen show "नेट नभए पनि हेर्न सेभ गर्नुहोस्" (posts the same message, waits for `shg-ticket-cached`).
- G3: no "saved ✓ / last updated" badge — add from the cached response's `Date` header.
- Never cache PDF/invoice/API; never change the cache name (a rename deletes border tickets).

- **Files B:** `43-sajilo-cust.js`, `sajilo-cust.css`, `sw.js` only if a read-only `shg-list-tickets` message is needed
  (bump VERSION via `node deploy/bump-asset-ver.js`, never sed).
- **Requests → A:** `sj2_offline_tix_on` row.
- **Switch:** `sj2_offline_tix_on` (0).
- **Accept / test:** extend `tests/offline-ticket-test.js` (list from cache offline; badge; sign-out still wipes; cap 10);
  manual: book on `shari_test` → DevTools Offline → `#/my` shows the card and the image opens; deploy bump keeps it.
- **Risks:** shared counter phones (sign-out wipe must stay); storage eviction on low-disk phones (say "WhatsApp को टिकट पनि
  राख्नुहोस्"); a re-issued ticket → network-first already replaces it.

## 5. Live bus map · "बस कहाँ पुग्यो?"
**Today.** `openTrackMyBus()` `05-router.js:225-260` → keyed `track.php` (A's page) with `track-live.js` (`whereis.php` every
15 s; bar solid only when `progress.source = 'gps'`, striped "as per timetable" otherwise) and lazy `track-map.js` (road line
`api/track-map.php?part=line`, coach glides along the road, loaded only on "Show map"). Home live card `10-track.js:469-525`
(`nav-buses.php` every 20 s, only while visible + IntersectionObserver). `navigate.html`: MapLibre 4.7.1 self-hosted
(`/assets/vendor/…`, cdnjs fallback), own tiles `/navdata/tiles` via `shgt://` (`:1674-1695`), Valhalla; `:1790` "We have no
traffic data"; satellite (ArcGIS `:1722`) and DEM (`:1838`) are third-party.

**Plan.** Sajilo "Live बस" card on the customer home = the light `.sj-progress` strip (same as the driver screen): plate
GJ-02-T-5580, from → to, next stop + ETA, "३ मिनेट अघि" age, source label "GPS" or "समय तालिका अनुसार". Tap → `track.php`
(own ticket) or `navigate.html?to=` (place). **No map library in the SPA**, no tiles on home.
- Battery/data: poll only visible; 20 s with a fresh GPS fix, 60 s without, stop when `navigator.connection.saveData` or the
  tab hides; no `watchPosition` for passengers unless they press "मेरो ठाउँ".
- Honesty: no traffic colours, no "live" word without a fix younger than 2 min, ETA always "अनुमानित".
- **Files B:** `43-sajilo-cust.js`, `sajilo-cust.css`; `navigate.html` untouched in Part 2 (SHGMap is Part 5).
- **Requests → A:** `sj2_live_map_on` row; confirm `nav-buses.php` carries `age`, `next`, `source` (no passenger data).
- **Switch:** `sj2_live_map_on` (0).
- **Accept:** no request while hidden (Network panel); no fix → one honest line; 360/320 no overflow; LCP unchanged with the
  card below the fold; `tests/map0-wave0-test.php`, `tests/journey1-track-test.php` green.
- **Risks:** stale fix shown as live (age gate); third-party tiles on `navigate.html` leak location → keep them opt-in (as now).

## 6. Push + referral · "सूचना" · "साथीलाई बोलाउनुहोस्"
**Today.** `SHGPush` `17-pwa.js:444-568` (`subscribe(pnr)` → `/api/push.php`, needs `SHG_BOOT.push.on/key` from
`index.php:464-474` `WebPush::enabled()`); push handler `sw.js:794+`. Referral `40-promo.js` MK3 (`friend_ref_on`): `?fr=F…`
kept 30 days in `shg:fr`, claimed only after the WhatsApp code (`/api/friend-ref.php` claim/mine), share by `wa.me/?text=` +
`navigator.share`; offers strip MK2 (`promo_strip_on`), offer choices MK4 (`promo_prefs_on`, needs push).

**Plan.** Ask for notifications **only after a confirmed ticket** ("बस छुट्नु अघि सूचना पाउनुहोस्" — reminder, delay, ticket
ready), never on the first visit; offers only through MK4's explicit opt-in. Referral card after the trip / on the ticket
screen; reward text only from the server (`rewardText`), no amounts in JS; `?fr=` is never an agent code.
- **Files B:** `43-sajilo-cust.js` (placement), `17-pwa.js` / `40-promo.js` only to expose a render hook (no logic change).
- **Requests → A:** `sj2_push_ref_on` row; push topics per PNR (departure −2 h, delay > 30 min) in `includes/webpush.php`.
- **Switch:** `sj2_push_ref_on` (0); `friend_ref_on`, `promo_strip_on`, `promo_prefs_on` stay as they are.
- **Accept:** permission prompt never before a ticket; "denied" shows how to turn on, no nagging (once per PNR); TWA (S Hari
  Travel) receives a test push via `push.php` `test`; referral claim needs a verified number.
- **Risks:** OEM battery killers drop pushes (WhatsApp stays the main channel); spam feel → max 3 pushes per trip.

---

## Order and size
1 → 4 → 3 → 2 → 5 → 6 (booking speed and border-ticket safety first). Each item = its own release `sj2-N`, its own switch, owner
yes before live and a second yes before the switch goes ON. 43 + sajilo-cust.css measured after every item; if 43 passes
15 KB, split item 5/6 into a lazy `44-sajilo-live.js` (AssetPipe::LAZY, Requests → A).

## Requests → A (summary)
Switch rows `sj2_book10_on`, `sj2_seat_anim_on`, `sj2_pay_anim_on`, `sj2_offline_tix_on`, `sj2_live_map_on`, `sj2_push_ref_on`
(is_public=1, default 0, admin toggles) · metrics sink · `/pay.php` return to `#/ticket/<PNR>` + pay state on `track.php` ·
`nav-buses.php` fields · push topics · AssetPipe LAZY entries · **O1: a cancel/refund REQUEST path** (record + status, owner
settles) so the customer button never calls `BookingService::cancel` directly.

## Open issues
- O1: customer cancel today = `/cancel.php` → `BookingService::cancel` (refund slab, seat release). Owner rule says request +
  status only. Needs the owner's yes and A's request endpoint before any sajilo cancel button.
- O2: offline `#/my` list behaviour (G1) is inferred from code, not yet reproduced in the preview.
- O3: does `customer_sell` on a Nepal booking ever return pay-at-counter? Must match "Nepal sale = Fonepay QR only".
