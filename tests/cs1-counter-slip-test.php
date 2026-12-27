<?php
/** cs1-counter-slip-test.php (27 Dec 2026) - each counter's own name, address and map QR on the slip; verified / printed in the report. Test databases only. */
declare(strict_types=1);
if (PHP_SAPI !== 'cli') { http_response_code(403); exit('CLI only.'); }
if (in_array($argv[1] ?? '', ['--slip', '--report', '--setup'], true)) {
    $_SERVER += ['REQUEST_METHOD' => 'GET', 'HTTP_HOST' => 'localhost', 'REMOTE_ADDR' => '127.0.0.1', 'HTTP_USER_AGENT' => 'cs1'];
    parse_str($argv[3], $_GET);
    require_once dirname(__DIR__) . '/api/_init.php';
    $u = Database::fetch('SELECT id, username, full_name, role FROM admins WHERE id = :i', ['i' => (int) $argv[2]]);
    if (session_status() !== PHP_SESSION_ACTIVE) { @session_start(); }
    $_SESSION[ADMIN_SESSION_KEY] = ['id' => (int) $u['id'], 'username' => $u['username'], 'full_name' => $u['full_name'], 'role' => $u['role'], 'permissions' => [], 'last_seen' => time(), 'qk_ok' => true];
    $f = ['--slip' => 'admin/ticket-80mm.php', '--report' => 'api/pos-report.php', '--setup' => 'api/pos-setup.php'][$argv[1]];
    chdir(dirname(__DIR__) . '/' . dirname($f));
    require dirname(__DIR__) . '/' . $f;
    exit;
}
require_once dirname(__DIR__) . '/includes/bootstrap.php';
if (!str_contains(DB_NAME, 'test') && !in_array(DB_NAME, ['shari_pos', 'shari_bp1', 'shari_bp2'], true)) { exit("Refusing to run: not a test database.\n"); }
foreach (['fare', 'seats', 'qr', 'pdf', 'ticket', 'booking', 'notify', 'quickticket', 'offlinequeue', 'advancepay', 'counterdesk'] as $f) { require_once INCLUDE_PATH . '/' . $f . '.php'; }
$pass = 0; $fail = 0;
function check(string $l, bool $ok, string $x = ''): void { global $pass, $fail; $ok ? $pass++ : $fail++; echo '  ' . ($ok ? 'PASS' : 'FAIL') . "  $l" . (!$ok && $x !== '' ? " - $x" : '') . "\n"; }
$run = static fn(string $m, int $as, string $q = ''): string => (string) shell_exec(escapeshellarg(PHP_BINARY) . ' ' . escapeshellarg(__FILE__) . " $m $as " . escapeshellarg($q));
$js  = static fn(string $o): array => (array) json_decode(substr($o, (int) strpos($o, '{')), true);
const D = '2099-11-23'; const PH = '90000077';
$A = Database::fetch("SELECT * FROM admins WHERE is_active = 1 AND role = 'superadmin' ORDER BY id LIMIT 1");
$made = []; $was = Database::fetchAll('SELECT code, name, address, map_url, lat, lng, phone FROM counter_locations'); $adv = Settings::getBool('advance_desk_on', false); $nm = Settings::getString('nepal_office_map', ''); $nc = Settings::getString('nepal_company', '');
$clean = static function () use (&$made): void {
    foreach ($made as $u) { Database::delete('offline_requests', 'uuid = :u', ['u' => $u]); }
    foreach (Database::fetchAll("SELECT id FROM bookings WHERE contact_phone LIKE '%" . PH . "%'") as $b) { try { Seats::releaseBooking((int) $b['id']); } catch (Throwable $e) {} Database::delete('agent_ledger', 'booking_id = :b', ['b' => (int) $b['id']]); Database::delete('bookings', 'id = :b', ['b' => (int) $b['id']]); }
    foreach (Database::fetchAll('SELECT id FROM schedules WHERE travel_date = :d', ['d' => D]) as $s) { Database::delete('seat_locks', 'schedule_id = :s', ['s' => (int) $s['id']]); }
    Database::delete('schedules', 'travel_date = :d', ['d' => D]);
};
$sell = static function (array $x) use (&$made, $A): string { $d = random_bytes(16); $d[6] = chr((ord($d[6]) & 0x0f) | 0x40); $d[8] = chr((ord($d[8]) & 0x3f) | 0x80); $u = vsprintf('%s%s-%s-%s-%s-%s%s%s', str_split(bin2hex($d), 4)); $made[] = $u;
    $r = OfflineQueue::sync($x + ['uuid' => $u, 'name' => 'CS1 TEST', 'country' => 'IN', 'gender' => 'Male', 'seats' => 1, 'direction' => 'toNepal', 'date' => D, 'boarding' => 'Surat', 'pay' => 'cash', 'takenAt' => date('c')], $A); if (($r['pnr'] ?? '') === '') { echo '   sale: ' . json_encode($r, 256) . "\n"; } return (string) ($r['pnr'] ?? ''); };
try {
    $clean(); Settings::set('advance_desk_on', '1', 'bool'); Settings::set('nepal_company', 'Shree Hari Global Pvt Ltd', 'string'); Settings::set('nepal_office_map', 'https://www.google.com/maps?q=28.071317,81.632476', 'string');
    $set = static fn(string $c, array $r) => Database::update('counter_locations', $r, 'code = :c', ['c' => $c]);
    $set('AMD', ['name' => 'Ahmedabad — Paldi', 'address' => 'S Hari Parking, Nana Chiloda, Ahmedabad', 'map_url' => 'https://www.google.com/maps?q=23.1091625,72.6774219', 'phone' => '+91 91570 01507']);
    $set('NPJ', ['name' => 'Nepalgunj — Puspalal Chowk', 'address' => 'Puspalal Chowk, Nepalgunj', 'map_url' => 'https://www.google.com/maps?q=28.0713177,81.6324768', 'phone' => '+977 97179 80844']);
    $set('GDH', ['address' => null, 'map_url' => null, 'lat' => null, 'lng' => null, 'phone' => null]);
    CounterDesk::flush(); Settings::flush();
    $a = CounterDesk::slipFacts('AMD'); $n = CounterDesk::slipFacts('NPJ'); $d2 = CounterDesk::slipFacts('NPJD');
    check('Ahmedabad: own town, address, phone, map', $a['town'] === 'Ahmedabad' && str_contains($a['address'], 'Chiloda') && str_contains($a['map'], '23.109') && str_contains($a['phone'], '91570'), json_encode($a));
    check('Nepalgunj: its own, not Ahmedabad\'s', $n['town'] === 'Nepalgunj' && str_contains($n['map'], '28.071') && $n['map'] !== $a['map'], json_encode($n));
    check('a second counter in the same town never borrows the first one\'s pin', $d2 === null || $d2['map'] === '', json_encode($d2));
    check('a counter with nothing filled says so', ($g = CounterDesk::slipFacts('GDH')) !== null && $g['address'] === '' && $g['phone'] === '');
    check('unknown or empty code: nothing', CounterDesk::slipFacts('') === null && CounterDesk::slipFacts('ZZZ') === null);
    check('same place / other place', CounterDesk::samePlace($n['map'], 'https://www.google.com/maps?q=28.071317,81.632476') && !CounterDesk::samePlace($n['map'], $a['map']) && !CounterDesk::samePlace('https://maps.app.goo.gl/a', 'https://maps.app.goo.gl/b'));

    $pa = $sell(['phone' => PH . '01', 'cash' => (float) Fare::dirFares()['toNepal'] * 2, 'desk' => 'AMD', 'pay' => 'cash']);
    $ba = BookingService::findByPnr($pa); $tot = (float) ($ba['total_amount'] ?? 0);
    $pu = $sell(['phone' => PH . '02', 'cash' => $tot, 'desk' => 'AMD', 'pay' => 'upi']);
    $pn = $sell(['phone' => PH . '03', 'cash' => 99999, 'desk' => 'NPJ', 'pay' => 'cash', 'country' => 'NP', 'direction' => 'toIndia', 'boarding' => 'Rupaidiha']);
    $pd = $sell(['phone' => PH . '04', 'cash' => 500, 'part' => 1, 'desk' => 'SRT']);
    $sa = $run('--slip', (int) $A['id'], "pnr=$pa"); $sn = $run('--slip', (int) $A['id'], "pnr=$pn"); $sd = $run('--slip', (int) $A['id'], "pnr=$pd");
    if (getenv('CS1_OUT')) { foreach (['amd' => $sa, 'npj' => $sn, 'srt' => $sd] as $k => $h) { file_put_contents(getenv('CS1_OUT') . "/$k.html", $h); } }
    check('the installed apps still know it as a ticket', str_contains($sa, 'class="pnr"') && str_contains($sn, 'class="pnr"'));
    check('Ahmedabad ticket: town, phone, address', str_contains($sa, 'Ahmedabad · +91 91570 01507') && str_contains($sa, 'Nana Chiloda, Ahmedabad'), substr(strip_tags($sa), 0, 300));
    check('Ahmedabad ticket carries Ahmedabad\'s own QR', str_contains($sa, QrCode::dataUri($a['map'], 4, 2)) && !str_contains($sa, QrCode::dataUri($n['map'], 4, 2)));
    check('Nepalgunj ticket: town, address, own QR, Nepal company', str_contains($sn, 'Nepalgunj · +977 97179 80844') && str_contains($sn, 'Puspalal Chowk, Nepalgunj') && str_contains($sn, QrCode::dataUri($n['map'], 4, 2)) && !str_contains($sn, QrCode::dataUri($a['map'], 4, 2)) && str_contains($sn, 'SHREE HARI GLOBAL PVT LTD'), substr(strip_tags($sn), 0, 300));
    check('a paid ticket says VERIFIED, an advance does not', str_contains($sa, 'VERIFIED TICKET') && $sd !== '' && str_contains($sd, 'class="pnr"') && !str_contains($sd, 'VERIFIED TICKET'));
    check('name and phone are on the paper', str_contains($sa, 'CS1 TEST') && str_contains($sa, PH . '01'));

    $t = todayISO(); $R = $js($run('--report', (int) $A['id'], "from=$t&to=$t")); $li = array_column($R['data']['list'] ?? [], null, 'pnr');
    check('report: cash and online are apart', ($li[$pa]['cash'] ?? 0) > 0 && ($li[$pa]['online'] ?? 1) == 0 && ($li[$pu]['online'] ?? 0) > 0 && ($li[$pu]['cash'] ?? 1) == 0, json_encode([$li[$pa] ?? null, $li[$pu] ?? null], 256));
    check('report: printed only where the paper came out', ($li[$pa]['printed'] ?? '') !== '' && ($li[$pn]['printed'] ?? '') !== '' && ($li[$pu]['printed'] ?? 'x') === '', json_encode([$li[$pa]['printed'] ?? null, $li[$pu]['printed'] ?? null]));
    $S = $js($run('--setup', (int) $A['id'])); $ds = array_column($S['data']['desks'] ?? [], null, 'code');
    check('the app keeps every counter\'s place for a bill with no internet', ($ds['AMD']['town'] ?? '') === 'Ahmedabad' && ($ds['AMD']['qr'] ?? '') === QrCode::dataUri($a['map'], 4, 2) && ($ds['NPJ']['qr'] ?? '') === QrCode::dataUri($n['map'], 4, 2), json_encode(array_keys($ds)));
} catch (Throwable $e) { check('no error', false, $e->getMessage() . ' @ ' . basename($e->getFile()) . ':' . $e->getLine()); }
finally {
    $clean();
    foreach ($was as $r) { $c = $r['code']; unset($r['code']); Database::update('counter_locations', $r, 'code = :c', ['c' => $c]); }
    Settings::set('advance_desk_on', $adv ? '1' : '0', 'bool'); Settings::set('nepal_office_map', $nm, 'string'); Settings::set('nepal_company', $nc, 'string');
}
echo "\n$pass passed, $fail failed\n";
exit($fail === 0 ? 0 : 1);
