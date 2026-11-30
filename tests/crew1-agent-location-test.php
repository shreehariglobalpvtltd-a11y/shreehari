<?php
/**
 * crew1-agent-location-test.php — field agents share their live location (30 Nov 2026, crew1).
 *
 *  1. Migration upgrade-2026-11-30-crew1-agent-location.sql runs twice; tables + 4 settings there.
 *  2. Duty: on keeps the start time, off empties the place at once; consent is one-time.
 *  3. ingest(): refused off duty / switched off; bad points (0,0, outside the box, > 100 m, days old,
 *     before duty started) are dropped; the newest good one wins; the newer-fix guard.
 *  4. board(): shape, only on-duty active agents, live flag, stale rows left out.
 *  5. Permission gate: staff.location for operations / manager / superadmin, never an agent or a
 *     counter (even with a custom tick); the read endpoint boots with staff.location.
 *  6. prune(): auto-off after agent_loc_auto_off_h, trail older than agent_loc_keep_days erased.
 *  7. Files: the agent card, the map pins, cron wiring, no coordinates in Logger context.
 *
 *   php -c .claude/php-dev.ini tests/crew1-agent-location-test.php
 */
declare(strict_types=1);
if (PHP_SAPI !== 'cli') { http_response_code(403); exit('CLI only.'); }

/* ---- runner: one page in its own process (as tests/u4a-admin-pages-test.php) ---- */
if (($argv[1] ?? '') === '--run') {
    // php this.php --run <page> <post> <get> <role> <id>  (JSON as base64: Windows escapeshellarg drops ")
    $arg  = static fn(int $i): array => json_decode((string) base64_decode((string) ($argv[$i] ?? ''), true), true) ?: [];
    $page = (string) $argv[2];
    $post = $arg(3);
    $get  = $arg(4);
    $role = (string) ($argv[5] ?? 'superadmin');
    $id   = (int) ($argv[6] ?? 1);
    $root = dirname(__DIR__);
    require_once $root . '/includes/bootstrap.php';
    if (DB_NAME !== 'shari_test') { fwrite(STDERR, "refusing: not shari_test\n"); exit(2); }
    $_SESSION = [];
    $_SESSION[ADMIN_SESSION_KEY] = ['id' => $id, 'username' => 'crew1_' . $role, 'full_name' => 'Crew1 ' . $role, 'role' => $role,
        'permissions' => [], 'last_seen' => time(), 'qk_ok' => true];
    $tok = Security::csrfToken();
    $_SERVER['REQUEST_METHOD'] = $post !== [] ? 'POST' : 'GET';
    $_SERVER['SCRIPT_NAME']    = '/' . $page;
    $_SERVER['REQUEST_URI']    = '/' . $page . ($get !== [] ? '?' . http_build_query($get) : '');
    $_SERVER['HTTP_HOST']      = 'localhost';
    $_GET  = $get;
    $_POST = $post !== [] ? $post + [CSRF_TOKEN_NAME => $tok] : [];
    register_shutdown_function(static function (): void {
        $err = error_get_last();
        echo "\n@@META@@" . json_encode(['http' => http_response_code() ?: 200,
            'err' => $err !== null && in_array($err['type'], [E_ERROR, E_PARSE, E_CORE_ERROR, E_COMPILE_ERROR], true) ? $err['message'] : null]);
    });
    try {
        require $root . '/' . $page;
    } catch (Throwable $e) {
        http_response_code(500);
        echo "\nUNCAUGHT " . get_class($e) . ': ' . $e->getMessage() . ' @ ' . basename($e->getFile()) . ':' . $e->getLine();
    }
    exit(0);
}
/** @return array{http:int, body:string, err:string} */
function page(string $page, array $post = [], array $get = [], string $role = 'superadmin', int $id = 1): array {
    $ini = php_ini_loaded_file() ?: '';
    $cmd = escapeshellarg(PHP_BINARY) . ($ini !== '' ? ' -c ' . escapeshellarg($ini) : '') . ' ' . escapeshellarg(__FILE__)
         . ' --run ' . escapeshellarg($page) . ' ' . base64_encode((string) json_encode($post)) . ' ' . base64_encode((string) json_encode($get))
         . ' ' . escapeshellarg($role) . ' ' . $id;
    $out  = (string) shell_exec($cmd . ' 2>&1');
    $meta = ['http' => 0, 'err' => null];
    $p = strrpos($out, '@@META@@');
    if ($p !== false) {
        $meta = json_decode(substr($out, $p + 8), true) ?: $meta;
        $out  = substr($out, 0, $p);
    }
    $unc = preg_match('/UNCAUGHT [^\n]+/', $out, $u) ? $u[0] : '';
    return ['http' => (int) ($meta['http'] ?? 0), 'body' => $out, 'err' => $unc . (string) ($meta['err'] ?? '')];
}

require_once dirname(__DIR__) . '/includes/bootstrap.php';
require_once INCLUDE_PATH . '/stafflocation.php';
if (DB_NAME !== 'shari_test') { echo "refusing: not the local shari_test database\n"; exit(2); }

$PASS = 0; $FAIL = 0;
function check(string $l, bool $ok, string $extra = ''): void {
    global $PASS, $FAIL;
    if ($ok) { $PASS++; echo "  \033[32mPASS\033[0m  $l" . ($extra !== '' ? " — $extra" : '') . "\n"; }
    else     { $FAIL++; echo "  \033[31mFAIL\033[0m  $l" . ($extra !== '' ? " — $extra" : '') . "\n"; }
}
echo "\n=== crew1 agent live location ===\n\n";

$ROOT = dirname(__DIR__);
$keys = ['agent_loc_on', 'agent_loc_trail_on', 'agent_loc_keep_days', 'agent_loc_auto_off_h', 'role_permissions_override'];
$keep = [];
foreach ($keys as $k) {
    $keep[$k] = Database::fetch('SELECT * FROM settings WHERE skey = :k', ['k' => $k]);
}
$setS = static function (string $k, ?string $v, string $type = 'string'): void {
    Database::run('DELETE FROM settings WHERE skey = :k', ['k' => $k]);
    if ($v !== null) {
        Database::insert('settings', ['skey' => $k, 'svalue' => $v, 'stype' => $type, 'sgroup' => 'agent', 'label' => 'test', 'is_public' => 0]);
    }
    Settings::flush();
};

/* ---------- 1. migration ---------- */
$sql = (string) file_get_contents($ROOT . '/database/upgrade-2026-11-30-crew1-agent-location.sql');
$sql = (string) preg_replace('/^--.*$/m', '', $sql);
$okMig = true; $migErr = '';
for ($i = 0; $i < 2; $i++) {
    foreach (array_filter(array_map('trim', explode(';', $sql))) as $stmt) {
        try { Database::query($stmt); } catch (Throwable $e) { $okMig = false; $migErr = $e->getMessage(); }
    }
}
check('migration runs twice', $okMig, $migErr);
StaffLocation::resetCache();
check('tables there', StaffLocation::tableReady() && Database::exists("SHOW TABLES LIKE 'staff_location_trail'"));
foreach (['agent_loc_on' => '1', 'agent_loc_trail_on' => '1', 'agent_loc_keep_days' => '7', 'agent_loc_auto_off_h' => '12'] as $k => $v) {
    check("setting $k seeded", Database::fetch('SELECT 1 FROM settings WHERE skey = :k', ['k' => $k]) !== null);
}
check('migration seeds agent_loc_on = 1 (owner asked)', str_contains($sql, "('agent_loc_on',         '1'"));

// the defaults as they ship, whatever this database holds
foreach (['agent_loc_on', 'agent_loc_trail_on', 'agent_loc_keep_days', 'agent_loc_auto_off_h'] as $k) { $setS($k, null); }
check('defaults: on, trail on, 7 days, 12 h', StaffLocation::enabled() && Settings::getBool('agent_loc_trail_on', true)
    && StaffLocation::keepDays() === 7 && StaffLocation::autoOffHours() === 12);

/* ---------- test people ---------- */
$mk = static function (string $u, string $role): int {
    Database::run('DELETE FROM admins WHERE username = :u', ['u' => $u]);
    return Database::insert('admins', [
        'username' => $u, 'password_hash' => password_hash('x-' . bin2hex(random_bytes(6)), PASSWORD_DEFAULT),
        'full_name' => 'Crew1 ' . $role, 'phone' => '9800000001', 'role' => $role, 'is_active' => 1, 'must_change_pw' => 0,
    ]);
};
$ag  = $mk('crew1_loc_agent', 'agent');
$ag2 = $mk('crew1_loc_agent2', 'agent');
$ops = $mk('crew1_loc_ops', 'operations');
$ctr = $mk('crew1_loc_counter', 'counter');
$cleanup = static function () use ($ag, $ag2, $ops, $ctr, $keep): void {
    foreach ([$ag, $ag2, $ops, $ctr] as $id) {
        Database::run('DELETE FROM staff_location_trail WHERE admin_id = :i', ['i' => $id]);
        Database::run('DELETE FROM staff_locations WHERE admin_id = :i', ['i' => $id]);
        Database::run('DELETE FROM admins WHERE id = :i', ['i' => $id]);
    }
    foreach ($keep as $k => $row) {
        Database::run('DELETE FROM settings WHERE skey = :k', ['k' => $k]);
        if ($row !== null) { Database::insert('settings', $row); }
    }
    Settings::flush();
    unset($_SESSION[ADMIN_SESSION_KEY]);
};
register_shutdown_function($cleanup);

$now = time();
$pt  = static fn(float $lat, float $lng, ?float $acc, int $ts, ?float $kmh = null): array =>
    ['lat' => $lat, 'lng' => $lng, 'acc' => $acc, 'kmh' => $kmh, 't' => $ts * 1000];

try {
    /* ---------- 2. duty + consent ---------- */
    $s0 = StaffLocation::state($ag);
    check('a new agent is off duty, no consent', !$s0['onDuty'] && !$s0['consent']);
    check('consent: first time true', StaffLocation::giveConsent($ag, $now) === true);
    check('consent: second time false (one-time)', StaffLocation::giveConsent($ag, $now + 5) === false);
    check('consent recorded, still off duty', StaffLocation::state($ag)['consent'] && !StaffLocation::state($ag)['onDuty']);

    $d = StaffLocation::setDuty($ag, true, $now - 600);
    check('duty on', $d['onDuty'] === true && $d['since'] === date('Y-m-d H:i:s', $now - 600));
    $d2 = StaffLocation::setDuty($ag, true, $now - 300);
    check('a second "on" keeps the shift start', $d2['since'] === date('Y-m-d H:i:s', $now - 600));

    /* ---------- 3. ingest ---------- */
    $r = StaffLocation::ingest($ag, [$pt(23.0225, 72.5714, 12.0, $now - 60, 4.2), $pt(23.0230, 72.5720, 9.0, $now - 30)], 77, $now);
    $row = Database::fetch('SELECT * FROM staff_locations WHERE admin_id = :i', ['i' => $ag]);
    check('ingest ok, both points kept', $r['ok'] && $r['ack'] === 2 && $r['stored'] === 2 && $r['moved']);
    check('the newest point is the place', abs((float) $row['lat'] - 23.0230) < 1e-6 && abs((float) $row['lng'] - 72.5720) < 1e-6
        && (int) $row['acc_m'] === 9 && (int) $row['batt'] === 77 && (string) $row['fix_at'] === date('Y-m-d H:i:s', $now - 30));
    check('trail has 2 rows', (int) Database::scalar('SELECT COUNT(*) FROM staff_location_trail WHERE admin_id = :i', ['i' => $ag]) === 2);

    $r = StaffLocation::ingest($ag, [$pt(23.0225, 72.5714, 12.0, $now - 60), $pt(23.0230, 72.5720, 9.0, $now - 30)], null, $now);
    check('a retried batch adds no trail rows twice', (int) Database::scalar('SELECT COUNT(*) FROM staff_location_trail WHERE admin_id = :i', ['i' => $ag]) === 2);

    $bad = [
        $pt(0.0, 0.0, 5.0, $now - 10),              // 0,0
        $pt(51.5, -0.12, 5.0, $now - 10),           // London: outside India + Nepal
        $pt(23.10, 72.60, 450.0, $now - 10),        // a cell-tower guess
        $pt(23.10, 72.60, 5.0, $now - 5 * 86400),   // days old
        $pt(23.10, 72.60, 5.0, $now - 3600),        // before duty started
        ['lat' => 'x', 'lng' => 72.6],               // junk
        'not a point',
    ];
    $r = StaffLocation::ingest($ag, $bad, null, $now);
    $row2 = Database::fetch('SELECT lat, fix_at FROM staff_locations WHERE admin_id = :i', ['i' => $ag]);
    check('bad points: all dropped, place unchanged', $r['ok'] && $r['ack'] === 7 && $r['stored'] === 0 && !$r['moved']
        && abs((float) $row2['lat'] - 23.0230) < 1e-6);

    // newer-fix guard: a late batch with an OLDER fix never moves the place back
    Database::run('UPDATE staff_locations SET fix_at = :f WHERE admin_id = :i', ['f' => date('Y-m-d H:i:s', $now - 5), 'i' => $ag]);
    $r = StaffLocation::ingest($ag, [$pt(23.2000, 72.6000, 8.0, $now - 20)], null, $now);
    $row3 = Database::fetch('SELECT lat FROM staff_locations WHERE admin_id = :i', ['i' => $ag]);
    check('newer-fix guard: an older fix does not move the place', !$r['moved'] && abs((float) $row3['lat'] - 23.0230) < 1e-6);
    $r = StaffLocation::ingest($ag, [$pt(23.2000, 72.6000, 8.0, $now)], null, $now);
    $row4 = Database::fetch('SELECT lat FROM staff_locations WHERE admin_id = :i', ['i' => $ag]);
    check('a newer fix moves it', $r['moved'] && abs((float) $row4['lat'] - 23.2) < 1e-6);

    $cap = [];
    for ($i = 0; $i < 200; $i++) { $cap[] = $pt(23.2, 72.6, 5.0, $now); }
    check('a batch is capped at MAX_BATCH points', StaffLocation::ingest($ag, $cap, null, $now)['ack'] === StaffLocation::MAX_BATCH);

    // trail off: the place still moves, no trail rows
    $setS('agent_loc_trail_on', '0', 'bool');
    $nTrail = (int) Database::scalar('SELECT COUNT(*) FROM staff_location_trail WHERE admin_id = :i', ['i' => $ag]);
    $r = StaffLocation::ingest($ag, [$pt(23.21, 72.61, 6.0, $now + 1)], null, $now + 1);
    check('trail off: place moves, no trail row', $r['moved']
        && (int) Database::scalar('SELECT COUNT(*) FROM staff_location_trail WHERE admin_id = :i', ['i' => $ag]) === $nTrail);
    $setS('agent_loc_trail_on', null);

    // switched off
    $setS('agent_loc_on', '0', 'bool');
    $r = StaffLocation::ingest($ag, [$pt(23.3, 72.7, 6.0, $now + 2)], null, $now + 2);
    check('agent_loc_on = 0: ingest refused, board empty', !$r['ok'] && ($r['why'] ?? '') === 'off' && StaffLocation::board($now) === []);
    $setS('agent_loc_on', null);

    /* ---------- 4. board ---------- */
    StaffLocation::setDuty($ag2, true, $now - 1000);
    $r = StaffLocation::ingest($ag2, [$pt(27.70, 85.32, 15.0, $now - 400)], 40, $now);   // Kathmandu, 400 s old
    $b = StaffLocation::board($now);
    $byId = [];
    foreach ($b as $x) { $byId[$x['adminId']] = $x; }
    $keysOk = isset($byId[$ag]) && array_keys($byId[$ag]) === ['adminId', 'name', 'code', 'phone', 'lat', 'lng', 'acc', 'kmh', 'batt', 'ageSec', 'live', 'since'];
    check('board shape', $keysOk, isset($byId[$ag]) ? implode(',', array_keys($byId[$ag])) : 'missing');
    check('board: fresh agent live, old fix not live', isset($byId[$ag], $byId[$ag2]) && $byId[$ag]['live'] === true && $byId[$ag2]['live'] === false
        && $byId[$ag2]['ageSec'] === 400 && $byId[$ag2]['batt'] === 40);
    check('board: name + phone digits', ($byId[$ag]['name'] ?? '') === 'Crew1 agent' && ($byId[$ag]['phone'] ?? '') === '9800000001');
    Database::run('UPDATE staff_locations SET fix_at = :f WHERE admin_id = :i', ['f' => date('Y-m-d H:i:s', $now - 13 * 3600), 'i' => $ag2]);
    $ids = array_column(StaffLocation::board($now), 'adminId');
    check('board: a fix older than agent_loc_auto_off_h is left out', !in_array($ag2, $ids, true) && in_array($ag, $ids, true));
    Database::run('UPDATE admins SET is_active = 0 WHERE id = :i', ['i' => $ag]);
    check('board: an inactive agent is left out', !in_array($ag, array_column(StaffLocation::board($now), 'adminId'), true));
    Database::run('UPDATE admins SET is_active = 1 WHERE id = :i', ['i' => $ag]);

    /* ---------- duty off empties the place; ingest refused ---------- */
    $off = StaffLocation::setDuty($ag, false, $now);
    $row5 = Database::fetch('SELECT * FROM staff_locations WHERE admin_id = :i', ['i' => $ag]);
    check('duty off: place emptied at once', !$off['onDuty'] && $row5['lat'] === null && $row5['lng'] === null && $row5['acc_m'] === null
        && $row5['batt'] === null && $row5['fix_at'] === null && $row5['duty_since'] === null);
    check('duty off: consent is kept', $row5['consent_at'] !== null);
    $r = StaffLocation::ingest($ag, [$pt(23.4, 72.8, 6.0, $now)], null, $now);
    check('off duty: ingest refused', !$r['ok'] && ($r['why'] ?? '') === 'off_duty'
        && Database::fetch('SELECT lat FROM staff_locations WHERE admin_id = :i', ['i' => $ag])['lat'] === null);
    check('off duty: not on the board', !in_array($ag, array_column(StaffLocation::board($now), 'adminId'), true));
    $r = StaffLocation::ingest($ctr, [$pt(23.4, 72.8, 6.0, $now)], null, $now);
    check('no row at all: ingest refused', !$r['ok'] && ($r['why'] ?? '') === 'off_duty');

    /* ---------- 5. permission gate ---------- */
    if (session_status() !== PHP_SESSION_ACTIVE) { @session_start(); }
    $as = static function (int $id, string $role, array $perms = []): void {
        $_SESSION[ADMIN_SESSION_KEY] = ['id' => $id, 'username' => 'crew1_' . $role, 'role' => $role,
            'permissions' => $perms, 'last_seen' => time(), 'logged_in_at' => time()];
    };
    check('catalog has staff.location (sensitive)', isset(Auth::permissionList()['staff.location']) && in_array('staff.location', Auth::SENSITIVE_PERMISSIONS, true));
    check('defaults: operations + manager have it, agent / counter / support do not',
        in_array('staff.location', Auth::defaultRolePermissions('operations'), true)
        && in_array('staff.location', Auth::defaultRolePermissions('manager'), true)
        && !in_array('staff.location', Auth::defaultRolePermissions('agent'), true)
        && !in_array('staff.location', Auth::defaultRolePermissions('counter'), true)
        && !in_array('staff.location', Auth::defaultRolePermissions('support'), true));
    $setS('role_permissions_override', null);
    $as($ops, 'operations');
    check('operations may view the board', Auth::can('staff.location') && StaffLocation::mayView() && !StaffLocation::mayShare());
    $as(1, 'superadmin');
    check('superadmin may view', StaffLocation::mayView());
    $as($ag, 'agent');
    check('agent may NOT view the board, may share own', !Auth::can('staff.location') && !StaffLocation::mayView() && StaffLocation::mayShare());
    $as($ag, 'agent', ['staff.location']);
    check('agent with a custom staff.location tick still may NOT view', Auth::can('staff.location') && !StaffLocation::mayView());
    $as($ctr, 'counter', ['staff.location']);
    check('counter may NOT view (even ticked), may not share', !StaffLocation::mayView() && !StaffLocation::mayShare());
    $setS('role_permissions_override', json_encode(['operations' => ['staff.location' => false]]), 'json');
    $as($ops, 'operations');
    check('the matrix can take it from operations', !StaffLocation::mayView());
    $setS('role_permissions_override', null);
    unset($_SESSION[ADMIN_SESSION_KEY]);
    $read = (string) file_get_contents($ROOT . '/admin/api/agent-locations.php');
    check('read endpoint boots with staff.location (not schedules.view) + mayView', str_contains($read, "admin_boot('staff.location')")
        && str_contains($read, 'StaffLocation::mayView()') && !str_contains($read, "admin_boot('schedules.view')"));
    $write = (string) file_get_contents($ROOT . '/admin/api/agent-location.php');
    check('write endpoint: agents only, CSRF, rate limit, body cap, id from the session',
        str_contains($write, 'Auth::isCounterAgent()') && str_contains($write, 'Security::verifyCsrf()')
        && str_contains($write, "Security::rateLimit('agent_loc'") && str_contains($write, 'Response::$maxInputBytes = 32 * 1024')
        && str_contains($write, "\$me      = (int) (\$admin['id']") && !preg_match('/\$in\[\'(admin_id|adminId|id)\'\]/', $write));

    /* ---------- 6. prune ---------- */
    StaffLocation::setDuty($ag2, true, $now - 20 * 3600);
    Database::run('UPDATE staff_locations SET lat = 27.7, lng = 85.3, fix_at = :f WHERE admin_id = :i', ['f' => date('Y-m-d H:i:s', $now - 13 * 3600), 'i' => $ag2]);
    StaffLocation::setDuty($ag, true, $now - 60);
    StaffLocation::ingest($ag, [$pt(23.5, 72.9, 6.0, $now - 10)], null, $now);
    Database::insert('staff_location_trail', ['admin_id' => $ag, 'lat' => 23.1, 'lng' => 72.1, 'acc_m' => 5, 'recorded_at' => date('Y-m-d H:i:s', $now - 8 * 86400)]);
    $oldN = (int) Database::scalar('SELECT COUNT(*) FROM staff_location_trail WHERE admin_id IN (:a, :b) AND recorded_at < :c',
        ['a' => $ag, 'b' => $ag2, 'c' => date('Y-m-d H:i:s', $now - 7 * 86400)]);
    $p = StaffLocation::prune($now);
    $r2 = Database::fetch('SELECT on_duty, lat FROM staff_locations WHERE admin_id = :i', ['i' => $ag2]);
    $r1 = Database::fetch('SELECT on_duty, lat FROM staff_locations WHERE admin_id = :i', ['i' => $ag]);
    check('prune: 13 h silent agent put off duty, place emptied', $p['on'] && $p['autoOff'] >= 1 && (int) $r2['on_duty'] === 0 && $r2['lat'] === null);
    check('prune: a fresh agent stays on duty', (int) $r1['on_duty'] === 1 && $r1['lat'] !== null);
    check('prune: trail older than 7 days erased, newer kept', $oldN === 1 && $p['trail'] >= 1
        && (int) Database::scalar('SELECT COUNT(*) FROM staff_location_trail WHERE admin_id = :i AND recorded_at < :c', ['i' => $ag, 'c' => date('Y-m-d H:i:s', $now - 7 * 86400)]) === 0
        && (int) Database::scalar('SELECT COUNT(*) FROM staff_location_trail WHERE admin_id = :i', ['i' => $ag]) > 0);
    $setS('agent_loc_keep_days', '0', 'int');
    check('keep_days is at least 1', StaffLocation::keepDays() === 1);
    $setS('agent_loc_keep_days', null);

    // crew1 review: a repeated (cached) fix with the same time is ONE trail row
    $tN = (int) Database::scalar('SELECT COUNT(*) FROM staff_location_trail WHERE admin_id = :i', ['i' => $ag]);
    $r = StaffLocation::ingest($ag, [$pt(23.51, 72.91, 6.0, $now - 3), $pt(23.51, 72.91, 6.0, $now - 3)], null, $now);
    check('review: same-second duplicate fixes make one trail row', $r['ok'] && $r['stored'] === 1
        && (int) Database::scalar('SELECT COUNT(*) FROM staff_location_trail WHERE admin_id = :i', ['i' => $ag]) === $tN + 1);
    // crew1 review: a fix cached up to 15 s before the "On" tap still counts (watchPosition maximumAge 15 s)
    StaffLocation::setDuty($ag2, true, $now);
    $r = StaffLocation::ingest($ag2, [$pt(23.6, 72.95, 6.0, $now - 14)], null, $now);
    check('review: a 14 s cached first fix is kept', $r['ok'] && $r['stored'] === 1 && $r['moved']);
    // crew1 review: switch OFF -> the nightly prune puts every agent off duty and empties the place
    $setS('agent_loc_on', '0', 'bool');
    $p = StaffLocation::prune($now);
    $setS('agent_loc_on', null);
    $left = (int) Database::scalar('SELECT COUNT(*) FROM staff_locations WHERE admin_id IN (:a, :b) AND (on_duty = 1 OR lat IS NOT NULL OR batt IS NOT NULL)', ['a' => $ag, 'b' => $ag2]);
    check('review: agent_loc_on = 0 -> prune puts everyone off duty, place emptied', $p['on'] && $p['autoOff'] >= 2 && $left === 0);
    StaffLocation::setDuty($ag, true, $now - 60);   // back on duty for the endpoint checks below
    StaffLocation::ingest($ag, [$pt(23.5, 72.9, 6.0, $now - 2)], null, $now);

    /* ---------- 7. files ---------- */
    $home = (string) file_get_contents($ROOT . '/admin/agent-home.php');
    check('agent home: the On-duty card, own home only, switch + table checked',
        str_contains($home, 'ड्युटीमा छु — मेरो लोकेसन पठाउने') && str_contains($home, 'On duty - share my location')
        && str_contains($home, '$isOwn && $isAgent && StaffLocation::enabled() && StaffLocation::tableReady()'));
    check('agent home: watchPosition high accuracy, clearWatch, consent notice, pause note',
        str_contains($home, 'enableHighAccuracy: true') && str_contains($home, 'clearWatch') && str_contains($home, 'id="alOk"')
        && str_contains($home, 'Sharing pauses when the app or screen is closed') && str_contains($home, "'X-CSRF-Token': C.csrf"));
    $map = (string) file_get_contents($ROOT . '/admin/map.php');
    check('map: agent pins only for mayView, 15 s poll, legend toggle',
        str_contains($map, 'StaffLocation::mayView()') && str_contains($map, 'agentsUrl: <?= $lmAgentsOn')
        && str_contains($map, 'setInterval(pollAgents, 15000)') && str_contains($map, 'id="lmAgTog"') && str_contains($map, 'एजेन्ट · Agents'));
    $cron = (string) file_get_contents($ROOT . '/cron/rotate.php');
    check('cron/rotate.php runs StaffLocation::prune()', str_contains($cron, 'StaffLocation::prune()') && str_contains($cron, "'agentLocation'"));
    $cls = (string) file_get_contents($ROOT . '/includes/stafflocation.php');
    $code = '';
    foreach ([$cls, $write, $read] as $src) {   // the code only: the comments may say "lat / lng"
        foreach (token_get_all($src) as $t) {
            $code .= is_array($t) ? (in_array($t[0], [T_COMMENT, T_DOC_COMMENT], true) ? ' ' : $t[1]) : $t;
        }
    }
    $noCoordLog = !preg_match('/Logger::\w+\([^;]*\b(lat|lng)\b/', $code);
    check('no coordinates in Logger calls', $noCoordLog);

    /* ---------- 8. the pages and endpoints, each in its own process ---------- */
    Database::run("DELETE FROM rate_limits WHERE bucket = 'agent_loc'");
    $r = page('admin/map.php', [], [], 'operations', $ops);
    check('map as operations: renders with the agents feed + toggle', $r['http'] === 200 && $r['err'] === ''
        && str_contains($r['body'], 'agent-locations.php') && !str_contains($r['body'], 'agentsUrl: null')
        && str_contains($r['body'], 'id="lmAgTog"') && str_contains($r['body'], 'id="lmAgList"'), 'HTTP ' . $r['http'] . ' ' . $r['err']);
    $r = page('admin/map.php', [], [], 'agent', $ag);
    check('map as agent: no agents feed, no toggle', $r['http'] === 200 && $r['err'] === '' && str_contains($r['body'], 'agentsUrl: null')
        && !str_contains($r['body'], 'agent-locations.php') && !str_contains($r['body'], 'id="lmAgTog"'), 'HTTP ' . $r['http'] . ' ' . $r['err']);

    $r = page('admin/api/agent-locations.php', [], [], 'agent', $ag);
    check('board endpoint as agent: 403', $r['http'] === 403, 'HTTP ' . $r['http']);
    $r = page('admin/api/agent-locations.php', [], [], 'counter', $ctr);
    check('board endpoint as counter: 403', $r['http'] === 403, 'HTTP ' . $r['http']);
    $r = page('admin/api/agent-locations.php', [], [], 'operations', $ops);
    $j = json_decode(trim($r['body']), true);
    check('board endpoint as operations: the agent on duty is there', $r['http'] === 200 && ($j['ok'] ?? false)
        && in_array($ag, array_column($j['data']['agents'] ?? [], 'adminId'), true), 'HTTP ' . $r['http'] . ' ' . substr($r['body'], 0, 200));

    $r = page('admin/api/agent-location.php', [], [], 'operations', $ops);
    check('share endpoint as operations: 403 (agents only)', $r['http'] === 403, 'HTTP ' . $r['http']);
    $r = page('admin/api/agent-location.php', [], [], 'agent', $ag);
    $j = json_decode(trim($r['body']), true);
    check('share endpoint GET as agent: own state', $r['http'] === 200 && ($j['data']['onDuty'] ?? null) === true && ($j['data']['consent'] ?? null) === true
        && isset($j['data']['pingSec']), 'HTTP ' . $r['http'] . ' ' . substr($r['body'], 0, 200));

    $r = page('admin/api/agent-location.php', ['action' => 'duty', 'on' => '1'], [], 'agent', $ag2);
    $j = json_decode(trim($r['body']), true);
    check('duty on without the notice: 409 consent', $r['http'] === 409 && ($j['why'] ?? '') === 'consent'
        && !StaffLocation::state($ag2)['onDuty'], 'HTTP ' . $r['http'] . ' ' . substr($r['body'], 0, 200));
    $r = page('admin/api/agent-location.php', ['action' => 'duty', 'on' => '1', 'consent' => '1'], [], 'agent', $ag2);
    check('duty on with the notice: on, consent stored + audited', $r['http'] === 200 && StaffLocation::state($ag2)['onDuty'] && StaffLocation::state($ag2)['consent']
        && Database::exists("SELECT 1 FROM audit_logs WHERE action = 'agent.location_consent' AND entity_id = :i", ['i' => (string) $ag2]), 'HTTP ' . $r['http'] . ' ' . substr($r['body'], 0, 200));
    $r = page('admin/api/agent-location.php', ['action' => 'ping', 'points' => [['lat' => 23.05, 'lng' => 72.55, 'acc' => 8, 't' => (time() + 1) * 1000]],
        'battery' => 64, 'admin_id' => $ag], [], 'agent', $ag2);
    $j = json_decode(trim($r['body']), true);
    $own = Database::fetch('SELECT lat, batt FROM staff_locations WHERE admin_id = :i', ['i' => $ag2]);
    check('ping: stored on the SESSION agent (a body admin_id is ignored)', $r['http'] === 200 && ($j['data']['stored'] ?? 0) === 1
        && abs((float) $own['lat'] - 23.05) < 1e-6 && (int) $own['batt'] === 64, 'HTTP ' . $r['http'] . ' ' . substr($r['body'], 0, 200));
    $r = page('admin/api/agent-location.php', ['action' => 'duty', 'on' => '0'], [], 'agent', $ag2);
    check('duty off over the endpoint: place emptied', $r['http'] === 200 && Database::fetch('SELECT lat FROM staff_locations WHERE admin_id = :i', ['i' => $ag2])['lat'] === null);
    $r = page('admin/api/agent-location.php', ['action' => 'ping', 'points' => [['lat' => 23.06, 'lng' => 72.56, 'acc' => 8]]], [], 'agent', $ag2);
    $j = json_decode(trim($r['body']), true);
    check('ping while off duty: 409 off_duty', $r['http'] === 409 && ($j['why'] ?? '') === 'off_duty', 'HTTP ' . $r['http']);

    $r = page('admin/agent-home.php', [], [], 'agent', $ag);
    check('agent home as the agent: the On-duty card', $r['http'] === 200 && $r['err'] === '' && str_contains($r['body'], 'id="ahLoc"'), 'HTTP ' . $r['http'] . ' ' . $r['err']);
    $r = page('admin/agent-home.php', [], ['agent' => (string) $ag], 'operations', $ops);
    check('agent home, office view: no card', $r['http'] === 200 && $r['err'] === '' && !str_contains($r['body'], 'id="ahLoc"'), 'HTTP ' . $r['http'] . ' ' . $r['err']);
    $setS('agent_loc_on', '0', 'bool');
    $r = page('admin/agent-home.php', [], [], 'agent', $ag);
    check('agent_loc_on = 0: no card', $r['http'] === 200 && !str_contains($r['body'], 'id="ahLoc"'), 'HTTP ' . $r['http']);
    $setS('agent_loc_on', null);
    Database::run("DELETE FROM audit_logs WHERE action IN ('agent.location_consent', 'agent.location_duty') AND entity_id IN (:a, :b)", ['a' => (string) $ag, 'b' => (string) $ag2]);
} catch (Throwable $e) {
    check('no exception', false, $e->getMessage() . ' @ ' . basename($e->getFile()) . ':' . $e->getLine());
}

echo "\n  " . ($FAIL === 0 ? "\033[32m" : "\033[31m") . "$PASS passed, $FAIL failed\033[0m\n\n";
exit($FAIL === 0 ? 0 : 1);
