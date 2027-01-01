<?php
/**
 * includes/restorecheck.php - tc1 (1 Jan 2027): proves that a backup file really opens.
 *
 * It loads the file into a SEPARATE database (<DB_NAME>_restore_check), counts every table against the file, and drops
 * that database again. The live database is only read, for the comparison. Started from the Backup page or weekly by
 * cron, through includes/backupjob.php (one backup job at a time).
 * One-time setup by the server's root, because the site's own login may not make databases:
 *   GRANT ALL PRIVILEGES ON `shari\_restore\_check`.* TO 'shariuser'@'localhost';
 */
declare(strict_types=1);
if (!defined('SHG_APP')) { http_response_code(403); exit('Forbidden'); }

final class RestoreCheck
{
    public const KEY = 'restore_check_last';   // tables the owner knows, shown with their counts
    private const SHOW = ['bookings', 'payments', 'booking_seats', 'admins'];

    public static function dbName(): string { return DB_NAME . '_restore_check'; }

    /** @return array<string, mixed> the last result, [] = never */
    public static function last(): array
    {
        $v = Settings::get(self::KEY, []);
        $v = is_string($v) ? json_decode($v, true) : $v;
        return is_array($v) ? $v : [];
    }

    /** @return array{ok: bool, file: string, error?: string, tables?: int, rows?: int, triggers?: int, secs?: int, counts?: array<string, int>, newest?: string} */
    public static function run(string $file = ''): array
    {
        require_once __DIR__ . '/dbdump.php';
        $path = $file === '' ? (string) (DbDump::latest()['path'] ?? '') : BACKUP_PATH . '/' . $file;
        $file = basename($path);
        $t0   = time();
        try {
            if (preg_match('/^backup_\d{8}_\d{6}\.sql\.gz$/', $file) !== 1 || !is_readable($path)) {
                throw new RuntimeException('No readable backup file.');
            }
            $r = self::load($path);
        } catch (Throwable $e) {
            Logger::exception($e, 'restore-check');
            $r = ['ok' => false, 'error' => mb_substr($e->getMessage(), 0, 200)];
        }
        $r += ['file' => $file, 'at' => date('Y-m-d H:i:s'), 'secs' => time() - $t0];
        Settings::set(self::KEY, $r, 'json', 'backup', false);
        Settings::flush();
        return $r;
    }

    private static function load(string $path): array
    {
        $db = self::dbName();
        if ($db === DB_NAME || !str_ends_with($db, '_restore_check') || preg_match('/^\w+$/', $db) !== 1) {
            throw new RuntimeException('Refusing: wrong check database name.');
        }
        $pdo = new PDO('mysql:host=' . DB_HOST . ';charset=' . DB_CHARSET, DB_USER, DB_PASS, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION, PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
            PDO::MYSQL_ATTR_MULTI_STATEMENTS => false,   // one statement a call: nothing can hide behind an allowed one
            PDO::MYSQL_ATTR_INIT_COMMAND => 'SET NAMES ' . DB_CHARSET]);
        $need = (float) Database::scalar('SELECT SUM(data_length + index_length) FROM information_schema.tables WHERE table_schema = DATABASE()', [], 0) * 2;
        $dir  = (string) (Database::fetch('SELECT @@datadir AS d')['d'] ?? '');
        $free = @disk_free_space(@is_dir($dir) ? $dir : BACKUP_PATH);
        if ($free !== false && $free < $need + 2e9) { throw new RuntimeException('Not enough free disk space for the check.'); }
        $gz = false;
        try {
            $pdo->exec("DROP DATABASE IF EXISTS `$db`");
            $pdo->exec("CREATE DATABASE `$db` CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci");
            $pdo->exec("USE `$db`");
            $at = static function () use ($pdo, $db): void {
                if ($pdo->query('SELECT DATABASE()')->fetchColumn() !== $db) { throw new RuntimeException('Refusing: not in the check database.'); }
            };
            $at();
            $pdo->exec("SET SESSION sql_mode='NO_AUTO_VALUE_ON_ZERO', unique_checks=0, foreign_key_checks=0, autocommit=0");
            $gz = gzopen($path, 'rb');
            if ($gz === false) { throw new RuntimeException('The file does not open.'); }
            $want = []; $trig = 0; $end = ';'; $buf = ''; $done = false;
            $head = ''; $vals = []; $size = 0;
            $flush = static function () use (&$head, &$vals, &$size, $pdo): void {
                if ($vals !== []) { $pdo->exec($head . implode(',', $vals)); }
                $vals = []; $size = 0;
            };
            while (($line = gzgets($gz)) !== false) {
                if ($buf === '' && (trim($line) === '' || str_starts_with($line, '-- '))) { continue; }
                if ($buf === '' && preg_match('/^DELIMITER (\S+)\s*$/', $line, $m) === 1) { $end = $m[1]; continue; }
                $buf .= $line;
                if (!str_ends_with(rtrim($line, "\r\n"), $end)) { continue; }
                $sql = substr(rtrim($buf, "\r\n"), 0, -strlen($end));
                $buf = '';
                if (preg_match('/^INSERT INTO `(\w+)` \(/', $sql, $m) === 1) {   // one row a line; joined here, or two million statements take an hour
                    $p = (int) strpos($sql, ' VALUES (') + 8;
                    if ($head !== substr($sql, 0, $p) || $size > 800000 || count($vals) >= 400) { $flush(); $head = substr($sql, 0, $p); }
                    $vals[] = substr($sql, $p);
                    $size  += strlen($sql);
                    $want[$m[1]] = ($want[$m[1]] ?? 0) + 1;
                    continue;
                }
                $flush();
                if (preg_match('/\b' . preg_quote(DB_NAME, '/') . '`?\s*\./i', $sql) === 1 && preg_match('/^CREATE\s.*\bVIEW\b/is', $sql) !== 1) { throw new RuntimeException('Unknown line in the file: it names the live database.'); }
                if (preg_match('/^CREATE TABLE `(\w+)`/', $sql, $m) === 1) { $want[$m[1]] = 0; }
                elseif (preg_match('/^CREATE\s+TRIGGER/i', $sql) === 1) { $trig++; }
                elseif (preg_match('/^CREATE\s.*\bVIEW\b/is', $sql) === 1 || preg_match('/^SET SQL_MODE/i', $sql) === 1) { continue; }   // a view names the live database; the mode is set above
                elseif (preg_match('/^(DROP (TABLE|TRIGGER) IF EXISTS `\w+`|SET (NAMES \w+|FOREIGN_KEY_CHECKS\s*=\s*[01]))$/i', $sql) !== 1) { throw new RuntimeException('Unknown line in the file: ' . mb_substr($sql, 0, 60)); }
                $done = preg_match('/^SET FOREIGN_KEY_CHECKS\s*=\s*1$/i', $sql) === 1;
                $pdo->exec($sql);
            }
            $flush();
            $pdo->exec('COMMIT');
            if ($buf !== '' || !$done) { throw new RuntimeException('The file is cut: its last line is missing.'); }
            $at();
            $bad = [];
            foreach ($want as $t => $n) {
                if ((int) $pdo->query("SELECT COUNT(*) FROM `$t`")->fetchColumn() !== $n) { $bad[] = $t; }
            }
            if ($bad !== []) { throw new RuntimeException('Rows are missing in: ' . implode(', ', array_slice($bad, 0, 5))); }
            if ($want === [] || !isset($want['bookings'], $want['payments'])) { throw new RuntimeException('The file has no bookings or payments table.'); }
            if (count($pdo->query('SHOW TRIGGERS')->fetchAll()) !== $trig) { throw new RuntimeException('The ledger locks (triggers) did not load.'); }
            return ['ok' => true, 'tables' => count($want), 'rows' => array_sum($want), 'triggers' => $trig,
                    'counts' => array_intersect_key($want, array_flip(self::SHOW)), 'newest' => (string) $pdo->query('SELECT MAX(created_at) FROM bookings')->fetchColumn()];
        } catch (PDOException $e) {
            if (in_array((int) ($e->errorInfo[1] ?? 0), [1044, 1142, 1227], true)) {
                throw new RuntimeException('The check database is not set up (see docs/RESTORE.md, "One-press check").', 0, $e);
            }
            throw $e;
        } finally {
            if (is_resource($gz)) { gzclose($gz); }
            try { $pdo->exec("DROP DATABASE IF EXISTS `$db`"); } catch (Throwable) { }
        }
    }
}
