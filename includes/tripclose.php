<?php
/**
 * includes/tripclose.php - tc1 (1 Jan 2027): one press closes a finished trip.
 *
 * The close freezes what the other pages already count (seats and boarding: booking_passengers; income and costs:
 * TripExpense::tripPnl; fares still due: ChalaniPng::departureMoney). It adds no money anywhere: cash handed over is a
 * note beside them. After it, a cost of that trip is refused until the trip is opened again, with a reason.
 * Nothing is sent to a passenger and the trip's own status does not change.
 */
declare(strict_types=1);
if (!defined('SHG_APP')) { http_response_code(403); exit('Forbidden'); }

require_once __DIR__ . '/tripcrew.php';
require_once __DIR__ . '/tripexpense.php';
require_once __DIR__ . '/moneybook.php';

final class TripClose
{
    public const MIGRATION = 'database/upgrade-2027-01-01-tc1-trip-close.sql';
    public const DAYS = 45;   // how far back the "not closed" list looks

    private static ?bool $ready = null;

    public static function ready(): bool
    {
        if (self::$ready === null) {
            try {
                Database::query('SELECT live_key FROM trip_closes LIMIT 0');
                self::$ready = true;
            } catch (Throwable $e) {
                self::$ready = false;
            }
        }
        return self::$ready;
    }

    /** @return array<string, mixed>|null the live close of a trip */
    public static function live(int $scheduleId): ?array
    {
        return self::ready() ? Database::fetch('SELECT c.*, a.full_name AS by_name FROM trip_closes c LEFT JOIN admins a ON a.id = c.closed_by WHERE c.live_key = :s', ['s' => $scheduleId]) : null;
    }

    /** Every writer of trip_expenses asks this first. */
    public static function refuseIfClosed(?int $scheduleId): void
    {
        if ((int) $scheduleId > 0 && self::live((int) $scheduleId) !== null) {
            throw new RuntimeException('यो ट्रिप बन्द भइसक्यो। पहिले "ट्रिप बन्द" पेजमा खोल्नुहोस् · This trip is closed; the office opens it again on the Trip close page first.');
        }
    }

    /** When the coach should be at its last stop. */
    private static function endTs(array $t): int
    {
        $dep = (int) strtotime($t['travel_date'] . ' ' . $t['dep_time']);
        $arr = !empty($t['arr_time']) ? (int) strtotime($t['travel_date'] . ' ' . $t['arr_time'] . ' +' . max(0, (int) $t['day_offset']) . ' days') : 0;
        return ($arr > $dep ? $arr : $dep + 36 * 3600) + max(0, (int) $t['delay_minutes']) * 60;
    }

    private const TRIP = "SELECT s.id, s.travel_date, s.status, s.slot, s.delay_minutes, s.driver_id, COALESCE(s.dep_time_override, r.dep_time) AS dep_time, r.arr_time, r.day_offset,
                                 r.from_city, r.to_city, r.route_code, COALESCE(b.bus_number, b.bus_name, '') AS bus, d.full_name AS driver_name
                            FROM schedules s JOIN routes r ON r.id = s.route_id LEFT JOIN buses b ON b.id = COALESCE(s.bus_id, r.bus_id) LEFT JOIN drivers d ON d.id = s.driver_id";

    /** What the close freezes, as it stands now. @return array{seats: int, boarded: int, no_show: int, income: float, expenses: float, due: float, pending: int} */
    public static function figures(int $scheduleId): array
    {
        require_once __DIR__ . '/crewboard.php';
        require_once __DIR__ . '/chalanipng.php';
        $ns = CrewBoard::noShowReady() ? 'SUM(bp.no_show_at IS NOT NULL AND bp.boarded_at IS NULL)' : '0';
        $p  = Database::fetch("SELECT COUNT(*) AS n, COALESCE(SUM(bp.boarded_at IS NOT NULL), 0) AS b, COALESCE($ns, 0) AS ns
                                 FROM booking_passengers bp JOIN booking_legs l ON l.id = bp.leg_id JOIN bookings k ON k.id = bp.booking_id
                                WHERE l.schedule_id = :s AND k.status IN ('confirmed','completed')", ['s' => $scheduleId]) ?? [];
        $m  = TripExpense::tripPnl($scheduleId);
        $dm = ChalaniPng::departureMoney($scheduleId);
        $due = (float) ($dm['totals']['boardDue'] ?? 0);
        foreach ($dm['rows'] as $row) {   // a confirmed ticket the office marked due, or whose payment is not checked yet
            if ($row['booking_status'] !== 'pending' && in_array($dm['pmBook'][(int) $row['booking_id']] ?? '', ['due', 'pending'], true)) {
                $due += (float) $dm['farePer']($row) + (float) $dm['extraOnRow']($row);
            }
        }
        return ['seats' => (int) ($p['n'] ?? 0), 'boarded' => (int) ($p['b'] ?? 0), 'no_show' => (int) ($p['ns'] ?? 0), 'income' => (float) $m['income'], 'expenses' => (float) $m['expenses'],
                'due' => round($due, 2),
                'pending' => (int) Database::scalar("SELECT COUNT(DISTINCT k.id) FROM booking_legs l JOIN bookings k ON k.id = l.booking_id WHERE l.schedule_id = :s AND k.status = 'pending'", ['s' => $scheduleId], 0)];
    }

    /** What the office should look at before it closes. None of them stops the close. @return list<string> */
    public static function warnings(array $f, int $crewCash): array
    {
        $w = [];
        $un = $f['seats'] - $f['boarded'] - $f['no_show'];
        if ($f['due'] > 0)       { $w[] = 'भाडा बाँकी ' . inr($f['due']); }
        if ($crewCash > 0)       { $w[] = 'स्टाफले उठाएको नगद नबुझेका ' . $crewCash . ' टिकट'; }
        if ($f['pending'] > 0)   { $w[] = 'पैसा नजाँचेका ' . $f['pending'] . ' बुकिङ'; }
        if ($f['expenses'] <= 0) { $w[] = 'खर्च लेखिएको छैन'; }
        if ($un > 0)             { $w[] = 'चढेको चिन्ह नलागेका ' . $un . ' यात्रु'; }
        return $w;
    }

    /** Finished trips with a passenger or a cost and no close yet, newest first. @return list<array<string, mixed>> */
    public static function open(?int $now = null): array
    {
        $now ??= time();
        $out = [];
        $ids = [];
        foreach (Database::fetchAll(self::TRIP . " WHERE s.travel_date BETWEEN :a AND :b
                    AND NOT EXISTS (SELECT 1 FROM trip_closes c WHERE c.live_key = s.id)
                    AND (EXISTS (SELECT 1 FROM trip_expenses e WHERE e.schedule_id = s.id)
                         OR (s.status <> 'cancelled' AND EXISTS (SELECT 1 FROM booking_legs l JOIN bookings k ON k.id = l.booking_id WHERE l.schedule_id = s.id AND k.status IN ('confirmed','completed'))))
                  ORDER BY s.travel_date DESC, dep_time DESC", ['a' => date('Y-m-d', $now - self::DAYS * 86400), 'b' => date('Y-m-d', $now)]) as $t) {
            if ($t['status'] !== 'cancelled' && self::endTs($t) > $now) { continue; }
            $out[] = $t;
            $ids[] = (int) $t['id'];
        }
        $crew = TripCrew::ofMany($ids);
        foreach ($out as &$t) {
            $t['f'] = self::figures((int) $t['id']);
            $t['conductor'] = $crew[(int) $t['id']] ?? null;
            $t['warn'] = self::warnings($t['f'], self::crewCash((int) $t['id']));
        }
        return $out;
    }

    /** Tickets whose boarding cash is still with the crew. */
    private static function crewCash(int $scheduleId): int
    {
        require_once __DIR__ . '/crewboard.php';
        return count(CrewBoard::cashWithCrew('l.schedule_id = :tcs', ['tcs' => $scheduleId]));
    }

    /** @return list<array<string, mixed>> closed (and re-opened) trips, newest first, with what changed since; $day = every close of that travel date */
    public static function closed(int $limit = 60, string $day = ''): array
    {
        $rows = Database::fetchAll('SELECT c.*, a.full_name AS by_name, o.full_name AS open_name, d.full_name AS conductor, v.full_name AS driver, s.travel_date, r.from_city, r.to_city, COALESCE(b.bus_number, b.bus_name, \'\') AS bus
                                      FROM trip_closes c JOIN schedules s ON s.id = c.schedule_id JOIN routes r ON r.id = s.route_id LEFT JOIN buses b ON b.id = COALESCE(s.bus_id, r.bus_id)
                                      LEFT JOIN admins a ON a.id = c.closed_by LEFT JOIN admins o ON o.id = c.reopened_by LEFT JOIN drivers d ON d.id = c.conductor_id LEFT JOIN drivers v ON v.id = c.driver_id
                                     ' . ($day !== '' ? 'WHERE s.travel_date = :d ' : '') . 'ORDER BY c.id DESC LIMIT ' . max(1, min(300, $limit)), $day !== '' ? ['d' => $day] : []);
        foreach ($rows as &$r) {
            $r['moved'] = [];
            if ($r['live_key'] === null) { continue; }
            $m = TripExpense::tripPnl((int) $r['schedule_id']);
            foreach (['income' => 'आम्दानी', 'expenses' => 'खर्च'] as $k => $l) {
                if (abs($m[$k] - (float) $r[$k]) >= 0.01) { $r['moved'][] = $l . ' अहिले ' . inr($m[$k]); }
            }
        }
        return $rows;
    }

    /** Close one trip. Pressed twice = one close. */
    public static function close(int $scheduleId, mixed $cash, string $note, int $by, ?int $now = null): void
    {
        $now ??= time();
        $handed = trim((string) $cash) === '' ? null : MoneyBook::money($cash, true);
        if ($handed !== null && $handed < 0) { throw new RuntimeException('रकम मिलेन · Enter a correct amount.'); }
        $note   = Security::clean($note, 190);
        Database::transaction(static function () use ($scheduleId, $handed, $note, $by, $now): void {
            if (Database::fetchForUpdate('SELECT id FROM schedules WHERE id = :i', ['i' => $scheduleId]) === []) {
                throw new RuntimeException('ट्रिप भेटिएन · Trip not found.');
            }
            if (self::live($scheduleId) !== null) { return; }
            $t = Database::fetch(self::TRIP . ' WHERE s.id = :i', ['i' => $scheduleId]);
            if ($t['status'] !== 'cancelled' && self::endTs($t) > $now) {
                throw new RuntimeException('बस अझै बाटोमा छ, पुगेपछि बन्द गर्नुहोस् · The bus is still on its way; close it after it arrives.');
            }
            $f   = self::figures($scheduleId);
            $row = ['schedule_id' => $scheduleId, 'live_key' => $scheduleId, 'seats' => $f['seats'], 'boarded' => $f['boarded'], 'no_show' => $f['no_show'],
                    'income' => $f['income'], 'expenses' => $f['expenses'], 'due' => $f['due'], 'cash_handed' => $handed, 'conductor_id' => TripCrew::of($scheduleId)['id'] ?? null,
                    'driver_id' => (int) ($t['driver_id'] ?? 0) ?: null, 'note' => $note !== '' ? $note : null, 'closed_by' => $by, 'closed_at' => date('Y-m-d H:i:s', $now)];
            Database::insert('trip_closes', $row);
            Logger::audit('trip.close', 'schedule', (string) $scheduleId, null, $row, 'Trip closed by admin #' . $by);
        });
    }

    /** Open a closed trip again; the old close stays in the list. */
    public static function reopen(int $closeId, string $reason, int $by): void
    {
        $reason = MoneyBook::reason($reason);
        $n = Database::update('trip_closes', ['live_key' => null, 'reopened_by' => $by, 'reopened_at' => date('Y-m-d H:i:s'), 'reopen_reason' => $reason], 'id = :i AND live_key IS NOT NULL', ['i' => $closeId]);
        if ($n === 0) { throw new RuntimeException('यो पहिले नै खुला छ · It is already open.'); }
        Logger::audit('trip.reopen', 'trip_closes', (string) $closeId, null, ['reason' => $reason], 'Trip opened again by admin #' . $by);
    }
}
