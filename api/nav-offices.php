<?php
/**
 * GET /api/nav-offices.php — S Hari Global offices for the SHARI NAV map
 * (22 Oct 2026). The public offices the desk keeps in Admin -> Counters
 * (counter_locations: show_public = 1, active, with a map pin), so a new
 * office or a moved pin shows on the map without touching the page.
 *
 * -> {ok:true, offices:[{code, name, name_ne, name_hi, kind, address, hours, phone, whatsapp, lat, lng}], satellite}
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
echo json_encode(['ok' => true, 'offices' => $out, 'satellite' => $satOn], JSON_UNESCAPED_UNICODE);
