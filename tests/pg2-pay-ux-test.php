<?php
/**
 * =====================================================================
 *  tests/pg2-pay-ux-test.php — ICICI pay hardening + the "better than Zepto" pay sheet (pg2, 30 Nov 2026)
 *
 *   A the bank's codes: R1000 waits (never a failure), RE / P0030 under 000 = pending, REJ = failed,
 *     "not found" = pending; a Settlement Advice / a refund advice is never a payment result
 *   B a payload is only a HINT: a re-split signed message (cancel -> "success", another booking)
 *     records nothing; the bank's Status Check alone records money; nested values hash as sent
 *   C held: paid at the bank, the booking cannot take it -> one office alert, the attempt closed once,
 *     never shown as "did not go through"; the cron sweep finds money nobody was watching
 *   D never lose the seat while paying: an open attempt keeps the hold (bounded), expireStale skips it
 *   E api/paylive.php: one bank question per poll, held / failed shown, prefetch changes nothing,
 *     the tap keeps the hold + counts the funnel, a QR never outlives the hold, UAT never for a customer
 *   F smartpay: "money received" only when the server knows it, the Instant UPI hero (zero wait,
 *     last app, did-not-open, trust line), रू on a Nepal sale, Nepal QR save / share / remarks copy
 *   G the sheet: real modal, screen-reader status, one set of listeners, offline chip, chime rules
 *   H the way in and out: initiate_payment owner + switch + caps, return without the key, cron sweep,
 *     the Pay Lab funnel (read-only)
 *   I the final review: a keyed link never gains the booking browser's rights (cancel / My Bookings),
 *     no bank page in the last 2 min of a hold and none outlives it, the BANK's amount decides
 *     auto-confirm, the sweep asks every attempt (oldest first, a last question before closing),
 *     no second charge (paylive refuses, a second ICICI payment is held), an idle-fetched QR is no
 *     attempt until the tap, the funnel without IP / browser, the sheet's client races closed
 *
 *   php -c .claude/php-dev.ini -d extension=sodium tests/pg2-pay-ux-test.php
 * =====================================================================
 */
declare(strict_types=1);
if (PHP_SAPI !== 'cli') { http_response_code(403); exit('CLI only.'); }

$ROOT = dirname(__DIR__);
$CFG  = $ROOT . '/payment/icici_config.php';
const PG2_PHONE = '9000017732';

/* ---------- child: one case with the ICICI bridge loaded ---------- */
if (($argv[1] ?? '') === '--child') {
    putenv('SHG_ICICI_TEST_ENV=' . $argv[2]);
    $in = json_decode((string) base64_decode((string) ($argv[4] ?? '')), true) ?: [];
    foreach ((array) ($in['env'] ?? []) as $k => $v) { putenv($k . '=' . $v); }
    $_SERVER['SCRIPT_FILENAME'] = __FILE__;
    require $ROOT . '/payment/icici_booking.php';
    if (DB_NAME !== 'shari_test') { exit(2); }
    $case = (string) $argv[3];
    $o = [];
    if ($case === 'apply') {
        $data = $in['data'];
        $data['secureHash'] = icici_generate_secure_hash($data);
        $r = icici_apply_result($data, (string) ($in['source'] ?? 'WEBHOOK'));
        $o = ['state' => $r['state'], 'message' => $r['message'], 'pnr' => (string) ($r['booking']['pnr'] ?? '')];
    } elseif ($case === 'resplit') {
        /* the customer holds one bank-signed message; the same joined text re-split over other keys */
        $orig = $in['orig'];
        $hash = icici_generate_secure_hash($orig);
        $forged = $in['forged'] + ['secureHash' => $hash];
        $o['hashPasses'] = icici_verify_response_hash($forged);
        $o['trusted'] = icici_payload_trusted($forged);
        $r = icici_apply_result($forged, 'RETURN');
        $o += ['state' => $r['state'], 'message' => $r['message'], 'pnr' => (string) ($r['booking']['pnr'] ?? '')];
    } elseif ($case === 'status') {
        $o = icici_status_check((string) $in['ref']);
        unset($o['data']);
    } elseif ($case === 'applystatus') {
        for ($i = 0; $i < (int) ($in['times'] ?? 1); $i++) {
            $r = icici_apply_status((string) $in['ref'], icici_status_check((string) $in['ref']), 'STATUS');
            $o[] = $r['state'];
        }
    } elseif ($case === 'nested') {
        /* the kit's rule as its own JS writes it: JSON.stringify of a nested value */
        $raw = '{"merchantId":"' . ICICI_MERCHANT_ID . '","merchantTxnNo":"SHLNEST01","responseCode":"P0030","udfFields":{},"x":{"n":5},"secureHash":"H"}';
        $text = ICICI_MERCHANT_ID . 'SHLNEST01P0030{}' . '{"n":5}';   /* sorted: merchantId merchantTxnNo responseCode udfFields x */
        $raw = str_replace('"H"', '"' . hash_hmac('sha256', $text, ICICI_SECRET_KEY) . '"', $raw);
        $d = icici_decode_json($raw);
        $o['withRaw'] = icici_verify_response_hash($d, $raw);
        $o['tampered'] = icici_verify_response_hash($d, str_replace('"n":5', '"n":6', $raw));
    } elseif ($case === 'sweep') {
        $o = icici_sweep_intents((int) ($in['limit'] ?? 10));
    } elseif ($case === 'codes') {
        $o = ['R1000' => icici_code_hint('R1000'), 'R1001' => in_array('R1001', ICICI_PENDING_CODES, true), '039' => icici_code_hint('039'),
              '0000' => icici_code_hint('0000'), 'P0060' => icici_code_hint('P0060')];
    }
    echo "\n" . json_encode($o);
    exit(0);
}
/* ---------- child: api/paylive.php as one browser POST ---------- */
if (($argv[1] ?? '') === '--api') {
    putenv('SHG_ICICI_TEST_ENV=' . $argv[2]);
    $in = json_decode((string) base64_decode((string) ($argv[3] ?? '')), true) ?: [];
    foreach ((array) ($in['env'] ?? []) as $k => $v) { putenv($k . '=' . $v); }
    $_SERVER['HTTP_HOST'] = 'localhost';
    $_SERVER['REMOTE_ADDR'] = '198.51.100.' . random_int(10, 250);
    $_SERVER['REQUEST_METHOD'] = 'POST';
    $script = (string) ($in['script'] ?? 'api/paylive.php');
    $_SERVER['SCRIPT_NAME'] = $_SERVER['REQUEST_URI'] = '/' . $script;
    $_SERVER['CONTENT_TYPE'] = 'application/x-www-form-urlencoded';
    $_SERVER['HTTP_USER_AGENT'] = 'Mozilla/5.0 (Linux; Android 14) pg2-test';
    $_SERVER['HTTP_X_CSRF_TOKEN'] = 'pg2-csrf';
    $_POST = (array) ($in['post'] ?? []);
    $_SESSION = [(string) $in['csrfName'] => 'pg2-csrf'] + (array) ($in['session'] ?? []);   /* no session in the CLI: this is the browser's own */
    echo "\n";
    require $ROOT . '/' . $script;
    exit(0);
}
/* ---------- child: payment/initiate_payment.php as one browser GET (pg2 review) ---------- */
if (($argv[1] ?? '') === '--init') {
    putenv('SHG_ICICI_TEST_ENV=' . $argv[2]);
    $in = json_decode((string) base64_decode((string) ($argv[3] ?? '')), true) ?: [];
    foreach ((array) ($in['env'] ?? []) as $k => $v) { putenv($k . '=' . $v); }
    $_SERVER['HTTP_HOST'] = 'localhost';
    $_SERVER['REMOTE_ADDR'] = '192.0.2.' . random_int(10, 250);
    $_SERVER['REQUEST_METHOD'] = 'GET';
    $_SERVER['SCRIPT_NAME'] = $_SERVER['REQUEST_URI'] = '/payment/initiate_payment.php';
    $_SERVER['HTTP_USER_AGENT'] = 'Mozilla/5.0 (Linux; Android 14) pg2-test';
    $_GET = $_REQUEST = (array) ($in['get'] ?? []);
    $_SESSION = (array) ($in['session'] ?? []);
    ob_start();
    register_shutdown_function(static function (): void {
        $html = (string) ob_get_clean();
        echo "\n" . json_encode(['code' => http_response_code(), 'session' => $_SESSION ?? [], 'text' => mb_substr(trim((string) preg_replace('/\s+/', ' ', strip_tags((string) preg_replace('~<style\b.*?</style>~is', '', $html)))), 0, 300)]);
    });
    require $ROOT . '/payment/initiate_payment.php';
    exit(0);
}
/* ---------- child: a page ---------- */
if (($argv[1] ?? '') === '--page') {
    $cfg = json_decode((string) base64_decode((string) ($argv[2] ?? '')), true) ?: [];
    putenv('SHG_ICICI_TEST_ENV=' . (string) ($cfg['env'] ?? 'production'));
    $_SERVER['HTTP_HOST'] = 'localhost';
    $_SERVER['REMOTE_ADDR'] = '203.0.113.' . random_int(10, 250);
    $_SERVER['REQUEST_METHOD'] = 'GET';
    $_SERVER['SCRIPT_NAME'] = $_SERVER['REQUEST_URI'] = '/' . $cfg['page'];
    $_GET = (array) ($cfg['get'] ?? []);
    $_SESSION = (array) ($cfg['session'] ?? []);
    if (!empty($cfg['admin'])) {
        define('SHG_APP', true);
        require_once $ROOT . '/includes/bootstrap.php';
        $a = Database::fetch('SELECT * FROM admins WHERE id = :i', ['i' => (int) $cfg['admin']]);
        if ($a === null) { exit(2); }
        $_SESSION[ADMIN_SESSION_KEY] = ['id' => (int) $a['id'], 'username' => (string) $a['username'], 'full_name' => (string) ($a['full_name'] ?? ''),
            'role' => (string) $a['role'], 'permissions' => jsonColumn($a['permissions'] ?? null), 'last_seen' => time()];
    }
    ob_start();
    try { require $ROOT . '/' . $cfg['page']; } catch (Throwable $e) { echo 'EXC:' . $e->getMessage(); }
    $html = (string) ob_get_clean();
    echo "\n" . base64_encode($html);
    exit(0);
}

define('SHG_APP', true);
require_once $ROOT . '/includes/bootstrap.php';
if (!defined('DB_NAME') || DB_NAME !== 'shari_test') { echo "  SKIP  not shari_test\n"; exit(0); }
require_once INCLUDE_PATH . '/fare.php';
require_once INCLUDE_PATH . '/seats.php';
require_once INCLUDE_PATH . '/qr.php';
require_once INCLUDE_PATH . '/pdf.php';
require_once INCLUDE_PATH . '/ticket.php';
require_once INCLUDE_PATH . '/booking.php';
require_once INCLUDE_PATH . '/payintents.php';
require_once INCLUDE_PATH . '/holdrelease.php';
require_once INCLUDE_PATH . '/payadapter.php';

$pass = 0; $fail = 0;
function check(string $l, bool $ok, string $extra = ''): void {
    global $pass, $fail;
    if ($ok) { $pass++; echo "  PASS  $l\n"; } else { $fail++; echo "  FAIL  $l" . ($extra !== '' ? " — $extra" : '') . "\n"; }
}

if (is_file($CFG) && !str_contains((string) file_get_contents($CFG), 'LOCAL TEST CONFIG')) {
    echo "  SKIP  a real payment/icici_config.php is here - this test never touches it\n";
    exit(0);
}
$wroteCfg = false;
$CALLS = sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'pg2-bank-calls-' . getmypid() . '.txt';
if (!is_file($CFG)) {
    $wroteCfg = true;
    file_put_contents($CFG, <<<'PHP'
<?php
/* LOCAL TEST CONFIG written by tests/pg2-pay-ux-test.php — deleted again by the test. Never deployed. */
define('ICICI_ENVIRONMENT', getenv('SHG_ICICI_TEST_ENV') === 'production' ? 'production' : 'uat');
define('ICICI_MERCHANT_ID', 'TESTMERCHANT1');
define('ICICI_AGGREGATOR_ID', 'TESTAGG1');
define('ICICI_SECRET_KEY', 'local-test-key-not-a-secret');
define('ICICI_APP_ID', 'test');
define('ICICI_URL_INITIATE_SALE', 'https://pg.test.invalid/initiateSale');
define('ICICI_URL_COMMAND', 'https://pg.test.invalid/command');
define('ICICI_URL_GENERATE_QR', 'https://pg.test.invalid/generateQR');
define('SITE_BASE_URL', 'http://localhost');
define('PAYMENT_RETURN_URL', SITE_BASE_URL . '/payment/payment_return.php');
define('PAYMENT_WEBHOOK_URL', SITE_BASE_URL . '/payment/payment_webhook.php');
function icici_generate_secure_hash(array $d): string {
    unset($d['secureHash']); $k = array_keys($d); sort($k, SORT_STRING); $t = '';
    foreach ($k as $x) { $v = $d[$x]; $t .= is_array($v) ? json_encode($v, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE) : (is_bool($v) ? ($v ? 'true' : 'false') : (string) $v); }
    return hash_hmac('sha256', $t, ICICI_SECRET_KEY);
}
/* the bank, answered locally. SHG_PG2_ST = SUC | RE | P0030IN | PENDING | REJ | NOTFOUND | NONE; SHG_PG2_AM = the amount it reports */
function icici_test_transport(string $url, string $body, string $type): ?string {
    $f = getenv('SHG_PG2_CALLS'); if ($f) { @file_put_contents($f, 'x', FILE_APPEND); }
    $mode = (string) (getenv('SHG_PG2_ST') ?: 'SUC');
    if ($mode === 'NONE') { return null; }
    if (str_contains($url, 'generateQR')) {
        parse_str($body, $q);
        return (string) json_encode(['respHeader' => ['returnCode' => 200], 'respBody' => ['merchantRefNo' => (string) ($q['merchantRefNo'] ?? ''),
            'upiQR' => 'upi://pay?pa=test@icici&pn=SHG&mc=4131&tr=PG2&am=' . (string) ($q['amount'] ?? '') . '&cu=INR', 'expiry' => '1440']]);
    }
    $req  = json_decode($body, true) ?: [];
    $orig = (string) ($req['originalTxnNo'] ?? '');
    $base = ['merchantId' => ICICI_MERCHANT_ID, 'merchantTxnNo' => $orig];
    $r = match ($mode) {
        'RE'       => $base + ['responseCode' => '000', 'txnStatus' => 'RE', 'txnResponseCode' => 'P0030', 'txnRespDescription' => 'in process'],
        'P0030IN'  => $base + ['responseCode' => '000', 'txnResponseCode' => 'P0030', 'txnRespDescription' => 'Awaiting user action'],
        'PENDING'  => $base + ['responseCode' => 'P0030', 'respDescription' => 'Awaiting user action', 'oth_charge' => false],
        'REJ'      => $base + ['responseCode' => '000', 'txnStatus' => 'REJ', 'txnResponseCode' => '039', 'txnRespDescription' => 'Rejected'],
        'NOTFOUND' => $base + ['responseCode' => 'P0039', 'respDescription' => 'REQUEST_NOT_FOUND'],
        default    => $base + ['responseCode' => '000', 'txnResponseCode' => '0000', 'txnStatus' => 'SUC', 'txnID' => 'T' . substr(md5($orig), 0, 10),
                               'amount' => (string) (getenv('SHG_PG2_AM') ?: ''), 'paymentMode' => 'UPI'],
    };
    if (($r['amount'] ?? null) === '') { unset($r['amount']); }
    $k = array_keys($r); sort($k, SORT_STRING); $t = '';
    foreach ($k as $x) { $t .= is_bool($r[$x]) ? ($r[$x] ? 'true' : '') : (string) $r[$x]; }      /* the bank signs a false as '' */
    $r['secureHash'] = hash_hmac('sha256', $t, ICICI_SECRET_KEY);
    return (string) json_encode($r);
}
function icici_log(string $c, array $d): void { }
/* the bank's Initiate Sale (payment/initiate_payment.php), answered locally */
function icici_api_post(string $url, array $data): ?array {
    $f = getenv('SHG_PG2_CALLS'); if ($f) { @file_put_contents($f, 'x', FILE_APPEND); }
    return ['responseCode' => 'R1000', 'redirectURI' => 'https://pgpayuat.icici.bank.in/pg/showPayPage', 'tranCtx' => 'ctx' . substr((string) ($data['merchantTxnNo'] ?? ''), -4)];
}
PHP);
}

$keep = [];
function setKeep(string $k, string $v, string $t = 'string'): void {
    global $keep;
    if (!array_key_exists($k, $keep)) { $keep[$k] = Database::fetch('SELECT svalue FROM settings WHERE skey = :k', ['k' => $k]); }
    Settings::set($k, $v, $t, 'payments', false);
    Settings::flush();
}
$tmpQr = ['row' => 0, 'file' => ''];
function cleanup(): void {
    global $keep, $wroteCfg, $CFG, $CALLS, $tmpQr;
    foreach (Database::fetchAll('SELECT id, pnr FROM bookings WHERE contact_phone = :p', ['p' => PG2_PHONE]) as $r) {
        foreach (glob(TICKET_PATH . '/ticket_' . $r['pnr'] . '*') ?: [] as $f) { @unlink($f); }
        foreach (['booking_collections', 'agent_ledger', 'payment_events', 'payment_reviews', 'notifications', 'pay_intents'] as $t) {
            try { Database::run("DELETE FROM $t WHERE booking_id = :b", ['b' => (int) $r['id']]); } catch (Throwable $e) {}
        }
        try { Database::run('DELETE FROM audit_logs WHERE entity_id = :p', ['p' => $r['pnr']]); } catch (Throwable $e) {}
        try { Database::delete('bookings', 'id = :i', ['i' => (int) $r['id']]); } catch (Throwable $e) {}
    }
    try { Database::run("DELETE FROM pay_intents WHERE ref LIKE 'PG2T%'"); } catch (Throwable $e) {}
    if ($tmpQr['row'] > 0) { try { Database::delete('pay_qr_codes', 'id = :i', ['i' => $tmpQr['row']]); } catch (Throwable $e) {} }
    if ($tmpQr['file'] !== '' && is_file($tmpQr['file'])) { @unlink($tmpQr['file']); }
    foreach ($keep as $k => $row) {
        if ($row === null) { Database::delete('settings', 'skey = :k', ['k' => $k]); }
        else { Database::run('UPDATE settings SET svalue = :v WHERE skey = :k', ['v' => $row['svalue'], 'k' => $k]); }
    }
    $keep = [];
    Settings::flush();
    @unlink($CALLS);
    @unlink(sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'shg-icici-rest');
    if ($wroteCfg && is_file($CFG)) { @unlink($CFG); }
}
register_shutdown_function('cleanup');

$ini = php_ini_loaded_file();
$php = escapeshellarg(PHP_BINARY) . ($ini ? ' -c ' . escapeshellarg($ini) : '') . ' -d extension=sodium ' . escapeshellarg(__FILE__);
$lastJson = static function (string $out): array {
    $lines = preg_split('/\R/', trim($out)) ?: [];
    for ($i = count($lines) - 1; $i >= 0; $i--) {
        $l = trim($lines[$i]);
        if ($l !== '' && ($l[0] === '{' || $l[0] === '[')) { $j = json_decode($l, true); if (is_array($j)) { return $j; } }
    }
    return ['_raw' => mb_substr($out, 0, 500)];
};
$child = static function (string $env, string $case, array $in = []) use ($php, $lastJson): array {
    return $lastJson((string) shell_exec($php . ' --child ' . $env . ' ' . $case . ' ' . base64_encode((string) json_encode($in)) . ' 2>&1'));
};
$api = static function (string $env, array $post, array $envVars = [], array $session = [], string $script = 'api/paylive.php') use ($php, $lastJson): array {
    $out = (string) shell_exec($php . ' --api ' . $env . ' ' . base64_encode((string) json_encode(['post' => $post, 'env' => $envVars, 'csrfName' => CSRF_TOKEN_NAME, 'session' => $session, 'script' => $script])) . ' 2>&1');
    $p = strpos($out, '{"ok"');
    $j = $p !== false ? json_decode(substr($out, $p), true) : null;
    return is_array($j) ? $j : ['_raw' => mb_substr($out, 0, 500)];
};
$initPay = static function (string $env, array $get, array $session = [], array $envVars = []) use ($php, $lastJson): array {
    return $lastJson((string) shell_exec($php . ' --init ' . $env . ' ' . base64_encode((string) json_encode(['get' => $get, 'session' => $session, 'env' => $envVars])) . ' 2>&1'));
};
$page = static function (string $pageFile, array $get, array $more = []) use ($php): string {
    $out = trim((string) shell_exec($php . ' --page ' . base64_encode((string) json_encode(['page' => $pageFile, 'get' => $get] + $more)) . ' 2>&1'));
    $last = substr($out, (int) strrpos($out, "\n") + (str_contains($out, "\n") ? 1 : 0));
    $html = base64_decode($last, true);
    return is_string($html) ? $html : $out;
};
$calls = static function () use ($CALLS): int { clearstatcache(); return is_file($CALLS) ? (int) filesize($CALLS) : 0; };

echo "\n=== pg2: ICICI pay hardening + the pay sheet ===\n\n";
foreach (['whatsapp_notify_customer' => '0', 'whatsapp_notify_admin' => '0', 'email_enabled' => '0'] as $k => $v) { setKeep($k, $v, 'bool'); }
setKeep('pay_provider_autoconfirm_on', '1', 'bool');
setKeep('icici_strict_fields_on', '1', 'bool');
setKeep('payment_gateway', '', 'string');
@unlink(sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'shg-icici-rest');

$dates = [];
for ($i = 200; $i >= 141 && count($dates) < 40; $i--) {
    $d = date('Y-m-d', strtotime(todayISO() . " +$i days"));
    if ((int) Database::scalar('SELECT COUNT(*) FROM booking_legs WHERE travel_date = :d', ['d' => $d], 0) === 0) { $dates[] = $d; }
}
$route = Database::fetch("SELECT * FROM routes WHERE coach_type='sleeper' AND is_active=1 ORDER BY id LIMIT 1");
$mk = static function () use ($route, &$dates): array {
    $TD = (string) array_shift($dates);
    Seats::schedule((int) $route['id'], $TD);
    $res = BookingService::create(['routeId' => (int) $route['id'], 'travelDate' => $TD, 'seats' => ['L22'],
        'passengers' => [['name' => 'ZZTEST pg2', 'age' => 30, 'gender' => 'Male']],
        'contact' => ['phone' => PG2_PHONE], 'bookingMode' => 'sharing', 'paymentMethod' => 'upi', 'isCod' => false, 'boarding' => '']);
    return Database::fetch('SELECT * FROM bookings WHERE pnr = :p', ['p' => $res['pnr']]);
};
$b36 = static fn(int $id): string => strtoupper(base_convert((string) $id, 10, 36));
$txn = static fn(array $b, string $k = 'T'): string => 'SH' . strtoupper(base_convert((string) $b['id'], 10, 36)) . $k
    . strtoupper(str_pad(base_convert((string) time(), 10, 36), 6, '0', STR_PAD_LEFT)) . strtoupper(str_pad(base_convert((string) random_int(0, 1295), 10, 36), 2, '0', STR_PAD_LEFT));
$amt = static fn(array $b): string => number_format((float) $b['total_amount'], 2, '.', '');
$intent = static fn(array $b, string $ref, string $kind = 'sale', string $env = 'production', int $ttl = 900, ?float $am = null): int
    => PayIntents::create((int) $b['id'], 'icici', $kind, $ref, $am ?? (float) $b['total_amount'], $env, $kind === 'upi_qr' ? 'upi://pay?pa=test@icici&am=' . $amt($b) : null, $ttl);
$status = static fn(array $b): string => (string) Database::scalar('SELECT status FROM bookings WHERE id = :i', ['i' => (int) $b['id']], '');
$proofs = static fn(array $b): int => (int) Database::scalar("SELECT COUNT(*) FROM payments WHERE booking_id = :b AND utr_number LIKE 'ICICI-%'", ['b' => (int) $b['id']], 0);
$events = static fn(array $b, string $kind): int => (int) Database::scalar('SELECT COUNT(*) FROM payment_events WHERE booking_id = :b AND kind = :k', ['b' => (int) $b['id'], 'k' => $kind], 0);
$alerts = static fn(array $b, string $like): int => (int) Database::scalar('SELECT COUNT(*) FROM notifications WHERE booking_id = :b AND title LIKE :t', ['b' => (int) $b['id'], 't' => $like . '%'], 0);
$iState = static fn(string $ref): array => Database::fetch('SELECT state, last_code FROM pay_intents WHERE ref = :r', ['r' => $ref]) ?? [];
$ret = static fn(array $b, string $ref, string $code, array $extra = []): array => ['responseCode' => $code, 'respDescription' => 'x', 'merchantId' => 'TESTMERCHANT1',
    'merchantTxnNo' => $ref, 'txnID' => '7700' . random_int(100000000, 999999999), 'paymentDateTime' => date('YmdHis'), 'paymentID' => '1234'] + $extra;

/* ---------------- A codes ---------------- */
echo "-- A the bank's codes\n";
$c = $child('production', 'codes');
check('A R1000 ("UPI initiated, payment out of band") is pending, never a failure; R1001 (a refund code) is not in the list',
    ($c['R1000'] ?? '') === 'pending' && ($c['R1001'] ?? true) === false && ($c['P0060'] ?? '') === 'pending' && ($c['039'] ?? '') === 'failed' && ($c['0000'] ?? '') === 'success', json_encode($c));
$b = $mk(); $t = $txn($b); $intent($b, $t);
$r = $child('production', 'apply', ['source' => 'RETURN', 'data' => $ret($b, $t, 'R1000'), 'env' => ['SHG_PG2_ST' => 'PENDING']]);
check('A a return with R1000 while the UPI collect waits -> pending (pg=wait), no icici_fail, the attempt stays open',
    ($r['state'] ?? '') === 'pending' && $events($b, 'icici_fail') === 0 && ($iState($t)['state'] ?? '') === 'open', json_encode($r));
foreach (['RE' => 'txnStatus RE (in process)', 'P0030IN' => 'P0030 under responseCode 000', 'NOTFOUND' => 'P0039 "not found" (a QR nobody scanned)'] as $m => $label) {
    $s = $child('production', 'status', ['ref' => $t, 'env' => ['SHG_PG2_ST' => $m]]);
    check("A Status Check: $label = pending", ($s['state'] ?? '') === 'pending' && ($s['verified'] ?? false) === true, json_encode($s));
}
$s = $child('production', 'status', ['ref' => $t, 'env' => ['SHG_PG2_ST' => 'REJ']]);
check('A Status Check: txnStatus REJ = failed', ($s['state'] ?? '') === 'failed', json_encode($s));
$r = $child('production', 'apply', ['source' => 'RETURN', 'data' => $ret($b, $t, '039'), 'env' => ['SHG_PG2_ST' => 'REJ']]);
check('A a decline the Status Check confirms -> failed once, the attempt closed', ($r['state'] ?? '') === 'failed' && ($iState($t)['state'] ?? '') === 'failed' && $events($b, 'icici_fail') === 1, json_encode($r));

$b = $mk(); $t = $txn($b); $intent($b, $t);
$settle = ['aggregatorID' => 'TESTAGG1', 'merchantId' => 'TESTMERCHANT1', 'merchantTxnNo' => $t, 'invoiceNos' => '1', 'settlementID' => 'A1-20261201-01',
    'settlementDate' => '20261201', 'paymentMode' => 'UPI', 'settledAmount' => $amt($b)];
$r = $child('production', 'apply', ['data' => $settle, 'env' => ['SHG_PG2_ST' => 'SUC']]);
check('A a Settlement Advice is logged only: no icici_fail, no proof, no bank call needed', ($r['state'] ?? '') === 'settlement' && $events($b, 'icici_fail') === 0 && $proofs($b) === 0, json_encode($r));
$nBefore = (int) Database::scalar('SELECT COUNT(*) FROM notifications WHERE booking_id = :b', ['b' => (int) $b['id']], 0);
$r = $child('production', 'apply', ['data' => $ret($b, $t, '0000', ['txnType' => 'REFUND', 'amount' => $amt($b)]), 'env' => ['SHG_PG2_ST' => 'SUC', 'SHG_PG2_AM' => $amt($b)]]);
check('A a refund advice (txnType REFUND, 0000) is not money received: ignored, no proof, no alert', ($r['state'] ?? '') === 'ignored' && $proofs($b) === 0
    && (int) Database::scalar('SELECT COUNT(*) FROM notifications WHERE booking_id = :b', ['b' => (int) $b['id']], 0) === $nBefore, json_encode($r));

/* ---------------- B hints ---------------- */
echo "-- B a payload is only a hint\n";
$b = $mk(); $t = $txn($b); $intent($b, $t);
$orig = ['merchantId' => 'TESTMERCHANT1', 'merchantTxnNo' => $t, 'paymentDateTime' => '20261130153010', 'respDescription' => 'Rejected', 'responseCode' => '039', 'txnID' => '7700123456789'];
/* sorted values joined: TESTMERCHANT1 <t> 20261130153010 Rejected 039 7700123456789 - moved into amount / n / responseCode / z */
$joined = 'TESTMERCHANT1' . $t . '20261130153010' . 'Rejected' . '039' . '7700123456789';
$forged = ['amount' => '', 'merchantId' => 'TESTMERCHANT1', 'merchantTxnNo' => $t, 'n' => '20261130153010Rejected', 'responseCode' => '0', 'z' => '397700123456789'];
check('B (setup) the forged split joins to the very same signed text', implode('', $forged) === $joined);
$r = $child('production', 'resplit', ['orig' => $orig, 'forged' => $forged, 'env' => ['SHG_PG2_ST' => 'REJ']]);
check('B a cancel re-split into "responseCode 0" still passes the kit hash, but is not trusted and records NOTHING (Status Check REJ)',
    ($r['hashPasses'] ?? false) === true && ($r['trusted'] ?? true) === false && ($r['state'] ?? '') === 'failed' && $proofs($b) === 0 && $status($b) === 'pending', json_encode($r));
$b2 = $mk(); $t2 = $txn($b2); $intent($b2, $t2);
/* the same signed text, the reference cut so it names ANOTHER booking (b2), the rest moved into an invented key */
$R = 'SH' . $b36((int) $b2['id']) . 'TAAAAAAAA';
$r = $child('production', 'resplit', ['orig' => ['merchantId' => 'TESTMERCHANT1', 'merchantTxnNo' => $R . 'X1'],
    'forged' => ['merchantId' => 'TESTMERCHANT1', 'merchantTxnNo' => $R, 'merchantTxnNoX' => 'X1'], 'env' => ['SHG_PG2_ST' => 'NOTFOUND']]);
check('B a re-split that points at another booking (shorter reference, extra key) is never bound: no redirect booking, nothing recorded',
    ($r['hashPasses'] ?? false) === true && in_array($r['state'] ?? '', ['orphan', 'invalid'], true) && ($r['pnr'] ?? 'x') === '', json_encode($r));
$b = $mk(); $t = $txn($b); $intent($b, $t);
$r = $child('production', 'apply', ['source' => 'RETURN', 'data' => $ret($b, $t, '0000', ['amount' => $amt($b), 'extraField' => 'x']), 'env' => ['SHG_PG2_ST' => 'PENDING']]);
check('B an unknown field makes the payload untrusted: a "success" with the bank still pending records nothing (pg=wait)', ($r['state'] ?? '') === 'pending' && $proofs($b) === 0, json_encode($r));
$r = $child('production', 'apply', ['source' => 'RETURN', 'data' => $ret($b, $t, '0000', ['amount' => $amt($b), 'extraField' => 'x']), 'env' => ['SHG_PG2_ST' => 'SUC', 'SHG_PG2_AM' => $amt($b)]]);
check('B ... the same with the bank\'s Status Check SUC: recorded and confirmed from the BANK\'s answer', ($r['state'] ?? '') === 'success' && $proofs($b) === 1 && $status($b) === 'confirmed', json_encode($r));
check('B the attempt turned paid once; a bank-page sale counts as pl_sale_paid (never in the Instant UPI funnel)', ($iState($t)['state'] ?? '') === 'paid'
    && $events($b, 'pl_sale_paid') === 1 && $events($b, 'pl_paid') === 0);
$n = $child('production', 'nested');
check('B a nested value ({} / {"n":5}) hashes as the kit writes it; a changed nested value fails', ($n['withRaw'] ?? false) === true && ($n['tampered'] ?? true) === false, json_encode($n));

/* ---------------- C held ---------------- */
echo "-- C held: paid at the bank, the booking cannot take it\n";
$b = $mk(); $q = $txn($b, 'Q'); $intent($b, $q, 'upi_qr', 'production', 900, 2200.0);
Database::update('bookings', ['total_amount' => 2000], 'id = :i', ['i' => (int) $b['id']]);
$r = $child('production', 'applystatus', ['ref' => $q, 'times' => 3, 'env' => ['SHG_PG2_ST' => 'SUC', 'SHG_PG2_AM' => '2200.00']]);
check('C a SUC for 2200 on a booking now 2000 -> held (never "failed"), asked 3 times = ONE office alert, the attempt closed HELD',
    ($r[0] ?? '') === 'held' && $alerts($b, 'ICICI amount mismatch') === 1 && ($iState($q)['state'] ?? '') === 'paid' && ($iState($q)['last_code'] ?? '') === 'HELD'
    && PayIntents::moneyState((int) $b['id']) === 'held' && $status($b) === 'pending', json_encode($r));
$b = $mk(); $t = $txn($b); $intent($b, $t);
Database::update('bookings', ['status' => 'expired'], 'id = :i', ['i' => (int) $b['id']]);
$r = $child('production', 'apply', ['source' => 'RETURN', 'data' => $ret($b, $t, '0000', ['amount' => $amt($b)]), 'env' => ['SHG_PG2_ST' => 'SUC', 'SHG_PG2_AM' => $amt($b)]]);
check('C paid after the booking closed -> held (pg=held: "do not pay again"), one "refund by hand" alert', ($r['state'] ?? '') === 'held' && $alerts($b, 'ICICI paid but booking closed') === 1, json_encode($r));
/* the cron sweep: nobody watching */
$b = $mk(); $q = $txn($b, 'Q'); $intent($b, $q, 'upi_qr');
Database::run('UPDATE pay_intents SET created_at = NOW() - INTERVAL 5 MINUTE WHERE ref = :r', ['r' => $q]);
$old = $mk(); $qo = $txn($old, 'Q'); $intent($old, $qo, 'upi_qr');
Database::run('UPDATE pay_intents SET created_at = NOW() - INTERVAL 2 HOUR, expires_at = NOW() - INTERVAL 1 HOUR WHERE ref = :r', ['r' => $qo]);
$s = $child('production', 'sweep', ['env' => ['SHG_PG2_ST' => 'SUC', 'SHG_PG2_AM' => $amt($b)]]);
check('C cron sweep: a QR paid while nobody watched is recorded and confirmed', ($s['asked'] ?? 0) >= 1 && $status($b) === 'confirmed' && $proofs($b) === 1, json_encode($s) . ' ' . $status($b));
check('C cron sweep (review): an attempt 30 min past its window gets its LAST question before it is closed - paid there = recorded, never closed unasked',
    ($iState($qo)['state'] ?? '') === 'paid', json_encode($iState($qo)));

/* ---------------- D hold ---------------- */
echo "-- D never lose the seat while paying\n";
$holdAt = static function (array $b, string $ref, int $minAgo): void {      /* the hold and the attempt end together (as created) */
    Database::run('UPDATE bookings SET expires_at = NOW() - INTERVAL ' . $minAgo . ' MINUTE WHERE id = :i', ['i' => (int) $b['id']]);
    Database::run('UPDATE pay_intents SET expires_at = NOW() - INTERVAL ' . $minAgo . ' MINUTE WHERE ref = :r', ['r' => $ref]);
};
$b = $mk(); $q = 'PG2T' . random_int(100000, 999999); $intent($b, $q, 'upi_qr', 'uat', 600);
$holdAt($b, $q, 1);
$x = HoldRelease::expireStale(10, [(int) $b['id']]);
check('D an open online attempt keeps the seat after the hold clock ran out', $x['expired'] === 0 && $status($b) === 'pending', json_encode($x));
$holdAt($b, $q, 4);
$x = HoldRelease::expireStale(10, [(int) $b['id']]);
check('D ... still kept within the attempt\'s window + 5 min', $x['expired'] === 0 && $status($b) === 'pending');
$holdAt($b, $q, 6);
$x = HoldRelease::expireStale(10, [(int) $b['id']]);
check('D ... and released once the attempt\'s window + 5 min is over (bounded)', $x['expired'] === 1 && $status($b) === 'expired', json_encode($x));
$b = $mk(); $q = 'PG2T' . random_int(100000, 999999); $intent($b, $q, 'sale', 'uat', 1800);
Database::run('UPDATE bookings SET expires_at = NOW() - INTERVAL 1 MINUTE WHERE id = :i', ['i' => (int) $b['id']]);
$x = HoldRelease::expireStale(10, [(int) $b['id']]);
check('D (review) an attempt whose window runs past the booking\'s hold keeps nothing - re-opening the bank page cannot hold a seat for ever',
    $x['expired'] === 1 && $status($b) === 'expired', json_encode($x));
$b = $mk(); $q = 'PG2T' . random_int(100000, 999999); $intent($b, $q, 'upi_pre', 'uat', 600);
$holdAt($b, $q, 1);
$x = HoldRelease::expireStale(10, [(int) $b['id']]);
check('D (review) a QR fetched while the page was idle (never tapped) keeps no seat', $x['expired'] === 1 && $status($b) === 'expired', json_encode($x));
$b = $mk(); $q = 'PG2T' . random_int(100000, 999999); $intent($b, $q, 'upi_qr', 'uat', 600);
Database::run('UPDATE bookings SET expires_at = NOW() - INTERVAL 1 MINUTE WHERE id = :i', ['i' => (int) $b['id']]);
PayIntents::finish((int) PayIntents::byRef($q)['id'], 'failed', '039');
$x = HoldRelease::expireStale(10, [(int) $b['id']]);
check('D a declined (closed) attempt keeps nothing: the hold ends as before', $x['expired'] === 1 && $status($b) === 'expired', json_encode($x));
$b = $mk();
Database::update('bookings', ['status' => 'cancelled'], 'id = :i', ['i' => (int) $b['id']]);
check('D never on a cancelled booking (keepForGateway changes nothing)', HoldRelease::keepForGateway((int) $b['id']) === false);
check('D PayIntents: finish moves a row once (true, then false); extend only later and never past the cap', (static function () use ($mk): bool {
    $b = $mk(); $id = PayIntents::create((int) $b['id'], 'icici', 'upi_qr', 'PG2T' . random_int(100000, 999999), 1.0, 'uat', null, 300);
    $before = strtotime((string) Database::scalar('SELECT expires_at FROM pay_intents WHERE id = :i', ['i' => $id], ''));
    PayIntents::extend($id, time() + 3600, time() + 600);
    $after = strtotime((string) Database::scalar('SELECT expires_at FROM pay_intents WHERE id = :i', ['i' => $id], ''));
    PayIntents::extend($id, time() + 60, time() + 600);
    $after2 = strtotime((string) Database::scalar('SELECT expires_at FROM pay_intents WHERE id = :i', ['i' => $id], ''));
    return $after > $before && $after <= time() + 601 && $after2 === $after && PayIntents::finish($id, 'paid', '000') === true && PayIntents::finish($id, 'paid', '000') === false;
})());

/* ---------------- E api/paylive.php ---------------- */
echo "-- E api/paylive.php\n";
setKeep('payment_gateway', 'icici', 'string');
setKeep('icici_upi_qr_on', '1', 'bool');
$b = $mk(); $k = Ticket::downloadToken((string) $b['pnr']);
foreach (['sale', 'sale', 'upi_qr'] as $kind) { $intent($b, $txn($b, $kind === 'sale' ? 'T' : 'Q'), $kind); }
@unlink($CALLS);
$j = $api('production', ['action' => 'status', 'pnr' => (string) $b['pnr'], 'k' => $k], ['SHG_PG2_ST' => 'PENDING', 'SHG_PG2_CALLS' => $CALLS]);
check('E one poll with 3 open attempts asks the bank ONCE (the newest), not 3 times', ($j['ok'] ?? false) === true && $calls() === 1, json_encode($j) . ' calls=' . $calls());
$q = $txn($b, 'Q'); $intent($b, $q, 'upi_qr');
PayIntents::finish((int) PayIntents::byRef($q)['id'], 'failed', '039');
$j = $api('production', ['action' => 'status', 'pnr' => (string) $b['pnr'], 'k' => $k], ['SHG_PG2_ST' => 'PENDING']);
check('E a declined QR reaches the sheet: intent { ref, state: failed }', ($j['data']['intent']['state'] ?? '') === 'failed' && ($j['data']['intent']['ref'] ?? '') === $q, json_encode($j['data'] ?? $j));
$j = $api('production', ['action' => 'status', 'pnr' => (string) $b['pnr'], 'k' => 'wrong'], []);
check('E a stranger (wrong key) gets 404', ($j['ok'] ?? true) === false && (int) ($j['code'] ?? 0) === 404, json_encode($j));
$h = $mk(); $hq = $txn($h, 'Q'); $intent($h, $hq, 'upi_qr');
PayIntents::finish((int) PayIntents::byRef($hq)['id'], 'paid', 'HELD');
$j = $api('production', ['action' => 'status', 'pnr' => (string) $h['pnr'], 'k' => Ticket::downloadToken((string) $h['pnr'])], []);
check('E held money is shown as held (not paid, not pending)', ($j['data']['held'] ?? false) === true && ($j['data']['paid'] ?? true) === false && ($j['data']['intent']['state'] ?? '') === 'held', json_encode($j['data'] ?? $j));

$u = $mk(); $uk = Ticket::downloadToken((string) $u['pnr']);
Database::run('UPDATE bookings SET expires_at = NOW() + INTERVAL 10 MINUTE WHERE id = :i', ['i' => (int) $u['id']]);
$exp0 = (string) Database::scalar('SELECT expires_at FROM bookings WHERE id = :i', ['i' => (int) $u['id']], '');
$j = $api('production', ['action' => 'upi', 'pnr' => (string) $u['pnr'], 'k' => $uk, 'prefetch' => '1'], ['SHG_PG2_ST' => 'SUC']);
$pre = $j['data'] ?? [];
check('E prefetch (page idle): a bank QR for exactly the amount, no hold change, no funnel event, never past the hold',
    str_starts_with((string) ($pre['upi'] ?? ''), 'upi://pay?') && (string) Database::scalar('SELECT expires_at FROM bookings WHERE id = :i', ['i' => (int) $u['id']], '') === $exp0
    && $events($u, 'pl_open') === 0 && (int) ($pre['expiresIn'] ?? 9999) <= 601, json_encode($j));
$kindOf = static fn(string $ref): string => (string) Database::scalar('SELECT kind FROM pay_intents WHERE ref = :r', ['r' => $ref], '');
@unlink($CALLS);
$j2 = $api('production', ['action' => 'status', 'pnr' => (string) $u['pnr'], 'k' => $uk], ['SHG_PG2_ST' => 'PENDING', 'SHG_PG2_CALLS' => $CALLS]);
check('E (review) the idle-fetched QR is kind upi_pre and the status poll never asks the bank about it (nobody has seen it)',
    $kindOf((string) ($pre['ref'] ?? '')) === 'upi_pre' && ($j2['ok'] ?? false) === true && $calls() === 0, json_encode($j2) . ' calls=' . $calls());
$j = $api('production', ['action' => 'open', 'pnr' => (string) $u['pnr'], 'k' => $uk, 'ref' => (string) ($pre['ref'] ?? ''), 'app' => 'phonepe'], []);
$exp1 = (string) Database::scalar('SELECT expires_at FROM bookings WHERE id = :i', ['i' => (int) $u['id']], '');
check('E the tap (open): the hold is kept (HoldRelease::keepForGateway), the QR window grows with it, pl_open + pl_app_phonepe counted, the QR is a real attempt (upi_qr)',
    ($j['ok'] ?? false) === true && strtotime($exp1) > strtotime($exp0) && $events($u, 'pl_open') === 1 && $events($u, 'pl_app_phonepe') === 1 && $kindOf((string) ($pre['ref'] ?? '')) === 'upi_qr'
    && (int) ($j['data']['expiresIn'] ?? 0) > 601 && (int) $j['data']['expiresIn'] <= 3600, json_encode($j) . " $exp0 -> $exp1");
$j = $api('production', ['action' => 'open', 'pnr' => (string) $u['pnr'], 'k' => $uk, 'ref' => 'SHNOPE', 'app' => '<script>'], []);
check('E open with a reference that is not this booking\'s open QR -> 410', (int) ($j['code'] ?? 0) === 410, json_encode($j));
$j = $api('production', ['action' => 'upi', 'pnr' => (string) $u['pnr'], 'k' => $uk, 'app' => 'evil<b>'], ['SHG_PG2_ST' => 'SUC']);
check('E the app name is one safe word in the funnel (unknown -> any)', ($j['ok'] ?? false) === true && $events($u, 'pl_app_any') === 1
    && (int) Database::scalar("SELECT COUNT(*) FROM payment_events WHERE booking_id = :b AND kind LIKE '%<%'", ['b' => (int) $u['id']], 0) === 0, json_encode($j));
$late = $mk(); $lk = Ticket::downloadToken((string) $late['pnr']);
setKeep('gateway_hold_extend_on', '0', 'bool');
Database::run('UPDATE bookings SET expires_at = NOW() + INTERVAL 60 SECOND WHERE id = :i', ['i' => (int) $late['id']]);
$j = $api('production', ['action' => 'upi', 'pnr' => (string) $late['pnr'], 'k' => $lk], ['SHG_PG2_ST' => 'SUC']);
check('E a QR is never handed out in the last 2 minutes of a hold that cannot be kept (409)', (int) ($j['code'] ?? 0) === 409 && str_contains((string) ($j['error'] ?? ''), 'hold'), json_encode($j));
setKeep('gateway_hold_extend_on', '1', 'bool');
$j = $api('uat', ['action' => 'upi', 'pnr' => (string) $u['pnr'], 'k' => $uk, 'prefetch' => '1'], ['SHG_PG2_ST' => 'SUC']);
check('E a UAT bank QR is never given to a customer, whatever payment_gateway says (409)', (int) ($j['code'] ?? 0) === 409 && str_contains((string) ($j['error'] ?? ''), 'not switched on'), json_encode($j));
$src = (string) file_get_contents($ROOT . '/api/paylive.php');
check('E paylive closes the session lock before any bank call, one bank question per poll (break), 6 s timeout + 60 s rest',
    strpos($src, 'session_write_close()') !== false && strpos($src, 'session_write_close()') < strpos($src, 'icici_status_check(') && str_contains($src, 'break;                                   // one bank question per poll')
    && str_contains($src, "icici_status_check((string) \$it['ref'], 6, true)"));

/* ---------------- F smartpay ---------------- */
echo "-- F smartpay\n";
setKeep('payment_gateway', '', 'string');
$b = $mk(); $k = Ticket::downloadToken((string) $b['pnr']);
$html = $page('smartpay.php', ['pnr' => (string) $b['pnr'], 'k' => $k, 'pg' => 'ok']);
check('F a hand-typed &pg=ok on an unpaid booking draws NO "money received" - the waiting sheet instead', str_contains($html, 'var PG = "wait"'), mb_substr($html, 0, 200));
$html = $page('smartpay.php', ['pnr' => (string) $b['pnr'], 'k' => 'wrong', 'pg' => 'ok']);
check('F a stranger with &pg=ok gets the lock card and no sheet at all', str_contains($html, 'data-t="who"') && str_contains($html, 'var PG = ""'));
$html = $page('smartpay.php', ['pnr' => (string) $b['pnr'], 'k' => $k, 'pg' => 'held']);
check('F &pg=held without held money -> the waiting sheet', str_contains($html, 'var PG = "wait"'));
$pq = $txn($b, 'Q'); $intent($b, $pq, 'upi_qr'); PayIntents::finish((int) PayIntents::byRef($pq)['id'], 'paid', '0000');
$html = $page('smartpay.php', ['pnr' => (string) $b['pnr'], 'k' => $k, 'pg' => 'ok']);
check('F with an attempt the bank confirmed, &pg=ok draws the success', str_contains($html, 'var PG = "ok"'));
$h = $mk(); $hk = Ticket::downloadToken((string) $h['pnr']); $hq = $txn($h, 'Q'); $intent($h, $hq, 'upi_qr'); PayIntents::finish((int) PayIntents::byRef($hq)['id'], 'paid', 'HELD');
$html = $page('smartpay.php', ['pnr' => (string) $h['pnr'], 'k' => $hk, 'pg' => 'ok']);
check('F held money: even &pg=ok shows held ("do not pay again"), with the office phone', str_contains($html, 'var PG = "held"') && str_contains($html, 'PaySheet.held('));
$x = $mk(); Database::update('bookings', ['status' => 'expired'], 'id = :i', ['i' => (int) $x['id']]);
$html = $page('smartpay.php', ['pnr' => (string) $x['pnr'], 'k' => Ticket::downloadToken((string) $x['pnr']), 'pg' => 'wait']);
check('F &pg=wait on a closed booking opens no waiting sheet (no reload loop)', str_contains($html, 'var PG = ""'));
check('F the URL forgets ?pg / ?upi after reading them (a reload never replays the sheet)', str_contains($html, "QS.delete('pg')") && str_contains($html, 'history.replaceState(null'));

setKeep('payment_gateway', 'icici', 'string');
$u = $mk(); $uk = Ticket::downloadToken((string) $u['pnr']);
Database::run('UPDATE bookings SET expires_at = NOW() + INTERVAL 10 MINUTE WHERE id = :i', ['i' => (int) $u['id']]);
$html = $page('smartpay.php', ['pnr' => (string) $u['pnr'], 'k' => $uk]);
check('F Instant UPI hero when ICICI is on (India sale, hold time left)', str_contains($html, 'id="instant"'));
check('F zero wait: the bank QR is prefetched when the page is idle and kept per PNR + amount for this tab',
    str_contains($html, 'requestIdleCallback(pre') && str_contains($html, "prefetch: prefetch ? 1 : 0") && str_contains($html, "'shg:upi:' + PNR + ':' + AMT") && str_contains($html, 'sessionStorage.setItem(CK'));
check('F the last UPI app: remembered (shg:upiApp), its tile first with "Last used", the big button names it',
    str_contains($html, "localStorage.setItem('shg:upiApp', app)") && str_contains($html, "tr('lastUsed')") && str_contains($html, "tr('payWith')")
    && str_contains($html, "पछिल्लो पटक") && str_contains($html, 'Pay ₹{amt} with {app}') && str_contains($html, 'id="psAnyL"'));
check('F an app that does not open (1.5 s, no blur / hidden / pagehide) -> the QR + the other apps; Android falls back with ?upi=<app>',
    str_contains($html, 'PaySheet.noApp(') && str_contains($html, "window.addEventListener('pagehide', away)") && str_contains($html, "QS.get('upi')"));
check('F trust line in the hero (ICICI · secure · straight to the company) with the company name', str_contains($html, 'class="ps-trust"') && str_contains($html, 'data-t="trust"')
    && str_contains($html, 'सिधै कम्पनीको खातामा'));
check('F Instant UPI errors are the page language (never "Failed to fetch"), the buttons are busy-guarded, one request in flight',
    str_contains($html, "tr('errNet')") && !str_contains($html, 'e.message') && str_contains($html, "setAttribute('aria-busy'") && str_contains($html, 'if (busy) return busy'));
Database::run('UPDATE bookings SET expires_at = NOW() + INTERVAL 90 SECOND WHERE id = :i', ['i' => (int) $u['id']]);
$html = $page('smartpay.php', ['pnr' => (string) $u['pnr'], 'k' => $uk]);
check('F no Instant UPI in the last 2 minutes of the hold (a QR never outlives the seat)', !str_contains($html, 'id="instant"'));
setKeep('payment_gateway', '', 'string');

/* a Nepal sale */
setKeep('nepal_esewa_id', 'pg2-np@example.com');
$npRow = Database::fetch("SELECT id FROM pay_qr_codes WHERE country = 'NP' AND is_active = 1 AND is_default = 1 AND desk_code IS NULL LIMIT 1");
if ($npRow === null) {
    $dir = UPLOAD_PATH . '/payqr'; if (!is_dir($dir)) { @mkdir($dir, 0755, true); }
    $tmpQr['file'] = $dir . '/pg2-test-qr.png';
    QrCode::png('pg2 nepal test', $tmpQr['file'], 4, 2, QrCode::ECC_M);
    $tmpQr['row'] = (int) Database::insert('pay_qr_codes', ['country' => 'NP', 'kind' => 'esewa', 'label' => 'pg2 test', 'payee' => '', 'file' => 'uploads/payqr/pg2-test-qr.png',
        'is_default' => 1, 'is_active' => 1, 'sort' => 0]);
}
$n = $mk();
Database::update('bookings', ['fx_currency' => 'NPR', 'fx_total' => 3520], 'id = :i', ['i' => (int) $n['id']]);
$html = $page('smartpay.php', ['pnr' => (string) $n['pnr'], 'k' => Ticket::downloadToken((string) $n['pnr'])]);
check('F Nepal sale: every sheet shows रू (CUR NPR), never ₹', str_contains($html, 'CUR = "NPR"') && str_contains($html, 'SHOWN = 3520'), mb_substr($html, 0, 300));
check('F Nepal QR: Save QR to the gallery (file named with the PNR) + Share (Web Share API, falls back to copy)',
    str_contains($html, 'id="npSave"') && str_contains($html, 'download="' . (string) $n['pnr'] . '-') && str_contains($html, 'id="npShare"')
    && str_contains($html, 'navigator.canShare({ files: [f] })') && str_contains($html, 'navigator.clipboard.writeText(text)'));
check('F Nepal QR: a copy button for the remarks (PNR)', str_contains($html, 'id="npRem">' . (string) $n['pnr'] . '<') && str_contains($html, 'data-copy="npRem"'));
check('F no Instant UPI for a Nepal sale even with ICICI on', !str_contains($html, 'id="instant"'));
$v = $mk();
BookingService::submitPaymentProof((string) $v['pnr'], ['utr' => '6' . date('z') . random_int(10000000, 99999999), 'method' => 'upi']);
$html = $page('smartpay.php', ['pnr' => (string) $v['pnr'], 'k' => Ticket::downloadToken((string) $v['pnr'])]);
check('F office / bank e-mail bot confirms -> the same animation (the verify sheet polls, onPaid -> success)', str_contains($html, "PaySheet.open('verify', { amount: cA, cur: cC })") && str_contains($html, 'onPaid: function (d)'));
check('F (review) the verify sheet after a reload shows the money that was sent: a UPI proof in ₹ (VCUR INR)', str_contains($html, 'VCUR = "INR"') && str_contains($html, 'cA = VAMT; cC = VCUR;'));

/* ---------------- G the sheet ---------------- */
echo "-- G the sheet\n";
require_once INCLUDE_PATH . '/paysheet.php';
$mark = PaySheet::markup(); $css = PaySheet::css(); $js = PaySheet::js();
check('G screen readers: no live region on the whole dialog; a status line; the counting amount and the ticking clock are hidden from it',
    !preg_match('/id="psOv"[^>]*aria-live/', $mark) && str_contains($mark, 'id="psLive" role="status"') && str_contains($mark, 'id="psAmt" aria-hidden="true"') && str_contains($mark, 'id="psClock" aria-hidden="true"'));
check('G a real modal: focus in, the page inert, Escape and Android back close it, focus back', str_contains($js, "setAttribute('inert'") && str_contains($js, 'history.pushState({ ps: 1 }')
    && str_contains($js, "addEventListener('popstate'") && str_contains($js, "e.key === 'Escape'") && str_contains($js, 'lastFocus.focus()') && str_contains($js, "\$('psTitle').focus("));
check('G the close button is 44 px and named in the page language', str_contains($css, '.ps-x{position:absolute;top:8px;right:10px;width:44px;height:44px') && str_contains($js, "x.setAttribute('aria-label', t('close'))"));
check('G the language and the currency are read at every call (रू for a Nepal sale)', str_contains($js, "document.documentElement.getAttribute('lang')") && str_contains($js, "=== 'NPR' ? 'रू ' : '₹'"));
check('G one set of page listeners (visibility / focus / online / offline added once, not per poll)', substr_count($js, "addEventListener('visibilitychange'") === 1
    && substr_count($js, "addEventListener('online'") === 1 && substr_count($js, "addEventListener('offline'") === 1 && !preg_match('/poll: function[^}]*addEventListener/s', $js));
check('G no internet -> a chip "नेट छैन — जडान फर्किएपछि आफैँ जाँच्छ", asks again on online; 419 reloads, 404 stops, 429 backs off 30 s',
    str_contains($js, 'नेट छैन — जडान फर्किएपछि आफैँ जाँच्छ') && str_contains($js, 'if (code === 419)') && str_contains($js, 'later(30000)') && str_contains($js, "navigator.onLine === false"));
check('G back from the UPI app: "जाँच्दैछौं" at once; still pending 90 s later -> "अर्को एप" + Show QR', str_contains($js, "t('checking')") && str_contains($js, '90000') && str_contains($js, 'जाँच्दैछौं') && str_contains($js, "'अर्को एप'"));
check('G the countdown ends the QR (taken away, "new QR"), the page keeps listening', str_contains($js, "t('qrOver')") && str_contains($js, "t('newQr')") && str_contains($js, 'retime: function'));
check('G success chime: WebAudio 2 tones <= 300 ms, only after a tap, never with reduced motion or a hidden page; ticket in <= 2.5 s',
    str_contains($js, 'function chime()') && str_contains($js, 'if (reduce || document.hidden || !(gestured') && str_contains($js, 'o.stop(n + f[1] + .17)') && str_contains($js, "go(o.href); }, 2000)"));
check('G reduced motion also stops the shake and the QR pop; the hidden app grid really hides; the hero pauses under the sheet',
    str_contains($css, '.ps-bad .ps-sheet,.ps-qr.on{animation:none}') && str_contains($css, '.ps-apps[hidden]{display:none}') && str_contains($css, 'html.ps-open .ps-hero:after{animation-play-state:paused}'));
check('G held: its own state, no retry, the office phone', str_contains($js, 'held: function (o)') && str_contains($js, "t('call')") && str_contains($js, 'बैंकमा पैसा पुग्यो — फेरि नतिर्नुहोस्'));

/* ---------------- H in and out ---------------- */
echo "-- H the way in and out\n";
$init = (string) file_get_contents($ROOT . '/payment/initiate_payment.php');
check('H initiate_payment: only the booking\'s own browser / keyed link, only while ICICI is on (UAT never for a customer), at most 3 open bank pages, a way-back mark only after the attempt is made',
    str_contains($init, 'Auth::customerMayOpen($booking)') && str_contains($init, 'Ticket::checkDownloadToken($pnr, $key)') && str_contains($init, '(new IciciAdapter())->available()')
    && str_contains($init, "icici_is_uat() && !Auth::isSuperadmin()") && str_contains($init, "PayIntents::openCount((int) \$booking['id'], 'sale') >= 3")
    && !str_contains($init, 'Auth::rememberOwnPnr(') && strpos($init, 'PayIntents::rememberReturn(') > strpos($init, 'icici_cannot_pay_reason(') && strpos($init, 'PayIntents::rememberReturn(') > strpos($init, "PayIntents::create("));
$b = $mk();
$s = (new IciciAdapter())->start($b, 1.0);
check('H the Card / Net banking link carries the owner\'s key (initiate_payment needs it)', str_contains((string) $s['url'], '&k=' . rawurlencode(Ticket::downloadToken((string) $b['pnr']))));
$ret = (string) file_get_contents($ROOT . '/payment/payment_return.php');
check('H payment_return: no ticket key in the way back, held has its own sheet', !str_contains($ret, 'Ticket::downloadToken') && str_contains($ret, "'held' => 'held'"));
$cron = (string) file_get_contents($ROOT . '/cron/expire.php');
check('H cron/expire.php asks the bank about unwatched attempts BEFORE the hold sweep', strpos($cron, 'icici_sweep_intents(10)') !== false && strpos($cron, 'icici_sweep_intents(10)') < strpos($cron, 'HoldRelease::expireStale(500)'));
$wh = (string) file_get_contents($ROOT . '/payment/payment_webhook.php');
check('H the webhook hands the raw JSON to the hash check (nested values as sent)', str_contains($wh, "icici_apply_result(\$webhookData, 'WEBHOOK', \$jsonBody ? \$rawBody : null)"));

$sup = (int) Database::scalar("SELECT id FROM admins WHERE role = 'superadmin' AND is_active = 1 ORDER BY id LIMIT 1", [], 0);
if ($sup > 0) {
    $f = $mk();
    foreach (['pl_open', 'pl_app_phonepe', 'pl_app_phonepe', 'pl_app_gpay', 'pl_paid'] as $kind) { PayEvents::log((int) $f['id'], (string) $f['pnr'], $kind); }
    $html = $page('admin/pay-lab.php', [], ['admin' => $sup]);
    check('H Pay Lab: the Instant UPI funnel (opened -> app -> paid, per app, median seconds), read-only', str_contains($html, 'Instant UPI funnel') && str_contains($html, '<td>phonepe</td>')
        && str_contains($html, 'Median: attempt → paid'), mb_substr(strip_tags($html), 0, 300));
} else {
    check('H Pay Lab funnel (structure; no super admin in this DB)', str_contains((string) file_get_contents($ROOT . '/admin/pay-lab.php'), 'Instant UPI funnel'));
}

/* ---------------- I the final review ---------------- */
echo "-- I the final review\n";
setKeep('payment_gateway', 'icici', 'string');
setKeep('icici_upi_qr_on', '1', 'bool');
$ownKey = Auth::OWN_PNRS_KEY; $retKey = PayIntents::RETURN_KEY;
$saleOf = static fn(array $b): ?array => Database::fetch("SELECT * FROM pay_intents WHERE booking_id = :b AND kind = 'sale' ORDER BY id DESC LIMIT 1", ['b' => (int) $b['id']]);

/* a keyed link (k) - e.g. scanned from someone's ticket QR - starts a bank page but gains nothing else */
$b = $mk(); $bk = Ticket::downloadToken((string) $b['pnr']);
Database::run('UPDATE bookings SET expires_at = NOW() + INTERVAL 10 MINUTE WHERE id = :i', ['i' => (int) $b['id']]);
@unlink($CALLS);
$r = $initPay('production', ['pnr' => (string) $b['pnr'], 'k' => $bk], [], ['SHG_PG2_CALLS' => $CALLS]);
$sess = (array) ($r['session'] ?? []); $si = $saleOf($b);
$bHold = (string) Database::scalar('SELECT expires_at FROM bookings WHERE id = :i', ['i' => (int) $b['id']], '');
check('I a keyed link starts the bank page but never joins the booking browser\'s own list (cancel / My Bookings stay closed) - only a short way-back mark',
    $calls() === 1 && $si !== null && !in_array((string) $b['pnr'], (array) ($sess[$ownKey] ?? []), true)
    && (int) ($sess[$retKey][(string) $b['pnr']] ?? 0) > time() && (int) ($sess[$retKey][(string) $b['pnr']] ?? 0) <= time() + 10800, json_encode($r));
check('I the bank attempt never outlives the (kept) hold - no 5-minute floor', $si !== null && strtotime((string) $si['expires_at']) <= strtotime($bHold) + 1,
    ($si['expires_at'] ?? '-') . ' vs hold ' . $bHold);
$mark = [$retKey => [(string) $b['pnr'] => time() + 600]];
$j = $api('production', ['action' => 'status', 'pnr' => (string) $b['pnr']], ['SHG_PG2_ST' => 'PENDING'], $mark);
$j0 = $api('production', ['action' => 'status', 'pnr' => (string) $b['pnr']], ['SHG_PG2_ST' => 'PENDING']);
check('I the way-back mark opens the pay page\'s status without any key; without it a PNR alone gets 404', ($j['ok'] ?? false) === true && (int) ($j0['code'] ?? 0) === 404,
    json_encode($j) . ' / ' . json_encode($j0));
$html = $page('smartpay.php', ['pnr' => (string) $b['pnr'], 'pg' => 'wait'], ['session' => $mark]);
check('I ... and smartpay.php opens for it (the way back from the bank, no k in the URL)', !str_contains($html, 'data-t="who"') && str_contains($html, 'var PG = "wait"'), mb_substr(strip_tags($html), 0, 200));
$j = $api('production', ['pnr' => (string) $b['pnr'], 'utr' => '7' . random_int(10000000000, 99999999999), 'method' => 'upi'], [], $mark, 'api/payment.php');
$j0 = $api('production', ['pnr' => (string) $b['pnr'], 'utr' => '7' . random_int(10000000000, 99999999999), 'method' => 'upi'], [], [], 'api/payment.php');
check('I ... and the pay page\'s own "Paid? Tell us" form works there too (api/payment.php); a PNR alone is still refused',
    ($j['ok'] ?? false) === true && ($j0['ok'] ?? true) === false && (int) ($j0['code'] ?? 0) === 403, json_encode($j) . ' / ' . json_encode($j0));
$old = (string) Database::scalar('SELECT expires_at FROM bookings WHERE id = :i', ['i' => (int) $b['id']], '');
$c = $mk(); Database::update('bookings', ['status' => 'confirmed'], 'id = :i', ['i' => (int) $c['id']]);
$r = $initPay('production', ['pnr' => (string) $c['pnr'], 'k' => Ticket::downloadToken((string) $c['pnr'])]);
$sess = (array) ($r['session'] ?? []);
check('I a keyed link on a CONFIRMED booking: refused, and that browser gains nothing (no own PNR, no mark, no attempt)',
    !in_array((string) $c['pnr'], (array) ($sess[$ownKey] ?? []), true) && !isset($sess[$retKey][(string) $c['pnr']]) && $saleOf($c) === null
    && str_contains((string) ($r['text'] ?? ''), 'confirmed'), json_encode($r));
$h = $mk();
Database::run('UPDATE bookings SET created_at = NOW() - INTERVAL 10 DAY, expires_at = NOW() - INTERVAL 1 MINUTE WHERE id = :i', ['i' => (int) $h['id']]);
@unlink($CALLS);
$r = $initPay('production', ['pnr' => (string) $h['pnr'], 'k' => Ticket::downloadToken((string) $h['pnr'])], [], ['SHG_PG2_CALLS' => $CALLS]);
check('I no bank page once the hold is over and cannot be kept (409; no attempt, the bank not asked) - re-opening it can never hold a seat for ever',
    (int) ($r['code'] ?? 0) === 409 && $calls() === 0 && $saleOf($h) === null && !isset(((array) ($r['session'] ?? []))[$retKey][(string) $h['pnr']]), json_encode($r));

/* the BANK's amount decides auto-confirm (mp1 strict rule) */
$a = $mk(); $ak = Ticket::downloadToken((string) $a['pnr']); $qa = $txn($a, 'Q'); $intent($a, $qa, 'upi_qr');
$r = $child('production', 'applystatus', ['ref' => $qa, 'env' => ['SHG_PG2_ST' => 'SUC']]);
check('I a bank SUC that does not state the amount: the proof is recorded, auto-confirm waits for a person (never our own amount as the bank\'s)',
    ($r[0] ?? '') === 'success' && $proofs($a) === 1 && $status($a) === 'pending', json_encode($r) . ' ' . $status($a));
/* no second charge */
$j = $api('production', ['action' => 'upi', 'pnr' => (string) $a['pnr'], 'k' => $ak], ['SHG_PG2_ST' => 'SUC']);
$jp = $api('production', ['action' => 'upi', 'pnr' => (string) $a['pnr'], 'k' => $ak, 'prefetch' => '1'], ['SHG_PG2_ST' => 'SUC']);
check('I Instant UPI refuses a booking that already has a payment (another tab / phone): 409 "already", no new QR',
    (int) ($j['code'] ?? 0) === 409 && str_contains((string) ($j['error'] ?? ''), 'already') && (int) ($jp['code'] ?? 0) === 409, json_encode($j));
$utr1 = (string) Database::scalar("SELECT utr_number FROM payments WHERE booking_id = :b AND utr_number LIKE 'ICICI-%' ORDER BY id DESC LIMIT 1", ['b' => (int) $a['id']], '');
$qa2 = $txn($a, 'Q'); $intent($a, $qa2, 'upi_qr');
$r = $child('production', 'applystatus', ['ref' => $qa2, 'times' => 2, 'env' => ['SHG_PG2_ST' => 'SUC', 'SHG_PG2_AM' => $amt($a)]]);
check('I a SECOND ICICI payment on the same booking is held: the first proof is kept (never overwritten), one office alert, "do not pay again"',
    ($r[0] ?? '') === 'held' && ($r[1] ?? '') === 'held' && $utr1 !== ''
    && (string) Database::scalar("SELECT utr_number FROM payments WHERE booking_id = :b AND utr_number LIKE 'ICICI-%' ORDER BY id DESC LIMIT 1", ['b' => (int) $a['id']], '') === $utr1
    && $alerts($a, 'ICICI second payment') === 1 && ($iState($qa2)['last_code'] ?? '') === 'HELD', json_encode($r));

/* an idle-fetched QR is no attempt until the customer taps / sees it */
$v = $mk(); $vk = Ticket::downloadToken((string) $v['pnr']);
Database::run('UPDATE bookings SET expires_at = NOW() + INTERVAL 10 MINUTE WHERE id = :i', ['i' => (int) $v['id']]);
$j = $api('production', ['action' => 'upi', 'pnr' => (string) $v['pnr'], 'k' => $vk, 'prefetch' => '1'], ['SHG_PG2_ST' => 'SUC']);
$vref = (string) ($j['data']['ref'] ?? '');
$j = $api('production', ['action' => 'open', 'pnr' => (string) $v['pnr'], 'k' => $vk, 'ref' => $vref, 'app' => 'gpay', 'again' => '1'], []);
check('I the same tap coming back from a missing app (again) keeps the hold but is not counted twice', ($j['ok'] ?? false) === true && $events($v, 'pl_open') === 0 && $kindOf($vref) === 'upi_qr', json_encode($j));
$w = $mk(); $wk = Ticket::downloadToken((string) $w['pnr']);
Database::run('UPDATE bookings SET expires_at = NOW() + INTERVAL 10 MINUTE WHERE id = :i', ['i' => (int) $w['id']]);
$j = $api('production', ['action' => 'upi', 'pnr' => (string) $w['pnr'], 'k' => $wk, 'prefetch' => '1'], ['SHG_PG2_ST' => 'SUC']);
$wref = (string) ($j['data']['ref'] ?? '');
@unlink($CALLS);
$j = $api('production', ['action' => 'status', 'pnr' => (string) $w['pnr'], 'k' => $wk, 'ref' => $wref], ['SHG_PG2_ST' => 'PENDING', 'SHG_PG2_CALLS' => $CALLS]);
check('I the sheet showing an idle-fetched QR (status with its ref, even if the tap\'s own call was lost) makes it a real attempt: promoted and asked',
    $kindOf($wref) === 'upi_qr' && $calls() === 1, json_encode($j) . ' calls=' . $calls());

/* the funnel */
$sl = $mk(); $slt = $txn($sl); $intent($sl, $slt, 'sale');
$r = $child('production', 'applystatus', ['ref' => $slt, 'env' => ['SHG_PG2_ST' => 'SUC', 'SHG_PG2_AM' => $amt($sl)]]);
check('I a bank-page (card / net banking) payment is pl_sale_paid, never pl_paid', ($r[0] ?? '') === 'success' && $events($sl, 'pl_sale_paid') === 1 && $events($sl, 'pl_paid') === 0, json_encode($r));
$plAll = (int) Database::scalar("SELECT COUNT(*) FROM payment_events e JOIN bookings b ON b.id = e.booking_id WHERE b.contact_phone = :p AND e.kind LIKE 'pl\\_%'", ['p' => PG2_PHONE], 0);
$plPii = (int) Database::scalar("SELECT COUNT(*) FROM payment_events e JOIN bookings b ON b.id = e.booking_id WHERE b.contact_phone = :p AND e.kind LIKE 'pl\\_%'
    AND (e.ip IS NOT NULL OR e.user_agent IS NOT NULL)", ['p' => PG2_PHONE], 0);
check('I the funnel events (pl_*) keep no IP and no browser string', $plAll > 0 && $plPii === 0, "$plAll / $plPii");

/* the pages: the client races closed (structure; the behaviour runs in the browser) */
$u = $mk(); $uk = Ticket::downloadToken((string) $u['pnr']);
Database::run('UPDATE bookings SET expires_at = NOW() + INTERVAL 10 MINUTE WHERE id = :i', ['i' => (int) $u['id']]);
$html = $page('smartpay.php', ['pnr' => (string) $u['pnr'], 'k' => $uk]);
check('I a tap during the idle QR fetch joins it AND still tells the server (hold kept, funnel counted)', str_contains($html, 'var joined = !!busy && busyPre;') && str_contains($html, 'go(u2, joined)'));
check('I one tap at a time: the app tiles are busy too, a second tap is ignored', str_contains($html, "box.classList.toggle('busy', on)") && str_contains($html, 'if (tapping) return;')
    && str_contains(PaySheet::css(), '.ps-apps.busy a{pointer-events:none'));
check('I the last app is remembered only once it really opened; one that did not open (noApp / Android fallback) is forgotten; no reorder at the tap',
    substr_count($html, "localStorage.setItem('shg:upiApp', app)") === 1 && str_contains($html, "away = function () { gone = true; remember(app); }")
    && str_contains($html, 'unremember(app); PaySheet.noApp(') && str_contains($html, 'var missed = function (name, app) { unremember(app);'));
check('I a QR fetch that fails while the sheet waits is a note (warn) - never "did not go through" over money on its way', str_contains($html, 'PaySheet.warn(errText(e)')
    && !str_contains($html, 'PaySheet.fail({ sub: errText(e)'));
check('I a QR the bank closed (declined / expired / paid) is dropped from this tab, never launched again; held on the sheet shows held',
    str_contains($html, "onIntent = function (it) { if (it && it.state !== 'open' && fresh() && it.ref === upi.ref) forget(); };") && str_contains($html, "else if (it.state === 'held') { PaySheet.stop(); held(d); }"));
check('I the page\'s hold clock follows the server (a tap keeps the hold longer), the poll carries the sheet\'s QR ref', str_contains($html, 'holdTo(d.expiresIn);') && str_contains($html, 'fast: fast, ref: sheetRef'));
check('I "already paid" is said in the page language', str_contains($html, "errPaid: 'यो बुकिङको भुक्तानी आइसकेको छ") && str_contains($html, "'errPaid'"));
$js = PaySheet::js();
check('I the sheet: money wins (success / held replace a fail, a fail never replaces them), warn() keeps asking',
    str_contains($js, "if (done && doneKind !== 'fail') return;") && str_contains($js, "if (doneKind === 'ok' || doneKind === 'held') return; /* never") && str_contains($js, 'warn: function (msg, retry)'));
check('I the sheet: a timed-out QR stays away (Show QR / did-not-open / coming back from the app / retime)', str_contains($js, "o.expired = true; clearTimeout(moreTimer)")
    && str_contains($js, 'if (cur.qr && !cur.expired)') && str_contains($js, "if (done || mode !== 'wait' || cur.expired) return;\n      if (cur.qr)") && str_contains($js, "cur.expired ? t('qrOver')")
    && str_contains($js, "retime: function (sec) { if (done || mode !== 'wait' || cur.expired) return;"));
check('I the sheet\'s poll sends the QR ref', str_contains($js, "ref: c.ref || ''"));
{
    $html = $page('smartpay.php', ['pnr' => (string) $n['pnr'], 'k' => Ticket::downloadToken((string) $n['pnr'])]);
    $src = preg_match('~<div class="pane" id="p-esewa"[^>]*>\s*<img class="qr" src="([^"]+)"~', $html, $mm) === 1 ? $mm[1] : '';
    check('I Nepal QR: the picture is in the page ONCE (Save takes it from the <img> at the tap)', $src !== '' && substr_count($html, $src) === 1
        && str_contains($html, 'id="npSave" href="#"') && str_contains($html, 'npSave.href = npImg.src'), strlen($src) . ' / ' . substr_count($html, $src));
    check('I Share with no share sheet and no clipboard: the old copy command, else "long-press the QR to save"', str_contains($html, "document.execCommand('copy')") && str_contains($html, "tr('holdQr')"));
}

/* the cron sweep: oldest first, a last question before closing */
$sa = $mk(); $sq = $txn($sa, 'Q'); $intent($sa, $sq, 'upi_qr');
Database::run('UPDATE pay_intents SET created_at = NOW() - INTERVAL 50 MINUTE, expires_at = NOW() - INTERVAL 40 MINUTE WHERE ref = :r', ['r' => $sq]);
$sb = $mk();
for ($i = 0; $i < 6; $i++) {
    $rf = 'PG2T' . random_int(100000, 999999) . $i; $intent($sb, $rf, 'upi_qr');
    Database::run('UPDATE pay_intents SET created_at = NOW() - INTERVAL 2 MINUTE WHERE ref = :r', ['r' => $rf]);
}
$s = $child('production', 'sweep', ['limit' => 3, 'env' => ['SHG_PG2_ST' => 'PENDING']]);
$row = Database::fetch('SELECT state, checks, last_code FROM pay_intents WHERE ref = :r', ['r' => $sq]) ?? [];
check('I cron sweep asks the attempt waiting longest first (new QRs never starve it) and closes a past-window attempt only AFTER that last question',
    ($row['state'] ?? '') === 'expired' && (int) ($row['checks'] ?? 0) >= 1 && ($row['last_code'] ?? '') === 'P0030', json_encode($row) . ' ' . json_encode($s));
$sc = $mk(); $scq = $txn($sc, 'Q'); $intent($sc, $scq, 'upi_qr');
Database::run('UPDATE pay_intents SET created_at = NOW() - INTERVAL 50 MINUTE, expires_at = NOW() - INTERVAL 40 MINUTE WHERE ref = :r', ['r' => $scq]);
$s = $child('production', 'sweep', ['env' => ['SHG_PG2_ST' => 'NONE']]);
@unlink(sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'shg-icici-rest');
check('I ... a past-window attempt the bank did not answer about stays open (asked again next run, never closed unasked)', ($iState($scq)['state'] ?? '') === 'open', json_encode($iState($scq)));
setKeep('payment_gateway', '', 'string');

echo "\n  $pass passed, $fail failed\n";
exit($fail === 0 ? 0 : 1);
