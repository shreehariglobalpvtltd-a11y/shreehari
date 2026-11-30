<?php
/**
 * ICICI Payment Gateway - Return URL Handler (joined to bookings, 6 Oct 2026)
 * shreehariglobal.in
 *
 * The bank sends the customer's browser back here after payment.
 * URL: https://www.shreehariglobal.in/payment/payment_return.php
 *
 * The booking is found from merchantTxnNo (no session: the site cookie is
 * SameSite=Lax, so it is not sent on the bank's cross-site POST).
 *
 * pg1 (30 Nov 2026): that cookie-less POST made PHP open a NEW session, and its
 * Set-Cookie replaced the customer's own one (signed out, "my bookings" lost on
 * the way back from the bank). The result is still recorded here first, exactly
 * as before; then the throw-away session is dropped (no Set-Cookie) and the
 * browser goes on with a GET (303) - which carries the customer's own cookie
 * again - to the animated pay page:
 *   success → the tick is drawn and the ticket opens (or "being confirmed"),
 *   pending → the page keeps asking the bank (Status Check) by itself,
 *   failed  → a short shake and "try again",
 *   held    → (pg2) the bank took the money but the booking could not take it
 *             (amount changed / booking closed): "do not pay again - the office
 *             contacts you", no retry.
 *
 * pg2: the bank's signed POST proves nothing about WHICH browser carries it, so
 * the way back never carries the ticket key (k): smartpay.php opens for the
 * customer's own session (initiate_payment.php gave it a short "way back from the
 * bank" mark for this PNR - PayIntents::rememberReturn, pay page + status only),
 * and the result itself is recorded only after the bank's Status Check
 * (icici_apply_result).
 */

declare(strict_types=1);

require_once __DIR__ . '/icici_booking.php';

$responseData = $_SERVER['REQUEST_METHOD'] === 'POST' ? $_POST : $_GET;
if ($responseData === []) {
    http_response_code(403);
    icici_render_page('Unauthorized', '<p>Direct access is not allowed.</p>', 'bad');
    exit;
}

icici_log('RETURN_RECEIVED', $responseData);

$r   = icici_apply_result($responseData, 'RETURN', null);
$pnr = (string) ($r['booking']['pnr'] ?? '');

/* never let the bank's cookie-less POST replace the customer's own session cookie */
if (session_status() === PHP_SESSION_ACTIVE) {
    session_abort();
}
if (!headers_sent()) {
    header_remove('Set-Cookie');
}

if ($pnr !== '' && in_array($r['state'], ['success', 'pending', 'failed', 'held'], true)) {
    $pg = ['success' => 'ok', 'pending' => 'wait', 'failed' => 'fail', 'held' => 'held'][$r['state']];
    header('Cache-Control: no-store');
    header('Location: /smartpay.php?pnr=' . rawurlencode($pnr) . '&pg=' . $pg, true, 303);
    exit;
}
if ($r['state'] === 'orphan' && $r['message'] === 'lab') {
    /* a Pay Lab test (UAT): back to the lab page, which asks the bank itself */
    header('Location: /admin/pay-lab.php?ref=' . rawurlencode((string) ($responseData['merchantTxnNo'] ?? '')), true, 303);
    exit;
}

$test = icici_is_uat() ? '<p class="test">UAT TEST — यो परीक्षण भुक्तानी हो, असली पैसा होइन।</p>' : '';
http_response_code($r['state'] === 'invalid' ? 400 : 200);
icici_render_page('❌ भुक्तानी जाँच असफल',
    '<p>We could not verify this payment response. If money was taken, please contact our office on WhatsApp.</p>'
    . '<p>भुक्तानी जाँच्न सकिएन। पैसा काटिएको भए हाम्रो कार्यालयलाई WhatsApp गर्नुहोस्।</p>' . $test, 'bad');
