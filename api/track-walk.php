<?php
/**
 * api/track-walk.php  (POST pnr, k, lat, lng)  — Map Wave 2, 1 Dec 2026.
 *
 * "Me -> my pickup" for the road map on track.php: the passenger taps
 * "म यहाँ / I am here", the phone (only then) gives its position, and this
 * answers the road from there to THIS ticket's pickup on our own routing
 * engine (includes/trackmap.php TrackMap::walk, NavEngine - no public
 * server): on foot when near (3.5 km), else by road; nothing past 100 km;
 * a phone fix worse than 250 m is not routed ("GPS weak").
 *
 * The same door as track.php / api/track-map.php (WhereIs::authorised).
 * POST so the position never sits in a URL or an access log; it is used
 * for this one answer and never stored or logged.
 *
 * Our engine is one thread shared with the navigator, so three limits: per
 * phone (IP), per ticket (after the door, so a stranger cannot spend a
 * ticket's share) and one for everybody together. Switch track_walk_on.
 */

declare(strict_types=1);

define('SHG_APP', true);
require_once dirname(__DIR__) . '/includes/bootstrap.php';
require_once INCLUDE_PATH . '/ticket.php';
require_once INCLUDE_PATH . '/booking.php';
require_once INCLUDE_PATH . '/whereis.php';
require_once INCLUDE_PATH . '/trackmap.php';
require_once INCLUDE_PATH . '/navlive.php';

header('Content-Type: application/json; charset=utf-8');
header('Cache-Control: no-store');
header('X-Robots-Tag: noindex');

$fail = static function (int $code, string $msg): never {
    http_response_code($code);
    echo json_encode(['ok' => false, 'error' => $msg]);
    exit;
};

try {
    if (($_SERVER['REQUEST_METHOD'] ?? '') !== 'POST') {
        header('Allow: POST');
        $fail(405, 'POST only.');
    }
    if (!TrackMap::walkOn()) {
        $fail(404, 'Not available.');
    }
    Security::requireRateLimit('trackwalk', Security::clientIp(), 12, 60);
    $in = json_decode((string) file_get_contents('php://input', false, null, 0, 2048), true);
    if (!is_array($in)) {
        $in = $_POST;
    }
    $pnr   = strtoupper(Security::clean((string) ($in['pnr'] ?? ''), 40));
    $token = Security::clean((string) ($in['k'] ?? ''), 64);
    $lat   = is_numeric($in['lat'] ?? null) ? (float) $in['lat'] : null;
    $lng   = is_numeric($in['lng'] ?? null) ? (float) $in['lng'] : null;
    $acc   = is_numeric($in['acc'] ?? null) ? (float) $in['acc'] : null;
    if ($lat === null || $lng === null || !NavLive::inArea($lat, $lng)) {
        $fail(400, 'No position.');
    }
    $booking = $pnr !== '' ? BookingService::findByPnr($pnr) : null;
    if ($booking === null || !WhereIs::authorised($booking, $token) || (string) ($booking['status'] ?? '') !== 'confirmed') {
        $fail(404, 'Not found.');
    }
    if ($acc !== null && $acc > TrackMap::WEAK_ACC_M) {   // before the ticket's budget: nothing is routed
        echo json_encode(['ok' => true, 'data' => ['ok' => true, 'weak' => true, 'acc' => (int) $acc]]);
        exit;
    }
    Security::requireRateLimit('trackwalk_pnr', $pnr, 20, 600);
    $leg = WhereIs::leg($booking);
    if ($leg === null) {
        $fail(404, 'No trip on this ticket.');
    }
    $line = EtaAlerts::routeLine((int) $leg['route_id'])['line'];
    $i = TrackMap::mineIndex($line, (string) $leg['boarding_stop'], 'boarding');
    if ($i === null) {
        $fail(404, 'Your pickup is not on the map yet.');
    }
    $to = $line[$i];
    if (!Security::rateLimit('trackwalk_all', 'all', 240, 60)) {
        $fail(503, 'Busy - try again in a minute.');
    }
    $r  = TrackMap::walk($lat, $lng, (float) $to['lat'], (float) $to['lng']);
    header('X-SHG-Nav: ' . (($r['engine'] ?? 'own') === 'fallback' ? 'fallback' : 'own'));
    unset($r['engine']);
    if (empty($r['ok'])) {
        $fail(($r['error'] ?? '') === 'engine' ? 503 : 422, ($r['error'] ?? '') === 'engine' ? 'Our map engine is not answering.' : 'No road found.');
    }
    $r['to'] = ['name' => (string) Boarding::stopDisplay((string) $to['name'])['name'], 'lat' => round((float) $to['lat'], 6), 'lng' => round((float) $to['lng'], 6)];
    echo json_encode(['ok' => true, 'data' => $r], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
} catch (Throwable $e) {
    Logger::error('track-walk failed', ['e' => $e->getMessage()]);   // never the position
    $fail(500, 'Could not find the way right now.');
}
