<?php
/**
 * =====================================================================
 *  /api/promos.php — today's home-screen offers / festival strip
 *  (wc1 MK2, 2 Dec 2026).
 *
 *  GET ?c=IN|NP  → { on, items: [{ id, kind, text{ne,hi,en}, until,
 *                    untilBs, cta, dir, town, offer{type,amt,max,min,ahead}|null }] }
 *
 *  Public and the same for everyone with the same ?c, so the answer is
 *  cacheable for 5 minutes. promo_strip_on = 0 → { on:false, items:[] }.
 *  Read-only: the discount itself is still decided at quote / sale time.
 * =====================================================================
 */

declare(strict_types=1);
require_once __DIR__ . '/_init.php';
require_once INCLUDE_PATH . '/promostrip.php';

try {
    Response::$publicCacheSeconds = 300;
    if (!PromoStrip::on()) {
        Response::success(['on' => false, 'items' => []]);
    }
    $c = strtoupper(Security::clean((string) ($_GET['c'] ?? ''), 2));
    Response::success(['on' => true, 'items' => PromoStrip::active(null, $c)]);
} catch (Throwable $e) {
    Response::serverError($e);
}
