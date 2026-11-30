<?php
/**
 * =====================================================================
 *  journey1-pickup-test.php - "३० मिनेट अगाडि यात्रुलाई फोन · Call pickup passengers 30 min before"
 *  (journey1 unit 3, owner 30 Nov 2026, #56a; includes/pickupcalls.php). On the test database only,
 *  on its own route / departure / staff, all removed afterwards:
 *
 *    1. timing on the TIMETABLE: 40 min out = nothing, 25 min out = the lists, labelled timetable;
 *       the bus's delay_minutes moves the time; a pending hold that ran out is left out
 *    2. who gets it: the agent seller (own bookings), the desk of that town, the office; boarded and
 *       walk-in (no number) bookings are not called; fallback switch
 *    3. dedupe: a second run makes no new list / ring / push; a late sale joins its owner's list and
 *       rings again
 *    4. scope: an agent cannot see or mark another seller's passenger, a counter not another desk's
 *    5. close rules: all answered -> closed + ring stopped; 'called' never wipes an answer; the live
 *       coach passed the stop -> closed; timetable time long past -> closed
 *    6. GPS: a fresh fix of this coach wins over the timetable, labelled GPS, no passenger push;
 *       a stale fix is not used
 *    7. no phone number in any alert title / body / passenger push; switches; permission + event rows
 *
 *    php -c .claude/php-dev.ini tests/journey1-pickup-test.php
 * =====================================================================
 */
declare(strict_types=1);
if (PHP_SAPI !== 'cli') { http_response_code(403); exit('CLI only.'); }

/* ---- runner: one admin page in its own process (the tests/crew1-agent-location-test.php harness) ---- */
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
    $_SESSION[ADMIN_SESSION_KEY] = ['id' => $id, 'username' => 'pct_' . $role, 'full_name' => 'Pct ' . $role, 'role' => $role,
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
    return ['http' => (int) ($meta['http'] ?? 0), 'body' => $out, 'err' => $unc . (string) ($meta['err'] ?? ''), 'json' => json_decode(trim($out), true)];
}

require_once dirname(__DIR__) . '/includes/bootstrap.php';
require_once INCLUDE_PATH . '/pickupcalls.php';

if (DB_NAME !== 'shari_test') { exit("Refusing to run: DB_NAME is not shari_test.\n"); }

const PC_DATE  = '2099-11-27';
const PC_TAG   = 'SHG-PCT-';
const PC_ROUTE = 'PCT-J1';
const PC_DESK  = 'PCTD';
const PC_USERS = ['pct_agent_a', 'pct_agent_b', 'pct_counter', 'pct_manager'];

$PASS = 0; $FAIL = 0;
function check(string $l, bool $ok, string $extra = ''): void {
    global $PASS, $FAIL;
    if ($ok) { $PASS++; echo "  \033[32mPASS\033[0m  $l\n"; }
    else     { $FAIL++; echo "  \033[31mFAIL\033[0m  $l" . ($extra !== '' ? ' — ' . mb_substr($extra, 0, 500) : '') . "\n"; }
}
function section(string $s): void { echo "-- $s --\n"; }
function at(string $hhmm): int { return (int) strtotime(PC_DATE . ' ' . $hhmm . ':00'); }

if (!PickupCalls::ready()) {
    check('migration applied (database/upgrade-2026-11-30-journey1-pickup-calls.sql)', false);
    echo "\n  $PASS passed, $FAIL failed\n";
    exit(1);
}
if (!AlertBus::ready()) {
    check('alert bus tables exist (upgrade-2026-11-26-fx1-alertbus.sql)', false);
    echo "\n  $PASS passed, $FAIL failed\n";
    exit(1);
}

/* ---------------- settings this test changes: snapshot, put back exactly ---------------- */
$KEYS = ['pickup_call_on', 'pickup_call_minutes', 'pickup_call_office_fallback_on', 'pickup_call_pax_push_on',
         'pickup_call_include_pending', 'alert_bus_on', 'alert_matrix', 'eta_learned_on', 'counter_desk_isolation'];
$saved = [];
foreach ($KEYS as $k) { $saved[$k] = Database::fetch('SELECT skey, svalue, stype, sgroup, label, is_public FROM settings WHERE skey = :k', ['k' => $k]); }
$restoreSettings = static function () use ($KEYS, $saved): void {
    foreach ($KEYS as $k) {
        Database::run('DELETE FROM settings WHERE skey = :k', ['k' => $k]);
        if ($saved[$k] !== null) { Database::insert('settings', $saved[$k]); }
    }
    Settings::flush();
};
foreach ($KEYS as $k) { Database::run('DELETE FROM settings WHERE skey = :k', ['k' => $k]); }   // the code defaults
Settings::flush();

$cleanup = static function (): void {
    $sids = array_map(static fn(array $r): int => (int) $r['id'],
        Database::fetchAll('SELECT s.id FROM schedules s JOIN routes r ON r.id = s.route_id WHERE r.route_code = :c', ['c' => PC_ROUTE]));
    foreach ($sids as $sid) {
        foreach (Database::fetchAll('SELECT id FROM pickup_call_tasks WHERE schedule_id = :s', ['s' => $sid]) as $t) {
            foreach (Database::fetchAll('SELECT id FROM alert_events WHERE src_key LIKE :k', ['k' => 'pcall:' . (int) $t['id'] . ':%']) as $a) {
                Database::delete('alert_deliveries', 'alert_id = :a', ['a' => (int) $a['id']]);
                Database::delete('alert_events', 'id = :a', ['a' => (int) $a['id']]);
            }
            Database::delete('pickup_call_marks', 'task_id = :t', ['t' => (int) $t['id']]);
            Database::delete('pickup_call_tasks', 'id = :t', ['t' => (int) $t['id']]);
        }
    }
    foreach (Database::fetchAll("SELECT id FROM bookings WHERE pnr LIKE '" . PC_TAG . "%'") as $b) {
        $bid = (int) $b['id'];
        Database::delete('pickup_call_marks', 'booking_id = :b', ['b' => $bid]);
        Database::run("DELETE FROM audit_logs WHERE action = 'pickup.call_mark' AND entity_id = :b", ['b' => (string) $bid]);
        Database::delete('booking_passengers', 'booking_id = :b', ['b' => $bid]);
        Database::delete('booking_legs', 'booking_id = :b', ['b' => $bid]);
        Database::delete('payments', 'booking_id = :b', ['b' => $bid]);
        Database::delete('bookings', 'id = :b', ['b' => $bid]);
    }
    foreach ($sids as $sid) { Database::delete('schedules', 'id = :s', ['s' => $sid]); }
    foreach (Database::fetchAll('SELECT id FROM routes WHERE route_code = :c', ['c' => PC_ROUTE]) as $r) {
        Database::delete('route_stops', 'route_id = :r', ['r' => (int) $r['id']]);
        Database::delete('routes', 'id = :r', ['r' => (int) $r['id']]);
    }
    Database::delete('counter_locations', 'code = :c', ['c' => PC_DESK]);
    foreach (PC_USERS as $u) {
        foreach (Database::fetchAll('SELECT id FROM admins WHERE username = :u', ['u' => $u]) as $a) {
            Database::delete('admin_profiles', 'admin_id = :a', ['a' => (int) $a['id']]);
            Database::run("DELETE FROM rate_limits WHERE bucket IN ('pickup_call', 'pickup_call_get') AND identifier = :i", ['i' => 'admin:' . (int) $a['id']]);
            Database::delete('admins', 'id = :a', ['a' => (int) $a['id']]);
        }
    }
};

$cleanup();
$pushes = [];
PickupCalls::$pusher = static function (int $bid, array $payload, int $ttl) use (&$pushes): array {
    $pushes[] = ['bid' => $bid, 'payload' => $payload, 'ttl' => $ttl];
    return ['sent' => 1, 'failed' => 0, 'skipped' => 0];
};
$FIX = null;   // [fix, age] the coach's phone "sends"; null = no live position
PickupCalls::$fixFn = static function (int $sid, int $rid, int $now) use (&$FIX): array {
    return $FIX ?? [null, null];
};

try {
    /* ================================================================= */
    section('0. a test route, departure, desk and staff');
    $rid = Database::insert('routes', ['route_code' => PC_ROUTE, 'from_city' => 'Pcta', 'to_city' => 'Pctz',
        'dep_time' => '10:00:00', 'arr_time' => '20:00:00', 'is_active' => 0]);
    $stops = [['Pcta — Bus Park', '10:00:00', 21.0], ['Pctb — Chowk', '11:00:00', 21.4], ['Pctc — Gate', '12:00:00', 21.8]];
    foreach ($stops as $i => [$n, $t, $lat]) {
        Database::insert('route_stops', ['route_id' => $rid, 'stop_type' => 'boarding', 'stop_name' => $n, 'stop_time' => $t,
            'latitude' => $lat, 'longitude' => 72.0, 'sort_order' => $i + 1]);
    }
    Database::insert('route_stops', ['route_id' => $rid, 'stop_type' => 'drop', 'stop_name' => 'Pctz', 'latitude' => 22.6, 'longitude' => 72.0, 'sort_order' => 1]);
    $sid = Database::insert('schedules', ['route_id' => $rid, 'travel_date' => PC_DATE, 'status' => 'scheduled', 'delay_minutes' => 0]);
    $mk = static fn(string $u, string $role, string $name): int => Database::insert('admins', ['username' => $u,
        'password_hash' => password_hash(bin2hex(random_bytes(8)), PASSWORD_DEFAULT), 'full_name' => $name, 'role' => $role, 'is_active' => 1]);
    $A = $mk('pct_agent_a', 'agent', 'Agent Aama');
    $B = $mk('pct_agent_b', 'agent', 'Agent Buba');
    $C = $mk('pct_counter', 'counter', 'Counter Chhori');
    $M = $mk('pct_manager', 'manager', 'Manager Mama');
    Database::insert('admin_profiles', ['admin_id' => $C, 'counter_code' => PC_DESK]);
    Database::insert('counter_locations', ['code' => PC_DESK, 'name' => 'PCT test desk', 'default_from' => 'Pctc', 'is_active' => 1]);
    $adm = static fn(int $id): array => Database::fetch('SELECT id, role, username, full_name FROM admins WHERE id = :i', ['i' => $id]);
    $aA = $adm($A); $aB = $adm($B); $aC = $adm($C); $aM = $adm($M);

    $n = 0;
    $book = static function (string $stop, ?int $seller, string $phone = '98000000', string $status = 'confirmed', ?string $expires = null,
                             bool $boarded = false, string $cc = '977') use ($sid, &$n): int {
        $n++;
        $bid = Database::insert('bookings', ['pnr' => PC_TAG . $n . strtoupper(bin2hex(random_bytes(2))),
            'contact_phone' => strlen($phone) === 10 ? $phone : $phone . sprintf('%02d', $n), 'contact_country_code' => $cc,
            'total_amount' => 2000, 'status' => $status, 'source' => 'admin', 'sold_by_admin_id' => $seller, 'expires_at' => $expires]);
        $leg = Database::insert('booking_legs', ['booking_id' => $bid, 'schedule_id' => $sid, 'travel_date' => PC_DATE, 'seat_count' => 1,
            'boarding_stop' => $stop, 'fare_per_seat' => 2000]);
        Database::insert('booking_passengers', ['booking_id' => $bid, 'leg_id' => $leg, 'passenger_ref' => 'PC' . bin2hex(random_bytes(6)),
            'seat_no' => 'A' . $n, 'full_name' => 'Yatri Number' . $n, 'id_type' => 'Citizenship', 'id_number' => 'X',
            'boarded_at' => $boarded ? PC_DATE . ' 09:00:00' : null]);
        return $bid;
    };
    $PB = 'Pctb — Chowk @ 11:00';
    $PC = 'Pctc — Gate @ 12:00';
    $b1 = $book($PB, $A);                                  // agent A's passenger
    $b2 = $book($PB, $B);                                  // agent B's passenger
    $b3 = $book($PB, null);                                // online, nobody covers Pctb -> office
    $b4 = $book($PC, null);                                // the Pctc desk's town
    $b5 = $book($PC, null, '0000000000');                  // walk-in stand-in number: nobody to call
    $b6 = $book($PC, null, '98000000', 'pending', PC_DATE . ' 09:00:00');   // a hold that ran out
    $b7 = $book($PC, null, '98000000', 'pending');         // a pending booking still valid
    $b8 = $book($PB, $A, '98000000', 'confirmed', null, true);   // already on the bus
    check('test data made', $rid > 0 && $sid > 0 && $b8 > 0);

    $tasks = static fn(): array => Database::fetchAll('SELECT * FROM pickup_call_tasks WHERE schedule_id = :s ORDER BY id', ['s' => $sid]);
    $byOwner = static function () use ($tasks): array { $o = []; foreach ($tasks() as $t) { $o[$t['owner_key']] = $t; } return $o; };
    $alerts = static function () use ($tasks): array {
        $o = [];
        foreach ($tasks() as $t) {
            foreach (Database::fetchAll('SELECT * FROM alert_events WHERE src_key LIKE :k ORDER BY id', ['k' => 'pcall:' . (int) $t['id'] . ':%']) as $a) { $o[] = $a; }
        }
        return $o;
    };

    /* ================================================================= */
    section('1. timing on the timetable');
    $r = PickupCalls::run(at('10:20'));
    check('40 minutes before Pctb (11:00): no list yet', $tasks() === [], json_encode($r));
    $r = PickupCalls::run(at('10:35'));
    $o = $byOwner();
    check('25 minutes before: lists for Pctb only', count($o) === 3 && count(array_filter($o, static fn($t) => $t['stop_key'] === 'pctb')) === 3, json_encode($r) . json_encode(array_keys($o)));
    $tA = $o['a:' . $A] ?? null; $tB = $o['a:' . $B] ?? null; $tO = $o['office'] ?? null;
    check('…labelled timetable, ~25 min, due 11:00', $tA !== null && $tA['basis'] === 'timetable' && (int) $tA['eta_min'] === 25
        && strtotime((string) $tA['due_at']) === at('11:00'), json_encode($tA));
    check('…the stop name is the sold label without the clock', $tA !== null && $tA['stop_name'] === 'Pctb — Chowk', (string) ($tA['stop_name'] ?? ''));

    /* ================================================================= */
    section('2. who gets which passenger');
    check('agent A: only own booking (the boarded one is left out)', $tA !== null && PickupCalls::ids($tA) === [$b1] && (int) $tA['assignee_admin_id'] === $A && $tA['desk_code'] === null);
    check('agent B: only own booking', $tB !== null && PickupCalls::ids($tB) === [$b2] && (int) $tB['assignee_admin_id'] === $B);
    check('office: the booking nobody covers', $tO !== null && PickupCalls::ids($tO) === [$b3] && $tO['assignee_admin_id'] === null && $tO['desk_code'] === null);
    $al = $alerts();
    check('one ring per list, link to the list; owned lists = pickup_call, the office list = pickup_call_office', count($al) === 3
        && count(array_filter($al, static fn($a) => str_starts_with((string) $a['link'], '/admin/pickup-calls.php?t='))) === 3
        && count(array_filter($al, static fn($a) => $a['event'] === 'pickup_call')) === 2
        && count(array_filter($al, static fn($a) => $a['event'] === 'pickup_call_office' && $a['actor_admin_id'] === null && $a['desk_code'] === null)) === 1, (string) count($al));
    $alO = null; foreach ($al as $a) { if ($a['event'] === 'pickup_call_office') { $alO = $a; } }
    check('…the office list rings the manager, not an agent or the counter', $alO !== null && AlertBus::visibleTo($aM, $alO)
        && !AlertBus::visibleTo($aA, $alO) && !AlertBus::visibleTo($aC, $alO));
    $alA = null; foreach ($al as $a) { if ((int) $a['actor_admin_id'] === $A) { $alA = $a; } }
    check('…the agent\'s ring names the agent (actor) and rings', $alA !== null && (int) $alA['ring'] === 1 && $alA['ring_until'] !== null);
    check('…title: stop · count · ~minutes · (timetable label)', $alA !== null && str_contains((string) $alA['title'], 'Pctb — Chowk · 1 यात्रु · ~25 मिनेट (तालिका अनुसार'), (string) ($alA['title'] ?? ''));
    check('…who hears agent A\'s ring: A yes, B no, the counter no, the manager no (review: no office noise)',
        $alA !== null && AlertBus::visibleTo($aA, $alA) && !AlertBus::visibleTo($aB, $alA) && !AlertBus::visibleTo($aC, $alA) && !AlertBus::visibleTo($aM, $alA));
    check('passenger push on the timetable basis: 3, once each', count($pushes) === 3
        && array_column($pushes, 'bid') === [$b1, $b2, $b3] && str_contains((string) $pushes[0]['payload']['title'], 'by timetable')
        && (int) Database::scalar('SELECT COUNT(*) FROM pickup_call_marks WHERE task_id IN (' . implode(',', array_map('intval', array_column($tasks(), 'id'))) . ') AND pax_notified_at IS NOT NULL', [], 0) === 3);

    /* ================================================================= */
    section('3. dedupe and a late sale');
    $r = PickupCalls::run(at('10:38'));
    check('a second run: no new list, no new ring, no new push', count($tasks()) === 3 && count($alerts()) === 3 && count($pushes) === 3 && $r['created'] === 0, json_encode($r));
    check('…the minutes moved on (22)', (int) ($byOwner()['a:' . $A]['eta_min'] ?? 0) === 22);
    $b9 = $book($PB, $B);
    $r = PickupCalls::run(at('10:40'));
    $tB = $byOwner()['a:' . $B];
    check('a late sale joins its seller\'s list (no second list)', count($tasks()) === 3 && PickupCalls::ids($tB) === [$b2, $b9] && $r['extended'] === 1, json_encode($r));
    check('…and rings again for it (src pcall:<id>:2)', (int) Database::scalar('SELECT COUNT(*) FROM alert_events WHERE src_key = :k', ['k' => 'pcall:' . (int) $tB['id'] . ':2'], 0) === 1);
    check('…its passenger is pushed once', count($pushes) === 4 && $pushes[3]['bid'] === $b9);

    /* ================================================================= */
    section('4. scope');
    $tA = $byOwner()['a:' . $A]; $tO = $byOwner()['office'];
    check('agent B cannot see agent A\'s list', !PickupCalls::mayView($aB, $tA) && PickupCalls::pax($tA, $aB) === []);
    check('agent B cannot mark agent A\'s passenger (A\'s list)', PickupCalls::mark($aB, (int) $tA['id'], $b1, 'coming', '', at('10:41'))['why'] === 'scope');
    check('agent B cannot mark A\'s passenger through B\'s own list', PickupCalls::mark($aB, (int) $tB['id'], $b1, 'coming', '', at('10:41'))['why'] === 'not_in_task');
    Database::update('pickup_call_tasks', ['booking_ids' => json_encode([$b1, $b2])], 'id = :i', ['i' => (int) $tA['id']]);   // a list that somehow holds B's booking
    check('even inside own list, an agent never marks another seller\'s booking', PickupCalls::mark($aA, (int) $tA['id'], $b2, 'coming', '', at('10:41'))['why'] === 'scope');
    check('…nor sees it (pax shows own sales only)', array_column(PickupCalls::pax(PickupCalls::task((int) $tA['id']), $aA), 'bookingId') === [$b1]);
    Database::update('pickup_call_tasks', ['booking_ids' => json_encode([$b1])], 'id = :i', ['i' => (int) $tA['id']]);
    check('the counter cannot see or mark the office list', !PickupCalls::mayView($aC, $tO) && PickupCalls::mark($aC, (int) $tO['id'], $b3, 'coming', '', at('10:41'))['why'] === 'scope');
    check('an unknown answer is refused', PickupCalls::mark($aA, (int) $tA['id'], $b1, 'maybe', '', at('10:41'))['why'] === 'status');
    $px = PickupCalls::pax($tA, $aA, at('10:41'));
    check('the agent\'s list: name, seat, +977 number, WhatsApp with the Nepali text', count($px) === 1 && $px[0]['phone'] === '+9779800000001'
        && $px[0]['seats'] === ['A1'] && str_starts_with($px[0]['wa'], 'https://wa.me/9779800000001?text=')
        && str_contains(rawurldecode($px[0]['wa']), 'नमस्ते, S Hari Global बस करिब') && str_contains(rawurldecode($px[0]['wa']), 'कृपया तयार भएर बस्नुहोस्।')
        && str_contains(rawurldecode($px[0]['wa']), 'समय तालिका अनुसार'), json_encode($px));
    check('openCountFor: A 1, B 1, counter 0, manager 3', PickupCalls::openCountFor($aA, at('10:41')) === 1 && PickupCalls::openCountFor($aB, at('10:41')) === 1
        && PickupCalls::openCountFor($aC, at('10:41')) === 0 && PickupCalls::openCountFor($aM, at('10:41')) === 3);

    /* ================================================================= */
    section('5. close rules');
    $res = PickupCalls::mark($aA, (int) $tA['id'], $b1, 'coming', 'आउँदैछु भन्नुभयो', at('10:42'));
    $tA2 = PickupCalls::task((int) $tA['id']);
    check('agent A marks own passenger Coming -> list closed (done)', $res['ok'] && $res['closed'] === true && $tA2['closed_at'] !== null && $tA2['close_reason'] === 'done', json_encode($res));
    check('…its ring stopped (ring_until <= now)', (int) Database::scalar("SELECT COUNT(*) FROM alert_events WHERE src_key LIKE :k AND ring_until > :n",
        ['k' => 'pcall:' . (int) $tA['id'] . ':%', 'n' => date('Y-m-d H:i:s', at('10:42'))], 0) === 0);
    check('…audited without a phone number', Database::exists("SELECT 1 FROM audit_logs WHERE action = 'pickup.call_mark' AND entity_id = :b", ['b' => (string) $b1])
        && !Database::exists("SELECT 1 FROM audit_logs WHERE action = 'pickup.call_mark' AND entity_id = :b AND (new_value LIKE '%9800000%' OR old_value LIKE '%9800000%')", ['b' => (string) $b1]));
    check('tapping Call afterwards never wipes the answer', PickupCalls::mark($aA, (int) $tA['id'], $b1, 'called', '', at('10:43'))['status'] === 'coming'
        && Database::scalar('SELECT status FROM pickup_call_marks WHERE task_id = :t AND booking_id = :b', ['t' => (int) $tA['id'], 'b' => $b1]) === 'coming');
    $r1 = PickupCalls::mark($aM, (int) $tO['id'], $b3, 'called', '', at('10:43'));
    check('office: "called" alone does not close the list', $r1['ok'] && $r1['closed'] === false && PickupCalls::task((int) $tO['id'])['closed_at'] === null);
    $r2 = PickupCalls::mark($aM, (int) $tO['id'], $b3, 'no_answer', '', at('10:44'));
    check('…No answer is an answer: closed', $r2['ok'] && $r2['closed'] === true);
    check('openCountFor A is 0 now, B still 1', PickupCalls::openCountFor($aA, at('10:44')) === 0 && PickupCalls::openCountFor($aB, at('10:44')) === 1);

    /* ================================================================= */
    section('6. GPS wins over the timetable');
    $FIX = [['lat' => 21.72, 'lng' => 72.0, 'kmh' => 40.0], 9999];   // stale
    $r = PickupCalls::run(at('11:20'));
    check('a stale fix is not used: Pctc 40 min by timetable = no list yet', !isset($byOwner()['d:' . PC_DESK]), json_encode($r));
    Settings::set('pickup_call_office_fallback_on', false, 'bool', 'trip');
    Database::update('admins', ['is_active' => 0], 'id = :i', ['i' => $C]);
    PickupCalls::flush();
    $FIX = [['lat' => 21.72, 'lng' => 72.0, 'kmh' => 40.0], 30];       // fresh, between Pctb and Pctc
    $r = PickupCalls::run(at('11:20'));
    check('fallback off + nobody at the desk: Pctc bookings get no list', !isset($byOwner()['d:' . PC_DESK]) && count($tasks()) === 3
        && PickupCalls::ids($byOwner()['office']) === [$b3], json_encode($r));
    Database::run('DELETE FROM settings WHERE skey = :k', ['k' => 'pickup_call_office_fallback_on']);
    Database::update('admins', ['is_active' => 1], 'id = :i', ['i' => $C]);
    Settings::flush();
    PickupCalls::flush();
    $pushesBefore = count($pushes);
    $r = PickupCalls::run(at('11:21'));
    $tD = $byOwner()['d:' . PC_DESK] ?? null;
    check('a fresh fix ~11 km before Pctc: the desk list, labelled GPS, timetable said 39 min', $tD !== null && $tD['basis'] === 'gps'
        && (int) $tD['eta_min'] >= 3 && (int) $tD['eta_min'] <= 25 && (int) $tD['fix_age_sec'] === 30, json_encode($tD) . json_encode($r));
    check('…the desk gets the valid bookings only (no walk-in number, no expired hold)', $tD !== null && PickupCalls::ids($tD) === [$b4, $b7], json_encode($tD['booking_ids'] ?? ''));
    $alD = Database::fetch('SELECT * FROM alert_events WHERE src_key LIKE :k', ['k' => 'pcall:' . (int) ($tD['id'] ?? 0) . ':%']);
    check('…ring for the desk: desk_code, no actor, "(GPS)" in the title', $alD !== null && $alD['desk_code'] === PC_DESK && $alD['actor_admin_id'] === null && str_contains((string) $alD['title'], '(GPS)'), json_encode($alD));
    check('…heard by that desk\'s counter, not by an agent or the manager', $alD !== null && AlertBus::visibleTo($aC, $alD) && !AlertBus::visibleTo($aM, $alD) && !AlertBus::visibleTo($aA, $alD));
    check('…no passenger push on the GPS basis (left to bus-near)', count($pushes) === $pushesBefore);
    $tB2 = PickupCalls::task((int) $tB['id']);
    check('the coach is past Pctb: agent B\'s open list closed as passed', $tB2['closed_at'] !== null && $tB2['close_reason'] === 'passed', json_encode($tB2));
    check('the counter sees its desk list (1), agent A none', PickupCalls::openCountFor($aC, at('11:21')) === 1 && PickupCalls::openCountFor($aA, at('11:21')) === 0);
    $px = PickupCalls::pax($tD, $aC, at('11:21'));
    check('…pending booking is shown as pending; WhatsApp text without the timetable words (GPS)', count($px) === 2 && $px[1]['status'] === 'pending'
        && !str_contains(rawurldecode($px[0]['wa']), 'तालिका'), json_encode(array_column($px, 'status')));

    /* delay: the timetable moves with delay_minutes */
    Database::update('pickup_call_tasks', ['closed_at' => date('Y-m-d H:i:s', at('11:22')), 'close_reason' => 'test'], 'id = :i', ['i' => (int) $tD['id']]);
    $FIX = null;
    $r = PickupCalls::run(at('11:45'));   // no new booking: the closed desk list stays closed
    check('no fix: a closed list is not reopened when nothing new was sold', PickupCalls::task((int) $tD['id'])['close_reason'] === 'test', json_encode($r));

    /* ================================================================= */
    section('7. timetable passed, delay, switches');
    Database::run('DELETE FROM pickup_call_tasks WHERE id = :i', ['i' => (int) $tD['id']]);
    Database::run('DELETE FROM pickup_call_marks WHERE task_id = :i', ['i' => (int) $tD['id']]);
    Database::run('DELETE FROM alert_events WHERE src_key LIKE :k', ['k' => 'pcall:' . (int) $tD['id'] . ':%']);
    Database::update('schedules', ['delay_minutes' => 30], 'id = :i', ['i' => $sid]);
    $r = PickupCalls::run(at('11:45'));
    check('bus 30 min late: Pctc at 12:30 is 45 min away -> no list yet', !isset($byOwner()['d:' . PC_DESK]), json_encode($r));
    /* journey1 review: the coach's fresh fix is AT Pctc (parked / waiting there) - that is not "passed" */
    $FIX = [['lat' => 21.8, 'lng' => 72.0, 'kmh' => 0.0], 20];
    $r = PickupCalls::run(at('12:05'));
    $FIX = null;
    $tD = $byOwner()['d:' . PC_DESK] ?? null;
    check('…at 12:05 (25 min to 12:30), the coach parked AT the stop: list made (not closed as passed), timetable, due 12:30',
        $tD !== null && $tD['closed_at'] === null && $tD['basis'] === 'timetable' && strtotime((string) $tD['due_at']) === at('12:30'), json_encode($tD) . json_encode($r));
    $r = PickupCalls::run(at('13:40'));
    check('timetable time + an hour gone: closed as passed', PickupCalls::task((int) ($tD['id'] ?? 0))['close_reason'] === 'passed', json_encode($r));

    Settings::set('pickup_call_on', false, 'bool', 'trip');
    check('switch pickup_call_on off: run does nothing', (PickupCalls::run(at('10:35'))['skipped'] ?? '') === 'pickup_call_on = 0');
    Database::run('DELETE FROM settings WHERE skey = :k', ['k' => 'pickup_call_on']);
    Settings::flush();

    /* ================================================================= */
    section('8. no phone number anywhere it could leak');
    $leak = false;
    foreach ($alerts() as $a) {
        if (preg_match('/\d{9,}/', (string) $a['title'] . ' ' . (string) $a['body']) === 1 || str_contains((string) $a['title'] . (string) $a['body'], '98000')) { $leak = true; }
    }
    foreach ($pushes as $p) {
        if (str_contains(json_encode($p['payload'], JSON_UNESCAPED_UNICODE), '98000')) { $leak = true; }
    }
    check('alert titles / bodies and passenger pushes carry no phone number', !$leak && $alerts() !== []);
    $pp = PickupCalls::paxPayload('Pctb — Chowk', 25, 'SHG-X1');
    check('passenger push says "by timetable" and that the bus can be late', str_contains($pp['title'], 'तालिका अनुसार') && str_contains($pp['body'], 'can be late') && $pp['tag'] === 'shg-bus_near-shg-x1');

    /* ================================================================= */
    section('9. permission, event row, endpoint guards');
    check('pickups.call in the catalog', isset(Auth::permissionList()['pickups.call']));
    $roles = ['manager', 'operations', 'support', 'counter', 'agent'];
    check('pickups.call for manager, operations, support, counter, agent (not accountant / viewer)',
        array_filter($roles, static fn($r) => !in_array('pickups.call', Auth::defaultRolePermissions($r), true)) === []
        && !in_array('pickups.call', Auth::defaultRolePermissions('accountant'), true) && !in_array('pickups.call', Auth::defaultRolePermissions('viewer'), true));
    check('AlertBus events pickup_call (owned lists) + pickup_call_office: ring by default, their roles',
        isset(AlertBus::EVENTS['pickup_call'], AlertBus::EVENTS['pickup_call_office'])
        && AlertBus::EVENTS['pickup_call'][4] === true && AlertBus::EVENTS['pickup_call_office'][4] === true
        && AlertBus::matrix()['pickup_call']['roles'] === ['superadmin', 'counter', 'agent']
        && AlertBus::matrix()['pickup_call_office']['roles'] === ['superadmin', 'manager', 'operations', 'support']);
    $src = (string) file_get_contents(dirname(__DIR__) . '/includes/alertbus.php');
    check('pickup_call + pickup_call_office are LOUD (ring through quiet hours), not NEVER_OWNED', preg_match("/LOUD = \\[[^\\]]*'pickup_call'/", $src) === 1
        && preg_match("/LOUD = \\[[^\\]]*'pickup_call_office'/", $src) === 1 && preg_match("/NEVER_OWNED = \\[[^\\]]*'pickup_call/", $src) === 0);
    $api = (string) file_get_contents(dirname(__DIR__) . '/admin/api/pickup-calls.php');
    check('endpoint: pickups.call, CSRF, rate limit, scope in the class', str_contains($api, "admin_boot('pickups.call')") && str_contains($api, 'Security::verifyCsrf()')
        && str_contains($api, "Security::rateLimit('pickup_call'") && str_contains($api, 'PickupCalls::mark($admin'));
    $cron = (string) file_get_contents(dirname(__DIR__) . '/cron/pickup-calls.php');
    check('cron is CLI only', str_contains($cron, "PHP_SAPI !== 'cli'"));
    /* ================================================================= */
    section('10. the page, the endpoint and the agent home (each in its own process)');
    $tA = $byOwner()['a:' . $A];
    Database::update('pickup_call_tasks', ['closed_at' => null, 'close_reason' => null], 'id = :i', ['i' => (int) $tA['id']]);
    Database::run('DELETE FROM pickup_call_marks WHERE task_id = :t', ['t' => (int) $tA['id']]);
    $pg = page('admin/pickup-calls.php', [], [], 'agent', $A);
    check('list page (agent A): 200, own stop listed', $pg['http'] === 200 && $pg['err'] === '' && str_contains($pg['body'], 'Pctb — Chowk')
        && str_contains($pg['body'], 'pickup-calls.php?t=' . (int) $tA['id']), $pg['err'] . mb_substr(strip_tags($pg['body']), 0, 300));
    $pg = page('admin/pickup-calls.php', [], ['t' => (int) $tA['id']], 'agent', $A);
    check('task page (agent A): Call, WhatsApp, the four answers, the timetable label', $pg['http'] === 200 && $pg['err'] === ''
        && str_contains($pg['body'], 'href="tel:+9779800000001"') && str_contains($pg['body'], 'https://wa.me/9779800000001?text=')
        && str_contains($pg['body'], 'आउँदैछ') && str_contains($pg['body'], 'उठाएन') && str_contains($pg['body'], 'आउँदैन') && str_contains($pg['body'], 'गलत नम्बर')
        && str_contains($pg['body'], 'तालिका अनुसार'), $pg['err']);
    $pg = page('admin/pickup-calls.php', [], ['t' => (int) $tA['id']], 'agent', $B);
    check('task page (agent B on A\'s list): no number shown', $pg['http'] === 200 && !str_contains($pg['body'], '9800000001'), $pg['err']);
    $api = page('admin/api/pickup-calls.php', [], ['t' => (int) $tA['id']], 'agent', $B);
    check('API GET (agent B on A\'s list): 404', $api['http'] === 404, (string) $api['http']);
    $api = page('admin/api/pickup-calls.php', [], ['t' => (int) $tA['id']], 'agent', $A);
    check('API GET (agent A): task + own passenger with the number', $api['http'] === 200 && ($api['json']['data']['task']['basis'] ?? '') !== ''
        && ($api['json']['data']['pax'][0]['phone'] ?? '') === '+9779800000001'
        && ($api['json']['data']['task']['dueHm'] ?? '') === date('H:i', strtotime((string) $tA['due_at'])), mb_substr($api['body'], 0, 300));
    $home = page('admin/agent-home.php', [], [], 'agent', $A);
    check('agent home: the "Calls due" card with 1', $home['http'] === 200 && $home['err'] === '' && str_contains($home['body'], 'id="ahCalls"')
        && preg_match('~id="ahCalls".*?>1</span>~s', $home['body']) === 1, $home['err']);
    $api = page('admin/api/pickup-calls.php', ['action' => 'mark', 'task' => (int) $tA['id'], 'booking' => $b1, 'status' => 'coming'], [], 'agent', $B);
    check('API POST mark (agent B on A\'s passenger): 404, nothing saved', $api['http'] === 404
        && !Database::exists('SELECT 1 FROM pickup_call_marks WHERE task_id = :t AND status IS NOT NULL', ['t' => (int) $tA['id']]), (string) $api['http']);
    $api = page('admin/api/pickup-calls.php', ['action' => 'mark', 'task' => (int) $tA['id'], 'booking' => $b1, 'status' => 'wrong_number'], [], 'agent', $A);
    check('API POST mark (agent A): saved, the list closes', $api['http'] === 200 && ($api['json']['data']['closed'] ?? null) === true
        && Database::scalar('SELECT status FROM pickup_call_marks WHERE task_id = :t AND booking_id = :b', ['t' => (int) $tA['id'], 'b' => $b1]) === 'wrong_number', mb_substr($api['body'], 0, 300));
    $api = page('admin/api/pickup-calls.php', ['action' => 'mark', 'task' => (int) $tA['id'], 'booking' => $b1, 'status' => 'maybe'], [], 'agent', $A);
    check('API POST unknown answer: 422', $api['http'] === 422, (string) $api['http']);
    $pg = page('admin/pickup-calls.php', [], [], 'accountant', $M);
    check('a role without pickups.call is refused', $pg['http'] !== 200 || !str_contains($pg['body'], 'pc-hero'), (string) $pg['http']);
    $pg = page('admin/pickup-calls.php', [], [], 'counter', $C);
    check('counter list page renders (own desk)', $pg['http'] === 200 && $pg['err'] === '' && str_contains($pg['body'], PC_DESK), $pg['err']);
} catch (Throwable $e) {
    check('no exception', false, $e->getMessage() . ' @ ' . $e->getFile() . ':' . $e->getLine());
} finally {
    PickupCalls::$pusher = null;
    PickupCalls::$fixFn = null;
    $restoreSettings();
    $cleanup();
    PickupCalls::flush();
    $left = (int) Database::scalar("SELECT COUNT(*) FROM bookings WHERE pnr LIKE '" . PC_TAG . "%'", [], 0)
          + (int) Database::scalar('SELECT COUNT(*) FROM routes WHERE route_code = :c', ['c' => PC_ROUTE], 0)
          + (int) Database::scalar('SELECT COUNT(*) FROM counter_locations WHERE code = :c', ['c' => PC_DESK], 0)
          + (int) Database::scalar("SELECT COUNT(*) FROM admins WHERE username LIKE 'pct\\_%'", [], 0)
          + (int) Database::scalar("SELECT COUNT(*) FROM alert_events WHERE src_key LIKE 'pcall:%' AND created_at >= '2099-01-01'", [], 0);
    check('cleanup: no test rows left behind', $left === 0, (string) $left);
}

echo "\n  $PASS passed, $FAIL failed\n";
exit($FAIL > 0 ? 1 : 0);
