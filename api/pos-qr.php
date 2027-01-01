<?php
/**
 * /api/pos-qr.php - a fresh ICICI QR for the sale on the POS (qr1, 1 Jan 2027). Selling staff; the rules are in includes/deskqr.php.
 *   POST {action:'make', amount, name, phone[, sid, seatNos]} -> {ref, state, qr, amount, left}   the berths are held meanwhile
 *        {action:'state', ref} -> {state: open|paid|failed|expired|held, left}
 *        {action:'drop', sid, seatNos}   the QR was closed without a sale: the berths are free again
 */
declare(strict_types=1);
require_once __DIR__ . '/_init.php';
require_once INCLUDE_PATH . '/seats.php';
require_once INCLUDE_PATH . '/qr.php';
require_once INCLUDE_PATH . '/deskqr.php';

try {
    header('Cache-Control: no-store');
    Security::requirePost();
    $staff = Auth::staffActive();
    if ($staff === null || !Auth::isSellingStaff()) {
        Response::error('लगइन गर्नुहोस् · Sign in', 401);
    }
    Security::requireCsrf();
    $in  = Response::input();
    $s   = static fn(string $k, int $n): string => is_scalar($in[$k] ?? null) ? Security::clean((string) $in[$k], $n) : '';
    $act = $s('action', 10);
    $who = 'admin:' . (int) $staff['id'];
    $sid = (int) $s('sid', 12);
    $beds = array_slice(array_values(array_filter(array_map(static fn($x): string => is_scalar($x) ? strtoupper(trim((string) $x)) : '', is_array($in['seatNos'] ?? null) ? $in['seatNos'] : []), static fn(string $x): bool => preg_match('/^[A-Z0-9]{1,6}$/', $x) === 1)), 0, 20);

    if ($act === 'state') {
        Security::requireRateLimit('pos_qr_s', $who, 600, 600);
        if (session_status() === PHP_SESSION_ACTIVE) { session_write_close(); }      // a question to the bank: never in front of a sale
        Response::success(DeskQr::state(strtoupper($s('ref', 20)), $staff));
    }
    if ($act === 'drop') {
        Response::success(['free' => $sid > 0 && $beds !== [] ? Seats::release($sid, $beds) : 0]);
    }
    if ($act !== 'make') {
        Response::error('?', 400);
    }
    Security::requireRateLimit('pos_qr', $who, 40, 600);
    if ($sid > 0 && $beds !== []) {
        $h = Seats::lock($sid, $beds, null, true, null, intdiv(PayIntents::QR_SECONDS, 60) + 2);      // qh1: as long as the QR can be paid
        if (!$h['ok']) {
            Seats::release($sid, $beds);
            Response::error('यो सिट भर्खर गयो, अर्को छान्नुहोस् · This seat was just taken', 409);
        }
    }
    if (session_status() === PHP_SESSION_ACTIVE) { session_write_close(); }
    try {
        Response::success(DeskQr::make($staff, (float) $s('amount', 12), $s('name', 80), $s('phone', 20)));
    } catch (RuntimeException $e) {
        if ($sid > 0 && $beds !== []) { Seats::release($sid, $beds, Auth::lockToken()); }
        throw $e;
    }
} catch (PDOException $e) {
    Response::serverError($e);
} catch (RuntimeException $e) {
    Response::error($e->getMessage(), 409);
} catch (Throwable $e) {
    Response::serverError($e);
}
