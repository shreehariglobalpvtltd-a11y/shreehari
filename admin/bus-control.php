<?php
/**
 * admin/bus-control.php — 🚌 Bus · Seat · Chalani, one place (6 Nov 2026).
 *
 * Owner: "bus fleet ma seat haru dekhinchha, chalani, bus management — tei
 * rakhdine sapai eutai setting vitra; merge garera quick, fast, responsive."
 *
 * For one travel date, every departure on ONE card:
 *   - the bus (number / name — edit in place; tickets redraw by themselves),
 *   - sale ON / OFF for that date, this trip's own fare,
 *   - the seat picture coloured by MONEY: paid green · with the agent amber ·
 *     due red · free white (the same rule as the chalani, OpsHub::payState),
 *     extra seats (EX) as their own row,
 *   - seats sold / free / extra, ₹ paid / with agents / due,
 *   - the chalani (screen, print, PDF, picture) and the public live link.
 * Below: the fleet, the routes (on / off), extra seats per bus, the public
 * chalani link — and the S Hari AI box ("9 Nov ko bhada 2500", "Bus 02 ko
 * number GJ05AB1234", "Rajkot route band"), which shows the change first.
 *
 * The deep pages stay (Trips Board, Calendar, Routine, Seat map, Routes &
 * stops, Extra seats register) — linked at the bottom.
 */
declare(strict_types=1);
require __DIR__ . '/_guard.php';
require_once INCLUDE_PATH . '/advancepay.php';   // app1226: AdvancePay::holderSql()
$admin = admin_boot('schedules.view');
$e = static fn($v): string => Security::e((string) ($v ?? ''));

$canBus   = Auth::isSuperadmin() || Auth::can('routes.edit') || Auth::can('schedules.manage');
$canSale  = Auth::isSuperadmin() || Auth::can('schedules.manage');
$canRoute = Auth::isSuperadmin() || Auth::can('routes.edit');
$canSet   = Auth::canManageSettings();
/* 29 Nov 2026 (fx5 sec-roles): an agent reaches this page from the Buses hub
   (schedules.view), but it printed every passenger of every bus - name, full
   mobile, PNR, seller - and the bus-wide money. For an agent login the beds of
   other sellers now read only "taken" (gender dot kept: the cabin rule needs
   it, as on Seats::adminSeatMap), and the list + money cover their own sales
   only - the same rule as manifest.php / seatmap.php. Security fix, default
   ON; bus_control_agent_scope_on = 0 brings the old full view back. */
$scopeId = Auth::bookingScopeAdminId();
if ($scopeId !== null && !Settings::getBool('bus_control_agent_scope_on', true)) {
    $scopeId = null;
}

$today = todayISO();
$date  = (string) ($_GET['date'] ?? $_POST['date'] ?? $today);
if (!Security::isValidDate($date)) {
    $date = $today;
}
$flash = $_SESSION['bc_flash'] ?? null;
unset($_SESSION['bc_flash']);
/* 7 Nov 2026: one category per tab (departures · fleet · routes · extra seats · share link) */
/* 16 Nov 2026 (P4-6a): + stops · offers · fares - read-only health counts and links, no new write path */
$TABS = ['trips', 'fleet', 'routes', 'stops', 'offers', 'fares', 'extra', 'link'];
/* 29 Nov 2026 (fx6): an agent login gets no "Share link" tab - the public chalani lists every
   seller's passengers and paid/due (OpsHub::publicLinkForViewer, chalani_link_agent_block_on) */
$linkTab = Auth::seesEveryone() || Auth::deskScopeCode() === null && !Settings::getBool('chalani_link_agent_block_on', true);
if (!$linkTab) {
    $TABS = array_values(array_diff($TABS, ['link']));
}
$tab  = (string) ($_GET['tab'] ?? $_POST['tab'] ?? 'trips');
if (!in_array($tab, $TABS, true)) {
    $tab = 'trips';
}
$back = static function (array $f, string $date, string $anchor = ''): never {
    $_SESSION['bc_flash'] = $f;
    $t = in_array($anchor, ['fleet', 'routes', 'extra', 'link'], true) ? $anchor : 'trips';
    Response::redirect('admin/bus-control.php?date=' . rawurlencode($date) . '&tab=' . $t . (str_starts_with($anchor, 'trip') ? '#' . $anchor : ''));
};

/* ---------------------------------------------------------------- POST */
if (Security::isPost()) {
    $act = (string) ($_POST['act'] ?? '');
    if (!Security::verifyCsrf()) {
        $back(['bad', 'Page was open too long — try again.'], $date);
    }
    try {
        switch ($act) {
            case 'bus_save':
                if (!$canBus) { throw new RuntimeException('Bus edit is for the office (routes / schedules manager).'); }
                $bid = (int) ($_POST['bus_id'] ?? 0);
                $num = strtoupper(trim(Security::clean((string) ($_POST['bus_number'] ?? ''), 30)));
                $nam = trim(Security::clean((string) ($_POST['bus_name'] ?? ''), 120));
                if ($num !== '' && preg_match('/^[A-Z0-9][A-Z0-9 \-]{2,29}$/', $num) !== 1) {
                    throw new RuntimeException('Bus number: letters, digits, space or - only (e.g. GJ05AB1234).');
                }
                $old = Database::fetch('SELECT bus_name, bus_number FROM buses WHERE id = :i', ['i' => $bid]);
                if ($old === null) { throw new RuntimeException('That bus no longer exists.'); }
                Fleet::updateBus($bid, $nam !== '' ? $nam : (string) $old['bus_name'], $num !== '' ? $num : (string) $old['bus_number'], (int) $admin['id']);
                $back(['ok', '🚌 ' . ($nam !== '' ? $nam : $old['bus_name']) . ' → ' . ($num !== '' ? $num : $old['bus_number']) . ' · tickets of coming trips redrawn'], $date, 'fleet');

            /* 12 Nov 2026 (owner: "bus add garne, fleet, chalani, seat — sabai ekai thau ma") */
            case 'bus_add':
                if (!$canBus) { throw new RuntimeException('Adding a bus is for the office (routes / schedules manager).'); }
                $nam = trim(Security::clean((string) ($_POST['bus_name'] ?? ''), 120));
                $num = strtoupper(trim(Security::clean((string) ($_POST['bus_number'] ?? ''), 30)));
                if ($nam === '' && $num === '') { throw new RuntimeException('बसको नम्बर लेख्नुहोस् · Type the bus number.'); }
                if ($nam === '') {   // 12 Nov 2026: the number alone is enough — the name follows the fleet ("Bus 04")
                    $nam = 'Bus ' . str_pad((string) ((int) Database::scalar('SELECT COUNT(*) FROM buses', [], 0) + 1), 2, '0', STR_PAD_LEFT);
                }
                if ($num !== '' && preg_match('/^[A-Z0-9][A-Z0-9 \-]{2,29}$/', $num) !== 1) {
                    throw new RuntimeException('Bus number: letters, digits, space or - only (e.g. GJ05AB1234).');
                }
                $typ = (string) ($_POST['coach_type'] ?? 'sleeper') === 'seater' ? 'seater' : 'sleeper';
                Fleet::createBus($nam, $num !== '' ? $num : 'XXXX-' . strtoupper(substr(bin2hex(random_bytes(2)), 0, 4)), $typ, (int) ($_POST['total_seats'] ?? 40), '', (int) $admin['id']);
                $back(['ok', '🚌 ' . $nam . ($num !== '' ? ' (' . $num . ')' : '') . ' थपियो र चालु भयो · added and switched on'], $date, 'fleet');

            case 'bus_active':
                if (!$canBus) { throw new RuntimeException('Bus on / off is for the office (routes / schedules manager).'); }
                $bid = (int) ($_POST['bus_id'] ?? 0);
                $on  = (string) ($_POST['on'] ?? '') === '1';
                Fleet::setActive($bid, $on, (int) $admin['id']);
                $back(['ok', $on ? 'Bus on · चालु' : 'Bus off · बन्द (old tickets stay)'], $date, 'fleet');

            case 'trip_sale':
                if (!$canSale) { throw new RuntimeException('Only a schedules manager may switch a date on / off.'); }
                $sid = (int) ($_POST['schedule_id'] ?? 0);
                $on  = (string) ($_POST['on'] ?? '') === '1';
                $s   = Database::fetch('SELECT s.id, s.status, s.is_blocked, s.travel_date, r.route_code, r.from_city, r.to_city FROM schedules s JOIN routes r ON r.id = s.route_id WHERE s.id = :i', ['i' => $sid]);
                if ($s === null) { throw new RuntimeException('Trip not found.'); }
                if ((string) $s['status'] === 'cancelled') { throw new RuntimeException('This trip is cancelled — open Trips Board to bring it back.'); }
                Database::update('schedules', ['is_blocked' => $on ? 0 : 1], 'id = :i', ['i' => $sid]);
                Logger::audit('schedule.sale_toggle', 'schedule', (string) $sid, ['is_blocked' => (int) $s['is_blocked']], ['is_blocked' => $on ? 0 : 1],
                    $s['route_code'] . ' ' . $s['travel_date'] . ' via Bus Control');
                $back(['ok', ($on ? '🟢 Sale ON · बिक्री खुला: ' : '⛔ Sale OFF · बिक्री बन्द: ') . $s['from_city'] . ' → ' . $s['to_city'] . ' · ' . formatDate((string) $s['travel_date'], 'j M')], $date, 'trip' . $sid);

            case 'trip_fare':
                if (!$canBus) { throw new RuntimeException('Fare edit is for the office.'); }
                $sid = (int) ($_POST['schedule_id'] ?? 0);
                $raw = trim((string) ($_POST['fare'] ?? ''));
                $fare = $raw === '' ? null : (float) preg_replace('/[^0-9.]/', '', $raw);
                if ($fare !== null && ($fare < 100 || $fare > 20000)) { throw new RuntimeException('Fare must be ₹100 – ₹20,000 (blank = normal fare).'); }
                $s = Database::fetch('SELECT id, fare_override, travel_date FROM schedules WHERE id = :i', ['i' => $sid]);
                if ($s === null) { throw new RuntimeException('Trip not found.'); }
                Database::update('schedules', ['fare_override' => $fare], 'id = :i', ['i' => $sid]);
                Logger::audit('schedule.fare_override', 'schedule', (string) $sid, ['fare_override' => $s['fare_override']], ['fare_override' => $fare], 'via Bus Control');
                $back(['ok', $fare === null ? '💰 This trip uses the normal pickup fares again.' : '💰 This trip: ' . inr($fare) . ' per seat (only this date).'], $date, 'trip' . $sid);

            case 'trip_bus':
                if (!$canSale) { throw new RuntimeException('Only a schedules manager may change the bus of a date.'); }
                $sid = (int) ($_POST['schedule_id'] ?? 0);
                $bid = (int) ($_POST['bus_id'] ?? 0);
                $s   = Database::fetch('SELECT id, bus_id FROM schedules WHERE id = :i', ['i' => $sid]);
                $bus = Database::fetch('SELECT id, bus_number, bus_name FROM buses WHERE id = :i AND is_active = 1', ['i' => $bid]);
                if ($s === null || $bus === null) { throw new RuntimeException('Choose an active bus.'); }
                /* 25 Nov 2026 (op5): this path wrote bus_id with no capacity /
                   coach guard, no total_seats sync and told nobody. BusSwap
                   guards, re-mints the tickets and tells the passengers. */
                require_once INCLUDE_PATH . '/busswap.php';
                if (BusSwap::on() && (int) ($s['bus_id'] ?? 0) !== $bid) {   // same bus = the old harmless no-op below
                    $sw = BusSwap::swap($sid, $bid, (int) $admin['id'], 'Bus Control', ['via' => 'bus_control']);
                    $back(['ok', '🚌 ' . $sw['message']], $date, 'trip' . $sid);
                }
                Database::update('schedules', ['bus_id' => $bid], 'id = :i', ['i' => $sid]);
                Logger::audit('schedule.bus', 'schedule', (string) $sid, ['bus_id' => $s['bus_id']], ['bus_id' => $bid], 'via Bus Control');
                $back(['ok', '🚌 This date now runs ' . $bus['bus_name'] . ' (' . $bus['bus_number'] . ').'], $date, 'trip' . $sid);

            case 'route_toggle':
                if (!$canRoute) { throw new RuntimeException('Route on / off needs routes.edit.'); }
                $rid = (int) ($_POST['route_id'] ?? 0);
                $r   = Database::fetch('SELECT id, route_code, from_city, to_city, is_active FROM routes WHERE id = :i', ['i' => $rid]);
                if ($r === null) { throw new RuntimeException('Route not found.'); }
                $to = (int) $r['is_active'] === 1 ? 0 : 1;
                Database::update('routes', ['is_active' => $to], 'id = :i', ['i' => $rid]);
                Logger::audit('routes.toggled', 'routes', (string) $rid, ['is_active' => (int) $r['is_active']], ['is_active' => $to],
                    $r['route_code'] . ' ' . $r['from_city'] . ' → ' . $r['to_city'] . ' via Bus Control');
                $back(['ok', $r['from_city'] . ' → ' . $r['to_city'] . ($to === 1 ? ' 🟢 ON — bookable' : ' ⛔ OFF — hidden from sale; old bookings untouched')], $date, 'routes');

            case 'extra_set':
                if (!Auth::isSuperadmin()) { throw new RuntimeException('Only the super-admin changes extra seats.'); }
                $n = max(0, min(40, (int) ($_POST['n'] ?? 0)));
                $old = Seats::extraSeatCount();
                Settings::set('extra_seats_per_bus', (string) $n, 'int', 'booking');
                Logger::audit('settings.extra_seats', 'settings', 'extra_seats_per_bus', ['n' => $old], ['n' => $n], 'via Bus Control');
                $back(['ok', $n > 0 ? '💺 Every bus: ' . $n . ' extra seats (EX1–EX' . $n . ') — sold like normal seats, in chalani & accounts.' : '💺 Extra seats OFF (sold ones stay).'], $date, 'extra');

            case 'link_toggle':
                if (!$canSet) { throw new RuntimeException('Settings managers only.'); }
                $on = !OpsHub::publicOn();
                Settings::set('chalani_public_on', $on, 'bool', 'chalani');
                Logger::audit('chalani.public_toggle', 'settings', 'chalani_public_on', null, ['on' => $on], 'via Bus Control');
                $back(['ok', $on ? '🔗 Public chalani link ON' : '🔒 Public chalani link OFF — the old link shows nothing now'], $date, 'link');

            case 'link_new':
                if (!$canSet) { throw new RuntimeException('Settings managers only.'); }
                OpsHub::rotatePublicKey((int) $admin['id']);
                $back(['ok', '🔑 New public link made — the old link stops working. Share the new one.'], $date, 'link');

            /* fp1 (1 Dec 2026): the ground-staff (crew) link - full phone numbers, its own switch and key */
            case 'crew_toggle':
                if (!$canSet || Auth::bookingScopeAdminId() !== null) { throw new RuntimeException('Settings managers only.'); }
                $on = !OpsHub::crewOn();
                Settings::set('chalani_crew_on', $on, 'bool', 'chalani');
                Logger::audit('chalani.crew_toggle', 'settings', 'chalani_crew_on', null, ['on' => $on], 'via Bus Control');
                $back(['ok', $on ? '🔗 Ground staff link ON' : '🔒 Ground staff link OFF — the old link shows nothing now'], $date, 'link');

            case 'crew_new':
                if (!$canSet || Auth::bookingScopeAdminId() !== null) { throw new RuntimeException('Settings managers only.'); }
                OpsHub::rotateCrewKey((int) $admin['id']);
                $back(['ok', '🔑 New ground staff link made — the old link stops working. Share the new one.'], $date, 'link');

            default:
                throw new RuntimeException('Unknown action.');
        }
    } catch (Throwable $ex) {
        $back(['bad', $ex->getMessage()], $date);
    }
}

/* ---------------------------------------------------------------- DATA */
$deps = Database::fetchAll(
    "SELECT s.id AS sid, s.travel_date, s.status, s.is_blocked, s.slot, s.fare_override, s.seats_booked, s.total_seats,
            s.bus_id AS sched_bus,
            r.id AS route_id, r.route_code, r.from_city, r.to_city,
            COALESCE(s.dep_time_override, r.dep_time) AS dep_time,
            COALESCE(s.coach_type_override, r.coach_type) AS coach_type,
            bu.id AS bus_id, bu.bus_number, bu.bus_name, bu.total_seats AS bus_seats,
            d.full_name AS driver_name, d.phone AS driver_phone
       FROM schedules s
       JOIN routes r      ON r.id = s.route_id
       LEFT JOIN buses bu ON bu.id = COALESCE(s.bus_id, r.bus_id)
       LEFT JOIN drivers d ON d.id = s.driver_id
      WHERE s.travel_date = :d AND r.is_active = 1
      ORDER BY s.is_blocked ASC, COALESCE(s.dep_time_override, r.dep_time) ASC, s.slot ASC, r.id ASC",
    ['d' => $date]
);
$sids = array_map(static fn(array $d): int => (int) $d['sid'], $deps);

$seatRows = [];
if ($sids !== []) {
    $seatRows = Database::fetchAll(
        "SELECT bs.schedule_id, bs.seat_no, b.id AS booking_id, b.pnr, b.booking_mode, b.total_amount, b.status,
                b.contact_phone, b.contact_country_code,
                bp.full_name, bp.gender,
                p.status AS pay_status, p.method AS pay_method, " . AdvancePay::holderSql('p') . " AS cod_holder,
                a.role AS agent_role, a.full_name AS agent_name, b.sold_by_admin_id,
                (SELECT COUNT(*) FROM booking_seats x WHERE x.booking_id = b.id AND x.released_at IS NULL) AS seats_in_booking
           FROM booking_seats bs
           JOIN bookings b ON b.id = bs.booking_id
           LEFT JOIN booking_passengers bp ON bp.booking_id = bs.booking_id AND bp.seat_no = bs.seat_no
           LEFT JOIN payments p ON p.id = (SELECT MAX(p2.id) FROM payments p2 WHERE p2.booking_id = b.id)
           LEFT JOIN admins a ON a.id = b.sold_by_admin_id
          WHERE bs.schedule_id IN (" . implode(',', $sids) . ") AND bs.released_at IS NULL
            AND b.status IN ('confirmed','pending','completed')"
    );
}
$ticks = OpsHub::collections(array_map(static fn(array $r): int => (int) $r['booking_id'], $seatRows));

/* ops1 (owner 30 Nov): "यात्रुलाई सूचना · Tell passengers" on the departures running today (and last
   night's, still on the road): kind chips, minutes, a short text -> JourneyNotify::announce through
   admin/api/trip-announce.php (CSRF). The office on every trip; an agent / a counter only on trips
   carrying a ticket they / their desk sold (JourneyNotify::staffMayAnnounceOn). */
$annOk   = [];
$annHist = [];
$annBy   = '';
if ($date <= $today && $sids !== []) {
    try {
        require_once INCLUDE_PATH . '/journeynotify.php';
        /* ops1 review: the departures still on the road - today and up to ANN_STAFF_DAYS back (r2 leaves 13:00 and
           reaches 00:39 two days later, so "yesterday" alone lost it after midnight), never cancelled / arrived:
           the same days JourneyNotify::announce() lets the office and the counters use */
        if ($date >= addDaysISO($today, -JourneyNotify::ANN_STAFF_DAYS) && JourneyNotify::announceOn() && JourneyNotify::annAvailable()) {
            $annOpen = [];
            foreach ($deps as $annD) {
                if (!in_array((string) $annD['status'], ['cancelled', 'arrived'], true)) {
                    $annOpen[] = (int) $annD['sid'];
                }
            }
            $annOk = JourneyNotify::staffMayAnnounceOn($admin, $annOpen);
            foreach (array_keys($annOk) as $annSid) {
                $annHist[$annSid] = JourneyNotify::annHistory((int) $annSid, 8);
            }
            $annBy = JourneyNotify::staffScope($admin)['kind'] === 'office' ? 'कार्यालय' : 'कार्यालय (काउन्टर)';
        }
    } catch (Throwable $ex) {
        $annOk = [];
    }
}

/* per departure: bed => state, money totals */
$bySid = [];
foreach ($seatRows as $r) {
    $sid   = (int) $r['schedule_id'];
    $state = OpsHub::payState($r, $ticks[(int) $r['booking_id']] ?? null);
    $share = round((float) $r['total_amount'] / max(1, (int) $r['seats_in_booking']), 2);
    $dep   = null;
    foreach ($deps as $d) { if ((int) $d['sid'] === $sid) { $dep = $d; break; } }
    $coach = (string) ($dep['coach_type'] ?? 'sleeper');
    try {
        $beds = Seats::physicalSeats((string) $r['seat_no'], (string) (($r['booking_mode'] ?? '') ?: 'sharing'), $coach);
    } catch (Throwable $ex) {
        $beds = [strtoupper((string) $r['seat_no'])];
    }
    $woman  = in_array(strtolower((string) $r['gender']), ['female', 'f'], true);
    $hidden = ($scopeId !== null && (int) ($r['sold_by_admin_id'] ?? 0) !== $scopeId) || (Auth::deskScopeCode() !== null && !CounterDesk::bookingVisible(null, (string) $r['pnr']));   // fx5: another seller's bed - occupancy only
    foreach ($beds as $bed) {
        $bySid[$sid]['beds'][$bed] = $hidden
            ? ['state' => 'taken', 'name' => '', 'pnr' => '', 'agent' => '', 'phone' => '', 'cc' => '', 'woman' => $woman]
            : ['state' => $state, 'name' => (string) $r['full_name'], 'pnr' => (string) $r['pnr'],
               'agent' => (string) ($r['agent_name'] ?? ''), 'phone' => (string) ($r['contact_phone'] ?? ''), 'cc' => (string) ($r['contact_country_code'] ?? ''), 'woman' => $woman];
    }
    if (!$hidden) {
        $bySid[$sid]['money'][$state] = ($bySid[$sid]['money'][$state] ?? 0) + $share;
    }
    /* 16 Nov 2026 (owner: "chalani ma seat ma sabai ma thik hos"): count BERTHS -
       a private double cabin is one seat row on two berths, so +1 said one more free */
    $bySid[$sid]['seats'] = ($bySid[$sid]['seats'] ?? 0) + (Seats::isExtraSeat((string) $r['seat_no']) ? 1 : max(1, count($beds)));
    if (Seats::isExtraSeat((string) $r['seat_no'])) {
        $bySid[$sid]['extra'] = ($bySid[$sid]['extra'] ?? 0) + 1;
    }
}

$buses  = Database::fetchAll('SELECT id, bus_number, bus_name, total_seats, seat_model, is_active FROM buses ORDER BY is_active DESC, id');
$routes = Database::fetchAll('SELECT id, route_code, from_city, to_city, is_active, bus_id, dep_time FROM routes ORDER BY is_active DESC, sort_order, id');
$extraN = Seats::extraSeatCount();

/* 16 Nov 2026 (P4-6a, owner's "sapai eutai setting vitra"): the stops of the
   routes on sale, with the gaps that hurt on the road - a pickup with no map
   point, a pickup with no time - and how many have their own fare. Read only;
   editing stays on Routes & stops / Offers / Settings. */
$stopHealth = [];
try {
    $stopHealth = Database::fetchAll(
        "SELECT r.id, r.route_code, r.from_city, r.to_city, r.base_fare,
                SUM(s.stop_type = 'boarding') AS pickups,
                SUM(s.stop_type = 'drop') AS drops,
                SUM(s.latitude IS NULL OR s.longitude IS NULL OR (s.latitude = 0 AND s.longitude = 0)) AS no_gps,
                SUM(s.stop_type = 'boarding' AND s.stop_time IS NULL) AS no_time,
                SUM(s.stop_type = 'boarding' AND s.fare IS NOT NULL AND s.fare > 0) AS own_fare
           FROM routes r
           JOIN route_stops s ON s.route_id = r.id AND s.is_active = 1
          WHERE r.is_active = 1
          GROUP BY r.id, r.route_code, r.from_city, r.to_city, r.base_fare
          ORDER BY r.sort_order, r.id"
    );
} catch (Throwable $ex) {
    $stopHealth = [];
}
$stopSum = ['all' => 0, 'no_gps' => 0, 'no_time' => 0];
foreach ($stopHealth as $sh) {
    $stopSum['all']     += (int) $sh['pickups'] + (int) $sh['drops'];
    $stopSum['no_gps']  += (int) $sh['no_gps'];
    $stopSum['no_time'] += (int) $sh['no_time'];
}
$runOffers = [];
try {
    $runOffers = Database::fetchAll(
        'SELECT code, title, discount_type, discount_value, max_discount, auto_apply, valid_until, usage_limit, used_count, route_id
           FROM coupons
          WHERE is_active = 1 AND (valid_from IS NULL OR valid_from <= :d1) AND (valid_until IS NULL OR valid_until >= :d2)
          ORDER BY auto_apply DESC, id DESC LIMIT 30',
        ['d1' => $today, 'd2' => $today]
    );
} catch (Throwable $ex) {
    $runOffers = [];
}
$discSwitches = [
    'group_discount_on'        => 'Group discount · समूह छुट',
    'loyalty_tier_discount_on' => 'Member tier discount · सदस्य छुट',
    'sharing_short_run_on'     => 'Short-run sharing cut · छोटो यात्रा छुट',
];
$fareOverN = 0;
foreach ($deps as $d) {
    if ($d['fare_override'] !== null) { $fareOverN++; }
}

/* ---------------------------------------------------------------- VIEW */
/* 7 Nov 2026 (owner: "professional look deu, cartoon jasto bhayo; category ma design"):
   one category per tab, quiet cards, small text badges, line icons, no emoji. */
$money = ['paid' => 0.0, 'agent' => 0.0, 'due' => 0.0];
$sold = 0; $cap = 0; $exSold = 0; $onSale = 0;
foreach ($deps as $d) {
    $i = $bySid[(int) $d['sid']] ?? [];
    foreach (['paid', 'agent', 'due'] as $k) { $money[$k] += (float) ($i['money'][$k] ?? 0); }
    $ex = (int) ($i['extra'] ?? 0);
    $sold += (int) ($i['seats'] ?? 0) - $ex;
    $exSold += $ex;
    $cap += (int) ($d['total_seats'] ?: ($d['bus_seats'] ?: 72));
    if ((int) $d['is_blocked'] !== 1 && (string) $d['status'] !== 'cancelled') { $onSale++; }
}
$occ = $cap > 0 ? (int) round($sold * 100 / $cap) : 0;

$seatPic = static function (array $dep, array $info) use ($e, $extraN): string {
    $coach  = (string) ($dep['coach_type'] ?? 'sleeper');
    $layout = Seats::layoutFor($coach, 'sharing');
    $beds   = (array) ($info['beds'] ?? []);
    $cell = static function (string $bed) use ($beds, $coach, $e): string {
        $lbl = Seats::displayLabel($bed, $coach, 'sharing');
        $i   = $beds[$bed] ?? null;
        if ($i === null) {
            return '<i class="pc-seat" title="' . $e($lbl) . ' · free">' . $e($lbl) . '</i>';
        }
        if ($i['state'] === 'taken') {   // fx5: another seller's bed (agent view) - no name, PNR or seller
            return '<i class="pc-seat taken' . ($i['woman'] ? ' w' : '') . '" title="' . $e($lbl) . ' · taken">' . $e($lbl) . '</i>';
        }
        return '<i class="pc-seat ' . $e($i['state']) . ($i['woman'] ? ' w' : '') . '" title="' . $e($lbl . ' · ' . $i['name'] . ' · ' . $i['pnr'] . ($i['agent'] !== '' ? ' · ' . $i['agent'] : '')) . '">' . $e($lbl) . '</i>';
    };
    $h = '<div class="pc-seats">';
    foreach ((array) ($layout['decks'] ?? []) as $dk) {
        $h .= '<div class="pc-deck"><h4>' . $e($dk['label']) . '</h4>';
        foreach ((array) $dk['rows'] as $rw) {
            [$g1, $g2] = Seats::rowGroups($rw, $layout);
            $h .= '<div class="pc-srow"><span class="pc-sg">';
            foreach ($g1[0] as $bed) { $h .= $cell((string) $bed); }
            $h .= '</span><span class="pc-sg">';
            foreach ($g2[0] as $bed) { $h .= $cell((string) $bed); }
            $h .= '</span></div>';
        }
        $h .= '</div>';
    }
    $ex = [];
    foreach ($beds as $bed => $i) { if (Seats::isExtraSeat((string) $bed)) { $ex[(string) $bed] = true; } }
    for ($k = 1; $k <= $extraN; $k++) { $ex['EX' . $k] = true; }
    if ($ex !== []) {
        uksort($ex, static fn($a, $b): int => (int) substr((string) $a, 2) <=> (int) substr((string) $b, 2));
        $h .= '<div class="pc-deck"><h4>Extra seats</h4><div class="pc-srow" style="flex-wrap:wrap;max-width:430px;gap:4px">';
        foreach (array_keys($ex) as $bed) { $h .= $cell((string) $bed); }
        $h .= '</div></div>';
    }
    return $h . '</div>';
};
$legend = '<div class="pc-legend"><span><i style="background:#DCFCE7;border-color:#86EFAC"></i>Paid · भुक्तानी</span>'
    . '<span><i style="background:#FEF3C7;border-color:#FCD34D"></i>With agent · एजेन्टसँग</span>'
    . '<span><i style="background:#FEE2E2;border-color:#FCA5A5"></i>Due · बाँकी</span>'
    . ($scopeId !== null ? '<span><i style="background:#E2E8F0;border-color:#94A3B8"></i>Taken · बुक भइसकेको</span>' : '')
    . '<span><i></i>Free · खाली</span><span><i style="background:#DB2777;border-radius:50%;width:7px;height:7px;border:0"></i>Woman</span></div>'
    . ($scopeId !== null ? '<style>.pc-seat.taken{background:#E2E8F0;border-color:#94A3B8;color:#334155}:root[data-theme="dark"] .pc-seat.taken{background:rgba(148,163,184,.25);border-color:rgba(148,163,184,.6);color:#E2E8F0}</style>'
        . '<p class="pc-note">Names, mobiles and money show for your own tickets only · तपाईंले काटेको टिकट मात्र।</p>' : '');

$prevD = date('Y-m-d', strtotime($date . ' -1 day'));
$nextD = date('Y-m-d', strtotime($date . ' +1 day'));
$keep  = ['date' => $date];

admin_header('Bus Control', 'bus-control');
?>
<div class="pc">
<?php if ($flash !== null): ?><div class="flash <?= $flash[0] === 'ok' ? 'ok' : 'bad' ?>"><?= $e(admin_plain((string) $flash[1])) ?></div><?php endif; ?>

<?= pc_head('Bus Control · बस, सिट र चलानी', formatDate($date, 'l, j F Y') . ' — departures, seats, money and fleet in one place',
    '<a class="pc-btn" href="?' . $e(http_build_query(['date' => $prevD, 'tab' => $tab])) . '" aria-label="Previous day">' . pc_icon('left') . '</a>'
  . '<form method="get" class="pc-form"><input type="hidden" name="tab" value="' . $e($tab) . '"><input class="pc-in" type="date" name="date" value="' . $e($date) . '" onchange="this.form.submit()" aria-label="Date"></form>'
  . '<a class="pc-btn" href="?' . $e(http_build_query(['date' => $nextD, 'tab' => $tab])) . '" aria-label="Next day">' . pc_icon('right') . '</a>'
  . ($date !== $today ? '<a class="pc-btn" href="?' . $e(http_build_query(['date' => $today, 'tab' => $tab])) . '">Today</a>' : '')) ?>

<div class="pc-dates" aria-label="Choose a date">
  <?php for ($i = -1; $i <= 10; $i++): $d = date('Y-m-d', strtotime($today . ' ' . ($i >= 0 ? '+' : '') . $i . ' days')); ?>
    <a href="?<?= $e(http_build_query(['date' => $d, 'tab' => $tab])) ?>" class="<?= $d === $date ? 'on' : '' ?>"><small><?= $i === 0 ? 'Today' : ($i === 1 ? 'Tomorrow' : $e(formatDate($d, 'D'))) ?></small><?= $e(formatDate($d, 'j M')) ?></a>
  <?php endfor; ?>
</div>

<div class="pc-kpis">
  <div class="pc-kpi"><small>Departures</small><b><?= count($deps) ?></b><i><?= $onSale ?> on sale</i></div>
  <div class="pc-kpi"><small>Seats sold</small><b><?= $sold ?> / <?= $cap ?></b><i><?= $occ ?>% full<?= $exSold > 0 ? ' · +' . $exSold . ' extra' : '' ?></i></div>
  <div class="pc-kpi ok"><small>Paid</small><b><?= $e(inr($money['paid'])) ?></b><i><?= $scopeId !== null ? 'your tickets only' : 'received by the office' ?></i></div>
  <div class="pc-kpi warn"><small>With agents</small><b><?= $e(inr($money['agent'])) ?></b><i>cash still with agents</i></div>
  <div class="pc-kpi bad"><small>Due</small><b><?= $e(inr($money['due'])) ?></b><i>not paid yet</i></div>
</div>

<?php if ($canSet || $canBus): ?>
<form method="post" action="/admin/easy-settings.php" class="pc-card pc-card-b pc-ai">
  <?= Security::csrfField() ?><input type="hidden" name="act" value="cmd"><input type="hidden" name="back" value="bus-control.php?date=<?= $e($date) ?>">
  <span class="pc-meta"><span><?= pc_icon('spark') ?><b>S Hari AI</b></span></span>
  <input class="pc-in" id="bcCmd" name="cmd" placeholder="e.g. <?= $e(formatDate($nextD, 'j M')) ?> ko bhada 2500 · Bus 02 ko number GJ05AB1234 · Rajkot route band · 10 extra seat" autocomplete="off">
  <button class="pc-btn pri" type="submit">Preview change</button>
</form>
<?php endif; ?>

<?= pc_tabs(array_intersect_key([
    'trips'  => ['Departures', 'calendar', count($deps)],
    'fleet'  => ['Fleet', 'bus', count(array_filter($buses, static fn($b) => (int) $b['is_active'] === 1))],
    'routes' => ['Routes', 'route', count(array_filter($routes, static fn($r) => (int) $r['is_active'] === 1))],
    'stops'  => ['Stops & times', 'pin', $stopSum['all']],
    'offers' => ['Offers', 'wallet', count($runOffers)],
    'fares'  => ['Fares', 'cash', null],
    'extra'  => ['Extra seats', 'seat', $extraN],
    'link'   => ['Share link', 'link', null],
], array_flip($TABS)), $tab, $keep) ?>

<?php if ($tab === 'trips'): ?>
  <?php if ($annOk !== []): /* ops1: the Tell-passengers panel - phone first (360 px), big chips, 48 px buttons */ ?>
  <style>
  .pc-ann{border:1px solid #F59E0B;border-radius:14px;background:rgba(245,158,11,.06)}
  .pc-ann>summary{min-height:48px;display:flex;align-items:center;gap:8px;padding:0 14px;font-weight:800;cursor:pointer}
  .pc-ann-n{min-width:22px;height:22px;border-radius:11px;background:#F59E0B;color:#1F1300;font-size:12px;display:inline-grid;place-items:center;padding:0 6px}
  .pc-ann-f{display:grid;gap:10px;padding:0 12px 12px}
  .pc-ann-k{border:0;margin:0;padding:0;display:grid;grid-template-columns:repeat(auto-fill,minmax(96px,1fr));gap:8px;min-width:0}
  .pc-ann-k legend,.pc-ann-l{font-size:13px;font-weight:800;margin-bottom:6px;display:block}
  .pc-ann-k label{position:relative;display:block}
  .pc-ann-k input{position:absolute;opacity:0;inset:0;margin:0;cursor:pointer}
  .pc-ann-k span{display:grid;justify-items:center;text-align:center;gap:2px;min-height:76px;padding:8px 4px;border:2px solid var(--line,#CBD5E1);border-radius:14px;background:var(--card,#fff);font-weight:800;font-size:14px;line-height:1.2}
  .pc-ann-k span i{font-style:normal;font-size:26px}
  .pc-ann-k small{font-weight:600;font-size:11px;opacity:.75}
  .pc-ann-k input:checked+span{border-color:#F59E0B;background:#FEF3C7;color:#1F1300}
  .pc-ann-k input:focus-visible+span{outline:3px solid #2563EB;outline-offset:2px}
  .pc-ann-m{display:flex;flex-wrap:wrap;gap:8px;align-items:center}
  .pc-ann-m[hidden]{display:none}
  .pc-ann-m .pc-ann-l{width:100%;margin:0}
  .pc-ann-mc{display:contents}
  .pc-ann-mc button{min-width:56px;min-height:48px;border-radius:12px;border:2px solid var(--line,#CBD5E1);background:var(--card,#fff);color:inherit;font:inherit;font-weight:800;cursor:pointer}
  .pc-ann-mc button[aria-pressed="true"]{border-color:#F59E0B;background:#FEF3C7;color:#1F1300}
  .pc-ann-m input{width:110px;min-height:48px}
  .pc-ann-t input{width:100%;min-height:48px;box-sizing:border-box}
  .pc-ann-go{min-height:52px;width:100%;justify-content:center;font-size:16px}
  .pc-ann-res{margin:0;font-weight:800;overflow-wrap:anywhere}.pc-ann-res:empty{display:none}.pc-ann-res.ok{color:#15803D}.pc-ann-res.bad{color:#B91C1C}
  .pc-ann-h{margin:0;padding:0 12px 12px 30px;display:grid;gap:6px;font-size:14px}
  .pc-ann-h li{overflow-wrap:anywhere}.pc-ann-h small{display:block;opacity:.75}
  :root[data-theme="dark"] .pc-ann-k input:checked+span,:root[data-theme="dark"] .pc-ann-mc button[aria-pressed="true"]{background:rgba(245,158,11,.25);color:inherit}
  </style>
  <?php endif; ?>
  <?php if ($deps === []): ?>
    <div class="pc-card pc-empty">No departure on <?= $e(formatDate($date, 'j M Y')) ?>. <a href="/admin/trips.php">Open Trips Board</a></div>
  <?php endif; ?>
  <?php foreach ($deps as $d):
      $sid   = (int) $d['sid'];
      $info  = $bySid[$sid] ?? [];
      $off   = (int) $d['is_blocked'] === 1;
      $cx    = (string) $d['status'] === 'cancelled';
      $ex    = (int) ($info['extra'] ?? 0);
      $seats = (int) ($info['seats'] ?? 0) - $ex;
      $total = (int) ($d['total_seats'] ?: ($d['bus_seats'] ?: 72));
      $plate = Fleet::publicNumber((string) $d['bus_number']);
      $m     = (array) ($info['money'] ?? []);
      $q     = http_build_query(['date' => $date, 'sid' => $sid, 'route' => (int) $d['route_id']]); ?>
    <section class="pc-card" id="trip<?= $sid ?>">
      <div class="pc-card-h">
        <div><h3><?= $e($d['from_city']) ?> → <?= $e($d['to_city']) ?></h3>
          <small>Departs <?= $e(date('g:i A', strtotime((string) $d['dep_time']))) ?><?= (int) $d['slot'] > 1 ? ' · extra bus ' . (int) $d['slot'] : '' ?> · <?= $e($d['route_code']) ?></small></div>
        <?= $cx ? pc_badge('Cancelled', 'mute') : ($off ? pc_badge('Sale off', 'bad') : pc_badge('On sale', 'ok')) ?>
      </div>
      <div class="pc-card-b" style="display:grid;gap:12px">
        <div class="pc-meta">
          <span><?= pc_icon('bus') ?><b><?= $e($d['bus_name'] ?: '—') ?></b> <?= $plate !== '' ? $e($plate) : pc_badge('number not set', 'warn') ?></span>
          <?php if (!empty($d['driver_name'])): ?><span><?= pc_icon('phone') ?><b><?= $e($d['driver_name']) ?></b> <?= $e($d['driver_phone'] ?? '') ?></span><?php endif; ?>
          <span><?= pc_icon('seat') ?>Sold <b><?= $seats ?>/<?= $total ?></b> · free <b><?= max(0, $total - $seats) ?></b><?= $ex > 0 || $extraN > 0 ? ' · extra <b>' . $ex . '</b>' : '' ?></span>
          <?php if ($d['fare_override'] !== null): ?><span><?= pc_icon('cash') ?>This date <b><?= $e(inr((float) $d['fare_override'])) ?></b></span><?php endif; ?>
        </div>
        <div class="pc-bar">
          <?= pc_badge('Paid ' . inr((float) ($m['paid'] ?? 0)), 'ok') ?>
          <?= pc_badge('With agents ' . inr((float) ($m['agent'] ?? 0)), 'warn') ?>
          <?= pc_badge('Due ' . inr((float) ($m['due'] ?? 0)), 'bad') ?>
        </div>
        <?= $seatPic($d, $info) ?>
        <?= $legend ?>
        <?php /* 12 Nov 2026 (owner: "chalani pani yahi ekai thau ma"): the passenger list, right in the card */
        $cl = array_filter((array) ($info['beds'] ?? []), static fn(array $b): bool => $b['state'] !== 'taken');   // fx5: an agent lists own sales only
        if ($cl !== []):
            $coachC = (string) ($d['coach_type'] ?? 'sleeper');
            uksort($cl, static fn($x, $y): int => strnatcmp(Seats::displayLabel((string) $x, $coachC, 'sharing'), Seats::displayLabel((string) $y, $coachC, 'sharing')));
            $stL = ['paid' => ['Paid', 'ok'], 'agent' => ['Agent', 'warn'], 'due' => ['Due', 'bad']]; ?>
        <details class="pc-chal">
          <summary><?= pc_icon('list') ?> चलानी यहीँ हेर्ने · Passenger list (<?= count($cl) ?>)</summary>
          <div style="overflow-x:auto"><table class="pc-table" style="min-width:520px"><thead><tr><th>Seat</th><th>Name</th><th>Mobile</th><th>Pay</th><th>Agent</th><th>PNR</th></tr></thead><tbody>
          <?php foreach ($cl as $bed => $i):
              $pd = preg_replace('/\D/', '', (string) ($i['phone'] ?? '')) ?? '';
              $wa = strlen($pd) === 10 ? (in_array((string) ($i['cc'] ?? ''), ['91', '977'], true) ? $i['cc'] : '91') . $pd : $pd;
              $sl = $stL[(string) $i['state']] ?? [(string) $i['state'], 'mute']; ?>
            <tr><td><b><?= $e(Seats::displayLabel((string) $bed, $coachC, 'sharing')) ?></b></td>
              <td><?= $e($i['name']) ?><?= $i['woman'] ? ' ♀' : '' ?></td>
              <td><?php if ($pd !== ''): ?><a href="tel:<?= $e($pd) ?>"><?= $e($pd) ?></a><?php if (strlen($wa) >= 11): ?> <a href="https://wa.me/<?= $e($wa) ?>" target="_blank" rel="noopener" style="color:#128C4A;font-weight:800">WA</a><?php endif; endif; ?></td>
              <td><?= pc_badge($sl[0], $sl[1]) ?></td>
              <td><?= $e($i['agent']) ?></td>
              <td><a href="/admin/booking-view.php?pnr=<?= urlencode((string) $i['pnr']) ?>"><?= $e($i['pnr']) ?></a></td></tr>
          <?php endforeach; ?>
          </tbody></table></div>
        </details>
        <?php endif; ?>
        <?php if (!$cx && isset($annOk[$sid])): $annH = $annHist[$sid] ?? []; ?>
        <details class="pc-ann" data-sid="<?= $sid ?>"<?= $annH !== [] && strtotime((string) $annH[0]['at']) > time() - 3 * 3600 ? ' open' : '' ?>>
          <summary>📢 यात्रुलाई सूचना · Tell passengers<?= $annH !== [] ? ' <span class="pc-ann-n">' . count($annH) . '</span>' : '' ?></summary>
          <form method="post" action="/admin/api/trip-announce.php" class="pc-ann-f">
            <?= Security::csrfField() ?><input type="hidden" name="back" value="1"><input type="hidden" name="date" value="<?= $e($date) ?>"><input type="hidden" name="sid" value="<?= $sid ?>">
            <fieldset class="pc-ann-k"><legend>के भन्ने? · What to tell</legend>
              <?php foreach (JourneyNotify::ANN_KINDS as $ak => $av): ?>
              <label><input type="radio" name="kind" value="<?= $e($ak) ?>" data-min="<?= $e(implode(',', $av[4])) ?>" data-max="<?= (int) $av[5] ?>" required><span><i aria-hidden="true"><?= $av[0] ?></i><?= $e($av[1]) ?><small><?= $e($av[2]) ?></small></span></label>
              <?php endforeach; ?>
            </fieldset>
            <div class="pc-ann-m"><span class="pc-ann-l">कति मिनेट? · Minutes</span><span class="pc-ann-mc"></span>
              <input class="pc-in" type="number" name="minutes" min="1" max="600" inputmode="numeric" placeholder="मिनेट · min" aria-label="Minutes"></div>
            <label class="pc-ann-t"><span class="pc-ann-l">थप कुरा (ऐच्छिक) · Extra words (optional)</span>
              <input class="pc-in" name="text" maxlength="160" autocomplete="off" placeholder="जस्तै: होटल राजमा · e.g. at Hotel Raj"></label>
            <p class="pc-note">लिङ्क र फोन नम्बर हाल्न मिल्दैन · No links or phone numbers. यात्रुले "<?= $e($annBy) ?>" बाट आएको देख्छन् · Passengers see who sent it.</p>
            <button class="pc-btn pri pc-ann-go" type="submit">📣 पठाउनुहोस् — फोन बज्छ · Send, phones ring</button>
            <p class="pc-ann-res" role="status" aria-live="polite"></p>
          </form>
          <ol class="pc-ann-h">
            <?php foreach ($annH as $h): $hk = JourneyNotify::ANN_KINDS[$h['kind']] ?? JourneyNotify::ANN_KINDS['custom']; ?>
            <li><b><?= $e(date('H:i', (int) strtotime((string) $h['at']))) ?></b> <?= $hk[0] ?> <?= $e($hk[1]) ?><?= $h['minutes'] !== null ? ' · ' . (int) $h['minutes'] . ' मिनेट' : '' ?><?= $h['text'] !== '' ? ' — ' . $e($h['text']) : '' ?>
              <small><?= $e($h['byName']) ?> (<?= $e(['crew' => 'बस स्टाफ · crew', 'office' => 'कार्यालय · office', 'counter' => 'काउन्टर · counter'][$h['byType']] ?? $h['byType']) ?>) · <?= (int) $h['sent'] ?> पुग्यो · reached</small></li>
            <?php endforeach; ?>
          </ol>
        </details>
        <?php endif; ?>
        <?php /* ops3 (owner 1 Dec): the office writes to THIS bus's crew - their driver app rings + vibrates */
        if (!$cx && (Auth::isSuperadmin() || Auth::can('schedules.manage')) && is_file(INCLUDE_PATH . '/crewinbox.php')): ?>
        <details class="pc-ann pc-crew" data-sid="<?= $sid ?>">
          <summary>📨 चालकलाई सन्देश · Message the crew</summary>
          <form method="post" action="/admin/api/crew-message.php" class="pc-crew-f">
            <?= Security::csrfField() ?><input type="hidden" name="back" value="1"><input type="hidden" name="date" value="<?= $e($date) ?>"><input type="hidden" name="sid" value="<?= $sid ?>">
            <label class="pc-ann-t"><span class="pc-ann-l">सन्देश · Message (200)</span>
              <input class="pc-in" name="text" maxlength="200" required autocomplete="off" list="crewPresets<?= $sid ?>" placeholder="जस्तै: अफिसमा फोन गर्नुहोस् · e.g. Call the office"></label>
            <datalist id="crewPresets<?= $sid ?>">
              <option value="अफिसमा फोन गर्नुहोस् · Please call the office"><option value="अर्को स्टपमा २ यात्रु थपिए · 2 more passengers at the next stop">
              <option value="ढिला नगर्नुहोस्, समयमै हिँड्नुहोस् · Please leave on time"><option value="यात्रुको फोन उठेन, स्टपमा हेर्नुहोस् · A passenger is not answering, look for them at the stop">
            </datalist>
            <label style="display:flex;gap:8px;align-items:center;min-height:44px"><input type="checkbox" name="urgent" value="1" style="width:22px;height:22px"> 🚨 जरुरी — लगातार बज्छ · Urgent</label>
            <button class="pc-btn pri" type="submit" style="min-height:48px">📨 पठाउनुहोस् · Send to the crew</button>
            <p class="pc-note">चालकको S Hari Driver एपमा घण्टी बज्छ (अर्को अपडेटमा, करिब १ मिनेट) · Rings in the crew's driver app on its next update (~1 min).</p>
          </form>
        </details>
        <?php endif; ?>
      </div>
      <div class="pc-card-f">
        <?php if (Auth::can('bookings.view')): ?><a class="pc-btn pri sm" href="/admin/quick-ticket.php"><?= pc_icon('plus') ?>टिकट काट्ने · Ticket</a><?php endif; ?>
        <?php /* 4 Dec 2026 (chal2): the chalani screen is live + editable now (big Edit per passenger) */ ?>
        <a class="pc-btn pri sm" href="/admin/manifest.php?<?= $e($q) ?>" title="नयाँ टिकट आफैं देखिन्छ, नाम / फोन / ठाउँ सच्याउन मिल्छ · New tickets appear by themselves; fix name / phone / place"><?= pc_icon('list') ?>📝 चलानी · Chalani (live · edit)</a>
        <a class="pc-btn sm" href="/admin/manifest.php?view=board&amp;sid=<?= $sid ?>">✅ चढाउने सूची · Boarding list</a>
        <a class="pc-btn sm" href="/admin/manifest.php?<?= $e($q . '&format=chalani') ?>" target="_blank"><?= pc_icon('printer') ?>Print</a>
        <a class="pc-btn sm" href="/admin/trip-tickets.php?<?= $e($q) ?>"><?= pc_icon('printer') ?>सबै टिकट · All tickets</a>
        <a class="pc-btn sm" href="/admin/manifest.php?<?= $e($q . '&format=chalanipdf') ?>" target="_blank"><?= pc_icon('download') ?>PDF</a>
        <a class="pc-btn sm" href="/admin/manifest.php?<?= $e($q . '&format=chalanipng') ?>" target="_blank"><?= pc_icon('image') ?>Image</a>
        <a class="pc-btn sm" href="/admin/seatmap.php?<?= $e($q) ?>"><?= pc_icon('seat') ?>Seat map</a><?php /* mg3-p3 (5 Dec 2026): sid in the link, so an extra bus (slot 2) opens its own seat map, not the daily bus */ ?>
        <a class="pc-btn sm" href="/admin/map.php">🛰 Live</a>
        <span class="pc-sep"></span>
        <?php if ($canSale && !$cx): ?>
          <form method="post" class="pc-form" onsubmit="return confirm('<?= $off ? 'Open sale for this date?' : 'Stop sale for this date? Existing tickets stay as they are.' ?>')"><?= Security::csrfField() ?><input type="hidden" name="act" value="trip_sale"><input type="hidden" name="date" value="<?= $e($date) ?>"><input type="hidden" name="schedule_id" value="<?= $sid ?>"><input type="hidden" name="on" value="<?= $off ? '1' : '0' ?>">
            <button class="pc-switch<?= $off ? '' : ' on' ?>" type="submit" title="Sale on / off for this date"><i></i><?= $off ? 'Sale off' : 'Sale on' ?></button></form>
        <?php endif; ?>
        <?php if ($canBus): ?>
          <form method="post" class="pc-form"><?= Security::csrfField() ?><input type="hidden" name="act" value="trip_fare"><input type="hidden" name="date" value="<?= $e($date) ?>"><input type="hidden" name="schedule_id" value="<?= $sid ?>">
            <input class="pc-in" style="width:120px" name="fare" inputmode="numeric" placeholder="Fare this date" value="<?= $d['fare_override'] !== null ? (int) $d['fare_override'] : '' ?>" aria-label="Fare for this date"><button class="pc-btn sm" type="submit">Save</button></form>
        <?php endif; ?>
        <?php if ($canSale): ?>
          <form method="post" class="pc-form"><?= Security::csrfField() ?><input type="hidden" name="act" value="trip_bus"><input type="hidden" name="date" value="<?= $e($date) ?>"><input type="hidden" name="schedule_id" value="<?= $sid ?>">
            <select class="pc-sel" name="bus_id" aria-label="Bus for this date"><?php foreach ($buses as $b): if ((int) $b['is_active'] !== 1) { continue; } ?><option value="<?= (int) $b['id'] ?>" <?= (int) $b['id'] === (int) $d['bus_id'] ? 'selected' : '' ?>><?= $e($b['bus_name'] . ' · ' . $b['bus_number']) ?></option><?php endforeach; ?></select>
            <button class="pc-btn sm" type="submit">Set bus</button></form>
        <?php endif; ?>
      </div>
    </section>
  <?php endforeach; ?>

<?php elseif ($tab === 'fleet'): ?>
  <?php /* 12 Nov 2026 (owner: "bus number halera live gardine, on/off sajilo, Nepali English ma"):
           one card per bus — number, on/off, and when it runs next. */
  $rotF  = Fleet::rotation();
  $turns = [];   // busId => ['slot' => n, 'out' => [dates], 'back' => [dates]]
  try {
      foreach (Fleet::roundTripPreview(21, $today) as $pr) {
          foreach ([['out', 'outSlot'], ['back', 'backSlot']] as [$k, $sk]) {
              if ($pr[$k] !== null) {
                  $turns[(int) $pr[$k]]['slot'] = (int) $pr[$sk];
                  if (count($turns[(int) $pr[$k]][$k] ?? []) < 3) { $turns[(int) $pr[$k]][$k][] = formatDate((string) $pr['date'], 'j M'); }
              }
          }
      }
  } catch (Throwable $ex) {
      $turns = [];
  }
  /* 12 Nov 2026 (mg12, owner: "har ek bus ko live navigation connection tesmai
     jodna milos"): each bus card says whether a GPS tracker is connected and
     when it last reported, with the connect / live buttons right there. */
  $gpsBy = [];   // busId => ['n' => active trackers, 'last' => newest fix time]
  try {
      foreach (Database::fetchAll('SELECT bus_id, SUM(is_active = 1) AS n, MAX(last_fix_at) AS last_fix FROM gps_trackers GROUP BY bus_id') as $g) {
          $gpsBy[(int) $g['bus_id']] = ['n' => (int) $g['n'], 'last' => (string) ($g['last_fix'] ?? '')];
      }
  } catch (Throwable $ex) {
      $gpsBy = [];
  } ?>
  <style>
  .bf-grid{display:grid;gap:12px;grid-template-columns:repeat(auto-fill,minmax(290px,1fr))}
  .bf{border:1px solid var(--line);border-radius:14px;background:var(--card);padding:14px;display:grid;gap:10px}
  .bf.off{opacity:.62}
  .bf h4{margin:0;font-size:16px;display:flex;gap:8px;align-items:center;justify-content:space-between}
  .bf .no{font-size:20px;font-weight:800;letter-spacing:.04em}
  .bf small{color:var(--mut);font-size:12.5px;line-height:1.45}
  .bf form{display:flex;gap:6px;flex-wrap:wrap;margin:0}
  .bf input.pc-in{flex:1;min-width:0;min-height:42px;font-size:15px}
  .bf .sw{min-height:42px;padding:0 16px;border-radius:99px;border:0;font:inherit;font-weight:800;cursor:pointer;color:#fff}
  .bf .sw.on{background:#15803D}.bf .sw.no{background:#B91C1C}
  .bf-new{border:2px dashed #F07C1F}
  .bf-gps{display:flex;gap:6px;align-items:center;flex-wrap:wrap}
  .bf-gps span{flex:1;min-width:150px;font-size:12.5px;font-weight:700}
  .bf-gps span.on{color:#15803D}.bf-gps span.wait{color:#B45309}.bf-gps span.none{color:var(--mut)}
  </style>
  <div class="bf-grid">
    <?php if ($canBus): ?>
    <section class="bf bf-new">
      <h4>＋ नयाँ बस थप्ने · Add a bus</h4>
      <form method="post" class="pc-form"><?= Security::csrfField() ?><input type="hidden" name="act" value="bus_add"><input type="hidden" name="date" value="<?= $e($date) ?>"><input type="hidden" name="coach_type" value="sleeper">
        <input class="pc-in" name="bus_number" required maxlength="30" placeholder="बसको नम्बर · Bus number (GJ05AB1234)" style="text-transform:uppercase;flex-basis:100%" aria-label="New bus number">
        <input class="pc-in" name="bus_name" maxlength="120" placeholder="नाम (नलेखे पनि हुन्छ) · Name, optional" aria-label="New bus name">
        <button class="pc-btn pri" type="submit" style="min-height:42px"><?= pc_icon('plus') ?>थप्ने · Add</button>
      </form>
      <small>नम्बर लेखेर “थप्ने” थिच्नुहोस् — बस तुरुन्त चालु हुन्छ (AC Sleeper 72)। · Type the number and tap Add; the bus is on at once. Seater वा अर्को layout: <a href="/admin/buses.php">Layout</a></small>
    </section>
    <?php endif; ?>
    <?php foreach ($buses as $b):
        $bOn = (int) $b['is_active'] === 1;
        $bid = (int) $b['id'];
        $ph  = Fleet::isPlaceholder((string) $b['bus_number']);
        $tn  = $turns[$bid] ?? null; ?>
    <section class="bf<?= $bOn ? '' : ' off' ?>">
      <h4><span><?= $e($b['bus_name']) ?></span><?= $bOn ? pc_badge('चालु · On', 'ok') : pc_badge('बन्द · Off', 'mute') ?></h4>
      <div class="no"><?= $ph ? '<span style="color:#B45309;font-size:14px">नम्बर राखिएको छैन · number not set</span>' : $e($b['bus_number']) ?></div>
      <small><?= (int) $b['total_seats'] ?> सिट · seats
        <?php if ($tn !== null): ?><br>पालो · Turn <b><?= (int) $tn['slot'] ?></b><?= !empty($tn['out']) ? ' — जाने · goes: <b>' . $e(implode(', ', $tn['out'])) . '</b>' : '' ?><?= !empty($tn['back']) ? ' · फर्कने · returns: <b>' . $e(implode(', ', $tn['back'])) . '</b>' : '' ?>
        <?php elseif ($rotF['enabled'] && $bOn): ?><br>पालोमा छैन · not in the rotation — <a href="/admin/trips.php">पालो मिलाउने</a><?php endif; ?></small>
      <?php $gp = $gpsBy[$bid] ?? ['n' => 0, 'last' => ''];
            $gAge = $gp['last'] !== '' ? time() - (int) strtotime($gp['last']) : null;
            $gLive = $gp['n'] > 0 && $gAge !== null && $gAge < 900; ?>
      <div class="bf-gps">
        <span class="<?= $gLive ? 'on' : ($gp['n'] > 0 ? 'wait' : 'none') ?>">🛰 <?= $gLive ? 'लाइभ · Live now' : ($gp['n'] > 0 ? 'GPS जोडिएको · connected' . ($gp['last'] !== '' ? ' — ' . $e(formatDate($gp['last'], 'j M g:i A')) : ' — अझै सिग्नल आएको छैन · no signal yet') : 'GPS जोडिएको छैन · not connected') ?></span>
        <a class="pc-btn sm" href="/admin/map.php">नक्सा · Map</a>
        <?php if ($canSale): ?><a class="pc-btn sm" href="/admin/gps-trackers.php"><?= $gp['n'] > 0 ? 'GPS' : 'जोड्ने · Connect' ?></a><?php endif; ?>
      </div>
      <?php if ($canBus): ?>
      <form method="post" class="pc-form"><?= Security::csrfField() ?><input type="hidden" name="act" value="bus_save"><input type="hidden" name="date" value="<?= $e($date) ?>"><input type="hidden" name="bus_id" value="<?= $bid ?>">
        <input class="pc-in" name="bus_number" value="<?= $ph ? '' : $e($b['bus_number']) ?>" maxlength="30" placeholder="बसको नम्बर · Bus number" style="text-transform:uppercase" aria-label="Bus number">
        <button class="pc-btn pri" type="submit" style="min-height:42px"><?= pc_icon('check') ?>सेभ · Save</button>
        <input class="pc-in" name="bus_name" value="<?= $e($b['bus_name']) ?>" maxlength="120" placeholder="नाम · Name" style="flex-basis:100%" aria-label="Bus name">
      </form>
      <form method="post" class="pc-form" onsubmit="return confirm('<?= $bOn ? 'यो बस बन्द गर्ने? पुराना टिकट जस्ताको तस्तै रहन्छन्। · Switch this bus off? Old tickets stay.' : 'यो बस चालु गर्ने? · Switch this bus on?' ?>')"><?= Security::csrfField() ?><input type="hidden" name="act" value="bus_active"><input type="hidden" name="date" value="<?= $e($date) ?>"><input type="hidden" name="bus_id" value="<?= $bid ?>"><input type="hidden" name="on" value="<?= $bOn ? '0' : '1' ?>">
        <button class="sw <?= $bOn ? 'no' : 'on' ?>" type="submit"><?= $bOn ? '⏸ बन्द गर्ने · Switch off' : '▶ चालु गर्ने · Switch on' ?></button></form>
      <?php endif; ?>
    </section>
    <?php endforeach; ?>
  </div>
  <div class="pc-card" style="margin-top:12px"><div class="pc-card-f"><a class="pc-btn sm" href="/admin/trips.php"><?= pc_icon('swap') ?>बसको पालो · 3-bus rotation</a><a class="pc-btn sm" href="/admin/calendar.php"><?= pc_icon('calendar') ?>Bus calendar</a><a class="pc-btn sm" href="/admin/buses.php"><?= pc_icon('plus') ?>Layout / more</a></div></div>

<?php elseif ($tab === 'routes'): ?>
  <section class="pc-card">
    <div class="pc-card-h"><h3>Routes · रुट</h3><small>Off = not sold; old tickets stay. Stops, times and pickup fares are on Stops &amp; Fares.</small></div>
    <div style="overflow-x:auto"><table class="pc-table">
      <thead><tr><th>Route</th><th>Code</th><th>Departs</th><th>Selling</th></tr></thead><tbody>
      <?php $offShown = 0; foreach ($routes as $r): $on = (int) $r['is_active'] === 1; if (!$on && ++$offShown > 8) { continue; } ?>
        <tr<?= $on ? '' : ' style="opacity:.65"' ?>>
          <td><b><?= $e($r['from_city']) ?> → <?= $e($r['to_city']) ?></b></td>
          <td><?= $e($r['route_code']) ?></td>
          <td><?= $e(date('g:i A', strtotime((string) $r['dep_time']))) ?></td>
          <td><?php if ($canRoute): ?><form method="post" class="pc-form" onsubmit="return confirm('<?= $on ? 'Stop selling this route? Old tickets stay.' : 'Start selling this route now?' ?>')"><?= Security::csrfField() ?><input type="hidden" name="act" value="route_toggle"><input type="hidden" name="date" value="<?= $e($date) ?>"><input type="hidden" name="route_id" value="<?= (int) $r['id'] ?>">
            <button class="pc-switch<?= $on ? ' on' : '' ?>" type="submit"><i></i><?= $on ? 'On' : 'Off' ?></button></form>
            <?php else: ?><?= $on ? pc_badge('On', 'ok') : pc_badge('Off', 'mute') ?><?php endif; ?></td>
        </tr>
      <?php endforeach; ?>
      </tbody></table></div>
    <div class="pc-card-f"><a class="pc-btn sm" href="/admin/routes.php"><?= pc_icon('pin') ?>Stops &amp; fares</a></div>
  </section>

<?php elseif ($tab === 'stops'): /* 16 Nov 2026 (P4-6a): read-only stop health */ ?>
  <div class="pc-kpis">
    <div class="pc-kpi"><small>Active stops · चालु ठाउँ</small><b><?= (int) $stopSum['all'] ?></b><i>on routes that are selling</i></div>
    <div class="pc-kpi <?= $stopSum['no_gps'] > 0 ? 'warn' : 'ok' ?>"><small>No map point · GPS छैन</small><b><?= (int) $stopSum['no_gps'] ?></b><i>pickups / drops without GPS</i></div>
    <div class="pc-kpi <?= $stopSum['no_time'] > 0 ? 'warn' : 'ok' ?>"><small>Pickup without time · समय छैन</small><b><?= (int) $stopSum['no_time'] ?></b><i>the ticket falls back to the bus time</i></div>
  </div>
  <section class="pc-card">
    <div class="pc-card-h"><h3>Stops &amp; times · चढ्ने / झर्ने ठाउँ</h3><small>Read only. Add or fix a stop, its time, map point or fare on Routes &amp; stops.</small></div>
    <div style="overflow-x:auto"><table class="pc-table">
      <thead><tr><th>Route</th><th>Pickups</th><th>Drops</th><th>No GPS</th><th>Pickup no time</th></tr></thead><tbody>
      <?php if ($stopHealth === []): ?>
        <tr><td colspan="5" class="pc-note">No active stops on a selling route.</td></tr>
      <?php endif; ?>
      <?php foreach ($stopHealth as $sh): ?>
        <tr>
          <td><b><?= $e($sh['from_city']) ?> → <?= $e($sh['to_city']) ?></b> <small class="pc-note"><?= $e($sh['route_code']) ?></small></td>
          <td><?= (int) $sh['pickups'] ?></td>
          <td><?= (int) $sh['drops'] ?></td>
          <td><?= (int) $sh['no_gps'] > 0 ? pc_badge((string) (int) $sh['no_gps'], 'warn') : pc_badge('0', 'ok') ?></td>
          <td><?= (int) $sh['no_time'] > 0 ? pc_badge((string) (int) $sh['no_time'], 'warn') : pc_badge('0', 'ok') ?></td>
        </tr>
      <?php endforeach; ?>
      </tbody></table></div>
    <div class="pc-card-f"><a class="pc-btn pri sm" href="/admin/routes.php#pickups"><?= pc_icon('pin') ?>ठाउँ मिलाउने · Fix stops</a></div>
  </section>

<?php elseif ($tab === 'offers'): /* 16 Nov 2026 (P4-6a): running offers + the discount switches, read only */ ?>
  <section class="pc-card">
    <div class="pc-card-h"><h3>Offers running today · आजका अफर</h3><small>Read only. Create, edit or switch an offer off on Offers &amp; Discounts.</small></div>
    <div style="overflow-x:auto"><table class="pc-table">
      <thead><tr><th>Offer</th><th>Discount</th><th>Kind</th><th>Until</th><th>Used</th></tr></thead><tbody>
      <?php if ($runOffers === []): ?>
        <tr><td colspan="5" class="pc-note">No offer is running today.</td></tr>
      <?php endif; ?>
      <?php foreach ($runOffers as $o): ?>
        <tr>
          <td><b><?= $e(trim((string) ($o['title'] ?? '')) !== '' ? $o['title'] : $o['code']) ?></b> <small class="pc-note"><?= $e($o['code']) ?></small></td>
          <td><?= (string) $o['discount_type'] === 'percent'
                ? $e(rtrim(rtrim(number_format((float) $o['discount_value'], 2), '0'), '.') . '%' . ($o['max_discount'] !== null ? ' (max ' . inr((float) $o['max_discount']) . ')' : ''))
                : $e(inr((float) $o['discount_value'])) ?></td>
          <td><?= (int) $o['auto_apply'] === 1 ? pc_badge('Automatic', 'ok') : pc_badge('Needs code', 'info') ?></td>
          <td><?= $o['valid_until'] ? $e(formatDate((string) $o['valid_until'], 'j M Y')) : 'no end' ?></td>
          <td><?= (int) $o['used_count'] ?><?= $o['usage_limit'] !== null ? ' / ' . (int) $o['usage_limit'] : '' ?></td>
        </tr>
      <?php endforeach; ?>
      </tbody></table></div>
    <div class="pc-card-b">
      <div class="pc-meta">
        <?php foreach ($discSwitches as $sk => $sl): $son = Settings::getBool($sk, false); ?>
          <span><?= $e($sl) ?> <?= $son ? pc_badge('ON', 'ok') : pc_badge('OFF', 'mute') ?></span>
        <?php endforeach; ?>
      </div>
    </div>
    <?php if (Auth::can('payments.view')): ?>
    <div class="pc-card-f"><a class="pc-btn pri sm" href="/admin/offers.php"><?= pc_icon('wallet') ?>अफर मिलाउने · Offers &amp; discounts</a><a class="pc-btn sm" href="/admin/offers.php#discount-report"><?= pc_icon('list') ?>Usage report</a></div>
    <?php endif; ?>
  </section>

<?php elseif ($tab === 'fares'): /* 16 Nov 2026 (P4-6a): fares are set in Settings and on each pickup - links + a health line */ ?>
  <section class="pc-card">
    <div class="pc-card-h"><h3>Fares · भाडा</h3><small>Read only. Default fares and cabin prices are in Settings → Fares; each pickup's own fare is on Routes &amp; stops.</small></div>
    <div style="overflow-x:auto"><table class="pc-table">
      <thead><tr><th>Route</th><th>Route fare</th><th>Pickups with own fare</th></tr></thead><tbody>
      <?php if ($stopHealth === []): ?>
        <tr><td colspan="3" class="pc-note">No route is selling.</td></tr>
      <?php endif; ?>
      <?php foreach ($stopHealth as $sh): ?>
        <tr>
          <td><b><?= $e($sh['from_city']) ?> → <?= $e($sh['to_city']) ?></b> <small class="pc-note"><?= $e($sh['route_code']) ?></small></td>
          <td><?= (float) $sh['base_fare'] > 0 ? $e(inr((float) $sh['base_fare'])) : pc_badge('default fare', 'mute') ?></td>
          <td><?= (int) $sh['own_fare'] ?> / <?= (int) $sh['pickups'] ?></td>
        </tr>
      <?php endforeach; ?>
      </tbody></table></div>
    <div class="pc-card-b"><p class="pc-note"><?= $fareOverN > 0 ? $fareOverN . ' departure(s) on ' . $e(formatDate($date, 'j M')) . ' carry their own fare (Departures tab).' : 'No departure on ' . $e(formatDate($date, 'j M')) . ' has its own fare.' ?></p></div>
    <div class="pc-card-f">
      <?php if (Auth::can('dashboard.view')): ?><a class="pc-btn pri sm" href="/admin/settings.php#faresPanel"><?= pc_icon('cash') ?>भाडा मिलाउने · Settings → Fares</a><?php endif; ?>
      <a class="pc-btn sm" href="/admin/routes.php#pickups"><?= pc_icon('pin') ?>Pickup fares</a>
    </div>
  </section>

<?php elseif ($tab === 'extra'): ?>
  <section class="pc-card">
    <div class="pc-card-h"><h3>Extra seats · थप सिट</h3><small>Sold like normal seats — ticket, chalani, seat chart, accounts and commission.</small></div>
    <div class="pc-card-b" style="display:grid;gap:12px">
      <div class="pc-meta"><span>Every bus carries <b><?= $extraN ?></b> extra seats<?= $extraN > 0 ? ' (EX1–EX' . $extraN . ')' : '' ?>.</span><span>Sold on <?= $e(formatDate($date, 'j M')) ?>: <b><?= $exSold ?></b></span></div>
      <?php if (Auth::isSuperadmin()): ?>
        <form method="post" class="pc-form"><?= Security::csrfField() ?><input type="hidden" name="act" value="extra_set"><input type="hidden" name="date" value="<?= $e($date) ?>">
          <label class="pc-note" for="exN">Extra seats per bus</label><input class="pc-in" id="exN" type="number" name="n" min="0" max="40" value="<?= $extraN ?>" style="width:90px">
          <button class="pc-btn pri sm" type="submit">Save</button></form>
      <?php endif; ?>
    </div>
    <div class="pc-card-f"><a class="pc-btn sm" href="/admin/extra-seats.php"><?= pc_icon('list') ?>Extra seats register</a></div>
  </section>

<?php else: ?>
  <section class="pc-card">
    <div class="pc-card-h"><h3>Live chalani link · login बिना</h3><?= OpsHub::publicOn() ? pc_badge('Link on', 'ok') : pc_badge('Link off', 'mute') ?></div>
    <div class="pc-card-b" style="display:grid;gap:12px">
      <?php if (OpsHub::publicLinkForViewer()): $pl = OpsHub::publicUrl(); ?>
        <div class="pc-bar"><input class="pc-in" id="pubLink" style="flex:1 1 360px" readonly value="<?= $e($pl) ?>" onclick="this.select()">
          <button class="pc-btn" type="button" onclick="var i=document.getElementById('pubLink');i.select();try{navigator.clipboard.writeText(i.value)}catch(e){document.execCommand('copy')}this.lastChild.textContent='Copied'"><?= pc_icon('link') ?><span>Copy</span></button>
          <a class="pc-btn ok" target="_blank" rel="noopener" href="https://wa.me/?text=<?= rawurlencode(Settings::getString('company_name', APP_NAME) . ' — live chalani (seats, passengers, paid/due): ' . $pl) ?>"><?= pc_icon('share') ?>WhatsApp</a>
          <a class="pc-btn" target="_blank" href="<?= $e($pl) ?>"><?= pc_icon('right') ?>Open</a></div>
        <p class="pc-note">One permanent link for agents. Changes made in the office show within 30 seconds. Mobile numbers are masked.</p>
      <?php else: ?>
        <p class="pc-note">The public link is switched off.</p>
      <?php endif; ?>
    </div>
    <?php if ($canSet): ?>
      <div class="pc-card-f">
        <form method="post" class="pc-form"><?= Security::csrfField() ?><input type="hidden" name="act" value="link_toggle"><input type="hidden" name="date" value="<?= $e($date) ?>"><button class="pc-switch<?= OpsHub::publicOn() ? ' on' : '' ?>" type="submit"><i></i><?= OpsHub::publicOn() ? 'Link on' : 'Link off' ?></button></form>
        <form method="post" class="pc-form" onsubmit="return confirm('Make a new link? The old link stops working.')"><?= Security::csrfField() ?><input type="hidden" name="act" value="link_new"><input type="hidden" name="date" value="<?= $e($date) ?>"><button class="pc-btn sm" type="submit"><?= pc_icon('refresh') ?>New link</button></form>
      </div>
    <?php endif; ?>
  </section>
  <?php if (Auth::bookingScopeAdminId() === null): /* fp1 (1 Dec 2026): the ground-staff link - never on an agent login */ ?>
  <section class="pc-card" id="crewLink">
    <div class="pc-card-h"><h3>Ground staff link · पूरा फोन नम्बर सहित</h3><?= OpsHub::crewOn() ? pc_badge('Link on', 'ok') : pc_badge('Link off', 'mute') ?></div>
    <div class="pc-card-b" style="display:grid;gap:12px">
      <?php if (OpsHub::crewLinkForViewer()): $crewUrl = OpsHub::crewUrl(); ?>
        <div class="pc-bar"><input class="pc-in" id="crewLinkIn" style="flex:1 1 360px" readonly value="<?= $e($crewUrl) ?>" onclick="this.select()">
          <button class="pc-btn" type="button" onclick="var i=document.getElementById('crewLinkIn');i.select();try{navigator.clipboard.writeText(i.value)}catch(e){document.execCommand('copy')}this.lastChild.textContent='Copied'"><?= pc_icon('link') ?><span>Copy</span></button>
          <a class="pc-btn ok" target="_blank" rel="noopener" href="https://wa.me/?text=<?= rawurlencode(Settings::getString('company_name', APP_NAME) . ' — ground staff live chalani (आज कति जना, नाम, फोन, नगद / अनलाइन): ' . $crewUrl) ?>"><?= pc_icon('share') ?>WhatsApp</a>
          <a class="pc-btn" target="_blank" href="<?= $e($crewUrl) ?>"><?= pc_icon('right') ?>Open</a></div>
        <p class="pc-note">एउटै स्थायी link — ground staff (driver, helper, counter) लाई मात्र: हरेक यात्रुको नाम र पूरा फोन नम्बर (थिचेर call / WhatsApp), आज कति जना, र हरेक बसको नगद / अनलाइन / बाँकी। Office मा बदलेको ३० सेकेन्डमा देखिन्छ। Link आफैं बदलिँदैन — "New link" थिचे मात्र बदलिन्छ। अस्तिदेखि ३ दिन पछिसम्म मात्र खुल्छ।</p>
        <?php /* fp1 (review): the link carries full phone numbers and never expires - show how widely it is opened */
          try {
              $crewSeen = (int) Database::scalar("SELECT COUNT(*) FROM rate_limits WHERE bucket = 'chalani_crew' AND window_start >= NOW() - INTERVAL 1 DAY", [], 0);
          } catch (Throwable $ex) {
              $crewSeen = -1;
          }
          if ($crewSeen >= 0): ?>
        <p class="pc-note">पछिल्लो २४ घण्टामा <b><?= (int) $crewSeen ?></b> ठेगाना (IP) बाट खोलियो · opened from <?= (int) $crewSeen ?> addresses in the last 24 h — अनौठो धेरै भए "New link" थिच्नुहोस्, पुरानो link तुरुन्त बन्द हुन्छ।</p>
        <?php endif; ?>
      <?php else: ?>
        <p class="pc-note">The ground staff link is switched off.</p>
      <?php endif; ?>
    </div>
    <?php if ($canSet): ?>
      <div class="pc-card-f">
        <form method="post" class="pc-form"><?= Security::csrfField() ?><input type="hidden" name="act" value="crew_toggle"><input type="hidden" name="date" value="<?= $e($date) ?>"><button class="pc-switch<?= OpsHub::crewOn() ? ' on' : '' ?>" type="submit"><i></i><?= OpsHub::crewOn() ? 'Link on' : 'Link off' ?></button></form>
        <form method="post" class="pc-form" onsubmit="return confirm('Make a new ground staff link? The old link stops working.')"><?= Security::csrfField() ?><input type="hidden" name="act" value="crew_new"><input type="hidden" name="date" value="<?= $e($date) ?>"><button class="pc-btn sm" type="submit"><?= pc_icon('refresh') ?>New link</button></form>
      </div>
    <?php endif; ?>
  </section>
  <?php endif; ?>
<?php endif; ?>
</div>
<?php if ($tab === 'trips' && $annOk !== []): ?>
<script>
/* ops1 (owner 30 Nov): the Tell-passengers panel - minute chips per kind, send through fetch (CSRF header),
   the answer and the new history lines written with textContent only. Without JavaScript the form posts
   straight to the API and comes back here with a flash line. */
(function () {
  var API = '/admin/api/trip-announce.php';
  var K = <?= json_encode(array_map(static fn(array $v): array => [$v[0], $v[1]], JourneyNotify::ANN_KINDS), JSON_UNESCAPED_UNICODE | JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT) ?>;
  var CSRF = <?= json_encode(CSRF_TOKEN_NAME, JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT) ?>;
  var BY = { crew: 'बस स्टाफ · crew', office: 'कार्यालय · office', counter: 'काउन्टर · counter' };
  document.querySelectorAll('.pc-ann-f').forEach(function (f) {
    var mc = f.querySelector('.pc-ann-mc'), mi = f.querySelector('input[name="minutes"]'), tx = f.querySelector('input[name="text"]'),
        res = f.querySelector('.pc-ann-res'), go = f.querySelector('.pc-ann-go'), mbox = f.querySelector('.pc-ann-m'), busy = false;
    function kind() { return f.querySelector('input[name="kind"]:checked'); }
    function press() { mc.querySelectorAll('button').forEach(function (x) { x.setAttribute('aria-pressed', String(x.textContent === mi.value)); }); }
    function chips() {
      var r = kind(), max = r ? +r.getAttribute('data-max') : 0;
      var list = r && r.getAttribute('data-min') ? r.getAttribute('data-min').split(',') : [];
      mc.textContent = '';
      mbox.hidden = !r || max <= 0;
      mi.max = String(max > 0 ? max : 600);
      mi.required = !!r && r.value === 'late';
      if (max <= 0) mi.value = '';
      list.forEach(function (m) {
        var b = document.createElement('button');
        b.type = 'button'; b.textContent = m;
        b.addEventListener('click', function () { mi.value = m; press(); });
        mc.appendChild(b);
      });
      press();
    }
    mi.addEventListener('input', press);
    f.querySelectorAll('input[name="kind"]').forEach(function (r) { r.addEventListener('change', function () { mi.value = ''; chips(); }); });
    mbox.hidden = true;
    function say(t, ok) { res.textContent = t; res.className = 'pc-ann-res ' + (ok ? 'ok' : 'bad'); }
    function hist(list) {
      var ol = f.parentNode.querySelector('.pc-ann-h'); if (!ol || !Array.isArray(list)) return;
      ol.textContent = '';
      list.slice(0, 8).forEach(function (h) {
        var li = document.createElement('li'), b = document.createElement('b'), sm = document.createElement('small'), k = K[h.kind] || K.custom;
        b.textContent = String(h.at || '').slice(11, 16);
        li.appendChild(b);
        li.appendChild(document.createTextNode(' ' + k[0] + ' ' + k[1] + (h.minutes ? ' · ' + h.minutes + ' मिनेट' : '') + (h.text ? ' — ' + h.text : '')));
        sm.textContent = (h.byName || '') + ' (' + (BY[h.byType] || h.byType) + ') · ' + (h.sent | 0) + ' पुग्यो · reached';
        li.appendChild(sm); ol.appendChild(li);
      });
    }
    f.addEventListener('submit', function (ev) {
      ev.preventDefault();
      if (busy) return;
      var r = kind();
      if (!r) { say('के भन्ने छान्नुहोस् · Pick what to tell.', false); return; }
      if (r.value === 'late' && !mi.value) { say('कति मिनेट ढिला? · How many minutes late?', false); mi.focus(); return; }
      if (r.value === 'custom' && !tx.value.trim()) { say('सूचना लेख्नुहोस् · Type the notice.', false); tx.focus(); return; }
      busy = true; go.disabled = true; say('पठाउँदै… · Sending…', true);
      fetch(API, { method: 'POST', credentials: 'same-origin',
        headers: { 'Content-Type': 'application/json', 'Accept': 'application/json', 'X-CSRF-Token': f.querySelector('input[name="' + CSRF + '"]').value },
        body: JSON.stringify({ sid: +f.querySelector('input[name="sid"]').value, kind: r.value, minutes: mi.value === '' ? null : +mi.value, text: tx.value }) })
        .then(function (x) { return x.json().catch(function () { return { ok: false, error: 'Server error (' + x.status + ')' }; }); })
        .then(function (j) {
          if (j && j.ok) { say(j.message || '✓', true); tx.value = ''; hist(j.data && j.data.history); }
          else say((j && j.error) || 'पठाउन सकिएन · Could not send.', false);
        })
        .catch(function () { say('नेट छैन — फेरि थिच्नुहोस् · No connection, try again.', false); })
        .then(function () { busy = false; go.disabled = false; });
    });
  });
})();
</script>
<?php endif; ?>
<?php /* acct1 (owner 1 Dec 2026): the crew rules + the 4 bus phones, from admin/company-rules.php */
if (is_file(INCLUDE_PATH . '/companyrules.php')) { require_once INCLUDE_PATH . '/companyrules.php'; echo '<div style="max-width:1100px;margin:0 auto;padding:0 12px 40px">' . CompanyRules::card('crew', false) . '<a href="/admin/company-rules.php?poster=crew" target="_blank" rel="noopener" style="font-weight:800">🖨️ बसमा टाँस्ने पोस्टर · Print the crew poster</a></div>'; } ?>
<?php admin_footer();
