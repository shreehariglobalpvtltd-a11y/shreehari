# pos2 (26 Dec 2026): the ticket POS - Windows app and phone, works with no internet

Base: `release-20261226-app1226` (c8904286). No database migration. sw `shg-v386`.

- `/pos/index.html`: ticket, bills, hisab, setup in one page. The Windows app (`shari-desktop`, S Hari POS) carries the same page inside; a phone keeps it with `/pos/sw.js`. Raise `V` there and `?v=` in `pos/index.html` with every change, and build the app again.
- A bill is saved on the device, printed, then sent. No internet: an OFFLINE BILL (no seat, it says so). Internet back: `api/offline-sync.php` seats it once per uuid and the real 80 mm ticket prints by itself.
- Needs the switch `offline_queue_on` = 1 (it was 0). Off = bills stay on the device.
- `api/pos-setup.php` (new, staff only, read-only): counters, company heads, fares, pickups.
- Offline sync: `part` = the cash is an advance (`advance_desk_on` rules), `agent` = agent code, answer `labels` = berths as the ticket names them. The offline desk used its own rule and showed another berth (F6 for F2); fixed.
- Failed bills (bus full, no bus) stay on Admin -> Offline requests until somebody writes what was done.
- Hisab on the page is of that one device. The company's books stay the website's.
- Printer without a driver: WiFi / LAN (port 9100), USB, Bluetooth (COM). An installed Windows printer too. Letter / A4 on a Windows printer.
- The installer is `downloads/S-Hari-POS-Setup.exe`, copied by hand like the APKs; the button is on Admin -> Printer.

Tests: `tests/pos2-offline-pos-test.php`; in `shari-desktop`: `test/e2e.mjs`, `test/phone.py` (a printer made of code).
Undo: `offline_queue_on` = 0, or roll back to app1226 (DEPLOY.md).
