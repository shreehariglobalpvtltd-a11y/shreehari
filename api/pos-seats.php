<?php
/**
 * GET /api/pos-seats.php - one day's bus, berth by berth, for the ticket POS (sf1, 27 Dec 2026).
 * Owner: "suruma sit number, ani tyahi sit bata sabai kaam - kasko naam, kasle katyo, kaha katyo, kati; chalani pani tyahi".
 *
 *   ?date=Y-m-d&dir=toNepal|toIndia[&sid=][&stops=1]   the buses of the day and the chosen one's berths, people, money, trip
 *   ?wa=PNR                                  { wa } the WhatsApp message with the ticket link
 *
 * Read-only and no rule of its own: berths = Seats::adminSeatMap(), people and money = ChalaniPng::departureMoney() with
 * ChalaniStrip (the chalani's own figures), where the bus is = TripNow. An agent sees every berth's state
 * and gender (needed to sell beside it), but the name, phone and money only of what they sold.
 */
declare(strict_types=1);
require_once __DIR__ . '/_init.php';
foreach (['offlineseats', 'counterdesk', 'advancepay', 'boarding', 'quickticket', 'ticketactions', 'chalanipng', 'chalanistrip', 'tripnow'] as $f) {
    require_once INCLUDE_PATH . '/' . $f . '.php';
}

try {
    header('Cache-Control: no-store');
    $staff = Auth::staffActive();
    if ($staff === null || !Auth::isSellingStaff() || !Auth::can('bookings.view')) {
        Response::error('लगइन गर्नुहोस् · Sign in', 401);
    }
    $me    = (int) $staff['id'];
    $scope = Auth::bookingScopeAdminId();
    Security::requireRateLimit('pos_seats', 'admin:' . $me, 240, 300);

    if (session_status() === PHP_SESSION_ACTIVE) {
        session_write_close();                     // looked at every few seconds: never in front of a sale
    }

    if (isset($_GET['wa'])) {
        $pnr = strtoupper(trim((string) $_GET['wa']));
        $b   = Security::isValidPnr($pnr) ? BookingService::findByPnr($pnr) : null;
        if ($b === null || (string) $b['status'] !== 'confirmed' || ($scope !== null && (int) $b['sold_by_admin_id'] !== $scope) || !CounterDesk::bookingVisible((int) $b['id'])) {
            Response::error('टिकट भेटिएन · Ticket not found', 404);
        }
        Response::success(['wa' => TicketActions::links($b)['wa']]);
    }

    $date = (string) ($_GET['date'] ?? '');
    $date = Security::isValidDate($date) ? $date : todayISO();
    $dir  = ($_GET['dir'] ?? '') === 'toIndia' ? 'toIndia' : 'toNepal';
    if ($date < addDaysISO(todayISO(), -120) || $date > addDaysISO(todayISO(), 120)) {
        Response::error('मिति मिलाउनुहोस् · Check the date', 422);
    }

    /* ---- the buses of the day ---- */
    $routes = array_values(array_filter(QuickTicket::routes(), static fn(array $r): bool => $r['direction'] === $dir));
    $byId   = array_column($routes, null, 'id');
    if ($date >= todayISO()) {
        foreach ($routes as $r) {
            Seats::schedule((int) $r['id'], $date);        // the row every sale of that day makes; a day that is off is made closed
        }
    }
    $rows = $routes === [] ? [] : Database::fetchAll(
        'SELECT s.*, r.route_code, r.from_city, r.to_city, r.dep_time, r.arr_time, r.day_offset, r.coach_type, COALESCE(s.dep_time_override, r.dep_time) AS dep, bu.bus_number, bu.bus_name
           FROM schedules s JOIN routes r ON r.id = s.route_id LEFT JOIN buses bu ON bu.id = COALESCE(s.bus_id, r.bus_id)
          WHERE s.travel_date = :d AND s.route_id IN (' . implode(',', array_map('intval', array_keys($byId))) . ') ORDER BY dep, s.slot',
        ['d' => $date]
    );
    $taken = $rows === [] ? [] : Seats::occupiedBedsFor(array_map(static fn(array $r): int => (int) $r['id'], $rows));
    $sold  = static fn(array $r): int => is_array($taken[(int) $r['id']] ?? null) ? count($taken[(int) $r['id']]) : (int) ($taken[(int) $r['id']] ?? 0);
    $off   = static fn(array $r): bool => (int) $r['is_blocked'] === 1 || $r['status'] === 'cancelled';
    $rows  = array_values(array_filter($rows, static fn(array $r): bool => !$off($r) || $sold($r) > 0));
    $buses = array_map(static fn(array $r): array => [
        'sid' => (int) $r['id'], 'slot' => (int) $r['slot'], 'from' => (string) $r['from_city'], 'to' => (string) $r['to_city'], 'dep' => substr((string) $r['dep'], 0, 5),
        'bus' => Fleet::publicNumber((string) ($r['bus_number'] ?? '')), 'off' => $off($r), 'sold' => $sold($r),
    ], $rows);
    $want = (int) ($_GET['sid'] ?? 0);
    $pick = null;
    foreach ($rows as $r) { if ((int) $r['id'] === $want) { $pick = $r; } }
    foreach ($rows as $r) { if ($pick === null && !$off($r)) { $pick = $r; } }
    $pick ??= $rows[0] ?? null;
    $out = ['date' => $date, 'dir' => $dir, 'at' => date('c'), 'own' => $scope !== null, 'buses' => $buses, 'sid' => $pick !== null ? (int) $pick['id'] : 0];
    if ($pick === null) {
        Response::success($out + ['why' => 'यो मितिमा बस छैन · No bus on this date']);
    }

    /* ---- the berths ---- */
    $sid   = (int) $pick['id'];
    $route = $byId[(int) $pick['route_id']];
    $coach = Seats::effectiveCoach($pick, $route);
    /* os1: this counter's own berths, for the one device that holds them: free here, blocked everywhere else */
    $dk   = $date >= todayISO() ? OfflineSeats::deskFor($staff, $_GET['desk'] ?? null) : '';
    $mine = $dk !== '' ? OfflineSeats::held($sid, $dk) : [];
    $dk   = $mine !== [] && OfflineSeats::take($sid, $dk, OfflineSeats::station($_GET['st'] ?? null)) ? $dk : '';
    [$map, $av] = OfflineSeats::as($dk, static fn(): array => [Seats::adminSeatMap($sid, $coach), Seats::availabilityForSchedule($sid, $coach === 'sleeper' ? 'sharing' : 'seater')]);
    $mine = $dk !== '' ? array_flip($mine) : [];
    $women = array_flip(array_map('strval', $av['female'] ?? []));
    $lay   = Seats::layoutFor($coach, $coach === 'sleeper' ? 'sharing' : null);
    $decks = array_map(static fn(array $d): array => ['name' => (string) $d['label'], 'rows' => array_map(static fn(array $r): array => ['left' => array_values($r['left']), 'right' => array_values($r['right'])], $d['rows'])], $lay['decks']);

    $dm    = ChalaniPng::departureMoney($sid, $scope, 'stop', (string) (Auth::deskScopeCode() ?? ''))   /* own1 */;
    $strip = ChalaniStrip::fromDm($dm);
    $bids  = array_values(array_unique(array_map(static fn(array $r): int => (int) $r['booking_id'], $dm['rows'])));
    $cut = $slip = [];
    if ($bids !== []) {
        $in = implode(',', $bids);
        $by = CounterDesk::hasColumn('bookings', 'booked_by_admin_id') ? 'COALESCE(b.booked_by_admin_id, b.sold_by_admin_id)' : 'b.sold_by_admin_id';
        foreach (Database::fetchAll("SELECT b.id, b.confirmed_at, b.contact_country_code, b.contact_address, COALESCE(NULLIF(a.full_name, ''), a.username, '') AS who, a.role FROM bookings b LEFT JOIN admins a ON a.id = $by WHERE b.id IN ($in)") as $c) {
            $cut[(int) $c['id']] = $c;
        }
        /* st1: which ticket link brought a website ticket (b.php) */
        try {
            foreach (Database::fetchAll("SELECT booking_id, src FROM booking_ad_source WHERE booking_id IN ($in) AND src LIKE 'link:%'") as $c) {
                $cut[(int) $c['booking_id']]['lnk'] = strtoupper(substr((string) $c['src'], 5));
            }
        } catch (Throwable $e) { /* table not made yet: no link has sold */ }
        foreach (Database::fetchAll("SELECT entity_id, MAX(created_at) AS at FROM audit_logs WHERE entity_type = 'booking' AND action = 'ticket.print' AND entity_id IN (" . implode(',', array_map(static fn(string $p): string => Database::pdo()->quote($p), array_values(array_unique(array_map(static fn(array $r): string => (string) $r['pnr'], $dm['rows']))))) . ') GROUP BY entity_id') as $a) {
            $slip[(string) $a['entity_id']] = (string) $a['at'];
        }
    }
    /* pe1 (28 Dec 2026, owner: "customer lai 2200, agent lai 400, hamlai 1800 - tyo bhitra ko chalani ma matra"): what the wallet
       wrote for each ticket (AgentWallet, voids taken off). Only for who may see commissions; never on the paper chalani. */
    $comm = null;
    if ($scope === null && Auth::can('commissions.view')) {
        $comm = [];
        require_once INCLUDE_PATH . '/agentwallet.php';
        $own  = (int) AgentWallet::resolveAgentCodeFromString(Settings::getString('company_agent_code', 'SHG-0001'));   // the company's own number is not an agent to pay
        if ($bids !== []) {
            foreach (Database::fetchAll("SELECT booking_id, SUM(amount) AS c FROM agent_ledger WHERE account = 'commission' AND entry_type IN ('commission','commission_void') AND agent_admin_id <> :co AND booking_id IN (" . implode(',', $bids) . ') GROUP BY booking_id', ['co' => $own]) as $c) {
                $comm[(int) $c['booking_id']] = (float) $c['c'];
            }
        }
    }
    $heads = array_count_values(array_map(static fn(array $r): int => (int) $r['booking_id'], $dm['rows']));
    $places = [];
    foreach (Boarding::allStopsFor((int) $pick['route_id'], 'boarding') as $i => $st) {
        $places[Boarding::townKey((string) $st['name'])] ??= ['no' => $i + 1, 'name' => (string) Boarding::stopDisplay((string) $st['name'])['name'], 'n' => 0];
    }
    $pax = $bed = [];
    foreach ($dm['rows'] as $r) {
        $bid  = (int) $r['booking_id'];
        $line = $strip['rows'][(int) $r['pax_id']];
        $mode = (string) ($r['booking_mode'] ?: 'sharing');
        $c    = $cut[$bid] ?? [];
        $role = (string) ($c['role'] ?? '');
        $key  = Boarding::townKey(trim((string) $r['boarding_stop']));
        if (isset($places[$key])) { $places[$key]['n']++; }
        $d    = Boarding::stopDisplay(Boarding::labelOnDay((string) $r['boarding_stop'], null, $date, $pick['dep_time_override'], (string) $pick['dep_time'], (int) $pick['slot']));
        $id   = (int) $r['pax_id'];
        $pax[$id] = [
            'id' => $id, 'name' => (string) $r['full_name'], 'g' => substr((string) $r['gender'], 0, 1), 'phone' => isPlaceholderPhone((string) $r['contact_phone']) ? '' : (string) $r['contact_phone'], 'addr' => (string) ($c['contact_address'] ?? ''),
            'cc' => preg_replace('/\D/', '', (string) ($c['contact_country_code'] ?? '')) ?: '', 'pnr' => (string) $r['pnr'], 'seat' => (string) $r['seat_no'] !== '' ? Seats::displayLabel((string) $r['seat_no'], $coach, $mode) : '',
            'sn' => $mode === 'sharing' && preg_match('/^[LU]\d+$/', (string) $r['seat_no']) === 1 ? (string) $r['seat_no'] : '',
            /* who cut it: the website, an agent, the office, or a counter's own clerk */
            'by' => empty($r['sold_by_admin_id']) && $role === '' ? 'online' : ($role === 'agent' ? 'agent' : (in_array($role, ['superadmin', 'manager'], true) ? 'admin' : 'counter')),
            'who' => (string) ($c['who'] ?? ''), 'lnk' => (string) ($c['lnk'] ?? ''), 'credit' => (string) ($r['agent_name'] ?: $r['agent_user']), 'desk' => ChalaniStrip::counterOf($r), 'dc' => (string) ($r['counter_code'] ?? ''), 'when' => !empty($c['confirmed_at']) ? date('c', (int) strtotime((string) $c['confirmed_at'])) : '',
            'amt' => $line['amount'], 'cash' => $line['cash'], 'online' => $line['online'], 'other' => $line['other'], 'due' => $line['due'],
            'pay' => ChalaniStrip::badge($line['mode'], $line['paid'], $line['markedCash'] + $line['markedOnline'] > 0)['ne'],
            'stop' => (string) $d['name'], 'time' => (string) ($d['time'] ?? ''), 'place' => $places[$key]['no'] ?? 0, 'drop' => (string) Boarding::stopDisplay((string) $r['drop_stop'])['name'],
            'cm' => $comm === null ? null : round(($comm[$bid] ?? 0.0) / max(1, $heads[$bid] ?? 1), 2),
            'on' => !empty($r['boarded_at']), 'ok' => $r['booking_status'] !== 'pending', 'slip' => $slip[(string) $r['pnr']] ?? '',
        ];
        foreach ((string) $r['seat_no'] !== '' ? Seats::physicalSeats((string) $r['seat_no'], $mode, $coach) : [] as $s) { $bed[$s] = $id; }
    }
    $seats = [];
    foreach ($map as $s => $c) {
        $s = (string) $s;
        $seats[$s] = ['l' => Seats::displayLabel($s, $coach, $coach === 'sleeper' ? 'sharing' : 'seater'), 's' => (string) $c['status'], 'u' => (string) $c['unit'], 'g' => substr((string) ($c['gender'] ?? ''), 0, 1)]
            + (isset($mine[$s]) && (string) $c['status'] === 'open' ? ['o' => 1] : []) + (isset($women[$s]) ? ['w' => 1] : []) + (isset($bed[$s]) ? ['p' => $bed[$s]] : []) + ((int) $c['stopHue'] >= 0 ? ['c' => (int) $c['stopHue'] + 1] : []);
    }

    /* ---- what a free berth costs from each pickup, and whether the desk may still sell ---- */
    $stops = [];
    foreach (!empty($_GET['stops']) ? Boarding::stopsFor((int) $pick['route_id']) : [] as $s) {
        $name = trim((string) $s['name']);
        if ($name !== '' && !isset($stops[$name])) {
            $stops[$name] = ['name' => $name, 'time' => Boarding::stopTimeOnDay((int) $pick['route_id'], $date, $name, (string) ($s['time'] ?? ''), (string) $pick['dep_time'], $pick['dep_time_override'], (int) $pick['slot']), 'fare' => QuickTicket::seatFare($route, $pick, $name)];
        }
    }

    /* ---- the journey: waiting, on the road, arrived. "Remaining" until the bus is there (at most 48 hours). ---- */
    $trip = TripNow::of($pick);

    Response::success($out + [
        'no' => ChalaniPng::chalaniNo($pick, $date), 'coach' => $coach, 'decks' => $decks, 'seats' => $seats, 'pax' => array_values($pax), 'places' => array_values(array_filter($places, static fn(array $p): bool => $p['n'] > 0)),
        'stops' => !empty($_GET['stops']) ? array_values($stops) : null, 'trip' => $trip, 'off' => $off($pick), 'free' => count($av['available'] ?? []),
        'sum' => ['n' => $strip['passengers'], 'amt' => $strip['amount'], 'cash' => $strip['cash'], 'online' => $strip['online'], 'other' => $strip['other'], 'due' => $strip['due'], 'on' => count(array_filter($pax, static fn(array $p): bool => $p['on']))],
        'desks' => $scope === null ? array_values(ChalaniStrip::byCounter($dm['rows'], $strip)) : [], 'chalani' => $scope === null && ChalaniStrip::mayExport(),
    ]);
} catch (Throwable $e) {
    Response::serverError($e);
}
