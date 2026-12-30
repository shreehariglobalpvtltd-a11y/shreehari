<?php
/** nc1-counter-slip-test.php (30 Dec 2026) - every counter: its own name, address and QR on the ticket, one logo; Nepal is Shree Hari, India is S Hari. Test databases only. */
declare(strict_types=1);
if (PHP_SAPI !== 'cli') { http_response_code(403); exit('CLI only.'); }
require_once dirname(__DIR__) . '/includes/bootstrap.php';
if (!str_contains(DB_NAME, 'test')) { exit("Refusing to run: not a test database.\n"); }
foreach (['counterdesk', 'quickticket', 'slip80', 'booking', 'qr'] as $f) { require_once INCLUDE_PATH . '/' . $f . '.php'; }
$pass = $fail = 0;
function check(string $l, bool $ok, mixed $x = ''): void { global $pass, $fail; $ok ? $pass++ : $fail++; echo '  ' . ($ok ? 'PASS' : 'FAIL') . "  $l" . ($ok ? '' : ' - ' . substr(is_string($x) ? $x : (string) json_encode($x, JSON_UNESCAPED_UNICODE), 0, 400)) . "\n"; }
$A = (int) Database::scalar("SELECT id FROM admins WHERE is_active = 1 AND role = 'superadmin' ORDER BY id LIMIT 1");
$_SESSION[ADMIN_SESSION_KEY] = ['id' => $A, 'username' => 'x', 'full_name' => 'x', 'role' => 'superadmin', 'permissions' => [], 'last_seen' => time()]; $staff = $_SESSION[ADMIN_SESSION_KEY]; $made = []; $npWas = Settings::getString('nepal_company', '');
try {
    Settings::set('nepal_company', 'Shree Hari Global Pvt Ltd - NPJ Branch', 'string'); Settings::flush();
    CounterDesk::save(['code' => 'NCI', 'name' => 'Testpur', 'country' => 'IN', 'is_active' => 1, 'address' => 'Gate 5, Testpur', 'phone' => '9100061811']); CounterDesk::save(['code' => 'NCN', 'name' => 'Testgunj', 'country' => 'NP', 'is_active' => 1, 'address' => 'Chowk 7, Testgunj', 'phone' => '9800061812']); $made = ['NCI', 'NCN'];
    $qr = []; foreach (CounterDesk::all(true) as $d) { $s = CounterDesk::slipFacts((string) $d['code']); $qr[$d['code']] = $s['map'] ?: $s['book']; }
    check('every counter has a QR, and no two without a map share one', !in_array('', $qr, true) && count(array_unique(array_filter($qr, static fn(string $q): bool => str_contains($q, '/b/')))) === count(array_filter($qr, static fn(string $q): bool => str_contains($q, '/b/'))), $qr);
    check('India: S Hari; Nepal: Shree Hari', preg_match('/^S\.? ?Hari Global/i', (string) Settings::companyFor(null, CounterDesk::entity('NCI'))['name']) === 1 && preg_match('/^Shree Hari Global/i', (string) Settings::companyFor(null, CounterDesk::entity('NCN'))['name']) === 1, [Settings::companyFor(null, 'IN')['name'], Settings::companyFor(null, 'NP')['name']]);
    $r = QuickTicket::sell(['name' => 'Nc Pax', 'phone' => '9100061801', 'country' => 'IN', 'gender' => 'Male', 'seats' => 1, 'direction' => 'toNepal', 'date' => '', 'boarding' => 'Mehsana', 'pay' => 'cash'], $staff); $b = BookingService::findByPnr((string) $r['pnr']); $html = [];
    foreach (['NCI' => 'IN', 'NCN' => 'NP'] as $c => $en) { Database::update('bookings', ['counter_code' => $c, 'entity' => $en], 'id = :i', ['i' => $b['id']]); $html[$c] = Slip80::html(BookingService::findByPnr((string) $r['pnr']), $staff); }
    check('its own address and phone on the paper', str_contains($html['NCI'], 'Gate 5, Testpur') && str_contains($html['NCI'], '9100061811') && str_contains($html['NCN'], 'Chowk 7, Testgunj') && !str_contains($html['NCN'], 'Gate 5'));
    check('S HARI at the India counter, SHREE HARI at the Nepal one', str_contains($html['NCI'], 'S HARI GLOBAL') && !str_contains($html['NCI'], 'SHREE HARI GLOBAL') && str_contains($html['NCN'], 'SHREE HARI GLOBAL'));
    preg_match('/<img src="(data:[^"]+)" alt="" style="height/', $html['NCI'], $l1); preg_match('/<img src="(data:[^"]+)" alt="" style="height/', $html['NCN'], $l2); check('one and the same logo', ($l1[1] ?? 'a') === ($l2[1] ?? 'b'));
    check('two QR places are filled, no more', substr_count($html['NCI'], 'class="qr"') <= 2 && substr_count($html['NCI'], 'class="qr"') >= 1, substr_count($html['NCI'], 'class="qr"'));
} catch (Throwable $e) { check('no crash', false, $e->getMessage() . ' ' . basename($e->getFile()) . ':' . $e->getLine()); }
finally { Settings::set('nepal_company', $npWas, 'string'); foreach (Database::fetchAll("SELECT id FROM bookings WHERE contact_phone LIKE '%91000618%'") as $x) { Seats::releaseBooking((int) $x['id']); Database::delete('bookings', 'id = :i', ['i' => $x['id']]); } foreach ($made as $c) { Database::delete('counter_locations', 'code = :c', ['c' => $c]); } }
echo "$pass passed, $fail failed\n"; exit($fail ? 1 : 0);
