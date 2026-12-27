<?php
/** sf1-seat-first-test.php (27 Dec 2026) - the tapped berth, the seat board, remote print, passengers' requests, the bus calendar. Test databases only. */
declare(strict_types=1);
if (PHP_SAPI !== 'cli') { http_response_code(403); exit('CLI only.'); }
if (($argv[1] ?? '') === '--api') {
    $_SERVER += ['REQUEST_METHOD' => 'GET', 'HTTP_HOST' => 'localhost', 'REMOTE_ADDR' => '127.0.0.1', 'HTTP_USER_AGENT' => 'sf1'];
    parse_str($argv[4], $_GET);
    require_once dirname(__DIR__) . '/api/_init.php';
    if (session_status() !== PHP_SESSION_ACTIVE) { @session_start(); }
    $u = Database::fetch('SELECT id, username, full_name, role FROM admins WHERE id = :i', ['i' => (int) $argv[3]]);
    if ($u) { $_SESSION[ADMIN_SESSION_KEY] = $u + ['permissions' => [], 'last_seen' => time(), 'qk_ok' => true]; }
    chdir(dirname(__DIR__) . '/api');
    require dirname(__DIR__) . '/api/' . $argv[2] . '.php';
    exit;
}
if (($argv[1] ?? '') === '--desk') {
    $_SERVER += ['REQUEST_METHOD' => 'POST', 'HTTP_HOST' => 'localhost', 'REMOTE_ADDR' => '127.0.0.1', 'HTTP_USER_AGENT' => 'sf1', 'CONTENT_TYPE' => 'application/x-www-form-urlencoded', 'HTTP_X_CSRF_TOKEN' => 't'];
    require_once dirname(__DIR__) . '/api/_init.php';
    if (session_status() !== PHP_SESSION_ACTIVE) { @session_start(); }
    $u = Database::fetch('SELECT id, username, full_name, role FROM admins WHERE id = :i', ['i' => (int) $argv[2]]);
    $_SESSION[ADMIN_SESSION_KEY] = $u + ['permissions' => [], 'last_seen' => time(), 'qk_ok' => true]; $_SESSION[CSRF_TOKEN_NAME] = 't'; $_POST = (array) json_decode((string) file_get_contents($argv[3]), true);
    require dirname(__DIR__) . '/api/pos-desk.php';
    exit;
}
require_once dirname(__DIR__) . '/includes/bootstrap.php';
if (!str_contains(DB_NAME, 'test') && !in_array(DB_NAME, ['shari_pos', 'shari_bp1', 'shari_bp2'], true)) { exit("Refusing to run: not a test database.\n"); }
foreach (['fare', 'seats', 'qr', 'pdf', 'ticket', 'booking', 'notify', 'quickticket', 'offlinequeue', 'advancepay', 'counterdesk', 'posjobs', 'dayplan', 'slip80', 'rundays', 'tripnow', 'ticketlink'] as $f) { require_once INCLUDE_PATH . '/' . $f . '.php'; }
$pass = 0; $fail = 0;
function check(string $l, bool $ok, string $x = ''): void { global $pass, $fail; $ok ? $pass++ : $fail++; echo '  ' . ($ok ? 'PASS' : 'FAIL') . "  $l" . (!$ok && $x !== '' ? " - $x" : '') . "\n"; }
function u4(): string { $d = random_bytes(16); $d[6] = chr((ord($d[6]) & 0x0f) | 0x40); $d[8] = chr((ord($d[8]) & 0x3f) | 0x80); return vsprintf('%s%s-%s-%s-%s-%s%s%s', str_split(bin2hex($d), 4)); }
$api = static function (string $f, int $as, string $q): array { $o = (string) shell_exec(escapeshellarg(PHP_BINARY) . ' ' . escapeshellarg(__FILE__) . " --api $f $as " . escapeshellarg($q)); return (array) json_decode(substr($o, (int) strpos($o, '{')), true); };
$D = addDaysISO(todayISO(), 55); $PH = '90000088';
$A = Database::fetch("SELECT * FROM admins WHERE is_active = 1 AND role = 'superadmin' ORDER BY id LIMIT 1"); $AG = Database::fetch("SELECT * FROM admins WHERE is_active = 1 AND role = 'agent' ORDER BY id LIMIT 1");
$made = []; $adv = Settings::getBool('advance_desk_on', false); $rule = Settings::getArray(RunDays::KEY, []);
$clean = static function () use (&$made, $PH): void {
    foreach ($made as $u) { Database::delete('offline_requests', 'uuid = :u', ['u' => $u]); }
    foreach (Database::fetchAll("SELECT id FROM bookings WHERE contact_phone LIKE '%$PH%'") as $b) { try { Seats::releaseBooking((int) $b['id']); } catch (Throwable $e) {} Database::delete('agent_ledger', 'booking_id = :b', ['b' => (int) $b['id']]); Database::delete('bookings', 'id = :b', ['b' => (int) $b['id']]); }
    Database::query("DELETE FROM pos_jobs WHERE desk IN ('AMD', 'NPJ')");
};
$sell = static function (array $x) use (&$made, $A, $D): array { $u = (string) ($x['uuid'] ?? u4()); $made[] = $u; return OfflineQueue::sync($x + ['uuid' => $u, 'name' => 'SF1 TEST', 'country' => 'IN', 'gender' => 'Male', 'seats' => 1, 'direction' => 'toNepal', 'date' => $D, 'boarding' => 'Surat', 'pay' => 'cash', 'takenAt' => date('c'), 'must' => 1, 'desk' => 'AMD'], $A); };
try {
    $clean(); Settings::set('advance_desk_on', '1', 'bool'); Settings::flush();
    $R = array_values(array_filter(QuickTicket::routes(), static fn(array $r): bool => $r['direction'] === 'toNepal'))[0]; $S = Seats::schedule((int) $R['id'], $D); $sid = (int) $S['id'];
    $B = $api('pos-seats', (int) $A['id'], "date=$D&dir=toNepal&stops=1"); $b = $B['data'] ?? [];
    $fare = (float) (array_column($b['stops'] ?? [], 'fare', 'name')['Surat'] ?? ($b['stops'][0]['fare'] ?? 0));
    check('the board: 72 berths, two decks, fares', count($b['seats'] ?? []) === 72 && count($b['decks']) === 2 && $fare > 0 && $b['sid'] === $sid, json_encode($B, 256));
    check('the printed names are the bus\'s', $b['seats']['L29']['l'] === Seats::displayLabel('L29', 'sleeper', 'sharing') && $b['seats']['L5']['l'] === 'A1');

    $r1 = $sell(['phone' => $PH . '01', 'scheduleId' => $sid, 'seatNos' => ['L15'], 'expect' => $fare, 'cash' => $fare]);
    check('exactly the tapped berth is sold', $r1['status'] === 'ticketed' && $r1['seats'] === ['L15'], json_encode($r1, 256));
    $r2 = $sell(['phone' => $PH . '02', 'scheduleId' => $sid, 'seatNos' => ['L15'], 'expect' => $fare, 'cash' => $fare]);
    check('the same berth again: refused with its code, nothing stored', $r2['status'] === 'rejected' && ($r2['code'] ?? '') === 'SEAT_TAKEN' && ($r2['data']['taken'] ?? []) === ['L15'] && !Database::exists('SELECT 1 FROM offline_requests WHERE uuid = :u', ['u' => $r2['uuid']]), json_encode($r2, 256));
    $again = OfflineQueue::sync(['uuid' => $r1['uuid'], 'must' => 1, 'scheduleId' => $sid, 'seatNos' => ['L15'], 'expect' => $fare], $A);
    check('a lost answer asked again gives the first ticket', $again['pnr'] === $r1['pnr'] && $again['repeat'] === true, json_encode($again));
    $r3 = $sell(['phone' => $PH . '03', 'scheduleId' => $sid, 'seatNos' => ['L21'], 'expect' => $fare - 300, 'cash' => $fare - 300]);
    check('another fare than on the screen: nothing sold, the right one told', ($r3['code'] ?? '') === 'FARE' && (float) ($r3['data']['total'] ?? 0) === $fare, json_encode($r3, 256));
    $w = array_keys(array_filter($b['seats'], static fn(array $s): bool => !empty($s['w']) && $s['s'] === 'open'));
    $r4 = $sell(['phone' => $PH . '04', 'scheduleId' => $sid, 'seatNos' => [$w[0]], 'expect' => $fare, 'cash' => $fare]);
    check('a man alone is refused a women\'s berth', ($r4['code'] ?? '') === 'SEAT_RULE', json_encode($r4, 256));
    $r5 = $sell(['phone' => $PH . '05', 'scheduleId' => $sid, 'seatNos' => ['L1', 'L2'], 'people' => [['name' => '', 'gender' => 'Male'], ['name' => '', 'gender' => 'Female']], 'expect' => $fare * 2, 'cash' => $fare * 2]);
    check('a couple may take the whole women\'s cabin', $r5['status'] === 'ticketed' && count($r5['seats']) === 2, json_encode($r5, 256));
    $r6 = $sell(['phone' => $PH . '06', 'scheduleId' => $sid, 'seatNos' => ['L16'], 'gender' => 'Female', 'people' => [['name' => '', 'gender' => 'Female']], 'expect' => $fare, 'cash' => $fare]);
    check('a woman beside a strange man: refused, with the printed berth name', $r6['status'] === 'rejected' && preg_match('/\b[LU]\d+\b/', (string) $r6['reason']) !== 1, json_encode($r6, 256));
    $r7 = $sell(['phone' => $PH . '07', 'must' => 0, 'scheduleId' => $sid, 'seatNos' => ['L15'], 'cash' => $fare]);
    check('a bill written with no internet gets another berth when its wish is gone', $r7['status'] === 'ticketed' && $r7['seats'] !== ['L15'], json_encode($r7, 256));
    $r8 = $sell(['phone' => $PH . '08', 'scheduleId' => $sid, 'seatNos' => ['U20'], 'expect' => $fare, 'cash' => 500, 'part' => 1]);
    $bk8 = BookingService::findByPnr((string) $r8['pnr']);
    check('an advance on a tapped berth', $r8['status'] === 'ticketed' && (float) ($bk8['advance_amount'] ?? 0) === 500.0, json_encode($r8, 256));
    $x2 = Database::insert('schedules', ['route_id' => (int) $R['id'], 'travel_date' => $D, 'slot' => 2, 'status' => 'scheduled', 'total_seats' => 72, 'bus_id' => $S['bus_id']]);
    $r9 = $sell(['phone' => $PH . '09', 'scheduleId' => (int) $x2, 'seatNos' => ['L10'], 'expect' => $fare, 'cash' => $fare]);
    check('a berth on the extra bus is sold on the extra bus', $r9['status'] === 'ticketed' && (int) Database::scalar('SELECT schedule_id FROM booking_seats bs JOIN bookings b ON b.id = bs.booking_id WHERE b.pnr = :p', ['p' => $r9['pnr']]) === (int) $x2, json_encode($r9, 256));
    check('the counter is on the ticket', (BookingService::findByPnr((string) $r1['pnr'])['counter_code'] ?? '') === 'AMD');

    $b = $api('pos-seats', (int) $A['id'], "date=$D&dir=toNepal&sid=$sid")['data'] ?? []; $px = array_column($b['pax'] ?? [], null, 'pnr'); $p1 = $px[$r1['pnr']] ?? [];
    check('a sold berth opens its passenger: name, phone, who, where, money', ($b['seats']['L15']['p'] ?? 0) === ($p1['id'] ?? -1) && $p1['phone'] !== '' && $p1['by'] === 'admin' && $p1['dc'] === 'AMD' && str_contains($p1['desk'], 'Ahmedabad') && $p1['cash'] == $fare && $p1['due'] == 0, json_encode($p1, 256));
    check('an advance shows its balance', ($px[$r8['pnr']]['due'] ?? 0) == $fare - 500, json_encode($px[$r8['pnr']] ?? null, 256));
    check('the sums are the chalani\'s', abs(array_sum(array_column($b['pax'], 'amt')) - $b['sum']['amt']) < 0.01 && $b['trip']['state'] === 'wait' && $b['stops'] === null);
    $g = $api('pos-seats', (int) $AG['id'], "date=$D&dir=toNepal&sid=$sid")['data'] ?? [];
    check('an agent sees the berth taken, not whose it is', ($g['seats']['L15']['s'] ?? '') === 'booked' && !isset($g['seats']['L15']['p']) && ($g['pax'] ?? [1]) === [] && $g['desks'] === [], json_encode([$g['seats']['L15'] ?? null, count($g['pax'] ?? [])]));
    check('nobody signed in: refused', !($api('pos-seats', 0, "date=$D")['ok'] ?? true));

    $st = u4(); $k = 'abcdef0123456789';
    check('no printer on at the counter', PosJobs::alive('AMD') === false);
    $j = u4(); $s = PosJobs::send($j, 'AMD', (string) $r1['pnr'], (int) $A['id']);
    $q1 = PosJobs::poll('AMD', $st, $A, $k); $q2 = PosJobs::poll('AMD', u4(), $A, '');
    check('a ticket from another town goes to one printer, once', $s['alive'] === false && count($q1['print']) === 1 && $q1['print'][0]['pnr'] === $r1['pnr'] && $q2['print'] === [] && PosJobs::poll('AMD', $st, $A, $k)['print'] === []);
    PosJobs::finish($j, 'AMD', true, '', 'print'); check('and the sender is told', (PosJobs::state($j, (int) $A['id'])['state'] ?? '') === 'done' && PosJobs::state($j, (int) $AG['id']) === null && PosJobs::alive('AMD'));
    $j2 = u4(); PosJobs::send($j2, 'AMD', (string) $r1['pnr'], (int) $A['id']); PosJobs::poll('AMD', $st, $A, $k); Database::query("UPDATE pos_jobs SET seen_at = :s WHERE uuid = :u", ['s' => date('Y-m-d H:i:s', time() - 200), 'u' => $j2]); PosJobs::poll('AMD', $st, $A, $k);
    check('a printer that went silent: failed, not printed again by itself', PosJobs::state($j2, (int) $A['id'])['state'] === 'failed');
    check('an agent cannot serve a counter that is not theirs', !PosJobs::mayServe($AG, 'NPJ') && PosJobs::mayServe($A, 'NPJ'));

    check('the passenger page: closed without the code\'s key, open with it', !($api('pos-ask', 0, 'c=AMD')['ok'] ?? true) && !($api('pos-ask', 0, 'c=AMD&k=wrongwrong12')['ok'] ?? true) && ($api('pos-ask', 0, "c=AMD&k=$k")['data']['name'] ?? '') !== '' && !($api('pos-ask', 0, "c=NPJ&k=$k")['ok'] ?? true));
    $F = $api('pos-ask', 0, "c=AMD&k=$k&date=$D&dir=toNepal"); $free = $F['data']['buses'][0]['free'] ?? [];
    check('it shows free berths only, no names', $free !== [] && !in_array('L15', array_column($free, 'id'), true) && !str_contains(json_encode($F), 'SF1'), substr(json_encode($F), 0, 200));
    $aid = u4(); $n0 = (int) Database::scalar('SELECT COUNT(*) FROM bookings'); $a1 = PosJobs::ask($aid, 'AMD', PosJobs::wish(['name' => 'राम <b>x</b>', 'phone' => '98000 00011', 'date' => $D, 'dir' => 'toNepal', 'stop' => 'Surat', 'seatNos' => ['L22']]), '1.1.1.1');
    PosJobs::ask($aid, 'AMD', PosJobs::wish(['name' => 'राम', 'phone' => '9800000011', 'date' => $D]), '1.1.1.1');
    check('a request is no booking, and is one however often it is sent', $n0 === (int) Database::scalar('SELECT COUNT(*) FROM bookings') && (int) Database::scalar("SELECT COUNT(*) FROM pos_jobs WHERE kind = 'ask' AND desk = 'AMD'") === 1);
    $t = ''; try { PosJobs::ask(u4(), 'AMD', PosJobs::wish(['name' => 'राम', 'phone' => '9800000011', 'date' => $D]), '1'); } catch (RuntimeException $e) { $t = $e->getMessage(); } check('the same phone twice: told to go to the counter', str_contains($t, 'काउन्टर'));
    $q = PosJobs::poll('AMD', $st, $A, $k)['ask']; $qq = PosJobs::poll('AMD', u4(), $A, $k)['ask'];
    check('one device gets it, cleaned', count($q) === 1 && $qq === [] && !str_contains($q[0]['name'], '<') && $q[0]['seatNos'] === ['L22'], json_encode($q, 256));
    foreach ([['name' => 'x', 'phone' => '9800000012', 'date' => $D], ['name' => 'राम', 'phone' => '123', 'date' => $D], ['name' => 'राम', 'phone' => '9800000012', 'date' => '2020-01-01']] as $bad) { $t = ''; try { PosJobs::wish($bad); } catch (RuntimeException $e) { $t = $e->getMessage(); } check('refused: ' . json_encode($bad, 256), $t !== ''); }

    /* the calendar */
    $C = addDaysISO(todayISO(), 70); $C2 = addDaysISO(todayISO(), 71); $rs = DayPlan::routes(); $i = array_values(array_filter($rs, static fn(array $r): bool => $r['dir'] === 'toNepal'))[0]; $o = array_values(array_filter($rs, static fn(array $r): bool => $r['dir'] === 'toIndia'))[0];
    foreach ([$C, $C2] as $d) { Database::delete('schedules', 'travel_date = :d', ['d' => $d]); }
    $bus = array_values(array_filter(DayPlan::buses(), static fn(array $b): bool => $b['coach'] === $i['coach'])); $c = [['d' => $C, 'r' => $i['id'], 'on' => true, 'time' => '19:00', 'bus' => $bus[0]['id']], ['d' => $C, 'r' => $o['id'], 'on' => true, 'time' => '', 'bus' => $bus[1]['id'] ?? 0], ['d' => $C2, 'r' => $i['id'], 'on' => false, 'time' => '', 'bus' => -1]];
    $n0 = (int) Database::scalar('SELECT COUNT(*) FROM schedules'); $k1 = DayPlan::check($c); DayPlan::grid(todayISO(), 92);
    check('looking and checking create nothing', $n0 === (int) Database::scalar('SELECT COUNT(*) FROM schedules') && $k1['bad'] === 0 && count($k1['rows']) >= 2, json_encode($k1, 256));
    $sv = DayPlan::save($c, $k1['token'], (int) $A['id']); $g = DayPlan::grid($C, 2);
    check('saved: one direction at its own time, the next day off one way only', $g[$C][$i['id']]['time'] === '19:00' && $g[$C][$i['id']]['on'] && $g[$C][$i['id']]['bus'] === $bus[0]['id'] && !$g[$C2][$i['id']]['on'] && $g[$C2][$o['id']]['on'], json_encode($g));
    check('the seller and the website follow it', ($api('pos-seats', (int) $A['id'], "date=$C2&dir=toNepal")['data']['buses'] ?? [1]) === [] && !empty(Seats::schedule($i['id'], $C2)['is_blocked']));
    if (count($bus) > 1) { $k2 = DayPlan::check([['d' => $C, 'r' => $o['id'], 'on' => true, 'time' => '', 'bus' => $bus[0]['id']]]); check('one bus cannot run both ways on one day', $k2['bad'] === 1, json_encode($k2, 256)); }
    $sidC = (int) Seats::schedule($i['id'], $C)['id']; $f2 = QuickTicket::seatFare($R, Seats::scheduleById($sidC), 'Surat');
    $t1 = DayPlan::check([['d' => $C, 'r' => $i['id'], 'on' => false, 'time' => '19:00', 'bus' => -1]]);
    $rc = $sell(['phone' => $PH . '10', 'date' => $C, 'scheduleId' => $sidC, 'seatNos' => ['L9'], 'expect' => $f2, 'cash' => $f2]);
    $t = ''; try { DayPlan::save([['d' => $C, 'r' => $i['id'], 'on' => false, 'time' => '19:00', 'bus' => -1]], $t1['token'], (int) $A['id']); } catch (RuntimeException $e) { $t = $e->getMessage(); }
    check('a ticket sold in between stops the save', $rc['status'] === 'ticketed' && $t !== '', json_encode($rc, 256));
    $slip = Slip80::html(BookingService::findByPnr((string) $rc['pnr']), $A);
    check('the ticket prints the day\'s own hour', str_contains($slip, '<b>19:00</b>') && !str_contains($slip, '<b>13:00</b>'), substr(strip_tags($slip), 0, 0) . (preg_match_all('/\d\d:\d\d/', $slip, $m) ? implode(' ', $m[0]) : ''));
    $k3 = DayPlan::check([['d' => $C, 'r' => $i['id'], 'on' => true, 'time' => '20:00', 'bus' => -1]]); check('with passengers its time is not changed here', $k3['bad'] === 1);
    $k4 = DayPlan::check([['d' => $C, 'r' => $i['id'], 'on' => false, 'time' => '19:00', 'bus' => -1]]); $s4 = DayPlan::save([['d' => $C, 'r' => $i['id'], 'on' => false, 'time' => '19:00', 'bus' => -1]], $k4['token'], (int) $A['id']);
    check('switched off with passengers: warned, listed, no ticket cancelled', $k4['rows'][0]['warn'] !== '' && $s4['off'][0]['sold'] === 1 && BookingService::findByPnr((string) $rc['pnr'])['status'] === 'confirmed');

    /* review findings (27 Dec 2026) */
    Database::update('schedules', ['dep_time_override' => '20:00:00'], 'id = :i', ['i' => (int) $x2]); Seats::releaseBooking((int) BookingService::findByPnr((string) $r9['pnr'])['id']);
    $rx = $sell(['phone' => $PH . '11', 'scheduleId' => (int) $x2, 'seatNos' => ['L12'], 'expect' => $fare, 'cash' => $fare]); $sx = $rx['pnr'] ? Slip80::html(BookingService::findByPnr((string) $rx['pnr']), $A) : '';
    check('an extra bus prints its own hour, not the daily bus\'s', str_contains($sx, '<b>20:00</b>') && !str_contains($sx, '13:00'), json_encode($rx, 256) . (preg_match_all('/\d\d:\d\d/', $sx, $m) ? implode(' ', $m[0]) : ''));
    $bx = $api('pos-seats', (int) $A['id'], "date=$D&dir=toNepal&sid=$x2&stops=1")['data'] ?? []; check('and so does the board', (array_column($bx['stops'] ?? [], 'time', 'name')['Surat'] ?? '') === '20:00', json_encode($bx['stops'] ?? null, 256));
    check('an agent never serves a counter, even with one on the profile', !PosJobs::mayServe(['id' => (int) $A['id'], 'role' => 'agent'], 'AMD'));
    $w1 = PosJobs::wish(['name' => 'राम', 'phone' => '9800000013', 'date' => $D, 'sid' => $sid, 'stop' => 'Surat', 'fare' => 1, 'seatNos' => ['L22']]); check('the slip\'s fare is the server\'s, the berth is named', (float) $w1['fare'] === $fare && $w1['labels'] === [Seats::displayLabel('L22', 'sleeper', 'sharing')], json_encode($w1, 256));
    $n = 0; for ($k9 = 0; $k9 < 12; $k9++) { try { PosJobs::ask(u4(), 'AMD', PosJobs::wish(['name' => 'दूर', 'phone' => '97000000' . (10 + $k9), 'date' => $D]), '9.9.9.9'); $n++; } catch (RuntimeException $e) {} } check('a stranger far away can leave eight requests, not a flood', $n === 8, (string) $n);
    $yd = addDaysISO(todayISO(), -1); $was = Database::fetch('SELECT * FROM schedules WHERE route_id = :r AND travel_date = :d AND slot = 1', ['r' => (int) $R['id'], 'd' => $yd]); $ys = $was !== null ? (int) $was['id'] : (int) Database::insert('schedules', ['route_id' => (int) $R['id'], 'travel_date' => $yd, 'slot' => 1, 'status' => 'departed', 'total_seats' => 72]);
    Database::update('schedules', ['status' => 'departed'], 'id = :i', ['i' => $ys]); $ro = Database::fetch('SELECT arr_time, day_offset FROM routes WHERE id = :i', ['i' => (int) $R['id']]); Database::update('routes', ['arr_time' => date('H:i:s', time() + 7200), 'day_offset' => 1], 'id = :i', ['i' => (int) $R['id']]);
    $ty = $api('pos-seats', (int) $A['id'], "date=$yd&dir=toNepal&sid=$ys")['data']['trip'] ?? []; if ((int) date('H') < 22) { check('yesterday\'s bus is still on the road until its own arrival', ($ty['state'] ?? '') === 'road', json_encode($ty)); }
    Database::update('routes', $ro, 'id = :i', ['i' => (int) $R['id']]); $was === null ? Database::delete('schedules', 'id = :i', ['i' => $ys]) : Database::update('schedules', ['status' => $was['status']], 'id = :i', ['i' => $ys]);
    $C3 = addDaysISO(todayISO(), 80); Database::delete('schedules', 'travel_date = :d', ['d' => $C3]); $rb = $i['bus']; Database::update('routes', ['bus_id' => $bus[0]['id']], 'id = :i', ['i' => $i['id']]);
    $k5 = DayPlan::check([['d' => $C3, 'r' => $i['id'], 'on' => true, 'time' => '15:00', 'bus' => -1]]); DayPlan::save([['d' => $C3, 'r' => $i['id'], 'on' => true, 'time' => '15:00', 'bus' => -1]], $k5['token'], (int) $A['id']);
    check('a new time on a far date keeps the route\'s bus', (int) Database::scalar('SELECT bus_id FROM schedules WHERE route_id = :r AND travel_date = :d', ['r' => $i['id'], 'd' => $C3], 0) === $bus[0]['id'], json_encode($k5, 256)); Database::update('routes', ['bus_id' => $rb ?: null], 'id = :i', ['i' => $i['id']]); Database::delete('schedules', 'travel_date = :d', ['d' => $C3]);

    $p1b = BookingService::findByPnr((string) $r1['pnr']); $sl = Slip80::html($p1b, $A); preg_match('/<b>(SHG\d+-[A-Z2-9]{6})<\/b>/', $sl, $sm);
    check('a paid ticket carries its keyed code, and the scanner knows it', isset($sm[1]) && Ticket::verifyScanCode($sm[1]) === $r1['pnr'] && Ticket::verifyScanCode(substr($sm[1], 0, -1) . ($sm[1][-1] === 'A' ? 'B' : 'A')) === null, json_encode($sm));
    check('an advance carries no seal', !str_contains(Slip80::html($bk8, $A), 'class="seal"'));
    Logger::audit('ticket.print', 'booking', (string) $r1['pnr'], ['copies' => 0], ['copies' => 1], 'Ticket 80mm'); $c1 = Slip80::html($p1b, $A); Logger::audit('ticket.print', 'booking', (string) $r1['pnr'], ['copies' => 1], ['copies' => 2], 'Ticket 80mm'); $c2 = Slip80::html($p1b, $A);
    check('the second paper says COPY 2, the first does not', !str_contains($c1, 'COPY') && str_contains($c2, 'COPY 2'));
    $lk = TicketLink::forBooking((int) $p1b['id']); check('bc1: one QR on the paper, not the online page\'s', $lk !== '' && !str_contains($sl, QrCode::dataUri($lk, 4, 2)) && substr_count($sl, 'class="qr"') <= 1, $lk);
    $tn = static fn(array $x, int $now): string => TripNow::of($x + ['id' => $sid, 'travel_date' => '2026-06-10', 'dep_time' => '13:00:00', 'arr_time' => '19:00:00', 'day_offset' => 1, 'dep_time_override' => null, 'delay_minutes' => 0, 'status' => 'scheduled'], $now)['state'];
    check('before, on the road the same evening, arrived the next', $tn([], (int) strtotime('2026-06-10 12:00')) === 'wait' && $tn(['status' => 'departed'], (int) strtotime('2026-06-10 22:00')) === 'road' && $tn(['status' => 'departed'], (int) strtotime('2026-06-11 20:00')) === 'arrived');

    /* sf2: a counter fills in its own details from the app */
    $post = static function (int $as, array $b): array { $f = tempnam(sys_get_temp_dir(), 'pd'); file_put_contents($f, json_encode($b)); $o = (string) shell_exec(escapeshellarg(PHP_BINARY) . ' ' . escapeshellarg(__FILE__) . " --desk $as " . escapeshellarg($f)); @unlink($f); return (array) json_decode(substr($o, (int) strpos($o, '{')), true); };
    $ckId = (int) Database::insert('admins', ['username' => 'sf2clerk', 'full_name' => 'Sf2 Clerk', 'role' => 'counter', 'password_hash' => 'x', 'is_active' => 1, 'must_change_pw' => 0]); Database::insert('admin_profiles', ['admin_id' => $ckId, 'counter_code' => 'SRT']);
    $dk = Database::fetch("SELECT * FROM counter_locations WHERE code = 'AMD'"); $ck = Database::fetch("SELECT a.id, p.counter_code c FROM admins a JOIN admin_profiles p ON p.admin_id = a.id WHERE a.is_active = 1 AND a.role = 'counter' AND a.must_change_pw = 0 AND p.counter_code NOT IN ('', 'AMD') ORDER BY a.id DESC LIMIT 1"); check('the test has a counter clerk', $ck !== null);
    $w2 = $post((int) $A['id'], ['code' => 'AMD', 'name' => 'Ahmedabad — Sharma Travels', 'address' => 'Kalupur Road', 'phone' => '+91 90000 00000', 'map' => '23.0265,72.6012']); CounterDesk::flush(); $sf = CounterDesk::slipFacts('AMD');
    check('the office fills in a counter; its tickets print it', ($w2['ok'] ?? false) && $sf['address'] === 'Sharma Travels · Kalupur Road' && str_contains($sf['map'], '23.0265') && str_contains(Slip80::html($p1b, $A), 'Sharma Travels · Kalupur Road'), json_encode([$w2, $sf], 256));
    check('money and company stay as they were', array_diff_key((array) Database::fetch("SELECT * FROM counter_locations WHERE code = 'AMD'"), array_flip(['name', 'address', 'phone', 'map_url', 'updated_at'])) == array_diff_key($dk, array_flip(['name', 'address', 'phone', 'map_url', 'updated_at'])));
    check('a bad map link is refused', !($post((int) $A['id'], ['code' => 'AMD', 'name' => 'Ahmedabad', 'map' => 'hello'])['ok'] ?? true));
    if ($ck !== null) { $k0 = Database::fetch('SELECT * FROM counter_locations WHERE code = :c', ['c' => $ck['c']]); $w3 = $post((int) $ck['id'], ['code' => 'AMD', 'name' => 'Mine now']); $w4 = $post((int) $ck['id'], ['code' => $ck['c'], 'name' => 'My Shop', 'address' => 'X', 'phone' => '', 'map' => '']); check('a clerk: own counter only, and the town stays in front', !($w3['ok'] ?? true) && ($w4['ok'] ?? false) && str_ends_with((string) $w4['data']['name'], ' — My Shop'), json_encode([$w3, $w4], 256)); unset($k0['id']); Database::update('counter_locations', $k0, 'code = :c', ['c' => $ck['c']]); }
    check('an agent may not', !($post((int) $AG['id'], ['code' => 'AMD', 'name' => 'Agent Shop'])['ok'] ?? true));
    unset($dk['id']); Database::update('counter_locations', $dk, "code = 'AMD'"); CounterDesk::flush(); Database::delete('admin_profiles', 'admin_id = :i', ['i' => $ckId]); Database::delete('admins', 'id = :i', ['i' => $ckId]);

    /* messages after the paper */
    $id1 = (int) BookingService::findByPnr((string) $r1['pnr'])['id'];
    check('messages are taken in hand once', OfflineQueue::claimNotice($id1) === true && OfflineQueue::claimNotice($id1) === false);
    $got = []; EventBus::on('test.sf1', static function (array $d) use (&$got): void { $got[] = $d['n']; }); EventBus::hold(); EventBus::emit('test.sf1', ['n' => 1]); EventBus::emit('test.sf1', ['n' => 2]); $h = $got; EventBus::release(); EventBus::emit('test.sf1', ['n' => 3]);
    check('held events wait, then go in order', $h === [] && $got === [1, 2, 3]);
} catch (Throwable $e) { check('no error', false, $e->getMessage() . ' @ ' . basename($e->getFile()) . ':' . $e->getLine()); }
finally {
    $clean(); if (isset($C)) { foreach ([$C, $C2] as $d) { Database::delete('schedules', 'travel_date = :d', ['d' => $d]); } } if (isset($x2)) { Database::delete('schedules', 'id = :i', ['i' => (int) $x2]); }
    Settings::set('advance_desk_on', $adv ? '1' : '0', 'bool');
}
echo "\n$pass passed, $fail failed\n";
exit($fail === 0 ? 0 : 1);
