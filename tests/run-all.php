<?php
/**
 * =====================================================================
 *  run-all.php — the pre-deploy test battery, in one command.
 *
 *      php -c .claude/php-dev.ini tests/run-all.php
 *      php -c .claude/php-dev.ini tests/run-all.php --http    (adds the
 *                                     suites that need the :8899 server)
 *      php -c .claude/php-dev.ini tests/run-all.php --list
 *
 *  Until now the battery existed only as a list in
 *  MASTER-PROMPT-2026-08-27.md:186-191, which meant "run the tests"
 *  depended on remembering eight filenames, remembering to clear
 *  rate_limits first, and remembering which suites need curl. Anything
 *  you have to remember before a deploy is something you will one day
 *  skip.
 *
 *  SAFETY
 *  The battery WRITES: e2e-booking-test.php creates a real booking, and
 *  several suites insert and roll back seat locks. Pointed at production
 *  it would put fake bookings in the live register. So this runner
 *  refuses to start unless the connected database is unmistakably a test
 *  database — see assertTestDatabase(). That check is the reason this
 *  file exists as a runner rather than a shell alias.
 *
 *  Each suite is a standalone script that exits 0 on success and 1 on any
 *  failure. This runner adds nothing to that contract; it just sequences
 *  them, restores the one piece of shared state they all trip over
 *  (rate_limits), and reports.
 * =====================================================================
 */

declare(strict_types=1);

if (PHP_SAPI !== 'cli') {
    http_response_code(403);
    exit('CLI only.');
}

require_once dirname(__DIR__) . '/includes/bootstrap.php';
// clearStaleUnitLocks() needs the seat engine; bootstrap does not load it.
require_once INCLUDE_PATH . '/seats.php';

/* ---------------------------------------------------------------------
 *  The battery. Order matters only in that the slow HTTP suites run last.
 * ------------------------------------------------------------------- */

/**
 * The eight documented in MASTER-PROMPT-2026-08-27.md:186-191, plus any
 * later suite that guards a money or auth path and needs only the database.
 */
const CORE_SUITES = [
    /* 21 Sep 2026: e2e-booking-test.php USED to be listed here as well as in
       HTTP_SUITES. It needs the dev server on :8899 and its own PDO on the
       local dev MySQL, so in CORE it did not skip — it died on an uncaught
       PDOException and reported the whole battery red on every machine that
       is not the author's laptop. A suite that cannot run without the dev
       server belongs in HTTP_SUITES only, where --http gates it and the
       summary says "Not run" instead of "FAIL". */
    'agent-wallet-test.php'        => 'commission ledger, no double-claim',
    'gender-lock-test.php'         => 'shared-cabin gender locking',
    'seat-transfer-test.php'       => 'moving a seat keeps the money straight',
    'paid-pending-hold-test.php'   => 'a paid seat is never swept by expiry',
    'manifest-test.php'            => 'the boarding manifest matches the sale',
    // chal2 (4 Dec 2026): starts its own php -S on a free port (like manifest-test.php)
    'chal2-chalani-live-test.php' => 'live + easy-edit chalani: 20 s poll, rows redrawn in place (bar while typing), big Edit sheet (56 px boxes) saves only via booking-view edit_passenger (audited) + mf_action paid / due (CSRF), no fare / seat box (chal2)',
    'double-booking-race-test.php' => 'two racers, one seat, DB-level firewall',
    'launch-fixes-test.php'        => 'the launch-day regression set',
    // added 2026-09-06 with the fix it guards
    'forced-password-change-test.php' => 'a temporary password cannot be kept',
    'otp-forced-password-test.php' => '...and the OTP door cannot skip that',
    'code-login-test.php'          => 'code -> PIN / pattern; setup + reset need a WhatsApp or office proof',
    'wa-otp-login-test.php'        => 'unlock screen WhatsApp code opens agents only; ticket note + discount %',
    'wa-auth-otp-test.php'         => 'login codes on our own Meta authentication template, only once approved',
    'code-login-office-test.php'   => 'code door without the mobile: office opens it (1 h), security question resets',
    'asset-version-test.php'       => 'no ?v= stamp has drifted from sw.js',
    'staff-any-date-test.php'      => 'staff may book any date; customers may not',
    'quick-ticket-test.php'        => 'name + mobile → auto bus/seat/fare → confirmed ticket',
    'ticket-bot-test.php'          => 'AI Ticket Bot: learns from verified sales, never lifts a rule',
    'brain-test.php'               => 'Passive Brain: predicts the calls, parks the requests, never sells',
    'notify-country-test.php'      => 'the ticket WhatsApp/SMS reaches the right country (+977 vs +91)',

    /* Registered 8 Sep 2026. These 33 suites existed and passed but were never
       in the battery — 35 of the 53 test files in this directory were orphans,
       so "20 passed, 0 failed" was reporting on barely a third of the tests
       actually written. Nothing here is new work; it is the coverage that was
       already paid for and simply not being run. Notably cross-mode-seat-sync
       and cross-mode-hold guard the Private/Sharing physical-bed rule — the one
       invariant that stops the coach being oversold — and neither was running. */
    'bot-parse-test.php'           => 'the smart line reads a real desk message',
    'bot-ladder-test.php'          => 'the bot asks ONE question when unsure, in the writer language; same-as-last berths',
    'seat-mode-map-test.php'       => 'the mode↔bed mapping is a configurable rule set',
    'cross-mode-integrity-test.php' => 'admin seat mutations reason in beds, not labels',
    'cross-mode-seat-sync-test.php' => 'private cabin ⇄ sharing beds: one physical inventory',
    'cross-mode-hold-test.php'     => 'a hold in one mode blocks the bed in the other',
    'seat-layout-test.php'         => 'one 4+2 physical shape everywhere',
    'seat-block-test.php'          => 'a berth taken out of service stays out',
    'per-seat-cancel-test.php'     => 'cancelling one seat leaves the rest intact',
    'emergency-seat-test.php'      => 'the emergency berth is never sold',
    'women-only-test.php'          => 'women-reserved berths refuse a male passenger',
    'reschedule-test.php'          => 'moving a booking to another date',
    'agent-loans-test.php'         => 'loans & advances register agrees with the ledger, cap enforced',
    'agent-kyc-test.php'           => 'KYC verdicts are stamped; the selling gate only bites when switched on',
    'wa-send-scope-test.php'       => 'WhatsApp sends: an agent only about themselves and their own sales, the office about anyone',
    'boarding-other-test.php'      => 'an "Other" pickup / drop is typed, cleaned and printed; configured stops unchanged',
    'agent-360-render-test.php'    => 'the Agent 360 hub renders every tab for every role',
    'passenger-docs-test.php'      => 'passenger ID documents attach, stream behind the gate, and remove',
    'tripstatus-test.php'          => 'the 9-state departure ladder',
    'missed-bus-test.php'          => 'the 24h grace after a departure',
    'counter-mode-test.php'        => 'the desk sells through the same engine',
    'counter-role-test.php'        => 'the counter role sees only what it may',
    'counter-grace-test.php'       => 'counter may sell past the public cut-off',
    'counter-discount-test.php'    => 'counter discount is capped server-side',
    'gender-blank-test.php'        => 'shared berth: women-only / men-only, family on one ticket, blank gender refused',
    'npj-counter-test.php'         => 'Nepal desk sells Rupaidiha -> Gujarat only; Nepal office on every ticket; company locations',
    'location-maps-test.php'       => 'satellite + road pictures of our places behind map_satellite_on (1 = pictures as before, 0 = Nepali road guide text only, no tile asked), road from our own engine',
    'map0-wave0-test.php'          => 'Map Wave 0: no third-party geo host, own Valhalla only, kill switches, retention, forward-key grace, duty window, no placeholder bus',
    'map1-wave1-test.php'          => 'Map Wave 1: an unopened GPS-silent bell rings the owner (30 min apart, 3 per silence, nightly cap, stops when read / Seen / GPS back), tracker health red-amber-green per bus',
    'map2-wave2-test.php'          => 'Map Wave 2: track map halts + border on the road, my own stop, me -> pickup on our engine (walk / road / far / weak / down), push channel trk:<hash> with coach-only frames, satellite on its one allow-listed line',
    'map3-road-line-test.php'      => 'Map Wave 3 (#26): the road line kept up to date on our own engine - stale reasons, leg router, nightly shadow/write with checks, rollback copy, lock, identical line keeps its version',
    'map3-geo-test.php'            => 'Map Wave 3: GPS stop / departed / border / arrived LOG-ONLY (jitter, weak fix, gap pass, depot, idempotent, nothing else written), actual times on the rail, why-late chip, parked coach not near, page alarms follow the GPS',
    'map4-g4-test.php'             => 'map4 SHARI NAV Google-grade pass: colour place pins by kind, our pickup / drop pins (customer stops of running routes only), driving notification + Stop, map ahead small and in coverage, navigator opens offline',
    'wx1-c1-test.php'              => 'office cards: in-charge name/phone/photo, WhatsApp on every card, real map pin first; home pickup map links',
    'agent-isolation-test.php'     => 'an agent never reads another agent’s book',
    'agent-controls-test.php'      => 'agent limits hold under pressure',
    'agent-kind-test.php'          => 'org vs person agent numbering',
    'agent-advance-test.php'       => 'agent advances and the ledger',
    'agent-reassign-test.php'      => 'reassigning a seller moves the commission once',
    'agent-late-book-test.php'     => 'the agent grace window',
    'agent-login-bulk-cancel-test.php' => 'agent sign-in + bulk cancel',
    'public-agent-code-resolver-test.php' => 'a customer-typed SHG-### resolves safely',
    'admin-security-test.php'      => 'the admin door refuses what it should',
    'admin-2fa-test.php'           => 'opt-in admin 2FA',
    'login-name-mobile-test.php'   => 'sign in by name + mobile',
    'settings-json-test.php'       => 'stype=json rows survive a save uneaten',
    'fares-settings-test.php'      => 'fare panel writes what the engine reads',
    'bs-calendar-test.php'         => 'Bikram Sambat calendar conversion',
    'bus-calendar-slot-test.php'   => 'extra buses live in their own slot',
    'export-filters-test.php'      => 'a register exports exactly what it shows',
    'ticket-png-test.php'          => 'the PNG ticket renders and stays fresh',
    'challan-png-test.php'         => 'the bus challan PNG draws the whole coach and stays fresh',
    'chalani-png-test.php'         => 'the chalani PNG pages + who cut the ticket (agent code)',
    'report-pdf-test.php'          => 'report PDFs render',
    'trip-reminder-test.php'       => 'the departure reminder fires once',

    /* Registered with the code they guard (Phase 0 of the self-improving
       system, 8 Sep 2026). Registered in the SAME commit as the feature on
       purpose — a suite added later is a suite that spends its first weeks
       not running. */
    'gemvault-test.php'            => 'the customer vault: one gem per human, sealed from other agents',
    'governor-spine-test.php'      => 'the AI may only touch the data lane; every fault names itself',
    'delivery-sentinel-test.php'   => 'a delivery outage names the right fault, in owner language',
    'whatsapp-retry-policy-test.php' => 'a recovered Meta sender releases the failed-ticket backlog',
    // 13 Sep 2026, registered with the PWA master upgrade it guards.
    'webpush-test.php'             => 'Web Push: RFC 8291 vectors, VAPID signature, subscription store',
    // 19 Sep 2026, registered with the night data audit it guards.
    'data-audit-test.php'          => 'the night audit names the right broken row, and only that one',
    'counter-shift-test.php'       => 'the cash drawer adds up: mine only, frozen at close, never on the sale path',
    'eta-alerts-test.php'          => 'bus-is-near: the right passenger, once, and silence whenever unsure',
    'backup-offsite-test.php'      => 'the off-site backup leaves encrypted, opens with stock openssl, goes once',
    'offline-queue-test.php'       => 'an offline request becomes ONE ticket or a loud failure - never two, never nothing',
    // 21 Sep 2026, registered with the on-VPS booking engine it guards.
    'wa-local-booking-test.php'    => 'the WhatsApp ticket engine sells with no AI key at all',
    // 20 Sep 2026, registered with the WhatsApp assistant it guards.
    'wa-agent-test.php'            => 'the WhatsApp assistant: role, switch, quote-then-confirm, ownership, audit',
    // 22 Sep 2026, registered with the knowledge base it guards.
    'ai-turn-test.php'            => 'the tool loop is bounded: budget, deadline, no repeated write on retry',
    'ai-kb-test.php'              => 'the knowledge base: audience scope, the ai_kb_on switch, an honest redacted miss',
    // 13 Nov 2026, registered with the cost ledger and Control Center it guards.
    'super-ai-test.php'           => 'Super AI: cost ledger, prompt-cache marks, daily ceiling, finance_day is office-only and read-only',
    // 14 Nov 2026, registered with the owner's-number reset exception it guards.
    'office-reset-test.php'       => 'office reset by WhatsApp: only the owner / CEO number, only superadmin or manager, only while switched on',
    // 14 Nov 2026, registered with the keep-alive reminder and the chart link refresh it guards.
    'wa-keepalive-test.php'       => 'office numbers: one free reminder before the 24 h window closes; report chart link signed again when sent',
    // 14 Nov 2026, registered with the owner's / CEO's WhatsApp vault it guards.
    'wa-vault-test.php'           => 'personal vault: owner / CEO numbers only, each sees only its own, encrypted, Drive from Google only',
    // 15 Nov 2026, registered with the staff / agent discount on WhatsApp and Quick Ticket it guards.
    'staff-discount-test.php'     => 'staff discount: % or ₹ read from a WhatsApp order, capped, stored; an agent discount is Cash only and from commission',
    'disc2-discount-test.php'     => 'disc2: every staff door can add a discount (big SmartBook box, live छुट → तिर्ने line from the server quote, Nepal counter tile ?disc=1); same caps + agent-commission rule; no-code agent gets none',
    // 15 Nov 2026 (spec3 gap pass), registered with the features they guard.
    'driver-actions-test.php'     => 'driver app: stop reached / delay / breakdown / SOS stored once, office alerted, manifest without IDs, Maps hand-off',
    'fleet-watch-test.php'        => 'fleet bell: SOS open, GPS silent, over-speed over a minute, off the road line; GPS purge OFF by default; old track links expire',
    'fleet-map-test.php'          => 'fleet map: heading, trail replay thinned and staff-only, status counts',
    'desk-tools-test.php'         => 'desk tools: ID masking + audited reveal, cash aging buckets, cancel bands, email/SMS resend behind OFF switches and CSRF',
    'ticket-requests-test.php'    => 'passenger date-change / seat-cancel REQUESTS: signed key only, rules, cap, rate limits, office bell, Done/Reject; booking never changed',
    'emergency-contact-test.php'  => 'emergency contact: optional on SmartBook, own number ignored, stored, on booking-view and the driver manifest',
    'eta-steps-test.php'          => 'near-stop web push at 15 / 5 min: OFF by default, once per step, silent on stale GPS',
    'customer-security-test.php'  =>'customer + security: per-IP limits, coupon guessing, log redaction word by word, first-booking coupons, promo link only while a coupon runs, real ratings only',
    // 14 Nov 2026, registered with the web research tool and the no-key quality eval they guard.
    'ai-web-research-test.php'    => 'web research: staff and office only, off by default, server blocks replayed unchanged, pause_turn bounded',
    'ai-eval-test.php'            => 'the golden set with no AI key: 88 questions in 6 languages, knowledge scope, offer guard, who may run which tool',
    // 28 Sep 2026, registered with the admin AI panel it guards.
    'ai-panel-test.php'           => 'the panel door: role, liveness, the /api/ temp-password case, separate staging',
    // 28 Sep 2026, registered with the WhatsApp seller gaps they guard.
    'bot-time-test.php'           => 'the time of day is read, and a time word is never the passenger name',
    'wa-advance-test.php'         => 'a bare hello opens a booking, and a near-miss pickup never guesses between two towns',
    // 29 Oct 2026, registered with the S HARI AI master brief build it guards.
    'master-brief-test.php'       => 'Opus 5.5 request shape, the master brief, a no is never a yes, groups say only public facts',
    // 16 Nov 2026, registered with the master prompt v2.0 build (units U1..U7) they guard.
    'u1-login-test.php'               => 'bcrypt cost 12 + rehash, PIN length backfill, lockout countdown, login method logged, driver PIN limit',
    'u2a-customer-live-test.php'      => 'install offer quiet after 2 no, menu install, push card, 60/30 s refresh, near-me rules, notice 24 h',
    'u2a-search-next-time-test.php'   => 'the next-departure banner shows the chosen stop time, not a fixed 1:00 PM',
    'u2b-customer-shell-test.php'     => 'accent fade, picked palette stays fixed, accent preview 5 min, notice_since boot',
    'u3a-wa-inbox-test.php'           => 'per-chat unread, names, status chips, search, reply-time stats, IDF KB search, thumbs',
    'u3a-wa-inbox-render-test.php'    => 'the WhatsApp hub and AI knowledge pages render',
    'u3b-fb-inbox-test.php'           => 'Messenger inbound stored, threads, office reply only inside the 24 h window',
    'u3b-noreply-alert-test.php'      => 'no-reply alert is OFF by default and fires once per number per hour when ON',
    'u3b-pages-render-test.php'       => 'home AI Watch + reply-time tile, Messenger inbox render',
    'u4a-boarding-cutoff-test.php'    => 'past-midnight pickups and retimed buses close at the right minute',
    'u4a-admin-pages-test.php'        => 'map/routes/settings: add point works, checkpoint no 500, counter 403, Mehsana labels, JSON export',
    'u4b-offers-test.php'             => 'offer rules (route, per mobile, first booking, max uses), used offer cannot be deleted, report',
    'u4b-dashboard-test.php'          => 'YTD revenue and the 30-day bookings chart',
    'u4b-ticket-discount-test.php'    => 'ticket PNG/PDF name the discount source',
    'u4b-bulk-tickets-test.php'       => 'bulk CSV tickets: preview, one-shot confirm, no double booking',
    'u5-endpoints-test.php'           => 'AI settings API + inline save: CSRF, permission, preview -> confirm, 2,200 = 2200',
    'u5-easy-settings-test.php'       => 'S Hari AI page: command, No is logged, Yes applies',
    'u6-staff-chrome-test.php'        => 'staff head metas, csrf meta, AI bubble wiring, nav entries, themes page',
    'u7-ai-turns-test.php'            => 'ai_turns row per bot turn with no message text; missing table never breaks a reply',
    // 16 Nov 2026 (later), the "baki kam" build (units W1..W6): every new behaviour ships switched OFF.
    'u8-W1-devices-limit-test.php'    => 'per-role device limit (0 = none), held sign-in, sign the other device out, cancel',
    'u8-W2-offline-test.php'          => 'offline call-back request queued (not a ticket), N queued counter, enquiry accepts callback',
    'u8-W3-ai-staff-test.php'         => 'AI Watch ignore/later, AI-change WhatsApp switch, settings engine, trip delay two-step, Easy Settings keys',
    'u8-W4-wa-bot-test.php'           => 'WhatsApp AI cancel = office request by default, hand-off line and typing switches OFF',
    'u8-W4-wa-inbox-render-test.php'  => 'WhatsApp inbox renders with the hand-off tick',
    'u8-W5-reminder24-test.php'       => '24 h trip reminder OFF by default, claimed once, skipped without the ENUM value',
    'u8-W5-agent-alerts-test.php'     => 'breakdown / SOS reaches the agents only when the switch is ON',
    'u8-W5-wa-cap-test.php'           => 'daily WhatsApp cap: 0 = none, tickets / OTP / bot replies never blocked, 80 % alert once',
    'wa-two-ways-test.php'            => 'WhatsApp two ways: Meta number + AiSensy ticket backup switch (aisensy_mode) on wa-manager, audited',
    'wa-cheapest-test.php'            => 'WhatsApp cheapest sender: Meta vs AiSensy by rate + health, AiSensy ticket with Meta fallback',
    'aisensy-auto-test.php'           => 'AiSensy plan switches both ways on by itself (probe 200) and back to Meta only when it stops; hand choices kept',
    'qa1-nepal-pay-test.php'          => 'Nepal sale pays the Nepal QR only (Fonepay, रू, PNR in remarks) on WhatsApp / pay-image / pay.php / SmartPay; an India sale never gets the Nepal terminal; AiSensy ticket queue via fits, parked tickets released when AiSensy turns on (qa1, 30 Nov)',
    'bank1-portals-test.php'          => 'banking in both portals: agent "Pay the company" deposit (UTR unique, own data only), office Confirm = exactly one cash handover, Reject; a bank credit with the AGT code only suggests; bank URLs always https; customer pay box INR / NPR (bank1, 30 Nov)',
    'bank2-merge-test.php'            => 'ONE pay-the-company system: /me/ Pay company + WhatsApp "jama … UTR" write agent_deposits (AGD-<id>), office WhatsApp CONFIRM = one handover + audit, own never, UTR dedupe across paths; ap_deposit_legacy_on = 1 restores the old path; team.php one queue + legacy rows; review fixes: commissions.pay on WhatsApp + core, old no-UTR request vs deposit never counted twice, member told on every decision, office alert per report, Nepal member in रू, AGD-/# routing (bank2, 30 Nov)',
    'pg1-icici-test.php'              => 'ICICI Orange PG kit: merchantTxnNo up to 20 chars, the bank response hash (false = empty), kit Status Check before any auto-confirm, Generate QR for our amount only, pay_intents (one bank question per 4 s), the animated pay sheet, the return page keeps the customer session (pg1, 30 Nov)',
    'pg3-wave0-test.php'              => 'pg3 Wave 0, measure first: upiLink byte-identical while upi_link_bankqr_on is off, the bank-QR branch (one plain pa only, tested-text hash) + admin/pay-linkcheck.php (super admin, CSRF, audit, O0 grid, decision, guarded switch, a new text turns it OFF); pay funnel beacon (PNR + k, funnel kinds only, 30 rows a booking, known meta words, no IP / UA, no 10-digit numbers, always 204); every pg2 pl_* kind stored by log(); SmartBook fail_code validation vs system; night cover rings once after 10 min, max 3 a night, never cancels (pg3, 30 Nov)',
    'pg2-pay-ux-test.php'             => 'ICICI money only from the bank own Status Check (a return / advice is a hint: re-split signatures, R1000 waits, settlement / refund advices, held = paid but not takeable, one alert), cron asks about unwatched attempts, an open attempt keeps the seat, paylive one bank question per poll, smartpay pg=ok only when the server knows, the pay sheet (zero-wait QR, last UPI app, did-not-open, offline chip, modal, रू), Nepal QR save / share, Pay Lab funnel (pg2, 30 Nov)',
    'pay1-one-page-test.php'          => 'ONE payment page behind pay_one_page_on (off = byte for byte today): every state x owner / public / unverified / staff x .in / .network, no key / card page / poll for the public or staff, Nepal first, the same pa / am / tn / tr as legacy pay.php, native POST + PRG to the own handlers of pay.php (422 screenshot hint, dup / agent-deposit UTR refused, claim on the cod_pending row only), keep-alive, smartpay -> pay.php 302, attempt card, rate limits (pay1, 30 Nov)',
    'pay1-links-test.php'             => 'every pay link builder off / on: shg_pay_url, My Tickets box, SmartBook payPage + payUrl (.in), booking-received WhatsApp keyed for its own number (a Nepal sale never the ₹ bank page), api/book.php payPage + own-seat clash 409 (pay1, 30 Nov)',
    'pay1-bank-freeze-test.php'       => 'bank freeze: the payment folder, bankapi, paycredits, bankmail*, agentdeposits, payqr, payadapter, api/payment.php, api/paylive.php, admin/agent-deposits.php pinned to c3a3977c - except paycredits / bankmail / bankmailaccounts, pinned to their fp1 bytes (the Fonepay Gmail auto-accept the owner asked for, 1 Dec), and api/payment.php at its dup1 bytes (the duplicate-UTR refusal, 2 Dec); paysheet.php = base + the optional appLink argument only; payadapter.php at its adv1 bytes (due() asks a pending advance booking for the advance, 20 Dec); the QR adapter link unchanged (pay1, 30 Nov)',
    'dt1-run-days-test.php'           => 'bus dates odd / even / single: off dates are blocked in every way a row is made, tickets stay, a date closed by hand stays closed, back to every day = as before; one colour per pickup place on the seat map and every chalani (dt1, 27 Dec)',
    'mp27-pos-master-test.php'        => 'the POS for everybody: the counter report (office = all, clerk = own desk, agent = own sales), a manager sells for any counter with its rate and company, a lower price is a capped discount (mp27, 27 Dec)',
    'bp1-big-print-test.php'          => 'the big, dark 80 mm slip: one look for ticket / test print / POS bill, no fact lost; the chalani counter by counter adds up to its strip (bp1, 27 Dec)',
    'sf1-seat-first-test.php'         => 'the tapped berth, the seat board, remote print, passengers requests, the bus calendar',
    'adv1-advance-test.php'           => 'pay an ADVANCE (>= advance_pay_min, India only, switch OFF by default) to hold the seat: pending with one row asking the advance, office confirm verifies it and opens a cod_pending row for the rest, chalani / reports / 80mm / pay page / app box count the advance, cancel refunds 0 (owner 19-20 Dec 2026)',
    'pay1-expire-points-test.php'     => 'an unpaid booking that expires gives its redeemed loyalty points back once (HoldRelease::expireStale -> BookingService::refundPointsOnExpire) (pay1, 30 Nov)',
    'fp1-fonepay-crew-test.php'       => 'Fonepay Gmail alerts: To: this Gmail inside a DKIM signature covering To: (Nepal box, no account digits); the PNR in the remark or the customer RRN claim names the booking; PAID 10 min after the alert (cron releaseWaiting), never beside a counter QR sale of the same NPR, an RRN sent on another booking in any spelling, or an agent deposit; held / failed credits never re-open; amount-only never auto. Ground-staff chalani link ?c= (full phones, names, day total, cash / online / due, days -2..+3, own rate bucket) vs the masked ?k= copy; link keys off the Settings form; Fonepay quick-add never overwrites a box (fp1, 1 Dec)',
    'gst1-ticket-test.php'            => 'CIN and GSTIN together on every ticket, invoice carries the GSTIN only from the registration date, TAX INVOICE only when tax is charged (gst1, 17 Dec)',
    'tk2-early-test.php'              => 'My Bookings and a kept ticket drawn at once: same words, same who-sees-what rule as the real page, nothing kept on the phone runs as code (tk2, 17 Dec)',
    'p2-firstpaint-test.php'          => 'First screen before stylesheets and scripts: the copied styles match the stylesheets of today, every file still loads once in its old order, any mismatch = the old page, switch default off (p2c, 16 Dec)',
    'p2-speed-test.php'               => 'Phase 2 speed: no body:has() in the home stylesheets and every body.ov-* class has its setter, no layout read in the reveal scripts at load, small WebP photo copies (original kept, never larger, broken / foreign / missing files fall back) (p2, 15 Dec)',
    'p1-pg-gate-test.php'             => 'Phase 1 payment gate: the REAL initiate / return / webhook pages over HTTP against a pretend bank - success, failure, timeout, return + advice at the same moment and replays, double click (two paid attempts: one on the ticket, the other HELD), amount tamper, UAT money never approvable (p1, 14 Dec)',
    'p1-proof-test.php'               => 'payment proof rules in submitPaymentProof: a typed UTR and the bank ICICI proof never silently replace each other, one UTR on one booking (named locks, two processes racing), a rejected UAT mark is cleared by a real payment, pay_intent + payment.proof audit with before / after / device (p1, 14 Dec)',
    'p1-risk-test.php'                => 'Verify Payments: bank-verified only with the production Status Check mark, UAT test money can only be rejected, a staff-typed ICICI- refused, a duplicate UTR needs a reason, the bank-feed badge is read-only (p1, 14 Dec)',
    'p1-refund-test.php'              => 'refund desk: approve / paid / decline / re-open one click each under a row lock (one audit row, one message), never above the money received, UTR needed and unique, Held money only lists, nothing automatic (p1, 14 Dec)',
    'dup1-api-utr-test.php'           => 'api/payment.php (the SmartBook card and smartpay form) refuses a UTR already on another booking in any spelling, like pay.php / WhatsApp / the pay-later page: 409, nothing stored, expiry untouched, the other PNR never shown, one audit row; its own UTR again and a fresh UTR still pass; 422 / 403 unchanged (dup1, 2 Dec)',
    'vs1-viasocket-test.php'          => 'viaSocket bridge: every EventBus event (booking / trip / agent) queued for the owner viaSocket flow only while on + an https viaSocket URL is saved; payload (PNR, route, date, seats, names / phone only with pii on), ticked events only, test.* never; sender 200 sent / 5xx retry 1-5-15-60-240 min / 4xx failed / off = skipped / Retry; the API key sealed, sent only as authkey, never drawn; page super admin only, other hosts refused; cron quiet with nothing due (vs1, 2 Dec)',
    'social-posts-test.php'           => 'Facebook post queue: drafts, approve, publish only approved + switch ON, permission error marks failed',
    'u8-W6-facebook-pages-test.php'   => 'FB posts page + nav entry, support inbox shows Facebook source',
    // 16 Nov 2026 (mv3, units X1..X5): the last owner-decision items, every one switched OFF / 0.
    'u9-X1-money-test.php'            => 'return discount, desk luggage + infant fees: totals identical while OFF, ticket lines, no commission',
    'u9-lead-commission-test.php'     => 'commission is worked on the total minus luggage / infant fees; cash due keeps the full total',
    'u9-X2-festival-test.php'         => 'special dates: themes.php editor, SHG_BOOT.festival, head accent + notice strip',
    'u9-X3-login-look-test.php'       => 'login_theme classic = today byte for byte, gold adds only its class',
    'u9-X4-fb-comments-test.php'      => 'FB comments: poll only when ON, permission error once, public reply audited, AI reply rules',
    'u9-X5-settings-import-test.php'  => 'settings import preview / one-shot apply / audit, 60-min texts everywhere, Easy Settings keys',
    'u10-chalani-pdf-pages-test.php'  => 'chalani PDF: special-payment lines keep one sheet page to 21 passengers, a long list continues over pages, nothing off the sheet',
    'u11-Y2-aioffers-test.php'        => 'AI Sahayak makes an offer / coupon OFF (never ON), offer band switches one OFF, 4 new switches in Easy Settings',
    'u11-Y6-themes-test.php'          => 'weekday accent on track / help / pay / verify-ticket = the owner ds.css weekday table, festival pick = index.php',
    'automation-test.php'             => 'automation rules (49/0 since mv5: the old OTP-bypass check rewritten)',
    'u13-S3-bot-polish-test.php'      => 'a help request (मलाई मदद चाहिए) never opens a booking; time words and names kept apart',
    'u11-F1-test.php'                 => 'temporary-password session: no office AI, no /api/, crashing CLI suite exits 1, system notes are not the customer words',
    'u11-F3-test.php'                 => 'SmartBook PNR readable in light theme, inbox Pause row clear of the floating button, follow-up labels, every u11 suite registered',
    /* 19 Nov 2026 (Nepal ops, units u1..u10 + integrators i1..i3), registered with the code they
       guard. u5-ag-payout and u6-cards probe :8963 themselves and skip their HTTP part when it is
       down, so they stay here; tests/u10-seed-lib.php is a helper, never a suite. */
    'u1-wa-ticket-queue-test.php'     => 'WhatsApp ticket queue: an unreached number (customer / second number) gets it free on its next message',
    'u1-wa-tpl-meta-test.php'         => 'registry templates: ready only when approved, refused ones skipped for a while, sync is a GET',
    'u1-wa-pay-cta-test.php'          => 'pending payment = one "Pay" button inside the window; eSewa line for Nepal sales only',
    'u1-wa-reply-pdf-test.php'        => 'bot replies: text then the PDF document, no lone document when the text fails',
    'u2-wa-flow-test.php'             => 'WhatsApp form: ON only once published in this WABA, re-ask keeps the typed mobile + UPI',
    'u2-fb-booking-test.php'          => 'Messenger guided booking only with fb_msgr_form_on + a WhatsApp-proven number, summary + yes first',
    'u2-wa-form-page-test.php'        => 'admin/wa-form.php renders the form status and the dropped-form note',
    'u3-ticket-render-test.php'       => 'ticket pay QR / verify QR / NPR first / map QRs; pending tickets print the live link, COD tickets no pay QR (wx1)',
    // 25 Nov 2026 (mp1 tk), registered with the clean ticket + cash / country pay-QR rule it guards.
    'mp1-ticket-test.php'             => 'clean ticket: paid (cash) = no pay QR + PAID stamp, Nepal QR by country while due, one flag by direction, v2 off = old layout',
    // 25 Nov 2026 (cp1), the "Booked at" GPS line the clean ticket now prints too.
    'cp1-bookgeo-test.php'            => 'booking GPS headers -> booked_lat / lng / place (junk / 0,0 / out of range refused), "Booked at" ticket line',
    'u4-desk-test.php'                => 'sales closing clock per route + channel, office never blocked, Nepal desks and quick agent',
    'u5-ag-staff-headcount-test.php'  => 'staff / office logins earn a head count, not new commission; agents and counter unchanged',
    'u5-ag-payout-test.php'           => 'agent withdrawal request + manual office pay / decline, verify tick only when switched on',
    'u5-ag-fix-test.php'              => 'payout WhatsApp: template first, plain text only when the template did not go',
    'aid1-card-studio-test.php'       => 'Card Studio: five template families x four sides, company + agent halves, Nepal number from Settings, photo fit, saved design',
    'u6-cards-test.php'               => 'ID / visiting cards: royal / modern / heritage, Nepal-first letterhead, bilingual labels, cache keys',
    'u7-remember-login-test.php'      => 'field roles stay signed in N days, office roles N hours, ended by sign-out or password change',
    'u7-customer-remember-test.php'   => 'passengers stay signed in after a proven door, only for customer_remember_days',
    'u7-remember-fix-test.php'        => 'office cap never extended, idle office device refused, relock screen keeps the session',
    'u8-ai-review-test.php'           => 'nightly AI review: per-night and per-month caps, drafts unless autolearn, digest lines',
    'u8-contact-lang-test.php'        => 'contact language: default ne, live hook start, backfill never moves it',
    'u8-stop-timing-test.php'         => 'stop timing learned from GPS: departure for boarding stops, minimum trips before a suggestion',
    'u8-pages-test.php'               => 'AI centre / map pages render; a learned halt is shown read-only',
    'u10-counter-book-test.php'       => 'counter book: desk-wise day totals, an agent with no desk gets its own line',
    'u10-counter-day-report-test.php' => 'counter day report on WhatsApp once per slot, e-mail only when every copy failed',
    'u10-driver-list-test.php'        => 'driver list: first at N passengers, every step, final before departure, phones only when switched on',
    'i1-wa-glue-test.php'             => 'WhatsApp glue across units (19 Nov integrator i1)',
    'i3-agent-cards-login-test.php'   => 'agent / cards / login glue across units (19 Nov integrator i3)',
    'i4-halt-use-time-test.php'       => 'Routes → Halts: GPS-learned halt time + "Use this time" re-posts edit_halt (CSRF, audited)',
    'driver-pair-test.php'            => 'crew phone connect by a one-time office link / QR (19 Nov)',
    'wa-form-link-test.php'           => 'WhatsApp booking link (wa.php) + one-message form, agent code credit (19 Nov)',
    'wa87-e2e-test.php'               => '87 WhatsApp sender end to end: name / date → one booking, pay link, UTR never marks paid, one ticket (19 Nov)',
    'payauto-test.php'                => 'auto-confirm only from a signed provider success: amount / currency / txn / duplicates (19 Nov)',
    'mp1-pay-test.php'                => 'Payment Management: ICICI strict fields, one Nepal QR, Gmail bank alerts + bank webhook -> credits ledger, exact-match auto-confirm only (25 Nov)',
    'mp2-bankgmail-test.php'          => 'bank Gmail boxes from Payment Management: Google sign-in (OAuth+PKCE, sealed tokens), Gmail API reader, per-box rules, Indian INR alerts, amount-only suggestions, never auto (25 Nov mp2)',
    'aihub-test.php'                  => 'AI Command Center + the VPS model as the last rung of the AI ladder (19 Nov)',
    'mp1-login-test.php'              => 'top bar photo / initials + mode badge, login mode cards never change the role, credential actions super-admin only, remember 90 days (25 Nov mp1-lg)',
    'i4-easy-settings-test.php'       => 'Easy Settings: the 19 Nov settings card - whitelist only, CSRF, ranges, JSON / roles / map checks, audited',
    'waai1-agent-test.php'            => 'WhatsApp AI agent: customer memory, trip review, pay reminder, owner dashboard - all off by default (1 Dec)',
    'op5-hold-test.php'               => 'every unpaid hold frees itself in 15-30 min; COD / proof / confirmed never touched (25 Nov)',
    'op5-credit-test.php'             => 'agent credit limit + Stop selling: refused at the limit on every agent door, settlement unblocks, counter never (25 Nov)',
    'op5-trip-expenses-test.php'      => 'trip costs: sum per trip, NPR -> INR, P&L = income - expenses, agent refused (25 Nov op5)',
    'op5-busswap-test.php'            => 'bus swap: guard / smaller bus refused, tickets re-minted, live trip follows, every passenger told once (25 Nov op5)',
    'op5-pax-parcel-reminder-test.php' => 'optional border ID on the desk card + chalani tag, parcel register (CRUD / totals / gate), 2 h reminder pickup map once (25 Nov)',
    'mp1-dayreport-test.php'          => 'seller day = CounterBook (cash + cod, online, due, commission), Nepali bot reply, evening report once, free window only (25 Nov dy)',
    // 25 Nov 2026 (release ch): starts its own php -S on a free port for the HTTP part (skips it if it cannot)
    'mp1-chalani-test.php'            => 'uniform chalani: Total | Cash | Online | Due strip = sum of rows, no double counting, live JSON poll, chalani.export per role, counter money',
    'wx1-a-test.php'                  => 'SmartBook: Nepal timezone opens Nepal -> India + swap, ₹ INR | रू NPR frozen on the sale, BS + AD date chips (25 Nov)',
    'wx1-b-test.php'                  => 'no pay QR on a pay-at-boarding ticket, pickup map QR on every ticket / receipt / app PDF, Nepal pickups = route rows only (25 Nov wx1)',
    'wx1-c2-test.php'                 => 'all agents + partners, bus crew card (switch), onward buses never made up, 20 + 7 kg luggage everywhere, short WhatsApp booking, PNR + phone download (25 Nov)',
    'wx1-pick-test.php'               => 'SmartBook Nepal -> India pickup chips: Nepalgunj office | Rupaidiha parking from the route real rows',
    // 25 Nov 2026 (mp3-bot): the chatbot answers what was asked
    'mp3-bot-test.php'                => 'bot answers what was asked: directory (every place + CEO line), auto-replies silent, gated PNR (last 4 digits) + name search, desk chalani / halkhabar / person, honest fallback, read-only AI tools',
    // 25 Nov 2026 (mp4): QR library, Google client JSON, WhatsApp ticket path after the Meta diagnosis
    'wad1-wa-delivery-test.php'       => 'WhatsApp delivery at Meta (1 Dec 2026): no free message outside the 24 h window (131070), the number hold ends when the person writes, a refused template gets no doomed free copy, trip_events honest after an async failure, ONE reminder retry when it can arrive',
    'mp4-qr-meta-test.php'            => 'payment QR library (CRUD, default, desk override, old QR migrated), Google client_secret JSON, WhatsApp: free in window / template in its synced language / 132001 rescue / 131042 hold / 131070 number hold / parked tickets + one office alert, Meta health card',
    'wx6-test.php'                    => 'Nepal journey (office 4 pm, our auto, 6 pm bus, one service), 5 pm NPT warning, boot coach, ticket styles, nav glide',
    'easy-login-test.php'             => 'easy login: mode, code / mobile, FirstName@2026 until changed, office reset, never superadmin, drivers',
    'fx1-rolemenu-test.php'           => 'admin menu as 8 hubs (admin_hub_menu_on), hub tab strip, phone bottom bar, starter-password nudge',
    // 26 Nov 2026 (fx4): the six slices the fork session built, reviewed and finished here
    'fx1-alertbus-test.php'           => 'call-style ring: events, who hears what, Seen (capped, never an SOS by Seen all), push repeats, quiet hours',
    'fx1-tracking-test.php'           => 'tracking: driver GPS on poor network, stale marker, expired track links, SOS, ETA to the drop',
    'fx1-aiwa-test.php'               => 'WhatsApp bot + AI: own bookings only, no COD pay link, office copy, Nepal pay rules, date-change request',
    'fx1-chalani-test.php'            => 'chalani PNG / PDF / thermal: money strip = sum of rows, BS + AD, masked public link',
    'fx1-agent-test.php'              => 'agent wallet home: own sales / commission / due only, credit banner, sub-agent approval',
    'fx1-counter-test.php'            => 'counter desk: fast entry, NPR first on a Nepal desk, gender never copied, clerk links',
    // 29 Nov 2026 (fx5): security review fixes + ticket truth pass
    'portal1-counter-portal-test.php' => 'counter portals: mobile + password per counter, no WhatsApp code / PIN for agent-counter-scanner, office never enters, starter password / wrong counter / 5 wrong tries refused; the counter that cut a ticket inside its signed QR (portal1)',
    'fx5-roles-test.php'              => 'Bus Control: an agent sees only own passengers + money; payslip needs reports.view',
    'fx5-auth-test.php'               => 'login lock per account (not per typed text), driver PIN lock, change-password limits + 2FA-off needs password',
    'fx5-ticket-test.php'             => 'ticket: BALANCE DUE state + PDF due box, reporting time, seat wrap, extras in sale currency, BS date on web',
    'fx5-clientpdf-test.php'          => 'browser fallback ticket = server ticket: one flag by direction, BS date, Nepali + English COD band',
    'fx5-push-host-test.php'          => 'push only to real browser push services (no SSRF through any subscribe door)',
    'av1-contract-test.php'           => 'API v2: every route in api/v2/routes.php is an operation in docs/api-v2/openapi.yaml and back (Part 2 drafts excepted), handlers exist, every thrown error code is in ApiV2::ERRORS + ERRORS.md, examples are envelopes (av1, 2 Dec)',
    'av1-sajilo-host-test.php'        => 'Sajilo host: OFF / ?classic=1 print nothing (home, agent-home, smartbook byte-identical), ON = #sjHome + B assets + SJ_HOME == /api/v2/home data + csrf/more, no company figure for an agent (av1 k)',
    'sajilo1-cust-test.php'           => 'Sajilo customer home: index.php gate (OFF = no key, <!--sajilo--> blocks stripped, never for staff / the staff door), 41-sajilo.js mount + budget (sj1)',
    'sajilo2-users-gate-test.php'     => 'Sajilo for named staff only: sajilo_ui_users list = only those signed-in staff, everyone else / customer site / drivers keep the old page; blank list = everyone; OFF = nobody (sj2)',
    'av1-send-kill-test.php'          => 'staging kill switch SHG_SEND_DISABLED: absent = senders reach their HTTP layer as before; defined (child process) = every Meta / AiSensy / SMS sender holds with a skipped row, no HTTP call (av1 g)',
    'av1-contacts-test.php'           => 'Nepal contacts: firstDial on "a / b", nepal.tel never empty with 1 or 2 numbers, no dead tel:+, office row from nepal_phone, no old 986-6201375 in code (av1 j)',
    'cb1-p2-safety-test.php'          => 'API v2 Part 2 review fixes: steps after a booking is made never 5xx (PNR always returned), agent held to own sales, COD claim DB fault = 500 not PAY_NOT_OPEN (cb1)',
    // ag1 (3 Dec 2026, review fix): the conductor's page and the staff app share one set of gate rules
    'ag1-scan-page-test.php'          => 'admin/scan.php == ScanGate: GET ?pnr= / POST qr (unsigned, signed, forged, foreign) give ScanGate::check\'s tone + headline, pinned WRONG DATE / CANCELLED words, codes hidden on red, an agent typing another seller\'s PNR gets no verdict',
    'mod1-modules-admin-test.php'     => 'Part 5 modules: migration idempotent, error codes, quote maths, status table, admin/modules.php (manager toggles, super-admin rates + terms, audited) + admin/orders.php (paid needs a txn number, counter cannot cancel), modules_on OFF writes nothing (mod1)',
    'sec1-platform-test.php'          => 'Part 6 (sec1): API v2 monitor from the log (switch OFF = nothing, incidents open / resolve), read-only AI assistant (roles, caps, own facts only), WhatsApp campaign dry run + queue only with wa_campaign_on (free window, no STOP), unproven /home sees own PNRs only',
    // hb1 (4 Dec 2026): हिसाब-किताब सहायक on Home - database only
    'hb1-hisab-bot-test.php'      => 'accounts help: switch OFF by default, Nepali / English words -> sales / commission / cash / due / form, own figures = SellerDay + AgentWallet, own due PNRs only, agent / counter never office, office = CounterBook + DayAccount::missing, read-only (hb1)',
];

/**
 * Extra -d flags for one suite, added only when the runner's own PHP lacks
 * the extension and its DLL is present (19 Nov 2026: u5-ag-payout encrypts
 * the payout bank account with sodium, which php-dev.ini does not load;
 * without it that part of the suite is skipped, not failed).
 */
const SUITE_EXT = [
    'u5-ag-payout-test.php' => ['sodium'],
    'mp2-bankgmail-test.php' => ['sodium'],
];

/**
 * Suites that exist and are NOT run, with the reason. Declared rather than
 * silently omitted: an unlisted test file is invisible, and this directory
 * already lost 35 suites that way. Printed at the end of every run.
 *
 * Empty since 16 Nov 2026 (mv6): automation-test.php (mv5) and
 * boarding-stop-fix-test.php (mv6: picks a seat the women-only rule allows,
 * starts its own php -S, cleans up) were both fixed and now run.
 */
const KNOWN_STALE = [
];

/**
 * Node suites. They need neither the database nor the dev server, so they
 * run every time — but only when node is on PATH; a missing node is
 * reported as a skip rather than silently shrinking the battery.
 */
const NODE_SUITES = [
    'i18n-check.js'          => 'en/hi/ne key parity',
    'offline-ticket-test.js' => 'the ticket survives a deploy and works offline',
    'lazy-retry-test.js'     => 'failed lazy downloads remain retryable without duplicate actions',
    'pay1-js-test.js'        => 'the one payment page in the browser: appLink fallback, SmartBook payUrl + desk watcher, shgPayGo / tkGoldPay tap link, verify nudge after the pay page',
];

/** Need the dev server on :8899 as well as the database. */
const HTTP_SUITES = [
    'e2e-booking-test.php'        => 'whole ticket lifecycle over real HTTP',
    'role-gates-test.php'         => 'every admin page enforces its permission',
    'counter-mode-http-test.php'  => 'staff selling through the customer SPA',
    'feedback-test.php'           => 'post-journey rating: who may rate, and once',
    'beacon-test.php'             => 'the product beacon stores behaviour, never people',
    'pwa-http-test.php'           => 'PWA layer: push key + subscribe gates, seat fill, split-pay, offline page',
    'u10-chalani-extras-test.php' => 'chalani: special payments (luggage / infant) paid or due + pen lines, berth-true free count, no stacked discounts',
    'u11-Y1-pwa-test.php'         => 'staff install chip, staff door registers sw.js, amber offline bar, 1.5 s shell wait, manifest screenshots',
    'u11-Y3-inline-test.php'      => 'inline edit: bus time / price, extra seats, offer value, staff name - same permission, rules and audit as the forms',
    'u11-Y4-comms-test.php'       => 'FB comments tab, inbox Offer link (OFF), AI Centre last-7-days block, AI link that never covers a bottom bar',
    'u11-Y5-agents-test.php'      => 'agent follow-ups (service only), cancel follow-up only when a refund is owed, agent records own COD cash (all OFF)',
    'u11-F2-test.php'             => 'agent money doors: register settlement needs a real UTR, payout request reaches the list, advance in the loans register, receipts, PRG',
    'boarding-stop-fix-test.php'  => 'an empty boarding is backfilled from the searched town, an explicit one round-trips, the ticket renders',
    'u12-G1-temp-pw-pages-test.php' => 'a temporary password gets no staff power outside admin/ (download-*, verify-ticket, me/, team/)',
    'u12-P1-ticket-pay-test.php'  => 'pay at boarding on the ticket (Nepali-first, cash or online), pay.php free UPI/eSewa + UTR claim to the COD queue, never auto-confirmed',
    'u12-P2-chalani-pay-test.php' => 'chalani pay mode per booking (बसमा / नगद / अनलाइन), to-collect total, crew QR to the pay page, no double counting',
    'u13-S1-cabin-test.php'       => 'the berth sharing a cabin with a free women-reserved berth goes to a woman only (couple in one booking allowed)',
    'u13-S2-cod-holder-test.php'  => 'pay-at-boarding cash holder: office/chalani/online settle = commission only, agent holder = commission + cash due',
    // 19 Nov 2026 (Nepal ops): these three need SHG_TEST_BASE (default http://localhost:8963).
    'u9-blueprint-test.php'       => 'pay page app buttons, duplicate UTR refused, office / customer one-word answers, find + resend a ticket',
    'u10-chalani-money-helper-test.php' => 'one chalani money rule on screen, print, CSV, PDF and PNG; NPR desks in NPR',
    'u10-day-close-test.php'      => 'counter day close: one close per desk per day, frozen totals, office only',
    // i2 calls /api/track.php and /api/search.php over curl with no "server down -> skip" probe.
    'i2-desk-ui-test.php'         => 'desk UI glue across units (19 Nov integrator i2)',
    // av1 (2 Dec 2026): needs the dev server at APP_URL (Session A: shg-a :9011)
    'av1-api-v2-test.php'         => 'API v2 Part 1: OFF = 404 API_OFF, envelopes, /seats == api/seats.php, sign-in (token + cookie, pick, PIN, refresh rotation + reuse revoke, removed device = 401, temp password), role home without company figures, /driver/me == action=me',
    'av1-two-doors-test.php'      => '.in <-> .network: noindex only on the staff host, door health check never leaves APP_URL off live, one-time handoff 302 + single use + expiry (av1 i)',
    'vt1-verify-call-test.php'    => 'verify-ticket Call link dials the FIRST number of a "a / b" phone line (Nepal sale), text shows both, India one-number link unchanged (vt1)',
    'mc1-lock-test.php'           => 'lock screen: PIN dots = the stored PIN length (4 / 6), unknown length grows from 4 + OK, other ways behind one button (mc1)',
    'mc1-home-test.php'           => 'staff home launcher: SVG icons, 3 big columns on phones, 14px floor kept, dock 4 items (mc1)',
    'mc1-cards-test.php'          => '5 role card designs (lead / office / agent / crew / nepal), ap_card_role_auto switch, Studio shows 5 tiles (mc1)',
    'mc1-card-print-test.php'     => 'card print queue: roster list, filters, priority order -> team-print.php ids[] in order, access gate (mc1)',
    'vc1-visiting-cards-test.php' => 'visiting cards: 10 templates, front person + WhatsApp QR, back office + 4 buses, PNG, save gate (vc1)',
    'tix1-ticketing-test.php' => 'tix1: sale from later pickups after departure, seat cancel = cash due, ticket message + SMS, move off a cancelled bus, no stale plan on the card',
    'tix2-board-test.php' => 'tix2: boarding list - list mark is not a scan, cash untouched, undo, per-pickup bell',
    'tix2-move-test.php' => 'tix2: a cancelled bus moved to another in one go - same rules, no message, no fare change, double tap safe',
    'tix2-names-test.php' => 'tix2: optional names of companions on every sale card, never blocks a sale',
    'pro1-fixes-test.php' => 'pro1 audit fixes: ticket for a relative, overdue agent cash, discount after re-approval, printed seat on a paper ticket, SOS answer, refused templates, refund words',
    'tkt-ticket-actions-test.php' => 'tkt: ticket buttons after every sale, one tap = one ticket, unguessable link, crew boarding / no-show, no staff code or dead links on the public page',
    'ot1-onetap-test.php'         => 'one-tap ticket: onetap_on default ON, SmartBook card on top (Sajilo quick off), AI name -> gender (party never guessed), one sale with the AI gender + seat, customer card adopts the guess (ot1)',
    'agd1-agent-discount-test.php' => 'agent discount on api/book.php + seat map comes off their commission, Cash only (agd1)',
    'home2-book-hero-test.php'    => 'Home: one-click animated Book ticket (the n tile door + permission) + today\'s tickets table scoped like bookings.php - agent own only, viewer none (home2)',
    'portal1-http-test.php'       => 'counter portals over HTTP: switch off = old login, five doors + own app each, form key, wrong counter, office page, verify page says where the ticket was cut (portal1; dev server at APP_URL)',
    'mg2-manage-grid-test.php'    => 'Home: one-click manage grid under Book (seats, shift seat, chalani, tickets, agent cards, card print, agents, हिसाब) - each tile only with its admin_nav() permission (mg2)',
    'mg3-p1-test.php'           => 'Agents register ID card: no made-up AGR-/STF- refs (could open another person card); no application row -> agent-cards.php?id= (mg3)',
    'mg3-p2-test.php'           => 'seat map: tap-the-new-seat move, women seat toggle in popover, Nepali-first labels, popover actions land on #smMap with a toast (mg3)',
    'mg3-p3-test.php'           => 'seat links carry sid so a 2-bus date opens the right bus (bus-control, manifest, home) (mg3)',
    'mg3-p4-test.php'           => 'customer one-tap card: shg:pax prefill, Sajilo row lands with dir/date + focus, no dead tap, motion-off, FABs quiet (mg3)',
    'mg3-p5-test.php'           => 'staff phone top bar Home key + Nepali offline card for staff /admin pages in sw.js (mg3)',
    'mg3-p6-test.php'           => 'agent Home = home.php grid, money = agent-home.php (My account), Nepali-first My labels, Sajilo staff nav (mg3)',
    'tk1-ticket-autosave-test.php' => 'one-tap ticket saves itself (PNG auto-download, on/off), recognised-customer line, build label api/build.php, open staff pages update themselves, customer app asks every 4 min (tk1)',
    'pb1-one-printer-board-test.php' => 'POS: one printer for a PC, the slip in the sale\'s own answer, berths filled by counter colour with cash / online under the number (pb1)',
    'ec1-one-click-test.php' => 'POS: one printer for a PC, the slip in the sale\'s own answer, berths filled by counter colour with cash / online under the number (pb1)',
    'ob1-onebook-test.php' => 'one-page ticket: time-zone / GPS direction, nearest pickup, most-earning default pickup, pickup map QR + bank UPI QR + UPI apps, mantra on every ticket, WhatsApp-not-sent office bell (ob1)',
    // cb1 (3 Dec 2026): needs the dev server at APP_URL, switches api_v2_book_on + api_v2_loyalty_on flipped and restored by the test
    'cb1-p2-booking-test.php'     => 'API v2 Part 2 booking: OFF = 404, search, hold + SEAT_TAKEN, quote + coupon, book with Idempotency-Key replay + 409 mismatch, no double booking, UTR submit + UTR_USED, ticket gate, cancel request only, loyalty + referral (cb1)',
    // ag1 (3 Dec 2026, Session A Part 3): needs the dev server at APP_URL (or argv[1]); test DB only
    'ag1-agent-api-test.php'      => 'API v2 Part 3 agent / counter: switches OFF = 404 API_OFF, own wallet / sales / tickets only (403), sell Idempotency-Key = one booking, chosen seats, SEAT_TAKEN, deposit / payout = pending / open rows only + audited, offline same uuid = one booking, paid offline item refused + not stored, scan + board once, shift open / close',
    'op1-ops-api-test.php'        => 'API v2 Part 4 /ops: switches OFF = 404 API_OFF, office lists 200 / agent 403, CSV BOM + header, PDF, refund list read only (405), expense photo, crew assign, maintenance (op1)',
    // mod1 (3 Dec 2026): needs the dev server at APP_URL (Session A Part 5 builder: :9015)
    'mod1-modules-api-test.php'   => 'API v2 Part 5: modules_on OFF = 404 API_OFF, MODULE_OFF, rates / terms missing, quote maths, order create + idempotency, UTR proof never confirms, tracking needs the right last 4 digits, office moves audited, cancel = manager only, bus untouched (mod1)',
    // sec1 (3 Dec 2026): base URL = argv / SHG_V2_BASE / APP_URL like av1
    // ap26 (3 Dec 2026): Parts 2 + 5 follow the sec1 proven-number rule (dev server at APP_URL, test DB only)
    'cs1-counter-simple-test.php' => 'simple counter form (people + money): switch OFF = A4 sheet, ON = simple; save = main account at once; India ₹ / Nepal रू never mixed',
    'ap26-proven-session-test.php' =>'quick (unproven) cookie session: /me/loyalty zero + no history, /me/referral no code, /me/orders* + POST /orders 403, points only for a proven session',
    'sec1-security-http-test.php' => 'Part 6 (sec1): new routes OFF = 404, v2 OTP obeys the global ceiling, staff door neutral for unknown numbers, office roles never get an OTP-door token, office token only after a second step (15 min, switch OFF kills it), unproven quick session gets no points / tickets',
    'mc2-role-cards-test.php'     => 'role card family: 5 role keys, ID front/back + 5 visiting looks from the canvas, no PENDING on customer cards, no typed numbers (mc2)',
    'idf1-lead-post-test.php'     => 'lead ID card names the own post: manager = प्रबन्धक · MANAGER, super-admin = निर्देशक · DIRECTOR (idf1)',
    // acct2 (4 Dec 2026): simple agent + password management - big search / cards, one-person reset page
    'acct2-simple-accounts-test.php' => 'people.php big search + cards (password / details / card), login-reset.php?id= one person: reset to FirstName@2026 + copy + WhatsApp, open code login 1 h; super-admin / own account never reset, CSRF + credentials right kept (acct2)',
];

/* ---------------------------------------------------------------------
 *  Guard: never let the battery touch anything but a test database.
 * ------------------------------------------------------------------- */

/**
 * Three independent checks, all of which must pass. Any one of them alone
 * is defeatable by a plausible mistake — a production config copied to a
 * dev box still says APP_ENV=production, and a test database can be
 * created on a remote host.
 */
function assertTestDatabase(): void
{
    $name = defined('DB_NAME') ? (string) DB_NAME : '';
    $host = defined('DB_HOST') ? (string) DB_HOST : '';
    $env  = defined('APP_ENV') ? (string) APP_ENV : '';

    $problems = [];

    if (stripos($name, 'test') === false) {
        $problems[] = "database name '{$name}' does not contain 'test'";
    }

    // DB_HOST may carry a port suffix, e.g. '127.0.0.1;port=3307'.
    $bareHost = strtolower(trim(explode(';', $host)[0]));
    if (!in_array($bareHost, ['127.0.0.1', 'localhost', '::1', ''], true)) {
        $problems[] = "database host '{$bareHost}' is not local";
    }

    if (strtolower($env) === 'production') {
        $problems[] = "APP_ENV is 'production'";
    }

    if ($problems === []) {
        return;
    }

    fwrite(STDERR, "\n  REFUSING TO RUN — this does not look like a test database.\n\n");
    foreach ($problems as $p) {
        fwrite(STDERR, "    - {$p}\n");
    }
    fwrite(STDERR, <<<TXT

    The battery writes real rows: e2e-booking-test.php creates a booking.
    Against production that puts fake sales in the live register.

    Expected: config/config.local.php pointing at 127.0.0.1;port=3307,
    database shari_test. Start the server with .claude/start-db.bat.

    To target a restored dump instead:
        SHG_DB_NAME=shg_restore_test php -c .claude/php-dev.ini tests/run-all.php


    TXT);
    exit(2);
}

/* ---------------------------------------------------------------------
 *  Shared state the suites trip over.
 * ------------------------------------------------------------------- */

/**
 * Every login-related suite authenticates repeatedly from one IP and hits
 * the 5-per-300s admin_login throttle, so a second run of the battery
 * fails for a reason that has nothing to do with the code under test.
 * Documented in reference-local-test-traps: clear it before every run.
 */
function clearRateLimits(): string
{
    try {
        Database::pdo()->exec('DELETE FROM rate_limits');
        return 'cleared';
    } catch (Throwable $e) {
        return 'could not clear (' . $e->getMessage() . ')';
    }
}

/**
 * The SECOND piece of shared state the suites trip over.
 *
 * schedule_unit_locks holds the shared-cabin gender lock. In production it is
 * always recomputed when a cabin empties, because seats are released through
 * Seats::releaseBooking(). Test cleanups, however, tidy up with a raw
 * `DELETE FROM bookings` — which cascades booking_seats but calls no PHP — so
 * every suite that does that can leave a lock behind on a cabin that is now
 * empty. The next suite to want that berth is then refused with "this shared
 * cabin is held for women only", and the failure looks like a code bug in
 * whatever ran second.
 *
 * That made the battery ORDER-DEPENDENT, which is the one thing a battery may
 * not be: a green run has to mean the code is good, not that the suites
 * happened to run in a lucky sequence. Only locks whose cabin has no live
 * seats are dropped, so a genuine lock is never touched.
 */
function clearStaleUnitLocks(): string
{
    try {
        $rows = Database::fetchAll(
            "SELECT schedule_id, unit_key FROM schedule_unit_locks WHERE gender_lock <> 'none'"
        );
        $dropped = 0;
        foreach ($rows as $r) {
            $sid     = (int) $r['schedule_id'];
            $members = Seats::unitSeats((string) $r['unit_key'], Seats::coachForSchedule($sid));
            if ($members === []) {
                continue;
            }
            $ph = [];
            $p  = ['s' => $sid];
            foreach ($members as $i => $m) {
                $ph[]      = ':m' . $i;
                $p['m' . $i] = $m;
            }
            $live = (int) Database::scalar(
                'SELECT COUNT(*) FROM booking_seats
                  WHERE schedule_id = :s AND released_at IS NULL
                    AND seat_no IN (' . implode(',', $ph) . ')',
                $p,
                0
            );
            if ($live === 0) {
                Database::run(
                    'DELETE FROM schedule_unit_locks WHERE schedule_id = :s AND unit_key = :u',
                    ['s' => $sid, 'u' => (string) $r['unit_key']]
                );
                $dropped++;
            }
        }
        return $dropped === 0 ? 'none stale' : ('cleared ' . $dropped . ' on empty cabins');
    } catch (Throwable $e) {
        return 'could not clear (' . $e->getMessage() . ')';
    }
}

/* ---------------------------------------------------------------------
 *  Runner
 * ------------------------------------------------------------------- */

/**
 * Run one suite as a child process using the SAME binary and ini as this
 * one — the winget PHP build loads no php.ini by default, so a child
 * started without -c would fatal in bootstrap.php on a missing PDO driver.
 *
 * @return array{code:int, output:string, seconds:float}
 */
function runSuite(string $file, array $extraIni = []): array
{
    $testsDir = __DIR__;
    $php      = PHP_BINARY;
    $ini      = php_ini_loaded_file();

    $cmd = escapeshellarg($php);
    if ($ini !== false) {
        $cmd .= ' -c ' . escapeshellarg($ini);
    }
    foreach ($extraIni as $directive) {
        $cmd .= ' -d ' . escapeshellarg($directive);
    }
    $cmd .= ' ' . escapeshellarg($testsDir . DIRECTORY_SEPARATOR . $file);

    $started = microtime(true);
    $output  = [];
    $code    = 0;
    exec($cmd . ' 2>&1', $output, $code);

    return [
        'code'    => $code,
        'output'  => implode("\n", $output),
        'seconds' => microtime(true) - $started,
    ];
}

/** Same as runSuite(), for a Node suite. */
function runNodeSuite(string $file): array
{
    $cmd     = 'node ' . escapeshellarg(__DIR__ . DIRECTORY_SEPARATOR . $file);
    $started = microtime(true);
    $output  = [];
    $code    = 0;
    exec($cmd . ' 2>&1', $output, $code);

    return ['code' => $code, 'output' => implode("
", $output), 'seconds' => microtime(true) - $started];
}

/** Pull the suite's own "N passed, M failed" line out for the summary. */
function tally(string $output): string
{
    if (preg_match('/(\d+)\s+passed,\s+(\d+)\s+failed/i', $output, $m) === 1) {
        return "{$m[1]} passed, {$m[2]} failed";
    }
    if (preg_match('/PASS\s+(\d+)\s+WARN\s+(\d+)\s+FAIL\s+(\d+)/i', $output, $m) === 1) {
        return "PASS {$m[1]} WARN {$m[2]} FAIL {$m[3]}";
    }
    return '';
}

/* ---------------------------------------------------------------------
 *  main
 * ------------------------------------------------------------------- */

$args     = array_slice($argv, 1);
$withHttp = in_array('--http', $args, true);
$listOnly = in_array('--list', $args, true);

$suites = CORE_SUITES;
if ($withHttp) {
    $suites = CORE_SUITES + HTTP_SUITES; // '+' keeps the first occurrence, so no duplicate e2e
}

/* tkt (22 Dec 2026): --part=2/4 runs one of n shares. Each share needs its OWN checkout, database server
   and dev server (suites change settings and files). Suites naming a fixed local port all stay in part 1. */
$part = [1, 1];
foreach ($args as $a) {
    if (preg_match('~^--part=(\d+)/(\d+)$~', $a, $m) === 1 && (int) $m[1] >= 1 && (int) $m[1] <= (int) $m[2]) { $part = [(int) $m[1], (int) $m[2]]; }
}
if ($part[1] > 1) {
    $i = 0;
    $suites = array_filter($suites, static function (string $file) use (&$i, $part): bool {
        $fixed = preg_match('~(?:localhost|127\.0\.0\.1):(?!3307|1155)\d{4}~', (string) @file_get_contents(__DIR__ . '/' . $file)) === 1;
        return $fixed ? $part[0] === 1 : ($i++ % ($part[1] - 1)) + 2 === $part[0];
    }, ARRAY_FILTER_USE_KEY);
}

if ($listOnly) {
    echo "\n  battery (" . count($suites) . " suites)\n\n";
    foreach ($suites as $file => $what) {
        printf("    %-32s %s\n", $file, $what);
    }
    echo "
  node suites (always run): " . implode(', ', array_keys(NODE_SUITES)) . "
";
    echo "\n  --http adds: " . implode(', ', array_diff(array_keys(HTTP_SUITES), array_keys(CORE_SUITES))) . "\n";
    echo "  those need the dev server on :8899 (preview_start \"shari-php\").\n";
    echo "\n  NOT run (" . count(KNOWN_STALE) . "):\n";
    foreach (KNOWN_STALE as $file => $why) {
        printf("    %-32s %s\n", $file, $why);
    }
    echo "\n";
    exit(0);
}

assertTestDatabase();

echo "\n";
echo "========================================================\n";
echo "  S Hari Global — pre-deploy battery\n";
echo "========================================================\n";
echo '  database : ' . (defined('DB_NAME') ? DB_NAME : '?')
     . ' on ' . (defined('DB_HOST') ? DB_HOST : '?') . "\n";
echo '  php      : ' . PHP_VERSION . ' (' . (php_ini_loaded_file() ?: 'no ini') . ")\n";
echo '  suites   : ' . count($suites) . ($withHttp ? " (including HTTP)\n" : "\n");
echo '  rate_limits: ' . clearRateLimits() . "\n";
echo '  unit locks : ' . clearStaleUnitLocks() . "\n";
echo "--------------------------------------------------------\n\n";

// curl is not in the committed php-dev.ini on every machine, and the HTTP
// suites are useless without it. Force it on rather than failing obscurely.
$extraIni = [];
if (!extension_loaded('curl')) {
    $extraIni[] = 'extension=php_curl.dll';
    echo "  note: curl not loaded — passing -d extension=php_curl.dll to children\n\n";
}

$missing = [];
$failed  = [];
$passed  = [];
$totalT  = 0.0;

foreach ($suites as $file => $what) {
    $path = __DIR__ . DIRECTORY_SEPARATOR . $file;
    if (!is_file($path)) {
        $missing[] = $file;
        printf("  MISSING  %-32s (no such file)\n", $file);
        continue;
    }

    printf("  running  %-32s %s\n", $file, $what);
    $suiteIni = $extraIni;
    foreach (SUITE_EXT[$file] ?? [] as $ext) {
        $dll = rtrim((string) ini_get('extension_dir'), '\\/') . DIRECTORY_SEPARATOR . 'php_' . $ext . '.dll';
        if (!extension_loaded($ext) && is_file($dll)) {
            $suiteIni[] = 'extension=' . $ext;
        }
    }
    $r       = runSuite($file, $suiteIni);
    $totalT += $r['seconds'];
    $note    = tally($r['output']);

    if ($r['code'] === 0) {
        $passed[] = $file;
        printf("     ok    %-32s %5.1fs  %s\n\n", '', $r['seconds'], $note);
    } else {
        $failed[$file] = $r['output'];
        printf("     FAIL  %-32s %5.1fs  %s  (exit %d)\n\n", '', $r['seconds'], $note, $r['code']);
    }
}

/* ---- Node suites ---------------------------------------------------- */
$probe = []; $pc = 0;
exec('node --version 2>&1', $probe, $pc);

if ($pc !== 0) {
    echo "  SKIPPED  node not on PATH — " . implode(', ', array_keys(NODE_SUITES)) . "

";
    $missing[] = 'node (' . count(NODE_SUITES) . ' suites)';
} else {
    foreach (NODE_SUITES as $file => $what) {
        if (!is_file(__DIR__ . DIRECTORY_SEPARATOR . $file)) {
            $missing[] = $file;
            printf("  MISSING  %-32s (no such file)
", $file);
            continue;
        }
        printf("  running  %-32s %s
", $file, $what);
        $r = runNodeSuite($file);
        $totalT += $r['seconds'];
        $note = tally($r['output']);
        if ($r['code'] === 0) {
            $passed[] = $file;
            printf("     ok    %-32s %5.1fs  %s

", '', $r['seconds'], $note);
        } else {
            $failed[$file] = $r['output'];
            printf("     FAIL  %-32s %5.1fs  %s  (exit %d)

", '', $r['seconds'], $note, $r['code']);
        }
    }
}

echo "--------------------------------------------------------\n";
printf("  %d passed, %d failed, %d missing   (%.1fs)\n",
    count($passed), count($failed), count($missing), $totalT);
echo "========================================================\n";

/* Say out loud what the battery did NOT run. A green line above means
   nothing if two suites quietly sat outside it. */
if (KNOWN_STALE !== []) {
    echo "\n  Deliberately NOT run (" . count(KNOWN_STALE) . " stale suites):\n";
    foreach (KNOWN_STALE as $file => $why) {
        printf("    %-32s %s\n", $file, $why);
    }
}

if ($failed !== []) {
    echo "\n  Output from the failing suites:\n";
    foreach ($failed as $file => $out) {
        echo "\n  ── {$file} " . str_repeat('─', max(0, 40 - strlen($file))) . "\n";
        // The tail is where the assertions and the summary live.
        $lines = explode("\n", rtrim($out));
        // ... but a long suite fails far above its tail: name those lines first (p1, 14 Dec 2026).
        foreach (array_slice($lines, 0, -25) as $line) {
            if (preg_match('/^\s*(\x1b\[[0-9;]*m)*\s*(FAIL\b|✗|✘|not ok\b)/u', $line) === 1) { echo '  ' . $line . "\n"; }
        }
        foreach (array_slice($lines, -25) as $line) {
            echo '  ' . $line . "\n";
        }
    }
    echo "\n";
}

if (!$withHttp) {
    echo "\n  Not run: " . implode(', ', array_diff(array_keys(HTTP_SUITES), array_keys(CORE_SUITES)))
       . "\n  Add --http (needs the dev server on :8899).\n\n";
}

exit($failed === [] && $missing === [] ? 0 : 1);
