<?php
/**
 * tests/ops3-crew-inbox-test.php - ops3 (owner 1 Dec 2026): office -> crew messages (CrewInbox),
 * the SOS "office has seen it" reply on resolve, ack, and that the alerts carry the app's shape.
 * Uses one existing schedule (its driver_id is put back) and a temporary driver row.
 *
 *   php -c .claude/php-dev.ini tests/ops3-crew-inbox-test.php
 */
declare(strict_types=1);
define('SHG_CLI_TEST', true);
require_once dirname(__DIR__) . '/includes/bootstrap.php';
require_once INCLUDE_PATH . '/crewinbox.php';
require_once INCLUDE_PATH . '/tripevents.php';

$pass = 0; $fail = 0;
function check(string $name, bool $ok, string $extra = ''): void
{
    global $pass, $fail;
    if ($ok) { $pass++; echo "  PASS  $name\n"; } else { $fail++; echo "  FAIL  $name" . ($extra !== '' ? " — $extra" : '') . "\n"; }
}

$sched = Database::fetch('SELECT id, driver_id FROM schedules ORDER BY id DESC LIMIT 1');
if ($sched === null) { echo "  SKIP  no schedule in the test database\n"; exit(0); }
$SID = (int) $sched['id'];
$oldDriver = $sched['driver_id'];
$PHONE = '919999000301';
$cleanup = static function () use ($PHONE, $SID, $oldDriver): void {
    foreach (Database::fetchAll('SELECT id FROM drivers WHERE phone = :p', ['p' => $PHONE]) as $d) {
        Database::run('DELETE FROM crew_alerts WHERE driver_id = :d', ['d' => (int) $d['id']]);
        Database::run("DELETE FROM driver_events WHERE driver_ref = :r", ['r' => 'D' . (int) $d['id']]);
        Database::run('DELETE FROM drivers WHERE id = :d', ['d' => (int) $d['id']]);
    }
    Database::run('UPDATE schedules SET driver_id = :d WHERE id = :s', ['d' => $oldDriver, 's' => $SID]);
};
$cleanup();
Settings::set('crew_alerts_on', '1', 'bool', 'driver'); Settings::flush();
CrewInbox::reset();

$did = (int) Database::insert('drivers', ['full_name' => 'Ops3 Test Crew', 'phone' => $PHONE, 'role' => 'conductor', 'is_active' => 1]);
Database::run('UPDATE schedules SET driver_id = :d WHERE id = :s', ['d' => $did, 's' => $SID]);

echo "-- 1. send + forDriver shape --\n";
check('switch + table ready', CrewInbox::on());
check('the trip\'s driver is in its crew', in_array($did, CrewInbox::crewOf($SID)['driverIds'], true));
$n = CrewInbox::send($SID, 'office_msg', '📨 अफिसबाट सन्देश · From the office', 'अफिसमा फोन गर्नुहोस् <b>x</b>', '+977 9866201375', true, 1);
check('one row per crew member', $n >= 1, (string) $n);
$a = CrewInbox::forDriver($did);
check('the crew phone gets it', count($a) === 1, json_encode($a, JSON_UNESCAPED_UNICODE));
$x = $a[0] ?? [];
check('app shape: id string "ca<n>", title, body, urgent bool, at', isset($x['id'], $x['title'], $x['body'], $x['urgent'], $x['at']) && str_starts_with((string) $x['id'], 'ca') && $x['urgent'] === true);
check('tel digits only (Call button)', ($x['tel'] ?? '') === '+9779866201375', (string) ($x['tel'] ?? ''));
check('tags stripped from the text', !str_contains((string) ($x['body'] ?? ''), '<b>'));

echo "-- 2. ack --\n";
check('ack marks it read', CrewInbox::ack($did, [(string) ($x['id'] ?? '')]) === 1);
check('a read message is not sent again', CrewInbox::forDriver($did) === []);
check('another driver cannot ack it', CrewInbox::ack($did + 999999, ['ca1']) === 0);

echo "-- 3. SOS resolved -> crew hears 'office has seen it' --\n";
$evId = (int) Database::insert('driver_events', ['schedule_id' => $SID, 'driver_ref' => 'D' . $did, 'kind' => 'sos', 'created_at' => date('Y-m-d H:i:s')]);
check('resolve works', TripEvents::resolve($evId, 1));
$b = CrewInbox::forDriver($did);
check('sos_ack delivered, urgent', count($b) === 1 && ($b[0]['kind'] ?? '') === 'sos_ack' && ($b[0]['urgent'] ?? false) === true, json_encode($b, JSON_UNESCAPED_UNICODE));
check('second resolve sends nothing more', TripEvents::resolve($evId, 1) === false && count(CrewInbox::forDriver($did)) === 1);

echo "-- 4. switch off --\n";
Settings::set('crew_alerts_on', '0', 'bool', 'driver'); Settings::flush();
check('off -> nothing sent, nothing listed', CrewInbox::send($SID, 'office_msg', 'T', 'B', null, false, 1) === 0 && CrewInbox::forDriver($did) === []);
Settings::set('crew_alerts_on', '1', 'bool', 'driver'); Settings::flush();

$cleanup();
echo "\n  $pass passed, $fail failed\n";
exit($fail > 0 ? 1 : 0);
