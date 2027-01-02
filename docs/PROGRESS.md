# Progress - ticket system

Order of the owner: [ALL-IN-ONE.md](ALL-IN-ONE.md) (2 Jan 2027). **Continue here.**

Branch `claude/all-in-one-20270102`, cut from `release-20270102-ag1` (live on 2 Jan 2027 by its marker: `/pos/sw.js` says `pos-29`; prove it with the loop in DEPLOY.md before deploying). Built in a cloud session: no SSH key there, so nothing of it is live.

| Release | State | What is left |
|---|---|---|
| 1 seat table, cut by / account, seat lock | built and tested (sw1) | deploy |
| 2 seat watch | built and tested (sw1) | run `database/upgrade-2027-01-02-sw1-seat-watch.sql` by hand first; deploy |
| 3 chalani and counter places | built and tested (sw1, qc1) | paper: owner |
| 4 crew app | the web page has scan, 4 digits, offline, roles (driver / co-driver / conductor / host) | GPS with the screen off: source of the S Hari Driver app, on the owner's PC; real phone: owner |
| 5 ticket QR | built and tested (qc1) | deploy; real WhatsApp: owner |
| 6 Windows app, print, WhatsApp | print jobs, phone to PC and the "Hi SHG-..." answer exist | the setup's folder question: `shari-desktop` on the owner's PC; Meta billing: owner |
| 7 sign-in by name, mobile, date of birth | built and tested, OFF (li1) | owner's answer on the superadmin's extra step; dates of birth filled in on `admin/login-people.php` |

WhatsApp, from Meta's own price page (2 Jan 2027): replies inside the 24-hour window are free for the first 1,000 a month per number, also without a payment method; after that they are charged and need one. Utility templates are charged, also inside the window. An Indian account not moved to INR billing by 31 Dec 2026 gets nothing delivered since 1 Jan 2027: check the currency in Meta's Billing Hub first.

State on 2 Jan 2027, evening: the owner said "sab garera live gardeu". Everything above is rehearsed (100+ bookings by all roles, 20 on the last berth: one wins) and reviewed three times; nothing is live. The only thing missing is the PC with the SSH key.

Open questions for the owner: (1) the superadmin's extra PIN at the new sign-in; (2) one device per person: a phone signs the PC out; (3) a passenger's own purchase through a counter's QR: company's or counter's sale; (4) storing private cabins by their beds, to win back up to two berths per cabin; (5) cash the crew collected on an agent's ticket and the office settled is put on the agent's day close (`CounterBook`, an older money rule).

Before the files: compare `SELECT NOW()` with PHP's `date()` on live; deploy outside the evening rush, as files are written one by one.

Deploy: [GO-LIVE-2027-01-02.md](GO-LIVE-2027-01-02.md), on the PC with the key.

Suites that fail the same way on `release-20270102-ag1` in the cloud (they need `shari-desktop/test/router.php` or the PC's setup): ec1, op1-one-pos, ls1, st1, lg1, ic1-bank-door, otp1-http, otp2-http, portal1-http.

---

## The owner's list of 30 Dec 2026

Live now: `release-20261231-ls1` (31 Dec 2026, 12:52 IST) = deploy base. Windows 1.9.0, Android 1.7.0.

| Step | State | Left |
|---|---|---|
| 1 Booking with an advance | live on the website, at the counter and on the link (any sum from 500) | live (ls1, 31 Dec): the passenger taps a berth, and says the drop to India |
| 2 Counter printing | live (58 / 80 mm, USB, network, Bluetooth) | owner confirmed RETSOL; USB / Bluetooth on real printers NOT TESTED |
| 3 Offline | live: a request, seated once when the internet is back; live (fb1): own berths per counter, one device each, clash list | not tried on a real counter for a day |
| 4 Fares | live (fb1): per pickup, direction, private cabin and date, with preview and history. Every seat 2200, both ways, since 31 Dec (owner) | a date fare is one price for all pickups |
| 5 Money by counter | live: day close, handover, verify / approve, office box, reconcile, CSV | 0 days closed on live so far; online money one by one with the bank: no bank credit recorded |
| 6 Samiti counter | live (fb1): one page, PIN, Nepali guide, own berths | counter_desk_isolation is ON since 31 Dec (own1): each counter sees its own, the office all; 4 GB RAM not tested |
| 7 Company details | live: admin/company.php (CIN, GSTIN, Nepal PAN) | Nepal registration number empty; the owner must check the Nepal PAN |
| 8 ICICI | closed | 5 bank tests of Re 1, all expired, none PAID |
