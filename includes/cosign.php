<?php
/**
 * includes/cosign.php — the company signatory's signature picture (5 Dec 2026, sig1).
 *
 * The owner sent the director's signature: every place that asks for the
 * company's authorised signature (ID cards, the member form stamp, the agent
 * agreement PDF, the visiting card) draws it from ONE file. Default
 * config/signature-director.png — nginx denies /config/ and the file is
 * git-ignored (the repository is public); Settings 'ap_card_signature_img'
 * may point at another file under the web root. No file = the bare line, as before.
 */
declare(strict_types=1);

final class CoSign
{
    public const DEFAULT_REL = 'config/signature-director.png';

    /** The file, relative to the web root ('' = none). */
    public static function rel(): string
    {
        $rel = class_exists('Settings') ? trim(Settings::getString('ap_card_signature_img', '')) : '';
        $rel = ltrim(str_replace(chr(92), '/', $rel), '/');
        if ($rel === '' || str_contains($rel, '..')) {
            $rel = self::DEFAULT_REL;
        }
        return is_file(dirname(__DIR__) . '/' . $rel) ? $rel : '';
    }

    /** Absolute path ('' = none). */
    public static function file(): string
    {
        $rel = self::rel();
        return $rel === '' ? '' : dirname(__DIR__) . '/' . $rel;
    }

    /** The PNG bytes ('' = none). */
    public static function bytes(): string
    {
        $f = self::file();
        $b = $f !== '' ? @file_get_contents($f) : false;
        return is_string($b) ? $b : '';
    }

    /** data: URI for HTML documents ('' = none). */
    public static function dataUri(): string
    {
        $b = self::bytes();
        return $b !== '' ? 'data:image/png;base64,' . base64_encode($b) : '';
    }

    /** The signatory's name: ap_card_signature, else the company CEO. */
    public static function name(): string
    {
        if (!class_exists('Settings')) {
            return '';
        }
        $n = trim(Settings::getString('ap_card_signature', ''));
        if ($n !== '') {
            return $n;
        }
        $co = Settings::company();
        return trim((string) ($co['ceo'] ?? $co['operator'] ?? ''));
    }

    /** "Director" (Settings 'ap_card_signatory_title'). */
    public static function title(): string
    {
        return class_exists('Settings') ? (trim(Settings::getString('ap_card_signatory_title', '')) ?: 'Director') : 'Director';
    }
}
