<?php
/**
 * =====================================================================
 *  DbDump — a database backup on demand (5 Oct 2026)
 *
 *  The same pure-PHP dump cron/backup.php writes every night (gzipped SQL
 *  in BACKUP_PATH, newest backup_keep kept), callable from the Backup page
 *  and the Google Drive upload when no fresh nightly file exists. Records
 *  the dump in `backups` with the right column types (the nightly job's
 *  insert has been failing quietly: it put 'cron' into a number column).
 * =====================================================================
 */

declare(strict_types=1);

if (!defined('SHG_APP')) {
    http_response_code(403);
    exit('Forbidden');
}

final class DbDump
{
    private function __construct() {}

    /**
     * @return array{ok:bool, file:string, path:string, size:int, tables:int, rows:int, error?:string}
     */
    public static function run(string $trigger = 'manual', ?int $by = null): array
    {
        @set_time_limit(PHP_SAPI === 'cli' ? 0 : 900);
        ensureDir(BACKUP_PATH);
        $file = BACKUP_PATH . '/backup_' . date('Ymd_His') . '.sql.gz';
        $part = $file . '.part';   // bk1: written under .part, renamed only when complete - a cut dump is never "the newest backup"
        $gz   = @gzopen($part, 'wb9');
        if ($gz === false) {
            return ['ok' => false, 'file' => '', 'path' => '', 'size' => 0, 'tables' => 0, 'rows' => 0, 'error' => 'cannot write to the backup folder'];
        }
        $rows = 0;
        $pdo  = Database::pdo();
        try {
            /* bk1 (1 Jan 2027): every table as it was at ONE moment - a ticket sold while the dump runs is in it whole or not at all */
            $pdo->exec('SET TRANSACTION ISOLATION LEVEL REPEATABLE READ');
            $pdo->exec('START TRANSACTION WITH CONSISTENT SNAPSHOT');
            gzwrite($gz, "-- S Hari Global database backup\n-- " . date('c') . " ({$trigger})\nSET NAMES utf8mb4;\nSET SQL_MODE='NO_AUTO_VALUE_ON_ZERO';\nSET FOREIGN_KEY_CHECKS=0;\n\n");
            $tables = Database::fetchAll('SHOW TABLES');
            foreach ($tables as $t) {
                $table  = str_replace('`', '', (string) array_values($t)[0]);
                $create = Database::fetch('SHOW CREATE TABLE `' . $table . '`');
                $ddl    = $create['Create Table'] ?? ($create['Create View'] ?? '');
                gzwrite($gz, "DROP TABLE IF EXISTS `{$table}`;\n{$ddl};\n\n");
                if (isset($create['Create View'])) {
                    continue;
                }
                /* bk1: pages in key order (no row twice, none missed); one numeric key walks on from the last id, which a million-row table needs */
                $pk = Database::fetchAll("SHOW KEYS FROM `{$table}` WHERE Key_name = 'PRIMARY'");
                usort($pk, static fn(array $a, array $b): int => (int) $a['Seq_in_index'] <=> (int) $b['Seq_in_index']);
                $keys  = array_map(static fn(array $k): string => '`' . $k['Column_name'] . '`', $pk);
                $order = $keys !== [] ? ' ORDER BY ' . implode(',', $keys) : '';
                $walk  = '';
                if (count($pk) === 1) {
                    $type = (string) (Database::fetch("SHOW COLUMNS FROM `{$table}` LIKE '" . str_replace(['_', '%'], ['\\_', '\\%'], (string) $pk[0]['Column_name']) . "'")['Type'] ?? '');
                    $walk = preg_match('/^(tiny|small|medium|big)?int/i', $type) === 1 ? (string) $pk[0]['Column_name'] : '';
                }
                $last = null;
                for ($offset = 0; ; $offset += 500) {
                    $data = $walk !== ''
                        ? Database::fetchAll("SELECT * FROM `{$table}`" . ($last !== null ? " WHERE `{$walk}` > {$last}" : '') . $order . ' LIMIT 500')
                        : Database::fetchAll("SELECT * FROM `{$table}`{$order} LIMIT 500 OFFSET {$offset}");
                    if ($data === []) {
                        break;
                    }
                    if ($walk !== '') {
                        $last = preg_replace('/[^0-9-]/', '', (string) $data[count($data) - 1][$walk]);
                    }
                    foreach ($data as $r) {
                        $cols = implode(',', array_map(static fn ($c) => '`' . $c . '`', array_keys($r)));
                        $vals = implode(',', array_map(static fn ($v) => $v === null ? 'NULL'
                            : "'" . str_replace(["\\", "'", "\n", "\r"], ["\\\\", "\\'", "\\n", "\\r"], (string) $v) . "'", array_values($r)));
                        gzwrite($gz, "INSERT INTO `{$table}` ({$cols}) VALUES ({$vals});\n");
                        $rows++;
                    }
                }
                gzwrite($gz, "\n");
            }
            /* bk1: the triggers (the ledger journal and its no-change locks), last, so loading the rows does not fire them */
            foreach (Database::fetchAll('SHOW TRIGGERS') as $tr) {
                $name = str_replace('`', '', (string) $tr['Trigger']);
                $def  = (string) (Database::fetch("SHOW CREATE TRIGGER `{$name}`")['SQL Original Statement'] ?? '');
                $def  = (string) preg_replace('/^CREATE\s+DEFINER\s*=\s*\S+\s+/i', 'CREATE ', $def);
                if ($def !== '') {
                    gzwrite($gz, "DROP TRIGGER IF EXISTS `{$name}`;\nDELIMITER ;;\n{$def};;\nDELIMITER ;\n");
                }
            }
            gzwrite($gz, "SET FOREIGN_KEY_CHECKS=1;\n");
            $pdo->exec('COMMIT');
        } catch (Throwable $e) {
            try { $pdo->exec('ROLLBACK'); } catch (Throwable) { }
            gzclose($gz);
            @unlink($part);
            Logger::exception($e, 'backup');
            return ['ok' => false, 'file' => '', 'path' => '', 'size' => 0, 'tables' => 0, 'rows' => 0, 'error' => 'dump failed: ' . $e->getMessage()];
        }
        gzclose($gz);
        if (!@rename($part, $file)) {
            @unlink($part);
            return ['ok' => false, 'file' => '', 'path' => '', 'size' => 0, 'tables' => 0, 'rows' => 0, 'error' => 'cannot finish the backup file'];
        }
        $size = (int) (@filesize($file) ?: 0);

        $keep = max(3, Settings::getInt('backup_keep', 14));
        $all  = glob(BACKUP_PATH . '/backup_*.sql.gz') ?: [];
        rsort($all);
        foreach (array_slice($all, $keep) as $old) {
            @unlink($old);
        }
        try {
            Database::insert('backups', [
                'filename' => basename($file), 'file_size' => $size, 'table_count' => count($tables),
                'row_count' => $rows, 'trigger_type' => $trigger === 'cron' ? 'cron' : 'manual',
                'created_by' => $by, 'status' => 'success', 'note' => $trigger,
            ]);
        } catch (Throwable $ignored) {
        }
        return ['ok' => true, 'file' => basename($file), 'path' => $file, 'size' => $size, 'tables' => count($tables), 'rows' => $rows];
    }

    /** Newest local backup file (nightly or manual), or null. */
    public static function latest(): ?array
    {
        $all = glob(BACKUP_PATH . '/backup_*.sql.gz') ?: [];
        rsort($all);
        foreach ($all as $f) {
            if (is_readable($f) && (int) @filesize($f) > 0) {
                return ['file' => basename($f), 'path' => $f, 'size' => (int) filesize($f), 'mtime' => (int) filemtime($f)];
            }
        }
        return null;
    }

    /** @return list<array{file:string,size:int,mtime:int}> newest first */
    public static function listLocal(int $max = 20): array
    {
        $all = glob(BACKUP_PATH . '/backup_*.sql.gz') ?: [];
        rsort($all);
        $out = [];
        foreach (array_slice($all, 0, $max) as $f) {
            $out[] = ['file' => basename($f), 'size' => (int) @filesize($f), 'mtime' => (int) @filemtime($f)];
        }
        return $out;
    }
}
