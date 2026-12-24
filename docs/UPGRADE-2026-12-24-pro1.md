# Upgrade pro1 — 24 December 2026

Goal: make shreehariglobal.in (passengers) and shreehariglobal.network (staff) quicker, safer and simpler for
customer, agent, counter, admin and crew. Four audits (customer, agent + counter, admin, crew) and a study of
redBus, AbhiBus, ixigo, BusSewa, FlixBus, IntrCity and Rapido's public pages gave one ranked list. This file says
what is live with this release, what was already there, and what is left.

## 1. New in this release

### Passenger
| What | Where |
|---|---|
| Any date from the one-tap card (calendar), links with `?from=&to=&date=` open the right day | `assets/js/43-onetap.js` |
| Pasted `+91…` / `+977…` numbers are read correctly and choose the country | same |
| A signed-in passenger can book for a relative: the ticket goes to the relative's number | `includes/quickticket.php`, `api/quick-ticket.php` |
| Cancellation rule shown before the tap | card, `$plan['policy']` |
| "Seat held, not paid" is said plainly, with a link to send the UTR | `assets/js/07-checkout.js` |
| Book again, book the return, change the date from My Bookings | `assets/js/07-checkout.js`, `08-signin.js` |
| Refund status: checking, approved, sent, declined | `shg_customer_refund_state()` |
| The ticket stays under "Upcoming" until the bus arrives (two days at most); rating opens after that | `SHG_TRIP_OPEN_DAYS` |
| Refund policy and payment questions in Nepali and Hindi | `refund-policy.php`, `04-i18n.js` |
| A 1-2 star rating rings the office | `api/feedback.php` |

### Agent and counter
| What | Where |
|---|---|
| Cash / UPI / eSewa choice on the desk card; price, date and seat re-checked at the sale | `43-onetap.js` |
| The last passenger's country and agent no longer stick to the next one | same |
| A form key that expired renews itself once (no lost typing) | `admin/quick-ticket.php`, `admin/smartbook.php` |
| Paper ticket accepts the seat as printed (E1, F2) and can wait offline through an expired login | `admin/agent-offline.php` |
| **Void a wrong paper ticket**: cash and commission are taken back by opposite rows | `AgentWallet::voidOfflineTicket()` |
| Overdue cash is counted from the oldest unpaid sale | `AgentWallet::settlementOverdueDays()` |
| A discount is taken again when a cancelled sale is approved again | `AgentWallet::accrue()` |

### Office and owner
| What | Where |
|---|---|
| Settings save writes only the rows that were changed, cabin prices included | `admin/settings.php` |
| Today's cash, online money and top agent are right | `admin/index.php`, `admin/payments.php` |
| **Cash with the crew**: fares taken on the bus and not handed over yet | Payments, Cash Due |
| "Did not come" on the chalani and the booking page | `admin/manifest.php`, `admin/booking-view.php` |
| **Undo boarding** with a reason | `BookingService::undoBoard()` |
| Owner's phone rings once when a job stops or a site does not answer, once when it is over | `Health::open()`, event `system_down` |
| Error list of 7 days, phone numbers hidden | `admin/health.php` |
| A WhatsApp template Meta refuses waits 6 h, 1 day, 3 days, 7 days | `includes/watplmeta.php` |

### Crew
| What | Where |
|---|---|
| Scan ticket button on the main screen; the camera stays open, green / red answer after each ticket | `driver/index.php` |
| Undo of a wrong ✓ for 10 minutes on the same phone | `CrewBoard::undo()` |
| SOS without a running trip; it is kept and sent again if the page is closed | `driver/index.php` |
| Office messages on the bus-choice screen as well | same |
| A forgotten END TRIP ends when the next departure is due | `api/driver.php` |
| Two equal costs ring the office instead of one being dropped silently; the crew member's name is shown | `includes/tripexpense.php` |
| Live chalani refreshes without losing the list when there is no signal | `chalani-live.php` |

## 2. Switches (Admin, Settings)
All are ON when the row does not exist. Set the row to `0` to turn one off.

`board_undo_on`, `crew_cash_box_on`, `offline_ticket_void_on`, `driver_auto_end_old_trip_on`,
`crew_expense_bell_on`, `health_push_on`

## 3. Already there before (checked in the code)
Seat map before payment, women-safe seating, live tracking with a family link, bus-is-near messages, halts,
nearest pickup and directions, date / seat / cancel request, find a ticket by PNR, seat hold, WhatsApp booking menu,
saved travellers, ratings, help desk, offers and referral, pickup call list, crew passenger list, one live seat chart,
agent ledger and statement, occupancy and profit reports, insurance dates.

## 4. Left for later, with the reason
| Idea | Why not now |
|---|---|
| Staff attendance and leave | Needs the owner's rules: shifts, leave days, who approves |
| Paid free-cancellation, money promise for a late bus | A promise of money: the owner decides the price and the limit |
| True safety checklist per bus (two drivers, extinguisher, first aid, speed limit) | Must be true for each bus; the office has to fill it |
| Boarding only some people of a family | Changes the boarding rule of every ticket |
| Late passenger to the next pickup, SMS ticket, photo in a problem report | Useful, medium size |
| Full form loaded only when opened (staff sale page) | Speed only; needs its own test round |
| Seat sale from the crew phone, paid upgrade on the road | New money path |

Not copied on purpose: showing the number of women on a bus to everybody (safety), membership, name-your-price.

## 5. Notes
* Assets `20261224a`, service worker `shg-v380`. Base: `release-20261222-tkt`.
* No SQL is needed for this release itself. The boarding "did not come" mark uses `upgrade-2026-12-23-tkt.sql`.
* Tests: `tests/pro1-fixes-test.php`.
* Roll back: deploy the release before this one.
