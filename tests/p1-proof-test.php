<?php
/**
 * =====================================================================
 *  tests/p1-proof-test.php — the payment-proof rules inside BookingService::submitPaymentProof
 *  and the money audit trail (p1, 14 Dec 2026: P2-1, P2-4, P3-4)
 *
 *   A P2-1 a typed UTR after the bank's own ICICI proof (icici_paid / icici_uat_test) is refused,
 *          nothing stored; a staff-typed 'ICICI-' (no bank hint) or a rejected bank proof does not block
 *   B P2-1 the bank's ICICI proof over a typed UTR: the bank wins, the typed UTR stays on match_note,
 *          ONE admin alert "customer also sent UTR …", payment.proof audit with real before / after
 *   C P2-4 one reference, one booking: the same UTR (same letters + digits) on a second booking is
 *          refused, nothing stored; another spelling ("UTR X" / "Ref no: X") is refused once the other
 *          booking's money is VERIFIED (two pending claims stay for a person: fp1's rule); the booking's
 *          own UTR again is fine; a person's dupOverride (a reason) stores it and is audited
 *   D the ICICI path: the bank proof for the SAME booking still records (and again, idempotent);
 *          the very same ICICI proof on another booking is refused
 *   E race: the check runs under GET_LOCK('utr_'.<key>) - a claim waits while the first holds the
 *          lock and then sees the first one's UTR; two processes racing the same UTR -> one stored
 *   F P3-4 PayIntents::finish writes ONE audit row per real move (paid / HELD / failed / expired)
 *   G P3-4 Logger::audit keeps the device (User-Agent, cut) at the end of detail; CLI rows unchanged
 *
 *   php -c .claude/php-dev.ini -d extension=php_sodium.dll tests/p1-proof-test.php
 * =====================================================================
 */
declare(strict_types=1);
if (PHP_SAPI !== 'cli') { http_response_code(403); exit('CLI only.'); }

$ROOT = dirname(__DIR__);
const P1P_PHONE = '9000017763';

/* ---------- child: one submitPaymentProof, started at a given instant ---------- */
if (($argv[1] ?? '') === '--claim') {
    define('SHG_APP', true);
    require_once $ROOT . '/includes/bootstrap.php';
    require_once INCLUDE_PATH . '/booking.php';
    if (DB_NAME !== 'shari_test') { exit(2); }
    $at = (float) ($argv[4] ?? 0);
    while (microtime(true) < $at) { usleep(2000); }
    try {
        BookingService::submitPaymentProof((string) $argv[2], ['utr' => (string) $argv[3], 'method' => 'upi']);
        echo "RESULT:OK\n";
    } catch (Throwable $e) {
        echo 'RESULT:ERR ' . $e->getMessage() . "\n";
    }
    exit(0);
}

define('SHG_APP', true);
require_once $ROOT . '/includes/bootstrap.php';
require_once INCLUDE_PATH . '/fare.php';
require_once INCLUDE_PATH . '/seats.php';
require_once INCLUDE_PATH . '/qr.php';
require_once INCLUDE_PATH . '/pdf.php';
require_once INCLUDE_PATH . '/ticket.php';
require_once INCLUDE_PATH . '/booking.php';
require_once INCLUDE_PATH . '/payintents.php';
if (DB_NAME !== 'shari_test') { fwrite(STDERR, "Refusing: not the test database.\n"); exit(2); }

$pass = 0; $fail = 0;
function check(string $l, bool $ok, string $extra = ''): void {
    global $pass, $fail;
    if ($ok) { $pass++; echo "  PASS  $l\n"; } else { $fail++; echo "  FAIL  $l" . ($extra !== '' ? ' — ' . mb_substr($extra, 0, 500) : '') . "\n"; }
}

$keep = [];
function setKeep(string $k, string $v, string $t = 'string'): void {
    global $keep;
    if (!array_key_exists($k, $keep)) { $keep[$k] = Database::fetch('SELECT svalue FROM settings WHERE skey = :k', ['k' => $k]); }
    Settings::set($k, $v, $t, 'payments', false);
    Settings::flush();
}
function cleanup(): void {
    global $keep;
    foreach (Database::fetchAll('SELECT id, pnr FROM bookings WHERE contact_phone = :p', ['p' => P1P_PHONE]) as $r) {
        foreach (glob(TICKET_PATH . '/ticket_' . $r['pnr'] . '*') ?: [] as $f) { @unlink($f); }
        foreach (['booking_collections', 'agent_ledger', 'payment_events', 'payment_reviews', 'notifications', 'pay_intents'] as $t) {
            try { Database::run("DELETE FROM $t WHERE booking_id = :b", ['b' => (int) $r['id']]); } catch (Throwable $e) {}
        }
        try { Database::run('DELETE FROM audit_logs WHERE entity_id = :p', ['p' => $r['pnr']]); } catch (Throwable $e) {}
        try { Database::delete('bookings', 'id = :i', ['i' => (int) $r['id']]); } catch (Throwable $e) {}
    }
    try { Database::run("DELETE FROM pay_intents WHERE ref LIKE 'P1PT%'"); } catch (Throwable $e) {}
    try { Database::run("DELETE FROM audit_logs WHERE action = 'p1proof.ua'"); } catch (Throwable $e) {}
    foreach ($keep as $k => $row) {
        if ($row === null) { Database::delete('settings', 'skey = :k', ['k' => $k]); }
        else { Database::run('UPDATE settings SET svalue = :v WHERE skey = :k', ['v' => $row['svalue'], 'k' => $k]); }
    }
    $keep = [];
    Settings::flush();
}
cleanup();                                   // a killed earlier run's rows
register_shutdown_function('cleanup');
unset($_SERVER['HTTP_USER_AGENT']);

echo "\n=== p1: payment-proof rules (P2-1, P2-4) and the money audit trail (P3-4) ===\n\n";
foreach (['whatsapp_notify_customer' => '0', 'whatsapp_notify_admin' => '0', 'email_enabled' => '0'] as $k => $v) { setKeep($k, $v, 'bool'); }

$dates = [];
for ($i = 330; $i >= 200 && count($dates) < 24; $i--) {
    $d = date('Y-m-d', strtotime(todayISO() . " +$i days"));
    if ((int) Database::scalar('SELECT COUNT(*) FROM booking_legs WHERE travel_date = :d', ['d' => $d], 0) === 0) { $dates[] = $d; }
}
$route = Database::fetch("SELECT * FROM routes WHERE coach_type='sleeper' AND is_active=1 ORDER BY id LIMIT 1");
if ($route === null || count($dates) < 20) { echo "  FAIL  no sleeper route / free dates in the test database\n"; exit(1); }
$mk = static function () use ($route, &$dates): array {
    $TD = (string) array_shift($dates);
    Seats::schedule((int) $route['id'], $TD);
    $res = BookingService::create(['routeId' => (int) $route['id'], 'travelDate' => $TD, 'seats' => ['L22'],
        'passengers' => [['name' => 'ZZTEST p1proof', 'age' => 30, 'gender' => 'Male']],
        'contact' => ['phone' => P1P_PHONE], 'bookingMode' => 'sharing', 'paymentMethod' => 'upi', 'isCod' => false, 'boarding' => '']);
    return Database::fetch('SELECT * FROM bookings WHERE pnr = :p', ['p' => $res['pnr']]);
};
$pay = static fn(array $b): array => Database::fetch('SELECT * FROM payments WHERE booking_id = :b ORDER BY id DESC LIMIT 1', ['b' => (int) $b['id']]) ?? [];
$try = static function (array $b, array $data): string {
    try { BookingService::submitPaymentProof((string) $b['pnr'], $data); return 'OK'; }
    catch (Throwable $e) { return 'ERR ' . $e->getMessage(); }
};
$audits = static fn(array $b, string $action): array => Database::fetchAll(
    'SELECT * FROM audit_logs WHERE entity_id = :p AND action = :a ORDER BY id', ['p' => (string) $b['pnr'], 'a' => $action]);
$bankMark = static function (array $b, string $hint): void {      // what payment/icici_booking.php does right after the proof
    Database::run('UPDATE payments SET match_hint = :h, match_note = :n WHERE booking_id = :b AND utr_number LIKE \'ICICI-%\'',
        ['h' => $hint, 'n' => 'ICICI PG · bank txn test', 'b' => (int) $b['id']]);
};
$rnd = static fn(string $first): string => $first . (string) random_int(10000000000, 99999999999);   // 12 digits

/* ---------------- A ---------------- */
foreach (['icici_paid', 'icici_uat_test'] as $hint) {
    $a = $mk();
    $bank = 'ICICI-' . random_int(100000000, 999999999);
    check("A[$hint] setup: the bank proof records", $try($a, ['utr' => $bank, 'payerName' => 'ICICI PG', 'method' => 'bank']) === 'OK');
    $bankMark($a, $hint);
    $before = $pay($a);
    $r = $try($a, ['utr' => $rnd('7'), 'method' => 'upi']);
    check("A[$hint] a typed UTR after the bank proof is refused: 'do not pay again'", str_starts_with($r, 'ERR') && str_contains($r, 'do not pay again'), $r);
    $after = $pay($a);
    check("A[$hint] ... nothing stored (UTR, method, status, hint unchanged)", $after['utr_number'] === $bank && $after['method'] === $before['method']
        && $after['status'] === 'pending' && $after['match_hint'] === $hint && $after['updated_at'] === $before['updated_at'], json_encode($after));
    check("A[$hint] ... one audit row payment.proof_refused with the bank proof as before", count($rf = $audits($a, 'payment.proof_refused')) === 1
        && (json_decode((string) $rf[0]['old_value'], true)['utr'] ?? '') === $bank, json_encode($rf));
}
$a = $mk();
$typedIcici = 'ICICI-' . random_int(100000000, 999999999);
$try($a, ['utr' => $typedIcici, 'method' => 'bank']);                // a person typed it: no bank hint
$t = $rnd('7');
check('A a staff-typed ICICI- with no bank hint does not block a typed UTR', $try($a, ['utr' => $t, 'method' => 'upi']) === 'OK' && $pay($a)['utr_number'] === $t);
$a = $mk();
$bank = 'ICICI-' . random_int(100000000, 999999999);
$try($a, ['utr' => $bank, 'method' => 'bank']);
$bankMark($a, 'icici_paid');
Database::run("UPDATE payments SET status = 'rejected' WHERE booking_id = :b", ['b' => (int) $a['id']]);
$t = $rnd('7');
check('A a bank proof the office REJECTED does not block a new typed UTR', $try($a, ['utr' => $t, 'method' => 'upi']) === 'OK' && $pay($a)['utr_number'] === $t);

/* review: the mark goes with the proof - a REAL payment after a rejected UAT test must be approvable */
require_once INCLUDE_PATH . '/paymentrisk.php';
$a = $mk();
$try($a, ['utr' => 'ICICI-' . random_int(100000000, 999999999), 'payerName' => 'ICICI UAT TEST (not real money)', 'method' => 'bank']);
$bankMark($a, 'icici_uat_test');
check('A setup: the booking holds UAT test money', PaymentRisk::isUatPayment((int) $a['id']));
Database::run("UPDATE payments SET status = 'rejected' WHERE booking_id = :b", ['b' => (int) $a['id']]);
$t = $rnd('7');
check('A a real UTR after the UAT proof was rejected: stored, and no longer marked as test money', $try($a, ['utr' => $t, 'method' => 'upi']) === 'OK'
    && $pay($a)['utr_number'] === $t && $pay($a)['match_hint'] === null && !PaymentRisk::isUatPayment((int) $a['id']), json_encode($pay($a)));
$a = $mk();
$bank = 'ICICI-' . random_int(100000000, 999999999);
$try($a, ['utr' => $bank, 'payerName' => 'ICICI PG', 'method' => 'bank']);      // the bridge has not written its mark yet
check('A a typed UTR in the moment between the bank proof and its mark is refused too', str_starts_with($try($a, ['utr' => $rnd('7'), 'method' => 'upi']), 'ERR') && $pay($a)['utr_number'] === $bank);
check('A a second, different ICICI proof never replaces the first', str_starts_with($try($a, ['utr' => 'ICICI-' . random_int(100000000, 999999999), 'payerName' => 'ICICI PG', 'method' => 'bank']), 'ERR') && $pay($a)['utr_number'] === $bank);
$lk = 'proof_bk_' . (int) $a['id'];
check('A the booking lock is released after every try (stored or refused)', (int) Database::scalar('SELECT IS_FREE_LOCK(:n)', ['n' => $lk], 0) === 1);

/* ---------------- B ---------------- */
$b = $mk();
$typed = $rnd('7');
check('B setup: a typed UTR is stored', $try($b, ['utr' => $typed, 'method' => 'upi']) === 'OK' && $pay($b)['utr_number'] === $typed);
$pr = $audits($b, 'payment.proof');
$o = json_decode((string) ($pr[0]['old_value'] ?? ''), true); $n = json_decode((string) ($pr[0]['new_value'] ?? ''), true);
check('B payment.proof audit has a real before {utr,method,status} and after', is_array($o) && ($o['utr'] ?? null) === '' && ($o['status'] ?? '') === 'pending'
    && isset($o['method']) && is_array($n) && ($n['utr'] ?? '') === $typed && ($n['method'] ?? '') === 'upi' && ($n['status'] ?? '') === 'pending', json_encode($pr));
$bank = 'ICICI-' . random_int(100000000, 999999999);
check('B the bank proof over a typed UTR: recorded (the bank wins)', $try($b, ['utr' => $bank, 'payerName' => 'ICICI PG', 'method' => 'bank']) === 'OK'
    && $pay($b)['utr_number'] === $bank);
check('B ... the typed UTR stays on match_note', str_contains((string) $pay($b)['match_note'], 'customer also sent UTR ' . $typed), (string) $pay($b)['match_note']);
$alerts = static fn(array $bk): int => (int) Database::scalar("SELECT COUNT(*) FROM notifications WHERE audience = 'admin' AND booking_id = :b AND title LIKE 'Double payment?%'", ['b' => (int) $bk['id']], 0);
check('B ... ONE admin alert "customer also sent UTR …, check for double payment"', $alerts($b) === 1
    && Database::exists("SELECT 1 FROM notifications WHERE booking_id = :b AND body LIKE :t", ['b' => (int) $b['id'], 't' => '%customer also sent UTR ' . $typed . ', check for double payment%']));
$pr = $audits($b, 'payment.proof');
$o = json_decode((string) (end($pr)['old_value'] ?? ''), true); $n = json_decode((string) (end($pr)['new_value'] ?? ''), true);
check('B ... payment.proof audit: before = the typed UTR, after = the bank proof (+ replaced_utr)', ($o['utr'] ?? '') === $typed && ($n['utr'] ?? '') === $bank
    && ($n['replaced_utr'] ?? '') === $typed && ($n['method'] ?? '') === 'bank', json_encode(end($pr)));
check('B the same bank proof again (return + webhook): still recorded, no second alert', $try($b, ['utr' => $bank, 'method' => 'bank']) === 'OK' && $alerts($b) === 1);

/* ---------------- C ---------------- */
$verify = static function (array $bk): void {                         // the office approved it by hand
    Database::run("UPDATE payments SET status = 'verified', verified_at = NOW() WHERE booking_id = :b", ['b' => (int) $bk['id']]);
};
$c1 = $mk(); $c2 = $mk();
$u = $rnd('6');
$try($c1, ['utr' => $u, 'method' => 'upi']);
$r = $try($c2, ['utr' => $u, 'method' => 'upi']);
check('C the same UTR on a second booking: refused', str_starts_with($r, 'ERR') && str_contains($r, 'पहिले नै') && !str_contains($r, (string) $c1['pnr']), $r);
check('C ... nothing stored on it', trim((string) ($pay($c2)['utr_number'] ?? '')) === '', json_encode($pay($c2)));
check('C ... audited payment.dup_utr_refused via proof_core, naming the other PNR',
    count($d = $audits($c2, 'payment.dup_utr_refused')) === 1 && str_contains((string) $d[0]['new_value'], 'proof_core') && str_contains((string) $d[0]['new_value'], (string) $c1['pnr']), json_encode($d));
check('C "<same>" written with spaces / dashes / dots is the same UTR', str_starts_with($try($c2, ['utr' => substr($u, 0, 4) . ' ' . substr($u, 4, 4) . '-' . substr($u, 8, 2) . '.' . substr($u, 10), 'method' => 'upi']), 'ERR')
    && trim((string) ($pay($c2)['utr_number'] ?? '')) === '');
check('C a too-short override reason does not count', str_starts_with($try($c2, ['utr' => $u, 'method' => 'upi', 'dupOverride' => 'ok']), 'ERR'));
check('C a booking sending its OWN UTR again is not a duplicate', $try($c1, ['utr' => $u, 'method' => 'upi']) === 'OK');
/* fp1's rule stays: two PENDING claims in two spellings ("UTR X" / "X") both wait for a person to choose */
check('C "UTR <same>" while the other claim is still PENDING: kept for a person (fp1 "several bookings")', $try($c2, ['utr' => 'UTR ' . $u, 'method' => 'upi']) === 'OK'
    && $pay($c2)['utr_number'] === 'UTR ' . $u);
check('C ... and that booking sending it again is still its own', $try($c2, ['utr' => 'UTR ' . $u, 'method' => 'upi']) === 'OK');
$verify($c1);
$c5 = $mk();
check('C once the other booking\'s payment is VERIFIED, "Ref <same>" (another spelling) is refused', str_starts_with($try($c5, ['utr' => 'Ref ' . $u, 'method' => 'upi']), 'ERR')
    && trim((string) ($pay($c5)['utr_number'] ?? '')) === '');
check('C ... and switching the waiting claim to the exact spelling is refused too', str_starts_with($try($c2, ['utr' => $u, 'method' => 'upi']), 'ERR') && $pay($c2)['utr_number'] === 'UTR ' . $u);
$c3 = $mk(); $c4 = $mk();
$v = $rnd('5');
$try($c3, ['utr' => 'Ref no: ' . $v, 'method' => 'upi']);
$verify($c3);
check('C the other way round: "Ref no: X" verified, then bare X on another booking is refused', str_starts_with($try($c4, ['utr' => $v, 'method' => 'upi']), 'ERR'));
check('C a fresh UTR still goes through', $try($c5, ['utr' => ($f = $rnd('8')), 'method' => 'upi']) === 'OK' && $pay($c5)['utr_number'] === $f);
check('C a reason in dupOverride (a person decided) stores it', $try($c4, ['utr' => $v, 'method' => 'upi', 'dupOverride' => 'office checked the bank: two tickets, one payment']) === 'OK'
    && $pay($c4)['utr_number'] === $v);
$ov = $audits($c4, 'payment.dup_utr_override');
check('C ... and the override is audited with the reason and the other PNR', count($ov) === 1 && str_contains((string) $ov[0]['old_value'], (string) $c3['pnr'])
    && str_contains((string) ($ov[0]['reason'] ?? $ov[0]['detail']), 'office checked'), json_encode($ov));

/* ---------------- D ---------------- */
$d1 = $mk(); $d2 = $mk();
$bank = 'ICICI-' . random_int(100000000, 999999999);
check('D the bank proof for the booking records', $try($d1, ['utr' => $bank, 'payerName' => 'ICICI PG', 'method' => 'bank']) === 'OK' && $pay($d1)['utr_number'] === $bank);
$bankMark($d1, 'icici_paid');
check('D ... and again for the SAME booking (idempotent)', $try($d1, ['utr' => $bank, 'payerName' => 'ICICI PG', 'method' => 'bank']) === 'OK' && $pay($d1)['utr_number'] === $bank);
check('D the very same ICICI proof on another booking is refused', str_starts_with($try($d2, ['utr' => $bank, 'method' => 'bank']), 'ERR')
    && trim((string) ($pay($d2)['utr_number'] ?? '')) === '');

/* ---------------- E ---------------- */
$ini = php_ini_loaded_file();
$php = escapeshellarg(PHP_BINARY) . ($ini ? ' -c ' . escapeshellarg($ini) : '') . ' -d extension=php_sodium.dll ' . escapeshellarg(__FILE__);
$spawn = static function (string $pnr, string $utr, float $at) use ($php) {
    $p = proc_open($php . ' --claim ' . escapeshellarg($pnr) . ' ' . escapeshellarg($utr) . ' ' . escapeshellarg(sprintf('%.3F', $at)),
        [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes);
    return [$p, $pipes];
};
$reap = static function (array $h): string {
    [$p, $pipes] = $h;
    $out = stream_get_contents($pipes[1]) . stream_get_contents($pipes[2]);
    fclose($pipes[1]); fclose($pipes[2]); proc_close($p);
    return preg_match('/RESULT:(.*)/', $out, $m) ? trim($m[1]) : 'NO RESULT: ' . mb_substr($out, 0, 300);
};
/* E1: deterministic - this test holds the lock (as the first claimant would, mid-store); the second claim waits,
   then sees the first one's UTR and refuses */
$e1 = $mk(); $e2 = $mk();
$w = $rnd('7');
check('E1 this test takes the lock utr_<key>', (int) Database::scalar('SELECT GET_LOCK(:n, 1)', ['n' => 'utr_' . $w], 0) === 1);
$h = $spawn((string) $e2['pnr'], substr($w, 0, 6) . ' ' . substr($w, 6), 0);
$waitedT0 = microtime(true);
usleep(2500000);
$running = proc_get_status($h[0])['running'];
check('E1 ... the second claim (another spelling) waits on the lock: still running, nothing stored yet', $running && trim((string) ($pay($e2)['utr_number'] ?? '')) === '');
Database::run('UPDATE payments SET utr_number = :u WHERE booking_id = :b', ['u' => $w, 'b' => (int) $e1['id']]);   // the first claim's store
Database::scalar('SELECT RELEASE_LOCK(:n)', ['n' => 'utr_' . $w], 0);
$res = $reap($h);
check('E1 ... after the lock is released it sees the first UTR and refuses', str_starts_with($res, 'ERR') && trim((string) ($pay($e2)['utr_number'] ?? '')) === '', $res);
/* E2: two processes race the same UTR on two bookings at the same instant -> exactly one stored */
for ($round = 1; $round <= 3; $round++) {
    $r1 = $mk(); $r2 = $mk();
    $x = $rnd('9');
    $at = microtime(true) + 2.5;
    $h1 = $spawn((string) $r1['pnr'], $x, $at);
    $h2 = $spawn((string) $r2['pnr'], $x, $at);
    $o1 = $reap($h1); $o2 = $reap($h2);
    $stored = (int) Database::scalar('SELECT COUNT(*) FROM payments WHERE booking_id IN (:a, :b) AND utr_number = :u', ['a' => (int) $r1['id'], 'b' => (int) $r2['id'], 'u' => $x], 0);
    $oks = (int) ($o1 === 'OK') + (int) ($o2 === 'OK');
    check("E2 round $round: two processes race one UTR on two bookings -> stored once, one OK + one refusal", $stored === 1 && $oks === 1, "$o1 | $o2 | stored $stored");
}

/* ---------------- F ---------------- */
$f = $mk();
$fa = static fn(string $act): array => $audits($f, $act);
$mkI = static fn(string $tag, float $amt): int => PayIntents::create((int) $f['id'], 'icici', 'sale', 'P1PT' . $tag . random_int(100000, 999999), $amt, 'uat');
if (!PayIntents::ready()) {
    check('F pay_intents table present', false, 'run database/upgrade-2026-11-30-pg1-pay-intents.sql');
} else {
    $i1 = $mkI('P', 1250.5);
    check('F finish(paid) moves the intent', PayIntents::finish($i1, 'paid', '000') === true);
    $row = $fa('pay_intent.paid');
    $o = json_decode((string) ($row[0]['old_value'] ?? ''), true); $n = json_decode((string) ($row[0]['new_value'] ?? ''), true);
    $ref = (string) Database::scalar('SELECT ref FROM pay_intents WHERE id = :i', ['i' => $i1], '');
    check('F ... one audit pay_intent.paid on the booking PNR: before {state:open}, after {state, code, ref tail, amount}', count($row) === 1
        && $row[0]['entity_type'] === 'booking' && ($o['state'] ?? '') === 'open' && ($n['state'] ?? '') === 'paid' && ($n['code'] ?? '') === '000'
        && ($n['ref_tail'] ?? '') === substr($ref, -6) && abs((float) ($n['amount'] ?? 0) - 1250.5) < 0.001, json_encode($row));
    check('F ... a second finish does not move it and writes no second row', PayIntents::finish($i1, 'paid', '000') === false && count($fa('pay_intent.paid')) === 1);
    $i2 = $mkI('H', 900);
    PayIntents::finish($i2, 'paid', 'HELD');
    $held = array_values(array_filter($fa('pay_intent.paid'), static fn($r) => str_contains((string) $r['new_value'], '"HELD"')));
    check('F HELD money (paid, code HELD) is audited, saying so', count($held) === 1 && str_contains((string) $held[0]['detail'], 'HELD'), json_encode($held));
    $i3 = $mkI('F', 900); PayIntents::finish($i3, 'failed', '039');
    $i4 = $mkI('E', 900); PayIntents::finish($i4, 'expired', 'NOTFOUND');
    check('F failed and expired are audited too', count($fa('pay_intent.failed')) === 1 && count($fa('pay_intent.expired')) === 1);
    check('F a bad state moves nothing and writes nothing', PayIntents::finish($mkI('X', 900), 'open', '') === false && count($fa('pay_intent.open')) === 0);
}

/* ---------------- G ---------------- */
$uaRow = static function (string $detail): array {
    Logger::audit('p1proof.ua', 'test', 'p1proof', null, null, $detail);
    return Database::fetch("SELECT * FROM audit_logs WHERE action = 'p1proof.ua' ORDER BY id DESC LIMIT 1") ?? [];
};
unset($_SERVER['HTTP_USER_AGENT']);
check('G no User-Agent (CLI / cron): detail exactly as before', ($uaRow('hello')['detail'] ?? null) === 'hello');
$_SERVER['HTTP_USER_AGENT'] = "Mozilla/5.0 (Linux; Android 14)\r\n" . str_repeat('X', 300);
$g = $uaRow('hello');
check('G a User-Agent rides at the end of detail, cut to 180, no control characters', str_starts_with((string) $g['detail'], 'hello · ua: Mozilla/5.0 (Linux; Android 14) X')
    && strlen(substr((string) $g['detail'], strlen('hello · ua: '))) === 180 && !preg_match('/[\r\n]/', (string) $g['detail']), (string) ($g['detail'] ?? ''));
check('G ... an empty detail becomes just "ua: …"', str_starts_with((string) ($uaRow('')['detail'] ?? ''), 'ua: Mozilla/5.0'));
$long = $uaRow(str_repeat('ठ', 300));
check('G ... a long detail is cut (whole characters) so the device still fits in 500', strlen((string) $long['detail']) <= 500 && str_ends_with((string) $long['detail'], str_repeat('X', 50))
    && mb_check_encoding((string) $long['detail'], 'UTF-8'), (string) strlen((string) ($long['detail'] ?? '')));
unset($_SERVER['HTTP_USER_AGENT']);

echo "\n  p1-proof: $pass passed, $fail failed\n";
exit($fail === 0 ? 0 : 1);
