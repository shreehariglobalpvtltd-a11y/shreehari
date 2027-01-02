<?php
/**
 * =====================================================================
 *  BusLink - one signed link that opens ONE bus for its whole journey (tl1, 27 Dec 2026).
 *
 *  The driver, the helper and the family at home have no login. bus-live.php?s=SID&r=p|c&e=EXP&k=SIG shows where the bus is:
 *    r=p  a passenger's family: the bus only. No name, no phone, no seat, no money - not in the page, not in the JSON.
 *    r=c  the crew: also the people of THIS bus (seat, name, phone, pickup, balance to collect). Never another bus,
 *         never what a counter earned.
 *  The key is an HMAC (Security::sign) over the role, the bus, the end time and the bus's revision, so a p link cannot be
 *  turned into a c link, and "new link" (rotate) closes every older link of that one bus. The end time is set when the link
 *  is made: departure (that day's own time + the delay) + LIFE_H. One settings row REV_KEY holds the revisions.
 *
 *  The office's switch for every keyed tracking link (WhereIs::linksOn, map_track_links_on = 0) holds here too: a p link then
 *  answers "paused", a c link keeps its people and loses the position.
 * =====================================================================
 */
declare(strict_types=1);

if (!defined('SHG_APP')) {
    http_response_code(403);
    exit('Forbidden');
}

final class BusLink
{
    public const LIFE_H  = 60;                 // Surat -> Rupaidiha takes ~36 h; a late bus still has its link
    public const REV_KEY = 'bus_link_rev';     // {"<schedule id>": n} - group security: only a superadmin may touch the row
    public const REV_KEEP_DAYS = 14;           // every link of an older bus has run out by then

    public static function url(int $sid, string $role): string
    {
        $role = $role === 'c' ? 'c' : 'p';
        $exp  = self::expiry($sid);
        return appUrl('bus-live.php?s=' . $sid . '&r=' . $role . '&e=' . $exp . '&k=' . Security::sign(self::payload($sid, $role, $exp, self::revision($sid))));
    }

    /**
     * The link's own four values, checked. Null = wrong, run out or replaced; the caller says the same thing for all of them.
     *
     * @param array<string,mixed> $q
     * @return array{sid:int, role:string, exp:int}|null
     */
    public static function check(array $q, ?int $now = null): ?array
    {
        foreach (['s', 'r', 'e', 'k'] as $f) {
            if (!isset($q[$f]) || !is_scalar($q[$f])) {
                return null;
            }
        }
        [$s, $role, $e, $k] = [(string) $q['s'], (string) $q['r'], (string) $q['e'], (string) $q['k']];
        if (preg_match('/^[1-9]\d{0,17}$/', $s) !== 1 || preg_match('/^[1-9]\d{8,11}$/', $e) !== 1 || !in_array($role, ['p', 'c'], true) || preg_match('/^[0-9a-f]{64}$/', $k) !== 1) {
            return null;
        }
        $sid = (int) $s;
        $exp = (int) $e;
        if ($exp < ($now ?? time()) || !Security::verifySignature(self::payload($sid, $role, $exp, self::revision($sid)), $k)) {
            return null;
        }
        return ['sid' => $sid, 'role' => $role, 'exp' => $exp];
    }

    /** When a link made now stops: the departure (that day's time + delay) + LIFE_H. A bus that is not there = already over. */
    public static function expiry(int $sid): int
    {
        $r = Database::fetch('SELECT s.travel_date, s.delay_minutes, COALESCE(s.dep_time_override, r.dep_time) AS dep FROM schedules s JOIN routes r ON r.id = s.route_id WHERE s.id = :s', ['s' => $sid]);
        $ts = $r === null ? false : strtotime($r['travel_date'] . ' ' . $r['dep']);
        return $ts === false ? 1000000000 : $ts + max(0, (int) $r['delay_minutes']) * 60 + self::LIFE_H * 3600;
    }

    /** "नयाँ लिङ्क": every link of this bus made before now stops working. Other buses keep theirs. */
    public static function rotate(int $sid): void
    {
        if ($sid <= 0) {
            return;
        }
        Database::transaction(static function () use ($sid): void {
            $raw = Database::scalar('SELECT svalue FROM settings WHERE skey = :k FOR UPDATE', ['k' => self::REV_KEY], null);
            $rev = is_string($raw) ? json_decode($raw, true) : null;
            $rev = is_array($rev) ? array_map('intval', $rev) : [];
            $rev[$sid] = ($rev[$sid] ?? 0) + 1;
            $keep = [$sid => true];
            foreach (Database::fetchAll('SELECT id FROM schedules WHERE travel_date >= :d AND id IN (' . implode(',', array_map('intval', array_keys($rev))) . ')', ['d' => addDaysISO(todayISO(), -self::REV_KEEP_DAYS)]) as $r) {
                $keep[(int) $r['id']] = true;
            }
            Settings::set(self::REV_KEY, (object) array_intersect_key($rev, $keep), 'json', 'security', false);
        });
        Settings::flush();
        Logger::audit('buslink.rotate', 'schedule', (string) $sid, null, ['rev' => self::revision($sid)], 'older links of this bus closed');
    }

    /** May the signed-in person hand out this kind of link? */
    public static function mayMake(string $role): bool
    {
        if (!in_array($role, ['p', 'c'], true) || Auth::staffActive() === null || !Auth::can('bookings.view')) {
            return false;
        }
        if ($role === 'p') {
            return true;
        }
        require_once __DIR__ . '/chalanistrip.php';
        return Auth::seesEveryone() && ChalaniStrip::mayExport();   // the whole bus's passengers = the chalani's own rule
    }

    /**
     * What the page and its refresh show for a checked link: the bus, and for the crew the people on it.
     *
     * @param array{sid:int, role:string, exp:int} $link check()
     * @param bool $people false = a crew page that asks for the bus alone
     * @return array<string,mixed>|null null = the bus is no longer there; ask paused() first
     */
    public static function data(array $link, ?int $now = null, bool $people = true): ?array
    {
        require_once __DIR__ . '/buswhere.php';
        $now   = $now ?? time();
        $on    = WhereIs::linksOn();
        $where = self::paused($link) ? [] : BusWhere::of($link['sid'], $now, $on);
        if ($where === []) {
            return null;
        }
        return ['where' => $where, 'at' => $now * 1000] + ($on ? [] : ['paused' => true]) + ($link['role'] === 'c' && $people ? ['seats' => self::people($link['sid'])] : []);
    }

    /**
     * cl1 (2 Jan 2027): the crew's own phone sends where the bus is, from the crew link itself - no app, no PIN. The first place
     * starts the trip (LiveTrips::startForBus), as a tracker of the bus does. Only a c link, only this bus, only while it is on
     * this journey; a driver phone that is sending already keeps the trip, and an ended trip stays ended.
     *
     * @param array{sid:int, role:string, exp:int} $link check()
     * @param list<mixed> $points [{t (ms), lat, lng, kmh?, brg?, acc?}]
     * @return array{state:string, moved:bool, from?:int} on = taken | driver = the driver's app sends already | wait = too early | over = send no more | off = not possible
     */
    public static function place(array $link, array $points, ?int $now = null): array
    {
        $now = $now ?? time();
        $say = static fn(string $s, bool $m = false): array => ['state' => $s, 'moved' => $m];
        require_once __DIR__ . '/gpstrackers.php';
        if ($link['role'] !== 'c' || !LiveTrips::available() || !Settings::getBool('crew_link_live_on', true)) {
            return $say('off');
        }
        $s = Database::fetch('SELECT bus_id, status, is_blocked FROM schedules WHERE id = :s', ['s' => $link['sid']]);
        if ($s === null || in_array((string) $s['status'], ['arrived', 'cancelled'], true)) {
            return $say('over');
        }
        $busId = (int) ($s['bus_id'] ?? 0);
        if ($busId <= 0 || (int) $s['is_blocked'] === 1) {
            return $say('off');
        }
        $run = GpsTrackers::tripForBus($busId, $now);
        if ($run === null || (int) $run['scheduleId'] !== $link['sid']) {
            $dep = self::expiry($link['sid']) - self::LIFE_H * 3600;
            return $now < $dep ? $say('wait') + ['from' => ($dep - GpsTrackers::LEAD_SEC) * 1000] : $say('over');
        }
        try {
            $trip = LiveTrips::startForBus($link['sid'], $busId, $now);
        } catch (RuntimeException $e) {
            return $say('over');
        }
        if ((string) $trip['status'] === 'running' && LiveTrips::offDuty($trip, $now)) {
            LiveTrips::end((int) $trip['id'], $now);
            return $say('over');
        }
        if ((string) $trip['status'] !== 'running') {
            return $say('over');
        }
        if ($trip['device_id'] !== null && $trip['last_ping_at'] !== null && $now - (int) strtotime((string) $trip['last_ping_at']) < LiveTrips::takeoverSeconds()) {
            return $say('driver');
        }
        $pts = [];
        foreach (array_slice($points, 0, LiveTrips::MAX_BATCH) as $p) {
            if (is_array($p) && is_numeric($p['t'] ?? null) && (float) $p['t'] > 0) {
                $pts[] = ['seq' => min($now + 120, (int) floor((float) $p['t'] / 1000))] + $p;      // the second is its number, as a tracker's: sent twice, stored once
            }
        }
        $r = LiveTrips::ingest($trip, $pts, $now, true);
        if ($r['moved']) {
            try { require_once __DIR__ . '/navlive.php'; NavLive::gpsChanged(); NavLive::publishTrip($link['sid']); } catch (Throwable $e) { Logger::warning('crew link: map push unavailable', [], 'nav'); }
        }
        return $say('on', $r['moved']);
    }

    /** Public tracking is switched off by the office and this is a family's link: a right key, no answer (track.php does the same). */
    public static function paused(array $link): bool
    {
        require_once __DIR__ . '/whereis.php';
        return $link['role'] !== 'c' && !WhereIs::linksOn();
    }

    /**
     * The people of one bus for its crew: berths deck by deck, who is on each, where they get on, what is left to collect.
     * People and money = ChalaniPng::departureMoney() + ChalaniStrip, the chalani's own figures. Only the balance leaves
     * this function: no fare, no cash, no online, no seller.
     *
     * @return array<string,mixed>
     */
    public static function people(int $sid): array
    {
        foreach (['fare', 'seats', 'opshub', 'advancepay', 'chalanipng', 'chalanistrip'] as $f) {
            require_once __DIR__ . '/' . $f . '.php';
        }
        $s = Database::fetch('SELECT s.*, r.dep_time, r.coach_type FROM schedules s JOIN routes r ON r.id = s.route_id WHERE s.id = :s', ['s' => $sid]);
        $none = ['decks' => [], 'labels' => (object) [], 'bed' => (object) [], 'pax' => [], 'places' => [], 'sum' => ['n' => 0, 'on' => 0, 'due' => 0.0, 'dueTxt' => '₹0', 'dueN' => 0]];
        if ($s === null) {
            return $none;
        }
        $coach = Seats::effectiveCoach($s, $s);
        $lay   = Seats::layoutFor($coach, $coach === 'sleeper' ? 'sharing' : 'seater');
        $decks = $labels = $bed = $pax = $places = [];
        foreach ($lay['decks'] as $d) {
            $rows = [];
            foreach ($d['rows'] as $r) {
                $rows[] = array_column(Seats::rowGroups($r, $lay), 0);   // the two sides of the aisle in the order every seat map here draws them
                foreach (array_merge($r['left'], $r['right']) as $b) {
                    $labels[(string) $b] = Seats::displayLabel((string) $b, $coach, $coach === 'sleeper' ? 'sharing' : 'seater');
                }
            }
            $decks[] = ['key' => (string) ($d['key'] ?? ''), 'rows' => $rows];
        }
        $dm    = ChalaniPng::departureMoney($sid, null, 'stop');
        $strip = ChalaniStrip::fromDm($dm);
        $cc    = [];
        if ($dm['bids'] !== []) {
            foreach (Database::fetchAll('SELECT id, contact_country_code FROM bookings WHERE id IN (' . implode(',', array_map('intval', $dm['bids'])) . ')') as $r) {
                $cc[(int) $r['id']] = preg_replace('/\D/', '', (string) $r['contact_country_code']) ?: '91';
            }
        }
        $legT = [];
        foreach (Database::fetchAll('SELECT booking_id, boarding_stop, boarding_time FROM booking_legs WHERE schedule_id = :s AND boarding_time IS NOT NULL', ['s' => $sid]) as $r) {
            $legT[$r['booking_id'] . '|' . $r['boarding_stop']] = (string) $r['boarding_time'];
        }
        $on = $dueN = 0;
        foreach ($dm['rows'] as $r) {
            $id   = (int) $r['pax_id'];
            $mode = (string) ($r['booking_mode'] ?: 'sharing');
            $due  = round((float) ($strip['rows'][$id]['due'] ?? 0), 2);
            $st   = Boarding::stopDisplay((string) $r['boarding_stop']);
            /* the passenger's own pickup clock on this day's bus - the one the reminders and the ticket use */
            $at   = Boarding::pickupTs((string) $s['travel_date'], (string) $r['boarding_stop'], $legT[$r['booking_id'] . '|' . $r['boarding_stop']] ?? null, (string) ($s['dep_time_override'] ?: $s['dep_time']), (string) $s['dep_time'], (int) $s['slot'], (int) $s['route_id']);
            $tm   = $at > 0 ? date('H:i', $at) : '';
            $key  = Boarding::townKey(trim((string) $r['boarding_stop']));
            $places[$key] ??= ['no' => count($places) + 1, 'name' => (string) $st['name'], 'time' => $tm, 'n' => 0, 'on' => 0];
            $places[$key]['n']++;
            $dc   = (string) ($r['counter_code'] ?? '');
            $on  += empty($r['boarded_at']) ? 0 : 1;
            $places[$key]['on'] += empty($r['boarded_at']) ? 0 : 1;
            $dueN += $due > 0 ? 1 : 0;
            $ph   = (string) $r['contact_phone'];
            $pax[] = [
                'id' => $id, 'seat' => (string) $r['seat_no'] !== '' ? Seats::displayLabel((string) $r['seat_no'], $coach, $mode) : '', 'name' => (string) $r['full_name'], 'g' => substr((string) $r['gender'], 0, 1),
                'phone' => $ph === '' || isPlaceholderPhone($ph) ? '' : $ph, 'cc' => $cc[(int) $r['booking_id']] ?? '91',
                'place' => $places[$key]['no'], 'stop' => (string) $st['name'], 'time' => $tm, 'drop' => (string) Boarding::stopDisplay((string) $r['drop_stop'])['name'],
                'due' => $due, 'dueTxt' => $due <= 0 ? '' : ($dc !== '' && ChalaniPng::deskCurrency($dc) !== null ? ChalaniPng::deskMoney($due, $dc, $r) : '₹' . number_format($due)),
                'on' => !empty($r['boarded_at']), 'ok' => (string) $r['booking_status'] !== 'pending',
            ];
            foreach ((string) $r['seat_no'] !== '' ? Seats::physicalSeats((string) $r['seat_no'], $mode, $coach) : [] as $b) {
                $bed[(string) $b] = $id;
            }
        }
        $sum = array_sum(array_column($pax, 'due'));
        return ['decks' => $decks, 'labels' => (object) $labels, 'bed' => (object) $bed, 'pax' => $pax, 'places' => array_values($places),
            'sum' => ['n' => count($pax), 'on' => $on, 'due' => $sum, 'dueTxt' => '₹' . number_format($sum), 'dueN' => $dueN]];
    }

    private static function payload(int $sid, string $role, int $exp, int $rev): string
    {
        return 'buslink|' . $role . '|' . $sid . '|' . $exp . '|' . $rev;
    }

    private static function revision(int $sid): int
    {
        return max(0, (int) (Settings::getArray(self::REV_KEY, [])[$sid] ?? 0));
    }
}
