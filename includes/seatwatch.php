<?php
/**
 * includes/seatwatch.php - the office hears of a visitor who opens, holds or leaves a seat (sw1, 2 Jan 2027).
 *
 * Owner: "online जसले सिट खोल्छ, थिच्छ वा नतिरी छोड्छ, admin लाई खबर। एक visitor, एक खबर। बन्द गर्न मिल्ने।"
 *
 * One row per visitor, day and bus. The visitor is a hash of the browser's own hold key, never a person; a name and a number
 * are there only when the visitor typed them for a booking. One bell notice per visitor and day, rewritten as things move on.
 * It only watches: it decides nothing about a seat, and when it fails the sale goes on. Staff are not visitors.
 * Switch: seat_watch_level = all (every try, the default) / holds (a notice only from the first held seat on) / off.
 */
declare(strict_types=1);
if (!defined('SHG_APP')) { http_response_code(403); exit('Forbidden'); }

require_once __DIR__ . '/adminalerts.php';
require_once __DIR__ . '/counterdesk.php';
require_once __DIR__ . '/holdrelease.php';

final class SeatWatch
{
    public const STAGES = ['open' => 'सिट हेर्‍यो', 'hold' => 'सिट समात्यो', 'pay' => 'बुक गर्‍यो, पैसा बाँकी', 'sold' => 'टिकट काट्यो', 'left' => 'नकाटी गयो', 'expired' => 'समय सकियो, तिरेन'];
    private const RANK  = ['left' => 0, 'expired' => 0, 'open' => 1, 'hold' => 2, 'pay' => 3, 'sold' => 4];

    public static function ready(): bool
    {
        return CounterDesk::hasColumn('seat_watch', 'visitor');
    }

    public static function on(): bool
    {
        return self::level() !== 'off' && self::ready();
    }

    public static function level(): string
    {
        $l = Settings::getString('seat_watch_level', 'all');
        return in_array($l, ['all', 'holds', 'off'], true) ? $l : 'all';
    }

    public static function visitor(): string
    {
        return substr(hash('sha256', Auth::lockToken() . '|' . date('Y-m-d')), 0, 40);
    }

    /** Where the visitor is: the site, the phone app, or a counter's / agent's own ticket link. */
    public static function source(): string
    {
        if (preg_match('#/b/([A-Za-z0-9-]{2,16})/?(?:$|[?\#])#', (string) ($_SERVER['HTTP_REFERER'] ?? ''), $m) === 1) {
            return 'link:' . strtoupper($m[1]);
        }
        $ua = (string) ($_SERVER['HTTP_USER_AGENT'] ?? '');
        return preg_match('/FBAN|FBAV|Instagram/', $ua) === 1 ? 'facebook' : (str_contains($ua, '; wv)') ? 'app' : 'web');
    }

    public static function sourceLabel(string $s): string
    {
        return $s === 'app' ? 'App' : ($s === 'facebook' ? 'Facebook' : (str_starts_with($s, 'link:') ? 'लिङ्क ' . substr($s, 5) : 'वेबसाइट'));
    }

    /** @param list<string> $seats the seats held now; [] = just looking */
    public static function note(int $sid, string $stage, array $seats = [], array $who = []): void
    {
        try {
            /* no cookie came back = a robot or a first hit: nobody is looking at a map yet */
            if ($sid <= 0 || !isset(self::RANK[$stage]) || empty($_COOKIE[session_name()]) || !self::on() || Auth::isSellingStaff() || Auth::admin() !== null) {
                return;
            }
            $v = self::visitor();
            if ($stage === 'open') {                 // the map asks again every few seconds: one write in five minutes is enough
                $seen = (int) ($_SESSION['seat_watch'][$sid] ?? 0);
                if ($seen > time() - 300) { return; }
                $_SESSION['seat_watch'] = [$sid => time()] + array_slice((array) ($_SESSION['seat_watch'] ?? []), 0, 10, true);
            }
            /* a script with fresh cookies cannot fill the bell: 40 new lookers an hour from one address, holds and sales always */
            if ($stage === 'open' && !Security::rateLimit('seat_watch', Security::clientIp(), 40, 3600)) { return; }
            self::write($v, $sid, $stage, $seats, $who, self::source());
        } catch (Throwable $e) {
            Logger::warning('seat watch skipped', ['e' => $e->getMessage()]);
        }
    }

    /** A public booking was made: paid / pay on the bus = sold, waiting for money = pay. */
    public static function booked(int $bookingId): void
    {
        try {
            if ($bookingId <= 0 || !self::on()) { return; }
            $b = Database::fetch('SELECT b.id, b.status, b.contact_phone, l.schedule_id FROM bookings b JOIN booking_legs l ON l.booking_id = b.id WHERE b.id = :b ORDER BY l.id LIMIT 1', ['b' => $bookingId]);
            if ($b === null) { return; }
            $p = Database::fetchAll('SELECT p.seat_no, p.full_name, b.booking_mode FROM booking_passengers p JOIN bookings b ON b.id = p.booking_id WHERE p.booking_id = :b ORDER BY p.id', ['b' => $bookingId]);
            $beds = []; foreach ($p as $x) { array_push($beds, ...(Seats::physicalSeats((string) $x['seat_no'], (string) ($x['booking_mode'] ?: 'sharing')) ?: [(string) $x['seat_no']])); }      // a cabin = its beds, the names the map and the holds use
            self::note((int) $b['schedule_id'], in_array($b['status'], ['confirmed', 'completed'], true) ? 'sold' : 'pay', array_values(array_unique($beds)),
                ['name' => (string) ($p[0]['full_name'] ?? ''), 'phone' => isPlaceholderPhone((string) $b['contact_phone']) ? '' : (string) $b['contact_phone'], 'booking' => $bookingId]);
        } catch (Throwable $e) {
            Logger::warning('seat watch skipped', ['e' => $e->getMessage()]);
        }
    }

    private static function write(string $v, int $sid, string $stage, array $seats, array $who, string $src): void
    {
        $now = date('Y-m-d H:i:s');
        $key = ['v' => $v, 's' => $sid];
        $s   = mb_substr(implode(',', array_slice(array_map('strval', $seats), 0, 20)), 0, 120);
        $n   = Database::run('INSERT IGNORE INTO seat_watch (visitor, schedule_id, stage, seats, source, first_at, last_at) VALUES (:v, :s, :g, :t, :c, :n, :m)',
            $key + ['g' => $stage, 't' => $s, 'c' => $src, 'n' => $now, 'm' => $now]);
        $r = (array) Database::fetch('SELECT * FROM seat_watch WHERE visitor = :v AND schedule_id = :s', $key);
        /* looking again never hides what was done: a sold or held row stays so; one that had left is back */
        $to  = $stage === 'open' && self::RANK[(string) $r['stage']] > 1 || (string) $r['stage'] === 'sold' && $stage !== 'sold' ? (string) $r['stage'] : $stage;
        $set = ['stage' => $to, 'last_at' => $now];
        if ($seats !== []) { $set['seats'] = $s; }
        if (($who['name'] ?? '') !== '') { $set['full_name'] = mb_substr((string) $who['name'], 0, 120); }
        if (($who['phone'] ?? '') !== '') { $set['phone'] = mb_substr((string) $who['phone'], 0, 20); }
        if (($who['booking'] ?? 0) > 0) { $set['booking_id'] = (int) $who['booking']; }
        Database::update('seat_watch', $set, 'id = :i', ['i' => (int) $r['id']]);
        if ($n > 0 || $to !== (string) $r['stage'] || (isset($set['seats']) && $set['seats'] !== (string) $r['seats'])) {
            self::tell($set + $r);
        }
    }

    /** @param array<string,mixed> $r a seat_watch row */
    private static function tell(array $r): void
    {
        $stage = (string) $r['stage'];
        if (in_array($stage, ['left', 'expired', 'open'], true) && Database::exists("SELECT 1 FROM seat_watch WHERE visitor = :v AND stage = 'sold'", ['v' => (string) $r['visitor']])) {
            return;      // bought on another bus the same day: the notice keeps saying so
        }
        $t = Database::fetch('SELECT r.from_city, r.to_city, s.travel_date, b.bus_name FROM schedules s JOIN routes r ON r.id = s.route_id LEFT JOIN buses b ON b.id = COALESCE(s.bus_id, r.bus_id) WHERE s.id = :s', ['s' => (int) $r['schedule_id']]) ?? [];
        $seats = implode(', ', array_map(static fn(string $x): string => Seats::displayLabel($x), array_filter(explode(',', (string) $r['seats']), 'strlen')));
        $title = '💺 ' . self::STAGES[$stage];
        $body  = implode(' · ', array_filter([trim(($t['from_city'] ?? '') . ' → ' . ($t['to_city'] ?? '')), trim((string) ($t['bus_name'] ?? '')), isset($t['travel_date']) ? date('d M', strtotime((string) $t['travel_date'])) : '',
            $seats !== '' ? 'सिट ' . $seats : '', date('h:i A', strtotime((string) $r['last_at'])), self::sourceLabel((string) $r['source']), (string) ($r['full_name'] ?? '') ?: 'नाम थाहा छैन', (string) ($r['phone'] ?? '')], 'strlen'));
        /* one notice for this visitor today, whichever bus it was first about */
        $id = (int) Database::scalar('SELECT notice_id FROM seat_watch WHERE visitor = :v AND notice_id IS NOT NULL ORDER BY id LIMIT 1', ['v' => (string) $r['visitor']], 0);
        if ($id > 0) {
            Database::update('notifications', ['title' => $title, 'body' => $body] + (in_array($stage, ['left', 'expired', 'hold'], true) ? ['is_read' => 0, 'read_at' => null] : []), 'id = :i', ['i' => $id]);
        } elseif ($stage !== 'open' || self::level() === 'all') {
            $id = AdminAlerts::push('seat_watch', $title, $body, '/admin/seat-watch.php', '💺', 'seatwatch:' . $r['visitor']);
        }
        if ($id > 0) {
            Database::update('seat_watch', ['notice_id' => $id], 'id = :i', ['i' => (int) $r['id']]);
        }
    }

    /** cron/expire.php: quiet for longer than a hold lasts and nothing bought = left. @return int how many left */
    public static function sweep(): int
    {
        if (!self::on()) { return 0; }
        $n = 0;
        foreach (Database::fetchAll("SELECT w.*, b.status AS b_status FROM seat_watch w LEFT JOIN bookings b ON b.id = w.booking_id WHERE w.stage IN ('open','hold','pay') AND w.last_at < :t ORDER BY w.id LIMIT 300",
            ['t' => date('Y-m-d H:i:s', time() - 60 * max(10, HoldRelease::lockMinutes()))]) as $r) {
            $st = (string) ($r['b_status'] ?? '');
            if ($r['stage'] === 'pay' && $st === 'pending') { continue; }      // still inside its own time to pay
            $to = in_array($st, ['confirmed', 'completed'], true) ? 'sold' : ($r['stage'] === 'open' ? 'left' : 'expired');      // only looked = left; held or booked and the time ran out = expired
            if (Database::run('UPDATE seat_watch SET stage = :g WHERE id = :i AND stage = :o', ['g' => $to, 'i' => (int) $r['id'], 'o' => $r['stage']]) === 1) {
                $n += $to !== 'sold' ? 1 : 0;
                self::tell(['stage' => $to] + $r);
            }
        }
        return $n;
    }
}
