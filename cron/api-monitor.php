<?php
/**
 * cron/api-monitor.php — /api/v2 error rate + slow answers -> health incidents (sec1, 3 Dec 2026).
 *
 * Switch api_v2_monitor_on (default OFF = this run does nothing but stamp cron_runs).
 * Reads the tail of today's log (no database load) and opens / resolves the
 * incidents api_v2.errors and api_v2.slow on the Health page. OBSERVE ONLY:
 * it never sends a message and never changes anything else. includes/apimonitor.php
 * has the rules and the thresholds.
 *
 *   crontab (www-data), every 5 minutes - listed in deploy/VPS-SETUP.md section 7; add it at deploy
 *   (without it, turning api_v2_monitor_on ON gives only GET /api/v2/admin/monitor, no incidents):
 *     *\/5 * * * * /usr/bin/php /var/www/shreehariglobal.in/public_html/cron/api-monitor.php
 */
declare(strict_types=1);
require __DIR__ . '/_cron.php';
require_once INCLUDE_PATH . '/apimonitor.php';

$r = ApiMonitor::check();
cron_done($r, true);
