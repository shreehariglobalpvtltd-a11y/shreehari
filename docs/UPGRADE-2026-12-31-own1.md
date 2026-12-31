# own1 (31 Dec 2026): every counter sees its own, the office sees all

Owner: "सबै काउन्टरले आफ्नो बिक्री र यात्रु मात्र देख्छन्, कार्यालयले सबै देख्छ।"

- The switch is `counter_desk_isolation` (Admin -> Counters & collection). Off = everything as before.
- On: a `counter` login reads only tickets of its own counter, on every page, list, search, chalani, message button and POS answer. Another counter's berth reads "taken".
- A clerk with no counter reads only what they sold. Superadmin, manager and other office roles read everything.
- A counter gets a DESK COPY of the chalani. The whole-bus chalani, the crew link and the WhatsApp / Messenger inbox are the office's.
- Unchanged: a ticket shown at the door can be checked by any counter; crew and scanner logins.
- One rule: `CounterDesk::bookingVisible()` for one ticket, `CounterDesk::andMine()` for a list, `Auth::seesEveryone()` for a page.
- Test: `php tests/own1-desk-scope-test.php` (`--all` opens every page of admin/ and api/).
- Back: switch it off; for the code, the backup `pre-deploy-release-20261231-own1-*`. No database change.
