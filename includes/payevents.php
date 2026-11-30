<?php
/**
 * =====================================================================
 *  PayEvents — who opened the payment QR, and when (20 Sep 2026)
 *
 *  A UPI QR is paid inside the passenger's own bank app. Nothing reports
 *  back to us, so "has this person paid?" can only be answered by the UTR
 *  they submit or by the money landing in the account — never by the QR
 *  itself. Anyone promising otherwise is guessing.
 *
 *  What we CAN see is INTENT, and that is worth a lot at the desk:
 *    qr_view  — the payment image with the amount was opened
 *    pay_open — the tap-to-pay link was tapped (a UPI app was launched)
 *
 *  Meta and WhatsApp fetch the image themselves when a message is sent,
 *  so those hits are flagged is_bot and kept out of the desk's view.
 *
 *  pg3-01 (30 Nov 2026) — measure the pay funnel:
 *    · `kind` is allow-listed (KINDS): the kinds the server already logs,
 *      the pay-sheet funnel the plan names, and pg2's Pay Lab names
 *      (pl_open / pl_app / pl_paid, stored as they come so pg2's funnel
 *      keeps counting them; canonical() reads them as sheet_open / app_tap /
 *      pay_ok). Anything else is dropped, never stored.
 *    · `meta` (payment_events.meta VARCHAR(80), database/upgrade-2026-11-30-
 *      pg3-pay-meta.sql) keeps only app / pl / sf / ms / act, each value
 *      [a-z0-9_]{1,12} and never a run of 8+ digits: no phone number, name
 *      or UTR can ever reach this table. Before the migration runs the row
 *      is written without it.
 *    · beacon() is api/paybeacon.php: the pay sheet's own sendBeacon. It
 *      writes only funnel kinds, only for a booking the caller may open
 *      (the ticket key k, or the session that owns it), at most BEACON_CAP
 *      rows per booking, and never says why it dropped a call.
 * =====================================================================
 */

declare(strict_types=1);

if (!defined('SHG_APP')) {
    http_response_code(403);
    exit('Forbidden');
}

final class PayEvents
{
    /** Kinds the server itself logs (pay-image, pay.php, ICICI pages, the pay sheet's claim). */
    public const SERVER_KINDS = ['qr_view', 'pay_open', 'pay_claim', 'icici_open', 'icici_qr', 'icici_paid', 'icici_fail'];

    /** pg3-01: the pay-sheet funnel (plan pay-pg3 §3.2). The beacon may write these. */
    public const FUNNEL_KINDS = ['sheet_open', 'app_tap', 'app_back', 'app_noapp', 'proof_sent',
                                 'pay_ok', 'pay_fail', 'pay_pending', 'sheet_close', 'hold_end'];

    /** pg2's Pay Lab funnel names: accepted and stored as written, read as the canonical kind. */
    public const ALIASES = ['pl_open' => 'sheet_open', 'pl_app' => 'app_tap', 'pl_paid' => 'pay_ok'];

    /** The only meta keys kept. app = the UPI app, pl = platform, sf = surface, ms = a duration, act = an action. */
    public const META_KEYS = ['app', 'pl', 'sf', 'ms', 'act'];

    /** Beacon rows per booking, at most. */
    public const BEACON_CAP = 30;

    private static ?bool $hasMeta = null;

    /** @return list<string> every kind a row may carry */
    public static function kinds(): array
    {
        return array_values(array_merge(self::SERVER_KINDS, self::FUNNEL_KINDS, array_keys(self::ALIASES)));
    }

    /** @return list<string> the kinds a browser may report through the beacon */
    public static function beaconKinds(): array
    {
        return array_values(array_merge(self::FUNNEL_KINDS, array_keys(self::ALIASES)));
    }

    /** pl_open -> sheet_open, …; any other kind is its own canonical name. */
    public static function canonical(string $kind): string
    {
        return self::ALIASES[$kind] ?? $kind;
    }

    public static function log(?int $bookingId, string $pnr, string $kind, array $meta = []): void
    {
        try {
            if (!in_array($kind, self::kinds(), true)) {
                return;   // pg3-01: an unknown kind is never stored
            }
            $ua  = mb_substr((string) ($_SERVER['HTTP_USER_AGENT'] ?? ''), 0, 255);
            $row = [
                'booking_id' => ($bookingId !== null && $bookingId > 0) ? $bookingId : null,
                'pnr'        => mb_substr(strtoupper(trim($pnr)), 0, 40),
                'kind'       => $kind,
                'is_bot'     => self::looksAutomated($ua) ? 1 : 0,
                'ip'         => mb_substr((string) Security::clientIp(), 0, 45),
                'user_agent' => $ua,
            ];
            $m = self::meta($meta);
            if ($m !== '' && self::hasMeta()) {
                $row['meta'] = $m;
            }
            Database::insert('payment_events', $row);
        } catch (Throwable $e) {
            // Tracking must never break the page a customer is paying on.
        }
    }

    /**
     * The allow-listed meta, as "app=gpay&pl=android&ms=420" (at most 80 characters).
     * A key not on the list, a value that is not [a-z0-9_]{1,12} after lower-casing, or a
     * value holding 8 or more digits in a row (a phone number, a UTR) is dropped.
     *
     * @param array<mixed> $in
     */
    public static function meta(array $in): string
    {
        $out = '';
        foreach (self::META_KEYS as $k) {
            if (!array_key_exists($k, $in)) {
                continue;
            }
            $v = $in[$k];
            if (is_int($v) || (is_float($v) && is_finite($v))) {
                $v = (string) (int) round((float) $v);
            } elseif (!is_string($v)) {
                continue;
            }
            $v = strtolower(trim($v));
            if (preg_match('/^[a-z0-9_]{1,12}$/', $v) !== 1 || preg_match('/\d{8,}/', $v) === 1) {
                continue;
            }
            $pair = $k . '=' . $v;
            if (strlen($out) + strlen($pair) + ($out === '' ? 0 : 1) > 80) {
                break;
            }
            $out .= ($out === '' ? '' : '&') . $pair;
        }
        return $out;
    }

    /** payment_events.meta exists (the pg3 migration has run). */
    public static function hasMeta(): bool
    {
        if (self::$hasMeta === null) {
            try {
                Database::query('SELECT meta FROM payment_events LIMIT 0');
                self::$hasMeta = true;
            } catch (Throwable $e) {
                self::$hasMeta = false;
            }
        }
        return self::$hasMeta;
    }

    /** Forget the cached column check (tests). */
    public static function flush(): void
    {
        self::$hasMeta = null;
    }

    /**
     * The ticket key for a PNR: the same value as Ticket::downloadToken() (the k on every ticket
     * and pay link). Repeated here so the beacon does not load the ticket builder; a test keeps
     * the two equal.
     */
    public static function ticketKey(string $pnr): string
    {
        return substr(Security::sign('ticket-dl|' . strtoupper(trim($pnr))), 0, 20);
    }

    /**
     * api/paybeacon.php: one funnel event from the pay sheet (sendBeacon, JSON
     * {pnr, k, kind, meta{app, pl, sf, ms, act}}). Returns what happened, for tests only;
     * the endpoint answers 204 whatever this says.
     *
     *   ok    a row was written
     *   off   pay3_beacon_on is off
     *   bad   not JSON / too long
     *   kind  not a funnel kind (a server kind such as icici_paid is never taken from a browser)
     *   pnr   not a PNR we have
     *   key   neither the ticket key nor the session that owns the booking
     *   cap   the booking already has BEACON_CAP beacon rows
     *   rate  too many calls from this address
     *   err   anything else (swallowed)
     */
    public static function beacon(string $raw): string
    {
        try {
            if (!Settings::getBool('pay3_beacon_on', true)) {
                return 'off';
            }
            if ($raw === '' || strlen($raw) > 2000) {
                return 'bad';
            }
            $b = json_decode($raw, true);
            if (!is_array($b)) {
                return 'bad';
            }
            $kind = is_string($b['kind'] ?? null) ? $b['kind'] : '';
            if (!in_array($kind, self::beaconKinds(), true)) {
                return 'kind';
            }
            $pnr = strtoupper(trim(is_string($b['pnr'] ?? null) ? $b['pnr'] : ''));
            if (!Security::isValidPnr($pnr)) {
                return 'pnr';
            }
            if (!Security::rateLimit('paybeacon', Security::clientIp(), 120, 60)) {
                return 'rate';
            }
            $booking = Database::fetch('SELECT * FROM bookings WHERE pnr = :p LIMIT 1', ['p' => $pnr]);
            if ($booking === null) {
                return 'pnr';
            }
            $k = is_string($b['k'] ?? null) ? trim($b['k']) : '';
            $mayOpen = ($k !== '' && hash_equals(self::ticketKey($pnr), $k));
            if (!$mayOpen) {
                try {
                    $mayOpen = Auth::customerMayOpen($booking);
                } catch (Throwable $e) {
                    $mayOpen = false;
                }
            }
            if (!$mayOpen) {
                return 'key';
            }
            $bid   = (int) $booking['id'];
            $kinds = "'" . implode("','", self::beaconKinds()) . "'";   // constants above, [a-z_] only
            $have  = (int) Database::scalar(
                "SELECT COUNT(*) FROM payment_events WHERE booking_id = :b AND kind IN ($kinds)",
                ['b' => $bid],
                0
            );
            if ($have >= self::BEACON_CAP) {
                return 'cap';
            }
            self::log($bid, $pnr, $kind, is_array($b['meta'] ?? null) ? $b['meta'] : []);
            return 'ok';
        } catch (Throwable $e) {
            return 'err';
        }
    }

    /** Link previews and crawlers, not a passenger looking at the QR. */
    private static function looksAutomated(string $ua): bool
    {
        if (trim($ua) === '') {
            return true;
        }
        foreach (['facebookexternalhit', 'whatsapp', 'bot', 'crawler', 'spider', 'preview', 'curl', 'wget', 'python', 'okhttp'] as $needle) {
            if (stripos($ua, $needle) !== false) {
                return true;
            }
        }
        return false;
    }

    /**
     * Per-booking counts for the admin list.
     *
     * @param  array<int, mixed> $bookingIds
     * @return array<int, array{qr: int, link: int, last: string}>
     */
    public static function summary(array $bookingIds): array
    {
        $ids = [];
        foreach ($bookingIds as $id) {
            $id = (int) $id;
            if ($id > 0) {
                $ids[$id] = $id;
            }
        }
        if ($ids === []) {
            return [];
        }

        // Ints only — cast above, so this list is safe to inline.
        $rows = Database::fetchAll(
            "SELECT e.booking_id,
                    SUM(e.kind = 'qr_view')  AS qr,
                    SUM(e.kind = 'pay_open') AS link,
                    MAX(e.created_at)        AS last_seen,
                    SUBSTRING_INDEX(GROUP_CONCAT(e.user_agent ORDER BY e.id DESC SEPARATOR '||'), '||', 1) AS last_ua
               FROM payment_events e
              WHERE e.is_bot = 0
                AND e.booking_id IN (" . implode(',', $ids) . ")
              GROUP BY e.booking_id"
        );

        $out = [];
        foreach ($rows as $r) {
            $out[(int) $r['booking_id']] = [
                'qr'     => (int) $r['qr'],
                'link'   => (int) $r['link'],
                'last'   => (string) $r['last_seen'],
                'device' => self::device((string) ($r['last_ua'] ?? '')),
            ];
        }
        return $out;
    }

    /** The phone the passenger used, as the desk would say it. */
    public static function device(string $ua): string
    {
        foreach ([
            'iPhone'  => 'iPhone',
            'iPad'    => 'iPad',
            'Android' => 'Android',
            'Windows' => 'Windows',
            'Macintosh' => 'Mac',
            'Linux'   => 'Linux',
        ] as $needle => $name) {
            if (stripos($ua, $needle) !== false) {
                return $name;
            }
        }
        return 'unknown device';
    }

    /** Full trail for one booking, newest first. */
    public static function forBooking(int $bookingId, int $limit = 20): array
    {
        return Database::fetchAll(
            'SELECT kind, is_bot, ip, user_agent, created_at
               FROM payment_events
              WHERE booking_id = :b
              ORDER BY id DESC
              LIMIT ' . max(1, min(100, $limit)),
            ['b' => $bookingId]
        );
    }
}
