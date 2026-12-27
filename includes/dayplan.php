<?php
/**
 * includes/dayplan.php - the bus calendar: which direction runs on which date, when, and with which bus (sf1, 27 Dec 2026).
 * Owner: "1 tarik Rupaidiha bata 6 baje, tyahi din Ahmedabad bata 7-8 baje, 3 tarik tinai bus farkine - calendar ma date
 * select garera set garna milos, gadi number pachi add garna milos".
 *
 * A departure is one row of `schedules` (route + date). This writes only those rows' on/off, time and bus, and only on
 * "Save"; looking and checking create nothing. A date that already has passengers can be switched off (they are listed,
 * nothing is cancelled and nobody is told) but its bus is changed on the trip's own page and its time on the Schedule page.
 */
declare(strict_types=1);

if (!defined('SHG_APP')) {
    http_response_code(403);
    exit('Forbidden');
}

foreach (['quickticket', 'fleet', 'seats'] as $f0) {
    require_once __DIR__ . '/' . $f0 . '.php';
}

final class DayPlan
{
    public const DAYS = 92;

    /** @return list<array{id:int,dir:string,from:string,to:string,time:string,coach:string}> the active routes, India -> Nepal first */
    public static function routes(): array
    {
        $r = array_map(static fn(array $x): array => ['id' => (int) $x['id'], 'dir' => (string) $x['direction'], 'from' => (string) $x['from_city'], 'to' => (string) $x['to_city'],
            'time' => substr((string) $x['dep_time'], 0, 5), 'coach' => (string) ($x['coach_type'] ?? 'sleeper'), 'bus' => (int) ($x['bus_id'] ?? 0)], QuickTicket::routes());
        usort($r, static fn(array $a, array $b): int => strcmp($b['dir'], $a['dir']));
        return $r;
    }

    /** @return list<array{id:int,name:string,coach:string}> */
    public static function buses(): array
    {
        return array_map(static fn(array $b): array => ['id' => (int) $b['id'], 'name' => trim((Fleet::publicNumber((string) $b['bus_number']) ?: 'नम्बर पछि') . ' · ' . (string) $b['bus_name'], ' ·'), 'coach' => (string) $b['coach_type']],
            Database::fetchAll('SELECT id, bus_number, bus_name, coach_type FROM buses WHERE is_active = 1 ORDER BY id'));
    }

    /**
     * Every departure of the coming days as it is now. A row that does not exist yet is shown as it would be made.
     * @return array<string,array<int,array{sid:int,on:bool,time:string,bus:int,sold:int,lock:string}>> date => route id => day
     */
    public static function grid(string $from, int $n): array
    {
        $n    = max(1, min(self::DAYS, $n));
        $out  = [];
        $have = [];
        $own  = array_column(self::routes(), 'bus', 'id');      // the route's own bus: what a new row gets (Seats::schedule)
        $ids  = array_keys($own);
        if ($ids === []) {
            return [];
        }
        foreach (Database::fetchAll('SELECT * FROM schedules WHERE slot = 1 AND travel_date BETWEEN :a AND :b AND route_id IN (' . implode(',', $ids) . ')', ['a' => $from, 'b' => addDaysISO($from, $n - 1)]) as $s) {
            $have[$s['travel_date'] . '|' . $s['route_id']] = $s;
        }
        $beds = Seats::occupiedBedsFor(array_map(static fn(array $s): int => (int) $s['id'], array_values($have)));
        for ($i = 0; $i < $n; $i++) {
            $d = addDaysISO($from, $i);
            foreach ($ids as $rid) {
                $s = $have[$d . '|' . $rid] ?? null;
                if ($s === null) {
                    $p = Fleet::planFor($rid, $d);
                    $out[$d][$rid] = ['sid' => 0, 'on' => (bool) $p['runs'], 'time' => '', 'bus' => (int) (($p['bus'] ?? null) ?: $own[$rid]), 'sold' => 0, 'lock' => ''];
                    continue;
                }
                $b = $beds[(int) $s['id']] ?? 0;
                $out[$d][$rid] = ['sid' => (int) $s['id'], 'on' => (int) $s['is_blocked'] === 0 && $s['status'] !== 'cancelled', 'time' => substr((string) ($s['dep_time_override'] ?? ''), 0, 5), 'bus' => (int) ($s['bus_id'] ?? 0),
                    'sold' => is_array($b) ? count($b) : (int) $b, 'lock' => $s['status'] === 'cancelled' ? 'रद्द गरिएको' : (in_array($s['status'], ['departed', 'arrived'], true) ? 'बस गइसक्यो' : '')];
            }
        }
        return $out;
    }

    /**
     * What Save would do. Creates and changes nothing.
     *
     * @param mixed $changes [{d, r, on, time, bus}]  bus -1 = leave it as it is
     * @return array{rows:list<array<string,mixed>>,bad:int,token:string}
     */
    public static function check(mixed $changes): array
    {
        $today  = todayISO();
        $routes = array_column(self::routes(), null, 'id');
        $buses  = array_column(self::buses(), null, 'id');
        $grid   = self::grid($today, self::DAYS);
        $want   = [];
        foreach (is_array($changes) ? array_slice(array_values($changes), 0, self::DAYS * max(1, count($routes))) : [] as $c) {
            $d = is_string($c['d'] ?? null) ? $c['d'] : '';
            $r = (int) (is_scalar($c['r'] ?? null) ? $c['r'] : 0);
            if (!isset($grid[$d][$r])) {
                throw new RuntimeException('मिति मिलेन, पाना फेरि खोल्नुहोस् · A date does not fit, open the page again.');
            }
            $t = is_string($c['time'] ?? null) ? trim($c['time']) : '';
            if ($t !== '' && preg_match('/^([01]\d|2[0-3]):[0-5]\d$/', $t) !== 1) {
                throw new RuntimeException('समय मिलेन · Check the time.');
            }
            $want[$d . '|' . $r] = ['d' => $d, 'r' => $r, 'on' => !empty($c['on']), 'time' => $t === $routes[$r]['time'] ? '' : $t, 'bus' => (int) (is_scalar($c['bus'] ?? null) ? $c['bus'] : -1)];
        }
        ksort($want);
        $rows = []; $bad = 0;
        foreach ($want as $k => $w) {
            $now = $grid[$w['d']][$w['r']];
            $new = ['on' => $w['on'], 'time' => $w['time'], 'bus' => $w['bus'] < 0 ? $now['bus'] : $w['bus']];
            $why = ''; $warn = '';
            if ($new['on'] === $now['on'] && $new['time'] === $now['time'] && $new['bus'] === $now['bus']) {
                continue;
            }
            if ($now['lock'] !== '') {
                $why = $now['lock'];
            } elseif ($now['sold'] > 0 && ($new['time'] !== $now['time'] || $new['bus'] !== $now['bus'])) {
                $why = $now['sold'] . ' सिट बिकिसक्यो - गाडी यात्राको पानाबाट, समय Schedule पानाबाट फेर्नुहोस्';
            } elseif ($new['bus'] > 0 && $new['bus'] !== $now['bus'] && (!isset($buses[$new['bus']]) || $buses[$new['bus']]['coach'] !== $routes[$w['r']]['coach'])) {
                $why = 'यो गाडी यहाँ मिल्दैन · This bus does not fit here';
            } elseif ($now['sold'] > 0 && !$new['on'] && $now['on']) {
                $warn = $now['sold'] . ' सिट बिकिसक्यो - टिकट रद्द हुँदैन, यात्रुलाई फोन गरेर सार्नुहोस्';
            }
            /* one bus, one direction a day: against what the day will look like after this Save */
            if ($why === '' && $new['on'] && $new['bus'] > 0) {
                foreach ($grid[$w['d']] as $or => $o) {
                    $oth = $want[$w['d'] . '|' . $or] ?? null;
                    $on  = $oth['on'] ?? $o['on'];
                    $bus = $oth !== null && $oth['bus'] >= 0 ? $oth['bus'] : $o['bus'];
                    if ($or !== $w['r'] && $on && $bus === $new['bus']) {
                        if ($new['bus'] !== $now['bus'] || ($oth !== null && $bus !== $o['bus'])) {
                            $why = 'त्यही गाडी त्यो दिन अर्कोतर्फ पनि छ · That bus runs the other way that day';
                        } elseif (!$now['on'] || ($oth !== null && $oth['on'] && !$o['on'])) {
                            $warn = trim($warn . ' त्यही गाडी त्यो दिन अर्कोतर्फ पनि छ, गाडी मिलाउनुहोस्');
                        }
                    }
                }
            }
            $bad += $why !== '' ? 1 : 0;
            $rows[] = ['d' => $w['d'], 'r' => $w['r'], 'dir' => $routes[$w['r']]['dir'], 'route' => $routes[$w['r']]['from'] . ' → ' . $routes[$w['r']]['to'], 'was' => $now, 'new' => $new, 'why' => $why, 'warn' => $warn, 'base' => $routes[$w['r']]['time']];
        }
        return ['rows' => $rows, 'bad' => $bad, 'token' => hash('sha256', json_encode(array_map(static fn(array $x): array => [$x['d'], $x['r'], $x['was'], $x['new']], $rows)))];
    }

    /**
     * @param string $token check()'s own: anything sold or changed since then stops the Save
     * @return array{saved:int,off:list<array{d:string,sold:int,sid:int}>}
     */
    public static function save(mixed $changes, string $token, int $by): array
    {
        $c = self::check($changes);
        if ($c['rows'] === []) {
            throw new RuntimeException('फेर्नुपर्ने केही छैन · Nothing to change.');
        }
        if (!hash_equals($c['token'], $token)) {
            throw new RuntimeException('यसबीच कसैले टिकट काट्यो वा मिति फेर्‍यो - फेरि हेर्नुहोस् · Something changed meanwhile, check again.');
        }
        if ($c['bad'] > 0) {
            throw new RuntimeException('रातो देखिएको मिति पहिले मिलाउनुहोस् · Put the red dates right first.');
        }
        $off = [];
        /* first everything that closes, then what opens: a bus is free before it is given to the other direction */
        usort($c['rows'], static fn(array $a, array $b): int => (int) $a['new']['on'] <=> (int) $b['new']['on']);
        foreach ($c['rows'] as &$x) {
            if ($x['was']['sid'] === 0) {
                $x['was']['sid'] = (int) Seats::schedule($x['r'], $x['d'])['id'];      // made by today's rule, put right below
            }
        }
        unset($x);
        Database::transaction(static function () use ($c, $by, &$off): void {
            $off = [];
            foreach ($c['rows'] as $x) {
                $sid = $x['was']['sid'];
                $row = Database::fetch('SELECT * FROM schedules WHERE id = :i FOR UPDATE', ['i' => $sid]);
                if ($row === null || in_array($row['status'], ['cancelled', 'departed', 'arrived'], true)) {
                    throw new RuntimeException(formatDate($x['d']) . ' को बस फेर्न मिलेन · That trip can no longer be changed.');
                }
                $sold = (int) Database::scalar('SELECT COUNT(*) FROM booking_seats WHERE schedule_id = :i AND released_at IS NULL', ['i' => $sid], 0);
                $set  = ['is_blocked' => $x['new']['on'] ? 0 : 1, 'dep_time_override' => $x['new']['time'] !== '' ? $x['new']['time'] . ':00' : null, 'bus_id' => $x['new']['bus'] > 0 ? $x['new']['bus'] : null];
                if ($sold > 0) {
                    if (substr((string) ($row['dep_time_override'] ?? ''), 0, 5) !== $x['new']['time'] || (int) $row['bus_id'] !== $x['new']['bus']) {
                        throw new RuntimeException(formatDate($x['d']) . ' मा भर्खर टिकट काटियो - फेरि हेर्नुहोस् · A ticket was just sold, check again.');
                    }
                    if (!$x['new']['on']) {
                        $off[] = ['d' => $x['d'], 'sold' => $sold, 'sid' => $sid];
                    }
                }
                Database::update('schedules', $set, 'id = :i', ['i' => $sid]);
                $was = ['is_blocked' => (int) $row['is_blocked'], 'dep_time_override' => $row['dep_time_override'], 'bus_id' => $row['bus_id']];
                if ((int) $row['is_blocked'] !== $set['is_blocked']) {        // the names other tools look for before they reopen a day
                    Logger::audit($set['is_blocked'] === 1 ? 'trip.block' : 'trip.unblock', 'schedule', (string) $sid, ['is_blocked' => (int) $row['is_blocked']], ['is_blocked' => $set['is_blocked']], 'calendar · by admin #' . $by);
                }
                Logger::audit('trip.day_plan', 'schedule', (string) $sid, $was, $set, $x['d'] . ' · by admin #' . $by);
            }
        });
        return ['saved' => count($c['rows']), 'off' => $off];
    }
}
