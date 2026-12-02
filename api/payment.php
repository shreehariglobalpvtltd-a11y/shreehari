<?php
/**
 * POST /api/payment.php — submit payment proof (UTR and/or screenshot).
 *
 * Accepts multipart/form-data when a screenshot is attached, or JSON for
 * a UTR-only submission.
 * Fields: pnr, utr, payerName, method, screenshot(file, optional),
 *         amount (optional, what the customer says they paid - 9 Oct 2026),
 *         phone (the booking's mobile) and/or k (the ticket key) when the
 *         proof is sent from another device.
 *
 * 8 Oct 2026 (D8-03): proof used to be accepted for ANY PNR from ANY
 * visitor. Any UTR stops the expiry clock and re-opens a rejected
 * booking, so a junk UTR against a stranger's sequential PNR parked their
 * seats. The sender must now show they belong to the booking: the PNR was
 * booked in this browser session, OR the signed-in account owns it, OR the
 * keyed link's k, OR the typed mobile equals the booking's (never the
 * walk-in placeholder). The office still verifies every proof by hand —
 * nothing here confirms a booking.
 *
 * pg2 review (30 Nov 2026): OR this browser is on its way back from the bank
 * page it opened for this PNR (PayIntents::rememberReturn - set only for an
 * owner, short-lived) - the pay page it lands on has no k in its URL.
 */

declare(strict_types=1);
require_once __DIR__ . '/_init.php';

try {
    Security::requirePost();
    Security::requireCsrf();

    Security::requireRateLimit('payment_proof', Security::clientIp(), 20, 300);

    // With a file upload the body is multipart, so read from $_POST.
    $pnr       = Security::clean($_POST['pnr'] ?? Response::field('pnr', ''), 40);
    $utr       = Security::clean($_POST['utr'] ?? Response::field('utr', ''), 60);
    $payerName = Security::clean($_POST['payerName'] ?? Response::field('payerName', ''), 120);
    $method    = Security::clean($_POST['method'] ?? Response::field('method', 'upi'), 20);
    // 23 Oct 2026 review: "bank" + an ICICI- reference is what the gateway callback writes, and PaymentRisk
    // trusts it (score -40, UTR checks skipped, "Bank-verified" badge). A passenger's own form never gets to say it.
    if (strtolower($method) === 'bank') {
        $method = 'upi';
    }

    if (!Security::isValidPnr($pnr)) {
        Response::invalid(['pnr' => 'A valid booking reference is required.']);
    }

    /* ---- Does this sender belong to the booking? (before any file is written) ---- */
    $booking = BookingService::findByPnr($pnr);
    if ($booking === null) {
        Response::notFound('No booking found with that reference.');
    }
    $contact     = (string) ($booking['contact_phone'] ?? '');
    $realContact = !isPlaceholderPhone($contact);
    $me          = Auth::user();
    $key         = Security::clean($_POST['k'] ?? Response::field('k', ''), 64);
    $typed       = normalisePhone(Security::clean($_POST['phone'] ?? Response::field('phone', ''), 20));
    $owns = in_array(strtoupper((string) $booking['pnr']), Auth::ownPnrs(), true)
        || ($me !== null && (
            ((int) ($booking['user_id'] ?? 0) > 0 && (int) $booking['user_id'] === (int) ($me['id'] ?? 0))
            || ($realContact && normalisePhone((string) ($me['phone'] ?? '')) === normalisePhone($contact))
        ))
        || ($key !== '' && Ticket::checkDownloadToken((string) $booking['pnr'], $key))
        || ($realContact && $typed !== '' && $typed === normalisePhone($contact));
    if (!$owns) {
        require_once INCLUDE_PATH . '/payintents.php';
        $owns = PayIntents::returnOwns((string) $booking['pnr']);
    }
    if (!$owns) {
        Response::forbidden('Enter the mobile number used for this booking. / बुकिङको मोबाइल नम्बर हाल्नुहोस्।');
    }

    $hasScreenshot = isset($_FILES['screenshot']) && ($_FILES['screenshot']['error'] ?? UPLOAD_ERR_NO_FILE) === UPLOAD_ERR_OK;

    if ($utr === '' && !$hasScreenshot) {
        Response::invalid([
            'utr' => 'Enter the transaction number or attach a payment screenshot.',
        ]);
    }

    /* dup1 (2 Dec 2026, pay1 item 10): a UTR already on ANOTHER booking - any spelling, a split-pay share or an
       agent's deposit to the company - is refused here exactly as pay.php refuses it: before any file is written,
       nothing stored, the seat's expiry clock not stopped. The SmartBook card and smartpay's form post here;
       pay.php, WhatsApp and the pay-later page already refused it. The customer never sees the other PNR. */
    if ($utr !== '') {
        require_once INCLUDE_PATH . '/wapayproof.php';
        $other = WaPayProof::utrUsedElsewhere($utr, (int) $booking['id']);
        if ($other !== '') {
            Logger::audit('payment.dup_utr_refused', 'booking', $pnr, null, ['utr_tail' => substr($utr, -4), 'also_on' => $other, 'via' => 'api_payment'],
                'A payment reference already used on another booking was refused (api/payment.php, nothing stored)');
            Response::error('यो UTR पहिले नै प्रयोग भइसकेको छ · This UTR has already been used.', 409);
        }
    }

    // Screenshot first, so the payment record is marked with proof.
    $uploadInfo = null;
    if ($hasScreenshot) {
        $uploadInfo = BookingService::attachScreenshot($pnr, $_FILES['screenshot']);
    }

    /* 9 Oct 2026: optional "Amount paid" from the proof form. Advisory only -
       the payment risk score compares it with the fare; a person decides. */
    $amountRaw = (string) ($_POST['amount'] ?? Response::field('amount', ''));
    $amountRaw = str_replace([',', '₹', ' ', 'Rs', 'rs', 'INR'], '', trim($amountRaw));
    $claimed   = (is_numeric($amountRaw) && (float) $amountRaw > 0 && (float) $amountRaw < 1000000) ? round((float) $amountRaw, 2) : null;

    $payment = BookingService::submitPaymentProof($pnr, [
        'utr'           => $utr,
        'payerName'     => $payerName,
        'method'        => $method,
        'hasScreenshot' => $hasScreenshot,
        'claimedAmount' => $claimed,
    ]);

    Response::success([
        'pnr'        => $pnr,
        'status'     => $payment['status'] ?? 'pending',
        'screenshot' => $uploadInfo['file'] ?? null,
        'verifyTime' => Settings::getString('verify_time_text', '1–3 minutes'),
    ], 'Payment proof received. We will verify it shortly.');
} catch (RuntimeException $e) {
    Response::error($e->getMessage(), 400);
} catch (Throwable $e) {
    Response::serverError($e);
}
