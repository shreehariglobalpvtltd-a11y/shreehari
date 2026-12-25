<?php
/**
 * tests/tix2-move-test.php - release tix2 (25 Dec 2026), a whole trip's passengers onto another trip (includes/busmove.php).
 *
 *   A  the core move: double tap, cancelled in between, target cancelled in between, quiet or with the notice
 *   B  the plan: same seat, other seat, women's berth, families, private cabins, extra seats, a smaller bus, no gender
 *   C  who is asked first or moved by hand, and which trips are offered
 *   D  run(): the plan is not believed, twice is harmless, one failure stops nobody, money untouched
 *   E  who still has to be told
 *   F  the words: tellLast as before, a return leg names itself
 *   G  over HTTP: who may, the card, the buttons, schedule and trips pages
 *   H  cron/expire.php leaves the cash tickets of a cancelled bus alone
 *
 * Own routes (BMV*), trips, bookings and logins; removed at the end. shari_test only.
 *   php -c .claude/php-dev.ini tests/tix2-move-test.php
 */
declare(strict_types=1);
if (PHP_SAPI !== 'cli') { http_response_code(403); exit('CLI only.'); }
require_once dirname(__DIR__) . '/includes/bootstrap.php';
if (!defined('DB_NAME') || DB_NAME !== 'shari_test') { exit("Refusing to run: not shari_test.\n"); }
foreach (['busmove', 'quickunlock', 'ticketrequests', 'ticketsync', 'livetrips'] as $f) { require_once INCLUDE_PATH . "/$f.php"; }

$pass = 0; $fail = 0;
function check(string $l, bool $ok, string $x = ''): void
{
    global $pass, $fail;
    $ok ? $pass++ : $fail++;
    echo ($ok ? '  PASS  ' : '  FAIL  ') . $l . ($ok || $x === '' ? '' : " - $x") . "\n";
}
function refusal(callable $fn): string { try { $fn(); return ''; } catch (Throwable $e) { return get_class($e) . ': ' . $e->getMessage(); } }

const BM_PHONE = '91000476';
const BM_USERS = ['bm_ops', 'bm_mgr', 'bm_agent', 'bm_desk', 'bm_desk2'];
$root  = dirname(__DIR__);
$today = todayISO();
$pins  = ['booking_expiry_minutes' => ['120', 'int'], 'whatsapp_default_country' => ['91', 'string'], 'cod_autocancel_minutes' => ['0', 'int'], 'bus_rotation' => ['{}', 'json'],
          'extra_seats_per_bus' => ['20', 'int'], 'gender_required_shared' => ['1', 'bool'], 'counter_desk_isolation' => ['0', 'bool']];
$prior = [];
foreach (array_keys($pins) as $k) { $prior[$k] = Database::fetch('SELECT svalue, stype FROM settings WHERE skey = :k', ['k' => $k]); }
$staff = Database::fetch("SELECT * FROM admins WHERE role = 'superadmin' AND is_active = 1 ORDER BY id LIMIT 1");
$cleanup = static function () use ($prior): void {
    foreach (Database::fetchAll('SELECT id, pnr FROM bookings WHERE contact_phone LIKE :p', ['p' => BM_PHONE . '%']) as $b) {
        foreach (glob(TICKET_PATH . '/ticket_' . $b['pnr'] . '*') ?: [] as $f) { @unlink($f); }
        foreach (['ticket_requests', 'payment_reviews', 'agent_ledger', 'booking_collections', 'payments', 'tickets', 'message_logs', 'notifications', 'booking_seats', 'booking_passengers', 'booking_legs'] as $t) {
            try { Database::run("DELETE FROM $t WHERE booking_id = :b", ['b' => (int) $b['id']]); } catch (Throwable $e) {}
        }
        Database::delete('audit_logs', "entity_type = 'booking' AND entity_id = :p", ['p' => $b['pnr']]);
        Database::delete('bookings', 'id = :i', ['i' => (int) $b['id']]);
    }
    foreach (Database::fetchAll("SELECT id FROM routes WHERE route_code LIKE 'BMV%'") as $r) {
        foreach (Database::fetchAll('SELECT id FROM schedules WHERE route_id = :r', ['r' => (int) $r['id']]) as $s) {
            foreach (['schedule_unit_locks', 'seat_blocks', 'seat_locks', 'trip_status'] as $t) { try { Database::run("DELETE FROM $t WHERE schedule_id = :s", ['s' => (int) $s['id']]); } catch (Throwable $e) {} }
            Database::delete('schedules', 'id = :s', ['s' => (int) $s['id']]);
        }
        Database::delete('route_stops', 'route_id = :r', ['r' => (int) $r['id']]);
        Database::delete('routes', 'id = :r', ['r' => (int) $r['id']]);
    }
    foreach (BM_USERS as $u) {
        $id = (int) Database::scalar('SELECT id FROM admins WHERE username = :u', ['u' => $u], 0);
        if ($id < 1) { continue; }
        foreach (['admin_sessions', 'admin_devices', 'admin_quick_unlock', 'agent_wallets', 'agent_profiles'] as $t) { try { Database::run("DELETE FROM $t WHERE admin_id = :a", ['a' => $id]); } catch (Throwable $e) {} }
        try { Database::run('DELETE FROM admin_login_events WHERE username = :a', ['a' => $u]); } catch (Throwable $e) {}
        Database::delete('admins', 'id = :i', ['i' => $id]);
    }
    foreach ($prior as $k => $row) {
        if ($row === null) { Database::delete('settings', 'skey = :k', ['k' => $k]); }
        else { Database::update('settings', ['svalue' => $row['svalue'], 'stype' => $row['stype']], 'skey = :k', ['k' => $k]); }
    }
    Settings::flush();
};
register_shutdown_function($cleanup);
$cleanup();
foreach ($pins as $k => [$v, $t]) { Settings::set($k, $v, $t, 'booking', false); }
Settings::flush();

$as = static function (string $role, array $perms = [], int $id = 0) use ($staff): void {
    $_SESSION[ADMIN_SESSION_KEY] = ['id' => $id ?: (int) $staff['id'], 'username' => 'bm', 'full_name' => 'Bm ' . $role, 'role' => $role, 'permissions' => $perms, 'last_seen' => time(), 'qk_ok' => true];
};
$as('superadmin');

/* ---- fixtures ------------------------------------------------------- */
$mkRoute = static function (string $code, string $from, string $to, string $dep, array $stops): int {
    $id = (int) Database::insert('routes', ['route_code' => $code, 'from_city' => $from, 'to_city' => $to, 'coach_type' => 'sleeper', 'dep_time' => $dep, 'arr_time' => '10:00:00', 'base_fare' => 1800, 'is_active' => 0]);
    foreach ($stops as $i => [$type, $name, $time]) {
        Database::insert('route_stops', ['route_id' => $id, 'stop_type' => $type, 'stop_name' => $name, 'stop_time' => $time, 'sort_order' => $i, 'is_active' => 1]);
    }
    return $id;
};
$R1 = $mkRoute('BMV1', 'Bmtown', 'Bmborder', '13:00:00', [['boarding', 'Bmtown', '13:00:00'], ['boarding', 'Bmbridge', '15:00:00'], ['drop', 'Bmborder', '09:00:00']]);
$R2 = $mkRoute('BMV2', 'Bmtown', 'Bmborder', '16:00:00', [['boarding', 'Bmtown', '16:00:00'], ['boarding', 'Bmbridge', '18:30:00'], ['drop', 'Bmborder', '12:00:00']]);
$R3 = $mkRoute('BMV3', 'Bmborder', 'Bmtown', '18:00:00', [['boarding', 'Bmborder', '18:00:00'], ['drop', 'Bmtown', '14:00:00']]);
Boarding::flush();
$mkTrip = static fn(int $route, string $date, array $more = []): int => (int) Database::insert('schedules',
    $more + ['route_id' => $route, 'travel_date' => $date, 'slot' => 1, 'total_seats' => 72, 'status' => 'scheduled', 'is_blocked' => 0]);
$n = 0;
/* $pax: [[seat, gender, name?], ...] */
$book = static function (int $sid, array $pax, array $o = []) use (&$n): array {
    $n++;
    $date = (string) Database::scalar('SELECT travel_date FROM schedules WHERE id = :s', ['s' => $sid]);
    $st   = $o['status'] ?? 'confirmed';
    $pnr  = 'SHGBMV' . strtoupper(bin2hex(random_bytes(4)));
    $amt  = 1800.0 * count($pax);
    $bid  = (int) Database::insert('bookings', ['pnr' => $pnr, 'trip_type' => 'oneway', 'booking_mode' => $o['mode'] ?? 'sharing', 'contact_phone' => $o['phone'] ?? BM_PHONE . sprintf('%02d', $n),
        'fare_per_seat' => 1800, 'base_total' => $amt, 'total_amount' => $amt, 'currency' => 'INR', 'status' => $st, 'confirmed_at' => $st === 'confirmed' ? date('Y-m-d H:i:s') : null, 'source' => $o['source'] ?? 'counter',
        'is_cod' => $o['cod'] ?? 0, 'created_at' => $o['at'] ?? date('Y-m-d H:i:s', strtotime('-2 days') + $n * 60)]);
    $lid  = (int) Database::insert('booking_legs', ['booking_id' => $bid, 'schedule_id' => $sid, 'leg_type' => $o['leg'] ?? 'outbound', 'travel_date' => $date, 'boarding_stop' => $o['stop'] ?? 'Bmtown @ 13:00',
        'drop_stop' => $o['drop'] ?? 'Bmborder @ 09:00', 'boarding_time' => $o['time'] ?? null, 'fare_per_seat' => 1800, 'seat_count' => count($pax), 'leg_total' => $amt]);
    Seats::claim($sid, array_column($pax, 0), $bid, $lid);
    $ids = [];
    foreach ($pax as $i => $p) {
        $ids[] = (int) Database::insert('booking_passengers', ['booking_id' => $bid, 'leg_id' => $lid, 'passenger_ref' => 'PAX' . strtoupper(bin2hex(random_bytes(5))), 'seat_no' => $p[0],
            'full_name' => $p[2] ?? "Bm $n-$i", 'gender' => $p[1], 'is_primary' => $i === 0 ? 1 : 0]);
        if (($o['mode'] ?? 'sharing') !== 'private') { Seats::recomputeUnitLock($sid, Seats::unitKey((string) $p[0]), Seats::coachForSchedule($sid)); }
    }
    Database::insert('payments', ['booking_id' => $bid, 'payment_ref' => 'PAY' . strtoupper(bin2hex(random_bytes(5))), 'method' => 'cash', 'mode' => 'offline', 'amount' => $amt, 'currency' => 'INR',
        'status' => $st === 'confirmed' && empty($o['cod']) ? 'verified' : 'pending']);
    if ($st === 'confirmed') { Ticket::issue($bid); }
    return ['id' => $bid, 'pnr' => $pnr, 'leg' => $lid, 'pax' => $ids];
};
$rev    = static fn(array $b): int => (int) Database::scalar('SELECT reissue_count FROM tickets WHERE booking_id = :b', ['b' => $b['id']], -1);
$msgs   = static fn(array $b): int => (int) Database::scalar('SELECT COUNT(*) FROM message_logs WHERE booking_id = :b', ['b' => $b['id']], 0);
$audits = static fn(array $b, string $act = 'booking.reschedule'): int => (int) Database::scalar('SELECT COUNT(*) FROM audit_logs WHERE action = :a AND entity_id = :p', ['a' => $act, 'p' => $b['pnr']], 0);
$sit    = static fn(array $b): string => (string) Database::scalar("SELECT GROUP_CONCAT(seat_no ORDER BY id) FROM booking_passengers WHERE leg_id = :l", ['l' => $b['leg']], '');
$held   = static fn(array $b): string => (string) Database::scalar("SELECT GROUP_CONCAT(CONCAT(schedule_id, ':', seat_no) ORDER BY seat_no) FROM booking_seats WHERE leg_id = :l AND released_at IS NULL", ['l' => $b['leg']], '');
$onTrip = static fn(array $b): int => (int) Database::scalar('SELECT schedule_id FROM booking_legs WHERE id = :l', ['l' => $b['leg']], 0);
$where  = static function (array $pv): array { $o = []; foreach (['same', 'other', 'ask', 'hand'] as $k) { foreach ($pv[$k] as $r) { $o[$r['legId']] = [$k, $r]; } } return $o; };
$planOf = static function (array $pv, array $keys = ['same', 'other']): array { $o = []; foreach ($keys as $k) { foreach ($pv[$k] as $r) { $o[$r['legId']] = $r['seats']; } } return $o; };
$snap   = static function (): string {
    $o = [];
    foreach (['bookings' => 'id, pnr, total_amount, fare_per_seat, base_total, refund_amount, refund_status', 'booking_legs' => 'id, booking_id, fare_per_seat, leg_total, seat_count'] as $t => $c) {
        $o[$t] = Database::fetchAll("SELECT $c FROM $t WHERE " . ($t === 'bookings' ? 'id' : 'booking_id') . ' IN (SELECT id FROM bookings WHERE contact_phone LIKE :p) ORDER BY id', ['p' => BM_PHONE . '%']);
    }
    foreach (['payments', 'agent_ledger', 'booking_collections'] as $t) {
        try { $o[$t] = Database::fetchAll("SELECT * FROM $t WHERE booking_id IN (SELECT id FROM bookings WHERE contact_phone LIKE :p) ORDER BY id", ['p' => BM_PHONE . '%']); } catch (Throwable $e) {}
    }
    return md5((string) json_encode($o));
};
$D = static fn(int $day): string => sprintf('2097-05-%02d', $day);

try {
    echo "\nA  the core move\n";
    $a1 = $mkTrip($R1, $D(1)); $a2 = $mkTrip($R1, $D(2)); $a3 = $mkTrip($R1, $D(3));
    $b = $book($a1, [['L10', 'Male']]);
    BookingService::rebookLeg($b['id'], $a2, ['L10'], $D(2), (int) $staff['id'], 'test', 'outbound', true, false);
    $aud = Database::fetch("SELECT old_value, new_value FROM audit_logs WHERE action = 'booking.reschedule' AND entity_id = :p", ['p' => $b['pnr']]) ?? [];
    check('quiet move: on the new trip, ticket redrawn once, no message, audit says notice=manual', $onTrip($b) === $a2 && $rev($b) === 1 && $msgs($b) === 0 && str_contains((string) $aud['new_value'], '"notice":"manual"')
        && str_starts_with((string) $aud['old_value'], '{"schedule":' . $a1 . ','), json_encode([$rev($b), $msgs($b), $aud]));
    $core = new ReflectionMethod('BookingService', 'performLegMove');
    $move = static fn(array $b, int $from, string $fd, int $to, string $td, string $seat) => $core->invoke(null, $b['id'], $b['leg'], $from, $fd, $to, $td, [$seat], 'sleeper', 'sharing', false, 1, 'booking.reschedule', 'test', [], 'test', false);
    $e = refusal(static fn() => $move($b, $a1, $D(1), $a3, $D(3), 'L11'));
    check('a second request that still thinks it is on the old trip is refused', str_contains($e, 'moved just now') && $onTrip($b) === $a2 && $held($b) === "$a2:L10" && $rev($b) === 1 && $audits($b) === 1, $e);
    Database::update('bookings', ['status' => 'cancelled'], 'id = :b', ['b' => $b['id']]);
    $e = refusal(static fn() => $move($b, $a2, $D(2), $a3, $D(3), 'L11'));
    check('a booking cancelled in between gets no seats again', str_contains($e, 'no longer active') && $held($b) === "$a2:L10" && $rev($b) === 1, $e);
    Database::update('bookings', ['status' => 'confirmed'], 'id = :b', ['b' => $b['id']]);
    Database::update('schedules', ['status' => 'cancelled'], 'id = :s', ['s' => $a3]);
    $e = refusal(static fn() => $move($b, $a2, $D(2), $a3, $D(3), 'L11'));
    check('a target cancelled in between is refused, the old seat is kept', str_contains($e, 'cancelled') && $onTrip($b) === $a2 && $held($b) === "$a2:L10" && $sit($b) === 'L10', $e);
    $e = refusal(static fn() => BookingService::rebookLeg($b['id'], $a3, ['L11'], $D(3), 1, 'test', 'outbound', true));
    check('...also for a superadmin through the ordinary page', $e !== '' && $onTrip($b) === $a2, $e);
    Database::update('schedules', ['status' => 'scheduled'], 'id = :s', ['s' => $a3]);
    BookingService::rebookLeg($b['id'], $a3, ['L11'], $D(3), (int) $staff['id'], 'test', 'outbound', true);
    $nv = (string) Database::scalar("SELECT new_value FROM audit_logs WHERE action = 'booking.reschedule' AND entity_id = :p ORDER BY id DESC LIMIT 1", ['p' => $b['pnr']], '');
    check('the ordinary move is as before: moved, REV up, no manual mark, the passenger notice is tried', $onTrip($b) === $a3 && $rev($b) === 2 && !str_contains($nv, 'notice') && $msgs($b) >= 1, json_encode([$rev($b), $nv, $msgs($b)]));
    check('a later pickup / no pickup is not "gone"', BookingService::pickupGone($a3, 'Bmtown @ 13:00') === null && BookingService::pickupGone($a3, '') === null);

    echo "\nB  the plan\n";
    $s = $mkTrip($R1, $D(5)); $t = $mkTrip($R2, $D(5));
    $b1 = $book($s, [['L12', 'Male']]);
    $b2 = $book($s, [['L4', 'Male', 'Bm Husband'], ['L3', 'Female', 'Bm Wife']]);        // a couple; ids and seats sort the other way round
    $b3 = $book($s, [['L1', 'Female']]);
    $b4 = $book($s, [['U10', 'Male'], ['U2', 'Male'], ['U9', 'Male']], ['stop' => 'Bmbridge @ 15:00']);
    $b5 = $book($s, [['L10', 'Male']], ['mode' => 'private']);                           // beds L19 + L20
    $b6 = $book($s, [['L15', null]]);
    $b7 = $book($s, [['EX2', 'Male']]);
    $b8 = $book($s, [['L23', 'Male'], ['EX1', 'Male']]);
    $before = $snap(); $aud0 = (int) Database::scalar('SELECT MAX(id) FROM audit_logs', [], 0);
    $pv = BusMove::preview($s, $t); $w = $where($pv);
    check('an empty bus: every booking keeps its seats', count($pv['same']) === 8 && $pv['other'] === [] && $pv['hand'] === [] && $pv['ask'] === [], json_encode(array_map('count', array_intersect_key($pv, ['same' => 1, 'other' => 1, 'ask' => 1, 'hand' => 1]))));
    check('...each passenger the right one, not the sorted list', $w[$b2['leg']][1]['seats'] === ['L4', 'L3'] && $w[$b4['leg']][1]['seats'] === ['U10', 'U2', 'U9']);
    check('the preview writes nothing', $snap() === $before && (int) Database::scalar('SELECT MAX(id) FROM audit_logs', [], 0) === $aud0 && $onTrip($b1) === $s
        && !Database::exists('SELECT 1 FROM schedule_unit_locks WHERE schedule_id = :t', ['t' => $t]));
    check('the row says the pickup hour of the new line', $w[$b4['leg']][1]['oldAt'] === '15:00' && $w[$b4['leg']][1]['newAt'] === '18:30' && $w[$b1['leg']][1]['newAt'] === '16:00', json_encode($w[$b4['leg']][1]));

    // partly sold target
    $t2 = $mkTrip($R1, $D(6));
    $o1 = $book($t2, [['L12', 'Male']]); $o2 = $book($t2, [['L10', null]]); $o3 = $book($t2, [['L20', 'Male']]); $o4 = $book($t2, [['EX2', 'Male']]); $o5 = $book($t2, [['L2', 'Female']]);
    $o6 = $book($t2, [['L16', 'Male']]);
    $b9 = $book($s, [['L9', 'Male']]);                                                    // beside o2, whose gender nobody wrote down
    $pv = BusMove::preview($s, $t2); $w = $where($pv);
    $used = array_merge(Seats::bookedPhysical($t2)); $twice = [];
    foreach (array_merge($pv['same'], $pv['other']) as $r) {
        foreach (Seats::toPhysical($r['seats'], $r['legId'] === $b5['leg'] ? 'private' : 'sharing', 'sleeper') as $bed) { if (in_array($bed, $used, true)) { $twice[] = $bed; } $used[] = $bed; }
    }
    check('no bed is planned twice, sharing and private together', $twice === [], implode(',', $twice));
    check('a sold seat gives another one, a sold half cabin another whole cabin', $w[$b1['leg']][0] === 'other' && $w[$b1['leg']][1]['seats'] !== ['L12'] && $w[$b5['leg']][0] === 'other' && count($w[$b5['leg']][1]['seats']) === 1, json_encode([$w[$b1['leg']], $w[$b5['leg']]], JSON_UNESCAPED_UNICODE));
    check('a passenger without a gender is not put beside another ticket', $w[$b6['leg']][0] !== 'same' && !in_array('L15', $w[$b6['leg']][1]['seats'] ?? [], true), json_encode($w[$b6['leg']], JSON_UNESCAPED_UNICODE));
    check('...and nobody beside one whose gender is not known', $w[$b9['leg']][0] === 'other' && $w[$b9['leg']][1]['seats'] !== ['L9']);
    check('an extra seat only as the same free one', $w[$b7['leg']][0] === 'hand' && str_contains($w[$b7['leg']][1]['reason'], 'EX2') && $w[$b8['leg']][1]['seats'] === ['L23', 'EX1'], json_encode($w[$b7['leg']], JSON_UNESCAPED_UNICODE));
    $words = (string) json_encode($pv, JSON_UNESCAPED_UNICODE);
    check('no gender word or count anywhere in the plan', !preg_match('/gender|female|"male|women|महिला|पुरुष|लिङ्ग/ui', $words));

    $r = BusMove::run($s, $t2, $planOf($pv), (int) $staff['id'], 'test', 200);
    check('every ticked row is accepted by the real move, in the shown order', $r['failed'] === [] && $r['stop'] === '' && $r['left'] === 0 && count($r['moved']) === count($pv['same']) + count($pv['other']), json_encode($r, JSON_UNESCAPED_UNICODE));
    check('the couple sits together: each on the own seat', $sit($b2) === 'L4,L3' && (string) Database::scalar("SELECT seat_no FROM booking_passengers WHERE leg_id = :l AND full_name = 'Bm Wife'", ['l' => $b2['leg']]) === 'L3');

    // a woman alone on the women's berth, a man of another ticket on the bed beside it
    $s3 = $mkTrip($R1, $D(8)); $t3 = $mkTrip($R1, $D(9));
    $m1 = $book($s3, [['L4', 'Male']]); $f1 = $book($s3, [['L3', 'Female']]);
    $pv = BusMove::preview($s3, $t3); $w = $where($pv);
    check('women\'s berth: she keeps it, the man of the other ticket sits elsewhere', $w[$f1['leg']][0] === 'same' && $w[$m1['leg']][0] === 'other' && $w[$m1['leg']][1]['seats'] !== ['L4'], json_encode([$w[$f1['leg']][0], $w[$m1['leg']][1]['seats'] ?? null]));
    $r = BusMove::run($s3, $t3, [$m1['leg'] => ['L1'], $f1['leg'] => ['L3']], (int) $staff['id'], 'test', 200);
    check('an edited plan that puts a man on a women\'s berth is refused', isset($r['failed'][$m1['leg']]) && $onTrip($m1) === $s3 && $onTrip($f1) === $t3, json_encode($r, JSON_UNESCAPED_UNICODE));
    $r = BusMove::run($s3, $t3, [$m1['leg'] => ['L4']], (int) $staff['id'], 'test', 200);
    check('...or beside her', isset($r['failed'][$m1['leg']]) && $onTrip($m1) === $s3);

    // smaller bus, a party bigger than what is left, a seater
    $s4 = $mkTrip($R1, $D(11)); $t4 = $mkTrip($R1, $D(12), ['total_seats' => 5]); $t5 = $mkTrip($R1, $D(12), ['slot' => 2, 'coach_type_override' => 'seater', 'total_seats' => 40]);
    $book($t4, [['L30', 'Male']]);
    $p4 = $book($s4, [['L11', 'Male'], ['L12', 'Male'], ['L13', 'Male'], ['L14', 'Male'], ['L15', 'Male']]);
    $p2 = $book($s4, [['L17', 'Male'], ['L18', 'Male']]);
    $p1 = $book($s4, [['L21', 'Male']]);
    $pp = $book($s4, [['U5', 'Male']], ['mode' => 'private']);
    $pv = BusMove::preview($s4, $t4); $w = $where($pv);
    $beds = array_sum(array_map(static fn(array $r): int => count(Seats::toPhysical($r['seats'], $r['legId'] === $pp['leg'] ? 'private' : 'sharing', 'sleeper')), array_merge($pv['same'], $pv['other'])));
    check('a bus with 5 seats, 1 sold: never more than 4 beds', $beds > 0 && $beds <= 4, (string) $beds);
    check('a party that does not fit goes by hand whole, never split', $w[$p4['leg']][0] === 'hand' && str_contains($w[$p4['leg']][1]['reason'], 'मिल्ने सिट भेटिएन'), json_encode($w[$p4['leg']], JSON_UNESCAPED_UNICODE));
    $r = BusMove::run($s4, $t4, [$p2['leg'] => ['L17', 'L18'], $p1['leg'] => ['L21'], $pp['leg'] => ['U5']], (int) $staff['id'], 'test', 200);
    check('...and run() keeps the same limit', count($r['moved']) === 2 && isset($r['failed'][$pp['leg']]) && Seats::occupiedBeds($t4) === 4, json_encode($r, JSON_UNESCAPED_UNICODE));
    $w = $where(BusMove::preview($s4, $t5));
    check('another kind of coach: new seats for a sharing ticket, a private cabin by hand', $w[$pp['leg']][0] === 'hand' && str_contains($w[$pp['leg']][1]['reason'], 'प्राइभेट') && $w[$p4['leg']][0] === 'other' && preg_match('/^\d+[A-D]$/', $w[$p4['leg']][1]['seats'][0]) === 1, json_encode($w[$p4['leg']][1]['seats'] ?? null));
    $r = BusMove::run($s4, $t5, [$p4['leg'] => $w[$p4['leg']][1]['seats']], (int) $staff['id'], 'test', 200);
    check('...and it moves', $r['moved'] === [$p4['leg']], json_encode($r, JSON_UNESCAPED_UNICODE));

    echo "\nC  asked first, by hand, and the offered trips\n";
    $s5 = $mkTrip($R3, $D(20)); $t6 = $mkTrip($R3, $D(21)); $far = $mkTrip($R1, $D(22)); $outA = $mkTrip($R1, $D(15));
    $rt = $book($outA, [['L8', 'Male']]);
    $rl = (int) Database::insert('booking_legs', ['booking_id' => $rt['id'], 'schedule_id' => $s5, 'leg_type' => 'return', 'travel_date' => $D(20), 'boarding_stop' => 'Bmborder @ 18:00', 'drop_stop' => 'Bmtown @ 14:00', 'fare_per_seat' => 1800, 'seat_count' => 1, 'leg_total' => 1800]);
    Seats::claim($s5, ['U8'], $rt['id'], $rl);
    Database::insert('booking_passengers', ['booking_id' => $rt['id'], 'leg_id' => $rl, 'passenger_ref' => 'PAX' . strtoupper(bin2hex(random_bytes(5))), 'seat_no' => 'U8', 'full_name' => 'Bm Return', 'gender' => 'Male', 'is_primary' => 0]);
    $back = ['id' => $rt['id'], 'pnr' => $rt['pnr'], 'leg' => $rl];
    Database::update('booking_passengers', ['boarded_at' => $D(15) . ' 13:05:00'], 'booking_id = :b', ['b' => $rt['id']]);   // the crew's scan stamps both legs
    $h1 = $book($s5, [['L8', 'Male']], ['stop' => 'Bmborder @ 18:00', 'drop' => 'Bmtown @ 14:00']);
    Database::update('booking_passengers', ['boarded_at' => $D(20) . ' 17:40:00'], 'booking_id = :b', ['b' => $h1['id']]);
    $h2 = $book($s5, [['L9', 'Male']], ['stop' => 'Bmborder @ 18:00', 'drop' => 'Bmtown @ 14:00']);
    Database::update('booking_legs', ['seat_count' => 2], 'id = :l', ['l' => $h2['leg']]);
    $h3 = $book($s5, [['L10', 'Male']], ['stop' => 'Bmnowhere @ 19:00', 'drop' => 'Bmtown @ 14:00']);
    $h4 = $book($s5, [['L11', 'Male']], ['stop' => 'Bmborder @ 18:00', 'drop' => 'Bmtown @ 14:00', 'time' => '19:15:00', 'status' => 'pending']);
    $w = $where(BusMove::preview($s5, $t6));
    check('the way out was travelled weeks ago: the return leg can be moved', $w[$rl][0] === 'same', json_encode($w[$rl], JSON_UNESCAPED_UNICODE));
    check('boarded on THIS trip: by hand', $w[$h1['leg']][0] === 'hand' && $w[$h1['leg']][1]['reason'] === 'boarded');
    check('passenger rows that do not match the seat count: by hand', $w[$h2['leg']][0] === 'hand');
    check('a stop the bus does not call at: asked first, not ticked', $w[$h3['leg']][0] === 'ask' && str_contains($w[$h3['leg']][1]['notes'][0], 'रोकिँदैन'), json_encode($w[$h3['leg']], JSON_UNESCAPED_UNICODE));
    check('a typed pickup time and a waiting payment are said on the row', $w[$h4['leg']][1]['newAt'] === '19:15' && str_contains(implode(' ', $w[$h4['leg']][1]['notes']), 'सोध्नुहोस्') && str_contains(implode(' ', $w[$h4['leg']][1]['notes']), 'पैसा बाँकी'));
    Database::update('booking_passengers', ['boarded_at' => null], 'leg_id = :l', ['l' => $rt['leg']]);
    $pv = BusMove::preview($outA, $far); $w = $where($pv);
    check('dates that would cross the other trip of the ticket: by hand', $w[$rt['leg']][0] === 'hand' && str_contains($w[$rt['leg']][1]['reason'], 'मिति'), json_encode($w, JSON_UNESCAPED_UNICODE));
    $r = BusMove::run($s5, $t6, [$h1['leg'] => ['L8'], $rl => ['U8']], (int) $staff['id'], 'test', 200);
    check('run(): the boarded one stays, the return leg goes, the outbound seat is not touched', isset($r['failed'][$h1['leg']]) && $r['moved'] === [$rl] && $onTrip($rt) === $outA && $held($rt) === "$outA:L8" && $sit($back) === 'U8', json_encode($r, JSON_UNESCAPED_UNICODE));

    /* a bus that left an hour ago (own route, so the hour can be chosen) */
    $gone = time() - 3600; $gd = date('Y-m-d', $gone);
    $R4 = $mkRoute('BMV4', 'Bmtown', 'Bmborder', date('H:i:00', $gone), [['boarding', 'Bmtown', date('H:i:00', $gone)], ['boarding', 'Bmbridge', date('H:i:00', $gone + 3 * 3600)], ['drop', 'Bmborder', '09:00:00']]);
    Boarding::flush();
    $g0 = $mkTrip($R4, addDaysISO($today, 1)); $g1 = $mkTrip($R4, $gd); $g2 = $mkTrip($R4, $gd, ['slot' => 2]); $g3 = $mkTrip($R4, addDaysISO($gd, -2)); $g4 = $mkTrip($R4, addDaysISO($today, 2), ['is_blocked' => 1]);
    $g5 = $mkTrip($R4, addDaysISO($today, 2), ['slot' => 2, 'status' => 'cancelled']); $g6 = $mkTrip($R4, addDaysISO($today, 3)); $g7 = $mkTrip($R4, addDaysISO($today, 12));
    $l1 = $book($g0, [['L8', 'Male']], ['stop' => 'Bmtown']); $l2 = $book($g0, [['L10', 'Male']], ['stop' => 'Bmbridge']);
    $w = $where(BusMove::preview($g0, $g1));
    check('that bus has passed this pickup: by hand, for a superadmin too; the next town still works', $w[$l1['leg']][0] === 'hand' && str_contains($w[$l1['leg']][1]['reason'], 'गइसक्यो') && $w[$l2['leg']][0] === 'same', json_encode($w, JSON_UNESCAPED_UNICODE));
    $r = BusMove::run($g0, $g1, [$l1['leg'] => ['L8']], (int) $staff['id'], 'test', 200);
    check('...run() refuses it as well', isset($r['failed'][$l1['leg']]) && $onTrip($l1) === $g0);
    $w = $where(BusMove::preview($g0, $g2));
    check('an extra bus that already left: asked first', $w[$l1['leg']][0] === 'ask' && str_contains($w[$l1['leg']][1]['notes'][0], 'हिँडिसक्यो'), json_encode($w[$l1['leg']], JSON_UNESCAPED_UNICODE));
    $ids = array_column(BusMove::targets($g3), 'id');
    check('an old trip offers buses from now on; blocked, cancelled and far ones are not there', in_array($g0, $ids, true) && in_array($g1, $ids, true) && in_array($g6, $ids, true) && !array_intersect([$g3, $g4, $g5, $g7], $ids), json_encode([$ids, [$g0, $g1, $g2, $g3, $g4, $g5, $g6, $g7]]));
    $y = $mkTrip($R4, addDaysISO($gd, -1), ['dep_time_override' => date('H:i:00', $gone - 1800)]);
    check('yesterday\'s bus nobody marked arrived is not offered after 24 hours', !in_array($y, array_column(BusMove::targets($g3), 'id'), true) && BusMove::preview($g0, $y)['shut'] !== '');
    $r = BusMove::run($g0, $y, [$l2['leg'] => ['L10']], (int) $staff['id'], 'test', 200);
    check('...nor accepted by run()', $r['stop'] !== '' && $onTrip($l2) === $g0);
    $tg = BusMove::targets($g0);
    check('free beds are shown, the same date first', $tg !== [] && $tg[0]['free'] > 50 && array_column($tg, 'id')[0] !== $g7, json_encode($tg[0], JSON_UNESCAPED_UNICODE));

    $as('manager');
    check('a manager: a trip that did not leave is fine', BusMove::sourceState($g0) === 'ok');
    Database::update('schedules', ['status' => 'departed'], 'id = :s', ['s' => $g1]);
    $lm = $book($g1, [['L8', 'Male']], ['stop' => 'Bmbridge']);
    check('on the road: no plan for a manager, and run() moves nobody', BusMove::sourceState($g1) === 'on_road' && BusMove::run($g1, $g0, [$lm['leg'] => ['L20']], (int) $staff['id'], 'test', 200)['stop'] !== '' && $onTrip($lm) === $g1);
    Database::update('schedules', ['status' => 'scheduled'], 'id = :s', ['s' => $g1]);
    Database::insert('trip_status', ['schedule_id' => $g1, 'event' => 'departed']);
    check('...also when only the "started" mark says so', BusMove::sourceState($g1) === 'on_road');
    Database::update('schedules', ['status' => 'cancelled'], 'id = :s', ['s' => $g1]);
    $r = BusMove::run($g1, $g0, [$lm['leg'] => ['L20']], (int) $staff['id'], 'test', 200);
    check('...cancelled after it left: they can be moved', BusMove::sourceState($g1) === 'ok' && $r['moved'] === [$lm['leg']], json_encode($r, JSON_UNESCAPED_UNICODE));
    Database::update('schedules', ['status' => 'arrived'], 'id = :s', ['s' => $g6]);
    $as('superadmin');
    check('an arrived trip has nobody to move', BusMove::sourceState($g6) === 'arrived');

    echo "\nD  run()\n";
    $s6 = $mkTrip($R1, $D(24)); $t7 = $mkTrip($R2, $D(24)); $t8 = $mkTrip($R1, $D(25));
    $c1 = $book($s6, [['L8', 'Male']], ['stop' => 'Bmbridge @ 15:00']); $c2 = $book($s6, [['L10', 'Male']]); $c3 = $book($s6, [['L12', 'Male']]); $c4 = $book($s6, [['L14', 'Male']], ['status' => 'pending']); $c5 = $book($s6, [['L16', 'Male']]);
    $c6 = $book($s6, [['L22', 'Male']]);
    Database::insert('ticket_requests', ['booking_id' => $c1['id'], 'pnr' => $c1['pnr'], 'kind' => 'change_date', 'wanted_date' => $D(24), 'status' => 'open', 'contact_phone' => BM_PHONE . '00', 'ip' => '127.0.0.1']);
    BookingService::rebookLeg($c5['id'], $t8, ['L16'], $D(25), (int) $staff['id'], 'one by one', 'outbound', true);          // the passenger was told automatically
    Settings::set('bus_rotation', json_encode(['enabled' => true, 'mode' => 'round_trip', 'buses' => [900001, 900002], 'routes' => ['900001' => ['out' => $R1, 'back' => $R3], '900002' => ['out' => $R2, 'back' => $R3]]]), 'json', 'booking', false); Settings::flush();
    check('another line going the same way is offered', in_array($t7, array_column(BusMove::targets($s6), 'id'), true), json_encode(BusMove::targets($s6), JSON_UNESCAPED_UNICODE));
    $pv = BusMove::preview($s6, $t7); $plan = $planOf($pv);
    $taken = $book($t7, [['L10', 'Male']]);        // sold while the plan was on the screen
    $m0 = $snap(); $t0 = microtime(true);
    $r = BusMove::run($s6, $t7, $plan, (int) $staff['id'], 'whole trip', 200);
    echo '        (' . round((microtime(true) - $t0) / max(1, count($r['moved'])), 2) . " s per move on this machine)\n";
    check('one seat gone: only that booking fails, the others move', array_keys($r['failed']) === [$c2['leg']] && count($r['moved']) === 4 && $onTrip($c2) === $s6 && str_contains($r['failed'][$c2['leg']], 'नयाँ योजना'), json_encode($r, JSON_UNESCAPED_UNICODE));
    check('the money is the same to the last row, PNRs too', $snap() === $m0);
    $lg = Database::fetch('SELECT boarding_stop, travel_date FROM booking_legs WHERE id = :l', ['l' => $c1['leg']]);
    check('the ticket carries the new line\'s pickup hour', str_contains((string) $lg['boarding_stop'], '18:30'), (string) $lg['boarding_stop']);
    check('no message row was written', $msgs($c1) === 0 && $msgs($c3) === 0 && $msgs($c4) === 0);
    check('the passenger\'s open request for that date is closed', Database::scalar('SELECT status FROM ticket_requests WHERE booking_id = :b', ['b' => $c1['id']], '') === 'done');
    $rv = [$rev($c1), $audits($c1)];
    $r = BusMove::run($s6, $t7, $plan, (int) $staff['id'], 'whole trip', 200);
    check('the same again: already, no new REV, no second audit row', count($r['already']) === 4 && $r['moved'] === [] && [$rev($c1), $audits($c1)] === $rv, json_encode($r, JSON_UNESCAPED_UNICODE));
    $r = BusMove::run($s6, $t7, [$c5['leg'] => ['L16']], (int) $staff['id'], 'x', 200);
    check('one that is on a third bus is left there', isset($r['failed'][$c5['leg']]) && $onTrip($c5) === $t8);
    $r = BusMove::run($s6, $t7, [$c2['leg'] => ['L30']], (int) $staff['id'], 'x', -1);
    check('no time left: nothing is started, it is counted as left', $r['left'] === 1 && $r['moved'] === []);
    foreach ([['is_blocked' => 1], ['status' => 'cancelled']] as $upd) {
        Database::update('schedules', $upd, 'id = :s', ['s' => $t7]);
        $r = BusMove::run($s6, $t7, [$c2['leg'] => ['L30']], (int) $staff['id'], 'x', 200);
        check('target ' . key($upd) . ': everything stops', $r['stop'] !== '' && $onTrip($c2) === $s6);
        Database::update('schedules', ['is_blocked' => 0, 'status' => 'scheduled'], 'id = :s', ['s' => $t7]);
    }

    echo "\nE  who still has to be told\n";
    $list = static fn(int $sid): array => array_column(BusMove::moved($sid), 'told', 'pnr');
    $m = $list($s6);
    check('the four that were moved here, and not the one whose message went by itself', count($m) === 4 && isset($m[$c1['pnr']], $m[$c3['pnr']], $m[$c4['pnr']], $m[$c6['pnr']]) && !isset($m[$c5['pnr']]) && !in_array(true, $m, true), json_encode($m));
    $row = array_values(array_filter(BusMove::moved($s6), static fn(array $x): bool => $x['pnr'] === $c1['pnr']))[0];
    check('a row says when, where and which seat; the words are ready', str_contains($row['when'], '18:30') && $row['stop'] === 'Bmbridge' && $row['seats'] === Seats::displayLabel('L8') && str_contains(rawurldecode($row['links']['wa']), 'बस बदलियो') && $row['tel'] === 'tel:+91' . Database::scalar('SELECT contact_phone FROM bookings WHERE id = :b', ['b' => $c1['id']]), json_encode($row, JSON_UNESCAPED_UNICODE));
    check('...no refund or money word in them', !preg_match('/refund|फिर्ता/ui', rawurldecode($row['links']['wa'] . $row['links']['sms'])));
    $pend = array_values(array_filter(BusMove::moved($s6), static fn(array $x): bool => $x['pnr'] === $c4['pnr']))[0];
    check('not paid yet: only a call', $pend['links'] === null && $pend['tel'] !== '');
    $told = new ReflectionMethod('BusMove', 'markTold');
    $told->invoke(null, $s6, $c1['id']); $told->invoke(null, $s6, $c1['id']);
    check('told once; the second tap writes nothing', $list($s6)[$c1['pnr']] === true && $msgs($c1) === 1 && $audits($c1, 'wa.handover') === 1);
    check('a booking that is not on the list cannot be marked', refusal(static fn() => $told->invoke(null, $s6, $c5['id'])) !== '' && $audits($c5, 'wa.handover') === 0);
    BookingService::rebookLeg($c3['id'], $t8, ['L12'], $D(25), (int) $staff['id'], 'again', 'outbound', true);
    Database::update('bookings', ['status' => 'cancelled'], 'id = :b', ['b' => $c6['id']]);
    $m = $list($s6);
    check('moved again, or cancelled: off the list', !isset($m[$c3['pnr']]) && !isset($m[$c6['pnr']]) && count($m) === 2, json_encode($m));

    echo "\nF  the words\n";
    $rr = array_values(array_filter(BusMove::moved($s5), static fn(array $x): bool => $x['pnr'] === $rt['pnr']))[0] ?? null;
    $wa = rawurldecode((string) ($rr['links']['wa'] ?? '')); $sms = rawurldecode((string) ($rr['links']['sms'] ?? ''));
    check('a moved return leg names itself in WhatsApp and SMS', str_contains($wa, '↩️ फर्किने बस: ' . $rr['when'] . ' · सिट ' . $rr['seats']) && str_contains($sms, 'return bus') && str_contains($sms, '18:00'), $wa . ' // ' . $sms);
    /* tellLast against the version before this change (git HEAD), on the same bookings */
    $old = (string) shell_exec('git -C ' . escapeshellarg($root) . ' show 339859c0:includes/ticketactions.php');
    if (str_contains($old, 'final class TicketActions')) {
        $tmp = tempnam(sys_get_temp_dir(), 'bmv');
        file_put_contents($tmp, str_replace('final class TicketActions', 'final class TicketActionsOld', $old)); require $tmp; @unlink($tmp);
        BookingService::rebookLeg($c5['id'], $a1, ['L16'], $D(1), (int) $staff['id'], 'again', 'outbound', true);
        $x = TicketActions::tellLast();
        check('tellLast after a change is byte for byte as before', $x !== '' && $x === TicketActionsOld::tellLast(), $x);
        BookingService::cancel($c5['pnr'], 'test', true, 'staff');
        $x = TicketActions::tellLast();
        check('...and after a cancel', $x !== '' && $x === TicketActionsOld::tellLast(), $x);
    } else {
        echo "  SKIP  tellLast against git history (no git here)\n";
        check('tellLast still answers', is_string(TicketActions::tellLast()));
    }

    echo "\nG  over HTTP\n";
    foreach ([['superadmin', [], true], ['manager', [], true], ['operations', [], true], ['agent', ['schedules.manage'], false], ['counter', ['schedules.manage', 'bookings.view'], false], ['accountant', [], false]] as [$role, $perm, $want]) {
        $as($role, $perm);
        check("may move a bus: $role" . ($perm !== [] ? ' with extra rights' : '') . ' = ' . ($want ? 'yes' : 'no'), BusMove::can() === $want);
    }
    $as('superadmin');
    if (!function_exists('curl_init')) {
        check('curl is loaded', false, 'run with -d extension=php_curl.dll');
    } else {
        $probe = stream_socket_server('tcp://127.0.0.1:0');
        $sn = (string) stream_socket_get_name($probe, false); fclose($probe);
        $port = (int) substr($sn, (int) strrpos($sn, ':') + 1);
        $ini = (string) php_ini_loaded_file(); $null = DIRECTORY_SEPARATOR === '\\' ? 'NUL' : '/dev/null';
        $proc = proc_open(array_merge([PHP_BINARY], $ini !== '' ? ['-c', $ini] : [], ['-S', "127.0.0.1:$port", '-t', $root]), [0 => ['file', $null, 'r'], 1 => ['file', $null, 'w'], 2 => ['file', $null, 'w']], $pipes, $root);
        register_shutdown_function(static function () use ($proc): void { @proc_terminate($proc); @proc_close($proc); });
        for ($i = 0; $i < 100; $i++) { $c = @fsockopen('127.0.0.1', $port, $e1, $e2, 0.2); if ($c !== false) { fclose($c); break; } usleep(100000); }
        $http = static function (string $user, string $url, ?array $form = null) use ($port): array {
            $jar = sys_get_temp_dir() . "/shg_{$user}_" . getmypid() . '.txt';
            $ch = curl_init("http://127.0.0.1:$port$url");
            curl_setopt_array($ch, [CURLOPT_RETURNTRANSFER => true, CURLOPT_FOLLOWLOCATION => false, CURLOPT_COOKIEJAR => $jar, CURLOPT_COOKIEFILE => $jar, CURLOPT_TIMEOUT => 90]);
            if ($form !== null) { curl_setopt($ch, CURLOPT_POST, true); curl_setopt($ch, CURLOPT_POSTFIELDS, http_build_query($form)); }
            $body = (string) curl_exec($ch); $code = (int) curl_getinfo($ch, CURLINFO_HTTP_CODE);
            curl_close($ch);
            return ['code' => $code, 'body' => $body, 'j' => json_decode($body, true)];
        };
        $csrf = static fn(string $h): string => preg_match('/<meta name="csrf-token" content="([^"]+)"/', $h, $m) === 1 ? html_entity_decode($m[1])
            : (preg_match('/name="' . preg_quote(CSRF_TOKEN_NAME, '/') . '"\s+value="([^"]+)"/', $h, $m) === 1 ? $m[1] : '');
        foreach (['bm_ops' => ['operations', []], 'bm_mgr' => ['manager', []], 'bm_agent' => ['agent', []], 'bm_desk' => ['counter', []], 'bm_desk2' => ['counter', ['schedules.manage']]] as $u => [$role, $perm]) {
            $pw = 'Bm!' . bin2hex(random_bytes(6));
            $id = (int) Database::insert('admins', ['username' => $u, 'password_hash' => password_hash($pw, PASSWORD_DEFAULT), 'full_name' => 'Bm ' . $role, 'role' => $role, 'permissions' => json_encode($perm), 'is_active' => 1, 'must_change_pw' => 0]);
            QuickUnlock::set($id, 'pin', '615273');
            try { Database::run("DELETE FROM rate_limits WHERE identifier IN ('127.0.0.1', '::1')"); } catch (Throwable $e) {}
            $l = $http($u, '/admin/login.php?classic=1&other=1');
            $http($u, '/admin/login.php', [CSRF_TOKEN_NAME => $csrf($l['body']), 'classic' => '1', 'username' => $u, 'password' => $pw]);
        }
        $s7 = $mkTrip($R1, $D(27)); $t9 = $mkTrip($R1, $D(28));
        $w1 = $book($s7, [['L8', 'Male', 'Bm <Tag> One']]); $w2 = $book($s7, [['L10', 'Male'], ['L9', 'Male']]); $w3 = $book($s7, [['L12', 'Male']], ['stop' => 'Bmnowhere @ 14:00']); $w4 = $book($s7, [['L14', 'Male']]); $w5 = $book($s7, [['L1', 'Female']]);
        Database::update('booking_passengers', ['boarded_at' => $D(27) . ' 12:50:00'], 'booking_id = :b', ['b' => $w4['id']]);
        $u7 = "/admin/trip-dashboard.php?sid=$s7&move=$s7"; $clean = static fn(string $h): bool => !preg_match('/(Warning|Notice|Fatal error|Deprecated)<\/b>:|UNCAUGHT/', $h);
        $cardOf = static fn(string $h): string => preg_match('~<div class="panel mv" id="bus-move">.*?<script>~s', $h, $m) === 1 ? $m[0] : '';
        $pg = $http('bm_mgr', $u7); $card = $cardOf($pg['body']);
        check('the card opens: 5 tickets, 6 people, still on sale, the other bus as a button', $pg['code'] === 200 && $clean($pg['body']) && str_contains($card, '5 टिकट, 6 जना') && str_contains($card, 'पहिले ब्लक गर्नुहोस्') && str_contains($card, 'to=' . $t9 . '#bus-move') && str_contains($card, 'बस साट्नुहोस्'), $pg['code'] . ' ' . substr(strip_tags($card), 0, 300));
        $pg = $http('bm_mgr', "$u7&to=$t9"); $card = $cardOf($pg['body']); $ck = $csrf($pg['body']);
        check('the plan: 3 ticked, 1 to ask first and not ticked, 1 by hand', $clean($pg['body']) && str_contains($card, 'Move 3</button>') && substr_count($card, ' checked>') === 3 && substr_count($card, 'type="checkbox"') === 4 && str_contains($card, 'चढिसकेका'), (string) substr_count($card, ' checked>'));
        check('names are escaped, no gender word, no count of women', str_contains($card, 'Bm &lt;Tag&gt; One') && !str_contains($card, '<Tag>') && !preg_match('/gender|female|\bmale\b|women|महिला|पुरुष|लिङ्ग/ui', strip_tags($card)));
        check('the boarded one has only a phone button', preg_match('~' . $w4['pnr'] . '.*?</span></div>|' . $w4['pnr'] . '~s', $card) === 1 && !str_contains($card, 'reschedule.php?pnr=' . $w4['pnr']));
        check('the swap card and the bus list are still there', str_contains($pg['body'], 'All Buses') && str_contains($http('bm_mgr', "/admin/trip-dashboard.php?date=" . $D(27) . "&swap=$s7")['body'], 'id="bus-swap"'));
        foreach (['bm_agent', 'bm_desk', 'bm_desk2'] as $u) {
            $x = $http($u, "$u7&to=$t9");
            $r = $http($u, "$u7&to=$t9", [CSRF_TOKEN_NAME => $csrf($x['body']) ?: 'x', 'action' => 'move_pax', 'ajax' => 1, 'from' => $s7, 'to' => $t9, "plan[{$w1['leg']}]" => 'L8']);
            check("$u: no card, and the move is refused", !str_contains($x['body'], 'id="bus-move"') && $r['code'] === 403 && $onTrip($w1) === $s7, $r['code'] . ' ' . substr($r['body'], 0, 160));
        }
        $f = static fn(array $b, string $seats, array $more = []): array => $more + ['action' => 'move_pax', 'ajax' => 1, 'from' => $s7, 'to' => $t9, "plan[{$b['leg']}]" => $seats];
        $r = $http('bm_mgr', $u7, [CSRF_TOKEN_NAME => 'wrong'] + $f($w1, 'L8'));
        check('a wrong token: JSON, stop, nothing moved', ($r['j']['stop'] ?? null) === true && $r['code'] === 419 && $onTrip($w1) === $s7, $r['body']);
        $r = $http('bm_mgr', $u7, [CSRF_TOKEN_NAME => $ck] + $f($w1, 'L8'));
        check('one ticket: JSON answer, moved', ($r['j']['moved'] ?? 0) === 1 && $r['j']['stop'] === false && $onTrip($w1) === $t9, $r['body']);
        $r = $http('bm_mgr', $u7, [CSRF_TOKEN_NAME => $ck] + $f($w1, 'L8'));
        check('the same tap again counts as moved, nothing is written', ($r['j']['moved'] ?? 0) === 1 && $rev($w1) === 1 && $audits($w1) === 1, $r['body']);
        $r = $http('bm_mgr', $u7, [CSRF_TOKEN_NAME => $ck] + $f($w5, 'L8'));
        check('a refused one: its PNR and the reason, the run may go on', ($r['j']['moved'] ?? 1) === 0 && $r['j']['stop'] === false && str_contains($r['j']['message'], $w5['pnr'] . ' — '), $r['body']);
        $r = $http('nobody', $u7, [CSRF_TOKEN_NAME => $ck] + $f($w2, 'L10,L9'));
        check('signed out: no JSON, so the script says "sign in again"', $r['j'] === null && $onTrip($w2) === $s7, (string) $r['code']);
        $r = $http('bm_ops', "$u7&to=$t9"); $ck2 = $csrf($r['body']);
        $r = $http('bm_ops', "$u7&to=$t9", [CSRF_TOKEN_NAME => $ck2, 'action' => 'move_pax', 'from' => $s7, 'to' => $t9, "plan[{$w2['leg']}]" => 'L10,L9', "plan[{$w5['leg']}]" => 'L1']);
        $card = $cardOf($r['body']);
        check('without the script the form moves the whole plan and shows who to tell first', $r['code'] === 200 && $clean($r['body']) && $onTrip($w2) === $t9 && $onTrip($w5) === $t9 && str_contains($r['body'], '2 टिकट सारियो') && str_contains($card, 'Still to tell: 3') && strpos($card, 'Still to tell') < strpos($card, 'Which bus?'), substr(strip_tags($card), 0, 400));
        $r = $http('bm_mgr', $u7, [CSRF_TOKEN_NAME => $ck, 'action' => 'move_told', 'from' => $s7, 'booking_id' => $w1['id']]);
        check('"told" takes one off the list', str_contains($cardOf($r['body']), 'Still to tell: 2') && str_contains($cardOf($r['body']), 'Told (1)'), substr(strip_tags($cardOf($r['body'])), 0, 300));
        Database::update('schedules', ['status' => 'cancelled', 'seats_booked' => 0], 'id = :s', ['s' => $s7]);
        Database::update('booking_legs', ['schedule_id' => $t9, 'travel_date' => $D(28)], 'id IN (' . $w3['leg'] . ',' . $w4['leg'] . ')', []);
        Database::run('UPDATE booking_seats SET schedule_id = :t WHERE leg_id IN (' . $w3['leg'] . ',' . $w4['leg'] . ')', ['t' => $t9]);
        $sc = $http('bm_mgr', '/admin/schedule.php?date=' . $D(27));
        check('the cancelled row keeps the way in with nobody left', $clean($sc['body']) && str_contains($sc['body'], "move=$s7#bus-move") && !str_contains($sc['body'], "manifest.php?sid=$s7&amp;"), (string) $sc['code']);
        check('...and the cancel window offers the move first', str_contains($sc['body'], 'canMove: true') && str_contains($sc['body'], 'After this you can move all passengers on one screen.') && str_contains($sc['body'], 'पहिले यात्रु सार्नुहोस्'));
        $x = $cardOf($http('bm_mgr', $u7)['body']);
        check('...behind it the list of who is not told', str_contains($x, 'Still to tell: 2') && str_contains($x, 'Nobody is left'), substr(strip_tags($x), 0, 300));
        $tr = $http('bm_mgr', '/admin/trips.php?view=all');
        check('the trips page has the link, not for a desk', $clean($tr['body']) && str_contains($tr['body'], "move=$s7#bus-move") && !str_contains($http('bm_desk', '/admin/trips.php?view=all')['body'], "move=$s7#bus-move"), (string) $tr['code']);
        Database::update('schedules', ['status' => 'departed'], 'id = :s', ['s' => $s4]);
        $x = $cardOf($http('bm_mgr', "/admin/trip-dashboard.php?sid=$s4&move=$s4&to=$t9")['body']);
        check('a bus on the road: the manager reads "swap the bus" and has no move button', str_contains($x, 'बस बाटोमा छ') && str_contains($x, "swap=$s4") && !str_contains($x, 'id="mvGo"'), substr(strip_tags($x), 0, 300));

        preg_match_all('~<script>(.*?)</script>~s', $pg['body'], $js);
        $own = implode("\n", array_filter($js[1], static fn(string $s): bool => str_contains($s, "getElementById('mvForm')")));
        check('the card script is old-browser JS', $own !== '' && !preg_match('/=>|\b(let|const)\s|`/', $own));
        $tmp = tempnam(sys_get_temp_dir(), 'bmv') . '.js'; file_put_contents($tmp, $own);
        exec('node --check ' . escapeshellarg($tmp) . ' 2>&1', $o, $rc); @unlink($tmp);
        check('...and it parses', $rc === 0 || $rc === 127 || str_contains(implode(' ', $o), 'not recognized'), implode(' ', $o));
        foreach (BM_USERS as $u) { @unlink(sys_get_temp_dir() . "/shg_{$u}_" . getmypid() . '.txt'); }
        @unlink(sys_get_temp_dir() . '/shg_nobody_' . getmypid() . '.txt');
    }

    echo "\nI  the hour of the new bus (review, 25 Dec 2026)\n";
    $as('superadmin');
    $lbl = static fn(array $b): array => (array) Database::fetch('SELECT boarding_stop, drop_stop, boarding_time FROM booking_legs WHERE id = :l', ['l' => $b['leg']]);
    $hd  = static fn(int $d): string => date('Y-m-d', strtotime('+' . (500 + $d) . ' days'));
    $i1  = $mkTrip($R1, $hd(0), ['slot' => 2, 'dep_time_override' => '16:00:00', 'status' => 'cancelled']); $i2 = $mkTrip($R1, $hd(0));
    $e1  = $book($i1, [['L8', 'Male']], ['stop' => 'Bmbridge @ 18:00', 'drop' => 'Bmborder @ 12:00']);
    $w   = $where(BusMove::preview($i1, $i2));
    check('a 16:00 extra bus onto the 13:00 daily bus: the plan says 18:00 -> 15:00', $w[$e1['leg']][0] === 'same' && $w[$e1['leg']][1]['oldAt'] === '18:00' && $w[$e1['leg']][1]['newAt'] === '15:00', json_encode($w[$e1['leg']]));
    BusMove::run($i1, $i2, [$e1['leg'] => ['L8']], (int) $staff['id'], 'test', 200);
    $m = BusMove::moved($i1)[0] ?? [];
    check('...the ticket and the message carry the daily bus\'s hour', $lbl($e1)['boarding_stop'] === 'Bmbridge @ 15:00' && $lbl($e1)['drop_stop'] === 'Bmborder @ 09:00'
        && str_ends_with((string) ($m['when'] ?? ''), '15:00') && !str_contains(rawurldecode((string) ($m['links']['sms'] ?? '18:00')), '18:00'), json_encode([$lbl($e1), $m]));

    $i3 = $mkTrip($R1, $hd(1)); $i4 = $mkTrip($R1, $hd(1), ['slot' => 2, 'dep_time_override' => '18:00:00']);
    $e2 = $book($i3, [['L8', 'Male']], ['stop' => 'Bmbridge @ 15:00']);
    $e3 = $book($i3, [['L10', 'Male']], ['stop' => 'Bmtown', 'time' => '13:00:00']);     // as agentpro-edit stores a changed pickup
    $e4 = $book($i3, [['L12', 'Male']], ['stop' => 'Bmtown', 'time' => '12:20:00']);     // agreed with the passenger
    $w  = $where(BusMove::preview($i3, $i4));
    check('the daily bus onto an 18:00 extra bus: 15:00 -> 20:00', $w[$e2['leg']][0] === 'same' && $w[$e2['leg']][1]['newAt'] === '20:00', json_encode($w[$e2['leg']]));
    check('a stored time that is only the timetable\'s follows the bus', $w[$e3['leg']][0] === 'same' && $w[$e3['leg']][1]['newAt'] === '18:00', json_encode($w[$e3['leg']]));
    check('an agreed time moves with the bus on the same line: 12:20 -> 17:20', $w[$e4['leg']][0] === 'same' && $w[$e4['leg']][1]['oldAt'] === '12:20' && $w[$e4['leg']][1]['newAt'] === '17:20', json_encode($w[$e4['leg']]));
    BusMove::run($i3, $i4, [$e2['leg'] => ['L8'], $e3['leg'] => ['L10'], $e4['leg'] => ['L12']], (int) $staff['id'], 'test', 200);
    $m = array_column(BusMove::moved($i3), null, 'pnr');
    check('...after the move: the same day, the right hour', str_ends_with($m[$e2['pnr']]['when'], '20:00') && $m[$e3['pnr']]['when'] === date('D, j M', strtotime($hd(1))) . ' 18:00' && $lbl($e3)['boarding_time'] === null, json_encode([$m[$e2['pnr']]['when'], $m[$e3['pnr']]['when'], $lbl($e3)]));
    check('...the agreed one too', str_ends_with($m[$e4['pnr']]['when'], '17:20') && $m[$e4['pnr']]['links'] !== null && $lbl($e4)['boarding_time'] === '17:20:00', json_encode($m[$e4['pnr']]));

    /* another line: nobody can work an agreed time out */
    $i7 = $mkTrip($R1, $hd(4)); $i8 = $mkTrip($R2, $hd(4));
    $e4 = $book($i7, [['L12', 'Male']], ['stop' => 'Highway Hotel', 'time' => '12:20:00']);
    $w  = $where(BusMove::preview($i7, $i8));
    check('onto another line: asked first, not ticked', $w[$e4['leg']][0] === 'ask' && str_contains($w[$e4['leg']][1]['notes'][0], 'चढ्ने समय') && $w[$e4['leg']][1]['newAt'] === '', json_encode($w[$e4['leg']]));
    BusMove::run($i7, $i8, [$e4['leg'] => ['L12']], (int) $staff['id'], 'test', 200);
    check('...the single-move pages warn as well', str_contains(BookingService::stopWarning($e4['id']), '12:20'), BookingService::stopWarning($e4['id']));
    $a = Database::fetch("SELECT old_value, new_value FROM audit_logs WHERE action = 'booking.reschedule' AND entity_id = :p ORDER BY id DESC LIMIT 1", ['p' => $e4['pnr']]);
    check('...a kept time is no change in the activity log', (json_decode((string) $a['old_value'], true)['boarding_time'] ?? 1) === (json_decode((string) $a['new_value'], true)['boarding_time'] ?? 2), json_encode($a));
    $m = array_column(BusMove::moved($i7), null, 'pnr');
    check('...no ready message with an old hour', $m[$e4['pnr']]['links'] === null && str_contains($m[$e4['pnr']]['when'], 'समय मिलाउनुहोस्') && $lbl($e4)['boarding_time'] === '12:20:00', json_encode($m[$e4['pnr']]));
    Database::update('booking_legs', ['boarding_time' => '17:30:00'], 'id = :l', ['l' => $e4['leg']]);
    $m = array_column(BusMove::moved($i7), null, 'pnr');
    check('...corrected on the ticket: the message is back with the new hour', $m[$e4['pnr']]['links'] !== null && str_ends_with($m[$e4['pnr']]['when'], '17:30'), json_encode($m[$e4['pnr']]));
    /* a place somebody typed keeps its words */
    $i9 = $mkTrip($R1, $hd(5)); $ia = $mkTrip($R1, $hd(5), ['slot' => 2, 'dep_time_override' => '18:00:00']); $ib = $mkTrip($R1, $hd(6), ['dep_time_override' => '15:00:00']);
    $e6 = $book($i9, [['L8', 'Male']], ['stop' => 'Bmbridge, Old Gate @ 15:00', 'drop' => 'Bmborder, Bus Park']);
    BusMove::run($i9, $ia, [$e6['leg'] => ['L8']], (int) $staff['id'], 'test', 200);
    check('a typed pickup and drop keep their words, only the hour changes', $lbl($e6)['boarding_stop'] === 'Bmbridge, Old Gate @ 20:00' && $lbl($e6)['drop_stop'] === 'Bmborder, Bus Park', json_encode($lbl($e6)));
    BookingService::rebookLeg($e6['id'], $ib, ['L8'], $hd(6), (int) $staff['id'], 'test', 'outbound', true, false);
    check('...and onto a retimed daily bus: the timetable label, two hours later in truth', $lbl($e6)['boarding_stop'] === 'Bmbridge, Old Gate @ 15:00'
        && date('H:i', Boarding::pickupTs($hd(6), $lbl($e6)['boarding_stop'], null, '15:00:00', '13:00:00', 1, $R1)) === '17:00', json_encode($lbl($e6)));

    $i5 = $mkTrip($R1, $hd(2)); $i6 = $mkTrip($R1, $hd(3));
    $e5 = $book($i5, [['L8', 'Male']], ['stop' => 'Bmtown', 'time' => '12:20:00']);
    check('the same line at the same hour on another day keeps an agreed time', $where(BusMove::preview($i5, $i6))[$e5['leg']][0] === 'same');

    echo "\nH  the unpaid-cash cron\n";
    $soon = time() + 600;                              // pickup in 10 minutes, cut 30 minutes before
    $R5 = $mkRoute('BMV5', 'Bmtown', 'Bmborder', date('H:i:00', $soon), [['boarding', 'Bmtown', date('H:i:00', $soon)], ['drop', 'Bmborder', '09:00:00']]);
    Boarding::flush();
    $k1 = $mkTrip($R5, date('Y-m-d', $soon)); $k2 = $mkTrip($R5, date('Y-m-d', $soon), ['slot' => 2, 'status' => 'cancelled']);
    $q1 = $book($k1, [['L8', 'Male']], ['cod' => 1, 'source' => 'web', 'stop' => 'Bmtown']); $q2 = $book($k2, [['L8', 'Male']], ['cod' => 1, 'source' => 'web', 'stop' => 'Bmtown']);
    Settings::set('cod_autocancel_minutes', '30', 'int', 'booking', false); Settings::flush();
    $o = (string) shell_exec('"' . PHP_BINARY . '" -c "' . php_ini_loaded_file() . '" "' . $root . '/cron/expire.php" 2>&1');
    $stat = static fn(array $b): string => (string) Database::scalar('SELECT status FROM bookings WHERE id = :b', ['b' => $b['id']], '');
    check('an unpaid cash ticket on a running bus is still cancelled', $stat($q1) === 'cancelled', $stat($q1) . ' ' . substr($o, 0, 300));
    check('one on a bus the company cancelled stays, to be moved', $stat($q2) === 'confirmed', $stat($q2));
} catch (Throwable $e) {
    check('the test ran to its end', false, get_class($e) . ': ' . $e->getMessage() . ' @ ' . basename($e->getFile()) . ':' . $e->getLine());
}

echo "\n" . ($fail === 0 ? 'ALL PASS' : 'FAILED') . " - $pass passed, $fail failed\n";
exit($fail === 0 ? 0 : 1);
