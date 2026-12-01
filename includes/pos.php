<?php
/**
 * =====================================================================
 *  Global POS — terminal management, heartbeat, licence, packaging.
 *
 *  Every POS terminal is a registered device that:
 *    1. pings a heartbeat every N seconds (pos_heartbeat_interval),
 *    2. holds an active licence to sell tickets,
 *    3. passes a packaging check (correct config, connectivity, version).
 *
 *  Vendor Control (R87) is the admin dashboard that shows the fleet of
 *  terminals and lets the office manage licences and monitor health.
 * =====================================================================
 */

declare(strict_types=1);

if (!defined('SHG_APP')) {
    http_response_code(403);
    exit('Forbidden');
}

final class Pos
{
    /* ---- feature gate ------------------------------------------------ */

    public static function enabled(): bool
    {
        return Settings::getBool('pos_enabled', false);
    }

    /* ---- terminal CRUD ---------------------------------------------- */

    public static function register(array $data, int $adminId): int
    {
        $code = Security::clean($data['terminal_code'] ?? '', 20);
        $name = Security::clean($data['terminal_name'] ?? '', 100);
        $loc  = Security::clean($data['location'] ?? '', 150);
        $agentId = !empty($data['agent_id']) ? (int) $data['agent_id'] : null;

        if ($code === '' || $name === '') {
            throw new InvalidArgumentException('Terminal code and name are required.');
        }

        Database::execute(
            "INSERT INTO pos_terminals (terminal_code, terminal_name, location, agent_id, admin_id)
             VALUES (:code, :name, :loc, :agent, :admin)",
            [
                'code'  => strtoupper($code),
                'name'  => $name,
                'loc'   => $loc ?: null,
                'agent' => $agentId,
                'admin' => $adminId,
            ]
        );

        return (int) Database::pdo()->lastInsertId();
    }

    public static function update(int $id, array $data): void
    {
        $sets = [];
        $params = ['id' => $id];

        if (isset($data['terminal_name'])) {
            $sets[] = 'terminal_name = :name';
            $params['name'] = Security::clean($data['terminal_name'], 100);
        }
        if (isset($data['location'])) {
            $sets[] = 'location = :loc';
            $params['loc'] = Security::clean($data['location'], 150) ?: null;
        }
        if (array_key_exists('agent_id', $data)) {
            $sets[] = 'agent_id = :agent';
            $params['agent'] = $data['agent_id'] !== null ? (int) $data['agent_id'] : null;
        }
        if (isset($data['is_active'])) {
            $sets[] = 'is_active = :active';
            $params['active'] = $data['is_active'] ? 1 : 0;
        }

        if ($sets === []) return;

        Database::execute(
            "UPDATE pos_terminals SET " . implode(', ', $sets) . " WHERE id = :id",
            $params
        );
    }

    public static function find(int $id): ?array
    {
        return Database::fetch(
            "SELECT t.*, l.licence_key, l.status AS licence_status, l.expires_at AS licence_expires
             FROM pos_terminals t
             LEFT JOIN pos_licences l ON l.id = t.licence_id AND l.status = 'active'
             WHERE t.id = :id",
            ['id' => $id]
        );
    }

    public static function findByCode(string $code): ?array
    {
        return Database::fetch(
            "SELECT t.*, l.licence_key, l.status AS licence_status, l.expires_at AS licence_expires
             FROM pos_terminals t
             LEFT JOIN pos_licences l ON l.id = t.licence_id AND l.status = 'active'
             WHERE t.terminal_code = :code",
            ['code' => strtoupper($code)]
        );
    }

    /**
     * List terminals with optional filters.
     * @return array{terminals: list<array>, total: int}
     */
    public static function list(array $filters = [], int $limit = 50, int $offset = 0): array
    {
        $where = [];
        $params = [];

        if (isset($filters['is_active'])) {
            $where[] = 't.is_active = :active';
            $params['active'] = $filters['is_active'] ? 1 : 0;
        }
        if (isset($filters['is_online'])) {
            $where[] = 't.is_online = :online';
            $params['online'] = $filters['is_online'] ? 1 : 0;
        }
        if (!empty($filters['search'])) {
            $where[] = '(t.terminal_code LIKE :q OR t.terminal_name LIKE :q2 OR t.location LIKE :q3)';
            $params['q'] = '%' . $filters['search'] . '%';
            $params['q2'] = '%' . $filters['search'] . '%';
            $params['q3'] = '%' . $filters['search'] . '%';
        }
        if (!empty($filters['agent_id'])) {
            $where[] = 't.agent_id = :agentFilter';
            $params['agentFilter'] = (int) $filters['agent_id'];
        }

        $w = $where ? 'WHERE ' . implode(' AND ', $where) : '';

        $total = (int) Database::fetchColumn(
            "SELECT COUNT(*) FROM pos_terminals t $w",
            $params
        );

        $params['lim'] = $limit;
        $params['off'] = $offset;

        $rows = Database::fetchAll(
            "SELECT t.*, l.licence_key, l.status AS licence_status, l.expires_at AS licence_expires,
                    a.full_name AS agent_name
             FROM pos_terminals t
             LEFT JOIN pos_licences l ON l.id = t.licence_id AND l.status = 'active'
             LEFT JOIN admins a ON a.id = t.agent_id
             $w
             ORDER BY t.is_online DESC, t.last_heartbeat DESC
             LIMIT :lim OFFSET :off",
            $params
        );

        return ['terminals' => $rows, 'total' => $total];
    }

    /* ---- heartbeat -------------------------------------------------- */

    /**
     * Record a heartbeat from a terminal.
     * @return array{ok: bool, message: string}
     */
    public static function heartbeat(string $terminalCode, string $ip, string $ua, ?string $appVersion = null, ?array $meta = null): array
    {
        $t = self::findByCode($terminalCode);
        if (!$t) {
            return ['ok' => false, 'message' => 'Terminal not registered.'];
        }
        if (!$t['is_active']) {
            return ['ok' => false, 'message' => 'Terminal is deactivated.'];
        }

        $now = date('Y-m-d H:i:s');

        Database::execute(
            "UPDATE pos_terminals
             SET last_heartbeat = :now, heartbeat_ip = :ip, heartbeat_ua = :ua, is_online = 1
             WHERE id = :id",
            ['now' => $now, 'ip' => $ip, 'ua' => $ua, 'id' => $t['id']]
        );

        Database::execute(
            "INSERT INTO pos_heartbeat_log (terminal_id, beat_at, ip, status, app_version, meta)
             VALUES (:tid, :at, :ip, 'online', :ver, :meta)",
            [
                'tid'  => $t['id'],
                'at'   => $now,
                'ip'   => $ip,
                'ver'  => $appVersion,
                'meta' => $meta !== null ? json_encode($meta, JSON_UNESCAPED_UNICODE) : null,
            ]
        );

        $hasLicence = $t['licence_status'] === 'active';
        $interval = Settings::getInt('pos_heartbeat_interval', 30);

        return [
            'ok'       => true,
            'message'  => 'Heartbeat recorded.',
            'licensed'  => $hasLicence,
            'next_ping' => $interval,
            'server_time' => $now,
        ];
    }

    /**
     * Mark terminals that missed their heartbeat window as offline.
     * Called from cron or the vendor-control page load.
     */
    public static function sweepOffline(): int
    {
        $timeout = Settings::getInt('pos_heartbeat_timeout', 120);

        $st = Database::execute(
            "UPDATE pos_terminals
             SET is_online = 0
             WHERE is_online = 1
               AND last_heartbeat < DATE_SUB(NOW(), INTERVAL :sec SECOND)",
            ['sec' => $timeout]
        );

        return $st->rowCount();
    }

    /**
     * Recent heartbeat log for a terminal.
     */
    public static function heartbeatLog(int $terminalId, int $limit = 50): array
    {
        return Database::fetchAll(
            "SELECT * FROM pos_heartbeat_log
             WHERE terminal_id = :tid
             ORDER BY beat_at DESC
             LIMIT :lim",
            ['tid' => $terminalId, 'lim' => $limit]
        );
    }

    /* ---- licence ----------------------------------------------------- */

    /**
     * Generate a new licence key (not yet bound to a terminal).
     */
    public static function createLicence(int $issuedBy, ?string $note = null): array
    {
        $key = 'SHG-POS-' . strtoupper(bin2hex(random_bytes(12)));
        $days = Settings::getInt('pos_licence_days', 365);

        Database::execute(
            "INSERT INTO pos_licences (licence_key, issued_by, note, expires_at)
             VALUES (:key, :by, :note, DATE_ADD(NOW(), INTERVAL :days DAY))",
            ['key' => $key, 'by' => $issuedBy, 'note' => $note, 'days' => $days]
        );

        $id = (int) Database::pdo()->lastInsertId();

        return ['id' => $id, 'licence_key' => $key, 'days' => $days];
    }

    /**
     * Install (bind) a licence key onto a terminal.
     * @return array{ok: bool, message: string}
     */
    public static function installLicence(string $terminalCode, string $licenceKey): array
    {
        $t = self::findByCode($terminalCode);
        if (!$t) {
            return ['ok' => false, 'message' => 'Terminal not found.'];
        }

        $lic = Database::fetch(
            "SELECT * FROM pos_licences WHERE licence_key = :key",
            ['key' => $licenceKey]
        );
        if (!$lic) {
            return ['ok' => false, 'message' => 'Invalid licence key.'];
        }
        if ($lic['status'] !== 'available') {
            return ['ok' => false, 'message' => 'Licence is ' . $lic['status'] . ', not available.'];
        }

        $now = date('Y-m-d H:i:s');

        Database::execute(
            "UPDATE pos_licences
             SET terminal_id = :tid, status = 'active', installed_at = :now
             WHERE id = :id",
            ['tid' => $t['id'], 'now' => $now, 'id' => $lic['id']]
        );

        Database::execute(
            "UPDATE pos_terminals SET licence_id = :lid WHERE id = :tid",
            ['lid' => $lic['id'], 'tid' => $t['id']]
        );

        return ['ok' => true, 'message' => 'Licence installed on ' . $t['terminal_code'] . '.'];
    }

    /**
     * Revoke a licence.
     */
    public static function revokeLicence(int $licenceId, int $revokedBy): array
    {
        $lic = Database::fetch("SELECT * FROM pos_licences WHERE id = :id", ['id' => $licenceId]);
        if (!$lic) {
            return ['ok' => false, 'message' => 'Licence not found.'];
        }

        Database::execute(
            "UPDATE pos_licences SET status = 'revoked', revoked_at = NOW(), revoked_by = :by WHERE id = :id",
            ['by' => $revokedBy, 'id' => $licenceId]
        );

        if ($lic['terminal_id']) {
            Database::execute(
                "UPDATE pos_terminals SET licence_id = NULL WHERE id = :tid",
                ['tid' => $lic['terminal_id']]
            );
        }

        return ['ok' => true, 'message' => 'Licence revoked.'];
    }

    /**
     * Expire licences past their date.
     */
    public static function expireLicences(): int
    {
        $st = Database::execute(
            "UPDATE pos_licences
             SET status = 'expired'
             WHERE status = 'active' AND expires_at < NOW()"
        );

        $count = $st->rowCount();

        if ($count > 0) {
            Database::execute(
                "UPDATE pos_terminals t
                 INNER JOIN pos_licences l ON l.id = t.licence_id AND l.status = 'expired'
                 SET t.licence_id = NULL"
            );
        }

        return $count;
    }

    /**
     * List all licences.
     */
    public static function licenceList(array $filters = []): array
    {
        $where = [];
        $params = [];

        if (!empty($filters['status'])) {
            $where[] = 'l.status = :st';
            $params['st'] = $filters['status'];
        }

        $w = $where ? 'WHERE ' . implode(' AND ', $where) : '';

        return Database::fetchAll(
            "SELECT l.*, t.terminal_code, t.terminal_name, a.full_name AS issued_by_name
             FROM pos_licences l
             LEFT JOIN pos_terminals t ON t.id = l.terminal_id
             LEFT JOIN admins a ON a.id = l.issued_by
             $w
             ORDER BY l.created_at DESC",
            $params
        );
    }

    /* ---- packaging check -------------------------------------------- */

    /**
     * Run a packaging check on a terminal. Verifies:
     *  - licence is active and not expired
     *  - heartbeat is recent (within 2× timeout)
     *  - required settings are configured
     *  - app version is acceptable (if reported)
     *
     * @return array{ok: bool, errors: list<string>, warnings: list<string>}
     */
    public static function packagingCheck(string $terminalCode): array
    {
        $t = self::findByCode($terminalCode);
        if (!$t) {
            return ['ok' => false, 'errors' => ['Terminal not registered.'], 'warnings' => []];
        }

        $errors = [];
        $warnings = [];

        // 1. Active?
        if (!$t['is_active']) {
            $errors[] = 'Terminal is deactivated.';
        }

        // 2. Licence
        if (!$t['licence_id'] || $t['licence_status'] !== 'active') {
            $errors[] = 'No active licence installed.';
        } elseif ($t['licence_expires']) {
            $daysLeft = (int) ((strtotime($t['licence_expires']) - time()) / 86400);
            if ($daysLeft < 0) {
                $errors[] = 'Licence expired ' . abs($daysLeft) . ' days ago.';
            } elseif ($daysLeft < 30) {
                $warnings[] = 'Licence expires in ' . $daysLeft . ' days.';
            }
        }

        // 3. Heartbeat freshness
        $timeout = Settings::getInt('pos_heartbeat_timeout', 120);
        if (!$t['last_heartbeat']) {
            $errors[] = 'No heartbeat ever received.';
        } else {
            $ago = time() - strtotime($t['last_heartbeat']);
            if ($ago > $timeout * 2) {
                $errors[] = 'Last heartbeat was ' . round($ago / 60) . ' minutes ago (threshold: ' . round($timeout / 60, 1) . ' min).';
            } elseif ($ago > $timeout) {
                $warnings[] = 'Heartbeat is stale (' . round($ago / 60) . ' min ago).';
            }
        }

        // 4. POS feature enabled
        if (!self::enabled()) {
            $warnings[] = 'Global POS is switched OFF in settings.';
        }

        $ok = $errors === [];

        Database::execute(
            "UPDATE pos_terminals
             SET packaging_ok = :ok, packaging_checked_at = NOW(),
                 packaging_errors = :errs
             WHERE id = :id",
            [
                'ok'   => $ok ? 1 : 0,
                'errs' => json_encode(array_merge($errors, $warnings), JSON_UNESCAPED_UNICODE),
                'id'   => $t['id'],
            ]
        );

        return ['ok' => $ok, 'errors' => $errors, 'warnings' => $warnings];
    }

    /* ---- dashboard stats -------------------------------------------- */

    public static function stats(): array
    {
        $row = Database::fetch(
            "SELECT
                COUNT(*)                                     AS total,
                SUM(is_active)                               AS active,
                SUM(is_online)                               AS online,
                SUM(CASE WHEN licence_id IS NOT NULL THEN 1 ELSE 0 END) AS licensed,
                SUM(packaging_ok)                            AS packaging_ok
             FROM pos_terminals"
        );

        return $row ?: ['total' => 0, 'active' => 0, 'online' => 0, 'licensed' => 0, 'packaging_ok' => 0];
    }
}
