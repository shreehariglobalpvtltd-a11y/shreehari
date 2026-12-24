<?php
/**
 * =====================================================================
 *  pro1-fixes-test.php — the 24 Dec 2026 audit fixes that touch money,
 *  seats and messages (release-20261224-pro1).
 *
 *    • a signed-in customer books for somebody else: the ticket goes to the
 *      number typed, the account's number is the second one
 *    • an agent's oldest unpaid cash decides "overdue", not the last handover
 *    • a cancelled sale gives the discount back; approved again it is taken again
 *    • a paper ticket takes the seat as printed (E1), an unknown seat is refused
 *    • an SOS without a trip is answered to the person who sent it
 *    • a template Meta keeps refusing waits longer each time
 *    • what a passenger sees of a refund; who may rate a trip
 *    • static mirrors: advance on the live chalani, session key retry, settings save
 *
 *  Creates rows of its own and removes them.
 *      php -c .claude/php-dev.ini tests/pro1-fixes-test.php
 * =====================================================================
 */
declare(strict_types=1);
if (PHP_SAPI !== 'cli') { http_response_code(403); exit('CLI only.'); }

require_once dirname(__DIR__) . '/includes/bootstrap.php';
foreach (['quickticket', 'agentwallet', 'crewinbox', 'watplmeta'] as $inc) { require_once INCLUDE_PATH . '/' . $inc . '.php'; }

const P1_PHONE = '9100072';   // + 3 digits

$PASS = 0; $FAIL = 0;
function check(string $l, bool $ok, string $extra = ''): void {
    global $PASS, $FAIL;
    if ($ok) { $PASS++; echo "  \033[32mPASS\033[0m  $l" . ($extra !== '' ? " — $extra" : '') . "\n"; }
    else     { $FAIL++; echo "  \033[31mFAIL\033[0m  $l" . ($extra !== '' ? " — $extra" : '') . "\n"; }
}
echo "\n=== pro1 — audit fixes of 24 Dec 2026 ===\n\n";
$root = dirname(__DIR__);
$src  = static fn(string $rel): string => (string) @file_get_contents($root . '/' . $rel);

$PINNED = ['allow_cod' => '1', 'quick_ticket_customer_on' => '1', 'daily_service_on' => '1', 'whatsapp_notify_customer' => '0',
           'quick_ticket_customer_boarding' => '', 'counter_close_times' => '{}', 'quick_ticket_max_open' => '9', 'cod_otp_on' => '0',
           'agent_settlement_due_days' => '7', 'offline_tickets_on' => '1', 'crew_alerts_on' => '1', 'wa_tpl_refused_hours' => '6'];
$prior = [];
foreach (array_keys($PINNED) as $k) { $prior[$k] = Database::fetch('SELECT * FROM settings WHERE skey = :k', ['k' => $k]); }
$restore = static function () use ($prior): void {
    foreach ($prior as $k => $row) {
        try {
            if ($row === null) { Database::delete('settings', 'skey = :k', ['k' => $k]); }
            else { Database::update('settings', ['svalue' => $row['svalue'], 'stype' => $row['stype']], 'skey = :k', ['k' => $k]); }
        } catch (Throwable $e) {}
    }
    try { Settings::flush(); } catch (Throwable $e) {}
};
foreach ($PINNED as $k => $v) {
    Settings::set($k, $v, $k === 'counter_close_times' ? 'json' : (in_array($k, ['quick_ticket_max_open', 'agent_settlement_due_days', 'wa_tpl_refused_hours'], true) ? 'int'
        : ($k === 'quick_ticket_customer_boarding' ? 'string' : 'bool')), 'booking', false);
}
Settings::flush();
if (method_exists('Boarding', 'resetCounterClose')) { Boarding::resetCounterClose(); }

$D = addDaysISO(todayISO(), 22);
$uid = 0; $agent = 0;
$cleanup = static function () use (&$uid, &$agent): void {
    foreach (Database::fetchAll("SELECT id FROM bookings WHERE contact_phone LIKE '" . P1_PHONE . "%'") as $r) {
        foreach (['agent_ledger', 'tickets', 'payments', 'booking_passengers', 'booking_seats', 'booking_legs', 'notifications', 'booking_collections', 'offline_tickets'] as $t) {
            try { Database::delete($t, 'booking_id = :b', ['b' => (int) $r['id']]); } catch (Throwable $e) {}
        }
        Database::delete('bookings', 'id = :i', ['i' => (int) $r['id']]);
    }
    try { Database::run("DELETE FROM crew_alerts WHERE driver_id = 990072"); } catch (Throwable $e) {}
    try { Database::run("DELETE FROM driver_events WHERE driver_ref = 'D990072'"); } catch (Throwable $e) {}
    try { Database::run("DELETE FROM kv_store WHERE kkey = 'refused.pro1_test_tpl'"); } catch (Throwable $e) {}
    if ($agent > 0) {
        foreach (['agent_ledger', 'offline_tickets'] as $t) { try { Database::delete($t, 'agent_admin_id = :a', ['a' => $agent]); } catch (Throwable $e) {} }
        try { Database::delete('admins', 'id = :i', ['i' => $agent]); } catch (Throwable $e) {}
    }
    if ($uid > 0) { try { Database::delete('users', 'id = :i', ['i' => $uid]); } catch (Throwable $e) {} }
    try { Database::pdo()->exec('DELETE FROM rate_limits'); } catch (Throwable $e) {}
};
$cleanup();
$savedAdmin = $_SESSION[ADMIN_SESSION_KEY] ?? null;
unset($_SESSION[ADMIN_SESSION_KEY]);

try {
    echo "== a ticket for somebody else ==\n";
    $mine = P1_PHONE . '001';
    Database::run("DELETE FROM users WHERE phone = :p", ['p' => $mine]);
    $uid  = (int) Database::insert('users', ['full_name' => 'Pro One', 'phone' => $mine, 'country_code' => '977']);
    $user = ['id' => $uid, 'phone' => $mine, 'name' => 'Pro One'];
    $base = ['name' => 'Father Test', 'date' => $D, 'direction' => 'toNepal'];
    $r1 = QuickTicket::sellCustomer($base + ['phone' => P1_PHONE . '002', 'country' => 'IN', 'forOther' => true], $user);
    $b1 = Database::fetch('SELECT * FROM bookings WHERE pnr = :p', ['p' => $r1['pnr']]) ?? [];
    check('the ticket goes to the number that was typed', ($b1['contact_phone'] ?? '') === P1_PHONE . '002', (string) ($b1['contact_phone'] ?? ''));
    check("the account's own number is the second one", str_ends_with((string) ($b1['alt_phone'] ?? $b1['contact_alt_phone'] ?? ''), $mine), (string) ($b1['alt_phone'] ?? $b1['contact_alt_phone'] ?? '(none)'));
    $r2 = QuickTicket::sellCustomer($base + ['phone' => P1_PHONE . '003', 'country' => 'NP'], $user);
    $b2 = Database::fetch('SELECT contact_phone FROM bookings WHERE pnr = :p', ['p' => $r2['pnr']]) ?? [];
    check('without that choice the account number is used, as before', ($b2['contact_phone'] ?? '') === $mine, (string) ($b2['contact_phone'] ?? ''));
    $msg = '';
    try { QuickTicket::sellCustomer($base + ['phone' => P1_PHONE . '002', 'country' => 'IN', 'forOther' => true], $user); } catch (Throwable $e) { $msg = $e->getMessage(); }
    check("a repeat never names the other number's PNR", $msg !== '' && !str_contains($msg, (string) $r1['pnr']), mb_substr($msg, 0, 60));

    echo "\n== agent money ==\n";
    $agent = (int) Database::insert('admins', ['username' => 'pro1agent' . random_int(1000, 9999), 'password_hash' => password_hash('x', PASSWORD_BCRYPT), 'full_name' => 'Pro1 Agent',
        'role' => 'agent', 'is_active' => 1]);
    $led = static fn(string $acc, string $type, float $amt, string $ref, int $daysAgo, ?int $bid = null): int => (int) Database::insert('agent_ledger', [
        'agent_admin_id' => $agent, 'booking_id' => $bid, 'account' => $acc, 'entry_type' => $type, 'amount' => $amt, 'ref' => $ref, 'note' => $ref,
        'created_at' => date('Y-m-d H:i:s', time() - $daysAgo * 86400)]);
    $led('cash', 'cash_due', 50000, 'P1 A', 20);
    $led('cash', 'cash_handover', -100, 'P1 B', 1);
    check('₹100 handed in against an old ₹50,000 leaves the agent overdue', AgentWallet::settlementOverdueDays($agent) >= 19, (string) AgentWallet::settlementOverdueDays($agent));
    $led('cash', 'cash_handover', -49900, 'P1 C', 0);
    check('all of it handed in = not overdue', AgentWallet::settlementOverdueDays($agent) === 0);
    $led('cash', 'cash_due', 900, 'P1 D', 1);
    check('a sale of yesterday is not overdue', AgentWallet::settlementOverdueDays($agent) === 0);

    $bid = (int) $b1['id'];
    Database::update('bookings', ['sold_by_admin_id' => $agent, 'status' => 'confirmed'], 'id = :i', ['i' => $bid]);
    $did = $led('commission', 'adjustment', -200, 'DISCOUNT ' . $r1['pnr'], 0, $bid);
    $amt = static fn(): float => (float) Database::scalar('SELECT amount FROM agent_ledger WHERE id = :i', ['i' => $did]);
    AgentWallet::voidFor($bid, 'wrong tap');
    check('cancelled: the discount is given back', abs($amt()) < 0.01, (string) $amt());
    AgentWallet::accrue($bid);
    check('approved again: the same discount is taken again', abs($amt() + 200) < 0.01, (string) $amt());
    AgentWallet::accrue($bid);
    check('... once only', abs($amt() + 200) < 0.01, (string) $amt());

    echo "\n== a paper ticket with the printed seat ==\n";
    $route = (int) Database::scalar("SELECT r.id FROM routes r WHERE r.is_active = 1 AND r.to_city LIKE '%upaid%' ORDER BY r.id LIMIT 1", [], 0);
    $paper = static fn(string $no, array $seats): array => AgentWallet::recordOfflineTicket(['agentId' => $agent, 'paperNo' => $no, 'name' => 'Paper Test', 'phone' => P1_PHONE . '010',
        'gender' => 'Male', 'travelDate' => $D, 'routeId' => $route, 'seats' => $seats, 'paxCount' => 1, 'amount' => 3000, 'paymentMode' => 'cash'], $agent);
    $sid   = (int) Seats::schedule($route, $D)['id'];
    $coach = Seats::coachForSchedule($sid);
    $taken = array_column(Database::fetchAll('SELECT seat_no FROM booking_seats WHERE schedule_id = :s', ['s' => $sid]), 'seat_no');
    $lab = ''; $want = '';
    foreach (range(1, 18) as $n) {   // a free berth and the name printed for it
        $l = Seats::displayLabel('L' . $n, $coach, 'sharing');
        if ($l !== 'L' . $n && !in_array('L' . $n, $taken, true) && Seats::storageIdsForLabel($l, $coach, 'sharing') === ['L' . $n]) { $lab = $l; $want = 'L' . $n; break; }
    }
    if ($lab !== '') {
        $o  = $paper('P1-1', [$lab]);
        $sn = (string) Database::scalar("SELECT bp.seat_no FROM booking_passengers bp JOIN bookings b ON b.id = bp.booking_id WHERE b.contact_phone = :p ORDER BY bp.id DESC LIMIT 1", ['p' => P1_PHONE . '010'], '');
        check("seat \"$lab\" is stored as $want", $sn === $want, $sn);
    } else {
        check('a free berth with a printed name exists', false, 'none found on ' . $D);
    }
    $msg = '';
    try { $paper('P1-2', ['Z99']); } catch (Throwable $e) { $msg = $e->getMessage(); }
    check('a seat this bus does not have is refused by name', str_contains($msg, 'Z99'), mb_substr($msg, 0, 60));

    echo "\n== crew ==\n";
    CrewInbox::reset();
    if (CrewInbox::ready()) {
        $ev = (int) Database::insert('driver_events', ['live_trip_id' => null, 'schedule_id' => null, 'driver_ref' => 'D990072', 'kind' => 'sos', 'created_at' => date('Y-m-d H:i:s')]);
        $n  = CrewInbox::sosAck($ev, $agent);
        $in = CrewInbox::forDriver(990072);
        check('an SOS without a trip gets the office answer', $n === 1 && count($in) === 1 && $in[0]['kind'] === 'sos_ack', $n . ' / ' . count($in));
        check('... and can be marked read', $in !== [] && CrewInbox::ack(990072, [$in[0]['id']]) >= 1 && CrewInbox::forDriver(990072) === []);
    } else {
        check('crew_alerts table exists', false, 'run database/upgrade-2026-12-01-ops3*.sql');
    }

    echo "\n== a refused template ==\n";
    $kv = static function (int $agoSec, int $n): void {
        Database::run("INSERT INTO kv_store (kscope, kkey, kvalue, updated_by) VALUES (:s, 'refused.pro1_test_tpl', :v, 'test') ON DUPLICATE KEY UPDATE kvalue = VALUES(kvalue)",
            ['s' => (new ReflectionClassConstant('WaTplMeta', 'SCOPE'))->getValue(), 'v' => json_encode(['at' => time() - $agoSec, 'code' => 132001, 'n' => $n])]);
    };
    $kv(7 * 3600, 1);
    check('first refusal: tried again after 6 hours', !WaTplMeta::refusedRecently('pro1_test_tpl'));
    WaTplMeta::noteRefused('pro1_test_tpl', 132001);
    $now = json_decode((string) Database::scalar("SELECT kvalue FROM kv_store WHERE kkey = 'refused.pro1_test_tpl'"), true);
    check('refused again: counted as the second in a row', (int) ($now['n'] ?? 0) === 2, (string) ($now['n'] ?? ''));
    $kv(7 * 3600, 2);
    check('... and rests a day', WaTplMeta::refusedRecently('pro1_test_tpl'));
    WaTplMeta::noteRefused('pro1_test_tpl', 132001); WaTplMeta::noteRefused('pro1_test_tpl', 132001);
    $now = json_decode((string) Database::scalar("SELECT kvalue FROM kv_store WHERE kkey = 'refused.pro1_test_tpl'"), true);
    check('the same batch of numbers counts once', (int) ($now['n'] ?? 0) === 3, (string) ($now['n'] ?? ''));

    echo "\n== passenger words ==\n";
    $rf = static fn(array $d): ?string => shg_customer_refund_state($d)['state'] ?? null;
    check('refund: checking / approved / sent / denied / none / not cancelled',
        $rf(['status' => 'cancelled', 'refund_status' => 'pending']) === 'checking' && $rf(['status' => 'cancelled', 'refund_status' => 'processed']) === 'approved'
        && $rf(['status' => 'cancelled', 'refund_status' => 'processed', 'refund_ref' => 'UTR123456']) === 'sent' && $rf(['status' => 'cancelled', 'refund_status' => 'denied']) === 'denied'
        && $rf(['status' => 'cancelled']) === 'none' && $rf(['status' => 'confirmed']) === null);
    $leg = static fn(int $h, string $st = 'scheduled'): array => [['travel_date' => date('Y-m-d', time() - $h * 3600), 'dep_time' => date('H:i:s', time() - $h * 3600), 'schedule_status' => $st, 'leg_type' => 'outbound']];
    check('rating: opens 40 h after the departure, never for a cancelled bus', shg_trip_ratable($leg(41)) && !shg_trip_ratable($leg(20)) && shg_trip_ratable($leg(20, 'arrived')) && !shg_trip_ratable($leg(60, 'cancelled')));

    echo "\n== static mirrors ==\n";
    check('live chalani takes the verified advance off', str_contains($src('chalani-live.php'), 'AS adv_paid') && str_contains($src('chalani-live.php'), "(\$r['adv_paid'] ?? 0) / (\$paxPerBooking"));
    check('live chalani never reloads itself blindly', !preg_match('/chl_y.{0,200}location\.reload/s', $src('chalani-live.php')));
    foreach (['admin/quick-ticket.php', 'admin/smartbook.php', 'assets/js/43-onetap.js'] as $f) {
        check("$f renews an old form key once", str_contains($src($f), 'status === 419 && !again') && str_contains($src($f), '/api/csrf.php'));
    }
    check('settings: only changed rows are written', str_contains($src('admin/settings.php'), 'name="_changed"') && str_contains($src('admin/settings.php'), 'array_intersect_key($pairs, $chg)'));
    check('driver page: office messages and an SOS without a trip', str_contains($src('driver/index.php'), 'id="crewMsgs"') && str_contains($src('driver/index.php'), 'id="aSos0"'));
    $t = $src('app.template.html');
    check('app.template.html keeps CRLF on every line', substr_count($t, "\n") > 1000 && substr_count($t, "\n") === substr_count($t, "\r\n"));
    foreach (['faqPayQ', 'faqPayA', 'faqTktQ', 'faqTktA', 'rfCheck', 'btnMoveDate', 'ntOnWay'] as $k) {
        check("$k is in all three languages", preg_match_all('/[\s,{]' . $k . '\s*:/', $src('assets/js/04-i18n.js')) === 3);
    }
} catch (Throwable $e) {
    check('no exception', false, $e->getMessage() . ' @ ' . basename($e->getFile()) . ':' . $e->getLine());
} finally {
    $cleanup();
    $restore();
    if ($savedAdmin !== null) { $_SESSION[ADMIN_SESSION_KEY] = $savedAdmin; }
}
echo "\n$PASS passed, $FAIL failed\n";
exit($FAIL === 0 ? 0 : 1);
