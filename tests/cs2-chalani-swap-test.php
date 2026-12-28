<?php
/** cs2-chalani-swap-test.php (28 Dec 2026) - two sold berths change places; the map's data. Test databases only. */
declare(strict_types=1);
if (PHP_SAPI !== 'cli') { http_response_code(403); exit('CLI only.'); }
require_once dirname(__DIR__) . '/includes/bootstrap.php';
if (!str_contains(DB_NAME, 'test') && DB_NAME !== 'shari_pos') { exit("Refusing to run: not a test database.\n"); }
foreach (['fare', 'seats', 'boarding', 'ticket', 'booking', 'quickticket', 'offlinequeue', 'counterdesk', 'agentwallet', 'posact', 'feedermap', 'chalanipng', 'chalanistrip'] as $f) { require_once INCLUDE_PATH . '/' . $f . '.php'; }
$pass = $fail = 0;
function check(string $l, bool $ok, mixed $x = ''): void { global $pass, $fail; $ok ? $pass++ : $fail++; echo '  ' . ($ok ? 'PASS' : 'FAIL') . "  $l" . ($ok ? '' : ' - ' . substr(is_string($x) ? $x : (string) json_encode($x, 256), 0, 400)) . "\n"; }
function u4(): string { $d = random_bytes(16); $d[6] = chr((ord($d[6]) & 15) | 64); $d[8] = chr((ord($d[8]) & 63) | 128); return vsprintf('%s%s-%s-%s-%s-%s%s%s', str_split(bin2hex($d), 4)); }
$A = Database::fetch("SELECT * FROM admins WHERE role = 'superadmin' AND is_active = 1 ORDER BY id LIMIT 1"); $as = static function (array $a): void { $_SESSION[ADMIN_SESSION_KEY] = ['id' => (int) $a['id'], 'username' => $a['username'], 'full_name' => $a['full_name'], 'role' => $a['role'], 'permissions' => [], 'last_seen' => time(), 'qk_ok' => true]; }; $as($A);
$D = addDaysISO(todayISO(), 41); $PH = '91000733'; $made = [];
$sell = static function (string $no, array $seats, array $g) use ($A, $D, $PH, &$made): array { static $R, $S; $R ??= array_values(array_filter(QuickTicket::routes(), static fn(array $r): bool => $r['direction'] === 'toNepal'))[0]; $S ??= Seats::schedule((int) $R['id'], $D); $made[] = $u = u4(); $f = QuickTicket::seatFare($R, $S, (string) Boarding::stopsFor((int) $R['id'])[0]['name']) * count($seats);
    $r = OfflineQueue::sync(['uuid' => $u, 'name' => 'Swap ' . $no, 'phone' => $PH . $no, 'country' => 'IN', 'gender' => $g[0], 'seats' => count($seats), 'direction' => 'toNepal', 'dir' => 'toNepal', 'date' => $D, 'boarding' => (string) Boarding::stopsFor((int) $R['id'])[0]['name'], 'stop' => (string) Boarding::stopsFor((int) $R['id'])[0]['name'], 'scheduleId' => (int) $S['id'], 'seatNos' => $seats, 'people' => array_map(static fn(string $x): array => ['name' => '', 'gender' => $x], $g), 'expect' => $f, 'cash' => $f, 'pay' => 'cash', 'counter' => 'AMD'], $A); $r['sid'] = (int) $S['id'];
    $r['pax'] = isset($r['pnr']) ? array_column(Database::fetchAll('SELECT p.id, p.seat_no FROM booking_passengers p JOIN bookings b ON b.id = p.booking_id WHERE b.pnr = :p', ['p' => $r['pnr']]), 'id', 'seat_no') : []; return $r; };
$at = static fn(int $sid): array => array_column(Database::fetchAll('SELECT bs.seat_no, b.pnr FROM booking_seats bs JOIN bookings b ON b.id = bs.booking_id WHERE bs.schedule_id = :s AND bs.released_at IS NULL', ['s' => $sid]), 'pnr', 'seat_no');
$swap = static function (array $x, string $sx, array $y, string $sy) use ($A): array { try { return PosAct::swap(PosAct::booking($x['pnr']), PosAct::booking($y['pnr']), $x['sid'], ['paxA' => $x['pax'][$sx] ?? 0, 'seatA' => $sx, 'paxB' => $y['pax'][$sy] ?? 0, 'seatB' => $sy], $A); } catch (PosActRefused $e) { return ['no' => $e->getMessage()]; } };
$clean = static function () use ($PH, &$made): void { foreach ($made as $u) { Database::delete('offline_requests', 'uuid = :u', ['u' => $u]); } foreach (Database::fetchAll("SELECT id FROM bookings WHERE contact_phone LIKE '%$PH%'") as $b) { try { Seats::releaseBooking((int) $b['id']); } catch (Throwable $e) {} Database::delete('bookings', 'id = :b', ['b' => (int) $b['id']]); } };
try {
    $clean(); Settings::set('offline_queue_on', '1', 'bool'); Settings::flush();
    $m1 = $sell('01', ['L17'], ['Male']); $m2 = $sell('02', ['L21'], ['Male']); $w = $sell('03', ['L25'], ['Female']); $c = $sell('04', ['L29', 'L30'], ['Male', 'Female']); $sid = $m1['sid'];
    check('four tickets to test with', $m1['status'] === 'ticketed' && $m2['status'] === 'ticketed' && $w['status'] === 'ticketed' && $c['status'] === 'ticketed', [$m1, $m2, $w, $c]);
    $sum = static fn(): array => Database::fetch('SELECT COUNT(*) n, SUM(total_amount) t FROM bookings') ?: []; $s0 = $sum();
    $r = $swap($m1, 'L17', $m2, 'L21'); $n = $at($sid); check('two men change places, both tickets come back', empty($r['no']) && ($n['L17'] ?? '') === $m2['pnr'] && ($n['L21'] ?? '') === $m1['pnr'] && count($r['tickets']) === 2 && str_contains((string) $r['tickets'][0]['slip'], 'class="pnr"'), $r['no'] ?? $n);
    check('the passengers\' own rows follow', (string) Database::scalar('SELECT seat_no FROM booking_passengers WHERE id = :i', ['i' => $m1['pax']['L17']]) === 'L21');
    $r = $swap($m1, 'L17', $m2, 'L21'); check('the same press again: already done, nothing moves back', ($r['already'] ?? false) === true && $at($sid)['L17'] === $m2['pnr'], $r);
    $r = $swap($m2, 'L21', $c, 'L29'); check('no wrong passenger is taken: the seat changed meanwhile', isset($r['no']), $r);
    $m2['pax'] = ['L17' => $m2['pax']['L21']]; $before = $at($sid); $r = $swap($m2, 'L17', $c, 'L29'); check('a stranger does not end up beside a wife: the cabin rule says so', str_contains((string) ($r['no'] ?? ''), 'क्याबिनमा') && $at($sid) == $before, $r);
    $r = $swap($c, 'L29', $c, 'L30'); check('husband and wife change beds on one ticket', empty($r['no']) && count($r['tickets']) === 1 && (string) Database::scalar('SELECT seat_no FROM booking_passengers WHERE id = :i', ['i' => $c['pax']['L29']]) === 'L30', $r);
    $c['pax'] = ['L30' => $c['pax']['L29'], 'L29' => $c['pax']['L30']]; $r = $swap($w, 'L25', $c, 'L30'); check('a woman may sit beside the wife', empty($r['no']) && $at($sid)['L30'] === $w['pnr'], $r);
    check('no money and no ticket was added', $sum() == $s0 && !Database::exists("SELECT 1 FROM booking_seats WHERE seat_no LIKE '~%'")); check('it is written down', Database::exists("SELECT 1 FROM audit_logs WHERE action = 'seat.swap' AND entity_id = :p", ['p' => $m1['pnr']]));
    $fem = Seats::femaleSeats('sleeper')[0] ?? ''; if ($fem !== '') { $f = $sell('05', [$fem], ['Female']); $m2n = $at($sid); $r = $swap($m2, 'L17', $f, $fem); check('a man never gets a women\'s berth', $f['status'] === 'ticketed' && str_contains((string) ($r['no'] ?? ''), 'महिलाको मात्र') && $at($sid) == $m2n, [$f['status'], $r]); }
    $AG = Database::fetch("SELECT * FROM admins WHERE role = 'agent' AND is_active = 1 ORDER BY id LIMIT 1"); if ($AG !== null) { $as($AG); $r = $swap($m1, 'L21', $m2, 'L17'); $as($A); check('an agent cannot touch other people\'s passengers', isset($r['no']), $r); }
    $dm = ChalaniPng::departureMoney($sid, null, 'stop'); $s = ChalaniStrip::fromDm($dm); check('the chalani adds up', abs($s['amount'] - $s['cash'] - $s['online'] - $s['other'] - $s['due']) < 1 && $s['passengers'] >= 5, $s);
    $m = FeederMap::data(); check('the map: five towns, all to Ahmedabad', count($m['branches']) === 5 && count($m['main']) >= 4 && $m['branches'][0]['line'][1] === [72.6230, 23.1710]); $h = FeederMap::heads($D); check('head counts by town', array_sum($h) >= 6, $h);
} catch (Throwable $e) { check('no crash', false, $e->getMessage() . ' ' . basename($e->getFile()) . ':' . $e->getLine()); }
finally { try { $clean(); } catch (Throwable $e) { echo '  tidy: ' . $e->getMessage() . "\n"; } }
echo "$pass passed, $fail failed\n"; exit($fail ? 1 : 0);
