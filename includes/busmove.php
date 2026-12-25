<?php
/**
 * includes/busmove.php - "यात्रु अर्को बसमा सार्नुहोस् · Move passengers" (tix2, 25 Dec 2026).
 *
 * A whole trip is cancelled (or will be): every booking on it goes onto another
 * EXISTING trip in the same direction, from one card on admin/trip-dashboard.php.
 * Another coach for the SAME trip is BusSwap, not this.
 *
 *   preview(from, to)  read-only plan: same seat / other seat / ask first / by hand
 *   run(from, to, ..)  one booking = one BookingService::rebookLeg (own transaction),
 *                      seats checked again on fresh availability with the same fits()
 *   moved(from)        who was moved here and still has to be told
 *
 * Nothing here sends a message: the ticket is redrawn, staff tap WhatsApp / SMS /
 * call per passenger. No fare, payment or refund is touched.
 */

declare(strict_types=1);

if (!defined('SHG_APP')) {
    http_response_code(403);
    exit('Forbidden');
}

foreach (['Seats' => 'seats', 'Fare' => 'fare', 'Boarding' => 'boarding', 'BookingService' => 'booking', 'Qr' => 'qr', 'Pdf' => 'pdf', 'Ticket' => 'ticket', 'Notify' => 'notify', 'BusSwap' => 'busswap', 'TripStatus' => 'tripstatus',
          'TripNotify' => 'tripnotify', 'AutoBerth' => 'autoberth', 'TicketEdit' => 'ticketedit', 'TicketActions' => 'ticketactions'] as $bmCls => $bmFile) {
    if (!class_exists($bmCls)) {
        require_once __DIR__ . '/' . $bmFile . '.php';
    }
}
unset($bmCls, $bmFile);

final class BusMove
{
    /** Hours before this trip's departure from which a "boarded" mark means THIS trip (it is stamped on both legs of a round trip). */
    private const BOARDED_BEFORE_H = 6;
    private const MOVED_DAYS = 14;

    private function __construct() {}

    /** The people who may cancel a trip. A counter or agent login with schedules.manage ticked by hand would see every passenger of the bus. */
    public static function can(): bool
    {
        return Auth::can('schedules.manage') && Auth::can('bookings.view')
            && Auth::bookingScopeAdminId() === null && (string) (Auth::admin()['role'] ?? '') !== 'counter';
    }

    /** One trip with its effective departure and coach. @return array<string,mixed>|null */
    public static function trip(int $sid): ?array
    {
        $t = $sid > 0 ? Database::fetch(
            'SELECT s.id, s.route_id, s.travel_date, s.slot, s.status, s.is_blocked, s.delay_minutes, s.total_seats, s.fare_override,
                    COALESCE(s.bus_id, r.bus_id) AS eff_bus_id, COALESCE(s.dep_time_override, r.dep_time) AS dep, r.dep_time AS route_dep,
                    COALESCE(s.coach_type_override, r.coach_type) AS coach, r.from_city, r.to_city
               FROM schedules s JOIN routes r ON r.id = s.route_id WHERE s.id = :s', ['s' => $sid]) : null;
        if ($t !== null) {
            $t['depTs'] = (int) strtotime($t['travel_date'] . ' ' . $t['dep']);
        }
        return $t;
    }

    /**
     * May the passengers of this trip be moved off it? ok | on_road | arrived.
     * TripStatus::editableFor alone reads a departed bus as "delayed" = editable a quarter of an hour later, so the
     * stored status and the milestone marks are asked too.
     */
    public static function sourceState(int $sid): string
    {
        $status = (string) Database::scalar('SELECT status FROM schedules WHERE id = :i', ['i' => $sid], 'arrived');
        if ($status === 'cancelled') {
            return 'ok';
        }
        $g     = TripStatus::editableFor($sid);
        $marks = TripNotify::statusMap([$sid])[$sid] ?? [];
        if ($status === 'arrived' || isset($marks['arrived']) || in_array($g['state'], [TripStatus::STATE_ARRIVED, TripStatus::STATE_COMPLETED], true)) {
            return 'arrived';
        }
        $road = $status === 'departed' || isset($marks['departed']) || isset($marks['border']) || !$g['editable'];
        return $road && !Auth::isSuperadmin() ? 'on_road' : 'ok';
    }

    /** Beds of a trip that may still be sold: the layout, and never above the seat number of the bus that runs it. */
    private static function bedsFree(array $trip, array $avSharing): int
    {
        $free = (int) $avSharing['availableCount'];
        $cap  = (int) $trip['total_seats'];
        return max(0, $cap > 0 ? min($free, $cap - Seats::occupiedBeds((int) $trip['id'])) : $free);
    }

    /** '' = passengers may be put on this trip, else why not. */
    private static function targetShut(?array $to): string
    {
        if ($to === null || in_array((string) $to['status'], ['cancelled', 'arrived'], true)) {
            return 'त्यो बस रद्द भयो वा पुगिसक्यो — अर्को बस छान्नुहोस् · That bus is cancelled or has arrived.';
        }
        if ((int) $to['is_blocked'] === 1) {
            return 'त्यो बस ब्लक छ — अर्को बस छान्नुहोस् · That bus is blocked.';
        }
        /* both doors: ...Within shuts a trip nobody marked arrived after 24 h, counterBookable is what rebookLeg asks */
        if (!TripStatus::counterBookableWithin((int) $to['id'])['ok'] || !(TripStatus::editableFor((int) $to['id'])['counterBookable'] ?? false)) {
            return 'त्यो बस अब खुला छैन — अर्को बस छान्नुहोस् · That bus is no longer open.';
        }
        return '';
    }

    /**
     * Trips the passengers can go on, same date first.
     *
     * @return list<array{id:int,date:string,hm:string,day:string,bus:string,free:int}>
     */
    public static function targets(int $fromSid): array
    {
        $from = self::trip($fromSid);
        if ($from === null) {
            return [];
        }
        $date  = (string) $from['travel_date'];
        $today = todayISO();
        $ph = [];
        $pp = ['me' => $fromSid, 'a' => max($date, addDaysISO($today, -1)), 'b' => addDaysISO(max($date, $today), 7)];
        foreach (Fleet::siblingRoutes((int) $from['route_id']) as $i => $r) {
            $ph[] = ':r' . $i;
            $pp['r' . $i] = $r;
        }
        $out = [];
        foreach (Database::fetchAll(
            "SELECT s.id FROM schedules s JOIN routes r ON r.id = s.route_id
              WHERE s.route_id IN (" . implode(', ', $ph) . ") AND s.id <> :me AND s.is_blocked = 0
                AND s.status NOT IN ('cancelled', 'arrived') AND s.travel_date BETWEEN :a AND :b
              ORDER BY s.travel_date, COALESCE(s.dep_time_override, r.dep_time), s.id", $pp) as $row) {
            $t = self::trip((int) $row['id']);
            if ($t === null || self::targetShut($t) !== '') {
                continue;
            }
            $out[] = ['id' => (int) $t['id'], 'date' => (string) $t['travel_date'], 'hm' => substr((string) $t['dep'], 0, 5),
                      'day' => self::day((string) $t['travel_date']), 'bus' => BusSwap::label(BusSwap::bus((int) $t['eff_bus_id'])),
                      'free' => self::bedsFree($t, Seats::availabilityForSchedule((int) $t['id'], 'sharing'))];
        }
        usort($out, static fn(array $a, array $b): int => [$a['date'] !== $date, $a['date'], $a['hm']] <=> [$b['date'] !== $date, $b['date'], $b['hm']]);
        return $out;
    }

    /** आज / भोलि / Fri, 2 Jan */
    public static function day(string $date): string
    {
        return match ($date) {
            todayISO()                => 'आज',
            addDaysISO(todayISO(), 1) => 'भोलि',
            default                   => formatDate($date, 'D, j M'),
        };
    }

    /**
     * Every live booking leg on the trip, its passengers in the order the move maps seats (by id).
     *
     * @return array<int, array<string,mixed>> leg id => leg + booking columns + 'pax' + 'seats'
     */
    public static function items(int $sid): array
    {
        $out = [];
        foreach (Database::fetchAll(
            "SELECT l.id AS leg_id, l.booking_id, l.leg_type, l.travel_date, l.boarding_stop, l.drop_stop, l.boarding_time, l.seat_count,
                    b.pnr, b.status, b.booking_mode, b.contact_phone, b.created_at
               FROM booking_legs l JOIN bookings b ON b.id = l.booking_id
              WHERE l.schedule_id = :s AND b.status IN ('confirmed', 'pending') ORDER BY b.created_at, b.id, l.id", ['s' => $sid]) as $l) {
            $l['booking_mode'] = (string) ($l['booking_mode'] ?: 'sharing');
            $l['pax'] = $l['seats'] = [];
            $out[(int) $l['leg_id']] = $l;
        }
        foreach ($out === [] ? [] : Database::fetchAll(
            'SELECT p.id, p.leg_id, p.seat_no, p.full_name, p.age, p.gender, p.special_need, p.is_primary, p.boarded_at
               FROM booking_passengers p JOIN booking_legs l ON l.id = p.leg_id
              WHERE l.schedule_id = :s ORDER BY p.id', ['s' => $sid]) as $p) {
            if (isset($out[(int) $p['leg_id']])) {
                $out[(int) $p['leg_id']]['pax'][]   = $p;
                $out[(int) $p['leg_id']]['seats'][] = strtoupper((string) $p['seat_no']);
            }
        }
        return $out;
    }

    /** @return array{0:int,1:int} bookings, people still on the trip */
    public static function left(array $items): array
    {
        return [count($items), array_sum(array_map(static fn(array $i): int => (int) $i['seat_count'], $items))];
    }

    /* ------------------------------------------------------------------
     *  The one seat rule (preview and run)
     * ---------------------------------------------------------------- */

    /**
     * May this party sit on exactly these seats of this availability? checkManual, plus the two rules it does not
     * know: an extra seat only as the same free extra seat, and nobody beside another ticket's passenger when either
     * is not recorded (Seats::assertGenderAllowed, 21 Nov 2026) - or a green row would be refused at save.
     *
     * @param array<string,mixed> $av Seats::availabilityForSchedule() in the booking's own mode
     */
    public static function fits(array $av, array $seats, array $pax, string $mode, string $coach): bool
    {
        if ($seats === [] || count($seats) !== count($pax) || count(array_unique($seats)) !== count($seats)) {
            return false;
        }
        if ($mode === 'private') {
            return $coach === 'sleeper' && array_diff($seats, (array) $av['available']) === [];
        }
        $berths = [];
        $who    = [];
        foreach (array_values($seats) as $i => $s) {
            if (Seats::isExtraSeat($s)) {
                if (!in_array($s, (array) ($av['extra']['available'] ?? []), true)) {
                    return false;
                }
                continue;
            }
            $berths[] = $s;
            $who[]    = ['gender' => (string) ($pax[$i]['gender'] ?? ''), 'band' => 'adult'];
        }
        if ($berths === []) {
            return true;
        }
        if (AutoBerth::checkManual($av, $berths, $who, $coach) !== '') {
            return false;
        }
        if (Settings::getBool('gender_required_shared', true)) {
            foreach ($berths as $i => $s) {
                $unit = Seats::unitKey($s, $coach);
                if (array_intersect(Seats::unitSeats($unit, $coach), (array) $av['booked']) !== []
                    && (AutoBerth::gender($who[$i]['gender']) === null || (string) ($av['units'][$unit]['lock'] ?? 'none') === 'none')) {
                    return false;
                }
            }
        }
        return true;
    }

    /** Physical berths these labels take; an extra seat takes none. @return list<string> */
    private static function beds(array $seats, string $mode, string $coach): array
    {
        return Seats::toPhysical(array_values(array_filter($seats, static fn(string $s): bool => !Seats::isExtraSeat($s))), $mode, $coach);
    }

    /**
     * The target bus as it will look once this party sits there, as Seats would leave it (sold beds in both modes,
     * cabin lock, women's partner berths). Nothing is written.
     *
     * @param array<string,mixed> $st sid, coach, sharing (av), private (av), sold (physical beds), left
     */
    private static function avAfter(array &$st, array $seats, array $pax, string $mode): void
    {
        $coach = $st['coach'];
        $beds  = self::beds($seats, $mode, $coach);
        $st['sold']  = array_values(array_unique(array_merge($st['sold'], $beds)));
        $st['left'] -= count($beds);
        foreach (['sharing', 'private'] as $m) {
            $gone = Seats::physicalSetToMode($beds, $m, $coach);
            $st[$m]['available'] = array_values(array_diff($st[$m]['available'], $gone));
            $st[$m]['booked']    = array_values(array_unique(array_merge($st[$m]['booked'], $gone)));
        }
        $av = &$st['sharing'];
        if ($av['extra'] !== null) {
            $av['extra']['available'] = array_values(array_diff($av['extra']['available'], $seats));
        }
        if (Seats::isSharedBooking($coach, $mode)) {
            $here = [];
            foreach (array_values($seats) as $i => $s) {
                if (!Seats::isExtraSeat($s)) {
                    $here[Seats::unitKey($s, $coach)][] = AutoBerth::gender($pax[$i]['gender'] ?? null);
                }
            }
            foreach ($here as $unit => $gs) {
                $was  = (string) ($av['units'][$unit]['lock'] ?? 'none');
                $f    = $was === 'female_only' || in_array('Female', $gs, true);
                $m    = $was === 'male_only' || in_array('Male', $gs, true);
                $lock = $f && $m ? 'mixed_allowed' : ($f ? 'female_only' : ($m ? 'male_only' : 'none'));
                if ($lock !== 'none') {
                    $all = Seats::unitSeats($unit, $coach);
                    $av['units'][$unit] = ['seats' => $all, 'lock' => $lock, 'freeBeds' => count(array_diff($all, $av['booked']))];
                }
            }
        }
        $av['womenPair'] = Seats::womenPartnersGuarded($st['sid'], $coach, $st['sold']);
        $av['female']    = array_values(array_unique(array_merge(Seats::femaleSeats($coach), array_map('strval', array_keys($av['womenPair'])))));
    }

    /* ------------------------------------------------------------------
     *  Who can go, and where they would sit
     * ---------------------------------------------------------------- */

    /** Why this booking is moved by hand - '' = it may be planned. 'boarded' is its own word: those rows get a call only. */
    private static function byHand(array $it, array $from, array $to): string
    {
        $n = count($it['pax']);
        if ($n === 0 || $n !== (int) $it['seat_count']) {
            return 'यात्रुको विवरण पूरा छैन · Passenger details are not complete';
        }
        foreach ($it['pax'] as $p) {
            if ($p['boarded_at'] !== null && (int) strtotime((string) $p['boarded_at']) >= $from['depTs'] - self::BOARDED_BEFORE_H * 3600) {
                return 'boarded';
            }
        }
        $gone = BookingService::pickupGone((int) $to['id'], (string) $it['boarding_stop']);
        if ($gone !== null) {
            return 'यो बस ' . Boarding::stopDisplay((string) $it['boarding_stop'])['name'] . ' बाट ' . date('H:i', $gone) . ' मा गइसक्यो · That bus has already passed this pickup';
        }
        $other = (string) Database::scalar('SELECT travel_date FROM booking_legs WHERE booking_id = :b AND id <> :l AND leg_type <> :t ORDER BY id LIMIT 1',
            ['b' => (int) $it['booking_id'], 'l' => (int) $it['leg_id'], 't' => (string) $it['leg_type']], '');
        $new = (string) $to['travel_date'];
        if ($other !== '' && ($it['leg_type'] === 'return' ? $new <= $other : $new >= $other)) {
            return 'जाने र फर्किने मिति बाझिन्छ · It would cross the other trip of this ticket';
        }
        if ($it['booking_mode'] === 'private' && (string) $to['coach'] !== 'sleeper') {
            return 'त्यो बसमा प्राइभेट क्याबिन छैन · No private cabins on that bus';
        }
        return '';
    }

    /** The pickup / drop labels and the stored pickup time this leg would carry on the new bus. @return array{0:string,1:string,2:string} */
    private static function newStops(array $it, int $fromSid, int $toSid): array
    {
        $s = BookingService::legStopsOn($fromSid, $toSid, (int) $it['leg_id']);
        return [(string) ($s['boarding_stop'] ?? $it['boarding_stop'] ?? ''), (string) ($s['drop_stop'] ?? $it['drop_stop'] ?? ''),
                array_key_exists('boarding_time', $s) ? '' : trim((string) $it['boarding_time'])];
    }

    /** Must somebody speak to the passenger before the move? The bus does not call at a stop, or an extra bus has left. */
    private static function askFirst(array $stops, array $from, array $to, array $toRoute): string
    {
        /* a time agreed for the OLD bus says nothing about a bus with other hours */
        if ($stops[2] !== '' && ((int) $from['route_id'] !== (int) $to['route_id'] || substr((string) $from['dep'], 0, 5) !== substr((string) $to['dep'], 0, 5))) {
            return 'चढ्ने समय मिलाउनुहोस्, टिकटमा पुरानो बसको समय छ · Agree the pickup time: the ticket has the old bus\'s hour';
        }
        foreach (['boarding', 'drop'] as $i => $type) {
            if ($stops[$i] !== '' && Boarding::labelStatus($toRoute, $stops[$i], $type) !== 'ok') {
                return 'यो बस ' . Boarding::stopDisplay($stops[$i])['name'] . ' रोकिँदैन · This bus does not call there';
            }
        }
        /* pickupGone() cannot answer for an extra bus, nor without a pickup it knows */
        if ($to['depTs'] + max(0, (int) $to['delay_minutes']) * 60 <= time()
            && ((int) $to['slot'] > 1 || $stops[0] === '' || Boarding::stopRow((int) $to['route_id'], $stops[0]) === null)) {
            return 'त्यो बस हिँडिसक्यो · That bus has already left';
        }
        return '';
    }

    /**
     * The whole plan, nothing written. Lists keep the placing order, which is the order of moving.
     *
     * @return array{from:array<string,mixed>,to:array<string,mixed>,same:list<array>,other:list<array>,ask:list<array>,hand:list<array>,shut:string}
     */
    public static function preview(int $fromSid, int $toSid): array
    {
        $from = self::trip($fromSid);
        $to   = self::trip($toSid);
        $out  = ['from' => $from ?? [], 'to' => $to ?? [], 'same' => [], 'other' => [], 'ask' => [], 'hand' => [], 'shut' => self::targetShut($to)];
        if ($from === null || $to === null || $out['shut'] !== '') {
            return $out;
        }
        $toRoute = (array) Database::fetch('SELECT * FROM routes WHERE id = :i', ['i' => (int) $to['route_id']]);
        $coach   = (string) $to['coach'];
        $same    = $coach === (string) $from['coach'];
        $st = ['sid' => $toSid, 'coach' => $coach, 'sharing' => Seats::availabilityForSchedule($toSid, 'sharing'),
               'private' => Seats::availabilityForSchedule($toSid, 'private'), 'sold' => Seats::bookedPhysical($toSid)];
        $st['left'] = self::bedsFree($to, $st['sharing']);

        $phones = array_flip(array_map('strval', pluck(Database::fetchAll(
            "SELECT DISTINCT b.contact_phone FROM bookings b JOIN booking_legs l ON l.booking_id = b.id
              WHERE l.schedule_id = :s AND b.status IN ('confirmed', 'pending')", ['s' => $toSid]), 'contact_phone')));
        $fromRoute = (array) Database::fetch('SELECT * FROM routes WHERE id = :i', ['i' => (int) $from['route_id']]);
        $fare = static fn(array $t, array $route, string $b, string $d): float => BookingService::scheduleFareOverride($t) ?? Fare::perSeatFor($route, $b, $d);

        $clear = $ask = [];
        foreach (self::items($fromSid) as $it) {
            $row  = self::row($it, $from, $to, $fromRoute, $toRoute, $fare, $phones);
            $why  = self::byHand($it, $from, $to);
            if ($why !== '') {
                $out['hand'][] = ['reason' => $why] + $row;
                continue;
            }
            $note = self::askFirst($row['stops'], $from, $to, $toRoute);
            if ($note !== '') {
                array_unshift($row['notes'], $note);
                $ask[] = [$it, $row];
            } else {
                $clear[] = [$it, $row];
            }
        }

        $put = static function (array $pair, array $seats, bool $sameSeat) use (&$st, $coach): array {
            [$it, $row] = $pair;
            self::avAfter($st, $seats, $it['pax'], $it['booking_mode']);
            return ['seats' => $seats, 'newSeats' => Seats::displayLabels($seats, $coach, $it['booking_mode']), 'sameSeat' => $sameSeat] + $row;
        };
        /* $sameKey / $otherKey: where a placed row is listed */
        $place = function (array $list, string $sameKey, string $otherKey) use (&$out, &$st, $put, $same, $coach, $toSid): void {
            $free = static function (array $it, array $seats) use (&$st, $coach): bool {
                return count(self::beds($seats, $it['booking_mode'], $coach)) <= $st['left']
                    && self::fits($st[$it['booking_mode'] === 'private' ? 'private' : 'sharing'], $seats, $it['pax'], $it['booking_mode'], $coach);
            };
            /* again until nothing more fits: a seat taken in one pass can open its partner berth for the next */
            do {
                $n = 0;
                foreach ($same ? $list : [] as $k => $pair) {
                    if ($free($pair[0], $pair[0]['seats'])) {
                        $out[$sameKey][] = $put($pair, $pair[0]['seats'], true);
                        unset($list[$k]);
                        $n++;
                    }
                }
            } while ($n > 0 && $list !== []);
            usort($list, static fn(array $a, array $b): int => [$a[0]['booking_mode'] !== 'private', -count($a[0]['pax']), (string) $a[0]['created_at'], (int) $a[0]['booking_id']]
                <=> [$b[0]['booking_mode'] !== 'private', -count($b[0]['pax']), (string) $b[0]['created_at'], (int) $b[0]['booking_id']]);
            foreach ($list as $pair) {
                $seats = self::otherSeats($pair[0], $st, $toSid);
                if ($seats !== [] && $free($pair[0], $seats)) {
                    $out[$otherKey][] = $put($pair, $seats, false);
                    continue;
                }
                $ex = array_values(array_filter($pair[0]['seats'], static fn(string $s): bool => Seats::isExtraSeat($s)
                    && !in_array($s, (array) ($st['sharing']['extra']['available'] ?? []), true)));
                $out['hand'][] = ['reason' => $ex !== [] ? implode(', ', $ex) . ' सिट त्यो बसमा खाली छैन · That extra seat is not free' : 'यो बसमा मिल्ने सिट भेटिएन · No fitting seat on this bus'] + $pair[1];
            }
        };
        $place($clear, 'same', 'other');
        $place($ask, 'ask', 'ask');   // last: they may say no, so they never take a seat from somebody who can go now
        return $out;
    }

    /** Other seats for the whole party, or [] - never split. An extra seat stays the same extra seat. @return list<string> */
    private static function otherSeats(array $it, array $st, int $toSid): array
    {
        $seats = $it['seats'];
        $need  = array_filter($seats, static fn(string $s): bool => !Seats::isExtraSeat($s));
        if ($need === []) {
            return $seats;
        }
        $decks = array_unique(array_map(static fn(string $s): string => $s[0] ?? '', $need));
        $pref  = $decks === ['L'] ? 'lower' : ($decks === ['U'] ? 'upper' : 'any');   // an elder on a lower berth stays low when possible
        $mode  = $it['booking_mode'];
        $pick  = TicketEdit::autoSeats($toSid, $mode, array_values(array_intersect_key($it['pax'], $need)), $pref, count($need),
            $st[$mode === 'private' ? 'private' : 'sharing']);
        if (!$pick['ok'] || count($pick['seats']) !== count($need)) {
            return [];
        }
        foreach (array_keys($need) as $i => $k) {
            $seats[$k] = strtoupper((string) $pick['seats'][$i]);
        }
        return $seats;
    }

    /** What the screen shows of one booking. @return array<string,mixed> */
    private static function row(array $it, array $from, array $to, array $fromRoute, array $toRoute, callable $fare, array $phones): array
    {
        $first = $it['pax'][0] ?? null;
        foreach ($it['pax'] as $p) {
            if ((int) $p['is_primary'] === 1) { $first = $p; break; }
        }
        $stops = self::newStops($it, (int) $from['id'], (int) $to['id']);
        $typed = $stops[2] !== '';
        $clock = static function (array $t, string $stop, string $set): string {
            $ts = Boarding::pickupTs((string) $t['travel_date'], $stop, $set !== '' ? $set : null,
                (string) $t['dep'], (string) $t['route_dep'], (int) $t['slot'], (int) $t['route_id']);
            return $ts > 0 ? date('H:i', $ts) : '';
        };
        $notes = [];
        if ($typed) { $notes[] = 'चढ्ने समय सोध्नुहोस् · Ask the pickup time'; }
        if ((string) $it['status'] === 'pending') { $notes[] = 'पैसा बाँकी · Not paid yet'; }
        if (isset($phones[(string) $it['contact_phone']]) && Notify::usablePhone($it['contact_phone']) !== '') { $notes[] = 'यही फोनको अर्को टिकट त्यो बसमा छ · Same phone already on that bus'; }
        if ($it['booking_mode'] !== 'private'
            && abs($fare($from, $fromRoute, (string) $it['boarding_stop'], (string) $it['drop_stop']) - $fare($to, $toRoute, $stops[0], $stops[1])) >= 0.01) {
            $notes[] = 'टिकटको भाडा बदलिँदैन · The ticket keeps its fare';
        }
        return ['legId' => (int) $it['leg_id'], 'bookingId' => (int) $it['booking_id'], 'leg' => (string) $it['leg_type'], 'pnr' => (string) $it['pnr'],
                'status' => (string) $it['status'], 'name' => (string) ($first['full_name'] ?? ''), 'n' => (int) $it['seat_count'],
                'tel' => self::tel($it), 'stops' => $stops, 'stop' => Boarding::stopDisplay($stops[0])['name'],
                'oldSeats' => Seats::displayLabels($it['seats'], (string) $from['coach'], $it['booking_mode']),
                'oldAt' => $clock($from, (string) $it['boarding_stop'], trim((string) $it['boarding_time'])), 'newAt' => $typed ? '' : $clock($to, $stops[0], ''), 'notes' => $notes];
    }

    /** tel: link of a booking's contact, '' without a usable number. */
    private static function tel(array $b): string
    {
        return Notify::usablePhone((string) ($b['contact_phone'] ?? '')) === '' || ($n = Notify::whatsappNumberFor($b)) === '' ? '' : 'tel:+' . $n;
    }

    /* ------------------------------------------------------------------
     *  Moving
     * ---------------------------------------------------------------- */

    /**
     * Move the planned bookings one after the other. The plan comes from the browser, so nothing in it is believed.
     *
     * @param array<int, list<string>> $plan leg id => seats (passenger order), in the order of moving
     * @return array{moved:list<int>,already:list<int>,failed:array<int,string>,left:int,stop:string}
     */
    public static function run(int $fromSid, int $toSid, array $plan, int $adminId, string $reason, float $budgetSec = 20.0): array
    {
        $out  = ['moved' => [], 'already' => [], 'failed' => [], 'left' => count($plan), 'stop' => ''];
        $from = self::trip($fromSid);
        $t0   = microtime(true);
        if ($from === null || $fromSid === $toSid) {
            $out['stop'] = 'ट्रिप भेटिएन · Trip not found.';
            return $out;
        }
        if (($src = self::sourceState($fromSid)) !== 'ok') {
            $out['stop'] = self::srcText($src);
            return $out;
        }
        foreach ($plan as $legId => $seats) {
            if (microtime(true) - $t0 > $budgetSec) {
                break;
            }
            $to = self::trip($toSid);
            if (($out['stop'] = self::targetShut($to)) !== '') {
                break;
            }
            $out['left']--;
            $legId = (int) $legId;
            try {
                $leg = Database::fetch('SELECT booking_id, schedule_id, leg_type FROM booking_legs WHERE id = :l', ['l' => $legId]);
                if ($leg !== null && (int) $leg['schedule_id'] === $toSid) {
                    $out['already'][] = $legId;
                    continue;
                }
                if ($leg === null || (int) $leg['schedule_id'] !== $fromSid) {
                    throw new RuntimeException('अर्कै बसमा सारिसकिएको · Already moved to a different bus');
                }
                $it = self::items($fromSid)[$legId] ?? null;
                if ($it === null) {
                    throw new RuntimeException('यो टिकट अब सक्रिय छैन · This ticket is no longer active.');
                }
                if (($why = self::byHand($it, $from, $to)) !== '') {
                    throw new RuntimeException($why === 'boarded' ? 'यात्रु चढिसके · Already on board' : $why);
                }
                $seats = array_values(array_map(static fn($s): string => strtoupper(Security::clean((string) $s, 10)), (array) $seats));
                $mode  = $it['booking_mode'];
                $coach = (string) $to['coach'];
                $av    = Seats::availabilityForSchedule($toSid, $mode === 'private' ? 'private' : 'sharing');
                $shar  = $mode === 'private' ? Seats::availabilityForSchedule($toSid, 'sharing') : $av;
                if (!self::fits($av, $seats, $it['pax'], $mode, $coach) || count(self::beds($seats, $mode, $coach)) > self::bedsFree($to, $shar)) {
                    throw new RuntimeException('सिट भर्खरै गयो — नयाँ योजना हेर्नुहोस् · The seat has just gone, see the new plan');
                }
                BookingService::rebookLeg((int) $leg['booking_id'], $toSid, $seats, (string) $to['travel_date'], $adminId, $reason, (string) $leg['leg_type'], true, false);
                $out['moved'][] = $legId;
                self::closeDateRequest((int) $leg['booking_id'], (string) $to['travel_date'], $adminId);
            } catch (Throwable $e) {
                $out['failed'][$legId] = $e->getMessage();
            }
        }
        return $out;
    }

    /** The passenger asked for exactly this date: their open request is answered (as on reschedule.php). */
    private static function closeDateRequest(int $bid, string $date, int $adminId): void
    {
        try {
            require_once __DIR__ . '/ticketrequests.php';
            foreach (TicketRequests::forBooking($bid) as $rq) {
                if ((string) $rq['kind'] === 'change_date' && (string) $rq['status'] === 'open' && (string) $rq['wanted_date'] === $date) {
                    TicketRequests::decide((int) $rq['id'], 'done', 'मिति सारियो · Date changed', $adminId);
                }
            }
        } catch (Throwable $e) {
            Logger::warning('date request not closed: ' . $e->getMessage(), ['booking' => $bid]);
        }
    }

    /** What the card says when the trip's passengers cannot be moved here. */
    public static function srcText(string $state): string
    {
        return $state === 'arrived'
            ? 'यो ट्रिप पुगिसक्यो — सार्नुपर्ने यात्रु छैनन् · This trip has arrived.'
            : 'बस बाटोमा छ — अर्को गाडी पठाउने भए बस साट्नुहोस्; ट्रिप नै रद्द गर्ने भए superadmin लाई भन्नुहोस् · The bus is on the road: swap the bus, or ask a superadmin to cancel the trip.';
    }

    /* ------------------------------------------------------------------
     *  Who still has to be told
     * ---------------------------------------------------------------- */

    /**
     * Bookings moved off this trip WITHOUT a message (notice=manual in the audit row) that still sit where that move
     * put them. A move made on reschedule.php sent its own message and is not here.
     *
     * @return list<array<string,mixed>>
     */
    public static function moved(int $fromSid): array
    {
        $rows = Database::fetchAll(
            "SELECT entity_id AS pnr, old_value, new_value, created_at FROM audit_logs
              WHERE action = 'booking.reschedule' AND created_at >= NOW() - INTERVAL " . self::MOVED_DAYS . " DAY
                AND old_value LIKE :o AND new_value LIKE '%\"notice\":\"manual\"%' ORDER BY id DESC",
            ['o' => '{"schedule":' . $fromSid . ',%']
        );
        $out  = [];
        $seen = [];
        $from = self::trip($fromSid);
        foreach ($rows as $r) {
            if (isset($seen[$r['pnr']])) {
                continue;
            }
            $seen[$r['pnr']] = true;
            $sid = (int) (json_decode((string) $r['new_value'], true)['schedule'] ?? 0);
            $b   = Database::fetch('SELECT * FROM bookings WHERE pnr = :p', ['p' => (string) $r['pnr']]);
            if ($b === null || !in_array((string) $b['status'], ['confirmed', 'pending'], true)) {
                continue;
            }
            $leg = Database::fetch('SELECT * FROM booking_legs WHERE booking_id = :b AND schedule_id = :s ORDER BY id LIMIT 1', ['b' => (int) $b['id'], 's' => $sid]);
            $to  = self::trip($sid);
            if ($leg === null || $to === null) {
                continue;   // moved again since
            }
            $pax   = Database::fetchAll('SELECT full_name, seat_no, is_primary FROM booking_passengers WHERE leg_id = :l ORDER BY is_primary DESC, id', ['l' => (int) $leg['id']]);
            $ts    = Boarding::pickupTs((string) $leg['travel_date'], (string) $leg['boarding_stop'], $leg['boarding_time'] !== null ? (string) $leg['boarding_time'] : null,
                (string) $to['dep'], (string) $to['route_dep'], (int) $to['slot'], (int) $to['route_id']);
            /* still the time agreed for the old bus: no ready-written message with a wrong hour, only the phone */
            $stale = $from !== null && $leg['boarding_time'] !== null
                && (string) (json_decode((string) $r['old_value'], true)['boarding_time'] ?? '') === (string) $leg['boarding_time']
                && ((int) $from['route_id'] !== (int) $to['route_id'] || substr((string) $from['dep'], 0, 5) !== substr((string) $to['dep'], 0, 5));
            $when  = $stale ? formatDate((string) $leg['travel_date'], 'D, j M') . ' · ⚠️ चढ्ने समय मिलाउनुहोस् · agree the pickup time'
                : ($ts > 0 ? date('D, j M H:i', $ts) : formatDate((string) $leg['travel_date'], 'D, j M'));
            $seats = Seats::displayLabels(array_map('strval', pluck($pax, 'seat_no')), (string) $to['coach'], (string) ($b['booking_mode'] ?: 'sharing'));
            $out[] = ['bookingId' => (int) $b['id'], 'pnr' => (string) $b['pnr'], 'status' => (string) $b['status'], 'name' => (string) ($pax[0]['full_name'] ?? ''),
                      'n' => count($pax), 'when' => $when, 'stop' => Boarding::stopDisplay((string) $leg['boarding_stop'])['name'], 'seats' => $seats, 'tel' => self::tel($b),
                      'links' => $stale ? null : TicketActions::changed($b, 'बस बदलियो 🔁 Your bus changed — पुरानो टिकट नचलाउनुहोस्',
                          (string) $leg['leg_type'] === 'return' ? '↩️ फर्किने बस: ' . $when . ' · सिट ' . $seats : ''),
                      'told' => Database::exists("SELECT 1 FROM message_logs WHERE booking_id = :b AND provider = 'manual' AND purpose IN ('ticket', 'ticket_update') AND created_at >= :c",
                          ['b' => (int) $b['id'], 'c' => (string) $r['created_at']])];
        }
        return $out;
    }

    /** Staff told this passenger by hand. A second tap writes nothing. @throws RuntimeException */
    private static function markTold(int $fromSid, int $bookingId): string
    {
        foreach (self::moved($fromSid) as $m) {
            if ($m['bookingId'] !== $bookingId) {
                continue;
            }
            $b = Database::fetch('SELECT * FROM bookings WHERE id = :i', ['i' => $bookingId]);
            if ($b === null || !TicketActions::mayHandle($b)) {
                break;
            }
            if (!$m['told']) {
                Notify::logOutbound((string) $b['contact_phone'], 'Bus change of ticket ' . $m['pnr'] . ' told by the office.', 'sent',
                    ['provider' => 'manual', 'bookingId' => $bookingId, 'purpose' => 'ticket_update']);
                Logger::audit('wa.handover', 'booking', $m['pnr'], null, ['to' => (string) $b['contact_phone']], 'bus change told by hand from the move card');
            }
            return $m['pnr'] . ' — खबर भयो · told';
        }
        throw new RuntimeException('यो टिकट खबर गर्ने सूचीमा छैन · This ticket is not on the list.');
    }

    /* ------------------------------------------------------------------
     *  The card's POSTs (admin/trip-dashboard.php)
     * ---------------------------------------------------------------- */

    /**
     * Answers move_pax and move_told; any other request = null and the page goes on as before.
     * ajax=1: JSON and the request ends here.
     *
     * @return array{0:string,1:string}|null flash
     */
    public static function handlePost(array $admin): ?array
    {
        $action = is_string($_POST['action'] ?? null) ? $_POST['action'] : '';
        if (($_SERVER['REQUEST_METHOD'] ?? 'GET') !== 'POST' || !in_array($action, ['move_pax', 'move_told'], true)) {
            return null;
        }
        $code = 200;
        $r    = null;
        try {
            if (!self::can()) {
                $code = 403;
                throw new RuntimeException('यो काम म्यानेजरले मात्र गर्न सक्छ · Only a manager can do this.');
            }
            if (!Security::verifyCsrf()) {
                $code = 419;
                throw new RuntimeException('पेज पुरानो भयो — फेरि खोल्नुहोस् · Session expired, open the page again.');
            }
            $from = (int) ($_POST['from'] ?? 0);
            if ($action === 'move_told') {
                $flash = ['ok', self::markTold($from, (int) ($_POST['booking_id'] ?? 0))];
            } else {
                $plan = [];
                foreach ((array) ($_POST['plan'] ?? []) as $legId => $seats) {
                    if (is_string($seats)) {
                        $plan[(int) $legId] = explode(',', $seats);
                    }
                }
                if ($plan === []) {
                    throw new RuntimeException('कम्तीमा एउटा टिकट छान्नुहोस् · Tick at least one ticket.');
                }
                $r = self::run($from, (int) ($_POST['to'] ?? 0), $plan, (int) $admin['id'], 'ट्रिप #' . $from . ' का सबै यात्रु सारिएको · Whole trip moved');
                $flash = self::said($r);
            }
        } catch (Throwable $e) {
            $flash = ['bad', $e->getMessage()];
        }
        if ($code !== 200) {
            http_response_code($code);
        }
        if ((string) ($_POST['ajax'] ?? '') !== '1') {
            return $flash;
        }
        header('Content-Type: application/json; charset=utf-8');
        header('Cache-Control: no-store');
        $stop = $code !== 200 || $r === null || $r['stop'] !== '';
        echo json_encode(['ok' => $flash[0] === 'ok', 'stop' => $stop, 'moved' => $r === null ? 0 : count($r['moved']) + count($r['already']),
            'message' => $r === null ? $flash[1] : ($r['stop'] !== '' ? $r['stop'] : self::whyNot($r))], JSON_UNESCAPED_UNICODE);
        exit;
    }

    /** "PNR — reason; ..." of the first five that stayed. */
    private static function whyNot(array $r): string
    {
        $out = [];
        foreach (array_slice($r['failed'], 0, 5, true) as $leg => $why) {
            $out[] = (string) Database::scalar('SELECT b.pnr FROM booking_legs l JOIN bookings b ON b.id = l.booking_id WHERE l.id = :l', ['l' => $leg], '#' . $leg) . ' — ' . $why;
        }
        return implode('; ', $out);
    }

    /** @return array{0:string,1:string} */
    private static function said(array $r): array
    {
        $done = count($r['moved']) + count($r['already']);
        $bits = [$done . ' टिकट सारियो · moved'];
        if ($r['failed'] !== []) {
            $bits[] = count($r['failed']) . ' सरेन: ' . self::whyNot($r);
        }
        if ($r['stop'] !== '') {
            $bits[] = $r['stop'];
        } elseif ($r['left'] > 0) {
            $bits[] = $r['left'] . ' बाँकी — फेरि थिच्नुहोस् · press again for the rest';
        }
        return [$r['failed'] !== [] || $r['stop'] !== '' ? 'bad' : ($r['left'] > 0 ? 'warn' : 'ok'), implode(' · ', $bits)];
    }
}
