<?php
/**
 * =====================================================================
 *  BusWhere - where is this BUS? (tl1, 27 Dec 2026)
 *
 *  WhereIs answers for one ticket; this answers for one departure, for a screen that has no ticket: the signed bus page
 *  (bus-live.php), the counter's POS, the ticket's bus card. COACH LEVEL ONLY - never a passenger, never a driver.
 *
 *  No second GPS engine: the position is EtaAlerts::fixForTrip (this coach's own phone / tracker first), the last one is
 *  LiveTrips::forSchedule, the road is EtaAlerts::routeLine / locate, the stops are Boarding::journeyLine, the name of the
 *  place is PlaceName.
 *
 *  before / running / arrived / cancelled is TripNow's answer, the one the POS board and the ticket page give; this file only
 *  hands it what the coach's own GPS says (seen()).
 *
 *  A place is given only on this route and only during the journey: once the bus has arrived, or its phone is somewhere else,
 *  where that phone goes is nobody's business (the link is with every family).
 *
 *  Three honest answers, never mixed:
 *    live = true          a fix not older than EtaAlerts::FIX_MAX_AGE_SEC. placeKind 'gps'.
 *    lastKnown = true     this trip's own older fix, with fixAt and ageMin. placeKind 'gps'. Not live: a screen says when.
 *    placeKind timetable  no fix at all: the stop the TIMETABLE says. A screen must say "समयतालिका अनुसार · by timetable, not GPS".
 *
 *  Times: dep and stops[].time are the clock of that day's timetable (a moved departure moves every stop), WITHOUT the
 *  office's delay; depTs, stops[].ts and endTs are unix seconds WITH it. A stop the office gave no time has '' / null.
 *  Every clock is India time (the server's), as on the ticket.
 * =====================================================================
 */
declare(strict_types=1);

if (!defined('SHG_APP')) {
    http_response_code(403);
    exit('Forbidden');
}

require_once __DIR__ . '/boarding.php';
require_once __DIR__ . '/etaalerts.php';
require_once __DIR__ . '/whereis.php';
require_once __DIR__ . '/placename.php';
require_once __DIR__ . '/tripnow.php';

final class BusWhere
{
    /** Without an arrival time on the route the drive is read as this long (CrewDuty's own fallback). */
    public const DRIVE_H = 36;

    /** This close to the last stop, late in the drive, the coach is there. */
    public const AT_END_KM = 2.0;

    /** No road line stored: the real road leaves the straight line between the stops by this much. Farther off is not this journey. */
    private const LOOSE_OFF_KM = 200.0;

    private const NOT_SEEN = ['fix' => null, 'at' => null, 'live' => false, 'pos' => null, 'near' => false, 'road' => null, 'end' => false];

    /**
     * @return array<string,mixed> [] = no such departure. Keys: sid, route, from, to, date, dep, depTs, delayMin, bus,
     *   state (before | running | arrived | cancelled), live, lat, lng, kmh, brg, fixAt (ms), ageMin, lastKnown, place,
     *   placeKind (gps | timetable | null = said by the crew or the office), next {name,time,etaMin}, stops
     *   [{name,time,ts,done,kind stop|halt,lat,lng}], endTs, and for a map: routeId, road {v,km,off,on}
     *   $gps false = by the timetable and the crew's marks only (the office has paused the public links)
     */
    public static function of(int $sid, ?int $now = null, bool $gps = true): array
    {
        $now = $now ?? time();
        $s   = self::row($sid);
        if ($s === null) {
            return [];
        }
        ['routeId' => $routeId, 'delay' => $delay, 'depTs' => $depTs, 'endTs' => $endTs, 'stops' => $stops, 'geo' => $geo] = $p = self::plan($s);
        $g     = $gps && (string) $s['status'] !== 'cancelled' ? self::seen($s, $p, $now) : self::NOT_SEEN;
        $t     = TripNow::of($s, $now, self::forState($g, $now));
        $state = ['wait' => 'before', 'road' => 'running'][$t['state']] ?? $t['state'];
        $kindEnd = !$t['sure'] ? 'timetable' : ($g['end'] ? 'gps' : null);
        if (in_array($state, ['arrived', 'cancelled'], true)) {
            $g = self::NOT_SEEN;   // the journey is over: that it arrived is said in words, where the phone is now is not
        }
        ['fix' => $fix, 'at' => $at, 'live' => $live, 'pos' => $pos, 'near' => $near, 'road' => $road] = $g;

        /* ---- done and next ---- */
        $lateSec = 0;
        if ($pos !== null && !$live && $state === 'running' && ($plan = self::between(self::ties($stops, 'gk', 'off'), $pos['km'])) !== null) {
            $lateSec = max(0, $at - $depTs - (int) round($plan * 60));   // it was this late when last seen: the clock below runs that much behind
        }
        $last = -1;
        foreach ($stops as $i => $x) {
            $byKm    = $pos !== null && $x['gk'] !== null && $x['gk'] <= $pos['km'] + 0.5;
            $byClock = !($live && $pos !== null) && $x['ts'] !== null && $x['ts'] + $lateSec <= $now;
            if ($state === 'arrived' || ($state === 'running' && ($byKm || $byClock) && !($x['end'] && $live))) {
                $last = $i;
            }
        }
        $next = null;
        if (in_array($state, ['before', 'running'], true) && isset($stops[$last + 1])) {
            $x    = $stops[$last + 1];
            $next = ['name' => $x['name'], 'time' => $x['time'], 'etaMin' => null];
            if ($live && $near && $state === 'running' && $x['gk'] !== null && $x['gk'] - $pos['km'] <= WhereIs::ETA_MAX_KM) {
                /* EtaAlerts::stopEtas()'s own rule, for every kind of stop */
                $next['etaMin'] = max(1, EtaAlerts::learnedMinutes($routeId, $geo, (float) $pos['km'], ['name' => $x['label'], 'km' => $x['gk']])
                    ?? EtaAlerts::etaMinutes(max(0.0, $x['gk'] - $pos['km']), $fix['kmh'] !== null ? (float) $fix['kmh'] : null));
            }
        }

        /* ---- the place in words ---- */
        $place = $kind = null;
        if ($state === 'arrived') {
            $place = self::endName($stops, (string) $s['to_city']);
            $kind  = $kindEnd;
        } elseif ($state !== 'cancelled' && $fix !== null) {
            $place = PlaceName::near($fix['lat'], $fix['lng']) ?? self::byLine($stops, $fix, $pos);
            $kind  = $place !== null ? 'gps' : null;
        } elseif ($state === 'running' && $stops !== []) {
            $place = $stops[max(0, $last)]['name'];
            $kind  = 'timetable';
        }

        return [
            'sid' => $sid, 'route' => trim((string) $s['from_city']) . ' → ' . trim((string) $s['to_city']), 'from' => trim((string) $s['from_city']), 'to' => trim((string) $s['to_city']),
            'date' => (string) $s['travel_date'], 'dep' => substr((string) $s['dep'], 0, 5), 'depTs' => $depTs, 'delayMin' => $delay, 'bus' => Fleet::publicNumber((string) ($s['bus_number'] ?? '')),
            'state' => $state, 'live' => $live,
            'lat' => $fix !== null ? round($fix['lat'], 6) : null, 'lng' => $fix !== null ? round($fix['lng'], 6) : null,
            'kmh' => $fix !== null && $fix['kmh'] !== null ? (int) round((float) $fix['kmh']) : null, 'brg' => $fix !== null && is_numeric($fix['brg']) ? (int) round((float) $fix['brg']) : null,
            'fixAt' => $fix !== null ? $at * 1000 : null, 'ageMin' => $fix !== null ? max(0, intdiv($now - $at, 60)) : null, 'lastKnown' => $fix !== null && !$live,
            'place' => $place, 'placeKind' => $kind, 'next' => $next,
            'stops' => array_map(static fn(int $i, array $x): array => ['name' => $x['name'], 'time' => $x['time'], 'ts' => $x['ts'], 'done' => $i <= $last, 'kind' => $x['kind'], 'lat' => $x['lat'], 'lng' => $x['lng']], array_keys($stops), $stops),
            'endTs' => $endTs, 'routeId' => $routeId, 'road' => $road,
        ];
    }

    /**
     * GPS as TripNow asks for it: the live fix on this route, and whether the coach has been at the last stop.
     *
     * @return array{live:?array{lat:float,lng:float,kmh:?float,age:int},end:bool}
     */
    public static function gps(int $sid, ?int $now = null): array
    {
        $now = $now ?? time();
        $s   = self::row($sid);
        return self::forState($s === null ? self::NOT_SEEN : self::seen($s, self::plan($s), $now), $now);
    }

    private static function forState(array $g, int $now): array
    {
        return ['live' => $g['live'] ? ['lat' => $g['fix']['lat'], 'lng' => $g['fix']['lng'], 'kmh' => $g['fix']['kmh'] !== null ? (float) $g['fix']['kmh'] : null, 'age' => max(0, $now - $g['at'])] : null, 'end' => $g['end']];
    }

    private static function row(int $sid): ?array
    {
        return $sid <= 0 ? null : Database::fetch(
            'SELECT s.id, s.route_id, s.travel_date, s.status, s.delay_minutes, s.dep_time_override, COALESCE(s.dep_time_override, r.dep_time) AS dep,
                    r.from_city, r.to_city, r.dep_time, r.arr_time, r.day_offset, b.bus_number
               FROM schedules s JOIN routes r ON r.id = s.route_id LEFT JOIN buses b ON b.id = COALESCE(s.bus_id, r.bus_id)
              WHERE s.id = :s', ['s' => $sid]);
    }

    /** The timetable of this departure and the line to measure on. */
    private static function plan(array $s): array
    {
        $routeId = (int) $s['route_id'];
        $delay   = max(0, (int) $s['delay_minutes']);
        $base    = (int) strtotime($s['travel_date'] . ' ' . $s['dep']);
        $depTs   = $base + $delay * 60;
        $drive   = (Boarding::durationMin((string) $s['dep_time'], (string) $s['arr_time'], (int) $s['day_offset']) ?? self::DRIVE_H * 60) * 60;
        [$stops, $geo] = self::stops($routeId, (string) $s['dep_time'], (string) $s['to_city'], $base, $delay, intdiv($drive, 60));
        return ['routeId' => $routeId, 'delay' => $delay, 'depTs' => $depTs, 'drive' => $drive, 'endTs' => $depTs + $drive, 'stops' => $stops, 'geo' => $geo];
    }

    /**
     * What the coach's own GPS says. A fix that is not on this route is no fix at all, whichever phone sent it: a driver gone
     * home or a phone in another bus is never shown (WhereIs says the same).
     *
     * @return array{fix:?array,at:?int,live:bool,pos:?array,near:bool,road:?array,end:bool} NOT_SEEN's shape
     */
    private static function seen(array $s, array $p, int $now): array
    {
        $sid = (int) $s['id'];
        $geo = $p['geo'];
        $fix = $at = null;
        $live = false;
        [$f, , $age, $src] = EtaAlerts::fixForTrip($sid, $p['routeId'], $now);
        if ($f !== null) {
            $fix  = ['lat' => (float) $f['lat'], 'lng' => (float) $f['lng'], 'kmh' => $f['kmh'] ?? null, 'brg' => $f['brg'] ?? ($f['bearing'] ?? null)];
            $at   = $now - max(0, (int) $age);
            $live = true;
        } elseif (($own = LiveTrips::forSchedule($sid)) !== null && $own['last_ping_at'] !== null && $own['last_lat'] !== null) {
            $at  = (int) strtotime((string) $own['last_ping_at']);
            $fix = $at > $now + 120 ? null : ['lat' => (float) $own['last_lat'], 'lng' => (float) $own['last_lng'], 'kmh' => null, 'brg' => $own['last_bearing']];
        }
        $end = self::wasAtEnd($sid, $p, $fix, $at, $now);
        $pos = $fix !== null ? EtaAlerts::locate($geo, $fix['lat'], $fix['lng']) : null;
        if ($pos === null || $pos['off'] > ($src === 'livebus' || isset($geo['road']) ? EtaAlerts::OFF_ROUTE_KM : self::LOOSE_OFF_KM)) {
            return ['end' => $end] + self::NOT_SEEN;
        }
        $near = $pos['off'] <= EtaAlerts::OFF_ROUTE_KM;
        $road = $near && isset($geo['road']) ? ['v' => (int) $geo['road']['version'], 'km' => round($pos['km'], 2), 'off' => round($pos['off'], 2), 'on' => $pos['on'] === 'road'] : null;   // = WhereIs::roadAt()
        return ['fix' => $fix, 'at' => $at, 'live' => $live, 'pos' => $pos, 'near' => $near, 'road' => $road, 'end' => $end];
    }

    /**
     * Has it been at the last stop, late in the drive? The stored track is asked too, so a coach that goes on to its garage has
     * still arrived. Two stored fixes there, or the newest one: a single jump of the GPS ends no journey.
     */
    private static function wasAtEnd(int $sid, array $p, ?array $fix, ?int $at, int $now): bool
    {
        $e = null;
        foreach ($p['stops'] as $x) { if ($x['end'] && $x['lat'] !== null && $x['lng'] !== null) { $e = $x; } }
        $from = $p['depTs'] + intdiv($p['drive'], 2);
        if ($e === null || $now < $from) {
            return false;
        }
        if ($fix !== null && $at >= $from && EtaAlerts::haversineKm($fix['lat'], $fix['lng'], $e['lat'], $e['lng']) <= self::AT_END_KM) {
            return true;
        }
        if (!LiveTrips::available()) {
            return false;
        }
        $dLat = self::AT_END_KM / 111.2;
        $dLng = $dLat / max(0.1, cos(deg2rad($e['lat'])));
        return (int) Database::scalar(
            'SELECT COUNT(*) FROM trip_locations l JOIN live_trips t ON t.id = l.trip_id
              WHERE t.trip_ref = :r AND l.recorded_at BETWEEN :a AND :b AND (l.accuracy_m IS NULL OR l.accuracy_m <= :m)
                AND l.latitude BETWEEN :s AND :n AND l.longitude BETWEEN :w AND :e',
            ['r' => LiveTrips::tripRef($sid), 'a' => date('Y-m-d H:i:s', $from), 'b' => date('Y-m-d H:i:s', $now), 'm' => LiveTrips::MOVE_MAX_ACC_M,
             's' => $e['lat'] - $dLat, 'n' => $e['lat'] + $dLat, 'w' => $e['lng'] - $dLng, 'e' => $e['lng'] + $dLng], 0) >= 2;
    }

    /**
     * The run in travel order: pickups, halts, drops. off = minutes from departure on the timetable, gk = km on the route
     * line (its own pin, else read from the office's km or from the time - an estimate, used only for "passed" and the ETA).
     *
     * @return array{0: list<array<string,mixed>>, 1: array{line: list<array<string,mixed>>}} the stops, and the line for EtaAlerts::locate()
     */
    private static function stops(int $routeId, string $dep, string $toCity, int $base, int $delay, int $driveMin): array
    {
        $line = Boarding::journeyLine(Boarding::lineStops($routeId), Boarding::haltsFor($routeId), $dep);
        $end  = null;
        foreach ($line as $i => $it) {
            if ($it['role'] === 'drop' && ($end === null || Boarding::townKey((string) $it['label']) === Boarding::townKey($toCity))) { $end = $i; }
        }
        $end ??= $line === [] ? null : count($line) - 1;
        if ($end !== null && $end < count($line) - 1 && $line[count($line) - 1]['km'] === null) {   // the office gave these drops no km: the city the route ends in is last
            $line[] = $line[$end];
            array_splice($line, $end, 1);
            $end = count($line) - 1;
        }
        /* The clock decides the order: pickups added later (Kamrej 13:30) sit at the end of the office's list and, without km, came out after
           Baroda 17:00. A stop without a time stays behind the one it follows. */
        $key = [];
        $cur = -100000;
        foreach ($line as $i => $it) {
            $line[$i]['end'] = $i === $end;
            $cur = $i === $end ? max($cur, $it['offMin'] ?? $driveMin) : ($it['offMin'] ?? $cur);
            $key[$i] = [(int) $cur, $i];
        }
        uksort($line, static fn(int $a, int $b): int => $key[$a] <=> $key[$b]);
        $line = array_values($line);

        /* the line to measure on: the stored road, else straight between the pins in THIS order (EtaAlerts::stopLine() takes the office's list order) */
        $geo = EtaAlerts::routeLine($routeId);
        $pin = [];
        if (isset($geo['road'])) {
            foreach ($geo['line'] as $g) { $pin[$g['type'] . '|' . $g['name']] ??= (float) $g['km']; }
        } else {
            $geo = ['line' => []];
            foreach ($line as $it) {
                if ($it['kind'] !== 'stop' || $it['lat'] === null || $it['lng'] === null) { continue; }
                $l  = $geo['line'] === [] ? null : $geo['line'][count($geo['line']) - 1];
                $km = $l === null ? 0.0 : $l['km'] + EtaAlerts::haversineKm($l['lat'], $l['lng'], (float) $it['lat'], (float) $it['lng']) * EtaAlerts::ROAD_FACTOR;
                $t  = $it['role'] === 'drop' ? 'drop' : 'boarding';
                $geo['line'][] = ['name' => (string) $it['label'], 'type' => $t, 'time' => $it['time'], 'lat' => (float) $it['lat'], 'lng' => (float) $it['lng'], 'km' => $km];
                $pin[$t . '|' . $it['label']] = $km;
            }
            /* a stored road that routeLine() refused only for the list's order: the same check, the stops in travel order */
            $road = RouteGeo::load($routeId);
            $snap = [];
            $prev = -1.0;
            foreach ($road !== null && count($geo['line']) >= 2 ? $geo['line'] : [] as $n => $g) {
                $at = RouteGeo::locate($road, $g['lat'], $g['lng']);
                if ($at === null || $at['off'] > RouteGeo::STOP_SNAP_KM || $at['km'] + 0.5 < $prev) { $snap = []; break; }
                $prev = $snap[$n] = (float) $at['km'];
            }
            if ($snap !== []) {
                foreach ($snap as $n => $km) {
                    $g = $geo['line'][$n];
                    $geo['line'][$n] = ['km' => $km, 'lineKm' => $g['km']] + $g;
                    $pin[$g['type'] . '|' . $g['name']] = $km;
                }
                $geo['road'] = $road;
            }
        }
        $out = [];
        foreach ($line as $it) {
            $off = $it['offMin'] ?? ($it['end'] ? $driveMin : null);
            $ts  = $off !== null ? $base + (int) $off * 60 : null;
            $out[] = [
                'name' => (string) $it['name'], 'label' => (string) $it['label'], 'kind' => (string) $it['kind'], 'end' => $it['end'],
                'off' => $off !== null ? (int) $off : null, 'time' => $ts !== null ? date('H:i', $ts) : '', 'ts' => $ts !== null ? $ts + $delay * 60 : null,
                'km' => $it['km'] !== null ? (float) $it['km'] : null, 'lat' => $it['lat'] !== null ? (float) $it['lat'] : null, 'lng' => $it['lng'] !== null ? (float) $it['lng'] : null,
                'gk' => $it['kind'] === 'stop' ? ($pin[($it['role'] === 'drop' ? 'drop' : 'boarding') . '|' . $it['label']] ?? null) : null,
            ];
        }
        $byKm  = self::ties($out, 'km', 'gk');
        $byOff = self::ties($out, 'off', 'gk');
        foreach ($out as $i => $x) {
            if ($x['gk'] === null) {
                $out[$i]['gk'] = ($x['km'] !== null ? self::between($byKm, $x['km']) : null) ?? ($x['off'] !== null ? self::between($byOff, (float) $x['off']) : null);
            }
        }
        return [$out, $geo];
    }

    /** Pairs [a, b] of the stops that have both, rising on both. @return list<array{0:float,1:float}> */
    private static function ties(array $stops, string $a, string $b): array
    {
        $p = [];
        foreach ($stops as $x) { if ($x[$a] !== null && $x[$b] !== null) { $p[] = [(float) $x[$a], (float) $x[$b]]; } }
        usort($p, static fn(array $m, array $n): int => $m <=> $n);
        $out = [];
        foreach ($p as $q) {
            $l = $out === [] ? null : $out[count($out) - 1];
            if ($l === null || ($q[0] > $l[0] && $q[1] > $l[1])) { $out[] = $q; }
        }
        return $out;
    }

    /** b at a, straight between the two ties around it; null outside them (nothing is guessed past the ends). */
    private static function between(array $ties, float $a): ?float
    {
        for ($i = 1, $n = count($ties); $i < $n; $i++) {
            if ($a >= $ties[$i - 1][0] && $a <= $ties[$i][0]) {
                return $ties[$i - 1][1] + ($a - $ties[$i - 1][0]) * ($ties[$i][1] - $ties[$i - 1][1]) / ($ties[$i][0] - $ties[$i - 1][0]);
            }
        }
        return null;
    }

    /** No town name on this server: the stop beside the fix, else the two stops it is between. */
    private static function byLine(array $stops, array $fix, ?array $pos): ?string
    {
        $best = $a = $b = null;
        foreach ($stops as $x) {
            if ($x['lat'] !== null && $x['lng'] !== null) {
                $d = EtaAlerts::haversineKm($fix['lat'], $fix['lng'], $x['lat'], $x['lng']);
                if ($d <= 15 && ($best === null || $d < $best[0])) { $best = [$d, $x['name']]; }
            }
            if ($pos !== null && $x['gk'] !== null) {
                if ($x['gk'] <= $pos['km']) { $a = $x['name']; } elseif ($b === null) { $b = $x['name']; }
            }
        }
        return $best[1] ?? ($a !== null && $b !== null ? $a . ' – ' . $b : ($a ?? $b));
    }

    private static function endName(array $stops, string $toCity): string
    {
        foreach ($stops as $x) { if ($x['end']) { return $x['name']; } }
        return trim($toCity);
    }
}
