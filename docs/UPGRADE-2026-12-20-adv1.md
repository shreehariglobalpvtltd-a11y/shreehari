# adv1 - 20 Dec 2026 - pay an advance (₹100+) to hold the seat

Owner (19 Dec): "100 + advance payment bala seat reserved hune system ... 2200 ko ticket kate tara maile 100 matra ...
yeti 100 lekhera tetti pay garna milne". Answers: the balance is paid at boarding OR online before departure; the
advance is not refundable; India (₹) only for now. Go-ahead incl. the pinned pay files: "हो, दुवै गर" (20 Dec).

On top of release-20261220-ot7. **Switch `advance_pay_on` ships OFF** - nothing changes for anyone until the owner
turns it on (Admin → Easy settings → Payments). `advance_pay_min` = 100.

## Database (run by hand before or right after the deploy)
`database/upgrade-2026-12-20-adv1.sql` - adds `bookings.advance_amount` (NULL for every booking) and the two settings
rows. Additive, idempotent. The code works without it (AdvancePay::ready() = false -> the switch reads off).

## How a sale goes
1. One-tap card (customer, India number, Gujarat → Nepal): an amount box "अहिले कति तिर्ने?" (min ₹100, "पूरा · Full").
   Button: "⚡ ₹100 तिरेर सिट राख्नुहोस्".
2. The booking is PENDING like any UPI sale; its ONE money row asks for the advance. The QR, pay page, UPI link and the
   app pay box all ask for the advance (PaymentAdapters::due, pay.php, pay-image.php, shg_customer_pay_state).
   The pay page says: advance, balance "बस चढ्दा वा online", "अग्रिम रकम फिर्ता हुँदैन".
3. The passenger sends the UTR as always; the berth waits for the office.
4. The office verifies (Payments → Approve, unchanged). In the same transaction the advance row becomes verified and a
   NEW `cod_pending` row for the rest is added, `is_cod = 1` (AdvancePay::openBalance, audit `booking.advance_balance`).
   From here it is an ordinary pay-on-boarding ticket: cash at boarding (chalani tick / Cash Collected) or online
   before boarding (the existing pay-on-boarding online claim).
5. Cancel: the advance is never refunded (refund suggestion 0; money above the advance follows the slab).

## Where the advance is counted (so totals stay right)
chalani (advance shows as online, boarding due = fare − advance), Payments COD card + list, accounting, money summary,
cash book, chalani tick default amount, 80mm slip (never PAID for an advance alone), ticket note
"अग्रिम INR 100 · फिर्ता हुँदैन", PaymentRisk (a claim equal to the advance is not AMOUNT_MISMATCH).
For every booking without an advance the numbers are exactly as before (nothing verified on a COD row → same totals).

## Review fixes (independent review, 20 Dec)
- Reject (or superadmin reset) and approve again: the advance row goes back to verified, only the other rows wait
  for cash (it used to turn the received advance into "cash to collect").
- Points / referral / counter commission are not paid on the advance - they wait for the balance (settleCod).
- One seat of several cancelled: refund only money above the advance; the open balance follows the new fare.
- Fare corrected before confirm: the advance row keeps the advance (the balance at confirm follows the new fare).
- Chalani tick on a pending advance booking: confirms it AND collects the balance (nothing left owed twice).
- Settled advance bookings: the advance counts as online, only the rest as cash (chalani, accounting, money summary).
- An advance asked where it is not open (Nepal number, Nepal → India, no UPI id) is refused - never quietly turned
  into pay-at-boarding without the mobile code.
- The card: "Full" follows the fare when seats change; the next ticket starts at the minimum again.

Second review (20 Dec): a re-sent proof after a reject lands on the advance row (not the balance row); a
re-approved advance row names the approver; an advance that covers a corrected/smaller fare opens no balance and
pays the rewards at confirm; refunds are never based on more than the ticket is still worth after seat cancels;
the chalani tick records only the cash it took (fare - advance).

## hf1 - the ticket card leads the customer home (owner's screenshot, 19 Dec)
- The one-tap card is the first thing under the header on phone and desktop (onetap.css order -10; the Sajilo card
  "Next bus / My tickets" follows). Its place and height are set by a tiny inline script BEFORE anything is drawn,
  so nothing jumps when 43-onetap.js draws it (CLS 0 on phones in the local check).
- The "1 Name 2 Mobile 3 One tap" steps and the second Book button are gone when the card is above them.
- The card's HTML now stands right after the top card's mount (before the 3D hero), and a small inline style keeps
  #view-home in flex order and the top card invisible until the card is parsed: measured locally (fresh browser,
  3 runs each) CLS 360 px 0.001 / 412 px 0 / 768 px 0.051 / 1024 px 0.001 / 1280 px 0.006-0.011 - the old page was
  0 / 0.004-0.008 / 0.106-0.228 / 0.035-0.042 / 0.002-0.005.
- Largest paint (LCP): the card's head (logo + title) is in the page HTML, first inside #view-home, styled inline so
  it paints in the first frame. 43-onetap.js keeps that head element (it used to rebuild it), and the early sizes
  equal the final ones (Nepali/Hindi heading line height 1.45 from premium.css, .qt-banner p from views.css) - a
  title that grew when the full styles arrived was counted as a new, later largest paint (Lighthouse home 75 -> see
  the Speed run). Local check with a 4x slower CPU: LCP = first paint at 360 / 412 / 1280 px.
- Same gate as before (onetap_cust_on, not staff). If the card's script never loads, after page load + 6 s the
  regular seat-map form comes back.

## Not in this release
- ICICI gateway: the gateway is offered only when due == fare, so an advance uses the UPI QR. When the bank's
  production keys arrive, payment/icici_booking.php needs the advance amount (pinned file - owner OK needed).
- WhatsApp bot / seat-map checkout: the advance is offered on the one-tap card only.
- Nepal (Fonepay) - full payment as today.

## Tests
`tests/adv1-advance-test.php` (36): switch off, sale, minimum, full = normal, Nepal never, risk, confirm → balance row,
twice = nothing, ticket words, cancel refund 0, cash at boarding → PAID, static mirrors.
`tests/pay1-bank-freeze-test.php`: includes/payadapter.php re-pinned at its adv1 bytes.

## Back
Deploy release-20261220-ot7 again (the column and settings can stay; nothing reads them then).
