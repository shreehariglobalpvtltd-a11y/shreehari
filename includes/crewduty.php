<?php
/**
 * =====================================================================
 *  CrewDuty - when a bus crew's phone is ON DUTY (ops4, owner 1 Dec 2026;
 *  MAP-100 #36 "tracking only inside the duty window", agreed split:
 *  this server half + the driver app half are this session's, the maps
 *  session reuses window() for its #47 no-GPS ring).
 *
 *  A crew phone shares the parked bus's place only around a real
 *  departure of ITS bus (or one the office put this person on):
 *
 *      from = departure - driver_duty_before_h (3)
 *      to   = arrival   + driver_duty_after_h  (2)
 *
 *  departure = schedules.travel_date + the effective dep time + delay;
 *  arrival   = the route's arr_time + day_offset (+ the same delay), or
 *              departure + driver_duty_max_h / 36 h when the route has no
 *              arrival time. state: 'on' now inside a window, 'before' the
 *              next one is ahead (from/to = that one), 'none' no departure
 *              of this bus in the next 2 days (from/to null) -> the app
 *              keeps the parked share OFF: a crew member at home is never
 *              tracked. Nothing is guessed: no bus and no assignment ->
 *              'none'.
 * =====================================================================
 */
declare(strict_types=1);

if (!defined('SHG_APP')) {
    http_response_code(403);
    exit('Forbidden');
}

final class CrewDuty
{
    public static function beforeH(): int
    {
        return max(0, min(12, Settings::getInt('driver_duty_before_h', 3)));
    }

    public static function afterH(): int
    {
        return max(0, min(12, Settings::getInt('driver_duty_after_h', 2)));
    }

    /**
     * @return array{state:string, from:?int, to:?int, scheduleId:?int}
     */
    public static function window(?int $busId, int $driverId, ?int $now = null): array
    {
        $now = $now ?? time();
        $none = ['state' => 'none', 'from' => null, 'to' => null, 'scheduleId' => null];
        if (($busId === null || $busId <= 0) && $driverId <= 0) {
            return $none;
        }
        require_once __DIR__ . '/tripcrew.php';
        try {
            $rows = Database::fetchAll(
                "SELECT s.id, s.travel_date, s.delay_minutes, COALESCE(s.dep_time_override, r.dep_time) AS dep_time,
                        r.arr_time, r.day_offset
                   FROM schedules s
                   JOIN routes r ON r.id = s.route_id
                  WHERE s.status IN ('scheduled','departed') AND s.is_blocked = 0
                    AND s.travel_date BETWEEN :a AND :b
                    AND (s.bus_id = :bus OR s.driver_id = :drv OR " . TripCrew::col() . " = :con)",
                ['a' => date('Y-m-d', $now - 3 * 86400), 'b' => date('Y-m-d', $now + 2 * 86400),
                 'bus' => $busId !== null && $busId > 0 ? $busId : -1, 'drv' => $driverId > 0 ? $driverId : -1, 'con' => $driverId > 0 ? $driverId : -1]
            );
        } catch (Throwable $e) {
            return $none;
        }
        $maxH = Settings::getInt('driver_duty_max_h', 0);
        $best = null;
        foreach ($rows as $r) {
            $delay = max(0, (int) ($r['delay_minutes'] ?? 0)) * 60;
            $dep = (int) strtotime($r['travel_date'] . ' ' . $r['dep_time']);
            if ($dep <= 0) {
                continue;
            }
            $dep += $delay;
            $arr = 0;
            if (!empty($r['arr_time'])) {
                $arr = (int) strtotime($r['travel_date'] . ' ' . $r['arr_time'] . ' +' . max(0, (int) ($r['day_offset'] ?? 0)) . ' days');
                $arr = $arr > 0 ? $arr + $delay : 0;
            }
            if ($arr <= $dep) {
                $arr = $dep + ($maxH > 0 ? $maxH : 36) * 3600;
            }
            $from = $dep - self::beforeH() * 3600;
            $to   = $arr + self::afterH() * 3600;
            if ($to < $now) {
                continue;   // that run is over
            }
            $w = ['state' => $from <= $now ? 'on' : 'before', 'from' => $from, 'to' => $to, 'scheduleId' => (int) $r['id']];
            // inside a window wins; else the soonest one ahead
            if ($best === null
                || ($w['state'] === 'on' && $best['state'] !== 'on')
                || ($w['state'] === $best['state'] && $w['from'] < $best['from'])) {
                $best = $w;
            }
        }
        if ($best === null || ($best['state'] === 'before' && $best['from'] > $now + 2 * 86400)) {
            return $none;
        }
        return $best;
    }
}
