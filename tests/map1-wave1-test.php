<?php
/**
 * =====================================================================
 *  map1-wave1-test.php - Map Phase 1 Wave 1, server side (1 Dec 2026).
 *
 *  #47 no-GPS escalation (AdminAlerts::gpsSilentWatch, cron/alert-ring.php):
 *    - the gps_silent bell's link carries its trip (GPS_SILENT_LINK<id>)
 *    - an unopened bell older than alert_gps_escalate_min rings the OWNER once
 *      (AlertBus event gps_silent, 'once'), audited; not before the minutes
 *    - again only after 30 min, at most 3 per bell; nightly cap for all buses
 *    - stops (and closes a ring still showing) when the bell is read, Seen is
 *      tapped, the GPS is back or the trip is over; a not-yet-due trip is quiet
 *    - switch off = nothing; quiet hours = counted as due, never rung
 *    - the push carries no phone number; agents / counters never get it
 *  #49 tracker health (GpsHealth, admin/gps-center.php, api ?health=1):
 *    - red / amber / green / grey rules (pure), bus = best path, a grey path
 *      never hides a red one, switched-off trackers never make a bus red
 *    - read(): driver app / parked crew phone / trackers per bus
 *    - html(): escaped, no device id, no driver phone; same permission door
 *
 *  Fixture buses / routes / drivers are tagged M1T and removed at the end.
 *  The clock is today 13:00 (outside any test quiet hours this suite sets).
 *
 *    php -c .claude/php-dev.ini tests/map1-wave1-test.php
 * =====================================================================
 */
declare(strict_types=1);
if (PHP_SAPI !== 'cli') { http_response_code(403); exit('CLI only.'); }

/* ---- runner: one page in its own process (as tests/crew1-agent-location-test.php) ---- */
if (($argv[1] ?? '') === '--run') {
    // php this.php --run <page> <get as base64 JSON> <role> <id>
    $page = (string) $argv[2];
    $get  = json_decode((string) base64_decode((string) ($argv[3] ?? ''), true), true) ?: [];
    $role = (string) ($argv[4] ?? 'superadmin');
    $id   = (int) ($argv[5] ?? 1);
    $root = dirname(__DIR__);
    require_once $root . '/includes/bootstrap.php';
    if (DB_NAME !== 'shari_test') { fwrite(STDERR, "refusing: not shari_test\n"); exit(2); }
    $_SESSION = [];
    $_SESSION[ADMIN_SESSION_KEY] = ['id' => $id, 'username' => 'm1t_' . $role, 'full_name' => 'M1T ' . $role, 'role' => $role,
        'permissions' => [], 'last_seen' => time(), 'qk_ok' => true];
    $_SERVER['REQUEST_METHOD'] = 'GET';
    $_SERVER['SCRIPT_NAME']    = '/' . $page;
    $_SERVER['REQUEST_URI']    = '/' . $page . ($get !== [] ? '?' . http_build_query($get) : '');
    $_SERVER['HTTP_HOST']      = 'localhost';
    $_GET = $get;
    register_shutdown_function(static function (): void {
        $err = error_get_last();
        echo "\n@@META@@" . json_encode(['http' => http_response_code() ?: 200,
            'err' => $err !== null && in_array($err['type'], [E_ERROR, E_PARSE, E_CORE_ERROR, E_COMPILE_ERROR], true) ? $err['message'] : null]);
    });
    try {
        require $root . '/' . $page;
    } catch (Throwable $e) {
        http_response_code(500);
        echo "\nUNCAUGHT " . get_class($e) . ': ' . $e->getMessage() . ' @ ' . basename($e->getFile()) . ':' . $e->getLine();
    }
    exit(0);
}
/** @return array{http:int, body:string, err:string} */
function page(string $page, array $get = [], string $role = 'superadmin', int $id = 1): array {
    $ini = php_ini_loaded_file() ?: '';
    $cmd = escapeshellarg(PHP_BINARY) . ($ini !== '' ? ' -c ' . escapeshellarg($ini) : '') . ' -d extension=sodium ' . escapeshellarg(__FILE__)
         . ' --run ' . escapeshellarg($page) . ' ' . base64_encode((string) json_encode($get)) . ' ' . escapeshellarg($role) . ' ' . $id;
    $out  = (string) shell_exec($cmd . ' 2>&1');
    $meta = ['http' => 0, 'err' => null];
    $p = strrpos($out, '@@META@@');
    if ($p !== false) {
        $meta = json_decode(substr($out, $p + 8), true) ?: $meta;
        $out  = substr($out, 0, $p);
    }
    $unc = preg_match('/UNCAUGHT [^\n]+/', $out, $u) ? $u[0] : '';
    return ['http' => (int) ($meta['http'] ?? 0), 'body' => $out, 'err' => $unc . (string) ($meta['err'] ?? '')];
}

require_once dirname(__DIR__) . '/includes/bootstrap.php';
if (DB_NAME !== 'shari_test') { exit("refuse: DB_NAME is not shari_test\n"); }
require_once INCLUDE_PATH . '/adminalerts.php';
require_once INCLUDE_PATH . '/alertbus.php';
require_once INCLUDE_PATH . '/livetrips.php';
require_once INCLUDE_PATH . '/gpshealth.php';

const M1_CODE  = 'M1T';
const M1_FROM  = 'M1 Test A';
const M1_BUS   = 'M1-TEST-4701';
const M1_BUS2  = 'M1-TEST-4702';
const M1_PHONE = '9000004701';
const M1_UID   = 'M1TESTUID4701SECRET';

$ROOT = dirname(__DIR__);
$PASS = 0; $FAIL = 0;
function check(string $l, bool $ok, string $extra = ''): void {
    global $PASS, $FAIL;
    if ($ok) { $PASS++; echo "  \033[32mPASS\033[0m  $l" . ($extra !== '' ? " — $extra" : '') . "\n"; }
    else     { $FAIL++; echo "  \033[31mFAIL\033[0m  $l" . ($extra !== '' ? " — $extra" : '') . "\n"; }
}
$sql = static fn(int $ts): string => date('Y-m-d H:i:s', $ts);
$src = static fn(string $f): string => (string) file_get_contents($ROOT . '/' . $f);

$touched = ['alert_gps_escalate_on', 'alert_gps_escalate_min', 'alert_gps_escalate_max', 'alert_bus_on', 'alert_role_prefs', 'alert_matrix', 'gps_trackers_on'];
$saved   = [];
foreach ($touched as $k) {
    $saved[$k] = Database::fetch('SELECT svalue, stype, sgroup, is_public FROM settings WHERE skey = :k', ['k' => $k]);
}
$restore = static function () use ($saved): void {
    foreach ($saved as $k => $row) {
        if ($row === null) {
            Database::run('DELETE FROM settings WHERE skey = :k', ['k' => $k]);
        } else {
            Database::run('INSERT INTO settings (skey, svalue, stype, sgroup, is_public) VALUES (:k, :v, :t, :g, :p)
                 ON DUPLICATE KEY UPDATE svalue = VALUES(svalue), stype = VALUES(stype)',
                ['k' => $k, 'v' => $row['svalue'], 't' => $row['stype'], 'g' => $row['sgroup'], 'p' => (int) $row['is_public']]);
        }
    }
    Settings::flush();
};
$bellIds = [];
$tripIds = [];
$cleanup = static function () use (&$bellIds, &$tripIds): void {
    foreach ($bellIds as $n) {
        Database::run('DELETE FROM alert_events WHERE src_key LIKE :k', ['k' => 'gpsesc:' . (int) $n . ':%']);
    }
    foreach ($tripIds as $t) {
        Database::run("DELETE FROM audit_logs WHERE action = 'map.gps_escalate' AND entity_type = 'live_trip' AND entity_id = :t", ['t' => (string) $t]);
    }
    Database::run("DELETE FROM notifications WHERE audience = 'admin' AND (link LIKE :l OR title LIKE '%M1 Test%')", ['l' => AdminAlerts::GPS_SILENT_LINK . '%']);
    foreach (Database::fetchAll("SELECT id FROM routes WHERE route_code LIKE '" . M1_CODE . "%' AND from_city = :f", ['f' => M1_FROM]) as $r) {
        Database::delete('live_trips', 'route_id = :r', ['r' => (int) $r['id']]);
        Database::delete('schedules', 'route_id = :r', ['r' => (int) $r['id']]);
        Database::delete('routes', 'id = :r', ['r' => (int) $r['id']]);
    }
    foreach ([M1_BUS, M1_BUS2] as $bn) {
        $bid = (int) Database::scalar('SELECT id FROM buses WHERE bus_number = :b', ['b' => $bn], 0);
        if ($bid > 0) {
            try { Database::run('DELETE FROM bus_crew_fix WHERE bus_id = :b', ['b' => $bid]); } catch (Throwable $e) {}
            Database::delete('buses', 'id = :b', ['b' => $bid]);   // gps_trackers cascade
        }
    }
    Database::delete('drivers', 'phone = :p', ['p' => M1_PHONE]);
};

if (!LiveTrips::available() || !AlertBus::ready()) {
    check('live tracking + alert bus tables exist', false);
    echo "\n  $PASS passed, $FAIL failed\n";
    exit(1);
}

$cleanup();
try {
    Settings::set('alert_bus_on', true, 'bool', 'alerts');
    Settings::set('alert_role_prefs', [], 'json', 'alerts');      // no quiet hours
    Database::run("DELETE FROM settings WHERE skey IN ('alert_matrix', 'alert_gps_escalate_on', 'alert_gps_escalate_min', 'alert_gps_escalate_max')");
    Settings::flush();

    $now   = strtotime('today 13:00:00');
    $tag   = substr(strtoupper(bin2hex(random_bytes(3))), 0, 6);
    $route = Database::insert('routes', ['route_code' => M1_CODE . $tag, 'from_city' => M1_FROM, 'to_city' => 'M1 Test B',
        'dep_time' => '10:00:00', 'arr_time' => '20:00:00', 'is_active' => 0]);
    $bus   = Database::insert('buses', ['bus_number' => M1_BUS, 'bus_name' => 'M1 Test coach', 'is_active' => 1]);
    $bus2  = Database::insert('buses', ['bus_number' => M1_BUS2, 'bus_name' => 'M1 Test idle coach', 'is_active' => 1]);
    $drv   = Database::insert('drivers', ['full_name' => 'Mone Testdriver', 'phone' => M1_PHONE, 'role' => 'driver', 'is_active' => 1]);
    $n = 0;
    $trip = static function (array $f) use (&$n, &$tripIds, $route, $sql, $now): int {
        $n++;
        $id = Database::insert('live_trips', $f + [
            'trip_ref' => 'M1T' . $n . '-' . bin2hex(random_bytes(4)), 'route_id' => $route,
            'departure_at' => $sql($now - 2 * 3600), 'started_at' => $sql($now - 2 * 3600), 'status' => 'running',
        ]);
        $tripIds[] = $id;
        return $id;
    };
    $bell = static function (int $tripId, int $at, int $read = 0) use (&$bellIds, $sql): int {
        $id = Database::insert('notifications', ['audience' => 'admin', 'icon' => '📡', 'title' => 'GPS silent 30 min · M1 Test',
            'body' => 'M1 Test bell', 'link' => AdminAlerts::GPS_SILENT_LINK . $tripId, 'is_read' => $read, 'created_at' => $sql($at)]);
        $bellIds[] = $id;
        return $id;
    };
    $rings = static fn(int $bellId): array => Database::fetchAll('SELECT * FROM alert_events WHERE src_key LIKE :k ORDER BY id', ['k' => 'gpsesc:' . $bellId . ':%']);

    echo "-- #47 rule, event, link --\n";
    check('rule gps_escalate is listed, on by default, 15 min / 6 a night',
        isset(AdminAlerts::RULES['gps_escalate']) && AdminAlerts::RULES['gps_escalate'][2] === true
        && AdminAlerts::prefs()['gps_escalate']['min'] === 15 && AdminAlerts::prefs()['gps_escalate']['max'] === 6);
    check('AlertBus event gps_silent rings the owner only by default',
        isset(AlertBus::EVENTS['gps_silent']) && AlertBus::EVENTS['gps_silent'][4] === true && AlertBus::EVENTS['gps_silent'][5] === ['superadmin']);
    $row = ['event' => 'gps_silent', 'src_key' => 'gpsesc:1:1', 'actor_admin_id' => null, 'desk_code' => null];
    check('an agent / a counter never sees it; the owner does',
        !AlertBus::visibleTo(['id' => 99001, 'role' => 'agent'], $row) && !AlertBus::visibleTo(['id' => 99002, 'role' => 'counter'], $row)
        && AlertBus::visibleTo(['id' => 1, 'role' => 'superadmin'], $row));
    $cron = $src('cron/alert-ring.php');
    check('cron/alert-ring.php runs gpsSilentWatch before deliver',
        ($a = strpos($cron, 'AdminAlerts::gpsSilentWatch()')) !== false && ($b = strpos($cron, 'AlertBus::deliver(')) !== false && $a < $b);

    $tA = $trip(['bus_id' => $bus, 'driver_id' => $drv, 'last_ping_at' => $sql($now - 40 * 60), 'last_lat' => 26.0, 'last_lng' => 82.0]);
    $prefs = [];
    foreach (AdminAlerts::RULES as $rule => [, , , $params]) {
        $prefs[$rule] = ['on' => $rule === 'gps_silent'];
        foreach ($params as $p => [, $def]) { $prefs[$rule][$p] = (int) $def; }
    }
    $fw = array_values(array_filter(AdminAlerts::fleetWatch($prefs, $now), static fn(array $a): bool => str_starts_with($a['key'], 'gpssilent:' . $tA . ':')));
    check('the gps_silent bell links to its trip', count($fw) === 1 && $fw[0]['link'] === AdminAlerts::GPS_SILENT_LINK . $tA, $fw[0]['link'] ?? 'none');
    check('...and that link passes the bell\'s own link filter', preg_match('~^/admin/[A-Za-z0-9_.\-/]+(\?[A-Za-z0-9_.\-=&%+]*)?$~', AdminAlerts::GPS_SILENT_LINK . $tA) === 1);

    echo "-- #47 ringing --\n";
    $bA = $bell($tA, $now - 20 * 60);
    $tY = $trip(['bus_id' => $bus2, 'last_ping_at' => $sql($now - 25 * 60)]);
    $bY = $bell($tY, $now - 10 * 60);                                        // younger than 15 min
    $r1 = AdminAlerts::gpsSilentWatch($now);
    $ra = $rings($bA);
    check('an unopened bell 20 min old rings the owner once', count($ra) === 1 && $ra[0]['event'] === 'gps_silent' && (int) $ra[0]['ring'] === 1
        && $ra[0]['src_key'] === 'gpsesc:' . $bA . ':1', json_encode($r1));
    check('...the ring links to the bell\'s trip, says 1/3, carries no phone number',
        ($ra[0]['link'] ?? '') === AdminAlerts::GPS_SILENT_LINK . $tA && str_contains((string) $ra[0]['body'], '1/3')
        && !str_contains((string) $ra[0]['title'] . $ra[0]['body'], M1_PHONE) && str_contains((string) $ra[0]['title'], 'GPS'),
        ($ra[0]['title'] ?? '') . ' | ' . ($ra[0]['body'] ?? ''));
    check('...rings once (one repeat slot), not for the whole ring window',
        $ra !== [] && strtotime((string) $ra[0]['ring_until']) - strtotime((string) $ra[0]['created_at']) === AlertBus::cfg()['repeat']);
    check('...and is audited (map.gps_escalate on the trip)',
        Database::exists("SELECT 1 FROM audit_logs WHERE action = 'map.gps_escalate' AND entity_type = 'live_trip' AND entity_id = :t", ['t' => (string) $tA]));
    check('a bell only 10 min old is not due yet', $rings($bY) === []);
    AdminAlerts::gpsSilentWatch($now + 60);
    check('a minute later: no second ring (30 min gap)', count($rings($bA)) === 1);
    AdminAlerts::gpsSilentWatch($now + 31 * 60);
    check('31 min later: ring 2', count($rings($bA)) === 2 && str_contains((string) $rings($bA)[1]['body'], '2/3'));
    check('...and the 10-min bell is now due too (rung once)', count($rings($bY)) === 1);
    AdminAlerts::gpsSilentWatch($now + 62 * 60);
    AdminAlerts::gpsSilentWatch($now + 93 * 60);
    AdminAlerts::gpsSilentWatch($now + 124 * 60);
    check('at most 3 rings per bell', count($rings($bA)) === 3);

    echo "-- #47 what stops it --\n";
    $mkOpen = static function (int $bellId, int $at) use ($sql): int {
        return Database::insert('alert_events', ['event' => 'gps_silent', 'src_key' => 'gpsesc:' . $bellId . ':1', 'title' => 'M1 Test open ring',
            'body' => '', 'icon' => '📡', 'ring' => 1, 'created_at' => $sql($at), 'ring_until' => $sql($at + 3600)]);
    };
    $tR = $trip(['last_ping_at' => $sql($now - 50 * 60)]);
    $bR = $bell($tR, $now - 30 * 60);
    $oR = $mkOpen($bR, $now - 5 * 60);
    Database::run('UPDATE notifications SET is_read = 1, read_at = NOW() WHERE id = :i', ['i' => $bR]);
    $tB = $trip(['last_ping_at' => $sql($now - 2 * 60)]);                    // GPS back after the bell
    $bB = $bell($tB, $now - 30 * 60);
    $oB = $mkOpen($bB, $now - 5 * 60);
    $tE = $trip(['last_ping_at' => $sql($now - 60 * 60), 'status' => 'completed', 'ended_at' => $sql($now - 10 * 60)]);
    $bE = $bell($tE, $now - 40 * 60);
    $tF = $trip(['departure_at' => $sql($now + 3600), 'started_at' => $sql($now - 3600), 'last_ping_at' => $sql($now - 50 * 60)]);
    $bF = $bell($tF, $now - 30 * 60);
    $tS = $trip(['last_ping_at' => $sql($now - 50 * 60)]);
    $bS = $bell($tS, $now - 30 * 60);
    $oS = $mkOpen($bS, $now - 40 * 60);                                      // its ring 1, 40 min ago …
    Database::run('UPDATE alert_events SET acked_at = :a, ring_until = :b WHERE id = :i', ['a' => $sql($now - 35 * 60), 'b' => $sql($now - 35 * 60), 'i' => $oS]);   // … Seen
    $w = AdminAlerts::gpsSilentWatch($now);
    check('a READ bell never rings, and its ring still showing is closed',
        count($rings($bR)) === 1 && strtotime((string) Database::scalar('SELECT ring_until FROM alert_events WHERE id = :i', ['i' => $oR])) <= $now, json_encode($w));
    check('GPS back after the bell: no ring, the open ring is closed',
        count($rings($bB)) === 1 && strtotime((string) Database::scalar('SELECT ring_until FROM alert_events WHERE id = :i', ['i' => $oB])) <= $now);
    check('a finished trip never rings', $rings($bE) === []);
    check('a trip not yet due on the road never rings', $rings($bF) === []);
    check('Seen tapped on an earlier ring: no more rings for that bell', count($rings($bS)) === 1);

    echo "-- #47 switch, quiet hours, nightly cap --\n";
    $tQ = $trip(['last_ping_at' => $sql($now - 50 * 60)]);
    $bQ = $bell($tQ, $now - 30 * 60);
    Settings::set('alert_gps_escalate_on', false, 'bool', 'alerts');
    $w = AdminAlerts::gpsSilentWatch($now);
    check('switch off: nothing rings', !empty($w['off']) && $rings($bQ) === []);
    Database::run("DELETE FROM settings WHERE skey = 'alert_gps_escalate_on'");
    Settings::set('alert_role_prefs', ['superadmin' => ['quiet_from' => '00:00', 'quiet_to' => '23:59']], 'json', 'alerts');
    Settings::flush();
    $w = AdminAlerts::gpsSilentWatch($now);
    check('the owner\'s quiet hours: due but not rung (and not counted)', !empty($w['quiet']) && $w['due'] >= 1 && $rings($bQ) === [], json_encode($w));
    Settings::set('alert_role_prefs', [], 'json', 'alerts');
    $tQ2 = $trip(['last_ping_at' => $sql($now - 50 * 60)]);
    $bQ2 = $bell($tQ2, $now - 30 * 60);
    $tonight = (int) Database::scalar("SELECT COUNT(*) FROM alert_events WHERE event = 'gps_silent' AND src_key LIKE 'gpsesc:%' AND created_at >= :n",
        ['n' => date('Y-m-d', $now - 43200) . ' 12:00:00'], 0);
    Settings::set('alert_gps_escalate_max', $tonight + 1, 'int', 'alerts');
    Settings::flush();
    $w = AdminAlerts::gpsSilentWatch($now);
    check('the nightly cap holds: one of two due buses rings, the other waits', count($rings($bQ)) + count($rings($bQ2)) === 1 && !empty($w['capped']), json_encode($w));
    Database::run("DELETE FROM settings WHERE skey = 'alert_gps_escalate_max'");
    Settings::flush();
    check('gpsSilentWatch never throws on a missing trip', is_array(AdminAlerts::gpsSilentWatch($now)) && $bell(999999999, $now - 30 * 60) > 0
        && is_array(AdminAlerts::gpsSilentWatch($now)));

    echo "-- #49 rules (pure) --\n";
    check('fix 1 min old = green, 5 min = amber', GpsHealth::rag($now - 60, $now, true) === 'green' && GpsHealth::rag($now - 300, $now, true) === 'amber');
    check('15 min old: red on duty, grey off duty', GpsHealth::rag($now - 900, $now, true) === 'red' && GpsHealth::rag($now - 900, $now, false) === 'grey');
    check('never: red on duty', GpsHealth::rag(null, $now, true) === 'red');
    check('bus = best path', GpsHealth::busState([['state' => 'red'], ['state' => 'green']], true) === 'green'
        && GpsHealth::busState([['state' => 'red'], ['state' => 'amber']], true) === 'amber');
    check('a grey path never hides a red one on duty', GpsHealth::busState([['state' => 'grey'], ['state' => 'red']], true) === 'red');
    check('no path: red on duty, grey off duty', GpsHealth::busState([], true) === 'red' && GpsHealth::busState([], false) === 'grey');
    check('ago() reads Nepali first', str_starts_with(GpsHealth::ago($now - 300, $now), '5 मिनेट अघि') && str_contains(GpsHealth::ago(null, $now), 'never'));

    echo "-- #49 read + html --\n";
    Database::run("UPDATE live_trips SET status = 'completed', ended_at = :e WHERE id IN (" . implode(',', array_map('intval', $tripIds)) . ')', ['e' => $sql(time() - 60)]);
    $tH = $trip(['bus_id' => $bus, 'driver_id' => $drv, 'departure_at' => $sql(time() - 3600), 'started_at' => $sql(time() - 3600), 'last_ping_at' => $sql(time() - 30)]);
    Database::insert('gps_trackers', ['bus_id' => $bus, 'label' => '<b>M1 box</b>', 'device_uid' => M1_UID, 'kind' => 'hardware',
        'is_active' => 1, 'last_seen' => $sql(time() - 1200), 'last_fix_at' => $sql(time() - 1200), 'last_lat' => 26.0, 'last_lng' => 82.0, 'last_batt' => 15]);
    Database::insert('gps_trackers', ['bus_id' => $bus2, 'label' => 'M1 off phone', 'device_uid' => M1_UID . 'B', 'kind' => 'phone', 'is_active' => 0]);
    Settings::set('gps_trackers_on', true, 'bool', 'automation');
    Settings::flush();
    $h   = GpsHealth::read();
    $one = static fn(int $id): ?array => array_values(array_filter($h['buses'], static fn(array $b): bool => $b['busId'] === $id))[0] ?? null;
    $b1  = $one($bus);
    $b2  = $one($bus2);
    $kinds = $b1 !== null ? array_column($b1['paths'], 'state', 'kind') : [];
    check('a bus on a trip pinging 30 s ago is green (driver app green, its stale box red)',
        $b1 !== null && $b1['state'] === 'green' && $b1['onTrip'] && ($kinds['driver_app'] ?? '') === 'green' && ($kinds['hardware'] ?? '') === 'red', json_encode($kinds));
    check('a bus with only a switched-off tracker and no duty is grey (not red)', $b2 !== null && $b2['state'] === 'grey' && (int) $b2['canSpeak'] === 0);
    $order = array_map(static fn(array $b): string => $b['state'], $h['buses']);
    $rank  = ['red' => 0, 'amber' => 1, 'green' => 2, 'grey' => 3];
    $sorted = true;
    for ($i = 1; $i < count($order); $i++) { if ($rank[$order[$i - 1]] > $rank[$order[$i]]) { $sorted = false; } }
    check('red buses come first', $sorted, implode(',', $order));
    $html = GpsHealth::html($h);
    check('html: the label is escaped, no device id, no driver phone or name',
        str_contains($html, '&lt;b&gt;M1 box&lt;/b&gt;') && !str_contains($html, '<b>M1 box') && !str_contains($html, M1_UID)
        && !str_contains($html, M1_PHONE) && !str_contains($html, 'Testdriver'));
    check('html: Nepali first, battery warning, one row per bus with its light', str_contains($html, 'GPS ठीक छ · GPS OK') && str_contains($html, '🔋 15% ⚠️')
        && str_contains($html, 'data-bus="' . $bus . '"') && str_contains($html, 'gh-bus green'));

    echo "-- #49 page + door --\n";
    $api = $src('admin/api/gps-fleet.php');
    check('the API door is unchanged (buses.view, else schedules.view) and health sits behind it',
        str_contains($api, "admin_boot(Auth::can('buses.view') ? 'buses.view' : 'schedules.view')")
        && strpos($api, 'admin_boot(') < strpos($api, "\$_GET['health']"));
    check('the page door is unchanged (buses.view)', str_contains($src('admin/gps-center.php'), "admin_boot('buses.view')"));
    $view = $src('admin/_gps-center-view.php');
    check('the page shows the health panel and the new script stamp',
        str_contains($view, 'id="gcHealth"') && str_contains($view, 'GpsHealth::html($health)') && str_contains($view, 'gps-center.js?v=20261201map1'));
    check('360 px: rows wrap, 44 px tap rows', str_contains($view, '.gh-bus summary{display:flex;flex-wrap:wrap') && str_contains($view, 'min-height:44px'));
    $js = $src('assets/nav/gps-center.js');
    check('the page refreshes the list every 30 s, keeping open rows open',
        str_contains($js, "/admin/api/gps-fleet.php?health=1") && str_contains($js, 'setTimeout(healthPoll,30000)') && str_contains($js, 'd.open=true'));
    check('the advanced trackers page links to it', str_contains($src('admin/gps-trackers.php'), '/admin/gps-center.php#gcHealth'));

    echo "-- #49 the real pages, per role --\n";
    $mkAdmin = static function (string $u, string $role): int {
        Database::run('DELETE FROM admins WHERE username = :u', ['u' => $u]);
        return Database::insert('admins', ['username' => $u, 'password_hash' => password_hash('x-' . bin2hex(random_bytes(6)), PASSWORD_DEFAULT),
            'full_name' => 'M1T ' . $role, 'phone' => '9800004701', 'role' => $role, 'is_active' => 1, 'must_change_pw' => 0]);
    };
    $owner = (int) (Database::scalar("SELECT id FROM admins WHERE role = 'superadmin' AND is_active = 1 ORDER BY id LIMIT 1", [], 0) ?: $mkAdmin('m1t_owner', 'superadmin'));
    $opsId = $mkAdmin('m1t_ops', 'operations');
    $agId  = $mkAdmin('m1t_agent', 'agent');
    try {
        $r = page('admin/gps-center.php', [], 'superadmin', $owner);
        check('owner: the GPS centre opens with the health panel and the fixture bus row',
            $r['http'] === 200 && $r['err'] === '' && str_contains($r['body'], 'id="gcHealth"') && str_contains($r['body'], 'data-bus="' . $bus . '"')
            && !str_contains($r['body'], M1_UID . '"') , 'http ' . $r['http'] . ' ' . $r['err']);
        $r = page('admin/api/gps-fleet.php', ['health' => '1'], 'superadmin', $owner);
        $j = json_decode(trim($r['body']), true);
        check('owner: ?health=1 answers counts + html', $r['http'] === 200 && ($j['ok'] ?? false) === true && isset($j['data']['counts']['red'])
            && str_contains((string) ($j['data']['html'] ?? ''), 'gh-list'), 'http ' . $r['http'] . ' ' . substr(trim($r['body']), 0, 120));
        $r = page('admin/api/gps-fleet.php', [], 'superadmin', $owner);
        $j = json_decode(trim($r['body']), true);
        check('owner: without ?health the fleet snapshot is unchanged', ($j['ok'] ?? false) === true && isset($j['data']['devices']));
        $canOps = ($rp = static fn(string $r, string $p): bool => in_array($p, Auth::rolePermissions($r), true))('operations', 'buses.view') || $rp('operations', 'schedules.view');
        $r = page('admin/api/gps-fleet.php', ['health' => '1'], 'operations', $opsId);
        check('operations: the same door as before (' . ($canOps ? 'allowed' : 'refused') . ')',
            $canOps ? $r['http'] === 200 : $r['http'] !== 200, 'http ' . $r['http']);
        $canAg = $rp('agent', 'buses.view') || $rp('agent', 'schedules.view');
        $r = page('admin/api/gps-fleet.php', ['health' => '1'], 'agent', $agId);
        check('agent: the same door as before (' . ($canAg ? 'allowed' : 'refused') . ')', $canAg ? $r['http'] === 200 : $r['http'] !== 200, 'http ' . $r['http']);
        $r = page('admin/gps-center.php', [], 'agent', $agId);
        check('agent: the GPS centre page stays closed unless the role holds buses.view',
            $rp('agent', 'buses.view') ? $r['http'] === 200 : !str_contains($r['body'], 'id="gcHealth"'), 'http ' . $r['http']);
    } finally {
        Database::run("DELETE FROM admins WHERE username IN ('m1t_owner', 'm1t_ops', 'm1t_agent')");
    }
} catch (Throwable $e) {
    check('no exception', false, get_class($e) . ': ' . $e->getMessage() . ' @ ' . basename($e->getFile()) . ':' . $e->getLine());
} finally {
    $restore();
    $cleanup();
}

echo "\n  $PASS passed, $FAIL failed\n";
exit($FAIL === 0 ? 0 : 1);
