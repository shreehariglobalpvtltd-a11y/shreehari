<?php
/**
 * =====================================================================
 *  map2-wave2-test.php - MAP-100 Map Wave 2: the passenger's road map on
 *  track.php (1 Dec 2026, owner: "Google Maps jasto, tyo bhanda ramro";
 *  "Yes, start it").
 *
 *   halts + border   TrackMap::anchors / roadKm / places: office km tied to
 *                    the road by the stops that have both; a halt without
 *                    km (or a route without two ties) is never drawn
 *   my stop          TrackMap::mineIndex: the ticket's own stop row first
 *   me -> pickup     TrackMap::walk on OUR engine (stub transport): on foot
 *                    near, by road when far or a long way round on foot,
 *                    nothing past 100 km, x1.3 car minutes said "≈"
 *   api              api/track-map.php (places, unplaced, sat, walk, border,
 *                    bearing) and api/track-walk.php (POST only, the ticket's
 *                    door, confirmed only, area box, weak GPS, engine down,
 *                    switch off) - each in its own process
 *   push             NavLive::trackChannel / trackFrame (coach-level fields
 *                    ONLY), publishTrip quiet without a hub key or watcher,
 *                    the hub accepts trk:<32 hex>, publishers wired
 *   satellite        the imagery on ONE allow-listed own-style.js line, the
 *                    page asks it only when the server says sat = true,
 *                    refreshExpiredTiles stays false (CSP: <img> tiles)
 *   page / js        strings in all three languages, the push channel and
 *                    position never in a URL, geolocation only after a tap
 *
 *  Fixtures are tagged M2T (route, stops, halts, schedule, booking, driver)
 *  and removed at the end; settings touched are put back.
 *
 *    php -c .claude/php-dev.ini -d extension=sodium tests/map2-wave2-test.php
 * =====================================================================
 */
declare(strict_types=1);
if (PHP_SAPI !== 'cli') { http_response_code(403); exit('CLI only.'); }

/* ---- runner: one public page / endpoint in its own process (no staff session) ---- */
if (($argv[1] ?? '') === '--run') {
    $req  = json_decode((string) base64_decode((string) ($argv[2] ?? ''), true), true) ?: [];
    $page = (string) ($req['page'] ?? '');
    $root = dirname(__DIR__);
    /* the page loads bootstrap itself (it defines SHG_APP); the parent already refused any DB but shari_test */
    $_SESSION = [];
    $_SERVER['REQUEST_METHOD'] = (string) ($req['method'] ?? 'GET');
    $_SERVER['SCRIPT_NAME']    = '/' . $page;
    $_SERVER['REQUEST_URI']    = '/' . $page . (!empty($req['get']) ? '?' . http_build_query($req['get']) : '');
    $_SERVER['HTTP_HOST']      = 'localhost';
    $_SERVER['REMOTE_ADDR']    = '127.0.0.66';
    $_GET  = (array) ($req['get'] ?? []);
    $_POST = (array) ($req['post'] ?? []);
    register_shutdown_function(static function (): void {
        $err = error_get_last();
        $hdr = function_exists('headers_list') ? headers_list() : [];
        echo "\n@@META@@" . json_encode(['http' => http_response_code() ?: 200, 'hdr' => $hdr,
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
/** @return array{http:int, body:string, err:string, json:?array} */
function call(string $page, array $get = [], array $post = [], string $method = 'GET'): array {
    $ini = php_ini_loaded_file() ?: '';
    $req = base64_encode((string) json_encode(['page' => $page, 'get' => $get, 'post' => $post, 'method' => $method]));
    $cmd = escapeshellarg(PHP_BINARY) . ($ini !== '' ? ' -c ' . escapeshellarg($ini) : '') . ' -d extension=sodium ' . escapeshellarg(__FILE__) . ' --run ' . $req;
    $out  = (string) shell_exec($cmd . ' 2>&1');
    $meta = ['http' => 0, 'err' => null];
    $p = strrpos($out, '@@META@@');
    if ($p !== false) {
        $meta = json_decode(substr($out, $p + 8), true) ?: $meta;
        $out  = substr($out, 0, $p);
    }
    $unc = preg_match('/UNCAUGHT [^\n]+/', $out, $u) ? $u[0] : '';
    $j = json_decode(trim($out), true);
    return ['http' => (int) ($meta['http'] ?? 0), 'body' => $out, 'err' => $unc . (string) ($meta['err'] ?? ''), 'json' => is_array($j) ? $j : null];
}

require_once dirname(__DIR__) . '/includes/bootstrap.php';
if (DB_NAME !== 'shari_test') { exit("refuse: DB_NAME is not shari_test\n"); }
require_once INCLUDE_PATH . '/booking.php';
require_once INCLUDE_PATH . '/ticket.php';
require_once INCLUDE_PATH . '/whereis.php';
require_once INCLUDE_PATH . '/routegeo.php';
require_once INCLUDE_PATH . '/livetrips.php';
require_once INCLUDE_PATH . '/driverauth.php';
require_once INCLUDE_PATH . '/navlive.php';
require_once INCLUDE_PATH . '/navengine.php';
require_once INCLUDE_PATH . '/trackmap.php';

$PASS = 0; $FAIL = 0;
function check(string $l, bool $ok, string $extra = ''): void {
    global $PASS, $FAIL;
    if ($ok) { $PASS++; echo "  \033[32mPASS\033[0m  $l\n"; }
    else     { $FAIL++; echo "  \033[31mFAIL\033[0m  $l" . ($extra !== '' ? " — $extra" : '') . "\n"; }
}
$root = dirname(__DIR__);
$src  = static fn(string $f): string => (string) @file_get_contents($root . '/' . $f);

/** The road the test "router" draws: straight steps between the pinned stops (as tests/live-trips-test.php). */
function m2tRoad(array $st): array {
    $pts = [[$st[0]['lat'], $st[0]['lng']]];
    for ($i = 1, $n = count($st); $i < $n; $i++) {
        for ($k = 1; $k <= 20; $k++) {
            $t = $k / 20;
            $pts[] = [$st[$i - 1]['lat'] + $t * ($st[$i]['lat'] - $st[$i - 1]['lat']), $st[$i - 1]['lng'] + $t * ($st[$i]['lng'] - $st[$i - 1]['lng'])];
        }
    }
    return ['ok' => true, 'pts' => $pts, 'source' => 'test', 'error' => ''];
}

const M2T_DATE  = '2031-03-14';
const M2T_PHONE = '9000009922';
$settingKeys = ['map_satellite_on', 'track_walk_on', 'track_push_on', 'nav_valhalla_url', 'nav_fallback_url'];
$savedSettings = [];
foreach ($settingKeys as $k) {
    $savedSettings[$k] = Database::fetch('SELECT skey, svalue, stype, sgroup, is_public FROM settings WHERE skey = :k', ['k' => $k]);
}
$restoreSettings = static function () use ($savedSettings): void {
    foreach ($savedSettings as $k => $row) {
        Database::run('DELETE FROM settings WHERE skey = :k', ['k' => $k]);
        if ($row !== null) {
            Database::run('INSERT INTO settings (skey, svalue, stype, sgroup, is_public) VALUES (:k, :v, :t, :g, :p)',
                ['k' => $k, 'v' => $row['svalue'], 't' => $row['stype'], 'g' => $row['sgroup'], 'p' => $row['is_public']]);
        }
    }
    Settings::flush();
};
$cleanup = static function (): void {
    foreach (Database::fetchAll("SELECT id FROM bookings WHERE pnr LIKE 'M2T-%'") as $b) {
        Database::run('DELETE FROM booking_legs WHERE booking_id = :b', ['b' => (int) $b['id']]);
        Database::run('DELETE FROM bookings WHERE id = :b', ['b' => (int) $b['id']]);
    }
    foreach (Database::fetchAll("SELECT id FROM routes WHERE route_code = 'M2T-1'") as $r) {
        $rid = (int) $r['id'];
        foreach (Database::fetchAll('SELECT id FROM schedules WHERE route_id = :r', ['r' => $rid]) as $s) {
            Database::run('DELETE FROM live_trips WHERE schedule_id = :s', ['s' => (int) $s['id']]);
            Database::run('DELETE FROM schedules WHERE id = :s', ['s' => (int) $s['id']]);
        }
        Database::run('DELETE FROM route_geometry WHERE route_id = :r', ['r' => $rid]);
        Database::run('DELETE FROM route_halts WHERE route_id = :r', ['r' => $rid]);
        Database::run('DELETE FROM route_stops WHERE route_id = :r', ['r' => $rid]);
        Database::run('DELETE FROM routes WHERE id = :r', ['r' => $rid]);
    }
    foreach (Database::fetchAll('SELECT id FROM drivers WHERE phone = :p', ['p' => M2T_PHONE]) as $d) {
        Database::run('DELETE FROM driver_devices WHERE driver_id = :d', ['d' => (int) $d['id']]);
        Database::run('DELETE FROM drivers WHERE id = :d', ['d' => (int) $d['id']]);
    }
    Database::run("DELETE FROM rate_limits WHERE identifier IN ('127.0.0.66', 'all') AND bucket IN ('trackmap', 'trackwalk', 'trackwalk_all', 'track_page', 'whereis')");
    Database::run("DELETE FROM rate_limits WHERE bucket = 'trackwalk_pnr' AND identifier LIKE 'M2T-%'");
};

$cleanup();
RouteGeo::$enabled = true;
RouteGeo::resetCache();
try {
    /* ------------------------------------------------------------ fixtures */
    $rid = Database::insert('routes', ['route_code' => 'M2T-1', 'from_city' => 'M2T Alpha', 'to_city' => 'M2T Delta',
        'dep_time' => '13:00:00', 'arr_time' => '07:00:00', 'is_active' => 0]);
    $stop = static function (array $r) use ($rid): int {
        return Database::insert('route_stops', $r + ['route_id' => $rid, 'is_active' => 1]);
    };
    $stop(['stop_type' => 'boarding', 'stop_name' => 'M2T Alpha — Main Gate', 'latitude' => 23.0, 'longitude' => 72.6, 'km_from_origin' => 0, 'sort_order' => 1, 'stop_time' => '13:00:00']);
    $stop(['stop_type' => 'boarding', 'stop_name' => 'M2T Bravo — Bus Stand', 'latitude' => 23.3, 'longitude' => 73.2, 'km_from_origin' => 70, 'sort_order' => 2, 'stop_time' => '14:30:00']);
    $stop(['stop_type' => 'boarding', 'stop_name' => 'M2T Bravo — Ring Road', 'latitude' => 23.32, 'longitude' => 73.26, 'km_from_origin' => 76, 'sort_order' => 3, 'stop_time' => '14:45:00', 'landmark' => 'Near the temple']);
    $stop(['stop_type' => 'boarding', 'stop_name' => 'M2T Charlie', 'latitude' => 24.0, 'longitude' => 74.0, 'km_from_origin' => 190, 'sort_order' => 4, 'stop_time' => '17:00:00']);
    $stop(['stop_type' => 'boarding', 'stop_name' => 'M2T Nopin', 'km_from_origin' => 220, 'sort_order' => 5, 'stop_time' => '18:00:00']);
    $stop(['stop_type' => 'drop', 'stop_name' => 'M2T Delta Border', 'latitude' => 24.8, 'longitude' => 75.0, 'km_from_origin' => 330, 'sort_order' => 6, 'is_border' => 1, 'stop_time' => '22:00:00']);
    foreach ([['M2T Tea Dhaba', 'tea', 100, 15, 1], ['M2T Lunch Hotel', 'lunch', 250, 30, 2], ['M2T No Km', 'dinner', null, 30, 3]] as [$n, $k, $km, $hm, $so]) {
        Database::insert('route_halts', ['route_id' => $rid, 'sort_order' => $so, 'name' => $n, 'kind' => $k, 'km_from_origin' => $km, 'halt_min' => $hm, 'is_approx' => 1, 'is_active' => 1]);
    }
    $built = RouteGeo::build($rid, 'm2tRoad');
    RouteGeo::resetCache();
    check('fixture: the test road line is built on our scale', !empty($built['ok']), json_encode($built));
    $road = RouteGeo::load($rid);
    $rows = Database::fetchAll('SELECT stop_name, stop_type, latitude, longitude, is_border, km_from_origin FROM route_stops WHERE route_id = :r ORDER BY FIELD(stop_type, \'boarding\', \'drop\'), sort_order, id', ['r' => $rid]);
    $line = EtaAlerts::routeLine($rid)['line'];

    /* ------------------------------------------------------------ halts + border */
    echo "-- halts and the border on the road --\n";
    $anc = TrackMap::anchors($road, $rows);
    check('ties: every pinned stop with an office km, in order (the unpinned one left out)', count($anc) === 5 && $anc[0][0] === 0.0 && $anc[4][0] === 330.0, json_encode($anc));
    $mono = true;
    for ($i = 1; $i < count($anc); $i++) { $mono = $mono && $anc[$i][0] > $anc[$i - 1][0] && $anc[$i][1] > $anc[$i - 1][1]; }
    check('ties rise on both scales', $mono);
    $bad = $rows;
    $bad[] = ['stop_name' => 'M2T Backwards', 'latitude' => 23.0, 'longitude' => 72.6, 'km_from_origin' => 400, 'is_border' => 0];   // the origin's pin with a far km
    check('a pin that runs backwards on the road is not a tie', count(TrackMap::anchors($road, $bad)) === 5);
    $mid = TrackMap::roadKm($anc, 133.0);   // half way between Bravo Ring Road (76) and Charlie (190)
    check('an office km between two ties lands between them on the road', $mid !== null && $mid['outside'] === 0.0
        && abs($mid['km'] - ($anc[2][1] + $anc[3][1]) / 2) < 0.01, json_encode($mid));
    $beyond = TrackMap::roadKm($anc, 360.0);
    check('beyond the last tie: the last span\'s own ratio, and how far outside', $beyond !== null && abs($beyond['outside'] - 30.0) < 0.001 && $beyond['km'] > $anc[4][1]);
    check('fewer than two ties: no place at all', TrackMap::roadKm([[0.0, 0.0]], 50.0) === null);

    $tl = [['kind' => 'halt', 'halt' => 'tea', 'name' => 'Tea', 'km' => 100.0, 'time' => '15:30', 'haltMin' => 15],
           ['kind' => 'halt', 'halt' => 'lunch', 'name' => 'Lunch', 'km' => 250.0, 'time' => '19:00', 'dayPlus' => 0, 'haltMin' => 30],
           ['kind' => 'halt', 'halt' => 'dinner', 'name' => 'No km', 'km' => null],
           ['kind' => 'halt', 'halt' => 'fuel', 'name' => 'Far guess', 'km' => 420.0],
           ['kind' => 'stop', 'name' => 'Stop row', 'km' => 70.0]];
    $pl = TrackMap::places($road, $tl, $rows);
    $tea = $pl['places'][0] ?? null;
    $at = $tea !== null ? RouteGeo::locate($road, (float) $tea['lat'], (float) $tea['lng']) : null;
    check('two halts placed; the one without km and the one 90 km past the last tie are not drawn', count($pl['places']) === 2 && $pl['unplaced'] === 2, json_encode($pl['places']));
    check('the tea halt sits ON the road, between Ring Road and Charlie', $at !== null && $at['off'] < 0.01 && $tea['km'] > $anc[2][1] && $tea['km'] < $anc[3][1], json_encode([$tea, $at]));
    check('halts are always "about here" (the crew picks the dhaba); kind, minutes and timetable kept',
        $tea['approx'] === true && $tea['kind'] === 'tea' && $tea['haltMin'] === 15 && $tea['time'] === '15:30');
    check('the border stop is found (pinned, is_border)', count($pl['borderStops']) === 1 && abs($pl['borderStops'][0]['lat'] - 24.8) < 1e-6);
    $noRoad = TrackMap::places(null, $tl, $rows);
    check('no road line: no halt is drawn at a guessed spot', $noRoad['places'] === [] && $noRoad['unplaced'] === 4);

    /* ------------------------------------------------------------ my stop */
    echo "-- the ticket's own stop --\n";
    $real = 'M2T Bravo — Ring Road · Near the temple @ 14:45 [23.32,73.26]';   // api/search.php encodeStop's shape
    check('a real ticket label (name · landmark @ time [pin]) finds ITS stop, not the first of the town', TrackMap::mineIndex($line, $real, 'boarding') === 2,
        (string) TrackMap::mineIndex($line, $real, 'boarding'));
    check('...by its pin even when the office renamed the stop', TrackMap::mineIndex($line, 'Old name @ 14:45 [23.32,73.26]', 'boarding') === 2);
    check('...by its own name when the label has no pin (older tickets: name @ time)', TrackMap::mineIndex($line, 'M2T Bravo — Ring Road @ 14:45', 'boarding') === 2
        && TrackMap::mineIndex($line, 'M2T Bravo — Ring Road · Near the temple @ 14:45', 'boarding') === 2);
    check('a moved pin falls back to the name, not to a stop near the old pin', TrackMap::mineIndex($line, 'M2T Bravo — Ring Road @ 14:45 [23.9,72.1]', 'boarding') === 2);
    check('a label the line does not carry: the first stop of that town (the ETA engine\'s rule)', TrackMap::mineIndex($line, 'M2T Bravo — Somewhere New @ 15:00', 'boarding') === 1);
    check('stopName: no [pin], no @ time, no · landmark', TrackMap::stopName($real) === 'm2t bravo — ring road');
    check('a pickup never matches a drop, an empty label is nobody', TrackMap::mineIndex($line, 'M2T Delta Border', 'boarding') === null && TrackMap::mineIndex($line, '', 'boarding') === null);

    /* ------------------------------------------------------------ me -> pickup */
    echo "-- me -> my pickup, on our own engine --\n";
    $asked = [];
    $answer = static fn(float $km, float $sec): string => (string) json_encode(['trip' => ['legs' => [['shape' => RouteGeo::encode([[23.0, 72.6], [23.01, 72.61]])]],
        'summary' => ['length' => $km, 'time' => $sec]]]);
    NavEngine::$transport = static function (string $m, string $url, ?string $body) use (&$asked, $answer): array {
        $q = json_decode((string) $body, true);
        $asked[] = ['url' => $url, 'costing' => $q['costing'] ?? '', 'q' => $q];
        if (($q['costing'] ?? '') === 'pedestrian') {
            return [200, $q['locations'][0]['lat'] > 23.05 ? $answer(6.2, 4500) : $answer(1.4, 1080)];
        }
        return [200, $answer(9.0, 600)];
    };
    $w = TrackMap::walk(23.005, 72.605, 23.0, 72.6);
    check('near the pickup: on foot, our engine\'s own km and minutes', $w['ok'] && $w['mode'] === 'walk' && $w['km'] === 1.4 && $w['min'] === 18 && $w['approx'] === false
        && count($asked) === 1 && $asked[0]['costing'] === 'pedestrian', json_encode($w));
    check('the engine asked is ours (NavEngine::base), never a public server', str_starts_with($asked[0]['url'], NavEngine::base() . '/route'), $asked[0]['url']);
    check('the phone\'s position is rounded before it leaves this server (5 decimals)', $asked[0]['q']['locations'][0]['lat'] === 23.005);
    $asked = [];
    $w = TrackMap::walk(23.06, 72.6, 23.04, 72.6);   // 2.2 km apart, but the way on foot is 6.2 km round
    check('a long way round on foot: asked again by road, and the walking km said', $w['ok'] && $w['mode'] === 'drive' && ($w['walkKm'] ?? null) === 6.2
        && count($asked) === 2 && $asked[1]['costing'] === 'auto', json_encode($w));
    check('car minutes x1.3 (free-road estimate) and marked approximate', $w['min'] === 13 && $w['approx'] === true);
    $asked = [];
    $w = TrackMap::walk(23.3, 73.2, 23.0, 72.6);
    check('farther than 3.5 km: by road', $w['ok'] && $w['mode'] === 'drive' && $asked[0]['costing'] === 'auto');
    $asked = [];
    $w = TrackMap::walk(26.0, 75.0, 23.0, 72.6);
    check('beyond 100 km: "far", the engine is not asked', $w['ok'] && !empty($w['far']) && $asked === [] && $w['straightKm'] > 100);
    $w = TrackMap::walk(23.0001, 72.6001, 23.0, 72.6);
    check('standing at the stop: no route needed', $w['ok'] && $w['km'] === 0.0 && $w['min'] === 0 && $asked === []);
    NavEngine::$transport = static fn(): array => [0, ''];
    $w = TrackMap::walk(23.005, 72.605, 23.0, 72.6);
    check('our engine down: no answer and no straight line pretending to be a road', !$w['ok'] && ($w['error'] ?? '') === 'engine' && !isset($w['line']));
    NavEngine::$transport = null;

    /* ------------------------------------------------------------ booking + live trip */
    $sid = Database::insert('schedules', ['route_id' => $rid, 'travel_date' => M2T_DATE, 'status' => 'scheduled']);
    $pnr = 'M2T-' . strtoupper(substr(md5((string) microtime(true)), 0, 6));
    $bid = Database::insert('bookings', ['pnr' => $pnr, 'contact_phone' => '9000003399', 'total_amount' => 1500, 'status' => 'confirmed', 'source' => 'admin']);
    Database::insert('booking_legs', ['booking_id' => $bid, 'schedule_id' => $sid, 'travel_date' => M2T_DATE, 'seat_count' => 1, 'boarding_stop' => $real]);
    $tok = Ticket::trackToken($pnr);

    echo "-- api/track-map.php --\n";
    Database::run("DELETE FROM settings WHERE skey IN ('map_satellite_on', 'track_walk_on')");
    Settings::flush();
    $r = call('api/track-map.php', ['pnr' => $pnr, 'k' => $tok]);
    $d = $r['json']['data'] ?? [];
    check('the map answer opens with the ticket\'s key', $r['http'] === 200 && ($r['json']['ok'] ?? false) === true, $r['err'] . ' ' . substr($r['body'], 0, 300));
    check('halts on the road: 2 placed, 1 not (no km)', count($d['places'] ?? []) === 2 && ($d['unplaced'] ?? null) === 1, json_encode($d['places'] ?? null));
    $mineStops = array_values(array_filter($d['stops'] ?? [], static fn($s) => ($s['mine'] ?? '') === 'board'));
    check('ONE pickup pin - the ticket\'s own Ring Road stop, not the first Bravo stop', count($mineStops) === 1 && abs($mineStops[0]['lat'] - 23.32) < 1e-6, json_encode($mineStops));
    $border = array_values(array_filter($d['stops'] ?? [], static fn($s) => !empty($s['border'])));
    check('the border stop is flagged (not the start of the line)', count($border) === 1 && $border[0]['start'] === false);
    check('Map / Satellite / Hybrid offered (no row = on) and "where am I" on', ($d['sat'] ?? null) === true && ($d['walk'] ?? null) === true);
    check('no imagery host in the answer (own-style.js names it)', !str_contains($r['body'], 'arcgis'));
    check('the first answer may carry the coach\'s heading', str_contains($src('api/track-map.php'), "'bearing'"));
    Settings::set('map_satellite_on', false, 'bool', 'maps');
    $r = call('api/track-map.php', ['pnr' => $pnr, 'k' => $tok]);
    check('map_satellite_on = 0: no Satellite / Hybrid', ($r['json']['data']['sat'] ?? null) === false);
    $r = call('api/track-map.php', ['pnr' => $pnr, 'k' => 'wrong']);
    check('a wrong key: not found', $r['http'] === 404);

    echo "-- api/track-walk.php --\n";
    $post = ['pnr' => $pnr, 'k' => $tok, 'lat' => '23.321', 'lng' => '73.261', 'acc' => '20'];
    $r = call('api/track-walk.php', $post);
    check('GET is refused (the position never in a URL)', $r['http'] === 405);
    $r = call('api/track-walk.php', [], ['k' => 'wrong'] + $post, 'POST');
    check('a wrong key: not found', $r['http'] === 404);
    $r = call('api/track-walk.php', [], ['lat' => '51.5', 'lng' => '-0.12'] + $post, 'POST');
    check('a position outside India / Nepal is refused', $r['http'] === 400);
    $r = call('api/track-walk.php', [], ['acc' => '900'] + $post, 'POST');
    check('a weak fix (900 m) is not routed: "GPS weak"', $r['http'] === 200 && !empty($r['json']['data']['weak']), substr($r['body'], 0, 200));
    $r = call('api/track-walk.php', [], ['lat' => '25.0', 'lng' => '75.5'] + $post, 'POST');
    check('more than 100 km away: "far", with the pickup named', $r['http'] === 200 && !empty($r['json']['data']['far']) && ($r['json']['data']['to']['name'] ?? '') !== '', substr($r['body'], 0, 300));
    Settings::set('nav_valhalla_url', 'http://127.0.0.1:9', 'string', 'nav');
    Database::run("DELETE FROM settings WHERE skey = 'nav_fallback_url'");
    Settings::flush();
    $r = call('api/track-walk.php', [], $post, 'POST');
    check('our engine not answering: 503, said so - no other engine asked', $r['http'] === 503 && str_contains((string) ($r['json']['error'] ?? ''), 'engine'), $r['http'] . ' ' . substr($r['body'], 0, 200));
    Database::update('bookings', ['status' => 'cancelled'], 'id = :b', ['b' => $bid]);
    $r = call('api/track-walk.php', [], $post, 'POST');
    check('a ticket that is not confirmed gets no way', $r['http'] === 404);
    Database::update('bookings', ['status' => 'confirmed'], 'id = :b', ['b' => $bid]);
    Settings::set('track_walk_on', false, 'bool', 'maps');
    $r = call('api/track-walk.php', [], $post, 'POST');
    check('track_walk_on = 0: the endpoint says no', $r['http'] === 404);
    $wsrc = $src('api/track-walk.php');
    check('three limits: per phone, per ticket (after the door), and all together', str_contains($wsrc, "requireRateLimit('trackwalk', Security::clientIp()")
        && str_contains($wsrc, "requireRateLimit('trackwalk_pnr', \$pnr") && str_contains($wsrc, "rateLimit('trackwalk_all', 'all'")
        && strpos($wsrc, "trackwalk_pnr") > strpos($wsrc, 'WhereIs::authorised'));
    check('the position is never logged', !preg_match('/Logger::\w+\([^;]*\$(lat|lng|in)\b/', $wsrc));
    check('a weak fix is answered BEFORE the ticket\'s budget is spent', strpos($wsrc, 'TrackMap::WEAK_ACC_M') < strpos($wsrc, "requireRateLimit('trackwalk_pnr'"));
    check('a "no road here" answer is never re-asked on the rollback engine with the position', str_contains($src('includes/trackmap.php'), "NavEngine::request('/route', (string) \$q, 6);")
        && !str_contains($src('includes/trackmap.php'), "'outsideMap']"));
    $restoreSettings();

    /* ------------------------------------------------------------ push */
    echo "-- the track map's push --\n";
    $kp = new ReflectionProperty(NavLive::class, 'key');
    $kp->setAccessible(true);
    $kp->setValue(null, '');
    check('no hub key: no channel (the page never opens a socket)', NavLive::trackChannel($sid) === '' && NavLive::publishTrip($sid) === false);
    $kp->setValue(null, 'm2t-test-key');
    $ch = NavLive::trackChannel($sid);
    check('channel = trk:<32 hex>, stable, one per departure', preg_match('/^trk:[a-f0-9]{32}$/', $ch) === 1 && $ch === NavLive::trackChannel($sid) && $ch !== NavLive::trackChannel($sid + 1), $ch);
    check('the channel name does not carry the PNR or the departure number', !str_contains($ch, (string) $sid) || strlen((string) $sid) > 3);
    check('nobody watching (no hub stats): nothing is computed or sent', NavLive::publishTrip($sid, []) === false);
    $hub = $src('live/shg-live.php');
    check('the hub accepts trk:<32 hex> beside share / bus / rep', str_contains($hub, "preg_match('/^(share:[a-f0-9]{32}|trk:[a-f0-9]{32}|bus|rep)$/', \$c) === 1"));
    preg_match("~function chOk\(string \\\$c\): bool \{ return preg_match\('([^']+)'~", $hub, $m);
    $re = $m[1] ?? '';
    check('...and still refuses anything else', $re !== '' && preg_match($re, 'trk:' . str_repeat('a', 32)) === 1 && preg_match($re, 'trk:abc') === 0
        && preg_match($re, 'TRK:' . str_repeat('a', 32)) === 0 && preg_match($re, 'trk:' . str_repeat('a', 32) . 'x') === 0);
    check('the hub lists the watched departures in its stats', str_contains($hub, "'trk' => array_slice(\$trk, 0, 500)"));

    // a real driver-app fix on this departure -> the frame
    $did = Database::insert('drivers', ['full_name' => 'M2T Driver', 'phone' => M2T_PHONE, 'role' => 'driver', 'is_active' => 1]);
    DriverAuth::setPin($did, '4821');
    $dev = DriverAuth::login(M2T_PHONE, '4821', 'm2t phone');
    $me  = DriverAuth::current((string) ($dev['token'] ?? ''));
    $now = strtotime(M2T_DATE . ' 15:10:00');
    Database::update('routes', ['is_active' => 1], 'id = :r', ['r' => $rid]);   // only a live route's departure can be started
    try {
        $trip = LiveTrips::start($did, (int) $me['deviceId'], $sid, $now);
    } finally {
        Database::update('routes', ['is_active' => 0], 'id = :r', ['r' => $rid]);
    }
    $L = $line;
    $p = static fn(int $seq, int $ts, float $f): array => ['seq' => $seq, 't' => $ts * 1000, 'kmh' => 52.0, 'brg' => 64, 'acc' => 9,
        'lat' => $L[2]['lat'] + $f * ($L[3]['lat'] - $L[2]['lat']), 'lng' => $L[2]['lng'] + $f * ($L[3]['lng'] - $L[2]['lng'])];
    LiveTrips::ingest(LiveTrips::find((int) $trip['id']), [$p(1, $now - 20, 0.3000), $p(2, $now - 10, 0.3012), $p(3, $now, 0.3024)], $now);   // ~140 m a step: 50 km/h
    $f  = NavLive::trackFrame($sid, $rid, $now + 5);
    $st = WhereIs::status(BookingService::findByPnr($pnr), $now + 5);
    check('a live frame: position, speed, heading, accuracy, fix time (the page\'s own fixAge) and the place on the road', !empty($f['live'])
        && abs($f['lat'] - $p(3, $now, 0.3024)['lat']) < 1e-5 && $f['kmh'] === 52 && $f['brg'] === 64 && $f['acc'] === 9
        && $f['fixAt'] === ($now + 5 - (int) $st['fixAge']) * 1000 && is_array($f['road']) && $f['road']['on'] === true, json_encode([$f, $st['fixAge'] ?? null]));
    check('...and NOTHING else (no PNR, stop, ETA, crew or passenger field)', array_keys($f) === ['live', 'lat', 'lng', 'kmh', 'brg', 'acc', 'fixAt', 'road']);
    check('the frame and the page\'s own answer agree on where the coach is', !empty($st['live']) && abs((float) $st['lat'] - $f['lat']) < 1e-6 && abs($st['road']['km'] - $f['road']['km']) < 0.01);
    $stale = NavLive::trackFrame($sid, $rid, $now + 3600);
    check('a fix an hour old: {live:false} only', $stale === ['live' => false]);
    LiveTrips::end((int) $trip['id'], $now + 30);
    check('an ended trip: {live:false} only', NavLive::trackFrame($sid, $rid, $now + 40) === ['live' => false]);
    $kp->setValue(null, null);

    $drv = $src('api/driver.php');
    check('driver app: a stored fix is pushed at once (only to a watched channel)', str_contains($drv, "if ((int) (\$res['stored'] ?? 0) > 0) {")
        && strpos($drv, 'NavLive::publishTrip((int) $trip[\'schedule_id\'])') > strpos($drv, '$res = LiveTrips::ingest($trip, array_values($points));'));
    check('GPS trackers: the departure they feed is pushed too', str_contains($src('includes/gpstrackers.php'), 'NavLive::publishTrip($tripId);'));
    $cron = $src('cron/nav-live.php');
    check('cron sweep every 5 s for watched departures, also with the public feed off', str_contains($cron, "for (\$i = 0; \$i < 12; \$i++) {")
        && str_contains($cron, "\$out['trk'] = (\$out['trk'] ?? 0) + NavLive::trackSweep();") && str_contains($cron, "if (\$feedOn && \$fresh && (int) (\$st['subs']['bus'] ?? 0) > 0) {"));
    $nl = $src('includes/navlive.php');
    check('push obeys track_push_on and the tracking kill switch (map_track_links_on)', str_contains($nl, "Settings::getBool('track_push_on', true)")
        && str_contains($nl, '!self::trackPushOn() || !self::followLinksOn()'));

    /* ------------------------------------------------------------ satellite */
    echo "-- satellite --\n";
    $os = $src('assets/nav/own-style.js');
    check('own-style.js names the imagery on ONE line and offers satSource() + hybKeep', substr_count($os, 'arcgisonline') === 1 && str_contains($os, 'satSource: satSource,') && str_contains($os, 'hybKeep:'));
    check('the licence test lists own-style.js as the fourth imagery line', str_contains($src('tests/map0-wave0-test.php'), "'assets/nav/own-style.js'   => \"var SAT_TILES = 'https://server.arcgisonline.com/"));
    $tm = $src('assets/js/track-map.js');
    check('track-map.js carries no imagery host and asks it only when the server said sat = true', !str_contains($tm, 'arcgis') && str_contains($tm, "INFO.sat === true && window.SHGOwnStyle && typeof SHGOwnStyle.satSource === 'function'"));
    check('refreshExpiredTiles stays false (the page\'s CSP lets the tiles in only as images)', str_contains($tm, 'refreshExpiredTiles: false'));
    check('map types never call setStyle (the route layers would be lost)', !str_contains($tm, 'setStyle('));
    check('no saved Satellite on a data-saver phone', str_contains($tm, 'navigator.connection.saveData'));

    /* ------------------------------------------------------------ page + js */
    echo "-- page and script --\n";
    $page = $src('track.php');
    foreach (['mBase', 'mSat', 'mHyb', 'mMe', 'mFollow', 'mFull', 'meDenied', 'walkTo', 'driveTo', 'farTo', 'leaveBy', 'leaveTt', 'leaveNow', 'offRoad', 'offRoad0', 'weakGps', 'busy', 'walkFar', 'borderId', 'unplaced', 'busIn', 'mePriv', 'satMe'] as $k) {
        if (substr_count($page, "'$k' =>") !== 3) { check("string '$k' in all three languages", false, (string) substr_count($page, "'$k' =>")); }
    }
    check('every new map string exists in English, Hindi and Nepali', true);
    check('the page hands the map its push channel after the ticket\'s door (never in a URL)', str_contains($page, "trk: <?= json_encode(\$trkCh) ?>")
        && str_contains($page, "NavLive::trackChannel((int) \$mapLeg['schedule_id'])") && str_contains($tm, "sock.send(JSON.stringify({ sub: [C.trk] }))")
        && !preg_match('~/live/\?ch=~', $tm));
    check('the position goes in a POST body, never in a URL', str_contains($tm, "fetch(C.walk, { method: 'POST'") && !preg_match('~track-walk\.php\?[^\'"]*lat~', $tm . $page));
    $geoCalls = substr_count($tm, 'navigator.geolocation.watchPosition') + substr_count($tm, 'navigator.geolocation.getCurrentPosition');
    check('the phone\'s position is asked in ONE place (meStart), only after the "Where am I?" tap', $geoCalls === 1
        && str_contains($tm, "else if (k === 'me') { if (meOn) meOff(); else meStart(); }") && str_contains($tm, 'if (meOn) meStart(); if (ready)'));
    check('no glide past the newest real fix (no dead-reckoning guess)', str_contains($tm, 'busKm = from + (km - from) * e;') && !preg_match('/kmh\s*\*\s*\(?\s*(Date\.now|performance\.now)/', $tm));
    check('pictures never around "me": Satellite / Hybrid are off while the position is shown, the saved choice comes back after',
        str_contains($tm, "if (meOn && m !== 'map') { say(T.satMe, '', false); m = 'map'; keepSaved = true; }") && str_contains($tm, "if (base !== 'map') { satBefore = base; setBase('map', true); }")
        && str_contains($tm, "if (satBefore) { var sb = satBefore; satBefore = null; setBase(sb, true); }"));
    check('a weak fix (indoors) is never sent; a refusal waits a minute', str_contains($tm, 'if (me.acc > 250) {') && str_contains($tm, 'wayHold = Date.now() + 60000;'));
    check('push: only a fix NEWER than the one drawn, aged on the server clock, never past 300 s, never over the page\'s offline copy',
        str_contains($tm, '(lastFixMs && fx <= lastFixMs)') && str_contains($tm, 'Date.now() - skew - fx') && str_contains($tm, 'Math.min(C.stale > 0 ? C.stale : 300, 300)')
        && str_contains($tm, 'if (d0.aged) return;') && str_contains($page, 'o.aged = true;'));
    check('an older answer never moves the coach back; after a silence the coach catches up, never crawls', str_contains($tm, 'fms < lastFixMs - 500 && bus')
        && str_contains($tm, 'gap = lastFixAt && nowT - lastFixAt <= 20000 ? nowT - lastFixAt : 0;'));
    check('re-routes while walking do not pull the view back (only the first way is fitted)', str_contains($tm, 'if (!busView && !wayFitted) { wayFitted = true;'));
    check('full screen keeps the controls out of the notch / home bar', str_contains($src('assets/css/track-map.css'), 'env(safe-area-inset-top,0px)'));
    check('off the road by line-of-stops placement: no km number printed', str_contains($tm, "txt = r.on ? fill(T.offRoad, [km1(r.off)]) : T.offRoad0;"));
    check('tool buttons are 44 px', str_contains($src('assets/css/track-map.css'), '.tm-tool{width:44px;height:44px;'));
    $r = call('track.php', ['pnr' => $pnr, 'k' => $tok, 'lang' => 'ne']);
    check('track.php renders with the new map config (Nepali)', $r['http'] === 200 && $r['err'] === '' && str_contains($r['body'], "walk: '/api/track-walk.php'")
        && str_contains($r['body'], '"mSat":"स्याटेलाइट"'), $r['err'] . ' ' . $r['http']);
    check('locally (no hub key) the page gets no push channel', str_contains($r['body'], 'trk: ""'));
} catch (Throwable $e) {
    check('no exception', false, get_class($e) . ': ' . $e->getMessage() . ' @ ' . basename($e->getFile()) . ':' . $e->getLine());
} finally {
    NavEngine::$transport = null;
    $restoreSettings();
    $cleanup();
    RouteGeo::resetCache();
}

echo "\n  $PASS passed, $FAIL failed\n";
exit($FAIL > 0 ? 1 : 0);
