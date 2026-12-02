<?php
/**
 * =====================================================================
 *  av1-two-doors-test.php — .in <-> .network (2 Dec 2026, av1 Session A, item i).
 *  See docs/api-v2/TWO-DOORS.md.
 *
 *    a  noindex decision: only the staff host (OpsHub::wantsNoindex), never a customer host / localhost
 *    b  door check: OpsHub::doorUrls() stays on APP_URL off the live box; checkDoors() answers ok + a
 *       status code; a dead port = not ok, status 0; doorsForBeat / doorStatus round trip (the
 *       admin/health.php card data); admin/health.php + cron/health-heartbeat.php still parse
 *    c  over HTTP (dev server, APP_URL): GET / has no X-Robots-Tag; the staff Host gets
 *       "noindex, nofollow"
 *    d  hand-off: a code minted by ApiTokens::handoffCreate opens the account on the staff door
 *       (302 /admin/home.php + Set-Cookie, the session works), second use = 401 HANDOFF_INVALID,
 *       expired = 401, switched-off account = 403
 *
 *  Local DB only. Nothing is sent: the throwaway agent has no mobile, so no code is ever delivered.
 *  Every switch it touches is put back; every row it makes is deleted.
 *
 *     php -c .claude/php-dev.ini -d extension=php_sodium.dll tests/av1-two-doors-test.php [base-url]
 * =====================================================================
 */
declare(strict_types=1);
if (PHP_SAPI !== 'cli') { http_response_code(403); exit('CLI only.'); }

/* ---- runner: admin/health.php in its own process (the tests/acct1-day-account-test.php harness) ---- */
if (($argv[1] ?? '') === '--render') {
    $id = (int) ($argv[2] ?? 0);
    require_once dirname(__DIR__) . '/includes/bootstrap.php';
    if (DB_NAME !== 'shari_test') { fwrite(STDERR, "refusing: not shari_test\n"); exit(2); }
    $u = Database::fetch('SELECT username, full_name FROM admins WHERE id = :i', ['i' => $id]) ?? [];
    $_SESSION = [];
    $_SESSION[ADMIN_SESSION_KEY] = ['id' => $id, 'username' => (string) ($u['username'] ?? 'x'), 'full_name' => (string) ($u['full_name'] ?? 'X'),
        'role' => 'superadmin', 'permissions' => [], 'last_seen' => time(), 'qk_ok' => true];
    $_SERVER['REQUEST_METHOD'] = 'GET';
    $_SERVER['SCRIPT_NAME'] = '/admin/health.php';
    $_SERVER['REQUEST_URI'] = '/admin/health.php';
    $_SERVER['HTTP_HOST'] = 'localhost';
    try {
        require dirname(__DIR__) . '/admin/health.php';
    } catch (Throwable $e) {
        echo "\nUNCAUGHT " . get_class($e) . ': ' . $e->getMessage() . ' @ ' . basename($e->getFile()) . ':' . $e->getLine();
    }
    exit(0);
}

require_once dirname(__DIR__) . '/includes/bootstrap.php';
$BASE = rtrim($argv[1] ?? (getenv('SHG_V2_BASE') ?: APP_URL), '/');
require_once INCLUDE_PATH . '/opshub.php';
require_once INCLUDE_PATH . '/apiv2.php';
require_once INCLUDE_PATH . '/apitokens.php';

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

const TD_USER = 'av1_doors_agent';
const TD_PW   = 'Av1-Doors#2026';

$JARS = [];
function jar(string $n): string { global $JARS; return $JARS[$n] ??= (string) tempnam(sys_get_temp_dir(), 'av1dj'); }
/** @return array{0:int,1:string,2:?array,3:string} */
function http(string $method, string $url, array $hdr = [], ?string $jarName = null): array {
    $ch = curl_init($url);
    $opt = [CURLOPT_RETURNTRANSFER => true, CURLOPT_TIMEOUT => 60, CURLOPT_NOPROXY => '*', CURLOPT_CUSTOMREQUEST => $method,
            CURLOPT_FOLLOWLOCATION => false, CURLOPT_HEADER => true, CURLOPT_HTTPHEADER => $hdr];
    if ($jarName !== null) { $opt[CURLOPT_COOKIEFILE] = jar($jarName); $opt[CURLOPT_COOKIEJAR] = jar($jarName); }
    curl_setopt_array($ch, $opt);
    $raw = (string) curl_exec($ch);
    $code = (int) curl_getinfo($ch, CURLINFO_HTTP_CODE);
    $hs = (int) curl_getinfo($ch, CURLINFO_HEADER_SIZE);
    curl_close($ch);
    $body = substr($raw, $hs);
    return [$code, $body, json_decode($body, true), substr($raw, 0, $hs)];
}
function headerVal(string $head, string $name): ?string {
    return preg_match('/^' . preg_quote($name, '/') . ':\s*(.*?)\r?$/im', $head, $m) === 1 ? $m[1] : null;
}
function errCode(?array $j): string { return (string) ($j['error']['code'] ?? ''); }
function setS(string $k, mixed $v): void { Settings::set($k, $v, 'bool', 'general', false); Settings::flush(); }
function clearLimits(): void { Database::run("DELETE FROM rate_limits WHERE bucket LIKE 'v2\\_%'"); }

$KEYS = ['api_v2_on', 'api_v2_auth_on'];
$saved = [];
foreach ($KEYS as $k) { $saved[$k] = Database::fetch('SELECT svalue, stype FROM settings WHERE skey = :k', ['k' => $k]); }

$cleanup = static function (): void {
    foreach (Database::fetchAll('SELECT id FROM admins WHERE username = :u', ['u' => TD_USER]) as $r) {
        $i = (int) $r['id'];
        foreach (['trusted_devices' => "subject = 'staff' AND subject_id = :i", 'login_events' => "subject = 'staff' AND subject_id = :i",
                  'api_tokens' => "subject_kind = 'staff' AND subject_id = :i", 'admin_sessions' => 'admin_id = :i', 'api_handoffs' => 'admin_id = :i',
                  'admin_login_events' => 'admin_id = :i', 'admin_devices' => 'admin_id = :i'] as $t => $w) {
            try { Database::run("DELETE FROM $t WHERE $w", ['i' => $i]); } catch (Throwable $e) {}
        }
        try { Database::run('DELETE FROM otp_log WHERE subject = :s', ['s' => 'admin:' . $i]); } catch (Throwable $e) {}
        try { Database::run("DELETE FROM audit_logs WHERE entity_type = 'admin' AND entity_id = :i", ['i' => (string) $i]); } catch (Throwable $e) {}
        Database::run('DELETE FROM admins WHERE id = :i', ['i' => $i]);
    }
};

echo "\n=== av1 two doors ($BASE) ===\n\n";
$cleanup();
/* a fatal error or a timeout skips finally: put the switches back and clean up on shutdown too */
register_shutdown_function(static function () use ($cleanup, $saved): void {
    try {
        $cleanup();
        foreach ($saved as $k => $row) {
            if ($row === null) {
                Database::run('DELETE FROM settings WHERE skey = :k', ['k' => $k]);
            } else {
                Database::run('UPDATE settings SET svalue = :v WHERE skey = :k', ['v' => $row['svalue'], 'k' => $k]);
            }
        }
    } catch (Throwable $e) {
    }
});
try {
    /* ---------------- a: noindex decision ---------------- */
    section('a: noindex only on the staff host');
    $staff = OpsHub::staffHost();
    check('staff host is set (' . $staff . ')', $staff !== '');
    check('staff host -> noindex', OpsHub::wantsNoindex($staff) === true);
    check('www.staff host -> noindex', OpsHub::wantsNoindex('www.' . $staff) === true);
    check('staff host with :443 -> noindex', OpsHub::wantsNoindex($staff . ':443') === true);
    check('STAFF HOST in capitals -> noindex', OpsHub::wantsNoindex(strtoupper($staff)) === true);
    foreach (['www.shreehariglobal.in', 'shreehariglobal.in', 'localhost', 'localhost:9011', '127.0.0.1', '', 'evil-' . $staff, $staff . '.evil.com'] as $h) {
        check("'$h' -> no noindex", OpsHub::wantsNoindex($h) === false);
    }
    foreach (OpsHub::customerHosts() as $h) {
        check("customer host '$h' -> no noindex", OpsHub::wantsNoindex($h) === false);
    }
    $old = $_SERVER['HTTP_HOST'] ?? null;
    $_SERVER['HTTP_HOST'] = $staff;
    check('null host reads HTTP_HOST (staff)', OpsHub::wantsNoindex() === true);
    $_SERVER['HTTP_HOST'] = 'localhost:9011';
    check('null host reads HTTP_HOST (localhost)', OpsHub::wantsNoindex() === false);
    if ($old === null) { unset($_SERVER['HTTP_HOST']); } else { $_SERVER['HTTP_HOST'] = $old; }
    OpsHub::sendStaffNoindex();   // CLI: must be a silent no-op (the HTTP checks below cover the real header)

    /* ---------------- b: door check ---------------- */
    section('b: door check (never the internet off the live box)');
    $urls = OpsHub::doorUrls();
    check('doorUrls has in + network', array_keys($urls) === ['in', 'network'], json_encode($urls));
    if (APP_ENV !== 'production') {
        check('off production both doors are on APP_URL', str_starts_with($urls['in'], rtrim(APP_URL, '/') . '/')
            && str_starts_with($urls['network'], rtrim(APP_URL, '/') . '/'), json_encode($urls));
        check('network door = /admin/login.php', str_ends_with($urls['network'], '/admin/login.php'));
    }
    $doors = OpsHub::checkDoors(['in' => $BASE . '/', 'network' => $BASE . '/admin/login.php']);
    foreach (['in', 'network'] as $d) {
        $r = $doors[$d] ?? [];
        check("door $d answers ok with a status code", ($r['ok'] ?? false) === true && ($r['status'] ?? 0) >= 200 && ($r['status'] ?? 0) < 400
            && is_int($r['ms'] ?? null), json_encode($r));
    }
    $def = OpsHub::checkDoors();
    check('checkDoors() with the default URLs (APP_URL here) is ok', ($def['in']['ok'] ?? false) && ($def['network']['ok'] ?? false), json_encode($def));
    $dead = OpsHub::checkDoor('http://127.0.0.1:1/', 3);
    check('a dead port = not ok, status 0, an error text', $dead['ok'] === false && $dead['status'] === 0 && $dead['error'] !== '', json_encode($dead));

    $beatRes = ['checked' => 16, 'healthy' => 16, 'late' => 0, 'never' => 0, 'doors' => OpsHub::doorsForBeat($doors), 'ms' => 40];
    $json = (string) json_encode($beatRes, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
    check('beat payload fits cron_runs.last_result (500)', strlen($json) < 500, (string) strlen($json));
    $st = OpsHub::doorStatus([['job' => 'expire.php', 'last_result' => '{}', 'last_run_at' => '2026-12-02 10:00:00', 'age_min' => 1],
                              ['job' => 'health-heartbeat.php', 'last_result' => $json, 'last_run_at' => '2026-12-02 10:05:00', 'age_min' => 7]]);
    check('card data: two rows', count($st) === 2 && $st[0]['door'] === 'in' && $st[1]['door'] === 'network', json_encode($st));
    check('card data: status / ms / ok / time from the beat', $st[0]['status'] === $doors['in']['status'] && $st[0]['ok'] === true
        && $st[1]['ms'] === $doors['network']['ms'] && $st[1]['at'] === '2026-12-02 10:05:00' && $st[1]['age_min'] === 7, json_encode($st));
    $down = OpsHub::doorStatus([['job' => 'health-heartbeat.php', 'last_result' => '{"doors":{"in":[502,120],"network":[0,10000]}}',
                                 'last_run_at' => '2026-12-02 11:05:00', 'age_min' => 2]]);
    check('card data: 502 and no answer = not ok', $down[0]['ok'] === false && $down[0]['status'] === 502 && $down[1]['ok'] === false && $down[1]['status'] === 0);
    $none = OpsHub::doorStatus([]);
    check('card data: no heartbeat yet = "not checked yet" rows', count($none) === 2 && $none[0]['status'] === null && $none[0]['ok'] === null && $none[1]['at'] === null);
    $old = OpsHub::doorStatus([['job' => 'health-heartbeat.php', 'last_result' => '{"checked":16}', 'last_run_at' => '2026-12-01 10:00:00', 'age_min' => 60]]);
    check('card data: an older beat without doors = not checked yet', $old[0]['status'] === null);

    $php = escapeshellarg(PHP_BINARY);
    $ini = escapeshellarg(dirname(__DIR__) . '/.claude/php-dev.ini');
    foreach (['admin/health.php', 'cron/health-heartbeat.php', 'includes/opshub.php', 'includes/bootstrap.php'] as $f) {
        $out = (string) shell_exec("$php -c $ini -l " . escapeshellarg(dirname(__DIR__) . '/' . $f) . ' 2>&1');
        check("$f parses", str_contains($out, 'No syntax errors'), $out);
    }
    $src = (string) file_get_contents(dirname(__DIR__) . '/admin/health.php');
    check('admin/health.php reads the Two doors card from OpsHub::doorStatus', str_contains($src, 'OpsHub::doorStatus($beats)') && str_contains($src, '<h2>Two doors</h2>'));
    $sa = (int) Database::scalar("SELECT id FROM admins WHERE role = 'superadmin' AND is_active = 1 ORDER BY id LIMIT 1", [], 0);
    if ($sa > 0 && DB_NAME === 'shari_test') {
        $html = (string) shell_exec("$php -c $ini -d extension=php_sodium.dll " . escapeshellarg(__FILE__) . ' --render ' . $sa . ' 2>&1');
        $card = preg_match('~<h2>Two doors</h2>.*?</table>~s', $html, $m) === 1 ? $m[0] : '';
        check('admin/health.php renders (no PHP error)', str_contains($html, '<h2>Scheduled jobs</h2>') && !preg_match('/(UNCAUGHT|Fatal error|Warning:|Notice:|Deprecated:)/', $html),
            mb_substr(strip_tags($html), 0, 400));
        check('the Two doors card has both sites with an answer or "not checked yet"', $card !== '' && str_contains($card, 'Customer site') && str_contains($card, 'Staff site')
            && preg_match_all('/(HTTP \d{3}|not checked yet|no answer)/', $card) === 2, strip_tags($card));
    } else {
        check('render skipped: no superadmin on shari_test', true);
    }

    /* ---------------- c: noindex over HTTP ---------------- */
    section('c: noindex over HTTP');
    [$c, , , $hd] = http('GET', $BASE . '/api/csrf.php');
    if ($c === 0) { echo "  dev server not reachable at $BASE — start preview shg-a\n"; exit(1); }
    [$c, , , $hd] = http('GET', $BASE . '/', ['Accept: text/html']);
    check('customer door GET / = 200 and no X-Robots-Tag', $c === 200 && headerVal($hd, 'X-Robots-Tag') === null, "$c\n$hd");
    [$c, , , $hd] = http('GET', $BASE . '/api/csrf.php');
    check('customer door /api/csrf.php has no X-Robots-Tag', headerVal($hd, 'X-Robots-Tag') === null, $hd);
    [$c, , , $hd] = http('GET', $BASE . '/api/csrf.php', ['Host: ' . $staff]);
    check('staff Host /api/csrf.php -> X-Robots-Tag: noindex, nofollow', headerVal($hd, 'X-Robots-Tag') === 'noindex, nofollow', "$c\n$hd");
    [$c, , , $hd] = http('GET', $BASE . '/', ['Host: ' . $staff, 'Accept: text/html']);
    check('staff Host / -> 302 lock screen and still noindex', $c === 302 && headerVal($hd, 'X-Robots-Tag') === 'noindex, nofollow', "$c\n$hd");

    /* ---------------- d: hand-off ---------------- */
    section('d: hand-off code on the staff door');
    clearLimits();
    setS('api_v2_on', true); setS('api_v2_auth_on', true);
    $id = (int) Database::insert('admins', ['username' => TD_USER, 'password_hash' => password_hash(TD_PW, PASSWORD_DEFAULT), 'full_name' => 'Av1 Doors Agent',
        'role' => 'agent', 'phone' => '', 'is_active' => 1, 'must_change_pw' => 0]);
    check('throwaway agent made (no mobile: nothing can be sent)', $id > 0);

    $code = ApiTokens::handoffCreate($id);
    check('code is 32 hex', preg_match('/^[a-f0-9]{32}$/', $code) === 1, $code);
    $row = Database::fetch('SELECT code_hash, expires_at FROM api_handoffs WHERE admin_id = :i', ['i' => $id]);
    check('stored hashed, never the code', $row !== null && $row['code_hash'] === hash('sha256', $code) && !Database::exists('SELECT 1 FROM api_handoffs WHERE code_hash = :c', ['c' => $code]));
    check('expires in about 60 s', $row !== null && abs(strtotime((string) $row['expires_at']) - time() - ApiTokens::HANDOFF_TTL) <= 5);

    $t0 = date('Y-m-d H:i:s', time() - 1);
    [$c, , $j, $hd] = http('GET', $BASE . '/api/v2/auth/handoff/' . $code, [], 'doors');
    $loc = (string) headerVal($hd, 'Location');
    check('redeem -> 302 Location /admin/home.php', $c === 302 && $loc === '/admin/home.php', "$c $loc\n$hd");
    check('redeem sets a session cookie', stripos($hd, "\nSet-Cookie: " . SESSION_NAME . '=') !== false, $hd);
    check('code marked used', Database::exists('SELECT 1 FROM api_handoffs WHERE admin_id = :i AND used_at IS NOT NULL', ['i' => $id]));
    [$c, , $j] = http('GET', $BASE . '/api/v2/me', ['Accept: application/json'], 'doors');
    check('the new session is that account (GET /api/v2/me)', $c === 200 && ($j['data']['kind'] ?? '') === 'staff' && (int) ($j['data']['id'] ?? 0) === $id
        && ($j['data']['carrier'] ?? '') === 'cookie', "$c " . json_encode($j));
    check('audit admin.login.handoff written', Database::exists("SELECT 1 FROM audit_logs WHERE action = 'admin.login.handoff' AND entity_id = :i AND created_at >= :t0", ['i' => (string) $id, 't0' => $t0]));

    [$c, , $j] = http('GET', $BASE . '/api/v2/auth/handoff/' . $code);
    check('second use -> 401 HANDOFF_INVALID', $c === 401 && errCode($j) === 'HANDOFF_INVALID', "$c " . json_encode($j));

    $code2 = ApiTokens::handoffCreate($id);
    Database::run('UPDATE api_handoffs SET expires_at = :p WHERE code_hash = :h', ['p' => date('Y-m-d H:i:s', time() - 5), 'h' => hash('sha256', $code2)]);
    [$c, , $j] = http('GET', $BASE . '/api/v2/auth/handoff/' . $code2);
    check('expired code -> 401 HANDOFF_INVALID', $c === 401 && errCode($j) === 'HANDOFF_INVALID', "$c " . json_encode($j));

    [$c, , $j] = http('GET', $BASE . '/api/v2/auth/handoff/' . str_repeat('ab', 16));
    check('unknown code -> 401 HANDOFF_INVALID', $c === 401 && errCode($j) === 'HANDOFF_INVALID', "$c " . json_encode($j));

    Database::run('UPDATE admins SET is_active = 0 WHERE id = :i', ['i' => $id]);
    $code3 = ApiTokens::handoffCreate($id);
    [$c, , $j, $hd] = http('GET', $BASE . '/api/v2/auth/handoff/' . $code3);
    check('switched-off account -> 403 FORBIDDEN, no session', $c === 403 && errCode($j) === 'FORBIDDEN' && headerVal($hd, 'Location') === null, "$c " . json_encode($j));

    setS('api_v2_auth_on', false);
    Database::run('UPDATE admins SET is_active = 1 WHERE id = :i', ['i' => $id]);
    $code4 = ApiTokens::handoffCreate($id);
    [$c, , $j] = http('GET', $BASE . '/api/v2/auth/handoff/' . $code4);
    check('api_v2_auth_on OFF -> 404 API_OFF', $c === 404 && errCode($j) === 'API_OFF', "$c " . json_encode($j));
    check('… and the code was not spent', Database::exists('SELECT 1 FROM api_handoffs WHERE code_hash = :h AND used_at IS NULL', ['h' => hash('sha256', $code4)]));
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
