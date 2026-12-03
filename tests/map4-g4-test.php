<?php
/**
 * =====================================================================
 *  map4-g4-test.php - SHARI NAV, Google-grade pass (map4, 3 Dec 2026,
 *  owner: "Google Maps ka sab core features ... afno map ma default
 *  location haru, pin point Google jasto, offline ni chalos, Google Map
 *  jasto notification").
 *
 *   stops api   api/nav-offices.php "stops": pinned stops of RUNNING routes
 *               that customers may see, one pin per place (pickup + drop =
 *               "both"), the routes listed, nothing from an inactive route,
 *               an agent-only stop, an unpinned or switched-off stop; the
 *               office pins and the satellite answer unchanged
 *   module      assets/nav/nav-g4.js in a sandbox: the bridge is required,
 *               class -> kind, every pin picture named, the map-ahead tiles
 *               stay inside our coverage and small (~80 per 60 km)
 *   page        navigate.html loads it and hands it the bridge (g4, back,
 *               navCfg); the style's grey POI layers are hidden, ours added
 *   sw          /navigate.html kept in shg-navpage-v1 (spared on activate,
 *               network-first, 2.5 s fall back), the shg-nav notification
 *               tap goes to the navigator window and "Stop" posts
 *               shg-nav-stop; VERSION moved
 *
 *  Fixtures are tagged M4T and removed at the end.
 *
 *    php -c .claude/php-dev.ini -d extension=sodium tests/map4-g4-test.php
 * =====================================================================
 */
declare(strict_types=1);
if (PHP_SAPI !== 'cli') { http_response_code(403); exit('CLI only.'); }

/* ---- runner: one public endpoint in its own process ---- */
if (($argv[1] ?? '') === '--run') {
    $req  = json_decode((string) base64_decode((string) ($argv[2] ?? ''), true), true) ?: [];
    $page = (string) ($req['page'] ?? '');
    if (strpos($page, '?') !== false) {                       // g4c: a query string -> $_GET
        [$page, $qs] = explode('?', $page, 2);
        parse_str($qs, $_GET);
    }
    $_SESSION = [];
    $_SERVER['REQUEST_METHOD'] = 'GET';
    $_SERVER['SCRIPT_NAME']    = '/' . $page;
    $_SERVER['REQUEST_URI']    = '/' . $page;
    $_SERVER['HTTP_HOST']      = 'localhost';
    $_SERVER['REMOTE_ADDR']    = '127.0.0.74';
    register_shutdown_function(static function (): void {
        $err = error_get_last();
        echo "\n@@META@@" . json_encode(['http' => http_response_code() ?: 200,
            'err' => $err !== null && in_array($err['type'], [E_ERROR, E_PARSE, E_CORE_ERROR, E_COMPILE_ERROR], true) ? $err['message'] : null]);
    });
    try {
        require dirname(__DIR__) . '/' . $page;
    } catch (Throwable $e) {
        http_response_code(500);
        echo "\nUNCAUGHT " . get_class($e) . ': ' . $e->getMessage();
    }
    exit(0);
}
/** @return array{http:int, body:string, err:string, json:?array} */
function call(string $page): array {
    $ini = php_ini_loaded_file() ?: '';
    $req = base64_encode((string) json_encode(['page' => $page]));
    $cmd = escapeshellarg(PHP_BINARY) . ($ini !== '' ? ' -c ' . escapeshellarg($ini) : '') . ' ' . escapeshellarg(__FILE__) . ' --run ' . $req;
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

$PASS = 0; $FAIL = 0;
function check(string $l, bool $ok, string $extra = ''): void {
    global $PASS, $FAIL;
    if ($ok) { $PASS++; echo "  \033[32mPASS\033[0m  $l\n"; }
    else     { $FAIL++; echo "  \033[31mFAIL\033[0m  $l" . ($extra !== '' ? " — $extra" : '') . "\n"; }
}
$root = dirname(__DIR__);
$src  = static fn(string $f): string => (string) @file_get_contents($root . '/' . $f);

$cleanup = static function (): void {
    foreach (Database::fetchAll("SELECT id FROM routes WHERE route_code IN ('M4T-1', 'M4T-2', 'M4T-3')") as $r) {
        Database::run('DELETE FROM route_stops WHERE route_id = :r', ['r' => (int) $r['id']]);
        Database::run('DELETE FROM routes WHERE id = :r', ['r' => (int) $r['id']]);
    }
    try { Database::run("DELETE FROM rate_limit WHERE bucket LIKE 'nav_offices%' OR bucket LIKE 'nav_place_info%'"); } catch (Throwable $e) {}
    try { Database::run("DELETE FROM nav_place_info WHERE osm_ref LIKE 'm4t%'"); } catch (Throwable $e) {}
};
$cleanup();

try {
    /* ---------------- fixtures ---------------- */
    $mkRoute = static function (string $code, string $from, string $to, int $active): int {
        return Database::insert('routes', ['route_code' => $code, 'from_city' => $from, 'to_city' => $to, 'dep_time' => '18:00:00',
            'arr_time' => '10:00:00', 'distance_km' => 100, 'base_fare' => 1000, 'is_active' => $active, 'sort_order' => 990]);
    };
    $mkStop = static function (int $rid, string $name, string $type, ?float $lat, ?float $lng, string $vis = 'customer,agent,counter', int $act = 1, string $lm = ''): void {
        Database::run(
            "INSERT INTO route_stops (route_id, stop_type, stop_name, landmark, stop_time, fare, latitude, longitude, km_from_origin, is_border, sort_order, is_active, visible_to)
             VALUES (:r, :t, :n, :lm, '18:00:00', 0, :la, :lo, 0, 0, 1, :a, :v)",
            ['r' => $rid, 't' => $type, 'n' => $name, 'lm' => $lm, 'la' => $lat, 'lo' => $lng, 'a' => $act, 'v' => $vis]
        );
    };
    $r1 = $mkRoute('M4T-1', 'M4T Alpha', 'M4T Omega', 1);
    $r2 = $mkRoute('M4T-2', 'M4T Omega', 'M4T Alpha', 1);
    $r3 = $mkRoute('M4T-3', 'M4T Ghost', 'M4T Omega', 0);
    $mkStop($r1, 'M4T Alpha Stand', 'boarding', 23.1111, 72.2222, 'customer,agent,counter', 1, 'Near the M4T tank');
    $mkStop($r2, 'M4T Alpha Stand', 'drop', 23.11112, 72.22221);                       // same place on the way back
    $mkStop($r1, 'M4T Omega Gate', 'drop', 27.5, 81.5);
    $mkStop($r1, 'M4T Agent Only', 'boarding', 24.0, 73.0, 'agent,counter');           // not for customers
    $mkStop($r1, 'M4T No Pin', 'boarding', null, null);                                 // no map pin
    $mkStop($r1, 'M4T Off Stop', 'boarding', 24.5, 73.5, 'customer,agent,counter', 0); // switched off
    $mkStop($r3, 'M4T Ghost Stop', 'boarding', 25.0, 74.0);                             // inactive route
    $mkStop($r1, 'M4T Bus Park', 'drop', 23.2, 72.3);                                   // g4b: two pins ~245 m apart
    $mkStop($r2, 'M4T Bus Park', 'boarding', 23.2022, 72.3);
    $mkStop($r1, 'M4T Twin', 'drop', 23.3, 72.3);                                       // same name 1.1 km apart = 2 places
    $mkStop($r2, 'M4T Twin', 'boarding', 23.31, 72.3);

    /* ---------------- api ---------------- */
    $res = call('api/nav-offices.php');
    $j = $res['json'] ?? [];
    check('nav-offices answers 200 JSON without a fatal', $res['http'] === 200 && ($j['ok'] ?? false) === true && $res['err'] === '', $res['http'] . ' ' . $res['err'] . ' ' . substr($res['body'], 0, 160));
    check('offices + satellite still there', is_array($j['offices'] ?? null) && is_bool($j['satellite'] ?? null));
    $stops = is_array($j['stops'] ?? null) ? $j['stops'] : [];
    $mine = array_values(array_filter($stops, static fn($s) => strpos((string) ($s['name'] ?? ''), 'M4T') === 0));
    $by = [];
    foreach ($mine as $s) { $by[$s['name']][] = $s; }
    check('stops is a list', is_array($j['stops'] ?? null));
    check('a pinned customer stop of a running route is there', isset($by['M4T Alpha Stand']) && isset($by['M4T Omega Gate']), json_encode(array_keys($by)));
    check('one pin for the same place on two routes', count($by['M4T Alpha Stand'] ?? []) === 1, (string) count($by['M4T Alpha Stand'] ?? []));
    $a = $by['M4T Alpha Stand'][0] ?? [];
    check('pickup on one route + drop on another = both', ($a['kind'] ?? '') === 'both', (string) ($a['kind'] ?? ''));
    check('both routes listed on the shared pin', count($a['routes'] ?? []) === 2 && in_array('M4T Alpha → M4T Omega', $a['routes'] ?? [], true), json_encode($a['routes'] ?? null, JSON_UNESCAPED_UNICODE));
    check('landmark carried', ($a['landmark'] ?? '') === 'Near the M4T tank');
    check('lat / lng are numbers', is_float($a['lat'] ?? null) && is_float($a['lng'] ?? null) && abs($a['lat'] - 23.1111) < 0.001);
    check('drop-only stop says drop', (($by['M4T Omega Gate'][0]['kind'] ?? '') === 'drop'));
    check('same name ~245 m apart = one pin (both), at the first pin', count($by['M4T Bus Park'] ?? []) === 1 && (($by['M4T Bus Park'][0]['kind'] ?? '') === 'both') && abs(($by['M4T Bus Park'][0]['lat'] ?? 0) - 23.2) < 0.0001);
    check('same name 1.1 km apart stays two pins', count($by['M4T Twin'] ?? []) === 2, (string) count($by['M4T Twin'] ?? []));
    check('agent-only stop is NOT public', !isset($by['M4T Agent Only']));
    check('a stop without a pin is not drawn', !isset($by['M4T No Pin']));
    check('a switched-off stop is not drawn', !isset($by['M4T Off Stop']));
    check('a stop of an inactive route is not drawn', !isset($by['M4T Ghost Stop']));
    $keysOk = true;
    foreach ($stops as $s) {
        $k = array_keys($s); sort($k);
        if ($k !== ['kind', 'landmark', 'lat', 'lng', 'name', 'routes']) { $keysOk = false; break; }
    }
    check('each stop carries only name, landmark, kind, routes, lat, lng (no ids, fares or times)', $keysOk);
    check('route_stops read through prepared SQL with the customer filter', (bool) preg_match("/FIND_IN_SET\('customer', s\.visible_to\)/", $src('api/nav-offices.php')));

    /* ---------------- g4c: place details ---------------- */
    Database::run((string) file_get_contents($root . '/database/upgrade-2026-12-03-g4c-place-info.sql'));
    Database::run((string) file_get_contents($root . '/database/upgrade-2026-12-03-g4c-place-info.sql'));   // twice = idempotent
    $ins = static function (string $ref, string $name, float $lat, float $lng, string $ph, string $web, string $h): void {
        Database::run('INSERT INTO nav_place_info (osm_ref, name, lat, lng, phone, website, hours) VALUES (:o, :n, :a, :b, :p, :w, :h)',
            ['o' => $ref, 'n' => $name, 'a' => $lat, 'b' => $lng, 'p' => $ph, 'w' => $web, 'h' => $h]);
    };
    $ins('m4t1', 'M4T Momo House', 10.5, 10.5, '+9779800000001', 'https://m4t.example/momo', 'Mo-Su 09:00-21:00');
    $ins('m4t2', 'M4T Next Door', 10.5003, 10.5, '+9779800000002', '', '');                 // ~33 m away, another name
    $ins('m4t3', 'M4T Bad Web', 11.0, 11.0, '12', 'javascript:alert(1)', '24/7');          // bad phone + bad link
    $pi = static fn(string $q): array => (call('api/nav-place-info.php?' . $q)['json'] ?? []);
    $a = $pi('lat=10.5001&lng=10.5&name=M4T+Momo+House');
    check('place info: the same name nearby gives phone, website, hours', ($a['info']['phone'] ?? '') === '+9779800000001' && ($a['info']['website'] ?? '') === 'https://m4t.example/momo' && ($a['info']['hours'] ?? '') === 'Mo-Su 09:00-21:00', json_encode($a));
    $b = $pi('lat=10.5003&lng=10.5&name=M4T+Momo+House');
    check('place info: the name wins over a closer neighbour', ($b['info']['phone'] ?? '') === '+9779800000001', json_encode($b));
    $c = $pi('lat=10.5009&lng=10.5&name=Some+Other+Shop');
    check('place info: no name match and no pin within 40 m = nothing (never a neighbour\'s phone)', array_key_exists('info', $c) && $c['info'] === null, json_encode($c));
    $d = $pi('lat=11.0&lng=11.0&name=M4T+Bad+Web');
    check('place info: a bad phone / a non-http link are never handed out', ($d['info']['phone'] ?? 'x') === '' && ($d['info']['website'] ?? 'x') === '' && ($d['info']['hours'] ?? '') === '24/7', json_encode($d));
    $e = call('api/nav-place-info.php?name=x');
    check('place info: lat / lng required (400)', $e['http'] === 400, (string) $e['http']);
    check('place info: answers JSON without a fatal', ($a['ok'] ?? false) === true);
} finally {
    $cleanup();
}

/* ---------------- g4c: navinfo.py (the OSM -> info.tsv step) ---------------- */
$py = trim((string) shell_exec('python -c "print(1)" 2>&1'));
if ($py === '1') {
    $gj = tempnam(sys_get_temp_dir(), 'm4i');
    $tv = $gj . '.tsv';
    file_put_contents($gj, implode("\n", [
        json_encode(['type' => 'Feature', 'geometry' => ['type' => 'Point', 'coordinates' => [85.3, 27.7]], 'properties' => ['@type' => 'node', '@id' => 11, 'name' => 'Cafe A', 'phone' => '+977 1-4412345; 9800000000', 'website' => 'cafe-a.com.np', 'opening_hours' => 'Mo-Su 07:00-20:00']]),
        json_encode(['type' => 'Feature', 'geometry' => ['type' => 'Polygon', 'coordinates' => [[[85, 27], [85.2, 27], [85.2, 27.2], [85, 27]]]], 'properties' => ['@type' => 'way', '@id' => 22, 'name' => 'Hotel B', 'contact:website' => 'https://b.example/']]),
        json_encode(['type' => 'Feature', 'geometry' => ['type' => 'Point', 'coordinates' => [85.1, 27.1]], 'properties' => ['@type' => 'node', '@id' => 33, 'name' => 'Nothing useful', 'phone' => '12', 'website' => 'not a site']]),
    ]) . "\n");
    shell_exec('python ' . escapeshellarg($root . '/deploy/navdata/navinfo.py') . ' ' . escapeshellarg($gj) . ' ' . escapeshellarg($tv) . ' 2>&1');
    $rows = array_map(static fn($l) => explode("\t", $l), array_values(array_filter(explode("\n", (string) @file_get_contents($tv)))));
    @unlink($gj); @unlink($tv);
    check('navinfo.py: 2 useful rows, the useless one dropped', count($rows) === 2, (string) count($rows));
    check('navinfo.py: osm_ref n11, first phone cleaned, bare site gets https://, hours kept',
        ($rows[0][0] ?? '') === 'n11' && ($rows[0][4] ?? '') === '+97714412345' && ($rows[0][5] ?? '') === 'https://cafe-a.com.np' && ($rows[0][6] ?? '') === 'Mo-Su 07:00-20:00', json_encode($rows[0] ?? null));
    check('navinfo.py: a building (way) gets a point and ref w22', ($rows[1][0] ?? '') === 'w22' && is_numeric($rows[1][2] ?? '') && ($rows[1][5] ?? '') === 'https://b.example/');
} else {
    check('python is available for the navinfo.py checks', false, $py);
}

/* ---------------- module in a sandbox (node) ---------------- */
$node = trim((string) shell_exec('node -v 2>&1'));
if (!preg_match('/^v\d+/', $node)) {
    check('node is available for the module checks', false, $node);
} else {
    $probe = <<<'JS'
const fs = require('fs'), vm = require('vm');
const code = fs.readFileSync(process.argv[2], 'utf8');
const out = {};
function run(bridge) {
  const hooks = {};
  const win = { SHGNAV_X: bridge ? Object.assign({ hook: (n, f) => { (hooks[n] = hooks[n] || []).push(f); } }, bridge) : undefined,
                matchMedia: () => ({ matches: false }) };
  const ctx = { window: win, document: { addEventListener() {}, querySelector() { return null; }, createElement() { return { getContext() { return null; } }; } },
                navigator: {}, localStorage: { getItem() { return null; }, setItem() {}, removeItem() {} },
                requestAnimationFrame: f => 0, setTimeout, Promise, Math, JSON, Object, Array, String, Number, isFinite, Uint8Array, Date };
  vm.createContext(ctx); vm.runInContext(code, ctx);
  return { win, hooks };
}
out.noBridge = run(null).win.SHGNavG4 === undefined;
const S = { lang: 'en', styleKey: 'light' };
// a straight test route Mehsana -> north, 120 km, every metre covered
const len = 120000, a0 = [72.38, 23.60], a1 = [72.38, 24.68];
const L = { len };
const at = (L, a) => { const t = Math.max(0, Math.min(1, a / len)); return { p: [a0[0] + t * (a1[0] - a0[0]), a0[1] + t * (a1[1] - a0[1])] }; };
const lon2x = (lon, z) => Math.floor((lon + 180) / 360 * Math.pow(2, z));
const lat2y = (lat, z) => { const r = lat * Math.PI / 180; return Math.floor((1 - Math.log(Math.tan(r) + 1 / Math.cos(r)) / Math.PI) / 2 * Math.pow(2, z)); };
let covAsked = 0;
const inCoverage = (z, x, y) => { covAsked++; return z >= 8; };
const r = run({ S, at, back() {}, navCfg: () => Promise.resolve({}), openPlace() {}, g4: { lon2x, lat2y, inCoverage, ownTileUrl: (z, x, y) => '/navdata/tiles/' + z + '/' + x + '/' + y + '.pbf' } });
const G = r.win.SHGNavG4;
out.loaded = !!G;
out.hooks = Object.keys(r.hooks).sort();
out.cat = ['restaurant', 'lodging', 'fuel', 'hospital', 'bank', 'place_of_worship', 'bus', 'shop', 'nothing'].map(c => G.catOf({ class: c }).k);
// g4c: our tiles put most kinds under class amenity / shop with the real kind in subclass
out.sub = [['amenity', 'restaurant'], ['amenity', 'bank'], ['amenity', 'atm'], ['amenity', 'pharmacy'], ['amenity', 'place_of_worship'], ['shop', 'bakery'], ['shop', 'travel_agency'], ['amenity', 'motorcycle_parking'], ['leisure', 'park']]
  .map(x => G.catOf({ class: x[0], subclass: x[1] }).k);
const T = (d, h, m) => new Date(2026, 11, d, h, m);   // 3 Dec 2026 = Thursday
const H = (s, t) => JSON.stringify(G.hoursNow(s, t));
out.hours = [H('24/7', T(3, 3, 0)), H('Mo-Su 09:00-21:00', T(3, 14, 0)), H('Mo-Su 09:00-21:00', T(3, 22, 0)), H('Mo-Su 09:00-21:00', T(3, 7, 0)),
  H('Mo-We 09:00-17:00; Th off', T(3, 12, 0)), H('18:00-02:00', T(4, 1, 0)), H('Mo-Su,PH 07:00-22:00', T(3, 8, 0)), H('sunrise-sunset', T(3, 8, 0)),
  H('Mo-Fr 10:00-13:00,15:00-19:00', T(3, 14, 0)), H('PH off; Mo-Su 10:00-20:00', T(3, 11, 0))];
out.catsNamed = G.cats.every(c => /^#[0-9A-F]{6}$/i.test(c.c) && c.e && c.ne && c.hi && c.en && c.cls.length);
const t = G.aheadTiles(L, 0, 60000);
out.ahead = t.length;
out.aheadZ = [...new Set(t.map(x => x[0]))].sort();
const t2 = G.aheadTiles(L, 0, 60000);
out.same = JSON.stringify(t) === JSON.stringify(t2);
out.noDup = new Set(t.map(x => x.join('/'))).size === t.length;
// outside our coverage nothing is asked
const r2 = run({ S, at, back() {}, navCfg: () => Promise.resolve({}), openPlace() {}, g4: { lon2x, lat2y, inCoverage: () => false, ownTileUrl: () => '' } });
out.outside = r2.win.SHGNavG4.aheadTiles(L, 0, 60000).length;
// g4b offline find: answered from the tiles the map holds, nearest first, never past 60 km
const me = [72.38, 23.60], pt = (dx, dy) => ({ type: 'Point', coordinates: [me[0] + dx, me[1] + dy] });
S.map = { querySourceFeatures(src, o) {
  if (src !== 'openmaptiles') return [];
  if (o.sourceLayer === 'poi') return [
    { properties: { class: 'restaurant', name: 'Far Dhaba' }, geometry: pt(0, 0.02) },
    { properties: { class: 'fast_food', 'name:latin': 'Near Cafe', 'name:nonlatin': 'नजिक' }, geometry: pt(0.004, 0) },
    { properties: { class: 'restaurant', name: 'Near Cafe', 'name:latin': 'Near Cafe' }, geometry: pt(0.004, 0) },  // the same pin twice (tile edge)
    { properties: { class: 'restaurant', name: 'Too Far Food' }, geometry: pt(0, 0.9) },
    { properties: { class: 'lodging', name: 'Hotel Testpur' }, geometry: pt(0.01, 0) },
    { properties: { class: 'fuel', name: 'Fuel One' }, geometry: { type: 'LineString', coordinates: [] } }];
  if (o.sourceLayer === 'place') return [{ properties: { class: 'town', name: 'Testpur' }, geometry: pt(0.05, 0.05) }];
  return [];
} };
const food = G.findLocal('restaurant', me);
out.food = food.map(x => x.name);
out.foodE = food.every(x => x.e === '🍽️');
out.dhaba = G.findLocal('dhaba', me).length;
out.named = G.findLocal('testpur', me).map(x => x.kind).sort();
out.none = G.findLocal('zzzz', me).length + G.findLocal('a', me).length;
out.word = /Offline/.test(G.offlineWord());
console.log(JSON.stringify(out));
JS;
    $tmp = tempnam(sys_get_temp_dir(), 'm4t') . '.js';
    file_put_contents($tmp, $probe);
    $raw = trim((string) shell_exec('node ' . escapeshellarg($tmp) . ' ' . escapeshellarg($root . '/assets/nav/nav-g4.js') . ' 2>&1'));
    @unlink($tmp);
    $o = json_decode($raw, true);
    check('module runs in a sandbox', is_array($o), substr($raw, 0, 300));
    $o = is_array($o) ? $o : [];
    check('without the page bridge it does nothing (older page)', ($o['noBridge'] ?? false) === true);
    check('with the bridge it starts and exposes SHGNavG4', ($o['loaded'] ?? false) === true);
    check('hooks: arrive, mapReady, navFix, navStart, navStop, styleLoad',
        ($o['hooks'] ?? []) === ['arrive', 'mapReady', 'navFix', 'navStart', 'navStop', 'placeCard', 'styleLoad'], json_encode($o['hooks'] ?? null));
    check('class -> kind: food, stay, fuel, health, money, pray, bus, shop, other',
        ($o['cat'] ?? []) === ['food', 'stay', 'fuel', 'health', 'money', 'pray', 'bus', 'shop', 'other'], json_encode($o['cat'] ?? null));
    check('class amenity / shop: the subclass decides (restaurant food, bank money, atm money, pharmacy health, temple pray, bakery food, travel agency shop, other, park)',
        ($o['sub'] ?? []) === ['food', 'money', 'money', 'health', 'pray', 'food', 'shop', 'other', 'park'], json_encode($o['sub'] ?? null));
    check('opening hours read like Google: 24 h, open + closes, closed + opens, day off, after midnight, PH ignored, unknown -> null',
        ($o['hours'] ?? []) === ['{"open":true,"allDay":true}', '{"open":true,"until":"21:00"}', '{"open":false,"opens":""}', '{"open":false,"opens":"09:00"}',
                                '{"open":false,"opens":""}', '{"open":true,"until":"02:00"}', '{"open":true,"until":"22:00"}', 'null',
                                '{"open":false,"opens":"15:00"}', '{"open":true,"until":"20:00"}'], json_encode($o['hours'] ?? null));
    check('every kind has a colour, an emoji and all three languages', ($o['catsNamed'] ?? false) === true);
    check('map ahead: zoom 12-14 only', ($o['aheadZ'] ?? []) === [12, 13, 14], json_encode($o['aheadZ'] ?? null));
    check('map ahead: small (40-160 tiles for 60 km)', ($o['ahead'] ?? 0) >= 40 && ($o['ahead'] ?? 0) <= 160, (string) ($o['ahead'] ?? 0));
    check('map ahead: no tile twice, same answer twice', ($o['noDup'] ?? false) === true && ($o['same'] ?? false) === true);
    check('map ahead: nothing outside our coverage', ($o['outside'] ?? -1) === 0, (string) ($o['outside'] ?? ''));
    check('offline find: Food = food pins on the phone, nearest first, one row per place, not past 60 km',
        ($o['food'] ?? []) === ['Near Cafe', 'Far Dhaba'], json_encode($o['food'] ?? null));
    check('offline find: rows carry the kind emoji', ($o['foodE'] ?? false) === true);
    check('offline find: the Dhaba chip works too', ($o['dhaba'] ?? 0) === 2, (string) ($o['dhaba'] ?? ''));
    check('offline find: a typed name finds the hotel AND the town', ($o['named'] ?? []) === ['place', 'poi'], json_encode($o['named'] ?? null));
    check('offline find: nothing for no match or 1 letter', ($o['none'] ?? -1) === 0);
    check('offline find: says it is offline', ($o['word'] ?? false) === true);
}

/* ---------------- module source ---------------- */
$g4 = $src('assets/nav/nav-g4.js');
check('pins replace the grey style icons (poi_r1 / poi_r7 / poi_r20 / poi_transit hidden)', strpos($g4, "['poi_r1', 'poi_r7', 'poi_r20', 'poi_transit']") !== false && strpos($g4, "'visibility', 'none'") !== false);
check('pins come from our own tiles (source openmaptiles, layer poi) - no outside place server', strpos($g4, "source: 'openmaptiles', 'source-layer': 'poi'") !== false && !preg_match('#https?://#', preg_replace('#/\*.*?\*/#s', '', $g4)));
check('the notification is silent + sticky, tag shg-nav, data nav:1, a Stop action', strpos($g4, "tag: 'shg-nav'") !== false && strpos($g4, 'silent: !final') !== false && strpos($g4, "nav: 1") !== false && strpos($g4, "action: 'navstop'") !== false);
check('the phone is asked once, and only inside the Start tap (navStart)', substr_count($g4, 'Notification.requestPermission') === 1 && strpos($g4, "LS.set('shg:g4:nask'") !== false);
check('no notification for a preview or the simulator', strpos($g4, 'return N && !N.preview && !N.sim && S.nav === N') !== false);
check('map ahead never with Data Saver, 2G or offline', strpos($g4, 'c.saveData') !== false && strpos($g4, '/2g/') !== false && strpos($g4, 'navigator.onLine === false') !== false);
check('position never leaves the phone (no fetch with coordinates)', !preg_match('/fetch\([^)]*(lat|lng|me\.)/', $g4));
check('place details ask with the PLACE\'s spot only (p.lat / p.lng), never S.me, and skip our own stops',
    strpos($g4, "'/api/nav-place-info.php?lat=' + (+p.lat)") !== false && !preg_match('/nav-place-info[^;]*S\.me/', $g4) && strpos($g4, 'p.ours || !p.name') !== false);
check('a website link opens in a new tab without handing over the page (noopener noreferrer)', strpos($g4, 'target="_blank" rel="noopener noreferrer"') !== false);

/* ---------------- page ---------------- */
$nav = $src('navigate.html');
check('search, wide search and Nearby fall back to the phone map only when our server did not answer',
    substr_count($nav, 'if (j.down && offlineFind(') === 2 && strpos($nav, 'G.findLocal(c.q, r)') !== false && strpos($nav, "toast('Could not search nearby')") !== false);
check('stops: same name within ~600 m = one pin', strpos($src('api/nav-offices.php'), '<= 600') !== false);
check('navigate.html loads nav-g4.js (deferred, stamped)', (bool) preg_match('#<script src="/assets/nav/nav-g4\.js\?v=\d{8}[a-z]?" defer></script>#', $nav));
check('the bridge hands over back, navCfg and g4 {lon2x, lat2y, inCoverage, ownTileUrl}',
    strpos($nav, 'back: back, navCfg: navCfg,') !== false && strpos($nav, 'g4: { lon2x: lon2x, lat2y: lat2y, inCoverage: inCoverage, ownTileUrl: ownTileUrl }') !== false);

/* ---------------- service worker ---------------- */
$sw = $src('sw.js');
check('sw: NAVPAGE_CACHE declared, not tied to VERSION', strpos($sw, "var NAVPAGE_CACHE = 'shg-navpage-v1';") !== false);
check('sw: the navigator page survives activate', strpos($sw, 'if (k === NAVPAGE_CACHE) return null;') !== false);
check('sw: /navigate.html network-first, kept under one key, slow -> kept copy',
    strpos($sw, "url.pathname === '/navigate.html'") !== false && strpos($sw, "cache.put('/navigate.html'") !== false && strpos($sw, 'NAVPAGE_WAIT_MS') !== false);
check('sw: only a 200 HTML page is kept (never an error page)', strpos($sw, "res.status === 200 && res.type === 'basic' && html") !== false);
check('sw: the navigator branch comes before the general document branch',
    strpos($sw, "url.pathname === '/navigate.html'") < strpos($sw, '// Same-origin document / SPA navigation'));
check('sw: nav:1 tap focuses the navigator window, Stop posts shg-nav-stop',
    strpos($sw, 'if (nd.nav === 1)') !== false && strpos($sw, "type: 'shg-nav-stop'") !== false && strpos($sw, "openWindow('/navigate.html')") !== false);
preg_match("/^var VERSION = 'shg-v(\d+)';/m", $sw, $vm);
check('sw: VERSION moved past v349', (int) ($vm[1] ?? 0) >= 350, $vm[1] ?? '');
check('sw: parses', trim((string) shell_exec('node -e ' . escapeshellarg("new (require('vm').Script)(require('fs').readFileSync(process.argv[1],'utf8'))") . ' ' . escapeshellarg($root . '/sw.js') . ' 2>&1')) === '');

echo "\n  map4-g4: $PASS passed, $FAIL failed\n";
exit($FAIL ? 1 : 0);
