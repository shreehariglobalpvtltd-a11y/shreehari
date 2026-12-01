<?php
/**
 * tests/speed1-assetpipe-test.php - speed1 (owner 1 Dec 2026): includes/assetpipe.php.
 *
 *   php -c .claude/php-dev.ini tests/speed1-assetpipe-test.php
 *
 * 1. the comment-free copies: what may go, what must stay byte for byte, when a file is refused;
 * 2. EVERY script / stylesheet of the app goes through the copier (with node installed the copy is
 *    also parsed - a syntax error here means the copier lost its place: fix the copier, or add the
 *    file to AssetPipe::LEAVE);
 * 3. the URL rules on a scratch tree: content names, an unchanged file keeps its URL, a changed one
 *    gets a new one, the staff desk script keeps its stamp, the off switch, the page rewrite.
 *
 * No database rows are written (the settings switches are read with their defaults).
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

echo "-- 1. the JS copier --\n";
$js = <<<'JS'
/* a note
   over two lines */
  // a comment line
var a = 1;   // stays: a comment after code is not touched

    function f() {
        /* inner note */ return a / 2;
    }
var s = '// not a comment', u = "http://x/*y*/";
var re = /['"`\/]+/g, d = a / 2 / 3;
var t = `line one
    // inside a template: kept
      indented ${ a +
        1 } text /* kept */
`;
if (re.test(s)) /* mid-line note */ f();
JS;
$min = AssetPipe::minifyJs($js);
check('a copy is made', is_string($min));
$min = (string) $min;
check('comment lines and blank lines are gone', !str_contains($min, 'a note') && !str_contains($min, 'a comment line') && !str_contains($min, "\n\n"));
check('indentation of code is gone', str_contains($min, "\nfunction f() {\nreturn a / 2;\n}\n"));
check('a comment after code stays', str_contains($min, 'var a = 1;   // stays'));
check('strings that look like comments stay', str_contains($min, "'// not a comment'") && str_contains($min, '"http://x/*y*/"'));
check('a regex with quotes and a backtick does not open a string', str_contains($min, 'var re = /[\'"`\\/]+/g, d = a / 2 / 3;'));
check('template text is byte for byte (comment-looking line, indentation)', str_contains($min, "`line one\n    // inside a template: kept\n      indented \${ a +\n        1 } text /* kept */\n`;"));
check('a mid-line block comment stays', str_contains($min, 'if (re.test(s)) /* mid-line note */ f();'));
check('never two lines joined: same number of code lines', substr_count($min, "\n") === 12, (string) substr_count($min, "\n"));
check('CRLF input gives the same copy', AssetPipe::minifyJs(str_replace("\n", "\r\n", $js)) === $min);
check('an unterminated template is refused', AssetPipe::minifyJs("var x = `abc\nvar y = 1;\n") === null);
check('an unterminated block comment is refused', AssetPipe::minifyJs("var x = 1;\n/* never closed\nvar y = 2;\n") === null);
check('a string continued over a line keeps its second line', str_contains((string) AssetPipe::minifyJs("var x = 'a \\\n     b';\n"), "'a \\\n     b'"));
check('code after a line-opening comment survives', AssetPipe::minifyJs("  /* n */ var z = 1;\n") === "var z = 1;\n");

echo "-- 2. the CSS copier --\n";
$css = "/* head */\n.a { color: red; }   /* tail */\n\n  .b::after { content: \"/* not a comment */\"; background: url(data:image/svg+xml,%3Csvg xmlns='http://www.w3.org/2000/svg'/%3E); }\n.c{margin:0/**/auto}\n";
$cm = (string) AssetPipe::minifyCss($css);
check('comments, blank lines and edge whitespace are gone', $cm === ".a { color: red; }\n.b::after { content: \"/* not a comment */\"; background: url(data:image/svg+xml,%3Csvg xmlns='http://www.w3.org/2000/svg'/%3E); }\n.c{margin:0 auto}\n", $cm);
check('an unterminated comment is refused', AssetPipe::minifyCss(".a{}\n/* open\n.b{}\n") === null);

echo "-- 3. every app script and stylesheet --\n";
$root  = dirname(__DIR__);
$node  = trim((string) @shell_exec((PHP_OS_FAMILY === 'Windows' ? 'where node 2>NUL' : 'command -v node 2>/dev/null')));
$node  = $node !== '' ? strtok($node, "\r\n") : '';
$tmp   = sys_get_temp_dir() . '/shg-speed1-test-' . getmypid();
@mkdir($tmp, 0777, true);
$bad = []; $refused = []; $raw = 0; $small = 0; $n = 0;
foreach (['assets/js/*.js', 'assets/css/*.css', 'assets/nav/*.js'] as $g) {
    foreach ((array) glob($root . '/' . $g) as $f) {
        $src = (string) file_get_contents($f);
        $isCss = str_ends_with($f, '.css');
        $out = $isCss ? AssetPipe::minifyCss($src) : AssetPipe::minifyJs($src);
        $n++;
        if ($out === null) { $refused[] = basename($f); continue; }
        $raw += strlen($src); $small += strlen($out);
        /* every line of the copy is a line of the source without the whitespace around it (JS: without the indentation) */
        if (!$isCss && $node !== '') {
            $p = $tmp . '/' . basename($f);
            file_put_contents($p, $out);
            $res = []; $code = 0;
            exec('"' . $node . '" --check ' . escapeshellarg($p) . ' 2>&1', $res, $code);
            if ($code !== 0) { $bad[] = basename($f) . ': ' . substr(implode(' ', $res), 0, 160); }
            @unlink($p);
        }
    }
}
@rmdir($tmp);
check("$n files copied, none refused", $refused === [], implode(', ', $refused));
check($node !== '' ? 'every script copy parses (node --check)' : 'node is not installed: the parse check is skipped', $bad === [], implode(' | ', $bad));
check('the copies are at least 15% smaller', $raw > 0 && $small < 0.85 * $raw, "$raw -> $small");

echo "-- 3b. scripts that read their own URL --\n";
$tpl = (string) file_get_contents($root . '/app.template.html');
preg_match_all('~<script defer src="(/assets/js/[^"?]+)[?]v=~', $tpl, $mm);
$handled = ['/assets/js/13-admin-routes.js'];   // shgLazyLoad reads window.SHG_ASSET_URLS first
$loose = [];
foreach (array_unique($mm[1]) as $p) {
    $srcJs = (string) @file_get_contents($root . $p);
    if ((str_contains($srcJs, 'currentScript') || str_contains($srcJs, 'script[src*=')) && !in_array($p, AssetPipe::LEAVE, true) && !in_array($p, $handled, true)) {
        $loose[] = $p;
    }
}
check(count($mm[1]) . ' page scripts: one that reads its own <script src> keeps its stamp (AssetPipe::LEAVE) or reads SHG_ASSET_URLS', count($mm[1]) > 20 && $loose === [], implode(', ', $loose));
check('the journey strip and the staff desk keep their stamp', in_array('/assets/js/18-journey.js', AssetPipe::LEAVE, true) && in_array('/assets/js/14-counter.js', AssetPipe::LEAVE, true));
check('the two lazy loaders ask the page for the content name first',
    str_contains((string) file_get_contents($root . '/assets/js/13-admin-routes.js'), "window.SHG_ASSET_URLS['/assets/js/16-lazy.js']")
    && str_contains((string) file_get_contents($root . '/assets/js/16-lazy.js'), "window.SHG_ASSET_URLS['/assets/nav/own-style.js']"));
check('index.php sends the page through the pipe, and only when the class file is there',
    str_contains((string) file_get_contents($root . '/index.php'), "if (is_file(INCLUDE_PATH . '/assetpipe.php'))") && str_contains((string) file_get_contents($root . '/index.php'), 'AssetPipe::rewriteHtml($html)'));

echo "-- 4. URLs on a scratch tree --\n";
$T = sys_get_temp_dir() . '/shg-speed1-tree-' . getmypid();
foreach (['/assets/js', '/assets/css', '/assets/nav', '/assets/img'] as $d) { @mkdir($T . $d, 0777, true); }
file_put_contents($T . '/assets/js/05-router.js', "/* note */\n  var router = 1;\n");
file_put_contents($T . '/assets/js/14-counter.js', "/* note */\n  var counter = 1;\n");
file_put_contents($T . '/assets/js/16-lazy.js', "// lazy\nvar lazy = 1;\n");
file_put_contents($T . '/assets/nav/own-style.js', "// style\nvar own = 1;\n");
file_put_contents($T . '/assets/css/app.css', "/* c */\n.a { color: red; }\n");
file_put_contents($T . '/assets/js/tiny.js', "var t=1;\n");
file_put_contents($T . '/assets/img/logo.png', 'PNG');
file_put_contents($T . '/sw.js', "var PRECACHE = [\n  '/assets/css/app.css?v=' + ASSET_VER,\n  '/assets/js/05-router.js?v=' + ASSET_VER,\n  '/assets/js/14-counter.js?v=' + ASSET_VER,\n  '/assets/img/logo.png?v=' + ASSET_VER\n];\n");
AssetPipe::useRoot($T);
$u1 = AssetPipe::url('/assets/js/05-router.js');
check('a script gets a content-named copy', preg_match('~^/assets/m/([0-9a-f]{10})-05-router\.js\?v=\1$~', $u1) === 1, $u1);
check('the copy is on disk, without the note', is_file($T . strtok($u1, '?')) && file_get_contents($T . strtok($u1, '?')) === "var router = 1;\n");
check('a stylesheet too', preg_match('~^/assets/m/[0-9a-f]{10}-app\.css\?v=~', AssetPipe::url('/assets/css/app.css')) === 1);
check('nothing to remove: the file itself, named by content', preg_match('~^/assets/js/tiny\.js\?v=[0-9a-f]{10}$~', AssetPipe::url('/assets/js/tiny.js')) === 1, AssetPipe::url('/assets/js/tiny.js'));
check('the staff desk script keeps its stamp (it reads its own ?v=)', AssetPipe::url('/assets/js/14-counter.js') === '');
check('a missing file / a path outside assets is left alone', AssetPipe::url('/assets/js/nope.js') === '' && AssetPipe::url('/assets/../config/config.php') === '' && AssetPipe::url('/index.php') === '');
AssetPipe::flush();
AssetPipe::useRoot($T);   // a new request
check('the same content keeps its URL on the next request', AssetPipe::url('/assets/js/05-router.js') === $u1);
$page = '<html><head><link rel="stylesheet" href="/assets/css/app.css?v=20261202a"><script defer src="/assets/js/05-router.js?v=20261202a"></script>'
      . '<script defer src="/assets/js/14-counter.js?v=20261202a"></script><img src="/assets/img/logo.png?v=20261202a"><script defer src="/assets/js/gone.js?v=20261202a"></script></head><body></body></html>';
$out = AssetPipe::rewriteHtml($page);
check('the page: script and stylesheet are content-named', str_contains($out, 'src="' . $u1 . '"') && preg_match('~href="/assets/m/[0-9a-f]{10}-app\.css\?v=~', $out) === 1);
check('the page: desk script, picture and a missing file keep their stamp', str_contains($out, '/assets/js/14-counter.js?v=20261202a') && str_contains($out, '/assets/img/logo.png?v=20261202a') && str_contains($out, '/assets/js/gone.js?v=20261202a'));
check('the page: the lazy loaders get their map', preg_match('~<script>window\.SHG_ASSET_URLS=\{"/assets/js/16-lazy\.js":"/assets/m/[0-9a-f]{10}-16-lazy\.js\?v=[0-9a-f]{10}","/assets/nav/own-style\.js":"/assets/m/[0-9a-f]{10}-own-style\.js\?v=[0-9a-f]{10}"\};</script>\s*</head>~', $out) === 1);
$map = AssetPipe::precacheMap();
check("the worker's map: sw.js scripts and stylesheets only, desk script and picture absent", array_keys($map) === ['/assets/css/app.css', '/assets/js/05-router.js'] && $map['/assets/js/05-router.js'] === $u1, json_encode($map));
/* a deploy changes ONE file */
clearstatcache();
file_put_contents($T . '/assets/js/05-router.js', "/* note */\n  var router = 2;\n");
touch($T . '/assets/js/05-router.js', time() + 5);
clearstatcache();
$css1 = AssetPipe::url('/assets/css/app.css');
AssetPipe::flush();
AssetPipe::useRoot($T);
$u2 = AssetPipe::url('/assets/js/05-router.js');
check('a changed file gets a new URL', $u2 !== $u1 && preg_match('~^/assets/m/[0-9a-f]{10}-05-router\.js~', $u2) === 1, $u2);
check('the old copy is still on disk for a page loaded before the deploy', is_file($T . strtok($u1, '?')));
check('the unchanged stylesheet keeps its URL', AssetPipe::url('/assets/css/app.css') === $css1);
AssetPipe::flush();
/* cleanup */
AssetPipe::useRoot(null);
$rm = static function (string $d) use (&$rm): void {
    foreach ((array) @scandir($d) as $f) {
        if ($f === '.' || $f === '..') { continue; }
        is_dir("$d/$f") ? $rm("$d/$f") : @unlink("$d/$f");
    }
    @rmdir($d);
};
@unlink(rtrim(sys_get_temp_dir(), '/\\') . '/shg-assetpipe-' . AssetPipe::PIPE_VER . '-' . md5($T) . '.json');
$rm($T);

echo "\n  $pass passed, $fail failed\n";
exit($fail > 0 ? 1 : 0);
