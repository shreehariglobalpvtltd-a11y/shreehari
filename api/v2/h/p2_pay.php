<?php
/**
 * =====================================================================
 *  /api/v2 Part 2 (cb1, 3 Dec 2026): payment + ticket. Switch api_v2_book_on.
 *
 *  Nothing here marks a booking paid. It wraps the pay page's own pieces:
 *    Nepal sale (PayQr::isNepalSale)  -> Fonepay QR only: ManualQrAdapter::start()'s
 *                                        Nepal part (the ticket's own resolver,
 *                                        PNR in the remarks), NPR due from the sale
 *    India sale                       -> UPI QR + UTR: BookingService::submitPaymentProof
 *                                        (the office verifies by hand; dup UTR refused)
 *    pay at boarding (is_cod)         -> chosen at booking time only (allow_cod); an
 *                                        online claim on it = CodPayClaim::submit
 *    ICICI                            -> only while payment_gateway names it (UAT kit
 *                                        in payment/), else 503 GATEWAY_OFF
 *    ticket                           -> the keyed PNG / PDF links (Ticket::imageUrl,
 *                                        Ticket::downloadUrl) - never a new renderer
 * =====================================================================
 */

declare(strict_types=1);

if (!defined('SHG_APP')) {
    http_response_code(403);
    exit('Forbidden');
}

require_once INCLUDE_PATH . '/qr.php';
require_once INCLUDE_PATH . '/ticket.php';
require_once INCLUDE_PATH . '/notify.php';
require_once INCLUDE_PATH . '/payadapter.php';
require_once INCLUDE_PATH . '/advancepay.php';
require_once INCLUDE_PATH . '/payqr.php';
require_once INCLUDE_PATH . '/paypage.php';
require_once __DIR__ . '/p2_booking.php';

/**
 * What this booking still owes and how it may be paid (the pay page's state machine).
 *
 * @param array<string, mixed> $b bookings row
 * @return array<string, mixed>
 */
function v2_p2_payState(array $b): array
{
    $due = PaymentAdapters::due($b);
    $nepal = PayQr::isNepalSale($b);
    $cod = (int) ($b['is_cod'] ?? 0) === 1;
    $proof = SmartPay::hasProof((int) $b['id']);
    $claim = $cod ? CodPayClaim::current((int) $b['id']) : null;
    $state = PayPage::state($b, $due, true, '', $proof, $claim);
    $methods = [];
    if (in_array($state, ['pay', 'rejected'], true) && $due > 0) {
        $methods[] = $nepal ? 'fonepay_qr' : 'upi_utr';
        if (!$nepal && v2_p2_iciciOn() && abs($due - AdvancePay::askNow($b)) < 0.01 && (string) $b['status'] === 'pending') {
            $methods[] = 'icici';
        }
    } elseif ($state === 'board') {
        $methods = ['cod', $nepal ? 'fonepay_qr' : 'upi_utr'];   // pay at boarding, or pay online before (CodPayClaim)
    }
    return [
        'state' => $state, 'status' => (string) $b['status'], 'is_cod' => $cod,
        'due' => $due, 'currency' => 'INR', 'nepal_sale' => $nepal,
        'npr_due' => $nepal && $due > 0 ? PayQr::nprDue($b, $due) : null,
        'methods' => $methods, 'proof_sent' => $proof,
        'verify_time' => Settings::getString('verify_time_text', '1–3 minutes'),
    ];
}

function v2_p2_iciciOn(): bool
{
    return in_array('icici', PaymentAdapters::enabledKeys(), true) && (new IciciAdapter())->available();
}

/* ================================================================
 *  GET /payments/{pnr}
 * ================================================================ */

function v2_payOptions(array $ctx): array
{
    $b = v2_p2_ownBooking($ctx);
    return ['pnr' => (string) $b['pnr']] + v2_p2_payState($b);
}

/* ================================================================
 *  POST /payments/{pnr}/fonepay-qr  (Nepal sale only)
 * ================================================================ */

function v2_payFonepay(array $ctx): array
{
    $b = v2_p2_ownBooking($ctx);
    $st = v2_p2_payState($b);
    if (!$st['nepal_sale']) {
        ApiV2::fail('WRONG_PAY_METHOD', ['method' => 'An India sale pays by UPI: POST /payments/{pnr}/upi-utr.']);
    }
    if (!in_array('fonepay_qr', $st['methods'], true)) {
        ApiV2::fail('PAY_NOT_OPEN', ['state' => (string) $st['state']]);
    }
    $qr = (new ManualQrAdapter())->start($b, (float) $st['due'])['esewa'] ?? null;
    if (!is_array($qr)) {
        ApiV2::fail('UNAVAILABLE', [], 'No Nepal QR is set up yet. Call the office.', 'नेपाल QR अहिले राखिएको छैन, कार्यालयमा फोन गर्नुहोस्।');
    }
    $exp = !empty($b['expires_at']) ? strtotime((string) $b['expires_at']) : false;
    $kind = (string) ($qr['kind'] ?? 'Fonepay');
    $payee = (string) ($qr['id'] ?? '');
    return [
        'pnr' => (string) $b['pnr'],
        'kind' => $kind,
        'qr' => (string) ($qr['qr'] ?? ''),
        'payee' => PayQr::payeeTypeable($kind, $payee) ? $payee : '',
        'name' => (string) ($qr['name'] ?? ''),
        'amount_npr' => (float) ($qr['npr'] ?? 0),
        'due_inr' => (float) $st['due'],
        'remarks' => PayQr::remarksNote((string) $b['pnr']),
        'expires_at' => $exp !== false ? date('c', $exp) : null,
        'then' => 'After paying, send the transaction id: POST /payments/{pnr}/upi-utr {utr}. The office confirms it.',
    ];
}

/* ================================================================
 *  POST /payments/{pnr}/upi-utr  {utr, payer_name?, amount?}
 *  India: a 12-digit UPI UTR. Nepal sale: the Fonepay / wallet transaction id (6-20).
 * ================================================================ */

function v2_payUtr(array $ctx): array
{
    require_once INCLUDE_PATH . '/wapayproof.php';
    require_once INCLUDE_PATH . '/paymentrisk.php';
    $b = v2_p2_ownBooking($ctx);
    $in = ApiV2::body();
    $st = v2_p2_payState($b);
    $nepal = (bool) $st['nepal_sale'];
    $method = $nepal ? 'esewa' : 'upi';
    $utr = CodPayClaim::normaliseUtr(ApiV2::str($in, 'utr', 60));
    if ($utr === '' || PaymentRisk::utrLooksWrong($utr, $method) !== null) {
        ApiV2::fail('VALIDATION', ['utr' => $nepal ? 'The transaction id is 6-20 letters and digits.' : 'A UPI UTR is 12 digits.']);
    }
    $payer = ApiV2::str($in, 'payer_name', 120);

    /* pay at boarding: an online claim on the same money row (never a confirmation) */
    if ($st['state'] === 'board') {
        try {
            CodPayClaim::submit($b, $utr, $method, '', '', $payer);
        } catch (PDOException $e) {
            throw $e;   // a database fault is a 500 INTERNAL, never PAY_NOT_OPEN with SQL text
        } catch (RuntimeException $e) {
            if (str_contains($e->getMessage(), 'already been used')) {
                ApiV2::fail('UTR_USED');
            }
            if ($e->getCode() === 422) {
                ApiV2::fail('VALIDATION', ['utr' => mb_substr($e->getMessage(), 0, 200)]);
            }
            ApiV2::fail('PAY_NOT_OPEN', [], mb_substr($e->getMessage(), 0, 300));
        }
        return ['pnr' => (string) $b['pnr'], 'status' => 'submitted', 'kind' => 'cod_online_claim',
            'verify_time' => $st['verify_time'], 'note_en' => 'The office checks the bank and then marks it paid.'];
    }
    if (!in_array($st['state'], ['pay', 'verifying', 'rejected'], true) || (float) $st['due'] <= 0) {
        ApiV2::fail('PAY_NOT_OPEN', ['state' => (string) $st['state']]);
    }
    /* dup1: a UTR already on ANOTHER booking is refused before anything is stored */
    if (WaPayProof::utrUsedElsewhere($utr, (int) $b['id']) !== '') {
        Logger::audit('payment.dup_utr_refused', 'booking', (string) $b['pnr'], null, ['utr_tail' => substr($utr, -4), 'via' => 'api_v2'],
            'A payment reference already used on another booking was refused (API v2, nothing stored)');
        ApiV2::fail('UTR_USED');
    }
    $amountRaw = str_replace([',', ' '], '', (string) ($in['amount'] ?? ''));
    $claimed = is_numeric($amountRaw) && (float) $amountRaw > 0 && (float) $amountRaw < 1000000 ? round((float) $amountRaw, 2) : null;
    try {
        $p = BookingService::submitPaymentProof((string) $b['pnr'], [
            'utr' => $utr, 'payerName' => $payer, 'method' => $method, 'hasScreenshot' => false, 'claimedAmount' => $claimed,
        ]);
    } catch (PDOException $e) {
        throw $e;
    } catch (RuntimeException $e) {
        if (str_contains($e->getMessage(), 'already been used')) {
            ApiV2::fail('UTR_USED');
        }
        ApiV2::fail('PAY_NOT_OPEN', [], mb_substr($e->getMessage(), 0, 300));
    }
    return ['pnr' => (string) $b['pnr'], 'status' => 'submitted', 'payment_status' => (string) ($p['status'] ?? 'pending'),
        'verify_time' => $st['verify_time'], 'note_en' => 'Payment proof received. The office verifies it shortly.',
        'note_ne' => 'भुक्तानी विवरण पाइयो। कार्यालयले छिट्टै जाँच गर्छ।'];
}

/* ================================================================
 *  POST /payments/{pnr}/icici  (only while payment_gateway names icici)
 * ================================================================ */

function v2_payIcici(array $ctx): array
{
    $b = v2_p2_ownBooking($ctx);
    if (!v2_p2_iciciOn()) {
        ApiV2::fail('GATEWAY_OFF');
    }
    $st = v2_p2_payState($b);
    if ($st['nepal_sale'] || $st['is_cod']) {
        ApiV2::fail('WRONG_PAY_METHOD');
    }
    if (!in_array('icici', $st['methods'], true)) {
        ApiV2::fail('PAY_NOT_OPEN', ['state' => (string) $st['state']]);
    }
    $s = (new IciciAdapter())->start($b, (float) $st['due']);
    $url = (string) ($s['url'] ?? '');
    return ['pnr' => (string) $b['pnr'], 'redirect_url' => preg_match('~^https?://~i', $url) === 1 ? $url : appUrl(ltrim($url, '/'))];
}

/* ================================================================
 *  GET /tickets/{pnr}?format=pdf|png  - the keyed ticket links
 * ================================================================ */

function v2_ticket(array $ctx): array
{
    $b = v2_p2_ownBooking($ctx);
    if (!in_array((string) $b['status'], ['confirmed', 'completed'], true)) {
        ApiV2::fail('TICKET_NOT_READY', ['status' => (string) $b['status']]);
    }
    $pnr = (string) $b['pnr'];
    $fmt = strtolower(Security::clean((string) ($ctx['query']['format'] ?? ''), 4));
    $png = Ticket::imageUrl($pnr);
    $pdf = Ticket::downloadUrl($pnr);
    return [
        'pnr' => $pnr, 'status' => (string) $b['status'],
        'url' => $fmt === 'pdf' ? $pdf : $png,
        'png_url' => $png, 'pdf_url' => $pdf,
        'verify_url' => appUrl('verify-ticket.php') . '?pnr=' . urlencode($pnr) . '&k=' . Ticket::downloadToken($pnr),
        'track_url' => Ticket::trackUrl($pnr),
    ];
}
