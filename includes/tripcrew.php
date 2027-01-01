<?php
/**
 * includes/tripcrew.php - tc1 (1 Jan 2027): the conductor of ONE trip (schedules.conductor_id).
 * Nobody picked = the conductor whose "which bus" is this trip's bus, when there is exactly one. Before the migration
 * every call answers "nobody" and changes nothing.
 */
declare(strict_types=1);
if (!defined('SHG_APP')) { http_response_code(403); exit('Forbidden'); }

final class TripCrew
{
    private static ?bool $ready = null;

    public static function ready(): bool
    {
        if (self::$ready === null) {
            try {
                self::$ready = Database::fetchAll("SHOW COLUMNS FROM schedules LIKE 'conductor_id'") !== [];
            } catch (Throwable $e) {
                self::$ready = false;
            }
        }
        return self::$ready;
    }

    /** For a SELECT over `schedules s`: the column, or NULL before the migration. */
    public static function col(): string
    {
        return self::ready() ? 's.conductor_id' : 'NULL';
    }

    /** @return array{id: int, name: string, phone: string, auto: bool}|null auto = the bus's own conductor, nobody picked one for the trip */
    public static function of(int $scheduleId): ?array
    {
        return self::ofMany([$scheduleId])[$scheduleId] ?? null;
    }

    /** @param list<int> $ids @return array<int, array{id: int, name: string, phone: string, auto: bool}> */
    public static function ofMany(array $ids): array
    {
        $ids = array_values(array_unique(array_filter(array_map('intval', $ids), static fn(int $i): bool => $i > 0)));
        if ($ids === [] || !self::ready()) { return []; }
        $out = [];
        try {
            $rows = Database::fetchAll('SELECT s.id, s.conductor_id, s.driver_id, COALESCE(s.bus_id, r.bus_id) AS bus, d.full_name, d.phone
                                          FROM schedules s JOIN routes r ON r.id = s.route_id LEFT JOIN drivers d ON d.id = s.conductor_id
                                         WHERE s.id IN (' . implode(',', $ids) . ')');
            $byBus = [];
            foreach (Database::fetchAll("SELECT id, bus_id, full_name, phone FROM drivers WHERE role = 'conductor' AND is_active = 1 AND bus_id IS NOT NULL") as $d) {
                $byBus[(int) $d['bus_id']][] = $d;
            }
            foreach ($rows as $s) {
                if ($s['full_name'] !== null) {
                    $out[(int) $s['id']] = ['id' => (int) $s['conductor_id'], 'name' => trim((string) $s['full_name']), 'phone' => trim((string) $s['phone']), 'auto' => false];
                } elseif (count($one = $byBus[(int) ($s['bus'] ?? 0)] ?? []) === 1 && (int) $one[0]['id'] !== (int) ($s['driver_id'] ?? 0)) {
                    $out[(int) $s['id']] = ['id' => (int) $one[0]['id'], 'name' => trim((string) $one[0]['full_name']), 'phone' => trim((string) $one[0]['phone']), 'auto' => true];
                }
            }
        } catch (Throwable $e) {
            Logger::warning('trip conductor not read', ['error' => $e->getMessage()]);
            return [];
        }
        return $out;
    }

    /**
     * The chalani pictures have ONE box, "DRIVER / CONDUCTOR": both people in it, or the one there is. The box holds about
     * 22 letters and two 10-digit numbers, so two long names become first names.
     * @param array<string, mixed> $trip a row with driver_name / driver_phone
     * @return array<string, mixed>
     */
    public static function forSheet(array $trip, int $scheduleId): array
    {
        $c = self::of($scheduleId);
        $d = trim((string) ($trip['driver_name'] ?? ''));
        if ($c === null || $c['name'] === $d) { return $trip; }
        $p = trim((string) ($trip['driver_phone'] ?? ''));
        if ($d === '') {
            $trip['driver_name']  = $c['name'];
            $trip['driver_phone'] = $c['phone'];
            return $trip;
        }
        $first = static fn(string $n): string => explode(' ', $n)[0];
        $ten   = static fn(string $n): string => substr((string) preg_replace('/\D/', '', $n), -10);
        $trip['driver_name']  = mb_strlen($d . $c['name']) <= 19 ? $d . ' / ' . $c['name'] : $first($d) . ' / ' . $first($c['name']);
        $trip['driver_phone'] = implode(' / ', array_filter([$ten($p), $ten($c['phone'])]));
        return $trip;
    }

    /** A driver may not be the same trip's conductor too. */
    public static function refuseDriver(int $scheduleId, int $driverId): void
    {
        if ($driverId > 0 && self::ready() && Database::exists('SELECT 1 FROM schedules WHERE id = :s AND conductor_id = :d', ['s' => $scheduleId, 'd' => $driverId])) {
            throw new RuntimeException('यही मान्छे यो ट्रिपको कन्डक्टर हो, पहिले कन्डक्टर बदल्नुहोस् · This person is this trip\'s conductor; change the conductor first.');
        }
    }

    /** This person is at work now on a trip of ANOTHER bus: their phone is not where their own bus stands. */
    public static function onOtherBus(int $crewId, int $busId): bool
    {
        require_once __DIR__ . '/crewduty.php';
        $w = CrewDuty::window(null, $crewId);
        $b = $w['state'] === 'on' ? (int) Database::scalar('SELECT COALESCE(s.bus_id, r.bus_id) FROM schedules s JOIN routes r ON r.id = s.route_id WHERE s.id = :i', ['i' => $w['scheduleId']], 0) : 0;
        return $b > 0 && $b !== $busId;
    }

    /** The people to pick from: conductors first. @return list<array<string, mixed>> */
    public static function choices(): array
    {
        return Database::fetchAll("SELECT id, full_name, role FROM drivers WHERE is_active = 1 ORDER BY role <> 'conductor', role, full_name");
    }

    /** Put a conductor on a trip; 0 = back to the bus's own. */
    public static function assign(int $scheduleId, int $crewId, int $by): void
    {
        if (!self::ready()) {
            throw new RuntimeException('अझै सेटअप भएको छैन · Not set up yet: database/upgrade-2027-01-01-tc1-trip-close.sql');
        }
        $old = Database::fetch('SELECT conductor_id, driver_id FROM schedules WHERE id = :i', ['i' => $scheduleId]);
        if ($old === null) { throw new RuntimeException('ट्रिप भेटिएन · Trip not found.'); }
        if ($crewId > 0 && !Database::exists('SELECT 1 FROM drivers WHERE id = :i AND is_active = 1', ['i' => $crewId])) {
            throw new RuntimeException('यो मान्छे अहिले काममा छैन · That person is inactive or gone. Reload the page.');
        }
        if ($crewId > 0 && $crewId === (int) ($old['driver_id'] ?? 0)) {
            throw new RuntimeException('यही मान्छे यो ट्रिपको ड्राइभर हो · This person is already the trip\'s driver.');
        }
        $new = $crewId > 0 ? $crewId : null;
        if ((int) ($old['conductor_id'] ?? 0) === $crewId) { return; }
        Database::update('schedules', ['conductor_id' => $new], 'id = :i', ['i' => $scheduleId]);
        Logger::audit('trip.assign_conductor', 'schedule', (string) $scheduleId, ['conductor_id' => $old['conductor_id']], ['conductor_id' => $new], 'by admin #' . $by);
    }
}
