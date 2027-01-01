<?php
/**
 * includes/backupjob.php — bk1 (2 Dec 2026): the Backup page's two slow buttons
 * ("Back up to Google Drive now", "Make a backup on the server") run in the
 * background, never inside the web request.
 *
 * Why: a full dump takes 10+ minutes. Inside the page it hit nginx's 60 s limit
 * (504) while PHP kept going with the admin's session locked, so every later
 * request of that session queued; on 2 Dec 18 of the 24 PHP workers were stuck
 * behind one press, and the half-written dump became the "newest backup".
 *
 * How: the page starts `php cron/backup-job.php <run|local> <adminId>` detached
 * and answers at once. One job at a time (flock on backup/.job.lock). The job's
 * state lives in setting backup_job (JSON) so the page can show it.
 */
declare(strict_types=1);

final class BackupJob
{
    public const ACTIONS = ['run', 'local', 'check'];   // tc1: check = does the newest backup open? (includes/restorecheck.php)

    public static function lockPath(): string
    {
        return BACKUP_PATH . '/.job.lock';
    }

    /** @return array{state:string, action:string, by:int, started:string, finished:string, msg:string} */
    public static function state(): array
    {
        $s = Settings::get('backup_job', []);
        $s = is_string($s) ? json_decode($s, true) : $s;
        $s = is_array($s) ? $s : [];
        $out = [
            'state'    => (string) ($s['state'] ?? ''),
            'action'   => (string) ($s['action'] ?? ''),
            'by'       => (int) ($s['by'] ?? 0),
            'started'  => (string) ($s['started'] ?? ''),
            'finished' => (string) ($s['finished'] ?? ''),
            'msg'      => (string) ($s['msg'] ?? ''),
        ];
        // a job that says "running" but holds no lock died (server restart, kill): say so
        if ($out['state'] === 'running' && !self::running()) {
            $out['state'] = 'failed';
            $out['msg']   = $out['msg'] !== '' ? $out['msg'] : 'stopped before it finished';
        }
        // asked to start, but nothing picked it up within 2 minutes
        if ($out['state'] === 'starting' && !self::running() && (strtotime($out['started']) ?: 0) < time() - 120) {
            $out['state'] = 'failed';
            $out['msg']   = 'the background job did not start';
        }
        return $out;
    }

    /** True while a job holds the lock. */
    public static function running(): bool
    {
        if (!is_file(self::lockPath())) {
            return false;
        }
        $h = @fopen(self::lockPath(), 'c');
        if ($h === false) {
            return false;
        }
        $free = flock($h, LOCK_EX | LOCK_NB);
        if ($free) {
            flock($h, LOCK_UN);
        }
        fclose($h);
        return !$free;
    }

    private static function save(array $s): void
    {
        Settings::set('backup_job', $s, 'json', 'backup', false);
        Settings::flush();
    }

    /** The command line the page runs (testable). */
    public static function command(string $action, int $by): string
    {
        $php = PHP_BINDIR . DIRECTORY_SEPARATOR . (PHP_OS_FAMILY === 'Windows' ? 'php.exe' : 'php');
        if (!is_file($php)) {
            $php = 'php';
        }
        $script = ROOT_PATH . '/cron/backup-job.php';
        $args   = escapeshellarg($script) . ' ' . escapeshellarg($action) . ' ' . (int) $by;
        if (PHP_OS_FAMILY === 'Windows') {
            return 'start /B "" ' . escapeshellarg($php) . ' ' . $args;
        }
        return 'nohup ' . escapeshellarg($php) . ' -d max_execution_time=0 ' . $args . ' > /dev/null 2>&1 &';
    }

    /**
     * Start a job in the background. Answers at once.
     *
     * @return array{ok:bool, error?:string}
     */
    public static function start(string $action, int $by): array
    {
        if (!in_array($action, self::ACTIONS, true)) {
            return ['ok' => false, 'error' => 'unknown job'];
        }
        if (self::running()) {
            return ['ok' => false, 'error' => 'A backup is already running — wait for it to finish.'];
        }
        ensureDir(BACKUP_PATH);
        self::save(['state' => 'starting', 'action' => $action, 'by' => $by, 'started' => date('Y-m-d H:i:s'), 'finished' => '', 'msg' => '']);
        $cmd = self::command($action, $by);
        if (PHP_OS_FAMILY === 'Windows') {
            $p = @popen($cmd, 'r');
            if ($p !== false) {
                pclose($p);
            }
        } else {
            @exec($cmd);
        }
        Logger::audit('backup.job_start', 'backup', $action, null, ['action' => $action], 'by admin #' . $by);
        return ['ok' => true];
    }

    /** CLI side: hold the lock, do the work, record the outcome. */
    public static function run(string $action, int $by): array
    {
        ensureDir(BACKUP_PATH);
        $h = fopen(self::lockPath(), 'c');
        if ($h === false || !flock($h, LOCK_EX | LOCK_NB)) {
            return ['ok' => false, 'error' => 'another backup job is running'];
        }
        $started = date('Y-m-d H:i:s');
        self::save(['state' => 'running', 'action' => $action, 'by' => $by, 'started' => $started, 'finished' => '', 'msg' => '']);
        try {
            if ($action === 'run') {
                require_once __DIR__ . '/gdrive.php';
                $r   = GDrive::backupNow('manual', $by ?: null);
                $msg = $r['ok'] ? 'Saved to Google Drive: ' . $r['file'] . ' (' . number_format(($r['size'] ?? 0) / 1024) . ' KB' . (!empty($r['encrypted']) ? ', encrypted' : '') . ')'
                                : 'Not saved: ' . ($r['error'] ?? '');
            } elseif ($action === 'check') {
                require_once __DIR__ . '/restorecheck.php';
                $r   = RestoreCheck::run();
                $msg = $r['ok'] ? 'ब्याकअप ठीक छ · The backup opens: ' . $r['file'] . ' (' . $r['tables'] . ' tables, ' . number_format($r['rows']) . ' rows, ' . $r['secs'] . ' s)'
                                : 'ब्याकअप खुलेन · The backup did not pass: ' . ($r['error'] ?? '');
                Logger::audit('backup.check', 'backup', $r['file'], null, $r, $by > 0 ? 'by admin #' . $by : 'weekly check');
                if (!$r['ok']) {
                    require_once __DIR__ . '/adminalerts.php';
                    AdminAlerts::push('backup_check', 'ब्याकअप जाँच फेल · Backup check failed', (string) ($r['error'] ?? ''), '/admin/backup.php', '💾', 'bkcheck:' . date('Y-m-d-H'));
                }
            } else {
                require_once __DIR__ . '/dbdump.php';
                $r   = DbDump::run('manual', $by ?: null);
                Logger::audit('backup.local', 'backup', $r['file'] ?? '', null, ['ok' => $r['ok']], 'by admin #' . $by);
                $msg = $r['ok'] ? 'Local backup made: ' . $r['file'] . ' (' . number_format($r['size'] / 1024) . ' KB, ' . $r['tables'] . ' tables, ' . number_format($r['rows']) . ' rows)'
                                : 'Backup failed: ' . ($r['error'] ?? '');
            }
        } catch (Throwable $e) {
            $r   = ['ok' => false, 'error' => $e->getMessage()];
            $msg = 'Backup failed: ' . $e->getMessage();
        }
        self::save(['state' => $r['ok'] ? 'done' : 'failed', 'action' => $action, 'by' => $by, 'started' => $started,
                    'finished' => date('Y-m-d H:i:s'), 'msg' => mb_substr($msg, 0, 300)]);
        flock($h, LOCK_UN);
        fclose($h);
        return $r;
    }
}
