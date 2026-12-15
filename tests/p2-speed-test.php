<?php
/** tests/p2-speed-test.php - Phase 2 speed rules that are easy to undo by accident (p2, 15 Dec 2026). */
declare(strict_types=1);
if (PHP_SAPI !== 'cli') { http_response_code(403); exit('CLI only.'); }
$ROOT = dirname(__DIR__);
define('SHG_APP', true);
require_once $ROOT . '/includes/bootstrap.php';
require_once INCLUDE_PATH . '/imgsmall.php';
$pass = 0; $fail = 0;
function check(string $l, bool $ok, string $x = ''): void { global $pass, $fail; if ($ok) { $pass++; echo "  PASS  $l\n"; } else { $fail++; echo "  FAIL  $l" . ($x !== '' ? " - $x" : '') . "\n"; } }
$rd = static fn(string $f): string => (string) file_get_contents($ROOT . '/' . $f);
$code = static fn(string $s): string => (string) preg_replace('#/\*.*?\*/#s', '', $s);

/* 1. body:has() is re-checked by the browser on every page change */
preg_match_all('#/assets/css/([a-z0-9-]+\.css)#', $rd('app.template.html'), $m);
$bad = [];
foreach (array_unique($m[1]) as $f) { if (preg_match('/(?:body|html|:root)[^{},]*:has\(/', $code($rd('assets/css/' . $f)))) { $bad[] = $f; } }
check('no body:has() / html:has() in any home stylesheet', $bad === [] && count($m[1]) > 10, implode(', ', $bad));
preg_match_all('/body\.(ov-[a-z]+)/', $rd('assets/css/depth.css'), $m);
$router = $rd('assets/js/05-router.js');
$miss = array_filter(array_unique($m[1]), static fn(string $c): bool => !str_contains($router, "'" . $c . "'"));
check('each body.ov-* class used in depth.css is set in 05-router.js', $miss === [] && count(array_unique($m[1])) === 6, implode(', ', $miss));
check('showView() still marks the booking flow (in-flow hides the bar)', str_contains($router, "classList.toggle('in-flow', name === 'results' || name === 'seats' || name === 'checkout')")
    && str_contains($rd('assets/css/app.css'), 'body.in-flow .bottom-nav{display:none}'));

/* 2. the reveal effects ask the observer, never the layout, while the page loads */
$sfx = $code($rd('assets/js/29-scrollfx.js'));
$tag = substr($sfx, (int) strpos($sfx, 'function tag()'), (int) strpos($sfx, 'var mo =') - (int) strpos($sfx, 'function tag()'));
check('29-scrollfx tag() reads no position', $tag !== '' && !preg_match('/getBoundingClientRect|offset(Top|Height|Width)|innerHeight/', $tag));
check('21-showcase / 24-homeinfo arm their blocks from the observer', !str_contains($rd('assets/js/21-showcase.js'), 'onScreen(') && str_contains($rd('assets/js/24-homeinfo.js'), 'secs.forEach(function (s) { io.observe(s); });'));

$lq = $code($rd('assets/css/liquid.css'));
check('the four-part home skips its off-screen cards (content-visibility), shadows kept', (bool) preg_match('/html\.cp1 #view-home > :is\(#cpOffices,#cpAgents,#cpGuide,#cpLuggage,#homeLive\)\{content-visibility:auto;[^}]*overflow-clip-margin:40px/', $lq));
check('... never the booking card', !preg_match('/#(quick-ticket|otCard|sjCust|search-anchor)[^{}]*\{[^}]*content-visibility:(auto|hidden)/', $lq));

/* 3. small photo copies */
$dir = $ROOT . '/uploads/locations'; @mkdir($dir, 0755, true);
$nm = 'p2test-' . bin2hex(random_bytes(4)); $src = "$dir/$nm.jpg"; $small = "$dir/s/$nm-w160.webp";
$clean = static function () use ($dir, $nm): void { foreach (array_merge(glob("$dir/$nm*") ?: [], glob("$dir/s/$nm*") ?: []) as $f) { @unlink($f); } };
register_shutdown_function($clean);
$im = imagecreatetruecolor(1200, 900);
for ($i = 0; $i < 4000; $i++) { imagefilledrectangle($im, $x = random_int(0, 1190), $y = random_int(0, 890), $x + 12, $y + 12, random_int(0, 0xFFFFFF)); }
imagejpeg($im, $src, 88); $md = md5_file($src);
$u = ImgSmall::path("/uploads/locations/$nm.jpg", 160);
check('a big photo gets a small WebP copy', $u === "/uploads/locations/s/$nm-w160.webp" && is_file($small) && (getimagesize($small)[0] ?? 0) === 160 && (getimagesize($small)[1] ?? 0) === 120, $u);
check('... much smaller, the original untouched', filesize($small) * 10 < filesize($src) && md5_file($src) === $md, filesize($small) . ' / ' . filesize($src));
$t = filemtime($small); check('... made once', ImgSmall::path("/uploads/locations/$nm.jpg", 160) === $u && filemtime($small) === $t);
touch($src, time() + 60); clearstatcache(); ImgSmall::path("/uploads/locations/$nm.jpg", 160); clearstatcache();
check('... no leftover temp files', (glob("$dir/s/$nm*.tmp") ?: []) === []);
foreach (['', '/assets/img/ceo.jpg', 'https://x.test/uploads/locations/a.jpg', '/uploads/../config/config.jpg', '/uploads/locations/none-here.jpg'] as $v) {
    check('left alone: "' . $v . '"', ImgSmall::path($v, 160) === $v);
}
$tiny = imagecreatetruecolor(100, 80); imagejpeg($tiny, "$dir/$nm-tiny.jpg");
for ($i = 0; $i < 5; $i++) { $tu = ImgSmall::path("/uploads/locations/$nm-tiny.jpg", 160); }
check('a photo already small is used as it is, and does not use up the budget', $tu === "/uploads/locations/$nm-tiny.jpg"
    && (new ReflectionProperty(ImgSmall::class, 'made'))->getValue() === 2, (string) (new ReflectionProperty(ImgSmall::class, 'made'))->getValue());
copy($src, "$dir/$nm-third.jpg");
check('the third copy in one request waits (the original is shown)', ImgSmall::path("/uploads/locations/$nm-third.jpg", 160) === "/uploads/locations/$nm-third.jpg");
file_put_contents("$dir/$nm-broken.jpg", 'not an image');
check('a broken file keeps its own path', ImgSmall::path("/uploads/locations/$nm-broken.jpg", 160) === "/uploads/locations/$nm-broken.jpg");
check('rows(): only the photo key changes', ImgSmall::rows([['photo' => '', 'name' => 'A']], 'photo', 160) === [['photo' => '', 'name' => 'A']]);
echo "\n  p2-speed: $pass passed, $fail failed\n";
exit($fail === 0 ? 0 : 1);
