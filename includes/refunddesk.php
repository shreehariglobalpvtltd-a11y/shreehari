<?php
/**
 * =====================================================================
 *  includes/refunddesk.php — RefundDesk (p1, 14 Dec 2026, P4-2 / P4-4 display)
 *
 *  The refund desk's four (five) decisions, each ONE admin click on
 *  admin/refunds.php. The owner settles every refund by hand: nothing in
 *  this file runs from a cron, in bulk, or calls a bank / gateway.
 *
 *    approve   pending  -> processed   (refunds row 'approved', or 'paid'
 *                                       when the method + UTR are given in
 *                                       the same click)
 *    markPaid  refunds 'approved' -> 'paid'   (method, UTR for UPI / bank /
 *                                       gateway / eSewa, unique per method)
 *    deny      pending  -> denied      (a reason is required; the customer
 *                                       is told it)
 *    reopen    denied   -> pending
 *    record    none     -> pending     (money the system knows was paid on a
 *                                       closed booking - the "Held money"
 *                                       list - is put on the desk by hand;
 *                                       amount stays for the owner to type)
 *
 *  Every decision:
 *    - runs in Database::transaction with the booking row locked
 *      (SELECT … FOR UPDATE) and a conditional UPDATE … WHERE
 *      refund_status = <expected>; 0 rows = "already done" - no second
 *      audit row, no second message (a double click / double POST / two
 *      tabs settle once);
 *    - writes Logger::audit inside the same transaction, with before / after,
 *      the IP (audit_logs.ip_address) and the device (User-Agent);
 *    - sends the customer message ONCE, after the commit, with exactly the
 *      calls the desk made before (Notify::refundProcessed /
 *      Notify::refundDenied) - no new channel, no new template.
 *
 *  The refundable cap is the money actually received on the booking:
 *  SUM(verified payments) + bank-signed ICICI money the booking could not
 *  take (a production 'icici_paid' payment not verified, a production
 *  pay_intents row paid with last_code HELD) - minus what was already
 *  approved / paid. Never bookings.total_amount: a per-seat cancel lowers
 *  the total while the money paid for that seat is still owed back.
 *
 *  bookings.refund_* stays the summary every report reads (pending /
 *  processed / denied); the `refunds` table (database/upgrade-2026-12-14-
 *  p1-refunds.sql) is the trail. Before that migration has run, approve /
 *  deny / reopen / record still work on bookings alone; "paid with a UTR"
 *  needs the table and says so.
 * =====================================================================
 */
declare(strict_types=1);

if (!defined('SHG_APP')) {
    http_response_code(403);
    exit('Forbidden');
}

final class RefundDesk
{
    /** method => label (Nepali first + English). 'gateway' = refunded from the ICICI dashboard by the owner. */
    public const METHODS = [
        'cash'    => 'नगद · Cash',
        'upi'     => 'UPI',
        'bank'    => 'बैंक · Bank transfer',
        'gateway' => 'गेटवे · Gateway (ICICI dashboard)',
        'esewa'   => 'eSewa',
    ];

    /** Methods whose refund needs the transfer's UTR / transaction id. */
    public const UTR_METHODS = ['upi', 'bank', 'gateway', 'esewa'];

    /** pr1 (31 Dec 2026): refunds.kind - a normal refund, or extra money given back on a ticket that stays valid. */
    public const OVER = 'over';

    private static ?bool $ready = null;
    private static ?bool $kinds = null;

    private function __construct() {}

    /** Has database/upgrade-2026-12-14-p1-refunds.sql run? */
    public static function ready(): bool
    {
        if (self::$ready === null) {
            try {
                self::$ready = Database::exists(
                    "SELECT 1 FROM information_schema.tables WHERE table_schema = DATABASE() AND table_name = 'refunds'"
                );
            } catch (Throwable $e) {
                self::$ready = false;
            }
        }
        return self::$ready;
    }

    /** Forget the cached ready() answer (tests run the migration mid-process). */
    public static function resetCache(): void
    {
        self::$ready = null;
        self::$kinds = null;
    }

    /** Has database/upgrade-2026-12-31-pr1-part-refund.sql run? */
    public static function kindReady(): bool
    {
        if (self::$kinds === null) {
            try {
                self::$kinds = self::ready() && Database::exists(
                    "SELECT 1 FROM information_schema.columns WHERE table_schema = DATABASE() AND table_name = 'refunds' AND column_name = 'kind'"
                );
            } catch (Throwable $e) {
                self::$kinds = false;
            }
        }
        return self::$kinds;
    }

    /** SQL: only the refunds of a cancellation (a give-back is never "the approved refund" of the desk). */
    private static function notOver(): string
    {
        return self::kindReady() ? " AND kind <> '" . self::OVER . "'" : '';
    }

    /** SQL: what already went back on booking $b (approved or paid, every kind). */
    public static function backSql(string $b = 'b'): string
    {
        return self::ready()
            ? "COALESCE((SELECT SUM(rfb.amount) FROM refunds rfb WHERE rfb.booking_id = {$b}.id AND rfb.status IN ('approved','paid')), 0)"
            : '0';
    }

    /**
     * A UTR as stored: upper case, spaces removed. '' when it is not 6-30 letters / digits.
     */
    public static function normaliseUtr(string $utr): string
    {
        $u = strtoupper((string) preg_replace('/\s+/u', '', $utr));
        return preg_match('/^[A-Z0-9]{6,30}$/', $u) === 1 ? $u : '';
    }

    /* =================================================================
     *  The cap
     * ================================================================= */

    /**
     * Money received on each booking, and what is already refunded.
     *
     * @param int[] $bookingIds
     * @return array<int, array{verified: float, held: float, refunded: float, cap: float}>
     */
    public static function capMany(array $bookingIds): array
    {
        $ids = array_values(array_unique(array_filter(array_map('intval', $bookingIds), static fn(int $i): bool => $i > 0)));
        $out = [];
        foreach ($ids as $id) {
            $out[$id] = ['verified' => 0.0, 'held' => 0.0, 'refunded' => 0.0, 'cap' => 0.0];
        }
        if ($ids === []) {
            return $out;
        }
        $in = implode(',', $ids);   // integers only (intval above)

        foreach (Database::fetchAll(
            "SELECT booking_id,
                    COALESCE(SUM(CASE WHEN status = 'verified' THEN amount ELSE 0 END), 0) AS verified,
                    COALESCE(SUM(CASE WHEN status IN ('pending','rejected') AND method = 'bank'
                                       AND match_hint = 'icici_paid' AND utr_number LIKE 'ICICI-%'
                                      THEN amount ELSE 0 END), 0) AS held
               FROM payments WHERE booking_id IN ($in) GROUP BY booking_id"
        ) as $r) {
            $out[(int) $r['booking_id']]['verified'] = round((float) $r['verified'], 2);
            $out[(int) $r['booking_id']]['held']     = round((float) $r['held'], 2);
        }

        try {
            foreach (Database::fetchAll(
                "SELECT booking_id, COALESCE(SUM(amount), 0) AS held
                   FROM pay_intents
                  WHERE booking_id IN ($in) AND state = 'paid' AND last_code = 'HELD' AND env = 'production'
                  GROUP BY booking_id"
            ) as $r) {
                $out[(int) $r['booking_id']]['held'] = round($out[(int) $r['booking_id']]['held'] + (float) $r['held'], 2);
            }
        } catch (Throwable $e) {
            // pay_intents not there yet (pg1 migration) - nothing held there
        }

        if (self::ready()) {
            foreach (Database::fetchAll(
                "SELECT booking_id, COALESCE(SUM(amount), 0) AS done
                   FROM refunds WHERE booking_id IN ($in) AND status IN ('approved','paid') GROUP BY booking_id"
            ) as $r) {
                $out[(int) $r['booking_id']]['refunded'] = round((float) $r['done'], 2);
            }
        }

        foreach ($out as $id => $c) {
            $out[$id]['cap'] = max(0.0, round($c['verified'] + $c['held'] - $c['refunded'], 2));
        }
        return $out;
    }

    /** @return array{verified: float, held: float, refunded: float, cap: float} */
    public static function capFor(int $bookingId): array
    {
        return self::capMany([$bookingId])[$bookingId] ?? ['verified' => 0.0, 'held' => 0.0, 'refunded' => 0.0, 'cap' => 0.0];
    }

    /* =================================================================
     *  Decisions
     * ================================================================= */

    /**
     * Approve the refund on a pending booking. With $method (+ $utr) the money is recorded as paid in
     * the same click. Returns ['done' => true|false (false = already done by another click), 'message', 'refundId'].
     */
    public static function approve(int $bookingId, float $amount, string $note, int $adminId, string $method = '', string $utr = ''): array
    {
        $amount = round($amount, 2);
        $note   = self::cleanText($note);
        if ($amount <= 0) {
            throw new RuntimeException('रकम लेख्नुहोस् · Enter the refund amount before approving.');
        }
        [$method, $utr] = self::checkPayment($method, $utr, true);
        if ($method !== '' && !self::ready()) {
            throw new RuntimeException('Run database/upgrade-2026-12-14-p1-refunds.sql first - a paid refund needs the refunds table.');
        }

        $res = self::guard(static function () use ($bookingId, $amount, $note, $adminId, $method, $utr): array {
            $b = self::lockBooking($bookingId);
            $st = (string) $b['refund_status'];
            if ($st === 'processed') {
                return self::already($b, 'Refund for ' . $b['pnr'] . ' was already approved - nothing more to do.');
            }
            if ($st === 'denied') {
                throw new RuntimeException('Refund for ' . $b['pnr'] . ' was declined - re-open it first.');
            }
            if ($st !== 'pending') {
                throw new RuntimeException('Booking ' . $b['pnr'] . ' has no refund to settle.');
            }

            $cap = self::capFor((int) $b['id']);
            if ($amount > $cap['cap'] + 0.004) {
                throw new RuntimeException('फिर्ता रकम प्राप्त रकमभन्दा बढी हुन सक्दैन · A refund cannot be more than the '
                    . inr($cap['cap']) . ' actually received on ' . $b['pnr'] . '.');
            }
            if ($method !== '') {
                self::assertUtrFree($method, $utr, 0);
            }

            $set    = 'refund_amount = :a, refund_status = \'processed\'';
            $params = ['a' => $amount, 'i' => (int) $b['id']];
            if ($method !== '') {
                $set .= ', refund_ref = :r';
                $params['r'] = self::refText($method, $utr);
            }
            $n = Database::run("UPDATE bookings SET $set WHERE id = :i AND refund_status = 'pending'", $params);
            if ($n !== 1) {
                return self::already($b, 'Refund for ' . $b['pnr'] . ' was already approved - nothing more to do.');
            }

            $refundId = 0;
            $now      = date('Y-m-d H:i:s');
            if (self::ready()) {
                $refundId = (int) Database::insert('refunds', [
                    'booking_id'  => (int) $b['id'],
                    'payment_id'  => self::paymentIdFor((int) $b['id']),
                    'amount'      => $amount,
                    'method'      => $method !== '' ? $method : null,
                    'utr'         => $method !== '' && $utr !== '' ? $utr : null,
                    'status'      => $method !== '' ? 'paid' : 'approved',
                    'approved_by' => $adminId > 0 ? $adminId : null,
                    'approved_at' => $now,
                    'paid_by'     => $method !== '' && $adminId > 0 ? $adminId : null,
                    'paid_at'     => $method !== '' ? $now : null,
                    'note'        => $note !== '' ? $note : null,
                ]);
            }

            $before = self::summary($b);
            $after  = ['refund_status' => 'processed', 'refund_amount' => $amount,
                       'refund_ref' => $method !== '' ? self::refText($method, $utr) : ($b['refund_ref'] ?? null),
                       'refund_id' => $refundId, 'stage' => $method !== '' ? 'paid' : 'approved',
                       'method' => $method !== '' ? $method : null, 'utr' => $utr !== '' ? $utr : null,
                       'cap' => $cap['cap']] + self::device();
            Logger::audit('refund.approve', 'booking', (string) $b['pnr'], $before, $after, $note !== '' ? $note : 'refund approved');

            return ['done' => true, 'booking' => $b, 'refundId' => $refundId, 'amount' => $amount,
                    'ref' => $method !== '' ? $utr : '',
                    'message' => 'Refund of ' . inr($amount) . ' ' . ($method !== '' ? 'approved and recorded as paid' : 'approved')
                                 . ' for ' . $b['pnr'] . ' - the customer has been notified.'];
        });

        if ($res['done']) {
            self::notifyProcessed($res['booking'], (float) $res['amount'], (string) $res['ref']);
        }
        return self::publicResult($res);
    }

    /**
     * The approved money went back: method + (for UPI / bank / gateway / eSewa) its UTR.
     */
    public static function markPaid(int $bookingId, string $method, string $utr, string $note, int $adminId): array
    {
        $note = self::cleanText($note);
        [$method, $utr] = self::checkPayment($method, $utr, false);
        if (!self::ready()) {
            throw new RuntimeException('Run database/upgrade-2026-12-14-p1-refunds.sql first - a paid refund needs the refunds table.');
        }

        $res = self::guard(static function () use ($bookingId, $method, $utr, $note, $adminId): array {
            $b = self::lockBooking($bookingId);
            if ((string) $b['refund_status'] !== 'processed') {
                throw new RuntimeException('Refund for ' . $b['pnr'] . ' is not approved yet - approve it first.');
            }
            $r = Database::fetchForUpdate(
                "SELECT * FROM refunds WHERE booking_id = :b AND status IN ('approved','paid')" . self::notOver() . ' ORDER BY id DESC LIMIT 1',
                ['b' => (int) $b['id']]
            )[0] ?? null;
            if ($r === null) {
                throw new RuntimeException('No approved refund is on record for ' . $b['pnr'] . ' (approved before 14 Dec 2026) - nothing to mark.');
            }
            if ((string) $r['status'] === 'paid') {
                return self::already($b, 'Refund for ' . $b['pnr'] . ' was already marked paid - nothing more to do.');
            }
            self::assertUtrFree($method, $utr, (int) $r['id']);

            $n = Database::run(
                "UPDATE refunds SET status = 'paid', method = :m, utr = :u, paid_by = :by, paid_at = NOW(),
                        note = COALESCE(:n, note)
                  WHERE id = :i AND status = 'approved'",
                ['m' => $method, 'u' => $utr !== '' ? $utr : null, 'by' => $adminId > 0 ? $adminId : null,
                 'n' => $note !== '' ? $note : null, 'i' => (int) $r['id']]
            );
            if ($n !== 1) {
                return self::already($b, 'Refund for ' . $b['pnr'] . ' was already marked paid - nothing more to do.');
            }
            $ref = self::refText($method, $utr);
            Database::run('UPDATE bookings SET refund_ref = :r WHERE id = :i', ['r' => $ref, 'i' => (int) $b['id']]);

            Logger::audit('refund.paid', 'booking', (string) $b['pnr'],
                self::summary($b) + ['refund_id' => (int) $r['id'], 'stage' => 'approved', 'method' => $r['method'], 'utr' => $r['utr']],
                ['refund_status' => 'processed', 'refund_amount' => (float) $r['amount'], 'refund_ref' => $ref,
                 'refund_id' => (int) $r['id'], 'stage' => 'paid', 'method' => $method, 'utr' => $utr !== '' ? $utr : null] + self::device(),
                $note !== '' ? $note : 'refund paid');

            return ['done' => true, 'booking' => $b, 'refundId' => (int) $r['id'], 'amount' => (float) $r['amount'], 'ref' => $utr,
                    'message' => 'Refund of ' . inr((float) $r['amount']) . ' for ' . $b['pnr'] . ' recorded as paid ('
                                 . (self::METHODS[$method] ?? $method) . ($utr !== '' ? ' · ' . $utr : '') . ') - the customer has been notified.'];
        });

        if ($res['done']) {
            self::notifyProcessed($res['booking'], (float) $res['amount'], (string) $res['ref']);
        }
        return self::publicResult($res);
    }

    /** Decline a pending refund. The reason is required - the customer is told it. */
    public static function deny(int $bookingId, string $reason, int $adminId): array
    {
        $reason = self::cleanText($reason);
        if (mb_strlen($reason) < 3) {
            throw new RuntimeException('कारण लेख्नुहोस् · Give a reason before declining - the customer is told what it is.');
        }

        $res = self::guard(static function () use ($bookingId, $reason, $adminId): array {
            $b  = self::lockBooking($bookingId);
            $st = (string) $b['refund_status'];
            if ($st === 'denied') {
                return self::already($b, 'Refund for ' . $b['pnr'] . ' was already declined - nothing more to do.');
            }
            if ($st !== 'pending') {
                throw new RuntimeException('Booking ' . $b['pnr'] . ' has no pending refund to decline.');
            }
            $n = Database::run("UPDATE bookings SET refund_status = 'denied' WHERE id = :i AND refund_status = 'pending'", ['i' => (int) $b['id']]);
            if ($n !== 1) {
                return self::already($b, 'Refund for ' . $b['pnr'] . ' was already declined - nothing more to do.');
            }
            $refundId = 0;
            if (self::ready()) {
                $refundId = (int) Database::insert('refunds', [
                    'booking_id'  => (int) $b['id'],
                    'amount'      => round((float) $b['refund_amount'], 2),
                    'status'      => 'denied',
                    'approved_by' => $adminId > 0 ? $adminId : null,
                    'approved_at' => date('Y-m-d H:i:s'),
                    'note'        => $reason,
                ]);
            }
            Logger::audit('refund.deny', 'booking', (string) $b['pnr'], self::summary($b),
                ['refund_status' => 'denied', 'refund_amount' => (float) $b['refund_amount'], 'refund_ref' => $b['refund_ref'] ?? null,
                 'refund_id' => $refundId, 'reason' => $reason] + self::device(),
                $reason, $reason);

            return ['done' => true, 'booking' => $b, 'refundId' => $refundId, 'reason' => $reason,
                    'message' => 'Refund for ' . $b['pnr'] . ' declined - the customer has been told why.'];
        });

        if ($res['done']) {
            try { Notify::refundDenied($res['booking'], (string) $res['reason']); }
            catch (Throwable $e) { Logger::error('refund notify failed', ['e' => $e->getMessage()], 'notify'); }
        }
        return self::publicResult($res);
    }

    /** Put a declined refund back in the queue. */
    public static function reopen(int $bookingId, string $note, int $adminId): array
    {
        $note = self::cleanText($note);
        $res = self::guard(static function () use ($bookingId, $note): array {
            $b  = self::lockBooking($bookingId);
            $st = (string) $b['refund_status'];
            if ($st === 'pending') {
                return self::already($b, 'Refund for ' . $b['pnr'] . ' is already back in the queue.');
            }
            if ($st !== 'denied') {
                throw new RuntimeException('Only a declined refund can be re-opened (' . $b['pnr'] . ' is ' . $st . ').');
            }
            $n = Database::run("UPDATE bookings SET refund_status = 'pending' WHERE id = :i AND refund_status = 'denied'", ['i' => (int) $b['id']]);
            if ($n !== 1) {
                return self::already($b, 'Refund for ' . $b['pnr'] . ' is already back in the queue.');
            }
            Logger::audit('refund.reopen', 'booking', (string) $b['pnr'], self::summary($b),
                ['refund_status' => 'pending', 'refund_amount' => (float) $b['refund_amount'], 'refund_ref' => $b['refund_ref'] ?? null] + self::device(),
                $note !== '' ? $note : 'Re-opened for review');
            return ['done' => true, 'booking' => $b, 'message' => 'Refund for ' . $b['pnr'] . ' put back in the queue.'];
        });
        return self::publicResult($res);
    }

    /**
     * "Record refund" from the Held money list: money the system knows was received on a booking that
     * has no refund on it goes on the desk as pending (amount unchanged - the owner types it at approve).
     */
    public static function record(int $bookingId, string $note, int $adminId): array
    {
        $note = self::cleanText($note);
        if (mb_strlen($note) < 3) {
            throw new RuntimeException('कारण लेख्नुहोस् · Write why this money goes on the refund desk.');
        }
        $res = self::guard(static function () use ($bookingId, $note): array {
            $b  = self::lockBooking($bookingId);
            $st = (string) $b['refund_status'];
            if ($st === 'pending') {
                return self::already($b, 'Booking ' . $b['pnr'] . ' is already on the refund desk.');
            }
            if ($st !== 'none') {
                throw new RuntimeException('Booking ' . $b['pnr'] . ' already has a refund (' . $st . ') - use that row.');
            }
            $cap = self::capFor((int) $b['id']);
            if ($cap['cap'] <= 0) {
                throw new RuntimeException('No received money is on record for ' . $b['pnr'] . ' - nothing to refund.');
            }
            $n = Database::run("UPDATE bookings SET refund_status = 'pending' WHERE id = :i AND refund_status = 'none'", ['i' => (int) $b['id']]);
            if ($n !== 1) {
                return self::already($b, 'Booking ' . $b['pnr'] . ' is already on the refund desk.');
            }
            Logger::audit('refund.record', 'booking', (string) $b['pnr'], self::summary($b) + ['status' => (string) $b['status']],
                ['refund_status' => 'pending', 'refund_amount' => (float) $b['refund_amount'], 'refund_ref' => $b['refund_ref'] ?? null,
                 'received' => $cap['verified'], 'held' => $cap['held'], 'cap' => $cap['cap']] + self::device(),
                $note, $note);
            return ['done' => true, 'booking' => $b, 'message' => 'Booking ' . $b['pnr'] . ' is now on the refund desk (Awaiting decision) - type the amount there.'];
        });
        return self::publicResult($res);
    }

    /* =================================================================
     *  Extra money given back on a ticket that stays valid (pr1, 31 Dec 2026)
     * ================================================================= */

    /**
     * What this live ticket has received above its price and not yet given back.
     *
     * @param array<string, mixed> $b a bookings row
     */
    public static function overFor(array $b): float
    {
        if (!in_array((string) ($b['status'] ?? ''), ['confirmed', 'completed'], true)) {
            return 0.0;
        }
        $c = self::capFor((int) ($b['id'] ?? 0));
        return max(0.0, round($c['verified'] - $c['refunded'] - (float) ($b['total_amount'] ?? 0), 2));
    }

    /** @return array<int, array<string, mixed>> the give-backs of one ticket, newest first (undone ones too) */
    public static function givenBack(int $bookingId): array
    {
        return self::kindReady() ? Database::fetchAll(
            "SELECT r.*, COALESCE(NULLIF(a.full_name, ''), a.username) AS by_name
               FROM refunds r LEFT JOIN admins a ON a.id = r.paid_by
              WHERE r.booking_id = :b AND r.kind = '" . self::OVER . "' ORDER BY r.id DESC",
            ['b' => $bookingId]
        ) : [];
    }

    /**
     * Record that extra money WAS given back. The ticket, its seat, its price, the payment and the commission do
     * not move, and bookings.refund_* stays free for a later cancellation. Never more than the extra. No message
     * goes to the passenger: the money was handed over, there is nothing to wait for.
     */
    public static function giveBack(int $bookingId, float $amount, string $method, string $utr, string $note, int $adminId): array
    {
        $amount = round($amount, 2);
        $note   = self::cleanText($note);
        if ($amount <= 0) {
            throw new RuntimeException('रकम लेख्नुहोस् · Type how much was given back.');
        }
        if (mb_strlen($note) < 3) {
            throw new RuntimeException('कारण लेख्नुहोस् · Write why the money was given back.');
        }
        [$method, $utr] = self::checkPayment($method, $utr, false);
        if (!self::kindReady()) {
            throw new RuntimeException('Run database/upgrade-2026-12-31-pr1-part-refund.sql first.');
        }

        return self::publicResult(self::guard(static function () use ($bookingId, $amount, $method, $utr, $note, $adminId): array {
            $b = self::lockBooking($bookingId);
            if (!in_array((string) $b['status'], ['confirmed', 'completed'], true)) {
                throw new RuntimeException('Only for a ticket that is still valid. A cancelled one is settled on the Refund desk.');
            }
            if ((string) $b['refund_status'] === 'pending') {
                throw new RuntimeException('यो टिकटको फिर्ता Refund desk मा छ · ' . $b['pnr'] . ' has a refund waiting on the Refund desk - settle that one there first.');
            }
            // the same click twice (double tap, page sent again)
            if (Database::exists(
                "SELECT 1 FROM refunds WHERE booking_id = :b AND kind = '" . self::OVER . "' AND status = 'paid' AND amount = :a
                    AND method = :m AND COALESCE(utr, '') = :u AND paid_at >= NOW() - INTERVAL 2 MINUTE LIMIT 1",
                ['b' => $bookingId, 'a' => $amount, 'm' => $method, 'u' => $utr]
            )) {
                return self::already($b, inr($amount) . ' on ' . $b['pnr'] . ' was recorded just now - not written twice.');
            }
            $over = self::overFor($b);
            if ($over <= 0) {
                throw new RuntimeException('फिर्ता दिनुपर्ने बढी रकम छैन · ' . $b['pnr'] . ' has no extra money to give back.');
            }
            if ($amount > $over + 0.004) {
                throw new RuntimeException('बढी रकम ' . inr($over) . ' मात्र हो · Only ' . inr($over) . ' extra was received on ' . $b['pnr'] . '.');
            }
            self::assertUtrFree($method, $utr, 0);
            $now = date('Y-m-d H:i:s');
            $by  = $adminId > 0 ? $adminId : null;
            $id  = (int) Database::insert('refunds', [
                'booking_id' => $bookingId, 'payment_id' => self::paymentIdFor($bookingId), 'kind' => self::OVER,
                'amount' => $amount, 'method' => $method, 'utr' => $utr !== '' ? $utr : null, 'status' => 'paid',
                'approved_by' => $by, 'approved_at' => $now, 'paid_by' => $by, 'paid_at' => $now, 'note' => $note,
            ]);
            Database::update('bookings', ['updated_at' => $now], 'id = :id', ['id' => $bookingId]);   // open screens refresh
            Logger::audit('refund.give_back', 'booking', (string) $b['pnr'], ['extra' => $over],
                ['extra' => round($over - $amount, 2), 'given_back' => $amount, 'method' => $method, 'utr' => $utr !== '' ? $utr : null,
                 'refund_id' => $id, 'total_amount' => (float) $b['total_amount']] + self::device(), $note, $note);
            return ['done' => true, 'booking' => $b, 'refundId' => $id,
                    'message' => inr($amount) . ' फिर्ता दिएको राखियो · recorded as given back on ' . $b['pnr'] . '. The ticket stays valid.'];
        }));
    }

    /** A give-back typed by mistake: the row stays, marked undone, and its amount is owed again. */
    public static function undoGiveBack(int $bookingId, int $refundId, string $reason, int $adminId): array
    {
        $reason = self::cleanText($reason);
        if (mb_strlen($reason) < 3) {
            throw new RuntimeException('कारण लेख्नुहोस् · Write why this is undone.');
        }
        if (!self::kindReady()) {
            throw new RuntimeException('Run database/upgrade-2026-12-31-pr1-part-refund.sql first.');
        }
        return self::publicResult(self::guard(static function () use ($bookingId, $refundId, $reason): array {
            $b = self::lockBooking($bookingId);
            $r = Database::fetchForUpdate("SELECT * FROM refunds WHERE id = :i AND booking_id = :b AND kind = '" . self::OVER . "'",
                ['i' => $refundId, 'b' => $bookingId])[0] ?? null;
            if ($r === null) {
                throw new RuntimeException('That record is not on this ticket.');
            }
            if ((string) $r['status'] !== 'paid') {
                return self::already($b, 'Already undone - nothing more to do.');
            }
            // the UTR is freed so the right amount can be typed again; the audit keeps it
            Database::update('refunds', ['status' => 'failed', 'utr' => null,
                'note' => mb_substr('हटाइयो · undone: ' . $reason . ' | ' . (string) $r['note'], 0, 255)], 'id = :i', ['i' => $refundId]);
            Database::update('bookings', ['updated_at' => date('Y-m-d H:i:s')], 'id = :id', ['id' => $bookingId]);
            Logger::audit('refund.give_back_undo', 'booking', (string) $b['pnr'],
                ['refund_id' => $refundId, 'given_back' => (float) $r['amount'], 'method' => $r['method'], 'utr' => $r['utr'], 'note' => $r['note']],
                ['given_back' => 0] + self::device(), $reason, $reason);
            return ['done' => true, 'booking' => $b, 'refundId' => $refundId,
                    'message' => inr((float) $r['amount']) . ' को रेकर्ड हटाइयो · undone on ' . $b['pnr'] . '.'];
        }));
    }

    /* =================================================================
     *  Held money (P4-4) - read only
     * ================================================================= */

    /**
     * Money the system knows was paid but no ticket keeps: lists only, nothing is changed.
     *
     * @return array{intents: array<int, array<string, mixed>>, icici: array<int, array<string, mixed>>, forced: array<int, array<string, mixed>>}
     */
    public static function heldMoney(int $limit = 200): array
    {
        $limit = max(1, min(500, $limit));
        $out   = ['intents' => [], 'icici' => [], 'forced' => []];
        try {
            $out['intents'] = Database::fetchAll(
                "SELECT pi.id, pi.booking_id, pi.ref, pi.kind, pi.amount, pi.currency, pi.env, pi.updated_at, pi.created_at,
                        b.pnr, b.status AS booking_status, b.refund_status, b.refund_amount
                   FROM pay_intents pi
                   LEFT JOIN bookings b ON b.id = pi.booking_id
                  WHERE pi.state = 'paid' AND pi.last_code = 'HELD'
                  ORDER BY pi.id DESC LIMIT $limit"
            );
        } catch (Throwable $e) {
            $out['intents'] = [];
        }
        try {
            $out['icici'] = Database::fetchAll(
                "SELECT p.id, p.booking_id, p.amount, p.utr_number, p.status AS payment_status, p.match_note, p.created_at,
                        b.pnr, b.status AS booking_status, b.refund_status, b.refund_amount
                   FROM payments p
                   JOIN bookings b ON b.id = p.booking_id
                  WHERE p.match_hint = 'icici_paid' AND b.status IN ('rejected','cancelled')
                  ORDER BY p.id DESC LIMIT $limit"
            );
        } catch (Throwable $e) {
            $out['icici'] = [];
        }
        try {
            $out['forced'] = Database::fetchAll(
                "SELECT b.id AS booking_id, b.pnr, b.status AS booking_status, b.refund_status, b.refund_amount,
                        b.cancelled_at, b.cancel_reason, SUM(p.amount) AS paid, COUNT(p.id) AS payments
                   FROM bookings b
                   JOIN payments p ON p.booking_id = b.id AND p.status = 'verified'
                  WHERE b.status = 'cancelled'
                    AND EXISTS (SELECT 1 FROM audit_logs a WHERE a.action = 'booking.force_cancel' AND a.entity_id = b.pnr)
                  GROUP BY b.id
                 HAVING COALESCE(b.refund_status, 'none') NOT IN ('pending', 'processed')
                        OR (b.refund_status = 'processed' AND SUM(p.amount) > COALESCE(b.refund_amount, 0) + 0.01)   -- tix1: a kept refund has its own row; the money still held stays listed
                  ORDER BY b.cancelled_at DESC, b.id DESC LIMIT $limit"
            );
        } catch (Throwable $e) {
            $out['forced'] = [];
        }
        return $out;
    }

    /**
     * The refund trail rows for these bookings, newest first per booking.
     *
     * @param int[] $bookingIds
     * @return array<int, array<string, mixed>> booking_id => latest refunds row
     */
    public static function latestFor(array $bookingIds): array
    {
        $ids = array_values(array_unique(array_filter(array_map('intval', $bookingIds), static fn(int $i): bool => $i > 0)));
        if ($ids === [] || !self::ready()) {
            return [];
        }
        $out = [];
        foreach (Database::fetchAll(
            'SELECT * FROM refunds WHERE booking_id IN (' . implode(',', $ids) . ')' . self::notOver() . ' ORDER BY id DESC'
        ) as $r) {
            $out[(int) $r['booking_id']] ??= $r;
        }
        return $out;
    }

    /* =================================================================
     *  Internals
     * ================================================================= */

    /** @return array{0: string, 1: string} [method, utr]; method '' allowed only when $optional */
    private static function checkPayment(string $method, string $utr, bool $optional): array
    {
        $method = strtolower(trim($method));
        if ($method === '') {
            if ($optional) {
                return ['', ''];
            }
            throw new RuntimeException('भुक्तानी माध्यम छान्नुहोस् · Choose how the money was paid back.');
        }
        if (!isset(self::METHODS[$method])) {
            throw new RuntimeException('Unknown refund method.');
        }
        $raw = trim($utr);
        if (in_array($method, self::UTR_METHODS, true)) {
            $norm = self::normaliseUtr($raw);
            if ($norm === '') {
                throw new RuntimeException('UTR लेख्नुहोस् · A ' . (self::METHODS[$method]) . ' refund needs its UTR / transaction id: 6-30 letters or digits.');
            }
            return [$method, $norm];
        }
        // cash: a receipt number is optional; when given it is kept the same way
        $norm = $raw !== '' ? self::normaliseUtr($raw) : '';
        if ($raw !== '' && $norm === '') {
            throw new RuntimeException('The receipt number must be 6-30 letters or digits (or leave it empty for cash).');
        }
        return [$method, $norm];
    }

    private static function assertUtrFree(string $method, string $utr, int $exceptId): void
    {
        if ($utr === '' || !self::ready()) {
            return;
        }
        $other = Database::fetch(
            'SELECT r.id, b.pnr FROM refunds r LEFT JOIN bookings b ON b.id = r.booking_id
              WHERE r.method = :m AND r.utr = :u AND r.id <> :x LIMIT 1',
            ['m' => $method, 'u' => $utr, 'x' => $exceptId]
        );
        if ($other !== null) {
            throw new RuntimeException('यो UTR पहिल्यै प्रयोग भइसक्यो · UTR ' . $utr . ' is already on the refund for '
                . ($other['pnr'] ?? ('#' . $other['id'])) . ' - one transfer cannot settle two refunds.');
        }
    }

    /** @return array<string, mixed> */
    private static function lockBooking(int $bookingId): array
    {
        $b = Database::fetchForUpdate('SELECT * FROM bookings WHERE id = :i', ['i' => $bookingId])[0] ?? null;
        if ($b === null) {
            throw new RuntimeException('That booking no longer exists.');
        }
        return $b;
    }

    /**
     * Run one decision in a transaction; a duplicate UTR racing past assertUtrFree hits the UNIQUE key
     * and comes back as the same plain message.
     */
    private static function guard(callable $fn): array
    {
        try {
            return Database::transaction($fn);
        } catch (PDOException $e) {
            if ((string) $e->getCode() === '23000' && str_contains($e->getMessage(), 'uq_refunds_method_utr')) {
                throw new RuntimeException('यो UTR पहिल्यै प्रयोग भइसक्यो · This UTR is already on another refund - one transfer cannot settle two refunds.');
            }
            throw $e;
        }
    }

    /** @param array<string, mixed> $b */
    private static function already(array $b, string $message): array
    {
        return ['done' => false, 'booking' => $b, 'message' => $message];
    }

    /** @return array{done: bool, already: bool, message: string, refundId: int, pnr: string} */
    private static function publicResult(array $res): array
    {
        return [
            'done'     => (bool) $res['done'],
            'already'  => !$res['done'],
            'message'  => (string) $res['message'],
            'refundId' => (int) ($res['refundId'] ?? 0),
            'pnr'      => (string) ($res['booking']['pnr'] ?? ''),
        ];
    }

    /** @param array<string, mixed> $b */
    private static function summary(array $b): array
    {
        return [
            'refund_status' => (string) $b['refund_status'],
            'refund_amount' => round((float) $b['refund_amount'], 2),
            'refund_ref'    => $b['refund_ref'] ?? null,
        ];
    }

    /** who clicked from where: the IP (also in audit_logs.ip_address) and the device. */
    private static function device(): array
    {
        $ua = trim((string) preg_replace('/[\x00-\x1F\x7F]+/', ' ', (string) ($_SERVER['HTTP_USER_AGENT'] ?? '')));
        return ['ip' => Security::clientIp(), 'device' => $ua !== '' ? mb_strcut($ua, 0, 180, 'UTF-8') : null];
    }

    private static function refText(string $method, string $utr): string
    {
        return substr($utr !== '' ? $method . ' ' . $utr : $method, 0, 80);
    }

    private static function cleanText(string $s): string
    {
        return trim((string) Security::clean($s, 255));
    }

    /** The payment the refund goes back against: the latest verified one, else none. */
    private static function paymentIdFor(int $bookingId): ?int
    {
        $id = (int) Database::scalar(
            "SELECT id FROM payments WHERE booking_id = :b AND status = 'verified' ORDER BY id DESC LIMIT 1",
            ['b' => $bookingId], 0
        );
        return $id > 0 ? $id : null;
    }

    /** @param array<string, mixed> $booking */
    private static function notifyProcessed(array $booking, float $amount, string $ref): void
    {
        try { Notify::refundProcessed($booking, $amount, $ref); }
        catch (Throwable $e) { Logger::error('refund notify failed', ['e' => $e->getMessage()], 'notify'); }
    }
}
