<?php
/**
 * =====================================================================
 *  AdvancePay — part payment that holds the seat (adv1, owner 19-20 Dec 2026)
 *
 *  Owner: "100 + advance payment bala seat reserved hune system ... 2200 ko
 *  ticket kate tara maile 100 matra afaile yeti 100 lekhera tetti pay garna
 *  milne". Owner's answers: the balance is paid online before departure OR
 *  in cash/UPI at boarding (both); the advance is NOT refundable; India (₹)
 *  only for now — Nepal keeps the full Fonepay QR.
 *
 *  HOW IT RIDES ON WHAT EXISTS (one money row at a time, never two open):
 *
 *   1. Sale. An online India booking may carry bookings.advance_amount
 *      (₹advance_pay_min .. fare − 1). It is created PENDING exactly like
 *      a UPI booking, with ONE payments row whose amount is the ADVANCE.
 *      The pay page / QR asks for that amount (PaymentAdapters::due).
 *   2. Proof. The passenger sends the UTR as for any UPI booking; the seat
 *      waits for the office (BookingService::holdForAdminReview).
 *   3. Office verifies (BookingService::confirm). The advance row becomes
 *      'verified' and, in the same transaction, openBalance() turns the
 *      booking into a pay-at-boarding one: is_cod = 1 and a NEW row
 *      (method cod, cod_pending) for total − verified. From here it is an
 *      ordinary COD ticket: cash at boarding (settleCod, chalani tick) or
 *      online before boarding (CodPayClaim on that newest row).
 *
 *  Nothing here confirms anything by itself and nothing moves money: the
 *  office still verifies every rupee (house rule). Switch advance_pay_on
 *  (default OFF). Every write is audited.
 * =====================================================================
 */

declare(strict_types=1);

if (!defined('SHG_APP')) {
    http_response_code(403);
    exit('Forbidden');
}

final class AdvancePay
{
    /** The words printed wherever an advance is shown (owner: "अग्रिम फिर्ता हुँदैन"). */
    public const NO_REFUND = 'अग्रिम रकम फिर्ता हुँदैन · Advance is non-refundable';

    private static ?bool $col = null;

    /** bookings.advance_amount is there (database/upgrade-2026-12-20-adv1.sql ran). */
    public static function ready(): bool
    {
        if (self::$col === null) {
            try {
                self::$col = Database::fetch("SHOW COLUMNS FROM bookings LIKE 'advance_amount'") !== null;
            } catch (Throwable $e) {
                self::$col = false;
            }
        }
        return self::$col;
    }

    /** The switch is on and the column exists. */
    public static function on(): bool
    {
        return self::ready() && Settings::getBool('advance_pay_on', false);
    }

    /** Smallest advance, in rupees (owner: ₹100). */
    public static function min(): int
    {
        return max(1, Settings::getInt('advance_pay_min', 100));
    }

    /**
     * The advance to record for a new sale, or null for an ordinary full-fare
     * sale. Anything at or above the fare is a full payment (null). Below the
     * minimum is refused with a message the passenger can read.
     */
    public static function accept(mixed $asked, float $total): ?float
    {
        if ($asked === null || $asked === '' || $asked === false) {
            return null;
        }
        $a = round((float) preg_replace('/[^0-9.]/', '', (string) $asked), 2);
        if ($a <= 0 || $a >= round($total, 2)) {
            return null;
        }
        if (!self::on()) {
            throw new RuntimeException('Part payment is not open right now — please pay the full fare. / अहिले अग्रिम मात्र तिर्ने सुविधा बन्द छ — पूरा भाडा तिर्नुहोस्।');
        }
        if ($a < self::min()) {
            throw new RuntimeException('Pay at least ₹' . self::min() . ' to hold the seat. / सिट राख्न कम्तीमा ₹' . self::min() . ' तिर्नुहोस्।');
        }
        return floor($a);   // whole rupees: a UPI app and a cashier both count in rupees
    }

    /**
     * app1226 (owner 26 Dec 2026: "staff haru agent harule ticket katna milos easily advance"): the DESK may take a
     * part of the fare now (cash / UPI / eSewa, already in hand) and leave the rest for boarding. Own switch, own
     * minimum: advance_desk_on (default OFF), advance_desk_min (default ₹100). The customer's rules above do not apply.
     */
    public static function deskOn(): bool
    {
        return self::ready() && Settings::getBool('advance_desk_on', false);
    }

    /** Smallest sum a desk may take as an advance, in rupees. */
    public static function deskMin(): int
    {
        return max(1, Settings::getInt('advance_desk_min', 100));
    }

    /**
     * The advance (INR) of a desk sale, or null for an ordinary fully paid sale. $asked = the card's own box;
     * $cashNote = the older "आंशिक · Part paid" choice of the full forms, which until now was a note on a ticket
     * recorded as fully paid (the crew never collected the rest). At or above the fare = fully paid.
     *
     * @param array<string,mixed>|null $cashNote BookingService::cashNoteClean()
     */
    public static function acceptDesk(mixed $asked, ?array $cashNote, float $total): ?float
    {
        $typed = is_scalar($asked) && trim((string) $asked) !== '';
        $a = $typed ? round((float) preg_replace('/[^0-9.]/', '', (string) $asked), 2) : 0.0;
        if (!$typed && ($cashNote['when'] ?? '') === 'partial' && self::deskOn()) {
            $a = round((float) ($cashNote['amount'] ?? 0), 2);
            $typed = $a > 0;
        }
        if (!$typed || $a >= round($total, 2)) {
            return null;
        }
        if (!self::deskOn()) {
            throw new RuntimeException('अग्रिम मात्र लिने सुविधा बन्द छ — पूरा पैसा लिनुहोस् · Part payment at the desk is switched off - take the full fare.');
        }
        if ($a < self::deskMin()) {
            throw new RuntimeException('कम्तीमा ₹' . self::deskMin() . ' अग्रिम लिनुहोस् · Take at least ₹' . self::deskMin() . ' as the advance.');
        }
        return $a;
    }

    /** The desk's cash part of the advance: verified cash that is not the boarding balance (0 for UPI / eSewa / online). */
    public static function deskCash(int $bookingId): float
    {
        return round((float) Database::scalar(
            "SELECT COALESCE(SUM(amount), 0) FROM payments WHERE booking_id = :b AND status = 'verified' AND method = 'cash' AND COALESCE(gateway_payload, '') NOT LIKE '%\"cod_holder\":%'",
            ['b' => $bookingId]
        ), 2);
    }

    /**
     * SQL: verified money of an advance booking that came in ONLINE (0 without an advance). A desk may take the advance
     * in cash, so "everything that is not 'cod'" is no longer online money.
     */
    public static function onlineInSql(string $b = 'b'): string
    {
        return self::ready() ? "IF({$b}.advance_amount > 0, (SELECT COALESCE(SUM(po.amount), 0) FROM payments po WHERE po.booking_id = {$b}.id
                AND po.status = 'verified' AND " . self::onlineSql('po') . "), 0)" : '0';
    }

    /** SQL: this payment is money in the bank, not in a drawer - also a boarding balance settled as 'online' (settleCod). */
    public static function onlineSql(string $p = 'p'): string
    {
        return "NOT ({$p}.method = 'cash' OR ({$p}.method = 'cod' AND COALESCE({$p}.gateway_payload, '') NOT LIKE '%\"cod_holder\":\"online\"%'))";
    }

    /** SQL: the payment's method, with a boarding balance that came in online read as 'upi' (it is stored as 'cod'). */
    public static function methodSql(string $p = 'p'): string
    {
        return "CASE WHEN {$p}.method = 'cod' AND COALESCE({$p}.gateway_payload, '') LIKE '%\"cod_holder\":\"online\"%' THEN 'upi' ELSE {$p}.method END";
    }

    /** SQL: who took a boarding balance ('office' | 'online' | 'agent' | '') - BookingEngine::settleCod writes it on the row. */
    public static function holderSql(string $p = 'p'): string
    {
        $like = static fn(string $h): string => "COALESCE({$p}.gateway_payload, '') LIKE '%\"cod_holder\":\"{$h}\"%'";
        return "CASE WHEN {$like('office')} THEN 'office' WHEN {$like('online')} THEN 'online' WHEN {$like('agent')} THEN 'agent' ELSE '' END";
    }

    /** The advance recorded on a booking row (0 = none). */
    public static function of(array $booking): float
    {
        return round(max(0.0, (float) ($booking['advance_amount'] ?? 0)), 2);
    }

    /** Money the office has verified on this booking (INR). */
    public static function verified(int $bookingId): float
    {
        return round((float) Database::scalar(
            "SELECT COALESCE(SUM(amount), 0) FROM payments WHERE booking_id = :b AND status = 'verified'",
            ['b' => $bookingId]
        ), 2);
    }

    /**
     * What the passenger is asked to pay NOW, given what is verified:
     * a pending advance booking owes only its advance; everything else owes
     * total − verified (the old rule, unchanged for every other booking).
     */
    public static function dueNow(array $booking, float $verified): float
    {
        $adv = self::of($booking);
        if ($adv > 0 && in_array((string) ($booking['status'] ?? ''), ['pending', 'rejected'], true)) {
            return max(0.0, round($adv - $verified, 2));
        }
        return max(0.0, round((float) ($booking['total_amount'] ?? 0) - $verified, 2));
    }

    /**
     * The one sum a pending sale asks for in one go: its advance when one was chosen,
     * else the whole fare. The bank (ICICI) charges exactly this, and a gateway is offered
     * only while dueNow() still equals it (nothing part-paid).
     */
    public static function askNow(array $booking): float
    {
        $adv = self::of($booking);

        return $adv > 0 && in_array((string) ($booking['status'] ?? ''), ['pending', 'rejected'], true)
            ? $adv : round((float) ($booking['total_amount'] ?? 0), 2);
    }

    /**
     * Inside BookingService::confirm()'s transaction, right after the advance
     * row was verified: the rest becomes pay-at-boarding. Idempotent — a
     * second call (or a booking already settled in full) adds nothing.
     *
     * @return float the balance now owed at boarding (0 = nothing added)
     */
    public static function openBalance(array $booking, int $adminId): float
    {
        $bid = (int) $booking['id'];
        if (self::of($booking) <= 0) {
            return 0.0;
        }
        $total   = round((float) $booking['total_amount'], 2);
        $paid    = self::verified($bid);
        $balance = round($total - $paid, 2);
        $open    = Database::exists(
            "SELECT 1 FROM payments WHERE booking_id = :b AND status IN ('pending','cod_pending')",
            ['b' => $bid]
        );
        if ($balance <= 0.009 || $open) {
            return 0.0;
        }
        Database::insert('payments', [
            'booking_id'  => $bid,
            'payment_ref' => generatePaymentRef(),
            'method'      => 'cod',
            'mode'        => 'offline',
            'amount'      => $balance,
            'currency'    => 'INR',
            'payer_phone' => (string) ($booking['contact_phone'] ?? ''),
            'status'      => 'cod_pending',
            'admin_note'  => 'Balance after advance ₹' . number_format($paid, 0) . ' · बाँकी',
        ]);
        Database::update('bookings', ['is_cod' => 1], 'id = :id', ['id' => $bid]);
        Logger::audit('booking.advance_balance', 'booking', (string) $booking['pnr'],
            ['is_cod' => (int) ($booking['is_cod'] ?? 0), 'paid' => $paid],
            ['is_cod' => 1, 'balance_due' => $balance, 'by' => $adminId],
            'Advance verified; the rest is due at boarding or online before departure');
        return $balance;
    }

    /**
     * SQL for "still owed on this booking": total − verified money, for the
     * pay-at-boarding (COD) sums. For every COD booking without an advance
     * nothing is verified yet, so this is exactly the old b.total_amount.
     * Self-contained: needs no include on the caller's side.
     */
    public static function dueSql(string $b = 'b'): string
    {
        $v = 'advv_' . preg_replace('/[^a-z0-9_]/i', '', $b);
        return "({$b}.total_amount - COALESCE((SELECT SUM({$v}.amount) FROM payments {$v} WHERE {$v}.booking_id = {$b}.id AND {$v}.status = 'verified'), 0))";
    }

    /**
     * What the passenger keeps if they cancel: the advance never comes back
     * (owner), anything paid above it follows the normal refund slab.
     */
    public static function refundBase(array $booking, float $verified): float
    {
        $adv = self::of($booking);
        /* review 2: never more than the ticket is still worth (seats already cancelled took their share) */
        return $adv > 0 ? max(0.0, round(min((float) ($booking['total_amount'] ?? $verified), $verified) - $adv, 2)) : $verified;
    }

    /** bk1: what a refund QUOTE is worked out on - the same money cancel() uses: 0 when nothing was received, only what is above the advance on an advance ticket. */
    public static function quoteBase(array $booking): float
    {
        $in = self::verified((int) ($booking['id'] ?? 0));
        return $in <= 0 ? 0.0 : (self::of($booking) > 0 ? self::refundBase($booking, $in) : (float) ($booking['total_amount'] ?? 0));
    }
}
