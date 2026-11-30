<?php
/**
 * admin/api/pickup-calls.php - the pickup call list (journey1, owner 30 Nov 2026, #56a; includes/pickupcalls.php).
 *
 *   GET                 {tasks:[{id, stop, dueAt, minutes, basis, basisLabel, bus, date, total, left}]}   open tasks I may see
 *   GET ?t=<id>         {task:{id, stop, dueAt, minutes, basis, basisLabel, fixAgeSec, bus, date, closed, closeReason},
 *                        pax:[{bookingId, pnr, status, live, names[], seats[], phone, wa, boarded, pay|null, mark|null}]}
 *   POST {action:'mark',   task, booking, status, note?}   status = coming | no_answer | not_coming | wrong_number
 *   POST {action:'called', task, booking}                   the 📞 button was tapped (never wipes an answer)
 *
 * Every write: POST + CSRF (X-CSRF-Token) + a per-person rate limit + a 16 KB body cap.
 * SCOPE on the server (PickupCalls::scope / mayView / mark): an agent sees and marks only own tasks and
 * only bookings they sold; a counter only its own desk's tasks; the office everything. Phone numbers
 * appear only here and on admin/pickup-calls.php, never in an alert or a log line.
 */
declare(strict_types=1);

require dirname(__DIR__) . '/_guard.php';
$admin = admin_boot('pickups.call');
require_once INCLUDE_PATH . '/pickupcalls.php';

header('Content-Type: application/json; charset=utf-8');
header('Cache-Control: no-store, no-cache, must-revalidate, max-age=0');
header('X-Content-Type-Options: nosniff');

function pcOut(array $payload, int $code = 200): never
{
    http_response_code($code);
    echo json_encode($payload, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    exit;
}
function pcErr(string $error, int $code = 400, string $why = ''): never
{
    pcOut(['ok' => false, 'error' => $error, 'code' => $code] + ($why !== '' ? ['why' => $why] : []), $code);
}

if (!PickupCalls::ready()) {
    pcErr('Not set up on this server yet (upgrade-2026-11-30-journey1-pickup-calls.sql).', 503, 'not_ready');
}
if (PickupCalls::scope($admin)['kind'] === 'none') {
    pcErr('तपाईंको काउन्टर तोकिएको छैन · No desk is set for your login.', 403, 'scope');
}

/** One task as the page reads it (no phone numbers here). */
function pcTask(array $t, int $now): array
{
    $due = (int) strtotime((string) $t['due_at']);
    $bus = '';
    $date = (string) $t['travel_date'];
    $s = Database::fetch('SELECT s.bus_id, r.from_city, r.to_city FROM schedules s JOIN routes r ON r.id = s.route_id WHERE s.id = :i',
        ['i' => (int) $t['schedule_id']]);
    if ($s !== null) {
        $bus = PickupCalls::busLabel((int) ($s['bus_id'] ?? 0), (string) $s['from_city'], (string) $s['to_city']);
    }
    $p = $t['progress'] ?? PickupCalls::progress($t);
    return [
        'id'          => (int) $t['id'],
        'stop'        => (string) $t['stop_name'],
        'dueAt'       => date('c', $due),
        /* journey1 review: the clock as the server (and the first page load) shows it - a phone in Nepal
           (+5:45) would otherwise turn 12:30 into 12:45 on the first refresh */
        'dueHm'       => date('H:i', $due),
        'minutes'     => (int) floor(($due - $now) / 60),
        'basis'       => (string) $t['basis'],
        'basisLabel'  => PickupCalls::basisLabel((string) $t['basis']),
        'fixAgeSec'   => $t['fix_age_sec'] !== null ? (int) $t['fix_age_sec'] : null,
        'updatedAt'   => date('c', (int) strtotime((string) $t['updated_at'])),
        'bus'         => $bus,
        'date'        => $date,
        'closed'      => $t['closed_at'] !== null,
        'closeReason' => (string) ($t['close_reason'] ?? ''),
        'total'       => (int) $p['live'],
        'left'        => (int) $p['left'],
    ];
}

$me     = (int) ($admin['id'] ?? 0);
$now    = time();
$method = strtoupper((string) ($_SERVER['REQUEST_METHOD'] ?? 'GET'));

if ($method === 'GET') {
    if (!Security::rateLimit('pickup_call_get', 'admin:' . $me, 120, 60)) {
        pcErr('एकछिन पर्खनुहोस् · Too many in a minute, wait a moment.', 429);
    }
    $tid = (int) ($_GET['t'] ?? 0);
    if ($tid > 0) {
        $t = PickupCalls::task($tid);
        if ($t === null || !PickupCalls::mayView($admin, $t)) {
            pcErr('यो सूची भेटिएन · This call list was not found.', 404);   // never "exists but not yours"
        }
        pcOut(['ok' => true, 'data' => ['task' => pcTask($t, $now), 'pax' => PickupCalls::pax($t, $admin)]]);
    }
    $list = [];
    foreach (PickupCalls::openFor($admin, $now) as $t) {
        $list[] = pcTask($t, $now);
    }
    pcOut(['ok' => true, 'data' => ['tasks' => $list]]);
}
if ($method !== 'POST') {
    pcErr('POST only.', 405);
}
if (!Security::verifyCsrf()) {
    pcErr('सेसन सकियो — पेज रिलोड गर्नुहोस् · Session expired, reload the page.', 419);
}
if (!Security::rateLimit('pickup_call', 'admin:' . $me, 60, 60)) {
    pcErr('एकछिन पर्खनुहोस् · Too many in a minute, wait a moment.', 429);
}

Response::$maxInputBytes = 16 * 1024;
$in     = Response::input();
$action = (string) ($in['action'] ?? '');
$taskId = (int) ($in['task'] ?? 0);
$bookId = (int) ($in['booking'] ?? 0);

try {
    if ($action === 'mark' || $action === 'called') {
        $status = $action === 'called' ? 'called' : (string) ($in['status'] ?? '');
        if ($action === 'mark' && !isset(PickupCalls::MARKS[$status])) {
            pcErr('Unknown answer.', 422, 'status');
        }
        $r = PickupCalls::mark($admin, $taskId, $bookId, $status, (string) ($in['note'] ?? ''), $now);
        if (!$r['ok']) {
            $why = (string) ($r['why'] ?? '');
            if ($why === 'scope' || $why === 'not_found' || $why === 'not_in_task') {
                pcErr('यो यात्रु तपाईंको सूचीमा छैन · This passenger is not on your list.', 404, $why === 'scope' ? 'not_found' : $why);
            }
            if ($why === 'old') {
                pcErr('यो सूची पुरानो भयो · This list is too old to change.', 409, 'old');
            }
            pcErr('Could not save.', 422, $why);
        }
        pcOut(['ok' => true, 'data' => ['status' => $r['status'] ?? $status, 'closed' => (bool) ($r['closed'] ?? false)]]);
    }
    pcErr('Unknown action.', 400);
} catch (Throwable $e) {
    // no phone numbers or names here - only the failure
    Logger::error('pickup-calls failed', ['action' => $action, 'task' => $taskId, 'e' => $e->getMessage()]);
    pcErr('Could not save right now. Try again.', 500);
}
