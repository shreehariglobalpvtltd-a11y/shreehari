<?php
/**
 * POST /api/pos-move.php {sid, pnr, from, to} - a passenger to another free berth of the same bus (sf1, 27 Dec 2026).
 * tl1: only a door. The one move of the POS is PosAct::move() (api/pos-act.php uses it too): the same refusals, "already moved"
 * for a press whose answer was lost, and the new paper in the answer - { seat, already, from, to, slip }.
 */
declare(strict_types=1);
require_once __DIR__ . '/_init.php';
require_once INCLUDE_PATH . '/posact.php';

try {
    Security::requirePost();
    Security::requireCsrf();
    $staff = Auth::staffActive();
    if ($staff === null || !Auth::isSellingStaff() || !Auth::can('bookings.view')) {
        Response::error('लगइन गर्नुहोस् · Sign in', 401);
    }
    Security::requireRateLimit('pos_move', 'admin:' . (int) $staff['id'], 30, 300);
    if (session_status() === PHP_SESSION_ACTIVE) {
        session_write_close();
    }
    $in = Response::input();
    $s  = static fn(string $k): string => is_scalar($in[$k] ?? null) ? (string) $in[$k] : '';
    $r  = PosAct::move(PosAct::booking($in['pnr'] ?? ''), (int) $s('sid'), $s('from'), $s('to'), $staff);
    Response::success(['seat' => $r['label'], 'already' => $r['already'], 'from' => $r['from'], 'to' => $r['to'], 'slip' => PosAct::slip($r['booking'], $staff)], $r['message']);
} catch (PosActRefused $e) {
    Response::error($e->getMessage(), $e->http);
} catch (Throwable $e) {
    Response::serverError($e);
}
