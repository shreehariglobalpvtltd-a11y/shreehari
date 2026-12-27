<?php
/** /api/pos-design.php - the paper ticket's design (pe1, 28 Dec 2026; includes/slipdesign.php). Superadmin / manager. GET = saved; POST {design, save?} = its preview, saved only with save:1. */
declare(strict_types=1);
require_once __DIR__ . '/_init.php';
require_once INCLUDE_PATH . '/slipdesign.php';
try {
    header('Cache-Control: no-store');
    $staff = Auth::staffActive();
    if ($staff === null || !in_array((string) $staff['role'], ['superadmin', 'manager'], true)) {
        Response::error('यो अफिसले मात्र फेर्न सक्छ · Office only', 403);
    }
    Security::requireRateLimit('pos_design', 'admin:' . (int) $staff['id'], 120, 300);
    $in = [];
    if (($_SERVER['REQUEST_METHOD'] ?? 'GET') === 'POST') {
        Security::requireCsrf();
        $in = Response::input();
        $d  = is_array($in['design'] ?? null) ? $in['design'] : [];
        if (!empty($in['save'])) { SlipDesign::save($d, (int) $staff['id']); } else { SlipDesign::$try = $d; }
    }
    /* the newest confirmed ticket, with a made-up passenger over it: the preview never shows a real person */
    require_once INCLUDE_PATH . '/slip80.php';
    $b = Database::fetch("SELECT b.* FROM bookings b JOIN tickets t ON t.booking_id = b.id AND t.is_void = 0 WHERE b.status = 'confirmed' ORDER BY b.id DESC LIMIT 1");
    $h = $b === null ? '' : Slip80::sample($b, $staff);
    Response::success(['design' => SlipDesign::get(), 'names' => SlipDesign::SHOW, 'html' => $h]);
} catch (PDOException $e) {
    Response::serverError($e);
} catch (Throwable $e) {
    Response::serverError($e);
}
