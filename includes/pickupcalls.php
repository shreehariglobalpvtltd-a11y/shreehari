<?php
/**
 * includes/pickupcalls.php - "३० मिनेट अगाडि यात्रुलाई फोन · Call pickup passengers 30 min before".
 *
 * journey1 (owner 30 Nov 2026, map plan #56a, next to #7 bus-near and #56 missed-pickup): about
 * pickup_call_minutes before the bus reaches a pickup town, the person who looks after those
 * passengers gets ONE loud ring (AlertBus event 'pickup_call'; an office-fallback list rings
 * 'pickup_call_office' instead, so the office is not rung for lists an agent / desk owns) and a call list on
 * admin/pickup-calls.php?t=<task>: name, seats, Call, WhatsApp, and the marks
 * ✅ Coming / 📵 No answer / ❌ Not coming / ☎️ Wrong number.
 *
 * WHO CALLS WHOM (one task per bus departure + pickup town + owner, owner_key):
 *   a. 'a:<id>'   an active AGENT who sold the booking (bookings.sold_by_admin_id) - own bookings only;
 *   b. 'd:<DESK>' a counter desk whose town (counter_locations.default_from) IS the pickup town and
 *                 that has an active counter login - every remaining booking of that stop;
 *   c. 'office'   everything nobody covers (pickup_call_office_fallback_on).
 * A booking is in at most one task of a stop; a booking sold after the ring joins its owner's task
 * and rings again (a new src_key).
 *
 * HOW MANY MINUTES (REALISTIC ONLY - every figure says where it came from):
 *   'gps'        a FRESH live fix of THIS coach (EtaAlerts::fixForTrip: the crew's own phone first),
 *                on this route, the stop ahead of it (EtaAlerts::stopEtas), and that answer within
 *                SCHEDULE_SLACK_H of the stop's timetable time (the return-coach rule of EtaAlerts);
 *   'timetable'  otherwise: Boarding::pickupTs() + schedules.delay_minutes - always shown and sent as
 *                "तालिका अनुसार · by timetable", never as a live estimate.
 * A task is raised when 3 <= minutes <= pickup_call_minutes. Closer than 3 minutes the bus is in
 * sight; a stop the live coach has already passed gets no task and closes its open ones.
 *
 * CLOSE: every booking marked (any mark except 'called') or boarded, nothing left to call, the live
 * coach passed the stop, or PASS_GRACE_MIN after the expected time. Closing also ends the ring
 * (alert_events.ring_until = now).
 *
 * PRIVACY: phone numbers never go into an alert title / body / push (AlertBus::scrub as a second
 * net) - only onto the page and the API, behind pickups.call and the scope below.
 * SCOPE (scope()): an agent sees and marks only their own tasks AND only bookings they sold; a
 * counter only its own desk's tasks; the office (any other role holding pickups.call) everything.
 *
 * PASSENGER: on the timetable basis only, with pickup_call_pax_push_on, the passenger's subscribed
 * phones get one web push "about N min, by the timetable" (free; tag shg-bus_near-<pnr>, so a later
 * live bus-near push replaces it - #8 one updating notification). On the GPS basis the passenger is
 * left to EtaAlerts' bus_near (eta_alert_on), so nobody is told twice.
 *
 * ESCALATION (ops2, owner 30 Nov): an agent's or a desk's list that nobody touched - not one mark, not
 * even 📞 - pickup_call_escalate_min minutes after it rang, with passengers still to call and the bus
 * not yet at the stop, rings the OFFICE once ('pickup_call_office', "escalated"; escalate()).
 *
 * Settings: pickup_call_on (1), pickup_call_minutes (30), pickup_call_office_fallback_on (1),
 * pickup_call_pax_push_on (1), pickup_call_include_pending (1), pickup_call_escalate_on (1),
 * pickup_call_escalate_min (10; database/upgrade-2026-11-30-ops2-hofix.sql).
 * Tables: database/upgrade-2026-11-30-journey1-pickup-calls.sql. Cron: cron/pickup-calls.php (3 min).
 */
declare(strict_types=1);

if (!defined('SHG_APP')) {
    http_response_code(403);
    exit('Forbidden');
}

require_once __DIR__ . '/boarding.php';
require_once __DIR__ . '/etaalerts.php';
require_once __DIR__ . '/tripevents.php';
require_once __DIR__ . '/counterdesk.php';
require_once __DIR__ . '/alertbus.php';

final class PickupCalls
{
    /** Every mark the list can store. 'called' = the 📞 button was tapped (not an answer yet). */
    public const STATUSES = ['called', 'no_answer', 'coming', 'not_coming', 'wrong_number'];

    /** Marks that finish a booking for the task (the ring stops once every booking has one). */
    public const DONE = ['no_answer', 'coming', 'not_coming', 'wrong_number'];

    /** The four answer buttons: status => [icon, Nepali, English]. */
    public const MARKS = [
        'coming'       => ['✅', 'आउँदैछ', 'Coming'],
        'no_answer'    => ['📵', 'उठाएन', 'No answer'],
        'not_coming'   => ['❌', 'आउँदैन', 'Not coming'],
        'wrong_number' => ['☎️', 'गलत नम्बर', 'Wrong number'],
    ];

    /** Closer than this the bus is in sight - nothing new is raised (EtaAlerts::MIN_ETA_MIN). */
    public const MIN_ETA_MIN = 3;

    /** A task still open this long after its expected time is closed ('time'). */
    public const PASS_GRACE_MIN = 60;

    /** journey1 review: a stop is "passed" by GPS only when it is this many km behind the coach. */
    public const PASSED_KM = 1.5;

    /** Legs whose timetable pickup is within this many hours of now are looked at. */
    public const SCAN_H = 6;

    /** Test seam: fn(int $scheduleId, int $routeId, int $now): array{0: ?array fix, 1: ?int age sec}. */
    public static $fixFn = null;

    /** Test seam: fn(int $bookingId, array $payload, int $ttl): array{sent:int} - the passenger push. */
    public static $pusher = null;

    private static ?bool $ready = null;

    /** @var array<int, ?array<string,mixed>> */
    private static array $admins = [];

    /** @var ?list<array{code:string, town:string}> */
    private static ?array $desks = null;

    /** @var ?array<string, true> */
    private static ?array $staffed = null;

    /** ops2: navCount() per admin id for this request (the menu is built several times a page). @var array<int, ?int> */
    private static array $navCounts = [];

    /* =================================================================
     *  Switches
     * ================================================================= */

    public static function flush(): void
    {
        self::$ready     = null;
        self::$admins    = [];
        self::$desks     = null;
        self::$staffed   = null;
        self::$navCounts = [];
    }

    /** Both tables exist (the migration has run). */
    public static function ready(): bool
    {
        if (self::$ready === null) {
            try {
                Database::query('SELECT 1 FROM pickup_call_tasks t, pickup_call_marks m LIMIT 0');
                self::$ready = true;
            } catch (Throwable $e) {
                self::$ready = false;
            }
        }
        return self::$ready;
    }

    public static function enabled(): bool
    {
        try {
            return Settings::getBool('pickup_call_on', true) && self::ready();
        } catch (Throwable $e) {
            return false;
        }
    }

    public static function windowMinutes(): int
    {
        return max(5, min(120, Settings::getInt('pickup_call_minutes', 30)));
    }

    /** How a basis reads to a person - never a bare number. */
    public static function basisLabel(string $basis): string
    {
        return $basis === 'gps' ? '📡 GPS (लाइभ · live)' : '🕒 तालिका अनुसार · by timetable';
    }

    /** "about 25", never a false-precise 23 (EtaAlerts' rule); at least 5. */
    public static function said(int $minutes): int
    {
        return max(5, (int) (ceil($minutes / 5) * 5));
    }

    /* =================================================================
     *  The run (cron/pickup-calls.php, every 3 minutes)
     * ================================================================= */

    /** @return array<string,mixed> one JSON-able line for cron_done() */
    public static function run(?int $now = null): array
    {
        $now = $now ?? time();
        $out = ['stops' => 0, 'created' => 0, 'extended' => 0, 'rang' => 0, 'closed' => 0, 'pushed' => 0, 'gps' => 0, 'timetable' => 0, 'escalated' => 0];
        if (!self::ready()) {
            return $out + ['skipped' => 'tables missing - run database/upgrade-2026-11-30-journey1-pickup-calls.sql'];
        }
        if (!Settings::getBool('pickup_call_on', true)) {
            return $out + ['skipped' => 'pickup_call_on = 0'];
        }
        $window = self::windowMinutes();

        foreach (self::dueGroups($now) as $sid => $g) {
            $gps = self::gpsFor($g['trip'], $now);
            foreach ($g['stops'] as $key => $st) {
                $out['stops']++;
                [$min, $basis, $passed, $gpsName] = self::minutesTo((string) $key, $st, $gps, $now);
                $tasks = self::tasksAt((int) $sid, (string) $key);

                /* every open task of this stop shows the newest minutes and where they came from */
                foreach ($tasks as $t) {
                    if ($t['closed_at'] === null) {
                        Database::update('pickup_call_tasks', [
                            'due_at' => date('Y-m-d H:i:s', $now + $min * 60), 'tt_at' => date('Y-m-d H:i:s', $st['tt']),
                            'basis' => $basis, 'eta_min' => max(-32000, min(32000, $min)),
                            'fix_age_sec' => $basis === 'gps' ? $gps['age'] : null,
                            'updated_at' => date('Y-m-d H:i:s', $now),
                        ], 'id = :i', ['i' => (int) $t['id']]);
                    }
                }
                if ($passed) {
                    foreach ($tasks as $t) {
                        if ($t['closed_at'] === null && self::close((int) $t['id'], 'passed', $now)) {
                            $out['closed']++;
                        }
                    }
                    continue;
                }
                if ($min < self::MIN_ETA_MIN || $min > $window) {
                    continue;
                }
                $out[$basis]++;
                $name = $gpsName ?? $st['name'];
                $r = self::assign((int) $sid, (string) $key, $name, $g['trip'], $st, $tasks, $min, $basis, $gps, $now);
                foreach ($r as $k => $v) {
                    $out[$k] += $v;
                }
            }
        }
        $out['closed'] += self::closeFinished($now);
        $out['escalated'] = self::escalate($now);   // ops2: after the minutes moved on and the finished lists closed
        return $out;
    }

    /**
     * The legs whose pickup (timetable + delay) is within SCAN_H hours of now, grouped
     * schedule -> pickup town.
     *
     * @return array<int, array{trip: array<string,mixed>, stops: array<string, array{name:string, tt:int, rows: list<array<string,mixed>>}>}>
     */
    private static function dueGroups(int $now): array
    {
        $statuses = "'confirmed'";
        $pendingSql = '';
        if (Settings::getBool('pickup_call_include_pending', true)) {
            $statuses .= ",'pending'";
            $pendingSql = " AND (b.status <> 'pending' OR b.expires_at IS NULL OR b.expires_at > :nowdt)";
        }
        $params = ['a' => date('Y-m-d', $now - 86400), 'b' => date('Y-m-d', $now + 86400)];
        if ($pendingSql !== '') {
            $params['nowdt'] = date('Y-m-d H:i:s', $now);
        }
        $rows = Database::fetchAll(
            "SELECT b.id AS booking_id, b.pnr, b.status, b.contact_phone, b.contact_country_code, b.sold_by_admin_id, b.counter_code,
                    bl.id AS leg_id, bl.schedule_id, bl.travel_date, bl.boarding_stop, bl.boarding_time,
                    s.route_id, s.slot, s.delay_minutes, s.bus_id,
                    COALESCE(s.dep_time_override, r.dep_time) AS dep_time, r.dep_time AS route_dep_time, r.from_city, r.to_city,
                    (SELECT COUNT(*) FROM booking_passengers bp WHERE bp.leg_id = bl.id AND bp.boarded_at IS NOT NULL) AS boarded_n
               FROM booking_legs bl
               JOIN bookings  b ON b.id = bl.booking_id
               JOIN schedules s ON s.id = bl.schedule_id
               JOIN routes    r ON r.id = s.route_id
              WHERE s.status IN ('scheduled','departed')
                AND bl.travel_date BETWEEN :a AND :b
                AND b.status IN ({$statuses}){$pendingSql}
              ORDER BY bl.schedule_id, b.id",
            $params
        );
        $out = [];
        foreach ($rows as $r) {
            $label = (string) ($r['boarding_stop'] ?? '');
            $key   = mb_substr(Boarding::townKey($label), 0, 60);
            if ($key === '') {
                continue;
            }
            $pick = Boarding::pickupTs((string) $r['travel_date'], $label,
                $r['boarding_time'] !== null ? (string) $r['boarding_time'] : null, (string) ($r['dep_time'] ?? ''),
                (string) ($r['route_dep_time'] ?? ''), (int) ($r['slot'] ?? 1), (int) $r['route_id']);
            if ($pick <= 0) {
                continue;
            }
            $tt = $pick + (int) ($r['delay_minutes'] ?? 0) * 60;
            if (abs($tt - $now) > self::SCAN_H * 3600) {
                continue;
            }
            $sid = (int) $r['schedule_id'];
            $out[$sid] ??= ['trip' => [
                'id' => $sid, 'route_id' => (int) $r['route_id'], 'travel_date' => (string) $r['travel_date'],
                'bus_id' => (int) ($r['bus_id'] ?? 0), 'from_city' => (string) $r['from_city'], 'to_city' => (string) $r['to_city'],
            ], 'stops' => []];
            if (!isset($out[$sid]['stops'][$key])) {
                $name = TripEvents::stopShort($label);
                $out[$sid]['stops'][$key] = ['name' => $name !== '' ? $name : $label, 'tt' => $tt, 'rows' => []];
            }
            $out[$sid]['stops'][$key]['tt'] = min($out[$sid]['stops'][$key]['tt'], $tt);   // the earliest: call early, never late
            $out[$sid]['stops'][$key]['rows'][] = $r;
        }
        return $out;
    }

    /**
     * This coach's live answer, or null when there is none worth saying: no fix, a stale fix,
     * or a fix that is not on this route.
     *
     * @return ?array{etas: array<string, array{name:string, eta:int, km:float}>, keys: array<string,true>, behind: array<string,true>, age: ?int}
     */
    private static function gpsFor(array $trip, int $now): ?array
    {
        try {
            if (self::$fixFn !== null) {
                [$fix, $age] = (self::$fixFn)((int) $trip['id'], (int) $trip['route_id'], $now);
            } else {
                $r = EtaAlerts::fixForTrip((int) $trip['id'], (int) $trip['route_id'], $now);
                $fix = $r[0];
                $age = $r[2];
            }
            if (!is_array($fix) || ($age !== null && $age > EtaAlerts::FIX_MAX_AGE_SEC)) {
                return null;
            }
            $geo = EtaAlerts::routeLine((int) $trip['route_id']);
            $pos = EtaAlerts::locate($geo, (float) $fix['lat'], (float) $fix['lng']);
            if ($pos === null || $pos['off'] > EtaAlerts::OFF_ROUTE_KM) {
                return null;
            }
            $keys   = [];
            $behind = [];
            foreach ($geo['line'] as $s) {
                if ($s['type'] === 'boarding') {
                    $k = mb_substr(Boarding::townKey((string) $s['name']), 0, 60);
                    $keys[$k] = true;
                    /* journey1 review (30 Nov): "passed" only when the stop is clearly BEHIND the coach. A coach
                       parked at its first stop before departure (or waiting at a stop) is within ~0.5 km of it,
                       so stopEtas() leaves the stop out - that is NOT passed: the timetable answers instead. */
                    if ((float) $s['km'] < (float) $pos['km'] - self::PASSED_KM) {
                        $behind[$k] = true;
                    }
                }
            }
            $etas = [];
            foreach (EtaAlerts::stopEtas((int) $trip['route_id'], $fix, $now) as $k => $v) {
                $etas[mb_substr((string) $k, 0, 60)] = $v;
            }
            return ['etas' => $etas, 'keys' => $keys, 'behind' => $behind, 'age' => $age !== null ? (int) $age : null];
        } catch (Throwable $e) {
            return null;   // better the timetable, labelled, than a guess
        }
    }

    /**
     * Minutes from now to this stop and where they came from.
     *
     * @param array{name:string, tt:int} $st
     * @return array{0: int, 1: string, 2: bool, 3: ?string}  [minutes, 'gps'|'timetable', passed, GPS stop name]
     */
    private static function minutesTo(string $key, array $st, ?array $gps, int $now): array
    {
        $ttMin = (int) floor(($st['tt'] - $now) / 60);
        if ($gps !== null && isset($gps['keys'][$key])) {
            if (isset($gps['etas'][$key])) {
                $eta = (int) $gps['etas'][$key]['eta'];
                /* the return-coach rule: a live answer far from this trip's timetable is not this stop's */
                if (abs($st['tt'] - ($now + $eta * 60)) <= EtaAlerts::SCHEDULE_SLACK_H * 3600) {
                    return [$eta, 'gps', false, (string) $gps['etas'][$key]['name']];
                }
            } elseif (isset($gps['behind'][$key]) && $ttMin <= EtaAlerts::SCHEDULE_SLACK_H * 60) {
                /* the stop is on the line and clearly behind the coach: passed. At / beside the stop
                   (parked before departure, waiting): not passed - fall through to the timetable. */
                return [0, 'gps', true, null];
            }
        }
        return [$ttMin, 'timetable', $ttMin < -self::PASS_GRACE_MIN, null];
    }

    /** @return list<array<string,mixed>> */
    private static function tasksAt(int $scheduleId, string $key): array
    {
        return Database::fetchAll('SELECT * FROM pickup_call_tasks WHERE schedule_id = :s AND stop_key = :k ORDER BY id',
            ['s' => $scheduleId, 'k' => $key]);
    }

    /** @return list<int> */
    public static function ids(array $task): array
    {
        $j = json_decode((string) ($task['booking_ids'] ?? '[]'), true);
        return is_array($j) ? array_values(array_unique(array_filter(array_map('intval', $j), static fn(int $i): bool => $i > 0))) : [];
    }

    /**
     * Put this stop's not-yet-covered bookings into their owners' tasks, ring, and tell the
     * passengers (timetable basis only).
     *
     * @param list<array<string,mixed>> $tasks
     * @return array{created:int, extended:int, rang:int, pushed:int}
     */
    private static function assign(int $sid, string $key, string $name, array $trip, array $st, array $tasks, int $min, string $basis, ?array $gps, int $now): array
    {
        $res   = ['created' => 0, 'extended' => 0, 'rang' => 0, 'pushed' => 0];
        $taken = [];
        $byOwner = [];
        foreach ($tasks as $t) {
            $byOwner[(string) $t['owner_key']] = $t;
            foreach (self::ids($t) as $bid) {
                $taken[$bid] = true;
            }
        }
        $new = [];
        foreach ($st['rows'] as $r) {
            $bid = (int) $r['booking_id'];
            if (isset($taken[$bid]) || (int) $r['boarded_n'] > 0
                || TripEvents::callable((string) ($r['contact_phone'] ?? ''), (string) ($r['contact_country_code'] ?? '')) === '') {
                continue;
            }
            [$owner, $assignee, $desk] = self::ownerFor($r, $key);
            if ($owner === '') {
                continue;
            }
            $taken[$bid] = true;
            $new[$owner] ??= ['assignee' => $assignee, 'desk' => $desk, 'ids' => []];
            $new[$owner]['ids'][] = $bid;
        }
        $stamp = date('Y-m-d H:i:s', $now);
        foreach ($new as $owner => $n) {
            $task = $byOwner[$owner] ?? null;
            if ($task === null) {
                $tid = Database::insertIgnore('pickup_call_tasks', [
                    'schedule_id' => $sid, 'route_id' => (int) $trip['route_id'], 'travel_date' => (string) $trip['travel_date'],
                    'stop_key' => $key, 'stop_name' => mb_substr($name, 0, 191), 'owner_key' => mb_substr((string) $owner, 0, 40),
                    'assignee_admin_id' => $n['assignee'], 'desk_code' => $n['desk'],
                    'booking_ids' => json_encode($n['ids']), 'due_at' => date('Y-m-d H:i:s', $now + $min * 60),
                    'tt_at' => date('Y-m-d H:i:s', $st['tt']), 'basis' => $basis, 'eta_min' => $min,
                    'fix_age_sec' => $basis === 'gps' ? $gps['age'] : null,
                    'created_at' => $stamp, 'updated_at' => $stamp,
                ]);
                if ($tid <= 0) {
                    continue;   // another run made it a moment ago; it takes these bookings next time
                }
                $res['created']++;
                $ids = $n['ids'];
            } else {
                $tid = (int) $task['id'];
                $ids = array_values(array_unique(array_merge(self::ids($task), $n['ids'])));
                Database::update('pickup_call_tasks', ['booking_ids' => json_encode($ids), 'closed_at' => null, 'close_reason' => null,
                    'updated_at' => $stamp], 'id = :i', ['i' => $tid]);
                $res['extended']++;
            }
            $task = Database::fetch('SELECT * FROM pickup_call_tasks WHERE id = :i', ['i' => $tid]);
            if ($task === null) {
                continue;
            }
            if (self::ring($task, $trip, count($ids), $now) > 0) {
                $res['rang']++;
            }
            if ($basis === 'timetable') {
                $res['pushed'] += self::pushPax($task, $n['ids'], $min, $now);
            }
        }
        return $res;
    }

    /**
     * Whose job is this booking? [owner_key, assignee admin id|null, desk code|null]; '' = nobody.
     *
     * @return array{0: string, 1: ?int, 2: ?string}
     */
    private static function ownerFor(array $r, string $stopKey): array
    {
        $seller = (int) ($r['sold_by_admin_id'] ?? 0);
        if ($seller > 0) {
            $a = self::admin($seller);
            if ($a !== null && (string) $a['role'] === 'agent' && (int) $a['is_active'] === 1) {
                return ['a:' . $seller, $seller, null];
            }
        }
        $desks = [];
        foreach (self::desks() as $d) {
            if ($d['town'] === $stopKey && isset(self::staffed()[strtoupper($d['code'])])) {
                $desks[] = $d['code'];
            }
        }
        if ($desks !== []) {
            $own  = strtoupper(trim((string) ($r['counter_code'] ?? '')));
            $pick = $desks[0];
            foreach ($desks as $c) {
                if (strtoupper($c) === $own) {
                    $pick = $c;
                    break;
                }
            }
            return ['d:' . strtoupper($pick), null, strtoupper($pick)];
        }
        if (Settings::getBool('pickup_call_office_fallback_on', true)) {
            return ['office', null, null];
        }
        return ['', null, null];
    }

    /** @return ?array<string,mixed> id, role, is_active, full_name, username */
    private static function admin(int $id): ?array
    {
        if (!array_key_exists($id, self::$admins)) {
            self::$admins[$id] = Database::fetch('SELECT id, role, is_active, full_name, username FROM admins WHERE id = :i', ['i' => $id]);
        }
        return self::$admins[$id];
    }

    /** Active desks with a home town. @return list<array{code:string, town:string}> */
    private static function desks(): array
    {
        if (self::$desks === null) {
            self::$desks = [];
            try {
                foreach (Database::fetchAll("SELECT code, default_from FROM counter_locations
                                              WHERE is_active = 1 AND default_from IS NOT NULL AND default_from <> ''
                                              ORDER BY sort_order, id") as $d) {
                    $town = mb_substr(Boarding::townKey((string) $d['default_from']), 0, 60);
                    if ($town !== '') {
                        self::$desks[] = ['code' => (string) $d['code'], 'town' => $town];
                    }
                }
            } catch (Throwable $e) {
                self::$desks = [];
            }
        }
        return self::$desks;
    }

    /** Desk codes with at least one active counter login (nobody would hear a desk nobody sits at). @return array<string,true> */
    private static function staffed(): array
    {
        if (self::$staffed === null) {
            self::$staffed = [];
            try {
                foreach (Database::fetchAll("SELECT DISTINCT p.counter_code FROM admin_profiles p JOIN admins a ON a.id = p.admin_id
                                              WHERE a.role = 'counter' AND a.is_active = 1 AND p.counter_code IS NOT NULL AND p.counter_code <> ''") as $p) {
                    self::$staffed[strtoupper(trim((string) $p['counter_code']))] = true;
                }
            } catch (Throwable $e) {
                self::$staffed = [];
            }
        }
        return self::$staffed;
    }

    /** "GJ 05 AB 1234 · Surat → Rupaidiha" (no phone numbers). */
    public static function busLabel(int $busId, string $from = '', string $to = ''): string
    {
        $bus = '';
        if ($busId > 0) {
            $b = Database::fetch('SELECT bus_number, bus_name FROM buses WHERE id = :i', ['i' => $busId]);
            if ($b !== null) {
                $bus = trim((string) ($b['bus_number'] ?? '')) !== '' ? (string) $b['bus_number'] : (string) ($b['bus_name'] ?? '');
            }
        }
        $route = trim($from . ($from !== '' && $to !== '' ? ' → ' : '') . $to);
        return trim('🚌 ' . $bus . ($bus !== '' && $route !== '' ? ' · ' : '') . $route);
    }

    /** One ring for this task (a new src_key per passenger count, so a late sale rings again). */
    private static function ring(array $task, array $trip, int $count, int $now): int
    {
        $basis = (string) $task['basis'];
        $min   = (int) $task['eta_min'];
        $tail  = $basis === 'gps' ? 'GPS' : 'तालिका अनुसार · by timetable';
        $title = '📞 ' . $task['stop_name'] . ' · ' . $count . ' यात्रु · ~' . self::said($min) . ' मिनेट (' . $tail . ')';
        $body  = 'यात्रुलाई अहिले फोन गर्नुहोस् · Call the passengers now. '
               . self::busLabel((int) $trip['bus_id'], (string) $trip['from_city'], (string) $trip['to_city'])
               . ($basis === 'gps'
                    ? ' · GPS' . ($task['fix_age_sec'] !== null ? ' ' . max(0, intdiv((int) $task['fix_age_sec'], 60)) . ' मिनेट अघि · min ago' : '')
                    : ' · समय तालिका अनुसारको अनुमान, बस ढिलो हुन सक्छ · timetable estimate, the bus can be late');
        /* journey1 review: an office-fallback list rings the office event; an agent's / desk's list rings
           only its owner (and the owner of the company, who hears everything) */
        $event = (string) $task['owner_key'] === 'office' && isset(AlertBus::EVENTS['pickup_call_office']) ? 'pickup_call_office' : 'pickup_call';
        $id = AlertBus::raise($event, [
            'title' => $title,
            'body'  => $body,
            'link'  => '/admin/pickup-calls.php?t=' . (int) $task['id'],
            'icon'  => '📞',
            'actor' => $task['assignee_admin_id'] !== null ? (int) $task['assignee_admin_id'] : null,
            'desk'  => (string) ($task['desk_code'] ?? ''),
            'at'    => $now,
        ], 'pcall:' . (int) $task['id'] . ':' . $count, $now);
        if ($id > 0) {
            Database::update('pickup_call_tasks', ['alert_id' => $id], 'id = :i', ['i' => (int) $task['id']]);
        }
        return $id;
    }

    /**
     * The passenger's own phones (web push subscribers only, free): "about N min, by the
     * timetable". Once per booking and task (claimed before the send).
     *
     * @param list<int> $ids
     */
    private static function pushPax(array $task, array $ids, int $min, int $now): int
    {
        if (!Settings::getBool('pickup_call_pax_push_on', true) || (string) $task['basis'] !== 'timetable') {
            return 0;
        }
        $sent  = 0;
        $stamp = date('Y-m-d H:i:s', $now);
        $said  = self::said($min);
        foreach ($ids as $bid) {
            $claimed = Database::insertIgnore('pickup_call_marks', ['task_id' => (int) $task['id'], 'booking_id' => $bid, 'pax_notified_at' => $stamp]) > 0
                || Database::run('UPDATE pickup_call_marks SET pax_notified_at = :n WHERE task_id = :t AND booking_id = :b AND pax_notified_at IS NULL',
                    ['n' => $stamp, 't' => (int) $task['id'], 'b' => $bid]) > 0;
            if (!$claimed) {
                continue;
            }
            $pnr = (string) Database::scalar('SELECT pnr FROM bookings WHERE id = :b', ['b' => $bid], '');
            $payload = self::paxPayload((string) $task['stop_name'], $said, $pnr);
            try {
                if (self::$pusher !== null) {
                    $r = (self::$pusher)($bid, $payload, max(300, $min * 60));
                } else {
                    require_once __DIR__ . '/webpush.php';
                    $r = WebPush::sendToBooking($bid, $payload, 'pickup_call', max(300, $min * 60));
                }
                if ((int) ($r['sent'] ?? 0) > 0) {
                    $sent++;
                }
            } catch (Throwable $e) {
                // the push is a courtesy; the staff call is the real message
            }
        }
        return $sent;
    }

    /** The passenger's push: honest about being a timetable estimate. No phone numbers. */
    public static function paxPayload(string $stop, int $said, string $pnr): array
    {
        $ne   = strtr((string) $said, ['0' => '०', '1' => '१', '2' => '२', '3' => '३', '4' => '४', '5' => '५', '6' => '६', '7' => '७', '8' => '८', '9' => '९']);
        $stop = trim($stop) !== '' ? trim($stop) : 'तपाईंको स्टप · your stop';
        return [
            'title' => mb_substr('🚌 बस करिब ' . $ne . ' मिनेटमा ' . $stop . ' · Bus in about ' . $said . ' min (तालिका अनुसार · by timetable)', 0, 120),
            'body'  => mb_substr('कृपया तयार भएर बस्नुहोस्। यो समय तालिका अनुसारको अनुमान हो, बस ढिलो हुन सक्छ। · Please be ready. '
                     . 'This is a timetable estimate; the bus can be late. ' . $pnr, 0, 400),
            'url'   => rtrim((string) (defined('APP_URL') ? APP_URL : ''), '/') . '/#/ticket/' . rawurlencode($pnr),
            'tag'   => 'shg-bus_near-' . strtolower($pnr),
            'lang'  => 'ne',
        ];
    }

    /* =================================================================
     *  Closing
     * ================================================================= */

    /** Close one task and stop its ring(s). True when it was open. */
    public static function close(int $taskId, string $reason, ?int $now = null): bool
    {
        $now   = $now ?? time();
        $stamp = date('Y-m-d H:i:s', $now);
        $n = Database::run('UPDATE pickup_call_tasks SET closed_at = :n, close_reason = :r WHERE id = :i AND closed_at IS NULL',
            ['n' => $stamp, 'r' => mb_substr($reason, 0, 20), 'i' => $taskId]);
        if ($n > 0 && AlertBus::ready()) {
            Database::run("UPDATE alert_events SET ring_until = :n
                            WHERE event IN ('pickup_call', 'pickup_call_office') AND src_key LIKE :k AND ring_until > :n2",
                ['n' => $stamp, 'n2' => $stamp, 'k' => 'pcall:' . $taskId . ':%']);
            /* pro1 (24 Dec 2026): the calls were made - that answers the ring. It was left unseen, so the log said "nobody
               tapped Seen" about lists the office had finished. A list closed by the clock stays unseen, as it should. */
            if (in_array($reason, ['done', 'empty'], true)) {
                Database::run("UPDATE alert_events SET acked_at = :n, ack_via = 'calls'
                                WHERE event IN ('pickup_call', 'pickup_call_office') AND src_key LIKE :k AND acked_at IS NULL",
                    ['n' => $stamp, 'k' => 'pcall:' . $taskId . ':%']);
            }
        }
        return $n > 0;
    }

    /**
     * Where each booking of a task stands: still to call, or finished (marked / boarded / gone).
     *
     * @return array{live:int, done:int, left:int}
     */
    public static function progress(array $task): array
    {
        $ids = self::ids($task);
        if ($ids === []) {
            return ['live' => 0, 'done' => 0, 'left' => 0];
        }
        $in = implode(',', $ids);   // ints only
        $rows = Database::fetchAll(
            "SELECT b.id, b.status,
                    (SELECT COUNT(*) FROM booking_passengers bp JOIN booking_legs bl ON bl.id = bp.leg_id
                      WHERE bl.booking_id = b.id AND bl.schedule_id = :s AND bp.boarded_at IS NOT NULL) AS boarded_n,
                    (SELECT m.status FROM pickup_call_marks m WHERE m.task_id = :t AND m.booking_id = b.id) AS mark
               FROM bookings b WHERE b.id IN ({$in})",
            ['s' => (int) $task['schedule_id'], 't' => (int) $task['id']]
        );
        $live = 0;
        $done = 0;
        foreach ($rows as $r) {
            if (!in_array((string) $r['status'], ['confirmed', 'pending'], true)) {
                continue;   // cancelled / expired: nobody to call
            }
            $live++;
            if ((int) $r['boarded_n'] > 0 || in_array((string) ($r['mark'] ?? ''), self::DONE, true)) {
                $done++;
            }
        }
        return ['live' => $live, 'done' => $done, 'left' => $live - $done];
    }

    /** Close a task whose bookings are all answered / boarded / gone. True when it closed now. */
    public static function closeIfDone(array $task, ?int $now = null): bool
    {
        if ($task['closed_at'] !== null) {
            return false;
        }
        $p = self::progress($task);
        if ($p['left'] > 0) {
            return false;
        }
        return self::close((int) $task['id'], $p['live'] === 0 ? 'empty' : 'done', $now);
    }

    /** Every open task: finished ones and ones long past their time are closed. */
    public static function closeFinished(?int $now = null): int
    {
        $now = $now ?? time();
        $n = 0;
        foreach (Database::fetchAll('SELECT * FROM pickup_call_tasks WHERE closed_at IS NULL ORDER BY id LIMIT 500') as $t) {
            if (self::closeIfDone($t, $now)) {
                $n++;
            } elseif (strtotime((string) $t['due_at']) < $now - self::PASS_GRACE_MIN * 60 && self::close((int) $t['id'], 'time', $now)) {
                $n++;
            }
        }
        return $n;
    }

    /* =================================================================
     *  ops2 (owner 30 Nov): a list nobody touched rings the office
     * ================================================================= */

    /** pickup_call_escalate_on (default on; database/upgrade-2026-11-30-ops2-hofix.sql seeds it). */
    public static function escalateOn(): bool
    {
        try {
            return Settings::getBool('pickup_call_escalate_on', true);
        } catch (Throwable $e) {
            return false;
        }
    }

    /** Minutes an agent's / desk's list may sit without one mark before the office is rung (3-60, default 10). */
    public static function escalateMinutes(): int
    {
        return max(3, min(60, Settings::getInt('pickup_call_escalate_min', 10)));
    }

    /** The escalation ring's src_key: matches close()'s 'pcall:<id>:%', so closing the list stops it too. */
    public static function escalateKey(int $taskId): string
    {
        return 'pcall:' . $taskId . ':esc';
    }

    /**
     * Ring the OFFICE once for every agent's / desk's open list that has had NO mark at all (not even
     * 📞 "called") for pickup_call_escalate_min minutes since it rang, still has passengers to call, and
     * whose bus is not yet at the stop (due_at - the newest GPS or timetable minutes run() wrote - is
     * still ahead). AlertBus 'pickup_call_office' (LOUD: through quiet hours; manager / operations /
     * support / the owner), src_key escalateKey() - UNIQUE in alert_events, so once per list.
     * REALISTIC: the words say how long the list sat and where the minutes come from; no phone number.
     *
     * @return int lists escalated now
     */
    public static function escalate(?int $now = null): int
    {
        $now = $now ?? time();
        if (!self::ready() || !self::escalateOn() || !AlertBus::on() || !isset(AlertBus::EVENTS['pickup_call_office'])) {
            return 0;
        }
        $wait = self::escalateMinutes();
        $rows = Database::fetchAll(
            "SELECT t.* FROM pickup_call_tasks t
              WHERE t.closed_at IS NULL AND t.owner_key <> 'office'
                AND t.created_at <= :old AND t.due_at > :now
                AND NOT EXISTS (SELECT 1 FROM pickup_call_marks m WHERE m.task_id = t.id AND m.status IS NOT NULL)
              ORDER BY t.due_at, t.id LIMIT 100",
            ['old' => date('Y-m-d H:i:s', $now - $wait * 60), 'now' => date('Y-m-d H:i:s', $now)]
        );
        $n = 0;
        foreach ($rows as $t) {
            $tid = (int) $t['id'];
            $key = self::escalateKey($tid);
            if (Database::exists('SELECT 1 FROM alert_events WHERE src_key = :k', ['k' => $key])) {
                continue;   // this list already rang the office
            }
            $left = self::progress($t)['left'];
            if ($left <= 0) {
                continue;   // everyone boarded / cancelled: nobody left to call
            }
            [$whoNe, $whoEn] = self::ownerWords($t);
            $sat   = max($wait, (int) floor(($now - (int) strtotime((string) $t['created_at'])) / 60));
            $min   = max(0, (int) floor(((int) strtotime((string) $t['due_at']) - $now) / 60));
            $gps   = (string) $t['basis'] === 'gps';
            $s     = Database::fetch('SELECT s.bus_id, r.from_city, r.to_city FROM schedules s JOIN routes r ON r.id = s.route_id WHERE s.id = :i',
                ['i' => (int) $t['schedule_id']]);
            $title = '⚠️ जवाफ आएन · Escalated: ' . $t['stop_name'] . ' · ' . $left . ' यात्रु · ~' . self::said($min) . ' मिनेट ('
                   . ($gps ? 'GPS' : 'तालिका अनुसार · by timetable') . ')';
            $body  = $whoNe . 'ले ' . $sat . ' मिनेटसम्म कसैलाई फोन गरेको चिनो छैन — अफिसले यात्रुलाई फोन गर्नुहोस्। · '
                   . 'No one on the list of ' . $whoEn . ' was marked for ' . $sat . ' min - office, please call the passengers. '
                   . ($s !== null ? self::busLabel((int) ($s['bus_id'] ?? 0), (string) $s['from_city'], (string) $s['to_city']) : '')
                   . ($gps ? ' · GPS' : ' · समय तालिका अनुसारको अनुमान · timetable estimate');
            $id = AlertBus::raise('pickup_call_office', [
                'title' => $title,
                'body'  => $body,
                'link'  => '/admin/pickup-calls.php?t=' . $tid,
                'icon'  => '⚠️',
                'at'    => $now,
            ], $key, $now);
            if ($id <= 0) {
                continue;
            }
            $n++;
            try {
                Logger::audit('pickup.call_escalated', 'pickup_call_task', (string) $tid, null,
                    ['owner' => (string) $t['owner_key'], 'stop' => (string) $t['stop_name'], 'no_mark_min' => $sat, 'left' => $left, 'alert' => $id],
                    'ops2: no mark on the list for ' . $sat . ' min - the office was rung');
            } catch (Throwable $e) {
                // the ring is raised; the audit line is best-effort
            }
        }
        return $n;
    }

    /**
     * Whose list it is, for the escalation words: ['एजेन्ट <name>', 'agent <name>'] or ['काउन्टर <DESK>', 'desk <DESK>'].
     *
     * @return array{0:string, 1:string}
     */
    private static function ownerWords(array $task): array
    {
        $owner = (string) ($task['owner_key'] ?? '');
        if (str_starts_with($owner, 'a:')) {
            $a = self::admin((int) substr($owner, 2));
            $name = trim((string) ($a['full_name'] ?? '')) ?: (string) ($a['username'] ?? ('#' . substr($owner, 2)));
            return ['एजेन्ट ' . $name, 'agent ' . $name];
        }
        $desk = (string) ($task['desk_code'] ?? '') ?: substr($owner, 2);
        return ['काउन्टर ' . $desk, 'desk ' . $desk];
    }

    /* =================================================================
     *  Who may see / mark what
     * ================================================================= */

    /**
     * @return array{kind: string, id: int, desk: string}  kind = office | agent | desk | none
     */
    public static function scope(array $admin): array
    {
        $id   = (int) ($admin['id'] ?? 0);
        $role = (string) ($admin['role'] ?? '');
        if ($id <= 0 || $role === '' || in_array($role, ['viewer', 'scanner'], true)) {
            return ['kind' => 'none', 'id' => $id, 'desk' => ''];
        }
        if ($role === 'agent') {
            return ['kind' => 'agent', 'id' => $id, 'desk' => ''];
        }
        if ($role === 'counter') {
            $d = strtoupper(trim((string) CounterDesk::forAdmin($id)['code']));
            return ['kind' => $d !== '' ? 'desk' : 'none', 'id' => $id, 'desk' => $d];
        }
        return ['kind' => 'office', 'id' => $id, 'desk' => ''];
    }

    public static function mayView(array $admin, array $task): bool
    {
        $s = self::scope($admin);
        return match ($s['kind']) {
            'office' => true,
            'agent'  => (int) ($task['assignee_admin_id'] ?? 0) === $s['id'],
            'desk'   => strcasecmp((string) ($task['desk_code'] ?? ''), $s['desk']) === 0,
            default  => false,
        };
    }

    public static function task(int $id): ?array
    {
        return $id > 0 ? Database::fetch('SELECT * FROM pickup_call_tasks WHERE id = :i', ['i' => $id]) : null;
    }

    /**
     * Open tasks this person may see (today's and tonight's), soonest first, each with its progress.
     *
     * @return list<array<string,mixed>>
     */
    public static function openFor(array $admin, ?int $now = null): array
    {
        if (!self::ready()) {
            return [];
        }
        $now = $now ?? time();
        $s   = self::scope($admin);
        if ($s['kind'] === 'none') {
            return [];
        }
        $sql = 'SELECT * FROM pickup_call_tasks WHERE closed_at IS NULL AND due_at >= :d';
        $p   = ['d' => date('Y-m-d H:i:s', $now - 12 * 3600)];
        if ($s['kind'] === 'agent') {
            $sql .= ' AND assignee_admin_id = :a';
            $p['a'] = $s['id'];
        } elseif ($s['kind'] === 'desk') {
            $sql .= ' AND desk_code = :k';
            $p['k'] = $s['desk'];
        }
        $out = [];
        foreach (Database::fetchAll($sql . ' ORDER BY due_at, id LIMIT 100', $p) as $t) {
            if (self::mayView($admin, $t)) {
                $out[] = $t + ['progress' => self::progress($t)];
            }
        }
        return $out;
    }

    public static function openCountFor(array $admin, ?int $now = null): int
    {
        try {
            return count(self::openFor($admin, $now));
        } catch (Throwable $e) {
            return 0;
        }
    }

    /**
     * ops2 (owner 30 Nov): the open-list count for the menu row (admin/_guard.php), the home tile
     * (HomeBoard 'calls') and the hub - the same lists openFor() shows, in one COUNT. NULL = this login
     * has no list at all (viewer / scanner, a counter without a desk, pickup_call_on off, the tables not
     * there), so no door is drawn to an empty page. The caller checks pickups.call. Remembered per
     * person for the request (the menu is built several times a page); a $now (tests) is never cached.
     */
    public static function navCount(array $admin, ?int $now = null): ?int
    {
        $id = (int) ($admin['id'] ?? 0);
        if ($now === null && array_key_exists($id, self::$navCounts)) {
            return self::$navCounts[$id];
        }
        $n = null;
        try {
            $s = self::enabled() ? self::scope($admin) : ['kind' => 'none', 'id' => $id, 'desk' => ''];
            if ($s['kind'] !== 'none') {
                $sql = 'SELECT COUNT(*) FROM pickup_call_tasks WHERE closed_at IS NULL AND due_at >= :d';
                $p   = ['d' => date('Y-m-d H:i:s', ($now ?? time()) - 12 * 3600)];
                if ($s['kind'] === 'agent') {
                    $sql .= ' AND assignee_admin_id = :a';
                    $p['a'] = $s['id'];
                } elseif ($s['kind'] === 'desk') {
                    $sql .= ' AND desk_code = :k';
                    $p['k'] = $s['desk'];
                }
                $n = (int) Database::scalar($sql, $p, 0);
            }
        } catch (Throwable $e) {
            $n = null;
        }
        if ($now === null) {
            self::$navCounts[$id] = $n;
        }
        return $n;
    }

    /**
     * The passengers of a task as this person may see them (an agent: only bookings they sold).
     *
     * @return list<array<string,mixed>>
     */
    public static function pax(array $task, array $admin, ?int $now = null): array
    {
        $now = $now ?? time();
        $ids = self::ids($task);
        $s   = self::scope($admin);
        if ($ids === [] || !self::mayView($admin, $task)) {
            return [];
        }
        $in   = implode(',', $ids);   // ints only
        $rows = Database::fetchAll(
            "SELECT b.*, bl.id AS leg_id, bl.boarding_stop
               FROM bookings b JOIN booking_legs bl ON bl.booking_id = b.id AND bl.schedule_id = :s
              WHERE b.id IN ({$in}) ORDER BY b.id",
            ['s' => (int) $task['schedule_id']]
        );
        $marks = [];
        foreach (Database::fetchAll('SELECT m.*, a.full_name AS by_name, a.username AS by_user FROM pickup_call_marks m
                                       LEFT JOIN admins a ON a.id = m.by_admin_id WHERE m.task_id = :t', ['t' => (int) $task['id']]) as $m) {
            $marks[(int) $m['booking_id']] = $m;
        }
        $minNow = (int) floor((strtotime((string) $task['due_at']) - $now) / 60);
        $out  = [];
        $seen = [];
        foreach ($rows as $b) {
            $bid = (int) $b['id'];
            if (isset($seen[$bid])) {
                continue;
            }
            $seen[$bid] = true;
            if ($s['kind'] === 'agent' && (int) ($b['sold_by_admin_id'] ?? 0) !== $s['id']) {
                continue;   // an agent: own bookings only, whatever the task row says
            }
            $names = [];
            $seats = [];
            $boarded = false;
            foreach (Database::fetchAll('SELECT full_name, seat_no, boarded_at FROM booking_passengers WHERE leg_id = :l ORDER BY seat_no',
                ['l' => (int) $b['leg_id']]) as $p) {
                $names[] = mb_substr(trim((string) $p['full_name']), 0, 40);
                $seats[] = (string) $p['seat_no'];
                if ($p['boarded_at'] !== null) {
                    $boarded = true;
                }
            }
            $tel  = TripEvents::callable((string) ($b['contact_phone'] ?? ''), (string) ($b['contact_country_code'] ?? ''));
            $m    = $marks[$bid] ?? null;
            $pay  = null;
            try {
                $pay = TripEvents::payFor([
                    'booking_id' => $bid, 'booking_status' => (string) $b['status'], 'pay_pnr' => (string) $b['pnr'],
                    'pay_total_amount' => $b['total_amount'] ?? 0, 'pay_is_cod' => $b['is_cod'] ?? 0,
                    'pay_fx_currency' => $b['fx_currency'] ?? null, 'pay_fx_total' => $b['fx_total'] ?? null,
                    'pay_counter_code' => $b['counter_code'] ?? '', 'pay_entity' => $b['entity'] ?? '',
                ]);
            } catch (Throwable $e) {
                $pay = null;
            }
            $out[] = [
                'bookingId' => $bid,
                'pnr'       => (string) $b['pnr'],
                'status'    => (string) $b['status'],
                'live'      => in_array((string) $b['status'], ['confirmed', 'pending'], true),
                'names'     => array_values(array_filter($names, static fn(string $n): bool => $n !== '')),
                'seats'     => $seats,
                'phone'     => $tel,
                'wa'        => $tel !== '' ? self::waLink($tel, $b, (string) $task['stop_name'], $minNow, (string) $task['basis']) : '',
                'boarded'   => $boarded,
                'pay'       => $pay !== null ? ['due' => (float) $pay['due'], 'dueLabel' => (string) $pay['dueLabel'], 'state' => (string) $pay['state']] : null,
                'mark'      => ($m !== null && $m['status'] !== null) ? [
                    'status' => (string) $m['status'], 'at' => (string) $m['at'], 'note' => (string) ($m['note'] ?? ''),
                    'by' => (string) (($m['by_name'] ?? '') !== '' ? $m['by_name'] : ($m['by_user'] ?? '')),
                ] : null,
            ];
        }
        return $out;
    }

    /** The WhatsApp hand-over with the Nepali text typed (a person presses send). */
    public static function waText(string $stop, int $minutes, string $basis): string
    {
        $when = $minutes > 0 ? 'करिब ' . self::said($minutes) . ' मिनेटमा' : 'अहिले नै';
        return 'नमस्ते, S Hari Global बस ' . $when . ' ' . $stop . ' आइपुग्छ'
             . ($basis === 'gps' ? '' : ' (समय तालिका अनुसार)') . '। कृपया तयार भएर बस्नुहोस्।';
    }

    private static function waLink(string $tel, array $b, string $stop, int $minutes, string $basis): string
    {
        $d = preg_replace('/\D/', '', $tel) ?? '';
        if (strlen($d) === 10) {
            $cc = preg_replace('/\D/', '', (string) ($b['contact_country_code'] ?? '')) ?? '';
            if (!in_array($cc, ['91', '977'], true)) {
                $cc = str_contains(strtolower((string) ($b['id_type'] ?? '')), 'nepal')
                    ? '977' : (preg_replace('/\D/', '', Settings::getString('whatsapp_default_country', '91')) ?: '91');
            }
            $d = $cc . $d;
        }
        if (strlen($d) < 11 || strlen($d) > 15) {
            return '';
        }
        return 'https://wa.me/' . $d . '?text=' . rawurlencode(self::waText($stop, $minutes, $basis));
    }

    /**
     * Mark one booking of a task. Scope is checked HERE, not in the browser.
     *
     * @return array{ok: bool, why?: string, closed?: bool, status?: string}
     */
    public static function mark(array $admin, int $taskId, int $bookingId, string $status, string $note = '', ?int $now = null): array
    {
        $now = $now ?? time();
        if (!self::ready()) {
            return ['ok' => false, 'why' => 'not_ready'];
        }
        if (!in_array($status, self::STATUSES, true)) {
            return ['ok' => false, 'why' => 'status'];
        }
        $task = self::task($taskId);
        if ($task === null) {
            return ['ok' => false, 'why' => 'not_found'];
        }
        if (!self::mayView($admin, $task)) {
            return ['ok' => false, 'why' => 'scope'];
        }
        if (!in_array($bookingId, self::ids($task), true)) {
            return ['ok' => false, 'why' => 'not_in_task'];
        }
        $s = self::scope($admin);
        if ($s['kind'] === 'agent'
            && (int) Database::scalar('SELECT sold_by_admin_id FROM bookings WHERE id = :b', ['b' => $bookingId], 0) !== $s['id']) {
            return ['ok' => false, 'why' => 'scope'];   // an agent never marks another seller's passenger
        }
        if (strtotime((string) $task['due_at']) < $now - 12 * 3600) {
            return ['ok' => false, 'why' => 'old'];
        }
        $old = Database::fetch('SELECT status, note FROM pickup_call_marks WHERE task_id = :t AND booking_id = :b', ['t' => $taskId, 'b' => $bookingId]);
        $oldStatus = $old !== null && $old['status'] !== null ? (string) $old['status'] : '';
        if ($status === 'called' && $oldStatus !== '') {
            return ['ok' => true, 'status' => $oldStatus, 'closed' => false];   // tapping Call never wipes an answer
        }
        $note  = Security::clean($note, 200);
        $stamp = date('Y-m-d H:i:s', $now);
        Database::run(
            'INSERT INTO pickup_call_marks (task_id, booking_id, status, note, by_admin_id, at)
             VALUES (:t, :b, :s, :n, :a, :at)
             ON DUPLICATE KEY UPDATE status = VALUES(status), note = VALUES(note), by_admin_id = VALUES(by_admin_id), at = VALUES(at)',
            ['t' => $taskId, 'b' => $bookingId, 's' => $status, 'n' => $note !== '' ? $note : null, 'a' => (int) ($admin['id'] ?? 0), 'at' => $stamp]
        );
        if ($status !== 'called') {
            try {
                Logger::audit('pickup.call_mark', 'booking', (string) $bookingId,
                    ['status' => $oldStatus !== '' ? $oldStatus : null], ['status' => $status, 'task' => $taskId]);
            } catch (Throwable $e) {
                // the mark is saved; the audit line is best-effort
            }
        }
        $closed = self::closeIfDone(self::task($taskId) ?? $task, $now);
        return ['ok' => true, 'status' => $status, 'closed' => $closed];
    }
}
