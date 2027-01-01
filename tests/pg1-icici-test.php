<?php
/**
 * =====================================================================
 *  tests/pg1-icici-test.php — ICICI Orange PG kit + the live pay sheet (pg1, 30 Nov 2026)
 *
 *   A merchantTxnNo <= 20 characters (kit: longer = no QR), read back to the booking;
 *     the old SHG…T<17 digits> form still read; lab references belong to no booking
 *   B the bank's response hash: a boolean false is '' (UAT status reply), numbers kept as text
 *   C Status Check in the kit's form: SUC / P0030 / bad signature / no answer
 *   D Generate QR: our amount only, ref <= 20, expiry capped at one hour
 *   E production: a signed return / advice auto-confirms ONLY after the Status Check says SUC
 *     (pg2: and nothing at all is recorded from the payload alone - the Status Check records it)
 *   F a signed Status Check SUC records the payment (idempotent with the advice)
 *   G pay_intents: create, open, one bank question per 4 s (atomic), finish
 *   H the pages: smartpay renders the sheet (no Instant UPI while ICICI is off),
 *     payment_return drops the bank POST's throw-away session and goes on with GET 303 (pg2: no key in it),
 *     api/paylive.php is CSRF + owner gated, admin/pay-lab.php is super-admin only
 *
 *   php -c .claude/php-dev.ini tests/pg1-icici-test.php
 * =====================================================================
 */
declare(strict_types=1);
if (PHP_SAPI !== 'cli') { http_response_code(403); exit('CLI only.'); }

$ROOT = dirname(__DIR__);
$CFG  = $ROOT . '/payment/icici_config.php';
const PG_PHONE = '9000017731';

/* ---------- child: one case with the ICICI bridge loaded (constants per environment) ---------- */
if (($argv[1] ?? '') === '--child') {
    putenv('SHG_ICICI_TEST_ENV=' . $argv[2]);
    $in = json_decode((string) base64_decode((string) ($argv[4] ?? '')), true) ?: [];
    if (isset($in['status'])) { putenv('SHG_ICICI_TEST_STATUS=' . $in['status']); }
    $_SERVER['SCRIPT_FILENAME'] = __FILE__;
    require $ROOT . '/payment/icici_booking.php';
    if (DB_NAME !== 'shari_test') { exit(2); }
    $case = (string) $argv[3];
    $o = [];
    if ($case === 'txn') {
        foreach ([1, 123, 46655, 1679615, 99999999] as $id) {
            foreach (['T', 'Q'] as $k) { $t = icici_txn_for_booking($id, $k); $o[] = [$id, $k, $t, strlen($t), icici_booking_id_from_txn($t)]; }
        }
        $o[] = ['old', icici_booking_id_from_txn('SHG45T' . date('YmdHis') . '123')];
        $lab = 'SHL' . icici_time_tag();
        $o[] = ['lab', icici_booking_id_from_txn($lab), icici_is_lab_ref($lab), icici_is_lab_ref('SHTPBC4M37XX')];
        $o[] = ['junk', icici_booking_id_from_txn('ABC'), icici_booking_id_from_txn('SH12X12345678'), icici_booking_id_from_txn('')];
    } elseif ($case === 'hash') {
        $sign = static function (array $d, string $f) { $k = array_keys($d); sort($k, SORT_STRING); $t = '';
            foreach ($k as $x) { $v = $d[$x]; $t .= is_bool($v) ? ($v ? 'true' : $f) : (string) $v; } return hash_hmac('sha256', $t, ICICI_SECRET_KEY); };
        $r = ['merchantId' => ICICI_MERCHANT_ID, 'respDescription' => 'Awaiting user action', 'merchantTxnNo' => 'SHTEST1', 'aggregatorID' => 'A1', 'oth_charge' => false, 'responseCode' => 'P0030'];
        $bank = $r + ['secureHash' => $sign($r, '')];
        $o['bankStyle'] = icici_verify_response_hash($bank);
        $o['phpStyle']  = icici_verify_response_hash($r + ['secureHash' => $sign($r, 'false')]);
        $bad = $bank; $bad['responseCode'] = '000';
        $o['tampered']  = icici_verify_response_hash($bad);
        $o['noHash']    = icici_verify_response_hash($r);
        $d = icici_decode_json('{"amount":1.10,"n":-2,"x":"a:1,b","o":{"k":3}}');
        $o['num']  = [$d['amount'] ?? null, $d['n'] ?? null, $d['x'] ?? null, $d['o']['k'] ?? null];
        $o['bad']  = icici_decode_json('not json');
    } elseif ($case === 'status') {
        $o = icici_status_check('SHTESTSTATUS1');
        unset($o['data']);
    } elseif ($case === 'qr') {
        $o['ok']    = icici_generate_upi_qr('SHQTEST0001', '2200.00', 'a@b.in');
        $o['long']  = icici_generate_upi_qr(str_repeat('A', 21), '2200.00', 'a@b.in');
        putenv('SHG_PG1_QR_AM=1.00');
        $o['other'] = icici_generate_upi_qr('SHQTEST0002', '2200.00', 'a@b.in');
    } elseif ($case === 'apply') {
        $data = $in['data'];
        $data['secureHash'] = icici_generate_secure_hash($data);
        $r = icici_apply_result($data, 'WEBHOOK');
        $o = ['state' => $r['state'], 'message' => $r['message']];
    } elseif ($case === 'applystatus') {
        $st = icici_status_check((string) $in['ref']);
        $r = icici_apply_status((string) $in['ref'], $st);
        $r2 = icici_apply_status((string) $in['ref'], icici_status_check((string) $in['ref']));
        $o = ['st' => $st['state'], 'state' => $r['state'], 'again' => $r2['message']];
    } elseif ($case === 'lab') {
        $before = (int) Database::scalar('SELECT COUNT(*) FROM notifications', [], 0);
        $data = ['merchantId' => ICICI_MERCHANT_ID, 'merchantTxnNo' => 'SHL' . icici_time_tag(), 'txnID' => 'LAB1', 'responseCode' => '000', 'amount' => '1.00'];
        $data['secureHash'] = icici_generate_secure_hash($data);
        $r = icici_apply_result($data, 'WEBHOOK');
        $o = ['state' => $r['state'], 'message' => $r['message'], 'alerts' => (int) Database::scalar('SELECT COUNT(*) FROM notifications', [], 0) - $before];
    }
    echo json_encode($o);
    exit(0);
}
/* ---------- child: a page ---------- */
if (($argv[1] ?? '') === '--page') {
    $cfg = json_decode((string) base64_decode((string) ($argv[2] ?? '')), true) ?: [];
    $_SERVER['HTTP_HOST'] = 'localhost';
    $_SERVER['REMOTE_ADDR'] = '203.0.113.' . random_int(10, 250);
    $_SERVER['REQUEST_METHOD'] = 'GET';
    $_SERVER['SCRIPT_NAME'] = '/' . $cfg['page'];
    $_GET = $cfg['get'] ?? [];
    ob_start();
    try { require $ROOT . '/' . $cfg['page']; } catch (Throwable $e) { echo 'EXC:' . $e->getMessage(); }
    $html = (string) ob_get_clean();
    echo base64_encode($html);
    exit(0);
}

require_once $ROOT . '/includes/bootstrap.php';
if (!defined('DB_NAME') || DB_NAME !== 'shari_test') { echo "  SKIP  not shari_test\n"; exit(0); }
require_once INCLUDE_PATH . '/fare.php';
require_once INCLUDE_PATH . '/seats.php';
require_once INCLUDE_PATH . '/qr.php';
require_once INCLUDE_PATH . '/pdf.php';
require_once INCLUDE_PATH . '/ticket.php';
require_once INCLUDE_PATH . '/booking.php';
require_once INCLUDE_PATH . '/payintents.php';

$pass = 0; $fail = 0;
function check(string $l, bool $ok, string $extra = ''): void {
    global $pass, $fail;
    if ($ok) { $pass++; echo "  PASS  $l\n"; } else { $fail++; echo "  FAIL  $l" . ($extra !== '' ? " — $extra" : '') . "\n"; }
}

$wroteCfg = false;
if (is_file($CFG) && !str_contains((string) file_get_contents($CFG), 'LOCAL TEST CONFIG')) {
    echo "  SKIP  a real payment/icici_config.php is here - this test never touches it\n";
    exit(0);
}
if (!is_file($CFG)) {
    $wroteCfg = true;
    file_put_contents($CFG, <<<'PHP'
<?php
/* LOCAL TEST CONFIG written by tests/pg1-icici-test.php — deleted again by the test. Never deployed. */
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
function icici_verify_secure_hash(array $r): bool {
    $h = $r['secureHash'] ?? ''; if ($h === '') return false; unset($r['secureHash']);
    return hash_equals(icici_generate_secure_hash($r), strtolower($h));
}
/* the bank, answered locally: SHG_ICICI_TEST_STATUS = SUC (default) | PENDING | BOOL | BADSIG | NONE */
function icici_test_transport(string $url, string $body, string $type): ?string {
    $mode = (string) getenv('SHG_ICICI_TEST_STATUS');
    if ($mode === 'NONE') { return null; }
    if (str_contains($url, 'generateQR')) {
        parse_str($body, $q);
        $am = getenv('SHG_PG1_QR_AM') ?: (string) ($q['amount'] ?? '');
        return (string) json_encode(['respHeader' => ['returnCode' => 200, 'desc' => 'Success', 'upiRespDesc' => 'SUC'],
            'respBody' => ['merchantRefNo' => (string) ($q['merchantRefNo'] ?? ''), 'upiQR' => 'upi://pay?pa=test@icici&pn=SHG&mc=4131&tr=PGP1&am=' . $am . '&cu=INR', 'expiry' => '1440']]);
    }
    $req = json_decode($body, true) ?: [];
    $orig = (string) ($req['originalTxnNo'] ?? '');
    if ($mode === 'PENDING' || $mode === 'BOOL') {
        $r = ['responseCode' => 'P0030', 'respDescription' => 'Awaiting user action', 'merchantId' => ICICI_MERCHANT_ID, 'merchantTxnNo' => $orig, 'aggregatorID' => ICICI_AGGREGATOR_ID];
        if ($mode === 'BOOL') {
            $r['oth_charge'] = false;             /* the bank signs a false as '' */
            $k = array_keys($r); sort($k, SORT_STRING); $t = '';
            foreach ($k as $x) { $t .= is_bool($r[$x]) ? ($r[$x] ? 'true' : '') : (string) $r[$x]; }
            $r['secureHash'] = hash_hmac('sha256', $t, ICICI_SECRET_KEY);
            return (string) json_encode($r);
        }
    } else {
        $r = ['responseCode' => '000', 'txnResponseCode' => '0000', 'txnStatus' => 'SUC', 'merchantId' => ICICI_MERCHANT_ID, 'merchantTxnNo' => $orig,
              'txnID' => 'T' . substr(md5($orig), 0, 10), 'amount' => (string) (getenv('SHG_PG1_STATUS_AM') ?: ''), 'paymentMode' => 'UPI'];
        if ($r['amount'] === '') { unset($r['amount']); }
    }
    $r['secureHash'] = $mode === 'BADSIG' ? str_repeat('b', 64) : icici_generate_secure_hash($r);
    return (string) json_encode($r);
}
function icici_log(string $c, array $d): void { }
PHP);
}

$keep = [];
function setKeep(string $k, string $v, string $t = 'string'): void {
    global $keep;
    if (!array_key_exists($k, $keep)) { $keep[$k] = Database::fetch('SELECT svalue FROM settings WHERE skey = :k', ['k' => $k]); }
    Settings::set($k, $v, $t, 'payments', false);
    Settings::flush();
}
function cleanup(): void {
    global $keep, $wroteCfg, $CFG;
    foreach (Database::fetchAll('SELECT id, pnr FROM bookings WHERE contact_phone = :p', ['p' => PG_PHONE]) as $r) {
        foreach (glob(TICKET_PATH . '/ticket_' . $r['pnr'] . '*') ?: [] as $f) { @unlink($f); }
        foreach (['booking_collections', 'agent_ledger', 'payment_events', 'payment_reviews', 'notifications', 'pay_intents'] as $t) {
            try { Database::run("DELETE FROM $t WHERE booking_id = :b", ['b' => (int) $r['id']]); } catch (Throwable $e) {}
        }
        try { Database::run('DELETE FROM audit_logs WHERE entity_id = :p', ['p' => $r['pnr']]); } catch (Throwable $e) {}
        Database::delete('bookings', 'id = :i', ['i' => (int) $r['id']]);
    }
    try { Database::run("DELETE FROM pay_intents WHERE ref LIKE 'PG1T%'"); } catch (Throwable $e) {}
    foreach ($keep as $k => $row) {
        if ($row === null) { Database::delete('settings', 'skey = :k', ['k' => $k]); }
        else { Database::run('UPDATE settings SET svalue = :v WHERE skey = :k', ['v' => $row['svalue'], 'k' => $k]); }
    }
    $keep = [];
    Settings::flush();
    if ($wroteCfg && is_file($CFG)) { @unlink($CFG); }
}
register_shutdown_function('cleanup');

$ini = php_ini_loaded_file();
$child = static function (string $env, string $case, array $in = []) use ($ini): array {
    $cmd = escapeshellarg(PHP_BINARY) . ($ini ? ' -c ' . escapeshellarg($ini) : '') . ' -d extension=sodium ' . escapeshellarg(__FILE__)
         . ' --child ' . $env . ' ' . $case . ' ' . base64_encode((string) json_encode($in)) . ' 2>&1';
    $out = (string) shell_exec($cmd);
    $p = strrpos($out, "\n{") !== false ? strrpos($out, "\n{") + 1 : (str_starts_with(ltrim($out), '{') || str_starts_with(ltrim($out), '[') ? 0 : (int) strrpos($out, '{'));
    $j = json_decode(trim(substr($out, $p)), true);
    return is_array($j) ? $j : ['_raw' => mb_substr($out, 0, 400)];
};
$page = static function (string $pageFile, array $get) use ($ini): string {
    $cmd = escapeshellarg(PHP_BINARY) . ($ini ? ' -c ' . escapeshellarg($ini) : '') . ' -d extension=sodium ' . escapeshellarg(__FILE__)
         . ' --page ' . base64_encode((string) json_encode(['page' => $pageFile, 'get' => $get])) . ' 2>&1';
    $out = trim((string) shell_exec($cmd));
    $last = substr($out, (int) strrpos($out, "\n") + ($out !== '' && str_contains($out, "\n") ? 1 : 0));
    $html = base64_decode($last, true);
    return is_string($html) ? $html : $out;
};

echo "\n=== pg1: ICICI Orange PG kit + live pay sheet ===\n\n";
foreach (['whatsapp_notify_customer' => '0', 'whatsapp_notify_admin' => '0', 'email_enabled' => '0'] as $k => $v) { setKeep($k, $v, 'bool'); }
setKeep('pay_provider_autoconfirm_on', '1', 'bool');
setKeep('icici_strict_fields_on', '1', 'bool');
setKeep('payment_gateway', '', 'string');

/* ---------------- A ---------------- */
echo "-- A merchantTxnNo\n";
$a = $child('uat', 'txn');
$okLen = true; $okBack = true; $okForm = true;
foreach ($a as $row) {
    if (is_int($row[0] ?? null)) {
        $okLen  = $okLen && $row[3] <= 20;
        $okBack = $okBack && $row[4] === $row[0];
        $okForm = $okForm && preg_match('/^SH[0-9A-Z]{1,6}[TQ][0-9A-Z]{8}$/', (string) $row[2]) === 1;
    }
}
check('A every new merchantTxnNo is <= 20 characters (kit: longer = no QR)', $okLen, json_encode($a));
check('A sale (T) and QR (Q) references read back to their booking id (1 … 99,999,999)', $okBack && $okForm, json_encode($a));
$old = array_values(array_filter($a, static fn($r) => ($r[0] ?? '') === 'old'))[0] ?? [];
check('A the old SHG<id>T<17 digits> form is still read (a payment begun before the deploy)', ($old[1] ?? null) === 45, json_encode($old));
$lab = array_values(array_filter($a, static fn($r) => ($r[0] ?? '') === 'lab'))[0] ?? [];
check('A a lab reference belongs to no booking', count($lab) === 4 && $lab[1] === null && $lab[2] === true && $lab[3] === false, json_encode($lab));
$junk = array_values(array_filter($a, static fn($r) => ($r[0] ?? '') === 'junk'))[0] ?? [];
check('A junk references give no booking', count($junk) === 4 && $junk[1] === null && $junk[2] === null && $junk[3] === null, json_encode($junk));

/* ---------------- B ---------------- */
echo "-- B response hash\n";
$h = $child('uat', 'hash');
check("B the bank's own signature with a boolean false written as '' is accepted (UAT status reply)", ($h['bankStyle'] ?? false) === true, json_encode($h));
check("B a signature with false written as 'false' is also accepted", ($h['phpStyle'] ?? false) === true, json_encode($h));
check('B a changed field or no hash is refused', ($h['tampered'] ?? true) === false && ($h['noHash'] ?? true) === false, json_encode($h));
check('B numbers are kept exactly as the bank wrote them (1.10 stays "1.10"), text untouched', ($h['num'] ?? null) === ['1.10', '-2', 'a:1,b', '3'], json_encode($h['num'] ?? null));
check('B not JSON = null', array_key_exists('bad', $h) && $h['bad'] === null, json_encode($h));

/* ---------------- C ---------------- */
echo "-- C Status Check\n";
$s = $child('uat', 'status', ['status' => 'SUC']);
check('C kit-form Status Check: SUC + signed = success', ($s['state'] ?? '') === 'success' && ($s['verified'] ?? false) === true && ($s['txnStatus'] ?? '') === 'SUC', json_encode($s));
$s = $child('uat', 'status', ['status' => 'PENDING']);
check('C P0030 (awaiting the customer) = pending', ($s['state'] ?? '') === 'pending' && ($s['verified'] ?? false) === true, json_encode($s));
$s = $child('uat', 'status', ['status' => 'BOOL']);
check("C the real UAT reply shape (oth_charge: false, signed as '') = pending, signature OK", ($s['state'] ?? '') === 'pending' && ($s['verified'] ?? false) === true, json_encode($s));
$s = $child('uat', 'status', ['status' => 'BADSIG']);
check('C a reply with a wrong signature = unknown (never success)', ($s['state'] ?? '') === 'unknown' && ($s['verified'] ?? true) === false, json_encode($s));
$s = $child('uat', 'status', ['status' => 'NONE']);
check('C no answer from the bank = unknown', ($s['state'] ?? '') === 'unknown', json_encode($s));

/* ---------------- D ---------------- */
echo "-- D Generate QR\n";
$q = $child('uat', 'qr');
check('D the bank QR is a upi://pay string for our ref, expiry capped at one hour', is_array($q['ok'] ?? null) && str_starts_with((string) $q['ok']['upi'], 'upi://pay?')
    && $q['ok']['ref'] === 'SHQTEST0001' && $q['ok']['expiresAt'] <= time() + 3605 && $q['ok']['expiresAt'] > time() + 3500, json_encode($q));
check('D a reference over 20 characters is never sent', array_key_exists('long', $q) && $q['long'] === null, json_encode($q));
check('D a bank QR for another amount is refused', array_key_exists('other', $q) && $q['other'] === null, json_encode($q));

/* ---------------- E / F: bookings ---------------- */
/* one free travel date per booking (seat L22 each time), far in the future */
$dates = [];
for ($i = 140; $i >= 100 && count($dates) < 16; $i--) {
    $d = date('Y-m-d', strtotime(todayISO() . " +$i days"));
    if ((int) Database::scalar('SELECT COUNT(*) FROM booking_legs WHERE travel_date = :d', ['d' => $d], 0) === 0) { $dates[] = $d; }
}
$route = Database::fetch("SELECT * FROM routes WHERE coach_type='sleeper' AND is_active=1 ORDER BY id LIMIT 1");
$mk = static function () use ($route, &$dates): array {
    $TD = (string) array_shift($dates);
    Seats::schedule((int) $route['id'], $TD);
    $res = BookingService::create(['routeId' => (int) $route['id'], 'travelDate' => $TD, 'seats' => ['L22'],
        'passengers' => [['name' => 'ZZTEST pg1', 'age' => 30, 'gender' => 'Male']],
        'contact' => ['phone' => PG_PHONE], 'bookingMode' => 'sharing', 'paymentMethod' => 'upi', 'isCod' => false, 'boarding' => '']);
    return Database::fetch('SELECT * FROM bookings WHERE pnr = :p', ['p' => $res['pnr']]);
};
$status = static fn(array $b): string => (string) Database::scalar('SELECT status FROM bookings WHERE id = :i', ['i' => (int) $b['id']], '');
$txnFor = static fn(array $b, string $k = 'T'): string => 'SH' . strtoupper(base_convert((string) $b['id'], 10, 36)) . $k . strtoupper(str_pad(base_convert((string) time(), 10, 36), 6, '0', STR_PAD_LEFT)) . 'A' . random_int(0, 9);
$adv = static fn(array $b, string $txn): array => ['merchantId' => 'TESTMERCHANT1', 'merchantTxnNo' => $txn, 'txnID' => 'BANK' . random_int(100000000, 999999999),
    'responseCode' => '000', 'amount' => number_format((float) $b['total_amount'], 2, '.', ''), 'currencyCode' => '356', 'respDescription' => 'ok'];

echo "-- E production auto-confirm needs the Status Check\n";
/* pg2: every attempt the system starts has its pay_intents row; the bank's Status Check answers with the amount (kit 12.2 sample) */
$intent = static fn(array $b, string $txn, string $env = 'production', string $kind = 'sale'): int
    => PayIntents::create((int) $b['id'], 'icici', $kind, $txn, (float) $b['total_amount'], $env, null, 900);
$proofs = static fn(array $b): int => (int) Database::scalar("SELECT COUNT(*) FROM payments WHERE booking_id = :b AND utr_number LIKE 'ICICI-%'", ['b' => (int) $b['id']], 0);
$b = $mk();
$t = $txnFor($b); $intent($b, $t);
putenv('SHG_PG1_STATUS_AM=' . number_format((float) $b['total_amount'], 2, '.', ''));
$r = $child('production', 'apply', ['status' => 'SUC', 'data' => $adv($b, $t)]);
check('E production advice + Status Check SUC -> confirmed (new short txn form)', ($r['state'] ?? '') === 'success' && $status($b) === 'confirmed', json_encode($r) . ' ' . $status($b));
$b = $mk();
$t = $txnFor($b); $intent($b, $t);
putenv('SHG_PG1_STATUS_AM=' . number_format((float) $b['total_amount'], 2, '.', ''));
$r = $child('production', 'apply', ['status' => 'PENDING', 'data' => $adv($b, $t)]);
check('E production advice but the Status Check still says pending -> pg2: NOTHING recorded from the payload, the attempt stays open', ($r['state'] ?? '') === 'pending'
    && $status($b) === 'pending' && $proofs($b) === 0
    && (string) Database::scalar('SELECT state FROM pay_intents WHERE ref = :r', ['r' => $t], '') === 'open', json_encode($r) . ' ' . $status($b));
$r = $child('production', 'applystatus', ['status' => 'SUC', 'ref' => $t]);
check('E ... and the sheet\'s later Status Check SUC records AND confirms it (one proof)', ($r['state'] ?? '') === 'success' && $status($b) === 'confirmed' && $proofs($b) === 1, json_encode($r) . ' ' . $status($b));
$b = $mk();
$t = $txnFor($b); $intent($b, $t);
$r = $child('production', 'apply', ['status' => 'NONE', 'data' => $adv($b, $t)]);
check('E production advice and the bank does not answer the Status Check -> nothing recorded, still pending', ($r['state'] ?? '') === 'pending' && $status($b) === 'pending' && $proofs($b) === 0, json_encode($r) . ' ' . $status($b));
$b = $mk();
$t = $txnFor($b); $intent($b, $t, 'uat');
putenv('SHG_PG1_STATUS_AM=' . number_format((float) $b['total_amount'], 2, '.', ''));
$r = $child('uat', 'apply', ['status' => 'SUC', 'data' => $adv($b, $t)]);
check('E UAT never confirms a booking (test money)', ($r['state'] ?? '') === 'success' && $status($b) === 'pending' && $proofs($b) === 1, json_encode($r) . ' ' . $status($b));
$b = $mk();
$old = 'SHG' . $b['id'] . 'T' . date('YmdHis') . '123';
putenv('SHG_PG1_STATUS_AM=' . number_format((float) $b['total_amount'], 2, '.', ''));
$r = $child('production', 'apply', ['status' => 'SUC', 'data' => $adv($b, $old)]);
check('E a payment begun with the OLD txn form still lands and confirms', ($r['state'] ?? '') === 'success' && $status($b) === 'confirmed', json_encode($r));
putenv('SHG_PG1_STATUS_AM');

echo "-- F a signed Status Check records the payment\n";
$b = $mk();
putenv('SHG_PG1_STATUS_AM=' . number_format((float) $b['total_amount'], 2, '.', ''));
$ref = $txnFor($b, 'Q');
$r = $child('production', 'applystatus', ['status' => 'SUC', 'ref' => $ref]);
check('F Status Check SUC for an in-page QR -> payment recorded and confirmed', ($r['st'] ?? '') === 'success' && ($r['state'] ?? '') === 'success' && $status($b) === 'confirmed', json_encode($r) . ' ' . $status($b));
check('F asking again is idempotent (already recorded, one proof row)', ($r['again'] ?? '') === 'already recorded'
    && (int) Database::scalar("SELECT COUNT(*) FROM payments WHERE booking_id = :b AND utr_number LIKE 'ICICI-%'", ['b' => (int) $b['id']], 0) === 1, json_encode($r));
putenv('SHG_PG1_STATUS_AM=1.00');
$b = $mk();
$r = $child('production', 'applystatus', ['status' => 'SUC', 'ref' => $txnFor($b, 'Q')]);
check('F a Status Check SUC for ANOTHER amount never confirms', $status($b) === 'pending', json_encode($r) . ' ' . $status($b));
putenv('SHG_PG1_STATUS_AM');
$r = $child('uat', 'lab');
check('F a Pay Lab reference never touches a booking and raises no office alert', ($r['state'] ?? '') === 'orphan' && ($r['message'] ?? '') === 'lab' && ($r['alerts'] ?? 1) === 0, json_encode($r));

/* ---------------- G ---------------- */
echo "-- G pay_intents\n";
PayIntents::flush();
check('G the table is there (migration applied locally)', PayIntents::ready());
$b = $mk();
$id = PayIntents::create((int) $b['id'], 'icici', 'upi_qr', 'PG1T' . random_int(100000, 999999), 2200.0, 'uat', 'upi://pay?pa=x', 600);
$it = Database::fetch('SELECT * FROM pay_intents WHERE id = :i', ['i' => $id]);
check('G an attempt is stored open with its expiry', $id > 0 && (string) $it['state'] === 'open' && strtotime((string) $it['expires_at']) > time() + 500);
check('G openFor finds it', (int) (PayIntents::openFor((int) $b['id'], 'upi_qr')['id'] ?? 0) === $id);
check('G the first bank question is allowed, a second one within 4 s is not (one atomic UPDATE)', PayIntents::claimCheck($id, 4) === true && PayIntents::claimCheck($id, 4) === false);
PayIntents::finish($id, 'paid', '000');
PayIntents::finish($id, 'failed', 'X');
check('G finish moves an open row once (paid stays paid)', (string) Database::scalar('SELECT state FROM pay_intents WHERE id = :i', ['i' => $id], '') === 'paid');
check('G a finished row is no longer asked about', PayIntents::claimCheck($id, 0) === false && PayIntents::askable((int) $b['id']) === []);
check('G a duplicate reference is refused (0)', PayIntents::create((int) $b['id'], 'icici', 'upi_qr', (string) $it['ref'], 1.0, 'uat') === 0);

/* ---------------- H ---------------- */
echo "-- H pages\n";
$b = $mk();
$k = Ticket::downloadToken((string) $b['pnr']);
$html = $page('smartpay.php', ['pnr' => (string) $b['pnr'], 'k' => $k]);
check('H smartpay renders the animated sheet (css + markup + script)', str_contains($html, 'id="ps-css"') && str_contains($html, 'id="psOv"') && str_contains($html, 'window.PaySheet = api'), mb_substr($html, 0, 300));
check('H no Instant UPI while ICICI is not switched on for customers', !str_contains($html, 'id="instant"'));
check('H the old ways to pay are still there (QR / UTR form)', str_contains($html, 'id="proof"'));
$html = $page('smartpay.php', ['pnr' => (string) $b['pnr'], 'k' => $k, 'pg' => 'wait']);
check('H back from the bank (pg=wait) the page opens the waiting sheet', str_contains($html, 'var PG = "wait"'));
$html = $page('smartpay.php', ['pnr' => (string) $b['pnr'], 'k' => 'wrong']);
check('H a wrong key opens nothing', str_contains($html, 'data-t="who"') && !str_contains($html, 'id="proof"'));
$api = (string) file_get_contents($ROOT . '/api/paylive.php');
check('H api/paylive.php: POST + CSRF + owner (or keyed link) + rate limits', str_contains($api, 'Security::requirePost()') && str_contains($api, 'Security::requireCsrf()')
    && str_contains($api, 'Auth::customerMayOpen($b)') && str_contains($api, "requireRateLimit('paylive_status'") && str_contains($api, "requireRateLimit('paylive_upi'"));
check('H api/paylive.php: Instant UPI only for an India sale with ICICI switched on', str_contains($api, "in_array('icici', PaymentAdapters::enabledKeys(), true)") && str_contains($api, 'PayQr::isNepalSale($b)'));
$ret = (string) file_get_contents($ROOT . '/payment/payment_return.php');
check("H payment_return drops the bank POST's throw-away session and goes on with GET 303 - pg2: never with the ticket key",
    str_contains($ret, 'session_abort()') && str_contains($ret, "header_remove('Set-Cookie')") && str_contains($ret, ', 303)') && !str_contains($ret, 'Ticket::downloadToken'));
$lab = (string) file_get_contents($ROOT . '/admin/pay-lab.php');
check('H admin/pay-lab.php: super admin only, CSRF on every action, a real ₹1 only after a yes, sealed production key', str_contains($lab, "if (!Auth::isSuperadmin())")
    && substr_count($lab, 'Security::verifyCsrf()') >= 2 && str_contains($lab, "if (!\$uat && (string) (\$_POST['real'] ?? '') !== '1')") && str_contains($lab, "SecretBox::seal(\$key, 'icici')"));
check('H customers never see a UAT (test) bank page', str_contains($lab, "if (\$on && \$uat)") && str_contains($lab, "array_diff(PaymentAdapters::enabledKeys(), ['icici'])"));
$sheet = (string) file_get_contents($ROOT . '/includes/paysheet.php');
check('H the sheet honours reduced motion and opens UPI apps directly (Android intent + iOS scheme)', str_contains($sheet, 'prefers-reduced-motion') && str_contains($sheet, '#Intent;scheme=upi;package=') && str_contains($sheet, 'com.phonepe.app'));

echo "\n  $pass passed, $fail failed\n";
exit($fail === 0 ? 0 : 1);
