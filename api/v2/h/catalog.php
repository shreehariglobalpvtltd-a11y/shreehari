<?php
/**
 * =====================================================================
 *  /api/v2 catalogue (av1): routes, stops, schedules, seats, fares.
 *  Read-only wrappers over the booking engine - no copied rules:
 *  Seats::availability*, Boarding::stopsFor/locations, Fare::board.
 *  /schedules never creates a schedule row (only /seats with route+date
 *  does, exactly like api/seats.php).
 * =====================================================================
 */

declare(strict_types=1);

if (!defined('SHG_APP')) {
    http_response_code(403);
    exit('Forbidden');
}

/** @return list<array<string, mixed>> */
function v2_cat_drops(int $routeId): array
{
    $out = [];
    foreach (Boarding::allStopsFor($routeId, 'drop') as $s) {
        if (!empty($s['active'])) {
            $out[] = ['name' => (string) $s['name'], 'time' => $s['time'] ?? null, 'order' => (int) ($s['order'] ?? 0)];
        }
    }
    return $out;
}

function v2_routes(array $ctx): array
{
    $dir = Fare::dirFares();
    $rows = Database::fetchAll(
        'SELECT id, route_code, from_city, to_city, dep_time, arr_time, duration_text, day_offset, coach_type, distance_km
           FROM routes WHERE is_active = 1 ORDER BY sort_order, id'
    );
    $out = [];
    foreach ($rows as $r) {
        $d = Fare::routeDir($r);
        $out[] = [
            'id' => (int) $r['id'], 'code' => (string) $r['route_code'],
            'from' => (string) $r['from_city'], 'to' => (string) $r['to_city'],
            'dep_time' => $r['dep_time'], 'arr_time' => $r['arr_time'], 'duration' => (string) ($r['duration_text'] ?? ''),
            'day_offset' => (int) ($r['day_offset'] ?? 0), 'coach_type' => (string) ($r['coach_type'] ?? ''),
            'distance_km' => $r['distance_km'] !== null ? (float) $r['distance_km'] : null,
            'direction' => $d, 'fare_default' => (float) ($dir[$d] ?? 0),
            'boarding' => array_map(static fn(array $s): array => ['name' => (string) $s['name'], 'time' => $s['time'] ?? null,
                'fare' => isset($s['fare']) ? (float) $s['fare'] : null], Boarding::stopsFor((int) $r['id'])),
            'drop' => v2_cat_drops((int) $r['id']),
        ];
    }
    return ['routes' => $out];
}

function v2_stops(array $ctx): array
{
    $routeId = (int) ($ctx['query']['route'] ?? 0);
    if ($routeId <= 0) {
        return Boarding::bootLocations();
    }
    if (!Database::exists('SELECT 1 FROM routes WHERE id = :id AND is_active = 1', ['id' => $routeId])) {
        ApiV2::fail('NOT_FOUND');
    }
    return ['route_id' => $routeId, 'boarding' => Boarding::stopsFor($routeId), 'drop' => v2_cat_drops($routeId)];
}

function v2_schedules(array $ctx): array
{
    $date = (string) ($ctx['query']['date'] ?? todayISO());
    if (!Security::isValidDate($date)) {
        ApiV2::fail('VALIDATION', ['date' => 'Use YYYY-MM-DD.']);
    }
    $rows = Database::fetchAll(
        "SELECT r.id AS route_id, r.route_code, r.from_city, r.to_city, r.arr_time, r.coach_type,
                s.id AS schedule_id, s.slot, COALESCE(s.dep_time_override, r.dep_time) AS dep_time, s.status, s.is_blocked,
                s.delay_minutes, s.delay_note, s.fare_override, b.bus_name, b.bus_number
           FROM routes r
           LEFT JOIN schedules s ON s.route_id = r.id AND s.travel_date = :d
           LEFT JOIN buses b ON b.id = COALESCE(s.bus_id, r.bus_id)
          WHERE r.is_active = 1
          ORDER BY COALESCE(s.dep_time_override, r.dep_time), r.id, s.slot",
        ['d' => $date]
    );
    $out = [];
    foreach ($rows as $r) {
        if ((int) ($r['is_blocked'] ?? 0) === 1 || ($r['slot'] !== null && (int) $r['slot'] > 1 && (string) $r['status'] !== 'scheduled')) {
            continue;
        }
        $sid = $r['schedule_id'] !== null ? (int) $r['schedule_id'] : null;
        $left = null;
        if ($sid !== null) {
            try {
                $left = (int) (Seats::availabilityForSchedule($sid)['availableCount'] ?? 0);
            } catch (Throwable $e) {
                $left = null;
            }
        }
        $out[] = [
            'schedule_id' => $sid, 'route_id' => (int) $r['route_id'], 'route_code' => (string) $r['route_code'],
            'slot' => $r['slot'] !== null ? (int) $r['slot'] : 1,
            'from' => (string) $r['from_city'], 'to' => (string) $r['to_city'], 'date' => $date,
            'dep_time' => $r['dep_time'], 'arr_time' => $r['arr_time'], 'coach_type' => (string) ($r['coach_type'] ?? ''),
            'status' => $r['status'] ?? 'scheduled', 'delay_minutes' => (int) ($r['delay_minutes'] ?? 0),
            'delay_note' => (string) ($r['delay_note'] ?? ''),
            'fare_override' => $r['fare_override'] !== null ? (float) $r['fare_override'] : null,
            'bus_name' => (string) ($r['bus_name'] ?? ''), 'bus_number' => (string) ($r['bus_number'] ?? ''),
            'seats_left' => $left, 'sellable' => Boarding::routeSellable((int) $r['route_id'], $date),
        ];
    }
    return ['date' => $date, 'schedules' => $out];
}

/** Same answer as api/seats.php (tests/av1-api-v2-test.php compares the two). */
function v2_seats(array $ctx): array
{
    require_once INCLUDE_PATH . '/seatversion.php';
    require_once INCLUDE_PATH . '/holdrelease.php';
    $q = $ctx['query'];
    $scheduleId = (int) ($q['schedule_id'] ?? 0);
    $routeId    = (int) ($q['route_id'] ?? 0);
    $date       = Security::clean((string) ($q['date'] ?? ''), 10);
    $mode       = (string) ($q['mode'] ?? 'sharing');
    $mode       = in_array($mode, ['sharing', 'private'], true) ? $mode : 'sharing';
    if ($scheduleId > 0) {
        $srow = Database::fetch('SELECT route_id, travel_date FROM schedules WHERE id = :id', ['id' => $scheduleId]);
        if ($srow === null) {
            ApiV2::fail('NOT_FOUND', ['schedule_id' => 'That departure no longer exists.']);
        }
        $routeId = $routeId > 0 ? $routeId : (int) $srow['route_id'];
        $date = $date !== '' ? $date : (string) $srow['travel_date'];
    }
    if ($routeId <= 0) {
        ApiV2::fail('VALIDATION', ['schedule_id' => 'Give schedule_id, or route_id + date.']);
    }
    if (!Security::isValidDate($date)) {
        ApiV2::fail('VALIDATION', ['date' => 'Choose a valid travel date.']);
    }
    $a = Seats::availability($routeId, $date, $mode, $scheduleId > 0 ? $scheduleId : null);
    return [
        'ver' => SeatVersion::of((int) $a['scheduleId']), 'routeId' => $routeId, 'routeCode' => '', 'date' => $date,
        'scheduleId' => $a['scheduleId'], 'allSeats' => $a['all'], 'booked' => $a['booked'], 'locked' => $a['locked'],
        'blocked' => $a['blocked'], 'staff' => $a['staff'], 'emergency' => $a['emergency'], 'crossMode' => $a['crossMode'] ?? [],
        'available' => $a['available'], 'female' => $a['female'], 'units' => $a['units'], 'availableCount' => $a['availableCount'],
        'layout' => $a['layout'], 'holdMinutes' => HoldRelease::lockMinutes(), 'extra' => $a['extra'] ?? null,
    ];
}

function v2_fares(array $ctx): array
{
    return Fare::board();
}
