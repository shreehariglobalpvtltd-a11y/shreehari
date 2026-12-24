# tix1 - bus ticketing only (24 Dec 2026)

Base: release-20261224-icl3 (608c476e). No SQL. Service worker shg-v381, asset stamp 20261224b.

## Passenger
- Today's bus sells online after it has left Surat, from every pickup still ahead (30 min cut-off and closing clock unchanged). It used to close for everybody at 13:05. Switch `sell_after_origin_on` (default on; 0 = old rule).
- A passenger boarding later on the road can still ask for a change or a cancel; they were told "this bus has already left" from 13:05.
- One-tap card: says why the day is not today (closed / full / not enough seats), counts down the held seat, stops the pay buttons when the time is over or the net is gone, opens an existing ticket instead of an error, refuses a foreign number whole.
- Ticket page: pickup time, directions, money left to pay, "bus cancelled", the office's answer to a request.

## Desk and agent
- The card never sells the plan of the previous tap (wrong day / one person too few); a slow network gives up after 30 s and the next tap is still one ticket.
- WhatsApp and SMS text carry date, time, pickup, seat, money due and one link. After a date change or a cancel a strip offers WhatsApp / SMS / call.
- Find ticket: paid / due badge, "cash taken" button. "Tickets not delivered" now also lists messages that were held back, is on Home, and agents can tick off their own.

## Office
- A passenger can be moved off a cancelled bus and onto a bus that is boarding; never onto a pickup the bus has already passed. On another line the ticket gets that line's own hour; a stop it does not serve is named.
- One seat cancelled = the cash to collect follows on every pay-on-bus ticket. A refund already paid is never rewritten. Force cancel closes the open cash row.
- A ticket sold while the bus is on the road is told to the crew, or to the office when no crew is set.
- Cancelled trip: a phone button opens its passenger list.

## Needs the owner's rule (not built)
- Desk ticket "pays on the bus": today it is stored as cash received.
- Bus cancelled by the company: the policy page promises 100 %, the desk figure uses the time slab.
- Refund hours count from Surat 13:00, not from the passenger's own pickup.

## Later
Office boarding list with "all on board", moving a whole cancelled bus at once, names of companions on the one-tap card.

Rollback: previous release release-20261224-icl3, or `sell_after_origin_on` = 0 for that part only.

## Review before going live (fixed, each with its own check in tests/tix1-ticketing-test.php)
- "One more" is tied to the ticket the passenger was shown: a lost answer opens the second ticket, never makes a third.
- A hold that ran out is freed at once when the same phone holds again (never one with a payment on its way).
- A bus declared late still takes a moved passenger; a typed pickup keeps its hour; a moved ticket keeps landmark and map pin.
- Taking cash or correcting a payment no longer offers a "your ticket changed" message.
- Force-cancel after one refunded seat: the rest of the money stays listed on the Refund desk.
- `cod_autocancel_minutes` (0 on live) counts from the passenger's own pickup.
