<?php
/**
 * POST /api/pos-move.php {sid, pnr, from, to} - a passenger to another free berth of the same bus (sf1, 27 Dec 2026).
 * The rules, the new QR and the passenger's message are Seats::transferSeat()'s, as on the ticket page (admin/booking-view.php).
 */
declare(strict_types=1);
require_once __DIR__ . '/_init.php';
foreach (['counterdesk', 'boarding', 'tripnotify', 'tripstatus', 'ticketsync'] as $f) {
    require_once INCLUDE_PATH . '/' . $f . '.php';
}

try {
    Security::requirePost();
    Security::requireCsrf();
    $staff = Auth::staffActive();
    if ($staff === null || !Auth::isSellingStaff()) {
        Response::error('लगइन गर्नुहोस् · Sign in', 401);
    }
    Security::requireRateLimit('pos_move', 'admin:' . (int) $staff['id'], 30, 300);
    $in  = Response::input();
    $s   = static fn(string $k): string => strtoupper(trim(is_scalar($in[$k] ?? null) ? (string) $in[$k] : ''));
    $b   = Security::isValidPnr($s('pnr')) ? BookingService::detail($s('pnr')) : null;
    $sid = (int) $s('sid');
    $scope = Auth::bookingScopeAdminId();
    if ($b === null || ($scope !== null && (int) $b['sold_by_admin_id'] !== $scope) || !CounterDesk::bookingVisible((int) $b['id'])) {
        Response::error('टिकट भेटिएन · Ticket not found', 404);
    }
    if (!Auth::mayEditField($b, 'seat')) {
        Response::error('सिट सार्ने अनुमति छैन · You may not move seats', 403);
    }
    if (!in_array((string) $b['status'], ['pending', 'confirmed'], true) || !Database::exists('SELECT 1 FROM booking_seats WHERE booking_id = :b AND schedule_id = :s AND seat_no = :n AND released_at IS NULL', ['b' => (int) $b['id'], 's' => $sid, 'n' => $s('from')])) {
        Response::error('यो सिट यो टिकटमा छैन · Not on this ticket', 422);
    }
    $gate = TripStatus::editableFor($sid);
    if (!($gate['editable'] ?? false) && !Auth::isSuperadmin()) {
        Response::error('यो यात्रामा अब सिट सार्न मिल्दैन · Seats are locked on this trip', 422);
    }
    $coach = Seats::coachForSchedule($sid);
    try {
        $r = Seats::transferSeat($sid, $s('from'), $s('to'), $coach, (int) $staff['id'], 'POS');
    } catch (PDOException $e) {
        throw $e;
    } catch (RuntimeException $e) {
        Response::error((string) preg_replace_callback('/\b[LU]([1-9]|[12]\d|3[0-6])\b/', static fn(array $m): string => Seats::displayLabel($m[0], $coach, 'sharing'), $e->getMessage()), 422);
    }
    Logger::audit('booking.seat_change', 'booking', (string) $b['pnr'], ['seat' => $r['from']], ['seat' => $r['to']], 'Seat changed on the POS by admin #' . (int) $staff['id'], 'POS');
    Response::success(['seat' => Seats::displayLabel($r['to'], $coach, 'sharing')]);
} catch (Throwable $e) {
    Response::serverError($e);
}
