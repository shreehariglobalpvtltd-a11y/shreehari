<?php
/**
 * =====================================================================
 *  TripNotify — automatic journey messaging (V6 §"WhatsApp + SMS
 *  Automation").
 *
 *  Five events reach the passenger without anyone in the office pressing
 *  anything twice:
 *
 *      reminder_24h  24 hours before the pickup  (cron/reminders.php; OFF
 *                    until reminder_24h_enabled = 1, 16 Nov 2026 P8-4b)
 *      reminder_12h  12 hours before the pickup  (cron/reminders.php)
 *      reminder_2h    2 hours before the pickup  (cron/reminders.php)
 *                    (the passenger's own pickup time — Boarding::pickupTs)
 *      departed      bus started                 (Admin -> Trips, 1 click)
 *      border        reached the border          (Admin -> Trips, 1 click)
 *      arrived       journey complete            (Admin -> Trips, 1 click)
 *
 *  Exactly-once is the whole point of this class. Every send is CLAIMED
 *  first with `INSERT IGNORE INTO trip_events` — which carries
 *  UNIQUE(booking_id, schedule_id, event) — and only the process that
 *  wins the claim sends. A cron running every five minutes, two crons
 *  overlapping, or an operator double-clicking "Bus started" therefore
 *  cannot message the same passenger twice.
 *
 *  A claim is kept even when the provider rejects the message (ok = 0).
 *  Re-sending on failure would mean a misconfigured WhatsApp sender
 *  re-queues every passenger on every cron tick for the next twelve
 *  hours; a failed row is visible in Admin -> Message Log instead, and
 *  the office can resend that one booking by hand.
 *
 *  1 Dec 2026 (wad1): two narrow exceptions, both still exactly-once per
 *  reminder. (a) noteAsyncFailure(): Meta accepted the WhatsApp and then
 *  reported it failed (webhook) - the row says ok = 0 with the code instead
 *  of "Sent via wa". (b) retryMissed(): a reminder that reached nobody gets
 *  ONE more try, only while the pickup is still ahead and only when it can
 *  now arrive - the passenger has written since (free 24 h window) or the
 *  office pressed "Meta fixed". Never a blind re-send. Switch
 *  reminder_retry_on (default 1).
 * =====================================================================
 */

declare(strict_types=1);

if (!defined('SHG_APP')) {
    http_response_code(403);
    exit('Forbidden');
}

final class TripNotify
{
    /** Events an operator marks by hand from the Trips board. */
    public const MANUAL_EVENTS = ['departed', 'border', 'arrived'];

    /** Human labels — shared by the admin buttons and the audit trail. */
    public const LABELS = [
        'reminder_24h' => '24-hour reminder',
        'reminder_12h' => '12-hour reminder',
        'reminder_2h'  => '2-hour reminder',
        'departed'     => 'Bus started',
        'border'       => 'Reached border',
        'arrived'      => 'Arrived',
        'cancelled'    => 'Trip cancelled',
    ];


    /* =================================================================
     *  1. Departure reminders (cron)
     * ================================================================= */

    /**
     * Send every 12h / 2h reminder that is due right now.
     *
     * A booking made three hours before departure only ever gets the 2h
     * reminder — the 12h window has already passed, and claiming it now
     * would just deliver a "your bus leaves tomorrow" message to someone
     * boarding this afternoon.
     *
     * @return array{scanned:int, sent:int, failed:int, skipped:int, byEvent:array<string,int>}
     */
    public static function runReminders(int $limit = 500): array
    {
        $out = ['scanned' => 0, 'sent' => 0, 'failed' => 0, 'skipped' => 0,
                'byEvent' => ['reminder_12h' => 0, 'reminder_2h' => 0]];

        if (!Settings::getBool('trip_reminders_enabled', true)) {
            $out['skipped'] = -1;   // master switch off — nothing scanned
            return $out;
        }

        if (!class_exists('Boarding')) {
            require_once __DIR__ . '/boarding.php';
        }
        $limit = max(1, min(2000, $limit));
        /* 8 Oct 2026 (D7-M1): the clock is THIS passenger's pickup, not the
           route's origin. For the 13:00 Surat coach the old SQL window sent
           the "tomorrow" reminder at 01:00-03:00 on the travel day and told a
           Mehsana (23:00) passenger "2 hours" at 11:00. Legs from yesterday to
           tomorrow are read (a pickup can fall after midnight) and the minutes
           are counted in PHP from Boarding::pickupTs() — the same rule the
           ticket's live pill uses. dep_time is still the effective SCHEDULED
           departure (dep_time_override wins); delay_minutes is a separate
           DELTA and is not applied here. */
        $rows  = Database::fetchAll(
            "SELECT b.id AS booking_id, b.pnr, b.contact_phone, b.contact_email,
                    b.id_type, b.total_amount, b.booking_mode,
                    COALESCE(s.coach_type_override, r.coach_type) AS coach_type,
                    bl.id AS leg_id, bl.schedule_id, bl.travel_date, bl.boarding_stop, bl.boarding_time,
                    r.from_city, r.to_city,
                    COALESCE(s.dep_time_override, r.dep_time) AS dep_time,
                    r.dep_time AS route_dep_time, s.slot, s.route_id, s.status AS schedule_status,
                    (SELECT GROUP_CONCAT(bp.seat_no ORDER BY bp.seat_no SEPARATOR ', ')
                       FROM booking_passengers bp
                      WHERE bp.booking_id = b.id AND bp.leg_id = bl.id) AS seats
               FROM bookings b
               JOIN booking_legs bl ON bl.booking_id = b.id
               JOIN schedules    s  ON s.id  = bl.schedule_id
               JOIN routes       r  ON r.id  = s.route_id
              WHERE b.status = 'confirmed'
                AND s.status IN ('scheduled', 'departed')
                AND b.contact_phone <> ''
                AND bl.travel_date BETWEEN DATE_SUB(CURDATE(), INTERVAL 1 DAY) AND DATE_ADD(CURDATE(), INTERVAL 1 DAY)"
        );

        $now = time();
        $due = [];
        /* 16 Nov 2026 (P8-4b): the 24-hour reminder looks a day ahead, but only
           while its own switch (reminder_24h_enabled, default off) is on - with
           it off this scan is exactly the 12-hour one it always was. Pickups
           up to 24 h away still fall inside the travel_date window above
           (yesterday .. tomorrow): a pickup never comes before its leg's date. */
        $horizon = Notify::tripEventEnabled('reminder_24h') ? 24 * 3600 : 12 * 3600;
        foreach ($rows as $row) {
            $pickTs = Boarding::pickupTs((string) $row['travel_date'], (string) ($row['boarding_stop'] ?? ''),
                $row['boarding_time'] !== null ? (string) $row['boarding_time'] : null, (string) ($row['dep_time'] ?? ''),
                (string) ($row['route_dep_time'] ?? ''), (int) ($row['slot'] ?? 1), (int) ($row['route_id'] ?? 0));
            if ($pickTs <= $now || $pickTs > $now + $horizon) {
                continue;
            }
            // Safety net: a departed bus never gets a "reach your stop"
            // reminder for a pickup a day after its own departure.
            $depTs = strtotime((string) $row['travel_date'] . ' ' . (string) ($row['dep_time'] ?? ''));
            if (($row['schedule_status'] ?? '') === 'departed' && $depTs !== false && $pickTs > $depTs + 20 * 3600) {
                continue;
            }
            $row['pickup_ts']  = $pickTs;
            $row['mins_to_go'] = (int) floor(($pickTs - $now) / 60);
            $due[] = $row;
        }
        usort($due, static fn(array $a, array $b): int => $a['mins_to_go'] <=> $b['mins_to_go']);
        $due = array_slice($due, 0, $limit);

        $out['scanned'] = count($due);

        foreach ($due as $row) {
            $event = self::reminderEvent((int) $row['mins_to_go']);
            if ($event === null) {
                continue;                    // 2-10h band: nothing to send yet
            }

            if (!Notify::tripEventEnabled($event)) {
                $out['skipped']++;
                continue;
            }

            // P8-4b: switched on before its migration ran - never claim a '' ENUM slot.
            if (!self::eventStorable($event)) {
                $out['skipped']++;
                $out['note'] = $event . ' waits for database/upgrade-2026-11-16b-W5-notify.sql (trip_events.event)';
                continue;
            }

            $res = self::deliver($row, $event);
            if ($res === null) {
                $out['skipped']++;          // already sent by an earlier run
                continue;
            }

            $out['byEvent'][$event] = ($out['byEvent'][$event] ?? 0) + 1;
            $res['ok'] ? $out['sent']++ : $out['failed']++;
        }

        /* 1 Dec 2026 (wad1): a reminder that reached nobody, and can reach its passenger now. */
        try {
            $retried = self::retryMissed($due);
            if ($retried['tried'] > 0) {
                $out['retried'] = $retried;
            }
        } catch (Throwable $e) {
            Logger::warning('Reminder retry failed: ' . $e->getMessage(), [], 'notify');
        }

        return $out;
    }

    /** The automatic reminders, newest band last. */
    public const REMINDER_EVENTS = ['reminder_24h', 'reminder_12h', 'reminder_2h'];

    /** Marks a trip_events row that already had its one retry. */
    public const RETRY_MARK = 'retry ';

    /**
     * 1 Dec 2026 (wad1): ONE more try for the newest reminder of a booking that reached nobody
     * (trip_events.ok = 0), while the pickup is still ahead. Only when the message can arrive
     * now: the passenger wrote after the failed try (the free 24 h window is open) or the office
     * pressed "Meta fixed" since. On live, 44 of 55 reminder / departed rows in 14 days were
     * ok = 0 and none was ever tried again, even when the passenger wrote to the bot an hour
     * later. A row is retried once (its detail then starts with RETRY_MARK).
     *
     * @param list<array<string,mixed>> $due rows of runReminders() (pickup ahead, with pickup_ts)
     * @return array{tried:int, sent:int}
     */
    public static function retryMissed(array $due, int $max = 10): array
    {
        $out = ['tried' => 0, 'sent' => 0];
        if ($due === [] || !Settings::getBool('reminder_retry_on', true)) {
            return $out;
        }
        $byKey = [];
        foreach ($due as $row) {
            $byKey[(int) $row['booking_id'] . ':' . (int) $row['schedule_id']] = $row;
        }
        $ids  = array_values(array_unique(array_map(static fn(array $r): int => (int) $r['booking_id'], $due)));
        $in   = implode(',', array_map('intval', $ids));
        $evIn = "'" . implode("','", self::REMINDER_EVENTS) . "'";
        $last = [];
        foreach (Database::fetchAll(
            "SELECT booking_id, schedule_id, `event`, ok, COALESCE(detail, '') AS detail, UNIX_TIMESTAMP(created_at) AS at
               FROM trip_events
              WHERE booking_id IN ({$in}) AND `event` IN ({$evIn}) AND created_at >= NOW() - INTERVAL 26 HOUR
              ORDER BY id"
        ) as $t) {
            $last[(int) $t['booking_id'] . ':' . (int) $t['schedule_id']] = $t;   // the newest claim wins
        }
        require_once __DIR__ . '/wahealth.php';
        require_once __DIR__ . '/waroute.php';
        $fixedAt = WaHealth::fixedAt();
        foreach ($last as $key => $t) {
            if ($out['tried'] >= $max) {
                break;
            }
            if ((int) $t['ok'] === 1 || str_starts_with((string) $t['detail'], self::RETRY_MARK) || !isset($byKey[$key])) {
                continue;
            }
            $event = (string) $t['event'];
            if (!Notify::tripEventEnabled($event)) {
                continue;
            }
            $row = $byKey[$key];
            if ((int) ($row['pickup_ts'] ?? 0) <= time() + 300) {
                continue;                       // too late to be a reminder
            }
            $full = Database::fetch('SELECT * FROM bookings WHERE id = :b LIMIT 1', ['b' => (int) $t['booking_id']]);
            $to   = is_array($full) ? Notify::whatsappNumberFor($full) : '';
            if ($to === '') {
                continue;
            }
            $wroteSince = WaHealth::lastInboundAt($to) > (int) $t['at'] && WaRoute::metaWindowOpen($to);
            $metaFixed  = $fixedAt > (int) $t['at'];
            if (!$wroteSince && !$metaFixed) {
                continue;                       // nothing changed: it would fail the same way
            }
            $res = self::deliver($row, $event, true);
            if ($res === null) {
                continue;
            }
            $out['tried']++;
            if ($res['ok']) {
                $out['sent']++;
            }
        }
        return $out;
    }

    /**
     * 1 Dec 2026 (wad1): Meta accepted a trip message and then reported it FAILED (webhook
     * status). trip_events said "Sent via wa" for a message nobody got (#8636, 131026). When
     * WhatsApp was the only channel that "delivered" it, the row now says ok = 0 with the code.
     * A row that also went by push / SMS / AiSensy keeps ok = 1. true = a row was corrected.
     */
    public static function noteAsyncFailure(int $bookingId, string $event, int $code): bool
    {
        if ($bookingId <= 0 || !in_array($event, Notify::TRIP_EVENTS, true)) {
            return false;
        }
        try {
            return Database::run(
                "UPDATE trip_events SET ok = 0, channels = '', detail = :d
                  WHERE booking_id = :b AND `event` = :e AND ok = 1 AND channels = 'wa'
                    AND created_at >= NOW() - INTERVAL 3 DAY",
                ['d' => 'WhatsApp accepted, then failed' . ($code > 0 ? ' (code ' . $code . ')' : '') . ' - nobody was reached',
                 'b' => $bookingId, 'e' => $event]
            ) > 0;
        } catch (Throwable $e) {
            return false;
        }
    }


    /**
     * Which reminder is due this many minutes before the PICKUP, or null.
     *
     * A floor under the 12h reminder: a booking made (or confirmed) 3-10
     * hours before its pickup is not sent a "your trip is tomorrow / soon"
     * reminder it would read half a day early; the 2-10h dead band waits for
     * the 2h window. The 15-min cron sweeps every booking through 600-720.
     *
     * 16 Nov 2026 (P8-4b): 1320-1440 (22-24 h) is the 24-hour reminder's
     * band, the same two-hour width as the 12-hour one. runReminders() only
     * looks that far ahead while reminder_24h_enabled is on; a booking made
     * 13-22 h before its pickup simply starts with the 12-hour reminder.
     */
    public static function reminderEvent(int $minsToPickup): ?string
    {
        if ($minsToPickup > 1320 && $minsToPickup <= 1440) {
            return 'reminder_24h';
        }
        if ($minsToPickup <= 0 || $minsToPickup > 720) {
            return null;
        }
        if ($minsToPickup <= 120) {
            return 'reminder_2h';
        }
        return $minsToPickup > 600 ? 'reminder_12h' : null;
    }


    /* =================================================================
     *  2. Journey milestones (one click on Admin -> Trips)
     * ================================================================= */

    /**
     * Mark a trip as started / at the border / arrived, and tell everyone
     * booked on it.
     *
     * Safe to press twice: the trip_status row is claimed once, and the
     * passenger fan-out skips anyone already messaged. Pressing it again
     * after a late booking is confirmed is in fact the right way to catch
     * that passenger up — they get the message, nobody else is re-sent.
     *
     * @return array{ok:bool, event:string, fresh:bool, notified:int, failed:int, skipped:int, message:string}
     */
    public static function markTrip(int $scheduleId, string $event, int $adminId = 0): array
    {
        if (!in_array($event, self::MANUAL_EVENTS, true)) {
            throw new RuntimeException('Unknown trip status.');
        }

        // dep_time is the effective SCHEDULED time — per-schedule
        // dep_time_override wins so the milestone banner and audit trail
        // reflect the rescheduled departure, not the timetable default.
        $trip = Database::fetch(
            "SELECT s.id, s.status, s.travel_date, r.from_city, r.to_city,
                    COALESCE(s.dep_time_override, r.dep_time) AS dep_time
               FROM schedules s JOIN routes r ON r.id = s.route_id
              WHERE s.id = :s",
            ['s' => $scheduleId]
        );
        if ($trip === null) {
            throw new RuntimeException('That trip no longer exists.');
        }

        // Claim the milestone. rowCount tells us whether this press was the
        // first one — insertIgnore() can't, because trip_status has no
        // AUTO_INCREMENT column for lastInsertId() to report.
        $claim = Database::query(
            'INSERT IGNORE INTO `trip_status` (`schedule_id`, `event`, `admin_id`) VALUES (:s, :e, :a)',
            ['s' => $scheduleId, 'e' => $event, 'a' => $adminId > 0 ? $adminId : null]
        );
        $fresh = $claim->rowCount() > 0;

        // Journal the trip-level milestone exactly once ($fresh). A re-press
        // is the sanctioned way to catch up late bookings via the
        // per-passenger claims below — it must not re-emit the trip event.
        if ($fresh) {
            EventBus::emit('trip.' . $event, [
                'schedule_id' => $scheduleId,
                'route'       => $trip['from_city'] . ' → ' . $trip['to_city'],
                'date'        => (string) $trip['travel_date'],
                'admin_id'    => $adminId,
            ]);
        }

        // Keep schedules.status in step. 'border' implies the bus has left,
        // so it promotes a still-'scheduled' trip to 'departed'.
        $newStatus = match ($event) {
            'departed', 'border' => 'departed',
            'arrived'            => 'arrived',
        };
        if ((string) $trip['status'] !== $newStatus && (string) $trip['status'] !== 'cancelled') {
            // Never walk a trip backwards from arrived to departed.
            if (!($newStatus === 'departed' && (string) $trip['status'] === 'arrived')) {
                Database::update('schedules', ['status' => $newStatus], 'id = :id', ['id' => $scheduleId]);
            }
        }

        $notified = 0; $failed = 0; $skipped = 0;

        /* journey1 (owner 30 Nov, #5) skipped the lifecycle cron's TIMETABLE "departed" (adminId 0) for
           the WHOLE trip as soon as a live GPS trip ran - but JourneyNotify speaks by push (and free
           WhatsApp only inside the 24 h window), so with few push phones most passengers heard nothing.
           ops2 (owner 30 Nov, regression fix): skip ONLY the bookings the GPS "your bus has started"
           really reached (journey_notices 'started', ok = 1 - a push delivered or the WhatsApp sent);
           everyone else gets the old message. An office click: exactly as before (everyone). */
        $reached = ($event === 'departed' && $adminId <= 0) ? self::journeyReachedStarted($scheduleId) : [];
        $gps     = 0;   // passengers the live GPS already told
        if (Notify::tripEventEnabled($event)) {
            foreach (self::passengersOn($scheduleId) as $row) {
                if (isset($reached[(int) $row['booking_id']])) {
                    $gps++;
                    continue;
                }
                $res = self::deliver($row, $event);
                if ($res === null)      { $skipped++; }
                elseif ($res['ok'])     { $notified++; }
                else                    { $failed++; }
            }
        } else {
            $skipped = -1;   // channel switched off in Settings
            $gps     = count($reached);
        }

        Database::update('trip_status',
            ['notified' => max(0, $notified)],
            'schedule_id = :s AND `event` = :e',
            ['s' => $scheduleId, 'e' => $event]
        );

        Logger::audit('trip.' . $event, 'schedule', (string) $scheduleId, null, null,
            self::LABELS[$event] . ' · ' . $trip['from_city'] . '→' . $trip['to_city']
            . ' ' . $trip['travel_date'] . ' · notified ' . $notified . ($gps > 0 ? ' · told by live GPS ' . $gps : ''));

        $message = self::LABELS[$event] . ' recorded for '
            . $trip['from_city'] . ' → ' . $trip['to_city'] . ' (' . formatDate((string) $trip['travel_date']) . '). ';
        $gpsLine = $gps > 0
            ? ' ' . $gps . ' passenger' . ($gps === 1 ? '' : 's') . ' already heard "your bus has started" from the live GPS and '
              . ($gps === 1 ? 'was' : 'were') . ' not messaged again.'
            : '';

        if ($skipped === -1) {
            $message .= 'Passenger messages are switched off in Settings, so nobody was notified.' . $gpsLine;
        } elseif ($notified === 0 && $failed === 0 && $skipped === 0) {
            $message .= $gps > 0 ? ltrim($gpsLine) : 'No confirmed passengers on this trip yet.';
        } else {
            $message .= $notified . ' passenger' . ($notified === 1 ? '' : 's') . ' notified'
                . ($skipped > 0 ? ', ' . $skipped . ' already had this message' : '')
                . ($failed  > 0 ? ', ' . $failed . ' could not be delivered — see Message Log' : '')
                . '.' . $gpsLine;
        }

        return ['ok' => true, 'event' => $event, 'fresh' => $fresh,
                'notified' => $notified, 'failed' => $failed, 'skipped' => max(0, $skipped), 'gps' => $gps,
                'message' => $message];
    }

    /**
     * Which milestones has this trip already passed?
     *
     * @param array<int, int> $scheduleIds
     * @return array<int, array<string, string>> scheduleId => [event => when]
     */
    public static function statusMap(array $scheduleIds): array
    {
        $ids = array_values(array_filter(array_map('intval', $scheduleIds)));
        if ($ids === []) {
            return [];
        }

        $ph  = implode(',', array_fill(0, count($ids), '?'));
        $map = [];
        foreach (Database::fetchAll(
            "SELECT schedule_id, `event`, created_at, notified
               FROM trip_status WHERE schedule_id IN ($ph)",
            $ids
        ) as $r) {
            $map[(int) $r['schedule_id']][(string) $r['event']] = (string) $r['created_at'];
        }

        return $map;
    }


    /* =================================================================
     *  3. Time-based promotion (cron/lifecycle.php)
     * ================================================================= */

    /**
     * Promote every still-'scheduled' trip whose departure time has
     * already passed to 'departed', firing the same messaging + audit
     * trail as the admin "Bus started" button.
     *
     * Staff sometimes forget to press "Started" on Admin -> Trips. Without
     * this sweep the schedule row would stay 'scheduled' forever even
     * after the bus rolls out, blocking downstream cut-offs and letting
     * runReminders() keep re-scanning departed trips.
     *
     * markTrip() is idempotent (trip_status has UNIQUE(schedule_id,event)
     * and each passenger claim is UNIQUE(booking_id,schedule_id,event)),
     * so a bad-day cron that races an operator click cannot double-message
     * anyone.
     *
     * schedules has no dep_time of its own — the timetable lives in
     * routes.dep_time, so the SELECT joins routes and compares
     * TIMESTAMP(s.travel_date, r.dep_time) to NOW().
     *
     * One bad row is caught and logged; the batch keeps going.
     *
     * @return int number of schedules successfully promoted
     */
    /**
     * Promote a departed trip to 'arrived' once it is long past due.
     *
     * OFF BY DEFAULT and must stay that way until the owner has watched one
     * trip through it: 'arrived' is in Notify::TRIP_EVENTS, so flipping this
     * on WhatsApps every passenger on every completed trip. The exactly-once
     * claim in markTrip() (INSERT IGNORE on trip_status) is what makes that
     * safe to leave running — a cron racing an operator's "Arrived" click
     * cannot double-message anyone.
     *
     * Counted from scheduled DEPARTURE, not from routes.arr_time. The
     * corridor is ~1,375 km and arrival legitimately lands on the next day;
     * arr_time is also deliberately blanked on routes with no honest clock
     * (Ticket renders duration_text = '' rather than invent one). Departure
     * plus a generous, admin-set number of hours is the only figure here
     * that is always true.
     *
     * @param int $hoursAfterDeparture 0 disables (the default).
     * @return int trips promoted on this run
     */
    public static function promoteArrivedByTime(int $hoursAfterDeparture): int
    {
        $hours = max(0, min(240, $hoursAfterDeparture));
        if ($hours === 0) {
            return 0;   // feature off
        }

        // 16 Nov 2026: only RECENT trips. Old trips never marked arrived would
        // otherwise all be promoted (and their passengers messaged) on the
        // first tick after the owner switches this on.
        $rows = Database::fetchAll(
            "SELECT s.id, r.from_city, r.to_city
               FROM schedules s
               JOIN routes r ON r.id = s.route_id
              WHERE s.status = 'departed'
                AND s.travel_date >= DATE_SUB(CURDATE(), INTERVAL :d DAY)
                AND TIMESTAMP(s.travel_date, COALESCE(s.dep_time_override, r.dep_time))
                    <= DATE_SUB(NOW(), INTERVAL :h HOUR)
              ORDER BY s.travel_date ASC, s.id ASC
              LIMIT 200",
            ['h' => $hours, 'd' => intdiv($hours, 24) + 3]
        );

        $promoted = 0;
        foreach ($rows as $row) {
            $scheduleId = (int) $row['id'];
            try {
                $res = self::markTrip($scheduleId, 'arrived', 0);
                if (!empty($res['fresh'])) {
                    $promoted++;
                }
            } catch (Throwable $e) {
                Logger::error('lifecycle arrive failed', [
                    'schedule_id' => $scheduleId,
                    'route'       => trim((string) $row['from_city']) . '->' . trim((string) $row['to_city']),
                    'err'         => $e->getMessage(),
                ], 'cron');
            }
        }

        return $promoted;
    }

    public static function promoteDepartedByTime(int $graceMinutes = 5): int
    {
        $grace = max(0, min(1440, $graceMinutes));

        // Effective departure = COALESCE(dep_time_override, r.dep_time); a
        // per-schedule override (delay-workflow reschedule) is the SCHEDULED
        // time this cron should compare against, so the promote-window is
        // "actually late", not "late against the printed timetable".
        // delay_minutes is a runtime DELTA and stays out of this comparison —
        // TripStatus consumes it separately.
        $rows = Database::fetchAll(
            "SELECT s.id, r.from_city, r.to_city
               FROM schedules s
               JOIN routes r ON r.id = s.route_id
              WHERE s.status = 'scheduled'
                AND TIMESTAMP(s.travel_date, COALESCE(s.dep_time_override, r.dep_time))
                    <= DATE_SUB(NOW(), INTERVAL :g MINUTE)
              ORDER BY s.travel_date ASC, s.id ASC
              LIMIT 500",
            ['g' => $grace]
        );

        $promoted = 0;
        foreach ($rows as $row) {
            $scheduleId = (int) $row['id'];
            try {
                $res = self::markTrip($scheduleId, 'departed', 0);
                if (!empty($res['fresh'])) {
                    $promoted++;
                }
            } catch (Throwable $e) {
                Logger::error('lifecycle promote failed', [
                    'schedule_id' => $scheduleId,
                    'route'       => trim((string) $row['from_city']) . '->' . trim((string) $row['to_city']),
                    'err'         => $e->getMessage(),
                ], 'cron');
            }
        }

        return $promoted;
    }


    /* =================================================================
     *  Internals
     * ================================================================= */

    /** @var list<string>|null the values trip_events.event accepts (per request) */
    private static ?array $enumValues = null;

    /**
     * Does trip_events.event accept this value? Read once per request from
     * the column's own definition; when that cannot be read, only the five
     * values every database has had since the 2026-08 migration count.
     */
    public static function eventStorable(string $event): bool
    {
        if (self::$enumValues === null) {
            $vals = [];
            try {
                $col  = Database::fetch("SHOW COLUMNS FROM `trip_events` LIKE 'event'");
                $type = (string) ($col['Type'] ?? ($col['type'] ?? ''));
                if (preg_match('/^enum\((.*)\)$/i', $type, $m) === 1 && preg_match_all("/'((?:[^']|'')*)'/", $m[1], $mm) > 0) {
                    $vals = array_map(static fn(string $v): string => str_replace("''", "'", $v), $mm[1]);
                } elseif ($type !== '' && stripos($type, 'char') !== false) {
                    $vals = ['*'];   // a VARCHAR column takes any event name
                }
            } catch (Throwable $e) {
                $vals = [];
            }
            self::$enumValues = $vals !== [] ? $vals : ['reminder_12h', 'reminder_2h', 'departed', 'border', 'arrived'];
        }
        return self::$enumValues === ['*'] || in_array($event, self::$enumValues, true);
    }

    /**
     * ops2 (owner 30 Nov, regression fix): the bookings of this departure that the GPS "your bus has
     * started" (JourneyNotify) REALLY reached - a journey_notices 'started' row with ok = 1 (a push was
     * delivered, or the free WhatsApp inside the 24 h window was sent). Only these skip the timetable
     * "departed" in markTrip(); a claim that reached nobody (ok 0 / NULL) does not count. [] on any
     * doubt (no table on an older database, an error) = everyone gets the timetable message.
     *
     * @return array<int, true> booking id => true
     */
    public static function journeyReachedStarted(int $scheduleId): array
    {
        if ($scheduleId <= 0) {
            return [];
        }
        try {
            $out = [];
            foreach (Database::fetchAll(
                "SELECT DISTINCT booking_id FROM journey_notices WHERE schedule_id = :s AND event = 'started' AND ok = 1",
                ['s' => $scheduleId]
            ) as $r) {
                $out[(int) $r['booking_id']] = true;
            }
            return $out;
        } catch (Throwable $e) {
            return [];
        }
    }

    /**
     * journey1 (owner 30 Nov): the GPS journey notifier speaks for this departure's start -
     * journey_notify_on + journey_started_on, its table exists and the driver app runs this
     * trip with a fresh fix. Any doubt (an error, an older database, no fix) = false = old path.
     * ops2: markTrip() no longer skips a whole trip on this; it skips per booking
     * (journeyReachedStarted). Kept for callers and tests.
     */
    public static function journeyTakesDeparted(int $scheduleId): bool
    {
        try {
            require_once __DIR__ . '/journeynotify.php';
            return JourneyNotify::enabled() && JourneyNotify::on('started') && JourneyNotify::available()
                && JourneyNotify::hasLiveTrip($scheduleId);
        } catch (Throwable $e) {
            return false;
        }
    }

    /** Tests: forget the cached column definition (after an ALTER). */
    public static function resetEventCache(): void
    {
        self::$enumValues = null;
    }

    /**
     * Every confirmed passenger booked onto one schedule, with the facts
     * their message needs.
     *
     * @return array<int, array<string, mixed>>
     */
    private static function passengersOn(int $scheduleId): array
    {
        // dep_time in the notify context is the effective SCHEDULED time —
        // a per-schedule dep_time_override wins so the message body carries
        // the rescheduled departure, not the printed timetable.
        return Database::fetchAll(
            "SELECT b.id AS booking_id, b.pnr, b.contact_phone, b.contact_email, b.id_type,
                    b.booking_mode,
                    COALESCE(s.coach_type_override, r.coach_type) AS coach_type,
                    bl.id AS leg_id, bl.schedule_id, bl.travel_date, bl.boarding_stop, bl.boarding_time,
                    r.from_city, r.to_city,
                    COALESCE(s.dep_time_override, r.dep_time) AS dep_time,
                    r.dep_time AS route_dep_time, s.slot, s.route_id, s.status AS schedule_status,
                    (SELECT GROUP_CONCAT(bp.seat_no ORDER BY bp.seat_no SEPARATOR ', ')
                       FROM booking_passengers bp
                      WHERE bp.booking_id = b.id AND bp.leg_id = bl.id) AS seats
               FROM booking_legs bl
               JOIN bookings b ON b.id = bl.booking_id
               JOIN schedules s ON s.id = bl.schedule_id
               JOIN routes    r ON r.id = s.route_id
              WHERE bl.schedule_id = :s
                AND b.status = 'confirmed'
                AND b.contact_phone <> ''
              ORDER BY b.id",
            ['s' => $scheduleId]
        );
    }

    /**
     * Claim, send, record. Returns null when this exact message was
     * already claimed by an earlier run (nothing was sent).
     *
     * @param array<string, mixed> $row one row from runReminders()/passengersOn()
     * @return array{ok:bool, channels:string, detail:string}|null
     */
    /**
     * Phase 6 — Delay notification. Messages every confirmed passenger
     * on this schedule that the bus is delayed.
     *
     * 8 Oct 2026 (D7-01): claimed through EventBus::claim() with the delay
     * in the key — 'trip:delayed:<booking>:<schedule>:<minutes>' — not
     * through trip_events, whose ENUM has no 'delayed' (an invalid ENUM under
     * INSERT IGNORE became one '' slot per booking, so every later delay, and
     * any cancellation after it, was silently dropped). A CHANGED delay
     * (30 → 90) now re-notifies once; the same delay pressed twice still
     * sends once. No ENUM migration.
     */
    public static function notifyDelay(int $scheduleId, int $minutes, string $note = '', int $adminId = 0): array
    {
        // dep_time is the effective SCHEDULED time (override wins over the
        // route timetable). delay_minutes / delay_note are the DELTA the
        // template ships to the passenger — they stay separate and are NOT
        // folded into dep_time here.
        $trip = Database::fetch(
            "SELECT s.id, s.status, s.travel_date, r.from_city, r.to_city,
                    COALESCE(s.dep_time_override, r.dep_time) AS dep_time
               FROM schedules s JOIN routes r ON r.id = s.route_id
              WHERE s.id = :s",
            ['s' => $scheduleId]
        );
        if ($trip === null) {
            return ['ok' => false, 'notified' => 0, 'failed' => 0, 'message' => 'Trip not found.'];
        }

        // Don't message passengers about a delay on a trip that has
        // already departed or arrived — they're on the bus already.
        if (in_array((string) $trip['status'], ['departed', 'arrived'], true)) {
            return ['ok' => true, 'notified' => 0, 'failed' => 0, 'message' => 'Trip already departed; passengers not notified.'];
        }

        EventBus::emit('trip.delayed', [
            'schedule_id'   => $scheduleId,
            'route'         => $trip['from_city'] . ' → ' . $trip['to_city'],
            'date'          => (string) $trip['travel_date'],
            'delay_minutes' => $minutes,
            'delay_note'    => $note,
            'admin_id'      => $adminId,
        ]);

        $passengers = self::passengersOn($scheduleId);
        $notified   = 0;
        $failed     = 0;
        $skipped    = 0;
        foreach ($passengers as $p) {
            // Inject delay context into the delivery row so the
            // template can reference delayMinutes / delayNote.
            $p['delayMinutes'] = $minutes;
            $p['delayNote']    = $note;
            $res = self::deliver($p, 'delayed');
            if ($res === null) { $skipped++; continue; }  // this delay already went to them
            $res['ok'] ? $notified++ : $failed++;
        }

        if ($passengers === []) {
            $message = 'No confirmed passengers to notify.';
        } else {
            $message = $notified . ' passenger' . ($notified === 1 ? '' : 's') . ' notified of the delay'
                . ($skipped > 0 ? ', ' . $skipped . ' already had this message' : '')
                . ($failed  > 0 ? ', ' . $failed . ' could not be delivered — see Message Log' : '')
                . '.';
        }

        return [
            'ok'       => true,
            'notified' => $notified,
            'failed'   => $failed,
            'skipped'  => $skipped,
            'message'  => $message,
        ];
    }

    /**
     * Round 2 — Trip cancellation broadcaster. Called from Admin →
     * Schedule Manager's "Cancel trip" action AFTER the schedules row
     * has been flipped to status='cancelled' (see the "mark-only"
     * flow — this method does NOT release seats or process refunds).
     *
     * Exactly-once via EventBus::claim('trip:cancelled:<booking>:<schedule>')
     * (8 Oct 2026 — trip_events' ENUM has no 'cancelled', and Notify used to
     * refuse the event outright, so no passenger was ever told). A re-cancel
     * or a manual re-fire will not spam passengers — the second call's
     * claims all no-op. The message promises no refund: the owner settles
     * refunds by hand.
     *
     * Skips the fan-out entirely when the trip has already departed or
     * arrived: passengers are on the bus, telling them the trip is
     * "cancelled" would be confusing and wrong.
     *
     * @return array{ok:bool, sent:int, skipped:int, failed:int, message:string}
     */
    public static function notifyCancellation(int $scheduleId, string $reason = '', int $byAdminId = 0): array
    {
        $trip = Database::fetch(
            "SELECT s.id, s.status, s.travel_date, r.from_city, r.to_city,
                    COALESCE(s.dep_time_override, r.dep_time) AS dep_time
               FROM schedules s JOIN routes r ON r.id = s.route_id
              WHERE s.id = :s",
            ['s' => $scheduleId]
        );
        if ($trip === null) {
            return ['ok' => false, 'sent' => 0, 'skipped' => 0, 'failed' => 0, 'message' => 'Trip not found.'];
        }

        // Don't message passengers of a trip that already departed / arrived —
        // they're on the bus. Same rule as notifyDelay.
        if (in_array((string) $trip['status'], ['departed', 'arrived'], true)) {
            return ['ok' => true, 'sent' => 0, 'skipped' => 0, 'failed' => 0,
                    'message' => 'Trip already departed; passengers not notified.'];
        }

        // Journal the trip-level event once. EventBus writes are cheap; the
        // per-passenger deliver() calls carry their own idempotency ledger
        // (automation_log dedupe key 'trip:cancelled:<booking>:<schedule>').
        EventBus::emit('trip.cancelled', [
            'schedule_id' => $scheduleId,
            'route'       => $trip['from_city'] . ' → ' . $trip['to_city'],
            'date'        => (string) $trip['travel_date'],
            'reason'      => $reason,
            'admin_id'    => $byAdminId,
        ]);

        $sent = 0; $skipped = 0; $failed = 0;
        foreach (self::passengersOn($scheduleId) as $p) {
            // Feed the cancel reason into the delivery context so the
            // WhatsApp/SMS body can reference it.
            $p['cancelReason'] = $reason;
            $res = self::deliver($p, 'cancelled');
            if ($res === null) { $skipped++; continue; }   // already claimed
            $res['ok'] ? $sent++ : $failed++;
        }

        Logger::audit('trip.cancelled.notify', 'schedule', (string) $scheduleId, null,
            ['sent' => $sent, 'skipped' => $skipped, 'failed' => $failed],
            self::LABELS['cancelled'] . ' · ' . $trip['from_city'] . '→' . $trip['to_city']
            . ' ' . $trip['travel_date'] . ' · by admin #' . $byAdminId
            . ($reason !== '' ? ' · reason: ' . mb_substr($reason, 0, 120) : ''));

        if ($sent === 0 && $failed === 0 && $skipped === 0) {
            $message = 'Trip cancelled. No confirmed passengers to notify.';
        } else {
            $message = 'Trip cancelled. ' . $sent . ' passenger' . ($sent === 1 ? '' : 's') . ' notified'
                . ($skipped > 0 ? ', ' . $skipped . ' already had this message' : '')
                . ($failed  > 0 ? ', ' . $failed . ' could not be delivered — see Message Log' : '')
                . '.';
        }

        return ['ok' => true, 'sent' => $sent, 'skipped' => $skipped, 'failed' => $failed, 'message' => $message];
    }

    /**
     * 25 Nov 2026 (op5, item 5c): what the 2-hour reminder adds - the pickup
     * map link, the place's phone and the ticket picture link (the picture
     * already draws the pickup QR). [] for every other event, or while
     * reminder_map_link_on (default on) is off. The claim in trip_events is
     * unchanged, so this never causes a second send.
     *
     * @param array<string,mixed> $row a reminder row (boarding_stop, route_id, from_city, to_city)
     * @return array<string,string>
     */
    public static function reminderExtras(array $row, string $event): array
    {
        if ($event !== 'reminder_2h' || !Settings::getBool('reminder_map_link_on', true)) {
            return [];
        }
        $pp = self::pickupPlace($row);
        return ['pickupMap' => $pp['map'], 'pickupPhone' => $pp['phone'], 'withTicket' => '1'];
    }

    /**
     * Where THIS passenger boards, for a reminder: the same pin the ticket's
     * pickup QR carries (Ticket::mapQrs 'board': the stop row's pin, the
     * label's [lat,lng], S Hari Parking's india_hub_map), else the stop's own
     * pin, else the office's place in that town (CompanyLocations,
     * admin/locations.php). Never a guessed pin: no pin and no place = ''.
     * The phone is the first number of that town's place ('' when none).
     *
     * @param array<string,mixed> $row
     * @return array{map: string, phone: string}
     */
    public static function pickupPlace(array $row): array
    {
        $out   = ['map' => '', 'phone' => ''];
        $label = trim((string) ($row['boarding_stop'] ?? ''));
        if ($label === '') {
            return $out;
        }
        try {
            if (!class_exists('Ticket')) {
                require_once __DIR__ . '/ticket.php';
            }
            if (!class_exists('CompanyLocations')) {
                require_once __DIR__ . '/companylocations.php';
            }
            $b = ['boarding_stop' => $label, 'route_id_for_stop' => (int) ($row['route_id'] ?? 0),
                  'from_city' => (string) ($row['from_city'] ?? ''), 'to_city' => (string) ($row['to_city'] ?? '')];
            foreach (Ticket::mapQrs($b) as $q) {
                if (($q['kind'] ?? '') === 'board') {
                    $out['map'] = (string) $q['payload'];
                    break;
                }
            }
            if ($out['map'] === '' && ($geo = Ticket::pickupGeo($b)) !== null) {
                $out['map'] = Ticket::mapLink($geo);
            }
            $town = mb_strtolower(Ticket::stopForPrint($label));
            if ($out['map'] === '') {
                $out['map'] = Ticket::mapLink(CompanyLocations::mapForTown($town));
            }
            foreach (CompanyLocations::all() as $p) {
                $t = mb_strtolower(trim((string) $p['town']));
                if ($t !== '' && trim((string) $p['phone']) !== '' && str_contains($town, $t)) {
                    $out['phone'] = trim((string) (preg_split('#\s*/\s*#', trim((string) $p['phone']))[0] ?? ''));
                    break;
                }
            }
        } catch (Throwable $e) {
            Logger::warning('Reminder pickup map failed', ['err' => $e->getMessage()], 'notify');
        }
        return $out;
    }

    private static function deliver(array $row, string $event, bool $retry = false): ?array
    {
        $bookingId  = (int) $row['booking_id'];
        $scheduleId = (int) $row['schedule_id'];
        if ($retry) {
            /* wad1: the claim exists (ok = 0). Marked BEFORE sending, so two overlapping crons
               cannot both retry it - the same exactly-once rule as the claim itself. */
            if (in_array($event, ['delayed', 'cancelled'], true)) {
                return null;
            }
            $mark = Database::run(
                "UPDATE trip_events SET detail = CONCAT(:m, COALESCE(detail, ''))
                  WHERE booking_id = :b AND schedule_id = :s AND `event` = :e AND ok = 0 AND COALESCE(detail, '') NOT LIKE :l",
                ['m' => self::RETRY_MARK, 'b' => $bookingId, 's' => $scheduleId, 'e' => $event, 'l' => self::RETRY_MARK . '%']
            );
            if ($mark === 0) {
                return null;
            }
        }

        /* 'delayed' and 'cancelled' are not in trip_events' ENUM: they claim
           in automation_log (a VARCHAR dedupe key) instead — see notifyDelay().
           The five ENUM events keep their trip_events row. */
        $viaBus = in_array($event, ['delayed', 'cancelled'], true);
        if ($retry) {
            // already claimed and marked above
        } elseif ($viaBus) {
            $key = 'trip:' . $event . ':' . $bookingId . ':' . $scheduleId
                 . ($event === 'delayed' ? ':' . (int) ($row['delayMinutes'] ?? 0) : '');
            if (!EventBus::claim($key, 'trip.' . $event . '.notify')) {
                return null;                   // this exact notice already went (or no ledger: never spam)
            }
        } else {
            /* 16 Nov 2026 (P8-4b): an event trip_events' ENUM does not know
               (reminder_24h before its migration) would INSERT IGNORE as ''
               and block every later invalid event for that booking - the
               D7-01 bug. Not claimed, not sent. */
            if (!self::eventStorable($event)) {
                return null;
            }
            $claim = Database::query(
                'INSERT IGNORE INTO `trip_events` (`booking_id`, `schedule_id`, `event`) VALUES (:b, :s, :e)',
                ['b' => $bookingId, 's' => $scheduleId, 'e' => $event]
            );
            if ($claim->rowCount() === 0) {
                return null;                   // someone already has this one
            }
        }

        $booking = [
            'id'            => $bookingId,
            'pnr'           => (string) $row['pnr'],
            'contact_phone' => (string) $row['contact_phone'],
            'contact_email' => (string) ($row['contact_email'] ?? ''),
            'id_type'       => (string) ($row['id_type'] ?? ''),
        ];

        // Row-letter grid ids (LA1, LA2 …) for the reminder body, matching the
        // ticket and app. The GROUP_CONCAT gives a canonical 'L1, L2' string;
        // split, relabel each, rejoin. coach + booking_mode ride along on $row.
        if (!class_exists('Seats')) { require_once __DIR__ . '/seats.php'; }
        $ctxSeats = Seats::displayLabels(
            array_values(array_filter(array_map('trim', explode(',', (string) ($row['seats'] ?? ''))), static fn($s) => $s !== '')),
            (string) ($row['coach_type'] ?? 'sleeper') ?: 'sleeper',
            (string) ($row['booking_mode'] ?? 'sharing') ?: 'sharing'
        );

        /* The passenger's OWN stop and pickup time (8 Oct 2026, D7-M1/M3): the
           raw label printed "[23.588,72.369]" and "Departure: 1:00 PM" sat
           beside a 23:00 Mehsana pickup. Now "Mehsana · 23:00" and the
           pickup date + time, the same moment the reminders count to. */
        if (!class_exists('Boarding')) { require_once __DIR__ . '/boarding.php'; }
        $sd     = Boarding::stopDisplay((string) ($row['boarding_stop'] ?? ''));
        $pickTs = (int) ($row['pickup_ts'] ?? 0) ?: Boarding::pickupTs((string) ($row['travel_date'] ?? ''), (string) ($row['boarding_stop'] ?? ''),
            ($row['boarding_time'] ?? null) !== null ? (string) $row['boarding_time'] : null, (string) ($row['dep_time'] ?? ''),
            (string) ($row['route_dep_time'] ?? ''), (int) ($row['slot'] ?? 1), (int) ($row['route_id'] ?? 0));
        $boardTxt = trim((string) ($sd['name'] ?? ''));
        if ($boardTxt !== '' && !empty($sd['time'])) {
            $boardTxt .= ' · ' . $sd['time'];
        }

        $ctx = [
            'route'        => trim((string) $row['from_city']) . ' → ' . trim((string) $row['to_city']),
            'date'         => $pickTs > 0 ? formatDate(date('Y-m-d', $pickTs)) : formatDate((string) $row['travel_date']),
            'depTime'      => $pickTs > 0 ? formatTime(date('H:i:s', $pickTs)) : formatTime((string) ($row['dep_time'] ?? '')),
            'pickupToday'  => $pickTs > 0 && date('Y-m-d', $pickTs) === date('Y-m-d') ? '1' : '0',
            'seats'        => $ctxSeats,
            'boarding'     => $boardTxt,
            'delayMinutes' => (int) ($row['delayMinutes'] ?? 0),
            'delayNote'    => (string) ($row['delayNote'] ?? ''),
            'cancelReason' => (string) ($row['cancelReason'] ?? ''),
        ];
        // 25 Nov 2026 (op5): the 2-hour reminder carries this passenger's pickup map + that place's phone
        $ctx += self::reminderExtras($row, $event);

        try {
            $res = Notify::tripEvent($booking, $event, $ctx);
        } catch (Throwable $e) {
            Logger::error('TripNotify send failed', ['pnr' => $booking['pnr'], 'event' => $event, 'err' => $e->getMessage()], 'notify');
            $res = ['ok' => false, 'channels' => '', 'detail' => $e->getMessage()];
        }

        if (!$viaBus) {   // the two automation_log events are logged by Notify itself
            Database::update('trip_events', [
                'channels' => substr($res['channels'], 0, 40),
                'ok'       => $res['ok'] ? 1 : 0,
                'detail'   => mb_substr(($retry ? self::RETRY_MARK . date('j M H:i') . ': ' : '') . $res['detail'], 0, 255),
            ], 'booking_id = :b AND schedule_id = :s AND `event` = :e',
               ['b' => $bookingId, 's' => $scheduleId, 'e' => $event]);
        }

        return $res;
    }
}
