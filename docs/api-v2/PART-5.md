# API v2 — Part 5: service modules + orders + parcel pilot (mod1, 3 Dec 2026)

Builder branch `a-p5-20261203` (on `a-p2base-20261203`). Contract: `paths.d/p5-modules.yaml` (folded into
`openapi.yaml` by Session A at release). Errors: `ERRORS.md` (`// mod1` block in `ApiV2::ERRORS`).

## Switches and settings (all OFF / empty by default)

| What | Where | OFF / empty means |
|---|---|---|
| `modules_on` | settings (bool, `api_v2`), Easy settings "🧩 API v2 / Sajilo" | every Part 5 route = 404 `API_OFF`; admin Modules / Orders pages read-only |
| module row `enabled` | table `service_modules` (bus 1 informational, parcel / tour / truck 0), admin/modules.php | customer routes = 404 `MODULE_OFF` |
| `parcel_rate_base_inr`, `parcel_rate_per_kg_inr` | settings (`modules`), admin/modules.php (super-admin) | quote / order = 503 `PARCEL_RATES_MISSING` |
| `parcel_rate_vol_divisor` (5000), `parcel_rate_max_kg` | same | divisor empty = weight only; max empty = no limit |
| `parcel_terms_ne`, `parcel_terms_en` | same — the owner's own customs / permit / prohibited-items text | order = 503 `PARCEL_TERMS_MISSING`, `/modules` says `coming_soon` |

Bus booking never reads `service_modules`; closing the bus row changes nothing (tested).

## Price

`chargeable kg = max(weight, L×W×H ÷ divisor)` rounded **up** to 0.5 kg · `INR = round(base + per_kg × kg)` ·
`NPR = round(INR × npr_per_inr)` (the ticket's own rate). The client never sends a price; a sent `amount` is ignored.

## Order life

`awaiting_payment` (created) → `paid` (office only: `payments.verify` + a transaction number) → `in_transit`
(repeatable with a place / lat,lng = tracking updates) → `delivered`. `cancel_requested` = the customer's request
(from awaiting_payment / paid) or the office's. From `cancel_requested` the office may only go back where the order came from
(an unpaid one: `awaiting_payment`, or `paid` through the same gate; a paid one: `paid` only - never `awaiting_payment`)
or to `cancelled` - never straight to `in_transit` (`ModuleOrders::nextFor`, read from `order_events`). `cancelled` = super-admin / manager only, with a reason, **moves no
money** (refunds are settled by hand). `delivered` and `cancelled` are final. Every move = one `order_events` row +
`audit_logs` (`order.create`, `order.payment_proof`, `order.cancel_request`, `order.status`, `module.toggle`, `settings.parcel`).

## Payment (same ways as a ticket, never auto-confirmed)

- `pay_country: NP` → `fonepay_qr`: the Nepal QR the ticket prints (`PayQr::resolve`, desk default → legacy). No picture = 503 `PAYMENT_METHOD_UNAVAILABLE`.
- `pay_country: IN` → `upi_qr`: `upiLink(upi_id, upi_name, amount, order_no)` + a QR PNG (data URI). No `upi_id` = 503.
- Proof: `POST /me/orders/{order_no}/payment {ref}` — cleaned by `CodPayClaim::normaliseUtr`, checked by
  `PaymentRisk::utrLooksWrong` (UPI 12 digits / wallet code 6-20), refused when used on another order or anywhere
  `AgentDeposits::utrUsedElsewhere` looks (tickets, deposits, ledger), under the ticket claim's per-UTR lock.
  The order stays `awaiting_payment`. ICICI is never offered.
- Both ways: `ModuleOrders::refOnOrder` (any spelling) is checked by BookingService::submitPaymentProof (pay.php,
  api/payment.php), WaPayProof::utrUsedElsewhere (WhatsApp proof + the pay page dup check), pay.php before the pay-at-boarding
  CodPayClaim::submit, the agent "I paid" request and the WhatsApp deposit report. No orders table / no order rows = exactly
  the old behaviour. NOT inside CodPayClaim / AgentDeposits::create / confirm themselves (no per-UTR lock shared with the
  pay.php pre-check, no check on the office's agent-deposit page) - those files are bank-frozen
  (tests/pay1-bank-freeze-test.php) and need the owner's OK to re-pin.

## Routes

| Route | Who | Notes |
|---|---|---|
| `GET /modules` | public | state open / coming_soon / closed + the owner's terms when open |
| `POST /parcel/quote` | public | 60/min |
| `POST /orders` | customer | `Idempotency-Key`, 201, 10 per 10 min |
| `GET /me/orders`, `GET /me/orders/{order_no}` | customer | own orders only (another's = 404); detail has events + payment block |
| `POST /me/orders/{order_no}/payment` | customer | `Idempotency-Key` |
| `POST /me/orders/{order_no}/cancel-request` | customer | request only |
| `POST /orders/track` | public | `{order_no, phone_last4}`; wrong digits = same 404 as unknown; no names / phones / UTR, no free-text notes (only fixed words: Order placed, Payment proof sent); 20 per 10 min per IP |
| `GET /staff/orders`, `POST /staff/orders/{id}/status` | staff `bookings.edit` | manager, operations, counter, super-admin |

Office web pages: `admin/modules.php` (super-admin / manager; rates + terms super-admin only), `admin/orders.php` (`bookings.edit`).
Not yet in the admin menu (`includes/rolemenu.php` / `admin_nav()` untouched): open them by address.

Tests: `tests/mod1-modules-admin-test.php` (CLI), `tests/mod1-modules-api-test.php [base]` (HTTP).
