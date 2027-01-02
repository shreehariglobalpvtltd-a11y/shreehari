<?php
/**
 * GET /api/bus-live.php?s=&r=&e=&k= - the refresh and the map of the signed bus page (tl1, 27 Dec 2026; bus-live.php, includes/buslink.php).
 *
 *   (default)       { where, at, seats? }   seats (the people of this bus) only for a crew link, r=c
 *   &only=where     the bus alone (a crew page asks for its people once a minute)
 *   &part=map       the route for assets/js/track-map.js: road-line version, stops with a pin, halts
 *   &part=line&v=N  the line itself (encoded, precision 6); the stored road, else straight between the pins (straight = true)
 *   POST {points:[{t,lat,lng,kmh,brg,acc}]}   the crew's phone sends where the bus is (cl1, a crew link only) -> { state, moved }
 *
 * No sign-in: the signature is the door. A wrong, run-out or replaced link gets one and the same 404; a family's right link
 * while the office has paused public tracking (map_track_links_on = 0) gets 503, as track.php.
 */
declare(strict_types=1);
define('SHG_APP', true);
require_once dirname(__DIR__) . '/includes/bootstrap.php';
require_once INCLUDE_PATH . '/buslink.php';

header('Cache-Control: no-store');
header('X-Robots-Tag: noindex, nofollow');
header('Referrer-Policy: no-referrer');

try {
    if (session_status() === PHP_SESSION_ACTIVE) {
        session_write_close();
    }
    $link = BusLink::check($_GET);
    /* a right key is counted apart from a wrong one: a whole family behind one mobile address asks four times a minute each */
    if (!Security::rateLimit($link !== null ? 'bus_live' : 'bus_live_bad', Security::clientIp(), $link !== null ? 400 : 30, 60)) {
        Response::error('एकछिन पर्खनुहोस् · Please wait a minute', 429);
    }
    if ($link === null) {
        Response::error('यो लिङ्क चल्दैन वा सकिसक्यो · This link does not work or has ended', 404);
    }
    if (BusLink::paused($link)) {
        Response::error('लाइभ ठाउँ अहिले बन्द गरिएको छ, कार्यालयमा फोन गर्नुहोस् · Live tracking is paused, please call the office', 503);
    }
    if (($_SERVER['REQUEST_METHOD'] ?? 'GET') === 'POST') {
        if (!Security::rateLimit('bus_live_send', $link['sid'] . ':' . Security::clientIp(), 30, 60)) {
            Response::error('एकछिन पर्खनुहोस् · Please wait a minute', 429);
        }
        if ($link['role'] !== 'c') {
            Response::error('यो लिङ्क हेर्न मात्र हो · This link is only for looking', 403);
        }
        $in = json_decode((string) file_get_contents('php://input', false, null, 0, 65536), true);
        if (!is_array($in) || !is_array($in['points'] ?? null)) {
            Response::error('Bad request', 400);
        }
        Response::success(BusLink::place($link, array_values($in['points'])));
    }
    $part = (string) (is_scalar($_GET['part'] ?? '') ? ($_GET['part'] ?? '') : '');

    if ($part === 'map' || $part === 'line') {
        require_once INCLUDE_PATH . '/buswhere.php';
        require_once INCLUDE_PATH . '/trackmap.php';
        $w = BusWhere::of($link['sid']);
        if ($w === []) {
            Response::error('यो लिङ्क चल्दैन वा सकिसक्यो · This link does not work or has ended', 404);
        }
        $road = RouteGeo::load((int) $w['routeId']);
        $pins = array_values(array_filter($w['stops'], static fn(array $x): bool => $x['kind'] === 'stop' && $x['lat'] !== null && $x['lng'] !== null));
        $pts  = array_map(static fn(array $x): array => [$x['lat'], $x['lng']], $pins);
        $v    = $road !== null ? (int) $road['version'] : 1000000 + (crc32((string) json_encode($pts)) % 1000000000);   // no road stored: the pins ARE the version
        if ($road === null && count($pts) < 2) {
            Response::error('यो बाटोको नक्सा छैन · No map for this route yet', 404);
        }
        if ($part === 'line') {
            if ((int) ($_GET['v'] ?? 0) === $v) {
                header('Cache-Control: private, max-age=2592000, immutable');
            }
            header('Content-Type: application/json; charset=utf-8');
            echo json_encode(['ok' => true, 'data' => ['v' => $v, 'line' => $road !== null ? $road['polyline6'] : RouteGeo::encode($pts), 'straight' => $road === null]], JSON_UNESCAPED_SLASHES);
            exit;
        }
        $rows = Database::fetchAll('SELECT stop_name, stop_type, latitude, longitude, is_border, ' . Boarding::kmSql() . ' FROM route_stops WHERE route_id = :r' . Boarding::activeSql() . " ORDER BY FIELD(stop_type, 'boarding', 'drop'), sort_order, id", ['r' => (int) $w['routeId']]);
        $dep  = (string) Database::scalar('SELECT dep_time FROM routes WHERE id = :r', ['r' => (int) $w['routeId']], '');
        $placed = TrackMap::places($road, array_map(static fn(array $x): array => ['time' => (string) $x['time']] + $x, Boarding::journeyLine(Boarding::lineStops((int) $w['routeId']), Boarding::haltsFor((int) $w['routeId']), $dep)), $rows);
        $border = array_map(static fn(array $b): string => round($b['lat'], 5) . ',' . round($b['lng'], 5), $placed['borderStops']);
        Response::success([
            /* mineMissing: track-map.js then prints its T.mapNoPick line - here "a straight line, not the exact road" */
            'v' => $v, 'straight' => $road === null, 'mineMissing' => $road === null, 'walk' => false, 'sat' => TrackMap::satelliteOn(),
            'stops' => array_map(static function (int $i, array $x) use ($road, $border, $pins): array {
                $at = $road !== null ? RouteGeo::locate($road, (float) $x['lat'], (float) $x['lng']) : null;
                return ['name' => $x['name'], 'type' => $i === count($pins) - 1 ? 'drop' : 'boarding', 'lat' => round((float) $x['lat'], 6), 'lng' => round((float) $x['lng'], 6), 'km' => round((float) ($at['km'] ?? 0), 1),
                    'mine' => '', 'border' => in_array(round((float) $x['lat'], 5) . ',' . round((float) $x['lng'], 5), $border, true), 'start' => $i === 0];
            }, array_keys($pins), $pins),
            'places' => $placed['places'], 'unplaced' => 0,
        ]);
    }

    $d = BusLink::data($link, null, ($_GET['only'] ?? '') !== 'where');
    if ($d === null) {
        Response::error('यो लिङ्क चल्दैन वा सकिसक्यो · This link does not work or has ended', 404);
    }
    Response::success($d);
} catch (Throwable $e) {
    Response::serverError($e);
}
