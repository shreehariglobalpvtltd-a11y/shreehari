<?php
/**
 * includes/posjobs.php - the counter's printer from anywhere, and the passenger who writes their own name (sf1, 27 Dec 2026).
 *
 * Owner: "Mehsana ma basera Ahmedabad ko login gare Ahmedabad kai printer ma print hos" and "customer scan garcha, aafnai
 * naam halcha, print hunchha, paisa counter ma dincha".
 *
 * A STATION is a POS (PC or phone) that is on and prints for one counter; it asks every few seconds (seen_at). A print
 * job is given to exactly one station, once: a station that took it and went silent leaves it 'failed', never printed
 * twice by itself. An ASK is only a wish: no seat, no booking, no report. The clerk sells it like any other ticket.
 */
declare(strict_types=1);

if (!defined('SHG_APP')) {
    http_response_code(403);
    exit('Forbidden');
}

require_once __DIR__ . '/counterdesk.php';
require_once __DIR__ . '/seats.php';
require_once __DIR__ . '/quickticket.php';

final class PosJobs
{
    public const ALIVE_S   = 25;     // a station silent this long is off
    public const PRINT_TTL = 7200;   // an older ticket is not printed by itself any more
    public const TAKEN_S   = 90;
    public const ASK_TTL   = 10800;
    public const ASK_OPEN  = 25;     // waiting requests per counter

    public static function ready(): bool
    {
        return CounterDesk::hasColumn('pos_jobs', 'uuid');
    }

    public static function uuid(mixed $u): string
    {
        $u = is_string($u) ? strtolower(trim($u)) : '';
        return preg_match('/^[0-9a-f]{8}(-[0-9a-f]{4}){3}-[0-9a-f]{12}$/', $u) === 1 ? $u : '';
    }

    /** May this person print for / serve that counter? The office any, everybody else their own. */
    public static function mayServe(array $staff, string $desk): bool
    {
        /* an agent sells; a counter's passengers and other sellers' tickets are the counter's own (cs1 scope rules) */
        return CounterDesk::get($desk) !== null && (string) ($staff['role'] ?? '') !== 'agent'
            && (in_array((string) ($staff['role'] ?? ''), ['superadmin', 'manager'], true) || CounterDesk::forAdmin((int) $staff['id'])['code'] === $desk);
    }

    private static function ago(int $s): string
    {
        return date('Y-m-d H:i:s', time() - $s);
    }

    /** Is somebody printing for this counter right now? */
    public static function alive(string $desk): bool
    {
        return Database::exists("SELECT 1 FROM pos_jobs WHERE desk = :d AND kind = 'station' AND state = 'new' AND data LIKE 'p%' AND seen_at >= :s", ['d' => $desk, 's' => self::ago(self::ALIVE_S)]);
    }

    /** @return array<string,bool> counter code => a station is on */
    public static function stations(): array
    {
        return array_fill_keys(array_map('strval', array_column(Database::fetchAll("SELECT DISTINCT desk FROM pos_jobs WHERE kind = 'station' AND state = 'new' AND data LIKE 'p%' AND seen_at >= :s", ['s' => self::ago(self::ALIVE_S)]), 'desk')), true);
    }

    /**
     * One look from a station: it is alive, and what is there for it.
     * @return array{print:list<array{id:string,pnr:string,by:string}>,ask:list<array<string,mixed>>}
     */
    public static function poll(string $desk, string $station, array $staff, string $kiosk, bool $prints = true): array
    {
        $now = date('Y-m-d H:i:s');
        Database::query(
            "INSERT INTO pos_jobs (uuid, kind, desk, state, data, by_admin, ip, created_at, seen_at) VALUES (:u, 'station', :d, 'new', :k, :a, :ip, :n, :n2)
             ON DUPLICATE KEY UPDATE desk = VALUES(desk), state = 'new', data = VALUES(data), by_admin = VALUES(by_admin), ip = VALUES(ip), seen_at = VALUES(seen_at)",
            ['u' => $station, 'd' => $desk, 'k' => ($prints ? 'p' : '') . ($kiosk !== '' ? 'k' . $kiosk : ''), 'a' => (int) $staff['id'], 'ip' => Security::clientIp(), 'n' => $now, 'n2' => $now]
        );
        Database::query("UPDATE pos_jobs SET state = 'failed', note = 'प्रिन्टर भएको फोन / PC बीचमै बन्द भयो - कागज हेर्नुहोस् · The printing device went off' WHERE desk = :d AND kind = 'print' AND state = 'taken' AND seen_at < :s", ['d' => $desk, 's' => self::ago(self::TAKEN_S)]);
        $print = [];
        foreach (!$prints ? [] : Database::fetchAll("SELECT id, uuid, pnr FROM pos_jobs WHERE desk = :d AND kind = 'print' AND state = 'new' AND created_at >= :s ORDER BY id LIMIT 3", ['d' => $desk, 's' => self::ago(self::PRINT_TTL)]) as $j) {
            /* two stations at one counter: only the one whose UPDATE counts prints it */
            if (Database::update('pos_jobs', ['state' => 'taken', 'station' => $station, 'seen_at' => $now], "id = :i AND state = 'new'", ['i' => (int) $j['id']]) === 1) {
                $print[] = ['id' => (string) $j['uuid'], 'pnr' => (string) $j['pnr']];
            }
        }
        $ask = [];
        if ($kiosk !== '') {
            /* one device takes a request (and prints its slip); it is told again until it is settled, in case an answer got lost */
            Database::query("UPDATE pos_jobs SET state = 'taken', station = :me WHERE desk = :d AND kind = 'ask' AND state = 'new' AND created_at >= :s", ['me' => $station, 'd' => $desk, 's' => self::ago(self::ASK_TTL)]);
            foreach (Database::fetchAll("SELECT uuid, data, created_at FROM pos_jobs WHERE desk = :d AND kind = 'ask' AND state = 'taken' AND station = :me AND created_at >= :s ORDER BY id LIMIT 30", ['d' => $desk, 'me' => $station, 's' => self::ago(self::ASK_TTL)]) as $j) {
                $ask[] = ['id' => (string) $j['uuid'], 'at' => date('c', (int) strtotime((string) $j['created_at']))] + (array) json_decode((string) $j['data'], true);
            }
        }
        return ['print' => $print, 'ask' => $ask];
    }

    /** Ask a counter to print this ticket. @return array{id:string,alive:bool} */
    public static function send(string $uuid, string $desk, string $pnr, int $by): array
    {
        $now = date('Y-m-d H:i:s');
        Database::insertIgnore('pos_jobs', ['uuid' => $uuid, 'kind' => 'print', 'desk' => $desk, 'state' => 'new', 'pnr' => $pnr, 'by_admin' => $by, 'created_at' => $now, 'seen_at' => $now]);
        return ['id' => $uuid, 'alive' => self::alive($desk)];
    }

    /** @return array{state:string,note:string}|null how a print job of mine went */
    public static function state(string $uuid, int $by): ?array
    {
        $r = Database::fetch("SELECT state, note FROM pos_jobs WHERE uuid = :u AND kind = 'print' AND by_admin = :a", ['u' => $uuid, 'a' => $by]);
        return $r === null ? null : ['state' => (string) $r['state'], 'note' => (string) ($r['note'] ?? '')];
    }

    public static function finish(string $uuid, string $desk, bool $ok, string $note, string $kind, ?string $pnr = null): bool
    {
        $set = ['state' => $ok ? 'done' : 'failed', 'note' => $note !== '' ? mb_substr($note, 0, 190) : null, 'seen_at' => date('Y-m-d H:i:s')];
        if ($pnr !== null) {
            $set['pnr'] = $pnr;
        }
        return Database::update('pos_jobs', $set, "uuid = :u AND desk = :d AND kind = :k AND state IN ('new', 'taken')", ['u' => $uuid, 'd' => $desk, 'k' => $kind]) > 0;
    }

    /* ---------- the passenger's own name (public) ---------- */

    /**
     * Is this counter taking requests from passengers now, and does the phone hold the key of the code shown there?
     * Without the key anyone on the internet could make the counter print.
     */
    public static function kioskOpen(string $desk, string $key): bool
    {
        if (preg_match('/^[a-z0-9]{10,24}$/', $key) !== 1) {
            return false;
        }
        return Database::exists("SELECT 1 FROM pos_jobs WHERE desk = :d AND kind = 'station' AND state = 'new' AND (data = :k1 OR data = :k2) AND seen_at >= :s", ['d' => $desk, 'k1' => 'k' . $key, 'k2' => 'pk' . $key, 's' => self::ago(self::ALIVE_S)]);
    }

    /**
     * What a passenger typed, cut to size. Nothing in it is trusted: the price is the clerk's own sale.
     * @return array<string,mixed>
     */
    public static function wish(array $in): array
    {
        $t = static fn(string $k, int $n): string => trim((string) preg_replace('/[\s<>]+/u', ' ', Security::clean(is_scalar($in[$k] ?? null) ? (string) $in[$k] : '', $n)));
        $w = ['name' => $t('name', 60), 'phone' => preg_replace('/\D/', '', $t('phone', 20)) ?? '', 'country' => $t('country', 2) === 'NP' ? 'NP' : 'IN', 'gender' => $t('gender', 6) === 'Female' ? 'Female' : 'Male',
              'dir' => $t('dir', 8) === 'toIndia' ? 'toIndia' : 'toNepal', 'date' => $t('date', 10), 'stop' => $t('stop', 120), 'seats' => max(1, min(6, (int) $t('seats', 2))), 'sid' => max(0, (int) $t('sid', 12)),
              'seatNos' => array_slice(array_values(array_unique(array_filter(array_map(static fn($s): string => is_string($s) ? strtoupper($s) : '', is_array($in['seatNos'] ?? null) ? $in['seatNos'] : []), static fn(string $s): bool => preg_match('/^[A-Z0-9]{1,6}$/', $s) === 1))), 0, 6)];
        if (mb_strlen($w['name']) < 2 || preg_match('/\p{L}/u', $w['name']) !== 1) {
            throw new RuntimeException('नाम लेख्नुहोस् · Enter your name');
        }
        if (strlen($w['phone']) !== 10) {
            throw new RuntimeException('मोबाइल नम्बर १० अंकको लेख्नुहोस् · Enter a 10-digit mobile number');
        }
        if (!Security::isValidDate($w['date']) || $w['date'] < todayISO() || $w['date'] > addDaysISO(todayISO(), 60)) {
            throw new RuntimeException('मिति छान्नुहोस् · Choose the date');
        }
        $w['fare'] = 0;
        if ($w['sid'] > 0 && $w['stop'] !== '') {      // the day's own fare, never the phone's word
            try {
                $s = Seats::scheduleById($w['sid']);
                $r = array_column(QuickTicket::routes(), null, 'id')[(int) $s['route_id']] ?? null;
                $w['fare'] = $r !== null && (string) $s['travel_date'] === $w['date'] ? QuickTicket::seatFare($r, $s, $w['stop']) : 0;
            } catch (Throwable $e) {
                $w['fare'] = 0;
            }
        }
        if ($w['seatNos'] !== []) {
            $w['seats'] = count($w['seatNos']);
            $coach = $w['sid'] > 0 ? Seats::coachForSchedule($w['sid']) : 'sleeper';
            $w['labels'] = array_map(static fn(string $s): string => Seats::displayLabel($s, $coach, $coach === 'seater' ? 'seater' : 'sharing'), $w['seatNos']);
        }
        return $w;
    }

    /** @return array{no:string,id:string} */
    public static function ask(string $uuid, string $desk, array $wish, string $ip): array
    {
        $old = Database::fetch("SELECT id FROM pos_jobs WHERE uuid = :u AND kind = 'ask' AND desk = :d", ['u' => $uuid, 'd' => $desk]);
        if ($old === null) {
            $open = Database::fetchAll("SELECT data FROM pos_jobs WHERE desk = :d AND kind = 'ask' AND state IN ('new', 'taken') AND created_at >= :s", ['d' => $desk, 's' => self::ago(self::ASK_TTL)]);
            foreach ($open as $o) {
                if ((string) (((array) json_decode((string) $o['data'], true))['phone'] ?? '') === $wish['phone']) {
                    throw new RuntimeException('यो नम्बरको अनुरोध काउन्टरमा पुगिसक्यो, पैसा दिनुहोस् · Your request is already at the counter');
                }
            }
            if (count($open) >= self::ASK_OPEN) {
                throw new RuntimeException('अहिले भीड छ, काउन्टरमा भन्नुहोस् · Please ask at the counter');
            }
            /* the counter's own WiFi is one address and may ask freely; any other address may leave eight unsettled */
            if (!Database::exists("SELECT 1 FROM pos_jobs WHERE desk = :d AND kind = 'station' AND ip = :i AND seen_at >= :s", ['d' => $desk, 'i' => $ip, 's' => self::ago(600)])
                && (int) Database::scalar("SELECT COUNT(*) FROM pos_jobs WHERE desk = :d AND kind = 'ask' AND ip = :i AND state IN ('new', 'taken') AND created_at >= :s", ['d' => $desk, 'i' => $ip, 's' => self::ago(self::ASK_TTL)], 0) >= 8) {
                throw new RuntimeException('काउन्टरमा भन्नुहोस् · Please ask at the counter');
            }
            $now = date('Y-m-d H:i:s');
            Database::insertIgnore('pos_jobs', ['uuid' => $uuid, 'kind' => 'ask', 'desk' => $desk, 'state' => 'new', 'data' => json_encode($wish, JSON_UNESCAPED_UNICODE), 'ip' => $ip, 'created_at' => $now, 'seen_at' => $now]);
            $old = Database::fetch('SELECT id FROM pos_jobs WHERE uuid = :u', ['u' => $uuid]);
        }
        return ['no' => strtoupper(substr($uuid, 0, 4)), 'id' => $uuid];
    }

    /** Old rows go: a passenger's name is not kept here longer than needed. */
    public static function clean(): int
    {
        return self::ready() ? Database::query("DELETE FROM pos_jobs WHERE seen_at < :s", ['s' => self::ago(3 * 86400)])->rowCount() : 0;
    }
}
