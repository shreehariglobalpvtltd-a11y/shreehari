<?php
/**
 * =====================================================================
 *  includes/navengine.php - the one door to OUR routing engine
 *  (Map Wave 0, MAP-100 #93, 30 Nov 2026).
 *
 *  Routes, speed limits, ground heights, the road lines of our routes,
 *  the stop-to-stop times and the Nepali road guide of our places all ask
 *  our own Valhalla (docker shg-valhalla-full on the VPS, 127.0.0.1:8003,
 *  not public). Until 30 Nov a question our engine could not answer went
 *  on to a free public Valhalla server; that is gone: no third-party geo
 *  service in production (tests/map0-wave0-test.php keeps it that way).
 *
 *  Settings (no row = the defaults below, nothing to set on live):
 *    nav_valhalla_url   our engine's base URL. No row: the older name
 *                       nav_engine_url (the row live has, :8003), else
 *                       http://127.0.0.1:8003.
 *    nav_fallback_url   '' = no second engine (default). ROLLBACK ONLY: a
 *                       Valhalla base URL typed here is asked when ours
 *                       does not answer, while nav_fallback_public is on.
 *                       No host name lives in the code any more.
 * =====================================================================
 */

declare(strict_types=1);

if (!defined('SHG_APP')) {
    http_response_code(403);
    exit('Forbidden');
}

final class NavEngine
{
    public const DEFAULT_BASE = 'http://127.0.0.1:8003';
    /** MET Norway and every engine see the same honest client name, no personal e-mail. */
    public const USER_AGENT = 'SHariGlobal/1.0 https://www.shreehariglobal.in';

    /**
     * Test hook: fn(string $method, string $url, ?string $body, int $timeout): array{0:int,1:string}
     * instead of the network. Null in production.
     *
     * @var callable|null
     */
    public static $transport = null;

    /** Our engine's base URL, never with a trailing slash. */
    public static function base(): string
    {
        foreach (['nav_valhalla_url', 'nav_engine_url'] as $key) {
            $u = trim(Settings::getString($key, ''));
            if (self::validBase($u)) {
                return rtrim($u, '/');
            }
        }
        return self::DEFAULT_BASE;
    }

    /** The rollback engine ('' = none, the default). */
    public static function fallbackBase(): string
    {
        $u = trim(Settings::getString('nav_fallback_url', ''));
        if ($u === '' || !self::validBase($u) || !Settings::getBool('nav_fallback_public', true)) {
            return '';
        }
        $u = rtrim($u, '/');
        return $u === self::base() ? '' : $u;
    }

    public static function validBase(string $u): bool
    {
        return $u !== '' && strlen($u) <= 200
            && preg_match('#^https?://[A-Za-z0-9.\-]+(:\d{1,5})?(/[A-Za-z0-9._~/-]*)?$#', $u) === 1;
    }

    /**
     * One call to one engine.
     *
     * @param string      $path     '/route?json=…', '/trace_attributes', '/height', '/status' …
     * @param string|null $postJson null = GET
     * @return array{0:int, 1:string} HTTP code (0 = no answer), body
     */
    public static function call(string $base, string $path, ?string $postJson, int $timeout): array
    {
        $url = rtrim($base, '/') . $path;
        if (is_callable(self::$transport)) {
            $r = (self::$transport)($postJson === null ? 'GET' : 'POST', $url, $postJson, $timeout);
            return [(int) ($r[0] ?? 0), (string) ($r[1] ?? '')];
        }
        $ch = curl_init($url);
        $opt = [CURLOPT_RETURNTRANSFER => true, CURLOPT_TIMEOUT => max(1, $timeout), CURLOPT_CONNECTTIMEOUT => 3,
            CURLOPT_HTTPHEADER => ['Accept: application/json'], CURLOPT_USERAGENT => self::USER_AGENT];
        if ($postJson !== null) {
            $opt[CURLOPT_POST] = true;
            $opt[CURLOPT_POSTFIELDS] = $postJson;
            $opt[CURLOPT_HTTPHEADER] = ['Content-Type: application/json', 'Accept: application/json'];
        }
        curl_setopt_array($ch, $opt);
        $raw  = curl_exec($ch);
        $http = (int) curl_getinfo($ch, CURLINFO_RESPONSE_CODE);
        curl_close($ch);
        return [$http, is_string($raw) ? $raw : ''];
    }

    /**
     * Ask our engine. The rollback engine (nav_fallback_url) is asked only
     * when one is set and $retry says ours gave no usable answer.
     *
     * @param callable(int, string):bool|null $retry default: no answer or 5xx
     * @return array{0:int, 1:string, 2:string} HTTP code, body, 'own' | 'fallback'
     */
    public static function request(string $path, ?string $postJson, int $timeout = 8, ?callable $retry = null): array
    {
        [$http, $raw] = self::call(self::base(), $path, $postJson, $timeout);
        if ($http === 200) {
            return [$http, $raw, 'own'];
        }
        $fb = self::fallbackBase();
        $retry ??= static fn (int $h, string $r): bool => $h === 0 || $h >= 500;
        if ($fb !== '' && $retry($http, $raw)) {
            [$h2, $r2] = self::call($fb, $path, $postJson, $timeout + 4);
            if ($h2 > 0) {
                return [$h2, $r2, 'fallback'];
            }
        }
        return [$http, $raw, 'own'];
    }

    /** Valhalla's "this point is outside the map" errors (and the OSRM-shaped ones). */
    public static function outsideMap(int $http, string $raw): bool
    {
        if ($http === 0 || $http >= 500) {
            return true;
        }
        $err = json_decode($raw, true);
        return in_array((int) ($err['error_code'] ?? 0), [170, 171, 442, 443], true)
            || in_array((string) ($err['code'] ?? ''), ['NoSegment', 'NoRoute'], true);
    }
}
