<?php
/**
 * GET /api/nav-place-info.php?lat=..&lng=..&name=.. - phone, website and opening hours of
 * ONE place for SHARI NAV's place card (g4c, 3 Dec 2026, owner: "Google Maps jasto sabai").
 *
 * -> {ok:true, info:null | {phone, website, hours}}
 *
 * lat / lng are the PLACE the person tapped (a pin on the map), never their own position.
 * Data: nav_place_info, built from the OpenStreetMap extract on our server
 * (deploy/navdata/02-build.sh info + import-info.php). Public business facts only.
 * The same name within ~130 m wins; without a name match, a pin within ~40 m.
 */

declare(strict_types=1);

define('SHG_APP', true);
require_once dirname(__DIR__) . '/includes/bootstrap.php';

header('Content-Type: application/json; charset=utf-8');
header('X-Content-Type-Options: nosniff');

try {
    $ok = Security::rateLimit('nav_place_info', Security::clientIp(), 240, 60);
} catch (Throwable $e) {
    $ok = true;
}
if (!$ok) {
    Response::error('Too many attempts. Please wait a minute and try again.', 429);
}

$lat  = filter_var($_GET['lat'] ?? null, FILTER_VALIDATE_FLOAT);
$lng  = filter_var($_GET['lng'] ?? null, FILTER_VALIDATE_FLOAT);
$name = mb_strtolower(trim(mb_substr((string) ($_GET['name'] ?? ''), 0, 150)));
if ($lat === false || $lng === false || $lat === null || $lng === null || abs($lat) > 90 || abs($lng) > 180) {
    Response::error('lat and lng are needed', 400);
}

$info = null;
try {
    $d = 0.0012;
    $rows = Database::fetchAll(
        'SELECT name, lat + 0 AS lat, lng + 0 AS lng, phone, website, hours
           FROM nav_place_info
          WHERE lat BETWEEN :a1 AND :a2 AND lng BETWEEN :b1 AND :b2
          LIMIT 60',
        ['a1' => $lat - $d, 'a2' => $lat + $d, 'b1' => $lng - $d, 'b2' => $lng + $d]
    );
    $best = null;
    $bestScore = INF;
    $k = cos(deg2rad((float) $lat));
    foreach ($rows as $r) {
        $dy = ((float) $r['lat'] - $lat) * 111320;
        $dx = ((float) $r['lng'] - $lng) * 111320 * $k;
        $m  = sqrt($dx * $dx + $dy * $dy);
        $rn = mb_strtolower(trim((string) $r['name']));
        $same = $name !== '' && $rn !== '' && ($rn === $name || mb_strpos($rn, $name) !== false || mb_strpos($name, $rn) !== false);
        if (!$same && $m > 40) {
            continue;                                     // a neighbour's phone is worse than no phone
        }
        $score = $m - ($same ? 1000 : 0);
        if ($score < $bestScore) {
            $bestScore = $score;
            $best = $r;
        }
    }
    if ($best !== null) {
        $web = (string) $best['website'];
        $info = [
            'phone'   => preg_match('/^\+?\d{7,15}$/', (string) $best['phone']) ? (string) $best['phone'] : '',
            'website' => preg_match('#^https?://[^\s"<>]+$#i', $web) ? $web : '',
            'hours'   => (string) $best['hours'],
        ];
    }
} catch (Throwable $e) {
    $info = null;                                         // table not built yet: an empty card, never an error
}
header('Cache-Control: public, max-age=86400');
echo json_encode(['ok' => true, 'info' => $info], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
