<?php
/**
 * cron/backup-job.php — bk1 (2 Dec 2026): one backup started from the Backup
 * page, run here in the background (includes/backupjob.php says why).
 *
 *     php cron/backup-job.php run   <adminId>   # dump if needed + copy to Google Drive
 *     php cron/backup-job.php local <adminId>   # dump on the server only
 *     php cron/backup-job.php check <adminId>   # does the newest backup open? loads it into a separate database, then drops that
 *
 * Command line only - never over the web, not even with the cron token.
 */
declare(strict_types=1);

if (PHP_SAPI !== 'cli') {
    http_response_code(403);
    exit('Forbidden');
}
require __DIR__ . '/_cron.php';
require_once INCLUDE_PATH . '/backupjob.php';

@set_time_limit(0);
$action = (string) ($argv[1] ?? '');
$by     = (int) ($argv[2] ?? 0);
if (!in_array($action, BackupJob::ACTIONS, true)) {
    fwrite(STDERR, "usage: php cron/backup-job.php run|local|check <adminId>\n");
    exit(2);
}
$r = BackupJob::run($action, $by);
cron_done(['action' => $action] + array_intersect_key($r, array_flip(['ok', 'file', 'size', 'encrypted', 'error'])), (bool) ($r['ok'] ?? false));
