<?php
/**
 * =====================================================================
 *  includes/routegeo.php — the road line of a route (20 Oct 2026,
 *  live tracking phase 2).
 *
 *  Until today "how far is the bus from Vadodara" was measured on a
 *  straight line from stop to stop x ROAD_FACTOR. This file keeps ONE
 *  real road line per route (table route_geometry, migration
 *  database/upgrade-2026-10-route-geometry.sql):
 *
 *    build()   asks OUR Valhalla (includes/navengine.php; since Map Wave 0
 *              no public server) for the road through the route's stops that
 *              HAVE coordinates, in travel order - one leg per pair of stops
 *              (map3), so the one-thread engine is never held for long -
 *              simplifies it to ~15 m and stores it as an encoded polyline.
 *              Each rebuild bumps version (an identical line does not).
 *    stale() / autoRebuild()   map3 (#26, 2 Dec 2026): is the stored line out
 *              of date (built elsewhere, stops changed, a stop off it)? The
 *              nightly cron/road-line.php rebuilds it on our engine, keeps a
 *              new line only when it passes accept()'s checks, and audits the
 *              old polyline for rollback. One build at a time (GET_LOCK).
 *    load()    the stored line, decoded, with the running km at every point.
 *    locate()  where a GPS fix lies along that line: {km, off}.
 *
 *  Never invents a coordinate: a stop without one is left out (and named
 *  in the result), and the router decides the road between the stops it
 *  was given. A stop that ends up far from the road (STOP_SNAP_KM) makes
 *  the build fail rather than store a line that does not pass it.
 *
 *  Readers (EtaAlerts::routeLine, track.php, api/track-map.php) treat a
 *  missing table or row as "no road line" and use the old line of stops.
 * ===================================================================== */

declare(strict_types=1);

if (!defined('SHG_APP')) {
    http_response_code(403);
    exit('Forbidden');
}

require_once __DIR__ . '/etaalerts.php';

final class RouteGeo
{
    /** Douglas-Peucker tolerance for the stored line. */
    public const TOLERANCE_M = 15.0;
    /** A stop further than this from the routed road = refuse the line. */
    public const STOP_SNAP_KM = 3.0;

    /** Tests of the old stop-line path switch the road line off. */
    public static bool $enabled = true;

    private static ?bool $available = null;
    /** @var array<int, array<string,mixed>|null> */
    private static array $cache = [];

    /** Is the migration on this database? A missing table never breaks a page. */
    public static function available(): bool
    {
        if (self::$available === null) {
            try {
                Database::fetch('SELECT route_id, version FROM route_geometry LIMIT 1');
                self::$available = true;
            } catch (Throwable $e) {
                self::$available = false;
            }
        }
        return self::$available;
    }

    /** For tests and after a build: forget what this request has read. */
    public static function resetCache(): void
    {
        self::$available = null;
        self::$cache = [];
    }

    /**
     * The stored row without the line itself (for the office list).
     *
     * @return array{route_id:int, version:int, length_m:int, source:string, built_at:string, bytes:int}|null
     */
    public static function info(int $routeId): ?array
    {
        if (!self::available()) {
            return null;
        }
        $r = Database::fetch(
            'SELECT route_id, version, length_m, source, built_at, CHAR_LENGTH(polyline6) AS bytes
               FROM route_geometry WHERE route_id = :r',
            ['r' => $routeId]
        );
        if ($r === null) {
            return null;
        }
        return ['route_id' => (int) $r['route_id'], 'version' => (int) $r['version'], 'length_m' => (int) $r['length_m'],
                'source' => (string) $r['source'], 'built_at' => (string) $r['built_at'], 'bytes' => (int) $r['bytes']];
    }

    /**
     * The road line of a route, decoded, or null when none is stored (or the
     * road line is switched off for a test).
     *
     * @return array{routeId:int, version:int, length_m:int, source:string, built_at:string, polyline6:string,
     *               lat:list<float>, lng:list<float>, cum:list<float>}|null   cum = km from the first point
     */
    public static function load(int $routeId): ?array
    {
        if (!self::$enabled || !self::available()) {
            return null;
        }
        if (array_key_exists($routeId, self::$cache)) {
            return self::$cache[$routeId];
        }
        $r = Database::fetch('SELECT route_id, version, polyline6, length_m, source, built_at FROM route_geometry WHERE route_id = :r', ['r' => $routeId]);
        $out = null;
        if ($r !== null) {
            $pts = self::decode((string) $r['polyline6']);
            if (count($pts) >= 2) {
                $out = ['routeId' => $routeId, 'version' => (int) $r['version'], 'length_m' => (int) $r['length_m'],
                        'source' => (string) $r['source'], 'built_at' => (string) $r['built_at'], 'polyline6' => (string) $r['polyline6'],
                        'lat' => array_column($pts, 0), 'lng' => array_column($pts, 1), 'cum' => self::cumulativeKm($pts)];
            }
        }
        return self::$cache[$routeId] = $out;
    }

    /* ---------------------------------------------------------------
     *  Polyline (Google / Valhalla encoding, precision 6 by default)
     * ------------------------------------------------------------- */

    /** @param list<array{0:float,1:float}> $pts  [lat, lng] */
    public static function encode(array $pts, int $precision = 6): string
    {
        $f = 10 ** $precision;
        $out = '';
        $pLat = 0; $pLng = 0;
        foreach ($pts as $p) {
            $lat = (int) round($p[0] * $f);
            $lng = (int) round($p[1] * $f);
            foreach ([$lat - $pLat, $lng - $pLng] as $v) {
                $v = $v < 0 ? ~($v << 1) : ($v << 1);
                while ($v >= 0x20) {
                    $out .= chr((0x20 | ($v & 0x1f)) + 63);
                    $v >>= 5;
                }
                $out .= chr($v + 63);
            }
            $pLat = $lat; $pLng = $lng;
        }
        return $out;
    }

    /** @return list<array{0:float,1:float}>  [lat, lng] */
    public static function decode(string $s, int $precision = 6): array
    {
        $f = 10 ** $precision;
        $pts = [];
        $i = 0; $n = strlen($s); $lat = 0; $lng = 0;
        while ($i < $n) {
            $vals = [0, 0];
            for ($k = 0; $k < 2; $k++) {
                $shift = 0; $res = 0;
                do {
                    if ($i >= $n) {
                        return $pts;   // truncated string: keep what decoded cleanly
                    }
                    $b = ord($s[$i++]) - 63;
                    $res |= ($b & 0x1f) << $shift;
                    $shift += 5;
                } while ($b >= 0x20);
                $vals[$k] = ($res & 1) ? ~($res >> 1) : ($res >> 1);
            }
            $lat += $vals[0];
            $lng += $vals[1];
            $pts[] = [$lat / $f, $lng / $f];
        }
        return $pts;
    }

    /* ---------------------------------------------------------------
     *  Geometry
     * ------------------------------------------------------------- */

    /**
     * Running km from the first point.
     *
     * @param list<array{0:float,1:float}> $pts
     * @return list<float>
     */
    public static function cumulativeKm(array $pts): array
    {
        $cum = [];
        $km = 0.0;
        foreach ($pts as $i => $p) {
            if ($i > 0) {
                $km += EtaAlerts::haversineKm($pts[$i - 1][0], $pts[$i - 1][1], $p[0], $p[1]);
            }
            $cum[] = $km;
        }
        return $cum;
    }

    /**
     * Douglas-Peucker on a local flat projection (exact enough for a tolerance
     * of metres). Iterative: a 50 000-point road must not blow the stack.
     *
     * @param list<array{0:float,1:float}> $pts
     * @return list<array{0:float,1:float}>
     */
    public static function simplify(array $pts, float $tolM = self::TOLERANCE_M): array
    {
        $n = count($pts);
        if ($n < 3) {
            return $pts;
        }
        $keep = array_fill(0, $n, false);
        $keep[0] = $keep[$n - 1] = true;
        $stack = [[0, $n - 1]];
        $tol2 = $tolM * $tolM;
        while ($stack !== []) {
            [$a, $b] = array_pop($stack);
            // metres on a flat plane centred on this chord's start
            $kx = 111320.0 * cos(deg2rad($pts[$a][0]));
            $dx = ($pts[$b][1] - $pts[$a][1]) * $kx; $dy = ($pts[$b][0] - $pts[$a][0]) * 110574.0;
            $len2 = $dx * $dx + $dy * $dy;
            $best = -1.0; $idx = -1;
            for ($i = $a + 1; $i < $b; $i++) {
                $px = ($pts[$i][1] - $pts[$a][1]) * $kx; $py = ($pts[$i][0] - $pts[$a][0]) * 110574.0;
                if ($len2 > 0) {
                    $t = max(0.0, min(1.0, ($px * $dx + $py * $dy) / $len2));
                    $qx = $px - $t * $dx; $qy = $py - $t * $dy;
                } else {
                    $qx = $px; $qy = $py;
                }
                $d2 = $qx * $qx + $qy * $qy;
                if ($d2 > $best) { $best = $d2; $idx = $i; }
            }
            if ($idx > 0 && $best > $tol2) {
                $keep[$idx] = true;
                $stack[] = [$a, $idx];
                $stack[] = [$idx, $b];
            }
        }
        $out = [];
        foreach ($pts as $i => $p) {
            if ($keep[$i]) { $out[] = [round($p[0], 6), round($p[1], 6)]; }
        }
        return $out;
    }

    /**
     * Where along the road line is this point? Nearest segment on a local
     * flat projection, clamped to the segment; the distance off the line is
     * then measured properly.
     *
     * @param array{lat:list<float>, lng:list<float>, cum:list<float>} $road
     * @return array{km: float, off: float}|null
     */
    public static function locate(array $road, float $lat, float $lng): ?array
    {
        $n = count($road['lat']);
        if ($n < 2) {
            return null;
        }
        $kx = cos(deg2rad($lat));
        $L = $road['lat']; $G = $road['lng']; $C = $road['cum'];
        $best = INF; $bi = 0; $bt = 0.0;
        for ($i = 0; $i < $n - 1; $i++) {
            $ax = ($G[$i] - $lng) * $kx;          $ay = $L[$i] - $lat;
            $bx = ($G[$i + 1] - $lng) * $kx - $ax; $by = $L[$i + 1] - $lat - $ay;
            $len2 = $bx * $bx + $by * $by;
            $t = $len2 > 0 ? max(0.0, min(1.0, -($ax * $bx + $ay * $by) / $len2)) : 0.0;
            $qx = $ax + $t * $bx; $qy = $ay + $t * $by;
            $d2 = $qx * $qx + $qy * $qy;
            if ($d2 < $best) { $best = $d2; $bi = $i; $bt = $t; }
        }
        $qLat = $L[$bi] + $bt * ($L[$bi + 1] - $L[$bi]);
        $qLng = $G[$bi] + $bt * ($G[$bi + 1] - $G[$bi]);
        return ['km' => $C[$bi] + $bt * ($C[$bi + 1] - $C[$bi]),
                'off' => EtaAlerts::haversineKm($lat, $lng, $qLat, $qLng)];
    }

    /**
     * The point $km along the line (clamped to its ends).
     *
     * @param array{lat:list<float>, lng:list<float>, cum:list<float>} $road
     * @return array{lat: float, lng: float}
     */
    public static function pointAt(array $road, float $km): array
    {
        $C = $road['cum'];
        $n = count($C);
        if ($km <= 0 || $n < 2) {
            return ['lat' => $road['lat'][0], 'lng' => $road['lng'][0]];
        }
        if ($km >= $C[$n - 1]) {
            return ['lat' => $road['lat'][$n - 1], 'lng' => $road['lng'][$n - 1]];
        }
        $lo = 0; $hi = $n - 1;
        while ($hi - $lo > 1) {
            $mid = intdiv($lo + $hi, 2);
            if ($C[$mid] <= $km) { $lo = $mid; } else { $hi = $mid; }
        }
        $span = $C[$hi] - $C[$lo];
        $t = $span > 0 ? ($km - $C[$lo]) / $span : 0.0;
        return ['lat' => $road['lat'][$lo] + $t * ($road['lat'][$hi] - $road['lat'][$lo]),
                'lng' => $road['lng'][$lo] + $t * ($road['lng'][$hi] - $road['lng'][$lo])];
    }

    /* ---------------------------------------------------------------
     *  Build
     * ------------------------------------------------------------- */

    /**
     * Ask Valhalla for the road through these points (in order): our own
     * engine only (includes/navengine.php, setting nav_valhalla_url; 30 Nov
     * 2026, Map Wave 0 #93 - the public server is never asked; rollback:
     * nav_fallback_url). The source column says which engine drew the line.
     *
     * @param list<array{lat:float,lng:float}> $stops
     * @return array{ok:bool, pts:list<array{0:float,1:float}>, source:string, error:string, routerKm:?float}
     */
    public static function valhalla(array $stops, int $timeout = 30): array
    {
        require_once __DIR__ . '/navengine.php';
        $body = (string) json_encode([
            'locations'          => array_map(static fn(array $s): array => ['lat' => round((float) $s['lat'], 6), 'lon' => round((float) $s['lng'], 6), 'type' => 'break'], $stops),
            'costing'            => 'bus',
            'directions_options' => ['units' => 'kilometers'],
            'directions_type'    => 'none',
        ], JSON_UNESCAPED_SLASHES);
        [$http, $raw, $engine] = NavEngine::request('/route', $body, $timeout, [NavEngine::class, 'outsideMap']);
        $source = 'valhalla:' . $engine;
        if ($raw === '') {
            $raw = (string) json_encode(['error' => 'no answer']);
        }
        $j = json_decode($raw, true);
        $legs = $j['trip']['legs'] ?? null;
        if ($http !== 200 || !is_array($legs) || $legs === []) {
            return ['ok' => false, 'pts' => [], 'source' => $source, 'routerKm' => null,
                    'error' => 'the route engine said: ' . (string) ($j['error'] ?? ('HTTP ' . $http))];
        }
        $pts = [];
        foreach ($legs as $leg) {
            $p = self::decode((string) ($leg['shape'] ?? ''));
            if ($pts !== [] && $p !== []) {
                array_shift($p);   // each leg starts where the last one ended
            }
            array_push($pts, ...$p);
        }
        return ['ok' => count($pts) >= 2, 'pts' => $pts, 'source' => $source, 'error' => count($pts) >= 2 ? '' : 'the route engine returned no road',
                'routerKm' => isset($j['trip']['summary']['length']) ? (float) $j['trip']['summary']['length'] : null];
    }

    /**
     * map3: the same road, one leg per pair of stops (2 locations a call,
     * 20 s each), joined. Our engine serves one request at a time - a single
     * 1,900 km call held it for up to 30 s, so a driver's re-route or a
     * passenger's "way to my pickup" timed out meanwhile. Between legs others
     * get their turn. Source 'valhalla:own' only when every leg was ours.
     *
     * @param list<array{lat:float,lng:float}> $stops
     * @return array{ok:bool, pts:list<array{0:float,1:float}>, source:string, error:string, routerKm:?float}
     */
    public static function legRouter(array $stops): array
    {
        $pts = [];
        $km = 0.0;
        $own = true;
        $source = 'valhalla:own';
        for ($i = 0, $n = count($stops); $i < $n - 1; $i++) {
            $r = self::valhalla([$stops[$i], $stops[$i + 1]], 20);
            if (empty($r['ok'])) {
                return ['ok' => false, 'pts' => [], 'source' => (string) $r['source'], 'routerKm' => null,
                        'error' => (string) $r['error'] . ' (leg ' . ($i + 1) . ' of ' . ($n - 1) . ')'];
            }
            if ($r['source'] !== 'valhalla:own') {
                $own = false;
                $source = (string) $r['source'];
            }
            $p = $r['pts'];
            if ($pts !== [] && $p !== []) {
                array_shift($p);
            }
            array_push($pts, ...$p);
            $km += (float) ($r['routerKm'] ?? 0);
        }
        return ['ok' => count($pts) >= 2, 'pts' => $pts, 'source' => $own ? 'valhalla:own' : $source,
                'error' => count($pts) >= 2 ? '' : 'the route engine returned no road', 'routerKm' => round($km, 2)];
    }

    /**
     * The router's stops: the route's pinned stops in travel order (one point
     * for two pins within 50 m).
     *
     * @return array{stops: list<array<string,mixed>>, names: list<string>, missing: list<string>}
     */
    public static function routerStops(int $routeId): array
    {
        $geo   = EtaAlerts::stopLine($routeId);
        $stops = [];
        foreach ($geo['line'] as $s) {
            $last = end($stops);
            if ($last !== false && EtaAlerts::haversineKm($last['lat'], $last['lng'], $s['lat'], $s['lng']) < 0.05) {
                continue;   // the same place twice (a pickup and its landmark): one router point
            }
            $stops[] = $s;
        }
        return ['stops' => $stops, 'names' => array_map(static fn(array $s): string => $s['name'], $stops), 'missing' => $geo['missing']];
    }

    /** The fingerprint of what the line was built through (the router's own 6-decimal points, in order). */
    public static function stopsKey(array $stops): string
    {
        return sha1(implode('|', array_map(static fn(array $s): string => sprintf('%.6f,%.6f', (float) $s['lat'], (float) $s['lng']), $stops)));
    }

    private static ?bool $hashCols = null;
    /** map3 migration applied (stops_hash, router_km)? Code works without it. */
    public static function hasHashColumns(): bool
    {
        if (self::$hashCols === null) {
            try {
                Database::fetch('SELECT stops_hash, router_km FROM route_geometry LIMIT 1');
                self::$hashCols = true;
            } catch (Throwable $e) {
                self::$hashCols = false;
            }
        }
        return self::$hashCols;
    }

    /** One build at a time - the button and the nightly job share our one-thread engine. */
    private static function lock(): bool
    {
        try {
            return (int) Database::scalar("SELECT GET_LOCK('shg_road_line', 0)", [], 0) === 1;
        } catch (Throwable $e) {
            return true;   // no lock function: never block the owner's button for it
        }
    }

    private static function unlock(): void
    {
        try {
            Database::scalar("SELECT RELEASE_LOCK('shg_road_line')", [], 0);
        } catch (Throwable $e) {
        }
    }

    /**
     * A new road line for one route, NOT stored: the router's road through
     * the pinned stops, simplified, with the checks build() always made
     * (every stop on the road, in order) plus what accept() measures.
     *
     * @param callable(list<array{lat:float,lng:float}>):array|null $router test override; default legRouter()
     * @return array<string,mixed>
     */
    public static function candidate(int $routeId, ?callable $router = null): array
    {
        $rs = self::routerStops($routeId);
        $stops = $rs['stops'];
        $base = ['ok' => false, 'stops' => $rs['names'], 'missing' => $rs['missing'], 'hash' => self::stopsKey($stops)];
        if (count($stops) < 2) {
            return $base + ['error' => 'fewer than two stops of this route have coordinates'];
        }
        $r = $router !== null ? $router($stops) : self::legRouter($stops);
        if (empty($r['ok'])) {
            return $base + ['error' => (string) ($r['error'] ?? 'no road'), 'source' => (string) ($r['source'] ?? '')];
        }
        $raw  = (array) $r['pts'];
        $pts  = self::simplify($raw, self::TOLERANCE_M);
        $cum  = self::cumulativeKm($pts);
        $road = ['lat' => array_column($pts, 0), 'lng' => array_column($pts, 1), 'cum' => $cum];

        // Every stop must sit on the road, in travel order.
        $prev = -1.0;
        $maxOff = 0.0;
        $straight = 0.0;
        foreach ($stops as $i => $s) {
            $at = self::locate($road, $s['lat'], $s['lng']);
            if ($at === null || $at['off'] > self::STOP_SNAP_KM) {
                return $base + ['error' => 'stop "' . $s['name'] . '" is ' . ($at !== null ? round($at['off'], 1) : '?') . ' km from the road the router found - check its coordinates'];
            }
            if ($at['km'] + 0.5 < $prev) {
                return $base + ['error' => 'stop "' . $s['name'] . '" comes before the previous stop on the road - check the stop order'];
            }
            $prev = $at['km'];
            $maxOff = max($maxOff, $at['off']);
            if ($i > 0) {
                $straight += EtaAlerts::haversineKm($stops[$i - 1]['lat'], $stops[$i - 1]['lng'], $s['lat'], $s['lng']);
            }
        }
        $poly = self::encode($pts);
        return ['ok' => true, 'error' => '', 'pts' => count($pts), 'rawPoints' => count($raw), 'poly' => $poly,
                'len_m' => (int) round(end($cum) * 1000), 'routerKm' => isset($r['routerKm']) ? (float) $r['routerKm'] : null,
                'source' => mb_substr((string) ($r['source'] ?? 'valhalla'), 0, 40), 'maxOffKm' => round($maxOff, 3),
                'straightKm' => round($straight, 2)] + $base;
    }

    /** Store a candidate. An identical line changes no version (no phone downloads it again, no km scale shifts mid-trip). */
    public static function store(int $routeId, array $cand): int
    {
        $old = Database::fetch('SELECT version, polyline6 FROM route_geometry WHERE route_id = :r', ['r' => $routeId]);
        $now = date('Y-m-d H:i:s');
        $hash = self::hasHashColumns();
        if ($old !== null && (string) $old['polyline6'] === (string) $cand['poly']) {
            Database::run('UPDATE route_geometry SET source = :s, built_at = :t' . ($hash ? ', stops_hash = :h, router_km = :k' : '') . ' WHERE route_id = :r',
                ['s' => $cand['source'], 't' => $now, 'r' => $routeId] + ($hash ? ['h' => $cand['hash'], 'k' => $cand['routerKm']] : []));
        } else {
            Database::run(
                'INSERT INTO route_geometry (route_id, version, polyline6, length_m, source, built_at' . ($hash ? ', stops_hash, router_km' : '') . ')
                 VALUES (:r, 1, :p, :l, :s, :t' . ($hash ? ', :h, :k' : '') . ')
                 ON DUPLICATE KEY UPDATE version = version + 1, polyline6 = VALUES(polyline6), length_m = VALUES(length_m),
                                         source = VALUES(source), built_at = VALUES(built_at)' . ($hash ? ', stops_hash = VALUES(stops_hash), router_km = VALUES(router_km)' : ''),
                ['r' => $routeId, 'p' => $cand['poly'], 'l' => $cand['len_m'], 's' => $cand['source'], 't' => $now] + ($hash ? ['h' => $cand['hash'], 'k' => $cand['routerKm']] : [])
            );
        }
        self::resetCache();
        return (int) (self::info($routeId)['version'] ?? 1);
    }

    /**
     * Build and store the road line of one route (the owner's button in
     * admin/map.php; the nightly job uses autoRebuild()).
     *
     * @param callable(list<array{lat:float,lng:float}>):array|null $router  test override; default legRouter()
     * @return array{ok:bool, error?:string, version?:int, km?:float, points?:int, rawPoints?:int, stops:list<string>, missing:list<string>, source?:string}
     */
    public static function build(int $routeId, ?callable $router = null): array
    {
        if (!self::available()) {
            return ['ok' => false, 'error' => 'the route_geometry table is missing (apply database/upgrade-2026-10-route-geometry.sql)', 'stops' => [], 'missing' => []];
        }
        if (!self::lock()) {
            return ['ok' => false, 'error' => 'another road-line build is running - try again in a minute', 'stops' => [], 'missing' => []];
        }
        try {
            $c = self::candidate($routeId, $router);
            if (empty($c['ok'])) {
                return ['ok' => false, 'error' => (string) $c['error'], 'stops' => $c['stops'], 'missing' => $c['missing']];
            }
            $v = self::store($routeId, $c);
            return ['ok' => true, 'version' => $v, 'km' => round($c['len_m'] / 1000, 1),
                    'points' => $c['pts'], 'rawPoints' => $c['rawPoints'], 'bytes' => strlen($c['poly']),
                    'stops' => $c['stops'], 'missing' => $c['missing'], 'source' => $c['source']];
        } finally {
            self::unlock();
        }
    }

    /**
     * Is the stored line out of date? Reasons:
     *   none    no line yet (and at least two pinned stops)
     *   source  not built on our own engine (the 20 Oct lines came from the public server)
     *   stops   the pins it was built through changed (stops_hash; needs the map3 migration)
     *   snap    a pinned stop is off the line or out of order (EtaAlerts::routeLine then
     *           falls back to straight lines for every ETA)
     *
     * @return array{stale:bool, why:list<string>}
     */
    public static function stale(int $routeId): array
    {
        $rs = self::routerStops($routeId);
        if (count($rs['stops']) < 2 || !self::available()) {
            return ['stale' => false, 'why' => []];
        }
        $row = Database::fetch('SELECT source' . (self::hasHashColumns() ? ', stops_hash' : '') . ' FROM route_geometry WHERE route_id = :r', ['r' => $routeId]);
        if ($row === null) {
            return ['stale' => true, 'why' => ['none']];
        }
        $why = [];
        if ((string) $row['source'] !== 'valhalla:own') {
            $why[] = 'source';
        }
        if (self::hasHashColumns() && (string) ($row['stops_hash'] ?? '') !== self::stopsKey($rs['stops'])) {
            $why[] = 'stops';
        }
        $road = self::load($routeId);
        if ($road !== null) {
            $prev = -1.0;
            foreach ($rs['stops'] as $s) {
                $at = self::locate($road, $s['lat'], $s['lng']);
                if ($at === null || $at['off'] > self::STOP_SNAP_KM || $at['km'] + 0.5 < $prev) {
                    $why[] = 'snap';
                    break;
                }
                $prev = $at['km'];
            }
        }
        return ['stale' => $why !== [], 'why' => $why];
    }

    /** The nightly job's limits for a line nobody looked at (the owner's button keeps build()'s own checks). */
    public const AUTO_MAX_OFF_KM = 1.5;

    /**
     * May an automatic rebuild replace the stored line? Our engine only;
     * the stored km agree with the router's own (a cut-off answer fails);
     * the road is 1.0-2.0 x the straight stop-to-stop distance (live ~1.45);
     * every stop within AUTO_MAX_OFF_KM; against the old line at most 5 %
     * longer / shorter when the stops did not change, 30 % when they did.
     *
     * @param array<string,mixed>|null $old route_geometry row (length_m)
     * @param array<string,mixed>      $cand candidate()
     * @return array{ok:bool, why:list<string>, ratio:?float, dPct:?float}
     */
    public static function accept(?array $old, array $cand, bool $stopsChanged): array
    {
        $why = [];
        $km = (float) ($cand['len_m'] ?? 0) / 1000;
        if (($cand['source'] ?? '') !== 'valhalla:own') {
            $why[] = 'not our own engine (' . ($cand['source'] ?? '?') . ')';
        }
        $rk = isset($cand['routerKm']) && $cand['routerKm'] !== null ? (float) $cand['routerKm'] : 0.0;
        if ($rk <= 0 || abs($km - $rk) / $rk > 0.02) {
            $why[] = 'line km ' . round($km, 1) . ' vs the engine\'s ' . round($rk, 1);
        }
        $st = (float) ($cand['straightKm'] ?? 0);
        $ratio = $st > 0 ? round($km / $st, 3) : null;
        if ($ratio === null || $ratio < 0.99 || $ratio > 2.0) {   // a road is never shorter than the straight line (0.99: rounding)
            $why[] = 'road / straight = ' . ($ratio ?? '?');
        }
        if ((float) ($cand['maxOffKm'] ?? 99) > self::AUTO_MAX_OFF_KM) {
            $why[] = 'a stop is ' . $cand['maxOffKm'] . ' km from the road';
        }
        $dPct = null;
        if ($old !== null && (int) ($old['length_m'] ?? 0) > 0) {
            $dPct = round(100 * ($km * 1000 - (int) $old['length_m']) / (int) $old['length_m'], 1);
            if (abs($dPct) > ($stopsChanged ? 30.0 : 5.0)) {
                $why[] = 'length changed ' . $dPct . ' % (' . ($stopsChanged ? 'stops changed' : 'same stops') . ')';
            }
        }
        return ['ok' => $why === [], 'why' => $why, 'ratio' => $ratio, 'dPct' => $dPct];
    }

    /**
     * The nightly job for one route (cron/road-line.php): nothing when the
     * line is fresh; else a candidate on our engine, accept()'s checks, and
     * - only when $write - store(). Every outcome is audited
     * (route.road_line.auto / .shadow / .held / .failed / .busy); a stored
     * one keeps the old polyline in the audit's old_value for rollback.
     *
     * @return array{status:string, why?:list<string>, version?:int, km?:float, ms:int}
     */
    public static function autoRebuild(int $routeId, bool $write, bool $force = false, ?callable $router = null): array
    {
        $t0 = microtime(true);
        $ms = static fn(): int => (int) round((microtime(true) - $t0) * 1000);
        if (!self::available()) {
            return ['status' => 'failed', 'why' => ['no route_geometry table'], 'ms' => $ms()];
        }
        $st = self::stale($routeId);
        if (!$st['stale'] && !$force) {
            return ['status' => 'fresh', 'ms' => $ms()];
        }
        if (!self::lock()) {
            return ['status' => 'busy', 'ms' => $ms()];
        }
        try {
            $old = Database::fetch('SELECT version, polyline6, length_m, source, built_at' . (self::hasHashColumns() ? ', stops_hash' : '')
                . ' FROM route_geometry WHERE route_id = :r', ['r' => $routeId]);
            $c = self::candidate($routeId, $router);
            $info = ['stale' => $st['why'], 'stops' => $c['stops'], 'missing' => $c['missing']];
            if (empty($c['ok'])) {
                Logger::audit('route.road_line.failed', 'route', (string) $routeId, null, $info + ['error' => $c['error'], 'ms' => $ms()], 'road line (nightly)');
                return ['status' => 'failed', 'why' => [(string) $c['error']], 'ms' => $ms()];
            }
            $changed = $old === null || !isset($old['stops_hash']) || (string) $old['stops_hash'] !== (string) $c['hash'];
            $acc = self::accept($old, $c, $changed);
            $meta = $info + ['km' => round($c['len_m'] / 1000, 1), 'routerKm' => $c['routerKm'], 'ratio' => $acc['ratio'], 'dPct' => $acc['dPct'],
                             'maxOffKm' => $c['maxOffKm'], 'points' => $c['pts'], 'source' => $c['source'], 'ms' => $ms()];
            if (!$acc['ok']) {
                Logger::audit('route.road_line.held', 'route', (string) $routeId, null, $meta + ['why' => $acc['why']], 'road line (nightly)');
                return ['status' => 'held', 'why' => $acc['why'], 'km' => $meta['km'], 'ms' => $ms()];
            }
            if (!$write) {
                Logger::audit('route.road_line.shadow', 'route', (string) $routeId, null, $meta, 'road line (nightly, not stored: road_line_auto_on = 0)');
                return ['status' => 'shadow', 'km' => $meta['km'], 'ms' => $ms()];
            }
            $v = self::store($routeId, $c);
            Logger::audit('route.road_line.auto', 'route', (string) $routeId, $old, $meta + ['version' => $v], 'road line (nightly) - old_value holds the old polyline for rollback');
            return ['status' => 'built', 'version' => $v, 'km' => $meta['km'], 'ms' => $ms()];
        } finally {
            self::unlock();
        }
    }
}
