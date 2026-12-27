<?php
/**
 * =====================================================================
 *  /api/app-version.php — "is there a newer app?" (1 Dec 2026, app1 W3)
 *
 *  GET ?app=driver|travel|manage|pos ->
 *    { ok, app, version, versionCode, url, sha256, notes, minVersionCode, updatedAt }
 *
 *  The native apps (S Hari Driver, the S Hari Travel / S Hari Manage TWAs)
 *  will ask this later and offer the update; another session owns the apps.
 *  Here is only the server side: the numbers come from settings
 *  app_ver_<app>_version / _code / _url / _sha256 / _notes / _min_code /
 *  _updated, edited on admin/driver-app.php (the Settings permission) and
 *  seeded by database/upgrade-2026-12-01-app1-nonstop.sql.
 *
 *  Public and read-only: no session data, no secrets, the same answer for
 *  everyone - cacheable 5 minutes. minVersionCode = the oldest build that may
 *  keep running (0 = no forced update). An app not set up yet answers with
 *  version '' and versionCode 0 ("nothing to offer").
 *
 *  Library mode: define SHG_APP_VERSION_LIB before require_once to get the
 *  AppVersions class only (admin/driver-app.php).
 * =====================================================================
 */

declare(strict_types=1);

if (!defined('SHG_APP_VERSION_LIB')) {
    // wc1 SRV-1: no PHP session for this public read-only answer while api_stateless_on is on
    define('SHG_STATELESS', true);
    require_once __DIR__ . '/_init.php';
    require_once INCLUDE_PATH . '/httpcache.php';
}

if (!class_exists('AppVersions', false)) {
    final class AppVersions
    {
        public const APPS = [
            'driver' => ['S Hari Driver', 'चालक / कन्डक्टर app'],
            'travel' => ['S Hari Travel', 'ग्राहकको app'],
            'manage' => ['S Hari Manage', 'स्टाफको app'],
            'pos'    => ['S Hari Global Private Limited', 'टिकट काट्ने app (Android)'],   // and1 (27 Dec 2026)
        ];

        /** @return array{app:string, version:string, versionCode:int, url:string, sha256:string, notes:string, minVersionCode:int, updatedAt:string} */
        public static function get(string $app): array
        {
            $k   = 'app_ver_' . $app . '_';
            $url = trim(Settings::getString($k . 'url', ''));
            if (str_starts_with($url, '/')) {
                $url = appUrl($url);                       // a path on this site -> a full link
            }
            return [
                'app'            => $app,
                'version'        => Settings::getString($k . 'version', ''),
                'versionCode'    => max(0, Settings::getInt($k . 'code', 0)),
                'url'            => $url,
                'sha256'         => strtolower(Settings::getString($k . 'sha256', '')),
                'notes'          => Settings::getString($k . 'notes', ''),
                'minVersionCode' => max(0, Settings::getInt($k . 'min_code', 0)),
                'updatedAt'      => Settings::getString($k . 'updated', ''),
            ];
        }

        /**
         * Check one app's form. Returns [clean values, error list]; nothing is stored here.
         *
         * @return array{0: array<string, mixed>, 1: list<string>}
         */
        public static function clean(array $in): array
        {
            $err  = [];
            $ver  = trim((string) ($in['version'] ?? ''));
            $code = trim((string) ($in['code'] ?? '0'));
            $min  = trim((string) ($in['min_code'] ?? '0'));
            $url  = trim((string) ($in['url'] ?? ''));
            $sha  = strtolower(trim((string) ($in['sha256'] ?? '')));
            $note = trim(str_replace(["\r\n", "\r"], "\n", (string) ($in['notes'] ?? '')));
            if ($ver !== '' && preg_match('/^\d{1,4}(\.\d{1,4}){0,3}$/', $ver) !== 1) {
                $err[] = 'version: 1.6.0 जस्तो · like 1.6.0';
            }
            if (preg_match('/^\d{1,9}$/', $code) !== 1 || preg_match('/^\d{1,9}$/', $min) !== 1) {
                $err[] = 'versionCode: अंक मात्र · digits only';
            } elseif ((int) $min > (int) $code) {
                $err[] = 'min versionCode ≤ versionCode';
            }
            if ($url !== '' && preg_match('~^(/downloads/[A-Za-z0-9._\-]+\.apk|https://[A-Za-z0-9.\-]+/[A-Za-z0-9._\-/]+\.apk)$~', $url) !== 1) {
                $err[] = 'url: /downloads/…apk वा https://…apk';
            }
            if ($sha !== '' && preg_match('/^[0-9a-f]{64}$/', $sha) !== 1) {
                $err[] = 'sha256: ६४ hex अक्षर · 64 hex characters';
            }
            if (mb_strlen($note) > 500) {
                $err[] = 'notes: ५०० अक्षरभित्र · at most 500 characters';
            }
            return [['version' => $ver, 'code' => (int) $code, 'min_code' => (int) $min, 'url' => $url, 'sha256' => $sha, 'notes' => $note], $err];
        }

        /** Store one app's clean values; returns whether anything changed (updatedAt moves only then). */
        public static function save(string $app, array $v): bool
        {
            $k = 'app_ver_' . $app . '_';
            $changed = false;
            foreach (['version' => 'string', 'url' => 'string', 'sha256' => 'string', 'notes' => 'string', 'code' => 'int', 'min_code' => 'int'] as $f => $t) {
                $now = $t === 'int' ? Settings::getInt($k . $f, 0) : Settings::getString($k . $f, '');
                if ($now !== $v[$f]) {
                    Settings::set($k . $f, $v[$f], $t, 'apps');
                    $changed = true;
                }
            }
            if ($changed) {
                Settings::set($k . 'updated', gmdate('Y-m-d\TH:i:s\Z'), 'string', 'apps');
            }
            Settings::flush();
            return $changed;
        }
    }
}

if (defined('SHG_APP_VERSION_LIB')) {
    return;
}

try {
    if (($_SERVER['REQUEST_METHOD'] ?? 'GET') !== 'GET') {
        Response::error('GET only.', 405);
    }
    $app = strtolower(trim((string) ($_GET['app'] ?? '')));
    if (!isset(AppVersions::APPS[$app])) {
        Response::invalid(['app' => 'driver, travel, manage or pos']);
    }
    Security::requireRateLimit('app_version', Security::clientIp(), 120, 60);
    Response::$publicCacheSeconds = 300;
    HttpCache::optIn();   // wc1 SRV-2: ETag / 304 while api_etag_on is on
    Response::json(['ok' => true] + AppVersions::get($app));
} catch (Throwable $e) {
    Logger::exception($e);
    Response::error('Could not read the app version.', 500);
}
