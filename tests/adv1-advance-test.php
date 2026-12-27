<?php
/**
 * =====================================================================
 *  adv1-advance-test.php — pay an ADVANCE (₹100+) to hold the seat
 *  (owner 19-20 Dec 2026). includes/advancepay.php.
 *
 *    • switch OFF: an advance is refused, the full sale is untouched
 *    • sale: pending, advance_amount kept, ONE row asking for the advance,
 *      PaymentAdapters::due / the app pay box = the advance; below the
 *      minimum refused; >= fare = an ordinary full online sale; Nepal never
 *    • office confirms: advance row verified, a NEW cod_pending row for the
 *      rest, is_cod = 1, due = the balance, the ticket says PAY ON BOARDING
 *      for the balance and carries the non-refundable words; confirm twice
 *      adds nothing
 *    • balance settled at boarding: nothing due, ticket PAID
 *    • cancel with only the advance in: refund 0 (non-refundable)
 *    • PaymentRisk: an advance-sized claim is not an AMOUNT_MISMATCH
 *    • static mirrors: pay.php / pay-image / helpers / chalani / reports
 *
 *  Creates rows on a throwaway date and cleans up.
 *      php -c .claude/php-dev.ini tests/adv1-advance-test.php
 * =====================================================================
 */
declare(strict_types=1);
if (PHP_SAPI !== 'cli') { http_response_code(403); exit('CLI only.'); }

require_once dirname(__DIR__) . '/includes/bootstrap.php';
require_once INCLUDE_PATH . '/quickticket.php';
require_once INCLUDE_PATH . '/advancepay.php';
require_once INCLUDE_PATH . '/payadapter.php';
require_once INCLUDE_PATH . '/paymentrisk.php';
foreach (['ticketedit', 'opshub', 'moneysummary'] as $inc) { require_once INCLUDE_PATH . '/' . $inc . '.php'; }

const ADV_PHONE = '9100071';   // + 3 digits

$PASS = 0; $FAIL = 0;
function check(string $l, bool $ok, string $extra = ''): void {
    global $PASS, $FAIL;
    if ($ok) { $PASS++; echo "  \033[32mPASS\033[0m  $l" . ($extra !== '' ? " — $extra" : '') . "\n"; }
    else     { $FAIL++; echo "  \033[31mFAIL\033[0m  $l" . ($extra !== '' ? " — $extra" : '') . "\n"; }
}
function throws(string $l, callable $fn, string $needle = ''): void {
    try { $fn(); check($l . ' (expected a refusal)', false, 'no exception'); }
    catch (Throwable $e) {
        $ok = $needle === '' || stripos($e->getMessage(), $needle) !== false;
        check($l, $ok, '"' . mb_substr($e->getMessage(), 0, 90) . '"');
    }
}

echo "\n=== adv1 — pay an advance, the seat is held, the rest at boarding ===\n\n";

$root = dirname(__DIR__);
$src  = static fn(string $rel): string => (string) @file_get_contents($root . '/' . $rel);

if (!AdvancePay::ready()) {
    check('database/upgrade-2026-12-20-adv1.sql has run (bookings.advance_amount)', false, 'run the migration on this database first');
    echo "\n$PASS passed, $FAIL failed\n"; exit(1);
}

$PINNED = ['advance_pay_on', 'advance_pay_min', 'allow_cod', 'upi_id', 'quick_ticket_customer_on', 'daily_service_on', 'whatsapp_notify_customer',
           'quick_ticket_customer_boarding', 'counter_close_times', 'quick_ticket_max_open', 'cod_otp_on'];
$prior = [];
foreach ($PINNED as $k) { $prior[$k] = Database::fetch('SELECT svalue, stype, sgroup, is_public FROM settings WHERE skey = :k', ['k' => $k]); }
$restore = static function () use ($PINNED, $prior): void {
    foreach ($PINNED as $k) {
        $row = $prior[$k];
        if ($row === null) { try { Database::delete('settings', 'skey = :k', ['k' => $k]); } catch (Throwable $e) {} continue; }
        try {
            Database::update('settings', ['svalue' => (string) $row['svalue'], 'stype' => (string) $row['stype'],
                'sgroup' => (string) $row['sgroup'], 'is_public' => (int) $row['is_public']], 'skey = :k', ['k' => $k]);
        } catch (Throwable $e) {}
    }
    try { Settings::flush(); } catch (Throwable $e) {}
};
Settings::set('advance_pay_on', false, 'bool', 'payment', false);
Settings::set('advance_pay_min', 100, 'int', 'payment', false);
Settings::set('allow_cod', true, 'bool', 'payment', true);
Settings::set('upi_id', 'test@upi', 'string', 'payment', true);
Settings::set('quick_ticket_customer_on', true, 'bool', 'booking', true);
Settings::set('daily_service_on', true, 'bool', 'booking', true);
Settings::set('whatsapp_notify_customer', false, 'bool', 'notify', false);
Settings::set('quick_ticket_customer_boarding', '', 'string', 'booking', false);
Settings::set('counter_close_times', '{}', 'json', 'booking', false);
Settings::set('quick_ticket_max_open', 9, 'int', 'booking', false);
Settings::set('cod_otp_on', false, 'bool', 'payment', false);
Settings::flush();
if (method_exists('Boarding', 'resetCounterClose')) { Boarding::resetCounterClose(); }

$today = todayISO();
$D     = addDaysISO($today, 24);   // inside the public horizon, away from other suites' dates
$cleanup = static function () use ($D): void {
    foreach (Database::fetchAll("SELECT id, pnr FROM bookings WHERE contact_phone LIKE '" . ADV_PHONE . "%'") as $r) {
        $bid = (int) $r['id'];
        foreach (['agent_ledger', 'tickets', 'payments', 'booking_passengers', 'booking_seats', 'booking_legs', 'notifications', 'booking_collections', 'ticket_edit_requests'] as $t) {
            try { Database::delete($t, 'booking_id = :b', ['b' => $bid]); } catch (Throwable $e) {}
        }
        Database::delete('bookings', 'id = :i', ['i' => $bid]);
        @unlink(TICKET_PATH . '/ticket_' . $r['pnr'] . '.png');
        @unlink(TICKET_PATH . '/ticket_' . $r['pnr'] . '.pdf');
        @unlink(INVOICE_PATH . '/invoice_' . $r['pnr'] . '.pdf');
    }
    try { Database::pdo()->exec('DELETE FROM rate_limits'); } catch (Throwable $e) {}
};
$cleanup();
$savedAdmin = $_SESSION[ADMIN_SESSION_KEY] ?? null;
unset($_SESSION[ADMIN_SESSION_KEY]);
$book = static fn(string $tail, array $more = []): array => QuickTicket::sellCustomer(
    ['name' => 'Adv Test', 'phone' => ADV_PHONE . $tail, 'date' => $D, 'direction' => 'toNepal'] + $more, null);
$row  = static fn(string $pnr): array => Database::fetch('SELECT * FROM bookings WHERE pnr = :p', ['p' => $pnr]) ?? [];
$pays = static fn(int $bid): array => Database::fetchAll('SELECT * FROM payments WHERE booking_id = :b ORDER BY id', ['b' => $bid]);

try {
    echo "== switch OFF ==\n";
    throws('an advance is refused while advance_pay_on is OFF', fn() => $book('001', ['advance' => '100']), 'not open');
    $p0 = QuickTicket::plan(['customer' => true, 'date' => $D, 'direction' => 'toNepal']);
    $fare = (float) $p0['fare']['total'];
    check('the fare is above the smallest advance (the suite needs it)', $fare > 100, (string) $fare);

    Settings::set('advance_pay_on', true, 'bool', 'payment', false); Settings::flush();

    echo "\n== the sale ==\n";
    throws('below the minimum (₹50) is refused with the minimum named', fn() => $book('002', ['advance' => '50']), '100');
    $r = $book('003', ['advance' => '150']);
    $b = $row((string) $r['pnr']);
    check('an advance sale is PENDING, not pay-at-boarding', ($b['status'] ?? '') === 'pending' && (int) $b['is_cod'] === 0, (string) ($b['status'] ?? ''));
    check('  advance_amount = 150', abs((float) $b['advance_amount'] - 150) < 0.01, (string) $b['advance_amount']);
    $ps = $pays((int) $b['id']);
    check('  ONE money row, asking ₹150 (upi, pending)', count($ps) === 1 && abs((float) $ps[0]['amount'] - 150) < 0.01 && $ps[0]['status'] === 'pending' && $ps[0]['method'] === 'upi',
        count($ps) . ' row(s)');
    check('  PaymentAdapters::due = the advance', abs(PaymentAdapters::due($b) - 150) < 0.01, (string) PaymentAdapters::due($b));
    check('  the sale answer carries now / balance / the non-refundable words', abs((float) ($r['advance']['now'] ?? 0) - 150) < 0.01
        && abs((float) ($r['advance']['balance'] ?? 0) - ($fare - 150)) < 0.01 && str_contains((string) ($r['advance']['note'] ?? ''), 'फिर्ता हुँदैन'));
    check('  the UPI link asks for ₹150', str_contains((string) ($r['payment']['upiLink'] ?? ''), 'am=150'), (string) ($r['payment']['upiLink'] ?? ''));
    $st = shg_customer_pay_state(BookingService::detail((string) $r['pnr']) ?? []);
    check('  the app pay box asks for ₹150', is_array($st) && abs((float) ($st['due'] ?? 0) - 150) < 0.01, json_encode($st['due'] ?? null));

    $rf = $book('004', ['advance' => (string) $fare]);
    $bf = $row((string) $rf['pnr']);
    check('an "advance" of the whole fare is an ordinary full online sale (no advance kept)', ($bf['status'] ?? '') === 'pending' && $bf['advance_amount'] === null
        && abs((float) $pays((int) $bf['id'])[0]['amount'] - $fare) < 0.01);
    throws('a Nepal number asking for an advance is refused, never turned into pay-at-boarding (owner: India only for now)',
        fn() => $book('005', ['advance' => '200', 'country' => 'NP']), 'India');
    throws('  …and so is Nepal → India', fn() => QuickTicket::sellCustomer(['name' => 'Adv Test', 'phone' => ADV_PHONE . '015', 'date' => $D, 'direction' => 'toIndia', 'advance' => '200'], null), 'India');
    check('  none of the refused asks left a booking', !Database::exists("SELECT 1 FROM bookings WHERE contact_phone IN ('" . ADV_PHONE . "005', '" . ADV_PHONE . "015')"));

    echo "\n== PaymentRisk ==\n";
    Database::update('payments', ['utr_number' => '512345678901', 'claimed_amount' => 150], 'booking_id = :b', ['b' => (int) $b['id']]);
    $risk = PaymentRisk::score((int) $b["id"]) ?? [];
    $codes = array_column((array) ($risk['reasons'] ?? []), 'code');
    check('a ₹150 claim on a ₹150 advance is not AMOUNT_MISMATCH', !in_array('AMOUNT_MISMATCH', $codes, true), implode(',', $codes));
    Database::update('payments', ['claimed_amount' => $fare], 'booking_id = :b', ['b' => (int) $b['id']]);
    $codes2 = array_column((array) ((PaymentRisk::score((int) $b["id"]) ?? [])['reasons'] ?? []), 'code');
    check('  …while a claim that does not match the advance still is', in_array('AMOUNT_MISMATCH', $codes2, true), implode(',', $codes2));
    Database::update('payments', ['claimed_amount' => 150], 'booking_id = :b', ['b' => (int) $b['id']]);

    echo "\n== the office confirms the advance ==\n";
    $adminId = (int) Database::scalar("SELECT id FROM admins WHERE role IN ('superadmin','admin') ORDER BY id LIMIT 1", [], 0);
    BookingService::confirm((int) $b['id'], $adminId, 'adv1 test');
    $b2 = $row((string) $r['pnr']); $ps2 = $pays((int) $b['id']);
    check('the booking is CONFIRMED and now pay-at-boarding (is_cod = 1)', $b2['status'] === 'confirmed' && (int) $b2['is_cod'] === 1);
    check('  the advance row is verified', $ps2[0]['status'] === 'verified' && abs((float) $ps2[0]['amount'] - 150) < 0.01);
    check('  a NEW cod_pending row for the rest', count($ps2) === 2 && $ps2[1]['status'] === 'cod_pending' && $ps2[1]['method'] === 'cod'
        && abs((float) $ps2[1]['amount'] - ($fare - 150)) < 0.01, count($ps2) . ' rows');
    check('  due = the balance', abs(PaymentAdapters::due($b2) - ($fare - 150)) < 0.01, (string) PaymentAdapters::due($b2));
    check('  CodPayClaim sees the balance row (pay online before boarding)', CodPayClaim::eligible($b2));
    BookingService::confirm((int) $b['id'], $adminId, 'again');
    check('  confirming twice adds nothing', count($pays((int) $b['id'])) === 2);
    $tb = $b2; $tb['verified_paid'] = AdvancePay::verified((int) $b['id']);
    $pw = Ticket::payWords($tb);
    check('  the ticket says PAY ON BOARDING for the balance', $pw['state'] === 'board' && str_contains(json_encode($pw['band'], JSON_UNESCAPED_UNICODE), indianNumber($fare - 150)), $pw['word']);
    check('  the ticket note names the advance and that it is not refunded', str_contains(Ticket::ticketNote($b2), 'अग्रिम INR 150') && str_contains(Ticket::ticketNote($b2), 'फिर्ता हुँदैन'), Ticket::ticketNote($b2));
    check('  an audit row records the balance', Database::exists("SELECT 1 FROM audit_logs WHERE action = 'booking.advance_balance' AND entity_id = :p", ['p' => $b2['pnr']]));

    echo "\n== review fixes ==\n";
    check('points / referral / counter commission wait for the balance (not paid on the advance)', str_contains($src('includes/booking.php'), 'if (!$isCod && (!$advRow || $advFull)) {'));
    $ledN = (int) Database::scalar('SELECT COUNT(*) FROM agent_ledger WHERE booking_id = :b', ['b' => (int) $b['id']], 0);
    check('  no ledger row was written for the advance booking at confirm', $ledN === 0, (string) $ledN);
    BookingService::reject((int) $b['id'], $adminId, 'adv1 test reject');
    BookingService::confirm((int) $b['id'], $adminId, 'adv1 test re-approve');
    $psR = $pays((int) $b['id']);
    check('reject + approve again: the advance row is verified again (it came in), the balance waits', count($psR) === 2 && $psR[0]['status'] === 'verified'
        && $psR[1]['status'] === 'cod_pending' && abs(AdvancePay::verified((int) $b['id']) - 150) < 0.01, implode(',', array_column($psR, 'status')));
    check('  due is still only the balance', abs(PaymentAdapters::due($row((string) $r['pnr'])) - ($fare - 150)) < 0.01);
    $advRowNow = Database::fetch("SELECT * FROM payments WHERE booking_id = :b ORDER BY id ASC LIMIT 1", ['b' => (int) $b['id']]) ?? [];
    check('  the re-approved advance row names the approver and carries no reject reason', (int) $advRowNow['verified_by'] === $adminId && trim((string) ($advRowNow['reject_reason'] ?? '')) === '');

    BookingService::reject((int) $b['id'], $adminId, 'adv1 test reject 2');
    $newUtr = '6' . substr((string) (time() * 13), -11);
    BookingService::submitPaymentProof((string) $r['pnr'], ['utr' => $newUtr, 'payerName' => 'Adv Test', 'method' => 'upi']);
    $psP = $pays((int) $b['id']);
    check('rejected after confirm + new proof: the proof lands on the ADVANCE row, not the balance row',
        ($psP[0]['utr_number'] ?? '') === $newUtr && $psP[0]['status'] === 'pending' && ($psP[1]['utr_number'] ?? '') !== $newUtr, implode(',', array_column($psP, 'status')));
    BookingService::confirm((int) $b['id'], $adminId, 'adv1 test approve after new proof');
    $psQ = $pays((int) $b['id']);
    check('  approve: the advance row with the new proof is verified, the balance waits for cash', $psQ[0]['status'] === 'verified' && $psQ[0]['utr_number'] === $newUtr
        && $psQ[1]['status'] === 'cod_pending' && count($psQ) === 2, implode(',', array_column($psQ, 'status')));

    check('refund base never exceeds what the ticket is still worth (seats cancelled before)', abs(AdvancePay::refundBase(['advance_amount' => 100, 'total_amount' => 1000], 3000) - 900) < 0.01
        && abs(AdvancePay::refundBase(['advance_amount' => 100, 'total_amount' => 3000], 3000) - 2900) < 0.01);
    $rq = $book('011', ['advance' => '150']);
    $bq = $row((string) $rq['pnr']);
    TicketEdit::correctFare((int) $bq['id'], 150, null, $adminId, 'adv1 test fare = advance');
    BookingService::confirm((int) $bq['id'], $adminId, 'adv1 test');
    $bq2 = $row((string) $rq['pnr']);
    check('an advance that covers the corrected fare opens no balance: confirmed, paid, not pay-at-boarding', $bq2['status'] === 'confirmed' && (int) $bq2['is_cod'] === 0
        && count($pays((int) $bq['id'])) === 1 && PaymentAdapters::due($bq2) < 0.01);
    check('  …and then the rewards run at confirm (no settle will come)', str_contains($src('includes/booking.php'), 'if (!$isCod && (!$advRow || $advFull)) {'));

    $rp = $book('008', ['advance' => '120']);
    $bp = $row((string) $rp['pnr']);
    TicketEdit::correctFare((int) $bp['id'], $fare + 300, null, $adminId, 'adv1 test fare');
    $pp = $pays((int) $bp['id']);
    check('a fare correction before confirm leaves the advance row at the advance', count($pp) === 1 && abs((float) $pp[0]['amount'] - 120) < 0.01, (string) ($pp[0]['amount'] ?? ''));
    BookingService::confirm((int) $bp['id'], $adminId, 'adv1 test');
    check('  …and the balance opened at confirm follows the new fare', abs((float) $pays((int) $bp['id'])[1]['amount'] - ($fare + 300 - 120)) < 0.01);

    $rt = $book('009', ['advance' => '110']);
    $bt = $row((string) $rt['pnr']);
    $adminRow = Database::fetch('SELECT * FROM admins WHERE id = :i', ['i' => $adminId]) ?? ['id' => $adminId];
    Database::update('payments', ['utr_number' => '5' . substr((string) (time() * 7), -11), 'payer_name' => 'Adv Test', 'claimed_amount' => 110], 'booking_id = :b', ['b' => (int) $bt['id']]);
    $rk = PaymentRisk::score((int) $bt['id']) ?? [];
    check('  (the tick test payment is low risk, like a clean UTR proof)', in_array((string) ($rk['level'] ?? ''), ['low', 'skip'], true), (string) ($rk['level'] ?? '') . ' ' . implode(',', array_column((array) ($rk['reasons'] ?? []), 'code')));
    OpsHub::markPaid((int) $bt['id'], 'Cash', null, 'adv1 test', $adminRow);
    $bt2 = $row((string) $rt['pnr']);
    check('a chalani tick on a pending advance booking confirms it AND collects the balance (nothing left owed)',
        $bt2['status'] === 'confirmed' && PaymentAdapters::due($bt2) < 0.01 && abs(AdvancePay::verified((int) $bt['id']) - $fare) < 0.01, (string) PaymentAdapters::due($bt2));
    $colAmt = (float) Database::scalar('SELECT amount FROM booking_collections WHERE booking_id = :b', ['b' => (int) $bt['id']], 0);
    check('  the tick records the cash it took = fare - the advance (not the whole fare)', abs($colAmt - ($fare - 110)) < 0.01, (string) $colAmt);
    $ms = MoneySummary::window($D, $D);
    check('cash and online split: the settled ticket counts the advance online, only the rest as cash', str_contains($src('includes/moneysummary.php'), "\$out['collectedCash'] += \$amt - \$onIn;")
        && str_contains($src('admin/accounting.php'), '$collectByMethod[$key][\'amount\'] += $amt - $onIn - $csIn;') && str_contains($src('includes/chalanipng.php'), "av.method <> 'cod'"));

    $r2 = $book('010', ['advance' => '100', 'seats' => 2]);
    $b2s = $row((string) $r2['pnr']);
    BookingService::confirm((int) $b2s['id'], $adminId, 'adv1 test 2 seats');
    $seat = (string) Database::scalar('SELECT seat_no FROM booking_seats WHERE booking_id = :b AND released_at IS NULL ORDER BY seat_no LIMIT 1', ['b' => (int) $b2s['id']], '');
    $tot2 = (float) $b2s['total_amount'];
    BookingService::cancelSeat((int) $b2s['id'], $seat, $adminId, 'adv1 test');
    $b2c = $row((string) $r2['pnr']); $p2c = $pays((int) $b2s['id']);
    check('one seat of two cancelled: no refund on the advance', (float) ($b2c['refund_amount'] ?? 0) < 0.01, (string) ($b2c['refund_amount'] ?? ''));
    check('  the open balance = the new fare - the advance', abs((float) end($p2c)['amount'] - ((float) $b2c['total_amount'] - 100)) < 0.01 && (float) $b2c['total_amount'] < $tot2,
        (string) end($p2c)['amount'] . ' / ' . (string) $b2c['total_amount']);

    echo "\n== cancel with only the advance in ==\n";
    $rc = $book('006', ['advance' => '100']);
    $bc = $row((string) $rc['pnr']);
    BookingService::confirm((int) $bc['id'], $adminId, 'adv1 cancel test');
    $can = BookingService::cancel((string) $bc['pnr'], 'test', false);
    $bc2 = $row((string) $bc['pnr']);
    check('the advance is never refunded (refund 0)', (float) ($bc2['refund_amount'] ?? 0) < 0.01, (string) ($bc2['refund_amount'] ?? ''));

    echo "\n== the balance is paid at boarding ==\n";
    BookingService::settleCod((int) $b['id'], $adminId, 'adv1 test cash');
    $b3 = $row((string) $r['pnr']);
    check('nothing is due after the cash', PaymentAdapters::due($b3) < 0.01);
    $tb3 = $b3; $tb3['verified_paid'] = AdvancePay::verified((int) $b['id']);
    check('  the ticket says PAID', Ticket::payWords($tb3)['state'] === 'paid');
    check('  the money adds up to the fare', abs(AdvancePay::verified((int) $b['id']) - $fare) < 0.01);

    echo "\n== static mirrors ==\n";
    check('pay.php and pay-image.php ask a pending advance booking for the advance', substr_count($src('pay.php') . $src('pay-image.php'), 'AdvancePay::dueNow($booking, $paid)') === 2);
    check('the app pay state uses the advance', str_contains($src('includes/helpers.php'), 'AdvancePay::dueNow($detail, $paid)'));
    check('chalani: the advance shows online and leaves the boarding due', str_contains($src('includes/chalanipng.php'), 'AS adv_paid') && str_contains($src('includes/chalanipng.php'), '$farePer($r) - $advPart($r)'));
    check('reports subtract the advance from cash owed', str_contains($src('admin/accounting.php'), 'AdvancePay::dueSql') && str_contains($src('includes/moneysummary.php'), 'adv1') && str_contains($src('admin/payments.php'), 'AdvancePay::dueSql'));
    check('the 80mm slip never prints PAID for an advance alone', str_contains(($src('admin/ticket-80mm.php') . $src('includes/slip80.php')), "\$paid  = \$adv80['due'] <= 0.009;"));
    check('the card sends the advance and shows the amount box (ES5, no innerHTML)', str_contains($src('assets/js/43-onetap.js'), "if (advOk()) body.advance = String(advNow());")
        && str_contains($src('assets/js/43-onetap.js'), "el.adv = h('div', { 'class': 'ot-adv', hidden: true });"));
    check('the pay page names the advance, the balance and the no-refund rule', str_contains($src('includes/paypage-view.php'), 'AdvancePay::NO_REFUND') && str_contains($src('smartpay.php'), 'AdvancePay::NO_REFUND'));
    check('the card hides the amount box once the ticket is out, and its lines are divs (views.css hides p in .qt-banner)',
        str_contains($src('assets/css/onetap.css'), '.ot.is-done .ot-adv{display:none!important}') && str_contains($src('assets/js/43-onetap.js'), "el.advLeft = h('div', { 'class': 'ot-adv-left' });"));
    echo "\n== hf1: the ticket card leads the customer home ==\n";
    $tpl = $src('app.template.html');
    $iCard = strpos($tpl, "hc.add('ot-cust-on', 'ot-pre')"); $iSj = strpos($tpl, '<!--sajilo--><div id="sjCust"');
    check('the card\'s place is set before the Sajilo card is drawn (same gate as shgOneTapCust: switch + not staff)', $iCard !== false && $iSj !== false && $iCard < $iSj
        && str_contains($tpl, "(B.staff && B.staff.canSell)) return; hc.add('ot-cust-on', 'ot-pre');"));
    check('  the card comes first (order -10, the Sajilo card is -9) - and so does the own-seat form when chosen', str_contains($src('assets/css/onetap.css'), '#otMore{order:-10 !important}') && str_contains($src('assets/css/onetap.css'), '#smartBook{order:-10 !important}'));
    check('  its room is kept until the script draws it (no jump), and a failed script gives the old form back',
        str_contains($src('assets/css/onetap.css'), 'html.ot-pre #otCard:not([data-ready]){display:block!important;min-height:808px}') && str_contains($tpl, 'give the old form back'));
    check('  the "1 Name 2 Mobile 3 One tap" steps and the extra Book button go when the card is above', str_contains($src('assets/css/onetap.css'), 'html.ot-cust-on #sjCust .sj-page > .sj-todo,html.ot-cust-on #sjCust .sj-page > .sj-cta{display:none!important}'));
    $iQt = strpos($tpl, 'id="quick-ticket"'); $iHero = strpos($tpl, 'id="hero3d"');
    check('  the card\'s markup comes first in #view-home, before the top card\'s drawing script and the 3D hero (it paints in the first frame - LCP)', $iQt !== false && $iHero !== false && $iQt < $iSj && $iSj < $iHero);
    check('  first-frame rules ride in the page (the copied first-paint styles are taken with scripts off): flex order, top card hidden (visibility - 41-sajilo sets display inline) until the card is parsed',
        str_contains($tpl, 'html.ot-pre #view-home.active{display:flex!important;flex-direction:column}') && str_contains($tpl, 'html.ot-pre:not(.ot-shown) #view-home>.sj{visibility:hidden!important}')
        && str_contains($tpl, "d.documentElement.classList.add('ot-shown');"));
    check('  <html> never carries an input\'s class: .ot-in there squeezed the whole page by 16px a side (20-25 Dec 2026)', !str_contains($tpl, "documentElement.classList.add('ot-in')"));
    check('  the page knows the advance switch from the first frame (public setting)', str_contains($src('includes/settings.php'), "\$out['advance_pay_on']  = self::getBool('advance_pay_on', false);"));
    check('the switch ships OFF in the migration and on the easy settings page', str_contains($src('database/upgrade-2026-12-20-adv1.sql'), "('advance_pay_on', '0')")
        && str_contains($src('admin/easy-settings.php'), "'advance_pay_on'          => ["));
} catch (Throwable $e) {
    check('suite ran without an unexpected exception', false, get_class($e) . ': ' . $e->getMessage() . ' @ ' . basename($e->getFile()) . ':' . $e->getLine());
} finally {
    $cleanup();
    $restore();
    if ($savedAdmin !== null) { $_SESSION[ADMIN_SESSION_KEY] = $savedAdmin; }
}

echo "\n----------------------------------------\n";
echo "$PASS passed, $FAIL failed\n";
exit($FAIL === 0 ? 0 : 1);
