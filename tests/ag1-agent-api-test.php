<?php
/**
 * =====================================================================
 *  ag1-agent-api-test.php - /api/v2 Part 3 (agent / counter staff app) over real HTTP.
 *  3 Dec 2026, Session A Part 3.
 *
 *  Against the dev server of this tree (argv[1], else SHG_V2_BASE, else APP_URL) on a
 *  *test* database only. Staff sign in with bearer tokens minted here (ApiTokens::issue).
 *  WhatsApp is forced to click_to_chat and the office notes off: nothing is sent anywhere.
 *  Every setting it touches is put back, and every row it made is removed (also from a
 *  shutdown function); audit_logs rows are kept (an audit trail is never deleted).
 *
 *    a  switches OFF = 404 API_OFF (agent, counter, offline), ON = envelopes
 *    b  an agent never reads another agent's wallet / ledger / commission (403),
 *       sales (passenger list = own only) or ticket (typed PNR at the gate = 403)
 *    c  Quick Ticket sell: Idempotency-Key required, a replay = ONE booking,
 *       chosen seats sold as chosen, a seat held by someone else = SEAT_TAKEN,
 *       counter without agent_code = 422, sale ledger rows audited (agent.ledger_v2)
 *    d  deposit + payout requests: pending / open rows only, no ledger change, audited
 *    e  offline: same uuid twice = one booking, a paid / online item refused + not stored,
 *       offline_queue_on OFF = FEATURE_OFF
 *    f  scan: verdict audited, board once, again = SCAN_REFUSED already, signed code
 *       of another agent's sale works
 *    g  counter shift open / close (signed), audits; KYC + card + commission + quickbot
 *
 *     php -c .claude/php-dev.ini -d extension=php_sodium.dll tests/ag1-agent-api-test.php [base-url]
 * =====================================================================
 */
declare(strict_types=1);
if (PHP_SAPI !== 'cli') { http_response_code(403); exit('CLI only.'); }

require_once dirname(__DIR__) . '/includes/bootstrap.php';
if (!defined('DB_NAME') || !str_contains((string) DB_NAME, 'test') || (defined('APP_ENV') && APP_ENV === 'production')) {
    echo "  SKIP  not a test database\n0 passed, 0 failed\n";
    exit(0);
}
$BASE = rtrim($argv[1] ?? (getenv('SHG_V2_BASE') ?: APP_URL), '/');
require_once INCLUDE_PATH . '/apiv2.php';
require_once INCLUDE_PATH . '/apitokens.php';
require_once INCLUDE_PATH . '/quickticket.php';
require_once INCLUDE_PATH . '/ticket.php';
require_once INCLUDE_PATH . '/offlinequeue.php';

$PASS = 0; $FAIL = 0;
function check(string $l, bool $ok, string $extra = ''): void {
    global $PASS, $FAIL;
    if ($ok) { $PASS++; echo "  \033[32mPASS\033[0m  $l\n"; }
    else     { $FAIL++; echo "  \033[31mFAIL\033[0m  $l" . ($extra !== '' ? ' — ' . mb_substr($extra, 0, 600) : '') . "\n"; }
}
function section(string $s): void { echo "-- $s --\n"; }

/** @return array{0:int,1:string,2:?array} */
function v2(string $method, string $path, ?array $body = null, ?string $token = null, array $hdr = []): array {
    global $BASE;
    $ch = curl_init($BASE . '/api/v2' . $path);
    $h = array_merge(['Accept: application/json', 'X-SHG-Device: ag1-test-device'], $hdr);
    if ($token !== null) { $h[] = 'Authorization: Bearer ' . $token; }
    $opt = [CURLOPT_RETURNTRANSFER => true, CURLOPT_TIMEOUT => 90, CURLOPT_NOPROXY => '*', CURLOPT_CUSTOMREQUEST => $method, CURLOPT_FOLLOWLOCATION => false];
    if ($body !== null) { $opt[CURLOPT_POSTFIELDS] = json_encode($body); $h[] = 'Content-Type: application/json'; }
    $opt[CURLOPT_HTTPHEADER] = $h;
    curl_setopt_array($ch, $opt);
    $raw = (string) curl_exec($ch);
    $code = (int) curl_getinfo($ch, CURLINFO_HTTP_CODE);
    curl_close($ch);
    return [$code, $raw, json_decode($raw, true)];
}
/** A multipart/form-data POST (curl sends one for an array body), e.g. a deposit with a proof file. @return array{0:int,1:string,2:?array} */
function v2form(string $path, array $fields, ?string $token, array $hdr = []): array {
    global $BASE;
    $ch = curl_init($BASE . '/api/v2' . $path);
    $h = array_merge(['Accept: application/json', 'X-SHG-Device: ag1-test-device'], $hdr);
    if ($token !== null) { $h[] = 'Authorization: Bearer ' . $token; }
    curl_setopt_array($ch, [CURLOPT_RETURNTRANSFER => true, CURLOPT_TIMEOUT => 90, CURLOPT_NOPROXY => '*', CURLOPT_POST => true,
        CURLOPT_POSTFIELDS => $fields, CURLOPT_HTTPHEADER => $h, CURLOPT_FOLLOWLOCATION => false]);
    $raw = (string) curl_exec($ch);
    $code = (int) curl_getinfo($ch, CURLINFO_HTTP_CODE);
    curl_close($ch);
    return [$code, $raw, json_decode($raw, true)];
}
function err(?array $j): string { return (string) ($j['error']['code'] ?? ''); }
function idem(): array { return ['Idempotency-Key: ag1-' . bin2hex(random_bytes(8))]; }
function setS(string $k, string $v): void { Settings::set($k, $v, 'bool', 'general', false); Settings::flush(); }
function setStr(string $k, string $v): void { Settings::set($k, $v, 'string', 'general', false); Settings::flush(); }
function clearLimits(): void { Database::run("DELETE FROM rate_limits WHERE bucket LIKE 'v2\\_%'"); }
function uuid4(): string {
    $b = random_bytes(16);
    $b[6] = chr((ord($b[6]) & 0x0f) | 0x40);
    $b[8] = chr((ord($b[8]) & 0x3f) | 0x80);
    return vsprintf('%s%s-%s-%s-%s-%s%s%s', str_split(bin2hex($b), 4));
}
function audited(string $action, string $entity): bool {
    return Database::exists('SELECT 1 FROM audit_logs WHERE action = :a AND entity_id = :e', ['a' => $action, 'e' => $entity]);
}

/* ---------------- settings saved / restored ---------------- */
$KEYS = ['api_v2_on', 'api_v2_auth_on', 'api_v2_agent_on', 'api_v2_offline_on', 'offline_queue_on', 'whatsapp_driver', 'whatsapp_notify_admin',
         'counter_shift_on', 'counter_shift_notify', 'agent_payout_verify_required', 'agent_payout_min', 'fraud_scan_whatsapp', 'ap_deposit_legacy_on'];
$saved = [];
foreach ($KEYS as $k) { $saved[$k] = Database::fetch('SELECT svalue, stype, sgroup FROM settings WHERE skey = :k', ['k' => $k]); }
$restored = false;
$restore = static function () use (&$saved, &$restored): void {
    if ($restored) { return; }
    $restored = true;
    foreach ($saved as $k => $row) {
        if ($row === null) {
            Database::run('DELETE FROM settings WHERE skey = :k', ['k' => $k]);
        } else {
            Database::run('UPDATE settings SET svalue = :v, stype = :t, sgroup = :g WHERE skey = :k',
                ['v' => $row['svalue'], 't' => $row['stype'], 'g' => $row['sgroup'], 'k' => $k]);
        }
    }
    Settings::flush();
};

const USERS = ['ag1_agent_a' => ['agent', '9812300081'], 'ag1_agent_b' => ['agent', '9812300082'], 'ag1_counter' => ['counter', '9812300083']];
$heldLocks = [];   // [sid, seats, token]
$maxNote = (int) Database::scalar('SELECT COALESCE(MAX(id), 0) FROM notifications', [], 0);   // bells this run rings (gate scans, deposits)
$cleanup = static function () use (&$heldLocks, $maxNote): void {
    foreach ($heldLocks as [$sid, $seats, $tok]) {
        try { Database::run('DELETE FROM seat_locks WHERE schedule_id = :s AND lock_token = :t', ['s' => $sid, 't' => $tok]); } catch (Throwable $e) {}
    }
    try { Database::run("DELETE FROM notifications WHERE id > :m AND audience = 'admin'", ['m' => $maxNote]); } catch (Throwable $e) {}
    $ids = array_map('intval', array_column(Database::fetchAll(
        "SELECT id FROM admins WHERE username IN ('" . implode("','", array_keys(USERS)) . "')"), 'id'));
    if ($ids === []) { return; }
    $in = implode(',', $ids);
    $bids = array_map('intval', array_column(Database::fetchAll(
        "SELECT id FROM bookings WHERE sold_by_admin_id IN ($in) OR booked_by_admin_id IN ($in)"), 'id'));
    if ($bids !== []) {
        $bin = implode(',', $bids);
        /* give the berths back the way a cancel does: booking_seats gone AND schedules.seats_booked
           + the cabin gender locks recomputed (a bare DELETE left phantom booked seats behind) */
        foreach ($bids as $bid) {
            try { Seats::releaseBooking($bid); } catch (Throwable $e) { echo "  cleanup seats #$bid: " . $e->getMessage() . "\n"; }
        }
        foreach (Database::fetchAll("SELECT TABLE_NAME FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND COLUMN_NAME = 'booking_id' AND TABLE_NAME <> 'audit_logs'") as $t) {
            try { Database::run('DELETE FROM `' . $t['TABLE_NAME'] . "` WHERE booking_id IN ($bin)"); } catch (Throwable $e) {}
        }
        Database::run("DELETE FROM bookings WHERE id IN ($bin)");
    }
    foreach ([
        "DELETE FROM offline_requests WHERE admin_id IN ($in)",
        "DELETE FROM agent_ledger WHERE agent_admin_id IN ($in)",
        "DELETE FROM agent_payout_requests WHERE agent_admin_id IN ($in)",
        "DELETE FROM agent_deposits WHERE agent_admin_id IN ($in)",
        "DELETE FROM ap_deposit_requests WHERE admin_id IN ($in)",
        "DELETE FROM counter_shift_expenses WHERE shift_id IN (SELECT id FROM counter_shifts WHERE admin_id IN ($in))",
        "DELETE FROM counter_shifts WHERE admin_id IN ($in)",
        "DELETE FROM api_tokens WHERE subject_kind = 'staff' AND subject_id IN ($in)",
        "DELETE FROM agent_profiles WHERE admin_id IN ($in)",
        "DELETE FROM ap_members WHERE admin_id IN ($in)",
    ] as $sql) {
        try { Database::run($sql); } catch (Throwable $e) {}
    }
    foreach ($ids as $i) {
        try { Database::run('DELETE FROM api_idempotency WHERE subject_key = :s', ['s' => 'staff:' . $i]); } catch (Throwable $e) {}
        try { Database::run('DELETE FROM counter_day_close WHERE desk_key = :k', ['k' => 'AG:' . $i]); } catch (Throwable $e) {}
    }
    Database::run("DELETE FROM admins WHERE id IN ($in)");
};
register_shutdown_function(static function () use ($restore, $cleanup): void {
    try { $cleanup(); } catch (Throwable $e) { echo "  cleanup: " . $e->getMessage() . "\n"; }
    $restore();
});
set_exception_handler(static function (Throwable $e): void {
    echo "\n  UNCAUGHT " . get_class($e) . ': ' . $e->getMessage() . "\n" . $e->getTraceAsString() . "\n\nFAILED: 1 (uncaught)\n";
    exit(1);
});

echo "\n=== ag1 API v2 Part 3 (agent / counter) over HTTP ($BASE) ===\n\n";
$cleanup();
clearLimits();
try {
    [$c] = v2('GET', '/health');
    if ($c === 0) { echo "  dev server not reachable at $BASE\n"; exit(1); }

    /* no message may leave this machine */
    setStr('whatsapp_driver', 'click_to_chat');
    setS('whatsapp_notify_admin', '0');
    setS('counter_shift_notify', '0');
    setS('fraud_scan_whatsapp', '0');
    setS('agent_payout_verify_required', '0');
    setStr('agent_payout_min', '0');
    setS('ap_deposit_legacy_on', '0');

    setS('api_v2_on', '1');
    setS('api_v2_auth_on', '1');
    $id = []; $tok = [];
    foreach (USERS as $u => [$role, $phone]) {
        $id[$u] = (int) Database::insert('admins', ['username' => $u, 'password_hash' => password_hash(bin2hex(random_bytes(8)), PASSWORD_DEFAULT),
            'full_name' => ucwords(str_replace('_', ' ', $u)), 'role' => $role, 'phone' => '+977 ' . $phone, 'is_active' => 1, 'must_change_pw' => 0]);
        $tok[$u] = (string) ApiTokens::issue('staff', $id[$u], $role, 0, 'staff')['access_token'];
    }
    [$A, $B, $C] = [$tok['ag1_agent_a'], $tok['ag1_agent_b'], $tok['ag1_counter']];

    /* ---------------- a: switches ---------------- */
    section('a: api_v2_agent_on / api_v2_offline_on OFF = 404 API_OFF');
    setS('api_v2_agent_on', '0'); setS('api_v2_offline_on', '0');
    foreach (['GET /agent/wallet', 'POST /agent/quick-ticket/sell', 'POST /agent/scan', 'GET /counter/shift', 'POST /counter/shift/open', 'POST /offline/sync', 'GET /offline/requests'] as $rk) {
        [$m, $p] = explode(' ', $rk);
        [$c, , $j] = v2($m, $p, $m === 'POST' ? [] : null, $A, $m === 'POST' ? idem() : []);
        check("OFF: $rk -> 404 API_OFF", $c === 404 && err($j) === 'API_OFF', "$c " . json_encode($j));
    }
    setS('api_v2_agent_on', '1');
    [$c, , $j] = v2('POST', '/offline/sync', ['items' => []], $A);
    check('agent ON, offline still OFF: /offline/sync -> 404 API_OFF', $c === 404 && err($j) === 'API_OFF', "$c " . json_encode($j));
    [$c, , $j] = v2('GET', '/agent/wallet', null, $A);
    check('ON: GET /agent/wallet 200 envelope', $c === 200 && ($j['ok'] ?? null) === true && ($j['data']['agent_id'] ?? 0) === $id['ag1_agent_a'], "$c " . json_encode($j));
    [$c, , $j] = v2('GET', '/agent/wallet');
    check('no sign-in -> 401 AUTH_REQUIRED', $c === 401 && err($j) === 'AUTH_REQUIRED', "$c " . json_encode($j));

    /* ---------------- c: Quick Ticket ---------------- */
    section('c: Quick Ticket plan / sell');
    $date = date('Y-m-d', strtotime('+3 day'));
    [$c, , $j] = v2('POST', '/agent/quick-ticket/plan', ['direction' => 'toNepal', 'date' => $date, 'seats' => 4], $A);
    $plan = $j['data']['plan'] ?? [];
    check('plan 200 with a bus and 4 seats', $c === 200 && (int) ($plan['scheduleId'] ?? 0) > 0 && count((array) ($plan['seats'] ?? [])) === 4, "$c " . json_encode($j));
    $sid = (int) ($plan['scheduleId'] ?? 0);
    $four = array_map('strval', (array) ($plan['seats'] ?? []));

    $sellBody = ['direction' => 'toNepal', 'date' => $date, 'seats' => 1, 'name' => 'Ram Test', 'phone' => '9812300091', 'country' => 'NP', 'pay' => 'cash'];
    [$c, , $j] = v2('POST', '/agent/quick-ticket/sell', $sellBody, $A);
    check('sell without Idempotency-Key -> 400 IDEMPOTENCY_KEY_REQUIRED', $c === 400 && err($j) === 'IDEMPOTENCY_KEY_REQUIRED', "$c " . json_encode($j));
    $key = idem();
    [$c, , $j1] = v2('POST', '/agent/quick-ticket/sell', $sellBody, $A, $key);
    $pnrA1 = (string) ($j1['data']['pnr'] ?? '');
    check('agent A sells 1 seat (200, a PNR)', $c === 200 && $pnrA1 !== '', "$c " . json_encode($j1));
    [$c, , $j2] = v2('POST', '/agent/quick-ticket/sell', $sellBody, $A, $key);
    check('same Idempotency-Key again -> the same PNR', $c === 200 && ($j2['data']['pnr'] ?? '') === $pnrA1, "$c " . json_encode($j2));
    check('… and ONE booking only', (int) Database::scalar('SELECT COUNT(*) FROM bookings WHERE sold_by_admin_id = :a', ['a' => $id['ag1_agent_a']], 0) === 1);
    $bidA1 = (int) ($j1['data']['booking_id'] ?? 0);
    $ledgerRows = (int) Database::scalar('SELECT COUNT(*) FROM agent_ledger WHERE booking_id = :b', ['b' => $bidA1], 0);
    check('the agent sale wrote wallet rows (' . $ledgerRows . ') and they are in audit_logs (agent.ledger_v2)',
        $ledgerRows > 0 && audited('agent.ledger_v2', $pnrA1));

    /* chosen seats: the last two of the planned four */
    $want = array_slice($four, 2, 2);
    [$c, , $j] = v2('POST', '/agent/quick-ticket/sell', ['schedule_id' => $sid, 'seat_numbers' => $want, 'name' => 'Sita Test', 'phone' => '9812300092',
        'country' => 'NP', 'pay' => 'cash', 'boarding' => (string) ($plan['boarding'] ?? '')], $B, idem());
    $sold = (array) ($j['data']['seats'] ?? []);
    sort($sold); $w2 = $want; sort($w2);
    $pnrB1 = (string) ($j['data']['pnr'] ?? '');
    check('agent B sells CHOSEN seats ' . implode(',', $want) . ' -> sold exactly those', $c === 200 && $sold === $w2 && ($j['data']['seats_as_chosen'] ?? null) === true, "$c " . json_encode($j));
    check('no seat hold left behind for the chosen seats', !Database::exists('SELECT 1 FROM seat_locks WHERE schedule_id = :s AND seat_no IN (:a, :b)',
        ['s' => $sid, 'a' => $want[0] ?? '-', 'b' => $want[1] ?? '-']));

    /* review fix: QuickTicket::sell() with exactSeats never re-picks - a plan on other berths sells nothing */
    $staffA = (array) Database::fetch('SELECT * FROM admins WHERE id = :i', ['i' => $id['ag1_agent_a']]);
    $before = (int) Database::scalar('SELECT COUNT(*) FROM bookings WHERE sold_by_admin_id = :a', ['a' => $id['ag1_agent_a']], 0);
    $gone = $want[0] ?? 'L1';   // agent B owns it now: the plan cannot give it
    $exactIn = ['direction' => 'toNepal', 'date' => $date, 'seats' => 1, 'prefer' => [$gone], 'name' => 'Exact Test', 'phone' => '9812300097',
        'country' => 'NP', 'pay' => 'cash', 'agentCode' => '', 'exactSeats' => ['scheduleId' => $sid, 'seats' => [$gone]]];
    $thrown = '';
    try { QuickTicket::sell($exactIn, $staffA); } catch (QuickTicketPlanChanged $e) { $thrown = 'plan'; } catch (Throwable $e) { $thrown = get_class($e) . ': ' . $e->getMessage(); }
    check("sell() with exactSeats [$gone] (already sold) -> QuickTicketPlanChanged, no re-pick", $thrown === 'plan', $thrown);
    $thrown = '';
    $otherBus = ['scheduleId' => $sid + 999999, 'seats' => [array_values(array_diff($four, $want))[0] ?? 'L1']];
    try { QuickTicket::sell(array_merge($exactIn, ['prefer' => [], 'exactSeats' => $otherBus]), $staffA); }
    catch (QuickTicketPlanChanged $e) { $thrown = 'plan'; } catch (Throwable $e) { $thrown = get_class($e) . ': ' . $e->getMessage(); }
    check('sell() with exactSeats on another bus -> QuickTicketPlanChanged', $thrown === 'plan', $thrown);
    check('… neither call sold anything', (int) Database::scalar('SELECT COUNT(*) FROM bookings WHERE sold_by_admin_id = :a', ['a' => $id['ag1_agent_a']], 0) === $before);

    /* a seat someone else holds */
    $other = bin2hex(random_bytes(24));
    $free = array_values(array_diff($four, $want, (array) ($j1['data']['seats'] ?? [])));
    $hold = $free[0] ?? 'L1';
    $lk = Seats::lock($sid, [$hold], $other, false, Seats::effectiveCoach(Seats::scheduleById($sid)) === 'sleeper' ? 'sharing' : null);
    $heldLocks[] = [$sid, [$hold], $other];
    [$c, , $j] = v2('POST', '/agent/quick-ticket/sell', ['schedule_id' => $sid, 'seat_numbers' => [$hold], 'name' => 'Hari Test', 'phone' => '9812300093',
        'country' => 'NP', 'pay' => 'cash'], $B, idem());
    check("a seat held by another desk ($hold) -> 409 SEAT_TAKEN", ($lk['locked'] ?? []) !== [] && $c === 409 && err($j) === 'SEAT_TAKEN', "$c " . json_encode($j));
    Database::run('DELETE FROM seat_locks WHERE schedule_id = :s AND lock_token = :t', ['s' => $sid, 't' => $other]);

    [$c, , $j] = v2('POST', '/agent/quick-ticket/sell', $sellBody, $C, idem());
    check('counter sale without agent_code -> 422 VALIDATION fields.agent_code', $c === 422 && err($j) === 'VALIDATION' && isset($j['error']['fields']['agent_code']), "$c " . json_encode($j));
    [$c, , $j] = v2('POST', '/agent/quick-ticket/sell', array_merge($sellBody, ['pay' => 'bitcoin']), $A, idem());
    check('unknown pay -> 422 VALIDATION', $c === 422 && err($j) === 'VALIDATION', "$c " . json_encode($j));

    /* ---------------- b: own data only ---------------- */
    section('b: an agent sees only its own wallet, sales and tickets');
    foreach (['/agent/wallet', '/agent/wallet/ledger', '/agent/commission'] as $p) {
        [$c, , $j] = v2('GET', $p . '?agent_id=' . $id['ag1_agent_b'], null, $A);
        check("agent A asks $p?agent_id=B -> 403 FORBIDDEN", $c === 403 && err($j) === 'FORBIDDEN', "$c " . json_encode($j));
    }
    [$c, , $j] = v2('GET', '/agent/wallet?agent_id=' . $id['ag1_agent_a'], null, $C);
    check('a counter (no commissions.view) asking for agent A\'s wallet -> 403', $c === 403 && err($j) === 'FORBIDDEN', "$c " . json_encode($j));
    [$c, , $j] = v2('GET', '/agent/passengers?schedule_id=' . $sid, null, $A);
    $pnrs = [];
    foreach ((array) ($j['data']['buses'] ?? []) as $bus) { foreach ((array) $bus['passengers'] as $p) { $pnrs[] = $p['pnr']; } }
    check('agent A passenger list: own_sales_only, has A\'s PNR, never B\'s', $c === 200 && ($j['data']['own_sales_only'] ?? null) === true
        && in_array($pnrA1, $pnrs, true) && !in_array($pnrB1, $pnrs, true), "$c " . json_encode($pnrs));
    [$c, , $j] = v2('GET', '/agent/passengers?schedule_id=' . $sid, null, $C);
    $cp = [];
    foreach ((array) ($j['data']['buses'] ?? []) as $bus) { foreach ((array) $bus['passengers'] as $p) { $cp[] = $p['pnr']; } }
    check('counter passenger list: the whole bus (both PNRs)', $c === 200 && ($j['data']['own_sales_only'] ?? null) === false
        && in_array($pnrA1, $cp, true) && in_array($pnrB1, $cp, true), "$c " . json_encode($cp));
    [$c, , $j] = v2('POST', '/agent/scan', ['pnr' => $pnrB1], $A);
    check('agent A types agent B\'s PNR at the gate -> 403 (no verdict)', $c === 403 && err($j) === 'FORBIDDEN', "$c " . json_encode($j));
    [$c, , $j] = v2('GET', '/agent/wallet/ledger?limit=1', null, $A);
    $ent = (array) ($j['data']['entries'] ?? []);
    $own = $ent === [] || (int) Database::scalar('SELECT agent_admin_id FROM agent_ledger WHERE id = :i', ['i' => (int) $ent[0]['id']], 0) === $id['ag1_agent_a'];
    check('own ledger, keyset page of 1', $c === 200 && count($ent) <= 1 && $own, "$c " . json_encode($j));

    /* ---------------- d: deposit + payout requests ---------------- */
    section('d: deposit / payout = request rows only');
    Database::insert('agent_ledger', ['agent_admin_id' => $id['ag1_agent_a'], 'account' => 'commission', 'entry_type' => 'adjustment',
        'amount' => 500, 'note' => 'ag1 test seed', 'ref' => 'AG1-TEST', 'created_by' => $id['ag1_agent_a']]);
    $ledgerBefore = (int) Database::scalar('SELECT COUNT(*) FROM agent_ledger WHERE agent_admin_id = :a', ['a' => $id['ag1_agent_a']], 0);
    $utr = '7' . str_pad((string) random_int(0, 99999999999), 11, '3', STR_PAD_LEFT);
    [$c, , $j] = v2('POST', '/agent/deposits', ['amount' => 1200, 'utr' => $utr, 'note' => 'ag1 test'], $A);
    check('deposit without Idempotency-Key -> 400', $c === 400 && err($j) === 'IDEMPOTENCY_KEY_REQUIRED', "$c " . json_encode($j));
    [$c, , $j] = v2('POST', '/agent/deposits', ['amount' => 1200, 'utr' => $utr, 'note' => 'ag1 test'], $A, idem());
    $did = (int) ($j['data']['id'] ?? 0);
    $drow = $did > 0 ? Database::fetch('SELECT * FROM agent_deposits WHERE id = :i', ['i' => $did]) : null;
    check('deposit request -> one agent_deposits row, status pending', $c === 200 && $drow !== null && $drow['status'] === 'pending'
        && (int) $drow['agent_admin_id'] === $id['ag1_agent_a'], "$c " . json_encode($j));
    check('deposit audited (agent.deposit_reported)', audited('agent.deposit_reported', (string) $id['ag1_agent_a']));
    [$c, , $j] = v2('POST', '/agent/deposits', ['amount' => 10, 'utr' => $utr], $A, idem());
    check('same UTR again -> 422 REQUEST_REFUSED', $c === 422 && err($j) === 'REQUEST_REFUSED', "$c " . json_encode($j));
    [$c, , $j] = v2('POST', '/agent/deposits', ['amount' => 10, 'utr' => '1234567890X', 'purpose' => 'security'], $A, idem());
    check('a security deposit -> 422 REQUEST_REFUSED (the office records it)', $c === 422 && err($j) === 'REQUEST_REFUSED', "$c " . json_encode($j));

    [$c, , $j] = v2('POST', '/agent/payouts', ['amount' => 100000], $A, idem());
    check('payout above what is available -> 422 REQUEST_REFUSED', $c === 422 && err($j) === 'REQUEST_REFUSED', "$c " . json_encode($j));
    [$c, , $j] = v2('POST', '/agent/payouts', ['amount' => 200, 'note' => 'ag1 test'], $A, idem());
    $rid = (int) ($j['data']['id'] ?? 0);
    $prow = $rid > 0 ? Database::fetch('SELECT * FROM agent_payout_requests WHERE id = :i', ['i' => $rid]) : null;
    check('payout request -> one agent_payout_requests row, status open, 200.00', $c === 200 && $prow !== null && $prow['status'] === 'open'
        && abs((float) $prow['amount'] - 200) < 0.01, "$c " . json_encode($j));
    check('payout audited (agent.payout_request)', audited('agent.payout_request', (string) $id['ag1_agent_a']));
    [$c, , $j] = v2('POST', '/agent/payouts', ['amount' => 50], $A, idem());
    check('a second payout while one is open -> 422 REQUEST_REFUSED', $c === 422 && err($j) === 'REQUEST_REFUSED', "$c " . json_encode($j));
    check('no ledger row was written by the deposit / payout requests',
        (int) Database::scalar('SELECT COUNT(*) FROM agent_ledger WHERE agent_admin_id = :a', ['a' => $id['ag1_agent_a']], 0) === $ledgerBefore);
    [$c, , $j] = v2('GET', '/agent/wallet', null, $A);
    check('wallet: commission due 500 + the sale\'s, 1 open payout, 1 pending deposit', $c === 200 && ($j['data']['commission_due'] ?? 0) >= 500
        && count(array_filter((array) ($j['data']['payout_requests'] ?? []), static fn($r) => $r['status'] === 'open')) === 1
        && count((array) ($j['data']['deposits'] ?? [])) === 1, "$c " . json_encode($j['data'] ?? $j));

    /* review fix: a multipart deposit (the proof-upload shape) is idempotent on its form fields + files,
       not on the empty php://input - another deposit under the same key is refused, never "replayed" */
    clearLimits();   // deposits allow 12 an hour
    $mk = idem();
    $utrM1 = '7' . str_pad((string) random_int(0, 99999999999), 11, '5', STR_PAD_LEFT);
    $utrM2 = '7' . str_pad((string) random_int(0, 99999999999), 11, '6', STR_PAD_LEFT);
    [$c, , $j] = v2form('/agent/deposits', ['amount' => '100', 'utr' => $utrM1, 'note' => 'ag1 multipart'], $A, $mk);
    $dm1 = (int) ($j['data']['id'] ?? 0);
    check('multipart deposit -> 200, a pending row', $c === 200 && $dm1 > 0, "$c " . json_encode($j));
    [$c, $raw, $j] = v2form('/agent/deposits', ['amount' => '100', 'utr' => $utrM1, 'note' => 'ag1 multipart'], $A, $mk);
    check('the same multipart body + key again -> the same id (replay)', $c === 200 && (int) ($j['data']['id'] ?? 0) === $dm1, "$c $raw");
    [$c, , $j] = v2form('/agent/deposits', ['amount' => '999', 'utr' => $utrM2, 'note' => 'ag1 multipart'], $A, $mk);
    check('a DIFFERENT multipart deposit under the same key -> 409 IDEMPOTENCY_MISMATCH', $c === 409 && err($j) === 'IDEMPOTENCY_MISMATCH', "$c " . json_encode($j));
    check('… and no deposit row for the second UTR', !Database::exists('SELECT 1 FROM agent_deposits WHERE utr = :u', ['u' => $utrM2]));
    /* the file counts too: amount 0 is refused before any file is stored, so nothing lands on disk */
    $tmpA = tempnam(sys_get_temp_dir(), 'ag1'); file_put_contents($tmpA, 'proof one');
    $tmpB = tempnam(sys_get_temp_dir(), 'ag1'); file_put_contents($tmpB, 'proof two');
    $fk = idem();
    [$c1, , $j1] = v2form('/agent/deposits', ['amount' => '0', 'utr' => $utrM2, 'proof' => new CURLFile($tmpA, 'image/jpeg', 'proof.jpg')], $A, $fk);
    [$c2, , $j2] = v2form('/agent/deposits', ['amount' => '0', 'utr' => $utrM2, 'proof' => new CURLFile($tmpB, 'image/jpeg', 'proof.jpg')], $A, $fk);
    check('same fields, another proof file, same key -> 409 IDEMPOTENCY_MISMATCH (first: ' . $c1 . ' ' . err($j1) . ')',
        $c1 === 422 && $c2 === 409 && err($j2) === 'IDEMPOTENCY_MISMATCH', "$c2 " . json_encode($j2));
    [$c, , $j] = v2form('/agent/deposits', ['amount' => '0', 'utr' => $utrM2, 'proof' => new CURLFile($tmpA, 'image/jpeg', 'proof.jpg')], $A, $fk);
    check('… the same file again -> the stored 422 replayed', $c === 422 && err($j) === 'REQUEST_REFUSED', "$c " . json_encode($j));
    @unlink($tmpA); @unlink($tmpB);

    /* ---------------- e: offline ---------------- */
    section('e: offline sync v2');
    setS('api_v2_offline_on', '1');
    $oqSaved = Database::scalar("SELECT svalue FROM settings WHERE skey = 'offline_queue_on'");
    setS('offline_queue_on', '0');
    $u1 = uuid4();
    $item = ['uuid' => $u1, 'name' => 'Gita Offline', 'phone' => '9812300094', 'country' => 'NP', 'seats' => 1, 'direction' => 'toNepal',
             'date' => $date, 'pay' => 'cash', 'cash' => 2200, 'takenAt' => date('c')];
    [$c, , $j] = v2('POST', '/offline/sync', ['items' => [$item]], $A);
    check('offline_queue_on OFF -> 409 FEATURE_OFF', $c === 409 && err($j) === 'FEATURE_OFF', "$c " . json_encode($j));
    setS('offline_queue_on', '1');
    [$c, , $j] = v2('POST', '/offline/sync', ['items' => [$item]], $A);
    $r1 = $j['data']['results'][0] ?? [];
    check('offline item ticketed', $c === 200 && ($r1['status'] ?? '') === 'ticketed' && ($r1['pnr'] ?? '') !== '', "$c " . json_encode($j));
    [$c, , $j] = v2('POST', '/offline/sync', ['items' => [$item]], $A);
    $r2 = $j['data']['results'][0] ?? [];
    check('same uuid again -> repeat, same PNR', $c === 200 && ($r2['repeat'] ?? false) === true && ($r2['pnr'] ?? 'x') === ($r1['pnr'] ?? 'y'), "$c " . json_encode($j));
    check('… ONE booking for that uuid', (int) Database::scalar("SELECT COUNT(*) FROM payments p JOIN bookings b ON b.id = p.booking_id WHERE p.admin_note LIKE :t",
        ['t' => '%' . OfflineQueue::tag($u1) . '%'], 0) === 1);
    $obid = (int) Database::scalar('SELECT booking_id FROM offline_requests WHERE uuid = :u', ['u' => $u1], 0);
    $orows = (int) Database::scalar('SELECT COUNT(*) FROM agent_ledger WHERE booking_id = :b', ['b' => $obid], 0);
    check('the offline agent sale wrote wallet rows (' . $orows . ') and they are audited', $orows > 0 && audited('agent.ledger_v2', (string) ($r1['pnr'] ?? '')));
    $u2 = uuid4(); $u3 = uuid4();
    [$c, , $j] = v2('POST', '/offline/sync', ['items' => [
        ['uuid' => $u2, 'name' => 'Paid Online', 'phone' => '9812300095', 'seats' => 1, 'direction' => 'toNepal', 'date' => $date, 'pay' => 'upi'],
        ['uuid' => $u3, 'name' => 'Cash With Utr', 'phone' => '9812300096', 'seats' => 1, 'direction' => 'toNepal', 'date' => $date, 'pay' => 'cash', 'utr' => '412345678901'],
    ]], $A);
    $res = $j['data']['results'] ?? [];
    check('pay=upi item -> refused OFFLINE_PAID_REFUSED', ($res[0]['status'] ?? '') === 'refused' && ($res[0]['code'] ?? '') === 'OFFLINE_PAID_REFUSED', "$c " . json_encode($j));
    check('cash item carrying a UTR -> refused OFFLINE_PAID_REFUSED', ($res[1]['status'] ?? '') === 'refused' && ($res[1]['code'] ?? '') === 'OFFLINE_PAID_REFUSED', "$c " . json_encode($j));
    check('… nothing stored for either refused uuid', !Database::exists('SELECT 1 FROM offline_requests WHERE uuid IN (:a, :b)', ['a' => $u2, 'b' => $u3]));
    [$c, , $j] = v2('GET', '/offline/requests', null, $B);
    check('agent B does not see agent A\'s offline request', $c === 200 && !in_array($u1, array_column((array) ($j['data']['requests'] ?? []), 'uuid'), true), "$c " . json_encode($j));
    [$c, , $j] = v2('GET', '/offline/requests', null, $A);
    check('agent A sees its own offline request', $c === 200 && in_array($u1, array_column((array) ($j['data']['requests'] ?? []), 'uuid'), true), "$c " . json_encode($j));

    /* ---------------- f: scan ---------------- */
    section('f: boarding scan (admin/scan.php rules)');
    [$c, , $j] = v2('POST', '/agent/scan', ['pnr' => $pnrA1], $A);
    check('agent A checks own PNR -> a verdict (' . ($j['data']['outcome'] ?? '?') . ')', $c === 200 && in_array($j['data']['outcome'] ?? '', ['valid', 'wrong_date', 'cod', 'unsigned'], true), "$c " . json_encode($j));
    check('the check is audited (ticket.scan)', audited('ticket.scan', $pnrA1));
    $needNote = (bool) ($j['data']['need_note'] ?? false);
    if ($needNote) {
        [$c, , $j] = v2('POST', '/agent/scan/board', ['pnr' => $pnrA1, 'cash_collected' => true], $A);
        check('board a wrong-date ticket without a reason -> 422 VALIDATION override_note', $c === 422 && isset($j['error']['fields']['override_note']), "$c " . json_encode($j));
    }
    [$c, , $j] = v2('POST', '/agent/scan/board', ['pnr' => $pnrA1, 'override_note' => 'ag1 test boarding', 'cash_collected' => true, 'id_checked' => true], $A);
    check('board own ticket -> boarded', $c === 200 && ($j['data']['outcome'] ?? '') === 'boarded', "$c " . json_encode($j));
    [$c, , $j] = v2('POST', '/agent/scan/board', ['pnr' => $pnrA1, 'override_note' => 'ag1 test boarding', 'cash_collected' => true, 'id_checked' => true], $A);
    check('board it again -> 409 SCAN_REFUSED outcome already', $c === 409 && err($j) === 'SCAN_REFUSED' && ($j['error']['fields']['outcome'] ?? '') === 'already', "$c " . json_encode($j));
    /* review fix: the bare PNR sent as `code` is an UNSIGNED QR - for an agent it proves nothing */
    [$c, , $j] = v2('POST', '/agent/scan', ['code' => $pnrB1], $A);
    check('agent A sends agent B\'s bare PNR as `code` -> 403 FORBIDDEN (no verdict, no passenger names)', $c === 403 && err($j) === 'FORBIDDEN'
        && !str_contains(json_encode($j), 'Sita'), "$c " . json_encode($j));
    [$c, , $j] = v2('POST', '/agent/scan', ['code' => 'Ticket ' . $pnrB1 . ' please'], $A);
    check('… also inside other text -> 403', $c === 403 && err($j) === 'FORBIDDEN', "$c " . json_encode($j));
    [$c, , $j] = v2('POST', '/agent/scan', ['code' => $pnrB1], $C);
    check('a counter login may still check it by its on-screen QR (unsigned verdict)', $c === 200 && ($j['data']['qr'] ?? '') === 'unsigned'
        && ($j['data']['booking']['pnr'] ?? '') === $pnrB1, "$c " . json_encode($j));
    check('… amber verdict: security_code shown', ($j['data']['tone'] ?? '') !== 'red' && ($j['data']['booking']['security_code'] ?? null) !== null, json_encode($j['data'] ?? $j));
    [$c, , $j] = v2('POST', '/agent/scan', ['code' => $pnrA1], $A);
    check('agent A\'s OWN PNR as `code` -> a verdict (already boarded, red)', $c === 200 && ($j['data']['outcome'] ?? '') === 'already' && ($j['data']['tone'] ?? '') === 'red', "$c " . json_encode($j));
    $bk = (array) ($j['data']['booking'] ?? []);
    check('… a red verdict hides security_code + live_code', array_key_exists('security_code', $bk) && $bk['security_code'] === null
        && array_key_exists('live_code', $bk) && $bk['live_code'] === null, json_encode($bk));
    $bidB1 = (int) Database::scalar('SELECT id FROM bookings WHERE pnr = :p', ['p' => $pnrB1], 0);
    $code = Ticket::scanCode($bidB1, Ticket::securityCodeFor($bidB1));
    [$c, , $j] = v2('POST', '/agent/scan', ['code' => $code], $A);
    check('agent A scans agent B\'s SIGNED barcode -> a verdict (qr signed)', $c === 200 && ($j['data']['qr'] ?? '') === 'signed' && ($j['data']['booking']['pnr'] ?? '') === $pnrB1, "$c " . json_encode($j));
    [$c, , $j] = v2('POST', '/agent/scan', ['code' => 'SHG' . $bidB1 . '-AAAAAA'], $A);
    check('a forged barcode -> outcome forged', $c === 200 && ($j['data']['outcome'] ?? '') === 'forged', "$c " . json_encode($j));
    [$c, , $j] = v2('POST', '/agent/scan', ['code' => 'https://example.com/not-a-ticket'], $A);
    check('a foreign code -> outcome foreign', $c === 200 && ($j['data']['outcome'] ?? '') === 'foreign', "$c " . json_encode($j));

    /* ---------------- g: counter shift + the rest ---------------- */
    section('g: counter shift, KYC, card, commission, QuickBot');
    $shiftSaved = Database::scalar("SELECT svalue FROM settings WHERE skey = 'counter_shift_on'");
    setS('counter_shift_on', '0');
    [$c, , $j] = v2('POST', '/counter/shift/open', ['opening_cash' => 1000], $C, idem());
    check('counter_shift_on OFF -> 409 FEATURE_OFF', $c === 409 && err($j) === 'FEATURE_OFF', "$c " . json_encode($j));
    setS('counter_shift_on', '1');
    [$c, , $j] = v2('POST', '/counter/shift/open', ['opening_cash' => 1000], $C, idem());
    $shId = (int) ($j['data']['shift']['id'] ?? 0);
    check('open shift (opening 1000)', $c === 200 && $shId > 0 && ($j['data']['shift']['open'] ?? false) === true && abs((float) ($j['data']['shift']['opening_cash'] ?? 0) - 1000) < 0.01, "$c " . json_encode($j));
    check('shift.open audited', audited('shift.open', (string) $shId));
    [$c, , $j] = v2('GET', '/counter/shift', null, $C);
    check('GET shift: my open shift + live expected', $c === 200 && ($j['data']['shift']['id'] ?? 0) === $shId && isset($j['data']['live']['expected']), "$c " . json_encode($j));
    [$c, , $j] = v2('POST', '/counter/shift/close', ['counted_cash' => 1000], $C, idem());
    check('close without a signature -> 422 VALIDATION sign_name', $c === 422 && isset($j['error']['fields']['sign_name']), "$c " . json_encode($j));
    [$c, , $j] = v2('POST', '/counter/shift/close', ['shift_id' => $shId], $A, idem());
    check('agent A cannot close the counter\'s shift', in_array($c, [403, 404], true), "$c " . json_encode($j));
    [$c, , $j] = v2('POST', '/counter/shift/close', ['denominations' => ['500' => 2], 'sign_name' => 'Ag One Counter'], $C, idem());
    check('close with the note pad (2 x 500 = 1000), signed', $c === 200 && ($j['data']['shift']['open'] ?? true) === false
        && abs((float) ($j['data']['shift']['counted_cash'] ?? 0) - 1000) < 0.01 && ($j['data']['office_sent'] ?? 1) === 0, "$c " . json_encode($j));
    check('shift.close audited', audited('shift.close', (string) $shId));

    [$c, , $j] = v2('GET', '/agent/kyc', null, $A);
    check('GET /agent/kyc 200', $c === 200 && array_key_exists('status', $j['data'] ?? []), "$c " . json_encode($j));
    [$c, , $j] = v2('GET', '/agent/card', null, $A);
    check('GET /agent/card: signed links, or FEATURE_OFF / NOT_FOUND when cards are not set up', ($c === 200 && isset($j['data']['cards']))
        || in_array(err($j), ['FEATURE_OFF', 'NOT_FOUND'], true), "$c " . json_encode($j));
    [$c, , $j] = v2('GET', '/agent/commission', null, $A);
    check('GET /agent/commission: today + month', $c === 200 && isset($j['data']['today']['commission'], $j['data']['month']['tickets']), "$c " . json_encode($j));
    [$c, , $j] = v2('GET', '/agent/commission?from=2026-13-01&to=x', null, $A);
    check('bad window -> 422 VALIDATION', $c === 422 && err($j) === 'VALIDATION', "$c " . json_encode($j));
    [$c, , $j] = v2('POST', '/agent/quickbot', ['text' => '2 seats tomorrow Surat', 'phone' => '9812300091'], $A);
    check('agent QuickBot: 200, no duplicate / same_as_last keys', $c === 200 && !array_key_exists('duplicate', $j['data'] ?? []) && !array_key_exists('same_as_last', $j['data'] ?? []), "$c " . json_encode($j));
    $hist = array_filter((array) ($j['data']['fields'] ?? []), static fn($f) => is_array($f) && ($f['source'] ?? '') === 'history');
    check('… and no field filled from another number\'s history', $hist === []);
    [$c, , $j] = v2('POST', '/agent/quickbot', ['text' => '2 seats tomorrow Surat'], $C);
    check('counter QuickBot: 200 with the desk view (duplicate key)', $c === 200 && array_key_exists('duplicate', $j['data'] ?? []), "$c " . json_encode($j));

    $sc = Database::fetch("SELECT 1 FROM settings WHERE skey = 'offline_queue_on'");
    unset($oqSaved, $shiftSaved, $sc);
} finally {
    try { $cleanup(); } catch (Throwable $e) { echo "  cleanup: " . $e->getMessage() . "\n"; }
    $restore();
    clearLimits();
}
$left = (int) Database::scalar("SELECT COUNT(*) FROM admins WHERE username IN ('" . implode("','", array_keys(USERS)) . "')", [], 0);
check('cleanup: test staff removed', $left === 0);
if (isset($sid) && $sid > 0) {
    $sb = Database::fetch('SELECT s.seats_booked, (SELECT COUNT(*) FROM booking_seats bs WHERE bs.schedule_id = s.id AND bs.released_at IS NULL AND bs.seat_no NOT LIKE \'EX%\') AS live
                             FROM schedules s WHERE s.id = :s', ['s' => $sid]);
    check('cleanup: the test bus has no phantom booked seats (seats_booked = live seats)', $sb !== null && (int) $sb['seats_booked'] === (int) $sb['live'], json_encode($sb));
}
$back = true;
foreach ($saved as $k => $row) {
    $now = Database::fetch('SELECT svalue FROM settings WHERE skey = :k', ['k' => $k]);
    $back = $back && (($row === null && $now === null) || ($row !== null && $now !== null && $now['svalue'] === $row['svalue']));
}
check('every setting is back as it was', $back);

echo "\nPASSED: $PASS  FAILED: $FAIL\n";
exit($FAIL === 0 ? 0 : 1);
