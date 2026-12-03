# Sajilo UI contract — Session B ⇄ Session A (rev 2, 3 Dec 2026)

**Read it with:** `git show b-p1-20261202:docs/ui/SAJILO-CONTRACT.md`

Session B owns everything visible (`assets/css/sajilo.css`, `assets/js/41-sajilo.js`, `assets/js/42-sajilo-staff.js`,
`42-sajilo-quick.js`, `42-sajilo-driver.js`, `docs/ui/screens/*`). Session A owns the PHP hosts and the data. Nothing here changes a page while the switch is OFF.

## 1. The switch

| key | type | default | where |
|---|---|---|---|
| `sajilo_ui_on` | bool (`settings` row, `is_public=0`) | **OFF (0)** | A: add the row + admin toggle (Settings → "सजिलो UI"). |

- **Staff PHP hosts** read `Settings::getBool('sajilo_ui_on', false)`.
- **Customer SPA**: `index.php` (Session B) strips `<!--sajilo-->…<!--/sajilo-->` unless ON and only then sets
  `$boot['settings']['sajilo_ui_on'] = true`. OFF = the page is byte-identical to the base (proved by diff in B's log).
- Escape hatch while ON: `?classic=1` on any host page shows the old page (A's hosts honour it).

## 2. Host (done by Session A, `a-p1-20261202` 0c1c8af8)

`admin/_sajilo-host.php` is included with `$sjRole` set; it prints NOTHING while `sajilo_ui_on` is off or with `?classic=1`
(A's `tests/av1-sajilo-host-test.php` proves the old page is byte-identical). When ON it prints the `sajilo.css` link, `<div id="sjHome"
class="sj" data-role="…">`, `window.SJ_HOME = SajiloHome::build($sjRole)` inline (first paint needs no request), then
`41-sajilo.js` and `42-sajilo-staff.js` (defer) through `admin_asset_url()`.

| host page | `$sjRole` | note |
|---|---|---|
| `admin/home.php` | `agent` or `admin` | after the first `</style>` |
| `admin/agent-home.php` | `agent` | |
| `admin/smartbook.php` | `quick` | `admin/quick-ticket.php` only redirects here; A adds `main.wrap>#sjHome{order:0}` |
| `driver/index.php` | — | untouched: the page is DB-free. `api/driver.php` `me` carries `crew.sajiloUi = true` only while ON. The web driver skin is **Part 4** (B will ask A for the tags then). |

`42-sajilo-staff.js` mounts by itself on `DOMContentLoaded` and lazy-loads `42-sajilo-quick.js` / `42-sajilo-driver.js`
for those roles (section 5). Later refresh = `GET /api/v2/home` (cookie session, switch `api_v2_home_on`).

<details><summary>rev 1 snippet (superseded, kept for history)</summary>


Hosts: `admin/agent-home.php` (role `agent`), `admin/quick-ticket.php` (role `quick`), `admin/home.php` (role `admin` —
operations/office/admin/superadmin; an agent landing on home.php gets `agent`), `driver/index.php` (role `driver`).

```php
<?php
$sjOn = Settings::getBool('sajilo_ui_on', false) && empty($_GET['classic']);
if ($sjOn):
    $sjRole = 'agent';                       // 'agent' | 'quick' | 'admin' | 'driver'
    $sjData = SajiloHome::build($sjRole);    // A: the SAME array /api/v2/home returns for this session
?>
<link rel="stylesheet" href="<?= admin_asset_url('assets/css/sajilo.css') ?>">
<div id="sjHome" class="sj" data-role="<?= htmlspecialchars($sjRole, ENT_QUOTES, 'UTF-8') ?>"></div>
<script>window.SJ_HOME = <?= json_encode($sjData, JSON_UNESCAPED_UNICODE | JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT) ?>;</script>
<script src="<?= admin_asset_url('assets/js/41-sajilo.js') ?>" defer></script>
<script src="<?= admin_asset_url('assets/js/42-sajilo-staff.js') ?>" defer></script>
<?php else: ?>
  … the old page, unchanged …
<?php endif; ?>
```

- Put the `<link>` in `<head>` if the page has a head block; the `<div>` where the page body starts. The page's own top bar
  may stay; sajilo draws its own 4-item bottom nav, so hide RoleMenu's phone bar on that page while ON
  (`admin_bottom_bar_on` stays as it is for every other page).
- `42-sajilo-staff.js` mounts by itself on `DOMContentLoaded`: `SHGSajilo.mount(document.getElementById('sjHome'), role, window.SJ_HOME)`.
- The page needs **no other request** for first paint. Later refresh: `GET /api/v2/home` (cookie session) → same shape.
- CSP: the inline `window.SJ_HOME = …` uses the page's existing nonce/inline policy (same as other admin inline scripts).

</details>

## 3. The data (`window.SJ_HOME`)

**rev 2:** `SJ_HOME` = exactly the `/api/v2/home` `data` for this session (`HomeFeed::for()`, schemas `HomeAgent`, `HomeCounter`,
`HomeOffice`/`AdminToday`, `HomeDriver`, `BusToday` in `git show a-p1-20261202:docs/api-v2/openapi.yaml`, contract 1.1.0) plus
four page-only keys: `v: 1`, `sj_role`, `csrf` (token for `X-CSRF-Token`), `more: [{group, label, href, icon}]` (the RoleMenu
rows this person may open). Nullable extras A added for B: `code` (Agent ID), `npr_per_inr`, BusToday `total_seats` + `bus_no`,
HomeDriver `gps_age_s`, `stops[{name, done}]`, `progress`.

**A sends data only.** Tiles, nav, Nepali labels, to-do labels (by `key`), money/date formatting and which tile links where are
B's (`SHGSajilo.adapt()` in `42-sajilo-staff.js`, mapping table in section 5). `more` is also B's permission source: a tile, nav
item or search box whose page is not in `more` is not drawn.

Example (agent, from `docs/api-v2/examples/getHome.json` + page keys):

```json
{ "v": 1, "sj_role": "agent", "role": "agent", "name": "Ram Bahadur", "code": "SHG-0042", "npr_per_inr": 1.6,
  "wallet": { "commission": 1200, "cash": 4400, "net": 3200 },
  "today": { "commission": 450, "tickets": 3, "seats": 4, "sales": 8800 },
  "buses": [ { "schedule_id": 74629, "route_id": 2, "from": "Surat", "to": "Rupaidiha", "dep_time": "13:00:00",
               "delay_minutes": 0, "total_seats": 36, "bus_no": "GJ-02-T-5580", "seats_left": 32 } ],
  "csrf": "…", "more": [ { "group": "बुकिङ", "label": "सबै टिकट", "href": "/admin/bookings.php", "icon": "ticket" } ] }
```

Still wanted from A (nullable, ask again when needed): driver `speed_kmh`, `duty`, `sos_tel` (from FACTS/settings, never typed),
`bus_no`; Quick Ticket `seatNos` + forwarding `expect` on the staff `sell` (Part 3).

<details><summary>rev 1 display-shaped JSON (superseded; the renderers still accept it, the mocks used it first)</summary>


Every key is optional except `v` and `role`; a missing block is simply not drawn (or drawn as an empty state).
Money = **integer rupees (INR)**; the renderer formats `₹18,450` and adds `≈ NPR` using `currency.npr_per_inr`.
Text the server sends is shown as text (never as HTML). Dates `YYYY-MM-DD`, times `HH:MM` 24h (IST).

```json
{
  "v": 1,
  "role": "agent",
  "lang": "ne",
  "now": "2026-12-02T21:40:00+05:30",
  "csrf": "token-for-POSTs",
  "currency": { "code": "INR", "npr_per_inr": 1.6 },
  "user": { "name": "Ram Travels", "code": "SHG-0042", "role_label": "Agent", "initials": "RT" },

  "wallet": { "balance": 18450, "commission_today": 1240, "low": false,
              "href": "/admin/settlements.php" },
  "tiles": [
    { "key": "new_ticket", "icon": "🎫", "label_ne": "नयाँ टिकट", "label_en": "New ticket", "sub_ne": "३ step मा बुक", "href": "/admin/quick-ticket.php" },
    { "key": "my_tickets", "icon": "📋", "label_ne": "मेरा टिकट",  "label_en": "My tickets", "sub_ne": "आज 12 वटा", "href": "/admin/bookings.php?mine=1" },
    { "key": "wallet",     "icon": "💰", "label_ne": "पैसा / Wallet", "label_en": "Wallet", "sub_ne": "Top-up · Payout", "href": "/admin/settlements.php" },
    { "key": "scan",       "icon": "📷", "label_ne": "स्क्यान", "label_en": "Scan", "sub_ne": "QR टिकट जाँच", "href": "/admin/scan.php" }
  ],
  "buses": [
    { "trip_id": 812, "route_code": "r2", "from": "Surat", "to": "Rupaidiha", "date": "2026-12-02", "dep": "13:00",
      "bus_no": "GJ-02-T-5580", "free": 9, "total": 36, "state": "open" }
  ],

  "kpis": [
    { "key": "sales",  "label_ne": "बिक्री",        "label_en": "Sales",         "value": 240000, "format": "money", "prev": 214000 },
    { "key": "tickets","label_ne": "टिकट",          "label_en": "Tickets",       "value": 146,    "format": "int",   "prev": 137 },
    { "key": "buses",  "label_ne": "चलिरहेका बस",   "label_en": "Buses running", "value": 1, "of": 1, "format": "ratio", "note_ne": "० ढिला" },
    { "key": "agents", "label_ne": "Agent active",  "label_en": "Agents active", "value": 38,     "format": "int",   "note_ne": "५ नयाँ" }
  ],
  "todo": [
    { "id": "payouts", "text_ne": "Agent payout स्वीकृत", "text_en": "Approve agent payouts", "sub_ne": "४ वटा · ₹31,200",
      "href": "/admin/agent-payouts.php", "tone": "warn" }
  ],
  "search": { "action": "/admin/search.php", "param": "q", "placeholder_ne": "टिकट नं, मोबाइल वा Agent ID" },
  "nav": [
    { "key": "home", "icon": "🏠", "label_ne": "Home",  "href": "/admin/home.php" },
    { "key": "tickets", "icon": "🎫", "label_ne": "टिकट", "href": "/admin/quick-ticket.php" },
    { "key": "wallet", "icon": "💰", "label_ne": "Wallet", "href": "/admin/settlements.php" },
    { "key": "more", "icon": "☰", "label_ne": "थप", "href": "#more" }
  ],
  "more": [
    { "group_ne": "बुकिङ", "items": [ { "icon": "📋", "label_ne": "सबै टिकट", "label_en": "All bookings", "href": "/admin/bookings.php" } ] }
  ],

  "quick": {
    "routes": [ { "direction": "toNepal", "from": "Surat", "to": "Rupaidiha", "label_ne": "Gujarat → Rupaidiha" },
                { "direction": "toIndia", "from": "Rupaidiha", "to": "Surat", "label_ne": "Rupaidiha → Gujarat" } ],
    "dates": [ "2026-12-02", "2026-12-03" ],
    "max_date": "2027-01-31",
    "bus": { "name": "SHG Gandaki Sleeper", "dep": "13:00", "type_ne": "AC Sleeper" },
    "boarding": [ { "code": "SRT", "name": "Surat", "time": "13:00" } ],
    "seats": [ { "no": "A1", "state": "free", "price": 2000 }, { "no": "A2", "state": "booked" }, { "no": "L1", "state": "free", "ladies": true, "price": 2000 } ],
    "cols": 4,
    "api": "/api/quick-ticket.php",
    "plan_url": "/api/quick-ticket.php"
  },

  "driver": {
    "bus_no": "GJ-02-T-5580", "driver_name": "Hari B.", "route_ne": "Surat → Rupaidiha",
    "duty": "on", "gps": { "ok": true, "age_s": 12 }, "speed_kmh": 62,
    "next_stop": { "name": "Vadodara", "eta_min": 80 },
    "progress": 0.35,
    "stops": [ { "name": "Surat", "done": true }, { "name": "Vadodara", "done": false } ],
    "quick": [ { "key": "puncture", "icon": "🛞", "label_ne": "पंक्चर" }, { "key": "breakdown", "icon": "🔧", "label_ne": "बिग्रियो" },
               { "key": "police", "icon": "👮", "label_ne": "Police" }, { "key": "food", "icon": "🍛", "label_ne": "खाना" } ],
    "sos": { "tel": "<from FACTS / settings, never typed>" },
    "post_url": "/api/driver.php"
  },

  "mock": false
}
```

</details>

### Rules both sides keep
- **No seat or fare logic in JS.** Live: seat states come from the existing `api/seats.php`, the price and total from
  `api/quick-ticket.php` `plan` (step 3 shows the plan's own total); the server re-prices on `sell` and its answer wins
  (`409 plan_changed` → step 3 shows the new plan). Only a mock shows a sum of its own prices.
- **Quick Ticket sells only through the existing path**: `POST quick.api` `{action:"sell", name, phone, country, seats, direction, date, boarding, seatNos?}`
  with the page's CSRF header (the same header `admin/quick-ticket.php` sends today). If the engine cannot take chosen seat
  numbers yet (`seatNos`), it sells the count and returns the seats it gave → **Requests → A**.
- `mock: true` (reference pages in `docs/ui/screens/`) = nothing is ever sent; buttons show a "Demo" toast.
- Driver quick buttons + SOS post through the driver app's **existing** endpoint (`driver.post_url`); SOS also offers `tel:`.
  The strip is a light route-progress strip — **no map tiles** (GPS is the only battery cost on `driver/index.php`).
- Phone numbers are never typed in JS: they arrive in this JSON or in `FACTS`.
- Red (`--fx-danger`) is used only for SOS/danger. At most ONE saffron main action per screen: the saffron "नयाँ टिकट"
  tile on agent/counter, the to-do CTA on admin, the step CTA on Quick Ticket, the ring on driver.

## 4. Status
- rev 1 (2 Dec, B `d5a32eb7`): display-shaped JSON. rev 2 (3 Dec, B): SJ_HOME = A's `/api/v2/home` data, B adapts.
- Done by A: `sajilo_ui_on` row (default 0, `database/upgrade-2026-12-02-av1-api-v2.sql`) + `admin/easy-settings.php`;
  `SajiloHome::build()`; host include on home / agent-home / smartbook; `crew.sajiloUi` on driver `me`; `nepal.tel` firstDial.
- Done by B: `sajilo.css`, kit `41-sajilo.js`, `42-sajilo-{staff,quick,driver}.js`, reference screens + mocks in A's shape,
  customer home on the SPA behind the same switch (`index.php` strips `<!--sajilo-->` when OFF).
- Open: one real staff test sale through the sajilo Quick Ticket on a local/staging session before the switch goes ON
  for anyone; driver web skin (Part 4); `seatNos` / `expect` (Part 3).

## 5. Renderer notes (B)

rev 3 (3 Dec 2026, sjb2): the renderers read **Session A's real `SJ_HOME`** (`SajiloHome::build()` = `HomeFeed::for()` +
`v`, `sj_role`, `csrf`, `more`) and still accept the rev-1 shape above (`tiles` / `kpis` / `user` / `wallet.balance` / grouped
`more` / `quick` / `driver` blocks are kept as they are), so mocks of both kinds render.

### Files (each ES5 IIFE, <= 15,360 bytes raw)

| file | bytes | what |
|---|---|---|
| `assets/js/42-sajilo-staff.js` | 15,346 | strings, `SHGSajilo.adapt(raw)`, renderers `agent` (also counter / buses-only roles), `admin`, `guest`, the loader, auto-mount; shared helpers on `SHGSajilo.u` |
| `assets/js/42-sajilo-quick.js` | 10,468 | renderer `quick` (lazy) |
| `assets/js/42-sajilo-driver.js` | 3,991 | renderer `driver` (lazy) |

Hosts print only `41-sajilo.js` + `42-sajilo-staff.js` (section 2, unchanged). `SHGSajilo.home(el, raw)` (also run by itself on
`DOMContentLoaded` with `#sjHome` + `window.SJ_HOME`) picks the renderer: `role === 'guest'` -> `guest` (login CTA);
`data-role` / `sj_role` `quick` or `driver` -> that one; else `admin` when the data has `today.numbers` (or rev-1 `kpis`), else
`agent`. A missing `quick` / `driver` renderer is loaded once: `document.querySelector('script[src*="42-sajilo-staff.js"]')`,
its `src` with `42-sajilo-staff.js` -> `42-sajilo-<role>.js` (the `?v=` query is kept), `<script defer>` appended, a skeleton
meanwhile, mount on `load`; on `error` the kit's empty state + "फेरि प्रयास" (tries again). No `document.currentScript`.
- **Cache key:** the sibling URL carries the staff file's `?v=` (its mtime from `admin_asset_url()`), so a change to only
  `42-sajilo-quick.js` / `-driver.js` needs the staff file touched in the same release.
- **SPA:** admin pages print plain `admin_asset_url()` paths, so this is safe there. If these files are ever used on the
  customer SPA they need `AssetPipe::LEAVE` / `LAZY` entries (the bundle would rename them) -> **Requests -> A**.

### `adapt(raw)` (pure, no DOM; `node tests/sajilo1-staff-check.js`)

| view key | from A's data |
|---|---|
| `user` | `{name, code, initials (first letters of 2 words), role_label}`: agent -> Agent, counter -> Counter, operations / office / admin / superadmin / manager -> Office/Admin |
| `currency.npr_per_inr` | `npr_per_inr` (the kit's `npr()` reads it) |
| `wallet` (agent) | `wallet.net`: > 0 "कम्पनीलाई तिर्न बाँकी" ₹net, < 0 "तपाईंले पाउने" ₹abs(net), 0 "हिसाब मिल्यो"; right side "आजको commission" `today.commission`; links `/admin/settlements.php`; `wallet: null` -> no card |
| `wallet` (counter) | "आजको नगद" `today.cash`, under it `drawer` ? "दराज खुला" : "दराज बन्द", right side UPI `today.upi`; links `/admin/shift.php` |
| `tiles` (4, UI) | agent: नयाँ टिकट `/admin/smartbook.php` · मेरा टिकट `/admin/bookings.php?mine=1` ("आज N वटा" from `today.tickets`) · पैसा / Wallet `/admin/settlements.php` · स्क्यान `/admin/scan.php`; counter: 3rd = दराज `/admin/shift.php`; buses-only roles: 3rd = आजका बस `/admin/bus-control.php`. The test checks every href exists in `admin/` |
| `buses[]` | `BusToday`: `dep_time` -> 12 h, "N / 36 सिट खाली" from `seats_left` / `total_seats`, `bus_no`; state `seats_left` 0 -> भरियो, `seats_left / total_seats` < 0.25 -> भरिँदै, else खुला (null -> खुला); `delay_minutes` > 0 -> "⏱ N मिनेट ढिला" |
| `kpis` (4) | `today.numbers` sales (money, ₹/L/Cr), tickets, buses_running, active_agents (int); `prev` = `yesterday`; `value: null` -> "—" and no delta |
| `todo` | `today.todo` rows with `n > 0`, labels by `key` (payouts, deposits, kyc, payments, late_buses, health), sub "N वटा", tone warn when `critical > 0` or `late_buses`; none -> "सबै काम सकियो ✓" |
| `more` | flat `more[]` grouped by `group` (order kept), `icon` names (`ticket`, `bus`, `card` ...) -> emoji, an emoji is kept; empty -> one link `/admin/home.php?classic=1` |
| `nav` (4) | agent / counter: Home (`agent-home.php` / `home.php`) · टिकट `/admin/smartbook.php` · Wallet `settlements.php` or Drawer `shift.php` · थप; admin: आज `/admin/home.php` · बस `/admin/bus-control.php` · Agent `/admin/team.php?tab=agents` · थप |
| `search` | `/admin/search.php?q=` (admin only) |
| `driver` | `gps.ok = gps_age_s !== null && gps_age_s < 120`; `next_stop` (string) + `eta_min`; `stops` / `progress`; `trip_id = trip.trip_id`; `duty = trip ? on : off`; route = first -> last stop; speed shows "—" (none yet); `sos.tel` only from `sos_tel` or `driver.sos.tel`; `maps_url` (https only) -> "🗺️ Google Maps" button; `post_url` `/api/driver.php` |

Saffron main action: agent / counter = the saffron "नयाँ टिकट" tile (no extra `.sj-cta`, the owner's mockup has none);
admin = "🎫 नयाँ टिकट काट्नुहोस्" under the to-do -> `/admin/smartbook.php`; guest = "Login गर्नुहोस्" -> `/admin/login.php`;
driver = the ring + SOS, no CTA. Admin date line: `toLocaleDateString('ne-NP')`, and when the browser has no Nepali
locale data a built-in "बिहीबार, ३ डिसेम्बर" (IST) is used.

### Quick Ticket (`quick`)
- Data: `raw.quick` when present (mock / a future A block) - its seat maps are used in a mock for any key, live only for
  `dates[0]` (`routes[i].seats`, or `quick.seats` for `routes[0]`). Otherwise the **existing** read-only staff calls:
  1. `POST /api/quick-ticket.php {action:'plan', direction, date, boarding}` (header `X-CSRF-Token: SJ_HOME.csrf`,
     `credentials:'same-origin'`) -> `stops` (the boarding list), `boarding` ("Name @ HH:MM"; the name is sent back),
     `busName`, `depTime`, `routeId`, `scheduleId`, `date`, `fare.perSeat`;
  2. `GET /api/seats.php?routeId=&date=&scheduleId=` -> `layout.decks[].rows[] {left, right}` (`singleSide:'left'` = the
     right column is drawn first), `available` (free), `female` (ladies). Price per seat = `fare.perSeat` (display only).
  No layout / an error -> step 2 shows a seat **count** (1-6) and the server picks the seats. A boarding change re-plans
  (the stop fare) and keeps the map.
- Routes without `quick.routes`: toNepal / toIndia, names from today's `buses` (`to` matching Rupaidiha / Nepal = toNepal).
  Dates: IST today / tomorrow / a date picker.
- Step 3 (live) asks `plan` again with `seats:n, prefer:[picked]` and shows **its** seats, date, pickup and `fare.total`
  (no fare maths in JS: live step 2 shows no amount; only the mock shows the sum of its own prices).
- `sell`: `{action:'sell', name, phone, country:'IN'|'NP', seats:n, prefer:[picked], seatNos:[picked], direction, date,
  boarding:<stop name>, agentCode, pay?, expect:{date, direction, boardingCode, seats, total}}` (`expect` = the step-3 plan;
  `QuickTicket::sell()` reads it, but today `api/quick-ticket.php`'s staff `sell` does not forward it -> **Requests -> A**). The API has no `seatNos` yet; `prefer` is honoured by `QuickTicket::plan()` while
  the berths are still free, so the chosen seats are normally the ones sold (exact `seatNos` -> **Requests -> A**, Part 3).
  `agentCode`: `quick.agent_code`, else the agent's own `code`, else a `quick.agents` select, else a required "Agent code"
  field (`SHG-…` or `OTHER` = the old page's direct sale) - the API refuses a non-agent desk sale without one.
  `409 plan_changed` -> step 3 shows `fields.plan` (else asks `plan` again) and "विवरण बदलियो — हेरेर फेरि थिच्नुहोस्" for one
  more tap; any other refusal (409 closing clock, repeat passenger, ...) stays on step 3, button re-enabled, picked seats kept;
  errors -> the first `fields` text, else `error`. Success -> PNR, seats, `whatsapp.sent`, `viewUrl || adminUrl`, "अर्को टिकट".
- `mock: true` = nothing is fetched or sent ("Demo" toast).

### Driver (`driver`)
Behaviour unchanged from rev 2 (reviewed): every tap first dispatches `document` `CustomEvent('sj:driver', {detail, cancelable})`
(a host that handles it calls `preventDefault()`); not handled: `stop_reached` opens a sheet of the not-done stops, `delay`
15 / 30 / 60 min, then `POST post_url {action:'event', tripId, kind, stop?, minutes?, t}` (`X-Driver-Token`: `driver.token`,
else `localStorage['shgDrv:token']`); SOS arms on tap 1 and fires on tap 2, and with no trip (or a refused trip SOS) is sent
as `{action:'sos', t}`; a network error / 5xx / 429 -> "नेट छैन" and retries after 5, 10, 15 s, then
`CustomEvent('sj:driver-failed')`; the duty ring is a status only (`div.sj-ring[role=status]`: यात्रा चलिरहेको / no trip) until A
sends a duty action; non-SOS kinds without a trip show "पुरानो screen: ?classic=1";
`breakdown` needs a second tap within 4 s. Default buttons when there is no `driver.quick`: स्टप पुग्यो, ढिलो, बस बिग्रियो, आराम.

### Reference pages
`docs/ui/screens/{agent,quick,admin,driver}.html` load 41 + `42-sajilo-staff.js?v=sjb2` (which lazy-loads the others) and
`mock-<role>.json` (or `?mock=<name>`); toolbar: light / dark + ने / हि / EN. The mocks are A's exact shape (+ `v`, `sj_role`,
`csrf:'demo'`, flat `more` rows from real admin pages, `mock: true`): Surat -> Rupaidiha 1:00 PM, Rupaidiha -> Surat 6:00 PM,
GJ-02-T-5580, 36 berths; `mock-quick.json` adds a `quick` block (36 berths, 6 / 7 booked, 2 ladies, ₹2,000 toNepal /
₹1,800 toIndia). No phone number is in any mock (the driver mock has no `sos_tel`, so no call link).
Checked 3 Dec at 360x740 and 320x640, light + dark, ne + en: no sideways scroll, no raw `{placeholder}`, no console error,
one visible `.sj-cta` (quick: on each of the 3 steps; driver: none, ring + SOS), the danger colour only inside `.sj-sos`.

### Requests -> A
1. `seatNos` on `sell` (exact berths; today `prefer` is a hint).
2. Quick: forward `expect` in the staff `sell` branch of `api/quick-ticket.php` (the customer branch already does), so a
   drifted plan is refused `409 plan_changed` instead of sold.
3. Driver: `bus_no`, `speed_kmh`, a duty key + duty action and `sos_tel` (from FACTS / settings, never typed) in `HomeDriver` when ready.
4. AssetPipe `LEAVE` / `LAZY` for the two lazy files, only if they are ever used on the SPA.
