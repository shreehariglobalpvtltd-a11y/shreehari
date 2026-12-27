<?php
/**
 * mp27-pos-master-test.php (27 Dec 2026) - the ticket POS for the office and the counters.
 * Real sales through OfflineQueue::sync on a far date, cleaned up afterwards.
 */
declare(strict_types=1);
if (PHP_SAPI !== 'cli') { http_response_code(403); exit('CLI only.'); }
if (($argv[1] ?? '') === '--api') {            // child: the API page as one login
    $_SERVER += ['REQUEST_METHOD' => 'GET', 'HTTP_HOST' => 'localhost', 'REMOTE_ADDR' => '127.0.0.1', 'HTTP_USER_AGENT' => 'mp27'];
    parse_str($argv[3], $_GET);
    require_once dirname(__DIR__) . '/api/_init.php';
    $u = Database::fetch('SELECT id, username, full_name, role FROM admins WHERE id = :i', ['i' => (int) $argv[2]]);
    if (session_status() !== PHP_SESSION_ACTIVE) { @session_start(); }
    if ($u) { $_SESSION[ADMIN_SESSION_KEY] = ['id' => (int) $u['id'], 'username' => $u['username'], 'full_name' => $u['full_name'], 'role' => $u['role'], 'permissions' => [], 'last_seen' => time(), 'qk_ok' => true]; }
    chdir(dirname(__DIR__) . '/api');
    require dirname(__DIR__) . '/api/pos-report.php';
    exit;
}
require_once dirname(__DIR__) . '/includes/bootstrap.php';
if (!str_contains(DB_NAME, 'test') && !in_array(DB_NAME, ['shari_pos', 'shari_bp1', 'shari_bp2'], true)) { exit("Refusing to run: not a test database.\n"); }
foreach (['fare', 'seats', 'qr', 'pdf', 'ticket', 'booking', 'notify', 'quickticket', 'offlinequeue', 'advancepay', 'counterdesk', 'counterbook'] as $f) { require_once INCLUDE_PATH . '/' . $f . '.php'; }
$pass = 0; $fail = 0;
function check(string $l, bool $ok, string $x = ''): void { global $pass, $fail; $ok ? $pass++ : $fail++; echo '  ' . ($ok ? 'PASS' : 'FAIL') . "  $l" . (!$ok && $x !== '' ? " - $x" : '') . "\n"; }
function u4(): string { $d = random_bytes(16); $d[6] = chr((ord($d[6]) & 0x0f) | 0x40); $d[8] = chr((ord($d[8]) & 0x3f) | 0x80); return vsprintf('%s%s-%s-%s-%s-%s%s%s', str_split(bin2hex($d), 4)); }
const DAY27 = '2099-11-27'; const PH27 = '90000055';
$api = static function (int $as, string $q): array {
    $out = (string) shell_exec(escapeshellarg(PHP_BINARY) . ' ' . escapeshellarg(__FILE__) . ' --api ' . $as . ' ' . escapeshellarg($q));
    return (array) json_decode(substr($out, (int) strpos($out, '{')), true);
};
$made = []; $A = Database::fetch("SELECT * FROM admins WHERE is_active = 1 AND role = 'superadmin' ORDER BY id LIMIT 1");
$agent = Database::fetch("SELECT a.* FROM admins a WHERE a.is_active = 1 AND a.role = 'agent' ORDER BY id LIMIT 1");
$old = Settings::getBool('advance_desk_on', false);
$clean = static function () use (&$made): void {
    foreach ($made as $u) { Database::delete('offline_requests', 'uuid = :u', ['u' => $u]); }
    foreach (Database::fetchAll("SELECT id FROM bookings WHERE contact_phone LIKE '%" . PH27 . "%'") as $b) {
        try { Seats::releaseBooking((int) $b['id']); } catch (Throwable $e) {}
        Database::delete('agent_ledger', 'booking_id = :b', ['b' => (int) $b['id']]); Database::delete('bookings', 'id = :b', ['b' => (int) $b['id']]);
    }
    foreach (Database::fetchAll('SELECT id FROM schedules WHERE travel_date = :d', ['d' => DAY27]) as $s) { Database::delete('seat_locks', 'schedule_id = :s', ['s' => (int) $s['id']]); }
    Database::delete('schedules', 'travel_date = :d', ['d' => DAY27]);
};
$sell = static function (array $x, array $as) use (&$made): array { $u = u4(); $made[] = $u; return OfflineQueue::sync($x + ['uuid' => $u, 'name' => 'MP27 TEST', 'country' => 'IN', 'gender' => 'Male', 'seats' => 1, 'direction' => 'toNepal', 'date' => DAY27, 'boarding' => 'Surat', 'pay' => 'cash', 'takenAt' => date('c')], $as); };
$bk = static fn(array $r): array => BookingService::findByPnr((string) $r['pnr']) ?? [];
try {
    $clean(); Settings::set('advance_desk_on', '1', 'bool'); Settings::flush();
    $r1 = $sell(['phone' => PH27 . '01', 'cash' => 500, 'part' => 1, 'desk' => 'SRT'], $A); $b1 = $bk($r1);
    check('the office sells for Surat: the counter is on the ticket', ($b1['counter_code'] ?? '') === 'SRT', (string) $r1['reason'] . json_encode($b1['counter_code'] ?? null));
    $full = (float) ($b1['total_amount'] ?? 0);
    $r2 = $sell(['phone' => PH27 . '02', 'country' => 'NP', 'cash' => 1800, 'desk' => 'NPJ', 'direction' => 'toIndia', 'boarding' => 'Rupaidiha'], $A); $b2 = $bk($r2);
    check('for Nepalgunj: counter, NPR and the Nepal company are fixed on the sale', ($b2['counter_code'] ?? '') === 'NPJ' && ($b2['fx_currency'] ?? '') === 'NPR' && (float) ($b2['fx_total'] ?? 0) > (float) $b2['total_amount'] && (Ticket::companyOf($b2)['entity'] ?? '') === 'NP', (string) $r2['reason']);
    check('afterwards the office login is back at its own desk', (CounterDesk::codeForSale((int) $A['id']) ?? '') === CounterDesk::forAdmin((int) $A['id'])['code']);
    $r3 = $sell(['phone' => PH27 . '03', 'cash' => $full - 100, 'disc' => 100, 'desk' => 'AMD'], $A); $b3 = $bk($r3);
    check('a lower price is a discount: the ticket total is what was taken', (float) ($b3['total_amount'] ?? 0) === $full - 100 && (float) ($b3['coupon_discount'] ?? 0) === 100.0, (string) $r3['reason'] . json_encode([$full, $b3['total_amount'] ?? 0, $b3['coupon_discount'] ?? 0]));
    $r4 = $sell(['phone' => PH27 . '04', 'cash' => 100, 'part' => 0, 'disc' => 99999, 'desk' => 'AMD'], $A); $b4 = $bk($r4);
    $cap = Settings::getFloat('counter_max_discount_pct', 15.0);
    check("a discount never passes the office's limit ($cap %)", (float) ($b4['coupon_discount'] ?? 0) <= round((float) ($b4['base_total'] ?? 0) * $cap / 100, 2) + 0.01 && (float) ($b4['total_amount'] ?? 0) > 0, (string) $r4['reason']);
    $own = CounterDesk::sellingFor($agent, 'NPJ', static fn() => CounterDesk::codeForSale((int) $agent['id']));
    check('an agent cannot sell as another counter', ($own ?? '') === CounterDesk::forAdmin((int) $agent['id'])['code']);
    check('an unknown counter changes nothing', (CounterDesk::sellingFor($A, 'ZZZ', static fn() => CounterDesk::codeForSale((int) $A['id'])) ?? '') === CounterDesk::forAdmin((int) $A['id'])['code']);

    $t = todayISO(); $q = "from=$t&to=$t"; $R = $api((int) $A['id'], $q); $d = $R['data'] ?? [];
    $by = array_column($d['rows'] ?? [], null, 'key'); $book = CounterBook::range($t, $t);
    check('the office sees every counter', ($R['ok'] ?? false) && ($d['scope'] ?? '') === 'all' && isset($by['SRT'], $by['NPJ'], $by['AMD']), json_encode($R));
    check("the figures are the company book's own", $by !== [] && abs(array_sum(array_column($d['rows'], 'cash')) - $book['totals']['cash']) < 0.01 && abs(array_sum(array_column($d['rows'], 'total')) - $book['totals']['inr']) < 0.01 && abs(array_sum(array_column($d['rows'], 'disc')) - $book['totals']['discount']) < 0.01);
    $li = array_column($d['list'] ?? [], null, 'pnr');
    check('each ticket: counter, cash, balance', ($li[$r1['pnr']]['cash'] ?? 0) == 500 && ($li[$r1['pnr']]['due'] ?? 0) == $full - 500 && ($li[$r3['pnr']]['disc'] ?? 0) == 100 && str_contains((string) ($li[$r2['pnr']]['desk'] ?? ''), 'Nepalgunj'), json_encode($li[$r1['pnr']] ?? null));
    $X = $api((int) $agent['id'], $q); $xd = $X['data'] ?? [];
    check('an agent sees only what they sold', ($X['ok'] ?? false) && ($xd['scope'] ?? '') === 'own' && !array_intersect(array_column($xd['list'], 'pnr'), [$r1['pnr'], $r2['pnr'], $r3['pnr']]), json_encode($X));
    check('and cannot fetch the WhatsApp message of another ticket', !($api((int) $agent['id'], 'wa=' . $r1['pnr'])['ok'] ?? true));
    $clerk = Database::fetch("SELECT a.id, p.counter_code c FROM admins a JOIN admin_profiles p ON p.admin_id = a.id WHERE a.is_active = 1 AND a.role = 'counter' AND p.counter_code <> '' LIMIT 1");
    if ($clerk !== null) { $C = $api((int) $clerk['id'], $q)['data'] ?? []; check('a counter clerk sees one counter at most', in_array($C['scope'] ?? '', ['desk', 'own'], true) && count($C['rows']) <= 1, json_encode($C)); }
    check('nobody signed in: refused', !($api(0, $q)['ok'] ?? true));
    $wa = (string) ($api((int) $A['id'], 'wa=' . $r1['pnr'])['data']['wa'] ?? '');
    check('WhatsApp: the passenger\'s number and the ticket link', str_starts_with($wa, 'https://wa.me/91' . PH27 . '01') && str_contains(rawurldecode($wa), 'http'), $wa);
} catch (Throwable $e) { check('no error', false, $e->getMessage() . ' @ ' . basename($e->getFile()) . ':' . $e->getLine()); }
finally { $clean(); Settings::set('advance_desk_on', $old ? '1' : '0', 'bool'); }
echo "\n$pass passed, $fail failed\n";
exit($fail === 0 ? 0 : 1);
