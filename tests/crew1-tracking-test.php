<?php
/**
 * =====================================================================
 *  crew1-tracking-test.php - the bus's live location from the crew's own
 *  phone (30 Nov 2026, crew1 unit 2). On the test database only:
 *
 *    1. a crew member with NO PIN signs in with FirstName@2026 and the token
 *       WORKS (current() no longer refuses it - the native app's login loop)
 *    2. LiveTrips::autoTripFor: the crew's own bus's departure starts by itself
 *       (drivers.bus_id, else buses.default_driver_id); an ENDED trip is never
 *       reopened; a trip another live phone holds is left alone, a silent
 *       phone's trip is taken over; switch driver_auto_trip_on
 *    3. busping: the parked bus's newest place (bus_crew_fix), late / coarse
 *       fixes ignored, not while the bus's trip is live
 *    4. manifest pay fields: pay {pnr,due,dueLabel,state,url} on the FIRST seat
 *       of a booking still owing, none on a paid one, totals.dueSum / dueCount;
 *       switch driver_collect_on; nothing is ever marked paid
 *    5. TripExpense::addByDriver: category / amount / date checks, driver_id,
 *       [crew] note, NPR -> INR, switches
 *    6. over HTTP (php -S): me (crew keys, mine), trip (pay), busping, expense
 *
 *    php -c .claude/php-dev.ini tests/crew1-tracking-test.php
 * =====================================================================
 */
declare(strict_types=1);
if (PHP_SAPI !== 'cli') { http_response_code(403); exit('CLI only.'); }

require_once dirname(__DIR__) . '/includes/bootstrap.php';
require_once INCLUDE_PATH . '/seats.php';
require_once INCLUDE_PATH . '/etaalerts.php';
require_once INCLUDE_PATH . '/livetrips.php';
require_once INCLUDE_PATH . '/driverauth.php';
require_once INCLUDE_PATH . '/tripevents.php';
require_once INCLUDE_PATH . '/tripexpense.php';
require_once INCLUDE_PATH . '/gpstrackers.php';

if (DB_NAME !== 'shari_test') { exit("Refusing to run: DB_NAME is not shari_test.\n"); }

const CT_DATE  = '2099-10-21';
const CT_DATE2 = '2099-10-22';   // review: the bus's NEXT departure, a day later
const CT_TAG   = 'SHG-CT1-';
const CT_PHONE = '9000009871';
const CT_PHONE2 = '9000009872';
const CT_BUS   = 'CT1-TEST-BUS';

$PASS = 0; $FAIL = 0;
function check(string $l, bool $ok, string $extra = ''): void {
    global $PASS, $FAIL;
    if ($ok) { $PASS++; echo "  \033[32mPASS\033[0m  $l\n"; }
    else     { $FAIL++; echo "  \033[31mFAIL\033[0m  $l" . ($extra !== '' ? ' — ' . mb_substr($extra, 0, 500) : '') . "\n"; }
}
function section(string $s): void { echo "-- $s --\n"; }
/** @return array{0: int, 1: mixed} */
function http(string $url, string $token = '', ?array $json = null): array {
    $ch = curl_init($url);
    $h  = ['Accept: application/json'];
    if ($token !== '') { $h[] = 'X-Driver-Token: ' . $token; }
    $opt = [CURLOPT_RETURNTRANSFER => true, CURLOPT_TIMEOUT => 30, CURLOPT_NOPROXY => '*'];
    if ($json !== null) {
        $h[] = 'Content-Type: application/json';
        $opt[CURLOPT_POST] = true;
        $opt[CURLOPT_POSTFIELDS] = json_encode($json);
    }
    $opt[CURLOPT_HTTPHEADER] = $h;
    curl_setopt_array($ch, $opt);
    $body = (string) curl_exec($ch);
    $code = (int) curl_getinfo($ch, CURLINFO_HTTP_CODE);
    curl_close($ch);
    return [$code, json_decode($body, true) ?? $body];
}

if (!LiveTrips::available()) { check('live tracking tables exist', false); exit(1); }
if (!LiveTrips::hasCol('drivers', 'bus_id') || !LiveTrips::crewFixAvailable()) {
    check('crew1 migration applied (database/upgrade-2026-11-30-crew1-crew-tracking.sql)', false);
    echo "\n  $PASS passed, $FAIL failed\n";
    exit(1);
}

/* ---------------- settings this test changes: snapshot, put back exactly ---------------- */
$KEYS = ['login_default_pw_on', 'driver_auto_trip_on', 'driver_auto_takeover_sec', 'driver_collect_on', 'driver_expense_on',
         'trip_expenses_on', 'driver_busping_on', 'driver_auto_nav_on', 'driver_app_on'];
$saved = [];
foreach ($KEYS as $k) { $saved[$k] = Database::fetch('SELECT skey, svalue, stype, sgroup, label, is_public FROM settings WHERE skey = :k', ['k' => $k]); }
$restoreSettings = static function () use ($KEYS, $saved): void {
    foreach ($KEYS as $k) {
        Database::run('DELETE FROM settings WHERE skey = :k', ['k' => $k]);
        if ($saved[$k] !== null) { Database::insert('settings', $saved[$k]); }
    }
    Settings::flush();
};
foreach ($KEYS as $k) { Database::run('DELETE FROM settings WHERE skey = :k', ['k' => $k]); }   // the defaults
Settings::flush();

$made = ['today' => [], 'expenses' => []];
$cleanup = static function () use (&$made): void {
    foreach (Database::fetchAll("SELECT id FROM bookings WHERE pnr LIKE '" . CT_TAG . "%'") as $b) {
        Database::delete('payments', 'booking_id = :b', ['b' => (int) $b['id']]);
        Database::delete('booking_passengers', 'booking_id = :b', ['b' => (int) $b['id']]);
        Database::delete('booking_legs', 'booking_id = :b', ['b' => (int) $b['id']]);
        Database::delete('bookings', 'id = :b', ['b' => (int) $b['id']]);
    }
    foreach ($made['expenses'] as $eid) {
        Database::delete('trip_expenses', 'id = :i', ['i' => (int) $eid]);
        Database::run("DELETE FROM audit_logs WHERE entity_type = 'trip_expenses' AND entity_id = :i", ['i' => (string) $eid]);
    }
    foreach ($made['today'] as $sid => $orig) {   // real schedules borrowed for the HTTP part: put back (our live_trips go with the driver below)
        Database::update('schedules', ['bus_id' => $orig['bus_id'], 'driver_id' => $orig['driver_id']], 'id = :i', ['i' => $sid]);
        Database::run("DELETE FROM audit_logs WHERE entity_type = 'schedule' AND entity_id = :s AND action IN ('trip.live_start','trip.live_autostart')", ['s' => (string) $sid]);
    }
    foreach (Database::fetchAll('SELECT id FROM schedules WHERE travel_date IN (:d, :e)', ['d' => CT_DATE, 'e' => CT_DATE2]) as $s) {
        Database::delete('live_trips', 'schedule_id = :s', ['s' => (int) $s['id']]);
        Database::run("DELETE FROM audit_logs WHERE entity_type = 'schedule' AND entity_id = :s", ['s' => (string) $s['id']]);
        Database::delete('schedules', 'id = :s', ['s' => (int) $s['id']]);
    }
    foreach (Database::fetchAll('SELECT id FROM drivers WHERE phone IN (:p, :q)', ['p' => CT_PHONE, 'q' => CT_PHONE2]) as $d) {
        foreach (Database::fetchAll('SELECT id FROM trip_expenses WHERE driver_id = :d', ['d' => (int) $d['id']]) as $e) {
            Database::run("DELETE FROM audit_logs WHERE entity_type = 'trip_expenses' AND entity_id = :i", ['i' => (string) $e['id']]);
        }
        Database::delete('trip_expenses', 'driver_id = :d', ['d' => (int) $d['id']]);
        Database::delete('live_trips', 'driver_id = :d', ['d' => (int) $d['id']]);
        Database::run('DELETE FROM rate_limits WHERE identifier = :i', ['i' => 'drv' . (int) $d['id']]);
        foreach (Database::fetchAll('SELECT id FROM driver_devices WHERE driver_id = :d', ['d' => (int) $d['id']]) as $dev) {
            Database::run('DELETE FROM rate_limits WHERE identifier = :i', ['i' => 'dev' . (int) $dev['id']]);
        }
        Database::run("DELETE FROM audit_logs WHERE entity_type = 'driver' AND entity_id = :i", ['i' => (string) $d['id']]);
        Database::delete('driver_devices', 'driver_id = :d', ['d' => (int) $d['id']]);
        Database::update('buses', ['default_driver_id' => null], 'default_driver_id = :d', ['d' => (int) $d['id']]);
        Database::delete('drivers', 'id = :d', ['d' => (int) $d['id']]);
    }
    foreach (Database::fetchAll('SELECT id FROM buses WHERE bus_number = :n', ['n' => CT_BUS]) as $b) {
        Database::delete('bus_crew_fix', 'bus_id = :b', ['b' => (int) $b['id']]);
        Database::delete('live_trips', 'bus_id = :b', ['b' => (int) $b['id']]);
        Database::delete('buses', 'id = :b', ['b' => (int) $b['id']]);
    }
};

$route = Database::fetch('SELECT * FROM routes WHERE is_active = 1 ORDER BY id LIMIT 1');
if ($route === null) {
    echo "  \033[33mSKIP\033[0m  needs an active route\n";
    $restoreSettings();
    exit(0);
}

$server = null;
$cleanup();
try {
    /* ================================================================= */
    section('1. no-PIN crew login (the native app login loop)');
    $did = Database::insert('drivers', ['full_name' => 'Crewone Testkumar', 'phone' => CT_PHONE, 'role' => 'conductor', 'is_active' => 1, 'pin_hash' => null, 'pw_is_default' => 1]);
    check('a new crew member has no PIN', Database::scalar('SELECT pin_hash FROM drivers WHERE id = :i', ['i' => $did]) === null);
    $login = DriverAuth::login(CT_PHONE, 'crewone@2026', 'crew phone 1');
    check('FirstName@2026 (any case) signs in', is_array($login) && strlen((string) ($login['token'] ?? '')) === 48);
    $me = $login !== null ? DriverAuth::current($login['token']) : null;
    check('…and the token WORKS: current() knows this phone (was null -> 401 loop)', $me !== null && $me['driverId'] === $did, json_encode($me));
    check('…a random hash nobody knows was written (the PIN column is no longer empty)', (string) Database::scalar('SELECT pin_hash FROM drivers WHERE id = :i', ['i' => $did], '') !== '');
    $login2 = DriverAuth::login('D' . $did, 'Crewone@2026', 'crew phone 2');
    check('…the default password keeps working afterwards (driver number door too)', $login2 !== null && DriverAuth::current($login2['token']) !== null);
    check('…a wrong password still fails', DriverAuth::login(CT_PHONE, 'Wrong@2026', 'x') === null);
    check('…issue() (the /me/ SSO) accepts this crew member now', DriverAuth::issue($did, 'sso test') !== null);
    $dev1 = (int) $login['deviceId'];
    $dev2 = (int) $login2['deviceId'];

    /* ================================================================= */
    section('2. autoTripFor: the crew\'s own bus starts by itself');
    $busId = Database::insert('buses', ['bus_number' => CT_BUS, 'bus_name' => 'CT1 Crew Coach', 'total_seats' => 40, 'is_active' => 1]);
    $routeId = (int) $route['id'];
    $sched = Seats::schedule($routeId, CT_DATE);
    $sid   = (int) $sched['id'];
    Database::update('schedules', ['bus_id' => $busId, 'driver_id' => null, 'status' => 'scheduled', 'is_blocked' => 0, 'delay_minutes' => 0], 'id = :i', ['i' => $sid]);
    $depTs = 0;
    foreach (LiveTrips::choosable((int) strtotime(CT_DATE . ' 12:00:00')) as $c) {
        if ($c['scheduleId'] === $sid) { $depTs = (int) $c['depTs']; }
    }
    if ($depTs === 0) { throw new RuntimeException('the test departure is not choosable'); }
    $now = $depTs - 600;   // 10 minutes before departure: the bus is "due"
    check('choosable rows carry busId and driverId', (static function () use ($now, $sid, $busId): bool {
        foreach (LiveTrips::choosable($now) as $c) { if ($c['scheduleId'] === $sid) { return $c['busId'] === $busId && $c['driverId'] === null; } }
        return false;
    })());
    check('no bus of their own, no trip of theirs: nothing starts', LiveTrips::autoTripFor($did, $dev1, $now) === null
        && !Database::exists('SELECT 1 FROM live_trips WHERE schedule_id = :s', ['s' => $sid]));
    Database::update('buses', ['default_driver_id' => $did], 'id = :i', ['i' => $busId]);
    check('crewBus: buses.default_driver_id is the fallback', LiveTrips::crewBus($did) === $busId);
    Database::update('buses', ['default_driver_id' => null], 'id = :i', ['i' => $busId]);
    Database::update('drivers', ['bus_id' => $busId], 'id = :i', ['i' => $did]);
    LiveTrips::resetColumnCache();
    check('crewBus: drivers.bus_id', LiveTrips::crewBus($did) === $busId);
    check('a departure 3 h away is not due yet: nothing starts', LiveTrips::autoTripFor($did, $dev1, $depTs - 3 * 3600) === null);
    Settings::set('driver_auto_trip_on', false, 'bool', 'driver');
    check('switch driver_auto_trip_on off: nothing starts', LiveTrips::autoTripFor($did, $dev1, $now) === null);
    Settings::set('driver_auto_trip_on', true, 'bool', 'driver');
    $row = LiveTrips::autoTripFor($did, $dev1, $now);
    check('the own bus\'s departure starts on this phone', $row !== null && (int) $row['schedule_id'] === $sid && (string) $row['status'] === 'running'
        && (int) $row['device_id'] === $dev1 && (int) $row['driver_id'] === $did && (int) $row['bus_id'] === $busId, json_encode($row));
    $tripId = (int) ($row['id'] ?? 0);
    check('…audited as trip.live_autostart', Database::exists("SELECT 1 FROM audit_logs WHERE action = 'trip.live_autostart' AND entity_type = 'schedule' AND entity_id = :s", ['s' => (string) $sid]));
    check('…asking again on the same phone gives the same trip', (int) (LiveTrips::autoTripFor($did, $dev1, $now + 30)['id'] ?? 0) === $tripId);
    /* the second phone of the crew (driver + conductor on one bus) */
    Database::update('live_trips', ['last_ping_at' => date('Y-m-d H:i:s', $now - 30)], 'id = :i', ['i' => $tripId]);
    check('another phone of the crew does NOT take a trip whose phone sent a fix 30 s ago', LiveTrips::autoTripFor($did, $dev2, $now) === null
        && (int) Database::scalar('SELECT device_id FROM live_trips WHERE id = :i', ['i' => $tripId]) === $dev1);
    Database::update('live_trips', ['last_ping_at' => date('Y-m-d H:i:s', $now - 600)], 'id = :i', ['i' => $tripId]);
    $row2 = LiveTrips::autoTripFor($did, $dev2, $now);
    check('…but takes it over when that phone has been silent 10 minutes', $row2 !== null && (int) $row2['id'] === $tripId && (int) $row2['device_id'] === $dev2);
    Database::update('live_trips', ['last_ping_at' => date('Y-m-d H:i:s', $now - 60)], 'id = :i', ['i' => $tripId]);
    Settings::set('driver_auto_takeover_sec', 30, 'int', 'driver');
    check('switch driver_auto_takeover_sec = 30: a 60 s quiet phone is taken over', (int) (LiveTrips::autoTripFor($did, $dev1, $now)['device_id'] ?? 0) === $dev1);
    Database::run('DELETE FROM settings WHERE skey = :k', ['k' => 'driver_auto_takeover_sec']);
    Settings::flush();
    LiveTrips::end($tripId, $now);
    check('a trip the crew ENDED is never reopened', LiveTrips::autoTripFor($did, $dev1, $now + 60) === null
        && (string) Database::scalar('SELECT status FROM live_trips WHERE id = :i', ['i' => $tripId]) === 'completed');
    /* schedules.driver_id: the office put this crew member on a departure */
    Database::delete('live_trips', 'id = :i', ['i' => $tripId]);
    Database::update('drivers', ['bus_id' => null], 'id = :i', ['i' => $did]);
    Database::update('schedules', ['driver_id' => $did, 'bus_id' => null], 'id = :i', ['i' => $sid]);
    $row3 = LiveTrips::autoTripFor($did, $dev1, $now);
    check('no bus mapping, but the office put this person on the departure (schedules.driver_id): it starts', $row3 !== null && (int) $row3['schedule_id'] === $sid);
    /* review: the departure the office put them on is ENDED - their own bus's NEXT departure still starts */
    LiveTrips::end((int) ($row3['id'] ?? 0), $now + 3600);
    $sid2 = (int) Seats::schedule($routeId, CT_DATE2)['id'];
    Database::update('schedules', ['bus_id' => $busId, 'driver_id' => null, 'status' => 'scheduled', 'is_blocked' => 0, 'delay_minutes' => 0], 'id = :i', ['i' => $sid2]);
    Database::update('drivers', ['bus_id' => $busId], 'id = :i', ['i' => $did]);
    $depTs2 = 0;
    foreach (LiveTrips::choosable($depTs + 86400) as $c) {
        if ($c['scheduleId'] === $sid2) { $depTs2 = (int) $c['depTs']; }
    }
    $row4 = $depTs2 > 0 ? LiveTrips::autoTripFor($did, $dev1, $depTs2 - 600) : null;
    check('an ENDED assigned trip does not hide the own bus\'s next departure', $row4 !== null && (int) $row4['schedule_id'] === $sid2, json_encode($row4));
    Database::delete('live_trips', 'schedule_id = :s', ['s' => $sid2]);
    Database::delete('live_trips', 'schedule_id = :s', ['s' => $sid]);
    Database::update('schedules', ['driver_id' => null, 'bus_id' => $busId], 'id = :i', ['i' => $sid]);
    Database::update('drivers', ['bus_id' => $busId], 'id = :i', ['i' => $did]);

    /* ================================================================= */
    section('3. busping: the parked bus\'s place');
    Database::delete('bus_crew_fix', 'bus_id = :b', ['b' => $busId]);
    $t = $now - 120;
    $r = LiveTrips::storeCrewFix($busId, $did, [['lat' => 21.1702, 'lng' => 72.8311, 'acc' => 12, 't' => $t * 1000, 'kmh' => 0],
                                                ['lat' => 21.1703, 'lng' => 72.8312, 'acc' => 15, 't' => ($t + 60) * 1000]], ['pct' => 77, 'charging' => true], $now);
    $fix = Database::fetch('SELECT * FROM bus_crew_fix WHERE bus_id = :b', ['b' => $busId]);
    check('the newest fix is kept, one row per bus, with the battery', $r['stored'] === true && $fix !== null && abs((float) $fix['lat'] - 21.1703) < 1e-6
        && (int) $fix['driver_id'] === $did && (int) $fix['batt'] === 77 && (string) $fix['fix_at'] === date('Y-m-d H:i:s', $t + 60), json_encode($fix));
    check('a late fix from the queue never moves the bus back', LiveTrips::storeCrewFix($busId, $did, [['lat' => 22.0, 'lng' => 73.0, 'acc' => 5, 't' => $t * 1000]], null, $now)['stored'] === false);
    check('a coarse fix (2 km) is ignored', LiveTrips::storeCrewFix($busId, $did, [['lat' => 22.0, 'lng' => 73.0, 'acc' => 2000, 't' => $now * 1000]], null, $now)['stored'] === false);
    check('junk (0,0 / no list item) is ignored', LiveTrips::storeCrewFix($busId, $did, [['lat' => 0, 'lng' => 0, 't' => $now * 1000], 'x'], null, $now)['stored'] === false);
    $fx = array_values(array_filter(LiveTrips::crewFixes($now), static fn($f) => $f['busId'] === $busId));
    check('crewFixes(): the office map reads it (bus, crew name, age)', count($fx) === 1 && $fx[0]['bus'] === CT_BUS && $fx[0]['driver'] === 'Crewone Testkumar'
        && $fx[0]['ageSec'] === 60 && $fx[0]['batt'] === 77, json_encode($fx));
    $live = LiveTrips::start($did, $dev1, $sid, $now);
    Database::update('live_trips', ['last_ping_at' => date('Y-m-d H:i:s', $now - 20), 'last_lat' => 21.2, 'last_lng' => 72.9], 'id = :i', ['i' => (int) $live['id']]);
    $r = LiveTrips::storeCrewFix($busId, $did, [['lat' => 21.18, 'lng' => 72.84, 'acc' => 10, 't' => $now * 1000]], null, $now);
    check('…not while the bus\'s trip is live (the trip shows the coach)', $r['stored'] === false && ($r['running'] ?? false) === true);
    $logs = (int) Database::scalar("SELECT COUNT(*) FROM audit_logs WHERE (new_value LIKE '%21.1703%' OR detail LIKE '%21.1703%')", [], 0);
    check('…coordinates are never written to the audit log', $logs === 0);

    /* ================================================================= */
    section('4. manifest: fares still due + the pay link');
    $mk = static function (string $status, int $cod, float $total, array $seats, float $paid = 0.0) use ($sid): int {
        static $n = 0; $n++;
        $bid = Database::insert('bookings', ['pnr' => CT_TAG . $n . bin2hex(random_bytes(2)), 'contact_phone' => '9000009880',
            'total_amount' => $total, 'status' => $status, 'source' => 'admin', 'is_cod' => $cod]);
        $leg = Database::insert('booking_legs', ['booking_id' => $bid, 'schedule_id' => $sid, 'travel_date' => CT_DATE,
            'seat_count' => count($seats), 'boarding_stop' => 'Somewhere', 'fare_per_seat' => $total / max(1, count($seats))]);
        foreach ($seats as $seat) {
            Database::insert('booking_passengers', ['booking_id' => $bid, 'leg_id' => $leg, 'passenger_ref' => 'CT' . bin2hex(random_bytes(6)),
                'seat_no' => $seat, 'full_name' => 'Pax ' . $seat, 'id_type' => 'Citizenship', 'id_number' => 'X']);
        }
        if ($paid > 0) {
            Database::insert('payments', ['booking_id' => $bid, 'payment_ref' => 'CTP' . bin2hex(random_bytes(4)), 'method' => 'upi', 'mode' => 'utr',
                'amount' => $paid, 'currency' => 'INR', 'status' => 'verified']);
        }
        return $bid;
    };
    $bPending = $mk('pending', 0, 2500, ['A1', 'A2']);
    $bCod     = $mk('confirmed', 1, 1200, ['B1']);
    $bPaid    = $mk('confirmed', 0, 1900, ['C1'], 1900);
    $bPart    = $mk('confirmed', 1, 3000, ['D1', 'D2'], 1000);
    $pnrOf = static fn(int $b): string => (string) Database::scalar('SELECT pnr FROM bookings WHERE id = :i', ['i' => $b]);
    $mf = TripEvents::manifest($sid, $routeId, true);
    $pax = [];
    foreach ($mf['groups'] as $g) { foreach ($g['pax'] as $p) { $pax[$p['seat']] = $p; } }
    $p1 = $pax['A1']['pay'] ?? null;
    check('pending online booking: pay on the FIRST seat only', is_array($p1) && !isset($pax['A2']['pay']), json_encode($pax['A2'] ?? null));
    check('…{pnr, due (number), dueLabel, state, url} - the exact shape the app reads', is_array($p1) && array_keys($p1) === ['pnr', 'due', 'dueLabel', 'state', 'url']
        && $p1['pnr'] === $pnrOf($bPending) && $p1['due'] === 2500.0 && $p1['state'] === 'due' && str_contains($p1['dueLabel'], '2,500'), json_encode($p1, JSON_UNESCAPED_UNICODE));
    check('…url is absolute on the public site, with the ticket key', is_array($p1) && str_starts_with($p1['url'], 'https://www.shreehariglobal.in/smartpay.php?pnr=' . rawurlencode($pnrOf($bPending)) . '&k='), (string) ($p1['url'] ?? ''));
    $pc = $pax['B1']['pay'] ?? null;
    check('pay-at-boarding (COD) ticket: due, pay.php link', is_array($pc) && $pc['due'] === 1200.0 && $pc['state'] === 'due'
        && str_starts_with($pc['url'], 'https://www.shreehariglobal.in/pay.php?pnr='), json_encode($pc));
    check('a paid ticket carries no pay object', !isset($pax['C1']['pay']));
    $pp = $pax['D1']['pay'] ?? null;
    check('part-paid COD: only what is still due (3000 - 1000)', is_array($pp) && $pp['due'] === 2000.0 && !isset($pax['D2']['pay']));
    check('totals.dueSum (number) + dueCount', ($mf['totals']['dueSum'] ?? null) === 5700.0 && ($mf['totals']['dueCount'] ?? null) === 3
        && $mf['totals']['booked'] === 6, json_encode($mf['totals']));
    $plain = TripEvents::manifest($sid, $routeId);
    check('manifest() without pay (office / old callers): no pay, no dueSum, no fares', !str_contains((string) json_encode($plain), '"pay"')
        && !isset($plain['totals']['dueSum']) && !str_contains((string) json_encode($plain), '2500'));
    check('reading the list marks nothing paid', (string) Database::scalar('SELECT status FROM bookings WHERE id = :i', ['i' => $bPending]) === 'pending'
        && (int) Database::scalar("SELECT COUNT(*) FROM payments WHERE booking_id IN ($bPending, $bCod) AND status = 'verified'", [], 0) === 0);
    $info = TripEvents::tripInfo(LiveTrips::find((int) $live['id']), $now);
    check('tripInfo (the app\'s ?action=trip) carries the pay fields while driver_collect_on is on', isset($info['manifest']['totals']['dueSum']));
    Settings::set('driver_collect_on', false, 'bool', 'driver');
    $info = TripEvents::tripInfo(LiveTrips::find((int) $live['id']), $now);
    check('…and none when it is off', !isset($info['manifest']['totals']['dueSum']) && !str_contains((string) json_encode($info['manifest']), '"pay"'));
    Database::run('DELETE FROM settings WHERE skey = :k', ['k' => 'driver_collect_on']);
    Settings::flush();

    /* ================================================================= */
    section('5. TripExpense::addByDriver');
    $refused = static function (callable $f): string {
        try { $f(); return ''; } catch (RuntimeException $e) { return $e->getMessage(); }
    };
    check('a far-future trip is office-only (3 days back .. tomorrow for the crew)', str_contains($refused(fn() => TripExpense::addByDriver($did, $sid, 'toll', 100)), 'office'));
    $today = Seats::schedule($routeId, todayISO());
    $tsid  = (int) $today['id'];
    $made['today'][$tsid] = ['bus_id' => $today['bus_id'] ?? null, 'driver_id' => $today['driver_id'] ?? null];
    check('an unknown category is refused', $refused(fn() => TripExpense::addByDriver($did, $tsid, 'beer', 100)) !== '');
    check('amount 0 / negative is refused', $refused(fn() => TripExpense::addByDriver($did, $tsid, 'toll', 0)) !== '' && $refused(fn() => TripExpense::addByDriver($did, $tsid, 'toll', -5)) !== '');
    check('too big (over ₹3,00,000) is refused', $refused(fn() => TripExpense::addByDriver($did, $tsid, 'repair', 400000)) !== '');
    check('an unknown trip is refused', $refused(fn() => TripExpense::addByDriver($did, 0, 'toll', 100)) !== '');
    $eid = TripExpense::addByDriver($did, $tsid, 'diesel', 5000, 'INR', 55.5, 'Pump <b>near</b> Gorakhpur');
    $made['expenses'][] = $eid;
    $e = TripExpense::row($eid);
    check('diesel ₹5,000 + litres: one row on the trip, by this crew member, for the office to review', $e !== null && (int) $e['schedule_id'] === $tsid
        && (int) $e['driver_id'] === $did && $e['created_by'] === null && (string) $e['category'] === 'diesel' && (float) $e['diesel'] === 5000.0
        && (float) $e['total'] === 5000.0 && (float) $e['litres'] === 55.5 && str_starts_with((string) $e['note'], '[crew] ') && !str_contains((string) $e['note'], '<b>'), json_encode($e));
    $eid2 = TripExpense::addByDriver($did, $tsid, 'toll', 320, 'NPR');
    $made['expenses'][] = $eid2;
    $e2 = TripExpense::row($eid2);
    check('NPR is turned into INR at npr_per_inr for the total (the amount stays as typed)', $e2 !== null && (string) $e2['currency'] === 'NPR'
        && (float) $e2['amount'] === 320.0 && abs((float) $e2['total'] - round(320 / TripExpense::rate(), 2)) < 0.01);
    check('the same cost sent again within 2 minutes (no answer reached the phone) is the same row', TripExpense::addByDriver($did, $tsid, 'toll', 320, 'NPR') === $eid2
        && (int) Database::scalar('SELECT COUNT(*) FROM trip_expenses WHERE driver_id = :d AND schedule_id = :s AND category = :c', ['d' => $did, 's' => $tsid, 'c' => 'toll'], 0) === 1);
    check('audited as trip_expense.add_crew', Database::exists("SELECT 1 FROM audit_logs WHERE action = 'trip_expense.add_crew' AND entity_id = :i", ['i' => (string) $eid]));
    Settings::set('driver_expense_on', false, 'bool', 'driver');
    check('switch driver_expense_on off: refused', $refused(fn() => TripExpense::addByDriver($did, $tsid, 'toll', 100)) !== '' && TripEvents::expenseOn() === false);
    Database::run('DELETE FROM settings WHERE skey = :k', ['k' => 'driver_expense_on']);
    Settings::set('trip_expenses_on', false, 'bool', 'trip');
    check('switch trip_expenses_on off: refused too', $refused(fn() => TripExpense::addByDriver($did, $tsid, 'toll', 100)) !== '' && TripEvents::expenseOn() === false);
    Database::run('DELETE FROM settings WHERE skey = :k', ['k' => 'trip_expenses_on']);
    Settings::flush();
    $cfg = TripEvents::config();
    check('crew config: autoNav / collect / expense on by default + the expense categories {key, ne, en}', $cfg['autoNav'] === true && $cfg['collect'] === true
        && $cfg['expense'] === true && count($cfg['expenseCategories']) === count(TripExpense::CATEGORIES)
        && $cfg['expenseCategories'][0] === ['key' => 'diesel', 'ne' => 'डिजेल', 'en' => 'Diesel'], json_encode($cfg, JSON_UNESCAPED_UNICODE));

    /* ================================================================= */
    section('6. over HTTP: api/driver.php');
    $port = random_int(18100, 18900);
    $BASE = 'http://127.0.0.1:' . $port;
    $null = PHP_OS_FAMILY === 'Windows' ? 'NUL' : '/dev/null';
    $cmd  = [PHP_BINARY];
    if (($ini = php_ini_loaded_file()) !== false) { $cmd[] = '-c'; $cmd[] = $ini; }
    array_push($cmd, '-S', '127.0.0.1:' . $port, '-t', ROOT_PATH);
    $server = proc_open($cmd, [0 => ['pipe', 'r'], 1 => ['file', $null, 'w'], 2 => ['file', $null, 'w']], $pipes);
    $up = false;
    for ($i = 0; $i < 50 && !$up; $i++) { usleep(200000); $up = http($BASE . '/api/driver.php?action=me')[0] > 0; }
    check('php -S is up', $up);
    $tok = $login['token'];
    [$c, $j] = http($BASE . '/api/driver.php?action=me', $tok);
    $crew = $j['data']['crew'] ?? [];
    check('me: crew carries autoNav, collect, expense, expenseCategories, officePhone, officeTel, busId, busName', $c === 200
        && ($crew['autoNav'] ?? null) === true && ($crew['collect'] ?? null) === true && ($crew['expense'] ?? null) === true
        && is_array($crew['expenseCategories'] ?? null) && array_key_exists('officePhone', $crew) && array_key_exists('officeTel', $crew)
        && ($crew['busId'] ?? 0) === $busId && ($crew['busName'] ?? '') === 'CT1 Crew Coach', json_encode($j, JSON_UNESCAPED_UNICODE));
    check('me: the running trip of this phone', ($j['data']['trip']['tripId'] ?? 0) === (int) $live['id']);
    $trips = $j['data']['trips'] ?? [];
    $mineSeen = true;
    foreach ($trips as $x) {
        if (!is_bool($x['mine'] ?? null)) { $mineSeen = false; }
    }
    check('me: every departure says mine (bool), the crew\'s own first', $mineSeen && (static function (array $t): bool {
        $seenOther = false;
        foreach ($t as $x) { if (!$x['mine']) { $seenOther = true; } elseif ($seenOther) { return false; } }
        return true;
    })($trips));
    [$c, $j] = http($BASE . '/api/driver.php?action=trip&tripId=' . (int) $live['id'], $tok);
    $tot = $j['data']['manifest']['totals'] ?? [];
    check('?action=trip: totals.dueSum / dueCount and pay rows', $c === 200 && ($tot['dueSum'] ?? null) == 5700 && ($tot['dueCount'] ?? null) === 3
        && str_contains((string) json_encode($j['data']['manifest']), '"pay":{"pnr"'), json_encode($tot));
    [$c, $j] = http($BASE . '/api/driver.php', $tok, ['action' => 'expense', 'tripId' => (int) $live['id'], 'category' => 'toll', 'amount' => 'abc']);
    check('expense: amount not a number -> 422', $c === 422);
    [$c, $j] = http($BASE . '/api/driver.php', $tok, ['action' => 'expense', 'tripId' => (int) $live['id'], 'category' => 'toll', 'amount' => 100, 'currency' => 'USD']);
    check('expense: currency other than INR / NPR -> 422', $c === 422);
    [$c, $j] = http($BASE . '/api/driver.php', $tok, ['action' => 'expense', 'tripId' => (int) $live['id'], 'category' => 'toll', 'amount' => 100]);
    check('expense: a far-future trip -> 422 with the message (office only)', $c === 422 && is_string($j['error'] ?? null));
    [$c, $j] = http($BASE . '/api/driver.php', $login2['token'], ['action' => 'expense', 'tripId' => (int) $live['id'], 'category' => 'toll', 'amount' => 100]);
    check('expense: a phone that does not run the trip -> 409', $c === 409);
    /* a trip of TODAY on the second phone: the expense goes through */
    if (Database::exists('SELECT 1 FROM live_trips WHERE schedule_id = :s', ['s' => $tsid])) {
        echo "  \033[33mSKIP\033[0m  today's departure already has a live trip in this database\n";
    } else {
        $todayDep = 0;
        $probe = (int) strtotime(todayISO() . ' 12:00:00');
        foreach (LiveTrips::choosable($probe) as $x) { if ($x['scheduleId'] === $tsid) { $todayDep = (int) $x['depTs']; } }
        if ($todayDep > 0) {
            $tt = LiveTrips::start($did, $dev2, $tsid, $todayDep);
            [$c, $j] = http($BASE . '/api/driver.php', $login2['token'], ['action' => 'expense', 'tripId' => (int) $tt['id'],
                'category' => 'parking', 'amount' => 150, 'currency' => 'INR', 'note' => 'Bus park']);
            $newId = (int) ($j['data']['id'] ?? 0);
            if ($newId > 0) { $made['expenses'][] = $newId; }
            check('expense on today\'s trip -> {id}, a [crew] parking row', $c === 200 && $newId > 0
                && (string) (TripExpense::row($newId)['category'] ?? '') === 'parking' && (int) (TripExpense::row($newId)['driver_id'] ?? 0) === $did, json_encode($j));
            [$c, $j] = http($BASE . '/api/driver.php', $login2['token'], ['action' => 'expense', 'tripId' => (int) $tt['id'], 'category' => 'wine', 'amount' => 10]);
            check('expense: unknown category -> 422', $c === 422);
            Database::delete('live_trips', 'id = :i', ['i' => (int) $tt['id']]);
        } else {
            echo "  \033[33mSKIP\033[0m  today's departure is not choosable\n";
        }
    }
    /* busping: the first phone has a running trip -> stored false; end it, the parked fix is stored */
    LiveTrips::end((int) $live['id']);
    Database::delete('bus_crew_fix', 'bus_id = :b', ['b' => $busId]);
    [$c, $j] = http($BASE . '/api/driver.php', $tok, ['action' => 'busping', 'points' => [['lat' => 21.1901, 'lng' => 72.8401, 'acc' => 9, 't' => time() * 1000]], 'battery' => ['pct' => 55, 'charging' => false]]);
    check('busping (no trip running): stored, busId, parkSec', $c === 200 && ($j['data']['stored'] ?? false) === true && ($j['data']['busId'] ?? 0) === $busId
        && ($j['data']['parkSec'] ?? 0) > 0 && array_key_exists('trip', $j['data'] ?? []), json_encode($j));
    check('…the bus\'s row moved', abs((float) Database::scalar('SELECT lat FROM bus_crew_fix WHERE bus_id = :b', ['b' => $busId], 0) - 21.1901) < 1e-6);
    [$c, $j] = http($BASE . '/api/driver.php', $tok, ['action' => 'busping', 'points' => 'x']);
    check('busping: points not a list -> 422', $c === 422);
    Settings::set('driver_busping_on', false, 'bool', 'driver');
    [$c] = http($BASE . '/api/driver.php', $tok, ['action' => 'busping', 'points' => []]);
    check('busping: switch driver_busping_on off -> 503', $c === 503);
    Database::run('DELETE FROM settings WHERE skey = :k', ['k' => 'driver_busping_on']);
    Settings::flush();
    [$c] = http($BASE . '/api/driver.php', '', ['action' => 'busping', 'points' => []]);
    check('busping without a token -> 401', $c === 401);
} catch (Throwable $e) {
    check('no exception', false, $e->getMessage() . ' @ ' . $e->getFile() . ':' . $e->getLine());
} finally {
    if ($server !== null) { proc_terminate($server); proc_close($server); }
    $restoreSettings();
    $cleanup();
    $left = (int) Database::scalar("SELECT COUNT(*) FROM bookings WHERE pnr LIKE '" . CT_TAG . "%'", [], 0)
          + (int) Database::scalar('SELECT COUNT(*) FROM schedules WHERE travel_date = :d', ['d' => CT_DATE], 0)
          + (int) Database::scalar('SELECT COUNT(*) FROM drivers WHERE phone IN (:p, :q)', ['p' => CT_PHONE, 'q' => CT_PHONE2], 0)
          + (int) Database::scalar('SELECT COUNT(*) FROM buses WHERE bus_number = :n', ['n' => CT_BUS], 0);
    check('cleanup: no test rows left behind', $left === 0, (string) $left);
}

echo "\n  $PASS passed, $FAIL failed\n";
exit($FAIL > 0 ? 1 : 0);
