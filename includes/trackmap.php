<?php
/**
 * =====================================================================
 *  TrackMap — what the passenger's road map on track.php draws beyond
 *  the road line, the stops and the coach (Map Wave 2, 1 Dec 2026,
 *  owner: "Google Maps jasto, tyo bhanda ramro").
 *
 *   places()   the route's halts (tea / meals / fuel / rest) and the
 *              India-Nepal border, placed ON the stored road line. The
 *              office types a halt's km from the origin on ITS scale
 *              (route_halts.km_from_origin, route_stops.km_from_origin);
 *              the road line has its own km. The two are tied together
 *              by the stops that have both (office km + a pin on the
 *              road), piecewise - never by a guess. A halt without km,
 *              or a route without two such stops, is NOT drawn (counted
 *              in 'unplaced' so the page can say so).
 *   satelliteOn() may the page offer Map / Satellite / Hybrid? The ONE
 *              switch map_satellite_on (owner: "Keep satellite"). The
 *              imagery itself is named on one allow-listed line of
 *              assets/nav/own-style.js (tests/map0-wave0-test.php).
 *   walk()     the road from the passenger's own phone to THEIR pickup
 *              on our own routing engine (NavEngine, never a public
 *              server): on foot when it is near, else by road. The
 *              position is used for this one answer and never stored.
 * ===================================================================== */

declare(strict_types=1);

if (!defined('SHG_APP') && !defined('SHG_CLI')) {
    http_response_code(403);
    exit('Forbidden');
}

require_once __DIR__ . '/boarding.php';
require_once __DIR__ . '/etaalerts.php';
require_once __DIR__ . '/routegeo.php';

final class TrackMap
{
    /** A halt more than this many km outside the stops that tie the two scales is "approx" on the map. */
    public const EXTRAPOLATE_OK_KM = 30.0;

    /** On foot up to this straight-line distance (km) from the pickup; farther = by road. */
    public const WALK_MAX_KM = 3.5;

    /** A walking way longer than this (km) is asked again by road. */
    public const WALK_ROUTE_MAX_KM = 5.0;

    /** No route at all beyond this straight-line distance (km): "too far - leave in time". */
    public const ROUTE_MAX_KM = 100.0;

    /** Our engine's free-flow car minutes run short in Indian / Nepali towns (the navigator's own factor). */
    public const DRIVE_FACTOR = 1.3;

    /** A phone fix worse than this (m) is not routed: "GPS weak". */
    public const WEAK_ACC_M = 250;

    /**
     * The halts and the border of one route, on the road line.
     *
     * @param array<string,mixed>|null    $road     RouteGeo::load()
     * @param list<array<string,mixed>>   $timeline WhereIs::status()['timeline'] (halt rows carry the office km)
     * @param list<array<string,mixed>>   $stops    route_stops rows: latitude, longitude, km_from_origin, is_border, stop_name
     * @return array{places: list<array<string,mixed>>, unplaced: int, borderStops: list<array{lat:float,lng:float}>}
     */
    public static function places(?array $road, array $timeline, array $stops): array
    {
        $out = ['places' => [], 'unplaced' => 0, 'borderStops' => []];
        foreach ($stops as $s) {
            if ((int) ($s['is_border'] ?? 0) === 1 && self::hasPin($s)) {
                $out['borderStops'][] = ['lat' => round((float) $s['latitude'], 6), 'lng' => round((float) $s['longitude'], 6)];
            }
        }
        $halts = array_values(array_filter($timeline, static fn(array $r): bool => ($r['kind'] ?? '') === 'halt'));
        if ($halts === []) {
            return $out;
        }
        $anchors = $road !== null ? self::anchors($road, $stops) : [];
        $total   = $road !== null ? (float) end($road['cum']) : 0.0;
        foreach ($halts as $h) {
            $km = isset($h['km']) && is_numeric($h['km']) ? (float) $h['km'] : null;
            $at = $km !== null && count($anchors) >= 2 ? self::roadKm($anchors, $km) : null;
            /* review (1 Dec): more than EXTRAPOLATE_OK_KM past the stops that tie the two scales, or off
               either end of the road line, is a guess - counted as "not on the map", never drawn */
            if ($at === null || $road === null || $at['outside'] > self::EXTRAPOLATE_OK_KM || $at['km'] < 0.0 || $at['km'] > $total) {
                $out['unplaced']++;
                continue;
            }
            $rk = $at['km'];
            $p  = RouteGeo::pointAt($road, $rk);
            $kind = (string) ($h['halt'] ?? 'rest');
            $out['places'][] = [
                'name'    => (string) ($h['name'] ?? ''),
                'kind'    => in_array($kind, Boarding::HALT_KINDS, true) ? $kind : 'rest',
                'border'  => !empty($h['border']) || $kind === 'border',
                'time'    => (string) ($h['time'] ?? ''),
                'dayPlus' => isset($h['dayPlus']) && $h['dayPlus'] !== null ? (int) $h['dayPlus'] : null,
                'haltMin' => (int) ($h['haltMin'] ?? 0),
                /* always "about here": the office types a halt's km by hand and the crew picks the dhaba on
                   the day (the journey card's own approxNote) */
                'approx'  => true,
                'km'      => round($rk, 2),
                'lat'     => round($p['lat'], 6),
                'lng'     => round($p['lng'], 6),
            ];
        }
        return $out;
    }

    /**
     * Office km -> road km pairs from the stops that have both, in travel
     * order. A pin more than RouteGeo::STOP_SNAP_KM from the road, or a
     * pair that runs backwards on either scale, is left out.
     *
     * @param array<string,mixed>       $road
     * @param list<array<string,mixed>> $stops
     * @return list<array{0:float,1:float}>  [officeKm, roadKm], both rising
     */
    public static function anchors(array $road, array $stops): array
    {
        $pairs = [];
        foreach ($stops as $s) {
            if (!self::hasPin($s) || !isset($s['km_from_origin']) || !is_numeric($s['km_from_origin'])) {
                continue;
            }
            $at = RouteGeo::locate($road, (float) $s['latitude'], (float) $s['longitude']);
            if ($at === null || $at['off'] > RouteGeo::STOP_SNAP_KM) {
                continue;
            }
            $pairs[] = [(float) $s['km_from_origin'], (float) $at['km']];
        }
        usort($pairs, static fn(array $a, array $b): int => $a[0] <=> $b[0] ?: $a[1] <=> $b[1]);
        $out = [];
        foreach ($pairs as $p) {
            $last = $out === [] ? null : $out[count($out) - 1];
            if ($last !== null && ($p[0] <= $last[0] + 0.05 || $p[1] <= $last[1] + 0.05)) {
                continue;   // the same place twice, or a pin that runs backwards: not a tie
            }
            $out[] = $p;
        }
        return $out;
    }

    /**
     * One office km on the road scale: linear between the two ties around
     * it; outside them, the nearest span's own ratio. 'outside' = how many
     * office km beyond the first / last tie (0 inside).
     *
     * @param list<array{0:float,1:float}> $anchors at least two
     * @return array{km: float, outside: float}|null
     */
    public static function roadKm(array $anchors, float $officeKm): ?array
    {
        $n = count($anchors);
        if ($n < 2) {
            return null;
        }
        $i = 0;
        while ($i < $n - 2 && $officeKm > $anchors[$i + 1][0]) {
            $i++;
        }
        [$a, $b] = [$anchors[$i], $anchors[$i + 1]];
        $span = $b[0] - $a[0];
        if ($span <= 0) {
            return null;
        }
        $km = $a[1] + ($officeKm - $a[0]) * ($b[1] - $a[1]) / $span;
        $outside = $officeKm < $anchors[0][0] ? $anchors[0][0] - $officeKm
                 : ($officeKm > $anchors[$n - 1][0] ? $officeKm - $anchors[$n - 1][0] : 0.0);
        return ['km' => $km, 'outside' => $outside];
    }

    /**
     * Which stop of the line is the ticket's own pickup (or drop). A ticket
     * label reads 'stop_name · landmark @ HH:MM [lat,lng]' (api/search.php
     * encodeStop; older ones 'stop_name @ HH:MM'). In order:
     *   1. the label's own [lat,lng] = that stop row's pin (within ~20 m)
     *   2. the stop's own name (the label without [..], '@ HH:MM' and
     *      ' · landmark')
     *   3. the first stop of that town - the ETA engine's own rule
     *      (WhereIs::placeOf), so the pin and the minutes agree
     * Null = not on the map.
     *
     * @param list<array<string,mixed>> $line EtaAlerts::routeLine()['line'] (name, type, lat, lng, km)
     * @return int|null index into $line
     */
    public static function mineIndex(array $line, string $label, string $type): ?int
    {
        $label = trim($label);
        if ($label === '') {
            return null;
        }
        if (preg_match('/\[\s*(-?\d+(?:\.\d+)?)\s*,\s*(-?\d+(?:\.\d+)?)\s*\]\s*$/u', $label, $m) === 1) {
            foreach ($line as $i => $s) {
                if (($s['type'] ?? '') === $type && isset($s['lat'], $s['lng'])
                    && abs((float) $s['lat'] - (float) $m[1]) < 0.0002 && abs((float) $s['lng'] - (float) $m[2]) < 0.0002) {
                    return (int) $i;
                }
            }
        }
        $want = self::stopName($label);
        $town = Boarding::townKey($label);
        $byTown = null;
        foreach ($line as $i => $s) {
            if (($s['type'] ?? '') !== $type) {
                continue;
            }
            $name = (string) ($s['name'] ?? '');
            if ($want !== '' && self::stopName($name) === $want) {
                return (int) $i;
            }
            if ($byTown === null && $town !== '' && Boarding::townKey($name) === $town) {
                $byTown = (int) $i;
            }
        }
        return $byTown;
    }

    /** A stop label reduced to the stop's own name: no [lat,lng], no '@ HH:MM', no ' · landmark'; lower case. */
    public static function stopName(string $label): string
    {
        $s = trim((string) preg_replace('/\s*\[[^\]]*\]\s*$/u', '', trim($label)));
        $s = trim((string) preg_replace('/\s*@\s*[0-2]?\d:\d{2}\s*$/u', '', $s));
        $p = mb_strpos($s, ' · ');
        if ($p !== false) {
            $s = mb_substr($s, 0, $p);
        }
        return mb_strtolower(trim($s));
    }

    /** @param array<string,mixed> $s */
    private static function hasPin(array $s): bool
    {
        return isset($s['latitude'], $s['longitude']) && is_numeric($s['latitude']) && is_numeric($s['longitude'])
            && !((float) $s['latitude'] === 0.0 && (float) $s['longitude'] === 0.0);
    }

    /** Map / Satellite / Hybrid on the track map: the one imagery switch (no row = on, as everywhere). */
    public static function satelliteOn(): bool
    {
        try {
            return Settings::getBool('map_satellite_on', true);
        } catch (Throwable $e) {
            return true;
        }
    }

    /** "Where am I?" on the track map - switch track_walk_on (default on; 0 = no button, the endpoint says no). */
    public static function walkOn(): bool
    {
        return Settings::getBool('track_walk_on', true);
    }

    /**
     * From the passenger's phone to their pickup on OUR engine: on foot
     * when the pickup is within WALK_MAX_KM in a straight line, else by
     * road; nothing beyond ROUTE_MAX_KM (far = true, the straight km only).
     * The engine not answering = ok false (the page then says so - it
     * never draws a straight line pretending to be a road).
     *
     * @return array{ok:bool, far?:bool, mode?:string, km?:float, min?:int, line?:string, straightKm:float, error?:string}
     */
    public static function walk(float $fromLat, float $fromLng, float $toLat, float $toLng): array
    {
        $straight = EtaAlerts::haversineKm($fromLat, $fromLng, $toLat, $toLng);
        $out = ['ok' => false, 'straightKm' => round($straight, 2)];
        if ($straight > self::ROUTE_MAX_KM) {
            return ['ok' => true, 'far' => true] + $out;
        }
        $mode = $straight <= self::WALK_MAX_KM ? 'walk' : 'drive';
        if ($straight < 0.03) {   // standing at the stop
            return ['ok' => true, 'mode' => 'walk', 'km' => 0.0, 'min' => 0, 'line' => ''] + $out;
        }
        $r = self::route($fromLat, $fromLng, $toLat, $toLng, $mode);
        if ($r['ok'] && $mode === 'walk' && $r['km'] > self::WALK_ROUTE_MAX_KM) {
            $walkKm = $r['km'];
            $mode = 'drive';   // a long way round on foot (river, rail line): by road, and say how far on foot
            $r = self::route($fromLat, $fromLng, $toLat, $toLng, $mode);
            if ($r['ok']) {
                $r['walkKm'] = $walkKm;
            }
        }
        if (!$r['ok']) {
            return $out + ['error' => $r['error']];
        }
        unset($r['ok']);
        return ['ok' => true, 'mode' => $mode] + $r + $out;
    }

    /**
     * One question to OUR engine (NavEngine - the rollback engine only when
     * the owner set one and ours is down).
     *
     * @return array{ok:bool, km?:float, min?:int, line?:string, approx?:bool, engine?:string, error?:string}
     */
    private static function route(float $fromLat, float $fromLng, float $toLat, float $toLng, string $mode): array
    {
        require_once __DIR__ . '/navengine.php';
        $q = json_encode([
            'locations'          => [['lat' => round($fromLat, 5), 'lon' => round($fromLng, 5), 'type' => 'break'],
                                     ['lat' => round($toLat, 6), 'lon' => round($toLng, 6), 'type' => 'break']],
            'costing'            => $mode === 'walk' ? 'pedestrian' : 'auto',
            'directions_options' => ['units' => 'kilometers'],
            'directions_type'    => 'none',
        ], JSON_UNESCAPED_SLASHES);
        try {
            /* default retry = our engine down only (no answer / 5xx): a "no road here" answer is never
               re-asked elsewhere with the passenger's position */
            [$http, $raw, $engine] = NavEngine::request('/route', (string) $q, 6);
        } catch (Throwable $e) {
            return ['ok' => false, 'error' => 'engine'];
        }
        $j   = $http === 200 ? json_decode($raw, true) : null;
        $leg = is_array($j) ? ($j['trip']['legs'][0] ?? null) : null;
        $sum = is_array($j) ? ($j['trip']['summary'] ?? null) : null;
        if (!is_array($leg) || !is_string($leg['shape'] ?? null) || $leg['shape'] === '' || !is_array($sum)) {
            return ['ok' => false, 'error' => $http === 0 || $http >= 500 ? 'engine' : 'noroad'];
        }
        $sec = (float) ($sum['time'] ?? 0) * ($mode === 'drive' ? self::DRIVE_FACTOR : 1.0);
        return ['ok' => true, 'km' => round((float) ($sum['length'] ?? 0), 2), 'min' => (int) max(1, ceil($sec / 60)),
                'line' => $leg['shape'], 'approx' => $mode === 'drive', 'engine' => (string) $engine];
    }
}
