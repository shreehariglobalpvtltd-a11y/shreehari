<?php
/**
 * =====================================================================
 *  ap26 (3 Dec 2026) — Parts 2 + 5 follow the sec1 "proven number" rule
 *
 *  A cookie session from api/otp.php action=quick (any mobile, no code)
 *  sits on the real account but never proved the number. sec1 made GET /me
 *  and /home hide what the account holds; the parallel Parts 2 + 5 missed it:
 *    GET  /me/loyalty            -> 0 points, base tier, NO history (no PNRs)
 *    GET  /me/referral           -> no account_ref_code
 *    GET  /me/orders, /me/orders/{no}, POST /orders -> 403 FORBIDDEN
 *    points in /quote + POST /bookings -> only for a proven session
 *  A bearer (signed in with the code) still sees everything: cb1 / mod1
 *  suites cover that side.
 *
 *  Needs a dev server on the *test* DB (argv[1] = base URL). Every switch
 *  and row it touches is put back (also from a shutdown function).
 *
 *     php -c .claude/php-dev.ini -d extension=php_sodium.dll tests/ap26-proven-session-test.php [base-url]
 * =====================================================================
 */
declare(strict_types=1);
if (PHP_SAPI !== 'cli') { http_response_code(403); exit('CLI only.'); }

require_once dirname(__DIR__) . '/includes/bootstrap.php';
if (!str_contains((string) DB_NAME, 'test') || (defined('APP_ENV') && APP_ENV === 'production')) {
    echo "SKIP: ap26-proven-session-test runs only on a *test* database outside production.\n";
    exit(0);
}
$BASE = rtrim($argv[1] ?? (getenv('SHG_V2_BASE') ?: APP_URL), '/');
if (preg_match('#shreehariglobal\.#i', $BASE) === 1) {
    echo "REFUSED: never run against the live site.\n";
    exit(1);
}
require_once INCLUDE_PATH . '/apiv2.php';
require_once INCLUDE_PATH . '/fare.php';

$PASS = 0; $FAIL = 0;
function check(string $l, bool $ok, string $extra = ''): void {
    global $PASS, $FAIL;
    if ($ok) { $PASS++; echo "  \033[32mPASS\033[0m  $l\n"; }
    else     { $FAIL++; echo "  \033[31mFAIL\033[0m  $l" . ($extra !== '' ? ' — ' . mb_substr($extra, 0, 500) : '') . "\n"; }
}
function section(string $s): void { echo "-- $s --\n"; }

const QP = '9812300079';   // customer whose number a stranger types into "quick"

$JAR = (string) tempnam(sys_get_temp_dir(), 'ap26jar');
/** @return array{0:int,1:string,2:?array} */
function http(string $method, string $url, mixed $body = null, array $hdr = []): array {
    global $JAR;
    $ch = curl_init($url);
    $h = array_merge(['Accept: application/json'], $hdr);
    $opt = [CURLOPT_RETURNTRANSFER => true, CURLOPT_TIMEOUT => 60, CURLOPT_NOPROXY => '*', CURLOPT_CUSTOMREQUEST => $method,
            CURLOPT_FOLLOWLOCATION => false, CURLOPT_COOKIEFILE => $JAR, CURLOPT_COOKIEJAR => $JAR];
    if ($body !== null) { $opt[CURLOPT_POSTFIELDS] = json_encode($body); $h[] = 'Content-Type: application/json'; }
    $opt[CURLOPT_HTTPHEADER] = $h;
    curl_setopt_array($ch, $opt);
    $raw = (string) curl_exec($ch);
    $code = (int) curl_getinfo($ch, CURLINFO_HTTP_CODE);
    curl_close($ch);
    return [$code, $raw, json_decode($raw, true)];
}
function v2(string $method, string $path, ?array $body = null, array $hdr = []): array {
    global $BASE;
    return http($method, $BASE . '/api/v2' . $path, $body, $hdr);
}
function errCode(?array $j): string { return (string) ($j['error']['code'] ?? ''); }
function setS(string $k, mixed $v): void { Settings::set($k, $v, 'bool', 'api_v2', false); Settings::flush(); }
function clearLimits(): void {
    Database::run("DELETE FROM rate_limits WHERE bucket LIKE 'v2\\_%' OR bucket LIKE 'otp\\_%' OR bucket IN ('login_quick')");
}

$KEYS = ['api_v2_on', 'api_v2_loyalty_on', 'modules_on', 'customer_otp_skip'];
$saved = [];
foreach ($KEYS as $k) { $saved[$k] = Database::fetch('SELECT * FROM settings WHERE skey = :k', ['k' => $k]); }
$cleanRows = static function (): void {
    $uid = (int) Database::scalar('SELECT id FROM users WHERE phone = :p', ['p' => QP], 0);
    if ($uid > 0) {
        foreach (['loyalty_transactions' => 'user_id = :i', 'customer_sessions' => 'user_id = :i',
                  'trusted_devices' => "subject = 'customer' AND subject_id = :i", 'login_events' => "subject = 'customer' AND subject_id = :i",
                  'api_tokens' => "subject_kind = 'customer' AND subject_id = :i", 'api_idempotency' => "subject_kind = 'customer' AND subject_id = :i"] as $t => $w) {
            try { Database::run("DELETE FROM $t WHERE $w", ['i' => $uid]); } catch (Throwable $e) {}
        }
        Database::run('DELETE FROM users WHERE id = :i', ['i' => $uid]);
    }
    try { Database::run('DELETE FROM otp_codes WHERE identifier = :p', ['p' => QP]); } catch (Throwable $e) {}
};
$restored = false;
$restore = static function () use (&$restored, $KEYS, $saved, $cleanRows, $JAR): void {
    if ($restored) { return; }
    $restored = true;
    foreach ($KEYS as $k) {
        Database::run('DELETE FROM settings WHERE skey = :k', ['k' => $k]);
        if ($saved[$k] !== null) { Database::insert('settings', $saved[$k]); }
    }
    Settings::flush();
    $cleanRows();
    clearLimits();
    @unlink($JAR);
};
register_shutdown_function($restore);
set_exception_handler(static function (Throwable $e) use ($restore): void {
    $restore();
    echo "\n  UNCAUGHT " . get_class($e) . ': ' . $e->getMessage() . "\n\nFAILED: 1 (uncaught)\n";
    exit(1);
});

echo "\n=== ap26 proven-session rule on Parts 2 + 5 ($BASE) ===\n\n";
$cleanRows();
clearLimits();

section('code: points are spent only by a proven session');
require_once dirname(__DIR__) . '/api/v2/h/p2_booking.php';
ApiV2::$carrier = 'cookie';
check('cookie session that never passed the code: not proven', v2_p2_proven(['kind' => 'customer', 'id' => 999999]) === false);
check('guest / staff subject: not proven', v2_p2_proven(null) === false && v2_p2_proven(['kind' => 'staff', 'id' => 1]) === false);
ApiV2::$carrier = 'bearer';
check('bearer (signed in with the code): proven', v2_p2_proven(['kind' => 'customer', 'id' => 999999]) === true);
ApiV2::$carrier = 'cookie';
$src = (string) file_get_contents(dirname(__DIR__) . '/api/v2/h/p2_booking.php');
check('quote AND booking both gate points on v2_p2_proven', substr_count($src, "Settings::getBool('api_v2_loyalty_on', false) && v2_p2_proven(") === 2);

section('setup: an account with points + history, a stranger opens a quick session on its number');
$uid = (int) Database::insert('users', ['phone' => QP, 'full_name' => 'Ap26 Owner', 'country_code' => '977', 'loyalty_points' => 640,
    'lifetime_points' => 2400, 'loyalty_tier' => 'gold', 'ref_code' => 'AP26REF', 'role' => 'customer', 'created_at' => date('Y-m-d H:i:s')]);
Database::insert('loyalty_transactions', ['user_id' => $uid, 'points' => 640, 'balance_after' => 640, 'reason' => 'ap26 test earn']);
setS('api_v2_on', true);
setS('api_v2_loyalty_on', true);
setS('modules_on', true);
setS('customer_otp_skip', true);
[, $page] = http('GET', $BASE . '/', null, ['Accept: text/html']);
$csrf = preg_match('/"csrf":"([a-f0-9]{64})"/', $page, $m) ? $m[1]
    : (preg_match('/name="' . preg_quote(CSRF_TOKEN_NAME, '/') . '" value="([a-f0-9]{64})"/', $page, $m) ? $m[1] : '');
check('CSRF token from the home page', $csrf !== '');
[$c, , $j] = http('POST', $BASE . '/api/otp.php', ['action' => 'quick', 'phone' => QP, 'country' => 'NP', 'name' => 'Someone Else'], ['X-CSRF-Token: ' . $csrf]);
check('quick sign-in on someone else\'s number: 200, not verified', $c === 200 && ($j['data']['verified'] ?? true) === false, "$c " . json_encode($j));
[$c, , $j] = v2('GET', '/me');
check('the session sits on the owner\'s account (so the gate is what protects it)', $c === 200 && (int) ($j['data']['id'] ?? 0) === $uid, "$c " . json_encode($j));

section('Part 2: /me/loyalty + /me/referral');
[$c, $raw, $j] = v2('GET', '/me/loyalty');
$d = $j['data'] ?? [];
check('/me/loyalty: 200 with verified false', $c === 200 && ($d['verified'] ?? true) === false, "$c $raw");
check('/me/loyalty: 0 points, 0 lifetime (owner has 640 / 2400)', ($d['points'] ?? -1) === 0 && ($d['lifetime_points'] ?? -1) === 0, json_encode($d));
check('/me/loyalty: empty history - no reason text, no PNR', ($d['history'] ?? null) === [] && !str_contains($raw, 'ap26 test earn'), $raw);
check('/me/loyalty: tier is the 0-point tier, not the owner\'s', ($d['tier']['name'] ?? '') === Fare::tierForPoints(0)['name'], json_encode($d['tier'] ?? null));
[$c, $raw, $j] = v2('GET', '/me/referral');
check('/me/referral: never the owner\'s ref code', !str_contains($raw, 'AP26REF') && (string) ($j['data']['account_ref_code'] ?? '') === '', "$c $raw");

section('Part 5: parcel orders need a proven session');
foreach (['GET /me/orders', 'GET /me/orders/PC-000000-AAAAA'] as $rk) {
    [$m0, $p0] = explode(' ', $rk, 2);
    [$c, , $j] = v2($m0, $p0);
    check("$rk: 403 FORBIDDEN", $c === 403 && errCode($j) === 'FORBIDDEN', "$c " . json_encode($j));
}
foreach (['POST /orders' => ['module' => 'parcel'], 'POST /me/orders/PC-000000-AAAAA/payment' => ['ref' => '123456789012'],
          'POST /me/orders/PC-000000-AAAAA/cancel-request' => ['reason' => 'x']] as $rk => $body) {
    [$m0, $p0] = explode(' ', $rk, 2);
    [$c, , $j] = v2($m0, $p0, $body, ['X-CSRF-Token: ' . $csrf, 'Idempotency-Key: ap26-' . substr(md5($rk), 0, 20)]);
    check("$rk: 403 FORBIDDEN (nothing written)", $c === 403 && errCode($j) === 'FORBIDDEN', "$c " . json_encode($j));
}
$orders = 0;
try { $orders = (int) Database::scalar('SELECT COUNT(*) FROM orders WHERE customer_user_id = :u', ['u' => $uid], 0); } catch (Throwable $e) {}
check('no order row for the account', $orders === 0, (string) $orders);

$restore();
echo "\n" . ($FAIL === 0 ? "\033[32mALL PASSED\033[0m" : "\033[31mFAILED: $FAIL\033[0m") . " ($PASS passed)\n";
exit($FAIL === 0 ? 0 : 1);
