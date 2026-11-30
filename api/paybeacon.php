<?php
/**
 * =====================================================================
 *  api/paybeacon.php — the pay sheet's funnel beacon (pg3-01, 30 Nov 2026).
 *
 *  The live data (1 Oct - 30 Nov 2026): 13 online UPI attempts, 0 paid, and
 *  payment_events held 2 rows ever, both bots. Nobody can say where people
 *  drop off. This endpoint lets the pay sheet say so:
 *
 *    POST JSON {pnr, k, kind, meta: {app, pl, sf, ms, act}}
 *      kind  sheet_open | app_tap | app_back | app_noapp | proof_sent | pay_ok |
 *            pay_fail | pay_pending | sheet_close | hold_end - the funnel only.
 *            pg2's pl_* names (pl_paid = the bank said paid) are written by the
 *            server alone and are never taken from here
 *      k     the ticket key of the PNR (the k on every ticket / pay link); the
 *            browser session that made the booking needs none
 *
 *  Sent with navigator.sendBeacon on visibilitychange:hidden / pagehide (iOS
 *  never fires unload). Fire and forget, so:
 *    · it ALWAYS answers 204, with no body - a wrong key, an unknown PNR, a
 *      full booking (PayEvents::BEACON_CAP rows) or a broken payload is
 *      dropped silently, never explained;
 *    · it does NOT include api/_init.php (PDF, QR, ticket builder, notifier),
 *      the same as api/events.php: a beacon must be the cheapest request here;
 *    · nothing a customer typed is stored: PayEvents keeps only allow-listed
 *      kinds and meta words from a short list per key (ms: at most 7 digits),
 *      and a funnel row has no IP and no browser string.
 *
 *  Switch: pay3_beacon_on (default on; 0 = every call is dropped). It changes
 *  nothing a customer sees. Nothing here can mark a booking paid.
 * =====================================================================
 */

declare(strict_types=1);

define('SHG_APP', true);
require_once dirname(__DIR__) . '/includes/bootstrap.php';
require_once INCLUDE_PATH . '/payevents.php';

/** Answer and stop. sendBeacon ignores the body. */
function paybeacon_done(): never
{
    if (!headers_sent()) {
        http_response_code(204);
        header('Cache-Control: no-store');
    }
    exit;
}

if (!Security::isPost()) {
    paybeacon_done();
}

try {
    $raw = file_get_contents('php://input', false, null, 0, 2001);
    PayEvents::beacon(is_string($raw) ? $raw : '');
} catch (Throwable $e) {
    // never surface a beacon failure
}

paybeacon_done();
