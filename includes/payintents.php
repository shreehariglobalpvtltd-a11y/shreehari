<?php
/**
 * =====================================================================
 *  includes/payintents.php — PayIntents (pg1, 30 Nov 2026)
 *
 *  One row per ONLINE payment attempt that the system can ask the bank
 *  about: ICICI's hosted sale page (kind 'sale') and its in-page dynamic
 *  UPI QR (kind 'upi_qr') today; a later provider (PhonePe PG, Paytm,
 *  Amazon Pay, BHIM collect…) writes the same row with its own provider
 *  key, so the animated pay sheet (smartpay.php + api/paylive.php) works
 *  for every one of them unchanged.
 *
 *  Kinds: 'sale' (the bank's page), 'upi_qr' (a QR the customer tapped /
 *  saw), 'upi_pre' (pg2 review: a QR fetched while the page was idle -
 *  not asked about, keeps no seat, until the tap promotes it).
 *
 *  Rules:
 *   - a row never confirms money by itself: a provider success goes
 *     through that provider's own signed path (ICICI: icici_apply_*), and
 *     PayAuto decides as before;
 *   - the server asks the bank at most once every few seconds per row
 *     (claimCheck: one atomic UPDATE), whatever the number of open tabs;
 *   - everything is a no-op until the migration has run (ready()).
 *
 *  Table: database/upgrade-2026-11-30-pg1-pay-intents.sql
 * =====================================================================
 */
declare(strict_types=1);

if (!defined('SHG_APP')) {
    http_response_code(403);
    exit('Forbidden');
}

final class PayIntents
{
    /* qh1 (1 Jan 2027): 400 questions were used up after 20 minutes of a 3-second poll; an hour's QR needs more, or money paid late is never seen */
    public const MAX_CHECKS = 1600;
    /** qh1 (owner: "qr code ko time 1 hour rakhdeu"): how long a bank QR may be paid here. The bank's own limit is 24 hours. */
    public const QR_SECONDS = 3600;

    private static ?bool $ready = null;

    private function __construct() {}

    public static function ready(): bool
    {
        if (self::$ready === null) {
            try {
                self::$ready = Database::exists(
                    "SELECT 1 FROM information_schema.tables WHERE table_schema = DATABASE() AND table_name = 'pay_intents'"
                );
            } catch (Throwable $e) {
                self::$ready = false;
            }
        }
        return self::$ready;
    }

    public static function flush(): void
    {
        self::$ready = null;
    }

    /** A new open attempt. Returns its id (0 = table missing / duplicate ref). */
    public static function create(?int $bookingId, string $provider, string $kind, string $ref, float $amount,
                                  string $env, ?string $upi = null, int $ttl = 900, ?int $by = null, string $currency = 'INR'): int
    {
        if (!self::ready() || $ref === '' || $amount <= 0) {
            return 0;
        }
        try {
            return Database::insert('pay_intents', [
                'booking_id' => $bookingId !== null && $bookingId > 0 ? $bookingId : null,
                'provider'   => substr($provider, 0, 20),
                'kind'       => substr($kind, 0, 12),
                'ref'        => substr($ref, 0, 40),
                'amount'     => round($amount, 2),
                'currency'   => strtoupper(substr($currency, 0, 3)),
                'upi'        => $upi !== null ? substr($upi, 0, 600) : null,
                'state'      => 'open',
                'env'        => substr($env, 0, 12),
                'expires_at' => date('Y-m-d H:i:s', time() + max(60, $ttl)),
                'created_by' => $by,
            ]);
        } catch (Throwable $e) {
            return 0;
        }
    }

    public static function byRef(string $ref): ?array
    {
        if (!self::ready() || $ref === '') {
            return null;
        }
        return Database::fetch('SELECT * FROM pay_intents WHERE ref = :r LIMIT 1', ['r' => $ref]);
    }

    /** The newest still-open, unexpired attempt on a booking ('' = any kind). */
    public static function openFor(int $bookingId, string $kind = ''): ?array
    {
        if (!self::ready() || $bookingId <= 0) {
            return null;
        }
        $sql = "SELECT * FROM pay_intents WHERE booking_id = :b AND state = 'open' AND (expires_at IS NULL OR expires_at > NOW())"
             . ($kind !== '' ? ' AND kind = :k' : '') . ' ORDER BY id DESC LIMIT 1';
        return Database::fetch($sql, $kind !== '' ? ['b' => $bookingId, 'k' => $kind] : ['b' => $bookingId]);
    }

    /**
     * pg2 review: the newest open, unexpired Instant UPI QR on a booking - a tapped one
     * ('upi_qr') or one fetched while the page was idle ('upi_pre', see promote()).
     */
    public static function openQr(int $bookingId): ?array
    {
        if (!self::ready() || $bookingId <= 0) {
            return null;
        }
        return Database::fetch(
            "SELECT * FROM pay_intents WHERE booking_id = :b AND state = 'open' AND kind IN ('upi_qr', 'upi_pre')
               AND (expires_at IS NULL OR expires_at > NOW()) ORDER BY id DESC LIMIT 1",
            ['b' => $bookingId]
        );
    }

    /**
     * pg2 review: a QR fetched while the page was idle is kind 'upi_pre' - nobody has seen it,
     * so the bank is not asked about it on every poll, and it keeps no seat. The customer's tap
     * (or the sheet showing it) turns it into a real attempt ('upi_qr'). true = this call moved it.
     */
    public static function promote(int $id): bool
    {
        if (!self::ready() || $id <= 0) {
            return false;
        }
        try {
            return Database::run(
                "UPDATE pay_intents SET kind = 'upi_qr' WHERE id = :i AND kind = 'upi_pre' AND state = 'open'",
                ['i' => $id]
            ) === 1;
        } catch (Throwable $e) {
            return false;
        }
    }

    /** Every open attempt on a booking that may still be asked about (newest first, at most 5). @return list<array> */
    public static function askable(int $bookingId): array
    {
        if (!self::ready() || $bookingId <= 0) {
            return [];
        }
        /* an expired row is still asked about for 30 minutes: a customer may pay at minute 14:59.
           pg2 review: an idle-fetched QR nobody tapped ('upi_pre') is not an attempt yet */
        return Database::fetchAll(
            "SELECT * FROM pay_intents WHERE booking_id = :b AND state = 'open' AND kind <> 'upi_pre'
               AND (expires_at IS NULL OR expires_at > NOW() - INTERVAL 30 MINUTE) ORDER BY id DESC LIMIT 5",
            ['b' => $bookingId]
        );
    }

    /** pg2 review: the session key of the way back from the bank (see rememberReturn). */
    public const RETURN_KEY = 'shg_pg_return';

    /**
     * pg2 review: the bank page was opened from THIS browser for $pnr - the way back from the bank
     * (payment_return.php -> smartpay.php, no key in the URL) may show this booking's pay page and
     * ask its status (smartpay.php, api/paylive.php). Deliberately NOT Auth::rememberOwnPnr: that
     * list is the booking browser's own and opens cancel / My Bookings, which a keyed link never may.
     * Short-lived (the attempt's window + 30 min, at most 3 h), the last 10 PNRs.
     */
    public static function rememberReturn(string $pnr, int $ttl): void
    {
        $pnr = strtoupper(trim($pnr));
        if ($pnr === '') {
            return;
        }
        $now  = time();
        $list = [];
        foreach ((array) ($_SESSION[self::RETURN_KEY] ?? []) as $p => $until) {
            if (is_string($p) && $p !== $pnr && is_numeric($until) && (int) $until > $now) {
                $list[$p] = (int) $until;
            }
        }
        $list[$pnr] = $now + max(600, min(10800, $ttl + 1800));
        $_SESSION[self::RETURN_KEY] = array_slice($list, -10, null, true);
    }

    /** pg2 review: is this browser on its way back from the bank page it opened for $pnr? */
    public static function returnOwns(string $pnr): bool
    {
        $until = $_SESSION[self::RETURN_KEY][strtoupper(trim($pnr))] ?? 0;
        return is_numeric($until) && (int) $until > time();
    }

    /**
     * May the server ask the bank about this row now? At most once every $gap seconds and
     * MAX_CHECKS times in all - one atomic UPDATE, so many open tabs still make one call.
     */
    public static function claimCheck(int $id, int $gap = 4): bool
    {
        if (!self::ready() || $id <= 0) {
            return false;
        }
        try {
            return Database::run(
                "UPDATE pay_intents SET checks = checks + 1, last_check_at = NOW()
                  WHERE id = :i AND state = 'open' AND checks < :m
                    AND (last_check_at IS NULL OR last_check_at <= NOW() - INTERVAL " . max(1, $gap) . ' SECOND)',
                ['i' => $id, 'm' => self::MAX_CHECKS]
            ) === 1;
        } catch (Throwable $e) {
            return false;
        }
    }

    public static function note(int $id, string $code): void
    {
        if (self::ready() && $id > 0) {
            try {
                Database::update('pay_intents', ['last_code' => substr($code, 0, 20)], 'id = :i', ['i' => $id]);
            } catch (Throwable $e) {
            }
        }
    }

    /**
     * paid | failed | expired - only an open row moves. true = this call moved it (so a
     * "paid" event / office alert fires once, however many tabs or callers saw the result).
     * pg2: last_code HELD on a paid row = the bank took the money but the booking could not
     * take it (amount changed, booking closed) - the office settles it by hand.
     */
    public static function finish(int $id, string $state, string $code = ''): bool
    {
        if (!self::ready() || $id <= 0 || !in_array($state, ['paid', 'failed', 'expired'], true)) {
            return false;
        }
        try {
            $moved = Database::run(
                "UPDATE pay_intents SET state = :s, last_code = :c WHERE id = :i AND state = 'open'",
                ['s' => $state, 'c' => substr($code, 0, 20), 'i' => $id]
            ) === 1;
        } catch (Throwable $e) {
            return false;
        }
        if ($moved) {
            self::auditMove($id, $state, $code);
        }
        return $moved;
    }

    /**
     * p1 (14 Dec 2026, P3-4): every money state change of an attempt leaves an audit row - paid, paid but
     * HELD (code 'HELD': the bank took it, the booking could not), failed, expired. Only the call that really
     * moved the row writes it (the UPDATE above hit exactly 1 row), so return + advice + sweep write one.
     */
    private static function auditMove(int $id, string $state, string $code): void
    {
        try {
            $r = Database::fetch(
                'SELECT i.booking_id, i.provider, i.kind, i.ref, i.amount, i.currency, b.pnr
                   FROM pay_intents i LEFT JOIN bookings b ON b.id = i.booking_id WHERE i.id = :i',
                ['i' => $id]
            );
            if ($r === null) {
                return;
            }
            $pnr = (string) ($r['pnr'] ?? '');
            Logger::audit('pay_intent.' . $state,
                $pnr !== '' ? 'booking' : 'pay_intent',
                $pnr !== '' ? $pnr : (string) $id,
                ['state' => 'open'],
                [
                    'state'    => $state,
                    'code'     => substr($code, 0, 20),
                    'ref_tail' => substr((string) ($r['ref'] ?? ''), -6),
                    'amount'   => round((float) ($r['amount'] ?? 0), 2),
                    'currency' => (string) ($r['currency'] ?? ''),
                    'provider' => (string) ($r['provider'] ?? ''),
                    'kind'     => (string) ($r['kind'] ?? ''),
                    'intent'   => $id,
                ],
                'Online payment attempt ' . $state . ($code === 'HELD' ? ' (HELD: paid at the bank, the booking could not take it - settle by hand)' : '')
            );
        } catch (Throwable $e) {
            // the pay_intents row itself is the record
        }
    }

    /** pg2: the newest attempt on a booking, whatever its state (the sheet shows a decline). */
    public static function latestFor(int $bookingId): ?array
    {
        if (!self::ready() || $bookingId <= 0) {
            return null;
        }
        return Database::fetch('SELECT * FROM pay_intents WHERE booking_id = :b ORDER BY id DESC LIMIT 1', ['b' => $bookingId]);
    }

    /** pg2: open attempts of one kind still inside their window (a cap on new hosted sales). */
    public static function openCount(int $bookingId, string $kind): int
    {
        if (!self::ready() || $bookingId <= 0) {
            return 0;
        }
        return (int) Database::scalar(
            "SELECT COUNT(*) FROM pay_intents WHERE booking_id = :b AND kind = :k AND state = 'open' AND expires_at > NOW()",
            ['b' => $bookingId, 'k' => $kind], 0
        );
    }

    /**
     * pg2: the bank took the money for this booking (a paid row): 'paid' | 'held' (paid at
     * the bank, the booking could not take it - the office settles it) | '' (nothing yet).
     */
    public static function moneyState(int $bookingId): string
    {
        if (!self::ready() || $bookingId <= 0) {
            return '';
        }
        $codes = Database::fetchAll("SELECT last_code FROM pay_intents WHERE booking_id = :b AND state = 'paid' ORDER BY id DESC LIMIT 5", ['b' => $bookingId]);
        if ($codes === []) {
            return '';
        }
        foreach ($codes as $c) {
            if ((string) ($c['last_code'] ?? '') !== 'HELD') {
                return 'paid';
            }
        }
        return 'held';
    }

    /**
     * pg2: keep an open attempt payable a little longer (the hold was just extended) - only
     * later, never past $until, and never past $cap (the bank QR's own window).
     */
    public static function extend(int $id, int $until, int $cap): void
    {
        if (!self::ready() || $id <= 0) {
            return;
        }
        $to = min($until, $cap);
        try {
            Database::run(
                "UPDATE pay_intents SET expires_at = :t WHERE id = :i AND state = 'open' AND (expires_at IS NULL OR expires_at < :t2)",
                ['t' => date('Y-m-d H:i:s', $to), 't2' => date('Y-m-d H:i:s', $to), 'i' => $id]
            );
        } catch (Throwable $e) {
        }
    }
}
