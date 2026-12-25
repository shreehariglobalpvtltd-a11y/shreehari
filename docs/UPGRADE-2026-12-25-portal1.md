# portal1 - one login per counter, and the counter in the ticket QR (25 Dec 2026)

Release: release-20261225-portal1. Base: release-20261225-pos1 (7feb0edd). SQL: `database/upgrade-2026-12-25-counter-portal.sql` (settings rows only).
The portals ship **closed** (`portal_login_on` = 0): the old login is unchanged until the owner opens them.

## Counter login
- `/counter` lists the counters; `/counter/rajkot`, `/ahmedabad`, `/surat`, `/mehsana`, `/nepalgunj` are their own doors; `/counter/agent` is for an agent with no counter. A browser goes back to the counter it used last.
- Mobile number + the password the office set. No WhatsApp code, no PIN or pattern, no "Phone setup" page in between. A counter lands on the ticket screen, a scanner on the scanner.
- Agent, counter and scanner accounts only. Superadmin, manager, official and accountant keep `/admin/login.php?office=1` with the WhatsApp code / 2FA.
- In place of the code: FirstName@2026 never opens this door, 5 wrong tries = 15 minutes' wait, the account must belong to that counter, and a new phone or PC rings the office bell.
- Each counter page installs as its own app (Chrome / Edge: Install), with "New ticket", "Scan" and "Tickets" shortcuts.

## Office: Admin -> People -> Logins -> Counter logins (`admin/portal-logins.php`)
- Every counter with its link and people; set mobile, counter and password, or add a person. The new password is shown once, to copy or send on WhatsApp.
- An account that may change other logins or the settings keeps the WhatsApp code, whatever its role.
- Changing a login needs the credentials right; opening / closing the portals is superadmin only.
- Before opening: every active agent and counter needs a mobile number and a password set here. The page counts who is not ready. Somebody not ready can still use the WhatsApp code from the link on the refusal.

## Where the ticket was cut
- The printed boarding QR carries the counter, e.g. `NPJ Nepalgunj`, inside its signature; the ticket link QR carries `&c=NPJ`. Older tickets still verify. Switch `ticket_qr_counter_on` (default on).
- The scanner shows the counter, the person and the time, with a link to that counter's tickets; the driver's scan and the staff API show the code; the public verify page shows the place only.
- It is always read from the booking (`bookings.counter_code`, frozen at the sale). A sale with no counter says the agent's code, OFFICE, COUNTER or ONLINE - never a guessed town.

## Ticket printer (Menu -> Tickets -> Printer, `admin/printer-setup.php`)
- **Windows, any printer:** install it, make it the default, open the counter from the downloaded `SHari-Counter-<town>.cmd` (Chrome or Edge with `--kiosk-printing`): a ticket prints with no print window.
- **Bluetooth / COM (Chrome or Edge on Windows)**, **USB (Android with an OTG cable)**, **RawBT (Android: Bluetooth, WiFi)**: straight to the printer as ESC/POS. On Windows, USB is usually held by the printer's own driver: use the first way.
- Direct printing draws the slip at 203 dpi, black or white only: Nepali letters print the same on every printer and each QR square is a whole number of dots. 80 mm = 576 dots, 58 mm = 384.
- Nothing reached the printer = the ordinary print window opens. Stopped half way = it says so and waits for a tap, so no slip prints twice by itself.
- Saved per device; the default is still the print window. Checked with a simulated printer, not yet on a real one.

## Settings
`portal_login_on` (0), `portal_no_otp_on` (1), `portal_no_pin_on` (1), `portal_desks` (`RJT,AMD,SRT,MSA,NPJ`), `ticket_qr_counter_on` (1).

Tests: `tests/portal1-counter-portal-test.php`, `tests/portal1-http-test.php`.
Rollback: close the portals on the page above (the old login is back at once), or release-20261225-pos1.
