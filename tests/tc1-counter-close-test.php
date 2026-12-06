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

echo "\n$PASS passed, $FAIL failed\n";
exit($FAIL === 0 ? 0 : 1);
