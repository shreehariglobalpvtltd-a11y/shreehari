<?php
/**
 * =====================================================================
 *  GET /api/v2/admin/monitor (sec1, 3 Dec 2026; switch api_v2_monitor_on,
 *  perm dashboard.view): the numbers cron/api-monitor.php judges - v2 answers
 *  of the last window, 5xx / 4xx / 429 / slow, p95, the worst paths - and the
 *  two health incidents it keeps. Read only; counts and paths, never a caller.
 * =====================================================================
 */

declare(strict_types=1);

if (!defined('SHG_APP')) {
    http_response_code(403);
    exit('Forbidden');
}

require_once INCLUDE_PATH . '/apimonitor.php';

function v2_monitor(array $ctx): array
{
    $s = ApiMonitor::scan();
    $inc = [];
    foreach (Database::fetchAll('SELECT dedupe_key, severity, status, title, occurrences, last_seen_at FROM health_incidents WHERE dedupe_key IN (:a, :b)',
        ['a' => ApiMonitor::KEY_ERRORS, 'b' => ApiMonitor::KEY_SLOW]) as $r) {
        $inc[] = ['key' => (string) $r['dedupe_key'], 'severity' => (string) $r['severity'], 'status' => (string) $r['status'],
            'title' => (string) $r['title'], 'occurrences' => (int) $r['occurrences'], 'last_seen_at' => (string) $r['last_seen_at']];
    }
    return ['window' => ApiMonitor::limits(), 'stats' => $s, 'incidents' => $inc];
}
