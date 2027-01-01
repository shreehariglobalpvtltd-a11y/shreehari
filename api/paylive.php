<?php
/**
 * =====================================================================
 *  api/paylive.php — the live pay sheet's calls (pg1 + pg2, 30 Nov 2026)
 *
 *  POST JSON, X-CSRF-Token, { action, pnr, k? }:
 *
 *   status → { status, proof, expiresIn, paid, held, uat, intent }
 *       The booking's state for the browser that owns it (the same rule
 *       as smartpay.php: the booking browser / signed-in owner / the keyed
 *       ticket link k). While the booking is pending and an ONLINE attempt
 *       is open (pay_intents), the server asks the bank's Status Check -
 *       pg2: ONE question per poll (the newest attempt not asked in the
 *       last 4 s), a 6 s timeout, and 60 s of rest after a silent bank. A
 *       SUC is recorded through the bank's own signed path
 *       (icici_apply_status, which also closes the attempt once: paid,
 *       held, failed) and PayAuto decides exactly as for every ICICI SUC.
 *       intent = the newest attempt { kind, state open|paid|held|failed|
 *       expired, ref, expiresIn } - the sheet shows a decline at once.
 *
 *   upi → { upi, qr, ref, amount, expiresIn, uat }
 *       ICICI's dynamic UPI QR for exactly this booking's amount (kit
 *       Generate QR). Offered only when the owner switched ICICI on
 *       (Settings payment_gateway contains "icici"), the sale is an India
 *       sale, nothing is part-paid, icici_upi_qr_on is not 0, and never a
 *       UAT QR for a customer. pg2: prefetch:1 = made while the page is
 *       idle (zero wait at the tap) - no hold change, no funnel event;
 *       otherwise the hold is kept (HoldRelease::keepForGateway) and the
 *       QR never outlives the hold (refused under 2 minutes).
 *       pg2 review: refused once the booking has a payment (any proof, or
 *       money at the bank) - never a second charge; a prefetched QR is kind
 *       'upi_pre' (not asked about, keeps no seat) until the tap promotes
 *       it; prefetch has its own rate bucket.
 *
 *   open → { ref, expiresIn }   pg2: the customer tapped a UPI app / Show
 *       QR with the prefetched QR: the hold is kept, the QR's window grows
 *       with it (never past its own hour), funnel pl_open + pl_app_*
 *       (again:1 = the same tap coming back from a missing app: no count).
 *
 *   status may carry ref (the QR on the customer's sheet): a prefetched QR
 *   the sheet shows is promoted even if the tap's own call was lost.
 *
 *  Nothing here marks a booking paid by itself.
 * =====================================================================
 */

declare(strict_types=1);
require_once __DIR__ . '/_init.php';
require_once INCLUDE_PATH . '/payadapter.php';
require_once INCLUDE_PATH . '/payintents.php';
require_once INCLUDE_PATH . '/holdrelease.php';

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

/** May this browser see / pay this booking? (smartpay.php's rule, + the way back from the bank page) */
function paylive_owns(array $b, string $pnr, string $key): bool
{
    return in_array($pnr, Auth::ownPnrs(), true) || Auth::customerMayOpen($b)
        || ($key !== '' && Ticket::checkDownloadToken($pnr, $key)) || PayIntents::returnOwns($pnr);
}

/** pg2: the UPI app the customer picked, as one short safe word (funnel). */
function paylive_app(string $a): string
{
    return in_array($a, ['gpay', 'phonepe', 'paytm', 'bhim', 'any', 'qr'], true) ? $a : 'any';
}

/** pg2: seconds left on the booking's hold (a day when it has no clock). */
function paylive_hold_left(int $bid): int
{
    $at = Database::scalar('SELECT expires_at FROM bookings WHERE id = :i', ['i' => $bid], null);
    $t  = $at !== null ? strtotime((string) $at) : false;
    return $t !== false ? $t - time() : 86400;
}

/** pg2: the sheet's view of an attempt. */
function paylive_intent(?array $it, int $holdLeft): ?array
{
    if ($it === null) {
        return null;
    }
    $state = (string) $it['state'];
    if ($state === 'paid' && (string) ($it['last_code'] ?? '') === 'HELD') {
        $state = 'held';
    }
    return ['kind' => (string) $it['kind'], 'state' => $state, 'ref' => (string) $it['ref'],
            'expiresIn' => min(max(0, (int) strtotime((string) $it['expires_at']) - time()), max(0, $holdLeft))];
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
    $bid   = (int) $b['id'];
    $super = Auth::isSuperadmin();
    /* pg2: nothing below writes the session - this browser's other requests (reload, the
       ticket) must not wait behind a bank call on PHP's session lock */
    if (session_status() === PHP_SESSION_ACTIVE) {
        session_write_close();
    }

    if ($action === 'status') {
        Security::requireRateLimit('paylive_status', $ip, 200, 300);
        $sref = strtoupper(Security::clean((string) ($in['ref'] ?? ''), 40));
        if ($sref !== '' && (string) $b['status'] === 'pending' && PayIntents::ready()) {
            $si = PayIntents::byRef($sref);
            if ($si !== null && (int) ($si['booking_id'] ?? 0) === $bid && (string) $si['kind'] === 'upi_pre') {
                PayIntents::promote((int) $si['id']);       // the sheet shows it: a real attempt now
            }
        }
        if ((string) $b['status'] === 'pending' && PayIntents::ready() && paylive_icici()) {
            foreach (PayIntents::askable($bid) as $it) {
                if ((string) $it['provider'] !== 'icici' || !PayIntents::claimCheck((int) $it['id'], 4)) {
                    continue;
                }
                $st = icici_status_check((string) $it['ref'], 6, true);
                PayIntents::note((int) $it['id'], $st['code'] !== '' ? $st['code'] : $st['state']);
                icici_apply_status((string) $it['ref'], $st, 'STATUS');
                break;                                   // one bank question per poll
            }
            $b = BookingService::findByPnr($pnr) ?? $b;
        }
        $money = PayIntents::moneyState($bid);
        $last  = PayIntents::latestFor($bid);
        $exp   = strtotime((string) ($b['expires_at'] ?? ''));
        $hold  = $exp !== false ? max(0, $exp - time()) : 0;
        Response::success([
            'status'    => (string) $b['status'],
            'proof'     => SmartPay::hasProof($bid),
            'expiresIn' => $hold,
            'paid'      => $money === 'paid' || (string) $b['status'] === 'confirmed',
            'held'      => $money === 'held' && (string) $b['status'] !== 'confirmed',
            'uat'       => $last !== null && (string) $last['env'] !== 'production',
            'intent'    => paylive_intent($last, $exp !== false ? $hold : 86400),
        ]);
    }

    if ($action === 'upi' || $action === 'open') {
        $prefetch = $action === 'upi' && !empty($in['prefetch']);
        if ($action === 'open') {
            Security::requireRateLimit('paylive_open', $ip, 30, 600);
        } elseif ($prefetch) {
            Security::requireRateLimit('paylive_pre', $ip, 20, 600);   // page views never use up the taps' bucket
        } else {
            Security::requireRateLimit('paylive_upi', $ip, 12, 600);
        }
        if ((string) $b['status'] !== 'pending' || (int) ($b['is_cod'] ?? 0) === 1) {
            Response::error('This booking cannot be paid online now.', 409);
        }
        /* pg2 review: money already on its way (a proof, or a QR / bank page the bank says is paid):
           never a second charge from another tab or phone */
        if (SmartPay::hasProof($bid) || PayIntents::moneyState($bid) !== '') {
            Response::error('This booking already has a payment - it is being confirmed. Please do not pay again.', 409);
        }
        require_once INCLUDE_PATH . '/payqr.php';
        if (!in_array('icici', PaymentAdapters::enabledKeys(), true) || !Settings::getBool('icici_upi_qr_on', true)
            || !PayIntents::ready() || !paylive_icici() || PayQr::isNepalSale($b) || (icici_is_uat() && !$super)) {
            Response::error('Instant UPI is not switched on.', 409);
        }
        $amount = icici_amount_for($b);
        if (abs(PaymentAdapters::due($b) - (float) $amount) > 0.009) {
            Response::error('Part of this booking is already paid - use the QR below.', 409);
        }
        if (!$prefetch) {
            /* pg2: never lose the seat while paying. qh1: kept as long as the QR can be paid (an hour) */
            HoldRelease::keepForGateway($bid, intdiv(PayIntents::QR_SECONDS, 60));
        }
        $holdLeft = paylive_hold_left($bid);
        if ($holdLeft < 120) {
            Response::error('The hold time is almost over - please pay with the QR below and send the UTR.', 409);
        }
        if ($action === 'open') {
            $it = PayIntents::byRef(strtoupper(Security::clean((string) ($in['ref'] ?? ''), 40)));
            if ($it === null || (int) ($it['booking_id'] ?? 0) !== $bid || (string) $it['state'] !== 'open'
                || !in_array((string) $it['kind'], ['upi_qr', 'upi_pre'], true)) {
                Response::error('This QR is no longer open.', 410);
            }
        } else {
            $it = PayIntents::openQr($bid);
            if ($it === null || abs((float) $it['amount'] - (float) $amount) > 0.009
                || strtotime((string) $it['expires_at']) < time() + 90 || (string) ($it['upi'] ?? '') === '') {
                $ref = icici_txn_for_booking($bid, 'Q');
                $q   = icici_generate_upi_qr($ref, $amount, (string) ($b['contact_email'] ?? ''));
                if ($q === null) {
                    Response::error('The bank did not give a QR just now - please use the QR below.', 502);
                }
                /* the QR never outlives the hold: HoldRelease keeps the seat only while it is open.
                   pg2 review: fetched while the page was idle = 'upi_pre' until the tap */
                PayIntents::create($bid, 'icici', $prefetch ? 'upi_pre' : 'upi_qr', $ref, (float) $amount, (string) ICICI_ENVIRONMENT, $q['upi'],
                    max(120, min($q['expiresAt'], time() + $holdLeft) - time()));
                $it = PayIntents::byRef($ref);
                PayEvents::log($bid, $pnr, 'icici_qr');
            }
        }
        if ($it === null) {
            Response::error('Could not start the payment.', 500);
        }
        if (!$prefetch) {
            /* the tap: the QR becomes a real attempt; the hold may just have grown, so the open QR
               stays payable as long - never past its own hour */
            PayIntents::promote((int) $it['id']);
            PayIntents::extend((int) $it['id'], time() + $holdLeft, (int) strtotime((string) $it['created_at']) + PayIntents::QR_SECONDS);
            $it = PayIntents::byRef((string) $it['ref']) ?? $it;
            if (empty($in['again'])) {
                PayEvents::log($bid, $pnr, 'pl_open');
                PayEvents::log($bid, $pnr, 'pl_app_' . paylive_app((string) ($in['app'] ?? 'any')));
            }
        }
        $left = min(max(0, (int) strtotime((string) $it['expires_at']) - time()), $holdLeft);
        if ($action === 'open') {
            Response::success(['ref' => (string) $it['ref'], 'expiresIn' => $left]);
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
            'expiresIn' => $left,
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
