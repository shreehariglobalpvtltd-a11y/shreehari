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
 *    6. retention: driver_events / gps_trackers places, booked_geo_keep_days;
 *       crew1's parked-bus store bus_crew_fix (window + gps_parked_keep_on)
 *    7. GPS forward key: rotation with a grace for the old key
 *    8. duty window: driver_duty_max_h
 *    9. satellite imagery behind ONE switch, map_satellite_on - owner
 *       decision pending (30 Nov crew1 merge): BOTH states tested (1 = the
 *       pictures / navigator Satellite + Hybrid as before, 0 = none at all)
 *   10. part 2 (front end): #34 one plain route colour, #96 lighter
 *       navigator, the navigator / small maps / search / weather /
 *       where-am-I on our own services only (node harnesses run the real
 *       functions), the linked OpenMapTiles + OSM credit on every map
 *   Review fixes (30 Nov): staff-domain /navdata fallback, no planet tile
 *   for a missing own tile, MET cache rules (Expires, If-Modified-Since,
 *   back-off, one cache per point), eta.php / kv coach keys obey the
 *   public-feed switch, positions in POST bodies, stable off-snapshot time.
 *
 *  Section 1 covers html + js as well: after part 2 the only third-party geo
 *  hosts left in deployable code are navigate.html's opt-in terrain source
 *  and the Esri imagery host on the four allow-listed lines behind
 *  map_satellite_on (owner decision pending; the fourth, own-style.js, is
 *  map2's Satellite / Hybrid on the passengers' track map, 1 Dec 2026).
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
    'Esri (arcgisonline.com / *.arcgis.com)' => '/arcgis(online)?\.com/i',
    'router.project-osrm.org'              => '/router\.project-osrm\.org/i',
    'routing.openstreetmap.de'             => '/routing\.openstreetmap\.de/i',
    'api.open-meteo.com'                   => '/open-meteo\.com/i',
    'api.openweathermap.org'               => '/openweathermap\.org/i',
    'maps.googleapis.com (any Google Maps API)' => '/maps\.googleapis\.com/i',
    'Overpass (any mirror)'                => '/overpass(-api)?\.[a-z]/i',
    'tile.opentopomap.org'                 => '/opentopomap\.org/i',
    's3.amazonaws.com/elevation-tiles-prod' => '/elevation-tiles-prod/i',
    /* review nit: any other map / routing / geocoding / IP-location service must be let in on purpose */
    'other map / geocoding service'        => '/mapbox\.com|maptiler\.com|stadiamaps\.com|thunderforest\.com|openrouteservice\.org|graphhopper\.com|locationiq\.com|opencagedata\.com|geoapify\.com|positionstack\.com|mapquestapi\.com|api\.tomtom\.com|hereapi\.com|ip-api\.com|ipapi\.co\b/i',
];
/* Part 2 (front end) cleared every entry of the old pending list. The ONE
   known exception left: navigate.html's opt-in 3D terrain (elevation tiles,
   OFF by default since part 2, fetched only after the rider switches
   "3D terrain" on; no self-hosted elevation set exists yet - #94/#95, owner
   decision). An exception whose file is already clean fails, so the list
   cannot rot; any other file or host fails at once.
   tiles.openfreemap.org (the zoomed-out planet tile below our zoom 8) is
   not in BANNED until #94 gives us our own world map. */
const PENDING_PART2 = [
    'navigate.html'           => ['s3.amazonaws.com/elevation-tiles-prod'],
];
/* owner decision pending - map_satellite_on.
   The owner asked for the satellite pictures on 21 Nov, 22 Nov and again on 30 Nov
   (crew1: office / pickup pictures), so the Esri imagery stays - but ONLY on these
   exact lines, each reached only while the ONE switch map_satellite_on is 1 (no row
   = 1 = as before; 0 = no imagery anywhere - section 9 tests both states):
     includes/locationmaps.php  the tile URL, asked by canvas() only (refuses at 0)
     navigate.html              the Satellite / Hybrid map types (styleFor, SAT.on)
     sw.js                      the tile host kept offline (asked only by the above)
     assets/nav/own-style.js    map2 (1 Dec 2026, owner "Yes, start it" for Map Wave 2):
                                track.php's road map Map / Satellite / Hybrid, asked only
                                when api/track-map.php says sat = true (the same switch)
   Any other line or file with the host fails at once; an entry whose line is gone
   fails too, so the list cannot rot. */
const ESRI_HOST = 'Esri (arcgisonline.com / *.arcgis.com)';
const SATELLITE_ALLOW = [
    'includes/locationmaps.php' => "public const TILE_URL = 'https://server.arcgisonline.com/ArcGIS/rest/services/World_Imagery/MapServer/tile/%d/%d/%d';",
    'navigate.html'             => "tiles: ['https://server.arcgisonline.com/ArcGIS/rest/services/World_Imagery/MapServer/tile/{z}/{y}/{x}'] } },",
    'sw.js'                     => "'server.arcgisonline.com',          // owner decision pending - map_satellite_on:",
    'assets/nav/own-style.js'   => "var SAT_TILES = 'https://server.arcgisonline.com/ArcGIS/rest/services/World_Imagery/MapServer/tile/{z}/{y}/{x}';",
];
/* assets/m (speed1): git-ignored, comment-free copies the asset pipe makes of files this scan already reads
   (own-style.js's one imagery line comes back there as the same line) - map2, 1 Dec 2026 */
$skipDirs = ['tests', 'docs', '.github', '_archive', '.claude', 'node_modules', '.git', 'deploy/navdata', 'assets/vendor', 'uploads', 'logs', 'assets/m'];
$exts = ['php', 'phtml', 'js', 'mjs', 'html', 'htm', 'json', 'css', 'webmanifest', 'xml', 'txt'];
$hits = [];      // rel => [host => [line, ...]]
$hitText = [];   // rel => [host => [the line's text, ...]]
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
                $hitText[$rel][$host][] = trim($line);
            }
        }
    }
}
check('deployable files scanned', $scanned > 300, (string) $scanned);
/* the Esri host on exactly its one allow-listed line in an allow-listed file (map_satellite_on) */
$satAllowed = static function (string $rel, string $host) use ($hitText): bool {
    $want = SATELLITE_ALLOW[$rel] ?? null;
    $got = $hitText[$rel][$host] ?? [];
    return $host === ESRI_HOST && $want !== null && count($got) === 1 && str_starts_with($got[0], $want);
};
$bad = [];
foreach ($hits as $rel => $hosts) {
    foreach ($hosts as $host => $lines) {
        if (!in_array($host, PENDING_PART2[$rel] ?? [], true) && !$satAllowed($rel, $host)) {
            $bad[] = $rel . ':' . implode(',', array_slice($lines, 0, 5)) . ' ' . $host;
        }
    }
}
check('no third-party geo host anywhere in deployable php / js / html / json / css (terrain + the map_satellite_on lines only)', $bad === [], implode(' | ', $bad));
foreach (SATELLITE_ALLOW as $rel => $line) {
    check("owner decision pending - map_satellite_on: $rel carries the imagery host on its one gated line", $satAllowed($rel, ESRI_HOST),
        (string) json_encode($hitText[$rel][ESRI_HOST] ?? [], JSON_UNESCAPED_SLASHES));
}
foreach (PENDING_PART2 as $rel => $allowed) {
    $left = array_values(array_diff(array_keys($hits[$rel] ?? []), [ESRI_HOST]));   // the satellite line is checked above
    if ($left === []) {
        check("known exception still needed: $rel", false, 'the file is clean now - remove its entry');
    } else {
        info("known exception: $rel -> " . implode(', ', $left) . ' (opt-in, off by default)');
    }
}
check('the exception is the terrain source line only (one line in navigate.html, besides the satellite line)', count($hits['navigate.html']['s3.amazonaws.com/elevation-tiles-prod'] ?? []) === 1
    && count(array_diff_key($hits['navigate.html'] ?? [], [ESRI_HOST => 1])) === 1);
$serverSide = ['api/nav-route.php', 'api/nav-limits.php', 'api/nav-elevation.php', 'api/nav-attrs.php', 'api/nav-weather.php', 'api/nav-search.php',
               'includes/routegeo.php', 'includes/locationmaps.php', 'includes/navengine.php', 'includes/boarding.php', 'includes/security.php',
               'cron/health-heartbeat.php', 'sw.js', 'navigate-beta.html', 'tools/content-research.json'];
$dirty = array_values(array_filter($serverSide, static function (string $r) use ($hits, $satAllowed): bool {
    foreach (array_keys($hits[$r] ?? []) as $host) {
        if (!$satAllowed($r, $host)) {
            return true;
        }
    }
    return false;
}));
check('server side, CSP, service worker, beta page, research file: clean (but the map_satellite_on lines)', $dirty === [], implode(', ', $dirty));
check('CSP never lets the imagery host in (the navigator is a static page; no PHP page draws satellite)', !isset($hits['includes/security.php']));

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
    setS('map_satellite_on', false, 'bool');   // the text road only: no imagery tile in this test (switch 1 = section 9)
    $road = LocationMaps::road(['lat' => 28.07, 'lng' => 81.63], ['lat' => 28.0, 'lng' => 81.59], ['ne' => 'क', 'en' => 'A'], ['ne' => 'ख', 'en' => 'B']);
    check('LocationMaps::road asks our engine; text only with map_satellite_on = 0 (km, min, guide)', $calls === ['POST http://127.0.0.1:8003/route'] && $road['km'] === 8.1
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
if (str_starts_with($uri, '/met/')) {                 // a fake MET Norway locationforecast (compact)
    file_put_contents(__DIR__ . '/met.log', ($_SERVER['HTTP_IF_MODIFIED_SINCE'] ?? '-') . "\n", FILE_APPEND);
    if (is_file(__DIR__ . '/metfail.flag')) { http_response_code(429); header('Retry-After: 900'); echo '{}'; return true; }
    $lm = 'Mon, 30 Nov 2026 10:00:00 GMT';
    header('Last-Modified: ' . $lm);
    header('Expires: ' . gmdate('D, d M Y H:i:s', time() + 3600) . ' GMT');
    if (($_SERVER['HTTP_IF_MODIFIED_SINCE'] ?? '') === $lm) { http_response_code(304); return true; }
    $ts = [];
    $t0 = intdiv(time(), 3600) * 3600 - 3600;
    for ($i = 0; $i < 240; $i++) {
        $ts[] = ['time' => gmdate('Y-m-d\TH:i:s\Z', $t0 + $i * 3600), 'data' => [
            'instant' => ['details' => ['air_temperature' => $i % 2 ? 29 : 17, 'wind_speed' => 2]],
            'next_1_hours' => ['summary' => ['symbol_code' => 'partlycloudy_day'], 'details' => ['precipitation_amount' => 0]],
            'next_6_hours' => ['summary' => ['symbol_code' => 'partlycloudy_day']]]];
    }
    echo json_encode(['type' => 'Feature', 'properties' => ['timeseries' => $ts]]);
    return true;
}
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
/* the OLDEST booking: shari_test is shared, and other suites running at the same time create
   and delete their newest bookings (the newest one vanished mid-test on 30 Nov) */
$booking = Database::fetch("SELECT * FROM bookings WHERE pnr IS NOT NULL AND pnr <> '' ORDER BY id ASC LIMIT 1");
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

        /* map_satellite_on reaches the navigator through /api/nav-offices.php (both states) */
        dropS('map_satellite_on');
        [$c, $b, $h] = $http('GET', $A . '/api/nav-offices.php');
        $j = json_decode($b, true);
        check('nav-offices: satellite = true with no switch row (owner decision pending: as before)', $c === 200 && ($j['satellite'] ?? null) === true && is_array($j['offices'] ?? null), $c . ' ' . substr($b, 0, 120));
        check('nav-offices: the switch is never held by a shared cache or for long (private, 60 s)', ($h['cache-control'] ?? '') === 'private, max-age=60', (string) ($h['cache-control'] ?? ''));
        setS('map_satellite_on', false, 'bool');
        [$c, $b] = $http('GET', $A . '/api/nav-offices.php');
        $j = json_decode($b, true);
        check('nav-offices: satellite = false with map_satellite_on = 0', $c === 200 && ($j['satellite'] ?? null) === false, $c . ' ' . substr($b, 0, 120));
        dropS('map_satellite_on');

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

        /* weather (review fix): ONE cache per point holds MET's answer with its Expires /
           Last-Modified; both modes read it; If-Modified-Since after Expires; one shared
           back-off after a 429 / 403 / 5xx. A fake MET on the fake server (no network). */
        $wxDir = sys_get_temp_dir() . '/shg-navwx';
        @mkdir($wxDir, 0775, true);
        $wxFile = $wxDir . '/22.22_77.77.met.json';
        $boFile = $wxDir . '/_backoff.json';
        $wxKeep = [$wxFile => is_file($wxFile) ? file_get_contents($wxFile) : null, $boFile => is_file($boFile) ? file_get_contents($boFile) : null];
        @unlink($wxFile); @unlink($boFile); @unlink($tmp . '/met.log'); @unlink($tmp . '/metfail.flag');
        setS('nav_weather_url', 'http://127.0.0.1:' . $pE . '/met/compact');
        clearRate();
        $met = static fn (): array => array_values(array_filter(explode("\n", (string) @file_get_contents($tmp . '/met.log'))));
        $age = static function (int $sec) use ($wxFile): void {        // make the cached copy older + past its Expires
            $e = json_decode((string) file_get_contents($wxFile), true);
            $e['at'] = time() - $sec; $e['exp'] = time() - 60;
            file_put_contents($wxFile, (string) json_encode($e));
        };
        $W = $A . '/api/nav-weather.php?lat=22.22&lng=77.77';
        $wxDay = date('Y-m-d', time() + 2 * 86400);
        [$c, $b, $h] = $http('GET', $W . '&day=' . $wxDay);
        $j = json_decode($b, true);
        check('nav-weather ?day=: low / high / sky label + MET credit, from MET once', $c === 200 && ($j['day']['min'] ?? null) === 17 && ($j['day']['max'] ?? null) === 29
            && ($j['day']['label'] ?? '') === '⛅ Partly cloudy' && ($j['credit'] ?? '') === 'Weather: MET Norway' && ($h['x-shg-wx'] ?? '') === 'met' && count($met()) === 1, $c . ' ' . substr($b, 0, 160));
        [$c, $b, $h] = $http('GET', $W);
        $j = json_decode($b, true);
        check('...the hourly mode on the same point: NO second MET call (one shared cache)', $c === 200 && count($j['hours'] ?? []) === 12 && ($h['x-shg-wx'] ?? '') === 'cache' && count($met()) === 1, ($h['x-shg-wx'] ?? '') . ' calls ' . count($met()));
        $e = json_decode((string) @file_get_contents($wxFile), true);
        check("...the cache keeps MET's Expires and Last-Modified", is_array($e) && ($e['exp'] ?? 0) > time() && ($e['lm'] ?? '') === 'Mon, 30 Nov 2026 10:00:00 GMT');
        $age(7200);
        [$c, $b, $h] = $http('GET', $W);
        check("...after Expires: If-Modified-Since, MET's 304 keeps the body", $c === 200 && ($h['x-shg-wx'] ?? '') === '304' && count($met()) === 2
            && ($met()[1] ?? '') === 'Mon, 30 Nov 2026 10:00:00 GMT', ($h['x-shg-wx'] ?? '') . ' ' . implode(' | ', $met()));
        [$c] = $http('GET', $W . '&day=2030-01-09');
        check('...a day MET does not forecast: 404 (the box hides), no MET call', $c === 404 && count($met()) === 2);
        [$c] = $http('GET', $W . '&day=tomorrow');
        check('...a bad date: 400', $c === 400);
        touch($tmp . '/metfail.flag');
        $age(7200);
        [$c, $b, $h] = $http('GET', $W);
        $bo = json_decode((string) @file_get_contents($boFile), true);
        check('MET answers 429 (Retry-After 900): the older copy is served, everyone backs off 15 min', $c === 200 && ($h['x-shg-wx'] ?? '') === 'stale' && count($met()) === 3
            && is_array($bo) && ($bo['until'] ?? 0) >= time() + 880 && ($bo['http'] ?? 0) === 429, $c . ' ' . ($h['x-shg-wx'] ?? ''));
        [$c, , $h] = $http('GET', $W);
        check('...the next request does not ask MET (back-off)', $c === 200 && ($h['x-shg-wx'] ?? '') === 'backoff' && count($met()) === 3);
        @unlink($wxFile);
        [$c, , $h] = $http('GET', $W);
        check('...no copy at all during the back-off: 503 + Retry-After, still no MET call', $c === 503 && (int) ($h['retry-after'] ?? 0) > 800 && count($met()) === 3, $c . ' ' . ($h['retry-after'] ?? ''));
        @unlink($tmp . '/metfail.flag');
        foreach ($wxKeep as $wf => $wv) { $wv === null ? @unlink($wf) : file_put_contents($wf, (string) $wv); }
        dropS('nav_weather_url');

        // reverse lookups carry a position: never in a shared cache
        [$c, $bG, $h] = $http('GET', $A . '/api/nav-search.php?city=21.17,72.83');
        check('nav-search ?city= answers with Cache-Control private', $c === 200 && str_starts_with((string) ($h['cache-control'] ?? ''), 'private'), (string) ($h['cache-control'] ?? ''));
        // review fix (#99): the position in a POST body - not in the URL / the web server's access log
        [$c, $bP, $h] = $http('POST', $A . '/api/nav-search.php', (string) json_encode(['city' => '21.17,72.83']));
        check('nav-search POST {city}: the same answer, Cache-Control no-store', $c === 200 && $bP === $bG && ($h['cache-control'] ?? '') === 'no-store'
            && array_key_exists('name', (array) json_decode($bP, true)), $c . ' ' . substr($bP, 0, 80));
        [$c, $bR] = $http('POST', $A . '/api/nav-search.php', (string) json_encode(['rev' => '21.170200,72.831100']));
        [, $bR2] = $http('GET', $A . '/api/nav-search.php?rev=21.170200,72.831100');
        check('nav-search POST {rev}: the same answer as ?rev=', $c === 200 && $bR === $bR2 && array_key_exists('name', (array) json_decode($bR, true)), $bR);

        // review fix: the public-feed kill switch also reaches eta.php and the kv coach keys
        $rc = Database::fetch("SELECT route_code FROM routes WHERE is_active = 1 AND route_code IS NOT NULL AND route_code <> '' LIMIT 1");
        $kvMade = Database::fetch("SELECT id FROM kv_store WHERE kscope = 'global' AND kkey = 'livebus'") === null;
        if ($kvMade) {
            Database::run("INSERT INTO kv_store (kscope, kkey, kvalue, updated_by) VALUES ('global', 'livebus', :v, 'map0-test')", ['v' => '{"lat":21.2,"lng":72.8}']);
        }
        try {
            clearRate();
            dropS('map_public_feed_on');
            [, $kb1] = $http('GET', $A . '/api/kv.php?action=get&key=livebus');
            [, $km1] = $http('GET', $A . '/api/kv.php?action=mget&keys=livebus,routes');
            setS('map_public_feed_on', false, 'bool');
            [$ce, $be] = $http('GET', $A . '/api/eta.php?route=' . rawurlencode((string) ($rc['route_code'] ?? 'r2')));
            [, $kb0] = $http('GET', $A . '/api/kv.php?action=get&key=livebus');
            [, $km0] = $http('GET', $A . '/api/kv.php?action=mget&keys=livebus,livetrips,routes');
            $je = json_decode($be, true);
            check('kill switch off: /api/eta.php answers live:false (reason off), no km to any stop', $ce === 200 && ($je['data']['live'] ?? null) === false
                && ($je['data']['stops'] ?? null) === [] && ($je['data']['reason'] ?? '') === 'off', $be);
            $k1 = json_decode($kb1, true); $k0 = json_decode($kb0, true); $m1 = json_decode($km1, true); $m0 = json_decode($km0, true);
            check('...the public kv "livebus" key reads as a miss while off (and as before while on)', ($k1['data']['found'] ?? null) === true
                && ($k0['data']['found'] ?? null) === false && array_key_exists('value', $k0['data'] ?? []) && $k0['data']['value'] === null, $kb1 . ' / ' . $kb0);
            check('...the batch read too (livebus / livetrips null, routes untouched)', is_string($m1['data']['values']['livebus'] ?? null)
                && array_key_exists('livebus', $m0['data']['values'] ?? []) && $m0['data']['values']['livebus'] === null
                && array_key_exists('livetrips', $m0['data']['values']) && $m0['data']['values']['livetrips'] === null
                && array_key_exists('routes', $m0['data']['values']), substr($km0, 0, 120));
        } finally {
            dropS('map_public_feed_on');
            if ($kvMade) {
                Database::run("DELETE FROM kv_store WHERE kscope = 'global' AND kkey = 'livebus' AND updated_by = 'map0-test'");
            }
        }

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
$src0 = static fn (string $rel): string => (string) @file_get_contents($ROOT . '/' . $rel);
try {
    dropS('map_public_feed_on'); dropS('map_track_links_on');
    check('no row: public feed on, keyed links on', NavLive::publicFeedOn() && WhereIs::linksOn() && NavLive::followLinksOn());
    setS('map_public_feed_on', false, 'bool');
    busCacheGone();
    $snap = NavLive::buses();
    check('map_public_feed_on = 0: the public answer is empty and says off', $snap['buses'] === [] && $snap['gps'] === [] && $snap['fleet'] === [] && ($snap['off'] ?? false) === true && $snap['t'] > 0);
    sleep(1);
    $snap2 = NavLive::buses();
    check('...its time stays the moment the switch was first seen off (the long-poll waits, no 1.2 s loop)', $snap2['t'] === $snap['t'] && $snap['t'] <= (int) round(microtime(true) * 1000) - 900, $snap['t'] . ' / ' . $snap2['t']);
    setS('map_public_feed_on', true, 'bool');
    busCacheGone();
    NavLive::buses();
    check('...back on: the off stamp is gone (the next off period gets its own moment)', !is_file(sys_get_temp_dir() . '/shg-navlive-off.stamp'));
    setS('map_public_feed_on', false, 'bool');
    busCacheGone();
    if ($booking !== null) {
        setS('track_link_days', 0, 'int');
        $k = Ticket::trackToken((string) $booking['pnr']);
        setS('map_track_links_on', true, 'bool');
        check('map_track_links_on = 1: the keyed link opens', WhereIs::authorised($booking, $k));
        setS('map_track_links_on', false, 'bool');
        check('map_track_links_on = 0: the same key is refused', !WhereIs::authorised($booking, $k) && WhereIs::keyMatches($booking, $k));
        check('...and a shared trip\'s follow link is closed too', !NavLive::followLinksOn());
    }
    check('a shared trip\'s "arrived" push obeys the follow-link switch too', str_contains($src0('api/nav-share.php'), "if (\$out['status'] === 'arrived' && NavLive::followLinksOn())"));
} catch (Throwable $e) {
    check('kill switch section: ' . $e->getMessage(), false);
} finally {
    restoreSettings();
    busCacheGone();
    @unlink(sys_get_temp_dir() . '/shg-navlive-off.stamp');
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
    /* crew1's parked-bus store (bus_crew_fix, one row per bus, from the crew phone): the same
       window deletes an old row, and gps_parked_keep_on = 0 keeps none - as for a tracker */
    if (LiveTrips::crewFixAvailable()) {
        $cf = static fn (): ?array => Database::fetch('SELECT lat, driver_id FROM bus_crew_fix WHERE bus_id = :b', ['b' => $trBus]);
        $putCf = static fn (string $at) => Database::insert('bus_crew_fix', ['bus_id' => $trBus, 'lat' => 21.3, 'lng' => 72.3, 'acc' => 10, 'fix_at' => $at]);
        Database::delete('bus_crew_fix', 'bus_id = :b', ['b' => $trBus]);
        $putCf('2016-01-05 10:00:00');
        $r2 = GpsRetention::prune(30, $then);
        check('a crew phone\'s parked-bus place (bus_crew_fix) older than the window is deleted', $cf() === null && ($r2['crewFixesCleared'] ?? 0) >= 1, json_encode($r2));
        $putCf('2016-05-30 10:00:00');
        GpsRetention::prune(30, $then);
        check('...one inside the window stays', $cf() !== null);
        $now6 = time();
        $pt = [['lat' => 21.31, 'lng' => 72.31, 'acc' => 10, 't' => ($now6 - 30) * 1000]];
        setS('gps_parked_keep_on', false, 'bool');
        $r3 = LiveTrips::storeCrewFix($trBus, 0, $pt, null, $now6);
        check('gps_parked_keep_on = 0: busping keeps no parked-bus place, and the bus\'s old row goes', $r3['stored'] === false && $cf() === null, json_encode($r3));
        dropS('gps_parked_keep_on');
        $r3 = LiveTrips::storeCrewFix($trBus, 0, $pt, null, $now6);
        check('...no row (1, the default): stored as crew1', $r3['stored'] === true && $cf() !== null, json_encode($r3));
    } else {
        info('no bus_crew_fix table on shari_test: crew parked-bus checks skipped');
    }

    $rot = (string) file_get_contents($ROOT . '/cron/rotate.php');
    check('cron/rotate.php runs the booked-geo prune and the forward-key grace expiry', str_contains($rot, 'GpsRetention::pruneBookedGeo()') && str_contains($rot, 'GpsTrackers::expireForwardGrace()'));
} catch (Throwable $e) {
    check('retention section: ' . $e->getMessage() . ' @ ' . basename($e->getFile()) . ':' . $e->getLine(), false);
} finally {
    foreach ($evIds as $i) { Database::delete('driver_events', 'id = :i', ['i' => $i]); }
    if ($trBus > 0) {
        try { Database::delete('bus_crew_fix', 'bus_id = :b', ['b' => $trBus]); } catch (Throwable $e) {}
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
    check('driver app: ping and the running-trip lookup of "me" / "busping" (crew1) end an off-duty trip (ended:true stops the phone\'s GPS)',
        substr_count($drv, 'LiveTrips::offDuty($trip)') === 2 && str_contains($drv, '$runningTrip = static function')
        && strpos($drv, 'LiveTrips::offDuty($trip)') < strpos($drv, 'LiveTrips::autoTripFor('));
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
 *  9. Satellite imagery: ONE switch, map_satellite_on (owner decision
 *     pending) - both states; the rest of the clean-up
 * ===================================================================== */
echo "\n-- 9. map_satellite_on (both states), beta navigator, CSP, service worker --\n";
require_once INCLUDE_PATH . '/counterdesk.php';
$picRel = 'uploads/locations/sat-00000000000a0b0c.jpg';
$made = false;
try {
    @mkdir($ROOT . '/uploads/locations', 0775, true);
    $made = !is_file($ROOT . '/' . $picRel) && file_put_contents($ROOT . '/' . $picRel, 'x') !== false;
    $lm = ['sat' => $picRel, 'guide' => [['ne' => 'सिधा', 'en' => 'Straight']], 'km' => 7.5, 'min' => 18];
    $tiles = 0;
    LocationMaps::$fetch = static function (string $u) use (&$tiles): ?string { $tiles++; return null; };

    // switch 1 = no row (the default): the pictures as before
    dropS('map_satellite_on');
    $h = LocationMaps::html($lm, 'en');
    check('switch 1 (no row, the default): a picture on disk is linked with its Save link', LocationMaps::satelliteOn() && $made && LocationMaps::pic($lm, 'sat') === $picRel
        && str_contains($h, '<img src="/' . $picRel . '"') && str_contains($h, 'Straight'), substr($h, 0, 160));
    Settings::set('locmap_desk_ZZQ', (string) json_encode(['sat' => $picRel]), 'string', 'locations');
    Settings::flush();
    check('switch 1: crew1\'s office-card / pickup fallback (CounterDesk::savedSatellite) shows it', CounterDesk::savedSatellite('locmap_desk_ZZQ') === $picRel);

    // switch 0: Map Wave 0, no imagery at all
    setS('map_satellite_on', false, 'bool');
    $h = LocationMaps::html($lm, 'en');
    check('switch 0: no picture, no /uploads/locations link - only the guide with km', !LocationMaps::satelliteOn() && LocationMaps::pic($lm, 'sat') === '' && !str_contains($h, '/uploads/locations/')
        && !str_contains($h, '<img') && str_contains($h, 'सिधा') && str_contains($h, '7.5 km'), $h);
    check('switch 0: the office-card / pickup fallback shows none', CounterDesk::savedSatellite('locmap_desk_ZZQ') === '');
    $err = '';
    try { LocationMaps::closeView(['lat' => 21.17, 'lng' => 72.83], ['ne' => '', 'en' => 'x']); } catch (RuntimeException $e) { $err = $e->getMessage(); }
    check('switch 0: a picture call refuses before any tile is asked for', str_contains($err, 'map_satellite_on = 0') && $tiles === 0, $err);
    check('switch 0: ticket desks / boarding stops make nothing, ask for nothing', str_contains(implode('', LocationMaps::buildDesks()), 'switched off')
        && str_contains(implode('', LocationMaps::buildStops()), 'switched off') && $tiles === 0);
    check('storedPictures() lists only picture names (for the deployer)', $made && in_array($picRel, LocationMaps::storedPictures(), true)
        && array_filter(LocationMaps::storedPictures(), static fn ($f): bool => preg_match(LocationMaps::PICTURE_RE, $f) !== 1) === []);
    $lmSrc = (string) file_get_contents($ROOT . '/includes/locationmaps.php');
    check('the tile download is reached only through canvas(), which checks the switch first', substr_count($lmSrc, 'self::fetchMany(') === 1
        && preg_match('/function canvas\([^)]*\): array\s*\{\s*if \(!self::satelliteOn\(\)\)/', $lmSrc) === 1
        && substr_count($lmSrc, 'sprintf(self::TILE_URL') === 1);
    $tool = (string) file_get_contents($ROOT . '/tools/build-location-maps.php');
    check('tools/build-location-maps.php: --list-old-pictures for the deployer', str_contains($tool, "'--list-old-pictures' => LocationMaps::storedPictures()"));
} catch (Throwable $e) {
    check('satellite switch section: ' . $e->getMessage() . ' @ ' . basename($e->getFile()) . ':' . $e->getLine(), false);
} finally {
    LocationMaps::$fetch = null;
    if ($made) { @unlink($ROOT . '/' . $picRel); }
    Database::run("DELETE FROM settings WHERE skey = 'locmap_desk_ZZQ'");
    restoreSettings();
}
$beta = (string) file_get_contents($ROOT . '/navigate-beta.html');
check('navigate-beta.html is a noindex redirect stub to /navigate.html', strlen($beta) < 2000 && str_contains($beta, 'noindex') && str_contains($beta, "location.replace('/navigate.html'"));
check('assets/nav/beta/ is gone from the repo', !is_dir($ROOT . '/assets/nav/beta') || glob($ROOT . '/assets/nav/beta/*') === []);
$sec = (string) file_get_contents($ROOT . '/includes/security.php');
check('CSP connect-src keeps self + the zoomed-out tiles host only for maps', str_contains($sec, "connect-src 'self' https://tiles.openfreemap.org")
    && !preg_match('/connect-src[^;]*(s3\.amazonaws|met\.no|komoot|overpass)/s', $sec));
$sw = (string) file_get_contents($ROOT . '/sw.js');
check('service worker: no topo host; the imagery host only on its map_satellite_on line; the places cache keeps its name while the pictures are linked (switch 1)',
    substr_count($sw, 'arcgisonline') === 1 && !str_contains($sw, 'opentopomap') && str_contains($sw, "PLACES_CACHE = 'shg-places-v1'"));

/* =====================================================================
 *  10. Part 2 (front end): what the rider and the office now see
 * ===================================================================== */
echo "\n-- 10. part 2: navigator, small maps, search, weather, where-am-I --\n";
$src = static fn (string $rel): string => (string) @file_get_contents($ROOT . '/' . $rel);
$nav = $src('navigate.html');
$grab = static function (string $s, string $from, string $to): string {
    $a = strpos($s, $from);
    if ($a === false) { return ''; }
    $b = strpos($s, $to, $a + strlen($from));
    return $b === false ? '' : substr($s, $a, $b - $a);
};
$node = null;
$nodeV = @shell_exec('node --version 2>' . (PHP_OS_FAMILY === 'Windows' ? 'NUL' : '/dev/null'));
if (is_string($nodeV) && preg_match('/^v(\d+)\./', trim($nodeV), $m) === 1 && (int) $m[1] >= 16) { $node = 'node'; }
$tmp = sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'shg-map0-' . getmypid();
@mkdir($tmp, 0700, true);
/* run a node script; it prints one JSON line */
$js = static function (string $label, string $code) use ($node, $tmp): ?array {
    if ($node === null) { info("$label: skipped (node is not installed)"); return null; }
    $f = $tmp . DIRECTORY_SEPARATOR . preg_replace('/[^a-z0-9]+/i', '-', $label) . '.js';
    file_put_contents($f, $code);
    $p = proc_open([$node, $f], [0 => ['pipe', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes);
    if (!is_resource($p)) { check("$label: node started", false); return null; }
    fclose($pipes[0]);
    $o = (string) stream_get_contents($pipes[1]); $e = (string) stream_get_contents($pipes[2]);
    fclose($pipes[1]); fclose($pipes[2]); $rc = proc_close($p);
    $j = json_decode(trim((string) strrchr("\n" . trim($o), "\n")), true);
    if ($rc !== 0 || !is_array($j)) { check("$label: harness ran", false, substr(trim($e . ' ' . $o), 0, 300)); return null; }
    return $j;
};
$q = static fn (string $s): string => json_encode($s, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);

/* #34 fake traffic */
$grad = $grab($nav, 'function gradExpr(', "\nfunction addOverlays(");
check('#34 gradExpr found', $grad !== '');
check('#34 no invented traffic colours or "live traffic" words in the navigator', !preg_match('/#F59E0B|#EF4444/i', $grad)
    && stripos($nav, 'live traffic') === false && str_contains($grad, "'step', ['line-progress']"));
$r = $grad !== '' ? $js('gradExpr', "var DONE_COLOR='#7D879A',S={mode:'car'},MODES={car:{color:'#4A9EFF'}};function clamp(v,a,b){return Math.max(a,Math.min(b,v));}\n"
    . $grad . "\nconsole.log(JSON.stringify({a:gradExpr(0,'#123456'),b:gradExpr(0.5,'#123456'),c:gradExpr(1,'#123456')}));") : null;
if ($r !== null) {
    check('#34 route = one plain colour; grey only for the driven part', $r['a'] === ['step', ['line-progress'], '#7D879A', 0.000001, '#123456']
        && $r['b'][3] === 0.5 && $r['b'][4] === '#123456' && $r['c'][3] < 1, json_encode($r));
}

/* #96 lighter navigator */
check('#96 terrain OFF by default (new key, old "on" taps reset once)', str_contains($nav, "terrain: LS.get('shg:nm:terrain2', false) === true")
    && !str_contains($nav, "'shg:nm:terrain'"));
$c3d = $grab($nav, "\$('#c3d').onclick = function () {", "\$('#cLayers').onclick");
check('#96 the 3D button tilts + buildings only; terrain stays the rider\'s own switch', $c3d !== '' && !str_contains($c3d, 'S.terrain = true')
    && str_contains($nav, "id=\"tgTerrain\""));
check('#96 one elevation source for hillshade and terrain (no second download)', !str_contains($nav, "'dem-hs'") && str_contains($nav, "type: 'hillshade', source: 'dem'"));
check('#96 3D buildings only zoomed in (z15) and never from the style\'s own always-on extrusion', str_contains($nav, "'source-layer': 'building', minzoom: 15")
    && str_contains($nav, "return l.type !== 'fill-extrusion'") && !str_contains($nav, "'building-3d'"));
check('#96 backup MapLibre copy is 4.7.1 (JS and CSS)', str_contains($nav, 'maplibre-gl/4.7.1/maplibre-gl.min.js') && str_contains($nav, 'maplibre-gl/4.7.1/maplibre-gl.min.css')
    && !str_contains($nav, '4.5.0'));

/* #93 navigator: own services only, clear Nepali message when one is down */
/* owner decision pending - map_satellite_on: Satellite / Hybrid exactly as before with 1, gone with 0 */
check('#93 map_satellite_on: the map types, the voice command and the help follow SAT.on; the switch comes from nav-offices',
    str_contains($nav, "var SAT = { on: LS.get('shg:nm:satOn', true) !== false };")
    && str_contains($nav, ".concat(SAT.on ? [['sat', 'Satellite', 't-sat'], ['hyb', 'Hybrid', 't-hyb']] : [])")
    && str_contains($nav, ".concat(SAT.on ? [['sat', 'Satellite'], ['hyb', 'Hybrid']] : [])")
    && str_contains($nav, "case 'sat': case 'hyb': if (!SAT.on) return say('noSat'); setStyle(k); return say(k, see);")
    && str_contains($nav, "noSat: aiL3(") && str_contains($nav, "{ k: 'sat', re: /satell?ite")
    && str_contains($nav, "if (j && typeof j.satellite === 'boolean') satApply(j.satellite);")
    && str_contains($nav, "return !SAT.on && satType(p) ? 'light' : p;"));
check('#93 map_satellite_on at boot: a rider on Satellite / Hybrid waits for the switch before the map is drawn (no Esri tile before a 0)',
    str_contains($nav, "if (satType(S.stylePref)) await cfgP.catch(function () {});") && !str_contains($nav, 'Promise.race([cfgP'));
$satJs = $grab($nav, 'var SAT = {', "\nvar S = {");
$effJs = $grab($nav, 'function effStyle(', "\nS.styleKey = effStyle");
$sfJs = $grab($nav, 'function styleFor(', "\n/* one short line");
$helpJs = $grab($nav, 'function satHelp(', "\nfunction aiT(");
check('#93 map_satellite_on harness parts found', $satJs !== '' && $effJs !== '' && $sfJs !== '' && $helpJs !== '');
$r = ($satJs !== '' && $effJs !== '' && $sfJs !== '' && $helpJs !== '') ? $js('satellite-switch', "var store={};var LS={get:function(k,d){return k in store?store[k]:d;},set:function(k,v){store[k]=v;}};\n"
    . $satJs . "\nvar S={own:{day:{name:'day',layers:[]},night:{name:'night',sources:{openmaptiles:{}},layers:[{id:'road',type:'line','source-layer':'transportation',paint:{}}]}},me:null,map:null};\n"
    . "function navdUrl(p){return 'https://own'+p;} function blankStyle(k){return {name:'blank-'+k};} function sunUp(){return true;}\n"
    . $effJs . "\n" . $sfJs . "\n" . $helpJs . "\n"
    . "var o={};var esri=function(st){return JSON.stringify(st).indexOf('server.arcgisonline.com')>=0;};\n"
    . "o.dflt=SAT.on; o.onEff=[effStyle('sat'),effStyle('hyb'),effStyle('light')]; o.onSat=esri(styleFor('sat')); o.onHyb=esri(styleFor('hyb'))&&styleFor('hyb').layers.length===2;\n"
    . "o.onHelp=satHelp('\"night map\",\"zoom in\"');\n"
    . "SAT.on=false; o.offEff=[effStyle('sat'),effStyle('hyb'),effStyle('dark')]; o.offSat=styleFor('sat').name; o.offHyb=styleFor('hyb').name; o.offAny=esri(styleFor('sat'))||esri(styleFor('hyb'));\n"
    . "o.offHelp=satHelp('\"night map\",\"zoom in\"');\n"
    . "store['shg:nm:satOn']=false; eval(" . $q($satJs) . "); o.remembered=SAT.on;\n"
    . "console.log(JSON.stringify(o));") : null;
if ($r !== null) {
    check('#93 switch 1 (never read = ON): Satellite = Esri imagery, Hybrid = imagery + our roads, as before', $r['dflt'] === true && $r['onEff'] === ['sat', 'hyb', 'light']
        && $r['onSat'] === true && $r['onHyb'] === true && $r['onHelp'] === '"satellite map", "zoom in"', json_encode($r));
    check('#93 switch 0: a saved Satellite / Hybrid shows Day (our map), never the imagery; the help names the night map', $r['offEff'] === ['light', 'light', 'dark']
        && $r['offSat'] === 'day' && $r['offHyb'] === 'day' && $r['offAny'] === false && $r['offHelp'] === '"night map","zoom in"', json_encode($r));
    check('#93 the last switch answer is remembered on the phone (no imagery at boot once it said 0)', $r['remembered'] === false);
}
check('#93 navigator: no CARTO backup - our style or a plain built-in map + Nepali note', str_contains($nav, 'function blankStyle(') && str_contains($nav, 'function mapDownNote(')
    && str_contains($nav, 'नक्सा अहिले खुलेन') && str_contains($nav, 'function retryOwnStyle('));
$navCredit = preg_match("/^var MAP_CREDIT = '([^']+)';/m", $nav, $mm) === 1 ? $mm[1] : '';
$ownCredit = preg_match("/var CREDIT = '([^']+)'\s*\n\s*\+ '([^']+)';/", $src('assets/nav/own-style.js'), $mm) === 1 ? $mm[1] . $mm[2] : '';
check('#93 navigator: the linked OpenMapTiles + OpenStreetMap credit always on the map (= own-style.js)', $navCredit !== '' && $navCredit === $ownCredit
    && str_contains($navCredit, 'href="https://openmaptiles.org/"') && str_contains($navCredit, 'href="https://www.openstreetmap.org/copyright"')
    && str_contains($nav, 'customAttribution: MAP_CREDIT') && str_contains($nav, "s.attribution = (meta && meta.fallbackTiles ? OFM_CREDIT + ' ' : '') + MAP_CREDIT;"), $navCredit);
check('#93 navigator: wide search = our own index (no public geocoder)', str_contains($nav, 'function wideSearch(') && !str_contains($nav, 'function nominatim(')
    && str_contains($nav, 'खोज सर्भरले अहिले जवाफ दिएन'));
$rf = $grab($nav, 'async function routeFetch(', "\nfunction normalize(");
check('#93 routeFetch + engineDownText found', $rf !== '' && str_contains($rf, 'function engineDownText('));
$r = $rf !== '' ? $js('routeFetch', "var MODES={car:{costing:'auto'}},ROUTE_API='/api/nav-route.php?json=',S={lang:'ne'},calls=[],mode=0;\n"
    . "function LX(n,h,e){return n;} function busy(){} function costingOpts(){return null;} function normalize(j){return j.routes;}\n"
    . "function fetchT(u){calls.push(u); if(mode===0) return Promise.reject(new Error('offline'));\n"
    . " var st=mode===1?503:mode===2?400:200, body=mode===1?{error:'The route engine is not answering.'}:mode===2?{code:'NoRoute',message:'No path could be found'}:{code:'Ok',routes:[1]};\n"
    . " return Promise.resolve({ok:st===200,status:st,headers:{get:function(){return 'own';}},json:function(){return Promise.resolve(body);}});}\n"
    . $rf . "\n(async function(){var a={lat:21.17,lng:72.83},b={lat:28.05,lng:81.62},out={};\n"
    . " for (mode=0;mode<4;mode++){ try{ var r=await routeFetch('car',a,b,{}); out['m'+mode]={ok:r.src}; }catch(e){ out['m'+mode]={engine:!!e.engine,msg:e.message}; } }\n"
    . " out.calls=calls; out.down=engineDownText(); console.log(JSON.stringify(out));})();") : null;
if ($r !== null) {
    check('#93 route engine unreachable or 5xx = "engine down" (no OSRM asked)', $r['m0'] === ['engine' => true, 'msg' => 'engine'] && $r['m1'] === ['engine' => true, 'msg' => 'engine']
        && count($r['calls']) === 4 && array_filter($r['calls'], static fn ($u) => !str_starts_with($u, '/api/nav-route.php')) === [], json_encode($r));
    check('#93 a real "no route" stays a no-route answer; Ok routes come back', $r['m2'] === ['engine' => false, 'msg' => 'No route'] && $r['m3'] === ['ok' => 'own']);
    check('#93 the engine-down words are Nepali first', ($r['down'][0] ?? '') === 'बाटो सर्भरले अहिले जवाफ दिएन');
}

/* own-style.js: the one style loader of the small maps */
$own = $src('assets/nav/own-style.js');
check('own-style.js exists', $own !== '');
$harness = "global.window=global;global.location={origin:'https://shg.test',hostname:'shg.test'};var proto=null,reqs=[],down=false,ownTiles=true,html=false;\n"
    . "global.maplibregl={addProtocol:function(n,fn){proto={n:n,fn:fn};}};global.AbortController=function(){this.signal={};this.abort=function(){};};\n"
    . "var META={coverage:[[71,10,88,28]],fallbackTiles:'https://planet.example/{z}/{x}/{y}.pbf'};\n"
    . "var STYLE={version:8,glyphs:'/navdata/fonts/{fontstack}/{range}.pbf',sprite:'/navdata/sprites/ofm',sources:{openmaptiles:{type:'vector',url:'/navdata/tiles.json',attribution:'© OpenStreetMap contributors · SHARI NAV',maxzoom:14}},\n"
    . " layers:[{id:'background',type:'background'},{id:'building-3d',type:'fill-extrusion',source:'openmaptiles'}]};\n"
    . "function J(v){return Promise.resolve({ok:true,status:200,json:function(){return Promise.resolve(v);}});}\n"
    . "function HTML(){return Promise.resolve({ok:true,status:200,json:function(){return Promise.reject(new SyntaxError('Unexpected token <'));}});}\n"
    . "global.fetch=function(u){u=String(u);reqs.push(u); if(down) return Promise.reject(new Error('down'));\n"
    . " var rel=u.charAt(0)==='/'; if(html&&rel) return HTML();\n"
    . " if(/\\/navdata\\/meta\\.json$/.test(u)) return J(META);\n"
    . " if(/\\/navdata\\/style\\/(day|night)\\.json$/.test(u)) return J(STYLE);\n"
    . " if(/\\/navdata\\/tiles\\//.test(u)&&!ownTiles) return Promise.resolve({ok:false,status:502});\n"
    . " if(/\\.pbf$/.test(u)) return Promise.resolve({ok:true,status:200,arrayBuffer:function(){return Promise.resolve(new ArrayBuffer(3));}});\n"
    . " return Promise.resolve({ok:false,status:404});};\n"
    . "var SRC=require('fs').readFileSync(" . $q($ROOT . '/assets/nav/own-style.js') . ",'utf8'); eval(SRC);\n"
    . "var z=10,n=1<<z,lng=77.5,lat=23*Math.PI/180,X=Math.floor((lng+180)/360*n),Y=Math.floor((1-Math.log(Math.tan(lat)+1/Math.cos(lat))/Math.PI)/2*n);\n"
    . "(async function(){var out={}; var st=await SHGOwnStyle.load(false);\n"
    . " out.glyphs=st.glyphs; out.sprite=st.sprite; out.tiles=st.sources.openmaptiles.tiles; out.attr=st.sources.openmaptiles.attribution; out.url=st.sources.openmaptiles.url||null;\n"
    . " out.types=st.layers.map(function(l){return l.type;}); out.proto=proto&&proto.n;\n"
    . " reqs=[]; var d5=await proto.fn({url:'shgo://5/22/13'},null); out.z5=reqs; reqs=[]; var d10=await proto.fn({url:'shgo://10/'+X+'/'+Y},null); out.z10=reqs;\n"
    . " out.bytes=[d5.data.byteLength,d10.data.byteLength]; out.blank=SHGOwnStyle.blank(true); out.credit=SHGOwnStyle.credit;\n"
    . " ownTiles=false; reqs=[]; var dd=await proto.fn({url:'shgo://10/'+X+'/'+Y},null); out.ownDown={reqs:reqs,bytes:dd.data.byteLength}; ownTiles=true;\n"
    . " delete global.SHGOwnStyle; html=true; eval(SRC); reqs=[]; out.htmlHere=await SHGOwnStyle.load(false); out.htmlHereReqs=reqs;\n"
    . " delete global.SHGOwnStyle; global.location={origin:'https://shreehariglobal.network',hostname:'shreehariglobal.network'}; eval(SRC); reqs=[];\n"
    . " var sn=await SHGOwnStyle.load(false); out.net={glyphs:sn&&sn.glyphs,reqs:reqs.slice()}; html=false;\n"
    . " delete global.SHGOwnStyle; global.location={origin:'https://shg.test',hostname:'shg.test'}; down=true; eval(SRC); reqs=[]; out.down=await SHGOwnStyle.load(true); out.downReqs=reqs; out.downText=SHGOwnStyle.downText;\n"
    . " console.log(JSON.stringify(out));})();";
$r = $own !== '' ? $js('own-style', $harness) : null;
if ($r !== null) {
    check('own style: glyphs, sprite absolute on our origin; tiles through shgo://', $r['glyphs'] === 'https://shg.test/navdata/fonts/{fontstack}/{range}.pbf'
        && $r['sprite'] === 'https://shg.test/navdata/sprites/ofm' && $r['tiles'] === ['shgo://{z}/{x}/{y}'] && $r['proto'] === 'shgo' && $r['url'] === null, json_encode($r));
    check('own style: the always-on 3D extrusion is dropped (flat small maps)', $r['types'] === ['background']);
    check('own style: zoomed out (z5) = the planet tile only; inside our coverage (z10) = OUR tile only', $r['z5'] === ['https://planet.example/5/22/13.pbf']
        && count($r['z10']) === 1 && str_starts_with($r['z10'][0], 'https://shg.test/navdata/tiles/10/') && $r['bytes'] === [3, 3]);
    check('own style (review nit): our tile in our coverage does not come = empty, the public planet server is NOT asked instead',
        count($r['ownDown']['reqs']) === 1 && str_starts_with($r['ownDown']['reqs'][0], 'https://shg.test/navdata/tiles/10/') && $r['ownDown']['bytes'] === 0, json_encode($r['ownDown']));
    check('own style (review fix): the tile source credits OpenFreeMap (planet tile in use) + OpenMapTiles + OpenStreetMap, linked',
        str_starts_with((string) $r['attr'], '<a href="https://openfreemap.org/"') && str_ends_with((string) $r['attr'], (string) $r['credit'])
        && str_contains((string) $r['credit'], '<a href="https://openmaptiles.org/" target="_blank" rel="noopener">© OpenMapTiles</a>')
        && str_contains((string) $r['credit'], '<a href="https://www.openstreetmap.org/copyright" target="_blank" rel="noopener">© OpenStreetMap contributors</a>'), (string) $r['attr']);
    check('own style (review fix): a host answering HTML for /navdata = null on the public site (no other origin asked)',
        $r['htmlHere'] === null && array_filter($r['htmlHereReqs'], static fn ($u) => !str_starts_with($u, '/navdata/')) === [], json_encode($r['htmlHereReqs']));
    check('own style (review fix): on the staff domain (*.network) with no /navdata of its own, the public site\'s copy is read',
        $r['net']['glyphs'] === 'https://www.shreehariglobal.in/navdata/fonts/{fontstack}/{range}.pbf'
        && in_array('https://www.shreehariglobal.in/navdata/meta.json', $r['net']['reqs'], true)
        && in_array('https://www.shreehariglobal.in/navdata/style/day.json', $r['net']['reqs'], true), json_encode($r['net']));
    check('own style: our map server down = null (the page shows the plain map + Nepali line), nothing else asked',
        $r['down'] === null && array_filter($r['downReqs'], static fn ($u) => !str_starts_with($u, '/navdata/')) === []
        && str_contains((string) $r['downText'], 'नक्सा अहिले खुलेन')
        && ($r['blank']['sources'] ?? null) === [] && ($r['blank']['layers'][0]['type'] ?? '') === 'background');
}

/* navigate.html: the same rules in its own copy (registerTiles / loadOwnStyles), run in node */
$navCfg = $grab($nav, 'var MAP_CREDIT = ', "/* a reverse lookup carries a position");
$navTiles = $grab($nav, 'function tileBox(z, x, y) {', "/* Map Wave 0 (#93, 30 Nov 2026): our own /navdata style");
$navLoad = $grab($nav, 'function prepOwn(st, meta) {', "\nfunction tileBox(z, x, y) {");
$navCfg = str_replace("\r\n", "\n", $navCfg); $navTiles = str_replace("\r\n", "\n", $navTiles); $navLoad = str_replace("\r\n", "\n", $navLoad);
check('navigate.html: credit / navdata base, tile protocol and style loader found', $navCfg !== '' && $navTiles !== '' && $navLoad !== '');
$r = $navCfg !== '' && $navTiles !== '' && $navLoad !== '' ? $js('nav-tiles', "global.window=global;var R2D=180/Math.PI,OFFLINE_CACHE='x',S={},reqs=[],ownTiles=false,html=true,proto=null;\n"
    . "global.location={origin:'https://shreehariglobal.network',hostname:'shreehariglobal.network'};\n"
    . "global.maplibregl={addProtocol:function(n,fn){proto=fn;}};global.caches={open:function(){return Promise.resolve({match:function(){return Promise.resolve(null);}});}};\n"
    . "var META={coverage:[[71,10,88,28]],fallbackTiles:'https://planet.example/{z}/{x}/{y}.pbf'};\n"
    . "var STYLE={version:8,glyphs:'/navdata/fonts/{fontstack}/{range}.pbf',sprite:'/navdata/sprites/ofm',sources:{openmaptiles:{type:'vector',url:'/navdata/tiles.json'}},layers:[{id:'b',type:'fill-extrusion'},{id:'bg',type:'background'}]};\n"
    . "function J(v){return Promise.resolve({ok:true,status:200,json:function(){return Promise.resolve(v);}});}\n"
    . "global.fetch=function(u){u=String(u);reqs.push(u); if(/\\/navdata\\/tiles\\//.test(u)&&!ownTiles) return Promise.resolve({status:502});\n"
    . " return Promise.resolve({status:200,arrayBuffer:function(){return Promise.resolve(new ArrayBuffer(4));}});};\n"
    . "function fetchT(u){u=String(u);reqs.push(u); if(html&&u.charAt(0)==='/') return Promise.resolve({ok:true,status:200,json:function(){return Promise.reject(new SyntaxError('<'));}});\n"
    . " return /meta\\.json$/.test(u)?J(META):J(STYLE);}\n"
    . "function brandDay(s){return s;} function brandNight(s){return s;}\n"
    . $navCfg . "\n" . $navTiles . "\n" . $navLoad . "\n"
    . "var z=10,n=1<<z,lng=77.5,lat=23*Math.PI/180,X=Math.floor((lng+180)/360*n),Y=Math.floor((1-Math.log(Math.tan(lat)+1/Math.cos(lat))/Math.PI)/2*n);\n"
    . "(async function(){var out={}; await loadOwnStyles(); out.navd=NAVD; out.glyphs=S.own&&S.own.day.glyphs; out.attr=S.own&&S.own.day.sources.openmaptiles.attribution;\n"
    . " out.types=S.own&&S.own.day.layers.map(function(l){return l.type;});\n"
    . " reqs=[]; var d=await proto({url:'shgt://10/'+X+'/'+Y},null); out.in={reqs:reqs.slice(),bytes:d.data.byteLength};\n"
    . " reqs=[]; d=await proto({url:'shgt://5/22/13'},null); out.out={reqs:reqs.slice(),bytes:d.data.byteLength};\n"
    . " ownTiles=true; reqs=[]; d=await proto({url:'shgt://10/'+X+'/'+(Y+1)},null); out.in2={reqs:reqs.slice(),bytes:d.data.byteLength};\n"
    . " console.log(JSON.stringify(out));})();") : null;
if ($r !== null) {
    check('navigate.html on the staff domain: no /navdata there = the public site\'s copy, our style still', $r['navd'] === 'https://www.shreehariglobal.in'
        && $r['glyphs'] === 'https://www.shreehariglobal.in/navdata/fonts/{fontstack}/{range}.pbf' && $r['types'] === ['background'], json_encode($r));
    check('navigate.html: the tile source credits OpenFreeMap + OpenMapTiles + OpenStreetMap', str_contains((string) $r['attr'], 'https://openfreemap.org/')
        && str_contains((string) $r['attr'], 'https://openmaptiles.org/') && str_contains((string) $r['attr'], 'https://www.openstreetmap.org/copyright'));
    check('navigate.html (review nit): our tile in our coverage does not come = empty, no planet tile asked instead', count($r['in']['reqs']) === 1
        && str_starts_with($r['in']['reqs'][0], 'https://www.shreehariglobal.in/navdata/tiles/10/') && $r['in']['bytes'] === 0, json_encode($r['in']));
    check('navigate.html: zoomed out = the planet tile; in coverage with our server up = our tile only', $r['out']['reqs'] === ['https://planet.example/5/22/13.pbf']
        && $r['out']['bytes'] === 4 && count($r['in2']['reqs']) === 1 && $r['in2']['bytes'] === 4, json_encode([$r['out'], $r['in2']]));
}
check('service worker: an HTML answer for /navdata (a host without it) is never kept or served as a tile', str_contains($sw, "var isPage = function (r) { return /text\\/html/i.test(")
    && str_contains($sw, 'if (hit && navStatic && !isPage(hit)) return hit;') && str_contains($sw, "res.status === 200 && !isPage(res)"));
check('CSP connect-src lets the staff domain read the public /navdata copy', str_contains($src('includes/security.php'), '. "https://www.shreehariglobal.in "'));
check('deploy check tool: tools/navdata-preflight.php (read-only, every host must draw our map)', str_contains($src('tools/navdata-preflight.php'), "PHP_SAPI !== 'cli'")
    && str_contains($src('tools/navdata-preflight.php'), 'shreehariglobal.network'));

/* the five small maps: our style, the credit visible, no public style */
$pages = ['assets/js/track-map.js', 'assets/js/16-lazy.js', 'admin/map.php', 'admin/routes.php', 'assets/nav/gps-center.js'];
foreach ($pages as $p) {
    $s = $src($p);
    check("$p: our own style + the linked OpenMapTiles / OpenStreetMap credit on the map, no public style URL", str_contains($s, 'SHGOwnStyle')
        && str_contains($s, "customAttribution") && $ownCredit !== '' && str_contains($s, $ownCredit) && !str_contains($s, 'tiles.openfreemap.org/styles'));
}
check('own-style.js is loaded where those maps live', str_contains($src('track.php'), "ownStyle: '/assets/nav/own-style.js?v=")
    && str_contains($src('admin/map.php'), '<script src="/assets/nav/own-style.js?v=') && str_contains($src('admin/routes.php'), '<script src="/assets/nav/own-style.js?v=')
    && str_contains($src('admin/_gps-center-view.php'), '<script src="/assets/nav/own-style.js?v=') && str_contains($src('assets/js/16-lazy.js'), "'/assets/nav/own-style.js'"));
check('track page: the credit is no longer folded away on load', !str_contains($src('assets/js/track-map.js'), 'maplibregl-compact-show'));

/* place search (02-config.js): our index only */
$cfg = $src('assets/js/02-config.js');
$geo = $grab($cfg, '/* [MAP PRO] window.mapGeocode', '/* [MAP PRO] createLocationSearchInput');
check('02-config: no Photon / Nominatim / Google / public Valhalla code left', $geo !== ''
    && !preg_match('/googleMapsApiKey|valhallaEndpoint|function (photon|nominatim|publicGeocode|googleGeocode|loadGoogle)\b/', $cfg . $src('assets/js/13-admin-routes.js')));
$r = $geo !== '' ? $js('mapGeocode', "global.window=global;var calls=[],fail=false;global.localStorage={getItem:function(){return JSON.stringify({lat:21.17,lng:72.83});}};\n"
    . "global.fetch=function(u){calls.push(u); if(fail) return Promise.reject(new Error('x')); return Promise.resolve({ok:true,json:function(){return Promise.resolve({results:[{shortName:'Surat',lat:21.2,lng:72.8,provider:'S Hari'}]});}});};\n"
    . $geo . "\n(async function(){var a=await window.mapGeocode('sur',6); fail=true; var b=await window.mapGeocode('sur',6); console.log(JSON.stringify({a:a,b:b,calls:calls}));})();") : null;
if ($r !== null) {
    check('mapGeocode asks /api/nav-search.php only; results + the OSM credit line', $r['calls'][0] === '/api/nav-search.php?q=sur&limit=6&lat=21.1700&lng=72.8300'
        && count($r['calls']) === 2 && ($r['a']['results'][0]['shortName'] ?? '') === 'Surat' && str_contains((string) $r['a']['provider'], 'OpenStreetMap'), json_encode($r));
    check('mapGeocode: our search down = down:true (the box says so in Nepali), no other server', $r['b']['down'] === true && $r['b']['results'] === []
        && str_contains($cfg, 'खोज सर्भरले अहिले जवाफ दिएन'));
}

/* "Where am I?" (03-accounts.js): purpose first, our endpoint, nothing stored */
$acc = $src('assets/js/03-accounts.js');
$wa = $grab($acc, 'function getLightLocation()', "\n/* ================================================================\n   [JS] 4h.");
$wd = $grab($acc, 'function describeWhereAmI(onUpdate)', "\n/* ================================================================\n   [JS] 4g. DARK MODE");
$wa = str_replace("\r\n", "\n", $wa); $wd = str_replace("\r\n", "\n", $wd);
$r = $wa !== '' && $wd !== '' ? $js('where-am-i', "global.window=global;var LANG='ne',asked=0,calls=[],stored=0;\n"
    . "global.navigator={geolocation:{getCurrentPosition:function(ok){asked++;ok({coords:{latitude:21.1702,longitude:72.8311}});}}};\n"
    . "global.localStorage={setItem:function(){stored++;},getItem:function(){return null;}};global.sessionStorage=global.localStorage;\n"
    . "function haversineKm(){return 999;}\n"
    . "global.fetch=function(u,o){calls.push([u,(o&&o.method)||'GET',(o&&o.body)||'']);return Promise.resolve({ok:true,json:function(){return Promise.resolve({name:'Udhana · Surat'});}});};\n"
    . $wa . "\n" . $wd . "\n(async function(){var ups=[];describeWhereAmI(function(u){ups.push(u);}); var first=ups.slice(), a1=asked;\n"
    . " describeWhereAmI(function(u){ups.push(u);}); await new Promise(function(r){setTimeout(r,30);});\n"
    . " console.log(JSON.stringify({first:first,askedAfterFirst:a1,asked:asked,calls:calls,last:ups[ups.length-1],stored:stored}));})();") : null;
if ($r !== null) {
    check('where-am-I: the first tap only explains why (Nepali), the phone is not asked yet', ($r['first'][0]['state'] ?? '') === 'ask'
        && str_contains((string) ($r['first'][0]['text'] ?? ''), 'हाम्रो आफ्नै सर्भरमा') && $r['askedAfterFirst'] === 0, json_encode($r));
    check('where-am-I: second tap = one fix, our own endpoint at ~1 km in a POST body (not in a URL / access log), nothing stored', $r['asked'] === 1
        && $r['calls'] === [['/api/nav-search.php', 'POST', '{"city":"21.17,72.83"}']]
        && ($r['last']['text'] ?? '') === 'near Udhana · Surat' && $r['stored'] === 0);
}

/* booking place (assets/js/42-cphome.js geoPlace - in app.template.html until sp3): our endpoint, rounded */
$tpl = $src('assets/js/42-cphome.js');
$gp = $grab($tpl, 'function geoPlace(g) {', 'function geoNote()');
check('booking place name comes from our index (~100 m point in a POST body), not a public server', $gp !== ''
    && str_contains($gp, "var pt = (+g.lat).toFixed(3) + ',' + (+g.lng).toFixed(3);") && str_contains($gp, "method: 'POST'") && str_contains($gp, 'body: JSON.stringify({ city: pt })')
    && !str_contains($gp, '?city=') && !preg_match('/https?:/', $gp));
$posUrl = [];
foreach (['navigate.html', 'assets/js/03-accounts.js', 'app.template.html', 'assets/js/42-cphome.js', 'assets/nav/nav-guide.js', 'assets/nav/nav-more.js', 'assets/nav/nav-yatra.js'] as $p) {
    if (preg_match('/nav-search\.php\?(city|rev)=|SEARCH_API \+ \'\?rev=/', $src($p)) === 1) { $posUrl[] = $p; }
}
check('#99 no reverse lookup puts a position in a URL (navigator, where-am-I, booking place, guide, yatra, rain-on-route)', $posUrl === [], implode(', ', $posUrl));
if (preg_match('/nav-search\.php\?city=/', $src('assets/js/08-signin.js')) === 1) {
    info('assets/js/08-signin.js still asks ?city= in the URL (payment session owns that file) - GET keeps working');
}

/* ticket weather (10-track.js) */
$trk = str_replace("\r\n", "\n", $src('assets/js/10-track.js'));
$wx = $grab($trk, 'function loadDestinationWeather(b) {', "\n/* Travel checklist");
$r = $wx !== '' ? $js('ticket-weather', "var calls=[],box={removed:0,innerHTML:'',remove:function(){this.removed++;}},DAYS=3;\n"
    . "function \$(){return box;} function routeById(){return {to:'Rupaidiha'};} function bpCoords(){return {lat:27.98123,lng:81.66789};}\n"
    . "function depTimestamp(){return Date.now()+DAYS*86400000;} function parseBP(){return {name:'Rupaidiha'};} function tf(k,v){return k+':'+v.c;} function t(k){return k;}\n"
    . "function esc(s){return String(s);}\n"
    . "global.fetch=function(u){calls.push(u);return Promise.resolve({ok:true,status:200,json:function(){return Promise.resolve({ok:true,day:{date:'2026-12-03',min:9,max:22,sym:'fair_day',label:'🌤 Fair'},credit:'Weather: MET Norway'});}});};\n"
    . $wx . "\n(async function(){loadDestinationWeather({date:'2026-12-03',drop:'Rupaidiha',routeId:'r2'}); await new Promise(function(r){setTimeout(r,30);}); var a={calls:calls.slice(),html:box.innerHTML,removed:box.removed};\n"
    . " DAYS=12; calls=[]; box.removed=0; loadDestinationWeather({date:'2026-12-12',drop:'Rupaidiha',routeId:'r2'}); a.farCalls=calls; a.farRemoved=box.removed; console.log(JSON.stringify(a));})();") : null;
if ($r !== null) {
    check('ticket weather: our /api/nav-weather.php day mode (MET Norway), rounded point', $r['calls'] === ['/api/nav-weather.php?lat=27.98&lng=81.67&day=2026-12-03']
        && str_contains($r['html'], '🌤 Fair · 9–22°C') && str_contains($r['html'], 'Weather: MET Norway') && $r['removed'] === 0, json_encode($r));
    check('ticket weather: beyond MET\'s ~9 days = no box, no request', $r['farCalls'] === [] && $r['farRemoved'] === 1);
}
check('trip companion: the key-less OpenWeatherMap card is gone', !str_contains($src('assets/js/16-lazy.js'), 'TC_OWM_KEY'));
check('service worker: no outside terrain host kept on the phone', !str_contains($sw, 's3.amazonaws.com'));
foreach ((array) glob($tmp . DIRECTORY_SEPARATOR . '*') as $f) { @unlink((string) $f); }
@rmdir($tmp);

echo "\n  $PASS passed, $FAIL failed\n\n";
exit($FAIL === 0 ? 0 : 1);
