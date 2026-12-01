<?php
/**
 * =====================================================================
 *  includes/otpservice.php — ONE login-code (OTP) system for every role
 *  (30 Nov 2026, otp1).
 *
 *  Owner: "agent, customer, admin sabai ko lagi OTP system A to Z banaideu.
 *  AiSensy ma kinchhu — tyo din samma sab ready hos. Ek choti OTP pachi
 *  device database ma register hos, feri feri sajilai login hos."
 *
 *  WHAT WAS ALREADY THERE (reused, not rebuilt)
 *    Auth::issueOtp / verifyOtp — 6 digits, bcrypt in otp_codes, max tries
 *    (otp_codes.max_attempts 5), 60 s resend, per-number hourly caps,
 *    per-IP + global caps in api/otp.php. The plain code is never stored.
 *
 *  WHAT THIS ADDS
 *    switches  otp_on (master, DEFAULT OFF)  otp_customer_on  otp_staff_on
 *              otp_test_phones (test mode: the system works for these
 *              numbers only while otp_on is off — the owner's own phone)
 *    deliver() one code to one WhatsApp number, channels in the order of
 *              otp_channel_order (default aisensy,meta,free):
 *                aisensy  AiSensy authentication template
 *                         (aisensy_tpl_login_otp, default shg_login_otp)
 *                meta     our own Meta AUTHENTICATION template shg_login_code
 *                free     plain text inside the person's open 24 h window
 *              then SMS when sms_send_otp is on and nothing else worked.
 *              Nothing delivered = the caller shows the fallback (customer:
 *              "continue without code"; staff: otp_fail_open).
 *    expiry    otp_expiry_min (default 5) while the system is on.
 *    log()     otp_log — every send / verify / skip, the number masked and
 *              hashed, NEVER the code.
 *
 *  Nothing here throws to a caller; nothing prints a key or a code.
 * =====================================================================
 */
declare(strict_types=1);

if (!defined('SHG_APP')) {
    http_response_code(403);
    exit('Forbidden');
}

final class OtpService
{
    public const CHANNELS        = ['aisensy', 'meta', 'free'];
    public const DEFAULT_ORDER   = 'aisensy,meta,free';
    public const DEFAULT_AISENSY_TPL = 'shg_login_otp';

    /**
     * Tests replace the real senders: fn(string $channel, string $intl, string $code): array{success: bool, error?: string}
     * @var callable|null
     */
    public static $sendHook = null;

    private static ?bool $logReady = null;

    private function __construct() {}

    /* -----------------------------------------------------------------
     *  Switches
     * ----------------------------------------------------------------- */

    public static function masterOn(): bool
    {
        return Settings::getBool('otp_on', false);
    }

    /** 'customer' | 'staff' — is the audience switched on (under the master switch)? */
    public static function audienceOn(string $audience): bool
    {
        return $audience === 'staff'
            ? Settings::getBool('otp_staff_on', true)
            : Settings::getBool('otp_customer_on', true);
    }

    /** @return list<string> whole numbers (91…/977…) in test mode */
    public static function testPhones(): array
    {
        $raw = Settings::getString('otp_test_phones', '');
        $out = [];
        foreach (preg_split('/[,;\n]+/', $raw) ?: [] as $p) {   // '+977 98…' keeps its space
            $i = self::intl($p);
            if ($i !== '') {
                $out[] = $i;
            }
        }
        return array_values(array_unique($out));
    }

    public static function isTestPhone(string $phoneOrIntl, string $country = ''): bool
    {
        $i = self::intl($phoneOrIntl, $country);
        return $i !== '' && in_array($i, self::testPhones(), true);
    }

    /**
     * Does the new OTP system apply to this person? Master switch + audience,
     * or the number is on the test list (works while the master is off).
     */
    public static function activeFor(string $audience, string $phoneOrIntl = '', string $country = ''): bool
    {
        try {
            if (self::masterOn() && self::audienceOn($audience)) {
                return true;
            }
            return $phoneOrIntl !== '' && self::isTestPhone($phoneOrIntl, $country);
        } catch (Throwable $e) {
            return false;
        }
    }

    /** Minutes a code stays good while the system is on (1..15, default 5). */
    public static function expiryMinutes(): int
    {
        return max(1, min(15, Settings::getInt('otp_expiry_min', 5)));
    }

    /** @return list<string> */
    public static function order(): array
    {
        $out = [];
        foreach (explode(',', strtolower(Settings::getString('otp_channel_order', self::DEFAULT_ORDER))) as $c) {
            $c = trim($c);
            if (in_array($c, self::CHANNELS, true) && !in_array($c, $out, true)) {
                $out[] = $c;
            }
        }
        return $out !== [] ? $out : explode(',', self::DEFAULT_ORDER);
    }

    /**
     * 1 Dec 2026 (otp4): can a PAID login code reach a new number right now? AiSensy with an active plan
     * and an approved authentication template, or our own Meta template while Meta is not refusing
     * paid sends (131042 / 131070 in the last day). False = the website leads with the free WhatsApp
     * "hi" / bot doors instead of a code that would not arrive.
     */
    public static function codeChannelReady(): bool
    {
        try {
            $st = self::autoState();
            if ($st['status'] === 'APPROVED' && Settings::getBool('otp_aisensy_on', true)) {
                require_once __DIR__ . '/aisensyauto.php';
                if (AiSensyAuto::state()['active']) {
                    return true;
                }
            }
            if (Settings::getBool('wa_auth_otp_on', true)) {
                require_once __DIR__ . '/waauthotp.php';
                if (WaAuthOtp::ready()) {
                    $bad = (int) Database::scalar("SELECT COUNT(*) FROM msg_ledger WHERE provider = 'cloud_api' AND status = 'failed'
                        AND created_at > NOW() - INTERVAL 1 DAY AND (error LIKE '%131042%' OR error LIKE '%131070%')", [], 0);
                    return $bad === 0;
                }
            }
        } catch (Throwable $e) {
        }
        return false;
    }

    public static function aisensyTemplate(): string
    {
        $t = trim(Settings::getString('aisensy_tpl_login_otp', ''));
        return preg_match('/^[a-z0-9_]{1,512}$/', $t) === 1 ? $t : self::DEFAULT_AISENSY_TPL;
    }

    /* -----------------------------------------------------------------
     *  1 Dec 2026 (otp3): the AiSensy login template looks after itself
     * ----------------------------------------------------------------- */

    public const AUTO_STATE = 'otp_tpl_auto_state';

    /** Tests replace AiSensy: fn(string $what, ?array $body): array */
    public static $aisensyHook = null;

    /** @return array{at: int, status: string, name: string, error: string, created_at: int} */
    public static function autoState(): array
    {
        $d = json_decode(Settings::getString(self::AUTO_STATE, ''), true);
        $d = is_array($d) ? $d : [];
        return ['at' => (int) ($d['at'] ?? 0), 'status' => (string) ($d['status'] ?? ''), 'name' => (string) ($d['name'] ?? ''),
                'error' => mb_substr((string) ($d['error'] ?? ''), 0, 300), 'created_at' => (int) ($d['created_at'] ?? 0)];
    }

    /** The Meta AUTHENTICATION template body (body + security line + expiry footer + copy-code button). */
    public static function authTemplateBody(string $name): array
    {
        return [
            'name' => $name, 'category' => 'AUTHENTICATION', 'language' => 'en',
            'components' => [
                ['type' => 'BODY', 'add_security_recommendation' => true],
                ['type' => 'FOOTER', 'code_expiration_minutes' => self::expiryMinutes()],
                ['type' => 'BUTTONS', 'buttons' => [['type' => 'OTP', 'otp_type' => 'COPY_CODE', 'text' => 'Copy code']]],
            ],
        ];
    }

    /**
     * Every ~6 hours (or $force from the admin button): read AiSensy's templates.
     *   an APPROVED authentication template -> use it (aisensy_tpl_login_otp), one bell when it changes
     *   ours is PENDING                     -> wait
     *   none / rejected                     -> ask AiSensy to create shg_login_otp (at most once a day)
     * Never throws. Returns the new state.
     *
     * @return array{at: int, status: string, name: string, error: string, created_at: int}
     */
    public static function autoTemplate(bool $force = false): array
    {
        $st = self::autoState();
        try {
            if (!$force && $st['at'] > time() - 6 * 3600) {
                return $st;
            }
            $st['at'] = time();
            $list = self::$aisensyHook !== null ? (array) (self::$aisensyHook)('list', null) : (static function (): array {
                if (!class_exists('AiSensyAPI')) {
                    require_once ROOT_PATH . '/whatsapp/aisensy.php';
                }
                return AiSensyAPI::enabled() ? AiSensyAPI::templates() : [];
            })();
            $auth = array_values(array_filter($list, static fn($t): bool => is_array($t) && strtoupper((string) ($t['category'] ?? '')) === 'AUTHENTICATION'));
            $want = self::aisensyTemplate();
            $approved = array_values(array_filter($auth, static fn(array $t): bool => strtoupper((string) ($t['status'] ?? '')) === 'APPROVED'));
            $names = array_map(static fn(array $t): string => (string) $t['name'], $approved);
            if ($approved !== []) {
                $use = in_array($want, $names, true) ? $want : $names[0];
                if ($use !== $want) {
                    Settings::set('aisensy_tpl_login_otp', $use, 'string', 'whatsapp', false);
                    Logger::audit('otp.template_auto', 'setting', 'aisensy_tpl_login_otp', ['name' => $want], ['name' => $use], 'Approved AiSensy authentication template picked up automatically');
                }
                if ($st['status'] !== 'APPROVED' || $st['name'] !== $use) {
                    self::bell('✅ लगइन कोड template तयार · OTP template approved',
                        'AiSensy authentication template "' . $use . '" is APPROVED - login codes can go through AiSensy. Admin -> OTP & AiSensy: send a test code, then switch OTP on.');
                }
                $st['status'] = 'APPROVED';
                $st['name'] = $use;
                $st['error'] = '';
            } else {
                $mine = array_values(array_filter($auth, static fn(array $t): bool => (string) $t['name'] === self::DEFAULT_AISENSY_TPL));
                $mineStatus = $mine !== [] ? strtoupper((string) ($mine[0]['status'] ?? '')) : '';
                if (in_array($mineStatus, ['PENDING', 'IN_REVIEW', 'SUBMITTED', 'IN_APPEAL'], true)) {
                    $st['status'] = 'PENDING';
                    $st['name'] = self::DEFAULT_AISENSY_TPL;
                } elseif ($force || $st['created_at'] < time() - 86400) {
                    $r = self::$aisensyHook !== null ? (array) (self::$aisensyHook)('create', self::authTemplateBody(self::DEFAULT_AISENSY_TPL))
                        : (static function (): array {
                            if (!class_exists('AiSensyAPI')) {
                                require_once ROOT_PATH . '/whatsapp/aisensy.php';
                            }
                            return AiSensyAPI::createTemplate(self::authTemplateBody(self::DEFAULT_AISENSY_TPL));
                        })();
                    $st['created_at'] = time();
                    $http = (int) ($r['http'] ?? 0);
                    $resp = $r['response'] ?? null;
                    $err  = (string) ($r['error'] ?? '');
                    if ($err === '' && ($http < 200 || $http >= 300)) {
                        $err = is_array($resp) ? (string) ($resp['message'] ?? ($resp['error']['message'] ?? json_encode($resp))) : (string) $resp;
                    }
                    $st['name'] = self::DEFAULT_AISENSY_TPL;
                    $st['status'] = $http >= 200 && $http < 300 ? 'SUBMITTED' : 'FAILED';
                    $st['error'] = $st['status'] === 'FAILED' ? mb_substr('HTTP ' . $http . ' ' . $err, 0, 300) : '';
                    Logger::info('OTP template auto-create: ' . $st['status'], ['error' => $st['error']], 'otp');
                } else {
                    $st['status'] = $mineStatus !== '' ? $mineStatus : ($st['status'] !== '' ? $st['status'] : 'NONE');
                }
            }
        } catch (Throwable $e) {
            $st['error'] = mb_substr($e->getMessage(), 0, 300);
        }
        try {
            Settings::set(self::AUTO_STATE, json_encode($st, JSON_UNESCAPED_UNICODE), 'string', 'security', false);
        } catch (Throwable $e) {
        }
        return $st;
    }

    private static function bell(string $title, string $body): void
    {
        try {
            require_once __DIR__ . '/adminalerts.php';
            AdminAlerts::push('otp_tpl', $title, $body, '/admin/otp.php', '🔐', 'otp_tpl:' . date('Ymd'));
        } catch (Throwable $e) {
        }
    }

    /* -----------------------------------------------------------------
     *  Numbers
     * ----------------------------------------------------------------- */

    /**
     * The whole WhatsApp number (no +): 91XXXXXXXXXX or 977XXXXXXXXXX. $country
     * ('IN'/'NP'/'91'/'977') decides a bare 10-digit number; without it a bare
     * number is India (the old default). '' = not a number we can send to.
     */
    public static function intl(string $phone, string $country = ''): string
    {
        $d = preg_replace('/\D/', '', $phone) ?? '';
        if (str_starts_with($d, '00')) {
            $d = substr($d, 2);
        }
        if (strlen($d) === 13 && str_starts_with($d, '977')) {
            return $d;
        }
        if (strlen($d) === 12 && str_starts_with($d, '91')) {
            return $d;
        }
        $d = ltrim($d, '0');
        if (strlen($d) !== 10) {
            return '';
        }
        $c = strtoupper(trim($country));
        return ($c === 'NP' || $c === '977' ? '977' : '91') . $d;
    }

    public static function mask(string $intl): string
    {
        $d = preg_replace('/\D/', '', $intl) ?? '';
        return strlen($d) < 6 ? str_repeat('•', strlen($d)) : substr($d, 0, strlen($d) - 8) . '••••' . substr($d, -4);
    }

    /* -----------------------------------------------------------------
     *  Delivery
     * ----------------------------------------------------------------- */

    /**
     * Send one code. Never stores or logs the code.
     *
     * @param string $audience 'customer' | 'staff' | 'test' (for the log only)
     * @param bool   $force    the admin "send test OTP" button: try every
     *                         channel even when AiSensy's plan looks inactive
     * @param list<string>|null $only  the test button: just these channels (no SMS)
     * @return array{sent: bool, channel: string, tried: list<array{channel: string, ok: bool, error: string}>}
     */
    public static function deliver(string $intl, string $code, string $audience = 'customer', string $subject = '', bool $force = false, ?array $only = null): array
    {
        $tried = [];
        $intl  = self::intl($intl);
        $code  = preg_replace('/\D/', '', $code) ?? '';
        if ($intl === '' || $code === '') {
            self::log('send_failed', $audience, $intl, '', 'bad number', $subject);
            return ['sent' => false, 'channel' => '', 'tried' => []];
        }
        foreach ($only ?? self::order() as $ch) {
            $r = self::sendVia($ch, $intl, $code, $force);
            $tried[] = ['channel' => $ch, 'ok' => $r['success'], 'error' => mb_substr((string) ($r['error'] ?? ''), 0, 160)];
            if ($r['success']) {
                self::log('sent', $audience, $intl, $ch, '', $subject);
                return ['sent' => true, 'channel' => $ch, 'tried' => $tried];
            }
        }
        // Last resort: SMS when the office has it on (the SMS driver says whether it went).
        if ($only === null && Settings::getBool('sms_send_otp', false) && self::$sendHook === null) {
            try {
                require_once __DIR__ . '/notify.php';
                $p10  = substr($intl, -10);
                $hint = str_starts_with($intl, '977') ? 'NP' : 'IN';
                // 1 Dec 2026 (otp2): the last line lets Android Chrome read the code by itself (WebOTP)
                $host = (string) parse_url((string) (defined('APP_URL') ? APP_URL : ''), PHP_URL_HOST);
                $sms  = self::text($code) . ($host !== '' ? "

@" . $host . ' #' . $code : '');
                $ok   = Notify::sms($p10, $sms, $hint) === true;
                $tried[] = ['channel' => 'sms', 'ok' => $ok, 'error' => $ok ? '' : 'sms off / refused'];
                if ($ok) {
                    self::log('sent', $audience, $intl, 'sms', '', $subject);
                    return ['sent' => true, 'channel' => 'sms', 'tried' => $tried];
                }
            } catch (Throwable $e) {
                $tried[] = ['channel' => 'sms', 'ok' => false, 'error' => 'sms error'];
            }
        }
        $why = implode('; ', array_map(static fn(array $t): string => $t['channel'] . ': ' . ($t['error'] !== '' ? $t['error'] : 'no'), $tried));
        self::log('send_failed', $audience, $intl, '', $why, $subject);
        try {
            Logger::warning('Login code not delivered on any channel', ['to' => self::mask($intl), 'why' => mb_substr($why, 0, 240)], 'otp');
        } catch (Throwable $e) {
        }
        return ['sent' => false, 'channel' => '', 'tried' => $tried];
    }

    /** The code message for text channels (free window / SMS). */
    public static function text(string $code): string
    {
        $company = Settings::getString('company_name', defined('APP_NAME') ? APP_NAME : 'S Hari Global');
        return $company . ' लगइन कोड: ' . $code . "\n"
             . self::expiryMinutes() . ' मिनेट सम्म मान्य। यो कोड कसैलाई नबताउनुहोस्।'
             . "\nLogin code " . $code . ' - do not share it.';
    }

    /** @return array{success: bool, error: string} */
    private static function sendVia(string $channel, string $intl, string $code, bool $force): array
    {
        if (self::$sendHook !== null) {
            $r = (self::$sendHook)($channel, $intl, $code);
            return ['success' => !empty($r['success']), 'error' => (string) ($r['error'] ?? '')];
        }
        try {
            if ($channel === 'aisensy') {
                if (!Settings::getBool('otp_aisensy_on', true)) {
                    return ['success' => false, 'error' => 'AiSensy OTP off'];
                }
                if (!class_exists('AiSensyAPI')) {
                    require_once ROOT_PATH . '/whatsapp/aisensy.php';
                }
                if (!AiSensyAPI::enabled()) {
                    return ['success' => false, 'error' => 'no AiSensy API key'];
                }
                if (!$force && !self::aisensyPlanMaybeActive()) {
                    return ['success' => false, 'error' => 'AiSensy plan not active'];
                }
                $r = AiSensyAPI::sendAuthCode($intl, $code, self::aisensyTemplate());
                return ['success' => (bool) $r['success'], 'error' => (string) $r['error']];
            }
            if ($channel === 'meta') {
                if (!Settings::getBool('wa_auth_otp_on', true)) {
                    return ['success' => false, 'error' => 'Meta auth template off'];
                }
                require_once __DIR__ . '/waauthotp.php';
                $r = WaAuthOtp::send($intl, $code);
                return ['success' => (bool) $r['success'], 'error' => (string) $r['error']];
            }
            if ($channel === 'free') {
                require_once __DIR__ . '/waroute.php';
                $r = WaRoute::freeFirst($intl, self::text($code), null, 'otp', ['country' => str_starts_with($intl, '977') ? 'NP' : 'IN']);
                if ($r === null) {
                    return ['success' => false, 'error' => 'no open 24 h window'];
                }
                return ['success' => (bool) $r['success'], 'error' => (string) ($r['error'] ?? '')];
            }
        } catch (Throwable $e) {
            return ['success' => false, 'error' => mb_substr($e->getMessage(), 0, 120)];
        }
        return ['success' => false, 'error' => 'unknown channel'];
    }

    /**
     * AiSensyAuto probes the plan every ~30 min. A probe in the last 2 hours that
     * said "no active plan" skips AiSensy (saves a slow refused call per code);
     * no probe yet, an old probe, or an active plan = try it.
     */
    public static function aisensyPlanMaybeActive(): bool
    {
        try {
            if (!is_file(__DIR__ . '/aisensyauto.php')) {
                return true;
            }
            require_once __DIR__ . '/aisensyauto.php';
            $s = AiSensyAuto::state();
            if ($s['active']) {
                return true;
            }
            return $s['probe_at'] <= 0 || $s['probe_at'] < time() - 7200;
        } catch (Throwable $e) {
            return true;
        }
    }

    /* -----------------------------------------------------------------
     *  Audit log (otp_log) — never the code
     * ----------------------------------------------------------------- */

    public static function ensureLog(): bool
    {
        if (self::$logReady !== null) {
            return self::$logReady;
        }
        try {
            Database::query(
                "CREATE TABLE IF NOT EXISTS otp_log (
                    id         BIGINT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
                    created_at DATETIME        NOT NULL,
                    event      VARCHAR(24)     NOT NULL,
                    audience   VARCHAR(12)     NOT NULL DEFAULT 'customer',
                    subject    VARCHAR(40)     NULL,
                    phone_mask VARCHAR(20)     NULL,
                    phone_hash CHAR(64)        NULL,
                    channel    VARCHAR(12)     NULL,
                    ip         VARCHAR(45)     NULL,
                    detail     VARCHAR(255)    NULL,
                    KEY idx_otp_log_at (created_at),
                    KEY idx_otp_log_phone (phone_hash, created_at)
                ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci"
            );
            self::$logReady = true;
        } catch (Throwable $e) {
            self::$logReady = false;
        }
        return self::$logReady;
    }

    /**
     * One audit line. $event: sent | send_failed | verified | bad_code | trusted_skip
     * | device_trusted | device_revoked | fail_open | test_sent.
     */
    public static function log(string $event, string $audience, string $intl, string $channel = '', string $detail = '', string $subject = ''): void
    {
        try {
            if (!self::ensureLog()) {
                return;
            }
            $d = preg_replace('/\D/', '', $intl) ?? '';
            Database::insert('otp_log', [
                'created_at' => date('Y-m-d H:i:s'),
                'event'      => mb_substr($event, 0, 24),
                'audience'   => mb_substr($audience, 0, 12),
                'subject'    => $subject !== '' ? mb_substr($subject, 0, 40) : null,
                'phone_mask' => $d !== '' ? self::mask($d) : null,
                'phone_hash' => $d !== '' ? hash('sha256', 'otp|' . $d) : null,
                'channel'    => $channel !== '' ? mb_substr($channel, 0, 12) : null,
                'ip'         => mb_substr(Security::clientIp(), 0, 45),
                // a stray 4-8 digit run in an error text is masked too — never a code in this table
                'detail'     => $detail !== '' ? mb_substr(preg_replace('/(?<!\d)\d{4,8}(?!\d)/', '••••', $detail) ?? '', 0, 255) : null,
            ]);
        } catch (Throwable $e) {
            // the log must never break a sign-in
        }
    }

    /** @return list<array<string, mixed>> */
    public static function recent(int $limit = 60): array
    {
        if (!self::ensureLog()) {
            return [];
        }
        $limit = max(1, min(500, $limit));
        return Database::fetchAll('SELECT * FROM otp_log ORDER BY id DESC LIMIT ' . $limit);
    }

    /** Counts of the last 24 h: event => n, plus 'by_channel' => [channel => n sent]. @return array<string, mixed> */
    public static function stats24h(): array
    {
        $out = ['by_channel' => []];
        if (!self::ensureLog()) {
            return $out;
        }
        $since = date('Y-m-d H:i:s', time() - 86400);
        foreach (Database::fetchAll('SELECT event, COUNT(*) n FROM otp_log WHERE created_at >= :s GROUP BY event', ['s' => $since]) as $r) {
            $out[(string) $r['event']] = (int) $r['n'];
        }
        foreach (Database::fetchAll("SELECT channel, COUNT(*) n FROM otp_log WHERE created_at >= :s AND event IN ('sent','test_sent') AND channel IS NOT NULL GROUP BY channel", ['s' => $since]) as $r) {
            $out['by_channel'][(string) $r['channel']] = (int) $r['n'];
        }
        return $out;
    }

    /** Drop log lines older than $days (default 180). */
    public static function prune(int $days = 180): int
    {
        if (!self::ensureLog()) {
            return 0;
        }
        try {
            return Database::run('DELETE FROM otp_log WHERE created_at < :c', ['c' => date('Y-m-d H:i:s', time() - max(7, $days) * 86400)]);
        } catch (Throwable $e) {
            return 0;
        }
    }
}
