<?php
/** os1-offline-seats-test.php (30 Dec 2026) - a counter's own berths: nobody else sells them, one device holds them, an offline ticket keeps its berth, a clash waits for the office. Test databases only. */
declare(strict_types=1);
if (PHP_SAPI !== 'cli') { http_response_code(403); exit('CLI only.'); }
require_once dirname(__DIR__) . '/includes/bootstrap.php';
if (!str_contains(DB_NAME, 'test')) { exit("Refusing to run: not a test database.\n"); }
foreach (['quickticket', 'offlinequeue', 'offlineseats', 'agentwallet', 'booking'] as $f) { require_once INCLUDE_PATH . '/' . $f . '.php'; }
$staffOf = static fn(int $id): array => (array) Database::fetch('SELECT * FROM admins WHERE id = :i', ['i' => $id]);
$as = static function (array $a): void { $_SESSION[ADMIN_SESSION_KEY] = ['id' => (int) $a['id'], 'username' => $a['username'], 'full_name' => $a['full_name'], 'role' => $a['role'], 'permissions' => [], 'last_seen' => time()]; };
$item = static fn(int $n, array $seats, array $x): array => $x + ['uuid' => sprintf('0a51%04d-aaaa-4bbb-8ccc-%012d', $n, getmypid()), 'name' => 'Os Pax ' . $n, 'phone' => '91000615' . sprintf('%02d', $n % 100), 'country' => 'IN', 'gender' => 'Male', 'seats' => count($seats), 'seatNos' => $seats, 'direction' => 'toNepal', 'boarding' => 'Mehsana', 'pay' => 'cash', 'cash' => 2200, 'takenAt' => date('c', time() - 3600)];
if (($argv[1] ?? '') === 'race') {      // a second process: the same berth at the same moment
    $a = $staffOf((int) $argv[2]); $as($a); while (microtime(true) < (float) $argv[5]) { usleep(500); }
    $r = OfflineQueue::sync($item((int) $argv[6], [$argv[4]], ['scheduleId' => (int) $argv[3], 'date' => $argv[7], 'must' => 1]), $a); echo $r['status']; exit;
}
$pass = $fail = 0;
function check(string $l, bool $ok, mixed $x = ''): void { global $pass, $fail; $ok ? $pass++ : $fail++; echo '  ' . ($ok ? 'PASS' : 'FAIL') . "  $l" . ($ok ? '' : ' - ' . substr(is_string($x) ? $x : (string) json_encode($x, JSON_UNESCAPED_UNICODE), 0, 500)) . "\n"; }
function refused(callable $f): string { try { $f(); return ''; } catch (RuntimeException $e) { return $e instanceof PDOException ? '' : $e->getMessage(); } }
$SA = $staffOf((int) Database::scalar("SELECT id FROM admins WHERE is_active = 1 AND role = 'superadmin' ORDER BY id LIMIT 1")); $as($SA); $by = (int) $SA['id'];
$tidy = static function (): void {
    foreach (Database::fetchAll("SELECT id FROM bookings WHERE contact_phone LIKE '%91000615%'") as $b) { try { Seats::releaseBooking((int) $b['id']); } catch (Throwable $e) {} Database::delete('bookings', 'id = :i', ['i' => $b['id']]); }
    Database::query("DELETE FROM offline_requests WHERE uuid LIKE '0a51%'"); Database::query('DELETE FROM seat_blocks WHERE desk_code IS NOT NULL'); Database::query('DELETE FROM offline_seat_plan'); Database::query('DELETE FROM offline_seat_bus');
    foreach (['OSA', 'OSB'] as $c) { foreach (Database::fetchAll('SELECT admin_id FROM admin_profiles WHERE counter_code = :c', ['c' => $c]) as $p) { Database::delete('admin_profiles', 'admin_id = :i', ['i' => $p['admin_id']]); try { Database::delete('admins', 'id = :i', ['i' => $p['admin_id']]); } catch (Throwable $e) {} } Database::delete('counter_locations', 'code = :c', ['c' => $c]); }
};
$onWas = Settings::getBool('offline_queue_on', false);
try {
    $tidy(); Settings::set('offline_queue_on', '1', 'bool'); Settings::flush(); $st = [];
    foreach (['OSA', 'OSB'] as $i => $c) { CounterDesk::save(['code' => $c, 'name' => "Os Test $c", 'country' => 'IN', 'is_active' => 1, 'default_direction' => 'toNepal']); $id = (int) Database::insert('admins', ['username' => 'os-' . strtolower($c), 'password_hash' => 'x', 'full_name' => "Os $c", 'role' => 'counter', 'is_active' => 1, 'must_change_pw' => 0]); AgentWallet::saveProfile($id, ['counter_code' => $c, 'counter_name' => "Os Test $c"]); $st[$c] = $staffOf($id); }
    $r = array_values(array_filter(QuickTicket::routes(), static fn(array $x): bool => $x['direction'] === 'toNepal'))[0]; $sc = null;
    for ($i = 2; $i < 13 && $sc === null; $i++) { $x = Seats::schedule((int) $r['id'], addDaysISO(todayISO(), $i)); if ((int) $x['is_blocked'] === 0 && $x['status'] === 'scheduled' && count(Seats::bookedPhysical((int) $x['id'])) < 10) { $sc = $x; } }
    if ($sc === null) { throw new RuntimeException('no quiet bus to test on'); }
    $sid = (int) $sc['id']; $D = (string) $sc['travel_date']; $coach = Seats::coachForSchedule($sid); $A = 'aaaaaaaa-1111-4111-8111-111111111111'; $B = 'bbbbbbbb-2222-4222-8222-222222222222';
    $av = Seats::availabilityForSchedule($sid, 'sharing'); $free = array_map('strval', $av['available']); $women = array_map('strval', $av['female'] ?? []); $cab = [];
    foreach ($free as $s) { $u = Seats::unitSeats(Seats::unitKey($s), $coach); if (count($u) === 2 && array_diff($u, $free) === [] && array_intersect($u, $women) === []) { $cab[Seats::unitKey($s)] = $u; } }
    $cab = array_values($cab); [$c1, $c2, $c3, $c4] = $cab; $own = array_merge($c1, $c2); $T = ['scheduleId' => $sid, 'date' => $D];
    $sync = static function (array $it, array $who) use ($as): array { $as($who); return OfflineQueue::sync($it, $who); }; $open = static fn(string $s): bool => in_array($s, array_map('strval', Seats::availabilityForSchedule($sid, 'sharing')['available']), true);
    /* the plan */
    check('half a cabin, too many, and a berth that is not there: refused', refused(static fn() => OfflineSeats::savePlan('OSA', 'toNepal', [$c1[0]], $by)) !== '' && refused(static fn() => OfflineSeats::savePlan('OSA', 'toNepal', array_merge(...array_slice($cab, 0, 7)), $by)) !== '' && refused(static fn() => OfflineSeats::savePlan('OSA', 'toNepal', ['L99'], $by)) !== '');
    $p = OfflineSeats::savePlan('OSA', 'toNepal', $own, $by); check('four berths for counter A on every coming bus', OfflineSeats::held($sid, 'OSA') == $own || array_diff($own, OfflineSeats::held($sid, 'OSA')) === [], $p);
    check('counter B cannot be given the same ones', refused(static fn() => OfflineSeats::savePlan('OSB', 'toNepal', $c1, $by)) !== ''); OfflineSeats::savePlan('OSB', 'toNepal', $c3, $by);
    check('nobody finds them free: website, office, other counter', !$open($own[0]) && !$open($c3[0]));
    /* nobody else sells them */
    $x = $sync($item(1, [$own[0]], $T + ['must' => 1]), $st['OSB']); check('counter B with internet: refused', $x['status'] === 'rejected', $x);
    $x = $sync($item(2, [$own[0]], $T + ['must' => 1, 'station' => $A]), $st['OSA']); check('counter A before a device holds them: refused', $x['status'] === 'rejected', $x);
    $as($SA); $x = refused(static fn() => QuickTicket::sell(['name' => 'Os Office', 'phone' => '9100061590', 'country' => 'IN', 'gender' => 'Male', 'seats' => 1, 'direction' => 'toNepal', 'date' => $D, 'boarding' => 'Mehsana', 'pay' => 'cash', 'pin' => ['scheduleId' => $sid, 'seats' => [$own[0]], 'genders' => ['Male']]], $SA)); check('the office: refused too', $x !== '');
    /* one device */
    $days = OfflineSeats::daysFor('OSA', $A); check('device 1 gets counter A\'s buses', in_array($sid, array_column($days, 'sid'), true), $days); check('device 2 of the same counter does not', !in_array($sid, array_column(OfflineSeats::daysFor('OSA', $B), 'sid'), true));
    $x = $sync($item(3, [$own[0]], $T + ['must' => 1, 'station' => $B]), $st['OSA']); check('device 2 cannot sell them', $x['status'] === 'rejected', $x);
    $x = $sync($item(4, [$own[0]], $T + ['must' => 1, 'station' => $A]), $st['OSB']); check('counter B with device 1\'s number cannot either', $x['status'] === 'rejected', $x);
    /* an hour with no internet: three paper tickets, meanwhile the website sells */
    $as($SA); $web = QuickTicket::sell(['name' => 'Os Web', 'phone' => '9100061591', 'country' => 'IN', 'gender' => 'Male', 'seats' => 1, 'direction' => 'toNepal', 'date' => $D, 'boarding' => 'Mehsana', 'pay' => 'cash'], $SA); check('a sale without a chosen berth goes elsewhere', array_intersect($web['seats'], array_merge($own, $c3)) === [], $web['seats']);
    $it = $item(5, [$own[0]], $T + ['own' => 1, 'station' => $A]); $x = $sync($it, $st['OSA']); $bk = Database::fetchAll('SELECT s.seat_no FROM booking_seats s JOIN bookings b ON b.id = s.booking_id WHERE b.pnr = :p', ['p' => (string) $x['pnr']]);
    check('the paper\'s berth is the ticket\'s berth', $x['status'] === 'ticketed' && count($bk) === 1 && $bk[0]['seat_no'] === $own[0], [$x, $bk]); check('sent again: the same ticket, not a second', $sync($it, $st['OSA'])['pnr'] === $x['pnr'] && (int) Database::scalar("SELECT COUNT(*) FROM bookings WHERE contact_phone LIKE '%9100061505'") === 1);
    $y = $sync($item(6, [$own[2], $own[3]], $T + ['own' => 1, 'station' => $A, 'cash' => 4400]), $st['OSA']); check('two people, two own berths', $y['status'] === 'ticketed' && count($y['seats']) === 2, $y);
    $bid = (int) Database::scalar('SELECT id FROM bookings WHERE pnr = :p', ['p' => $x['pnr']]); Seats::releaseBooking($bid); check('a cancelled ticket\'s berth stays the counter\'s, not a stranger\'s', !$open($own[0]) && OfflineSeats::as('OSA', static fn(): bool => $open($own[0])));
    check('the seat map and the AI cannot open a kept berth', refused(static fn() => Seats::unblockSeat($sid, $own[1], $by)) !== '' && in_array($own[1], OfflineSeats::held($sid, 'OSA'), true));
    /* own and ordinary berths together, with internet */
    $w = $sync($item(8, [$own[0], $c4[1]], $T + ['must' => 1, 'station' => $A, 'cash' => 4400]), $st['OSA']); check('an own berth and an ordinary one on one ticket', $w['status'] === 'ticketed' && count($w['seats']) === 2, $w); Seats::releaseBooking((int) Database::scalar('SELECT id FROM bookings WHERE pnr = :p', ['p' => $w['pnr']]));
    /* a clash */
    OfflineSeats::free($sid, 'OSA', false, $by); check('the office opens the rest to everybody', $open($own[1]) && OfflineSeats::ensure($sid, 'OSA')['held'] === []); check('the old device does not take them back', !OfflineSeats::take($sid, 'OSA', $A));
    $as($SA); QuickTicket::sell(['name' => 'Os Late', 'phone' => '9100061592', 'country' => 'IN', 'gender' => 'Male', 'seats' => 1, 'direction' => 'toNepal', 'date' => $D, 'boarding' => 'Mehsana', 'pay' => 'cash', 'pin' => ['scheduleId' => $sid, 'seats' => [$own[1]], 'genders' => ['Male']]], $SA);
    $z = $sync($item(7, [$own[1]], $T + ['own' => 1, 'station' => $A]), $st['OSA']); check('an old paper for that berth: on the office\'s list, no other berth in silence', $z['status'] === 'failed' && str_contains((string) $z['reason'], $own[1]) && (int) Database::scalar("SELECT COUNT(*) FROM bookings WHERE contact_phone LIKE '%9100061507'") === 0, $z);
    check('...and it is where the office looks', in_array('Os Pax 7', array_column(OfflineQueue::needingAttention(null), 'name'), true));
    /* the device is changed */
    OfflineSeats::take($sid, 'OSB', $B); OfflineSeats::free($sid, 'OSB', true, $by); check('given to another device: the old one, still online, is not faster', !OfflineSeats::take($sid, 'OSB', $B)); check('...the new one holds, the old one not', OfflineSeats::take($sid, 'OSB', $A) && !OfflineSeats::holds($sid, 'OSB', $B));
    OfflineSeats::savePlan('OSB', 'toNepal', [], $by); check('a smaller plan takes nothing from a device that may have sold', OfflineSeats::held($sid, 'OSB') == $c3, OfflineSeats::held($sid, 'OSB'));
    CounterDesk::deactivate('OSB'); check('a closed counter keeps no berth', OfflineSeats::held($sid, 'OSB') === [] && $open($c3[0]) && OfflineSeats::plan('OSB', 'toNepal') === []);
    check('an agent never has own berths', OfflineSeats::deskFor(['id' => $st['OSA']['id'], 'role' => 'agent'], 'OSA') === '');
    /* the closing time counts when the paper was cut */
    $ckWas = Settings::get('sales_close_clock', []); $code = strtolower((string) $r['route_code']); Settings::set('sales_close_clock', [$code => ['all' => '12:00', 'tz' => 'Asia/Kolkata']], 'json'); Settings::flush(); $noon = strtotime(todayISO() . ' 12:00'); $cl = static function (?int $at) use ($r): bool { Boarding::$soldAt = $at; $c = Boarding::clockClose($r, todayISO(), 'counter'); Boarding::$soldAt = null; return (bool) ($c['closed'] ?? false); };
    check('cut at 11:50 it counts as before 12:00, at 12:10 as after', !$cl($noon - 600) && $cl($noon + 600)); $cs = OfflineSeats::closing((int) $st['OSA']['id']); check('the device is told the same time', ($cs['toNepal']['all'] ?? 0) === 720, $cs); check('nothing of it stays for the next sale', Boarding::$soldAt === null);
    Settings::set('sales_close_clock', $ckWas, 'json'); Settings::flush();
    /* two people, one berth, the same second */
    $at = sprintf('%.3f', microtime(true) + 2.5); $pr = []; $env = getenv(); foreach (['OSA', 'OSB', 'OSA'] as $i => $c) { $pr[$i] = [proc_open([PHP_BINARY, '-d', 'extension=fileinfo', __FILE__, 'race', (string) $st[$c]['id'], (string) $sid, $c4[0], $at, (string) (20 + $i), $D], [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $io, null, $env), $io]; }
    $got = array_map(static function (array $p): string { $o = trim((string) stream_get_contents($p[1][1])); proc_close($p[0]); return $o; }, $pr); $n = (int) Database::scalar('SELECT COUNT(*) FROM booking_seats WHERE schedule_id = :s AND seat_no = :n AND released_at IS NULL', ['s' => $sid, 'n' => $c4[0]]);
    check('three counters, one berth, one moment: one ticket', $n === 1 && count(array_filter($got, static fn(string $g): bool => str_ends_with($g, 'ticketed'))) === 1, $got);
    check('no berth of the bus is sold twice', (int) Database::scalar('SELECT COUNT(*) FROM (SELECT seat_no FROM booking_seats WHERE schedule_id = :s AND released_at IS NULL GROUP BY seat_no HAVING COUNT(*) > 1) t', ['s' => $sid]) === 0);
    $m = Database::fetch("SELECT COUNT(*) c, SUM(b.total_amount) t, (SELECT SUM(p.amount) FROM payments p JOIN bookings q ON q.id = p.booking_id WHERE q.contact_phone LIKE '%91000615%' AND p.status = 'verified') v FROM bookings b WHERE b.contact_phone LIKE '%91000615%'"); check('every ticket\'s money is in the books, to the rupee', (float) $m['t'] > 0 && (float) $m['t'] === (float) $m['v'], $m);
} catch (Throwable $e) { check('no crash', false, $e->getMessage() . ' ' . basename($e->getFile()) . ':' . $e->getLine()); }
finally { $as($SA); try { $tidy(); } catch (Throwable $e) { echo '  tidy: ' . $e->getMessage() . "\n"; } Settings::set('offline_queue_on', $onWas ? '1' : '0', 'bool'); }
echo "$pass passed, $fail failed\n"; exit($fail ? 1 : 0);
