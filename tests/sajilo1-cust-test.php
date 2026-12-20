<?php
/**
 * tests/sajilo1-cust-test.php - sj1 (2 Dec 2026): the sajilo customer home behind sajilo_ui_on.
 *
 *   php -c .claude/php-dev.ini tests/sajilo1-cust-test.php
 *
 * Static checks only (no database, no server):
 * 1. app.template.html carries exactly three <!--sajilo--> blocks, each inline at the END of an
 *    existing line, so stripping them leaves every other byte (and every line break) as it was;
 * 2. index.php reads the switch, sets SHG_BOOT.settings.sajilo_ui_on ONLY while ON (before the boot
 *    JSON is printed) and strips the blocks while OFF (before the comment strip);
 * 3. nothing sajilo in sw.js PRECACHE; the files keep their budgets;
 * 4. 41-sajilo.js is ES5 (no =>, let, const, class, backticks), no innerHTML / currentScript /
 *    network / phone numbers, and the customer part runs only behind the switch + #sjCust.
 */
declare(strict_types=1);

if (PHP_SAPI !== 'cli') {
    http_response_code(403);
    exit('CLI only.');
}

$root = dirname(__DIR__);
$pass = 0; $fail = 0;
function check(string $name, bool $ok, string $extra = ''): void
{
    global $pass, $fail;
    if ($ok) { $pass++; echo "  PASS  $name\n"; } else { $fail++; echo "  FAIL  $name" . ($extra !== '' ? " — $extra" : '') . "\n"; }
}
$read = static fn(string $rel): string => (string) @file_get_contents($root . '/' . $rel);

$tpl = $read('app.template.html');
$idx = $read('index.php');
$sw  = $read('sw.js');
$js  = $read('assets/js/41-sajilo.js');
$css = $read('assets/css/sajilo.css');
preg_match("/^var ASSET_VER = '([^']+)';/m", $sw, $m);
$ver = $m[1] ?? '';

echo "-- 1. the template blocks --\n";
check('files readable', $tpl !== '' && $idx !== '' && $sw !== '' && $js !== '' && $css !== '');
$n = preg_match_all('~<!--sajilo-->(.*?)<!--/sajilo-->~s', $tpl, $bm, PREG_OFFSET_CAPTURE);
check('exactly three <!--sajilo--> blocks', $n === 3, (string) $n);
check('open and close markers pair up', substr_count($tpl, '<!--sajilo-->') === 3 && substr_count($tpl, '<!--/sajilo-->') === 3);
$inline = true;
foreach ($bm[0] as $b) {
    [$txt, $off] = $b;
    $lineStart = strrpos(substr($tpl, 0, $off), "\n");
    $lead = substr($tpl, $lineStart === false ? 0 : $lineStart + 1, $off - ($lineStart === false ? 0 : $lineStart + 1));
    $next = substr($tpl, $off + strlen($txt), 2);
    if (strpbrk($txt, "\r\n") !== false || trim($lead) === '' || !($next === "\r\n" || $next[0] === "\n")) {
        $inline = false;
    }
}
check('each block is inline at the end of an existing line (no line break of its own)', $inline);
$blocks = array_map(static fn(array $x): string => $x[0], $bm[1]);
check('block 1 = the stylesheet', ($blocks[0] ?? '') === '<link rel="stylesheet" href="/assets/css/sajilo.css?v=' . $ver . '">', $blocks[0] ?? '');
check('block 2 = the deferred script', ($blocks[1] ?? '') === '<script src="/assets/js/41-sajilo.js?v=' . $ver . '" defer></script>', $blocks[1] ?? '');
check('block 3 = the mount <div id="sjCust" class="sj" hidden>', ($blocks[2] ?? '') === '<div id="sjCust" class="sj" hidden></div>', $blocks[2] ?? '');
$headEnd = stripos($tpl, '</head>');
check('stylesheet + script blocks sit in <head>, the mount after it', isset($bm[0][0], $bm[0][1], $bm[0][2]) && $bm[0][0][1] < $headEnd && $bm[0][1][1] < $headEnd && $bm[0][2][1] > $headEnd);
/* hf1 (owner, 20 Dec 2026): the one-tap ticket card leads the customer home, so its markup comes first in #view-home;
   the Sajilo mount follows it, still ahead of everything else (the 3D hero, the forms) */
$vhAt = strpos($tpl, '<section class="view active" id="view-home" data-first>'); $qtAt1 = strpos($tpl, 'id="quick-ticket"');
$mAt = strpos($tpl, '<!--sajilo--><div id="sjCust"'); $heroAt = strpos($tpl, 'id="hero3d"');
check('the mount is the first thing inside #view-home after the one-tap card', $vhAt !== false && $qtAt1 > $vhAt && $mAt > $qtAt1 && $heroAt > $mAt
);
check('stamps equal sw.js ASSET_VER (' . $ver . ')', $ver !== '' && substr_count(implode('', $blocks), '?v=' . $ver) === 2);
$off = (string) preg_replace('~<!--sajilo-->.*?<!--/sajilo-->~s', '', $tpl);
check('OFF strip removes every sajilo tag', !str_contains($off, 'sajilo.css') && !str_contains($off, '41-sajilo') && !str_contains($off, 'sjCust') && !str_contains($off, '<!--sajilo'));
check('OFF strip removes exactly the blocks (same line count)', strlen($tpl) - strlen($off) === array_sum(array_map(static fn(array $x): int => strlen($x[0]), $bm[0]))
    && substr_count($tpl, "\n") === substr_count($off, "\n"));

echo "-- 2. index.php --\n";
/* sj2 (3 Dec): the customer flag also needs a blank sajilo_ui_users (any staff list = customer site stays old) */
$pRead  = strpos($idx, "\$sjOn = Settings::getBool('sajilo_ui_on', false) && trim(Settings::getString('sajilo_ui_users', '')) === '';");
$pFlag  = strpos($idx, "\$boot['settings']['sajilo_ui_on'] = true;");
$pJson  = strpos($idx, '$bootJson = Security::jsonForHtml($boot);');
$pStrip = strpos($idx, "preg_replace('~<!--sajilo-->.*?<!--/sajilo-->~s', '', \$html)");
$pCom   = strpos($idx, "\$stripped = preg_replace('/<!--(?!\\[if).*?-->/s', '', \$html);");
check('reads Settings::getBool(sajilo_ui_on, false) once', $pRead !== false && substr_count($idx, "getBool('sajilo_ui_on'") === 1);
check('flag set only inside if ($sjOn)', $pFlag !== false && preg_match("~if \\(\\\$sjOn\\) \\{\\s*\\\$boot\\['settings'\\]\\['sajilo_ui_on'\\] = true;~", $idx) === 1);
check('OFF = no key (unset in the else)', str_contains($idx, "unset(\$boot['settings']['sajilo_ui_on']);"));
check('flag is set before SHG_BOOT is encoded', $pFlag !== false && $pJson !== false && $pRead < $pFlag && $pFlag < $pJson);
check('strip while OFF, on the staff door and for a staff session', $pStrip !== false && preg_match("#if \\(!\\\$sjOn \\|\\| \\\$shgStaffDoor \\|\\| !empty\\(\\\$boot\\['staff'\\]\\)\\) \\{\\s*\\\$html = \\(string\\) \\(preg_replace\\('~<!--sajilo-->#", $idx) === 1);
check('door is known before the strip', ($pDoor = strpos($idx, '$shgStaffDoor = OpsHub::onStaffHost();')) !== false && $pDoor < $pStrip);
check('strip runs before the comment strip', $pStrip !== false && $pCom !== false && $pStrip < $pCom);

echo "-- 3. service worker + budgets --\n";
$pre = '';
if (preg_match('~var PRECACHE = \[(.*?)\];~s', $sw, $pm)) { $pre = $pm[1]; }
check('sw.js PRECACHE found', $pre !== '');
check('no sajilo file in sw.js PRECACHE', $pre !== '' && stripos($pre, 'sajilo') === false);
check('sajilo.css <= 12 KB', strlen($css) <= 12288, strlen($css) . ' B');
check('41-sajilo.js <= 15 KB', strlen($js) <= 15360, strlen($js) . ' B');

echo "-- 4. 41-sajilo.js --\n";
check('no arrow functions', !str_contains($js, '=>'));
check('no let / const / class', preg_match('/(?<![\w$.])(let|const|class)\s+[A-Za-z_$]/', $js) !== 1);
check('no template literals', !str_contains($js, '`'));
check('no innerHTML / document.currentScript', !str_contains($js, 'innerHTML') && !str_contains($js, 'currentScript'));
check('no network calls', preg_match('/\b(fetch|XMLHttpRequest|sendBeacon|shgApi)\b/', $js) !== 1);
check('no phone number typed', preg_match('/\d{10}|\+91|\+977/', $js) !== 1);
$mk = strpos($js, '/* ==== customer home (sj-cust) ==== */');
$cust = $mk === false ? '' : substr($js, $mk);
check('customer part after the marker', $cust !== '' && strlen($cust) > 500);
check('customer part gated on the switch + #sjCust + kit',
    str_contains($cust, 'B.settings.sajilo_ui_on===true') && str_contains($cust, "getElementById('sjCust')") && str_contains($cust, 'return;'));
check('customer part stays off the staff door / staff session', str_contains($cust, "B.door==='staff'||B.staff)return;"));
check('My tickets scoped to the signed-in phone (as #/my)', str_contains($cust, 'USER.phone?dg(USER.phone)') && str_contains($cust, 'dg(b.contact&&b.contact.phone)===me'));
check('customer part has no bottom nav (.sj-nav) of its own', !str_contains($cust, 'K.nav(') && !str_contains($cust, 'sj-nav'));
check('customer part re-renders on shg:lang-ready', str_contains($cust, "'shg:lang-ready'"));
check('customer part opens tickets through #/ticket/ and #/my', str_contains($cust, "'#/ticket/'") && str_contains($cust, "'#/my'"));
check('customer part reads the local ticket copy (shg:bookings)', str_contains($cust, "'shg:bookings'"));
check('one saffron CTA in the customer part', substr_count($cust, 'K.cta(') === 1);
$node = trim((string) @shell_exec((stripos(PHP_OS, 'WIN') === 0 ? 'where node 2>NUL' : 'command -v node 2>/dev/null')));
if ($node !== '') {
    $o = []; $rc = 0;
    exec('node -e ' . escapeshellarg("new Function(require('fs').readFileSync(process.argv[1],'utf8'))") . ' ' . escapeshellarg($root . '/assets/js/41-sajilo.js') . ' 2>&1', $o, $rc);
    check('41-sajilo.js parses (node)', $rc === 0, implode(' ', $o));
}

echo "\n  $pass passed, $fail failed\n";
exit($fail > 0 ? 1 : 0);
