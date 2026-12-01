<?php
/**
 * =====================================================================
 *  map3-road-line-test.php - MAP-100 #26: the stored road line kept up to
 *  date on OUR engine (map3a, 2 Dec 2026).
 *
 *   stale()        none / source (not our engine) / stops (pins changed) /
 *                  snap (a stop off the line) / fresh
 *   legRouter()    one engine call per pair of stops, joined; own only
 *   autoRebuild()  fresh = nothing; shadow = audit only, line byte-identical;
 *                  write = stored + old polyline in the audit; held when a
 *                  check fails (detour, cut-off answer, rollback engine,
 *                  big length change); failed keeps the old line; busy when
 *                  another build holds the lock; an identical line keeps its
 *                  version
 *   build()        the owner's button: same result shape, lock-aware
 *   cron / admin   the nightly job's switch and options; the admin card
 *
 *  Fixture route M3R-1 (inactive) with its stops, line and audit rows is
 *  removed at the end.
 *
 *    php -c .claude/php-dev.ini tests/map3-road-line-test.php
 * =====================================================================
 */
declare(strict_types=1);
if (PHP_SAPI !== 'cli') { http_response_code(403); exit('CLI only.'); }
require_once dirname(__DIR__) . '/includes/bootstrap.php';
if (DB_NAME !== 'shari_test') { exit("refuse: DB_NAME is not shari_test\n"); }
require_once INCLUDE_PATH . '/routegeo.php';
require_once INCLUDE_PATH . '/navengine.php';

$PASS = 0; $FAIL = 0;
function check(string $l, bool $ok, string $extra = ''): void {
    global $PASS, $FAIL;
    if ($ok) { $PASS++; echo "  \033[32mPASS\033[0m  $l\n"; }
    else     { $FAIL++; echo "  \033[31mFAIL\033[0m  $l" . ($extra !== '' ? " — $extra" : '') . "\n"; }
}
$root = dirname(__DIR__);
$src  = static fn(string $f): string => (string) @file_get_contents($root . '/' . $f);

/** A test router: straight steps between the stops (x $detour sideways bulge), our engine unless told. */
function m3rRouter(float $detour = 0.0, string $source = 'valhalla:own', float $kmScale = 1.0): callable {
    return static function (array $st) use ($detour, $source, $kmScale): array {
        $pts = [[$st[0]['lat'], $st[0]['lng']]];
        for ($i = 1, $n = count($st); $i < $n; $i++) {
            for ($k = 1; $k <= 20; $k++) {
                $t = $k / 20;
                $bulge = $detour * sin(M_PI * $t);
                $pts[] = [$st[$i - 1]['lat'] + $t * ($st[$i]['lat'] - $st[$i - 1]['lat']) + $bulge, $st[$i - 1]['lng'] + $t * ($st[$i]['lng'] - $st[$i - 1]['lng'])];
            }
        }
        $km = 0.0;
        for ($i = 1; $i < count($pts); $i++) { $km += EtaAlerts::haversineKm($pts[$i - 1][0], $pts[$i - 1][1], $pts[$i][0], $pts[$i][1]); }
        return ['ok' => true, 'pts' => $pts, 'source' => $source, 'error' => '', 'routerKm' => round($km * $kmScale, 2)];
    };
}

$cleanup = static function (): void {
    foreach (Database::fetchAll("SELECT id FROM routes WHERE route_code = 'M3R-1'") as $r) {
        $rid = (int) $r['id'];
        Database::run('DELETE FROM route_geometry WHERE route_id = :r', ['r' => $rid]);
        Database::run('DELETE FROM route_stops WHERE route_id = :r', ['r' => $rid]);
        Database::run("DELETE FROM audit_logs WHERE entity_type = 'route' AND entity_id = :r AND action LIKE 'route.road_line%'", ['r' => (string) $rid]);
        Database::run('DELETE FROM routes WHERE id = :r', ['r' => $rid]);
    }
};
$cleanup();
RouteGeo::$enabled = true;
RouteGeo::resetCache();
try {
    check('the map3a migration is on this database (stops_hash, router_km)', RouteGeo::hasHashColumns());
    $rid = Database::insert('routes', ['route_code' => 'M3R-1', 'from_city' => 'M3R A', 'to_city' => 'M3R D', 'dep_time' => '13:00:00', 'arr_time' => '07:00:00', 'is_active' => 0]);
    $ids = [];
    foreach ([['M3R A', 23.0, 72.6, 1], ['M3R B', 23.3, 73.2, 2], ['M3R C', 24.0, 74.0, 3]] as [$n, $la, $lo, $so]) {
        $ids[$n] = Database::insert('route_stops', ['route_id' => $rid, 'stop_type' => 'boarding', 'stop_name' => $n, 'latitude' => $la, 'longitude' => $lo, 'sort_order' => $so, 'is_active' => 1]);
    }
    Database::insert('route_stops', ['route_id' => $rid, 'stop_type' => 'drop', 'stop_name' => 'M3R D', 'latitude' => 24.8, 'longitude' => 75.0, 'sort_order' => 4, 'is_active' => 1]);
    $row = static fn(): ?array => Database::fetch('SELECT * FROM route_geometry WHERE route_id = :r', ['r' => $rid]);
    $audit = static fn(string $a): ?array => Database::fetch("SELECT * FROM audit_logs WHERE entity_type = 'route' AND entity_id = :r AND action = :a ORDER BY id DESC LIMIT 1", ['r' => (string) $rid, 'a' => $a]);

    echo "-- stale --\n";
    check('no line yet: stale (none)', RouteGeo::stale($rid) === ['stale' => true, 'why' => ['none']]);
    $b = RouteGeo::build($rid, m3rRouter());
    check('the owner\'s button builds (same result shape as before)', $b['ok'] && $b['version'] === 1 && $b['source'] === 'valhalla:own' && $b['stops'] === ['M3R A', 'M3R B', 'M3R C', 'M3R D'], json_encode($b));
    check('...and stores what it was built through', ($row()['stops_hash'] ?? '') === RouteGeo::stopsKey(RouteGeo::routerStops($rid)['stops']) && (float) $row()['router_km'] > 0);
    check('built on our engine through today\'s stops: fresh', RouteGeo::stale($rid) === ['stale' => false, 'why' => []]);
    Database::run("UPDATE route_geometry SET source = 'valhalla:public' WHERE route_id = :r", ['r' => $rid]);
    RouteGeo::resetCache();
    check('built by the public server (the 20 Oct lines): stale (source)', RouteGeo::stale($rid)['why'] === ['source']);
    Database::run("UPDATE route_geometry SET source = 'valhalla:own' WHERE route_id = :r", ['r' => $rid]);
    Database::update('route_stops', ['latitude' => 23.30005], 'id = :i', ['i' => $ids['M3R B']]);   // ~5 m
    RouteGeo::resetCache();
    check('a pin moved a few metres: stale (stops), not snap', RouteGeo::stale($rid)['why'] === ['stops']);
    Database::update('route_stops', ['latitude' => 23.35], 'id = :i', ['i' => $ids['M3R B']]);   // ~5.5 km off the line
    RouteGeo::resetCache();
    $st = RouteGeo::stale($rid);
    check('a pin moved 5 km: stale (stops + snap) - and the ETAs fall back to straight lines (no road)', $st['why'] === ['stops', 'snap'] && !isset(EtaAlerts::routeLine($rid)['road']), json_encode($st));

    echo "-- nightly: shadow / write --\n";
    $before = $row();
    $r = RouteGeo::autoRebuild($rid, false, false, m3rRouter());
    RouteGeo::resetCache();
    check('shadow: checks pass, nothing stored, audited', $r['status'] === 'shadow' && $row()['polyline6'] === $before['polyline6'] && (int) $row()['version'] === 1 && $audit('route.road_line.shadow') !== null, json_encode($r));
    $r = RouteGeo::autoRebuild($rid, true, false, m3rRouter());
    RouteGeo::resetCache();
    $a = $audit('route.road_line.auto');
    $old = $a !== null ? json_decode((string) $a['old_value'], true) : null;
    check('write: stored as v2 through today\'s stops, fresh again', $r['status'] === 'built' && (int) $row()['version'] === 2 && RouteGeo::stale($rid)['stale'] === false, json_encode($r));
    check('...the audit keeps the OLD polyline for rollback', is_array($old) && ($old['polyline6'] ?? '') === $before['polyline6'] && (int) $old['version'] === 1);
    check('...and the ETAs use the road again', isset(EtaAlerts::routeLine($rid)['road']));
    check('a fresh line: the nightly job does nothing', RouteGeo::autoRebuild($rid, true, false, m3rRouter())['status'] === 'fresh');
    $v = (int) $row()['version'];
    $r = RouteGeo::autoRebuild($rid, true, true, m3rRouter());
    RouteGeo::resetCache();
    check('forced, the identical line keeps its version (no phone downloads it again)', $r['status'] === 'built' && (int) $row()['version'] === $v, json_encode($r));

    echo "-- nightly: held / failed / busy --\n";
    $keep = $row();
    $same = static fn(): bool => ($row()['polyline6'] ?? '') === $keep['polyline6'] && (int) $row()['version'] === (int) $keep['version'];
    $r = RouteGeo::autoRebuild($rid, true, true, m3rRouter(0.0, 'valhalla:fallback'));
    check('the rollback engine\'s line is never stored by the nightly job', $r['status'] === 'held' && $same() && str_contains(implode(' ', $r['why']), 'own engine'), json_encode($r));
    $r = RouteGeo::autoRebuild($rid, true, true, m3rRouter(0.0, 'valhalla:own', 1.2));
    check('a cut-off / wrong answer (line km != engine km) is held', $r['status'] === 'held' && $same() && str_contains(implode(' ', $r['why']), 'engine'), json_encode($r));
    $r = RouteGeo::autoRebuild($rid, true, true, m3rRouter(0.3));
    check('the same stops but a line 5 %+ longer is held', $r['status'] === 'held' && $same() && str_contains(implode(' ', $r['why']), 'same stops'), json_encode($r));
    $r = RouteGeo::autoRebuild($rid, true, true, static fn(array $st): array => ['ok' => false, 'pts' => [], 'source' => 'valhalla:own', 'error' => 'the route engine said: HTTP 0', 'routerKm' => null]);
    check('our engine down: failed, the old line stays', $r['status'] === 'failed' && $same() && $audit('route.road_line.failed') !== null);
    $pdo2 = new PDO('mysql:host=' . DB_HOST . ';dbname=' . DB_NAME . ';charset=utf8mb4', DB_USER, DB_PASS);
    $pdo2->query("SELECT GET_LOCK('shg_road_line', 0)")->fetchColumn();
    $r = RouteGeo::autoRebuild($rid, true, true, m3rRouter());
    $b2 = RouteGeo::build($rid, m3rRouter());
    $pdo2->query("SELECT RELEASE_LOCK('shg_road_line')")->fetchColumn();
    $pdo2 = null;
    check('another build holds the engine: busy, nothing stored (nightly and the button)', $r['status'] === 'busy' && !$b2['ok'] && str_contains((string) $b2['error'], 'another road-line build') && $same());
    $acc = RouteGeo::accept(['length_m' => 100000], ['source' => 'valhalla:own', 'len_m' => 125000, 'routerKm' => 125.0, 'straightKm' => 100.0, 'maxOffKm' => 0.2], true);
    check('stops changed: up to 30 % longer is fine (a new pickup on the way)', $acc['ok'] && $acc['dPct'] === 25.0, json_encode($acc));
    $acc = RouteGeo::accept(null, ['source' => 'valhalla:own', 'len_m' => 250000, 'routerKm' => 250.0, 'straightKm' => 100.0, 'maxOffKm' => 0.2], true);
    check('a road 2.5 x the straight line is held', !$acc['ok']);
    $acc = RouteGeo::accept(null, ['source' => 'valhalla:own', 'len_m' => 145000, 'routerKm' => 145.0, 'straightKm' => 100.0, 'maxOffKm' => 2.0], true);
    check('a stop 2 km off the road is held for a person to look at', !$acc['ok']);

    echo "-- leg router --\n";
    $calls = [];
    NavEngine::$transport = static function (string $m, string $url, ?string $body) use (&$calls): array {
        $q = json_decode((string) $body, true);
        $calls[] = count($q['locations']);
        $a = $q['locations'][0]; $z = $q['locations'][1];
        return [200, (string) json_encode(['trip' => ['legs' => [['shape' => RouteGeo::encode([[$a['lat'], $a['lon']], [$z['lat'], $z['lon']]])]], 'summary' => ['length' => 10.0]]])];
    };
    $lr = RouteGeo::legRouter([['lat' => 23.0, 'lng' => 72.6], ['lat' => 23.3, 'lng' => 73.2], ['lat' => 24.0, 'lng' => 74.0]]);
    check('one engine call per pair of stops, two locations each, joined without a doubled point', $calls === [2, 2] && $lr['ok'] && count($lr['pts']) === 3 && $lr['routerKm'] === 20.0 && $lr['source'] === 'valhalla:own', json_encode([$calls, $lr['routerKm'] ?? null]));
    NavEngine::$transport = static fn(): array => [0, ''];
    $lr = RouteGeo::legRouter([['lat' => 23.0, 'lng' => 72.6], ['lat' => 23.3, 'lng' => 73.2]]);
    check('a leg our engine does not answer: no line', !$lr['ok'] && str_contains($lr['error'], 'leg 1 of 1'));
    NavEngine::$transport = null;

    echo "-- cron / admin --\n";
    $cron = $src('cron/road-line.php');
    check('nightly job: one at a time, a time budget, the write switch (default on), --dry / --force / --route', str_contains($cron, "flock(\$lock, LOCK_EX | LOCK_NB)")
        && str_contains($cron, '$deadline = time() + 300;') && str_contains($cron, "Settings::getBool('road_line_auto_on', true)") && str_contains($cron, "--dry") && str_contains($cron, 'RouteGeo::autoRebuild($rid, $write, $force)'));
    check('the health heartbeat expects it once a day', str_contains($src('cron/health-heartbeat.php'), "'road-line.php'       => ['every' => 1440"));
    check('the admin card says when a line is out of date and what the nightly job did', str_contains($src('admin/map.php'), 'RouteGeo::stale((int) $r[\'id\'])') && str_contains($src('admin/map.php'), "action LIKE 'route.road_line.%'"));
    check('no public route server in the road-line code', !preg_match('/valhalla1\.openstreetmap|openstreetmap\.de|router\.project-osrm/i', $src('includes/routegeo.php') . $cron));
} catch (Throwable $e) {
    check('no exception', false, get_class($e) . ': ' . $e->getMessage() . ' @ ' . basename($e->getFile()) . ':' . $e->getLine());
} finally {
    NavEngine::$transport = null;
    $cleanup();
    RouteGeo::resetCache();
}
echo "\n  $PASS passed, $FAIL failed\n";
exit($FAIL > 0 ? 1 : 0);
