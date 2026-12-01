<?php
/**
 * =====================================================================
 *  GET /api/reminders.php[?pnr=&k=] — "बोल्ने सहायक" feed (wc1 B3, 2 Dec 2026)
 *
 *  What the server ALREADY sent (push / WhatsApp) about the caller's own
 *  bookings in the last 3 hours, so the app can read it aloud. It never
 *  decides anything new - no schedule, no cron (includes/voicefeed.php).
 *
 *    -> {on, now, poll, items:[{id, ev, pnr4, age, urgent, v:{stop, t, d, min, basis, text}}]}
 *
 *  Who: the signed-in customer (verified number = all its bookings,
 *  otherwise the PNRs this browser booked), or ONE booking by its keyed
 *  track link (?pnr=&k=, the same door as track.php). Anyone else gets an
 *  empty list - never somebody else's trip. No names, phones or amounts.
 *  Switch voice_remind_on = 0 -> {on:false, items:[]}.
 * =====================================================================
 */

declare(strict_types=1);
require_once __DIR__ . '/_init.php';
require_once INCLUDE_PATH . '/voicefeed.php';

try {
    if (!VoiceFeed::on()) {
        Response::success(['on' => false, 'now' => time(), 'poll' => 0, 'items' => []]);
    }

    Security::requireRateLimit('reminders', Security::clientIp(), 30, 60);

    $pnr   = strtoupper(Security::clean((string) ($_GET['pnr'] ?? ''), 40));
    $token = Security::clean((string) ($_GET['k'] ?? ''), 64);

    $ids  = $pnr !== '' ? VoiceFeed::keyedBookingIds($pnr, $token) : VoiceFeed::sessionBookingIds();
    $feed = VoiceFeed::feed($ids);

    header('Cache-Control: no-store');
    Response::success([
        'on'    => true,
        'now'   => time(),
        'poll'  => $feed['poll'],
        'items' => $feed['items'],
    ]);
} catch (Throwable $e) {
    Response::serverError($e);
}
