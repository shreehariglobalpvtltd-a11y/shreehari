<?php
/**
 * =====================================================================
 *  TripGeo — automatic trip events from GPS, LOG-ONLY ("shadow mode")
 *  (MAP-100 #29 geofences + #48 automatic trip events, map3, 2 Dec 2026).
 *
 *  Every pinned stop of a route is a fence (a circle): 300 m in / 500 m
 *  out for an ordinary stop, 1,000 / 1,500 m for the first and last stop
 *  and the India-Nepal border (yards, parking, the crossing). The 200 m+
 *  between "in" and "out" is the GPS-jitter margin, so a bus standing at
 *  the edge is ONE visit. From the coach's own fixes (trip_locations,
 *  driver app + trackers) it writes, in its own table trip_geo_events:
 *
 *    stop      entered a stop's fence (at = the fix time), left_at + dwell
 *              when it left; or "interp" - two fixes either side of the
 *              stop within 20 min, time interpolated along the road km
 *    departed  left the first stop's fence (at = the last fix inside),
 *              never earlier than 1 h before the timetable departure
 *    border    entered the border fence - not when the trip STARTS there
 *              (a from-Nepal coach at Rupaidiha)
 *    arrived   inside the last stop's fence for 2 min (at = entering), or
 *              the trip ended within 2 km of it
 *
 *  Times are always the fix's own recorded_at, never when it reached us.
 *  A fix worse than 100 m, an impossible jump (> 150 km/h) or one older
 *  than the last one used is not used (the nightly replay re-reads the
 *  whole trail in order, so a late offline batch still counts).
 *
 *  SHADOW: it writes ONLY trip_geo_events (+ its own kv_store state). It
 *  never touches schedules, trip_status, trip_events, live_trips,
 *  driver_events, trip_stop_times or journey_notices, and never sends a
 *  message, push or alert (tests/map3-geo-test.php checks this). The
 *  office compares it with their own clicks before anything is promoted.
 *  The passenger page reads it only as "actual time" on the journey rail
 *  (WhereIs::timeline, switch track_actual_on).
 *
 *  Switch geo_shadow_on (default 1). Run by cron/eta-alerts.php (every
 *  3 min) and replayed for ended trips by cron/stop-timing.php (nightly).
 * ===================================================================== */

declare(strict_types=1);

if (!defined('SHG_APP') && !defined('SHG_CLI')) {
    http_response_code(403);
    exit('Forbidden');
}

require_once __DIR__ . '/etaalerts.php';
require_once __DIR__ . '/boarding.php';
require_once __DIR__ . '/livetrips.php';

final class TripGeo
{
    public const RULE_VER = 1;
    public const R_IN = 300.0;          // metres - ordinary stop
    public const R_OUT = 500.0;
    public const R_IN_BIG = 1000.0;     // first / last stop and the border
    public const R_OUT_BIG = 1500.0;
    public const MAX_ACC_M = 100.0;     // LiveTrips::MOVE_MAX_ACC_M
    public const MAX_KMH = 150.0;       // an impossible jump
    public const JUMP_OK_KM = 0.5;
    public const GAP_MAX_SEC = 1200;    // StopTiming::MAX_GAP_SEC
    public const OFF_MAX_KM = 2.0;      // a fix this far from the road is not used for a gap pass
    public const DEPART_EARLY_SEC = 3600;
    public const ARRIVE_DWELL_SEC = 120;
    public const ARRIVE_END_KM = 2.0;
    private const KV = 'geo_shadow';

    public static function enabled(): bool
    {
        return Settings::getBool('geo_shadow_on', true);
    }

    private static ?bool $avail = null;
    public static function available(): bool
    {
        if (self::$avail === null) {
            try {
                Database::fetch('SELECT id FROM trip_geo_events LIMIT 1');
                self::$avail = true;
            } catch (Throwable $e) {
                self::$avail = false;
            }
        }
        return self::$avail;
    }

    /**
     * The fences of one route, in travel order: pinned, active stops only.
     * 'origin' / 'dest' only when the route's REAL first / last stop is
     * pinned (an unpinned Surat never makes Kamrej the "departed" stop);
     * 'border' never on the stop the route starts at.
     *
     * @return list<array{id:int, name:string, lat:float, lng:float, km:?float, border:bool, role:string, rIn:float, rOut:float, off:?int}>
     */
    public static function fences(int $routeId): array
    {
        require_once __DIR__ . '/tripevents.php';
        $dep = (string) Database::scalar('SELECT dep_time FROM routes WHERE id = :r', ['r' => $routeId], '00:00:00');
        $rows = TripEvents::routeStops($routeId, $dep);
        $pinned = array_values(array_filter($rows, static fn(array $s): bool => $s['lat'] !== null && $s['lng'] !== null));
        if ($pinned === []) {
            return [];
        }
        $firstId = (int) $rows[0]['id'];
        $lastId = (int) $rows[count($rows) - 1]['id'];
        $offs = [];
        foreach (Boarding::journeyLine($rows, [], $dep) as $it) {
            foreach ((array) ($it['ids'] ?? []) as $id) {
                $offs[(int) $id] = $it['offMin'] ?? null;
            }
        }
        $geo = EtaAlerts::routeLine($routeId);
        $out = [];
        foreach ($pinned as $s) {
            $id = (int) $s['id'];
            $at = EtaAlerts::locate($geo, (float) $s['lat'], (float) $s['lng']);
            $role = $id === $firstId ? 'origin' : ($id === $lastId ? 'dest' : 'stop');
            $border = !empty($s['isBorder']) && $id !== $firstId;
            $big = $role !== 'stop' || !empty($s['isBorder']);
            $out[] = ['id' => $id, 'name' => (string) $s['name'], 'lat' => (float) $s['lat'], 'lng' => (float) $s['lng'],
                      'km' => $at !== null && $at['off'] <= self::OFF_MAX_KM ? (float) $at['km'] : null, 'border' => $border, 'role' => $role,
                      'rIn' => $big ? self::R_IN_BIG : self::R_IN, 'rOut' => $big ? self::R_OUT_BIG : self::R_OUT,
                      'off' => isset($offs[$id]) && $offs[$id] !== null ? (int) $offs[$id] : null];
        }
        return $out;
    }

    /** A coach this far from its first stop has clearly left (km). */
    public const UNDERWAY_KM = 5.0;
    /** Before the departure (with the office's delay) minus this, a coach away from its first stop is not "on the trip" yet. */
    public const LEAD_SEC = 900;
    /** A stop more than this behind the last one logged is the coach going the wrong way (repositioning), not a stop of the trip. */
    public const BACK_KM = 5.0;

    /** A new trip's state. */
    public static function freshState(): array
    {
        return ['lastTs' => 0, 'prev' => null, 'rej' => null, 'in' => [], 'seen' => [], 'origin' => false, 'go' => false, 'pend' => null,
                'dep' => false, 'arr' => false, 'bord' => false, 'lastKm' => null, 'skipped' => 0];
    }

    /**
     * One fix through the rules - PURE (no database, no clock).
     *
     * Nothing but the first stop is logged before the trip is under way:
     *  - left the first stop's fence no earlier than an hour before the
     *    departure (with the office's delay) - "departed" is kept PENDING and
     *    written only once the coach is 5 km out or at the next stop, and only
     *    when the last fix inside and the first one outside are at most 20 min
     *    apart (else the moment is unknown and nothing is written); coming back
     *    into the first stop's fence cancels it;
     *  - or tracking began away from the first stop, within 15 min of the
     *    departure (with delay); or the coach is already 5 km out.
     * Stops are taken in route order (a stop more than 5 km behind the last one
     * logged is the coach repositioning). One wild fix never blocks the rest:
     * two fixes that agree with each other replace it as the anchor.
     *
     * @param array<string,mixed> $st    freshState() shape
     * @param array<string,mixed> $fix   {id, t (unix), lat, lng, kmh?, acc?, km? (road km), off? (km from the road)}
     * @param list<array<string,mixed>> $fences fences()
     * @param array<string,mixed> $ctx   {depTs (departure WITH the office's delay, unix), how: 'fix'|'replay'}
     * @return array{0: array<string,mixed>, 1: list<array<string,mixed>>} [state, events]
     */
    public static function step(array $st, array $fix, array $fences, array $ctx): array
    {
        $st += self::freshState();
        $ev = [];
        $t = (int) $fix['t'];
        $acc = isset($fix['acc']) && $fix['acc'] !== null ? (float) $fix['acc'] : null;
        if (($acc !== null && $acc > self::MAX_ACC_M) || $t <= (int) $st['lastTs']) {
            $st['skipped']++;
            return [$st, $ev];
        }
        $plausible = static function (?array $a, array $b): bool {
            if ($a === null) {
                return true;
            }
            $dKm = EtaAlerts::haversineKm((float) $a['lat'], (float) $a['lng'], (float) $b['lat'], (float) $b['lng']);
            $dt = max(1, (int) $b['t'] - (int) $a['t']);
            return $dKm <= self::JUMP_OK_KM || $dKm / ($dt / 3600) <= self::MAX_KMH;
        };
        if (!$plausible($st['prev'], $fix)) {
            if ($st['rej'] !== null && (int) $st['rej']['t'] < $t && $plausible($st['rej'], $fix)) {
                $st['prev'] = $st['rej'];   // two fixes agree: the old anchor was the wild one
            } else {
                $st['rej'] = ['t' => $t, 'lat' => (float) $fix['lat'], 'lng' => (float) $fix['lng'], 'km' => null, 'off' => 99.0];
                $st['skipped']++;
                return [$st, $ev];
            }
        }
        $st['rej'] = null;
        $prev = $st['prev'];
        $how = ($ctx['how'] ?? 'fix') === 'replay' ? 'replay' : 'fix';
        $depTs = (int) ($ctx['depTs'] ?? 0);
        $row = static fn(string $event, int $stopId, int $at, array $more = []) => ['op' => 'insert', 'event' => $event, 'stop_id' => $stopId, 'at' => $at] + $more;
        $originF = null;
        foreach ($fences as $f) {
            if ($f['role'] === 'origin') { $originF = $f; break; }
        }
        $dOrigin = $originF !== null ? EtaAlerts::haversineKm((float) $fix['lat'], (float) $fix['lng'], $originF['lat'], $originF['lng']) : null;
        if (!$st['go']) {
            if ($originF === null || !$st['origin']) {
                $st['go'] = $t >= $depTs - self::LEAD_SEC && ($dOrigin === null || $dOrigin * 1000 > $originF['rOut']);
            } elseif (!isset($st['in'][(int) $originF['id']]) && $dOrigin > self::UNDERWAY_KM && $t >= $depTs - self::DEPART_EARLY_SEC) {
                $st['go'] = true;   // its exit was not seen (GPS gap): under way, no departure time
            }
        }
        $reached = false;
        foreach ($fences as $f) {
            $d = EtaAlerts::haversineKm((float) $fix['lat'], (float) $fix['lng'], $f['lat'], $f['lng']) * 1000;
            $id = (int) $f['id'];
            if (isset($st['in'][$id])) {
                $v = $st['in'][$id];
                if ($d <= $f['rOut']) {
                    $v['last'] = $t;
                    $v['out'] = 0;
                    $v['minD'] = min((float) $v['minD'], $d);
                    $st['in'][$id] = $v;
                    // ARRIVED: two minutes inside the last stop's fence, on the trip
                    if ($f['role'] === 'dest' && $st['go'] && !$st['arr'] && $t - (int) $v['in'] >= self::ARRIVE_DWELL_SEC) {
                        $st['arr'] = true;
                        $ev[] = $row('arrived', $id, (int) $v['in'], ['fence' => $f['name'], 'dist_m' => (int) round($v['minD']), 'how' => $how, 'fix_id' => $fix['id'] ?? null]);
                    }
                    continue;
                }
                $v['out']++;
                if ($v['out'] >= 2 || $d > $f['rOut'] + 500) {
                    unset($st['in'][$id]);
                    $ev[] = ['op' => 'leave', 'event' => 'stop', 'stop_id' => $id, 'left_at' => (int) $v['last'], 'dwell' => max(0, (int) $v['last'] - (int) $v['in'])];
                    if ($f['role'] === 'origin' && $st['origin'] && !$st['dep'] && (int) $v['last'] >= $depTs - self::DEPART_EARLY_SEC) {
                        $st['go'] = true;
                        $st['pend'] = $t - (int) $v['last'] <= self::GAP_MAX_SEC ? (int) $v['last'] : null;
                    }
                } else {
                    $st['in'][$id] = $v;
                }
                continue;
            }
            if ($d > $f['rIn']) {
                continue;
            }
            if ($f['role'] === 'origin') {
                $st['in'][$id] = ['in' => $t, 'last' => $t, 'minD' => $d, 'out' => 0];
                $st['origin'] = true;
                if (!$st['dep']) {          // back at the start before the departure was sure: not left after all
                    $st['go'] = false;
                    $st['pend'] = null;
                }
                if (empty($st['seen'][$id])) {
                    $st['seen'][$id] = true;
                    $ev[] = $row('stop', $id, $t, ['fence' => $f['name'], 'dist_m' => (int) round($d), 'acc_m' => $acc !== null ? (int) round($acc) : null,
                        'how' => $how, 'fix_id' => $fix['id'] ?? null, 'off' => $f['off']]);
                }
                continue;
            }
            if (!$st['go'] || ($f['km'] !== null && $st['lastKm'] !== null && $f['km'] < (float) $st['lastKm'] - self::BACK_KM)) {
                continue;   // not on the trip yet, or going the wrong way
            }
            $st['in'][$id] = ['in' => $t, 'last' => $t, 'minD' => $d, 'out' => 0];
            $reached = true;
            if (empty($st['seen'][$id])) {
                $st['seen'][$id] = true;
                $st['lastKm'] = $f['km'] ?? $st['lastKm'];
                $ev[] = $row('stop', $id, $t, ['fence' => $f['name'], 'dist_m' => (int) round($d), 'acc_m' => $acc !== null ? (int) round($acc) : null,
                    'how' => $how, 'fix_id' => $fix['id'] ?? null, 'off' => $f['off']]);
            }
            if ($f['border'] && !$st['bord']) {
                $st['bord'] = true;
                $ev[] = $row('border', $id, $t, ['fence' => $f['name'], 'dist_m' => (int) round($d), 'how' => $how, 'fix_id' => $fix['id'] ?? null]);
            }
        }
        // a pass between two fixes (GPS sparse at that stop): on the trip, along the road, within 20 min,
        // and only when the road km moved about as far as the coach did (a fix snapped to another part of the line is no pass)
        $km = isset($fix['km']) && $fix['km'] !== null ? (float) $fix['km'] : null;
        $off = isset($fix['off']) && $fix['off'] !== null ? (float) $fix['off'] : 99.0;
        if ($st['go'] && $prev !== null && $km !== null && $prev['km'] !== null && $off <= self::OFF_MAX_KM && (float) $prev['off'] <= self::OFF_MAX_KM
            && $t - (int) $prev['t'] <= self::GAP_MAX_SEC && $km > (float) $prev['km']
            && $km - (float) $prev['km'] <= 1.5 * EtaAlerts::haversineKm((float) $prev['lat'], (float) $prev['lng'], (float) $fix['lat'], (float) $fix['lng']) + 1.0) {
            foreach ($fences as $f) {
                $id = (int) $f['id'];
                if ($f['role'] === 'origin' || !empty($st['seen'][$id]) || $f['km'] === null || !($f['km'] > (float) $prev['km'] && $f['km'] <= $km) || isset($st['in'][$id])) {
                    continue;
                }
                $st['seen'][$id] = true;
                $st['lastKm'] = $f['km'];
                $reached = true;
                $at = (int) round((int) $prev['t'] + ($f['km'] - (float) $prev['km']) / ($km - (float) $prev['km']) * ($t - (int) $prev['t']));
                $ev[] = $row('stop', $id, $at, ['fence' => $f['name'], 'how' => 'interp', 'fix_id' => $fix['id'] ?? null, 'off' => $f['off']]);
                if ($f['border'] && !$st['bord']) {
                    $st['bord'] = true;
                    $ev[] = $row('border', $id, $at, ['fence' => $f['name'], 'how' => 'interp', 'fix_id' => $fix['id'] ?? null]);
                }
            }
        }
        // the pending departure is sure once the coach is 5 km out or at the next stop
        if (!$st['dep'] && $st['pend'] !== null && $originF !== null && ($reached || $dOrigin > self::UNDERWAY_KM)) {
            $st['dep'] = true;
            $ev[] = $row('departed', (int) $originF['id'], (int) $st['pend'], ['fence' => $originF['name'], 'how' => $how, 'fix_id' => $fix['id'] ?? null]);
            $st['pend'] = null;
        }
        $st['prev'] = ['t' => $t, 'lat' => (float) $fix['lat'], 'lng' => (float) $fix['lng'], 'km' => $km, 'off' => $off];
        $st['lastTs'] = $t;
        return [$st, $ev];
    }

    /**
     * The trip ended: close an open visit at its last fix inside, and
     * "arrived" when the coach ended within 2 km of the last stop.
     *
     * @return list<array<string,mixed>>
     */
    public static function finish(array $st, array $fences): array
    {
        $ev = [];
        $dest = $fences === [] ? null : $fences[count($fences) - 1];
        foreach ($st['in'] as $id => $v) {
            $ev[] = ['op' => 'leave', 'event' => 'stop', 'stop_id' => (int) $id, 'left_at' => (int) $v['last'], 'dwell' => max(0, (int) $v['last'] - (int) $v['in'])];
        }
        if ($dest !== null && $dest['role'] === 'dest' && !empty($st['go']) && !$st['arr'] && $st['prev'] !== null) {
            $d = EtaAlerts::haversineKm((float) $st['prev']['lat'], (float) $st['prev']['lng'], $dest['lat'], $dest['lng']);
            if ($d <= self::ARRIVE_END_KM) {
                $at = isset($st['in'][(int) $dest['id']]) ? (int) $st['in'][(int) $dest['id']]['in'] : (int) $st['prev']['t'];
                $ev[] = ['op' => 'insert', 'event' => 'arrived', 'stop_id' => (int) $dest['id'], 'at' => $at, 'fence' => $dest['name'], 'dist_m' => (int) round($d * 1000), 'how' => 'fix'];
            }
        }
        return $ev;
    }

    /** Write one trip's events (INSERT IGNORE - once per trip, event and stop). */
    private static function apply(array $trip, array $events, ?int $planDep): int
    {
        $n = 0;
        foreach ($events as $e) {
            if ($e['op'] === 'leave') {
                Database::run('UPDATE trip_geo_events SET left_at = :l, dwell_sec = :d WHERE live_trip_id = :t AND event = \'stop\' AND stop_id = :s AND left_at IS NULL',
                    ['l' => date('Y-m-d H:i:s', (int) $e['left_at']), 'd' => (int) $e['dwell'], 't' => (int) $trip['id'], 's' => (int) $e['stop_id']]);
                continue;
            }
            $plan = $planDep !== null && isset($e['off']) && $e['off'] !== null ? date('Y-m-d H:i:s', $planDep + (int) $e['off'] * 60) : null;
            $st = Database::query(
                'INSERT IGNORE INTO trip_geo_events (live_trip_id, schedule_id, route_id, event, stop_id, fence, at, how, dist_m, acc_m, plan_at, fix_id, rule_ver, created_at)
                 VALUES (:t, :s, :r, :e, :sid, :f, :a, :h, :d, :acc, :p, :fx, :v, :c)',
                ['t' => (int) $trip['id'], 's' => isset($trip['schedule_id']) ? (int) $trip['schedule_id'] : null, 'r' => (int) $trip['route_id'],
                 'e' => $e['event'], 'sid' => (int) $e['stop_id'], 'f' => isset($e['fence']) ? mb_substr((string) $e['fence'], 0, 120) : null,
                 'a' => date('Y-m-d H:i:s', (int) $e['at']), 'h' => (string) ($e['how'] ?? 'fix'),
                 'd' => isset($e['dist_m']) && $e['dist_m'] !== null ? min(65535, (int) $e['dist_m']) : null,
                 'acc' => isset($e['acc_m']) && $e['acc_m'] !== null ? min(65535, (int) $e['acc_m']) : null,
                 'p' => $plan, 'fx' => isset($e['fix_id']) && $e['fix_id'] !== null ? (int) $e['fix_id'] : null, 'v' => self::RULE_VER, 'c' => date('Y-m-d H:i:s')]
            );
            $n += $st->rowCount();
        }
        return $n;
    }

    /** The timetable departure of a trip's schedule (no delay), unix. */
    private static function planDep(array $trip): ?int
    {
        return self::planOf($trip)[0];
    }

    /** [timetable departure (unix|null), the office's delay in minutes]. */
    private static function planOf(array $trip): array
    {
        if (empty($trip['schedule_id'])) {
            return [null, 0];
        }
        $r = Database::fetch('SELECT s.travel_date, COALESCE(s.dep_time_override, r.dep_time) AS dep, s.delay_minutes FROM schedules s JOIN routes r ON r.id = s.route_id WHERE s.id = :s',
            ['s' => (int) $trip['schedule_id']]);
        $ts = $r !== null ? strtotime($r['travel_date'] . ' ' . $r['dep']) : false;
        return [$ts === false ? null : (int) $ts, $r !== null ? max(0, (int) $r['delay_minutes']) : 0];
    }

    /** @return array<string,mixed>|null */
    private static function kvGet(string $key): ?array
    {
        $v = Database::scalar('SELECT kvalue FROM kv_store WHERE kscope = :s AND kkey = :k', ['s' => self::KV, 'k' => $key], null);
        $j = is_string($v) ? json_decode($v, true) : null;
        return is_array($j) ? $j : null;
    }

    private static function kvPut(string $key, array $val): void
    {
        Database::query("INSERT INTO kv_store (kscope, kkey, kvalue, updated_by) VALUES (:s, :k, :v, 'trip geo')
                         ON DUPLICATE KEY UPDATE kvalue = VALUES(kvalue), updated_by = VALUES(updated_by)",
            ['s' => self::KV, 'k' => $key, 'v' => (string) json_encode($val)]);
    }

    private static function kvDel(string $key): void
    {
        Database::run('DELETE FROM kv_store WHERE kscope = :s AND kkey = :k', ['s' => self::KV, 'k' => $key]);
    }

    /** A trip's fixes as step() reads them, in fix-time order. */
    private static function fixesOf(array $rows, array $geo): array
    {
        usort($rows, static fn(array $a, array $b): int => [(int) $a['t'], (int) $a['id']] <=> [(int) $b['t'], (int) $b['id']]);
        $out = [];
        foreach ($rows as $r) {
            $lat = (float) $r['latitude'];
            $lng = (float) $r['longitude'];
            $at = EtaAlerts::locate($geo, $lat, $lng);
            $out[] = ['id' => (int) $r['id'], 't' => (int) $r['t'], 'lat' => $lat, 'lng' => $lng,
                      'kmh' => $r['speed_kmh'] !== null ? (float) $r['speed_kmh'] : null, 'acc' => $r['accuracy_m'] !== null ? (float) $r['accuracy_m'] : null,
                      'km' => $at !== null ? (float) $at['km'] : null, 'off' => $at !== null ? (float) $at['off'] : null];
        }
        return $out;
    }

    /**
     * The 3-minute pass (cron/eta-alerts.php): the fixes stored since the last
     * pass, trip by trip, through step(); ended trips are finished.
     *
     * @return array<string,int|string>
     */
    public static function runShadow(?int $now = null): array
    {
        $now = $now ?? time();
        if (!self::enabled() || !self::available() || !LiveTrips::available()) {
            return ['skipped' => 'off'];
        }
        $wm = self::kvGet('wm');
        $from = $wm !== null ? (int) ($wm['id'] ?? 0)
            : (int) Database::scalar('SELECT COALESCE(MIN(id) - 1, 0) FROM trip_locations WHERE recorded_at >= :t', ['t' => date('Y-m-d H:i:s', $now - 6 * 3600)], 0);
        if ($wm === null && $from === 0) {
            $from = (int) Database::scalar('SELECT COALESCE(MAX(id), 0) FROM trip_locations', [], 0);
        }
        $rows = Database::fetchAll('SELECT id, trip_id, latitude, longitude, speed_kmh, accuracy_m, UNIX_TIMESTAMP(recorded_at) AS t
                                      FROM trip_locations WHERE id > :w ORDER BY id LIMIT 20000', ['w' => $from]);
        $out = ['fixes' => count($rows), 'events' => 0, 'trips' => 0, 'finished' => 0];
        $byTrip = [];
        $max = $from;
        foreach ($rows as $r) {
            $byTrip[(int) $r['trip_id']][] = $r;
            $max = max($max, (int) $r['id']);
        }
        $fenceCache = [];
        foreach ($byTrip as $tripId => $list) {
            $trip = LiveTrips::find($tripId);
            if ($trip === null || empty($trip['route_id'])) {
                continue;
            }
            $rid = (int) $trip['route_id'];
            $fenceCache[$rid] ??= self::fences($rid);
            $fences = $fenceCache[$rid];
            if ($fences === []) {
                continue;
            }
            $st = (self::kvGet('trip:' . $tripId) ?? []) + self::freshState();
            [$planDep, $delay] = self::planOf($trip);
            $ctx = ['depTs' => $planDep !== null ? $planDep + $delay * 60 : 0, 'how' => 'fix'];
            $geo = EtaAlerts::routeLine($rid);
            if (is_array($st['prev'])) {   // the road line may have been rebuilt since: the anchor's km on today's line
                $pa = EtaAlerts::locate($geo, (float) $st['prev']['lat'], (float) $st['prev']['lng']);
                $st['prev']['km'] = $pa !== null ? (float) $pa['km'] : null;
                $st['prev']['off'] = $pa !== null ? (float) $pa['off'] : 99.0;
            }
            $events = [];
            foreach (self::fixesOf($list, $geo) as $fx) {
                [$st, $ev] = self::step($st, $fx, $fences, $ctx);
                array_push($events, ...$ev);
            }
            $out['events'] += self::apply($trip, $events, $planDep);
            self::kvPut('trip:' . $tripId, $st);
            $out['trips']++;
        }
        // trips that ended: close open visits, "arrived" near the last stop, drop the state
        foreach (Database::fetchAll("SELECT kkey FROM kv_store WHERE kscope = :s AND kkey LIKE 'trip:%'", ['s' => self::KV]) as $k) {
            $tid = (int) substr((string) $k['kkey'], 5);
            $trip = LiveTrips::find($tid);
            if ($trip !== null && !in_array((string) $trip['status'], ['completed'], true)) {
                continue;
            }
            $st = self::kvGet((string) $k['kkey']);
            if ($trip !== null && $st !== null) {
                $st += self::freshState();
                $rid = (int) $trip['route_id'];
                $fenceCache[$rid] ??= self::fences($rid);
                $out['events'] += self::apply($trip, self::finish($st, $fenceCache[$rid]), self::planDep($trip));
            }
            self::kvDel((string) $k['kkey']);
            $out['finished']++;
        }
        self::kvPut('wm', ['id' => $max, 'at' => $now]);
        return $out;
    }

    /**
     * Read a whole trail again in fix order (nightly, for trips that ended):
     * fills what the 3-minute pass missed (late offline batches). Never
     * changes a row already written.
     */
    public static function replayTrip(int $tripId): int
    {
        if (!self::available()) {
            return 0;
        }
        $trip = LiveTrips::find($tripId);
        if ($trip === null || empty($trip['route_id'])) {
            return 0;
        }
        $rid = (int) $trip['route_id'];
        $fences = self::fences($rid);
        if ($fences === []) {
            return 0;
        }
        $rows = Database::fetchAll('SELECT id, trip_id, latitude, longitude, speed_kmh, accuracy_m, UNIX_TIMESTAMP(recorded_at) AS t
                                      FROM trip_locations WHERE trip_id = :t ORDER BY recorded_at, id', ['t' => $tripId]);
        [$planDep, $delay] = self::planOf($trip);
        $st = self::freshState();
        $events = [];
        foreach (self::fixesOf($rows, EtaAlerts::routeLine($rid)) as $fx) {
            [$st, $ev] = self::step($st, $fx, $fences, ['depTs' => $planDep !== null ? $planDep + $delay * 60 : 0, 'how' => 'replay']);
            array_push($events, ...$ev);
        }
        if ((string) $trip['status'] === 'completed') {
            array_push($events, ...self::finish($st, $fences));
        }
        return self::apply($trip, $events, $planDep);
    }

    /** Nightly: replay the trips that ended in the last $days days. */
    public static function replayRecent(int $days = 3): array
    {
        if (!self::enabled() || !self::available() || !LiveTrips::available()) {
            return ['skipped' => 'off'];
        }
        $n = 0;
        $trips = Database::fetchAll("SELECT id FROM live_trips WHERE status = 'completed' AND COALESCE(ended_at, last_ping_at, started_at) >= :t",
            ['t' => date('Y-m-d H:i:s', time() - $days * 86400)]);
        foreach ($trips as $t) {
            $n += self::replayTrip((int) $t['id']);
        }
        return ['trips' => count($trips), 'events' => $n];
    }

    /**
     * What the passenger page may show as an ACTUAL time per stop of one
     * schedule: {route_stops id => unix} from this shadow log (direct fence
     * entries and road-interpolated passes), plus the trip-level departed.
     *
     * @return array{stops: array<int,int>, how: array<int,string>, departed: ?int, departedStop: ?int, arrived: ?int, border: ?int}
     */
    public static function actuals(int $scheduleId): array
    {
        $out = ['stops' => [], 'how' => [], 'departed' => null, 'departedStop' => null, 'arrived' => null, 'border' => null];
        if (!self::available()) {
            return $out;
        }
        foreach (Database::fetchAll('SELECT event, stop_id, UNIX_TIMESTAMP(at) AS t, how FROM trip_geo_events WHERE schedule_id = :s ORDER BY at', ['s' => $scheduleId]) as $r) {
            if ($r['event'] === 'stop') {
                $out['stops'][(int) $r['stop_id']] ??= (int) $r['t'];
                $out['how'][(int) $r['stop_id']] ??= (string) $r['how'];
            } elseif ($out[(string) $r['event']] === null) {
                $out[(string) $r['event']] = (int) $r['t'];
                if ($r['event'] === 'departed') {
                    $out['departedStop'] = (int) $r['stop_id'];
                }
            }
        }
        return $out;
    }
}
