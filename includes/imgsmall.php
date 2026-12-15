<?php
/**
 * includes/imgsmall.php - small copies of uploaded photos for the phone home page (p2, 15 Dec 2026).
 *
 * The office satellite views are 1200x900 JPEGs of 350-600 KB; the home page shows them 330 px wide, and the
 * pickup list shows the same files 56 px wide. ImgSmall::path() returns a WebP copy of the right width, made
 * once beside the original (uploads/<dir>/s/<name>-w<width>.webp). The original is never changed or removed.
 * Anything unexpected (no GD, a full disk, a broken file) returns the original path, so a photo never vanishes.
 */
declare(strict_types=1);
if (!defined('SHG_APP') && PHP_SAPI !== 'cli') { http_response_code(403); exit; }

final class ImgSmall
{
    /** New copies one request may make: the first visitor after an upload never waits for a whole folder. */
    private const PER_REQUEST = 2;
    private static int $made = 0;

    /** @param string $url '/uploads/...' - returned unchanged when it is not a local photo */
    public static function path(string $url, int $width): string
    {
        if (preg_match('#^/(uploads/[a-z]+)/([A-Za-z0-9_-]+)\.(?:webp|jpe?g|png)$#', $url, $m) !== 1 || !function_exists('imagewebp')) {
            return $url;
        }
        $width = max(80, min(1200, $width));
        $src   = ROOT_PATH . $url;
        $rel   = $m[1] . '/s/' . $m[2] . '-w' . $width . '.webp';
        $abs   = ROOT_PATH . '/' . $rel;
        try {
            if (!is_file($src)) { return $url; }
            if (is_file($abs) && filemtime($abs) >= filemtime($src)) { return '/' . $rel; }
            $size = @getimagesize($src);
            if ($size === false || $size[0] <= $width || $size[0] * $size[1] > 16000000) { return $url; }
            if (self::$made >= self::PER_REQUEST) { return $url; }   // counted only for real work: a small photo never uses the budget up
            self::$made++;
            $im = @imagecreatefromstring((string) file_get_contents($src));
            if ($im === false) { return $url; }
            $h   = max(1, (int) round($size[1] * $width / $size[0]));
            $dst = imagecreatetruecolor($width, $h);
            imagefill($dst, 0, 0, (int) imagecolorallocate($dst, 255, 255, 255));
            imagecopyresampled($dst, $im, 0, 0, 0, 0, $width, $h, $size[0], $size[1]);
            if (!is_dir(dirname($abs)) && !@mkdir(dirname($abs), 0755, true) && !is_dir(dirname($abs))) { return $url; }
            $tmp = $abs . '.' . bin2hex(random_bytes(4)) . '.tmp';
            if (!imagewebp($dst, $tmp, 78) || !rename($tmp, $abs)) {
                @unlink($tmp);
                return $url;
            }
            return '/' . $rel;
        } catch (Throwable $e) {
            return $url;
        }
    }

    /** The same rows with the photo under $key swapped for its small copy. */
    public static function rows(array $rows, string $key, int $width): array
    {
        foreach ($rows as $i => $r) {
            if (is_array($r) && (string) ($r[$key] ?? '') !== '') { $rows[$i][$key] = self::path((string) $r[$key], $width); }
        }
        return $rows;
    }
}
