<?php
/**
 * admin/api/crew-message.php - ops3 (owner 1 Dec 2026): the office writes to a trip's bus crew.
 * The message lands in CrewInbox and rings the crew's S Hari Driver app on its next reply
 * (alerts[] in ping / busping / me). POST only, CSRF, office roles only (schedules.manage or the
 * owner) - agents and counters never message a crew. The Bus Control form posts here with back=1
 * and is redirected back with a flash; a JSON caller gets JSON.
 */
declare(strict_types=1);

require dirname(__DIR__) . '/_guard.php';
$admin = admin_boot('schedules.view');
require_once INCLUDE_PATH . '/crewinbox.php';

$me   = (int) ($admin['id'] ?? 0);
$form = (string) ($_POST['back'] ?? '') === '1';

function cmDone(bool $form, bool $ok, string $msg, int $code = 200, int $sid = 0): never
{
    if ($form) {
        $_SESSION['bc_flash'] = [$ok ? 'ok' : 'bad', $msg];
        $date = (string) ($_POST['date'] ?? '');
        Response::redirect('admin/bus-control.php?' . http_build_query(['date' => Security::isValidDate($date) ? $date : todayISO(), 'tab' => 'trips'])
            . ($sid > 0 ? '#trip' . $sid : ''));
    }
    http_response_code($ok ? 200 : $code);
    header('Content-Type: application/json; charset=utf-8');
    header('Cache-Control: no-store');
    echo json_encode($ok ? ['ok' => true, 'message' => $msg] : ['ok' => false, 'error' => $msg, 'code' => $code], JSON_UNESCAPED_UNICODE);
    exit;
}

if (strtoupper((string) ($_SERVER['REQUEST_METHOD'] ?? 'GET')) !== 'POST') {
    cmDone(false, false, 'POST only.', 405);
}
if (!Security::verifyCsrf()) {
    cmDone($form, false, 'सेसन सकियो — पेज रिलोड गर्नुहोस् · Session expired, reload the page.', 419);
}
if (!(Auth::isSuperadmin() || Auth::can('schedules.manage'))) {
    cmDone($form, false, 'चालकलाई सन्देश अफिसले मात्र पठाउँछ · Only the office messages the crew.', 403);
}
if (!CrewInbox::on()) {
    cmDone($form, false, 'यो सुविधा बन्द छ · Crew messages are switched off (crew_alerts_on / migration).', 503);
}
if (!Security::rateLimit('crew_message', 'admin:' . $me, 20, 600)) {
    cmDone($form, false, 'धेरै सन्देश भयो — एकछिन पर्खनुहोस् · Too many messages, wait a few minutes.', 429);
}
$sid    = (int) ($_POST['sid'] ?? 0);
$text   = trim((string) ($_POST['text'] ?? ''));
$urgent = !empty($_POST['urgent']);
if ($sid <= 0) {
    cmDone($form, false, 'ट्रिप भेटिएन · Trip not found.', 404);
}
if ($text === '' || mb_strlen($text) > CrewInbox::TEXT_MAX) {
    cmDone($form, false, 'सन्देश लेख्नुहोस् (200 अक्षरसम्म) · Write the message (up to 200 letters).', 422, $sid);
}
$name = trim((string) ($admin['full_name'] ?? ($admin['username'] ?? 'Office')));
$tel  = '';
try {
    require_once INCLUDE_PATH . '/tripevents.php';
    $tel = (string) (TripEvents::config()['officeTel'] ?? '');
} catch (Throwable $e) {
}
$n = CrewInbox::send($sid, 'office_msg', ($urgent ? '🚨 ' : '📨 ') . 'अफिसबाट सन्देश · From the office', $text . ' — ' . $name, $tel, $urgent, $me);
Logger::audit('crew.message', 'schedule', (string) $sid, null, ['urgent' => $urgent, 'to' => $n, 'chars' => mb_strlen($text)], 'office');
if ($n === 0) {
    cmDone($form, false, 'यो बसमा कुनै चालकको फोन जोडिएको छैन (Drivers → कुन बस) · No crew phone is linked to this bus yet.', 409, $sid);
}
cmDone($form, true, '✅ ' . $n . ' जना चालक/सहायकलाई पठाइयो — एप खुल्दा फोन बज्छ · Sent to ' . $n . ' crew; their app rings on its next update.', 200, $sid);
