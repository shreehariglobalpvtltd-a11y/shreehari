<?php
/**
 * =====================================================================
 *  otp1-http-test.php — the OTP system through the real pages (30 Nov 2026).
 *
 *  Against a running dev server (default http://localhost:8985) on the local
 *  shari_test database. Two cookie jars = two phones. Test mode only: the
 *  master switch stays OFF and one throwaway number is on otp_test_phones,
 *  so the test also proves that every other number is unchanged.
 *  The dev box has no AiSensy / Meta keys: nothing is sent anywhere; the
 *  code comes back as debugCode (APP_DEBUG only).
 *
 *     php -c .claude/php-dev.ini tests/otp1-http-test.php [base-url]
 * =====================================================================
 */
declare(strict_types=1);
if (PHP_SAPI !== 'cli') { http_response_code(403); exit('CLI only.'); }

$BASE = rtrim($argv[1] ?? 'http://localhost:8985', '/');
require_once dirname(__DIR__) . '/includes/bootstrap.php';
require_once INCLUDE_PATH . '/quickunlock.php';

set_exception_handler(static function (Throwable $e): void {
    echo "\n  UNCAUGHT " . get_class($e) . ': ' . $e->getMessage() . "\n" . $e->getTraceAsString() . "\n\nFAILED: 1 (uncaught)\n";
    exit(1);
});
$PASS = 0; $FAIL = 0;
function check(string $l, bool $ok, string $extra = ''): void {
    global $PASS, $FAIL;
    if ($ok) { $PASS++; echo "  \033[32mPASS\033[0m  $l" . ($extra !== '' ? ' — ' . mb_substr($extra, 0, 140) : '') . "\n"; }
    else     { $FAIL++; echo "  \033[31mFAIL\033[0m  $l" . ($extra !== '' ? ' — ' . mb_substr($extra, 0, 600) : '') . "\n"; }
}
function section(string $s): void { echo "-- $s --\n"; }

const TP   = '9812300004';   // the test number (+977)
const OTH  = '9812300005';   // any other number: must behave as before
const SU   = 'otp1_http_super';
const AG   = 'otp1_http_agent';
const APH  = '9812300006';
const PW   = 'Otp1-Http#2026';

$JARS = [];
function jar(string $name): string {
    global $JARS;
    if (!isset($JARS[$name])) {
        $JARS[$name] = tempnam(sys_get_temp_dir(), 'otp1jar');
    }
    return $JARS[$name];
}
/** @return array{0:int,1:string,2:?array} */
function http(string $jar, string $method, string $url, ?array $body = null, string $csrf = '', bool $form = false, array $extraCookie = []): array {
    $ch = curl_init($url);
    $h = ['Accept: application/json, text/html'];
    if ($csrf !== '') { $h[] = 'X-CSRF-Token: ' . $csrf; }
    $opt = [CURLOPT_RETURNTRANSFER => true, CURLOPT_TIMEOUT => 60, CURLOPT_NOPROXY => '*', CURLOPT_CUSTOMREQUEST => $method,
            CURLOPT_COOKIEFILE => jar($jar), CURLOPT_COOKIEJAR => jar($jar), CURLOPT_FOLLOWLOCATION => false];
    if ($extraCookie !== []) {
        $opt[CURLOPT_COOKIE] = implode('; ', $extraCookie);
    }
    if ($body !== null) {
        if ($form) { $opt[CURLOPT_POSTFIELDS] = http_build_query($body); $h[] = 'Content-Type: application/x-www-form-urlencoded'; }
        else { $opt[CURLOPT_POSTFIELDS] = json_encode($body); $h[] = 'Content-Type: application/json'; }
    }
    $opt[CURLOPT_HTTPHEADER] = $h;
    curl_setopt_array($ch, $opt);
    $raw = (string) curl_exec($ch);
    $code = (int) curl_getinfo($ch, CURLINFO_HTTP_CODE);
    curl_close($ch);
    return [$code, $raw, json_decode($raw, true)];
}
function csrfOf(string $jar, string $url): string {
    [, $body] = http($jar, 'GET', $url);
    if (preg_match('/"csrf":"([a-f0-9]{64})"/', $body, $m)) { return $m[1]; }
    if (preg_match('/name="' . preg_quote(CSRF_TOKEN_NAME, '/') . '" value="([a-f0-9]{64})"/', $body, $m)) { return $m[1]; }
    return '';
}
function setS(string $k, mixed $v, string $type = 'string'): void { Settings::set($k, $v, $type, 'security', false); }
function clearLimits(): void {
    Database::run("DELETE FROM rate_limits WHERE bucket LIKE 'otp\\_%' OR bucket = 'otp_verify' OR bucket LIKE 'login_quick%' OR bucket LIKE 'devices_%' OR bucket LIKE 'admin_login%' OR bucket LIKE 'admin_2fa%'");
}

$saved = [];
foreach (['otp_on', 'otp_test_phones', 'otp_customer_on', 'otp_staff_on', 'otp_fail_open'] as $k) {
    $saved[$k] = Database::fetch('SELECT svalue FROM settings WHERE skey = :k', ['k' => $k]);
}
$cleanup = static function (): void {
    foreach ([TP, OTH] as $p) {
        $uid = (int) Database::scalar('SELECT id FROM users WHERE phone = :p', ['p' => $p], 0);
        if ($uid > 0) {
            Database::run("DELETE FROM trusted_devices WHERE subject = 'customer' AND subject_id = :i", ['i' => $uid]);
        }
        Database::run('DELETE FROM otp_codes WHERE identifier = :p', ['p' => $p]);
    }
    foreach ([SU, AG] as $u) {
        $id = (int) Database::scalar('SELECT id FROM admins WHERE username = :u', ['u' => $u], 0);
        if ($id > 0) {
            Database::run("DELETE FROM trusted_devices WHERE subject = 'staff' AND subject_id = :i", ['i' => $id]);
            Database::run('DELETE FROM otp_codes WHERE identifier = :i', ['i' => 'admin:' . $id]);
            Database::run('DELETE FROM admin_sessions WHERE admin_id = :i', ['i' => $id]);
            Database::delete('admins', 'id = :id', ['id' => $id]);
        }
    }
};

echo "\n=== otp1 over HTTP ($BASE) ===\n\n";
$cleanup();
clearLimits();
try {
    setS('otp_on', false, 'bool');
    setS('otp_customer_on', true, 'bool');
    setS('otp_staff_on', true, 'bool');
    setS('otp_fail_open', false, 'bool');   // the dev box can deliver nothing: hold instead of fail-open
    setS('otp_test_phones', '977' . TP . ',977' . APH);

    section('customer, test number, phone A');
    $csA = csrfOf('A', $BASE . '/');
    check('home page gives a CSRF token', strlen($csA) === 64);
    [$c, , $j] = http('A', 'POST', $BASE . '/api/otp.php', ['action' => 'request', 'phone' => TP, 'country' => 'NP', 'name' => 'OTP Http', 'purpose' => 'login'], $csA);
    $code = (string) ($j['data']['debugCode'] ?? '');
    check('request: a code is issued (no sender on the dev box -> sent false)', $c === 200 && $code !== '' && ($j['data']['sent'] ?? null) === false, json_encode($j['data'] ?? $j));
    check('  "continue without code" still offered', ($j['data']['canSkip'] ?? null) === true);
    $exp = (int) ($j['data']['expires'] ?? 0);
    check('  code expires in ~5 minutes (otp_expiry_min)', abs($exp - (time() + 300)) <= 5, (string) ($exp - time()));
    [$c, , $j] = http('A', 'POST', $BASE . '/api/otp.php', ['action' => 'verify', 'phone' => TP, 'country' => 'NP', 'code' => $code, 'name' => 'OTP Http', 'purpose' => 'login'], $csA);
    check('verify: signed in + verified', $c === 200 && ($j['data']['verified'] ?? false) === true, json_encode($j));
    $uid = (int) Database::scalar('SELECT id FROM users WHERE phone = :p', ['p' => TP], 0);
    check('  phone A registered in trusted_devices', (int) Database::scalar("SELECT COUNT(*) FROM trusted_devices WHERE subject='customer' AND subject_id = :i AND revoked_at IS NULL", ['i' => $uid]) === 1);

    [$c, , $j] = http('A', 'GET', $BASE . '/api/devices.php');
    check('my phones: one, marked this phone, no device id leaked', $c === 200 && count($j['data']['devices'] ?? []) === 1
        && ($j['data']['devices'][0]['current'] ?? false) === true && !str_contains(json_encode($j), 'device_hash'), json_encode($j['data'] ?? $j));

    http('A', 'POST', $BASE . '/api/otp.php', ['action' => 'logout'], $csA);
    clearLimits();
    $csA = csrfOf('A', $BASE . '/');
    [$c, , $j] = http('A', 'POST', $BASE . '/api/otp.php', ['action' => 'request', 'phone' => TP, 'country' => 'NP', 'name' => '', 'purpose' => 'login'], $csA);
    check('signed out, same phone, same number: in WITHOUT a code', $c === 200 && ($j['data']['trusted'] ?? false) === true
        && ($j['data']['verified'] ?? false) === true && !isset($j['data']['debugCode']), json_encode($j['data'] ?? $j));
    check('  the user payload is the account', (string) ($j['data']['user']['phone'] ?? '') === TP);

    section('customer, phone B (new phone) asks the code');
    clearLimits();
    $csB = csrfOf('B', $BASE . '/');
    [$c, , $j] = http('B', 'POST', $BASE . '/api/otp.php', ['action' => 'request', 'phone' => TP, 'country' => 'NP', 'name' => '', 'purpose' => 'login'], $csB);
    check('phone B: a code, not trusted', $c === 200 && empty($j['data']['trusted']) && !empty($j['data']['debugCode']), json_encode($j['data'] ?? $j));
    [$c, , $j] = http('B', 'GET', $BASE . '/api/devices.php');
    check('phone B (not verified) cannot list devices', $c === 401);

    section('customer, any other number: unchanged (master OFF)');
    clearLimits();
    [$c, , $j] = http('B', 'POST', $BASE . '/api/otp.php', ['action' => 'request', 'phone' => OTH, 'country' => 'NP', 'name' => 'Other', 'purpose' => 'login'], $csB);
    $oc = (string) ($j['data']['debugCode'] ?? '');
    check('other number: old path, old 10-minute expiry', $c === 200 && $oc !== '' && abs((int) ($j['data']['expires'] ?? 0) - (time() + OTP_EXPIRY_MINUTES * 60)) <= 5);
    [$c, , $j] = http('B', 'POST', $BASE . '/api/otp.php', ['action' => 'verify', 'phone' => OTH, 'country' => 'NP', 'code' => $oc, 'name' => 'Other', 'purpose' => 'login'], $csB);
    $oid = (int) Database::scalar('SELECT id FROM users WHERE phone = :p', ['p' => OTH], 0);
    check('  verify works, NO device registered', $c === 200 && (int) Database::scalar("SELECT COUNT(*) FROM trusted_devices WHERE subject='customer' AND subject_id = :i", ['i' => $oid]) === 0);

    section('customer removes phone A');
    clearLimits();
    $csA = csrfOf('A', $BASE . '/');
    [$c, , $j] = http('A', 'POST', $BASE . '/api/devices.php', ['action' => 'forget_this'], $csA);
    check('forget this phone', $c === 200 && (int) ($j['data']['removed'] ?? 0) === 1, json_encode($j));
    http('A', 'POST', $BASE . '/api/otp.php', ['action' => 'logout'], $csA);
    clearLimits();
    $csA = csrfOf('A', $BASE . '/');
    [$c, , $j] = http('A', 'POST', $BASE . '/api/otp.php', ['action' => 'request', 'phone' => TP, 'country' => 'NP', 'name' => '', 'purpose' => 'login'], $csA);
    check('  after removal the code is asked again', $c === 200 && empty($j['data']['trusted']) && !empty($j['data']['debugCode']));

    section('staff login page: new device -> code step');
    $agid = (int) Database::insert('admins', ['username' => AG, 'password_hash' => password_hash(PW, PASSWORD_DEFAULT), 'full_name' => 'OTP Http Agent',
        'role' => 'agent', 'phone' => '+977 ' . APH, 'is_active' => 1, 'must_change_pw' => 0]);
    clearLimits();
    $csS = csrfOf('S', $BASE . '/admin/login.php?classic=1');
    check('login page gives a CSRF token', strlen($csS) === 64);
    [$c, $body] = http('S', 'POST', $BASE . '/admin/login.php?classic=1', [CSRF_TOKEN_NAME => $csS, 'username' => AG, 'password' => PW, 'classic' => '1'], '', true);
    $held = (int) Database::scalar("SELECT COUNT(*) FROM audit_logs WHERE action = 'admin.newdevice.held' AND entity_id = :i", ['i' => (string) $agid], 0);
    check('password accepted, held: the code step shows', str_contains($body, 'aotp') || str_contains($body, 'admin_2fa_verify'), 'http ' . $c . ' ' . mb_substr(strip_tags($body), 0, 200));
    check('  audit says held for a new device', $held >= 1);
    [$c, $body] = http('S', 'GET', $BASE . '/admin/index.php');
    check('  nothing is open (the dashboard bounces)', $c === 302 || str_contains($body, 'login'), 'http ' . $c);
    [$c, $body] = http('S', 'GET', $BASE . '/admin/login.php');
    check('  coming back to the login page shows the code step again', str_contains($body, 'aotp'), mb_substr(strip_tags($body), 0, 160));

    section('admin page');
    $suid = (int) Database::insert('admins', ['username' => SU, 'password_hash' => password_hash(PW, PASSWORD_DEFAULT), 'full_name' => 'OTP Http Super',
        'role' => 'superadmin', 'phone' => '+91 9800000099', 'is_active' => 1, 'must_change_pw' => 0]);
    require_once INCLUDE_PATH . '/quickunlock.php';
    QuickUnlock::set($suid, 'pin', '482915');   // the compulsory PIN gate (pin-setup.php) is not what this test is about
    // the superadmin signs in on its own jar (not a test number -> no code step)
    clearLimits();
    $csX = csrfOf('X', $BASE . '/admin/login.php?classic=1');
    [$c] = http('X', 'POST', $BASE . '/admin/login.php?classic=1', [CSRF_TOKEN_NAME => $csX, 'username' => SU, 'password' => PW, 'classic' => '1'], '', true);
    check('superadmin (not a test number, OTP off) signs in as before', $c === 302, 'http ' . $c);
    [$c, $body] = http('X', 'GET', $BASE . '/admin/otp.php');
    check('OTP & AiSensy page opens', $c === 200 && str_contains($body, 'AiSensy API key') && str_contains($body, 'टेस्ट कोड'), 'http ' . $c);
    check('  the key itself is never on the page', !preg_match('/name="aisensy_api_key"[^>]*value="[^"]+"/', $body));
    [$c, $body] = http('X', 'GET', $BASE . '/admin/otp.php?tab=devices&who=customer&all=1');
    check('devices tab lists customer phones', $c === 200 && str_contains($body, 'OTP Http'), 'http ' . $c);
    [$c, $body] = http('X', 'GET', $BASE . '/admin/otp.php?tab=log');
    check('log tab opens and shows no code', $c === 200 && !str_contains($body, $code), 'http ' . $c);
    $csX = csrfOf('X', $BASE . '/admin/otp.php');
    [$c, $body] = http('X', 'POST', $BASE . '/admin/otp.php', [CSRF_TOKEN_NAME => $csX, 'act' => 'test', 'phone' => TP, 'cc' => 'NP', 'via' => 'order'], '', true);
    check('test code button answers with the per-channel table', $c === 200 && str_contains($body, 'Channel') && str_contains($body, 'AiSensy'), 'http ' . $c);
} finally {
    $cleanup();
    foreach ($saved as $k => $row) {
        if ($row === null) {
            Database::run('DELETE FROM settings WHERE skey = :k', ['k' => $k]);
        } else {
            Database::run('UPDATE settings SET svalue = :v WHERE skey = :k', ['v' => $row['svalue'], 'k' => $k]);
        }
    }
    foreach ([TP, OTH] as $p) {
        Database::run('DELETE FROM users WHERE phone = :p', ['p' => $p]);
    }
    foreach ($JARS as $f) { @unlink($f); }
}

echo "\n" . ($FAIL === 0 ? "\033[32mALL PASSED\033[0m" : "\033[31mFAILED: $FAIL\033[0m") . " ($PASS passed)\n";
exit($FAIL === 0 ? 0 : 1);
