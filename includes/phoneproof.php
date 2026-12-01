<?php
/**
 * =====================================================================
 *  includes/phoneproof.php — a short-lived "this session proved this
 *  phone" mark (1 Dec 2026, app1 A3 — COD phone check).
 *
 *  Set by api/cod-otp.php when a right code comes back; read by
 *  CodOtp::gate() so the same booking can be re-sent without a new code.
 *  Lives in the PHP session only (never a cookie the browser can edit),
 *  signed with APP_KEY over (number | expiry | session id) so a value
 *  copied from another session does not count. 10 minutes, one number.
 * =====================================================================
 */
declare(strict_types=1);

if (!defined('SHG_APP')) {
    http_response_code(403);
    exit('Forbidden');
}

final class PhoneProof
{
    public const SESSION_KEY = 'shg_phone_proof';
    public const TTL         = 600;   // 10 minutes

    private function __construct() {}

    /** Whole number (91… / 977…) only, digits. */
    private static function norm(string $intl): string
    {
        return preg_replace('/\D/', '', $intl) ?? '';
    }

    private static function sig(string $intl, int $exp): string
    {
        return Security::sign('phoneproof|' . $intl . '|' . $exp . '|' . (string) session_id());
    }

    /** Remember that THIS session just proved $intl. */
    public static function grant(string $intl, string $via = 'otp'): void
    {
        $intl = self::norm($intl);
        if ($intl === '' || session_status() !== PHP_SESSION_ACTIVE) {
            return;
        }
        $exp = time() + self::TTL;
        $_SESSION[self::SESSION_KEY] = ['p' => $intl, 'exp' => $exp, 'via' => mb_substr($via, 0, 12), 'sig' => self::sig($intl, $exp)];
    }

    /** Did THIS session prove $intl in the last 10 minutes? */
    public static function has(string $intl): bool
    {
        $intl = self::norm($intl);
        $row  = $_SESSION[self::SESSION_KEY] ?? null;
        if ($intl === '' || !is_array($row)) {
            return false;
        }
        $exp = (int) ($row['exp'] ?? 0);
        if ($exp < time() || (string) ($row['p'] ?? '') !== $intl) {
            return false;
        }
        return hash_equals(self::sig($intl, $exp), (string) ($row['sig'] ?? ''));
    }

    public static function clear(): void
    {
        unset($_SESSION[self::SESSION_KEY]);
    }
}
