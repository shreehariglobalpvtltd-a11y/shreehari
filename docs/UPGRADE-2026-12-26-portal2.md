# portal2 - passwords for everybody in one press (26 Dec 2026)

Release: release-20261226-portal2. Base: release-20261225-portal1 (e205feb9). No SQL, no new setting.

- Admin -> Counter logins: "Make them all" gives a different password to every active agent, counter and scanner who still has the starter one (or none). Those with their own password are not touched, so a second press changes nobody.
- The list is shown once, with a WhatsApp button per person, Copy all and Print all. The page warns before it is left with somebody not sent yet.
- People without a mobile number are skipped: add the number first.
- Their old password stops working and they are signed out, so press it when the messages can go out.

The portals stay as they were (closed until the owner opens them). Rollback: release-20261225-portal1.
