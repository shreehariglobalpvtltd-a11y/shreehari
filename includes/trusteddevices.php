<?php
/**
 * =====================================================================
 *  includes/trusteddevices.php — "this phone is registered" (30 Nov 2026, otp1).
 *
 *  Owner: "ek choti OTP pachi device database ma save / register hos (MAC
 *  address jasto), customer, agent, admin feri feri sajilai login garun."
 *
 *  A browser or an Android app cannot read a real MAC address (Android has
 *  hidden it since 6.0; browsers never could). Instead every device already
 *  carries a random 32-byte id in cookie shg_dev (LoginLog::deviceToken —
 *  HttpOnly, 2 years). The S Hari Travel and S Hari Manage apps are TWAs of
 *  this site, so they keep that cookie in their own Chrome storage exactly
 *  as long as the app's data lives. Only its SHA-256 is stored here.
 *
 *  Deliberately NOT localStorage: inside a TWA both are wiped together by
 *  "Clear data", so it would add no lifetime - only a way for a script on
 *  the page to read the id. An HttpOnly cookie cannot be read by script.
 *
 *  After a right WhatsApp code the device is trusted for that person:
 *    customer  typing the same number on this phone signs in with no code
 *    staff     the "new device" WhatsApp code is skipped (PIN / password is
 *              still asked - this never replaces the first factor)
 *  Trust ends after otp_trust_days (default 60) without use, on "remove"
 *  by the person or the office, or when the person / office revokes all.
 *
 *  NOTHING HERE MAY BLOCK A SIGN-IN: a missing table or a failed write is
 *  swallowed and the person is simply asked for the code.
 * =====================================================================
 */
declare(strict_types=1);

if (!defined('SHG_APP')) {
    http_response_code(403);
    exit('Forbidden');
}

require_once __DIR__ . '/loginlog.php';

final class TrustedDevices
{
    public const SUBJECTS = ['customer', 'staff'];

    private static ?bool $ready = null;

    /** Tests set the device hash directly (no cookie in CLI). */
    public static ?string $deviceHashOverride = null;

    private function __construct() {}

    public static function ensure(): bool
    {
        if (self::$ready !== null) {
            return self::$ready;
        }
        try {
            Database::query(
                "CREATE TABLE IF NOT EXISTS trusted_devices (
                    id             INT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
                    subject        VARCHAR(10)  NOT NULL,
                    subject_id     INT UNSIGNED NOT NULL,
                    role           VARCHAR(20)  NULL,
                    device_hash    CHAR(64)     NOT NULL,
                    label          VARCHAR(120) NULL,
                    user_agent     VARCHAR(255) NULL,
                    app            VARCHAR(20)  NULL,
                    first_ip       VARCHAR(45)  NULL,
                    last_ip        VARCHAR(45)  NULL,
                    ip_country     CHAR(2)      NULL,
                    via            VARCHAR(20)  NOT NULL DEFAULT 'otp',
                    created_at     DATETIME     NOT NULL,
                    last_seen_at   DATETIME     NOT NULL,
                    revoked_at     DATETIME     NULL,
                    revoked_by     VARCHAR(40)  NULL,
                    revoke_reason  VARCHAR(120) NULL,
                    UNIQUE KEY uq_trusted_device (subject, subject_id, device_hash),
                    KEY idx_trusted_seen (last_seen_at),
                    KEY idx_trusted_device (device_hash)
                ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci"
            );
            self::$ready = true;
        } catch (Throwable $e) {
            self::$ready = false;
        }
        return self::$ready;
    }

    /**
     * Days a trusted device stays trusted without use (1..3650). 0 = PERMANENT until the person or
     * the office removes it (1 Dec 2026, otp3, owner: "ekchoti login vaye device permanent register").
     */
    public static function trustDays(): int
    {
        $d = Settings::getInt('otp_trust_days', 0);
        return $d <= 0 ? 0 : min(3650, $d);
    }

    /** Is a device last seen at $lastSeen past the idle window? */
    private static function idleOut(string $lastSeen): bool
    {
        $d = self::trustDays();
        return $d > 0 && strtotime($lastSeen) < time() - $d * 86400;
    }

    /** This device's hash (mints the device cookie when there is none). '' = cannot tell. */
    public static function deviceHash(): string
    {
        if (self::$deviceHashOverride !== null) {
            return self::$deviceHashOverride;
        }
        try {
            return LoginLog::deviceHash();
        } catch (Throwable $e) {
            return '';
        }
    }

    /** Which of our apps this request came from: 'travel' | 'manage' | 'driver' | 'web'. */
    public static function appName(string $ua = ''): string
    {
        $ua   = $ua !== '' ? $ua : (string) ($_SERVER['HTTP_USER_AGENT'] ?? '');
        $hdr  = strtolower((string) ($_SERVER['HTTP_X_REQUESTED_WITH'] ?? ''));
        $host = strtolower((string) ($_SERVER['HTTP_HOST'] ?? ''));
        if (str_contains($hdr, 'driver') || stripos($ua, 'SHariDriver') !== false) {
            return 'driver';
        }
        // A TWA opens as a standalone Chrome; the referrer carries android-app:// on the first load only.
        $twa = str_starts_with(strtolower((string) ($_SERVER['HTTP_REFERER'] ?? '')), 'android-app://');
        if ($twa || str_contains($hdr, 'shreehari')) {
            return str_contains($host, '.network') ? 'manage' : 'travel';
        }
        return 'web';
    }

    /** 1 Dec 2026 (otp2): only from a trusted proxy header (LoginEvents::ipCountry, geo_cf_header_on) - never a forgeable one. */
    private static function ipCountry(): ?string
    {
        require_once __DIR__ . '/loginevents.php';
        return LoginEvents::ipCountry();
    }

    /**
     * Trust THIS device for a person (after a right code). Re-trusting a revoked
     * row brings it back. Returns the row id (0 = could not).
     */
    public static function trust(string $subject, int $subjectId, string $role = '', string $via = 'otp'): int
    {
        if (!in_array($subject, self::SUBJECTS, true) || $subjectId <= 0 || !self::ensure()) {
            return 0;
        }
        $dev = self::deviceHash();
        if ($dev === '') {
            return 0;
        }
        try {
            $ua  = mb_substr((string) ($_SERVER['HTTP_USER_AGENT'] ?? ''), 0, 255);
            $ip  = mb_substr(Security::clientIp(), 0, 45);
            $now = date('Y-m-d H:i:s');
            $row = Database::fetch(
                'SELECT id FROM trusted_devices WHERE subject = :s AND subject_id = :i AND device_hash = :d LIMIT 1',
                ['s' => $subject, 'i' => $subjectId, 'd' => $dev]
            );
            $data = [
                'role'          => $role !== '' ? mb_substr($role, 0, 20) : null,
                'label'         => mb_substr(LoginLog::deviceLabel($ua), 0, 120),
                'user_agent'    => $ua !== '' ? $ua : null,
                'app'           => self::appName($ua),
                'last_ip'       => $ip,
                'ip_country'    => self::ipCountry(),
                'via'           => mb_substr(preg_replace('/[^a-z0-9_]/', '', strtolower($via)) ?: 'otp', 0, 20),
                'last_seen_at'  => $now,
                'revoked_at'    => null,
                'revoked_by'    => null,
                'revoke_reason' => null,
            ];
            if ($row !== null) {
                Database::update('trusted_devices', $data, 'id = :id', ['id' => (int) $row['id']]);
                $id = (int) $row['id'];
            } else {
                $id = Database::insert('trusted_devices', $data + [
                    'subject' => $subject, 'subject_id' => $subjectId, 'device_hash' => $dev,
                    'first_ip' => $ip, 'created_at' => $now,
                ]);
            }
            require_once __DIR__ . '/otpservice.php';
            OtpService::log('device_trusted', $subject, '', '', $data['label'] . ' · ' . $data['app'], $subject . ':' . $subjectId);
            return $id;
        } catch (Throwable $e) {
            return 0;
        }
    }

    /**
     * Is THIS device trusted for the person right now? A hit refreshes last_seen
     * (the idle window slides with use). Never mints a trust.
     */
    public static function isTrusted(string $subject, int $subjectId, bool $touch = true): bool
    {
        if (!in_array($subject, self::SUBJECTS, true) || $subjectId <= 0 || !self::ensure()) {
            return false;
        }
        $dev = self::deviceHash();
        if ($dev === '') {
            return false;
        }
        try {
            $row = Database::fetch(
                'SELECT id, last_seen_at FROM trusted_devices
                  WHERE subject = :s AND subject_id = :i AND device_hash = :d AND revoked_at IS NULL LIMIT 1',
                ['s' => $subject, 'i' => $subjectId, 'd' => $dev]
            );
            if ($row === null) {
                return false;
            }
            if (self::idleOut((string) $row['last_seen_at'])) {
                Database::update('trusted_devices', [
                    'revoked_at' => date('Y-m-d H:i:s'), 'revoked_by' => 'system', 'revoke_reason' => 'not used for ' . self::trustDays() . ' days',
                ], 'id = :id', ['id' => (int) $row['id']]);
                return false;
            }
            if ($touch) {
                Database::update('trusted_devices', [
                    'last_seen_at' => date('Y-m-d H:i:s'), 'last_ip' => mb_substr(Security::clientIp(), 0, 45),
                ], 'id = :id', ['id' => (int) $row['id']]);
            }
            return true;
        } catch (Throwable $e) {
            return false;
        }
    }

    /**
     * Devices of one person (newest use first), with 'current' = this device and
     * 'active' = trusted now. The device hash itself never leaves this class.
     *
     * @return list<array<string, mixed>>
     */
    public static function listFor(string $subject, int $subjectId, bool $withRevoked = false): array
    {
        if (!in_array($subject, self::SUBJECTS, true) || $subjectId <= 0 || !self::ensure()) {
            return [];
        }
        try {
            $rows = Database::fetchAll(
                'SELECT * FROM trusted_devices WHERE subject = :s AND subject_id = :i'
                . ($withRevoked ? '' : ' AND revoked_at IS NULL')
                . ' ORDER BY last_seen_at DESC LIMIT 50',
                ['s' => $subject, 'i' => $subjectId]
            );
            return array_map([self::class, 'present'], $rows);
        } catch (Throwable $e) {
            return [];
        }
    }

    /**
     * Every trusted device for the office screen, filtered.
     *
     * @return list<array<string, mixed>>
     */
    public static function listAll(string $subject = '', bool $withRevoked = false, int $limit = 300): array
    {
        if (!self::ensure()) {
            return [];
        }
        $where = [];
        $p = [];
        if (in_array($subject, self::SUBJECTS, true)) {
            $where[] = 't.subject = :s';
            $p['s'] = $subject;
        }
        if (!$withRevoked) {
            $where[] = 't.revoked_at IS NULL';
        }
        $limit = max(1, min(1000, $limit));
        try {
            $rows = Database::fetchAll(
                "SELECT t.*,
                        CASE WHEN t.subject = 'staff' THEN a.full_name ELSE u.full_name END AS person,
                        CASE WHEN t.subject = 'staff' THEN a.username  ELSE u.phone END AS handle
                   FROM trusted_devices t
              LEFT JOIN admins a ON t.subject = 'staff' AND a.id = t.subject_id
              LEFT JOIN users  u ON t.subject = 'customer' AND u.id = t.subject_id"
                . ($where !== [] ? ' WHERE ' . implode(' AND ', $where) : '')
                . ' ORDER BY t.last_seen_at DESC LIMIT ' . $limit,
                $p
            );
            return array_map([self::class, 'present'], $rows);
        } catch (Throwable $e) {
            return [];
        }
    }

    /** @param array<string, mixed> $r @return array<string, mixed> */
    private static function present(array $r): array
    {
        $cur = self::$deviceHashOverride ?? (string) ($_COOKIE[LoginLog::DEVICE_COOKIE] ?? '');
        if (self::$deviceHashOverride === null) {
            $cur = preg_match('/^[a-f0-9]{64}$/', $cur) === 1 ? hash('sha256', $cur) : '';
        }
        $stale = self::idleOut((string) $r['last_seen_at']);
        $out = $r;
        unset($out['device_hash'], $out['user_agent']);
        $out['id']      = (int) $r['id'];
        $out['current'] = $cur !== '' && hash_equals((string) $r['device_hash'], $cur);
        $out['active']  = $r['revoked_at'] === null && !$stale;
        $out['expires'] = self::trustDays() > 0 ? date('Y-m-d', strtotime((string) $r['last_seen_at']) + self::trustDays() * 86400) : '∞';
        return $out;
    }

    /**
     * Remove one device. $subject/$subjectId given = only if it belongs to that
     * person (self-service); null = the office (any row). True when a row changed.
     */
    public static function revoke(int $id, string $by, string $reason = 'removed', ?string $subject = null, ?int $subjectId = null): bool
    {
        if ($id <= 0 || !self::ensure()) {
            return false;
        }
        try {
            $where = 'id = :id AND revoked_at IS NULL';
            $p = ['id' => $id];
            if ($subject !== null) {
                $where .= ' AND subject = :s AND subject_id = :i';
                $p['s'] = $subject;
                $p['i'] = (int) $subjectId;
            }
            $row = Database::fetch('SELECT subject, subject_id, label FROM trusted_devices WHERE ' . $where . ' LIMIT 1', $p);
            if ($row === null) {
                return false;
            }
            $n = Database::update('trusted_devices', [
                'revoked_at' => date('Y-m-d H:i:s'), 'revoked_by' => mb_substr($by, 0, 40), 'revoke_reason' => mb_substr($reason, 0, 120),
            ], $where, $p);
            if ($n > 0) {
                require_once __DIR__ . '/otpservice.php';
                OtpService::log('device_revoked', (string) $row['subject'], '', '', (string) $row['label'] . ' · ' . $reason, $row['subject'] . ':' . $row['subject_id']);
                Logger::audit('device.revoked', (string) $row['subject'], (string) $row['subject_id'], null, ['id' => $id, 'by' => $by], 'Trusted device removed: ' . $reason);
            }
            return $n > 0;
        } catch (Throwable $e) {
            return false;
        }
    }

    /** Remove every device of one person (optionally keeping THIS one). Returns how many. */
    public static function revokeAll(string $subject, int $subjectId, string $by, string $reason = 'removed all', bool $keepThis = false): int
    {
        if (!in_array($subject, self::SUBJECTS, true) || $subjectId <= 0 || !self::ensure()) {
            return 0;
        }
        try {
            $where = 'subject = :s AND subject_id = :i AND revoked_at IS NULL';
            $p = ['s' => $subject, 'i' => $subjectId];
            $dev = $keepThis ? self::deviceHash() : '';
            if ($dev !== '') {
                $where .= ' AND device_hash <> :d';
                $p['d'] = $dev;
            }
            $n = Database::update('trusted_devices', [
                'revoked_at' => date('Y-m-d H:i:s'), 'revoked_by' => mb_substr($by, 0, 40), 'revoke_reason' => mb_substr($reason, 0, 120),
            ], $where, $p);
            if ($n > 0) {
                Logger::audit('device.revoked_all', $subject, (string) $subjectId, null, ['n' => $n, 'by' => $by], $reason);
            }
            return $n;
        } catch (Throwable $e) {
            return 0;
        }
    }

    /** Revoke rows idle longer than the window (cron / admin page housekeeping). */
    public static function expireIdle(): int
    {
        if (!self::ensure() || self::trustDays() <= 0) {
            return 0;
        }
        try {
            return Database::update('trusted_devices', [
                'revoked_at' => date('Y-m-d H:i:s'), 'revoked_by' => 'system', 'revoke_reason' => 'not used for ' . self::trustDays() . ' days',
            ], 'revoked_at IS NULL AND last_seen_at < :c', ['c' => date('Y-m-d H:i:s', time() - self::trustDays() * 86400)]);
        } catch (Throwable $e) {
            return 0;
        }
    }
}
