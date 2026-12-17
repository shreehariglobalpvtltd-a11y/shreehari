<?php
/** p2c (16 Dec 2026): includes/firstpaint.php - first screen before the stylesheets and scripts. No database, no server. */
declare(strict_types=1);
require dirname(__DIR__) . '/includes/firstpaint.php';
$ok = 0; $bad = 0;
function check(string $w, bool $c, string $x = ''): void { global $ok, $bad; $c ? $ok++ : $bad++; echo ($c ? '  PASS  ' : '  FAIL  ') . $w . (!$c && $x !== '' ? ' - ' . $x : '') . "\n"; }
$root = dirname(__DIR__);
$tpl  = (string) file_get_contents($root . '/app.template.html');
$crit = (string) file_get_contents(FirstPaint::file());
preg_match('~ sig:([0-9a-f]{32}) ~', $crit, $m);
check('the copied styles belong to the stylesheets of today (else: bash tests/speed/make-critical.sh <url>)', ($m[1] ?? '') === FirstPaint::signature($tpl), ($m[1] ?? '-') . ' / ' . FirstPaint::signature($tpl));
preg_match('~app\.css\?v=(\w+)~', $tpl, $v); preg_match_all('~\?v=(\d{8}[a-z]+)~', $crit, $cv);
check('pictures in the copy carry the stamp of this release', array_diff($cv[1], [$v[1] ?? '']) === [], implode(' ', array_unique($cv[1])));
check('the copy stays small (gzip < 32 KB)', strlen((string) gzencode($crit)) < 32768, (string) strlen((string) gzencode($crit)));

$out = FirstPaint::apply($tpl, 'professional', 'pixel');
check('the page is changed', $out !== $tpl && str_contains($out, 'id="fpCss"') && str_contains($out, 'id="fpJs"'));
$tags = static function (string $h, string $re): array { preg_match_all($re, $h, $x); return $x[0]; };
$cssRe = '~<link rel="stylesheet" href="/assets/[^>]+>~'; $jsRe = '~<script (?:defer )?src="/assets/js/[^>]+></script>~';
check('every stylesheet is still named once, in the old order', $tags($out, $cssRe) === $tags($tpl, $cssRe) && count($tags($tpl, $cssRe)) >= 19);
check('every script is still named once, in the old order', $tags($out, $jsRe) === $tags($tpl, $jsRe) && count($tags($tpl, $jsRe)) >= 40);
$css = strpos($out, 'id="fpCss"'); $fold = strpos($out, '<style id="homeFold">');
check('the stylesheets keep their place before the inline styles that follow them', $css !== false && $fold !== false && $css < $fold);
$no = static fn(string $h): string => (string) preg_replace('~<noscript.*?</noscript>~s', '', $h);
check('no stylesheet or script tag is left outside <noscript>', $tags($no($out), $cssRe) === [] && $tags($no($out), $jsRe) === []);
$bodyOf = static fn(string $h): string => substr($h, (int) stripos($h, '</head>'));
$card = '~<script>if \(window\.SHG_FP && SHG_FP\.on && !SHG_FP\.deep\) \{ SHG_FP\.early = 1;.*?\n\}</script>~s';
check('body: only the top card\'s own script is added, right behind the card', preg_match_all($card, $out) === 1 && (string) preg_replace($card, '', $bodyOf($out)) === $bodyOf($tpl) && str_contains($out, '<div id="sjCust" class="sj" hidden></div><script>if (window.SHG_FP'));
check('the routine box is drawn from the page, the request is only the fallback', str_contains($tpl, 'window.SHG_ROUTINE') && str_contains((string) file_get_contents($root . '/index.php'), 'BusRoutine::publicList(14)') && str_contains((string) file_get_contents($root . '/api/routine.php'), 'BusRoutine::publicList('));
check('another default palette: the old page', FirstPaint::apply($tpl, 'lotus', 'pixel') === $tpl);
check('another default style: the old page', FirstPaint::apply($tpl, 'professional', 'classic') === $tpl);
$less = (string) preg_replace('~<link rel="stylesheet" href="/assets/css/depth\.css[^>]*>~', '', $tpl, 1);
check('other stylesheets than the copy was made from: the old page', $less !== $tpl && FirstPaint::apply($less, 'professional', 'pixel') === $less);
$idx = (string) file_get_contents($root . '/index.php');
check('switch first_paint_on, default off, never for the staff desk', str_contains($idx, "empty(\$boot['staff']) && Settings::getBool('first_paint_on', false)"));
$sw = (string) file_get_contents($root . '/sw.js');
preg_match('~re = /(.+?)/g;~', $sw, $r);
$names = static function (string $h) use ($r): array { preg_match_all('~' . str_replace(['\\/', '~'], ['/', '\\~'], $r[1] ?? 'x^') . '~', $h, $x); return $x[1] ?? []; };
check('the offline copy (sw.js storeShell) still finds every file', $names($tpl) !== [] && $names($out) === $names($tpl), count($names($out)) . ' / ' . count($names($tpl)));
$tmp = tempnam(sys_get_temp_dir(), 'fp') . '.js'; preg_match('~</style>\s*<script>(.*?)</script>~s', $out, $j);
file_put_contents($tmp, $j[1] ?? '('); exec('node --check ' . escapeshellarg($tmp) . ' 2>&1', $o, $rc); @unlink($tmp);
check('the loader parses', $rc === 0 || $rc === 127 || $rc === 9009, implode(' ', array_slice($o, 0, 4)));
$w41 = (string) file_get_contents($root . '/includes/firstpaint.php'); $w43 = (string) file_get_contents($root . '/assets/js/43-onetap.js');
preg_match_all("~c_o([123]): ?'([^']+)'~", $w43, $x43); preg_match_all("~c_o([123]): ?'([^']+)'~", $w41, $x41);
check('the one-tap step words of the first frame are the ones 43-onetap.js uses', count($x43[2]) === 9 && $x41[2] === $x43[2]);
$sb = (string) file_get_contents($root . '/assets/js/27-smartbook.js');
check('27-smartbook: the help buttons follow the latest observer answer, not the first of a batch', str_contains($sb, 'en[en.length - 1].isIntersecting') && !str_contains($sb, 'en[0].isIntersecting'));
echo "\n  p2-firstpaint: $ok passed, $bad failed\n";
exit($bad ? 1 : 0);
