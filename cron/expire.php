<?php
/**
 * cron/expire.php — release stale seat holds and abandoned bookings.
 *
 * Recommended: every 5 minutes.
 *   cPanel cron:  /usr/local/bin/php /home/USER/public_html/cron/expire.php
 *   or by URL:    https://yourdomain.com/cron/expire.php?token=YOUR_CRON_TOKEN
 */
declare(strict_types=1);
require __DIR__ . '/_cron.php';
require_once INCLUDE_PATH . '/qr.php';
require_once INCLUDE_PATH . '/pdf.php';
require_once INCLUDE_PATH . '/ticket.php';
require_once INCLUDE_PATH . '/booking.php';

require_once INCLUDE_PATH . '/holdrelease.php';

/* 0. pg2 (30 Nov 2026): ask the bank about the ONLINE attempts nobody is watching (a customer
   who paid and closed the page, a QR paid at 14:59, a payment after the hold ran out) BEFORE
   the sweep below - a payment the bank confirms is recorded (or, for a closed booking, the
   office is alerted "refund by hand") instead of the seat silently going back on sale. At most
   10 bank questions a run; only where this server has the ICICI config (live). */
$bank = ['asked' => 0];
if (is_file(ROOT_PATH . '/payment/icici_config.php') && is_file(ROOT_PATH . '/payment/icici_booking.php')) {
    try {
        require_once ROOT_PATH . '/payment/icici_booking.php';
        /* qr1 (1 Jan 2027): the counters' QRs first - the sweep below closes what has no booking without asking */
        require_once INCLUDE_PATH . '/deskqr.php';
        DeskQr::sweep();
        $bank = icici_sweep_intents(10);
    } catch (Throwable $e) {
        Logger::error('icici sweep failed', ['err' => $e->getMessage()]);
    }
}

/* 1 + 2. Every unpaid HOLD frees itself (op5, 25 Nov 2026): expired checkout
   seat locks, then pending bookings never paid within their window. The
   sweep that lived here moved, unchanged, into HoldRelease::expireStale()
   (same SQL, same guarded UPDATE, same Seats::releaseBooking +
   releaseCoupon + booking.expired) so a test can drive it; it adds one
   audit row per release and the optional hold_expiry_notice_on message.
   A booking with a UTR / screenshot, COD and every confirmed sale are
   never touched - those wait for a person. */
$locksFreed = HoldRelease::sweepLocks();
$sweep      = HoldRelease::expireStale(500);
$expired    = $sweep['expired'];

/* sw1 (2 Jan 2027): visitors who held or looked and left without paying. Reads only; never touches a hold or a booking. */
require_once INCLUDE_PATH . '/seatwatch.php';
try {
    SeatWatch::sweep();
} catch (Throwable $e) {
    Logger::warning('seat watch sweep failed', ['e' => $e->getMessage()]);
}

/* 3. SmartBook v5 (15 Oct 2026): unpaid pay-at-boarding (Cash) tickets N
   minutes before their own boarding time. OFF unless the office sets
   cod_autocancel_minutes > 0 (Admin -> Settings): the cash is normally
   paid AT boarding, so the owner decides whether this is ever wanted.
   Customer-made web tickets only (a desk sale is the desk's), never one
   with any verified payment, and through BookingService::cancel() so the
   seats, the bell and the passenger message are the normal ones. */
$codCut    = Settings::getInt('cod_autocancel_minutes', 0);
$codCancel = 0;
if ($codCut > 0) {
    $late = Database::fetchAll(
        "SELECT b.pnr, l.travel_date, l.boarding_stop, l.boarding_time, s.slot, s.route_id, r.dep_time AS route_dep,
                COALESCE(s.dep_time_override, r.dep_time) AS dep_eff
           FROM bookings b
           JOIN booking_legs l ON l.booking_id = b.id AND l.leg_type = 'outbound'
           JOIN schedules s ON s.id = l.schedule_id JOIN routes r ON r.id = s.route_id
          WHERE b.status = 'confirmed' AND b.is_cod = 1 AND b.source = 'web' AND b.sold_by_admin_id IS NULL
            AND s.status <> 'cancelled'   -- tix2: the company cancelled that bus; its passengers wait to be moved, they did not miss a payment
            AND NOT EXISTS (SELECT 1 FROM payments p WHERE p.booking_id = b.id AND p.status = 'verified')
            AND l.travel_date BETWEEN CURDATE() - INTERVAL 1 DAY AND CURDATE() + INTERVAL 1 DAY
          ORDER BY l.travel_date, b.id LIMIT 2000"
    );
    require_once INCLUDE_PATH . '/boarding.php';
    foreach ($late as $b) {
        /* tix1 (24 Dec 2026): counted from the passenger's OWN pickup - Surat's 13:00 cancelled a 23:00 pickup ten hours early */
        $pick = Boarding::pickupTs((string) $b['travel_date'], (string) $b['boarding_stop'], $b['boarding_time'], (string) $b['dep_eff'],
            (string) $b['route_dep'], (int) $b['slot'], (int) $b['route_id']);
        if ($pick <= 0 || $pick - $codCut * 60 >= time() || $pick <= time() - 6 * 3600) {
            continue;
        }
        try {
            BookingService::cancel((string) $b['pnr'], 'Cash not paid ' . $codCut . ' min before boarding (auto)', false, 'auto');
            $codCancel++;
        } catch (Throwable $e) {
            Logger::error('cod auto-cancel failed', ['pnr' => $b['pnr'], 'err' => $e->getMessage()]);
        }
    }
}

cron_done(['locksFreed' => $locksFreed, 'bookingsExpired' => $expired, 'holdNotices' => $sweep['noticed'], 'codCancelled' => $codCancel,
    'bankAsked' => (int) ($bank['asked'] ?? 0)]);
