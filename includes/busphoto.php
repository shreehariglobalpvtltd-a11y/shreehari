<?php
/**
 * includes/busphoto.php - the photo of a coach (tl1, 27 Dec 2026): uploaded on Admin -> Buses, shown on the passenger's
 * ticket page. Column buses.photo (database/upgrade-2026-12-27-tl1-bus-photo.sql); before it runs every answer is "none".
 *
 * The file goes where the office photos go (uploads/locations, already served and already in the backups), re-encoded by
 * ContentPages::saveUpload: at most 1400 px, upright, no EXIF, a random name. Only a file of that exact name pattern is
 * ever shown or deleted.
 */
declare(strict_types=1);

if (!defined('SHG_APP')) {
    http_response_code(403);
    exit('Forbidden');
}

require_once __DIR__ . '/counterdesk.php';

final class BusPhoto
{
    private const PATTERN = '#^uploads/locations/bus-\d{1,9}-[0-9a-f]{8}\.(?:webp|jpg)$#';
    private const MAX_PIXELS = 50000000;   // a header that asks GD for gigabytes is refused before GD sees it

    private function __construct() {}

    public static function ready(): bool
    {
        return CounterDesk::hasColumn('buses', 'photo');
    }

    /** "/uploads/locations/bus-3-1a2b3c4d.webp" of a stored value, '' = none, not ours, or not on the disk. */
    public static function url(?string $stored): string
    {
        $rel = ltrim(trim((string) $stored), '/');
        return preg_match(self::PATTERN, $rel) === 1 && is_file(self::abs($rel)) ? '/' . $rel : '';
    }

    public static function forBus(int $busId): string
    {
        return $busId > 0 && self::ready() ? self::url((string) Database::scalar('SELECT photo FROM buses WHERE id = :i', ['i' => $busId], '')) : '';
    }

    /** The coach this departure runs with: the trip's own bus, else the route's (the rule of SiteFacts::publicBusForSchedule). */
    public static function forSchedule(int $sid): string
    {
        return $sid > 0 && self::ready() ? self::url((string) Database::scalar(
            'SELECT bu.photo FROM schedules s JOIN routes r ON r.id = s.route_id JOIN buses bu ON bu.id = COALESCE(s.bus_id, r.bus_id) WHERE s.id = :s', ['s' => $sid], '')) : '';
    }

    /** @param array<string,mixed>|null $file one $_FILES row @throws RuntimeException with words for the screen */
    public static function save(int $busId, ?array $file, int $adminId): string
    {
        $bus = self::bus($busId);
        $err = (int) ($file['error'] ?? UPLOAD_ERR_NO_FILE);
        if ($err === UPLOAD_ERR_INI_SIZE || $err === UPLOAD_ERR_FORM_SIZE) {
            throw new RuntimeException('फोटो धेरै ठूलो भयो · That photo is too big (up to ' . (string) ini_get('upload_max_filesize') . 'B).');
        }
        if ($err === UPLOAD_ERR_NO_FILE) {
            throw new RuntimeException('पहिले फोटो छान्नुहोस् · Choose a photo first.');
        }
        $size = @getimagesize((string) ($file['tmp_name'] ?? ''));
        if ($size !== false && $size[0] * $size[1] > self::MAX_PIXELS) {
            throw new RuntimeException('फोटो धेरै ठूलो भयो · That photo is over 50 megapixels.');
        }
        require_once __DIR__ . '/contentpages.php';
        $new = ContentPages::saveUpload($file, 'locations', 'bus-' . $busId);
        try {
            Database::update('buses', ['photo' => $new], 'id = :i', ['i' => $busId]);
        } catch (Throwable $e) {
            self::dropFile($new);
            throw $e;
        }
        Logger::audit('bus.photo', 'admin', (string) $bus['bus_number'], ['photo' => (string) $bus['photo']], ['photo' => $new], 'by admin#' . $adminId);
        self::dropFile((string) $bus['photo']);
        return '/' . $new;
    }

    public static function remove(int $busId, int $adminId): void
    {
        $bus = self::bus($busId);
        Database::update('buses', ['photo' => null], 'id = :i', ['i' => $busId]);
        Logger::audit('bus.photo', 'admin', (string) $bus['bus_number'], ['photo' => (string) $bus['photo']], ['photo' => ''], 'by admin#' . $adminId);
        self::dropFile((string) $bus['photo']);
    }

    /** Delete one of our own files and its small copies (ImgSmall) - unless another coach still shows it. */
    public static function dropFile(string $rel): void
    {
        $rel = ltrim(trim($rel), '/');
        if (preg_match(self::PATTERN, $rel) !== 1 || Database::exists('SELECT 1 FROM buses WHERE photo = :p', ['p' => $rel])) {
            return;
        }
        $name = pathinfo($rel, PATHINFO_FILENAME);
        foreach (array_merge([self::abs($rel)], glob(dirname(self::abs($rel)) . '/s/' . $name . '-w*.webp') ?: []) as $f) {
            if (is_file($f)) { @unlink($f); }
        }
    }

    /** @return array<string,mixed> id, bus_number, photo */
    private static function bus(int $busId): array
    {
        if (!self::ready()) {
            throw new RuntimeException('बसको फोटो अझै चालु भएको छैन · Bus photos are not switched on yet (run the tl1 bus-photo migration).');
        }
        return Database::fetch('SELECT id, bus_number, photo FROM buses WHERE id = :i', ['i' => $busId]) ?? throw new RuntimeException('बस भेटिएन · Bus not found.');
    }

    /** ContentPages writes under UPLOAD_PATH; the web address is always /uploads/... */
    private static function abs(string $rel): string
    {
        return rtrim(defined('UPLOAD_PATH') ? (string) UPLOAD_PATH : ROOT_PATH . '/uploads', '/\\') . '/' . substr($rel, strlen('uploads/'));
    }
}
