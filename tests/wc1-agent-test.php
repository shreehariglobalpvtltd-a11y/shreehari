<?php
/**
 * =====================================================================
 *  wc1-agent-test.php — agent earnings (AE1), commission preview (AE2),
 *  payout-request history + decided notice (AE3), return-trip leads (AE4).
 *  2 Dec 2026.
 *
 *  Local shari_test only. Throwaway agents, bookings (pnr WC1AG-*), ledger
 *  rows and payout requests are deleted before and after; settings touched
 *  are put back. Pages run in their own process with a fake session (the
 *  runner of tests/crew1-agent-location-test.php). No push, no WhatsApp.
 *
 *     php -c .claude/php-dev.ini tests/wc1-agent-test.php
 * =====================================================================
 */
declare(strict_types=1);
if (PHP_SAPI !== 'cli') { http_response_code(403); exit('CLI only.'); }

/* ---- runner: one page in its own process ---- */
if (($argv[1] ?? '') === '--run') {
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
    $_SESSION[ADMIN_SESSION_KEY] = ['id' => $id, 'username' => 'wc1ag_' . $role, 'full_name' => 'WC1 ' . $role, 'role' => $role,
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
function jsonOf(string $body): array {
    $p = strpos($body, '{');
    return $p === false ? [] : (json_decode(substr($body, $p), true) ?: []);
}

require_once dirname(__DIR__) . '/includes/bootstrap.php';
require_once INCLUDE_PATH . '/agentwallet.php';
require_once INCLUDE_PATH . '/agentreport.php';
require_once INCLUDE_PATH . '/agentearnings.php';
require_once INCLUDE_PATH . '/agentleads.php';
require_once INCLUDE_PATH . '/staffmsg.php';
if (DB_NAME !== 'shari_test') { echo "refusing: not the local shari_test database\n"; exit(2); }
StaffMsg::$pushEnabled = false;

$PASS = 0; $FAIL = 0;
function check(string $l, bool $ok, string $extra = ''): void {
    global $PASS, $FAIL;
    if ($ok) { $PASS++; echo "  \033[32mPASS\033[0m  $l" . ($extra !== '' ? " — $extra" : '') . "\n"; }
    else     { $FAIL++; echo "  \033[31mFAIL\033[0m  $l" . ($extra !== '' ? " — $extra" : '') . "\n"; }
}
function section(string $s): void { echo "-- $s --\n"; }

$ROOT = dirname(__DIR__);
$KEYS = ['agent_earnings_on', 'agent_earn_preview_on', 'agent_payouts_page_on', 'agent_payout_tell_on', 'agent_payout_tell_since',
         'agent_leads_on', 'agent_leads_days', 'motion_countup_on'];
$keep = [];
foreach ($KEYS as $k) {
    $keep[$k] = Database::fetch('SELECT * FROM settings WHERE skey = :k', ['k' => $k]);
}
$setS = static function (string $k, ?string $v, string $type = 'bool'): void {
    Database::run('DELETE FROM settings WHERE skey = :k', ['k' => $k]);
    if ($v !== null) {
        Database::insert('settings', ['skey' => $k, 'svalue' => $v, 'stype' => $type, 'sgroup' => 'agent', 'label' => 'test', 'is_public' => 0]);
    }
    Settings::flush();
};

/* ---- throwaway people + data ---- */
$mk = static function (string $u, string $role, string $name): int {
    Database::run('DELETE FROM admins WHERE username = :u', ['u' => $u]);
    return Database::insert('admins', [
        'username' => $u, 'password_hash' => password_hash('x-' . bin2hex(random_bytes(6)), PASSWORD_DEFAULT),
        'full_name' => $name, 'phone' => '9800000002', 'role' => $role, 'is_active' => 1, 'must_change_pw' => 0,
    ]);
};
$wipeData = static function (): void {
    $ids = array_map('intval', array_column(Database::fetchAll("SELECT id FROM bookings WHERE pnr LIKE 'WC1AG-%'"), 'id'));
    if ($ids) {
        $in = implode(',', $ids);
        Database::run("DELETE FROM booking_passengers WHERE booking_id IN ($in)");
        Database::run("DELETE FROM booking_legs WHERE booking_id IN ($in)");
        Database::run("DELETE FROM agent_ledger WHERE booking_id IN ($in)");
        Database::run("DELETE FROM bookings WHERE id IN ($in)");
    }
    foreach (Database::fetchAll("SELECT id FROM admins WHERE username LIKE 'wc1ag\\_%'") as $a) {
        $aid = (int) $a['id'];
        foreach (Database::fetchAll('SELECT id FROM agent_payout_requests WHERE agent_admin_id = :a', ['a' => $aid]) as $r) {
            Database::run('DELETE FROM automation_log WHERE dedupe_key = :k', ['k' => 'payout_told:' . (int) $r['id']]);
        }
        foreach (Database::fetchAll('SELECT id FROM staff_threads WHERE agent_admin_id = :a', ['a' => $aid]) as $t) {
            Database::run('DELETE FROM staff_thread_reads WHERE thread_id = :t', ['t' => (int) $t['id']]);
            Database::run('DELETE FROM staff_messages WHERE thread_id = :t', ['t' => (int) $t['id']]);
            Database::run('DELETE FROM staff_threads WHERE id = :t', ['t' => (int) $t['id']]);
        }
        Database::run('DELETE FROM agent_payout_requests WHERE agent_admin_id = :a', ['a' => $aid]);
        Database::run('DELETE FROM agent_ledger WHERE agent_admin_id = :a', ['a' => $aid]);
    }
    Database::run("DELETE FROM rate_limits WHERE bucket = 'agent_earn'");
};
$wipeData();
$ag  = $mk('wc1ag_agent', 'agent', 'WC1 Agent One');
$ag2 = $mk('wc1ag_agent2', 'agent', 'WC1 Agent Two');
$ctr = $mk('wc1ag_counter', 'counter', 'WC1 Counter');
$sch = Database::fetch('SELECT s.id, r.from_city, r.to_city FROM schedules s JOIN routes r ON r.id = s.route_id ORDER BY s.id LIMIT 1');

$cleanup = static function () use ($wipeData, $keep): void {
    $wipeData();
    Database::run("DELETE FROM admins WHERE username LIKE 'wc1ag\\_%'");
    foreach ($keep as $k => $row) {
        Database::run('DELETE FROM settings WHERE skey = :k', ['k' => $k]);
        if ($row !== null) { Database::insert('settings', $row); }
    }
    Settings::flush();
};
register_shutdown_function($cleanup);

$n = 0;
$booking = static function (int $seller, string $phone, string $travel, string $status = 'confirmed', int $seats = 1, string $created = '', bool $withReturn = false, string $name = '')
    use (&$n, $sch): int {
    $n++;
    $id = Database::insert('bookings', [
        'pnr' => 'WC1AG-' . $n . '-' . bin2hex(random_bytes(2)), 'status' => $status, 'sold_by_admin_id' => $seller,
        'contact_phone' => $phone, 'contact_email' => 'wc1@example.test', 'total_amount' => 1500 * $seats,
        'currency' => 'INR', 'source' => 'agent', 'created_at' => $created !== '' ? $created : date('Y-m-d H:i:s'),
    ]);
    Database::insert('booking_legs', ['booking_id' => $id, 'schedule_id' => (int) $sch['id'], 'leg_type' => 'outbound', 'travel_date' => $travel,
        'fare_per_seat' => 1500, 'seat_count' => $seats, 'leg_total' => 1500 * $seats]);
    if ($withReturn) {
        Database::insert('booking_legs', ['booking_id' => $id, 'schedule_id' => (int) $sch['id'], 'leg_type' => 'return', 'travel_date' => addDaysISO($travel, 20),
            'fare_per_seat' => 1500, 'seat_count' => $seats, 'leg_total' => 1500 * $seats]);
    }
    if ($name !== '') {
        Database::insert('booking_passengers', ['booking_id' => $id, 'passenger_ref' => 'WC1AG-P' . $id, 'seat_no' => 'L1', 'full_name' => $name, 'is_primary' => 1]);
    }
    return $id;
};
$ledger = static function (int $agent, string $type, float $amt, string $at, string $ref = '', string $account = 'commission', ?int $bid = null): int {
    return Database::insert('agent_ledger', ['agent_admin_id' => $agent, 'booking_id' => $bid, 'account' => $account, 'entry_type' => $type,
        'amount' => $amt, 'note' => 'wc1 test', 'ref' => $ref, 'created_at' => $at]);
};

echo "\n=== wc1 agent: earnings, commission preview, payouts, return leads ===\n\n";
$today = todayISO();
$now   = date('Y-m-d H:i:s');
try {
    section('migration');
    $sql = (string) file_get_contents($ROOT . '/database/upgrade-2026-12-02-agent-earnings.sql');
    $sql = (string) preg_replace('/^--.*$/m', '', $sql);
    $okMig = true; $migErr = '';
    for ($i = 0; $i < 2; $i++) {
        foreach (array_filter(array_map('trim', explode(';', $sql))) as $stmt) {
            try { Database::query($stmt); } catch (Throwable $e) { $okMig = false; $migErr = $e->getMessage(); }
        }
    }
    check('migration runs twice', $okMig, $migErr);
    foreach (['agent_earnings_on', 'agent_earn_preview_on', 'agent_payouts_page_on', 'agent_payout_tell_on', 'agent_leads_on'] as $k) {
        check("  $k ships OFF", str_contains($sql, "('$k'") && preg_match("/\('$k',\s*'0'/", $sql) === 1);
    }
    foreach (array_merge(['agent_earnings_on', 'agent_earn_preview_on', 'agent_payouts_page_on', 'agent_payout_tell_on', 'agent_leads_on', 'agent_payout_tell_since', 'motion_countup_on'], []) as $k) {
        $setS($k, null);
    }
    $setS('agent_leads_days', '7-120', 'string');

    section('helpers');
    check('weekStart: Wed 2 Dec 2026 -> Mon 30 Nov', AgentEarnings::weekStart('2026-12-02') === '2026-11-30');
    check('weekStart: a Monday is itself', AgentEarnings::weekStart('2026-11-30') === '2026-11-30');
    check('lastMonthSpan 31 Mar -> 1..28 Feb', AgentEarnings::lastMonthSpan('2026-03-31') === ['2026-02-01', '2026-02-28']);
    check('lastMonthSpan 2 Dec -> 1..2 Nov', AgentEarnings::lastMonthSpan('2026-12-02') === ['2026-11-01', '2026-11-02']);
    check('change: no fake % when last month was 0', AgentEarnings::change(500, 0) === null && AgentEarnings::change(150, 100) === 50);
    $setS('agent_leads_days', 'garbage', 'string');
    check('leads window: bad input -> 7-120', AgentLeads::window() === [7, 120]);
    $setS('agent_leads_days', '30-5', 'string');
    check('leads window: reversed -> 5-30', AgentLeads::window() === [5, 30]);
    $setS('agent_leads_days', '7-120', 'string');

    section('AE1 earnings = the statement rule');
    $d3 = addDaysISO($today, -3);
    $ledger($ag, 'commission', 400, $now);
    $ledger($ag, 'commission_void', -200, $now);
    $ledger($ag, 'adjustment', -50, $now, 'DISCOUNT WC1AG-X');
    $ledger($ag, 'cash_due', 3000, $now, '', 'cash');
    $ledger($ag, 'commission', 300, $d3 . ' 10:00:00');
    $ledger($ag, 'commission', 999, addDaysISO($today, -40) . ' 10:00:00');
    check('today: commission net of the reversal (cash rows ignored)', abs(AgentEarnings::commissionBetween($ag, $today, $today) - 200) < 0.01);
    check('today: the desk discount from commission, apart', abs(AgentEarnings::discountBetween($ag, $today, $today) - 50) < 0.01);
    $ser = AgentEarnings::series($ag, 14);
    $byD = array_column($ser, null, 'date');
    check('series: 14 days, oldest first, every day present', count($ser) === 14 && $ser[13]['date'] === $today && $ser[0]['date'] === addDaysISO($today, -13));
    check('series: today 200, 3 days ago 300, 40 days ago outside', abs($byD[$today]['commission'] - 200) < 0.01 && abs($byD[$d3]['commission'] - 300) < 0.01
        && abs(array_sum(array_column($ser, 'commission')) - 500) < 0.01);
    $home = AgentReport::home($ag);
    $sum  = AgentEarnings::summary($ag);
    check('month commission == the agent home tile (AgentReport::home)', abs($sum['month']['commission'] - (float) $home['month']['commission']) < 0.01,
        $sum['month']['commission'] . ' vs ' . $home['month']['commission']);
    check('today commission == the home tile', abs($sum['today']['commission'] - (float) $home['today']['commission']) < 0.01);
    // the same on the busiest real agent of this database
    $real = (int) Database::scalar("SELECT agent_admin_id FROM agent_ledger WHERE entry_type IN ('commission','commission_void') GROUP BY agent_admin_id ORDER BY COUNT(*) DESC LIMIT 1", [], 0);
    if ($real > 0) {
        $rh = AgentReport::home($real);
        check('real agent #' . $real . ': month figure matches the home tile', abs(AgentEarnings::summary($real)['month']['commission'] - (float) $rh['month']['commission']) < 0.01);
    }
    $booking($ag, '9811100090', addDaysISO($today, 5), 'confirmed', 2);
    $booking($ag, '9811100091', addDaysISO($today, 5), 'pending', 1);
    $booking($ag, '9811100092', addDaysISO($today, 5), 'cancelled', 3);
    $hc  = AgentWallet::headcount($ag, $today, $today);
    $ser = AgentEarnings::series($ag, 14);
    check('series today: tickets / heads / value = AgentWallet::headcount', $ser[13]['tickets'] === $hc['tickets'] && $ser[13]['heads'] === $hc['heads']
        && abs($ser[13]['sales'] - $hc['sales']) < 0.01 && $hc['tickets'] === 2 && $hc['heads'] === 3);
    check('the card prints nothing while agent_earnings_on = 0', (static function () use ($ag): string {
        $viewId = $ag; $isOwn = true; $q = '';
        ob_start(); include dirname(__DIR__) . '/admin/_ah-card-10-earn.php'; return (string) ob_get_clean();
    })() === '');

    $r = page('admin/agent-earnings.php', [], [], 'agent', $ag);
    check('page off: forwards to the agent home', $r['http'] === 302 && $r['err'] === '', 'http ' . $r['http'] . ' ' . $r['err']);
    $r = page('admin/agent-home.php', [], [], 'agent', $ag);
    check('agent home, switches off: no new cards, no count-up', $r['http'] === 200 && $r['err'] === '' && !str_contains($r['body'], 'id="ahEarn"')
        && !str_contains($r['body'], 'id="ahPayHist"') && !str_contains($r['body'], 'id="ahLeads"') && !str_contains($r['body'], 'data-shm-count')
        && !str_contains($r['body'], '37-motion.js'), $r['err']);
    $setS('agent_earnings_on', '1');
    $setS('motion_countup_on', '1');
    $r = page('admin/agent-home.php', [], [], 'agent', $ag);
    check('agent home, on: the earnings card with the month figure', $r['http'] === 200 && str_contains($r['body'], 'id="ahEarn"')
        && str_contains($r['body'], Security::e(inr($sum['month']['commission']))), $r['err']);
    check('  count-up: data-shm-count + 37-motion.js + the flag', str_contains($r['body'], 'data-shm-count="') && preg_match('#/assets/js/37-motion\.js\?v=\d{8}[a-z]#', $r['body']) === 1
        && str_contains($r['body'], 'window.SHG_MOTION = 1'));
    $r = page('admin/agent-earnings.php', [], [], 'agent', $ag);
    check('earnings page: 200, Nepali first', $r['http'] === 200 && $r['err'] === '' && str_contains($r['body'], 'यो हप्ता · This week'), $r['err']);
    $r2 = page('admin/agent-earnings.php', [], ['agent' => $ag2], 'agent', $ag);
    check('  an agent passing ?agent= still sees only self', $r2['http'] === 200 && !str_contains($r2['body'], 'WC1 Agent Two'));
    $r3 = page('admin/agent-earnings.php', [], ['agent' => $ag], 'superadmin', 1);
    check('  the office (commissions.view + dashboard.view) opens an agent with ?agent=', $r3['http'] === 200 && str_contains($r3['body'], 'WC1 Agent One')
        && str_contains($r3['body'], 'office view'), $r3['err']);

    section('AE2 commission preview (server-side)');
    $r = page('admin/api/agent-earn.php', ['total' => 3000, 'seats' => 2], [], 'agent', $ag);
    check('switch off: 403 off', $r['http'] === 403 && (jsonOf($r['body'])['why'] ?? '') === 'off', $r['body']);
    $setS('agent_earn_preview_on', '1');
    $r = page('admin/api/agent-earn.php', ['total' => 3000, 'seats' => 2], [], 'agent', $ag);
    $j = jsonOf($r['body']);
    $want = AgentWallet::commissionForBooking(3000.0, $ag, 2);
    check('agent: earn = AgentWallet::commissionForBooking (the paying function)', $r['http'] === 200 && ($j['ok'] ?? false) === true
        && abs((float) ($j['data']['earn'] ?? -1) - $want) < 0.01 && str_contains((string) ($j['data']['headline'] ?? ''), '≈'), $r['body']);
    $r = page('admin/api/agent-earn.php', ['total' => 3000, 'seats' => 2, 'desk' => 100000], [], 'agent', $ag);
    $j = jsonOf($r['body']);
    check('desk discount cut is capped at the commission (mg20)', abs((float) ($j['data']['cut'] ?? -1) - $want) < 0.01 && abs((float) ($j['data']['net'] ?? -1)) < 0.01);
    $r = page('admin/api/agent-earn.php', ['total' => 3000, 'seats' => 2], [], 'counter', $ctr);
    check('a counter login: 403 role', $r['http'] === 403 && (jsonOf($r['body'])['why'] ?? '') === 'role');
    $r = page('admin/api/agent-earn.php', [], [], 'agent', $ag);
    check('GET: 405', $r['http'] === 405);
    $js = (string) file_get_contents($ROOT . '/assets/js/agent-earn.js');
    check('agent-earn.js: no ?. / ?? / => (ES5-safe), textContent only', !preg_match('/\?\.|\?\?|=>/', $js) && !str_contains($js, '.innerHTML = d') && str_contains($js, 'textContent'));
    check('agent-earn.js is not on the customer app', !str_contains((string) file_get_contents($ROOT . '/app.template.html'), 'agent-earn.js'));

    section('AE3 payout history + decided notice');
    $setS('agent_payouts_page_on', '1');
    $old = Database::insert('agent_payout_requests', ['agent_admin_id' => $ag, 'amount' => 111, 'status' => 'declined', 'decided_at' => date('Y-m-d H:i:s', time() - 3600),
        'decided_note' => 'old one', 'created_at' => date('Y-m-d H:i:s', time() - 7200)]);
    check('tell: off -> skipped', (AgentEarnings::tellDecided()['skipped'] ?? '') === 'off');
    $setS('agent_payout_tell_on', '1');
    check('tell: first run only stamps the start', (AgentEarnings::tellDecided()['started'] ?? 0) === 1 && Settings::getString('agent_payout_tell_since', '') !== '');
    Database::run("UPDATE settings SET svalue = :v WHERE skey = 'agent_payout_tell_since'", ['v' => date('Y-m-d H:i:s', time() - 60)]);
    Settings::flush();
    $dec = Database::insert('agent_payout_requests', ['agent_admin_id' => $ag, 'amount' => 700, 'status' => 'declined', 'decided_at' => date('Y-m-d H:i:s'),
        'decided_note' => 'KYC बाँकी wc1', 'created_at' => date('Y-m-d H:i:s', time() - 600)]);
    $pl  = $ledger($ag, 'payout', -500, $now, 'SV-WC1-777');
    $paid = Database::insert('agent_payout_requests', ['agent_admin_id' => $ag, 'amount' => 500, 'status' => 'paid', 'decided_at' => date('Y-m-d H:i:s'),
        'ledger_id' => $pl, 'created_at' => date('Y-m-d H:i:s', time() - 900)]);
    $open = Database::insert('agent_payout_requests', ['agent_admin_id' => $ag, 'amount' => 300, 'status' => 'open']);
    $other = Database::insert('agent_payout_requests', ['agent_admin_id' => $ag2, 'amount' => 4242, 'status' => 'open']);
    $t1 = AgentEarnings::tellDecided();
    check('tell: the 2 new decisions, not the old one, not the open one', ($t1['told'] ?? -1) === 2, json_encode($t1));
    $msgs = array_column(Database::fetchAll("SELECT m.body FROM staff_messages m JOIN staff_threads t ON t.id = m.thread_id WHERE t.agent_admin_id = :a AND t.kind = 'payout'", ['a' => $ag]), 'body');
    $all  = implode("\n", $msgs);
    check('  declined: Nepali first with the reason', str_contains($all, 'अस्वीकृत · Declined') && str_contains($all, 'KYC बाँकी wc1'));
    check('  paid: with the voucher', str_contains($all, 'भुक्तानी भयो · Paid') && str_contains($all, 'SV-WC1-777'));
    check('  the old decision was never announced', !str_contains($all, 'old one'));
    check('tell again: nothing twice', (AgentEarnings::tellDecided()['told'] ?? -1) === 0);
    check('  no money row written by the notice', (int) Database::scalar('SELECT COUNT(*) FROM agent_ledger WHERE agent_admin_id = :a', ['a' => $ag]) === 7
        && (string) Database::scalar('SELECT status FROM agent_payout_requests WHERE id = :i', ['i' => $open], '') === 'open');
    $r = page('admin/agent-payouts.php', [], [], 'agent', $ag);
    check('payouts page: own history with chips, reason and voucher', $r['http'] === 200 && $r['err'] === '' && str_contains($r['body'], 'KYC बाँकी wc1')
        && str_contains($r['body'], 'SV-WC1-777') && str_contains($r['body'], '⏳ माग गरियो'), $r['err']);
    check('  never another agent\'s request', !str_contains($r['body'], '4,242'));
    $r = page('admin/agent-home.php', [], [], 'agent', $ag);
    check('home card: the latest request + its state', str_contains($r['body'], 'id="ahPayHist"') && str_contains($r['body'], Security::e(inr(300))));

    section('AE4 return-trip leads (own customers only)');
    $d10 = addDaysISO($today, -10);
    $ramId = $booking($ag, '9811100001', $d10, 'confirmed', 2, '', false, 'Ram Test');        // a lead
    $booking($ag, '9811100002', $d10, 'completed', 1, '', false, 'Booked Back');
    $booking($ag2, '9811100002', addDaysISO($today, -2), 'confirmed', 1);                     // ... booked back with someone else
    $booking($ag, '9811100003', $d10, 'confirmed', 1, '', true, 'Has Return');                // a return leg on the ticket
    $booking($ag, '9811100004', addDaysISO($today, -200), 'confirmed', 1, '', false, 'Too Old');
    $booking($ag, '9811100005', $d10, 'cancelled', 1, '', false, 'Cancelled');
    $booking($ag2, '9811100006', $d10, 'confirmed', 1, '', false, 'Other Agents Man');         // agent 2's customer
    $leads  = AgentLeads::returnLeads($ag);
    $phones = array_column($leads, 'phone');
    check('only the one-way, not-yet-back customer', in_array('9811100001', $phones, true) && !array_intersect(['9811100002', '9811100003', '9811100004', '9811100005', '9811100006'], $phones),
        implode(',', $phones));
    $L = $leads[array_search('9811100001', $phones, true)];
    check('  name, days, seats, route', $L['name'] === 'Ram Test' && $L['days'] === 10 && $L['seats'] === 2 && $L['from'] === (string) $sch['from_city']);
    check('  book again = SmartBook ?cphone=&cname=', AgentLeads::bookAgainUrl($L['phone'], $L['name']) === '/admin/smartbook.php?cphone=9811100001&cname=Ram+Test');
    // Review fix: a bare 10-digit number with no country hint must NOT become +91 (India and Nepal share 9x mobiles).
    check('  unknown country: no WhatsApp link (never a silent +91)', AgentLeads::waLink($L, 'WC1 Agent One') === '' && AgentLeads::waCountry($L) === '');
    check('  booking stamp 91 -> +91', str_starts_with(AgentLeads::waLink(['cc' => '91'] + $L, 'x'), 'https://wa.me/919811100001?text='));
    check('  booking stamp +977 -> +977', str_starts_with(AgentLeads::waLink(['cc' => '+977'] + $L, 'x'), 'https://wa.me/9779811100001?text='));
    check('  full 12-digit +91 number needs no hint', AgentLeads::waCountry(['phone' => '+91 98111 00001', 'cc' => '', 'idType' => ''] + $L) === '91');
    Database::run("UPDATE bookings SET id_type = 'Nepali Citizenship' WHERE id = :i", ['i' => $ramId]);
    $L = array_values(array_filter(AgentLeads::returnLeads($ag), static fn ($x) => $x['phone'] === '9811100001'))[0] ?? $L;
    $wa = AgentLeads::waLink($L, 'WC1 Agent One');
    check('  Nepali citizenship ID (no stamp) -> +977 with Nepali text', $L['idType'] === 'Nepali Citizenship'
        && str_starts_with($wa, 'https://wa.me/9779811100001?text=') && str_contains(rawurldecode($wa), 'फर्कने'), $wa);
    check('agent 2 never sees agent 1\'s customer', !in_array('9811100001', array_column(AgentLeads::returnLeads($ag2), 'phone'), true));
    $r = page('admin/agent-leads.php', [], [], 'agent', $ag);
    check('leads page off: forwards', $r['http'] === 302);
    $setS('agent_leads_on', '1');
    $r = page('admin/agent-leads.php', [], [], 'agent', $ag);
    check('leads page: own lead with call / WhatsApp / book again', $r['http'] === 200 && $r['err'] === '' && str_contains($r['body'], 'Ram Test')
        && str_contains($r['body'], 'tel:9811100001') && str_contains($r['body'], 'फेरि काट्नुहोस्') && !str_contains($r['body'], 'Other Agents Man'), $r['err']);
    check('  WhatsApp button names the dial code it opens', str_contains($r['body'], 'wa.me/9779811100001') && str_contains($r['body'], '💬 WhatsApp +977'));
    $r = page('admin/agent-leads.php', [], ['agent' => $ag], 'agent', $ag2);
    check('  agent 2 with ?agent=<agent 1>: still only self', $r['http'] === 200 && !str_contains($r['body'], 'Ram Test'));
    $r = page('admin/agent-home.php', [], [], 'agent', $ag);
    check('home card: "N जना फर्कन बाँकी"', str_contains($r['body'], 'id="ahLeads"') && str_contains($r['body'], 'जना फर्कन बाँकी'));
} finally {
    $cleanup();
}

echo "\n" . ($FAIL === 0 ? "\033[32mALL PASSED\033[0m" : "\033[31mFAILED: $FAIL\033[0m") . " ($PASS passed)\n";
exit($FAIL === 0 ? 0 : 1);
