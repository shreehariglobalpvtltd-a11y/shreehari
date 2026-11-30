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
 *    · `kind` is allow-listed (isKind): the kinds the server already logs,
 *      the pay-sheet funnel the plan names, and the names pg2's Pay Lab
 *      really writes on the server (pl_open, pl_app_<app> such as
 *      pl_app_gpay, pl_paid, pl_held, pl_sale_paid, pl_sale_held - stored as
 *      they come so pg2's funnel keeps counting them; canonical() reads them
 *      as sheet_open / app_tap / pay_ok / pay_pending). Anything else is
 *      dropped, never stored.
 *    · `meta` (payment_events.meta VARCHAR(80), database/upgrade-2026-11-30-
 *      pg3-pay-meta.sql) keeps only app / pl / sf / ms / act, and each one
 *      only from its own short list of known words (ms: a number of at most
 *      7 digits): no phone number, name or UTR can ever reach this table.
 *      Before the migration runs the row is written without it.
 *    · The funnel rows (FUNNEL_KINDS and pg2's pl_*) are counts only: no IP
 *      and no browser string (pg2's rule for its pl_* rows, kept for ours).
 *    · beacon() is api/paybeacon.php: the pay sheet's own sendBeacon. It
 *      writes only FUNNEL_KINDS (never a server kind, never pg2's pl_* - a
 *      browser can never claim pl_paid), only for a booking the caller may
 *      open (the ticket key k, or the session that owns it), at most
 *      BEACON_CAP funnel rows per booking, and never says why it dropped a call.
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

    /**
     * pg2's Pay Lab names, written by pg2's SERVER code only (api/paylive.php, payment/icici_booking.php):
     * accepted by log() and stored as written, read as the canonical kind. Never taken from the beacon.
     * pl_app is kept although pg2 writes pl_app_<app> (PG2_APP_KIND) - harmless, and an older name.
     */
    public const ALIASES = [
        'pl_open'      => 'sheet_open',
        'pl_app'       => 'app_tap',
        'pl_paid'      => 'pay_ok',
        'pl_held'      => 'pay_pending',
        'pl_sale_paid' => 'pay_ok',
        'pl_sale_held' => 'pay_pending',
    ];

    /** pg2's 'pl_app_' . paylive_app(...): pl_app_gpay / _phonepe / _paytm / _bhim / _any / _qr. Read as app_tap. */
    public const PG2_APP_KIND = '/^pl_app_[a-z]{1,8}$/';

    /** The only meta keys kept. app = the UPI app, pl = platform, sf = surface, ms = a duration, act = an action. */
    public const META_KEYS = ['app', 'pl', 'sf', 'ms', 'act'];

    /** The words each meta key may carry (ms: digits only, see meta()). Anything else is dropped. */
    public const META_VALUES = [
        'app' => ['gpay', 'phonepe', 'paytm', 'bhim', 'cred', 'amazon', 'any', 'qr', 'other'],
        'pl'  => ['android', 'ios', 'desktop', 'other'],
        'sf'  => ['smartpay', 'pay', 'paylive', 'ticket', 'share', 'quick', 'whatsapp', 'other'],
        'act' => ['close', 'back', 'save', 'share', 'copy', 'download', 'retry', 'other'],
    ];

    /** Beacon (funnel) rows per booking, at most. */
    public const BEACON_CAP = 30;

    private static ?bool $hasMeta = null;

    /** @return list<string> every kind named outright (pg2's pl_app_<app> is matched by PG2_APP_KIND, see isKind) */
    public static function kinds(): array
    {
        return array_values(array_merge(self::SERVER_KINDS, self::FUNNEL_KINDS, array_keys(self::ALIASES)));
    }

    /** May a row carry this kind? The named kinds, plus pg2's pl_app_<app> (a strict pattern, not a bare "pl_"). */
    public static function isKind(string $kind): bool
    {
        return in_array($kind, self::kinds(), true) || preg_match(self::PG2_APP_KIND, $kind) === 1;
    }

    /**
     * @return list<string> the kinds a browser may report through the beacon: the funnel only. pg2's pl_* names are
     * server truth (pl_paid = the bank's own Status Check said paid), so a browser can never write one.
     */
    public static function beaconKinds(): array
    {
        return self::FUNNEL_KINDS;
    }

    /** The funnel rows: counts only, stored with no IP and no browser string. */
    private static function anonymous(string $kind): bool
    {
        return in_array($kind, self::FUNNEL_KINDS, true) || str_starts_with($kind, 'pl_');
    }

    /** pl_open -> sheet_open, pl_app_gpay -> app_tap, pl_held -> pay_pending, …; any other kind is its own canonical name. */
    public static function canonical(string $kind): string
    {
        if (isset(self::ALIASES[$kind])) {
            return self::ALIASES[$kind];
        }
        return preg_match(self::PG2_APP_KIND, $kind) === 1 ? 'app_tap' : $kind;
    }

    public static function log(?int $bookingId, string $pnr, string $kind, array $meta = []): void
    {
        try {
            if (!self::isKind($kind)) {
                return;   // pg3-01: an unknown kind is never stored
            }
            $ua   = mb_substr((string) ($_SERVER['HTTP_USER_AGENT'] ?? ''), 0, 255);
            $anon = self::anonymous($kind);
            $row  = [
                'booking_id' => ($bookingId !== null && $bookingId > 0) ? $bookingId : null,
                'pnr'        => mb_substr(strtoupper(trim($pnr)), 0, 40),
                'kind'       => $kind,
                /* pg2's pl_* rows are written by the server (a cron, the bank's answer): never a "bot" view */
                'is_bot'     => !str_starts_with($kind, 'pl_') && self::looksAutomated($ua) ? 1 : 0,
                'ip'         => $anon ? null : mb_substr((string) Security::clientIp(), 0, 45),
                'user_agent' => $anon ? null : $ua,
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
     * A key not on the list is dropped. app / pl / sf / act keep only a word from META_VALUES
     * (lower-cased); ms keeps only a whole number of 0 to 7 digits. So a name ("Sita"), a phone
     * number split across keys ("98765" + "43210") or a UTR can never be stored.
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
            if ($k === 'ms') {
                if (is_int($v) || (is_float($v) && is_finite($v))) {
                    $v = (string) (int) round((float) $v);
                } elseif (!is_string($v)) {
                    continue;
                }
                $v = trim($v);
                if (preg_match('/^\d{1,7}$/', $v) !== 1) {
                    continue;
                }
                $v = (string) (int) $v;
            } else {
                if (!is_string($v)) {
                    continue;
                }
                $v = strtolower(trim($v));
                if (!in_array($v, self::META_VALUES[$k] ?? [], true)) {
                    continue;
                }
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
     *   kind  not a funnel kind (a server kind such as icici_paid, or pg2's pl_paid / pl_open, is never
     *         taken from a browser)
     *   pnr   not a PNR we have
     *   key   neither the ticket key nor the session that owns the booking
     *   cap   the booking already has BEACON_CAP funnel rows (server rows such as pg2's pl_open do not count)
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
            $kinds = "'" . implode("','", self::FUNNEL_KINDS) . "'";   // constants above, [a-z_] only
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
