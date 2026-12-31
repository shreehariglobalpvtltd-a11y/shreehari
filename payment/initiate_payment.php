<?php
/**
 * ICICI Payment Gateway - Initiate Payment (joined to bookings, 6 Oct 2026)
 * shreehariglobal.in
 *
 * USE:  https://www.shreehariglobal.in/payment/initiate_payment.php?pnr=SHG-2026-00436
 *
 * Only the PNR is taken from the request. Amount, name, phone and email
 * come from the booking itself, so the price cannot be edited in the URL.
 *
 * pg2 (30 Nov 2026): only the booking's own browser (its session, the signed-in
 * owner) or its keyed link (&k=) may start a bank attempt - never a PNR alone -
 * and only while ICICI is switched on for customers (never a UAT bank page for a
 * customer; a super admin may still try UAT). At most 3 open bank pages per booking.
 *
 * pg2 review: once the attempt is really made, this browser gets a short "way back
 * from the bank" mark for this PNR (PayIntents::rememberReturn) - it opens only the
 * pay page and its status, so the return needs no key in the URL. It is NOT the
 * booking browser's own list (Auth::rememberOwnPnr): a keyed link must never gain
 * cancel / My Bookings. No attempt starts in the last 2 minutes of the hold, and an
 * attempt never outlives the hold (no floor), so re-opening the bank page cannot
 * keep a seat for ever.
 *
 * ic1 (31 Dec 2026): the bank's page opens only for a visit that comes from the registered address
 * (icici_booking.php "THE DOOR TO THE BANK"): another door (.network) is brought to it first, and the
 * browser then goes on from a page of ours instead of a bare 302 (a WhatsApp button has no address).
 */

declare(strict_types=1);

require_once __DIR__ . '/icici_booking.php';

$pnr = strtoupper(trim((string) ($_REQUEST['pnr'] ?? '')));
if ($pnr === '' || !preg_match('/^[A-Z0-9-]{6,40}$/', $pnr)) {
    http_response_code(400);
    icici_render_page('बुकिङ नं. चाहिन्छ', '<p>Valid booking reference (PNR) is required.</p>', 'bad');
    exit;
}

if (!Security::rateLimit('icici_initiate', Security::clientIp(), 10, 300)) {
    http_response_code(429);
    icici_render_page('केही बेरपछि प्रयास गर्नुहोस्', '<p>Too many attempts. Please wait a few minutes.</p>', 'wait');
    exit;
}

$booking = icici_load_booking($pnr);
$key     = Security::clean((string) ($_REQUEST['k'] ?? ''), 64);
$owner   = $booking !== null && (in_array($pnr, Auth::ownPnrs(), true) || Auth::customerMayOpen($booking)
    || PayIntents::returnOwns($pnr) || ($key !== '' && Ticket::checkDownloadToken($pnr, $key)));
if ($booking === null || !$owner) {
    http_response_code(404);
    icici_render_page('बुकिङ भेटिएन', '<p>Booking <code>' . icici_h($pnr) . '</code> not found. Open the payment from the phone that booked it, or from My Bookings.</p>', 'bad');
    exit;
}
/* ic1: on another door the same page is opened again on the registered address, before anything starts; the
   booking's own key goes along because this browser's session stays behind */
$door = icici_is_uat() ? '' : icici_other_door();
if ($door !== '') {
    header('Cache-Control: no-store');
    header('Location: ' . $door . '/payment/initiate_payment.php?pnr=' . rawurlencode($pnr) . '&k=' . rawurlencode(Ticket::downloadToken($pnr)), true, 303);
    exit;
}
require_once INCLUDE_PATH . '/payadapter.php';
if (!(new IciciAdapter())->available() || (icici_is_uat() && !Auth::isSuperadmin())) {
    http_response_code(409);
    icici_render_page('अनलाइन भुक्तानी अहिले बन्द छ', '<p>Card / Net banking is not switched on just now — please pay by the UPI / Nepal QR on the pay page.</p>', 'wait');
    exit;
}
if (!Security::rateLimit('icici_initiate_pnr', $pnr, 6, 900)
    || PayIntents::openCount((int) $booking['id'], 'sale') >= 3) {
    http_response_code(429);
    icici_render_page('केही बेरपछि प्रयास गर्नुहोस्', '<p>Several bank pages are already open for this booking. Finish one, or wait a few minutes.</p>', 'wait');
    exit;
}
$why = icici_cannot_pay_reason($booking);
if ($why !== '') {
    icici_render_page('भुक्तानी गर्न मिल्दैन', '<p>' . icici_h($why) . '</p><p>बुकिङ नं.: <code>' . icici_h($pnr) . '</code></p>', 'wait');
    exit;
}

// op5: the bank page can take minutes; keep the short unpaid hold alive so
// the cron sweep cannot free (and resell) the seat while the customer pays.
require_once INCLUDE_PATH . '/holdrelease.php';
HoldRelease::keepForGateway((int) $booking['id']);
/* pg2 review: the attempt lives exactly as long as the (just kept) hold - and none starts in
   its last 2 minutes (a hold that can no longer be kept is over: pay by QR + UTR) */
$holdRaw = Database::scalar('SELECT expires_at FROM bookings WHERE id = :i', ['i' => (int) $booking['id']], null);
$holdAt  = $holdRaw !== null && (string) $holdRaw !== '' ? strtotime((string) $holdRaw) : false;
if ($holdAt !== false && $holdAt - time() < 120) {
    http_response_code(409);
    icici_render_page('होल्ड समय सकिन लाग्यो', '<p>The hold time is almost over — please pay with the UPI / Nepal QR on the pay page and send the UTR.</p><p>बुकिङ नं.: <code>' . icici_h($pnr) . '</code></p>', 'wait');
    exit;
}

$amount   = icici_amount_for($booking);
$txnNo    = icici_txn_for_booking((int) $booking['id']);
$mobile   = preg_replace('/\D/', '', (string) ($booking['contact_phone'] ?? ''));
$mobile   = strlen($mobile) >= 10 ? substr($mobile, -10) : '9999999999';
$email    = filter_var((string) ($booking['contact_email'] ?? ''), FILTER_VALIDATE_EMAIL) ?: 'customer@shreehariglobal.in';
$name     = (string) Database::scalar(
    'SELECT full_name FROM booking_passengers WHERE booking_id = :b ORDER BY id LIMIT 1',
    ['b' => $booking['id']],
    ''
);
$name     = trim(preg_replace('/[^\p{L}\p{N} .]/u', '', $name) ?? '');

$requestData = [
    'aggregatorID'     => ICICI_AGGREGATOR_ID,
    'amount'           => $amount,
    'currencyCode'     => '356',                    // 356 = INR
    'customerEmailID'  => $email,
    'customerMobileNo' => $mobile,
    'customerName'     => $name !== '' ? mb_substr($name, 0, 50) : 'Customer',
    'merchantId'       => ICICI_MERCHANT_ID,
    'merchantTxnNo'    => $txnNo,
    'payType'          => 0,                        // 0 = all payment modes
    'returnURL'        => PAYMENT_RETURN_URL,
    'transactionType'  => 'SALE',
    'txnDate'          => date('YmdHis'),           // IST (icici_config sets the zone)
];
$requestData['secureHash'] = icici_generate_secure_hash($requestData);

icici_log('INITIATE_REQUEST', ['pnr' => $pnr, 'merchantTxnNo' => $txnNo, 'amount' => $amount]);

$response = icici_api_post(ICICI_URL_INITIATE_SALE, $requestData);
if (!$response) {
    icici_log('INITIATE_ERROR', ['pnr' => $pnr, 'merchantTxnNo' => $txnNo]);
    icici_render_page('बैंकसँग जडान भएन', '<p>Could not reach the bank. Please try again in a minute, or pay by UPI.</p>', 'bad');
    exit;
}

icici_log('INITIATE_RESPONSE', ['pnr' => $pnr] + $response);

/* pg1: the browser goes only to the bank's own https host (icicibank.com / icici.bank.in) */
if (isset($response['redirectURI'], $response['tranCtx']) && icici_is_bank_url((string) $response['redirectURI'])) {
    PayEvents::log((int) $booking['id'], $pnr, 'icici_open');
    /* pg1: the pay page can ask the bank about this attempt even if the customer never comes back.
       pg2: the attempt lives exactly as long as the (just kept) hold - never longer (no floor):
       HoldRelease::expireStale keeps the seat only while an attempt's window is inside the hold. */
    $ttl = $holdAt !== false ? $holdAt - time() : 3600;
    PayIntents::create((int) $booking['id'], 'icici', 'sale', $txnNo, (float) $amount, ICICI_ENVIRONMENT, null, $ttl);
    /* the way back from the bank (payment_return.php -> smartpay.php, no key in the URL) */
    PayIntents::rememberReturn($pnr, $ttl);
    icici_bank_hop($response['redirectURI'] . '?tranCtx=' . urlencode((string) $response['tranCtx']));
    exit;
}

$errorMsg = (string) ($response['respDescription'] ?? $response['message'] ?? 'Unknown error');
icici_log('INITIATE_FAILED', [
    'pnr'          => $pnr,
    'responseCode' => $response['responseCode'] ?? '',
    'message'      => $errorMsg,
    'merchantTxnNo'=> $txnNo,
]);
icici_render_page('भुक्तानी सुरु भएन', '<p>' . icici_h($errorMsg) . '</p><p>Please try again or pay by UPI.</p>', 'bad');
