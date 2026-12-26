<?php
/** app1226 (26 Dec 2026): the "choose my own seat" form (SmartBook) takes the advance too - the passenger's Online sale only. */
declare(strict_types=1);
require __DIR__ . '/../includes/bootstrap.php';
foreach (['smartbook', 'advancepay', 'quickticket'] as $f) { require_once INCLUDE_PATH . '/' . $f . '.php'; }
$pass = 0; $fail = 0;
function check(string $n, bool $ok, string $x = ''): void { global $pass, $fail; $ok ? $pass++ : $fail++; echo ($ok ? '  ok   ' : '  FAIL ') . $n . ($ok || $x === '' ? '' : ' - ' . $x) . "\n"; }
$keep = []; foreach (['advance_pay_on' => '1', 'advance_pay_min' => '500'] as $k => $v) {
    $keep[$k] = Database::fetch('SELECT * FROM settings WHERE skey = :k', ['k' => $k]);
    Settings::set($k, $v, $k === 'advance_pay_on' ? 'bool' : 'int', 'payment');
}
Settings::flush();
$ids = [];
$in = static fn(string $dir, string $ph, array $x = []): array => ['direction' => $dir, 'date' => addDaysISO(todayISO(), 9), 'point' => '', 'pax' => [['gender' => 'M', 'band' => 'adult', 'name' => '']],
    'type' => 'sharing', 'phone' => $ph, 'name' => 'Seatform Advance', 'country' => 'IN'] + $x;
$book = static function (array $i, string $pay = 'online') use (&$ids): array {
    $r = SmartBook::book($i, $pay, 'customer', null, bin2hex(random_bytes(12)));
    $ids[] = (int) $r['bookingId'];
    return $r;
};
$row = static fn(int $id): array => Database::fetch('SELECT * FROM bookings WHERE id = :i', ['i' => $id]) ?? [];
$asked = static fn(int $id): float => (float) Database::scalar('SELECT amount FROM payments WHERE booking_id = :i ORDER BY id DESC LIMIT 1', ['i' => $id], 0);
try {
    $r = $book($in('toNepal', '9000012271', ['advance' => '500'])); $b = $row((int) $r['bookingId']);
    check('₹500 asked: the booking waits for ₹500, the fare stays whole', (float) $b['advance_amount'] === 500.0 && $asked((int) $b['id']) === 500.0 && (float) $b['total_amount'] > 500, json_encode([$b['advance_amount'] ?? null, $asked((int) $b['id'])]));
    $r = $book($in('toNepal', '9000012272')); $b = $row((int) $r['bookingId']);
    check('no choice sent (an old page): the whole fare, as before', (float) ($b['advance_amount'] ?? 0) === 0.0 && $asked((int) $b['id']) === (float) $b['total_amount']);
    $no = static function (array $i) use ($book): string { try { $book($i); return ''; } catch (RuntimeException $e) { return $e->getMessage(); } };
    check('below the smallest advance is refused', str_contains($no($in('toNepal', '9000012273', ['advance' => '100'])), '500'));
    check('Nepal to India: refused, never charged in full quietly', $no($in('toIndia', '9000012274', ['advance' => '500'])) !== '');
    check('a Nepal number: refused', $no(['country' => 'NP', 'phone' => '9800012275'] + $in('toNepal', '9800012275', ['advance' => '500'])) === QuickTicket::ADV_ONLY);
    $js = (string) file_get_contents(__DIR__ . '/../assets/js/27-smartbook.js');
    check('the form sends it for the passenger\'s Online sale only', str_contains($js, "if (pay === 'online' && advAsk()) body.advance") && str_contains($js, 'return !STAFF && advMin() > 0'));
} catch (Throwable $e) { $fail++; echo '  ERROR ' . $e->getMessage() . ' ' . basename($e->getFile()) . ':' . $e->getLine() . "\n"; }
finally {
    foreach ($ids as $i) {
        foreach (['payments', 'booking_seats', 'booking_passengers', 'booking_legs', 'smartbook_requests', 'tickets'] as $t) {
            try { Database::run("DELETE FROM $t WHERE booking_id = :b", ['b' => $i]); } catch (Throwable) {}
        }
        try { Database::run('DELETE FROM bookings WHERE id = :b', ['b' => $i]); } catch (Throwable) {}
    }
    foreach ($keep as $k => $o) {
        if ($o === null) { Database::run('DELETE FROM settings WHERE skey = :k', ['k' => $k]); }
        else { Database::run('UPDATE settings SET svalue = :v WHERE skey = :k', ['v' => $o['svalue'], 'k' => $k]); }
    }
}
echo ($fail === 0 ? 'PASS' : 'FAILED') . ": $pass passed, $fail failed\n";
exit($fail === 0 ? 0 : 1);
