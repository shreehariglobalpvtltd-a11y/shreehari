<?php
/**
 * tk1 (owner 5 Dec 2026: "pura app lai version update di rahana paros, purano
 * version na chalos, naya version aaos").
 *
 * The ONE build label of the running code = the VERSION line of sw.js
 * (every release bumps it). A page prints it (window.SHG_BUILD), the phone
 * asks api/build.php now and then, and a page whose label is older
 * than the server's reloads itself (assets/js/44-appver.js).
 *
 * No database, no session, no settings: this file must answer in well under
 * a millisecond and can never break a page ('' = unknown = nothing happens).
 */

declare(strict_types=1);

if (!class_exists('AppBuild', false)) {
final class AppBuild
{
    private static ?string $memo = null;

    public static function current(): string
    {
        if (self::$memo !== null) {
            return self::$memo;
        }
        $v = '';
        try {
            $f = dirname(__DIR__) . '/sw.js';
            if (is_file($f)) {
                $head = (string) @file_get_contents($f, false, null, 0, 6000);
                if (preg_match('/^var VERSION = \'(shg-v\d{1,6})\';/m', $head, $m)) {
                    $v = $m[1];
                }
            }
        } catch (Throwable $e) {
            $v = '';
        }
        return self::$memo = $v;
    }
}
}
