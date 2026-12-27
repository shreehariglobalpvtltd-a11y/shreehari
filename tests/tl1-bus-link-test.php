<?php
/** tl1-bus-link-test.php (27 Dec 2026) - the signed link of one bus, where a bus is (live / old / timetable), the 36 h drive, the arrival day. Test databases only. */
declare(strict_types=1);
if (PHP_SAPI !== 'cli') { http_response_code(403); exit('CLI only.'); }
if (($argv[1] ?? '') === '--may') {                         // who may hand out which link, as that person
    $_SERVER += ['REQUEST_METHOD' => 'GET', 'HTTP_HOST' => 'localhost', 'REMOTE_ADDR' => '127.0.0.1', 'HTTP_USER_AGENT' => 'tl1'];
    require_once dirname(__DIR__) . '/api/_init.php'; require_once INCLUDE_PATH . '/buslink.php';
    if (session_status() !== PHP_SESSION_ACTIVE) { @session_start(); }
    $u = Database::fetch('SELECT id, username, full_name, role FROM admins WHERE id = :i', ['i' => (int) $argv[2]]);
    if ($u) { $_SESSION[ADMIN_SESSION_KEY] = $u + ['permissions' => [], 'last_seen' => time(), 'qk_ok' => true]; }
    exit('=' . (BusLink::mayMake('p') ? 'p' : '') . (BusLink::mayMake('c') ? 'c' : '') . (BusLink::mayMake('x') ? 'x' : '') . '=');
}
require_once dirname(__DIR__) . '/includes/bootstrap.php';
if (!str_contains(DB_NAME, 'test')) { exit("Refusing to run: not a test database.\n"); }
foreach (['fare', 'seats', 'qr', 'pdf', 'ticket', 'booking', 'notify', 'quickticket', 'offlinequeue', 'advancepay', 'counterdesk', 'buslink', 'buswhere', 'gpstrackers', 'tripstatus', 'crewduty'] as $f) { require_once INCLUDE_PATH . '/' . $f . '.php'; }
const BASE = 'http://127.0.0.1:8872'; const PLATE = 'TL1-T-9999'; const SLOT = 9; const PH = '90000099';
$pass = 0; $fail = 0;
function check(string $l, bool $ok, string $x = ''): void { global $pass, $fail; $ok ? $pass++ : $fail++; echo '  ' . ($ok ? 'PASS' : 'FAIL') . "  $l" . (!$ok && $x !== '' ? " - $x" : '') . "\n"; }
function u4(): string { $d = random_bytes(16); $d[6] = chr((ord($d[6]) & 0x0f) | 0x40); $d[8] = chr((ord($d[8]) & 0x3f) | 0x80); return vsprintf('%s%s-%s-%s-%s-%s%s%s', str_split(bin2hex($d), 4)); }
function web(string $path): array { $c = curl_init(BASE . $path); curl_setopt_array($c, [CURLOPT_RETURNTRANSFER => true, CURLOPT_HEADER => true, CURLOPT_TIMEOUT => 25]); $r = (string) curl_exec($c); $h = (int) curl_getinfo($c, CURLINFO_HEADER_SIZE); $o = ['code' => (int) curl_getinfo($c, CURLINFO_HTTP_CODE), 'head' => strtolower(substr($r, 0, $h)), 'body' => substr($r, $h)]; curl_close($c); return $o + ['j' => json_decode($o['body'], true)]; }
$qs = static fn(string $url): string => (string) parse_url($url, PHP_URL_QUERY);
$arr = static function (string $url): array { parse_str((string) parse_url($url, PHP_URL_QUERY), $q); return $q; };
$made = []; $server = null; $drivers = []; $adv = Settings::getBool('advance_desk_on', false);
$clean = static function () use (&$made, &$drivers): void {
    foreach ($made as $u) { Database::delete('offline_requests', 'uuid = :u', ['u' => $u]); }
    foreach (Database::fetchAll("SELECT id FROM bookings WHERE contact_phone LIKE '%" . PH . "%'") as $b) { try { Seats::releaseBooking((int) $b['id']); } catch (Throwable $e) {} Database::delete('agent_ledger', 'booking_id = :b', ['b' => (int) $b['id']]); Database::delete('bookings', 'id = :b', ['b' => (int) $b['id']]); }
    foreach (Database::fetchAll('SELECT id FROM buses WHERE bus_number = :n', ['n' => PLATE]) as $b) {
        foreach (Database::fetchAll('SELECT id FROM schedules WHERE bus_id = :b', ['b' => (int) $b['id']]) as $s) {
            foreach (Database::fetchAll('SELECT id FROM live_trips WHERE schedule_id = :s', ['s' => (int) $s['id']]) as $t) { Database::delete('trip_locations', 'trip_id = :t', ['t' => (int) $t['id']]); Database::delete('live_trips', 'id = :t', ['t' => (int) $t['id']]); }
            Database::delete('trip_status', 'schedule_id = :s', ['s' => (int) $s['id']]); Database::delete('schedules', 'id = :s', ['s' => (int) $s['id']]);
        }
        Database::delete('gps_trackers', 'bus_id = :b', ['b' => (int) $b['id']]); Database::delete('buses', 'id = :b', ['b' => (int) $b['id']]);
    }
    foreach ($drivers as $d) { Database::delete('drivers', 'id = :d', ['d' => $d]); }
    Database::query("DELETE FROM nav_places WHERE osm_ref LIKE 'tl1-%'"); Database::query("DELETE FROM rate_limits WHERE bucket LIKE 'bus_live%'"); PlaceName::reset();
};
try {
    $clean();
    $R2 = Database::fetch("SELECT * FROM routes WHERE from_city = 'Surat' AND to_city = 'Rupaidiha' AND is_active = 1 LIMIT 1"); $R7 = Database::fetch("SELECT * FROM routes WHERE from_city = 'Rupaidiha' AND to_city = 'Surat' AND is_active = 1 LIMIT 1");
    $A = Database::fetch("SELECT * FROM admins WHERE is_active = 1 AND role = 'superadmin' ORDER BY id LIMIT 1"); $AG = Database::fetch("SELECT * FROM admins WHERE is_active = 1 AND role = 'agent' ORDER BY id LIMIT 1");
    $bus = (int) Database::insert('buses', ['bus_number' => PLATE, 'bus_name' => 'TL1 Test', 'total_seats' => 72, 'is_active' => 1]);
    $trip = static fn(array $r, string $d, array $x = []): int => (int) Database::insert('schedules', $x + ['route_id' => (int) $r['id'], 'travel_date' => $d, 'slot' => SLOT, 'status' => 'scheduled', 'total_seats' => 72, 'bus_id' => $bus]);
    $D = addDaysISO(todayISO(), 55); $H = 3600; $hh = static fn(int $sid, int $t): array => BusWhere::of($sid, $t);

    echo "-- the link --\n";
    $f = $trip($R2, $D, ['dep_time_override' => '14:30:00', 'delay_minutes' => 45]); $g = $trip($R7, addDaysISO($D, 6));
    $dep = strtotime("$D 14:30:00") + 45 * 60; $p = $arr(BusLink::url($f, 'p')); $c = $arr(BusLink::url($f, 'c')); $o = $arr(BusLink::url($g, 'p'));
    check('a link ends 60 h after departure, with that day\'s own time and the delay', (int) $p['e'] === $dep + 60 * $H && BusLink::expiry($f) === $dep + 60 * $H, (string) $p['e']);
    check('it opens its own bus with its own role', BusLink::check($p) === ['sid' => $f, 'role' => 'p', 'exp' => (int) $p['e']] && (BusLink::check($c)['role'] ?? '') === 'c');
    $bad = ['p made c' => ['r' => 'c'] + $p, 'c made p' => ['r' => 'p'] + $c, 'another bus' => ['s' => (string) $g] + $p, 'a longer life' => ['e' => (string) ((int) $p['e'] + 1)] + $p, 'one letter of the key' => ['k' => ($p['k'][0] === 'a' ? 'b' : 'a') . substr($p['k'], 1)] + $p, 'no key' => ['k' => ''] + $p, 'a list for a key' => ['k' => ['x']] + $p, 'another role' => ['r' => 'x'] + $p, 'a number with a tail' => ['s' => $p['s'] . 'x'] + $p];
    foreach ($bad as $n => $q) { check("refused: $n", BusLink::check($q) === null); }
    check('it works to its last second, not after', BusLink::check($p, (int) $p['e']) !== null && BusLink::check($p, (int) $p['e'] + 1) === null);
    Database::update('schedules', ['delay_minutes' => 120], 'id = :i', ['i' => $f]); check('a later delay leaves a link already sent as it was', BusLink::check($p) !== null); Database::update('schedules', ['delay_minutes' => 45], 'id = :i', ['i' => $f]);
    $x = trim((string) shell_exec(escapeshellarg(PHP_BINARY) . ' ' . escapeshellarg(__FILE__) . ' --may ' . (int) $A['id'])); $y = trim((string) shell_exec(escapeshellarg(PHP_BINARY) . ' ' . escapeshellarg(__FILE__) . ' --may ' . (int) $AG['id'])); $z = trim((string) shell_exec(escapeshellarg(PHP_BINARY) . ' ' . escapeshellarg(__FILE__) . ' --may 0'));
    check('who may make one: the office both, an agent the family\'s only, a stranger none', str_ends_with($x, '=pc=') && str_ends_with($y, '=p=') && str_ends_with($z, '=='), "$x / $y / $z");
    $revs = static fn(): array => json_decode((string) Database::scalar('SELECT svalue FROM settings WHERE skey = :k', ['k' => BusLink::REV_KEY], '{}'), true) ?: []; Settings::set(BusLink::REV_KEY, (object) ([999999998 => 5, $g => 3] + $revs()), 'json', 'security'); $o = $arr(BusLink::url($g, 'p'));
    BusLink::rotate($f); $n = $arr(BusLink::url($f, 'p')); $kept = $revs();
    check('a new link closes the old p and c links of that bus', BusLink::check($p) === null && BusLink::check($c) === null && BusLink::check($n) !== null);
    check('and no other bus\'s; old buses leave the list', BusLink::check($o) !== null && (int) $kept[$g] === 3 && (int) $kept[$f] === 1 && !isset($kept[999999998]), json_encode($kept));

    echo "-- by the timetable --\n";
    $t0 = $trip($R2, addDaysISO($D, 10)); $t = strtotime(addDaysISO($D, 10) . ' 13:00:00'); $end = strtotime(addDaysISO($D, 12) . ' 00:39:00');
    $w = $hh($t0, $t - $H); check('before it leaves: no place is claimed, the first pickup is next', $w['state'] === 'before' && $w['place'] === null && !$w['live'] && $w['next']['name'] === 'Surat' && !in_array(true, array_column($w['stops'], 'done'), true), json_encode($w['next']));
    check('the arrival is the route\'s own day (+2)', $w['endTs'] === $end && $w['depTs'] === $t && $w['dep'] === '13:00' && $w['bus'] === PLATE, date('c', $w['endTs']));
    $ts = array_values(array_filter(array_column($w['stops'], 'ts'))); $so = $ts; sort($so); check('the stops run forward in time and end where the route ends', $ts === $so && end($w['stops'])['name'] === 'Rupaidiha' && end($w['stops'])['time'] === '00:39', implode(' ', array_column($w['stops'], 'name')));
    $w = $hh($t0, $t + 20 * $H); check('20 h on, no GPS: the stop the timetable says, and says so', $w['state'] === 'running' && $w['placeKind'] === 'timetable' && $w['place'] === 'Kota' && !$w['live'] && !$w['lastKnown'] && $w['fixAt'] === null && $w['next']['name'] === 'Jhansi' && $w['next']['etaMin'] === null, json_encode([$w['place'], $w['next']]));
    $w = $hh($t0, $end + 600); $w2 = $hh($t0, $end + 1900); check('35 h: still running; arrived half an hour after its time, by the timetable', $w['state'] === 'running' && $w2['state'] === 'arrived' && $w2['placeKind'] === 'timetable' && $w2['next'] === null, $w['state'] . ' ' . $w2['state']);
    $w = $hh($f, $dep - 60); $w2 = $hh($f, $dep + 60); check('a moved and delayed bus: its stops move with it', $w['state'] === 'before' && $w2['state'] === 'running' && $w['dep'] === '14:30' && $w['stops'][0]['time'] === '14:30' && $w['stops'][0]['ts'] === $dep && $w['delayMin'] === 45, json_encode($w['stops'][0]));
    Database::update('schedules', ['status' => 'arrived'], 'id = :i', ['i' => $t0]); check('the office said it arrived: not "by timetable"', ($w = $hh($t0, $t + 30 * $H))['state'] === 'arrived' && $w['placeKind'] === null && $w['place'] === 'Rupaidiha');
    Database::update('schedules', ['status' => 'cancelled'], 'id = :i', ['i' => $t0]); check('cancelled', $hh($t0, $t + $H)['state'] === 'cancelled'); check('a bus that is not there', $hh(999999999, $t) === []);

    echo "-- the 36 h drive, fed by a tracker --\n";
    $L = $trip($R2, addDaysISO($D, 20)); $l0 = strtotime(addDaysISO($D, 20) . ' 13:00:00'); $trk = (string) GpsTrackers::add($bus, 'TL1', 'phone', '')['device_uid'];
    $ping = static fn(int $at, float $la, float $ln): array => GpsTrackers::ingestOsmAnd(['id' => $trk, 'lat' => (string) $la, 'lon' => (string) $ln, 'timestamp' => (string) $at, 'speed' => '27', 'bearing' => '60', 'accuracy' => '10'], $at);
    $r = $ping($l0 + 600, 21.20, 72.86); $r2 = $ping($l0 + 20 * $H, 25.18, 75.83); check('the tracker starts and feeds the trip', $r['trip'] === $L && $r2['trip'] === $L && $r2['moved'], json_encode([$r, $r2]));
    $w = $hh($L, $l0 + 20 * $H + 60); check('live: the fix, its age, its speed', $w['live'] && !$w['lastKnown'] && $w['placeKind'] === 'gps' && $w['ageMin'] === 1 && $w['fixAt'] === ($l0 + 20 * $H) * 1000 && $w['kmh'] === 50 && abs($w['lat'] - 25.18) < 1e-5 && $w['place'] !== null, json_encode(array_diff_key($w, ['stops' => 1]), 256));
    $w = $hh($L, $l0 + 20 * $H + 301); check('five minutes and a second: no longer live', !$w['live'] && $w['lastKnown'] && $w['kmh'] === null && $w['next']['etaMin'] === null);
    $w = $hh($L, $l0 + 27 * $H); check('seven hours silent: the old place with its age, never live', !$w['live'] && $w['lastKnown'] && $w['ageMin'] === 420 && $w['placeKind'] === 'gps' && $w['state'] === 'running' && $w['fixAt'] === ($l0 + 20 * $H) * 1000);
    Database::insert('nav_places', ['osm_ref' => 'tl1-1', 'name' => 'कोटा', 'name_en' => 'Kota TL', 'kind' => 'place:city', 'lat' => 25.2, 'lng' => 75.85]); PlaceName::reset();
    check('the town by name from our own map', $hh($L, $l0 + 20 * $H + 60)['place'] === 'Kota TL' && PlaceName::near(10.0, 77.0) === null, (string) $hh($L, $l0 + 20 * $H + 60)['place']);
    $own = static fn(int $at): bool => in_array($L, array_column(LiveTrips::choosable($at), 'scheduleId'), true);
    $r = $ping($l0 + 31 * $H, 26.45, 80.33); $r2 = $ping($l0 + 35 * $H + 1800, 27.4, 81.4); $r3 = $ping($l0 + 53 * $H, 28.0, 81.6); check('31 h, 35 h 30, 53 h: still fed', $r['trip'] === $L && $r2['trip'] === $L && $r2['moved'] && $r3['trip'] === $L, json_encode([$r, $r2, $r3]));
    $w = $hh($L, $l0 + 38 * $H + 60); $ping2 = $ping($l0 + 53 * $H + 30, 28.0, 81.6); check('but the driver\'s list is no longer than before', $own($l0 + 29 * $H) && !$own($l0 + 31 * $H));
    $r = $ping($l0 + 54 * $H + 60, 28.0, 81.6); check('over at 54 h', $r['trip'] === null, json_encode($r));
    foreach (['TL1 crew', 'TL1 other'] as $i => $nm) { $drivers[] = (int) Database::insert('drivers', ['full_name' => $nm, 'phone' => '91' . PH . "0$i", 'is_active' => 1]); }
    $try = static function (int $d, int $at) use ($L): string { try { return (string) LiveTrips::start($d, 987650000 + $d, $L, $at)['status']; } catch (RuntimeException $e) { return 'no'; } };
    Database::update('live_trips', ['driver_id' => $drivers[0]], 'trip_ref = :r', ['r' => LiveTrips::tripRef($L)]);
    check('its own crew may take it up again at 33 h; a stranger may not', (LiveTrips::crewRun($drivers[0], $l0 + 33 * $H)['scheduleId'] ?? 0) === $L && LiveTrips::crewRun($drivers[1], $l0 + 33 * $H) === null && $try($drivers[1], $l0 + 33 * $H) === 'no');
    LiveTrips::end((int) Database::scalar('SELECT id FROM live_trips WHERE trip_ref = :r', ['r' => LiveTrips::tripRef($L)]), $l0 + 34 * $H);
    $r = $ping($l0 + 34 * $H + 60, 27.0, 81.0); check('ended is ended: neither the tracker nor the crew opens it again', $r['trip'] === null && $try($drivers[0], $l0 + 34 * $H + 60) === 'no' && Database::scalar('SELECT status FROM live_trips WHERE trip_ref = :r', ['r' => LiveTrips::tripRef($L)]) === 'completed', json_encode($r));
    $M = $trip($R2, addDaysISO($D, 30)); $m0 = strtotime(addDaysISO($D, 30) . ' 13:00:00'); $r = $ping($m0 + 32 * $H, 26.0, 80.0); check('a trip nobody started is not started at 32 h', $r['trip'] === null && LiveTrips::forSchedule($M) === null, json_encode($r));
    $ping($m0 + 29 * $H, 26.0, 80.0); $N = $trip($R7, addDaysISO($D, 31), ['dep_time_override' => '21:00:00']); $r = $ping($m0 + 30 * $H + 600, 26.1, 80.1); check('30 h 10: goes on while the next one is not due', $r['trip'] === $M, json_encode($r));
    $r = $ping($m0 + 31 * $H + 300, 26.2, 80.2); check('the bus\'s next departure is due: it wins', $r['trip'] === $N, json_encode($r)); Database::update('schedules', ['status' => 'arrived'], 'id = :i', ['i' => $N]);
    $r = $ping($m0 + 40 * $H, 26.3, 80.3); check('and when that one is over the old one does not come back', $r['trip'] === null, json_encode($r));

    echo "-- where the phone goes is shown only on this road and only during the journey --\n";
    $K = $trip($R2, addDaysISO($D, 45)); $k0 = strtotime(addDaysISO($D, 45) . ' 13:00:00'); $kt = (int) Database::insert('live_trips', ['trip_ref' => LiveTrips::tripRef($K), 'schedule_id' => $K, 'route_id' => (int) $R2['id'], 'bus_id' => $bus, 'departure_at' => date('Y-m-d H:i:s', $k0), 'started_at' => date('Y-m-d H:i:s', $k0), 'status' => 'running']);
    $fx = static function (int $at, float $la, float $ln) use ($kt): void { Database::update('live_trips', ['last_lat' => $la, 'last_lng' => $ln, 'last_speed' => 40, 'last_acc_m' => 9, 'last_ping_at' => date('Y-m-d H:i:s', $at)], 'id = :i', ['i' => $kt]); };
    $keep = static fn(int $seq, int $at, float $la, float $ln): int => (int) Database::insert('trip_locations', ['trip_id' => $kt, 'seq' => $seq, 'latitude' => $la, 'longitude' => $ln, 'accuracy_m' => 9, 'recorded_at' => date('Y-m-d H:i:s', $at)]);
    $dark = static fn(array $w): bool => !$w['live'] && !$w['lastKnown'] && $w['lat'] === null && $w['lng'] === null && $w['kmh'] === null && $w['brg'] === null && $w['fixAt'] === null && $w['road'] === null;
    $fx($k0 + 20 * $H, 27.70, 85.32); $w = $hh($K, $k0 + 20 * $H + 60); $w2 = $hh($K, $k0 + 22 * $H); check('a phone in Kathmandu: no place of it, new or old; the timetable speaks', $dark($w) && $dark($w2) && $w['state'] === 'running' && $w['placeKind'] === 'timetable' && $w2['placeKind'] === 'timetable', json_encode(array_diff_key($w, ['stops' => 1]), 256));
    $fx($k0 + 30 * $H, 26.45, 80.33); $w = $hh($K, $k0 + 30 * $H + 60); Database::update('schedules', ['status' => 'arrived'], 'id = :i', ['i' => $K]); $w2 = $hh($K, $k0 + 30 * $H + 60); Database::update('schedules', ['status' => 'cancelled'], 'id = :i', ['i' => $K]); $w3 = $hh($K, $k0 + 30 * $H + 60); Database::update('schedules', ['status' => 'scheduled'], 'id = :i', ['i' => $K]);
    check('live on the road; the moment it is marked arrived, or cancelled, its phone is nobody\'s business', $w['live'] && $w['lat'] !== null && $dark($w2) && $w2['state'] === 'arrived' && $w2['place'] === 'Rupaidiha' && $w2['placeKind'] === null && $dark($w3) && $w3['state'] === 'cancelled', json_encode([$w['live'], $w2['state'], $w2['lat'], $w3['lat']]));
    $fx($k0 + 36 * $H + 1200, 27.2, 81.0); $w = $hh($K, $k0 + 36 * $H + 1260); $w2 = $hh($K, $k0 + 36 * $H + 1800); check('late but still sending from the road: running, live; silent: arrived by the timetable', $w['state'] === 'running' && $w['live'] && $w['next']['name'] === 'Rupaidiha' && $w2['state'] === 'arrived' && $w2['placeKind'] === 'timetable' && $dark($w2), json_encode([$w['state'], $w['next'], $w2['state']]));
    $fx($k0 + 34 * $H, 28.061, 81.618); $w = $hh($K, $k0 + 34 * $H + 60); check('at the last stop ahead of its time: arrived, by GPS, in words only', $w['state'] === 'arrived' && $w['placeKind'] === 'gps' && $dark($w), json_encode([$w['state'], $w['placeKind']]));
    $keep(1, $k0 + 34 * $H, 28.061, 81.618); $fx($k0 + 35 * $H, 27.8, 81.5); $w = $hh($K, $k0 + 35 * $H + 60); $keep(2, $k0 + 34 * $H + 60, 28.0605, 81.6175); $w2 = $hh($K, $k0 + 35 * $H + 60); $fx($k0 + 45 * $H, 27.8, 81.5); $w3 = $hh($K, $k0 + 45 * $H + 60);
    check('then parked at a garage 30 km back: still arrived (one lone jump of the GPS ends no journey)', $w['state'] === 'running' && $w2['state'] === 'arrived' && $w2['placeKind'] === 'gps' && $w3['state'] === 'arrived' && $dark($w2) && $dark($w3), json_encode([$w['state'], $w2['state'], $w3['state']]));

    if (RouteGeo::available() && RouteGeo::load((int) $R2['id']) === null) {      // a stored road, inside a transaction that is taken back
        $Q = $trip($R2, addDaysISO($D, 35)); $q1 = strtotime(addDaysISO($D, 35) . ' 13:00:00') + 24 * $H; Database::pdo()->beginTransaction();
        try {
            Database::insert('route_geometry', ['route_id' => (int) $R2['id'], 'version' => 7, 'polyline6' => RouteGeo::encode([[21.1702, 72.8311], [21.2729662, 72.9555969], [22.3072, 73.1812], [23.171, 72.623], [23.588, 72.3693], [24.58, 73.71], [25.2, 75.85], [25.45, 78.57], [26.45, 80.33], [28.06, 81.617]]), 'length_m' => 1500000, 'source' => 'test', 'built_at' => date('Y-m-d H:i:s')]);
            RouteGeo::resetCache(); LiveTrips::ingest(LiveTrips::startForBus($Q, $bus, $q1), [['seq' => 1, 't' => $q1 * 1000, 'lat' => 25.46, 'lng' => 78.6, 'kmh' => 50, 'acc' => 9]], $q1, true); $w = $hh($Q, $q1 + 30);
            LiveTrips::ingest(LiveTrips::find((int) LiveTrips::forSchedule($Q)['id']), [['seq' => 2, 't' => ($q1 + 7200) * 1000, 'lat' => 24.6, 'lng' => 78.6, 'kmh' => 50, 'acc' => 9]], $q1 + 7200, true); $wo = $hh($Q, $q1 + 7230);
        } finally { Database::pdo()->rollBack(); RouteGeo::resetCache(); }
        check('on a stored road 25 km is the limit: a phone 90 km beside it is not shown', $dark($wo) && $wo['state'] === 'running', json_encode([$wo['lat'], $wo['state']]));
        check('on a stored road: the place along it, the next stop with minutes', ($w['road']['v'] ?? 0) === 7 && $w['road']['on'] === true && $w['road']['km'] > 500 && ($w['next']['etaMin'] ?? 0) > 0, json_encode([$w['road'], $w['next']]));
    }

    echo "-- the arrival day --\n";
    $row = ['id' => 0, 'travel_date' => $D, 'dep_time' => $R2['dep_time'], 'arr_time' => $R2['arr_time'], 'day_offset' => $R2['day_offset'], 'status' => 'departed', 'marks' => ['departed' => "$D 13:05:00"]]; $a = strtotime("$D 13:00:00");
    check('the board: on the road at 12 h and 35 h, arrived after 00:39 of the second day', TripStatus::compute($row, $a + 12 * $H + 900)['state'] === 'on_route' && TripStatus::compute($row, $a + 35 * $H)['state'] === 'on_route' && TripStatus::compute($row, $a + 36 * $H + 600)['state'] === 'arrived');
    $q = $trip($R2, addDaysISO($D, 40)); $q0 = strtotime(addDaysISO($D, 40) . ' 13:00:00'); check('the same day as the crew\'s duty and the bus page', CrewDuty::window($bus, 0, $q0 + $H)['to'] === $hh($q, $q0)['endTs'] + CrewDuty::afterH() * $H);

    echo "-- on the web --\n"; Settings::set('advance_desk_on', '1', 'bool'); Settings::flush();
    $sale = static function (int $sid, string $day, string $ph, string $name, string $seat, float $cash, array $x = []) use (&$made, $A): array { $u = u4(); $made[] = $u; return OfflineQueue::sync($x + ['uuid' => $u, 'name' => $name, 'country' => 'IN', 'gender' => 'Male', 'seats' => 1, 'direction' => 'toNepal', 'date' => $day, 'boarding' => 'Surat', 'pay' => 'cash', 'takenAt' => date('c'), 'must' => 1, 'desk' => 'AMD', 'phone' => $ph, 'scheduleId' => $sid, 'seatNos' => [$seat], 'cash' => $cash], $A); };
    $s1 = $sale($f, $D, PH . '01', 'Ramlal Tlone', 'L15', 5000); $s2 = $sale($f, $D, PH . '02', 'Shyam Tltwo', 'U20', 500, ['part' => 1, 'boarding' => 'Mehsana']); $s3 = $sale($t2 = $trip($R2, addDaysISO($D, 3)), addDaysISO($D, 3), PH . '03', 'Hari Tlthree', 'L15', 5000);
    check('three sales, two buses', $s1['status'] === 'ticketed' && $s3['status'] === 'ticketed' && $s2['status'] === 'ticketed', json_encode([$s1, $s2, $s3], 256));
    $env = getenv(); $server = proc_open([PHP_BINARY, '-S', '127.0.0.1:8872', '-t', dirname(__DIR__)], [['pipe', 'r'], ['file', PHP_OS_FAMILY === 'Windows' ? 'NUL' : '/dev/null', 'w'], ['file', PHP_OS_FAMILY === 'Windows' ? 'NUL' : '/dev/null', 'w']], $pipes, dirname(__DIR__));
    for ($i = 0; $i < 40 && !@fsockopen('127.0.0.1', 8872, $en, $es, 0.2); $i++) { usleep(100000); }
    $pu = $qs(BusLink::url($f, 'p')); $cu = $qs(BusLink::url($f, 'c')); $words = ['Ramlal', 'Shyam', 'Tlthree', PH, '"phone"', 'dueTxt', '"pax"', '"seats"'];
    $h = web("/bus-live.php?$pu"); $j = web("/api/bus-live.php?$pu"); $hit = static fn(string $b): array => array_values(array_filter($words, static fn(string $w): bool => str_contains($b, $w)));
    check('the family\'s page and its JSON carry no name, phone, seat or money', $h['code'] === 200 && $j['code'] === 200 && $hit($h['body']) === [] && $hit($j['body']) === [] && $j['j']['data']['where']['sid'] === $f && !isset($j['j']['data']['seats']), $h['code'] . ' ' . $j['code'] . ' ' . json_encode([$hit($h['body']), $hit($j['body'])]));
    check('never kept, never indexed, never told to another site', str_contains($h['head'], 'cache-control: no-store') && str_contains($h['head'], 'x-robots-tag: noindex') && str_contains($h['head'], 'referrer-policy: no-referrer') && !str_contains($h['head'], 'strict-origin') && str_contains($j['head'], 'no-store') && str_contains($j['head'], 'no-referrer'), $h['head']);
    $h = web("/bus-live.php?$cu"); $j = web("/api/bus-live.php?$cu"); $S = $j['j']['data']['seats'] ?? []; $px = array_column($S['pax'] ?? [], null, 'name'); $a1 = $px['Ramlal Tlone'] ?? []; $a2 = $px['Shyam Tltwo'] ?? [];
    check('the crew sees this bus\'s two people and no other bus\'s', count($px) === 2 && str_contains($h['body'], 'Ramlal') && !str_contains($h['body'] . $j['body'], 'Tlthree') && $S['sum']['n'] === 2, json_encode($S['sum'] ?? null));
    check('seat, phone, pickup with that day\'s time', ($a1['seat'] ?? '') === Seats::displayLabel('L15', 'sleeper', 'sharing') && str_ends_with((string) ($a1['phone'] ?? ''), PH . '01') && ($a1['time'] ?? '') === '14:30' && ($a2['stop'] ?? '') === 'Mehsana' && $S['bed']['L15'] === $a1['id'], json_encode([$a1, $a2], 256));
    $full = (float) (BookingService::findByPnr((string) $s2['pnr'])['total_amount'] ?? 0); check('only the balance: paid 0, an advance the rest, the sum of this bus', ($a1['due'] ?? 1) == 0 && ($a2['due'] ?? 0) > 0 && $a2['due'] == $full - 500 && $S['sum']['due'] == $a2['due'] && preg_match('/"(cash|online|amt|amount|who|desk|agent|fare)"/', $j['body']) !== 1, json_encode($S['sum'], 256));
    check('a crew page may ask for the bus alone', !isset(web("/api/bus-live.php?$cu&only=where")['j']['data']['seats']));
    $m = web("/api/bus-live.php?$pu&part=map"); $md = $m['j']['data'] ?? []; $ln = web("/api/bus-live.php?$pu&part=map&part=line&v=" . ($md['v'] ?? 0)); check('the map: stops with a pin, a line to draw', count($md['stops'] ?? []) >= 2 && $md['walk'] === false && count(RouteGeo::decode((string) ($ln['j']['data']['line'] ?? ''))) >= 2 && $ln['j']['data']['v'] === $md['v'] && $hit($m['body'] . $ln['body']) === [], substr($m['body'], 0, 200));
    $swap = str_replace('r=p', 'r=c', $pu); $old = str_replace('e=', 'e=1', $pu); $bodies = []; foreach ([$swap, $old, http_build_query($p), ''] as $q) { $e1 = web("/bus-live.php?$q"); $e2 = web("/api/bus-live.php?$q"); $bodies[] = $e1['code'] . $e2['code'] . md5($e1['body'] . $e2['body']); }
    check('swapped, run out, replaced or empty: the same neutral 404', count(array_unique($bodies)) === 1 && str_starts_with($bodies[0], '404404') && $hit($e1['body']) === [], json_encode($bodies));
    Database::query("DELETE FROM rate_limits WHERE bucket LIKE 'bus_live%'"); $codes = []; for ($i = 0; $i < 33; $i++) { $codes[] = web("/api/bus-live.php?$swap")['code']; } $k = web("/api/bus-live.php?$pu")['code']; check('guessing is stopped, a right link behind the same address still opens', in_array(429, $codes, true) && $k === 200, implode(',', array_count_values($codes)) . " $k");
    $lt = time() - 5 * $H; $now = $trip($R2, date('Y-m-d', $lt), ['dep_time_override' => date('H:i:00', $lt)]); $ping(time() - 40, 22.31, 73.18); $j = web('/api/bus-live.php?' . $qs(BusLink::url($now, 'p')))['j']['data']['where'] ?? []; check('a bus on the road now: live over the web', ($j['live'] ?? false) === true && $j['state'] === 'running' && abs($j['lat'] - 22.31) < 1e-5, json_encode(array_diff_key($j, ['stops' => 1]), 256));
    Database::query("DELETE FROM rate_limits WHERE bucket LIKE 'bus_live%'"); $was = Database::fetch("SELECT * FROM settings WHERE skey = 'map_track_links_on'"); $pn = $qs(BusLink::url($now, 'p')); $cn = $qs(BusLink::url($now, 'c')); Settings::set('map_track_links_on', '0', 'bool'); Settings::flush();
    try {
        $h = web("/bus-live.php?$pn"); $j = web("/api/bus-live.php?$pn"); $m = web("/api/bus-live.php?$pn&part=map"); $k = web("/api/bus-live.php?$cn"); $k2 = web("/api/bus-live.php?$cn&only=where"); $hc = web("/bus-live.php?$cn"); $bd = web('/api/bus-live.php?' . str_replace('r=p', 'r=c', $pn));
        check('the office pauses public tracking: a family link says so and shows nothing', $h['code'] === 503 && $j['code'] === 503 && $m['code'] === 503 && str_contains($h['body'], 'Live tracking is paused') && !str_contains($h['body'] . $j['body'] . $m['body'], '22.31') && !str_contains($h['body'], 'SHG_BUS') && ($j['j']['ok'] ?? null) === false, "{$h['code']} {$j['code']} {$m['code']} " . substr($j['body'], 0, 200));
        check('the crew keeps its people without the position; a wrong key is still the neutral 404', $k['code'] === 200 && isset($k['j']['data']['seats']) && $dark($k['j']['data']['where']) && ($k['j']['data']['paused'] ?? false) === true && !isset($k2['j']['data']['seats']) && $dark($k2['j']['data']['where']) && $hc['code'] === 200 && !str_contains($hc['body'], '22.31') && $bd['code'] === 404, $k['code'] . ' ' . json_encode(array_diff_key($k['j']['data']['where'] ?? [], ['stops' => 1]), 256));
    } finally { $was === null ? Database::delete('settings', "skey = 'map_track_links_on'") : Database::update('settings', ['svalue' => $was['svalue']], "skey = 'map_track_links_on'"); Settings::flush(); }
    check('switched on again: the same link lives', web("/api/bus-live.php?$pn")['j']['data']['where']['live'] === true);
    $n1 = web('/api/nav-search.php?city=25.19,75.84')['j']; check('the navigator\'s "where am I" gives the same name', ($n1['name'] ?? '') === 'Kota TL', json_encode($n1));
} catch (Throwable $e) { check('no error', false, $e->getMessage() . ' @ ' . basename($e->getFile()) . ':' . $e->getLine()); }
finally {
    if (is_resource($server)) { proc_terminate($server); proc_close($server); }
    $clean(); Settings::set('advance_desk_on', $adv ? '1' : '0', 'bool'); if (isset($revs)) { $left = array_diff_key($revs(), [(int) ($f ?? 0) => 1, (int) ($g ?? 0) => 1, 999999998 => 1]); $left === [] ? Database::delete('settings', 'skey = :k', ['k' => BusLink::REV_KEY]) : Settings::set(BusLink::REV_KEY, $left, 'json', 'security'); }
}
echo "\n$pass passed, $fail failed\n";
exit($fail === 0 ? 0 : 1);
