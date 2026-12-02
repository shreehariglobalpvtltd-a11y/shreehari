<?php
/**
 * =====================================================================
 *  tests/dup1-api-utr-test.php — api/payment.php refuses a UTR already on another booking (dup1, 2 Dec 2026,
 *  pay1 item 10). The SmartBook card and smartpay's "Paid? Tell us" form post to api/payment.php; pay.php,
 *  WhatsApp and the pay-later page already refused a repeated UTR, this path did not.
 *
 *   A the same UTR on a second booking: 409, nothing stored (no UTR on its payment, expiry clock untouched),
 *     the other PNR never in the customer's message, one audit row 'payment.dup_utr_refused' via api_payment
 *   B any spelling (spaces / dashes) is the same UTR
 *   C the booking's OWN UTR again, and a fresh UTR, still go through (only ANOTHER booking's UTR is refused)
 *   D a UTR-less screenshot-free post is still the old 422, and a stranger (no k / phone) is still the old 403
 *
 *   php -c .claude/php-dev.ini tests/dup1-api-utr-test.php
 * =====================================================================
 */
declare(strict_types=1);
if (PHP_SAPI !== 'cli') { http_response_code(403); exit('CLI only.'); }

$ROOT = dirname(__DIR__);
const DUP1_PHONE = '9000017751';

/* ---------- child: api/payment.php as one browser POST ---------- */
if (($argv[1] ?? '') === '--api') {
    $in = json_decode((string) base64_decode((string) ($argv[2] ?? '')), true) ?: [];
    $_SERVER['HTTP_HOST'] = 'localhost';
    $_SERVER['REMOTE_ADDR'] = '198.51.100.' . random_int(10, 250);
    $_SERVER['REQUEST_METHOD'] = 'POST';
    $_SERVER['SCRIPT_NAME'] = $_SERVER['REQUEST_URI'] = '/api/payment.php';
    $_SERVER['CONTENT_TYPE'] = 'application/x-www-form-urlencoded';
    $_SERVER['HTTP_USER_AGENT'] = 'Mozilla/5.0 (Linux; Android 14) dup1-test';
    $_SERVER['HTTP_X_CSRF_TOKEN'] = 'dup1-csrf';
    $_POST = (array) ($in['post'] ?? []);
    $_SESSION = [(string) $in['csrfName'] => 'dup1-csrf'];
    echo "\n";
    require $ROOT . '/api/payment.php';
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
    foreach (Database::fetchAll('SELECT id, pnr FROM bookings WHERE contact_phone = :p', ['p' => DUP1_PHONE]) as $r) {
        foreach (glob(TICKET_PATH . '/ticket_' . $r['pnr'] . '*') ?: [] as $f) { @unlink($f); }
        foreach (['booking_collections', 'agent_ledger', 'payment_events', 'payment_reviews', 'notifications', 'pay_intents'] as $t) {
            try { Database::run("DELETE FROM $t WHERE booking_id = :b", ['b' => (int) $r['id']]); } catch (Throwable $e) {}
        }
        try { Database::run('DELETE FROM audit_logs WHERE entity_id = :p', ['p' => $r['pnr']]); } catch (Throwable $e) {}
        try { Database::delete('bookings', 'id = :i', ['i' => (int) $r['id']]); } catch (Throwable $e) {}
    }
    foreach ($keep as $k => $row) {
        if ($row === null) { Database::delete('settings', 'skey = :k', ['k' => $k]); }
        else { Database::run('UPDATE settings SET svalue = :v WHERE skey = :k', ['v' => $row['svalue'], 'k' => $k]); }
    }
    $keep = [];
    Settings::flush();
}
cleanup();                                   // a killed earlier run's rows
register_shutdown_function('cleanup');

$ini = php_ini_loaded_file();
$php = escapeshellarg(PHP_BINARY) . ($ini ? ' -c ' . escapeshellarg($ini) : '') . ' ' . escapeshellarg(__FILE__);
$api = static function (array $post) use ($php): array {
    $out = (string) shell_exec($php . ' --api ' . base64_encode((string) json_encode(['post' => $post, 'csrfName' => CSRF_TOKEN_NAME])) . ' 2>&1');
    $p = strpos($out, '{"ok"');
    $j = $p !== false ? json_decode(substr($out, $p), true) : null;
    return is_array($j) ? $j : ['_raw' => mb_substr($out, 0, 500)];
};

echo "\n=== dup1: api/payment.php refuses a UTR already on another booking ===\n\n";
foreach (['whatsapp_notify_customer' => '0', 'whatsapp_notify_admin' => '0', 'email_enabled' => '0'] as $k => $v) { setKeep($k, $v, 'bool'); }

$dates = [];
for ($i = 320; $i >= 261 && count($dates) < 10; $i--) {
    $d = date('Y-m-d', strtotime(todayISO() . " +$i days"));
    if ((int) Database::scalar('SELECT COUNT(*) FROM booking_legs WHERE travel_date = :d', ['d' => $d], 0) === 0) { $dates[] = $d; }
}
$route = Database::fetch("SELECT * FROM routes WHERE coach_type='sleeper' AND is_active=1 ORDER BY id LIMIT 1");
if ($route === null || count($dates) < 3) { echo "  SKIP  no sleeper route / free dates in the test database\n"; exit(0); }
$mk = static function () use ($route, &$dates): array {
    $TD = (string) array_shift($dates);
    Seats::schedule((int) $route['id'], $TD);
    $res = BookingService::create(['routeId' => (int) $route['id'], 'travelDate' => $TD, 'seats' => ['L22'],
        'passengers' => [['name' => 'ZZTEST dup1', 'age' => 30, 'gender' => 'Male']],
        'contact' => ['phone' => DUP1_PHONE], 'bookingMode' => 'sharing', 'paymentMethod' => 'upi', 'isCod' => false, 'boarding' => '']);
    return Database::fetch('SELECT * FROM bookings WHERE pnr = :p', ['p' => $res['pnr']]);
};
$pay = static fn(array $b): array => Database::fetch('SELECT * FROM payments WHERE booking_id = :b ORDER BY id DESC LIMIT 1', ['b' => (int) $b['id']]) ?? [];
$exp = static fn(array $b): string => (string) Database::scalar('SELECT COALESCE(expires_at, \'\') FROM bookings WHERE id = :i', ['i' => (int) $b['id']], '');
$audits = static fn(array $b): int => (int) Database::scalar(
    "SELECT COUNT(*) FROM audit_logs WHERE entity_id = :p AND action = 'payment.dup_utr_refused' AND new_value LIKE '%api_payment%'", ['p' => (string) $b['pnr']], 0);
$k = static fn(array $b): string => Ticket::downloadToken((string) $b['pnr']);

$a = $mk();
$b = $mk();
$utr = '7' . (string) random_int(10000000000, 99999999999);           // 12 digits, a UPI UTR
BookingService::submitPaymentProof((string) $a['pnr'], ['utr' => $utr, 'method' => 'upi']);
check('setup: booking A carries the UTR', (string) ($pay($a)['utr_number'] ?? '') === $utr, json_encode($pay($a)));

/* ---------------- A ---------------- */
$before = $exp($b);
$j = $api(['pnr' => (string) $b['pnr'], 'k' => $k($b), 'utr' => $utr, 'method' => 'upi']);
check('A the same UTR on booking B: refused with 409', ($j['ok'] ?? true) === false && (int) ($j['code'] ?? 0) === 409, json_encode($j));
check('A ... the message says it was used, and never names booking A', str_contains((string) ($j['error'] ?? ''), 'पहिले नै')
    && !str_contains((string) ($j['error'] ?? ''), (string) $a['pnr']), (string) ($j['error'] ?? ''));
check('A ... nothing stored on B (no UTR on its payment, expiry clock untouched, still pending)',
    trim((string) ($pay($b)['utr_number'] ?? '')) === '' && $exp($b) === $before
    && (string) Database::scalar('SELECT status FROM bookings WHERE id = :i', ['i' => (int) $b['id']], '') === 'pending',
    json_encode($pay($b)) . ' exp ' . $before . ' -> ' . $exp($b));
check('A ... one audit row payment.dup_utr_refused via api_payment for B', $audits($b) === 1, (string) $audits($b));

/* ---------------- B ---------------- */
$spaced = substr($utr, 0, 4) . ' ' . substr($utr, 4, 4) . '-' . substr($utr, 8);
$j = $api(['pnr' => (string) $b['pnr'], 'k' => $k($b), 'utr' => $spaced, 'method' => 'upi']);
check('B the same UTR typed with a space and a dash: refused too', ($j['ok'] ?? true) === false && (int) ($j['code'] ?? 0) === 409, json_encode($j));
check('B ... still nothing on B', trim((string) ($pay($b)['utr_number'] ?? '')) === '', json_encode($pay($b)));

/* ---------------- C ---------------- */
$j = $api(['pnr' => (string) $a['pnr'], 'k' => $k($a), 'utr' => $utr, 'method' => 'upi']);
check('C booking A sending its OWN UTR again is not a duplicate', ($j['ok'] ?? false) === true, json_encode($j));
$fresh = '6' . (string) random_int(10000000000, 99999999999);
$j = $api(['pnr' => (string) $b['pnr'], 'k' => $k($b), 'utr' => $fresh, 'method' => 'upi']);
check('C a fresh UTR on B goes through and is stored', ($j['ok'] ?? false) === true && (string) ($pay($b)['utr_number'] ?? '') === $fresh, json_encode($j) . ' ' . json_encode($pay($b)));

/* ---------------- D ---------------- */
$c = $mk();
$j = $api(['pnr' => (string) $c['pnr'], 'k' => $k($c), 'utr' => '', 'method' => 'upi']);
check('D no UTR and no screenshot: still the old 422', ($j['ok'] ?? true) === false && (int) ($j['code'] ?? 0) === 422, json_encode($j));
$j = $api(['pnr' => (string) $c['pnr'], 'utr' => $utr, 'method' => 'upi']);
check('D a stranger (no k, no phone) with a used UTR: still the old 403 first, no audit row', ($j['ok'] ?? true) === false
    && (int) ($j['code'] ?? 0) === 403 && $audits($c) === 0, json_encode($j));

echo "\n  dup1: $pass passed, $fail failed\n";
exit($fail === 0 ? 0 : 1);
