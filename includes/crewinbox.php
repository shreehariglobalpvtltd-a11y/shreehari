<?php
/**
 * =====================================================================
 *  CrewInbox - messages TO the bus crew's phone (ops3, owner 1 Dec 2026)
 *
 *  Owner: "office le driver lai message garda phone bajos, vibrate hos".
 *  The S Hari Driver app (1.2.0+) already rings every entry of an
 *  `alerts` list in its ping / busping / me reply on its alert channel
 *  (Notes.alerts: {id, title, body, tel?}, each id shown once). This is
 *  the server side that was missing:
 *
 *    send()      the office writes to a trip's crew (Bus Control), or the
 *                office resolving an SOS answers it (sosAck)
 *    forDriver() what one crew phone should get now: its own rows + rows
 *                for its bus / its running departure, not expired, newest
 *                first, max 20 - the app keeps the ids it already showed
 *
 *  No coordinates, no passenger data; a phone number only in `tel` (the
 *  app's Call button). Switch crew_alerts_on; table crew_alerts
 *  (database/upgrade-2026-12-01-ops3-crew-inbox.sql). Never throws to a
 *  caller that only wanted a reply list.
 * =====================================================================
 */
declare(strict_types=1);

if (!defined('SHG_APP')) {
    http_response_code(403);
    exit('Forbidden');
}

final class CrewInbox
{
    public const TABLE = 'crew_alerts';
    public const KINDS = ['office_msg', 'sos_ack', 'system'];
    public const TEXT_MAX = 200;

    private static ?bool $ready = null;

    public static function on(): bool
    {
        return Settings::getBool('crew_alerts_on', true) && self::ready();
    }

    public static function ready(): bool
    {
        if (self::$ready === null) {
            try {
                self::$ready = (int) Database::scalar(
                    "SELECT COUNT(*) FROM information_schema.TABLES WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'crew_alerts'", [], 0
                ) === 1;
            } catch (Throwable $e) {
                self::$ready = false;
            }
        }
        return self::$ready;
    }

    public static function reset(): void
    {
        self::$ready = null;
    }

    private static function hours(): int
    {
        return max(1, min(24, Settings::getInt('crew_alert_hours', 6)));
    }

    /**
     * Who should get a message for this departure: the trip's own driver, the drivers whose
     * "which bus" is the departure's bus, the bus's default driver.
     *
     * @return array{driverIds: list<int>, busId: ?int}
     */
    public static function crewOf(int $scheduleId): array
    {
        $ids = [];
        $busId = null;
        try {
            $s = Database::fetch('SELECT id, bus_id, driver_id FROM schedules WHERE id = :s', ['s' => $scheduleId]);
            if ($s === null) {
                return ['driverIds' => [], 'busId' => null];
            }
            $busId = $s['bus_id'] !== null ? (int) $s['bus_id'] : null;
            if (!empty($s['driver_id'])) {
                $ids[] = (int) $s['driver_id'];
            }
            require_once __DIR__ . '/tripcrew.php';
            $ids[] = TripCrew::of($scheduleId)['id'] ?? 0;   // tc1: this trip's conductor
            try {
                $lt = Database::fetch("SELECT driver_id FROM live_trips WHERE schedule_id = :s AND status IN ('running','paused') ORDER BY id DESC LIMIT 1", ['s' => $scheduleId]);
                if ($lt !== null && !empty($lt['driver_id'])) {
                    $ids[] = (int) $lt['driver_id'];
                }
            } catch (Throwable $e) {
            }
            if ($busId !== null) {
                $hasBusCol = (int) Database::scalar(
                    "SELECT COUNT(*) FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'drivers' AND COLUMN_NAME = 'bus_id'", [], 0
                ) > 0;
                if ($hasBusCol) {
                    foreach (Database::fetchAll('SELECT id FROM drivers WHERE bus_id = :b AND is_active = 1', ['b' => $busId]) as $d) {
                        $ids[] = (int) $d['id'];
                    }
                }
                $def = Database::scalar('SELECT default_driver_id FROM buses WHERE id = :b', ['b' => $busId]);
                if ($def !== null && (int) $def > 0) {
                    $ids[] = (int) $def;
                }
            }
        } catch (Throwable $e) {
        }
        return ['driverIds' => array_values(array_unique(array_filter($ids))), 'busId' => $busId];
    }

    /**
     * One message to a departure's crew (one row per crew member, so each phone shows it once).
     *
     * @return int rows written (0 = nobody to tell / switched off)
     */
    public static function send(int $scheduleId, string $kind, string $title, string $body, ?string $tel, bool $urgent, ?int $byAdmin): int
    {
        if (!self::on()) {
            return 0;
        }
        $kind  = in_array($kind, self::KINDS, true) ? $kind : 'office_msg';
        $title = mb_substr(trim(strip_tags($title)), 0, 120);
        $body  = mb_substr(trim(strip_tags($body)), 0, 400);
        $tel   = $tel !== null ? (string) preg_replace('/[^0-9+]/', '', $tel) : '';
        if ($title === '' && $body === '') {
            return 0;
        }
        $crew = self::crewOf($scheduleId);
        if ($crew['driverIds'] === []) {
            return 0;
        }
        $n = 0;
        $exp = date('Y-m-d H:i:s', time() + self::hours() * 3600);
        foreach ($crew['driverIds'] as $did) {
            Database::insert(self::TABLE, [
                'driver_id' => $did, 'bus_id' => $crew['busId'], 'schedule_id' => $scheduleId,
                'kind' => $kind, 'title' => $title !== '' ? $title : 'S Hari कार्यालय · Office', 'body' => $body,
                'tel' => $tel !== '' ? mb_substr($tel, 0, 20) : null, 'urgent' => $urgent ? 1 : 0,
                'created_by' => $byAdmin, 'expires_at' => $exp,
            ]);
            $n++;
        }
        return $n;
    }

    /**
     * The office resolved an SOS / breakdown: tell that crew "office has seen it" (urgent).
     */
    public static function sosAck(int $eventId, int $adminId): int
    {
        if (!self::on()) {
            return 0;
        }
        try {
            $ev = Database::fetch('SELECT id, schedule_id, kind, driver_ref FROM driver_events WHERE id = :i', ['i' => $eventId]);
            if ($ev === null) {
                return 0;
            }
            $tel = '';
            try {
                require_once __DIR__ . '/tripevents.php';
                $cfg = TripEvents::config();
                $tel = (string) ($cfg['officeTel'] ?? '');
            } catch (Throwable $e) {
            }
            $what = (string) $ev['kind'] === 'breakdown' ? '🔧 ब्रेकडाउन' : '🆘 SOS';
            $title = '✅ अफिसले देख्यो · Office has seen it';
            $body  = $what . ' — सहयोग आउँदैछ, फोन खुला राख्नुहोस् · Help is coming, keep your phone on.';
            if (!empty($ev['schedule_id'])) {
                return self::send((int) $ev['schedule_id'], 'sos_ack', $title, $body, $tel, true, $adminId);
            }
            /* pro1 (24 Dec 2026): an SOS sent without a trip has no departure - the answer goes to the person who sent it
               (driver_ref "D<id>"). They never heard back. */
            if (preg_match('/^D(\d+)$/', (string) ($ev['driver_ref'] ?? ''), $m) !== 1 || !self::ready()) {
                return 0;
            }
            Database::insert(self::TABLE, [
                'driver_id' => (int) $m[1], 'bus_id' => null, 'schedule_id' => null,
                'kind' => 'sos_ack', 'title' => $title, 'body' => $body,
                'tel' => $tel !== '' ? mb_substr((string) preg_replace('/[^0-9+]/', '', $tel), 0, 20) : null, 'urgent' => 1,
                'created_by' => $adminId, 'expires_at' => date('Y-m-d H:i:s', time() + self::hours() * 3600),
            ]);
            return 1;
        } catch (Throwable $e) {
            return 0;
        }
    }

    /**
     * What one crew phone gets now (the app shows each id once).
     *
     * @return list<array{id:string, kind:string, title:string, body:string, tel?:string, urgent:bool, at:string}>
     */
    public static function forDriver(int $driverId, ?int $busId = null, int $limit = 20): array
    {
        if (!self::on() || $driverId <= 0) {
            return [];
        }
        try {
            $rows = Database::fetchAll(
                'SELECT id, kind, title, body, tel, urgent, created_at FROM ' . self::TABLE . '
                  WHERE driver_id = :d AND expires_at > NOW() AND read_at IS NULL
                  ORDER BY id DESC LIMIT ' . max(1, min(20, $limit)),
                ['d' => $driverId]
            );
        } catch (Throwable $e) {
            return [];
        }
        $out = [];
        foreach ($rows as $r) {
            $a = ['id' => 'ca' . (int) $r['id'], 'kind' => (string) $r['kind'], 'title' => (string) $r['title'],
                'body' => (string) $r['body'], 'urgent' => (int) $r['urgent'] === 1, 'at' => date('c', (int) strtotime((string) $r['created_at']))];
            if ((string) ($r['tel'] ?? '') !== '') {
                $a['tel'] = (string) $r['tel'];
            }
            $out[] = $a;
        }
        return $out;
    }

    /** The crew read them (driver app 1.5.0+ posts {action:'ack', ids:['ca12', ...]}). */
    public static function ack(int $driverId, array $ids): int
    {
        if (!self::ready() || $driverId <= 0) {
            return 0;
        }
        $n = 0;
        foreach (array_slice($ids, 0, 50) as $id) {
            $num = (int) preg_replace('/\D/', '', (string) $id);
            if ($num <= 0) {
                continue;
            }
            $n += Database::run('UPDATE ' . self::TABLE . ' SET read_at = NOW() WHERE id = :i AND driver_id = :d AND read_at IS NULL',
                ['i' => $num, 'd' => $driverId]);
        }
        return $n;
    }
}
