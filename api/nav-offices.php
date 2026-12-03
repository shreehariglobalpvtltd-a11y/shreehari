<?php
/**
 * GET /api/nav-offices.php — S Hari Global offices for the SHARI NAV map
 * (22 Oct 2026). The public offices the desk keeps in Admin -> Counters
 * (counter_locations: show_public = 1, active, with a map pin), so a new
 * office or a moved pin shows on the map without touching the page.
 *
 * -> {ok:true, offices:[{code, name, name_ne, name_hi, kind, address, hours, phone, whatsapp, lat, lng}],
 *     stops:[{name, landmark, kind pickup|drop|both, routes:[...], lat, lng}], satellite}
 *     (stops: map4, 3 Dec 2026 - the pinned stops of running routes, navy bus pins in nav-g4.js)
 *
 * satellite (30 Nov 2026, owner decision pending): the map_satellite_on switch
 * (no row = true) - navigate.html shows its Satellite / Hybrid map types and
 * obeys the voice "satellite map" only while it is true.
 */

declare(strict_types=1);

define('SHG_APP', true);
require_once dirname(__DIR__) . '/includes/bootstrap.php';

header('Content-Type: application/json; charset=utf-8');
header('X-Content-Type-Options: nosniff');

/* 15 Nov 2026: per-IP ceiling, the house 429. A rate-limit hiccup never costs the map its pins. */
try {
    $navOk = Security::rateLimit('nav_offices', Security::clientIp(), 120, 60);
} catch (Throwable $e) {
    $navOk = true;
}
if (!$navOk) {
    Response::error('Too many attempts. Please wait a minute and try again.', 429);
}

$out = [];
try {
    foreach (Database::fetchAll(
        "SELECT code, name, name_ne, name_hi, office_kind, address, hours, phone, whatsapp, lat + 0 AS lat, lng + 0 AS lng
           FROM counter_locations
          WHERE is_active = 1 AND show_public = 1 AND public_status <> 'closed' AND lat IS NOT NULL AND lng IS NOT NULL
          ORDER BY sort_order, id LIMIT 60"
    ) as $o) {
        $out[] = [
            'code'     => (string) $o['code'],
            'name'     => (string) $o['name'],
            'name_ne'  => (string) ($o['name_ne'] ?? ''),
            'name_hi'  => (string) ($o['name_hi'] ?? ''),
            'kind'     => (string) ($o['office_kind'] ?? ''),
            'address'  => (string) ($o['address'] ?? ''),
            'hours'    => (string) ($o['hours'] ?? ''),
            'phone'    => (string) ($o['phone'] ?? ''),
            'whatsapp' => (string) ($o['whatsapp'] ?? ''),
            'lat'      => round((float) $o['lat'], 6),
            'lng'      => round((float) $o['lng'], 6),
        ];
    }
} catch (Throwable $e) {
    $out = [];                                            // an older schema without lat/lng: no pins
}
/* 30 Nov 2026: private + 60 s (was public, 10 min) - the map_satellite_on answer below must
   reach a phone soon after the owner changes it, never from a shared cache */
header('Cache-Control: private, max-age=60');
try {
    $satOn = Settings::getBool('map_satellite_on', true);
} catch (Throwable $e) {
    $satOn = true;                                        // never lose the map's pins on a settings hiccup
}
/* map4 (3 Dec 2026, owner: "our locations on our own map by default"): every pinned pickup / drop
   point of a RUNNING route that customers may see (the same points the booking page lists), one pin
   per place (same name within ~110 m = one), with the routes that stop there. Public data only. */
$stops = [];
try {
    $seen = [];
    foreach (Database::fetchAll(
        "SELECT s.stop_name, s.landmark, s.stop_type, s.latitude + 0 AS lat, s.longitude + 0 AS lng,
                r.from_city, r.to_city
           FROM route_stops s
           JOIN routes r ON r.id = s.route_id
          WHERE r.is_active = 1 AND s.is_active = 1
            AND s.latitude IS NOT NULL AND s.longitude IS NOT NULL
            AND (s.visible_to IS NULL OR s.visible_to = '' OR FIND_IN_SET('customer', s.visible_to) > 0)
          ORDER BY r.sort_order, r.id, s.sort_order, s.id
          LIMIT 400"
    ) as $s) {
        $lat = (float) $s['lat'];
        $lng = (float) $s['lng'];
        if (abs($lat) < 0.001 || abs($lat) > 90 || abs($lng) > 180) {
            continue;
        }
        $name = trim((string) $s['stop_name']);
        if ($name === '') {
            continue;
        }
        $key = mb_strtolower($name) . '|' . round($lat, 3) . '|' . round($lng, 3);
        $route = trim((string) $s['from_city']) . ' → ' . trim((string) $s['to_city']);
        $type = (string) $s['stop_type'] === 'drop' ? 'drop' : 'pickup';
        /* g4b: the same name a few hundred metres away (one route's drop pin, another's pickup pin
           at the same bus park) is still one place on the map - one pin, the first pin's spot */
        if (!isset($seen[$key])) {
            $lname = mb_strtolower($name);
            foreach ($stops as $j => $o) {
                if (mb_strtolower($o['name']) !== $lname) {
                    continue;
                }
                $dy = ($o['lat'] - $lat) * 111320;
                $dx = ($o['lng'] - $lng) * 111320 * cos(deg2rad($lat));
                if (sqrt($dx * $dx + $dy * $dy) <= 600) {
                    $seen[$key] = $j;
                    break;
                }
            }
        }
        if (!isset($seen[$key])) {
            $seen[$key] = count($stops);
            $stops[] = [
                'name'     => mb_substr($name, 0, 80),
                'landmark' => mb_substr(trim((string) ($s['landmark'] ?? '')), 0, 120),
                'kind'     => $type,
                'routes'   => [$route],
                'lat'      => round($lat, 6),
                'lng'      => round($lng, 6),
            ];
            continue;
        }
        $i = $seen[$key];
        if ($stops[$i]['kind'] !== $type) {
            $stops[$i]['kind'] = 'both';
        }
        if (!in_array($route, $stops[$i]['routes'], true) && count($stops[$i]['routes']) < 4) {
            $stops[$i]['routes'][] = $route;
        }
    }
} catch (Throwable $e) {
    $stops = [];                                          // never lose the office pins over the stops
}
echo json_encode(['ok' => true, 'offices' => $out, 'stops' => $stops, 'satellite' => $satOn], JSON_UNESCAPED_UNICODE);
