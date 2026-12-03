<?php
/**
 * =====================================================================
 *  VoiceFeed — "बोल्ने सहायक" reminder feed (wc1 B3, 2 Dec 2026).
 *
 *  The voice layer must never run a schedule of its own. This class only
 *  READS the claim rows the existing crons already wrote when they sent a
 *  push / WhatsApp, for the caller's own bookings:
 *
 *    trip_events       reminder_24h / 12h / 2h, departed, border, arrived  (cron/reminders.php)
 *    journey_notices   started, late, halt_*, border_near, drop_near, reached,
 *                      board_1h, ann (crew announcements)                 (cron/eta-alerts.php)
 *    eta_alert_steps   bus_near_15 / bus_near_5                            (cron/eta-alerts.php)
 *    pickup_call_marks pax_notified_at -> pickup_call                      (cron/pickup-calls.php)
 *    kv_store          'wa_pay_nudge' claim on a still-pending hold        (cron/campaigns.php)
 *
 *  Event names are the SAME strings the push carries (webpush payload.event),
 *  so the app has one phrase table for both inputs. An item never carries a
 *  name, a phone number or an amount: only the last 4 PNR characters, the
 *  boarding / drop place, a clock time and minutes.
 *
 *  Switches (database/upgrade-2026-12-02-voice-remind.sql, all default 0):
 *  voice_remind_on (master), voice_remind_customer_on, voice_remind_staff_on.
 * =====================================================================
 */

declare(strict_types=1);

if (!defined('SHG_APP')) {
    exit('No direct access.');
}

final class VoiceFeed
{
    /** How far back the feed looks (minutes). The app speaks only fresh items. */
    public const WINDOW_MIN = 180;
    public const MAX_ITEMS  = 20;
    public const MAX_BOOKINGS = 10;

    /** Spoken even in quiet hours: boarding now, bus near, pickup call, SOS (staff side). */
    public const URGENT = ['jn_board_1h', 'bus_near_5', 'jn_drop_near', 'pickup_call'];

    public static function on(): bool
    {
        return Settings::getBool('voice_remind_on', false);
    }

    public static function customerOn(): bool
    {
        return self::on() && Settings::getBool('voice_remind_customer_on', false);
    }

    public static function staffOn(): bool
    {
        return self::on() && Settings::getBool('voice_remind_staff_on', false);
    }

    /** Quiet hours + speed for the browser, clamped (a typo never breaks the page). */
    public static function config(): array
    {
        $hm = static function (string $v, string $def): string {
            return preg_match('/^([01]\d|2[0-3]):[0-5]\d$/', trim($v)) === 1 ? trim($v) : $def;
        };
        $rate = (float) Settings::getFloat('voice_rate', 0.9);
        if ($rate < 0.6 || $rate > 1.3) {
            $rate = 0.9;
        }

        return [
            'qf'   => $hm(Settings::getString('voice_quiet_from', '21:30'), '21:30'),
            'qt'   => $hm(Settings::getString('voice_quiet_to', '07:00'), '07:00'),
            'rate' => round($rate, 2),
        ];
    }

    /**
     * The staff panel's one script tag (admin/_guard.php prints it), or '' when
     * the switch is off - the page is then byte-for-byte what it was.
     */
    public static function staffScriptTag(): string
    {
        if (!self::staffOn() || !function_exists('admin_asset_url')) {
            return '';
        }
        $root = dirname(__DIR__);
        if (!is_file($root . '/assets/js/admin-voice.js') || !is_file($root . '/assets/js/38-voice.js')) {
            return '';
        }
        $cfg = self::config() + ['on' => 1, 'core' => admin_asset_url('assets/js/38-voice.js')];

        return '<script src="' . htmlspecialchars(admin_asset_url('assets/js/admin-voice.js'), ENT_QUOTES, 'UTF-8')
            . '" data-cfg="' . htmlspecialchars((string) json_encode($cfg, JSON_UNESCAPED_SLASHES), ENT_QUOTES, 'UTF-8')
            . '" defer></script>';
    }

    /* =================================================================
     *  Whose bookings
     * ================================================================= */

    /**
     * The signed-in customer's bookings that travel now-ish (or hold a seat):
     * a WhatsApp-verified account = its user_id + its own number (never the
     * walk-in placeholder); otherwise only the PNRs this browser session
     * booked - the same rule as api/my-bookings.php and Auth::customerMayOpen.
     *
     * @return list<int>
     */
    public static function sessionBookingIds(): array
    {
        $me = Auth::user();
        if ($me === null) {
            return [];
        }
        if (!class_exists('CustomerProfile')) {
            require_once INCLUDE_PATH . '/customerprofile.php';
        }
        $uid      = (int) ($me['id'] ?? 0);
        $verified = $uid > 0 && CustomerProfile::verifiedUserId() === $uid;
        $params   = [];
        if ($verified) {
            $phone = normalisePhone((string) ($me['phone'] ?? ''));
            $owner = 'b.user_id = :u';
            $params['u'] = $uid;
            if ($phone !== '' && !isPlaceholderPhone($phone)) {
                $owner = '(b.user_id = :u OR b.contact_phone = :p)';
                $params['p'] = $phone;
            }
        } else {
            $own = array_slice(Auth::ownPnrs(), -20);
            if ($own === []) {
                return [];
            }
            $marks = [];
            foreach (array_values($own) as $i => $p) {
                $marks[] = ':o' . $i;
                $params['o' . $i] = $p;
            }
            $owner = 'b.pnr IN (' . implode(',', $marks) . ')';
        }

        return self::activeIds($owner, $params);
    }

    /**
     * One booking opened by its keyed link (track page) - the same door as
     * track.php: WhereIs::authorised (key, owner, or office staff).
     *
     * @return list<int>
     */
    public static function keyedBookingIds(string $pnr, string $token): array
    {
        if ($pnr === '') {
            return [];
        }
        if (!class_exists('WhereIs')) {
            require_once INCLUDE_PATH . '/whereis.php';
        }
        $b = BookingService::findByPnr($pnr);
        if ($b === null || !WhereIs::authorised($b, $token)) {
            return [];
        }

        return self::activeIds('b.id = :b', ['b' => (int) $b['id']]);
    }

    /**
     * Of the owner's bookings, the ones a reminder can be about: confirmed with
     * a leg yesterday..+2 days, or a pending hold that has not run out.
     *
     * @param array<string,mixed> $params
     * @return list<int>
     */
    private static function activeIds(string $owner, array $params): array
    {
        $params['now'] = date('Y-m-d H:i:s');
        $rows = Database::fetchAll(
            "SELECT b.id FROM bookings b
              WHERE $owner
                AND ((b.status = 'confirmed' AND EXISTS (SELECT 1 FROM booking_legs bl WHERE bl.booking_id = b.id
                          AND bl.travel_date BETWEEN DATE_SUB(CURDATE(), INTERVAL 1 DAY) AND DATE_ADD(CURDATE(), INTERVAL 2 DAY)))
                  OR (b.status = 'pending' AND b.expires_at IS NOT NULL AND b.expires_at > :now))
              ORDER BY b.id DESC LIMIT " . self::MAX_BOOKINGS,
            $params
        );

        return array_map(static fn(array $r): int => (int) $r['id'], $rows);
    }

    /* =================================================================
     *  The feed
     * ================================================================= */

    /**
     * Everything the server already sent about these bookings in the last
     * WINDOW_MIN minutes, newest first.
     *
     * @param list<int> $ids
     * @return array{items: list<array<string,mixed>>, poll: int}
     */
    public static function feed(array $ids, ?int $now = null): array
    {
        $now = $now ?? time();
        $ids = array_values(array_unique(array_filter(array_map('intval', $ids), static fn(int $i): bool => $i > 0)));
        if ($ids === []) {
            return ['items' => [], 'poll' => 0];
        }
        $ids   = array_slice($ids, 0, self::MAX_BOOKINGS);
        $in    = implode(',', $ids);              // ints only, never user text
        $since = date('Y-m-d H:i:s', $now - self::WINDOW_MIN * 60);
        $legs  = self::legs($in);
        $pnrs  = [];
        foreach (Database::fetchAll("SELECT id, pnr, expires_at FROM bookings WHERE id IN ($in)") as $r) {
            $pnrs[(int) $r['id']] = ['pnr' => (string) $r['pnr'], 'exp' => (string) ($r['expires_at'] ?? '')];
        }
        $items = [];
        $add = static function (string $id, int $bid, int $sid, string $ev, int $age, array $extra = []) use (&$items, $legs, $pnrs, $now): void {
            if ($age < 0) {
                $age = 0;
            }
            $leg = $legs[$bid . ':' . $sid] ?? ($legs[$bid . ':main'] ?? null);
            $v   = [];
            if ($leg !== null) {
                $v['stop'] = $leg['stop'];
                if ($leg['pick'] > 0) {
                    $v['t'] = date('H:i', $leg['pick']);
                    $v['d'] = (int) round((strtotime(date('Y-m-d', $leg['pick'])) - strtotime(date('Y-m-d', $now))) / 86400);
                    $v['min'] = max(0, (int) floor(($leg['pick'] - $now) / 60));
                }
                if (in_array($ev, ['jn_drop_near', 'jn_reached', 'arrived'], true)) {
                    $v['stop'] = $leg['drop'];
                }
            }
            $items[] = [
                'id'     => $id,
                'ev'     => $ev,
                'pnr4'   => substr((string) ($pnrs[$bid]['pnr'] ?? ''), -4),
                'age'    => $age,
                'urgent' => in_array($ev, self::URGENT, true),
                'v'      => array_merge($v, $extra),
            ];
        };

        /* 1. trip reminders + milestones (created_at is the DB clock) */
        try {
            foreach (Database::fetchAll(
                "SELECT id, booking_id, schedule_id, event, TIMESTAMPDIFF(MINUTE, created_at, NOW()) AS age
                   FROM trip_events WHERE booking_id IN ($in) AND created_at >= NOW() - INTERVAL " . self::WINDOW_MIN . ' MINUTE'
            ) as $r) {
                $add('te:' . $r['id'], (int) $r['booking_id'], (int) $r['schedule_id'], (string) $r['event'], (int) $r['age']);
            }
        } catch (Throwable $e) {
        }

        /* 2. journey notices (PHP clock). A row "said by announcement" is skipped - the announcement itself is listed. */
        try {
            $annIds = [];
            $jn = Database::fetchAll(
                "SELECT id, booking_id, schedule_id, event, ekey, channels, created_at FROM journey_notices
                  WHERE booking_id IN ($in) AND created_at >= :s",
                ['s' => $since]
            );
            foreach ($jn as $r) {
                if ($r['event'] === 'ann' && ctype_digit((string) $r['ekey'])) {
                    $annIds[(int) $r['ekey']] = true;
                }
            }
            $ann = [];
            if ($annIds !== []) {
                foreach (Database::fetchAll('SELECT id, kind, minutes, text FROM trip_announcements WHERE id IN (' . implode(',', array_keys($annIds)) . ')') as $a) {
                    $ann[(int) $a['id']] = $a;
                }
            }
            $boardMin = max(30, min(120, Settings::getInt('board_1h_min', 60)));
            foreach ($jn as $r) {
                $age = (int) floor(($now - (int) strtotime((string) $r['created_at'])) / 60);
                $ev  = (string) $r['event'];
                $x   = [];
                if ($ev === 'ann') {
                    $a = $ann[(int) $r['ekey']] ?? null;
                    if ($a === null) {
                        continue;
                    }
                    $ev = 'jn_ann_' . preg_replace('/[^a-z0-9_]/', '', (string) $a['kind']);
                    $x  = ['text' => mb_substr(trim((string) $a['text']), 0, 160)];
                    if ($a['minutes'] !== null) {
                        $x['m'] = (int) $a['minutes'];
                    }
                } else {
                    if ((string) $r['channels'] === 'ann') {
                        continue;
                    }
                    if ($ev === 'late' && preg_match('/^b(\d+)$/', (string) $r['ekey'], $m) === 1) {
                        $x['late'] = (int) $m[1] * 30;
                    }
                    if ($ev === 'board_1h') {
                        $x['min'] = max(5, $boardMin - $age);
                    }
                    $ev = 'jn_' . $ev;
                }
                $add('jn:' . $r['id'], (int) $r['booking_id'], (int) $r['schedule_id'], $ev, $age, $x);
            }
        } catch (Throwable $e) {
        }

        /* 3. "bus near" 15 / 5 minute steps (live GPS) */
        try {
            foreach (Database::fetchAll(
                "SELECT id, booking_id, schedule_id, step_min, sent_at FROM eta_alert_steps
                  WHERE booking_id IN ($in) AND sent_at >= :s",
                ['s' => $since]
            ) as $r) {
                $age  = (int) floor(($now - (int) strtotime((string) $r['sent_at'])) / 60);
                $step = (int) $r['step_min'];
                $add('es:' . $r['id'], (int) $r['booking_id'], (int) $r['schedule_id'], 'bus_near_' . $step, $age,
                    ['min' => max(1, $step - $age), 'basis' => 'gps']);
            }
        } catch (Throwable $e) {
        }

        /* 4. pickup call: the passenger's timetable push (pickupcalls.php paxPayload) */
        try {
            $callMin = max(5, min(120, Settings::getInt('pickup_call_minutes', 30)));
            foreach (Database::fetchAll(
                "SELECT id, booking_id, pax_notified_at FROM pickup_call_marks
                  WHERE booking_id IN ($in) AND pax_notified_at IS NOT NULL AND pax_notified_at >= :s",
                ['s' => $since]
            ) as $r) {
                $age = (int) floor(($now - (int) strtotime((string) $r['pax_notified_at'])) / 60);
                $add('pc:' . $r['id'], (int) $r['booking_id'], 0, 'pickup_call', $age,
                    ['min' => max(0, $callMin - $age), 'basis' => 'timetable']);
            }
        } catch (Throwable $e) {
        }

        /* 5. payment due on a still-pending hold - only where the pay-nudge cron already claimed it.
              The time said is the hold's own end; never an amount, never "paid".
              The nudge's own exclusions are rechecked NOW (includes/wapaynudge.php): a UTR or a
              screenshot sent after the claim keeps the booking 'pending' until the office checks it,
              and "payment due" then would push a customer who already paid to pay twice. */
        try {
            foreach (Database::fetchAll(
                "SELECT b.id, b.expires_at, kv.kvalue FROM bookings b
                   JOIN kv_store kv ON kv.kscope = 'wa_pay_nudge' AND kv.kkey = CAST(b.id AS CHAR CHARACTER SET utf8mb4) COLLATE utf8mb4_unicode_ci
                  WHERE b.id IN ($in) AND b.status = 'pending' AND b.is_cod = 0 AND b.expires_at > :n
                    AND NOT EXISTS (SELECT 1 FROM payments p WHERE p.booking_id = b.id AND TRIM(COALESCE(p.utr_number, '')) <> '')
                    AND NOT EXISTS (SELECT 1 FROM payment_screenshots s WHERE s.booking_id = b.id)",
                ['n' => date('Y-m-d H:i:s', $now)]
            ) as $r) {
                $at  = (int) $r['kvalue'];
                $age = $at > 0 ? (int) floor(($now - $at) / 60) : 0;
                if ($age > self::WINDOW_MIN) {
                    continue;
                }
                $exp = (int) strtotime((string) $r['expires_at']);
                $add('pay:' . $r['id'], (int) $r['id'], 0, 'pay_due', $age,
                    ['t' => date('H:i', $exp), 'min' => max(0, (int) floor(($exp - $now) / 60)),
                     'd' => (int) round((strtotime(date('Y-m-d', $exp)) - strtotime(date('Y-m-d', $now))) / 86400)]);
            }
        } catch (Throwable $e) {
        }

        usort($items, static fn(array $a, array $b): int => $a['age'] <=> $b['age']);
        $items = array_slice($items, 0, self::MAX_ITEMS);

        /* poll hint: every 90 s only while a pickup is within -12 h .. +26 h; else the app asks on open only */
        $poll = 0;
        foreach ($legs as $k => $l) {
            if (str_ends_with($k, ':main') && $l['pick'] > 0 && $l['pick'] > $now - 12 * 3600 && $l['pick'] < $now + 26 * 3600) {
                $poll = 90;
                break;
            }
        }
        foreach ($pnrs as $p) {
            if ($p['exp'] !== '' && strtotime($p['exp']) > $now) {
                $poll = 90;
            }
        }

        return ['items' => $items, 'poll' => $poll];
    }

    /**
     * Each booking's legs, keyed "bookingId:scheduleId", plus "bookingId:main"
     * (outbound first): boarding / drop place names and the pickup time
     * (Boarding::pickupTs, the rule the reminder cron itself uses).
     *
     * @return array<string, array{stop: string, drop: string, pick: int}>
     */
    private static function legs(string $in): array
    {
        if (!class_exists('Boarding')) {
            require_once INCLUDE_PATH . '/boarding.php';
        }
        $out = [];
        try {
            $rows = Database::fetchAll(
                "SELECT bl.booking_id, bl.schedule_id, bl.leg_type, bl.travel_date, bl.boarding_stop, bl.drop_stop, bl.boarding_time,
                        COALESCE(s.dep_time_override, r.dep_time) AS dep_time, r.dep_time AS route_dep_time, s.slot, s.route_id,
                        s.delay_minutes
                   FROM booking_legs bl
                   JOIN schedules s ON s.id = bl.schedule_id
                   JOIN routes r ON r.id = s.route_id
                  WHERE bl.booking_id IN ($in)
                  ORDER BY bl.booking_id, (bl.leg_type = 'outbound') DESC, bl.id"
            );
        } catch (Throwable $e) {
            return [];
        }
        foreach ($rows as $r) {
            $pick = 0;
            try {
                $pick = Boarding::pickupTs((string) $r['travel_date'], (string) ($r['boarding_stop'] ?? ''),
                    $r['boarding_time'] !== null ? (string) $r['boarding_time'] : null, (string) ($r['dep_time'] ?? ''),
                    (string) ($r['route_dep_time'] ?? ''), (int) ($r['slot'] ?? 1), (int) ($r['route_id'] ?? 0));
            } catch (Throwable $e) {
                $pick = 0;
            }
            $leg = [
                'stop' => (string) (Boarding::stopDisplay((string) ($r['boarding_stop'] ?? ''))['name'] ?? ''),
                'drop' => (string) (Boarding::stopDisplay((string) ($r['drop_stop'] ?? ''))['name'] ?? ''),
                'pick' => $pick,
            ];
            $bid = (int) $r['booking_id'];
            $out[$bid . ':' . (int) $r['schedule_id']] = $leg;
            if (!isset($out[$bid . ':main'])) {
                $out[$bid . ':main'] = $leg;
            }
        }

        return $out;
    }
}
