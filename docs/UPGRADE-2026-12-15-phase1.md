# Upgrade 15 Dec 2026: Phase 1, payments (`release-20261215-p1`)

Base: `release-20261214-p0` `24916437`.
One additive migration: `database/upgrade-2026-12-14-p1-refunds.sql` (table `refunds`).
No live setting changes. The ICICI gateway stays OFF on live (`payment_gateway` has no row); customers keep QR + UTR.
None of the pinned bank files is touched (`tests/pay1-bank-freeze-test.php` 11/0).

## What changes

| Area | Change | Files |
|---|---|---|
| Two payments at once | Two ICICI payments for one booking arriving together (two tabs) both answered "paid", one was recorded and nobody was told about the other. Now the second is HELD with one office alert. | `includes/booking.php` |
| Proofs | A typed UTR and the bank's own ICICI proof no longer overwrite each other. One UTR cannot be stored on two bookings. A real payment after a rejected UAT test loses the test mark. | `includes/booking.php`, `includes/wapayproof.php` |
| Pay button | A second tap while the bank page is opening does nothing. | `assets/js/payjourney.js` (printed inline, no asset-stamp bump) |
| Verify Payments | ICICI UAT (test) money showed as "Bank-verified" and could be approved. It can now only be rejected. "Bank-verified" needs the production Status Check mark. | `includes/paymentrisk.php`, `admin/payments.php`, `admin/booking-view.php` |
| Staff typing | Staff cannot type an `ICICI-` reference or change the bank's own. A UTR already on another booking needs a reason, which is audited. | `admin/booking-view.php` |
| Refund desk | Approve / paid / decline / re-open are one click each and safe to double click. A refund can never exceed the money received. "Paid" needs a UTR (cash excepted), and one UTR settles one refund. A "Held money" tab lists money that needs a decision. | `includes/refunddesk.php`, `admin/refunds.php` |
| Audit | `payment.proof` and every payment-attempt change store before / after. All audit rows carry the device. | `includes/payintents.php`, `includes/logger.php` |

Nothing refunds, cancels or sends money by itself. Every refund decision is an admin click.

## The gate

`tests/p1-pg-gate-test.php` drives the real `payment/` pages over HTTP against a **pretend** bank.
It covers success, failure, timeout, duplicate callback, double click, amount tamper and UAT money.
With the old `includes/booking.php` its "two paid attempts at the same moment" checks fail 3 of 3, twice in a row.

**This is not a pass on ICICI's own UAT.** That needs a UAT subdomain and the bank's UAT keys (below).

## How to test

```
SHG_GATE=1 php tests/p1-pg-gate-test.php    # a SKIP counts as a failure
php tests/p1-proof-test.php
php tests/p1-risk-test.php
php tests/p1-refund-test.php
php tests/pay1-bank-freeze-test.php
```

Run the payment suites one at a time: they share the DB and the throw-away `payment/icici_config.php`.
They refuse to run beside a real bank config.

By hand, as super-admin: open Refunds (Pending, Approved, Held money) and Verify Payments.

## Deploy order

1. Apply `database/upgrade-2026-12-14-p1-refunds.sql` by hand (safe to run twice).
2. Dry run, then deploy with `/root/deploy-prod.sh`.

## Rollback

Re-deploy `release-20261214-p0`. The old code never reads `refunds`, so the table can stay. Nothing is dropped.

## Waiting for the owner

1. **Pinned bank files** (`payment/initiate_payment.php`, `payment/icici_booking.php`), one reviewed change plus a re-pin:
   - refuse a second online charge when a proof or a paid attempt already exists;
   - refuse part-paid and Nepal bookings on the card page;
   - one open bank page instead of three;
   - never auto-confirm when the bank did not state the amount (today this depends on the `icici_strict_fields_on` switch).
2. **UAT subdomain** with the bank's UAT keys, so the real ICICI UAT can be run.
3. **ICICI refund API button**, or manual refunds with a UTR only (the default, as built).
4. **WhatsApp template** for refund updates (needs Meta approval).
5. **UAT payments** can now only be rejected. Is that right?
6. **Staff-cancel and agent-cash refund rules**: [NEEDS CONFIRMATION].
