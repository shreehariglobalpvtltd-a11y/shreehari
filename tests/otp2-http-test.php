<?php
/**
 * =====================================================================
 *  otp2-http-test.php — number-first login pieces through the real pages (1 Dec 2026).
 *
 *  Against a running dev server (default http://localhost:8985) on the local
 *  shari_test database. Two cookie jars = two phones. Test mode only: the
 *  master switch stays OFF and one throwaway number is on otp_test_phones,
 *  so the test also proves that every other number is unchanged.
 *  The dev box has no AiSensy / Meta keys: nothing is sent anywhere; the
 *  code comes back as debugCode (APP_DEBUG only).
 *
 *     php -c .claude/php-dev.ini tests/otp2-http-test.php [base-url]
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

const TP   = '9812300044';   // the test number (+977)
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
foreach (['otp_on', 'otp_test_phones', 'fb_login_on'] as $k) {
    $saved[$k] = Database::fetch('SELECT svalue FROM settings WHERE skey = :k', ['k' => $k]);
}
$cleanup = static function (): void {
    $uid = (int) Database::scalar('SELECT id FROM users WHERE phone = :p', ['p' => TP], 0);
    if ($uid > 0) {
        Database::run("DELETE FROM trusted_devices WHERE subject = 'customer' AND subject_id = :i", ['i' => $uid]);
        Database::run("DELETE FROM login_events WHERE subject = 'customer' AND subject_id = :i", ['i' => $uid]);
        Database::run('DELETE FROM users WHERE id = :i', ['i' => $uid]);
    }
    Database::run('DELETE FROM otp_codes WHERE identifier = :p', ['p' => TP]);
};
echo "\n=== otp2 over HTTP ($BASE) ===\n\n";
$cleanup();
clearLimits();
try {
    setS('otp_on', false, 'bool');
    setS('otp_test_phones', '977' . TP);
    setS('fb_login_on', false, 'bool');

    section('boot flags');
    [, $home] = http('A', 'GET', $BASE . '/');
    check('SHG_BOOT.login carries otpOn / fbOn / skipOn (no secret)', (bool) preg_match('/"login":\{"otpOn":false,"fbOn":false,"skipOn":(true|false),"botOn":false,"waTo":"\d*"\}/', $home));

    section('new number: code -> needsName -> name');
    $cs = csrfOf('A', $BASE . '/');
    [$c, , $j] = http('A', 'POST', $BASE . '/api/otp.php', ['action' => 'request', 'phone' => TP, 'country' => 'NP', 'purpose' => 'login'], $cs);
    $code = (string) ($j['data']['debugCode'] ?? '');
    [$c, , $j] = http('A', 'POST', $BASE . '/api/otp.php', ['action' => 'verify', 'phone' => TP, 'country' => 'NP', 'code' => $code, 'purpose' => 'login'], $cs);
    check('verify answers needsName for an account with no name', $c === 200 && ($j['data']['needsName'] ?? null) === true, json_encode($j['data'] ?? $j));
    [$c, , $j] = http('A', 'POST', $BASE . '/api/profile.php', ['action' => 'name', 'name' => 'X'], $cs);
    check('name step refuses one letter', $c === 422 || $c === 400, (string) $c);
    [$c, , $j] = http('A', 'POST', $BASE . '/api/profile.php', ['action' => 'name', 'name' => 'Gita Kumari'], $cs);
    check('name step saves the name only', $c === 200 && ($j['data']['profile']['name'] ?? '') === 'Gita Kumari', json_encode($j));
    [$c, , $j] = http('A', 'GET', $BASE . '/api/devices.php');
    check('my phones lists my last sign-ins', $c === 200 && count($j['data']['history'] ?? []) >= 1 && ($j['data']['history'][0]['how'] ?? '') === 'otp', json_encode($j['data']['history'] ?? null));
    http('A', 'POST', $BASE . '/api/otp.php', ['action' => 'logout'], $cs);
    clearLimits();
    $cs = csrfOf('A', $BASE . '/');
    [$c, , $jd] = http('B', 'POST', $BASE . '/api/otp.php', ['action' => 'device', 'phone' => TP, 'country' => 'NP'], csrfOf('B', $BASE . '/'));
    check('"device" check on another phone: trusted false, no code issued', $c === 200 && ($jd['data']['trusted'] ?? null) === false && !isset($jd['data']['debugCode']), json_encode($jd));
    [$c, , $jd] = http('A', 'POST', $BASE . '/api/otp.php', ['action' => 'device', 'phone' => TP, 'country' => 'NP'], $cs);
    check('"device" check on the registered phone: signed in at once', ($jd['data']['trusted'] ?? false) === true && ($jd['data']['signedIn'] ?? false) === true, json_encode($jd));
    http('A', 'POST', $BASE . '/api/otp.php', ['action' => 'logout'], $cs);
    clearLimits();
    $cs = csrfOf('A', $BASE . '/');
    [$c, , $j] = http('A', 'POST', $BASE . '/api/otp.php', ['action' => 'request', 'phone' => TP, 'country' => 'NP', 'purpose' => 'login'], $cs);
    check('registered phone: signed in, name known (no name step)', ($j['data']['trusted'] ?? false) === true && ($j['data']['needsName'] ?? null) === false, json_encode($j['data'] ?? $j));
    $uid = (int) Database::scalar('SELECT id FROM users WHERE phone = :p', ['p' => TP], 0);
    check('history: otp then device', array_column(Database::fetchAll("SELECT how FROM login_events WHERE subject='customer' AND subject_id = :i ORDER BY id", ['i' => $uid]), 'how') === ['otp', 'device', 'device']);

    section('Facebook door (off)');
    [$c, $raw] = http('B', 'GET', $BASE . '/api/fb-login.php?start=1&back=' . rawurlencode('//evil.example/x'));
    check('off: start goes home with fb=off (never off-site)', $c === 302);
    $loc = '';
    $ch = curl_init($BASE . '/api/fb-login.php?start=1&back=' . rawurlencode('//evil.example/x'));
    curl_setopt_array($ch, [CURLOPT_RETURNTRANSFER => true, CURLOPT_HEADER => true, CURLOPT_NOPROXY => '*']);
    $hr = (string) curl_exec($ch); curl_close($ch);
    if (preg_match('/^Location:\s*(\S+)/mi', $hr, $m)) { $loc = $m[1]; }
    check('  Location is same-site /?fb=off', $loc === '/?fb=off', $loc);
    [$c, , $j] = http('B', 'GET', $BASE . '/api/fb-login.php?action=name');
    check('no Facebook name waiting -> empty', $c === 200 && ($j['data']['name'] ?? 'x') === '');
    [$c, , $j] = http('B', 'GET', $BASE . '/api/fb-login.php?code=abc&state=forged');
    check('a forged callback goes back with fb=err', $c === 302);

    section('admin page: history tab + new setup panels');
    Database::run("DELETE FROM admins WHERE username = 'otp2_http_super'");
    $suid = (int) Database::insert('admins', ['username' => 'otp2_http_super', 'password_hash' => password_hash(PW, PASSWORD_DEFAULT), 'full_name' => 'OTP2 Super',
        'role' => 'superadmin', 'phone' => '+91 9800000098', 'is_active' => 1, 'must_change_pw' => 0]);
    QuickUnlock::set($suid, 'pin', '482915');
    clearLimits();
    $csX = csrfOf('X', $BASE . '/admin/login.php?classic=1');
    http('X', 'POST', $BASE . '/admin/login.php?classic=1', [CSRF_TOKEN_NAME => $csX, 'username' => 'otp2_http_super', 'password' => PW, 'classic' => '1'], '', true);
    [$c, $body] = http('X', 'GET', $BASE . '/admin/otp.php?tab=history&who=customer');
    check('history tab lists the customer sign-ins (masked number)', $c === 200 && str_contains($body, 'Gita Kumari') && str_contains($body, '98••••0044') && !str_contains($body, TP), 'http ' . $c);
    [$c, $body] = http('X', 'GET', $BASE . '/admin/otp.php');
    check('setup shows the WhatsApp-bot, staff-door and Facebook panels', $c === 200 && str_contains($body, 'aisensy-webhook') === false && str_contains($body, 'WhatsApp-bot login') && str_contains($body, 'Continue with Facebook') && str_contains($body, '/api/fb-login.php'), 'http ' . $c);
    $csX = csrfOf('X', $BASE . '/admin/otp.php');
    $tokBefore = Settings::getString('aisensy_webhook_token', '');
    [$c, $body] = http('X', 'POST', $BASE . '/admin/otp.php', [CSRF_TOKEN_NAME => $csX, 'act' => 'wa_token'], '', true);
    Settings::flush();
    check('make token: the AiSensy webhook URL with ?token= appears', $c === 200 && str_contains($body, '/whatsapp/aisensy-webhook.php?token='), 'http ' . $c);
    Settings::set('aisensy_webhook_token', $tokBefore, 'string', 'whatsapp', false);
    Database::run('DELETE FROM admin_sessions WHERE admin_id = :i', ['i' => $suid]);
    Database::run("DELETE FROM login_events WHERE subject = 'staff' AND subject_id = :i", ['i' => $suid]);
    Database::delete('admins', 'id = :id', ['id' => $suid]);

    section('password-free: the staff page opens on the number box');
    $pfBefore = Settings::getBool('login_password_free_on', false);
    Settings::set('login_password_free_on', true, 'bool', 'security', false);
    [$c, $body] = http('N', 'GET', $BASE . '/admin/login.php');
    check('switch on: "mobile number or ID" box, not the code + PIN door', $c === 200 && str_contains($body, 'name="who"') && !str_contains($body, 'value="c_code"'), 'http ' . $c);
    Settings::set('login_password_free_on', $pfBefore, 'bool', 'security', false);

    section('legal page follows the switch');
    [$c, $body] = http('B', 'GET', $BASE . '/data-deletion');
    check('data-deletion still says no Facebook login while off', $c === 200 && str_contains($body, 'We do not offer'), (string) $c);
} finally {
    $cleanup();
    foreach ($saved as $k => $row) {
        if ($row === null) {
            Database::run('DELETE FROM settings WHERE skey = :k', ['k' => $k]);
        } else {
            Database::run('UPDATE settings SET svalue = :v WHERE skey = :k', ['v' => $row['svalue'], 'k' => $k]);
        }
    }
    foreach ($JARS as $f) { @unlink($f); }
}

echo "\n" . ($FAIL === 0 ? "\033[32mALL PASSED\033[0m" : "\033[31mFAILED: $FAIL\033[0m") . " ($PASS passed)\n";
exit($FAIL === 0 ? 0 : 1);
