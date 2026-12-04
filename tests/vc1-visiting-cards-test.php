<?php
/**
 * vc1-visiting-cards-test.php — admin/visiting-cards.php + assets/vcard/vcard.js (4 Dec 2026, vc1).
 *
 *   1. the page: lints, ten templates server-side == ten in the JS, the save
 *      gate (CSRF, viewer, own-card-only, super-admin card, name/code locked
 *      for a member), the QR endpoint, back side = Settings numbers + CompanyRules::buses();
 *   2. the JS: parses in node (SKIP without node), every template has front + back colours,
 *      PNG download, front-back file name;
 *   3. the menu: admin_nav row, People hub tab, home "सबै" row ('y', not 'w' = Messages).
 *
 * Run: php tests/vc1-visiting-cards-test.php
 */
declare(strict_types=1);
$root = dirname(__DIR__);
$pass = 0;
$fail = 0;
$ok = static function (bool $c, string $m) use (&$pass, &$fail): void {
    if ($c) { $pass++; echo "  ok   $m\n"; } else { $fail++; echo "  FAIL $m\n"; }
};
$page = (string) file_get_contents($root . '/admin/visiting-cards.php');
$js   = (string) file_get_contents($root . '/assets/vcard/vcard.js');
$php  = PHP_BINARY;

echo "1. the page\n";
exec(escapeshellarg($php) . ' -l ' . escapeshellarg($root . '/admin/visiting-cards.php') . ' 2>&1', $out, $rc);
$ok($rc === 0, 'visiting-cards.php lints');
preg_match("/const VC_TEMPLATES = \[([^\]]+)\]/", $page, $m);
preg_match_all("/'([a-z]+)'/", $m[1] ?? '', $tk);
$tpls = $tk[1] ?? [];
$ok(count($tpls) === 10 && count(array_unique($tpls)) === 10, 'ten templates server-side');
foreach ($tpls as $t) {
    $ok((bool) preg_match('/\n    ' . $t . ': \{ ne: /', $js), "JS draws template '$t'");
}
$ok(str_contains($page, 'Security::verifyCsrf()'), 'save needs CSRF');
$ok(str_contains($page, "=== 'viewer'"), 'view-only accounts cannot save');
$ok(str_contains($page, '(!$office && $id !== $me)'), 'a member saves only their own card');
$ok(str_contains($page, "'superadmin' && \$id !== \$me && !Auth::isSuperadmin()"), "a super-admin's card only by a super-admin");
$ok(str_contains($page, "in_array(\$k, ['name', 'code', 'designation'], true)"), 'a member cannot change their name / code / designation');
$ok(str_contains($page, 'strlen($t) > 300'), 'QR text capped');
$ok(str_contains($page, 'CompanyRules::buses()') && str_contains($page, "getString('nepal_phone'"), 'back side numbers from Settings + the buses table');
$ok(!preg_match('/\+91 9[0-9]{4} 01507/', $page), 'no bus number hard-coded in the page');
$ok(is_file($root . '/database/upgrade-2026-12-04-vc1-visiting-cards.sql'), 'migration file present');

echo "2. the JS\n";
$node = trim((string) shell_exec(PHP_OS_FAMILY === 'Windows' ? 'where node 2>NUL' : 'command -v node 2>/dev/null'));
if ($node === '') {
    echo "  SKIP node not installed\n";
} else {
    exec('node -e ' . escapeshellarg("new Function(require('fs').readFileSync(process.argv[1],'utf8'))") . ' ' . escapeshellarg($root . '/assets/vcard/vcard.js') . ' 2>&1', $o2, $rc2);
    $ok($rc2 === 0, 'vcard.js parses');
}
$ok(substr_count($js, "bk: { ink:") === 10, 'every template has back colours');
$ok(str_contains($js, "toBlob") && str_contains($js, "'image/png'"), 'downloads PNG');
$ok(str_contains($js, "'front-back'"), 'one-click PNG = front + back in one file');
$ok(str_contains($js, "'https://wa.me/'"), 'front QR opens WhatsApp');

echo "3. the menu\n";
$guard = (string) file_get_contents($root . '/admin/_guard.php');
$ok(str_contains($guard, "'href' => 'visiting-cards.php'"), 'admin_nav row');
$ok(str_contains((string) file_get_contents($root . '/includes/rolemenu.php'), "'visiting-cards.php' => ['भिजिटिङ कार्ड'"), 'People hub tab');
$home = (string) file_get_contents($root . '/admin/home.php');
$ok(str_contains($home, "'y' => isset(\$navOk['visiting-cards.php'])") && str_contains($home, "'q', 'y', 'l'"), "home row 'y'");

echo "\n$pass passed, $fail failed\n";
exit($fail > 0 ? 1 : 0);
