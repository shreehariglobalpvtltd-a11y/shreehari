<?php
/**
 * =====================================================================
 *  ops2-branch-cash-test.php - "दैनिक काउन्टर हिसाब · Daily counter account" (ops2, owner 30 Nov 2026;
 *  includes/branchcash.php, admin/day-close.php, admin/branch-cash.php, api/day-close.php). On the test
 *  database only, on its own desks (OPST / OPSU INR, OPSN NPR), staff, route and bookings - all removed
 *  afterwards, settings put back exactly:
 *
 *    1. register figures from the day book: tickets, pax, cash, online, discount, COD collected / pending
 *    2. scope: a counter reads / writes only its own desk (isolation switch OFF), today / yesterday only
 *    3. totals math: should be left = opening + drawer - expenses - handed; variance; NPR desk
 *    4. a bus cost is counted ONCE (one trip_expenses row, paid_from_desk; adopted, removed, unmarked)
 *    5. idempotent client_uuid (line + submit), stale base_version refused
 *    6. maker != checker, a counter never checks, approved is read-only (closeDay too), return + resubmit
 *    7. CSV formula guard, board (No entry / draft / submitted), categories, the office bell
 *    8. pages and the API in their own processes (CSRF, scope, role)
 *
 *    php -c .claude/php-dev.ini tests/ops2-branch-cash-test.php
 * =====================================================================
 */
declare(strict_types=1);
if (PHP_SAPI !== 'cli') { http_response_code(403); exit('CLI only.'); }

/* ---- runner: one page in its own process (the tests/journey1-pickup-test.php harness) ---- */
if (($argv[1] ?? '') === '--run') {
    // php this.php --run <page> <post> <get> <role> <id> <csrf 1|0>  (JSON as base64: Windows escapeshellarg drops ")
    $arg  = static fn(int $i): array => json_decode((string) base64_decode((string) ($argv[$i] ?? ''), true), true) ?: [];
    $page = (string) $argv[2];
    $post = $arg(3);
    $get  = $arg(4);
    $role = (string) ($argv[5] ?? 'superadmin');
    $id   = (int) ($argv[6] ?? 1);
    $csrf = (string) ($argv[7] ?? '1') === '1';
    $root = dirname(__DIR__);
    require_once $root . '/includes/bootstrap.php';
    if (DB_NAME !== 'shari_test') { fwrite(STDERR, "refusing: not shari_test\n"); exit(2); }
    /* acct1: the day-account WhatsApp hooks (includes/dayaccount.php) send nothing from a test page */
    if (is_file(INCLUDE_PATH . '/dayaccount.php')) { require_once INCLUDE_PATH . '/dayaccount.php'; DayAccount::$transport = static fn(): bool => true; }
    $u = Database::fetch('SELECT username, full_name FROM admins WHERE id = :i', ['i' => $id]) ?? [];
    $_SESSION = [];
    $_SESSION[ADMIN_SESSION_KEY] = ['id' => $id, 'username' => (string) ($u['username'] ?? 'ops2'), 'full_name' => (string) ($u['full_name'] ?? 'Ops2'),
        'role' => $role, 'permissions' => [], 'last_seen' => time(), 'qk_ok' => true];
    $tok = Security::csrfToken();
    $_SERVER['REQUEST_METHOD'] = $post !== [] ? 'POST' : 'GET';
    $_SERVER['SCRIPT_NAME']    = '/' . $page;
    $_SERVER['REQUEST_URI']    = '/' . $page . ($get !== [] ? '?' . http_build_query($get) : '');
    $_SERVER['HTTP_HOST']      = 'localhost';
    $_GET  = $get;
    $_POST = $post !== [] ? $post + ($csrf ? [CSRF_TOKEN_NAME => $tok] : []) : [];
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
function page(string $page, array $post = [], array $get = [], string $role = 'superadmin', int $id = 1, bool $csrf = true): array {
    $ini = php_ini_loaded_file() ?: '';
    $cmd = escapeshellarg(PHP_BINARY) . ($ini !== '' ? ' -c ' . escapeshellarg($ini) : '') . ' ' . escapeshellarg(__FILE__)
         . ' --run ' . escapeshellarg($page) . ' ' . base64_encode((string) json_encode($post)) . ' ' . base64_encode((string) json_encode($get))
         . ' ' . escapeshellarg($role) . ' ' . $id . ' ' . ($csrf ? '1' : '0');
    $out  = (string) shell_exec($cmd . ' 2>&1');
    $meta = ['http' => 0, 'err' => null];
    $p = strrpos($out, '@@META@@');
    if ($p !== false) {
        $meta = json_decode(substr($out, $p + 8), true) ?: $meta;
        $out  = substr($out, 0, $p);
    }
    $unc = preg_match('/UNCAUGHT [^\n]+/', $out, $u) ? $u[0] : '';
    $warn = preg_match('/(Warning|Notice|Deprecated|Fatal error): [^\n]+/', $out, $w) ? $w[0] : '';
    return ['http' => (int) ($meta['http'] ?? 0), 'body' => $out, 'err' => $unc . (string) ($meta['err'] ?? '') . $warn, 'json' => json_decode(trim($out), true)];
}

require_once dirname(__DIR__) . '/includes/bootstrap.php';
require_once INCLUDE_PATH . '/branchcash.php';
require_once INCLUDE_PATH . '/alertbus.php';

if (DB_NAME !== 'shari_test') { exit("Refusing to run: DB_NAME is not shari_test.\n"); }
/* acct1: the day-account WhatsApp hooks (includes/dayaccount.php) send nothing from this test */
if (is_file(INCLUDE_PATH . '/dayaccount.php')) { require_once INCLUDE_PATH . '/dayaccount.php'; DayAccount::$transport = static fn(): bool => true; }

const BC_TAG   = 'SHG-OPS2-';
const BC_ROUTE = 'OPS2-BC';
const BC_DESKS = ['OPST', 'OPSU', 'OPSN'];
const BC_USERS = ['ops2bc_a', 'ops2bc_b', 'ops2bc_c', 'ops2bc_m1', 'ops2bc_m2', 'ops2bc_acc', 'ops2bc_ops', 'ops2bc_agent'];

$PASS = 0; $FAIL = 0;
function check(string $l, bool $ok, string $extra = ''): void {
    global $PASS, $FAIL;
    if ($ok) { $PASS++; echo "  \033[32mPASS\033[0m  $l\n"; }
    else     { $FAIL++; echo "  \033[31mFAIL\033[0m  $l" . ($extra !== '' ? ' — ' . mb_substr($extra, 0, 600) : '') . "\n"; }
}
function section(string $s): void { echo "-- $s --\n"; }
/** The BranchCashError of a call: [http, why, message], or [0, '', ''] when it did not throw one. */
function refusal(callable $fn): array {
    try { $fn(); } catch (BranchCashError $e) { return [$e->http, $e->why, $e->getMessage()]; }
    catch (Throwable $e) { return [-1, get_class($e), $e->getMessage()]; }
    return [0, '', ''];
}
function near(float $a, float $b): bool { return abs($a - $b) < 0.01; }

if (!BranchCash::ready()) {
    check('migration applied (database/upgrade-2026-11-30-ops2-branch-cash.sql)', false);
    echo "\n  $PASS passed, $FAIL failed\n";
    exit(1);
}

/* ---------------- settings this test changes: snapshot, put back exactly ---------------- */
$KEYS = ['branch_cash_on', 'branch_cash_check_roles', 'branch_cash_alert_on', 'alert_bus_on', 'counter_desk_isolation',
         'trip_expenses_on', 'counter_shift_tolerance', 'npr_per_inr'];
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
Settings::set('counter_desk_isolation', false, 'bool', 'agent');   // scope must hold with isolation OFF
Settings::set('npr_per_inr', '1.6', 'string', 'general');
Settings::flush();

$TODAY = todayISO();
$t0    = date('Y-m-d H:i:s', time() - 5);
$cleanup = static function () use ($TODAY): void {
    $ids = [];
    foreach (BC_USERS as $u) {
        foreach (Database::fetchAll('SELECT id FROM admins WHERE username = :u', ['u' => $u]) as $a) { $ids[] = (int) $a['id']; }
    }
    $lineIds = array_map('intval', array_column(Database::fetchAll("SELECT id FROM counter_day_lines WHERE desk_key IN ('OPST','OPSU','OPSN')"), 'id'));
    if ($lineIds !== []) {
        Database::run("DELETE FROM audit_logs WHERE entity_type = 'counter_day_lines' AND entity_id IN ('" . implode("','", $lineIds) . "')");
    }
    Database::run("DELETE FROM counter_day_lines WHERE desk_key IN ('OPST','OPSU','OPSN')");
    Database::run("DELETE FROM audit_logs WHERE action LIKE 'dayclose.%' AND (entity_id LIKE '%|OPST' OR entity_id LIKE '%|OPSU' OR entity_id LIKE '%|OPSN')");
    Database::run("DELETE FROM counter_day_close WHERE desk_key IN ('OPST','OPSU','OPSN')");
    Database::run("DELETE FROM alert_events WHERE src_key LIKE 'dayclose:%|OPS%'");
    foreach (Database::fetchAll('SELECT id FROM routes WHERE route_code = :c', ['c' => BC_ROUTE]) as $r) {
        foreach (Database::fetchAll('SELECT id FROM trip_expenses WHERE route_id = :r', ['r' => (int) $r['id']]) as $te) {
            Database::run("DELETE FROM audit_logs WHERE action LIKE 'trip_expense.%' AND entity_id = :i", ['i' => (string) $te['id']]);
        }
        Database::delete('trip_expenses', 'route_id = :r', ['r' => (int) $r['id']]);
        Database::delete('schedules', 'route_id = :r', ['r' => (int) $r['id']]);
        Database::delete('routes', 'id = :r', ['r' => (int) $r['id']]);
    }
    foreach (Database::fetchAll("SELECT id FROM bookings WHERE pnr LIKE '" . BC_TAG . "%'") as $b) {
        Database::delete('booking_passengers', 'booking_id = :b', ['b' => (int) $b['id']]);
        Database::delete('payments', 'booking_id = :b', ['b' => (int) $b['id']]);
        Database::delete('bookings', 'id = :b', ['b' => (int) $b['id']]);
    }
    Database::run("DELETE FROM counter_locations WHERE code IN ('OPST','OPSU','OPSN')");
    foreach ($ids as $id) {
        Database::run("DELETE FROM rate_limits WHERE bucket IN ('day_close', 'day_close_get') AND identifier = :i", ['i' => 'admin:' . $id]);
        Database::run("DELETE FROM audit_logs WHERE action = 'dayclose.export' AND actor_id = :a", ['a' => $id]);
        Database::delete('admin_profiles', 'admin_id = :a', ['a' => $id]);
        Database::delete('admins', 'id = :a', ['a' => $id]);
    }
    CounterDesk::flush();
    BranchCash::flush();
};

$cleanup();
try {
    /* ================================================================= */
    section('0. desks, staff, a trip and the day\'s sales');
    Database::insert('counter_locations', ['code' => 'OPST', 'name' => 'Ops2 Test A', 'currency' => 'INR', 'country' => 'IN', 'is_active' => 1, 'sort_order' => 991]);
    Database::insert('counter_locations', ['code' => 'OPSU', 'name' => 'Ops2 Test B', 'currency' => 'INR', 'country' => 'IN', 'is_active' => 1, 'sort_order' => 992]);
    Database::insert('counter_locations', ['code' => 'OPSN', 'name' => 'Ops2 Test Nepal', 'currency' => 'NPR', 'fx_rate' => 1.6, 'country' => 'NP', 'is_active' => 1, 'sort_order' => 993]);
    CounterDesk::flush();
    $mk = static fn(string $u, string $role, string $name, array $perms = []): int => Database::insert('admins', ['username' => $u,
        'password_hash' => password_hash(bin2hex(random_bytes(8)), PASSWORD_DEFAULT), 'full_name' => $name, 'role' => $role,
        'permissions' => json_encode($perms), 'is_active' => 1]);
    $A  = $mk('ops2bc_a', 'counter', 'Counter Aama');
    $B  = $mk('ops2bc_b', 'counter', 'Counter Bee');
    $C  = $mk('ops2bc_c', 'counter', 'Counter Chhori');
    $M1 = $mk('ops2bc_m1', 'manager', 'Manager Mama');
    $M2 = $mk('ops2bc_m2', 'manager', 'Manager Didi');
    $AC = $mk('ops2bc_acc', 'accountant', 'Accounts Kaka');
    $OP = $mk('ops2bc_ops', 'operations', 'Ops Dai', ['dayclose.approve']);
    $G  = $mk('ops2bc_agent', 'agent', 'Agent Gopal');
    Database::insert('admin_profiles', ['admin_id' => $A, 'counter_code' => 'OPST']);
    Database::insert('admin_profiles', ['admin_id' => $B, 'counter_code' => 'OPSU']);
    Database::insert('admin_profiles', ['admin_id' => $C, 'counter_code' => 'OPSN']);
    $adm = static fn(int $id): array => Database::fetch('SELECT id, role, username, full_name, permissions, is_active FROM admins WHERE id = :i', ['i' => $id]);
    $aA = $adm($A); $aB = $adm($B); $aC = $adm($C); $aM1 = $adm($M1); $aM2 = $adm($M2); $aAC = $adm($AC); $aOP = $adm($OP); $aG = $adm($G);

    $rid = Database::insert('routes', ['route_code' => BC_ROUTE, 'from_city' => 'Opsa', 'to_city' => 'Opsz', 'dep_time' => '07:00:00', 'arr_time' => '20:00:00', 'is_active' => 0]);
    $sid = Database::insert('schedules', ['route_id' => $rid, 'travel_date' => $TODAY, 'status' => 'scheduled']);

    $n = 0;
    $now = date('Y-m-d H:i:s');
    $sell = static function (string $desk, ?int $seller, float $total, string $method, string $payStatus, ?int $verifier, array $extra = [], array $pay = []) use (&$n, $now): int {
        $n++;
        $bid = Database::insert('bookings', ['pnr' => BC_TAG . $n . strtoupper(bin2hex(random_bytes(2))), 'contact_phone' => '90000203' . sprintf('%02d', $n),
            'total_amount' => $total, 'status' => 'confirmed', 'confirmed_at' => $now, 'source' => 'admin', 'counter_code' => $desk,
            'sold_by_admin_id' => $seller] + $extra);
        Database::insert('booking_passengers', ['booking_id' => $bid, 'passenger_ref' => 'OB' . bin2hex(random_bytes(6)), 'seat_no' => 'A' . $n, 'full_name' => 'Ops Yatri ' . $n]);
        Database::insert('payments', ['booking_id' => $bid, 'payment_ref' => 'PAY-OPS2-' . bin2hex(random_bytes(5)), 'method' => $method, 'amount' => $total,
            'status' => $payStatus, 'verified_by' => $payStatus === 'verified' ? $verifier : null, 'verified_at' => $payStatus === 'verified' ? $now : null] + $pay);
        return $bid;
    };
    $sell('OPST', $A, 2000, 'cash', 'verified', $A, ['coupon_discount' => 100]);
    $sell('OPST', $A, 1500, 'upi', 'verified', $A, ['group_discount' => 50]);
    $sell('OPST', $A, 1200, 'cod', 'verified', $A, ['is_cod' => 1]);                 // COD collected today
    $sell('OPST', $A, 900, 'cod', 'cod_pending', null, ['is_cod' => 1]);            // COD still to collect
    $sell('OPSU', $B, 800, 'cash', 'verified', $B);
    $sell('OPSN', $C, 1000, 'cash', 'verified', $C, [], ['local_currency' => 'NPR', 'local_amount' => 1600, 'fx_rate' => 1.6]);
    check('test data made', $sid > 0 && $n === 6 && CounterDesk::get('OPSN') !== null);

    /* ================================================================= */
    section('1. register figures from the day book (CounterBook)');
    $L = CounterBook::line($TODAY, 'OPST');
    check('OPST: 4 tickets, 4 passengers, cash 3200, online 1500', (int) $L['tickets'] === 4 && (int) $L['pax'] === 4 && near((float) $L['cash'], 3200) && near((float) $L['online'], 1500), json_encode($L));
    check('OPST: discount 150 (coupon + group), COD collected 1200 (inside cash), COD pending 900 (1)', near((float) $L['discount'], 150)
        && near((float) $L['cod'], 1200) && near((float) $L['pending'], 900) && (int) $L['pendingN'] === 1, json_encode($L));
    $LN = CounterBook::line($TODAY, 'OPSN');
    check('OPSN: currency NPR, the drawer = रू 1,600 taken', $LN['currency'] === 'NPR' && near(CounterShift::dayDrawer($LN), 1600), json_encode($LN));
    check('totals carry discount + cod keys', array_key_exists('discount', CounterBook::day($TODAY)['totals']) && array_key_exists('cod', CounterBook::day($TODAY)['totals']));

    /* ================================================================= */
    section('2. scope (counter_desk_isolation OFF)');
    $s = BranchCash::prefill($aA, $TODAY);
    check('counter A opens its own desk', $s['desk'] === 'OPST' && $s['dayKey'] === $TODAY . '|OPST' && $s['editable'] === true && $s['status'] === 'none', $s['desk']);
    check('…tiles from the register: cash 3200, online 1500, discount 150, COD 1200 / 900, drawer 3200', near($s['figures']['cash'], 3200)
        && near($s['figures']['online'], 1500) && near($s['figures']['discount'], 150) && near($s['figures']['cod'], 1200)
        && near($s['figures']['pending'], 900) && near($s['figures']['drawer'], 3200), json_encode($s['figures']));
    check('counter A cannot READ desk OPSU', refusal(static fn() => BranchCash::state($aA, $TODAY, 'OPSU'))[1] === 'scope');
    check('counter A cannot add a line to OPSU', refusal(static fn() => BranchCash::addLine($aA, $TODAY, 'OPSU', ['kind' => 'expense', 'category' => 'tea', 'amount' => 10]))[1] === 'scope');
    check('counter A cannot submit OPSU', refusal(static fn() => BranchCash::submit($aA, $TODAY, 'OPSU', ['counted' => 1, 'signed' => 'Counter Aama']))[1] === 'scope');
    $old = addDaysISO($TODAY, -3);
    check('counter A may READ its own older day', BranchCash::state($aA, $old)['desk'] === 'OPST' && BranchCash::state($aA, $old)['editable'] === false);
    check('…but not write it (only today / yesterday)', refusal(static fn() => BranchCash::addLine($aA, $old, null, ['kind' => 'expense', 'category' => 'tea', 'amount' => 10]))[1] === 'day');
    check('nobody writes tomorrow', refusal(static fn() => BranchCash::addLine($aM2, addDaysISO($TODAY, 1), 'OPST', ['kind' => 'expense', 'category' => 'tea', 'amount' => 10]))[1] === 'day');
    check('an agent works on its own seller line AG:<id>', BranchCash::state($aG, $TODAY)['desk'] === 'AG:' . $G);
    check('the office may open another desk', BranchCash::state($aM2, $TODAY, 'OPST')['desk'] === 'OPST');

    /* ================================================================= */
    section('3. lines, totals and a bus cost counted once');
    $u = static fn(): string => sprintf('%08x-%04x-4%03x-a%03x-%012x', random_int(0, 0xffffffff), random_int(0, 0xffff), random_int(0, 0xfff), random_int(0, 0xfff), random_int(0, 0xffffffffffff));
    $T1 = $u();
    $tea = BranchCash::addLine($aA, $TODAY, null, ['kind' => 'expense', 'category' => 'tea', 'amount' => '50', 'client_uuid' => $T1]);
    $tea2 = BranchCash::addLine($aA, $TODAY, null, ['kind' => 'expense', 'category' => 'tea', 'amount' => '50', 'client_uuid' => $T1]);
    check('a line; the same client_uuid again = the same line (no second row)', $tea['duplicate'] === false && $tea2['duplicate'] === true && $tea2['id'] === $tea['id']
        && (int) Database::scalar('SELECT COUNT(*) FROM counter_day_lines WHERE client_uuid = :u', ['u' => $T1], 0) === 1);
    $dsl = BranchCash::addLine($aA, $TODAY, null, ['kind' => 'expense', 'category' => 'diesel', 'amount' => 1000, 'schedule_id' => $sid, 'client_uuid' => $u(), 'note' => 'पम्प']);
    $te1 = Database::fetch('SELECT * FROM trip_expenses WHERE id = :i', ['i' => (int) $dsl['tripExpense']]);
    check('diesel on a trip: ONE trip_expenses row, paid_from_desk OPST, by counter A, linked (trip_made)', $te1 !== null && $te1['paid_from_desk'] === 'OPST'
        && (int) $te1['schedule_id'] === $sid && near((float) $te1['total'], 1000) && (int) $te1['created_by'] === $A && $dsl['tripMade'] === true
        && (int) Database::scalar('SELECT COUNT(*) FROM trip_expenses WHERE schedule_id = :s', ['s' => $sid], 0) === 1, json_encode($te1));
    $hand = BranchCash::addLine($aA, $TODAY, null, ['kind' => 'handover', 'method' => 'cash', 'amount' => 1500, 'to' => 'Ram Office', 'client_uuid' => $u()]);
    check('handover: cash to a named person', $hand['kind'] === 'handover' && $hand['method'] === 'cash' && $hand['to'] === 'Ram Office');
    check('cash handover needs a name', refusal(static fn() => BranchCash::addLine($aA, $TODAY, null, ['kind' => 'handover', 'method' => 'cash', 'amount' => 10]))[1] === 'to');
    check('amount 0 / garbage / unknown kind / NPR at an INR desk are refused',
        refusal(static fn() => BranchCash::addLine($aA, $TODAY, null, ['kind' => 'expense', 'category' => 'tea', 'amount' => 0]))[1] === 'amount'
        && refusal(static fn() => BranchCash::addLine($aA, $TODAY, null, ['kind' => 'expense', 'category' => 'tea', 'amount' => '1e9']))[1] === 'amount'
        && refusal(static fn() => BranchCash::addLine($aA, $TODAY, null, ['kind' => 'expense', 'category' => 'bribe', 'amount' => 5]))[1] === 'category'
        && refusal(static fn() => BranchCash::addLine($aA, $TODAY, null, ['kind' => 'expense', 'category' => 'tea', 'amount' => 5, 'currency' => 'NPR']))[1] === 'currency');
    check('a desk-only kind never goes on a bus (tea + schedule = no trip expense)',
        BranchCash::addLine($aA, $TODAY, null, ['kind' => 'expense', 'category' => 'stationery', 'amount' => 0.5, 'schedule_id' => $sid])['tripExpense'] === null);
    $statId = (int) Database::scalar("SELECT id FROM counter_day_lines WHERE desk_key = 'OPST' AND category = 'stationery'", [], 0);
    BranchCash::removeLine($aA, $statId);

    /* a bus cost entered on Trip expenses with "paid from the OPST drawer" (no line yet) */
    $te2 = TripExpense::add($aM2, $sid, 'toll', 200, 'INR', null, 'office entry');
    TripExpense::setPaidFromDesk($te2, 'OPST');
    $s = BranchCash::state($aA, $TODAY);
    check('a cost paid from the drawer but entered elsewhere is shown once (tripCosts) and counted', count($s['tripCosts']) === 1
        && $s['tripCosts'][0]['tripExpense'] === $te2 && near($s['figures']['expenses'], 1250), json_encode([$s['tripCosts'], $s['figures']['expenses']]));
    check('totals: expenses 1250, handed 1500, should be left = 3200 - 1250 - 1500 = 450', near($s['figures']['handed'], 1500) && near($s['figures']['left'], 450), json_encode($s['figures']));
    check('bus P&L counts the two bus costs once (1200)', near(TripExpense::tripPnl($sid)['expenses'], 1200), (string) TripExpense::tripPnl($sid)['expenses']);

    /* ================================================================= */
    section('4. submit: frozen, idempotent, stale refused, the office bell');
    $U1 = $u();
    $r = BranchCash::submit($aA, $TODAY, null, ['client_uuid' => $U1, 'base_version' => 0, 'counted' => '450', 'signed' => 'Counter Aama', 'note' => 'ok']);
    $row = $r['row'];
    check('submitted: status, register frozen, expected 1950 (3200 - 1250), handed 1500, left 450, variance 0', $r['duplicate'] === false
        && $row['status'] === 'submitted' && near((float) $row['cash_inr'], 3200) && near((float) $row['expected_cash'], 1950) && near((float) $row['expenses'], 1250)
        && near((float) $row['handed_over'], 1500) && near((float) $row['left_in_drawer'], 450) && near((float) $row['variance'], 0)
        && (int) $row['closed_by'] === $A && (int) $row['version'] === 1 && $row['client_uuid'] === $U1, json_encode($row));
    check('…discount 150 and COD collected 1200 frozen on the row', near((float) $row['discount_inr'], 150) && near((float) $row['cod_collected_inr'], 1200));
    $s = BranchCash::state($aA, $TODAY);
    $adopted = array_values(array_filter($s['lines'], static fn(array $l): bool => $l['tripExpense'] === $te2));
    check('the outside bus cost became ONE line (trip_made = 0) at submit; nothing left in tripCosts; expenses still 1250', count($adopted) === 1
        && $adopted[0]['tripMade'] === false && $s['tripCosts'] === [] && near($s['figures']['expenses'], 1250), json_encode($s['tripCosts']));
    check('…and the P&L still counts 1200 (no second trip row)', near(TripExpense::tripPnl($sid)['expenses'], 1200)
        && (int) Database::scalar('SELECT COUNT(*) FROM trip_expenses WHERE schedule_id = :s', ['s' => $sid], 0) === 2);
    $aud = static fn(): int => (int) Database::scalar("SELECT COUNT(*) FROM audit_logs WHERE action = 'dayclose.submit' AND entity_id = :k", ['k' => $TODAY . '|OPST'], 0);
    $audBefore = $aud();
    $r2 = BranchCash::submit($aA, $TODAY, null, ['client_uuid' => $U1, 'base_version' => 0, 'counted' => '999', 'signed' => 'Counter Aama']);
    check('the same submit sent again (lost signal) = the saved row, nothing changed', $r2['duplicate'] === true && (int) $r2['row']['version'] === 1
        && near((float) $r2['row']['counted_cash'], 450) && $aud() === $audBefore);
    check('a submit based on an old version is refused (stale)', refusal(static fn() => BranchCash::submit($aA, $TODAY, null,
        ['client_uuid' => $u(), 'base_version' => 0, 'counted' => '450', 'signed' => 'Counter Aama']))[1] === 'stale');
    /* a second phone's submit of the same desk-day still running (another connection holds the lock) */
    $other = new PDO('mysql:host=' . DB_HOST . ';dbname=' . DB_NAME . ';charset=' . DB_CHARSET, DB_USER, DB_PASS, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
    $other->query("SELECT GET_LOCK('shg_dayclose_" . md5($TODAY . '|OPST') . "', 0)")->fetchColumn();
    BranchCash::$lockWaitSec = 1;
    $busy = refusal(static fn() => BranchCash::submit($aA, $TODAY, null, ['client_uuid' => $u(), 'base_version' => 1, 'counted' => '450', 'signed' => 'Counter Aama']));
    $other->query("SELECT RELEASE_LOCK('shg_dayclose_" . md5($TODAY . '|OPST') . "')");
    $other = null;
    BranchCash::$lockWaitSec = 8;
    check('two submits of one desk-day never run together: the second waits, then answers "busy" (503, retried by the phone)', $busy[0] === 503 && $busy[1] === 'busy'
        && (int) Database::scalar('SELECT version FROM counter_day_close WHERE day_key = :k', ['k' => $TODAY . '|OPST'], 0) === 1, json_encode($busy));
    if (AlertBus::ready()) {
        $al = Database::fetch('SELECT * FROM alert_events WHERE src_key = :k', ['k' => 'dayclose:' . $TODAY . '|OPST:v1']);
        check('the office bell: one report_ready alert, link to the board, no phone number', $al !== null && $al['event'] === 'report_ready'
            && str_starts_with((string) $al['link'], '/admin/branch-cash.php?day=') && preg_match('/\d{9,}/', (string) $al['title'] . (string) $al['body']) !== 1, json_encode($al));
        check('…the office hears it, the counter does not', $al !== null && AlertBus::visibleTo($aM2, $al) && !AlertBus::visibleTo($aA, $al));
    } else {
        check('alert bus tables exist (upgrade-2026-11-26-fx1-alertbus.sql)', false);
    }

    /* removing lines: a bus cost this line wrote goes from the trip too; one entered elsewhere is only unmarked */
    BranchCash::removeLine($aA, (int) $dsl['id']);
    check('removing the diesel line removes ITS trip_expenses row (P&L 200 now)', TripExpense::row((int) $dsl['tripExpense']) === null
        && near(TripExpense::tripPnl($sid)['expenses'], 200));
    BranchCash::removeLine($aA, (int) $adopted[0]['id']);
    check('removing the adopted line keeps the toll in the P&L but unmarks the drawer (not pulled in again)', TripExpense::row($te2) !== null
        && TripExpense::row($te2)['paid_from_desk'] === null && BranchCash::orphanTripCosts('OPST', $TODAY) === []);
    check('soft delete only: the removed lines are still there with deleted_at', (int) Database::scalar(
        "SELECT COUNT(*) FROM counter_day_lines WHERE desk_key = 'OPST' AND deleted_at IS NOT NULL", [], 0) === 3);
    check('counter B cannot remove counter A\'s line (not found)', refusal(static fn() => BranchCash::removeLine($aB, (int) $tea['id']))[1] === 'not_found');
    check('lines changed after submit: the office cannot verify yet', refusal(static fn() => BranchCash::check($aM2, 'verify', $TODAY . '|OPST', 1))[1] === 'lines');

    $dsl2 = BranchCash::addLine($aA, $TODAY, null, ['kind' => 'expense', 'category' => 'diesel', 'amount' => 1000, 'schedule_id' => $sid, 'client_uuid' => $u()]);
    $r3 = BranchCash::submit($aA, $TODAY, null, ['client_uuid' => $u(), 'base_version' => 1, 'counted' => '640', 'signed' => 'Counter Aama']);
    check('resubmit: expenses 1050, left 650, counted 640 -> SHORT 10, version 2', near((float) $r3['row']['expenses'], 1050)
        && near((float) $r3['row']['left_in_drawer'], 650) && near((float) $r3['row']['variance'], -10)
        && CounterShift::verdict((float) $r3['row']['variance']) === 'short' && (int) $r3['row']['version'] === 2, json_encode($r3['row']));
    $r4 = BranchCash::submit($aA, $TODAY, null, ['client_uuid' => $u(), 'base_version' => 2, 'counted' => '660', 'opening' => '10',
        'signed' => 'Counter Aama', 'denoms' => ['500' => 1, '100' => 1, '50' => 1, '10' => 1]]);
    check('an opening float of 10: left = 10 + 2150 - 1500 = 660; the note pad (500+100+50+10) IS the count', near((float) $r4['row']['left_in_drawer'], 660)
        && near((float) $r4['row']['counted_cash'], 660) && near((float) $r4['row']['variance'], 0) && near((float) $r4['row']['opening_cash'], 10)
        && near((float) $r4['row']['expected_cash'], 2150) && (int) $r4['row']['version'] === 3, json_encode($r4['row']));
    check('a note the pad does not have is refused', refusal(static fn() => BranchCash::submit($aA, $TODAY, null,
        ['base_version' => 3, 'counted' => '1', 'signed' => 'Counter Aama', 'denoms' => ['7' => 1]]))[0] === -1);

    /* ================================================================= */
    section('5. who checks: maker != checker, never a counter');
    check('mayCheck: counter no (even with payments.verify), agent no, manager yes, accountant yes, operations no, operations + dayclose.approve yes, superadmin yes',
        !BranchCash::mayCheck($aA) && in_array('payments.verify', Auth::rolePermissions('counter'), true) && !BranchCash::mayCheck($aG)
        && BranchCash::mayCheck($aM1) && BranchCash::mayCheck($aAC) && !BranchCash::mayCheck(['id' => 9, 'role' => 'operations', 'permissions' => '[]'])
        && BranchCash::mayCheck($aOP) && BranchCash::mayCheck(['id' => 1, 'role' => 'superadmin']));
    Settings::set('branch_cash_check_roles', 'manager', 'string', 'agent');
    Settings::flush();
    check('branch_cash_check_roles = manager: the accountant no longer checks; a counter can never be added', !BranchCash::mayCheck($aAC) && BranchCash::mayCheck($aM1));
    Settings::set('branch_cash_check_roles', 'manager,counter', 'string', 'agent');
    Settings::flush();
    check('…"counter" in the setting is ignored', !BranchCash::mayCheck($aA));
    Database::run('DELETE FROM settings WHERE skey = :k', ['k' => 'branch_cash_check_roles']);
    Settings::flush();
    check('the board: office yes, counter / agent no', BranchCash::mayViewBoard($aM1) && !BranchCash::mayViewBoard($aA) && !BranchCash::mayViewBoard($aG));

    $w1 = BranchCash::submit($aM1, $TODAY, 'OPSU', ['client_uuid' => $u(), 'base_version' => 0, 'counted' => '800', 'signed' => 'Manager Mama']);
    check('the office files OPSU for an absent counter (maker = the manager)', (int) $w1['row']['closed_by'] === $M1 && $w1['row']['status'] === 'submitted');
    check('…the same manager cannot verify it (maker != checker)', refusal(static fn() => BranchCash::check($aM1, 'verify', $TODAY . '|OPSU', null))[1] === 'maker');
    check('…a counter cannot verify (role), nor an agent', refusal(static fn() => BranchCash::check($aA, 'verify', $TODAY . '|OPSU', null))[1] === 'role'
        && refusal(static fn() => BranchCash::check($aG, 'approve', $TODAY . '|OPSU', null))[1] === 'role');
    check('return needs a reason', refusal(static fn() => BranchCash::check($aM2, 'return', $TODAY . '|OPSU', null, 'x'))[1] === 'reason');
    $ret = BranchCash::returnDay($aM2, $TODAY . '|OPSU', 'नोट मिलेन · recount please', 1);
    check('another manager returns it with the reason', $ret['status'] === 'returned' && (int) $ret['returned_by'] === $M2
        && $ret['return_reason'] === 'नोट मिलेन · recount please' && (int) $ret['version'] === 2);
    check('a returned day cannot be verified (waits for the counter)', refusal(static fn() => BranchCash::check($aAC, 'verify', $TODAY . '|OPSU', null))[1] === 'state');
    $cd = CounterShift::closeDay($B, 'OPSU', $TODAY, 800, 0.0, null, '', 'Counter Bee', false);
    check('the counter re-saves on the old shift page: back to submitted, version 3, maker = the counter (closeDay hook)',
        $cd['status'] === 'submitted' && (int) $cd['version'] === 3 && (int) $cd['closed_by'] === $B, json_encode([$cd['status'], $cd['version'], $cd['closed_by']]));
    check('a check with a stale version is refused', refusal(static fn() => BranchCash::check($aM1, 'verify', $TODAY . '|OPSU', 2))[1] === 'stale');
    $v = BranchCash::check($aM1, 'verify', $TODAY . '|OPSU', 3);
    check('now manager 1 may verify (the counter is the maker)', $v['status'] === 'verified' && (int) $v['verified_by'] === $M1 && (int) $v['version'] === 4);

    /* ================================================================= */
    section('6. approved is read-only everywhere');
    $vt = BranchCash::verify($aM2, $TODAY . '|OPST', 3);
    check('OPST verified by manager 2', $vt['status'] === 'verified' && (int) $vt['version'] === 4);
    check('verified: the counter cannot add / remove a line or submit again', refusal(static fn() => BranchCash::addLine($aA, $TODAY, null, ['kind' => 'expense', 'category' => 'tea', 'amount' => 5]))[1] === 'readonly'
        && refusal(static fn() => BranchCash::removeLine($aA, (int) $tea['id']))[1] === 'readonly'
        && refusal(static fn() => BranchCash::submit($aA, $TODAY, null, ['base_version' => 4, 'counted' => '1', 'signed' => 'Counter Aama']))[1] === 'readonly');
    $err = '';
    try { CounterShift::closeDay($A, 'OPST', $TODAY, 1.0, 0.0, null, '', 'Counter Aama', false); } catch (Throwable $e) { $err = $e->getMessage(); }
    check('…nor through the old shift page (closeDay refuses a checked day)', str_contains($err, 'checked'), $err);
    $ap = BranchCash::approve($aM2, $TODAY . '|OPST', 4);
    check('approved by manager 2 (verified -> approved)', $ap['status'] === 'approved' && (int) $ap['approved_by'] === $M2 && (int) $ap['version'] === 5);
    check('approved: return / verify / approve again are refused', refusal(static fn() => BranchCash::check($aM1, 'return', $TODAY . '|OPST', null, 'late fix'))[1] === 'readonly'
        && refusal(static fn() => BranchCash::check($aM1, 'verify', $TODAY . '|OPST', null))[1] === 'readonly'
        && refusal(static fn() => BranchCash::check($aM1, 'approve', $TODAY . '|OPST', null))[1] === 'readonly');
    check('approved: the counter cannot submit / add / remove', refusal(static fn() => BranchCash::submit($aA, $TODAY, null, ['base_version' => 5, 'counted' => '1', 'signed' => 'Counter Aama']))[1] === 'readonly'
        && refusal(static fn() => BranchCash::addLine($aA, $TODAY, null, ['kind' => 'handover', 'method' => 'bank', 'amount' => 5]))[1] === 'readonly'
        && refusal(static fn() => BranchCash::removeLine($aA, (int) $dsl2['id']))[1] === 'readonly');
    $s = BranchCash::state($aA, $TODAY);
    check('the page shows the frozen row, read-only', $s['status'] === 'approved' && $s['editable'] === false && $s['frozen'] === true
        && near($s['figures']['left'], 660) && near($s['figures']['counted'], 660) && $s['trips'] === []);
    $dc = Database::fetchAll("SELECT action FROM audit_logs WHERE entity_id = :k AND action LIKE 'dayclose.%' ORDER BY id", ['k' => $TODAY . '|OPST']);
    $acts = array_column($dc, 'action');
    check('every step audited (save, submit, verify, approve)', in_array('dayclose.save', $acts, true) && in_array('dayclose.submit', $acts, true)
        && in_array('dayclose.verify', $acts, true) && in_array('dayclose.approve', $acts, true), implode(',', $acts));

    /* ================================================================= */
    section('7. the board, an NPR desk, categories, CSV');
    $bd = BranchCash::board($TODAY);
    $by = []; foreach ($bd['rows'] as $br) { $by[$br['key']] = $br; }
    check('board: OPST approved, OPSU verified, OPSN "No entry" (sold, nothing filed)', ($by['OPST']['status'] ?? '') === 'approved'
        && ($by['OPSU']['status'] ?? '') === 'verified' && ($by['OPSN']['status'] ?? '') === 'none' && ($by['OPSN']['noEntry'] ?? false) === true, json_encode(array_map(static fn($r) => [$r['status'], $r['noEntry']], $by)));
    $pg = page('admin/branch-cash.php', [], ['day' => $TODAY], 'manager', $M2);
    check('HO page (manager): 200, the OPSN row flagged हिसाब छैन, no PHP error', $pg['http'] === 200 && $pg['err'] === ''
        && preg_match('~Ops2 Test Nepal \(OPSN\)</div>.{0,600}?bc-chip flag~s', $pg['body']) === 1 && str_contains($pg['body'], 'HO DAILY COLLECTION REPORT'),
        $pg['err'] . mb_substr(strip_tags($pg['body']), 0, 300));
    $blk = static fn(string $body, string $key): string => preg_match('~data-key="' . preg_quote($key, '~') . '".*?</details>~s', $body, $mm) === 1 ? $mm[0] : '';
    check('…approved OPST shows no buttons; verified OPSU offers Approve / Return to manager 2', $blk($pg['body'], $TODAY . '|OPST') !== ''
        && !str_contains($blk($pg['body'], $TODAY . '|OPST'), 'data-act=') && str_contains($blk($pg['body'], $TODAY . '|OPSU'), 'data-act="approve"')
        && !str_contains($blk($pg['body'], $TODAY . '|OPSU'), 'data-act="verify"'));
    $api = page('api/day-close.php', ['action' => 'line_add', 'day' => $TODAY, 'kind' => 'expense', 'category' => 'tea', 'amount' => '160', 'client_uuid' => $u(), 'note' => 'चिया'], [], 'counter', $C);
    check('API line_add (NPR desk counter): 200, रू 160 = ₹100', $api['http'] === 200 && near((float) ($api['json']['data']['line']['amountInr'] ?? 0), 100)
        && near((float) ($api['json']['data']['line']['amountDesk'] ?? 0), 160) && ($api['json']['data']['line']['currency'] ?? '') === 'NPR', $api['err'] . mb_substr($api['body'], 0, 300));
    $bd = BranchCash::board($TODAY);
    $by = []; foreach ($bd['rows'] as $br) { $by[$br['key']] = $br; }
    check('board: OPSN now "in progress" (lines, no row) and still flagged', ($by['OPSN']['status'] ?? '') === 'draft' && ($by['OPSN']['noEntry'] ?? false) === true);
    $sn = BranchCash::state($aC, $TODAY);
    check('NPR desk: drawer रू 1600 - expense 160 = रू 1440 should be left', $sn['currency'] === 'NPR' && near($sn['figures']['drawer'], 1600)
        && near($sn['figures']['expenses'], 160) && near($sn['figures']['left'], 1440), json_encode($sn['figures']));
    $rn = BranchCash::submit($aC, $TODAY, null, ['client_uuid' => $u(), 'base_version' => 0, 'counted' => '1440', 'signed' => 'Counter Chhori',
        'note' => '=HYPERLINK("http://x.example","y")']);
    check('NPR desk submitted in NPR, matches', $rn['row']['currency'] === 'NPR' && near((float) $rn['row']['variance'], 0) && near((float) $rn['row']['left_in_drawer'], 1440));
    $cats = []; foreach (BranchCash::categoryTotals($TODAY) as $c) { $cats[$c['category']] = $c; }
    check('expenses by kind in INR: tea 150 (₹50 + रू160), diesel 1000; where = both desks; shares add to 100%', near((float) ($cats['tea']['inr'] ?? 0), 150)
        && near((float) ($cats['diesel']['inr'] ?? 0), 1000) && count($cats['tea']['where'] ?? []) === 2
        && abs(array_sum(array_column($cats, 'pct')) - 100) < 0.2, json_encode($cats));

    check('CSV guard: text that starts like a formula gets an apostrophe, numbers stay numbers',
        BranchCash::csvCell('=1+2') === "'=1+2" && BranchCash::csvCell('+SUM(A1)') === "'+SUM(A1)" && BranchCash::csvCell('-2+3') === "'-2+3"
        && BranchCash::csvCell('@cmd') === "'@cmd" && BranchCash::csvCell("\tX") === "'\tX" && BranchCash::csvCell('-100.50') === '-100.50'
        && BranchCash::csvCell(12.5) === 12.5 && BranchCash::csvCell('Ops2 Test A') === 'Ops2 Test A' && BranchCash::csvCell(null) === '');
    $csv = BranchCash::csvRows(BranchCash::board($TODAY));
    $flat = json_encode($csv, JSON_UNESCAPED_UNICODE);
    check('board CSV: the typed note is neutralised', str_contains($flat, "'=HYPERLINK") && !str_contains($flat, '"=HYPERLINK'), mb_substr($flat, 0, 200));
    $pg = page('admin/branch-cash.php', [], ['day' => $TODAY, 'export' => 'csv'], 'manager', $M2);
    check('CSV download (manager): header row + the guarded note', $pg['http'] === 200 && str_contains($pg['body'], 'Desk code') && str_contains($pg['body'], "'=HYPERLINK"), $pg['err']);

    /* ================================================================= */
    section('8. pages and the API (own process each)');
    $pg = page('admin/day-close.php', [], [], 'counter', $A);
    check('counter page (A): 200, own desk, register tiles, the frozen approved day', $pg['http'] === 200 && $pg['err'] === '' && str_contains($pg['body'], 'आजको हिसाब')
        && str_contains($pg['body'], 'Ops2 Test A') && str_contains($pg['body'], '₹3,200') && str_contains($pg['body'], '"status":"approved"'), $pg['err'] . mb_substr(strip_tags($pg['body']), 0, 300));
    $pg = page('admin/day-close.php', [], ['desk' => 'OPST'], 'counter', $B);
    check('counter B asking ?desk=OPST still gets its own desk', $pg['http'] === 200 && str_contains($pg['body'], 'Ops2 Test B') && !str_contains($pg['body'], 'Ops2 Test A'), $pg['err']);
    $pg = page('admin/branch-cash.php', [], [], 'counter', $A);
    check('HO page (counter): refused', $pg['http'] === 403 && !str_contains($pg['body'], 'bc-row'), (string) $pg['http']);
    $api = page('api/day-close.php', [], ['day' => $TODAY, 'desk' => 'OPSU'], 'counter', $A);
    check('API GET another desk (counter A): 403', $api['http'] === 403 && ($api['json']['why'] ?? '') === 'scope', mb_substr($api['body'], 0, 200));
    $api = page('api/day-close.php', [], ['day' => $TODAY], 'counter', $A);
    check('API GET own (counter A): 200, desk OPST', $api['http'] === 200 && ($api['json']['data']['state']['desk'] ?? '') === 'OPST', mb_substr($api['body'], 0, 200));
    $api = page('api/day-close.php', ['action' => 'line_add', 'day' => $TODAY, 'kind' => 'expense', 'category' => 'tea', 'amount' => '5'], [], 'counter', $B, false);
    check('API POST without the CSRF token: 419', $api['http'] === 419, (string) $api['http']);
    $api = page('api/day-close.php', ['action' => 'approve', 'day_key' => $TODAY . '|OPSN', 'version' => 1], [], 'counter', $A);
    check('API approve by a counter: 403', $api['http'] === 403 && ($api['json']['why'] ?? '') === 'role', mb_substr($api['body'], 0, 200));
    $api = page('api/day-close.php', ['action' => 'approve', 'day_key' => $TODAY . '|OPSN', 'version' => 1], [], 'manager', $M1);
    check('API approve by a manager (not the maker): 200, approved', $api['http'] === 200 && ($api['json']['data']['status'] ?? '') === 'approved', mb_substr($api['body'], 0, 200));
    $api = page('api/day-close.php', ['action' => 'save', 'day' => $TODAY, 'lines' => [['client_uuid' => $u(), 'kind' => 'expense', 'category' => 'toll', 'amount' => '30'],
        ['client_uuid' => $u(), 'kind' => 'expense', 'category' => 'nope', 'amount' => '30']], 'removed' => []], [], 'counter', $B);
    check('API save (offline batch) on a verified day: each line answered, both refused (read-only), 200', $api['http'] === 200
        && count($api['json']['data']['result']['added'] ?? []) === 2 && ($api['json']['data']['result']['added'][0]['why'] ?? '') === 'readonly', mb_substr($api['body'], 0, 300));
    $src = (string) file_get_contents(dirname(__DIR__) . '/api/day-close.php');
    check('endpoint: CSRF, rate limit, 64 KB cap, rules in BranchCash', str_contains($src, 'Security::verifyCsrf()') && str_contains($src, "Security::rateLimit('day_close'")
        && str_contains($src, 'maxInputBytes = 64 * 1024') && str_contains($src, 'BranchCash::check($admin'));

    /* ================================================================= */
    section('9. switch');
    Settings::set('branch_cash_on', false, 'bool', 'agent');
    Settings::flush();
    check('branch_cash_on = 0: no writes (off)', refusal(static fn() => BranchCash::addLine($aB, $TODAY, null, ['kind' => 'expense', 'category' => 'tea', 'amount' => 5]))[1] === 'off');
    Database::run('DELETE FROM settings WHERE skey = :k', ['k' => 'branch_cash_on']);
    Settings::flush();
    check('the switch defaults ON', BranchCash::on());
    $txt = BranchCash::state($aA, $TODAY)['share'];
    check('WhatsApp text: Nepali first, money only, no passenger or phone', str_contains($txt, 'दैनिक काउन्टर हिसाब') && str_contains($txt, 'गनेको')
        && !str_contains($txt, 'Ops Yatri') && preg_match('/\d{10}/', $txt) !== 1, $txt);
} catch (Throwable $e) {
    check('no exception', false, get_class($e) . ': ' . $e->getMessage() . ' @ ' . $e->getFile() . ':' . $e->getLine());
} finally {
    $restoreSettings();
    $cleanup();
    $left = (int) Database::scalar("SELECT COUNT(*) FROM bookings WHERE pnr LIKE '" . BC_TAG . "%'", [], 0)
          + (int) Database::scalar('SELECT COUNT(*) FROM routes WHERE route_code = :c', ['c' => BC_ROUTE], 0)
          + (int) Database::scalar("SELECT COUNT(*) FROM counter_locations WHERE code IN ('OPST','OPSU','OPSN')", [], 0)
          + (int) Database::scalar("SELECT COUNT(*) FROM admins WHERE username LIKE 'ops2bc\\_%'", [], 0)
          + (int) Database::scalar("SELECT COUNT(*) FROM counter_day_close WHERE desk_key IN ('OPST','OPSU','OPSN')", [], 0)
          + (int) Database::scalar("SELECT COUNT(*) FROM counter_day_lines WHERE desk_key IN ('OPST','OPSU','OPSN')", [], 0)
          + (int) Database::scalar("SELECT COUNT(*) FROM alert_events WHERE src_key LIKE 'dayclose:%|OPS%'", [], 0);
    check('cleanup: no test rows left behind', $left === 0, (string) $left);
}

echo "\n  $PASS passed, $FAIL failed\n";
exit($FAIL > 0 ? 1 : 0);
