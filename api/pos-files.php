<?php
/**
 * GET /api/pos-files.php - what the Windows app needs to stay up to date by itself (ec1, 2 Jan 2027).
 * The app carries the /pos/ page inside, so it opens with no internet; until now a change of the page reached it only with a new
 * installer. It now asks here, takes the newer page, checks each file's hash, and uses it the next time the page opens.
 *   v      the page's number (pos/sw.js)
 *   files  [{path, name, sha}]   the page's own files, all public already
 *   app    {version, sha, size, url, must} of the newest installer (downloads/app.json, written when one is uploaded), or null
 * Public and read-only: nothing here that is not on the site for everybody.
 */
declare(strict_types=1);
require_once __DIR__ . '/_init.php';
try {
    header('Cache-Control: no-cache');
    $v = preg_match("/var V = 'pos-(\d+)'/", (string) @file_get_contents(ROOT_PATH . '/pos/sw.js'), $m) === 1 ? (int) $m[1] : 0;
    $files = [];
    foreach (['index.html', 'pos.css', 'act.css', 'pos.js', 'qr.js', 'board.js', 'link.js', 'act.js', 'easy.js', 'kiosk.html', 'logo-bw.png', 'icon-192.png', 'icon-512.png', 'manifest.webmanifest', 'pos-printer.js'] as $n) {
        $path = $n === 'pos-printer.js' ? '/assets/js/pos-printer.js' : '/pos/' . $n;
        $sha  = @hash_file('sha256', ROOT_PATH . $path);
        if ($sha === false) {
            Response::error('not ready', 503);
        }
        $files[] = ['path' => $path, 'name' => $n, 'sha' => $sha];
    }
    $app = null;
    $j   = json_decode((string) @file_get_contents(ROOT_PATH . '/downloads/app.json'), true);
    if (is_array($j) && preg_match('/^\d+\.\d+\.\d+$/', (string) ($j['version'] ?? '')) === 1 && preg_match('/^[0-9a-f]{64}$/', (string) ($j['sha'] ?? '')) === 1
        && (int) ($j['size'] ?? 0) > 0 && (int) @filesize(ROOT_PATH . '/downloads/S-Hari-POS-Setup.exe') === (int) $j['size']) {
        $app = ['version' => (string) $j['version'], 'sha' => (string) $j['sha'], 'size' => (int) $j['size'], 'url' => '/downloads/S-Hari-POS-Setup.exe', 'must' => !empty($j['must'])];
    }
    Response::success(['v' => $v, 'files' => $files, 'app' => $app]);
} catch (Throwable $e) {
    Response::serverError($e);
}
