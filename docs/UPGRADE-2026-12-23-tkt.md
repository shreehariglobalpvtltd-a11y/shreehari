# Release tkt (23 Dec 2026): ticket for every seller, right after the sale

Branch `release-20261222-tkt`, base `release-20261220-nf1` (ab066d23). Assets `20261223a`, service worker `shg-v379`.

## What changed

| Area | Change |
|---|---|
| Ticket ready | One row of buttons after every sale and on the booking page: Print A4, 80 mm, PDF, PNG, Share, WhatsApp (wa.me), Copy link, View. None needs the WhatsApp API. `includes/ticketactions.php`, `assets/js/45-ticket-acts.js` |
| Find & print | `admin/ticket-find.php`: PNR, phone or name; reprint, download, share, resend. An agent sees only their own tickets, an isolated counter only its own desk. Every print is audited (`ticket.print`) |
| Whole bus | `admin/trip-tickets.php`: all tickets of a trip (A4 one or three per page, or 80 mm) and the chalani print/PDF |
| One tap = one ticket | `includes/saleonce.php`: a double tap or a retry returns the first ticket; no second booking, commission or cash row. If the seats, pickup or price changed, the desk is told which ticket exists and chooses. A cancelled ticket is never returned as a new sale |
| Driver app | Board from the list or by scanning; no-show and take-back; saved offline and sent later. A "collect cash" question stays on the phone until it is answered, and an SOS never waits behind a boarding tap. `includes/crewboard.php` |
| Public page | Staff payment-verification code removed; dead links fixed; today's fares are in the page before any script; no empty "0" or "--:--" values |
| Tickets | Gender on the PNG; bus, mobile, drop, floor and issue time on the 80 mm slip |
| Approvals | A refused agent/staff approval now lists what is missing (it said only "could not be saved") |

## Database

`database/upgrade-2026-12-23-tkt.sql`: additive, can be run again. On production only `booking_passengers.no_show_at` is new. The deploy script does not run it: run it by hand **before** the code goes live.

## How to test

    php tests/tkt-ticket-actions-test.php
    php tests/run-all.php --http                 # everything, one after another
    php tests/run-all.php --http --part=1/3      # one share; each share needs its own checkout + database

By hand: sell a cash ticket, use each button, find it by phone, print the bus, then board it in the driver app with the phone offline and online again.

## Switch

`driver_board_on` = 0 turns crew boarding off (default on).

## Roll back

Deploy the previous release (`release-20261220-nf1`, ab066d23) with the normal deploy script. The new column can stay: old code ignores it. Do not drop columns.
