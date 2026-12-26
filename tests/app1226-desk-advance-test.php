<?php
/**
 * =====================================================================
 *  app1226-desk-advance-test.php - the DESK takes a part now, the rest at
 *  boarding (owner 26 Dec 2026). AdvancePay::acceptDesk, the two payment
 *  rows of BookingService::create, AgentWallet::holdAdvance / holdBalance.
 *
 *    - switch OFF: an advance is refused, a full sale is as before
 *    - ON: confirmed at once, advance verified, balance waiting (cod_pending)
 *    - the seller holds exactly the cash that reached their hand
 *    - commission waits for the balance and comes once
 *    - UPI advance: nothing in the seller's hand
 *    - the office / the seller / online settles the balance
 *    - the reports split cash and online
 *    - Nepal desk: both parts stamped in NPR
 *
 *  Creates rows on a throwaway date and cleans up. Test database only.
 *      php tests/app1226-desk-advance-test.php
 * =====================================================================
 */
declare(strict_types=1);
if (PHP_SAPI !== 'cli') { http_response_code(403); exit('CLI only.'); }

require_once dirname(__DIR__) . '/includes/bootstrap.php';
foreach (['quickticket', 'advancepay', 'moneysummary', 'ledgercheck', 'counterdesk', 'ticketedit'] as $inc) { require_once INCLUDE_PATH . '/' . $inc . '.php'; }

if (!str_contains((string) Database::scalar('SELECT DATABASE()'), 'test')) { echo "SKIPPED: only on a test database\n"; exit(0); }

const DA_PHONE = '9100072';

$PASS = 0; $FAIL = 0;
function check(string $l, bool $ok, string $extra = ''): void {
    global $PASS, $FAIL;
    if ($ok) { $PASS++; echo "  PASS  $l" . ($extra !== '' ? " - $extra" : '') . "\n"; }
    else     { $FAIL++; echo "  FAIL  $l" . ($extra !== '' ? " - $extra" : '') . "\n"; }
}
function refused(string $l, callable $fn, string $needle): void {
    try { $fn(); check($l, false, 'no exception'); }
    catch (Throwable $e) { check($l, stripos($e->getMessage(), $needle) !== false, mb_substr($e->getMessage(), 0, 110)); }
}
if (!AdvancePay::ready()) { echo "  FAIL  bookings.advance_amount is missing\n0 passed, 1 failed\n"; exit(1); }

$PINNED = ['advance_desk_on', 'advance_desk_min', 'advance_pay_on', 'allow_cod', 'daily_service_on', 'whatsapp_notify_customer', 'counter_close_times', 'company_agent_code'];
$prior = [];
foreach ($PINNED as $k) { $prior[$k] = Database::fetch('SELECT svalue, stype, sgroup, is_public FROM settings WHERE skey = :k', ['k' => $k]); }

$agent = null;
foreach (Database::fetchAll("SELECT * FROM admins WHERE role = 'agent' AND is_active = 1 ORDER BY id") as $a) {   // one with a code when there is one (part G)
    if ($agent === null || AgentWallet::agentCodeLabel((int) $a['id']) !== '') { $agent = $a; if (AgentWallet::agentCodeLabel((int) $a['id']) !== '') { break; } }
}
$boss  = Database::fetch("SELECT * FROM admins WHERE role = 'superadmin' AND is_active = 1 ORDER BY id LIMIT 1");
if ($agent === null || $boss === null) { echo "  FAIL  the test database needs an agent and a superadmin\n0 passed, 1 failed\n"; exit(1); }
$aid = (int) $agent['id']; $bid0 = (int) $boss['id'];
$profile = Database::fetch('SELECT * FROM admin_profiles WHERE admin_id = :a', ['a' => $aid]);
$D = addDaysISO(todayISO(), 26);

$cleanup = static function (): void {
    foreach (Database::fetchAll("SELECT id, pnr FROM bookings WHERE contact_phone LIKE '" . DA_PHONE . "%'") as $r) {
        $bid = (int) $r['id'];
        foreach (['agent_ledger', 'tickets', 'payments', 'booking_passengers', 'booking_seats', 'booking_legs', 'notifications', 'booking_collections', 'ticket_edit_requests'] as $t) {
            try { Database::delete($t, 'booking_id = :b', ['b' => $bid]); } catch (Throwable $e) {}
        }
        Database::delete('agent_ledger', 'ref = :r', ['r' => 'BALANCE ' . $r['pnr']]);
        Database::delete('bookings', 'id = :i', ['i' => $bid]);
        foreach (glob(TICKET_PATH . '/ticket_' . $r['pnr'] . '*') ?: [] as $f) { @unlink($f); }
        @unlink(INVOICE_PATH . '/invoice_' . $r['pnr'] . '.pdf');
    }
    try { Database::pdo()->exec('DELETE FROM rate_limits'); } catch (Throwable $e) {}
};
$cleanup();

$n = 0;
$sell = static function (array $staff, array $more = []) use ($D, &$n): array {
    return QuickTicket::sell($more + ['name' => 'Desk Adv ' . chr(65 + $n), 'phone' => DA_PHONE . sprintf('%03d', ++$n), 'date' => $D,
        'direction' => 'toNepal', 'pay' => 'cash', 'agentCode' => ''], $staff);
};
$row  = static fn(string $pnr): array => Database::fetch('SELECT * FROM bookings WHERE pnr = :p', ['p' => $pnr]) ?? [];
$pays = static fn(int $b): array => Database::fetchAll('SELECT * FROM payments WHERE booking_id = :b ORDER BY id', ['b' => $b]);
$led  = static fn(int $b, string $t): ?array => Database::fetch('SELECT * FROM agent_ledger WHERE booking_id = :b AND entry_type = :t', ['b' => $b, 't' => $t]);
$due  = static fn(array $b): float => (float) AdvancePay::dueNow($b, AdvancePay::verified((int) $b['id']));
$near = static fn(float $a, float $b): bool => abs($a - $b) < 0.01;

try {
    foreach (['advance_desk_on' => false, 'advance_pay_on' => false, 'allow_cod' => true, 'daily_service_on' => true, 'whatsapp_notify_customer' => false] as $k => $v) {
        Settings::set($k, $v, 'bool', 'booking', false);
    }
    Settings::set('advance_desk_min', 100, 'int', 'booking', false);
    Settings::set('counter_close_times', '{}', 'json', 'booking', false);
    Settings::flush();
    if (method_exists('Boarding', 'resetCounterClose')) { Boarding::resetCounterClose(); }

    echo "\n== A. switch off ==\n";
    refused('A1 an advance is refused while the switch is off', fn() => $sell($agent, ['advance' => '500']), 'switched off');
    $full = $sell($agent);
    $b = $row($full['pnr']); $total = (float) $b['total_amount'];
    check('A2 an ordinary sale is fully paid, one row', (int) $b['is_cod'] === 0 && count($pays((int) $b['id'])) === 1 && (float) ($b['advance_amount'] ?? 0) == 0.0);
    check('A3 the seller holds the whole fare', $near((float) ($led((int) $b['id'], 'cash_due')['amount'] ?? 0), $total), (string) $total);
    $fullComm = (float) ($led((int) $b['id'], 'commission')['amount'] ?? 0);
    $p = $sell($agent, ['cashNote' => ['when' => 'partial', 'amount' => 500]]);
    check('A4 "part paid" note with the switch off stays a note', count($pays((int) $row($p['pnr'])['id'])) === 1);

    echo "\n== B. cash advance, an agent sells ==\n";
    Settings::set('advance_desk_on', true, 'bool', 'booking', false); Settings::flush();
    refused('B1 below the minimum is refused', fn() => $sell($agent, ['advance' => '20']), '100');
    $r = $sell($agent, ['advance' => '500']);
    $b = $row($r['pnr']); $id = (int) $b['id']; $total = (float) $b['total_amount']; $ps = $pays($id);
    check('B2 confirmed at once', $b['status'] === 'confirmed' && ($r['status'] ?? '') === 'confirmed');
    check('B3 the advance is kept, pay at boarding is open', $near((float) $b['advance_amount'], 500) && (int) $b['is_cod'] === 1);
    check('B4 two rows: 500 cash verified, the rest waiting', count($ps) === 2 && $ps[0]['method'] === 'cash' && $ps[0]['status'] === 'verified' && $near((float) $ps[0]['amount'], 500)
        && $ps[1]['method'] === 'cod' && $ps[1]['status'] === 'cod_pending' && $near((float) $ps[1]['amount'], $total - 500), json_encode(array_map(static fn($x) => [$x['method'], $x['status'], $x['amount']], $ps)));
    check('B5 the seat is sold and the ticket exists', Database::exists('SELECT 1 FROM tickets WHERE booking_id = :b', ['b' => $id]) && Database::exists('SELECT 1 FROM booking_seats WHERE booking_id = :b', ['b' => $id]));
    check('B6 the card gets paid + balance', $near((float) ($r['advance']['paid'] ?? 0), 500) && $near((float) ($r['advance']['balance'] ?? 0), $total - 500), json_encode($r['advance'] ?? null));
    check('B7 due now = the balance', $near((float) $due($b), $total - 500));
    check('B8 the seller holds 500, not the fare', $near((float) ($led($id, 'cash_due')['amount'] ?? 0), 500) && (int) ($led($id, 'cash_due')['agent_admin_id'] ?? 0) === $aid);
    check('B9 no commission yet', $led($id, 'commission') === null);
    $chk = static fn(int $i): bool => array_filter(LedgerCheck::find('cash_mismatch'), static fn($x) => $x['booking_id'] === $i) === []
        && array_filter(LedgerCheck::find('not_credited'), static fn($x) => $x['booking_id'] === $i) === [];
    check('B10 the ledger check finds nothing wrong', $chk($id));
    AgentWallet::syncCashDue($b, 'test');
    check('B11 a re-sync leaves the 500', $near((float) ($led($id, 'cash_due')['amount'] ?? 0), 500));

    echo "\n== C. the seller collects the balance ==\n";
    BookingService::settleCod($id, $aid, 'test', 'agent');
    $b = $row($r['pnr']);
    check('C1 fully paid', $near((float) $due($b), 0) && end($ps) !== false && $pays($id)[1]['status'] === 'verified');
    check('C2 the seller holds the whole fare now', $near((float) ($led($id, 'cash_due')['amount'] ?? 0), $total), (string) ($led($id, 'cash_due')['amount'] ?? ''));
    check('C3 commission came, the same as a full sale', $fullComm <= 0 || $near((float) ($led($id, 'commission')['amount'] ?? 0), $fullComm), $fullComm . ' / ' . ($led($id, 'commission')['amount'] ?? 'none'));
    check('C4 the ledger check is clean', $chk($id));

    echo "\n== D. the office collects the balance ==\n";
    $r = $sell($agent, ['advance' => '600']); $b = $row($r['pnr']); $id = (int) $b['id'];
    BookingService::settleCod($id, $bid0, 'test', 'office');
    check('D1 the seller still holds only the 600', $near((float) ($led($id, 'cash_due')['amount'] ?? 0), 600), (string) ($led($id, 'cash_due')['amount'] ?? ''));
    AgentWallet::syncCashDue($row($r['pnr']), 'test');
    check('D2 a re-sync does not delete the advance', $near((float) ($led($id, 'cash_due')['amount'] ?? 0), 600));
    check('D3 the ledger check is clean', $chk($id));
    check('D4 commission once', $fullComm <= 0 || (int) Database::scalar("SELECT COUNT(*) FROM agent_ledger WHERE booking_id = :b AND entry_type = 'commission'", ['b' => $id]) === 1);

    echo "\n== E. UPI advance, balance online ==\n";
    $r = $sell($agent, ['advance' => '700', 'pay' => 'upi']); $b = $row($r['pnr']); $id = (int) $b['id'];
    check('E1 nothing in the seller\'s hand', $led($id, 'cash_due') === null);
    BookingService::settleCod($id, $bid0, 'test', 'online');
    check('E2 still nothing after an online balance', $led($id, 'cash_due') === null);
    check('E3 all of it is online money', $near((float) Database::scalar('SELECT ' . AdvancePay::onlineInSql('b') . ' FROM bookings b WHERE b.id = :i', ['i' => $id]), (float) $b['total_amount']));
    check('E4 the ledger check is clean', $chk($id));

    echo "\n== F. UPI advance, the seller takes the balance in cash ==\n";
    $r = $sell($agent, ['advance' => '700', 'pay' => 'upi']); $b = $row($r['pnr']); $id = (int) $b['id'];
    BookingService::settleCod($id, $aid, 'test', 'agent');
    check('F1 the seller holds the balance only', $near((float) ($led($id, 'cash_due')['amount'] ?? 0), (float) $b['total_amount'] - 700), (string) ($led($id, 'cash_due')['amount'] ?? 'none'));

    echo "\n== G. staff take the advance, the sale is credited to an agent ==\n";
    $lent = false;
    if (AgentWallet::agentCodeLabel($aid) === '') {   // no agent of this database has a number: one is lent for the test
        for ($c = 971; $c < 999 && !$lent; $c++) { if (AgentWallet::adminForAgentCode($c) === null) { AgentWallet::setAgentCode($aid, $c, $bid0); $lent = true; } }
    }
    $code = AgentWallet::agentCodeLabel($aid);
    if ($code !== '') {
        $r = $sell($boss, ['advance' => '500', 'agentCode' => $code]); $b = $row($r['pnr']); $id = (int) $b['id'];
        $c = $led($id, 'cash_due');
        $only = Settings::getBool('commission_agent_only', false);
        check('G1 the cash stays with the clerk who took it', $only ? $c === null : ($c !== null && (int) $c['agent_admin_id'] === $bid0 && $near((float) $c['amount'], 500)), json_encode($c));
        check('G2 credited to the agent, no commission yet', (int) $b['sold_by_admin_id'] === $aid && (float) ($led($id, 'commission')['amount'] ?? 0) == 0.0, (string) $b['sold_by_admin_id']);
        BookingService::settleCod($id, $aid, 'test', 'agent');
        $bal = $only ? (float) ($led($id, 'cash_due')['amount'] ?? 0) : (float) Database::scalar('SELECT COALESCE(SUM(amount),0) FROM agent_ledger WHERE ref = :r AND agent_admin_id = :a', ['r' => 'BALANCE ' . $r['pnr'], 'a' => $aid]);
        check('G3 the balance is on the agent who took it', $near($bal, (float) $b['total_amount'] - 500), (string) $bal);
        check('G4 nobody holds more than the fare', $near((float) Database::scalar("SELECT COALESCE(SUM(amount),0) FROM agent_ledger WHERE entry_type='cash_due' AND (booking_id = :b OR ref = :r)", ['b' => $id, 'r' => 'BALANCE ' . $r['pnr']]), (float) $b['total_amount'] - ($only ? 500 : 0)));
        if (!$only) {
            $sep = static fn(): float => (float) Database::scalar('SELECT COALESCE(SUM(amount),0) FROM agent_ledger WHERE ref = :r AND agent_admin_id = :a', ['r' => 'BALANCE ' . $r['pnr'], 'a' => $aid]);
            foreach (['cash' => 1, 'upi' => 0, 'cod' => 1] as $m => $has) {
                Database::run("UPDATE payments SET method = :m WHERE booking_id = :b ORDER BY id DESC LIMIT 1", ['m' => $m, 'b' => $id]);
                AgentWallet::syncCashDue($row($r['pnr']), 'test');
                check("G4b balance corrected to $m: the agent's own row follows, the clerk keeps 500", $near($sep(), $has ? (float) $b['total_amount'] - 500 : 0.0) && $near((float) $led($id, 'cash_due')['amount'], 500), $sep() . ' / ' . $led($id, 'cash_due')['amount']);
            }
        }
        AgentWallet::purgeBookingRows($id, 'test');
        check('G5 a deleted booking leaves no "BALANCE" row behind', !Database::exists('SELECT 1 FROM agent_ledger WHERE ref = :r', ['r' => 'BALANCE ' . $r['pnr']]));
    } else { echo "  (G skipped: this agent has no code)\n"; }
    if ($lent) { AgentWallet::setAgentCode($aid, null, $bid0); }

    echo "\n== H. the fuller forms: part-paid note becomes real ==\n";
    $r = $sell($agent, ['cashNote' => ['when' => 'partial', 'amount' => 450]]); $b = $row($r['pnr']);
    check('H1 a part-paid note is an advance now', $near((float) $b['advance_amount'], 450) && (int) $b['is_cod'] === 1);
    $r = $sell($agent, ['advance' => '99999']); $b = $row($r['pnr']);
    check('H2 at or above the fare = an ordinary full sale', (int) $b['is_cod'] === 0 && count($pays((int) $b['id'])) === 1);

    echo "\n== I. cancelled before the balance ==\n";
    $r = $sell($agent, ['advance' => '500']); $id = (int) $row($r['pnr'])['id'];
    BookingService::cancel($r['pnr'], 'test', false);
    check('I1 cancelled; the clerk still answers for the cash taken', $row($r['pnr'])['status'] === 'cancelled' && $near((float) ($led($id, 'cash_due')['amount'] ?? 0), 500));
    check('I2 no commission', (float) Database::scalar("SELECT COALESCE(SUM(amount),0) FROM agent_ledger WHERE booking_id = :b AND account = 'commission'", ['b' => $id]) == 0.0);

    echo "\n== J. Nepal desk ==\n";
    if (CounterDesk::hasColumn('payments', 'local_amount') && $profile !== null) {
        Database::update('admin_profiles', ['counter_code' => 'NPJ'], 'admin_id = :a', ['a' => $aid]);
        if (method_exists('CounterDesk', 'flush')) { CounterDesk::flush(); }
        $r = $sell($agent, ['advance' => '500', 'direction' => 'toIndia']); $id = (int) $row($r['pnr'])['id']; $ps = $pays($id); $rate = CounterDesk::rate('NPJ');
        check('J1 the drawer row is stamped in NPR', $ps[0]['local_currency'] === 'NPR' && $near((float) $ps[0]['local_amount'], round(500 * $rate)), $ps[0]['local_amount'] . ' at ' . $rate);
        BookingService::settleCod($id, $aid, 'test', 'office');
        $ps = $pays($id);
        check('J2 the balance taken at a Nepal desk is stamped in NPR too', ($ps[1]['local_currency'] ?? '') === 'NPR' && (float) $ps[1]['local_amount'] > 0, json_encode([$ps[1]['local_currency'] ?? null, $ps[1]['local_amount'] ?? null]));
        Database::update('admin_profiles', ['counter_code' => $profile['counter_code']], 'admin_id = :a', ['a' => $aid]);
    } else { echo "  (J skipped: no NPR columns / profile here)\n"; }

    echo "\n== K. the independent review ==\n";
    require_once INCLUDE_PATH . '/sellerday.php'; require_once INCLUDE_PATH . '/counterbook.php'; require_once INCLUDE_PATH . '/chalanipng.php';
    $f0 = SellerDay::figures($aid, todayISO());
    $k0 = ['cash' => 0.0, 'online' => 0.0]; foreach (CounterBook::range(todayISO(), todayISO())['rows'] ?? [] as $x) { $k0['cash'] += (float) $x['cash']; $k0['online'] += (float) $x['online']; }
    $r1 = $sell($agent, ['advance' => '500']); $b1 = $row($r1['pnr']); $i1 = (int) $b1['id']; $t1 = (float) $b1['total_amount'];
    $r2 = $sell($agent, ['advance' => '500']); $b2 = $row($r2['pnr']); $i2 = (int) $b2['id']; $t2 = (float) $b2['total_amount'];
    BookingService::settleCod($i1, $aid, 'test', 'agent');
    BookingService::settleCod($i2, $aid, 'test', 'online');
    $f1 = SellerDay::figures($aid, todayISO());
    check('K1 one balance in cash, one online on the same day: the seller\'s day splits them', $near($f1['cash'] - $f0['cash'], 500 + $t1) && $near($f1['online'] - $f0['online'], $t2 - 500), json_encode([$f1['cash'] - $f0['cash'], $f1['online'] - $f0['online']]));
    $k1 = ['cash' => 0.0, 'online' => 0.0]; foreach (CounterBook::range(todayISO(), todayISO())['rows'] ?? [] as $x) { $k1['cash'] += (float) $x['cash']; $k1['online'] += (float) $x['online']; }
    check('K2 the counter book too', $near($k1['cash'] - $k0['cash'], 500 + $t1) && $near($k1['online'] - $k0['online'], $t2 - 500), json_encode([$k1['cash'] - $k0['cash'], $k1['online'] - $k0['online']]));
    $sid = (int) Database::scalar('SELECT schedule_id FROM booking_legs WHERE booking_id = :b LIMIT 1', ['b' => $i2], 0);
    $m1 = ChalaniPng::departureMoney($sid); $c1 = 0.0; $tot = $m1['totals'] ?? $m1;
    check('K3 the chalani is built and its cash + online = the net', isset($tot['cash'], $tot['online']) && $near((float) $tot['cash'] + (float) $tot['online'], (float) $tot['net']), json_encode(array_intersect_key($tot, ['cash' => 1, 'online' => 1, 'net' => 1])));
    $before = [(float) $tot['cash'], (float) $tot['online']];
    $r3 = $sell($agent, ['advance' => '500']); $b3 = $row($r3['pnr']); $i3 = (int) $b3['id']; $t3 = (float) $b3['total_amount'];
    BookingService::settleCod($i3, $aid, 'Chalani tick: paid (UPI)', 'online');   // as OpsHub writes it: online always comes with a tick or a UTR
    $m2 = ChalaniPng::departureMoney($sid); $tot = $m2['totals'] ?? $m2;
    check('K4 cash advance + online balance on the chalani: 500 cash, the rest online', $near((float) $tot['cash'] - $before[0], 500) && $near((float) $tot['online'] - $before[1], $t3 - 500), json_encode([(float) $tot['cash'] - $before[0], (float) $tot['online'] - $before[1]]));
    check('K5 (setup) the seller holds advance + balance', $near((float) ($led($i1, 'cash_due')['amount'] ?? 0), $t1));
    Database::run("UPDATE payments SET method = 'upi' WHERE booking_id = :b ORDER BY id DESC LIMIT 1", ['b' => $i1]);
    AgentWallet::syncCashDue($row($r1['pnr']), 'test');
    check('K6 the balance corrected to UPI: only the advance stays with the seller', $near((float) ($led($i1, 'cash_due')['amount'] ?? 0), 500), (string) ($led($i1, 'cash_due')['amount'] ?? 'none'));
    foreach (['cod', 'cash'] as $m) {
        Database::run("UPDATE payments SET method = :m WHERE booking_id = :b ORDER BY id DESC LIMIT 1", ['m' => $m, 'b' => $i1]);
        AgentWallet::syncCashDue($row($r1['pnr']), 'test');
        check("K6b put back to $m: the seller holds the whole again", $near((float) ($led($i1, 'cash_due')['amount'] ?? 0), $t1), (string) ($led($i1, 'cash_due')['amount'] ?? 'none'));
        Database::run("UPDATE payments SET method = 'upi' WHERE booking_id = :b ORDER BY id DESC LIMIT 1", ['b' => $i1]);
        AgentWallet::syncCashDue($row($r1['pnr']), 'test');
        check('K6c and UPI again: the advance only', $near((float) ($led($i1, 'cash_due')['amount'] ?? 0), 500));
    }
    $r4 = $sell($agent, ['advance' => '500']); $b4 = $row($r4['pnr']);
    $src = (string) file_get_contents(dirname(__DIR__) . '/admin/cash-book.php');
    preg_match('~\? "(\(b\.total_amount - IF\(.+?, 0\)\))"~', $src, $mm);
    $ask = (float) Database::scalar('SELECT ' . ($mm[1] ?? 'NULL') . ' FROM bookings b LEFT JOIN payments p ON p.id = (SELECT MAX(p2.id) FROM payments p2 WHERE p2.booking_id = b.id) WHERE b.id = :i', ['i' => (int) $b4['id']], -1);
    check('K7 the cash book asks for the balance only, not the fare again', $near($ask, (float) $b4['total_amount'] - 500), (string) $ask);
    foreach (['includes/chalanipng.php', 'admin/bus-control.php'] as $f) { check("K8 $f loads what it uses", str_contains((string) file_get_contents(dirname(__DIR__) . '/' . $f), "INCLUDE_PATH . '/advancepay.php'")); }
} catch (Throwable $e) {
    check('no exception', false, $e->getMessage() . ' @ ' . basename($e->getFile()) . ':' . $e->getLine());
} finally {
    if ($profile !== null) { Database::update('admin_profiles', ['counter_code' => $profile['counter_code']], 'admin_id = :a', ['a' => $aid]); }
    $cleanup();
    foreach ($prior as $k => $r) {
        if ($r === null) { Database::delete('settings', 'skey = :k', ['k' => $k]); }
        else { Database::update('settings', ['svalue' => $r['svalue'], 'stype' => $r['stype'], 'sgroup' => $r['sgroup'], 'is_public' => (int) $r['is_public']], 'skey = :k', ['k' => $k]); }
    }
    Settings::flush();
}
echo "\n$PASS passed, $FAIL failed\n";
exit($FAIL > 0 ? 1 : 0);
