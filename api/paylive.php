<?php
/**
 * =====================================================================
 *  api/paylive.php — the live pay sheet's two calls (pg1, 30 Nov 2026)
 *
 *  POST JSON, X-CSRF-Token, { action, pnr, k? }:
 *
 *   status → { status, proof, expiresIn, paid, uat, intent }
 *       The booking's state for the browser that owns it (the same rule
 *       as smartpay.php: the booking browser / signed-in owner / the keyed
 *       ticket link k). While the booking is pending and an ONLINE attempt
 *       is open (pay_intents), the server asks the bank's Status Check at
 *       most once every 4 s per attempt (PayIntents::claimCheck) - a SUC
 *       is recorded through the bank's own signed path (icici_apply_status)
 *       and PayAuto decides exactly as for the return page / webhook.
 *
 *   upi → { upi, qr, ref, amount, expiresIn, uat }
 *       ICICI's dynamic UPI QR for exactly this booking's amount (kit
 *       Generate QR). Offered only when the owner switched ICICI on
 *       (Settings payment_gateway contains "icici"), the sale is an India
 *       sale, nothing is part-paid, and icici_upi_qr_on is not 0.
 *
 *  Nothing here marks a booking paid by itself.
 * =====================================================================
 */

declare(strict_types=1);
require_once __DIR__ . '/_init.php';
require_once INCLUDE_PATH . '/payadapter.php';
require_once INCLUDE_PATH . '/payintents.php';

/** The ICICI bridge, when this server has its config (live) - else null. */
function paylive_icici(): bool
{
    static $ok = null;
    if ($ok === null) {
        $ok = is_file(ROOT_PATH . '/payment/icici_config.php') && is_file(ROOT_PATH . '/payment/icici_booking.php');
        if ($ok) {
            require_once ROOT_PATH . '/payment/icici_booking.php';
        }
    }
    return $ok;
}

/** May this browser see / pay this booking? (smartpay.php's rule) */
function paylive_owns(array $b, string $pnr, string $key): bool
{
    return Auth::customerMayOpen($b) || ($key !== '' && Ticket::checkDownloadToken($pnr, $key));
}

try {
    Security::requirePost();
    Security::requireCsrf();
    $in     = Response::input();
    $action = (string) ($in['action'] ?? 'status');
    $pnr    = strtoupper(trim((string) ($in['pnr'] ?? '')));
    $key    = Security::clean((string) ($in['k'] ?? ''), 64);
    $ip     = Security::clientIp();
    if (!Security::isValidPnr($pnr)) {
        Response::error('Invalid booking reference.', 400);
    }
    $b = BookingService::findByPnr($pnr);
    if ($b === null || !paylive_owns($b, $pnr, $key)) {
        Response::error('Not found.', 404);
    }
    $bid = (int) $b['id'];

    if ($action === 'status') {
        Security::requireRateLimit('paylive_status', $ip, 200, 300);
        $paid = false;
        $uat  = false;
        $last = null;
        if ((string) $b['status'] === 'pending' && PayIntents::ready()) {
            foreach (PayIntents::askable($bid) as $it) {
                $last = $last ?? $it;
                if ((string) $it['provider'] !== 'icici' || !paylive_icici() || !PayIntents::claimCheck((int) $it['id'], 4)) {
                    continue;
                }
                $st = icici_status_check((string) $it['ref']);
                PayIntents::note((int) $it['id'], $st['code'] !== '' ? $st['code'] : $st['state']);
                if ($st['state'] === 'success') {
                    $r = icici_apply_status((string) $it['ref'], $st);
                    if ($r['state'] === 'success') {
                        PayIntents::finish((int) $it['id'], 'paid', $st['code']);
                        $paid = true;
                        $uat  = (string) $it['env'] !== 'production';
                    }
                    break;
                }
                if ($st['state'] === 'failed') {
                    PayIntents::finish((int) $it['id'], 'failed', $st['code']);
                }
            }
            $b = BookingService::findByPnr($pnr) ?? $b;
        }
        if (!$paid && PayIntents::ready()) {
            $done = Database::fetch(
                "SELECT env FROM pay_intents WHERE booking_id = :b AND state = 'paid' ORDER BY id DESC LIMIT 1",
                ['b' => $bid]
            );
            if ($done !== null) {
                $paid = true;
                $uat  = (string) $done['env'] !== 'production';
            }
        }
        $exp = strtotime((string) ($b['expires_at'] ?? ''));
        Response::success([
            'status'    => (string) $b['status'],
            'proof'     => SmartPay::hasProof($bid),
            'expiresIn' => $exp !== false ? max(0, $exp - time()) : 0,
            'paid'      => $paid || (string) $b['status'] === 'confirmed',
            'uat'       => $uat,
            'intent'    => $last !== null ? ['kind' => (string) $last['kind'], 'state' => (string) $last['state']] : null,
        ]);
    }

    if ($action === 'upi') {
        Security::requireRateLimit('paylive_upi', $ip, 8, 600);
        if ((string) $b['status'] !== 'pending' || (int) ($b['is_cod'] ?? 0) === 1) {
            Response::error('This booking cannot be paid online now.', 409);
        }
        require_once INCLUDE_PATH . '/payqr.php';
        if (!in_array('icici', PaymentAdapters::enabledKeys(), true) || !Settings::getBool('icici_upi_qr_on', true)
            || !PayIntents::ready() || !paylive_icici() || PayQr::isNepalSale($b)) {
            Response::error('Instant UPI is not switched on.', 409);
        }
        $amount = icici_amount_for($b);
        if (abs(PaymentAdapters::due($b) - (float) $amount) > 0.009) {
            Response::error('Part of this booking is already paid - use the QR below.', 409);
        }
        $it = PayIntents::openFor($bid, 'upi_qr');
        if ($it === null || abs((float) $it['amount'] - (float) $amount) > 0.009
            || strtotime((string) $it['expires_at']) < time() + 90 || (string) ($it['upi'] ?? '') === '') {
            $ref = icici_txn_for_booking($bid, 'Q');
            $q   = icici_generate_upi_qr($ref, $amount, (string) ($b['contact_email'] ?? ''));
            if ($q === null) {
                Response::error('The bank did not give a QR just now - please use the QR below.', 502);
            }
            PayIntents::create($bid, 'icici', 'upi_qr', $ref, (float) $amount, (string) ICICI_ENVIRONMENT, $q['upi'], max(120, $q['expiresAt'] - time()));
            $it = PayIntents::byRef($ref);
            PayEvents::log($bid, $pnr, 'icici_qr');
        }
        if ($it === null) {
            Response::error('Could not start the payment.', 500);
        }
        $tmp = tempnam(sys_get_temp_dir(), 'pl');
        QrCode::png((string) $it['upi'], $tmp, 8, 2, QrCode::ECC_M);
        $png = (string) @file_get_contents($tmp);
        @unlink($tmp);
        Response::success([
            'upi'       => (string) $it['upi'],
            'qr'        => 'data:image/png;base64,' . base64_encode($png),
            'ref'       => (string) $it['ref'],
            'amount'    => (float) $it['amount'],
            'expiresIn' => max(0, (int) strtotime((string) $it['expires_at']) - time()),
            'uat'       => (string) $it['env'] !== 'production',
        ]);
    }

    Response::error('Unknown action.', 400);
} catch (Throwable $e) {
    if (function_exists('logError')) {
        logError('paylive: ' . $e->getMessage());
    }
    Response::error('Something went wrong.', 500);
}
