# Sajilo UI contract — Session B ⇄ Session A (rev 1, 2 Dec 2026)

**Read it with:** `git show b-p1-20261202:docs/ui/SAJILO-CONTRACT.md`

Session B owns everything visible (`assets/css/sajilo.css`, `assets/js/41-sajilo.js`, `assets/js/42-sajilo-staff.js`,
`docs/ui/screens/*`). Session A owns the PHP hosts and the data. Nothing here changes a page while the switch is OFF.

## 1. The switch

| key | type | default | where |
|---|---|---|---|
| `sajilo_ui_on` | bool (`settings` row, `is_public=0`) | **OFF (0)** | A: add the row + admin toggle (Settings → "सजिलो UI"). |

- **Staff PHP hosts** read `Settings::getBool('sajilo_ui_on', false)`.
- **Customer SPA**: `index.php` (Session B) strips `<!--sajilo-->…<!--/sajilo-->` unless ON and only then sets
  `$boot['settings']['sajilo_ui_on'] = true`. OFF = the page is byte-identical to the base (proved by diff in B's log).
- Escape hatch while ON: `?classic=1` on any host page shows the old page (A's hosts honour it).

## 2. Host snippet (Session A prints this; OFF = nothing printed, old page untouched)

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

## 3. The JSON (`window.SJ_HOME` = `/api/v2/home` body)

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
              "href": "/admin/agent-wallet.php" },
  "tiles": [
    { "key": "new_ticket", "icon": "🎫", "label_ne": "नयाँ टिकट", "label_en": "New ticket", "sub_ne": "३ step मा बुक", "href": "/admin/quick-ticket.php" },
    { "key": "my_tickets", "icon": "📋", "label_ne": "मेरा टिकट",  "label_en": "My tickets", "sub_ne": "आज 12 वटा", "href": "/admin/bookings.php?mine=1" },
    { "key": "wallet",     "icon": "💰", "label_ne": "पैसा / Wallet", "label_en": "Wallet", "sub_ne": "Top-up · Payout", "href": "/admin/agent-wallet.php" },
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
    { "key": "wallet", "icon": "💰", "label_ne": "Wallet", "href": "/admin/agent-wallet.php" },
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
    "sos": { "tel": "+919726401507" },
    "post_url": "/driver/api.php"
  },

  "mock": false
}
```

### Rules both sides keep
- **No seat or fare logic in JS.** `quick.seats[].price` and `state` come from the server (A builds them from the same engine as
  `api/quick-ticket.php` `plan` / `api/seats.php`). The CTA total is the sum of the server prices of the chosen seats, labelled
  as such; the server re-prices on `sell` and the answer wins (`409 plan_changed` → the screen reloads the plan).
- **Quick Ticket sells only through the existing path**: `POST quick.api` `{action:"sell", name, phone, country, seats, direction, date, boarding, seatNos?}`
  with the page's CSRF header (the same header `admin/quick-ticket.php` sends today). If the engine cannot take chosen seat
  numbers yet (`seatNos`), it sells the count and returns the seats it gave → **Requests → A**.
- `mock: true` (reference pages in `docs/ui/screens/`) = nothing is ever sent; buttons show a "Demo" toast.
- Driver quick buttons + SOS post through the driver app's **existing** endpoint (`driver.post_url`); SOS also offers `tel:`.
  The strip is a light route-progress strip — **no map tiles** (GPS is the only battery cost on `driver/index.php`).
- Phone numbers are never typed in JS: they arrive in this JSON or in `FACTS`.
- Red (`--fx-danger`) is used only for SOS/danger; one saffron CTA per screen.

## 4. Status
- rev 1 (2 Dec 2026, B): shape above; reference screens in `docs/ui/screens/` render from `docs/ui/screens/mock-*.json`.
- Waiting on A: `sajilo_ui_on` row + toggle, `SajiloHome::build()` / `/api/v2/home`, host snippets, `seatNos` on `sell`.
