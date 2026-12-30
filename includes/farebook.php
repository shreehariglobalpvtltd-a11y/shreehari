<?php
/**
 * includes/farebook.php - the fare book: raise or lower fares with a look first and a history (fb1, 30 Dec 2026).
 *
 * No price of its own. It writes the three places every sale already reads (Fare / BookingService::priceBooking):
 *   stop   route_stops.fare            one pickup's (to Nepal) or drop's (to India) own fare; empty = the direction's fare
 *   dir    fare_to_nepal / _to_india   the direction's fare
 *   cabin  cabin_pricing.private       a whole private cabin
 *   days   schedules.fare_override     one fare per seat for every pickup of the buses on chosen dates; empty = normal again
 * A ticket already sold keeps the fare written on it: nothing here touches bookings or payments.
 */
declare(strict_types=1);

if (!defined('SHG_APP')) {
    http_response_code(403);
    exit('Forbidden');
}

foreach (['fare', 'boarding', 'quickticket', 'seats'] as $f0) {
    require_once __DIR__ . '/' . $f0 . '.php';
}

final class FareBook
{
    public const MIN = 100;
    public const MAX = 20000;
    public const DAYS = 120;
    private const DIRS = ['toNepal' => 'भारत → नेपाल', 'toIndia' => 'नेपाल → भारत'];
    private const CABINS = ['single' => ['single_1pax', 'एक जनाको पूरा क्याबिन'], 'double' => ['double_2pax', 'दुई जनाको पूरा क्याबिन']];
    public const ACTIONS = ['fare.book', 'route_stop.fares', 'trip.set_price', 'schedule.fare_override'];

    /** What is charged now. @return array{dir:array<string,float>,stops:array<string,list<array<string,mixed>>>,cabin:array<string,float>} */
    public static function now(): array
    {
        $stops = ['toNepal' => [], 'toIndia' => []];
        foreach (QuickTicket::routes() as $r) {
            $dir = (string) $r['direction'];
            foreach (Database::fetchAll('SELECT id, stop_name, fare FROM route_stops WHERE route_id = :r AND stop_type = :t AND is_active = 1 ORDER BY sort_order, id',
                ['r' => (int) $r['id'], 't' => $dir === 'toNepal' ? 'boarding' : 'drop']) as $s) {
                $stops[$dir][] = ['id' => (int) $s['id'], 'name' => (string) Boarding::stopDisplay((string) $s['stop_name'])['name'], 'fare' => $s['fare'] !== null ? round((float) $s['fare'], 2) : null];
            }
        }
        $p = Settings::getArray('cabin_pricing', [])['private'] ?? (Fare::pricing()['private'] ?? []);
        return ['dir' => array_map('floatval', Fare::dirFares()), 'stops' => $stops,
                'cabin' => array_map(static fn(array $c): float => (float) ($p[$c[0]]['offline'] ?? 0), self::CABINS)];
    }

    /** A fare as typed; null = empty. */
    private static function money(mixed $v, bool $mayEmpty): ?float
    {
        $f = Boarding::parseRupees(is_scalar($v) ? (string) $v : '');
        if ($f === null && $mayEmpty) {
            return null;
        }
        if (!is_float($f) || $f < self::MIN || $f > self::MAX) {
            throw new RuntimeException('भाडा ₹' . self::MIN . ' देखि ₹' . self::MAX . ' बीचको अंक हुनुपर्छ · The fare must be between ₹' . self::MIN . ' and ₹' . self::MAX . '.');
        }
        return round($f, 2);
    }

    /**
     * What Save would do; changes nothing.
     *
     * @param mixed $in {dir:{toNepal,toIndia}, stops:{id:fare}, cabin:{single,double}} or {days:{dir,from,to,fare}}
     * @return array{rows:list<array<string,mixed>>,token:string,skip:int}
     */
    public static function check(mixed $in): array
    {
        $in   = is_array($in) ? $in : [];
        $rows = [];
        $skip = 0;
        if (is_array($in['days'] ?? null)) {
            [$rows, $skip] = self::days($in['days']);
        } else {
            $now = self::now();
            foreach (is_array($in['dir'] ?? null) ? $in['dir'] : [] as $d => $v) {
                if (isset(self::DIRS[$d])) {
                    $rows[] = ['k' => 'dir', 'id' => $d, 'name' => self::DIRS[$d] . ' (आफ्नो भाडा नभएका ठाउँ)', 'was' => $now['dir'][$d], 'new' => self::money($v, false)];
                }
            }
            foreach ($now['stops'] as $d => $list) {
                foreach ($list as $s) {
                    if (is_array($in['stops'] ?? null) && array_key_exists($s['id'], $in['stops'])) {
                        $rows[] = ['k' => 'stop', 'id' => $s['id'], 'name' => self::DIRS[$d] . ' · ' . $s['name'], 'was' => $s['fare'], 'new' => self::money($in['stops'][$s['id']], true)];
                    }
                }
            }
            foreach (is_array($in['cabin'] ?? null) ? $in['cabin'] : [] as $c => $v) {
                if (isset(self::CABINS[$c])) {
                    $rows[] = ['k' => 'cabin', 'id' => $c, 'name' => self::CABINS[$c][1], 'was' => $now['cabin'][$c], 'new' => self::money($v, false)];
                }
            }
        }
        $rows = array_values(array_filter($rows, static fn(array $r): bool => $r['was'] !== $r['new']));
        foreach ($rows as &$r) {      // a slip of the finger (220 for 2200) is asked about, not refused
            $a = $r['was'] ?? null;
            $r['big'] = $a !== null && $a > 0 && $r['new'] !== null && abs($r['new'] - $a) / $a > 0.3;
        }
        unset($r);
        return ['rows' => $rows, 'skip' => $skip, 'token' => hash('sha256', (string) json_encode($rows))];
    }

    /** @return array{0:list<array<string,mixed>>,1:int} the buses of those dates, and how many dates have none */
    private static function days(array $q): array
    {
        $dirs = isset(self::DIRS[$q['dir'] ?? '']) ? [$q['dir']] : array_keys(self::DIRS);
        $from = is_string($q['from'] ?? null) ? $q['from'] : '';
        $to   = is_string($q['to'] ?? null) ? $q['to'] : '';
        if (!Security::isValidDate($from) || !Security::isValidDate($to) || $from > $to || $from < todayISO() || $to > addDaysISO(todayISO(), self::DAYS)) {
            throw new RuntimeException('मिति मिलाउनुहोस्: आजदेखि ' . self::DAYS . ' दिनभित्र · Choose dates from today, within ' . self::DAYS . ' days.');
        }
        $new  = self::money($q['fare'] ?? '', true);
        $ids  = [];
        $made = [];
        foreach (QuickTicket::routes() as $r) {
            if (in_array($r['direction'], $dirs, true)) {
                $ids[(int) $r['id']] = (string) $r['direction'];
            }
        }
        if ($ids === []) {
            throw new RuntimeException('रुट भेटिएन · No active route.');
        }
        $list = Database::fetchAll('SELECT id, route_id, travel_date, slot, fare_override, status, is_blocked FROM schedules WHERE travel_date BETWEEN :a AND :b AND route_id IN (' . implode(',', array_keys($ids)) . ') ORDER BY travel_date, route_id, slot', ['a' => $from, 'b' => $to]);
        $beds = Seats::occupiedBedsFor(array_map(static fn(array $s): int => (int) $s['id'], $list));
        $rows = [];
        foreach ($list as $s) {
            $made[$s['travel_date'] . $ids[(int) $s['route_id']]] = 1;
            if ((int) $s['is_blocked'] === 1 || $s['status'] !== 'scheduled') {
                continue;
            }
            $b = $beds[(int) $s['id']] ?? 0;
            $rows[] = ['k' => 'day', 'id' => (int) $s['id'], 'name' => $s['travel_date'] . ' · ' . self::DIRS[$ids[(int) $s['route_id']]], 'sold' => is_array($b) ? count($b) : (int) $b,
                'was' => $s['fare_override'] !== null && (float) $s['fare_override'] > 0 ? round((float) $s['fare_override'], 2) : null, 'new' => $new];
        }
        /* a date nobody has opened yet has no row: the page says so instead of leaving it out in silence */
        $n = 0;
        for ($d = $from; $d <= $to; $d = addDaysISO($d, 1)) {
            foreach ($dirs as $dir) {
                $n += isset($made[$d . $dir]) ? 0 : 1;
            }
        }
        return [$rows, $n];
    }

    /** @param string $token check()'s own: anything changed since then stops the Save. @return int how many were changed */
    public static function save(mixed $in, string $token, int $by): int
    {
        $n = Database::transaction(static function () use ($in, $token, $by): int {
            Database::fetchAll("SELECT id FROM settings WHERE skey IN ('fare_to_nepal','fare_to_india') FOR UPDATE");      // one Save at a time
            Settings::flush();                                 // and the second one reads what the first one wrote
            $c = self::check($in);
            if ($c['rows'] === []) {
                throw new RuntimeException('फेर्नुपर्ने केही छैन · Nothing to change.');
            }
            if (!hash_equals($c['token'], $token)) {
                throw new RuntimeException('यसबीच भाडा वा टिकट फेरियो, फेरि हेर्नुहोस् · Something changed meanwhile, check again.');
            }
            $was = $new = [];
            foreach ($c['rows'] as $r) {
                $was[$r['name']] = $r['was'];
                $new[$r['name']] = $r['new'];
                if ($r['k'] === 'stop') {
                    Database::update('route_stops', ['fare' => $r['new']], 'id = :i', ['i' => $r['id']]);
                } elseif ($r['k'] === 'day') {
                    Database::update('schedules', ['fare_override' => $r['new']], 'id = :i', ['i' => $r['id']]);
                } elseif ($r['k'] === 'dir') {
                    Settings::set($r['id'] === 'toNepal' ? 'fare_to_nepal' : 'fare_to_india', (string) $r['new'], 'float', 'pricing', true);
                    $o = Settings::get('main_fares', null);      // the old override wins over the two rows: kept in step, as Settings does
                    if ($o !== null) {
                        Settings::set('main_fares', array_merge(Fare::dirFares(), Settings::getArray('main_fares', []), [$r['id'] => $r['new']]), 'json', 'pricing', false);
                    }
                } else {
                    $cp = Settings::getArray('cabin_pricing', []);
                    if (!is_array($cp['private'] ?? null)) {
                        $cp['private'] = Fare::pricing()['private'] ?? [];
                    }
                    $k = self::CABINS[$r['id']][0];
                    $cp['private'][$k]['offline'] = $cp['private'][$k]['online'] = $r['new'];
                    Settings::set('cabin_pricing', $cp, 'json', 'pricing', true);
                }
                Settings::flush();
            }
            Logger::audit('fare.book', 'fare', $c['rows'][0]['k'], $was, $new, count($c['rows']) . ' fare(s) changed by admin #' . $by);
            return count($c['rows']);
        });
        Settings::flush();
        Boarding::flush();
        return $n;
    }

    /** @return list<array{at:string,who:string,lines:list<array{name:string,was:?float,new:?float}>}> */
    public static function history(int $limit = 40): array
    {
        $out = [];
        foreach (Database::fetchAll("SELECT action, entity_id, actor_name, old_value, new_value, created_at FROM audit_logs WHERE action IN ('" . implode("','", self::ACTIONS) . "') ORDER BY id DESC LIMIT " . max(1, min(200, $limit))) as $a) {
            $o = (array) json_decode((string) $a['old_value'], true);
            $n = (array) json_decode((string) $a['new_value'], true);
            $l = [];
            foreach ($n as $k => $v) {
                $name = $k;
                if ($k === 'fare_override') {
                    $s = Database::fetch('SELECT s.travel_date, r.from_city, r.to_city FROM schedules s JOIN routes r ON r.id = s.route_id WHERE s.id = :i', ['i' => (int) $a['entity_id']]);
                    $name = $s !== null ? $s['travel_date'] . ' · ' . $s['from_city'] . ' → ' . $s['to_city'] : 'बस #' . $a['entity_id'];
                }
                $l[] = ['name' => (string) $name, 'was' => is_numeric($o[$k] ?? null) ? (float) $o[$k] : null, 'new' => is_numeric($v) ? (float) $v : null];
            }
            if ($l !== []) {
                $out[] = ['at' => (string) $a['created_at'], 'who' => (string) ($a['actor_name'] ?? ''), 'lines' => $l];
            }
        }
        return $out;
    }
}
