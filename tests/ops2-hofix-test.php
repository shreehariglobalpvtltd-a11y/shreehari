<?php
/**
 * =====================================================================
 *  ops2-hofix-test.php - the head-office fixes (ops2, owner 30 Nov 2026). On the test database only,
 *  on its own route / departures / desk / staff, all removed afterwards:
 *
 *    1. "Live buses" = live_trips RUNNING with a FRESH fix (fleet_trips was never written)
 *    2. the pickup call list: PickupCalls::navCount() per scope (agent / desk / office / none)
 *    3. escalation: an agent's / desk's list with NO mark for pickup_call_escalate_min minutes, the bus
 *       not yet at the stop, rings the office ONCE ('pickup_call_office', escalated); switch + minutes
 *    4. findable: menu row with the open count, home tile + strip, hub "needs you", home app (own process)
 *    5. TripNotify: the timetable "departed" is skipped ONLY for bookings the GPS "started" reached
 *       (journey_notices ok = 1); everyone else - and an office click - gets the old message
 *    6. CommandCenter::approvals(): deposits, date/seat requests, login, offline, crew costs (+ permission)
 *    7. admin/index.php: bus update (delay = the trips.php path, notices = JourneyNotify::announce, by
 *       office), schedules.manage; the agents' notice = StaffMsg::broadcast (office chat), staff.manage;
 *       no key_values, no agent_broadcast_active
 *    8. the migration (idempotent; the old public broadcast row made private)
 *
 *    php -c .claude/php-dev.ini tests/ops2-hofix-test.php
 * =====================================================================
 */
declare(strict_types=1);
if (PHP_SAPI !== 'cli') { http_response_code(403); exit('CLI only.'); }

/* ---- runner: one admin page (or the probe) in its own process (tests/journey1-pickup-test.php harness) ---- */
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
    $full = (string) Database::scalar('SELECT full_name FROM admins WHERE id = :i', ['i' => $id], '');
    $_SESSION = [];
    $_SESSION[ADMIN_SESSION_KEY] = ['id' => $id, 'username' => 'ops2h_' . $role, 'full_name' => $full !== '' ? $full : 'Ops2 ' . $role, 'role' => $role,
        'permissions' => [], 'last_seen' => time(), 'qk_ok' => true];
    $tok = Security::csrfToken();
    $_SERVER['REQUEST_METHOD'] = $post !== [] ? 'POST' : 'GET';
    $_SERVER['SCRIPT_NAME']    = '/' . ($page === '__probe__' ? 'admin/home.php' : $page);
    $_SERVER['REQUEST_URI']    = $_SERVER['SCRIPT_NAME'] . ($get !== [] ? '?' . http_build_query($get) : '');
    $_SERVER['HTTP_HOST']      = 'localhost';
    $_SERVER['REMOTE_ADDR']    = '203.0.113.77';
    $_GET  = $get;
    $_POST = $post !== [] ? $post + [CSRF_TOKEN_NAME => $tok] : [];
    register_shutdown_function(static function (): void {
        $err = error_get_last();
        echo "\n@@META@@" . json_encode(['http' => http_response_code() ?: 200,
            'err' => $err !== null && in_array($err['type'], [E_ERROR, E_PARSE, E_CORE_ERROR, E_COMPILE_ERROR], true) ? $err['message'] : null]);
    });
    try {
        if ($page === '__probe__') {
            require_once $root . '/admin/_guard.php';
            require_once INCLUDE_PATH . '/homeboard.php';
            require_once INCLUDE_PATH . '/commandcenter.php';
            $nav = [];
            foreach (admin_nav() as $n) {
                $nav[(string) $n['href']] = ['label' => (string) $n['label'], 'badge' => (int) ($n['badge'] ?? 0), 'hot' => !empty($n['hot'])];
            }
            $t = HomeBoard::tiles(Auth::admin() ?? [], null, []);
            $calls = null;
            foreach (array_merge($t['hero'], $t['more']) as $x) {
                if ($x['key'] === 'calls') { $calls = $x; }
            }
            $appr = [];
            foreach (CommandCenter::approvals() as $a) { $appr[(string) $a['href']] = (int) $a['n']; }
            echo json_encode(['nav' => $nav, 'hero' => array_column($t['hero'], 'key'), 'more' => array_column($t['more'], 'key'), 'calls' => $calls,
                'strip' => array_column(HomeBoard::strip(Auth::admin() ?? [], []), 'text'), 'approvals' => $appr], JSON_UNESCAPED_UNICODE);
        } else {
            require $root . '/' . $page;
        }
    } catch (Throwable $e) {
        http_response_code(500);
        echo "\nUNCAUGHT " . get_class($e) . ': ' . $e->getMessage() . ' @ ' . basename($e->getFile()) . ':' . $e->getLine();
    }
    exit(0);
}
/** @return array{http:int, body:string, err:string, json:mixed} */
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
    $warn = preg_match('/(?:Warning|Notice|Deprecated|Fatal error): [^\n]+/', $out, $w) ? $w[0] : '';
    return ['http' => (int) ($meta['http'] ?? 0), 'body' => $out, 'err' => $unc . (string) ($meta['err'] ?? '') . $warn, 'json' => json_decode(trim($out), true)];
}

require_once dirname(__DIR__) . '/includes/bootstrap.php';
require_once INCLUDE_PATH . '/pickupcalls.php';
require_once INCLUDE_PATH . '/agentpro.php';
require_once INCLUDE_PATH . '/commandcenter.php';
require_once INCLUDE_PATH . '/notify.php';
require_once INCLUDE_PATH . '/tripnotify.php';
require_once INCLUDE_PATH . '/livetrips.php';
require_once INCLUDE_PATH . '/staffmsg.php';

if (DB_NAME !== 'shari_test') { exit("Refusing to run: DB_NAME is not shari_test.\n"); }

const OH_TAG   = 'SHG-OPS2H-';
const OH_ROUTE = 'OPS2-HO';
const OH_DESK  = 'OPS2D';
const OH_USERS = ['ops2h_agent', 'ops2h_counter', 'ops2h_counter2', 'ops2h_manager', 'ops2h_acct'];
const OH_PICK  = '2099-12-01';   // pickup calls + escalation
const OH_TN1   = '2099-12-02';   // TripNotify: the lifecycle cron
const OH_TN2   = '2099-12-03';   // TripNotify: an office click
const OH_TN3   = '2099-12-04';   // TripNotify: the channel switched off
const OH_LIVE  = ['2099-12-06', '2099-12-07', '2099-12-08', '2099-12-09', '2099-12-10'];
// the dashboard's bus update runs on TODAY's departure of the test route: JourneyNotify::announce (ops1 review) takes
// an office announcement only for a bus still on the road (today and the last days), never a far-future date

$PASS = 0; $FAIL = 0;
function check(string $l, bool $ok, string $extra = ''): void {
    global $PASS, $FAIL;
    if ($ok) { $PASS++; echo "  \033[32mPASS\033[0m  $l\n"; }
    else     { $FAIL++; echo "  \033[31mFAIL\033[0m  $l" . ($extra !== '' ? ' — ' . mb_substr($extra, 0, 600) : '') . "\n"; }
}
function section(string $s): void { echo "-- $s --\n"; }
function at(string $hhmm): int { return (int) strtotime(OH_PICK . ' ' . $hhmm . ':00'); }

if (!PickupCalls::ready() || !AlertBus::ready() || !LiveTrips::available()) {
    check('migrations applied (journey1 pickup calls, fx1 alert bus, live tracking)', false);
    echo "\n  $PASS passed, $FAIL failed\n";
    exit(1);
}

/* ---------------- settings this test changes: snapshot, put back exactly ---------------- */
$KEYS = ['pickup_call_on', 'pickup_call_minutes', 'pickup_call_office_fallback_on', 'pickup_call_pax_push_on', 'pickup_call_include_pending',
         'pickup_call_escalate_on', 'pickup_call_escalate_min', 'pickup_call_owner_hears', 'alert_bus_on', 'alert_matrix', 'eta_learned_on',
         'counter_desk_isolation', 'journey_notify_on', 'journey_started_on', 'trip_status_notify', 'trip_reminders_enabled', 'trip_announce_on',
         'staffmsg_on', 'staffmsg_push_on', 'agent_broadcast_active'];
$saved = [];
foreach ($KEYS as $k) { $saved[$k] = Database::fetch('SELECT skey, svalue, stype, sgroup, label, is_public FROM settings WHERE skey = :k', ['k' => $k]); }
$restoreSettings = static function () use ($KEYS, $saved): void {
    foreach ($KEYS as $k) {
        Database::run('DELETE FROM settings WHERE skey = :k', ['k' => $k]);
        if ($saved[$k] !== null) { Database::insert('settings', $saved[$k]); }
    }
    Settings::flush();
};
foreach ($KEYS as $k) { Database::run('DELETE FROM settings WHERE skey = :k', ['k' => $k]); }   // the code defaults ...
Settings::set('journey_notify_on', true, 'bool', 'journey');                                     // ... plus what this test needs on
Settings::set('journey_started_on', true, 'bool', 'journey');
Settings::set('trip_status_notify', true, 'bool', 'notify');
Settings::set('trip_reminders_enabled', true, 'bool', 'notify');
Settings::set('trip_announce_on', true, 'bool', 'journey');
Settings::set('staffmsg_on', true, 'bool', 'agent');
Settings::set('staffmsg_push_on', false, 'bool', 'agent');          // nothing leaves the machine
Settings::set('pickup_call_pax_push_on', false, 'bool', 'trip');
Settings::flush();

$START = date('Y-m-d H:i:s', time() - 5);
$ids = static function (string $sql, array $p = []): array {
    try {
        return array_map('intval', array_column(Database::fetchAll($sql, $p), 'id'));
    } catch (Throwable $e) {
        return [];
    }
};
$try = static function (callable $fn): void {
    try { $fn(); } catch (Throwable $e) { echo '  (cleanup: ' . mb_substr($e->getMessage(), 0, 160) . ")\n"; }
};
$cleanup = static function () use ($ids, $try): void {
    $sids  = $ids('SELECT s.id FROM schedules s JOIN routes r ON r.id = s.route_id WHERE r.route_code = :c', ['c' => OH_ROUTE]);
    $users = $ids('SELECT id FROM admins WHERE username IN (' . implode(',', array_map(static fn($u) => "'" . $u . "'", OH_USERS)) . ')');
    $bids  = $ids("SELECT id FROM bookings WHERE pnr LIKE '" . OH_TAG . "%'");
    foreach ($sids as $sid) {
        foreach ($ids('SELECT id FROM pickup_call_tasks WHERE schedule_id = :s', ['s' => $sid]) as $tid) {
            $try(static function () use ($tid): void {
                foreach (Database::fetchAll('SELECT id FROM alert_events WHERE src_key LIKE :k', ['k' => 'pcall:' . $tid . ':%']) as $a) {
                    Database::delete('alert_deliveries', 'alert_id = :a', ['a' => (int) $a['id']]);
                    Database::delete('alert_events', 'id = :a', ['a' => (int) $a['id']]);
                }
                Database::delete('pickup_call_marks', 'task_id = :t', ['t' => $tid]);
                Database::delete('pickup_call_tasks', 'id = :t', ['t' => $tid]);
                Database::run("DELETE FROM audit_logs WHERE entity_type = 'pickup_call_task' AND entity_id = :t", ['t' => (string) $tid]);
            });
        }
        $try(static function () use ($sid): void {
            Database::delete('journey_notices', 'schedule_id = :s', ['s' => $sid]);
            Database::delete('trip_announcements', 'schedule_id = :s', ['s' => $sid]);
            Database::delete('live_trips', 'schedule_id = :s', ['s' => $sid]);
            Database::delete('trip_status', 'schedule_id = :s', ['s' => $sid]);
            Database::delete('trip_events', 'schedule_id = :s', ['s' => $sid]);
            Database::run("DELETE FROM audit_logs WHERE entity_type = 'schedule' AND entity_id = :s", ['s' => (string) $sid]);
            Database::run("DELETE FROM automation_log WHERE event LIKE 'trip.%' AND data LIKE :d", ['d' => '%"schedule_id":' . $sid . ',%']);
        });
    }
    $try(static function (): void { Database::run("DELETE FROM live_trips WHERE trip_ref LIKE 'OPS2H%'"); });
    foreach ($bids as $bid) {
        $try(static function () use ($bid): void {
            Database::delete('pickup_call_marks', 'booking_id = :b', ['b' => $bid]);
            Database::run("DELETE FROM audit_logs WHERE action = 'pickup.call_mark' AND entity_id = :b", ['b' => (string) $bid]);
            Database::delete('journey_notices', 'booking_id = :b', ['b' => $bid]);
            Database::delete('ticket_requests', 'booking_id = :b', ['b' => $bid]);
            Database::delete('trip_events', 'booking_id = :b', ['b' => $bid]);
            Database::delete('booking_passengers', 'booking_id = :b', ['b' => $bid]);
            Database::delete('booking_legs', 'booking_id = :b', ['b' => $bid]);
            Database::delete('payments', 'booking_id = :b', ['b' => $bid]);
            Database::delete('bookings', 'id = :b', ['b' => $bid]);
        });
    }
    $try(static function (): void {
        Database::run("DELETE FROM agent_deposits WHERE utr LIKE 'OPS2H%'");
        Database::run("DELETE FROM login_recovery_requests WHERE code_typed = 'OPS2H-TEST'");
        Database::run("DELETE FROM offline_requests WHERE uuid LIKE 'ops2h%'");
        Database::run("DELETE FROM trip_expenses WHERE note LIKE '[ops2h]%'");
    });
    foreach ($sids as $sid) {
        $try(static function () use ($sid): void { Database::delete('schedules', 'id = :s', ['s' => $sid]); });
    }
    foreach ($ids('SELECT id FROM routes WHERE route_code = :c', ['c' => OH_ROUTE]) as $rid) {
        $try(static function () use ($rid): void {
            Database::delete('route_stops', 'route_id = :r', ['r' => $rid]);
            Database::delete('routes', 'id = :r', ['r' => $rid]);
        });
    }
    $try(static function (): void { Database::delete('counter_locations', 'code = :c', ['c' => OH_DESK]); });
    foreach ($users as $aid) {
        $try(static function () use ($aid): void {
            Database::run('DELETE FROM audit_logs WHERE actor_id = :a', ['a' => $aid]);
            Database::delete('staff_thread_reads', 'admin_id = :a', ['a' => $aid]);
            foreach (Database::fetchAll('SELECT id FROM staff_threads WHERE agent_admin_id = :a', ['a' => $aid]) as $t) {
                Database::delete('staff_messages', 'thread_id = :t', ['t' => (int) $t['id']]);
                Database::delete('staff_thread_reads', 'thread_id = :t', ['t' => (int) $t['id']]);
                Database::delete('staff_threads', 'id = :t', ['t' => (int) $t['id']]);
            }
            Database::delete('admin_profiles', 'admin_id = :a', ['a' => $aid]);
            try { Database::delete('admin_sessions', 'admin_id = :a', ['a' => $aid]); } catch (Throwable $e) {}
            Database::delete('admins', 'id = :a', ['a' => $aid]);
        });
    }
};

$cleanup();
$pushes = [];
PickupCalls::$pusher = static function (int $bid, array $payload, int $ttl) use (&$pushes): array {
    $pushes[] = $bid;
    return ['sent' => 0, 'failed' => 0, 'skipped' => 1];
};
PickupCalls::$fixFn = static fn(int $sid, int $rid, int $now): array => [null, null];   // no GPS: the timetable answers
StaffMsg::$pushEnabled = false;
$bcSnap = [];   // the counters' office-chat threads before the notice test (put back exactly)
$bcMsg  = '';

try {
    /* ================================================================= */
    section('0. a test route, departures, a desk and staff');
    $rid = Database::insert('routes', ['route_code' => OH_ROUTE, 'from_city' => 'Opsa', 'to_city' => 'Opsz',
        'dep_time' => '10:00:00', 'arr_time' => '20:00:00', 'is_active' => 0]);
    foreach ([['Opsa — Bus Park', '10:00:00', 21.0], ['Opsb — Chowk', '11:00:00', 21.4], ['Opsc — Gate', '12:00:00', 21.8]] as $i => [$n, $t, $lat]) {
        Database::insert('route_stops', ['route_id' => $rid, 'stop_type' => 'boarding', 'stop_name' => $n, 'stop_time' => $t,
            'latitude' => $lat, 'longitude' => 72.0, 'sort_order' => $i + 1]);
    }
    Database::insert('route_stops', ['route_id' => $rid, 'stop_type' => 'drop', 'stop_name' => 'Opsz', 'latitude' => 22.6, 'longitude' => 72.0, 'sort_order' => 1]);
    $sched = static fn(string $d): int => Database::insert('schedules', ['route_id' => $rid, 'travel_date' => $d, 'status' => 'scheduled', 'delay_minutes' => 0]);
    $SP = $sched(OH_PICK); $T1 = $sched(OH_TN1); $T2 = $sched(OH_TN2); $T3 = $sched(OH_TN3); $SD = $sched(date('Y-m-d'));
    $SL = array_map($sched, OH_LIVE);
    $mk = static fn(string $u, string $role, string $name): int => Database::insert('admins', ['username' => $u,
        'password_hash' => password_hash(bin2hex(random_bytes(8)), PASSWORD_DEFAULT), 'full_name' => $name, 'role' => $role, 'is_active' => 1]);
    $A  = $mk('ops2h_agent', 'agent', 'Ops2 Agent Aama');
    $C  = $mk('ops2h_counter', 'counter', 'Ops2 Counter Chhori');
    $C2 = $mk('ops2h_counter2', 'counter', 'Ops2 Counter Nodesk');
    $M  = $mk('ops2h_manager', 'manager', 'Ops2 Manager Mama');
    $X  = $mk('ops2h_acct', 'accountant', 'Ops2 Accountant');
    Database::insert('admin_profiles', ['admin_id' => $C, 'counter_code' => OH_DESK]);
    Database::insert('counter_locations', ['code' => OH_DESK, 'name' => 'OPS2 test desk', 'default_from' => 'Opsb', 'is_active' => 1]);
    $adm = static fn(int $id): array => Database::fetch('SELECT id, role, username, full_name FROM admins WHERE id = :i', ['i' => $id]);
    $aA = $adm($A); $aC = $adm($C); $aC2 = $adm($C2); $aM = $adm($M);
    PickupCalls::flush();

    $n = 0;
    $book = static function (int $sid, string $date, string $stop, ?int $seller, string $phone = '98000000') use (&$n): int {
        $n++;
        $bid = Database::insert('bookings', ['pnr' => OH_TAG . $n . strtoupper(bin2hex(random_bytes(2))),
            'contact_phone' => strlen($phone) === 10 ? $phone : $phone . sprintf('%02d', $n), 'contact_country_code' => '977',
            'total_amount' => 2000, 'status' => 'confirmed', 'source' => 'admin', 'sold_by_admin_id' => $seller]);
        $leg = Database::insert('booking_legs', ['booking_id' => $bid, 'schedule_id' => $sid, 'travel_date' => $date, 'seat_count' => 1,
            'boarding_stop' => $stop, 'fare_per_seat' => 2000]);
        Database::insert('booking_passengers', ['booking_id' => $bid, 'leg_id' => $leg, 'passenger_ref' => 'OH' . bin2hex(random_bytes(6)),
            'seat_no' => 'A' . $n, 'full_name' => 'Yatri Ops' . $n, 'id_type' => 'Citizenship', 'id_number' => 'X']);
        return $bid;
    };
    $PB = 'Opsb — Chowk @ 11:00';
    $PC = 'Opsc — Gate @ 12:00';
    $bA1 = $book($SP, OH_PICK, $PB, $A);      // agent's passenger at Opsb
    $bD1 = $book($SP, OH_PICK, $PB, null);    // Opsb is the desk's town
    $bA2 = $book($SP, OH_PICK, $PC, $A);      // agent's passenger at Opsc
    $bO2 = $book($SP, OH_PICK, $PC, null);    // nobody covers Opsc -> the office
    check('test data made', $rid > 0 && $SP > 0 && $bO2 > 0 && count($SL) === 5);

    /* ================================================================= */
    section('1. "Live buses" = live_trips running with a fresh fix');
    $now  = time();
    $base = AgentPro::liveBuses($now);
    $live = static function (int $sid, string $status, int $pingAgo) use ($rid, $now): void {
        Database::insert('live_trips', ['trip_ref' => 'OPS2H' . $sid, 'schedule_id' => $sid, 'route_id' => $rid,
            'departure_at' => date('Y-m-d H:i:s', $now - 3600), 'started_at' => date('Y-m-d H:i:s', $now - 3600), 'status' => $status,
            'last_ping_at' => date('Y-m-d H:i:s', $now - $pingAgo), 'last_lat' => 21.2, 'last_lng' => 72.0, 'last_acc_m' => 15]);
    };
    $live($SL[0], 'running', 60);       // a coach on the road now
    $live($SL[1], 'running', 3600);     // the phone went quiet an hour ago
    $live($SL[2], 'paused', 30);
    $live($SL[3], 'completed', 30);
    $live($SL[4], 'running', -600);     // a fix "10 min in the future": a clock glitch
    check('only the running trip with a fresh fix counts (+1)', AgentPro::liveBuses($now) === $base + 1, AgentPro::liveBuses($now) . ' vs base ' . $base);
    check('…an hour-old fix stops counting after FIX_MAX_AGE_SEC', AgentPro::liveBuses($now + EtaAlerts::FIX_MAX_AGE_SEC + 5) <= $base);
    check('counts()[liveBuses] is that number (hub "Live buses", home Tracking badge)', (int) AgentPro::counts()['liveBuses'] === AgentPro::liveBuses());
    check('agentpro.php no longer reads fleet_trips', !str_contains((string) file_get_contents(dirname(__DIR__) . '/includes/agentpro.php'), 'FROM fleet_trips'));
    Database::run("DELETE FROM live_trips WHERE trip_ref LIKE 'OPS2H%'");
    check('…trip gone: back to the base', AgentPro::liveBuses($now) === $base);

    /* ================================================================= */
    section('2. PickupCalls::navCount: the open lists per scope');
    $tasks   = static fn(): array => Database::fetchAll('SELECT * FROM pickup_call_tasks WHERE schedule_id = :s ORDER BY id', ['s' => $SP]);
    $byOwner = static function (string $stop) use ($tasks): array {
        $o = [];
        foreach ($tasks() as $t) { if ($t['stop_key'] === $stop) { $o[$t['owner_key']] = $t; } }
        return $o;
    };
    $esc = static function () use ($tasks): array {
        $o = [];
        foreach ($tasks() as $t) {
            $a = Database::fetch('SELECT * FROM alert_events WHERE src_key = :k', ['k' => PickupCalls::escalateKey((int) $t['id'])]);
            if ($a !== null) { $o[(string) $t['owner_key'] . '@' . $t['stop_key']] = $a; }
        }
        return $o;
    };
    $r = PickupCalls::run(at('10:35'));
    $ob = $byOwner('opsb');
    check('10:35: Opsb lists for the agent and the desk (timetable)', isset($ob['a:' . $A], $ob['d:' . OH_DESK]) && count($tasks()) === 2
        && $ob['a:' . $A]['basis'] === 'timetable', json_encode($r) . json_encode(array_keys($ob)));
    check('run() reports escalated = 0 on a fresh list', ($r['escalated'] ?? null) === 0, json_encode($r));
    check('navCount: agent 1 (own), desk 1 (own), office 2 (all)', PickupCalls::navCount($aA, at('10:36')) === 1
        && PickupCalls::navCount($aC, at('10:36')) === 1 && PickupCalls::navCount($aM, at('10:36')) === 2,
        json_encode([PickupCalls::navCount($aA, at('10:36')), PickupCalls::navCount($aC, at('10:36')), PickupCalls::navCount($aM, at('10:36'))]));
    check('navCount = openCountFor (one COUNT, the same lists)', PickupCalls::navCount($aM, at('10:36')) === PickupCalls::openCountFor($aM, at('10:36')));
    check('navCount: a counter without a desk, a viewer, a scanner = null (no door drawn)', PickupCalls::navCount($aC2, at('10:36')) === null
        && PickupCalls::navCount(['id' => $X, 'role' => 'viewer'], at('10:36')) === null && PickupCalls::navCount(['id' => $X, 'role' => 'scanner'], at('10:36')) === null);
    Settings::set('pickup_call_on', false, 'bool', 'trip');
    PickupCalls::flush();
    check('navCount: pickup_call_on off = null', PickupCalls::navCount($aA, at('10:36')) === null);
    Database::run('DELETE FROM settings WHERE skey = :k', ['k' => 'pickup_call_on']);
    Settings::flush();
    PickupCalls::flush();

    /* ================================================================= */
    section('3. escalation: a list nobody touched rings the office, once');
    Settings::set('pickup_call_escalate_min', 40, 'int', 'trip');
    Settings::flush();
    $r1 = PickupCalls::run(at('10:46'));
    $r2 = PickupCalls::run(at('11:16'));
    check('escalate_min 40: 11 min - nothing; 41 min but the bus is due at the stop (11:00 <= 11:16) - nothing',
        $r1['escalated'] === 0 && $r2['escalated'] === 0 && $esc() === [], json_encode([$r1, $r2]));
    Database::run('DELETE FROM settings WHERE skey = :k', ['k' => 'pickup_call_escalate_min']);
    Settings::set('pickup_call_escalate_on', false, 'bool', 'trip');
    Settings::flush();
    $r = PickupCalls::run(at('10:46'));
    check('pickup_call_escalate_on off: nothing', $r['escalated'] === 0 && $esc() === [], json_encode($r));
    Database::run('DELETE FROM settings WHERE skey = :k', ['k' => 'pickup_call_escalate_on']);
    Settings::flush();
    check('defaults: on, 10 minutes (3-60)', PickupCalls::escalateOn() && PickupCalls::escalateMinutes() === 10);
    $r = PickupCalls::run(at('10:44'));
    check('9 minutes without a mark: not yet', $r['escalated'] === 0 && $esc() === [], json_encode($r));
    $r = PickupCalls::run(at('10:46'));
    $e = $esc();
    $eA = $e['a:' . $A . '@opsb'] ?? null;
    $eD = $e['d:' . OH_DESK . '@opsb'] ?? null;
    check('11 minutes without a mark, bus 14 min away: the office is rung for both lists', $r['escalated'] === 2 && $eA !== null && $eD !== null, json_encode($r));
    check('…as pickup_call_office, ringing, link to the list', $eA !== null && $eA['event'] === 'pickup_call_office' && (int) $eA['ring'] === 1
        && $eA['ring_until'] !== null && (string) $eA['link'] === '/admin/pickup-calls.php?t=' . (int) $ob['a:' . $A]['id'], json_encode($eA));
    check('…the words: escalated, stop, count, timetable label; whose list and how long', $eA !== null
        && str_contains((string) $eA['title'], 'Escalated') && str_contains((string) $eA['title'], 'Opsb — Chowk · 1 यात्रु')
        && str_contains((string) $eA['title'], 'तालिका अनुसार') && str_contains((string) $eA['body'], 'Ops2 Agent Aama')
        && str_contains((string) $eA['body'], '11 min') && $eD !== null && str_contains((string) $eD['body'], OH_DESK), json_encode([$eA['title'] ?? '', $eA['body'] ?? '']));
    check('…no phone number in the title or body', $eA !== null && $eD !== null
        && preg_match('/\d{7,}/', $eA['title'] . ' ' . $eA['body'] . ' ' . $eD['title'] . ' ' . $eD['body']) !== 1);
    check('…heard by the manager, not by the agent or the counter', $eA !== null && AlertBus::visibleTo($aM, $eA)
        && !AlertBus::visibleTo($aA, $eA) && !AlertBus::visibleTo($aC, $eA));
    check('…audited (pickup.call_escalated)', Database::exists("SELECT 1 FROM audit_logs WHERE action = 'pickup.call_escalated' AND entity_id = :t",
        ['t' => (string) $ob['a:' . $A]['id']]));
    $r = PickupCalls::run(at('10:49'));
    check('a later run: no second ring for the same list', $r['escalated'] === 0 && count($esc()) === 2
        && (int) Database::scalar("SELECT COUNT(*) FROM alert_events WHERE src_key LIKE 'pcall:%:esc' AND link IN (:a, :b)",
            ['a' => '/admin/pickup-calls.php?t=' . (int) $ob['a:' . $A]['id'], 'b' => '/admin/pickup-calls.php?t=' . (int) $ob['d:' . OH_DESK]['id']], 0) === 2, json_encode($r));
    PickupCalls::close((int) $ob['a:' . $A]['id'], 'test', at('10:50'));
    check('closing the list stops the escalation ring too', (int) Database::scalar('SELECT COUNT(*) FROM alert_events WHERE src_key = :k AND ring_until > :n',
        ['k' => PickupCalls::escalateKey((int) $ob['a:' . $A]['id']), 'n' => date('Y-m-d H:i:s', at('10:50'))], 0) === 0);

    $r = PickupCalls::run(at('11:35'));
    $oc = $byOwner('opsc');
    check('11:35: Opsc lists for the agent and the office (nobody covers Opsc)', isset($oc['a:' . $A], $oc['office']), json_encode(array_keys($oc)) . json_encode($r));
    $mk1 = PickupCalls::mark($aA, (int) $oc['a:' . $A]['id'], $bA2, 'called', '', at('11:36'));
    $r = PickupCalls::run(at('11:47'));
    $e = $esc();
    check('a list with one mark (even "called") is not escalated; the office\'s own list never is', $mk1['ok'] && $r['escalated'] === 0
        && !isset($e['a:' . $A . '@opsc']) && !isset($e['office@opsc']) && count($e) === 2, json_encode($r) . json_encode(array_keys($e)));
    $cron = (string) file_get_contents(dirname(__DIR__) . '/cron/pickup-calls.php');
    check('cron: an escalation is delivered at once like a ring', str_contains($cron, "\$out['escalated']") && str_contains($cron, 'AlertBus::deliver('));

    /* ================================================================= */
    section('4. findable: menu row, home tile + strip, hub, home app (each in its own process)');
    $tOc = (int) $oc['a:' . $A]['id'];
    $pA = page('__probe__', [], [], 'agent', $A);
    $jA = is_array($pA['json']) ? $pA['json'] : [];
    $rowA = $jA['nav']['pickup-calls.php'] ?? null;
    check('agent: menu row "📞 फोन गर्नुपर्ने यात्रु · Pickup calls (1)", badge 1, hot', $rowA !== null
        && str_contains((string) $rowA['label'], 'फोन गर्नुपर्ने यात्रु · Pickup calls (1)') && (int) $rowA['badge'] === 1 && $rowA['hot'] === true,
        $pA['err'] . json_encode($rowA, JSON_UNESCAPED_UNICODE) . mb_substr($pA['body'], 0, 300));
    $posA = array_search('calls', (array) ($jA['hero'] ?? []), true);
    check('agent: the "calls" tile in the first three of the hero row (after sell / counter mode), badge 1 (own lists)', $posA !== false && $posA <= 2
        && (int) ($jA['calls']['badge'] ?? 0) === 1
        && ($jA['calls']['href'] ?? '') === '/admin/pickup-calls.php', json_encode($jA['hero'] ?? null));
    check('agent: the old hero tiles stay (sell, counter, my tickets, my chalani, wallet, ID)',
        array_diff(['sell', 'mytix', 'mychalani', 'wallet', 'id'], (array) ($jA['hero'] ?? [])) === [], json_encode($jA['hero'] ?? null));
    check('agent: the strip says "📞 1 फोन गर्नुपर्ने सूची"', count(array_filter((array) ($jA['strip'] ?? []), static fn($s) => str_contains((string) $s, '📞 1 फोन गर्नुपर्ने सूची'))) === 1,
        json_encode($jA['strip'] ?? null, JSON_UNESCAPED_UNICODE));
    $pC = page('__probe__', [], [], 'counter', $C);
    $jC = is_array($pC['json']) ? $pC['json'] : [];
    check('counter (desk OPS2D): menu row with (1), tile with badge 1', str_contains((string) ($jC['nav']['pickup-calls.php']['label'] ?? ''), 'Pickup calls (1)')
        && (int) ($jC['calls']['badge'] ?? 0) === 1, $pC['err'] . json_encode($jC['nav']['pickup-calls.php'] ?? null, JSON_UNESCAPED_UNICODE));
    $pC2 = page('__probe__', [], [], 'counter', $C2);
    $jC2 = is_array($pC2['json']) ? $pC2['json'] : [];
    check('a counter without a desk: no menu row, no tile (no empty door)', $jC2 !== [] && !isset($jC2['nav']['pickup-calls.php']) && $jC2['calls'] === null, $pC2['err']);
    $pM = page('__probe__', [], [], 'manager', $M);
    $jM = is_array($pM['json']) ? $pM['json'] : [];
    check('manager: menu row with the office count (>= 3 open: the desk Opsb + two Opsc), tile not in the hero row of eight',
        (int) ($jM['nav']['pickup-calls.php']['badge'] ?? 0) >= 3 && !in_array('calls', array_slice((array) ($jM['hero'] ?? []), 0, 8), true)
        && in_array('calls', (array) ($jM['more'] ?? []), true), $pM['err'] . json_encode([$jM['nav']['pickup-calls.php'] ?? null, $jM['hero'] ?? null], JSON_UNESCAPED_UNICODE));
    $pX = page('__probe__', [], [], 'accountant', $X);
    $jX = is_array($pX['json']) ? $pX['json'] : [];
    check('accountant (no pickups.call): no menu row, no tile', $jX !== [] && !isset($jX['nav']['pickup-calls.php']) && $jX['calls'] === null, $pX['err']);
    $hub = page('admin/hub.php', [], [], 'agent', $A);
    check('hub (agent): "needs you" line for the open list, renders clean', $hub['http'] === 200 && $hub['err'] === ''
        && str_contains($hub['body'], 'pickup call lists open') && str_contains($hub['body'], 'Live buses'), $hub['err'] . mb_substr(strip_tags($hub['body']), 0, 200));
    $home = page('admin/home.php', [], [], 'agent', $A);
    check('home (agent): the 📞 app with the open list, one tap to it', $home['http'] === 200 && $home['err'] === ''
        && str_contains($home['body'], 'Pickup calls — every open list') && str_contains($home['body'], '/admin/pickup-calls.php?t=' . $tOc)
        && str_contains($home['body'], 'तालिका अनुसार'), $home['err'] . mb_substr(strip_tags($home['body']), 0, 200));

    /* ================================================================= */
    section('5. TripNotify: the timetable "departed" skips ONLY the bookings the GPS "started" reached');
    $notice = static function (int $bid, int $sid, ?int $ok, string $ch): void {
        Database::insert('journey_notices', ['booking_id' => $bid, 'schedule_id' => $sid, 'event' => 'started', 'ekey' => '',
            'channels' => $ch, 'ok' => $ok, 'detail' => 'ops2h test', 'created_at' => date('Y-m-d H:i:s'), 'sent_at' => date('Y-m-d H:i:s')]);
    };
    $ph = '0000000000';   // a stand-in number: the old message path runs (claim, then "no usable number") - nothing leaves the machine
    $x1 = $book($T1, OH_TN1, 'Opsa — Bus Park', null, $ph);
    $y1 = $book($T1, OH_TN1, 'Opsa — Bus Park', null, $ph);
    $z1 = $book($T1, OH_TN1, 'Opsa — Bus Park', null, $ph);
    $notice($x1, $T1, 1, 'push');   // the GPS "started" reached X (a push)
    $notice($y1, $T1, 0, 'none');   // claimed for Y but nobody heard it (no push, window closed)
    check('journeyReachedStarted: only X (ok = 1), not Y (ok = 0), not Z (no row)', TripNotify::journeyReachedStarted($T1) === [$x1 => true],
        json_encode(TripNotify::journeyReachedStarted($T1)));
    Database::insert('live_trips', ['trip_ref' => LiveTrips::tripRef($T1), 'schedule_id' => $T1, 'route_id' => $rid, 'departure_at' => date('Y-m-d H:i:s', time() - 600),
        'started_at' => date('Y-m-d H:i:s', time() - 600), 'status' => 'running', 'last_ping_at' => date('Y-m-d H:i:s', time() - 20),
        'last_lat' => 21.05, 'last_lng' => 72.0, 'last_acc_m' => 12]);
    check('a live GPS trip runs (journey1 would have skipped EVERYONE)', TripNotify::journeyTakesDeparted($T1) === true);
    $ev = static fn(int $bid): array => array_column(Database::fetchAll("SELECT event FROM trip_events WHERE booking_id = :b", ['b' => $bid]), 'event');
    $res = TripNotify::markTrip($T1, 'departed', 0);
    check('lifecycle "departed": X not messaged again; Y and Z get the old message (claimed)', !in_array('departed', $ev($x1), true)
        && in_array('departed', $ev($y1), true) && in_array('departed', $ev($z1), true), json_encode([$ev($x1), $ev($y1), $ev($z1)]));
    check('…result: gps 1, tried 2 (the stand-in number cannot be delivered), the message says live GPS', ($res['gps'] ?? null) === 1
        && $res['notified'] + $res['failed'] === 2 && str_contains($res['message'], '1 passenger already heard') && str_contains($res['message'], 'live GPS'), json_encode($res));
    check('…the trip is marked departed', (string) Database::scalar('SELECT status FROM schedules WHERE id = :s', ['s' => $T1]) === 'departed');
    $res2 = TripNotify::markTrip($T1, 'departed', 0);
    check('pressing it again: nobody twice (Y, Z already had it), X still skipped', $res2['notified'] === 0 && $res2['failed'] === 0 && $res2['skipped'] === 2
        && $res2['gps'] === 1 && count(array_filter($ev($y1), static fn($e) => $e === 'departed')) === 1, json_encode($res2));
    Database::delete('live_trips', 'schedule_id = :s', ['s' => $T1]);

    $x2 = $book($T2, OH_TN2, 'Opsa — Bus Park', null, $ph);
    $notice($x2, $T2, 1, 'push');
    $res = TripNotify::markTrip($T2, 'departed', $M);
    check('an office click ("Bus started" by a person): everyone, as before - X too', in_array('departed', $ev($x2), true) && ($res['gps'] ?? -1) === 0, json_encode($res));

    $x3 = $book($T3, OH_TN3, 'Opsa — Bus Park', null, $ph);
    $notice($x3, $T3, 1, 'wa');   // reached by the free WhatsApp inside the window
    Settings::set('trip_status_notify', false, 'bool', 'notify');
    Settings::flush();
    $res = TripNotify::markTrip($T3, 'departed', 0);
    check('messages switched off: nobody messaged, the message says so and counts the GPS-told', $ev($x3) === [] && str_contains($res['message'], 'switched off')
        && str_contains($res['message'], 'live GPS') && ($res['gps'] ?? 0) === 1, json_encode($res));
    Settings::set('trip_status_notify', true, 'bool', 'notify');
    Settings::flush();

    /* ================================================================= */
    section('6. CommandCenter::approvals(): the missing queues, counts + links');
    $apprOf = static function (): array {
        $o = [];
        foreach (CommandCenter::approvals() as $a) { $o[(string) $a['href']] = $a; }
        return $o;
    };
    $before = $apprOf();
    $new = ['/admin/agent-deposits.php', '/admin/ticket-requests.php', '/admin/login-requests.php', '/admin/offline-requests.php', '/admin/trip-expenses.php'];
    check('no session (cron / CLI): all five new rows listed', array_diff($new, array_keys($before)) === [], json_encode(array_keys($before)));
    check('…the old six are still there', isset($before['/admin/payments.php'], $before['/admin/settlements.php'], $before['/admin/refunds.php'], $before['/admin/team.php?tab=approvals']));
    check('…Nepali first, then English', count(array_filter($new, static fn($h) => preg_match('/\p{Devanagari}.* · [A-Z]/u', (string) ($before[$h]['label'] ?? '')) === 1)) === 5,
        json_encode(array_map(static fn($h) => $before[$h]['label'] ?? '', $new), JSON_UNESCAPED_UNICODE));
    Database::insert('agent_deposits', ['agent_admin_id' => $A, 'country' => 'IN', 'currency' => 'INR', 'amount' => 700, 'amount_inr' => 700,
        'utr' => 'OPS2H' . strtoupper(bin2hex(random_bytes(5))), 'status' => 'pending', 'created_by' => $A]);
    Database::insert('agent_deposits', ['agent_admin_id' => $A, 'country' => 'IN', 'currency' => 'INR', 'amount' => 900, 'amount_inr' => 900,
        'utr' => 'OPS2H' . strtoupper(bin2hex(random_bytes(5))), 'status' => 'confirmed', 'created_by' => $A]);
    $pnrX = (string) Database::scalar('SELECT pnr FROM bookings WHERE id = :b', ['b' => $x1]);
    Database::insert('ticket_requests', ['booking_id' => $x1, 'pnr' => $pnrX, 'kind' => 'change_date', 'wanted_date' => OH_TN3, 'status' => 'open']);
    Database::insert('ticket_requests', ['booking_id' => $x1, 'pnr' => $pnrX, 'kind' => 'change_date', 'wanted_date' => OH_TN3, 'status' => 'done']);
    Database::insert('login_recovery_requests', ['admin_id' => $A, 'code_typed' => 'OPS2H-TEST', 'kind' => 'setup', 'reason' => 'asked', 'status' => 'open']);
    Database::insert('offline_requests', ['uuid' => 'ops2h' . bin2hex(random_bytes(15)), 'admin_id' => $C, 'name' => 'Ops2 Offline', 'seats' => 1,
        'cash_taken' => 2000, 'received_at' => date('Y-m-d H:i:s'), 'status' => 'failed', 'fail_reason' => 'bus full (test)']);
    Database::insert('offline_requests', ['uuid' => 'ops2h' . bin2hex(random_bytes(15)), 'admin_id' => $C, 'name' => 'Ops2 Offline ok', 'seats' => 1,
        'cash_taken' => 2000, 'total_amount' => 2000, 'received_at' => date('Y-m-d H:i:s'), 'status' => 'ticketed']);
    $exp = static fn(array $o): int => Database::insert('trip_expenses', $o + ['route_id' => $rid, 'expense_date' => date('Y-m-d'), 'schedule_id' => $SP,
        'category' => 'diesel', 'currency' => 'INR', 'diesel' => (float) ($o['total'] ?? 0)]);
    $exp(['total' => 1500, 'amount' => 1500, 'driver_id' => 987654, 'note' => '[ops2h] [crew] diesel']);                       // waits
    $exp(['total' => 800, 'amount' => 800, 'driver_id' => 987654, 'note' => '[ops2h] [crew] toll', 'updated_by' => $M]);       // the office saved it
    $old = $exp(['total' => 600, 'amount' => 600, 'driver_id' => 987654, 'note' => '[ops2h] [crew] old']);
    Database::run('UPDATE trip_expenses SET created_at = (NOW() - INTERVAL 8 DAY) WHERE id = :i', ['i' => $old]);                 // older than 7 days
    $exp(['total' => 400, 'amount' => 400, 'note' => '[ops2h] office entry']);                                                   // not a crew row
    $after = $apprOf();
    $d = static fn(string $h): int => (int) ($after[$h]['n'] ?? 0) - (int) ($before[$h]['n'] ?? 0);
    $da = static fn(string $h): float => round((float) ($after[$h]['amount'] ?? 0) - (float) ($before[$h]['amount'] ?? 0), 2);
    check('agent deposits: +1 pending (the confirmed one not), amount +700', $d('/admin/agent-deposits.php') === 1 && $da('/admin/agent-deposits.php') === 700.0,
        $d('/admin/agent-deposits.php') . ' / ' . $da('/admin/agent-deposits.php'));
    check('date / seat requests: +1 open (the done one not)', $d('/admin/ticket-requests.php') === 1);
    check('login / PIN requests: +1 open', $d('/admin/login-requests.php') === 1);
    check('offline desk: +1 failed (the matching ticketed one not)', $d('/admin/offline-requests.php') === 1);
    check('crew costs: +1 (not the office-saved, not the 8-day-old, not the office entry), amount +1500', $d('/admin/trip-expenses.php') === 1
        && $da('/admin/trip-expenses.php') === 1500.0, $d('/admin/trip-expenses.php') . ' / ' . $da('/admin/trip-expenses.php'));
    $pX = page('__probe__', [], [], 'accountant', $X);
    $jX = is_array($pX['json']) ? $pX['json'] : [];
    check('signed in as an accountant: no "Login & PIN" row (staff.manage), the four others listed', isset($jX['approvals']['/admin/agent-deposits.php'],
        $jX['approvals']['/admin/ticket-requests.php'], $jX['approvals']['/admin/offline-requests.php'], $jX['approvals']['/admin/trip-expenses.php'])
        && !isset($jX['approvals']['/admin/login-requests.php']), $pX['err'] . json_encode(array_keys((array) ($jX['approvals'] ?? []))));

    /* ================================================================= */
    section('7. admin/index.php: the bus update and the notice to agents');
    $src = (string) file_get_contents(dirname(__DIR__) . '/admin/index.php');
    check('no key_values write, no agent_broadcast_active write, no hand-made CSRF field', preg_match('/INSERT\s+INTO\s+key_values/i', $src) !== 1
        && preg_match("/VALUES\s*\('agent_broadcast_active'/i", $src) !== 1 && !str_contains($src, 'name="csrf"'));
    check('announce is guarded (method_exists) and the delay goes through TripNotify::notifyDelay', str_contains($src, "method_exists('JourneyNotify', 'announce')")
        && str_contains($src, 'TripNotify::notifyDelay(') && str_contains($src, 'StaffMsg::broadcast('));
    $g = page('admin/index.php', [], [], 'manager', $M);
    check('manager: dashboard renders with "📍 बसको खबर · Bus update" + "📢 Notice to agents", the real CSRF field', $g['http'] === 200 && $g['err'] === ''
        && str_contains($g['body'], 'बसको खबर · Bus update') && str_contains($g['body'], 'Notice to agents')
        && str_contains($g['body'], 'name="' . CSRF_TOKEN_NAME . '"') && str_contains($g['body'], 'name="kind" value="meal"'), $g['err'] . mb_substr(strip_tags($g['body']), 0, 300));
    $g = page('admin/index.php', [], [], 'accountant', $X);
    check('accountant: no bus update, no notice button (no schedules.manage / staff.manage)', $g['http'] === 200 && $g['err'] === ''
        && !str_contains($g['body'], 'id="modalLiveBus"') && !str_contains($g['body'], 'id="modalBroadcast"'), $g['err']);
    $delayOf = static fn(): array => Database::fetch('SELECT delay_minutes, delay_note FROM schedules WHERE id = :s', ['s' => $SD]) ?? [];
    $post = static fn(array $p, string $role = 'manager', int $id = 0): array => page('admin/index.php', $p, [], $role, $id > 0 ? $id : $M);
    $p = $post(['action' => 'quick_live_bus', 'schedule_id' => $SD, 'kind' => 'late', 'minutes' => '25', 'note' => 'traffic at Opsb']);
    $dl = $delayOf();
    check('⏰ late 25: delay_minutes 25 + the note, as admin/trips.php; the flash says so', $p['http'] === 200 && $p['err'] === ''
        && (int) $dl['delay_minutes'] === 25 && (string) $dl['delay_note'] === 'traffic at Opsb' && str_contains($p['body'], 'Delay set: 25 minutes'),
        $p['err'] . json_encode($dl) . mb_substr(strip_tags($p['body']), 0, 200));
    check('…audited trip.set_delay (dashboard bus update) with the old value', Database::exists("SELECT 1 FROM audit_logs WHERE action = 'trip.set_delay' AND entity_id = :s
        AND detail LIKE '%dashboard bus update%' AND new_value LIKE '%25%'", ['s' => (string) $SD]));
    $p = $post(['action' => 'quick_live_bus', 'schedule_id' => $SD, 'kind' => 'late', 'minutes' => '']);
    check('⏰ late without minutes: refused, the delay unchanged', str_contains($p['body'], 'How many minutes late') && (int) $delayOf()['delay_minutes'] === 25);
    $p = $post(['action' => 'quick_live_bus', 'schedule_id' => $SD, 'kind' => 'late', 'minutes' => '40'], 'accountant', $X);
    check('accountant (no schedules.manage) posting a delay: refused, unchanged', str_contains($p['body'], 'Only the office (schedules.manage)') && (int) $delayOf()['delay_minutes'] === 25);
    $p = $post(['action' => 'quick_live_bus', 'schedule_id' => $SD, 'kind' => 'ontime']);
    check('✅ on time: the delay is cleared', (int) $delayOf()['delay_minutes'] === 0 && $delayOf()['delay_note'] === null && str_contains($p['body'], 'Delay cleared'));
    $annN = static fn(): int => (int) Database::scalar('SELECT COUNT(*) FROM trip_announcements WHERE schedule_id = :s', ['s' => $SD], 0);
    $p = $post(['action' => 'quick_live_bus', 'schedule_id' => $SD, 'kind' => 'meal', 'minutes' => '30', 'note' => 'Hotel Sagar']);
    $ann = Database::fetch('SELECT * FROM trip_announcements WHERE schedule_id = :s ORDER BY id DESC LIMIT 1', ['s' => $SD]);
    check('🍛 meal 30: JourneyNotify::announce - by office, the signed-in person, kind / minutes / text kept', $ann !== null && $ann['kind'] === 'meal'
        && (int) $ann['minutes'] === 30 && $ann['text'] === 'Hotel Sagar' && $ann['by_type'] === 'office' && (int) $ann['by_id'] === $M
        && $ann['by_name'] === 'Ops2 Manager Mama', $p['err'] . json_encode($ann, JSON_UNESCAPED_UNICODE) . mb_substr(strip_tags($p['body']), 0, 300));
    check('…the flash is honest: saved for the track page, nobody on this bus to tell', str_contains($p['body'], 'no passenger on this bus to tell right now'));
    $p = $post(['action' => 'quick_live_bus', 'schedule_id' => $T2, 'kind' => 'border']);
    check('a bus not on the road (a far-future departure): announce refuses, the office reads it, nothing saved', str_contains($p['body'], 'class="flash bad"')
        && (int) Database::scalar('SELECT COUNT(*) FROM trip_announcements WHERE schedule_id = :s', ['s' => $T2], 0) === 0, mb_substr(strip_tags($p['body']), 0, 200));
    $before = $annN();
    $p = $post(['action' => 'quick_live_bus', 'schedule_id' => $SD, 'kind' => 'custom', 'note' => '']);
    check('📢 other notice without text: refused, nothing saved', str_contains($p['body'], 'Type the notice') && $annN() === $before);
    $p = $post(['action' => 'quick_live_bus', 'schedule_id' => $SD, 'kind' => 'custom', 'note' => 'call 9800012345 for the bus']);
    check('…with a phone number: announce refuses it, the person reads why', str_contains($p['body'], 'No phone numbers in a passenger notice') && $annN() === $before,
        mb_substr(strip_tags($p['body']), 0, 300));
    Settings::set('trip_announce_on', false, 'bool', 'journey');
    Settings::flush();
    $p = $post(['action' => 'quick_live_bus', 'schedule_id' => $SD, 'kind' => 'border']);
    check('announcements switched off: the office reads that, nothing saved', str_contains($p['body'], 'switched off by the office') && $annN() === $before);
    Settings::set('trip_announce_on', true, 'bool', 'journey');
    Settings::flush();

    Settings::set('staffmsg_on', false, 'bool', 'agent');
    Settings::flush();
    $p = $post(['action' => 'quick_broadcast', 'broadcast_message' => 'test', 'audience' => 'counters']);
    check('office chat off: the notice is refused, nothing written (no public setting)', str_contains($p['body'], 'Office chat is not set up')
        && Database::fetch("SELECT 1 FROM settings WHERE skey = 'agent_broadcast_active'") === null);
    Settings::set('staffmsg_on', true, 'bool', 'agent');
    Settings::flush();
    $p = $post(['action' => 'quick_broadcast', 'broadcast_message' => 'test', 'audience' => 'counters'], 'accountant', $X);
    check('accountant (no staff.manage): refused', str_contains($p['body'], 'Only the office (staff.manage)'));
    /* the real send, to the active counters: their office-chat threads are put back exactly afterwards */
    $counters = array_map('intval', array_column(Database::fetchAll("SELECT id FROM admins WHERE is_active = 1 AND role = 'counter'"), 'id'));
    foreach ($counters as $cid) {
        $bcSnap['g:' . $cid] = Database::fetch('SELECT * FROM staff_threads WHERE uniq_key = :k', ['k' => 'g:' . $cid]);
    }
    $bcMsg = 'OPS2H test notice ' . bin2hex(random_bytes(4));
    $uuid  = vsprintf('%s%s-%s-%s-%s-%s%s%s', str_split(bin2hex(random_bytes(16)), 4));
    $p = $post(['action' => 'quick_broadcast', 'broadcast_message' => $bcMsg, 'audience' => 'counters', 'client_uuid' => $uuid]);
    $got = (int) Database::scalar("SELECT COUNT(*) FROM staff_messages WHERE body = :b AND kind = 'announce' AND side = 'office'", ['b' => $bcMsg], 0);
    check('📢 to counters: one announcement in every active counter\'s office chat, the flash counts them', $got === count($counters) && $got >= 2
        && str_contains($p['body'], 'Sent to ' . $got . ' in their office chat'), $p['err'] . $got . ' / ' . count($counters) . ' ' . mb_substr(strip_tags($p['body']), 0, 200));
    check('…the test counters got it', (int) Database::scalar("SELECT COUNT(*) FROM staff_messages m JOIN staff_threads t ON t.id = m.thread_id
        WHERE m.body = :b AND t.agent_admin_id IN (:c1, :c2)", ['b' => $bcMsg, 'c1' => $C, 'c2' => $C2], 0) === 2);
    check('…audited with the text (staffmsg.broadcast_text) and by StaffMsg (staffmsg.broadcast); no public setting',
        Database::exists("SELECT 1 FROM audit_logs WHERE action = 'staffmsg.broadcast_text' AND new_value LIKE :t", ['t' => '%' . $bcMsg . '%'])
        && Database::exists("SELECT 1 FROM audit_logs WHERE action = 'staffmsg.broadcast' AND actor_id = :a", ['a' => $M])
        && Database::fetch("SELECT 1 FROM settings WHERE skey = 'agent_broadcast_active'") === null);
    $p = $post(['action' => 'quick_broadcast', 'broadcast_message' => $bcMsg, 'audience' => 'counters', 'client_uuid' => $uuid]);
    check('the same form sent twice (same client_uuid): no second copy', (int) Database::scalar("SELECT COUNT(*) FROM staff_messages WHERE body = :b", ['b' => $bcMsg], 0) === $got);

    /* the JavaScript of the bus update sheet parses */
    if (preg_match('~<script>\s*\(function \(\) \{\s*var f = document\.getElementById\(\'buForm\'\).*?</script>~s', $src, $js) === 1) {
        $tmp = tempnam(sys_get_temp_dir(), 'ops2js');
        file_put_contents($tmp . '.js', substr($js[0], 8, -9));
        $nodeOut = (string) shell_exec('node --check ' . escapeshellarg($tmp . '.js') . ' 2>&1');
        @unlink($tmp . '.js');
        @unlink($tmp);
        check('bus update sheet JS: node --check', trim($nodeOut) === '' || stripos($nodeOut, 'not recognized') !== false || stripos($nodeOut, 'not found') !== false, $nodeOut);
    } else {
        check('bus update sheet JS found', false);
    }

    /* ================================================================= */
    section('8. the migration: idempotent, the escalation switches, the old public row made private');
    $sql = (string) file_get_contents(dirname(__DIR__) . '/database/upgrade-2026-11-30-ops2-hofix.sql');
    check('no DROP / DELETE / ALTER, INSERT IGNORE only for settings', preg_match('/\b(DROP|DELETE|ALTER|TRUNCATE)\b/i', preg_replace('/^--.*$/m', '', $sql) ?? '') !== 1
        && str_contains($sql, 'INSERT IGNORE INTO `settings`'));
    Database::run('DELETE FROM settings WHERE skey IN (\'pickup_call_escalate_on\', \'pickup_call_escalate_min\')');
    Settings::set('agent_broadcast_active', 'old internal notice', 'string', 'agent', true);
    Settings::flush();
    check('before: the old notice is in the PUBLIC settings feed (the leak)', array_key_exists('agent_broadcast_active', Settings::publicSettings()));
    $apply = static function () use ($sql): void {
        foreach (preg_split('/;\s*$/m', (string) preg_replace('/^--.*$/m', '', $sql)) ?: [] as $stmt) {
            if (trim($stmt) !== '') { Database::query(trim($stmt)); }
        }
    };
    $apply();
    $apply();   // twice: idempotent
    Settings::flush();
    check('after (twice): escalate_on 1, escalate_min 10, one row each', (string) Database::scalar("SELECT svalue FROM settings WHERE skey = 'pickup_call_escalate_on'") === '1'
        && (string) Database::scalar("SELECT svalue FROM settings WHERE skey = 'pickup_call_escalate_min'") === '10'
        && (int) Database::scalar("SELECT COUNT(*) FROM settings WHERE skey IN ('pickup_call_escalate_on', 'pickup_call_escalate_min')") === 2);
    check('…the old notice is private now (kept, not deleted)', !array_key_exists('agent_broadcast_active', Settings::publicSettings())
        && (string) Database::scalar("SELECT svalue FROM settings WHERE skey = 'agent_broadcast_active'") === 'old internal notice');
    Settings::set('pickup_call_escalate_min', 25, 'int', 'trip');
    $apply();
    Settings::flush();
    check('…an owner\'s value is never overwritten', PickupCalls::escalateMinutes() === 25);
} catch (Throwable $e) {
    check('no exception', false, $e->getMessage() . ' @ ' . $e->getFile() . ':' . $e->getLine());
} finally {
    PickupCalls::$pusher = null;
    PickupCalls::$fixFn = null;
    /* the notice test: the counters' office chat exactly as it was */
    if ($bcMsg !== '') {
        try {
            foreach (Database::fetchAll('SELECT id, thread_id FROM staff_messages WHERE body = :b', ['b' => $bcMsg]) as $m) {
                Database::delete('staff_messages', 'id = :i', ['i' => (int) $m['id']]);
            }
            foreach ($bcSnap as $key => $row) {
                if ($row === null) {
                    foreach (Database::fetchAll('SELECT id FROM staff_threads WHERE uniq_key = :k', ['k' => $key]) as $t) {
                        Database::delete('staff_thread_reads', 'thread_id = :t', ['t' => (int) $t['id']]);
                        Database::delete('staff_threads', 'id = :t', ['t' => (int) $t['id']]);
                    }
                } else {
                    Database::update('staff_threads', array_intersect_key($row, array_flip(['status', 'priority', 'last_msg_id', 'last_msg_at', 'last_side',
                        'last_preview', 'msg_count', 'closed_at'])), 'id = :i', ['i' => (int) $row['id']]);
                }
            }
            Database::run("DELETE FROM audit_logs WHERE action IN ('staffmsg.broadcast', 'staffmsg.broadcast_text') AND created_at >= :s AND (actor_id = :a OR new_value LIKE :t)",
                ['s' => $START, 'a' => $M ?? 0, 't' => '%' . $bcMsg . '%']);
        } catch (Throwable $e) {
            echo '  (notice cleanup: ' . $e->getMessage() . ")\n";
        }
    }
    $restoreSettings();
    $cleanup();
    PickupCalls::flush();
    $left = (int) Database::scalar("SELECT COUNT(*) FROM bookings WHERE pnr LIKE '" . OH_TAG . "%'", [], 0)
          + (int) Database::scalar('SELECT COUNT(*) FROM routes WHERE route_code = :c', ['c' => OH_ROUTE], 0)
          + (int) Database::scalar('SELECT COUNT(*) FROM counter_locations WHERE code = :c', ['c' => OH_DESK], 0)
          + (int) Database::scalar("SELECT COUNT(*) FROM admins WHERE username LIKE 'ops2h\\_%'", [], 0)
          + (int) Database::scalar("SELECT COUNT(*) FROM live_trips WHERE trip_ref LIKE 'OPS2H%'", [], 0)
          + (int) Database::scalar("SELECT COUNT(*) FROM agent_deposits WHERE utr LIKE 'OPS2H%'", [], 0)
          + (int) Database::scalar("SELECT COUNT(*) FROM trip_expenses WHERE note LIKE '[ops2h]%'", [], 0)
          + (int) Database::scalar("SELECT COUNT(*) FROM offline_requests WHERE uuid LIKE 'ops2h%'", [], 0)
          + (int) Database::scalar("SELECT COUNT(*) FROM login_recovery_requests WHERE code_typed = 'OPS2H-TEST'", [], 0)
          + ($bcMsg !== '' ? (int) Database::scalar('SELECT COUNT(*) FROM staff_messages WHERE body = :b', ['b' => $bcMsg], 0) : 0);
    check('cleanup: no test rows left behind', $left === 0, (string) $left);
}
echo "\n  $PASS passed, $FAIL failed\n";
exit($FAIL > 0 ? 1 : 0);
