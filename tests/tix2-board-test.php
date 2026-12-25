<?php
/**
 * tests/tix2-board-test.php - release tix2 (25 Dec 2026), the boarding list.
 *
 *   A  a list mark: only boarded_at of the named passengers - no ticket, money, message; repeat, skip reasons, undo
 *   B  the crew on the same passengers: scan after a mark, one member of a party, cash, no-show, undo, "all on board"
 *   C  TripEvents::manifest options, and no gender anywhere
 *   D  moving to another bus drops the mark; the bell is per pickup; the pickup-call list closes
 *   E  over HTTP: refusals, the list box, an agent's own passengers, call links, the ways in
 *   F  the driver page script
 *
 * Rows of its own on a bus moved to today (slot 9), removed at the end. Test database only.
 *   php -c .claude/php-dev.ini tests/tix2-board-test.php
 */
declare(strict_types=1);
if (PHP_SAPI !== 'cli') { http_response_code(403); exit('CLI only.'); }
require_once dirname(__DIR__) . '/includes/bootstrap.php';
foreach (['quickticket', 'ticketactions', 'scangate', 'crewboard', 'tripevents', 'boarding', 'adminalerts', 'pickupcalls', 'quickunlock'] as $f) { require_once INCLUDE_PATH . "/$f.php"; }
if (stripos(DB_NAME, 'test') === false) { exit("Refusing to run: not a test database.\n"); }

$pass = 0; $fail = 0;
function check(string $l, bool $ok, string $x = ''): void
{
    global $pass, $fail;
    $ok ? $pass++ : $fail++;
    echo ($ok ? '  PASS  ' : '  FAIL  ') . $l . ($ok || $x === '' ? '' : " - $x") . "\n";
}
function refusal(callable $fn): string { try { $fn(); return ''; } catch (Throwable $e) { return get_class($e) . ': ' . $e->getMessage(); } }

const BD_PHONE = '91000474';
const BD_USERS = ['bd2_boss', 'bd2_books', 'bd2_agent'];
$root  = dirname(__DIR__);
$today = todayISO();
$pins  = ['allow_cod' => ['1', 'bool'], 'booking_horizon_days' => ['75', 'int'], 'daily_service_on' => ['1', 'bool'], 'board_list_on' => ['1', 'bool'],
          'board_undo_on' => ['1', 'bool'], 'driver_board_on' => ['1', 'bool'], 'driver_collect_on' => ['1', 'bool'], 'whatsapp_default_country' => ['91', 'string']];
$prior = [];
foreach (array_keys($pins) as $k) { $prior[$k] = Database::fetch('SELECT svalue, stype FROM settings WHERE skey = :k', ['k' => $k]); }
$staff = Database::fetch("SELECT * FROM admins WHERE role = 'superadmin' AND is_active = 1 ORDER BY id LIMIT 1");
$startAudit = (int) Database::scalar('SELECT COALESCE(MAX(id), 0) FROM audit_logs', [], 0);
$sids = []; $madeSch = [];
$cleanup = static function () use (&$sids, &$madeSch, $prior): void {
    foreach (Database::fetchAll('SELECT id, pnr FROM bookings WHERE contact_phone LIKE :p', ['p' => BD_PHONE . '%']) as $b) {
        foreach (glob(TICKET_PATH . '/ticket_' . $b['pnr'] . '*') ?: [] as $f) { @unlink($f); }
        foreach (['payment_reviews', 'agent_ledger', 'booking_collections', 'payments', 'tickets', 'message_logs', 'notifications', 'booking_seats', 'booking_passengers', 'booking_legs'] as $t) {
            try { Database::run("DELETE FROM $t WHERE booking_id = :b", ['b' => (int) $b['id']]); } catch (Throwable $e) {}
        }
        Database::delete('bookings', 'id = :i', ['i' => (int) $b['id']]);
    }
    foreach ($sids as $s) {
        Database::run('DELETE FROM pickup_call_tasks WHERE schedule_id = :s', ['s' => $s]);
        Database::run("DELETE FROM notifications WHERE link LIKE :l", ['l' => '%sid=' . $s . '&%']);
        Database::run("DELETE FROM automation_log WHERE dedupe_key LIKE :l", ['l' => 'alert:board:' . $s . ':%']);
    }
    foreach (array_unique(array_merge($sids, $madeSch)) as $s) { try { Database::delete('schedules', 'id = :s', ['s' => $s]); } catch (Throwable $e) {} }
    foreach (BD_USERS as $u) {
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
    try { Database::run("DELETE FROM rate_limits WHERE bucket LIKE 'board%' OR bucket LIKE '%login%'"); } catch (Throwable $e) {}
    Settings::flush();
};
register_shutdown_function($cleanup);
$cleanup();
foreach ($pins as $k => [$v, $t]) { Settings::set($k, $v, $t, 'booking', false); }
Settings::flush();
$_SESSION['shg_admin'] = ['id' => (int) $staff['id'], 'username' => $staff['username'], 'full_name' => $staff['full_name'], 'role' => 'superadmin', 'permissions' => [], 'last_seen' => time()];

/* a day on which the line runs and nobody else sold: its schedule row then becomes today's bus */
$n = 0;
$sell = static function (string $name, string $date, int $seats = 1) use (&$n, $staff): array {
    $n++;
    $r = QuickTicket::sell(['name' => $name, 'phone' => BD_PHONE . sprintf('%02d', $n), 'date' => $date, 'direction' => 'toNepal', 'pay' => 'cash', 'seats' => $seats], $staff);
    $id = (int) $r['bookingId'];
    $leg = Database::fetch('SELECT id, schedule_id FROM booking_legs WHERE booking_id = :b', ['b' => $id]);
    return ['id' => $id, 'pnr' => (string) $r['pnr'], 'leg' => (int) $leg['id'], 'sid' => (int) $leg['schedule_id'],
            'pax' => array_map('intval', array_column(Database::fetchAll('SELECT id FROM booking_passengers WHERE booking_id = :b ORDER BY id', ['b' => $id]), 'id'))];
};
$on     = static fn(int $pax): bool => Database::scalar('SELECT boarded_at FROM booking_passengers WHERE id = :i', ['i' => $pax], null) !== null;
$tk     = static fn(int $bid): array => (array) Database::fetch('SELECT scanned_at, scan_count, is_void FROM tickets WHERE booking_id = :b', ['b' => $bid]);
$audits = static fn(string $act, string $pnr): int => (int) Database::scalar('SELECT COUNT(*) FROM audit_logs WHERE id > :s AND action = :a AND entity_id = :p', ['s' => $startAudit, 'a' => $act, 'p' => $pnr], 0);
$clear  = static function (array $b): void {
    Database::run('UPDATE booking_passengers SET boarded_at = NULL, no_show_at = NULL WHERE booking_id = :b', ['b' => $b['id']]);
    Database::run('UPDATE tickets SET scanned_at = NULL, scan_count = 0, scanned_by = NULL, is_void = 0 WHERE booking_id = :b', ['b' => $b['id']]);
};
$who = 'Bd Clerk (admin #1, boarding list';

try {
    $D = addDaysISO($today, 61); $D2 = addDaysISO($today, 62);
    $one = $sell('Bd One Thapa', $D);           // 01
    $two = $sell('Bd Two Rana', $D);            // 02 still owes on the bus
    $fam = $sell('Bd Family Oli', $D, 4);       // 03
    $agt = $sell('Bd Agent Shahi', $D);         // 04 sold by an agent
    $non = $sell('Bd Noshow Rai', $D);          // 05
    $pen = $sell('Bd Pending Kc', $D);          // 06
    $can = $sell('Bd Cancel Bk', $D);           // 07
    $voi = $sell('Bd Void Bc', $D);             // 08
    $oth = $sell('Bd Other Day', $D2);          // 09
    $sid = $one['sid']; $sid2 = $oth['sid'];
    $sids = [$sid, $sid2];
    $rid = (int) Database::scalar('SELECT route_id FROM schedules WHERE id = :s', ['s' => $sid], 0);
    Database::update('schedules', ['travel_date' => $today, 'slot' => 9, 'status' => 'scheduled', 'delay_minutes' => 0], 'id = :s', ['s' => $sid]);
    Database::update('booking_legs', ['travel_date' => $today], 'schedule_id = :s', ['s' => $sid]);
    Database::update('payments', ['status' => 'cod_pending'], 'booking_id = :b', ['b' => $two['id']]);
    Database::update('bookings', ['is_cod' => 1], 'id = :b', ['b' => $two['id']]);
    Database::update('bookings', ['status' => 'pending'], 'id = :b', ['b' => $pen['id']]);
    Database::update('bookings', ['status' => 'cancelled'], 'id = :b', ['b' => $can['id']]);
    Database::update('tickets', ['is_void' => 1], 'booking_id = :b', ['b' => $voi['id']]);
    Database::update('booking_passengers', ['no_show_at' => date('Y-m-d H:i:s')], 'booking_id = :b', ['b' => $non['id']]);
    check('fixture: eight bookings on one bus today, a family of four', $two['sid'] === $sid && count($fam['pax']) === 4 && $sid !== $sid2);
    $money = static function (): string {
        $h = [];
        foreach (['payments', 'agent_ledger', 'booking_collections'] as $t) {
            try { $h[$t] = Database::fetchAll("SELECT * FROM $t WHERE booking_id IN (SELECT id FROM bookings WHERE contact_phone LIKE :p) ORDER BY id", ['p' => BD_PHONE . '%']); } catch (Throwable $e) { $h[$t] = 'none'; }
        }
        foreach (['notifications', 'automation_log', 'message_logs', 'alert_events', 'wa_outbox', 'whatsapp_outbox'] as $t) {
            try { $h['n_' . $t] = (int) Database::scalar("SELECT COUNT(*) FROM $t", [], 0); } catch (Throwable $e) {}
        }
        return md5((string) json_encode($h)) . ' ' . json_encode(array_filter($h, 'is_int'));
    };

    echo "\nA  the list mark\n";
    $m0 = $money();
    $r = CrewBoard::listMark($who, null, $sid, [$one['pax'][0]], false);
    $t = $tk($one['id']);
    check('one passenger marked: boarded_at set, the ticket not scanned', $r['done'] === $one['pax'] && $on($one['pax'][0]) && $t['scanned_at'] === null && (int) $t['scan_count'] === 0, json_encode($r));
    check('...one audit row with the clerk\'s name', $audits('ticket.board_list', $one['pnr']) === 1 && $audits('ticket.board', $one['pnr']) === 0
        && Database::exists("SELECT 1 FROM audit_logs WHERE id > :s AND action = 'ticket.board_list' AND detail LIKE '%Bd Clerk (admin #1, boarding list)%'", ['s' => $startAudit]));
    $r2 = CrewBoard::listMark($who, null, $sid, [$one['pax'][0]], false);
    check('the same tap again: already, no second audit row, the time unchanged', $r2['done'] === [] && $r2['already'] === $one['pax'] && $audits('ticket.board_list', $one['pnr']) === 1
        && Database::scalar('SELECT boarded_at FROM booking_passengers WHERE id = :i', ['i' => $one['pax'][0]], '') === $r['stamp']);
    $all = array_merge($two['pax'], $agt['pax'], $non['pax'], $pen['pax'], $can['pax'], $voi['pax'], $oth['pax']);
    $b = CrewBoard::listMark($who, null, $sid, $all, true);
    $sk = $b['skipped'];
    check('"all here": the good ones are marked, in one go', $b['done'] === array_merge($two['pax'], $agt['pax']), json_encode($b));
    check('...no-show, pending, cancelled, void and another bus are left out with the reason', ($sk[$non['pax'][0]] ?? '') === 'noshow' && ($sk[$pen['pax'][0]] ?? '') === 'pending'
        && ($sk[$can['pax'][0]] ?? '') === 'cancelled' && ($sk[$voi['pax'][0]] ?? '') === 'void' && ($sk[$oth['pax'][0]] ?? '') === 'not_here', json_encode($sk));
    check('no money row, bell or message was touched, with a cash booking among them', $money() === $m0 && $audits('ticket.board_cash', $two['pnr']) === 0, $m0 . ' / ' . $money());
    $r = CrewBoard::listMark($who, null, $sid, $non['pax'], false);
    check('one tap on "did not come" boards them and clears that mark, kept in the audit', $r['done'] === $non['pax'] && Database::scalar('SELECT no_show_at FROM booking_passengers WHERE id = :i', ['i' => $non['pax'][0]], 'x') === null
        && Database::exists("SELECT 1 FROM audit_logs WHERE id > :s AND action = 'ticket.board_list' AND entity_id = :p AND old_value LIKE '%no_show_at%'", ['s' => $startAudit, 'p' => $non['pnr']]));
    $agentId = (int) Database::scalar("SELECT id FROM admins WHERE role = 'agent' AND is_active = 1 ORDER BY id LIMIT 1", [], 0);
    Database::update('bookings', ['sold_by_admin_id' => $agentId], 'id = :b', ['b' => $agt['id']]);
    $clear($agt); $clear($one);
    $r = CrewBoard::listMark($who, $agentId, $sid, array_merge($agt['pax'], $one['pax']), true);
    check('an agent marks own passengers and nobody else\'s', $r['done'] === $agt['pax'] && ($r['skipped'][$one['pax'][0]] ?? '') === 'not_here' && !$on($one['pax'][0]), json_encode($r));
    check('...and takes back only own marks', (CrewBoard::listUndo($who, $agentId, $sid, $two['pax'], (string) $b['stamp'], false)['skipped'][$two['pax'][0]] ?? '') === 'not_here' && $on($two['pax'][0]));
    check('a bus of another day is refused', str_contains(refusal(static fn() => CrewBoard::listMark($who, null, $sid2, $oth['pax'], false)), 'CrewBoardRefused') && !$on($oth['pax'][0]));
    Database::update('schedules', ['status' => 'cancelled'], 'id = :s', ['s' => $sid]);
    check('a cancelled bus is refused', str_contains(refusal(static fn() => CrewBoard::listMark($who, null, $sid, $one['pax'], false)), 'CrewBoardRefused'));
    Database::update('schedules', ['status' => 'scheduled', 'travel_date' => addDaysISO($today, -1)], 'id = :s', ['s' => $sid]);
    check('yesterday\'s bus, still on the road after midnight, can be marked', CrewBoard::listMark($who, null, $sid, $one['pax'], false)['done'] === $one['pax']);
    Database::update('schedules', ['travel_date' => $today], 'id = :s', ['s' => $sid]);
    check('no passengers, or rubbish, is refused', refusal(static fn() => CrewBoard::listMark($who, null, $sid, ['x', '-1', ''], false)) !== '');

    $clear($one); $clear($two);
    $m = CrewBoard::listMark($who, null, $sid, array_merge($one['pax'], $two['pax']), true);
    Database::update('booking_passengers', ['boarded_at' => date('Y-m-d H:i:s', time() - 5)], 'id = :i', ['i' => $two['pax'][0]]);   // marked by somebody else in between
    $u = CrewBoard::listUndo($who, null, $sid, array_merge($one['pax'], $two['pax']), $m['stamp'], false);
    check('undo clears exactly the rows of that mark', $u['done'] === $one['pax'] && ($u['skipped'][$two['pax'][0]] ?? '') === 'changed' && !$on($one['pax'][0]) && $on($two['pax'][0]), json_encode($u));
    check('...and is audited', $audits('ticket.board_list_undo', $one['pnr']) === 1);
    $old = date('Y-m-d H:i:s', time() - 16 * 60);
    Database::update('booking_passengers', ['boarded_at' => $old], 'id = :i', ['i' => $two['pax'][0]]);
    check('after 15 minutes: refused, the office may still do it', (CrewBoard::listUndo($who, null, $sid, $two['pax'], $old, false)['skipped'][$two['pax'][0]] ?? '') === 'late' && $on($two['pax'][0])
        && CrewBoard::listUndo($who, null, $sid, $two['pax'], $old, true)['done'] === $two['pax'] && !$on($two['pax'][0]));
    $lr = Database::fetch('SELECT * FROM booking_legs WHERE id = :i', ['i' => $one['leg']]);
    $rl = (int) Database::insert('booking_legs', ['leg_type' => 'return', 'schedule_id' => $sid2, 'travel_date' => $D2] + array_diff_key($lr, ['id' => 1, 'created_at' => 1, 'updated_at' => 1]));
    $pr = Database::fetch('SELECT * FROM booking_passengers WHERE id = :i', ['i' => $one['pax'][0]]);
    $rp = (int) Database::insert('booking_passengers', ['leg_id' => $rl, 'boarded_at' => null, 'passenger_ref' => 'PAX-BD2-' . $rl] + array_diff_key($pr, ['id' => 1, 'created_at' => 1, 'updated_at' => 1]));
    CrewBoard::listMark($who, null, $sid, [$one['pax'][0], $rp], true);
    check('round trip: the way out is marked, the way back stays open', $on($one['pax'][0]) && !$on($rp));
    Database::delete('booking_passengers', 'id = :i', ['i' => $rp]); Database::delete('booking_legs', 'id = :i', ['i' => $rl]);

    echo "\nB  the crew and the same passengers\n";
    $drv = ['driverId' => 990474, 'name' => 'Bd Crew', 'deviceId' => 990474]; $trip = ['schedule_id' => $sid]; $T = 1766600000000;
    $scan = static fn(array $x): string => Ticket::scanCode($x['id'], Ticket::securityCodeFor($x['id']));
    foreach ([$one, $two, $fam, $agt, $non] as $x) { $clear($x); }
    CrewBoard::listMark($who, null, $sid, array_merge($two['pax'], $one['pax']), true);
    $g = ScanGate::check(BookingService::detail($two['pnr']) ?? [], $sid, 'signed');
    check('the scanner still lets a list-marked ticket board and asks for its cash', $g['canBoard'] === true && $g['cash'] > 0, json_encode([$g['outcome'], $g['cash']]));
    $e = refusal(static fn() => CrewBoard::mark($drv, $trip, ['kind' => 'board', 'bid' => $two['id'], 't' => $T + 1]));
    check('the crew\'s own ✓ on it still asks for the cash first', $e !== '' && $tk($two['id'])['scanned_at'] === null, $e);
    $r = CrewBoard::mark($drv, $trip, ['kind' => 'board', 'bid' => $two['id'], 'cash' => 1, 't' => $T + 2]);
    check('...with the cash: ticket scanned, cash ticked', $r['state'] === 'boarded' && $r['repeat'] === false && $tk($two['id'])['scanned_at'] !== null && $audits('ticket.board_cash', $two['pnr']) === 1, json_encode($r));
    $f0 = (int) Database::scalar("SELECT COUNT(*) FROM notifications WHERE audience = 'admin'", [], 0);
    $r = CrewBoard::mark($drv, $trip, ['kind' => 'board', 'qr' => $scan($one), 't' => $T + 3]);
    check('the first scan after a list mark is a good scan, no "used ticket" bell', $r['state'] === 'boarded' && (int) Database::scalar("SELECT COUNT(*) FROM notifications WHERE audience = 'admin'", [], 0) === $f0);
    check('...the second one is ALREADY BOARDED', str_contains(refusal(static fn() => CrewBoard::mark($drv, $trip, ['kind' => 'board', 'qr' => $scan($one), 't' => $T + 99000])), 'ALREADY BOARDED'));
    $w = (string) json_encode(CrewBoard::cashWithCrew());
    check('the cash is with the crew', str_contains($w, $two['pnr']), $w);
    CrewBoard::mark($drv, $trip, ['kind' => 'board_undo', 'bid' => $two['id'], 't' => $T + 4]);
    CrewBoard::listMark($who, null, $sid, $two['pax'], false);
    check('boarding undone (cash given back), then list-marked: the cash is not "with the crew" again', $on($two['pax'][0]) && !str_contains((string) json_encode(CrewBoard::cashWithCrew()), $two['pnr']));
    CrewBoard::mark($drv, $trip, ['kind' => 'board', 'bid' => $two['id'], 'cash' => 1, 't' => $T + 5]);
    check('...ticked again with a new boarding: it is', str_contains((string) json_encode(CrewBoard::cashWithCrew()), $two['pnr']));

    CrewBoard::listMark($who, null, $sid, [$fam['pax'][0]], false);
    $left = static fn(): int => (int) Database::scalar('SELECT COUNT(*) FROM booking_passengers WHERE booking_id = :b AND boarded_at IS NULL', ['b' => $fam['id']], 0);
    $r = CrewBoard::mark($drv, $trip, ['kind' => 'noshow', 'bid' => $fam['id'], 't' => $T + 6]);
    check('one of a family of four is on board: "did not come" marks only the other three', $r['state'] === 'noshow' && $r['repeat'] === false
        && (int) Database::scalar('SELECT COUNT(*) FROM booking_passengers WHERE booking_id = :b AND no_show_at IS NOT NULL', ['b' => $fam['id']], 0) === 3 && $on($fam['pax'][0]), json_encode($r));
    $lastName = static fn(int $i): string => (string) Database::scalar('SELECT full_name FROM booking_passengers WHERE id = :i', ['i' => $i], '');
    check('...the bell names the missing three, not the one on the bus', count($r['seats']) === 3 && $r['name'] === explode(' ', $lastName($fam['pax'][1]))[0], json_encode($r));
    CrewBoard::mark($drv, $trip, ['kind' => 'noshow_undo', 'bid' => $fam['id'], 't' => $T + 7]);
    $r = CrewBoard::mark($drv, $trip, ['kind' => 'board', 'bid' => $fam['id'], 't' => $T + 8]);
    check('...and the ✓ boards all four, it is no repeat', $r['repeat'] === false && $left() === 0 && $tk($fam['id'])['scanned_at'] !== null, json_encode($r));

    foreach ([$fam, $agt, $non] as $x) { $clear($x); }
    CrewBoard::listMark($who, null, $sid, $fam['pax'], false);
    $r = CrewBoard::mark($drv, $trip, ['kind' => 'board_undo', 'bid' => $fam['id'], 'pax' => [$fam['pax'][3]], 't' => $T + 30]);
    check('the crew takes one of a family back: the other three stay on board', $left() === 1 && !$on($fam['pax'][3]) && $on($fam['pax'][0]) && count($r['seats']) === 1, json_encode($r));
    $r = CrewBoard::mark($drv, $trip, ['kind' => 'board_undo', 'bid' => $fam['id'], 'pax' => $agt['pax'], 't' => $T + 31]);
    check('...somebody else\'s passenger id takes nobody off', $r['repeat'] === true && $left() === 1, json_encode($r));
    Database::update('tickets', ['scanned_at' => date('Y-m-d H:i:s'), 'scan_count' => 1], 'booking_id = :b', ['b' => $fam['id']]);
    $e = refusal(static fn() => CrewBoard::mark($drv, $trip, ['kind' => 'board_undo', 'bid' => $fam['id'], 'pax' => [$fam['pax'][0]], 't' => $T + 32]));
    check('...the ticket scanned meanwhile: one alone is refused, nobody is taken off', str_contains($e, 'स्क्यान') && $left() === 1, $e);
    $clear($fam);
    $gone = static fn(int $i): ?string => Database::scalar('SELECT no_show_at FROM booking_passengers WHERE id = :i', ['i' => $i], null);
    Database::update('booking_passengers', ['no_show_at' => '2026-12-25 05:00:00'], 'id = :i', ['i' => $non['pax'][0]]);
    $r = CrewBoard::listMark($who, null, $sid, $non['pax'], false);
    CrewBoard::listUndo($who, null, $sid, $non['pax'], $r['stamp'], true);
    check('a wrong tap on "did not come", undone: "did not come" is back', !$on($non['pax'][0]) && $gone($non['pax'][0]) === '2026-12-25 05:00:00', (string) $gone($non['pax'][0]));
    $clear($non);
    CrewBoard::listMark($who, null, $sid, $agt['pax'], false);
    $r = CrewBoard::mark($drv, $trip, ['kind' => 'board_undo', 'bid' => $agt['id'], 't' => $T + 9]);
    check('the crew takes back an office mark on their running trip', $r['state'] === 'waiting' && !$on($agt['pax'][0]) && $audits('ticket.board_list_undo', $agt['pnr']) === 1);
    check('...not on another bus', refusal(static fn() => CrewBoard::mark($drv, $trip, ['kind' => 'board_undo', 'bid' => $oth['id'], 't' => $T + 10])) !== '');
    CrewBoard::mark($drv, $trip, ['kind' => 'board', 'bid' => $agt['id'], 't' => $T + 11]);
    check('...and another phone may not undo a scanned ticket', refusal(static fn() => CrewBoard::mark(['deviceId' => 5] + $drv, $trip, ['kind' => 'board_undo', 'bid' => $agt['id'], 't' => $T + 12])) !== '' && $on($agt['pax'][0]));
    check('the office list never undoes a scanned ticket', (CrewBoard::listUndo($who, null, $sid, $agt['pax'], (string) Database::scalar('SELECT boarded_at FROM booking_passengers WHERE id = :i', ['i' => $agt['pax'][0]], ''), true)['skipped'][$agt['pax'][0]] ?? '') === 'scanned' && $on($agt['pax'][0]));

    $clear($agt); Database::update('booking_passengers', ['no_show_at' => date('Y-m-d H:i:s')], 'booking_id = :b', ['b' => $non['id']]);
    $tap = ['kind' => 'board_list', 'pax' => array_merge($fam['pax'], $agt['pax'], $non['pax']), 'bids' => [], 't' => $T + 20];
    $r = CrewBoard::mark($drv, $trip, $tap);
    check('"all on board" from the phone: five marked, the no-show left out, nothing scanned', $r['state'] === 'boarded' && !empty($r['list']) && str_starts_with($r['name'], '5 ') && ($r['skipped'][$non['pax'][0]] ?? '') === 'noshow'
        && $left() === 0 && $tk($fam['id'])['scanned_at'] === null, json_encode($r));
    CrewBoard::mark($drv, $trip, ['kind' => 'board_undo', 'bid' => $agt['id'], 't' => $T + 21]);
    $r = CrewBoard::mark($drv, $trip, $tap);
    check('the same tap sent again after an undo is a repeat and marks nobody', $r['repeat'] === true && !$on($agt['pax'][0]), json_encode($r));
    Settings::set('board_list_on', '0', 'bool', 'booking', false); Settings::flush();
    check('switch off: the phone\'s "all on board" is refused', refusal(static fn() => CrewBoard::mark($drv, $trip, ['t' => $T + 22] + $tap)) !== '' && !$on($agt['pax'][0]));
    Settings::set('board_list_on', '1', 'bool', 'booking', false); Settings::flush();

    echo "\nC  the list the pages read\n";
    foreach ([$one, $two, $fam, $agt, $non] as $x) { $clear($x); }
    CrewBoard::listMark($who, null, $sid, $one['pax'], false);
    $flat = static function (array $m): array { $o = []; foreach ($m['groups'] as $g) { foreach ($g['pax'] as $p) { $o[$p['pax']] = $p; } } return $o; };
    $m1 = TripEvents::manifest($sid, $rid, true); $m2 = TripEvents::manifest($sid, $rid, true, ['office' => true]); $m3 = TripEvents::manifest($sid, $rid, false, ['seller' => $agentId]);
    [$p1, $p2, $p3] = [$flat($m1), $flat($m2), $flat($m3)];
    $id1 = $one['pax'][0];
    check('the driver\'s answer: passenger id and "listed", first name only, no code or time', $p1[$id1]['listed'] === true && $p1[$id1]['name'] === 'Bd' && !array_intersect(['fullName', 'pnr', 'boardedAt', 'stamp'], array_keys($p1[$id1])) && !isset($m1['groups'][0]['ts']), json_encode($p1[$id1]));
    check('the office\'s list: full name, code, time, and the pickup\'s hour', $p2[$id1]['fullName'] === 'Bd One Thapa' && $p2[$id1]['pnr'] === $one['pnr'] && preg_match('/^\d\d:\d\d$/', $p2[$id1]['boardedAt']) === 1 && ($m2['groups'][0]['ts'] ?? 0) > strtotime($today));
    check('one seller\'s list has only that seller\'s passengers', array_keys($p3) === $agt['pax'], json_encode(array_keys($p3)));
    check('the totals keys are the old ones', array_keys($m1['totals']) === ['booked', 'boarded', 'left', 'pending'] || !array_diff(['booked', 'boarded'], array_keys($m1['totals'])), json_encode($m1['totals']));
    check('no gender in any of them', !preg_match('/gender|female|"male|women|♀/i', (string) json_encode([$m1, $m2, $m3], JSON_UNESCAPED_UNICODE)));
    Database::update('tickets', ['scanned_at' => date('Y-m-d H:i:s'), 'scan_count' => 1], 'booking_id = :b', ['b' => $one['id']]);
    check('a scanned ticket is boarded, not "listed"', ($q = $flat(TripEvents::manifest($sid, $rid))[$id1])['boarded'] === true && $q['listed'] === false);

    echo "\nD  another bus, the bell, the call list\n";
    $mv = $sell('Bd Move Dangi', $D2); $mw = $sell('Bd Move Sahi', $D2);   // 10, 11
    $D3 = addDaysISO($today, 63);
    $to = Seats::schedule($rid, $D3); $madeSch[] = (int) $to['id'];
    $free = [];
    foreach (Seats::availabilityForSchedule((int) $to['id'])['available'] ?? [] as $s) { $free[] = is_array($s) ? (string) ($s['id'] ?? $s['seat'] ?? '') : (string) $s; }
    foreach ([$mv, $mw] as $x) { Database::update('booking_passengers', ['boarded_at' => '2026-12-25 05:06:07'], 'booking_id = :b', ['b' => $x['id']]); }
    Database::update('tickets', ['scanned_at' => '2026-12-25 05:06:07', 'scan_count' => 1], 'booking_id = :b', ['b' => $mw['id']]);
    $free2 = [];
    foreach (Seats::availabilityForSchedule($sid2)['available'] ?? [] as $s) { $free2[] = is_array($s) ? (string) ($s['id'] ?? $s['seat'] ?? '') : (string) $s; }
    $e = refusal(static fn() => Seats::transferSeat($sid2, (string) Database::scalar('SELECT seat_no FROM booking_passengers WHERE id = :i', ['i' => $mv['pax'][0]], ''), $free2[0], 'sleeper', (int) $staff['id'], 'test'));
    check('another seat on the same bus keeps the list mark', $e === '' && $on($mv['pax'][0]), $e);
    $e = refusal(static fn() => BookingService::rebookLeg($mv['id'], (int) $to['id'], [$free[0]], $D3, (int) $staff['id'], 'test', 'outbound', true));
    check('moved to another bus: the list mark does not travel along', $e === '' && !$on($mv['pax'][0]), $e);
    check('...the old time stays in the audit', Database::exists("SELECT 1 FROM audit_logs WHERE id > :s AND entity_id = :p AND old_value LIKE '%\"boarded_at\":\"2026-12-25 05:06:07\"%'", ['s' => $startAudit, 'p' => $mv['pnr']]));
    $e = refusal(static fn() => BookingService::rebookLeg($mw['id'], (int) $to['id'], [$free[6]], $D3, (int) $staff['id'], 'test', 'outbound', true));
    check('a scanned ticket is left as it was before', $e === '' && $on($mw['pax'][0]), $e);

    foreach ([$one, $two, $fam, $agt, $non] as $x) { $clear($x); }
    Database::update('schedules', ['dep_time_override' => '05:00:00', 'delay_minutes' => 0], 'id = :s', ['s' => $sid]);
    $put = static fn(array $x, string $stop, string $time): int => Database::update('booking_legs', ['boarding_stop' => $stop, 'boarding_time' => $time], 'id = :i', ['i' => $x['leg']]);
    foreach ([$one, $two, $agt] as $x) { $put($x, 'Bdville @ 05:00', '05:00:00'); }
    foreach ([$fam, $non] as $x) { $put($x, 'Bdnagar @ 09:00', '09:00:00'); }
    $bell = static function (string $hm, bool $store = false) use ($today, $sid): array {
        return array_values(array_filter(AdminAlerts::evaluate(['not_boarded' => ['on' => true, 'minutes' => 20]], $store, (int) strtotime("$today $hm")),
            static fn(array $a): bool => $a['type'] === 'not_boarded' && str_starts_with($a['key'], "board:$sid:")));
    };
    check('nobody marked anywhere: silent', $bell('05:30') === []);
    CrewBoard::listMark($who, null, $sid, $one['pax'], false);
    check('before the minutes are over: silent', $bell('05:15') === []);
    $x = $bell('05:30');
    check('first pickup, one of three marked: one bell that names the other two', count($x) === 1 && str_contains($x[0]['body'], 'Bd Two Rana') && str_contains($x[0]['body'], 'Bd Agent Shahi') && !str_contains($x[0]['body'], 'Bd One') && !str_contains($x[0]['body'], 'Family'), json_encode($x, JSON_UNESCAPED_UNICODE));
    check('...its link opens the boarding list and is a link the bell keeps', preg_match('~^/admin/[A-Za-z0-9_.\-/]+(\?[A-Za-z0-9_.\-=&%+]*)?$~', $x[0]['link'] ?? '') === 1 && str_contains($x[0]['link'], 'view=board'));
    CrewBoard::listMark($who, null, $sid, array_merge($two['pax'], $agt['pax']), true);
    check('that pickup complete, the later one not reached: silent', $bell('05:30') === []);
    CrewBoard::listMark($who, null, $sid, [$fam['pax'][0]], false);
    check('the later pickup rings by its own time', $bell('09:10') === [] && count($bell('09:25')) === 1);
    Database::update('booking_passengers', ['no_show_at' => date('Y-m-d H:i:s')], 'booking_id = :b', ['b' => $non['id']]);
    check('"did not come" is an answer, not a missing passenger', !str_contains((string) json_encode($bell('09:25')), 'Noshow'));
    Database::update('schedules', ['delay_minutes' => 60], 'id = :s', ['s' => $sid]);
    check('an hour late: the bell waits an hour', $bell('09:25') === [] && count($bell('10:25')) === 1);
    $cnt = static fn(): int => (int) Database::scalar('SELECT COUNT(*) FROM notifications WHERE link LIKE :l', ['l' => '%sid=' . $sid . '&%'], 0);
    $bell('10:25', true); $c1 = $cnt(); $bell('10:30', true);
    check('stored once, the second run adds none', $c1 === 1 && $cnt() === 1, $c1 . ' ' . $cnt());
    Database::update('schedules', ['delay_minutes' => 0], 'id = :s', ['s' => $sid]);

    $task = static function (array $bks) use ($sid, $rid, $today): array {
        $now = date('Y-m-d H:i:s');
        $id = (int) Database::insert('pickup_call_tasks', ['schedule_id' => $sid, 'route_id' => $rid, 'travel_date' => $today, 'stop_key' => 'bd' . random_int(1, 999999), 'stop_name' => 'Bdville', 'owner_key' => 'bdtest',
            'booking_ids' => json_encode($bks), 'due_at' => $now, 'created_at' => $now, 'updated_at' => $now]);
        return (array) Database::fetch('SELECT * FROM pickup_call_tasks WHERE id = :i', ['i' => $id]);
    };
    $tA = $task([$one['id'], $two['id'], $agt['id']]);
    check('the call list closes when all its bookings are list-marked', PickupCalls::closeIfDone($tA));
    check('known: one member of a party on board counts the booking as answered', PickupCalls::progress($task([$fam['id']]))['left'] === 0);

    echo "\nE  over HTTP\n";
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
            curl_setopt_array($ch, [CURLOPT_RETURNTRANSFER => true, CURLOPT_FOLLOWLOCATION => false, CURLOPT_COOKIEJAR => $jar, CURLOPT_COOKIEFILE => $jar, CURLOPT_TIMEOUT => 60]);
            if ($form !== null) { curl_setopt($ch, CURLOPT_POST, true); curl_setopt($ch, CURLOPT_POSTFIELDS, http_build_query($form)); }
            $body = (string) curl_exec($ch); $code = (int) curl_getinfo($ch, CURLINFO_HTTP_CODE);
            curl_close($ch);
            return ['code' => $code, 'body' => $body, 'j' => json_decode($body, true)];
        };
        $csrf = static fn(string $h): string => preg_match('/"csrfName":"[^"]+","csrf":"([^"]+)"/', $h, $m) === 1 ? $m[1] : (preg_match('/<meta name="csrf-token" content="([^"]+)"/', $h, $m) === 1 ? html_entity_decode($m[1])
            : (preg_match('/name="' . preg_quote(CSRF_TOKEN_NAME, '/') . '"\s+value="([^"]+)"/', $h, $m) === 1 ? $m[1] : ''));
        $ids = [];
        foreach (['bd2_boss' => 'superadmin', 'bd2_books' => 'accountant', 'bd2_agent' => 'agent'] as $u => $role) {
            $pw = 'Bd2!' . bin2hex(random_bytes(6));
            $ids[$u] = (int) Database::insert('admins', ['username' => $u, 'password_hash' => password_hash($pw, PASSWORD_DEFAULT), 'full_name' => 'Bd ' . $role, 'role' => $role, 'permissions' => '[]', 'is_active' => 1, 'must_change_pw' => 0]);
            QuickUnlock::set($ids[$u], 'pin', '615273');
            try { Database::run("DELETE FROM rate_limits WHERE identifier IN ('127.0.0.1', '::1')"); } catch (Throwable $e) {}
            $l = $http($u, '/admin/login.php?classic=1&other=1');
            $http($u, '/admin/login.php', [CSRF_TOKEN_NAME => $csrf($l['body']), 'classic' => '1', 'username' => $u, 'password' => $pw]);
        }
        foreach ([$one, $two, $fam, $agt, $non] as $x) { $clear($x); }
        Database::update('bookings', ['sold_by_admin_id' => $ids['bd2_agent']], 'id = :b', ['b' => $agt['id']]);
        Database::update('bookings', ['contact_country_code' => '977'], 'id = :b', ['b' => $one['id']]);
        $url = '/admin/manifest.php?view=board&sid=' . $sid;
        $pg = $http('bd2_boss', $url); $b = $pg['body'];
        check('the page opens by its bus alone', $pg['code'] === 200 && str_contains($b, 'id="blIn"') && str_contains($b, 'Bd One Thapa') && !preg_match('/(Warning|Notice|Fatal error|Deprecated)<\/b>:/', $b), (string) $pg['code']);
        check('one group a pickup, with its hour and count', str_contains($b, '· 05:00 · 0/3') && str_contains($b, '· 09:00 · 0/5'), implode(' | ', preg_match_all('~<h2>.*?</h2>~s', $b, $h2) ? $h2[0] : []));
        check('...and "all here" for both', substr_count($b, 'data-act="all"') === 2 && str_contains($b, 'बाँकी 3 जना सबै चढे'));
        check('the due cash is on the row', str_contains($b, 'बाँकी · Due') && str_contains($b, 'data-due='));
        check('the call links carry the country stamped at the sale', str_contains($b, 'href="tel:+977' . BD_PHONE . '01"') && !preg_match('~tel:\+?' . BD_PHONE . '\d\d"~', $b));
        $box = $http('bd2_boss', $url . '&part=1');
        check('part=1 is the list only', $box['code'] === 200 && str_starts_with($box['body'], '<div id="blIn"') && !str_contains($box['body'], '<html') && !str_contains($box['body'], '<script'));
        check('no gender word or sign in the list', !preg_match('/gender|female|male\b|women|महिला|पुरुष|♀|♂/ui', $box['body']));
        check('?desk= hides nobody', substr_count($http('bd2_boss', $url . '&part=1&desk=C9')['body'], 'class="bl-r') === substr_count($box['body'], 'class="bl-r') && substr_count($box['body'], 'class="bl-r') === 10, (string) substr_count($box['body'], 'class="bl-r'));
        check('a passenger not confirmed has no button', (bool) preg_match('~data-p="' . $pen['pax'][0] . '".*?पक्का भएको छैन.*?</section>|data-p="' . $pen['pax'][0] . '"~s', $box['body']) && !preg_match('~data-p="' . $pen['pax'][0] . '"(?:(?!data-p=).)*data-act="one"~s', $box['body']));

        $ck = $csrf($b); $post = static fn(string $u, string $k, array $f): array => $http($u, '/admin/manifest.php', [CSRF_TOKEN_NAME => $k, 'sid' => $sid] + $f);
        $r = $post('bd2_boss', 'wrong', ['mf_action' => 'board', 'pax' => $id1]);
        check('no CSRF token: a JSON refusal, nothing saved', ($r['j']['ok'] ?? null) === false && !$on($id1), $r['code'] . ' ' . substr($r['body'], 0, 120));
        $r = $post('bd2_boss', $ck, ['mf_action' => 'board', 'pax' => implode(',', array_merge($one['pax'], $two['pax'], $pen['pax'])), 'all' => 1]);
        check('the tap saves and says who was left out', ($r['j']['ok'] ?? false) === true && $r['j']['done'] === array_merge($one['pax'], $two['pax']) && ($r['j']['skipped'][$pen['pax'][0]] ?? '') === 'pending' && $on($id1), $r['body']);
        check('...in the clerk\'s name', Database::exists("SELECT 1 FROM audit_logs WHERE id > :s AND action = 'ticket.board_list' AND detail LIKE '%Bd superadmin (admin #" . $ids['bd2_boss'] . ", boarding list)%'", ['s' => $startAudit]));
        $b2 = $http('bd2_boss', $url . '&part=1')['body'];
        check('the list shows it: time, undo, still due', str_contains($b2, '✓ चढे ' . date('H:', strtotime($r['j']['stamp']))) && substr_count($b2, 'data-act="undo"') === 2 && str_contains($b2, 'data-stamp="' . $r['j']['stamp'] . '"') && str_contains($b2, 'बाँकी · Due'));
        $r = $post('bd2_boss', $ck, ['mf_action' => 'board_undo', 'pax' => $id1, 'stamp' => $r['j']['stamp']]);
        check('undo', ($r['j']['done'] ?? null) === [$id1] && !$on($id1), $r['body']);

        $pa = $http('bd2_agent', $url);
        check('an agent sees own passengers only', $pa['code'] === 200 && str_contains($pa['body'], 'Bd Agent Shahi') && !str_contains($pa['body'], 'Bd One Thapa'), $pa['code'] . ' ' . substr(strip_tags($pa['body']), 0, 160));
        $r = $post('bd2_agent', $csrf($pa['body']), ['mf_action' => 'board', 'pax' => $id1 . ',' . $agt['pax'][0]]);
        check('...and marks own only', ($r['j']['done'] ?? null) === $agt['pax'] && ($r['j']['skipped'][$id1] ?? '') === 'not_here' && !$on($id1), $r['body']);
        $pc = $http('bd2_books', $url);
        check('an accountant sees the list without a mark button', $pc['code'] === 200 && str_contains($pc['body'], 'Bd One Thapa') && !preg_match('/data-act="(one|all|undo)"/', (string) strstr($pc['body'], '<script', true) . $http('bd2_books', $url . '&part=1')['body']), (string) $pc['code']);
        $r = $post('bd2_books', $csrf($pc['body']), ['mf_action' => 'board', 'pax' => $id1]);
        check('...and may not mark', ($r['j']['ok'] ?? null) === false && !$on($id1), $r['code'] . ' ' . substr($r['body'], 0, 120));
        Settings::set('board_list_on', '0', 'bool', 'booking', false); Settings::flush();
        $r = $post('bd2_boss', $ck, ['mf_action' => 'board', 'pax' => $id1]);
        $b3 = $http('bd2_boss', $url . '&part=1')['body'];
        check('switch off: refused, and only the list and the call buttons stay', ($r['j']['ok'] ?? null) === false && !$on($id1) && !preg_match('/data-act="(one|all|undo)"/', $b3) && str_contains($b3, 'href="tel:'));
        Settings::set('board_list_on', '1', 'bool', 'booking', false); Settings::flush();
        check('another day: a list without buttons', !preg_match('/data-act="(one|all)"/', $http('bd2_boss', '/admin/manifest.php?view=board&part=1&sid=' . $sid2)['body']));

        $mf = $http('bd2_boss', '/admin/manifest.php?sid=' . $sid . '&date=' . $today)['body'];
        check('the normal chalani links to it', substr_count($mf, 'view=board&amp;sid=' . $sid) >= 2);
        check('...and its call and WhatsApp links are right numbers', str_contains($mf, 'href="tel:+977' . BD_PHONE . '01"') && str_contains($mf, 'https://wa.me/977' . BD_PHONE . '01') && !str_contains($mf, 'tel:+' . BD_PHONE));
        $tP = $task([$one['id']]);
        check('the pickup-call page has the way in', str_contains($http('bd2_boss', '/admin/pickup-calls.php?t=' . (int) $tP['id'])['body'], 'view=board&amp;sid=' . $sid));
        check('...not for a login that may not scan', !str_contains($http('bd2_books', '/admin/pickup-calls.php?t=' . (int) $tP['id'])['body'], 'view=board'));
        foreach (['bus-control.php?date=' . $today, 'trip-dashboard.php?date=' . $today . '&sid=' . $sid] as $p) {
            $x = $http('bd2_boss', '/admin/' . $p);
            check("link on $p", $x['code'] === 200 && str_contains($x['body'], 'view=board&amp;sid='), (string) $x['code']);
        }
        $x = $http('bd2_agent', '/admin/agent-passengers.php?date=' . $today);
        check('link on the agent\'s own passenger page', str_contains($x['body'], 'view=board&amp;sid=' . $sid), (string) $x['code']);

        /* the page's own script: ES5, and what the two important messages are built from */
        preg_match_all('~<script>(.*?)</script>~s', $b, $js);
        $own = implode("\n", array_filter($js[1], static fn(string $s): bool => str_contains($s, "getElementById('blBox')")));
        check('the page script is there and is old-browser JS', $own !== '' && !preg_match('/=>|\b(let|const)\s|`/', $own));
        foreach (BD_USERS as $u) { @unlink(sys_get_temp_dir() . "/shg_{$u}_" . getmypid() . '.txt'); }
    }

    echo "\nF  the driver page\n";
    $drvSrc = str_replace("\r\n", "\n", (string) file_get_contents($root . '/driver/index.php'));
    $fn = static fn(string $name): string => preg_match('/\n  function ' . $name . '\(.*?\n  }\n/s', $drvSrc, $m) === 1 ? $m[0] : '';
    $code = $fn('bookingOf') . $fn('allBtn') . $fn('isBoard') . $fn('brdPending');
    check('the new functions are old-browser JS', $code !== '' && !preg_match('/=>|\b(let|const)\s|`/', $code));
    $tmp = tempnam(sys_get_temp_dir(), 'bdjs'); rename($tmp, $tmp . '.js'); $tmp .= '.js';
    file_put_contents($tmp, <<<'JS'
var Q=[],S={trip:{tripId:7},info:{boardList:true}},made=[],sent=null,sheetBox;
function el(t,x){return {t:t,text:x||'',kids:[],on:{},appendChild:function(k){this.kids.push(k);},addEventListener:function(n,f){this.on[n]=f;}};}
function evQ(){return Q;} function armed(){return true;} function hideSheet(){} function mark(k,x){sent={kind:k,x:x};}
function sheet(t,f){sheetBox=el('div');sheetBox.title=t;f(sheetBox);}
JS
    . $code . <<<'JS'
var g={stop:'Bd',pax:[
 {bid:1,pax:11,name:'A',seat:'A1'},{bid:2,pax:21,name:'B',seat:'A2',pay:{due:500,dueLabel:'₹500'}},{bid:2,pax:22,name:'B2',seat:'A3',pay:null},
 {bid:3,pax:31,name:'C',seat:'A4',boarded:true,listed:true},{bid:3,pax:32,name:'C2',seat:'A5'},{bid:4,pax:41,name:'D',seat:'A6',noShow:true},
 {bid:5,pax:51,name:'E',seat:'B1',pending:true},{bid:6,pax:61,name:'F',seat:'B2'}]};
Q=[{kind:'board',bid:6,tripId:7}];
var box=el('div'),out={};
allBtn(box,g,{}); out.shown=box.kids.length; if(box.kids[0]){box.kids[0].on.click(); out.label=box.kids[0].text; out.sheet=sheetBox.kids.map(function(k){return k.text;}); sheetBox.kids[sheetBox.kids.length-1].on.click();} out.sent=sent;
Q=[{kind:'board_list',bids:[1,3],tripId:7}]; out.pend=[brdPending(1),brdPending(2)];
var b2=el('div'); allBtn(b2,g,{}); out.after=b2.kids.length;
Q=[]; S.info.boardList=false; var b3=el('div'); allBtn(b3,g,{}); out.off=b3.kids.length;
out.fam=bookingOf({groups:[g]},2);
console.log(JSON.stringify(out));
JS);
    $o = json_decode((string) shell_exec('node ' . escapeshellarg($tmp)), true); @unlink($tmp);
    if (!is_array($o)) { check('node runs the driver functions', false, 'node missing or a script error'); $o = []; }
    check('"all on board" sends who is left: not the payer, the no-show, the pending or one already tapped', ($o['sent'] ?? null) === ['kind' => 'board_list', 'x' => ['pax' => [11, 32], 'bids' => [1, 3]]], json_encode($o));
    check('...says how many and that two still owe', str_contains($o['label'] ?? '', '2 जना सबै चढे') && str_contains(implode(' ', $o['sheet'] ?? []), '2 still owe'));
    check('...queued: shown as tapped, and no second button', ($o['pend'] ?? null) === ['board', ''] && ($o['after'] ?? 1) === 0);
    check('...no button when the server says off', ($o['off'] ?? 1) === 0);
    check('a party\'s dues are found from any of its rows', ($o['fam']['due'] ?? 0) === 500 && ($o['fam']['left'] ?? 0) === 2);
} catch (Throwable $e) {
    check('no crash', false, get_class($e) . ' ' . $e->getMessage() . ' @ ' . basename($e->getFile()) . ':' . $e->getLine());
}

echo "\n$pass passed, $fail failed\n";
exit($fail === 0 ? 0 : 1);
