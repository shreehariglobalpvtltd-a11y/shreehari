<?php
/**
 * tests/tkt-ticket-actions-test.php - release tkt (22 Dec 2026).
 *
 *   A  the ticket buttons (TicketActions) after a real desk sale: every link, no other seller, reprint audited
 *   B  one tap = one ticket (SaleOnce): replay, another request, refusal then retry, half-done sale never sold twice
 *   C  the public link: unguessable, no booking id, a wrong code opens nothing
 *   D  crew boarding (CrewBoard) on the same ticket: scan, list, repeat, no-show, wrong bus, forged, cash first
 *   E  static: no staff code on the public page, no dead links, office badges
 *
 * Real rows on throwaway dates (today + 46 / 47), removed at the end. Test database only.
 *   php -c .claude/php-dev.ini tests/tkt-ticket-actions-test.php
 */
declare(strict_types=1);
if (PHP_SAPI !== 'cli') { http_response_code(403); exit('CLI only.'); }
require_once dirname(__DIR__) . '/includes/bootstrap.php';
foreach (['quickticket', 'ticketactions', 'saleonce', 'crewboard', 'ticketlink', 'tripevents'] as $f) { require_once INCLUDE_PATH . '/' . $f . '.php'; }
if (stripos(DB_NAME, 'test') === false) { exit("Refusing to run: not a test database.\n"); }

$pass = 0; $fail = 0;
function check(string $l, bool $ok, string $x = ''): void
{
    global $pass, $fail;
    $ok ? $pass++ : $fail++;
    echo ($ok ? '  PASS  ' : '  FAIL  ') . $l . ($ok || $x === '' ? '' : " — $x") . "\n";
}
function refused(callable $fn): ?Throwable { try { $fn(); return null; } catch (RuntimeException $e) { return $e; } }

const TKT_PHONE = '91000462';
$root = dirname(__DIR__);
$runKey = 'tkttest' . bin2hex(random_bytes(6));
$startAudit = (int) Database::scalar('SELECT COALESCE(MAX(id), 0) FROM audit_logs', [], 0);
$cleanup = static function () use ($runKey): void {
    foreach (Database::fetchAll('SELECT id, pnr FROM bookings WHERE contact_phone LIKE :p', ['p' => TKT_PHONE . '%']) as $b) {
        foreach (glob(TICKET_PATH . '/ticket_' . $b['pnr'] . '*') ?: [] as $f) { @unlink($f); }
        foreach (['payment_reviews', 'agent_ledger', 'payments', 'tickets', 'message_logs', 'notifications', 'booking_seats', 'booking_passengers', 'booking_legs'] as $t) {
            try { Database::run("DELETE FROM $t WHERE booking_id = :b", ['b' => (int) $b['id']]); } catch (Throwable $e) {}
        }
        Database::delete('bookings', 'id = :i', ['i' => (int) $b['id']]);
    }
    Database::run('DELETE FROM smartbook_requests WHERE idem_key LIKE :k', ['k' => $runKey . '%']);
};
register_shutdown_function($cleanup);
$cleanup();

$staff = Database::fetch("SELECT * FROM admins WHERE role = 'superadmin' AND is_active = 1 ORDER BY id LIMIT 1");
$D  = date('Y-m-d', strtotime('+46 days'));
$D2 = date('Y-m-d', strtotime('+47 days'));
$sell = static fn(string $name, string $n, string $date): array => QuickTicket::sell(
    ['name' => $name, 'phone' => TKT_PHONE . $n, 'date' => $date, 'direction' => 'toNepal', 'pay' => 'cash'], $staff);

echo "\nA  ticket buttons\n";
$_SESSION['shg_admin'] = ['id' => (int) $staff['id'], 'username' => $staff['username'], 'full_name' => $staff['full_name'], 'role' => 'superadmin', 'permissions' => [], 'last_seen' => time()];
$r = $sell('Tkt One', '01', $D);
$a = (array) ($r['acts'] ?? []);
check('the sale is confirmed at once and answers with every button link',
    $r['pnr'] !== '' && array_diff(['view', 'print', 'p80', 'pdf', 'png', 'share', 'text', 'wa', 'find'], array_keys(array_filter($a))) === [], json_encode($a));
check('the sale screen and the driver see the seat name printed on the ticket, not the stored id',
    ($r['seatLabels'] ?? []) === array_map(static fn($s): string => Seats::displayLabel((string) $s), $r['seats']) && preg_match('/^[A-F]\d+$/', (string) ($r['seatLabels'][0] ?? '')) === 1, json_encode([$r['seats'], $r['seatLabels'] ?? null]));
check('ticket row exists', Database::exists('SELECT 1 FROM tickets WHERE booking_id = :b', ['b' => (int) $r['bookingId']]));
check('staff links stay on the staff host (root-relative)', !array_filter(['view', 'print', 'p80', 'pdf', 'png', 'find'], static fn(string $k): bool => !str_starts_with((string) $a[$k], '/')));
check('WhatsApp link is wa.me with one link in the text', str_starts_with($a['wa'], 'https://wa.me/') && substr_count(rawurldecode($a['wa']), 'http') === 2, rawurldecode($a['wa']));
check('PNG and PDF are real files', (string) file_get_contents(Ticket::pngPath((int) $r['bookingId']), false, null, 1, 3) === 'PNG'
    && (string) file_get_contents(Ticket::pdfPath((int) $r['bookingId']), false, null, 0, 4) === '%PDF');
$bk = BookingService::findByPnr($r['pnr']);
check('a booking that is not confirmed has no buttons', TicketActions::links(['status' => 'pending'] + $bk) === null);
$other = Database::fetch("SELECT * FROM admins WHERE role = 'agent' AND is_active = 1 AND must_change_pw = 0 AND id <> :s ORDER BY id LIMIT 1", ['s' => (int) $staff['id']]);
$_SESSION['shg_admin'] = ['id' => (int) $other['id'], 'username' => $other['username'], 'full_name' => $other['full_name'], 'role' => 'agent', 'permissions' => [], 'last_seen' => time()];
check('an agent may not handle another seller\'s ticket', TicketActions::mayHandle($bk) === false);
check('...and may handle their own', TicketActions::mayHandle(['sold_by_admin_id' => (int) $other['id']] + $bk) === true);
$_SESSION['shg_admin'] = ['id' => (int) $staff['id'], 'username' => $staff['username'], 'full_name' => $staff['full_name'], 'role' => 'superadmin', 'permissions' => [], 'last_seen' => time()];
TicketActions::auditPrint($r['pnr'], 'a4');
check('a print is audited', Database::exists("SELECT 1 FROM audit_logs WHERE id > :s AND action = 'ticket.print' AND entity_id = :p", ['s' => $startAudit, 'p' => $r['pnr']]));

echo "\nB  one tap = one ticket\n";
$n = 0;
$once = static function (string $k, array $what) use (&$n, $sell, $D2): array {
    return SaleOnce::run($k, 1, $what, static function () use (&$n, $sell, $D2): array { $n++; return $sell('Tkt Two', '02', $D2); });
};
$x1 = $once($runKey . 'aaaa', ['Tkt Two', $D2]);
$x2 = $once($runKey . 'aaaa', ['Tkt Two', $D2]);
check('the second tap gets the first ticket back', $x1['pnr'] === $x2['pnr'] && $n === 1 && !empty($x2['replayed']));
check('one booking, one cash row', (int) Database::scalar('SELECT COUNT(*) FROM bookings WHERE contact_phone = :p', ['p' => TKT_PHONE . '02'], 0) === 1
    && (int) Database::scalar("SELECT COUNT(*) FROM agent_ledger WHERE booking_id = :b AND entry_type = 'cash_due'", ['b' => (int) $x1['bookingId']], 0) <= 1);
check('the same key for another passenger is refused', refused(static fn() => $once($runKey . 'aaaa', ['Someone else', $D2])) !== null && $n === 1);
$again = static fn(array $det): array => SaleOnce::run($runKey . 'aaaa', 1, ['Tkt Two', $D2], static function () use (&$n): array { $n++; return ['pnr' => 'NEW', 'bookingId' => 0]; }, $det);
$e0 = refused(static fn() => $again(['seats' => 2]));
check('the same sale tapped again with 2 seats: told about the first ticket, nothing sold or hidden', $e0 instanceof SaleAlreadyDone && ($e0->first['pnr'] ?? '') === $x1['pnr'] && $n === 1, (string) $e0?->getMessage());
Database::update('bookings', ['status' => 'cancelled'], 'id = :i', ['i' => (int) $x1['bookingId']]);
$ca = $again([]);
check('a cancelled first ticket never comes back as a new sale', $ca['pnr'] === 'NEW' && empty($ca['replayed']));
Database::update('bookings', ['status' => 'confirmed'], 'id = :i', ['i' => (int) $x1['bookingId']]);
$tries = 0;
$low = static function () use (&$tries): array { $tries++; if ($tries === 1) { throw new RuntimeException('low balance'); } return ['pnr' => 'X', 'bookingId' => 0]; };
$e1 = refused(static fn() => SaleOnce::run($runKey . 'bbbb', 1, ['b'], $low));
check('a refusal reaches the seller in its own words, and the same key may then try again', $e1 !== null && $e1->getMessage() === 'low balance'
    && SaleOnce::run($runKey . 'bbbb', 1, ['b'], $low)['pnr'] === 'X' && $tries === 2);
Database::insert('smartbook_requests', ['idem_key' => $runKey . 'cccc', 'mode' => 'quick', 'fingerprint' => hash('sha256', '1|["c"]'), 'ip_address' => '']);
$sold = 0;
$e2 = refused(static function () use ($runKey, &$sold): void { SaleOnce::run($runKey . 'cccc', 1, ['c'], static function () use (&$sold): array { $sold++; return []; }); });
check('a sale that died half way is never sold again on a guess', $e2 !== null && $sold === 0 && str_contains($e2->getMessage(), 'Find ticket'), (string) $e2?->getMessage());

echo "\nC  public link\n";
$url = TicketActions::shareUrl($bk);
parse_str((string) parse_url($url, PHP_URL_QUERY), $q);
$code = (string) ($q['code'] ?? '');
check('10 or more random characters, no booking id or PNR in the link', strlen($code) >= 10 && !str_contains($url, $r['pnr']) && !preg_match('/[?&](id|b)=/', $url), $url);
$u2 = TicketActions::shareUrl(BookingService::findByPnr($x1['pnr']));
check('another ticket has another code', $u2 !== $url);

echo "\nD  crew boarding\n";
$sid = (int) Database::scalar('SELECT schedule_id FROM booking_legs WHERE booking_id = :b LIMIT 1', ['b' => (int) $r['bookingId']], 0);
$sid2 = (int) Database::scalar('SELECT schedule_id FROM booking_legs WHERE booking_id = :b LIMIT 1', ['b' => (int) $x1['bookingId']], 0);
$rid = (int) Database::scalar('SELECT route_id FROM schedules WHERE id = :s', ['s' => $sid], 0);
$drv = ['driverId' => 990462, 'name' => 'Tkt Crew', 'deviceId' => 990462]; $tapT = 1766400000123; $trip = ['schedule_id' => $sid];
$bid = (int) $r['bookingId'];
$paxOf = static function () use ($sid, $rid, $bid): array {
    foreach (TripEvents::manifest($sid, $rid)['groups'] as $g) { foreach ($g['pax'] as $p) { if ($p['bid'] === $bid) { return $p; } } }
    return [];
};
check('...and in the driver\'s list', ($paxOf()['seatLabel'] ?? '') === ($r['seatLabels'][0] ?? '-'), json_encode($paxOf()));
check('the driver\'s list shows the ticket just sold', ($paxOf()['name'] ?? '') === 'Tkt' && $paxOf()['boarded'] === false && $paxOf()['noShow'] === false);
$m = CrewBoard::mark($drv, $trip, ['kind' => 'noshow', 'bid' => $bid]);
check('no-show: marked, listed, booking and money untouched', $m['state'] === 'noshow' && $paxOf()['noShow'] === true
    && BookingService::findByPnr($r['pnr'])['status'] === 'confirmed' && (float) BookingService::findByPnr($r['pnr'])['total_amount'] === (float) $bk['total_amount']);
check('the same tap sent again changes nothing', CrewBoard::mark($drv, $trip, ['kind' => 'noshow', 'bid' => $bid])['repeat'] === true
    && (int) Database::scalar("SELECT COUNT(*) FROM audit_logs WHERE id > :s AND action = 'ticket.no_show' AND entity_id = :p", ['s' => $startAudit, 'p' => $r['pnr']], 0) === 1);
check('no-show can be taken back', CrewBoard::mark($drv, $trip, ['kind' => 'noshow_undo', 'bid' => $bid])['state'] === 'waiting' && $paxOf()['noShow'] === false);
$scan = static fn(string $pnr): string => Ticket::scanCode((int) BookingService::findByPnr($pnr)['id'], Ticket::securityCodeFor((int) BookingService::findByPnr($pnr)['id']));
$e3 = refused(static fn() => CrewBoard::mark($drv, $trip, ['kind' => 'board', 'qr' => $scan($x1['pnr'])]));
check('a ticket of another bus is refused', $e3 !== null && str_contains($e3->getMessage(), 'WRONG BUS') && $sid !== $sid2, (string) $e3?->getMessage());
$e4 = refused(static fn() => CrewBoard::mark($drv, $trip, ['kind' => 'board', 'bid' => (int) $x1['bookingId']]));
check('...also by its booking number', $e4 !== null);
$bad = substr($scan($r['pnr']), 0, -2) . (str_ends_with($scan($r['pnr']), 'QQ') ? 'WW' : 'QQ');
$e5 = refused(static fn() => CrewBoard::mark($drv, $trip, ['kind' => 'board', 'qr' => $bad]));
check('a forged code is refused', $e5 !== null && $paxOf()['boarded'] === false, (string) $e5?->getMessage());
$payRow = Database::fetch('SELECT id, status FROM payments WHERE booking_id = :b ORDER BY id DESC LIMIT 1', ['b' => $bid]);
Database::update('payments', ['status' => 'cod_pending'], 'id = :i', ['i' => (int) $payRow['id']]);
$e6 = refused(static fn() => CrewBoard::mark($drv, $trip, ['kind' => 'board', 'qr' => $scan($r['pnr'])]));
check('cash still due: the crew is asked to collect it first', $e6 instanceof CrewBoardRefused && ($e6->need['need'] ?? '') === 'cash' && $paxOf()['boarded'] === false, (string) $e6?->getMessage());
Database::update('payments', ['status' => $payRow['status']], 'id = :i', ['i' => (int) $payRow['id']]);
$m = CrewBoard::mark($drv, $trip, ['kind' => 'board', 't' => $tapT, 'qr' => $scan($r['pnr'])]);
check('the printed barcode boards the passenger, once', $m['state'] === 'boarded' && $paxOf()['boarded'] === true);
check('...audited with the crew\'s name, no invented admin', Database::exists("SELECT 1 FROM audit_logs WHERE id > :s AND action = 'ticket.board' AND entity_id = :p", ['s' => $startAudit, 'p' => $r['pnr']])
    && Database::scalar('SELECT scanned_by FROM tickets WHERE booking_id = :b', ['b' => $bid], null) === null);
$e7 = refused(static fn() => CrewBoard::mark($drv, $trip, ['kind' => 'board', 'qr' => $scan($r['pnr'])]));
check('a second scan says ALREADY BOARDED', $e7 !== null && str_contains($e7->getMessage(), 'ALREADY BOARDED'));
check('the same scan sent again after a lost answer is a repeat, not a used ticket', CrewBoard::mark($drv, $trip, ['kind' => 'board', 't' => $tapT, 'qr' => $scan($r['pnr'])])['repeat'] === true);
check('...another phone, or another tap, is still ALREADY BOARDED', refused(static fn() => CrewBoard::mark(['deviceId' => 5] + $drv, $trip, ['kind' => 'board', 't' => $tapT, 'qr' => $scan($r['pnr'])])) !== null
    && refused(static fn() => CrewBoard::mark($drv, $trip, ['kind' => 'board', 't' => $tapT + 9000, 'qr' => $scan($r['pnr'])])) !== null);
check('the list tap sent twice (no signal) is not an error', CrewBoard::mark($drv, $trip, ['kind' => 'board', 'bid' => $bid])['repeat'] === true);
check('a boarded passenger cannot become a no-show', refused(static fn() => CrewBoard::mark($drv, $trip, ['kind' => 'noshow', 'bid' => $bid])) !== null);

echo "\nF  online payment, cancel, chalani\n";
$rt = (int) Database::scalar('SELECT route_id FROM schedules WHERE id = :s', ['s' => $sid], 0);
$D3 = date('Y-m-d', strtotime('+48 days'));
$free = ['L20', 'L21', 'L22'];
$online = static function (string $n) use ($rt, $D3, &$free): array {
    $res = BookingService::create(['routeId' => $rt, 'travelDate' => $D3, 'seats' => [(string) array_shift($free)],
        'passengers' => [['name' => 'Tkt Online', 'age' => 30, 'gender' => 'Male']], 'contact' => ['phone' => TKT_PHONE . $n],
        'bookingMode' => 'sharing', 'paymentMethod' => 'upi', 'isCod' => false, 'boarding' => '']);
    $b = BookingService::findByPnr((string) $res['pnr']);
    Database::run("UPDATE payments SET utr_number = :u, status = 'pending' WHERE booking_id = :b", ['u' => '4' . random_int(10000000000, 99999999999), 'b' => (int) $b['id']]);
    return $b;
};
$sup = ['id' => (int) $staff['id'], 'role' => 'superadmin'];
$rev = ['via' => 'queue', 'bankChecked' => true, 'note' => 'Seen in the bank statement'];
$o1 = $online('05');
check('a customer UPI payment waits for the office: no ticket yet', $o1['status'] === 'pending' && !Database::exists('SELECT 1 FROM tickets WHERE booking_id = :b AND is_void = 0', ['b' => (int) $o1['id']]) && TicketActions::links($o1) === null);
BookingService::approveReviewed((int) $o1['id'], $sup, $rev + ['amountSeen' => (float) $o1['total_amount']]);
$o1b = BookingService::findByPnr($o1['pnr']);
check('approved: confirmed, ticket made by itself, every button works', $o1b['status'] === 'confirmed' && Database::exists('SELECT 1 FROM tickets WHERE booking_id = :b AND is_void = 0', ['b' => (int) $o1['id']]) && TicketActions::links($o1b) !== null);
$tk = (int) Database::scalar('SELECT COUNT(*) FROM tickets WHERE booking_id = :b', ['b' => (int) $o1['id']], 0);
try { BookingService::approveReviewed((int) $o1['id'], $sup, $rev + ['amountSeen' => (float) $o1['total_amount']]); } catch (RuntimeException $e) {}
check('approve pressed twice: still one ticket', (int) Database::scalar('SELECT COUNT(*) FROM tickets WHERE booking_id = :b', ['b' => (int) $o1['id']], 0) === $tk);
$o2 = $online('06');
BookingService::rejectReviewed((int) $o2['id'], (int) $staff['id'], 'UTR not in the bank statement', ['via' => 'queue']);
$o2d = BookingService::detail($o2['pnr']);
check('rejected: no ticket, and the reason is in the answer the customer page reads', (string) $o2d['status'] === 'rejected' && !Database::exists('SELECT 1 FROM tickets WHERE booking_id = :b AND is_void = 0', ['b' => (int) $o2['id']])
    && str_contains((string) json_encode($o2d), 'UTR not in the bank statement'));
require_once INCLUDE_PATH . '/chalanipng.php';
$sid3 = (int) Database::scalar('SELECT schedule_id FROM booking_legs WHERE booking_id = :b LIMIT 1', ['b' => (int) $o1['id']], 0);
$onChalani = static function () use ($sid3, $o1): bool {
    foreach (ChalaniPng::departureMoney($sid3, null, 'group', '')['rows'] as $row) { if ((string) $row['pnr'] === $o1['pnr'] && (string) $row['booking_status'] === 'confirmed') { return true; } }
    return false;
};
$was = $onChalani();
BookingService::cancel($o1['pnr'], 'TEST', false, 'test');
check('the ticket is on the chalani; cancelled: off the chalani, seat free, no buttons, audited', $was && !$onChalani() && TicketActions::links(BookingService::findByPnr($o1['pnr'])) === null
    && !Database::exists('SELECT 1 FROM booking_seats WHERE booking_id = :b AND released_at IS NULL', ['b' => (int) $o1['id']])
    && Database::exists("SELECT 1 FROM audit_logs WHERE id > :s AND action LIKE '%cancel%' AND entity_id = :p", ['s' => $startAudit, 'p' => $o1['pnr']]));

foreach (['ticket-find', 'trip-tickets', 'search'] as $f) {
    check("$f.php names a private cabin's seat as its ticket does (booking_mode passed on)", preg_match_all('/Seats::displayLabel\((?:[^()]|\((?:[^()]|\([^()]*\))*\))*\)/', (string) file_get_contents("$root/admin/$f.php"), $m) > 0
        && array_filter($m[0], static fn(string $c): bool => !str_contains($c, 'booking_mode')) === [], implode(' | ', $m[0]));
}

echo "\nE  public page\n";
$tpl = (string) file_get_contents($root . '/app.template.html');
$pub = $tpl;
foreach (['views.css', 'redesign.css'] as $f) { $pub .= file_get_contents("$root/assets/css/$f"); }
$pub .= file_get_contents("$root/assets/js/13-admin-routes.js");
check('no payment-verification UI in the public page', !preg_match('/pvrOverlay|Reject Payment|pvq-|renderAdminPayments|pvQueueList/', $pub));
check('the customer\'s own payment-proof form is still there', str_contains($tpl, 'id="pvOverlay"') && str_contains($pub, 'function pvNotifyAdmin'));
check('no href="#" left on the public page', !str_contains($tpl, 'href="#"'), (string) substr_count($tpl, 'href="#"'));
$off = SiteFacts::officeListHtml();
check('no town letter in front of an office name', $off !== '' && !preg_match('#<span class="th-badge">\p{L}+</span>#u', $off), mb_substr($off, 0, 200));
check('the 80 mm slip carries bus, mobile and issue time', (static function () use ($root): bool {
    $s = (string) file_get_contents($root . '/admin/ticket-80mm.php') . (string) file_get_contents($root . '/includes/slip80.php');
    return str_contains($s, '$bus80') && str_contains($s, '$iss80') && str_contains($s, "contact_phone") && str_contains($s, '$floor80');
})());

echo "\n$pass passed, $fail failed\n";
exit($fail === 0 ? 0 : 1);
