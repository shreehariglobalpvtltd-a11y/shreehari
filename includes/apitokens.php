<?php
/**
 * =====================================================================
 *  ApiTokens — bearer tokens for the native apps (2 Dec 2026, av1).
 *
 *  Opaque bin2hex(random_bytes(24)) tokens; only sha256 is stored - the
 *  driver_devices / customer_sessions pattern. Not JWT: a fired agent or a
 *  removed phone must stop at once, and one indexed lookup is cheap.
 *
 *    access   60 min
 *    refresh  TrustedDevices::trustDays() (setting otp_trust_days), rotated on
 *             every refresh; the previous one stays valid 60 s (a retry after a
 *             lost answer). Presenting any OLDER refresh revokes the whole row
 *             (it was copied).
 *
 *  Also the .in -> .network hand-off codes (api_handoffs): 60 s, single use,
 *  stored hashed like DriverAuth::pairCode.
 *  Bearer is issued only to Auth::otpDoorRoles() staff + customers.
 * =====================================================================
 */

declare(strict_types=1);

if (!defined('SHG_APP')) {
    http_response_code(403);
    exit('Forbidden');
}

final class ApiTokens
{
    public const ACCESS_TTL   = 3600;
    public const PREV_GRACE   = 60;
    public const HANDOFF_TTL  = 60;
    /** sec1 (3 Dec 2026): office tokens (door 'admin2fa', POST /auth/admin/token) live shorter. */
    public const ADMIN_ACCESS_TTL  = 900;
    public const ADMIN_REFRESH_TTL = 43200;

    public static function ready(): bool
    {
        static $ok = null;
        if ($ok === null) {
            try {
                $ok = Database::exists("SHOW TABLES LIKE 'api_tokens'");
            } catch (Throwable $e) {
                $ok = false;
            }
        }
        return $ok;
    }

    private static function newToken(): string
    {
        return bin2hex(random_bytes(24));
    }

    public static function refreshDays(): int
    {
        try {
            require_once __DIR__ . '/trusteddevices.php';
            $d = TrustedDevices::trustDays();
        } catch (Throwable $e) {
            $d = 0;
        }
        return $d > 0 ? $d : 60;
    }

    /**
     * Mint a token pair for a proven sign-in.
     *
     * @return array{access_token:string, refresh_token:string, token_type:string, expires_in:int, refresh_expires_in:int, token_id:int}
     */
    public static function issue(string $kind, int $subjectId, string $role, int $trustedDeviceId, string $door, int $accessTtl = 0, int $refreshTtl = 0): array
    {
        if (!in_array($kind, ['customer', 'staff'], true) || $subjectId <= 0) {
            throw new InvalidArgumentException('bad subject');
        }
        $access  = self::newToken();
        $refresh = self::newToken();
        $now = time();
        $accessTtl  = $accessTtl > 0 ? $accessTtl : self::ACCESS_TTL;
        $refreshTtl = $refreshTtl > 0 ? $refreshTtl : self::refreshDays() * 86400;
        require_once __DIR__ . '/trusteddevices.php';
        $id = Database::insert('api_tokens', [
            'subject_kind' => $kind,
            'subject_id' => $subjectId,
            'role' => $role !== '' ? mb_substr($role, 0, 20) : null,
            'trusted_device_id' => $trustedDeviceId > 0 ? $trustedDeviceId : null,
            'access_hash' => hash('sha256', $access),
            'access_expires_at' => date('Y-m-d H:i:s', $now + $accessTtl),
            'refresh_hash' => hash('sha256', $refresh),
            'refresh_expires_at' => date('Y-m-d H:i:s', $now + $refreshTtl),
            'lock_token' => bin2hex(random_bytes(24)),
            'app' => TrustedDevices::appName((string) ($_SERVER['HTTP_USER_AGENT'] ?? '')),
            'door' => in_array($door, ['staff', 'admin2fa'], true) ? $door : 'customer',
            'ip' => mb_substr(Security::clientIp(), 0, 45),
            'user_agent' => mb_substr((string) ($_SERVER['HTTP_USER_AGENT'] ?? ''), 0, 255) ?: null,
            'created_at' => date('Y-m-d H:i:s', $now),
            'last_seen_at' => date('Y-m-d H:i:s', $now),
        ]);
        return ['access_token' => $access, 'refresh_token' => $refresh, 'token_type' => 'Bearer',
            'expires_in' => $accessTtl, 'refresh_expires_in' => $refreshTtl, 'token_id' => $id];
    }

    /**
     * The live row for an access token, or null when no row has it.
     * Throws ApiV2Error TOKEN_EXPIRED / TOKEN_INVALID / DEVICE_REVOKED for a known-but-dead one.
     *
     * @return array<string, mixed>|null
     */
    public static function resolveAccess(string $token): ?array
    {
        if (!self::ready()) {
            return null;
        }
        $row = Database::fetch(
            'SELECT t.*, td.revoked_at AS device_revoked_at
               FROM api_tokens t LEFT JOIN trusted_devices td ON td.id = t.trusted_device_id
              WHERE t.access_hash = :h LIMIT 1',
            ['h' => hash('sha256', $token)]
        );
        if ($row === null) {
            return null;
        }
        if ($row['revoked_at'] !== null) {
            ApiV2::fail('TOKEN_INVALID');
        }
        if ($row['device_revoked_at'] !== null) {
            self::revoke((int) $row['id'], 'device removed');
            ApiV2::fail('DEVICE_REVOKED');
        }
        if (strtotime((string) $row['access_expires_at']) <= time()) {
            ApiV2::fail('TOKEN_EXPIRED');
        }
        if ($row['last_seen_at'] === null || time() - (int) strtotime((string) $row['last_seen_at']) > 60) {
            Database::update('api_tokens', ['last_seen_at' => date('Y-m-d H:i:s')], 'id = :id', ['id' => (int) $row['id']]);
        }
        return $row;
    }

    /**
     * Rotate: a valid refresh token gives a new pair. The previous refresh stays good for
     * PREV_GRACE seconds; anything older (or a reuse after the grace) revokes the row.
     *
     * @return array<string, mixed> issue()-shaped pair + subject_kind/subject_id/role
     */
    public static function refresh(string $refresh): array
    {
        if (!self::ready() || preg_match('/^[a-f0-9]{48}$/', $refresh) !== 1) {
            ApiV2::fail('TOKEN_INVALID');
        }
        $h = hash('sha256', $refresh);
        /* Refusals that must END the row are decided inside the transaction but written after
           it: an ApiV2Error thrown in there would roll the revoke back with everything else. */
        $out = Database::transaction(static function () use ($h): array {
            $row = Database::fetch('SELECT t.*, td.revoked_at AS device_revoked_at FROM api_tokens t
                                      LEFT JOIN trusted_devices td ON td.id = t.trusted_device_id
                                     WHERE t.refresh_hash = :h OR t.prev_refresh_hash = :p LIMIT 1 FOR UPDATE',
                ['h' => $h, 'p' => $h]);
            if ($row === null || $row['revoked_at'] !== null) {
                return ['fail' => 'TOKEN_INVALID'];
            }
            if ($row['device_revoked_at'] !== null) {
                return ['fail' => 'DEVICE_REVOKED', 'revoke' => (int) $row['id'], 'why' => 'device removed'];
            }
            $isPrev = !hash_equals((string) $row['refresh_hash'], $h);
            if ($isPrev && ($row['prev_valid_until'] === null || strtotime((string) $row['prev_valid_until']) < time())) {
                return ['fail' => 'REFRESH_REUSED', 'revoke' => (int) $row['id'], 'why' => 'refresh reuse', 'row' => $row];
            }
            if (strtotime((string) $row['refresh_expires_at']) <= time()) {
                return ['fail' => 'REFRESH_EXPIRED'];
            }
            $access  = self::newToken();
            $refresh = self::newToken();
            $now = time();
            $ttl = (string) ($row['door'] ?? '') === 'admin2fa' ? self::ADMIN_ACCESS_TTL : self::ACCESS_TTL;   // sec1
            Database::update('api_tokens', [
                'access_hash' => hash('sha256', $access),
                'access_expires_at' => date('Y-m-d H:i:s', $now + $ttl),
                // a retry with the previous one keeps working for 60 s; the one before that is dead
                'prev_refresh_hash' => $isPrev ? $row['prev_refresh_hash'] : $row['refresh_hash'],
                'prev_valid_until' => date('Y-m-d H:i:s', $now + self::PREV_GRACE),
                'refresh_hash' => hash('sha256', $refresh),
                'last_seen_at' => date('Y-m-d H:i:s', $now),
            ], 'id = :id', ['id' => (int) $row['id']]);
            $left = max(0, (int) strtotime((string) $row['refresh_expires_at']) - $now);
            return ['access_token' => $access, 'refresh_token' => $refresh, 'token_type' => 'Bearer',
                'expires_in' => $ttl, 'refresh_expires_in' => $left, 'token_id' => (int) $row['id'],
                'subject_kind' => (string) $row['subject_kind'], 'subject_id' => (int) $row['subject_id'], 'role' => (string) ($row['role'] ?? ''),
                'door' => (string) ($row['door'] ?? '')];
        });
        if (isset($out['fail'])) {
            if (!empty($out['revoke'])) {
                self::revoke((int) $out['revoke'], (string) $out['why']);
            }
            if ($out['fail'] === 'REFRESH_REUSED') {
                $r = $out['row'];
                Logger::audit('api.token_reuse', (string) $r['subject_kind'], (string) $r['subject_id'], null, ['token' => (int) $r['id']], 'old refresh token reused');
            }
            if ($out['fail'] === 'REFRESH_EXPIRED') {
                ApiV2::fail('TOKEN_EXPIRED', [], 'Refresh token expired. Sign in again.', 'लगइन समय सकियो, फेरि लगइन गर्नुहोस्।');
            }
            ApiV2::fail((string) $out['fail']);
        }
        return $out;
    }

    public static function revoke(int $id, string $reason): void
    {
        Database::run('UPDATE api_tokens SET revoked_at = :t, revoke_reason = :r WHERE id = :id AND revoked_at IS NULL',
            ['t' => date('Y-m-d H:i:s'), 'r' => mb_substr($reason, 0, 120), 'id' => $id]);
    }

    /** Every live token of a person (fired agent, password reset). */
    public static function revokeSubject(string $kind, int $subjectId, string $reason): int
    {
        if (!self::ready()) {
            return 0;
        }
        return Database::run('UPDATE api_tokens SET revoked_at = :t, revoke_reason = :r
                               WHERE subject_kind = :k AND subject_id = :i AND revoked_at IS NULL',
            ['t' => date('Y-m-d H:i:s'), 'r' => mb_substr($reason, 0, 120), 'k' => $kind, 'i' => $subjectId]);
    }

    /** Tokens bound to one trusted device (the device was removed). */
    public static function revokeDevice(int $trustedDeviceId, string $reason = 'device removed'): int
    {
        if (!self::ready() || $trustedDeviceId <= 0) {
            return 0;
        }
        return Database::run('UPDATE api_tokens SET revoked_at = :t, revoke_reason = :r WHERE trusted_device_id = :d AND revoked_at IS NULL',
            ['t' => date('Y-m-d H:i:s'), 'r' => $reason, 'd' => $trustedDeviceId]);
    }

    /* ================================================================
     *  .in -> .network hand-off (60 s, single use, hashed)
     * ================================================================ */

    public static function handoffCreate(int $adminId): string
    {
        $code = bin2hex(random_bytes(16));
        $now = time();
        Database::insert('api_handoffs', [
            'code_hash' => hash('sha256', $code), 'admin_id' => $adminId,
            'from_host' => mb_substr(strtolower((string) ($_SERVER['HTTP_HOST'] ?? '')), 0, 80),
            'ip' => mb_substr(Security::clientIp(), 0, 45),
            'created_at' => date('Y-m-d H:i:s', $now), 'expires_at' => date('Y-m-d H:i:s', $now + self::HANDOFF_TTL),
        ]);
        return $code;
    }

    /** The admin id the code was made for, once; null when used / expired / unknown. */
    public static function handoffRedeem(string $code): ?int
    {
        if (preg_match('/^[a-f0-9]{32}$/', $code) !== 1) {
            return null;
        }
        $h = hash('sha256', $code);
        $n = Database::run('UPDATE api_handoffs SET used_at = :t WHERE code_hash = :h AND used_at IS NULL AND expires_at > :n',
            ['t' => date('Y-m-d H:i:s'), 'h' => $h, 'n' => date('Y-m-d H:i:s')]);
        if ($n !== 1) {
            return null;
        }
        return (int) Database::scalar('SELECT admin_id FROM api_handoffs WHERE code_hash = :h', ['h' => $h], 0) ?: null;
    }
}
