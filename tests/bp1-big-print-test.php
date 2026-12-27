<?php
/**
 * bp1-big-print-test.php (27 Dec 2026) - the big, dark 80 mm ticket, and the chalani counter by counter.
 *
 *   - the ticket, the test print and the POS bill share ONE look (PosPrinter::SLIP_CSS = pos/pos.js)
 *   - the slip's facts are all still there, the passenger / seat / date / time / bus in the big classes
 *   - the per-counter lines of a chalani always add up to its money strip
 */
declare(strict_types=1);
if (PHP_SAPI !== 'cli') { http_response_code(403); exit('CLI only.'); }
require_once dirname(__DIR__) . '/includes/bootstrap.php';
foreach (['fare', 'seats', 'qr', 'pdf', 'ticket', 'booking', 'notify', 'quickticket', 'offlinequeue', 'advancepay', 'counterdesk', 'chalanistrip', 'posprinter'] as $f) { require_once INCLUDE_PATH . '/' . $f . '.php'; }

$pass = 0; $fail = 0;
function check(string $l, bool $ok, string $x = ''): void { global $pass, $fail; $ok ? $pass++ : $fail++; echo '  ' . ($ok ? 'PASS' : 'FAIL') . "  $l" . (!$ok && $x !== '' ? " - $x" : '') . "\n"; }
$src = static fn(string $f): string => str_replace("\r", '', (string) file_get_contents(ROOT_PATH . '/' . $f));

/* one look */
preg_match('/const CSS = `\n(.*?)\n`;/s', $src('pos/pos.js'), $m);
check('the POS bill and the server slip have the same CSS', trim($m[1] ?? '') === trim(PosPrinter::SLIP_CSS));
check('small print 12 px or more, the name / date / bus 23+, the seat 38+', !preg_match('/font-size:(\d|1[01])(\.\d+)?px/', PosPrinter::SLIP_CSS)
    && preg_match('/\.nm\{font-size:2[3-9]px/', PosPrinter::SLIP_CSS) === 1 && preg_match('/\.when b\{[^}]*font-size:2[3-9]px/', PosPrinter::SLIP_CSS) === 1
    && preg_match('/\.bus\{font-size:2[3-9]px/', PosPrinter::SLIP_CSS) === 1 && preg_match('/\.seat b\{[^}]*font-size:(3[89]|4\d)px/', PosPrinter::SLIP_CSS) === 1);
check('no page margin (it made the browser shrink the slip)', !str_contains(($src('admin/ticket-80mm.php') . $src('includes/slip80.php')) . $src('admin/printer-setup.php') . $src('pos/pos.js'), 'margin:3mm'));
$t = ($src('admin/ticket-80mm.php') . $src('includes/slip80.php'));
foreach (['$pax[0][\'full_name\']', '$bus80', '$time', '$seat80', '$qr)', '$map80', '$iss80', "contact_phone", '$adv80', '$rules80', 'refundPolicyLine', '$logo80', 'total_amount', 'coupon_discount', '$report'] as $k) { check("the ticket still prints $k", str_contains($t, $k)); }
check('installed apps still know the page as a ticket', str_contains($t, 'class="pnr"') && str_contains($t, '>PAID</') === false && str_contains($src('pos/pos.js'), "includes('class=\"pnr\"')"));
check('the printer script and the worker carry one stamp', preg_match('/pos-printer\.js\?v=(\w+)/', $t, $a) === 1 && preg_match('/pos-printer\.js\?v=(\w+)/', $src('pos/sw.js'), $b) === 1
    && preg_match('/pos-printer\.js\?v=(\w+)/', $src('pos/index.html'), $c) === 1 && $a[1] === $b[1] && $b[1] === $c[1]);
check('the logo is the black-and-white one', str_contains(PosPrinter::logoUri(['entity' => 'IN']), substr(base64_encode((string) file_get_contents(ROOT_PATH . '/pos/logo-bw.png')), 0, 200)));

/* counter by counter: two desks, an online sale, an advance, an office tick with no way known */
$codes = array_slice(array_keys(CounterDesk::all()), 0, 2);
check('there are two counters to test with', count($codes) === 2);
$row = static fn(int $p, int $b, string $c, ?int $by, float $adv = 0.0): array => ['pax_id' => $p, 'booking_id' => $b, 'counter_code' => $c, 'sold_by_admin_id' => $by, 'adv_paid' => $adv];
$rows = [$row(1, 1, $codes[0] ?? '', 5), $row(2, 1, $codes[0] ?? '', 5), $row(3, 2, $codes[1] ?? '', 6, 500.0), $row(4, 3, '', null), $row(5, 4, '', 7)];
$mny  = [1 => [2000, 2000, 0], 2 => [2000, 2000, 0], 3 => [2200, 500, 0], 4 => [2200, 0, 2200], 5 => [1000, 0, 0]];
$mode = [1 => 'cash', 2 => 'boarding', 3 => 'online', 4 => 'paid'];
$strip = ChalaniStrip::fromRows($rows, static fn(array $r): array => ['ticket' => $mny[$r['pax_id']][0], 'cash' => $mny[$r['pax_id']][1], 'online' => $mny[$r['pax_id']][2]], static fn(array $r): array => ['mode' => $mode[$r['booking_id']]]);
$by = ChalaniStrip::byCounter($rows, $strip);
foreach (['amount', 'cash', 'online', 'other', 'due'] as $k) { check("the counters' $k adds up to the strip", abs(array_sum(array_column($by, $k)) - $strip[$k]) < 0.01); }
check('four lines: two desks, online, no counter', count($by) === 4 && array_sum(array_column($by, 'pax')) === 5 && array_sum(array_column($by, 'tickets')) === 4);
$d1 = $by[CounterDesk::label($codes[0] ?? '')] ?? []; $d2 = $by[CounterDesk::label($codes[1] ?? '')] ?? [];
check('one ticket of two passengers is one ticket', ($d1['tickets'] ?? 0) === 1 && ($d1['pax'] ?? 0) === 2 && ($d1['cash'] ?? 0) === 4000.0);
check('500 advance: 500 in, 1,700 to collect', ($d2['cash'] ?? 0) === 500.0 && ($d2['due'] ?? 0) === 1700.0);
check('and its row says so', ChalaniStrip::advanceText($rows[2], 1700.0) === 'अग्रिम ' . ChalaniStrip::money(500.0) . ' · बाँकी ' . ChalaniStrip::money(1700.0));
check('a full payment has no advance line', ChalaniStrip::advanceText($rows[0], 0.0) === '' && ChalaniStrip::advanceText($rows[2], 0.0) === '');
check('the chalani screen and the 80 mm list both use it', substr_count($src('admin/manifest.php'), 'ChalaniStrip::byCounter(') === 2);

/* the counter chosen on the POS: only an office login with no desk, only a rupee desk of the India company */
$stamp = new ReflectionMethod('OfflineQueue', 'stampDesk');
$codeOf = static fn(int $i): string => (string) Database::scalar('SELECT counter_code FROM bookings WHERE id = :i', ['i' => $i], '');
$free = (int) Database::scalar("SELECT a.id FROM admins a LEFT JOIN admin_profiles p ON p.admin_id = a.id WHERE a.role <> 'agent' AND COALESCE(p.counter_code,'') = '' LIMIT 1", [], 0);
$bk = (int) Database::scalar('SELECT id FROM bookings ORDER BY id DESC LIMIT 1', [], 0); $was = Database::scalar('SELECT counter_code FROM bookings WHERE id = :i', ['i' => $bk], null);
$np = ''; foreach (CounterDesk::all(true) as $dc => $dd) { if (CounterDesk::currency((string) $dc) !== 'INR') { $np = (string) $dc; } }
check('an office login, a booking and a Nepal desk to test with', $free > 0 && $bk > 0 && $np !== '');
$run = static function (mixed $desk, array $staff) use ($stamp, $codeOf, $bk): string { $stamp->invoke(null, $bk, $desk, $staff); return $codeOf($bk); };
try {
    Database::update('bookings', ['counter_code' => null], 'id = :i', ['i' => $bk]);
    $of = ['id' => $free, 'role' => 'office'];
    check('an agent cannot name a counter', $run('SRT', ['id' => $free, 'role' => 'agent']) === '');
    check('an unknown code and a Nepal desk are not written', $run('ZZZ', $of) === '' && $run([], $of) === '' && $run($np, $of) === '');
    check('Surat chosen on the POS is on the sale', $run('srt', $of) === 'SRT');
    check('and is never changed afterwards', $run('AMD', $of) === 'SRT');
} finally { Database::update('bookings', ['counter_code' => $was], 'id = :i', ['i' => $bk]); }
echo "\n$pass passed, $fail failed\n";
exit($fail === 0 ? 0 : 1);
