<?php
/**
 * =====================================================================
 *  fx5-roles-test.php — fx5 sec-roles fixes, over real HTTP (29 Nov 2026).
 *
 *  1. admin/bus-control.php: an AGENT sees every bed's occupancy, but the
 *     name, mobile, PNR and seller of another seller's ticket are not on
 *     the page, and the money / passenger list cover their own sales only.
 *     A manager still sees every passenger. (switch bus_control_agent_scope_on)
 *  2. admin/payslip.php: same gate as payroll.php (payments.view +
 *     reports.view) - a counter / official desk gets 403 on a colleague's
 *     salary slip; a manager still opens it. (switch payslip_reports_gate_on)
 *
 *  php -c .claude/php-dev.ini tests/fx5-roles-test.php
 *
 *  Starts its OWN php -S on a free port serving this checkout (never the
 *  shared :8899), provisions throwaway accounts fx5r-<role>-<run>, one trip
 *  far in the future with two sales, one payroll person + slip, against the
 *  LOCAL shari_test database, and removes all of it at the end. CLI only;
 *  exit 1 on any failure.
 * =====================================================================
 */
declare(strict_types=1);
date_default_timezone_set('Asia/Kolkata');
if (PHP_SAPI !== 'cli') { http_response_code(403); exit('CLI only.'); }

require_once dirname(__DIR__) . '/includes/bootstrap.php';
require_once INCLUDE_PATH . '/seats.php';
require_once INCLUDE_PATH . '/quickunlock.php';

if (!str_contains((string) Database::scalar('SELECT DATABASE()', [], ''), 'test')) {
    fwrite(STDERR, "Refusing to run: not a test database.\n");
    exit(1);
}

function fx5_base(): string
{
    $probe = @stream_socket_server('tcp://127.0.0.1:0', $errno, $errstr);
    if ($probe === false) {
        fwrite(STDERR, "No free port.\n");
        exit(1);
    }
    $name = (string) stream_socket_get_name($probe, false);
    fclose($probe);
    $port = (int) substr($name, (int) strrpos($name, ':') + 1);
    $ini  = (string) php_ini_loaded_file();
    $null = DIRECTORY_SEPARATOR === '\\' ? 'NUL' : '/dev/null';
    $cmd  = array_merge([PHP_BINARY], $ini !== '' ? ['-c', $ini] : [], ['-S', '127.0.0.1:' . $port, '-t', dirname(__DIR__)]);
    $proc = @proc_open($cmd, [0 => ['file', $null, 'r'], 1 => ['file', $null, 'w'], 2 => ['file', $null, 'w']], $pipes, dirname(__DIR__));
    if (!is_resource($proc)) {
        fwrite(STDERR, "Could not start php -S.\n");
        exit(1);
    }
    register_shutdown_function(static function () use ($proc): void {
        @proc_terminate($proc);
        @proc_close($proc);
    });
    for ($i = 0; $i < 100; $i++) {
        $c = @fsockopen('127.0.0.1', $port, $e1, $e2, 0.2);
        if ($c !== false) { fclose($c); break; }
        usleep(100000);
    }
    return 'http://127.0.0.1:' . $port;
}
define('BASE', fx5_base());

function req(string $method, string $url, string $jar, array $form = []): array
{
    $ch = curl_init(BASE . $url);
    curl_setopt_array($ch, [
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_CUSTOMREQUEST  => $method,
        CURLOPT_COOKIEJAR      => $jar,
        CURLOPT_COOKIEFILE     => $jar,
        CURLOPT_FOLLOWLOCATION => false,
        CURLOPT_HEADER         => true,
        CURLOPT_TIMEOUT        => 60,
    ]);
    if ($form !== []) {
        curl_setopt($ch, CURLOPT_POSTFIELDS, http_build_query($form));
    }
    $raw  = (string) curl_exec($ch);
    $code = (int) curl_getinfo($ch, CURLINFO_HTTP_CODE);
    $hsz  = (int) curl_getinfo($ch, CURLINFO_HEADER_SIZE);
    curl_close($ch);
    $head = substr($raw, 0, $hsz);
    $loc  = preg_match('/^Location:\s*(.+)$/mi', $head, $m) === 1 ? trim($m[1]) : '';
    return ['code' => $code, 'body' => substr($raw, $hsz), 'location' => $loc];
}

$pass = 0; $fail = 0;
function check(string $label, bool $ok, string $detail = ''): void
{
    global $pass, $fail;
    if ($ok) { $pass++; echo "  PASS  $label" . ($detail !== '' ? " - $detail" : '') . "\n"; }
    else     { $fail++; echo "  FAIL  $label" . ($detail !== '' ? " - $detail" : '') . "\n"; }
}
function csrfOf(string $html): string
{
    if (preg_match('/name="shg_csrf" value="([a-f0-9]+)"/', $html, $m) === 1) { return $m[1]; }
    return preg_match('/<meta name="csrf-token" content="([a-f0-9]+)"/', $html, $m) === 1 ? $m[1] : '';
}

const FX5_PW  = 'Fx5Roles@12345';
const FX5_PIN = '461739';
$RUN  = bin2hex(random_bytes(3));
$TAG  = strtoupper($RUN);
$ACCS = ['agent' => 'fx5r-agent-' . $RUN, 'counter' => 'fx5r-counter-' . $RUN, 'official' => 'fx5r-official-' . $RUN, 'manager' => 'fx5r-manager-' . $RUN];
$IDS  = [];
$state = ['sched' => 0, 'schedCreated' => false, 'bookings' => [], 'staff' => 0, 'pay' => 0];

function jar(string $name): string
{
    $p = sys_get_temp_dir() . '/shg_fx5r_' . $name . '_' . getmypid() . '.cookies';
    @unlink($p);
    return $p;
}
function login(string $user, string $jar): bool
{
    $lp = req('GET', '/admin/login.php?classic=1&other=1', $jar);
    $li = req('POST', '/admin/login.php', $jar, ['shg_csrf' => csrfOf($lp['body']), 'classic' => '1', 'username' => $user, 'password' => FX5_PW]);
    return $li['code'] === 302 && !str_contains($li['location'], 'login.php') && !str_contains($li['location'], 'pin-setup');
}

$cleanup = static function () use (&$IDS, &$state, $ACCS): void {
    foreach ($state['bookings'] as $bid) {
        try { Database::delete('bookings', 'id = :i', ['i' => $bid]); } catch (Throwable $e) {}   // legs, seats, passengers cascade
    }
    if ($state['schedCreated'] && $state['sched'] > 0) {
        try { Database::delete('schedules', 'id = :i', ['i' => $state['sched']]); } catch (Throwable $e) {}
    }
    if ($state['pay'] > 0) {
        try { Database::delete('staff_salary_payments', 'id = :i', ['i' => $state['pay']]); } catch (Throwable $e) {}
        try { Database::query("DELETE FROM audit_logs WHERE entity_type = 'staff_salary_payment' AND entity_id = :i", ['i' => (string) $state['pay']]); } catch (Throwable $e) {}
    }
    if ($state['staff'] > 0) {
        try { Database::delete('staff_members', 'id = :i', ['i' => $state['staff']]); } catch (Throwable $e) {}
    }
    foreach ($ACCS as $u) {
        $aid = (int) Database::scalar('SELECT id FROM admins WHERE username = :u', ['u' => $u], 0);
        if ($aid > 0) {
            try { Database::delete('admin_sessions', 'admin_id = :a', ['a' => $aid]); } catch (Throwable $e) {}
            try { Database::query("DELETE FROM audit_logs WHERE actor_id = :a OR (entity_type = 'admin' AND entity_id = :s)", ['a' => $aid, 's' => (string) $aid]); } catch (Throwable $e) {}
            try { Database::query("DELETE FROM kv_store WHERE kscope = 'nav_use' AND kkey = :k", ['k' => 'a' . $aid]); } catch (Throwable $e) {}
            try { Database::delete('admins', 'id = :a', ['a' => $aid]); } catch (Throwable $e) {}
        }
        try { Database::delete('admin_login_events', 'username = :u', ['u' => $u]); } catch (Throwable $e) {}
    }
};
register_shutdown_function($cleanup);

try {
    try { Database::query("DELETE FROM rate_limits WHERE bucket LIKE 'admin_login%'"); } catch (Throwable $e) {}
    // stale accounts of an earlier crashed run (over an hour old)
    foreach (Database::fetchAll("SELECT id FROM admins WHERE username LIKE 'fx5r-%' AND created_at < NOW() - INTERVAL 1 HOUR") as $a) {
        try { Database::delete('admin_sessions', 'admin_id = :a', ['a' => (int) $a['id']]); } catch (Throwable $e) {}
        try { Database::delete('admins', 'id = :a', ['a' => (int) $a['id']]); } catch (Throwable $e) {}
    }

    echo "\n== fixtures ==\n";
    foreach ($ACCS as $role => $u) {
        $IDS[$role] = Database::insert('admins', [
            'username' => $u, 'password_hash' => password_hash(FX5_PW, PASSWORD_BCRYPT),
            'full_name' => 'Fx5 ' . ucfirst($role) . ' ' . $TAG, 'role' => $role, 'is_active' => 1, 'must_change_pw' => 0,
        ]);
        QuickUnlock::set((int) $IDS[$role], 'pin', FX5_PIN);
    }
    check('four throwaway staff accounts', count(array_filter($IDS)) === 4);

    $routeId = (int) Database::scalar("SELECT id FROM routes WHERE is_active = 1 AND coach_type = 'sleeper' ORDER BY id LIMIT 1", [], 0);
    check('an active sleeper route exists', $routeId > 0);
    $date = date('Y-m-d', strtotime('+' . random_int(500, 900) . ' days'));
    $state['schedCreated'] = Database::fetch('SELECT id FROM schedules WHERE route_id = :r AND travel_date = :d', ['r' => $routeId, 'd' => $date]) === null;
    $sched = Seats::schedule($routeId, $date);
    $state['sched'] = (int) $sched['id'];
    $seats = Seats::seatIds('sleeper', 'sharing');

    $sell = static function (int $seller, string $pnr, string $phone, string $seat, string $name, string $gender) use (&$state, $date): void {
        $bid = Database::insert('bookings', [
            'pnr' => $pnr, 'status' => 'confirmed', 'sold_by_admin_id' => $seller, 'contact_phone' => $phone,
            'contact_country_code' => '91', 'total_amount' => 2222, 'currency' => 'INR', 'source' => 'admin', 'confirmed_at' => date('Y-m-d H:i:s'),
        ]);
        $state['bookings'][] = $bid;
        $leg = Database::insert('booking_legs', [
            'booking_id' => $bid, 'schedule_id' => $state['sched'], 'leg_type' => 'outbound', 'travel_date' => $date,
            'fare_per_seat' => 2222, 'seat_count' => 1, 'leg_total' => 2222,
        ]);
        Database::insert('booking_seats', ['schedule_id' => $state['sched'], 'seat_no' => $seat, 'booking_id' => $bid, 'leg_id' => $leg]);
        Database::insert('booking_passengers', [
            'booking_id' => $bid, 'leg_id' => $leg, 'passenger_ref' => 'FX5R-' . $bid, 'seat_no' => $seat, 'full_name' => $name, 'gender' => $gender,
        ]);
    };
    $own = ['pnr' => 'SHG-FX5R' . $TAG . 'A', 'phone' => '9100075' . random_int(100, 499), 'name' => 'Fx5 Ownpax ' . $TAG];
    $oth = ['pnr' => 'SHG-FX5R' . $TAG . 'B', 'phone' => '9100075' . random_int(500, 999), 'name' => 'Fx5 Officepax ' . $TAG];
    $sell((int) $IDS['agent'], $own['pnr'], $own['phone'], $seats[0], $own['name'], 'Male');
    $sell((int) $IDS['manager'], $oth['pnr'], $oth['phone'], $seats[4], $oth['name'], 'Female');
    check('two sales on one far-future trip', count($state['bookings']) === 2);

    $state['staff'] = Database::insert('staff_members', ['full_name' => 'Fx5 Salaryperson ' . $TAG, 'role' => 'helper', 'monthly_salary' => 15000, 'currency' => 'INR']);
    $state['pay'] = Database::insert('staff_salary_payments', [
        'staff_id' => $state['staff'], 'period' => '2026-10', 'gross' => 15000, 'net_paid' => 15000, 'currency' => 'INR', 'paid_on' => '2026-11-01', 'method' => 'cash',
    ]);
    check('one payroll person + salary slip', $state['pay'] > 0);

    $jars = [];
    foreach ($ACCS as $role => $u) {
        $jars[$role] = jar($role);
        check("$role signs in", login($u, $jars[$role]));
    }

    echo "\n== 1. bus-control.php: agent sees occupancy, not other sellers' passengers ==\n";
    $scopeOff = Settings::getBool('bus_control_agent_scope_on', true) === false;
    if ($scopeOff) {
        echo "  NOTE  bus_control_agent_scope_on = 0 in this database - the agent checks expect the old full view to be OFF\n";
    }
    $url = '/admin/bus-control.php?date=' . rawurlencode($date) . '&tab=trips';
    $a = req('GET', $url, $jars['agent']);
    check('agent opens Bus Control (200)', $a['code'] === 200, 'HTTP ' . $a['code']);
    check('agent sees own PNR', str_contains($a['body'], $own['pnr']));
    check('agent sees own passenger name', str_contains($a['body'], $own['name']));
    check('agent sees own passenger mobile', str_contains($a['body'], $own['phone']));
    check("agent does NOT see the office sale's PNR", !str_contains($a['body'], $oth['pnr']));
    check("agent does NOT see the office passenger's name", !str_contains($a['body'], $oth['name']));
    check("agent does NOT see the office passenger's mobile", !str_contains($a['body'], $oth['phone']));
    check('agent does NOT see the seller (manager) name', !str_contains($a['body'], 'Fx5 Manager ' . $TAG));
    check('the other bed still reads as taken (occupancy kept)', str_contains($a['body'], 'pc-seat taken w'));
    check('agent passenger list counts own sale only', str_contains($a['body'], 'Passenger list (1)'));

    $m = req('GET', $url, $jars['manager']);
    check('manager opens Bus Control (200)', $m['code'] === 200, 'HTTP ' . $m['code']);
    check('manager sees both PNRs', str_contains($m['body'], $own['pnr']) && str_contains($m['body'], $oth['pnr']));
    check('manager sees both mobiles', str_contains($m['body'], $own['phone']) && str_contains($m['body'], $oth['phone']));
    check('manager view has no "taken" mask', !str_contains($m['body'], 'pc-seat taken'));
    check('manager passenger list has both', str_contains($m['body'], 'Passenger list (2)'));

    echo "\n== 1b. fx6: the public live chalani link is not handed to an agent ==\n";
    $blockOff = Settings::getBool('chalani_link_agent_block_on', true) === false;
    if ($blockOff) {
        echo "  NOTE  chalani_link_agent_block_on = 0 in this database - the agent checks expect the link hidden\n";
    }
    if (!class_exists('OpsHub')) { require_once INCLUDE_PATH . '/opshub.php'; }
    $pubOn = OpsHub::publicOn();
    $linkUrl = '/admin/bus-control.php?date=' . rawurlencode($date) . '&tab=link';
    $al = req('GET', $linkUrl, $jars['agent']);
    check('agent: Bus Control has no "Share link" tab', $al['code'] === 200 && !str_contains($al['body'], 'Share link'), 'HTTP ' . $al['code']);
    check('agent: ?tab=link falls back to Departures, no live chalani link anywhere', !str_contains($al['body'], 'chalani-live.php?k=')
        && !str_contains($al['body'], 'Live chalani link · login बिना'));
    $am = req('GET', '/admin/manifest.php?date=' . rawurlencode($date), $jars['agent']);
    check('agent: the manifest / chalani page has no live chalani link either', !str_contains($am['body'], 'chalani-live.php?k='), 'HTTP ' . $am['code']);
    $ml = req('GET', $linkUrl, $jars['manager']);
    check('manager: the "Share link" tab is still there', $ml['code'] === 200 && str_contains($ml['body'], 'Share link'));
    check('manager: the link card shows the link when the public link is on', !$pubOn || str_contains($ml['body'], 'chalani-live.php?k='),
        $pubOn ? 'public link on' : 'public link off in this DB - card check skipped');

    echo "\n== 2. payslip.php: payroll's reports.view gate ==\n";
    $slip = '/admin/payslip.php?id=' . $state['pay'];
    $gateOff = Settings::getBool('payslip_reports_gate_on', true) === false;
    if ($gateOff) {
        echo "  NOTE  payslip_reports_gate_on = 0 in this database\n";
    }
    foreach (['counter', 'official', 'agent'] as $role) {
        $r = req('GET', $slip, $jars[$role]);
        check("$role gets 403 on a colleague's salary slip", $r['code'] === 403, 'HTTP ' . $r['code']);
        check("$role does not see the salary person's name", !str_contains($r['body'], 'Fx5 Salaryperson ' . $TAG));
    }
    $r = req('GET', $slip, $jars['manager']);
    check('manager opens the salary slip (200)', $r['code'] === 200, 'HTTP ' . $r['code']);
    check('manager sees the salary person', str_contains($r['body'], 'Fx5 Salaryperson ' . $TAG));
    $p = req('GET', '/admin/payroll.php', $jars['counter']);
    check('counter gets 403 on payroll.php too (same gate)', $p['code'] === 403, 'HTTP ' . $p['code']);
} catch (Throwable $e) {
    check('unexpected exception: ' . $e->getMessage() . ' @ ' . basename($e->getFile()) . ':' . $e->getLine(), false);
} finally {
    foreach (glob(sys_get_temp_dir() . '/shg_fx5r_*_' . getmypid() . '.cookies') ?: [] as $f) { @unlink($f); }
}

echo "\n  $pass passed, $fail failed\n\n";
exit($fail > 0 ? 1 : 0);
