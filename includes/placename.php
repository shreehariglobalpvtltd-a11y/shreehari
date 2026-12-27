<?php
/**
 * =====================================================================
 *  PlaceName - which town is this? (tl1, 27 Dec 2026)
 *
 *  Taken out of api/nav-search.php (?city=lat,lng, the navigator's "where am I" line) so a bus page can say "Udaipur"
 *  without a request to itself. Reads nav_places only (OpenStreetMap names, deploy/navdata/import-places.php) - never a
 *  public geocoder. "Area · Town", or one of them, or null: nothing near, or the names are not imported on this server.
 *
 *    find()  one lookup, nothing kept   (a visitor's own position: api/nav-search.php stores nothing)
 *    near()  the same for a BUS: many phones look at one bus, so the answer is kept 10 minutes by the position rounded
 *            to ~100 m, in one small temp file (KEEP places at most, coordinates and a name - no bus, no person)
 * =====================================================================
 */
declare(strict_types=1);

if (!defined('SHG_APP')) {
    http_response_code(403);
    exit('Forbidden');
}

final class PlaceName
{
    public const TTL  = 600;
    public const KEEP = 80;

    /** @var array<string, array{0:int,1:?string}>|null rounded position => [until, name] */
    private static ?array $memo = null;

    public static function near(float $lat, float $lng): ?string
    {
        if (!self::usable($lat, $lng)) {
            return null;
        }
        $k   = number_format($lat, 3, '.', '') . ',' . number_format($lng, 3, '.', '');
        $now = time();
        if (self::$memo === null) {
            $j = json_decode((string) @file_get_contents(self::file()), true);
            self::$memo = is_array($j) ? $j : [];
        }
        $hit = self::$memo[$k] ?? null;
        if (is_array($hit) && (int) ($hit[0] ?? 0) > $now) {
            return isset($hit[1]) ? (string) $hit[1] : null;
        }
        $name = self::find($lat, $lng);
        self::$memo[$k] = [$now + ($name === null ? 60 : self::TTL), $name];   // "nothing" is asked again soon: the names may just have been imported
        self::$memo = array_slice(array_filter(self::$memo, static fn(mixed $h): bool => is_array($h) && (int) ($h[0] ?? 0) > $now), -self::KEEP, null, true);
        @file_put_contents(self::file(), (string) json_encode(self::$memo, JSON_UNESCAPED_UNICODE), LOCK_EX);
        return $name;
    }

    public static function find(float $lat, float $lng): ?string
    {
        if (!self::usable($lat, $lng)) {
            return null;
        }
        try {
            $near = static function (array $kinds, float $box) use ($lat, $lng): ?array {
                $in = implode(',', array_map(static fn(string $k): string => "'" . $k . "'", $kinds));
                return Database::fetch(
                    "SELECT name, name_en, (POW(lat - :a, 2) + POW((lng - :b) * 0.92, 2)) AS d2 FROM nav_places
                      WHERE kind IN ($in) AND lat BETWEEN :a1 AND :a2 AND lng BETWEEN :b1 AND :b2 ORDER BY d2 LIMIT 1",
                    ['a' => $lat, 'b' => $lng, 'a1' => $lat - $box, 'a2' => $lat + $box, 'b1' => $lng - $box, 'b2' => $lng + $box]
                );
            };
            $area  = $near(['place:suburb', 'place:neighbourhood', 'place:quarter'], 0.03);
            $town  = $near(['place:city', 'place:town'], 0.25) ?? $near(['place:village'], 0.06);
            $nm    = static fn(?array $r): string => $r !== null ? (string) ($r['name_en'] ?: $r['name']) : '';
            $parts = array_values(array_unique(array_filter([$nm($area), $nm($town)])));
            return $parts !== [] ? implode(' · ', $parts) : null;
        } catch (Throwable $e) {
            return null;   // nav_places not imported yet
        }
    }

    /** For tests: forget what was kept. */
    public static function reset(): void
    {
        self::$memo = null;
        @unlink(self::file());
    }

    private static function usable(float $lat, float $lng): bool
    {
        return is_finite($lat) && is_finite($lng) && abs($lat) <= 90 && abs($lng) <= 180 && ($lat !== 0.0 || $lng !== 0.0);
    }

    private static function file(): string
    {
        return sys_get_temp_dir() . '/shg-placename-' . substr(md5(__DIR__), 0, 8) . '.json';
    }
}
