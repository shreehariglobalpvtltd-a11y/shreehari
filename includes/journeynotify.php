<?php
/**
 * =====================================================================
 *  includes/journeynotify.php - the passenger HEARS the journey.
 *
 *  journey1 (owner 30 Nov 2026): "टिकट काटेपछि यात्रा सुरु भएको एपले थाहा
 *  पाएर सूचना दिने; बस ढिलो भए अपडेट; बसभित्रका यात्रुलाई हरेक ठाउँको
 *  अपडेट - अर्को स्टप, खाना बिसौनी, बोर्डर; परिवारलाई पनि; सूचना आवाजसहित
 *  बज्नुपर्छ र प्रस्ट देखिनुपर्छ".
 *
 *  JourneyNotify::run() is called by cron/eta-alerts.php (every 3 min) in
 *  its own try. For every coach the driver app / GPS tracker is running with
 *  a FRESH fix (LiveTrips::runningWithFix, the EtaAlerts::fixForTrip gates),
 *  each confirmed booking's own WhereIs::status() answer (live position,
 *  on board or waiting, timeline of stops + route_halts, GPS pace) decides:
 *
 *    started      (#5)  the coach moves (>= 1 km from the origin or >= 10 km/h).
 *                       Waiting passengers + family; on board only near the
 *                       origin. Waiting: "your pickup about HH:MM-HH:MM" (estimate).
 *    late         (#10) GPS pace >= journey_late_min, or the driver's delay tap
 *                       (onDelay, instant). The driver's reason is the chip.
 *                       Keyed by 30-min buckets: 30-59 once, 60-89 once ...
 *    halt_next    (#11) on board: the next meal / tea / rest halt is <= 15 min away
 *    halt_on      (#11) on board: the coach STANDS at that halt (GPS, <= 8 km/h)
 *    halt_end     (#11) on board: halt_on time + timetable halt - 5 min, still
 *                       standing there: "come back to the bus" (rings at night too)
 *    border_near  (#6)  on board: the border is <= 30 min away: ID ready
 *    drop_near    (#7)  on board: the passenger's drop is <= journey_drop_min away
 *    reached      (#9)  the coach is past the passenger's drop (also to family)
 *
 *  REALISTIC ONLY: no fix (or a fix the status refuses) = nothing at all;
 *  a halt or stop without road km is never guessed; every minute is labelled
 *  an estimate / the timetable; nothing is invented.
 *
 *  AT MOST ONCE: journey_notices UNIQUE(booking_id, schedule_id, event, ekey)
 *  is CLAIMED before the send (the trip_eta_alerts rule).
 *
 *  DELIVERY (#8): web push first - ONE notification per trip that updates
 *  itself (tag shg-trip-<pnr>, renotify, a long "call" buzz, a big Open
 *  button, the passenger's track page on tap). A phone that subscribed from
 *  the family track link (push_subscriptions.via = 'track') hears started /
 *  late / drop_near / reached only. WhatsApp free text ONLY when push reached
 *  nobody AND the number's Meta 24 h window is open AND journey_wa_fallback_on
 *  - never a paid template from here.
 *
 *  Switches (database/upgrade-2026-11-30-journey1-notify.sql): journey_notify_on
 *  (master; off before the migration), journey_started_on, journey_late_on,
 *  journey_late_min (30), journey_halt_on, journey_border_on, journey_drop_on,
 *  journey_drop_min (10), journey_wa_fallback_on, journey_night_silent_on.
 *
 *  ops1 (owner 30 Nov): JourneyNotify::announce() - an announcement a NAMED
 *  person sends (driver app api/driver.php action=announce; Bus Control's
 *  "Tell passengers" via admin/api/trip-announce.php): meal / tea / toilet /
 *  fuel / late / back to the bus / border / halt over / free text (160 chars,
 *  no links, no phone numbers). Same delivery as above (one updating push
 *  that rings, free WhatsApp only in the 24 h window), each passenger claimed
 *  once (journey_notices event 'ann', ekey = the announcement id), 5-min
 *  dedupe, 12 per departure per day, the sender's role always shown. Table
 *  trip_announcements + switch trip_announce_on
 *  (database/upgrade-2026-11-30-ops1-announce.sql).
 *  ops1 review: office / counter only on a departure still on the road (today
 *  .. 2 days back, not arrived); "late" re-times the trip only for the crew
 *  (driver_delay_to_schedule) or schedules.manage; halt kinds silent at night;
 *  a family phone hears "late" only; a return ticket on the departure hears it;
 *  one ring per news both ways (delay tap <-> "late", crew's stop <-> halt_on).
 * =====================================================================
 */

declare(strict_types=1);

if (!defined('SHG_APP')) {
    http_response_code(403);
    exit('Forbidden');
}

require_once __DIR__ . '/etaalerts.php';
require_once __DIR__ . '/livetrips.php';
require_once __DIR__ . '/whereis.php';
require_once __DIR__ . '/ticket.php';
require_once __DIR__ . '/webpush.php';

final class JourneyNotify
{
    public const TABLE = 'journey_notices';

    /** Every event, in the order one run sends them (the most urgent last = the one left on screen). */
    public const EVENTS = ['started', 'late', 'halt_next', 'border_near', 'halt_on', 'halt_end', 'drop_near', 'reached'];

    /** journey1: a phone on the family track link hears these only (not the on-board halt / border notices). */
    public const FAMILY_EVENTS = ['started', 'late', 'drop_near', 'reached'];

    public const STARTED_MIN_KM         = 1.0;    // left the origin
    public const STARTED_MIN_KMH        = 10.0;   // ...or rolling
    public const STARTED_ONBOARD_MAX_KM = 30.0;   // on board, "started" only near the origin
    public const HALT_NEXT_MIN          = 15;
    public const HALT_AT_KM             = 1.0;    // the coach is AT the halt
    public const HALT_STOP_KMH          = 8.0;    // ...and standing
    public const HALT_END_BEFORE_MIN    = 5;
    public const BORDER_NEAR_MIN        = 30;
    public const REACHED_MAX_PAST_KM    = 30.0;   // "reached" only shortly after the drop, never hours later
    public const VIBRATE                = [400, 150, 400, 150, 800];

    /** Seconds a push stays deliverable: a halt notice must not land after the halt. */
    private const TTL = [
        'started' => 7200, 'late' => 3600, 'halt_next' => 900, 'halt_on' => 1800, 'halt_end' => 600,
        'border_near' => 1800, 'drop_near' => 900, 'reached' => 7200,
        'board_1h' => 2400,   // ops3: the boarding reminder is useless after the pickup
    ];

    /** ops3 (owner 1 Dec): the alarm buzz for "your bus comes in ~1 hour" - like a call, longer than a notice */
    public const ALARM_VIBRATE = [800, 250, 800, 250, 800, 250, 1600];

    /* ---- test seams (null = the real thing) --------------------------- */
    /** @var (Closure(array,int):array)|null  fn(booking, now) -> WhereIs::status() shape */
    public static ?Closure $statusFn = null;
    /** @var (Closure(int,array,string,int,array):array)|null  fn(bookingId, payload, event, ttl, opt) -> {sent,failed,skipped} */
    public static ?Closure $pushFn = null;
    /** @var (Closure(string):bool)|null  fn(phone) -> Meta 24 h window open */
    public static ?Closure $windowFn = null;
    /** @var (Closure(string,string,array):bool)|null  fn(phone, text, meta) -> sent */
    public static ?Closure $waFn = null;

    private static ?bool $hasTable = null;
    private static ?bool $hasAnnTable = null;

    /* =================================================================
     *  Switches
     * ================================================================= */

    public static function enabled(): bool
    {
        return Settings::getBool('journey_notify_on', false);
    }

    public static function on(string $event): bool
    {
        return match ($event) {
            'started'                          => Settings::getBool('journey_started_on', true),
            'late'                             => Settings::getBool('journey_late_on', true),
            'halt_next', 'halt_on', 'halt_end' => Settings::getBool('journey_halt_on', true),
            'border_near'                      => Settings::getBool('journey_border_on', true),
            'drop_near', 'reached'             => Settings::getBool('journey_drop_on', true),
            'board_1h'                         => Settings::getBool('board_1h_on', true),
            default                            => false,
        };
    }

    public static function lateMin(): int
    {
        return max(10, min(240, Settings::getInt('journey_late_min', 30)));
    }

    public static function dropMin(): int
    {
        return max(5, min(60, Settings::getInt('journey_drop_min', 10)));
    }

    /** 23:00-05:00 on the server clock (IST), when journey_night_silent_on. */
    public static function isNight(int $now): bool
    {
        if (!Settings::getBool('journey_night_silent_on', true)) {
            return false;
        }
        $h = (int) date('G', $now);
        return $h >= 23 || $h < 5;
    }

    /** journey_notices exists (the journey1 migration). Cached; false on any error. */
    public static function available(): bool
    {
        if (self::$hasTable === null) {
            try {
                self::$hasTable = (int) Database::scalar(
                    "SELECT COUNT(*) FROM information_schema.TABLES WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'journey_notices'",
                    [], 0
                ) === 1;
            } catch (Throwable $e) {
                self::$hasTable = false;
            }
        }
        return self::$hasTable;
    }

    /** For tests: forget the cached table check and the seams. */
    public static function reset(): void
    {
        self::$hasTable = null;
        self::$hasAnnTable = null;
        self::$statusFn = self::$pushFn = self::$windowFn = self::$waFn = null;
    }

    /**
     * The driver app runs this departure now WITH a fresh usable fix (tripnotify: GPS "started"
     * replaces the timetable "departed"). journey1 review: a running app whose phone has no
     * fresh fix cannot say "started" (run() needs the fix), so the timetable message must go -
     * otherwise nobody hears that the bus left.
     */
    public static function hasLiveTrip(int $scheduleId): bool
    {
        try {
            $row = LiveTrips::forSchedule($scheduleId);
            if ($row === null || (string) $row['status'] !== 'running') {
                return false;
            }
            [$fix] = LiveTrips::fixFor($scheduleId);
            return $fix !== null;
        } catch (Throwable $e) {
            return false;
        }
    }

    /* =================================================================
     *  The cron run
     * ================================================================= */

    /**
     * @param list<array<string,mixed>>|null $trips  test override: runningWithFix()-shaped rows ('id','route_id', optional 'fix')
     * @return array<string,mixed> one JSON-able line for cron_done()
     */
    public static function run(?int $now = null, ?array $trips = null): array
    {
        $now = $now ?? time();
        if (!self::enabled()) {
            return ['skipped' => 'journey_notify_on = 0'];
        }
        if (!self::available()) {
            return ['skipped' => 'journey_notices missing (database/upgrade-2026-11-30-journey1-notify.sql)'];
        }
        $res = ['trips' => 0, 'checked' => 0, 'sent' => 0, 'push' => 0, 'wa' => 0, 'none' => 0, 'events' => []];
        $trips = $trips ?? LiveTrips::runningWithFix($now);
        foreach ($trips as $trip) {
            $sid = (int) ($trip['id'] ?? 0);
            $fix = $trip['fix'] ?? null;
            if ($fix === null) {
                // journey1: the coach's OWN fresh fix, the gate every page uses - no fix, nothing
                [$fix] = EtaAlerts::fixForTrip($sid, (int) ($trip['route_id'] ?? 0), $now);
            }
            if ($sid <= 0 || $fix === null) {
                continue;
            }
            $res['trips']++;
            $seen = self::seenFor($sid);
            foreach (self::bookingsOn($sid) as $b) {
                try {
                    $st = self::status($b, $now);
                } catch (Throwable $e) {
                    continue;
                }
                $res['checked']++;
                foreach (self::decide($st, $now, $seen[(int) $b['id']] ?? []) as $ev) {
                    self::fire($b, $st, $sid, $ev, $now, $res);
                }
            }
        }
        if ($res['events'] === []) {
            unset($res['events']);
        }
        return $res;
    }

    /**
     * #10 instant path: the driver tapped "delay" (TripEvents::report ->
     * feedDelay wrote schedules.delay_minutes / delay_note). A real driver
     * tap is data even without a fix, so no GPS is needed here.
     *
     * @return array<string,mixed>
     */
    public static function onDelay(int $scheduleId, ?int $now = null): array
    {
        $now = $now ?? time();
        if (!self::enabled() || !self::on('late')) {
            return ['skipped' => 'off'];
        }
        if (!self::available()) {
            return ['skipped' => 'no table'];
        }
        $s = Database::fetch('SELECT delay_minutes, delay_note, status FROM schedules WHERE id = :s', ['s' => $scheduleId]);
        $min = (int) ($s['delay_minutes'] ?? 0);
        if ($s === null || in_array((string) $s['status'], ['cancelled', 'arrived', 'completed'], true) || $min < self::lateMin()) {
            return ['skipped' => 'below journey_late_min'];
        }
        $res = ['trips' => 1, 'checked' => 0, 'sent' => 0, 'push' => 0, 'wa' => 0, 'none' => 0, 'events' => []];
        foreach (self::bookingsOn($scheduleId) as $b) {
            try {
                $st = self::status($b, $now);
            } catch (Throwable $e) {
                $st = [];
            }
            $res['checked']++;
            if (!empty($st['passed'])) {
                continue;   // the bus already passed this stop without them: the office handles that, not a "late" line
            }
            /* journey1 review: a passenger already set down (their drop passed) or - with a live
               fix - past their pickup but not on board (WhereIs: at / past the drop) must not hear
               "bus late, please wait at your stop". */
            $tl = is_array($st['timeline'] ?? null) ? $st['timeline'] : [];
            $boardPassed = null;
            $dropPassed  = false;
            foreach ($tl as $r) {
                if (($r['mine'] ?? '') === 'board') { $boardPassed = !empty($r['passed']); }
                if (($r['mine'] ?? '') === 'drop' && !empty($r['passed'])) { $dropPassed = true; }
            }
            if ($dropPassed) {
                continue;
            }
            // (no timeline: not skipped - pickupPassed is the CLOCK, and a late bus has not reached them yet)
            if (!empty($st['live']) && empty($st['onBoard']) && $boardPassed === true) {
                continue;
            }
            $onBoard = !empty($st['onBoard']) || (empty($st['live']) && !empty($st['pickupPassed']));
            self::fire($b, $st, $scheduleId, ['event' => 'late', 'ekey' => 'b' . intdiv($min, 30), 'vars' => [
                'min'     => $min,
                'note'    => (string) ($s['delay_note'] ?? ''),
                'waiting' => !$onBoard,
                'stop'    => (string) ($st['stop'] ?? ''),
                'etaMin'  => !empty($st['live']) ? ($st['etaMin'] ?? null) : null,
            ]], $now, $res);
        }
        if ($res['events'] === []) {
            unset($res['events']);
        }
        return $res;
    }

    /**
     * THE rules: which notices this booking's status earns now. Pure (no
     * database, no clock) so every trigger is testable from a fake status.
     * Already-claimed notices are still returned (the claim drops them);
     * $seen is read only for halt_end (when the coach reached the halt).
     *
     * @param array<string,mixed> $st    WhereIs::status() for one booking
     * @param array<string,int>   $seen  "event|ekey" => claim time, of THIS booking on this trip
     * @return list<array{event:string, ekey:string, vars:array<string,mixed>}>
     */
    public static function decide(array $st, int $now, array $seen = [], ?int $lateMin = null, ?int $dropMin = null): array
    {
        $prog = is_array($st['progress'] ?? null) ? $st['progress'] : [];
        if (empty($st['live']) || ($prog['source'] ?? '') !== 'gps' || ($prog['km'] ?? null) === null) {
            return [];   // REALISTIC ONLY: no fresh fix on this route, nothing at all
        }
        $lateMin = $lateMin ?? self::lateMin();
        $dropMin = $dropMin ?? self::dropMin();
        $km      = (float) $prog['km'];
        $kmh     = isset($st['kmh']) && $st['kmh'] !== null ? (float) $st['kmh'] : null;
        $tl      = is_array($st['timeline'] ?? null) ? $st['timeline'] : [];
        $onBoard = !empty($st['onBoard']);
        $board   = null;
        $drop    = null;
        foreach ($tl as $i => $r) {
            if (($r['mine'] ?? '') === 'board') { $board = $i; }
            if (($r['mine'] ?? '') === 'drop')  { $drop = $i; }
        }
        $waiting = !$onBoard && empty($st['passed'])
            && ($board !== null ? empty($tl[$board]['passed']) : ($st['etaMin'] ?? null) !== null);
        $out = [];

        /* #5 started: the coach really moves */
        if ($km >= self::STARTED_MIN_KM || ($kmh !== null && $kmh >= self::STARTED_MIN_KMH)) {
            if ($waiting || ($km <= self::STARTED_ONBOARD_MAX_KM && empty($st['passed']))) {
                $out[] = ['event' => 'started', 'ekey' => '', 'vars' => [
                    'waiting' => $waiting, 'stop' => (string) ($st['stop'] ?? ''),
                    'etaMin'  => $waiting ? ($st['etaMin'] ?? null) : null, 'route' => (string) ($st['route'] ?? ''),
                    'at'      => $now,
                ]];
            }
        }

        /* #10 late: measured GPS pace against the timetable, or the delay the driver / office set */
        $pace = is_array($st['pace'] ?? null) ? $st['pace'] : [];
        $gpsLate = ($pace['source'] ?? '') === 'gps' && ($pace['lateMin'] ?? null) !== null ? (int) $pace['lateMin'] : 0;
        $late = max($gpsLate, (int) ($st['delayMin'] ?? 0));
        if ($late >= $lateMin && ($waiting || $onBoard)) {
            $out[] = ['event' => 'late', 'ekey' => 'b' . intdiv($late, 30), 'vars' => [
                'min' => $late, 'note' => (string) ($st['delayNote'] ?? ''), 'waiting' => $waiting,
                'stop' => (string) ($st['stop'] ?? ''), 'etaMin' => $waiting ? ($st['etaMin'] ?? null) : null,
            ]];
        }

        if ($onBoard) {
            /* #11 halts (meal / tea / fuel / rest) with road km only - never guessed */
            $nextDone = false;
            $haltOn   = [];
            foreach ($tl as $i => $r) {
                if (($r['kind'] ?? '') !== 'halt' || ($r['halt'] ?? '') === 'border' || ($r['km'] ?? null) === null) {
                    continue;
                }
                $key = 'h' . $i . substr(md5((string) ($r['name'] ?? '')), 0, 6);
                $d   = (float) $r['km'] - $km;
                $at  = abs($d) <= self::HALT_AT_KM && $kmh !== null && $kmh <= self::HALT_STOP_KMH;
                $v   = ['name' => (string) ($r['name'] ?? ''), 'kind' => (string) ($r['halt'] ?? 'rest'),
                        'haltMin' => (int) ($r['haltMin'] ?? 0), 'bus' => (string) ($st['bus'] ?? '')];
                if ($at) {
                    $haltOn[] = ['event' => 'halt_on', 'ekey' => $key, 'vars' => $v];
                    $since = $seen['halt_on|' . $key] ?? null;
                    if ($since !== null && $v['haltMin'] >= 10 && $now >= $since + ($v['haltMin'] - self::HALT_END_BEFORE_MIN) * 60) {
                        $haltOn[] = ['event' => 'halt_end', 'ekey' => $key, 'vars' => $v + ['leftMin' => self::HALT_END_BEFORE_MIN]];
                    }
                    $nextDone = true;
                    continue;
                }
                if (!$nextDone && empty($r['passed'])) {
                    $nextDone = true;   // only the NEXT halt
                    $eta = $r['eta'] ?? null;
                    if ($eta !== null && (int) $eta <= self::HALT_NEXT_MIN && $d > self::HALT_AT_KM) {
                        $out[] = ['event' => 'halt_next', 'ekey' => $key, 'vars' => $v + ['eta' => (int) $eta]];
                    }
                }
            }

            /* #6 border near: keep the ID ready */
            foreach ($tl as $r) {
                if (empty($r['border']) || !empty($r['passed'])) {
                    continue;
                }
                $eta = $r['eta'] ?? null;
                if ($eta !== null && (int) $eta <= self::BORDER_NEAR_MIN) {
                    $out[] = ['event' => 'border_near', 'ekey' => '', 'vars' => ['name' => (string) ($r['name'] ?? ''), 'eta' => (int) $eta]];
                }
                break;   // the first border ahead only
            }
            foreach ($haltOn as $h) {
                $out[] = $h;
            }

            /* #7 the passenger's own drop is near */
            $dEta = $st['dropEtaMin'] ?? null;
            if ($dEta !== null && (int) $dEta <= $dropMin) {
                $out[] = ['event' => 'drop_near', 'ekey' => '', 'vars' => ['name' => (string) ($st['drop'] ?? ''), 'eta' => (int) $dEta]];
            }
        }

        /* #9 reached: the coach is past this passenger's drop (and their pickup was real) */
        if ($drop !== null && !empty($tl[$drop]['passed']) && ($board === null || !empty($tl[$board]['passed']))
            && !empty($st['pickupPassed'])) {
            $dk = $tl[$drop]['km'] ?? null;
            if ($dk === null || $km - (float) $dk <= self::REACHED_MAX_PAST_KM) {
                $out[] = ['event' => 'reached', 'ekey' => '', 'vars' => ['name' => (string) ($tl[$drop]['name'] ?? '')]];
            }
        }
        return $out;
    }

    /* =================================================================
     *  Claim + send
     * ================================================================= */

    /**
     * @param array<string,mixed> $b   a bookings row
     * @param array<string,mixed> $st  its status
     * @param array{event:string, ekey:string, vars:array<string,mixed>} $ev
     * @param array<string,mixed> $res
     */
    private static function fire(array $b, array $st, int $scheduleId, array $ev, int $now, array &$res): void
    {
        $event = $ev['event'];
        if (!self::on($event)) {
            return;
        }
        $bid = (int) $b['id'];
        $claimed = Database::insertIgnore(self::TABLE, [
            'booking_id'  => $bid,
            'schedule_id' => $scheduleId,
            'event'       => $event,
            'ekey'        => mb_substr($ev['ekey'], 0, 32),
            'created_at'  => date('Y-m-d H:i:s', $now),
        ]);
        if ($claimed === 0) {
            return;   // already told (another run, or the driver's tap)
        }
        /* ops1 review: the crew / office said this in person moments ago ("🍛 खाना बिसौनी — 30 मिनेट" as the coach
           pulls in, then this cron's halt_on 3 min later): claimed - halt_end keeps its clock - but not rung twice */
        $said = self::saidByAnnouncement($bid, $scheduleId, $event, $now);
        if ($said !== null) {
            try {
                Database::update(self::TABLE, [
                    'channels' => 'ann', 'ok' => 1, 'detail' => 'said by announcement #' . $said, 'sent_at' => date('Y-m-d H:i:s', $now),
                ], 'id = :i', ['i' => $claimed]);
            } catch (Throwable $e) {
            }
            $res['said'] = ($res['said'] ?? 0) + 1;
            return;
        }
        $r = self::deliver($b, $st, $ev, $now);
        try {
            Database::update(self::TABLE, [
                'channels' => $r['channels'], 'ok' => $r['ok'] ? 1 : 0,
                'detail'   => mb_substr($r['detail'], 0, 191), 'sent_at' => date('Y-m-d H:i:s', $now),
            ], 'id = :i', ['i' => $claimed]);
        } catch (Throwable $e) {
            // the claim stands; the note is only bookkeeping
        }
        $res['sent'] += $r['ok'] ? 1 : 0;
        $res[$r['channels'] === 'push' ? 'push' : ($r['channels'] === 'wa' ? 'wa' : 'none')]++;
        $res['events'][$event] = ($res['events'][$event] ?? 0) + 1;
    }

    /**
     * Push first; free WhatsApp only when push reached nobody, the 24 h
     * window is open and journey_wa_fallback_on. Never a paid template.
     *
     * @return array{channels:string, ok:bool, detail:string}
     */
    private static function deliver(array $b, array $st, array $ev, int $now): array
    {
        $event  = $ev['event'];
        $pnr    = (string) ($b['pnr'] ?? '');
        $silent = in_array($event, ['halt_next', 'halt_on'], true) && self::isNight($now);
        $p      = self::payload($ev, $st, $pnr, 'ne', $silent);
        $hi     = self::payload($ev, $st, $pnr, 'hi', $silent);
        $opt = [
            'urgency' => $silent ? 'normal' : 'high',
            'topic'   => 'shg-trip-' . $pnr,
            'skipVia' => in_array($event, self::FAMILY_EVENTS, true) ? [] : ['track'],
            'byLang'  => ['hi' => ['title' => $hi['title'], 'body' => $hi['body'], 'lang' => 'hi', 'actions' => $hi['actions']]],
        ];
        $ttl = self::TTL[$event] ?? 3600;
        try {
            $push = self::$pushFn !== null
                ? (self::$pushFn)((int) $b['id'], $p, 'jn_' . $event, $ttl, $opt)
                : WebPush::sendToBooking((int) $b['id'], $p, 'jn_' . $event, $ttl, $opt);
        } catch (Throwable $e) {
            $push = ['sent' => 0, 'failed' => 1, 'skipped' => 0];
        }
        if ((int) ($push['sent'] ?? 0) > 0) {
            return ['channels' => 'push', 'ok' => true, 'detail' => 'push ' . (int) $push['sent']];
        }

        if (!Settings::getBool('journey_wa_fallback_on', true)) {
            return ['channels' => 'none', 'ok' => false, 'detail' => 'no push; WhatsApp fallback off'];
        }
        if ($silent) {
            return ['channels' => 'none', 'ok' => false, 'detail' => 'no push; night - no WhatsApp for a halt notice'];
        }
        $phone = (string) ($b['contact_phone'] ?? '');
        if ($phone === '' || isPlaceholderPhone($phone)) {
            return ['channels' => 'none', 'ok' => false, 'detail' => 'no push; no phone'];
        }
        try {
            $open = self::$windowFn !== null ? (bool) (self::$windowFn)($phone) : self::metaWindowOpen($phone);
        } catch (Throwable $e) {
            $open = false;
        }
        if (!$open) {
            return ['channels' => 'none', 'ok' => false, 'detail' => 'no push; WhatsApp 24 h window closed'];
        }
        $text = $p['title'] . "\n" . $p['body'] . "\n" . $p['url'];
        $meta = ['bookingId' => (int) $b['id'], 'event' => $event];
        try {
            $ok = self::$waFn !== null ? (bool) (self::$waFn)($phone, $text, $meta) : self::waFree($phone, $text, $meta);
        } catch (Throwable $e) {
            $ok = false;
        }
        return $ok ? ['channels' => 'wa', 'ok' => true, 'detail' => 'wa free (24 h window)']
                   : ['channels' => 'none', 'ok' => false, 'detail' => 'no push; WhatsApp free text not sent'];
    }

    private static function metaWindowOpen(string $phone): bool
    {
        require_once __DIR__ . '/waroute.php';
        return WaRoute::metaWindowOpen($phone);
    }

    /** Free text inside the window only (WaRoute::freeFirst never pays). */
    private static function waFree(string $phone, string $text, array $meta): bool
    {
        require_once __DIR__ . '/waroute.php';
        return WaRoute::freeFirst($phone, $text, null, 'journey_' . (string) ($meta['event'] ?? ''), ['bookingId' => $meta['bookingId'] ?? 0]) !== null;
    }

    /* =================================================================
     *  The words (short; Nepali first, then English; Hindi for 'hi' phones)
     * ================================================================= */

    /**
     * The push payload of one notice. ONE notification per trip (#8): the tag
     * is the same for every notice of this ticket, so the newest replaces the
     * last and rings again (renotify).
     *
     * @return array<string,mixed>
     */
    public static function payload(array $ev, array $st, string $pnr, string $lang = 'ne', bool $silent = false): array
    {
        [$title, $body] = self::copy($ev['event'], $ev['vars'] ?? [], $st, $lang);
        $p = [
            'title'    => mb_substr($title, 0, 120),
            'body'     => mb_substr(trim($body), 0, 400),
            'url'      => Ticket::trackUrl($pnr),
            'tag'      => 'shg-trip-' . strtolower($pnr),
            'lang'     => $lang === 'hi' ? 'hi' : 'ne',
            'renotify' => true,
            'vibrate'  => self::VIBRATE,
            'actions'  => [['action' => 'open', 'title' => $lang === 'hi' ? 'देखें · Open' : 'हेर्नुहोस् · Open']],
        ];
        if ($silent) {
            $p['silent'] = true;
            unset($p['vibrate']);
        } elseif (in_array($ev['event'], ['halt_end', 'drop_near', 'border_near'], true)) {
            $p['requireInteraction'] = true;   // stays until tapped: the passenger must not miss it
        }
        if (!$silent && $ev['event'] === 'board_1h') {
            /* ops3: an alarm, not a notice - stays until opened, long call-like buzz; the open track page
               rings it like a siren (data.alarm, sw.js + track-simple.js) */
            $p['requireInteraction'] = true;
            $p['vibrate'] = self::ALARM_VIBRATE;
            $p['alarm'] = 1;
            $m = (string) (($ev['vars'] ?? [])['map'] ?? '');
            if ($m !== '') {
                $p['mapUrl'] = $m;
            }
        }
        return $p;
    }

    /** "करिब 40 मिनेट" - minutes said to the nearest 5, never a false-precise 43. */
    private static function about(int $min): int
    {
        return max(5, (int) (round($min / 5) * 5));
    }

    /** HH:MM, rounded to 5 minutes. */
    private static function hm(int $ts): string
    {
        return date('H:i', (int) (round($ts / 300) * 300));
    }

    /** The driver's reason as a short chip in the reader's words (free text is shown as typed). */
    public static function reasonChip(string $note, string $lang = 'ne'): string
    {
        $note = trim($note);
        if ($note === '') {
            return '';
        }
        $map = [
            'traffic'   => ['ट्राफिक', 'ट्रैफिक', 'traffic'],
            'jam'       => ['जाम', 'जाम', 'traffic jam'],
            'breakdown' => ['गाडी बिग्रियो', 'गाड़ी खराब', 'breakdown'],
            'puncture'  => ['टायर पन्चर', 'टायर पंचर', 'flat tyre'],
            'border'    => ['बोर्डर जाँच', 'बॉर्डर जांच', 'border check'],
            'police'    => ['प्रहरी जाँच', 'पुलिस जांच', 'police check'],
            'rain'      => ['पानी परेर', 'बारिश', 'rain'],
            'fog'       => ['हुस्सु', 'कोहरा', 'fog'],
            'road'      => ['बाटो खराब', 'रास्ता खराब', 'road'],
            'accident'  => ['बाटोमा दुर्घटना', 'रास्ते में दुर्घटना', 'accident on road'],
        ];
        $low = mb_strtolower($note);
        foreach ($map as $k => [$ne, $hi, $en]) {
            if (str_contains($low, $k)) {
                return ($lang === 'hi' ? 'कारण: ' . $hi : 'कारण: ' . $ne) . ' · Reason: ' . $en;
            }
        }
        return 'कारण · Reason: ' . mb_substr($note, 0, 60);
    }

    /** @return array{0:string, 1:string} */
    private static function haltWords(string $kind, string $lang): array
    {
        $w = [
            'meal'      => ['🍛', 'खाना बिसौनी', 'भोजन विराम', 'Meal stop'],
            'breakfast' => ['🍛', 'नास्ता बिसौनी', 'नाश्ता विराम', 'Breakfast stop'],
            'lunch'     => ['🍛', 'खाना बिसौनी', 'दोपहर भोजन विराम', 'Lunch stop'],
            'dinner'    => ['🍛', 'बेलुकीको खाना बिसौनी', 'रात्रि भोजन विराम', 'Dinner stop'],
            'tea'       => ['☕', 'चिया बिसौनी', 'चाय विराम', 'Tea stop'],
            'fuel'      => ['⛽', 'तेल भर्ने ठाउँ', 'ईंधन विराम', 'Fuel stop'],
            'rest'      => ['🚻', 'आराम बिसौनी', 'विश्राम विराम', 'Rest stop'],
        ][$kind] ?? ['🚻', 'बिसौनी', 'विराम', 'Stop'];
        return [$w[0] . ' ' . ($lang === 'hi' ? $w[2] : $w[1]), $w[3]];
    }

    /** @return array{0:string, 1:string} [title, body] */
    public static function copy(string $event, array $v, array $st, string $lang = 'ne'): array
    {
        $hi    = $lang === 'hi';
        $live  = $hi ? 'लाइव देखने के लिए दबाएँ · Tap to watch live' : 'लाइभ हेर्न थिच्नुहोस् · Tap to watch live';
        $route = trim((string) ($v['route'] ?? ($st['route'] ?? '')));
        switch ($event) {
            case 'started':
                $title = $hi ? '🚌 आपकी बस चल पड़ी · Your bus has started' : '🚌 तपाईंको बस हिँड्यो · Your bus has started';
                $eta = $v['etaMin'] ?? null;
                if (!empty($v['waiting']) && $eta !== null && ($stop = trim((string) ($v['stop'] ?? ''))) !== '') {
                    $now = (int) ($v['at'] ?? time());
                    $lo = self::hm($now + max(0, (int) $eta - 10) * 60);
                    $hiT = self::hm($now + ((int) $eta + 20) * 60);
                    $body = ($hi ? $stop . ' पर करीब ' . $lo . '–' . $hiT . ' (अनुमान)' : $stop . ' मा करिब ' . $lo . '–' . $hiT . ' (अनुमान)')
                        . ' · Pickup about ' . $lo . '–' . $hiT . ' (estimate)' . "\n" . $live;
                } else {
                    $body = ($route !== '' ? $route . "\n" : '') . $live;
                }
                return [$title, $body];

            case 'late':
                $m = self::about((int) ($v['min'] ?? 0));
                $chip = self::reasonChip((string) ($v['note'] ?? ''), $lang);
                if (!empty($v['waiting'])) {
                    $title = $hi ? '⏰ बस करीब ' . $m . ' मिनट देर · About ' . $m . ' min late'
                                 : '⏰ बस करिब ' . $m . ' मिनेट ढिला · About ' . $m . ' min late';
                    $eta = $v['etaMin'] ?? null;
                    $stop = trim((string) ($v['stop'] ?? ''));
                    $line = $eta !== null && $stop !== ''
                        ? ($hi ? $stop . ' पर करीब ' . self::about((int) $eta) . ' मिनट में (अनुमान)' : $stop . ' मा करिब ' . self::about((int) $eta) . ' मिनेटमा (अनुमान)')
                          . ' · Your stop in ~' . self::about((int) $eta) . ' min (estimate)'
                        : ($hi ? 'स्टॉप पर इंतज़ार करें, हम बताते रहेंगे · Please wait, we will update you'
                               : 'स्टपमै पर्खनुहोस्, हामी खबर गर्छौं · Please wait, we will update you');
                } else {
                    $title = $hi ? '⏰ बस करीब ' . $m . ' मिनट देर से चल रही है · Running ~' . $m . ' min late'
                                 : '⏰ बस करिब ' . $m . ' मिनेट ढिलो चल्दैछ · Running ~' . $m . ' min late';
                    $line = $hi ? 'चिंता न करें, बस चल रही है 🙏 · No worry, we are on the way'
                                : 'चिन्ता नगर्नुहोस्, बस चल्दैछ 🙏 · No worry, we are on the way';
                }
                return [$title, ($chip !== '' ? $chip . "\n" : '') . $line];

            case 'halt_next':
                [$word, $en] = self::haltWords((string) ($v['kind'] ?? 'rest'), $lang);
                $e = self::about((int) ($v['eta'] ?? 15));
                $name = (string) ($v['name'] ?? '');
                $title = $hi ? $word . ': ' . $name . ' करीब ' . $e . ' मिनट में' : $word . ': ' . $name . ' करिब ' . $e . ' मिनेटमा';
                $hm = (int) ($v['haltMin'] ?? 0);
                $body = $en . ' in ~' . $e . ' min' . ($hm > 0 ? ' (' . $hm . ' min halt · timetable)' : '');
                if ($hm > 0) {
                    $body = ($hi ? 'करीब ' . $hm . ' मिनट रुकेगी (समय सारिणी)' : 'करिब ' . $hm . ' मिनेट रोकिन्छ (समय तालिका)') . "\n" . $body;
                }
                return [($hi ? 'अगला ' : 'अर्को ') . $title, $body];

            case 'halt_on':
                [$word, $en] = self::haltWords((string) ($v['kind'] ?? 'rest'), $lang);
                $name = (string) ($v['name'] ?? '');
                $hm = (int) ($v['haltMin'] ?? 0);
                $bus = trim((string) ($v['bus'] ?? ''));
                $title = ($hi ? $word . ': बस रुकी · ' : $word . ': बस रोकियो · ') . $name;
                $body = ($hm > 0 ? ($hi ? 'करीब ' . $hm . ' मिनट (समय सारिणी)' : 'करिब ' . $hm . ' मिनेट (समय तालिका)') . ' · ' . $en . ', ~' . $hm . ' min (timetable)' . "\n" : $en . "\n")
                    . ($bus !== '' ? ($hi ? 'बस नं. ' . $bus . ' याद रखें · Remember bus ' : 'बस नं. ' . $bus . ' याद राख्नुहोस् · Remember bus ') . $bus : '');
                return [$title, $body];

            case 'halt_end':
                $left = (int) ($v['leftMin'] ?? self::HALT_END_BEFORE_MIN);
                $title = $hi ? '⏱️ बस जल्दी चलेगी — बस में लौटें · Bus leaves soon' : '⏱️ बस चाँडै हिँड्छ — बसमा फर्कनुहोस् · Bus leaves soon';
                $body = ($hi ? 'करीब ' . $left . ' मिनट (अनुमान)' : 'करिब ' . $left . ' मिनेट (अनुमान)') . ' · ~' . $left . ' min (estimate)'
                    . ((string) ($v['name'] ?? '') !== '' ? ' · ' . $v['name'] : '') . "\n"
                    . ($hi ? 'कृपया बस में वापस आएँ · Please come back to the bus' : 'कृपया बसमा फर्कनुहोस् · Please come back to the bus');
                return [$title, $body];

            case 'border_near':
                $e = self::about((int) ($v['eta'] ?? 30));
                $title = $hi ? '🛂 बॉर्डर नज़दीक · Border near: ID तैयार रखें' : '🛂 बोर्डर नजिक · Border near: ID तयार राख्नुहोस्';
                $body = (string) ($v['name'] ?? '') . ($hi ? ' करीब ' . $e . ' मिनट में' : ' करिब ' . $e . ' मिनेटमा') . ' · in ~' . $e . ' min (estimate)' . "\n"
                    . ($hi ? 'फोटो ID हाथ में रखें · Keep your photo ID in hand' : 'फोटो ID हातमा राख्नुहोस् · Keep your photo ID in hand');
                return [$title, $body];

            case 'drop_near':
                $e = self::about((int) ($v['eta'] ?? 10));
                $name = (string) ($v['name'] ?? '');
                $title = $hi ? '📍 उतरने की जगह नज़दीक · Your stop is near' : '📍 ओर्लने ठाउँ नजिक · Your stop is near';
                $body = $name . ($hi ? ' करीब ' . $e . ' मिनट में' : ' करिब ' . $e . ' मिनेटमा') . ' · in ~' . $e . ' min (estimate)' . "\n"
                    . ($hi ? 'सामान तैयार रखें · Keep your bags ready' : 'सामान तयार राख्नुहोस् · Keep your bags ready');
                return [$title, $body];

            case 'board_1h':
                /* ops3 (owner 1 Dec): "chadne bela aaunu bhanda 1 ghanta agadi yaad dilaune" + the pickup place */
                $m     = self::about((int) ($v['min'] ?? 60));
                $stop  = trim((string) ($v['stop'] ?? ''));
                $gps   = ($v['basis'] ?? '') === 'gps';
                $how   = $gps ? 'GPS अनुमान' : ($hi ? 'समय सारिणी अनुसार' : 'तालिका अनुसार');
                $howEn = $gps ? 'GPS estimate' : 'by timetable';
                $title = $hi ? '⏰ आपकी बस करीब ' . $m . ' मिनट में · Your bus in ~' . $m . ' min'
                             : '⏰ तपाईंको बस करिब ' . $m . ' मिनेटमा · Your bus in ~' . $m . ' min';
                $map   = (string) ($v['map'] ?? '');
                $body  = ($stop !== '' ? '🚏 ' . $stop . ' (' . $how . ' · ' . $howEn . ')' . "\n" : '')
                    . ($map !== '' ? '📍 ' . $map . "\n" : '')
                    . ($hi ? 'ID और सामान तैयार रखें, स्टॉप पर समय से पहुँचें · Keep ID and bags ready, reach the stop early'
                           : 'ID र सामान तयार राख्नुहोस्, स्टपमा समयमै पुग्नुहोस् · Keep ID and bags ready, reach the stop early');
                return [$title, $body];

            case 'reached':
                $name = (string) ($v['name'] ?? '');
                $title = $hi ? '🏁 बस पहुँच गई: ' . $name . ' · Bus reached' : '🏁 बस पुग्यो: ' . $name . ' · Bus reached';
                $body = $hi ? 'सुरक्षित यात्रा के लिए धन्यवाद 🙏 · Thank you for travelling with us'
                            : 'सुरक्षित यात्राको लागि धन्यवाद 🙏 · Thank you for travelling with us';
                return [$title, $body];
        }
        return [Settings::getString('company_name', APP_NAME), $route];
    }

    /* =================================================================
     *  ops3 (owner 1 Dec): "board in about 1 hour" alarm for every waiting
     *  passenger - timetable time (+ the trip's delay) by default, the GPS
     *  ETA when the coach sends a fresh fix; always labelled which.
     * ================================================================= */

    /** Minutes before the pickup (board_1h_min, 30..120; default 60). */
    public static function board1hMin(): int
    {
        return max(30, min(120, Settings::getInt('board_1h_min', 60)));
    }

    /** "[23.171,72.623]" at the end of a stop label -> a Google Maps link to the pickup, else ''. */
    public static function stopMapUrl(string $label): string
    {
        if (preg_match('/\[\s*(-?\d{1,2}\.\d{3,})\s*,\s*(-?\d{1,3}\.\d{3,})\s*\]\s*$/u', trim($label), $m) !== 1) {
            return '';
        }
        $lat = (float) $m[1];
        $lng = (float) $m[2];
        if ($lat < 6 || $lat > 37.5 || $lng < 68 || $lng > 98) {
            return '';   // India + Nepal box only, never a wrong pin
        }
        return 'https://www.google.com/maps/search/?api=1&query=' . round($lat, 5) . ',' . round($lng, 5);
    }

    /**
     * @param list<array<string,mixed>>|null $rows  test override: candidate rows (bookings.* + leg fields)
     * @return array<string,mixed>
     */
    public static function boardingReminders(?int $now = null, ?array $rows = null): array
    {
        $now = $now ?? time();
        if (!self::enabled() || !self::on('board_1h')) {
            return ['skipped' => 'board_1h off'];
        }
        if (!self::available()) {
            return ['skipped' => 'journey_notices missing'];
        }
        $target = self::board1hMin();
        $lo = $target - 5;
        $hi = $target + 5;
        $res = ['checked' => 0, 'due' => 0, 'sent' => 0, 'push' => 0, 'wa' => 0, 'none' => 0, 'gps' => 0, 'timetable' => 0, 'events' => []];
        $rows = $rows ?? self::boardCandidates($now);
        foreach ($rows as $r) {
            $res['checked']++;
            $pick = Boarding::pickupTs((string) $r['leg_date'], (string) ($r['boarding_stop'] ?? ''),
                $r['boarding_time'] !== null ? (string) $r['boarding_time'] : null, (string) ($r['eff_dep_time'] ?? $r['dep_time']),
                (string) $r['dep_time'], (int) ($r['slot'] ?? 1), (int) $r['route_id']);
            if ($pick <= 0) {
                continue;
            }
            $pick += max(0, (int) ($r['delay_minutes'] ?? 0)) * 60;
            $min = (int) floor(($pick - $now) / 60);
            /* far from the window: no GPS lookup either. Up to 6 h AFTER the timetable time stays in:
               a coach running late (no delay typed by the office) reaches "1 hour away" by GPS only then. */
            if ($min < -360 || $min > $hi + 120) {
                continue;
            }
            $basis = 'timetable';
            $st = [];
            try {
                $st = self::status($r, $now);
                if (!empty($st['onBoard'])) {
                    continue;
                }
                if (!empty($st['live']) && ($st['etaMin'] ?? null) !== null) {
                    $min = (int) $st['etaMin'];
                    $basis = 'gps';
                } elseif (!empty($st['live']) && !empty($st['pickupPassed'])) {
                    continue;   // the coach is live and the pickup time is behind it: no "in 1 hour"
                }
            } catch (Throwable $e) {
                $st = [];
            }
            if ($min < $lo || $min > $hi) {
                continue;
            }
            $res['due']++;
            $res[$basis === 'gps' ? 'gps' : 'timetable']++;
            $stop = Boarding::stopDisplay((string) ($r['boarding_stop'] ?? ''));
            $ev = ['event' => 'board_1h', 'ekey' => 'b1h', 'vars' => [
                'min' => $min, 'basis' => $basis, 'stop' => (string) ($stop['name'] ?? ''),
                'map' => self::stopMapUrl((string) ($r['boarding_stop'] ?? '')),
            ]];
            self::fire($r, $st, (int) $r['schedule_id'], $ev, $now, $res);
        }
        unset($res['said']);
        return $res;
    }

    /**
     * Confirmed bookings whose main leg travels yesterday..tomorrow on a departure that is not
     * cancelled / arrived and of which nobody boarded yet: bookings.* + the leg fields pickupTs needs.
     *
     * @return list<array<string,mixed>>
     */
    private static function boardCandidates(int $now): array
    {
        return Database::fetchAll(
            "SELECT b.*, bl.schedule_id, bl.travel_date AS leg_date, bl.boarding_stop, bl.boarding_time,
                    s.route_id, s.slot, s.delay_minutes, COALESCE(s.dep_time_override, r.dep_time) AS eff_dep_time, r.dep_time
               FROM bookings b
               JOIN booking_legs bl ON bl.booking_id = b.id
                AND bl.id = (SELECT l2.id FROM booking_legs l2 WHERE l2.booking_id = b.id
                              ORDER BY (l2.leg_type = 'outbound') DESC, l2.id ASC LIMIT 1)
               JOIN schedules s ON s.id = bl.schedule_id
               JOIN routes r ON r.id = s.route_id
              WHERE b.status = 'confirmed'
                AND bl.travel_date BETWEEN :d0 AND :d1
                AND COALESCE(s.status, '') NOT IN ('cancelled', 'arrived', 'completed')
                AND NOT EXISTS (SELECT 1 FROM booking_passengers bp WHERE bp.booking_id = b.id AND bp.boarded_at IS NOT NULL)
              ORDER BY b.id LIMIT 3000",
            ['d0' => date('Y-m-d', $now - 86400), 'd1' => date('Y-m-d', $now + 86400)]
        );
    }

    /* =================================================================
     *  ops1 (owner 30 Nov): announcements a PERSON sends - the crew from
     *  the driver app, the office / a counter from Bus Control
     * ================================================================= */

    public const ANN_TABLE     = 'trip_announcements';
    public const ANN_DEDUPE_S  = 300;   // same trip + kind + minutes within 5 min = one announcement
    public const ANN_DAY_MAX   = 12;    // per departure per day
    public const ANN_TEXT_MAX  = 160;
    public const ANN_HOURS     = 6;     // the track page shows the last 6 h
    public const ANN_VIBRATE   = [600, 200, 600, 200, 600, 200, 1200];   // longer than the GPS notices: a person is calling

    /**
     * ops1: key => [icon, Nepali, English, Hindi, minute chips, max minutes, push TTL s].
     * Order = the order of the chips in the driver app and on Bus Control.
     */
    public const ANN_KINDS = [
        'meal'       => ['🍛', 'खाना बिसौनी',        'Meal stop',        'भोजन विराम',       [20, 30, 45, 60],             120, 1800],
        'tea'        => ['☕', 'चिया बिसौनी',         'Tea stop',         'चाय विराम',        [10, 15, 20],                 120, 1800],
        'toilet'     => ['🚻', 'शौचालय बिसौनी',      'Toilet stop',      'शौचालय विराम',    [5, 10, 15],                  120, 1800],
        'fuel'       => ['⛽', 'इन्धन भर्दै',          'Fuel stop',        'ईंधन विराम',       [10, 15, 20],                 120, 1800],
        'late'       => ['⏰', 'बस ढिला',              'Bus late',         'बस देर से',        [15, 30, 45, 60, 90, 120],    600, 3600],
        'board_back' => ['🚌', 'बसमा फर्कनुहोस्',     'Back to the bus',  'बस में लौटें',     [2, 5, 10],                   60,  600],
        'border'     => ['🛂', 'बोर्डर आइपुग्यौं',     'At the border',    'बॉर्डर पहुँचे',    [],                           0,   1800],
        'halt_over'  => ['✅', 'बिसौनी सकियो',        'Halt over',        'विराम खत्म',       [],                           0,   900],
        'custom'     => ['📢', 'अरू सूचना',           'Other notice',     'अन्य सूचना',       [],                           0,   3600],
    ];

    /** ops1: these concern the people ON the coach (with GPS / boarding data; without it everyone - the crew is on the bus). */
    public const ANN_ONBOARD = ['meal', 'tea', 'toilet', 'fuel', 'board_back', 'halt_over', 'border'];

    /** ops1: who sent it, as the passenger reads it (never the person's name on a public page). */
    public const ANN_BY = [
        'crew'    => ['बस स्टाफ', 'Bus crew', 'बस स्टाफ़'],
        'office'  => ['कार्यालय', 'Office', 'ऑफ़िस'],
        'counter' => ['कार्यालय (काउन्टर)', 'Office (counter)', 'ऑफ़िस (काउंटर)'],
    ];

    /** ops1 review: "the bus stops here" kinds - at night (journey_night_silent_on, 23:00-05:00) they arrive SILENT,
        like journey1's halt_next / halt_on, and never by WhatsApp: a sleeping coach is not rung for a tea stop.
        late / board_back / border / custom still ring at night - the passenger has to act on those. */
    public const ANN_QUIET = ['meal', 'tea', 'toilet', 'fuel', 'halt_over'];

    /** ops1 review: the office / a counter announce only on a departure still on the road - travel date today or
        up to this many days back (r2 leaves 13:00 and reaches 00:39 two days later), never cancelled / arrived. */
    public const ANN_STAFF_DAYS = 2;

    /** ops1 review: a journey1 GPS notice a person already said moments ago - [announcement kinds, seconds]. The
        cron still claims it (halt_end keeps its clock) but does not ring the phone a second time for the same stop.
        (Not halt_next: "the next meal halt in ~15 min" after the crew's roadside tea stop is new news.) */
    public const ANN_COVERS = [
        'halt_on'     => [['meal', 'tea', 'toilet', 'fuel'], 900],
        'halt_end'    => [['board_back', 'halt_over'], 600],
        'border_near' => [['border'], 1800],
    ];

    /** ops1: trip_announce_on (default ON; the migration also seeds it). */
    public static function announceOn(): bool
    {
        return Settings::getBool('trip_announce_on', true);
    }

    /** ops1: trip_announcements exists (database/upgrade-2026-11-30-ops1-announce.sql). Cached; false on any error. */
    public static function annAvailable(): bool
    {
        if (self::$hasAnnTable === null) {
            try {
                self::$hasAnnTable = (int) Database::scalar(
                    "SELECT COUNT(*) FROM information_schema.TABLES WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'trip_announcements'",
                    [], 0
                ) === 1;
            } catch (Throwable $e) {
                self::$hasAnnTable = false;
            }
        }
        return self::$hasAnnTable && self::available();
    }

    /**
     * ops1: the chips for the driver app (api/driver.php me.crew.announceKinds) and Bus Control.
     *
     * @return list<array{key:string, ne:string, en:string, hi:string, icon:string, minutes:list<int>}>
     */
    public static function announceKinds(): array
    {
        $out = [];
        foreach (self::ANN_KINDS as $k => $v) {
            $out[] = ['key' => $k, 'ne' => $v[1], 'en' => $v[2], 'hi' => $v[3], 'icon' => $v[0], 'minutes' => $v[4]];
        }
        return $out;
    }

    /**
     * ops1: why this free text may not go to passengers, or null when it may.
     * 'long' (> 160 chars), 'link' (a web / WhatsApp / Telegram link, a domain, an e-mail),
     * 'phone' (8+ digits in a row, Devanagari digits too, spaces / dashes / dots between).
     * Passengers must never get a number or a link they could be cheated with.
     */
    public static function textProblem(string $text): ?string
    {
        if (mb_strlen($text) > self::ANN_TEXT_MAX) {
            return 'long';
        }
        $flat = strtr($text, ['०' => '0', '१' => '1', '२' => '2', '३' => '3', '४' => '4', '५' => '5', '६' => '6', '७' => '7', '८' => '8', '९' => '9']);
        if (preg_match('~(?:https?:|ftp:|www\.|wa\.me|t\.me|bit\.ly|://|[\p{L}\p{N}._%+-]+@[\p{L}\p{N}.-]+\.[a-z]{2,}|\b[a-z0-9][a-z0-9-]*\.(?:com|in|net|org|np|io|me|ly|co|app|link|xyz|info|biz|site|online|shop|store|live|page|gl|to|cc|tk|ml|ga|cf)\b)~iu', $flat) === 1) {
            return 'link';
        }
        if (preg_match('/(?:\+?\d[\s\-.()\/]*){8,}/u', $flat) === 1) {
            return 'phone';
        }
        return null;
    }

    /** ops1: control characters out, spaces collapsed, then the textProblem() rules (AnnounceRefused 422). */
    public static function cleanText(string $text): string
    {
        $t = preg_replace('/[\x00-\x1F\x7F\x{200B}-\x{200F}\x{202A}-\x{202E}\x{2066}-\x{2069}]+/u', ' ', $text) ?? '';
        $t = trim(preg_replace('/\s+/u', ' ', $t) ?? '');
        $why = self::textProblem($t);
        if ($why === 'long') {
            throw new AnnounceRefused('सूचना छोटो लेख्नुहोस् (१६० अक्षर) · Keep it short: 160 characters at most.', 422);
        }
        if ($why === 'link') {
            throw new AnnounceRefused('सूचनामा लिङ्क राख्न मिल्दैन · No links in a passenger notice.', 422);
        }
        if ($why === 'phone') {
            throw new AnnounceRefused('सूचनामा फोन नम्बर राख्न मिल्दैन · No phone numbers in a passenger notice.', 422);
        }
        return $t;
    }

    /**
     * ops1: whose trips may this staff login announce on?
     *   office  - superadmin / manager / operations / support / official, or a role with schedules.manage: every trip
     *   agent   - only departures carrying a confirmed ticket they sold (Auth::bookingScopeAdminId rule)
     *   desk    - a counter: only departures carrying a confirmed ticket of their desk (CounterDesk::forAdmin,
     *             CounterDesk::scopeClause); a counter with no desk = none
     *   none    - viewer / scanner / accountant / anyone else
     *
     * @param array<string,mixed> $admin  an admins row (Auth::admin())
     * @return array{kind:string, id:int, desk:string}
     */
    public static function staffScope(array $admin): array
    {
        $id   = (int) ($admin['id'] ?? 0);
        $role = (string) ($admin['role'] ?? '');
        if ($id <= 0 || $role === '') {
            return ['kind' => 'none', 'id' => $id, 'desk' => ''];
        }
        if ($role === 'agent') {
            return ['kind' => 'agent', 'id' => $id, 'desk' => ''];
        }
        if ($role === 'counter') {
            require_once __DIR__ . '/counterdesk.php';
            $d = strtoupper(trim((string) CounterDesk::forAdmin($id)['code']));
            return ['kind' => $d !== '' ? 'desk' : 'none', 'id' => $id, 'desk' => $d];
        }
        $perms = is_array($admin['permissions'] ?? null) ? $admin['permissions'] : [];
        if (in_array($role, ['superadmin', 'manager', 'operations', 'support', 'official'], true)
            || in_array('schedules.manage', array_merge(Auth::rolePermissions($role), $perms), true)) {
            return ['kind' => 'office', 'id' => $id, 'desk' => ''];
        }
        return ['kind' => 'none', 'id' => $id, 'desk' => ''];
    }

    /**
     * ops1: of these departures, the ones this login may announce on (one query for a whole Bus Control day).
     *
     * @param list<int> $scheduleIds
     * @return array<int,true>
     */
    public static function staffMayAnnounceOn(array $admin, array $scheduleIds): array
    {
        $ids = array_values(array_unique(array_filter(array_map('intval', $scheduleIds), static fn(int $i): bool => $i > 0)));
        if ($ids === []) {
            return [];
        }
        $s = self::staffScope($admin);
        if ($s['kind'] === 'office') {
            return array_fill_keys($ids, true);
        }
        if ($s['kind'] === 'none') {
            return [];
        }
        $in = implode(',', $ids);
        if ($s['kind'] === 'agent') {
            $rows = Database::fetchAll(
                "SELECT DISTINCT bl.schedule_id FROM booking_legs bl JOIN bookings b ON b.id = bl.booking_id
                  WHERE bl.schedule_id IN ($in) AND b.status = 'confirmed' AND b.sold_by_admin_id = :a",
                ['a' => $s['id']]
            );
        } else {
            require_once __DIR__ . '/counterdesk.php';
            $rows = Database::fetchAll(
                "SELECT DISTINCT bl.schedule_id FROM booking_legs bl JOIN bookings b ON b.id = bl.booking_id
                  WHERE bl.schedule_id IN ($in) AND b.status = 'confirmed' AND " . CounterDesk::scopeClause('b'),
                ['deskScope' => $s['desk']]
            );
        }
        $out = [];
        foreach ($rows as $r) {
            $out[(int) $r['schedule_id']] = true;
        }
        return $out;
    }

    public static function staffMayAnnounce(array $admin, int $scheduleId): bool
    {
        return isset(self::staffMayAnnounceOn($admin, [$scheduleId])[$scheduleId]);
    }

    /**
     * ops1 review: may this staff login's "late" announcement also re-time the departure
     * (schedules.delay_minutes)? Only where admin/trips.php set_delay is allowed - a super-admin or
     * schedules.manage (Auth::can's rule on this admins row). An agent / a counter / support tells the
     * passengers, but never moves the bus for everyone (their 'late' set the delay before this fix).
     *
     * @param array<string,mixed> $admin  an admins row (Auth::admin())
     */
    public static function staffMaySetDelay(array $admin): bool
    {
        $role = (string) ($admin['role'] ?? '');
        if ($role === 'superadmin') {
            return true;
        }
        if ($role === '' || (int) ($admin['id'] ?? 0) <= 0) {
            return false;
        }
        $perms = is_array($admin['permissions'] ?? null) ? $admin['permissions'] : [];
        return in_array('schedules.manage', array_merge(Auth::rolePermissions($role), $perms), true);
    }

    /**
     * ops1: does this passenger hear this announcement, and are they still waiting for the coach?
     * Pure (reads only the WhereIs::status() answer). With a live GPS fix: someone already set down,
     * or passed by the coach without boarding, hears nothing; the on-board kinds go to the people on
     * board only. Without GPS / boarding data everyone hears it (the crew is on the bus and knows).
     *
     * @return array{go:bool, waiting:bool}
     */
    public static function annRecipient(string $kind, array $st): array
    {
        $prog = is_array($st['progress'] ?? null) ? $st['progress'] : [];
        $live = !empty($st['live']) && ($prog['source'] ?? '') === 'gps';
        $tl   = is_array($st['timeline'] ?? null) ? $st['timeline'] : [];
        $boardPassed = null;
        $dropPassed  = false;
        foreach ($tl as $r) {
            if (($r['mine'] ?? '') === 'board') { $boardPassed = !empty($r['passed']); }
            if (($r['mine'] ?? '') === 'drop' && !empty($r['passed'])) { $dropPassed = true; }
        }
        if (!$live) {
            return ['go' => true, 'waiting' => empty($st['pickupPassed']) && empty($st['onBoard'])];
        }
        $onBoard = !empty($st['onBoard']);
        if ($dropPassed && !$onBoard) {
            return ['go' => false, 'waiting' => false];   // already set down
        }
        if (!$onBoard && (!empty($st['passed']) || $boardPassed === true)) {
            return ['go' => false, 'waiting' => false];   // the coach went past their stop without them: the office calls, not a notice
        }
        $waiting = !$onBoard;
        if (in_array($kind, self::ANN_ONBOARD, true)) {
            return ['go' => $onBoard, 'waiting' => false];
        }
        return ['go' => true, 'waiting' => $waiting];
    }

    /**
     * ops1: the announcement's words. Nepali first + English (Hindi + English for 'hi' phones),
     * the sender's role on its own line, then the tap line.
     *
     * @return array{0:string, 1:string} [title, body]
     */
    public static function annCopy(string $kind, ?int $minutes, string $text, string $byType, string $lang = 'ne'): array
    {
        $hi = $lang === 'hi';
        $k  = self::ANN_KINDS[$kind] ?? self::ANN_KINDS['custom'];
        $m  = $minutes !== null && $minutes > 0 ? $minutes : null;
        $ic = $k[0];
        $local = $hi ? $k[3] : $k[1];
        switch ($kind) {
            case 'meal':
            case 'tea':
            case 'toilet':
            case 'fuel':
                $title = $m !== null
                    ? $ic . ' ' . $local . ' — ' . ($hi ? $m . ' मिनट रुकेगी' : $m . ' मिनेट रोकिन्छ') . ' · ' . $k[2] . ' — ' . $m . ' min'
                    : $ic . ' ' . $local . ' · ' . $k[2];
                break;
            case 'late':
                $mm = $m ?? 0;
                $title = $hi ? '⏰ बस करीब ' . $mm . ' मिनट देर से · About ' . $mm . ' min late'
                             : '⏰ बस करिब ' . $mm . ' मिनेट ढिला · About ' . $mm . ' min late';
                break;
            case 'board_back':
                $title = $m !== null
                    ? ($hi ? '🚌 बस में लौटें — ' . $m . ' मिनट में चलेगी · Back to the bus — leaves in ' . $m . ' min'
                           : '🚌 बसमा फर्कनुहोस् — ' . $m . ' मिनेटमा हिँड्छ · Back to the bus — leaves in ' . $m . ' min')
                    : ($hi ? '🚌 बस में लौटें — बस चलने वाली है · Back to the bus now'
                           : '🚌 बसमा फर्कनुहोस् — बस हिँड्दैछ · Back to the bus now');
                break;
            case 'border':
                $title = $hi ? '🛂 बॉर्डर पहुँच गए — ID तैयार रखें · At the border: keep your ID ready'
                             : '🛂 बोर्डर आइपुग्यौं — ID तयार राख्नुहोस् · At the border: keep your ID ready';
                break;
            case 'halt_over':
                $title = $hi ? '✅ विराम खत्म — बस चल रही है · Halt over, the bus is moving'
                             : '✅ बिसौनी सकियो — बस हिँड्दैछ · Halt over, the bus is moving';
                break;
            default:
                $title = $byType === 'crew'
                    ? ($hi ? '📢 बस से सूचना · Notice from the bus' : '📢 बसबाट सूचना · Notice from the bus')
                    : ($hi ? '📢 ऑफ़िस की सूचना · Notice from the office' : '📢 कार्यालयको सूचना · Notice from the office');
        }
        $by   = self::ANN_BY[$byType] ?? self::ANN_BY['office'];
        $tap  = $hi ? 'लाइव देखने के लिए दबाएँ · Tap to watch live' : 'लाइभ हेर्न थिच्नुहोस् · Tap to watch live';
        $body = ($text !== '' ? $text . "\n" : '') . '— ' . ($hi ? $by[2] : $by[0]) . ' · ' . $by[1] . "\n" . $tap;
        return [$title, $body];
    }

    /**
     * ops1 SHARED CONTRACT: one announcement for one departure, sent by a named person.
     *
     * ops1 review: office / counter senders only on a departure still on the road (ANN_STAFF_DAYS, not arrived);
     * 'late' re-times the departure only for the crew (driver_delay_to_schedule) or by.delay = true
     * (staffMaySetDelay: super-admin / schedules.manage); meal / tea / toilet / fuel / halt over are silent at night.
     *
     * @param array{type:string, id:int, name:string, delay?:bool} $by  crew (drivers.id) | office | counter (admins.id)
     * @return array{sent:int, push:int, wa:int, none:int, id:int, dup?:bool, audience?:int, delaySet?:bool, told?:int}
     * @throws AnnounceRefused  getCode() = the HTTP status (404 / 409 / 422 / 429 / 503)
     */
    public static function announce(int $scheduleId, string $kind, ?int $minutes, string $text, array $by, ?int $now = null): array
    {
        $now = $now ?? time();
        /* ops1 review (1 Dec): every passenger is pushed inside this request (up to ~12 s per phone);
           a full coach must not be cut off half-way by PHP's time limit or the sender closing the app. */
        if (PHP_SAPI !== 'cli') {
            @ignore_user_abort(true);
            @set_time_limit(180);
        }
        if (!self::announceOn()) {
            throw new AnnounceRefused('यात्रु सूचना अफिसले बन्द गरेको छ · Passenger announcements are switched off by the office.', 503);
        }
        if (!self::annAvailable()) {
            throw new AnnounceRefused('Not set up on this server yet (database/upgrade-2026-11-30-ops1-announce.sql).', 503);
        }
        if (!isset(self::ANN_KINDS[$kind])) {
            throw new AnnounceRefused('कुन सूचना? छान्नुहोस् · Pick what to announce.', 422);
        }
        $byType = (string) ($by['type'] ?? '');
        $byId   = (int) ($by['id'] ?? 0);
        $byName = trim((string) ($by['name'] ?? ''));
        if (!isset(self::ANN_BY[$byType]) || $byId <= 0 || $byName === '') {
            // REALISTIC ONLY: an announcement always has a real, named sender
            throw new AnnounceRefused('पठाउने को हो थाहा भएन · The sender is not known.', 422);
        }
        $max = (int) self::ANN_KINDS[$kind][5];
        if ($max <= 0) {
            $minutes = null;   // border / halt over / free text carry no minutes
        } elseif ($minutes !== null && ($minutes < 1 || $minutes > $max)) {
            throw new AnnounceRefused('मिनेट मिलेन (१–' . $max . ') · Minutes must be 1-' . $max . '.', 422);
        }
        if ($kind === 'late' && $minutes === null) {
            throw new AnnounceRefused('कति मिनेट ढिला? · How many minutes late?', 422);
        }
        $text = self::cleanText($text);
        if ($kind === 'custom' && $text === '') {
            throw new AnnounceRefused('सूचना लेख्नुहोस् · Type the notice.', 422);
        }
        $s = Database::fetch('SELECT id, status, travel_date, delay_minutes, delay_note FROM schedules WHERE id = :s', ['s' => $scheduleId]);
        if ($s === null) {
            throw new AnnounceRefused('ट्रिप भेटिएन · Trip not found.', 404);
        }
        if ((string) $s['status'] === 'cancelled') {
            throw new AnnounceRefused('यो ट्रिप रद्द छ · This trip is cancelled.', 409);
        }
        if ($byType !== 'crew') {
            /* ops1 review: the office / a counter only on a departure still on the road (the Bus Control panel's
               days) - the API took ANY schedule id, so an agent could ring next week's or last month's passengers.
               The crew is held by its own running trip instead (api/driver.php). */
            $td    = substr((string) $s['travel_date'], 0, 10);
            $today = date('Y-m-d', $now);
            if ((string) $s['status'] === 'arrived' || $td > $today || $td < addDaysISO($today, -self::ANN_STAFF_DAYS)) {
                throw new AnnounceRefused('यो बस अहिले बाटोमा छैन — आज र पछिल्ला ' . self::ANN_STAFF_DAYS . ' दिनका यात्रा मात्र · '
                    . 'This bus is not on the road now: today\'s and the last ' . self::ANN_STAFF_DAYS . ' days\' departures only.', 409);
            }
        }

        /* dedupe + daily cap + the row, under the schedule's row lock (two taps at once = one announcement) */
        $at  = date('Y-m-d H:i:s', $now);
        $row = Database::transaction(static function () use ($scheduleId, $kind, $minutes, $text, $byType, $byId, $byName, $now, $at): array {
            Database::fetchForUpdate('SELECT id FROM schedules WHERE id = :s', ['s' => $scheduleId]);
            $dup = Database::fetch(
                'SELECT id, sent, push, wa FROM ' . self::ANN_TABLE . '
                  WHERE schedule_id = :s AND kind = :k AND minutes <=> :m AND created_at >= :since AND created_at <= :at'
                  . ($kind === 'custom' ? ' AND text <=> :t' : '') . '
                  ORDER BY id DESC LIMIT 1',
                ['s' => $scheduleId, 'k' => $kind, 'm' => $minutes, 'since' => date('Y-m-d H:i:s', $now - self::ANN_DEDUPE_S), 'at' => $at]
                + ($kind === 'custom' ? ['t' => $text !== '' ? $text : null] : [])
            );
            if ($dup !== null) {
                return ['dup' => true, 'id' => (int) $dup['id'], 'sent' => (int) $dup['sent'], 'push' => (int) $dup['push'], 'wa' => (int) $dup['wa']];
            }
            $today = (int) Database::scalar(
                'SELECT COUNT(*) FROM ' . self::ANN_TABLE . ' WHERE schedule_id = :s AND created_at >= :d0 AND created_at < :d1',
                ['s' => $scheduleId, 'd0' => date('Y-m-d 00:00:00', $now), 'd1' => date('Y-m-d 00:00:00', $now + 86400)], 0
            );
            if ($today >= self::ANN_DAY_MAX) {
                throw new AnnounceRefused('आजको लागि धेरै सूचना पठाइसकियो (' . self::ANN_DAY_MAX . ') · Enough announcements for this trip today (' . self::ANN_DAY_MAX . ').', 429);
            }
            $id = Database::insert(self::ANN_TABLE, [
                'schedule_id' => $scheduleId, 'kind' => $kind, 'minutes' => $minutes, 'text' => $text !== '' ? $text : null,
                'by_type' => $byType, 'by_id' => $byId, 'by_name' => mb_substr($byName, 0, 120), 'created_at' => $at,
            ]);
            return ['dup' => false, 'id' => $id];
        });
        if ($row['dup']) {
            return ['sent' => $row['sent'], 'push' => $row['push'], 'wa' => $row['wa'], 'none' => 0, 'id' => $row['id'], 'dup' => true];
        }
        $annId = (int) $row['id'];
        $who   = $byType . ' #' . $byId . ' ' . $byName;

        /* late = the trip's delay too (the same fields the driver's "Dhilo" tap and admin/trips.php set_delay write).
           ops1 review: only where the sender may re-time the bus - the crew under driver_delay_to_schedule (the
           switch TripEvents::feedDelay obeys), the office with schedules.manage (by.delay = staffMaySetDelay, the
           set_delay rule). An agent / a counter tells the passengers; the departure itself stays as the office set it. */
        $setDelay = $kind === 'late'
            && ($byType === 'crew' ? Settings::getBool('driver_delay_to_schedule', true) : !empty($by['delay']));
        if ($setDelay) {
            $noteOut = $text !== '' ? mb_substr($text, 0, 255) : null;
            Database::update('schedules', ['delay_minutes' => $minutes, 'delay_note' => $noteOut], 'id = :id', ['id' => $scheduleId]);
            Logger::audit('trip.set_delay', 'schedule', (string) $scheduleId,
                ['delay_minutes' => (int) $s['delay_minutes'], 'delay_note' => $s['delay_note']],
                ['delay_minutes' => $minutes, 'delay_note' => $noteOut], 'ops1 announcement #' . $annId . ' · ' . $who);
        }

        $res = ['sent' => 0, 'push' => 0, 'wa' => 0, 'none' => 0, 'id' => $annId, 'audience' => 0, 'delaySet' => $setDelay];
        $list = [];
        foreach (self::annBookingsOn($scheduleId) as [$b, $main]) {
            /* ops1 review: a return ticket riding this departure is a passenger of it too (bookingsOn() dropped it);
               its status describes the OTHER leg, so for it no position is known - heard like "no GPS" */
            $st = [];
            if ($main) {
                try {
                    $st = self::status($b, $now);
                } catch (Throwable $e) {
                    $st = [];
                }
            }
            $r = self::annRecipient($kind, $st);
            if ($r['go']) {
                $list[] = [$b, $r['waiting']];
            }
        }
        if ($kind === 'late') {
            usort($list, static fn(array $x, array $y): int => (int) $y[1] <=> (int) $x[1]);   // waiting first (stable)
        }
        foreach ($list as [$b, $waiting]) {
            $bid = (int) $b['id'];
            $claimed = Database::insertIgnore(self::TABLE, [
                'booking_id' => $bid, 'schedule_id' => $scheduleId, 'event' => 'ann', 'ekey' => (string) $annId, 'created_at' => $at,
            ]);
            if ($claimed === 0) {
                continue;
            }
            if ($kind === 'late') {
                /* the GPS / delay-tap "late" notice of this 30-min bucket is now said: never a second ring for it */
                $lk  = 'b' . intdiv((int) $minutes, 30);
                $pre = Database::insertIgnore(self::TABLE, [
                    'booking_id' => $bid, 'schedule_id' => $scheduleId, 'event' => 'late', 'ekey' => $lk,
                    'channels' => 'ann', 'ok' => 1, 'detail' => 'said by announcement #' . $annId, 'created_at' => $at, 'sent_at' => $at,
                ]);
                /* ops1 review: ...and the other way round - the driver's "Dhilo" tap (onDelay) or an earlier "late"
                   rang this same half hour moments ago, then "Tell passengers -> late": one ring, not two. The
                   words still show on the track page (WhereIs announcements). */
                if ($pre === 0 && self::toldSince($bid, $scheduleId, 'late', $lk, $now - self::ANN_DEDUPE_S)) {
                    try {
                        Database::update(self::TABLE, ['channels' => 'late', 'ok' => 1, 'detail' => 'the late notice of this half hour rang moments ago',
                            'sent_at' => $at], 'id = :i', ['i' => $claimed]);
                    } catch (Throwable $e) {
                    }
                    $res['audience']++;
                    $res['sent']++;
                    $res['told'] = ($res['told'] ?? 0) + 1;
                    continue;
                }
            }
            $res['audience']++;
            $d = self::annDeliver($b, $kind, $minutes, $text, $byType, $now);
            try {
                Database::update(self::TABLE, [
                    'channels' => $d['channels'], 'ok' => $d['ok'] ? 1 : 0,
                    'detail'   => mb_substr($d['detail'], 0, 191), 'sent_at' => $at,
                ], 'id = :i', ['i' => $claimed]);
            } catch (Throwable $e) {
            }
            $res['sent'] += $d['ok'] ? 1 : 0;
            $res[$d['channels'] === 'push' ? 'push' : ($d['channels'] === 'wa' ? 'wa' : 'none')]++;
        }
        try {
            Database::update(self::ANN_TABLE, ['sent' => $res['sent'], 'push' => $res['push'], 'wa' => $res['wa']], 'id = :i', ['i' => $annId]);
        } catch (Throwable $e) {
        }
        Logger::audit('trip.announce', 'schedule', (string) $scheduleId, null,
            ['id' => $annId, 'kind' => $kind, 'minutes' => $minutes, 'text' => $text, 'sent' => $res['sent'], 'audience' => $res['audience']], $who);
        return $res;
    }

    /**
     * ops1: one passenger, one announcement - push that rings (the trip's one updating notice),
     * else free WhatsApp inside the 24 h window (journey_wa_fallback_on). Never a paid template.
     *
     * @return array{channels:string, ok:bool, detail:string}
     */
    private static function annDeliver(array $b, string $kind, ?int $minutes, string $text, string $byType, int $now): array
    {
        $pnr = (string) ($b['pnr'] ?? '');
        /* ops1 review: a meal / tea / toilet / fuel stop or "halt over" at night arrives silent (journey1's night rule) */
        $silent = in_array($kind, self::ANN_QUIET, true) && self::isNight($now);
        $p   = self::annPayload($kind, $minutes, $text, $byType, $pnr, 'ne', $silent);
        $hi  = self::annPayload($kind, $minutes, $text, $byType, $pnr, 'hi', $silent);
        $opt = [
            'urgency' => $silent ? 'normal' : 'high',
            'topic'   => 'shg-trip-' . $pnr,
            /* a family phone hears the delay, not the meal stop. ops1 review: nor the crew's free text ("पानी बोतल
               सिटमा छ" rang a parent at home at 1 am) - journey1's FAMILY_EVENTS rule: the family hears progress only */
            'skipVia' => $kind === 'late' ? [] : ['track'],
            'byLang'  => ['hi' => ['title' => $hi['title'], 'body' => $hi['body'], 'lang' => 'hi', 'actions' => $hi['actions']]],
        ];
        $ttl = (int) (self::ANN_KINDS[$kind][6] ?? 1800);
        try {
            $push = self::$pushFn !== null
                ? (self::$pushFn)((int) $b['id'], $p, 'jn_ann_' . $kind, $ttl, $opt)
                : WebPush::sendToBooking((int) $b['id'], $p, 'jn_ann_' . $kind, $ttl, $opt);
        } catch (Throwable $e) {
            $push = ['sent' => 0, 'failed' => 1, 'skipped' => 0];
        }
        if ((int) ($push['sent'] ?? 0) > 0) {
            return ['channels' => 'push', 'ok' => true, 'detail' => 'push ' . (int) $push['sent']];
        }
        if (!Settings::getBool('journey_wa_fallback_on', true)) {
            return ['channels' => 'none', 'ok' => false, 'detail' => 'no push; WhatsApp fallback off'];
        }
        if ($silent) {
            return ['channels' => 'none', 'ok' => false, 'detail' => 'no push; night - no WhatsApp for a halt notice'];
        }
        $phone = (string) ($b['contact_phone'] ?? '');
        if ($phone === '' || isPlaceholderPhone($phone)) {
            return ['channels' => 'none', 'ok' => false, 'detail' => 'no push; no phone'];
        }
        try {
            $open = self::$windowFn !== null ? (bool) (self::$windowFn)($phone) : self::metaWindowOpen($phone);
        } catch (Throwable $e) {
            $open = false;
        }
        if (!$open) {
            return ['channels' => 'none', 'ok' => false, 'detail' => 'no push; WhatsApp 24 h window closed'];
        }
        $meta = ['bookingId' => (int) $b['id'], 'event' => 'ann_' . $kind];
        $msg  = $p['title'] . "\n" . $p['body'] . "\n" . $p['url'];
        try {
            $ok = self::$waFn !== null ? (bool) (self::$waFn)($phone, $msg, $meta) : self::waFree($phone, $msg, $meta);
        } catch (Throwable $e) {
            $ok = false;
        }
        return $ok ? ['channels' => 'wa', 'ok' => true, 'detail' => 'wa free (24 h window)']
                   : ['channels' => 'none', 'ok' => false, 'detail' => 'no push; WhatsApp free text not sent'];
    }

    /**
     * ops1: the push of one announcement - the SAME tag as every journey notice of this ticket
     * (one notification per trip that replaces itself and rings again), a long buzz, and
     * "back to the bus" stays on screen until tapped.
     *
     * @return array<string,mixed>
     */
    public static function annPayload(string $kind, ?int $minutes, string $text, string $byType, string $pnr, string $lang = 'ne', bool $silent = false): array
    {
        [$title, $body] = self::annCopy($kind, $minutes, $text, $byType, $lang);
        $p = [
            'title'    => mb_substr($title, 0, 120),
            'body'     => mb_substr(trim($body), 0, 400),
            'url'      => Ticket::trackUrl($pnr),
            'tag'      => 'shg-trip-' . strtolower($pnr),
            'lang'     => $lang === 'hi' ? 'hi' : 'ne',
            'renotify' => true,
            'vibrate'  => self::ANN_VIBRATE,
            'actions'  => [['action' => 'open', 'title' => $lang === 'hi' ? 'देखें · Open' : 'हेर्नुहोस् · Open']],
        ];
        if ($silent) {
            $p['silent'] = true;   // ops1 review: a halt notice at night - on screen, no sound, no buzz (ANN_QUIET)
            unset($p['vibrate']);
        } elseif ($kind === 'board_back') {
            $p['requireInteraction'] = true;   // the passenger must not miss the coach
        }
        return $p;
    }

    /**
     * ops1: the latest announcements of one departure for Bus Control's history (who / when / reached).
     *
     * @return list<array{id:int, kind:string, minutes:?int, text:string, byType:string, byName:string, sent:int, push:int, wa:int, at:string}>
     */
    public static function annHistory(int $scheduleId, int $limit = 12): array
    {
        if (!self::annAvailable()) {
            return [];
        }
        $out = [];
        foreach (Database::fetchAll(
            'SELECT id, kind, minutes, text, by_type, by_name, sent, push, wa, created_at FROM ' . self::ANN_TABLE . '
              WHERE schedule_id = :s ORDER BY id DESC LIMIT ' . max(1, min(50, $limit)),
            ['s' => $scheduleId]
        ) as $r) {
            $out[] = [
                'id' => (int) $r['id'], 'kind' => (string) $r['kind'], 'minutes' => $r['minutes'] !== null ? (int) $r['minutes'] : null,
                'text' => (string) ($r['text'] ?? ''), 'byType' => (string) $r['by_type'], 'byName' => (string) $r['by_name'],
                'sent' => (int) $r['sent'], 'push' => (int) $r['push'], 'wa' => (int) $r['wa'], 'at' => (string) $r['created_at'],
            ];
        }
        return $out;
    }

    /* =================================================================
     *  Reads
     * ================================================================= */

    /**
     * Confirmed bookings whose MAIN leg (the one WhereIs::status() reads:
     * outbound first) is this departure. A return leg is left out - its
     * status would describe the outbound trip.
     *
     * @return list<array<string,mixed>>
     */
    private static function bookingsOn(int $scheduleId): array
    {
        return Database::fetchAll(
            "SELECT b.* FROM booking_legs bl JOIN bookings b ON b.id = bl.booking_id
              WHERE bl.schedule_id = :s AND b.status = 'confirmed'
                AND bl.id = (SELECT l2.id FROM booking_legs l2 WHERE l2.booking_id = b.id
                              ORDER BY (l2.leg_type = 'outbound') DESC, l2.id ASC LIMIT 1)
              ORDER BY b.id",
            ['s' => $scheduleId]
        );
    }

    /**
     * ops1 review: EVERY confirmed booking with a seat on this departure - the way back of a return ticket
     * too (bookingsOn() keeps the main leg only, the one WhereIs::status() describes). [booking, main]:
     * main = this departure is that leg; for the others no position is known.
     *
     * @return list<array{0: array<string,mixed>, 1: bool}>
     */
    private static function annBookingsOn(int $scheduleId): array
    {
        $out = [];
        foreach (Database::fetchAll(
            "SELECT b.*, (bl.id = (SELECT l2.id FROM booking_legs l2 WHERE l2.booking_id = b.id
                                    ORDER BY (l2.leg_type = 'outbound') DESC, l2.id ASC LIMIT 1)) AS ann_main_leg
               FROM booking_legs bl JOIN bookings b ON b.id = bl.booking_id
              WHERE bl.schedule_id = :s AND b.status = 'confirmed'
              ORDER BY b.id",
            ['s' => $scheduleId]
        ) as $r) {
            $id = (int) $r['id'];
            $main = (int) ($r['ann_main_leg'] ?? 0) === 1;
            unset($r['ann_main_leg']);
            if (!isset($out[$id]) || $main) {
                $out[$id] = [$r, $main || ($out[$id][1] ?? false)];
            }
        }
        return array_values($out);
    }

    /** ops1 review: this passenger's notice (event, ekey) was claimed at / after $since and is not known to have failed. */
    private static function toldSince(int $bookingId, int $scheduleId, string $event, string $ekey, int $since): bool
    {
        try {
            return Database::exists(
                'SELECT 1 FROM ' . self::TABLE . ' WHERE booking_id = :b AND schedule_id = :s AND event = :e AND ekey = :k
                   AND created_at >= :t AND (ok IS NULL OR ok = 1) LIMIT 1',
                ['b' => $bookingId, 's' => $scheduleId, 'e' => $event, 'k' => $ekey, 't' => date('Y-m-d H:i:s', $since)]
            );
        } catch (Throwable $e) {
            return false;
        }
    }

    /**
     * ops1 review: the newest announcement of ANN_COVERS[$event]'s kinds, inside its window, that reached
     * THIS passenger - or null (an uncovered event, no ops1 table, nothing said, it did not reach them).
     */
    private static function saidByAnnouncement(int $bookingId, int $scheduleId, string $event, int $now): ?int
    {
        $c = self::ANN_COVERS[$event] ?? null;
        if ($c === null || !self::annAvailable()) {
            return null;
        }
        try {
            $kinds = implode(',', array_map(static fn(string $k): string => "'" . $k . "'", $c[0]));   // constants only
            $ids = array_map(static fn(array $r): int => (int) $r['id'], Database::fetchAll(
                'SELECT id FROM ' . self::ANN_TABLE . " WHERE schedule_id = :s AND kind IN ($kinds)
                   AND created_at >= :since AND created_at <= :now ORDER BY id DESC LIMIT 10",
                ['s' => $scheduleId, 'since' => date('Y-m-d H:i:s', $now - (int) $c[1]), 'now' => date('Y-m-d H:i:s', $now)]
            ));
            if ($ids === []) {
                return null;
            }
            $in  = implode(',', array_map(static fn(int $i): string => "'" . $i . "'", $ids));   // integers only
            $hit = Database::scalar(
                'SELECT ekey FROM ' . self::TABLE . " WHERE booking_id = :b AND schedule_id = :s AND event = 'ann'
                   AND ekey IN ($in) AND (ok IS NULL OR ok = 1) ORDER BY id DESC LIMIT 1",
                ['b' => $bookingId, 's' => $scheduleId]
            );
            return $hit !== null && (int) $hit > 0 ? (int) $hit : null;
        } catch (Throwable $e) {
            return null;
        }
    }

    /** @return array<string,mixed> */
    private static function status(array $b, int $now): array
    {
        return self::$statusFn !== null ? (self::$statusFn)($b, $now) : WhereIs::status($b, $now);
    }

    /**
     * What this trip already said, per booking: "event|ekey" => claim time.
     *
     * @return array<int, array<string,int>>
     */
    private static function seenFor(int $scheduleId): array
    {
        $out = [];
        try {
            foreach (Database::fetchAll('SELECT booking_id, event, ekey, created_at FROM ' . self::TABLE . ' WHERE schedule_id = :s', ['s' => $scheduleId]) as $r) {
                $out[(int) $r['booking_id']][$r['event'] . '|' . $r['ekey']] = (int) strtotime((string) $r['created_at']);
            }
        } catch (Throwable $e) {
        }
        return $out;
    }
}

/**
 * ops1 (owner 30 Nov): an announcement that may not go out - the message is for the sender
 * (Nepali first + English), getCode() is the HTTP status (404 / 409 / 422 / 429 / 503).
 */
final class AnnounceRefused extends RuntimeException
{
}
