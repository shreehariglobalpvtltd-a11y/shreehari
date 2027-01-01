<?php
/** tc1-trip-close-test.php (1 Jan 2027) - conductor per trip, trip close, and the backup check. Test databases only; its rows are taken out again. */
declare(strict_types=1);
if (PHP_SAPI !== 'cli') { http_response_code(403); exit('CLI only.'); }
require_once dirname(__DIR__) . '/includes/bootstrap.php';
foreach (['fare', 'seats', 'tripclose', 'crewduty', 'crewinbox', 'livetrips', 'challanpng', 'chalanipng', 'backupjob', 'restorecheck', 'dbdump'] as $f) { require_once INCLUDE_PATH . "/$f.php"; }
if (stripos(DB_NAME, 'test') === false) { exit("Refusing: not a test database.\n"); }
$pass = 0; $fail = 0;
function check(string $n, bool $ok, mixed $x = ''): void { global $pass, $fail; $ok ? $pass++ : $fail++; echo ($ok ? '  ok    ' : '  FAIL  ') . $n . ($ok || $x === '' ? '' : ' - ' . mb_substr(is_string($x) ? $x : json_encode($x, JSON_UNESCAPED_UNICODE), 0, 300)) . "\n"; }
function refuses(string $n, callable $f, string $has = ''): void { try { $f(); check($n, false, 'it was accepted'); } catch (RuntimeException $e) { check($n, !$e instanceof PDOException && ($has === '' || str_contains($e->getMessage(), $has)), $e->getMessage()); } }
$me = 1; $adm = ['id' => 1, 'role' => 'superadmin', 'is_active' => 1];
$sch = []; $drv = []; $bus = []; $bid = 0; $tmp = '';
$r = (int) Database::scalar('SELECT id FROM routes WHERE is_active = 1 ORDER BY id LIMIT 1', [], 0);
$D = addDaysISO(todayISO(), -10);
try {
    $bus[] = $b = (int) Database::insert('buses', ['bus_number' => 'TC1-BUS', 'bus_name' => 'TC1', 'coach_type' => 'sleeper', 'total_seats' => 36, 'is_active' => 1]);
    $mkS = static function (string $d, int $slot) use (&$sch, $r, $b): int { return $sch[] = (int) Database::insert('schedules', ['route_id' => $r, 'travel_date' => $d, 'slot' => $slot, 'bus_id' => $b, 'status' => 'departed', 'total_seats' => 36]); };
    $mkD = static function (string $n, string $ph, string $role, ?int $bus = null) use (&$drv): int { return $drv[] = (int) Database::insert('drivers', ['full_name' => $n, 'phone' => $ph, 'role' => $role, 'bus_id' => $bus, 'is_active' => 1]); };
    $s1 = $mkS($D, 91); $s2 = $mkS(todayISO(), 92);

    /* conductor */
    check('nobody yet', TripCrew::of($s1) === null);
    $c1 = $mkD('Tc Conductor One', '9000077001', 'conductor', $b);
    $x = TripCrew::of($s1); check("the bus's own conductor by itself", $x !== null && $x['id'] === $c1 && $x['auto'] === true, $x);
    $c2 = $mkD('Tc Conductor Two', '9000077002', 'conductor', $b); check('two on one bus: not guessed', TripCrew::of($s1) === null);
    $c3 = $mkD('Tc Conductor Three', '9000077003', 'conductor'); $d1 = $mkD('Tc Driver', '9000077004', 'driver');
    TripCrew::assign($s1, $c3, $me); TripCrew::assign($s2, $c3, $me); $x = TripCrew::of($s1); check('picked for one trip', $x['id'] === $c3 && $x['auto'] === false);
    Database::update('schedules', ['driver_id' => $d1], 'id = :i', ['i' => $s1]);
    refuses('the driver is not the conductor too', static fn() => TripCrew::assign($s1, $d1, $me)); refuses('an unknown person is refused', static fn() => TripCrew::assign($s1, 99999999, $me)); refuses('an unknown trip is refused', static fn() => TripCrew::assign(99999999, $c3, $me));
    $sh = TripCrew::forSheet(['driver_name' => 'Tc Driver', 'driver_phone' => '9000077004'], $s1); check('both on the chalani', $sh['driver_name'] === 'Tc / Tc' && $sh['driver_phone'] === '9000077004 / 9000077003', $sh);
    $sh = TripCrew::forSheet(['driver_name' => null, 'driver_phone' => null], $s2); check('only a conductor: his name and number', $sh['driver_name'] === 'Tc Conductor Three' && $sh['driver_phone'] === '9000077003', $sh);
    $cs = ChallanPng::schedule($s1); check('challan keeps the driver number and adds the conductor', $cs['driver_phone'] === '9000077004' && $cs['conductor_phone'] === '9000077003', $cs);
    check('crew messages reach the conductor', in_array($c3, CrewInbox::crewOf($s2)['driverIds'], true) && !in_array(0, CrewInbox::crewOf($s2)['driverIds'], true));
    $dep = (int) strtotime(todayISO() . ' ' . Database::scalar('SELECT dep_time FROM routes WHERE id = :i', ['i' => $r]));
    check('duty hours follow the trip', CrewDuty::window(null, $c3, $dep + 600)['scheduleId'] === $s2 && CrewDuty::window(null, $d1, $dep + 600)['scheduleId'] !== $s2);
    check("the crew phone finds the conductor's trip", (LiveTrips::crewRun($c3, $dep + 600)['scheduleId'] ?? 0) === $s2);

    refuses('the conductor is not made the driver', static fn() => TripCrew::refuseDriver($s2, $c3)); Database::update('drivers', ['bus_id' => null], 'id = :i', ['i' => $c2]); Database::update('schedules', ['conductor_id' => null, 'driver_id' => $c1], 'id = :i', ['i' => $s2]);
    check('the bus conductor driving this trip is not shown twice', TripCrew::of($s2) === null); Database::update('schedules', ['conductor_id' => $c3, 'driver_id' => null], 'id = :i', ['i' => $s2]);

    /* close */
    $bid = (int) Database::insert('bookings', ['pnr' => 'SHG-2099-90601', 'contact_phone' => '9000066011', 'contact_country_code' => '91', 'status' => 'confirmed', 'total_amount' => 4400, 'source' => 'counter', 'is_cod' => 1]);
    $lid = (int) Database::insert('booking_legs', ['booking_id' => $bid, 'schedule_id' => $s1, 'leg_type' => 'outbound', 'travel_date' => $D, 'fare_per_seat' => 2200, 'seat_count' => 2, 'leg_total' => 4400]);
    foreach (['L1', 'L2'] as $i => $seat) { Database::insert('booking_passengers', ['booking_id' => $bid, 'leg_id' => $lid, 'passenger_ref' => 'TC1-' . $bid . '-' . $i, 'seat_no' => $seat, 'full_name' => 'Tc Rider ' . $i, 'is_primary' => $i === 0 ? 1 : 0, 'boarded_at' => $i === 0 ? $D . ' 14:00:00' : null]); }
    Database::insert('payments', ['payment_ref' => 'TC1-' . $bid, 'booking_id' => $bid, 'amount' => 4400, 'method' => 'cod', 'status' => 'cod_pending']);
    $ex = TripExpense::add($adm, $s1, 'diesel', 1000);
    $row = static fn(): ?array => array_values(array_filter(TripClose::open(), static fn(array $t): bool => (int) $t['id'] === $s1))[0] ?? null;
    $o = $row(); check('a finished trip waits to be closed', $o !== null && $o['f']['seats'] === 2 && $o['f']['boarded'] === 1 && $o['f']['income'] === 4400.0 && $o['f']['expenses'] === 1000.0 && $o['f']['due'] === 4400.0, $o['f'] ?? null);
    check('what to look at is said', count($o['warn'] ?? []) === 2, $o['warn'] ?? null);
    check('a trip on the road is not listed', array_filter(TripClose::open(), static fn(array $t): bool => (int) $t['id'] === $s2) === []);
    refuses('a bus still on the road is not closed', static fn() => TripClose::close($s2, '', '', $me), 'बाटोमा'); refuses('a wrong amount is refused', static fn() => TripClose::close($s1, 'abc', '', $me)); refuses('a minus amount is refused', static fn() => TripClose::close($s1, '-5', '', $me));
    $n0 = MoneyBook::profit($D, $D);
    TripClose::close($s1, '४,०००', 'ok', $me); TripClose::close($s1, '9', 'again', $me);
    $c = TripClose::live($s1); check('pressed twice: one close, the first', (int) Database::scalar('SELECT COUNT(*) FROM trip_closes WHERE schedule_id = :s', ['s' => $s1], 0) === 1 && (float) $c['cash_handed'] === 4000.0 && (int) $c['conductor_id'] === $c3 && (int) $c['driver_id'] === $d1, $c);
    check('a close moves no money', MoneyBook::profit($D, $D) === $n0); check('it leaves the list', $row() === null);
    check("the trip's own status is not touched", Database::scalar('SELECT status FROM schedules WHERE id = :i', ['i' => $s1]) === 'departed');
    refuses('no new cost after the close', static fn() => TripExpense::add($adm, $s1, 'toll', 50), 'बन्द'); refuses('none from the crew phone', static fn() => TripExpense::addByDriver($d1, $s1, 'toll', 50)); refuses('no change', static fn() => TripExpense::update($adm, $ex, 'diesel', 900), 'बन्द'); refuses('no delete', static fn() => TripExpense::remove($adm, $ex), 'बन्द');
    Database::update('booking_legs', ['leg_total' => 2200], 'id = :i', ['i' => $lid]);
    $cl = array_values(array_filter(TripClose::closed(), static fn(array $z): bool => (int) $z['schedule_id'] === $s1))[0]; check('income that changed later is shown, the close stays', count($cl['moved']) === 1 && (float) $cl['income'] === 4400.0, $cl['moved']);
    check('an old close is found by its date', in_array($s1, array_map('intval', array_column(TripClose::closed(60, $D), 'schedule_id')), true) && TripClose::closed(60, '2001-01-01') === []);
    refuses('opening again asks why', static fn() => TripClose::reopen((int) $c['id'], '', $me)); TripClose::reopen((int) $c['id'], 'diesel bill came', $me); refuses('not twice', static fn() => TripClose::reopen((int) $c['id'], 'again', $me));
    TripExpense::update($adm, $ex, 'diesel', 900); TripClose::close($s1, '', '', $me); $h = array_filter(TripClose::closed(), static fn(array $z): bool => (int) $z['schedule_id'] === $s1);
    check('closed again: both closes are kept', count($h) === 2 && (float) TripClose::live($s1)['expenses'] === 900.0 && TripClose::live($s1)['cash_handed'] === null);

    /* backup check */
    if (!in_array('--no-restore', $argv, true)) {
        $before = [(int) Database::scalar('SELECT COUNT(*) FROM bookings', [], 0), (int) Database::scalar('SELECT COUNT(*) FROM settings', [], 0)];
        $d = DbDump::run('tc1 test'); $tmp = $d['path'];
        $q = RestoreCheck::run($d['file']); check('a good backup passes, every table counted', $q['ok'] && $q['tables'] === $d['tables'] && $q['rows'] === $d['rows'] && $q['counts']['bookings'] === $before[0], $q);
        check('the check database is gone again', Database::fetchAll("SHOW DATABASES LIKE '" . RestoreCheck::dbName() . "'") === []);
        check('the working database is untouched', Database::scalar('SELECT DATABASE()') === DB_NAME && (int) Database::scalar('SELECT COUNT(*) FROM bookings', [], 0) === $before[0]);
        $all = gzdecode((string) file_get_contents($tmp));
        $try = static function (string $sql) use ($tmp): array { file_put_contents($tmp, gzencode($sql, 1)); return RestoreCheck::run(basename($tmp)); };
        $q = $try(substr($all, 0, (int) (strlen($all) * 0.6))); check('a cut file fails', !$q['ok'], $q);
        $q = $try("SET NAMES utf8mb4;\nDROP DATABASE `" . DB_NAME . "`;\nSET FOREIGN_KEY_CHECKS=1;\n"); check('a strange line is never run', !$q['ok'] && str_contains($q['error'], 'Unknown line') && Database::scalar('SELECT COUNT(*) FROM bookings', [], 0) == $before[0], $q);
        foreach (['INSERT INTO `bookings` (`id`) VALUES (1); DROP TABLE `' . DB_NAME . '`.`trip_closes`;', 'DROP TABLE IF EXISTS `x`, `' . DB_NAME . '`.`trip_closes`;', 'CREATE TRIGGER `t` BEFORE INSERT ON `' . DB_NAME . '`.`trip_closes` FOR EACH ROW SET @a = 1;', 'DROP TABLE IF EXISTS `x`, `y`;'] as $k => $evil) { $q = $try($evil . "\nSET FOREIGN_KEY_CHECKS=1;\n"); check('a hidden statement changes nothing ' . $k, !$q['ok'] && TripClose::live($s1) !== null && Database::fetchAll("SHOW TRIGGERS LIKE 'trip_closes'") === [], $q); }
        $q = RestoreCheck::run('../config/config.php'); check('only a backup file is opened', !$q['ok']);
        check('the page shows the last result', RestoreCheck::last()['ok'] === false && in_array('check', BackupJob::ACTIONS, true));
    }
} catch (Throwable $e) { check('no error', false, $e->getMessage() . ' @ ' . basename($e->getFile()) . ':' . $e->getLine()); }
if ($tmp !== '') { @unlink($tmp); Database::run('DELETE FROM backups WHERE filename = :f', ['f' => basename($tmp)]); }
Database::run("DELETE FROM settings WHERE skey = '" . RestoreCheck::KEY . "'");
if ($bid) { foreach (['payments', 'booking_passengers', 'booking_legs'] as $t) { Database::run("DELETE FROM $t WHERE booking_id = :b", ['b' => $bid]); } Database::run('DELETE FROM bookings WHERE id = :b', ['b' => $bid]); }
foreach ($sch as $i) { foreach (['trip_closes', 'trip_expenses'] as $t) { Database::run("DELETE FROM $t WHERE schedule_id = :s", ['s' => $i]); } Database::run('DELETE FROM schedules WHERE id = :s', ['s' => $i]); }
foreach ($drv as $i) { Database::run('DELETE FROM drivers WHERE id = :s', ['s' => $i]); } foreach ($bus as $i) { Database::run('DELETE FROM buses WHERE id = :s', ['s' => $i]); }
echo "\n$pass ok, $fail failed\n"; exit($fail ? 1 : 0);
