<?php
/**
 * tests/ops4-duty-sos-test.php - ops4 (owner 1 Dec 2026): CrewDuty::window (MAP #36) and the
 * crew SOS without a running trip (TripEvents::crewSos). Uses one existing route + a temporary
 * bus / schedules / driver; everything is removed at the end.
 *
 *   php -c .claude/php-dev.ini tests/ops4-duty-sos-test.php
 */
declare(strict_types=1);
define('SHG_CLI_TEST', true);
require_once dirname(__DIR__) . '/includes/bootstrap.php';
require_once INCLUDE_PATH . '/crewduty.php';
require_once INCLUDE_PATH . '/tripevents.php';

$pass = 0; $fail = 0;
function check(string $name, bool $ok, string $extra = ''): void
{
    global $pass, $fail;
    if ($ok) { $pass++; echo "  PASS  $name\n"; } else { $fail++; echo "  FAIL  $name" . ($extra !== '' ? " — $extra" : '') . "\n"; }
}

$route = Database::fetch("SELECT id, dep_time, arr_time, day_offset FROM routes WHERE is_active = 1 AND arr_time IS NOT NULL ORDER BY id LIMIT 1");
if ($route === null) { echo "  SKIP  no active route with an arrival time\n"; exit(0); }
$PHONE = '919999000401';
$BUSNO = 'OPS4-TEST-BUS';
$cleanup = static function () use ($PHONE, $BUSNO, $route): void {
    /* review (maps session, 1 Dec): delete the test departure by route + date + slot FIRST - once the
       bus row is gone its bus_id is NULL and a "WHERE bus_id" delete leaves an orphan that breaks the
       next run on uq_schedule_route_date_slot */
    Database::run('DELETE FROM schedules WHERE route_id = :r AND travel_date = :d AND slot = 1', ['r' => (int) $route['id'], 'd' => '2099-03-10']);
    foreach (Database::fetchAll('SELECT id FROM drivers WHERE phone = :p', ['p' => $PHONE]) as $d) {
        Database::run('DELETE FROM driver_events WHERE driver_ref = :r', ['r' => 'D' . (int) $d['id']]);
        Database::run('DELETE FROM drivers WHERE id = :d', ['d' => (int) $d['id']]);
    }
    foreach (Database::fetchAll('SELECT id FROM buses WHERE bus_number = :n', ['n' => $BUSNO]) as $b) {
        Database::run('DELETE FROM schedules WHERE bus_id = :b AND travel_date >= :d', ['b' => (int) $b['id'], 'd' => '2099-01-01']);
        Database::run('DELETE FROM buses WHERE id = :b', ['b' => (int) $b['id']]);
    }
};
$cleanup();
foreach (['driver_duty_before_h' => '3', 'driver_duty_after_h' => '2'] as $k => $v) { Settings::set($k, $v, 'int', 'driver'); }
Settings::flush();

$busId = (int) Database::insert('buses', ['bus_number' => $BUSNO, 'bus_name' => 'Ops4 Test', 'coach_type' => 'sleeper', 'total_seats' => 30, 'is_active' => 0]);
$did   = (int) Database::insert('drivers', ['full_name' => 'Ops4 Test Crew', 'phone' => $PHONE, 'role' => 'conductor', 'is_active' => 1]);
$dep   = substr((string) $route['dep_time'], 0, 5);
$depTs = (int) strtotime('2099-03-10 ' . $dep);
$sid   = (int) Database::insert('schedules', ['route_id' => (int) $route['id'], 'travel_date' => '2099-03-10', 'bus_id' => $busId,
    'status' => 'scheduled', 'is_blocked' => 0, 'slot' => 1]);

echo "-- 1. CrewDuty::window --\n";
$w = CrewDuty::window($busId, $did, $depTs - 5 * 3600);
check('5 h before the departure: state before, from = dep - 3 h', $w['state'] === 'before' && $w['from'] === $depTs - 3 * 3600 && $w['scheduleId'] === $sid, json_encode($w));
$w = CrewDuty::window($busId, $did, $depTs - 2 * 3600);
check('2 h before: on duty', $w['state'] === 'on', json_encode($w));
check('window ends after the arrival + 2 h', $w['to'] !== null && $w['to'] > $depTs + 2 * 3600, json_encode($w));
$w = CrewDuty::window($busId, $did, (int) $w['to'] + 60);
check('after the window: none (no next departure)', $w['state'] === 'none' && $w['from'] === null);
$w = CrewDuty::window($busId, $did, $depTs - 4 * 86400);
check('4 days before: none (never tracked at home)', $w['state'] === 'none');
check('no bus, no assignment: none', CrewDuty::window(null, 0, $depTs)['state'] === 'none');
Database::update('schedules', ['delay_minutes' => 60], 'id = :s', ['s' => $sid]);
$w = CrewDuty::window($busId, $did, $depTs - 5 * 3600);
check('a 60 min delay moves the window', $w['from'] === $depTs + 3600 - 3 * 3600, json_encode($w));
Database::update('schedules', ['delay_minutes' => 0, 'bus_id' => null, 'driver_id' => $did], 'id = :s', ['s' => $sid]);
$w = CrewDuty::window(null, $did, $depTs - 2 * 3600);
check('the office put this person on the trip (no bus): on duty', $w['state'] === 'on' && $w['scheduleId'] === $sid, json_encode($w));

echo "-- 2. SOS without a trip --\n";
$drv = ['driverId' => $did, 'name' => 'Ops4 Test Crew', 'phone' => $PHONE, 'role' => 'conductor', 'deviceId' => 0];
$sent = [];
TripEvents::$send = static function (string $to, string $text, string $purpose) use (&$sent): bool { $sent[] = $purpose; return true; };
$t = ($depTs - 3600) * 1000;
$r = TripEvents::crewSos($drv, $busId, $sid, ['lat' => 23.17, 'lng' => 72.62, 't' => $t], $depTs - 3600);
check('stored, not a repeat', ($r['repeat'] ?? true) === false && (int) ($r['event']['id'] ?? 0) > 0, json_encode($r));
$row = Database::fetch('SELECT * FROM driver_events WHERE id = :i', ['i' => (int) $r['event']['id']]);
check('no live trip, the crew bus label, kind sos, place kept', $row !== null && $row['live_trip_id'] === null && $row['kind'] === 'sos'
    && $row['bus_label'] === $BUSNO && (float) $row['lat'] === 23.17);
check('the office is alerted (bell / WhatsApp path ran)', is_array($r['alert'] ?? null));
$r2 = TripEvents::crewSos($drv, $busId, $sid, ['lat' => 23.17, 'lng' => 72.62, 't' => $t], $depTs - 3590);
check('the same tap re-sent (same phone second) = the stored row, no second alert', ($r2['repeat'] ?? false) === true && $r2['alert'] === null);
$r3 = TripEvents::crewSos($drv, $busId, null, ['lat' => 51.5, 'lng' => -0.1, 't' => $t + 5000], $depTs - 3580);
$row3 = Database::fetch('SELECT lat FROM driver_events WHERE id = :i', ['i' => (int) $r3['event']['id']]);
check('a place outside India / Nepal is dropped, the SOS still stored', $row3 !== null && $row3['lat'] === null);
TripEvents::$send = null;

$cleanup();
echo "\n  $pass passed, $fail failed\n";
exit($fail > 0 ? 1 : 0);
