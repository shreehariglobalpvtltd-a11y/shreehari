<?php
/**
 * =====================================================================
 *  tests/p1-refund-test.php — Phase 1 (14 Dec 2026), builder C-refund: P4-2, P4-6, P4-4 (display)
 *
 *   A rules without the database: the UTR shape (6-30 letters / digits), the method list
 *   B approve twice -> ONE processed, ONE refunds row, ONE audit row, ONE customer message
 *   C the cap = money received (verified payments + production bank-held ICICI money), never
 *     total_amount: a per-seat full refund above the reduced total is approvable; one paisa
 *     over the received money is refused and changes nothing; UAT money never counts
 *   D deny needs a reason; deny twice = one audit / one message; approve refuses a declined
 *     refund; reopen is audited with the real before / after; reopen twice = one audit
 *   E markPaid needs a method and (UPI / bank / gateway / eSewa) a 6-30 UTR; a UTR already on
 *     another refund with the same method is refused; paid twice = one audit / one message;
 *     approve + paid in one click = one message carrying the UTR; cash needs no UTR
 *   F every audit row carries before / after / IP / device
 *   G Held money (read only) lists HELD intents, icici_paid money on a rejected booking and a
 *     force-cancelled booking with a verified payment; "record" needs a reason and puts the
 *     booking on the desk once; a booking with no money is refused
 *   H admin/refunds.php: a double POST approves once (second answer "already"), the forms carry
 *     the one-click guard, the Held money tab renders the "Record refund" action
 *   I no automation: RefundDesk calls no bank / gateway, no cron or bulk caller exists
 *
 *   php -c .claude/php-dev.ini -d extension=php_sodium.dll -d extension=php_intl.dll tests/p1-refund-test.php
 *  Runs only on shari_test. SHG_SEND_DISABLED is defined first, so every customer message is
 *  written to message_logs as 'skipped' and no provider is called. Creates its own bookings
 *  (phone 9000017752), pay_intents (ref P1F…) and an admin, and removes them again.
 * =====================================================================
 */
declare(strict_types=1);
if (PHP_SAPI !== 'cli') { http_response_code(403); exit('CLI only.'); }

$ROOT = dirname(__DIR__);
const P1F_PHONE = '9000017752';
const P1F_IP    = '203.0.113.152';
const P1F_UA    = 'P1RefundTest/1.0 (device check)';
define('SHG_SEND_DISABLED', true);   // before bootstrap: no WhatsApp / SMS provider is ever called

/* ---------- child: admin/refunds.php as a signed-in admin ---------- */
if (($argv[1] ?? '') === '--page') {
    $cfg = json_decode((string) base64_decode((string) ($argv[2] ?? '')), true) ?: [];
    $_SERVER['HTTP_HOST'] = 'localhost';
    $_SERVER['REMOTE_ADDR'] = P1F_IP;
    $_SERVER['HTTP_USER_AGENT'] = P1F_UA;
    $_SERVER['REQUEST_METHOD'] = 'GET';
    $_SERVER['SCRIPT_NAME'] = '/admin/refunds.php';
    $_SERVER['REQUEST_URI'] = '/admin/refunds.php';
    $_GET = (array) ($cfg['get'] ?? []);
    define('SHG_APP', true);
    require_once $ROOT . '/includes/bootstrap.php';
    if (DB_NAME !== 'shari_test') { exit(2); }
    $a = Database::fetch('SELECT * FROM admins WHERE id = :i', ['i' => (int) ($cfg['admin'] ?? 0)]);
    if ($a === null) { exit(2); }
    $_SESSION[ADMIN_SESSION_KEY] = ['id' => (int) $a['id'], 'username' => (string) $a['username'], 'full_name' => (string) ($a['full_name'] ?? ''),
        'role' => (string) $a['role'], 'permissions' => jsonColumn($a['permissions'] ?? null), 'last_seen' => time()];
    if (isset($cfg['post']) && is_array($cfg['post'])) {
        $_SERVER['REQUEST_METHOD'] = 'POST';
        $_POST = $cfg['post'] + [CSRF_TOKEN_NAME => Security::csrfToken()];
    }
    require $ROOT . '/admin/refunds.php';
    exit(0);
}

$_SERVER['REMOTE_ADDR'] = P1F_IP;
$_SERVER['HTTP_USER_AGENT'] = P1F_UA;
define('SHG_APP', true);
require_once $ROOT . '/includes/bootstrap.php';
if (!defined('DB_NAME') || DB_NAME !== 'shari_test') { echo "  SKIP  not shari_test\n"; exit(0); }
require_once INCLUDE_PATH . '/fare.php';
require_once INCLUDE_PATH . '/seats.php';
require_once INCLUDE_PATH . '/booking.php';
require_once INCLUDE_PATH . '/refunddesk.php';

$pass = 0; $fail = 0;
function check(string $l, bool $ok, string $extra = ''): void {
    global $pass, $fail;
    if ($ok) { $pass++; echo "  PASS  $l\n"; } else { $fail++; echo "  FAIL  $l" . ($extra !== '' ? " — $extra" : '') . "\n"; }
}

/* the migration is additive + idempotent: make sure this database has it */
$sql = (string) file_get_contents($ROOT . '/database/upgrade-2026-12-14-p1-refunds.sql');
foreach (array_filter(array_map('trim', explode(';', (string) preg_replace('/^\s*--.*$/m', '', $sql)))) as $stmt) {
    Database::pdo()->exec($stmt);
}
RefundDesk::resetCache();

$keep = [];
function setKeep(string $k, string $v, string $t = 'string'): void {
    global $keep;
    if (!array_key_exists($k, $keep)) { $keep[$k] = Database::fetch('SELECT svalue, stype FROM settings WHERE skey = :k', ['k' => $k]); }
    Settings::set($k, $v, $t, 'notifications', false);
    Settings::flush();
}
$madeAdmins = [];
function cleanup(): void {
    global $keep, $madeAdmins;
    foreach (Database::fetchAll('SELECT id, pnr FROM bookings WHERE contact_phone = :p', ['p' => P1F_PHONE]) as $r) {
        foreach (glob(TICKET_PATH . '/ticket_' . $r['pnr'] . '*') ?: [] as $f) { @unlink($f); }
        foreach (['refunds', 'booking_collections', 'agent_ledger', 'pay_events', 'payment_events', 'payment_reviews', 'notifications', 'payment_screenshots', 'pay_intents'] as $t) {
            try { Database::run("DELETE FROM $t WHERE booking_id = :b", ['b' => (int) $r['id']]); } catch (Throwable $e) {}
        }
        try { Database::run('DELETE FROM audit_logs WHERE entity_id = :p', ['p' => $r['pnr']]); } catch (Throwable $e) {}
        Database::delete('bookings', 'id = :i', ['i' => (int) $r['id']]);
    }
    try { Database::run("DELETE FROM pay_intents WHERE ref LIKE 'P1F%'"); } catch (Throwable $e) {}
    try { Database::run("DELETE FROM message_logs WHERE to_number LIKE :p", ['p' => '%' . P1F_PHONE]); } catch (Throwable $e) {}
    try { Database::run('DELETE FROM rate_limits WHERE identifier = :i', ['i' => P1F_IP]); } catch (Throwable $e) {}
    foreach ($madeAdmins as $aid) {
        try { Database::delete('kv_store', "kscope = 'nav_use' AND kkey = :k", ['k' => 'a' . $aid]); } catch (Throwable $e) {}
        try { Database::delete('admin_profiles', 'admin_id = :a', ['a' => $aid]); } catch (Throwable $e) {}
        try { Database::delete('admins', 'id = :a', ['a' => $aid]); } catch (Throwable $e) {}
    }
    $madeAdmins = [];
    foreach ($keep as $k => $row) {
        if ($row === null) { Database::delete('settings', 'skey = :k', ['k' => $k]); }
        else { Database::run('UPDATE settings SET svalue = :v, stype = :t WHERE skey = :k', ['v' => $row['svalue'], 't' => $row['stype'], 'k' => $k]); }
    }
    $keep = [];
    Settings::flush();
}
register_shutdown_function('cleanup');
cleanup();
// a provider driver (not click_to_chat) so the kill switch logs each message as one 'skipped' row
setKeep('whatsapp_driver', 'aisensy');
setKeep('refund_notify_customer', '1', 'bool');

/* ---------------- A. rules ---------------- */
echo "\n-- A rules\n";
check('A a UPI UTR (12 digits) is kept, spaces removed, upper-cased', RefundDesk::normaliseUtr(' 4123 4567 8901 ') === '412345678901' && RefundDesk::normaliseUtr('abc123xyz') === 'ABC123XYZ');
check('A too short / too long / punctuation is refused', RefundDesk::normaliseUtr('12345') === '' && RefundDesk::normaliseUtr(str_repeat('9', 31)) === ''
    && RefundDesk::normaliseUtr('UTR-123456') === '' && RefundDesk::normaliseUtr('') === '');
check('A UPI / bank / gateway / eSewa need a UTR; cash does not', RefundDesk::UTR_METHODS === ['upi', 'bank', 'gateway', 'esewa'] && isset(RefundDesk::METHODS['cash']) && !in_array('cash', RefundDesk::UTR_METHODS, true));

/* ---------------- bookings ---------------- */
$TD = '';
for ($i = 150; $i >= 95; $i--) {
    $d = date('Y-m-d', strtotime(todayISO() . " +$i days"));
    if ((int) Database::scalar('SELECT COUNT(*) FROM booking_legs WHERE travel_date = :d', ['d' => $d], 0) === 0) { $TD = $d; break; }
}
$route = Database::fetch("SELECT * FROM routes WHERE coach_type='sleeper' AND is_active=1 ORDER BY id LIMIT 1");
if ($TD === '' || $route === null) { check('a free travel date and a sleeper route', false); echo "\n  $pass passed, $fail failed\n"; exit(1); }
Seats::schedule((int) $route['id'], $TD);
$seatList = array_merge(array_map(static fn(int $n): string => 'L' . $n, range(12, 36, 2)), array_map(static fn(int $n): string => 'U' . $n, range(2, 36, 2)));
/** a cancelled booking with a pending refund, its one payment verified for $paid */
$mk = static function (float $total, float $paid, float $refund, string $refundStatus = 'pending', string $status = 'cancelled', string $payStatus = 'verified')
    use ($route, $TD, &$seatList): array {
    $res = BookingService::create(['routeId' => (int) $route['id'], 'travelDate' => $TD, 'seats' => [(string) array_shift($seatList)],
        'passengers' => [['name' => 'ZZTEST p1refund', 'age' => 30, 'gender' => 'Male']],
        'contact' => ['phone' => P1F_PHONE], 'bookingMode' => 'sharing', 'paymentMethod' => 'upi', 'isCod' => false, 'boarding' => '']);
    $b = Database::fetch('SELECT * FROM bookings WHERE pnr = :p', ['p' => $res['pnr']]);
    Database::run("UPDATE payments SET status = :s, amount = :a WHERE booking_id = :b", ['s' => $payStatus, 'a' => $paid, 'b' => (int) $b['id']]);
    Database::run("UPDATE bookings SET status = :st, total_amount = :t, refund_amount = :r, refund_status = :rs, refund_ref = NULL,
                          cancelled_at = NOW(), cancel_reason = 'p1 refund test' WHERE id = :i",
        ['st' => $status, 't' => $total, 'r' => $refund, 'rs' => $refundStatus, 'i' => (int) $b['id']]);
    return Database::fetch('SELECT * FROM bookings WHERE id = :i', ['i' => (int) $b['id']]);
};
$row     = static fn(array $b): array => Database::fetch('SELECT * FROM bookings WHERE id = :i', ['i' => (int) $b['id']]);
$audits  = static fn(array $b, string $act): array => Database::fetchAll('SELECT * FROM audit_logs WHERE entity_id = :p AND action = :a ORDER BY id', ['p' => $b['pnr'], 'a' => $act]);
$msgs    = static fn(array $b): array => Database::fetchAll("SELECT * FROM message_logs WHERE channel = 'whatsapp' AND to_number LIKE :t AND body LIKE :p AND body LIKE '%Refund%' ORDER BY id",
    ['t' => '%' . P1F_PHONE, 'p' => '%' . $b['pnr'] . '%']);
$refunds = static fn(array $b): array => Database::fetchAll('SELECT * FROM refunds WHERE booking_id = :b ORDER BY id', ['b' => (int) $b['id']]);
$err = static function (callable $fn): string {
    try { $fn(); return ''; } catch (Throwable $e) { return $e->getMessage(); }
};
$tag = strtoupper(substr(bin2hex(random_bytes(3)), 0, 5));

$SUPID = (int) Database::insert('admins', ['username' => 'p1f-sup-' . strtolower($tag), 'password_hash' => password_hash(bin2hex(random_bytes(8)), PASSWORD_DEFAULT),
    'full_name' => 'P1F superadmin', 'role' => 'superadmin', 'is_active' => 1, 'must_change_pw' => 0]);
$madeAdmins[] = $SUPID;
$_SESSION[ADMIN_SESSION_KEY] = ['id' => $SUPID, 'username' => 'p1f-sup-' . strtolower($tag), 'full_name' => 'P1F superadmin', 'role' => 'superadmin', 'permissions' => [], 'last_seen' => time()];

/* ---------------- B. approve twice ---------------- */
echo "\n-- B approve is idempotent\n";
$bA = $mk(1000, 1000, 800);
$r1 = RefundDesk::approve((int) $bA['id'], 800, 'policy refund', $SUPID);
$r2 = RefundDesk::approve((int) $bA['id'], 800, 'policy refund', $SUPID);
check('B first approve is done, second answers "already" (no error)', $r1['done'] === true && $r2['done'] === false && $r2['already'] === true && str_contains($r2['message'], 'already'), json_encode([$r1, $r2]));
$ra = $row($bA);
check('B booking summary: processed, amount 800', (string) $ra['refund_status'] === 'processed' && (float) $ra['refund_amount'] === 800.0);
$rr = $refunds($bA);
check('B exactly one refunds row, status approved (money not sent yet), approved_by / approved_at set',
    count($rr) === 1 && (string) $rr[0]['status'] === 'approved' && (int) $rr[0]['approved_by'] === $SUPID && !empty($rr[0]['approved_at']) && $rr[0]['paid_at'] === null, json_encode($rr));
check('B exactly ONE refund.approve audit row', count($audits($bA, 'refund.approve')) === 1, (string) count($audits($bA, 'refund.approve')));
$m = $msgs($bA);
check('B exactly ONE customer message, the existing "Refund approved" text', count($m) === 1 && str_contains((string) $m[0]['body'], 'Refund approved') && (string) $m[0]['status'] === 'skipped', json_encode(array_column($m, 'status')));
check('B the refunds row points at the verified payment', (int) $rr[0]['payment_id'] === (int) Database::scalar("SELECT id FROM payments WHERE booking_id = :b AND status = 'verified' ORDER BY id DESC LIMIT 1", ['b' => (int) $bA['id']], 0));

/* ---------------- C. the cap ---------------- */
echo "\n-- C cap = money received\n";
// 2-seat booking: 2 x 1000 paid; one seat cancelled lowered total_amount to 1000; both seats' refund parked = 2000
$bC = $mk(1000, 2000, 2000);
check('C capFor = verified 2000 (not the 1000 total)', RefundDesk::capFor((int) $bC['id'])['cap'] === 2000.0, json_encode(RefundDesk::capFor((int) $bC['id'])));
$e = $err(static fn() => RefundDesk::approve((int) $bC['id'], 2000.01, '', $SUPID));
check('C one paisa over the money received is refused', str_contains($e, 'cannot be more than'), $e);
check('C …and nothing changed: still pending, no refunds row, no audit, no message',
    (string) $row($bC)['refund_status'] === 'pending' && $refunds($bC) === [] && $audits($bC, 'refund.approve') === [] && $msgs($bC) === []);
$r = RefundDesk::approve((int) $bC['id'], 2000, 'per-seat full refund', $SUPID);
check('C per-seat FULL refund (2000 > the 1000 total, = the 2000 received) is approvable', $r['done'] && (float) $row($bC)['refund_amount'] === 2000.0, json_encode($r));
check('C after approval nothing is left to refund (cap 0)', RefundDesk::capFor((int) $bC['id'])['cap'] === 0.0);
$e = $err(static fn() => RefundDesk::approve((int) $bA['id'], 0, '', $SUPID));
check('C a zero amount is refused', str_contains($e, 'amount'), $e);

// money not verified does not count
$bC2 = $mk(1000, 1000, 500, 'pending', 'cancelled', 'pending');
$e = $err(static fn() => RefundDesk::approve((int) $bC2['id'], 500, '', $SUPID));
check('C an unverified (pending) payment is not received money: refused', str_contains($e, 'cannot be more than'), $e);
// production HELD money counts, UAT never
Database::insert('pay_intents', ['booking_id' => (int) $bC2['id'], 'provider' => 'icici', 'kind' => 'sale', 'ref' => 'P1F' . $tag . 'U', 'amount' => 900,
    'currency' => 'INR', 'state' => 'paid', 'env' => 'uat', 'last_code' => 'HELD']);
check('C UAT HELD money never counts', RefundDesk::capFor((int) $bC2['id'])['cap'] === 0.0, json_encode(RefundDesk::capFor((int) $bC2['id'])));
Database::insert('pay_intents', ['booking_id' => (int) $bC2['id'], 'provider' => 'icici', 'kind' => 'sale', 'ref' => 'P1F' . $tag . 'P', 'amount' => 500,
    'currency' => 'INR', 'state' => 'paid', 'env' => 'production', 'last_code' => 'HELD']);
$c2 = RefundDesk::capFor((int) $bC2['id']);
check('C production HELD money counts as received', $c2['held'] === 500.0 && $c2['cap'] === 500.0, json_encode($c2));
$r = RefundDesk::approve((int) $bC2['id'], 500, 'held money back', $SUPID);
check('C held money can be approved up to what the bank took', $r['done'] === true);

/* ---------------- D. deny / reopen ---------------- */
echo "\n-- D deny needs a reason; reopen is audited\n";
$bD = $mk(1000, 1000, 600);
check('D an empty reason is refused', str_contains($err(static fn() => RefundDesk::deny((int) $bD['id'], '   ', $SUPID)), 'reason'));
check('D a two-letter reason is refused', str_contains($err(static fn() => RefundDesk::deny((int) $bD['id'], 'no', $SUPID)), 'reason'));
check('D …nothing changed', (string) $row($bD)['refund_status'] === 'pending' && $audits($bD, 'refund.deny') === []);
$d1 = RefundDesk::deny((int) $bD['id'], 'Travelled on the bus - no refund due', $SUPID);
$d2 = RefundDesk::deny((int) $bD['id'], 'Travelled on the bus - no refund due', $SUPID);
check('D deny then deny again: done, then already', $d1['done'] && !$d2['done']);
check('D ONE refund.deny audit, ONE message, ONE denied refunds row with the reason',
    count($audits($bD, 'refund.deny')) === 1 && count($msgs($bD)) === 1 && count($refunds($bD)) === 1
    && (string) $refunds($bD)[0]['status'] === 'denied' && str_contains((string) $refunds($bD)[0]['note'], 'Travelled'), json_encode([count($audits($bD, 'refund.deny')), count($msgs($bD))]));
check('D the customer message carries the reason', str_contains((string) ($msgs($bD)[0]['body'] ?? ''), 'Travelled on the bus'));
$e = $err(static fn() => RefundDesk::approve((int) $bD['id'], 600, '', $SUPID));
check('D approve refuses a declined refund (approve only from pending)', str_contains($e, 're-open'), $e);
$o1 = RefundDesk::reopen((int) $bD['id'], 'Customer sent proof he did not travel', $SUPID);
$o2 = RefundDesk::reopen((int) $bD['id'], 'again', $SUPID);
$ro = $audits($bD, 'refund.reopen');
$roOld = json_decode((string) ($ro[0]['old_value'] ?? ''), true) ?: [];
$roNew = json_decode((string) ($ro[0]['new_value'] ?? ''), true) ?: [];
check('D reopen then reopen again: done, then already; ONE audit row', $o1['done'] && !$o2['done'] && count($ro) === 1);
check('D reopen audit has the real before (denied) and after (pending)', ($roOld['refund_status'] ?? '') === 'denied' && ($roNew['refund_status'] ?? '') === 'pending'
    && (float) ($roOld['refund_amount'] ?? -1) === 600.0, json_encode([$roOld, $roNew]));
check('D reopen sends no message', count($msgs($bD)) === 1);
$e = $err(static fn() => RefundDesk::reopen((int) $bA['id'], '', $SUPID));
check('D reopen refuses an approved refund', str_contains($e, 'Only a declined'), $e);

/* ---------------- E. markPaid ---------------- */
echo "\n-- E markPaid needs proof\n";
check('E no method is refused', str_contains($err(static fn() => RefundDesk::markPaid((int) $bA['id'], '', '', '', $SUPID)), 'how the money'));
check('E UPI with no UTR is refused', str_contains($err(static fn() => RefundDesk::markPaid((int) $bA['id'], 'upi', '', '', $SUPID)), 'UTR'));
check('E a UTR with a dash / too short is refused', str_contains($err(static fn() => RefundDesk::markPaid((int) $bA['id'], 'bank', 'AB-12', '', $SUPID)), 'UTR'));
check('E an unknown method is refused', str_contains($err(static fn() => RefundDesk::markPaid((int) $bA['id'], 'crypto', 'ABC12345', '', $SUPID)), 'Unknown'));
check('E …nothing changed', (string) $refunds($bA)[0]['status'] === 'approved' && $audits($bA, 'refund.paid') === []);
$UTR = '4' . str_pad((string) random_int(1, 99999999999), 11, '0', STR_PAD_LEFT);
$p1 = RefundDesk::markPaid((int) $bA['id'], 'upi', ' ' . substr($UTR, 0, 6) . ' ' . substr($UTR, 6) . ' ', 'sent from SBI', $SUPID);
$p2 = RefundDesk::markPaid((int) $bA['id'], 'upi', $UTR, 'sent from SBI', $SUPID);
$rA = $refunds($bA)[0];
check('E paid then paid again: done, then already', $p1['done'] && !$p2['done'], json_encode([$p1, $p2]));
check('E the refunds row is paid with method, UTR (spaces removed), paid_by / paid_at',
    (string) $rA['status'] === 'paid' && (string) $rA['method'] === 'upi' && (string) $rA['utr'] === $UTR && (int) $rA['paid_by'] === $SUPID && !empty($rA['paid_at']), json_encode($rA));
check('E bookings.refund_ref carries the UTR, status stays processed', (string) $row($bA)['refund_ref'] === 'upi ' . $UTR && (string) $row($bA)['refund_status'] === 'processed');
check('E ONE refund.paid audit; customer messages: approve + paid = 2, the second with the UTR',
    count($audits($bA, 'refund.paid')) === 1 && count($msgs($bA)) === 2 && str_contains((string) $msgs($bA)[1]['body'], $UTR), (string) count($msgs($bA)));
// duplicate UTR on another refund, same method
$e = $err(static fn() => RefundDesk::markPaid((int) $bC['id'], 'upi', $UTR, '', $SUPID));
check('E the same UPI UTR on another refund is refused and names the PNR', str_contains($e, 'already on the refund for ' . $bA['pnr']), $e);
check('E …and that refund stays approved, no audit', (string) $refunds($bC)[0]['status'] === 'approved' && $audits($bC, 'refund.paid') === []);
$e = $err(static function () use ($UTR, $bC, $SUPID) {
    Database::run("UPDATE refunds SET status = 'paid', method = 'upi', utr = :u WHERE booking_id = :b", ['u' => $UTR, 'b' => (int) $bC['id']]);
});
check('E the database itself refuses a duplicate (method, utr) - the UNIQUE key', $e !== '' && str_contains($e, 'uq_refunds_method_utr'), $e);
$pb = RefundDesk::markPaid((int) $bC['id'], 'cash', '', 'counter cash, receipt in file', $SUPID);
check('E cash needs no UTR', $pb['done'] && (string) $refunds($bC)[0]['method'] === 'cash' && $refunds($bC)[0]['utr'] === null && (string) $row($bC)['refund_ref'] === 'cash');
// approve + paid in one click
$bE = $mk(1500, 1500, 1500);
$UTR2 = 'N' . strtoupper(bin2hex(random_bytes(6)));
$e = $err(static fn() => RefundDesk::approve((int) $bE['id'], 1500, '', $SUPID, 'upi', $UTR));
check('E approve + paid with a UTR already used is refused before anything changes', str_contains($e, 'already on the refund') && (string) $row($bE)['refund_status'] === 'pending' && $refunds($bE) === [], $e);
$rE = RefundDesk::approve((int) $bE['id'], 1500, 'neft back', $SUPID, 'bank', $UTR2);
check('E approve + paid in ONE click: one paid row, ONE message carrying the UTR', $rE['done'] && count($refunds($bE)) === 1 && (string) $refunds($bE)[0]['status'] === 'paid'
    && count($msgs($bE)) === 1 && str_contains((string) $msgs($bE)[0]['body'], $UTR2), json_encode($refunds($bE)));
$e = $err(static fn() => RefundDesk::markPaid((int) $bD['id'], 'upi', 'ABCDEF123', '', $SUPID));
check('E markPaid refuses a refund that is not approved', str_contains($e, 'not approved'), $e);

/* ---------------- F. audit rows ---------------- */
echo "\n-- F audit rows carry who / before / after / IP / device\n";
$ok = true; $why = '';
foreach ([[$bA, 'refund.approve'], [$bA, 'refund.paid'], [$bD, 'refund.deny'], [$bD, 'refund.reopen']] as [$b, $act]) {
    $a = $audits($b, $act)[0] ?? null;
    $old = json_decode((string) ($a['old_value'] ?? ''), true) ?: [];
    $new = json_decode((string) ($a['new_value'] ?? ''), true) ?: [];
    $good = $a !== null && (int) $a['actor_id'] === $SUPID && isset($old['refund_status'], $new['refund_status'])
        && (string) $a['ip_address'] === P1F_IP && ($new['ip'] ?? '') === P1F_IP && ($new['device'] ?? '') === P1F_UA && !empty($a['created_at']);
    if (!$good) { $ok = false; $why .= $act . ' ' . json_encode($a) . ' '; }
}
check('F approve / paid / deny / reopen: actor, before, after, IP, device, when', $ok, $why);
$ap = json_decode((string) ($audits($bA, 'refund.approve')[0]['old_value'] ?? ''), true) ?: [];
$an = json_decode((string) ($audits($bA, 'refund.approve')[0]['new_value'] ?? ''), true) ?: [];
check('F approve before = pending 800, after = processed 800 + refund id + cap', ($ap['refund_status'] ?? '') === 'pending' && ($an['refund_status'] ?? '') === 'processed'
    && (float) ($an['refund_amount'] ?? 0) === 800.0 && (int) ($an['refund_id'] ?? 0) === (int) $refunds($bA)[0]['id'] && isset($an['cap']), json_encode([$ap, $an]));

/* ---------------- G. held money ---------------- */
echo "\n-- G Held money (read only) + record\n";
$bG1 = $mk(1000, 1000, 0, 'none', 'cancelled');                    // force-cancelled with a verified payment
Logger::audit('booking.force_cancel', 'booking', (string) $bG1['pnr'], ['status' => 'confirmed'], ['status' => 'cancelled'], 'p1 refund test');
$bG2 = $mk(1000, 1000, 0, 'none', 'rejected', 'rejected');          // bank-signed ICICI money on a rejected booking
Database::run("UPDATE payments SET method = 'bank', utr_number = :u, match_hint = 'icici_paid' WHERE booking_id = :b", ['u' => 'ICICI-P1F' . $tag, 'b' => (int) $bG2['id']]);
$bG3 = $mk(1000, 0, 0, 'none', 'cancelled', 'pending');             // HELD at the bank
Database::insert('pay_intents', ['booking_id' => (int) $bG3['id'], 'provider' => 'icici', 'kind' => 'sale', 'ref' => 'P1F' . $tag . 'H', 'amount' => 1000,
    'currency' => 'INR', 'state' => 'paid', 'env' => 'production', 'last_code' => 'HELD']);
$bG4 = $mk(1000, 0, 0, 'none', 'cancelled', 'pending');             // nothing received
$maxAudit = (int) Database::scalar('SELECT COALESCE(MAX(id),0) FROM audit_logs', [], 0);
$snapB = Database::fetchAll('SELECT id, status, refund_status, refund_amount FROM bookings WHERE contact_phone = :p ORDER BY id', ['p' => P1F_PHONE]);
$held = RefundDesk::heldMoney();
$has = static fn(array $list, array $b): bool => in_array((int) $b['id'], array_map(static fn(array $r): int => (int) $r['booking_id'], $list), true);
check('G a production HELD intent is listed', $has($held['intents'], $bG3));
check('G bank-signed icici_paid money on a rejected booking is listed', $has($held['icici'], $bG2));
check('G a force-cancelled booking with a verified payment is listed', $has($held['forced'], $bG1));
check('G a booking with no money is not listed', !$has($held['forced'], $bG4) && !$has($held['icici'], $bG4) && !$has($held['intents'], $bG4));
check('G listing changed nothing (no audit row, no booking row)', (int) Database::scalar('SELECT COALESCE(MAX(id),0) FROM audit_logs', [], 0) === $maxAudit
    && Database::fetchAll('SELECT id, status, refund_status, refund_amount FROM bookings WHERE contact_phone = :p ORDER BY id', ['p' => P1F_PHONE]) === $snapB);
check('G the bank-held ICICI money on the rejected booking counts in the cap', RefundDesk::capFor((int) $bG2['id'])['cap'] === 1000.0, json_encode(RefundDesk::capFor((int) $bG2['id'])));
check('G record needs a reason', str_contains($err(static fn() => RefundDesk::record((int) $bG1['id'], '', $SUPID)), 'why'));
$g1 = RefundDesk::record((int) $bG1['id'], 'Force-cancelled after payment - owner to decide', $SUPID);
$g2 = RefundDesk::record((int) $bG1['id'], 'Force-cancelled after payment - owner to decide', $SUPID);
check('G record: done, then already; the booking is now pending with amount 0 for the owner to type', $g1['done'] && !$g2['done']
    && (string) $row($bG1)['refund_status'] === 'pending' && (float) $row($bG1)['refund_amount'] === 0.0);
$ga = $audits($bG1, 'refund.record');
$gaNew = json_decode((string) ($ga[0]['new_value'] ?? ''), true) ?: [];
check('G ONE refund.record audit with before none / after pending / received', count($ga) === 1 && ($gaNew['refund_status'] ?? '') === 'pending' && (float) ($gaNew['received'] ?? 0) === 1000.0
    && str_contains((string) $ga[0]['old_value'], '"none"'));
check('G record sends no customer message', $msgs($bG1) === []);
check('G record refuses a booking with no money received', str_contains($err(static fn() => RefundDesk::record((int) $bG4['id'], 'just checking this one', $SUPID)), 'No received money'));
check('G record refuses a booking that already has a refund', str_contains($err(static fn() => RefundDesk::record((int) $bA['id'], 'just checking this one', $SUPID)), 'already has a refund'));
$r = RefundDesk::approve((int) $bG1['id'], 1000, 'full refund after force-cancel', $SUPID);
check('G …and the normal approve flow then works on it', $r['done'] && (string) $row($bG1)['refund_status'] === 'processed');

/* ---------------- H. the page ---------------- */
echo "\n-- H admin/refunds.php\n";
$ini = php_ini_loaded_file();
$page = static function (array $get, ?array $post = null) use ($ini, $SUPID): string {
    Database::run('DELETE FROM rate_limits WHERE identifier = :i', ['i' => P1F_IP]);
    $cmd = escapeshellarg(PHP_BINARY) . ($ini ? ' -c ' . escapeshellarg($ini) : '') . ' -d extension=php_sodium.dll -d extension=php_intl.dll ' . escapeshellarg(__FILE__) . ' --page '
        . escapeshellarg(base64_encode((string) json_encode(['admin' => $SUPID, 'get' => $get, 'post' => $post]))) . ' 2>&1';
    return (string) shell_exec($cmd);
};
$warn = static fn(string $h): bool => preg_match('/(Warning|Notice|Deprecated|Fatal error|Uncaught)[: ]/', $h) === 1;
$bH = $mk(1200, 1200, 900);
$h1 = $page(['tab' => 'pending'], ['action' => 'approve', 'booking_id' => (string) $bH['id'], 'amount' => '900', 'method' => '', 'utr' => '', 'note' => '']);
$h2 = $page(['tab' => 'pending'], ['action' => 'approve', 'booking_id' => (string) $bH['id'], 'amount' => '900', 'method' => '', 'utr' => '', 'note' => '']);
check('H double POST: the first approves, the second answers "already" as a warning', str_contains($h1, 'flash ok') && str_contains($h1, 'approved for ' . $bH['pnr'])
    && str_contains($h2, 'flash warn') && str_contains($h2, 'already approved') && !$warn($h1) && !$warn($h2), substr(strip_tags($h2), 0, 400));
check('H …ONE audit row, ONE message, ONE refunds row', count($audits($bH, 'refund.approve')) === 1 && count($msgs($bH)) === 1 && count($refunds($bH)) === 1);
$au = $audits($bH, 'refund.approve')[0];
check('H the page\'s audit row has the admin, the IP and the device', (int) $au['actor_id'] === $SUPID && (string) $au['ip_address'] === P1F_IP
    && ((json_decode((string) $au['new_value'], true) ?: [])['device'] ?? '') === P1F_UA);
$h3 = $page(['tab' => 'processed']);
check('H Approved tab: the row shows "money not sent yet" and a Mark paid form with the one-click guard',
    str_contains($h3, 'approved, money not sent yet') && str_contains($h3, 'value="paid"') && str_contains($h3, 'rf-once') && !$warn($h3));
$h4 = $page(['tab' => 'processed'], ['action' => 'paid', 'booking_id' => (string) $bH['id'], 'method' => 'upi', 'utr' => '', 'note' => '']);
check('H Mark paid without a UTR is refused on the page', str_contains($h4, 'flash bad') && str_contains($h4, 'UTR') && (string) $refunds($bH)[0]['status'] === 'approved');
$h5 = $page(['tab' => 'pending']);
check('H pending form: method + UTR fields, Decline skips the amount check, one-click script', str_contains($h5, 'name="utr"') && str_contains($h5, 'name="method"')
    && str_contains($h5, 'formnovalidate') && str_contains($h5, "form.rf-once") && !$warn($h5));
$h6 = $page(['tab' => 'held']);
check('H Held money tab lists the HELD / icici / force-cancel rows and offers "Record refund"', str_contains($h6, (string) $bG3['pnr']) && str_contains($h6, (string) $bG2['pnr'])
    && str_contains($h6, 'value="record"') && !$warn($h6), substr(strip_tags($h6), 0, 300));
$h7 = $page(['tab' => 'held'], ['action' => 'record', 'booking_id' => (string) $bG2['id'], 'note' => 'ICICI money on a rejected ticket']);
check('H Record refund from the Held money tab puts it on the desk', str_contains($h7, 'flash ok') && (string) $row($bG2)['refund_status'] === 'pending');

/* ---------------- I. no automation ---------------- */
echo "\n-- I nothing automatic\n";
$src = (string) file_get_contents($ROOT . '/includes/refunddesk.php');
check('I RefundDesk calls no bank / gateway / HTTP', !preg_match('/curl_|icici_booking|icici_status|file_get_contents\s*\(|stream_context|ICICI_URL/i', $src));
$callers = [];
foreach (['cron', 'api', 'includes', 'payment', 'admin'] as $dir) {
    foreach (new RecursiveIteratorIterator(new RecursiveDirectoryIterator($ROOT . '/' . $dir, FilesystemIterator::SKIP_DOTS)) as $f) {
        if (substr((string) $f, -4) !== '.php') { continue; }
        $rel = str_replace('\\', '/', substr((string) $f, strlen($ROOT) + 1));
        if (in_array($rel, ['includes/refunddesk.php', 'admin/refunds.php'], true)) { continue; }
        if (preg_match('/RefundDesk::(approve|markPaid|deny|reopen|record)\b/', (string) file_get_contents((string) $f))) { $callers[] = $rel; }
    }
}
check('I only admin/refunds.php (one click) calls a RefundDesk decision - no cron, no bulk', $callers === [], implode(', ', $callers));
$pg = (string) file_get_contents($ROOT . '/admin/refunds.php');
check('I the page offers no bulk action (one booking_id per form)', !preg_match('/name="booking_ids?\[\]"|value="bulk|select_all|type="checkbox"/i', $pg));

echo "\n  $pass passed, $fail failed\n";
exit($fail === 0 ? 0 : 1);
