<?php
/**
 * api/build.php - which build is the server running?  {"ok":true,"v":"shg-v355"}
 *
 * tk1 (5 Dec 2026). Asked by assets/js/44-appver.js (staff pages) when the
 * screen comes back to the front and every few minutes. Public on purpose:
 * the same label is readable in /sw.js. No bootstrap, no session, no
 * database - it must stay the cheapest request the app makes.
 * (Not api/app-version.php: that one is the native apps' APK version.)
 */

declare(strict_types=1);

require_once dirname(__DIR__) . '/includes/appbuild.php';

header('Content-Type: application/json; charset=utf-8');
header('Cache-Control: no-store, max-age=0');
header('X-Content-Type-Options: nosniff');

if (($_SERVER['REQUEST_METHOD'] ?? 'GET') !== 'GET') {
    http_response_code(405);
    echo '{"ok":false}';
    exit;
}

$v = AppBuild::current();
echo json_encode(['ok' => $v !== '', 'v' => $v]);
