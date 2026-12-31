<?php
/**
 * cron/backup.php — a pure-PHP database dump (no mysqldump needed).
 *
 * Writes a gzipped .sql to /backup and keeps the most recent N. Runs on
 * shared hosting where shell access to mysqldump is unavailable.
 * Recommended: daily.
 */
declare(strict_types=1);
require __DIR__ . '/_cron.php';

/* bk1 (1 Jan 2027): one dump engine for the nightly file and the Backup page (includes/dbdump.php): one moment in time,
   every table, the triggers, the newest backup_keep files kept, and a row in `backups`. */
require_once INCLUDE_PATH . '/dbdump.php';
$r = DbDump::run('cron');
foreach (glob(BACKUP_PATH . '/backup_*.sql.gz.part') ?: [] as $stale) {
    if (filemtime($stale) < time() - 6 * 3600) { @unlink($stale); }   // left behind by a killed run
}
if (!$r['ok']) {
    cron_done(['error' => (string) ($r['error'] ?? 'dump failed')], false);
    exit(1);
}
cron_done(['file' => $r['file'], 'sizeKB' => (int) round($r['size'] / 1024), 'tables' => $r['tables'], 'rows' => $r['rows']]);
