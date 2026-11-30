<?php
/**
 * admin/api/agent-location.php - a field agent shares THEIR OWN live location
 * (30 Nov 2026, crew1; includes/stafflocation.php).
 *
 *   GET                                               {onDuty, since, fixAt, acc, consent, pingSec}
 *   POST {action:'duty', on:true|false, consent?:true} {onDuty, since, pingSec}
 *        the first "on" needs consent:true (the one-time notice on admin/agent-home.php)
 *   POST {action:'ping', points:[{lat,lng,acc,kmh,t}], battery?}  {ack, stored, moved, pingSec}
 *
 * crew1 (owner 30 Nov): only a counter agent (admins.role = 'agent'), only
 * for self - the id comes from the session, never from the body. Every
 * write: POST + CSRF (X-CSRF-Token) + a per-agent rate limit + a 32 KB body
 * cap. Refused when agent_loc_on = 0 or when off duty. Nothing about the
 * place is logged (Logger does not mask lat / lng).
 */
declare(strict_types=1);

require dirname(__DIR__) . '/_guard.php';
$admin = admin_boot('bookings.view');
require_once INCLUDE_PATH . '/stafflocation.php';

header('Content-Type: application/json; charset=utf-8');
header('Cache-Control: no-store, no-cache, must-revalidate, max-age=0');
header('X-Content-Type-Options: nosniff');

function alOut(array $payload, int $code = 200): never
{
    http_response_code($code);
    echo json_encode($payload, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    exit;
}
function alErr(string $error, int $code = 400, string $why = ''): never
{
    alOut(['ok' => false, 'error' => $error, 'code' => $code] + ($why !== '' ? ['why' => $why] : []), $code);
}

if (!StaffLocation::enabled()) {
    alErr('लोकेसन पठाउने सुविधा बन्द छ · Location sharing is switched off.', 403, 'off');
}
if (!Auth::isCounterAgent()) {
    alErr('यो एजेन्टको लागि मात्र हो · For field agents only.', 403, 'role');
}
if (!StaffLocation::tableReady()) {
    alErr('Not set up on this server yet (upgrade-2026-11-30-crew1-agent-location.sql).', 503, 'not_ready');
}

$me      = (int) ($admin['id'] ?? 0);
$pingSec = StaffLocation::pingSeconds();
$method  = strtoupper((string) ($_SERVER['REQUEST_METHOD'] ?? 'GET'));

if ($method === 'GET') {
    alOut(['ok' => true, 'data' => StaffLocation::state($me) + ['pingSec' => $pingSec]]);
}
if ($method !== 'POST') {
    alErr('POST only.', 405);
}
if (!Security::verifyCsrf()) {
    alErr('सेसन सकियो — पेज रिलोड गर्नुहोस् · Session expired, reload the page.', 419);
}
// a 15 s batch = 4 a minute; 120 leaves room for retries after a dead zone and the duty taps
if (!Security::rateLimit('agent_loc', 'admin:' . $me, 120, 60)) {
    alErr('एकछिन पर्खनुहोस् · Too many in a minute, wait a moment.', 429);
}

Response::$maxInputBytes = 32 * 1024;
$in     = Response::input();
$action = (string) ($in['action'] ?? '');

try {
    if ($action === 'duty') {
        $on = filter_var($in['on'] ?? false, FILTER_VALIDATE_BOOLEAN);
        if ($on) {
            $st = StaffLocation::state($me);
            if (!$st['consent']) {
                if (!filter_var($in['consent'] ?? false, FILTER_VALIDATE_BOOLEAN)) {
                    alErr('पहिले सूचना पढेर "म सहमत छु" थिच्नुहोस् · Please read the notice and agree first.', 409, 'consent');
                }
                StaffLocation::giveConsent($me);
            }
        }
        $before = StaffLocation::state($me)['onDuty'];
        $res = StaffLocation::setDuty($me, $on);
        if ($before !== $res['onDuty']) {
            Logger::audit('agent.location_duty', 'admin', (string) $me, ['on_duty' => $before], ['on_duty' => $res['onDuty']]);
        }
        alOut(['ok' => true, 'data' => $res + ['pingSec' => $pingSec]]);
    }

    if ($action === 'ping') {
        $points  = is_array($in['points'] ?? null) ? $in['points'] : [];
        $battery = is_numeric($in['battery'] ?? null) ? (int) round((float) $in['battery']) : null;
        $res = StaffLocation::ingest($me, $points, $battery);
        if (!$res['ok']) {
            if (($res['why'] ?? '') === 'off_duty') {
                alErr('तपाईं ड्युटीमा हुनुहुन्न · You are off duty.', 409, 'off_duty');
            }
            alErr('Location not saved.', 409, (string) ($res['why'] ?? ''));
        }
        alOut(['ok' => true, 'data' => ['ack' => $res['ack'], 'stored' => $res['stored'], 'moved' => $res['moved'], 'pingSec' => $pingSec]]);
    }

    alErr('Unknown action.', 400);
} catch (Throwable $e) {
    // no coordinates here - only the failure
    Logger::error('agent-location failed', ['action' => $action, 'e' => $e->getMessage()]);
    alErr('Could not save right now. Try again.', 500);
}
