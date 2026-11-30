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
    ];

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
