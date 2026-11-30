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
    public const MAX_CHECKS = 400;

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

    /** Every open attempt on a booking that may still be asked about (newest first, at most 5). @return list<array> */
    public static function askable(int $bookingId): array
    {
        if (!self::ready() || $bookingId <= 0) {
            return [];
        }
        /* an expired row is still asked about for 30 minutes: a customer may pay at minute 14:59 */
        return Database::fetchAll(
            "SELECT * FROM pay_intents WHERE booking_id = :b AND state = 'open'
               AND (expires_at IS NULL OR expires_at > NOW() - INTERVAL 30 MINUTE) ORDER BY id DESC LIMIT 5",
            ['b' => $bookingId]
        );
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
            return Database::run(
                "UPDATE pay_intents SET state = :s, last_code = :c WHERE id = :i AND state = 'open'",
                ['s' => $state, 'c' => substr($code, 0, 20), 'i' => $id]
            ) === 1;
        } catch (Throwable $e) {
            return false;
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
