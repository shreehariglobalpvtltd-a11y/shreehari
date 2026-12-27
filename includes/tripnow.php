<?php
/**
 * includes/tripnow.php - where one bus is, in one word, for the POS board, the chalani and the passenger's own ticket page
 * (sf1, 27 Dec 2026, owner: "bato mai chha, rupaidiha pugyo - live dekhiyos"). wait | road | arrived | cancelled.
 *
 * Says only what is known: a milestone the crew marked (trip_status), a position the coach itself sent (BusWhere::gps), and
 * otherwise the timetable - then `sure` is false and the screen says "by the clock". "Remaining" ends at the latest 48
 * hours after departure.
 *
 * tl1: the bus link (BusWhere) and the ticket page (TicketPage) take their state from here too. In this order: a person's
 * mark, the coach seen at the last stop, the 48 hours, the clock - and the clock is silent while the coach still sends from the road.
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
     * @param array{live:?array,end:bool}|null $gps BusWhere::gps() when the caller has it already; null = asked here when it can matter
     * @return array{state:string,sure:bool,dep:string,border:string,live:?array{lat:float,lng:float,kmh:?float,age:int}}
     */
    public static function of(array $s, ?int $now = null, ?array $gps = null): array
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
        $left = in_array($st['state'], ['departed', 'on_route'], true) || $s['status'] === 'departed' || $now >= $dep;
        $gps ??= $left && !$mark && $s['status'] !== 'cancelled' ? self::gps((int) $s['id'], $now) : ['live' => null, 'end' => false];
        $sure = $mark || $gps['end'];
        $done = $sure || $now > $dep + 48 * 3600 || ($arr !== null && $arr > $dep && $now > $arr + 1800 && $gps['live'] === null);
        $gone = !$done && $left;
        $out  = ['state' => $s['status'] === 'cancelled' ? 'cancelled' : ($done ? 'arrived' : ($gone ? 'road' : 'wait')), 'sure' => !$done || $sure, 'dep' => date('c', $dep), 'border' => '', 'live' => null];
        if ($out['state'] === 'road') {
            $out['live'] = $gps['live'];
            $at = (string) Database::scalar("SELECT MAX(created_at) FROM trip_status WHERE schedule_id = :s AND event = 'border'", ['s' => (int) $s['id']], '');
            $out['border'] = $at !== '' ? date('c', (int) strtotime($at)) : '';
        }
        return $out;
    }

    /** The board never waits on the map's tables: whatever is wrong there, the timetable still speaks. */
    private static function gps(int $sid, int $now): array
    {
        try {
            require_once __DIR__ . '/buswhere.php';
            return BusWhere::gps($sid, $now);
        } catch (Throwable $e) {
            Logger::warning('trip state without GPS: ' . $e->getMessage(), ['schedule' => $sid]);
            return ['live' => null, 'end' => false];
        }
    }
}
