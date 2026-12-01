<?php
/**
 * =====================================================================
 *  app1-boot-test.php — boot animation v2 (app1 A2, 1 Dec 2026).
 *
 *  Static checks on app.template.html / index.php (switch wired, v2
 *  keyframes animate transform + opacity only, reduced-motion block,
 *  'shg:boot-done' on every path, old scene untouched) and an HTTP render
 *  check on the local dev server with app_boot_v2_on off and on.
 *  The setting is put back exactly as it was.
 *
 *     php -c .claude/php-dev.ini tests/app1-boot-test.php [http://localhost:8991]
 * =====================================================================
 */
declare(strict_types=1);
if (PHP_SAPI !== 'cli') { http_response_code(403); exit('CLI only.'); }

require_once dirname(__DIR__) . '/includes/bootstrap.php';

$PASS = 0; $FAIL = 0;
function check(string $l, bool $ok, string $extra = ''): void {
    global $PASS, $FAIL;
    if ($ok) { $PASS++; echo "  \033[32mPASS\033[0m  $l" . ($extra !== '' ? " — $extra" : '') . "\n"; }
    else     { $FAIL++; echo "  \033[31mFAIL\033[0m  $l" . ($extra !== '' ? " — $extra" : '') . "\n"; }
}
function section(string $s): void { echo "-- $s --\n"; }

$ROOT = dirname(__DIR__);
$BASE = rtrim($argv[1] ?? 'http://localhost:8991', '/');
$tpl  = (string) file_get_contents($ROOT . '/app.template.html');
$idx  = (string) file_get_contents($ROOT . '/index.php');

/* the splash block only: from #appSplash to the end of its script */
$a = strpos($tpl, '<div id="appSplash"');
$b = $a === false ? false : strpos($tpl, '</script>', $a);
$blk = ($a !== false && $b !== false) ? substr($tpl, $a, $b - $a) : '';

section('switch wiring');
check('index.php reads app_boot_v2_on default OFF', str_contains($idx, "Settings::getBool('app_boot_v2_on', false)"));
check('index.php sends the key only while ON', (bool) preg_match("/if \\(Settings::getBool\\('app_boot_v2_on', false\\)\\) \\{\\s*(\\/\\/[^\\n]*)?\\s*\\\$boot\\['settings'\\]\\['app_boot_v2_on'\\] = true;/", $idx));
check('template reads st.app_boot_v2_on', str_contains($blk, 'st.app_boot_v2_on'));
check('migration file ships the row OFF', str_contains((string) @file_get_contents($ROOT . '/database/upgrade-2026-12-01-app1-boot.sql'), "('app_boot_v2_on', '0', 'bool'"));

section('v2 CSS: compositor only');
preg_match_all('/@keyframes (av2\w+)\{((?:[^{}]*\{[^{}]*\})*)\}/', $blk, $kf, PREG_SET_ORDER);
$names = array_column($kf, 1);
check('v2 keyframes found', count($kf) >= 8, implode(',', $names));
$bad = [];
foreach ($kf as $k) {
    preg_match_all('/([a-z-]+)\s*:/', $k[2], $props);
    foreach ($props[1] as $p) {
        if (!in_array($p, ['opacity', 'transform'], true)) { $bad[] = $k[1] . ':' . $p; }
    }
}
check('v2 keyframes animate only opacity + transform', $bad === [], implode(' ', $bad));
$kfAll = implode("\n", array_column($kf, 0));
check('no clip-path / filter / stroke in v2 keyframes', !preg_match('/clip-path|filter|stroke|width|height|top|left|box-shadow/', $kfAll));
preg_match_all('/animation:\s*(av2\w+)/', $blk, $used);
$unknown = array_diff(array_unique($used[1]), $names);
check('every av2 animation has its keyframes', $unknown === [], implode(',', $unknown));
preg_match_all('/^#appSplash[^{]*\.av2[^{]*\{([^}]*)\}/m', $blk, $rules);
$v2rules = implode("\n", $rules[1]);
check('v2 rules use no clip-path/filter', !preg_match('/clip-path|filter\s*:/', $v2rules));
check('easing is the spring-ish curve', substr_count($blk, 'cubic-bezier(.2,.9,.25,1.05)') >= 5);
check('logo scales 0.86 -> 1 with opacity', str_contains($blk, '@keyframes av2Logo{from{opacity:0;transform:scale(.86)}to{opacity:1;transform:scale(1)}}'));
check('bus glides with translate3d', str_contains($blk, '@keyframes av2Bus{from{opacity:0;transform:translate3d('));
check('will-change only inside .av2 rules', !preg_match('/^#appSplash(?![^{]*\.av2)[^{]*\{[^}]*will-change/m', preg_replace('/#appSplash\.as4 \.as-car\{[^}]*\}/', '', $blk)));
check('reduced-motion block for v2 (150 ms fade)', (bool) preg_match('/@media \(prefers-reduced-motion:reduce\)\{#appSplash\.av2 \*[^}]*animation:none!important\}#appSplash\.av2\{animation:av2Out \.15s/', $blk));
check('reduced class av2-r = 150 ms fade, no motion', str_contains($blk, '#appSplash.av2-r{animation:av2Out .15s') && str_contains($blk, '#appSplash.av2-r *{animation:none!important}'));

section('v2 script');
check('timing: full <= 1.2 s, quick <= 0.4 s', str_contains($blk, "m === 'f' ? [920, 1200] : m === 'q' ? [180, 400] : [200, 350]"));
check('full fade ends at 1.2 s (0.92 + 0.28)', str_contains($blk, '#appSplash.av2{will-change:opacity;animation:av2Out .28s .92s'));
check('quick fade ends at 0.4 s (0.18 + 0.22)', str_contains($blk, '#appSplash.av2-q{animation:av2Out .22s .18s'));
check('tap anywhere skips', str_contains($blk, "s.addEventListener('pointerdown', tap)") && str_contains($blk, "s.classList.add('av2-skip')"));
check('input released when the fade starts', str_contains($blk, "s.classList.add('av2-x'); }, T[0])") && str_contains($blk, '#appSplash.av2-x{pointer-events:none}'));
check('Save-Data / <=2 GB -> quick', str_contains($blk, 'navigator.connection.saveData') && str_contains($blk, "if (!scene || lo) m = 'q';"));
check('repeat opens on the device -> quick', str_contains($blk, "localStorage.getItem('shg:boot2') ? 'q' : 'f'"));
check('v2 never waits for load', !preg_match("/if \\(v2\\)[\\s\\S]*addEventListener\\('load'[\\s\\S]*return;\\s*\\}\\s*if \\(scene && !app\\)/", $blk));
$v2s = (string) strstr((string) strstr($blk, 'if (v2) {'), "if (scene && !app) {", true);
check('no layout reads in v2 script', $v2s !== '' && !preg_match('/offset(Width|Height|Top|Left)|getBoundingClientRect|getComputedStyle|client(Width|Height)|scroll(Top|Height)/', $v2s));
check('no per-frame style writes (rAF only starts the clock)', substr_count($v2s, 'requestAnimationFrame') === 1 && !str_contains($v2s, '.style.'));
check('performance marks for measuring', str_contains($v2s, "performance.mark('shg-boot-v2-start')") && str_contains($v2s, "performance.mark('shg-boot-v2-end')"));

section("'shg:boot-done' on every path");
check('event dispatched once (guard)', str_contains($blk, "new Event('shg:boot-done')") && str_contains($blk, 'if (fired) return; fired = true;'));
check('html[data-booted=1] set', str_contains($blk, "D.setAttribute('data-booted', '1')"));
check('no splash element -> done', str_contains($blk, "if (!s) { bootDone(); return; }"));
check('v2 not shown -> done', str_contains($blk, "if (!m) { s.parentNode.removeChild(s); bootDone(); return; }"));
check('v2 end -> done', (bool) preg_match('/var end2 = function \(\) \{[\s\S]*?bootDone\(\);/', $blk));
check('old path skipped -> done', str_contains($blk, "if ((!app || seen) && !first) { s.parentNode.removeChild(s); bootDone(); return; }"));
check('old path end -> done', str_contains($blk, "if (s.parentNode) s.parentNode.removeChild(s); bootDone(); }, 420);"));

section('old scene untouched');
foreach (['@keyframes asDraw{to{clip-path:inset(0 0 0 0)}}', '#appSplash.as3 .as-logo img{clip-path:inset(0 100% 0 0)', "minMs = full ? 2600 : 650, maxMs = full ? 3000 : 1200",
          "@keyframes asDrive{0%{opacity:0;transform:translateX(-125%) rotateY(-32deg) scale(.86)}", "window.addEventListener('load', function () { loaded = true; out(); });"] as $needle) {
    check('still there: ' . substr($needle, 0, 48), str_contains($blk, $needle));
}

section('HTTP render (' . $BASE . ')');
$saved = Database::fetch('SELECT svalue FROM settings WHERE skey = :k', ['k' => 'app_boot_v2_on']);
$get = static function (string $url): string {
    $ctx = stream_context_create(['http' => ['timeout' => 30, 'ignore_errors' => true, 'header' => "User-Agent: Mozilla/5.0 (Linux; Android 13) app1-boot-test\r\n"]]);
    return (string) @file_get_contents($url, false, $ctx);
};
$bootOf = static function (string $html): ?array {
    if (!preg_match('/window\.SHG_BOOT = (\{.*?\});\r?\n/s', $html, $m)) { return null; }
    $j = json_decode($m[1], true);
    return is_array($j) ? $j : null;
};
try {
    foreach (['0' => false, '1' => true] as $val => $want) {
        Settings::set('app_boot_v2_on', $val, 'bool', 'general', false);
        Settings::flush();
        $html = $get($BASE . '/?t=' . microtime(true));
        $boot = $bootOf($html);
        if ($html === '' || $boot === null) {
            check("page renders (switch $val)", false, 'no SHG_BOOT - is the dev server up?');
            continue;
        }
        check("page renders (switch $val)", str_contains($html, 'id="appSplash"') && str_contains($html, '@keyframes av2Wash'));
        $has = array_key_exists('app_boot_v2_on', $boot['settings'] ?? []);
        if ($want) {
            check('ON: SHG_BOOT.settings.app_boot_v2_on === true', ($boot['settings']['app_boot_v2_on'] ?? null) === true);
        } else {
            check('OFF: key absent from SHG_BOOT (page as before)', !$has);
        }
    }
} finally {
    if ($saved === null) {
        Database::run('DELETE FROM settings WHERE skey = :k', ['k' => 'app_boot_v2_on']);
    } else {
        Database::run('UPDATE settings SET svalue = :v WHERE skey = :k', ['v' => $saved['svalue'], 'k' => 'app_boot_v2_on']);
    }
    Settings::flush();
}
check('setting restored', Database::fetch('SELECT svalue FROM settings WHERE skey = :k', ['k' => 'app_boot_v2_on']) == $saved);

echo "\n" . ($FAIL === 0 ? "\033[32mALL PASSED\033[0m" : "\033[31mFAILED: $FAIL\033[0m") . " ($PASS passed)\n";
exit($FAIL === 0 ? 0 : 1);
