<?php
/**
 * =====================================================================
 *  Festivals — the owner-checked festival calendar (wc1 MK1, 2 Dec 2026).
 *
 *  Owner: marketing in Nepali, timed to the festivals people travel for.
 *  The old list (setting mk_auto_festivals) was AD-only free text that ran
 *  out after Holi 2027 and could not say whether a date had been checked.
 *
 *  festival_days keeps one row per festival per year: the AD day, the BS day
 *  shown beside it (BsDate), names in Nepali / Hindi / English, how many days
 *  before it people go home and after it they come back, and a VERIFIED flag.
 *  Moon festivals move between patros, so a row the owner has not ticked is
 *  never used by anything that sends (autopilot, promo push, strip).
 *
 *  festival_cal_on (default 0) decides whether MkAutopilot::festivals() reads
 *  this table; everything here also works with the switch off (the admin page
 *  edits the calendar before it is switched on).
 * =====================================================================
 */

declare(strict_types=1);

if (!defined('SHG_APP')) {
    http_response_code(403);
    exit('Forbidden');
}

require_once __DIR__ . '/bsdate.php';

final class Festivals
{
    public const NOTE_CHECK = 'मालिकले मिति जाँच्नु पर्छ';

    private function __construct() {}

    public static function on(): bool
    {
        return Settings::getBool('festival_cal_on', false);
    }

    /** festival_days exists (database/upgrade-2026-12-02-fest-calendar.sql applied). */
    public static function ready(): bool
    {
        static $ok = null;
        if ($ok === null) {
            try {
                $ok = (int) Database::scalar(
                    "SELECT COUNT(*) FROM information_schema.TABLES WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'festival_days'",
                    [], 0
                ) === 1;
            } catch (Throwable $e) {
                $ok = false;
            }
        }
        return $ok;
    }

    /** Every row, dated ones first by date, blank dates last. @return list<array<string,mixed>> */
    public static function all(): array
    {
        if (!self::ready()) {
            return [];
        }
        return Database::fetchAll('SELECT * FROM festival_days ORDER BY ad_date IS NULL, ad_date, id');
    }

    /** Rows the owner ticked that have a date. @return list<array<string,mixed>> */
    public static function verified(): array
    {
        if (!self::ready()) {
            return [];
        }
        return Database::fetchAll('SELECT * FROM festival_days WHERE verified = 1 AND ad_date IS NOT NULL ORDER BY ad_date, id');
    }

    public static function isVerified(int $id): bool
    {
        if ($id <= 0 || !self::ready()) {
            return false;
        }
        return Database::exists('SELECT id FROM festival_days WHERE id = :i AND verified = 1 AND ad_date IS NOT NULL', ['i' => $id]);
    }

    /**
     * Verified festivals in the shape MkAutopilot::festivals() returns, plus the
     * per-festival window (go_days / back_days) its festivalNow() honours.
     *
     * @return list<array{date:string,name:string,go_days:int,back_days:int}>
     */
    public static function forAutopilot(): array
    {
        $out = [];
        foreach (self::verified() as $r) {
            $out[] = ['date' => (string) $r['ad_date'], 'name' => (string) $r['name_ne'],
                      'go_days' => (int) $r['go_days_before'], 'back_days' => (int) $r['back_days_after']];
        }
        return $out;
    }

    /**
     * The verified festival people travel home FOR and the one they come back
     * FROM today - the same 2-day margin as MkAutopilot::festivalNow(), with each
     * row's own window. go_days 0 = greeting only (never a "go home" pick).
     *
     * @return array{go: array<string,mixed>|null, back: array<string,mixed>|null, today: array<string,mixed>|null}
     */
    public static function current(?string $today = null): array
    {
        $t = strtotime(($today ?? date('Y-m-d')) . ' 00:00:00');
        $go = $back = $on = null;
        foreach (self::verified() as $f) {
            $d = (int) round((strtotime((string) $f['ad_date'] . ' 00:00:00') - $t) / 86400);
            if ($d === 0 && $on === null) {
                $on = $f;
            }
            if ($go === null && $d >= 2 && $d <= (int) $f['go_days_before']) {
                $go = $f + ['days' => $d];
            }
            if ($d <= -2 && $d >= -(int) $f['back_days_after']) {
                $back = $f + ['days' => -$d];
            }
        }
        return ['go' => $go, 'back' => $back, 'today' => $on];
    }

    /** Verified festivals from today for $days days. @return list<array<string,mixed>> */
    public static function upcoming(?string $today = null, int $days = 60): array
    {
        if (!self::ready()) {
            return [];
        }
        $from = $today ?? date('Y-m-d');
        return Database::fetchAll(
            'SELECT * FROM festival_days WHERE verified = 1 AND ad_date >= :f AND ad_date <= :t ORDER BY ad_date, id',
            ['f' => $from, 't' => date('Y-m-d', strtotime($from . ' +' . max(0, min(400, $days)) . ' days'))]
        );
    }

    /** "मंसिर १४, २०८३" for an AD day, '' outside the BS table or for a blank date. */
    public static function bsLabel(?string $ad): string
    {
        $b = $ad !== null && $ad !== '' ? BsDate::fromAd(substr($ad, 0, 10)) : null;
        if ($b === null) {
            return '';
        }
        return BsDate::MONTH_NAMES[$b['m'] - 1] . ' ' . self::dev((string) $b['d']) . ', ' . self::dev((string) $b['y']);
    }

    public static function dev(string $s): string
    {
        return strtr($s, ['0' => '०', '1' => '१', '2' => '२', '3' => '३', '4' => '४', '5' => '५', '6' => '६', '7' => '७', '8' => '८', '9' => '९']);
    }

    /**
     * Add or change one row. Changing the date of a row always clears "verified"
     * (the edit form shows the old tick, so it cannot vouch for the new date);
     * the owner ticks it again on the list - a date not looked at is never used.
     *
     * @param array<string,mixed> $in name_ne, name_hi, name_en, ad_date ('' allowed), bs_date (optional,
     *                                 BS "2084-06-23" / Devanagari - used when ad_date is blank), region,
     *                                 go_days_before, back_days_after, verified, note, slug (new rows)
     * @return int the row id
     */
    public static function save(int $id, array $in, int $by): int
    {
        if (!self::ready()) {
            throw new RuntimeException('festival_days table is missing - apply database/upgrade-2026-12-02-fest-calendar.sql.');
        }
        $s = static fn (string $k, int $max): string => mb_substr(trim((string) preg_replace('/\s+/u', ' ', is_scalar($in[$k] ?? null) ? (string) $in[$k] : '')), 0, $max);
        $nameNe = $s('name_ne', 80);
        if ($nameNe === '') {
            throw new InvalidArgumentException('नेपाली नाम चाहिन्छ · Nepali name is required.');
        }
        $ad = $s('ad_date', 10);
        if ($ad === '' && $s('bs_date', 20) !== '') {
            $ad = BsDate::parse($s('bs_date', 20));
            if ($ad === '') {
                throw new InvalidArgumentException('BS मिति मिलेन · BS date not understood (e.g. 2084-06-23).');
            }
        }
        if ($ad !== '' && !Security::isValidDate($ad)) {
            throw new InvalidArgumentException('AD मिति मिलेन · AD date must be YYYY-MM-DD.');
        }
        $region = in_array($in['region'] ?? '', ['all', 'NP', 'IN'], true) ? (string) $in['region'] : 'all';
        $row = [
            'name_ne' => $nameNe,
            'name_hi' => $s('name_hi', 80),
            'name_en' => $s('name_en', 80),
            'ad_date' => $ad !== '' ? $ad : null,
            'region' => $region,
            'go_days_before' => max(0, min(60, (int) ($in['go_days_before'] ?? 20))),
            'back_days_after' => max(0, min(60, (int) ($in['back_days_after'] ?? 14))),
            'verified' => !empty($in['verified']) && $ad !== '' ? 1 : 0,
            'note' => $s('note', 255),
            'updated_by' => $by > 0 ? $by : null,
            'updated_at' => date('Y-m-d H:i:s'),
        ];
        if ($id > 0) {
            $old = Database::fetch('SELECT * FROM festival_days WHERE id = :i', ['i' => $id]);
            if ($old === null) {
                throw new InvalidArgumentException('Festival row not found.');
            }
            if ((string) ($old['ad_date'] ?? '') !== (string) ($row['ad_date'] ?? '')) {
                $row['verified'] = 0;   // a moved date is checked again with one click on the list
            }
            Database::update('festival_days', $row, 'id = :i', ['i' => $id]);
            Logger::audit('festival.save', 'festival_days', (string) $id,
                ['ad_date' => $old['ad_date'], 'verified' => (int) $old['verified']], ['ad_date' => $row['ad_date'], 'verified' => $row['verified']],
                'Festival calendar row changed');
            return $id;
        }
        $slug = strtolower((string) preg_replace('/[^a-z0-9]+/i', '-', $s('slug', 30) !== '' ? $s('slug', 30) : $s('name_en', 30)));
        $slug = trim($slug, '-');
        if ($slug === '') {
            $slug = 'fest';
        }
        $slug = mb_substr($slug . '-' . ($ad !== '' ? substr($ad, 0, 4) : 'x'), 0, 34);
        $base = $slug;
        for ($n = 2; Database::exists('SELECT id FROM festival_days WHERE slug = :s', ['s' => $slug]); $n++) {
            $slug = $base . '-' . $n;
        }
        $new = Database::insert('festival_days', ['slug' => $slug] + $row);
        Logger::audit('festival.add', 'festival_days', (string) $new, null, ['ad_date' => $row['ad_date'], 'verified' => $row['verified']], 'Festival calendar row added');
        return $new;
    }

    /** Tick / untick one row (a row without a date cannot be ticked). */
    public static function setVerified(int $id, bool $yes, int $by): bool
    {
        if (!self::ready()) {
            return false;
        }
        $n = Database::run(
            'UPDATE festival_days SET verified = :v, updated_by = :b, updated_at = NOW() WHERE id = :i' . ($yes ? ' AND ad_date IS NOT NULL' : ''),
            ['v' => $yes ? 1 : 0, 'b' => $by > 0 ? $by : null, 'i' => $id]
        );
        if ($n > 0) {
            Logger::audit($yes ? 'festival.verify' : 'festival.unverify', 'festival_days', (string) $id, null, ['verified' => $yes ? 1 : 0], 'Festival date checked by owner/manager');
        }
        return $n > 0;
    }

    public static function remove(int $id): bool
    {
        if (!self::ready()) {
            return false;
        }
        $old = Database::fetch('SELECT slug, ad_date FROM festival_days WHERE id = :i', ['i' => $id]);
        if ($old === null) {
            return false;
        }
        Database::delete('festival_days', 'id = :i', ['i' => $id]);
        Logger::audit('festival.remove', 'festival_days', (string) $id, $old, null, 'Festival calendar row removed');
        return true;
    }

    /**
     * Copy the old mk_auto_festivals lines in as UNVERIFIED rows (one click on
     * the admin page). A date already in the calendar is skipped.
     *
     * @return int rows added
     */
    public static function importLegacy(int $by): int
    {
        if (!self::ready()) {
            return 0;
        }
        $added = 0;
        foreach (preg_split('/\R/', Settings::getString('mk_auto_festivals', '')) ?: [] as $line) {
            if (preg_match('/^\s*(\d{4}-\d{2}-\d{2})\s*[|,]\s*(.{2,60}?)\s*$/u', $line, $m) !== 1 || !Security::isValidDate($m[1])) {
                continue;
            }
            if (Database::exists('SELECT id FROM festival_days WHERE ad_date = :d', ['d' => $m[1]])) {
                continue;
            }
            $added += Database::insertIgnore('festival_days', [
                'slug' => 'legacy-' . $m[1], 'name_ne' => mb_substr($m[2], 0, 80), 'ad_date' => $m[1],
                'verified' => 0, 'note' => self::NOTE_CHECK . ' · पुरानो सूचीबाट',
                'updated_by' => $by > 0 ? $by : null, 'updated_at' => date('Y-m-d H:i:s'),
            ]) > 0 ? 1 : 0;
        }
        if ($added > 0) {
            Logger::audit('festival.import', 'festival_days', '', null, ['added' => $added], 'Old festival text list copied in (unverified)');
        }
        return $added;
    }
}
