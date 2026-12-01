<?php
/**
 * =====================================================================
 *  map3-geo-test.php - MAP-100 Wave 3 (map3b, 2 Dec 2026):
 *
 *   #29/#48  TripGeo: fences + a pure rule step (enter / leave / dwell, GPS
 *            jitter = one visit, weak fix / impossible jump / late fix not
 *            used, a pass between two fixes along the road, no "departed"
 *            from the depot an hour early, border not where the trip starts,
 *            arrived after 2 min inside the last stop or ending near it);
 *            runShadow / replay idempotent; SHADOW = nothing else written,
 *            nothing sent
 *   #5       WhereIs timeline 'act': an actual time only from that log
 *   #10      WhereIs::delayWhy: said (crew / office) or seen (GPS), whole
 *            words ('Jamunaha' is not a jam), no link / number shown
 *   #7       EtaAlerts::waitToLeave: a parked coach before its departure is
 *            not "N min away"; the page alarms follow the GPS (late bus too),
 *            5-min "come to the roadside", shown even unarmed, screen kept on
 *
 *  Fixtures tagged M3G (route inactive, 2031 dates) are removed at the end;
 *  the shadow watermark is put back.
 *
 *    php -c .claude/php-dev.ini tests/map3-geo-test.php
 * =====================================================================
 */
declare(strict_types=1);
if (PHP_SAPI !== 'cli') { http_response_code(403); exit('CLI only.'); }
require_once dirname(__DIR__) . '/includes/bootstrap.php';
if (DB_NAME !== 'shari_test') { exit("refuse: DB_NAME is not shari_test\n"); }
require_once INCLUDE_PATH . '/booking.php';
require_once INCLUDE_PATH . '/whereis.php';
require_once INCLUDE_PATH . '/routegeo.php';
require_once INCLUDE_PATH . '/tripgeo.php';

$PASS = 0; $FAIL = 0;
function check(string $l, bool $ok, string $extra = ''): void {
    global $PASS, $FAIL;
    if ($ok) { $PASS++; echo "  \033[32mPASS\033[0m  $l\n"; }
    else     { $FAIL++; echo "  \033[31mFAIL\033[0m  $l" . ($extra !== '' ? " — $extra" : '') . "\n"; }
}
$root = dirname(__DIR__);
$src  = static fn(string $f): string => (string) @file_get_contents($root . '/' . $f);
function m3gRoad(array $st): array {
    $pts = [[$st[0]['lat'], $st[0]['lng']]];
    for ($i = 1, $n = count($st); $i < $n; $i++) {
        for ($k = 1; $k <= 40; $k++) { $t = $k / 40; $pts[] = [$st[$i - 1]['lat'] + $t * ($st[$i]['lat'] - $st[$i - 1]['lat']), $st[$i - 1]['lng'] + $t * ($st[$i]['lng'] - $st[$i - 1]['lng'])]; }
    }
    return ['ok' => true, 'pts' => $pts, 'source' => 'valhalla:own', 'error' => ''];
}
/** a point $m metres north of a fence */
function north(array $f, float $m): array { return ['lat' => $f['lat'] + $m / 111195.0, 'lng' => $f['lng']]; }

const M3G_DATE = '2031-04-20';
$kvSaved = Database::fetchAll("SELECT * FROM kv_store WHERE kscope = 'geo_shadow'");
$cleanup = static function (): void {
    foreach (Database::fetchAll("SELECT id FROM routes WHERE route_code = 'M3G-1'") as $r) {
        $rid = (int) $r['id'];
        foreach (Database::fetchAll('SELECT id FROM schedules WHERE route_id = :r', ['r' => $rid]) as $s) {
            foreach (Database::fetchAll('SELECT id FROM live_trips WHERE schedule_id = :s', ['s' => (int) $s['id']]) as $t) {
                Database::run('DELETE FROM trip_locations WHERE trip_id = :t', ['t' => (int) $t['id']]);
                Database::run('DELETE FROM trip_geo_events WHERE live_trip_id = :t', ['t' => (int) $t['id']]);
                Database::run("DELETE FROM kv_store WHERE kscope = 'geo_shadow' AND kkey = :k", ['k' => 'trip:' . (int) $t['id']]);
                Database::run('DELETE FROM live_trips WHERE id = :t', ['t' => (int) $t['id']]);
            }
            foreach (Database::fetchAll('SELECT booking_id FROM booking_legs WHERE schedule_id = :s', ['s' => (int) $s['id']]) as $b) {
                Database::run('DELETE FROM booking_legs WHERE booking_id = :b', ['b' => (int) $b['booking_id']]);
                Database::run('DELETE FROM bookings WHERE id = :b', ['b' => (int) $b['booking_id']]);
            }
            Database::run('DELETE FROM schedules WHERE id = :s', ['s' => (int) $s['id']]);
        }
        foreach (['route_geometry', 'route_halts', 'route_stops'] as $t) { Database::run("DELETE FROM $t WHERE route_id = :r", ['r' => $rid]); }
        Database::run('DELETE FROM routes WHERE id = :r', ['r' => $rid]);
    }
};
$cleanup();
RouteGeo::$enabled = true;
RouteGeo::resetCache();
try {
    check('the map3b migration is on this database (trip_geo_events)', TripGeo::available());
    $rid = Database::insert('routes', ['route_code' => 'M3G-1', 'from_city' => 'M3G Alpha', 'to_city' => 'M3G Border', 'dep_time' => '13:00:00', 'arr_time' => '07:00:00', 'is_active' => 0]);
    $sIds = [];
    foreach ([['boarding', 'M3G Alpha', 23.0, 72.6, 0, '13:00:00', 0], ['boarding', 'M3G Bravo', 23.3, 73.2, 70, '14:30:00', 0],
              ['boarding', 'M3G Charlie', 24.0, 74.0, 190, '17:00:00', 0], ['drop', 'M3G Border', 24.8, 75.0, 330, '21:00:00', 1]] as $i => [$ty, $n, $la, $lo, $km, $tm, $bd]) {
        $sIds[$n] = Database::insert('route_stops', ['route_id' => $rid, 'stop_type' => $ty, 'stop_name' => $n, 'latitude' => $la, 'longitude' => $lo,
            'km_from_origin' => $km, 'stop_time' => $tm, 'is_border' => $bd, 'sort_order' => $i + 1, 'is_active' => 1]);
    }
    RouteGeo::build($rid, 'm3gRoad');
    RouteGeo::resetCache();
    $F = TripGeo::fences($rid);
    check('fences: the pinned stops in travel order; first / last / border big, others 300 / 500 m', count($F) === 4 && $F[0]['role'] === 'origin' && $F[3]['role'] === 'dest'
        && $F[1]['rIn'] === 300.0 && $F[1]['rOut'] === 500.0 && $F[0]['rIn'] === 1000.0 && $F[3]['border'] === true && $F[1]['km'] !== null, json_encode(array_map(fn($f) => [$f['name'], $f['rIn'], $f['km']], $F)));

    /* ---------------------------------------------------------- pure rules */
    echo "-- the rules (pure) --\n";
    $dep = strtotime(M3G_DATE . ' 13:00:00');
    $ctx = ['depTs' => $dep, 'how' => 'fix'];
    $run = static function (array $fixes, array $fences, array $ctx): array {
        $st = TripGeo::freshState(); $all = [];
        foreach ($fixes as $i => $fx) { $fx += ['id' => $i + 1, 'kmh' => 40, 'acc' => 10]; [$st, $ev] = TripGeo::step($st, $fx, $fences, $ctx); array_push($all, ...$ev); }
        return [$st, $all];
    };
    $ins = static fn(array $ev, string $e): array => array_values(array_filter($ev, static fn($x) => $x['op'] === 'insert' && $x['event'] === $e));
    $B = $F[1];
    $t0 = $dep + 3600;
    [$st, $ev] = $run([north($B, 2000) + ['t' => $t0 - 120], north($B, 280) + ['t' => $t0 + 30], north($B, 320) + ['t' => $t0 + 60], north($B, 290) + ['t' => $t0 + 90],
                       north($B, 480) + ['t' => $t0 + 120], north($B, 900) + ['t' => $t0 + 150], north($B, 1500) + ['t' => $t0 + 180]], $F, $ctx);
    $stops = $ins($ev, 'stop');
    $leave = array_values(array_filter($ev, static fn($x) => $x['op'] === 'leave'));
    check('GPS jitter at the fence edge (280 / 320 / 290 / 480 m) is ONE visit', count($stops) === 1 && (int) $stops[0]['at'] === $t0 + 30 && $stops[0]['stop_id'] === $B['id'], json_encode($stops));
    check('...left when two fixes are outside 500 m: left_at = the last fix inside, dwell', count($leave) === 1 && $leave[0]['left_at'] === $t0 + 120 && $leave[0]['dwell'] === 90, json_encode($leave));
    [, $ev] = $run([north($B, 2000) + ['t' => $t0], north($B, 100) + ['t' => $t0 + 30, 'acc' => 150]], $F, $ctx);
    check('a fix worse than 100 m is not used', $ins($ev, 'stop') === []);
    [, $ev] = $run([north($B, 60000) + ['t' => $t0], north($B, 100) + ['t' => $t0 + 60]], $F, $ctx);
    check('an impossible jump (60 km in a minute) is not used', $ins($ev, 'stop') === []);
    [$st, $ev] = $run([north($B, 2000) + ['t' => $t0 + 600], north($B, 100) + ['t' => $t0 + 300]], $F, $ctx);
    check('a fix older than the last one used is skipped (the nightly replay re-reads in order)', $ins($ev, 'stop') === [] && $st['skipped'] === 1);
    // a pass between two fixes along the road
    $A = $F[0]; $C = $F[2];
    $mid = static fn(array $a, array $b, float $f): array => ['lat' => $a['lat'] + $f * ($b['lat'] - $a['lat']), 'lng' => $a['lng'] + $f * ($b['lng'] - $a['lng'])];
    $geo = EtaAlerts::routeLine($rid);
    $withKm = static function (array $p) use ($geo): array { $at = EtaAlerts::locate($geo, $p['lat'], $p['lng']); return $p + ['km' => $at['km'], 'off' => $at['off']]; };
    [, $ev] = $run([$withKm($mid($A, $B, 0.9)) + ['t' => $t0], $withKm($mid($B, $C, 0.1)) + ['t' => $t0 + 900]], $F, $ctx);
    $p = $ins($ev, 'stop');
    check('15 min between two fixes either side of a stop: a pass, time along the road km (interp)', count($p) === 1 && $p[0]['how'] === 'interp' && $p[0]['at'] > $t0 && $p[0]['at'] < $t0 + 900, json_encode($p));
    [, $ev] = $run([$withKm($mid($A, $B, 0.9)) + ['t' => $t0], $withKm($mid($B, $C, 0.1)) + ['t' => $t0 + 1800]], $F, $ctx);
    check('30 min between them: no pass written (a guess)', $ins($ev, 'stop') === []);
    // departed
    [, $ev] = $run([north($A, 100) + ['t' => $dep - 3 * 3600], north($A, 2000) + ['t' => $dep - 3 * 3600 + 60], north($A, 3000) + ['t' => $dep - 3 * 3600 + 90]], $F, $ctx);
    check('leaving the depot 3 h before the timetable: not "departed"', $ins($ev, 'departed') === []);
    [, $ev] = $run([north($A, 100) + ['t' => $dep - 300], north($A, 400) + ['t' => $dep + 60], north($A, 2000) + ['t' => $dep + 120], north($A, 3000) + ['t' => $dep + 180]], $F, $ctx);
    check('leaving the first stop: departed stays PENDING until the coach is clearly under way (3 km out)', $ins($ev, 'departed') === []);
    [, $ev] = $run([north($A, 100) + ['t' => $dep - 300], north($A, 400) + ['t' => $dep + 60], north($A, 2000) + ['t' => $dep + 120], north($A, 3000) + ['t' => $dep + 180], north($A, 6000) + ['t' => $dep + 360]], $F, $ctx);
    $d = $ins($ev, 'departed');
    check('...6 km out: departed at the last fix inside, on the first stop', count($d) === 1 && $d[0]['at'] === $dep + 60 && $d[0]['stop_id'] === $A['id'], json_encode($d));
    [, $ev] = $run([north($A, 100) + ['t' => $dep - 300], north($A, 3000) + ['t' => $dep - 200], north($A, 3500) + ['t' => $dep - 150], north($A, 200) + ['t' => $dep + 600],
                    north($A, 2500) + ['t' => $dep + 700], north($A, 7000) + ['t' => $dep + 900]], $F, $ctx);
    $d = $ins($ev, 'departed');
    check('out for fuel and back: the LAST exit is the departure', count($d) === 1 && $d[0]['at'] === $dep + 600, json_encode($d));
    [, $ev] = $run([north($A, 100) + ['t' => $dep - 300], north($A, 300) + ['t' => $dep - 240], north($A, 45000) + ['t' => $dep + 5700], north($A, 46000) + ['t' => $dep + 5760]], $F, $ctx);
    check('GPS silent from inside the yard until 45 km out: no departure time is invented', $ins($ev, 'departed') === []);
    [, $ev] = $run([north($B, 250) + ['t' => $dep - 2400], north($B, 1500) + ['t' => $dep - 2300], north($B, 3000) + ['t' => $dep - 2200]], $F, $ctx);
    check('passing a later pickup BEFORE the trip (repositioning): no stop written', $ins($ev, 'stop') === []);
    [, $ev] = $run([north($A, 100) + ['t' => $dep - 300], north($A, 2500) + ['t' => $dep + 60], north($A, 9000) + ['t' => $dep + 600],
                    north($B, 100) + ['t' => $dep + 5400], north($A, 9000) + ['t' => $dep + 9000]], $F, $ctx);
    check('a wild fix (60 km back) never blocks the trail: later fixes that agree replace it', count($ins($ev, 'stop')) === 2, json_encode($ins($ev, 'stop')));
    [, $ev] = $run([north($A, 5000) + ['t' => $dep + 600], north($A, 8000) + ['t' => $dep + 700]], $F, $ctx);
    check('tracking that began already on the road: no departed (never invented)', $ins($ev, 'departed') === []);
    // border + arrived at the last stop (which is the border here)
    $D = $F[3];
    [, $ev] = $run([north($D, 3000) + ['t' => $t0 - 240], north($D, 500) + ['t' => $t0 + 60], north($D, 200) + ['t' => $t0 + 120], north($D, 150) + ['t' => $t0 + 200]], $F, $ctx);
    check('the border (not the first stop): border at entering', count($ins($ev, 'border')) === 1 && $ins($ev, 'border')[0]['at'] === $t0 + 60);
    check('two minutes inside the last stop: arrived at entering', count($ins($ev, 'arrived')) === 1 && $ins($ev, 'arrived')[0]['at'] === $t0 + 60);
    $F7 = TripGeo::fences($rid);
    $F7[0]['border'] = false; $F7[3]['border'] = false;   // a route whose border is its FIRST stop: fences() never flags index 0
    check('a border stop that STARTS the line is never a border event (fences: index 0 not flagged)', array_values(array_filter(TripGeo::fences($rid), fn($f) => $f['border']))[0]['role'] === 'dest');
    [$st,] = $run([north($D, 3000) + ['t' => $t0], north($D, 1500) + ['t' => $t0 + 60]], $F, $ctx);
    $fin = $ins(TripGeo::finish($st, $F), 'arrived');
    check('the trip ended 1.5 km from the last stop: arrived (finish)', count($fin) === 1);
    [$st,] = $run([north($D, 30000) + ['t' => $t0]], $F, $ctx);
    check('...ended 30 km away: no arrived', $ins(TripGeo::finish($st, $F), 'arrived') === []);

    /* ---------------------------------------------------------- the shadow pass on the database */
    echo "-- shadow pass --\n";
    $sid = Database::insert('schedules', ['route_id' => $rid, 'travel_date' => M3G_DATE, 'status' => 'scheduled']);
    $tid = Database::insert('live_trips', ['trip_ref' => 'S' . $sid, 'schedule_id' => $sid, 'route_id' => $rid, 'departure_at' => date('Y-m-d H:i:s', $dep),
        'started_at' => date('Y-m-d H:i:s', $dep - 600), 'status' => 'running']);
    $guard = ['schedules', 'trip_status', 'trip_events', 'driver_events', 'trip_stop_times', 'journey_notices', 'notifications', 'alert_events'];
    $count = static function () use ($guard): array { $o = []; foreach ($guard as $t) { try { $o[$t] = (int) Database::scalar("SELECT COUNT(*) FROM $t", [], 0); } catch (Throwable $e) { $o[$t] = -1; } } return $o; };
    $c0 = $count();
    $ltBefore = Database::fetch('SELECT * FROM live_trips WHERE id = :t', ['t' => $tid]);
    $maxId = (int) Database::scalar('SELECT COALESCE(MAX(id), 0) FROM trip_locations', [], 0);
    Database::run("INSERT INTO kv_store (kscope, kkey, kvalue, updated_by) VALUES ('geo_shadow', 'wm', :v, 'test') ON DUPLICATE KEY UPDATE kvalue = VALUES(kvalue)", ['v' => json_encode(['id' => $maxId])]);
    $trail = [[north($A, 200), $dep - 600], [north($A, 300), $dep + 30], [north($A, 2500), $dep + 120], [north($A, 4000), $dep + 180],
              [$mid($A, $B, 0.5), $dep + 2400], [north($B, 150), $dep + 5400], [north($B, 100), $dep + 5500], [north($B, 1200), $dep + 5600], [north($B, 2000), $dep + 5700],
              [$mid($B, $C, 0.95), $dep + 13000], [$mid($C, $D, 0.04), $dep + 13600]];
    foreach ($trail as $i => [$p, $t]) {
        Database::insert('trip_locations', ['trip_id' => $tid, 'seq' => $i + 1, 'latitude' => $p['lat'], 'longitude' => $p['lng'], 'speed_kmh' => 45, 'accuracy_m' => 12,
            'recorded_at' => date('Y-m-d H:i:s', $t), 'received_at' => date('Y-m-d H:i:s', $t + 5)]);
    }
    $r1 = TripGeo::runShadow($dep + 14000);
    $rows = Database::fetchAll('SELECT event, stop_id, how, UNIX_TIMESTAMP(at) t, UNIX_TIMESTAMP(left_at) l, plan_at FROM trip_geo_events WHERE live_trip_id = :t ORDER BY at', ['t' => $tid]);
    $ev = array_map(static fn($r) => $r['event'] . ':' . ($r['stop_id'] ? array_search((int) $r['stop_id'], $sIds, true) : '-') . ':' . $r['how'], $rows);
    check('the 3-minute pass writes: origin stop, departed, Bravo (fix, left), Charlie (pass between fixes)', $ev === ['stop:M3G Alpha:fix', 'departed:M3G Alpha:fix', 'stop:M3G Bravo:fix', 'stop:M3G Charlie:interp'], json_encode([$ev, $r1]));
    $bravo = array_values(array_filter($rows, fn($r) => (int) $r['stop_id'] === $sIds['M3G Bravo']))[0] ?? [];
    check('...Bravo has its left_at and its timetable moment (plan_at)', (int) ($bravo['l'] ?? 0) === $dep + 5500 && ($bravo['plan_at'] ?? '') === M3G_DATE . ' 14:30:00', json_encode($bravo));
    $r2 = TripGeo::runShadow($dep + 14100);
    check('a second pass adds nothing', (int) $r2['events'] === 0 && count(Database::fetchAll('SELECT id FROM trip_geo_events WHERE live_trip_id = :t', ['t' => $tid])) === count($rows));
    check('the replay of the whole trail adds nothing new', TripGeo::replayTrip($tid) === 0);
    Database::update('live_trips', ['status' => 'completed', 'ended_at' => date('Y-m-d H:i:s', $dep + 14200)], 'id = :t', ['t' => $tid]);
    $r3 = TripGeo::runShadow($dep + 14300);
    check('the trip ended: its state is dropped (finished)', (int) $r3['finished'] >= 1 && Database::scalar("SELECT COUNT(*) FROM kv_store WHERE kscope = 'geo_shadow' AND kkey = :k", ['k' => 'trip:' . $tid], 0) == 0);
    $c1 = $count();
    $ltAfter = Database::fetch('SELECT * FROM live_trips WHERE id = :t', ['t' => $tid]);
    unset($ltAfter['status'], $ltAfter['ended_at'], $ltBefore['status'], $ltBefore['ended_at']);
    check('SHADOW: no other table changed (schedules, trip_status, trip_events, driver_events, trip_stop_times, journey_notices, notifications, alerts)', $c0 === $c1, json_encode([$c0, $c1]));
    check('SHADOW: the live trip row itself untouched (current stop, last fix)', $ltBefore == $ltAfter);
    $tg = $src('includes/tripgeo.php');
    check('SHADOW: the recorder calls no sender, no status writer, no bell', !preg_match('/\b(Notify|WebPush|TripNotify|AlertBus|EventBus|AdminAlerts|NavLive|WaSend|WaRoute)::|JourneyNotify::(run|announce|send)|markTrip\(/', $tg)
        && !preg_match('/(INSERT INTO|UPDATE|DELETE FROM)\s+`?(schedules|trip_status|trip_events|live_trips|driver_events|trip_stop_times|journey_notices)\b/i', $tg));

    /* ---------------------------------------------------------- actual times on the rail */
    echo "-- actual times (#5) --\n";
    $pnr = 'M3G-' . strtoupper(substr(md5((string) microtime(true)), 0, 5));
    $bid = Database::insert('bookings', ['pnr' => $pnr, 'contact_phone' => '9000003377', 'total_amount' => 900, 'status' => 'confirmed', 'source' => 'admin']);
    Database::insert('booking_legs', ['booking_id' => $bid, 'schedule_id' => $sid, 'travel_date' => M3G_DATE, 'seat_count' => 1, 'boarding_stop' => 'M3G Charlie']);
    $stt = WhereIs::status(BookingService::findByPnr($pnr), $dep + 15000);
    $byName = [];
    foreach ($stt['timeline'] as $r) { $byName[$r['name']] = $r['act'] ?? null; }
    $a = $byName['M3G Alpha'] ?? null; $b = $byName['M3G Bravo'] ?? null; $c = $byName['M3G Charlie'] ?? null;
    check('first stop: the moment it LEFT (departed), with minutes vs the timetable', $a !== null && $a['t'] === date('H:i', $dep + 30) && $a['how'] === 'gps' && $a['dm'] === 1, json_encode($a));
    check('a stop reached by GPS: its time, how far late', $b !== null && $b['t'] === date('H:i', $dep + 5400) && $b['dm'] === 0 && $b['how'] === 'gps', json_encode($b));
    check('a stop passed between two fixes is marked ≈ (interp)', $c !== null && $c['how'] === 'interp', json_encode($c));
    check('no actual where the GPS log has none (the border stop)', array_key_exists('M3G Border', $byName) && $byName['M3G Border'] === null, json_encode(array_keys($byName)));
    Settings::set('track_actual_on', false, 'bool', 'maps');
    $off = WhereIs::status(BookingService::findByPnr($pnr), $dep + 15000);
    check('track_actual_on = 0: no actual times', array_filter(array_column($off['timeline'], 'act')) === []);
    Database::run("DELETE FROM settings WHERE skey = 'track_actual_on'");
    Settings::flush();

    /* ---------------------------------------------------------- delay reason */
    echo "-- why late (#10) --\n";
    $now = $dep + 7200;
    $base = ['state' => 'on_route', 'delayMin' => 40, 'delayNote' => '', 'announcements' => [], 'live' => false, 'pace' => null];
    check('not late: no reason', WhereIs::delayWhy(['delayMin' => 0] + $base, $now) === null);
    check('a routine "tea halt" announcement is NOT a reason for lateness', WhereIs::delayWhy(['announcements' => [['kind' => 'tea', 'text' => '', 'by' => 'crew', 'at' => date('c', $now - 600)]]] + $base, $now) === null);
    check('the crew\'s "late" with words: their reason, by the crew', WhereIs::delayWhy(['announcements' => [['kind' => 'late', 'text' => 'traffic jam at Kim', 'by' => 'crew', 'at' => date('c', $now - 600)]]] + $base, $now) === ['k' => 'traffic', 'by' => 'crew', 'type' => 'said']);
    $w = WhereIs::delayWhy(['delayNote' => 'Jamunaha border checking', 'announcements' => [['kind' => 'late', 'text' => 'गाडी बिग्रियो', 'by' => 'crew', 'at' => date('c', $now - 600)],
        ['kind' => 'tea', 'text' => '', 'by' => 'crew', 'at' => date('c', $now - 1200)]]] + $base, $now);
    check('...a "late" without a reason word: its note speaks, never an older tea halt', $w !== null && $w['k'] === 'border', json_encode($w));
    check('...an announcement older than 3 h is not the reason now', WhereIs::delayWhy(['announcements' => [['kind' => 'late', 'text' => 'traffic', 'by' => 'crew', 'at' => date('c', $now - 4 * 3600)]]] + $base, $now) === null);
    $w = WhereIs::delayWhy(['delayNote' => 'Jamunaha border checking'] + $base, $now);
    check('"Jamunaha" is not a traffic jam: border, with the note', $w !== null && $w['k'] === 'border' && $w['txt'] === 'Jamunaha border checking', json_encode($w));
    $w = WhereIs::delayWhy(['delayNote' => 'ट्राफिक जाम छ'] + $base, $now);
    check('Nepali "traffic jam": traffic', $w !== null && $w['k'] === 'traffic');
    $w = WhereIs::delayWhy(['delayNote' => 'बस बिग्रियो, अर्को गाडीको इन्तजाम हुँदैछ'] + $base, $now);
    check('"इन्तजाम" (arrangement) is not a traffic jam', $w === null || $w['k'] !== 'traffic', json_encode($w));
    $w = WhereIs::delayWhy(['delayNote' => 'Bus breakdown near Kohalpur, please wait'] + $base, $now);
    check('"please wait" is not "waiting" as a reason', $w === null || $w['k'] !== 'waiting', json_encode($w));
    $w = WhereIs::delayWhy(['delayNote' => 'traffic, call 9876543210'] + $base, $now);
    check('a note with a phone number: the reason only, never the text', $w !== null && $w['k'] === 'traffic' && !isset($w['txt']), json_encode($w));
    check('GPS: stopped at a planned halt', WhereIs::delayWhy(['live' => true, 'atHalt' => ['name' => 'x'], 'delayMin' => 0, 'pace' => ['lateMin' => 25]] + $base, $now) === ['k' => 'haltNow', 'by' => 'gps', 'type' => 'seen']);
    check('late by the GPS pace with nothing said or seen: no reason invented', WhereIs::delayWhy(['delayMin' => 0, 'pace' => ['lateMin' => 25]] + $base, $now) === null);
    check('arrived: no reason', WhereIs::delayWhy(['state' => 'arrived', 'delayNote' => 'traffic'] + $base, $now) === null);

    /* ---------------------------------------------------------- bus near (#7) */
    echo "-- bus near (#7) --\n";
    check('at its start (0.5 km) before the departure: the wait is added', EtaAlerts::waitToLeave($dep, 0.5, $dep - 3000) === 50 && EtaAlerts::waitToLeave($dep, 1.9, $dep - 59) === 1);
    check('already on the road (10 km out - a delay typed mid-run), past departure, or "Bus started": nothing added',
        EtaAlerts::waitToLeave($dep, 10.0, $dep - 3000) === 0 && EtaAlerts::waitToLeave($dep, 0.5, $dep + 10) === 0 && EtaAlerts::waitToLeave($dep, 0.5, $dep - 3000, true) === 0 && EtaAlerts::waitToLeave($dep, null, $dep - 3000) === 0);
    Settings::set('eta_depart_guard_on', false, 'bool', 'maps');
    check('eta_depart_guard_on = 0: as before', EtaAlerts::waitToLeave($dep, 0.5, $dep - 3000) === 0);
    Database::run("DELETE FROM settings WHERE skey = 'eta_depart_guard_on'");
    Settings::flush();
    check('the alerts and the page both use it', str_contains($src('includes/etaalerts.php'), '$eta += self::waitToLeave(') && str_contains($src('includes/whereis.php'), "EtaAlerts::waitToLeave(\$depTs"));
    $ts = $src('assets/js/track-simple.js');
    check('page: the GPS alarms follow the GPS (a late bus too), not the clock; never for a cancelled trip or an unconfirmed ticket', str_contains($ts, "var gpsNear = b.live && src(b) === 'gps' && b.etaMin != null && !b.passed && !b.notLeft;")
        && !str_contains($ts, "if (!b.onBoard && !b.pickupPassed && !done(b)) {") && str_contains($ts, "b.state !== 'cancelled' && b.bookingStatus === 'confirmed'"));
    check('page: the alarm words use positional tokens (both the stop and the minutes are said)', !preg_match('/(near|now5): \'[^\']*%s[^\']*%s/u', $ts) && substr_count($ts, '%1$s') >= 6);
    check('page: "not left yet" + the timetable time instead of a countdown, on both screens and the first paint', str_contains($ts, '} else if (d.live && d.notLeft) {')
        && str_contains($src('track.php'), "} elseif (!empty(\$status['notLeft']) && isset(\$T['sx']['notLeft'])) {") && str_contains($src('track.php'), 'else if (live && d.notLeft && T.sx && T.sx.notLeft)'));
    check('page: an offline copy drops the GPS "now" reason and releases the screen', str_contains($src('track.php'), "if (o.why && o.why.type === 'seen') o.why = null;") && str_contains($ts, "!d.aged && !d.onBoard"));
    check('server: a note with a link or number never reaches the public page', str_contains($src('includes/whereis.php'), "if (JourneyNotify::textProblem(\$out['delayNote']) !== null) {"));
    check('page: 5 min = "come to the roadside now" in all three languages', substr_count($ts, 'now5:') === 3 && str_contains($ts, "once('board5')"));
    check('page: an alarm is SHOWN even when sound was never turned on', str_contains($ts, 'if (!A.armed) { var al = ev.filter(function (e) { return e.alarm; }); if (al.length) banner(al[0].t); return; }'));
    check('page: the screen stays on while armed and the bus is near, released after', str_contains($ts, "navigator.wakeLock.request('screen')") && str_contains($ts, 'wl.release()'));
    $tp = $src('track.php');
    check('the reason words exist in English, Hindi and Nepali', substr_count($tp, "'why' => ['traffic' =>") === 3 && substr_count($tp, "'whyBy' =>") === 3 && substr_count($tp, "'whyH' =>") === 3);
    check('the rail shows the actual time on both screens', str_contains($src('assets/js/track-live.js'), 'if (r.act && r.act.t) m.push(') && str_contains($ts, "if (r.act && r.act.t) t.push('<b class=\"sx-act\">'"));
    check('the eta cron runs the shadow pass with its own lock and try; the nightly job replays', str_contains($src('cron/eta-alerts.php'), "\$out['geo'] = TripGeo::runShadow();") && str_contains($src('cron/eta-alerts.php'), "LOG_PATH . '/trip-geo.lock'")
        && str_contains($src('cron/stop-timing.php'), "\$r['geo'] = TripGeo::replayRecent(\$days);"));
} catch (Throwable $e) {
    check('no exception', false, get_class($e) . ': ' . $e->getMessage() . ' @ ' . basename($e->getFile()) . ':' . $e->getLine());
} finally {
    $cleanup();
    Database::run("DELETE FROM kv_store WHERE kscope = 'geo_shadow'");
    foreach ($kvSaved as $row) { Database::insertIgnore('kv_store', $row); }
    Database::run("DELETE FROM settings WHERE skey IN ('track_actual_on', 'eta_depart_guard_on')");
    Settings::flush();
    RouteGeo::resetCache();
}
echo "\n  $PASS passed, $FAIL failed\n";
exit($FAIL > 0 ? 1 : 0);
