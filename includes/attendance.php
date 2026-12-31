<?php
/** includes/attendance.php - bk1 (1 Jan 2027): one mark a day per person. It informs the salary; it never changes it (the owner sets leave rules). */
declare(strict_types=1);
if (!defined('SHG_APP')) { http_response_code(403); exit('Forbidden'); }

final class Attendance
{
    /** status => [Nepali, English, days worked] */
    public const STATUS = ['present' => ['हाजिर', 'Present', 1.0], 'half' => ['आधा दिन', 'Half day', 0.5], 'leave' => ['बिदा', 'Leave', 0.0], 'absent' => ['गयल', 'Absent', 0.0]];

    public static function ready(): bool
    {
        static $r = null;
        if ($r === null) { try { $r = Database::fetch("SHOW TABLES LIKE 'staff_attendance'") !== null; } catch (Throwable) { $r = false; } }
        return $r;
    }

    /** Payroll people, then office / counter logins (agents sell, they do not attend). @return array<string, array{name: string, role: string}> "staff:3" => ... */
    public static function people(): array
    {
        $out = [];
        foreach (Database::fetchAll('SELECT id, full_name, role FROM staff_members WHERE is_active = 1 ORDER BY full_name') as $r) { $out['staff:' . $r['id']] = ['name' => (string) $r['full_name'], 'role' => (string) $r['role']]; }
        foreach (Database::fetchAll("SELECT id, COALESCE(NULLIF(full_name, ''), username) AS n, role FROM admins WHERE is_active = 1 AND role NOT IN ('agent','superadmin','viewer') ORDER BY role, n") as $r) { $out['login:' . $r['id']] = ['name' => (string) $r['n'], 'role' => (string) $r['role']]; }
        return $out;
    }

    /** @return array<string, array<string, string>> person => [date => status] */
    public static function marks(string $from, string $to): array
    {
        $out = [];
        foreach (Database::fetchAll('SELECT person_kind, person_id, work_date, status FROM staff_attendance WHERE work_date BETWEEN :f AND :t', ['f' => $from, 't' => $to]) as $r) { $out[$r['person_kind'] . ':' . $r['person_id']][(string) $r['work_date']] = (string) $r['status']; }
        return $out;
    }

    /** @param array<mixed> $in person => status ('' = no mark) @return int changed */
    public static function save(string $day, array $in, int $by): int
    {
        if (!Security::isValidDate($day) || $day > todayISO()) { throw new RuntimeException('मिति मिलेन · Choose today or an earlier date.'); }
        $people = self::people();
        $was = self::marks($day, $day);
        $n = 0;
        Database::transaction(static function () use ($in, $people, $was, $day, $by, &$n): void {
            $n = 0;
            foreach ($in as $key => $st) {
                $st = is_string($st) ? $st : '';
                if (!isset($people[$key]) || ($st !== '' && !isset(self::STATUS[$st]))) { continue; }
                $old = $was[$key][$day] ?? '';
                if ($old === $st) { continue; }
                [$k, $id] = explode(':', (string) $key);
                if ($st === '') { Database::delete('staff_attendance', 'person_kind = :k AND person_id = :i AND work_date = :d', ['k' => $k, 'i' => (int) $id, 'd' => $day]); }
                else {
                    Database::run('INSERT INTO staff_attendance (person_kind, person_id, work_date, status, marked_by, updated_at) VALUES (:k, :i, :d, :s, :b, NOW()) ON DUPLICATE KEY UPDATE status = VALUES(status), marked_by = VALUES(marked_by), updated_at = NOW()',
                        ['k' => $k, 'i' => (int) $id, 'd' => $day, 's' => $st, 'b' => $by]);
                }
                Logger::audit('attendance.mark', $k === 'staff' ? 'staff_member' : 'admin', $id, ['date' => $day, 'status' => $old ?: null], ['date' => $day, 'status' => $st ?: null], $people[$key]['name']);
                $n++;
            }
        });
        return $n;
    }

    /** "26 दिन, बिदा 2, गयल 1" for one payroll person and month (YYYY-MM), '' when nothing was marked. */
    public static function monthText(int $staffId, string $period): string
    {
        if (!self::ready() || preg_match('/^\d{4}-\d{2}$/', $period) !== 1) { return ''; }
        $c = ['present' => 0, 'half' => 0, 'leave' => 0, 'absent' => 0];
        foreach (Database::fetchAll("SELECT status, COUNT(*) AS n FROM staff_attendance WHERE person_kind = 'staff' AND person_id = :i AND work_date BETWEEN :f AND :t GROUP BY status", ['i' => $staffId, 'f' => $period . '-01', 't' => date('Y-m-t', strtotime($period . '-01'))]) as $r) { $c[$r['status']] = (int) $r['n']; }
        return array_sum($c) === 0 ? '' : 'हाजिर ' . rtrim(rtrim(number_format($c['present'] + $c['half'] / 2, 1), '0'), '.') . ' दिन' . ($c['leave'] ? ', बिदा ' . $c['leave'] : '') . ($c['absent'] ? ', गयल ' . $c['absent'] : '');
    }
}
