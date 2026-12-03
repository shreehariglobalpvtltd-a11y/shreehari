<?php
/**
 * =====================================================================
 *  op1-ops-api-test.php - Part 4 staff / admin operations over real HTTP
 *  (3 Dec 2026, op1, Session A).
 *
 *  Against the dev server of this tree (argv[1], else SHG_V2_BASE, else APP_URL)
 *  on a local test DB. Nothing is sent anywhere. Every switch, row and file it
 *  touches is put back (also from a shutdown function).
 *
 *    a  switches OFF (api_v2_ops_on, ops_maintenance_on, ops_expense_photo_on) = 404 API_OFF;
 *       admin/maintenance.php says it is off
 *    b  every list works for the office (manager) and is refused (403) for an agent; 401 without sign-in
 *    c  CSV = UTF-8 BOM + header row; PDF = %PDF; downloads need reports.export
 *    d  refund list: read only - no write route, POST / PUT / DELETE = 405, refund data unchanged
 *    e  expense with a bill photo: 201, resend = same line, photo behind the login, bad image = 422 and no line
 *    f  crew assign through the admin pages' rule (audited, put back)
 *    g  maintenance add / list / photo / remove (soft, audited)
 *    h  admin/easy-settings.php shows the three switches
 *    i  review fixes: an 'official' (payments.view only) is refused the day account (the
 *       api/day-close.php door); an agent GRANTED chalani.export / refunds.view / drivers.view
 *       still gets 403 on the whole-bus lists; a stored file that is not a picture = 404, not 500
 *
 *     php -c .claude/php-dev.ini -d extension=php_sodium.dll tests/op1-ops-api-test.php [base-url]
 * =====================================================================
 */
declare(strict_types=1);
if (PHP_SAPI !== 'cli') { http_response_code(403); exit('CLI only.'); }

/* ---------- child: render an admin page as a signed-in admin (like tests/i4-easy-settings-test.php) */
if (($argv[1] ?? '') === '--child') {
    $cfg  = json_decode((string) base64_decode((string) ($argv[2] ?? '')), true) ?: [];
    $page = (string) ($cfg['page'] ?? 'maintenance.php');
    $_SERVER['REQUEST_METHOD'] = 'GET';
    $_SERVER['SCRIPT_NAME']    = '/admin/' . $page;
    $_SERVER['REQUEST_URI']    = '/admin/' . $page;
    $_SERVER['HTTP_HOST']      = 'localhost';
    $_GET = (array) ($cfg['get'] ?? []);
    define('SHG_APP', true);
    require_once dirname(__DIR__) . '/includes/bootstrap.php';
    $a = Database::fetch('SELECT * FROM admins WHERE id = :i', ['i' => (int) ($cfg['admin'] ?? 0)]);
    if ($a === null) { fwrite(STDERR, "no admin\n"); exit(2); }
    $_SESSION[ADMIN_SESSION_KEY] = [
        'id' => (int) $a['id'], 'username' => (string) $a['username'], 'full_name' => (string) ($a['full_name'] ?? ''),
        'role' => (string) $a['role'], 'permissions' => jsonColumn($a['permissions'] ?? null), 'last_seen' => time(), 'qk_ok' => true,
    ];
    require dirname(__DIR__) . '/admin/' . basename($page);
    exit(0);
}

define('SHG_APP', true);
require_once dirname(__DIR__) . '/includes/bootstrap.php';
require_once INCLUDE_PATH . '/apiv2.php';
require_once INCLUDE_PATH . '/apitokens.php';
require_once INCLUDE_PATH . '/opsops.php';
require_once INCLUDE_PATH . '/branchcash.php';

/* only ever on a local test database */
if (stripos((string) DB_NAME, 'test') === false || strtolower((string) (defined('APP_ENV') ? APP_ENV : '')) === 'production') {
    echo "  SKIP  not a test database (DB_NAME must contain 'test', APP_ENV not production)\n0 passed, 0 failed\n";
    exit(0);
}
$BASE = rtrim($argv[1] ?? (getenv('SHG_V2_BASE') ?: APP_URL), '/');

set_exception_handler(static function (Throwable $e): void {
    echo "\n  UNCAUGHT " . get_class($e) . ': ' . $e->getMessage() . "\n" . $e->getTraceAsString() . "\n\nFAILED: 1 (uncaught)\n";
    exit(1);
});
$PASS = 0; $FAIL = 0;
function check(string $l, bool $ok, string $extra = ''): void {
    global $PASS, $FAIL;
    if ($ok) { $PASS++; echo "  PASS  $l\n"; }
    else     { $FAIL++; echo "  FAIL  $l" . ($extra !== '' ? ' - ' . mb_substr($extra, 0, 400) : '') . "\n"; }
}
function section(string $s): void { echo "-- $s --\n"; }

/** @return array{0:int,1:string,2:?array,3:string} code, body, json, headers */
function http(string $method, string $url, mixed $body = null, array $hdr = []): array {
    $ch = curl_init($url);
    $h = array_merge(['Accept: application/json'], $hdr);
    $opt = [CURLOPT_RETURNTRANSFER => true, CURLOPT_TIMEOUT => 60, CURLOPT_NOPROXY => '*', CURLOPT_CUSTOMREQUEST => $method,
            CURLOPT_FOLLOWLOCATION => false, CURLOPT_HEADER => true];
    if (is_array($body) && array_filter($body, static fn($v): bool => $v instanceof CURLFile) !== []) {
        $opt[CURLOPT_POSTFIELDS] = $body;   // multipart
    } elseif ($body !== null) {
        $opt[CURLOPT_POSTFIELDS] = json_encode($body);
        $h[] = 'Content-Type: application/json';
    }
    $opt[CURLOPT_HTTPHEADER] = $h;
    curl_setopt_array($ch, $opt);
    $raw = (string) curl_exec($ch);
    $code = (int) curl_getinfo($ch, CURLINFO_HTTP_CODE);
    $hs = (int) curl_getinfo($ch, CURLINFO_HEADER_SIZE);
    curl_close($ch);
    $txt = substr($raw, $hs);
    return [$code, $txt, json_decode($txt, true), substr($raw, 0, $hs)];
}
function v2(string $method, string $path, ?string $tok = null, mixed $body = null): array {
    global $BASE;
    return http($method, $BASE . '/api/v2' . $path, $body, $tok !== null ? ['Authorization: Bearer ' . $tok, 'X-SHG-Device: op1-test-device'] : []);
}
function errCode(?array $j): string { return (string) ($j['error']['code'] ?? ''); }
function setS(string $k, string $v): void { Settings::set($k, $v, 'bool', 'api_v2', false); Settings::flush(); }
function clearLimits(): void { Database::run("DELETE FROM rate_limits WHERE bucket LIKE 'v2\\_%'"); }
function uuid4(): string {
    $b = random_bytes(16);
    $b[6] = chr((ord($b[6]) & 0x0f) | 0x40);
    $b[8] = chr((ord($b[8]) & 0x3f) | 0x80);
    return vsprintf('%s%s-%s-%s-%s-%s%s%s', str_split(bin2hex($b), 4));
}
function page(array $cfg): string {
    $ini = php_ini_loaded_file();
    $cmd = escapeshellarg(PHP_BINARY) . ($ini ? ' -c ' . escapeshellarg($ini) : '') . ' -d extension=php_sodium.dll ' . escapeshellarg(__FILE__)
         . ' --child ' . escapeshellarg(base64_encode((string) json_encode($cfg)));
    $p = proc_open($cmd, [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes);
    if (!is_resource($p)) { return ''; }
    $out = (string) stream_get_contents($pipes[1]) . (string) stream_get_contents($pipes[2]);
    fclose($pipes[1]); fclose($pipes[2]); proc_close($p);
    return $out;
}

/* ---------- what this test changes, and how it is put back */
$KEYS = ['api_v2_on', 'api_v2_auth_on', 'api_v2_ops_on', 'ops_maintenance_on', 'ops_expense_photo_on', 'login_password_free_on',
         'api_v2_admin_bearer_on'];   // ap26: sec1 - manager / accountant app tokens only through the office door + this switch
$saved = [];
foreach ($KEYS as $k) { $saved[$k] = Database::fetch('SELECT * FROM settings WHERE skey = :k', ['k' => $k]); }
$T = ['admins' => [], 'sched' => [], 'driver' => [], 'files' => [], 'audit_from' => (int) Database::scalar('SELECT COALESCE(MAX(id), 0) FROM audit_logs', [], 0)];

$restore = static function () use (&$saved, &$T): void {
    static $done = false;
    if ($done) { return; }
    $done = true;
    foreach ($saved as $k => $row) {
        if ($row === null) {
            Database::run('DELETE FROM settings WHERE skey = :k', ['k' => $k]);
        } else {
            Database::run('UPDATE settings SET svalue = :v WHERE skey = :k', ['v' => $row['svalue'], 'k' => $k]);
        }
    }
    try { Settings::flush(); } catch (Throwable $e) {}
    foreach ($T['sched'] as $sid => $drv) {
        Database::run('UPDATE schedules SET driver_id = :d WHERE id = :i', ['d' => $drv, 'i' => $sid]);
    }
    foreach ($T['driver'] as $did => $bus) {
        Database::run('UPDATE drivers SET bus_id = :b WHERE id = :i', ['b' => $bus, 'i' => $did]);
    }
    $ids = array_map('intval', $T['admins']);
    foreach (Database::fetchAll("SELECT id FROM admins WHERE username IN ('op1_mgr', 'op1_agent', 'op1_counter', 'op1_acct', 'op1_official', 'op1_agent2')") as $r) {
        $ids[] = (int) $r['id'];
    }
    $ids = array_values(array_unique($ids));
    foreach ($ids as $i) {
        foreach (Database::fetchAll('SELECT ph.path FROM ops_expense_photos ph JOIN counter_day_lines l ON l.id = ph.line_id WHERE l.created_by = :i', ['i' => $i]) as $p) {
            $T['files'][] = (string) $p['path'];
        }
        foreach (Database::fetchAll('SELECT photo FROM vehicle_maintenance WHERE created_by = :i AND photo IS NOT NULL', ['i' => $i]) as $p) {
            $T['files'][] = (string) $p['photo'];
        }
        Database::run('DELETE ph FROM ops_expense_photos ph JOIN counter_day_lines l ON l.id = ph.line_id WHERE l.created_by = :i', ['i' => $i]);
        Database::run('DELETE FROM counter_day_lines WHERE created_by = :i', ['i' => $i]);
        Database::run('DELETE FROM vehicle_maintenance WHERE created_by = :i', ['i' => $i]);
        foreach (['api_tokens' => "subject_kind = 'staff' AND subject_id = :i", 'trusted_devices' => "subject = 'staff' AND subject_id = :i",
                  'login_events' => "subject = 'staff' AND subject_id = :i", 'admin_sessions' => 'admin_id = :i'] as $t => $w) {
            try { Database::run("DELETE FROM $t WHERE $w", ['i' => $i]); } catch (Throwable $e) {}
        }
        try { Database::run('DELETE FROM counter_days WHERE day_key LIKE :k', ['k' => '%|AG:' . $i]); } catch (Throwable $e) {}
        Database::run('DELETE FROM admins WHERE id = :i', ['i' => $i]);
    }
    foreach (array_unique($T['files']) as $rel) {
        $f = OpsPhoto::file($rel);
        if ($f !== null) { @unlink($f); }
    }
    Database::run("DELETE FROM audit_logs WHERE id > :a AND action IN ('trip.assign_driver', 'driver.update', 'dayclose.line_photo', 'maintenance.add', 'maintenance.remove', 'dayclose.line')",
        ['a' => $T['audit_from']]);
    Database::run("DELETE FROM ticket_edit_audit WHERE changed_by = 'op1-test' AND field_changed = 'cancel_request'");
    clearLimits();
};
register_shutdown_function($restore);

echo "\n=== op1 Part 4 ops API over HTTP ($BASE) ===\n\n";
[$c] = http('GET', $BASE . '/api/csrf.php');
if ($c === 0) { echo "  dev server not reachable at $BASE\n"; exit(1); }
if (!VehicleMaint::ready() || !OpsExpense::ready()) {
    echo "  FAIL  apply database/upgrade-2026-12-03-op1-ops.sql first\n\nFAILED: 1\n";
    exit(1);
}
clearLimits();
foreach (Database::fetchAll("SELECT id FROM admins WHERE username IN ('op1_mgr', 'op1_agent', 'op1_counter', 'op1_acct', 'op1_official', 'op1_agent2')") as $r) { $T['admins'][] = (int) $r['id']; }
(static function () use (&$T): void {
    foreach ($T['admins'] as $i) {
        Database::run('DELETE ph FROM ops_expense_photos ph JOIN counter_day_lines l ON l.id = ph.line_id WHERE l.created_by = :i', ['i' => $i]);
        Database::run('DELETE FROM counter_day_lines WHERE created_by = :i', ['i' => $i]);
        Database::run('DELETE FROM vehicle_maintenance WHERE created_by = :i', ['i' => $i]);
        Database::run("DELETE FROM api_tokens WHERE subject_kind = 'staff' AND subject_id = :i", ['i' => $i]);
        Database::run('DELETE FROM admins WHERE id = :i', ['i' => $i]);
    }
    $T['admins'] = [];
})();

/* ---------- test people: the office (manager), an accountant, a counter and an agent */
$mk = static function (string $user, string $role) use (&$T): int {
    $id = (int) Database::insert('admins', ['username' => $user, 'password_hash' => password_hash(bin2hex(random_bytes(8)), PASSWORD_DEFAULT),
        'full_name' => 'Op1 ' . ucfirst($role), 'role' => $role, 'is_active' => 1, 'must_change_pw' => 0]);
    $T['admins'][] = $id;
    return $id;
};
$mgrId = $mk('op1_mgr', 'manager');
$agId  = $mk('op1_agent', 'agent');
$coId  = $mk('op1_counter', 'counter');
$acId  = $mk('op1_acct', 'accountant');
$ofId  = $mk('op1_official', 'official');
$ag2Id = $mk('op1_agent2', 'agent');
/* the super-admin's per-admin grant (admins.permissions): the agent now HOLDS the routes' permissions */
Database::run('UPDATE admins SET permissions = :p WHERE id = :i',
    ['p' => json_encode(['chalani.export', 'refunds.view', 'drivers.view', 'buses.view']), 'i' => $ag2Id]);
$tok = [
    /* ap26 (sec1): an office role's token is minted by POST /auth/admin/token = door 'admin2fa' */
    'mgr'     => ApiTokens::issue('staff', $mgrId, 'manager', 0, 'admin2fa')['access_token'],
    'agent'   => ApiTokens::issue('staff', $agId, 'agent', 0, 'staff')['access_token'],
    'counter' => ApiTokens::issue('staff', $coId, 'counter', 0, 'staff')['access_token'],
    'acct'    => ApiTokens::issue('staff', $acId, 'accountant', 0, 'admin2fa')['access_token'],
    'official' => ApiTokens::issue('staff', $ofId, 'official', 0, 'staff')['access_token'],
    'agent2'  => ApiTokens::issue('staff', $ag2Id, 'agent', 0, 'staff')['access_token'],
];

$sched = Database::fetch(
    "SELECT bl.schedule_id AS id, s.travel_date, s.driver_id, COALESCE(s.bus_id, r.bus_id) AS bus_id
       FROM booking_passengers bp JOIN booking_legs bl ON bl.id = bp.leg_id JOIN bookings b ON b.id = bp.booking_id
       JOIN schedules s ON s.id = bl.schedule_id JOIN routes r ON r.id = s.route_id
      WHERE r.is_active = 1 AND b.status IN ('confirmed','pending','completed') ORDER BY s.travel_date DESC LIMIT 1")
    ?? Database::fetch('SELECT s.id, s.travel_date, s.driver_id, COALESCE(s.bus_id, r.bus_id) AS bus_id FROM schedules s JOIN routes r ON r.id = s.route_id WHERE r.is_active = 1 ORDER BY s.id DESC LIMIT 1');
$SID  = (int) ($sched['id'] ?? 0);
$SDAY = (string) ($sched['travel_date'] ?? todayISO());
$driver = Database::fetch('SELECT id, bus_id FROM drivers WHERE is_active = 1 ORDER BY id LIMIT 1');
$busId = (int) Database::scalar('SELECT id FROM buses WHERE is_active = 1 ORDER BY id LIMIT 1', [], 0);

/* the GET lists of Part 4 (path => what an office person gets) */
$LISTS = [
    '/ops/departures?date=' . $SDAY       => 'departures',
    '/ops/manifest?schedule_id=' . $SID   => 'passengers',
    '/ops/collections/forms'               => 'forms',
    '/ops/collections/ho'                  => 'rows',
    '/ops/collections/day-close'           => 'rows',
    '/ops/refunds'                         => 'items',
    '/ops/expenses'                        => 'lines',
    '/ops/crew?date=' . $SDAY             => 'departures',
    '/ops/maintenance'                     => 'items',
];

try {
    /* ================================================================ a */
    section('a  switches OFF = 404 API_OFF, the page says off');
    setS('api_v2_on', '0'); setS('api_v2_auth_on', '1'); setS('login_password_free_on', '1'); setS('api_v2_admin_bearer_on', '1');
    setS('api_v2_ops_on', '0'); setS('ops_maintenance_on', '0'); setS('ops_expense_photo_on', '0');
    [$c, , $j] = v2('GET', '/ops/refunds', $tok['mgr']);
    check('api_v2_on OFF: /ops/refunds = 404 API_OFF', $c === 404 && errCode($j) === 'API_OFF', "$c " . json_encode($j));
    setS('api_v2_on', '1');
    foreach (array_keys($LISTS) as $p) {
        [$c, , $j] = v2('GET', $p, $tok['mgr']);
        check("api_v2_ops_on OFF: GET $p = 404 API_OFF", $c === 404 && errCode($j) === 'API_OFF', "$c " . json_encode($j));
    }
    [$c, , $j] = v2('POST', '/ops/crew/assign', $tok['mgr'], ['schedule_id' => $SID, 'driver_id' => 0]);
    check('OFF: POST /ops/crew/assign = 404 API_OFF (no change)', $c === 404 && errCode($j) === 'API_OFF', "$c " . json_encode($j));
    [$c, , $j] = v2('POST', '/ops/expenses', $tok['mgr'], ['amount' => 10]);
    check('OFF: POST /ops/expenses = 404 API_OFF', $c === 404 && errCode($j) === 'API_OFF', "$c " . json_encode($j));
    /* the master on, a feature switch still off */
    setS('api_v2_ops_on', '1');
    [$c, , $j] = v2('GET', '/ops/maintenance', $tok['mgr']);
    check('ops_maintenance_on OFF: GET /ops/maintenance = 404 API_OFF', $c === 404 && errCode($j) === 'API_OFF', "$c " . json_encode($j));
    [$c, , $j] = v2('POST', '/ops/maintenance', $tok['mgr'], ['bus_id' => $busId, 'cost' => 1]);
    check('ops_maintenance_on OFF: POST /ops/maintenance = 404 API_OFF', $c === 404 && errCode($j) === 'API_OFF', "$c " . json_encode($j));
    [$c, , $j] = v2('POST', '/ops/expenses', $tok['mgr'], ['amount' => 10]);
    check('ops_expense_photo_on OFF: POST /ops/expenses = 404 API_OFF', $c === 404 && errCode($j) === 'API_OFF', "$c " . json_encode($j));
    [$c, , $j] = v2('GET', '/ops/expenses/1/photo', $tok['mgr']);
    check('ops_expense_photo_on OFF: GET /ops/expenses/1/photo = 404 API_OFF', $c === 404 && errCode($j) === 'API_OFF', "$c " . json_encode($j));
    /* a feature switch on with the master off is still off */
    setS('api_v2_ops_on', '0'); setS('ops_maintenance_on', '1');
    [$c, , $j] = v2('GET', '/ops/maintenance', $tok['mgr']);
    check('ops_maintenance_on ON but api_v2_ops_on OFF = 404 API_OFF', $c === 404 && errCode($j) === 'API_OFF', "$c " . json_encode($j));
    setS('ops_maintenance_on', '0');
    $h = page(['admin' => $mgrId, 'page' => 'maintenance.php']);
    check('admin/maintenance.php OFF: says it is off (vm-off), no form', str_contains($h, 'id="vm-off"') && str_contains($h, 'ops_maintenance_on') && !str_contains($h, 'id="vm-add"'), mb_substr(strip_tags($h), 0, 300));

    /* ================================================================ b */
    section('b  office works, agent refused, no sign-in = 401');
    setS('api_v2_ops_on', '1'); setS('ops_maintenance_on', '1'); setS('ops_expense_photo_on', '1');
    clearLimits();
    foreach ($LISTS as $p => $key) {
        [$c, , $j] = v2('GET', $p, $tok['mgr']);
        check("office: GET $p = 200 with '$key'", $c === 200 && ($j['ok'] ?? false) === true && is_array($j['data'][$key] ?? null), "$c " . mb_substr((string) json_encode($j), 0, 300));
        [$c, , $j] = v2('GET', $p, $tok['agent']);
        check("agent: GET $p = 403 FORBIDDEN", $c === 403 && errCode($j) === 'FORBIDDEN', "$c " . json_encode($j));
        [$c, , $j] = v2('GET', $p, null);
        check("no sign-in: GET $p = 401", $c === 401 && errCode($j) === 'AUTH_REQUIRED', "$c " . json_encode($j));
    }
    foreach (['POST /ops/crew/assign' => ['schedule_id' => $SID, 'driver_id' => 0], 'POST /ops/crew/bus' => ['driver_id' => 1, 'bus_id' => 0],
              'POST /ops/maintenance' => ['bus_id' => $busId, 'cost' => 1], 'DELETE /ops/maintenance/1' => null] as $r => $b) {
        [$m, $p] = explode(' ', $r, 2);
        [$c, , $j] = v2($m, $p, $tok['agent'], $b);
        check("agent: $r = 403", $c === 403 && errCode($j) === 'FORBIDDEN', "$c " . json_encode($j));
    }
    /* a counter: its own chalani yes, the office's collection board no */
    [$c, , $j] = v2('GET', '/ops/manifest?schedule_id=' . $SID, $tok['counter']);
    check('counter: GET /ops/manifest = 200 (chalani.export)', $c === 200, "$c " . json_encode($j));
    [$c, , $j] = v2('GET', '/ops/collections/day-close', $tok['counter']);
    check('counter: GET /ops/collections/day-close = 403', $c === 403 && errCode($j) === 'FORBIDDEN', "$c " . json_encode($j));
    [$c, , $j] = v2('GET', '/ops/expenses', $tok['counter']);
    check('counter: GET /ops/expenses = its own desk only', $c === 200 && (string) ($j['data']['desk'] ?? '') === CounterShift::dayKeyFor($coId), "$c " . json_encode($j['data'] ?? $j));
    [$c, , $j] = v2('GET', '/ops/expenses?desk=MSA', $tok['counter']);
    check('counter: GET /ops/expenses?desk=<other> = 403', $c === 403 && errCode($j) === 'FORBIDDEN', "$c " . json_encode($j));
    /* manifest shape */
    [$c, , $j] = v2('GET', '/ops/manifest?schedule_id=' . $SID, $tok['mgr']);
    $sum = $j['data']['summary'] ?? [];
    check('manifest: trip + summary + places', $c === 200 && (int) ($j['data']['trip']['schedule_id'] ?? 0) === $SID
        && (int) ($sum['passengers'] ?? -1) === count($j['data']['passengers'] ?? []) && is_array($j['data']['places'] ?? null), json_encode($j['data'] ?? $j));
    if (($j['data']['places'] ?? []) !== []) {
        $pl = $j['data']['places'][0];
        [$c, , $j2] = v2('GET', '/ops/manifest?schedule_id=' . $SID . '&place=' . rawurlencode((string) $pl['no']), $tok['mgr']);
        check('manifest ?place=<no>: only that place', $c === 200 && count($j2['data']['passengers'] ?? []) === (int) $pl['pax']
            && (int) ($j2['data']['summary']['passengers'] ?? -1) === (int) $pl['pax'], json_encode($j2['data'] ?? $j2));
    }
    [$c, , $j] = v2('GET', '/ops/manifest', $tok['mgr']);
    check('manifest without schedule_id = 422 VALIDATION', $c === 422 && errCode($j) === 'VALIDATION', "$c " . json_encode($j));
    [$c, , $j] = v2('GET', '/ops/collections/forms?date=2999-01-01', $tok['mgr']);
    check('collections: a future day = 422', $c === 422 && errCode($j) === 'VALIDATION', "$c " . json_encode($j));

    /* ================================================================ c */
    section('c  CSV (BOM + header row) and PDF');
    $CSV = [
        '/ops/departures?date=' . $SDAY       => null,   // json only
        '/ops/manifest?schedule_id=' . $SID   => 'Seat,Name,Age,Gender,Phone,PNR',
        '/ops/collections/forms'               => 'Date,Desk,Bus,Status',
        '/ops/collections/ho'                  => 'Date,Desk,Counter,Forms',
        '/ops/collections/day-close'           => '',
        '/ops/refunds'                         => 'PNR,"Travel date",Booking,"Refund status"',
        '/ops/expenses'                        => 'Date,Where,"Desk / bus",Kind',
        '/ops/crew?date=' . $SDAY             => 'Date,Time,Route,Bus,Driver',
        '/ops/maintenance'                     => 'Date,Bus,Km,Kind,Cost',
    ];
    foreach ($CSV as $p => $head) {
        if ($head === null) { continue; }
        $u = $p . (str_contains($p, '?') ? '&' : '?') . 'format=csv';
        [$c, $body, , $hd] = v2('GET', $u, $tok['mgr']);
        $first = strtok(substr($body, 3), "\r\n");
        check("CSV $p: 200, text/csv, BOM, header row", $c === 200 && stripos($hd, 'text/csv') !== false && str_starts_with($body, "\xEF\xBB\xBF")
            && is_string($first) && ($head === '' ? $first !== '' : str_starts_with($first, $head)), "$c " . mb_substr($hd . $body, 0, 300));
    }
    foreach (['/ops/manifest?schedule_id=' . $SID, '/ops/manifest?schedule_id=' . $SID . '&place=1', '/ops/collections/forms', '/ops/collections/ho',
              '/ops/collections/day-close', '/ops/refunds', '/ops/expenses', '/ops/crew?date=' . $SDAY, '/ops/maintenance'] as $p) {
        $u = $p . (str_contains($p, '?') ? '&' : '?') . 'format=pdf';
        [$c, $body, , $hd] = v2('GET', $u, $tok['mgr']);
        check("PDF $p: 200, application/pdf, %PDF", $c === 200 && stripos($hd, 'application/pdf') !== false && str_starts_with($body, '%PDF'), "$c " . mb_substr($hd . $body, 0, 300));
    }
    /* an accountant reads reports but has no reports.export? (it does) - a counter has no reports.export */
    [$c, , $j] = v2('GET', '/ops/expenses?format=csv', $tok['counter']);
    check('counter (no reports.export): CSV = 403', $c === 403 && errCode($j) === 'FORBIDDEN', "$c " . json_encode($j));
    [$c, $body] = v2('GET', '/ops/manifest?schedule_id=' . $SID . '&format=csv', $tok['counter']);
    check('counter: the chalani CSV is its own permission (chalani.export) = 200', $c === 200 && str_starts_with($body, "\xEF\xBB\xBF"), "$c " . mb_substr($body, 0, 200));
    [$c, , $j] = v2('GET', '/ops/refunds?format=xls', $tok['mgr']);
    check('an unknown format = JSON (no download)', $c === 200 && is_array($j['data']['items'] ?? null), "$c " . mb_substr((string) json_encode($j), 0, 200));

    /* ================================================================ d */
    section('d  refund list is read only');
    $routes = require dirname(__DIR__) . '/api/v2/routes.php';
    $writes = array_filter(array_keys($routes), static fn(string $k): bool => preg_match('#^(POST|PUT|PATCH|DELETE) /ops/refunds#', $k) === 1);
    check('no write route under /ops/refunds', $writes === [] && isset($routes['GET /ops/refunds']), implode(', ', $writes));
    $sum = static fn(): string => (string) Database::scalar(
        "SELECT CONCAT(COUNT(*), ':', COALESCE(SUM(CRC32(CONCAT_WS('|', id, status, refund_status, refund_amount, COALESCE(refund_ref, ''), COALESCE(cancelled_at, '')))), 0)) FROM bookings", [], '');
    $before = $sum();
    foreach (['POST', 'PUT', 'PATCH', 'DELETE'] as $m) {
        [$c, , $j] = v2($m, '/ops/refunds', $tok['mgr'], ['booking_id' => 1, 'refund_status' => 'processed', 'refund_amount' => 1]);
        check("$m /ops/refunds = 405 METHOD_NOT_ALLOWED", $c === 405 && errCode($j) === 'METHOD_NOT_ALLOWED', "$c " . json_encode($j));
    }
    foreach (['pending', 'processed', 'denied'] as $st) {
        [$c, , $j] = v2('GET', '/ops/refunds?status=' . $st . '&limit=5', $tok['mgr']);
        $it = $j['data']['items'] ?? null;
        $ok = $c === 200 && ($j['data']['read_only'] ?? false) === true && is_array($it);
        foreach ((array) $it as $r) {
            $ok = $ok && $r['refund_status'] === $st && isset($r['amount']['paid'], $r['amount']['refund'], $r['paid_by']['name'], $r['how']['method'], $r['contact']['phone']);
        }
        check("GET /ops/refunds?status=$st: read_only, amount / who paid / how / contact", $ok, "$c " . mb_substr((string) json_encode($j), 0, 300));
    }
    /* an open cancel request (as Quick Edit / WhatsApp writes it) shows on the list, nothing about it changes */
    $bk = Database::fetch('SELECT id, pnr FROM bookings ORDER BY id DESC LIMIT 1');
    $reqId = $bk !== null ? (int) Database::insert('ticket_edit_audit', ['booking_id' => (int) $bk['id'], 'pnr' => (string) $bk['pnr'],
        'field_changed' => 'cancel_request', 'old_value' => null, 'new_value' => 'cancel', 'changed_by' => 'op1-test', 'outcome' => 'requested',
        'detail' => 'op1 test request']) : 0;
    [$c, , $j] = v2('GET', '/ops/refunds?kind=requests', $tok['mgr']);
    $got = array_values(array_filter($j['data']['items'] ?? [], static fn(array $r): bool => (int) $r['id'] === $reqId));
    check('GET /ops/refunds?kind=requests = 200 with the open request (who paid, how, contact)', $c === 200 && ($j['data']['kind'] ?? '') === 'requests'
        && count($got) === 1 && isset($got[0]['amount']['paid'], $got[0]['paid_by']['name'], $got[0]['how']['method'], $got[0]['contact']['phone'])
        && $got[0]['requested_at'] !== '', "$c " . mb_substr((string) json_encode($j), 0, 400));
    check('... the request row is unchanged', (string) Database::scalar('SELECT outcome FROM ticket_edit_audit WHERE id = :i', ['i' => $reqId], '') === 'requested');
    [$c, $body] = v2('GET', '/ops/refunds?kind=requests&format=csv', $tok['mgr']);
    check('cancel requests CSV: BOM + header + the request', $c === 200 && str_starts_with($body, "\xEF\xBB\xBFPNR,") && str_contains($body, 'op1 test request'), "$c " . mb_substr($body, 0, 200));
    [$c, , $j] = v2('GET', '/ops/refunds?status=bogus', $tok['mgr']);
    check('a bad status = 422', $c === 422 && errCode($j) === 'VALIDATION', "$c " . json_encode($j));
    [$c, , $j] = v2('GET', '/ops/refunds?limit=2', $tok['mgr']);
    $next = $j['meta']['next_cursor'] ?? ($j['data']['next_cursor'] ?? null);
    check('refunds page of 2', $c === 200 && count($j['data']['items'] ?? []) <= 2, "$c " . json_encode($j['meta'] ?? []));
    check('refund data unchanged by every call above', $sum() === $before, $before . ' -> ' . $sum());

    /* ================================================================ e */
    section('e  expense with a bill photo');
    $png = (string) tempnam(sys_get_temp_dir(), 'op1png');
    $im = imagecreatetruecolor(40, 30);
    imagefilledrectangle($im, 0, 0, 39, 29, (int) imagecolorallocate($im, 200, 120, 40));
    imagepng($im, $png);
    imagedestroy($im);
    $bad = (string) tempnam(sys_get_temp_dir(), 'op1bad');
    file_put_contents($bad, "not an image\n");
    $u1 = uuid4();
    $lines0 = (int) Database::scalar('SELECT COUNT(*) FROM counter_day_lines WHERE created_by = :i', ['i' => $coId], 0);
    [$c, , $j] = v2('POST', '/ops/expenses', $tok['counter'], ['category' => 'tea', 'amount' => '55', 'note' => 'op1 test tea', 'client_uuid' => $u1]);
    check('no photo = 422 (field photo)', $c === 422 && isset($j['error']['fields']['photo']), "$c " . json_encode($j));
    [$c, , $j] = v2('POST', '/ops/expenses', $tok['counter'], ['category' => 'tea', 'amount' => '55', 'client_uuid' => $u1,
        'photo' => new CURLFile($bad, 'image/png', 'bill.png')]);
    check('a file that is not an image = 422 (field photo)', $c === 422 && isset($j['error']['fields']['photo']), "$c " . json_encode($j));
    check('... and no line was written', $c === 422 && errCode($j) === 'VALIDATION'
        && (int) Database::scalar('SELECT COUNT(*) FROM counter_day_lines WHERE created_by = :i', ['i' => $coId], 0) === $lines0, "$c " . json_encode($j));
    [$c, , $j] = v2('POST', '/ops/expenses', $tok['counter'], ['category' => 'tea', 'amount' => '55', 'note' => 'op1 test tea',
        'photo' => new CURLFile($png, 'image/png', 'bill.png')]);
    check('no client_uuid = 422 (field client_uuid)', $c === 422 && isset($j['error']['fields']['client_uuid']), "$c " . json_encode($j));
    [$c, , $j] = v2('POST', '/ops/expenses', $tok['counter'], ['category' => 'tea', 'amount' => '55', 'note' => 'op1 test tea', 'client_uuid' => $u1,
        'photo' => new CURLFile($png, 'image/png', 'bill.png')]);
    $line = $j['data']['line'] ?? [];
    $lid = (int) ($line['id'] ?? 0);
    check('counter: expense + photo = 201, has_photo', $c === 201 && $lid > 0 && ($line['has_photo'] ?? false) === true, "$c " . json_encode($j));
    $ph = Database::fetch('SELECT * FROM ops_expense_photos WHERE line_id = :l', ['l' => $lid]);
    check('photo row + re-encoded file under uploads/expenses/', $ph !== null && OpsPhoto::file((string) $ph['path']) !== null, json_encode($ph));
    check('audited dayclose.line_photo', Database::exists("SELECT 1 FROM audit_logs WHERE action = 'dayclose.line_photo' AND entity_id = :e AND id > :a", ['e' => (string) $lid, 'a' => $T['audit_from']]));
    [$c, , $j] = v2('POST', '/ops/expenses', $tok['counter'], ['category' => 'tea', 'amount' => '55', 'note' => 'op1 test tea', 'client_uuid' => $u1,
        'photo' => new CURLFile($png, 'image/png', 'bill.png')]);
    check('resend (same client_uuid) = the same line, one photo', (int) ($j['data']['line']['id'] ?? 0) === $lid
        && (int) Database::scalar('SELECT COUNT(*) FROM ops_expense_photos WHERE line_id = :l', ['l' => $lid], 0) === 1
        && (int) Database::scalar('SELECT COUNT(*) FROM counter_day_lines WHERE client_uuid = :u', ['u' => $u1], 0) === 1, "$c " . json_encode($j));
    $files = glob(rtrim(defined('UPLOAD_PATH') ? UPLOAD_PATH : ROOT_PATH . '/uploads', '/\\') . '/expenses/exp-*') ?: [];
    $mine = array_filter($files, static fn(string $f): bool => str_ends_with(str_replace('\\', '/', $f), basename((string) ($ph['path'] ?? '-'))));
    check('the resend left no second file behind', count($mine) === 1);
    [$c, $body, , $hd] = v2('GET', '/ops/expenses/' . $lid . '/photo', $tok['counter']);
    check('counter: own line photo = 200 image', $c === 200 && preg_match('#Content-Type: image/(webp|jpeg)#i', $hd) === 1 && strlen($body) > 20, "$c " . mb_substr($hd, 0, 200));
    [$c, , , $hd] = v2('GET', '/ops/expenses/' . $lid . '/photo', $tok['mgr']);
    check('office: any desk photo = 200', $c === 200 && stripos($hd, 'image/') !== false, "$c");
    [$c, , $j] = v2('GET', '/ops/expenses/' . $lid . '/photo', $tok['agent']);
    check('agent: photo = 403', $c === 403, "$c " . json_encode($j));
    [$c, , $j] = v2('GET', '/ops/expenses/' . ($lid + 999999) . '/photo', $tok['mgr']);
    check('unknown line photo = 404', $c === 404 && errCode($j) === 'NOT_FOUND', "$c " . json_encode($j));
    [$c, , $j] = v2('GET', '/ops/expenses?desk=' . rawurlencode(CounterShift::dayKeyFor($coId)), $tok['mgr']);
    $got = array_values(array_filter($j['data']['lines'] ?? [], static fn(array $l): bool => (int) $l['id'] === $lid));
    check('office list shows the line with has_photo + total', $c === 200 && count($got) === 1 && $got[0]['has_photo'] === true
        && (float) ($j['data']['totals']['desk_inr'] ?? 0) >= 55.0, "$c " . mb_substr((string) json_encode($j['data'] ?? $j), 0, 300));
    [$c, $body] = v2('GET', '/ops/expenses?format=csv&desk=' . rawurlencode(CounterShift::dayKeyFor($coId)), $tok['mgr']);
    check('expense CSV has the line (Photo = yes)', $c === 200 && str_contains($body, 'op1 test tea') && str_contains($body, ',yes,'), mb_substr($body, 0, 300));
    @unlink($png); @unlink($bad);

    /* ================================================================ f */
    section('f  crew assign (the admin pages\' rule, audited)');
    if ($SID > 0 && $driver !== null) {
        $T['sched'][$SID] = $sched['driver_id'] !== null ? (int) $sched['driver_id'] : null;
        $did = (int) $driver['id'];
        $want = (int) ($sched['driver_id'] ?? 0) === $did ? 0 : $did;
        [$c, , $j] = v2('POST', '/ops/crew/assign', $tok['mgr'], ['schedule_id' => $SID, 'driver_id' => $want]);
        $now = Database::scalar('SELECT driver_id FROM schedules WHERE id = :i', ['i' => $SID]);
        check('office: assign = 200, schedules.driver_id set', $c === 200 && ($j['data']['changed'] ?? false) === true && (int) $now === $want, "$c " . json_encode($j));
        check('audited trip.assign_driver', Database::exists("SELECT 1 FROM audit_logs WHERE action = 'trip.assign_driver' AND entity_id = :e AND id > :a", ['e' => (string) $SID, 'a' => $T['audit_from']]));
        [$c, , $j] = v2('POST', '/ops/crew/assign', $tok['mgr'], ['schedule_id' => $SID, 'driver_id' => $want]);
        check('same again = changed false', $c === 200 && ($j['data']['changed'] ?? true) === false, "$c " . json_encode($j));
        [$c, , $j] = v2('GET', '/ops/crew?date=' . $SDAY, $tok['mgr']);
        $dep = array_values(array_filter($j['data']['departures'] ?? [], static fn(array $d): bool => (int) $d['schedule_id'] === $SID));
        check('crew list shows the assigned driver', $c === 200 && count($dep) === 1 && ($want === 0 || (int) ($dep[0]['driver']['id'] ?? 0) === $want), "$c " . mb_substr((string) json_encode($dep), 0, 300));
        [$c, , $j] = v2('POST', '/ops/crew/assign', $tok['mgr'], ['schedule_id' => $SID]);
        check('no driver_id = 422', $c === 422 && errCode($j) === 'VALIDATION', "$c " . json_encode($j));
        [$c, , $j] = v2('POST', '/ops/crew/assign', $tok['mgr'], ['schedule_id' => 999999999, 'driver_id' => 0]);
        check('unknown departure = 404', $c === 404 && errCode($j) === 'NOT_FOUND', "$c " . json_encode($j));
        [$c, , $j] = v2('POST', '/ops/crew/assign', $tok['counter'], ['schedule_id' => $SID, 'driver_id' => 0]);
        check('counter (no schedules.manage): assign = 403', $c === 403, "$c " . json_encode($j));
        if (Database::fetch("SHOW COLUMNS FROM drivers LIKE 'bus_id'") !== null && $busId > 0) {
            $T['driver'][$did] = $driver['bus_id'] !== null ? (int) $driver['bus_id'] : null;
            $wantBus = (int) ($driver['bus_id'] ?? 0) === $busId ? 0 : $busId;
            [$c, , $j] = v2('POST', '/ops/crew/bus', $tok['mgr'], ['driver_id' => $did, 'bus_id' => $wantBus]);
            check('office: crew bus = 200, drivers.bus_id set + audited', $c === 200 && (int) Database::scalar('SELECT bus_id FROM drivers WHERE id = :i', ['i' => $did]) === $wantBus
                && Database::exists("SELECT 1 FROM audit_logs WHERE action = 'driver.update' AND entity_id = :e AND id > :a", ['e' => (string) $did, 'a' => $T['audit_from']]), "$c " . json_encode($j));
        }
    } else {
        check('crew: a departure + an active driver in the test DB', false, 'none found');
    }

    /* ================================================================ g */
    section('g  maintenance');
    $u2 = uuid4();
    $png2 = (string) tempnam(sys_get_temp_dir(), 'op1png');
    $im = imagecreatetruecolor(30, 30);
    imagefilledrectangle($im, 0, 0, 29, 29, (int) imagecolorallocate($im, 20, 120, 200));
    imagepng($im, $png2);
    imagedestroy($im);
    [$c, , $j] = v2('POST', '/ops/maintenance', $tok['mgr'], ['bus_id' => (string) $busId, 'date' => todayISO(), 'type' => 'oil', 'cost' => '4500', 'km' => '123456',
        'note' => 'op1 test oil', 'client_uuid' => $u2, 'photo' => new CURLFile($png2, 'image/png', 'bill.png')]);
    $mid = (int) ($j['data']['entry']['id'] ?? 0);
    check('office: add = 201, entry with photo', $c === 201 && $mid > 0 && ($j['data']['entry']['has_photo'] ?? false) === true && ($j['data']['entry']['duplicate'] ?? true) === false, "$c " . json_encode($j));
    check('audited maintenance.add', Database::exists("SELECT 1 FROM audit_logs WHERE action = 'maintenance.add' AND entity_id = :e", ['e' => (string) $mid]));
    [$c, , $j] = v2('POST', '/ops/maintenance', $tok['mgr'], ['bus_id' => $busId, 'type' => 'oil', 'cost' => 4500, 'client_uuid' => $u2]);
    check('resend (same client_uuid) = the same entry, duplicate', (int) ($j['data']['entry']['id'] ?? 0) === $mid && ($j['data']['entry']['duplicate'] ?? false) === true, "$c " . json_encode($j));
    foreach ([['bus_id' => 0, 'cost' => 1], ['bus_id' => $busId, 'cost' => -5], ['bus_id' => $busId, 'cost' => 1, 'type' => 'rocket'],
              ['bus_id' => $busId, 'cost' => 1, 'date' => '2999-01-01'], ['bus_id' => $busId, 'cost' => 1, 'client_uuid' => 'nope']] as $bad2) {
        [$c, , $j] = v2('POST', '/ops/maintenance', $tok['mgr'], $bad2);
        check('bad input ' . json_encode($bad2) . ' = 422', $c === 422 && errCode($j) === 'VALIDATION' && ($j['error']['fields'] ?? []) !== [], "$c " . json_encode($j));
    }
    [$c, , $j] = v2('POST', '/ops/maintenance', $tok['acct'], ['bus_id' => $busId, 'cost' => 1]);
    check('accountant (no buses.edit): add = 403', $c === 403, "$c " . json_encode($j));
    [$c, , $j] = v2('GET', '/ops/maintenance?bus_id=' . $busId, $tok['mgr']);
    $got = array_values(array_filter($j['data']['items'] ?? [], static fn(array $r): bool => (int) $r['id'] === $mid));
    check('list by bus shows it + totals by currency', $c === 200 && count($got) === 1 && (int) $got[0]['km'] === 123456 && isset($j['data']['totals']['cost']['INR']), "$c " . mb_substr((string) json_encode($j['data'] ?? $j), 0, 300));
    [$c, , , $hd] = v2('GET', '/ops/maintenance/' . $mid . '/photo', $tok['mgr']);
    check('photo = 200 image', $c === 200 && stripos($hd, 'image/') !== false, "$c");
    $h = page(['admin' => $mgrId, 'page' => 'maintenance.php']);
    check('admin/maintenance.php ON: form + the entry', str_contains($h, 'id="vm-add"') && str_contains($h, 'op1 test oil') && !str_contains($h, 'id="vm-off"'), mb_substr(strip_tags($h), 0, 300));
    $h = page(['admin' => $agId, 'page' => 'maintenance.php']);
    check('admin/maintenance.php: an agent never sees the log (the role refusal page)', str_contains($h, 'This page is not for your role')
        && !str_contains($h, 'op1 test oil') && !str_contains($h, 'id="vm-add"'), mb_substr(strip_tags($h), 0, 200));
    [$c, , $j] = v2('DELETE', '/ops/maintenance/' . $mid, $tok['mgr']);
    check('remove = 200 (soft) + audited', $c === 200 && ($j['data']['changed'] ?? false) === true
        && Database::scalar('SELECT deleted_at FROM vehicle_maintenance WHERE id = :i', ['i' => $mid]) !== null
        && Database::exists("SELECT 1 FROM audit_logs WHERE action = 'maintenance.remove' AND entity_id = :e", ['e' => (string) $mid]), "$c " . json_encode($j));
    [$c, , $j] = v2('DELETE', '/ops/maintenance/' . $mid, $tok['mgr']);
    check('remove again = 200, changed false', $c === 200 && ($j['data']['changed'] ?? true) === false, "$c " . json_encode($j));
    [$c, , $j] = v2('GET', '/ops/maintenance/' . $mid . '/photo', $tok['mgr']);
    check('a removed entry\'s photo = 404 NOT_FOUND', $c === 404 && errCode($j) === 'NOT_FOUND', "$c " . json_encode($j));
    [$c, , $j] = v2('GET', '/ops/maintenance?bus_id=' . $busId, $tok['mgr']);
    check('a removed entry leaves the list', $c === 200 && is_array($j['data']['items'] ?? null)
        && array_filter($j['data']['items'], static fn(array $r): bool => (int) $r['id'] === $mid) === [], "$c " . json_encode($j['data']['items'] ?? $j));
    [$c, , $j] = v2('DELETE', '/ops/maintenance/999999999', $tok['mgr']);
    check('remove unknown = 404', $c === 404 && errCode($j) === 'NOT_FOUND', "$c " . json_encode($j));
    @unlink($png2);

    /* ================================================================ h */
    section('h  easy settings show the three switches');
    $super = (int) Database::scalar("SELECT id FROM admins WHERE role = 'superadmin' AND is_active = 1 AND must_change_pw = 0 ORDER BY id LIMIT 1", [], 0);
    if ($super > 0) {
        $h = page(['admin' => $super, 'page' => 'easy-settings.php']);
        foreach (['api_v2_ops_on', 'ops_maintenance_on', 'ops_expense_photo_on'] as $k) {
            check("easy-settings lists $k", str_contains($h, $k), mb_substr(strip_tags($h), 0, 200));
        }
    } else {
        echo "  SKIP  no super-admin in this DB for the easy-settings page\n";
    }

    /* ================================================================ i */
    section('i  review fixes: the day account door, agent scope, a bad stored file');
    setS('api_v2_ops_on', '1'); setS('ops_maintenance_on', '1'); setS('ops_expense_photo_on', '1');
    clearLimits();
    /* an official holds payments.view (the routes' permission) but not the day account (api/day-close.php: bookings.view or a checker) */
    $png3 = (string) tempnam(sys_get_temp_dir(), 'op1png');
    $im = imagecreatetruecolor(20, 20);
    imagefilledrectangle($im, 0, 0, 19, 19, (int) imagecolorallocate($im, 90, 160, 60));
    imagepng($im, $png3);
    imagedestroy($im);
    $ofLines = static fn(): int => (int) Database::scalar('SELECT COUNT(*) FROM counter_day_lines WHERE created_by = :i', ['i' => $ofId], 0);
    [$c, , $j] = v2('POST', '/ops/expenses', $tok['official'], ['category' => 'tea', 'amount' => '40', 'note' => 'op1 official tea', 'client_uuid' => uuid4(),
        'photo' => new CURLFile($png3, 'image/png', 'bill.png')]);
    check('official (payments.view only): POST /ops/expenses = 403 FORBIDDEN', $c === 403 && errCode($j) === 'FORBIDDEN', "$c " . json_encode($j));
    check('... and no line was written for the official', $c === 403 && $ofLines() === 0);
    [$c, , $j] = v2('GET', '/ops/expenses', $tok['official']);
    check('official: GET /ops/expenses = 403 FORBIDDEN', $c === 403 && errCode($j) === 'FORBIDDEN', "$c " . json_encode($j));
    if ($lid > 0) {
        [$c, , $j] = v2('GET', '/ops/expenses/' . $lid . '/photo', $tok['official']);
        check('official: GET /ops/expenses/{id}/photo = 403 FORBIDDEN', $c === 403 && errCode($j) === 'FORBIDDEN', "$c " . json_encode($j));
    }
    [$c, , $j] = v2('GET', '/ops/expenses', $tok['counter']);
    check('counter (bookings.view) still reads its own day account = 200', $c === 200 && is_array($j['data']['lines'] ?? null), "$c " . json_encode($j));
    @unlink($png3);

    /* an agent the super-admin GRANTED the permissions: the grant works (maintenance = 200) but the whole-bus lists stay closed */
    [$c, , $j] = v2('GET', '/ops/maintenance', $tok['agent2']);
    check('agent with a buses.view grant: GET /ops/maintenance = 200 (the grant is real)', $c === 200 && is_array($j['data']['items'] ?? null), "$c " . json_encode($j));
    foreach (['/ops/departures?date=' . $SDAY, '/ops/manifest?schedule_id=' . $SID, '/ops/manifest?schedule_id=' . $SID . '&format=pdf',
              '/ops/manifest?schedule_id=' . $SID . '&format=csv', '/ops/refunds', '/ops/refunds?kind=requests', '/ops/crew?date=' . $SDAY] as $p) {
        [$c, $body, $j] = v2('GET', $p, $tok['agent2']);
        check("agent granted the permission: GET $p = 403 FORBIDDEN (no passengers)", $c === 403 && errCode($j) === 'FORBIDDEN', "$c " . mb_substr($body, 0, 200));
    }

    /* a stored file that is not a picture: a plain 404, never a 500 (API and page) */
    $junkRel = 'uploads/' . OpsPhoto::DIR . '/mnt-' . bin2hex(random_bytes(12)) . '-' . bin2hex(random_bytes(4)) . '.jpg';
    $junkAbs = rtrim(defined('UPLOAD_PATH') ? UPLOAD_PATH : ROOT_PATH . '/uploads', '/\\') . '/' . substr($junkRel, strlen('uploads/'));
    @mkdir(dirname($junkAbs), 0775, true);
    file_put_contents($junkAbs, "this is not a picture\n");
    $T['files'][] = $junkRel;
    $jid = (int) Database::insert('vehicle_maintenance', ['bus_id' => $busId, 'service_date' => todayISO(), 'type' => 'other', 'cost' => 1, 'currency' => 'INR',
        'note' => 'op1 junk photo', 'photo' => $junkRel, 'created_by' => $mgrId, 'created_at' => date('Y-m-d H:i:s')]);
    check('the junk file is one of ours by name', OpsPhoto::file($junkRel) !== null, $junkRel);
    [$c, , $j] = v2('GET', '/ops/maintenance/' . $jid . '/photo', $tok['mgr']);
    check('a stored file that is not a picture: GET photo = 404 NOT_FOUND (not 500)', $c === 404 && errCode($j) === 'NOT_FOUND', "$c " . json_encode($j));
    $h = page(['admin' => $mgrId, 'page' => 'maintenance.php', 'get' => ['photo' => (string) $jid]]);
    check('admin/maintenance.php?photo=<junk>: "Photo not found", no uncaught error', str_contains($h, 'Photo not found.') && stripos($h, 'Uncaught') === false
        && stripos($h, 'Fatal') === false, mb_substr($h, 0, 300));
} finally {
    $restore();
}

/* the put-back really put everything back */
$ok = true;
foreach ($saved as $k => $row) {
    $now = Database::fetch('SELECT svalue FROM settings WHERE skey = :k', ['k' => $k]);
    $ok = $ok && (($row === null && $now === null) || ($row !== null && $now !== null && (string) $now['svalue'] === (string) $row['svalue']));
}
check('every setting put back', $ok);
check('test people removed', !Database::exists("SELECT 1 FROM admins WHERE username IN ('op1_mgr', 'op1_agent', 'op1_counter', 'op1_acct', 'op1_official', 'op1_agent2')"));
if ($SID > 0 && $sched !== null) {
    check('departure driver put back', (string) Database::scalar('SELECT COALESCE(driver_id, 0) FROM schedules WHERE id = :i', ['i' => $SID]) === (string) (int) ($sched['driver_id'] ?? 0));
}

echo "\n$PASS passed, $FAIL failed\n";
echo $FAIL === 0 ? "ALL PASSED\n" : "FAILED: $FAIL\n";
exit($FAIL === 0 ? 0 : 1);
