<?php
/**
 * includes/offlineseats.php - berths of a counter's own, so it can promise a seat with no internet (os1, 30 Dec 2026).
 *
 * Two counters without internet cannot see each other's sales. So the office gives a counter some berths of each bus:
 *   plan   offline_seat_plan   which berths, per counter and direction (whole cabins only: a stranger of the other gender
 *                              can then never be sold the bed beside one of them)
 *   bus    seat_blocks         the plan put on a real bus: a block with the counter's name. Every sale path in the system
 *                              already refuses a blocked berth, so nobody else can sell it.
 *   key    offline_seat_bus    ONE device per counter and bus holds them. Two devices of one counter offline would be two
 *                              counters again. The first that asks gets them; the office can give them to another.
 * Only inside selling() / seeing(), for the counter and device that hold them, Seats::blockedSeats() leaves them out.
 * The final word stays Seats::assertAvailable() and the unique key on booking_seats.
 */
declare(strict_types=1);

if (!defined('SHG_APP')) {
    http_response_code(403);
    exit('Forbidden');
}

require_once __DIR__ . '/seats.php';
require_once __DIR__ . '/counterdesk.php';

final class OfflineSeats
{
    public const DAYS = 14;
    public const MAX  = 12;
    private const DIRS = ['toNepal', 'toIndia'];

    /** The tables of the upgrade are there. Without them everything answers "none". */
    public static function ready(): bool
    {
        static $r = null;
        return $r ??= CounterDesk::hasColumn('seat_blocks', 'desk_code') && CounterDesk::hasColumn('offline_seat_plan', 'seats') && CounterDesk::hasColumn('offline_seat_bus', 'station');
    }

    /** The counter this login may sell for: its own, or for the office the one chosen on the device. Never an agent. */
    public static function deskFor(array $staff, mixed $asked): string
    {
        $role = (string) ($staff['role'] ?? '');
        if ($role === 'agent') {
            return '';
        }
        $own = (string) (CounterDesk::forAdmin((int) ($staff['id'] ?? 0))['code'] ?? '');
        $d   = $own !== '' ? $own : (in_array($role, ['superadmin', 'manager'], true) && is_string($asked) ? $asked : '');
        $row = $d !== '' ? CounterDesk::get($d) : null;
        return $row !== null && (int) $row['is_active'] === 1 ? (string) $row['code'] : '';
    }

    public static function station(mixed $v): string
    {
        return is_string($v) && preg_match('/^[0-9a-f-]{16,40}$/i', $v) === 1 ? strtolower($v) : '';
    }

    /** @return list<string> */
    public static function plan(string $desk, string $dir): array
    {
        $s = self::ready() ? (string) Database::scalar('SELECT seats FROM offline_seat_plan WHERE desk_code = :d AND direction = :r', ['d' => $desk, 'r' => $dir], '') : '';
        return array_values(array_filter(explode(',', $s)));
    }

    /** Berths of this bus that are this counter's now. @return list<string> */
    public static function held(int $sid, string $desk): array
    {
        return self::ready() && $desk !== '' ? array_map('strval', pluck(Database::fetchAll('SELECT seat_no FROM seat_blocks WHERE schedule_id = :s AND desk_code = :d ORDER BY id', ['s' => $sid, 'd' => $desk]), 'seat_no')) : [];
    }

    /**
     * Give a counter these berths of every bus of one direction (from the next buses on; empty = none any more).
     *
     * @param list<string> $seats
     * @return array{put:int,full:list<string>} berths kept, and the buses on which some were sold already
     */
    public static function savePlan(string $desk, string $dir, array $seats, int $by): array
    {
        if (!self::ready()) {
            throw new RuntimeException('पहिले database upgrade चाहिन्छ · Run the os1 upgrade first.');
        }
        $row = CounterDesk::get($desk);
        if ($row === null || (int) $row['is_active'] !== 1 || !in_array($dir, self::DIRS, true)) {
            throw new RuntimeException('काउन्टर वा दिशा मिलेन · Unknown counter or direction.');
        }
        $desk  = (string) $row['code'];
        $seats = array_values(array_unique(array_map(static fn($s): string => strtoupper(trim((string) $s)), $seats)));
        $coach = self::coachOf($dir);
        $names = static fn(array $l): string => Seats::displayLabels($l, $coach, $coach === 'sleeper' ? 'sharing' : 'seater');
        if (count($seats) > self::MAX) {
            throw new RuntimeException('एउटा काउन्टरलाई बढीमा ' . self::MAX . ' सिट · At most ' . self::MAX . ' berths.');
        }
        if (array_diff($seats, Seats::seatIds($coach, $coach === 'sleeper' ? 'sharing' : 'seater')) !== [] || array_intersect($seats, Seats::staffSeatsAll(), $seats) !== []) {
            throw new RuntimeException('यो सिट दिन मिल्दैन · This berth cannot be given.');
        }
        foreach ($seats as $s) {
            if (($lack = array_values(array_diff(Seats::unitSeats(Seats::unitKey($s, $coach), $coach), $seats))) !== []) {
                throw new RuntimeException('पूरा क्याबिन छान्नुहोस्: ' . $names($lack) . ' पनि · Choose the whole cabin.');
            }
        }
        return Database::transaction(static function () use ($desk, $dir, $seats, $by, $names): array {
            foreach (Database::fetchAll('SELECT desk_code, seats FROM offline_seat_plan WHERE direction = :r AND desk_code <> :d FOR UPDATE', ['r' => $dir, 'd' => $desk]) as $o) {
                if (($same = array_values(array_intersect($seats, explode(',', (string) $o['seats'])))) !== []) {
                    throw new RuntimeException('सिट ' . $names($same) . ' ' . $o['desk_code'] . ' काउन्टरको हो · Belongs to another counter.');
                }
            }
            $was = self::plan($desk, $dir);
            Database::query('INSERT INTO offline_seat_plan (desk_code, direction, seats, updated_by, updated_at) VALUES (:d, :r, :s, :b, NOW()) ON DUPLICATE KEY UPDATE seats = VALUES(seats), updated_by = VALUES(updated_by), updated_at = NOW()',
                ['d' => $desk, 'r' => $dir, 's' => implode(',', $seats), 'b' => $by]);
            Logger::audit('offline_seats.plan', 'counter_location', $desk, ['dir' => $dir, 'seats' => $was], ['dir' => $dir, 'seats' => $seats], 'offline berths by admin #' . $by);
            $full = [];
            $put  = 0;
            foreach (self::buses($dir) as $b) {
                $r = self::ensure((int) $b['id'], $desk);
                $put += count($r['held']);
                if ($r['lost'] !== []) { $full[] = $b['travel_date'] . ': ' . $names($r['lost']); }
            }
            return ['put' => $put, 'full' => $full];
        });
    }

    /** The coach the direction runs (its active route). */
    public static function coachOf(string $dir): string
    {
        foreach (QuickTicket::routes() as $r) {
            if ($r['direction'] === $dir) {
                return (string) ($r['coach_type'] ?? 'sleeper') ?: 'sleeper';
            }
        }
        return 'sleeper';
    }

    /** The running buses of the coming days. @return list<array<string,mixed>> */
    public static function buses(string $dir): array
    {
        $ids = [];
        foreach (QuickTicket::routes() as $r) {
            if ($r['direction'] === $dir) { $ids[] = (int) $r['id']; }
        }
        return $ids === [] ? [] : Database::fetchAll("SELECT s.*, :dir AS dir FROM schedules s WHERE s.route_id IN (" . implode(',', $ids) . ") AND s.travel_date BETWEEN :a AND :b AND s.is_blocked = 0 AND s.status = 'scheduled' ORDER BY s.travel_date, s.slot",
            ['dir' => $dir, 'a' => todayISO(), 'b' => addDaysISO(todayISO(), self::DAYS)]);
    }

    /**
     * Put the plan on one bus. A berth that is sold, being bought or out of service is left as it is. A bus the office has
     * freed stays free. While a device holds the berths a smaller plan takes none away: it may have sold one just now.
     *
     * @return array{held:list<string>,lost:list<string>}
     */
    public static function ensure(int $sid, string $desk): array
    {
        if (!self::ready() || $desk === '') {
            return ['held' => [], 'lost' => []];
        }
        return Database::transaction(static function () use ($sid, $desk): array {
            $s = Database::fetch('SELECT * FROM schedules WHERE id = :s FOR UPDATE', ['s' => $sid]);      // the same lock every sale takes first
            if ($s === null || (int) $s['is_blocked'] === 1 || $s['status'] !== 'scheduled') {
                return ['held' => self::held($sid, $desk), 'lost' => []];
            }
            $dir = '';
            foreach (QuickTicket::routes() as $r) { if ((int) $r['id'] === (int) $s['route_id']) { $dir = (string) $r['direction']; } }
            $bus  = Database::fetch('SELECT * FROM offline_seat_bus WHERE schedule_id = :s AND desk_code = :d', ['s' => $sid, 'd' => $desk]);
            $sold = array_values(array_unique(array_merge(Seats::bookedPhysical($sid, true), Seats::usedNames($sid, 'sharing'))));      // sw1: never promise a berth whose name a sold cabin has
            $have = self::held($sid, $desk);
            $want = $dir === '' || ($bus !== null && $bus['freed_at'] !== null) ? [] : self::plan($desk, $dir);
            foreach ($have as $x) {
                /* a sold berth stays the counter's: cancelled, it must not go to a stranger beside somebody the device has promised */
                if (!in_array($x, $want, true) && ($bus === null || (string) $bus['station'] === '')) {
                    Database::delete('seat_blocks', 'schedule_id = :s AND seat_no = :n AND desk_code = :d', ['s' => $sid, 'n' => $x, 'd' => $desk]);
                }
            }
            $no   = array_merge($sold, Seats::blockedSeats($sid), Seats::lockedSeats($sid), array_diff($want, Seats::seatIdsForSchedule($sid)));
            $lost = [];
            foreach ($want as $x) {
                if (in_array($x, $have, true)) { continue; }
                /* a cabin with somebody in it already is no cabin of the counter's: the rule about strangers would be back */
                if (in_array($x, $no, true) || array_intersect(Seats::unitSeats(Seats::unitKey($x), Seats::coachForSchedule($sid)), array_merge($sold, Seats::lockedSeats($sid))) !== []) { $lost[] = $x; continue; }
                Database::insertIgnore('seat_blocks', ['schedule_id' => $sid, 'seat_no' => $x, 'reason' => 'अफलाइन सिट · ' . $desk, 'desk_code' => $desk]);
            }
            return ['held' => self::held($sid, $desk), 'lost' => $lost];
        });
    }

    /** This device asks for the berths of a bus: true when it holds them (the first that asks does). */
    public static function take(int $sid, string $desk, string $station): bool
    {
        if (!self::ready() || $desk === '' || $station === '' || self::held($sid, $desk) === []) {
            return false;
        }
        Database::query('INSERT IGNORE INTO offline_seat_bus (schedule_id, desk_code) VALUES (:s, :d)', ['s' => $sid, 'd' => $desk]);
        Database::query("UPDATE offline_seat_bus SET station = :t WHERE schedule_id = :s AND desk_code = :d AND station IS NULL AND freed_at IS NULL AND (prev IS NULL OR prev <> :t2)", ['t' => $station, 't2' => $station, 's' => $sid, 'd' => $desk]);
        return Database::query('UPDATE offline_seat_bus SET seen_at = NOW() WHERE schedule_id = :s AND desk_code = :d AND station = :t AND freed_at IS NULL', ['s' => $sid, 'd' => $desk, 't' => $station]) !== null && self::holds($sid, $desk, $station);
    }

    public static function holds(int $sid, string $desk, string $station): bool
    {
        return self::ready() && $desk !== '' && $station !== '' && Database::exists('SELECT 1 FROM offline_seat_bus WHERE schedule_id = :s AND desk_code = :d AND station = :t AND freed_at IS NULL', ['s' => $sid, 'd' => $desk, 't' => $station]);
    }

    /** Run $do as the counter whose berths these are: for it they are free. For everybody else, and before and after, they are blocked. */
    public static function as(string $desk, callable $do): mixed
    {
        $was = Seats::$ownDesk;
        Seats::$ownDesk = $desk !== '' ? $desk : null;
        try {
            return $do();
        } finally {
            Seats::$ownDesk = $was;
        }
    }

    /** The counter is closed: its plan and every berth kept for it go back to everybody. */
    public static function closeDesk(string $desk): void
    {
        if (!self::ready() || $desk === '') {
            return;
        }
        Database::delete('offline_seat_plan', 'desk_code = :d', ['d' => $desk]);
        Database::query('UPDATE offline_seat_bus SET station = NULL, freed_at = NOW() WHERE desk_code = :d AND freed_at IS NULL', ['d' => $desk]);
        if (Database::delete('seat_blocks', 'desk_code = :d', ['d' => $desk]) > 0) {
            Logger::audit('offline_seats.close', 'counter_location', $desk, null, null, 'counter closed: its berths are open to everybody');
        }
    }

    /**
     * When this login's counter stops selling today's bus, in minutes of the Indian day: the device judges a sale with no internet by it,
     * the server the same clock at the time on the paper.
     *
     * @return array<string,array{all:?int,stops:array<string,int>}>
     */
    public static function closing(int $adminId): array
    {
        $min = static fn(?array $c): ?int => $c === null ? null : (int) (new DateTimeImmutable('@' . (int) $c['closesAt']))->setTimezone(new DateTimeZone('Asia/Kolkata'))->format('G') * 60 + (int) (new DateTimeImmutable('@' . (int) $c['closesAt']))->setTimezone(new DateTimeZone('Asia/Kolkata'))->format('i');
        $out = [];
        foreach (QuickTicket::routes() as $r) {
            if (isset($out[$r['direction']])) { continue; }
            $a = array_filter([$min(Boarding::clockClose($r, todayISO(), Boarding::salesChannel($adminId))), $min(Boarding::deskClose($adminId, $r, todayISO()))], static fn(?int $m): bool => $m !== null);
            $s = [];
            foreach (Boarding::stopsFor((int) $r['id']) as $x) {
                $m = $min(Boarding::townClose((string) $x['name'], todayISO()));
                if ($m !== null) { $s[trim((string) $x['name'])] = $m; }
            }
            $out[$r['direction']] = ['all' => $a === [] ? null : min($a), 'stops' => $s];
        }
        return $out;
    }

    /** The office gives a bus's unsold berths back to everybody, or ($again) to another device of the counter. */
    public static function free(int $sid, string $desk, bool $again, int $by): void
    {
        Database::transaction(static function () use ($sid, $desk, $again, $by): void {
            Database::fetch('SELECT id FROM schedules WHERE id = :s FOR UPDATE', ['s' => $sid]);
            $had = self::held($sid, $desk);
            Database::query('INSERT IGNORE INTO offline_seat_bus (schedule_id, desk_code) VALUES (:s, :d)', ['s' => $sid, 'd' => $desk]);
            Database::query('UPDATE offline_seat_bus SET prev = station, station = NULL, seen_at = NULL, freed_at = ' . ($again ? 'NULL' : 'NOW()') . ' WHERE schedule_id = :s AND desk_code = :d', ['s' => $sid, 'd' => $desk]);
            if (!$again) {
                Database::delete('seat_blocks', 'schedule_id = :s AND desk_code = :d', ['s' => $sid, 'd' => $desk]);
            }
            Logger::audit($again ? 'offline_seats.device' : 'offline_seats.free', 'schedule', (string) $sid, ['desk' => $desk, 'seats' => $had], null, 'by admin #' . $by);
        });
    }

    /** The days a device should keep at hand. @return list<array{date:string,dir:string,sid:int,n:int}> */
    public static function daysFor(string $desk, string $station): array
    {
        $out = [];
        if (!self::ready() || $desk === '' || $station === '') {
            return $out;
        }
        foreach (self::DIRS as $dir) {
            $want = self::plan($desk, $dir);
            if ($want === [] && !Database::exists('SELECT 1 FROM seat_blocks b JOIN schedules s ON s.id = b.schedule_id WHERE b.desk_code = :d AND s.travel_date >= :t LIMIT 1', ['d' => $desk, 't' => todayISO()])) {
                continue;
            }
            foreach (self::buses($dir) as $b) {
                /* looked at without a lock; the bus is locked only when there is something to put on it or to take off */
                $h = self::held((int) $b['id'], $desk);
                if (array_diff($want, $h) !== [] || array_diff($h, $want) !== []) {
                    $free = array_diff($want, $h, Seats::bookedPhysical((int) $b['id']));
                    if ($free !== [] || array_diff($h, $want) !== []) { $h = self::ensure((int) $b['id'], $desk)['held']; }
                }
                if ($h !== [] && self::take((int) $b['id'], $desk, $station)) {
                    $out[] = ['date' => (string) $b['travel_date'], 'dir' => $dir, 'sid' => (int) $b['id'], 'n' => count($h)];
                }
            }
        }
        return $out;
    }
}
