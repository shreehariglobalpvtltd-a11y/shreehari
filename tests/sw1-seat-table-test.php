<?php
/** sw1-seat-table-test.php (2 Jan 2027) - a full bus sold by three counters, an agent and the web; seat table = chalani = tickets; the seat watch. Test databases only; --http=URL on the same database. */
declare(strict_types=1);
if (PHP_SAPI !== 'cli') { http_response_code(403); exit('CLI only.'); }
require_once dirname(__DIR__) . '/includes/bootstrap.php';
foreach (['qr', 'pdf', 'ticket', 'fare', 'seats', 'booking', 'boarding', 'quickticket', 'agentwallet', 'seattable', 'seatwatch'] as $f) { require_once INCLUDE_PATH . '/' . $f . '.php'; }
if (stripos(DB_NAME, 'test') === false) { exit("Refusing: not a test database.\n"); }
$H = ''; foreach ($argv as $a) { if (str_starts_with($a, '--http=')) { $H = substr($a, 7); } }
if ($H === '') { exit("needs --http=\n"); }
$pass = 0; $fail = 0; $PH = '91000717';
function check(string $n, bool $ok, mixed $x = ''): void { global $pass, $fail; $ok ? $pass++ : $fail++; echo ($ok ? '  ok    ' : '  FAIL  ') . $n . ($ok ? '' : ' - ' . mb_substr(is_string($x) ? $x : (string) json_encode($x, 256), 0, 400)) . "\n"; }
$tidy = static function () use ($PH): void {
    foreach (Database::fetchAll("SELECT id FROM bookings WHERE contact_phone LIKE '%$PH%'") as $b) {
        $i = ['b' => (int) $b['id']]; try { Seats::releaseBooking($i['b']); } catch (Throwable) {}
        foreach (['tickets', 'payments', 'booking_passengers', 'booking_seats', 'booking_legs'] as $t) { Database::delete($t, 'booking_id = :b', $i); } Database::delete('bookings', 'id = :b', $i);
    }
    Database::query('DELETE FROM rate_limits'); Database::query('DELETE FROM seat_watch'); Database::query("DELETE FROM seat_locks");
};
$keys = ['seat_watch_level', 'advance_pay_on', 'allow_cod', 'cod_otp_on', 'counter_desk_isolation']; $in = "'" . implode("','", $keys) . "'"; $was = Database::fetchAll("SELECT * FROM settings WHERE skey IN ($in)");
$set = static function (string $k, string $v, string $t = 'bool'): void { Settings::set($k, $v, $t); Settings::flush(); };
$ids = []; $as = static function (?array $a): void { $_SESSION = []; if ($a !== null) { $_SESSION[ADMIN_SESSION_KEY] = ['id' => $a['id'], 'username' => $a['username'], 'full_name' => $a['full_name'], 'role' => $a['role'], 'permissions' => [], 'last_seen' => time(), 'checked_at' => time(), 'qk_ok' => true]; } };
function api(string $jar, string $p, ?array $in = null, string $ref = ''): array { global $H; static $tok = []; if ($in !== null && !isset($tok[$jar])) { $tok[$jar] = (string) (api($jar, '/api/csrf.php')['data']['csrf'] ?? ''); } $c = curl_init($H . $p);
    curl_setopt_array($c, [CURLOPT_RETURNTRANSFER => 1, CURLOPT_COOKIEFILE => $jar, CURLOPT_COOKIEJAR => $jar, CURLOPT_TIMEOUT => 60, CURLOPT_USERAGENT => 'Mozilla/5.0 (Linux; Android 14) Chrome/140', CURLOPT_REFERER => $ref] + ($in !== null ? [CURLOPT_POST => 1, CURLOPT_POSTFIELDS => json_encode($in), CURLOPT_HTTPHEADER => ['Content-Type: application/json', 'X-CSRF-Token: ' . $tok[$jar]]] : []));
    $r = (string) curl_exec($c); return ['code' => curl_getinfo($c, CURLINFO_HTTP_CODE)] + ((array) json_decode($r, true)); }
try {
    $tidy(); foreach (['advance_pay_on' => '0', 'allow_cod' => '1', 'cod_otp_on' => '0', 'counter_desk_isolation' => '1'] as $k => $v) { $set($k, $v); } $set('seat_watch_level', 'all', 'string');
    $desks = array_slice(array_keys(array_filter(CounterDesk::all(true), static fn(array $d): bool => $d['currency'] !== 'NPR')), 0, 2); $np = (string) (array_keys(array_filter(CounterDesk::all(true), static fn(array $d): bool => $d['currency'] === 'NPR'))[0] ?? '');
    $S = []; foreach ([['a', 'counter', (string) $desks[0]], ['b', 'counter', (string) $desks[1]], ['n', 'counter', $np], ['g', 'agent', ''], ['m', 'superadmin', '']] as [$u, $r, $d]) {
        Database::run('DELETE FROM admins WHERE username = :u', ['u' => "sw1$u"]); $i = (int) Database::insert('admins', ['username' => "sw1$u", 'full_name' => 'Swone ' . strtoupper($u), 'role' => $r, 'password_hash' => 'x', 'is_active' => 1, 'must_change_pw' => 0]); $ids[] = $i;
        if ($d !== '') { AgentWallet::saveProfile($i, ['counter_code' => $d, 'counter_name' => $d]); } $S[$u] = Database::fetch('SELECT * FROM admins WHERE id = :i', ['i' => $i]); }
    /* fill one bus: parties of 1 to 4, by turns */
    $plan = QuickTicket::plan(['direction' => 'toNepal', 'seats' => 1], $S['m']); $D = (string) $plan['date']; $sid = (int) $plan['scheduleId']; $n = 0; $sold = 0; $why = [];
    foreach (range(0, 79) as $k) { $u = ['a', 'b', 'g', 'n', 'm'][$k % 5]; if ($u === 'n' && $np === '') { $u = 'a'; } $as($S[$u]); $c = [3, 1, 2, 4, 1][$k % 5]; if (count($why) > 5) { $c = 1; }
        try { $r = QuickTicket::sell(['name' => "Pax $k", 'phone' => $PH . sprintf('%02d', $k), 'country' => 'IN', 'gender' => 'Male', 'seats' => $c, 'direction' => 'toNepal', 'date' => $D, 'boarding' => '', 'pay' => $k % 3 === 0 ? 'upi' : 'cash'], $S[$u]); if ((int) Database::scalar('SELECT schedule_id FROM booking_legs WHERE booking_id = :b', ['b' => $r['bookingId']]) === $sid) { $n++; $sold += $c; } } catch (Throwable $x) { $why[] = mb_substr($x->getMessage(), 0, 90); } }
    $as($S['m']); $T = SeatTable::of($sid); echo "  ($n tickets, $sold seats, refused: " . count($why) . ")\n";
    check('the bus filled up and every sale after that was refused', $n > 15 && count($why) > 0, $why);
    check('never more tickets than seats', $T['sum']['sold'] <= $T['sum']['seats'] && $T['clash'] === [] && (int) Database::scalar('SELECT COUNT(*) - COUNT(DISTINCT seat_no) FROM booking_seats WHERE schedule_id = :s', ['s' => $sid]) === 0, $T['sum']);
    check('one row per seat', count($T['rows']) === $T['sum']['seats'] && count(array_unique(array_column($T['rows'], 'seat'))) === $T['sum']['seats'], [count($T['rows']), $T['sum']]);
    $tick = static fn(): float => (float) Database::scalar("SELECT SUM(b.total_amount) FROM bookings b WHERE b.status IN ('confirmed','pending','completed') AND b.id IN (SELECT booking_id FROM booking_legs WHERE schedule_id = :s)", ['s' => $sid]);
    /* a sum that does not divide by three, an advance that does not either */
    $odd = Database::fetch("SELECT b.id FROM bookings b JOIN booking_passengers p ON p.booking_id = b.id WHERE b.contact_phone LIKE '%$PH%' GROUP BY b.id HAVING COUNT(*) = 3 LIMIT 1"); Database::update('bookings', ['total_amount' => 4000], 'id = :i', ['i' => $odd['id']]);
    $nb = Database::fetch("SELECT id, total_amount FROM bookings WHERE contact_phone LIKE '%{$PH}01'"); Database::update('bookings', ['fx_currency' => 'NPR', 'fx_rate' => 1.6, 'fx_total' => (float) $nb['total_amount'] * 1.6], 'id = :i', ['i' => $nb['id']]);
    $T = SeatTable::of($sid); $c = ChalaniPng::departureMoney($sid)['totals'];
    check('the seats add up to the tickets, to the rupee', abs($T['sum']['fare'] - $tick()) < 0.005, [$T['sum']['fare'], $tick()]);
    check('...and to the chalani (fare, cash, online)', abs($T['sum']['fare'] - $c['ticket'] - $c['extras']) < 0.005 && abs($T['sum']['cash'] - $c['cash']) < 0.005 && abs($T['sum']['online'] - $c['online']) < 0.005, [$T['sum'], $c]);
    check('cash + online + with the agent + balance = fare', abs($T['sum']['cash'] + $T['sum']['online'] + $T['sum']['agent'] + $T['sum']['balance'] - $T['sum']['fare']) < 0.005, $T['sum']);
    check('INR and NPR apart: the parts make the whole', abs($T['npr']['fare'] - (float) $nb['total_amount'] * 1.6) < 0.005 && abs($T['inr']['fare'] + (float) $nb['total_amount'] - $T['sum']['fare']) < 0.005, [$T['inr'], $T['npr']]);
    $row = static fn(array $T, string $name): array => array_values(array_filter($T['rows'], static fn(array $r): bool => ($r['name'] ?? '') === $name))[0] ?? [];
    check('who cut it and whose account', $row($T, 'Pax 0')['who'] === 'Swone A' && $row($T, 'Pax 2')['who'] === 'Swone G' && $row($T, 'Pax 2')['account'] === 'Swone G', [$row($T, 'Pax 0'), $row($T, 'Pax 2')]);
    Database::update('bookings', ['booked_by_admin_id' => null, 'sold_by_admin_id' => null], 'contact_phone LIKE :p', ['p' => "%{$PH}04"]); $x = $row(SeatTable::of($sid), 'Pax 4');
    check('an old office ticket with nobody on it: "not recorded", no name made up', ($x['who'] ?? '') === 'लेखिएको छैन', $x);
    $P = SeatTable::of($sid, 'stop'); check('the chalani: the same people and the same rupees, in route order', abs($P['sum']['fare'] - $T['sum']['fare']) < 0.005 && count($P['rows']) === count(array_filter($T['rows'], static fn(array $r): bool => isset($r['pnr']))));
    check('each counter on it with its own facts; what is missing is said', count($P['desks']) >= 2 && count(array_filter($P['desks'], static fn(array $d): bool => $d['map'] === '')) <= count($P['lack']), [$P['desks'], $P['lack']]);
    $as($S['a']); $A = SeatTable::of($sid); $seen = array_filter($A['rows'], static fn(array $r): bool => isset($r['pnr'])); check('a counter: its own sales only, no name of another', $seen !== [] && array_unique(array_column($seen, 'who')) === ['Swone A'] && !str_contains((string) json_encode($A['rows']), '"Pax 1"') && $A['sum']['fare'] < $T['sum']['fare'] && $A['sum']['sold'] === $T['sum']['sold'], array_column($seen, 'who'));
    $as($S['g']); $G = SeatTable::of($sid); check('an agent: its own sales only', array_values(array_unique(array_column(array_filter($G['rows'], static fn(array $r): bool => isset($r['pnr'])), 'account'))) === ['Swone G']);
    /* a cancel and a private cabin */
    $as($S['m']); $b = Database::fetch("SELECT pnr FROM bookings WHERE contact_phone LIKE '%{$PH}00'"); BookingService::cancel((string) $b['pnr'], 'test', true, 'admin'); $T2 = SeatTable::of($sid); check('a cancelled ticket: its seats are free at once, it is listed below', $T2['sum']['sold'] === $T['sum']['sold'] - 3 && count($T2['gone']) === 3 && $row($T2, 'Pax 0') === []);
    $free = []; foreach (Seats::seatIdsForSchedule($sid) as $x) { if (!in_array($x, Seats::bookedPhysical($sid), true)) { $free[] = $x; } }
    $cab = null; foreach ($free as $f) { $pv = Seats::physicalToMode($f, 'private'); if ($pv !== null && array_diff($bd = Seats::physicalSeats($pv, 'private'), $free) === [] && count($bd) > 1) { $cab = [$pv, $bd]; break; } }
    if ($cab !== null) { $_SESSION['lock_token'] = 'one'; $l1 = Seats::lock($sid, [$cab[1][0]], 'tok-one', true); $l2 = Seats::lock($sid, [$cab[0]], 'tok-two', true, 'private'); check('a cabin and one of its seats are never held by two', $l1['ok'] && !$l2['ok'], [$l1, $l2]); Seats::releaseAll('tok-one'); } else { echo "  (no whole cabin free: not tried)\n"; }

    /* ---- the watch, as a visitor ---- */
    $far = QuickTicket::plan(['direction' => 'toNepal', 'seats' => 1, 'date' => date('Y-m-d', strtotime($D . ' +2 day'))], $S['m']); $sid2 = (int) $far['scheduleId']; $D2 = (string) $far['date']; $rt = (int) Database::scalar('SELECT route_id FROM schedules WHERE id = :s', ['s' => $sid2]); $jar = (string) tempnam(sys_get_temp_dir(), 'sw'); $notes = static fn(): int => (int) Database::scalar("SELECT COUNT(*) FROM notifications WHERE link = '/admin/seat-watch.php'"); $n0 = $notes();
    $u = "/api/seats.php?routeId=$rt&date=$D2&scheduleId=$sid2"; api($jar, $u); check('a first hit without a cookie (a robot) is nobody', (int) Database::scalar('SELECT COUNT(*) FROM seat_watch') === 0); api($jar, $u); api($jar, $u); $w = Database::fetch('SELECT * FROM seat_watch');
    check('opened: one row, one notice', $w !== null && $w['stage'] === 'open' && $notes() === $n0 + 1 && $w['full_name'] === null, $w);
    $f = array_values(array_diff(Seats::seatIdsForSchedule($sid2), Seats::bookedPhysical($sid2), Seats::blockedSeats($sid2), ['L1', 'L2', 'L3', 'L4'])); foreach ([$f[4], $f[9]] as $s) { $r = api($jar, '/api/lock.php', ['action' => 'hold', 'routeId' => $rt, 'date' => $D2, 'scheduleId' => $sid2, 'seats' => [$s]]); }
    $w = Database::fetch('SELECT * FROM seat_watch'); $note = Database::fetch("SELECT * FROM notifications WHERE link = '/admin/seat-watch.php' ORDER BY id DESC LIMIT 1"); check('two taps: still one row and one notice, both seats in it', $w['stage'] === 'hold' && $w['seats'] === $f[4] . ',' . $f[9] && $notes() === $n0 + 1 && str_contains((string) $note['body'], Seats::displayLabel($f[4])) && str_contains((string) $note['body'], 'नाम थाहा छैन'), [$w, $note, $r]);
    check('the seat table shows them held, and the tries', ($X = SeatTable::of($sid2)) && $X['sum']['hold'] === 2 && ($X['tries'][Seats::displayLabel($f[4])] ?? 0) === 1, $X['sum']);
    Database::query('UPDATE seat_watch SET last_at = last_at - INTERVAL 2 HOUR'); check('gone without paying: one "expired", the same notice, unread again', SeatWatch::sweep() === 1 && Database::scalar('SELECT stage FROM seat_watch') === 'expired' && $notes() === $n0 + 1 && str_contains((string) Database::scalar('SELECT title FROM notifications WHERE id = :i', ['i' => $note['id']]), 'समय सकियो'));
    $j2 = (string) tempnam(sys_get_temp_dir(), 'sw'); api($j2, '/api/csrf.php'); $pl = api($j2, '/api/quick-ticket.php', ['action' => 'customer_plan', 'direction' => 'toNepal', 'date' => $D2, 'boarding' => '', 'seats' => 1])['data']; $r = api($j2, '/api/quick-ticket.php', ['action' => 'customer_sell', 'name' => 'Web Pax', 'phone' => $PH . '90', 'country' => 'IN', 'seats' => 1, 'direction' => 'toNepal', 'date' => $pl['date'], 'boarding' => explode(' @ ', $pl['boarding'])[0]], $H . '/b/MSA');
    $w = Database::fetch("SELECT * FROM seat_watch WHERE full_name = 'Web Pax'"); check('bought through a counter\'s link: name, number, source, sold', $r['code'] === 200 && $w !== null && $w['stage'] === 'sold' && $w['source'] === 'link:MSA' && (int) $w['booking_id'] === (int) $r['data']['bookingId'], [$w, $r]);
    $x = array_values(array_filter(SeatTable::of((int) $w['schedule_id'])['rows'], static fn(array $q): bool => ($q['name'] ?? '') === 'Web Pax'))[0] ?? []; check('...and the table says "self, website"', ($x['who'] ?? '') === 'आफैँ, वेबसाइट', $x);
    Database::query('DELETE FROM seat_watch'); $set('seat_watch_level', 'holds', 'string'); $j3 = (string) tempnam(sys_get_temp_dir(), 'sw'); $n0 = $notes(); api($j3, '/api/csrf.php'); api($j3, $u); $one = $notes(); api($j3, '/api/lock.php', ['action' => 'hold', 'routeId' => $rt, 'date' => $D2, 'scheduleId' => $sid2, 'seats' => [$f[12]]]); check('"only holds": silent while looking, a notice at the hold', $one === $n0 && $notes() === $n0 + 1);
    Database::query('DELETE FROM seat_watch'); $set('seat_watch_level', 'off', 'string'); $j4 = (string) tempnam(sys_get_temp_dir(), 'sw'); api($j4, '/api/csrf.php'); $r = api($j4, '/api/lock.php', ['action' => 'hold', 'routeId' => $rt, 'date' => $D2, 'scheduleId' => $sid2, 'seats' => [$f[13]]]); check('off: nothing is written, the hold works', $r['code'] === 200 && (int) Database::scalar('SELECT COUNT(*) FROM seat_watch') === 0);
    $set('seat_watch_level', 'all', 'string'); Database::query('RENAME TABLE seat_watch TO seat_watch_x'); $r = api($j4, '/api/lock.php', ['action' => 'hold', 'routeId' => $rt, 'date' => $D2, 'scheduleId' => $sid2, 'seats' => [$f[14]]]); Database::query('RENAME TABLE seat_watch_x TO seat_watch'); check('the table missing (files before the migration): holds still work', $r['code'] === 200, $r);
} catch (Throwable $e) { check('no error', false, $e->getMessage() . ' @' . basename($e->getFile()) . ':' . $e->getLine()); } finally {
    try { Database::query('RENAME TABLE seat_watch_x TO seat_watch'); } catch (Throwable) {}
    $tidy(); Database::query("DELETE FROM notifications WHERE link = '/admin/seat-watch.php'"); foreach ($ids as $i) { foreach (['admin_profiles', 'ap_members'] as $t) { Database::run("DELETE FROM $t WHERE admin_id = :i", ['i' => $i]); } try { Database::run('DELETE FROM admins WHERE id = :i', ['i' => $i]); } catch (Throwable) { Database::update('admins', ['is_active' => 0], 'id = :i', ['i' => $i]); } }
    Database::run("DELETE FROM settings WHERE skey IN ($in)"); foreach ($was as $w) { Database::insert('settings', $w); } Settings::flush();
}
echo "\n$pass ok, $fail failed\n"; exit($fail === 0 ? 0 : 1);
