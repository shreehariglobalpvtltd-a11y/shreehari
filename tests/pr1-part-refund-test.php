<?php
/** pr1-part-refund-test.php (31 Dec 2026) - extra money given back on a ticket that stays valid. Test databases only. Makes its own bookings (phone 9000017791) and admins, and removes them. */
declare(strict_types=1);
if (PHP_SAPI !== 'cli') { http_response_code(403); exit('CLI only.'); }
define('SHG_SEND_DISABLED', true);
$_SERVER['REMOTE_ADDR'] = '203.0.113.191'; $_SERVER['HTTP_USER_AGENT'] = 'pr1-test'; $_SERVER['HTTP_HOST'] = 'localhost';
const PH = '9000017791';
if (($argv[1] ?? '') === '--page') {   // the ticket page / a panel page as a signed-in admin
    $c = json_decode((string) base64_decode((string) $argv[2]), true);
    $_SERVER['REQUEST_METHOD'] = 'GET'; $_SERVER['SCRIPT_NAME'] = $_SERVER['REQUEST_URI'] = '/admin/' . $c['file']; $_GET = $c['get'] ?? [];
    define('SHG_APP', true); require_once dirname(__DIR__) . '/includes/bootstrap.php';
    if (stripos(DB_NAME, 'test') === false) { exit(2); }
    $a = Database::fetch('SELECT * FROM admins WHERE id = :i', ['i' => (int) $c['admin']]);
    $_SESSION[ADMIN_SESSION_KEY] = ['id' => (int) $a['id'], 'username' => (string) $a['username'], 'full_name' => (string) $a['full_name'], 'role' => (string) $a['role'], 'permissions' => jsonColumn($a['permissions'] ?? null), 'last_seen' => time()];
    if (isset($c['post'])) { $_SERVER['REQUEST_METHOD'] = 'POST'; $_POST = $c['post'] + (empty($c['nocsrf']) ? [CSRF_TOKEN_NAME => Security::csrfToken()] : []); }
    require dirname(__DIR__) . '/admin/' . $c['file']; exit(0);
}
define('SHG_APP', true); require_once dirname(__DIR__) . '/includes/bootstrap.php';
if (stripos(DB_NAME, 'test') === false) { exit("Refusing: not a test database.\n"); }
foreach (['fare', 'seats', 'booking', 'refunddesk', 'ticketedit', 'dataaudit', 'counterbook', 'agentwallet'] as $f) { require_once INCLUDE_PATH . "/$f.php"; }
$pass = 0; $fail = 0; function check(string $n, bool $ok, string $x = ''): void { global $pass, $fail; $ok ? $pass++ : $fail++; echo ($ok ? '  ok    ' : '  FAIL  ') . $n . ($ok ? '' : ' -- ' . mb_substr($x, 0, 400)) . "\n"; }
foreach (['upgrade-2026-12-14-p1-refunds.sql', 'upgrade-2026-12-31-pr1-part-refund.sql'] as $m) { for ($i = 0; $i < 2; $i++) {
    foreach (array_filter(array_map('trim', explode(';', (string) preg_replace('/^\s*--.*$/m', '', (string) file_get_contents(dirname(__DIR__) . "/database/$m"))))) as $s) { Database::pdo()->exec($s); } } }
RefundDesk::resetCache(); check('the migration runs twice safely', RefundDesk::kindReady());
$adm = [];
function wipe(): void { global $adm;
    foreach (Database::fetchAll('SELECT id, pnr FROM bookings WHERE contact_phone = :p', ['p' => PH]) as $r) {
        foreach (['refunds', 'agent_ledger', 'payment_events', 'notifications'] as $t) { try { Database::run("DELETE FROM $t WHERE booking_id = :b", ['b' => (int) $r['id']]); } catch (Throwable $e) {} }
        try { Database::run('DELETE FROM audit_logs WHERE entity_id = :p', ['p' => $r['pnr']]); } catch (Throwable $e) {}
        Database::delete('bookings', 'id = :i', ['i' => (int) $r['id']]); }
    foreach ($adm as $a) { try { Database::delete('admins', 'id = :a', ['a' => $a]); } catch (Throwable $e) {} } $adm = []; }
register_shutdown_function('wipe'); wipe();
$mkA = static function (string $role) use (&$adm): int { $id = (int) Database::insert('admins', ['username' => 'pr1-' . $role . '-' . bin2hex(random_bytes(3)), 'password_hash' => password_hash(bin2hex(random_bytes(8)), PASSWORD_DEFAULT), 'full_name' => 'PR1 ' . $role, 'role' => $role, 'is_active' => 1, 'must_change_pw' => 0]); $adm[] = $id; return $id; };
$S = $mkA('superadmin'); $AG = $mkA('agent');
$_SESSION[ADMIN_SESSION_KEY] = ['id' => $S, 'username' => 'pr1', 'full_name' => 'PR1', 'role' => 'superadmin', 'permissions' => [], 'last_seen' => time()];
$rt = Database::fetch("SELECT * FROM routes WHERE coach_type='sleeper' AND is_active=1 ORDER BY id LIMIT 1"); $TD = '';
for ($i = 150; $i >= 90; $i--) { $d = addDaysISO(todayISO(), $i); if (!Database::exists('SELECT 1 FROM booking_legs WHERE travel_date = :d', ['d' => $d])) { $TD = $d; break; } }
Seats::schedule((int) $rt['id'], $TD); $seats = array_map(static fn(int $n): string => 'L' . $n, range(12, 36, 2));
$mk = static function (float $t = 2200.0) use ($rt, $TD, &$seats): array {
    $r = BookingService::create(['routeId' => (int) $rt['id'], 'travelDate' => $TD, 'seats' => [array_shift($seats)], 'passengers' => [['name' => 'ZZTEST pr1', 'age' => 30, 'gender' => 'Male']], 'contact' => ['phone' => PH], 'bookingMode' => 'sharing', 'paymentMethod' => 'upi', 'isCod' => false, 'boarding' => '']);
    $b = Database::fetch('SELECT * FROM bookings WHERE pnr = :p', ['p' => $r['pnr']]);
    Database::run("UPDATE payments SET status='verified', method='cash', amount=:a, verified_at=NOW() WHERE booking_id=:b", ['a' => $t, 'b' => $b['id']]);
    Database::run("UPDATE bookings SET status='confirmed', confirmed_at=NOW(), total_amount=:t WHERE id=:i", ['t' => $t, 'i' => $b['id']]); return Database::fetch('SELECT * FROM bookings WHERE id=:i', ['i' => $b['id']]); };
$get = static fn(int $i): array => Database::fetch('SELECT * FROM bookings WHERE id=:i', ['i' => $i]);
$err = static function (callable $f): string { try { $f(); return ''; } catch (Throwable $e) { return $e->getMessage(); } };
$rows = static fn(int $i): array => Database::fetchAll('SELECT * FROM refunds WHERE booking_id=:b ORDER BY id', ['b' => $i]);
$flag = static function (int $id): bool { $r = DataAudit::moneyOverpaid(addDaysISO(todayISO(), -1), todayISO()); return $r !== null && preg_match('/\b' . $id . '\b/', json_encode($r['ids'])) === 1; };
$refundCol = static fn(): float => array_sum(array_map(static fn($r) => (float) ($r['refund'] ?? 0), (static function () { $x = CounterBook::range(todayISO(), todayISO()); return $x['rows'] ?? $x; })()));

/* the real case: 2,200 cash, fare corrected to 2,100 */
$b = $mk(); $id = (int) $b['id']; $err1 = $err(static fn() => TicketEdit::correctFare($id, null, 100.0, $S, 'regular')); $b = $get($id);
check('fare corrected: 100 is extra', $err1 === '' && RefundDesk::overFor($b) === 100.0, $err1 . json_encode(RefundDesk::capFor($id))); check('the audit flags it', $flag($id));
$n0 = (int) Database::scalar('SELECT COUNT(*) FROM message_logs');
check('more than the extra is refused', str_contains($err(static fn() => RefundDesk::giveBack($id, 100.01, 'cash', '', 'discount', $S)), 'Only'));
check('no way chosen, UPI without UTR, no reason, zero: refused', $err(static fn() => RefundDesk::giveBack($id, 100, '', '', 'discount', $S)) !== '' && $err(static fn() => RefundDesk::giveBack($id, 100, 'upi', '', 'discount', $S)) !== '' && $err(static fn() => RefundDesk::giveBack($id, 100, 'cash', '', '', $S)) !== '' && $err(static fn() => RefundDesk::giveBack($id, 0, 'cash', '', 'discount', $S)) !== '');
check('a refusal writes nothing', $rows($id) === []);
$c0 = $err(static fn() => $GLOBALS['cb0'] = $refundCol()); $pay0 = Database::fetchAll('SELECT id,amount,status FROM payments WHERE booking_id=:b', ['b' => $id]); $led0 = Database::fetchAll('SELECT * FROM agent_ledger WHERE booking_id=:b', ['b' => $id]);
$r = RefundDesk::giveBack($id, 100, 'cash', '', 'discount', $S); $r2 = RefundDesk::giveBack($id, 100, 'cash', '', 'discount', $S); $a = $get($id);
check('recorded once, a second click writes nothing', $r['done'] && $r2['already'] && count($rows($id)) === 1, json_encode([$r, $r2]));
check('ticket, price, seat, payment, ledger and refund desk unchanged', $a['status'] === 'confirmed' && (float) $a['total_amount'] === 2100.0 && $a['refund_status'] === 'none' && (float) $a['refund_amount'] === 0.0 && $pay0 == Database::fetchAll('SELECT id,amount,status FROM payments WHERE booking_id=:b', ['b' => $id]) && $led0 == Database::fetchAll('SELECT * FROM agent_ledger WHERE booking_id=:b', ['b' => $id]) && Database::exists('SELECT 1 FROM booking_seats WHERE booking_id=:b AND released_at IS NULL', ['b' => $id]));
check('the audit warning is gone', !$flag($id)); check('one audit line', (int) Database::scalar("SELECT COUNT(*) FROM audit_logs WHERE action='refund.give_back' AND entity_id=:p", ['p' => $b['pnr']]) === 1);
check('no message to the passenger', (int) Database::scalar('SELECT COUNT(*) FROM message_logs') === $n0);
$c1 = $err(static fn() => $GLOBALS['cb1'] = $refundCol()); check('the counter book shows 100 more refund today', $c0 . $c1 === '' && abs($cb1 - $cb0 - 100) < 0.01, $c0 . $c1 . json_encode([$cb0 ?? null, $cb1 ?? null]));
check('the fare cannot go up over money given back', str_contains($err(static fn() => TicketEdit::correctFare($id, 2200.0, null, $S, 'raise')), 'given back') && (float) $get($id)['total_amount'] === 2100.0);
check('undo needs a reason, and the right ticket', $err(static fn() => RefundDesk::undoGiveBack($id, $r['refundId'], '', $S)) !== '' && $err(static fn() => RefundDesk::undoGiveBack($id + 999999, $r['refundId'], 'wrong', $S)) !== '');
$u = RefundDesk::undoGiveBack($id, $r['refundId'], 'typed twice', $S); $u2 = RefundDesk::undoGiveBack($id, $r['refundId'], 'typed twice', $S);
check('undo: owed again, flagged again, once', $u['done'] && $u2['already'] && RefundDesk::overFor($get($id)) === 100.0 && $flag($id));
$utr = 'PR1' . strtoupper(bin2hex(random_bytes(5))); RefundDesk::giveBack($id, 40, 'upi', $utr, 'first part', $S); check('in two parts: 60 left', RefundDesk::overFor($get($id)) === 60.0);
check('the same UTR is not used twice', str_contains($err(static fn() => RefundDesk::giveBack($id, 60, 'upi', $utr, 'second', $S)), 'UTR')); RefundDesk::giveBack($id, 60, 'cash', '', 'second part', $S);
check('nothing left: refused', str_contains($err(static fn() => RefundDesk::giveBack($id, 1, 'cash', '', 'again', $S)), 'no extra'));
/* a later cancellation still works on the desk */
BookingService::cancel((string) $b['pnr'], 'pr1 cancel', false); $x = $get($id);
check('cancelled later: the normal refund waits on the desk', $x['status'] === 'cancelled' && $x['refund_status'] === 'pending' && (float) $x['refund_amount'] > 0 && RefundDesk::capFor($id)['cap'] === 2100.0, json_encode([$x['status'], $x['refund_status'], $x['refund_amount'], RefundDesk::capFor($id)]));
check('the desk never takes a give-back for its own row', (RefundDesk::latestFor([$id])[$id] ?? null) === null);
check('a cancelled ticket takes no give-back', str_contains($err(static fn() => RefundDesk::giveBack($id, 1, 'cash', '', 'again', $S)), 'still valid'));
RefundDesk::approve($id, (float) $x['refund_amount'], 'policy', $S); $mp = RefundDesk::markPaid($id, 'cash', '', 'counter', $S); check('approve then paid settles the cancellation row', $mp['done'] && RefundDesk::latestFor([$id])[$id]['kind'] === 'cancel' && RefundDesk::latestFor([$id])[$id]['status'] === 'paid');
$p = $mk(); check('a ticket paid exactly has nothing to give back', RefundDesk::overFor($p) === 0.0 && $err(static fn() => RefundDesk::giveBack((int) $p['id'], 1, 'cash', '', 'none', $S)) !== '');
/* the page */
$page = static fn(array $c): string => (string) shell_exec(escapeshellarg(PHP_BINARY) . (php_ini_loaded_file() ? ' -c ' . escapeshellarg((string) php_ini_loaded_file()) : '') . ' ' . escapeshellarg(__FILE__) . ' --page ' . base64_encode(json_encode($c)) . ' 2>&1');
$q = $mk(); $qi = (int) $q['id']; TicketEdit::correctFare($qi, 2100.0, null, $S, 'regular'); $g = ['file' => 'booking-view.php', 'get' => ['pnr' => $q['pnr']], 'admin' => $S];
$h = $page($g); check('the card shows on this ticket', str_contains($h, 'id="giveBack"') && str_contains($h, 'value="100.00"'), substr($h, 0, 300)); check('and not on a ticket paid exactly', !str_contains($page(['get' => ['pnr' => $p['pnr']]] + $g), 'id="giveBack"'));
$po = ['action' => 'give_back', 'gb_amount' => '100', 'gb_method' => 'cash', 'gb_note' => 'discount'];
$page(['post' => $po, 'nocsrf' => 1] + $g); check('no page key: refused', $rows($qi) === []); $page(['post' => $po, 'admin' => $AG] + $g); check('an agent cannot', $rows($qi) === []);
$h = $page(['post' => $po] + $g); $z = $rows($qi); check('the button records it', count($z) === 1 && $z[0]['kind'] === 'over' && $z[0]['status'] === 'paid' && (int) $z[0]['paid_by'] === $S && str_contains($h, 'nothing extra is owed'), mb_substr(strip_tags($h), 0, 300));
$page(['post' => ['action' => 'give_back_undo', 'gb_id' => (string) $z[0]['id'], 'gb_note' => 'mistake']] + $g); check('undo from the page', $rows($qi)[0]['status'] === 'failed');
foreach (['reconcile.php', 'refunds.php'] as $f) { $h = $page(['file' => $f, 'get' => []] + $g); check("$f opens", str_contains($h, '</html>') && !preg_match('/Fatal|SQLSTATE|Warning:/', $h), mb_substr(strip_tags($h), 0, 300)); }
echo "$pass passed, $fail failed\n"; exit($fail ? 1 : 0);
