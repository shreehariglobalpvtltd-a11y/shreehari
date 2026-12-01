<?php
/**
 * =====================================================================
 *  wc1-drv-test.php — S Hari Driver 1.7.0 + api/driver.php (2 Dec 2026,
 *  wc1 B2: DRV-1..DRV-5).
 *
 *    1. the four switches exist and ship OFF (upgrade-2026-12-02-drv-driver-net.sql)
 *    2. api/driver.php source: SHG_STATELESS asked before bootstrap, $netCfg read
 *       from settings, crew / start / ping / busping carry it, gzip 415 guard
 *    3. api/driver.php run for real (CLI child process, local shari_test, a
 *       throwaway driver + device): `me` crew carries netBackoff / parkSec /
 *       gzipIn / batterySave, follows the switches; a gzip body while
 *       driver_gzip_in_on is off gets 415
 *    4. the Android sources (when android-apps sits beside public_html):
 *       version, User-Agent, retry rules, backoff, coalesced saves, compass,
 *       update prompt (own site only, never blocks), no new permission
 *    5. the APK in android-apps/RELEASE (version, permissions, signing cert)
 *
 *  Settings touched are put back; the driver rows are deleted before and after.
 *
 *     php -c .claude/php-dev.ini tests/wc1-drv-test.php
 * =====================================================================
 */
declare(strict_types=1);
if (PHP_SAPI !== 'cli') { http_response_code(403); exit('CLI only.'); }

require_once dirname(__DIR__) . '/includes/bootstrap.php';
require_once INCLUDE_PATH . '/driverauth.php';

$PASS = 0; $FAIL = 0;
function check(string $l, bool $ok, string $extra = ''): void {
    global $PASS, $FAIL;
    if ($ok) { $PASS++; echo "  \033[32mPASS\033[0m  $l\n"; }
    else     { $FAIL++; echo "  \033[31mFAIL\033[0m  $l" . ($extra !== '' ? ' — ' . mb_substr($extra, 0, 400) : '') . "\n"; }
}
function section(string $s): void { echo "-- $s --\n"; }

$ROOT = dirname(__DIR__);
$KEYS = ['driver_net_backoff_on', 'driver_park_sec', 'driver_battery_save_on', 'driver_gzip_in_on', 'driver_update_card_on', 'driver_app_on',
    'app_ver_driver_code', 'app_ver_driver_url', 'app_ver_driver_min_code', 'app_ver_driver_version'];
$saved = [];
foreach ($KEYS as $k) {
    $saved[$k] = Database::fetch('SELECT svalue, stype FROM settings WHERE skey = :k', ['k' => $k]);
}
$PHONE = '9199990007';   // throwaway crew phone
$cleanup = static function () use ($PHONE): void {
    foreach (Database::fetchAll('SELECT id FROM drivers WHERE phone = :p', ['p' => $PHONE]) as $d) {
        Database::run('DELETE FROM driver_devices WHERE driver_id = :d', ['d' => (int) $d['id']]);
        Database::run('DELETE FROM drivers WHERE id = :d', ['d' => (int) $d['id']]);
    }
};
$restore = static function () use ($saved): void {
    foreach ($saved as $k => $row) {
        if ($row === null) {
            Database::run('DELETE FROM settings WHERE skey = :k', ['k' => $k]);
        } else {
            Database::run('UPDATE settings SET svalue = :v WHERE skey = :k', ['v' => $row['svalue'], 'k' => $k]);
        }
    }
    Settings::flush();
};
$setS = static function (string $k, string $v, string $type): void {
    Database::run('UPDATE settings SET svalue = :v WHERE skey = :k', ['v' => $v, 'k' => $k]);
    if (Database::scalar('SELECT COUNT(*) FROM settings WHERE skey = :k', ['k' => $k], 0) == 0) {
        Settings::set($k, $v, $type, 'general', false);
    }
    Settings::flush();
};

/** Run api/driver.php in a child PHP (CLI: no session) with these request values; [code-ish, json]. */
$call = static function (string $method, string $action, string $token, array $extra = []) use ($ROOT): array {
    $runner = tempnam(sys_get_temp_dir(), 'wc1drv') . '.php';
    file_put_contents($runner, '<?php
$_SERVER["REQUEST_METHOD"] = ' . var_export($method, true) . ';
$_SERVER["HTTP_X_DRIVER_TOKEN"] = ' . var_export($token, true) . ';
$_SERVER["HTTP_USER_AGENT"] = "SHariDriver/1.7.0 (10; Android 34)";
foreach (' . var_export($extra, true) . ' as $k => $v) { $_SERVER[$k] = $v; }
$_GET["action"] = ' . var_export($action, true) . ';
chdir(' . var_export($ROOT, true) . ');
require ' . var_export($ROOT . '/api/driver.php', true) . ';
');
    $ini = $ROOT . '/.claude/php-dev.ini';
    $cmd = '"' . PHP_BINARY . '"' . (is_file($ini) ? ' -c "' . $ini . '"' : '') . ' "' . $runner . '"';
    $out = (string) shell_exec($cmd . ' 2>&1');
    @unlink($runner);
    @unlink(substr($runner, 0, -4));
    $j = json_decode(trim($out), true);
    return [is_array($j) ? 1 : 0, is_array($j) ? $j : ['raw' => $out]];
};

echo "\n=== wc1 B2: S Hari Driver 1.7.0 + api/driver.php ===\n\n";
$cleanup();
try {
    section('1. switches (migration)');
    $mig = (string) @file_get_contents($ROOT . '/database/upgrade-2026-12-02-drv-driver-net.sql');
    check('migration file exists, INSERT IGNORE only (never overwrites)', $mig !== '' && str_contains($mig, 'INSERT IGNORE INTO settings')
        && !preg_match('/\b(DROP|ALTER|UPDATE)\b/i', preg_replace('/^--.*$/m', '', $mig)));
    foreach (['driver_net_backoff_on' => 'bool', 'driver_park_sec' => 'int', 'driver_battery_save_on' => 'bool', 'driver_gzip_in_on' => 'bool', 'driver_update_card_on' => 'bool'] as $k => $t) {
        $row = Database::fetch('SELECT svalue, stype, is_public FROM settings WHERE skey = :k', ['k' => $k]);
        check("$k exists ($t, not public)", $row !== null && $row['stype'] === $t && (int) $row['is_public'] === 0, json_encode($row));
        check("  $k ships 0 / off in the migration", (bool) preg_match("/\('" . $k . "',\s*'0'/", $mig));
    }

    section('2. api/driver.php source');
    $src = (string) file_get_contents($ROOT . '/api/driver.php');
    $posDef = strpos($src, "define('SHG_STATELESS', true)");
    $posReq = strpos($src, "require_once dirname(__DIR__) . '/includes/bootstrap.php'");
    check('SHG_STATELESS asked BEFORE bootstrap (bootstrap honours it only with api_stateless_on)', $posDef !== false && $posReq !== false && $posDef < $posReq);
    check('no $_SESSION anywhere in the driver API (token only)', !str_contains($src, '$_SESSION'));
    foreach (['driverauth', 'livetrips'] as $inc) {
        check("  includes/$inc.php reads no \$_SESSION", !str_contains((string) file_get_contents(INCLUDE_PATH . "/$inc.php"), '$_SESSION'));
    }
    check('$netCfg reads the 4 settings (default off / 0)', str_contains($src, "Settings::getBool('driver_net_backoff_on', false)")
        && str_contains($src, "Settings::getInt('driver_park_sec', 0)") && str_contains($src, "Settings::getBool('driver_gzip_in_on', false)")
        && str_contains($src, "Settings::getBool('driver_battery_save_on', false)"));
    check('fix 1: $netCfg carries updateCard from driver_update_card_on (default off)', str_contains($src, "'updateCard'  => Settings::getBool('driver_update_card_on', false)"));
    check('me: crew += $netCfg()', str_contains($src, '$crew += $netCfg();'));
    check("start + ping answers carry 'net'", substr_count($src, "'net' => \$netCfg()") === 2);
    check("busping: parkSec = setting or the old 60, plus 'net'", str_contains($src, "'parkSec' => \$net['parkSec'] > 0 ? \$net['parkSec'] : 60") && str_contains($src, "'net' => \$net]"));
    check('gzip body while driver_gzip_in_on is off -> 415 (the app resends plain)', str_contains($src, "Response::error('Send this without gzip.', 415)"));
    $lint = (string) shell_exec('"' . PHP_BINARY . '" -l "' . $ROOT . '/api/driver.php" 2>&1');
    check('php -l api/driver.php', str_contains($lint, 'No syntax errors'), $lint);

    section('3. api/driver.php for real (child process)');
    $setS('driver_app_on', '1', 'bool');
    $did = (int) Database::insert('drivers', ['full_name' => 'Wc1 Drv Test', 'phone' => $PHONE, 'role' => 'driver', 'is_active' => 1]);
    DriverAuth::setPin($did, '4821');
    $iss = DriverAuth::issue($did, 'SHariDriver/1.7.0 (10; Android 34)');
    check('throwaway driver + device token', $iss !== null && strlen((string) ($iss['token'] ?? '')) === 48);
    $tok = (string) ($iss['token'] ?? '');

    foreach (['driver_net_backoff_on' => '0', 'driver_park_sec' => '0', 'driver_battery_save_on' => '0', 'driver_gzip_in_on' => '0', 'driver_update_card_on' => '0'] as $k => $v) {
        $setS($k, $v, $k === 'driver_park_sec' ? 'int' : 'bool');
    }
    [$okj, $j] = $call('GET', 'me', $tok);
    $crew = $j['data']['crew'] ?? null;
    check('me answers ok', $okj === 1 && ($j['ok'] ?? false) === true, json_encode($j, JSON_UNESCAPED_UNICODE));
    check('  all off: crew netBackoff/gzipIn/batterySave false, parkSec 0', is_array($crew) && ($crew['netBackoff'] ?? null) === false
        && ($crew['gzipIn'] ?? null) === false && ($crew['batterySave'] ?? null) === false && ($crew['parkSec'] ?? null) === 0
        && ($crew['updateCard'] ?? null) === false, json_encode($crew));
    check('  the older fields are still there (pingSec, dutyState, announce)', isset($j['data']['pingSec']) && is_array($crew) && array_key_exists('dutyState', $crew) && array_key_exists('announce', $crew));

    $setS('driver_net_backoff_on', '1', 'bool'); $setS('driver_park_sec', '90', 'int');
    $setS('driver_battery_save_on', '1', 'bool'); $setS('driver_gzip_in_on', '1', 'bool'); $setS('driver_update_card_on', '1', 'bool');
    [, $j] = $call('GET', 'me', $tok);
    $crew = $j['data']['crew'] ?? [];
    check('switches on: netBackoff/gzipIn/batterySave true, parkSec 90', ($crew['netBackoff'] ?? null) === true && ($crew['gzipIn'] ?? null) === true
        && ($crew['batterySave'] ?? null) === true && ($crew['parkSec'] ?? null) === 90 && ($crew['updateCard'] ?? null) === true, json_encode($crew));
    $setS('driver_park_sec', '99999', 'int');
    [, $j] = $call('GET', 'me', $tok);
    check('parkSec is capped at 600', ($j['data']['crew']['parkSec'] ?? null) === 600, json_encode($j['data']['crew'] ?? null));

    $setS('driver_gzip_in_on', '0', 'bool');
    [, $j] = $call('POST', 'ping', $tok, ['HTTP_CONTENT_ENCODING' => 'gzip', 'CONTENT_TYPE' => 'application/json']);
    check('gzip body with driver_gzip_in_on off -> 415 error', ($j['ok'] ?? true) === false && str_contains((string) ($j['error'] ?? ''), 'without gzip'), json_encode($j));
    [, $j] = $call('GET', 'me', '');
    check('no token -> sign in again (401 text), no crash', ($j['ok'] ?? true) === false && str_contains((string) ($j['error'] ?? ''), 'sign in'), json_encode($j));

    section('4. Android sources (android-apps/driver)');
    $AD = dirname($ROOT, 4) . '/android-apps/driver';
    if (!is_dir($AD)) {
        echo "  SKIP  android-apps not beside public_html (server copy)\n";
    } else {
        $J = $AD . '/app/src/main/java/com/shreehariglobal/driver/';
        $rd = static fn(string $p): string => is_file($p) ? (string) file_get_contents($p) : '';
        $gradle = $rd($AD . '/app/build.gradle');
        $api = $rd($J . 'Api.java'); $ts = $rd($J . 'TrackService.java'); $ma = $rd($J . 'MainActivity.java');
        $st = $rd($J . 'Store.java'); $wd = $rd($J . 'Watchdog.java'); $an = $rd($J . 'Announce.java');
        $man = $rd($AD . '/app/src/main/AndroidManifest.xml'); $readme = $rd($AD . '/README-NEPALI.md');
        check('versionCode 10 / versionName 1.7.0', (bool) preg_match('/versionCode\s+10\b/', $gradle) && str_contains($gradle, "versionName '1.7.0'"));
        check('README has the 1.7.0 section + APK name', str_contains($readme, '## 1.7.0') && str_contains($readme, 'S-Hari-Driver-1.7.0.apk'));
        // DRV-1
        check('UA carries the real version (PackageManager, no BuildConfig)', str_contains($api, '"SHariDriver/" + myName + " (" + myCode + "; Android "') && str_contains($api, 'getPackageInfo'));
        check('  X-App-Version header', str_contains($api, '"X-App-Version"'));
        check('  status 0 kept for timeouts (Announce/SOS retry rules unchanged) + timedOut flag', str_contains($api, 'catch (SocketTimeoutException e)') && str_contains($api, 'new Res(0, null, true, 0)')
            && str_contains($an, 'if (r.status == 0 || r.status == 502 || r.status == 504) return true;'));
        check('  Retry-After parsed', str_contains($api, 'c.getHeaderField("Retry-After")'));
        check('  keep-alive only with the switch (disconnect unless reused)', str_contains($api, 'reuse = keepAlive && st < 400;') && str_contains($api, 'if (c != null && !reuse) c.disconnect();'));
        check('  getRetry: GET only, 1 s then 3 s +-30 %, off = one get', str_contains($api, 'long[] waits = {1000, 3000};') && str_contains($api, 'jitter(waits[i], 0.3)') && str_contains($api, 'if (!keepAlive) return r;'));
        check('  a timeout / our own 503 is never retried', str_contains($api, '(r.status == 0 && !r.timedOut)') && str_contains($api, '(r.status == 503 && r.body == null)'));
        check('  gzip only after gzipIn, bodies > 2 KB, 415 -> plain at once', str_contains($api, 'gzip && b.length > GZIP_MIN') && str_contains($api, 'if (gz && st == 415)'));
        check('  POSTs are never wrapped in a retry', !preg_match('/postRetry|retry\w*\(\s*"POST"/', $api));
        // Store
        check('Store.net: missing field = off; keeps Api in step', str_contains($st, 'n.optBoolean("netBackoff", false)') && str_contains($st, 'Api.gzip = gz;') && str_contains($st, 'Api.keepAlive = nb;'));
        check('  saveCrew + startTrip + Watchdog + TrackService replies feed Store.net', str_contains($ma, 'Store.net(this, crew);') && str_contains($ma, 'Store.net(this, r.data().optJSONObject("net"));')
            && str_contains($wd, 'Store.net(app, r.data().optJSONObject("crew"));') && str_contains($ts, 'Store.net(this, r.data().optJSONObject("net"));'));
        // DRV-2
        check('backoff: base x 2^n, max 5 min, +-20 %, Retry-After, SOS cap 30 s', str_contains($ts, 'Math.min(base << Math.min(fails, 5), MAX_BACKOFF_MS)')
            && str_contains($ts, 'Api.jitter(Math.min(d, MAX_BACKOFF_MS), 0.2)') && str_contains($ts, 'MAX_BACKOFF_MS = 300000') && str_contains($ts, 'Math.min(d, SOS_CAP_MS)'));
        check('  only with the switch: nextDelay / registerNet inside if (Store.netBackoff)', (bool) preg_match('/if \(Store\.netBackoff\(TrackService\.this\)\) \{\s*delay = nextDelay\(delay\);\s*registerNet\(\);/', $ts));
        check('  no network = no HTTP try (switch on)', str_contains($ts, 'if (Store.netBackoff(this) && !online()) { waitingNet = true; return; }'));
        check('  network back -> one flush on the GPS thread, not at registration', str_contains($ts, 'registerDefaultNetworkCallback(cb)') && str_contains($ts, 'netCbAt < 3000') && str_contains($ts, 'hh.removeCallbacks(flush);'));
        check('  callback removed on stop', str_contains($ts, 'hh.post(() -> { unregisterNet(); saveQueue();'));
        check('  fast drain only after a full 300 batch, 3 s (20/min < 40/min)', str_contains($ts, 'moreToSend = pts.length() >= 300 && !queue.isEmpty();') && str_contains($ts, 'DRAIN_MS = 3000'));
        // DRV-3
        check('coalesced saves: persist() = dirty with the switch, else save now', str_contains($ts, 'if (Store.netBackoff(this)) dirty = true; else saveQueue();') && substr_count($ts, 'persist();') === 5);
        check('  written at most every 60 s by the flush; always on stop and mode switch', str_contains($ts, 'SAVE_EVERY_MS = 60000') && str_contains($ts, "synchronized (queue) { queue.clear(); queued = 0; }\n        saveQueue();"));
        // DRV-4
        check('compass only when slow (<= 8 on, > 12 off) with battery save; UI rate otherwise', str_contains($ts, 'if (kmh <= 8) compass(true);') && str_contains($ts, 'else if (kmh > 12) compass(false);')
            && str_contains($ts, 'Store.batterySave(this) && !MainActivity.shown ? SensorManager.SENSOR_DELAY_NORMAL : SensorManager.SENSOR_DELAY_UI'));
        check('  parked bus at most every parkSec (0 = pingSec)', str_contains($ts, 'if ("bus".equals(mode) && park > 0) delay = Math.max(delay, park * 1000L);'));
        $capAt = strpos($ts, 'delay = Math.min(delay, Store.netBackoff(TrackService.this) ? SOS_CAP_MS');
        check('fix 2: SOS waiting caps the flush delay OUTSIDE the backoff block (off = pingSec, on = 30 s)',
            str_contains($ts, 'if (Sos.pending(TrackService.this) > 0) delay = Math.min(delay, Store.netBackoff(TrackService.this) ? SOS_CAP_MS : every * 1000L);')
            && $capAt > strpos($ts, 'if (dirty && SystemClock.elapsedRealtime() - savedAt >= SAVE_EVERY_MS) saveQueue();')
            && $capAt < strpos($ts, 'if (running && h != null) h.postDelayed(this, delay);'));
        check('  fix 2: a failure never shortens the park wait (max(base, backoff))', str_contains($ts, 'd = Math.max(base, Api.jitter(Math.min(d, MAX_BACKOFF_MS), 0.2));'));
        /* the flush delay rule mirrored (jitter = 0): ping s, park s, backoff on, failures, SOS waiting -> ms */
        $delayOf = static function (int $ping, int $park, bool $bo, int $fails, bool $sos): int {
            $d = $ping * 1000; if ($park > 0) $d = max($d, $park * 1000);
            if ($bo) { $b = $d; if ($fails > 0) $d = max($b, min($b << min($fails, 5), 300000)); if ($sos) $d = min($d, 30000); $d = max(1000, $d); }
            if ($sos) $d = min($d, $bo ? 30000 : $ping * 1000);
            return $d;
        };
        check('  fix 2 rule: park 600 + backoff OFF + SOS waiting -> pingSec (15 s, as 1.6.0)', $delayOf(15, 600, false, 0, true) === 15000);
        check('  fix 2 rule: park 600 + backoff ON + SOS waiting -> 30 s', $delayOf(15, 600, true, 2, true) === 30000);
        check('  fix 2 rule: park 600 + backoff ON + 3 failures -> stays 600 s (was 300 s)', $delayOf(15, 600, true, 3, false) === 600000);
        check('  fix 2 rule: no park, all off -> pingSec (1.6.0)', $delayOf(15, 0, false, 0, false) === 15000 && $delayOf(15, 0, false, 0, true) === 15000);
        check('  screen polls stop in onPause only with battery save, back on resume', str_contains($ma, 'if (Store.batterySave(this)) {') && str_contains($ma, 'ui.removeCallbacks(tripTick);')
            && str_contains($ma, 'if (pollsPaused) {') && str_contains($ma, 'if (pollsPaused || !"trips".equals(screen)'));
        // DRV-5
        check('update check: app-version.php?app=driver, at most every 6 h, after a good me', str_contains($ma, 'SITE + "/api/app-version.php?app=driver"') && str_contains($ma, 'UPD_EVERY_MS = 6 * 3600 * 1000L') && str_contains($ma, 'checkUpdate();   // wc1 (DRV-5)'));
        check('fix 1: offer rule = higher versionCode + our https APK; prompt not required', str_contains($ma, 'j != null && j.optBoolean("prompt", true) && j.optInt("versionCode", 0) > myCode && siteApk(j.optString("url", ""))')
            && !str_contains($ma, 'optBoolean("prompt", false)') && str_contains($ma, 'Store.update(this, offer(j, Api.myCode) ? j.toString() : "");') && str_contains($ma, 'if (!offer(j, Api.myCode)) return;'));
        check('  fix 1: behind driver_update_card_on (no call, no card while off)', str_contains($ma, 'if (!Store.updateCard(this)) return;   // switch off')
            && str_contains($ma, 'if (!Store.updateCard(this)) return;   // the office turned') && str_contains($st, 'n.optBoolean("updateCard", false)'));
        check('  fix 1: README no longer names a "prompt switch"', !str_contains($readme, 'prompt switch') && str_contains($readme, 'driver_update_card_on'));
        /* the REAL /api/app-version.php answer (AppVersions::get) through the app's offer rule, mirrored */
        if (!class_exists('AppVersions', false)) { define('SHG_APP_VERSION_LIB', true); require_once $ROOT . '/api/app-version.php'; }
        $offerOf = static function (array $j, int $my): bool {
            $u = parse_url((string) ($j['url'] ?? '')) ?: [];
            $host = strtolower((string) ($u['host'] ?? ''));
            return ($j['prompt'] ?? true) !== false && (int) ($j['versionCode'] ?? 0) > $my
                && ($u['scheme'] ?? '') === 'https' && in_array($host, ['www.shreehariglobal.in', 'shreehariglobal.in'], true);
        };
        $setS('app_ver_driver_version', '1.8.0', 'string'); $setS('app_ver_driver_code', '11', 'int'); $setS('app_ver_driver_min_code', '11', 'int');
        $setS('app_ver_driver_url', 'https://www.shreehariglobal.in/downloads/S-Hari-Driver-1.8.0.apk', 'string');
        $av = ['ok' => true] + AppVersions::get('driver');
        check('  fix 1: real app-version reply (no prompt field) -> 1.7.0 (code 10) gets the offer', !array_key_exists('prompt', $av) && $offerOf($av, 10), json_encode($av));
        check('  fix 1: same reply -> a code-11 phone gets nothing; minVersionCode 11 makes 1.7.0 red', !$offerOf($av, 11) && 10 < (int) $av['minVersionCode']);
        $setS('app_ver_driver_url', 'http://evil.example/x.apk', 'string');
        check('  fix 1: a foreign / http link is never offered', !$offerOf(['ok' => true] + AppVersions::get('driver'), 10));
        $setS('app_ver_driver_url', 'https://www.shreehariglobal.in/downloads/S-Hari-Driver-1.8.0.apk', 'string'); $setS('app_ver_driver_code', '10', 'int');
        check('  fix 1: versionCode 10 filled (= this APK) -> no card on 1.7.0', !$offerOf(['ok' => true] + AppVersions::get('driver'), 10));
        check('  opens only https on our own site (browser, no install permission)', str_contains($ma, '"https".equals(u.getScheme())') && str_contains($ma, '"www.shreehariglobal.in".equals(host)') && !str_contains($man, 'REQUEST_INSTALL_PACKAGES'));
        check('  Nepali first; below minVersionCode = red card + one toast a day, never a block', str_contains($ma, '⬆ नयाँ संस्करण') && str_contains($ma, 'UPD_NAG_MS = 24 * 3600 * 1000L') && str_contains($ma, 'Trip, GPS and SOS keep working'));
        check('manifest: the same 11 permissions as 1.6.0', substr_count($man, '<uses-permission ') === 11);
    }

    section('5. the APK');
    $REL = dirname($ROOT, 4) . '/android-apps/RELEASE';
    $apk = $REL . '/S-Hari-Driver-1.7.0.apk';
    if (!is_dir($REL)) {
        echo "  SKIP  no android-apps/RELEASE here\n";
    } else {
        check('RELEASE/S-Hari-Driver-1.7.0.apk exists, 1.6.0 kept', is_file($apk) && is_file($REL . '/S-Hari-Driver-1.6.0.apk'));
        $bt = '';
        foreach (glob('C:/Users/hp/AppData/Local/Android/Sdk/build-tools/*', GLOB_ONLYDIR) ?: [] as $d) { $bt = $d; }
        if ($bt === '' || !is_file($apk)) {
            echo "  SKIP  no build-tools / APK\n";
        } else {
            $b = (string) shell_exec('"' . $bt . '/aapt2.exe" dump badging "' . $apk . '" 2>&1');
            check("APK versionCode='10' versionName='1.7.0'", str_contains($b, "versionCode='10' versionName='1.7.0'"));
            $perm = static function (string $file) use ($bt): array {
                preg_match_all("/uses-permission: name='([^']+)'/", (string) shell_exec('"' . $bt . '/aapt2.exe" dump badging "' . $file . '" 2>&1'), $m);
                $p = array_unique($m[1]); sort($p); return $p;
            };
            check('APK permissions = 1.6.0 exactly', $perm($apk) === $perm($REL . '/S-Hari-Driver-1.6.0.apk'), implode(',', $perm($apk)));
            $cert = static function (string $file) use ($bt): string {
                $o = (string) shell_exec('"' . $bt . '/apksigner.bat" verify --print-certs "' . $file . '" 2>&1');
                return preg_match('/SHA-256 digest: ([0-9a-f]{64})/', $o, $m) ? $m[1] : '';
            };
            $c1 = $cert($apk);
            check('signed with the same cert as 1.6.0 (installs over it)', $c1 !== '' && $c1 === $cert($REL . '/S-Hari-Driver-1.6.0.apk'), $c1);
        }
    }
} finally {
    $cleanup();
    $restore();
}

echo "\nPASSED: $PASS   FAILED: $FAIL\n";
exit($FAIL > 0 ? 1 : 0);
