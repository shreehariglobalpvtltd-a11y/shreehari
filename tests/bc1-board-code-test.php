<?php
/** bc1-board-code-test.php (27 Dec 2026) - the 4-digit boarding number: on the paper with the pickup's QR only, typed by the crew, cash and accounts. Test databases only. */
declare(strict_types=1);
if (PHP_SAPI !== 'cli') { http_response_code(403); exit('CLI only.'); }
require_once dirname(__DIR__) . '/includes/bootstrap.php';
if (stripos(DB_NAME, 'test') === false && !str_starts_with(DB_NAME, 'shari_bp') && !str_starts_with(DB_NAME, 'shari_pos')) { exit("Refusing: not a test database.\n"); }
foreach (['quickticket', 'crewboard', 'tripevents', 'slip80', 'ticketlink', 'boardcode', 'advancepay', 'counterdesk'] as $f) { require_once INCLUDE_PATH . '/' . $f . '.php'; }
$pass = 0; $fail = 0;
function check(string $n, bool $ok, string $x = ''): void { global $pass, $fail; $ok ? $pass++ : $fail++; echo ($ok ? '  ok    ' : '  FAIL  ') . $n . ($ok || $x === '' ? '' : ' - ' . mb_substr($x, 0, 500)) . "\n"; }
function no(callable $f): ?Throwable { try { $f(); return null; } catch (RuntimeException $e) { return $e; } }
$A = Database::fetch("SELECT * FROM admins WHERE role = 'superadmin' AND is_active = 1 ORDER BY id LIMIT 1");
$_SESSION['shg_admin'] = ['id' => (int) $A['id'], 'username' => $A['username'], 'full_name' => $A['full_name'], 'role' => 'superadmin', 'permissions' => [], 'last_seen' => time()];
$D = date('Y-m-d', strtotime('+41 days')); $D2 = date('Y-m-d', strtotime('+43 days'));
$sell = static fn(string $n, string $ph, string $d, array $x = []): array => QuickTicket::sell($x + ['name' => $n, 'phone' => '91000463' . $ph, 'date' => $d, 'direction' => 'toNepal', 'pay' => 'cash'], $A);
$row = static fn(array $r): array => (array) BookingService::findByPnr((string) $r['pnr']);
try {
    $a = $sell('Bc One Thapa', '01', $D); $b = $sell('Bc Two Rai', '02', $D, ['pay' => 'upi']); $c = $sell('Bc Three', '03', $D2);
    $ba = $row($a); $bb = $row($b); $bc = $row($c);
    $na = BoardCode::forBooking((int) $ba['id']); $nb = BoardCode::forBooking((int) $bb['id']);
    check('four digits, no 0 in front, not all the same', preg_match('/^[1-9]\d{3}$/', $na) === 1 && count(array_unique(str_split($na))) > 1, $na);
    check('another ticket of the bus has another number; asked again it is the same', $na !== $nb && BoardCode::forBooking((int) $ba['id']) === $na);
    $s = Slip80::html($ba, $A); $q = Ticket::seatHero($ba, []);
    check('the paper: the number, one QR, and it is the pickup map', str_contains($s, '<b>' . $na . '</b>') && substr_count($s, 'class="qr"') === 1 && str_contains($s, 'Pickup map QR') && !str_contains($s, 'VERIFY</div>') && !str_contains($s, 'LIVE'), (string) substr_count($s, 'class="qr"'));
    check('...name, seat, phone, pickup, drop and how it was paid stay on it', str_contains($s, 'Bc One Thapa') && str_contains($s, 'चढ्ने · Pickup') && str_contains($s, 'ओर्लने · Drop') && str_contains($s, '9100046301') && str_contains($s, 'नगद · Cash') && str_contains($s, 'class="pnr"'));
    Settings::set('board_code_on', '0', 'bool', 'general', false); $s0 = Slip80::html($ba, $A);
    check('switched off: the verify QR is back, the paper is never without a check', str_contains($s0, 'Verify QR') && !str_contains($s0, '· BOARDING<'));
    Settings::set('board_code_on', '1', 'bool', 'general', false);

    $sid = (int) Database::scalar('SELECT schedule_id FROM booking_legs WHERE booking_id = :b LIMIT 1', ['b' => (int) $ba['id']]); $rid = (int) Database::scalar('SELECT route_id FROM schedules WHERE id = :s', ['s' => $sid]);
    $drv = ['driverId' => 990463, 'name' => 'Bc Crew', 'deviceId' => 990463]; $trip = ['schedule_id' => $sid];
    $mf = static fn(): array => TripEvents::manifest($sid, $rid, true, ['crew' => true]);
    $px = static function (int $bid) use ($mf): array { foreach ($mf()['groups'] as $g) { foreach ($g['pax'] as $p) { if ($p['bid'] === $bid) { return $p; } } } return []; };
    $p = $px((int) $ba['id']);
    check('the crew\'s list: full name, phone, drop, number, how it was paid', $p['full'] === 'Bc One Thapa' && $p['code'] === $na && $p['drop'] !== '' && str_contains($p['phone'], '9100046301') && str_starts_with($p['way'], 'नगद ₹') && str_starts_with($px((int) $bb['id'])['way'], 'UPI ₹'), json_encode($p, 256));
    $pl = json_encode([TripEvents::manifest($sid, $rid, true), TripEvents::manifest($sid, $rid, true, ['office' => true])]);
    check('nobody else\'s list carries the number', !str_contains($pl, '"code"') && !str_contains($pl, '"way"'));

    $n2 = BoardCode::forBooking((int) $bc['id']);
    if ($n2 !== $na && $n2 !== $nb) { check('a number of another bus does not board here', ($e = no(static fn() => CrewBoard::mark($drv, $trip, ['kind' => 'board', 'qr' => $n2]))) !== null && str_contains($e->getMessage(), 'not on this bus')); }
    check('the number with another passenger\'s card is refused', no(static fn() => CrewBoard::mark($drv, $trip, ['kind' => 'board', 'qr' => $na, 'bid' => (int) $bb['id']])) !== null && $px((int) $ba['id'])['boarded'] === false);
    $r = CrewBoard::mark($drv, $trip, ['kind' => 'board', 'qr' => $na, 'bid' => (int) $ba['id'], 't' => 1766400000555, 'idok' => 1]);
    check('the number boards the passenger, no photo ID asked', $r['state'] === 'boarded' && $r['repeat'] === false && $px((int) $ba['id'])['boarded'] === true);
    check('...audited as by number', Database::exists("SELECT 1 FROM audit_logs WHERE action = 'ticket.board' AND entity_id = :p AND detail LIKE '%by boarding number%'", ['p' => $a['pnr']]));
    check('the same tap again (answer lost) is a repeat', CrewBoard::mark($drv, $trip, ['kind' => 'board', 'qr' => $na, 'bid' => (int) $ba['id'], 't' => 1766400000555])['repeat'] === true);
    check('the number used a second time: ALREADY BOARDED', ($e = no(static fn() => CrewBoard::mark($drv, $trip, ['kind' => 'board', 'qr' => $na, 't' => 1766400099555]))) !== null && str_contains($e->getMessage(), 'ALREADY BOARDED'));

    /* fare on the bus */
    Database::run("UPDATE payments SET status = 'cod_pending', method = 'cod' WHERE booking_id = :b", ['b' => (int) $bb['id']]); Database::update('bookings', ['is_cod' => 1], 'id = :b', ['b' => (int) $bb['id']]);
    $due = (float) $bb['total_amount']; $t0 = $mf()['totals'];
    $e = no(static fn() => CrewBoard::mark($drv, $trip, ['kind' => 'board', 'qr' => $nb]));
    check('unpaid: the crew is told the amount first', $e instanceof CrewBoardRefused && ($e->need['need'] ?? '') === 'cash' && ($px((int) $bb['id'])['pay']['due'] ?? 0) == $due && $t0['gotSum'] == 0, (string) $e?->getMessage());
    CrewBoard::mark($drv, $trip, ['kind' => 'board', 'qr' => $nb, 'bid' => (int) $bb['id'], 'cash' => 1, 't' => 1766400000777]);
    $t1 = $mf()['totals']; $box = array_column(CrewBoard::cashWithCrew(), null, 'pnr');
    check('taken: "to hand in" on the bus = the same money in Payments', $t1['gotSum'] == $due && $t1['gotCount'] === 1 && (float) (json_decode((string) ($box[$b['pnr']]['nv'] ?? '{}'), true)['cash'] ?? 0) == $due, json_encode([$t1, $box[$b['pnr']] ?? null]));
    check('no payment is marked paid by the crew', (string) Database::scalar('SELECT status FROM payments WHERE booking_id = :b LIMIT 1', ['b' => (int) $bb['id']]) === 'cod_pending');

    /* a ticket moved here with the same number */
    Database::update('tickets', ['board_code' => $na], 'booking_id = :b', ['b' => (int) $bb['id']]);
    check('two tickets with one number: pick from the list, nobody is boarded by guess', ($e = no(static fn() => CrewBoard::mark($drv, $trip, ['kind' => 'board', 'qr' => $na]))) !== null && str_contains($e->getMessage(), 'Two tickets'));
    /* one berth, two sales */
    $seat = (string) $a['seats'][0]; $two = no(static fn() => $sell('Bc Double', '04', $D, ['seats' => [$seat], 'seatNos' => [$seat], 'pin' => true]));
    $n = (int) Database::scalar('SELECT COUNT(*) FROM booking_seats WHERE schedule_id = :s AND seat_no = :n AND released_at IS NULL', ['s' => $sid, 'n' => $seat]);
    check('one berth is never sold twice', $n === 1, $n . ' ' . (string) $two?->getMessage());
} catch (Throwable $e) {
    check('no error', false, $e->getMessage() . ' @ ' . basename($e->getFile()) . ':' . $e->getLine());
}
echo "$pass passed, $fail failed\n";
exit($fail === 0 ? 0 : 1);
