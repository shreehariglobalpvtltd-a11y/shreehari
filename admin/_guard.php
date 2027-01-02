<?php
/**
 * =====================================================================
 *  admin/_guard.php — the front door for every admin page.
 *
 *  Boots the app, requires a signed-in staff member (optionally holding
 *  a named permission) and provides the shared branded chrome via
 *  admin_header() / admin_footer(). Include it first on every page:
 *
 *      require __DIR__ . '/_guard.php';
 *      $admin = admin_boot('payments.view');
 * =====================================================================
 */

declare(strict_types=1);

// Guarded like bootstrap.php's own define — an entry point that already
// booted the app (CLI tooling, tests) must not trip a redefinition warning.
if (!defined('SHG_APP')) {
    define('SHG_APP', true);
}
require_once dirname(__DIR__) . '/includes/bootstrap.php';
require_once INCLUDE_PATH . '/fare.php';
require_once INCLUDE_PATH . '/seats.php';
require_once INCLUDE_PATH . '/qr.php';
require_once INCLUDE_PATH . '/pdf.php';
require_once INCLUDE_PATH . '/ticket.php';
require_once INCLUDE_PATH . '/booking.php';
require_once INCLUDE_PATH . '/notify.php';
require_once INCLUDE_PATH . '/tripnotify.php';
require_once INCLUDE_PATH . '/agentwallet.php';
require_once INCLUDE_PATH . '/reportpdf.php';
require_once INCLUDE_PATH . '/livesync.php';
require_once INCLUDE_PATH . '/brand.php';
require_once INCLUDE_PATH . '/opshub.php';   // 6 Nov 2026: recent-first menu, chalani ticks, staff door
require_once __DIR__ . '/_pro.php';             // 7 Nov 2026: the professional look (pc-* components, no emoji in the chrome)
require_once __DIR__ . '/_compat.php';
require_once INCLUDE_PATH . '/staffavatar.php';   // 25 Nov 2026 (mp1-lg): photo / initials + mode badge in the top bar
require_once INCLUDE_PATH . '/rolemenu.php';      // 26 Nov 2026 (fx1): 8 hubs, role menus, tab strip, phone bottom bar

/**
 * Require a signed-in admin (optionally with a permission) and return them.
 */
function admin_boot(string $permission = ''): array
{
    return Auth::requireAdmin($permission);
}

/**
 * The navigation, filtered to what this admin may see.
 *
 * Phase 3 (Control Center): every item now carries a `section` so the
 * sidebar renders grouped headers rather than one flat 20-line strip
 * where "Agent Sales", "Agent Ranking" and "Analytics" all read the
 * same. Order within a section is preserved. Agent view is untouched
 * — a counter agent still sees a lean 3-4 item strip because most
 * items simply fail the permission filter for them.
 *
 * Sections used:
 *   OPERATIONS — the live counter: dashboard, trips, seat map, manifest, fleet, routes
 *   SALES      — bookings, payments, refunds, customer intake
 *   PEOPLE     — agent surfaces + staff management
 *   INSIGHTS   — reports / analytics / ranking
 *   SYSTEM     — scan, messages, activity-log, settings
 *
 * @return array<int, array{href:string, icon:string, label:string, perm:string, section:string}>
 */
function admin_nav(): array
{
    $agentView = Auth::isCounterAgent();

    // 29 Oct 2026 (owner's overhaul prompt, part 2E): the five categories the
    // office asked for, in their words. Pages that already existed but were
    // missing from the menu (payroll, settlements, statements, reschedule, cash
    // book, counters ...) now have a home. Each entry's perm is the perm the page
    // itself boots with, so a link only shows to someone the page will let in.
    /* 6 Nov 2026 (owner: "admin system ajhai simple — option dherai bhayo, ek
       thau merge, euta main ma 2-5 option, tree networking jasto"): five
       trunks in the order the office uses them; each shows its 4-5 everyday
       pages and folds the rest into "＋ थप · More" (admin_nav_main()). */
    $S1 = '👥 2. टिम · Agents & Staff';
    $S2 = '📍 4. ठाउँ · Places & Map';
    $S3 = '🎫 1. टिकट र बस · Tickets & Bus';
    $S4 = '💰 3. पैसा · Money';
    $S5 = '⚙️ 5. सेटिङ र AI · Settings & AI';
    $all = [
        ['href' => 'index.php',        'icon' => 'dashboard', 'label' => 'Dashboard Overview', 'perm' => 'dashboard.view', 'section' => ''],

        // 1. Staff & Agent Management — accounts, codes / IDs / passwords, KYC, salary or commission
        ['href' => 'people.php',       'icon' => 'users',     'label' => 'Agents & Staff · एजेन्ट र स्टाफ', 'perm' => 'staff.manage', 'section' => $S1],   // 29 Oct 2026 (management upgrade 4.1); 6 Nov 2026: the one people page
        ['href' => 'agent-quick.php',  'icon' => 'plus',      'label' => '⚡ Quick Agent + ID Card', 'perm' => 'staff.manage', 'section' => $S1],   // 29 Oct 2026: the office fills the agent form
        ['href' => 'agent-cards.php',  'icon' => 'id-card',   'label' => '🎨 Card Studio · ID + Visiting', 'perm' => 'staff.manage', 'section' => $S1],   // 1 Dec 2026 (aid1): photo + name -> five card designs
        ['href' => 'card-print.php',   'icon' => 'id-card',   'label' => '🖨 कार्ड प्रिन्ट · Card print', 'perm' => 'staff.manage', 'section' => $S1],   // 3 Dec 2026 (mc1): many people's cards on A4, in the office's order
        ['href' => 'visiting-cards.php', 'icon' => 'id-card', 'label' => '🪪 भिजिटिङ कार्ड · Visiting cards', 'perm' => '', 'section' => $agentView ? 'Agents' : $S1],   // 4 Dec 2026 (vc1): 10 templates, front = person + WhatsApp QR, back = office + 4 bus numbers, PNG in one click (own card only unless staff.manage)
        ['href' => 'hub.php',          'icon' => 'grid',      'label' => 'Control Center',   'perm' => 'dashboard.view', 'section' => ''],
        ['href' => 'team.php',         'icon' => 'id-card',   'label' => 'Team & ID Cards',  'perm' => 'commissions.view', 'section' => 'Agents'],
        ['href' => '/me/',             'icon' => 'wallet',    'label' => 'My ID & Wallet',   'perm' => '', 'section' => 'Agents'],
        // 26 Nov 2026 (fx4): an agent's own wallet-style home - today's sales, commission, due, credit, one big Book button (agent_home_on)
        ...($agentView && is_file(__DIR__ . '/agent-home.php') && admin_flag('agent_home_on') ? [['href' => 'agent-home.php', 'icon' => 'wallet', 'label' => '💰 मेरो हिसाब · My account', 'perm' => 'bookings.view', 'section' => 'Agents']] : []),
        // 30 Nov 2026 (bank1): the agent pays the company (UPI / Nepal QR / bank) and reports the UTR; the office confirms
        ...($agentView && is_file(__DIR__ . '/agent-deposits.php') ? [['href' => 'agent-deposits.php', 'icon' => 'wallet', 'label' => '🏦 कम्पनीलाई तिर्नुहोस् · Pay the company', 'perm' => 'bookings.view', 'section' => 'Agents']] : []),
        ['href' => 'agents.php',       'icon' => 'user-cog',  'label' => 'Agents Register (CRM)', 'perm' => 'customers.view', 'section' => $S1],
        ['href' => 'agent.php',        'icon' => 'ticket-alt', 'label' => $agentView ? 'My Agent Dashboard' : 'Master & Sub-Agent Portal', 'perm' => $agentView ? 'bookings.view' : 'commissions.view', 'section' => $S1],
        ['href' => 'staff.php',        'icon' => 'users',      'label' => 'Staff Logins & Passwords', 'perm' => 'staff.manage',   'section' => $S1],
        ['href' => 'permissions.php',  'icon' => 'shield',     'label' => 'Roles & Permissions',    'perm' => 'staff.manage',     'section' => $S1],
        ['href' => 'sessions.php',     'icon' => 'shield',     'label' => 'Sessions & Login Security', 'perm' => 'staff.manage',  'section' => $S1],
        ['href' => 'otp.php',          'icon' => 'shield',     'label' => '🔐 OTP र AiSensy · Login codes & devices', 'perm' => 'staff.manage', 'section' => $S1],   // 30 Nov 2026 (otp1): one OTP system + registered devices
        ...(!Auth::can('staff.manage') && is_file(__DIR__ . '/otp.php') ? [['href' => 'otp.php?tab=devices', 'icon' => 'shield', 'label' => '📱 मेरा यन्त्र · My devices', 'perm' => '', 'section' => $agentView ? 'Agents' : $S1]] : []),   // 30 Nov 2026 (otp1): own registered devices
        ['href' => 'portal-logins.php', 'icon' => 'shield',    'label' => '📍 काउन्टर लगइन · Counter logins', 'perm' => 'staff.manage', 'section' => $S1],   // 25 Dec 2026: mobile + password + counter per person, one door per counter
        ['href' => 'login-reset.php',  'icon' => 'shield',     'label' => '🔑 सजिलो लगइन · Easy login & reset', 'perm' => 'staff.manage', 'section' => $S1],   // 25 Nov 2026: easy door, FirstName@2026 reset
        ['href' => 'login-requests.php', 'icon' => 'shield',   'label' => '🆔 लगइन तयार · Login setup & PIN', 'perm' => 'staff.manage', 'section' => $S1],   // 15 Nov 2026: code-first login
        // 29 Oct 2026 audit: Staff Applications left the menu — one approval
        // queue (Team & Approvals), which links to it. The page is unchanged.
        ['href' => 'team-invite.php',  'icon' => 'mail',       'label' => 'Invites & Renewals',     'perm' => 'customers.view',   'section' => $S1],
        ['href' => 'drivers.php',      'icon' => 'user-solo',  'label' => 'Drivers & Bus Crew',     'perm' => 'drivers.view',     'section' => $S1],
        ['href' => 'driver-app.php',   'icon' => 'user-solo',  'label' => '📲 चालक App · Driver app download', 'perm' => 'drivers.view', 'section' => $S1],   // 25 Nov 2026: native S Hari Driver APK
        // 29 Oct 2026 (management upgrade 3.5): the office's own to-do list - never for an agent login.
        ['href' => 'office-ops.php',   'icon' => 'clipboard',  'label' => 'Office Tasks & Daily Work', 'perm' => $agentView ? 'office.tasks' : 'bookings.view', 'section' => $S1],
        ['href' => 'company.php',      'icon' => 'building',   'label' => 'Pvt Ltd & Branches',     'perm' => 'dashboard.view',   'section' => $S1],
        ['href' => 'ticket-statement.php', 'icon' => 'ticket', 'label' => $agentView ? 'My Ticket Statement · मेरो टिकट' : 'Ticket Statement · कसले कति टिकट', 'perm' => $agentView ? 'bookings.view' : 'commissions.view', 'section' => $S1],   // 9 Nov 2026: who cut how many tickets, date-wise
        ['href' => 'agent-sales.php',  'icon' => 'doc',        'label' => $agentView ? 'My Sales' : 'Agent Sales',        'perm' => $agentView ? 'bookings.view' : 'commissions.view', 'section' => $S1],
        ['href' => 'agent-passengers.php','icon' => 'user-solo','label' => $agentView ? 'My Passengers' : 'Agent Passengers','perm' => $agentView ? 'bookings.view' : 'commissions.view', 'section' => $S1],
        ['href' => 'agent-offline.php','icon' => 'notepad',    'label' => 'Offline / Paper Tickets','perm' => $agentView ? 'bookings.view' : 'commissions.view',  'section' => $S1],
        ['href' => 'agent-ranking.php','icon' => 'trophy',     'label' => 'Agent Rankings',         'perm' => 'dashboard.view',   'section' => $S1],

        // 2. Location Management — pickup / drop points, counters, agents by place, the map
        ['href' => 'routes.php',       'icon' => 'road',      'label' => 'Pickup / Drop Stops & Fares', 'perm' => 'routes.view',  'section' => $S2],
        ['href' => 'fare-book.php',    'icon' => 'card',      'label' => 'भाडा घटाउने, बढाउने · Fare book', 'perm' => 'settings.manage', 'section' => $S2],
        ['href' => 'new-counter.php',  'icon' => 'building',  'label' => 'नयाँ काउन्टर · New counter', 'perm' => 'permissions.manage', 'section' => $S2],
        ['href' => 'login-people.php', 'icon' => 'shield',    'label' => 'लगइन: मोबाइल र जन्म मिति · Login details', 'perm' => 'permissions.manage', 'section' => $S2],
        ['href' => 'counter-pins.php', 'icon' => 'shield',    'label' => 'सबैको PIN · Sign-in PINs', 'perm' => 'permissions.manage', 'section' => $S2],
        ['href' => 'offline-seats.php', 'icon' => 'shield',   'label' => 'अफलाइन सिट · Offline seats', 'perm' => 'permissions.manage', 'section' => $S2],
        ['href' => 'agreements.php',   'icon' => 'user-cog',  'label' => 'Agents by Location (web cards)', 'perm' => 'customers.view', 'section' => $S2],
        ['href' => 'counters.php',     'icon' => 'building',  'label' => 'Counters & Collection',  'perm' => 'reports.view',     'section' => $S2],
        ['href' => 'owner-setup.php',  'icon' => 'shield',    'label' => '🧩 बाँकी भर्ने ठाउँ · Owner setup', 'perm' => 'dashboard.view', 'section' => $S2],   // 19 Nov 2026: driver per bus, map links, ICICI live, Nepal reg / eSewa, Play SHA-256
        ['href' => 'desk-day.php',     'icon' => 'building',  'label' => 'Counter day list (NPJ) · कसले कति काट्यो', 'perm' => 'reports.view', 'section' => $S2],   // 21 Nov 2026
        ['href' => 'day-memo.php',     'icon' => 'building',  'label' => '🧾 दैनिक हिसाब मेमो · Day memo', 'perm' => 'reports.view', 'section' => $S2],   // 19 Nov 2026: the office's paper pad, printable
        ['href' => 'map.php',          'icon' => 'road',      'label' => 'SHARI NAV Live Bus Radar', 'perm' => 'schedules.view', 'section' => $S2],
        ['href' => 'gps-trackers.php', 'icon' => 'road',      'label' => '🛰️ Bus GPS Trackers',     'perm' => 'schedules.manage','section' => $S2],
        ['href' => 'gps-center.php',   'icon' => 'cog',       'label' => '🧭 GPS Control Center',     'perm' => 'schedules.manage','section' => $S2],
        ['href' => '/navigate.html',   'icon' => 'road',      'label' => '🚌 Passenger Live Radar Map','perm' => 'schedules.view', 'section' => $S2],
        ['href' => 'locations.php',    'icon' => 'globe',     'label' => '📍 Our Locations (map · photo · phone)', 'perm' => 'dashboard.view', 'section' => $S2],
        ['href' => 'places.php',       'icon' => 'globe',     'label' => 'Places to Visit',        'perm' => 'dashboard.view',   'section' => $S2],
        ['href' => 'travel-places.php', 'icon' => 'globe',    'label' => '🧭 AI यात्रा सहायता · AI travel help', 'perm' => 'dashboard.view', 'section' => $S2],   // app1 B1 (1 Dec 2026): places the chat may name
        ['href' => 'nav-reports.php',  'icon' => 'shield',    'label' => 'Road Reports',           'perm' => 'dashboard.view',   'section' => $S2],

        // 3. Ticketing & Bus Management — sell, change date / name, cancel, the alternate-day routine
        ['href' => 'nepal-counter.php', 'icon' => 'building', 'label' => 'नेपाल काउन्टर · Nepal counter', 'perm' => 'bookings.view', 'section' => $S3, 'hot' => true],   // 22 Nov 2026
        ['href' => 'quick-ticket.php', 'icon' => 'ticket-alt', 'label' => '🤖 QuickBot Ticket (10s)', 'perm' => 'bookings.view', 'section' => $S3, 'hot' => true],
        // 16 Nov 2026 (v2.0): many tickets from one CSV - the same gate as the SmartBook desk sale
        ...(is_file(__DIR__ . '/bulk-tickets.php') ? [['href' => 'bulk-tickets.php', 'icon' => 'ticket-alt', 'label' => 'धेरै टिकट एकैचोटि · Bulk Tickets (CSV)', 'perm' => 'bookings.view', 'section' => $S3]] : []),
        /* 6 Nov 2026 (owner: "bus fleet ma seat, chalani, bus management — sapai eutai setting vitra"):
           one page for the bus of a date — seats, chalani money, bus number, routes, extra seats, AI. */
        ['href' => 'bus-control.php',  'icon' => 'bus',       'label' => 'Bus Control · बस, सिट, चलानी', 'perm' => 'schedules.view', 'section' => $S3],
        /* ops2 (owner 30 Nov): the 30-minute pickup call list (journey1) had no menu row - only its ring opened it.
           Shown to pickups.call holders who have a list (agent: own sales, counter: own desk, office: all), with the
           open-list count in the label (the hub menu has no badge slot yet; 'badge' carries the number for one). */
        ...((static function () use ($S3): array {
            if (!is_file(__DIR__ . '/pickup-calls.php') || !is_file(INCLUDE_PATH . '/pickupcalls.php') || !Auth::can('pickups.call')) {
                return [];
            }
            require_once INCLUDE_PATH . '/pickupcalls.php';
            $n = PickupCalls::navCount(Auth::admin() ?? []);
            return $n === null ? [] : [['href' => 'pickup-calls.php', 'icon' => 'clock',
                'label' => '📞 फोन गर्नुपर्ने यात्रु · Pickup calls' . ($n > 0 ? ' (' . $n . ')' : ''),
                'perm' => 'pickups.call', 'section' => $S3, 'hot' => $n > 0, 'badge' => $n]];
        })()),
        ['href' => 'qr-codes.php',     'icon' => 'ticket',    'label' => 'टिकटको QR · Ticket QR codes', 'perm' => 'bookings.view', 'section' => $S3],
        ['href' => 'seat-table.php',   'icon' => 'clipboard', 'label' => 'सिट तालिका · Seat table', 'perm' => 'bookings.view', 'section' => $S3],
        ['href' => 'seat-watch.php',   'icon' => 'clipboard', 'label' => 'सिट निगरानी · Seat watch', 'perm' => 'reports.view', 'section' => $S3],
        ['href' => 'bookings.php',     'icon' => 'ticket',    'label' => $agentView ? 'My Tickets' : 'Tickets Register', 'perm' => 'bookings.view', 'section' => $S3],
        ['href' => 'ticket-find.php',  'icon' => 'search',    'label' => '🖨️ टिकट खोज्ने र प्रिन्ट · Find & print ticket', 'perm' => 'bookings.view', 'section' => $S3],   // tkt (22 Dec 2026)
        ['href' => 'trip-tickets.php', 'icon' => 'ticket',    'label' => 'बसका सबै टिकट प्रिन्ट · Print trip tickets', 'perm' => 'bookings.view', 'section' => $S3],
        ['href' => '/index.php?counter=1#/', 'icon' => 'plus', 'label' => '+ Counter Booking', 'perm' => 'bookings.view', 'section' => $S3],
        ['href' => 'reschedule.php',   'icon' => 'calendar-plus',  'label' => 'Change Date / Reschedule', 'perm' => 'bookings.view',  'section' => $S3],
        ['href' => 'missed-bus.php',   'icon' => 'clock',     'label' => 'Missed-bus Rebooking',   'perm' => 'bookings.view',    'section' => $S3],
        ['href' => 'refunds.php',      'icon' => 'refund',    'label' => 'Refunds & Cancellations','perm' => 'refunds.view',     'section' => $S3],
        ['href' => 'ticket-requests.php', 'icon' => 'calendar-plus', 'label' => 'यात्रु अनुरोध · Date / Seat Requests', 'perm' => 'refunds.view', 'section' => $S3],   // 15 Nov 2026 (P6): passengers ask, the office does it by hand
        ['href' => 'wa-queue.php',     'icon' => 'msg',       'label' => 'WhatsApp Tickets',       'perm' => 'bookings.view',    'section' => $S3],
        ['href' => 'schedule.php',     'icon' => 'calendar-plus','label' => 'Bus Routine (alternate days)','perm' => 'schedules.manage','section' => $S3],
        ['href' => 'run-days.php',     'icon' => 'calendar-plus',  'label' => 'बस चल्ने मिति · Bus dates (odd / even / pick)', 'perm' => 'schedules.manage', 'section' => $S3],   // dt1 (27 Dec 2026)
        ['href' => 'calendar.php',     'icon' => 'calendar-plus',  'label' => 'Bus Calendar',           'perm' => 'schedules.manage', 'section' => $S3],
        ['href' => '/routine.php',     'icon' => 'calendar',  'label' => '🗓️ Bus Routine (3 Bus · Live)', 'perm' => 'schedules.view', 'section' => $S3],
        ['href' => 'buses.php',        'icon' => 'bus',       'label' => 'Bus Fleet (AC Sleeper)', 'perm' => 'schedules.view',   'section' => $S3],
        ['href' => 'trips.php',        'icon' => 'clock',     'label' => 'Trips Board',            'perm' => 'schedules.view',   'section' => $S3],
        ['href' => 'trip-dashboard.php','icon' => 'calendar-plus', 'label' => 'Daily Trip View',        'perm' => 'schedules.view',   'section' => $S3],
        ['href' => 'seatmap.php',      'icon' => 'seat',      'label' => 'Seat / Berth Layout Map','perm' => 'schedules.view',   'section' => $S3],
        ['href' => 'extra-seats.php',  'icon' => 'seat',      'label' => 'Extra Seats',            'perm' => 'bookings.view',    'section' => $S3],
        ['href' => 'manifest.php',     'icon' => 'clipboard', 'label' => 'Manifest & Chalani',     'perm' => 'bookings.view',    'section' => $S3],
        // 25 Nov 2026 (op5): small register per bus. 26 Nov 2026 (fx1, owner: "parcel hatdeu"): the link shows only while parcel_book_on = 1
        ...(admin_parcels_on() ? [['href' => 'parcels.php', 'icon' => 'clipboard', 'label' => '📦 पार्सल · Parcels', 'perm' => 'bookings.edit', 'section' => $S3]] : []),
        ['href' => 'scan.php',         'icon' => 'camera',    'label' => 'Scan Boarding QR',       'perm' => 'tickets.scan',     'section' => $S3],
        ['href' => 'printer-setup.php', 'icon' => 'clipboard', 'label' => '🖨️ टिकट प्रिन्टर · Ticket printer', 'perm' => 'bookings.view', 'section' => $S3],   // 25 Dec 2026: 80 / 58 mm, straight to the printer
        ['href' => 'offers.php',       'icon' => 'star',      'label' => 'Offers & Discounts',     'perm' => 'payments.view',    'section' => $S3],
        ['href' => 'customers.php',    'icon' => 'users',     'label' => 'Customer CRM',           'perm' => 'customers.view',   'section' => $S3],
        ['href' => 'enquiries.php',    'icon' => 'mail',      'label' => 'Customer Enquiries',     'perm' => 'customers.view',   'section' => $S3],
        ['href' => 'feedback.php',     'icon' => 'star',      'label' => 'Customer Ratings',       'perm' => 'dashboard.view',   'section' => $S3],

        // 4. Financial Management — every rupee in / out per person: salary, commission, loans, wallet
        ['href' => 'payments.php',     'icon' => 'card',      'label' => 'Verify Payments (UPI/eSewa)', 'perm' => 'payments.view', 'section' => $S4],
        ...(Auth::isSuperadmin() ? [['href' => 'payment-center.php', 'icon' => 'card', 'label' => '💳 Payment Management', 'perm' => 'payments.view', 'section' => $S4]] : []),   // 25 Nov 2026 (mp1): Nepal QR + Gmail bank alerts, India bank API, counter cash - super-admin only
        ['href' => 'money-board.php',  'icon' => 'chart-up',  'label' => '💰 सबै हिसाब · Money board', 'perm' => 'reports.view', 'section' => $S4],   // bk1 (1 Jan 2027): everything on one page
        ['href' => 'money-book.php',   'icon' => 'ledger',    'label' => '🏦 बैंक र नगद · Bank & cash book', 'perm' => 'reports.view', 'section' => $S4],
        ['href' => 'store.php',        'icon' => 'doc',       'label' => '📦 स्टोर · Store & suppliers', 'perm' => 'reports.view', 'section' => $S4],
        ['href' => 'attendance.php',   'icon' => 'users',     'label' => '🗓️ हाजिरी · Attendance', 'perm' => 'reports.view', 'section' => $S4],
        ['href' => 'accounting.php',   'icon' => 'ledger',    'label' => 'Accounting, Loans & Ledgers', 'perm' => 'payments.view', 'also' => 'reports.view', 'section' => $S4],   // 19 Nov: the page also asks reports.view
        ['href' => 'payroll.php',      'icon' => 'users',     'label' => 'Salary / Payroll',       'perm' => 'payments.view', 'also' => 'reports.view', 'section' => $S4],
        ['href' => 'settlements.php',  'icon' => 'refund',    'label' => $agentView ? 'My Settlements' : 'Commission & Wallet Settlements', 'perm' => $agentView ? 'bookings.view' : 'commissions.view', 'section' => $S4],
        ['href' => 'agent-statement.php','icon' => 'doc',     'label' => $agentView ? 'My Monthly Statement' : 'Monthly Statements', 'perm' => 'bookings.view', 'also' => $agentView ? '' : 'commissions.view', 'section' => $S4],
        ['href' => 'agent-360.php',    'icon' => 'chart-up',  'label' => 'Agent 360 (per-person money)', 'perm' => 'customers.view', 'section' => $S4],
        ...(!$agentView && is_file(__DIR__ . '/agent-deposits.php') ? [['href' => 'agent-deposits.php', 'icon' => 'card', 'label' => '🏦 Agent bank deposits · एजेन्ट बैंक जम्मा', 'perm' => 'commissions.view', 'section' => $S4]] : []),   // 30 Nov 2026 (bank1): confirm / reject what agents paid by bank
        ['href' => 'agent-aging.php',  'icon' => 'clock',     'label' => 'Agent Cash Aging · नगद बाँकी दिन', 'perm' => 'reports.view', 'section' => $S4],   // 15 Nov 2026 (P4): 0-7 / 8-15 / 16-30 / 30+ days
        ['href' => 'cash-book.php',    'icon' => 'ledger',    'label' => 'Cash Book',              'perm' => 'bookings.view',    'section' => $S4],
        ['href' => 'day-close.php',    'icon' => 'ledger',    'label' => '🧾 आजको हिसाब · Today account', 'perm' => 'bookings.view', 'section' => $S4],   // ops2 (1 Dec): counter daily cash
        ['href' => 'branch-cash.php',  'icon' => 'ledger',    'label' => '🏦 शाखा हिसाब · Branch cash', 'perm' => 'reports.view', 'section' => $S4],   // ops2 (1 Dec): head-office board
        ['href' => 'office-box.php',   'icon' => 'card',      'label' => '🏦 अफिस UPI बक्स · Office money', 'perm' => 'bookings.view', 'section' => $S4],   // app1226: each office's UPI + cash
        ['href' => 'counter-form.php', 'icon' => 'doc',       'label' => '🧾 काउन्टर फारम · Counter form (A4)', 'perm' => 'bookings.view', 'section' => $S4],   // cc1 (1 Dec): the owner's paper form
        ['href' => 'counter-ho-report.php', 'icon' => 'doc',  'label' => '🏢 HO संकलन विवरण · HO collection report', 'perm' => 'reports.view', 'section' => $S4],   // cc1 (1 Dec): HO daily collection report
        ['href' => 'company-rules.php', 'icon' => 'shield',   'label' => '📋 नियमहरू · Company rules', 'perm' => 'bookings.view', 'section' => $S4],   // acct1 (1 Dec): crew / passenger / counter rules + crew poster
        ['href' => 'shift.php',        'icon' => 'clock',     'label' => 'Shift & Cash Handover',  'perm' => 'bookings.view',    'section' => $S4],
        ['href' => 'reconcile.php',    'icon' => 'ledger',    'label' => 'Money Reconciliation',   'perm' => 'reports.view',     'section' => $S4],
        ['href' => 'pnl.php',          'icon' => 'chart-up',  'label' => 'Profit & Loss (route · agent)', 'perm' => 'reports.view', 'section' => $S4],   // 29 Oct 2026 (management upgrade 4.4)
        ['href' => 'trip-close.php',   'icon' => 'ledger',    'label' => '🏁 ट्रिप बन्द · Trip close', 'perm' => 'reports.view', 'section' => $S4],   // tc1 (1 Jan 2027)
        ['href' => 'trip-expenses.php', 'icon' => 'ledger', 'label' => '⛽ ट्रिप खर्च · Trip expenses', 'perm' => in_array((string) (Auth::admin()['role'] ?? ''), ['superadmin', 'manager', 'accountant', 'counter'], true) ? 'payments.view' : 'reports.view', 'also' => 'payments.view', 'section' => $S4],   // 25 Nov 2026 (op5): per-trip costs + bus profit
        ['href' => 'ops-reports.php',  'icon' => 'chart-up',  'label' => 'Cancellations & Bus Use · रद्द र बस प्रयोग', 'perm' => 'reports.view', 'section' => $S4],   // 15 Nov 2026 (P4)
        ['href' => 'ledger-check.php', 'icon' => 'shield',    'label' => 'Ledger Check (मिलान)',   'perm' => 'commissions.view', 'section' => $S4],
        ['href' => 'analytics.php',    'icon' => 'chart-up',  'label' => 'Executive Analytics',    'perm' => 'dashboard.view',   'section' => $S4],

        // 5. Settings & Configuration — company, WhatsApp AI, logs, backups
        ['href' => 'settings.php',     'icon' => 'cog',       'label' => 'System Settings',        'perm' => 'dashboard.view',   'section' => $S5],
        // 26 Nov 2026 (fx4): the call-style ring - who hears what, quiet hours, test buttons (the page itself decides who may change it)
        ...(is_file(__DIR__ . '/alert-settings.php') && is_file(INCLUDE_PATH . '/alertbus.php') ? [['href' => 'alert-settings.php', 'icon' => 'cog', 'label' => '🔔 घण्टी र सूचना · Ring & alerts', 'perm' => 'dashboard.view', 'section' => $S5]] : []),
        // 26 Nov 2026 (fx1): which menu rows each role sees - the super-admin's page
        ...(Auth::isSuperadmin() && is_file(__DIR__ . '/menu-setup.php') ? [['href' => 'menu-setup.php', 'icon' => 'grid', 'label' => '🧭 मेनु मिलाउने · Menu setup', 'perm' => 'staff.manage', 'section' => $S5]] : []),
        // 16 Nov 2026 (v2.0): the weekly colours customers see (read-only), the same gate as easy-settings.php
        ['href' => 'themes.php',       'icon' => 'theme',     'label' => 'रङ र थिम · Colours & Themes', 'perm' => 'dashboard.view', 'section' => $S5],
        // 16 Nov 2026 (v2.0): the AI assistant page had no menu entry; the server scopes every answer (ai-copilot.php)
        ['href' => 'ai-copilot.php',   'icon' => 'star',      'label' => '🤖 AI सहायक · AI Sahayak', 'perm' => 'bookings.view',    'section' => $S5],
        ['href' => 'wa-manager.php',   'icon' => 'msg',       'label' => 'WhatsApp Manager',       'perm' => 'reports.view',     'section' => $S5],
        ['href' => 'wa-inbox.php',     'icon' => 'msg',       'label' => 'WhatsApp Inbox & Groups', 'perm' => 'customers.view',  'section' => $S5],
        // 16 Nov 2026 (v2.0): the Facebook Messenger chats, the same gate as the WhatsApp inbox
        ...(is_file(__DIR__ . '/messenger-inbox.php') ? [['href' => 'messenger-inbox.php', 'icon' => 'msg', 'label' => 'मेसेन्जर इनबक्स · Messenger Inbox', 'perm' => 'customers.view', 'section' => $S5]] : []),
        ['href' => 'wa-outbox.php',    'icon' => 'msg',       'label' => '📤 WhatsApp outbox',      'perm' => 'marketing.send',   'section' => $S5],   // 30 Oct 2026: official Cloud API sends, contacts, wa.me fallback
        ['href' => 'wa-templates.php', 'icon' => 'msg',       'label' => 'WhatsApp Templates',     'perm' => 'customers.view',   'section' => $S5],
        // 2 Dec 2026 (wc1): offers strip, refer-a-friend, festival calendar, speaking reminders (each page is OFF-switch safe)
        ['href' => 'promo-strip.php',  'icon' => 'star',      'label' => '📢 एप अफर पट्टी · In-app offers', 'perm' => 'payments.view', 'section' => $S5],
        ['href' => 'friend-refs.php',  'icon' => 'users',     'label' => '🤝 साथी ल्याउनुहोस् · Refer a friend', 'perm' => 'payments.view', 'section' => $S5],
        ['href' => 'festivals.php',    'icon' => 'clock',     'label' => '🪔 चाडपर्व पात्रो · Festival calendar', 'perm' => 'customers.view', 'section' => $S5],
        ...(Auth::isSuperadmin() ? [['href' => 'voice-reminders.php', 'icon' => 'msg', 'label' => '🔊 बोल्ने सहायक · Voice reminders', 'perm' => 'dashboard.view', 'section' => $S5]] : []),
        ...(Auth::isSuperadmin() ? [['href' => 'viasocket.php', 'icon' => 'shield', 'label' => '🔗 viaSocket · अरू app जोड्ने', 'perm' => 'dashboard.view', 'section' => $S5]] : []),   // 2 Dec 2026 (vs1): app events -> the owner's viaSocket flow
        ['href' => 'wa-ai-agent.php',  'icon' => 'star',      'label' => '🤖 WhatsApp AI एजेन्ट · WhatsApp AI Agent', 'perm' => 'dashboard.view', 'section' => $S5],   // 1 Dec 2026 (waai1): the owner's one page - chats, bookings, cost, learning, switches
        // 12 Dec 2026 (cb1): SHG सहायक number menu - web + WhatsApp, staff हिसाब; usage, switches, extra FAQ
        ...(is_file(__DIR__ . '/chatbot.php') ? [['href' => 'chatbot.php', 'icon' => 'msg', 'label' => '📋 SHG सहायक मेनु · Chatbot', 'perm' => 'dashboard.view', 'section' => $S5]] : []),
        ['href' => 'ai-brain.php',     'icon' => 'star',      'label' => 'One AI (WhatsApp brain)', 'perm' => 'dashboard.view',  'section' => $S5],
        ['href' => 'ai-hub.php',       'icon' => 'star',      'label' => '🛰 एआई कमाण्ड सेन्टर · AI Command Center', 'perm' => 'dashboard.view', 'section' => $S5],   // 19 Nov 2026: one live picture - channels, S Hari AI, Claude / Gemini / Local AI, outcomes
        ['href' => 'ai-center.php',    'icon' => 'star',      'label' => 'AI Control Center',      'perm' => 'dashboard.view',   'section' => $S5],   // 13 Nov 2026: spend, speed, approvals, tool permissions
        ['href' => 'ai-activity.php',  'icon' => 'shield',    'label' => 'AI Activity',            'perm' => 'dashboard.view',   'section' => $S5],
        ['href' => 'facebook.php',     'icon' => 'msg',       'label' => 'Facebook Messenger AI',  'perm' => 'dashboard.view',   'section' => $S5],   // 1 Nov 2026
        // 16 Nov 2026 (v2.0 P6-8a): Facebook Page posts — draft, approve, the cron posts (social_publish_on, OFF); the same gate as facebook.php
        ...(is_file(__DIR__ . '/social-posts.php') ? [['href' => 'social-posts.php', 'icon' => 'msg', 'label' => '📣 FB पोस्ट · FB posts', 'perm' => 'dashboard.view', 'section' => $S5]] : []),
        // 16 Nov 2026 (v2.0 P6-6b/7b): comments under the Page's posts, public reply (fb_comments_on, OFF); the same gate as messenger-inbox.php
        ...(is_file(__DIR__ . '/fb-comments.php') ? [['href' => 'fb-comments.php', 'icon' => 'msg', 'label' => '💬 FB कमेन्ट · FB comments', 'perm' => 'customers.view', 'section' => $S5]] : []),
        ['href' => 'ai-local.php',     'icon' => 'sparkle',   'label' => 'AI (VPS) & WhatsApp', 'perm' => 'dashboard.view', 'section' => 'Settings'],
        ['href' => 'messages-log.php', 'icon' => 'msg',       'label' => 'WhatsApp & SMS Logs',    'perm' => 'dashboard.view',   'section' => $S5],
        ['href' => 'activity-log.php', 'icon' => 'shield',    'label' => 'Activity & Security Audit','perm'=> 'dashboard.view',  'section' => $S5],
        ['href' => 'backup.php',       'icon' => 'shield',    'label' => 'Backups',                'perm' => 'dashboard.view',   'section' => $S5],
        ['href' => 'health.php',       'icon' => 'shield',    'label' => 'System Health',          'perm' => 'dashboard.view',   'section' => $S5],
    ];

    // 30 Oct 2026 (owner: "euta dashboard — sabai"): the one home leads the menu for every role.
    if (Auth::oneDoorOn()) {
        array_unshift($all, ['href' => 'home.php', 'icon' => 'dashboard', 'label' => '🏠 गृह · Home', 'perm' => '', 'section' => '']);
    }

    // 6 Nov 2026: the AI command + easy settings page leads the settings trunk.
    $esAt = array_search('settings.php', array_column($all, 'href'), true);
    array_splice($all, $esAt === false ? count($all) : (int) $esAt, 0, [[
        'href' => 'easy-settings.php', 'icon' => 'sparkle', 'label' => 'S Hari AI · सेटिङ (बोलेर)', 'perm' => 'dashboard.view', 'section' => $S5,
    ]]);

    $main = admin_nav_main();
    /* 6 Nov 2026 (owner: "jun jun recent ma hunx tyo tyo agaadi aune"): what
       THIS person opens most / most lately leads each trunk, and a page from
       "＋ थप" they keep using is lifted out of the fold (OpsHub::score). */
    $meId  = (int) ((Auth::admin() ?? [])['id'] ?? 0);
    $usage = $meId > 0 ? OpsHub::usage($meId) : [];
    foreach ($all as &$it) {
        // stray one-off sections join their trunk
        if ($it['section'] === 'Agents') { $it['section'] = $S1; }
        if ($it['section'] === 'Settings') { $it['section'] = $S5; }
        $it['main']  = isset($main[$it['href']]);
        $it['score'] = OpsHub::score($usage, (string) $it['href']);
        if (!$it['main'] && $it['score'] >= 4.0) {
            $it['main'] = true;
        }
    }
    unset($it);
    // trunks in their number order (1 Tickets … 5 Settings); unsectioned links stay on top;
    // inside a trunk the most-used first, then the menu order
    $rank = static fn(array $i): int => $i['section'] === '' ? 0 : (int) (preg_match('/(\d)\./', $i['section'], $mm) === 1 ? $mm[1] : 9);
    $keyed = $all;
    uksort($keyed, static fn($a, $b): int => [$rank($all[$a]), -round($all[$a]['score'], 2), $a] <=> [$rank($all[$b]), -round($all[$b]['score'], 2), $b]);

    /* 19 Nov 2026: 'also' = a second permission the page itself asks for (Accounting / Payroll:
       reports.view; Monthly Statements for the office: commissions.view). Without it a counter
       saw the link and got a 403 on the tap. */
    /* own1 (31 Dec 2026): pages about every counter's passengers are not offered to a counter under desk isolation (they refuse it too) */
    $shut = Auth::seesEveryone() ? [] : ['customers.php', 'customer-directory.php', 'customer-duplicates.php', 'customer-ledger.php', 'wa-inbox.php', 'messenger-inbox.php', 'chalan.php'];
    return array_values(array_filter($keyed, static fn(array $i): bool => !in_array((string) $i['href'], $shut, true) && ($i['perm'] === '' || Auth::can($i['perm']))
        && (($i['also'] ?? '') === '' || Auth::can((string) $i['also']))));
}

/** 26 Nov 2026 (fx4): a settings switch that defaults ON, read without ever breaking the menu. */
function admin_flag(string $key, bool $default = true): bool
{
    try {
        return Settings::getBool($key, $default);
    } catch (Throwable $e) {
        return $default;
    }
}

/** 26 Nov 2026 (fx1): is the parcel register switched on? (parcel_book_on, default on in code; live = 0) */
function admin_parcels_on(): bool
{
    try {
        return Settings::getBool('parcel_book_on', true);
    } catch (Throwable $e) {
        return true;
    }
}

/**
 * 26 Nov 2026 (fx1) — the href of the page being drawn, in the menu's own
 * spelling: "bookings.php" for /admin/bookings.php, "/me/" for /me/index.php,
 * "/routine.php" for a root page.
 */
function admin_current_href(): string
{
    $script = (string) ($_SERVER['SCRIPT_NAME'] ?? '');
    if (str_starts_with($script, '/admin/') && substr_count($script, '/') === 2) {
        return substr($script, 7);
    }
    if (str_ends_with($script, '/index.php')) {
        return substr($script, 0, -9);
    }
    return $script;
}

/**
 * 26 Nov 2026 (fx1) — the hub menu of the signed-in person (RoleMenu::build),
 * built once per request; admin_header() and admin_footer() both read it.
 *
 * @param array<int, array<string, mixed>>|null $items admin_nav(), when the caller already has it
 * @return array{main:array, more:array, pages:array}
 */
function admin_hub_menu(?array $items = null, bool $fresh = false): array
{
    static $built = null;
    if ($built === null || $fresh) {   // $fresh: a test that signs in as one role after another
        $me = Auth::admin() ?? [];
        $npDesk = false;
        try {
            $dc = (string) (CounterDesk::forAdmin((int) ($me['id'] ?? 0))['code'] ?? '');
            $npDesk = $dc !== '' && CounterDesk::currency($dc) === 'NPR';
        } catch (Throwable $e) {
            $npDesk = false;
        }
        $items ??= admin_nav();
        if ((string) ($me['role'] ?? '') === 'viewer') {
            /* requireAdmin() sends a view-only login back to the dashboard from every admin/ page outside
               Auth::VIEWER_PAGES - so a row, a tab or a search hit to such a page would only bounce. Root-relative
               links (/me/) are not behind that gate. */
            $items = array_values(array_filter($items, static fn(array $i): bool =>
                str_starts_with((string) $i['href'], '/') || in_array((string) $i['href'], Auth::VIEWER_PAGES, true)));
        }
        $built = RoleMenu::build($items, (string) ($me['role'] ?? ''), ['np_desk' => $npDesk]);
        $built['np_desk'] = $npDesk;
    }
    return $built;
}

/** 26 Nov 2026 (fx1): "नेपाली · English" - the one name the hub menu uses for a page (RoleMenu::pageLabels). */
function admin_hub_label(array $item): string
{
    [$ne, $en] = RoleMenu::pageLabel($item, 'admin_plain');
    return $ne !== '' && $ne !== $en ? $ne . ' · ' . $en : $en;
}

/**
 * 26 Nov 2026 (fx1) — where the page being drawn sits in the hub menu: its hub and its tab, or null.
 * ONE answer for the sidebar, the tab strip and the phone bar, so the three always agree:
 *   1. the page itself, or the menu page it belongs to (RoleMenu::canon - booking-view.php -> bookings.php);
 *   2. else the menu row the page names by hand ($active of admin_header): the exact file first, a part of
 *      the name only after that ("agent" must not light agents.php when agent.php is in the menu).
 * admin_header() asks first (with $active, $fresh); the tab strip and the bar read the remembered answer.
 *
 * @return array{hub:array<string,mixed>, tab:string}|null
 */
function admin_hub_at(?string $active = null, bool $fresh = false): ?array
{
    static $known = false, $at = null;
    if ($known && !$fresh) {
        return $at;
    }
    $built = admin_hub_menu();
    $at = RoleMenu::locate($built, RoleMenu::canon(admin_current_href()));
    $active = (string) $active;
    if ($at === null && $active !== '') {
        $exact = null;
        $part  = null;
        foreach ($built['pages'] as $p) {
            $href = (string) $p['href'];
            if (str_starts_with($href, '/')) {
                continue;
            }
            if ($href === $active || $href === $active . '.php') {
                $exact = $href;
                break;
            }
            if ($part === null && str_contains($href, $active)) {
                $part = $href;
            }
        }
        if (($exact ?? $part) !== null) {
            $at = RoleMenu::locate($built, (string) ($exact ?? $part));
        }
    }
    $known = true;
    return $at;
}

/**
 * 26 Nov 2026 (fx1) — the sidebar as hubs: a "what do you want to do?" box,
 * the role's main rows (max 7, the super-admin 8), every other hub under
 * "＋ थप · More", the last pages under "हालै · Recent". Same links, same
 * permissions as admin_nav(); admin_hub_menu_on = 0 draws the old tree.
 *
 * @param array<int, array<string, mixed>> $items admin_nav()
 */
function admin_hub_side(array $items, string $active): void
{
    $built = admin_hub_menu($items);
    $at    = admin_hub_at($active, true);
    $onKey = $at['hub']['key'] ?? '';

    // the menu search: every page this person may open, hidden ones too
    $find = [];
    foreach ($built['pages'] as $p) {
        $label = admin_hub_label($p);
        $entry = ['u' => RoleMenu::url((string) $p['href']), 'l' => $label,
            'g' => (string) $p['hub_label'] . ((string) $p['tab_label'] !== '' ? ' › ' . (string) $p['tab_label'] : '')];
        $old = admin_plain((string) $p['label']);   // the page's older menu name, so people still find it by the word they know
        if ($old !== '' && !str_contains(mb_strtolower($label, 'UTF-8'), mb_strtolower($old, 'UTF-8'))) {
            $entry['a'] = $old;
        }
        $find[] = $entry;
    }
    echo '<div class="hm-find"><input type="search" id="hmFind" placeholder="कुन काम? · What do you want to do?" autocomplete="off" aria-label="Find a page">'
       . '<div class="hm-find-out" id="hmFindOut" hidden></div></div>';

    /* A hub's other pages are normally one tap away in the tab strip. Two cases have no strip: the page being
       drawn keeps its whole screen (SmartBook, Nepal counter, Home, Scan), or the row opens a page outside the
       staff chrome (/me/). There the hub's other pages are listed under the row instead - else Bulk tickets or
       an agent's own dashboard would have no click path at all. */
    $noTabs = RoleMenu::fullScreen(admin_current_href());
    $office = !empty($built['np_desk']) || Auth::isSuperadmin() || Auth::can('reports.view');   // the Nepal counter home is the office's and the Nepal desk's
    $row = static function (array $hub, bool $on) use ($noTabs, $office): void {
        $badge = $hub['key'] === 'money' ? '<span class="navbadge" id="navBadgePayments" style="display:none"></span>' : '';
        echo '<a class="hm-row' . ($on ? ' on' : '') . ($hub['key'] === 'book' ? ' hot' : '') . '" href="' . Security::e(RoleMenu::url((string) $hub['href'])) . '">'
           . '<span><svg class="a-ic"><use href="#a-' . Security::e((string) $hub['icon']) . '"/></svg></span>'
           . '<b class="sl"><i class="hm-ne">' . Security::e((string) $hub['ne']) . '</i><i class="hm-en">' . Security::e((string) $hub['en']) . '</i></b>' . $badge . '</a>';
        $bare = str_starts_with((string) $hub['href'], '/');
        if ((int) $hub['count'] > 1 && ($bare || ($on && $noTabs))) {
            $kids = '';
            foreach ($hub['tabs'] as $tab) {
                foreach ($tab['items'] as $it) {
                    $href = (string) $it['href'];
                    if ($href === (string) $hub['href'] || ($href === 'nepal-counter.php' && !$office) || (!$bare && str_starts_with($href, '/'))) {
                        continue;
                    }
                    $kids .= '<a class="hm-kid" href="' . Security::e(RoleMenu::url($href)) . '"><span><svg class="a-ic"><use href="#a-' . Security::e((string) $it['icon']) . '"/></svg></span>'
                           . '<b class="sl">' . Security::e(admin_hub_label($it)) . '</b></a>';
                }
            }
            if ($kids !== '') {
                echo '<div class="hm-kids">' . $kids . '</div>';
            }
        }
    };
    foreach ($built['main'] as $hub) {
        $row($hub, $hub['key'] === $onKey);
    }
    if ($built['more'] !== []) {
        $moreOpen = false;
        foreach ($built['more'] as $hub) { if ($hub['key'] === $onKey) { $moreOpen = true; } }
        echo '<details class="side-more hm-more"' . ($moreOpen ? ' open' : '') . '><summary>＋ थप · More (' . count($built['more']) . ')</summary>';
        foreach ($built['more'] as $hub) {
            $row($hub, $hub['key'] === $onKey);
        }
        echo '</details>';
    }
    $recent = array_slice(admin_nav_recent($items, 8), 0, 4);
    if (count($recent) >= 2) {
        echo '<details class="side-more hm-more hm-recent"><summary>हालै खोलेका · Recent</summary>';
        foreach ($recent as $item) {
            echo '<a href="' . Security::e(RoleMenu::url((string) $item['href'])) . '"><span><svg class="a-ic"><use href="#a-' . Security::e((string) $item['icon']) . '"/></svg></span>'
               . '<b class="sl">' . Security::e(admin_hub_label($item)) . '</b></a>';
        }
        echo '</details>';
    }
    echo '<script>window.SHG_MENU_FIND=' . json_encode($find, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT) . ';' . admin_hub_find_js() . '</script>';
}

/** 26 Nov 2026 (fx1): the menu search - type a Nepali or English word, Enter opens the first match; "/" or Ctrl+K puts the cursor in it. */
function admin_hub_find_js(): string
{
    return <<<'JS'
(function(){
  var inp=document.getElementById('hmFind'),out=document.getElementById('hmFindOut'),all=window.SHG_MENU_FIND||[],byKey=false;
  // the search key is built here, not sent: name + old name + hub + link, lower case
  all.forEach(function(p){p.k=(p.l+' '+(p.a||'')+' '+p.g+' '+p.u).toLowerCase();});
  if(!inp||!out)return;
  function esc(s){return String(s).replace(/[&<>"']/g,function(c){return{'&':'&amp;','<':'&lt;','>':'&gt;','"':'&quot;',"'":'&#39;'}[c];});}
  function draw(){
    var q=inp.value.trim().toLowerCase(),side=inp.closest('.side');
    if(side)side.classList.toggle('hm-finding',q!=='');
    if(q===''){out.hidden=true;out.innerHTML='';return;}
    var words=q.split(/\s+/),hits=all.filter(function(p){return words.every(function(w){return p.k.indexOf(w)>=0;});}).slice(0,12);
    out.innerHTML=hits.length?hits.map(function(p){return '<a href="'+esc(p.u)+'"><b>'+esc(p.l)+'</b><small>'+esc(p.g)+'</small></a>';}).join(''):'<p>भेटिएन · Nothing found</p>';
    out.hidden=false;
  }
  inp.addEventListener('input',draw);
  inp.addEventListener('keydown',function(e){
    if(e.key==='Enter'){var a=out.querySelector('a');if(a){e.preventDefault();location.href=a.getAttribute('href');}}
    if(e.key==='Escape'){inp.value='';draw();inp.blur();if(byKey){document.body.classList.remove('nav-open');byKey=false;}}
  });
  document.addEventListener('keydown',function(e){
    var t=e.target,typing=t&&(/^(INPUT|TEXTAREA|SELECT)$/.test(t.tagName)||t.isContentEditable);
    if((e.key==='k'&&(e.ctrlKey||e.metaKey))||(e.key==='/'&&!typing&&!e.ctrlKey&&!e.metaKey&&!e.altKey)){
      e.preventDefault();
      // the drawer exists only on a narrow screen; on a desk the menu is always there (nav-open would hide the AI button)
      if(window.matchMedia&&matchMedia('(max-width:820px)').matches){document.body.classList.add('nav-open');byKey=true;}
      inp.focus();inp.select();
    }
  });
})();
JS;
}

/**
 * 26 Nov 2026 (fx1) — "same job = one place with tabs": under the page title,
 * the tabs of the hub this page belongs to, and the pages of the open tab.
 * Links only - no page is merged or moved. Not drawn on the full-screen
 * selling pages, on a hub with a single page, or with admin_hub_tabs_on = 0.
 */
function admin_hub_tabs(string $active): string
{
    if (!RoleMenu::tabsOn()) {
        return '';
    }
    $here = admin_current_href();
    if (RoleMenu::fullScreen($here)) {
        return '';
    }
    $at = admin_hub_at($active);
    if ($at === null || (int) $at['hub']['count'] < 2) {
        return '';
    }
    $html = '';
    if (count($at['hub']['tabs']) > 1) {
        $html .= '<nav class="hm-tabs" aria-label="' . Security::e((string) $at['hub']['en']) . '">';
        foreach ($at['hub']['tabs'] as $tk => $tab) {
            $html .= '<a' . ((string) $tk === $at['tab'] ? ' class="on" aria-current="true"' : '') . ' href="' . Security::e(RoleMenu::url((string) $tab['items'][0]['href'])) . '">'
                   . '<b>' . Security::e((string) $tab['ne']) . '</b><small>' . Security::e((string) $tab['en']) . '</small></a>';
        }
        $html .= '</nav>';
    }
    $pages = $at['hub']['tabs'][$at['tab']]['items'] ?? [];
    if (count($pages) > 1) {
        $html .= '<nav class="hm-sub" aria-label="Pages">';
        foreach ($pages as $p) {
            $html .= '<a' . ((string) $p['href'] === $here ? ' class="on" aria-current="page"' : '') . ' href="' . Security::e(RoleMenu::url((string) $p['href'])) . '">'
                   . Security::e(admin_hub_label($p)) . '</a>';
        }
        $html .= '</nav>';
    }
    if ($html !== '') {   // a phone shows 3-4 tabs: bring the open one into view (scrollLeft, so the page itself never jumps)
        $html .= '<script>document.querySelectorAll(".hm-tabs .on,.hm-sub .on").forEach(function(a){var n=a.parentNode;n.scrollLeft=Math.max(0,a.offsetLeft-n.offsetLeft-12);});</script>';
    }
    return $html;
}

/**
 * 26 Nov 2026 (fx1) — phones: the role's first four rows as a bottom bar, the
 * fifth button opens the whole menu. Not on the full-screen selling pages
 * (SmartBook has its own Pay bar there) and not with admin_bottom_bar_on = 0.
 */
function admin_hub_bar(): string
{
    if (!RoleMenu::bottomBarOn() || RoleMenu::fullScreen(admin_current_href())) {
        return '';
    }
    try {
        $built = admin_hub_menu();
    } catch (Throwable $e) {
        return '';
    }
    if (count($built['main']) < 2) {
        return '';
    }
    $at = admin_hub_at();
    $onKey = $at['hub']['key'] ?? '';
    $html = '<nav class="hm-bar" aria-label="Main menu">';
    foreach (array_slice($built['main'], 0, 4) as $hub) {
        $html .= '<a' . ($hub['key'] === $onKey ? ' class="on" aria-current="true"' : '') . ' href="' . Security::e(RoleMenu::url((string) $hub['href'])) . '" aria-label="' . Security::e($hub['ne'] . ' · ' . $hub['en']) . '">'
               . '<svg class="a-ic"><use href="#a-' . Security::e((string) $hub['icon']) . '"/></svg><b>' . Security::e((string) $hub['ne']) . '</b></a>';
    }
    $html .= '<button type="button" onclick="document.body.classList.toggle(\'nav-open\')" aria-label="More"><svg class="a-ic"><use href="#a-grid"/></svg><b>थप</b></button>';
    return $html . '</nav><script>document.body.classList.add("hm-has-bar");</script>';
}

/**
 * 26 Nov 2026 (fx1) — the staff opening scene: the logo is revealed and the
 * real coach (the same cut-out photo as the customer boot scene) glides in on
 * its road, 1.2 s in all, then the page is simply there underneath.
 *
 * Once per browser session (sessionStorage), one tap or any key skips it, and
 * it is never shown to someone who asked for less motion (the system setting
 * or the app's own shg:motion = reduced), on a print view or inside a frame.
 * It is an overlay over a page that has already loaded - it delays nothing.
 * staff_boot_scene_on = 0 switches it off.
 */
function admin_boot_scene(): string
{
    try {
        if (!Settings::getBool('staff_boot_scene_on', true)) {
            return '';
        }
    } catch (Throwable $e) {
        return '';
    }
    $flags = '<span class="sbt-duo">' . Brand::flagSvg('IN', 34, 'en', true) . '<i><u></u></i>' . Brand::flagSvg('NP', 44, 'en', true) . '</span>';
    return str_replace('<!--flags-->', $flags, <<<'HTML'
<div id="shgStaffBoot" aria-hidden="true" hidden><div class="sbt-in"><span class="sbt-logo"><img data-src="/assets/img/logo-mark-tm.webp" width="439" height="228" alt="" decoding="async"></span><!--flags-->
<span class="sbt-bus"><i class="sbt-road"></i><img data-src="/assets/img/hd/bus-cutout-t.webp" width="480" height="240" alt="" decoding="async"></span><b>S Hari Manage</b></div></div>
<style>
/* shown ONLY by the script's sbt-on class: an author display rule would beat the hidden attribute and cover every page */
#shgStaffBoot{display:none}
#shgStaffBoot.sbt-on{position:fixed;inset:0;z-index:2147483000;display:grid;place-items:center;background:radial-gradient(120% 90% at 50% 35%,#FFFFFF 0%,#EEF3FB 70%);transition:opacity .22s ease}
#shgStaffBoot.sbt-out{opacity:0;pointer-events:none}
#shgStaffBoot .sbt-in{text-align:center;color:#13244A}
#shgStaffBoot .sbt-logo{display:block;width:min(46vw,190px);margin:0 auto}
#shgStaffBoot img{visibility:hidden}
#shgStaffBoot.sbt-go img{visibility:visible}
#shgStaffBoot .sbt-logo img{display:block;width:100%;height:auto;clip-path:inset(0 100% 0 0)}
#shgStaffBoot.sbt-go .sbt-logo img{animation:sbtDraw .55s .05s cubic-bezier(.55,.1,.35,1) forwards}
#shgStaffBoot .sbt-bus{display:block;position:relative;width:min(62vw,250px);margin:8px auto 4px;padding-bottom:10px;overflow:hidden}
#shgStaffBoot .sbt-bus img{display:block;width:100%;height:auto;transform:translateX(-115%);will-change:transform}
#shgStaffBoot.sbt-go .sbt-bus img{animation:sbtGlide .8s .25s cubic-bezier(.2,.8,.25,1) forwards}
/* 26 Dec 2026 (owner: both flags in the opening scene): India from the left, Nepal from the right, the road between */
#shgStaffBoot .sbt-duo{display:flex;align-items:center;justify-content:center;gap:9px;height:46px;margin:8px 0 0}
#shgStaffBoot .sbt-duo svg{opacity:0;flex:none}
#shgStaffBoot .sbt-duo i{display:block;width:70px;height:4px;border-radius:2px;overflow:hidden;background:rgba(19,36,74,.14)}
#shgStaffBoot .sbt-duo u{display:block;height:100%;background:linear-gradient(90deg,#FF9933,#138808 46%,#003893 54%,#DC143C);transform:scaleX(0);transform-origin:0 50%}
#shgStaffBoot.sbt-go .sbt-duo svg:first-child{animation:sbtFlagL .4s .1s ease-out forwards}
#shgStaffBoot.sbt-go .sbt-duo svg:last-child{animation:sbtFlagR .4s .18s ease-out forwards}
#shgStaffBoot.sbt-go .sbt-duo u{animation:sbtWay .45s .32s ease-out forwards}
@keyframes sbtFlagL{from{opacity:0;transform:translateX(-36px)}to{opacity:1;transform:none}}
@keyframes sbtFlagR{from{opacity:0;transform:translateX(36px)}to{opacity:1;transform:none}}
@keyframes sbtWay{to{transform:none}}
#shgStaffBoot .sbt-road{position:absolute;left:0;right:0;bottom:0;height:10px;border-radius:5px;background:linear-gradient(#3b4252,#2b303c)}
#shgStaffBoot b{display:block;font-size:17px;letter-spacing:.5px;opacity:0}
#shgStaffBoot.sbt-go b{animation:sbtUp .3s .6s ease-out forwards}
@keyframes sbtDraw{to{clip-path:inset(0 0 0 0)}}
@keyframes sbtGlide{to{transform:none}}
@keyframes sbtUp{from{opacity:0;transform:translateY(6px)}to{opacity:1;transform:none}}
@media print{#shgStaffBoot,#shgStaffBoot.sbt-on{display:none!important}}
</style>
<script>(function(){var s=document.getElementById('shgStaffBoot');if(!s)return;
function drop(){if(s.parentNode)s.parentNode.removeChild(s);}
try{if(window.top!==window.self)return drop();if(sessionStorage.getItem('shg_staff_boot'))return drop();sessionStorage.setItem('shg_staff_boot','1');
if((window.matchMedia&&matchMedia('(prefers-reduced-motion:reduce)').matches)||localStorage.getItem('shg:motion')==='reduced')return drop();
if(window.matchMedia&&matchMedia('print').matches)return drop();}catch(e){return drop();}
var done=false,gone=false,left=0,imgs=s.querySelectorAll('img[data-src]');function out(){if(done)return;done=true;s.classList.add('sbt-out');setTimeout(function(){if(s.parentNode)s.parentNode.removeChild(s);},260);}
function go(){if(gone)return;gone=true;s.classList.add('sbt-go');setTimeout(out,1200);}
/* the pictures first (cached after the first time); the scene starts when both are in, or after 0.5 s without them */
Array.prototype.forEach.call(imgs,function(i){left++;i.onload=i.onerror=function(){if(--left<=0)go();};i.src=i.getAttribute('data-src');});
s.hidden=false;s.classList.add('sbt-on');setTimeout(go,500);s.addEventListener('pointerdown',out);document.addEventListener('keydown',out,{once:true});})();</script>
HTML);
}

/**
 * 26 Nov 2026 (fx1) — a soft nudge for someone still signing in with the
 * office's starter password (FirstName@2026, admins.pw_is_default = 1): one
 * line under the page title with a link to "change password". It never
 * blocks anything, hides for the day when closed, and is not shown on the
 * full-screen selling pages. The answer is remembered in the session for ten
 * minutes, so it costs one tiny query now and then, not one per page.
 * default_pw_nudge_on = 0 switches it off.
 */
function admin_default_pw_nudge(): string
{
    try {
        if (!Settings::getBool('default_pw_nudge_on', true) || RoleMenu::fullScreen(admin_current_href())) {
            return '';
        }
        $me = Auth::admin() ?? [];
        $id = (int) ($me['id'] ?? 0);
        if (basename((string) ($_SERVER['SCRIPT_NAME'] ?? '')) === 'change-password.php') {
            unset($_SESSION['fx1_pwdef']);   // they are changing it now: ask the database again on the next page
            return '';
        }
        // a door where no password is typed (WhatsApp code, PIN ...) has nothing to nudge about; the easy door is the one
        // that takes FirstName@2026, and Auth marks its session via_otp too - so it is let through by name
        if ($id <= 0 || (string) ($me['role'] ?? '') === 'superadmin' || (!empty($me['via_otp']) && (string) ($me['via'] ?? '') !== 'easy')) {
            return '';
        }
        $memo = $_SESSION['fx1_pwdef'] ?? null;
        if (!is_array($memo) || (int) ($memo['id'] ?? 0) !== $id || (int) ($memo['at'] ?? 0) < time() - 600) {
            $on = false;
            if (is_file(INCLUDE_PATH . '/easylogin.php')) {
                require_once INCLUDE_PATH . '/easylogin.php';
                $row = Database::fetch('SELECT * FROM admins WHERE id = :i', ['i' => $id]);
                $on  = is_array($row) && array_key_exists('pw_is_default', $row) && (int) $row['pw_is_default'] === 1
                    && EasyLogin::defaultOn() && EasyLogin::adminDefaultActive($row);
            }
            $memo = ['id' => $id, 'at' => time(), 'on' => $on];
            $_SESSION['fx1_pwdef'] = $memo;
        }
        if (empty($memo['on'])) {
            return '';
        }
    } catch (Throwable $e) {
        return '';
    }
    return '<style>.hm-nudge{display:flex;flex-wrap:wrap;align-items:center;gap:8px 12px;margin:0 0 12px;padding:10px 14px;border:1px solid #f5c98a;border-radius:12px;background:#fff7ea;color:#5b3200;font-size:14px;line-height:1.45}'
         . '.hm-nudge[hidden]{display:none}.hm-nudge>span{flex:1 1 220px}.hm-nudge .btn{min-height:40px}.hm-nudge button{min-height:40px;padding:6px 12px;border:0;border-radius:10px;background:none;color:inherit;font:inherit;font-weight:600;text-decoration:underline;cursor:pointer}'
         . ':root[data-theme="dark"] .hm-nudge{background:#3a2a10;border-color:#7a5a20;color:#ffe2b0}@media print{.hm-nudge{display:none!important}}</style>'
         . '<div class="hm-nudge" id="hmPwNudge" hidden><span>🔑 <b>आफ्नो पासवर्ड बनाउनुहोस्</b> — अहिले कार्यालयले दिएको सुरुको पासवर्ड चल्दैछ। '
         . '<span lang="en">You are still on the starter password.</span></span>'
         . '<a class="btn" href="/admin/change-password.php">पासवर्ड बदल्ने · Change</a>'
         . '<button type="button" aria-label="Later" onclick="try{localStorage.setItem(\'shg_pw_nudge\',new Date().toDateString());}catch(e){}this.parentNode.hidden=true">पछि · Later</button></div>'
         . '<script>try{if(localStorage.getItem("shg_pw_nudge")!==new Date().toDateString())document.getElementById("hmPwNudge").hidden=false;}catch(e){document.getElementById("hmPwNudge").hidden=false;}</script>';
}

/** 26 Nov 2026 (fx1): the look of the hub menu, its search, the tab strip and the phone bottom bar. */
function admin_hub_css(): string
{
    return <<<'CSS'
.hm-find{position:relative;margin:2px 2px 8px}
.hm-find input{width:100%;height:40px;padding:0 12px;border:1px solid var(--line);border-radius:10px;background:var(--bg,#f4f6fb);color:var(--ink);font:inherit;font-size:13.5px}
.hm-find input:focus{outline:2px solid var(--navy);outline-offset:1px}
.hm-find-out{margin-top:6px}
.hm-find-out a{display:block!important;padding:8px 10px!important}
.hm-find-out a b{display:block;font-weight:650}
.hm-find-out a small{display:block;font-size:11.5px;color:var(--mut)}
.hm-find-out p{margin:8px 10px;font-size:13px;color:var(--mut)}
.side.hm-finding>.hm-row,.side.hm-finding>.hm-more,.side.hm-finding>.hm-kids{display:none}
.hm-kids{margin:0 0 4px 20px;border-left:1px solid var(--line)}
.side .hm-kids a{padding:7px 10px;font-size:13px;min-height:36px}
.side a.hm-row{padding:10px 10px;font-size:14px;font-weight:600;min-height:44px}
.side a.hm-row .sl{display:flex;flex-direction:column;line-height:1.2}
.hm-row .hm-ne,.hm-row .hm-en{font-style:normal}
.hm-row .hm-en{font-size:11.5px;font-weight:500;color:var(--mut)}
.hm-more{margin-top:6px;border-top:1px solid var(--line);padding-top:4px}
.hm-tabs,.hm-sub{display:flex;gap:6px;overflow-x:auto;scrollbar-width:none;-webkit-overflow-scrolling:touch;margin:0 0 10px;padding:2px 0}
.hm-tabs::-webkit-scrollbar,.hm-sub::-webkit-scrollbar{display:none}
.hm-tabs a{flex:0 0 auto;display:flex;flex-direction:column;justify-content:center;min-height:44px;padding:5px 14px;border-radius:12px;border:1px solid var(--line);background:var(--card);color:var(--ink);text-decoration:none;line-height:1.2}
.hm-tabs a b{font-size:14px;font-weight:650}
.hm-tabs a small{font-size:11px;color:var(--mut)}
.hm-tabs a.on{background:var(--navy);border-color:var(--navy);color:#fff}
.hm-tabs a.on small{color:rgba(255,255,255,.82)}
.hm-sub{margin-top:-4px;border-bottom:1px solid var(--line)}
.hm-sub a{flex:0 0 auto;display:flex;align-items:center;min-height:40px;padding:6px 12px;color:var(--mut);text-decoration:none;font-size:13.5px;font-weight:600;border-bottom:3px solid transparent;white-space:nowrap}
.hm-sub a.on{color:var(--navy);border-bottom-color:#F07C1F}
:root[data-theme="dark"] .hm-tabs a.on{background:#9cc0ff;border-color:#9cc0ff;color:#0B1220}
:root[data-theme="dark"] .hm-tabs a.on small{color:#0B1220}
:root[data-theme="dark"] .hm-sub a.on{color:#cfe0ff}
.hm-bar{display:none}
@media(max-width:600px){
  .hm-find{margin:2px 6px 10px}
  .hm-find input{height:48px;font-size:16px}
  .side a.hm-row{font-size:17px;min-height:54px}
  .side .hm-kids a{font-size:15px;min-height:46px}
  .hm-row .hm-en{font-size:13px}
  .hm-bar{position:fixed;left:0;right:0;bottom:0;z-index:28;display:grid;grid-auto-flow:column;grid-auto-columns:1fr;gap:2px;padding:6px 6px calc(6px + env(safe-area-inset-bottom,0px));background:var(--card);border-top:1px solid var(--line);box-shadow:0 -8px 22px -14px rgba(0,0,0,.35)}
  .hm-bar a,.hm-bar button{display:flex;flex-direction:column;align-items:center;justify-content:center;gap:2px;min-height:52px;padding:4px 2px;border:0;border-radius:12px;background:none;color:var(--mut);font:inherit;text-decoration:none;cursor:pointer}
  .hm-bar .a-ic{width:22px;height:22px}
  .hm-bar b{font-size:12px;font-weight:650;white-space:nowrap;overflow:hidden;text-overflow:ellipsis;max-width:100%}
  .hm-bar a.on{color:var(--navy);background:rgba(29,79,163,.10)}
  :root[data-theme="dark"] .hm-bar a.on{color:#cfe0ff;background:rgba(156,192,255,.14)}
  .hm-bar a:active,.hm-bar button:active{transform:scale(.94)}
  body.hm-has-bar main.wrap{padding-bottom:calc(84px + env(safe-area-inset-bottom,0px))}
  body.hm-has-bar{--admin-fab-bottom:calc(80px + env(safe-area-inset-bottom,0px))}
  body.hm-has-bar .bulk-bar{bottom:calc(76px + env(safe-area-inset-bottom,0px))}
  /* pages with their own sticky action bar: payments / agent ranking read --mnav-h, the three save bars sat on bottom:0 */
  body.hm-has-bar{--mnav-h:calc(66px + env(safe-area-inset-bottom,0px))}
  body.hm-has-bar .ap-save,body.hm-has-bar .co-save,body.hm-has-bar .ct-save,body.hm-has-bar [data-adm-bottom-bar]{bottom:calc(68px + env(safe-area-inset-bottom,0px))}
  body.nav-open .hm-bar{display:none}
}
@media print{.hm-tabs,.hm-sub,.hm-bar,.hm-find{display:none!important}}
@media (prefers-reduced-motion:reduce){.hm-bar a:active,.hm-bar button:active{transform:none}}
CSS;
}

/**
 * 6 Nov 2026 — the everyday pages of each trunk (shown open); every other
 * page of that trunk folds under "＋ थप · More". Order inside a trunk stays
 * the order of admin_nav().
 *
 * @return array<string, true>
 */
function admin_nav_main(): array
{
    /* 19 Nov 2026 (owner: "agent ko lagi chahine matra, baki merge"): an agent sees only the
       pages of a selling day - cut a ticket, my tickets, passenger list, my ID & money, my
       statement, day close, live bus. Everything else stays one tap away under "＋ थप · More".
       agent_simple_menu = 0 gives the office's everyday list back. */
    $me = Auth::admin();
    if (Settings::getBool('agent_simple_menu', true) && (string) ($me['role'] ?? '') === 'agent') {
        return array_fill_keys(['quick-ticket.php', 'ticket-find.php', 'bookings.php', 'manifest.php', '/me/', 'ticket-statement.php', 'shift.php', 'map.php'], true);
    }
    /* 22 Nov 2026 (owner, Nepalgunj): a login on a Nepal (NPR) desk gets its counter home first. */
    $npDesk = false;
    try {
        $dc = (string) (CounterDesk::forAdmin((int) ($me['id'] ?? 0))['code'] ?? '');
        $npDesk = $dc !== '' && CounterDesk::currency($dc) === 'NPR';
    } catch (Throwable) {
        $npDesk = false;
    }
    return array_fill_keys(array_merge($npDesk || Auth::isSuperadmin() ? ['nepal-counter.php'] : [], [
        // 1 Tickets & Bus
        'quick-ticket.php', 'ticket-find.php', 'bookings.php', 'bus-control.php', 'manifest.php', 'reschedule.php',
        // 2 Agents & Staff
        'ticket-statement.php', 'agent-quick.php', 'agent-cards.php', 'people.php', 'team.php', 'staff.php', '/me/',
        // 3 Money
        'payments.php', 'cash-book.php', 'settlements.php', 'accounting.php',
        // 4 Places & Map
        'routes.php', 'map.php', 'counters.php',
        // 5 Settings & AI
        'easy-settings.php', 'settings.php', 'wa-manager.php', 'ai-brain.php',
    ]), true);
}

/**
 * 6 Nov 2026 — the pages this admin opened last (newest first), taken from
 * the permission-filtered menu, so nothing shows here that the menu hides.
 *
 * @param array<int, array<string, mixed>> $items admin_nav()
 * @return array<int, array<string, mixed>>
 */
function admin_nav_recent(array $items, int $max = 6): array
{
    $me = (int) ((Auth::admin() ?? [])['id'] ?? 0);
    if ($me <= 0) {
        return [];
    }
    $byHref = [];
    foreach ($items as $it) {
        $byHref[(string) $it['href']] = $it;
    }
    $use = OpsHub::usage($me);
    uasort($use, static fn(array $a, array $b): int => $b[1] <=> $a[1]);
    $out = [];
    foreach ($use as $href => [$hits, $last]) {
        if (!isset($byHref[$href]) || in_array($href, ['hub.php', 'home.php', 'index.php'], true) || $last < time() - 30 * 86400) {
            continue;
        }
        $out[] = $byHref[$href];
        if (count($out) >= $max) {
            break;
        }
    }
    return $out;
}

/** "🎫 1. टिकट र बस · Tickets & Bus" → English name over a small Nepali line. */
function admin_sec_label(string $sec): string
{
    $p = array_map('trim', explode('·', admin_plain($sec)));
    $en = (string) end($p);
    $ne = count($p) > 1 ? trim((string) preg_replace('/^\d+\.\s*/u', '', $p[0])) : '';
    return '<span class="ss-en">' . Security::e($en) . '</span>' . ($ne !== '' && $ne !== $en ? '<span class="ss-ne">' . Security::e($ne) . '</span>' : '');
}

/** 7 Nov 2026: a calmer, professional sidebar (owner: "cartoon jasto bhayo"). */
function admin_side_css(): string
{
    return <<<'CSS'
.side{padding:10px 8px}
.side a{gap:10px;padding:8px 10px;border-radius:8px;font-weight:500;font-size:13.5px;line-height:1.3}
.side a .sl{font-weight:inherit;overflow:hidden;text-overflow:ellipsis}
.side a span{width:18px;color:var(--mut)}
.side a:hover span{color:var(--ink)}
.side a.on{background:rgba(29,79,163,.10);color:var(--navy);font-weight:650;box-shadow:inset 3px 0 0 var(--navy)}
.side a.on span{color:var(--navy)}
:root[data-theme="dark"] .side a.on{background:rgba(156,192,255,.12);color:#cfe0ff;box-shadow:inset 3px 0 0 #9cc0ff}
:root[data-theme="dark"] .side a.on span{color:#cfe0ff}
.side a.hot{background:none;border:0;color:var(--ink)}
.side a.hot span{color:#F07C1F}
.side a.hot.on{background:rgba(240,124,31,.12);color:var(--ink);box-shadow:inset 3px 0 0 #F07C1F}
.side-sec.side-toggle{display:flex;align-items:center;gap:6px;width:100%;flex-wrap:wrap;text-align:left;padding:12px 10px 6px}
.side-sec .ss-en{font-size:11px;font-weight:700;letter-spacing:.08em;text-transform:uppercase;color:var(--ink)}
.side-sec .ss-ne{flex-basis:100%;order:3;font-size:11px;font-weight:500;letter-spacing:0;text-transform:none;color:var(--mut)}
.side-sec .nav-caret{margin-left:auto;width:14px;height:14px;color:var(--mut)}
.side-recent{background:none;border:0;border-bottom:1px solid var(--line);border-radius:0;margin:0 0 6px;padding-bottom:6px}
.side-recent .side-sec{color:var(--mut)!important}
.side-recent a{padding:7px 10px;font-size:13px}
.side-more>summary{font-weight:600;font-size:12.5px;color:var(--mut)}
.side-tail{margin:8px 0 0;border-left:0;padding-left:0;border-top:1px solid var(--line)}
.wrap h1{font-size:21px;font-weight:650;letter-spacing:-.01em}
CSS;
}

/**
 * Render the page head, top bar and sidebar. Call once at the top.
 */
function admin_header(string $title, string $active = ''): void
{
    $admin = Auth::admin() ?? [];
    // 6 Nov 2026: remember the page for the recent-first menu (one small upsert)
    $script = (string) ($_SERVER['SCRIPT_NAME'] ?? '');
    if (!empty($admin['id']) && str_starts_with($script, '/admin/') && substr_count($script, '/') === 2) {
        OpsHub::trackPage((int) $admin['id'], substr($script, 7));
    }
    $name  = Security::e($admin['full_name'] ?: ($admin['username'] ?? 'Admin'));
    $role  = Security::e(ucfirst((string) ($admin['role'] ?? '')));
    // Panel links are ROOT-RELATIVE so the admin stays on whichever host they
    // signed in on (.in or the .network staff door). Only the "View site"
    // link below points at APP_URL — that one really means the public website.
    $base  = '';
    $company = Settings::getString('company_name', APP_NAME);
    /* 25 Nov 2026 (mp1-lg, owner plan 2): photo (else coloured initials), full name and a coloured
       mode badge from the REAL role. staff_avatar_on = 0 gives the bar exactly as before. Any
       failure here falls back to that old bar - the header is on 134 pages. */
    $av = null;
    try {
        if (StaffAvatar::on() && !empty($admin['id'])) {
            $phoneMin = Settings::getBool('staff_phone_min_on', true);
            $isSa     = (string) ($admin['role'] ?? '') === 'superadmin';
            // a super-admin's avatar opens their own record (photo upload lives there, team-member.php); everyone else their ID & wallet
            $meHref = $isSa && is_file(__DIR__ . '/team-member.php') ? '/admin/team-member.php?id=' . (int) $admin['id'] : '/me/';
            $av = [
                'sm'    => StaffAvatar::html($admin, 28, 'sa-av sa-28'),
                'md'    => StaffAvatar::html($admin, 32, 'sa-av sa-32'),
                'lg'    => StaffAvatar::html($admin, 44, 'sa-av sa-44'),
                'badge' => StaffAvatar::badge($admin),
                'href'  => $meHref,
                'phone' => $phoneMin,
                'title' => $isSa ? 'फोटो / विवरण · Photo & details' : 'मेरो ID · My ID',
            ];
        }
    } catch (Throwable $e) {
        $av = null;
    }

    echo '<!doctype html><html lang="en"><head><meta charset="utf-8">';
    echo '<meta name="viewport" content="width=device-width, initial-scale=1">';
    echo '<title>' . Security::e(admin_plain($title)) . ' · ' . Security::e($company) . ' · Management</title>';
    echo '<link rel="manifest" href="/admin/app-manifest.php"><meta name="theme-color" content="#0B1220">';
    echo '<meta name="application-name" content="Management of S Hari"><meta name="apple-mobile-web-app-title" content="S Hari Manage">';
    /* 16 Nov 2026 (v2.0): the staff app opens full-screen from an iPhone /
       Android home screen like the customer app. Status bar "black" (opaque),
       not "black-translucent": this head has no viewport-fit=cover and the top
       bar no safe-area padding, so a translucent bar would sit on the brand row. */
    echo '<meta name="apple-mobile-web-app-capable" content="yes"><meta name="mobile-web-app-capable" content="yes">'
       . '<meta name="apple-mobile-web-app-status-bar-style" content="black">';
    echo '<link rel="icon" type="image/png" href="/assets/img/favicon-32.png">';
    // the staff icon (MANAGE band), so the two apps differ on an iPhone home screen
    echo '<link rel="apple-touch-icon" sizes="180x180" href="/assets/img/mgmt-apple-180.png">';
    echo '<meta name="csrf" content="' . Security::e(Security::csrfToken()) . '">';
    // the same session token the admin POST forms carry (Security::csrfField / verifyCsrf),
    // for staff JS that posts JSON with an X-CSRF-Token header (inline edit, AI bubble)
    echo '<meta name="shg-admin-csrf" content="' . Security::e(Security::csrfToken()) . '">';
    echo '<style>' . admin_css() . admin_pro_css() . admin_side_css() . admin_phone_css() . (RoleMenu::on() ? admin_hub_css() : '')
       // fx1: the drawer's mode badge is a <span> inside a menu link - without this the 18px icon-slot rule above squeezed it to a dot
       . ($av !== null ? StaffAvatar::css() . ($av['phone'] ? StaffAvatar::phoneCss() : '') . '.side a.side-me-h .sa-mode,.side a.side-me-h:hover .sa-mode{width:auto;color:#fff}' : '') . '</style>';
    /* 26 Nov 2026 (fx1): the brand's own fonts on every staff page - Noto Sans Devanagari for नेपाली / हिन्दी,
       Poppins for Latin, and Noto's one-width digits so money columns line up (assets/css/fx1-fonts.css,
       self-hosted WOFF2, font-display: swap; a file is fetched only when its script and weight are on the page).
       Before this the panel used whatever the phone had, so Devanagari looked different on every device.
       fx1-tokens.css only declares --fx-* variables. admin_brand_font_on = 0 gives the system font back. */
    try {
        if (Settings::getBool('admin_brand_font_on', true) && is_file(dirname(__DIR__) . '/assets/css/fx1-fonts.css') && is_file(dirname(__DIR__) . '/assets/css/fx1-tokens.css')) {
            echo '<link rel="preload" href="/assets/fonts/fx1-latin-400.woff2" as="font" type="font/woff2" crossorigin>'
               . '<link rel="stylesheet" href="' . Security::e(admin_asset_url('assets/css/fx1-fonts.css')) . '">'
               . '<link rel="stylesheet" href="' . Security::e(admin_asset_url('assets/css/fx1-tokens.css')) . '">'
               . '<style>body,button,input,select,textarea,optgroup{font-family:var(--fx-font-num)}.mono,code,pre,kbd{font-family:var(--fx-font-mono)}</style>';
        }
    } catch (Throwable $e) {
        // fonts are decoration: never let them break a page
    }
    /* tkt (22 Dec 2026): the ticket buttons (print / 80 mm / PDF / PNG / share / copy) of every staff page */
    echo '<link rel="stylesheet" href="' . Security::e(admin_asset_url('assets/css/ticket-acts.css')) . '">'
       . '<script defer src="' . Security::e(admin_asset_url('assets/js/45-ticket-acts.js')) . '"></script>'
       . '<script defer src="' . Security::e(admin_asset_url('assets/js/46-pals.js')) . '"></script>';   // tix2: the other people's names on one ticket
    // Apply saved/system theme before <body> paints (no flash), + the toggle.
    echo '<script>(function(){try{var t=localStorage.getItem("shg_admin_theme");'
       . 'if(t!=="dark"&&t!=="light")t=(window.matchMedia&&matchMedia("(prefers-color-scheme:dark)").matches)?"dark":"light";'
       . 'document.documentElement.setAttribute("data-theme",t);}catch(e){}})();'
       . 'function shgTheme(){try{var d=document.documentElement,'
       . 'n=d.getAttribute("data-theme")==="dark"?"light":"dark";'
       . 'd.setAttribute("data-theme",n);localStorage.setItem("shg_admin_theme",n);}catch(e){}}</script>';
    /* 19 Nov 2026 (owner: "slow xa, smooth chalos"): two browser-native speed-ups, no library.
       1. Speculation Rules: when a finger goes down on a menu link, Chrome fetches that page
          at once, so it is already there when the tap ends. PREFETCH only (the page's scripts
          do not run early) and never for links that act or download (sign-out, exports,
          prints, anything with act= / del= / forget=).
       2. Cross-page view transition: a short fade instead of a white flash between pages.
       admin_fast_nav_on = 0 switches both off. Browsers without them ignore the tags. */
    if (Settings::getBool('admin_fast_nav_on', true)) {
        echo '<script type="speculationrules">' . json_encode(['prefetch' => [[
            'where' => ['and' => [
                ['href_matches' => '/admin/*'],
                ['not' => ['href_matches' => ['/admin/logout.php*', '/admin/export*', '/admin/*print*', '/admin/payslip.php*', '/admin/login.php*', '/admin/messenger-inbox.php*']]],   // app1226: opening the inbox marks it read
                ['not' => ['href_matches' => ['*act=*', '*del=*', '*delete=*', '*forget=*', '*download*', '*csv=*', '*pdf=*', '*export=*']]],
                ['not' => ['selector_matches' => '[data-no-prefetch],[download],[target=_blank]']],
            ]],
            'eagerness' => 'conservative',   // app1226: at the press, as the note above says - 'moderate' ran whole pages under a passing mouse and the click waited
        ]]], JSON_UNESCAPED_SLASHES) . '</script>';
        echo '<style>@view-transition{navigation:auto}::view-transition-old(root),::view-transition-new(root){animation-duration:.16s}'
           . '@media (prefers-reduced-motion:reduce){::view-transition-old(root),::view-transition-new(root){animation:none}}</style>';
    }
    echo '</head><body>';

    // One admin-wide SVG icon sprite — sidebar, top-bar and brand row all
    // draw from this. Kept here so every admin page inherits it without
    // shipping a separate stylesheet or an extra HTTP request.
    echo admin_boot_scene();   // fx1: 1.2 s logo + coach, once per session, skippable (staff_boot_scene_on)
    echo admin_sprite();
    echo admin_pro_sprite();

    // Top bar
    echo '<header class="tb' . ($av !== null && $av['phone'] ? ' tb-av' : '') . '">';
    echo '<button class="menu" onclick="document.body.classList.toggle(\'nav-open\')" aria-label="Menu">☰</button>';
    /* mg3-p5 (5 Dec 2026, owner: "app ma jata gaye pani ek thichma ghar"): a 🏠 key beside ☰ on the
       phone bar - every staff page except Home itself goes back to the one-click manage grid (#mg2).
       Phones only (admin_phone_css draws it; the desktop has the sidebar). One door off = not drawn. */
    if (admin_current_href() !== 'home.php' && Auth::oneDoorOn()) {
        echo '<a class="tb-home" href="' . $base . '/admin/home.php#mg2" aria-label="गृह · Home" title="गृह · Home">🏠</a>';
    }
    // 30 Oct 2026: the logo goes home — the one home page when it is on (index.php 403'd scanners and officials)
    echo '<a class="brand" href="' . $base . (Auth::oneDoorOn() ? Auth::homeUrl() : '/admin/index.php') . '">'
       . '<img class="brand-logo" src="/assets/img/logo-mark-96h-tmw.png" alt="" width="50" height="26"> '
       . Security::e($company) . ' <span>Manage</span></a>';

    // Phase 3 — Global search. Sits between the brand and the "who" strip
    // on wide viewports, drops below the top bar on small ones (see the
    // .tb-search rules in admin_css). Autosuggest is opt-in per keystroke
    // via /admin/api/search.php; the form itself falls back to a full-page
    // search results screen when the input is submitted with Enter.
    // Guarded on bookings.view — agents can search too, they just see
    // scoped results (bookings/passengers/tickets they themselves sold).
    // mc2 (3 Dec 2026, the owner's Home canvas): Home has its own big search field, so its bar shows the brand instead
    if (Auth::can('bookings.view') && admin_current_href() !== 'home.php') {
        $q0 = Security::e((string) ($_GET['q'] ?? ''));
        echo '<form class="tb-search" role="search" method="get" action="' . $base . '/admin/search.php">'
           . '<svg class="a-ic tb-ic"><use href="#a-search"/></svg>'
           . '<input type="search" name="q" value="' . $q0 . '" placeholder="Search PNR · phone · passenger · seat · bus · route · SHG code" autocomplete="off">'
           . '<div class="tb-sug" id="tbSuggest" hidden></div>'
           . '</form>';
    }

    // The change-password form asks for the CURRENT password, so it is only
    // offered to someone who signed in WITH one. That now includes agents
    // (email + username + password, 4 Sep 2026); it still excludes the older
    // code + mobile + WhatsApp-OTP door, where the agent never typed a
    // password and the form would deadlock them. Menu hygiene, not the gate —
    // the page itself remains open to whoever is signed in.
    // ...but if the account is under a FORCED change, the link must show even
    // on an OTP session: requireAdmin() is bouncing them to that page anyway,
    // and change-password.php drops the current-password field for exactly
    // this case, so the form no longer deadlocks them.
    $viaOtp = !empty($admin['via_otp']) && empty($admin['must_change_pw']);
    $pwLink = $viaOtp ? ''
        : ' · <a href="' . $base . '/admin/change-password.php" title="Change your password" aria-label="Change password"><svg class="a-ic"><use href="#a-key"/></svg></a>';
    /* 25 Dec 2026: the counter this seller is signed in at, always in sight (it is what their tickets carry);
       and no PIN / pattern key for a role that signs in with mobile + password only (CounterPortal). */
    $cpRole = (string) ($admin['role'] ?? '');
    $cpDesk = '';
    if (CounterPortal::on() && in_array($cpRole, CounterPortal::ROLES, true)) {
        $cpCode = (string) CounterDesk::forAdmin((int) ($admin['id'] ?? 0))['code'];
        $cpDesk = $cpCode === '' ? '' : ' <span class="who-desk" title="' . Security::e(CounterDesk::label($cpCode)) . '" style="font-weight:700;white-space:nowrap">📍 ' . Security::e($cpCode) . '</span>';
    }
    $pinKey = !CounterPortal::noPin($cpRole);
    $whoHead = $av !== null
        ? '<a class="who-me" href="' . Security::e($av['href']) . '" title="' . Security::e($av['title']) . '">' . $av['sm'] . $name . '</a>' . $av['badge']
        : $name . ' <em>' . $role . '</em>';
    $noOut = AdminSessions::signOutHidden();   // ps1: a counter / agent that stays signed in has no Sign out
    echo '<div class="who">' . $whoHead . $cpDesk . ' · '
       . '<button type="button" class="theme-tog" onclick="shgTheme()" aria-label="Toggle dark mode" title="Dark / light mode"><svg class="a-ic"><use href="#a-theme"/></svg></button>'
       . $pwLink
       . ($pinKey ? ' · <a href="' . $base . '/admin/quick-unlock.php" title="PIN / Pattern" aria-label="PIN / Pattern">🔐</a>' : '')
       . ($noOut ? '' : ' · <a href="' . $base . '/admin/logout.php">Sign out</a>') . '</div>';
    // px1 (19 Nov 2026): on a phone the bar is one row - menu, search, lock; name / theme / PIN / sign-out sit in the drawer
    if ($av !== null && $av['phone']) {   // mp1-lg: the avatar in the one 52px phone bar, between search and lock
        echo '<a class="tb-me" href="' . Security::e($av['href']) . '" aria-label="' . Security::e($av['title']) . '" title="' . $name . '">' . $av['md'] . '</a>';
    }
    echo $noOut ? '' : '<a class="tb-lock" href="' . $base . '/admin/logout.php" aria-label="Lock" title="Lock">🔒</a>';
    echo '</header>';

    // Sidebar — Phase 3 renders items grouped by their `section` key with
    // a subtle uppercase divider between groups. Section headers only
    // appear when there are ≥2 sections visible to this admin, so a
    // counter agent whose whole nav is one strip still sees no headers.
    echo '<nav class="side">';
    /* px1: the phone drawer starts with who is signed in and their four own buttons (the top bar's
       "who" strip is not drawn on a phone any more). Hidden on wide screens - admin_phone_css(). */
    $sideHead = $av !== null
        ? '<a class="side-me-h" href="' . Security::e($av['href']) . '" style="text-decoration:none;color:inherit">' . $av['lg'] . '<div><b>' . $name . '</b><em>' . $role . '</em> ' . $av['badge'] . $cpDesk . '</div></a>'
        : '<b>' . $name . '</b><em>' . $role . '</em>';
    echo '<div class="side-me">' . $sideHead . '<div class="side-me-b">'
       . '<button type="button" onclick="shgTheme()" aria-label="Dark / light">🌙<small>Dark</small></button>'
       . '<button type="button" id="sideSnd" onclick="try{var o=localStorage.getItem(\'shg_admin_sound\')===\'0\';localStorage.setItem(\'shg_admin_sound\',o?\'1\':\'0\');this.firstChild.nodeValue=o?\'🔔\':\'🔕\';}catch(e){}" aria-label="Sound on / off">🔔<small>Sound</small></button>'
       . ($pinKey ? '<a href="' . $base . '/admin/quick-unlock.php" aria-label="PIN / Pattern">🔐<small>PIN</small></a>' : '')
       . ($viaOtp ? '' : '<a href="' . $base . '/admin/change-password.php" aria-label="Change password">🔑<small>Password</small></a>')
       . ($noOut ? '' : '<a href="' . $base . '/admin/logout.php" aria-label="Sign out">🚪<small>Sign out</small></a>')
       . '</div></div>';
    echo '<script>try{if(localStorage.getItem("shg_admin_sound")==="0")document.getElementById("sideSnd").firstChild.nodeValue="🔕";}catch(e){}</script>';
    $items = admin_nav();

    // Render one link row. Kept as a closure so the flat (counter-agent) and
    // grouped (office) branches emit identical markup — same href, icon, label
    // and the payments badge span (#navBadgePayments) that the live poll needs.
    $renderLink = static function (array $item) use ($active, $base): void {
        $cls = [];
        if ($active !== '' && !str_starts_with($item['href'], '/') && str_contains($item['href'], $active)) {
            $cls[] = 'on';
        }
        if (!empty($item['hot'])) {
            $cls[] = 'hot';      // highlighted entry (⚡ Quick Ticket, 6 Sep 2026)
        }
        $on    = $cls !== [] ? ' class="' . implode(' ', $cls) . '"' : '';
        $badge = $item['href'] === 'payments.php'
            ? '<span class="navbadge" id="navBadgePayments" style="display:none"></span>'
            : '';
        // A root-relative href (counter mode) is used as-is; everything else lives in /admin/.
        $url = str_starts_with($item['href'], '/') ? $base . $item['href'] : $base . '/admin/' . $item['href'];
        echo '<a' . $on . ' href="' . $url . '">'
           . '<span><svg class="a-ic"><use href="#a-' . $item['icon'] . '"/></svg></span>'
           . '<b class="sl">' . Security::e(admin_plain((string) $item['label'])) . '</b>' . $badge . '</a>';
    };

    // Group items by section, preserving first-seen order.
    $groups = [];
    foreach ($items as $item) {
        $groups[(string) ($item['section'] ?? '')][] = $item;
    }
    $namedSections = array_filter(array_keys($groups), static fn(string $s): bool => $s !== '');
    // Only office admins see >=2 sections; a counter agent's whole nav is one
    // strip, so it renders flat (no collapsing) exactly as before.
    // Counter agents always get the flat strip (3 Sep 2026): on a phone their
    // "+ New Booking" must never sit under a collapsed group header.
    $showGroups = count($namedSections) >= 2 && !Auth::isCounterAgent();

    /* 26 Nov 2026 (fx1, owner: "duniya dherai option, chalauna garo"): the menu as 8 hubs
       (includes/rolemenu.php) - max 7 main rows per role, the rest under More, a search box on
       top. Buffered: if anything in it fails, the old tree below is drawn instead.
       admin_hub_menu_on = 0 gives the old tree back without a deploy. */
    $hubDrawn = false;
    if (RoleMenu::on()) {
        ob_start();
        try {
            admin_hub_side($items, $active);
            echo ob_get_clean();
            $hubDrawn = true;
        } catch (Throwable $e) {
            ob_end_clean();
            Logger::error('hub menu failed: ' . $e->getMessage());
        }
    }

    if ($hubDrawn) {
        // drawn above
    } elseif (!$showGroups) {
        foreach ($items as $item) { $renderLink($item); }
    } else {
        // Which section holds the current page? That group starts expanded so
        // the active item is always visible; the rest collapse into tidy
        // headers. The client then restores the admin's remembered open/closed
        // set from localStorage on top of this (see admin_nav_js).
        /* 13 Nov 2026 (mg14, owner: "side menu chhoto, minimal"): the menu is now
             Home · Main (the 7 everyday pages) · Recent (folded) · five trunks.
           - a page listed in Main is not repeated inside its trunk;
           - a trunk shows at most 5 pages, the rest under "＋ थप · More";
           - only ONE trunk is open at a time (opening one closes the others);
           - Dashboard / Control Center sit in one small fold at the bottom.
           Nothing is removed: every page is still reachable from here, from
           the Home launcher and from the search box. Display only —
           admin_nav() (permissions, hub, home) is untouched. */
        $mainHrefs = ['quick-ticket.php', 'bookings.php', 'bus-control.php', 'manifest.php', 'people.php', 'payments.php', 'easy-settings.php'];
        $activeSec = '';
        foreach ($items as $item) {
            if ($active !== '' && str_contains($item['href'], $active) && !in_array((string) $item['href'], $mainHrefs, true)) {
                $activeSec = (string) ($item['section'] ?? '');
                break;
            }
        }
        // the one home leads; the other unsectioned links fold at the bottom
        $topLinks = [];
        $tailLinks = [];
        foreach ($groups[''] ?? [] as $item) {
            if ((string) $item['href'] === 'home.php') { $topLinks[] = $item; } else { $tailLinks[] = $item; }
        }
        foreach ($topLinks as $item) { $renderLink($item); }
        /* 6 Nov 2026: "⏱ हालै" — the last pages this person opened, newest
           first, always open on top of the tree. */
        /* 12 Nov 2026 (owner: "sabai option ekdam kam tara effectful"): the
           few everyday pages first, flat — the tree below stays for the rest. */
        $byHrefMain = [];
        foreach ($items as $item) { $byHrefMain[(string) $item['href']] = $item; }
        $mainNow = [];
        foreach ($mainHrefs as $mh) {
            if (isset($byHrefMain[$mh]) && (string) ($byHrefMain[$mh]['section'] ?? '') !== '') { $mainNow[] = $byHrefMain[$mh]; }
        }
        $inMain = [];
        if (count($mainNow) >= 3) {
            foreach ($mainNow as $item) { $inMain[(string) $item['href']] = true; }
            echo '<div class="side-group open side-recent" data-sec="main-now">';
            echo '<button type="button" class="side-sec side-toggle" onclick="shgNavToggle(this)" aria-label="Toggle main"><span class="ss-en">Main</span><span class="ss-ne">मुख्य काम</span>'
               . '<svg class="a-ic nav-caret"><use href="#a-chevron"/></svg></button><div class="side-items">';
            foreach ($mainNow as $item) { $renderLink($item); }
            echo '</div></div>';
        }
        $recent = array_slice(array_values(array_filter(
            admin_nav_recent($items, 8),
            static fn(array $i): bool => !isset($inMain[(string) $i['href']])
        )), 0, 3);
        if (count($recent) >= 2) {
            echo '<div class="side-group side-recent" data-sec="recent">';
            echo '<button type="button" class="side-sec side-toggle" onclick="shgNavToggle(this)" aria-label="Toggle recent"><span class="ss-en">Recent</span><span class="ss-ne">हालै खोलेका</span>'
               . '<svg class="a-ic nav-caret"><use href="#a-chevron"/></svg></button><div class="side-items">';
            foreach ($recent as $item) { $renderLink($item); }
            echo '</div></div>';
        }
        foreach ($groups as $sec => $groupItems) {
            if ($sec === '') { continue; }   // Home is on top, the rest in the bottom fold
            $groupItems = array_values(array_filter($groupItems, static fn(array $i): bool => !isset($inMain[(string) $i['href']])));
            if ($groupItems === []) { continue; }
            $open = ($sec === $activeSec) ? ' open' : '';
            echo '<div class="side-group' . $open . '" data-sec="' . Security::e($sec) . '">';
            echo '<button type="button" class="side-sec side-toggle" onclick="shgNavToggle(this)" aria-label="Toggle ' . Security::e(admin_plain($sec)) . '">'
               . admin_sec_label($sec)
               . '<svg class="a-ic nav-caret"><use href="#a-chevron"/></svg></button>';
            echo '<div class="side-items">';
            /* 6 Nov 2026: tree — the everyday pages, then the rest under "＋ थप".
               The fold opens by itself when the current page is inside it. */
            $mainItems = array_values(array_filter($groupItems, static fn(array $i): bool => !empty($i['main'])));
            $moreItems = array_values(array_filter($groupItems, static fn(array $i): bool => empty($i['main'])));
            if ($mainItems === [] || count($moreItems) < 2) { $mainItems = $groupItems; $moreItems = []; }
            while (count($mainItems) < 4 && count($moreItems) > 2) {   // Main took this trunk's everyday pages: show its next ones
                $mainItems[] = array_shift($moreItems);
            }
            if (count($mainItems) > 5) {   // a trunk never opens longer than 5 rows + the fold
                $moreItems = array_merge(array_slice($mainItems, 5), $moreItems);
                $mainItems = array_slice($mainItems, 0, 5);
            }
            foreach ($mainItems as $item) { $renderLink($item); }
            if ($moreItems !== []) {
                $moreOpen = false;
                foreach ($moreItems as $mi) { if ($active !== '' && str_contains($mi['href'], $active)) { $moreOpen = true; break; } }
                echo '<details class="side-more"' . ($moreOpen ? ' open' : '') . '><summary>＋ थप · More (' . count($moreItems) . ')</summary>';
                foreach ($moreItems as $item) { $renderLink($item); }
                echo '</details>';
            }
            echo '</div></div>';
        }
        if ($tailLinks !== []) {
            $tailOpen = false;
            foreach ($tailLinks as $ti) { if ($active !== '' && !str_starts_with($ti['href'], '/') && str_contains($ti['href'], $active)) { $tailOpen = true; break; } }
            echo '<details class="side-more side-tail"' . ($tailOpen ? ' open' : '') . '><summary>＋ ड्यासबोर्ड · Dashboard (' . count($tailLinks) . ')</summary>';
            foreach ($tailLinks as $item) { $renderLink($item); }
            echo '</details>';
        }
    }
    // View-site stays outside the collapsible groups so it is always reachable.
    // px2 (20 Nov 2026): every signed-in person can tell head office what went wrong (admin/report-problem.php)
    if (is_file(__DIR__ . '/report-problem.php') && Settings::getBool('staff_problem_report_on', true)) {
        echo '<a class="side-site" href="' . $base . '/admin/report-problem.php"><span>🐞</span>समस्या रिपोर्ट · Report a problem</a>';
    }
    echo '<a class="side-site" href="' . rtrim(APP_URL, '/') . '/" target="_blank" rel="noopener">'
       . '<span><svg class="a-ic"><use href="#a-globe"/></svg></span>View site</a>';
    echo '</nav>';
    if ($showGroups && !$hubDrawn) { echo '<script>' . admin_nav_js() . '</script>'; }

    echo '<main class="wrap"><h1>' . Security::e(admin_plain($title)) . '</h1>';
    if ($hubDrawn) {   // fx1: the tabs of this page's hub, under the title
        try { echo admin_hub_tabs($active); } catch (Throwable $e) { /* a tab strip never breaks a page */ }
    }
    echo admin_default_pw_nudge();   // fx1: still on the starter password? one soft line (default_pw_nudge_on)
    // 25 Nov 2026 (op5-credit): an agent near / at their credit limit (or stopped by the office) sees it on every desk page
    if (Auth::isCounterAgent() && is_file(INCLUDE_PATH . '/agentcredit.php')) { require_once INCLUDE_PATH . '/agentcredit.php'; echo AgentCredit::bannerHtml((int) (Auth::admin()['id'] ?? 0)); }
}

/**
 * 16 Nov 2026 (mv5): staff scripts are served with a 7-day browser cache and,
 * unlike the customer app, carried no ?v= stamp - a phone kept the old copy
 * for up to a week after a deploy. The file's own change time is the stamp,
 * so a changed file reaches every phone on its next page load.
 */
function admin_phone_css(): string
{
    /* 19 Nov 2026 (px1, owner: ".network mobile ma ekdam sano letter; minimal, Pixel jasto; thulo letter").
       Phones (<= 600px) only, and only while staff_phone_min_on is on (default on; 0 = the look before):
       - ONE 52px bar that stays: menu, search, lock. The brand row and the name / theme / PIN / sign-out
         strip are not drawn; those four buttons open the drawer instead (.side-me).
       - bigger everyday type: drawer rows, launcher tiles and dock, fields, buttons, table cards.
       Presentation only - same links, same pages, nothing removed. */
    try {
        if (!Settings::getBool('staff_phone_min_on', true)) {
            return '.tb-lock,.side-me,.tb-home{display:none}';
        }
    } catch (Throwable $e) {
        return '.tb-lock,.side-me,.tb-home{display:none}';
    }
    return <<<'CSS'
.tb-lock,.side-me,.tb-home{display:none}
@media(max-width:600px){
  .tb{grid-template-columns:44px minmax(0,1fr) 44px;grid-template-rows:44px;grid-template-areas:"menu search lock";top:0;padding:4px 10px;gap:0 8px}
  .tb .brand,.tb .who{display:none}
  .tb:not(:has(.tb-search)){grid-template-rows:44px;grid-template-areas:"menu brand lock";top:0}
  .tb:not(:has(.tb-search)) .brand{display:block;line-height:44px;font-size:17px}
  /* mg3-p5: the 🏠 key gets its own 44px column only where it is drawn (not on home.php); a browser without :has() keeps it hidden */
  .tb:has(.tb-home){grid-template-columns:44px 44px minmax(0,1fr) 44px;grid-template-areas:"menu home search lock"}
  .tb:has(.tb-home):not(:has(.tb-search)){grid-template-areas:"menu home brand lock"}
  .tb:has(.tb-home) .tb-home{grid-area:home;display:flex;align-items:center;justify-content:center;width:44px;height:44px;border-radius:50%;background:rgba(255,255,255,.10);font-size:19px;line-height:1;text-decoration:none}
  .tb-lock{grid-area:lock;display:flex;align-items:center;justify-content:center;width:44px;height:44px;border-radius:50%;background:rgba(255,255,255,.10);font-size:19px;text-decoration:none;transition:transform .12s,background .15s}
  .tb-lock:active{transform:scale(.9);background:rgba(255,255,255,.22)}
  .tb .menu{border-radius:50%;font-size:22px;transition:transform .12s}
  .tb .menu:active{transform:scale(.9)}
  .tb-search{height:44px;border-radius:22px}
  .tb-search input{font-size:16px}
  body.nav-open,body.nav-open:not(:has(.tb-search)){padding-top:52px}
  #newPaymentBanner{top:60px!important;font-size:15px!important}
  #newBookingsPill{top:124px!important;font-size:15px!important}
  .side-me{display:block;padding:14px 14px 12px;margin:0 0 6px;border-bottom:1px solid var(--line)}
  .side-me b{display:block;font-size:18px;color:var(--ink);white-space:nowrap;overflow:hidden;text-overflow:ellipsis}
  .side-me em{font-style:normal;font-size:13px;color:var(--orange)}
  .side-me-b{display:grid;grid-template-columns:repeat(auto-fit,minmax(0,1fr));gap:8px;margin-top:10px}
  .side-me-b a,.side-me-b button{display:flex;flex-direction:column;align-items:center;justify-content:center;gap:2px;min-height:58px;padding:6px 2px;border:0;border-radius:16px;background:rgba(127,138,160,.16);color:var(--ink);font:inherit;font-size:20px;text-decoration:none;cursor:pointer;transition:transform .12s,background .15s}
  .side-me-b a:active,.side-me-b button:active{transform:scale(.94);background:rgba(127,138,160,.30)}
  .side-me-b small{font-size:12px;font-weight:600;opacity:.85}
  .side{width:min(310px,86vw)}
  .side a{font-size:16px;min-height:50px}
  .side .side-sec .ss-en,.side .side-sec .ss-ne{font-size:13px}
  .side-more>summary{font-size:15px}
  main.wrap{font-size:16px}
  main.wrap>h1{font-size:23px}
  .os-app b{font-size:14px!important}.os-app small{font-size:12px!important}.os-dock a{font-size:13px!important}
  main.wrap :where(input:not([type=checkbox]):not([type=radio]):not([type=file]):not([type=range]),select,textarea){font-size:17px;min-height:48px}
  main.wrap :where(.btn,button.btn,a.btn){font-size:16px;min-height:48px}
  main.wrap :where(label){font-size:15px}
  @media (prefers-reduced-motion:no-preference){
    .side{transition:transform .22s cubic-bezier(.2,.8,.2,1)}
    html:not([data-motion=reduced]) .tb-home{transition:transform .12s,background .15s}
    html:not([data-motion=reduced]) .tb-home:active{transform:scale(.94);background:rgba(255,255,255,.22)}
    main.wrap :where(.btn,button,.os-app):active{transform:scale(.96)}
  }
}
CSS;
}

/**
 * px1 (19 Nov 2026): no staff text under 14px on a phone. The pages were written for a desk
 * screen and carry hundreds of 10-12.5px labels in their own style blocks; rather than edit
 * 165 pages, one small pass after load lifts every visible text node that is still under the
 * floor (staff_text_min_px, default 14; 0 = off). Phones only, the top bar and anything marked
 * data-keep-size are left alone, and it runs again twice for content a page draws late.
 */
function admin_bigtext_js(): string
{
    try {
        if (!Settings::getBool('staff_phone_min_on', true)) { return ''; }
        $min = (int) Settings::getString('staff_text_min_px', '14');
    } catch (Throwable $e) {
        return '';
    }
    if ($min <= 0) { return ''; }
    $min = min(18, max(12, $min));
    return '(function(){if(!window.matchMedia||!matchMedia("(max-width:600px)").matches)return;var M=' . $min . ';'
         . 'function run(){var up=[];[document.querySelector("main.wrap"),document.querySelector("nav.side")].forEach(function(r){if(!r)return;'
         . 'var it=document.createTreeWalker(r,NodeFilter.SHOW_TEXT,null),n;'
         . 'while((n=it.nextNode())){if(!n.nodeValue||!n.nodeValue.trim())continue;var e=n.parentElement;if(!e||e.__bt)continue;e.__bt=1;'
         . 'if(e.closest("svg,[data-keep-size],.navbadge,script,style,noscript"))continue;'
         . 'var f=parseFloat(getComputedStyle(e).fontSize);if(f&&f<M)up.push(e);}});'
         . 'for(var i=0;i<up.length;i++)up[i].style.setProperty("font-size",M+"px","important");}'
         . 'if(document.readyState==="loading")document.addEventListener("DOMContentLoaded",run);else run();'
         . 'setTimeout(run,1200);setTimeout(run,3500);})();';
}

function admin_asset_url(string $rel): string
{
    $rel = '/' . ltrim($rel, '/');
    $file = dirname(__DIR__) . $rel;
    $t = is_file($file) ? filemtime($file) : false;
    return $rel . ($t ? '?v=' . $t : '');
}

function admin_footer(): void
{
    echo '</main>';

    /* tk1 (5 Dec 2026, owner: "purano version na chalos, naya version aaos"): a page left open
       reloads itself when a newer build is live - never over typed work or a ticket on the screen
       (assets/js/44-appver.js asks api/build.php). Switch app_autoupdate_on (default ON). */
    try {
        if (Settings::getBool('app_autoupdate_on', true) && is_file(INCLUDE_PATH . '/appbuild.php')
            && is_file(dirname(__DIR__) . '/assets/js/44-appver.js')) {
            require_once INCLUDE_PATH . '/appbuild.php';
            $tkBuild = AppBuild::current();
            if ($tkBuild !== '') {
                echo '<script>window.SHG_BUILD=' . json_encode($tkBuild, JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT) . ';</script>'
                   . '<script src="' . admin_asset_url('assets/js/44-appver.js') . '" defer></script>';
            }
        }
    } catch (Throwable $e) {
        // the update watcher must never break a page
    }

    /* 12 Nov 2026 (owner: "login security — Android lock jastai"): a signed-in
       screen left alone locks itself. Only for someone who HAS a pattern / PIN
       (they get back in with it in two seconds; a password-only account is
       never thrown out by this). Minutes = setting staff_idle_lock_min
       (default 30, 0 = off). Any tap, key or scroll in any tab of this
       browser counts as activity; a half-typed form warns before leaving. */
    try {
        $idleMin = AdminSessions::idleLockMin((string) (Auth::admin()['role'] ?? ''));
        if ($idleMin > 0 && class_exists('QuickUnlock') === false && is_file(INCLUDE_PATH . '/quickunlock.php')) {
            require_once INCLUDE_PATH . '/quickunlock.php';
        }
        $idleMe = (int) (Auth::admin()['id'] ?? 0);
        /* 19 Nov 2026 (u7, LG-1 + review): a FIELD device that stays signed in (AdminSessions::remember,
           'rmf') is LOCKED by this timer, not signed out — admin/login.php?relock=1 keeps the session
           and asks the person's own PIN / pattern (Auth::relock / unlockSession). Office roles and 2FA
           accounts, remembered or not, are still signed out (logout.php also ends their remember). */
        $idleRm = !empty($_SESSION[ADMIN_SESSION_KEY]['rmf']) && (int) ($_SESSION[ADMIN_SESSION_KEY]['rm'] ?? 0) > time();
        $idleGo = '/admin/logout.php';
        if ($idleRm) {
            $nf = basename((string) ($_SERVER['SCRIPT_NAME'] ?? 'index.php'));
            $nq = (string) ($_SERVER['QUERY_STRING'] ?? '');
            $nx = $nf . ($nq !== '' ? '?' . $nq : '');
            $idleGo = '/admin/login.php?relock=1'
                . (preg_match('/^[A-Za-z0-9_\-]+\.php(\?[A-Za-z0-9_=&%.\-]*)?$/', $nx) === 1 ? '&next=' . rawurlencode($nx) : '');
        }
        if ($idleMin > 0 && $idleMe > 0 && class_exists('QuickUnlock') && QuickUnlock::on()
            && !CounterPortal::noPin((string) (Auth::admin()['role'] ?? ''))) {   // 25 Dec 2026: the counter portal's roles have no lock screen
            $st = QuickUnlock::status($idleMe);
            if ($st['pin'] || $st['pattern']) {
                echo '<script>(function(){var K="shg_last_act",L=' . ($idleMin * 60000) . ',t=0;'
                   . 'function mark(){var n=Date.now();if(n-t>5000){t=n;try{localStorage.setItem(K,String(n));}catch(e){}}}'
                   . 'function last(){try{return Math.max(t,parseInt(localStorage.getItem(K)||"0",10)||0);}catch(e){return t;}}'
                   . 'function chk(){if(Date.now()-last()>L){location.href=' . json_encode($idleGo, JSON_UNESCAPED_SLASHES | JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT) . ';}}'
                   . 't=Date.now();try{localStorage.setItem(K,String(t));}catch(e){}'
                   . '["pointerdown","keydown","scroll","touchstart"].forEach(function(ev){addEventListener(ev,mark,{passive:true,capture:true});});'
                   . 'setInterval(chk,30000);document.addEventListener("visibilitychange",function(){if(!document.hidden)chk();});})();</script>';
            }
        }
    } catch (Throwable $e) {
        // never let the lock timer break a page
    }
    echo '<div class="scrim" onclick="document.body.classList.remove(\'nav-open\')"></div>';
    try { echo admin_hub_bar(); } catch (Throwable $e) { /* fx1: the phone bottom bar never breaks a page */ }

    // Live pending-payments badge + chime, so staff don't have to keep
    // hitting refresh. Only for roles that can actually act on payments.
    // 3 Sep 2026: bookings.view too, so a counter agent's "My Bookings" gets
    // the live new-bookings pill (pending-count.php scopes the answer and
    // returns pending=0 for roles that cannot act on payments).
    if (Auth::can('payments.view') || Auth::can('bookings.view')) {
        // px1: the new-ticket chime + bar is for the office (who verifies payments), never for an agent's own list
        if (Auth::can('payments.view') && Auth::bookingScopeAdminId() === null && Settings::getBool('new_ticket_alert_on', true)) {
            echo '<script>window.SHG_NEW_TICKET_ALERT=1;</script>';
        }
        /* fx1 (26 Nov 2026): the call-style ring (includes/alertbus.php). The script takes over the
           px1 chime, so it is printed only when the SERVER says the ring really works here:
           switches alert_bus_on / alert_ring_on = 0, or the migration not run yet (tables
           missing), leave this page exactly as it was - old chime and green bar included. */
        try {
            if (Settings::getBool('alert_bus_on', true) && Settings::getBool('alert_ring_on', true)
                && is_file(dirname(__DIR__) . '/assets/js/admin-ring.js') && is_file(INCLUDE_PATH . '/alertbus.php')) {
                require_once INCLUDE_PATH . '/alertbus.php';
                if (AlertBus::ringOn()) {
                    echo '<script src="' . admin_asset_url('assets/js/admin-ring.js') . '" defer></script>';
                }
            }
        } catch (Throwable $e) {
            // the ring must never break a page
        }
        try { require_once INCLUDE_PATH . '/voicefeed.php'; echo VoiceFeed::staffScriptTag(); } catch (Throwable $e) { /* wc1 VR6: the voice speaks the ring; '' while voice_remind_staff_on is off */ }
        echo '<script>' . admin_poll_js() . '</script>';
    }

    // Phase 3: global search autosuggest — only rendered when the search
    // form itself is on the page (bookings.view). Debounces per keystroke,
    // asks admin/api/search.php for the top 8 hits across bookings /
    // passengers / tickets / buses / routes, renders a keyboard-navigable
    // dropdown. Falls back to the full-page /admin/search.php on Enter.
    if (Auth::can('bookings.view')) {
        echo '<script>' . admin_search_js() . '</script>';
    }

    // 3 Sep 2026: phone-friendly tables everywhere. On a narrow screen every
    // plain list table gets the card-table treatment automatically (labels
    // read from its own header row), so a page never needs hand-written
    // data-label attributes to be usable on a phone. Tables that carry their
    // own mobile layout (.sm-table) or opt out (.no-card), have no thead, or
    // whose rows do not line up with the header are left exactly as they are.
    echo '<script>' . admin_cards_js() . '</script>';
    $btJs = admin_bigtext_js();   // px1: phones - no text under the floor
    if ($btJs !== '') { echo '<script>' . $btJs . '</script>'; }
    // 5 Sep 2026: Excel-style list tables (Customers / Agents): search,
    // column filters, click-to-sort, sticky header, detail + edit rows.
    echo admin_datatable_assets();
    echo '<script>' . admin_wa_js() . '</script>';
    if (admin_ai_bubble_on()) {
        echo '<script src="' . admin_asset_url('assets/js/admin-ai-bubble.js') . '" defer></script>';
        // P8-14b: the bubble's sheet also links the AI assistant for whoever may open it (read by the deferred script)
        if (admin_ai_link_ok()) {
            echo '<i hidden data-shg-copilot="1"></i>';
        }
        // 29 Nov 2026 (fx5): the bubble steps aside while a page's own bottom bar is up, like the 🤖 AI link
        // (at 360px it sat on payments "✓ Approve picked" and took the taps). The menu still opens AI settings.
        echo '<style>body:has(' . implode(',', admin_ai_link_bars()) . ') .shg-aib-fab{display:none!important}</style>';
    } elseif (admin_ai_link_ok()) {
        echo admin_ai_link_html();
    }
    echo '</body></html>';
}

/**
 * 16 Nov 2026 (v2.0, P8-14b): may this page carry a way to the AI assistant
 * (admin/ai-copilot.php)? For the people that page lets in (bookings.view; it
 * scopes every answer itself), never on the AI page itself, the login / lock /
 * PIN / password pages or a print view. admin_footer() prints the small
 * "🤖 AI" link only when the settings bubble is NOT on the page - the bubble's
 * sheet carries the same link - so there is never a second floating button.
 */
function admin_ai_link_ok(): bool
{
    try {
        $page = basename((string) ($_SERVER['SCRIPT_NAME'] ?? ''));
        $skip = ['ai-copilot.php', 'login.php', 'quick-unlock.php', 'pin-setup.php', 'setup.php', 'change-password.php',
                 'logout.php', 'payslip.php', 'application-print.php', 'team-print.php'];
        if (in_array($page, $skip, true) || isset($_GET['print'])) {
            return false;
        }
        return Auth::can('bookings.view') && is_file(__DIR__ . '/ai-copilot.php');
    } catch (Throwable $e) {
        return false;   // never let the link break a page
    }
}

/**
 * Every page's own bottom action bar that shares the "🤖 AI" link's corner,
 * written as the selector that matches it WHILE IT IS SHOWING. The link hides
 * while any of them is up, so a tap meant for the bar's button can never land
 * on the link (review of P8-14b: payments.php "✓ Approve picked" was half
 * under the link at 360px - its .pq-bulk is sticky 10px off the bottom, z 20).
 *
 * A new sticky / fixed bottom bar either carries data-adm-bottom-bar (counted
 * while it is not [hidden]; nothing to change here) or is added below.
 * tests/u11-Y4-comms-test.php scans the admin pages and fails on a bottom bar
 * that is in neither. Bars that LIFT the link instead (home.php .os-dock,
 * SmartBook .sb-bar) set --admin-fab-bottom in admin_css().
 */
function admin_ai_link_bars(): array
{
    return [
        '[data-adm-bottom-bar]:not([hidden])',  // shared marker for any page's bottom bar
        '.bulk-bar:not([hidden])',              // bookings.php / agents.php bulk actions
        '.pq-bulk:not([hidden])',               // payments.php "✓ Approve picked"
        '.cmp-bar.on',                          // agent-ranking.php "⚖️ Compare"
        '.ap-save',                             // agreement-points.php save bar (always pinned)
        '.co-save',                             // company.php save bar (always pinned)
        '.ct-save',                             // places.php / tours.php save bar (includes/contentpages.php)
        '.cp-act',                              // card-print.php Print / PDF footer (mc2, sticky on desktop)
        '.vc-actions',                          // visiting-cards.php Download / Share row (vc1-vc6, always sticky)
    ];
}

/**
 * The fixed "🤖 AI" link (P8-14b): bottom-right, above the phone dock / the
 * SmartBook pay bar (--admin-fab-bottom, admin_css), 42px tall, theme tokens
 * so it reads in light and dark. It steps aside while a page's own bottom
 * bar is up (admin_ai_link_bars()) or the menu drawer is open, the page gets
 * room at the bottom so it never covers the last row, and it never prints.
 * A browser without :has() cannot tell when a bar is up, so there the link is
 * not shown at all (the menu still opens the AI page) rather than risk
 * covering a bar's button.
 */
function admin_ai_link_html(): string
{
    return '<style>'
        . '.adm-ai-go{position:fixed;right:16px;bottom:var(--admin-fab-bottom,16px);z-index:34;display:inline-flex;align-items:center;justify-content:center;gap:6px;'
        . 'box-sizing:border-box;min-height:42px;min-width:42px;padding:0 14px;border-radius:999px;background:var(--card,#fff);color:var(--ink,#1b2436);'
        . 'border:1px solid var(--line,#e5e9f0);box-shadow:0 6px 18px rgba(11,18,32,.18);font:700 14px/1 system-ui,-apple-system,"Segoe UI",sans-serif;'
        . 'text-decoration:none;white-space:nowrap}'
        . '.adm-ai-go:hover{background:var(--hover,#eef2fa);color:var(--ink,#1b2436)}'
        . '.adm-ai-go:focus-visible{outline:3px solid var(--orange,#F07C1F);outline-offset:2px}'
        . ':root[data-theme="dark"] .adm-ai-go{box-shadow:0 6px 18px rgba(0,0,0,.55)}'
        . 'body:has(.adm-ai-go) main.wrap{padding-bottom:calc(var(--admin-fab-bottom,16px) + 64px)}'
        . 'body:has(' . implode(',', admin_ai_link_bars()) . ') .adm-ai-go{display:none}'
        . 'body.nav-open .adm-ai-go{display:none}'
        . '@supports not selector(:has(a)){.adm-ai-go{display:none}}'
        . '@media print{.adm-ai-go{display:none!important}}'
        . '</style>'
        . '<a class="adm-ai-go" id="admAiGo" href="/admin/ai-copilot.php" aria-label="एआई सहायक · AI Sahayak" title="एआई सहायक · AI Sahayak">🤖 AI</a>';
}

/**
 * 16 Nov 2026 (v2.0, P3-1a): the small "S Hari AI" settings button on every
 * staff page, for the people the AI command box on easy-settings.php accepts
 * a command from (the same $canCmd rule). Not on the AI pages themselves, the
 * lock / PIN / password pages or a print view. One deferred script, nothing
 * else; it posts to admin/api/ai-settings.php (same preview -> Yes -> apply
 * path and audit as easy-settings.php). Its bottom offset clears the phone
 * dock on admin/home.php: --admin-fab-bottom in admin_css().
 */
function admin_ai_bubble_on(): bool
{
    try {
        $page = basename((string) ($_SERVER['SCRIPT_NAME'] ?? ''));
        $skip = ['easy-settings.php', 'ai-copilot.php', 'login.php', 'quick-unlock.php', 'pin-setup.php', 'setup.php',
                 'change-password.php', 'logout.php', 'payslip.php'];
        if (in_array($page, $skip, true) || isset($_GET['print'])) {
            return false;
        }
        // admin/api/ai-settings.php and easy-settings.php both boot with dashboard.view:
        // a role ticked routes.edit / schedules.manage without it would get a button that only 403s
        if (!Auth::can('dashboard.view')
            || !(Auth::canManageSettings() || Auth::can('routes.edit') || Auth::can('schedules.manage'))) {
            return false;
        }
        return is_file(dirname(__DIR__) . '/assets/js/admin-ai-bubble.js');
    } catch (Throwable $e) {
        return false;   // never let the button break a page
    }
}

/**
 * Style + behaviour for `table.dt` list pages. A table opts in with
 * class="dt no-card" (no-card keeps the phone card-table treatment off:
 * these are spreadsheet views that scroll sideways with a sticky first
 * column). Controls live in an element named by data-controls: a .dt-q
 * search box, any [data-dt-filter="attr"] select / date input (matched
 * against the row's data-<attr>), and a .dt-count badge. Headers sort on
 * click (data-type="num" for numbers, data-nosort to skip); a cell's
 * data-sort wins over its text. Buttons with data-dt-toggle="<rowId>" show
 * or hide the matching detail / edit row.
 */
function admin_datatable_assets(): string
{
    return <<<'HTML'
<style>
.dt-bar{display:flex;flex-wrap:wrap;gap:8px;align-items:center;margin:0 0 10px}
.dt-bar input,.dt-bar select{padding:9px 11px;border:1px solid var(--line);border-radius:9px;background:var(--card);color:var(--ink);font-size:14px;min-height:40px}
.dt-bar .dt-q{flex:1 1 220px;min-width:0}
.dt-bar .dt-count{margin-left:auto;font-size:12px;color:var(--mut);font-variant-numeric:tabular-nums;white-space:nowrap}
.dt-wrap{overflow:auto;max-height:78vh;border:1px solid var(--line);border-radius:12px;background:var(--card);-webkit-overflow-scrolling:touch}
table.dt{width:100%;border-collapse:separate;border-spacing:0;font-size:13.5px;min-width:900px}
table.dt th,table.dt td{padding:9px 10px;border-bottom:1px solid var(--line);vertical-align:top;white-space:nowrap}
table.dt th{position:sticky;top:0;z-index:2;background:var(--head);font-size:11.5px;letter-spacing:.04em;text-transform:uppercase;color:var(--mut);text-align:left}
table.dt th.dt-sortable{cursor:pointer;user-select:none}
table.dt th.dt-sortable::after{content:"↕";opacity:.35;margin-left:5px;font-size:11px}
table.dt th[data-dir="asc"]::after{content:"↑";opacity:1;color:var(--blue)}
table.dt th[data-dir="desc"]::after{content:"↓";opacity:1;color:var(--blue)}
table.dt th:first-child,table.dt td:first-child{position:sticky;left:0;z-index:1;background:var(--card);box-shadow:1px 0 0 var(--line)}
table.dt th:first-child{z-index:3;background:var(--head)}
table.dt tbody tr:hover td{background:var(--hover)}
table.dt tbody tr:hover td:first-child{background:var(--hover)}
table.dt td.num{text-align:right;font-variant-numeric:tabular-nums}
table.dt td.wrap{white-space:normal;min-width:180px}
table.dt tr.dt-x td{white-space:normal;background:var(--bg);border-bottom:2px solid var(--line)}
table.dt tr.dt-x[hidden]{display:none}
.dt-acts{display:inline-flex;gap:4px;flex-wrap:wrap}
.dt-acts .btn{padding:5px 9px;font-size:12px;min-height:32px}
.dt-grid{display:grid;grid-template-columns:repeat(auto-fit,minmax(200px,1fr));gap:8px 16px;padding:6px 2px}
.dt-grid label{display:flex;flex-direction:column;gap:3px;font-size:11.5px;text-transform:uppercase;letter-spacing:.03em;color:var(--mut)}
.dt-grid label input,.dt-grid label select{font-size:14px;padding:8px 10px;border:1px solid var(--line);border-radius:8px;background:var(--card);color:var(--ink);text-transform:none;letter-spacing:0}
.dt-grid .kv b{display:block;font-size:14px;color:var(--ink);font-weight:600;text-transform:none;letter-spacing:0;white-space:normal}
@media (max-width:820px){table.dt{min-width:760px;font-size:13px}.dt-wrap{max-height:none;border-radius:10px}.dt-bar .dt-count{margin-left:0}
/* 14 Nov 2026: a .dt that is also a phone card-table (20 pages hard-code
   "dt card-table") is not a spreadsheet - no sticky first column inside a card.
   Its 760px min-width is lifted by the shared card-table rule in admin_css(). */
table.dt.card-table td:first-child{position:static;box-shadow:none}}
/* Phones: row buttons and the filter bar meet the 44px touch target the rest
   of the admin already keeps (the compact 32px is a desktop-only density). */
@media (pointer:coarse){.dt-acts .btn{min-height:44px;padding:8px 12px}.dt-bar input,.dt-bar select{min-height:44px}}
</style>
<script>
(function(){
  var tables=document.querySelectorAll('table.dt');
  for(var i=0;i<tables.length;i++) init(tables[i]);
  function init(t){
    var tb=t.tBodies[0]; if(!tb) return;
    var rows=Array.prototype.filter.call(tb.rows,function(r){return !r.classList.contains('dt-x');});
    var ctrl=document.getElementById(t.getAttribute('data-controls')||'');
    var q=ctrl?ctrl.querySelector('.dt-q'):null;
    var filters=ctrl?Array.prototype.slice.call(ctrl.querySelectorAll('[data-dt-filter]')):[];
    var count=ctrl?ctrl.querySelector('.dt-count'):null;
    function extraOf(r){var n=r.nextElementSibling,out=[];while(n&&n.classList.contains('dt-x')){out.push(n);n=n.nextElementSibling;}return out;}
    function apply(){
      var needle=(q&&q.value?q.value:'').trim().toLowerCase(),shown=0;
      rows.forEach(function(r){
        var ok=true;
        if(needle){ok=(r.getAttribute('data-search')||r.textContent).toLowerCase().indexOf(needle)>=0;}
        for(var k=0;ok&&k<filters.length;k++){
          var f=filters[k],v=f.value; if(!v) continue;
          var rv=r.getAttribute('data-'+f.getAttribute('data-dt-filter'))||'';
          if(f.tagName==='SELECT') ok=(rv===v);
          else if(f.type==='date'||f.type==='month') ok=(f.getAttribute('data-dt-mode')==='max')?(rv!==''&&rv.slice(0,v.length)<=v):(rv!==''&&rv.slice(0,v.length)>=v);
          else ok=rv.toLowerCase().indexOf(v.toLowerCase())>=0;
        }
        r.style.display=ok?'':'none';
        if(!ok) extraOf(r).forEach(function(x){x.hidden=true;});
        if(ok) shown++;
      });
      if(count) count.textContent=shown+' / '+rows.length;
    }
    if(q) q.addEventListener('input',apply);
    filters.forEach(function(f){f.addEventListener('change',apply);f.addEventListener('input',apply);});
    var ths=t.tHead&&t.tHead.rows[0]?Array.prototype.slice.call(t.tHead.rows[0].cells):[];
    ths.forEach(function(th,ci){
      if(th.hasAttribute('data-nosort')) return;
      th.classList.add('dt-sortable'); th.setAttribute('tabindex','0');
      var dir=0;
      function val(r){var c=r.cells[ci]; if(!c) return ''; var v=c.hasAttribute('data-sort')?c.getAttribute('data-sort'):c.textContent.trim();
        if((th.getAttribute('data-type')||'text')==='num'){var n=parseFloat(String(v).replace(/[^0-9.\-]/g,''));return isNaN(n)?-Infinity:n;} return String(v).toLowerCase();}
      function sortBy(){dir=dir===1?-1:1; ths.forEach(function(o){o.removeAttribute('data-dir');}); th.setAttribute('data-dir',dir===1?'asc':'desc');
        rows.sort(function(a,b){var av=val(a),bv=val(b);return av<bv?-dir:(av>bv?dir:0);});
        rows.forEach(function(r){var ex=extraOf(r);tb.appendChild(r);ex.forEach(function(x){tb.appendChild(x);});});}
      th.addEventListener('click',sortBy);
      th.addEventListener('keydown',function(e){if(e.key==='Enter'||e.key===' '){e.preventDefault();sortBy();}});
    });
    t.addEventListener('click',function(e){
      var b=e.target.closest('[data-dt-toggle]'); if(!b) return;
      var x=document.getElementById(b.getAttribute('data-dt-toggle')); if(!x) return;
      var open=x.hidden; var r=x.previousElementSibling; while(r&&r.classList.contains('dt-x')) r=r.previousElementSibling;
      if(r) extraOf(r).forEach(function(o){o.hidden=true;});
      x.hidden=!open; if(open){var f=x.querySelector('input:not([type=hidden]),select');if(f)f.focus();}
    });
    apply();
  }
})();
</script>
HTML;
}

/**
 * Collapsible sidebar sections. The server renders the active section already
 * open; this restores the admin's remembered open/closed set from localStorage
 * (a section is open if it is server-active OR in the remembered set), and
 * persists every toggle. Pure presentation — no links, perms or DOM ids change.
 */
/** Auto card-table for phones — see admin_footer(). */
function admin_cards_js(): string
{
    return <<<'JS'
(function () {
  if (!window.matchMedia) return;
  var mq = window.matchMedia('(max-width:820px)');
  // Re-run when the viewport crosses the breakpoint (rotated tablet, resized
  // window) — conversion is idempotent, already-converted tables are skipped.
  if (mq.addEventListener) mq.addEventListener('change', function (e) { if (e.matches) run(); });
  else if (mq.addListener) mq.addListener(function (e) { if (e.matches) run(); });
  if (mq.matches) run();
  // 14 Nov 2026: a total row (<tfoot>) is shown as one more card on a phone;
  // give its cells the header text of the column they sit under. The first
  // cell with text is the row's own caption ("Total") and a cell spanning
  // several columns belongs to none of them - both stay unlabelled.
  function foot(t, labels) {
    if (!t.tFoot) return;
    for (var r = 0; r < t.tFoot.rows.length; r++) {
      var cs = t.tFoot.rows[r].cells, col = 0, caption = false;
      for (var c = 0; c < cs.length; c++) {
        var span = cs[c].colSpan || 1, has = (cs[c].textContent || '').replace(/\s+/g, '') !== '';
        if (has && !caption) caption = true;
        else if (has && span === 1 && labels[col] && !cs[c].hasAttribute('data-label')) cs[c].setAttribute('data-label', labels[col]);
        col += span;
      }
    }
  }
  function run() {
  var tables = document.querySelectorAll('table');
  for (var k = 0; k < tables.length; k++) {
    var t = tables[k];
    if (/(^|\s)(no-card|sm-table)(\s|$)/.test(t.className)) continue;
    if (!t.tHead || !t.tHead.rows[0]) continue;
    var ths = t.tHead.rows[0].cells, labels = [];
    for (var i = 0; i < ths.length; i++) labels.push((ths[i].textContent || '').replace(/\s+/g, ' ').trim());
    if (t.classList.contains('card-table')) { foot(t, labels); continue; }   // hand-written card-table: body labels are its own
    if (labels.length < 3) continue;                      // 1-2 column tables read fine as they are
    var ok = true, rows = [];
    for (var b = 0; b < t.tBodies.length; b++) for (var r = 0; r < t.tBodies[b].rows.length; r++) rows.push(t.tBodies[b].rows[r]);
    for (var j = 0; j < rows.length && ok; j++) {
      var cells = rows[j].cells;
      if (cells.length === 1 && cells[0].colSpan > 1) continue; // "nothing here" placeholder row
      if (cells.length !== labels.length) ok = false;
    }
    if (!ok) continue;
    for (var j2 = 0; j2 < rows.length; j2++) {
      var cs = rows[j2].cells;
      if (cs.length === 1 && cs[0].colSpan > 1) continue;
      for (var c = 0; c < cs.length; c++) if (!cs[c].hasAttribute('data-label') && labels[c]) cs[c].setAttribute('data-label', labels[c]);
    }
    foot(t, labels);
    t.classList.add('card-table');
  }
  }
})();
JS;
}

function admin_nav_js(): string
{
    return <<<'JS'
function shgNavToggle(btn){
  try{
    var g = btn.closest('.side-group'); if(!g) return;
    g.classList.toggle('open');
    // 13 Nov 2026 (mg14): one trunk at a time — Main and Recent are not trunks
    if(g.classList.contains('open') && !g.classList.contains('side-recent')){
      document.querySelectorAll('.side-group.open:not(.side-recent)').forEach(function(x){ if(x !== g) x.classList.remove('open'); });
    }
    var open = [];
    document.querySelectorAll('.side-group.open').forEach(function(x){ open.push(x.getAttribute('data-sec')); });
    localStorage.setItem('shg_nav_open', JSON.stringify(open));
  }catch(e){}
}
(function(){
  try{
    var raw = localStorage.getItem('shg_nav_open');
    if(!raw) return;                 // first visit: keep the server default (active section open)
    var open = JSON.parse(raw) || [];
    // the page's own trunk (opened by the server) wins; otherwise the last trunk the person left open
    var hasTrunk = !!document.querySelector('.side-group.open:not(.side-recent)');
    var groups = Array.prototype.slice.call(document.querySelectorAll('.side-group'));
    groups.forEach(function(g){
      if(g.classList.contains('side-recent') && open.indexOf(g.getAttribute('data-sec')) >= 0){ g.classList.add('open'); }
    });
    if(!hasTrunk){
      for(var i = open.length - 1; i >= 0; i--){
        var t = groups.filter(function(g){ return !g.classList.contains('side-recent') && g.getAttribute('data-sec') === open[i]; })[0];
        if(t){ t.classList.add('open'); break; }
      }
    }
  }catch(e){}
})();
JS;
}

/**
 * Polls admin/pending-count.php every 20s. Updates the sidebar badge
 * unconditionally; only chimes + shows the "new payment" banner when the
 * count goes UP versus the last check (never on the first load of a
 * session, and never just because the count went down after someone
 * else verified one).
 */
function admin_poll_js(): string
{
    return <<<JS
(function () {
  var KEY_LAST = 'shg_admin_last_pending';

  function beep() {
    try { if (localStorage.getItem('shg_admin_sound') === '0') return; } catch (e) {}
    try {
      var ctx = new (window.AudioContext || window.webkitAudioContext)();
      [880, 1100].forEach(function (freq, i) {
        setTimeout(function () {
          var o = ctx.createOscillator(), g = ctx.createGain();
          o.type = 'sine'; o.frequency.value = freq;
          g.gain.setValueAtTime(0.0001, ctx.currentTime);
          g.gain.exponentialRampToValueAtTime(0.15, ctx.currentTime + 0.02);
          g.gain.exponentialRampToValueAtTime(0.0001, ctx.currentTime + 0.4);
          o.connect(g); g.connect(ctx.destination);
          o.start(); o.stop(ctx.currentTime + 0.45);
        }, i * 180);
      });
    } catch (e) {}
  }

  /* px1 (19 Nov 2026, owner: "naya ticket aayo bhane admin lai notification + sound"): the office
     hears a rising three-note chime and sees a green bar when a ticket is cut anywhere (website,
     WhatsApp, an agent, a counter). Sound can be muted per phone from the drawer (shg_admin_sound). */
  function soundOn() { try { return localStorage.getItem('shg_admin_sound') !== '0'; } catch (e) { return true; } }
  function chime() {
    if (!soundOn()) return;
    try { if (navigator.vibrate) navigator.vibrate([60, 40, 60]); } catch (e) {}
    try {
      var ctx = new (window.AudioContext || window.webkitAudioContext)();
      [659, 784, 1047].forEach(function (freq, i) {
        var o = ctx.createOscillator(), g = ctx.createGain(), t = ctx.currentTime + i * 0.14;
        o.type = 'triangle'; o.frequency.value = freq;
        g.gain.setValueAtTime(0.0001, t);
        g.gain.exponentialRampToValueAtTime(0.18, t + 0.02);
        g.gain.exponentialRampToValueAtTime(0.0001, t + 0.34);
        o.connect(g); g.connect(ctx.destination); o.start(t); o.stop(t + 0.36);
      });
    } catch (e) {}
  }
  function showTicketBanner(n) {
    var el = document.getElementById('newTicketBanner');
    if (!el) {
      el = document.createElement('a');
      el.id = 'newTicketBanner';
      el.href = '/admin/bookings.php';
      el.style.cssText = 'position:fixed;left:12px;right:12px;top:60px;z-index:60;background:#0a6b3b;color:#fff;'
        + 'padding:14px 16px;border-radius:18px;box-shadow:0 10px 28px rgba(0,0,0,.35);display:flex;align-items:center;'
        + 'gap:10px;font-size:16px;font-weight:700;text-decoration:none;max-width:460px;margin:0 auto;'
        + 'transform:translateY(-140%);transition:transform .32s cubic-bezier(.2,.9,.2,1)';
      el.innerHTML = '<span style="font-size:22px">🎫</span><span data-t style="flex:1"></span><span style="opacity:.85">खोल्नुहोस् →</span>';
      document.body.appendChild(el);
    }
    el.querySelector('[data-t]').textContent = 'नयाँ टिकट आयो · New ticket' + (n > 1 ? ' (' + n + ')' : '');
    requestAnimationFrame(function () { el.style.transform = 'none'; });
    clearTimeout(el._h); el._h = setTimeout(function () { el.style.transform = 'translateY(-140%)'; }, 9000);
  }

  function showBanner(n) {
    var el = document.getElementById('newPaymentBanner');
    if (!el) {
      el = document.createElement('div');
      el.id = 'newPaymentBanner';
      el.style.cssText = 'position:fixed;top:66px;right:16px;z-index:50;background:#12264E;color:#fff;'
        + 'padding:12px 16px;border-radius:10px;box-shadow:0 8px 24px rgba(0,0,0,.25);display:flex;'
        + 'align-items:center;gap:10px;font-size:13px;max-width:320px';
      el.innerHTML = '<span></span><button type="button" style="background:#F07C1F;border:0;color:#fff;'
        + 'padding:6px 10px;border-radius:7px;font-weight:700;cursor:pointer;font-size:12px">Refresh</button>';
      el.querySelector('button').onclick = function () { location.reload(); };
      document.body.appendChild(el);
    }
    el.querySelector('span').textContent = n + ' new payment' + (n === 1 ? '' : 's') + ' waiting for verification.';
    el.style.display = 'flex';
  }

  // Bookings-list live pill: a page that renders the bookings list drops a
  // hidden #liveNewBookings[data-since="<maxId at load>"] anchor. When the
  // server's current max booking id climbs past that baseline, show a
  // non-intrusive "N new bookings — Refresh" pill instead of forcing a reload.
  function showBookingsPill(n) {
    var anchor = document.getElementById('liveNewBookings');
    if (!anchor) return;
    var el = document.getElementById('newBookingsPill');
    if (!el) {
      el = document.createElement('div');
      el.id = 'newBookingsPill';
      el.style.cssText = 'position:fixed;top:112px;right:16px;z-index:50;background:#0a6b3b;color:#fff;'
        + 'padding:12px 16px;border-radius:10px;box-shadow:0 8px 24px rgba(0,0,0,.25);display:flex;'
        + 'align-items:center;gap:10px;font-size:13px;max-width:320px';
      el.innerHTML = '<span></span><button type="button" style="background:#fff;border:0;color:#0a6b3b;'
        + 'padding:6px 10px;border-radius:7px;font-weight:700;cursor:pointer;font-size:12px">Refresh</button>';
      el.querySelector('button').onclick = function () { location.reload(); };
      document.body.appendChild(el);
    }
    el.querySelector('span').textContent = n + ' new booking' + (n === 1 ? '' : 's') + ' since you opened this list.';
    el.style.display = 'flex';
  }

  function poll() {
    // fx1: the call-style ring (assets/js/admin-ring.js) rides this same tick - it has no poller of its own
    if (window.SHGRing) { try { window.SHGRing.tick(); } catch (e) {} }
    fetch('pending-count.php', { credentials: 'same-origin', headers: { 'Accept': 'application/json' } })
      .then(function (r) { return r.ok ? r.json() : null; })
      .then(function (j) {
        if (!j || typeof j.pending !== 'number') return;
        // New-bookings pill (only on pages that supply the baseline anchor).
        var anchor = document.getElementById('liveNewBookings');
        if (anchor && typeof j.maxBooking === 'number') {
          var since = parseInt(anchor.getAttribute('data-since') || '0', 10);
          if (since > 0 && j.maxBooking > since) { showBookingsPill(j.maxBooking - since); }
        }
        // px1: a ticket was cut since the last look - tell the office (not on the selling screens, which beep themselves)
        if (window.SHG_NEW_TICKET_ALERT && typeof j.maxBooking === 'number') {
          var lastB = parseInt(sessionStorage.getItem('shg_admin_last_maxb') || '-1', 10);
          var selling = !!document.getElementById('smartBook') || /quick-ticket|new-booking/.test(location.pathname);
          var ringing = !!(window.SHGRing && window.SHGRing.ringing);   // fx4: only while a ring card / bar is sounding - the old chime stays for everyone else
          if (lastB >= 0 && j.maxBooking > lastB && !selling && !ringing) { chime(); showTicketBanner(j.maxBooking - lastB); }
          sessionStorage.setItem('shg_admin_last_maxb', String(j.maxBooking));
        }
        var badge = document.getElementById('navBadgePayments');
        if (badge) {
          if (j.pending > 0) {
            badge.textContent = j.pending; badge.style.display = 'inline-block';
            // Keep money visible: if the payments badge sits inside a collapsed
            // nav group, open that group so the pending count is never hidden.
            var grp = badge.closest && badge.closest('.side-group');
            if (grp) { grp.classList.add('open'); }
            // fx1 hub menu: the Money row may sit in the More fold - open it once per page, the person may close it again
            var det = badge.closest && badge.closest('details.hm-more');
            if (det && !det.open && !det.hasAttribute('data-pay-open')) { det.open = true; det.setAttribute('data-pay-open', '1'); }
          } else { badge.style.display = 'none'; }
        }
        var last = parseInt(sessionStorage.getItem(KEY_LAST) || '-1', 10);
        if (last >= 0 && j.pending > last) { beep(); showBanner(j.pending - last); }
        sessionStorage.setItem(KEY_LAST, String(j.pending));
      })
      .catch(function () {});
  }
  poll();
  // 15s — "within seconds" per the ask, still gentle on the single VPS (two
  // cheap scalar reads per tick). Skips work while the tab is hidden.
  setInterval(function () { if (!document.hidden) poll(); }, 15000);
})();
JS;
}

/**
 * Global-search autosuggest — Phase 3. Debounces per keystroke, hits
 * admin/api/search.php, renders a keyboard-navigable dropdown. Kept
 * as a single IIFE so it works on every admin page without a bundler.
 */
function admin_search_js(): string
{
    return <<<'JS'
(function () {
  var form = document.querySelector('.tb-search'); if (!form) return;
  var input = form.querySelector('input[type="search"]');
  var box   = form.querySelector('#tbSuggest');
  if (!input || !box) return;

  var timer = null, latest = 0, cursor = -1, items = [];

  function iconFor(type) {
    return type === 'booking' ? '🎫' : type === 'passenger' ? '👤' :
           type === 'ticket'  ? '🎟️' : type === 'bus'      ? '🚌' :
           type === 'route'   ? '🛣️' : type === 'agent'    ? '🧑‍💼' : '🔎';
  }
  function labelFor(type) {
    return type === 'booking' ? 'Bookings' : type === 'passenger' ? 'Passengers' :
           type === 'ticket'  ? 'Tickets'  : type === 'bus'       ? 'Buses'      :
           type === 'route'   ? 'Routes'   : type === 'agent'      ? 'Agents'     : 'Results';
  }
  function esc(s) { return String(s == null ? '' : s).replace(/[&<>"']/g,
    function (c) { return {'&':'&amp;','<':'&lt;','>':'&gt;','"':'&quot;',"'":'&#39;'}[c]; }); }

  function render(rows) {
    items = rows || [];
    cursor = -1;
    if (items.length === 0) {
      box.innerHTML = '<div class="tbs-empty">No matches.</div>';
      box.hidden = false;
      return;
    }
    var out = [], lastType = null;
    items.forEach(function (r, i) {
      if (r.type !== lastType) {
        out.push('<div class="tbs-sec">' + esc(labelFor(r.type)) + '</div>');
        lastType = r.type;
      }
      out.push('<a data-idx="' + i + '" href="' + esc(r.href) + '">'
        + '<span class="tbs-icon">' + iconFor(r.type) + '</span>'
        + '<span>' + esc(r.title) + (r.subtitle ? '<br><small style="color:var(--mut)">' + esc(r.subtitle) + '</small>' : '') + '</span>'
        + (r.meta ? '<span class="tbs-meta">' + esc(r.meta) + '</span>' : '')
        + '</a>');
    });
    box.innerHTML = out.join('');
    box.hidden = false;
  }

  function fetchSuggest(q) {
    var id = ++latest;
    fetch('/admin/api/search.php?q=' + encodeURIComponent(q) + '&suggest=1', {
      credentials: 'same-origin', headers: { 'Accept': 'application/json' }
    })
      .then(function (r) { return r.ok ? r.json() : null; })
      .then(function (j) {
        if (id !== latest) return;
        render(j && j.results ? j.results : []);
      })
      .catch(function () { if (id === latest) render([]); });
  }

  input.addEventListener('input', function () {
    var q = input.value.trim();
    clearTimeout(timer);
    if (q.length < 2) { box.hidden = true; box.innerHTML = ''; return; }
    timer = setTimeout(function () { fetchSuggest(q); }, 180);
  });

  input.addEventListener('keydown', function (e) {
    if (box.hidden || items.length === 0) return;
    if (e.key === 'ArrowDown') { e.preventDefault(); cursor = Math.min(items.length - 1, cursor + 1); paintCursor(); }
    else if (e.key === 'ArrowUp') { e.preventDefault(); cursor = Math.max(-1, cursor - 1); paintCursor(); }
    else if (e.key === 'Enter' && cursor >= 0) { e.preventDefault(); var a = box.querySelector('a[data-idx="' + cursor + '"]'); if (a) window.location.href = a.getAttribute('href'); }
    else if (e.key === 'Escape') { box.hidden = true; }
  });
  function paintCursor() {
    box.querySelectorAll('a').forEach(function (a) { a.classList.remove('act'); });
    var a = box.querySelector('a[data-idx="' + cursor + '"]');
    if (a) { a.classList.add('act'); a.scrollIntoView({ block: 'nearest' }); }
  }

  document.addEventListener('click', function (e) {
    if (!form.contains(e.target)) box.hidden = true;
  });
  input.addEventListener('focus', function () { if (box.innerHTML !== '') box.hidden = false; });
})();
JS;
}

/** Small helper: a coloured status pill. */
function admin_pill(string $status): string
{
    $map = [
        'pending'    => ['#8a6d00', '#fff4d1', 'Pending'],
        'confirmed'  => ['#0a6b3b', '#d7f4e3', 'Confirmed'],
        'verified'   => ['#0a6b3b', '#d7f4e3', 'Verified'],
        'cancelled'  => ['#8a1f1f', '#f7dcdc', 'Cancelled'],
        'rejected'   => ['#8a1f1f', '#f7dcdc', 'Rejected'],
        'expired'    => ['#555',    '#e7e7e7', 'Expired'],
        'cod_pending'=> ['#7a4a00', '#ffe6c7', 'Pay at counter'],
    ];
    [$fg, $bg, $label] = $map[$status] ?? ['#333', '#eee', ucfirst($status)];
    return '<span class="pill" style="color:' . $fg . ';background:' . $bg . '">' . Security::e($label) . '</span>';
}

/**
 * Admin SVG icon sprite — one place, every admin page. Rendered once
 * inside admin_header() right after <body>, then referenced with
 * <svg class="a-ic"><use href="#a-KEY"/></svg>. Stroke inherits
 * currentColor via CSS so the sidebar's on/off palette themes the icons.
 */
function admin_sprite(): string
{
    return <<<'SVG'
<svg xmlns="http://www.w3.org/2000/svg" width="0" height="0" style="position:absolute;width:0;height:0;overflow:hidden" aria-hidden="true" focusable="false">
<defs>
<symbol id="a-dashboard" viewBox="0 0 24 24"><path d="M3 3v18h18"/><path d="M7 16V9M12 16v-5M17 16v-9"/></symbol>
<symbol id="a-chevron" viewBox="0 0 24 24"><path d="M9 18l6-6-6-6"/></symbol>
<symbol id="a-ticket-alt" viewBox="0 0 24 24"><path d="M2 9a3 3 0 0 1 0 6v2a2 2 0 0 0 2 2h16a2 2 0 0 0 2-2v-2a3 3 0 0 1 0-6V7a2 2 0 0 0-2-2H4a2 2 0 0 0-2 2z"/><path d="M13 5v2M13 11v2M13 17v2"/></symbol>
<symbol id="a-doc" viewBox="0 0 24 24"><path d="M14 2H6a2 2 0 0 0-2 2v16a2 2 0 0 0 2 2h12a2 2 0 0 0 2-2V8z"/><path d="M14 2v6h6M9 13h6M9 17h6"/></symbol>
<symbol id="a-user-solo" viewBox="0 0 24 24"><circle cx="12" cy="8" r="4"/><path d="M4 21v-1a8 8 0 0 1 16 0v1"/></symbol>
<symbol id="a-notepad" viewBox="0 0 24 24"><path d="M8 3h8a2 2 0 0 1 2 2v14a2 2 0 0 1-2 2H8a2 2 0 0 1-2-2V5a2 2 0 0 1 2-2z"/><path d="M9 8h6M9 12h6M9 16h4"/></symbol>
<symbol id="a-chart-up" viewBox="0 0 24 24"><polyline points="23 6 13.5 15.5 8.5 10.5 1 18"/><polyline points="17 6 23 6 23 12"/></symbol>
<symbol id="a-card" viewBox="0 0 24 24"><rect x="2" y="5" width="20" height="14" rx="2"/><path d="M2 10h20M6 15h4"/></symbol>
<symbol id="a-refund" viewBox="0 0 24 24"><path d="M3 12a9 9 0 1 0 3.5-7.1"/><polyline points="3 3 3 8 8 8"/><path d="M12 8v4l3 2"/></symbol>
<symbol id="a-ticket" viewBox="0 0 24 24"><path d="M2 9a3 3 0 0 1 0 6v2a2 2 0 0 0 2 2h16a2 2 0 0 0 2-2v-2a3 3 0 0 1 0-6V7a2 2 0 0 0-2-2H4a2 2 0 0 0-2 2z"/><path d="M13 5v14"/></symbol>
<symbol id="a-clipboard" viewBox="0 0 24 24"><rect x="8" y="2" width="8" height="4" rx="1"/><path d="M16 4h2a2 2 0 0 1 2 2v14a2 2 0 0 1-2 2H6a2 2 0 0 1-2-2V6a2 2 0 0 1 2-2h2"/><path d="M9 12h6M9 16h4"/></symbol>
<symbol id="a-mail" viewBox="0 0 24 24"><rect x="2" y="5" width="20" height="14" rx="2"/><path d="m2 7 10 6 10-6"/></symbol>
<symbol id="a-users" viewBox="0 0 24 24"><path d="M16 21v-2a4 4 0 0 0-4-4H5a4 4 0 0 0-4 4v2"/><circle cx="8.5" cy="7" r="4"/><path d="M22 21v-2a4 4 0 0 0-3-3.87"/><path d="M17.5 3.13a4 4 0 0 1 0 7.75"/></symbol>
<symbol id="a-road" viewBox="0 0 24 24"><path d="M6 3 3 21M18 3l3 18M12 3v3M12 10v3M12 17v3"/></symbol>
<symbol id="a-clock" viewBox="0 0 24 24"><circle cx="12" cy="12" r="10"/><path d="M12 6v6l4 2"/></symbol>
<symbol id="a-seat" viewBox="0 0 24 24"><path d="M5 12a3 3 0 0 1 3-3h4v9H8z"/><path d="M12 9v9h4a3 3 0 0 0 3-3v-3a3 3 0 0 0-3-3z"/><path d="M8 21v-3M16 21v-3"/></symbol>
<symbol id="a-camera" viewBox="0 0 24 24"><path d="M23 19a2 2 0 0 1-2 2H3a2 2 0 0 1-2-2V8a2 2 0 0 1 2-2h4l2-3h6l2 3h4a2 2 0 0 1 2 2z"/><circle cx="12" cy="13" r="4"/></symbol>
<symbol id="a-msg" viewBox="0 0 24 24"><path d="M21 15a2 2 0 0 1-2 2H7l-4 4V5a2 2 0 0 1 2-2h14a2 2 0 0 1 2 2z"/></symbol>
<symbol id="a-trophy" viewBox="0 0 24 24"><path d="M6 9H4.5a2.5 2.5 0 0 1 0-5H6"/><path d="M18 9h1.5a2.5 2.5 0 0 0 0-5H18"/><path d="M4 22h16"/><path d="M10 18v4M14 18v4"/><path d="M18 2H6v7a6 6 0 0 0 12 0V2Z"/></symbol>
<symbol id="a-star" viewBox="0 0 24 24"><path d="M12 2.6l2.9 5.9 6.5.95-4.7 4.58 1.11 6.47L12 17.45l-5.81 3.05 1.11-6.47L2.6 9.45l6.5-.95L12 2.6Z"/></symbol>
<symbol id="a-shield" viewBox="0 0 24 24"><path d="M12 22s8-4 8-10V5l-8-3-8 3v7c0 6 8 10 8 10z"/><path d="m9 12 2 2 4-4"/></symbol>
<symbol id="a-user-cog" viewBox="0 0 24 24"><circle cx="10" cy="7" r="4"/><path d="M2 21v-1a6 6 0 0 1 8-5.66"/><circle cx="18" cy="17" r="3"/><path d="M18 12v1M18 21v1M13.76 14.76l.71.71M22.24 21.24l-.71-.71"/></symbol>
<symbol id="a-cog" viewBox="0 0 24 24"><circle cx="12" cy="12" r="3"/><path d="M19.4 15a1.65 1.65 0 0 0 .33 1.82l.06.06a2 2 0 1 1-2.83 2.83l-.06-.06a1.65 1.65 0 0 0-1.82-.33 1.65 1.65 0 0 0-1 1.51V21a2 2 0 1 1-4 0v-.09A1.65 1.65 0 0 0 9 19.4a1.65 1.65 0 0 0-1.82.33l-.06.06a2 2 0 1 1-2.83-2.83l.06-.06a1.65 1.65 0 0 0 .33-1.82 1.65 1.65 0 0 0-1.51-1H3a2 2 0 1 1 0-4h.09A1.65 1.65 0 0 0 4.6 9a1.65 1.65 0 0 0-.33-1.82l-.06-.06a2 2 0 1 1 2.83-2.83l.06.06a1.65 1.65 0 0 0 1.82.33H9a1.65 1.65 0 0 0 1-1.51V3a2 2 0 1 1 4 0v.09a1.65 1.65 0 0 0 1 1.51 1.65 1.65 0 0 0 1.82-.33l.06-.06a2 2 0 1 1 2.83 2.83l-.06.06a1.65 1.65 0 0 0-.33 1.82V9a1.65 1.65 0 0 0 1.51 1H21a2 2 0 1 1 0 4h-.09a1.65 1.65 0 0 0-1.51 1z"/></symbol>
<symbol id="a-globe" viewBox="0 0 24 24"><circle cx="12" cy="12" r="10"/><path d="M2 12h20M12 2a15.3 15.3 0 0 1 4 10 15.3 15.3 0 0 1-4 10 15.3 15.3 0 0 1-4-10 15.3 15.3 0 0 1 4-10z"/></symbol>
<symbol id="a-theme" viewBox="0 0 24 24"><path d="M21 12.79A9 9 0 1 1 11.21 3 7 7 0 0 0 21 12.79z"/></symbol>
<symbol id="a-key" viewBox="0 0 24 24"><path d="M21 2l-2 2m-7.61 7.61a5.5 5.5 0 1 1-7.778 7.778 5.5 5.5 0 0 1 7.777-7.777zm0 0L15.5 7.5m0 0 3 3L22 7l-3-3m-3.5 3.5L19 4"/></symbol>
<symbol id="a-bus" viewBox="0 0 24 24"><rect x="3" y="3" width="18" height="15" rx="3"/><path d="M3 10h18"/><circle cx="7.5" cy="15.5" r="1.5"/><circle cx="16.5" cy="15.5" r="1.5"/><path d="M7 21v-2M17 21v-2"/></symbol>
<symbol id="a-search" viewBox="0 0 24 24"><circle cx="11" cy="11" r="7"/><path d="m20 20-3.5-3.5"/></symbol>
<symbol id="a-plus" viewBox="0 0 24 24"><circle cx="12" cy="12" r="10"/><path d="M12 8v8M8 12h8"/></symbol>
<symbol id="a-calendar-plus" viewBox="0 0 24 24"><rect x="3" y="4" width="18" height="17" rx="2"/><path d="M16 2v4M8 2v4M3 10h18"/><path d="M12 14v5M9.5 16.5h5"/></symbol>
<symbol id="a-ledger" viewBox="0 0 24 24"><path d="M6 2h11a1 1 0 0 1 1 1v18a1 1 0 0 1-1 1H6a2 2 0 0 1-2-2V4a2 2 0 0 1 2-2z"/><path d="M9 7h6M9 11h6M9 15h4"/></symbol>
<symbol id="a-building" viewBox="0 0 24 24"><path d="M3 21V5a2 2 0 0 1 2-2h14a2 2 0 0 1 2 2v16"/><path d="M3 21h18"/><path d="M9 7h1M9 11h1M9 15h1M14 7h1M14 11h1M14 15h1"/></symbol>
<symbol id="a-grid" viewBox="0 0 24 24"><rect x="3" y="3" width="7" height="7" rx="1.5"/><rect x="14" y="3" width="7" height="7" rx="1.5"/><rect x="3" y="14" width="7" height="7" rx="1.5"/><rect x="14" y="14" width="7" height="7" rx="1.5"/></symbol>
<symbol id="a-sparkle" viewBox="0 0 24 24"><path d="M12 3l1.8 5.2L19 10l-5.2 1.8L12 17l-1.8-5.2L5 10l5.2-1.8z"/><path d="M19 15l.7 2.3L22 18l-2.3.7L19 21l-.7-2.3L16 18l2.3-.7z"/></symbol>
<symbol id="a-wallet" viewBox="0 0 24 24"><path d="M3 7a2 2 0 0 1 2-2h12a2 2 0 0 1 2 2v1"/><path d="M3 7v10a2 2 0 0 0 2 2h14a2 2 0 0 0 2-2v-7a2 2 0 0 0-2-2H5a2 2 0 0 1-2-2"/><path d="M16 13.5h2"/></symbol>
<symbol id="a-id-card" viewBox="0 0 24 24"><rect x="2" y="5" width="20" height="14" rx="2"/><circle cx="8" cy="11" r="2"/><path d="M5 16c.6-1.6 5.4-1.6 6 0M14 10h5M14 14h4"/></symbol>
<symbol id="a-calendar" viewBox="0 0 24 24"><rect x="3" y="5" width="18" height="16" rx="2"/><path d="M3 10h18M8 3v4M16 3v4"/></symbol>
</defs>
</svg>
SVG;
}

/** The admin stylesheet (kept here so pages stay self-contained). */
function admin_css(): string
{
    return <<<CSS
*{box-sizing:border-box}
:root{--navy:#12264E;--blue:#2E5FA8;--orange:#F07C1F;--ink:#1b2436;--mut:#6b7688;--line:#e5e9f0;--bg:#f4f6fb;--card:#fff;--head:#fafbfe;--hover:#eef2fa}
:root[data-theme="dark"]{--ink:#e8f0fb;--mut:#93a4be;--line:#22314a;--bg:#0b1220;--card:#111d33;--head:#0f1a2e;--hover:#182741}
body{margin:0;font-family:system-ui,-apple-system,'Segoe UI',Roboto,sans-serif;background:var(--bg);color:var(--ink)}
body,.side,.card,.panel,.panel h2,th,.toolbar input,.toolbar select,.btn.ghost{transition:background-color .2s,color .2s,border-color .2s}
.a-ic{display:inline-block;width:18px;height:18px;fill:none;stroke:currentColor;stroke-width:2;stroke-linecap:round;stroke-linejoin:round;vertical-align:middle;flex:0 0 auto}
.theme-tog{background:none;border:0;color:#fff;font-size:17px;cursor:pointer;padding:4px 8px;border-radius:7px;line-height:1;display:inline-flex;align-items:center}
.theme-tog:hover{background:rgba(255,255,255,.14)}
a{color:var(--blue);text-decoration:none}
.tb{position:sticky;top:0;z-index:30;height:56px;display:flex;align-items:center;gap:12px;padding:0 16px;
    background:var(--navy);color:#fff;box-shadow:0 1px 8px rgba(0,0,0,.15)}
.tb .brand{display:inline-flex;align-items:center;gap:8px;color:#fff;font-weight:700;font-size:16px}
.tb .brand-logo{width:50px;height:26px;object-fit:contain;filter:drop-shadow(0 1px 2px rgba(0,0,0,.3));flex:0 0 auto}
.tb .brand span{color:var(--orange);font-weight:600}
.tb .who{margin-left:auto;font-size:13px;color:#cdd6e6}
.tb .who em{font-style:normal;color:var(--orange)}
.tb .who a{color:#fff;text-decoration:underline}
.tb .menu{display:none;background:none;border:0;color:#fff;font-size:22px;cursor:pointer}
.side{position:fixed;top:56px;left:0;width:210px;height:calc(100vh - 56px);background:var(--card);border-right:1px solid var(--line);
      padding:12px 8px;overflow:auto}
.side a{display:flex;align-items:center;gap:10px;padding:11px 12px;border-radius:9px;color:var(--ink);font-weight:600;font-size:14px}
.side a span{width:22px;text-align:center}
.side a:hover{background:var(--hover)}
.side a.on{background:var(--navy);color:#fff}
.side a.hot{background:linear-gradient(90deg,rgba(240,124,31,.18),transparent 75%);border:1px solid rgba(240,124,31,.55);color:var(--ink)}
.side a.hot:hover{background:rgba(240,124,31,.24)}
.side a.hot.on{background:var(--orange);border-color:var(--orange);color:#fff}
.navbadge{margin-left:auto;background:var(--orange);color:#fff;border-radius:999px;font-size:11px;font-weight:800;padding:1px 7px;line-height:1.5}
.side a.on .navbadge{background:var(--card);color:var(--navy)}
.side a:not(.on) .navbadge{width:auto;min-width:22px;text-align:center;background:#B4480B;color:#fff}/* app1226: the count was grey on orange */

/* Phase 3: sidebar section headers — small uppercase labels that
   break up the 20-item strip into Operations / Sales / People /
   Insights / System groups. Hidden when only one section is visible
   (agent view). */
.side-sec{padding:14px 12px 4px;font-size:10px;font-weight:800;letter-spacing:1.2px;color:var(--mut);text-transform:uppercase;user-select:none}
.side-sec:first-child{padding-top:6px}
/* Collapsible nav groups (simplify pass): section headers become toggles so
   the ~25-item sidebar reads as a few tidy groups. The active section starts
   open (server-set .open); the client restores the admin's remembered set. */
.side-toggle{display:flex;align-items:center;gap:6px;width:100%;background:none;border:0;text-align:left;cursor:pointer;font:inherit}
.side-sec.side-toggle{color:var(--mut)}
.side-toggle:hover{color:var(--ink)}
.side-more{margin:2px 0 6px 10px;border-left:2px solid rgba(255,255,255,.18);padding-left:4px}
.side-more>summary{cursor:pointer;list-style:none;padding:8px 10px;font-size:12.5px;font-weight:800;opacity:.85;border-radius:8px}
.side-more>summary::-webkit-details-marker{display:none}
.side-more>summary:hover{opacity:1;background:rgba(255,255,255,.06)}
.side-more[open]>summary{opacity:1}
.side-group .side-items{display:none}
.side-group.open .side-items{display:block}
.side-recent{background:rgba(240,124,31,.07);border:1px solid rgba(240,124,31,.25);border-radius:12px;margin:0 0 8px;padding-bottom:4px}
.side-recent .side-sec{color:var(--orange)!important}
.side-recent a{padding:8px 12px;font-size:13.5px}
.nav-caret{margin-left:auto;width:14px;height:14px;transition:transform .15s;opacity:.7}
.side-group.open .nav-caret{transform:rotate(90deg)}
.side-group:first-child .side-toggle{padding-top:6px}
.side-site{margin-top:8px;border-top:1px solid var(--line);padding-top:12px}

/* Phase 3: top-bar global search. Flex 1 so it takes the middle of the
   top bar; suggest dropdown is absolutely positioned below the input.
   On narrow viewports the form wraps under the brand+menu row so the
   input keeps a usable width instead of shrinking to a stub. */
.tb-search{flex:1;max-width:520px;position:relative;display:flex;align-items:center;gap:8px;padding:0 12px;background:rgba(255,255,255,.10);border-radius:22px;height:36px}
.tb-search:focus-within{background:rgba(255,255,255,.18);box-shadow:0 0 0 2px rgba(240,124,31,.35)}
.tb-search .tb-ic{color:#cdd6e6;flex:0 0 auto}
.tb-search input{flex:1;background:transparent;border:0;color:#fff;font-size:13.5px;height:100%;outline:none;padding:0}
.tb-search input::placeholder{color:rgba(255,255,255,.55)}
.tb-sug{position:absolute;top:calc(100% + 6px);left:0;right:0;background:var(--card);color:var(--ink);border:1px solid var(--line);border-radius:12px;box-shadow:0 8px 30px rgba(0,0,0,.15);max-height:60vh;overflow:auto;z-index:40;padding:6px}
.tb-sug .tbs-sec{padding:6px 10px 4px;font-size:10px;font-weight:800;letter-spacing:1px;color:var(--mut);text-transform:uppercase}
.tb-sug a{display:flex;gap:10px;align-items:center;padding:8px 10px;border-radius:8px;color:var(--ink);font-size:13px}
.tb-sug a:hover,.tb-sug a.act{background:var(--hover)}
.tb-sug .tbs-icon{width:22px;text-align:center;color:var(--blue);font-weight:800;flex-shrink:0}
.tb-sug .tbs-meta{color:var(--mut);font-size:11px;margin-left:auto;flex-shrink:0}
.tb-sug .tbs-empty{padding:14px 12px;color:var(--mut);font-size:13px;text-align:center}
.row-highlight{background:#fff4d1 !important;animation:rowpulse 1.6s ease 2}
@keyframes rowpulse{0%,100%{background:#fff4d1}50%{background:#ffe28a}}
/* Dark mode: the cream highlight + near-white --ink would be invisible, so
   give highlighted rows a legible dark palette (static — the pale pulse is
   suppressed since its cream keyframes lose to this !important background). */
:root[data-theme="dark"] .row-highlight{background:#3a2f12 !important;color:#ffe9a8;animation:none}
:root[data-theme="dark"] .row-highlight td,:root[data-theme="dark"] .row-highlight th{color:#ffe9a8}
.wrap{margin-left:210px;padding:22px 26px;max-width:1150px}
@media(min-width:1440px){.wrap:has(table){max-width:1560px}}
.wrap h1{margin:2px 0 18px;font-size:22px}
.scrim{display:none}
.cards{display:grid;grid-template-columns:repeat(auto-fit,minmax(180px,1fr));gap:14px;margin-bottom:22px}
.card{background:var(--card);border:1px solid var(--line);border-radius:14px;padding:16px 18px}
.card .k{font-size:12px;color:var(--mut);text-transform:uppercase;letter-spacing:.4px}
.card .v{font-size:26px;font-weight:800;margin-top:6px}
.card .v small{font-size:13px;color:var(--mut);font-weight:600}
/* House-style hero stat cards (shared since 3 Sep 2026 so new pages such as
   customer-view.php get them without copying index.php's block). Pages that
   still carry their own copy override with identical rules — harmless. */
.dash-hero{display:grid;grid-template-columns:repeat(auto-fit,minmax(200px,1fr));gap:16px;margin-bottom:24px}
.hcard{border-radius:16px;padding:20px 22px;color:#fff;position:relative;overflow:hidden}
.hcard::after{content:'';position:absolute;right:-18px;top:-18px;width:80px;height:80px;border-radius:50%;background:rgba(255,255,255,.1)}
.hcard .hicon{font-size:28px;margin-bottom:8px;display:block;filter:drop-shadow(0 2px 4px rgba(0,0,0,.15))}
.hcard .hk{font-size:12px;text-transform:uppercase;letter-spacing:.5px;opacity:.85}
.hcard .hv{font-size:30px;font-weight:800;margin:4px 0 2px;line-height:1.1}
.hcard .hsub{font-size:12px;opacity:.75}
.hcard .hlink{display:inline-block;margin-top:8px;font-size:12px;font-weight:700;color:#fff;background:rgba(255,255,255,.2);padding:4px 12px;border-radius:20px;text-decoration:none}
.hc-blue{background:linear-gradient(135deg,#2E5FA8,#1a3d6e)}
.hc-green{background:linear-gradient(135deg,#0a8b4b,#065a30)}
.hc-orange{background:linear-gradient(135deg,#e67e22,#d35400)}
.hc-red{background:linear-gradient(135deg,#c0392b,#8e2320)}
.hc-navy{background:linear-gradient(135deg,#12264E,#0b1a36)}
.hc-teal{background:linear-gradient(135deg,#00897b,#00695c)}
@media(max-width:900px){.dash-hero{grid-template-columns:repeat(auto-fit,minmax(150px,1fr))}}
.panel{background:var(--card);border:1px solid var(--line);border-radius:14px;overflow:hidden;margin-bottom:22px}
.panel h2{margin:0;padding:14px 18px;font-size:15px;border-bottom:1px solid var(--line);background:var(--head)}
table{width:100%;border-collapse:collapse;font-size:14px}
th,td{padding:11px 14px;text-align:left;border-bottom:1px solid var(--line);vertical-align:middle}
th{font-size:12px;color:var(--mut);text-transform:uppercase;letter-spacing:.3px;background:var(--head)}
tr:last-child td{border-bottom:0}
.pill{display:inline-block;padding:3px 10px;border-radius:999px;font-size:12px;font-weight:700}
.btn{display:inline-block;padding:8px 14px;border-radius:9px;border:1px solid transparent;font-weight:700;font-size:13px;
     cursor:pointer;background:var(--blue);color:#fff}
.btn.ok{background:#0a6b3b}.btn.bad,.btn.danger{background:#b02a2a}.btn.ghost{background:var(--card);border-color:var(--line);color:var(--ink)}
.btn.ghost.danger{background:var(--card);border-color:#e3b4b4;color:#8a1f1f}
.btn:hover{filter:brightness(1.06)}
.row-actions{display:flex;gap:8px;flex-wrap:wrap}
.muted{color:var(--mut)}
.flash{padding:12px 16px;border-radius:10px;margin-bottom:16px;font-weight:600}
.flash.ok{background:#d7f4e3;color:#0a6b3b}.flash.bad{background:#f7dcdc;color:#8a1f1f}
.toolbar{display:flex;gap:10px;flex-wrap:wrap;margin-bottom:16px;align-items:center}
.toolbar input,.toolbar select{padding:9px 12px;border:1px solid var(--line);border-radius:9px;font-size:14px;background:var(--card);color:var(--ink)}
.mono{font-family:ui-monospace,Menlo,Consolas,monospace;font-size:13px}
/* --- Mobile-first hardening (simplify pass) ---------------------------
   Nothing should push the whole admin page into horizontal scroll on a
   phone; wide tables scroll inside their own box instead. */
/* html only: body{overflow-x:hidden} makes BODY its own scroll container and
   Android then routes vertical swipes to it — the exact "touch did nothing"
   trap removed from the customer site on 2 Sep 2026 (app.css). */
html{overflow-x:hidden}@supports(overflow:clip){html{overflow-x:clip}}
img,pre{max-width:100%}
/* Shared wrapper: <div class="tbl-scroll"><table>…</table></div>. A few
   pages already use this exact class inline — keep the name identical. */
.tbl-scroll{overflow-x:auto;-webkit-overflow-scrolling:touch;max-width:100%}
/* Touch targets: on coarse pointers every primary control is >=44px, matching
   the customer site. Admin previously had no such rule. */
@media(pointer:coarse){
  .btn{min-height:44px;display:inline-flex;align-items:center;justify-content:center}
  .toolbar input,.toolbar select,.side a{min-height:44px}
  /* Filter bars that never adopted .toolbar (wallet statement, chalani
     tools, accounting day-book) still deserve tappable controls. */
  .mf-tools input,.mf-tools select,.acc-tools input,.acc-tools select,
  form input[type=date],form select{min-height:44px}
  .theme-tog,.tb .menu{min-width:44px;min-height:44px;justify-content:center;align-items:center}
}
@media(max-width:820px){
  .side{transform:translateX(-100%);transition:transform .2s;z-index:40}
  /* Phones (3 Sep 2026): 16px controls stop iOS Safari zooming on focus;
     tighter gutters give a 390px screen its width back; top-bar links get
     a finger-sized hit area.

     !important added 2026-09-06: without it an inline font-size on the
     field won this rule, so a handful of controls (booking-view note ×2,
     customers reason, trips/trip-dashboard driver+bus selects) still
     zoomed on an iPhone. Scoped to <=820px and to form fields only, so it
     changes nothing on desktop and cannot touch layout — it only lifts a
     sub-16px field up to 16px on a phone. One rule fixes the whole class,
     including any inline font-size added in future, without editing the
     money-page markup. */
  .wrap{padding:14px 12px}
  input:not([type=checkbox]):not([type=radio]):not([type=file]):not([type=range]),select,textarea{font-size:16px !important}
  .tb .who a{display:inline-block;padding:10px 4px}
  body.nav-open .side{transform:none}
  body.nav-open .scrim{display:block;position:fixed;inset:56px 0 0;background:rgba(0,0,0,.35);z-index:35}
  .wrap{margin-left:0}
  .tb .menu{display:block}
  .tb .who{font-size:11px}
  /* Most admin list tables live inside a .panel; on a phone let the panel
     scroll its wide table horizontally instead of clipping it (overflow:hidden)
     or forcing the whole page to scroll. Vertical stays clipped for the
     rounded corners. Covers the pages that lack an explicit .tbl-scroll. */
  .panel{overflow-x:auto}
  /* Phase 3 mobile: the search bar shrinks to a magnifier button — tapping
     it expands into a full-width overlay dropdown so the top bar keeps its
     brand + who strip readable. The input inside stays operable via keyboard;
     autosuggest still opens below. */
  .tb-search{max-width:180px;order:99;flex-basis:100%;margin-top:8px;height:34px}
  .tb{flex-wrap:wrap;height:auto;padding-top:8px;padding-bottom:8px;gap:8px}
  /* Table-to-card pattern: on narrow screens, tables with .card-table class
     turn each row into a stacked card with <th> labels from data-label. */
  table.card-table thead{display:none}
  table.card-table tbody tr{display:block;border:1px solid var(--line);border-radius:10px;padding:12px;margin-bottom:10px;background:var(--card)}
  table.card-table tbody td{display:flex;justify-content:space-between;align-items:center;padding:4px 0;border:none;font-size:14px}
  table.card-table tbody td::before{content:attr(data-label);font-weight:700;font-size:12px;color:var(--mut);margin-right:12px;text-transform:uppercase;letter-spacing:.3px;white-space:nowrap}
  /* Advanced sections hidden by default on mobile */
  details.advanced-section{margin-top:12px}
  details.advanced-section>summary{font-size:13px;font-weight:600;cursor:pointer;color:var(--blue);padding:8px 0;list-style:none}
  details.advanced-section>summary::before{content:'▶ ';font-size:11px}
  details.advanced-section[open]>summary::before{content:'▼ '}
  /* 14 Nov 2026 (staff 360px audit): a card-table is stacked cards, so a
     table min-width never belongs on it. `table.dt` (760px), `table.pm`
     (860px) and a few page tables kept theirs, which left every card 2-3
     screens wide inside its scroll box and put the right-aligned VALUE of
     each row off-screen (Reconcile: 234 cells, People: 128). Values may now
     wrap inside the card instead of pushing it wider. Sideways tables
     (.no-card / .sm-table) never get the card-table class, so they keep
     scrolling exactly as before. */
  table.card-table{min-width:0!important}
  /* The cell is a flex row: label left (auto margin), value right. A value
     made of several pieces (name + small note, tag + buttons) used to be
     spread across the row and could not wrap, so one long row set the width
     of every card (Chalani 398px on a 336px panel). Pieces now stay
     together on the right and wrap to a second line when they must. */
  table.card-table tbody td{flex-wrap:wrap;justify-content:flex-end;gap:4px 10px;min-width:0;white-space:normal;text-align:right;overflow-wrap:anywhere}
  table.card-table tbody td::before{flex:0 0 auto;margin-right:auto;text-align:left}
  /* full-width rows with no label (group headers, "nothing here") read left */
  table.card-table tbody td:not([data-label]){justify-content:flex-start;text-align:left}
  table.card-table tbody td:not([data-label])::before{content:none}
  /* Total rows. A <tfoot> kept table layout beside the block cards, so the
     browser gave the cards column one only and the totals the rest: every
     card was squeezed (Accounting 218px of 334, Chalani place list) and the
     table grew past its panel. The total row is now one more card; its
     cells get their labels from admin_cards_js(). */
  table.card-table tfoot tr{display:block;border:1px solid var(--line);border-radius:10px;padding:12px;margin-bottom:10px;background:var(--head)}
  table.card-table tfoot td,table.card-table tfoot th{display:flex;flex-wrap:wrap;justify-content:flex-end;align-items:center;gap:4px 10px;
    padding:4px 0;border:none;font-size:14px;min-width:0;white-space:normal;text-align:right;overflow-wrap:anywhere;background:none}
  table.card-table tfoot td::before,table.card-table tfoot th::before{content:attr(data-label);flex:0 0 auto;margin-right:auto;font-weight:700;font-size:12px;color:var(--mut);text-transform:uppercase;letter-spacing:.3px;white-space:nowrap;text-align:left}
  table.card-table tfoot td:not([data-label]),table.card-table tfoot th:not([data-label]){justify-content:flex-start;text-align:left}
  table.card-table tfoot td:not([data-label])::before,table.card-table tfoot th:not([data-label])::before{content:none}
  table.card-table tfoot td:empty,table.card-table tfoot th:empty{display:none}
  /* 14 Nov 2026 (staff 360px audit): a <select> is as wide as its longest
     option ("13:00 · Surat → Rupaidiha · Bus 2 (extra)" = 399px), and a label
     or flex row around it grew with it - Seat Map ran 68px off the screen and
     the Chalani bus picker sat outside it. Outside tables a field may never
     be wider than its box; inside a phone card likewise. Sideways tables
     (.no-card / .sm-table) are left alone so their columns keep their width. */
  select:not(table select),input:not(table input),textarea:not(table textarea),label:not(table label){max-width:100%}
  /* :where() = lowest specificity: a page that caps its own field (People's
     desk select, max-width:190px) keeps that cap */
  :where(table.card-table) select,:where(table.card-table) input,:where(table.card-table) textarea{max-width:100%}
}
/* ── Phones <=560px (14 Nov 2026, staff 360px audit) ─────────────────────
   Top bar. Wrapped into four rows it stood 234px tall and stayed stuck to
   the top: 37% of a 360x640 screen on every staff page, and a field focused
   from below landed underneath it. Now a grid - brand row and who row
   scroll away with the page (negative sticky top = their fixed height),
   only the last row (menu + search, 52px) stays. Pure CSS, same markup,
   same links. 14 Nov 2026 (later): widened from 560px to 820px, the width up
   to which the side menu is already a drawer with a menu button - on a 768px
   tablet the old bar wrapped to 113px and stayed stuck; now 52px stays.
   Nothing above 820px (the desktop bar) changes. */
@media(max-width:820px){
  .tb{display:grid;grid-template-columns:44px minmax(0,1fr);grid-template-rows:30px 44px 44px;
      grid-template-areas:"brand brand" "who who" "menu search";gap:4px 8px;padding:6px 12px 8px;height:auto;top:-88px}
  .tb .menu{grid-area:menu;display:flex;align-items:center;justify-content:center;width:44px;height:44px;padding:0}
  .tb .brand{grid-area:brand;display:block;min-width:0;line-height:30px;font-size:15px;white-space:nowrap;overflow:hidden;text-overflow:ellipsis}
  .tb .brand-logo{vertical-align:middle;margin-right:4px}
  .tb .who{grid-area:who;margin-left:0;min-width:0;display:flex;align-items:center;gap:4px;font-size:12px;white-space:nowrap;overflow-x:auto;scrollbar-width:none}
  .tb .who::-webkit-scrollbar{display:none}
  .tb .who a{display:inline-flex;align-items:center;min-height:40px;padding:0 5px}
  /* a long name scrolls the strip sideways; Sign out (the last link) stays in view */
  .tb .who a:last-child{position:sticky;right:0;background:var(--navy);padding-left:8px;box-shadow:-8px 0 8px var(--navy)}
  .tb-search{grid-area:search;align-self:center;max-width:none;margin-top:0;height:40px;flex-basis:auto;order:0}
  /* roles without the search box: who row scrolls away, menu + brand stay */
  .tb:not(:has(.tb-search)){grid-template-rows:44px 44px;grid-template-areas:"who who" "menu brand";top:-54px}
  .tb:not(:has(.tb-search)) .brand{align-self:center}
  /* the drawer and its scrim start under the 52px strip that stays; while
     the drawer is open the bar is pinned in that collapsed state so the
     menu button that opened it is never covered by it */
  .side{top:52px;height:calc(100vh - 52px)}
  body.nav-open .scrim{inset:52px 0 0}
  body.nav-open .tb{position:fixed;left:0;right:0}
  body.nav-open{padding-top:140px}
  body.nav-open:not(:has(.tb-search)){padding-top:106px}
  /* a focused / jumped-to field stops below the stuck strip, not under it */
  html{scroll-padding-top:60px}
  /* the "new payment" / "new booking" pop-ups are placed for the 56px desktop
     bar (top:66px / 112px, set inline by admin_poll_js) - on a phone that is
     on top of the search row. Here they open below the whole bar. */
  #newPaymentBanner{top:148px!important;right:12px!important;left:12px;max-width:none!important}
  #newBookingsPill{top:222px!important;right:12px!important;left:12px;max-width:none!important}
}
/* 14 Nov 2026: the drawer's group headers and "More" rows were 33px on a
   phone; every other drawer row already keeps 44px. */
@media(max-width:820px) and (pointer:coarse){
  .side-more>summary,.side-toggle{min-height:44px;display:flex;align-items:center}
}
/* 14 Nov 2026 (staff 360px audit), touch phones only. A field with no rule
   of its own was 25px high (Tickets search, Seat Map passenger name) and a
   bare <summary> 22px (Chalani history). :where() keeps these at zero
   specificity, so any page rule that sizes its own control still wins - this
   only lifts what nobody styled. A .pill that is a <button> is an action
   (Tickets "ID Baaki (Verify)" was 20px high with 10px text). */
@media(max-width:820px) and (pointer:coarse){
  :where(input:not([type=checkbox]):not([type=radio]):not([type=file]):not([type=range]):not([type=hidden]),select,textarea){min-height:40px}
  :where(summary){padding-top:12px;padding-bottom:12px}
  .tb-search input{min-height:0}
  details.advanced-section>summary{padding:12px 0}
  button.pill{min-height:40px;padding:8px 14px;font-size:12px!important}
  /* the "new payment / new booking - Refresh" pop-ups: their button was 26px */
  #newPaymentBanner button,#newBookingsPill button{min-height:40px;padding-left:14px!important;padding-right:14px!important}
}
/* 16 Nov 2026 (v2.0): how far a small fixed button (the AI settings bubble,
   admin_ai_bubble_on) sits above the screen bottom. The Home page's phone dock
   (.os-dock, admin/home.php) is 76px tall from the bottom, so there it moves up. */
:root{--admin-fab-bottom:calc(16px + env(safe-area-inset-bottom,0px))}
body:has(.os-dock){--admin-fab-bottom:calc(88px + env(safe-area-inset-bottom,0px))}
/* SmartBook's Pay bar (#smartBook .sb-bar, 66px) is fixed on the bottom edge under 860px */
@media(max-width:859px){body:has(#smartBook){--admin-fab-bottom:calc(88px + env(safe-area-inset-bottom,0px))}}
/* ── Toast animation — auto-fade after 4s ── */
.flash{animation:flashIn .3s ease}
@keyframes flashIn{from{opacity:0;transform:translateY(-10px)}to{opacity:1;transform:none}}
CSS;
}
