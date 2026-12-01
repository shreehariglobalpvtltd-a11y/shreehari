<?php
/**
 * =====================================================================
 *  includes/codotp.php — phone check for CASH bookings a customer makes
 *  on the website / app (1 Dec 2026, app1 A3). Switch: cod_otp_on
 *  (DEFAULT OFF = every booking exactly as before).
 *
 *  Today a pay-at-boarding (COD) booking is confirmed at once and the
 *  mobile is never proven. With the switch ON, a CUSTOMER self-booking
 *  with cash (api/book.php isCod, api/smartbook.php pay=cash,
 *  api/quick-ticket.php customer_sell) first asks CodOtp::gate():
 *
 *    proven   the session's signed-in customer proved this number with a
 *             code (CustomerProfile::verifiedUserId), or this device is
 *             registered for it (TrustedDevices, otp1), or this session
 *             proved it in the last 10 min (PhoneProof, api/cod-otp.php)
 *             -> book; bookings.phone_check = signin | device | proof
 *    need_otp not proven and a code WAS sent now (OtpService on for the
 *             number: AiSensy -> Meta -> free window -> SMS) -> 428
 *             {need_otp, phone_masked}; nothing is booked. The app's
 *             sheet (assets/js/26-codotp.js) takes the code through
 *             api/cod-otp.php and sends the same booking again.
 *    unverified  the code could not be sent (otp_on off, no sender, send
 *             failed, send cap with no live code) -> NEVER blocks: the
 *             booking is made as today and bookings.phone_check =
 *             'unverified', so admin/bookings.php shows "📞 call to confirm".
 *    off      switch off / a staff session / not a valid number -> as before.
 *
 *  Codes live in otp_codes like every login code (bcrypt, never stored
 *  plain, max_attempts 5 per code via Auth::verifyOtp), identifier
 *  'cod:<whole number>', purpose 'verify' (the enum has no 'cod'; the
 *  identifier keeps them apart from sign-in codes). Limits: one send per
 *  30 s and 3 per 15 min per number, 10 per 15 min per IP, plus the
 *  global otp_global_hourly_cap / daily_cap buckets api/otp.php uses.
 * =====================================================================
 */
declare(strict_types=1);

if (!defined('SHG_APP')) {
    http_response_code(403);
    exit('Forbidden');
}

require_once __DIR__ . '/otpservice.php';
require_once __DIR__ . '/trusteddevices.php';
require_once __DIR__ . '/phoneproof.php';

final class CodOtp
{
    public const PURPOSE     = 'verify';
    public const ID_PREFIX   = 'cod:';
    public const RESEND_SEC  = 30;
    public const SEND_MAX    = 3;
    public const SEND_WINDOW = 900;   // 15 minutes
    public const IP_MAX      = 10;
    public const PENDING_KEY = 'shg_cod_otp_pending';

    /** The number the last need_otp answer was about ('' = none). */
    public static function pending(): string
    {
        return OtpService::intl((string) ($_SESSION[self::PENDING_KEY] ?? ''));
    }

    private static ?bool $col = null;

    private function __construct() {}

    public static function on(): bool
    {
        return Settings::getBool('cod_otp_on', false);
    }

    /** otp_codes identifier for a whole number. */
    public static function identifier(string $intl): string
    {
        return self::ID_PREFIX . (preg_replace('/\D/', '', $intl) ?? '');
    }

    /** Has database/upgrade-2026-12-01-app1-codotp.sql run (bookings.phone_check)? */
    public static function columnReady(): bool
    {
        if (self::$col === null) {
            try {
                self::$col = (int) Database::scalar(
                    "SELECT COUNT(*) FROM information_schema.COLUMNS
                      WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'bookings' AND COLUMN_NAME = 'phone_check'", [], 0
                ) === 1;
            } catch (Throwable $e) {
                self::$col = false;
            }
        }
        return self::$col;
    }

    /** The SELECT piece admin lists use: the column, or NULL before the migration. */
    public static function selectSql(string $alias = 'b'): string
    {
        return self::columnReady() ? $alias . '.phone_check' : 'NULL AS phone_check';
    }

    /**
     * Has THIS request already proven the number? '' = no, else how
     * ('signin' | 'device' | 'proof').
     */
    public static function provenBy(string $phone10, string $intl): string
    {
        // (a) the signed-in customer proved this very number with a code this session
        try {
            require_once __DIR__ . '/customerprofile.php';
            $uid = CustomerProfile::verifiedUserId();
            if ($uid > 0) {
                $u = Auth::user();
                if ($u !== null && normalisePhone((string) ($u['phone'] ?? '')) === $phone10) {
                    return 'signin';
                }
            }
        } catch (Throwable $e) {
        }
        // (c) a right code in api/cod-otp.php in the last 10 minutes
        if (PhoneProof::has($intl)) {
            return 'proof';
        }
        // (b) this device is registered for the account of this number (otp1)
        try {
            $uid = (int) Database::scalar('SELECT id FROM users WHERE phone = :p AND COALESCE(is_blocked, 0) = 0 LIMIT 1', ['p' => $phone10], 0);
            if ($uid > 0 && TrustedDevices::isTrusted('customer', $uid)) {
                return 'device';
            }
        } catch (Throwable $e) {
        }
        return '';
    }

    /**
     * The rule. Callers pass only CUSTOMER cash bookings; a staff session is
     * let through here as well.
     *
     * @return array{state: string, via?: string, why?: string, masked?: string, resendIn?: int, sent?: bool}
     */
    public static function gate(string $phone, string $country = ''): array
    {
        try {
            if (!self::on() || !Settings::getBool('allow_cod', true) || Auth::admin() !== null) {
                return ['state' => 'off'];
            }
            $phone10 = normalisePhone($phone);
            $intl    = OtpService::intl($phone10, $country);
            if ($intl === '' || !Security::isValidPhone($phone10)) {
                return ['state' => 'off'];   // the booking refuses the number itself
            }
            $via = self::provenBy($phone10, $intl);
            if ($via !== '') {
                return ['state' => 'proven', 'via' => $via];
            }
            if (!OtpService::activeFor('customer', $intl)) {
                return ['state' => 'unverified', 'why' => 'otp off'];
            }
            $s = self::send($intl);
            if ($s['sent'] || ($s['limited'] !== '' && self::liveCode($intl))) {
                // api/cod-otp.php resends / checks for THIS number (the sheet never sends a number)
                $_SESSION[self::PENDING_KEY] = $intl;
                return ['state' => 'need_otp', 'masked' => OtpService::mask($intl), 'resendIn' => $s['resendIn'], 'sent' => $s['sent']];
            }
            return ['state' => 'unverified', 'why' => $s['limited'] !== '' ? 'send cap' : 'not delivered'];
        } catch (Throwable $e) {
            // the phone check never costs a booking
            Logger::warning('COD phone check failed open', ['e' => mb_substr($e->getMessage(), 0, 160)], 'otp');
            return ['state' => 'unverified', 'why' => 'error'];
        }
    }

    /** A code for this number that can still be typed? */
    public static function liveCode(string $intl): bool
    {
        return (int) Database::scalar(
            "SELECT COUNT(*) FROM otp_codes WHERE identifier = :i AND purpose = :p AND is_used = 0 AND expires_at > NOW()",
            ['i' => self::identifier($intl), 'p' => self::PURPOSE], 0
        ) > 0;
    }

    /**
     * Issue and deliver one code. Never returns or logs the code.
     *
     * @return array{sent: bool, limited: string, resendIn: int, channel: string}
     */
    public static function send(string $intl): array
    {
        $intl = OtpService::intl($intl);
        $out  = ['sent' => false, 'limited' => '', 'resendIn' => self::RESEND_SEC, 'channel' => ''];
        if ($intl === '') {
            return $out;
        }
        $id = self::identifier($intl);
        if (!Security::rateLimit('cod_otp_gap', $id, 1, self::RESEND_SEC)) {
            return ['limited' => 'wait'] + $out;
        }
        if (!Security::rateLimit('cod_otp_send', $id, self::SEND_MAX, self::SEND_WINDOW)) {
            return ['limited' => 'max', 'resendIn' => self::SEND_WINDOW] + $out;
        }
        if (!Security::rateLimit('cod_otp_ip', Security::clientIp(), self::IP_MAX, self::SEND_WINDOW)) {
            return ['limited' => 'ip', 'resendIn' => self::SEND_WINDOW] + $out;
        }
        // the same wallet ceiling as the sign-in codes (api/otp.php D8-M1)
        if (!Security::rateLimit('otp_send_global_h', 'global', max(1, Settings::getInt('otp_global_hourly_cap', 150)), 3600)
            || !Security::rateLimit('otp_send_global_d', 'global', max(1, Settings::getInt('otp_global_daily_cap', 800)), 86400)) {
            return ['limited' => 'global', 'resendIn' => 3600] + $out;
        }

        Database::update('otp_codes', ['is_used' => 1], 'identifier = :i AND purpose = :p AND is_used = 0', ['i' => $id, 'p' => self::PURPOSE]);
        $code = Security::numericCode(OTP_LENGTH);
        Database::insert('otp_codes', [
            'identifier' => $id,
            'channel'    => 'whatsapp',
            'purpose'    => self::PURPOSE,
            'code_hash'  => password_hash($code, PASSWORD_BCRYPT),
            'expires_at' => date('Y-m-d H:i:s', time() + OtpService::expiryMinutes() * 60),
            'ip_address' => Security::clientIp(),
        ]);
        $d = OtpService::deliver($intl, $code, 'customer', 'cod');
        if (!$d['sent']) {
            // a code nobody received is not a live code
            Database::update('otp_codes', ['is_used' => 1], 'identifier = :i AND purpose = :p AND is_used = 0', ['i' => $id, 'p' => self::PURPOSE]);
            return $out;
        }
        return ['sent' => true, 'channel' => $d['channel']] + $out;
    }

    /**
     * Check a typed code. Right = PhoneProof for this session (+ the device is
     * registered for the account of this number, as api/otp.php verify does).
     *
     * @return array{ok: bool, error?: string}
     */
    public static function verify(string $intl, string $code): array
    {
        $intl = OtpService::intl($intl);
        if ($intl === '') {
            return ['ok' => false, 'error' => 'Enter a valid mobile number.'];
        }
        $r = Auth::verifyOtp(self::identifier($intl), $code, self::PURPOSE);
        if (!$r['ok']) {
            OtpService::log('bad_code', 'customer', $intl, '', (string) ($r['error'] ?? ''), 'cod');
            return $r;
        }
        PhoneProof::grant($intl, 'otp');
        OtpService::log('verified', 'customer', $intl, '', '', 'cod');
        try {
            $uid = (int) Database::scalar('SELECT id FROM users WHERE phone = :p AND COALESCE(is_blocked, 0) = 0 LIMIT 1', ['p' => substr($intl, -10)], 0);
            if ($uid > 0 && OtpService::activeFor('customer', $intl)) {
                TrustedDevices::trust('customer', $uid, 'customer', 'otp');
            }
        } catch (Throwable $e) {
        }
        return ['ok' => true];
    }

    /** Answer the booking request with "type the code" (never returns). */
    public static function respondNeedOtp(array $g): never
    {
        $data = [
            'need_otp'     => true,
            'phone_masked' => (string) ($g['masked'] ?? ''),
            'resendIn'     => (int) ($g['resendIn'] ?? self::RESEND_SEC),
            'sent'         => (bool) ($g['sent'] ?? false),
            'length'       => OTP_LENGTH,
        ];
        Response::json([
            'ok'           => false,
            'error'        => 'WhatsApp मा आएको कोड लेख्नुहोस् — नगद बुकिङ पक्का गर्न। / Enter the code sent to your WhatsApp to confirm this cash booking.',
            'code'         => 428,
            'need_otp'     => true,
            'phone_masked' => $data['phone_masked'],
            'data'         => $data,
        ], 428);
    }

    /**
     * Write what the gate found on the booking (cash bookings only; nothing
     * when the switch was off). Never throws.
     */
    public static function stamp(int $bookingId, ?array $g): void
    {
        if ($bookingId <= 0 || $g === null || !in_array($g['state'] ?? '', ['proven', 'unverified'], true) || !self::columnReady()) {
            return;
        }
        $val = ($g['state'] === 'unverified') ? 'unverified' : (string) ($g['via'] ?? 'proven');
        try {
            Database::run('UPDATE bookings SET phone_check = :v WHERE id = :id AND is_cod = 1', ['v' => mb_substr($val, 0, 16), 'id' => $bookingId]);
        } catch (Throwable $e) {
            Logger::warning('COD phone_check stamp failed', ['booking' => $bookingId], 'otp');
        }
    }
}
