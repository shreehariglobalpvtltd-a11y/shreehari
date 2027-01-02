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

    /**
     * Too many unpaid public bookings in a short time from one number or one browser: say so, sell nothing. Called by
     * BookingService::create() for every public sale (website, link, WhatsApp, Messenger). Paid tickets never count.
     * Settings: public_unpaid_hour (4), public_unpaid_day (8); 0 = no limit.
     */
    public static function brake(string $phone): void
    {
        $hour = Settings::getInt('public_unpaid_hour', 4);
        $day  = Settings::getInt('public_unpaid_day', 8);
        $open = "b.status IN ('pending','confirmed') AND b.sold_by_admin_id IS NULL AND NOT EXISTS (SELECT 1 FROM payments p WHERE p.booking_id = b.id AND p.status = 'verified')";
        $n = static fn(string $w, array $p, int $sec): int => (int) Database::scalar("SELECT COUNT(*) FROM bookings b WHERE $w AND $open AND b.created_at > :t", $p + ['t' => date('Y-m-d H:i:s', time() - $sec)], 0);
        $own = array_slice(array_values(array_filter(Auth::ownPnrs(), static fn($x): bool => is_string($x) && Security::isValidPnr($x))), 0, 40);
        $in  = []; foreach ($own as $i => $x) { $in['o' . $i] = $x; }
        $mine = $in !== [] ? 'b.pnr IN (:' . implode(', :', array_keys($in)) . ')' : '';
        if (($hour > 0 && ($n('b.contact_phone = :p', ['p' => $phone], 3600) >= $hour || ($mine !== '' && $n($mine, $in, 3600) >= $hour)))
            || ($day > 0 && $n('b.contact_phone = :p', ['p' => $phone], 86400) >= $day)) {
            Logger::warning('public booking limit', ['phone' => maskPhone($phone)], 'security');
            throw new RuntimeException('धेरै टिकट पैसा नतिरी बाँकी छन्। पहिले ती तिर्नुहोस् वा कार्यालयमा फोन गर्नुहोस्: ' . Settings::officePhone() . ' · Too many unpaid bookings: pay those first, or call the office.');
        }
    }
}
