<?php
/**
 * =====================================================================
 *  /api/asset-map.php — which file does the app really load? (speed1, 1 Dec 2026)
 *
 *  GET -> { ok, pipe, map: { "/assets/js/05-router.js": "/assets/m/3f9c2a71b0-05-router.js?v=3f9c2a71b0", … } }
 *
 *  The page (index.php, includes/assetpipe.php) names every script and
 *  stylesheet by its content. sw.js asks this once, when a new worker
 *  installs, and stores exactly those files - a file that did not change
 *  since the last deploy is already on the phone and is not downloaded again.
 *
 *  Public, read-only, no input, no session data: the map of the files
 *  sw.js itself lists; 04-i18n.js is named for the phone's language
 *  (cookie shg_lang, else Accept-Language - AssetPipe::pageLang). An empty map (the switch asset_pipe_on is 0, or
 *  anything failed) makes the worker fall back to its own stamped list.
 * =====================================================================
 */

declare(strict_types=1);

require_once __DIR__ . '/_init.php';

/* speed2: the worker asks WITH the cookies (shg_lang names the phone's language file). Nothing
   here needs the session - let go of its lock at once, so an AI answer or a booking running in
   the same session does not make the worker wait (and fall back to its stamped list). */
if (session_status() === PHP_SESSION_ACTIVE) {
    session_write_close();
}

try {
    if (($_SERVER['REQUEST_METHOD'] ?? 'GET') !== 'GET') {
        Response::error('GET only.', 405);
    }
    Security::requireRateLimit('asset_map', Security::clientIp(), 60, 60);
    require_once INCLUDE_PATH . '/assetpipe.php';
    $map = [];
    try {
        $map = AssetPipe::precacheMap();
    } catch (Throwable $e) {
        Logger::exception($e);
    }
    header('Cache-Control: no-store');
    Response::json(['ok' => true, 'pipe' => AssetPipe::PIPE_VER, 'map' => (object) $map]);
} catch (Throwable $e) {
    Logger::exception($e);
    Response::error('Could not read the asset map.', 500);
}
