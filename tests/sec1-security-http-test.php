<?php
/**
 * =====================================================================
 *  sec1-security-http-test.php — Part 6 security fixes + new routes over HTTP
 *  (3 Dec 2026).
 *
 *    s  the 3 new routes answer 404 API_OFF while their switch is off
 *    g  regression: /api/v2/auth/otp/request obeys the site-wide OTP ceiling
 *       (otp_global_hourly_cap) like api/otp.php - it used to send past it
 *    n  regression: the staff door answers a number with NO account exactly like
 *       one with an account (same keys, same 60 s / hourly 429s)
 *    r  regression: superadmin / manager / accountant never get an app token
 *       from the OTP door, even with login_password_free_on
 *    t  POST /auth/admin/token: web password session -> WhatsApp code -> 15 min
 *       token (door admin2fa); wrong code refused; a bearer caller refused;
 *       switch OFF = the route 404s and the issued token stops working (refresh:
 *       401 ROLE_NOT_ALLOWED, not ACCOUNT_INACTIVE); a session that was not a
 *       password / PIN / pattern sign-in is refused before the passkey step too
 *    q  regression: an unproven "quick" session (api/otp.php name + mobile, no
 *       code) gets no points / tier / ref code / language from GET /me and no
 *       tickets of the number from GET /home
 *
 *  Needs a dev server on the *test* DB (argv[1] = base URL). Test numbers only
 *  (otp_test_phones) + APP_DEBUG debug_code; nothing is sent. Every switch and
 *  row it touches is put back (also from a shutdown function).
 *
 *     php -c .claude/php-dev.ini -d extension=php_sodium.dll tests/sec1-security-http-test.php http://localhost:9036
 * =====================================================================
 */
declare(strict_types=1);
if (PHP_SAPI !== 'cli') { http_response_code(403); exit('CLI only.'); }

require_once dirname(__DIR__) . '/includes/bootstrap.php';
if (!str_contains((string) DB_NAME, 'test') || (defined('APP_ENV') && APP_ENV === 'production')) {
    echo "SKIP: sec1-security-http-test runs only on a *test* database outside production.\n";
    exit(0);
}
$BASE = rtrim($argv[1] ?? (getenv('SHG_V2_BASE') ?: APP_URL), '/');
if (preg_match('#shreehariglobal\.#i', $BASE) === 1) {
    echo "REFUSED: never run against the live site.\n";
    exit(1);
}
require_once INCLUDE_PATH . '/quickunlock.php';
require_once INCLUDE_PATH . '/apiv2.php';
require_once INCLUDE_PATH . '/apitokens.php';

$PASS = 0; $FAIL = 0;
function check(string $l, bool $ok, string $extra = ''): void {
    global $PASS, $FAIL;
    if ($ok) { $PASS++; echo "  \033[32mPASS\033[0m  $l\n"; }
    else     { $FAIL++; echo "  \033[31mFAIL\033[0m  $l" . ($extra !== '' ? ' — ' . mb_substr($extra, 0, 500) : '') . "\n"; }
}
function section(string $s): void { echo "-- $s --\n"; }

const SP  = '9812300075';    // superadmin test number (+977)
const AG  = '9812300076';    // agent test number (+977)
const NO  = '9812300077';    // a number with no staff account
const QP  = '9812300078';    // customer for the quick-session check
const DEV = 'sec1-test-device-0001';
const PW  = 'Sec1-Test#2026';

$JARS = [];
function jar(string $n): string { global $JARS; return $JARS[$n] ??= (string) tempnam(sys_get_temp_dir(), 'sec1jar'); }
/** @return array{0:int,1:string,2:?array,3:string} */
function http(string $method, string $url, mixed $body = null, array $hdr = [], ?string $jarName = null, bool $form = false): array {
    $ch = curl_init($url);
    $h = array_merge(['Accept: application/json'], $hdr);
    $opt = [CURLOPT_RETURNTRANSFER => true, CURLOPT_TIMEOUT => 60, CURLOPT_NOPROXY => '*', CURLOPT_CUSTOMREQUEST => $method,
            CURLOPT_FOLLOWLOCATION => false, CURLOPT_HEADER => true];
    if ($jarName !== null) { $opt[CURLOPT_COOKIEFILE] = jar($jarName); $opt[CURLOPT_COOKIEJAR] = jar($jarName); }
    if ($body !== null) {
        if ($form) { $opt[CURLOPT_POSTFIELDS] = http_build_query((array) $body); }
        else { $opt[CURLOPT_POSTFIELDS] = json_encode($body); $h[] = 'Content-Type: application/json'; }
    }
    $opt[CURLOPT_HTTPHEADER] = $h;
    curl_setopt_array($ch, $opt);
    $raw = (string) curl_exec($ch);
    $code = (int) curl_getinfo($ch, CURLINFO_HTTP_CODE);
    $hs = (int) curl_getinfo($ch, CURLINFO_HEADER_SIZE);
    curl_close($ch);
    $bodyTxt = substr($raw, $hs);
    return [$code, $bodyTxt, json_decode($bodyTxt, true), substr($raw, 0, $hs)];
}
function v2(string $method, string $path, ?array $body = null, array $hdr = [], ?string $jar = null): array {
    global $BASE;
    return http($method, $BASE . '/api/v2' . $path, $body, $hdr, $jar);
}
function bearer(string $t): array { return ['Authorization: Bearer ' . $t, 'X-SHG-Device: ' . DEV]; }
function errCode(?array $j): string { return (string) ($j['error']['code'] ?? ''); }
function setS(string $k, mixed $v, string $t = 'bool'): void { Settings::set($k, $v, $t, 'api_v2', false); Settings::flush(); }
function clearLimits(): void {
    Database::run("DELETE FROM rate_limits WHERE bucket LIKE 'v2\\_%' OR bucket LIKE 'otp\\_%' OR bucket LIKE 'agent\\_otp%'
        OR bucket IN ('login_quick', 'admin_login', 'code_login_enter', 'quick_unlock', 'code_login_try')");
}
function csrfOf(string $jarName, string $url): string {
    [, $body] = http('GET', $url, null, ['Accept: text/html'], $jarName);
    if (preg_match('/"csrf":"([a-f0-9]{64})"/', $body, $m)) { return $m[1]; }
    if (preg_match('/name="' . preg_quote(CSRF_TOKEN_NAME, '/') . '" value="([a-f0-9]{64})"/', $body, $m)) { return $m[1]; }
    return '';
}

$KEYS = ['api_v2_on', 'api_v2_auth_on', 'api_v2_home_on', 'api_v2_admin_bearer_on', 'ai_agent_on', 'api_v2_monitor_on', 'wa_campaign_on',
         'otp_test_phones', 'otp_global_hourly_cap', 'login_password_free_on', 'customer_otp_skip',
         // AI keys are blanked for the assistant check (tests never call a provider) and put back exactly
         'gemini_api_key', 'openai_api_key', 'anthropic_api_key'];
$saved = [];
foreach ($KEYS as $k) { $saved[$k] = Database::fetch('SELECT * FROM settings WHERE skey = :k', ['k' => $k]); }
$legSaved = null;   // a booking leg moved to tomorrow for the /home check
$users = ['sec1_super', 'sec1_agent'];
$cleanRows = static function () use ($users): void {
    foreach (Database::fetchAll('SELECT id FROM admins WHERE username IN (:a, :b)', ['a' => $users[0], 'b' => $users[1]]) as $r) {
        $i = (int) $r['id'];
        foreach (['trusted_devices' => "subject = 'staff' AND subject_id = :i", 'login_events' => "subject = 'staff' AND subject_id = :i",
                  'api_tokens' => "subject_kind = 'staff' AND subject_id = :i", 'admin_sessions' => 'admin_id = :i', 'api_handoffs' => 'admin_id = :i',
                  'quick_unlock' => 'admin_id = :i', 'audit_logs' => "entity_type = 'admin' AND entity_id = CAST(:i AS CHAR)"] as $t => $w) {
            try { Database::run("DELETE FROM $t WHERE $w", ['i' => $i]); } catch (Throwable $e) {}
        }
        Database::run('DELETE FROM admins WHERE id = :i', ['i' => $i]);
    }
    foreach ([QP] as $ph) {
        $uid = (int) Database::scalar('SELECT id FROM users WHERE phone = :p', ['p' => $ph], 0);
        if ($uid > 0) {
            foreach (['trusted_devices' => "subject = 'customer' AND subject_id = :i", 'login_events' => "subject = 'customer' AND subject_id = :i",
                      'api_tokens' => "subject_kind = 'customer' AND subject_id = :i", 'customer_sessions' => 'user_id = :i'] as $t => $w) {
                try { Database::run("DELETE FROM $t WHERE $w", ['i' => $uid]); } catch (Throwable $e) {}
            }
            Database::run('DELETE FROM users WHERE id = :i', ['i' => $uid]);
        }
    }
    try { Database::run("DELETE FROM admin_login_events WHERE username IN (:a, :b)", ['a' => $users[0], 'b' => $users[1]]); } catch (Throwable $e) {}
    Database::run('DELETE FROM otp_codes WHERE identifier IN (:a, :b, :c, :d, :e, :f)',
        ['a' => 'agent:977' . SP, 'b' => 'agent:977' . AG, 'c' => 'agent:977' . NO, 'd' => QP, 'e' => 'agent:' . SP, 'f' => 'agent:' . AG]);
    Database::run("DELETE FROM otp_codes WHERE identifier LIKE 'v2admin:%'");
};
$restored = false;
$restore = static function () use (&$restored, $KEYS, $saved, $cleanRows, &$legSaved): void {
    if ($restored) { return; }
    $restored = true;
    foreach ($KEYS as $k) {
        Database::run('DELETE FROM settings WHERE skey = :k', ['k' => $k]);
        if ($saved[$k] !== null) { Database::insert('settings', $saved[$k]); }
    }
    Settings::flush();
    if ($legSaved !== null) {
        Database::run('UPDATE booking_legs SET travel_date = :d WHERE id = :i', ['d' => $legSaved['travel_date'], 'i' => $legSaved['id']]);
        Database::run('UPDATE bookings SET user_id = :u, updated_at = :t WHERE id = :i', ['u' => $legSaved['user_id'], 't' => $legSaved['updated_at'], 'i' => $legSaved['booking_id']]);
    }
    $cleanRows();
    clearLimits();
    Database::run("DELETE FROM rate_limits WHERE bucket IN ('otp_send_global_h', 'otp_send_global_d', 'ai_assist_day', 'ai_assist_all')");
};
register_shutdown_function($restore);
set_exception_handler(static function (Throwable $e) use ($restore): void {
    $restore();
    echo "\n  UNCAUGHT " . get_class($e) . ': ' . $e->getMessage() . "\n" . $e->getTraceAsString() . "\n\nFAILED: 1 (uncaught)\n";
    exit(1);
});

echo "\n=== sec1 security + Part 6 routes over HTTP ($BASE) ===\n\n";
[$c] = http('GET', $BASE . '/api/csrf.php');
if ($c === 0) { echo "  dev server not reachable at $BASE\n"; exit(1); }
$cleanRows();
clearLimits();
Database::run("DELETE FROM rate_limits WHERE bucket IN ('otp_send_global_h', 'otp_send_global_d')");
setS('api_v2_on', true);
setS('api_v2_auth_on', true);
setS('otp_test_phones', '977' . SP . ',977' . AG . ',977' . NO . ',977' . QP, 'string');

/* ---------------- s ---------------- */
section('s: new routes are off by default');
foreach (['api_v2_admin_bearer_on', 'ai_agent_on', 'api_v2_monitor_on'] as $k) { setS($k, false); }
foreach (['POST /auth/admin/token', 'POST /assistant', 'GET /admin/monitor'] as $rk) {
    [$m, $p] = explode(' ', $rk);
    [$c, , $j] = v2($m, $p, $m === 'POST' ? [] : null);
    check("OFF: $rk -> 404 API_OFF", $c === 404 && errCode($j) === 'API_OFF', "$c " . json_encode($j));
}

/* ---------------- g ---------------- */
section('g: v2 OTP request obeys the site-wide ceiling');
setS('otp_global_hourly_cap', 1, 'int');
[$c, , $j] = v2('POST', '/auth/otp/request', ['mobile' => QP, 'country' => '977', 'door' => 'customer']);
check('first code under the ceiling: 200 + a code (this server never delivers it)', $c === 200 && strlen((string) ($j['data']['debug_code'] ?? '')) === 6, json_encode($j));
[$c, , $j] = v2('POST', '/auth/otp/request', ['mobile' => NO, 'country' => '977', 'door' => 'customer']);
check('ceiling reached (cap 1): 503 OTP_UNAVAILABLE for the next number', $c === 503 && errCode($j) === 'OTP_UNAVAILABLE', "$c " . json_encode($j));
[$c, , $j] = v2('POST', '/auth/otp/request', ['mobile' => NO, 'country' => '977', 'door' => 'staff']);
check('… on the staff door too', $c === 503 && errCode($j) === 'OTP_UNAVAILABLE', "$c " . json_encode($j));
Database::run("DELETE FROM rate_limits WHERE bucket IN ('otp_send_global_h', 'otp_send_global_d')");
setS('otp_global_hourly_cap', 150, 'int');
clearLimits();

/* ---------------- n ---------------- */
section('n: staff door does not tell who is on the team');
$agId = (int) Database::insert('admins', ['username' => 'sec1_agent', 'password_hash' => password_hash(PW, PASSWORD_DEFAULT), 'full_name' => 'Sec1 Agent',
    'role' => 'agent', 'phone' => '+977 ' . AG, 'is_active' => 1, 'must_change_pw' => 0]);
[$c1, , $j1] = v2('POST', '/auth/otp/request', ['mobile' => AG, 'country' => '977', 'door' => 'staff']);
[$c2, , $j2] = v2('POST', '/auth/otp/request', ['mobile' => NO, 'country' => '977', 'door' => 'staff']);
$k1 = array_keys(array_diff_key($j1['data'] ?? [], ['debug_code' => 1]));
$k2 = array_keys($j2['data'] ?? []);
sort($k1); sort($k2);
check('account / no account: both 200 with the same keys', $c1 === 200 && $c2 === 200 && $k1 === $k2, json_encode($j1) . ' | ' . json_encode($j2));
require_once INCLUDE_PATH . '/otpservice.php';
check('no-account answer looks like a delivered code (sent, first channel of the order)', ($j2['data']['sent'] ?? false) === true
    && ($j2['data']['channel'] ?? '') === (string) (OtpService::order()[0] ?? 'whatsapp'), json_encode($j2));
[$c1] = v2('POST', '/auth/otp/request', ['mobile' => AG, 'country' => '977', 'door' => 'staff']);
[$c2, , $j2] = v2('POST', '/auth/otp/request', ['mobile' => NO, 'country' => '977', 'door' => 'staff']);
check('asking again at once: both 429 (the no-account number too)', $c1 === 429 && $c2 === 429 && errCode($j2) === 'RATE_LIMITED', "$c1 / $c2");
clearLimits();

/* ---------------- r ---------------- */
section('r: office roles never get a token from the OTP door');
setS('login_password_free_on', true);
$spId = (int) Database::insert('admins', ['username' => 'sec1_super', 'password_hash' => password_hash(PW, PASSWORD_DEFAULT), 'full_name' => 'Sec1 Super',
    'role' => 'superadmin', 'permissions' => json_encode([]), 'phone' => '+977 ' . SP, 'is_active' => 1, 'must_change_pw' => 0]);
check('password-free on: superadmin IS an OTP-door role (why the check is needed)', in_array('superadmin', Auth::otpDoorRoles(), true));
[$c, , $j] = v2('POST', '/auth/otp/request', ['mobile' => SP, 'country' => '977', 'door' => 'staff']);
$code = (string) ($j['data']['debug_code'] ?? '');
[$c, , $j] = v2('POST', '/auth/otp/verify', ['mobile' => SP, 'country' => '977', 'door' => 'staff', 'code' => $code], ['X-SHG-Device: ' . DEV]);
check('superadmin verify on the OTP door: 403 ROLE_NOT_ALLOWED, no tokens', $code !== '' && $c === 403 && errCode($j) === 'ROLE_NOT_ALLOWED' && !isset($j['data']['tokens']), "$c " . json_encode($j));
check('no api_tokens row for the superadmin', !Database::exists("SELECT 1 FROM api_tokens WHERE subject_kind = 'staff' AND subject_id = :i", ['i' => $spId]));
setS('login_password_free_on', false);
clearLimits();

/* ---------------- t ---------------- */
section('t: office token after a second step');
QuickUnlock::set($spId, 'pin', '615273');
$lp = csrfOf('S', $BASE . '/admin/login.php?classic=1&other=1');
[$c, , , $hd] = http('POST', $BASE . '/admin/login.php', [CSRF_TOKEN_NAME => $lp, 'classic' => '1', 'username' => 'sec1_super', 'password' => PW],
    ['Accept: text/html'], 'S', true);
check('superadmin signs in on the web with the password (302)', $c === 302, "$c " . substr($hd, 0, 300));
$cs = csrfOf('S', $BASE . '/');
check('CSRF token of the signed-in session read', strlen($cs) === 64);
[$c, , $j] = v2('POST', '/auth/admin/token', [], ['X-CSRF-Token: ' . $cs], 'S');
check('switch still OFF: 404', $c === 404 && errCode($j) === 'API_OFF');
setS('api_v2_admin_bearer_on', true);
[$c, , $j] = v2('GET', '/me', null, [], 'S');
check('cookie /me = the superadmin', $c === 200 && ($j['data']['id'] ?? 0) === $spId && ($j['data']['carrier'] ?? '') === 'cookie', "$c " . json_encode($j));
[$c, , $j] = v2('POST', '/auth/admin/token', [], [], 'S');
check('cookie write without CSRF header: 419', $c === 419);
[$c, , $j] = v2('POST', '/auth/admin/token', [], ['X-CSRF-Token: ' . $cs], 'S');
$code = (string) ($j['data']['debug_code'] ?? '');
check('step 1: a WhatsApp code to the account number (masked)', $c === 200 && ($j['data']['step'] ?? '') === 'code' && strlen($code) === 6
    && !str_contains((string) ($j['data']['to'] ?? ''), SP), "$c " . json_encode($j));
[$c, , $j] = v2('POST', '/auth/admin/token', ['code' => $code === '000000' ? '111111' : '000000'], ['X-CSRF-Token: ' . $cs, 'X-SHG-Device: ' . DEV], 'S');
check('wrong code: 422 OTP_INVALID, no token', $c === 422 && errCode($j) === 'OTP_INVALID' && !isset($j['data']['tokens']), "$c " . json_encode($j));
[$c, , $j] = v2('POST', '/auth/admin/token', ['code' => $code], ['X-CSRF-Token: ' . $cs, 'X-SHG-Device: ' . DEV], 'S');
$t = $j['data']['tokens'] ?? [];
check('right code: token pair, access 900 s, refresh 43200 s', $c === 200 && ($t['expires_in'] ?? 0) === 900 && ($t['refresh_expires_in'] ?? 0) === 43200
    && preg_match('/^[a-f0-9]{48}$/', (string) ($t['access_token'] ?? '')) === 1, "$c " . json_encode($j));
$row = Database::fetch("SELECT * FROM api_tokens WHERE subject_kind = 'staff' AND subject_id = :i ORDER BY id DESC LIMIT 1", ['i' => $spId]);
check('stored door admin2fa, access expires in ~15 min', $row !== null && $row['door'] === 'admin2fa'
    && abs(strtotime((string) $row['access_expires_at']) - time() - 900) < 30, json_encode($row));
check('audit api.admin_token written', Database::exists("SELECT 1 FROM audit_logs WHERE action = 'api.admin_token' AND entity_id = :i", ['i' => (string) $spId]));
[$c, , $j] = v2('GET', '/me', null, bearer((string) ($t['access_token'] ?? '')));
check('bearer /me = superadmin, carrier bearer', $c === 200 && ($j['data']['role'] ?? '') === 'superadmin' && ($j['data']['carrier'] ?? '') === 'bearer', "$c " . json_encode($j));
[$c, , $j] = v2('POST', '/auth/admin/token', [], bearer((string) ($t['access_token'] ?? '')));
check('a bearer caller cannot mint another office token (400)', $c === 400 && errCode($j) === 'BAD_REQUEST', "$c " . json_encode($j));
[$c, , $j] = v2('POST', '/auth/refresh', ['refresh_token' => (string) ($t['refresh_token'] ?? '')]);
$t2 = $j['data']['tokens'] ?? [];
check('refresh keeps the 15 min access life', $c === 200 && ($t2['expires_in'] ?? 0) === 900 && !isset($t2['door']), "$c " . json_encode($j));
section('t: a web session opened by a WhatsApp code alone is not enough');
clearLimits();
setS('login_password_free_on', true);
$cw = csrfOf('O', $BASE . '/');
[$c, , $j] = v2('POST', '/auth/otp/request', ['mobile' => SP, 'country' => '977', 'door' => 'staff', 'mode' => 'cookie'], ['X-CSRF-Token: ' . $cw], 'O');
clearLimits();
$known = Auth::issueOtp('agent:977' . SP, 'login', 'whatsapp', 5);
[$c, , $j] = v2('POST', '/auth/otp/verify', ['mobile' => SP, 'country' => '977', 'door' => 'staff', 'mode' => 'cookie', 'code' => (string) ($known['code'] ?? '')],
    ['X-CSRF-Token: ' . $cw], 'O');
[$c2, , $j2] = v2('GET', '/me', null, [], 'O');
check('OTP-only web session for the superadmin is open', $c2 === 200 && ($j2['data']['id'] ?? 0) === $spId, "$c " . json_encode($j) . " | $c2 " . json_encode($j2));
$cw = csrfOf('O', $BASE . '/');
[$c, , $j] = v2('POST', '/auth/admin/token', [], ['X-CSRF-Token: ' . $cw], 'O');
check('… asking for an office token from it: 403 ADMIN_2FA_REQUIRED (no code sent)', $c === 403 && errCode($j) === 'ADMIN_2FA_REQUIRED', "$c " . json_encode($j));
Database::run("DELETE FROM audit_logs WHERE action = 'api.admin_token.refused' AND entity_id = :i", ['i' => (string) $spId]);
[$c, , $j] = v2('POST', '/auth/admin/token', ['passkey' => ['id' => 'x', 'clientDataJSON' => 'x', 'authenticatorData' => 'x', 'signature' => 'x']], ['X-CSRF-Token: ' . $cw], 'O');
check('… a passkey from that session: refused BEFORE the passkey is even checked (403 ADMIN_2FA_REQUIRED)', $c === 403 && errCode($j) === 'ADMIN_2FA_REQUIRED'
    && str_contains((string) ($j['error']['msg_en'] ?? ''), 'password, PIN or pattern'), "$c " . json_encode($j));
$why = (string) Database::scalar("SELECT new_value FROM audit_logs WHERE action = 'api.admin_token.refused' AND entity_id = :i ORDER BY id DESC LIMIT 1", ['i' => (string) $spId], '');
check('… audit says the first sign-in was not a password / PIN / pattern', str_contains($why, 'first sign-in'), $why);
setS('login_password_free_on', false);
clearLimits();

setS('api_v2_admin_bearer_on', false);
[$c, , $j] = v2('GET', '/me', null, bearer((string) ($t2['access_token'] ?? '')));
check('switch OFF: the office token stops working at once (403 ROLE_NOT_ALLOWED)', $c === 403 && errCode($j) === 'ROLE_NOT_ALLOWED', "$c " . json_encode($j));
[$c, , $j] = v2('POST', '/auth/refresh', ['refresh_token' => (string) ($t2['refresh_token'] ?? '')]);
check('switch OFF: refresh refused too - 401 ROLE_NOT_ALLOWED (the account is fine)', $c === 401 && errCode($j) === 'ROLE_NOT_ALLOWED', "$c " . json_encode($j));
$rr = (string) Database::scalar("SELECT revoke_reason FROM api_tokens WHERE subject_kind = 'staff' AND subject_id = :i AND revoked_at IS NOT NULL ORDER BY revoked_at DESC, id DESC LIMIT 1", ['i' => $spId], '');
check('… token revoked as "office tokens switched off", not "account inactive"', $rr === 'office tokens switched off', $rr);
clearLimits();

/* ---------------- q ---------------- */
section('q: unproven quick session leaks nothing');
$uid = (int) Database::insert('users', ['phone' => QP, 'full_name' => 'Sec1 Quick', 'country_code' => '977', 'loyalty_points' => 777,
    'loyalty_tier' => 'gold', 'ref_code' => 'SEC1REF', 'preferred_lang' => 'ne', 'role' => 'customer', 'created_at' => date('Y-m-d H:i:s')]);
setS('customer_otp_skip', true);
$cq = csrfOf('Q', $BASE . '/');
[$c, , $j] = http('POST', $BASE . '/api/otp.php', ['action' => 'quick', 'phone' => QP, 'country' => 'NP', 'name' => 'Someone Else'], ['X-CSRF-Token: ' . $cq], 'Q');
check('quick sign-in for a number someone else owns: 200, not verified', $c === 200 && ($j['data']['verified'] ?? true) === false, "$c " . json_encode($j));
[$c, , $j] = v2('GET', '/me', null, [], 'Q');
$pf = $j['data']['profile'] ?? [];
check('/me: same account, verified false', $c === 200 && ($j['data']['id'] ?? 0) === $uid && ($pf['verified'] ?? true) === false, "$c " . json_encode($j));
check('/me: no points / tier / ref code / language of the owner', ($pf['points'] ?? -1) === 0 && ($pf['tier'] ?? 'x') === '' && ($pf['ref_code'] ?? 'x') === ''
    && ($pf['lang'] ?? 'x') === '', json_encode($pf));
$b = Database::fetch("SELECT b.id, b.pnr, bl.id AS leg_id, bl.travel_date FROM bookings b JOIN booking_legs bl ON bl.booking_id = b.id
    WHERE b.status IN ('pending','confirmed') ORDER BY b.id DESC LIMIT 1");
if ($b === null) {
    check('(no booking in the test DB - /home check skipped)', true);
} else {
    $origUser = Database::fetch('SELECT user_id, updated_at FROM bookings WHERE id = :i', ['i' => (int) $b['id']]);
    $legSaved = ['id' => (int) $b['leg_id'], 'travel_date' => (string) $b['travel_date'], 'booking_id' => (int) $b['id'],
        'user_id' => $origUser['user_id'], 'updated_at' => (string) $origUser['updated_at']];
    Database::run('UPDATE booking_legs SET travel_date = :d WHERE id = :i', ['d' => date('Y-m-d', strtotime('+1 day')), 'i' => (int) $b['leg_id']]);
    Database::run('UPDATE bookings SET user_id = :u WHERE id = :i', ['u' => $uid, 'i' => (int) $b['id']]);
    setS('api_v2_home_on', true);
    [$c, , $j] = v2('GET', '/home', null, [], 'Q');
    $pnrs = array_column($j['data']['my_tickets'] ?? [], 'pnr');
    check('/home: the account\'s ticket is NOT shown to the unproven session', $c === 200 && !in_array((string) $b['pnr'], $pnrs, true)
        && ($j['data']['next_departure'] ?? null) === null, "$c " . json_encode($j['data'] ?? $j));
}

/* ---------------- u ---------------- */
section('u: assistant + monitor routes with the switch ON');
require_once INCLUDE_PATH . '/aibrain.php';
// every AI key blanked for this check (rows put back exactly by $restore): the success path is really run, no provider called
foreach (AiBrain::PROVIDERS as $cfg) { Database::run("UPDATE settings SET svalue = '' WHERE skey = :k", ['k' => $cfg['key']]); }
Settings::flush();
$keyed = array_filter(array_keys(AiBrain::PROVIDERS), static fn(string $p): bool => AiBrain::key($p) !== '');
check('AI keys blanked for the test (no provider can be called)', $keyed === [], implode(',', $keyed));
setS('ai_agent_on', true);
Database::run("DELETE FROM rate_limits WHERE bucket IN ('ai_assist_day', 'ai_assist_all')");
$cq = csrfOf('Q', $BASE . '/');
if ($keyed !== []) {
    echo "  SKIP  an AI key is still set: the live assistant call is not made (tests never call a provider)
";
} else {
    [$c, , $j] = v2('POST', '/assistant', ['question' => 'मेरो बस कहिले?'], ['X-CSRF-Token: ' . $cq], 'Q');
    check('ON: customer asks -> 200, role customer, plain answer (no model on this server)', $c === 200 && ($j['data']['role'] ?? '') === 'customer'
        && ($j['data']['ai'] ?? true) === false && str_contains((string) ($j['data']['answer'] ?? ''), 'सहायक'), "$c " . json_encode($j));
}
[$c, , $j] = v2('POST', '/assistant', ['question' => ''], ['X-CSRF-Token: ' . $cq], 'Q');
check('ON: empty question -> 422 VALIDATION', $c === 422 && errCode($j) === 'VALIDATION', "$c " . json_encode($j));
[$c, , $j] = v2('POST', '/assistant', ['question' => 'x']);
check('ON: no sign-in -> 401', $c === 401, "$c " . json_encode($j));
setS('ai_agent_on', false);
Database::run("DELETE FROM rate_limits WHERE bucket IN ('ai_assist_day', 'ai_assist_all')");
setS('api_v2_monitor_on', true);
[$c, , $j] = v2('GET', '/admin/monitor', null, [], 'S');
check('ON: superadmin cookie -> 200 with window + stats + incidents', $c === 200 && isset($j['data']['window']['window_min'], $j['data']['stats']['total'])
    && is_array($j['data']['incidents'] ?? null), "$c " . json_encode($j));
[$c, , $j] = v2('GET', '/admin/monitor', null, [], 'Q');
check('ON: a customer session gets nothing (401 / 403)', in_array($c, [401, 403], true) && !isset($j['data']), "$c " . json_encode($j));
setS('api_v2_monitor_on', false);

$restore();
echo "\nPASSED: $PASS  FAILED: $FAIL\n";
exit($FAIL === 0 ? 0 : 1);
