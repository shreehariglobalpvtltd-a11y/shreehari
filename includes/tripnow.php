<?php
/**
 * includes/tripnow.php - where one bus is, in one word, for the POS board, the chalani and the passenger's own ticket page
 * (sf1, 27 Dec 2026, owner: "bato mai chha, rupaidiha pugyo - live dekhiyos"). wait | road | arrived | cancelled.
 *
 * Says only what is known: a milestone the crew marked (trip_status), a position a driver's phone sent (LiveTrips), and
 * otherwise the timetable - then `sure` is false and the screen says "by the clock". "Remaining" ends at the latest 48
 * hours after departure.
 */
declare(strict_types=1);

if (!defined('SHG_APP')) {
    http_response_code(403);
    exit('Forbidden');
}

foreach (['tripnotify', 'tripstatus', 'livetrips'] as $f0) {
    require_once __DIR__ . '/' . $f0 . '.php';
}

final class TripNow
{
    /**
     * @param array<string,mixed> $s schedules row + the route's dep_time, arr_time, day_offset
     * @return array{state:string,sure:bool,dep:string,border:string,live:?array{lat:float,lng:float,kmh:?float,age:int}}
     */
    public static function of(array $s, ?int $now = null): array
    {
        $now  = $now ?? time();
        $date = (string) $s['travel_date'];
        $base = (string) $s['dep_time'];
        $dep  = (int) strtotime($date . ' ' . ((string) ($s['dep_time_override'] ?? '') ?: $base)) + 60 * max(0, (int) ($s['delay_minutes'] ?? 0));
        $st   = TripStatus::annotate([$s], $now)[0]['_status'] ?? ['state' => ''];
        /* the timetable's own arrival, on its own day and moved with the departure (TripStatus guesses it a day early) */
        $mark = (in_array($st['state'], ['arrived', 'completed'], true) && !str_starts_with((string) ($st['detail'] ?? ''), 'Should')) || $s['status'] === 'arrived';
        $arr  = (string) ($s['arr_time'] ?? '') !== '' ? strtotime($date . ' ' . $s['arr_time'] . ' +' . max(0, (int) ($s['day_offset'] ?? 0)) . ' day') : false;
        $arr  = $arr !== false ? $arr + $dep - (int) strtotime($date . ' ' . $base) : null;
        $done = $mark || ($arr !== null && $arr > $dep && $now > $arr + 1800) || $now > $dep + 48 * 3600;
        $gone = !$done && (in_array($st['state'], ['departed', 'on_route'], true) || $s['status'] === 'departed' || $now >= $dep);
        $out  = ['state' => $s['status'] === 'cancelled' ? 'cancelled' : ($done ? 'arrived' : ($gone ? 'road' : 'wait')), 'sure' => !$done || $mark, 'dep' => date('c', $dep), 'border' => '', 'live' => null];
        if ($out['state'] === 'road') {
            [$fix, , $age] = LiveTrips::fixFor((int) $s['id'], $now);
            $out['live']   = $fix !== null ? ['lat' => $fix['lat'], 'lng' => $fix['lng'], 'kmh' => $fix['kmh'], 'age' => (int) $age] : null;
            $at = (string) Database::scalar("SELECT MAX(created_at) FROM trip_status WHERE schedule_id = :s AND event = 'border'", ['s' => (int) $s['id']], '');
            $out['border'] = $at !== '' ? date('c', (int) strtotime($at)) : '';
        }
        return $out;
    }
}
