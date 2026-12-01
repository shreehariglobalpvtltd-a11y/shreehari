<?php
/**
 * tests/ops3-board-test.php - ops3 (owner 1 Dec 2026): the "board in about 1 hour" alarm
 * (JourneyNotify::boardingReminders). Fake candidate rows + the push / status seams; the
 * journey_notices claims are real rows (removed at the end).
 *
 *   php -c .claude/php-dev.ini tests/ops3-board-test.php
 */
declare(strict_types=1);
define('SHG_CLI_TEST', true);
require_once dirname(__DIR__) . '/includes/bootstrap.php';
require_once INCLUDE_PATH . '/journeynotify.php';

$pass = 0; $fail = 0;
function check(string $name, bool $ok, string $extra = ''): void
{
    global $pass, $fail;
    if ($ok) { $pass++; echo "  PASS  $name\n"; } else { $fail++; echo "  FAIL  $name" . ($extra !== '' ? " — $extra" : '') . "\n"; }
}

$SID = 990301;   // a schedule id no real row uses
$cleanup = static function () use ($SID): void {
    Database::run('DELETE FROM journey_notices WHERE schedule_id = :s', ['s' => $SID]);
};
$cleanup();
foreach (['journey_notify_on' => '1', 'board_1h_on' => '1', 'board_1h_min' => '60', 'journey_wa_fallback_on' => '0'] as $k => $v) {
    Settings::set($k, $v, $k === 'board_1h_min' ? 'int' : 'bool', 'journey');
}
Settings::flush();

$now = (int) strtotime('2099-06-10 14:00:00');
$row = static function (int $id, string $label, int $delay = 0) use ($SID): array {
    return ['id' => $id, 'pnr' => 'OPS3-' . $id, 'contact_phone' => '9000000000', 'status' => 'confirmed',
        'schedule_id' => $SID, 'leg_date' => '2099-06-10', 'boarding_stop' => $label, 'boarding_time' => null,
        'eff_dep_time' => '13:00:00', 'dep_time' => '13:00:00', 'slot' => 1, 'route_id' => 0, 'delay_minutes' => $delay];
};
$pushes = [];
JourneyNotify::$pushFn = static function (int $bid, array $p, string $event, int $ttl, array $opt) use (&$pushes): array {
    $pushes[] = ['bid' => $bid, 'p' => $p, 'event' => $event, 'ttl' => $ttl];
    return ['sent' => 1, 'failed' => 0, 'skipped' => 0];
};
$fake = [];
JourneyNotify::$statusFn = static function (array $b, int $now) use (&$fake): array { return $fake[(int) $b['id']] ?? ['live' => false]; };

echo "-- 1. timetable: due in the 55..65 min window, once --\n";
$rows = [
    $row(910001, 'S Hari Parking, Nana Chiloda @ 15:00 [23.171,72.623]'),          // 60 min -> due
    $row(910002, 'Surat — Kamrej @ 16:30'),                                           // 150 min -> not yet
    $row(910003, 'Mehsana @ 14:10'),                                                  // 10 min -> past the window
    $row(910004, 'Baroda @ 14:05', 55),                                               // 5 + 55 delay = 60 -> due
];
$r = JourneyNotify::boardingReminders($now, $rows);
check('2 due (60 min, and 5 min + 55 delay)', ($r['due'] ?? 0) === 2, json_encode($r));
check('both by timetable', ($r['timetable'] ?? 0) === 2 && ($r['gps'] ?? 0) === 0);
check('2 pushes sent', count($pushes) === 2 && ($r['sent'] ?? 0) === 2);
$p0 = $pushes[0]['p'] ?? [];
check('alarm payload: requireInteraction + alarm + long vibrate', ($p0['requireInteraction'] ?? false) === true && ($p0['alarm'] ?? 0) === 1 && ($p0['vibrate'] ?? []) === JourneyNotify::ALARM_VIBRATE);
check('pickup map link from the label pin', ($p0['mapUrl'] ?? '') === 'https://www.google.com/maps/search/?api=1&query=23.171,72.623', (string) ($p0['mapUrl'] ?? ''));
check('labelled timetable in Nepali + English', str_contains((string) ($p0['body'] ?? ''), 'तालिका अनुसार') && str_contains((string) ($p0['body'] ?? ''), 'by timetable'), (string) ($p0['body'] ?? ''));
check('title says ~60 min', str_contains((string) ($p0['title'] ?? ''), '60'), (string) ($p0['title'] ?? ''));
check('one updating notification per ticket (tag)', ($p0['tag'] ?? '') === 'shg-trip-ops3-910001');
$pushes = [];
$r2 = JourneyNotify::boardingReminders($now + 180, $rows);   // the next cron run, 3 min later
check('the next run does not ring again (journey_notices claim)', count($pushes) === 0, json_encode($r2));

echo "-- 2. GPS ETA wins when the coach is live --\n";
$cleanup(); $pushes = [];
$rows = [$row(910011, 'Kamrej @ 13:30'), $row(910012, 'Bharuch @ 23:30')];   // 911: timetable time PASSED 30 min ago (late bus, no delay typed)...
$fake[910011] = ['live' => true, 'etaMin' => 58, 'stop' => 'Kamrej'];   // ...GPS says 58 min
$fake[910012] = ['live' => true, 'etaMin' => 60, 'stop' => 'Bharuch'];  // 912: 9.5 h away by timetable - never looked up
$r = JourneyNotify::boardingReminders($now, $rows);
check('late coach: due by GPS although the timetable time has passed', ($r['due'] ?? 0) === 1 && ($r['gps'] ?? 0) === 1 && ($pushes[0]['bid'] ?? 0) === 910011, json_encode($r));
check('labelled GPS', str_contains((string) ($pushes[0]['p']['body'] ?? ''), 'GPS'));
check('no pin in the label = no map button', !isset($pushes[0]['p']['mapUrl']));

echo "-- 3. never for a passenger already on board, or when the live coach passed the pickup --\n";
$cleanup(); $pushes = [];
$rows = [$row(910021, 'Mehsana @ 15:00'), $row(910022, 'Palanpur @ 15:00')];
$fake[910021] = ['live' => true, 'onBoard' => true, 'etaMin' => null];
$fake[910022] = ['live' => true, 'pickupPassed' => true, 'etaMin' => null];
$r = JourneyNotify::boardingReminders($now, $rows);
check('nobody rung', count($pushes) === 0 && ($r['due'] ?? 0) === 0, json_encode($r));

echo "-- 4. switches --\n";
Settings::set('board_1h_on', '0', 'bool', 'journey'); Settings::flush();
$r = JourneyNotify::boardingReminders($now, [$row(910031, 'Mehsana @ 15:00')]);
check('board_1h_on = 0 -> skipped', isset($r['skipped']));
Settings::set('board_1h_on', '1', 'bool', 'journey'); Settings::flush();

echo "-- 5. stopMapUrl guards --\n";
check('outside India/Nepal -> no link', JourneyNotify::stopMapUrl('X [51.5,-0.12]') === '');
check('no pin -> no link', JourneyNotify::stopMapUrl('Surat — Kamrej @ 16:30') === '');

JourneyNotify::reset();
$cleanup();
Settings::set('journey_wa_fallback_on', '1', 'bool', 'journey'); Settings::flush();
echo "\n  $pass passed, $fail failed\n";
exit($fail > 0 ? 1 : 0);
