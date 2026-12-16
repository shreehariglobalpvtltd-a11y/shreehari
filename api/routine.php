<?php
/**
 * GET /api/routine.php — the coming departures of the 3-bus routine, for the
 * "कुन दिन कुन बस" box beside the booking form on the home page (owner,
 * 31 Oct 2026: "home page mai, ticket kinne aaspaas, customer lai pani thaha
 * hos kaile janchha").
 *
 * Read-only, public, no personal data: date, BUS 0N, direction, departure
 * time and the plate only once the office has entered it (BusRoutine hides
 * an XXXX placeholder). Trips the office switched off are left out, so the
 * box never offers a bus the search will not sell.
 */

declare(strict_types=1);
// wc1 SRV-1: no PHP session for this public read-only answer while api_stateless_on is on
define('SHG_STATELESS', true);
require_once __DIR__ . '/_init.php';
require_once INCLUDE_PATH . '/httpcache.php';
require_once INCLUDE_PATH . '/busroutine.php';

try {
    Security::requireRateLimit('routine', Security::clientIp(), 120, 60);   // 15 Nov 2026: per-IP ceiling

    $days = max(1, min(30, (int) ($_GET['days'] ?? 14)));
    Response::$publicCacheSeconds = 60;
    HttpCache::optIn();   // wc1 SRV-2: ETag / 304 while api_etag_on is on
    Response::success(BusRoutine::publicList($days));
} catch (Throwable $e) {
    Response::serverError($e);
}
