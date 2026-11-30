<?php
/**
 * admin/api/trip-announce.php - "यात्रुलाई सूचना · Tell passengers" (ops1, owner 30 Nov 2026).
 * The Bus Control panel (admin/bus-control.php) sends ONE announcement for one departure through
 * JourneyNotify::announce (includes/journeynotify.php): the passengers' phones ring + vibrate.
 *
 *   GET  ?sid=<schedule>                              {history:[{id, kind, minutes, text, byType, byName, sent, push, wa, at}]}
 *   POST {sid, kind, minutes?, text?}                 {id, sent, push, wa, none, audience, dup, history}
 *        kind: meal | tea | toilet | fuel | late | board_back | border | halt_over | custom
 *        (a form post with back=1 - the panel without JavaScript - goes back to Bus Control with a flash line)
 *
 * Every write: POST + CSRF (X-CSRF-Token or the form field) + 20 per 10 min per person + a 16 KB body cap.
 * SCOPE on the server (JourneyNotify::staffScope / staffMayAnnounce): the office any departure; an agent only
 * departures carrying a ticket they sold; a counter only departures carrying a ticket of its desk; anyone else
 * nothing. The passengers read the sender's role only ("कार्यालय" / "कार्यालय (काउन्टर)"), never a name.
 * ops1 review: only a departure still on the road (travel date today or the last 2 days, not arrived - 409), and a
 * "late" re-times the trip (schedules.delay_minutes) only for a super-admin / schedules.manage login.
 */
declare(strict_types=1);

require dirname(__DIR__) . '/_guard.php';
$admin = admin_boot('schedules.view');
require_once INCLUDE_PATH . '/journeynotify.php';

$me     = (int) ($admin['id'] ?? 0);
$method = strtoupper((string) ($_SERVER['REQUEST_METHOD'] ?? 'GET'));
$form   = $method === 'POST' && (string) ($_POST['back'] ?? '') === '1';   // the no-JavaScript form

function taOut(array $payload, int $code = 200): never
{
    http_response_code($code);
    header('Content-Type: application/json; charset=utf-8');
    header('Cache-Control: no-store, no-cache, must-revalidate, max-age=0');
    header('X-Content-Type-Options: nosniff');
    echo json_encode($payload, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    exit;
}

/** The answer: JSON for the panel's fetch, or back to Bus Control with a flash line for the plain form. */
function taDone(bool $form, bool $ok, string $msg, array $data = [], int $code = 200, int $sid = 0): never
{
    if ($form) {
        $_SESSION['bc_flash'] = [$ok ? 'ok' : 'bad', $msg];
        $date = (string) ($_POST['date'] ?? '');
        Response::redirect('admin/bus-control.php?' . http_build_query(['date' => Security::isValidDate($date) ? $date : todayISO(), 'tab' => 'trips'])
            . ($sid > 0 ? '#trip' . $sid : ''));
    }
    taOut($ok ? ['ok' => true, 'message' => $msg, 'data' => $data] : ['ok' => false, 'error' => $msg, 'code' => $code], $ok ? 200 : $code);
}

if (!JourneyNotify::announceOn()) {
    taDone($form, false, 'यात्रु सूचना अफिसले बन्द गरेको छ · Passenger announcements are switched off (trip_announce_on).', [], 503);
}
if (!JourneyNotify::annAvailable()) {
    taDone($form, false, 'Not set up on this server yet (database/upgrade-2026-11-30-ops1-announce.sql).', [], 503);
}
$scope = JourneyNotify::staffScope($admin);
if ($scope['kind'] === 'none') {
    taDone($form, false, 'तपाईंलाई यात्रु सूचना पठाउने अनुमति छैन · Your login may not send passenger announcements.', [], 403);
}

if ($method === 'GET') {
    if (!Security::rateLimit('trip_announce_get', 'admin:' . $me, 120, 60)) {
        taOut(['ok' => false, 'error' => 'एकछिन पर्खनुहोस् · Too many in a minute, wait a moment.', 'code' => 429], 429);
    }
    $sid = (int) ($_GET['sid'] ?? 0);
    if ($sid <= 0 || !JourneyNotify::staffMayAnnounce($admin, $sid)) {
        taOut(['ok' => false, 'error' => 'ट्रिप भेटिएन · Trip not found.', 'code' => 404], 404);   // never "exists but not yours"
    }
    taOut(['ok' => true, 'data' => ['history' => JourneyNotify::annHistory($sid, 12)]]);
}
if ($method !== 'POST') {
    taOut(['ok' => false, 'error' => 'POST only.', 'code' => 405], 405);
}
if (!Security::verifyCsrf()) {
    taDone($form, false, 'सेसन सकियो — पेज रिलोड गर्नुहोस् · Session expired, reload the page.', [], 419);
}
if (!Security::rateLimit('trip_announce', 'admin:' . $me, 20, 600)) {
    taDone($form, false, 'धेरै सूचना भयो — एकछिन पर्खनुहोस् · Too many announcements, wait a few minutes.', [], 429);
}

Response::$maxInputBytes = 16 * 1024;
$in  = $form ? $_POST : Response::input();
$sid = (int) ($in['sid'] ?? 0);
if ($sid <= 0 || !JourneyNotify::staffMayAnnounce($admin, $sid)) {
    taDone($form, false, 'यो ट्रिपमा तपाईंले सूचना पठाउन मिल्दैन · You cannot announce on this trip.', [], 404, $sid);
}
$minRaw = $in['minutes'] ?? null;
$byType = $scope['kind'] === 'office' ? 'office' : 'counter';
$name   = trim((string) ($admin['full_name'] ?? ($admin['name'] ?? ($admin['username'] ?? ''))));
$kindIn = is_string($in['kind'] ?? null) ? Security::clean($in['kind'], 16) : '';
try {
    /* ops1 review: 'delay' = may this person's "late" also re-time the departure (admin/trips.php set_delay's rule:
       super-admin / schedules.manage). An agent / a counter tells the passengers only. announce() also refuses a
       departure that is not on the road now (today and the last 2 days, not arrived) - this API took any id. */
    $res = JourneyNotify::announce($sid,
        $kindIn,
        is_numeric($minRaw) ? (int) $minRaw : null,
        is_string($in['text'] ?? null) ? mb_substr($in['text'], 0, 400) : '',
        ['type' => $byType, 'id' => $me, 'name' => $name !== '' ? $name : ('Staff #' . $me),
         'delay' => JourneyNotify::staffMaySetDelay($admin)]);
} catch (AnnounceRefused $e) {
    $code = (int) $e->getCode();
    taDone($form, false, $e->getMessage(), [], in_array($code, [404, 409, 422, 429, 503], true) ? $code : 422, $sid);
} catch (Throwable $e) {
    Logger::error('trip announce failed', ['schedule' => $sid, 'e' => $e->getMessage()]);
    taDone($form, false, 'पठाउन सकिएन — फेरि प्रयास गर्नुहोस् · Could not send, try again.', [], 500, $sid);
}
$msg = !empty($res['dup'])
    ? 'यही सूचना ५ मिनेटभित्र पठाइसकिएको छ · This was already sent in the last 5 minutes (' . (int) $res['sent'] . ' reached).'
    : '📣 ' . (int) $res['sent'] . ' यात्रुलाई पुग्यो · reached ' . (int) $res['sent'] . ' passenger(s)'
      . ' (push ' . (int) $res['push'] . ', WhatsApp ' . (int) $res['wa'] . ')';
if ($kindIn === 'late' && empty($res['dup'])) {
    $msg .= !empty($res['delaySet'])
        ? ' · बसको ढिलाइ पनि राखियो · Trip delay set too.'
        : ' · बसको ढिलाइ समय कार्यालयले मात्र बदल्छ · The trip\'s own delay is changed by the office only.';
}
taDone($form, true, $msg, [
    'id' => (int) $res['id'], 'sent' => (int) $res['sent'], 'push' => (int) $res['push'], 'wa' => (int) $res['wa'],
    'none' => (int) ($res['none'] ?? 0), 'audience' => (int) ($res['audience'] ?? 0), 'dup' => !empty($res['dup']),
    'history' => JourneyNotify::annHistory($sid, 12),
], 200, $sid);
