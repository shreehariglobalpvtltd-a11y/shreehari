<?php
/**
 * pos2-offline-pos-test.php - the ticket POS (/pos/, 26 Dec 2026): what the server answers a bill that was
 * written with no internet. Real sales through QuickTicket::sell on a far date, cleaned up afterwards.
 *
 *   - the berth is named exactly as the ticket names it (Seats::displayLabel), not as it is stored
 *   - `part` = the cash is an advance: the ticket keeps a balance, and it is not a "mismatch" for the office
 *   - without `part` a smaller cash stays a mismatch for the office
 *   - the page, its worker and the setup answer stay what the Windows app expects
 */
declare(strict_types=1);
if (PHP_SAPI !== 'cli') { http_response_code(403); exit('CLI only.'); }
require_once dirname(__DIR__) . '/includes/bootstrap.php';
foreach (['fare', 'seats', 'qr', 'pdf', 'ticket', 'booking', 'notify', 'offlinequeue', 'advancepay'] as $f) { require_once INCLUDE_PATH . '/' . $f . '.php'; }

$PASS = 0; $FAIL = 0;
function check(string $l, bool $ok, string $x = ''): void { global $PASS, $FAIL; $ok ? $PASS++ : $FAIL++; echo '  ' . ($ok ? 'PASS' : 'FAIL') . "  $l" . (!$ok && $x !== '' ? " - $x" : '') . "\n"; }
function u4(): string { $d = random_bytes(16); $d[6] = chr((ord($d[6]) & 0x0f) | 0x40); $d[8] = chr((ord($d[8]) & 0x3f) | 0x80); return vsprintf('%s%s-%s-%s-%s-%s%s%s', str_split(bin2hex($d), 4)); }
const P2_DATE = '2099-11-24';
const P2_PHONE = '90000044';

$root = dirname(__DIR__);
$html = (string) file_get_contents($root . '/pos/index.html'); $sw = (string) file_get_contents($root . '/pos/sw.js');
preg_match_all('#(?:src|href)="(/(?:pos|assets)/[^"]+)"#', $html, $m);
foreach ($m[1] as $u) { check("the worker keeps $u for a phone with no internet", str_contains($sw, "'$u'")); check("$u exists", is_file($root . strtok($u, '?'))); }
check('the POS page never names a berth by itself', !str_contains((string) file_get_contents($root . '/pos/pos.js'), 'fromCharCode(65') && !str_contains((string) file_get_contents($root . '/offline-desk.html'), 'fromCharCode(65'));

$A = Database::fetch("SELECT * FROM admins WHERE is_active = 1 ORDER BY (role = 'superadmin') DESC, id LIMIT 1");
$made = []; $old = Settings::getBool('advance_desk_on', false);
$clean = static function () use (&$made): void {
    foreach ($made as $u) { Database::delete('offline_requests', 'uuid = :u', ['u' => $u]); }
    foreach (Database::fetchAll("SELECT id FROM bookings WHERE contact_phone LIKE '" . P2_PHONE . "%'") as $b) {
        try { Seats::releaseBooking((int) $b['id']); } catch (Throwable $e) {}
        Database::delete('agent_ledger', 'booking_id = :b', ['b' => (int) $b['id']]); Database::delete('bookings', 'id = :b', ['b' => (int) $b['id']]);
    }
    foreach (Database::fetchAll('SELECT id FROM schedules WHERE travel_date = :d', ['d' => P2_DATE]) as $s) { Database::delete('seat_locks', 'schedule_id = :s', ['s' => (int) $s['id']]); }
    Database::delete('schedules', 'travel_date = :d', ['d' => P2_DATE]);
};
$sell = static function (array $x) use (&$made, $A): array { $u = u4(); $made[] = $u; return OfflineQueue::sync($x + ['uuid' => $u, 'name' => 'POS TEST', 'country' => 'IN', 'gender' => 'Male', 'seats' => 1, 'direction' => 'toNepal', 'date' => P2_DATE, 'boarding' => 'Surat', 'pay' => 'cash', 'takenAt' => date('c')], $A); };
try {
    $clean(); Settings::set('advance_desk_on', '1', 'bool'); Settings::flush();
    $r = $sell(['phone' => P2_PHONE . '01', 'cash' => 1000, 'part' => 1, 'seats' => 2]);
    check('a part-paid bill gets its seats', $r['status'] === 'ticketed' && count($r['seats']) === 2, (string) $r['reason']);
    $b = BookingService::findByPnr((string) $r['pnr']) ?? [];
    $leg = Database::fetch('SELECT schedule_id FROM booking_legs WHERE booking_id = :b', ['b' => (int) ($b['id'] ?? 0)]) ?? [];
    $want = array_map(static fn(string $s): string => Seats::displayLabel($s, Seats::coachForSchedule((int) $leg['schedule_id']), 'sharing'), $r['seats']);
    check('the berth names are the ticket\'s: ' . implode(' ', $r['labels']), $r['labels'] === $want && $want !== []);
    check('1000 is an advance, the rest is still to pay', (float) ($b['advance_amount'] ?? 0) === 1000.0 && AdvancePay::verified((int) $b['id']) === 1000.0);
    $ids = static fn(): array => array_column(OfflineQueue::needingAttention(null, 300), 'uuid');
    check('the office is not asked about an advance', !in_array($r['uuid'], $ids(), true));
    $again = OfflineQueue::sync(['uuid' => $r['uuid']], $A);
    check('sent again: the same ticket, no second one', $again['repeat'] && $again['pnr'] === $r['pnr'] && $again['labels'] === $r['labels']);
    $r2 = $sell(['phone' => P2_PHONE . '02', 'cash' => 500]);
    check('less cash without `part` stays on the office list', $r2['status'] === 'ticketed' && in_array($r2['uuid'], $ids(), true), (string) $r2['reason']);
    Settings::set('advance_desk_on', '0', 'bool'); Settings::flush();
    $r3 = $sell(['phone' => P2_PHONE . '03', 'cash' => 500, 'part' => 1]);
    check('advance switched off: refused with the reason, never sold as PAID', $r3['status'] === 'failed' && $r3['pnr'] === null && $r3['reason'] !== null);
} catch (Throwable $e) { check('no error', false, $e->getMessage()); }
finally { $clean(); Settings::set('advance_desk_on', $old ? '1' : '0', 'bool'); }
echo "\n$PASS passed, $FAIL failed\n";
exit($FAIL === 0 ? 0 : 1);
