<?php
/**
 * tests/speed2-lang-split-test.php - speed2 (owner 1 Dec 2026): one language per phone.
 *
 *   php -c .claude/php-dev.ini tests/speed2-lang-split-test.php
 *
 * 1. AssetPipe::i18nCut - the real assets/js/04-i18n.js is cut, and anything that is not
 *    exactly the expected shape is refused (the whole file is then served);
 * 2. AssetPipe::pageLang - the server's pick mirrors the phone's (cookie, Accept-Language);
 * 3. URLs on a scratch tree - one file per page language + two packs, the page rewrite,
 *    the worker's map, the off switch, a file that cannot be cut, a changed file;
 * 4. the files made from the REAL 04-i18n.js, checked by node (when installed):
 *    tests/speed2-lang-client-check.js - same dictionaries as the whole file, and the
 *    phone's behaviour with a file that has a stub.
 *
 * No database rows are written (flags are switched through AssetPipe::$flagForTests).
 */
declare(strict_types=1);
define('SHG_CLI_TEST', true);
require_once dirname(__DIR__) . '/includes/bootstrap.php';
require_once INCLUDE_PATH . '/assetpipe.php';

$pass = 0; $fail = 0;
function check(string $name, bool $ok, string $extra = ''): void
{
    global $pass, $fail;
    if ($ok) { $pass++; echo "  PASS  $name\n"; } else { $fail++; echo "  FAIL  $name" . ($extra !== '' ? " — $extra" : '') . "\n"; }
}
$root = dirname(__DIR__);
$real = (string) file_get_contents($root . '/assets/js/04-i18n.js');

echo "-- 1. cutting 04-i18n.js --\n";
$cut = AssetPipe::i18nCut($real);
check('the real file is cut into en / hi / ne', is_array($cut) && count($cut['en']) > 300 && count($cut['hi']) > 300 && count($cut['ne']) > 300,
    is_array($cut) ? count($cut['en']) . '/' . count($cut['hi']) . '/' . count($cut['ne']) : 'null');
check('nothing is lost: the parts put together are the file', is_array($cut)
    && implode("\n", array_merge($cut['head'], ['en: {'], $cut['en'], ['},', 'hi: {'], $cut['hi'], ['},', 'ne: {'], $cut['ne'], ['}'], $cut['tail']))
       === str_replace(["\r\n", "\r"], "\n", preg_replace('/^\xEF\xBB\xBF/', '', $real)));
/* the loader's two names must be in the file (i18nCut refuses a 04-i18n.js that cannot fetch what is left out) */
$mini = "/* note */\nconst I18N = {\nen: {\n  a: 'A', b: 'B',\n},\nhi: {\n  a: 'अ',\n},\nne: {\n  a: 'आ', b: 'ब'\n}\n};\nlet LANG = 'ne';\nfunction shgLangStub(l) { return !!(window.SHG_I18N_STUB && window.SHG_I18N_STUB[l]); }\nfunction shgLangLoad(l) {}\n";
$mc = AssetPipe::i18nCut($mini);
check('a small file of the same shape is cut', is_array($mc) && $mc['hi'] === ["  a: 'अ',"] && $mc['tail'][0] === '};');
check('CRLF line ends make no difference', AssetPipe::i18nCut(str_replace("\n", "\r\n", $mini)) === $mc);
$refuse = [
    'a fourth block after ne'            => str_replace("\n}\n};", "\n},\ngu: {\n  a: 'x'\n}\n};", $mini),
    'a comment between two blocks'       => str_replace("},\nhi: {", "},\n/* hindi */\nhi: {", $mini),
    'the constant renamed'               => str_replace('const I18N = {', 'const WORDS = {', $mini),
    'a label twice'                      => $mini . "hi: {\n};\n",
    'the blocks in another order'        => "const I18N = {\nen: {\n  a: 'A',\n},\nne: {\n  a: 'आ',\n},\nhi: {\n  a: 'अ'\n}\n};\n",
    'a block that closes with }; inside' => str_replace("  a: 'अ',\n},", "  a: 'अ',\n};\n},", $mini),
    'no hi block'                        => "const I18N = {\nen: {\n  a: 'A',\n},\nne: {\n  a: 'आ'\n}\n};\n",
    'an indented label'                  => str_replace("\nhi: {", "\n  hi: {", $mini),
    'a fourth block between hi and ne'   => str_replace("},\nne: {", "},\ngu: {\n  a: 'x'\n},\nne: {", $mini),
    'a file without the loader (a rollback, a merge that dropped it)' => str_replace(['function shgLangLoad(l) {}', 'SHG_I18N_STUB'], ['', 'X'], $mini),
];
$notRefused = [];
foreach ($refuse as $what => $text) {
    if (AssetPipe::i18nCut($text) !== null) { $notRefused[] = $what; }
}
check(count($refuse) . ' other shapes are refused (the whole file is served)', $notRefused === [], implode(', ', $notRefused));
$v = AssetPipe::i18nVariant($mc, 'ne');
check('the Nepali page file: hi is empty, the marker names it, en and ne are whole',
    str_contains($v, "hi: {\n},") && str_contains($v, "};\nwindow.SHG_I18N_STUB={hi:1};\nlet LANG") && str_contains($v, "a: 'A', b: 'B',") && str_contains($v, "a: 'आ', b: 'ब'") && !str_contains($v, 'अ'), $v);
check('the English page file leaves hi and ne empty', str_contains(AssetPipe::i18nVariant($mc, 'en'), 'window.SHG_I18N_STUB={hi:1,ne:1};') && !str_contains(AssetPipe::i18nVariant($mc, 'en'), 'आ'));
/* The text these three write is part of what phones cache for a year under one name: a change
   to it needs AssetPipe::I18N_VER bumped (the name changes, old copies are left behind). */
check('the generator writes what version ' . AssetPipe::I18N_VER . ' wrote (changed on purpose? bump AssetPipe::I18N_VER and this pin)',
    AssetPipe::I18N_VER . ':' . md5(AssetPipe::i18nVariant($mc, 'ne') . "\0" . AssetPipe::i18nVariant($mc, 'en') . "\0" . AssetPipe::i18nPack($mc['hi'], 'hi')) === 's1:4da953898f562db3c2937ca1ea3f514c',
    md5(AssetPipe::i18nVariant($mc, 'ne') . "\0" . AssetPipe::i18nVariant($mc, 'en') . "\0" . AssetPipe::i18nPack($mc['hi'], 'hi')));
$noteCut = AssetPipe::i18nCut(str_replace("  a: 'अ',\n},", "  a: 'अ', // a note at the end of the block\n},", $mini));
check('a block whose last line ends in a // note still gives a pack that closes on a line of its own',
    is_array($noteCut) && str_contains(AssetPipe::i18nPack($noteCut['hi'], 'hi'), "// a note at the end of the block\n};\n"));
$pk = AssetPipe::i18nPack($mc['hi'], 'hi');
check('the hi pack: its words, never over a key that is already there, clears the marker',
    str_contains($pk, "var P = {\n  a: 'अ',\n};") && str_contains($pk, '!has.call(d, k)') && str_contains($pk, 'delete window.SHG_I18N_STUB.hi') && str_contains($pk, "typeof I18N === 'undefined'"));

echo "-- 2. the page's language --\n";
$lang = static function (?string $cookie, ?string $accept): string {
    $c0 = $_COOKIE; $s0 = $_SERVER['HTTP_ACCEPT_LANGUAGE'] ?? null;
    unset($_COOKIE['shg_lang'], $_SERVER['HTTP_ACCEPT_LANGUAGE']);
    if ($cookie !== null) { $_COOKIE['shg_lang'] = $cookie; }
    if ($accept !== null) { $_SERVER['HTTP_ACCEPT_LANGUAGE'] = $accept; }
    $l = AssetPipe::pageLang();
    $_COOKIE = $c0;
    if ($s0 === null) { unset($_SERVER['HTTP_ACCEPT_LANGUAGE']); } else { $_SERVER['HTTP_ACCEPT_LANGUAGE'] = $s0; }
    return $l;
};
check('nothing known: Nepali', $lang(null, null) === 'ne' && $lang(null, '') === 'ne' && $lang(null, 'en-IN,en;q=0.9,gu;q=0.8') === 'ne');
check('the cookie wins: hi / en / ne', $lang('hi', 'ne-NP') === 'hi' && $lang('en', 'hi-IN') === 'en' && $lang('ne', 'hi-IN') === 'ne' && $lang('HI', null) === 'hi');
check('Gujarati gets the English file', $lang('gu', 'hi-IN') === 'en');
check('a cookie that is not a language is ignored', $lang('xx', 'hi-IN,hi;q=0.9') === 'hi' && $lang('<script>', null) === 'ne' && $lang('', 'ne') === 'ne');
check('a Hindi phone: hi; a Nepali phone: ne', $lang(null, 'hi-IN,hi;q=0.9,en;q=0.8') === 'hi' && $lang(null, 'ne-NP,ne;q=0.9,en;q=0.8') === 'ne');
check('the first of the two in the phone\'s order (as navigator.languages)', $lang(null, 'en-IN,hi;q=0.9,ne;q=0.8') === 'hi' && $lang(null, 'en-IN,ne;q=0.9,hi;q=0.8') === 'ne' && $lang(null, 'ne;q=0.5, hi;q=0.9') === 'hi');
check('q=0 means "not this one"; a huge header is cut, never an error', $lang(null, 'hi;q=0, ne;q=0.3') === 'ne' && $lang(null, str_repeat('xx-XX;q=0.1,', 400) . 'hi') === 'ne');

echo "-- 3. URLs on a scratch tree --\n";
$T = sys_get_temp_dir() . '/shg-speed2-tree-' . getmypid();
foreach (['/assets/js', '/assets/css', '/assets/nav'] as $d) { @mkdir($T . $d, 0777, true); }
file_put_contents($T . '/assets/js/04-i18n.js', $mini);
file_put_contents($T . '/assets/js/05-router.js', "/* note */\n  var router = 1;\n");
file_put_contents($T . '/assets/js/16-lazy.js', "// lazy\nvar lazy = 1;\n");
file_put_contents($T . '/assets/nav/own-style.js', "// style\nvar own = 1;\n");
file_put_contents($T . '/sw.js', "var PRECACHE = [\n  '/assets/js/04-i18n.js?v=' + ASSET_VER,\n  '/assets/js/05-router.js?v=' + ASSET_VER\n];\n");
AssetPipe::$flagForTests = ['asset_pipe_on' => true, 'asset_min_on' => true, 'asset_lang_split_on' => true];
AssetPipe::useRoot($T);
$uNe = AssetPipe::i18nUrl('ne');
check('the Nepali page file has its own content-named URL', preg_match('~^/assets/m/([0-9a-f]{10})-04-i18n\.ne\.js\?v=\1$~', $uNe, $hm) === 1, $uNe);
$h = $hm[1] ?? '';
$disk = static fn(string $u): string => (string) @file_get_contents($T . strtok($u, '?'));
check('…on disk, comment-free, with the marker, without the Hindi words', str_contains($disk($uNe), 'window.SHG_I18N_STUB={hi:1};') && !str_contains($disk($uNe), 'अ') && !str_contains($disk($uNe), '/* note */'));
check('hi and en have theirs, same content name', AssetPipe::i18nUrl('hi') === "/assets/m/$h-04-i18n.hi.js?v=$h" && AssetPipe::i18nUrl('en') === "/assets/m/$h-04-i18n.en.js?v=$h" && str_contains($disk(AssetPipe::i18nUrl('en')), '{hi:1,ne:1}'));
check('a language without a file of its own gets none (gu is asked as en by pageLang)', AssetPipe::i18nUrl('gu') === '' && AssetPipe::i18nUrl('') === '' && AssetPipe::i18nUrl('../x') === '');
$packs = AssetPipe::i18nPackUrls();
check('both packs exist and are named for the phone', $packs === ['/assets/js/04-i18n.pack-hi.js' => "/assets/m/$h-04-i18n.pack-hi.js?v=$h", '/assets/js/04-i18n.pack-ne.js' => "/assets/m/$h-04-i18n.pack-ne.js?v=$h"]
    && str_contains($disk($packs['/assets/js/04-i18n.pack-hi.js']), "a: 'अ',"), json_encode($packs));
$page = '<html><head><script defer src="/assets/js/04-i18n.js?v=20261202e"></script><script defer src="/assets/js/05-router.js?v=20261202e"></script></head><body></body></html>';
$out = AssetPipe::rewriteHtml($page, 'hi');
check('the page for a Hindi phone loads the Hindi file', str_contains($out, 'src="/assets/m/' . $h . '-04-i18n.hi.js?v=' . $h . '"') && !str_contains($out, '04-i18n.js?v='));
check('…and knows where the packs are', str_contains($out, '"/assets/js/04-i18n.pack-ne.js":"/assets/m/' . $h . '-04-i18n.pack-ne.js?v=' . $h . '"') && str_contains($out, '"/assets/js/04-i18n.pack-hi.js"'));
check('…other scripts as before', preg_match('~src="/assets/m/[0-9a-f]{10}-05-router\.js\?v=~', $out) === 1);
$_COOKIE['shg_lang'] = 'en';
$out2 = AssetPipe::rewriteHtml($page);
unset($_COOKIE['shg_lang']);
check('with no language given the request decides (cookie en -> the English file)', str_contains($out2, "$h-04-i18n.en.js"));
$map = AssetPipe::precacheMap('hi');
check("the worker's map names the same file as the page", ($map['/assets/js/04-i18n.js'] ?? '') === "/assets/m/$h-04-i18n.hi.js?v=$h" && isset($map['/assets/js/05-router.js']), json_encode($map));
AssetPipe::flush();
/* one of the five files is lost (a clean-up, a disk fault): asked again, it is made again - never a page file without its packs */
@unlink($T . strtok($packs['/assets/js/04-i18n.pack-hi.js'], '?'));
AssetPipe::useRoot($T);
check('a lost pack is made again before the page file is handed out', AssetPipe::i18nUrl('ne') === $uNe && is_file($T . strtok($packs['/assets/js/04-i18n.pack-hi.js'], '?')));
AssetPipe::flush();
/* another request holds the build lock and a pack is missing: the whole file, and no pack addresses */
@unlink($T . strtok($packs['/assets/js/04-i18n.pack-ne.js'], '?'));
$held = fopen($T . '/assets/m/.lock', 'c');
$gotLock = is_resource($held) && flock($held, LOCK_EX | LOCK_NB);
AssetPipe::useRoot($T);
$busy = AssetPipe::rewriteHtml($page, 'ne');
check('while another request is building: the whole 04-i18n.js and no pack addresses (never a stub nobody can fill)',
    $gotLock && !str_contains($busy, '04-i18n.ne.js') && !str_contains($busy, 'pack-') && preg_match('~04-i18n\.js\?v=[0-9a-f]{10}~', $busy) === 1, $busy);
AssetPipe::flush();
if (is_resource($held)) { flock($held, LOCK_UN); fclose($held); }
AssetPipe::useRoot($T);
check('…and the next request makes the missing pack and splits again', AssetPipe::i18nUrl('ne') === $uNe && AssetPipe::i18nPackUrls() === $packs);
AssetPipe::flush();
/* the switch */
AssetPipe::$flagForTests['asset_lang_split_on'] = false;
AssetPipe::useRoot($T);
$off = AssetPipe::rewriteHtml($page, 'hi');
check('switch off: the whole file, and no pack addresses', preg_match('~src="/assets/m/[0-9a-f]{10}-04-i18n\.js\?v=~', $off) === 1 && !str_contains($off, 'pack-hi') && AssetPipe::i18nUrl('hi') === '');
check('…the worker too', preg_match('~-04-i18n\.js\?v=~', AssetPipe::precacheMap('hi')['/assets/js/04-i18n.js'] ?? '') === 1);
AssetPipe::flush();
AssetPipe::$flagForTests['asset_lang_split_on'] = true;
/* a deploy changes the file */
clearstatcache();
file_put_contents($T . '/assets/js/04-i18n.js', str_replace("b: 'ब'", "b: 'ब', c: 'स'", $mini));
touch($T . '/assets/js/04-i18n.js', time() + 5);
clearstatcache();
AssetPipe::useRoot($T);
$uNe2 = AssetPipe::i18nUrl('ne');
check('a changed 04-i18n.js gets new files', $uNe2 !== $uNe && preg_match('~-04-i18n\.ne\.js~', $uNe2) === 1 && str_contains($disk($uNe2), "c: 'स'"), $uNe2);
check('…the old ones stay on disk for a page loaded before the deploy', is_file($T . strtok($uNe, '?')));
AssetPipe::flush();
/* a file that cannot be cut */
clearstatcache();
file_put_contents($T . '/assets/js/04-i18n.js', str_replace("},\nhi: {", "},\n/* hindi */\nhi: {", $mini));
touch($T . '/assets/js/04-i18n.js', time() + 10);
clearstatcache();
AssetPipe::useRoot($T);
$bad = AssetPipe::rewriteHtml($page, 'ne');
check('a file of another shape: the whole file is sent, nothing is broken', AssetPipe::i18nUrl('ne') === '' && preg_match('~src="/assets/m/[0-9a-f]{10}-04-i18n\.js\?v=~', $bad) === 1 && !str_contains($bad, 'pack-'), $bad);
AssetPipe::flush();
AssetPipe::useRoot($T);
$stateFile = rtrim(sys_get_temp_dir(), '/\\') . '/shg-assetpipe-' . AssetPipe::PIPE_VER . '-' . md5($T) . '.json';
$st = json_decode((string) @file_get_contents($stateFile), true);
check('…and that is remembered (the 374 KB source is not read again on every page)', ($st['/assets/js/04-i18n.js']['sp'] ?? null) === AssetPipe::I18N_VER . ':0' && AssetPipe::i18nUrl('hi') === '', json_encode($st['/assets/js/04-i18n.js'] ?? null));
AssetPipe::flush();
AssetPipe::useRoot(null);
AssetPipe::$flagForTests = [];
$rm = static function (string $d) use (&$rm): void {
    foreach ((array) @scandir($d) as $f) {
        if ($f === '.' || $f === '..') { continue; }
        is_dir("$d/$f") ? $rm("$d/$f") : @unlink("$d/$f");
    }
    @rmdir($d);
};
@unlink($stateFile);
$rm($T);

echo "-- 4. the real files, on the phone --\n";
$src = (string) file_get_contents($root . '/assets/js/04-i18n.js');
check('04-i18n.js has the phone side (stub test, loader, cookie, late pass, last-tap-wins, cookie said again when the page is left)',
    str_contains($src, 'function shgLangStub(l)') && str_contains($src, 'function shgLangLoad(l)') && str_contains($src, "'shg_lang=' + LANG")
    && str_contains($src, 'function shgLangLate()') && str_contains($src, '_shgLangWant !== l') && str_contains($src, "window.addEventListener('pagehide', shgLangCookie)"));
$ob = (string) file_get_contents($root . '/assets/js/25-onboard.js');
check('the welcome sheet fetches the other languages when it opens, and draws itself again when one arrives late',
    str_contains($ob, "Object.keys(window.SHG_I18N_STUB).forEach(function (l) { shgLangLoad(l)") && str_contains($ob, "addEventListener('shg:lang-ready'"));
/* A redraw that is timed from the TAP on a language button (setTimeout after the click) runs before the
   language has changed when its words must be fetched first - such code must also listen for
   'shg:lang-ready' (sent by 04-i18n.js when the switch has happened). Code that watches <html lang>
   (MutationObserver) needs nothing. */
$tapTimed = [];
foreach (array_merge((array) glob($root . '/assets/js/*.js'), [$root . '/app.template.html']) as $f) {
    if (basename((string) $f) === '04-i18n.js') { continue; }
    $code = (string) file_get_contents((string) $f);
    if (preg_match('~closest\(\s*[\'"][^\'"]*(?:\.lang-btn|\[data-lang\])~', $code) === 1 && !str_contains($code, 'shg:lang-ready')) {
        $tapTimed[] = basename((string) $f);
    }
}
check('every redraw timed from a tap on a language button also follows a late switch (shg:lang-ready)', $tapTimed === [], implode(', ', $tapTimed));
check('…the customer home (42-cphome.js, inline until sp3) and the vibration pill do',
    str_contains((string) file_get_contents($root . '/assets/js/42-cphome.js'), "window.addEventListener('shg:lang-ready', function () { try { redrawWords(); }")
    && str_contains((string) file_get_contents($root . '/assets/js/31-liquid.js'), "window.addEventListener('shg:lang-ready', function () { try { paintPill(b); }"));
check('the map endpoint lets go of the session at once, and a staff session that must change its password may ask for it',
    str_contains((string) file_get_contents($root . '/api/asset-map.php'), 'session_write_close();')
    && str_contains((string) file_get_contents($root . '/includes/bootstrap.php'), "'wa-verify.php', 'asset-map.php']"));
check('the page keeps the language cookie for a year from the server side, and the anonymous page says no-store itself',
    str_contains((string) file_get_contents($root . '/index.php'), 'AssetPipe::refreshLangCookie();')
    && str_contains((string) file_get_contents($root . '/index.php'), "header('Cache-Control: no-store, no-cache, must-revalidate');"));
check('the worker asks for its map with the cookies, and counts the language files as one family',
    str_contains((string) file_get_contents($root . '/sw.js'), "fetch('/api/asset-map.php', { cache: 'no-store', credentials: 'same-origin'")
    && str_contains((string) file_get_contents($root . '/sw.js'), '04-i18n\.(?:en|hi|ne|pack-hi|pack-ne)\.js'));
$node = trim((string) @shell_exec((PHP_OS_FAMILY === 'Windows' ? 'where node 2>NUL' : 'command -v node 2>/dev/null')));
$node = $node !== '' ? (string) strtok($node, "\r\n") : '';
if ($node === '' || !is_array($cut)) {
    check('node is not installed (or the cut failed): the phone-side check is skipped', is_array($cut));
} else {
    $dir = sys_get_temp_dir() . '/shg-speed2-files-' . getmypid();
    @mkdir($dir, 0777, true);
    $files = ['full.js' => AssetPipe::minifyJs($real)];
    foreach (['ne', 'hi', 'en'] as $l) { $files["variant-$l.js"] = AssetPipe::minifyJs(AssetPipe::i18nVariant($cut, $l)); }
    foreach (['hi', 'ne'] as $l) { $files["pack-$l.js"] = AssetPipe::minifyJs(AssetPipe::i18nPack($cut[$l], $l)); }
    $made = true;
    foreach ($files as $name => $text) { $made = $made && is_string($text) && file_put_contents($dir . '/' . $name, $text) !== false; }
    check('the six files are made from the real 04-i18n.js (comment-free copies)', $made);
    $outLines = []; $code = 1;
    exec('"' . $node . '" ' . escapeshellarg(__DIR__ . '/speed2-lang-client-check.js') . ' ' . escapeshellarg($dir) . ' 2>&1', $outLines, $code);
    $last = '';
    foreach ($outLines as $ln) { if (preg_match('/(\d+) passed, (\d+) failed/', $ln)) { $last = trim($ln); } }
    foreach ($outLines as $ln) { if (str_contains($ln, 'FAIL')) { echo '      ' . trim($ln) . "\n"; } }
    check('node tests/speed2-lang-client-check.js: ' . ($last !== '' ? $last : 'no result'), $code === 0 && $last !== '' && preg_match('/ 0 failed/', $last) === 1, implode(' | ', array_slice($outLines, -3)));
    foreach (array_keys($files) as $name) { @unlink($dir . '/' . $name); }
    @rmdir($dir);
}

echo "\n  $pass passed, $fail failed\n";
exit($fail > 0 ? 1 : 0);
