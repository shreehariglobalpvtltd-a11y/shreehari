<?php
/**
 * =====================================================================
 *  av1-api-v2-test.php — /api/v2 Part 1 over real HTTP (2 Dec 2026, Session A).
 *
 *  Against a dev server on the local shari_test DB (default APP_URL; Session A's
 *  worktree pins it to http://localhost:9011, preview "shg-a"). Test numbers only (otp_test_phones), APP_DEBUG gives the code
 *  back as debug_code; nothing is sent anywhere. Every switch it touches is put back.
 *
 *    c  switch OFF = 404 API_OFF on every path; ON = envelopes; /seats == /api/seats.php
 *    d  customer + staff sign-in (token and cookie, pick, PIN on a trusted phone),
 *       same account both ways, refresh rotation + reuse = revoked, removed device = 401,
 *       temporary password = no staff power, CSRF on cookie writes
 *    e  /home by role: an agent never gets a company figure; /admin/today = 403 for an agent;
 *       HomeFeed::office() equals the admin dashboard SQL for the same day
 *    f  /driver/me == api/driver.php?action=me (same data), driver token reused unchanged
 *
 *     php -c .claude/php-dev.ini tests/av1-api-v2-test.php [base-url]
 * =====================================================================
 */
declare(strict_types=1);
if (PHP_SAPI !== 'cli') { http_response_code(403); exit('CLI only.'); }

require_once dirname(__DIR__) . '/includes/bootstrap.php';
// argv[1], else SHG_V2_BASE, else APP_URL (config.local.php pins it to this tree's dev server)
$BASE = rtrim($argv[1] ?? (getenv('SHG_V2_BASE') ?: APP_URL), '/');
require_once INCLUDE_PATH . '/quickunlock.php';
require_once INCLUDE_PATH . '/driverauth.php';
require_once INCLUDE_PATH . '/apiv2.php';
require_once INCLUDE_PATH . '/homefeed.php';

set_exception_handler(static function (Throwable $e): void {
    echo "\n  UNCAUGHT " . get_class($e) . ': ' . $e->getMessage() . "\n" . $e->getTraceAsString() . "\n\nFAILED: 1 (uncaught)\n";
    exit(1);
});
$PASS = 0; $FAIL = 0;
function check(string $l, bool $ok, string $extra = ''): void {
    global $PASS, $FAIL;
    if ($ok) { $PASS++; echo "  \033[32mPASS\033[0m  $l\n"; }
    else     { $FAIL++; echo "  \033[31mFAIL\033[0m  $l" . ($extra !== '' ? ' — ' . mb_substr($extra, 0, 500) : '') . "\n"; }
}
function section(string $s): void { echo "-- $s --\n"; }

const CP  = '9812300071';           // customer test number (+977)
const AP  = '9812300072';           // staff test number (+977): an agent AND a counter on it
const DEV = 'av1-test-device-0001'; // X-SHG-Device of the "app"
const PW  = 'Av1-Test#2026';

$JARS = [];
function jar(string $n): string { global $JARS; return $JARS[$n] ??= (string) tempnam(sys_get_temp_dir(), 'av1jar'); }
/** @return array{0:int,1:string,2:?array,3:string} */
function http(string $method, string $url, ?array $body = null, array $hdr = [], ?string $jarName = null): array {
    $ch = curl_init($url);
    $h = array_merge(['Accept: application/json'], $hdr);
    $opt = [CURLOPT_RETURNTRANSFER => true, CURLOPT_TIMEOUT => 60, CURLOPT_NOPROXY => '*', CURLOPT_CUSTOMREQUEST => $method,
            CURLOPT_FOLLOWLOCATION => false, CURLOPT_HEADER => true];
    if ($jarName !== null) { $opt[CURLOPT_COOKIEFILE] = jar($jarName); $opt[CURLOPT_COOKIEJAR] = jar($jarName); }
    if ($body !== null) { $opt[CURLOPT_POSTFIELDS] = json_encode($body); $h[] = 'Content-Type: application/json'; }
    $opt[CURLOPT_HTTPHEADER] = $h;
    curl_setopt_array($ch, $opt);
    $raw = (string) curl_exec($ch);
    $code = (int) curl_getinfo($ch, CURLINFO_HTTP_CODE);
    $hs = (int) curl_getinfo($ch, CURLINFO_HEADER_SIZE);
    curl_close($ch);
    $head = substr($raw, 0, $hs); $bodyTxt = substr($raw, $hs);
    return [$code, $bodyTxt, json_decode($bodyTxt, true), $head];
}
function v2(string $method, string $path, ?array $body = null, array $hdr = [], ?string $jar = null): array {
    global $BASE;
    return http($method, $BASE . '/api/v2' . $path, $body, $hdr, $jar);
}
function bearer(string $t): array { return ['Authorization: Bearer ' . $t, 'X-SHG-Device: ' . DEV]; }
function errCode(?array $j): string { return (string) ($j['error']['code'] ?? ''); }
function setS(string $k, mixed $v, string $t = 'bool'): void { Settings::set($k, $v, $t, 'general', false); Settings::flush(); }
function clearLimits(): void {
    Database::run("DELETE FROM rate_limits WHERE bucket LIKE 'v2\\_%' OR bucket LIKE 'otp\\_%' OR bucket LIKE 'agent\\_otp%' OR bucket = 'quick_unlock'");
}
function csrfOf(string $jarName, string $url): string {
    [, $body] = http('GET', $url, null, ['Accept: text/html'], $jarName);
    if (preg_match('/"csrf":"([a-f0-9]{64})"/', $body, $m)) { return $m[1]; }
    if (preg_match('/name="' . preg_quote(CSRF_TOKEN_NAME, '/') . '" value="([a-f0-9]{64})"/', $body, $m)) { return $m[1]; }
    return '';
}

$KEYS = ['api_v2_on', 'api_v2_auth_on', 'api_v2_home_on', 'otp_test_phones', 'quick_unlock_on', 'driver_app_on', 'sajilo_ui_on'];
$saved = [];
foreach ($KEYS as $k) { $saved[$k] = Database::fetch('SELECT svalue, stype FROM settings WHERE skey = :k', ['k' => $k]); }

$ids = ['agent' => 0, 'counter' => 0, 'driver' => 0];
$cleanup = static function () use (&$ids): void {
    foreach (Database::fetchAll("SELECT id FROM admins WHERE username IN ('av1_agent','av1_counter')") as $r) {
        $i = (int) $r['id'];
        foreach (['trusted_devices' => "subject = 'staff' AND subject_id = :i", 'login_events' => "subject = 'staff' AND subject_id = :i",
                  'api_tokens' => "subject_kind = 'staff' AND subject_id = :i", 'admin_sessions' => 'admin_id = :i', 'api_handoffs' => 'admin_id = :i'] as $t => $w) {
            try { Database::run("DELETE FROM $t WHERE $w", ['i' => $i]); } catch (Throwable $e) {}
        }
        Database::run('DELETE FROM admins WHERE id = :i', ['i' => $i]);
    }
    $uid = (int) Database::scalar('SELECT id FROM users WHERE phone = :p', ['p' => CP], 0);
    if ($uid > 0) {
        Database::run("DELETE FROM trusted_devices WHERE subject = 'customer' AND subject_id = :i", ['i' => $uid]);
        Database::run("DELETE FROM login_events WHERE subject = 'customer' AND subject_id = :i", ['i' => $uid]);
        Database::run("DELETE FROM api_tokens WHERE subject_kind = 'customer' AND subject_id = :i", ['i' => $uid]);
        try { Database::run('DELETE FROM customer_sessions WHERE user_id = :i', ['i' => $uid]); } catch (Throwable $e) {}
        Database::run('DELETE FROM users WHERE id = :i', ['i' => $uid]);
    }
    Database::run("DELETE FROM otp_codes WHERE identifier IN (:a, :b, :c)", ['a' => CP, 'b' => 'agent:977' . AP, 'c' => 'agent:' . AP]);
    foreach (Database::fetchAll("SELECT id FROM drivers WHERE phone = '9812300073'") as $r) {
        Database::run('DELETE FROM driver_devices WHERE driver_id = :i', ['i' => (int) $r['id']]);
        Database::run('DELETE FROM drivers WHERE id = :i', ['i' => (int) $r['id']]);
    }
    Database::run("DELETE FROM kv_store WHERE kscope = 'v2_pick'");
};

echo "\n=== av1 API v2 over HTTP ($BASE) ===\n\n";
$cleanup();
clearLimits();
try {
    [$c] = http('GET', $BASE . '/api/csrf.php');
    if ($c === 0) { echo "  dev server not reachable at $BASE — start preview shg-a\n"; exit(1); }

    /* ---------------- c: switch + skeleton ---------------- */
    section('c: switch OFF = 404 API_OFF everywhere');
    setS('api_v2_on', false); setS('api_v2_auth_on', false); setS('api_v2_home_on', false);
    foreach (['GET /health', 'GET /routes', 'GET /seats', 'GET /me', 'POST /auth/otp/request', 'GET /nope'] as $rk) {
        [$m, $p] = explode(' ', $rk);
        [$c, , $j] = v2($m, $p, $m === 'POST' ? [] : null);
        check("OFF: $rk -> 404 API_OFF", $c === 404 && errCode($j) === 'API_OFF', "$c " . json_encode($j));
    }
    [$c, , $j] = http('GET', $BASE . '/api/v2/index.php?r=/health');
    check('OFF: ?r= fallback also 404 API_OFF', $c === 404 && errCode($j) === 'API_OFF');
    [$c, $body] = http('GET', $BASE . '/', null, ['Accept: text/html']);
    check('home page still served (the dispatch only takes /api/v2)', $c === 200 && str_contains($body, 'SHG_BOOT'), (string) $c);

    section('c: switch ON');
    setS('api_v2_on', true);
    [$c, , $j, $hd] = v2('GET', '/health');
    check('health 200 envelope ok:true, db true, req_id 16 hex', $c === 200 && ($j['ok'] ?? null) === true && ($j['data']['db'] ?? null) === true
        && preg_match('/^[a-f0-9]{16}$/', (string) ($j['req_id'] ?? '')) === 1, json_encode($j));
    check('X-Request-Id header = req_id', str_contains($hd, 'X-Request-Id: ' . ($j['req_id'] ?? 'x')));
    check('health lists switches on', in_array('api_v2_on', $j['data']['switches'] ?? [], true));
    [$c, , $j] = http('GET', $BASE . '/api/v2/index.php?r=/health');
    check('?r= fallback 200', $c === 200 && ($j['ok'] ?? null) === true);
    [$c, , $j] = v2('GET', '/nope');
    check('unknown path 404 NOT_FOUND', $c === 404 && errCode($j) === 'NOT_FOUND');
    [$c, , $j] = v2('POST', '/health', []);
    check('wrong method 405 METHOD_NOT_ALLOWED', $c === 405 && errCode($j) === 'METHOD_NOT_ALLOWED');
    [$c, , $j] = v2('GET', '/me');
    check('/me without sign-in 401 AUTH_REQUIRED (msg_ne Nepali)', $c === 401 && errCode($j) === 'AUTH_REQUIRED' && preg_match('/\p{Devanagari}/u', (string) ($j['error']['msg_ne'] ?? '')) === 1);
    [$c, , $j] = v2('GET', '/me', null, ['Authorization: Bearer nonsense']);
    check('malformed bearer 401 TOKEN_INVALID', $c === 401 && errCode($j) === 'TOKEN_INVALID');
    [$c, , $j] = v2('GET', '/me', null, ['Authorization: Bearer ' . str_repeat('ab', 24)]);
    check('unknown bearer 401 TOKEN_INVALID', $c === 401 && errCode($j) === 'TOKEN_INVALID');
    [$c, , , $hd] = http('OPTIONS', $BASE . '/api/v2/health', null, ['Origin: capacitor://localhost']);
    check('CORS preflight from capacitor://localhost 204 + allow-origin, no credentials', $c === 204
        && str_contains($hd, 'Access-Control-Allow-Origin: capacitor://localhost') && !stripos($hd, 'Allow-Credentials'));
    [, , , $hd] = http('GET', $BASE . '/api/v2/health', null, ['Origin: https://evil.example']);
    check('foreign origin gets no CORS header', !stripos($hd, 'Access-Control-Allow-Origin'));
    [$c, , $j] = v2('GET', '/home');
    check('/home 404 API_OFF while api_v2_home_on is off', $c === 404 && errCode($j) === 'API_OFF');

    [$c, , $j] = v2('GET', '/routes');
    $routes = $j['data']['routes'] ?? [];
    check('/routes lists active routes with boarding stops', $c === 200 && $routes !== [] && isset($routes[0]['boarding']), (string) $c);
    $rid = (int) ($routes[0]['id'] ?? 0);
    [$c, , $j] = v2('GET', '/stops?route=' . $rid);
    check('/stops?route= boarding + drop', $c === 200 && isset($j['data']['boarding'], $j['data']['drop']));
    [$c, , $j] = v2('GET', '/stops');
    check('/stops (all) india/nepal lists', $c === 200 && isset($j['data']['india'], $j['data']['nepal']));
    [$c, , $j] = v2('GET', '/fares');
    check('/fares = Fare::board()', $c === 200 && isset($j['data']['go'], $j['data']['defaults']));
    [$c, , $j] = v2('GET', '/schedules?date=bad');
    check('/schedules bad date 422 VALIDATION with fields.date', $c === 422 && errCode($j) === 'VALIDATION' && isset($j['error']['fields']['date']));

    $date = date('Y-m-d', strtotime('+3 days'));
    $before = (int) Database::scalar('SELECT COUNT(*) FROM schedules WHERE travel_date = :d', ['d' => date('Y-m-d', strtotime('+40 days'))], 0);
    v2('GET', '/schedules?date=' . date('Y-m-d', strtotime('+40 days')));
    $after = (int) Database::scalar('SELECT COUNT(*) FROM schedules WHERE travel_date = :d', ['d' => date('Y-m-d', strtotime('+40 days'))], 0);
    check('/schedules never creates a schedule row', $before === $after, "$before -> $after");

    [$c1, , $v1] = http('GET', $BASE . '/api/seats.php?routeId=' . $rid . '&date=' . $date);
    $sid = (int) ($v1['data']['scheduleId'] ?? 0);
    [$c2, , $j2] = v2('GET', '/seats?schedule_id=' . $sid);
    [$c3, , $v1b] = http('GET', $BASE . '/api/seats.php?scheduleId=' . $sid);
    $a = $v1b['data'] ?? []; $b = $j2['data'] ?? [];
    unset($a['routeCode'], $b['routeCode']);
    check('/seats?schedule_id equals /api/seats.php for the same schedule', $c2 === 200 && $c3 === 200 && $sid > 0 && $a === $b,
        json_encode(array_diff_key($a, $b)) . ' / ' . json_encode(array_keys($b)));
    [$c, , $j] = v2('GET', '/schedules?date=' . $date);
    $mine = array_values(array_filter($j['data']['schedules'] ?? [], static fn(array $s): bool => (int) $s['schedule_id'] === $sid));
    check('/schedules shows that departure with seats_left = availableCount', $mine !== [] && $mine[0]['seats_left'] === ($b['availableCount'] ?? -1), json_encode($mine));

    /* ---------------- d: sign in ---------------- */
    section('d: auth switch');
    [$c, , $j] = v2('POST', '/auth/otp/request', ['mobile' => CP, 'country' => '977']);
    check('auth OFF: 404 API_OFF', $c === 404 && errCode($j) === 'API_OFF');
    setS('api_v2_auth_on', true);
    setS('otp_test_phones', '977' . CP . ',977' . AP, 'string');
    clearLimits();

    section('d: customer, token mode');
    [$c, , $j] = v2('POST', '/auth/otp/request', ['mobile' => CP, 'country' => '977', 'door' => 'customer']);
    $code = (string) ($j['data']['debug_code'] ?? '');
    check('code issued for a test number (debug_code locally)', $c === 200 && strlen($code) === 6, json_encode($j));
    [$c, , $j] = v2('POST', '/auth/otp/verify', ['mobile' => CP, 'country' => '977', 'code' => '000000'], ['X-SHG-Device: ' . DEV]);
    check('wrong code 422 OTP_INVALID', $c === 422 && errCode($j) === 'OTP_INVALID', json_encode($j));
    [$c, , $j, $hd] = v2('POST', '/auth/otp/verify', ['mobile' => CP, 'country' => '977', 'code' => $code, 'name' => 'Av One'], ['X-SHG-Device: ' . DEV]);
    $ct = $j['data']['tokens'] ?? [];
    check('verify -> token pair (48 hex) + subject customer', $c === 200 && preg_match('/^[a-f0-9]{48}$/', (string) ($ct['access_token'] ?? '')) === 1
        && ($j['data']['subject']['kind'] ?? '') === 'customer', json_encode($j));
    check('token answer sets no cookie', stripos($hd, 'Set-Cookie') === false, $hd);
    $cuid = (int) ($j['data']['subject']['id'] ?? 0);
    $row = Database::fetch("SELECT * FROM api_tokens WHERE subject_kind = 'customer' AND subject_id = :i ORDER BY id DESC LIMIT 1", ['i' => $cuid]);
    check('only sha256 hashes stored', $row !== null && $row['access_hash'] === hash('sha256', (string) $ct['access_token']) && !str_contains(json_encode($row), (string) $ct['access_token']));
    check('token bound to a trusted device row', (int) ($row['trusted_device_id'] ?? 0) > 0);
    check('login_events row (customer, otp)', Database::exists("SELECT 1 FROM login_events WHERE subject = 'customer' AND subject_id = :i AND how = 'otp'", ['i' => $cuid]));
    [$c, , $j, $hd] = v2('GET', '/me', null, bearer((string) $ct['access_token']));
    check('/me with bearer: customer, carrier bearer, verified', $c === 200 && ($j['data']['kind'] ?? '') === 'customer' && ($j['data']['carrier'] ?? '') === 'bearer'
        && ($j['data']['profile']['verified'] ?? false) === true, json_encode($j));
    check('bearer answer sets no cookie', stripos($hd, 'Set-Cookie') === false, $hd);
    [$c, , $j] = v2('GET', '/me/bookings?limit=5', null, bearer((string) $ct['access_token']));
    check('/me/bookings 200 with meta.next_cursor', $c === 200 && array_key_exists('next_cursor', $j['meta'] ?? ['x' => 1]) && is_array($j['data']['bookings'] ?? null), json_encode($j));
    [$c, , $j] = v2('GET', '/me/bookings?cursor=%%%', null, bearer((string) $ct['access_token']));
    check('bad cursor 422', $c === 422 && errCode($j) === 'VALIDATION');
    [$c, , $j] = v2('GET', '/admin/today', null, bearer((string) $ct['access_token']));
    check('customer on a staff route: 403/404 (home switch off = 404 first)', in_array($c, [403, 404], true));

    section('d: refresh rotation + reuse');
    [$c, , $j] = v2('POST', '/auth/refresh', ['refresh_token' => $ct['refresh_token']]);
    $ct2 = $j['data']['tokens'] ?? [];
    check('refresh -> new pair', $c === 200 && ($ct2['access_token'] ?? '') !== '' && $ct2['access_token'] !== $ct['access_token'], json_encode($j));
    [$c] = v2('GET', '/me', null, bearer((string) $ct['access_token']));
    check('old access token stops working after refresh', $c === 401);
    [$c, , $j] = v2('POST', '/auth/refresh', ['refresh_token' => $ct['refresh_token']]);
    $ct3 = $j['data']['tokens'] ?? [];
    check('the previous refresh still works within 60 s (lost-answer retry)', $c === 200 && ($ct3['access_token'] ?? '') !== '', json_encode($j));
    Database::run("UPDATE api_tokens SET prev_valid_until = :t WHERE subject_kind = 'customer' AND subject_id = :i", ['t' => date('Y-m-d H:i:s', time() - 5), 'i' => $cuid]);
    [$c, , $j] = v2('POST', '/auth/refresh', ['refresh_token' => $ct['refresh_token']]);
    check('reusing an old refresh after the grace -> 401 REFRESH_REUSED', $c === 401 && errCode($j) === 'REFRESH_REUSED', json_encode($j));
    [$c, , $j] = v2('GET', '/me', null, bearer((string) $ct3['access_token']));
    check('… and the whole row is revoked (newest access dead too)', $c === 401, (string) $c);
    check('audit api.token_reuse written', Database::exists("SELECT 1 FROM audit_logs WHERE action = 'api.token_reuse' AND entity_id = :i", ['i' => (string) $cuid]));

    section('d: staff, two IDs on one number -> pick -> token');
    clearLimits();
    $agId = (int) Database::insert('admins', ['username' => 'av1_agent', 'password_hash' => password_hash(PW, PASSWORD_DEFAULT), 'full_name' => 'Av1 Agent',
        'role' => 'agent', 'phone' => '+977 ' . AP, 'is_active' => 1, 'must_change_pw' => 0]);
    $coId = (int) Database::insert('admins', ['username' => 'av1_counter', 'password_hash' => password_hash(PW, PASSWORD_DEFAULT), 'full_name' => 'Av1 Counter',
        'role' => 'counter', 'phone' => '+977 ' . AP, 'is_active' => 1, 'must_change_pw' => 0]);
    $ids['agent'] = $agId; $ids['counter'] = $coId;
    [$c, , $j] = v2('POST', '/auth/otp/request', ['mobile' => AP, 'country' => '977', 'door' => 'staff']);
    $code = (string) ($j['data']['debug_code'] ?? '');
    check('staff code issued', $c === 200 && strlen($code) === 6, json_encode($j));
    [$c, , $j] = v2('POST', '/auth/otp/verify', ['mobile' => AP, 'country' => '977', 'door' => 'staff', 'code' => $code], ['X-SHG-Device: ' . DEV]);
    $pick = (string) ($j['data']['pick_token'] ?? '');
    $accIds = array_column($j['data']['accounts'] ?? [], 'id');
    sort($accIds);
    check('two IDs -> accounts[] + pick_token, no token yet', $c === 200 && $pick !== '' && $accIds === [min($agId, $coId), max($agId, $coId)] && !isset($j['data']['tokens']), json_encode($j));
    [$c, , $j] = v2('POST', '/auth/pick', ['pick_token' => $pick, 'account_id' => 999999]);
    check('picking an ID outside the list fails', $c === 401);
    [$c, , $j] = v2('POST', '/auth/pick', ['pick_token' => $pick, 'account_id' => $agId]);
    check('the pick_token is single use (burnt by the bad try)', $c === 401, json_encode($j));
    clearLimits();
    [$c, , $j] = v2('POST', '/auth/otp/request', ['mobile' => AP, 'country' => '977', 'door' => 'staff']);
    $code = (string) ($j['data']['debug_code'] ?? '');
    [$c, , $j] = v2('POST', '/auth/otp/verify', ['mobile' => AP, 'country' => '977', 'door' => 'staff', 'code' => $code], ['X-SHG-Device: ' . DEV]);
    [$c, , $j] = v2('POST', '/auth/pick', ['pick_token' => (string) ($j['data']['pick_token'] ?? ''), 'account_id' => $agId], ['X-SHG-Device: ' . DEV]);
    $at = $j['data']['tokens'] ?? [];
    check('pick -> agent token', $c === 200 && ($j['data']['subject']['id'] ?? 0) === $agId && ($at['access_token'] ?? '') !== '', json_encode($j));
    [$c, , $j] = v2('GET', '/me', null, bearer((string) ($at['access_token'] ?? '')));
    check('/me bearer staff: role agent + perms from Auth::rolePermissions', $c === 200 && ($j['data']['kind'] ?? '') === 'staff' && ($j['data']['role'] ?? '') === 'agent'
        && ($j['data']['perms'] ?? null) === (static function (): array { $p = Auth::rolePermissions('agent'); sort($p); return $p; })(), json_encode($j['data'] ?? $j));
    [$c, , $j] = v2('GET', '/auth/accounts', null, bearer((string) ($at['access_token'] ?? '')));
    check('/auth/accounts lists both IDs on my number, mine marked current', $c === 200 && count($j['data']['accounts'] ?? []) === 2
        && count(array_filter($j['data']['accounts'], static fn($a) => $a['current'])) === 1);

    section('d: the same account through the web (cookie) door');
    clearLimits();
    $cs = csrfOf('W', $BASE . '/');
    [$c, , $j] = v2('POST', '/auth/otp/request', ['mobile' => AP, 'country' => '977', 'door' => 'staff', 'mode' => 'cookie'], ['X-CSRF-Token: ' . $cs], 'W');
    $kc = Database::fetch("SELECT id FROM otp_codes WHERE identifier = :i AND is_used = 0 ORDER BY id DESC LIMIT 1", ['i' => 'agent:977' . AP]);
    check('cookie door: a code was issued through Auth::agentLoginStart', $c === 200 && $kc !== null, json_encode($j));
    // the agent door keeps the code to the phone (no debug echo): mint a known one the same way the door does
    clearLimits();
    $known = Auth::issueOtp('agent:977' . AP, 'login', 'whatsapp', 5);
    [$c, , $j] = v2('POST', '/auth/otp/verify', ['mobile' => AP, 'country' => '977', 'door' => 'staff', 'mode' => 'cookie', 'code' => (string) ($known['code'] ?? '')], ['X-CSRF-Token: ' . $cs], 'W');
    check('cookie verify: two IDs -> accounts[] (session pick)', $c === 200 && count($j['data']['accounts'] ?? []) === 2, json_encode($j));
    [$c, , $j] = v2('POST', '/auth/pick', ['mode' => 'cookie', 'account_id' => $agId], ['X-CSRF-Token: ' . $cs], 'W');
    check('cookie pick opens the session', $c === 200 && ($j['data']['signed_in'] ?? false) === true, json_encode($j));
    [$c, , $j] = v2('GET', '/me', null, [], 'W');
    check('same account on both doors (cookie id = token id)', $c === 200 && ($j['data']['id'] ?? 0) === $agId && ($j['data']['carrier'] ?? '') === 'cookie', json_encode($j));
    [$c, , $j] = v2('POST', '/auth/logout', [], [], 'W');
    check('cookie write without X-CSRF-Token -> 419 CSRF', $c === 419 && errCode($j) === 'CSRF', json_encode($j));

    section('d: PIN on the trusted phone');
    clearLimits();
    setS('quick_unlock_on', true);
    QuickUnlock::set($agId, 'pin', '482915');
    [$c, , $j] = v2('POST', '/auth/pin', ['mobile' => AP, 'country' => '977', 'kind' => 'pin', 'value' => '482915'], ['X-SHG-Device: other-phone-000000001']);
    check('PIN on a phone that never proved the number -> 403 DEVICE_NOT_TRUSTED', $c === 403 && errCode($j) === 'DEVICE_NOT_TRUSTED', json_encode($j));
    [$c, , $j] = v2('POST', '/auth/pin', ['mobile' => AP, 'country' => '977', 'kind' => 'pin', 'value' => '000000'], ['X-SHG-Device: ' . DEV]);
    check('wrong PIN -> 422 PIN_INVALID', $c === 422 && errCode($j) === 'PIN_INVALID', json_encode($j));
    [$c, , $j] = v2('POST', '/auth/pin', ['mobile' => AP, 'country' => '977', 'kind' => 'pin', 'value' => '482915'], ['X-SHG-Device: ' . DEV]);
    $pt = $j['data']['tokens'] ?? [];
    check('right PIN on the trusted phone -> token for the agent', $c === 200 && ($j['data']['subject']['id'] ?? 0) === $agId && ($pt['access_token'] ?? '') !== '', json_encode($j));

    section('d: devices + revoke');
    [$c, , $j] = v2('GET', '/me/devices', null, bearer((string) $pt['access_token']));
    $devs = $j['data']['devices'] ?? [];
    $thisDev = array_values(array_filter($devs, static fn($d) => $d['this_device']));
    check('/me/devices lists this phone (marked)', $c === 200 && count($thisDev) === 1, json_encode($j));
    [$c, , $j] = v2('DELETE', '/me/devices/' . (int) ($thisDev[0]['id'] ?? 0), null, bearer((string) $pt['access_token']));
    check('remove this device -> its tokens end', $c === 200 && ($j['data']['tokens_ended'] ?? 0) >= 1, json_encode($j));
    [$c] = v2('GET', '/me', null, bearer((string) $pt['access_token']));
    check('removed device -> 401', $c === 401, (string) $c);
    [$c] = v2('GET', '/me', null, bearer((string) ($at['access_token'] ?? '')));
    check('the agent\'s other token on that device ended too', $c === 401, (string) $c);

    section('d: account switched off / temporary password');
    clearLimits();
    [, , $j] = v2('POST', '/auth/pin', ['mobile' => AP, 'country' => '977', 'kind' => 'pin', 'value' => '482915'], ['X-SHG-Device: ' . DEV]);
    check('device removed: PIN refused until a code proves the number again', errCode($j) === 'DEVICE_NOT_TRUSTED', json_encode($j));
    [$c, , $j] = v2('POST', '/auth/otp/request', ['mobile' => AP, 'country' => '977', 'door' => 'staff']);
    $code = (string) ($j['data']['debug_code'] ?? '');
    [, , $j] = v2('POST', '/auth/otp/verify', ['mobile' => AP, 'country' => '977', 'door' => 'staff', 'code' => $code], ['X-SHG-Device: ' . DEV]);
    [, , $j] = v2('POST', '/auth/pick', ['pick_token' => (string) ($j['data']['pick_token'] ?? ''), 'account_id' => $agId], ['X-SHG-Device: ' . DEV]);
    $at = $j['data']['tokens'] ?? [];
    Database::update('admins', ['must_change_pw' => 1], 'id = :i', ['i' => $agId]);
    [$c, , $j] = v2('GET', '/me', null, bearer((string) ($at['access_token'] ?? '')));
    check('temporary password: /me still answers (must_change_pw shown)', $c === 200 && ($j['data']['must_change_pw'] ?? false) === true, json_encode($j));
    setS('api_v2_home_on', true);
    [$c, , $j] = v2('GET', '/home', null, bearer((string) ($at['access_token'] ?? '')));
    check('temporary password: no staff power (/home 403 PASSWORD_CHANGE_REQUIRED)', $c === 403 && errCode($j) === 'PASSWORD_CHANGE_REQUIRED', json_encode($j));
    Database::update('admins', ['must_change_pw' => 0], 'id = :i', ['i' => $agId]);

    /* ---------------- e: home ---------------- */
    section('e: home by role');
    [$c, , $j] = v2('GET', '/home', null, bearer((string) ($at['access_token'] ?? '')));
    $d = $j['data'] ?? [];
    check('agent home: wallet + today + buses', $c === 200 && ($d['role'] ?? '') === 'agent' && array_key_exists('wallet', $d) && isset($d['today']) && isset($d['buses']), json_encode($j));
    check('agent never receives a company figure', !isset($d['today']['numbers']) && !isset($d['numbers']) && !str_contains(json_encode($d), 'active_agents') && !str_contains(json_encode($d), '"sales":{'));
    [$c, , $j] = v2('GET', '/admin/today', null, bearer((string) ($at['access_token'] ?? '')));
    check('agent -> /admin/today 403 FORBIDDEN (dashboard.view)', $c === 403 && errCode($j) === 'FORBIDDEN', json_encode($j));
    clearLimits();
    [$c, , $j] = v2('POST', '/auth/otp/request', ['mobile' => CP, 'country' => '977']);
    [, , $j] = v2('POST', '/auth/otp/verify', ['mobile' => CP, 'country' => '977', 'code' => (string) ($j['data']['debug_code'] ?? '')], ['X-SHG-Device: ' . DEV]);
    [$c, , $j] = v2('GET', '/home', null, bearer((string) ($j['data']['tokens']['access_token'] ?? '')));
    check('customer home: next_departure + my_tickets + offers', $c === 200 && ($j['data']['role'] ?? '') === 'customer' && array_key_exists('next_departure', $j['data'])
        && is_array($j['data']['my_tickets'] ?? null) && is_array($j['data']['offers'] ?? null), json_encode($j));

    $today = todayISO();
    $off = HomeFeed::office($today);
    $rev = (float) Database::scalar("SELECT COALESCE(SUM(total_amount),0) FROM bookings WHERE status = 'confirmed' AND confirmed_at >= :a AND confirmed_at < :b",
        ['a' => $today . ' 00:00:00', 'b' => date('Y-m-d', strtotime($today . ' +1 day')) . ' 00:00:00'], 0);
    check('office sales today = the admin dashboard SQL (admin/index.php revenueToday)', abs((float) $off['numbers']['sales']['value'] - $rev) < 0.01, $off['numbers']['sales']['value'] . ' vs ' . $rev);
    $tk = (int) Database::scalar("SELECT COUNT(*) FROM bookings WHERE status IN ('confirmed','completed') AND DATE(created_at) = :d", ['d' => $today], 0);
    check('office tickets today = the home tile count', (int) $off['numbers']['tickets']['value'] === $tk, $off['numbers']['tickets']['value'] . ' vs ' . $tk);
    check('active agents = admins role agent active', (int) $off['numbers']['active_agents']['value'] === (int) Database::scalar("SELECT COUNT(*) FROM admins WHERE role = 'agent' AND is_active = 1", [], 0));
    check('to-do has payouts, kyc, late_buses, health', array_column($off['todo'], 'key') === ['payouts', 'deposits', 'kyc', 'payments', 'late_buses', 'health']);

    /* ---------------- f: driver ---------------- */
    section('f: driver through v2 = api/driver.php');
    setS('driver_app_on', true);
    $did = (int) Database::insert('drivers', ['full_name' => 'Av1 Driver', 'phone' => '9812300073', 'role' => 'driver', 'is_active' => 1]);
    DriverAuth::setPin($did, '5813');
    $dt = (string) (DriverAuth::issue($did, 'av1 test')['token'] ?? '');
    [$c1, , $j1] = http('GET', $BASE . '/api/driver.php?action=me', null, ['X-Driver-Token: ' . $dt]);
    [$c2, , $j2, $hd] = v2('GET', '/driver/me', null, ['X-Driver-Token: ' . $dt]);
    $a = $j1['data'] ?? []; $b = $j2['data'] ?? [];
    unset($a['nowMs'], $b['nowMs']);
    check('v1 action=me still answers the old envelope', $c1 === 200 && ($j1['ok'] ?? null) === true && !isset($j1['req_id']), json_encode($j1));
    check('/driver/me data == action=me data, in the v2 envelope', $c2 === 200 && $a === $b && isset($j2['req_id']), json_encode($j2));
    setS('sajilo_ui_on', false);
    [, , $j] = http('GET', $BASE . '/api/driver.php?action=me', null, ['X-Driver-Token: ' . $dt]);
    check('sajilo OFF: action=me has no crew.sajiloUi key (old answer)', !array_key_exists('sajiloUi', $j['data']['crew'] ?? []));
    setS('sajilo_ui_on', true);
    [, , $j] = http('GET', $BASE . '/api/driver.php?action=me', null, ['X-Driver-Token: ' . $dt]);
    check('sajilo ON: action=me crew.sajiloUi = true', ($j['data']['crew']['sajiloUi'] ?? null) === true, json_encode($j['data']['crew'] ?? null));
    setS('sajilo_ui_on', false);
    [$c, , $j] = v2('GET', '/driver/me', null, ['Authorization: Bearer ' . $dt]);
    check('the driver token also works as a Bearer on driver routes', $c === 200 && ($j['data']['driver']['name'] ?? '') === 'Av1 Driver', json_encode($j));
    [$c, , $j] = v2('GET', '/driver/trip?tripId=999999999', null, ['X-Driver-Token: ' . $dt]);
    check('another phone\'s trip -> 409 CONFLICT with the old message', $c === 409 && errCode($j) === 'CONFLICT' && ($j['error']['msg_en'] ?? '') !== '', json_encode($j));
    [$c, , $j] = v2('POST', '/driver/ping', ['action' => 'end', 'tripId' => 1, 'points' => []], ['X-Driver-Token: ' . $dt]);
    check('a body "action" cannot change the route\'s action', $c === 400 && errCode($j) === 'BAD_REQUEST', json_encode($j));
    [$c] = v2('GET', '/driver/me', null, ['X-Driver-Token: ' . str_repeat('cd', 24)]);
    check('unknown driver token 401', $c === 401);
    [$c, , $j] = v2('GET', '/home', null, ['X-Driver-Token: ' . $dt]);
    check('driver home: trip/next_stop keys (read-only)', $c === 200 && ($j['data']['role'] ?? '') === 'driver' && array_key_exists('trip', $j['data']), json_encode($j));

    section('idempotency kit + prune');
    $before = (int) Database::scalar('SELECT COUNT(*) FROM api_idempotency', [], 0);
    Database::insert('api_idempotency', ['subject_key' => 'test:1', 'idem_key' => 'av1-old-key-0001', 'route' => 'POST /x', 'body_hash' => str_repeat('0', 64),
        'status_code' => 200, 'response_json' => '{}', 'created_at' => date('Y-m-d H:i:s', time() - 49 * 3600)]);
    $n = ApiV2::pruneIdempotency(48);
    check('rows older than 48 h are pruned', $n >= 1 && (int) Database::scalar('SELECT COUNT(*) FROM api_idempotency', [], 0) === $before);
} finally {
    $cleanup();
    foreach ($saved as $k => $row) {
        if ($row === null) {
            Database::run('DELETE FROM settings WHERE skey = :k', ['k' => $k]);
        } else {
            Database::run('UPDATE settings SET svalue = :v WHERE skey = :k', ['v' => $row['svalue'], 'k' => $k]);
        }
    }
    Settings::flush();
    clearLimits();
    foreach ($JARS as $f) { @unlink($f); }
}

echo "\n" . ($FAIL === 0 ? "\033[32mALL PASSED\033[0m" : "\033[31mFAILED: $FAIL\033[0m") . " ($PASS passed)\n";
exit($FAIL === 0 ? 0 : 1);
