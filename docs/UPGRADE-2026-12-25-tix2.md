# tix2 - bus ticketing, second part (25 Dec 2026)

Base: release-20261224-tix1 (339859c0). No SQL. Service worker shg-v382, asset stamp 20261225a.

## Office: boarding list
- `admin/manifest.php?view=board&sid=N`: passengers by pickup, one tap = on board, "all here on board", undo, call button, who is still missing. Reached from the chalani, pickup calls, Bus Control, trip page and an agent's own list.
- A list mark is not a ticket scan: the real ticket still scans green later, and it never marks cash as received. An agent marks own passengers only.
- Driver app: "all on board" per pickup; people who still owe keep their own button.
- The "not boarded" bell now counts from each pickup's own time, not from the bus's departure. A ticket moved to another bus loses an old list mark.
- Switch `board_list_on` (default on).

## Office: move a cancelled bus
- Trip page of the old bus -> "Move passengers": pick the new bus, see who keeps the seat, who changes, whom to ask first and who must be done by hand; then one button. Each ticket moves on its own; a second tap repeats nothing.
- No message goes out by itself: the list "to be told" has WhatsApp / SMS / call and "told". The fare does not change. Manager, operations and super admin only.
- Every single move is safer too: a double tap, a ticket cancelled meanwhile and a target bus cancelled meanwhile are refused.
- Unpaid cash tickets of a cancelled bus are no longer cancelled automatically (`cod_autocancel_minutes`, 0 on live).

## All sale cards: names of companions
- 2 or more seats: one optional folded button for the names. Blank or odd names never stop a sale. Missing names can be added on the booking page.

## Fixed after the independent review, before going live
- Moving between an extra bus and the daily bus: the ticket and the ready message now carry the new bus's own hour. A pickup time agreed with a passenger is asked first, and gets no ready message until it is corrected.
- Driver screen: the undo on a family member takes back that one only; "did not come" names only who is missing; a refused tap reloads the list; with cash collection switched off the tick button stays.
- Undoing a wrong tap on "did not come" brings that mark back.
- Repeat sale after a lost answer: the alert shows the names printed on the first ticket.

- A typed pickup or drop ("Mehsana, Modhera Chowk") keeps its words on a move; only the hour changes.
- An agreed pickup time moves with the bus on the same line. On another line the move card, the reschedule page and the missed-bus page say that it must be agreed again.
- Quick Edit: "Highway Hotel @ 07:00" under Other stores 07:00 as the agreed pickup time.
- Undo of one family member after the ticket was scanned is refused, so the others stay on board.

## Not changed, needs the owner's rule
Desk ticket "pays on the bus"; refund for a bus the company cancelled; refund hours from the passenger's own pickup; women counts on the printed chalani.

Rollback: release-20261224-tix1, or `board_list_on` = 0 for the boarding list only.
