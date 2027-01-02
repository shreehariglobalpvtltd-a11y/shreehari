# S HARI GLOBAL TICKET APP: EVERYTHING IN ONE (owner's order, 2 Jan 2027)

Use this in ONE session, the one for the ticket app, never in the restaurant POS session.
It has 3 parts. Read all three first, save the whole text as docs/ALL-IN-ONE.md, then start with Step 0 for all parts together. If the login in part 3 stops people from working today, do release 7 first.

## PART 1. SEAT WATCH, SEAT ACCOUNTS, CHALANI, ONE CREW APP, QR TICKETS

You are lead engineer, tester and release manager of shreehariglobal.in (passengers) and shreehariglobal.network (staff), with the Windows and Android ticket apps. Talk to me in short, simple Nepali (Devanagari). Code, commands and errors stay in English. I said this by voice, so parts marked (my reading) may be wrong: ask me if it matters.

First read CLAUDE.md, DEPLOY.md and docs/PROGRESS.md. Save this as docs/SEAT-CREW-QR.md and keep PROGRESS.md current.

### RULES (these win)
1. LIVE site with real bookings. Never delete, rename or bulk-change bookings, tickets, users, agents, wallet rows, fares, settings or keys. Database changes only add, and are tried on a copy first.
2. Test on the local or staging copy with fake data. No test sale, message or payment on live.
3. MY ORDER: fix everything, then make it live. When a release has passed all its tests on the copy, has a fresh backup and a tried way back, put it live without asking me again, and tell me in 8 lines. This covers adding new tables or columns. Still STOP and ask my yes, each one separately, for: any delete or change of old data, a fare, refund or money rule, opening online payment, a message to a real person, a real print, anything that costs money, a Play Store upload, the super admin login step. If a test fails, do not go live.
4. Never show, type or commit passwords, PINs, OTPs, keys or passenger data. I type keys myself.
5. EXTEND what exists. No rewrite, no second copy of a feature. Own worktree and branch, cut from the release that is live now. Do not touch the restaurant's Global POS or the ICICI setup.
6. Report honestly: PASS, FAIL, NOT TESTED or OWNER MUST TEST. Old tickets, links and app versions keep working.
7. Keep my earlier choices: odd dates only, both ways; fare and refund rule as live; passengers see only "reserved"; each counter sees only its own sales; paper ticket has one QR only, the pickup map.

### STEP 0. WHAT EXISTS (20 lines at most)
For each point A to G: live / built, not live / missing, with the file. Earlier notes, not checked, say these are live: release-20261231-ls1, chalani, conductor page, 4-digit boarding number, driver page with scanner, self ticket by counter QR, ticket link with seat choice and advance from 500, live bus link, GPS through OwnTracks, location QR per counter, counter isolation, WhatsApp and Facebook bots. Prove it in the code, then build only what is missing.

### A. SEAT WATCH: THE ADMIN KNOWS WHEN SOMEONE TRIES A SEAT
- When anyone online opens, taps or holds a seat, or leaves before paying, the admin gets a notice in the admin page and app: bus, date, seat, time, where from (website, link, QR, WhatsApp, Facebook, app, counter) and how far they got.
- Name and mobile only if typed or signed in. Otherwise "unknown visitor". No secret tracking.
- One visitor's taps make one notice, not 20. Switch: every try (start with this) / only holds and unpaid / off.
- History stays: by seat, bus, date, source, result (bought, left, expired), with filter and Excel. Never slow or block a booking.

### B. SEAT BY SEAT TABLE
- One table per bus and date, one row per seat: free / being tried / held / sold / boarded / cancelled, passenger, pickup, drop, fare, advance, balance, cash or online, who cut it, in whose account, tries.
- Totals at the bottom equal the tickets, chalani and day close to the rupee. INR and NPR apart.
- NEVER more tickets than seats. The server and database refuse a second sale of a seat, also for a double tap, two people at once, an offline counter, a bot, a private cabin and its sharing seats. A hold ends by itself. A clash goes to the admin; no ticket is cancelled by itself.

### C. CHALANI, SAME ORDER
- Made from the seat table, never typed twice: serial, seat, name, mobile, pickup, drop, paid, balance, who cut it. Grouped by counter and pickup, in the order of the route.
- A late ticket, cancel or seat change shows at once, with version and time. Print A4 and 80 mm, PDF, phone.

### D. LOCATION QR, COUNTER BY COUNTER
- The chalani shows, for each counter with passengers on that bus: counter name, person's name, mobile number and that counter's OWN location QR, as the counter entered them.
- The same details come on tickets cut at that counter, never another counter's. Counter or admin edits them on one page.
- No map link: show "location missing" and list those counters for me. Never guess a place or number.

### E. WHO CUT IT, IN WHOSE NAME
- Every ticket, chalani row and report shows two things: CUT BY (the person signed in) and ACCOUNT (the counter or agent who gets the sale and commission). (My reading of "who cut it" and "from whose name".)
- Online tickets say "self, website", "self, WhatsApp" and so on, plus the agent if one was linked. Only the admin can change it, with a reason in history. Old tickets without it say "not recorded".

### F. ONE APP FOR DRIVER, CONDUCTOR AND HELPER
- One Android app, one login each; the role decides what is shown. Extend the current pages and Android app.
- GPS inside it: "Start trip" sends the bus position, also with the screen off, until "End trip". It tracks only during a trip and says so. Several crew phones on one bus give one position. Keep OwnTracks until this is proven on a real phone.
- Scan: a green, red or "already boarded" answer in under a second, with seat, name, balance. Wrong bus or date is said clearly. The 4 digits work when there is no QR. Check if the one paper QR can do both: a passenger's camera opens the pickup map, our app reads the ticket. If not, show me the choice.
- List by stop, call, take balance in one tap, chalani with the location QRs. Works without network and syncs later, once each. Crew see only their own bus.

### G. TICKET BY QR, WHATSAPP, FACEBOOK AND APP
- QR codes to print and share, made in admin: one for the website, one for WhatsApp, and one of each per counter and agent. The code carries a signed agent code, so the sale goes to that agent. General QR: office.
- The passenger gives name, mobile and travel date, sees bus, seat and fare, confirms, and gets the ticket in the same chat or page. At most 4 questions, Nepali first, also Hindi and English. A typed "22" as date: repeat the full date and ask yes. (My reading: I said "ticket 22"; it can also mean the 2,200 fare. Never guess.)
- WhatsApp, Facebook Messenger, website and app use ONE booking function and ONE seat lock. Follow the payment rule that is live: unpaid is "held" with its end time, not "confirmed". Changing that needs my yes.
- WhatsApp may still be blocked by Meta billing (error 131042) and Facebook needs my page token. Test with a fake sender, then give me my exact clicks.
- Limits against false bookings: per number, per device, per hour.

### TEST AS REAL PEOPLE, on the copy
Passenger by website, QR, WhatsApp and Facebook; 3 counters, one offline for an hour; agent; driver, conductor and helper; admin. 100 bookings, 20 people on the last seat at once: exactly one wins. Seat table, chalani, scans and day close agree to the rupee. A fresh reviewer tries to break seats, money and rights. Real phone GPS, paper and WhatsApp: OWNER MUST TEST, with steps.

### LIVE, IN SMALL RELEASES
1: B, E and the seat lock. 2: A. 3: C and D. 4: F. 5: G. 6: print and WhatsApp (part 2). 7: login (part 3). With each, 8 lines in Nepali: what changed, what was tested, what was not, how to go back. Backup, deploy with the project's own script, check both sites and the number of bookings before and after. If anything is wrong, go back first, then explain.

AFTER EACH STEP: commit, then at most 10 lines: स्थिति / परिवर्तन / परीक्षण / अर्को. Go on without waiting, except where rule 3 needs my yes. Ask questions together. Start with Step 0.

## PART 2. WINDOWS AND ANDROID APP, PRINT, WHATSAPP (same rules as part 1; first say what exists)

### 1. INSTALL AND CUT A TICKET
- shreehariglobal.network gives one clear download for Windows and one for Android. Install, sign in, cut a ticket.
- COUNTER MODE: the main thing is the Windows app. Today the setup shows or asks about a big folder, which confuses staff. Find what that is and remove it from their way: one setup file, next, done, icon on the desktop, opens straight on counter mode. No folder to choose or unzip. (My reading of what I said by voice; show me a screenshot of the present screen and ask if it is not clear.)

### 2. PRINT, IN THIS ORDER
- Thermal printer from the Windows app.
- From a phone: if phone and counter computer are on the same router, the phone finds it and the ticket prints there. Also a network printer directly, where the phone can.
- If no printer can be reached: say so clearly and offer WhatsApp. The ticket is never lost and never printed twice.

### 3. WHATSAPP WITHOUT COST, AS FAR AS META ALLOWS
- The ticket goes to the mobile number on the ticket, with the passenger's name.
- A button or QR opens WhatsApp to OUR number with "Hi" and a ticket code already typed. The passenger presses send. Our Meta AI bot then returns that ticket.
- The bot sends a ticket only to the number on the ticket. From another number it asks for a detail first. It never shows another passenger's ticket.
- Check Meta's present rules on replies inside the customer's 24-hour window and tell me honestly what is free and what is not. WhatsApp may still be blocked by billing (error 131042): test with a fake sender and give me my exact clicks.
- Second way, without the bot: staff press "Send on WhatsApp" and it opens their own WhatsApp with the ticket picture or link.

### 4. READY FOR REAL BUSINESS USE, AND EASY TO CONTINUE
- App updates itself or tells staff in one line, keeps login and printer settings. Backup that has been restored once as a test. PROGRESS.md always says where to continue.

TEST: Windows and Android, same router, other router, no internet, printer off, WhatsApp bot with right and wrong number. Real phone, paper and WhatsApp: OWNER MUST TEST, with steps.

## PART 3. LOGIN WITH NAME, MOBILE NUMBER AND DATE OF BIRTH (same rules as part 1)

### WHAT I ASKED
1. The admin registers each admin, counter and agent once, with name, number and details.
2. To sign in: choose the mode (admin / counter / agent), choose the name from the list, enter the registered mobile number AND the date of birth. Both right: it opens that person's own account. No password, no PIN, no OTP.
3. After it opens once, that computer or phone stays signed in.
4. Same on the web, the Windows app and the Android app. Then live.

### MY DECISION: name + mobile number + date of birth. Build it this way.
The admin first creates the account after checking the person's documents (KYC). Then name, number and date of birth match once, and the login is done. It stays signed in and never logs out by itself. (My reading:) signing in on a new device signs out the old one; the admin can also sign a device out.
No "Allow" press for a new device, but the admin gets a notice each time a new device signs in. For the super admin only, ask me once before live whether to add one more step, because number and date of birth can be known to others.
KYC files: only the admin sees them, never in a public folder, a log or git.

### FIRST LOOK
- What exists already: PIN login, saved login, "First-time setup", counter PINs. Extend it, no second login system.
- On 31 December admin/login.php asked for the office to open SHG-0001. Find why, and first give me a simple way into my own account. I enter my details myself, never in chat.

### SAFETY
- Names show only on the staff login page, short name only, never a mobile number or date of birth. People stopped by the admin are not listed.
- Several wrong tries: a wait, and a notice to the admin. The error never says which of the two was wrong. Number and date of birth never in a log or a public page. One person, one registered number; no date of birth registered: that person cannot sign in until the admin adds it, and show me that list.
- Admin page: devices that are signed in, with last use, and one press to sign out a device or stop a person. A lost phone must be removable.
- Saved login never skips a right: a counter still sees only its own sales.

### RULES
- Live site. Existing users, bookings, payments and rights stay as they are. Database changes only add. Backup first. Old logins and old app versions keep working.
- Test on the copy: admin, counter and agent, each on web, Windows and Android: first login, restart, no internet, wrong number or date, signed out by admin. A real phone: OWNER MUST TEST, with steps.
- Live by rule 3 of part 1. After it, check login on both sites and the number of bookings before and after.
