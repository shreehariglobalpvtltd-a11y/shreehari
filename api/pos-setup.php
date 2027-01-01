<?php
/**
 * GET /api/pos-setup.php - everything the ticket POS (/pos/, and the S Hari POS
 * Windows app) keeps on the computer so it can work with no internet
 * (pos2, 26 Dec 2026).
 *
 * Read-only. Selling staff only; anyone else is told "not signed in" and gets
 * no company, fare or desk data. No passenger, no booking, no password.
 *
 *   { staff: {id,name,role}|null, on, advance: {on,min},
 *     desk: {code,name,town,qr,currency,rate,phone,address,side},
 *     desks: [ {code,name,currency,rate,phone,address,side} ],
 *     company: {IN:{name,reg,phone,address}, NP:{...}},
 *     fares: {toNepal,toIndia}, stops: {toNepal:[{name,time,fare}], toIndia:[...]},
 *     maxSeats, today }
 */

declare(strict_types=1);
require_once __DIR__ . '/_init.php';
require_once INCLUDE_PATH . '/counterdesk.php';
require_once INCLUDE_PATH . '/quickticket.php';
require_once INCLUDE_PATH . '/offlinequeue.php';
require_once INCLUDE_PATH . '/advancepay.php';
require_once INCLUDE_PATH . '/qr.php';
require_once INCLUDE_PATH . '/offlineseats.php';
require_once INCLUDE_PATH . '/deskqr.php';

try {
    header('Cache-Control: no-store');
    $staff = Auth::staffActive();
    if ($staff === null || !Auth::isSellingStaff()) {
        Response::success(['staff' => null]);
    }
    Security::requireRateLimit('pos_setup', 'admin:' . (int) $staff['id'], 60, 300);

    $mine0 = (string) CounterDesk::forAdmin((int) $staff['id'])['code'];
    $offc  = in_array((string) $staff['role'], ['superadmin', 'manager'], true);
    $deskOut = static function (array $d) use ($staff, $mine0, $offc): array {
        $code = (string) $d['code'];
        $wifi = (string) $staff['role'] !== 'agent' && ($offc || $code === $mine0) ? ['wifi' => CounterDesk::wifi($code)] : [];   // st1: its own counter's only
        $slip = CounterDesk::slipFacts($code) ?? ['town' => '', 'address' => '', 'map' => '', 'book' => ''];
        return $wifi + [
            'town' => $slip['town'], 'qr' => ($slip['map'] ?: $slip['book']) !== '' ? QrCode::dataUri($slip['map'] ?: $slip['book'], 4, 2) : '', 'qrb' => $slip['map'] === '' ? 1 : 0,   // cs1: the counter's own place, printed with no internet too
            'code' => $code, 'name' => (string) $d['name'], 'currency' => CounterDesk::currency($code), 'rate' => CounterDesk::rate($code),
            'phone' => (string) ($d['phone'] ?? ''), 'address' => $slip['address'], 'addr' => (string) ($d['address'] ?? ''), 'tel' => (string) ($d['phone'] ?? ''), 'map' => (string) ($d['map_url'] ?? ''), 'side' => CounterDesk::side($code) === 'nepal' ? 'NP' : 'IN',
        ];
    };
    $mine  = CounterDesk::forAdmin((int) $staff['id']);
    $row   = CounterDesk::get((string) $mine['code']);
    $scope = Auth::bookingScopeAdminId() !== null;            // an agent sees its own desk only
    $desks = $scope ? [] : array_values(array_map($deskOut, CounterDesk::all(true)));

    $co = static function (string $entity): array {
        $c = Settings::companyFor(null, $entity);
        return ['name' => (string) $c['name'], 'reg' => (string) ($c['regLine'] ?? ''), 'phone' => (string) $c['phone'], 'address' => (string) ($c['address'] ?? '')];
    };

    /* the same fares the sale is billed with: the pickup's own fare, else the direction's */
    $stops = ['toNepal' => [], 'toIndia' => []];
    foreach (QuickTicket::routes() as $r) {
        $dir = (string) $r['direction'];
        foreach (Boarding::stopsFor((int) $r['id']) as $s) {
            $name = trim((string) $s['name']);
            if ($name === '' || isset($stops[$dir][$name])) {
                continue;
            }
            $stops[$dir][$name] = ['name' => $name, 'time' => substr((string) ($s['time'] ?? ''), 0, 5),
                                   'fare' => $dir === 'toNepal' ? Fare::stopFare((int) $r['id'], $name, null) : null];
        }
    }

    /* fb1 (30 Dec 2026): a bus with a fare of its own (admin/fare-book.php) costs that with no internet too */
    $dayFares = [];
    foreach (QuickTicket::routes() as $r) {
        foreach (Database::fetchAll("SELECT travel_date, fare_override FROM schedules WHERE route_id = :r AND slot = 1 AND fare_override > 0 AND travel_date BETWEEN :a AND :b", ['r' => (int) $r['id'], 'a' => todayISO(), 'b' => addDaysISO(todayISO(), 120)]) as $x) {
            $dayFares[$x['travel_date'] . $r['direction']] ??= round((float) $x['fare_override'], 2);
        }
    }

    $role = (string) $staff['role'];
    /* pe1 (28 Dec 2026): who brought the passenger, chosen from a list; what that agent earns per seat only for who may see it */
    require_once INCLUDE_PATH . '/agentwallet.php';
    $agents = [];
    if ($role !== 'agent') {
        $seeCm = Auth::can('commissions.view');
        $coId  = (int) AgentWallet::resolveAgentCodeFromString(Settings::getString('company_agent_code', 'SHG-0001'));   // the company's own number
        $fare1 = (float) (Fare::dirFares()['toNepal'] ?? 0);
        foreach (AgentWallet::sellableAgents() as $a) {
            if (AgentWallet::isStaffCode((string) $a['code'])) { continue; }
            $aid = $seeCm ? (int) AgentWallet::resolveDeskCode((string) $a['code']) : 0;
            $agents[] = ['code' => (string) $a['code'], 'name' => (string) $a['name'], 'co' => !empty($a['co'])] + ($aid > 0 && $aid !== $coId ? ['cm' => AgentWallet::commissionForBooking($fare1, $aid, 1)] : []);
        }
    }
    /* os1: never in the way of the setup itself - without this list the POS sells as it always did */
    $own = []; $close = null; $ownDesk = '';
    if (($st = OfflineSeats::station($_GET['st'] ?? null)) !== '') {
        if (session_status() === PHP_SESSION_ACTIVE) { session_write_close(); }      // a sale of the same login does not wait for it
        try {
            $ownDesk = OfflineSeats::deskFor($staff, $_GET['desk'] ?? null);
            $own     = OfflineSeats::daysFor($ownDesk, $st);
            $close   = OfflineSeats::closing((int) $staff['id']);
        } catch (Throwable $e) {
            Logger::error('POS offline berths not read', ['e' => $e->getMessage()]);
            $own = null;
        }
    }
    $upiId = Settings::getBool('pos_upi_qr_on', false) ? trim(Settings::getString('upi_id', '')) : '';   // off until the bank's ₹1 test has passed (owner, 28 Dec 2026)
    Response::success([
        /* sf2: whose counter details this person may fill in from the POS (api/pos-desk.php) */
        'mayDesk'  => $role === 'agent' ? '' : (in_array($role, ['superadmin', 'manager'], true) ? '*' : (string) $mine['code']),
        'staff'    => ['id' => (int) $staff['id'], 'name' => (string) ($staff['full_name'] ?: $staff['username']), 'role' => (string) $staff['role']],
        'agentCode' => $role === 'agent' ? (string) (AgentWallet::agentCodeLabel((int) $staff['id']) ?: '') : '',   // st1: the agent's own ticket link
        'on'       => OfflineQueue::enabled(),
        'advance'  => ['on' => AdvancePay::deskOn(), 'min' => AdvancePay::deskMin()],
        'desk'     => $row !== null ? $deskOut($row) : null,
        'desks'    => $desks,
        'company'  => ['IN' => $co('IN'), 'NP' => $co('NP')],
        'fares'    => Fare::dirFares(),
        'dayFares' => (object) $dayFares,
        'own'      => $own,           // os1: buses with berths this device may sell with no internet; null = could not be asked now
        'ownDesk'  => $ownDesk,
        'close'    => $close,
        'stops'    => array_map('array_values', $stops),
        'maxSeats' => BookingService::maxSeatsFor(true),
        'maxDisc'  => max(0.0, Settings::getFloat('counter_max_discount_pct', 15.0)),   // mp27: the desk's discount limit in percent (create() enforces it)
        'agents'   => $agents,
        'mayRate'  => AgentWallet::maySetRate(),
        'upi'      => $upiId !== '' ? ['id' => $upiId, 'name' => Settings::getString('upi_name', 'S Hari Global')] : null,
        'bankQr'   => DeskQr::on(),      // qr1: the bank's own QR for each sale (api/pos-qr.php)
        'today'    => todayISO(),
    ]);
} catch (Throwable $e) {
    Response::serverError($e);
}
