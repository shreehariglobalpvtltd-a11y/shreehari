<?php
/**
 * =====================================================================
 *  hb1-hisab-bot-test.php — हिसाब-किताब सहायक · Accounts help (owner 4 Dec 2026).
 *
 *   A switch hisab_bot_on: absent / 0 = off, 1 = on
 *   B the words: "आज कति बिक्री?", "मेरो commission कति?", "cash कति बुझाउनु पर्छ?",
 *     "कुन ticket due छ?", "hisab form", "हिजोको बिक्री" (yesterday), nonsense = help
 *   C an agent's own answers = SellerDay / AgentWallet (sales, commission, cash owed)
 *   D due tickets: an agent sees ONLY their own cod_pending PNRs, never another's
 *   E an agent / counter login is never "office", whatever the caller says
 *   F the office sees everyone: all due PNRs, every agent's commission and cash owed,
 *     sales = CounterBook::day totals
 *   G the counter form: not filed -> filed after a counter_forms row; the office's
 *     "not filed" list = DayAccount::missing
 *   H READ-ONLY: no row count changes in bookings / payments / agent_ledger /
 *     counter_forms / counter_day_close / settings, and the source has no write call
 *   I Home: the panel sits behind HisabBot::on()
 *
 *    php -c .claude/php-dev.ini tests/hb1-hisab-bot-test.php
 * =====================================================================
 */
declare(strict_types=1);
if (PHP_SAPI !== 'cli') { http_response_code(403); exit('CLI only.'); }

require_once dirname(__DIR__) . '/includes/bootstrap.php';
if (!defined('DB_NAME') || DB_NAME !== 'shari_test') { echo "  SKIP  not shari_test\n"; exit(0); }
require_once INCLUDE_PATH . '/hisabbot.php';
require_once INCLUDE_PATH . '/dayaccount.php';

$pass = 0; $fail = 0;
function check(string $l, bool $ok, string $extra = ''): void {
    global $pass, $fail;
    if ($ok) { $pass++; echo "  PASS  $l\n"; } else { $fail++; echo "  FAIL  $l" . ($extra !== '' ? ' — ' . mb_substr($extra, 0, 400) : '') . "\n"; }
}
/** the value of the row whose English label is $en, '' when absent */
function rowV(array $a, string $en): string {
    foreach ($a['rows'] as $r) { if ($r['en'] === $en) { return (string) $r['v']; } }
    return '';
}
function listA(array $a): array { return array_map(static fn(array $r): string => (string) $r['a'], $a['list']); }

const HB_PH   = '70000777';        // every test phone starts with this
const HB_DESK = 'ZHB1';
$TODAY = todayISO();
$NOW   = date('Y-m-d H:i:s');

$keep = [];
function setKeep(string $k, ?string $v): void {
    global $keep;
    if (!array_key_exists($k, $keep)) { $keep[$k] = Database::fetch('SELECT svalue FROM settings WHERE skey = :k', ['k' => $k]); }
    if ($v === null) { Database::delete('settings', 'skey = :k', ['k' => $k]); }
    else { Settings::set($k, $v, 'bool', 'reports', false); }
    Settings::flush();
}
function cleanup(): void {
    global $keep;
    foreach (Database::fetchAll("SELECT id FROM bookings WHERE contact_phone LIKE '" . HB_PH . "%'") as $r) {
        foreach (['payments', 'agent_ledger', 'booking_passengers'] as $t) {
            try { Database::run("DELETE FROM $t WHERE booking_id = :b", ['b' => (int) $r['id']]); } catch (Throwable $e) {}
        }
        Database::delete('bookings', 'id = :i', ['i' => (int) $r['id']]);
    }
    foreach (Database::fetchAll("SELECT id FROM admins WHERE username LIKE 'hb1\\_%'") as $r) {
        foreach (['agent_ledger' => 'agent_admin_id', 'admin_profiles' => 'admin_id'] as $t => $c) {
            try { Database::run("DELETE FROM $t WHERE $c = :a", ['a' => (int) $r['id']]); } catch (Throwable $e) {}
        }
        Database::delete('admins', 'id = :i', ['i' => (int) $r['id']]);
    }
    try { Database::run('DELETE FROM counter_forms WHERE desk_key = :k', ['k' => HB_DESK]); } catch (Throwable $e) {}
    try { Database::run('DELETE FROM counter_locations WHERE code = :c', ['c' => HB_DESK]); } catch (Throwable $e) {}
    if (class_exists('CounterDesk')) { CounterDesk::flush(); }
    foreach ($keep as $k => $row) {
        if ($row === null) { Database::delete('settings', 'skey = :k', ['k' => $k]); }
        else { Database::run('UPDATE settings SET svalue = :v WHERE skey = :k', ['v' => $row['svalue'], 'k' => $k]); }
    }
    $keep = [];
    Settings::flush();
}
cleanup();
register_shutdown_function('cleanup');

echo "\n=== hb1: हिसाब-किताब सहायक · Accounts help ===\n\n";

/* =========================== A: the switch =========================== */
setKeep('hisab_bot_on', null);
check('A1 no setting row = OFF', HisabBot::on() === false);
setKeep('hisab_bot_on', '0');
check('A2 hisab_bot_on 0 = OFF', HisabBot::on() === false);
setKeep('hisab_bot_on', '1');
check('A3 hisab_bot_on 1 = ON', HisabBot::on() === true);
check('A4 the migration ships it OFF', str_contains((string) file_get_contents(dirname(__DIR__) . '/database/upgrade-2026-12-04-hb1-hisab-bot.sql'), "('hisab_bot_on', '0'"));

/* =========================== B: the words =========================== */
$yest = addDaysISO($TODAY, -1);
foreach ([
    ['आज कति बिक्री?', 'sales', $TODAY], ['aaja kati bikri bhayo', 'sales', $TODAY], ['मेरो commission कति?', 'commission', $TODAY],
    ['mero kamisan', 'commission', $TODAY], ['cash कति बुझाउनु पर्छ?', 'cash', $TODAY], ['क्यास कति बुझाउनु पर्छ', 'cash', $TODAY],
    ['कुन ticket due छ?', 'due', $TODAY], ['ड्यू टिकट', 'due', $TODAY], ['hisab form', 'form', $TODAY], ['फारम भरें?', 'form', $TODAY],
    ['हिजोको बिक्री', 'sales', $yest], ['hijo ko commission', 'commission', $yest], ['due', 'due', $TODAY], ['xyz 123', 'help', $TODAY],
] as [$q, $want, $day]) {
    $i = HisabBot::intent($q);
    check('B "' . $q . '" -> ' . $want . ($day !== $TODAY ? ' (yesterday)' : ''), $i['intent'] === $want && $i['day'] === $day, json_encode($i, JSON_UNESCAPED_UNICODE));
}
check('B button keys answer themselves', HisabBot::intent('commission')['intent'] === 'commission' && HisabBot::intent('form')['intent'] === 'form');

/* =========================== fixtures =========================== */
Database::insert('counter_locations', ['code' => HB_DESK, 'name' => 'ZZ HB Test Desk', 'country' => 'IN', 'currency' => 'INR', 'fx_rate' => 1, 'entity' => 'IN', 'is_active' => 0]);
CounterDesk::flush();
$mk = static fn(string $u, string $n, string $p, string $role): int => (int) Database::insert('admins', ['username' => $u,
    'password_hash' => password_hash('x', PASSWORD_DEFAULT), 'full_name' => $n, 'phone' => $p, 'role' => $role, 'is_active' => 1, 'must_change_pw' => 0]);
$A = $mk('hb1_agent_a', 'HB1 Agent Asha', HB_PH . '01', 'agent');
$B = $mk('hb1_agent_b', 'HB1 Agent Bikash', HB_PH . '02', 'agent');
$C = $mk('hb1_clerk', 'HB1 Clerk Chandra', HB_PH . '03', 'counter');
$O = $mk('hb1_office', 'HB1 Office', HB_PH . '04', 'manager');
Database::insert('admin_profiles', ['admin_id' => $C, 'counter_code' => HB_DESK]);
CounterDesk::flush();

$n = 0;
$pnr = [];
$book = static function (int $seller, ?string $desk, float $total, array $pays) use (&$n, &$pnr, $NOW): int {
    $n++;
    $p  = 'ZZHB-' . date('His') . '-' . $n . random_int(100, 999);
    $id = (int) Database::insert('bookings', ['pnr' => $p, 'contact_phone' => HB_PH . sprintf('%02d', 40 + $n), 'status' => 'confirmed',
        'total_amount' => $total, 'sold_by_admin_id' => $seller, 'booked_by_admin_id' => $seller, 'counter_code' => $desk,
        'confirmed_at' => $NOW, 'created_at' => $NOW]);
    foreach ($pays as $i => $pay) {
        Database::insert('payments', $pay + ['booking_id' => $id, 'payment_ref' => 'ZZHB' . $id . 'P' . $i, 'amount' => $total, 'currency' => 'INR']);
    }
    $pnr[$id] = $p;
    return $id;
};
$ver = static fn(string $m, ?int $by): array => ['method' => $m, 'status' => 'verified', 'verified_by' => $by, 'verified_at' => $NOW];
$cod = ['method' => 'cod', 'status' => 'cod_pending'];
// Asha: cash 1000, UPI 1500, cod 900 still due
$a1 = $book($A, null, 1000, [$ver('cash', $A)]);
$a2 = $book($A, null, 1500, [$ver('upi', null)]);
$a3 = $book($A, null, 900, [$cod]);
// Bikash: cash 2000, cod 600 still due
$b1 = $book($B, null, 2000, [$ver('cash', $B)]);
$b2 = $book($B, null, 600, [$cod]);
// the clerk at the desk: cash 500
$c1 = $book($C, HB_DESK, 500, [$ver('cash', $C)]);
$led = static fn(int $ag, int $bid, string $acc, string $type, float $amt) => Database::insert('agent_ledger',
    ['agent_admin_id' => $ag, 'booking_id' => $bid, 'account' => $acc, 'entry_type' => $type, 'amount' => $amt, 'note' => 'hb1 test']);
$led($A, $a1, 'commission', 'commission', 100); $led($A, $a2, 'commission', 'commission', 150);
$led($A, $a3, 'commission', 'commission', 90);  $led($A, $a3, 'commission', 'commission_void', -40);   // Asha: commission 300
$led($A, $a1, 'cash', 'cash_due', 1000);                                                              // Asha owes 1,000
$led($B, $b1, 'commission', 'commission', 200);
$led($B, $b1, 'cash', 'cash_due', 2000); $led($B, $b1, 'cash', 'cash_handover', -500);                // Bikash owes 1,500

$wA = HisabBot::who(['id' => $A, 'role' => 'agent', 'full_name' => 'HB1 Agent Asha'], false);
$wB = HisabBot::who(['id' => $B, 'role' => 'agent', 'full_name' => 'HB1 Agent Bikash'], false);
$wC = HisabBot::who(['id' => $C, 'role' => 'counter', 'full_name' => 'HB1 Clerk Chandra'], false);
$wO = HisabBot::who(['id' => $O, 'role' => 'manager', 'full_name' => 'HB1 Office'], true);

/* =========================== H (before) =========================== */
$tables = ['bookings', 'payments', 'agent_ledger', 'counter_forms', 'counter_day_close', 'settings', 'message_logs'];
$count  = static function () use ($tables): array {
    $o = [];
    foreach ($tables as $t) { try { $o[$t] = (int) Database::scalar("SELECT COUNT(*) FROM $t", [], 0); } catch (Throwable $e) { $o[$t] = -1; } }
    return $o;
};
$before = $count();

/* =========================== C: an agent's own answers =========================== */
$f  = SellerDay::figures($A, $TODAY);
$s  = HisabBot::ask('आज कति बिक्री?', $wA);
check('C1 sales: ok, own scope', $s['ok'] === true && $s['scope'] === 'self' && $s['intent'] === 'sales');
check('C2 sales: tickets = SellerDay (3)', (int) $f['tickets'] === 3 && str_starts_with(rowV($s, 'Tickets'), '3'), rowV($s, 'Tickets'));
check('C3 sales: total ₹3,400, cash ₹1,000, online ₹1,500', rowV($s, 'Total sold') === inr(3400) && rowV($s, 'Cash') === inr(1000) && rowV($s, 'Online') === inr(1500),
    json_encode($s['rows'], JSON_UNESCAPED_UNICODE));
check('C4 sales: still due ₹900 (1 ticket)', str_starts_with(rowV($s, 'Still due'), inr(900)) && str_contains(rowV($s, 'Still due'), '1 टिकट'), rowV($s, 'Still due'));
$cm = HisabBot::ask('मेरो commission कति?', $wA);
check('C5 commission: company owes ₹300 (100+150+90-40)', rowV($cm, 'Company owes you') === inr(300), rowV($cm, 'Company owes you'));
check('C6 commission: earned today ₹300', rowV($cm, 'Earned today') === inr(300), rowV($cm, 'Earned today'));
check('C7 commission: agent link = own statement', ($cm['link']['href'] ?? '') === '/admin/agent-statement.php');
$cs = HisabBot::ask('cash कति बुझाउनु पर्छ?', $wA);
check('C8 cash: owes the office ₹1,000', rowV($cs, 'You owe the office') === inr(1000), rowV($cs, 'You owe the office'));
check('C9 cash: took ₹1,000 today', rowV($cs, 'Cash you took today') === inr(1000), rowV($cs, 'Cash you took today'));
check('C9b cash: net after commission ₹700 = AgentWallet::netPosition (the agent Home card)',
    rowV($cs, 'After your commission, you owe') === inr((float) AgentWallet::netPosition($A)['net']) && rowV($cs, 'After your commission, you owe') === inr(700),
    json_encode($cs['rows'], JSON_UNESCAPED_UNICODE));
$csB = HisabBot::answer('cash', $wB);
check('C10 cash: Bikash owes ₹1,500 (2,000 - 500 handed over)', rowV($csB, 'You owe the office') === inr(1500), rowV($csB, 'You owe the office'));
check('C11 text(): the plain answer has the title and figures', str_contains(HisabBot::text($cs), '📒 ') && str_contains(HisabBot::text($cs), inr(1000)));
$hl = HisabBot::ask('xyz 123', $wA);
check('C12 unknown words = help, not ok', $hl['ok'] === false && $hl['intent'] === 'help' && $hl['note'] !== '');
check('C13 a signed-out caller gets nothing', HisabBot::answer('sales', HisabBot::who([], false))['ok'] === false);

/* =========================== D: own due tickets only =========================== */
$dA = HisabBot::ask('कुन ticket due छ?', $wA);
check('D1 Asha: 1 due ticket, ₹900', rowV($dA, 'Tickets due') === '1' && rowV($dA, 'Money to collect') === inr(900), json_encode($dA['rows'], JSON_UNESCAPED_UNICODE));
check('D2 Asha sees her own PNR', in_array($pnr[$a3], listA($dA), true), implode(',', listA($dA)));
check('D3 Asha never sees Bikash\'s PNR', !in_array($pnr[$b2], listA($dA), true) && !str_contains(HisabBot::text($dA), $pnr[$b2]));
$dB = HisabBot::answer('due', $wB);
check('D4 Bikash: only his own PNR', listA($dB) === [$pnr[$b2]], implode(',', listA($dB)));
check('D5 a due row opens the ticket', str_contains((string) ($dA['list'][0]['href'] ?? ''), rawurlencode($pnr[$a3])));
$all = '';
foreach (['sales', 'commission', 'cash', 'due', 'form'] as $k) { $all .= HisabBot::text(HisabBot::answer($k, $wA)) . "\n"; }
check('D6 none of Asha\'s answers name Bikash or his figures', !str_contains($all, 'Bikash') && !str_contains($all, $pnr[$b2]) && !str_contains($all, inr(2600)), $all);   // ₹2,600 = Bikash's day

/* =========================== E: never office =========================== */
check('E1 an agent with office=true is still own-only', HisabBot::who(['id' => $A, 'role' => 'agent'], true)['office'] === false);
check('E2 a counter with office=true is still own-only', HisabBot::who(['id' => $C, 'role' => 'counter'], true)['office'] === false);
check('E3 a manager with dashboard.view is office', $wO['office'] === true && HisabBot::answer('due', $wO)['scope'] === 'all');
check('E4 a manager WITHOUT dashboard.view is own-only', HisabBot::who(['id' => $O, 'role' => 'manager'], false)['office'] === false);
check('E5 agent key = AG:<id>, clerk key = the desk', $wA['key'] === 'AG:' . $A && $wC['key'] === HB_DESK);

/* =========================== F: the office sees everyone =========================== */
$dO = HisabBot::answer('due', $wO);
$dOl = listA($dO);
$dOs = (int) rowV($dO, 'Tickets due');
check('F1 office due: both PNRs (or counted beyond the list)', (in_array($pnr[$a3], $dOl, true) && in_array($pnr[$b2], $dOl, true)) || ($dOs >= 2 && $dO['more'] > 0), implode(',', $dOl));
check('F2 office due rows name the seller', str_contains(HisabBot::text($dO), 'बेच्ने:') || $dOl === []);
$cO = HisabBot::answer('commission', $wO);
check('F3 office commission: Asha ₹300 and Bikash ₹200 listed', in_array('HB1 Agent Asha', listA($cO), true) && in_array('HB1 Agent Bikash', listA($cO), true)
    || (int) $cO['more'] > 0, implode(',', listA($cO)));
$caO = HisabBot::answer('cash', $wO);
$byName = [];
foreach ($caO['list'] as $r) { $byName[$r['a']] = $r['v']; }
check('F4 office cash: Bikash ₹1,500, Asha ₹1,000', (($byName['HB1 Agent Bikash'] ?? '') === inr(1500) && ($byName['HB1 Agent Asha'] ?? '') === inr(1000)) || (int) $caO['more'] > 0,
    json_encode($byName, JSON_UNESCAPED_UNICODE));
$sO = HisabBot::answer('sales', $wO);
$tot = CounterBook::day($TODAY)['totals'];
check('F5 office sales = CounterBook::day totals', rowV($sO, 'Tickets') === (string) (int) $tot['tickets'] && rowV($sO, 'Total sold') === inr((float) $tot['inr']),
    rowV($sO, 'Tickets') . ' / ' . rowV($sO, 'Total sold'));
check('F6 office sales list has the test desk line', (bool) array_filter($sO['list'], static fn(array $r): bool => str_contains($r['a'], 'ZZ HB Test Desk') || str_contains($r['a'], HB_DESK)) || (int) $sO['more'] > 0,
    implode(' | ', listA($sO)));

/* =========================== G: the counter form =========================== */
$fm = HisabBot::ask('hisab form', $wC);
check('G1 clerk: form not filed yet', str_contains(rowV($fm, 'Form'), 'Not filed') && rowV($fm, 'Cash in the system') === inr(500), json_encode($fm['rows'], JSON_UNESCAPED_UNICODE));
$miss = array_column(DayAccount::missing($TODAY), 'key');
$fO = HisabBot::answer('form', $wO);
check('G2 office: the desk is on the not-filed list (= DayAccount::missing)', in_array(HB_DESK, $miss, true) && rowV($fO, 'Not filed yet') === (string) count($miss));
$afterRead = $count();
check('H1 READ-ONLY: no row count changed by any answer', $afterRead === $before, json_encode([$before, $afterRead]));
Database::insert('counter_forms', ['form_date' => $TODAY, 'desk_key' => HB_DESK, 'data' => '{}', 'cash' => 500, 'handover' => 400, 'cash_left' => 100, 'filled_by' => 'hb1 test']);
$fm2 = HisabBot::answer('form', $wC);
check('G3 clerk: filed, the form\'s cash / handover / left shown', str_contains(rowV($fm2, 'Form'), 'Filed') && rowV($fm2, 'Handed over') === inr(400) && rowV($fm2, 'Cash left with you') === inr(100),
    json_encode($fm2['rows'], JSON_UNESCAPED_UNICODE));
check('G4 office: the desk is off the not-filed list', !in_array(HB_DESK, array_column(DayAccount::missing($TODAY), 'key'), true));

/* =========================== H: read-only source =========================== */
$src = (string) file_get_contents(INCLUDE_PATH . '/hisabbot.php');
$code = preg_replace('#/\*.*?\*/#s', '', $src) ?? $src;   // the doc comment may say "never writes"
check('H2 hisabbot.php has no write call', preg_match('/Database::(insert|insertIgnore|update|delete|run|exec)\b|\b(INSERT|UPDATE|DELETE|REPLACE)\s+(INTO|FROM|\w+\s+SET)/i', $code) !== 1);
check('H3 hisabbot.php sends nothing and calls no model', preg_match('/Notify::|WaSend|WaRoute|DayAccount::send|AiTools::run|curl_/', $code) !== 1);

/* =========================== I: Home =========================== */
$home = (string) file_get_contents(dirname(__DIR__) . '/admin/home.php');
check('I1 Home answers only behind HisabBot::on()', str_contains($home, '$hbOn = HisabBot::on();') && str_contains($home, '<?php if ($hbOn && $hbWho !== null): ?>'));
check('I2 Home passes HomeBoard::isOffice() as the office flag', str_contains($home, 'HisabBot::who($admin, HomeBoard::isOffice())'));

echo "\n  $pass passed, $fail failed\n";
exit($fail === 0 ? 0 : 1);
