<?php
/**
 * includes/rundays.php - WHICH DATES the daily bus runs (dt1, 27 Dec 2026).
 *
 * Owner: "bijod / jod miti, ek-ek miti pani select garna milos" - odd dates, even dates, or single dates.
 *
 * One rule (setting bus_run_days): mode all | odd | even | none, plus single dates that differ from it.
 * Default "all" with no single date = exactly as before. Fleet::planFor() asks runs(), so every place that
 * makes a bus row (the nightly job, the seat map, search) makes an off date BLOCKED: hidden and refused at
 * checkout. save() puts the coming dates right at once. It never deletes a row, never cancels a ticket, never
 * opens a date somebody else closed (it re-opens only what it closed itself), and leaves extra buses
 * (slot 2+), which the office adds for a date by hand, alone.
 * "Odd" is the calendar date: 31 is followed by 1, two running days - a single date can be switched off.
 */
declare(strict_types=1);

if (!defined('SHG_APP')) {
    http_response_code(403);
    exit('Forbidden');
}

final class RunDays
{
    public const KEY   = 'bus_run_days';
    public const MODES = ['all' => 'हरेक दिन · Every day', 'odd' => 'बिजोड मिति · Odd dates (1, 3, 5…)', 'even' => 'जोड मिति · Even dates (2, 4, 6…)', 'none' => 'छानेका मिति मात्र · Only the dates I pick'];
    public const AHEAD = 90;   // the nightly job's own ceiling (ScheduleMaker::MAX_DAYS)

    /** @return array{mode:string,on:list<string>,off:list<string>,closed:list<int>} */
    public static function rule(): array
    {
        $r = Settings::getArray(self::KEY, []);
        $dates = static fn(mixed $l): array => array_values(array_unique(array_filter(array_map('strval', is_array($l) ? $l : []), [Security::class, 'isValidDate'])));

        return ['mode' => isset(self::MODES[(string) ($r['mode'] ?? '')]) ? (string) $r['mode'] : 'all', 'on' => $dates($r['on'] ?? []), 'off' => $dates($r['off'] ?? []),
                'closed' => array_values(array_filter(array_map('intval', is_array($r['closed'] ?? null) ? $r['closed'] : [])))];
    }

    /** What the mode alone says about a date. */
    public static function byMode(string $mode, string $date): bool
    {
        $d = (int) substr($date, 8, 2);
        return match ($mode) { 'odd' => $d % 2 === 1, 'even' => $d % 2 === 0, 'none' => false, default => true };
    }

    /**
     * The rule in words for a passenger: "हरेक दिन" / "every day", or "बिजोर मितिमा (1, 3, 5…)" / "on odd dates (1, 3, 5…)".
     * Every public text that says how often the bus runs asks here (rw1, 28 Dec 2026), so it follows the calendar.
     */
    public static function say(string $lang = 'ne'): string
    {
        $w = [
            'all'  => ['ne' => 'हरेक दिन', 'hi' => 'हर दिन', 'en' => 'every day'],
            'odd'  => ['ne' => 'बिजोर मितिमा (1, 3, 5…)', 'hi' => 'विषम तारीख़ों को (1, 3, 5…)', 'en' => 'on odd dates (1, 3, 5…)'],
            'even' => ['ne' => 'जोर मितिमा (2, 4, 6…)', 'hi' => 'सम तारीख़ों को (2, 4, 6…)', 'en' => 'on even dates (2, 4, 6…)'],
            'none' => ['ne' => 'तोकिएको मितिमा', 'hi' => 'तय तारीख़ों को', 'en' => 'on set dates'],
        ];
        try {
            $m = self::rule()['mode'];
        } catch (Throwable $e) {
            $m = 'all';
        }
        return $w[$m][$lang] ?? $w[$m]['en'];
    }

    public static function daily(): bool
    {
        return self::say('en') === 'every day';
    }

    /** Does the daily bus run on this date? @param array<string,mixed>|null $rule rule() (null = the saved one) */
    public static function runs(string $date, ?array $rule = null): bool
    {
        try {
            $r = $rule ?? self::rule();
            if (in_array($date, $r['off'], true)) {
                return false;
            }
            return in_array($date, $r['on'], true) || self::byMode($r['mode'], $date);
        } catch (Throwable $e) {
            return true;   // no settings = as before
        }
    }

    /**
     * Each coming date: runs by $rule?, is it open for sale now?, passengers already sold.
     * @return array<string,array{runs:bool,open:bool,sold:int}>
     */
    public static function days(string $from, int $n, ?array $rule = null): array
    {
        $rule ??= self::rule();
        $out = [];
        for ($i = 0; $i < $n; $i++) {
            $d = addDaysISO($from, $i);
            $r = self::runs($d, $rule);
            $out[$d] = ['runs' => $r, 'open' => $r, 'sold' => 0];
        }
        $seen = [];
        foreach (Database::fetchAll(
            "SELECT s.travel_date AS d, MAX(CASE WHEN s.is_blocked = 0 AND s.status <> 'cancelled' THEN 1 ELSE 0 END) AS open,
                    (SELECT COUNT(*) FROM booking_passengers bp JOIN booking_legs bl ON bl.id = bp.leg_id JOIN bookings b ON b.id = bl.booking_id JOIN schedules s2 ON s2.id = bl.schedule_id
                      WHERE s2.travel_date = s.travel_date AND s2.slot = 1 AND b.status IN ('confirmed', 'pending')) AS sold
               FROM schedules s WHERE s.slot = 1 AND s.travel_date BETWEEN :a AND :b GROUP BY s.travel_date",
            ['a' => $from, 'b' => addDaysISO($from, $n - 1)]
        ) as $r) {
            $d = (string) $r['d'];
            if (isset($out[$d])) {
                $out[$d]['open'] = (int) $r['open'] === 1;
                $out[$d]['sold'] = (int) $r['sold'];
            }
        }
        return $out;
    }

    /**
     * Save the rule and put the coming dates right.
     *
     * @param list<string> $pick the dates that run, of the $n dates from today the page showed
     * @return array{closed:int,opened:int,sold:array<string,int>} sold = passengers on dates that are now off
     */
    public static function save(string $mode, array $pick, int $n, int $by): array
    {
        if (!isset(self::MODES[$mode])) {
            throw new RuntimeException('मिति छान्ने तरिका मिलेन · Choose odd, even, every day or single dates.');
        }
        $today = todayISO();
        $n     = max(1, min(self::AHEAD, $n));
        $old   = self::rule();
        $new   = ['mode' => $mode, 'on' => [], 'off' => [], 'closed' => $old['closed']];
        $pick  = array_flip(array_map('strval', $pick));
        for ($i = 0; $i < $n; $i++) {
            $d = addDaysISO($today, $i);
            $want = isset($pick[$d]);
            if ($want !== self::byMode($mode, $d)) {
                $new[$want ? 'on' : 'off'][] = $d;
            }
        }
        $last = addDaysISO($today, $n - 1);
        foreach (['on', 'off'] as $k) {   // single dates further ahead than the page shows stay
            foreach ($old[$k] as $d) { if ($d > $last) { $new[$k][] = $d; } }
        }

        $mine   = array_flip($old['closed']);
        $closed = $opened = 0;
        $sold   = [];
        Database::transaction(static function () use ($new, $old, $today, &$mine, &$closed, &$opened): void {
            $mine = array_flip($old['closed']); $closed = $opened = 0;   // the transaction may run again after a deadlock
            /* from now on a new row follows the new rule */
            Settings::set(self::KEY, json_encode($new), 'json', 'booking', false);
            foreach (Database::fetchAll("SELECT id, travel_date, is_blocked FROM schedules WHERE slot = 1 AND status <> 'cancelled' AND travel_date >= :t FOR UPDATE", ['t' => $today]) as $s) {
                $id = (int) $s['id'];
                $run = self::runs((string) $s['travel_date'], $new);
                if (!$run && (int) $s['is_blocked'] === 0) {
                    Database::update('schedules', ['is_blocked' => 1], 'id = :i', ['i' => $id]);
                    $mine[$id] = 1; $closed++;
                } elseif ($run && isset($mine[$id])) {
                    if ((int) $s['is_blocked'] === 1) {
                        Database::update('schedules', ['is_blocked' => 0], 'id = :i', ['i' => $id]);
                        $opened++;
                    }
                    unset($mine[$id]);
                }
            }
        });
        /* only rows of the coming dates are worth remembering */
        $ids = array_keys($mine);
        $new['closed'] = $ids === [] ? [] : array_map('intval', array_column(Database::fetchAll('SELECT id FROM schedules WHERE travel_date >= :t AND id IN (' . implode(',', array_map('intval', $ids)) . ')', ['t' => $today]), 'id'));
        Settings::set(self::KEY, json_encode($new), 'json', 'booking', false);
        Settings::flush();
        foreach (self::days($today, $n, $new) as $d => $x) {
            if (!$x['runs'] && $x['sold'] > 0) { $sold[$d] = $x['sold']; }
        }
        Logger::audit('bus.run_days', 'settings', self::KEY, ['mode' => $old['mode'], 'on' => $old['on'], 'off' => $old['off']], ['mode' => $mode, 'on' => $new['on'], 'off' => $new['off'], 'closed' => $closed, 'opened' => $opened], 'bus dates set by admin #' . $by);

        return ['closed' => $closed, 'opened' => $opened, 'sold' => $sold];
    }
}
