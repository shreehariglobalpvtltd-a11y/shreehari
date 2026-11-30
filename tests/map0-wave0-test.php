<?php
/**
 * =====================================================================
 *  map0-wave0-test.php - Map Wave 0, part 1 (server side), 30 Nov 2026.
 *  MAP-100 #93 licences, #98 public clean-up, #99 location privacy.
 *
 *    1. licence grep: no third-party geo service host in deployable code
 *       (front-end files still waiting for part 2 are listed, never new ones)
 *    2. our own engine: NavEngine base / rollback engine, RouteGeo and
 *       LocationMaps through it; the nav endpoints carry no other host
 *    3. the real endpoints over HTTP (php -S) against a fake engine:
 *       nav-route / nav-limits / nav-elevation ask OUR base only, the
 *       rollback engine only when nav_fallback_url is set; weather day mode;
 *       track.php "paused" with the kill switch
 *    4. kill switches: map_public_feed_on, map_track_links_on
 *    5. no placeholder bus (XXXX-…) on the public feed (rollback switch)
 *    6. retention: driver_events / gps_trackers places, booked_geo_keep_days
 *    7. GPS forward key: rotation with a grace for the old key
 *    8. duty window: driver_duty_max_h
 *    9. the old satellite pictures are not linked (locmap_pictures_on)
 *
 *  Every setting and row it touches is put back (shari_test is shared).
 *
 *    php -c .claude/php-dev.ini -d extension=sodium tests/map0-wave0-test.php
 * =====================================================================
 */
declare(strict_types=1);
if (PHP_SAPI !== 'cli') { http_response_code(403); exit('CLI only.'); }

$ROOT = dirname(__DIR__);
require_once $ROOT . '/includes/bootstrap.php';
if (DB_NAME !== 'shari_test') { exit("refuse: DB_NAME is not shari_test\n"); }
require_once INCLUDE_PATH . '/navengine.php';
require_once INCLUDE_PATH . '/routegeo.php';
require_once INCLUDE_PATH . '/locationmaps.php';
require_once INCLUDE_PATH . '/navlive.php';
require_once INCLUDE_PATH . '/ticket.php';
require_once INCLUDE_PATH . '/booking.php';
require_once INCLUDE_PATH . '/whereis.php';
require_once INCLUDE_PATH . '/gpstrackers.php';
require_once INCLUDE_PATH . '/gpsretention.php';
require_once INCLUDE_PATH . '/livetrips.php';
require_once INCLUDE_PATH . '/fleet.php';
require_once INCLUDE_PATH . '/gpsfleet.php';

$PASS = 0; $FAIL = 0;
function check(string $l, bool $ok, string $extra = ''): void {
    global $PASS, $FAIL;
    if ($ok) { $PASS++; echo "  \033[32mPASS\033[0m  $l" . ($extra !== '' ? " — $extra" : '') . "\n"; }
    else     { $FAIL++; echo "  \033[31mFAIL\033[0m  $l" . ($extra !== '' ? " — $extra" : '') . "\n"; }
}
function info(string $l): void { echo "  \033[33mNOTE\033[0m  $l\n"; }

/* ---- settings are put back exactly as they were ---- */
$SAVED = [];
function keepSetting(string $k): void {
    global $SAVED;
    if (!array_key_exists($k, $SAVED)) {
        $SAVED[$k] = Database::fetch('SELECT skey, svalue, stype, sgroup, is_public FROM settings WHERE skey = :k', ['k' => $k]);
    }
}
function setS(string $k, mixed $v, string $type = 'string'): void {
    keepSetting($k);
    Settings::set($k, $v, $type, 'test');
    Settings::flush();
}
function dropS(string $k): void {
    keepSetting($k);
    Database::run('DELETE FROM settings WHERE skey = :k', ['k' => $k]);
    Settings::flush();
}
function restoreSettings(): void {
    global $SAVED;
    foreach ($SAVED as $k => $row) {
        Database::run('DELETE FROM settings WHERE skey = :k', ['k' => $k]);
        if (is_array($row)) {
            Database::insert('settings', $row);
        }
    }
    $SAVED = [];
    Settings::flush();
}
function clearRate(): void {
    try { Database::run('DELETE FROM rate_limits'); } catch (Throwable $e) {}
}
function busCacheGone(): void {
    @unlink(sys_get_temp_dir() . '/shg-navlive-bus-v3.json');
}

echo "\n=== Map Wave 0, part 1 (server side) ===\n";

/* =====================================================================
 *  1. Licence grep over deployable code
 * ===================================================================== */
echo "\n-- 1. licence grep --\n";
const BANNED = [
    'valhalla1.openstreetmap.de'           => '/valhalla1\.openstreetmap\.de/i',
    'nominatim.openstreetmap.org'          => '/nominatim\.openstreetmap\.org/i',
    'photon.komoot.io'                     => '/photon\.komoot\.io/i',
    'tile.openstreetmap.org'               => '/\btile\.openstreetmap\.org/i',
    'basemaps.cartocdn.com'                => '/cartocdn\.com/i',
    'server.arcgisonline.com'              => '/arcgisonline\.com/i',
    'router.project-osrm.org'              => '/router\.project-osrm\.org/i',
    'routing.openstreetmap.de'             => '/routing\.openstreetmap\.de/i',
    'api.open-meteo.com'                   => '/open-meteo\.com/i',
    'api.openweathermap.org'               => '/openweathermap\.org/i',
    'maps.googleapis.com/maps/api/js'      => '/maps\.googleapis\.com\/maps\/api\/js/i',
    'overpass-api.de'                      => '/overpass-api\.de/i',
    'tile.opentopomap.org'                 => '/opentopomap\.org/i',
    's3.amazonaws.com/elevation-tiles-prod' => '/elevation-tiles-prod/i',
];
/* Front-end call sites that Map Wave 0 part 2 removes. ONLY these files and
   ONLY these hosts may still appear; part 2 deletes each entry as it clears it
   (an entry whose file is already clean fails, so the list cannot rot).
   s3 elevation tiles in navigate.html: the opt-in 3D terrain - part 2 decides. */
const PENDING_PART2 = [
    'navigate.html'           => ['basemaps.cartocdn.com', 'server.arcgisonline.com', 'router.project-osrm.org', 'routing.openstreetmap.de',
                                  'nominatim.openstreetmap.org', 's3.amazonaws.com/elevation-tiles-prod'],
    'app.template.html'       => ['nominatim.openstreetmap.org'],
    'assets/js/02-config.js'  => ['valhalla1.openstreetmap.de', 'nominatim.openstreetmap.org', 'photon.komoot.io', 'maps.googleapis.com/maps/api/js'],
    'assets/js/03-accounts.js' => ['nominatim.openstreetmap.org'],
    'assets/js/10-track.js'   => ['api.open-meteo.com'],
    'assets/js/16-lazy.js'    => ['api.openweathermap.org'],
    'assets/js/track-map.js'  => ['tile.openstreetmap.org'],
    'admin/map.php'           => ['tile.openstreetmap.org'],
    'admin/routes.php'        => ['tile.openstreetmap.org'],
];
$skipDirs = ['tests', 'docs', '.github', '_archive', '.claude', 'node_modules', '.git', 'deploy/navdata', 'assets/vendor', 'uploads', 'logs'];
$exts = ['php', 'phtml', 'js', 'mjs', 'html', 'htm', 'json', 'css', 'webmanifest', 'xml', 'txt'];
$hits = [];      // rel => [host => [line, ...]]
$scanned = 0;
$it = new RecursiveIteratorIterator(new RecursiveCallbackFilterIterator(
    new RecursiveDirectoryIterator($ROOT, FilesystemIterator::SKIP_DOTS),
    static function (SplFileInfo $f) use ($ROOT, $skipDirs): bool {
        $rel = str_replace('\\', '/', substr($f->getPathname(), strlen($ROOT) + 1));
        if ($f->isDir()) {
            return !in_array($rel, $skipDirs, true);
        }
        return true;
    }
));
foreach ($it as $f) {
    if (!$f->isFile() || !in_array(strtolower($f->getExtension()), $exts, true) || $f->getSize() > 8 * 1024 * 1024) {
        continue;
    }
    $rel = str_replace('\\', '/', substr($f->getPathname(), strlen($ROOT) + 1));
    $txt = (string) file_get_contents($f->getPathname());
    $scanned++;
    foreach (BANNED as $host => $re) {
        if (preg_match($re, $txt) !== 1) {
            continue;
        }
        foreach (preg_split('/\R/', $txt) as $n => $line) {
            if (preg_match($re, $line) === 1) {
                $hits[$rel][$host][] = $n + 1;
            }
        }
    }
}
check('deployable files scanned', $scanned > 300, (string) $scanned);
$bad = [];
foreach ($hits as $rel => $hosts) {
    foreach ($hosts as $host => $lines) {
        if (!in_array($host, PENDING_PART2[$rel] ?? [], true)) {
            $bad[] = $rel . ':' . implode(',', array_slice($lines, 0, 5)) . ' ' . $host;
        }
    }
}
check('no third-party geo host outside the part-2 list', $bad === [], implode(' | ', $bad));
foreach (PENDING_PART2 as $rel => $allowed) {
    $left = array_keys($hits[$rel] ?? []);
    if ($left === []) {
        check("PENDING_PART2 entry still needed: $rel", false, 'the file is clean now - remove its entry');
    } else {
        info("part 2 pending: $rel -> " . implode(', ', $left));
    }
}
$serverSide = ['api/nav-route.php', 'api/nav-limits.php', 'api/nav-elevation.php', 'api/nav-attrs.php', 'api/nav-weather.php', 'api/nav-search.php',
               'includes/routegeo.php', 'includes/locationmaps.php', 'includes/navengine.php', 'includes/boarding.php', 'includes/security.php',
               'cron/health-heartbeat.php', 'sw.js', 'navigate-beta.html', 'tools/content-research.json'];
$dirty = array_values(array_filter($serverSide, static fn (string $r): bool => isset($hits[$r])));
check('server side, CSP, service worker, beta page, research file: clean', $dirty === [], implode(', ', $dirty));

/* =====================================================================
 *  2. Our own engine
 * ===================================================================== */
echo "\n-- 2. our own engine (NavEngine) --\n";
try {
    foreach (['nav_valhalla_url', 'nav_engine_url', 'nav_fallback_url', 'nav_fallback_public'] as $k) { keepSetting($k); }
    dropS('nav_valhalla_url'); dropS('nav_engine_url'); dropS('nav_fallback_url'); dropS('nav_fallback_public');
    check('no row: our engine is http://127.0.0.1:8003', NavEngine::base() === 'http://127.0.0.1:8003', NavEngine::base());
    setS('nav_engine_url', 'http://127.0.0.1:8003/');
    check('the older row nav_engine_url (live has it) still counts', NavEngine::base() === 'http://127.0.0.1:8003');
    setS('nav_valhalla_url', 'http://10.1.2.3:9002');
    check('nav_valhalla_url wins over nav_engine_url', NavEngine::base() === 'http://10.1.2.3:9002');
    setS('nav_valhalla_url', 'javascript:alert(1)');
    check('a value that is not a http(s) base is ignored', NavEngine::base() === 'http://127.0.0.1:8003');
    dropS('nav_valhalla_url');
    check('no rollback engine by default (even with nav_fallback_public on)', NavEngine::fallbackBase() === '');

    $calls = [];
    $answer = [200, '{"ok":1}'];
    NavEngine::$transport = static function (string $m, string $url, ?string $body, int $t) use (&$calls, &$answer): array {
        $calls[] = $m . ' ' . $url;
        return str_contains($url, '/fb/') ? [200, '{"fb":1}'] : $answer;
    };
    [$h, $r, $eng] = NavEngine::request('/route', '{}', 8);
    check('a call goes to our base', $calls === ['POST http://127.0.0.1:8003/route'] && $h === 200 && $eng === 'own', implode(' ', $calls));
    $calls = []; $answer = [503, ''];
    [$h, , $eng] = NavEngine::request('/route', '{}', 8);
    check('our engine down and no rollback engine: one call only, its own error', count($calls) === 1 && $h === 503 && $eng === 'own', implode(' ', $calls));
    setS('nav_fallback_url', 'http://127.0.0.1:8003/fb');
    $calls = [];
    [$h, $r, $eng] = NavEngine::request('/route', '{}', 8);
    check('rollback: nav_fallback_url set -> asked after ours failed', count($calls) === 2 && str_contains($calls[1], '/fb/route') && $eng === 'fallback' && $h === 200, implode(' ', $calls));
    $calls = []; $answer = [400, '{"error_code":172}'];
    [$h, , $eng] = NavEngine::request('/trace_attributes', '{}', 8);
    check('a 400 from our engine is an answer (no second engine)', count($calls) === 1 && $h === 400 && $eng === 'own');
    setS('nav_fallback_public', false, 'bool');
    $calls = []; $answer = [0, ''];
    NavEngine::request('/route', '{}', 8);
    check('nav_fallback_public = 0 switches the rollback engine off too', count($calls) === 1);
    dropS('nav_fallback_url'); dropS('nav_fallback_public');
    check('outsideMap(): 171 / NoRoute / no answer', NavEngine::outsideMap(400, '{"error_code":171}') && NavEngine::outsideMap(400, '{"code":"NoRoute"}')
        && NavEngine::outsideMap(0, '') && !NavEngine::outsideMap(400, '{"error_code":154}'));

    // RouteGeo (road lines) and LocationMaps (the Nepali guide) through it
    $calls = [];
    $answer = [200, (string) json_encode(['trip' => ['legs' => [['shape' => RouteGeo::encode([[21.17, 72.83], [21.2, 72.9]])]], 'summary' => ['length' => 9.5]]])];
    $rg = RouteGeo::valhalla([['lat' => 21.17, 'lng' => 72.83], ['lat' => 21.2, 'lng' => 72.9]]);
    check('RouteGeo::valhalla asks our engine (source valhalla:own)', $rg['ok'] && $rg['source'] === 'valhalla:own' && $calls === ['POST http://127.0.0.1:8003/route'], json_encode([$rg['source'], $calls]));
    $calls = [];
    $answer = [200, (string) json_encode(['trip' => ['legs' => [['shape' => RouteGeo::encode([[28.07, 81.63], [28.03, 81.6], [28.0, 81.59]]),
        'maneuvers' => [['type' => 2, 'length' => 4.0, 'street_names' => ['Bus Park Road'], 'begin_shape_index' => 0], ['type' => 5, 'length' => 0, 'begin_shape_index' => 2]]]],
        'summary' => ['length' => 8.1, 'time' => 900]]])];
    LocationMaps::$router = null;
    $road = LocationMaps::road(['lat' => 28.07, 'lng' => 81.63], ['lat' => 28.0, 'lng' => 81.59], ['ne' => 'क', 'en' => 'A'], ['ne' => 'ख', 'en' => 'B']);
    check('LocationMaps::road asks our engine; text only (km, min, guide)', $calls === ['POST http://127.0.0.1:8003/route'] && $road['km'] === 8.1
        && $road['min'] === 15 && $road['guide'] !== [] && !isset($road['route']) && !isset($road['approach']), json_encode(array_keys($road)));
} catch (Throwable $e) {
    check('engine section: ' . $e->getMessage() . ' @ ' . basename($e->getFile()) . ':' . $e->getLine(), false);
} finally {
    NavEngine::$transport = null;
    restoreSettings();
}
foreach (['api/nav-route.php', 'api/nav-limits.php', 'api/nav-elevation.php', 'api/nav-attrs.php', 'includes/routegeo.php', 'includes/locationmaps.php', 'includes/boarding.php', 'cron/health-heartbeat.php'] as $rel) {
    $src = (string) file_get_contents($ROOT . '/' . $rel);
    check("$rel: through NavEngine, no hard-coded engine", str_contains($src, 'NavEngine::') && !str_contains($src, "getString('nav_engine_url', 'http")
        && !str_contains($src, '127.0.0.1:8002') && preg_match('#curl_init\(\s*[\'"]https?://#', $src) !== 1);
}
$wx = (string) file_get_contents($ROOT . '/api/nav-weather.php');
check('weather: MET Norway, server side, identifying User-Agent (no e-mail)', str_contains($wx, 'api.met.no/weatherapi/locationforecast/2.0')
    && str_contains($wx, 'NavEngine::USER_AGENT') && NavEngine::USER_AGENT === 'SHariGlobal/1.0 https://www.shreehariglobal.in'
    && !str_contains(NavEngine::USER_AGENT, '@') && !str_contains($wx, 'SHARI-NAV/1.0'));

/* =====================================================================
 *  3. The real endpoints over HTTP (php -S) against a fake engine
 * ===================================================================== */
echo "\n-- 3. endpoints over HTTP (php -S + fake engine) --\n";
$tmp = sys_get_temp_dir() . '/shg-map0-' . getmypid();
@mkdir($tmp, 0775, true);
$procs = [];
$startServer = static function (array $args, string $log) use (&$procs): ?int {
    for ($try = 0; $try < 5; $try++) {
        $port = random_int(18600, 18999);
        $cmd = array_merge([PHP_BINARY], $args[0], ['-S', '127.0.0.1:' . $port], $args[1]);
        $p = proc_open($cmd, [0 => ['pipe', 'r'], 1 => ['file', $log, 'a'], 2 => ['file', $log, 'a']], $pipes, null, null, ['bypass_shell' => true]);
        if (!is_resource($p)) {
            continue;
        }
        for ($i = 0; $i < 50; $i++) {
            $s = @fsockopen('127.0.0.1', $port, $en, $es, 0.2);
            if ($s !== false) {
                fclose($s);
                $procs[] = $p;
                return $port;
            }
            usleep(100000);
        }
        proc_terminate($p);
    }
    return null;
};
$http = static function (string $method, string $url, ?string $body = null): array {
    $ch = curl_init($url);
    $hdr = [];
    curl_setopt_array($ch, [CURLOPT_RETURNTRANSFER => true, CURLOPT_TIMEOUT => 40, CURLOPT_HEADERFUNCTION => static function ($c, string $line) use (&$hdr): int {
        $p = strpos($line, ':');
        if ($p !== false) { $hdr[strtolower(trim(substr($line, 0, $p)))] = trim(substr($line, $p + 1)); }
        return strlen($line);
    }]);
    if ($method === 'POST') {
        curl_setopt_array($ch, [CURLOPT_POST => true, CURLOPT_POSTFIELDS => (string) $body, CURLOPT_HTTPHEADER => ['Content-Type: application/json']]);
    }
    $res = curl_exec($ch);
    $code = (int) curl_getinfo($ch, CURLINFO_RESPONSE_CODE);
    curl_close($ch);
    return [$code, is_string($res) ? $res : '', $hdr];
};
file_put_contents($tmp . '/fake.php', <<<'PHP'
<?php
$uri = (string) $_SERVER['REQUEST_URI'];
file_put_contents(__DIR__ . '/calls.log', $_SERVER['REQUEST_METHOD'] . ' ' . $uri . "\n", FILE_APPEND);
header('Content-Type: application/json');
$fb = str_starts_with($uri, '/fb/');
if (is_file(__DIR__ . '/fail.flag') && !$fb) { http_response_code(503); echo '{"error":"down"}'; return true; }
$path = (string) preg_replace('#^/fb#', '', (string) parse_url($uri, PHP_URL_PATH));
switch ($path) {
    case '/route': echo json_encode(['code' => 'Ok', 'routes' => [['distance' => 1000]], 'engine' => $fb ? 'fb' : 'fake']); break;
    case '/trace_attributes': echo json_encode(['edges' => [['length' => 1.2, 'speed_limit' => 80], ['length' => 0.8, 'speed_limit' => 80], ['length' => 0.5]]]); break;
    case '/height': echo json_encode(['height' => [10, 25]]); break;
    default: http_response_code(404); echo '{}';
}
return true;
PHP);
$iniArgs = [];
$ini = php_ini_loaded_file();
if (is_string($ini) && $ini !== '') {
    $iniArgs = ['-c', $ini];
    if (extension_loaded('sodium') && preg_match('/^\s*extension\s*=\s*"?(php_)?sodium/mi', (string) file_get_contents($ini)) !== 1) {
        $iniArgs = array_merge($iniArgs, ['-d', 'extension=sodium']);
    }
}
$pE = $startServer([['-n'], [$tmp . '/fake.php']], $tmp . '/fake.log');
$pA = $startServer([$iniArgs, ['-t', $ROOT]], $tmp . '/app.log');
$booking = Database::fetch("SELECT * FROM bookings WHERE pnr IS NOT NULL AND pnr <> '' ORDER BY id DESC LIMIT 1");
if ($pE === null || $pA === null) {
    check('php -S servers started (fake engine + app)', false, 'could not start php -S');
} else {
    try {
        clearRate();
        setS('nav_valhalla_url', 'http://127.0.0.1:' . $pE);
        dropS('nav_fallback_url');
        $A = 'http://127.0.0.1:' . $pA;
        $calls = static fn (): array => array_values(array_filter(explode("\n", (string) @file_get_contents($tmp . '/calls.log'))));

        $q = (string) json_encode(['locations' => [['lat' => 21.17, 'lon' => 72.83], ['lat' => 21.25, 'lon' => 72.9]], 'costing' => 'bus']);
        [$c, $b, $h] = $http('GET', $A . '/api/nav-route.php?json=' . rawurlencode($q));
        check('nav-route: answered by OUR engine (X-SHG-Nav: own)', $c === 200 && ($h['x-shg-nav'] ?? '') === 'own' && str_contains($b, '"engine":"fake"'), $c . ' ' . substr($b, 0, 120));
        check('...the call reached our base with /route', ($calls()[0] ?? '') !== '' && str_starts_with($calls()[0], 'GET /route?json='), $calls()[0] ?? '');
        [$c, $b, $h] = $http('POST', $A . '/api/nav-limits.php', (string) json_encode(['shape' => [[21.17, 72.83], [21.171, 72.831], [21.172, 72.832]], 'costing' => 'bus']));
        $j = json_decode($b, true);
        check('nav-limits: our engine, limits merged', $c === 200 && ($h['x-shg-nav'] ?? '') === 'own' && ($j['limits'] ?? null) === [[0, 2, 80]], $b);
        [$c, $b, $h] = $http('POST', $A . '/api/nav-elevation.php', (string) json_encode(['shape' => [[21.17, 72.83], [21.2, 72.9]]]));
        check('nav-elevation: our engine', $c === 200 && ($h['x-shg-nav'] ?? '') === 'own' && str_contains($b, '"h":[10,25]'), $b);
        check('the fake engine saw exactly route, trace_attributes, height', count($calls()) === 3
            && str_starts_with($calls()[1], 'POST /trace_attributes') && str_starts_with($calls()[2], 'POST /height'), implode(' | ', $calls()));

        touch($tmp . '/fail.flag');
        @unlink($tmp . '/calls.log');
        clearRate();
        [$c, $b, $h] = $http('GET', $A . '/api/nav-route.php?json=' . rawurlencode($q));
        check('our engine down: its own 503, no other engine asked', $c === 503 && ($h['x-shg-nav'] ?? '') === 'own' && count($calls()) === 1, $c . ' ' . implode(' | ', $calls()));
        [$c, $b, $h] = $http('POST', $A . '/api/nav-limits.php', (string) json_encode(['shape' => [[21.17, 72.83], [21.171, 72.831]], 'costing' => 'bus']));
        check('nav-limits with our engine down: 502, no other engine', $c === 502 && count($calls()) === 2, (string) $c);
        setS('nav_fallback_url', 'http://127.0.0.1:' . $pE . '/fb');
        [$c, $b, $h] = $http('GET', $A . '/api/nav-route.php?json=' . rawurlencode($q));
        check('rollback: with nav_fallback_url set, that engine answers (X-SHG-Nav: fallback)', $c === 200 && ($h['x-shg-nav'] ?? '') === 'fallback' && str_contains($b, '"engine":"fb"'), $c . ' ' . ($h['x-shg-nav'] ?? ''));
        dropS('nav_fallback_url');
        @unlink($tmp . '/fail.flag');

        // weather, day mode: from the server's cache (no network in a test)
        $wxDir = sys_get_temp_dir() . '/shg-navwx';
        @mkdir($wxDir, 0775, true);
        $wxFile = $wxDir . '/21.17_72.83_d.json';
        $wxKeep = is_file($wxFile) ? file_get_contents($wxFile) : null;
        file_put_contents($wxFile, (string) json_encode(['2030-01-02' => ['min' => 17, 'max' => 29, 'sym' => 'partlycloudy_day']]));
        [$c, $b] = $http('GET', $A . '/api/nav-weather.php?lat=21.17&lng=72.83&day=2030-01-02');
        $j = json_decode($b, true);
        check('nav-weather ?day=: low / high / sky label + MET credit', $c === 200 && ($j['day']['min'] ?? null) === 17 && ($j['day']['max'] ?? null) === 29
            && ($j['day']['label'] ?? '') === '⛅ Partly cloudy' && ($j['credit'] ?? '') === 'Weather: MET Norway', $b);
        [$c] = $http('GET', $A . '/api/nav-weather.php?lat=21.17&lng=72.83&day=2030-01-09');
        check('...a day MET does not forecast: 404 (the box hides)', $c === 404);
        [$c] = $http('GET', $A . '/api/nav-weather.php?lat=21.17&lng=72.83&day=tomorrow');
        check('...a bad date: 400', $c === 400);
        $wxKeep === null ? @unlink($wxFile) : file_put_contents($wxFile, (string) $wxKeep);

        // reverse lookups carry a position: never in a shared cache
        [$c, , $h] = $http('GET', $A . '/api/nav-search.php?city=21.17,72.83');
        check('nav-search ?city= answers with Cache-Control private', $c === 200 && str_starts_with((string) ($h['cache-control'] ?? ''), 'private'), (string) ($h['cache-control'] ?? ''));

        // track.php with the kill switch
        if ($booking !== null) {
            setS('track_link_days', 0, 'int');
            $pnr = (string) $booking['pnr'];
            $k = Ticket::trackToken($pnr);
            clearRate();
            [$c1, $b1] = $http('GET', $A . '/track.php?lang=en&pnr=' . rawurlencode($pnr) . '&k=' . rawurlencode($k));
            setS('map_track_links_on', false, 'bool');
            [$c2, $b2] = $http('GET', $A . '/track.php?lang=en&pnr=' . rawurlencode($pnr) . '&k=' . rawurlencode($k));
            [$c3, $b3] = $http('GET', $A . '/track.php?lang=en&pnr=' . rawurlencode($pnr) . '&k=wrongkey123');
            [$c4] = $http('GET', $A . '/api/whereis.php?pnr=' . rawurlencode($pnr) . '&k=' . rawurlencode($k));
            check('track.php with the keyed link: opens while map_track_links_on is on', $c1 === 200, (string) $c1);
            check('kill switch off: the real key says "tracking is paused" (503)', $c2 === 503 && str_contains($b2, 'Live tracking is paused'), (string) $c2);
            check('...a wrong key still gets the usual "not valid" (404)', $c3 === 404 && str_contains($b3, 'This link is not valid') && !str_contains($b3, 'paused right now'), (string) $c3);
            check('...api/whereis.php refuses the key too', $c4 === 404, (string) $c4);
        } else {
            info('no booking in shari_test: track.php checks skipped');
        }
    } catch (Throwable $e) {
        check('http section: ' . $e->getMessage() . ' @ ' . basename($e->getFile()) . ':' . $e->getLine(), false);
    } finally {
        restoreSettings();
        foreach ($procs as $p) { @proc_terminate($p); @proc_close($p); }
        foreach (glob($tmp . '/*') ?: [] as $f) { @unlink($f); }
        @rmdir($tmp);
    }
}

/* =====================================================================
 *  4. Kill switches (no row = on, as before)
 * ===================================================================== */
echo "\n-- 4. kill switches --\n";
try {
    dropS('map_public_feed_on'); dropS('map_track_links_on');
    check('no row: public feed on, keyed links on', NavLive::publicFeedOn() && WhereIs::linksOn() && NavLive::followLinksOn());
    setS('map_public_feed_on', false, 'bool');
    busCacheGone();
    $snap = NavLive::buses();
    check('map_public_feed_on = 0: the public answer is empty and says off', $snap['buses'] === [] && $snap['gps'] === [] && $snap['fleet'] === [] && ($snap['off'] ?? false) === true && $snap['t'] > 0);
    if ($booking !== null) {
        setS('track_link_days', 0, 'int');
        $k = Ticket::trackToken((string) $booking['pnr']);
        setS('map_track_links_on', true, 'bool');
        check('map_track_links_on = 1: the keyed link opens', WhereIs::authorised($booking, $k));
        setS('map_track_links_on', false, 'bool');
        check('map_track_links_on = 0: the same key is refused', !WhereIs::authorised($booking, $k) && WhereIs::keyMatches($booking, $k));
        check('...and a shared trip\'s follow link is closed too', !NavLive::followLinksOn());
    }
} catch (Throwable $e) {
    check('kill switch section: ' . $e->getMessage(), false);
} finally {
    restoreSettings();
    busCacheGone();
}

/* =====================================================================
 *  5. No placeholder bus on the public feed (#98)
 * ===================================================================== */
echo "\n-- 5. placeholder buses --\n";
const M0_BUS = 'XXXX-M0T9';
$m0Cleanup = static function (): void {
    foreach (Database::fetchAll('SELECT id FROM buses WHERE bus_number = :n', ['n' => M0_BUS]) as $b) {
        Database::delete('gps_trackers', 'bus_id = :b', ['b' => (int) $b['id']]);
        Database::run('DELETE FROM settings WHERE skey = :k', ['k' => 'gps_public_bus_' . (int) $b['id']]);
        Database::delete('buses', 'id = :b', ['b' => (int) $b['id']]);
    }
    Settings::flush();
};
$m0Cleanup();
try {
    dropS('map_public_feed_on'); dropS('map_hide_placeholder_buses_on');
    $busId = Database::insert('buses', ['bus_number' => M0_BUS, 'bus_name' => 'BUS M0', 'total_seats' => 72, 'is_active' => 1]);
    $tr = GpsTrackers::add($busId, 'm0 phone', 'phone', '');
    $nowSql = date('Y-m-d H:i:s');
    Database::update('gps_trackers', ['last_seen' => $nowSql, 'last_fix_at' => $nowSql, 'last_lat' => 21.1702, 'last_lng' => 72.8311, 'last_speed' => 0], 'id = :i', ['i' => (int) $tr['id']]);
    Settings::set('gps_public_bus_' . $busId, true, 'bool', 'automation');
    Settings::flush();
    $plates = static function (array $snap): array {
        return array_merge(array_column($snap['fleet'], 'bus'), array_column($snap['gps'], 'bus'), array_column($snap['buses'], 'bus'));
    };
    busCacheGone();
    $raw = GpsFleet::snapshot()['devices'];
    check('the test bus is a device of the fleet (so the check means something)', in_array(M0_BUS, array_column($raw, 'bus'), true));
    $snap = NavLive::buses();
    $all = $plates($snap);
    check('public feed: no placeholder plate anywhere (fleet, gps, buses)', !in_array(M0_BUS, $all, true)
        && array_filter($all, static fn ($p): bool => Fleet::isPlaceholder((string) $p) && (string) $p !== '') === [], json_encode($all));
    setS('map_hide_placeholder_buses_on', false, 'bool');
    busCacheGone();
    check('rollback: map_hide_placeholder_buses_on = 0 shows it again', in_array(M0_BUS, $plates(NavLive::buses()), true));
} catch (Throwable $e) {
    check('placeholder section: ' . $e->getMessage() . ' @ ' . basename($e->getFile()) . ':' . $e->getLine(), false);
} finally {
    restoreSettings();
    $m0Cleanup();
    busCacheGone();
}
$nb = (string) file_get_contents($ROOT . '/api/nav-buses.php');
check('api/nav-buses.php answers NavLive::buses() (the one filtered snapshot)', str_contains($nb, 'NavLive::buses()'));

/* =====================================================================
 *  6. Retention (#99) - run with a clock in 2016 so no real test row is touched
 * ===================================================================== */
echo "\n-- 6. retention --\n";
$then = (int) strtotime('2016-06-01 12:00:00');
$evIds = [];
$trBus = 0;
$geoKeep = [];
try {
    $route = Database::fetch('SELECT id FROM routes ORDER BY id LIMIT 1');
    foreach ([['delay', '2016-01-10 10:00:00', null], ['sos', '2016-01-10 10:00:00', null], ['breakdown', '2016-01-10 10:00:00', '2016-01-10 11:00:00'], ['delay', '2016-05-25 10:00:00', null]] as [$kind, $at, $res]) {
        $evIds[] = Database::insert('driver_events', ['kind' => $kind, 'note' => 'map0 test', 'lat' => 21.17, 'lng' => 72.83, 'created_at' => $at, 'resolved_at' => $res]);
    }
    $trBus = Database::insert('buses', ['bus_number' => 'M0RET-' . random_int(1000, 9999), 'bus_name' => 'M0 retention', 'total_seats' => 72, 'is_active' => 0]);
    $tOld = GpsTrackers::add($trBus, 'old', 'phone', '');
    Database::update('gps_trackers', ['last_fix_at' => '2016-01-05 10:00:00', 'last_lat' => 21.1, 'last_lng' => 72.1, 'last_speed' => 30], 'id = :i', ['i' => (int) $tOld['id']]);
    $tNew = GpsTrackers::add($trBus, 'new', 'phone', '');
    Database::update('gps_trackers', ['last_fix_at' => '2016-05-30 10:00:00', 'last_lat' => 21.2, 'last_lng' => 72.2], 'id = :i', ['i' => (int) $tNew['id']]);

    dropS('gps_history_days');
    check('gps_history_days: no row = OFF (nothing pruned)', GpsRetention::prune(null, $then) === ['on' => false]);
    $r = GpsRetention::prune(30, $then);
    $ev = static fn (int $i): ?array => Database::fetch('SELECT lat, lng FROM driver_events WHERE id = :i', ['i' => $i]);
    check('an old driver button press loses its place', $ev($evIds[0])['lat'] === null && $ev($evIds[0])['lng'] === null, json_encode($r));
    check('an OPEN sos keeps its place', $ev($evIds[1])['lat'] !== null);
    check('a resolved breakdown loses it', $ev($evIds[2])['lat'] === null);
    check('a press inside the window keeps it', $ev($evIds[3])['lat'] !== null);
    $tp = static fn (int $i): ?array => Database::fetch('SELECT last_lat, last_lng, last_speed FROM gps_trackers WHERE id = :i', ['i' => $i]);
    check('a tracker last heard before the window loses its last position', $tp((int) $tOld['id'])['last_lat'] === null && $tp((int) $tOld['id'])['last_speed'] === null);
    check('a tracker heard inside the window keeps it', $tp((int) $tNew['id'])['last_lat'] !== null);
    check('counts reported for the cron log', ($r['eventsCleared'] ?? 0) >= 2 && ($r['trackersCleared'] ?? 0) >= 1, json_encode($r));

    // where tickets were booked
    dropS('booked_geo_keep_days');
    check('booked_geo_keep_days: no row = OFF (kept)', GpsRetention::pruneBookedGeo(null, $then) === ['on' => false]);
    require_once INCLUDE_PATH . '/bookgeo.php';
    if (BookGeo::hasColumns()) {
        $geoKeep = Database::fetchAll('SELECT id, booked_lat, booked_lng, booked_acc FROM bookings WHERE booked_lat IS NOT NULL');
        $old = Database::fetch('SELECT b.id, MAX(l.travel_date) AS last FROM bookings b JOIN booking_legs l ON l.booking_id = b.id GROUP BY b.id ORDER BY last ASC LIMIT 1');
        $new = Database::fetch('SELECT b.id, MAX(l.travel_date) AS last FROM bookings b JOIN booking_legs l ON l.booking_id = b.id GROUP BY b.id ORDER BY last DESC LIMIT 1');
        if ($old !== null && $new !== null && $old['last'] < $new['last']) {
            foreach ([$old, $new] as $x) {
                Database::update('bookings', ['booked_lat' => 21.111111, 'booked_lng' => 72.222222, 'booked_acc' => 12], 'id = :i', ['i' => (int) $x['id']]);
            }
            $clock = (int) strtotime($old['last'] . ' 12:00:00') + 31 * 86400;   // the oldest trip is 31 days ago
            $g = GpsRetention::pruneBookedGeo(30, $clock);
            $row = static fn (int $i): array => Database::fetch('SELECT booked_lat, booked_lng, booked_acc, booked_place FROM bookings WHERE id = :i', ['i' => $i]);
            check('a booking whose trip ended over 30 days ago loses the booking fix', $row((int) $old['id'])['booked_lat'] === null && $row((int) $old['id'])['booked_acc'] === null, json_encode($g));
            check('a newer booking keeps it', $row((int) $new['id'])['booked_lat'] !== null);
        } else {
            info('not enough bookings with legs: booked geo prune skipped');
        }
    } else {
        info('no booked_lat column on shari_test: booked geo prune skipped');
    }
    $rot = (string) file_get_contents($ROOT . '/cron/rotate.php');
    check('cron/rotate.php runs the booked-geo prune and the forward-key grace expiry', str_contains($rot, 'GpsRetention::pruneBookedGeo()') && str_contains($rot, 'GpsTrackers::expireForwardGrace()'));
} catch (Throwable $e) {
    check('retention section: ' . $e->getMessage() . ' @ ' . basename($e->getFile()) . ':' . $e->getLine(), false);
} finally {
    foreach ($evIds as $i) { Database::delete('driver_events', 'id = :i', ['i' => $i]); }
    if ($trBus > 0) {
        Database::delete('gps_trackers', 'bus_id = :b', ['b' => $trBus]);
        Database::delete('buses', 'id = :b', ['b' => $trBus]);
    }
    if (isset($old, $new) && is_array($old) && is_array($new)) {
        Database::run('UPDATE bookings SET booked_lat = NULL, booked_lng = NULL, booked_acc = NULL WHERE id IN (:a, :b)', ['a' => (int) $old['id'], 'b' => (int) $new['id']]);
    }
    foreach ($geoKeep as $g) {
        Database::update('bookings', ['booked_lat' => $g['booked_lat'], 'booked_lng' => $g['booked_lng'], 'booked_acc' => $g['booked_acc']], 'id = :i', ['i' => (int) $g['id']]);
    }
    restoreSettings();
}

/* =====================================================================
 *  7. GPS forward key: rotation with a grace for the old key (#99)
 * ===================================================================== */
echo "\n-- 7. forward key rotation --\n";
$m7Bus = 0;
try {
    foreach ([GpsTrackers::KEY_SETTING, GpsTrackers::KEY_OLD_SETTING, GpsTrackers::KEY_UNTIL_SETTING, GpsTrackers::KEY_SEEN_SETTING] as $k) { keepSetting($k); }
    $now = time();
    $k1 = GpsTrackers::forwardKey();
    check('a key exists (24 characters)', strlen($k1) === 24);
    $k2 = GpsTrackers::rotateForwardKey(24, $now);
    check('rotate with 24 h grace: new key works', $k2 !== $k1 && GpsTrackers::forwardKeyOk($k2, $now));
    check('...the old key still works inside the grace', GpsTrackers::forwardKeyOk($k1, $now + 3600));
    check('...the old key use is stamped (for the owner page)', GpsTrackers::forwardGrace($now + 3600)['seenAt'] === $now + 3600);
    check('...and stops after the grace', !GpsTrackers::forwardKeyOk($k1, $now + 25 * 3600));
    check('a wrong or empty key never works', !GpsTrackers::forwardKeyOk('nope-nope-nope-nope-1234', $now) && !GpsTrackers::forwardKeyOk('', $now));
    $g = GpsTrackers::forwardGrace($now);
    check('forwardGrace(): active, until = now + 24 h, never the key', $g['active'] && $g['until'] === $now + 24 * 3600 && !in_array($k1, $g, true));

    // a GPS box (IMEI) through the real ingest: old key inside the grace, refused after
    $m7Bus = Database::insert('buses', ['bus_number' => 'M0KEY-' . random_int(1000, 9999), 'bus_name' => 'M0 key', 'total_seats' => 72, 'is_active' => 1]);
    $imei = '35' . random_int(1000000000000, 9999999999999);
    GpsTrackers::add($m7Bus, 'm0 box', 'hardware', $imei);
    $q = static fn (string $key, int $ts): array => ['id' => $imei, 'lat' => '21.17', 'lon' => '72.83', 'timestamp' => (string) $ts, 'key' => $key];
    check('ingest: a GPS box on the OLD key inside the grace is taken', GpsTrackers::ingestOsmAnd($q($k1, $now + 60), $now + 60)['code'] === 200);
    check('ingest: the same after the grace is refused (403 key)', GpsTrackers::ingestOsmAnd($q($k1, $now + 26 * 3600), $now + 26 * 3600)['error'] === 'key');
    check('ingest: the NEW key is taken', GpsTrackers::ingestOsmAnd($q($k2, $now + 120), $now + 120)['code'] === 200);

    check('expireForwardGrace() before the end: keeps it', !GpsTrackers::expireForwardGrace($now + 3600) && GpsTrackers::forwardGrace($now)['active']);
    check('expireForwardGrace() after the end: the old key is gone', GpsTrackers::expireForwardGrace($now + 25 * 3600)
        && Settings::getString(GpsTrackers::KEY_OLD_SETTING, '') === '' && !GpsTrackers::forwardKeyOk($k1, $now));
    $k3 = GpsTrackers::rotateForwardKey(24, $now);
    GpsTrackers::endForwardGrace();
    check('"stop old key now": the previous key stops at once', !GpsTrackers::forwardKeyOk($k2, $now) && GpsTrackers::forwardKeyOk($k3, $now));
    $k4 = GpsTrackers::rotateForwardKey(0, $now);
    check('rotate without grace (0, as before): the old key stops at once', !GpsTrackers::forwardKeyOk($k3, $now) && GpsTrackers::forwardKeyOk($k4, $now));
    $k5 = GpsTrackers::rotateForwardKey(500, $now);
    check('a grace is never longer than 72 h', GpsTrackers::forwardGrace($now)['until'] === $now + 72 * 3600 && $k5 !== $k4);
    $ot = (string) file_get_contents($ROOT . '/includes/owntracks.php');
    check('OwnTracks uses the same key check (grace included)', str_contains($ot, 'GpsTrackers::forwardKeyOk('));
} catch (Throwable $e) {
    check('key section: ' . $e->getMessage() . ' @ ' . basename($e->getFile()) . ':' . $e->getLine(), false);
} finally {
    if ($m7Bus > 0) {
        foreach (Database::fetchAll('SELECT id FROM live_trips WHERE bus_id = :b', ['b' => $m7Bus]) as $t) {
            Database::delete('trip_locations', 'trip_id = :t', ['t' => (int) $t['id']]);
            Database::delete('live_trips', 'id = :t', ['t' => (int) $t['id']]);
        }
        Database::delete('gps_trackers', 'bus_id = :b', ['b' => $m7Bus]);
        Database::delete('buses', 'id = :b', ['b' => $m7Bus]);
    }
    restoreSettings();
}

/* =====================================================================
 *  8. Duty window (#99): driver_duty_max_h
 * ===================================================================== */
echo "\n-- 8. duty window --\n";
$m8Trip = 0;
try {
    dropS('driver_duty_max_h');
    $now = time();
    $trip = ['departure_at' => date('Y-m-d H:i:s', $now - 100 * 3600)];
    check('no row: never off duty (as before)', LiveTrips::dutyMaxHours() === 0 && !LiveTrips::offDuty($trip, $now) && LiveTrips::closeOffDuty($now) === 0);
    setS('driver_duty_max_h', 48, 'int');
    check('48 h: departed 50 h ago = off duty', LiveTrips::offDuty(['departure_at' => date('Y-m-d H:i:s', $now - 50 * 3600)], $now));
    check('48 h: departed 40 h ago = on duty', !LiveTrips::offDuty(['departure_at' => date('Y-m-d H:i:s', $now - 40 * 3600)], $now));
    setS('driver_duty_max_h', 3, 'int');
    check('never under 12 h (a value of 3 counts as 12)', LiveTrips::dutyMaxHours() === 12);
    setS('driver_duty_max_h', 48, 'int');
    $route = Database::fetch('SELECT id FROM routes ORDER BY id LIMIT 1');
    $m8Trip = Database::insert('live_trips', ['trip_ref' => 'M0DUTY-' . random_int(100000, 999999), 'route_id' => (int) $route['id'],
        'departure_at' => '2016-05-28 20:00:00', 'started_at' => '2016-05-28 19:00:00', 'status' => 'running', 'last_ping_at' => '2016-05-29 08:00:00']);
    $n = LiveTrips::closeOffDuty((int) strtotime('2016-06-01 12:00:00'));   // a 2016 clock: only this row is that old
    $t = LiveTrips::find($m8Trip);
    check('the hourly sweep ends a trip past its window, ended at its last fix', $n >= 1 && $t['status'] === 'completed' && $t['ended_at'] === '2016-05-29 08:00:00', json_encode([$n, $t['status'] ?? null, $t['ended_at'] ?? null]));
    $drv = (string) file_get_contents($ROOT . '/api/driver.php');
    check('driver app: ping and "me" end an off-duty trip (ended:true stops the phone\'s GPS)', substr_count($drv, 'LiveTrips::offDuty($trip)') === 2);
    $gt = (string) file_get_contents($ROOT . '/includes/gpstrackers.php');
    check('a bus tracker never feeds a trip past its window', str_contains($gt, 'LiveTrips::offDuty($trip, $now)'));
    $nl = (string) file_get_contents($ROOT . '/cron/nav-live.php');
    check('cron/nav-live.php runs the sweep hourly', str_contains($nl, 'LiveTrips::closeOffDuty()'));
} catch (Throwable $e) {
    check('duty section: ' . $e->getMessage() . ' @ ' . basename($e->getFile()) . ':' . $e->getLine(), false);
} finally {
    if ($m8Trip > 0) { Database::delete('live_trips', 'id = :i', ['i' => $m8Trip]); }
    restoreSettings();
}

/* =====================================================================
 *  9. The old satellite pictures are not linked; the rest of the clean-up
 * ===================================================================== */
echo "\n-- 9. old pictures, beta navigator, CSP, service worker --\n";
$picRel = 'uploads/locations/sat-00000000000a0b0c.jpg';
try {
    dropS('locmap_pictures_on');
    @mkdir($ROOT . '/uploads/locations', 0775, true);
    $made = !is_file($ROOT . '/' . $picRel) && file_put_contents($ROOT . '/' . $picRel, 'x') !== false;
    $lm = ['sat' => $picRel, 'guide' => [['ne' => 'सिधा', 'en' => 'Straight']], 'km' => 7.5, 'min' => 18];
    $h = LocationMaps::html($lm, 'en');
    check('default: no picture, no /uploads/locations link - only the guide', LocationMaps::pic($lm, 'sat') === '' && !str_contains($h, '/uploads/locations/')
        && !str_contains($h, '<img') && str_contains($h, 'सिधा') && str_contains($h, '7.5 km'), $h);
    setS('locmap_pictures_on', true, 'bool');
    check('rollback: locmap_pictures_on = 1 shows a picture that is still on disk', $made && LocationMaps::pic($lm, 'sat') === $picRel);
    check('storedPictures() lists only the old picture names', $made && in_array($picRel, LocationMaps::storedPictures(), true)
        && array_filter(LocationMaps::storedPictures(), static fn ($f): bool => preg_match(LocationMaps::PICTURE_RE, $f) !== 1) === []);
    if ($made) { @unlink($ROOT . '/' . $picRel); }
    $lmSrc = (string) file_get_contents($ROOT . '/includes/locationmaps.php');
    check('LocationMaps fetches no imagery any more (no tile download code)', !str_contains($lmSrc, 'curl_multi_init') && !str_contains($lmSrc, 'imagecreatefromstring'));
} catch (Throwable $e) {
    check('pictures section: ' . $e->getMessage(), false);
} finally {
    restoreSettings();
}
$beta = (string) file_get_contents($ROOT . '/navigate-beta.html');
check('navigate-beta.html is a noindex redirect stub to /navigate.html', strlen($beta) < 2000 && str_contains($beta, 'noindex') && str_contains($beta, "location.replace('/navigate.html'"));
check('assets/nav/beta/ is gone from the repo', !is_dir($ROOT . '/assets/nav/beta') || glob($ROOT . '/assets/nav/beta/*') === []);
$sec = (string) file_get_contents($ROOT . '/includes/security.php');
check('CSP connect-src keeps self + the zoomed-out tiles host only for maps', str_contains($sec, "connect-src 'self' https://tiles.openfreemap.org")
    && !preg_match('/connect-src[^;]*(s3\.amazonaws|met\.no|komoot|overpass)/s', $sec));
$sw = (string) file_get_contents($ROOT . '/sw.js');
check('service worker: no satellite / topo tile host, places cache renamed (old pictures purged on phones)', !str_contains($sw, 'arcgisonline')
    && !str_contains($sw, 'opentopomap') && str_contains($sw, "PLACES_CACHE = 'shg-places-v2'"));

echo "\n  $PASS passed, $FAIL failed\n\n";
exit($FAIL === 0 ? 0 : 1);
