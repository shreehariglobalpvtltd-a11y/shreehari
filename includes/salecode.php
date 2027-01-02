<?php
/**
 * includes/salecode.php - the code in a printed ticket QR, and the brake on false bookings (qc1, 2 Jan 2027).
 *
 * A QR says whose sale it is: /b/SHG-0008?s=<seal> (website) and /wa.php?a=SHG-0008&s=<seal> (WhatsApp). The seal is an HMAC with
 * the site's own key. A seal that does not fit its code = nobody's code: the sale is the office's. Links shared before, with no
 * seal, keep working as they did.
 */
declare(strict_types=1);
if (!defined('SHG_APP')) { http_response_code(403); exit('Forbidden'); }

final class SaleCode
{
    public static function seal(string $code): string
    {
        return substr(hash_hmac('sha256', 'sale-qr|' . strtoupper(trim($code)), APP_KEY), 0, 10);
    }

    /** false only for a seal that is there and wrong. */
    public static function ok(string $code, mixed $seal): bool
    {
        return $seal === null || $seal === '' || (is_string($seal) && hash_equals(self::seal($code), strtolower($seal)));
    }

    /** @return array{web:string,wa:string} */
    public static function links(string $code, bool $agent, string $town = ''): array
    {
        $u = rtrim((string) APP_URL, '/');
        if ($code === '') { return ['web' => $u . '/b', 'wa' => $u . '/wa.php']; }
        $s = self::seal($code);
        return ['web' => $u . '/b/' . rawurlencode($code) . '?s=' . $s, 'wa' => $u . '/wa.php?' . http_build_query($agent ? ['a' => $code, 's' => $s] : ['from' => $town])];
    }

    /** The WhatsApp / Messenger chat that is buying now ('' = a browser). Set by WaBooking::sell() around its sale. */
    public static string $chat = '';

    /** The bookings a chat made, newest first. @return list<string> */
    private static function chatPnrs(string $chat): array
    {
        $j = json_decode((string) Database::scalar("SELECT kvalue FROM kv_store WHERE kscope = 'wa_chat_sales' AND kkey = :k", ['k' => $chat], ''), true);
        return is_array($j) ? array_values(array_filter($j, 'is_string')) : [];
    }

    public static function chatSold(string $chat, string $pnr): void
    {
        if ($chat === '' || $pnr === '') { return; }
        try {
            $l = array_slice(array_values(array_unique(array_merge([$pnr], self::chatPnrs($chat)))), 0, 40);
            Database::run("DELETE FROM kv_store WHERE kscope = 'wa_chat_sales' AND kkey = :k", ['k' => $chat]);
            Database::run("INSERT INTO kv_store (kscope, kkey, kvalue, updated_by) VALUES ('wa_chat_sales', :k, :v, 'salecode')", ['k' => $chat, 'v' => json_encode($l)]);
        } catch (Throwable $e) {
            Logger::warning('chat sale not noted', ['e' => $e->getMessage()], 'whatsapp');
        }
    }

    /**
     * Too many unpaid public bookings in a short time from one number, one browser or one chat: say so, sell nothing. Called by
     * BookingService::create() for every public sale (website, link, WhatsApp, Messenger). Paid tickets never count, nor one whose
     * payment was sent and waits for the office - up to ten of those a day, as anyone can type a UTR. With an agent's code the browser may be the agent's own phone: a wider limit.
     * Settings: public_unpaid_hour (4), public_unpaid_day (8), public_unpaid_agent_hour (20), public_proof_day (10); 0 = no limit.
     */
    public static function brake(string $phone, bool $agent = false): void
    {
        $hour = Settings::getInt('public_unpaid_hour', 4);
        $day  = Settings::getInt('public_unpaid_day', 8);
        $proof = Settings::getInt('public_proof_day', 10);
        $dev  = $agent ? Settings::getInt('public_unpaid_agent_hour', 20) : $hour;
        require_once __DIR__ . '/counterdesk.php';
        $pub  = CounterDesk::hasColumn('bookings', 'booked_by_admin_id') ? 'b.booked_by_admin_id IS NULL' : 'b.sold_by_admin_id IS NULL';
        $wait = "b.status IN ('pending','confirmed') AND $pub AND NOT EXISTS (SELECT 1 FROM payments p WHERE p.booking_id = b.id AND p.status = 'verified')";
        $open = "$wait AND NOT EXISTS (SELECT 1 FROM payments p3 WHERE p3.booking_id = b.id AND COALESCE(p3.utr_number, '') <> '')
            AND NOT EXISTS (SELECT 1 FROM payment_screenshots ps WHERE ps.booking_id = b.id)";
        /* the database's own clock on both sides */
        $n = static fn(string $w, array $p, int $sec, string $what = ''): int => (int) Database::scalar("SELECT COUNT(*) FROM bookings b WHERE $w AND " . ($what ?: $open) . " AND b.created_at > NOW() - INTERVAL $sec SECOND", $p, 0);
        $own = self::$chat !== '' ? self::chatPnrs(self::$chat) : Auth::ownPnrs();
        $in  = [];
        foreach (array_slice(array_values(array_filter($own, static fn($x): bool => is_string($x) && Security::isValidPnr($x))), 0, 40) as $i => $x) { $in['o' . $i] = $x; }
        $mine = $in !== [] ? 'b.pnr IN (:' . implode(', :', array_keys($in)) . ')' : '';
        if (($hour > 0 && $n('b.contact_phone = :p', ['p' => $phone], 3600) >= $hour) || ($dev > 0 && $mine !== '' && $n($mine, $in, 3600) >= $dev)
            || ($day > 0 && ($n('b.contact_phone = :p', ['p' => $phone], 86400) >= $day || (self::$chat !== '' && !$agent && $mine !== '' && $n($mine, $in, 86400) >= $day)))
            || ($proof > 0 && ($n('b.contact_phone = :p', ['p' => $phone], 86400, $wait) >= $proof || (!$agent && $mine !== '' && $n($mine, $in, 86400, $wait) >= $proof)))) {
            Logger::warning('public booking limit', ['phone' => maskPhone($phone)], 'security');
            throw new RuntimeException('धेरै टिकट पैसा नतिरी बाँकी छन्। पहिले ती तिर्नुहोस् वा कार्यालयमा फोन गर्नुहोस्: ' . Settings::officePhone() . ' · Too many unpaid bookings: pay those first, or call the office.');
        }
    }
}
