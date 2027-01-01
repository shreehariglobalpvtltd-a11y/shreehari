<?php
/**
 * =====================================================================
 *  includes/livetrips.php - every running coach has its OWN position.
 *  (20 Oct 2026, database/upgrade-2026-10-live-tracking.sql)
 *
 *  Until today the company had one position: the `livebus` kv key, written
 *  by whichever staff phone had the navigator open. r2 leaves Surat every
 *  day and runs ~20 h, so two coaches of one route are on the road most
 *  afternoons - and one anonymous position cannot say which coach it is,
 *  so the track page and the "bus is near" WhatsApp stayed silent.
 *
 *  Now the driver's phone (driver/ app, phone + PIN, includes/driverauth
 *  .php) starts THE trip it is driving and sends fixes for it:
 *
 *    live_trips      one row per schedule (trip_ref 'S<schedule_id>'), the
 *                    latest usable fix in last_* - one primary-key read for
 *                    every page that asks "where is this coach?"
 *    trip_locations  every fix, for replay. UNIQUE(trip_id, seq): a batch
 *                    the phone re-sends after a dead zone is stored once.
 *
 *  The SAME honesty rules as EtaAlerts: a fix moves the coach only when it
 *  is accurate (MOVE_MAX_ACC_M) and physically possible (MAX_JUMP_KMH). A
 *  late fix from the offline queue is kept for history but never pulls the
 *  live coach backwards in time. Readers (EtaAlerts::fixForTrip, WhereIs)
 *  still refuse a stale fix.
 *
 *  Switch: driver_app_on (kill switch, default on - nothing happens until
 *  the office gives a driver a PIN in Admin -> Drivers).
 * ===================================================================== */

declare(strict_types=1);

if (!defined('SHG_APP')) {
    http_response_code(403);
    exit('Forbidden');
}

require_once __DIR__ . '/etaalerts.php';

final class LiveTrips
{
    public const MOVE_MAX_ACC_M = 100;     // a coarser fix is stored, never shown as the coach
    public const MAX_JUMP_KMH   = 150;     // faster than this between two fixes = a GPS glitch
    public const MAX_BATCH      = 300;     // points per request (the phone sends oldest first)
    public const STALE_TRIP_H   = 36;      // a "running" trip silent this long is over
    public const WINDOW_BACK_H  = 30;      // a trip may be started up to 30 h after departure…
    public const WINDOW_AHEAD_H = 12;      // …and up to 12 h before it
    public const RUN_BACK_H     = 54;      // tl1: a trip ALREADY running goes on this long after departure (Surat -> Rupaidiha is 35 h 39 min on time)

    private static ?bool $available = null;

    public static function enabled(): bool
    {
        return Settings::getBool('driver_app_on', true);
    }

    /**
     * Map Wave 0 (#99, 30 Nov 2026): a trip tracks only while on duty -
     * from its window before departure to departure + driver_duty_max_h
     * hours. 0 (no row, the default) = no limit, exactly as before; any
     * other value is 12-96 h (a Surat <-> Rupaidiha run is 30-36 h).
     */
    public static function dutyMaxHours(): int
    {
        $h = Settings::getInt('driver_duty_max_h', 0);
        return $h <= 0 ? 0 : max(12, min(96, $h));
    }

    /** Is this live_trips row past its duty window? Never true while driver_duty_max_h is 0. */
    public static function offDuty(array $trip, ?int $now = null): bool
    {
        $h = self::dutyMaxHours();
        if ($h === 0) {
            return false;
        }
        $dep = strtotime((string) ($trip['departure_at'] ?? ''));
        return $dep !== false && $dep > 0 && ($now ?? time()) > $dep + $h * 3600;
    }

    /**
     * Hourly (cron/nav-live.php): every running / paused trip past its duty
     * window is ended (ended_at = its last fix), so no forgotten phone or
     * tracker keeps a coach tracked for ever and retention can prune it
     * later. The next ping of such a phone gets ended:true and stops GPS.
     * Off (0) = nothing is touched.
     *
     * @return int trips ended
     */
    public static function closeOffDuty(?int $now = null): int
    {
        $h = self::dutyMaxHours();
        if ($h === 0 || !self::available()) {
            return 0;
        }
        $now ??= time();
        return Database::run(
            "UPDATE live_trips SET status = 'completed', ended_at = COALESCE(last_ping_at, :now)
              WHERE status IN ('running','paused') AND departure_at < :cut",
            ['now' => date('Y-m-d H:i:s', $now), 'cut' => date('Y-m-d H:i:s', $now - $h * 3600)]
        );
    }

    public static function pingSeconds(): int
    {
        return max(10, min(30, Settings::getInt('live_ping_sec', 15)));
    }

    /**
     * Is the migration on this database? Readers call this first so a
     * missing table can never break the track page.
     */
    public static function available(): bool
    {
        if (self::$available === null) {
            try {
                Database::fetch('SELECT last_seq, device_id FROM live_trips LIMIT 1');
                Database::fetch('SELECT seq FROM trip_locations LIMIT 1');
                self::$available = true;
            } catch (Throwable $e) {
                self::$available = false;
            }
        }
        return self::$available;
    }

    /** For tests: forget the cached availability answer. */
    public static function resetCache(): void
    {
        self::$available = null;
    }

    public static function tripRef(int $scheduleId): string
    {
        return 'S' . $scheduleId;
    }

    /**
     * Departures a driver may start right now: not cancelled, on an active
     * route, leaving between WINDOW_BACK_H ago and WINDOW_AHEAD_H from now.
     * Newest first, each with its live-trip state.
     *
     * @return list<array<string,mixed>>
     */
    public static function choosable(?int $now = null): array
    {
        $now = $now ?? time();
        $out = self::departures($now, self::WINDOW_BACK_H);
        usort($out, static fn(array $a, array $b): int => abs($a['depTs'] - $now) <=> abs($b['depTs'] - $now));
        return $out;
    }

    /**
     * tl1 (27 Dec 2026): trips past choosable()'s window that are ALREADY running (or paused) and may go on, up to
     * RUN_BACK_H after departure - the drive is longer than WINDOW_BACK_H, and a tracker went silent for its last hours.
     * Never on the driver's pick list. Never an ended trip. Never once the same bus's next departure is due (then the
     * bus is on that one, whatever became of it).
     *
     * @return list<array<string,mixed>> choosable() rows
     */
    public static function stillRunning(?int $now = null): array
    {
        $now = $now ?? time();
        require_once __DIR__ . '/gpstrackers.php';
        $all  = self::departures($now, self::RUN_BACK_H, true);
        $last = [];   // bus => its newest departure that is due
        foreach ($all as $c) {
            if ($c['busId'] !== null && $c['depTs'] <= $now + GpsTrackers::LEAD_SEC) {
                $last[$c['busId']] = max($last[$c['busId']] ?? 0, $c['depTs']);
            }
        }
        return array_values(array_filter($all, static fn(array $c): bool => $c['depTs'] < $now - self::WINDOW_BACK_H * 3600
            && $c['over'] === false && in_array($c['tripStatus'], ['running', 'paused'], true)
            && ($c['busId'] === null || $last[$c['busId']] === $c['depTs'])));
    }

    /** @return list<array<string,mixed>> every departure between $backH ago and WINDOW_AHEAD_H from now, with its live-trip state ($arrived = the finished ones too, 'over') */
    private static function departures(int $now, int $backH, bool $arrived = false): array
    {
        require_once __DIR__ . '/tripcrew.php';
        $rows = Database::fetchAll(
            "SELECT s.id, s.route_id, s.travel_date, s.slot, s.status, s.delay_minutes, s.bus_id, s.driver_id, " . TripCrew::col() . " AS conductor_id,
                    COALESCE(s.dep_time_override, r.dep_time) AS dep_time,
                    r.route_code, r.from_city, r.to_city, b.bus_number,
                    lt.id AS trip_id, lt.status AS trip_status, lt.driver_id AS trip_driver_id, lt.last_ping_at
               FROM schedules s
               JOIN routes r ON r.id = s.route_id
               LEFT JOIN buses b ON b.id = s.bus_id
               LEFT JOIN live_trips lt ON lt.trip_ref = CONCAT('S', s.id)
              WHERE s.status IN ('scheduled','departed'" . ($arrived ? ",'arrived'" : '') . ")
                AND s.is_blocked = 0 AND r.is_active = 1
                AND s.travel_date BETWEEN :a AND :b",
            ['a' => date('Y-m-d', $now - $backH * 3600 - 86400),
             'b' => date('Y-m-d', $now + self::WINDOW_AHEAD_H * 3600)]
        );
        $out = [];
        foreach ($rows as $r) {
            $dep = (int) strtotime($r['travel_date'] . ' ' . $r['dep_time']) + (int) $r['delay_minutes'] * 60;
            if ($dep <= 0 || $dep < $now - $backH * 3600 || $dep > $now + self::WINDOW_AHEAD_H * 3600) {
                continue;
            }
            $out[] = [
                'scheduleId' => (int) $r['id'],
                'routeId'    => (int) $r['route_id'],
                'routeCode'  => (string) $r['route_code'],
                'route'      => trim($r['from_city'] . ' → ' . $r['to_city']),
                'date'       => (string) $r['travel_date'],
                'dep'        => substr((string) $r['dep_time'], 0, 5),
                'depTs'      => $dep,
                'bus'        => (string) ($r['bus_number'] ?? ''),
                'busId'      => $r['bus_id'] !== null ? (int) $r['bus_id'] : null,        // crew1: the crew's own bus comes first in `me`
                'driverId'   => $r['driver_id'] !== null ? (int) $r['driver_id'] : null,  // crew1: the office put this crew member on it
                'conductorId' => $r['conductor_id'] !== null ? (int) $r['conductor_id'] : null,   // tc1: this trip's conductor
                'tripId'     => $r['trip_id'] !== null ? (int) $r['trip_id'] : null,
                'tripStatus' => $r['trip_status'] !== null ? (string) $r['trip_status'] : null,
                'tripDriverId' => $r['trip_driver_id'] !== null ? (int) $r['trip_driver_id'] : null,   // tl1: who runs it now
                'lastPingAt' => $r['last_ping_at'] !== null ? (string) $r['last_ping_at'] : null,
            ] + ($arrived ? ['over' => (string) $r['status'] === 'arrived'] : []);
        }
        return $out;
    }

    /**
     * The driver starts (or resumes) THE trip of one schedule. A second
     * phone - the co-driver taking over - simply takes the trip over.
     *
     * @return array<string,mixed> the live_trips row
     */
    public static function start(int $driverId, int $deviceId, int $scheduleId, ?int $now = null): array
    {
        $now = $now ?? time();
        $ok  = null;
        foreach (self::choosable($now) as $c) {
            if ($c['scheduleId'] === $scheduleId) { $ok = $c; break; }
        }
        if ($ok === null) {   // tl1: past the window - only the trip that still runs, and only its own crew or bus
            foreach (self::stillRunning($now) as $c) {
                if ($c['scheduleId'] === $scheduleId && ($c['tripDriverId'] === $driverId || $c['driverId'] === $driverId || $c['conductorId'] === $driverId
                    || ($c['busId'] !== null && self::crewBus($driverId) === $c['busId']))) { $ok = $c; break; }
            }
        }
        if ($ok === null) {
            throw new RuntimeException('This departure cannot be started now. Pick today\'s bus from the list.');
        }
        if (self::dutyMaxHours() > 0 && $now > $ok['depTs'] + self::dutyMaxHours() * 3600) {
            throw new RuntimeException('This departure is past its duty time - GPS is not taken for it any more.');
        }
        $nowSql = date('Y-m-d H:i:s', $now);
        Database::query(
            "INSERT INTO live_trips (trip_ref, schedule_id, route_id, driver_id, device_id, departure_at, started_at, status)
                  VALUES (:ref, :s, :r, :d, :dev, :dep, :st, 'running')
             ON DUPLICATE KEY UPDATE status = 'running', driver_id = VALUES(driver_id), device_id = VALUES(device_id),
                  ended_at = NULL, started_at = COALESCE(started_at, VALUES(started_at))",
            ['ref' => self::tripRef($scheduleId), 's' => $scheduleId, 'r' => $ok['routeId'], 'd' => $driverId,
             'dev' => $deviceId, 'dep' => date('Y-m-d H:i:s', $ok['depTs']), 'st' => $nowSql]
        );
        $bus = Database::scalar('SELECT bus_id FROM schedules WHERE id = :s', ['s' => $scheduleId]);
        if ($bus !== null) {
            Database::update('live_trips', ['bus_id' => (int) $bus], 'trip_ref = :ref', ['ref' => self::tripRef($scheduleId)]);
        }
        $row = Database::fetch('SELECT * FROM live_trips WHERE trip_ref = :ref', ['ref' => self::tripRef($scheduleId)]);
        if ($row === null) {
            throw new RuntimeException('Could not start the trip.');
        }
        Logger::audit('trip.live_start', 'schedule', (string) $scheduleId, null,
            ['trip' => (int) $row['id'], 'driver' => $driverId, 'device' => $deviceId], 'driver app');
        return $row;
    }

    /**
     * A GPS tracker of the BUS (includes/gpstrackers.php, 22 Oct 2026) feeds
     * the trip of the departure that bus runs: the same row as start(), but
     * nobody signed in - driver_id / device_id stay NULL. A driver phone that
     * already runs the trip keeps it (its device_id is never touched), and a
     * trip the driver ENDED stays ended (the caller sees the status and feeds
     * nothing). Older trips of the same bus that only a tracker fed are over
     * once the bus is on its next departure.
     *
     * @return array<string,mixed> the live_trips row
     */
    public static function startForBus(int $scheduleId, int $busId, ?int $now = null): array
    {
        $now = $now ?? time();
        $ref = self::tripRef($scheduleId);
        $row = Database::fetch('SELECT * FROM live_trips WHERE trip_ref = :ref', ['ref' => $ref]);
        if ($row !== null && (string) $row['status'] !== 'pending') {
            if ($row['bus_id'] === null) {
                Database::update('live_trips', ['bus_id' => $busId], 'id = :id', ['id' => (int) $row['id']]);
                $row['bus_id'] = $busId;
            }
            return $row;   // the usual case: every fix after the first one
        }
        $ok = null;
        foreach (self::choosable($now) as $c) {
            if ($c['scheduleId'] === $scheduleId) { $ok = $c; break; }
        }
        if ($ok === null) {
            throw new RuntimeException('This departure cannot be started now.');
        }
        $nowSql = date('Y-m-d H:i:s', $now);
        $depSql = date('Y-m-d H:i:s', $ok['depTs']);
        Database::query(
            "INSERT INTO live_trips (trip_ref, schedule_id, route_id, bus_id, departure_at, started_at, status)
                  VALUES (:ref, :s, :r, :b, :dep, :st, 'running')
             ON DUPLICATE KEY UPDATE status = IF(status = 'pending', 'running', status),
                  bus_id = COALESCE(bus_id, VALUES(bus_id)), started_at = COALESCE(started_at, VALUES(started_at))",
            ['ref' => $ref, 's' => $scheduleId, 'r' => $ok['routeId'], 'b' => $busId, 'dep' => $depSql, 'st' => $nowSql]
        );
        Database::query(
            "UPDATE live_trips SET status = 'completed', ended_at = :e
              WHERE bus_id = :b AND status IN ('running','paused') AND device_id IS NULL
                AND trip_ref <> :ref AND departure_at < :dep",
            ['e' => $nowSql, 'b' => $busId, 'ref' => $ref, 'dep' => $depSql]
        );
        $row = Database::fetch('SELECT * FROM live_trips WHERE trip_ref = :ref', ['ref' => $ref]);
        if ($row === null) {
            throw new RuntimeException('Could not start the trip.');
        }
        Logger::audit('trip.live_start', 'schedule', (string) $scheduleId, null,
            ['trip' => (int) $row['id'], 'bus' => $busId], 'gps tracker');
        return $row;
    }

    /* ------------------------------------------------------------------
     *  crew1 (owner 30 Nov 2026): "बसको लाइभ लोकेसन स्टाफको आफ्नै मोबाइलबाट".
     *  A crew phone knows ITS bus (drivers.bus_id, else buses.default_driver_id)
     *  and starts that bus's departure by itself - nobody picks from a list.
     *  Between trips (parked) the same phone keeps the bus's last place in
     *  bus_crew_fix, so the office sees every coach even when it stands still.
     * ---------------------------------------------------------------- */

    /** @var array<string,bool> */
    private static array $cols = [];

    /** Does this table carry this column? (cached; false on any error - before the crew1 migration) */
    public static function hasCol(string $table, string $col): bool
    {
        $k = $table . '.' . $col;
        if (!array_key_exists($k, self::$cols)) {
            try {
                self::$cols[$k] = preg_match('/^[a-z_]+$/', $table . $col) === 1
                    && Database::fetch('SHOW COLUMNS FROM `' . $table . '` LIKE ' . Database::pdo()->quote($col)) !== null;
            } catch (Throwable $e) {
                self::$cols[$k] = false;
            }
        }
        return self::$cols[$k];
    }

    /** Is the bus_crew_fix table there (crew1 migration)? */
    public static function crewFixAvailable(): bool
    {
        if (!array_key_exists('#bus_crew_fix', self::$cols)) {
            try {
                Database::fetch('SELECT bus_id FROM bus_crew_fix LIMIT 1');
                self::$cols['#bus_crew_fix'] = true;
            } catch (Throwable $e) {
                self::$cols['#bus_crew_fix'] = false;
            }
        }
        return self::$cols['#bus_crew_fix'];
    }

    /** For tests: forget the cached column answers. */
    public static function resetColumnCache(): void
    {
        self::$cols = [];
    }

    public static function autoTripOn(): bool
    {
        return Settings::getBool('driver_auto_trip_on', true);
    }

    /** A phone that sent a fix (or called the server) this recently keeps its trip. */
    public static function takeoverSeconds(): int
    {
        return max(30, min(3600, Settings::getInt('driver_auto_takeover_sec', 180)));
    }

    /**
     * The bus this crew member works on: drivers.bus_id (an active bus), else the
     * active bus whose default_driver_id is this person. Null = no bus of their own.
     */
    public static function crewBus(int $driverId): ?int
    {
        if ($driverId <= 0) {
            return null;
        }
        try {
            if (self::hasCol('drivers', 'bus_id')) {
                $b = Database::scalar(
                    'SELECT b.id FROM drivers d JOIN buses b ON b.id = d.bus_id WHERE d.id = :d AND b.is_active = 1',
                    ['d' => $driverId]);
                if ($b !== null && (int) $b > 0) {
                    return (int) $b;
                }
            }
            $b = Database::scalar('SELECT id FROM buses WHERE default_driver_id = :d AND is_active = 1 ORDER BY id LIMIT 1', ['d' => $driverId]);
            return $b !== null && (int) $b > 0 ? (int) $b : null;
        } catch (Throwable $e) {
            return null;
        }
    }

    /** @return array{id:int, number:string, name:string}|null */
    public static function busInfo(?int $busId): ?array
    {
        if ($busId === null || $busId <= 0) {
            return null;
        }
        $b = Database::fetch('SELECT id, bus_number, bus_name FROM buses WHERE id = :i', ['i' => $busId]);
        return $b === null ? null : ['id' => (int) $b['id'], 'number' => (string) $b['bus_number'], 'name' => (string) $b['bus_name']];
    }

    /**
     * The departure this crew member should be running now, as a choosable() row,
     * or null. 1) a departure the office put THIS person on (schedules.driver_id)
     * that is due (leaves within GpsTrackers::LEAD_SEC, the most recent one);
     * 2) else the departure their own bus runs now (GpsTrackers::tripForBus).
     *
     * @return array<string,mixed>|null
     */
    public static function crewRun(int $driverId, ?int $now = null): ?array
    {
        $now = $now ?? time();
        require_once __DIR__ . '/gpstrackers.php';
        $mine = null;
        foreach (self::choosable($now) as $c) {
            if (in_array($driverId, [$c['driverId'] ?? null, $c['conductorId'] ?? null], true) && $c['depTs'] <= $now + GpsTrackers::LEAD_SEC
                && ($mine === null || $c['depTs'] > $mine['depTs'])) {
                $mine = $c;
            }
        }
        if ($mine === null) {   // tl1: no departure of theirs in the window - the long one they are still driving, unless their own bus has moved on
            foreach (self::stillRunning($now) as $c) {
                if (($c['driverId'] === $driverId || $c['conductorId'] === $driverId || $c['tripDriverId'] === $driverId) && ($mine === null || $c['depTs'] > $mine['depTs'])) {
                    $mine = $c;
                }
            }
            if ($mine !== null) {
                $bus = self::crewBus($driverId);
                $run = $bus === null ? null : GpsTrackers::tripForBus($bus, $now);
                return $run !== null && $run['depTs'] > $mine['depTs'] ? $run : $mine;
            }
        }
        /* review: a departure the crew ENDED (yesterday's trip the office put them on) must not hide
           the next departure of their own bus - fall through to the bus, but never back to a bus
           departure OLDER than the trip they already finished. */
        $ended = $mine !== null && in_array((string) ($mine['tripStatus'] ?? ''), ['completed', 'cancelled'], true);
        if ($mine !== null && !$ended) {
            return $mine;
        }
        $bus = self::crewBus($driverId);
        $run = $bus === null ? null : GpsTrackers::tripForBus($bus, $now);
        if ($run !== null && $mine !== null && $run['depTs'] < $mine['depTs']) {
            return $mine;   // ended: autoTripFor starts nothing
        }
        return $run ?? $mine;
    }

    /**
     * crew1: the phone of a crew member starts THEIR bus's trip by itself (api/driver.php
     * `me` when this phone runs nothing, and `busping`). Never:
     *   - when switch driver_auto_trip_on is off;
     *   - a trip somebody ENDED (completed / cancelled) - start() would reopen it;
     *   - a trip another phone holds and was heard from within driver_auto_takeover_sec
     *     (driver + conductor on one bus would otherwise take it from each other: the
     *     loser's app stops on the 409). A silent phone's trip is taken over.
     * Audited as trip.live_autostart.
     *
     * @return array<string,mixed>|null the live_trips row now run by this phone
     */
    public static function autoTripFor(int $driverId, int $deviceId, ?int $now = null): ?array
    {
        $now = $now ?? time();
        if ($driverId <= 0 || $deviceId <= 0 || !self::autoTripOn() || !self::available()) {
            return null;
        }
        $run = self::crewRun($driverId, $now);
        if ($run === null) {
            return null;
        }
        $sid = (int) $run['scheduleId'];
        if (Database::exists("SELECT 1 FROM kv_store WHERE kscope = 'driver_release' AND kkey = :k", ['k' => $deviceId . ':' . $sid])) {
            return null;   // app1226: this phone said "wrong bus" - only a tap on START brings it back
        }
        $row = Database::fetch('SELECT * FROM live_trips WHERE trip_ref = :ref', ['ref' => self::tripRef($sid)]);
        if ($row !== null) {
            if (in_array((string) $row['status'], ['completed', 'cancelled'], true)) {
                return null;
            }
            $holder = (int) ($row['device_id'] ?? 0);
            if ($holder === $deviceId && in_array((string) $row['status'], ['running', 'paused'], true)) {
                return $row;
            }
            if ($holder > 0 && $holder !== $deviceId) {
                $seen = Database::scalar('SELECT last_seen FROM driver_devices WHERE id = :i AND revoked_at IS NULL', ['i' => $holder]);
                $last = max(
                    $row['last_ping_at'] !== null ? (int) strtotime((string) $row['last_ping_at']) : 0,
                    $seen !== null ? (int) strtotime((string) $seen) : 0
                );
                if ($last > 0 && $now - $last < self::takeoverSeconds()) {
                    return null;   // the other phone is alive: it keeps the trip
                }
            }
        }
        try {
            $row = self::start($driverId, $deviceId, $sid, $now);
        } catch (RuntimeException $e) {
            return null;
        }
        Logger::audit('trip.live_autostart', 'schedule', (string) $sid, null,
            ['trip' => (int) $row['id'], 'driver' => $driverId, 'device' => $deviceId, 'bus' => $run['busId'] ?? null],
            'driver app: crew phone started its own bus');
        return $row;
    }

    /**
     * crew1: the latest place of a bus from its crew phone while no trip runs (parked,
     * between trips). ONE row per bus (bus_crew_fix), the newest usable fix only - no
     * history, nothing logged. Coarser than FIX_MAX_ACC_M is ignored.
     *
     * @param list<mixed> $points [{t (ms), lat, lng, acc?, kmh?}] as for ping
     * @return array{stored: bool, running?: bool}
     */
    public static function storeCrewFix(int $busId, int $driverId, array $points, mixed $battery = null, ?int $now = null): array
    {
        $now = $now ?? time();
        if ($busId <= 0 || !self::crewFixAvailable()) {
            return ['stored' => false];
        }
        /* Map Wave 0 (#99) x crew1: gps_parked_keep_on = 0 keeps no position of a parked bus - the
           same rule as a tracker (GpsTrackers::ingest). This path only runs while the crew phone has
           no trip, so the bus's parked row goes too (no old place or crew id stays). 1 = as crew1. */
        if (!Settings::getBool('gps_parked_keep_on', true)) {
            Database::run('DELETE FROM bus_crew_fix WHERE bus_id = :b', ['b' => $busId]);
            return ['stored' => false];
        }
        $best = null;
        foreach (array_slice($points, 0, self::MAX_BATCH) as $p) {
            if (!is_array($p)) { continue; }
            $pt = self::cleanPoint($p, $now);
            if ($pt === null || ($pt['acc'] !== null && $pt['acc'] > EtaAlerts::FIX_MAX_ACC_M)) { continue; }
            if ($best === null || $pt['ts'] > $best['ts']) { $best = $pt; }
        }
        if ($best === null) {
            return ['stored' => false];
        }
        /* the bus is on a trip another phone (or a tracker) is feeding right now: that trip is where the
           coach is shown - a second "parked" dot for the same bus would only confuse the office */
        if (Database::exists("SELECT 1 FROM live_trips WHERE bus_id = :b AND status = 'running' AND last_ping_at >= :since",
            ['b' => $busId, 'since' => date('Y-m-d H:i:s', $now - EtaAlerts::FIX_MAX_AGE_SEC)])) {
            return ['stored' => false, 'running' => true];
        }
        $old = Database::scalar('SELECT fix_at FROM bus_crew_fix WHERE bus_id = :b', ['b' => $busId]);
        if ($old !== null && (int) strtotime((string) $old) >= $best['ts']) {
            return ['stored' => false];   // a late fix from the queue never moves the bus back in time
        }
        $batt = is_array($battery) && is_numeric($battery['pct'] ?? null) ? (int) $battery['pct'] : (is_numeric($battery) ? (int) $battery : null);
        $batt = $batt !== null && $batt >= 0 && $batt <= 100 ? $batt : null;
        Database::query(
            'INSERT INTO bus_crew_fix (bus_id, driver_id, lat, lng, acc, kmh, batt, fix_at)
                  VALUES (:b, :d, :lat, :lng, :acc, :kmh, :batt, :at)
             ON DUPLICATE KEY UPDATE driver_id = VALUES(driver_id), lat = VALUES(lat), lng = VALUES(lng), acc = VALUES(acc),
                  kmh = VALUES(kmh), batt = VALUES(batt), fix_at = VALUES(fix_at)',
            ['b' => $busId, 'd' => $driverId > 0 ? $driverId : null, 'lat' => $best['lat'], 'lng' => $best['lng'],
             'acc' => $best['acc'] !== null ? (int) min(65535, round($best['acc'])) : null, 'kmh' => $best['kmh'],
             'batt' => $batt, 'at' => date('Y-m-d H:i:s', $best['ts'])]
        );
        return ['stored' => true];
    }

    /**
     * crew1: every active bus's parked place from its crew phone, newest first (for the
     * office fleet map / GPS center). Older than $maxAgeH hours is left out.
     *
     * @return list<array{busId:int, bus:string, busName:string, driver:string, driverPhone:string, lat:float, lng:float, acc:?int, kmh:?int, batt:?int, fixAt:string, ageSec:int}>
     */
    public static function crewFixes(?int $now = null, int $maxAgeH = 72): array
    {
        $now = $now ?? time();
        if (!self::crewFixAvailable()) {
            return [];
        }
        $out = [];
        foreach (Database::fetchAll(
            'SELECT f.*, b.bus_number, b.bus_name, d.full_name, d.phone
               FROM bus_crew_fix f JOIN buses b ON b.id = f.bus_id LEFT JOIN drivers d ON d.id = f.driver_id
              WHERE b.is_active = 1 AND f.fix_at >= :since ORDER BY f.fix_at DESC',
            ['since' => date('Y-m-d H:i:s', $now - $maxAgeH * 3600)]
        ) as $r) {
            $out[] = [
                'busId'       => (int) $r['bus_id'],
                'bus'         => (string) $r['bus_number'],
                'busName'     => (string) $r['bus_name'],
                'driver'      => (string) ($r['full_name'] ?? ''),
                'driverPhone' => (string) ($r['phone'] ?? ''),
                'lat'         => (float) $r['lat'],
                'lng'         => (float) $r['lng'],
                'acc'         => $r['acc'] !== null ? (int) $r['acc'] : null,
                'kmh'         => $r['kmh'] !== null ? (int) round((float) $r['kmh']) : null,
                'batt'        => $r['batt'] !== null ? (int) $r['batt'] : null,
                'fixAt'       => (string) $r['fix_at'],
                'ageSec'      => max(0, $now - (int) strtotime((string) $r['fix_at'])),
            ];
        }
        return $out;
    }

    /**
     * app1226: "wrong bus" - the phone leaves a departure WITHOUT ending it. The row goes back to not started, its wrong
     * place is wiped, and this phone does not start it by itself again; the right crew starts it as usual.
     */
    public static function release(array $trip, int $deviceId): void
    {
        Database::update('live_trips', ['status' => 'pending', 'driver_id' => null, 'device_id' => null, 'started_at' => null, 'ended_at' => null,
            'current_stop' => null, 'last_lat' => null, 'last_lng' => null, 'last_bearing' => null, 'last_speed' => null, 'last_acc_m' => null, 'last_ping_at' => null],
            "id = :id AND device_id = :dev AND status IN ('running','paused')", ['id' => (int) $trip['id'], 'dev' => $deviceId]);
        Database::run("INSERT INTO kv_store (kscope, kkey, kvalue, updated_by) VALUES ('driver_release', :k, '1', 'driver')
                       ON DUPLICATE KEY UPDATE kvalue = '1'", ['k' => $deviceId . ':' . (int) $trip['schedule_id']]);
    }

    /**
     * app1226: who runs this departure on ANOTHER live phone now (heard from inside takeoverSeconds), or null.
     *
     * @return array{name:string, ago:int}|null
     */
    public static function liveHolder(int $scheduleId, int $deviceId, int $driverId, ?int $now = null): ?array
    {
        $now = $now ?? time();
        $r = Database::fetch(
            "SELECT lt.driver_id, lt.last_ping_at, dd.last_seen, d.full_name FROM live_trips lt
               JOIN driver_devices dd ON dd.id = lt.device_id AND dd.revoked_at IS NULL
               LEFT JOIN drivers d ON d.id = lt.driver_id
              WHERE lt.trip_ref = :ref AND lt.status = 'running' AND lt.device_id <> :dev",
            ['ref' => self::tripRef($scheduleId), 'dev' => $deviceId]);
        if ($r === null || (int) $r['driver_id'] === $driverId) {
            return null;   // the same person's other phone: nothing to ask
        }
        $last = max($r['last_ping_at'] !== null ? (int) strtotime((string) $r['last_ping_at']) : 0,
            $r['last_seen'] !== null ? (int) strtotime((string) $r['last_seen']) : 0);
        return $last > 0 && $now - $last < self::takeoverSeconds() ? ['name' => (string) $r['full_name'], 'ago' => max(0, $now - $last)] : null;
    }

    public static function end(int $tripId, ?int $now = null): void
    {
        Database::update('live_trips', ['status' => 'completed', 'ended_at' => date('Y-m-d H:i:s', $now ?? time())],
            "id = :id AND status IN ('running','paused')", ['id' => $tripId]);
    }

    /** One live trip by id, or null. */
    public static function find(int $tripId): ?array
    {
        return Database::fetch('SELECT * FROM live_trips WHERE id = :id', ['id' => $tripId]);
    }

    /**
     * Store a batch of fixes from the phone and move the coach to the newest
     * usable one. Invalid points are acknowledged too, so the phone drops
     * them instead of re-sending them for ever.
     *
     * A GPS tracker (includes/gpstrackers.php) passes $keepSeq = true: its seq
     * is the fix's unix second, and writing that into last_seq would make a
     * driver phone on the same trip jump its own counter to it (the app bumps
     * to lastSeq) and drop its unsent queue on the next ack.
     *
     * @param array<string,mixed> $trip  live_trips row
     * @param list<mixed> $points  [{seq, t (ms), lat, lng, kmh?, brg?, acc?}]
     * @return array{ack: int, stored: int, moved: bool}
     */
    public static function ingest(array $trip, array $points, ?int $now = null, bool $keepSeq = false): array
    {
        $now     = $now ?? time();
        $tripId  = (int) $trip['id'];
        $ack     = (int) ($trip['last_seq'] ?? 0);
        $stored  = 0;
        $latestTs  = $trip['last_ping_at'] !== null ? (int) strtotime((string) $trip['last_ping_at']) : 0;
        $latestLat = $trip['last_lat'] !== null ? (float) $trip['last_lat'] : null;
        $latestLng = $trip['last_lng'] !== null ? (float) $trip['last_lng'] : null;
        $best      = null;

        $clean = [];
        foreach (array_slice($points, 0, self::MAX_BATCH) as $p) {
            if (!is_array($p)) { continue; }
            $seq = (int) ($p['seq'] ?? 0);
            if ($seq <= 0) { continue; }
            $ack = max($ack, $seq);
            $pt  = self::cleanPoint($p, $now);
            if ($pt !== null) {
                $clean[] = ['seq' => $seq] + $pt;
            }
        }
        usort($clean, static fn(array $a, array $b): int => $a['ts'] <=> $b['ts']);

        /* The previous accurate fix the phone sent (stored or not): two fixes
           that agree with EACH OTHER outvote one old outlier, so a single
           bad fix can never pin the coach in place. */
        $prev = Database::fetch(
            'SELECT latitude, longitude, recorded_at FROM trip_locations
              WHERE trip_id = :t AND (accuracy_m IS NULL OR accuracy_m <= :a)
              ORDER BY recorded_at DESC LIMIT 1',
            ['t' => $tripId, 'a' => self::MOVE_MAX_ACC_M]
        );
        $prevPt = $prev === null ? null : ['lat' => (float) $prev['latitude'], 'lng' => (float) $prev['longitude'], 'ts' => (int) strtotime((string) $prev['recorded_at'])];
        $plausible = static function (?array $a, array $b): bool {
            if ($a === null) { return false; }
            $km = EtaAlerts::haversineKm($a['lat'], $a['lng'], $b['lat'], $b['lng']);
            return $km <= 0.5 || $km / (max(1, abs($b['ts'] - $a['ts'])) / 3600) <= self::MAX_JUMP_KMH;
        };

        $recvSql = date('Y-m-d H:i:s', $now);
        foreach ($clean as $pt) {
            $stored += Database::insertIgnore('trip_locations', [   // new id, or 0 = already stored
                'trip_id'     => $tripId,
                'seq'         => $pt['seq'],
                'latitude'    => $pt['lat'],
                'longitude'   => $pt['lng'],
                'bearing'     => $pt['brg'],
                'speed_kmh'   => $pt['kmh'],
                'accuracy_m'  => $pt['acc'],
                'recorded_at' => date('Y-m-d H:i:s', $pt['ts']),
                'received_at' => $recvSql,
            ]) > 0 ? 1 : 0;
            if ($pt['acc'] !== null && $pt['acc'] > self::MOVE_MAX_ACC_M) { continue; } // too coarse to move the coach
            $prevOk = $prevPt !== null && $prevPt['ts'] > $latestTs && $prevPt['ts'] < $pt['ts'] && $plausible($prevPt, $pt);
            if ($prevPt === null || $pt['ts'] > $prevPt['ts']) { $prevPt = $pt; }
            if ($pt['ts'] <= $latestTs) { continue; }                                  // older than the coach already shown
            $shown = $latestLat !== null && $latestTs > 0 ? ['lat' => $latestLat, 'lng' => (float) $latestLng, 'ts' => $latestTs] : null;
            if ($shown !== null && !$plausible($shown, $pt) && !$prevOk) {
                continue;   // a jump no coach can make - unless the fix before it agrees (then the shown one was wrong)
            }
            $best = $pt; $latestTs = $pt['ts']; $latestLat = $pt['lat']; $latestLng = $pt['lng'];
        }

        $upd = $keepSeq ? [] : ['last_seq' => $ack];
        if ($best !== null) {
            $upd += [
                'last_lat'     => $best['lat'],
                'last_lng'     => $best['lng'],
                'last_bearing' => $best['brg'],
                'last_speed'   => $best['kmh'],
                'last_acc_m'   => $best['acc'] !== null ? (int) round($best['acc']) : null,
                'last_ping_at' => date('Y-m-d H:i:s', $best['ts']),
            ];
        }
        if ($upd !== []) {
            Database::update('live_trips', $upd, 'id = :id', ['id' => $tripId]);
        }
        return ['ack' => $ack, 'stored' => $stored, 'moved' => $best !== null];
    }

    /**
     * One phone point, checked. Null = not a usable position at all.
     *
     * @param array<string,mixed> $p
     * @return array{ts:int,lat:float,lng:float,kmh:?float,brg:?int,acc:?float}|null
     */
    public static function cleanPoint(array $p, int $now): ?array
    {
        if (!is_numeric($p['lat'] ?? null) || !is_numeric($p['lng'] ?? null)) {
            return null;
        }
        $lat = (float) $p['lat']; $lng = (float) $p['lng'];
        // India + Nepal, generously. Anything else is a broken fix (0,0 above all).
        if ($lat < 6.0 || $lat > 37.5 || $lng < 68.0 || $lng > 98.0) {
            return null;
        }
        $ts = is_numeric($p['t'] ?? null) ? (int) floor((float) $p['t'] / 1000) : $now;
        if ($ts > $now + 120) { $ts = $now; }            // a phone clock running ahead
        if ($ts < $now - 4 * 86400) { return null; }     // days old: not this trip
        $kmh = is_numeric($p['kmh'] ?? null) ? max(0.0, min(200.0, (float) $p['kmh'])) : null;
        $brg = is_numeric($p['brg'] ?? null) ? ((int) round((float) $p['brg']) % 360 + 360) % 360 : null;
        $acc = is_numeric($p['acc'] ?? null) ? max(0.0, min(99999.0, (float) $p['acc'])) : null;
        return ['ts' => $ts, 'lat' => round($lat, 7), 'lng' => round($lng, 7),
                'kmh' => $kmh !== null ? round($kmh, 2) : null, 'brg' => $brg, 'acc' => $acc !== null ? round($acc, 2) : null];
    }

    /** The live_trips row of one schedule while the driver app runs it (or ran it lately). */
    public static function forSchedule(int $scheduleId): ?array
    {
        if (!self::available()) {
            return null;
        }
        $row = Database::fetch(
            "SELECT * FROM live_trips WHERE trip_ref = :ref AND status IN ('running','paused','completed')",
            ['ref' => self::tripRef($scheduleId)]
        );
        if ($row === null) {
            return null;
        }
        $last = $row['last_ping_at'] ?? $row['started_at'] ?? null;
        if ($last !== null && time() - (int) strtotime((string) $last) > self::STALE_TRIP_H * 3600) {
            return null;   // an old trip nobody ended: it says nothing about today
        }
        return $row;
    }

    /**
     * The driver app's position for one schedule, in the EtaAlerts::fix()
     * shape, plus whether the trip HAS a driver app at all (then nobody may
     * fall back to the anonymous `livebus` key for it).
     *
     * @return array{0: ?array{lat:float,lng:float,kmh:?float}, 1: string, 2: ?int, 3: bool}
     *         [fix, why-not, age in seconds, trip has a driver app]
     */
    public static function fixFor(int $scheduleId, ?int $now = null): array
    {
        $now = $now ?? time();
        $row = self::forSchedule($scheduleId);
        if ($row === null) {
            return [null, 'no driver app on this trip', null, false];
        }
        if ((string) $row['status'] === 'completed') {
            return [null, 'the driver ended this trip', null, true];
        }
        if ($row['last_ping_at'] === null || $row['last_lat'] === null) {
            return [null, 'the driver has not sent a position yet', null, true];
        }
        $age = $now - (int) strtotime((string) $row['last_ping_at']);
        if ($age > EtaAlerts::FIX_MAX_AGE_SEC || $age < -120) {
            return [null, 'position is ' . max(0, (int) round($age / 60)) . ' min old', max(0, $age), true];
        }
        if ($row['last_acc_m'] !== null && (int) $row['last_acc_m'] > EtaAlerts::FIX_MAX_ACC_M) {
            return [null, 'GPS accuracy ' . (int) $row['last_acc_m'] . ' m', max(0, $age), true];
        }
        return [[
            'lat' => (float) $row['last_lat'],
            'lng' => (float) $row['last_lng'],
            'kmh' => $row['last_speed'] !== null ? (float) $row['last_speed'] : null,
            'acc' => $row['last_acc_m'] !== null ? (float) $row['last_acc_m'] : null,
            'brg' => $row['last_bearing'] !== null ? (int) $row['last_bearing'] : null,
        ], '', max(0, $age), true];
    }

    /**
     * Every coach the driver app is running now with a usable fix, as the
     * schedule rows EtaAlerts::candidates() returns plus 'fix'.
     *
     * @return list<array<string,mixed>>
     */
    public static function runningWithFix(?int $now = null): array
    {
        $now = $now ?? time();
        if (!self::available()) {
            return [];
        }
        $rows = Database::fetchAll(
            "SELECT s.id, s.route_id, s.travel_date, s.delay_minutes,
                    COALESCE(s.dep_time_override, r.dep_time) AS dep_time, r.from_city, r.to_city
               FROM live_trips lt
               JOIN schedules s ON s.id = lt.schedule_id
               JOIN routes r ON r.id = s.route_id
              WHERE lt.status = 'running' AND lt.last_ping_at >= :since",
            ['since' => date('Y-m-d H:i:s', $now - EtaAlerts::FIX_MAX_AGE_SEC)]
        );
        $out = [];
        foreach ($rows as $r) {
            [$fix] = self::fixFor((int) $r['id'], $now);
            if ($fix === null) {
                continue;
            }
            $dep   = (int) strtotime($r['travel_date'] . ' ' . $r['dep_time']) + (int) $r['delay_minutes'] * 60;
            $out[] = $r + ['dep_ts' => $dep, 'fix' => $fix];
        }
        return $out;
    }

    /**
     * Schedule ids the driver app is running (fresh or not) - the anonymous
     * `livebus` key must not answer for these.
     *
     * @return array<int,true>
     */
    public static function runningScheduleIds(?int $now = null): array
    {
        $now = $now ?? time();
        if (!self::available()) {
            return [];
        }
        $ids = [];
        foreach (Database::fetchAll(
            "SELECT schedule_id FROM live_trips WHERE status IN ('running','paused') AND schedule_id IS NOT NULL
                AND COALESCE(last_ping_at, started_at) >= :since",
            ['since' => date('Y-m-d H:i:s', $now - self::STALE_TRIP_H * 3600)]
        ) as $r) {
            $ids[(int) $r['schedule_id']] = true;
        }
        return $ids;
    }

    /**
     * The office map: every trip the driver app is running, newest fix first.
     *
     * @return list<array<string,mixed>>
     */
    public static function fleet(?int $now = null): array
    {
        $now = $now ?? time();
        if (!self::available()) {
            return [];
        }
        $rows = Database::fetchAll(
            "SELECT lt.id, lt.schedule_id, lt.route_id, lt.status, lt.last_lat, lt.last_lng, lt.last_bearing,
                    lt.last_speed, lt.last_acc_m, lt.last_ping_at, lt.started_at,
                    r.route_code, r.from_city, r.to_city, s.travel_date,
                    COALESCE(s.dep_time_override, r.dep_time) AS dep_time,
                    b.bus_number, d.full_name AS driver_name, d.phone AS driver_phone,
                    (SELECT COUNT(*) FROM booking_seats bs WHERE bs.schedule_id = lt.schedule_id AND bs.released_at IS NULL) AS pax
               FROM live_trips lt
               JOIN routes r ON r.id = lt.route_id
               LEFT JOIN schedules s ON s.id = lt.schedule_id
               LEFT JOIN buses b ON b.id = COALESCE(lt.bus_id, s.bus_id)
               LEFT JOIN drivers d ON d.id = lt.driver_id
              WHERE lt.status IN ('running','paused')
                AND COALESCE(lt.last_ping_at, lt.started_at) >= :since
              ORDER BY lt.last_ping_at DESC",
            ['since' => date('Y-m-d H:i:s', $now - self::STALE_TRIP_H * 3600)]
        );
        $out = [];
        foreach ($rows as $r) {
            $age = $r['last_ping_at'] !== null ? max(0, $now - (int) strtotime((string) $r['last_ping_at'])) : null;
            $out[] = [
                'tripId'     => (int) $r['id'],
                'scheduleId' => (int) $r['schedule_id'],
                'routeId'    => (int) $r['route_id'],
                'route'      => trim($r['from_city'] . ' → ' . $r['to_city']),
                'routeCode'  => (string) $r['route_code'],
                'date'       => (string) ($r['travel_date'] ?? ''),
                'dep'        => substr((string) ($r['dep_time'] ?? ''), 0, 5),
                'bus'        => (string) ($r['bus_number'] ?? ''),
                'driver'     => (string) ($r['driver_name'] ?? ''),
                'driverPhone'=> (string) ($r['driver_phone'] ?? ''),
                'pax'        => (int) $r['pax'],
                'lat'        => $r['last_lat'] !== null ? (float) $r['last_lat'] : null,
                'lng'        => $r['last_lng'] !== null ? (float) $r['last_lng'] : null,
                'bearing'    => $r['last_bearing'] !== null ? (int) $r['last_bearing'] : null,
                'kmh'        => $r['last_speed'] !== null ? (int) round((float) $r['last_speed']) : null,
                'acc'        => $r['last_acc_m'] !== null ? (int) $r['last_acc_m'] : null,
                'ageSec'     => $age,
                'live'       => $age !== null && $age <= EtaAlerts::FIX_MAX_AGE_SEC,
            ];
        }
        return $out;
    }
}
