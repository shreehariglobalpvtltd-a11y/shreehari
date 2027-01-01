<?php
/**
 * includes/deskqr.php - the bank's own QR at the counter (qr1, 1 Jan 2027, owner: "online ho vane ICICI ko naya QR tatkal
 * banos, paisa ayo tha vayepachi aafai settle hos").
 *
 * The POS asks for a fresh ICICI UPI QR for exactly the money of this sale, the bank itself says when it is paid, and only
 * then the ticket is made. Nothing in payment/ is changed: the same Generate QR and Status Check as the customer's pay sheet.
 *
 *   one attempt = one pay_intents row, kind 'desk_qr', no booking yet. Its reference has the no-booking form (SHL..., icici_is_lab_ref),
 *   so the bank's own notice also closes it (icici_apply_result) without looking for a booking.
 *   open -> paid (the bank) -> TAKEN for a moment while the sale runs -> booking_id written, the payment row carries the bank's number.
 *   One paid QR = one ticket. Paid and no ticket: the same passenger's next try uses it; after ten minutes the office is told.
 *   kv_store 'desk_qr' / ref keeps {name, phone, txn, uuid, book}: whose money it is.
 */
declare(strict_types=1);

if (!defined('SHG_APP')) {
    http_response_code(403);
    exit('Forbidden');
}

require_once __DIR__ . '/payintents.php';

final class DeskQr
{
    public const KIND = 'desk_qr';

    private function __construct() {}

    private static function bank(): bool
    {
        static $ok = null;
        if ($ok === null) {
            $ok = is_file(ROOT_PATH . '/payment/icici_config.php') && is_file(ROOT_PATH . '/payment/icici_booking.php');
            if ($ok) {
                require_once ROOT_PATH . '/payment/icici_booking.php';
            }
        }
        return $ok;
    }

    /** The bank is open to customers and its QR too: then a counter has it as well. Off: desk_bank_qr_on = 0. */
    public static function on(): bool
    {
        return Settings::getBool('desk_bank_qr_on', true) && Settings::getBool('icici_upi_qr_on', true)
            && str_contains(strtolower(Settings::getString('payment_gateway', '')), 'icici')
            && PayIntents::ready() && self::bank() && !icici_is_uat();
    }

    /** @return array<string,mixed> */
    private static function meta(string $ref): array
    {
        $v = json_decode((string) Database::scalar("SELECT kvalue FROM kv_store WHERE kscope = 'desk_qr' AND kkey = :k LIMIT 1", ['k' => $ref], ''), true);
        return is_array($v) ? $v : [];
    }

    /** @param array<string,mixed> $add */
    private static function keep(string $ref, array $add): void
    {
        Database::run("INSERT INTO kv_store (kscope, kkey, kvalue, updated_by) VALUES ('desk_qr', :k, :v, 'desk-qr') ON DUPLICATE KEY UPDATE kvalue = VALUES(kvalue)",
            ['k' => $ref, 'v' => json_encode($add + self::meta($ref), JSON_UNESCAPED_UNICODE)]);
    }

    /** @param array<string,mixed> $staff @return array<string,mixed>|null this person's own attempt (the office: any) */
    private static function mine(string $ref, array $staff): ?array
    {
        $r = preg_match('/^SHL[0-9A-Z]{8}$/', $ref) === 1 ? PayIntents::byRef($ref) : null;
        if ($r === null || (string) $r['kind'] !== self::KIND) {
            return null;
        }
        return (int) $r['created_by'] === (int) $staff['id'] || in_array((string) ($staff['role'] ?? ''), ['superadmin', 'manager'], true) ? $r : null;
    }

    private static function png(string $upi): string
    {
        $tmp = (string) tempnam(sys_get_temp_dir(), 'dqr');
        try {
            QrCode::png($upi, $tmp, 8, 2, QrCode::ECC_M);
            return 'data:image/png;base64,' . base64_encode((string) file_get_contents($tmp));
        } finally {
            @unlink($tmp);
        }
    }

    /**
     * A QR for this sum. The same passenger's money that is at the bank already and has no ticket comes back instead
     * ('paid'), and a QR of the last minutes that is still open is shown again: nobody is asked to pay twice.
     *
     * @param array<string,mixed> $staff
     * @return array{ref:string, state:string, qr:string, amount:float, left:int}
     */
    public static function make(array $staff, float $amount, string $name, string $phone): array
    {
        $amount = round($amount, 2);
        $phone  = substr((string) preg_replace('/\D/', '', $phone), -10);
        if ($amount < 1 || $amount > 100000 || strlen($phone) < 10) {
            throw new RuntimeException('रकम र यात्रुको नम्बर हेर्नुहोस् · Check the amount and the mobile number');
        }
        if (!self::on()) {
            throw new RuntimeException('बैंकको QR अहिले बन्द छ · The bank QR is off');
        }
        $old = Database::fetchAll(
            "SELECT i.* FROM pay_intents i JOIN kv_store k ON k.kscope = 'desk_qr' AND k.kkey = i.ref
              WHERE i.kind = :k AND i.created_by = :a AND i.booking_id IS NULL AND i.amount = :m AND i.created_at > NOW() - INTERVAL 1 DAY
                AND (i.state = 'paid' OR (i.state = 'open' AND i.expires_at > NOW() + INTERVAL 3 MINUTE)) AND COALESCE(i.last_code, '') <> 'HELD'
              ORDER BY (i.state = 'paid') DESC, i.id DESC LIMIT 10",
            ['k' => self::KIND, 'a' => (int) $staff['id'], 'm' => $amount]
        );
        foreach ($old as $r) {
            $m = self::meta((string) $r['ref']);
            if (($m['phone'] ?? '') !== $phone || isset($m['book'])) {
                continue;
            }
            if ((string) $r['state'] === 'paid') {
                if (self::settled($r, $m)) {
                    continue;
                }
                return ['ref' => (string) $r['ref'], 'state' => 'paid', 'qr' => '', 'amount' => $amount, 'left' => 0];
            }
            return ['ref' => (string) $r['ref'], 'state' => 'open', 'qr' => self::png((string) $r['upi']), 'amount' => $amount, 'left' => max(0, (int) strtotime((string) $r['expires_at']) - time())];
        }
        $ref = 'SHL' . icici_time_tag();
        $q   = icici_generate_upi_qr($ref, number_format($amount, 2, '.', ''), '');
        if ($q === null) {
            throw new RuntimeException('बैंकले QR दिएन, फेरि थिच्नुहोस् · The bank gave no QR, try again');
        }
        $left = max(60, $q['expiresAt'] - time());
        self::keep($ref, ['name' => mb_substr($name, 0, 80), 'phone' => $phone]);
        if (PayIntents::create(null, 'icici', self::KIND, $ref, $amount, (string) ICICI_ENVIRONMENT, $q['upi'], $left, (int) $staff['id']) < 1) {
            throw new RuntimeException('QR राखिएन, फेरि थिच्नुहोस् · Not saved, try again');      // never show a QR nobody would follow
        }
        return ['ref' => $ref, 'state' => 'open', 'qr' => self::png($q['upi']), 'amount' => $amount, 'left' => $left];
    }

    /** Ask the bank about one open attempt (at most once in $gap seconds). @param array<string,mixed> $r @return array<string,mixed> the row as it is now */
    private static function check(array $r, int $gap, int $timeout): array
    {
        if ((string) $r['state'] !== 'open' || !self::bank() || !PayIntents::claimCheck((int) $r['id'], $gap)) {
            return $r;
        }
        $ref = (string) $r['ref'];
        $st  = icici_status_check($ref, $timeout, true);
        PayIntents::note((int) $r['id'], $st['code'] !== '' ? $st['code'] : $st['state']);
        if ($st['state'] === 'success') {
            $wrong = $st['amount'] !== '' && abs((float) $st['amount'] - (float) $r['amount']) > 0.009;
            self::keep($ref, ['txn' => mb_substr($st['txnID'], 0, 40)]);
            PayIntents::finish((int) $r['id'], 'paid', $wrong ? 'HELD' : $st['code']);
            if ($wrong) {
                icici_admin_alert(null, 'Counter QR: another amount · ' . $ref, "Asked Rs {$r['amount']}, the bank says Rs {$st['amount']} (bank id {$st['txnID']}). Check by hand.", true);
            }
        } elseif ($st['state'] === 'failed') {
            PayIntents::finish((int) $r['id'], 'failed', $st['code']);
        }
        return PayIntents::byRef($ref) ?? $r;
    }

    /** @param array<string,mixed> $staff @return array{state:string, left:int} open | paid | failed | expired | held */
    public static function state(string $ref, array $staff): array
    {
        $r = self::mine($ref, $staff);
        if ($r === null) {
            throw new RuntimeException('QR भेटिएन · QR not found');
        }
        $r    = self::check($r, 3, 6);
        $left = max(0, (int) strtotime((string) $r['expires_at']) - time());
        $s    = (string) $r['state'];
        return ['state' => $s === 'paid' && (string) $r['last_code'] === 'HELD' ? 'held' : ($s === 'open' && $left === 0 ? 'expired' : $s), 'left' => $left];
    }

    /** Did the request that took this money make its ticket after all (the answer was lost)? Then it belongs there. @param array<string,mixed> $r @param array<string,mixed> $m */
    private static function settled(array $r, array $m): bool
    {
        $b = (int) ($m['book'] ?? 0);
        if ($b < 1 && ($m['uuid'] ?? '') !== '') {
            $b = (int) Database::scalar("SELECT booking_id FROM offline_requests WHERE uuid = :u AND status = 'ticketed'", ['u' => (string) $m['uuid']], 0);
        }
        return $b > 0 && self::link((string) $r['ref'], $b);
    }

    /**
     * The sale is about to run on this money. Throws when the bank has not said "paid", the sum is another one, or a ticket has it.
     * @param array<string,mixed> $staff
     */
    public static function take(string $ref, array $staff, float $amount, string $uuid): void
    {
        $r = self::mine($ref, $staff);
        if ($r === null) {
            throw new RuntimeException('यो QR को रेकर्ड भेटिएन · This QR is not known');
        }
        $r = self::check($r, 1, 8);
        if ((string) $r['state'] !== 'paid' || (string) $r['last_code'] === 'HELD') {
            throw new RuntimeException('बैंकले पैसा आएको भनेको छैन · The bank has not confirmed this payment');
        }
        if (abs($amount - (float) $r['amount']) > 0.5) {
            throw new RuntimeException('QR मा ₹' . number_format((float) $r['amount'], 2) . ' आएको हो, टिकटको पैसा फरक छ · The paid amount is different');
        }
        if ((int) ($r['booking_id'] ?? 0) > 0 || self::settled($r, self::meta($ref)) || Database::run(
            "UPDATE pay_intents SET last_code = 'TAKEN', updated_at = NOW()
              WHERE id = :i AND booking_id IS NULL AND state = 'paid' AND (COALESCE(last_code, '') <> 'TAKEN' OR updated_at < NOW() - INTERVAL 2 MINUTE)",
            ['i' => (int) $r['id']]
        ) !== 1) {
            throw new RuntimeException('यो पैसाको टिकट बनिसक्यो · This payment already has a ticket');
        }
        self::keep($ref, ['uuid' => $uuid]);
    }

    /** No ticket was made: the money waits for the passenger's next try. */
    public static function free(string $ref): void
    {
        Database::run("UPDATE pay_intents SET last_code = '0000' WHERE ref = :r AND kind = :k AND booking_id IS NULL AND last_code = 'TAKEN'", ['r' => $ref, 'k' => self::KIND]);
    }

    /** The clerk said "the money came" before the bank did: when the bank says it too, it is this ticket's. @param array<string,mixed> $staff */
    public static function expectOn(string $ref, int $bookingId, array $staff): void
    {
        if ($bookingId > 0 && self::mine($ref, $staff) !== null) {
            self::keep($ref, ['book' => $bookingId]);
        }
    }

    /** The bank's money and the ticket belong together from here on. */
    public static function link(string $ref, int $bookingId): bool
    {
        $r = PayIntents::byRef($ref);
        if ($r === null || $bookingId < 1 || (string) $r['kind'] !== self::KIND || (string) $r['state'] !== 'paid' || (string) $r['last_code'] === 'HELD') {
            return false;
        }
        $p = Database::fetch(
            "SELECT id FROM payments WHERE booking_id = :b AND status = 'verified' AND method = 'upi' AND ABS(amount - :m) < 1 AND COALESCE(utr_number, '') = '' ORDER BY id LIMIT 1",
            ['b' => $bookingId, 'm' => (float) $r['amount']]
        );
        if ($p === null || Database::run("UPDATE pay_intents SET booking_id = :b, last_code = '0000' WHERE id = :i AND booking_id IS NULL", ['b' => $bookingId, 'i' => (int) $r['id']]) !== 1) {
            return false;
        }
        $m = self::meta($ref);
        Database::run('UPDATE payments SET utr_number = :u, match_hint = :h, match_note = :n WHERE id = :i', [
            'u' => 'ICICI-' . (($m['txn'] ?? '') !== '' ? $m['txn'] : $ref), 'h' => 'icici_paid',
            'n' => mb_substr('ICICI QR at the counter · ' . $ref . ' · the bank confirmed Rs ' . number_format((float) $r['amount'], 2), 0, 255), 'i' => (int) $p['id'],
        ]);
        Logger::audit('payment.desk_qr', 'booking', (string) Database::scalar('SELECT pnr FROM bookings WHERE id = :i', ['i' => $bookingId], ''), null,
            ['ref' => $ref, 'amount' => (float) $r['amount']], 'Counter QR: the bank confirmed the payment of this ticket');
        return true;
    }

    /**
     * cron/expire.php: a counter that closed the app while the passenger paid. Asks the bank, joins what belongs together, and tells
     * the office once about money that has no ticket after ten minutes.
     * @return array{asked:int, linked:int, told:int}
     */
    public static function sweep(int $limit = 8): array
    {
        $out = ['asked' => 0, 'linked' => 0, 'told' => 0];
        if (!PayIntents::ready() || !self::bank()) {
            return $out;
        }
        foreach (Database::fetchAll(
            "SELECT * FROM pay_intents WHERE kind = :k AND state = 'open' AND created_at BETWEEN NOW() - INTERVAL 2 HOUR AND NOW() - INTERVAL 1 MINUTE
              ORDER BY COALESCE(last_check_at, created_at), id LIMIT " . max(1, min(30, $limit)), ['k' => self::KIND]) as $r) {
            self::check($r, 50, 8);
            $out['asked']++;
            if (icici_bank_resting()) {
                break;
            }
        }
        foreach (Database::fetchAll(
            "SELECT * FROM pay_intents WHERE kind = :k AND state = 'paid' AND booking_id IS NULL AND COALESCE(last_code, '') <> 'HELD'
                AND updated_at BETWEEN NOW() - INTERVAL 1 DAY AND NOW() - INTERVAL 2 MINUTE ORDER BY id LIMIT 50", ['k' => self::KIND]) as $r) {
            $m = self::meta((string) $r['ref']);
            if (self::settled($r, $m)) {
                $out['linked']++;
            } elseif (strtotime((string) $r['updated_at']) < time() - 600 && !isset($m['told'])) {
                self::keep((string) $r['ref'], ['told' => 1]);
                icici_admin_alert(null, 'QR को पैसा आयो, टिकट छैन · ' . $r['ref'],
                    '₹' . number_format((float) $r['amount'], 2) . ' · ' . ($m['name'] ?? '') . ' · ' . ($m['phone'] ?? '') . ' · ' . $r['created_at'] . '. टिकट काट्नुहोस् वा पैसा फिर्ता दिनुहोस् · Paid at the counter QR, no ticket: sell it or refund it.', true);
                $out['told']++;
            }
        }
        return $out;
    }
}
