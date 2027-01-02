<?php
/**
 * admin/seatmap.php — Seat Map editor (Part 2 · Feature C).
 *
 * Deep per-seat control for any bus/date: see every berth's status and who
 * holds it (customer / named agent / counter), take a broken berth out of
 * service, force-release a stuck hold, sell a walk-in seat at the counter,
 * and flag a seat female-preferred. Every mutation runs through the same
 * transactional seat core as online booking (so an override can never
 * double-book or break the gender rule) and is written to the audit log.
 */
declare(strict_types=1);
require __DIR__ . '/_guard.php';
require_once INCLUDE_PATH . '/tripstatus.php';   // TripStatus::editableFor() (5 Sep 2026: explicit, not via another include)
require_once INCLUDE_PATH . '/agentwallet.php';
$admin = admin_boot('schedules.view');

$base  = '';   // root-relative: the panel must stay on the request host (.in or the .network staff door)
$flash = null;

/** Default female-preferred seed, matching Seats::femaleSeats(). */
function seatmap_female_default(): array
{
    return ['seater' => ['1A', '1B', '2A', '2B'], 'sleeper' => ['L1', 'L2', 'L3']];
}

/** Toggle a seat in the female-preferred setting for its coach type. */
function seatmap_toggle_female(string $coach, string $seat, bool $on): void
{
    $map  = Settings::getArray('female_seats', seatmap_female_default());
    $list = array_values(array_unique(array_map('strval', $map[$coach] ?? [])));

    if ($on) {
        if (!in_array($seat, $list, true)) {
            $list[] = $seat;
        }
    } else {
        $list = array_values(array_filter($list, static fn($s) => $s !== $seat));
    }

    $map[$coach] = $list;
    Settings::set('female_seats', $map, 'json', 'booking', true);
    Logger::audit('seat.female_pref', 'settings', 'female_seats', null, ['coach' => $coach, 'seat' => $seat, 'on' => $on], '');
}

/**
 * Sell one seat from the map. A thin adapter over BookingService::create()
 * with a seller context (3 Sep 2026) — the very same path the customer app
 * and counter mode use, so pricing, seat + gender rules, ticket and
 * commission can never drift between the three panels.
 */
function seatmap_counter_book(array $route, int $scheduleId, string $date, string $seat, array $post, int $adminId, string $source = 'counter'): string
{
    // Phase 6 — edit-window gate: refuse counter sales on non-bookable trips.
    // Counter gate is wider than the website's — a walk-in during the last
    // 30 min (Boarding) is the everyday "late booking" the desk needs.
    // Counter grace: staff/agents may still sell on a departed bus for 24h
    // after its scheduled departure (late/missed passenger). SOLD_OUT and
    // CANCELLED stay closed; superadmin bypasses everything.
    $gate = TripStatus::counterBookableWithin($scheduleId);
    if (!($gate['ok'] ?? false) && !Auth::isSuperadmin()) {
        throw new RuntimeException('This trip is ' . ($gate['label'] ?? 'closed') . ' — counter booking refused.');
    }

    $name = trim(Security::clean((string) ($post['pax_name'] ?? ''), 120));
    if ($name === '') {
        throw new RuntimeException('Enter the passenger name for the counter booking.');
    }
    $gender = in_array($post['pax_gender'] ?? '', ['Male', 'Female', 'Other'], true) ? (string) $post['pax_gender'] : null;

    /* 4 Dec 2026 (agd1): an AGENT's discount is taken from their own commission (always a Cash sale
       here) - the same rule as SmartBook / QuickTicket::sell. Office / counter: unchanged. */
    $seller = [
        'adminId'       => $adminId,
        'source'        => $source,
        'paymentMethod' => 'cash',
        // Counter discount: flat ₹ or %, capped server-side (counter_max_discount_pct).
        'discountType'  => (string) ($post['discount_type'] ?? ''),
        'discountValue' => (float) ($post['discount_value'] ?? 0),
    ];
    $agentDiscId = 0;
    if (in_array($seller['discountType'], ['flat', 'percent'], true) && $seller['discountValue'] > 0 && AgentWallet::isAgentRow($adminId)) {
        $agentDiscId = $adminId;
        $seller['discountFromCommission'] = $adminId;
    }
    $booking = BookingService::create([
        'routeId'       => (int) $route['id'],
        // The schedule the operator is LOOKING AT. Without it create() resolved
        // route+date back to slot 1, so on a date carrying an extra bus every
        // sale made from that extra bus's seat map — gated, flashed and drawn
        // as the extra bus — was written to the DAILY bus instead: wrong coach,
        // wrong manifest, and a berth sold on a bus the passenger never saw.
        // The customer path always forwarded it (api/book.php, QuickTicket).
        'scheduleId'    => $scheduleId,
        'travelDate'    => $date,
        'seats'         => [$seat],
        'passengers'    => [['seat' => $seat, 'name' => $name, 'age' => null, 'gender' => $gender]],
        'contact'       => ['phone' => (string) ($post['pax_phone'] ?? '')],
        'bookingMode'   => ((string) ($route['coach_type'] ?? '') === 'sleeper') ? 'sharing' : null,
        'boarding'      => '',
        'originTown'    => (string) ($route['from_city'] ?? ''),
        'paymentMethod' => 'cash',
        'isCod'         => false,
    ], $seller);
    if ($agentDiscId > 0 && BookingService::deskCharge() > 0) {
        AgentWallet::chargeDeskDiscount($agentDiscId, (int) ($booking['id'] ?? 0), (string) ($booking['pnr'] ?? ''), BookingService::deskCharge());
    }

    return (string) ($booking['pnr'] ?? '');
}

/* ---- Selection --------------------------------------------------- */
$routes = Database::fetchAll(
    "SELECT id, route_code, from_city, to_city, coach_type, base_fare, is_active
       FROM routes ORDER BY is_active DESC, sort_order, id"
);

/* ?sid= (Bus Calendar, 5 Sep 2026): an extra bus on the same date is
   addressed by its own schedule id; route + date follow from that row.
   Without it the daily bus (slot 1) for route + date is shown, as before. */
$sidReq = (int) ($_REQUEST['sid'] ?? 0);
$sidRow = $sidReq > 0 ? Database::fetch('SELECT id, route_id, travel_date, slot FROM schedules WHERE id = :id', ['id' => $sidReq]) : null;
if ($sidRow === null) { $sidReq = 0; }
$routeId = $sidRow !== null ? (int) $sidRow['route_id'] : (int) ($_REQUEST['route'] ?? ($routes[0]['id'] ?? 0));
$date    = $sidRow !== null ? (string) $sidRow['travel_date'] : Security::clean($_REQUEST['date'] ?? todayISO(), 10);
if (!Security::isValidDate($date)) {
    $date = todayISO();
}

$route = null;
foreach ($routes as $r) {
    if ((int) $r['id'] === $routeId) { $route = $r; break; }
}

/* ---- Actions ----------------------------------------------------- */
if (($_SERVER['REQUEST_METHOD'] ?? 'GET') === 'POST') {
    if (!Security::verifyCsrf()) {
        $flash = ['bad', 'Session expired — please try again.'];
    } elseif ($route === null) {
        $flash = ['bad', 'Choose a route first.'];
    } else {
        try {
            Auth::requireAdmin('schedules.edit');
            $schedule   = Seats::scheduleFor($routeId, $date, $sidReq > 0 ? $sidReq : null);
            $scheduleId = (int) $schedule['id'];
            // The coach THIS departure runs — an extra bus may carry its own
            // layout (4 Sep 2026); the route's type for every ordinary row.
            $coach      = Seats::effectiveCoach($schedule, $route);
            $action     = (string) ($_POST['action'] ?? '');
            $seat       = strtoupper(Security::clean($_POST['seat'] ?? '', 10));
            // Display label for flash messages only; $seat itself stays canonical
            // for every Seats:: call below (the map is the sharing namespace).
            $seatLbl    = Seats::displayLabel($seat, $coach, 'sharing');

            // Block / unblock / release change the bus for EVERY seller, so they
            // are office work (30 Sep 2026): an agent sells and reseats only.
            if (in_array($action, ['block', 'unblock', 'release'], true) && Auth::isCounterAgent()) {
                throw new RuntimeException('Only office staff can block, unblock or release seats.');
            }
            if ($action === 'block') {
                Seats::blockSeat($scheduleId, $seat, (string) ($_POST['reason'] ?? ''), (int) $admin['id']);
                $flash = ['ok', 'Seat ' . $seatLbl . ' taken out of service.'];
            } elseif ($action === 'unblock') {
                Seats::unblockSeat($scheduleId, $seat, (int) $admin['id']);
                $flash = ['ok', 'Seat ' . $seatLbl . ' is back in service.'];
            } elseif ($action === 'release') {
                $n = Seats::adminReleaseHold($scheduleId, $seat, (int) $admin['id']);
                $flash = ['ok', $n ? ('Hold on ' . $seatLbl . ' released.') : ('No active hold on ' . $seatLbl . '.')];
            } elseif ($action === 'female') {
                // This writes the GLOBAL female_seats setting — it changes
                // every coach of this type on every future trip, not just the
                // one on screen. schedules.edit is authority over a trip, so
                // it is not enough here; a counter agent must not be able to
                // reshape company-wide seating policy from the seat map.
                Auth::requireAdmin('routes.edit');
                seatmap_toggle_female($coach, $seat, ($_POST['on'] ?? '1') === '1');
                $flash = ['ok', 'Female-preferred ' . (($_POST['on'] ?? '1') === '1' ? 'set on ' : 'cleared from ') . $seatLbl . '.'];
            } elseif ($action === 'counter') {
                $src   = (($admin['role'] ?? '') === 'agent') ? 'agent' : 'counter';
                $pnr   = seatmap_counter_book($route, $scheduleId, $date, $seat, $_POST, (int) $admin['id'], $src);
                $flash = ['ok', ucfirst($src) . ' booking ' . $pnr . ' created on seat ' . $seatLbl . '.'];
            } elseif ($action === 'transfer') {
                // Phase 6 — no transfers on completed/arrived trips.
                $tGate = TripStatus::editableFor($scheduleId);
                if (!($tGate['editable'] ?? false) && !Auth::isSuperadmin()) {
                    throw new RuntimeException('Trip is ' . ($tGate['label'] ?? 'closed') . ' — seat transfers are locked.');
                }
                $to    = strtoupper(Security::clean($_POST['to_seat'] ?? '', 10));
                $res   = Seats::transferSeat($scheduleId, $seat, $to, $coach, (int) $admin['id'], Security::clean($_POST['reason'] ?? '', 255));
                // transferSeat() re-minted the ticket and told the passenger (TicketSync
                // 'seat', after its commit); say what actually happened.
                $flash = ['ok', 'Moved ' . ($res['passenger'] ?: $res['pnr'])
                    . ' from ' . Seats::displayLabel((string) $res['from'], $coach, 'sharing')
                    . ' → ' . Seats::displayLabel((string) $res['to'], $coach, 'sharing')
                    . ' (' . $res['pnr'] . ').' . TicketSync::note(TicketSync::last())];
            } elseif ($action === 'assign_agent') {
                // Same rule and path as booking-view / Assign Agents: commission
                // follows the agent, cash stays with whoever collected it, logged.
                // 15 Oct 2026: Auth::mayReassignSeller() (super-admin or bookings.reassign).
                if (!Auth::mayReassignSeller()) {
                    throw new RuntimeException('Only a super-admin or manager can change the agent on a ticket.');
                }
                $agentId = (int) ($_POST['agent_id'] ?? 0);
                if (AgentWallet::agentCodeLabel($agentId) === ''
                    || !Database::exists("SELECT 1 FROM admins WHERE id = :i AND role = 'agent' AND is_active = 1", ['i' => $agentId])) {
                    throw new RuntimeException('Choose an agent.');
                }
                $picked = array_values(array_unique(array_filter(array_map(
                    static fn($x): string => strtoupper(Security::clean((string) $x, 10)),
                    (array) ($_POST['seats'] ?? [])
                ))));
                if ($picked === []) {
                    throw new RuntimeException('Select at least one booked seat.');
                }
                $params = ['sid' => $scheduleId];
                $in     = [];
                foreach ($picked as $i => $sn) { $in[] = ':s' . $i; $params['s' . $i] = $sn; }
                $rows = Database::fetchAll(
                    'SELECT DISTINCT b.* FROM booking_seats bs JOIN bookings b ON b.id = bs.booking_id
                      WHERE bs.schedule_id = :sid AND bs.released_at IS NULL AND bs.seat_no IN (' . implode(',', $in) . ')',
                    $params
                );
                // 2 Oct 2026: a ticket already credited to ANOTHER agent is not
                // taken by a bulk pick unless the operator ticked "move_owned"
                // (and saw the list in the confirm). On 1 Oct three of
                // SHG-0007's berths rode along with a pick for SHG-0006.
                $moveOwned = (string) ($_POST['move_owned'] ?? '') === '1';
                $moved = 0; $comm = 0.0; $skipped = [];
                foreach ($rows as $row) {
                    if ((int) ($row['sold_by_admin_id'] ?? 0) === $agentId) { continue; }
                    $holder = AgentWallet::heldByOtherAgent($row, $agentId);
                    if ($holder !== '' && !$moveOwned) {
                        $skipped[] = (string) $row['pnr'] . ' (' . $holder . ')';
                        continue;
                    }
                    $res = AgentWallet::reassignSeller($row, $agentId, (int) $admin['id']);
                    $moved++;
                    $comm += (float) $res['commission'];
                }
                $msg = $moved . ' ticket' . ($moved === 1 ? '' : 's') . ' → '
                    . AgentWallet::agentCodeLabel($agentId)
                    . ($comm > 0 ? ' · commission re-posted ' . inr($comm) : '') . '. Cash-in-hand is not moved.';
                if ($skipped !== []) {
                    $msg .= ' NOT moved — already another agent\'s ticket: ' . implode(', ', $skipped)
                          . '. To move those too, tick “also take tickets that belong to another agent”.';
                }
                $flash = [$skipped !== [] ? 'warn' : 'ok', $msg];
            } else {
                $flash = ['bad', 'Unknown action.'];
            }
        } catch (Throwable $e) {
            $flash = ['bad', $e->getMessage()];
        }
    }
}

/* ---- Load the map for display ------------------------------------ */
$coach       = $route ? (string) $route['coach_type'] : 'sleeper';
$scheduleId  = 0;
$map         = [];
$tripBookings = [];
$extraIds    = [];
$extraRows   = [];
$extraOpen   = [];
$extraMine   = static fn(array $xr): bool => false;
$dayBuses    = [];
$dayBusFill  = [];
if ($route !== null) {
    $schedule   = Seats::scheduleFor($routeId, $date, $sidReq > 0 ? $sidReq : null);
    $scheduleId = (int) $schedule['id'];
    $coach      = Seats::effectiveCoach($schedule, $route);   // this departure's own coach
    $map        = Seats::adminSeatMap($scheduleId, $coach);

    /* Extra seats EX1..EXn (8 Oct 2026): balcony / front-cabin passengers.
       Not berths, so adminSeatMap() does not draw them — listed here with
       the same privacy split (an agent sees only their own passengers). */
    $extraIds  = Seats::extraSeatIds();
    $extraRows = [];
    if ($extraIds !== []) {
        foreach (Database::fetchAll(
            "SELECT bs.seat_no, b.pnr, b.total_amount, b.fare_per_seat, b.sold_by_admin_id, b.source, b.status,
                    bp.full_name, bp.gender,
                    (SELECT COUNT(*) FROM booking_seats x WHERE x.booking_id = b.id AND x.released_at IS NULL) AS seats_in_booking
               FROM booking_seats bs
               JOIN bookings b ON b.id = bs.booking_id
               LEFT JOIN booking_passengers bp ON bp.booking_id = bs.booking_id AND bp.seat_no = bs.seat_no
              WHERE bs.schedule_id = :s AND bs.released_at IS NULL AND bs.seat_no LIKE 'EX%'",
            ['s' => $scheduleId]
        ) as $xr) {
            $extraRows[strtoupper((string) $xr['seat_no'])] = $xr;
        }
    }
    $extraHeld = array_map('strtoupper', array_map('strval', array_column(Database::fetchAll(
        "SELECT seat_no FROM seat_locks WHERE schedule_id = :s AND seat_no LIKE 'EX%' AND expires_at > NOW()",
        ['s' => $scheduleId]
    ), 'seat_no')));
    $extraOpen = array_values(array_filter($extraIds, static fn(string $x): bool => !isset($extraRows[$x]) && !in_array($x, $extraHeld, true)));
    $extraScope = Auth::bookingScopeAdminId();
    $extraMine  = static fn(array $xr): bool => $extraScope === null || (int) ($xr['sold_by_admin_id'] ?? 0) === $extraScope;

    /* Every bus on this route + date (2 Oct 2026). On 1 Oct the office ran
       the daily bus AND an extra one; this page only ever drew the daily bus
       unless you came in through the Bus Calendar with ?sid=, so the second
       coach — and every seat sold on it — was invisible from here. One tab
       per departure, each with its own fill. */
    $dayBuses = Database::fetchAll(
        "SELECT s.id, s.slot, s.status, COALESCE(b.bus_name, '') AS bus_name, COALESCE(b.bus_number, '') AS bus_number,
                COALESCE(s.dep_time_override, r.dep_time) AS dep_time
           FROM schedules s
           JOIN routes r ON r.id = s.route_id
           LEFT JOIN buses b ON b.id = COALESCE(s.bus_id, r.bus_id)
          WHERE s.route_id = :r AND s.travel_date = :d AND (s.status <> 'cancelled' OR s.id = :cur)
          ORDER BY s.slot, s.id",
        ['r' => $routeId, 'd' => $date, 'cur' => $scheduleId]
    );
    $dayBusFill = $dayBuses !== []
        ? Seats::occupiedBedsFor(array_map(static fn(array $x): int => (int) $x['id'], $dayBuses))
        : [];
    // An extra bus that ran empty on a past date (1 Oct: slot 2, nobody on it)
    // is noise in the tabs; a future empty extra stays so it can be sold.
    if ($date < todayISO()) {
        $dayBuses = array_values(array_filter($dayBuses, static fn(array $x): bool =>
            (int) $x['slot'] <= 1 || (int) $x['id'] === $scheduleId || (int) ($dayBusFill[(int) $x['id']] ?? 0) > 0));
    }

    /* Booking list for this trip — same query shape as trip-dashboard.php
       so the two screens tell the same story. Scoped like the seat map:
       a superadmin sees every booking, an agent only their own sales. */
    try {
        $tripBookings = Database::fetchAll(
            "SELECT DISTINCT b.pnr, b.status, b.total_amount, b.source, b.sold_by_admin_id,
                    b.contact_phone, b.is_cod, b.created_at, b.booking_mode,
                    GROUP_CONCAT(DISTINCT bs.seat_no ORDER BY bs.seat_no SEPARATOR ', ') AS seats,
                    (SELECT full_name FROM booking_passengers bp
                      WHERE bp.booking_id = b.id AND bp.is_primary = 1 LIMIT 1) AS passenger_name,
                    p.method AS pay_method, p.status AS pay_status
               FROM booking_seats bs
               JOIN bookings b ON b.id = bs.booking_id
               LEFT JOIN payments p ON p.booking_id = b.id
                    AND p.id = (SELECT MAX(p3.id) FROM payments p3 WHERE p3.booking_id = b.id)
              WHERE bs.schedule_id = :sid2 AND bs.released_at IS NULL
              GROUP BY b.id
              ORDER BY b.created_at ASC",
            ['sid2' => $scheduleId]
        );
    } catch (Throwable $e) {
        $tripBookings = [];
    }

    // Same privacy split as the seat map: a regular agent only sees their
    // own sales, a superadmin (scope null) sees every row on the trip.
    $scopeId = Auth::bookingScopeAdminId();
    if (Auth::deskScopeCode() !== null) {   // own1: a counter, its own desk's
        $tripBookings = array_values(array_filter($tripBookings, static fn(array $b): bool => CounterDesk::bookingVisible(null, (string) $b['pnr'])));
    }
    if ($scopeId !== null) {
        $tripBookings = array_values(array_filter(
            $tripBookings,
            static fn(array $b): bool => (int) ($b['sold_by_admin_id'] ?? 0) === $scopeId
        ));
    }
}
$femalePref = Settings::getArray('female_seats', seatmap_female_default())[$coach] ?? [];
$femalePref = array_map('strval', is_array($femalePref) ? $femalePref : []);

// SHG-### agent-code map for tooltips + the bookings-on-this-trip panel.
// Loaded once — every downstream use is an array lookup, never a query.
$agentCodes = Settings::getArray('agent_codes', []);

$counts = ['open' => 0, 'booked' => 0, 'held' => 0, 'blocked' => 0, 'staff' => 0];
foreach ($map as $s) { $counts[$s['status']] = ($counts[$s['status']] ?? 0) + 1; }
$openSeats   = array_values(array_filter(array_keys($map), static fn($s) => $map[$s]['status'] === 'open'));
$bookedSeats = array_values(array_filter(array_keys($map), static fn($s) => $map[$s]['status'] === 'booked'));

$csrf = Security::e(Security::csrfToken());
$k    = CSRF_TOKEN_NAME;
$canEdit = Auth::can('schedules.edit');
// Block / unblock / release hold: office staff only, never an agent (see the POST guard).
$canSeatOps = $canEdit && !Auth::isCounterAgent();
// Female-preferred is company-wide seating policy, not a property of this
// trip — so it needs routes.edit, which a counter agent does not hold. Kept
// separate from $canEdit so the control is hidden rather than 403-ing.
$canPolicy = Auth::can('routes.edit');

// Agents for "select seats → assign agent" (same rule as booking-view:
// Auth::mayReassignSeller - super-admin, or a manager since 15 Oct 2026).
$canAssign = Auth::mayReassignSeller();
$smAgents  = [];
if ($canAssign) {
    foreach (Database::fetchAll("SELECT id, username, full_name FROM admins WHERE role = 'agent' AND is_active = 1") as $a) {
        $lbl = AgentWallet::agentCodeLabel((int) $a['id']);
        if ($lbl !== '') {
            $smAgents[] = ['id' => (int) $a['id'], 'code' => $lbl, 'name' => (string) ($a['full_name'] ?: $a['username']), 'co' => AgentWallet::isCompanyCode($lbl)];
        }
    }
    usort($smAgents, static fn(array $x, array $y): int => strnatcmp($x['code'], $y['code']));
}
$smCompanyId = AgentWallet::resolveAgentCodeFromString(Settings::getString('company_agent_code', 'SHG-0001'));

/* ---- Visual map: one layout, both surfaces (unified 29 Aug 2026) --
 *
 * `Seats::layoutFor()` returns the same geometry the customer sees in
 * assets/js/06-results.js — decks[i].rows[j].{left,aisle,right} — so
 * admin and customer draw the SAME physical arrangement rather than the
 * old admin-only 2-column flat grid. Admin still overlays its own
 * decoration (data-pnr / agent code / block / release / transfer menu)
 * via seatmap_seat_div() below — that helper is untouched.
 *
 * 'sharing' is passed because the physical bus is a 72-berth coach; the
 * private mode is a customer preference that reserves pairs but sells
 * from the same L1..L36 / U1..U36 namespace. Admin sees the whole
 * coach at once; every berth a customer could book is on this map.
 */
$layout = Seats::layoutFor($coach, 'sharing');
$hasVisual = count($map) > 0 && !empty($layout['decks']);

/** Status → [label, bg, fg] pill colours. */
function seatmap_status_pill(string $status): string
{
    $map = [
        'open'    => ['Open',    '#e7f6ee', '#0a6b3b'],
        'booked'  => ['Booked',  '#e2ecfb', '#1c3b72'],
        'held'    => ['Held',    '#fff4d1', '#8a6d00'],
        'blocked' => ['Blocked', '#e7e7ea', '#333'],
        'staff'   => ['Emergency', '#fff176', '#5c4d00'],
    ];
    [$label, $bg, $fg] = $map[$status] ?? [ucfirst($status), '#eee', '#333'];
    return '<span class="pill" style="background:' . $bg . ';color:' . $fg . '">' . $label . '</span>';
}

/** Gender-lock → small badge, or '' for none. */
function seatmap_lock_badge(string $lock): string
{
    $m = [
        'female_only'   => ['#FCE7F1', '#B0165F', '♀ women-only'],
        'male_only'     => ['#E3EDFC', '#12408C', '♂ men-only'],
        'mixed_allowed' => ['#efeaff', '#5a3fb0', 'group'],
    ];
    if (!isset($m[$lock])) { return '<span class="muted">—</span>'; }
    [$bg, $fg, $t] = $m[$lock];
    return '<span class="pill" style="background:' . $bg . ';color:' . $fg . '">' . $t . '</span>';
}

/** Format the SHG-### code for one admin id, '' if none. */
function seatmap_agent_code(array $codes, ?int $adminId): string
{
    if ($adminId === null || $adminId <= 0 || !isset($codes[$adminId])) {
        return '';
    }
    return 'SHG-' . str_pad((string) $codes[$adminId], 4, '0', STR_PAD_LEFT);
}

/** 'co' for the company's own codes (1..agent_company_max_code, default 10), 'in' for individual agents. */
function seatmap_agent_band(string $code): string
{
    if (!preg_match('/(\d+)$/', $code, $m)) {
        return '';
    }
    return (int) $m[1] <= Settings::getInt('agent_company_max_code', 10) ? 'co' : 'in';
}

/** Source badge for the bookings panel — mirrors trip-dashboard.php. */
function seatmap_source_badge(string $source): string
{
    $map = [
        'web'     => ['Online',  'td-src-online'],
        'app'     => ['App',     'td-src-online'],
        'agent'   => ['Agent',   'td-src-agent'],
        'counter' => ['Counter', 'td-src-counter'],
        'admin'   => ['Admin',   'td-src-admin'],
    ];
    [$label, $cls] = $map[$source] ?? [ucfirst($source), 'td-src-online'];
    return '<span class="pill ' . $cls . '">' . Security::e($label) . '</span>';
}

/** Render one seat cell for the visual map. */
function seatmap_seat_div(array $s, array $femalePref, array $agentCodes, string $coach = 'sleeper'): string
{
    $sid    = $s['seat'];
    // Passenger-facing row-letter grid id (LA1/UA1). The whole admin map is the
    // physical/sharing namespace, so 'sharing' is the right mode here. data-seat
    // below stays the canonical $sid — every action posts and matches on that.
    $disp   = Seats::displayLabel((string) $sid, $coach, 'sharing');
    $status = (string) $s['status'];
    $cls    = 'seat seat-' . $status;
    if (in_array($sid, $femalePref, true)) {
        $cls .= ' seat-female';
    }

    // Tooltip — respects same privacy as table (mine vs. not-mine)
    $tip = $disp;
    switch ($status) {
        case 'open':    $tip .= ' · Available'; break;
        case 'booked':
            if (!empty($s['mine'])) {
                // "L4 · Bishal Sharma · SHG-027 (Rakesh Agent)"  — passenger
                // then the seller. For agent sales we prefer the SHG-###
                // code and unwrap the agent name from the channel; for web /
                // app / counter we just print the channel label as-is.
                $tip .= ' · ' . ($s['passenger'] ?? 'Booked');
                $code = (string) ($s['agentCode'] ?? '');
                if ($code === '' && !empty($s['soldById'])) {
                    $code = seatmap_agent_code($agentCodes, (int) $s['soldById']);
                }
                $channel = (string) ($s['channel'] ?? '');
                if (strncmp($channel, 'Agent:', 6) === 0) {
                    $agentName = trim(substr($channel, 6));
                    if ($code !== '') {
                        $tip .= ' · ' . $code . ($agentName !== '' ? ' (' . $agentName . ')' : '');
                    } elseif ($agentName !== '') {
                        $tip .= ' · ' . $agentName;
                    }
                } elseif ($channel !== '') {
                    $tip .= ' · ' . $channel;
                } elseif ($code !== '') {
                    $tip .= ' · ' . $code;
                }
            } else {
                $tip .= ' · Sold';
                if (!empty($s['gender'])) $tip .= ' · ' . $s['gender'];
            }
            break;
        case 'held':
            $until = !empty($s['holdUntil']) ? formatTime(substr((string) $s['holdUntil'], 11, 5)) : '';
            $tip  .= ' · Held' . ($until ? ' until ' . $until : '');
            break;
        case 'blocked': $tip .= ' · Out of service'; break;
        case 'staff':   $tip .= ' · Staff reserved'; break;
        default:        $tip .= ' · ' . ucfirst($status);
    }

    // Short label inside the seat cell
    $info = '';
    switch ($status) {
        case 'booked':
            if (!empty($s['mine']) && !empty($s['passenger'])) {
                $info = explode(' ', trim((string) $s['passenger']))[0];
            }
            break;
        case 'held':    $info = 'Held'; break;
        case 'blocked': $info = 'Off'; break;
        case 'staff':   $info = 'Staff'; break;
    }

    // Pickup short code (MSN, STV…) — precomputed by Seats::adminSeatMap via
    // Boarding::stopDisplay, never re-derived here: STOP_CODES lives in
    // includes/boarding.php and its one JS mirror, and admin pages do not load
    // that bundle. stopHue is the stop's position along the route, -1 = none.
    $stopCode = (string) ($s['stop'] ?? '');
    $stopHue  = (int) ($s['stopHue'] ?? -1);
    if ($stopCode !== '') {
        $tip .= ' · ' . $stopCode . (($s['stopName'] ?? '') !== '' ? ' (' . $s['stopName'] . ')' : '')
              . (($s['stopTime'] ?? null) !== null ? ' @ ' . $s['stopTime'] : '');
        if ($stopHue >= 0) {
            $cls .= ' stop-c' . ($stopHue % 8);
        }
    }

    $html  = '<div class="' . Security::e($cls) . '"';
    $html .= ' data-seat="' . Security::e($sid) . '"';
    // Display label for the JS poller/popover; data-seat stays canonical.
    $html .= ' data-seat-label="' . Security::e($disp) . '"';
    $html .= ' data-status="' . Security::e($status) . '"' . (!empty($s['twin']) ? ' data-twin="1"' : '');
    $html .= ' data-stop="' . Security::e($stopCode) . '"';
    // For the click-a-seat action menu: expose ownership + PNR, but ONLY for a
    // berth the viewer is allowed to see (their own sale, or superadmin). This
    // mirrors the table's privacy split — a counter agent never gets another
    // agent's PNR in the DOM, so data-mine=0 seats offer no passenger actions.
    if ($status === 'booked') {
        $mine = !empty($s['mine']);
        $html .= ' data-mine="' . ($mine ? '1' : '0') . '"';
        if ($mine && !empty($s['pnr'])) {
            $html .= ' data-pnr="' . Security::e((string) $s['pnr']) . '"';
            $agCode = (string) ($s['agentCode'] ?? '');
            if ($agCode === '' && !empty($s['soldById'])) {
                $agCode = seatmap_agent_code($agentCodes, (int) $s['soldById']);
            }
            $html .= ' data-agent="' . Security::e($agCode) . '"';
        }
    }
    // role/tabindex/aria-label: the cells were click-only <div>s carrying a
    // title, so the map could not be reached or read without a mouse, and an
    // open berth vs someone else's booked berth differed by hue alone. The
    // label repeats the tooltip, which already names the status and the stop.
    $html .= ' role="button" tabindex="0"';
    $html .= ' aria-label="' . Security::e($tip) . '"';
    $html .= ' title="' . Security::e($tip) . '">';
    $html .= '<span class="seat-no">' . Security::e($disp) . '</span>';
    // The pickup code sits directly under the seat number, deliberately larger
    // and heavier than the passenger name below it: at a stop the desk reads
    // "who gets on here", and that is this code, not the name.
    if ($stopCode !== '') {
        $html .= '<span class="seat-stop">' . Security::e($stopCode) . '</span>';
    }
    if ($info !== '') {
        $html .= '<span class="seat-info">' . Security::e($info) . '</span>';
    }
    if ($status === 'booked' && !empty($s['mine'])) {
        $agc = (string) ($s['agentCode'] ?? '');
        if ($agc === '' && !empty($s['soldById'])) {
            $agc = seatmap_agent_code($agentCodes, (int) $s['soldById']);
        }
        if ($agc !== '') {
            $html .= '<span class="seat-ag ag-' . seatmap_agent_band($agc) . '">' . Security::e(ltrim(preg_replace('/^SHG-?/', '', $agc) ?? '', '0')) . '</span>';
        }
    }
    $html .= '</div>';
    return $html;
}

admin_header('Seat Map · सिट नक्सा', 'seatmap');

?>
<style>
/* ── Visual seat map ────────────────────────────────────────────────── */
/* Grid columns match the number of decks (2 for sleeper, 1 for seater
   or any single-deck coach). auto-fit + minmax collapses to one column
   on narrow screens for free. */
.seatmap-visual{display:grid;grid-template-columns:repeat(auto-fit,minmax(320px,1fr));gap:20px;margin-bottom:22px}
.deck{background:var(--fl-bg,var(--card,#fff));border:1.5px solid var(--fl-line,var(--line,#e5e7eb));border-radius:16px;padding:12px}
.deck h3{margin:0 0 12px;font-size:15px}   /* colours: .floor-head (admin/_guard.php) */
/* Row-driven grid — one .seat-row-adm per physical row on the coach,
   mirroring what the customer sees. left seats | aisle | right seats. */
.deck-grid{display:flex;flex-direction:column;gap:6px}
.seat-row-adm{display:flex;align-items:stretch;gap:4px}
.seat-row-adm .seat-group{display:flex;gap:4px;flex:1 1 auto;min-width:0}
.seat-row-adm .seat-group .seat{flex:1 1 0;min-width:0}
.seat-row-adm .seat-group.right{justify-content:flex-end}
.seat-row-adm .aisle-adm{flex:0 0 16px;text-align:center;color:var(--fl,var(--mut,#666));font-size:11px;font-weight:800;
  display:flex;align-items:center;justify-content:center;user-select:none}
.seat{border:2px solid transparent;border-radius:11px;padding:8px 6px;text-align:center;cursor:pointer;
  position:relative;min-height:52px;display:flex;flex-direction:column;align-items:center;justify-content:center;
  transition:transform .1s,box-shadow .1s}
.seat:hover{transform:scale(1.05);box-shadow:0 2px 8px rgba(0,0,0,.15)}
.seat-no{font-weight:800;font-size:13px;font-family:ui-monospace,'Cascadia Code',Consolas,monospace}
.seat-info{font-size:10px;color:inherit;opacity:.8;overflow:hidden;text-overflow:ellipsis;white-space:nowrap;max-width:100%}
.seat{position:relative}
.seat-ag{position:absolute;top:2px;right:2px;min-width:16px;padding:0 3px;border-radius:8px;font-size:9px;font-weight:800;line-height:14px;text-align:center;color:#fff}
.seat-ag.ag-co{background:#7c3aed}
.seat-ag.ag-in{background:#ea580c}
.ag-key{display:inline-flex;align-items:center;gap:6px;margin-left:10px;font-size:12px}
.ag-key i{display:inline-block;width:14px;height:14px;border-radius:7px}
.seat:focus-visible{outline:3px solid #2563eb;outline-offset:2px}

/* ---- Pickup point: the SECOND channel ------------------------------------
   Status keeps the fill colour (the map's first job is still availability);
   the pickup adds a left stripe + a code chip, so a berth carries both facts
   at once and neither is told by hue alone. --stop-c is set by the .stop-cN
   classes below, whose N is the stop's POSITION ALONG THE ROUTE, so no two
   stops on one bus share a colour and the map reads in travel order. */
.seat-stop{font-size:11px;font-weight:800;letter-spacing:.4px;line-height:1.35;
  font-family:ui-monospace,'Cascadia Code',Consolas,monospace;
  padding:0 5px;border-radius:999px;margin-top:1px;max-width:100%;
  overflow:hidden;text-overflow:ellipsis;white-space:nowrap;
  background:var(--stop-c,transparent);color:var(--stop-ink,inherit)}
.seat[data-stop]:not([data-stop=""]){box-shadow:inset 4px 0 0 0 var(--stop-c,transparent)}
.seat[data-stop]:not([data-stop=""]).seat-female{box-shadow:inset 4px 0 0 0 var(--stop-c,transparent),inset 0 0 0 1px #f472b6}
/* Taller tile: seat id + code chip + name is three rows, and the code must not
   squeeze the name into an ellipsis on a ~50px-wide cell. */
.seat{min-height:64px}

/* Eight pickup hues, light. Chosen for hue separation AND for contrast against
   every status fill they sit on (they are chips + a stripe, never the fill). */
.stop-c0{--stop-c:#2563eb;--stop-ink:#fff}
.stop-c1{--stop-c:#7c3aed;--stop-ink:#fff}
.stop-c2{--stop-c:#0f766e;--stop-ink:#fff}
.stop-c3{--stop-c:#c2410c;--stop-ink:#fff}
.stop-c4{--stop-c:#be123c;--stop-ink:#fff}
.stop-c5{--stop-c:#4d7c0f;--stop-ink:#fff}
.stop-c6{--stop-c:#0369a1;--stop-ink:#fff}
.stop-c7{--stop-c:#a16207;--stop-ink:#fff}

/* Status colours (light) */
.seat-open{background:#e7f6ee;color:#0a6b3b;border-color:#a7d7b8}
.seat-booked{background:#fee2e2;color:#991b1b;border-color:#fca5a5}
.seat-held{background:#fef3c7;color:#92400e;border-color:#fcd34d}
.seat-blocked{background:#e5e7eb;color:#4b5563;border-color:#9ca3af}
.seat-staff{background:#fef9c3;color:#713f12;border-color:#fde047}
.seat-female{border-color:#f472b6!important;box-shadow:inset 0 0 0 1px #f472b6}

/* Status colours (dark — prefers-color-scheme) */
@media(prefers-color-scheme:dark){
  :root:not([data-theme="light"]) .seat-open{background:#064e3b;color:#6ee7b7;border-color:#065f46}
  :root:not([data-theme="light"]) .seat-booked{background:#7f1d1d;color:#fca5a5;border-color:#991b1b}
  :root:not([data-theme="light"]) .seat-held{background:#78350f;color:#fcd34d;border-color:#92400e}
  :root:not([data-theme="light"]) .seat-blocked{background:#1f2937;color:#9ca3af;border-color:#374151}
  :root:not([data-theme="light"]) .seat-staff{background:#422006;color:#fde047;border-color:#713f12}
  /* Pickup hues, dark — lightened so the chip reads on a dark status fill. */
  :root:not([data-theme="light"]) .stop-c0{--stop-c:#60a5fa;--stop-ink:#0b1220}
  :root:not([data-theme="light"]) .stop-c1{--stop-c:#c4b5fd;--stop-ink:#1b1035}
  :root:not([data-theme="light"]) .stop-c2{--stop-c:#5eead4;--stop-ink:#062723}
  :root:not([data-theme="light"]) .stop-c3{--stop-c:#fdba74;--stop-ink:#2b1206}
  :root:not([data-theme="light"]) .stop-c4{--stop-c:#fda4af;--stop-ink:#3b0715}
  :root:not([data-theme="light"]) .stop-c5{--stop-c:#bef264;--stop-ink:#1a2607}
  :root:not([data-theme="light"]) .stop-c6{--stop-c:#7dd3fc;--stop-ink:#04222f}
  :root:not([data-theme="light"]) .stop-c7{--stop-c:#fcd34d;--stop-ink:#2a1d03}
}
/* Status colours (dark — explicit toggle) */
[data-theme="dark"] .seat-open{background:#064e3b;color:#6ee7b7;border-color:#065f46}
[data-theme="dark"] .seat-booked{background:#7f1d1d;color:#fca5a5;border-color:#991b1b}
[data-theme="dark"] .seat-held{background:#78350f;color:#fcd34d;border-color:#92400e}
[data-theme="dark"] .seat-blocked{background:#1f2937;color:#9ca3af;border-color:#374151}
[data-theme="dark"] .seat-staff{background:#422006;color:#fde047;border-color:#713f12}
/* Pickup hues, dark — the live path: admin/_guard.php always stamps
   data-theme, so the media block above only fires if that inline script fails.
   Both copies must exist or dark mode is a silent half-fix. */
[data-theme="dark"] .stop-c0{--stop-c:#60a5fa;--stop-ink:#0b1220}
[data-theme="dark"] .stop-c1{--stop-c:#c4b5fd;--stop-ink:#1b1035}
[data-theme="dark"] .stop-c2{--stop-c:#5eead4;--stop-ink:#062723}
[data-theme="dark"] .stop-c3{--stop-c:#fdba74;--stop-ink:#2b1206}
[data-theme="dark"] .stop-c4{--stop-c:#fda4af;--stop-ink:#3b0715}
[data-theme="dark"] .stop-c5{--stop-c:#bef264;--stop-ink:#1a2607}
[data-theme="dark"] .stop-c6{--stop-c:#7dd3fc;--stop-ink:#04222f}
[data-theme="dark"] .stop-c7{--stop-c:#fcd34d;--stop-ink:#2a1d03}

/* Legend strip */
.seat-legend{display:flex;flex-wrap:wrap;gap:14px;margin:12px 0 22px;padding:0 4px}
.seat-legend span{display:inline-flex;align-items:center;gap:6px;font-size:13px;color:var(--ink,#374151)}
.seat-legend i{display:inline-block;width:16px;height:16px;border-radius:4px;flex-shrink:0;
  border:2px solid transparent}
/* Pickup key: one chip per stop on this route, in the same route order (and so
   the same hue) the tiles use. */
.stop-legend{display:flex;flex-wrap:wrap;gap:10px;align-items:center;margin:-10px 0 22px;padding:0 4px}
.stop-legend .sl-lab{font-size:12px;color:var(--mut,#6b7280);font-weight:600}
.stop-legend b{display:inline-flex;align-items:center;gap:5px;font-size:12px;font-weight:700;
  padding:2px 9px 2px 5px;border-radius:999px;border:1px solid var(--bd,#e5e7eb);color:var(--ink,#374151)}
.stop-legend b em{font-style:normal;font-family:ui-monospace,'Cascadia Code',Consolas,monospace;
  font-weight:800;font-size:11px;letter-spacing:.4px;padding:0 5px;border-radius:999px;
  background:var(--stop-c,transparent);color:var(--stop-ink,inherit)}

/* Table row highlight on click-to-scroll */
.seat-row-hl{background:#fff4d1!important;transition:background .4s}

/* Responsive: stack decks on narrow screens */
@media(max-width:820px){.seatmap-visual{grid-template-columns:1fr}}

/* ── Quick-actions tabs — one form visible at a time ─────────────── */
.qa-panel .qa-tabs{display:flex;flex-wrap:wrap;gap:6px;padding:12px 18px 0;border-bottom:1px solid var(--line,#e5e7eb)}
.qa-panel .qa-tab{background:transparent;border:1px solid transparent;border-bottom:none;
  border-radius:8px 8px 0 0;padding:8px 14px;font-weight:700;font-size:13px;
  color:var(--mut,#666);cursor:pointer;transition:background .12s,color .12s}
.qa-panel .qa-tab:hover{background:var(--head,#f5f5f7);color:var(--ink,#1f2937)}
.qa-panel .qa-tab[aria-selected="true"]{background:var(--card,#fff);border-color:var(--line,#e5e7eb);
  color:var(--ink,#1f2937);position:relative;top:1px}
.qa-panel .qa-tab-body{padding:16px 18px}
/* 14 Nov 2026 (staff 360px audit): the three tabs were 36px on a touch phone */
@media(max-width:820px) and (pointer:coarse){.qa-panel .qa-tab{min-height:44px}}
.qa-panel .qa-pane{display:flex;flex-direction:column;gap:8px;max-width:520px}

/* ── Bookings-on-this-trip panel ─────────────────────────────────── */
.sm-bookings{width:100%;border-collapse:collapse}
.sm-bookings th{font-size:11.5px;text-align:left;padding:8px 12px;border-bottom:2px solid var(--line,#e5e7eb);
                color:var(--mut,#666);text-transform:uppercase;letter-spacing:.04em;white-space:nowrap}
.sm-bookings td{padding:10px 12px;border-bottom:1px solid var(--line,#e5e7eb);font-size:13px;vertical-align:middle}
.sm-bookings tr:hover td{background:var(--head,#f5f5f7)}
/* Source badges — mirror trip-dashboard.php so both screens read the same. */
.td-src-online{background:#e2ecfb;color:#1c3b72}
.td-src-agent{background:#fff4d1;color:#8a6d00}
.td-src-counter{background:#ffe6c7;color:#7a4a00}
.td-src-admin{background:#f0e6ff;color:#5a3fb0}
:root[data-theme="dark"] .td-src-online{background:#1c3b72;color:#b8d4fb}
:root[data-theme="dark"] .td-src-agent{background:#4a3d00;color:#ffe28a}
:root[data-theme="dark"] .td-src-counter{background:#4a3200;color:#ffcc8a}
:root[data-theme="dark"] .td-src-admin{background:#2e1f5e;color:#d4bfff}

/* ── Click-a-seat action menu (popover) ──────────────────────────── */
.seat[data-seat]{-webkit-tap-highlight-color:transparent}
#seatMenuBackdrop{position:fixed;inset:0;z-index:60;background:rgba(0,0,0,.18);display:none}
#seatMenuBackdrop.on{display:block}
.seat-menu{position:fixed;z-index:61;min-width:210px;max-width:88vw;background:var(--card,#fff);
  border:1px solid var(--line,#e5e7eb);border-radius:14px;box-shadow:0 12px 40px rgba(0,0,0,.22);
  padding:8px;display:none}
.seat-menu.on{display:block}
.seat-menu .sm-head{display:flex;align-items:center;gap:8px;padding:6px 10px 8px;border-bottom:1px solid var(--line,#e5e7eb);margin-bottom:6px}
.seat-menu .sm-seat{font-family:ui-monospace,Consolas,monospace;font-weight:800;font-size:15px}
.seat-menu .sm-badge{font-size:11px;font-weight:700;padding:2px 9px;border-radius:999px;margin-left:auto}
.seat-menu button.sm-item,.seat-menu a.sm-item{display:flex;align-items:center;gap:10px;width:100%;
  text-align:left;background:none;border:0;border-radius:9px;padding:10px 12px;font-size:14px;font-weight:600;
  color:var(--ink,#1f2937);cursor:pointer;text-decoration:none;line-height:1.2}
.seat-menu .sm-item:hover{background:var(--hover,#eef2fa)}
.seat-menu .sm-item.sm-danger{color:#b02a2a}
.seat-menu .sm-item .sm-ic{width:20px;text-align:center;flex-shrink:0}
.seat-menu .sm-note{padding:8px 12px;font-size:14px;color:var(--mut,#666)}
@media(pointer:coarse){.seat-menu .sm-item{min-height:44px}}
.sm-dates{display:flex;gap:6px;overflow-x:auto;padding:4px 2px 10px;margin:0 0 6px;scroll-snap-type:x proximity;-webkit-overflow-scrolling:touch}
.sm-day{flex:0 0 auto;min-width:54px;display:flex;flex-direction:column;align-items:center;gap:1px;padding:6px 8px;border:1.5px solid var(--line,#dde3ee);border-radius:12px;background:var(--card,#fff);color:inherit;text-decoration:none;scroll-snap-align:start}
.sm-day b{font-size:18px;line-height:1.1}
.sm-day small{font-size:11px;opacity:.75}
.sm-day.past{opacity:.6}
.sm-day.on{background:#1b4fa0;border-color:#1b4fa0;color:#fff;opacity:1}
/* Buses on this date (2 Oct 2026) — one tab per departure on route + date. */
.sm-buses{display:flex;flex-wrap:wrap;align-items:center;gap:8px;margin:0 0 14px}
.sm-buses-lab{font-size:12.5px;font-weight:700;color:var(--mut,#666)}
.sm-bus{display:flex;flex-direction:column;gap:1px;padding:7px 12px;border:1.5px solid var(--line,#dde3ee);border-radius:12px;
  background:var(--card,#fff);color:inherit;text-decoration:none;min-width:120px}
.sm-bus b{font-size:13.5px}.sm-bus small{font-size:11.5px;opacity:.75}
.sm-bus.on{background:#0f766e;border-color:#0f766e;color:#fff}
.sm-bus.on small{opacity:.9}

/* Seat detail card inside the click-a-seat popover (2 Oct 2026). */
.seat-menu.has-detail{width:min(440px,94vw);max-width:94vw;max-height:86vh;overflow:auto}
/* Phone: stay clear of the bottom tab bar (it sits above the popover). */
@media(max-width:560px){.seat-menu.has-detail{max-height:calc(100vh - 120px);max-height:calc(100dvh - 120px)}}
.sd{padding:2px 4px 6px;font-size:13px;line-height:1.4}
.sd-load{padding:10px 12px;color:var(--mut,#666);font-size:12.5px}
.sd-top{display:flex;flex-wrap:wrap;align-items:center;gap:6px 10px;padding:4px 8px 8px}
.sd-pnr{font-family:ui-monospace,Consolas,monospace;font-weight:800;font-size:14px}
.sd-pax{list-style:none;margin:0 0 8px;padding:0 4px;display:flex;flex-direction:column;gap:3px}
.sd-pax li{display:flex;align-items:center;gap:8px;padding:5px 8px;border-radius:9px;background:var(--head,#f5f7fb)}
.sd-pax li.this{background:#fff4d1;outline:1.5px solid #f2c94c}
.sd-pax li.gone{opacity:.55;text-decoration:line-through}
.sd-pax .sd-seat{font-family:ui-monospace,Consolas,monospace;font-weight:800;min-width:34px}
.sd-pax .sd-nm{font-weight:700;flex:1;min-width:0;overflow:hidden;text-overflow:ellipsis}
.sd-pax .sd-gx{font-size:11.5px;opacity:.75;white-space:nowrap}
.sd-grid{display:grid;grid-template-columns:auto 1fr;gap:5px 10px;margin:0;padding:4px 8px}
.sd-grid dt{font-size:12px;color:var(--mut,#666);white-space:nowrap}
.sd-grid dd{margin:0;font-weight:600;min-width:0;overflow-wrap:anywhere}
.sd-grid dd small{font-weight:500;opacity:.75}
.sd-hist{margin:8px 4px 0;padding:6px 8px;border-top:1px solid var(--line,#e5e7eb);font-size:12px}
.sd-hist b{display:block;font-size:11px;text-transform:uppercase;letter-spacing:.04em;color:var(--mut,#666);margin-bottom:3px}
.sd-hist div{padding:2px 0}
.sd-links{display:flex;flex-wrap:wrap;gap:6px;padding:8px 6px 4px}
.sd-links a{display:inline-flex;align-items:center;gap:5px;padding:6px 10px;border-radius:9px;border:1px solid var(--line,#dde3ee);
  font-size:12.5px;font-weight:700;text-decoration:none;color:inherit;background:var(--card,#fff)}
.sd-links a:hover{background:var(--hover,#eef2fa)}
.sd-due{color:#b02a2a;font-weight:800}
[data-theme="dark"] .sd-pax li.this{background:#4a3d00;color:#ffe28a;outline-color:#8a6d00}
[data-theme="dark"] .sd-due{color:#fca5a5}
@media(prefers-color-scheme:dark){
  :root:not([data-theme="light"]) .sd-pax li.this{background:#4a3d00;color:#ffe28a;outline-color:#8a6d00}
  :root:not([data-theme="light"]) .sd-due{color:#fca5a5}
}
.sm-assign{display:flex;flex-wrap:wrap;align-items:center;gap:8px;margin:6px 0 10px}
.sm-assign select{min-width:220px}
.sm-owned{display:inline-flex;align-items:center;gap:6px;font-size:12.5px;font-weight:600;padding:4px 8px;border-radius:8px;background:var(--head,#f5f7fb)}
.sm-selecting .seat-booked{cursor:copy}
.sm-selecting .seat-booked[data-agent=""]{outline:2px dashed #d33;outline-offset:-3px}
.seat.sm-picked{box-shadow:0 0 0 3px #1b4fa0 inset,0 0 0 2px #fff;transform:scale(.96)}
/* 7 Nov 2026 — professional skin (owner: "cartoon jasto bhayo, professional look deu") */
.deck{border:1px solid var(--line);border-radius:12px;background:var(--card);padding:12px}
.deck h3,.floor-head{font-size:11.5px!important;font-weight:650!important;letter-spacing:.06em;text-transform:uppercase;color:var(--mut)!important;background:none!important;padding:0!important;margin:0 0 10px!important;border:0!important}
.seat{border-width:1px;border-radius:8px;min-height:58px;padding:6px 4px;transition:box-shadow .12s,border-color .12s}
.seat:hover{transform:none;box-shadow:0 0 0 2px rgba(29,79,163,.25)}
.seat-no{font-family:inherit;font-weight:650;font-size:12.5px;letter-spacing:.01em}
.seat-info{font-size:10.5px;opacity:.85}
.seat-open{background:#FFFFFF;color:#334155;border-color:#CBD5E1}
.seat-booked{background:#E8EEF9;color:#1E3A6E;border-color:#9DB5E3}
.seat-held{background:#FFF7E0;color:#7A4B00;border-color:#F2C14E}
.seat-blocked{background:repeating-linear-gradient(135deg,#F1F5F9 0 6px,#E2E8F0 6px 12px);color:#64748B;border-color:#CBD5E1}
.seat-staff{background:#F5F3FF;color:#5B21B6;border-color:#C4B5FD}
.seat-female{border-color:#EC4899!important;box-shadow:inset 0 0 0 1px #EC4899}
[data-theme="dark"] .seat-open{background:#0F1A2E;color:#CBD5E1;border-color:#334155}
[data-theme="dark"] .seat-booked{background:#1A2B4C;color:#BFD3F7;border-color:#3B5B95}
[data-theme="dark"] .seat-held{background:#3A2A06;color:#FCD34D;border-color:#8A6512}
[data-theme="dark"] .seat-blocked{background:repeating-linear-gradient(135deg,#111827 0 6px,#1F2937 6px 12px);color:#94A3B8;border-color:#374151}
[data-theme="dark"] .seat-staff{background:#241A42;color:#C4B5FD;border-color:#4C3A8A}
.seat-ag{border-radius:4px;font-size:9px}
.seat-ag.ag-co{background:#4338CA}.seat-ag.ag-in{background:#C2410C}
.seat-legend{gap:16px;font-size:12.5px}
.seat-legend span{font-size:12.5px;color:var(--mut)}
.seat-legend i{width:14px;height:14px;border-width:1px;border-radius:3px}
.sm-day{border-width:1px;border-radius:8px;min-width:52px}
.sm-day b{font-size:15px;font-weight:650}
.sm-day small{font-size:10.5px;text-transform:uppercase;letter-spacing:.04em}
.sm-day.on{background:var(--navy);border-color:var(--navy)}
.sm-bus{border-width:1px;border-radius:8px}
.sm-bus.on{background:var(--navy);border-color:var(--navy)}
.sm-buses-lab{font-weight:600}
.qa-panel .qa-tabs{gap:2px;padding:8px 16px 0}
.qa-panel .qa-tab{border:0!important;border-bottom:2px solid transparent!important;border-radius:0;padding:9px 12px;font-weight:600;background:none!important;top:0!important}
.qa-panel .qa-tab[aria-selected="true"]{color:var(--navy);border-bottom-color:var(--navy)!important}
[data-theme="dark"] .qa-panel .qa-tab[aria-selected="true"]{color:#9cc0ff;border-bottom-color:#9cc0ff!important}
.seat-menu{border-radius:12px}
.seat-menu .sm-item{font-weight:550;font-size:13.5px;padding:9px 12px}
.seat-menu .sm-item .sm-ic:empty{display:none}
.stop-legend b{border-radius:6px}
.sm-owned{border-radius:6px}
/* 5 Dec 2026 (mg3-p2): popover pass - Nepali-first labels, 14px text, 44px rows on every screen. */
.seat-menu .sm-item{font-size:14px;min-height:44px}
.qa-panel .qa-tab{font-size:14px}
/* Land back on the map after a seat action: the browser jumps to #smMap, clear of the sticky top bar. */
#smMap{scroll-margin-top:72px}
/* The result of a seat action, as a toast above the phone's bottom bar (POST only). */
.flash.sm-toast{position:fixed;left:12px;right:12px;bottom:calc(76px + env(safe-area-inset-bottom,0px));z-index:90;
  margin:0 auto;font-size:15px;min-height:48px;display:flex;align-items:center;box-shadow:0 10px 30px rgba(0,0,0,.22);cursor:pointer;
  max-width:640px;animation:none}
.flash.sm-toast.warn{background:#fff4d1;color:#7a4b00}
.flash.sm-toast.sm-toast-out{opacity:0}
@media (prefers-reduced-motion:no-preference){
  html:not([data-motion="reduced"]) .flash.sm-toast{transition:opacity .35s ease}
}
/* Tap-to-move: free seats outlined green while the office picks the new berth. */
.sm-moving .seat-open{outline:3px solid #16a34a;outline-offset:-2px}
@keyframes smMovePulse{0%,100%{outline-color:#16a34a}50%{outline-color:rgba(22,163,74,.35)}}
@media (prefers-reduced-motion:no-preference){
  html:not([data-motion="reduced"]) .sm-moving .seat-open{animation:smMovePulse 1.4s ease-in-out infinite}
}
.sm-move-bar{position:fixed;left:12px;right:12px;bottom:calc(76px + env(safe-area-inset-bottom,0px));z-index:91;
  max-width:640px;margin:0 auto;display:flex;flex-wrap:wrap;align-items:center;gap:8px;padding:10px 12px;border-radius:12px;
  background:#0f5132;color:#fff;box-shadow:0 10px 30px rgba(0,0,0,.25);font-size:15px;font-weight:700}
.sm-move-bar[hidden]{display:none}
.sm-move-bar .sm-move-msg{flex:1 1 180px;min-width:0}
.sm-move-bar button{min-height:48px;min-width:48px;padding:0 14px;border-radius:10px;border:1px solid rgba(255,255,255,.6);
  background:rgba(255,255,255,.12);color:#fff;font-size:14px;font-weight:700;cursor:pointer}
.sm-move-bar.sm-move-warn{background:#8a1f1f}
</style>
<?php

if ($flash !== null) {
    // 5 Dec 2026 (mg3-p2): after a popover seat action (#seatActForm, sm_from=map)
    // the page lands back on the map (#smMap), so the result shows as a toast above
    // the bottom bar instead of at the page top where nobody is looking. Every other
    // POST (counter booking with its PNR, Block/Transfer quick forms, table rows,
    // assign-agent with its skip list) and every GET flash keep their place at the top.
    $smToast = ($_SERVER['REQUEST_METHOD'] ?? 'GET') === 'POST'
        && (string) ($_POST['sm_from'] ?? '') === 'map';
    echo '<div class="flash ' . Security::e((string) $flash[0])
        . ($smToast ? ' sm-toast" role="status" aria-live="polite" id="smToast" data-kind="' . Security::e((string) $flash[0]) . '"' : '"')
        . '>' . Security::e($flash[1]) . '</div>';
    if ($flash[0] === 'ok') { require_once INCLUDE_PATH . '/ticketactions.php'; echo TicketActions::tellLast(); }   // tix1
}
// Live sync (2 Oct 2026): the tiles already repaint every 15 s; the tables
// below (bookings on this trip, all seats, the quick-action seat lists) are
// server-drawn, so a change made elsewhere — another desk, an agent, the
// office — raises a Refresh pill instead of leaving them quietly stale.
if ($route !== null && $scheduleId > 0) {
    echo LiveSync::anchor('sched:' . $scheduleId, 'pill');
}
?>
<form method="get" class="toolbar">
  <label>Bus / route
    <select name="route" onchange="this.form.submit()">
      <?php foreach ($routes as $r): ?>
        <option value="<?= (int) $r['id'] ?>" <?= (int) $r['id'] === $routeId ? 'selected' : '' ?>>
          <?= Security::e($r['route_code'] . ' · ' . $r['from_city'] . ' → ' . $r['to_city'] . ' (' . ucfirst((string) $r['coach_type']) . ')') ?>
          <?= (int) $r['is_active'] === 1 ? '' : ' — inactive' ?>
        </option>
      <?php endforeach; ?>
    </select>
  </label>
  <label>Date <input type="date" name="date" value="<?= Security::e($date) ?>" onchange="this.form.submit()"></label>
  <button class="btn ghost" type="submit">Load</button>
  <?php if (Auth::bookingScopeAdminId() === null): ?>
  <a class="btn ghost" href="/admin/chalan.php?<?= Security::e(http_build_query(array_filter(['sid' => $sidReq > 0 ? $sidReq : null, 'date' => $date]))) ?>" title="Bus chalan — the seat picture and the Nepali waybill: preview, PDF / PNG, WhatsApp">Bus Chalan</a>
  <?php endif; ?>
</form>
<?php
/* Date strip like the home page: tap a day instead of opening the picker.
   Three days back (late/paper tickets) and 26 ahead; the date box above
   still reaches any other day. */
$smToday = todayISO();
?>
<nav class="sm-dates" aria-label="Journey date">
  <?php for ($i = -3; $i <= 26; $i++):
      $d  = addDaysISO($smToday, $i);
      $ts = strtotime($d);
      $on = $d === $date; ?>
    <a class="sm-day<?= $on ? ' on' : '' ?><?= $i < 0 ? ' past' : '' ?>" href="?<?= Security::e(http_build_query(['route' => $routeId, 'date' => $d])) ?>"<?= $on ? ' aria-current="date"' : '' ?>>
      <small><?= $i === 0 ? 'Today' : ($i === 1 ? 'Tmrw' : date('D', $ts)) ?></small>
      <b><?= date('j', $ts) ?></b>
      <small><?= date('M', $ts) ?></small>
    </a>
  <?php endfor; ?>
</nav>
<?php if (count($dayBuses) > 1): ?>
<nav class="sm-buses" aria-label="Buses on this date">
  <span class="sm-buses-lab"><?= count($dayBuses) ?> buses this date · यो दिन <?= count($dayBuses) ?> वटा बस:</span>
  <?php foreach ($dayBuses as $dbus):
      $dbId = (int) $dbus['id'];
      $dbOn = $dbId === $scheduleId;
      $dbNm = trim((string) $dbus['bus_number']) !== '' ? (string) $dbus['bus_number'] : (string) $dbus['bus_name']; ?>
    <a class="sm-bus<?= $dbOn ? ' on' : '' ?>" href="?<?= Security::e(http_build_query(['route' => $routeId, 'date' => $date, 'sid' => $dbId])) ?>"<?= $dbOn ? ' aria-current="page"' : '' ?>>
      <b>Bus <?= (int) $dbus['slot'] ?><?= $dbNm !== '' ? ' · ' . Security::e($dbNm) : '' ?></b>
      <small><?= (int) ($dayBusFill[$dbId] ?? 0) ?> sold · <?= Security::e(formatTime($dbus['dep_time'] ?? null)) ?><?= (string) $dbus['status'] === 'cancelled' ? ' · cancelled' : '' ?></small>
    </a>
  <?php endforeach; ?>
</nav>
<?php endif; ?>

<?php if ($route === null): ?>
  <div class="panel"><h2>No route selected</h2></div>
<?php else: ?>

<div class="cards">
  <div class="card"><div class="k">Open</div><div class="v" id="count-open"><?= $counts['open'] ?></div></div>
  <div class="card"><div class="k">Booked</div><div class="v" id="count-booked"><?= $counts['booked'] ?></div></div>
  <div class="card"><div class="k">Held</div><div class="v" id="count-held"><?= $counts['held'] ?></div></div>
  <div class="card"><div class="k">Out of service</div><div class="v" id="count-blocked"><?= $counts['blocked'] ?></div></div>
  <?php if (($counts['staff'] ?? 0) > 0): ?>
  <div class="card"><div class="k">Staff reserved</div><div class="v" id="count-staff"><?= $counts['staff'] ?></div></div>
  <?php endif; ?>
</div>

<?php if ($hasVisual && $canAssign && $smAgents !== []): ?>
<form method="post" class="sm-assign" id="smAssign">
  <input type="hidden" name="<?= $k ?>" value="<?= $csrf ?>">
  <input type="hidden" name="route" value="<?= $routeId ?>">
  <input type="hidden" name="date" value="<?= Security::e($date) ?>">
  <?php if ($sidReq > 0): ?><input type="hidden" name="sid" value="<?= $sidReq ?>"><?php endif; ?>
  <input type="hidden" name="action" value="assign_agent">
  <button type="button" class="btn" id="smSelToggle">Select seats · एजेन्ट लगाउने</button>
  <span class="sm-assign-tools" hidden>
    <button type="button" class="btn ghost btn-sm" id="smSelNoAgent">Without agent</button>
    <button type="button" class="btn ghost btn-sm" id="smSelAll">All booked</button>
    <button type="button" class="btn ghost btn-sm" id="smSelClear">Clear</button>
    <b id="smSelCount">0 seats</b> →
    <select name="agent_id" id="smAgent">
      <option value="">— choose agent —</option>
      <?php foreach ($smAgents as $ag): ?>
        <option value="<?= $ag['id'] ?>" data-code="<?= Security::e($ag['code']) ?>"><?= Security::e(($ag['co'] ? '' : '') . $ag['code'] . ' · ' . $ag['name'] . ($ag['id'] === $smCompanyId ? ' (company / Other)' : '')) ?></option>
      <?php endforeach; ?>
    </select>
    <label class="sm-owned" title="Off: seats that already carry another agent's code are skipped, so a pick for one agent can never quietly take another agent's passengers (and commission).">
      <input type="checkbox" name="move_owned" value="1" id="smMoveOwned"> also take tickets that belong to another agent · अर्को एजेन्टको टिकट पनि सार्ने
    </label>
    <button type="submit" class="btn btn-ok" id="smAssignGo">Assign</button>
  </span>
  <span class="muted sm-assign-hint" hidden>Tap booked seats to select them. Red dashed = no agent yet. A seat that already shows another agent's number is skipped unless you tick “also take…”. Commission moves; cash stays with the collector.</span>
</form>
<?php endif; ?>
<?php if ($hasVisual): ?>
<div class="seatmap-visual" id="smMap">
  <?php foreach ($layout['decks'] as $deck):
    // Per-deck seat-id range for the header (e.g. "L1–L36") — computed
    // from the layout's own seatIds rather than hard-coded, so a coach
    // with a non-72 layout labels itself honestly.
    $deckSeats = [];
    foreach ($deck['rows'] as $rw) {
        foreach (array_merge($rw['left'] ?? [], $rw['right'] ?? []) as $s) { $deckSeats[] = $s; }
    }
    $rangeLabel = $deckSeats !== []
        ? (in_array($deck['key'], ['L', 'U'], true) ? Seats::floorRange((string) $deck['key'], $coach)   // 6 Nov 2026: A1–F6 / A7–F12
           : Seats::displayLabel((string) $deckSeats[0], $coach, 'sharing') . '–' . Seats::displayLabel((string) end($deckSeats), $coach, 'sharing'))
        : '';
    $deckIcon = '';
    // Lower Floor (1F) blue / Upper Floor (2F) green — .floor-* in admin/_guard.php.
    $floorCls = in_array($deck['key'], ['L', 'U'], true) ? ' floor-' . $deck['key'] : '';
  ?>
    <div class="deck<?= $floorCls ?>">
      <h3 class="floor-head"><?= $deckIcon ?><?= Security::e((string) $deck['label']) ?><?php if ($rangeLabel !== ''): ?><span class="fh-range"><?= Security::e($rangeLabel) ?></span><?php endif; ?></h3>
      <div class="deck-grid">
        <?php foreach ($deck['rows'] as $row): ?>
          <?php [$g1, $g2] = Seats::rowGroups($row, $layout);   // 6 Nov 2026: single column drawn first (left) ?>
          <div class="seat-row-adm">
            <div class="seat-group left g-<?= Security::e($g1[1]) ?>">
              <?php foreach ($g1[0] as $sid): if (isset($map[$sid])) echo seatmap_seat_div($map[$sid], $femalePref, $agentCodes, $coach); endforeach; ?>
            </div>
            <?php if (!empty($row['aisle'])): ?>
              <span class="aisle-adm" title="Aisle · <?= Security::e((string) ($row['label'] ?? '')) ?>"><?= $coach === 'sleeper' ? Security::e(trim(str_replace('Row', '', (string) ($row['label'] ?? '')))) : '·' ?></span>
            <?php endif; ?>
            <div class="seat-group right g-<?= Security::e($g2[1]) ?>">
              <?php foreach ($g2[0] as $sid): if (isset($map[$sid])) echo seatmap_seat_div($map[$sid], $femalePref, $agentCodes, $coach); endforeach; ?>
            </div>
          </div>
        <?php endforeach; ?>
      </div>
    </div>
  <?php endforeach; ?>
</div>
<div class="seat-legend">
  <?php /* The swatches now reuse the CELL classes instead of repeating their
           light hex inline. That was a real divergence: the cells have dark
           rules and the legend did not, so in dark mode every seat turned dark
           green/red while the key stayed pastel and no longer matched the map
           it explains. Sharing the class means it can never drift again. The
           glyphs also separate Held from Emergency, which are near-identical
           yellows that the swatches alone could not distinguish. */ ?>
  <span><i class="seat-open"></i> Available</span>
  <span><i class="seat-booked"></i> Booked</span>
  <span><i class="seat-held"></i> Held</span>
  <span><i class="seat-blocked"></i> Blocked</span>
  <span><i class="seat-staff"></i> Emergency</span>
  <span><i class="seat-female"></i> Female pref.</span>
  <span class="ag-key"><i style="background:#7c3aed"></i> Company agent (SHG 1–<?= (int) Settings::getInt('agent_company_max_code', 10) ?>)</span>
  <span class="ag-key"><i style="background:#ea580c"></i> Individual agent</span>
</div>
<?php
/* Pickup key. Built with the SAME walk Seats::adminSeatMap uses to assign
   stopHue — stopsFor() order, deduped by townKey, first occurrence wins — so
   the chip colour here is guaranteed to be the chip colour on the tiles. If
   the two ever drift, the legend starts lying, which is worse than no legend. */
$legendStops = [];
if ($routeId > 0) {
    foreach (Boarding::allStopsFor($routeId, 'boarding') as $i => $st) {   // ON + OFF, same walk as Seats::adminSeatMap
        $key = Boarding::townKey((string) ($st['name'] ?? ''));
        if ($key === '' || isset($legendStops[$key])) {
            continue;
        }
        $d = Boarding::stopDisplay((string) ($st['name'] ?? ''));
        $legendStops[$key] = [
            'code' => $d['code'],
            'name' => $d['name'] !== '' ? $d['name'] : (string) ($st['name'] ?? ''),
            'hue'  => $i % 8,
        ];
    }
}
if ($legendStops !== []): ?>
<div class="stop-legend">
  <span class="sl-lab">Pickup:</span>
  <?php foreach ($legendStops as $ls): ?>
    <b class="stop-c<?= (int) $ls['hue'] ?>"><em><?= Security::e($ls['code']) ?></em><?= Security::e($ls['name']) ?></b>
  <?php endforeach; ?>
  <span class="sl-lab">&mdash; shown on each sold berth, with a matching left stripe</span>
</div>
<?php endif; ?>
<?php endif; ?>

<?php if ($canEdit): ?>
<div class="panel qa-panel">
  <h2>Quick actions · <?= Security::e($route['from_city'] . ' → ' . $route['to_city']) ?> · <?= Security::e(formatDate($date)) ?></h2>
  <?php /* Tabbed layout — 3 forms sit side-by-side but only one is visible
           at a time so the counter agent isn't looking at nine controls
           when they only need three. Default = Counter booking (most used).
           Fields, names and action values are unchanged. */ ?>
  <div class="qa-tabs" role="tablist">
    <button type="button" class="qa-tab"        data-qa-tab="counter"  role="tab" aria-selected="true">टिकट काट्ने · Counter</button>
    <?php if ($canSeatOps): ?>
    <button type="button" class="qa-tab"        data-qa-tab="block"    role="tab" aria-selected="false">सिट बन्द · Block</button>
    <?php endif; ?>
    <button type="button" class="qa-tab"        data-qa-tab="transfer" role="tab" aria-selected="false">सिट सार्ने · Transfer</button>
  </div>
  <div class="qa-tab-body">

    <form method="post" data-qa-pane="counter" class="qa-pane">
      <input type="hidden" name="<?= $k ?>" value="<?= $csrf ?>">
      <input type="hidden" name="route" value="<?= $routeId ?>"><input type="hidden" name="date" value="<?= Security::e($date) ?>">
      <a class="btn" style="margin-bottom:8px" href="/index.php?<?= Security::e(http_build_query(array_filter(['counter' => 1, 'from' => (string) ($route['from_city'] ?? ''), 'to' => (string) ($route['to_city'] ?? ''), 'date' => $date, 'sid' => $sidReq > 0 ? $sidReq : null]))) ?>#/" title="Several seats, passenger details, UPI/cash received — the same seat map customers use">Sell several seats in the app →</a>
      <b>Counter booking (walk-in / cash)</b>
      <select name="seat" id="counterSeatSel" required>
        <option value="">Choose an open seat…</option>
        <?php foreach ($openSeats as $s): ?><option value="<?= Security::e($s) ?>"><?= Security::e(Seats::displayLabel((string) $s, $coach, 'sharing')) ?></option><?php endforeach; ?>
        <?php if ($extraOpen !== []): ?><optgroup label="Extra seats (balcony / front cabin)">
          <?php foreach ($extraOpen as $s): ?><option value="<?= Security::e($s) ?>"><?= Security::e($s) ?> · extra</option><?php endforeach; ?>
        </optgroup><?php endif; ?>
      </select>
      <input type="text" name="pax_name" placeholder="Passenger name" maxlength="120" required>
      <div style="display:flex;gap:8px">
        <select name="pax_gender" style="flex:1"><option value="">Gender…</option><option>Male</option><option>Female</option><option>Other</option></select>
        <input type="text" name="pax_phone" placeholder="Phone (optional)" maxlength="15" style="flex:1">
      </div>
      <div style="display:flex;gap:8px" title="Discount off the base fare — capped by counter_max_discount_pct">
        <input type="number" name="discount_value" placeholder="Discount (optional)" min="0" step="1" style="flex:1">
        <select name="discount_type" style="flex:1"><option value="flat">₹ Fixed</option><option value="percent">% Percent</option></select>
      </div>
      <button class="btn ok" type="submit" name="action" value="counter" onclick="return confirm('Create a confirmed booking for this seat?')">Book seat</button>
      <span class="muted" style="font-size:12px">Runs the same availability + shared-cabin gender checks as online booking.</span>
    </form>

    <?php if ($canSeatOps): ?>
    <form method="post" data-qa-pane="block" class="qa-pane" hidden>
      <input type="hidden" name="<?= $k ?>" value="<?= $csrf ?>">
      <input type="hidden" name="route" value="<?= $routeId ?>"><input type="hidden" name="date" value="<?= Security::e($date) ?>">
      <b>Take a seat out of service</b>
      <select name="seat" required>
        <option value="">Choose an open seat…</option>
        <?php foreach ($openSeats as $s): ?><option value="<?= Security::e($s) ?>"><?= Security::e(Seats::displayLabel((string) $s, $coach, 'sharing')) ?></option><?php endforeach; ?>
      </select>
      <input type="text" name="reason" placeholder="Reason (e.g. broken berth)" maxlength="191">
      <button class="btn bad" type="submit" name="action" value="block" onclick="return confirm('Take this seat out of service?')">Block seat</button>
    </form>
    <?php endif; ?>

    <form method="post" data-qa-pane="transfer" class="qa-pane" hidden>
      <input type="hidden" name="<?= $k ?>" value="<?= $csrf ?>">
      <input type="hidden" name="route" value="<?= $routeId ?>"><input type="hidden" name="date" value="<?= Security::e($date) ?>">
      <b>Transfer / reseat a passenger</b>
      <select name="seat" required>
        <option value="">From booked seat…</option>
        <?php /* 31 Oct 2026: an agent sees only the seats it sold here (transferSeat refuses the rest anyway) */
        $tfOwnOnly = Auth::bookingScopeAdminId() !== null;
        foreach ($bookedSeats as $s): if ($tfOwnOnly && empty($map[$s]['mine'])) { continue; } ?><option value="<?= Security::e($s) ?>"><?= Security::e(Seats::displayLabel((string) $s, $coach, 'sharing')) ?><?= !empty($map[$s]['passenger']) ? ' · ' . Security::e((string) $map[$s]['passenger']) : '' ?></option><?php endforeach; ?>
        <?php foreach ($extraRows as $s => $xr): if (!$extraMine($xr)) { continue; } ?><option value="<?= Security::e($s) ?>"><?= Security::e($s) ?> · extra · <?= Security::e((string) ($xr['full_name'] ?? '')) ?></option><?php endforeach; ?>
      </select>
      <select name="to_seat" required>
        <option value="">To open seat…</option>
        <?php foreach ($openSeats as $s): ?><option value="<?= Security::e($s) ?>"><?= Security::e(Seats::displayLabel((string) $s, $coach, 'sharing')) ?></option><?php endforeach; ?>
        <?php if ($extraOpen !== []): ?><optgroup label="Extra seats">
          <?php foreach ($extraOpen as $s): ?><option value="<?= Security::e($s) ?>"><?= Security::e($s) ?> · extra</option><?php endforeach; ?>
        </optgroup><?php endif; ?>
      </select>
      <button class="btn" type="submit" name="action" value="transfer" onclick="return confirm('Move this passenger to the new seat?')">Transfer seat</button>
      <span class="muted" style="font-size:12px">Same-trip reseat — no duplicate booking; the shared-cabin gender rule still applies.</span>
    </form>

  </div>
</div>
<?php endif; ?>

<?php if ($extraIds !== []): ?>
<div class="panel">
  <h2>Extra seats · <?= count($extraRows) ?>/<?= count($extraIds) ?> sold
    <span class="muted" style="font-size:12px;font-weight:400">balcony · front cabin · अगाडि केबिन / बालकोनी — not counted in the berth fill</span></h2>
  <div style="display:grid;grid-template-columns:repeat(auto-fill,minmax(150px,1fr));gap:8px">
    <?php foreach ($extraIds as $x):
        $xr = $extraRows[$x] ?? null;
        $held = $xr === null && in_array($x, $extraHeld ?? [], true); ?>
      <div style="border:1px solid var(--line,#d6deea);border-radius:10px;padding:8px;font-size:12.5px;<?= $xr !== null ? 'background:rgba(220,38,38,.07)' : ($held ? 'background:rgba(234,179,8,.10)' : 'background:rgba(16,185,129,.07)') ?>">
        <b><?= Security::e($x) ?></b>
        <?php if ($xr === null): ?>
          · <?= $held ? 'held' : 'free' ?>
        <?php elseif ($extraMine($xr)): ?>
          · <?= Security::e((string) ($xr['full_name'] ?? '')) ?><br>
          <a href="/admin/booking-view.php?pnr=<?= urlencode((string) $xr['pnr']) ?>"><?= Security::e((string) $xr['pnr']) ?></a> · <?= Security::e(inr(round((float) ($xr['total_amount'] ?? 0) / max(1, (int) ($xr['seats_in_booking'] ?? 1)), 2))) ?>
        <?php else: ?>
          · booked
        <?php endif; ?>
      </div>
    <?php endforeach; ?>
  </div>
  <p class="muted" style="font-size:12px;margin:8px 0 0">Sell from <b>Counter booking</b> above (choose an EX seat) or in the app's counter mode. Move a passenger to a real berth with <b>Transfer</b> when one frees up. Report: <a href="/admin/extra-seats.php">Extra seats register →</a></p>
</div>
<?php endif; ?>

<?php if ($tripBookings !== []): ?>
<div class="panel">
  <h2>Bookings on this trip · <?= count($tripBookings) ?></h2>
  <div style="overflow-x:auto">
  <table class="sm-bookings">
    <thead><tr>
      <th>PNR</th><th>Passenger</th><th>Seats</th><th>Amount</th><th>Source</th><th>Agent</th><th>Status</th>
    </tr></thead>
    <tbody>
    <?php foreach ($tripBookings as $bk):
      $soldBy   = (int) ($bk['sold_by_admin_id'] ?? 0);
      $code     = seatmap_agent_code($agentCodes, $soldBy > 0 ? $soldBy : null);
      $bkSource = strtolower((string) ($bk['source'] ?? 'web'));
    ?>
      <tr>
        <td><a href="<?= $base ?>/admin/booking-view.php?pnr=<?= urlencode((string) $bk['pnr']) ?>" class="mono"><?= Security::e((string) $bk['pnr']) ?></a></td>
        <td><?= Security::e((string) ($bk['passenger_name'] ?? '—')) ?></td>
        <td class="mono"><?php
          // Each booking's seats are stored in ITS OWN mode, so a private cabin
          // sold as "L3" relabels with the private 3-across grid, not sharing.
          $bkSeats = array_values(array_filter(array_map('trim', explode(',', (string) ($bk['seats'] ?? '')))));
          echo $bkSeats === []
              ? '—'
              : Security::e(Seats::displayLabels($bkSeats, $coach, (string) ($bk['booking_mode'] ?? 'sharing'), ', '));
        ?></td>
        <td><?= Security::e(inr((float) ($bk['total_amount'] ?? 0))) ?>
          <?php if ((int) ($bk['is_cod'] ?? 0) === 1): ?>
            <span class="pill" style="background:#ffe6c7;color:#7a4a00;font-size:10px;padding:1px 6px;margin-left:4px">COD</span>
          <?php endif; ?>
        </td>
        <td><?= seatmap_source_badge($bkSource) ?></td>
        <td class="mono"><?= $code !== '' ? Security::e($code) : '<span class="muted">—</span>' ?></td>
        <td><?= admin_pill((string) ($bk['status'] ?? 'pending')) ?></td>
      </tr>
    <?php endforeach; ?>
    </tbody>
  </table>
  </div>
</div>
<?php endif; ?>

<div class="panel">
  <h2>All seats · <?= count($map) ?> berths</h2>
  <table>
    <thead><tr>
      <th>Seat</th><th>Cabin</th><th>Status</th><th>Booked by</th><th>Agent</th><th>Cabin rule</th><th>Female&nbsp;pref</th><th>Actions</th>
    </tr></thead>
    <tbody>
    <?php foreach ($map as $s):
      $seat = $s['seat'];
      $isFem = in_array($seat, $femalePref, true);
    ?>
      <tr data-seat="<?= Security::e($seat) ?>">
        <td class="mono"><strong><?= Security::e(Seats::displayLabel((string) $seat, $coach, 'sharing')) ?></strong><div class="muted"><?= Security::e(Seats::label($seat)) ?></div></td>
        <td class="mono muted"><?= Security::e((string) $s['unit']) ?></td>
        <td><?= seatmap_status_pill((string) $s['status']) ?></td>
        <td>
          <?php if ($s['status'] === 'booked' && empty($s['mine'])): ?>
            <?php /* Sold by someone else — an agent sees that the berth is
                      gone, and its gender so the cabin rule still works, but
                      never the passenger or the reference. */ ?>
            <span class="muted">Sold<?php if (!empty($s['gender'])): ?> · <?= Security::e((string) $s['gender']) ?><?php endif; ?></span>
          <?php elseif ($s['status'] === 'booked'): ?>
            <a href="<?= $base ?>/admin/booking-view.php?pnr=<?= urlencode((string) $s['pnr']) ?>" class="mono"><?= Security::e((string) $s['pnr']) ?></a>
            <div class="muted">
              <?= Security::e((string) ($s['passenger'] ?? '—')) ?>
              <?php if (!empty($s['gender'])): ?> · <?= Security::e((string) $s['gender']) ?><?php endif; ?>
              <?php if (!empty($s['channel'])): ?> · <?= Security::e((string) $s['channel']) ?><?php endif; ?>
            </div>
          <?php elseif ($s['status'] === 'held'): ?>
            <span class="muted">Held until <?= Security::e(formatTime(substr((string) $s['holdUntil'], 11, 5))) ?: Security::e((string) $s['holdUntil']) ?></span>
          <?php elseif ($s['status'] === 'blocked'): ?>
            <span class="muted">Out of service</span>
          <?php elseif ($s['status'] === 'staff'): ?>
            <span class="muted">Staff / Emergency reserved<?= Auth::isSuperadmin() ? ' · Super-admin may override' : ' · locked' ?></span>
          <?php else: ?>
            <span class="muted">—</span>
          <?php endif; ?>
        </td>
        <td>
          <?php if ($s['status'] === 'booked' && !empty($s['mine'])):
            $code = (string) ($s['agentCode'] ?? '');
            if ($code === '' && !empty($s['soldById'])) {
                $code = seatmap_agent_code($agentCodes, (int) $s['soldById']);
            }
            $channel = (string) ($s['channel'] ?? '');
            $agentName = '';
            if (strncmp($channel, 'Agent:', 6) === 0) {
                $agentName = trim(substr($channel, 6));
            }
          ?>
            <?php if ($code !== ''): ?>
              <span class="mono"><?= Security::e($code) ?></span>
              <?php if ($agentName !== ''): ?><div class="muted"><?= Security::e($agentName) ?></div><?php endif; ?>
            <?php elseif ($channel !== ''): ?>
              <span class="muted"><?= Security::e($channel) ?></span>
            <?php else: ?>
              <span class="muted">—</span>
            <?php endif; ?>
          <?php else: ?>
            <span class="muted">—</span>
          <?php endif; ?>
        </td>
        <td><?= seatmap_lock_badge((string) $s['genderLock']) ?></td>
        <td>
          <?php if ($canPolicy): ?>
          <form method="post" style="display:inline">
            <input type="hidden" name="<?= $k ?>" value="<?= $csrf ?>">
            <input type="hidden" name="route" value="<?= $routeId ?>"><input type="hidden" name="date" value="<?= Security::e($date) ?>">
            <input type="hidden" name="seat" value="<?= Security::e($seat) ?>">
            <input type="hidden" name="on" value="<?= $isFem ? '0' : '1' ?>">
            <button class="btn ghost" type="submit" name="action" value="female" style="padding:5px 10px"><?= $isFem ? '♀ on' : '♀ off' ?></button>
          </form>
          <?php else: ?><?= $isFem ? '♀' : '—' ?><?php endif; ?>
        </td>
        <td>
          <?php if ($canEdit): ?>
          <div class="row-actions">
            <?php if ($s['status'] === 'held' && $canSeatOps): ?>
              <form method="post" style="display:inline"><input type="hidden" name="<?= $k ?>" value="<?= $csrf ?>"><input type="hidden" name="route" value="<?= $routeId ?>"><input type="hidden" name="date" value="<?= Security::e($date) ?>"><input type="hidden" name="seat" value="<?= Security::e($seat) ?>">
                <button class="btn ghost" type="submit" name="action" value="release" style="padding:5px 10px">Release hold</button></form>
            <?php elseif (!empty($s['twin'])): ?><small>यही नामको क्याबिन बिकेको छ, यो सिट बेच्न मिल्दैन</small>
            <?php elseif ($s['status'] === 'blocked' && $canSeatOps): ?>
              <form method="post" style="display:inline"><input type="hidden" name="<?= $k ?>" value="<?= $csrf ?>"><input type="hidden" name="route" value="<?= $routeId ?>"><input type="hidden" name="date" value="<?= Security::e($date) ?>"><input type="hidden" name="seat" value="<?= Security::e($seat) ?>">
                <button class="btn ok" type="submit" name="action" value="unblock" style="padding:5px 10px">Unblock</button></form>
            <?php elseif ($s['status'] === 'open' && $canSeatOps): ?>
              <form method="post" style="display:inline"><input type="hidden" name="<?= $k ?>" value="<?= $csrf ?>"><input type="hidden" name="route" value="<?= $routeId ?>"><input type="hidden" name="date" value="<?= Security::e($date) ?>"><input type="hidden" name="seat" value="<?= Security::e($seat) ?>"><input type="hidden" name="reason" value="">
                <button class="btn ghost bad" type="submit" name="action" value="block" style="padding:5px 10px" onclick="return confirm('Block seat <?= Security::e(Seats::displayLabel((string) $seat, $coach, 'sharing')) ?>?')">Block</button></form>
            <?php else: ?>
              <span class="muted">—</span>
            <?php endif; ?>
          </div>
          <?php else: ?><span class="muted">view only</span><?php endif; ?>
        </td>
      </tr>
    <?php endforeach; ?>
    </tbody>
  </table>
</div>
<p class="muted">Tap any seat for its actions. Blocking, releasing holds and counter sales all go through the same transactional seat core as online booking and are written to the audit log. A blocked seat cannot be sold anywhere until it is unblocked.</p>

<!-- Click-a-seat action menu: a small popover built per seat. It only ever
     drives the existing quick-action forms / one-click endpoints above, so it
     adds no new backend path and inherits their CSRF + schedules.edit guards. -->
<div id="seatMenuBackdrop"></div>
<div class="seat-menu" id="seatMenu" role="menu" aria-label="Seat actions"></div>
<form method="post" id="seatActForm" style="display:none">
  <input type="hidden" name="<?= $k ?>" value="<?= $csrf ?>">
  <input type="hidden" name="route" value="<?= $routeId ?>">
  <input type="hidden" name="date" value="<?= Security::e($date) ?>">
  <input type="hidden" name="seat"   id="seatActSeat"   value="">
  <input type="hidden" name="reason" id="seatActReason" value="">
  <input type="hidden" name="action" id="seatActAction" value="">
  <input type="hidden" name="to_seat" id="seatActTo" value="">
  <input type="hidden" name="on" id="seatActOn" value="">
  <input type="hidden" name="sm_from" value="map">
</form>
<?php /* Tap-to-move banner (mg3-p2): shown after "सिट सार्ने" in a booked seat's popover. */ ?>
<div class="sm-move-bar" id="smMoveBar" role="status" aria-live="polite" hidden>
  <span class="sm-move-msg" id="smMoveMsg">नयाँ खाली सिट थिच्नुहोस् · Tap the new free seat</span>
  <button type="button" id="smMoveList">सूची · List</button>
  <button type="button" id="smMoveCancel">✕ रद्द · Cancel</button>
</div>

<script>
(function(){
  /* ── Quick-actions tabs — show one form at a time, no dep ─────── */
  var qaTabs  = document.querySelectorAll('.qa-panel .qa-tab');
  var qaPanes = document.querySelectorAll('.qa-panel .qa-pane');
  qaTabs.forEach(function(tab){
    tab.addEventListener('click', function(){
      var name = this.getAttribute('data-qa-tab');
      qaTabs.forEach(function(t){ t.setAttribute('aria-selected', t === tab ? 'true' : 'false'); });
      qaPanes.forEach(function(p){
        if (p.getAttribute('data-qa-pane') === name) { p.hidden = false; }
        else                                          { p.hidden = true; }
      });
    });
  });

  /* ── Click-a-seat action menu ─────────────────────────────────────
     A popover built per seat. Every action here only drives the SAME
     quick-action forms / one-click endpoints already on the page, so it
     inherits their CSRF + schedules.edit guards and adds no new backend. */
  var SM_CAN_EDIT  = <?= $canEdit ? 'true' : 'false' ?>;
  var SM_SEAT_OPS  = <?= $canSeatOps ? 'true' : 'false' ?>;   // block / unblock / release: office staff only
  var SM_POLICY    = <?= $canPolicy ? 'true' : 'false' ?>;    // ♀ women seat = company-wide policy (routes.edit)
  var smMove       = null;   // tap-to-move: {seat, label} while the office picks the new free seat
  // The company's own "Other" code — a berth carrying it is free to re-credit.
  var SM_COMPANY_CODE = <?= json_encode($smCompanyId !== null ? AgentWallet::agentCodeLabel((int) $smCompanyId) : '') ?>;
  var seatMenu     = document.getElementById('seatMenu');
  var seatBackdrop = document.getElementById('seatMenuBackdrop');
  var bvBase       = <?= json_encode($base . '/admin/booking-view.php?pnr=') ?>;
  // Deep link into counter mode carrying this exact departure (sid for an
  // extra bus) — buildSeatMenu appends &seat= for a one-click app booking.
  var ctrBase      = <?= json_encode('/index.php?' . http_build_query(array_filter(['counter' => 1, 'from' => (string) ($route['from_city'] ?? ''), 'to' => (string) ($route['to_city'] ?? ''), 'date' => $date, 'sid' => $sidReq > 0 ? $sidReq : null]))) ?>;

  function smEsc(s){ return String(s==null?'':s).replace(/[&<>"']/g,function(c){return {'&':'&amp;','<':'&lt;','>':'&gt;','"':'&quot;',"'":'&#39;'}[c];}); }
  function closeSeatMenu(){ if(seatMenu){ seatMenu.classList.remove('on'); seatMenu.innerHTML=''; } if(seatBackdrop){ seatBackdrop.classList.remove('on'); } }

  function prefillCounter(seat){
    var counterTab = document.querySelector('.qa-panel .qa-tab[data-qa-tab="counter"]');
    if(counterTab) counterTab.click();
    var sel = document.getElementById('counterSeatSel');
    if(sel){ sel.value = seat;
      var form = sel.closest('form'); form.scrollIntoView({behavior:'smooth',block:'center'});
      var nameInp = form.querySelector('input[name="pax_name"]'); if(nameInp) nameInp.focus(); else sel.focus();
    }
  }
  function prefillTransfer(seat){
    var tTab = document.querySelector('.qa-panel .qa-tab[data-qa-tab="transfer"]'); if(tTab) tTab.click();
    var pane = document.querySelector('.qa-panel .qa-pane[data-qa-pane="transfer"]');
    if(pane){
      var fromSel = pane.querySelector('select[name="seat"]'); if(fromSel) fromSel.value = seat;
      pane.scrollIntoView({behavior:'smooth',block:'center'});
      var toSel = pane.querySelector('select[name="to_seat"]'); if(toSel) toSel.focus();
    }
  }
  function submitSeatAction(action, seat, opts){
    opts = opts || {};
    var f = document.getElementById('seatActForm'); if(!f) return;
    if(opts.confirm && !confirm(opts.confirm)) return;
    var reason = '';
    if(action==='block'){ reason = prompt((opts.label||seat)+' — सिट किन बन्द? · Reason (optional)',''); if(reason===null) return; }
    document.getElementById('seatActSeat').value   = seat;
    document.getElementById('seatActReason').value = reason;
    document.getElementById('seatActAction').value = action;
    document.getElementById('seatActTo').value     = opts.to || '';
    document.getElementById('seatActOn').value     = opts.on || '';
    // Land back on the map (same URL, so ?sid= for an extra bus is kept).
    f.action = location.pathname + location.search + '#smMap';
    f.submit();
  }

  /* ── Tap-to-move (mg3-p2): "सिट सार्ने" → tap the new free seat ── */
  var smMapEl = document.getElementById('smMap');
  var smMoveBar = document.getElementById('smMoveBar'), smMoveMsg = document.getElementById('smMoveMsg'), smMoveT = 0;
  var SM_MOVE_HINT = 'नयाँ खाली सिट थिच्नुहोस् · Tap the new free seat';
  function smMoveSay(text, warn){
    if(!smMoveMsg) return;
    smMoveMsg.textContent = text;
    smMoveBar.classList.toggle('sm-move-warn', !!warn);
    clearTimeout(smMoveT);
    if(warn) smMoveT = setTimeout(function(){ if(smMove) smMoveSay(smMove.label+' → ? · '+SM_MOVE_HINT, false); }, 3000);
  }
  function smMoveStart(seat, label){
    smMove = {seat:seat, label:label};
    if(smMapEl) smMapEl.classList.add('sm-moving');
    if(smMoveBar){ smMoveBar.hidden = false; smMoveSay(label+' → ? · '+SM_MOVE_HINT, false); }
  }
  function smMoveStop(){
    smMove = null; clearTimeout(smMoveT);
    if(smMapEl) smMapEl.classList.remove('sm-moving');
    if(smMoveBar){ smMoveBar.hidden = true; smMoveBar.classList.remove('sm-move-warn'); }
  }
  if(smMoveBar){
    document.getElementById('smMoveCancel').addEventListener('click', smMoveStop);
    // Fallback: the dropdown form (also reaches the EX extra seats, which are not on the map).
    document.getElementById('smMoveList').addEventListener('click', function(){ var s = smMove ? smMove.seat : ''; smMoveStop(); if(s) prefillTransfer(s); });
  }

  function smBtn(icon,label,fn,danger){
    var b=document.createElement('button'); b.type='button'; b.className='sm-item'+(danger?' sm-danger':'');
    b.innerHTML='<span class="sm-ic">'+icon+'</span><span>'+smEsc(label)+'</span>';
    b.addEventListener('click', function(){ closeSeatMenu(); fn(); });
    return b;
  }
  function smLink(icon,label,href,danger){
    var a=document.createElement('a'); a.className='sm-item'+(danger?' sm-danger':''); a.href=href;
    a.innerHTML='<span class="sm-ic">'+icon+'</span><span>'+smEsc(label)+'</span>';
    return a;
  }
  function smNote(text){ var d=document.createElement('div'); d.className='sm-note'; d.textContent=text; return d; }

  function buildSeatMenu(el){
    var seat=el.dataset.seat, status=el.dataset.status, mine=el.dataset.mine==='1', pnr=el.dataset.pnr||'';
    var seatLbl=el.dataset.seatLabel||seat;   // display id (LA1); seat stays canonical for every action/POST
    seatMenu.innerHTML='';
    var head=document.createElement('div'); head.className='sm-head';
    var bMap={open:['खाली · Open','#e7f6ee','#0a6b3b'],booked:['बुक · Booked','#fee2e2','#991b1b'],held:['होल्ड · Held','#fef3c7','#92400e'],blocked:['बन्द · Blocked','#e5e7eb','#4b5563'],staff:['स्टाफ · Staff','#fef9c3','#713f12']};
    var bm=bMap[status]||[status,'#eee','#333'];
    head.innerHTML='<span class="sm-seat">'+smEsc(seatLbl)+'</span><span class="sm-badge" style="background:'+bm[1]+';color:'+bm[2]+'">'+smEsc(bm[0])+'</span>';
    seatMenu.appendChild(head);
    seatMenu.classList.remove('has-detail');
    // Full ticket card for a berth the viewer may read (their own sale, or
    // the office) — and the reason for a blocked one. Loaded on demand from
    // admin/api/seat-detail.php so the map itself stays light.
    if((status==='booked' && mine && pnr) || status==='blocked'){
      var det=document.createElement('div'); det.className='sd';
      det.innerHTML='<div class="sd-load">Loading ticket details…</div>';
      seatMenu.appendChild(det);
      if(status==='booked') seatMenu.classList.add('has-detail');
      loadSeatDetail(seat, det, el);
    }
    // ♀ women seat: company-wide policy for this coach type (routes.edit), so it
    // is offered only to the office that may change it, on a free or blocked berth.
    function smFemaleBtn(){
      if(!(SM_POLICY && SM_CAN_EDIT)) return;
      var isF = el.classList.contains('seat-female');
      seatMenu.appendChild(smBtn('♀', isF ? 'महिला सिट हटाउने · Remove women seat' : 'महिला सिट बनाउने · Make women seat', function(){
        submitSeatAction('female', seat, {on: isF ? '0' : '1', confirm: seatLbl+' ♀ — यो सबै बसमा लागू हुन्छ · This applies to EVERY bus of this coach type. Continue?'});
      }));
    }
    if(status==='open'){
      if(SM_CAN_EDIT){
        seatMenu.appendChild(smBtn('🎫','टिकट काट्ने · Book walk-in',function(){prefillCounter(seat);}));
        seatMenu.appendChild(smLink('📱','एपमा बुक · Book in app (multi-seat / UPI)',ctrBase+'&seat='+encodeURIComponent(seat)+'#/'));
        if(SM_SEAT_OPS) seatMenu.appendChild(smBtn('⛔','सिट बन्द गर्ने · Block seat',function(){submitSeatAction('block',seat,{label:seatLbl});},true));
        smFemaleBtn();
      } else { seatMenu.appendChild(smNote('खाली · हेर्न मात्र · Available · view only')); }
    } else if(status==='booked'){
      if(mine && pnr){
        seatMenu.appendChild(smLink('🎫','टिकट हेर्ने · View ticket',bvBase+encodeURIComponent(pnr)));
        if(SM_CAN_EDIT) seatMenu.appendChild(smBtn('🔁','सिट सार्ने · Change seat',function(){smMoveStart(seat, seatLbl);}));
        if(window.smAssignSeat && document.getElementById('smAssign')) seatMenu.appendChild(smBtn('👤','एजेन्ट फेर्ने · Change agent'+(el.dataset.agent?' ('+el.dataset.agent+')':' (none)'),function(){window.smAssignSeat(seat);}));
        seatMenu.appendChild(smLink('✏️','यात्रु सच्याउने · Edit passenger',bvBase+encodeURIComponent(pnr)));
        seatMenu.appendChild(smLink('❌','टिकट रद्द · Cancel booking',bvBase+encodeURIComponent(pnr),true));
      } else { seatMenu.appendChild(smNote('अर्को एजेन्टको बिक्री · Sold by another agent')); }
    } else if(status==='held'){
      if(SM_SEAT_OPS) seatMenu.appendChild(smBtn('🔓','होल्ड छोड्ने · Release hold',function(){submitSeatAction('release',seat,{confirm:seatLbl+' — होल्ड छोड्ने? · Release the hold?'});}));
      else seatMenu.appendChild(smNote('होल्ड · हेर्न मात्र · Held · view only'));
    } else if(status==='blocked'){
      if(el.dataset.twin) seatMenu.appendChild(smNote('यही नामको क्याबिन बिकेको छ, यो सिट बेच्न मिल्दैन · A cabin of this name is sold'));
      else if(SM_SEAT_OPS) seatMenu.appendChild(smBtn('✅','सिट खोल्ने · Unblock',function(){submitSeatAction('unblock',seat,{confirm:seatLbl+' — फेरि खोल्ने? · Put back in service?'});}));
      else seatMenu.appendChild(smNote('सेवा बाहिर · Out of service'));
      smFemaleBtn();
    } else if(status==='staff'){
      seatMenu.appendChild(smNote('स्टाफ / आपतकालीन सिट · Staff / emergency reserved'));
    }
  }
  /* ── Seat detail card (2 Oct 2026) ─────────────────────────────── */
  var SD_URL   = <?= json_encode($base . '/admin/api/seat-detail.php') ?>;
  var SD_SCHED = <?= (int) $scheduleId ?>;   // the departure on screen (daily or extra bus)
  var sdReq    = 0;
  function sdRow(dt, dd){ return dd ? '<dt>'+dt+'</dt><dd>'+dd+'</dd>' : ''; }
  function renderSeatDetail(box, d){
    if(d.status==='blocked'){
      box.innerHTML = d.blockReason || d.blockedBy
        ? '<dl class="sd-grid">'+sdRow('Reason', smEsc(d.blockReason||'—'))+sdRow('By', smEsc(d.blockedBy||'—')+(d.blockedAt?' <small>· '+smEsc(d.blockedAt)+'</small>':''))+'</dl>'
        : '';
      return;
    }
    var b=d.booking; if(!b){ box.innerHTML='<div class="sd-load">No ticket found on this berth any more — the map will refresh.</div>'; return; }
    var st={confirmed:['Confirmed','#e7f6ee','#0a6b3b'],pending:['Pending','#fff4d1','#8a6d00'],cancelled:['Cancelled','#fde2e2','#991b1b'],completed:['Completed','#e2ecfb','#1c3b72']}[b.status]||[b.status,'#eee','#333'];
    var h='<div class="sd-top"><span class="sd-pnr">'+smEsc(b.pnr)+'</span>'
        +'<span class="sm-badge" style="margin:0;background:'+st[1]+';color:'+st[2]+'">'+smEsc(st[0])+'</span>'
        +(b.mode==='private'?'<span class="sm-badge" style="margin:0;background:#efeaff;color:#5a3fb0">Private'+(b.cabin?' · '+smEsc(b.cabin):'')+'</span>':'')
        +'</div>';
    // Every passenger on the ticket; the one on THIS berth highlighted.
    h+='<ul class="sd-pax">';
    (b.passengers||[]).forEach(function(p){
      var gx=[p.gender?p.gender.charAt(0):'', p.age?String(p.age):''].filter(Boolean).join(' ');
      h+='<li class="'+(p['this']?'this':'')+(p.cancelled?' gone':'')+'">'
        +'<span class="sd-seat">'+smEsc(p.seat||'—')+'</span>'
        +'<span class="sd-nm">'+(p.primary?'★ ':'')+smEsc(p.name)+'</span>'
        +'<span class="sd-gx">'+smEsc(gx)+(p.boarded?' · boarded':'')+(p.cancelled?' · cancelled':'')+'</span></li>';
    });
    h+='</ul><dl class="sd-grid">';
    var ph=b.phone?('<a href="tel:'+smEsc((b.phoneCc?'+'+b.phoneCc:'')+b.phone)+'">'+smEsc(b.phone)+'</a>'
        +(b.waNumber?' · <a href="https://wa.me/'+smEsc(b.waNumber)+'" target="_blank" rel="noopener">WhatsApp</a>':'')):'';
    h+=sdRow('Mobile', ph);
    h+=sdRow('Bus', smEsc(b.trip.date)+(b.trip.dep?' · '+smEsc(b.trip.dep):'')+'<br><small>'+smEsc(b.trip.route)+(b.trip.bus?' · '+smEsc(b.trip.bus):'')+(b.trip.leg==='return'?' · return leg':'')+'</small>');
    h+=sdRow('Pickup', b.boarding?((b.boardCode?'<b>'+smEsc(b.boardCode)+'</b> · ':'')+smEsc(b.boarding)+(b.boardTime?' <small>@ '+smEsc(b.boardTime)+'</small>':'')):'<small>not recorded</small>');
    h+=sdRow('Drop', b.drop?((b.dropCode?'<b>'+smEsc(b.dropCode)+'</b> · ':'')+smEsc(b.drop)):'');
    h+=sdRow('Seats', smEsc((b.seatsHere||[]).join(', '))+' <small>('+(b.seatsHere||[]).length+' on this bus)</small>');
    h+=sdRow('Fare', smEsc(b.total)+(b.discount?' <small>(discount '+smEsc(b.discount)+')</small>':'')
        +'<br><small>Paid '+smEsc(b.paid)+(b.payMethod?' · '+smEsc(b.payMethod):'')+(b.payStatus?' · '+smEsc(b.payStatus):'')+'</small>'
        +(b.due?' <span class="sd-due">· Due '+smEsc(b.due)+'</span>':'')+(b.cod?' <small>· COD</small>':'')
        +(b.refund?'<br><small>Refund '+smEsc(b.refund)+'</small>':''));
    var sl=b.seller||{};
    h+=sdRow(sl.kind==='agent'?'Agent':'Sold by', '<b>'+smEsc(sl.code||'')+'</b>'+(sl.name?' · '+smEsc(sl.name):'')+' <small>('+smEsc(sl.label||'')+(sl.location?' · '+smEsc(sl.location):'')+')</small>'
        +(b.commission?'<br><small>Commission on this ticket: '+smEsc(b.commission)+'</small>':''));
    h+=sdRow('Booked', smEsc(b.bookedAt)+' <small>· '+smEsc(b.source)+' · '+smEsc(b.bookedAgo)+'</small>');
    if(b.note) h+=sdRow('Note', smEsc(b.note));
    h+='</dl>';
    if(b.history && b.history.length){
      h+='<div class="sd-hist"><b>Recent changes · पछिल्ला परिवर्तन</b>';
      b.history.forEach(function(x){ h+='<div>• '+smEsc(x.what)+' <small>— '+smEsc(x.who||'system')+' · '+smEsc(x.when)+'</small></div>'; });
      h+='</div>';
    }
    h+='<div class="sd-links">'
      +(b.links.png?'<a href="'+smEsc(b.links.png)+'" target="_blank" rel="noopener">Ticket image</a>':'')
      +(b.links.pdf?'<a href="'+smEsc(b.links.pdf)+'" target="_blank" rel="noopener">PDF</a>':'')
      +'</div>';
    box.innerHTML=h;
  }
  function loadSeatDetail(seat, box, el){
    var my=++sdReq;
    fetch(SD_URL+'?sid='+SD_SCHED+'&seat='+encodeURIComponent(seat), {credentials:'same-origin', headers:{'Accept':'application/json'}})
      .then(function(r){ return r.json(); })
      .then(function(d){
        if(my!==sdReq || !seatMenu.classList.contains('on')) return;   // another seat was opened meanwhile
        if(!d || !d.ok){ box.innerHTML='<div class="sd-load">'+smEsc((d&&d.error)||'Could not load details.')+'</div>'; return; }
        renderSeatDetail(box, d);
        placeSeatMenu(el);
      })
      .catch(function(){ if(my===sdReq) box.innerHTML='<div class="sd-load">Could not load details — check the connection.</div>'; });
  }

  function placeSeatMenu(el){
    var r=el.getBoundingClientRect(), mw=seatMenu.offsetWidth, mh=seatMenu.offsetHeight, vw=window.innerWidth, vh=window.innerHeight, left, top;
    // A phone, or a tall detail card: centre it rather than hang it off the tile.
    if(vw<=560 && seatMenu.classList.contains('has-detail')){ left=(vw-mw)/2; top=10; }
    else if(vw<=560 || (seatMenu.classList.contains('has-detail') && mh>vh*0.6)){ left=(vw-mw)/2; top=Math.max(10,(vh-mh)/2); }
    else{
      left=r.left; if(left+mw>vw-8) left=vw-mw-8; if(left<8) left=8;
      top=r.bottom+6; if(top+mh>vh-8) top=r.top-mh-6; if(top<8) top=8;
    }
    seatMenu.style.left=left+'px'; seatMenu.style.top=top+'px';
  }
  function openSeatMenu(el){
    if(!seatMenu) return;
    buildSeatMenu(el);
    seatBackdrop.classList.add('on'); seatMenu.classList.add('on');
    placeSeatMenu(el);
  }

  (function(){ var d = document.querySelector('.sm-day.on'); if (d && d.parentNode) d.parentNode.scrollLeft = d.offsetLeft - d.parentNode.offsetLeft - 60; })();

  /* ── Select seats → assign agent (super-admin) ──────────────────── */
  var smForm = document.getElementById('smAssign'), smOn = false;
  var smVisual = document.querySelector('.seatmap-visual');
  function smPickable(el){ return el.dataset.status === 'booked' && !!el.dataset.pnr; }
  function smCount(){
    var n = document.querySelectorAll('.seat.sm-picked').length, c = document.getElementById('smSelCount');
    if (c) c.textContent = n + ' seat' + (n === 1 ? '' : 's');
  }
  function smSetMode(on){
    smOn = on;
    if (on && smMove) smMoveStop();
    if (smVisual) smVisual.classList.toggle('sm-selecting', on);
    if (!smForm) return;
    smForm.querySelector('.sm-assign-tools').hidden = !on;
    smForm.querySelector('.sm-assign-hint').hidden = !on;
    document.getElementById('smSelToggle').textContent = on ? 'Done selecting' : 'Select seats · एजेन्ट लगाउने';
    if (!on) document.querySelectorAll('.seat.sm-picked').forEach(function(x){ x.classList.remove('sm-picked'); });
    smCount();
  }
  function smPickWhere(test){
    document.querySelectorAll('.seat[data-seat]').forEach(function(x){ if (smPickable(x)) x.classList.toggle('sm-picked', test(x)); });
    smCount();
  }
  window.smAssignSeat = function(seat){
    smSetMode(true);
    smPickWhere(function(x){ return x.dataset.seat === seat; });
    if (smForm) { smForm.scrollIntoView({behavior:'smooth', block:'center'}); var a = document.getElementById('smAgent'); if (a) a.focus(); }
  };
  if (smForm) {
    document.getElementById('smSelToggle').addEventListener('click', function(){ smSetMode(!smOn); });
    document.getElementById('smSelAll').addEventListener('click', function(){ smPickWhere(function(){ return true; }); });
    document.getElementById('smSelNoAgent').addEventListener('click', function(){ smPickWhere(function(x){ return (x.dataset.agent || '') === ''; }); });
    document.getElementById('smSelClear').addEventListener('click', function(){ smPickWhere(function(){ return false; }); });
    smForm.addEventListener('submit', function(e){
      var picked = document.querySelectorAll('.seat.sm-picked'), ag = document.getElementById('smAgent');
      if (!picked.length) { e.preventDefault(); alert('Tap the booked seats to select them first.'); return; }
      if (!ag.value) { e.preventDefault(); alert('Choose the agent.'); return; }
      // Name every picked berth that already carries ANOTHER agent's code
      // (2 Oct 2026). The company "Other" code is free to take, like no code.
      var opt = ag.options[ag.selectedIndex], toCode = opt.getAttribute('data-code') || '';
      var owned = [];
      picked.forEach(function(x){
        var c = x.dataset.agent || '';
        if (c && c !== toCode && c !== SM_COMPANY_CODE) owned.push((x.dataset.seatLabel || x.dataset.seat) + ' (' + c + ')');
      });
      var takeOwned = document.getElementById('smMoveOwned') && document.getElementById('smMoveOwned').checked;
      var msg = 'Assign ' + picked.length + ' seat(s) to ' + opt.text + '? Whole tickets move; commission follows.';
      if (owned.length) {
        msg += takeOwned
          ? '\n\nThese already belong to ANOTHER agent and will be TAKEN from them:\n' + owned.join(', ')
          : '\n\nThese already belong to ANOTHER agent and will be SKIPPED (tick “also take…” to move them):\n' + owned.join(', ');
      }
      if (!confirm(msg)) { e.preventDefault(); return; }
      smForm.querySelectorAll('input[name="seats[]"]').forEach(function(x){ x.remove(); });
      picked.forEach(function(x){ var i = document.createElement('input'); i.type = 'hidden'; i.name = 'seats[]'; i.value = x.dataset.seat; smForm.appendChild(i); });
    });
  }

  document.querySelectorAll('.seat[data-seat]').forEach(function(el){
    el.addEventListener('click', function(e){
      e.stopPropagation();
      if (smOn) { if (smPickable(this)) { this.classList.toggle('sm-picked'); smCount(); } return; }
      if (smMove) {
        if (this.dataset.status === 'open') {
          var toLbl = this.dataset.seatLabel || this.dataset.seat;
          if (confirm('सिट सार्ने · Move ' + smMove.label + ' → ' + toLbl + ' ?')) {
            var from = smMove.seat;
            smMoveStop();
            submitSeatAction('transfer', from, {to: this.dataset.seat});
          }
        } else {
          smMoveSay('खाली सिट मात्र · Free seats only', true);
        }
        return;
      }
      openSeatMenu(this);
    });
    // The tiles are role="button" tabindex="0" — Enter / Space open them too.
    el.addEventListener('keydown', function(e){
      if (e.key === 'Enter' || e.key === ' ') { e.preventDefault(); this.click(); }
    });
  });
  if(seatBackdrop) seatBackdrop.addEventListener('click', closeSeatMenu);
  document.addEventListener('keydown', function(e){ if(e.key==='Escape'){ closeSeatMenu(); if(smMove) smMoveStop(); } });

  /* ── Toast after a seat action (mg3-p2): hide after a few seconds; tap to close.
     The fade runs only when motion is welcome (OS setting + the app's own switch). */
  (function(){
    var t = document.getElementById('smToast'); if (!t) return;
    var calm = (window.matchMedia && matchMedia('(prefers-reduced-motion: reduce)').matches)
            || document.documentElement.getAttribute('data-motion') === 'reduced';
    try { if (localStorage.getItem('shg:motion') === 'reduced') calm = true; } catch (e) {}
    var done = false;
    function hide(){
      if (done) return; done = true;
      if (calm) { t.remove(); return; }
      t.classList.add('sm-toast-out');
      setTimeout(function(){ t.remove(); }, 400);
    }
    t.addEventListener('click', hide);
    // A problem stays up longer than a success, so it is not missed.
    setTimeout(hide, t.getAttribute('data-kind') === 'ok' ? 5000 : 10000);
  })();

  /* ── Auto-refresh every 15 s via lightweight poll ─────────────── */
  var _pollRoute = <?= (int) $routeId ?>;
  var _pollDate  = <?= json_encode($date, JSON_UNESCAPED_SLASHES) ?>;
  var _pollUrl   = <?= json_encode($base . '/admin/api/seatmap-poll.php') ?>;
  var _pollSid   = <?= (int) $sidReq ?>;
  var AG_CO_MAX  = <?= (int) Settings::getInt('agent_company_max_code', 10) ?>;   // extra bus on the same date (0 = daily bus)

  function pollSeats(){
    if (document.hidden) return;  // save bandwidth when tab is in background
    fetch(_pollUrl + '?route=' + _pollRoute + '&date=' + encodeURIComponent(_pollDate) + (_pollSid ? '&sid=' + _pollSid : ''), {credentials:'same-origin'})
      .then(function(r){ return r.status === 304 ? null : r.json(); })   // 304 = nothing moved
      .then(function(data){
        if (!data || !data.seats) return;

        /* Build a fresh tooltip that mirrors seatmap_seat_div() on the
           server side: "L4 · Bishal Sharma · SHG-027 (Rakesh Agent)" for
           our own bookings, "L4 · Sold · Female" for someone else's. */
        /* " · MSN (Mehsana) @ 21:00" — mirrors the same suffix the server
           appends in seatmap_seat_div(), so a tile's tooltip does not change
           wording the moment the first poll lands. */
        function stopSuffix(info) {
          if (!info.stop) return '';
          return ' · ' + info.stop
               + (info.stopName ? ' (' + info.stopName + ')' : '')
               + (info.stopTime ? ' @ ' + info.stopTime : '');
        }
        function rebuildTip(seat, info) {
          return baseTip(seat, info) + stopSuffix(info);
        }
        function baseTip(seat, info) {
          var tip = seat;
          if (info.status === 'open') {
            return tip + ' · Available';
          }
          if (info.status === 'booked') {
            if (info.passenger) {
              tip += ' · ' + info.passenger;
              var code = info.agentCode || '';
              var channel = info.channel || '';
              if (channel.indexOf('Agent:') === 0) {
                var agentName = channel.substring(6).trim();
                if (code) tip += ' · ' + code + (agentName ? ' (' + agentName + ')' : '');
                else if (agentName) tip += ' · ' + agentName;
              } else if (channel) {
                tip += ' · ' + channel;
              } else if (code) {
                tip += ' · ' + code;
              }
            } else {
              tip += ' · Sold';
              if (info.gender) tip += ' · ' + info.gender;
            }
            return tip;
          }
          if (info.status === 'held') {
            return tip + ' · Held' + (info.holdUntil ? ' until ' + info.holdUntil : '');
          }
          if (info.status === 'blocked') return tip + ' · Out of service';
          if (info.status === 'staff')   return tip + ' · Staff reserved';
          return tip + ' · ' + info.status;
        }

        /* Update visual seat cells */
        document.querySelectorAll('.seat[data-seat]').forEach(function(el){
          var info = data.seats[el.dataset.seat];
          if (!info) return;
          var wasFemale = el.classList.contains('seat-female');
          var wasPicked = el.classList.contains('sm-picked') && info.status === 'booked' && !!info.pnr;
          // The pickup class must be re-applied from the POLL, not preserved
          // from the old className: a seat that changed hands can change stop
          // (or lose one), and this assignment wipes every class each tick.
          var hue = (typeof info.stopHue === 'number') ? info.stopHue : -1;
          el.className = 'seat seat-' + info.status
                       + (wasFemale ? ' seat-female' : '')
                       + (info.stop && hue >= 0 ? ' stop-c' + (hue % 8) : '')
                       + (wasPicked ? ' sm-picked' : '');
          el.dataset.status = info.status;
          el.dataset.stop   = info.stop || '';
          // Keep the click-popover honest for a seat that changed hands
          // mid-session: the poll ships pnr only for the viewer's OWN
          // bookings, so mine/pnr follow it (5 Sep 2026).
          if (info.status === 'booked') {
            el.dataset.mine = info.pnr ? '1' : '0';
            el.dataset.pnr  = info.pnr || '';
            el.dataset.agent = info.agentCode || '';
          } else {
            el.dataset.mine = '0';
            el.dataset.pnr  = '';
          }
          var agEl = el.querySelector('.seat-ag'), agc = (info.status === 'booked' && info.agentCode) ? String(info.agentCode) : '';
          if (agc) {
            var agn = parseInt(agc.replace(/\D/g, ''), 10) || 0;
            if (!agEl) { agEl = document.createElement('span'); el.appendChild(agEl); }
            agEl.className = 'seat-ag ag-' + (agn <= AG_CO_MAX ? 'co' : 'in');
            agEl.textContent = String(agn);
          } else if (agEl) { agEl.remove(); }
          el.title = rebuildTip(el.dataset.seatLabel || el.dataset.seat, info);
          el.setAttribute('aria-label', el.title);

          /* Pickup chip. Created on demand: a berth sold since the last tick
             had no .seat-stop at first paint, and one that was released must
             lose the chip rather than keep a stale code. Inserted before
             .seat-info so the order stays id / code / name. */
          var stopEl = el.querySelector('.seat-stop');
          if (info.stop) {
            if (!stopEl) {
              stopEl = document.createElement('span');
              stopEl.className = 'seat-stop';
              var before = el.querySelector('.seat-info');
              if (before) el.insertBefore(stopEl, before); else el.appendChild(stopEl);
            }
            stopEl.textContent = info.stop;
          } else if (stopEl) {
            stopEl.remove();
          }

          /* Same create-on-demand rule as the chip above. This used to only
             ever UPDATE an existing .seat-info, so an open berth (which is
             painted without one) stayed blank after it was sold — the name
             appeared only on a full page reload. */
          var label = '';
          if (info.status === 'booked' && info.passenger) {
            label = info.passenger.split(' ')[0];
          } else if (info.status === 'held')    { label = 'Held'; }
          else if (info.status === 'blocked')   { label = 'Off'; }
          else if (info.status === 'staff')     { label = 'Staff'; }

          var infoEl = el.querySelector('.seat-info');
          if (label !== '') {
            if (!infoEl) {
              infoEl = document.createElement('span');
              infoEl.className = 'seat-info';
              el.appendChild(infoEl);
            }
            infoEl.textContent = label;
          } else if (infoEl) {
            infoEl.textContent = '';
          }
        });

        /* Update summary count cards */
        ['open','booked','held','blocked','staff'].forEach(function(k){
          var el = document.getElementById('count-' + k);
          if (el) el.textContent = data.counts[k] || 0;
        });
      })
      .catch(function(){ /* network error — silently skip this tick */ });
  }
  setInterval(pollSeats, 15000);

  /* Live seat events (24 Sep 2026): with seat_events_on the server pushes
     "seats" the second a sale, hold or block lands on this departure, and
     the map refreshes at once instead of at the next 15 s tick. */
  (function liveSeats(){
    if (!window.EventSource || !<?= Settings::getBool('seat_events_on', false) ? 'true' : 'false' ?>) return;
    var es = null;
    function open(){
      if (es || document.hidden) return;
      var qs = _pollSid ? 'scheduleId=' + _pollSid : ('routeId=' + _pollRoute + '&date=' + encodeURIComponent(_pollDate));
      try { es = new EventSource('/api/seat-events.php?' + qs); } catch (e) { es = null; return; }
      es.addEventListener('seats', pollSeats);
      es.onerror = function(){ if (es && es.readyState === 2) { es = null; } };
    }
    function close(){ if (es) { try { es.close(); } catch (e) {} es = null; } }
    document.addEventListener('visibilitychange', function(){ if (document.hidden) close(); else { pollSeats(); open(); } });
    open();
  })();
})();
</script>

<?php endif; ?>
<?php
admin_footer();
