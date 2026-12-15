<?php
/**
 * =====================================================================
 *  tests/p1-risk-test.php — Phase 1 (14 Dec 2026), builder A-risk: P1-1, P5-2, P2-4 (staff part)
 *
 *   A rules without the database: bank-signed needs method bank + "ICICI-" + match_hint 'icici_paid';
 *     the UAT hint; a staff-typed "ICICI-" in any case / spacing / dash (a real ICICN… NEFT UTR passes)
 *   B PaymentRisk::scoreMany / assertApprovable: "ICICI-" alone (no hint) is NOT bank-signed (no -40,
 *     no badge); 'icici_paid' is; 'icici_uat_test' = UAT_TEST (+100, high, no setting hides it, never
 *     skipped as COD) and is refused on EVERY path (queue / booking / bulk / WhatsApp / chalani) even with
 *     the tick, a note and a second person; approveReviewed leaves the booking and payment untouched
 *   C PaymentRisk::utrElsewhere: another booking's UTR in any spelling ("UTR …", spaces); a bank credit
 *     that already PAID another booking = a hard 'credit' stop; the booking's own UTR is not "elsewhere"
 *   D PaymentRisk::bankFeedMany (P5-2): paid another PNR / seen (state) / seen on this booking / not seen;
 *     system proofs are not looked up; nothing in bank_credits changes
 *   E admin/booking-view.php: a staff-typed ICICI- reference is refused (upload + Quick Edit) and nothing
 *     is stored; a UTR on another booking warns and asks for a reason; with the reason it saves and the
 *     override is audited (before / after / reason / IP / device); a credit-paid reference is refused
 *   F admin/payments.php: the UAT card says "UAT test - not real money" and has no Approve; the approve
 *     POST answers need=uat; "Online received" (cod_settle) refuses UAT money; Bank-verified only for
 *     icici_paid; the feed badge names the PNR a credit already paid
 *
 *   php -c .claude/php-dev.ini -d extension=php_sodium.dll -d extension=php_intl.dll tests/p1-risk-test.php
 *  Creates its own bookings (phone 9000017741), credits (txn P1R…) and admins, and removes them again.
 *  Never calls a bank: no ICICI code is loaded.
 * =====================================================================
 */
declare(strict_types=1);
if (PHP_SAPI !== 'cli') { http_response_code(403); exit('CLI only.'); }

$ROOT = dirname(__DIR__);
const P1R_PHONE = '9000017741';
const P1R_IP    = '203.0.113.141';
const P1R_UA    = 'P1RiskTest/1.0 (device check)';

/* ---------- child: one admin page as a signed-in admin ---------- */
if (($argv[1] ?? '') === '--page') {
    $cfg = json_decode((string) base64_decode((string) ($argv[2] ?? '')), true) ?: [];
    $script = (string) ($cfg['script'] ?? 'admin/booking-view.php');
    if (!in_array($script, ['admin/booking-view.php', 'admin/payments.php'], true)) { exit(3); }
    $_SERVER['HTTP_HOST'] = 'localhost';
    $_SERVER['REMOTE_ADDR'] = P1R_IP;
    $_SERVER['HTTP_USER_AGENT'] = P1R_UA;
    $_SERVER['REQUEST_METHOD'] = 'GET';
    $_SERVER['SCRIPT_NAME'] = '/' . $script;
    $_SERVER['REQUEST_URI'] = '/' . $script;
    if (!empty($cfg['ajax'])) { $_SERVER['HTTP_X_REQUESTED_WITH'] = 'XMLHttpRequest'; }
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
    register_shutdown_function(static function (): void { echo "\n<!--HTTP:" . http_response_code() . "-->\n"; });
    require $ROOT . '/' . $script;
    exit(0);
}

define('SHG_APP', true);
require_once $ROOT . '/includes/bootstrap.php';
if (!defined('DB_NAME') || DB_NAME !== 'shari_test') { echo "  SKIP  not shari_test\n"; exit(0); }
require_once INCLUDE_PATH . '/fare.php';
require_once INCLUDE_PATH . '/seats.php';
require_once INCLUDE_PATH . '/booking.php';
require_once INCLUDE_PATH . '/paymentrisk.php';
require_once INCLUDE_PATH . '/paycredits.php';

$pass = 0; $fail = 0;
function check(string $l, bool $ok, string $extra = ''): void {
    global $pass, $fail;
    if ($ok) { $pass++; echo "  PASS  $l\n"; } else { $fail++; echo "  FAIL  $l" . ($extra !== '' ? " — $extra" : '') . "\n"; }
}

$keep = [];
function setKeep(string $k, string $v, string $t = 'string'): void {
    global $keep;
    if (!array_key_exists($k, $keep)) { $keep[$k] = Database::fetch('SELECT svalue, stype FROM settings WHERE skey = :k', ['k' => $k]); }
    Settings::set($k, $v, $t, 'payments', false);
    Settings::flush();
}
$madeAdmins = [];
function cleanup(): void {
    global $keep, $madeAdmins;
    foreach (Database::fetchAll('SELECT id, pnr FROM bookings WHERE contact_phone = :p', ['p' => P1R_PHONE]) as $r) {
        foreach (glob(TICKET_PATH . '/ticket_' . $r['pnr'] . '*') ?: [] as $f) { @unlink($f); }
        foreach (['booking_collections', 'agent_ledger', 'pay_events', 'payment_events', 'payment_reviews', 'notifications', 'payment_screenshots'] as $t) {
            try { Database::run("DELETE FROM $t WHERE booking_id = :b", ['b' => (int) $r['id']]); } catch (Throwable $e) {}
        }
        try { Database::run('DELETE FROM audit_logs WHERE entity_id = :p', ['p' => $r['pnr']]); } catch (Throwable $e) {}
        Database::delete('bookings', 'id = :i', ['i' => (int) $r['id']]);
    }
    try { Database::run("DELETE FROM bank_credits WHERE txn_id LIKE 'P1R%'"); } catch (Throwable $e) {}
    try { Database::run('DELETE FROM rate_limits WHERE identifier = :i', ['i' => P1R_IP]); } catch (Throwable $e) {}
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

/* ---------------- A. rules (no database) ---------------- */
echo "\n-- A rules\n";
check('A bank + ICICI- + icici_paid = bank-signed', PaymentRisk::isBankSigned('bank', 'ICICI-123456789', 'icici_paid'));
check('A bank + ICICI- with NO hint is not bank-signed (the prefix alone is never trusted)', !PaymentRisk::isBankSigned('bank', 'ICICI-123456789', null) && !PaymentRisk::isBankSigned('bank', 'ICICI-123456789', ''));
check('A bank + ICICI- + icici_uat_test is not bank-signed', !PaymentRisk::isBankSigned('bank', 'ICICI-123456789', 'icici_uat_test'));
check('A upi + ICICI- + icici_paid is not bank-signed (method)', !PaymentRisk::isBankSigned('upi', 'ICICI-123456789', 'icici_paid'));
check('A bank + a typed UTR + icici_paid is not bank-signed (a stale hint on a re-used row)', !PaymentRisk::isBankSigned('bank', '412345678901', 'icici_paid'));
check('A UAT hint read in any case', PaymentRisk::isUatHint('icici_uat_test') && PaymentRisk::isUatHint(' ICICI_UAT_TEST ') && !PaymentRisk::isUatHint('icici_paid') && !PaymentRisk::isUatHint(null));
$iciciYes = ['ICICI-123456', 'icici-123456', ' Icici - 123456', 'I C I C I-99', "ICICI\u{2013}123", 'ICICI_123', 'ICICI:123', 'icici /12'];
$iciciNo  = ['ICICN52025010112345', 'ICICR52025010112345', '412345678901', 'UTR ICICI-12', 'MYICICI-12', ''];
check('A staff "ICICI-" refused in any case / spacing / dash', array_filter($iciciYes, static fn($s) => !PaymentRisk::isIciciRef($s)) === [], implode(' | ', array_filter($iciciYes, static fn($s) => !PaymentRisk::isIciciRef($s))));
check('A a real ICICI NEFT / RTGS UTR (ICICN… / ICICR…) and other text pass', array_filter($iciciNo, static fn($s) => PaymentRisk::isIciciRef($s)) === [], implode(' | ', array_filter($iciciNo, static fn($s) => PaymentRisk::isIciciRef($s))));
check('A UAT_TEST weight is fixed at +100', PaymentRisk::weight('UAT_TEST') === 100);

/* ---------------- bookings ---------------- */
$TD = '';
for ($i = 140; $i >= 95; $i--) {
    $d = date('Y-m-d', strtotime(todayISO() . " +$i days"));
    if ((int) Database::scalar('SELECT COUNT(*) FROM booking_legs WHERE travel_date = :d', ['d' => $d], 0) === 0) { $TD = $d; break; }
}
$route = Database::fetch("SELECT * FROM routes WHERE coach_type='sleeper' AND is_active=1 ORDER BY id LIMIT 1");
if ($TD === '' || $route === null) { check('a free travel date and a sleeper route', false); echo "\n  $pass passed, $fail failed\n"; exit(1); }
Seats::schedule((int) $route['id'], $TD);
$seatList = array_merge(array_map(static fn(int $n): string => 'L' . $n, range(12, 36, 2)), array_map(static fn(int $n): string => 'U' . $n, range(2, 36, 2)));
$mk = static function () use ($route, $TD, &$seatList): array {
    $res = BookingService::create(['routeId' => (int) $route['id'], 'travelDate' => $TD, 'seats' => [(string) array_shift($seatList)],
        'passengers' => [['name' => 'ZZTEST p1risk', 'age' => 30, 'gender' => 'Male']],
        'contact' => ['phone' => P1R_PHONE], 'bookingMode' => 'sharing', 'paymentMethod' => 'upi', 'isCod' => false, 'boarding' => '']);
    return Database::fetch('SELECT * FROM bookings WHERE pnr = :p', ['p' => $res['pnr']]);
};
$setPay = static function (array $b, array $cols): void {
    Database::run('UPDATE payments SET ' . implode(', ', array_map(static fn($k) => "$k = :$k", array_keys($cols)))
        . ' WHERE id = (SELECT id FROM (SELECT MAX(id) AS id FROM payments WHERE booking_id = :bid) x)', $cols + ['bid' => (int) $b['id']]);
};
$pay = static fn(array $b): array => Database::fetch('SELECT * FROM payments WHERE booking_id = :b ORDER BY id DESC LIMIT 1', ['b' => (int) $b['id']]) ?? [];
$bStatus = static fn(array $b): string => (string) Database::scalar('SELECT status FROM bookings WHERE id = :i', ['i' => (int) $b['id']], '');
$codes = static fn(?array $r): array => $r === null ? [] : array_column($r['reasons'], 'code');
$tag = strtoupper(substr(bin2hex(random_bytes(3)), 0, 5));
$T = static fn(string $n): string => 'P1R' . $tag . $n;
$u12 = static function (): string {
    do { $u = '4' . str_pad((string) random_int(1, 99999999999), 11, '0', STR_PAD_LEFT); }
    while (Database::exists('SELECT 1 FROM payments WHERE utr_number LIKE :u', ['u' => '%' . $u . '%']) || PaymentRisk::utrLooksWrong($u, 'upi') !== null);
    return $u;
};

$b1 = $mk(); $b2 = $mk(); $b3 = $mk(); $b4 = $mk(); $b5 = $mk(); $b6 = $mk();

/* ---------------- B. scoring and the gate ---------------- */
echo "\n-- B bank-signed / UAT in PaymentRisk\n";
$setPay($b1, ['method' => 'bank', 'mode' => 'utr', 'utr_number' => 'ICICI-' . $T('B1'), 'match_hint' => null, 'status' => 'pending']);
$r = PaymentRisk::score((int) $b1['id']);
check('B "ICICI-" typed with no hint: not bank-signed, no BANK_SIGNED -40', $r !== null && $r['bankSigned'] === false && !in_array('BANK_SIGNED', $codes($r), true), json_encode($codes($r)));
$setPay($b1, ['match_hint' => 'icici_paid']);
$r = PaymentRisk::score((int) $b1['id']);
check('B production icici_paid: bank-signed with BANK_SIGNED -40', $r !== null && $r['bankSigned'] === true && in_array('BANK_SIGNED', $codes($r), true) && empty($r['uatTest']));
$setPay($b1, ['method' => 'upi']);
check('B icici_paid but method upi: not bank-signed', PaymentRisk::score((int) $b1['id'])['bankSigned'] === false);
$setPay($b1, ['method' => 'bank']);

$setPay($b2, ['method' => 'bank', 'mode' => 'utr', 'utr_number' => 'ICICI-' . $T('B2'), 'match_hint' => 'icici_uat_test', 'status' => 'pending',
    'payer_name' => 'ICICI UAT TEST (not real money)']);
$r2 = PaymentRisk::score((int) $b2['id']);
check('B UAT money: uatTest, UAT_TEST +100, HIGH, never bank-signed', $r2 !== null && $r2['uatTest'] === true && in_array('UAT_TEST', $codes($r2), true)
    && $r2['level'] === 'high' && $r2['bankSigned'] === false && !in_array('BANK_SIGNED', $codes($r2), true), json_encode([$r2['level'] ?? '', $codes($r2)]));
check('B UAT money: no UTR_FORMAT noise for the bridge\'s own reference', !in_array('UTR_FORMAT', $codes($r2), true));
setKeep('risk_w_uat_test', '0', 'int');
check('B a risk_w_uat_test = 0 setting cannot hide UAT_TEST', in_array('UAT_TEST', $codes(PaymentRisk::score((int) $b2['id'])), true));
Database::run('UPDATE bookings SET is_cod = 1 WHERE id = :i', ['i' => (int) $b2['id']]);
$rc = PaymentRisk::score((int) $b2['id']);
check('B UAT money on a COD booking is not skipped as COD', $rc['skip'] === null && $rc['uatTest'] === true && $rc['level'] === 'high');
Database::run('UPDATE bookings SET is_cod = 0 WHERE id = :i', ['i' => (int) $b2['id']]);
check('B isUatPayment: the UAT booking yes, the production one no', PaymentRisk::isUatPayment((int) $b2['id']) && !PaymentRisk::isUatPayment((int) $b1['id']));

$SUPID = (int) Database::insert('admins', ['username' => 'p1r-sup-' . strtolower($tag), 'password_hash' => password_hash(bin2hex(random_bytes(8)), PASSWORD_DEFAULT),
    'full_name' => 'P1R superadmin', 'role' => 'superadmin', 'is_active' => 1, 'must_change_pw' => 0]);
$madeAdmins[] = $SUPID;
$sup = ['id' => $SUPID, 'role' => 'superadmin'];
$refusals = [];
foreach (['queue', 'booking', 'bulk', 'whatsapp', 'chalani', 'register'] as $via) {
    try {
        PaymentRisk::assertApprovable((int) $b2['id'], $sup, ['via' => $via, 'bankChecked' => true, 'note' => 'I checked the bank statement carefully', 'amountSeen' => (float) $b2['total_amount']]);
        $refusals[$via] = 'approved!';
    } catch (PaymentRiskGate $g) {
        $refusals[$via] = $g->need;
    }
}
check('B assertApprovable refuses UAT money on every path with need=uat (tick + note given)', array_unique(array_values($refusals)) === ['uat'], json_encode($refusals));
$msg = '';
try {
    BookingService::approveReviewed((int) $b2['id'], $sup, ['via' => 'queue', 'bankChecked' => true, 'note' => 'owner said ok']);
} catch (Throwable $e) { $msg = $e->getMessage(); }
check('B approveReviewed on UAT money: refused with "test money - reject it", booking + payment untouched',
    str_contains($msg, 'UAT') && str_contains($msg, 'Reject') && $bStatus($b2) === 'pending' && (string) $pay($b2)['status'] === 'pending', $msg);
setKeep('pay_two_step_on', '1', 'bool');
try { PaymentRisk::assertApprovable((int) $b2['id'], $sup, ['via' => 'queue', 'bankChecked' => true, 'note' => 'second person here']); $two = 'approved!'; }
catch (PaymentRiskGate $g) { $two = $g->need; }
check('B with two-step ON there is no "first approval" for UAT money either', $two === 'uat', $two);
check('B no payment_reviews row was written for the refused UAT approvals', (int) Database::scalar("SELECT COUNT(*) FROM payment_reviews WHERE booking_id = :b AND step IN ('approve','approve1')", ['b' => (int) $b2['id']], 0) === 0);

/* ---------------- C. utrElsewhere ---------------- */
echo "\n-- C a reference already used elsewhere\n";
$U3 = $u12();
$setPay($b3, ['method' => 'upi', 'mode' => 'utr', 'utr_number' => $U3, 'status' => 'pending']);
$e1 = PaymentRisk::utrElsewhere($U3, (int) $b4['id']);
$e2 = PaymentRisk::utrElsewhere('UTR ' . $U3, (int) $b4['id']);
$e3 = PaymentRisk::utrElsewhere(substr($U3, 0, 4) . ' ' . substr($U3, 4, 4) . ' ' . substr($U3, 8), (int) $b4['id']);
check('C the same UTR on another booking = booking + its PNR', $e1 === ['kind' => 'booking', 'pnr' => $b3['pnr']], json_encode($e1));
check('C "UTR 4…" spelling is still found', $e2 === ['kind' => 'booking', 'pnr' => $b3['pnr']], json_encode($e2));
check('C a spaced spelling is still found', $e3 === ['kind' => 'booking', 'pnr' => $b3['pnr']], json_encode($e3));
check('C the booking\'s own UTR is not "elsewhere"', PaymentRisk::utrElsewhere($U3, (int) $b3['id'])['kind'] === '');
check('C an unknown UTR is nowhere', PaymentRisk::utrElsewhere($u12(), (int) $b4['id'])['kind'] === '');
$now = date('Y-m-d H:i:s');
$c1 = (int) Database::insert('bank_credits', ['source' => 'bankapi', 'currency' => 'INR', 'amount' => (float) $b3['total_amount'], 'txn_id' => $T('PAID1'),
    'pnr' => $b3['pnr'], 'dkim_ok' => 0, 'received_at' => $now, 'booking_id' => (int) $b3['id'], 'state' => 'matched', 'acted_at' => $now, 'note' => 'p1 risk test']);
$c2 = (int) Database::insert('bank_credits', ['source' => 'bankapi', 'currency' => 'INR', 'amount' => 999.00, 'txn_id' => $T('SEEN2'),
    'dkim_ok' => 0, 'received_at' => $now, 'state' => 'unmatched', 'note' => 'p1 risk test']);
$ec = PaymentRisk::utrElsewhere($T('PAID1'), (int) $b4['id']);
check('C a reference a bank credit already PAID another booking with = credit (hard stop)', $ec === ['kind' => 'credit', 'pnr' => $b3['pnr']], json_encode($ec));

/* ---------------- D. bank feed badge (read-only) ---------------- */
echo "\n-- D bank feed (P5-2)\n";
$snap = static fn(): string => json_encode(Database::fetchAll("SELECT * FROM bank_credits WHERE txn_id LIKE 'P1R%' ORDER BY id"));
$before = $snap();
$auditBefore = (int) Database::scalar('SELECT COALESCE(MAX(id),0) FROM audit_logs', [], 0);
$fd = PaymentRisk::bankFeedMany([
    ['id' => (int) $b4['id'], 'utr_number' => $T('PAID1'), 'created_at' => $b4['created_at']],
    ['id' => (int) $b3['id'], 'utr_number' => 'Txn: ' . $T('PAID1'), 'created_at' => $b3['created_at']],
    ['id' => (int) $b5['id'], 'utr_number' => 'RRN ' . $T('SEEN2'), 'created_at' => $b5['created_at']],
    ['id' => (int) $b6['id'], 'utr_number' => $T('NEVER9'), 'created_at' => $b6['created_at']],
    ['id' => (int) $b1['id'], 'utr_number' => 'ICICI-' . $T('B1'), 'created_at' => $b1['created_at']],
]);
check('D a credit that already PAID another booking: paid_other + that PNR', ($fd[(int) $b4['id']]['kind'] ?? '') === 'paid_other' && ($fd[(int) $b4['id']]['pnr'] ?? '') === $b3['pnr'], json_encode($fd[(int) $b4['id']] ?? null));
check('D the same credit on its own booking ("Txn: …" spelling): seen, this booking', ($fd[(int) $b3['id']]['kind'] ?? '') === 'seen' && !empty($fd[(int) $b3['id']]['self']), json_encode($fd[(int) $b3['id']] ?? null));
check('D a credit the feed holds unmatched ("RRN …" spelling): seen with its state', ($fd[(int) $b5['id']]['kind'] ?? '') === 'seen' && ($fd[(int) $b5['id']]['state'] ?? '') === 'unmatched' && empty($fd[(int) $b5['id']]['self']), json_encode($fd[(int) $b5['id']] ?? null));
check('D a reference the feed never saw: unseen', ($fd[(int) $b6['id']]['kind'] ?? '') === 'unseen', json_encode($fd[(int) $b6['id']] ?? null));
check('D a system proof (ICICI-…) is not looked up', !isset($fd[(int) $b1['id']]));
check('D nothing in bank_credits or audit_logs changed', $snap() === $before && (int) Database::scalar('SELECT COALESCE(MAX(id),0) FROM audit_logs', [], 0) === $auditBefore);

/* ---------------- E. admin/booking-view.php ---------------- */
echo "\n-- E booking page: staff-typed references\n";
$ini = php_ini_loaded_file();
$page = static function (string $script, array $get, ?array $post = null, bool $ajax = false) use ($ini, &$SUPID): string {
    Database::run('DELETE FROM rate_limits WHERE identifier = :i', ['i' => P1R_IP]);
    $cmd = escapeshellarg(PHP_BINARY) . ($ini ? ' -c ' . escapeshellarg($ini) : '') . ' -d extension=php_sodium.dll -d extension=php_intl.dll ' . escapeshellarg(__FILE__) . ' --page '
        . escapeshellarg(base64_encode((string) json_encode(['script' => $script, 'admin' => $SUPID, 'get' => $get, 'post' => $post, 'ajax' => $ajax]))) . ' 2>&1';
    return (string) shell_exec($cmd);
};
$warn = static fn(string $h): bool => preg_match('/(Warning|Notice|Deprecated|Fatal error|Uncaught)[: ]/', $h) === 1;
$utrOf = static fn(array $b): string => (string) ($pay($b)['utr_number'] ?? '');

$u4before = $utrOf($b4);
$h = $page('admin/booking-view.php', ['pnr' => $b4['pnr']], ['action' => 'upload_proof', 'proof_utr' => 'icici - 77889900', 'proof_method' => 'bank']);
check('E upload: a staff-typed "icici - …" is refused with the clear message, nothing stored',
    str_contains($h, 'staff cannot type it') && $utrOf($b4) === $u4before && !$warn($h), $warn($h) ? substr($h, 0, 600) : '');
$h = $page('admin/booking-view.php', ['pnr' => $b4['pnr']], ['action' => 'upload_proof', 'proof_utr' => 'UTR ' . $U3, 'proof_method' => 'upi']);
check('E upload: a UTR already on another booking warns, names the PNR and asks for a reason (nothing stored)',
    str_contains($h, 'is already on booking ' . $b3['pnr']) && str_contains($h, 'name="dup_reason"') && $utrOf($b4) === $u4before && !$warn($h));
$h = $page('admin/booking-view.php', ['pnr' => $b4['pnr']], ['action' => 'upload_proof', 'proof_utr' => 'UTR ' . $U3, 'proof_method' => 'upi', 'dup_reason' => 'no']);
check('E upload: a too-short reason is not enough', str_contains($h, 'is already on booking') && $utrOf($b4) === $u4before);
$h = $page('admin/booking-view.php', ['pnr' => $b4['pnr']], ['action' => 'upload_proof', 'proof_utr' => 'UTR ' . $U3, 'proof_method' => 'upi',
    'dup_reason' => 'Customer paid both tickets in one transfer - checked SBI statement']);
$ov = Database::fetch("SELECT * FROM audit_logs WHERE action = 'payment.dup_utr_override' AND entity_id = :p ORDER BY id DESC LIMIT 1", ['p' => $b4['pnr']]);
$ovNew = $ov !== null ? (json_decode((string) $ov['new_value'], true) ?: []) : [];
check('E upload: with a reason it saves (proof recorded)', str_contains($h, 'Proof recorded') && $utrOf($b4) === 'UTR ' . $U3 && !$warn($h), substr(strip_tags($h), 0, 300));
check('E upload: the override is audited - who, before, after, reason, IP, device, when',
    $ov !== null && (int) $ov['actor_id'] === $SUPID && ($ovNew['also_on'] ?? '') === $b3['pnr'] && ($ovNew['utr'] ?? '') === 'UTR ' . $U3
    && str_contains((string) ($ovNew['reason'] ?? ''), 'one transfer') && ($ovNew['ip'] ?? '') === P1R_IP && ($ovNew['device'] ?? '') === P1R_UA
    && ($ovNew['at'] ?? '') !== '' && $ov['old_value'] !== null && (string) ($ov['reason'] ?? $ovNew['reason']) !== '', json_encode($ov));

$u5before = $utrOf($b5);
$h = $page('admin/booking-view.php', ['pnr' => $b5['pnr']], ['action' => 'edit_payment', 'pay_method' => 'bank', 'utr_number' => ' ICICI-123456789', 'pay_note' => '']);
check('E Quick Edit: a typed " ICICI-…" is refused, the payment row unchanged', str_contains($h, 'staff cannot type it') && $utrOf($b5) === $u5before && (string) $pay($b5)['method'] !== 'bank' && !$warn($h));
$h = $page('admin/booking-view.php', ['pnr' => $b5['pnr']], ['action' => 'edit_payment', 'pay_method' => 'upi', 'utr_number' => $T('PAID1'), 'pay_note' => '']);
check('E Quick Edit: a reference a bank credit already paid another ticket with is refused (no override)',
    str_contains($h, 'already used for another payment') && $utrOf($b5) === $u5before
    && Database::exists("SELECT 1 FROM audit_logs WHERE action = 'payment.dup_utr_refused' AND entity_id = :p", ['p' => $b5['pnr']]));
$h = $page('admin/booking-view.php', ['pnr' => $b5['pnr']], ['action' => 'edit_payment', 'pay_method' => 'upi', 'utr_number' => $U3, 'pay_note' => '']);
check('E Quick Edit: a UTR on another booking warns and shows the reason box', str_contains($h, 'is already on booking') && str_contains($h, 'id="qe-dup"') && $utrOf($b5) === $u5before);
$h = $page('admin/booking-view.php', ['pnr' => $b5['pnr']], ['action' => 'edit_payment', 'pay_method' => 'upi', 'utr_number' => $U3, 'pay_note' => '', 'dup_reason' => 'Group booking split across two PNRs']);
check('E Quick Edit: with a reason it saves and audits the override', $utrOf($b5) === $U3
    && Database::exists("SELECT 1 FROM audit_logs WHERE action = 'payment.dup_utr_override' AND entity_id = :p AND new_value LIKE '%Group booking%'", ['p' => $b5['pnr']]));
$h = $page('admin/booking-view.php', ['pnr' => $b5['pnr']], ['action' => 'edit_payment', 'pay_method' => 'upi', 'utr_number' => $U3, 'pay_note' => 'note only']);
check('E Quick Edit: re-posting the stored UTR (only the note changed) asks nothing', !str_contains($h, 'is already on booking'));
$u2 = $utrOf($b2);
foreach (['typed' => '771234567890', 'emptied' => ''] as $how => $v) {
    $h = $page('admin/booking-view.php', ['pnr' => $b2['pnr']], ['action' => 'edit_payment', 'pay_method' => 'upi', 'utr_number' => $v, 'pay_note' => '']);
    check("E Quick Edit: the bank's own ICICI proof cannot be $how over by hand", str_starts_with($u2, 'ICICI-') && $utrOf($b2) === $u2 && str_contains($h, 'cannot be changed by hand') && !$warn($h), $utrOf($b2));
}
$h = $page('admin/booking-view.php', ['pnr' => $b2['pnr']]);
check('E booking page: the UAT booking shows "UAT test - not real money", never "Bank-verified"', str_contains($h, 'UAT test - not real money') && !str_contains($h, '🏦 Bank-verified (ICICI)') && !$warn($h));
$h = $page('admin/booking-view.php', ['pnr' => $b2['pnr']], ['action' => 'review', 'decision' => 'approve', 'bank_checked' => '1', 'note' => 'looks fine to me']);
check('E booking page: approving the UAT booking is refused, it stays pending', str_contains($h, 'UAT TEST money') && $bStatus($b2) === 'pending');

/* ---------------- F. admin/payments.php ---------------- */
echo "\n-- F Verify Payments\n";
$h = $page('admin/payments.php', ['tab' => 'pending', 'q' => $b2['pnr']]);
$card2 = preg_match('#<article class="pq-card[^>]*data-pnr="' . preg_quote((string) $b2['pnr'], '#') . '".*?</article>#s', $h, $m2) === 1 ? $m2[0] : '';
check('F the UAT card says "UAT test - not real money" and has no Approve', $card2 !== '' && str_contains($card2, 'UAT test - not real money') && !str_contains($card2, 'data-act="approve"') && str_contains($card2, 'data-act="reject"') && !$warn($h), $card2 === '' ? substr(strip_tags($h), 0, 400) : '');
$j = json_decode(trim(preg_replace('/<!--HTTP:\d*-->/', '', $page('admin/payments.php', [], ['action' => 'approve', 'booking_id' => (string) $b2['id'], 'bank_checked' => '1', 'note' => 'checked'], true))), true) ?: [];
check('F the approve POST answers need=uat and nothing changes', ($j['ok'] ?? true) === false && ($j['need'] ?? '') === 'uat' && $bStatus($b2) === 'pending', json_encode($j));
$j = json_decode(trim(preg_replace('/<!--HTTP:\d*-->/', '', $page('admin/payments.php', [], ['action' => 'cod_settle', 'booking_id' => (string) $b2['id']], true))), true) ?: [];
check('F "Online received" (cod_settle) refuses UAT money', ($j['ok'] ?? true) === false && str_contains((string) ($j['message'] ?? ''), 'UAT') && (string) $pay($b2)['status'] === 'pending', json_encode($j));
$h = $page('admin/payments.php', ['tab' => 'pending', 'q' => $b1['pnr']]);
check('F Bank-verified (ICICI) shows for the production icici_paid proof', str_contains($h, '🏦 Bank-verified (ICICI)'));
$setPay($b1, ['match_hint' => null]);
$h = $page('admin/payments.php', ['tab' => 'pending', 'q' => $b1['pnr']]);
check('F ... and not for the same "ICICI-" reference without the bank\'s hint', !str_contains($h, '🏦 Bank-verified (ICICI)') && str_contains($h, (string) $b1['pnr']));
$setPay($b6, ['method' => 'upi', 'mode' => 'utr', 'utr_number' => $T('PAID1'), 'status' => 'pending']);
$h = $page('admin/payments.php', ['tab' => 'pending', 'q' => $b6['pnr']]);
check('F the feed badge on a typed UTR names the PNR that credit already paid', str_contains($h, 'data-feed="paid_other"') && str_contains($h, 'This credit already paid PNR ' . $b3['pnr']));
$setPay($b6, ['utr_number' => $u12()]);
$h = $page('admin/payments.php', ['tab' => 'pending', 'q' => $b6['pnr']]);
check('F a UTR the feed never saw: "Not seen in bank feed"', str_contains($h, 'data-feed="unseen"') && str_contains($h, 'Not seen in bank feed'));
check('F the pages changed no bank credit', $snap() === $before);

echo "\n  $pass passed, $fail failed\n";
exit($fail === 0 ? 0 : 1);
