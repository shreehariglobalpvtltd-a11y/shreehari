<?php
/** app1226 (26 Dec 2026): crew sign-in and live location - PIN closes the default, the lock opens with a new PIN, "wrong bus" and take-over. */
declare(strict_types=1);
require __DIR__ . '/../includes/bootstrap.php';
require_once INCLUDE_PATH . '/driverauth.php';
require_once INCLUDE_PATH . '/easylogin.php';
require_once INCLUDE_PATH . '/livetrips.php';
$pass = 0; $fail = 0;
function check(string $n, bool $ok): void { global $pass, $fail; $ok ? $pass++ : $fail++; echo ($ok ? '  ok   ' : '  FAIL ') . $n . "\n"; }
$ids = []; $sid = 0;
$mk = static function (string $name, string $ph) use (&$ids): int {
    $id = (int) Database::insert('drivers', ['full_name' => $name, 'phone' => $ph, 'role' => 'driver', 'is_active' => 1]);
    $ids[] = $id;
    return $id;
};
try {
    echo "A. sign-in\n";
    $a = $mk('Crewtest Alpha', '9000012261'); $b = $mk('Crewtest Beta', '9000012262');
    check('the default password works before a PIN is set', DriverAuth::login('9000012261', 'Crewtest@' . EasyLogin::YEAR) !== null);
    DriverAuth::setPin($a, '4826');
    check('the PIN works', ($la = DriverAuth::login('9000012261', '4826', 'phone A')) !== null);
    check('the default password is closed once a PIN is set', DriverAuth::login('9000012261', 'Crewtest@' . EasyLogin::YEAR) === null);
    EasyLogin::resetDriver($a, 1);
    check('"reset" opens the default again', DriverAuth::login('9000012261', 'Crewtest@' . EasyLogin::YEAR) !== null);
    for ($i = 0; $i < 6; $i++) { EasyLogin::countFail('d:' . $a); }
    check('six wrong tries lock the driver', EasyLogin::lockedOut('d:' . $a));
    DriverAuth::setPin($a, '4826');
    check('a new PIN ends the wait', !EasyLogin::lockedOut('d:' . $a));
    check('a Devanagari name keeps its vowel signs', EasyLogin::defaultFor('दिलीप सुनार') === 'दिलीप@' . EasyLogin::YEAR);

    echo "B. one departure, two phones\n";
    DriverAuth::setPin($b, '5937');
    $la = DriverAuth::login('9000012261', '4826', 'phone A'); $lb = DriverAuth::login('9000012262', '5937', 'phone B');
    $ch = LiveTrips::choosable();
    foreach ($ch as $c) {
        if (!Database::exists('SELECT 1 FROM live_trips WHERE trip_ref = :r', ['r' => LiveTrips::tripRef((int) $c['scheduleId'])])) { $sid = (int) $c['scheduleId']; break; }
    }
    if ($sid === 0) { echo "  skip B: no departure to start in this database\n"; }
    else {
        check('nobody holds it yet', LiveTrips::liveHolder($sid, $lb['deviceId'], $b) === null);
        $t = LiveTrips::start($a, $la['deviceId'], $sid);
        $h = LiveTrips::liveHolder($sid, $lb['deviceId'], $b);
        check('the second phone is told who runs it', ($h['name'] ?? '') === 'Crewtest Alpha');
        check('the same driver\'s own second phone is not asked', LiveTrips::liveHolder($sid, 999999, $a) === null);
        check('a phone silent for long holds nothing', LiveTrips::liveHolder($sid, $lb['deviceId'], $b, time() + 7200) === null);
        LiveTrips::ingest($t, [['seq' => 1, 't' => time() * 1000, 'lat' => 23.6, 'lng' => 72.4, 'acc' => 10, 'kmh' => 40]]);
        LiveTrips::release(['id' => (int) $t['id'], 'schedule_id' => $sid], $lb['deviceId']);
        check('another phone cannot release it', (string) Database::scalar('SELECT status FROM live_trips WHERE id = :i', ['i' => $t['id']]) === 'running');
        LiveTrips::release(['id' => (int) $t['id'], 'schedule_id' => $sid], $la['deviceId']);
        $r = Database::fetch('SELECT * FROM live_trips WHERE id = :i', ['i' => $t['id']]);
        check('"wrong bus" puts the trip back to not started, not ended', $r['status'] === 'pending' && $r['ended_at'] === null && $r['device_id'] === null);
        check('its wrong place is gone from the passenger map', $r['last_lat'] === null && LiveTrips::fixFor($sid)[0] === null);
        $t2 = LiveTrips::start($b, $lb['deviceId'], $sid);
        check('the right crew starts it as usual', $t2['status'] === 'running' && (int) $t2['device_id'] === $lb['deviceId']);
    }
} finally {
    if ($sid > 0) { Database::run('DELETE FROM live_trips WHERE trip_ref = :r', ['r' => LiveTrips::tripRef($sid)]); }
    foreach ($ids as $i) {
        Database::run("DELETE FROM kv_store WHERE kscope = 'driver_release' AND kkey IN (SELECT CONCAT(id, ':', :s) FROM driver_devices WHERE driver_id = :d)", ['s' => $sid, 'd' => $i]);
        Database::run('DELETE FROM driver_devices WHERE driver_id = :d', ['d' => $i]);
        Database::run('DELETE FROM drivers WHERE id = :d', ['d' => $i]);
    }
}
echo ($fail === 0 ? 'PASS' : 'FAILED') . ": $pass passed, $fail failed\n";
exit($fail === 0 ? 0 : 1);
