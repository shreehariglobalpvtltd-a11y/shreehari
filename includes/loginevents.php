<?php
/**
 * =====================================================================
 *  includes/loginevents.php — one login history for customers AND staff
 *  (1 Dec 2026, otp2).
 *
 *  Owner: "login device details save ani history pachi ko lagi." Before
 *  this, customers had no per-login history at all (customer_sessions kept
 *  one remember row per phone, audit_logs only some doors) and staff history
 *  (admin_login_events) said "otp" for every WhatsApp door. One row per
 *  sign-in (and per wrong code) here:
 *
 *    who      subject customer | staff, subject_id, the number masked + hashed
 *             and its country (+91 IN / +977 NP)
 *    how      otp (WhatsApp / SMS code) | whatsapp (sent "hi" to the bot) |
 *             device (registered phone, no code) | email | passkey | facebook |
 *             quick (name + number, NOT proven) | password | pin | pattern |
 *             easy | whatsapp_hi | whatsapp_otp ...
 *    outcome  ok | bad_code | refused
 *    device   label ("Chrome on Android"), app (web / travel / manage),
 *             sha256 of the shg_dev device id, IP, IP country (only from a
 *             trusted header - see ipCountry()), short user agent
 *
 *  Never a code, never a password. Nothing here may block a sign-in: a
 *  missing table or failed write is swallowed. Rows older than
 *  login_events_days (default 365) are pruned now and then.
 * =====================================================================
 */
declare(strict_types=1);

if (!defined('SHG_APP')) {
    http_response_code(403);
    exit('Forbidden');
}

final class LoginEvents
{
    public const HOW_LABELS = [
        'otp' => 'WhatsApp कोड', 'whatsapp' => 'WhatsApp hi (बोट)', 'device' => 'दर्ता फोन (कोड बिना)',
        'email' => 'इमेल कोड', 'passkey' => 'फिंगरप्रिन्ट / Face', 'facebook' => 'Facebook + कोड',
        'quick' => 'नाम + नम्बर (कोड बिना)', 'password' => 'पासवर्ड', 'pin' => 'PIN', 'pattern' => 'प्याटर्न',
        'easy' => 'सजिलो लगइन', 'whatsapp_hi' => 'WhatsApp hi (बोट)', 'whatsapp_otp' => 'WhatsApp कोड',
        'remembered' => 'सम्झिएको फोन',
    ];

    private static ?bool $ready = null;

    private function __construct() {}

    public static function ensure(): bool
    {
        if (self::$ready !== null) {
            return self::$ready;
        }
        try {
            Database::query(
                "CREATE TABLE IF NOT EXISTS login_events (
                    id            BIGINT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
                    created_at    DATETIME        NOT NULL,
                    subject       VARCHAR(10)     NOT NULL,
                    subject_id    INT UNSIGNED    NOT NULL DEFAULT 0,
                    role          VARCHAR(20)     NULL,
                    how           VARCHAR(20)     NOT NULL,
                    outcome       VARCHAR(12)     NOT NULL DEFAULT 'ok',
                    phone_mask    VARCHAR(20)     NULL,
                    phone_hash    CHAR(64)        NULL,
                    number_cc     CHAR(2)         NULL,
                    device_hash   CHAR(64)        NULL,
                    device_label  VARCHAR(120)    NULL,
                    app           VARCHAR(20)     NULL,
                    ip            VARCHAR(45)     NULL,
                    ip_country    CHAR(2)         NULL,
                    user_agent    VARCHAR(160)    NULL,
                    KEY idx_login_events_at (created_at),
                    KEY idx_login_events_who (subject, subject_id, created_at),
                    KEY idx_login_events_phone (phone_hash, created_at)
                ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci"
            );
            self::$ready = true;
        } catch (Throwable $e) {
            self::$ready = false;
        }
        return self::$ready;
    }

    /**
     * The visitor's country from a header ONLY when the office said a proxy that sets it
     * stands in front (geo_cf_header_on, default off). nginx serves PHP directly today, so a
     * client could send any "CF-IPCountry" it likes - unverified, it is not shown as fact.
     */
    public static function ipCountry(): ?string
    {
        try {
            if (!Settings::getBool('geo_cf_header_on', false)) {
                return null;
            }
        } catch (Throwable $e) {
            return null;
        }
        $c = strtoupper(trim((string) ($_SERVER['HTTP_CF_IPCOUNTRY'] ?? '')));
        return preg_match('/^[A-Z]{2}$/', $c) === 1 && !in_array($c, ['XX', 'T1'], true) ? $c : null;
    }

    /** 'IN' / 'NP' / null from a whole or bare number (+ an optional country hint). */
    private static function numberCc(string $phone, string $hint = ''): ?string
    {
        $d = preg_replace('/\D/', '', $phone) ?? '';
        if (strlen($d) === 13 && str_starts_with($d, '977')) {
            return 'NP';
        }
        if (strlen($d) === 12 && str_starts_with($d, '91')) {
            return 'IN';
        }
        $h = strtoupper($hint);
        return $h === 'NP' || $h === '977' ? 'NP' : ($h === 'IN' || $h === '91' ? 'IN' : null);
    }

    /**
     * One row. $phone = the number the person used (bare or whole); $hint = 'IN'/'NP'/'91'/'977'.
     */
    public static function record(string $subject, int $subjectId, string $how, string $outcome = 'ok', string $phone = '', string $hint = '', string $role = ''): void
    {
        try {
            if (!in_array($subject, ['customer', 'staff'], true) || !self::ensure()) {
                return;
            }
            require_once __DIR__ . '/loginlog.php';
            $ua  = (string) ($_SERVER['HTTP_USER_AGENT'] ?? '');
            $raw = (string) ($_COOKIE[LoginLog::DEVICE_COOKIE] ?? '');
            $dev = preg_match('/^[a-f0-9]{64}$/', $raw) === 1 ? hash('sha256', $raw) : null;
            $d   = preg_replace('/\D/', '', $phone) ?? '';
            $p10 = strlen($d) >= 10 ? substr($d, -10) : '';
            $app = 'web';
            try {
                require_once __DIR__ . '/trusteddevices.php';
                $app = TrustedDevices::appName($ua);
            } catch (Throwable $e) {
            }
            Database::insert('login_events', [
                'created_at'   => date('Y-m-d H:i:s'),
                'subject'      => $subject,
                'subject_id'   => max(0, $subjectId),
                'role'         => $role !== '' ? mb_substr($role, 0, 20) : null,
                'how'          => mb_substr(preg_replace('/[^a-z0-9_]/', '', strtolower($how)) ?: 'unknown', 0, 20),
                'outcome'      => in_array($outcome, ['ok', 'bad_code', 'refused'], true) ? $outcome : 'refused',
                'phone_mask'   => $p10 !== '' ? substr($p10, 0, 2) . '••••' . substr($p10, -4) : null,
                'phone_hash'   => $p10 !== '' ? hash('sha256', 'login|' . $p10) : null,
                'number_cc'    => self::numberCc($phone, $hint),
                'device_hash'  => $dev,
                'device_label' => mb_substr(LoginLog::deviceLabel($ua), 0, 120),
                'app'          => $app,
                'ip'           => mb_substr(Security::clientIp(), 0, 45),
                'ip_country'   => self::ipCountry(),
                'user_agent'   => $ua !== '' ? mb_substr($ua, 0, 160) : null,
            ]);
            if (random_int(1, 200) === 1) {
                self::prune();
            }
        } catch (Throwable $e) {
            // a history row must never cost a sign-in
        }
    }

    /**
     * The office list, newest first.
     *
     * @param array{subject?: string, outcome?: string, phone?: string, how?: string} $f
     * @return list<array<string, mixed>>
     */
    public static function recent(array $f = [], int $limit = 200): array
    {
        if (!self::ensure()) {
            return [];
        }
        $where = [];
        $p = [];
        if (in_array($f['subject'] ?? '', ['customer', 'staff'], true)) {
            $where[] = 'e.subject = :s';
            $p['s'] = $f['subject'];
        }
        if (in_array($f['outcome'] ?? '', ['ok', 'bad_code', 'refused'], true)) {
            $where[] = 'e.outcome = :o';
            $p['o'] = $f['outcome'];
        }
        $how = preg_replace('/[^a-z0-9_]/', '', strtolower((string) ($f['how'] ?? ''))) ?? '';
        if ($how !== '') {
            $where[] = 'e.how = :h';
            $p['h'] = $how;
        }
        $d = preg_replace('/\D/', '', (string) ($f['phone'] ?? '')) ?? '';
        if (strlen($d) >= 10) {
            $where[] = 'e.phone_hash = :ph';
            $p['ph'] = hash('sha256', 'login|' . substr($d, -10));
        }
        $limit = max(1, min(1000, $limit));
        try {
            return Database::fetchAll(
                "SELECT e.*,
                        CASE WHEN e.subject = 'staff' THEN a.full_name ELSE u.full_name END AS person
                   FROM login_events e
              LEFT JOIN admins a ON e.subject = 'staff' AND a.id = e.subject_id
              LEFT JOIN users  u ON e.subject = 'customer' AND u.id = e.subject_id"
                . ($where !== [] ? ' WHERE ' . implode(' AND ', $where) : '')
                . ' ORDER BY e.id DESC LIMIT ' . $limit,
                $p
            );
        } catch (Throwable $e) {
            return [];
        }
    }

    /**
     * One person's own last sign-ins (for "My phones"): when, how, device, app - nothing else.
     *
     * @return list<array{when: string, how: string, device: string, app: string}>
     */
    public static function forSubject(string $subject, int $subjectId, int $limit = 10): array
    {
        if ($subjectId <= 0 || !self::ensure()) {
            return [];
        }
        try {
            $rows = Database::fetchAll(
                "SELECT created_at, how, device_label, app FROM login_events
                  WHERE subject = :s AND subject_id = :i AND outcome = 'ok'
                  ORDER BY id DESC LIMIT " . max(1, min(50, $limit)),
                ['s' => $subject, 'i' => $subjectId]
            );
        } catch (Throwable $e) {
            return [];
        }
        return array_map(static fn(array $r): array => [
            'when' => (string) $r['created_at'], 'how' => (string) $r['how'],
            'device' => (string) ($r['device_label'] ?? ''), 'app' => (string) ($r['app'] ?? 'web'),
        ], $rows);
    }

    public static function prune(?int $days = null): int
    {
        if (!self::ensure()) {
            return 0;
        }
        try {
            $days = $days ?? max(30, min(1825, Settings::getInt('login_events_days', 365)));
            return Database::run('DELETE FROM login_events WHERE created_at < :c', ['c' => date('Y-m-d H:i:s', time() - $days * 86400)]);
        } catch (Throwable $e) {
            return 0;
        }
    }
}
