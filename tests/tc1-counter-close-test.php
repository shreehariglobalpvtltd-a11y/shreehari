<?php
/**
 * =====================================================================
 *  tc1-counter-close-test.php — tc1 (6 Dec 2026, owner).
 *  Counter closing time per town for TODAY's daily bus:
 *    NPJ 18:00 Nepal time, AMD (Nana Chiloda) 22:00, Surat 15:00;
 *    every other pickup keeps "pickup - boarding_cutoff_minutes".
 *  Settings are injected in memory only (never written). Read-only.
 *
 *     php -c .claude/php-dev.ini tests/tc1-counter-close-test.php
 * =====================================================================
 */
declare(strict_types=1);
if (PHP_SAPI !== 'cli') { http_response_code(403); exit('CLI only.'); }

require_once dirname(__DIR__) . '/includes/bootstrap.php';

$PASS = 0; $FAIL = 0;
function check(string $l, bool $ok, string $extra = ''): void {
    global $PASS, $FAIL;
    if ($ok) { $PASS++; echo "  PASS  $l" . ($extra !== '' ? " — $extra" : '') . "\n"; }
    else     { $FAIL++; echo "  FAIL  $l" . ($extra !== '' ? " — $extra" : '') . "\n"; }
}
function fakeSetting(string $key, ?string $value, string $type = 'json'): void {
    Settings::get('__warm__');
    $rc = new ReflectionClass('Settings');
    $c  = $rc->getProperty('cache'); $c->setAccessible(true);
    $d  = $rc->getProperty('decoded'); $d->setAccessible(true);
    $cache = $c->getValue(); $dec = $d->getValue();
    if ($value === null) { unset($cache[$key]); } else { $cache[$key] = ['value' => $value, 'type' => $type, 'public' => false]; }
    unset($dec[$key]);
    $c->setValue(null, $cache); $d->setValue(null, $dec);
    Boarding::resetCounterClose();
}

$today = todayISO();
$ist   = new DateTimeZone('Asia/Kolkata');
$npt   = new DateTimeZone('Asia/Kathmandu');
$at    = static fn(string $hm, DateTimeZone $tz): int => (new DateTimeImmutable($today . ' ' . $hm . ':00', $tz))->getTimestamp();

echo "1. default rules (no settings row)\n";
fakeSetting('counter_close_times', null);
$rules = Boarding::counterCloseTimes();
check('three towns by default', count($rules) === 3, json_encode($rules));

$npj = Boarding::townClose('Nepalgunj Office · Puspalal Chowk', $today, $at('17:59', $npt));
check('NPJ open at 17:59 Nepal time', $npj !== null && $npj['closed'] === false && $npj['at'] === '18:00' && $npj['tz'] === 'Asia/Kathmandu');
$npj = Boarding::townClose('Nepalgunj Office · Puspalal Chowk', $today, $at('18:00', $npt));
check('NPJ closed at 18:00 Nepal time', $npj !== null && $npj['closed'] === true && str_contains($npj['reason'], '18:00'));

$amd = 'S Hari Parking, Nana Chiloda (Amd) @ 23:00 [23.171,72.623]';
check('AMD open at 21:59 IST', (Boarding::townClose($amd, $today, $at('21:59', $ist))['closed'] ?? null) === false);
check('AMD closed at 22:00 IST', (Boarding::townClose($amd, $today, $at('22:00', $ist))['closed'] ?? null) === true);
check('"Ahmedabad" (Other pickup town) = AMD rule', (Boarding::townClose('Ahmedabad', $today, $at('21:00', $ist))['at'] ?? '') === '22:00');

check('Surat open at 14:59 IST', (Boarding::townClose('Surat', $today, $at('14:59', $ist))['closed'] ?? null) === false);
check('Surat closed at 15:00 IST', (Boarding::townClose('Surat', $today, $at('15:00', $ist))['closed'] ?? null) === true);

echo "2. other towns keep the old rule\n";
foreach (['Kamrej', 'Vadodara', 'Emli Bhupal', 'Mehsana', 'Rupaidiha', 'Nadiad', 'Anand', 'Bharuch', 'Ankleshwar', 'Palanpur'] as $t) {
    check("$t has no town clock", Boarding::townClose($t, $today) === null);
}

echo "3. only today\n";
$tomorrow = date('Y-m-d', strtotime($today . ' +1 day'));
check('tomorrow: no town clock', Boarding::townClose('Surat', $tomorrow) === null);

echo "4. settings: string value, aliases, off\n";
fakeSetting('counter_close_times', '{"vadodara|baroda":"16:30"}');
check('custom: Vadodara 16:30 (India time)', (Boarding::townClose('Vadodara', $today)['at'] ?? '') === '16:30' && (Boarding::townClose('Vadodara', $today)['tz'] ?? '') === 'Asia/Kolkata');
check('custom: alias baroda', (Boarding::townClose('Baroda Bus Stand', $today)['at'] ?? '') === '16:30');
check('custom: Surat no longer listed', Boarding::townClose('Surat', $today) === null);
fakeSetting('counter_close_times', '{"surat":"25:00","":"10:00"}');
check('bad time / empty key ignored', Boarding::counterCloseTimes() === []);
fakeSetting('counter_close_times', '{}');
check("'{}' switches it off", Boarding::counterCloseTimes() === [] && Boarding::townClose('Surat', $today) === null);

echo "5. sales clock default: r7 18:00 Nepal\n";
fakeSetting('sales_close_clock', null);
$c = Boarding::clockClose(['route_code' => 'r7', 'from_city' => 'Rupaidiha', 'to_city' => 'Surat'], $today, 'counter', null, $at('17:59', $npt));
check('r7 counter open 17:59 NPT', $c !== null && $c['closed'] === false && $c['at'] === '18:00');
$c = Boarding::clockClose(['route_code' => 'r7'], $today, 'agent', null, $at('18:00', $npt));
check('r7 agent closed 18:00 NPT', $c !== null && $c['closed'] === true);
check('office never', Boarding::clockClose(['route_code' => 'r7'], $today, 'office') === null);

echo "6. tc1b: a town's time never outlives the bus at that stop\n";
fakeSetting('counter_close_times', null);
$surat13 = $at('13:00', $ist);
$c = Boarding::townClose('Surat', $today, $at('12:59', $ist), $surat13);
check('Surat pickup open 12:59 (bus 13:00)', $c !== null && $c['closed'] === false && $c['at'] === '13:00');
$c = Boarding::townClose('Surat', $today, $at('13:00', $ist), $surat13);
check('Surat pickup closed 13:00 even though the counter clock is 15:00', $c !== null && $c['closed'] === true && str_contains($c['reason'], 'already left'));
$c = Boarding::townClose($amd, $today, $at('22:10', $ist), $at('23:00', $ist));
check('AMD: 22:00 counter clock still earlier than the 23:00 bus', $c !== null && $c['closed'] === true && $c['at'] === '22:00');

echo "7. tc1b: the seller's own desk closes today's bus\n";
$r2 = ['route_code' => 'r2', 'from_city' => 'Surat', 'to_city' => 'Rupaidiha'];
$r7 = ['route_code' => 'r7', 'from_city' => 'Rupaidiha', 'to_city' => 'Surat'];
$PID = getmypid();
$uname = 'zztest_tc1_' . $PID;
Database::query("INSERT INTO admins (username, password_hash, full_name, role, is_active) VALUES (:u, 'x', 'tc1 test', 'counter', 0)", ['u' => $uname]);
$aid = (int) Database::scalar('SELECT id FROM admins WHERE username = :u', ['u' => $uname]);
$hadProfile = (int) Database::scalar('SELECT COUNT(*) FROM admin_profiles WHERE admin_id = :a', ['a' => $aid]);
if ($hadProfile === 0) {
    Database::query('INSERT INTO admin_profiles (admin_id, counter_code) VALUES (:a, :c)', ['a' => $aid, 'c' => 'SRT']);
} else {
    Database::query('UPDATE admin_profiles SET counter_code = :c WHERE admin_id = :a', ['a' => $aid, 'c' => 'SRT']);
}
try {
    if (class_exists('CounterDesk') && method_exists('CounterDesk', 'flush')) { CounterDesk::flush(); }
    $d = Boarding::deskClose($aid, $r2, $today, $at('14:59', $ist));
    check('SRT desk open 14:59 on r2', $d !== null && $d['closed'] === false && $d['desk'] === 'SRT');
    $d = Boarding::deskClose($aid, $r2, $today, $at('15:00', $ist));
    check('SRT desk closed 15:00 on r2', $d !== null && $d['closed'] === true && str_contains($d['reason'], 'SRT'));
    check('SRT desk: r7 (the run to India) untouched', Boarding::deskClose($aid, $r7, $today, $at('16:00', $ist)) === null);
    check('SRT desk: tomorrow untouched', Boarding::deskClose($aid, $r2, $tomorrow) === null);
    Database::query('UPDATE admin_profiles SET counter_code = :c WHERE admin_id = :a', ['a' => $aid, 'c' => 'NPJ']);
    if (method_exists('CounterDesk', 'flush')) { CounterDesk::flush(); }
    $d = Boarding::deskClose($aid, $r7, $today, $at('18:00', $npt));
    check('NPJ desk closed 18:00 Nepal time on r7', $d !== null && $d['closed'] === true);
    check('NPJ desk: r2 untouched', Boarding::deskClose($aid, $r2, $today) === null);
    Database::query('UPDATE admin_profiles SET counter_code = :c WHERE admin_id = :a', ['a' => $aid, 'c' => 'MSA']);
    if (method_exists('CounterDesk', 'flush')) { CounterDesk::flush(); }
    check('MSA desk (no rule): untouched', Boarding::deskClose($aid, $r2, $today) === null);
    check('no seller: untouched', Boarding::deskClose(null, $r2, $today) === null);
} finally {
    Database::query('DELETE FROM admin_profiles WHERE admin_id = :a', ['a' => $aid]);
    Database::query('DELETE FROM admins WHERE id = :a', ['a' => $aid]);
}

echo "\n$PASS passed, $FAIL failed\n";
exit($FAIL === 0 ? 0 : 1);
