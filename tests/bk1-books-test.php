<?php
/** bk1-books-test.php (1 Jan 2027) - bank & cash book, money board, store, attendance, and the money bugs fixed with them. Test databases only; everything it writes is taken out again. */
declare(strict_types=1);
if (PHP_SAPI !== 'cli') { http_response_code(403); exit('CLI only.'); }
require_once dirname(__DIR__) . '/includes/bootstrap.php';
foreach (['moneybook', 'storebook', 'attendance', 'payroll', 'tripexpense', 'advancepay', 'fare', 'dbdump', 'parcels'] as $f) { require_once INCLUDE_PATH . "/$f.php"; }
if (stripos(DB_NAME, 'test') === false) { exit("Refusing: not a test database.\n"); }
$pass = 0; $fail = 0;
function check(string $n, bool $ok, mixed $x = ''): void { global $pass, $fail; $ok ? $pass++ : $fail++; echo ($ok ? '  ok    ' : '  FAIL  ') . $n . ($ok || $x === '' ? '' : ' - ' . mb_substr(is_string($x) ? $x : json_encode($x), 0, 300)) . "\n"; }
function refuses(string $n, callable $f, string $has = ''): void { try { $f(); check($n, false, 'it was accepted'); } catch (RuntimeException $e) { check($n, !$e instanceof PDOException && ($has === '' || str_contains($e->getMessage(), $has)), $e->getMessage()); } }
$D = '2019-03-04'; $T = '2019-03-05'; $me = 1; $u = static fn(): string => sprintf('%08x-0000-4000-8000-%012x', random_int(0, 0xffffffff), random_int(0, 0xffffffffff));
$tabs = ['money_accounts', 'money_entries', 'money_counts', 'money_matches', 'suppliers', 'store_items', 'store_moves', 'store_purchases', 'staff_attendance'];
$top = []; foreach ($tabs as $t) { $top[$t] = (int) Database::scalar("SELECT COALESCE(MAX(id), 0) FROM $t", [], 0); }
$bk = []; $staff = 0; $te = 0; $line = 0;
try {
    $bank = MoneyBook::addAccount(['name' => 'BK1 Bank', 'kind' => 'bank', 'currency' => 'INR', 'opening' => '10,000', 'opening_on' => $D], $me);
    $cash = MoneyBook::addAccount(['name' => 'BK1 Cash', 'kind' => 'cash', 'currency' => 'INR', 'opening' => '५०००', 'opening_on' => $D], $me);
    $np   = MoneyBook::addAccount(['name' => 'BK1 Nepal', 'kind' => 'bank', 'currency' => 'NPR', 'opening' => '0', 'opening_on' => $D], $me);
    $A = static fn(int $i): array => MoneyBook::account($i);
    $base = MoneyBook::profit($D, $T);
    check('Nepali digits and commas are read', MoneyBook::balance($A($bank), $D) === 10000.0 && MoneyBook::balance($A($cash), $D) === 5000.0);

    /* transfers */
    $tid = $u(); $mv = ['account_id' => $cash, 'to_account_id' => $bank, 'entry_date' => $D, 'amount' => '3000', 'client_uuid' => $tid];
    MoneyBook::transfer($mv, $me); MoneyBook::transfer($mv, $me);
    check('cash to bank once, though the form came twice', MoneyBook::balance($A($cash), $D) === 2000.0 && MoneyBook::balance($A($bank), $D) === 13000.0);
    $x = MoneyBook::profit($D, $T); check('a transfer is neither income nor expense', $x['income'] === $base['income'] && $x['expense'] === $base['expense'], $x);
    refuses('a transfer to the same account is refused', static fn() => MoneyBook::transfer(['account_id' => $cash, 'to_account_id' => $cash, 'client_uuid' => $u()] + $mv, $me));
    MoneyBook::transfer(['account_id' => $bank, 'to_account_id' => $np, 'entry_date' => $D, 'amount' => '1000', 'client_uuid' => $u()], $me);
    check('INR to a Nepal account at the office rate', abs(MoneyBook::balance($A($np), $D) - 1000 * MoneyBook::peg()) < 0.01);

    /* entries, duplicates */
    $id1 = MoneyBook::add(['account_id' => $bank, 'kind' => 'bank_charge', 'entry_date' => $D, 'amount' => '59', 'reference' => 'CHG 001', 'client_uuid' => $c = $u()], $me);
    check('the same form twice: one row', MoneyBook::add(['account_id' => $bank, 'kind' => 'bank_charge', 'entry_date' => $D, 'amount' => '59', 'reference' => 'CHG 001', 'client_uuid' => $c], $me) === $id1);
    refuses('the same reference again is refused', static fn() => MoneyBook::add(['account_id' => $bank, 'kind' => 'bank_charge', 'entry_date' => $T, 'amount' => '70', 'reference' => 'chg-001', 'client_uuid' => $u()], $me), 'reference');
    MoneyBook::add(['account_id' => $cash, 'kind' => 'office', 'entry_date' => $D, 'amount' => '200', 'client_uuid' => $u()], $me);
    refuses('the same amount, day and kind asks first', static fn() => MoneyBook::add(['account_id' => $cash, 'kind' => 'office', 'entry_date' => $D, 'amount' => '200', 'client_uuid' => $u()], $me), 'फरक कारोबार');
    $two = MoneyBook::add(['account_id' => $cash, 'kind' => 'office', 'entry_date' => $D, 'amount' => '200', 'same_ok' => '1', 'client_uuid' => $u()], $me);
    MoneyBook::add(['account_id' => $bank, 'kind' => 'charter', 'entry_date' => $T, 'amount' => '8000', 'client_uuid' => $u()], $me);
    MoneyBook::add(['account_id' => $bank, 'kind' => 'ticket_in', 'entry_date' => $T, 'amount' => '2200', 'reference' => 'BK1UTR77', 'client_uuid' => $u()], $me);
    MoneyBook::add(['account_id' => $cash, 'kind' => 'salary_paid', 'entry_date' => $T, 'amount' => '500', 'client_uuid' => $u()], $me);
    $x = MoneyBook::profit($D, $T);
    check('income: charter counts, ticket money at the bank does not count again', round($x['income'] - $base['income'], 2) === 8000.0, $x);
    check('expense: office + bank charge; a salary paid is left to Payroll', round($x['expense'] - $base['expense'], 2) === 459.0, $x);
    refuses('tomorrow is refused', static fn() => MoneyBook::add(['account_id' => $cash, 'kind' => 'office', 'entry_date' => addDaysISO(todayISO(), 1), 'amount' => '5'], $me));
    refuses('zero is refused', static fn() => MoneyBook::add(['account_id' => $cash, 'kind' => 'office', 'entry_date' => $D, 'amount' => '0'], $me));
    refuses('before the account began is refused', static fn() => MoneyBook::add(['account_id' => $cash, 'kind' => 'office', 'entry_date' => '2019-03-01', 'amount' => '5'], $me));
    refuses('taking back needs a reason', static fn() => MoneyBook::void($two, '', $me));
    MoneyBook::void($two, 'typed twice', $me); check('taken back: out of the balance, still in the book', MoneyBook::balance($A($cash), $T) === 1300.0 && Database::exists('SELECT 1 FROM money_entries WHERE id = :i AND voided_at IS NOT NULL', ['i' => $two]), MoneyBook::balance($A($cash), $T));
    MoneyBook::void($id1, 'wrong amount', $me); $id1b = MoneyBook::add(['account_id' => $bank, 'kind' => 'bank_charge', 'entry_date' => $D, 'amount' => '60', 'reference' => 'CHG 001', 'client_uuid' => $u()], $me); check('its reference can be written again', $id1b > $id1);
    $side = (int) Database::scalar('SELECT id FROM money_entries WHERE transfer_id = :t AND direction = \'in\'', ['t' => $tid], 0); MoneyBook::void($side, 'wrong day', $me);
    check('a transfer goes back on both sides', (int) Database::scalar('SELECT COUNT(*) FROM money_entries WHERE transfer_id = :t AND voided_at IS NULL', ['t' => $tid], 9) === 0);

    /* counts */
    check('counted short is said', MoneyBook::count($cash, $T, 'closing', '4200', '', $me) === round(4200 - MoneyBook::balance($A($cash), $T), 2));
    check('opening is compared with the night before', MoneyBook::count($cash, $T, 'opening', (string) MoneyBook::balance($A($cash), $D), '', $me) === 0.0);
    $l = array_values(array_filter(MoneyBook::accountLines($D, $T), static fn(array $a): bool => (int) $a['id'] === $cash))[0]; check('the line adds up', abs($l['open'] + $l['in'] - $l['out'] - $l['close']) < 0.01 && $l['diff'] !== null, $l);

    /* tickets, matching, refunds */
    $mk = static function (string $pnr, string $st, float $amt, string $utr, array $more = []) use (&$bk, $T): array { $i = (int) Database::insert('bookings', ['pnr' => $pnr, 'contact_phone' => '9000066001', 'contact_country_code' => '91', 'status' => $st, 'total_amount' => $amt, 'source' => 'web', 'confirmed_at' => $T . ' 10:00:00'] + $more); $bk[] = $i;
        $p = (int) Database::insert('payments', ['payment_ref' => 'BK1-' . $i, 'booking_id' => $i, 'amount' => $amt, 'method' => 'upi', 'status' => 'verified', 'utr_number' => $utr, 'verified_at' => $T . ' 11:00:00']); return [$i, $p]; };
    [$b1, $p1] = $mk('SHG-2099-90501', 'confirmed', 2200, 'BK1UTR77');
    [$b2, $p2] = $mk('SHG-2099-90502', 'cancelled', 2200, 'BK1UTR78', ['refund_status' => 'processed', 'refund_amount' => 1650, 'cancelled_at' => $T . ' 12:00:00']);
    Database::insert('refunds', ['booking_id' => $b2, 'amount' => 1650, 'method' => 'upi', 'status' => 'paid', 'paid_at' => $T . ' 13:00:00']);
    $y = MoneyBook::profit($D, $T); check('a cancelled ticket: 2200 in, 1650 back = 550 kept', round($y['ticket'] - $x['ticket'], 2) === 2750.0, $y['in']);
    check('an unmatched online payment is listed', in_array($p1, array_map('intval', array_column(MoneyBook::openPayments($T, $T), 'id')), true));
    check('reference + amount: matched by itself', MoneyBook::matchSure($D, $T, $me) === 1 && !in_array($p1, array_map('intval', array_column(MoneyBook::openPayments($T, $T), 'id')), true));
    check('matching moves no money and confirms nothing', MoneyBook::profit($D, $T)['net'] === $y['net']);
    $e2 = MoneyBook::add(['account_id' => $bank, 'kind' => 'ticket_in', 'entry_date' => $T, 'amount' => '999', 'client_uuid' => $u()], $me);
    refuses('one payment never on two bank lines', static fn() => MoneyBook::match($e2, 'payment', [$p1], $me)); refuses('a bank charge cannot be matched', static fn() => MoneyBook::match($id1b, 'payment', [$p2], $me));
    MoneyBook::match($e2, 'payment', [$p2], $me); MoneyBook::void($e2, 'test', $me); check('taking a line back frees its payment', in_array($p2, array_map('intval', array_column(MoneyBook::openPayments($T, $T), 'id')), true));

    /* desk cost, linked cost once, trip delete guard */
    $dl = static fn(string $cat, float $a, ?int $t): int => (int) Database::insert('counter_day_lines', ['day_key' => $T . '|BKX', 'business_date' => $T, 'desk_key' => 'BKX', 'kind' => 'expense', 'category' => $cat, 'amount' => $a, 'amount_inr' => $a, 'amount_desk' => $a, 'trip_expense_id' => $t, 'created_at' => $T . ' 09:00:00']);
    $r  = (int) Database::scalar('SELECT id FROM routes ORDER BY id LIMIT 1', [], 0);
    $te = (int) Database::insert('trip_expenses', ['route_id' => $r, 'expense_date' => $T, 'diesel' => 8000, 'total' => 8000]);
    $line = $dl('diesel', 8000, $te); $dl('tea', 120, null); $dl('refund', 100, null);
    $z = MoneyBook::profit($D, $T); check('diesel linked to a trip once, tea counts, a refund line does not', round($z['expense'] - $y['expense'], 2) === 8120.0, $z['out']);
    refuses('a cost on a day account is not deleted elsewhere', static fn() => TripExpense::refuseIfOnDayAccount($te));
    $g = 0.0; foreach (MoneyBook::pieces($D, $T, 'day') as [$f1, $t1]) { $g += MoneyBook::profit($f1, $t1)['net']; } check('the days add up to the period', abs($g - $z['net']) < 0.02, $g . ' / ' . $z['net']);
    $pc = MoneyBook::pieces('2026-01-01', '2026-12-31', 'month'); check('a year is 12 months, no gap', count($pc) === 12 && $pc[0][0] === '2026-01-01' && $pc[11][1] === '2026-12-31');

    /* store */
    $sup = StoreBook::addSupplier(['name' => 'BK1 Traders'], $me); $it = StoreBook::saveItem(['name' => 'BK1 Oil', 'unit' => 'litre', 'min_qty' => '5'], $me);
    $s0 = MoneyBook::profit($D, $T)['expense']; $pu = $u(); $bill = ['supplier_id' => $sup, 'bill_no' => 'B-1', 'bill_date' => $T, 'item' => [$it, ''], 'qty' => ['20', ''], 'rate' => ['300', ''], 'client_uuid' => $pu];
    $pid = StoreBook::purchase($bill, $me); check('the same bill form twice: one bill', StoreBook::purchase($bill, $me) === $pid && StoreBook::items()[$it]['left'] === 20.0);
    refuses('the same bill number again is refused', static fn() => StoreBook::purchase(['client_uuid' => $u(), 'bill_no' => 'b- 1'] + $bill, $me));
    check('an unpaid bill is a due, not yet a cost', StoreBook::suppliers()[$sup]['due'] === 6000.0 && MoneyBook::profit($D, $T)['expense'] === $s0);
    MoneyBook::add(['account_id' => $bank, 'kind' => 'supplier', 'supplier_id' => $sup, 'entry_date' => $T, 'amount' => '4000', 'client_uuid' => $u()], $me);
    check('paid 4000: a cost once, 2000 still due', StoreBook::suppliers()[$sup]['due'] === 2000.0 && round(MoneyBook::profit($D, $T)['expense'] - $s0, 2) === 4000.0);
    refuses('more than there is cannot go out', static fn() => StoreBook::move(['item_id' => $it, 'kind' => 'out', 'qty' => '21', 'move_date' => $T], $me));
    $mu = $u(); StoreBook::move(['item_id' => $it, 'kind' => 'out', 'qty' => '15.5', 'move_date' => $T, 'client_uuid' => $mu], $me); check('given out once, though sent twice; low is seen', StoreBook::move(['item_id' => $it, 'kind' => 'out', 'qty' => '15.5', 'move_date' => $T, 'client_uuid' => $mu], $me) === 4.5 && in_array($it, array_map('intval', array_column(StoreBook::low(), 'id')), true));
    refuses('a bill whose goods are gone is not taken back', static fn() => StoreBook::voidPurchase($pid, 'wrong bill', $me));
    check('counting sets what is left', StoreBook::move(['item_id' => $it, 'kind' => 'count', 'qty' => '4', 'move_date' => $T], $me) === 4.0 && StoreBook::items()[$it]['left'] === 4.0);

    /* review findings */
    $c0 = MoneyBook::balance($A($cash), $T); $pay = ['client_uuid' => $u(), 'bill_no' => 'B-2', 'pay_account' => $cash] + $bill; $p2b = StoreBook::purchase($pay, $me); check('paid with the bill', MoneyBook::balance($A($cash), $T) === $c0 - 6000 && StoreBook::suppliers()[$sup]['due'] === 2000.0);
    StoreBook::voidPurchase($p2b, 'wrong bill', $me); check('the bill taken back brings its payment back', MoneyBook::balance($A($cash), $T) === $c0 && StoreBook::suppliers()[$sup]['due'] === 2000.0);
    $i2 = StoreBook::saveItem(['name' => 'BK1 Rope', 'unit' => 'metre', 'min_qty' => '3'], $me); StoreBook::purchase(['client_uuid' => $u(), 'bill_no' => 'B-3', 'bill_date' => $D, 'item' => [$i2], 'qty' => ['20'], 'rate' => ['1']] + $bill, $me); StoreBook::move(['item_id' => $i2, 'kind' => 'out', 'qty' => '5', 'move_date' => $T], $me);
    check("yesterday's count is compared with yesterday's stock", StoreBook::move(['item_id' => $i2, 'kind' => 'count', 'qty' => '20', 'move_date' => $D], $me) === 15.0);
    StoreBook::move(['item_id' => $i2, 'kind' => 'count', 'qty' => '14', 'move_date' => $T], $me); refuses('goods given out before a count are refused', static fn() => StoreBook::move(['item_id' => $i2, 'kind' => 'out', 'qty' => '1', 'move_date' => $D], $me));
    $late = StoreBook::purchase(['client_uuid' => $u(), 'bill_no' => 'B-4', 'bill_date' => $D, 'item' => [$i2], 'qty' => ['7'], 'rate' => ['1']] + $bill, $me); check('an old bill typed after the count leaves the count true', StoreBook::items()[$i2]['left'] === 14.0); StoreBook::voidPurchase($late, 'test', $me); check('...also when it is taken back', StoreBook::items()[$i2]['left'] === 14.0);
    StoreBook::saveItem(['name' => 'BK1 Rope 2', 'unit' => 'metre', 'min_qty' => ''], $me, $i2); check('a renamed item keeps its alert', (float) StoreBook::items()[$i2]['min_qty'] === 3.0);
    $l = array_values(array_filter(MoneyBook::accountLines('2019-01-01', '2019-01-31'), static fn(array $a): bool => (int) $a['id'] === $bank))[0]; check('before the account began: 0, not its opening', $l['open'] === 0.0 && $l['close'] === 0.0);
    $n0 = MoneyBook::profit($D, $T);
    $hb = (int) Database::insert('bookings', ['pnr' => 'SHG-2099-90503', 'contact_phone' => '9000066001', 'contact_country_code' => '91', 'status' => 'cancelled', 'total_amount' => 2200, 'source' => 'web']); $bk[] = $hb;
    Database::insert('payments', ['payment_ref' => 'BK1H', 'booking_id' => $hb, 'amount' => 2200, 'method' => 'bank', 'status' => 'rejected', 'match_hint' => 'icici_paid', 'utr_number' => 'ICICI-BK1']); Database::insert('refunds', ['booking_id' => $hb, 'amount' => 2200, 'method' => 'bank', 'status' => 'paid', 'paid_at' => $T . ' 15:00:00']);
    check('money the bank only held, given back: no loss', MoneyBook::profit($D, $T)['net'] === $n0['net'], MoneyBook::profit($D, $T)['in']);
    [$ob, $op] = $mk('SHG-2099-90504', 'confirmed', 1700, ''); Database::update('payments', ['method' => 'cod', 'gateway_payload' => '{"cod_holder":"online"}'], 'id = :i', ['i' => $op]); check('a boarding balance paid online can be matched', in_array($op, array_map('intval', array_column(MoneyBook::openPayments($T, $T), 'id')), true));
    $n1 = MoneyBook::profit($D, $T); $led = (int) Database::insert('agent_ledger', ['agent_admin_id' => $me, 'account' => 'commission', 'entry_type' => 'adjustment', 'amount' => 5000, 'ref' => 'BONUS BK1', 'created_at' => $T . ' 10:00:00']); $n2 = MoneyBook::profit($D, $T); $led2 = (int) Database::insert('agent_ledger', ['agent_admin_id' => $me, 'account' => 'commission', 'entry_type' => 'adjustment', 'amount' => -900, 'ref' => 'ADVANCE L9', 'created_at' => $T . ' 10:00:00']);
    check('an agent bonus is a cost, a loan is not', round($n2['expense'] - $n1['expense'], 2) === 5000.0 && MoneyBook::profit($D, $T)['expense'] === $n2['expense'], $n2['out']); Database::run("DELETE FROM agent_ledger WHERE id IN ($led, $led2)");
    if (Parcels::hasTable()) { $pn = static fn(string $s): int => (int) Database::insert('parcels', ['travel_date' => $T, 'from_place' => 'A', 'to_place' => 'B', 'sender_name' => 'BK1', 'sender_phone' => '9000066001', 'receiver_name' => 'BK1', 'receiver_phone' => '9000066001', 'items' => 'x', 'amount' => 1000, 'currency' => 'INR', 'pay' => 'to_pay', 'status' => $s, 'created_at' => $D . ' 10:00:00', 'delivered_at' => $s === 'delivered' ? $T . ' 10:00:00' : null]); $n3 = MoneyBook::profit($D, $T); $pn('booked'); $pn('delivered'); check('a parcel paid on delivery counts when delivered', round(MoneyBook::profit($D, $T)['other'] - $n3['other'], 2) === 1000.0); Database::run("DELETE FROM parcels WHERE sender_name = 'BK1'"); }

    /* attendance, payroll */
    $staff = Payroll::addStaff(['full_name' => 'Bk Helper', 'role' => 'helper', 'currency' => 'NPR', 'monthly_salary' => '16000'], $me); $k = 'staff:' . $staff;
    check('attendance saved, and nothing changes the second time', Attendance::save($D, [$k => 'present'], $me) === 1 && Attendance::save($D, [$k => 'present'], $me) === 0); Attendance::save($T, [$k => 'half', 'staff:99999999' => 'present'], $me);
    check('the month is counted', str_contains(Attendance::monthText($staff, '2019-03'), '1.5'), Attendance::monthText($staff, '2019-03'));
    refuses('attendance for tomorrow is refused', static fn() => Attendance::save(addDaysISO(todayISO(), 1), [$k => 'present'], $me));
    Payroll::giveAdvance($staff, ['amount' => '1600', 'given_on' => todayISO()], $me); refuses('currency is not changed under an open advance', static fn() => Payroll::updateStaff($staff, ['full_name' => 'Bk Helper', 'role' => 'helper', 'currency' => 'INR', 'monthly_salary' => '16000'], $me));

    /* refund quote */
    $adv = Database::fetch('SELECT * FROM bookings WHERE id = :i', ['i' => $b1]);
    check('refund quote: full ticket paid = the ticket', AdvancePay::quoteBase($adv) === 2200.0);
    if (AdvancePay::ready()) { Database::update('bookings', ['advance_amount' => 500], 'id = :i', ['i' => $b1]); Database::update('payments', ['amount' => 500], 'id = :i', ['i' => $p1]); check('refund quote: only the advance paid = nothing', AdvancePay::quoteBase(Database::fetch('SELECT * FROM bookings WHERE id = :i', ['i' => $b1])) === 0.0); }
    Database::update('payments', ['status' => 'pending'], 'id = :i', ['i' => $p1]); check('refund quote: nothing received = nothing', AdvancePay::quoteBase(Database::fetch('SELECT * FROM bookings WHERE id = :i', ['i' => $b1])) === 0.0);
} catch (Throwable $e) { check('no error', false, $e->getMessage() . ' @ ' . basename($e->getFile()) . ':' . $e->getLine()); }
foreach (array_reverse($tabs) as $t) { Database::run("DELETE FROM $t WHERE id > :i", ['i' => $top[$t]]); }
foreach ($bk as $i) { foreach (['refunds', 'payments'] as $t) { Database::run("DELETE FROM $t WHERE booking_id = :b", ['b' => $i]); } Database::run('DELETE FROM bookings WHERE id = :b', ['b' => $i]); }
Database::run("DELETE FROM counter_day_lines WHERE desk_key = 'BKX'"); if ($te) { Database::run('DELETE FROM trip_expenses WHERE id = :i', ['i' => $te]); } if ($staff) { Database::run('DELETE FROM staff_advances WHERE staff_id = :i', ['i' => $staff]); Database::run('DELETE FROM staff_members WHERE id = :i', ['i' => $staff]); }
echo "\n$pass ok, $fail failed\n"; exit($fail ? 1 : 0);
