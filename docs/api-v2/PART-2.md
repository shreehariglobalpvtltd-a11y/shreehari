# API v2 — Part 2 draft: customer booking, payment, ticket, track

**Status: contract only** (2 Dec 2026, Session A). The operations are in `openapi.yaml` with `x-status: draft`
and `x-part: 2`; none is routed yet. Part 2 starts only when the owner says "भाग २ सुरु गर".

## Rules that do not move

1. **No copied booking logic.** Every write calls the engine that sells today: `Seats::lock/release/assertAvailable`,
   `BookingService::create/submitPaymentProof/detail`, `Fare::perSeatFor` + `BookingService::scheduleFareOverride`,
   `Boarding::isOpen/routeSellable`. Double booking stays impossible in the database (`UNIQUE(schedule_id, seat_no)`).
2. **Every money / booking POST needs `Idempotency-Key`** (client UUID, 8–64 `[A-Za-z0-9_-]`). Same key + same body →
   the stored answer is replayed (`Idempotent-Replayed: true`); same key + other body → 409 `IDEMPOTENCY_MISMATCH`;
   still running → 409 `IDEMPOTENCY_IN_PROGRESS`. A 5xx is never stored, so the client may retry it. Kit already built:
   `ApiV2::idemBegin/idemStore`, table `api_idempotency`, 48 h prune.
3. **Seat hold = the caller's lock token.** Web: the session's `lock_token`; app: `api_tokens.lock_token`. Hold length
   comes from the server (`HoldRelease::lockMinutes()`, answered as `expires_at` / `expires_in`); a client never picks it.
   No second hold table.
4. **Refunds and cancellations are settled by hand by the owner.** v2 only takes a *request*
   (`cancel-request`, `refund-request`) and shows its state; it never cancels, refunds or edits refund data by itself.
5. **Payments:** Nepal = Fonepay QR only. India = UPI / eazypay QR + UTR claim (office verifies; a duplicate UTR is
   refused — existing dup-UTR rule). ICICI = UAT only until the owner types production keys on `admin/pay-lab.php`;
   the route answers 503 while `payment_gateway` is empty. COD (pay at boarding) only where the engine allows it.
   No payment is ever marked paid from a client claim.
6. **Ticket text:** Nepali labels, Roman names and places, dual labels, full Devanagari font, never mojibake
   (the existing ticket renderers in `includes/ticket.php`, `includes/pdf.php`).
7. Never queue a paid booking offline.

## Operations (see openapi.yaml for the schemas)

| Op | Path | Wraps | Notes |
|---|---|---|---|
| searchTrips | `GET /search?from&to&date` | `api/search.php` logic (move into a class first, same output) | public, cacheable 15 s |
| createHold | `POST /holds` | `Seats::lock($sid, $seats, ApiV2::lockToken(), false, $mode)` | 409 `SEAT_TAKEN` with `failed[]` |
| releaseHold | `DELETE /holds/{schedule_id}` | `Seats::release(...)` | |
| createBooking | `POST /bookings` | `BookingService::create($request, $seller)` | **idem**; seller = staff subject or null; answers PNR + pay options |
| getBooking | `GET /bookings/{pnr}` | `BookingService::detail` → `shg_customer_payload` | owner (verified number) or staff with `bookings.view` |
| payFonepayQr | `POST /payments/{pnr}/fonepay-qr` | existing Fonepay QR builder | **idem**; NPR amount from the desk rate |
| payUpiUtr | `POST /payments/{pnr}/upi-utr` | `BookingService::submitPaymentProof` | **idem**; 12-digit UTR; office confirms |
| payIcici | `POST /payments/{pnr}/icici` | `payment/` kit | **idem**; UAT only; 503 while off |
| payCod | `POST /payments/{pnr}/cod` | existing COD path (+ `CodOtp` gate when on) | **idem** |
| getTicket | `GET /tickets/{pnr}?format=pdf\|png` | `includes/ticket.php` / `pdf.php` | binary answer (not the JSON envelope) |
| requestCancel | `POST /bookings/{pnr}/cancel-request` | ticket_requests | **idem**; owner settles |
| requestRefund | `POST /bookings/{pnr}/refund-request` | ticket_requests | **idem**; owner settles |
| trackBooking | `GET /track/{pnr}` | `EtaAlerts::fixForTrip/stopEtas`, `NavLive::publicFeedOn` | respects the public-feed kill switch |

Referral / loyalty (`friend-ref`, points) follow in the same part once booking is green.

## Done-check for Part 2 (when it starts)

- A held seat cannot be booked by another token (test over HTTP with two tokens); a retried `POST /bookings` with the same
  key creates one booking only (test); a different body with the same key = 409.
- Fonepay/UPI/COD answers equal what the web checkout shows for the same PNR.
- No route can change a refund or cancel a booking (grep test + HTTP test).
- Old `/api/*.php` suites unchanged.
