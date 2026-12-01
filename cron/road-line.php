<?php
/**
 * cron/road-line.php — keep each route's stored road line up to date on OUR
 * route engine (MAP-100 #26, map3, 2 Dec 2026).
 *
 *     40 3 * * * /usr/bin/php /path/to/public_html/cron/road-line.php >> logs/road-line.log 2>&1
 *
 * For every active route whose line is out of date (RouteGeo::stale: built
 * elsewhere, stops changed, a stop off the line), ask our engine for a new
 * one - one leg per pair of stops, so the one-thread engine is never held
 * long - and keep it only when RouteGeo::accept() passes. Every outcome is
 * audited; a stored line keeps the old polyline in the audit for rollback.
 *
 *   --route=ID  one route only
 *   --dry       check and audit, store nothing
 *   --force     rebuild even a fresh line (still only when the checks pass)
 *
 * Switch road_line_auto_on: 1 (default) = store a line that passes, 0 = audit
 * only ("shadow"). Not at :05 (health heartbeat) or :17 (nav-live purge).
 * CLI only; one run at a time; a time budget so it never runs into the day.
 */
declare(strict_types=1);
require __DIR__ . '/_cron.php';
require_once INCLUDE_PATH . '/routegeo.php';

if (PHP_SAPI !== 'cli') {
    cron_done(['skipped' => 'cli only']);
    exit;
}
Settings::flush();
$route = 0; $dry = false; $force = false;
foreach (array_slice($argv ?? [], 1) as $a) {
    if (preg_match('/^--route=(\d+)$/', $a, $m) === 1) { $route = (int) $m[1]; }
    if ($a === '--dry') { $dry = true; }
    if ($a === '--force') { $force = true; }
}
$write = !$dry && Settings::getBool('road_line_auto_on', true);

$lock = @fopen(LOG_PATH . '/road-line.lock', 'c');
if ($lock === false || !flock($lock, LOCK_EX | LOCK_NB)) {
    cron_done(['skipped' => 'another run is going']);
    exit;
}
$out = ['write' => $write, 'routes' => []];
try {
    $ids = $route > 0 ? [$route] : array_map('intval', array_column(Database::fetchAll('SELECT id FROM routes WHERE is_active = 1 ORDER BY id'), 'id'));
    $deadline = time() + 300;
    foreach ($ids as $rid) {
        if (time() + 60 > $deadline) {
            $out['routes'][$rid] = ['status' => 'skipped', 'why' => ['time budget']];
            continue;
        }
        try {
            $out['routes'][$rid] = RouteGeo::autoRebuild($rid, $write, $force);
        } catch (Throwable $e) {
            $out['routes'][$rid] = ['status' => 'failed', 'why' => [substr($e->getMessage(), 0, 200)]];
        }
    }
} finally {
    flock($lock, LOCK_UN);
    fclose($lock);
}
cron_done($out);
