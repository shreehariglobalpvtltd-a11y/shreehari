<?php
/**
 * =====================================================================
 *  pay1-expire-points-test.php — loyalty points come back when an unpaid
 *  booking expires (pay1, 30 Nov 2026; plan step 10, the precondition of
 *  the checkout booking first).
 *
 *   A  a pending booking that redeemed 50 points expires through
 *      HoldRelease::expireStale -> the 50 points come back once (ledger
 *      "Refund of points <PNR>", balance restored, lifetime_points - and
 *      so the tier - unchanged)
 *   B  a second sweep, and a direct second refundPointsOnExpire, post
 *      nothing more (the reconciler is idempotent)
 *   C  a booking with no points: nothing posted; refundPointsOnExpire on a
 *      booking that is NOT expired: nothing posted
 *   D  the coupon release is still there, the refund sits beside it in its
 *      own try/catch (an error never stops the expiry)
 *
 *    php -c .claude/php-dev.ini tests/pay1-expire-points-test.php
 *  Rows: PNR SHG-2099-662xx, phone 9000066201; removed at the end.
 * =====================================================================
 */
declare(strict_types=1);
if (PHP_SAPI !== 'cli') { http_response_code(403); exit('CLI only.'); }

define('SHG_APP', true);
require_once dirname(__DIR__) . '/includes/bootstrap.php';
if (!defined('DB_NAME') || DB_NAME !== 'shari_test') { echo "  SKIP  not shari_test\n"; exit(0); }
require_once INCLUDE_PATH . '/booking.php';
require_once INCLUDE_PATH . '/seats.php';
require_once INCLUDE_PATH . '/holdrelease.php';

$pass = 0; $fail = 0;
function check(string $l, bool $ok, string $extra = ''): void {
    global $pass, $fail;
    if ($ok) { $pass++; echo "  PASS  $l\n"; } else { $fail++; echo "  FAIL  $l" . ($extra !== '' ? ' — ' . $extra : '') . "\n"; }
}

$bids = []; $uid = 0;
$cleanup = static function () use (&$bids, &$uid): void {
    foreach ($bids as $b) {
        foreach (['loyalty_transactions', 'payments', 'notifications', 'booking_seats'] as $t) {
            try { Database::run("DELETE FROM $t WHERE booking_id = :b", ['b' => $b]); } catch (Throwable $e) {}
        }
        Database::delete('bookings', 'id = :i', ['i' => $b]);
    }
    $bids = [];
    if ($uid > 0) {
        try { Database::run('DELETE FROM loyalty_transactions WHERE user_id = :u', ['u' => $uid]); } catch (Throwable $e) {}
        Database::delete('users', 'id = :i', ['i' => $uid]);
        $uid = 0;
    }
    try { Database::run("DELETE FROM users WHERE phone = '9000066201'"); } catch (Throwable $e) {}
};
foreach (Database::fetchAll("SELECT id FROM bookings WHERE pnr LIKE 'SHG-2099-662%'") as $r) { $bids[] = (int) $r['id']; }
$cleanup();

try {
    $uid = (int) Database::insert('users', ['phone' => '9000066201', 'full_name' => 'Pay1 Points', 'loyalty_points' => 50, 'lifetime_points' => 300]);
    $mk = static function (string $tail, int $points, string $status = 'pending') use (&$bids, $uid): array {
        $id = (int) Database::insert('bookings', ['pnr' => 'SHG-2099-662' . $tail, 'contact_phone' => '9000066201', 'contact_country_code' => '91',
            'status' => $status, 'total_amount' => 2200, 'source' => 'web', 'user_id' => $uid, 'points_used' => $points,
            'expires_at' => date('Y-m-d H:i:s', time() - 120)]);
        $bids[] = $id;
        if ($points > 0) {
            Database::insert('loyalty_transactions', ['user_id' => $uid, 'booking_id' => $id, 'points' => -$points, 'balance_after' => 50,
                'reason' => 'Redeemed at checkout SHG-2099-662' . $tail]);
        }
        return Database::fetch('SELECT * FROM bookings WHERE id = :i', ['i' => $id]) ?? [];
    };
    $bal = static fn(): int => (int) Database::scalar('SELECT loyalty_points FROM users WHERE id = :u', ['u' => $uid], 0);
    $net = static fn(int $b): int => (int) Database::scalar("SELECT COALESCE(SUM(points), 0) FROM loyalty_transactions WHERE booking_id = :b", ['b' => $b], 0);
    $rows = static fn(int $b): int => (int) Database::scalar('SELECT COUNT(*) FROM loyalty_transactions WHERE booking_id = :b', ['b' => $b], 0);

    echo "\n-- A. an expiring booking gives its points back --\n";
    $a = $mk('01', 50);
    $out = HoldRelease::expireStale(10, [(int) $a['id']]);
    $st = (string) Database::scalar('SELECT status FROM bookings WHERE id = :i', ['i' => (int) $a['id']], '');
    check('A the sweep expired it', $st === 'expired' && in_array('SHG-2099-66201', $out['pnrs'], true), json_encode($out));
    check('A the 50 points are back on the balance (50 -> 100)', $bal() === 100, (string) $bal());
    $life = (int) Database::scalar('SELECT lifetime_points FROM users WHERE id = :u', ['u' => $uid], 0);
    check('A points given back are not points earned: lifetime stays 300 (no tier climb from redeem-then-expire)', $life === 300, (string) $life);
    check('A the ledger nets to 0 for the booking, with a "Refund of points SHG-2099-66201" row',
        $net((int) $a['id']) === 0 && Database::exists("SELECT 1 FROM loyalty_transactions WHERE booking_id = :b AND points = 50 AND reason = 'Refund of points SHG-2099-66201'", ['b' => (int) $a['id']]));

    echo "\n-- B. never twice --\n";
    $n = $rows((int) $a['id']);
    $out2 = HoldRelease::expireStale(10, [(int) $a['id']]);
    BookingService::refundPointsOnExpire((int) $a['id']);
    check('B a second sweep and a direct second call post nothing', $out2['expired'] === 0 && $rows((int) $a['id']) === $n && $bal() === 100, $rows((int) $a['id']) . ' ' . $bal());

    echo "\n-- C. nothing to give back --\n";
    $c = $mk('02', 0);
    HoldRelease::expireStale(10, [(int) $c['id']]);
    check('C a booking with no points: expired, no ledger row', (string) Database::scalar('SELECT status FROM bookings WHERE id = :i', ['i' => (int) $c['id']], '') === 'expired' && $rows((int) $c['id']) === 0);
    $p = $mk('03', 40, 'confirmed');
    BookingService::refundPointsOnExpire((int) $p['id']);
    check('C refundPointsOnExpire on a booking that is not expired: nothing posted', $rows((int) $p['id']) === 1 && $net((int) $p['id']) === -40);

    echo "\n-- D. the sweep's code --\n";
    $src = (string) file_get_contents(INCLUDE_PATH . '/holdrelease.php');
    $iC = strpos($src, 'BookingService::releaseCoupon((int) $b[\'id\']);');
    $iP = strpos($src, 'BookingService::refundPointsOnExpire((int) $b[\'id\']);');
    check('D the refund follows releaseCoupon inside the expiry transaction, in its own try/catch', $iC !== false && $iP !== false && $iP > $iC
        && preg_match('/try \{\s*BookingService::refundPointsOnExpire/', $src) === 1 && strpos($src, 'return true;', $iP) < strpos($src, '});', $iP));
} catch (Throwable $e) {
    check('suite ran: ' . $e->getMessage() . ' @' . basename($e->getFile()) . ':' . $e->getLine(), false);
} finally {
    $cleanup();
}

echo "\n  $pass passed, $fail failed\n";
exit($fail > 0 ? 1 : 0);
