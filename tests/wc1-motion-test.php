<?php
/**
 * =====================================================================
 *  wc1-motion-test.php — S Hari Motion (wc1 B4, MO-1..MO-13, 2 Dec 2026).
 *
 *  Budget (MO-13): motion.css <= 6 KB, 37-motion.js <= 9 KB source and
 *  <= 6 KB with comments/spaces stripped; motion.css keyframes animate
 *  transform/opacity (+ scale/translate) only; every rule sits under
 *  html.shm-*; both files are in the sw.js PRECACHE and app.template.html.
 *  Switch rows (public, bool, default 0) reach SHG_BOOT via publicSettings.
 *  The one-line gates in 05/21/30/31 are present. 37-motion.js itself runs
 *  in a tiny fake browser (tests/wc1-motion-harness.js, Node) to prove:
 *  all OFF = nothing attached, VT only with the API, lite classes,
 *  one-tap-one-buzz, count-up ends on the server's exact text.
 *  Local shari_test; the settings touched are put back.
 *
 *     php -c .claude/php-dev.ini tests/wc1-motion-test.php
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
$css  = (string) @file_get_contents($ROOT . '/assets/css/motion.css');
$js   = (string) @file_get_contents($ROOT . '/assets/js/37-motion.js');
$KEYS = ['motion_v2_on', 'motion_vt_on', 'motion_lite_on', 'motion_ticket_one_on', 'motion_haptic_one_on', 'motion_countup_on'];

echo "\n=== wc1 motion: budget, switches, gates, runtime ===\n\n";

section('budget (MO-13)');
check('motion.css exists and <= 6144 bytes', $css !== '' && strlen($css) <= 6144, strlen($css) . ' B');
check('37-motion.js exists and source <= 9216 bytes', $js !== '' && strlen($js) <= 9216, strlen($js) . ' B');
$min = preg_replace('~/\*.*?\*/~s', '', $js);
$min = preg_replace('~(?m)//[^\n\'"]*$~', '', $min);
$min = implode("\n", array_filter(array_map('trim', explode("\n", $min)), 'strlen'));
$min = preg_replace('~\s*([{}();,=:+<>?|&!*/-])\s*~', '$1', $min);
check('37-motion.js minified-ish <= 6144 bytes', strlen($min) <= 6144, strlen($min) . ' B');

/* keyframes: only compositor properties */
$bad = [];
if (preg_match_all('~@keyframes\s+([\w-]+)\s*\{((?:[^{}]*\{[^{}]*\})*)\s*\}~', $css, $m, PREG_SET_ORDER)) {
    foreach ($m as $k) {
        if (preg_match('~(?<![\w-])(top|left|right|bottom|width|height|margin[\w-]*|padding[\w-]*|box-shadow|filter|background[\w-]*|clip-path)\s*:~', $k[2], $p)) {
            $bad[] = $k[1] . ':' . $p[1];
        }
    }
}
check('motion.css has keyframes', !empty($m));
check('no keyframe animates layout / paint properties', $bad === [], implode(', ', $bad));
check('no keyframe name clashes with an older stylesheet', (function () use ($css, $ROOT): bool {
    preg_match_all('~@keyframes\s+([\w-]+)~', $css, $mm);
    foreach (glob($ROOT . '/assets/css/*.css') as $f) {
        if (basename($f) === 'motion.css') continue;
        $o = (string) file_get_contents($f);
        foreach ($mm[1] as $n) if (preg_match('~@keyframes\s+' . preg_quote($n, '~') . '\b~', $o)) return false;
    }
    return true;
})());

/* every style rule is scoped (inert while every switch is off) */
$flat = preg_replace('~/\*.*?\*/~s', '', $css);
$flat = preg_replace('~@keyframes\s+[\w-]+\s*\{((?:[^{}]*\{[^{}]*\})*)\s*\}~', '', $flat);
$flat = preg_replace('~@(media|supports)[^{]*\{~', '', $flat);   // unwrap the group rules
$unscoped = [];
if (preg_match_all('~([^{}]+)\{[^{}]*\}~', $flat, $rs)) {
    foreach ($rs[1] as $selList) {
        foreach (preg_split('~,(?![^(]*\))~', $selList) as $sel) {
            $sel = trim($sel);
            if ($sel === '') continue;
            if (!preg_match('~^html\.shm-(on|vt|lw|lite|t1)\b~', $sel)) $unscoped[] = $sel;
        }
    }
}
check('every motion.css rule is under html.shm-*', $unscoped === [] && !empty($rs[1]), implode(' | ', array_slice($unscoped, 0, 4)));
check('reduced motion: the press shrink sits in a no-preference media query', (bool) preg_match('~@media \(prefers-reduced-motion:no-preference\)\{html\.shm-on:not\(\[data-motion=reduced\]\)~', $css));

$sw  = (string) file_get_contents($ROOT . '/sw.js');
$tpl = (string) file_get_contents($ROOT . '/app.template.html');
check('sw.js PRECACHE carries motion.css + 37-motion.js', str_contains($sw, "'/assets/css/motion.css?v='") && str_contains($sw, "'/assets/js/37-motion.js?v='"));
check('app.template.html loads both with a stamp', (bool) preg_match('~/assets/css/motion\.css\?v=\d{8}\w~', $tpl) && (bool) preg_match('~<script defer src="/assets/js/37-motion\.js\?v=\d{8}\w~', $tpl));

section('switch rows (MO-12)');
$saved = [];
foreach ($KEYS as $k) {
    $saved[$k] = Database::fetch('SELECT svalue FROM settings WHERE skey = :k', ['k' => $k]);
}
try {
    $sql = (string) file_get_contents($ROOT . '/database/upgrade-2026-12-02-motion-switches.sql');
    check('migration is INSERT IGNORE only (never overwrites, never drops)', str_contains($sql, 'INSERT IGNORE INTO settings') && !preg_match('~\b(DROP|ALTER|UPDATE|DELETE)\b~i', $sql));
    foreach ($KEYS as $k) {
        check("migration ships $k OFF and public", (bool) preg_match("~\('" . $k . "',\s*'0',\s*'bool',\s*'app',\s*'[^']+',\s*1\)~u", $sql));
        $row = Database::fetch('SELECT stype, is_public FROM settings WHERE skey = :k', ['k' => $k]);
        check("  row $k applied locally (bool, public)", $row !== null && $row['stype'] === 'bool' && (int) $row['is_public'] === 1);
    }
    foreach ($KEYS as $k) { Settings::set($k, false, 'bool', 'app', true); }
    Settings::flush();
    $pub = Settings::publicSettings();
    check('OFF: every switch reaches SHG_BOOT as false', array_reduce($KEYS, static fn ($c, $k) => $c && array_key_exists($k, $pub) && $pub[$k] === false, true));
    Settings::set('motion_v2_on', true, 'bool', 'app', true); Settings::flush();
    $pub = Settings::publicSettings();
    check('ON: motion_v2_on reaches SHG_BOOT as true', ($pub['motion_v2_on'] ?? null) === true);
    $help = (string) file_get_contents($ROOT . '/admin/settings.php');
    check('admin/settings.php has a Nepali-first help line for each switch', array_reduce($KEYS, static fn ($c, $k) => $c && (bool) preg_match("~'" . $k . "'\s*=>\s*'\p{Devanagari}~u", $help), true));
} finally {
    foreach ($saved as $k => $row) {
        if ($row === null) Database::run('DELETE FROM settings WHERE skey = :k', ['k' => $k]);
        else Database::run('UPDATE settings SET svalue = :v WHERE skey = :k', ['v' => $row['svalue'], 'k' => $k]);
    }
    Settings::flush();
}
check('settings put back', array_reduce($KEYS, static function ($c, $k) use ($saved) {
    $now = Database::fetch('SELECT svalue FROM settings WHERE skey = :k', ['k' => $k]);
    return $c && (($now['svalue'] ?? null) === ($saved[$k]['svalue'] ?? null));
}, true));

section('one-line gates (MO-3 / MO-6 / MO-10 / MO-5)');
$r05 = (string) file_get_contents($ROOT . '/assets/js/05-router.js');
$r21 = (string) file_get_contents($ROOT . '/assets/js/21-showcase.js');
$r30 = (string) file_get_contents($ROOT . '/assets/js/30-hyperos.js');
$r31 = (string) file_get_contents($ROOT . '/assets/js/31-liquid.js');
check('05-router: hashchange goes through SHGMotion.route only when it exists', str_contains($r05, "if (window.SHGMotion && window.SHGMotion.route) window.SHGMotion.route(router); else router();") && !str_contains($r05, "window.addEventListener('hashchange', router);"));
check('05-router: [data-count] counter shows the final figure when still', str_contains($r05, "if (window.SHGMotion && window.SHGMotion.still()) { el.textContent = end.toLocaleString('en-IN'); return; }"));
check('05-router: .btn ripple stops under html.shm-still', str_contains($r05, "if (document.documentElement.classList.contains('shm-still')) return;"));
check('21-showcase: reduced() includes the lite profile', str_contains($r21, "de.classList.contains('shm-lite')"));
check('30-hyperos: motionOff() includes shm-still + tkMagic one-reveal gate', str_contains($r30, "classList.contains('shm-still')") && str_contains($r30, "classList.contains('shm-t1') && document.getElementById('tkMagic')"));
check('31-liquid: still() includes shm-still + tkMagic one-reveal gate', str_contains($r31, "de.classList.contains('shm-still')") && str_contains($r31, "de.classList.contains('shm-t1') && document.getElementById('tkMagic')"));
$css = (string) file_get_contents($ROOT . '/assets/css/motion.css');
check('motion.css never hides .view.active animation behind shm-vt (removing it would replay the entry)', !preg_match('~shm-vt[^{]*\.active\s*\{[^}]*animation\s*:\s*none~', $css));
check('37-motion.js route finishes the new view entry (settle) unless the glide was skipped', str_contains($js, 'function settle()') && str_contains($js, 'vt.skipTransition(); } catch (e) {} return; }'));
check('37-motion.js returns at once when every switch is off', str_contains($js, 'if (!(V2 || LITE || T1 || H1 || CNT)) return;'));
check('37-motion.js never calls vibrate except through the coalescer', substr_count($js, 'orig.call(nav') === 2 && !preg_match('~navigator\.vibrate\(~', $js));
check('37-motion.js customer code is ES5 (no arrow / let / const / ?.)', !preg_match('~=>|\blet\s|\bconst\s|\?\.~', $js));

section('runtime in a fake browser (Node)');
$node = trim((string) @shell_exec(PHP_OS_FAMILY === 'Windows' ? 'where node 2>NUL' : 'command -v node 2>/dev/null'));
if ($node === '') {
    echo "  SKIP  node not found - runtime checks not run\n";
} else {
    $out = (string) shell_exec('node ' . escapeshellarg($ROOT . '/tests/wc1-motion-harness.js') . ' 2>&1');
    $R = json_decode($out, true);
    check('harness ran', is_array($R), is_array($R) ? '' : substr($out, 0, 300));
    if (is_array($R)) {
        check('all OFF: no SHGMotion, no class, no listener', !$R['off']['api'] && $R['off']['classes'] === [] && $R['off']['listeners'] === []);
        check('admin page without data-shm-on: figures untouched', !$R['offAdmin']['api'] && $R['offAdmin']['finals'] === ['₹1,250'] && $R['offAdmin']['frames'] === []);
        check('data-shm-on="0": nothing runs', !$R['countZero']['api'] && $R['countZero']['finals'] === ['₹1,250']);
        check('v2 + vt + API: html.shm-on, route(), seat click + burst listeners', $R['v2vt']['api'] && $R['v2vt']['route'] && $R['v2vt']['classes'] === ['shm-on'] && $R['v2vt']['listeners'] === ['animationstart', 'click']);
        check('glide: router ran once inside the view transition (html.shm-vt set while it runs)', ($R['glide']['routeRan'] ?? 0) === 1 && ($R['glide']['vtDuring'] ?? false) === true);
        check('glide: the new view own entry animation is finished (no second fade when shm-vt goes)', ($R['glide']['finishedCss'] ?? 0) === 1 && ($R['glide']['finishedOther'] ?? 1) === 0);
        check('v2 + vt without the browser API: no route (router runs as today)', $R['v2noApi']['api'] && !$R['v2noApi']['route']);
        check('lite on a low phone: shm-lite + shm-still', $R['liteLow']['classes'] === ['shm-lite', 'shm-lw', 'shm-still']);
        check('lite + reduced on a strong phone: shm-still but no shm-lite (owner: coaches keep moving)', $R['liteHighReduced']['classes'] === ['shm-lw', 'shm-still']);
        check('lite on a strong phone: nothing stopped', $R['liteHigh']['classes'] === ['shm-lw']);
        check('one tap = one buzz: a longer pattern replaces, a shorter one inside 80 ms is dropped', $R['buzz']['wrapped'] && $R['buzz']['vibAfterBurst'] === [12, [10, 34, 16]]);
        check('  vibrate(0) always passes', end($R['buzz']['vibStop']) === 0);
        check('count-up counts from 0 and ends on the exact server text', $R['countAdmin']['frames'][0] === ['₹0', '-₹0'] && $R['countAdmin']['finals'] === ['₹1,250', '-₹500'], json_encode($R['countAdmin']['frames'], JSON_UNESCAPED_UNICODE));
        check('count-up under reduced motion: final figure only, no frames', $R['countReduced']['frames'] === [] && $R['countReduced']['finals'] === ['₹1,250']);
    }
}

echo "\n" . ($FAIL === 0 ? "\033[32mALL PASSED\033[0m" : "\033[31mFAILED: $FAIL\033[0m") . " ($PASS passed)\n";
exit($FAIL === 0 ? 0 : 1);
