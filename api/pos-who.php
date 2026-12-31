<?php
/**
 * GET /api/pos-who.php?phone= - who travelled with this number before (pe1, 28 Dec 2026): name, gender and pickup of the last
 * ticket, so the counter does not type them again. Selling staff only; an agent finds only the passengers they sold to.
 */
declare(strict_types=1);
require_once __DIR__ . '/_init.php';
require_once INCLUDE_PATH . '/boarding.php';
try {
    header('Cache-Control: no-store');
    $staff = Auth::staffActive();
    if ($staff === null || !Auth::isSellingStaff() || !Auth::can('bookings.view')) {
        Response::error('लगइन गर्नुहोस् · Sign in', 401);
    }
    Security::requireRateLimit('pos_who', 'admin:' . (int) $staff['id'], 90, 300);
    $p = substr((string) preg_replace('/\D/', '', (string) ($_GET['phone'] ?? '')), -10);
    if (strlen($p) !== 10) {
        Response::error('नम्बर १० अंकको हुनुपर्छ', 422);
    }
    $scope = Auth::bookingScopeAdminId();
    $par   = ['a' => $p, 'b' => '91' . $p, 'c' => '977' . $p, 'd' => '+91' . $p, 'e' => '+977' . $p] + ($scope !== null ? ['s' => $scope] : []);
    $deskW = CounterDesk::andMine('b', $par);   // own1
    $r = Database::fetch(
        "SELECT b.id, bp.full_name, bp.gender, l.boarding_stop FROM bookings b
           JOIN booking_passengers bp ON bp.booking_id = b.id JOIN booking_legs l ON l.booking_id = b.id
          WHERE b.contact_phone IN (:a, :b, :c, :d, :e) AND b.status IN ('confirmed','completed')" . ($scope !== null ? ' AND b.sold_by_admin_id = :s' : '') . $deskW . '
          ORDER BY b.id DESC, bp.is_primary DESC, bp.id LIMIT 1', $par);
    Response::success(['who' => $r === null ? null : ['name' => (string) $r['full_name'], 'gender' => (string) $r['gender'], 'stop' => (string) Boarding::stopDisplay((string) $r['boarding_stop'])['name']]]);
} catch (Throwable $e) {
    Response::serverError($e);
}
