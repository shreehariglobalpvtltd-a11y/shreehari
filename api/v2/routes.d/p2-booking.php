<?php
/**
 * =====================================================================
 *  /api/v2 Part 2 routes (cb1, 3 Dec 2026): customer booking, payment,
 *  ticket, cancel request, points + friend code. Same shape as
 *  api/v2/routes.php. Every route has its own switch (default OFF):
 *    api_v2_book_on     booking + payment + ticket + cancel request
 *    api_v2_loyalty_on  my points, my friend code
 *  OpenAPI: docs/api-v2/paths.d/p2-booking.yaml.
 *
 *  Money / booking POSTs are 'idem' (Idempotency-Key). Nothing here
 *  cancels, refunds or confirms a payment: the cancel route writes a
 *  REQUEST (ticket_requests) the owner settles by hand, a UTR waits for
 *  the office (BookingService::submitPaymentProof).
 * =====================================================================
 */

declare(strict_types=1);

if (!defined('SHG_APP')) {
    http_response_code(403);
    exit('Forbidden');
}

return [
    /* ---------------- search + seat hold + price ---------------- */
    'GET /search'                 => ['file' => 'p2_booking.php', 'fn' => 'search', 'op' => 'searchTrips', 'auth' => 'public', 'switch' => 'api_v2_book_on', 'rate' => [60, 60], 'cache' => 15, 'stateless' => true],
    'POST /holds'                 => ['file' => 'p2_booking.php', 'fn' => 'holdCreate', 'op' => 'createHold', 'auth' => 'customer', 'switch' => 'api_v2_book_on', 'rate' => [60, 60]],
    'DELETE /holds/{schedule_id}' => ['file' => 'p2_booking.php', 'fn' => 'holdRelease', 'op' => 'releaseHold', 'auth' => 'customer', 'switch' => 'api_v2_book_on', 'rate' => [60, 60]],
    'POST /quote'                 => ['file' => 'p2_booking.php', 'fn' => 'quote', 'op' => 'quoteBooking', 'auth' => 'public', 'switch' => 'api_v2_book_on', 'rate' => [60, 60], 'no_csrf' => true],

    /* ---------------- bookings ---------------- */
    'POST /bookings'                     => ['file' => 'p2_booking.php', 'fn' => 'bookingCreate', 'op' => 'createBooking', 'auth' => 'customer', 'switch' => 'api_v2_book_on', 'rate' => [12, 300], 'idem' => true],
    'GET /bookings/{pnr}'                => ['file' => 'p2_booking.php', 'fn' => 'bookingGet', 'op' => 'getBooking', 'auth' => 'any', 'switch' => 'api_v2_book_on', 'rate' => [60, 60]],
    'POST /bookings/{pnr}/cancel-request' => ['file' => 'p2_booking.php', 'fn' => 'cancelRequest', 'op' => 'requestCancel', 'auth' => 'customer', 'switch' => 'api_v2_book_on', 'rate' => [6, 3600], 'idem' => true],

    /* ---------------- payment (Nepal = Fonepay QR, India = UPI + UTR) + ticket ---------------- */
    'GET /payments/{pnr}'              => ['file' => 'p2_pay.php', 'fn' => 'payOptions', 'op' => 'getPayOptions', 'auth' => 'any', 'switch' => 'api_v2_book_on', 'rate' => [60, 60]],
    'POST /payments/{pnr}/fonepay-qr'  => ['file' => 'p2_pay.php', 'fn' => 'payFonepay', 'op' => 'payFonepayQr', 'auth' => 'any', 'switch' => 'api_v2_book_on', 'rate' => [30, 300], 'idem' => true],
    'POST /payments/{pnr}/upi-utr'     => ['file' => 'p2_pay.php', 'fn' => 'payUtr', 'op' => 'payUpiUtr', 'auth' => 'customer', 'switch' => 'api_v2_book_on', 'rate' => [20, 300], 'idem' => true],
    'POST /payments/{pnr}/icici'       => ['file' => 'p2_pay.php', 'fn' => 'payIcici', 'op' => 'payIcici', 'auth' => 'customer', 'switch' => 'api_v2_book_on', 'rate' => [10, 300], 'idem' => true],
    'GET /tickets/{pnr}'               => ['file' => 'p2_pay.php', 'fn' => 'ticket', 'op' => 'getTicket', 'auth' => 'any', 'switch' => 'api_v2_book_on', 'rate' => [60, 60]],

    /* ---------------- points + friend code ---------------- */
    'GET /me/loyalty'  => ['file' => 'p2_loyalty.php', 'fn' => 'loyalty', 'op' => 'getMyLoyalty', 'auth' => 'customer', 'switch' => 'api_v2_loyalty_on', 'rate' => [60, 60]],
    'GET /me/referral' => ['file' => 'p2_loyalty.php', 'fn' => 'referral', 'op' => 'getMyReferral', 'auth' => 'customer', 'switch' => 'api_v2_loyalty_on', 'rate' => [30, 300]],
];
