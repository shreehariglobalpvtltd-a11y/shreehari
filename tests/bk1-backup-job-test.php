<?php
/**
 * tests/bk1-backup-job-test.php — bk1 (2 Dec 2026): the Backup page's slow
 * buttons run in the background, one at a time, and a dump is only ever
 * visible once it is complete.
 *
 *     php -c .claude/php-dev.ini tests/bk1-backup-job-test.php
 *
 * Local shari_test only. Restores setting backup_job and removes the dump it makes.
 */
declare(strict_types=1);
define('SHG_APP', true);
require_once dirname(__DIR__) . '/includes/bootstrap.php';
require_once INCLUDE_PATH . '/backupjob.php';
require_once INCLUDE_PATH . '/dbdump.php';
if (DB_NAME !== 'shari_test') { exit("Refusing to run: DB_NAME is not shari_test.\n"); }

$pass = 0; $fail = 0;
function check(string $l, bool $ok, string $extra = ''): void {
    global $pass, $fail;
    if ($ok) { $pass++; echo "  PASS  $l\n"; } else { $fail++; echo "  FAIL  $l" . ($extra !== '' ? " — $extra" : '') . "\n"; }
}
$root = dirname(__DIR__);
$prevJob = Settings::get('backup_job', null);
$made = [];

try {
    echo "-- 1. a dump appears only when complete --\n";
    $before = glob(BACKUP_PATH . '/backup_*.sql.gz') ?: [];
    $r = DbDump::run('manual', 0);
    check('DbDump::run works', $r['ok'] === true, json_encode($r));
    if ($r['ok']) { $made[] = $r['path']; }
    check('no .part file is left behind', (glob(BACKUP_PATH . '/backup_*.part') ?: []) === []);
    $gz = gzopen($r['path'], 'rb'); $tail = ''; while (!gzeof($gz)) { $tail = substr($tail . gzread($gz, 65536), -200); } gzclose($gz);
    check('the dump is a whole gzip that ends with the closing line', str_contains($tail, 'SET FOREIGN_KEY_CHECKS=1;'));
    check('latest() is that complete file', (DbDump::latest()['file'] ?? '') === basename($r['path']));
    $src = (string) file_get_contents(INCLUDE_PATH . '/dbdump.php');
    check('DbDump writes under .part and renames', str_contains($src, "\$part = \$file . '.part'") && str_contains($src, 'rename($part, $file)'));
    $cron = (string) file_get_contents($root . '/cron/backup.php');
    check('the nightly cron writes under .part and renames', str_contains($cron, "\$part = \$file . '.part'") && str_contains($cron, 'rename($part, $file)'));
    $fake = BACKUP_PATH . '/backup_29990101_000000.sql.gz.part';
    file_put_contents($fake, 'half');
    check('a .part file is never "the newest backup"', (DbDump::latest()['file'] ?? '') !== basename($fake) && !in_array(basename($fake), array_column(DbDump::listLocal(50), 'file'), true));
    @unlink($fake);

    echo "-- 2. the background job --\n";
    $cmd = BackupJob::command('run', 7);
    check('the command runs cron/backup-job.php with the action and admin id', str_contains($cmd, 'backup-job.php') && str_contains($cmd, 'run') && str_contains($cmd, ' 7'), $cmd);
    check('on Linux it is detached (nohup … &)', PHP_OS_FAMILY === 'Windows' || (str_starts_with($cmd, 'nohup ') && str_ends_with($cmd, '&')), $cmd);
    check('unknown action refused', BackupJob::start('rm', 1)['ok'] === false);

    $r2 = BackupJob::run('local', 3);
    if (!empty($r2['path'])) { $made[] = $r2['path']; }
    $st = BackupJob::state();
    check('a local job finishes as done with a message', ($r2['ok'] ?? false) && $st['state'] === 'done' && str_contains($st['msg'], 'Local backup made') && $st['by'] === 3, json_encode($st));
    check('no job running after it ends', BackupJob::running() === false);

    $h = fopen(BackupJob::lockPath(), 'c'); flock($h, LOCK_EX | LOCK_NB);
    check('while a job holds the lock: running() is true', BackupJob::running() === true);
    check('… a second start is refused', BackupJob::start('local', 1)['ok'] === false);
    check('… a second run() is refused', BackupJob::run('local', 1)['ok'] === false);
    flock($h, LOCK_UN); fclose($h);

    Settings::set('backup_job', (['state' => 'running', 'action' => 'run', 'by' => 1, 'started' => date('Y-m-d H:i:s'), 'finished' => '', 'msg' => '']), 'json', 'backup', false); Settings::flush();
    check('"running" with no lock (killed job) reads as failed', BackupJob::state()['state'] === 'failed');
    Settings::set('backup_job', (['state' => 'starting', 'action' => 'run', 'by' => 1, 'started' => date('Y-m-d H:i:s', time() - 600), 'finished' => '', 'msg' => '']), 'json', 'backup', false); Settings::flush();
    check('"starting" for 10 minutes with no job reads as failed', BackupJob::state()['state'] === 'failed' && str_contains(BackupJob::state()['msg'], 'did not start'));
    Settings::set('backup_job', (['state' => 'starting', 'action' => 'run', 'by' => 1, 'started' => date('Y-m-d H:i:s'), 'finished' => '', 'msg' => '']), 'json', 'backup', false); Settings::flush();
    check('a fresh "starting" stays starting', BackupJob::state()['state'] === 'starting');

    echo "-- 3. the page never does the slow work itself --\n";
    $page = (string) file_get_contents($root . '/admin/backup.php');
    check('admin/backup.php no longer calls GDrive::backupNow or DbDump::run', !str_contains($page, 'GDrive::backupNow(') && !str_contains($page, 'DbDump::run('));
    check('admin/backup.php starts BackupJob and shows its state', str_contains($page, 'BackupJob::start($act, $me)') && str_contains($page, 'BackupJob::state()'));
    $job = (string) file_get_contents($root . '/cron/backup-job.php');
    check('cron/backup-job.php refuses the web', str_contains($job, "PHP_SAPI !== 'cli'") && strpos($job, "PHP_SAPI !== 'cli'") < strpos($job, '_cron.php'));
    exec(escapeshellarg(PHP_BINARY) . ' -l ' . escapeshellarg($root . '/cron/backup-job.php') . ' 2>&1', $o, $rc);
    check('cron/backup-job.php lints', $rc === 0, implode(' ', $o));
} finally {
    foreach ($made as $f) { @unlink($f); }
    if ($prevJob === null) { Database::run("DELETE FROM settings WHERE skey = 'backup_job'"); } else { Settings::set('backup_job', $prevJob, 'json', 'backup', false); }
    Settings::flush();
}
echo "\n  $pass passed, $fail failed\n";
exit($fail === 0 ? 0 : 1);
