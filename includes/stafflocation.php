<?php
/**
 * =====================================================================
 *  includes/stafflocation.php - a field agent's live location from their
 *  own phone (30 Nov 2026, crew1).
 *  (database/upgrade-2026-11-30-crew1-agent-location.sql,
 *   admin/api/agent-location.php (the agent's phone writes),
 *   admin/api/agent-locations.php (the office map reads),
 *   admin/agent-home.php (the On-duty card), admin/map.php (the pins),
 *   cron/rotate.php (auto-off + trail prune), tests/crew1-agent-location-test.php)
 *
 *  crew1 (owner 30 Nov): "hidne field agent ko live location aafno mobile
 *  bata office le herna milos". The agent taps "ड्युटीमा छु · On duty" on
 *  their home; the page's watchPosition sends a small batch every
 *  live_ping_sec seconds. The office (permission staff.location - never an
 *  agent or a counter) sees one person pin per agent on duty.
 *
 *  Privacy, by construction:
 *    - only while ON DUTY: a ping from an agent who is off duty is refused,
 *      and a fix taken before duty started is dropped;
 *    - only the LATEST place is kept in staff_locations; duty off (the agent,
 *      or cron after agent_loc_auto_off_h hours without a fix) empties it;
 *    - the optional trail (agent_loc_trail_on) is erased after
 *      agent_loc_keep_days days (prune());
 *    - the agent's id always comes from the session, never the request;
 *    - coordinates never go into Logger context (Logger::redact() does not
 *      mask lat / lng) - only counts and on/off.
 *
 *  Switch: agent_loc_on (default 1, the owner asked for it). Off = the card
 *  hides, pings are refused, the map shows no agents.
 * ===================================================================== */

declare(strict_types=1);

if (!defined('SHG_APP')) {
    http_response_code(403);
    exit('Forbidden');
}

require_once INCLUDE_PATH . '/livetrips.php';

final class StaffLocation
{
    public const MAX_ACC_M  = 100;    // a coarser fix (cell tower / wifi guess) is not a place to send someone to
    public const MAX_BATCH  = 60;     // points per ping (a 15 s batch holds 1-15; a reconnect a few more)
    public const LIVE_SEC   = 300;    // a fix this fresh is "live" on the map (the buses use the same 5 min)
    /* seconds: a fix stamped just before the tap still counts. crew1 review: 20, not 5 - the card's
       watchPosition takes maximumAge 15 s, so the FIRST fix after "On" is often a cached one 5-15 s old
       and was dropped (the agent saw "Sent", the office saw nothing for one more batch). */
    public const DUTY_SLACK = 20;

    private static ?bool $ready = null;

    /** Kill switch: agent_loc_on (default ON since 30 Nov 2026). */
    public static function enabled(): bool
    {
        return Settings::getBool('agent_loc_on', true);
    }

    /** Is the migration on this database? Every reader asks first. */
    public static function tableReady(): bool
    {
        if (self::$ready === null) {
            try {
                Database::fetch('SELECT admin_id, on_duty, consent_at FROM staff_locations LIMIT 1');
                self::$ready = true;
            } catch (Throwable $e) {
                self::$ready = false;
            }
        }
        return self::$ready;
    }

    public static function resetCache(): void
    {
        self::$ready = null;
    }

    private static function trailReady(): bool
    {
        static $ok = null;
        if ($ok === null) {
            try {
                Database::fetch('SELECT id FROM staff_location_trail LIMIT 1');
                $ok = true;
            } catch (Throwable $e) {
                $ok = false;
            }
        }
        return $ok;
    }

    /** Seconds between two batches from the phone (live_ping_sec, 10..30). */
    public static function pingSeconds(): int
    {
        return LiveTrips::pingSeconds();
    }

    public static function keepDays(): int
    {
        return max(1, min(365, Settings::getInt('agent_loc_keep_days', 7)));
    }

    public static function autoOffHours(): int
    {
        return max(1, min(72, Settings::getInt('agent_loc_auto_off_h', 12)));
    }

    /** May the signed-in person share THEIR OWN location? Field (counter) agents only. */
    public static function mayShare(): bool
    {
        return self::enabled() && Auth::isCounterAgent();
    }

    /**
     * May the signed-in person see the agents' board? staff.location - and
     * never a field role, even if a custom tick gave it to one: agents must
     * not see where the other agents are.
     */
    public static function mayView(): bool
    {
        $a = Auth::admin();
        if ($a === null || in_array((string) ($a['role'] ?? ''), ['agent', 'counter', 'scanner', 'viewer'], true)) {
            return false;
        }
        return Auth::can('staff.location');
    }

    /**
     * The agent's own state for their card.
     *
     * @return array{onDuty:bool, since:?string, fixAt:?string, acc:?int, consent:bool}
     */
    public static function state(int $adminId): array
    {
        $out = ['onDuty' => false, 'since' => null, 'fixAt' => null, 'acc' => null, 'consent' => false];
        if ($adminId <= 0 || !self::tableReady()) {
            return $out;
        }
        $r = Database::fetch('SELECT on_duty, duty_since, fix_at, acc_m, consent_at FROM staff_locations WHERE admin_id = :id', ['id' => $adminId]);
        if ($r === null) {
            return $out;
        }
        return [
            'onDuty'  => (int) $r['on_duty'] === 1,
            'since'   => $r['duty_since'] !== null ? (string) $r['duty_since'] : null,
            'fixAt'   => $r['fix_at'] !== null ? (string) $r['fix_at'] : null,
            'acc'     => $r['acc_m'] !== null ? (int) $r['acc_m'] : null,
            'consent' => $r['consent_at'] !== null,
        ];
    }

    /**
     * Record the one-time notice ("only while On duty; the office sees your
     * last place; erased after N days"). True the FIRST time only.
     */
    public static function giveConsent(int $adminId, ?int $now = null): bool
    {
        if ($adminId <= 0 || !self::tableReady()) {
            return false;
        }
        if (Database::scalar('SELECT consent_at FROM staff_locations WHERE admin_id = :id', ['id' => $adminId]) !== null) {
            return false;   // already given
        }
        $at = date('Y-m-d H:i:s', $now ?? time());
        Database::query(
            'INSERT INTO staff_locations (admin_id, on_duty, consent_at) VALUES (:id, 0, :at)
             ON DUPLICATE KEY UPDATE consent_at = COALESCE(consent_at, :at2)',
            ['id' => $adminId, 'at' => $at, 'at2' => $at]
        );
        Logger::audit('agent.location_consent', 'admin', (string) $adminId, null, ['consent' => true, 'keep_days' => self::keepDays()]);
        return true;
    }

    /**
     * On / off duty. Off empties the place AT ONCE (lat, lng, accuracy,
     * speed, battery, fix time); the trail keeps its rows until prune().
     * On keeps duty_since when already on (a second tap is no new shift).
     *
     * @return array{onDuty:bool, since:?string}
     */
    public static function setDuty(int $adminId, bool $on, ?int $now = null): array
    {
        if ($adminId <= 0 || !self::tableReady()) {
            return ['onDuty' => false, 'since' => null];
        }
        $at = date('Y-m-d H:i:s', $now ?? time());
        if ($on) {
            Database::query(
                'INSERT INTO staff_locations (admin_id, on_duty, duty_since) VALUES (:id, 1, :at)
                 ON DUPLICATE KEY UPDATE duty_since = IF(on_duty = 1 AND duty_since IS NOT NULL, duty_since, :at2), on_duty = 1',
                ['id' => $adminId, 'at' => $at, 'at2' => $at]
            );
        } else {
            Database::query(
                'UPDATE staff_locations
                    SET on_duty = 0, duty_since = NULL, lat = NULL, lng = NULL, acc_m = NULL, kmh = NULL, batt = NULL, fix_at = NULL
                  WHERE admin_id = :id',
                ['id' => $adminId]
            );
        }
        $s = self::state($adminId);
        return ['onDuty' => $s['onDuty'], 'since' => $s['since']];
    }

    /**
     * A batch of fixes from the agent's own phone, oldest first:
     * [{lat, lng, acc, kmh, t (ms)}]. Each one goes through
     * LiveTrips::cleanPoint() (India + Nepal box, clock checks), then must be
     * at most MAX_ACC_M metres and taken after duty started. The newest one
     * becomes the agent's place unless a NEWER fix is already stored (two
     * tabs, a late retry). Refused when off duty or switched off.
     *
     * @param array<int,mixed> $points
     * @return array{ok:bool, why?:string, ack:int, stored:int, moved:bool}
     */
    public static function ingest(int $adminId, array $points, ?int $battery = null, ?int $now = null): array
    {
        $now ??= time();
        $res = ['ok' => false, 'ack' => 0, 'stored' => 0, 'moved' => false];
        if (!self::enabled()) {
            return $res + ['why' => 'off'];
        }
        if ($adminId <= 0 || !self::tableReady()) {
            return $res + ['why' => 'not_ready'];
        }
        $row = Database::fetch('SELECT on_duty, duty_since, fix_at FROM staff_locations WHERE admin_id = :id', ['id' => $adminId]);
        if ($row === null || (int) $row['on_duty'] !== 1) {
            return $res + ['why' => 'off_duty'];
        }
        $since = $row['duty_since'] !== null ? (int) strtotime((string) $row['duty_since']) - self::DUTY_SLACK : 0;
        $prev  = $row['fix_at'] !== null ? (int) strtotime((string) $row['fix_at']) : 0;

        $points = array_slice(array_values($points), 0, self::MAX_BATCH);
        $res['ack'] = count($points);
        $good = [];
        foreach ($points as $p) {
            if (!is_array($p)) {
                continue;
            }
            $c = LiveTrips::cleanPoint($p, $now);
            if ($c === null || ($c['acc'] !== null && $c['acc'] > self::MAX_ACC_M) || $c['ts'] < $since) {
                continue;
            }
            // crew1 review: one fix per second - a cached fix the phone repeats is not a second trail row
            $good[$c['ts']] = $c;
        }
        $res['ok'] = true;
        if ($good === []) {
            return $res;
        }
        $good = array_values($good);
        usort($good, static fn(array $a, array $b): int => $a['ts'] <=> $b['ts']);
        $best = $good[count($good) - 1];
        $batt = $battery !== null ? max(0, min(100, $battery)) : null;
        $fix  = date('Y-m-d H:i:s', $best['ts']);

        // the newer-fix guard (as GpsTrackers::ingestOsmAnd): never step back to an older place
        $moved = Database::run(
            'UPDATE staff_locations
                SET lat = :lat, lng = :lng, acc_m = :acc, kmh = :kmh, batt = :batt, fix_at = :fix
              WHERE admin_id = :id AND on_duty = 1 AND (fix_at IS NULL OR fix_at < :fix2)',
            ['lat' => $best['lat'], 'lng' => $best['lng'],
             'acc' => $best['acc'] !== null ? (int) round($best['acc']) : null,
             'kmh' => $best['kmh'] !== null ? round($best['kmh'], 1) : null,
             'batt' => $batt, 'fix' => $fix, 'fix2' => $fix, 'id' => $adminId]
        );
        $res['moved'] = $moved > 0;

        // the trail: only fixes newer than what was stored before (a retried batch adds nothing twice)
        if (Settings::getBool('agent_loc_trail_on', true) && self::trailReady()) {
            foreach ($good as $c) {
                if ($c['ts'] <= $prev) {
                    continue;
                }
                Database::insert('staff_location_trail', [
                    'admin_id'    => $adminId,
                    'lat'         => $c['lat'],
                    'lng'         => $c['lng'],
                    'acc_m'       => $c['acc'] !== null ? (int) round($c['acc']) : null,
                    'recorded_at' => date('Y-m-d H:i:s', $c['ts']),
                ]);
            }
        }
        $res['stored'] = count($good);
        return $res;
    }

    /**
     * Every agent on duty with a place, for the office map. Only active
     * agents, only fixes newer than agent_loc_auto_off_h (the cron puts the
     * rest off duty; this keeps the map right even before it runs).
     *
     * @return array<int, array{adminId:int, name:string, code:string, phone:string, lat:float, lng:float,
     *                          acc:?int, kmh:?float, batt:?int, ageSec:int, live:bool, since:?string}>
     */
    public static function board(?int $now = null): array
    {
        $now ??= time();
        if (!self::enabled() || !self::tableReady()) {
            return [];
        }
        $rows = Database::fetchAll(
            "SELECT sl.admin_id, sl.lat, sl.lng, sl.acc_m, sl.kmh, sl.batt, sl.fix_at, sl.duty_since,
                    a.full_name, a.username, a.phone, ap.display_phone
               FROM staff_locations sl
               JOIN admins a ON a.id = sl.admin_id
               LEFT JOIN admin_profiles ap ON ap.admin_id = sl.admin_id
              WHERE sl.on_duty = 1 AND sl.lat IS NOT NULL AND sl.lng IS NOT NULL AND sl.fix_at >= :since
                AND a.is_active = 1 AND a.role = 'agent'
              ORDER BY sl.fix_at DESC",
            ['since' => date('Y-m-d H:i:s', $now - self::autoOffHours() * 3600)]
        );
        $out = [];
        foreach ($rows as $r) {
            $id  = (int) $r['admin_id'];
            $age = max(0, $now - (int) strtotime((string) $r['fix_at']));
            $code = '';
            if (class_exists('AgentWallet')) {
                try {
                    $code = AgentWallet::agentCodeLabel($id);
                } catch (Throwable $e) {
                    $code = '';
                }
            }
            $phone = trim((string) ($r['display_phone'] ?? '')) !== '' ? (string) $r['display_phone'] : (string) ($r['phone'] ?? '');
            $out[] = [
                'adminId' => $id,
                'name'    => (string) ($r['full_name'] !== '' ? $r['full_name'] : $r['username']),
                'code'    => $code,
                'phone'   => preg_replace('/[^0-9+]/', '', $phone) ?? '',
                'lat'     => (float) $r['lat'],
                'lng'     => (float) $r['lng'],
                'acc'     => $r['acc_m'] !== null ? (int) $r['acc_m'] : null,
                'kmh'     => $r['kmh'] !== null ? (float) $r['kmh'] : null,
                'batt'    => $r['batt'] !== null ? (int) $r['batt'] : null,
                'ageSec'  => $age,
                'live'    => $age <= self::LIVE_SEC,
                'since'   => $r['duty_since'] !== null ? (string) $r['duty_since'] : null,
            ];
        }
        return $out;
    }

    /**
     * Nightly (cron/rotate.php): agents with no fix for agent_loc_auto_off_h
     * hours go off duty (place emptied), and trail rows older than
     * agent_loc_keep_days are erased (LIMIT 20000 a night; the next night
     * carries on).
     *
     * @return array{on:bool, autoOff?:int, trail?:int, keepDays?:int, error?:string}
     */
    public static function prune(?int $now = null): array
    {
        $now ??= time();
        if (!self::tableReady()) {
            return ['on' => false];
        }
        $out = ['on' => true, 'autoOff' => 0, 'trail' => 0, 'keepDays' => self::keepDays()];
        $cut = date('Y-m-d H:i:s', $now - self::autoOffHours() * 3600);
        /* crew1 review: with the switch OFF (agent_loc_on = 0) nobody may stay on duty with a stored
           place - pings are refused from then on, so the last place would otherwise sit there until
           the 12 h rule; everyone goes off duty tonight instead. */
        $out['autoOff'] = self::enabled()
            ? Database::run(
                'UPDATE staff_locations
                    SET on_duty = 0, duty_since = NULL, lat = NULL, lng = NULL, acc_m = NULL, kmh = NULL, batt = NULL, fix_at = NULL
                  WHERE on_duty = 1 AND COALESCE(fix_at, duty_since, updated_at) < :cut',
                ['cut' => $cut]
            )
            : Database::run(
                'UPDATE staff_locations
                    SET on_duty = 0, duty_since = NULL, lat = NULL, lng = NULL, acc_m = NULL, kmh = NULL, batt = NULL, fix_at = NULL
                  WHERE on_duty = 1'
            );
        // a place left behind by an off-duty row (should not happen) is emptied too - all of it
        Database::run(
            'UPDATE staff_locations SET lat = NULL, lng = NULL, acc_m = NULL, kmh = NULL, batt = NULL, fix_at = NULL
              WHERE on_duty = 0 AND (lat IS NOT NULL OR fix_at IS NOT NULL OR batt IS NOT NULL)'
        );
        if (self::trailReady()) {
            $out['trail'] = Database::run(
                'DELETE FROM staff_location_trail WHERE recorded_at < :cut LIMIT 20000',
                ['cut' => date('Y-m-d H:i:s', $now - self::keepDays() * 86400)]
            );
        }
        return $out;
    }
}
