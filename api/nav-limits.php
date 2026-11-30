<?php
/**
 * POST /api/nav-limits.php — speed limits along the next stretch of a SHARI
 * NAV route (20 Oct 2026, "drive like Google Maps" step 4).
 *
 * Body: {shape: [[lat, lon], …] (2…1500 points, the next ~40 km of the
 *        drawn route), costing: auto | motorcycle | bus}
 * Answer: {ok, km, limits: [[fromKm, toKm, kmh], …]} measured from the first
 *        point. A stretch whose limit is not in OpenStreetMap is simply not
 *        listed, and the navigator hides the sign there: never a guessed
 *        number on a speed sign.
 *
 * Valhalla /trace_attributes on our own engine only (includes/navengine.php;
 * 30 Nov 2026, Map Wave 0 #93: no public server, and an engine "400" - a
 * shape it cannot match - is an answer, not a reason to ask anyone else).
 * Only the point list and the costing are forwarded.
 */
declare(strict_types=1);
define('SHG_APP', true);
require_once dirname(__DIR__) . '/includes/bootstrap.php';
require_once dirname(__DIR__) . '/includes/navengine.php';

header('Content-Type: application/json; charset=utf-8');
header('Cache-Control: no-store');
header('X-Content-Type-Options: nosniff');

$fail = static function (int $code, string $msg): never {
    http_response_code($code);
    echo json_encode(['ok' => false, 'error' => $msg], JSON_UNESCAPED_SLASHES);
    exit;
};

if (strtoupper((string) ($_SERVER['REQUEST_METHOD'] ?? '')) !== 'POST') {
    $fail(405, 'POST only.');
}
if (!Security::rateLimit('nav_limits', Security::clientIp(), 30, 60)) {
    $fail(429, 'Too many requests — wait a minute.');
}
$raw = file_get_contents('php://input', false, null, 0, 120001);
if (!is_string($raw) || strlen($raw) > 120000) {
    $fail(413, 'Too large.');
}
$in = json_decode($raw, true);
if (!is_array($in)) {
    $fail(400, 'Bad request.');
}

$pts = [];
foreach (array_slice((array) ($in['shape'] ?? []), 0, 1500) as $p) {
    if (!is_array($p) || !is_numeric($p[0] ?? null) || !is_numeric($p[1] ?? null)) {
        continue;
    }
    $lat = (float) $p[0];
    $lon = (float) $p[1];
    if ($lat < 5 || $lat > 40 || $lon < 60 || $lon > 100) {        // India + Nepal and around
        $fail(400, 'Outside the service area.');
    }
    $pts[] = ['lat' => round($lat, 6), 'lon' => round($lon, 6)];
}
if (count($pts) < 2) {
    $fail(400, 'Need a stretch of road.');
}
$costing = in_array($in['costing'] ?? '', ['auto', 'motorcycle', 'bus'], true) ? (string) $in['costing'] : 'auto';

$body = (string) json_encode([
    'shape'       => $pts,
    'costing'     => $costing,
    'shape_match' => 'map_snap',
    'units'       => 'kilometers',
    'filters'     => ['attributes' => ['edge.speed_limit', 'edge.length'], 'action' => 'include'],
]);

[$http, $res, $engine] = NavEngine::request('/trace_attributes', $body, 8);
header('X-SHG-Nav: ' . $engine);
$j = $http === 200 ? json_decode($res, true) : null;
if (!is_array($j) || !is_array($j['edges'] ?? null)) {
    $fail(502, 'The route engine did not answer.');
}

/* Edges come in travel order: their lengths laid end to end give the km of
   each stretch from the first point. Neighbouring stretches with the same
   limit are merged, so the answer stays a few dozen rows long. */
$out = [];
$km  = 0.0;
foreach ($j['edges'] as $e) {
    $len = max(0.0, (float) ($e['length'] ?? 0));
    $lim = $e['speed_limit'] ?? null;
    $lim = (is_int($lim) && $lim > 0 && $lim <= 150) ? $lim : null;
    if ($lim !== null) {
        $last = count($out) - 1;
        if ($last >= 0 && $out[$last][2] === $lim && abs($out[$last][1] - $km) < 0.001) {
            $out[$last][1] = round($km + $len, 3);
        } else {
            $out[] = [round($km, 3), round($km + $len, 3), $lim];
        }
    }
    $km += $len;
}
echo json_encode(['ok' => true, 'km' => round($km, 3), 'limits' => $out], JSON_UNESCAPED_SLASHES);
