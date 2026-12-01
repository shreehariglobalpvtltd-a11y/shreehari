<?php
/**
 * admin/phone-setup.php - "📱 फोन तयार गर्नुहोस् · Phone setup" (ops2, owner 30 Nov 2026).
 *
 * ops2 (owner 30 Nov): every clerk, agent and office user sets their phone up ONCE so the
 * call-style ring (includes/alertbus.php) really reaches them - today a pickup call, an SOS or
 * a new ticket rings only while the panel tab happens to be open, and no staff phone on live
 * has tapped "Ring on this phone" yet. Five big picture cards, Nepali first, 360 px:
 *   1 🔔 allow notifications (Notification.requestPermission)
 *   2 📳 "Ring on this phone" (the existing subscribe: SHGRing.enablePush -> api/alert-push.php)
 *   3 🔊 one tap to unlock the sound (WebAudio; "did you hear it?")
 *   4 📍 location - agents only, for "On duty" (only the browser's permission; nothing is sent)
 *   5 🧪 a TEST RING: api/alert-push.php action 'test' rings ONLY this person (src_key 'test:'),
 *        push + the in-page card; the person taps "देखेँ · Seen" to finish
 * Opened by itself once after login while the person is not ready (assets/js/admin-ring.js asks
 * GET /api/alert-push.php?setup=1, switch phone_setup_on); linked from admin/alert-settings.php.
 * It never blocks a login: "पछि · Later" goes straight on. The office readiness board is on
 * admin/alert-settings.php.
 *
 * THE CLASS AT THE TOP (StaffPhoneSetup) is shared with api/alert-push.php and
 * admin/alert-settings.php, which include this file with SHG_PHONE_SETUP_LIB defined: they get
 * the class only, the page below never runs for them. (It lives here, not in includes/, only
 * because of file ownership in the ops2 workflow - see NEEDS.)
 *
 * Storage: staff_phone_ready (database/upgrade-2026-11-30-ops2-phone-setup.sql) - one row per
 * person, written only by a test ring or "don't ask for 7 days". Missing table = everything here
 * still works, nothing is remembered, nothing opens by itself.
 * REALISTIC ONLY: every ✅ comes from the browser itself or from a row the person really answered.
 * No phone number is read, shown or sent anywhere here.
 */
declare(strict_types=1);

final class StaffPhoneSetup
{
    /** "७ दिन नसोध्नुहोस् · Don't ask for 7 days". */
    public const SKIP_DAYS = 7;

    /** The one line admin-ring.js shows (once per tab) on a browser that does not ring yet - tap = this page. */
    public const NUDGE = '📱 यो फोनमा घण्टी बजाउन यहाँ थिच्नुहोस् · Tap here: make this phone ring (phone setup)';

    /** role => [Nepali, English] (the same words as admin/alert-settings.php). */
    public const ROLE_NAMES = [
        'superadmin' => ['मालिक', 'Owner'], 'manager' => ['म्यानेजर', 'Manager'], 'operations' => ['अपरेसन', 'Operations'],
        'accountant' => ['लेखा', 'Accounts'], 'support' => ['सहयोग', 'Support'], 'official' => ['अधिकारी', 'Official'],
        'counter' => ['काउन्टर', 'Counter'], 'agent' => ['एजेन्ट', 'Agent'], 'scanner' => ['स्क्यानर', 'Scanner'],
    ];

    /** Board order: the field first - they are the ones who miss a ring. */
    private const ROLE_ORDER = ['counter' => 1, 'agent' => 2, 'support' => 3, 'operations' => 4, 'manager' => 5,
                                'official' => 6, 'accountant' => 7, 'superadmin' => 8, 'scanner' => 9];

    private static ?bool $ready = null;

    /** Forget the per-request cache (tests). */
    public static function flush(): void
    {
        self::$ready = null;
    }

    private static function boot(): void
    {
        if (!class_exists('AlertBus', false)) {
            require_once INCLUDE_PATH . '/alertbus.php';
        }
        if (!class_exists('WebPush', false)) {
            require_once INCLUDE_PATH . '/webpush.php';
        }
    }

    /** The migration has run (staff_phone_ready exists). */
    public static function ready(): bool
    {
        if (self::$ready === null) {
            try {
                Database::query('SELECT 1 FROM staff_phone_ready LIMIT 0');
                self::$ready = true;
            } catch (Throwable $e) {
                self::$ready = false;
            }
        }
        return self::$ready;
    }

    /** phone_setup_on (default ON): the page opens itself once after login, the nudge line shows. */
    public static function autoOn(): bool
    {
        try {
            return Settings::getBool('phone_setup_on', true);
        } catch (Throwable $e) {
            return false;
        }
    }

    /**
     * Can this server ring a phone at all? The alert bus, alert_push_on + push_enabled, and the
     * web push keys (or the AlertBus test sender) - the same rule as AlertBus::deliver().
     */
    public static function pushOn(): bool
    {
        try {
            self::boot();
            return AlertBus::on() && Settings::getBool('alert_push_on', true) && Settings::getBool('push_enabled', true)
                && (AlertBus::$pusher !== null || WebPush::enabled());
        } catch (Throwable $e) {
            return false;
        }
    }

    /**
     * Does this staff row get rings at all? The same door as api/alert-push.php: never a viewer;
     * the owner always; else bookings.view or payments.view by role or as the person's own extra.
     * $row: role (+ permissions: the session's array or the admins column's JSON).
     */
    public static function eligible(array $row): bool
    {
        $role = (string) ($row['role'] ?? '');
        if ($role === '' || $role === 'viewer') {
            return false;
        }
        if ($role === 'superadmin') {
            return true;
        }
        $perms = Auth::rolePermissions($role);
        $extra = jsonColumn($row['permissions'] ?? null);
        foreach (['bookings.view', 'payments.view'] as $p) {
            if (in_array($p, $perms, true) || in_array($p, $extra, true)) {
                return true;
            }
        }
        return false;
    }

    /**
     * May the signed-in person see the readiness board and ring a colleague's phone? The office
     * that runs the staff: the Settings permission or staff.manage (owner, manager, operations).
     */
    public static function mayManage(): bool
    {
        return Auth::canManageSettings() || Auth::can('staff.manage');
    }

    /** One active staff row (no phone number is ever selected here). */
    public static function staffRow(int $id): ?array
    {
        if ($id <= 0) {
            return null;
        }
        try {
            return Database::fetch('SELECT id, role, full_name, permissions FROM admins WHERE id = :i AND is_active = 1', ['i' => $id]);
        } catch (Throwable $e) {
            return null;
        }
    }

    /** @return list<int> */
    private static function ints(array $ids): array
    {
        return array_values(array_unique(array_filter(array_map('intval', $ids), static fn(int $i): bool => $i > 0)));
    }

    /**
     * How many handsets ring for each person right now: the AlertBus::ringSubs() rule (switched on
     * for the ring, still bound to that person, active, today's password) plus the push host check
     * (a stored endpoint that is no browser push service is never rung, so it does not count).
     * $ids = [] = everybody. One read.
     *
     * @return array<int, int> admin id => phones
     */
    public static function phoneCounts(array $ids = []): array
    {
        $ids = self::ints($ids);
        $out = [];
        try {
            self::boot();
            $host = AlertBus::pushHostCheckOn();
            foreach (Database::fetchAll(
                'SELECT o.admin_id, o.pw, p.endpoint, a.password_hash
                   FROM alert_push_optin o
                   JOIN push_subscriptions p ON p.endpoint_hash = o.endpoint_hash AND p.admin_id = o.admin_id AND p.is_active = 1
                   JOIN admins a ON a.id = o.admin_id AND a.is_active = 1'
                . ($ids !== [] ? ' WHERE o.admin_id IN (' . implode(',', $ids) . ')' : '') . ' LIMIT 3000'
            ) as $r) {
                if (!hash_equals(Auth::pwStamp((string) $r['password_hash']), (string) $r['pw'])) {
                    continue;                              // paused: that password was changed since
                }
                if ($host && !AlertBus::pushEndpointOk((string) $r['endpoint'])) {
                    continue;
                }
                $aid = (int) $r['admin_id'];
                $out[$aid] = ($out[$aid] ?? 0) + 1;
            }
        } catch (Throwable $e) {
            return $out;
        }
        return $out;
    }

    /**
     * Copy "Seen" of each person's newest test ring (alert_events.acked_at / ack_via) into
     * staff_phone_ready, so the board keeps it after the alert log is pruned. Only an answer by
     * that person counts (a test row is visible to its actor alone anyway). Written once per
     * answered test (last_test_ack_alert), so a status read is no write. $ids = [] = everybody.
     */
    public static function syncAcks(array $ids = []): int
    {
        if (!self::ready()) {
            return 0;
        }
        $ids = self::ints($ids);
        try {
            return Database::run(
                "UPDATE staff_phone_ready r JOIN alert_events e ON e.id = r.last_test_alert_id
                    SET r.last_test_ack_at = e.acked_at, r.last_test_ack_via = e.ack_via, r.last_test_ack_alert = e.id,
                        r.phone_ready_at = COALESCE(r.phone_ready_at, e.acked_at), r.updated_at = :u
                  WHERE e.acked_at IS NOT NULL AND e.acked_by = r.admin_id AND e.src_key LIKE 'test:%'
                    AND (r.last_test_ack_alert IS NULL OR r.last_test_ack_alert <> e.id)"
                . ($ids !== [] ? ' AND r.admin_id IN (' . implode(',', $ids) . ')' : ''),
                ['u' => date('Y-m-d H:i:s')]
            );
        } catch (Throwable $e) {
            self::warn('syncAcks failed', $e);
            return 0;
        }
    }

    /**
     * Where each of these people stands.
     *   phones   handsets that ring now (phoneCounts)
     *   test     none | waiting (the newest test still rings) | acked (the newest test was answered) | missed
     *   ready    phones >= 1, a test ring was answered, and the newest one was not missed
     *   state    ready | waiting | missed | not_tested | no_phone (the board's word)
     *
     * @return array<int, array<string, mixed>>
     */
    public static function statusOf(array $ids, ?int $now = null): array
    {
        $now = $now ?? time();
        $ids = self::ints($ids);
        if ($ids === []) {
            return [];
        }
        $rows = [];
        $open = [];
        if (self::ready()) {
            self::syncAcks($ids);
            try {
                foreach (Database::fetchAll('SELECT * FROM staff_phone_ready WHERE admin_id IN (' . implode(',', $ids) . ')') as $r) {
                    $rows[(int) $r['admin_id']] = $r;
                }
                $aids = self::ints(array_map(static fn(array $r): int => (int) ($r['last_test_alert_id'] ?? 0), $rows));
                if ($aids !== []) {
                    foreach (Database::fetchAll(
                        'SELECT id FROM alert_events WHERE id IN (' . implode(',', $aids) . ') AND ring = 1 AND acked_at IS NULL AND ring_until > :n',
                        ['n' => date('Y-m-d H:i:s', $now)]
                    ) as $o) {
                        $open[(int) $o['id']] = true;
                    }
                }
            } catch (Throwable $e) {
                self::warn('status read failed', $e);
            }
        }
        $phones = self::phoneCounts($ids);
        $out = [];
        foreach ($ids as $id) {
            $r    = $rows[$id] ?? null;
            $sent = isset($r['last_test_sent_at']) ? (string) $r['last_test_sent_at'] : null;
            $ack  = isset($r['last_test_ack_at']) ? (string) $r['last_test_ack_at'] : null;
            $tid  = (int) ($r['last_test_alert_id'] ?? 0);
            /* the newest test is answered when the Seen we copied belongs to that very ring */
            $test = $sent === null ? 'none'
                : (($tid > 0 && (int) ($r['last_test_ack_alert'] ?? 0) === $tid) ? 'acked' : (isset($open[$tid]) ? 'waiting' : 'missed'));
            $n     = (int) ($phones[$id] ?? 0);
            $ready = $n > 0 && $ack !== null && $test !== 'missed';
            $out[$id] = [
                'id'        => $id,
                'phones'    => $n,
                'test'      => $test,
                'testId'    => $tid,
                'sentAt'    => $sent,
                'sentBy'    => isset($r['last_test_sent_by']) ? (int) $r['last_test_sent_by'] : null,
                'ackAt'     => $ack,
                'ackVia'    => isset($r['last_test_ack_via']) ? (string) $r['last_test_ack_via'] : null,
                'ackLabel'  => $ack !== null ? formatDate($ack, 'j M, g:i A') : '',
                'sentLabel' => $sent !== null ? formatDate($sent, 'j M, g:i A') : '',
                'readyAt'   => isset($r['phone_ready_at']) ? (string) $r['phone_ready_at'] : null,
                'skipUntil' => isset($r['skip_until']) ? (string) $r['skip_until'] : null,
                'ready'     => $ready,
                'state'     => $n === 0 ? 'no_phone'
                    : ($ready ? 'ready' : ($test === 'waiting' ? 'waiting' : ($test === 'missed' ? 'missed' : 'not_tested'))),
                'table'     => self::ready(),
            ];
        }
        return $out;
    }

    /** @return array<string, mixed> statusOf() for one person */
    public static function status(int $id, ?int $now = null): array
    {
        return self::statusOf([$id], $now)[$id] ?? [
            'id' => $id, 'phones' => 0, 'test' => 'none', 'testId' => 0, 'sentAt' => null, 'sentBy' => null, 'ackAt' => null,
            'ackVia' => null, 'ackLabel' => '', 'sentLabel' => '', 'readyAt' => null, 'skipUntil' => null, 'ready' => false,
            'state' => 'no_phone', 'table' => self::ready(),
        ];
    }

    /**
     * One test ring of THIS person (the step-5 poll and the board's poll): answered? still ringing?
     * null when that alert is not a test ring of $forId - nobody reads another person's alerts here.
     *
     * @return array{acked: bool, ackVia: ?string, ackLabel: string, open: bool}|null
     */
    public static function alertState(int $alertId, int $forId, ?int $now = null): ?array
    {
        if ($alertId <= 0 || $forId <= 0) {
            return null;
        }
        try {
            $r = Database::fetch(
                'SELECT id, ring, ring_until, acked_at, acked_by, ack_via FROM alert_events
                  WHERE id = :i AND actor_admin_id = :a AND src_key LIKE :k',
                ['i' => $alertId, 'a' => $forId, 'k' => 'test:' . $forId . ':%']
            );
        } catch (Throwable $e) {
            return null;
        }
        if ($r === null) {
            return null;
        }
        $acked = $r['acked_at'] !== null && (int) ($r['acked_by'] ?? 0) === $forId;
        return [
            'acked'    => $acked,
            'ackVia'   => $acked ? (string) ($r['ack_via'] ?? '') : null,
            'ackLabel' => $acked ? formatDate((string) $r['acked_at'], 'g:i A') : '',
            'open'     => !$acked && (int) $r['ring'] === 1 && $r['ring_until'] !== null
                          && strtotime((string) $r['ring_until']) > ($now ?? time()),
        ];
    }

    /**
     * Should the page open by itself for this person now? Only once per sign-in (the page marks the
     * session when it is shown), only while this person is not ready, never during "don't ask",
     * never when the switch, the table or the server's push is off. $st = status() already read.
     * Never throws.
     */
    public static function need(array $admin, ?int $now = null, ?array $st = null): bool
    {
        try {
            $now = $now ?? time();
            $id  = (int) ($admin['id'] ?? 0);
            if ($id <= 0 || !self::autoOn() || !self::ready() || !self::eligible($admin) || !self::pushOn()) {
                return false;
            }
            if (!empty($_SESSION[ADMIN_SESSION_KEY]['ps_open'])) {
                return false;                              // already shown in this sign-in
            }
            $st = ($st !== null && (int) ($st['id'] ?? 0) === $id) ? $st : self::status($id, $now);
            if ($st['ready']) {
                return false;
            }
            return !($st['skipUntil'] !== null && (int) strtotime((string) $st['skipUntil']) > $now);
        } catch (Throwable $e) {
            return false;
        }
    }

    /** The page was shown in this sign-in: it never opens by itself again until the next one. */
    public static function markShown(?int $now = null): void
    {
        if (isset($_SESSION[ADMIN_SESSION_KEY]) && is_array($_SESSION[ADMIN_SESSION_KEY])) {
            $_SESSION[ADMIN_SESSION_KEY]['ps_open'] = $now ?? time();
        }
    }

    /** "Don't ask for 7 days": no opening by itself before then (the page and the nudge stay). */
    public static function skip(int $adminId, int $days = self::SKIP_DAYS, ?int $now = null): ?string
    {
        if ($adminId <= 0 || !self::ready()) {
            return null;
        }
        $now   = $now ?? time();
        $until = date('Y-m-d H:i:s', $now + max(1, min(30, $days)) * 86400);
        try {
            Database::query(
                'INSERT INTO staff_phone_ready (admin_id, skip_until, updated_at) VALUES (:a, :s, :u)
                 ON DUPLICATE KEY UPDATE skip_until = VALUES(skip_until), updated_at = VALUES(updated_at)',
                ['a' => $adminId, 's' => $until, 'u' => date('Y-m-d H:i:s', $now)]
            );
            return $until;
        } catch (Throwable $e) {
            self::warn('skip failed', $e);
            return null;
        }
    }

    /**
     * Ring ONE person's phone(s) and open panel as a test: the AlertBus test path (src_key
     * 'test:<id>:...' - AlertBus::visibleTo() shows it to that person alone, it is never sent to
     * the office WhatsApp, and its own "Seen" ends it), pushed at once to that person only
     * (AlertBus::$recipients = this one person, like AlertBus::test()). Rides the LOUD
     * 'pickup_call' event so it rings through quiet hours, like the pickup calls it stands for.
     * A self test rings one slot ('once'); a test from the office repeats like a real alert.
     * $target / $by: id, role, full_name (+ permissions). No phone number is put anywhere.
     *
     * @return array{ok: bool, why?: string, detail: string, id?: int, pushed?: int, phones?: int, pushOn?: bool, recorded?: bool, self?: bool}
     */
    public static function sendTest(array $target, array $by, ?int $now = null): array
    {
        try {
            self::boot();
            $now = $now ?? time();
            $tid = (int) ($target['id'] ?? 0);
            $bid = (int) ($by['id'] ?? 0);
            if ($tid <= 0 || $bid <= 0 || !self::eligible($target)) {
                return ['ok' => false, 'why' => 'who', 'detail' => 'यो व्यक्तिलाई घण्टी जाँदैन · This person does not get rings.'];
            }
            if (!AlertBus::on()) {
                return ['ok' => false, 'why' => 'off', 'detail' => 'सूचना प्रणाली बन्द छ · The alert bus is off (alert_bus_on) or its tables are missing.'];
            }
            $self = $tid === $bid;
            self::syncAcks([$tid]);                        // an earlier test's Seen is kept before this one takes its place
            $event  = isset(AlertBus::EVENTS['pickup_call']) ? 'pickup_call' : 'new_booking';
            $byName = trim((string) (preg_split('/\s+/u', trim((string) ($by['full_name'] ?? ''))) ?: [''])[0]);
            $title  = $self ? '📱 [TEST] फोन जाँच घण्टी · Phone test ring'
                            : '📱 [TEST] अफिसबाट जाँच घण्टी · Test ring from the office';
            $body   = $self
                ? 'यो जाँच मात्र हो। "देखेँ · Seen" थिच्नुहोस्, फोन तयार हुन्छ। · Only a test. Tap Seen to finish phone setup.'
                : 'अफिस' . ($byName !== '' ? ' (' . $byName . ')' : '') . 'ले तपाईंको फोन जाँच्दैछ। "देखेँ · Seen" थिच्नुहोस्। · The office is checking your phone. Tap Seen.';
            $id = AlertBus::raise($event, [
                'title' => $title,
                'body'  => $body,
                'link'  => '/admin/phone-setup.php',
                'icon'  => '📱',
                'actor' => $tid,
                'ring'  => true,
                'once'  => $self,
                'at'    => $now,
            ], 'test:' . $tid . ':ps' . bin2hex(random_bytes(5)), $now);
            if ($id <= 0) {
                return ['ok' => false, 'why' => 'store', 'detail' => 'जाँच घण्टी राख्न सकिएन · Could not store the test ring.'];
            }
            $pushOn = self::pushOn();
            $pushed = 0;
            if ($pushOn) {
                $prev = AlertBus::$recipients;
                AlertBus::$recipients = [['id' => $tid, 'role' => (string) ($target['role'] ?? ''), 'full_name' => (string) ($target['full_name'] ?? '')]];
                try {
                    AlertBus::deliver(3, $now, $id);
                } finally {
                    AlertBus::$recipients = $prev;
                }
                $d = (string) Database::scalar(
                    "SELECT detail FROM alert_deliveries WHERE alert_id = :a AND admin_id = :p AND channel = 'push' AND attempt = 0",
                    ['a' => $id, 'p' => $tid], ''
                );
                $pushed = preg_match('/^sent (\d+)/', $d, $m) === 1 ? (int) $m[1] : 0;
            }
            $recorded = false;
            if (self::ready()) {
                Database::query(
                    'INSERT INTO staff_phone_ready (admin_id, last_test_alert_id, last_test_sent_at, last_test_sent_by, updated_at)
                     VALUES (:a, :i, :s, :b, :u)
                     ON DUPLICATE KEY UPDATE last_test_alert_id = VALUES(last_test_alert_id), last_test_sent_at = VALUES(last_test_sent_at),
                                             last_test_sent_by = VALUES(last_test_sent_by), updated_at = VALUES(updated_at)',
                    ['a' => $tid, 'i' => $id, 's' => date('Y-m-d H:i:s', $now), 'b' => $bid, 'u' => date('Y-m-d H:i:s', $now)]
                );
                $recorded = true;
            }
            Logger::audit('alerts.phone_test', 'admin', (string) $tid, null, ['alert' => $id, 'by' => $bid, 'phones_reached' => $pushed]);
            $phones = (int) (self::phoneCounts([$tid])[$tid] ?? 0);
            return [
                'ok'       => true,
                'id'       => $id,
                'pushed'   => $pushed,
                'phones'   => $phones,
                'pushOn'   => $pushOn,
                'recorded' => $recorded,
                'self'     => $self,
                'detail'   => $pushed > 0
                    ? 'घण्टी पठाइयो - "देखेँ · Seen" थिच्नुहोस् · Test ring sent - tap Seen.'
                    : ($phones > 0 || !$pushOn
                        ? 'खुला प्यानलमा घण्टी बज्छ; फोन सेवाले अहिले लिएन · It rings on the open panel; the phone service did not take it now.'
                        : 'खुला प्यानलमा मात्र बज्छ - यो व्यक्तिको कुनै फोनमा "यो फोनमा घण्टी" चालु छैन · It rings on the open panel only - no phone of this person rings yet.'),
            ];
        } catch (Throwable $e) {
            self::warn('sendTest failed', $e);
            return ['ok' => false, 'why' => 'error', 'detail' => 'जाँच घण्टी पठाउन सकिएन (सर्भर त्रुटि) · The test ring could not be sent (server error).'];
        }
    }

    /**
     * The office readiness board: every active staff member who gets rings - role, desk, phones,
     * the last test and whether it was answered, ready yes / no. Not ready first, the field first.
     * Name, role and desk only - never a phone number.
     *
     * @return list<array<string, mixed>>
     */
    public static function board(?int $now = null): array
    {
        try {
            $staff = Database::fetchAll(
                "SELECT a.id, a.full_name, a.role, a.permissions, p.counter_code, COALESCE(NULLIF(p.counter_name, ''), c.name) AS desk_name
                   FROM admins a
                   LEFT JOIN admin_profiles p ON p.admin_id = a.id
                   LEFT JOIN counter_locations c ON c.code = p.counter_code
                  WHERE a.is_active = 1 AND a.role <> 'viewer'
                  ORDER BY a.full_name LIMIT 1000"
            );
        } catch (Throwable $e) {
            self::warn('board read failed', $e);
            return [];
        }
        $staff = array_values(array_filter($staff, static fn(array $r): bool => self::eligible($r)));
        $st    = self::statusOf(array_map(static fn(array $r): int => (int) $r['id'], $staff), $now);
        $out   = [];
        foreach ($staff as $r) {
            $id = (int) $r['id'];
            $out[] = [
                'id'     => $id,
                'name'   => trim((string) $r['full_name']) !== '' ? trim((string) $r['full_name']) : '#' . $id,
                'role'   => (string) $r['role'],
                'desk'   => strtoupper(trim((string) ($r['counter_code'] ?? ''))),
                'deskName' => trim((string) ($r['desk_name'] ?? '')),
            ] + ($st[$id] ?? self::status($id, $now));
        }
        usort($out, static function (array $a, array $b): int {
            return [(int) $a['ready'], self::ROLE_ORDER[$a['role']] ?? 99, mb_strtolower($a['name'])]
               <=> [(int) $b['ready'], self::ROLE_ORDER[$b['role']] ?? 99, mb_strtolower($b['name'])];
        });
        return $out;
    }

    /** Where "पछि · Later" / "सकियो · Done" go: a panel page of this site, never another host. */
    public static function safeNext(string $next): string
    {
        $next = trim($next);
        if ($next === '' || str_contains($next, '..') || str_starts_with($next, '/admin/phone-setup')
            || preg_match('~^/admin/(?:[A-Za-z0-9_\-]+(?:/[A-Za-z0-9_\-]+)*(?:\.php)?)?(?:\?[A-Za-z0-9_=&%.\-+]*)?$~', $next) !== 1) {
            return '/admin/';
        }
        return $next;
    }

    private static function warn(string $what, Throwable $e): void
    {
        try {
            Logger::warning('StaffPhoneSetup: ' . $what, ['error' => $e->getMessage()]);
        } catch (Throwable $ignored) {
        }
    }
}

/* included by api/alert-push.php / admin/alert-settings.php / the test: the class only */
if (defined('SHG_PHONE_SETUP_LIB')) {
    return;
}

require __DIR__ . '/_guard.php';
$admin = admin_boot();          // every signed-in staff member; who the steps are FOR is decided below
require_once INCLUDE_PATH . '/alertbus.php';

$e        = static fn($v): string => Security::e((string) $v);
$me       = (int) ($admin['id'] ?? 0);
$role     = (string) ($admin['role'] ?? '');
$eligible = StaffPhoneSetup::eligible($admin);
$next     = StaffPhoneSetup::safeNext((string) ($_GET['next'] ?? ''));
StaffPhoneSetup::markShown();   // shown in this sign-in (by itself or by hand): it never opens by itself again until the next one
$st       = $eligible ? StaffPhoneSetup::status($me) : null;
$pushOn   = StaffPhoneSetup::pushOn();
$ringOn   = AlertBus::ringOn();
$isAgent  = $role === 'agent';
$prefs    = AlertBus::rolePrefs()[$role] ?? null;
$quiet    = ($prefs !== null && $prefs['quiet_from'] !== '' && $prefs['quiet_to'] !== '' && $prefs['quiet_from'] !== $prefs['quiet_to'])
    ? $prefs['quiet_from'] . '–' . $prefs['quiet_to'] : '';
$locLink  = ($isAgent && admin_flag('agent_loc_on') && admin_flag('agent_home_on') && is_file(__DIR__ . '/agent-home.php'))
    ? '/admin/agent-home.php#ahLoc' : '';
$cfg = [
    'me'        => $me,
    'agent'     => $isAgent,
    'pushOn'    => $pushOn,
    'ringOn'    => $ringOn,
    'next'      => $next,
    'soundRole' => $prefs === null ? true : (bool) $prefs['sound'],
    'test'      => $st['test'] ?? 'none',
    'ackLabel'  => $st['ackLabel'] ?? '',
    'phones'    => (int) ($st['phones'] ?? 0),
    'table'     => StaffPhoneSetup::ready(),
];

admin_header('📱 फोन तयार गर्नुहोस् · Phone setup', 'phone-setup');
?>
<style>
.ps{max-width:640px;margin:0 auto;padding:0 2px 40px;font-size:16px;color:var(--ink,#1b2433)}
.ps *{box-sizing:border-box}
.ps [hidden]{display:none!important}
.ps-st:empty{min-height:0;margin-top:0}
.ps-hero{display:flex;gap:14px;align-items:center;border-radius:20px;padding:16px;color:#fff;margin:4px 0 14px;
  background:linear-gradient(160deg,#0a6b3b 0%,#138a4c 60%,#1FA35B 100%);box-shadow:0 10px 24px rgba(10,60,30,.25)}
.ps-hero .big{flex:0 0 72px;width:72px;height:72px;border-radius:50%;display:grid;place-items:center;font-size:42px;line-height:1;background:rgba(255,255,255,.18)}
.ps-hero h2{margin:0;font-size:21px;line-height:1.25;font-weight:900;overflow-wrap:anywhere}
.ps-hero p{margin:4px 0 0;font-size:14.5px;line-height:1.45;opacity:.95}
.ps-bar{height:14px;border-radius:999px;background:var(--soft,#eef2f7);border:1px solid var(--line,#d9e0ee);overflow:hidden;margin:4px 0}
.ps-bar i{display:block;height:100%;width:0;background:#1FA35B;transition:width .4s}
.ps-count{font-size:14.5px;font-weight:800;color:var(--mut,#5b6784)}
.ps-step{display:grid;grid-template-columns:72px minmax(0,1fr);gap:12px;align-items:start;margin:12px 0;padding:14px;
  border-radius:18px;background:var(--card,#fff);border:2px solid var(--line,#d9e0ee)}
.ps-step.done{border-color:#1FA35B}
.ps-pic{position:relative;width:72px;height:72px;border-radius:50%;display:grid;place-items:center;font-size:38px;line-height:1;background:#E8F0FE}
.ps-step.done .ps-pic{background:#D9F7E6}
.ps-pic b{position:absolute;left:-4px;top:-4px;width:30px;height:30px;border-radius:50%;display:grid;place-items:center;font-size:15px;
  background:#12264E;color:#fff;border:2px solid var(--card,#fff)}
.ps-step.done .ps-pic b{background:#1FA35B}
.ps-step h3{margin:2px 0 4px;font-size:18.5px;line-height:1.3;overflow-wrap:anywhere}
.ps-step h3 small{display:block;font-size:14px;font-weight:600;color:var(--mut,#5b6784)}
.ps-help{margin:0 0 10px;font-size:14.5px;line-height:1.5;color:var(--mut,#5b6784)}
.ps-btn{display:flex;align-items:center;justify-content:center;gap:8px;width:100%;min-height:56px;padding:10px 14px;border-radius:14px;
  border:0;font:inherit;font-size:17px;font-weight:800;line-height:1.25;text-align:center;text-decoration:none;cursor:pointer;background:#12264E;color:#fff}
.ps-btn.go{background:#1FA35B}
.ps-btn.ghost{background:transparent;color:var(--ink,#12264E);border:2px solid var(--line,#d9e0ee)}
.ps-btn[disabled]{opacity:.55;cursor:default}
.ps-btn:focus-visible,.ps-small:focus-visible{outline:3px solid #F07C1F;outline-offset:2px}
.ps-two{display:grid;grid-template-columns:1fr 1fr;gap:10px;margin-top:10px}
.ps-st{margin-top:8px;min-height:22px;font-size:15px;font-weight:700;line-height:1.45;overflow-wrap:anywhere}
.ps-st.ok{color:#0a7a3e}.ps-st.bad{color:#b3261e}.ps-st.wait{color:#8a5a00}
.ps-link{display:inline-flex;align-items:center;min-height:48px;font-weight:800;color:var(--royal,#1A44C8)}
.ps-final{display:none;margin:16px 0;padding:18px 16px;border-radius:20px;text-align:center;background:#D9F7E6;color:#064d29;border:2px solid #1FA35B}
.ps-final.on{display:block}
.ps-final .big{font-size:56px;line-height:1}
.ps-final h2{margin:6px 0 4px;font-size:22px}
.ps-final p{margin:0;font-size:15px;line-height:1.5}
.ps-foot{display:grid;gap:10px;margin-top:18px}
.ps-small{justify-self:center;min-height:48px;padding:6px 12px;background:none;border:0;font:inherit;font-size:14.5px;color:var(--mut,#5b6784);text-decoration:underline;cursor:pointer}
.ps-note{margin-top:14px;padding:12px 14px;border-radius:14px;background:var(--soft,#eef2f7);font-size:14px;line-height:1.55;color:var(--mut,#5b6784)}
.ps-note li{margin:4px 0}
.ps-warn{margin:0 0 12px;padding:12px 14px;border-radius:14px;background:#FFF3CD;color:#5c4400;font-size:15px;font-weight:700;line-height:1.45}
:root[data-theme="dark"] .ps-pic{background:rgba(120,160,255,.18)}
:root[data-theme="dark"] .ps-step.done .ps-pic{background:rgba(31,163,91,.25)}
:root[data-theme="dark"] .ps-st.ok{color:#6fe3a4}:root[data-theme="dark"] .ps-st.bad{color:#ff8a80}:root[data-theme="dark"] .ps-st.wait{color:#ffd27a}
:root[data-theme="dark"] .ps-btn{background:#2F5FB3}:root[data-theme="dark"] .ps-btn.go{background:#1a8f50}
:root[data-theme="dark"] .ps-btn.ghost{background:transparent;color:var(--ink,#e8eefc)}
:root[data-theme="dark"] .ps-final{background:rgba(31,163,91,.18);color:var(--ink,#e8eefc)}
@media (max-width:380px){.ps-step{grid-template-columns:56px minmax(0,1fr);padding:12px}.ps-pic{width:56px;height:56px;font-size:30px}
  .ps-hero .big{flex-basis:56px;width:56px;height:56px;font-size:32px}.ps-btn{font-size:16px}}
@media (prefers-reduced-motion:reduce){.ps-bar i{transition:none}}
</style>

<div class="ps">
<?php if (!$eligible): ?>
  <div class="ps-step"><div class="ps-pic" aria-hidden="true">🙂</div><div>
    <h3>तपाईंको भूमिकामा घण्टी आउँदैन <small>Your role does not get rings</small></h3>
    <p class="ps-help">यो पेज टिकट वा भुक्तानी हेर्ने स्टाफका लागि हो। तपाईंले केही गर्नुपर्दैन। · This page is for staff who see tickets or payments. Nothing to do.</p>
    <a class="ps-btn ghost" href="<?= $e($next) ?>">← फर्कनुहोस् · Go back</a>
  </div></div>
<?php else: ?>
  <div class="ps-hero">
    <div class="big" aria-hidden="true">📱</div>
    <div>
      <h2>यो फोनलाई कल जस्तै बज्ने बनाउनुहोस्</h2>
      <p>नयाँ टिकट, यात्रुलाई फोन गर्ने सूची र SOS आउँदा यो फोन बज्छ। <?= $isAgent ? '५' : '४' ?> सजिलो चरण, करिब २ मिनेट। · Make this phone ring like a call for new tickets, pickup calls and SOS. <?= $isAgent ? '5' : '4' ?> easy steps, about 2 minutes.</p>
    </div>
  </div>

  <?php if (!$ringOn || !$pushOn): ?>
  <p class="ps-warn" role="status">⚠️ <?= !$ringOn
      ? 'सर्भरमा घण्टी बन्द छ - अफिसलाई "घण्टी र सूचना" पेजमा खोल्न भन्नुहोस्। · The ring is switched off on the server (Ring & alerts page).'
      : 'सर्भरबाट फोनमा घण्टी (push) बन्द छ - खुला प्यानलमा मात्र बज्छ। · Phone push is off on the server - only the open panel rings.' ?></p>
  <?php endif; ?>
  <?php if (!$cfg['table'] && StaffPhoneSetup::mayManage()): ?>
  <p class="ps-warn" role="status">डाटाबेस अपग्रेड बाँकी · Run database/upgrade-2026-11-30-ops2-phone-setup.sql once - until then nothing here is remembered.</p>
  <?php endif; ?>

  <div class="ps-bar" aria-hidden="true"><i id="psBar"></i></div>
  <div class="ps-count" id="psCount" aria-live="polite"></div>

  <section class="ps-step" id="ps-notify">
    <div class="ps-pic" aria-hidden="true">🔔<b>१</b></div>
    <div>
      <h3>सूचना अनुमति दिनुहोस् <small>1 · Allow notifications</small></h3>
      <p class="ps-help">थिचेपछि फोनले सोध्छ - <b>"Allow / अनुमति"</b> थिच्नुहोस्। · Tap, then choose <b>Allow</b>.</p>
      <button class="ps-btn" type="button" id="psNotifyBtn">🔔 अनुमति दिनुहोस् · Allow</button>
      <div class="ps-st" id="ps-st-notify" role="status"></div>
    </div>
  </section>

  <section class="ps-step" id="ps-ring">
    <div class="ps-pic" aria-hidden="true">📳<b>२</b></div>
    <div>
      <h3>यो फोनमा घण्टी चालु गर्नुहोस् <small>2 · Ring on this phone</small></h3>
      <p class="ps-help">प्यानल बन्द वा फोन लक भए पनि यो फोनमा सूचना बज्छ। · This phone rings even when the panel is closed or the phone is locked.</p>
      <button class="ps-btn" type="button" id="psRingBtn">📳 यो फोनमा घण्टी बजाउनुहोस् · Ring on this phone</button>
      <div class="ps-st" id="ps-st-ring" role="status"></div>
    </div>
  </section>

  <section class="ps-step" id="ps-sound">
    <div class="ps-pic" aria-hidden="true">🔊<b>३</b></div>
    <div>
      <h3>एक पटक ट्याप गरेर आवाज खोल्नुहोस् <small>3 · Tap once for sound</small></h3>
      <p class="ps-help">फोनको आवाज ठूलो र साइलेन्ट बन्द राख्नुहोस्। थिच्दा घण्टी बज्छ। · Volume up, silent mode off. Tap to hear the ring.</p>
      <button class="ps-btn" type="button" id="psSoundBtn">🔊 घण्टी सुन्नुहोस् · Play the ring</button>
      <div class="ps-two" id="psHeard" hidden>
        <button class="ps-btn go" type="button" id="psHeardYes">✅ सुनेँ · I heard it</button>
        <button class="ps-btn ghost" type="button" id="psHeardNo">❌ सुनिनँ · No sound</button>
      </div>
      <div class="ps-st" id="ps-st-sound" role="status"></div>
    </div>
  </section>

  <?php if ($isAgent): ?>
  <section class="ps-step" id="ps-loc">
    <div class="ps-pic" aria-hidden="true">📍<b>४</b></div>
    <div>
      <h3>लोकेसन अनुमति दिनुहोस् <small>4 · Allow location (for On duty)</small></h3>
      <p class="ps-help">ड्युटीमा हुँदा मात्र अफिसले नक्सामा देख्छ। अहिले केही पठाइँदैन। · The office sees you only while you are On duty. Nothing is sent now.</p>
      <button class="ps-btn" type="button" id="psLocBtn">📍 लोकेसन अनुमति दिनुहोस् · Allow location</button>
      <div class="ps-st" id="ps-st-loc" role="status"></div>
      <?php if ($locLink !== ''): ?><a class="ps-link" href="<?= $e($locLink) ?>">🟢 ड्युटीमा जाँदा "On duty" थिच्नुहोस् › · Open On duty</a><?php endif; ?>
    </div>
  </section>
  <?php endif; ?>

  <section class="ps-step" id="ps-test">
    <div class="ps-pic" aria-hidden="true">🧪<b><?= $isAgent ? '५' : '४' ?></b></div>
    <div>
      <h3>जाँचको घण्टी पठाउनुहोस् <small><?= $isAgent ? '5' : '4' ?> · Send a test ring</small></h3>
      <p class="ps-help">घण्टी तपाईंलाई मात्र बज्छ। कार्ड वा फोनको सूचनामा <b>"देखेँ · Seen"</b> थिच्नुहोस् - त्यसपछि फोन तयार। · Only you hear it. Tap <b>Seen</b> on the card or the phone notification to finish.</p>
      <button class="ps-btn go" type="button" id="psTestBtn">🧪 जाँचको घण्टी पठाउनुहोस् · Send a test ring</button>
      <div class="ps-st" id="ps-st-test" role="status" aria-live="polite"></div>
    </div>
  </section>

  <div class="ps-final" id="psFinal" role="status">
    <div class="big" aria-hidden="true">✅</div>
    <h2>फोन तयार भयो! · Phone ready!</h2>
    <p>अब नयाँ टिकट, यात्रु फोन सूची र SOS आउँदा यो फोन बज्छ। "देखेँ" थिचेसम्म बजिरहन्छ। · This phone now rings for new tickets, pickup calls and SOS until someone taps Seen.</p>
  </div>

  <div class="ps-foot">
    <a class="ps-btn go" id="psDone" href="<?= $e($next) ?>" hidden>✅ सकियो · Done</a>
    <a class="ps-btn ghost" id="psLater" href="<?= $e($next) ?>">पछि गर्छु · Later</a>
    <button class="ps-small" type="button" id="psSkip">७ दिन नसोध्नुहोस् · Don't ask for 7 days</button>
  </div>

  <ul class="ps-note">
    <li>प्यानल बन्द हुँदा बज्छ कि जाँच्न: फोन लक गरेर अफिसलाई "जाँच घण्टी" पठाउन भन्नुहोस्। · To check with the app closed, lock the phone and ask the office to send a test ring.</li>
    <?php if ($quiet !== ''): ?><li>🌙 शान्त समय <?= $e($quiet) ?>: यो समयमा SOS र यात्रु फोन सूची मात्र बज्छ। · Quiet hours <?= $e($quiet) ?>: only SOS and pickup calls ring.</li><?php endif; ?>
    <li>iPhone: Safari मा "Share → Add to Home Screen" गरेर त्यही आइकनबाट खोल्नुहोस् (iOS 16.4+)। · iPhone: add the app to the Home Screen first and open it from there.</li>
    <li>फोन बदल्नुभयो भने यही पेज फेरि खोल्नुहोस्। · New phone? Open this page again.</li>
  </ul>
<?php endif; ?>
</div>

<?php if ($eligible): ?>
<script>
(function () {
  'use strict';
  /* ops2 (owner 30 Nov): the five steps. The ring itself (subscribe, sound, the card) is
     assets/js/admin-ring.js (window.SHGRing, a deferred script printed by the footer). */
  var C = <?= Security::jsonForHtml($cfg) ?>;
  var PUSH = '/api/alert-push.php', R = null, polling = null, testId = 0;
  var order = C.agent ? ['notify', 'ring', 'sound', 'loc', 'test'] : ['notify', 'ring', 'sound', 'test'];
  var done = { notify: false, ring: false, sound: false, loc: false, test: false };
  function $(id) { return document.getElementById(id); }
  function ls(k) { try { return window.localStorage.getItem(k); } catch (e) { return null; } }
  function lsSet(k, v) { try { window.localStorage.setItem(k, v); } catch (e) {} }
  function csrf() { var m = document.querySelector('meta[name="shg-admin-csrf"]'); return m ? (m.getAttribute('content') || '') : ''; }
  function say(step, text, cls) { var s = $('ps-st-' + step); if (s) { s.textContent = text || ''; s.className = 'ps-st' + (cls ? ' ' + cls : ''); } }
  function progress() {
    var n = 0;
    order.forEach(function (s) { if (done[s]) { n++; } });
    $('psBar').style.width = Math.round(n * 100 / order.length) + '%';
    $('psCount').textContent = n + ' / ' + order.length + ' तयार · done';
    var all = done.ring && done.test;
    $('psFinal').className = 'ps-final' + (all ? ' on' : '');
    $('psDone').hidden = !all;
  }
  function mark(step, ok) {
    done[step] = !!ok;
    var c = $('ps-' + step);
    if (c) { c.className = 'ps-step' + (ok ? ' done' : ''); }
    progress();
  }
  function pushable() { return 'Notification' in window && 'serviceWorker' in navigator && 'PushManager' in window; }

  /* ---- 1. notifications ---- */
  function paintNotify() {
    var b = $('psNotifyBtn');
    if (!('Notification' in window)) {
      b.disabled = true;
      say('notify', 'यो ब्राउजरले सूचना चलाउँदैन - Android मा Chrome प्रयोग गर्नुहोस्। · This browser cannot show notifications - use Chrome on Android.', 'bad');
      return;
    }
    var p = Notification.permission;
    mark('notify', p === 'granted');
    b.hidden = p === 'granted';
    if (p === 'granted') { say('notify', '✅ अनुमति छ · Allowed', 'ok'); }
    else if (p === 'denied') {
      say('notify', '⛔ रोकिएको छ: ठेगानाको छेउको 🔒 थिच्नुहोस् → Notifications → Allow, अनि पेज रिलोड गर्नुहोस्। · Blocked: tap the 🔒 next to the address → Notifications → Allow, then reload.', 'bad');
    } else { say('notify', ''); }
  }
  $('psNotifyBtn').addEventListener('click', function () {
    var b = this, fin = function () { b.disabled = false; paintNotify(); };
    b.disabled = true;
    try {
      var r = Notification.requestPermission(fin);   // old browsers answer through the callback
      if (r && r.then) { r.then(fin, fin); }
    } catch (e) { fin(); }
  });

  /* ---- 2. ring on this phone ---- */
  function checkRing() {
    if (!R || !R.pushRinging) { return; }
    R.pushRinging().then(function (v) {
      mark('ring', !!v);
      if (v) { say('ring', '✅ यो फोनमा घण्टी बज्छ · This phone rings', 'ok'); $('psRingBtn').hidden = true; }
    });
  }
  $('psRingBtn').addEventListener('click', function () {
    var b = this;
    if (!R || !R.enablePush) { say('ring', 'घण्टी लोड भएन - पेज रिलोड गर्नुहोस्। · The ring did not load - reload the page.', 'bad'); return; }
    if (!pushable()) { say('ring', 'यो ब्राउजरले फोन घण्टी चलाउँदैन। · This browser cannot ring the phone.', 'bad'); return; }
    b.disabled = true; say('ring', '…', 'wait');
    R.enablePush(true).then(function (r) {
      b.disabled = false;
      paintNotify();
      if (r && r.ok) { mark('ring', true); b.hidden = true; say('ring', '✅ यो फोनमा घण्टी बज्छ · This phone rings', 'ok'); return; }
      var why = r && r.why;
      say('ring', why === 'blocked' ? '⛔ सूचना रोकिएको छ - माथि चरण १ हेर्नुहोस्। · Notifications are blocked - see step 1.'
        : why === 'dismissed' ? 'फोनले सोध्दा "Allow" थिच्नुहोस्, फेरि प्रयास गर्नुहोस्। · Choose Allow when the phone asks, then try again.'
        : why === 'off' ? '⚠️ सर्भरमा फोन घण्टी बन्द छ · Phone ring is switched off on the server.'
        : '⚠️ चालु गर्न सकिएन, फेरि प्रयास गर्नुहोस्। · Could not switch it on, please try again.', 'bad');
    });
  });

  /* ---- 3. one tap for sound ---- */
  if (ls('shg_ps_sound') === '1') { mark('sound', true); say('sound', '✅ आवाज सुनिन्छ · Sound works', 'ok'); }
  $('psSoundBtn').addEventListener('click', function () {
    if (ls('shg_admin_sound') === '0') { lsSet('shg_admin_sound', '1'); }   // the drawer's mute was on for this phone
    if (!C.soundRole) { say('sound', 'अफिसले तपाईंको भूमिकाको आवाज बन्द गरेको छ - सूचना देखिन्छ, आवाज आउँदैन। · Sound is off for your role (office setting).', 'bad'); }
    var played = R && R.play ? R.play('ring') : false;
    if (!R || !R.play) { say('sound', 'घण्टी लोड भएन - पेज रिलोड गर्नुहोस्। · The ring did not load - reload the page.', 'bad'); return; }
    if (!played) { setTimeout(function () { R.play('ring'); }, 300); }      // the first tap wakes the sound a moment later
    $('psHeard').hidden = false;
    if (C.soundRole) { say('sound', 'के घण्टी सुन्नुभयो? · Did you hear the ring?', 'wait'); }
  });
  $('psHeardYes').addEventListener('click', function () {
    lsSet('shg_ps_sound', '1'); mark('sound', true); $('psHeard').hidden = true;
    say('sound', '✅ आवाज सुनिन्छ · Sound works', 'ok');
  });
  $('psHeardNo').addEventListener('click', function () {
    mark('sound', false);
    say('sound', 'फोनको आवाज बढाउनुहोस्, साइलेन्ट / Do Not Disturb बन्द गर्नुहोस्, अनि फेरि थिच्नुहोस्। · Turn the volume up, switch off silent / Do Not Disturb, then try again.', 'bad');
  });

  /* ---- 4. location (agents): only the browser's permission - no place is sent from here ---- */
  if (C.agent) {
    if (!navigator.geolocation) {
      $('psLocBtn').disabled = true;
      say('loc', 'यो ब्राउजरले लोकेसन दिँदैन। · This browser has no location.', 'bad');
    } else {
      try {
        if (navigator.permissions && navigator.permissions.query) {
          navigator.permissions.query({ name: 'geolocation' }).then(function (p) {
            if (p.state === 'granted') { mark('loc', true); $('psLocBtn').hidden = true; say('loc', '✅ अनुमति छ - अहिले केही पठाइएको छैन · Allowed - nothing was sent', 'ok'); }
            else if (p.state === 'denied') { say('loc', '⛔ रोकिएको छ: 🔒 → Location → Allow · Blocked: tap 🔒 → Location → Allow.', 'bad'); }
          }).catch(function () {});
        }
      } catch (e) {}
      $('psLocBtn').addEventListener('click', function () {
        var b = this;
        b.disabled = true; say('loc', '📡 …', 'wait');
        navigator.geolocation.getCurrentPosition(function () {
          b.disabled = false; b.hidden = true; mark('loc', true);
          say('loc', '✅ अनुमति छ - अहिले केही पठाइएको छैन · Allowed - nothing was sent', 'ok');
        }, function (err) {
          b.disabled = false;
          say('loc', err && err.code === 1
            ? '⛔ रोकिएको छ: 🔒 → Location → Allow, अनि फेरि थिच्नुहोस्। · Blocked: tap 🔒 → Location → Allow, then try again.'
            : '⚠️ लोकेसन भेटिएन - GPS खोल्नुहोस्, खुला ठाउँमा फेरि प्रयास गर्नुहोस्। · No location yet - turn GPS on and try again.', 'bad');
        }, { enableHighAccuracy: false, timeout: 20000, maximumAge: 600000 });
      });
    }
  }

  /* ---- 5. the test ring: only this person; "Seen" on the card or the phone ends it ---- */
  if (C.test === 'acked') {
    mark('test', true);
    say('test', '✅ पहिले "देखेँ" थिच्नुभयो' + (C.ackLabel ? ' (' + C.ackLabel + ')' : '') + ' - फेरि जाँच्न सक्नुहुन्छ। · Answered before - you can test again.', 'ok');
  }
  function stopPoll() { if (polling) { clearInterval(polling); polling = null; } }
  function poll(id) {
    var until = Date.now() + 210000;
    stopPoll();
    polling = setInterval(function () {
      if (Date.now() > until) { stopPoll(); return; }
      fetch(PUSH + '?setup=1&alert=' + encodeURIComponent(String(id)), { credentials: 'same-origin', headers: { 'Accept': 'application/json' } })
        .then(function (r) { return r.ok ? r.json() : null; })
        .then(function (j) {
          var a = j && j.ok && j.data && j.data.setup ? j.data.setup.alert : null;
          if (!a || id !== testId) { return; }
          if (a.acked) {
            stopPoll(); mark('test', true);
            say('test', '✅ "देखेँ" थिच्नुभयो ' + (a.ackLabel || '') + (a.ackVia === 'push' ? ' - फोनको सूचनाबाट · from the phone notification' : ' - कार्डबाट · on the card') + ' · Seen!', 'ok');
          } else if (!a.open) {
            stopPoll();
            say('test', '⏰ घण्टी सकियो, "देखेँ" थिचिएन - फेरि पठाउनुहोस्। · The ring ended without Seen - send it again.', 'bad');
          }
        })
        .catch(function () {});
    }, 4000);
  }
  $('psTestBtn').addEventListener('click', function () {
    var b = this;
    b.disabled = true; say('test', 'पठाउँदै… · Sending…', 'wait');
    fetch(PUSH, {
      method: 'POST', credentials: 'same-origin',
      headers: { 'Content-Type': 'application/json', 'Accept': 'application/json', 'X-CSRF-Token': csrf() },
      body: JSON.stringify({ action: 'test' })
    }).then(function (r) { return r.json().catch(function () { return null; }); })
      .then(function (j) {
        b.disabled = false;
        if (!j || !j.ok || !j.data) {
          say('test', '⚠️ ' + ((j && j.error) || 'पठाउन सकिएन, फेरि प्रयास गर्नुहोस्। · Could not send, please try again.'), 'bad');
          return;
        }
        testId = j.data.id || 0;
        mark('test', false);
        var t = '📳 घण्टी पठाइयो! कार्ड वा फोनको सूचनामा "देखेँ · Seen" थिच्नुहोस्। · Ring sent - tap Seen.';
        if (!j.data.phones) { t += ' (यो फोन प्यानल बन्द हुँदा बज्दैन - पहिले चरण २ गर्नुहोस्। · This phone does not ring with the panel closed - do step 2 first.)'; }
        say('test', t, 'wait');
        if (R && R.refresh) { R.refresh(); }     // the card appears now, not at the next 15 s poll
        if (testId) { poll(testId); }
      })
      .catch(function () { b.disabled = false; say('test', '⚠️ नेटवर्क छैन, फेरि प्रयास गर्नुहोस्। · No network, please try again.', 'bad'); });
  });

  /* ---- "don't ask for 7 days" ---- */
  $('psSkip').addEventListener('click', function () {
    var b = this;
    b.disabled = true;
    fetch(PUSH, {
      method: 'POST', credentials: 'same-origin',
      headers: { 'Content-Type': 'application/json', 'Accept': 'application/json', 'X-CSRF-Token': csrf() },
      body: JSON.stringify({ action: 'setup_skip' })
    }).catch(function () {}).then(function () { location.href = C.next; });
  });

  function start() {
    R = window.SHGRing || null;
    paintNotify();
    if (!R) {
      ['psRingBtn', 'psSoundBtn', 'psTestBtn'].forEach(function (id) { $(id).disabled = true; });
      say('ring', 'घण्टी बन्द छ वा लोड भएन · The ring is switched off (or did not load).', 'bad');
    } else {
      checkRing();
      if (!pushable()) { say('ring', 'यो ब्राउजरले फोन घण्टी चलाउँदैन - Android मा Chrome, iPhone मा होम स्क्रिनको एप प्रयोग गर्नुहोस्। · This browser cannot ring - use Chrome on Android, or the Home Screen app on iPhone.', 'bad'); }
    }
    progress();
  }
  /* admin-ring.js is deferred: it has run by DOMContentLoaded */
  if (document.readyState === 'loading') { document.addEventListener('DOMContentLoaded', start); } else { start(); }
})();
</script>
<?php endif; ?>
<?php admin_footer();
