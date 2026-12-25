<?php
/**
 * tests/tix1-ticketing-test.php - release tix1 (24 Dec 2026), bus ticketing only.
 *
 *   A  a bus already past its first town still sells ONLINE from the pickups ahead, and only from those
 *   B  one seat off a pay-on-bus ticket: the cash to collect follows; a refund already paid is not rewritten
 *   C  the message that carries the ticket: date, time, pickup, seat, money due, one link; SMS as well as WhatsApp
 *   D  moving off a cancelled bus, no-show mark cleared, a stop the new line does not serve is named
 *   F  what the review before going live found: a lost answer never makes a third ticket, a hold that ran out can be taken
 *      again, a late bus still takes passengers, no "ticket changed" text for money, the pickup hour is never lost
 *   E  the one-tap card: never sells the plan of the previous tap; foreign numbers are refused whole
 *
 * Rows of its own, removed at the end. Test database only.
 *   php -c .claude/php-dev.ini tests/tix1-ticketing-test.php
 */
declare(strict_types=1);
if (PHP_SAPI !== 'cli') { http_response_code(403); exit('CLI only.'); }
require_once dirname(__DIR__) . '/includes/bootstrap.php';
foreach (['quickticket', 'ticketactions', 'scangate', 'boarding', 'ticketsync', 'ticketrequests', 'busroutine'] as $f) { if (is_file(INCLUDE_PATH . "/$f.php")) { require_once INCLUDE_PATH . "/$f.php"; } }
if (stripos(DB_NAME, 'test') === false) { exit("Refusing to run: not a test database.\n"); }

$pass = 0; $fail = 0;
function check(string $l, bool $ok, string $x = ''): void
{
    global $pass, $fail;
    $ok ? $pass++ : $fail++;
    echo ($ok ? '  PASS  ' : '  FAIL  ') . $l . ($ok || $x === '' ? '' : " - $x") . "\n";
}
function refusal(callable $fn): string { try { $fn(); return ''; } catch (Throwable $e) { return get_class($e) . ': ' . $e->getMessage(); } }

const TX_PHONE = '91000473';
$root  = dirname(__DIR__);
$today = todayISO();
$D     = addDaysISO($today, 51);
$D2    = addDaysISO($today, 52);
$pins  = ['allow_cod' => ['1', 'bool'], 'quick_ticket_customer_on' => ['1', 'bool'], 'counter_close_times' => ['{}', 'json'], 'sales_close_clock' => ['{}', 'json'],
          'boarding_cutoff_minutes' => ['0', 'int'], 'cod_otp_on' => ['0', 'bool'], 'sell_after_origin_on' => ['1', 'bool'], 'advance_pay_on' => ['0', 'bool'],
          'quick_ticket_max_open' => ['20', 'int'], 'booking_horizon_days' => ['60', 'int'], 'daily_service_on' => ['1', 'bool']];
$prior = [];
foreach (array_keys($pins) as $k) { $prior[$k] = Database::fetch('SELECT svalue, stype FROM settings WHERE skey = :k', ['k' => $k]); }
$staff = Database::fetch("SELECT * FROM admins WHERE role = 'superadmin' AND is_active = 1 ORDER BY id LIMIT 1");
$r2    = Database::fetch("SELECT * FROM routes WHERE route_code = 'r2'");
$rid   = (int) $r2['id'];
$stops = Database::fetchAll("SELECT id, stop_name, stop_time, is_active FROM route_stops WHERE route_id = :r AND stop_type = 'boarding' ORDER BY sort_order, id", ['r' => $rid]);
$todayRow = Database::fetch('SELECT id, status, is_blocked, dep_time_override, delay_minutes FROM schedules WHERE route_id = :r AND travel_date = :d AND slot = 1', ['r' => $rid, 'd' => $today]);
$made = [];
$fresh = static function (): void {
    Settings::flush(); Boarding::flush();
    if (method_exists('Boarding', 'resetCounterClose')) { Boarding::resetCounterClose(); }
};
$cleanup = static function () use (&$made, $prior, $r2, $rid, $stops, $todayRow, $today, $fresh): void {
    foreach (Database::fetchAll('SELECT id, pnr FROM bookings WHERE contact_phone LIKE :p', ['p' => TX_PHONE . '%']) as $b) {
        foreach (glob(TICKET_PATH . '/ticket_' . $b['pnr'] . '*') ?: [] as $f) { @unlink($f); }
        foreach (['payment_reviews', 'agent_ledger', 'booking_collections', 'refunds', 'payments', 'tickets', 'message_logs', 'notifications', 'booking_seats', 'booking_passengers', 'booking_legs'] as $t) {
            try { Database::run("DELETE FROM $t WHERE booking_id = :b", ['b' => (int) $b['id']]); } catch (Throwable $e) {}
        }
        Database::delete('bookings', 'id = :i', ['i' => (int) $b['id']]);
    }
    $tr = (int) Database::scalar("SELECT id FROM routes WHERE route_code = 'tixtmp'", [], 0);
    if ($tr > 0) { foreach (['schedules', 'route_stops'] as $t) { Database::delete($t, 'route_id = :r', ['r' => $tr]); } Database::delete('routes', 'id = :r', ['r' => $tr]); }
    Database::update('routes', ['dep_time' => $r2['dep_time']], 'id = :i', ['i' => $rid]);
    foreach ($stops as $s) { Database::update('route_stops', ['stop_time' => $s['stop_time']], 'id = :i', ['i' => (int) $s['id']]); }
    if ($todayRow !== null) { Database::update('schedules', ['status' => $todayRow['status'], 'is_blocked' => $todayRow['is_blocked'], 'dep_time_override' => $todayRow['dep_time_override']], 'id = :i', ['i' => (int) $todayRow['id']]); }
    else { try { Database::run('DELETE FROM schedules WHERE route_id = :r AND travel_date = :d AND slot = 1', ['r' => $rid, 'd' => $today]); } catch (Throwable $e) {} }
    foreach ($made as $sid => $st) { Database::update('schedules', ['status' => $st], 'id = :i', ['i' => $sid]); }
    foreach ($prior as $k => $row) {
        if ($row === null) { Database::delete('settings', 'skey = :k', ['k' => $k]); }
        else { Database::update('settings', ['svalue' => $row['svalue'], 'stype' => $row['stype']], 'skey = :k', ['k' => $k]); }
    }
    try { Database::run('DELETE FROM rate_limits'); } catch (Throwable $e) {}
    $fresh();
};
register_shutdown_function($cleanup);
$cleanup();
foreach ($pins as $k => [$v, $t]) { Settings::set($k, $v, $t, 'booking', false); }
$fresh();
$adminOn  = static function () use ($staff): void { $_SESSION['shg_admin'] = ['id' => (int) $staff['id'], 'username' => $staff['username'], 'full_name' => $staff['full_name'], 'role' => 'superadmin', 'permissions' => [], 'last_seen' => time()]; };
$adminOff = static function (): void { unset($_SESSION['shg_admin']); };
$seatsOn  = static function (int $scheduleId, int $n): array {
    $free = [];
    $av = Seats::availabilityForSchedule($scheduleId);
    foreach ($av['available'] ?? [] as $s) { $free[] = is_array($s) ? (string) ($s['id'] ?? $s['seat'] ?? '') : (string) $s; }
    return array_slice($free, 0, $n);
};
$n = 0;
$web = static function (string $date, string $stop, int $seats) use (&$n, $rid): array {
    $n++;
    $phone = TX_PHONE . sprintf('%02d', $n);
    return QuickTicket::sellCustomer(['name' => 'Tix Passenger ' . chr(64 + $n), 'phone' => $phone, 'country' => 'IN', 'date' => $date, 'direction' => 'toNepal', 'boarding' => $stop, 'seats' => $seats, 'gender' => 'M'], ['id' => 0, 'phone' => $phone, 'name' => 'Tix']);
};

try {
    echo "\nA  a bus on the road\n";
    $adminOff();
    [$gone, $ahead] = [$stops[1] ?? $stops[0], end($stops)];
    foreach ($stops as $s) { if (stripos((string) $s['stop_name'], 'Nana Chiloda') !== false) { $ahead = $s; } }
    Database::update('routes', ['dep_time' => '05:00:00'], 'id = :i', ['i' => $rid]);
    foreach ($stops as $s) { Database::update('route_stops', ['stop_time' => (int) $s['id'] === (int) $ahead['id'] ? '23:58:00' : '05:01:00'], 'id = :i', ['i' => (int) $s['id']]); }
    $sch = Seats::schedule($rid, $today);
    $state = static function (string $st) use ($sch, $fresh): void { Database::update('schedules', ['status' => $st, 'is_blocked' => 0, 'dep_time_override' => null], 'id = :i', ['i' => (int) $sch['id']]); $fresh(); };
    if (date('H:i') < '05:05' || date('H:i') > '23:54') {
        echo "  (skipped: runs only 05:05 - 23:54)\n";
    } else {
        $state('departed');
        $res = null; $e = refusal(function () use (&$res, $web, $today, $ahead): void { $res = $web($today, (string) $ahead['stop_name'], 1); });
        check('departed from its first town: a customer still buys at a pickup that is ahead', $e === '' && ($res['pnr'] ?? '') !== '', $e);
        check('...on today\'s bus, not tomorrow\'s', $res !== null && (string) Database::scalar('SELECT l.travel_date FROM booking_legs l JOIN bookings b ON b.id = l.booking_id WHERE b.pnr = :p', ['p' => $res['pnr']], '') === $today);
        $g = null; $e = refusal(function () use (&$g, $web, $today, $gone): void { $g = $web($today, (string) $gone['stop_name'], 1); });
        $gs = $g === null ? '' : (string) Database::scalar('SELECT l.boarding_stop FROM booking_legs l JOIN bookings b ON b.id = l.booking_id WHERE b.pnr = :p', ['p' => $g['pnr']], '');
        check('...and never gets a ticket from a pickup already passed', $gs === '' || !str_contains($gs, (string) $gone['stop_name']), $gs . $e);
        check('the engine itself refuses that pickup', Boarding::status($rid, $today, (string) $gone['stop_name'])['open'] === false);
        check('the crew or the office hears of a ticket sold on the road', $res !== null && Database::exists("SELECT 1 FROM automation_log WHERE dedupe_key = :k", ['k' => 'latesale:' . $res['pnr']]));
        $rb = (int) Database::scalar('SELECT id FROM bookings WHERE pnr = :p', ['p' => (string) ($res['pnr'] ?? '')], 0);
        check('...and that buyer is not told "this bus has already left"', TicketRequests::nextDeparture($rb) !== null);
        check('...until their own pickup has passed', TicketRequests::nextDeparture($rb, time() + 86400) === null);
        $f = Seats::schedule($rid, $D); $made[(int) $f['id']] = (string) $f['status'];
        Database::update('schedules', ['status' => 'departed'], 'id = :i', ['i' => (int) $f['id']]);
        check('a future day marked departed by hand stays closed', refusal(static fn() => $web($D, (string) $ahead['stop_name'], 1)) !== '');
        Database::update('schedules', ['status' => 'scheduled'], 'id = :i', ['i' => (int) $f['id']]);
        $state('arrived');
        check('an arrived bus sells nothing', refusal(static fn() => $web($today, (string) $ahead['stop_name'], 1)) !== '');
        $state('cancelled');
        check('a cancelled bus sells nothing', refusal(static fn() => $web($today, (string) $ahead['stop_name'], 1)) !== '');
        $state('departed'); Settings::set('sell_after_origin_on', '0', 'bool', 'booking', false); $fresh();
        check('switch sell_after_origin_on = 0 brings the old rule back', str_contains(refusal(static fn() => $web($today, (string) $ahead['stop_name'], 1)), 'departed'));
        Settings::set('sell_after_origin_on', '1', 'bool', 'booking', false); $fresh();
    }

    echo "\nB  money when one seat is cancelled\n";
    $a  = $web($D, (string) $ahead['stop_name'], 2);
    $id = (int) Database::scalar('SELECT id FROM bookings WHERE pnr = :p', ['p' => $a['pnr']], 0);
    $adminOn();
    $before = Database::fetch('SELECT total_amount FROM bookings WHERE id = :i', ['i' => $id]);
    $seat   = (string) Database::scalar('SELECT seat_no FROM booking_seats WHERE booking_id = :b AND released_at IS NULL ORDER BY id LIMIT 1', ['b' => $id], '');
    check('fixture: a two-seat pay-on-bus ticket', $seat !== '' && Database::exists("SELECT 1 FROM payments WHERE booking_id = :b AND status = 'cod_pending'", ['b' => $id]));
    BookingService::cancelSeat($id, $seat, (int) $staff['id'], 'test');
    $after = (float) Database::scalar('SELECT total_amount FROM bookings WHERE id = :i', ['i' => $id], 0);
    $due   = (float) Database::scalar("SELECT amount FROM payments WHERE booking_id = :b AND status = 'cod_pending' ORDER BY id DESC LIMIT 1", ['b' => $id], -1);
    check('the ticket is cheaper and the cash to collect on the bus is the new total', $after < (float) $before['total_amount'] && abs($due - $after) < 0.01, "total {$before['total_amount']} -> $after, due $due");
    $last = (string) Database::scalar('SELECT seat_no FROM booking_seats WHERE booking_id = :b AND released_at IS NULL LIMIT 1', ['b' => $id], '');
    BookingService::forceCancel($id, 'test');
    check('a force-cancelled ticket leaves no cash open', !Database::exists("SELECT 1 FROM payments WHERE booking_id = :b AND status = 'cod_pending'", ['b' => $id]));

    $p  = QuickTicket::sell(['name' => 'Tix Paid', 'phone' => TX_PHONE . '80', 'date' => $D, 'direction' => 'toNepal', 'pay' => 'cash', 'seats' => 2], $staff);
    $pid = (int) $p['bookingId'];
    $cols = array_column(Database::fetchAll('SHOW COLUMNS FROM bookings'), 'Field');
    if (in_array('refund_status', $cols, true) && in_array('refund_amount', $cols, true)) {
        Database::update('bookings', ['refund_status' => 'processed', 'refund_amount' => 123.0], 'id = :i', ['i' => $pid]);
        BookingService::cancelSeat($pid, (string) $p['seats'][0], (int) $staff['id'], 'test');
        $rf = Database::fetch('SELECT refund_status, refund_amount FROM bookings WHERE id = :i', ['i' => $pid]);
        check('a refund already paid out stays as recorded', $rf['refund_status'] === 'processed' && (float) $rf['refund_amount'] === 123.0, json_encode($rf));
    } else { check('refund columns exist on bookings', false, implode(',', $cols)); }

    echo "\nC  the message with the ticket\n";
    $c  = $web($D, (string) $ahead['stop_name'], 1);
    $cb = BookingService::findByPnr($c['pnr']);
    $l  = TicketActions::links($cb);
    $wa = rawurldecode((string) $l['wa']); $sms = rawurldecode((string) $l['sms']);
    $seatLabel = Seats::displayLabel((string) Database::scalar('SELECT seat_no FROM booking_seats WHERE booking_id = :b LIMIT 1', ['b' => (int) $cb['id']], ''));
    check('WhatsApp text names the ticket, the pickup and the seat', str_contains($wa, $c['pnr']) && str_contains($wa, 'Nana Chiloda') && str_contains($wa, $seatLabel), $wa);
    check('...and the money still to pay', preg_match('/' . number_format((float) $cb['total_amount']) . '|' . (int) $cb['total_amount'] . '/', $wa) === 1, $wa);
    check('the SMS goes to the passenger\'s own number and carries one link', preg_match('~^sms:\+91' . $cb['contact_phone'] . '\?&body=~', $sms) === 1 && substr_count($sms, 'http') === 1, $sms);

    echo "\nD  moving a ticket\n";
    $m   = QuickTicket::sell(['name' => 'Tix Move', 'phone' => TX_PHONE . '81', 'date' => $D, 'direction' => 'toNepal', 'pay' => 'cash'], $staff);
    $mid = (int) $m['bookingId'];
    $sid = (int) Database::scalar('SELECT schedule_id FROM booking_legs WHERE booking_id = :b', ['b' => $mid], 0);
    $made[$sid] = (string) Database::scalar('SELECT status FROM schedules WHERE id = :s', ['s' => $sid], 'scheduled');
    Database::update('booking_passengers', ['no_show_at' => date('Y-m-d H:i:s'), 'boarded_at' => date('Y-m-d H:i:s')], 'booking_id = :b', ['b' => $mid]);
    Database::update('schedules', ['status' => 'cancelled'], 'id = :i', ['i' => $sid]);
    $to  = Seats::schedule($rid, $D2);
    $use = $seatsOn((int) $to['id'], 1);
    $e   = refusal(static fn() => BookingService::rebookLeg($mid, (int) $to['id'], $use, $D2, (int) $staff['id'], 'bus cancelled', 'outbound', true));
    check('a passenger of a cancelled bus can be moved to another day', $e === '' && (string) Database::scalar('SELECT travel_date FROM booking_legs WHERE booking_id = :b', ['b' => $mid], '') === $D2, $e . ' seats=' . implode(',', $use));
    check('the old no-show mark does not travel along', !Database::exists('SELECT 1 FROM booking_passengers WHERE booking_id = :b AND no_show_at IS NOT NULL', ['b' => $mid]));
    check('...nor an "on board" mark made on the list (tix2)', !Database::exists('SELECT 1 FROM booking_passengers WHERE booking_id = :b AND boarded_at IS NOT NULL', ['b' => $mid]));
    // another line that calls at the same town at its own hour
    $copy = array_diff_key(Database::fetch('SELECT * FROM routes WHERE id = :i', ['i' => $rid]), ['id' => 1, 'created_at' => 1, 'updated_at' => 1]);
    $tmpRoute = (int) Database::insert('routes', ['route_code' => 'tixtmp', 'is_active' => 0] + $copy);
    Database::insert('route_stops', ['route_id' => $tmpRoute, 'stop_type' => 'boarding', 'stop_name' => (string) $ahead['stop_name'], 'stop_time' => '21:15:00', 'sort_order' => 1, 'is_active' => 1]);
    $fresh();
    $tmpSch = Seats::schedule($tmpRoute, $D2);
    $lid = (int) Database::scalar('SELECT id FROM booking_legs WHERE booking_id = :b', ['b' => $mid], 0);
    Database::update('booking_legs', ['boarding_stop' => $ahead['stop_name'] . ' @ 23:00'], 'id = :i', ['i' => $lid]);
    $ls = new ReflectionMethod('BookingService', 'legStopsOn');
    $ls->setAccessible(true);
    $new = $ls->invoke(null, (int) $to['id'], (int) $tmpSch['id'], $lid);
    check('another bus line, same town: the ticket gets that line\'s own hour', ($new['boarding_stop'] ?? '') === $ahead['stop_name'] . ' @ 21:15', json_encode($new, JSON_UNESCAPED_UNICODE));
    check('the same line changes nothing', $ls->invoke(null, (int) $to['id'], (int) $to['id'], $lid) === []);
    check('a stop the bus serves gives no warning', BookingService::stopWarning($mid) === '', BookingService::stopWarning($mid));
    Database::update('booking_legs', ['boarding_stop' => 'Timbuktu @ 10:00'], 'booking_id = :b', ['b' => $mid]);
    check('a stop the bus does not serve is named', str_contains(BookingService::stopWarning($mid), 'Timbuktu'), BookingService::stopWarning($mid));

    echo "\nF  found by the review\n";
    $adminOff();
    $ph = TX_PHONE . '60'; $u = ['id' => 0, 'phone' => $ph, 'name' => 'Tix'];
    $buy = static fn(array $x): array => QuickTicket::sellCustomer($x + ['name' => 'Tix Group', 'phone' => $ph, 'country' => 'IN', 'date' => $D2, 'direction' => 'toNepal', 'boarding' => (string) $ahead['stop_name'], 'seats' => 1, 'gender' => 'M'], $u);
    $cnt = static fn(): int => (int) Database::scalar("SELECT COUNT(*) FROM bookings WHERE contact_phone = :p AND status IN ('pending','confirmed')", ['p' => $ph], 0);
    $t1 = $buy([]);
    $e  = refusal(static fn() => $buy(['ownPnrs' => [$t1['pnr']]]));
    check('the same tap again opens the first ticket', str_starts_with($e, 'QuickTicketAlreadyYours') && $cnt() === 1, $e);
    $t2 = null; $e = refusal(static function () use (&$t2, $buy, $t1): void { $t2 = $buy(['ownPnrs' => [$t1['pnr']], 'more' => $t1['pnr']]); });
    check('"one more" sells the second ticket', $e === '' && $cnt() === 2, $e);
    $own = [$t1['pnr'], (string) ($t2['pnr'] ?? '')];
    $e = refusal(static fn() => $buy(['ownPnrs' => $own, 'more' => $t1['pnr']]));
    check('...and its lost answer, tapped again, never makes a third', str_starts_with($e, 'QuickTicketAlreadyYours') && $cnt() === 2, $e . ' n=' . $cnt());
    check('...an old page that sends more = true makes none either', refusal(static fn() => $buy(['ownPnrs' => $own, 'more' => true])) !== '' && $cnt() === 2);

    $hid = (int) Database::scalar('SELECT id FROM bookings WHERE pnr = :p', ['p' => $own[1]], 0);
    Database::update('bookings', ['status' => 'cancelled'], 'pnr = :p', ['p' => $t1['pnr']]);
    Database::update('bookings', ['status' => 'pending', 'is_cod' => 0, 'expires_at' => date('Y-m-d H:i:s', time() - 60)], 'id = :i', ['i' => $hid]);
    Database::update('payments', ['status' => 'pending', 'method' => 'upi', 'utr_number' => null], 'booking_id = :i', ['i' => $hid]);
    $t3 = null; $e = refusal(static function () use (&$t3, $buy, $own): void { $t3 = $buy(['ownPnrs' => $own]); });
    check('a hold that ran out a minute ago is freed and the seat can be held again', $e === '' && ($t3['pnr'] ?? $own[1]) !== $own[1] && Database::scalar('SELECT status FROM bookings WHERE id = :i', ['i' => $hid], '') === 'expired', $e);
    if ($t3 !== null) {
        $pid3 = (int) Database::scalar('SELECT id FROM bookings WHERE pnr = :p', ['p' => $t3['pnr']], 0);
        Database::update('bookings', ['status' => 'pending', 'is_cod' => 0, 'expires_at' => date('Y-m-d H:i:s', time() - 60)], 'id = :i', ['i' => $pid3]);
        Database::update('payments', ['status' => 'pending', 'method' => 'upi', 'utr_number' => '512345678901'], 'booking_id = :i', ['i' => $pid3]);
        $e = refusal(static fn() => $buy(['ownPnrs' => [$t3['pnr']]]));
        check('...but one with a payment number on it is never freed', str_starts_with($e, 'QuickTicketAlreadyYours') && Database::scalar('SELECT status FROM bookings WHERE id = :i', ['i' => $pid3], '') === 'pending', $e);
    }

    $adminOn();
    $g  = QuickTicket::sell(['name' => 'Tix Late', 'phone' => TX_PHONE . '82', 'date' => $D2, 'direction' => 'toNepal', 'pay' => 'cash', 'seats' => 2], $staff);
    $gid = (int) $g['bookingId']; $gl = (int) Database::scalar('SELECT id FROM booking_legs WHERE booking_id = :b', ['b' => $gid], 0);
    if (date('H:i') >= '00:10' && date('H:i') <= '23:00') {
        $now = Seats::schedule($rid, $today);
        Database::update('schedules', ['status' => 'scheduled', 'is_blocked' => 0, 'dep_time_override' => null, 'delay_minutes' => 0], 'id = :i', ['i' => (int) $now['id']]);
        Database::update('routes', ['dep_time' => date('H:i:00', time() - 300)], 'id = :i', ['i' => $rid]);
        Database::update('route_stops', ['stop_time' => date('H:i:00', time() - 300)], 'id = :i', ['i' => (int) $gone['id']]);
        Database::update('booking_legs', ['boarding_stop' => (string) $gone['stop_name']], 'id = :i', ['i' => $gl]);
        $_SESSION['shg_admin']['role'] = 'manager'; $fresh();
        $use2 = $seatsOn((int) $now['id'], 2);
        $go   = static fn(): string => refusal(static fn() => BookingService::rebookLeg($gid, (int) $now['id'], $use2, $today, (int) $staff['id'], 'late bus', 'outbound', true));
        $e0 = $go();
        check('a pickup the bus left five minutes ago is refused', $e0 !== '', $e0);
        Database::update('schedules', ['delay_minutes' => 120], 'id = :i', ['i' => (int) $now['id']]); $fresh();
        $e1 = $go();
        check('...unless the office declared the bus two hours late', !str_contains($e1, 'passed this pickup'), $e1);
        Database::update('schedules', ['delay_minutes' => (int) ($todayRow['delay_minutes'] ?? 0)], 'id = :i', ['i' => (int) $now['id']]);
        $adminOn();
    }

    Database::update('bookings', ['refund_status' => 'processed', 'refund_amount' => 100.0], 'id = :i', ['i' => $gid]);
    require_once INCLUDE_PATH . '/refunddesk.php';
    BookingService::forceCancel($gid, 'test');
    $has = static fn(): bool => in_array($gid, array_map('intval', array_column(RefundDesk::heldMoney()['forced'], 'booking_id')), true);
    check('force-cancelled with only one seat refunded: the rest stays on the refund desk', $has());
    Database::update('bookings', ['refund_amount' => 9999999], 'id = :i', ['i' => $gid]);
    check('...and leaves it once everything is refunded', !$has());

    $c2 = QuickTicket::sell(['name' => 'Tix Tell', 'phone' => TX_PHONE . '83', 'date' => $D2, 'direction' => 'toNepal', 'pay' => 'cash'], $staff);
    TicketSync::afterBookingChange((int) $c2['bookingId'], 'paid', [], ['silent' => true, 'notify' => false]);
    check('cash taken: no "your ticket changed" message is offered', TicketActions::tellLast() === '');
    TicketSync::afterBookingChange((int) $c2['bookingId'], 'stops', [], ['silent' => true, 'notify' => false]);
    check('...a changed pickup still offers it', TicketActions::tellLast() !== '');
    Database::update('route_stops', ['landmark' => 'Toll naka', 'latitude' => 23.1481, 'longitude' => 72.6521], 'route_id = :r', ['r' => $tmpRoute]); $fresh();
    Database::update('booking_legs', ['boarding_stop' => $ahead['stop_name'] . ' @ 23:00', 'boarding_time' => null], 'id = :i', ['i' => $lid]);
    $new = $ls->invoke(null, (int) $to['id'], (int) $tmpSch['id'], $lid);
    check('a moved ticket keeps the landmark and the map pin', ($new['boarding_stop'] ?? '') === $ahead['stop_name'] . ' · Toll naka @ 21:15 [23.1481,72.6521]', json_encode($new, JSON_UNESCAPED_UNICODE));
    Settings::set('sell_after_origin_on', '0', 'bool', 'booking', false); $fresh();
    $leftNow = array_filter(BusRoutine::publicList(1)['departures'], static fn(array $x): bool => $x['date'] === $today && $x['depTime'] !== '' && $x['depTime'] <= date('H:i'));
    check('switch off: the home list drops a bus that has left as well', $leftNow === [], json_encode($leftNow));
    Settings::set('sell_after_origin_on', '1', 'bool', 'booking', false); $fresh();
    require_once INCLUDE_PATH . '/saleonce.php';
    $key = 'tix1test' . bin2hex(random_bytes(8)); $what = ['n' => 'x'];
    refusal(static fn() => SaleOnce::run($key, 1, $what, static function (): array { throw new Error('died'); }));
    Database::run('UPDATE smartbook_requests SET updated_at = NOW() - INTERVAL 90 SECOND WHERE idem_key = :k', ['k' => $key]);
    $busy = null; try { SaleOnce::run($key, 1, $what, static fn(): array => ['pnr' => 'X', 'bookingId' => 0]); } catch (SaleBusy $x) { $busy = $x; }
    Database::run('DELETE FROM smartbook_requests WHERE idem_key = :k', ['k' => $key]);
    check('a sale that died half way says how long ago, and is not sold again by itself', $busy !== null && $busy->age >= 88 && $busy->age < 200, (string) ($busy->age ?? 'none'));
} catch (Throwable $e) {
    check('no exception', false, get_class($e) . ': ' . $e->getMessage() . ' @ ' . basename($e->getFile()) . ':' . $e->getLine());
}

echo "\nE  the one-tap card\n";
$js = str_replace("\r", '', (string) file_get_contents($root . '/assets/js/43-onetap.js'));
check('the button waits for the plan of THIS date / pickup / seats', str_contains($js, '!s.busy && !stale()') && str_contains($js, 's.planKey = myKey') && str_contains($js, 's.plan = j.fields.plan; s.planKey = tripKey()') && str_contains($js, 's.planPhone !== digits(s.phone)'));
check('a stalled sale gives up and says one ticket', str_contains($js, 'ctl.abort()') && str_contains($js, 'एउटै टिकट बन्छ'));
check('the desk limit comes from the server', str_contains((string) file_get_contents($root . '/admin/_onetap.php'), 'BookingService::maxSeatsFor(true)'));
$acts = (string) file_get_contents($root . '/assets/js/45-ticket-acts.js');
check('"one more" names the ticket that was shown', str_contains($js, 'body.more = s.more') && str_contains($js, 's.more = j.fields.pnr') && !str_contains($js, 's.more = true'));
check('a sale that died half way can be made again after a person looked', str_contains($acts, "c.code === 'sale_busy'") && str_contains((string) file_get_contents($root . '/api/quick-ticket.php'), 'catch (SaleBusy $e)'));
$bv = (string) file_get_contents($root . '/admin/booking-view.php');
check('a typed pickup: the town\'s hour goes into the label, an unknown stop leaves the stored hour alone', str_contains($bv, "\$newBoard .= ' @ ' . substr((string) \$stopRow['time'], 0, 5);") && substr_count($bv, "\$legUpd['boarding_time'] = null") === 1 && substr_count($bv, "\$legUpd['boarding_time'] = \$typedAt") === 1);
check('...and the save itself is handed the agreed time (a missing one stopped every Quick Edit)', preg_match('/transaction\(static function \(\) use \(([^)]*\$newBoard[^)]*)\)/', $bv, $useList) === 1 && str_contains($useList[1], '$typedAt'));
$ex = (string) file_get_contents($root . '/cron/expire.php');
check('pay-on-bus auto-cancel counts from the own pickup', str_contains($ex, 'Boarding::pickupTs(') && !str_contains($ex, 'TIMESTAMP(l.travel_date, COALESCE(l.boarding_time'));
$digits = preg_match('/^\s*function digits\(.*$/m', $js, $dg) ? $dg[0] : '';
$from   = strpos($js, '  function tel(v) {'); $to2 = strpos($js, "\n  }\n", $from);
$tel    = substr($js, $from, $to2 - $from + 4);
$cases  = ['9812345678' => '9812345678', '+919812345678' => '9812345678', '+977 98123 45678' => '9812345678', '09812345678' => '9812345678', '9779812345678' => '9812345678',
           '+65 9123 4567' => 'F', '+971 50 123 4567' => 'F', '+974 3312 3456' => 'F', '+60 12-345 6789' => 'F', '00971501234567' => 'F', '9779123456' => '9779123456', '98123' => '98123'];
$tmp = tempnam(sys_get_temp_dir(), 'tx');
file_put_contents($tmp, $digits . "\n" . $tel . "\nvar c=" . json_encode(array_keys(array_combine(array_map(static fn($k) => 'k' . $k, array_keys($cases)), $cases))) . ";console.log(JSON.stringify(c.map(function(x){var r=tel(x.slice(1));return r.foreign?'F':r.d;})));");
$got = json_decode((string) shell_exec('node ' . escapeshellarg($tmp)), true); @unlink($tmp);
check('phone numbers: Indian / Nepali kept, foreign refused whole', $got === array_values($cases), json_encode($got));

echo "\n" . ($fail === 0 ? 'ALL PASS' : 'FAILED') . " - $pass passed, $fail failed\n";
exit($fail === 0 ? 0 : 1);
