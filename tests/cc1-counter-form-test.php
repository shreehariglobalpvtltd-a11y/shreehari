<?php
/**
 * =====================================================================
 *  cc1-counter-form-test.php — the owner's two paper forms (cc1, owner 1 Dec 2026):
 *  includes/counterform.php, includes/counterformview.php, counter-form.php,
 *  admin/counter-form.php, admin/counter-ho-report.php, api/counter-form.php.
 *
 *  On the LOCAL shari_test database with throwaway counters (CCT1, CCT2), staff
 *  (cc1cf_*), a throwaway bus (public code CCT-09), route, run, bookings and day-account
 *  lines - all deleted before and after. Settings touched are put back.
 *
 *     php -c .claude/php-dev.ini tests/cc1-counter-form-test.php
 * =====================================================================
 */
declare(strict_types=1);
if (PHP_SAPI !== 'cli') { http_response_code(403); exit('CLI only.'); }

/* ---- runner: one page in its own process (the tests/ops2-branch-cash-test.php harness) ---- */
if (($argv[1] ?? '') === '--run') {
    $arg  = static fn(int $i): array => json_decode((string) base64_decode((string) ($argv[$i] ?? ''), true), true) ?: [];
    $page = (string) $argv[2];
    $get  = $arg(3);
    $id   = (int) ($argv[4] ?? 0);
    $root = dirname(__DIR__);
    require_once $root . '/includes/bootstrap.php';
    if (DB_NAME !== 'shari_test') { fwrite(STDERR, "refusing: not shari_test\n"); exit(2); }
    /* acct1: the day-account WhatsApp hooks (includes/dayaccount.php) send nothing from a test page */
    if (is_file(INCLUDE_PATH . '/dayaccount.php')) { require_once INCLUDE_PATH . '/dayaccount.php'; DayAccount::$transport = static fn(): bool => true; }
    $_SESSION = [];
    if ($id > 0) {
        $u = Database::fetch('SELECT username, full_name, role FROM admins WHERE id = :i', ['i' => $id]) ?? [];
        $_SESSION[ADMIN_SESSION_KEY] = ['id' => $id, 'username' => (string) ($u['username'] ?? 'cc1'), 'full_name' => (string) ($u['full_name'] ?? 'Cc1'),
            'role' => (string) ($u['role'] ?? 'counter'), 'permissions' => [], 'last_seen' => time(), 'qk_ok' => true];
    }
    $_SERVER['REQUEST_METHOD'] = 'GET';
    $_SERVER['SCRIPT_NAME']    = '/' . $page;
    $_SERVER['REQUEST_URI']    = '/' . $page . ($get !== [] ? '?' . http_build_query($get) : '');
    $_SERVER['HTTP_HOST']      = 'localhost';
    $_GET = $get;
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
function page(string $page, array $get = [], int $id = 0): array {
    $ini = php_ini_loaded_file() ?: '';
    $cmd = escapeshellarg(PHP_BINARY) . ($ini !== '' ? ' -c ' . escapeshellarg($ini) : '') . ' ' . escapeshellarg(__FILE__)
         . ' --run ' . escapeshellarg($page) . ' ' . base64_encode((string) json_encode($get)) . ' ' . $id;
    $out  = (string) shell_exec($cmd . ' 2>&1');
    $meta = ['http' => 0, 'err' => null];
    $p = strrpos($out, '@@META@@');
    if ($p !== false) {
        $meta = json_decode(substr($out, $p + 8), true) ?: $meta;
        $out  = substr($out, 0, $p);
    }
    $unc  = preg_match('/UNCAUGHT [^\n]+/', $out, $u) ? $u[0] : '';
    $warn = preg_match('/(Warning|Notice|Deprecated|Fatal error): [^\n]+/', $out, $w) ? $w[0] : '';
    return ['http' => (int) ($meta['http'] ?? 0), 'body' => $out, 'err' => $unc . (string) ($meta['err'] ?? '') . $warn, 'json' => json_decode(trim($out), true)];
}

require_once dirname(__DIR__) . '/includes/bootstrap.php';
require_once INCLUDE_PATH . '/counterformview.php';
if (DB_NAME !== 'shari_test') { exit("Refusing to run: DB_NAME is not shari_test.\n"); }
/* acct1: the day-account WhatsApp hooks (includes/dayaccount.php) send nothing from this test */
if (is_file(INCLUDE_PATH . '/dayaccount.php')) { require_once INCLUDE_PATH . '/dayaccount.php'; DayAccount::$transport = static fn(): bool => true; }

$PASS = 0; $FAIL = 0;
function check(string $l, bool $ok, string $extra = ''): void {
    global $PASS, $FAIL;
    if ($ok) { $PASS++; echo "  \033[32mPASS\033[0m  $l\n"; }
    else     { $FAIL++; echo "  \033[31mFAIL\033[0m  $l" . ($extra !== '' ? ' — ' . mb_substr($extra, 0, 600) : '') . "\n"; }
}
function section(string $s): void { echo "-- $s --\n"; }
/** [http, why] of a CounterFormError, [0,''] when none, [-1, class] for anything else. */
function refusal(callable $fn): array {
    try { $fn(); } catch (CounterFormError $e) { return [$e->http, $e->why]; }
    catch (Throwable $e) { return [-1, get_class($e) . ': ' . $e->getMessage()]; }
    return [0, ''];
}
function near(?float $a, float $b): bool { return $a !== null && abs($a - $b) < 0.01; }

if (!CounterForm::ready()) {
    check('migration applied (database/upgrade-2026-12-01-cc1-counter-forms.sql)', false);
    echo "\n  $PASS passed, $FAIL failed\n";
    exit(1);
}

const CC_DESKS = ['CCT1', 'CCT2'];
const CC_USERS = ['cc1cf_a', 'cc1cf_b', 'cc1cf_m1', 'cc1cf_m2', 'cc1cf_g'];
const CC_TAG   = 'SHG-CC1-';
const CC_BUS   = 'CCT-09';
const CC_ROUTE = 'CC1-CF';
const CC_HODAY = '2025-03-03';

$KEYS = ['counter_form_on', 'counter_form_link_on', 'counter_form_link_autofill_on', 'counter_form_bot_on', 'counter_form_link_ver', 'counter_form_ho_desks',
         'branch_cash_check_roles', 'counter_desk_isolation'];
$saved = [];
foreach ($KEYS as $k) { $saved[$k] = Database::fetch('SELECT skey, svalue, stype, sgroup, label, is_public FROM settings WHERE skey = :k', ['k' => $k]); }
$restore = static function () use ($KEYS, $saved): void {
    foreach ($KEYS as $k) {
        Database::run('DELETE FROM settings WHERE skey = :k', ['k' => $k]);
        if ($saved[$k] !== null) { Database::insert('settings', $saved[$k]); }
    }
    Settings::flush();
};

$TODAY = todayISO();
$cleanup = static function (): void {
    $ids = [];
    foreach (CC_USERS as $u) {
        foreach (Database::fetchAll('SELECT id FROM admins WHERE username = :u', ['u' => $u]) as $a) { $ids[] = (int) $a['id']; }
    }
    $in = "'" . implode("','", CC_DESKS) . "'";
    $fids = array_map('intval', array_column(Database::fetchAll("SELECT id FROM counter_forms WHERE desk_key IN ($in)"), 'id'));
    if ($fids !== []) {
        Database::run("DELETE FROM audit_logs WHERE action LIKE 'counterform.%' AND entity_id IN ('" . implode("','", $fids) . "')");
    }
    Database::run("DELETE FROM audit_logs WHERE action LIKE 'counterform.%' AND (entity_id IN ($in) OR entity_id LIKE 'CCT%' OR entity_id LIKE '" . CC_HODAY . "|%')");
    Database::run("DELETE FROM counter_forms WHERE desk_key IN ($in)");
    Database::run("DELETE FROM counter_ho_reports WHERE report_date = :d", ['d' => CC_HODAY]);
    Database::run("DELETE FROM counter_day_lines WHERE desk_key IN ($in)");
    foreach (Database::fetchAll("SELECT id FROM bookings WHERE pnr LIKE '" . CC_TAG . "%'") as $b) {
        Database::delete('booking_passengers', 'booking_id = :b', ['b' => (int) $b['id']]);
        Database::delete('booking_seats', 'booking_id = :b', ['b' => (int) $b['id']]);
        Database::delete('booking_legs', 'booking_id = :b', ['b' => (int) $b['id']]);
        Database::delete('payments', 'booking_id = :b', ['b' => (int) $b['id']]);
        Database::delete('bookings', 'id = :b', ['b' => (int) $b['id']]);
    }
    foreach (Database::fetchAll('SELECT id FROM routes WHERE route_code = :c', ['c' => CC_ROUTE]) as $r) {
        foreach (Database::fetchAll('SELECT id FROM schedules WHERE route_id = :r', ['r' => (int) $r['id']]) as $s) {
            Database::delete('booking_seats', 'schedule_id = :s', ['s' => (int) $s['id']]);
        }
        Database::delete('schedules', 'route_id = :r', ['r' => (int) $r['id']]);
        Database::delete('routes', 'id = :r', ['r' => (int) $r['id']]);
    }
    Database::run('DELETE FROM buses WHERE public_code = :c', ['c' => CC_BUS]);
    Database::run("DELETE FROM counter_locations WHERE code IN ($in)");
    foreach ($ids as $id) {
        Database::run("DELETE FROM audit_logs WHERE action LIKE 'counterform.%' AND actor_id = :a", ['a' => $id]);
        Database::delete('admin_profiles', 'admin_id = :a', ['a' => $id]);
        Database::delete('admins', 'id = :a', ['a' => $id]);
    }
    CounterDesk::flush();
    CounterForm::flush();
};

$cleanup();
$GLOBALS['cc1_done'] = false;
register_shutdown_function(static function () use ($cleanup, $restore): void {   // a crash still puts everything back
    if ($GLOBALS['cc1_done'] === false) {
        $GLOBALS['cc1_done'] = true;
        try { $cleanup(); } catch (Throwable $e) { echo "cleanup failed: " . $e->getMessage() . "
"; }
        $restore();
    }
});
try {
    foreach (['counter_form_on', 'counter_form_link_on', 'counter_form_link_autofill_on', 'counter_form_link_ver', 'counter_form_pickup_only', 'branch_cash_check_roles'] as $k) {
        Database::run('DELETE FROM settings WHERE skey = :k', ['k' => $k]);   // the code defaults
    }
    Settings::set('counter_form_ho_desks', 'CCT1,CCT2', 'string', 'counter');
    Settings::set('counter_desk_isolation', false, 'bool', 'agent');
    Settings::flush();

    /* ================================================================= */
    section('0. counters, staff, a bus run and its sales');
    Database::insert('counter_locations', ['code' => 'CCT1', 'name' => 'Cc1 Test One', 'currency' => 'INR', 'country' => 'IN', 'is_active' => 1, 'sort_order' => 995, 'phone' => '+91 91570 01507']);
    Database::insert('counter_locations', ['code' => 'CCT2', 'name' => 'Cc1 Test Two', 'currency' => 'INR', 'country' => 'IN', 'is_active' => 1, 'sort_order' => 996]);
    CounterDesk::flush();
    $mk = static fn(string $u, string $role, string $name): int => Database::insert('admins', ['username' => $u,
        'password_hash' => password_hash(bin2hex(random_bytes(8)), PASSWORD_DEFAULT), 'full_name' => $name, 'role' => $role,
        'permissions' => json_encode([]), 'is_active' => 1]);
    $A  = $mk('cc1cf_a', 'counter', 'Counter Asha');
    $B  = $mk('cc1cf_b', 'counter', 'Counter Bina');
    $M1 = $mk('cc1cf_m1', 'manager', 'Manager Mohan');
    $M2 = $mk('cc1cf_m2', 'manager', 'Manager Maya');
    $G  = $mk('cc1cf_g', 'agent', 'Agent Gita');
    Database::insert('admin_profiles', ['admin_id' => $A, 'counter_code' => 'CCT1']);
    Database::insert('admin_profiles', ['admin_id' => $B, 'counter_code' => 'CCT2']);
    $adm = static fn(int $id): array => Database::fetch('SELECT id, role, username, full_name, permissions, is_active FROM admins WHERE id = :i', ['i' => $id]);
    $aA = CounterForm::actorAdmin($adm($A)); $aB = CounterForm::actorAdmin($adm($B));
    $aM1 = CounterForm::actorAdmin($adm($M1)); $aM2 = CounterForm::actorAdmin($adm($M2)); $aG = CounterForm::actorAdmin($adm($G));
    check('roles: counters are not office, managers are', !$aA['office'] && !$aB['office'] && $aM1['office'] && $aM2['office'] && !$aG['office']);

    $busId = Database::insert('buses', ['bus_number' => 'GJ-CC1-0909', 'bus_name' => 'Cc1 Test Express', 'coach_type' => 'sleeper', 'total_seats' => 36,
        'is_active' => 1, 'public_code' => CC_BUS, 'public_phone' => '+91 90000 09090', 'public_sort' => 999]);
    $rid = Database::insert('routes', ['route_code' => CC_ROUTE, 'from_city' => 'Ccpur', 'to_city' => 'Ccnagar', 'coach_type' => 'sleeper',
        'dep_time' => '07:00:00', 'arr_time' => '20:00:00', 'is_active' => 0, 'crew_name' => 'Driver Dhan']);
    $sid = Database::insert('schedules', ['route_id' => $rid, 'travel_date' => $TODAY, 'bus_id' => $busId, 'status' => 'scheduled']);
    $now = date('Y-m-d H:i:s');
    $n = 0;
    $sell = static function (?int $seller, int $pax, float $fare, float $total, array $disc, string $method) use (&$n, $now, $sid): int {
        $n++;
        $bid = Database::insert('bookings', ['pnr' => CC_TAG . $n . strtoupper(bin2hex(random_bytes(2))), 'contact_phone' => '90000317' . sprintf('%02d', $n),
            'fare_per_seat' => $fare, 'total_amount' => $total, 'status' => 'confirmed', 'confirmed_at' => $now, 'source' => 'admin',
            'counter_code' => 'CCT1', 'sold_by_admin_id' => $seller] + $disc);
        $lid = Database::insert('booking_legs', ['booking_id' => $bid, 'schedule_id' => $sid, 'travel_date' => todayISO(),
            'seat_count' => $pax, 'fare_per_seat' => $fare, 'leg_total' => $total]);
        for ($i = 1; $i <= $pax; $i++) {
            Database::insert('booking_passengers', ['booking_id' => $bid, 'passenger_ref' => 'CC' . bin2hex(random_bytes(6)), 'seat_no' => 'L' . ($n * 10 + $i), 'full_name' => 'Cc Yatri ' . $n . $i]);
            Database::insert('booking_seats', ['schedule_id' => $sid, 'seat_no' => 'L' . ($n * 10 + $i), 'booking_id' => $bid, 'leg_id' => $lid]);
        }
        Database::insert('payments', ['booking_id' => $bid, 'payment_ref' => 'PAY-CC1-' . bin2hex(random_bytes(5)), 'method' => $method, 'amount' => $total,
            'status' => 'verified', 'verified_at' => $now]);
        return $bid;
    };
    $sell($A, 2, 2500, 4800, ['coupon_discount' => 200], 'cash');   // at the desk: offline, 2 pax
    $sell(null, 1, 2500, 2500, [], 'upi');                          // self-booked, stamped CCT1: online
    $line = static fn(string $kind, string $cat, float $amt, ?int $sched) => Database::insert('counter_day_lines', [
        'day_key' => $TODAY . '|CCT1', 'business_date' => $TODAY, 'desk_key' => 'CCT1', 'kind' => $kind, 'category' => $cat, 'amount' => $amt,
        'currency' => 'INR', 'amount_inr' => $amt, 'amount_desk' => $amt, 'schedule_id' => $sched, 'handover_method' => $kind === 'handover' ? 'cash' : null,
        'note' => $kind === 'expense' ? 'Pump 7' : null, 'created_by' => $A, 'created_at' => $now]);
    $line('expense', 'diesel', 1000, $sid);
    $line('expense', 'tea', 80, null);
    $line('handover', 'handover', 3000, null);
    check('test data made', $sid > 0 && $n === 2 && CounterForm::busByCode(CC_BUS) !== null);

    /* ================================================================= */
    section('1. the form arithmetic (CounterForm::normalize = the page JS)');
    $d = CounterForm::normalize(['seats' => ['online' => '3', 'offline' => '५'], 'fare' => ['rate' => '2,500', 'discount' => '500'],
        'exp' => [['type' => 'Diesel', 'amount' => '1,000'], ['amount' => '२००']], 'pay' => ['cash' => '15000', 'online' => '4500', 'handover' => '10000'], 'filled_by' => ' Ram ']);
    check('total pax = online + offline (Devanagari digits read)', near($d['seats']['total'], 8) && near($d['fare']['pax'], 8), json_encode($d['seats']));
    check('gross = pax × rate, net = gross − discount', near($d['fare']['gross'], 20000) && near($d['fare']['net'], 19500), json_encode($d['fare']));
    check('expense total 1,200 → "less expenses"', near($d['exp_total'], 1200) && near($d['pay']['expenses'], 1200) && count($d['exp']) === 6);
    check('cash + online = 19,500; discount carried from the fare row', near($d['pay']['total'], 19500) && near($d['pay']['discount'], 500));
    check('CASH LEFT WITH ME = cash − expenses − handover = 3,800', near($d['pay']['left'], 3800), json_encode($d['pay']));
    check('given / received amount follow the handover; filler name trimmed', near($d['given']['amount'], 10000) && near($d['received']['amount'], 10000) && $d['filled_by'] === 'Ram');
    $d2 = CounterForm::normalize(['seats' => ['sleeper' => 4, 'seater' => 2, 'online' => 9, 'reserved' => 1], 'fare' => ['pax' => 7, 'rate' => 100, 'gross' => 650], 'manual' => ['fare.pax', 'fare.gross']]);
    check('cc2b: total = reserved + online + offline (old sleeper / seater dropped); a typed-over pax / gross stays', near($d2['seats']['total'], 10) && $d2['seats']['sleeper'] === null && near($d2['fare']['pax'], 7) && near($d2['fare']['gross'], 650)
        && $d2['manual'] === ['fare.pax', 'fare.gross'], json_encode($d2['fare']));
    $d3 = CounterForm::normalize(['pay' => ['cash' => 100, 'handover' => 300]]);
    check('cash left may go negative (more handed over than taken: shows SHORT)', near($d3['pay']['left'], -200));
    check('garbage / negative / typo-sized numbers are refused', refusal(fn() => CounterForm::normalize(['pay' => ['cash' => '12abc']]))[1] === 'amount'
        && refusal(fn() => CounterForm::normalize(['pay' => ['cash' => '-5']]))[1] === 'amount'
        && refusal(fn() => CounterForm::normalize(['pay' => ['cash' => '99999999']]))[1] === 'amount'
        && refusal(fn() => CounterForm::normalize(['seats' => ['online' => '5000']]))[1] === 'amount');
    $d4 = CounterForm::normalize(['bus' => 'NOPE-1', 'date' => '2026-02-30', 'counter_name' => str_repeat('x', 200)]);
    check('unknown bus / bad date dropped, long text cut', $d4['bus'] === '' && $d4['date'] === '' && mb_strlen($d4['counter_name']) === 60);

    /* ================================================================= */
    section('2. the morning link');
    $tok = CounterForm::linkToken('CCT1');
    check('a counter link opens that counter', CounterForm::parseLink($tok) === 'CCT1' && str_starts_with($tok, 'CCT1.1.'), $tok);
    check('a tampered / other-counter / junk link opens nothing', CounterForm::parseLink(substr($tok, 0, -1) . (substr($tok, -1) === 'a' ? 'b' : 'a')) === null
        && CounterForm::parseLink(str_replace('CCT1.', 'CCT2.', $tok)) === null && CounterForm::parseLink('') === null && CounterForm::parseLink('x.y.z') === null);
    check('no link for a seller line (AG:)', refusal(fn() => CounterForm::linkToken('AG:' . $G))[1] === 'desk');
    check('a counter may not reset links', refusal(fn() => CounterForm::resetLink($adm($A), 'CCT1'))[1] === 'role');
    $newUrl = CounterForm::resetLink($adm($M1), 'CCT1');
    $tok2 = CounterForm::linkToken('CCT1');
    check('office reset: the old link stops, the new one works', CounterForm::parseLink($tok) === null && CounterForm::parseLink($tok2) === 'CCT1'
        && str_contains($newUrl, '/counter-form.php?k=' . rawurlencode($tok2)), $newUrl);
    check('CCT2 link unaffected by CCT1 reset', CounterForm::parseLink(CounterForm::linkToken('CCT2')) === 'CCT2');
    Settings::set('counter_form_link_on', false, 'bool', 'counter'); Settings::flush();
    check('switch counter_form_link_on off: every link stops', CounterForm::parseLink($tok2) === null);
    Settings::set('counter_form_link_on', true, 'bool', 'counter'); Settings::flush();
    Database::run('UPDATE counter_locations SET is_active = 0 WHERE code = :c', ['c' => 'CCT2']); CounterDesk::flush();
    check('a closed counter\'s link stops', CounterForm::parseLink(CounterForm::linkToken('CCT2')) === null);
    Database::run('UPDATE counter_locations SET is_active = 1 WHERE code = :c', ['c' => 'CCT2']); CounterDesk::flush();
    check('cc1c: GDH / HMT / NPJD are pickup points only by default', CounterForm::pickupOnly() === ['GDH', 'HMT', 'NPJD']);
    Settings::set('counter_form_pickup_only', 'CCT2', 'string', 'counter'); Settings::flush();
    $keys = array_column(CounterForm::linkDesks(), 'key');
    check('cc1c: a pickup-only place has no morning link and is not in the office list', CounterForm::parseLink(CounterForm::linkToken('CCT2')) === null
        && !in_array('CCT2', $keys, true) && in_array('CCT1', $keys, true) && CounterForm::parseLink(CounterForm::linkToken('CCT1')) !== null, implode(',', $keys));
    Database::run("DELETE FROM settings WHERE skey = 'counter_form_pickup_only'"); Settings::flush();
    check('cc1c: back to a counter, its link opens again', CounterForm::parseLink(CounterForm::linkToken('CCT2')) === 'CCT2');
    $L1 = CounterForm::actorLink('CCT1');

    /* ================================================================= */
    section('3. auto-fill from the system');
    $af = CounterForm::autofill($L1, $TODAY, null, CC_BUS);
    $x = $af['data'];
    check('bus run found: route, driver, bus no., chalani no.', $af['schedule'] === $sid && $x['route'] === 'Ccpur → Ccnagar' && $x['driver'] === 'Driver Dhan'
        && $x['bus_no'] === 'GJ-CC1-0909' && str_starts_with($x['chalani_no'], 'CH-') && $x['bus'] === CC_BUS, json_encode([$x['route'], $x['driver'], $x['chalani_no']]));
    check('seats: online 1, offline 2, total 3 (no sleeper / seater)', near($x['seats']['online'], 1) && near($x['seats']['offline'], 2) && $x['seats']['sleeper'] === null
        && near($x['seats']['total'], 3), json_encode($x['seats']));
    check('fare: rate 2,500, gross 7,500, discount 200, net 7,300', near($x['fare']['rate'], 2500) && near($x['fare']['gross'], 7500)
        && near($x['fare']['discount'], 200) && near($x['fare']['net'], 7300), json_encode($x['fare']));
    check('money: cash 4,800, online 2,500', near($x['pay']['cash'], 4800) && near($x['pay']['online'], 2500), json_encode($x['pay']));
    check('expenses: this run\'s diesel + the desk\'s tea (1,080); handover left for one sheet with a hint', near($x['exp_total'], 1080)
        && $x['exp'][0]['amount'] === 1000.0 && str_contains($x['exp'][0]['detail'], 'Diesel') && $x['pay']['handover'] === null
        && str_contains(implode(' ', $af['hints']), '3,000.00'), json_encode([$x['exp'][0], $af['hints']]));
    check('counter facts printed', $x['counter_no'] === 'CCT1' && $x['counter_name'] === 'Cc1 Test One' && $x['counter_mob'] === '+91 91570 01507' && $x['bs'] !== '');
    $af2 = CounterForm::autofill($aA, $TODAY, null, '');
    $y = $af2['data'];
    check('no bus: the whole day book (pax 3, cash 4,800, online 2,500, discount 200, handover 3,000)', near($y['seats']['offline'], 3) && near($y['pay']['cash'], 4800)
        && near($y['pay']['online'], 2500) && near($y['fare']['discount'], 200) && near($y['pay']['handover'], 3000) && near($y['fare']['gross'], 7500)
        && near($y['pay']['left'], 4800 - 1080 - 3000), json_encode([$y['seats'], $y['fare'], $y['pay']]));
    check('a counter cannot auto-fill another counter', refusal(fn() => CounterForm::autofill($aA, $TODAY, 'CCT2', ''))[1] === 'scope'
        && refusal(fn() => CounterForm::autofill($L1, $TODAY, 'CCT2', ''))[1] === 'scope');
    check('a link / counter: today or yesterday only; the office any day; never tomorrow', refusal(fn() => CounterForm::autofill($L1, addDaysISO($TODAY, -2), null, ''))[1] === 'day'
        && refusal(fn() => CounterForm::autofill($aM1, addDaysISO($TODAY, -9), 'CCT1', ''))[0] === 0
        && refusal(fn() => CounterForm::autofill($aM1, addDaysISO($TODAY, 1), 'CCT1', ''))[1] === 'day');
    Settings::set('counter_form_link_autofill_on', false, 'bool', 'counter'); Settings::flush();
    check('switch counter_form_link_autofill_on off: the link cannot auto-fill, the login still can', refusal(fn() => CounterForm::autofill($L1, $TODAY, null, ''))[1] === 'link_autofill'
        && refusal(fn() => CounterForm::autofill($aA, $TODAY, null, ''))[0] === 0);
    Settings::set('counter_form_link_autofill_on', true, 'bool', 'counter'); Settings::flush();

    /* ================================================================= */
    section('4. save through the link');
    $body = ['data' => $x, 'client_uuid' => '11111111-2222-4333-8444-555555555555', 'source' => 'auto', 'schedule_id' => $sid];
    check('the filler\'s name is required', refusal(fn() => CounterForm::save($L1, $body))[1] === 'filled_by');
    $body['data']['filled_by'] = 'Asha (link)';
    $body['data']['pay']['handover'] = 3000;
    $s1 = CounterForm::save($L1, $body);
    $f1 = $s1['form'];
    check('saved: via link, desk CCT1, the bus, figures copied out', $f1['id'] > 0 && $f1['desk'] === 'CCT1' && $f1['via'] === 'link' && $f1['bus'] === CC_BUS
        && $f1['source'] === 'auto' && $f1['pax'] === 3 && near($f1['cash'], 4800) && near($f1['handover'], 3000) && near($f1['left'], 4800 - 1080 - 3000)
        && $f1['status'] === 'saved' && $f1['filledBy'] === 'Asha (link)', json_encode($f1));
    $s1b = CounterForm::save($L1, $body);
    check('the same phone resend (client_uuid) is the same form', $s1b['duplicate'] === true && $s1b['form']['id'] === $f1['id']
        && (int) Database::scalar("SELECT COUNT(*) FROM counter_forms WHERE desk_key = 'CCT1'") === 1);
    $row1 = CounterForm::get($f1['id']);
    check('the link reopens it only with the edit key its save answered', CounterForm::mayOpen($L1, $row1, $s1['edit'])
        && !CounterForm::mayOpen($L1, $row1, '') && !CounterForm::mayOpen($L1, $row1, str_repeat('0', 24))
        && !CounterForm::mayOpen(CounterForm::actorLink('CCT2'), $row1, $s1['edit']));
    $upd = $body + ['id' => $f1['id'], 'version' => $f1['version'], 'edit' => $s1['edit']];
    $upd['data']['pay']['cash'] = 5000;
    $s2 = CounterForm::save($L1, $upd);
    check('update with the edit key: version +1, cash 5,000, left recomputed', $s2['form']['version'] === $f1['version'] + 1 && near($s2['form']['cash'], 5000)
        && near($s2['form']['left'], 5000 - 1080 - 3000));
    check('a stale version is refused (someone changed it meanwhile)', refusal(fn() => CounterForm::save($L1, $upd))[1] === 'version');
    check('no edit key: cannot update', refusal(fn() => CounterForm::save($L1, ['id' => $f1['id'], 'data' => $body['data']]))[1] === 'form');
    check('a link cannot write for another counter', refusal(fn() => CounterForm::save($L1, ['desk' => 'CCT2', 'data' => $body['data']]))[1] === 'scope');
    $old = $body['data']; $old['date'] = addDaysISO($TODAY, -3);
    check('a link cannot write an older day', refusal(fn() => CounterForm::save($L1, ['data' => $old]))[1] === 'day');

    /* ================================================================= */
    section('5. signed-in counters and the office');
    $mineA = CounterForm::save($aA, ['data' => ['date' => $TODAY, 'filled_by' => 'Asha', 'pay' => ['cash' => 100]]]);
    check('counter A saves its own (desk from its profile, via login)', $mineA['form']['desk'] === 'CCT1' && $mineA['form']['via'] === 'login');
    check('counter A cannot write CCT2', refusal(fn() => CounterForm::save($aA, ['desk' => 'CCT2', 'data' => ['filled_by' => 'x']]))[1] === 'scope');
    $rowA = CounterForm::get($mineA['form']['id']);
    check('counter B cannot open A\'s form; the office can', !CounterForm::mayOpen($aB, $rowA) && CounterForm::mayOpen($aM1, $rowA) && CounterForm::mayOpen($aA, $rowA));
    check('the agent writes its own seller line (AG:id), never a counter', CounterForm::deskFor($aG) === 'AG:' . $G && refusal(fn() => CounterForm::deskFor($aG, 'CCT1'))[1] === 'scope');
    CounterForm::remove($aA, $mineA['form']['id']);
    check('counter removes its own unchecked form (soft delete)', CounterForm::get($mineA['form']['id']) === null
        && (int) Database::scalar('SELECT COUNT(*) FROM counter_forms WHERE id = :i AND deleted_at IS NOT NULL', ['i' => $mineA['form']['id']]) === 1);
    check('listDay: the office sees CCT1\'s form; a list for CCT2 is empty', count(array_filter(CounterForm::listDay($TODAY), fn($f) => $f['desk'] === 'CCT1')) === 1
        && CounterForm::listDay($TODAY, 'CCT2') === []);

    /* ================================================================= */
    section('6. HO daily collection report');
    $mkF = static fn(array $actor, string $desk, array $data) => CounterForm::save($actor, ['desk' => $desk, 'data' => $data + ['date' => CC_HODAY]])['form'];
    $h1 = $mkF($aM1, 'CCT1', ['filled_by' => 'M1', 'bus' => CC_BUS, 'driver' => 'Driver Dhan', 'bus_no' => 'GJ-CC1-0909',
        'seats' => ['offline' => 4], 'fare' => ['rate' => 2000, 'discount' => 300], 'exp' => [['type' => 'Toll', 'amount' => 400]], 'pay' => ['cash' => 6000, 'online' => 1700, 'handover' => 5000]]);
    $h2 = $mkF($aM1, 'CCT1', ['filled_by' => 'M1', 'seats' => ['offline' => 1], 'fare' => ['rate' => 2000], 'pay' => ['cash' => 2000]]);
    $h3 = $mkF($aM1, 'CCT2', ['filled_by' => 'M1', 'bus' => CC_BUS, 'seats' => ['online' => 2], 'pay' => ['online' => 4000], 'exp' => [['amount' => 100]]]);
    check('the office saved 3 forms for an old day', $h1['id'] > 0 && $h2['id'] > 0 && $h3['id'] > 0);
    $ho = CounterForm::hoFromForms(CC_HODAY);
    $r1 = $ho['rows'][0]; $r2 = $ho['rows'][1];
    check('rows in counter_form_ho_desks order, padded to 6', $r1['desk'] === 'CCT1' && $r2['desk'] === 'CCT2' && count($ho['rows']) === 6 && $r1['phone'] === '(91570 01507)', json_encode($r1));
    check('CCT1 = both its forms: pax 5, cash 8,000, online 1,700, discount 300, expenses 400, handover 5,000, total 9,700',
        near($r1['pax'], 5) && near($r1['cash'], 8000) && near($r1['online'], 1700) && near($r1['discount'], 300) && near($r1['expenses'], 400)
        && near($r1['handover'], 5000) && near($r1['total'], 9700) && $r1['forms'] === 2, json_encode($r1));
    check('totals and the owner\'s formula: remaining = collection − expenses − handover', near($ho['tot']['pax'], 7) && near($ho['sum']['collection'], 13700)
        && near($ho['sum']['expenses'], 500) && near($ho['sum']['handover'], 5000) && near($ho['sum']['remaining'], 13700 - 500 - 5000), json_encode($ho['sum']));
    check('header from the forms; location boxes = counters with pax', $ho['driver'] === 'Driver Dhan' && $ho['bus_no'] === 'GJ-CC1-0909'
        && $ho['locs'][0]['name'] !== '' && near($ho['locs'][0]['pax'], 5) && near($ho['loc_total'], 7));
    $hoBus = CounterForm::hoFromForms(CC_HODAY, CC_BUS);
    check('one bus: only that bus\'s forms', near($hoBus['rows'][0]['pax'], 4) && near($hoBus['rows'][1]['online'], 4000) && $hoBus['forms'] === 2);
    check('a counter cannot save the HO report', refusal(fn() => CounterForm::hoSave($adm($A), CC_HODAY, '', $ho, null))[1] === 'role');
    $in = $ho; $in['extra'][0] = ['type' => 'Border', 'where' => 'Rupaidiha', 'by' => 'Driver', 'amount' => 700]; $in['sum']['remaining'] = 1;   // a forged total is recomputed
    $st = CounterForm::hoSave($adm($M1), CC_HODAY, '', $in, null);
    check('prepared: extra expenses count, remaining recomputed (13,700 − 1,200 − 5,000)', $st['status'] === 'prepared' && near($st['data']['extra_total'], 700)
        && near($st['data']['sum']['expenses'], 1200) && near($st['data']['sum']['remaining'], 7500) && $st['data']['sign']['prepared'] === 'Manager Mohan', json_encode($st['data']['sum']));
    check('the preparer cannot check it', refusal(fn() => CounterForm::hoMark($adm($M1), CC_HODAY, '', 'check', $st['version']))[1] === 'maker');
    check('a counter cannot check it', refusal(fn() => CounterForm::hoMark($adm($A), CC_HODAY, '', 'check', null))[1] === 'role');
    $st2 = CounterForm::hoMark($adm($M2), CC_HODAY, '', 'check', $st['version']);
    check('another manager checks: forms of the day become checked', $st2['status'] === 'checked' && $st2['checkerName'] === 'Manager Maya'
        && CounterForm::get($h1['id'])['status'] === 'checked' && $st2['data']['sign']['checked'] === 'Manager Maya');
    check('a checked form: read-only for a counter / link, still editable by the office', refusal(fn() => CounterForm::save($aA, ['id' => $h1['id'], 'data' => ['filled_by' => 'x']]))[0] !== 0
        && refusal(fn() => CounterForm::save($aM1, ['id' => $h1['id'], 'data' => CounterForm::get($h1['id'])['data']]))[0] === 0);
    $st3 = CounterForm::hoMark($adm($M2), CC_HODAY, '', 'approve', null);
    check('approved: report + every form of the day locked', $st3['status'] === 'approved'
        && (int) Database::scalar("SELECT COUNT(*) FROM counter_forms WHERE form_date = :d AND deleted_at IS NULL AND status <> 'approved'", ['d' => CC_HODAY]) === 0);
    check('an approved form cannot be changed, even by the office; an approved report neither', refusal(fn() => CounterForm::save($aM1, ['id' => $h1['id'], 'data' => ['filled_by' => 'x']]))[1] === 'readonly'
        && refusal(fn() => CounterForm::hoSave($adm($M1), CC_HODAY, '', $ho, null))[1] === 'readonly'
        && refusal(fn() => CounterForm::hoMark($adm($M2), CC_HODAY, '', 'approve', null))[1] === 'readonly');
    check('every step audited', (int) Database::scalar("SELECT COUNT(*) FROM audit_logs WHERE action IN ('counterform.ho_save','counterform.ho_check','counterform.ho_approve') AND entity_id = :e",
        ['e' => CC_HODAY . '|']) === 3);

    /* ================================================================= */
    section('7. the printed sheets');
    $blank = CounterFormView::counterSheet(CounterForm::emptyData('CCT1'), ['blank' => true]);
    /* cc2 (2 Dec 2026): the labels of SHariGlobal_Daily_Counter_Account_with_Demo.pdf */
    foreach (['DAILY COUNTER ACCOUNT', 'दैनिक काउन्टर हिसाब', 'Counter Mob. / फोन नं.', 'Ticket No. / टिकट नं.', 'PASSENGERS', 'यात्रु विवरण', 'Reserved', 'आरक्षित',
              'TOTAL PAX', 'Fare Rate ₹', 'NET FARE ₹', 'खुद भाडा', 'EXPENSES', 'Expense / खर्च', 'TOTAL / कुल खर्च ₹', 'CASH ACCOUNT', 'नगद हिसाब', 'TOTAL / कुल संकलन ₹',
              '(−) Handover / हस्तान्तरण ₹', 'CASH LEFT / बाँकी नगद ₹', 'CASH GIVEN BY', 'पैसा लिने', 'केरमेट नगर्नुहोस्', '+91 97264 01507', '+91 91048 01507',
              'Counter Incharge / काउन्टर इन्चार्जको सही', 'Checked By (HO) / जाँच गर्ने'] as $lab) {
        if (!str_contains($blank, $lab)) { check('counter sheet carries "' . $lab . '"', false); }
    }
    check('counter sheet: every PDF section and label is there', true);
    check('counter sheet: the coaches come from the fleet public codes (the test bus is a tick box)', substr_count($blank, 'data-k="bus"') === count(CounterForm::buses())
        && str_contains($blank, 'data-v="' . CC_BUS . '"') && str_contains($blank, 'CC1 TEST EXPRESS'));
    check('blank counter sheet: 6 expense rows, no figure in any box, counter facts printed', substr_count($blank, 'data-k="exp.') === 12
        && preg_match('/data-n="1"[^>]*value="\d|value="\d[^"]*"[^>]*data-n="1"/', $blank) !== 1 && str_contains($blank, 'value="Cc1 Test One"'));
    $hob = CounterFormView::hoSheet(CounterForm::hoBlank(), ['blank' => true]);
    foreach (['DAILY COLLECTION REPORT', 'दैनिक संकलन विवरण', 'PASSENGERS BY LOCATION', 'स्थान अनुसार यात्रु', 'TOTAL PAX', 'EXTRA EXPENSES', 'अतिरिक्त खर्च',
              'Paid By / खर्च गर्ने', 'CASH HANDOVER', 'CASH RECEIVED BY', 'SUMMARY', 'TOTAL COLLECTION / कुल संकलन ₹', 'BALANCE / बाँकी रकम ₹', 'संकलन − खर्च − हस्तान्तरण',
              'Prepared By / तयार पार्ने', 'Checked By / जाँच गर्ने', 'Approved By / स्वीकृत गर्ने'] as $lab) {
        if (!str_contains($hob, $lab)) { check('HO sheet carries "' . $lab . '"', false); }
    }
    check('HO sheet: every PDF section and label is there', true);
    check('blank HO sheet: counter names printed, 6 rows, no figure', str_contains($hob, 'value="Cc1 Test One"') && substr_count($hob, 'data-k="rows.') >= 6 * 8
        && preg_match('/data-n="1"[^>]*value="\d|value="\d[^"]*"[^>]*data-n="1"/', $hob) !== 1);
    $filled = CounterFormView::hoSheet(CounterForm::hoState(CC_HODAY)['data']);
    check('filled HO sheet shows the figures (Indian grouping)', str_contains($filled, 'value="13,700"') && str_contains($filled, 'value="7,500"'));
    check('shortPhone: +91 numbers shortened, Nepal kept', CounterForm::shortPhone('+91 91570 01507') === '91570 01507' && CounterForm::shortPhone('919104801507') === '91048 01507'
        && CounterForm::shortPhone('+977 98662 01375') === '+977 98662 01375');

    /* ================================================================= */
    section('8. pages (own process each)');
    $p = page('counter-form.php');
    check('/counter-form.php: blank counter form for anyone (200), no money', $p['http'] === 200 && $p['err'] === '' && str_contains($p['body'], 'DAILY COUNTER ACCOUNT')
        && !str_contains($p['body'], '4,800') && !str_contains($p['body'], 'Asha'), $p['err'] . mb_substr($p['body'], 0, 300));
    $p = page('counter-form.php', ['form' => 'ho']);
    check('/counter-form.php?form=ho: blank HO report (200)', $p['http'] === 200 && $p['err'] === '' && str_contains($p['body'], 'DAILY COLLECTION REPORT')
        && !str_contains($p['body'], '13,700'), $p['err']);
    $p = page('counter-form.php', ['k' => $tok]);
    check('an old link: 403 with the "ask the office" note', $p['http'] === 403 && str_contains($p['body'], 'नयाँ लिंक'), (string) $p['http']);
    $p = page('counter-form.php', ['k' => $tok2]);
    check('the live link: 200, that counter\'s fill page, no saved figures listed', $p['http'] === 200 && $p['err'] === '' && str_contains($p['body'], 'Cc1 Test One')
        && str_contains($p['body'], 'cf-save') && !str_contains($p['body'], 'Asha (link)'), $p['err']);
    $p = page('api/counter-form.php', ['action' => 'bs', 'date' => $TODAY]);
    check('api bs: anyone gets the BS date', $p['http'] === 200 && ($p['json']['ok'] ?? false) === true && ($p['json']['data']['bs'] ?? '') === CounterForm::bs($TODAY), $p['body']);
    $p = page('api/counter-form.php', ['action' => 'autofill', 'day' => $TODAY, 'bus' => CC_BUS, 'k' => $tok2]);
    check('api autofill through the link', $p['http'] === 200 && near((float) ($p['json']['data']['data']['pay']['cash'] ?? -1), 4800), $p['body']);
    $p = page('api/counter-form.php', ['action' => 'get', 'id' => $f1['id'], 'k' => $tok2]);
    check('api get through the link without the edit key: 404', $p['http'] === 404, (string) $p['http']);
    $p = page('api/counter-form.php', ['action' => 'get', 'id' => $f1['id'], 'k' => $tok2, 'edit' => $s1['edit']]);
    check('api get with the edit key: the form', $p['http'] === 200 && (int) ($p['json']['data']['form']['id'] ?? 0) === $f1['id'], $p['body']);
    $p = page('api/counter-form.php', ['action' => 'autofill', 'day' => $TODAY]);
    check('api without link or login: 401', $p['http'] === 401, (string) $p['http']);
    $p = page('admin/counter-form.php', [], $A);
    check('admin/counter-form.php as counter A: its own sheet + its saved form, no morning-link panel', $p['http'] === 200 && $p['err'] === ''
        && str_contains($p['body'], 'Cc1 Test One') && str_contains($p['body'], 'Asha (link)') && !str_contains($p['body'], 'id="links"'), $p['err'] . mb_substr($p['body'], 0, 400));
    $p = page('admin/counter-form.php', ['desk' => 'CCT2'], $A);
    check('counter A asking for CCT2 stays on its own counter', $p['http'] === 200 && str_contains($p['body'], 'Your own counter only'));
    $p = page('admin/counter-form.php', ['desk' => 'CCT1'], $M1);
    check('the office: any counter + the morning links panel (copy / WhatsApp / reset)', $p['http'] === 200 && $p['err'] === '' && str_contains($p['body'], 'id="links"')
        && str_contains($p['body'], rawurlencode($tok2)) && str_contains($p['body'], 'data-reset="CCT1"'), $p['err']);
    $p = page('admin/counter-ho-report.php', ['day' => CC_HODAY], $M1);
    check('admin/counter-ho-report.php as the office: the approved report', $p['http'] === 200 && $p['err'] === '' && str_contains($p['body'], '13,700')
        && str_contains($p['body'], 'स्वीकृत'), $p['err'] . mb_substr($p['body'], 0, 300));
    $p = page('admin/counter-ho-report.php', [], $A);
    check('admin/counter-ho-report.php as a counter: refused', $p['http'] === 403 || $p['http'] === 302 || str_contains($p['body'], 'Not for your role') || str_contains($p['body'], 'Access'), (string) $p['http']);

    /* ================================================================= */
    section('10. WhatsApp "हिसाब" from the counter own number (cc1b)');
    require_once INCLUDE_PATH . '/waverify.php';
    Database::run('UPDATE admins SET phone = :p WHERE id = :i', ['p' => '+91 98760 31313', 'i' => $B]);   // counter B's staff phone
    Database::run("DELETE FROM rate_limits WHERE bucket = 'cform_bot' AND identifier IN ('919157001507','919876031313','919000031399')");
    $r = CounterForm::botLink('919157001507', 'हिसाब');
    check('the counter own phone writes "हिसाब": its live link comes back', $r !== null && str_contains($r, '/counter-form.php?k=' . rawurlencode(CounterForm::linkToken('CCT1')))
        && str_contains($r, 'Cc1 Test One') && !str_contains($r, 'CCT2'), (string) $r);
    check('"Hisab!" / "hisaab" / " Form " count too', CounterForm::botLink('919157001507', 'Hisab!') !== null && CounterForm::botLink('919157001507', ' Form ') !== null);
    $rb = CounterForm::botLink('919876031313', 'hisab');
    check('a staff member phone gets the link of the counter in its profile', $rb !== null && str_contains($rb, rawurlencode(CounterForm::linkToken('CCT2'))) && !str_contains($rb, 'CCT1'), (string) $rb);
    check('a stranger "हिसाब" / other words from a counter: not ours (the bot carries on)', CounterForm::botLink('919000031399', 'हिसाब') === null
        && CounterForm::botLink('919157001507', 'hisab kati bhayo') === null && CounterForm::botLink('919157001507', 'hello') === null);
    Settings::set('counter_form_pickup_only', 'CCT2', 'string', 'counter'); Settings::flush();
    check('cc1c: a pickup-only place’s staff gets no "हिसाब" answer', CounterForm::botLink('919876031313', 'hisab') === null);
    Database::run("DELETE FROM settings WHERE skey = 'counter_form_pickup_only'"); Settings::flush();
    check('through WaVerify::inbound (the webhook path)', str_contains((string) WaVerify::inbound('919157001507', 'हिसाब'), 'counter-form.php?k='));
    for ($i = 0; $i < 4; $i++) { CounterForm::botLink('919157001507', 'hisab'); }
    check('rate limit: 5 in 10 minutes, then a wait note', str_contains((string) CounterForm::botLink('919157001507', 'hisab'), '१० मिनेट'));
    Settings::set('counter_form_bot_on', false, 'bool', 'counter'); Settings::flush();
    check('switch counter_form_bot_on off: no answer', CounterForm::botLink('919876031313', 'hisab') === null);
    Database::run("DELETE FROM settings WHERE skey = 'counter_form_bot_on'"); Settings::flush();
    Settings::set('counter_form_link_on', false, 'bool', 'counter'); Settings::flush();
    check('links switched off: the counter is told, no link', ($off = (string) CounterForm::botLink('919876031313', 'hisab')) !== '' && !str_contains($off, '?k='));
    Settings::set('counter_form_link_on', true, 'bool', 'counter'); Settings::flush();
    Database::run("DELETE FROM rate_limits WHERE bucket = 'cform_bot' AND identifier IN ('919157001507','919876031313','919000031399')");

    /* ================================================================= */
    section('9. menus');
    $guard = (string) file_get_contents(dirname(__DIR__) . '/admin/_guard.php');
    $menu  = (string) file_get_contents(INCLUDE_PATH . '/rolemenu.php');
    $home  = (string) file_get_contents(dirname(__DIR__) . '/admin/home.php');
    check('admin menu + hub tab + home Money app link both pages', str_contains($guard, "'counter-form.php'") && str_contains($guard, "'counter-ho-report.php'")
        && str_contains($menu, "'counter-form.php'") && str_contains($menu, "'counter-ho-report.php'") && str_contains($home, "'counter-form.php'"));
} finally {
    $GLOBALS['cc1_done'] = true;
    $cleanup();
    $restore();
}
echo "\n  $PASS passed, $FAIL failed\n";
exit($FAIL === 0 ? 0 : 1);
