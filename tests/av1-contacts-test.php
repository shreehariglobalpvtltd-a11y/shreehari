<?php
/**
 * av1-contacts-test.php — contacts item j, Session A's half (2 Dec 2026).
 *
 *  1. CounterDesk::firstDial(): "a / b" dials the first number.
 *  2. SiteFacts nepal.tel: never '' when nepal_phone holds one or two numbers.
 *  3. Empty nepal_phone: SiteFacts::apply() never leaves a bare href="tel:+".
 *  4. Settings::nepalTeam() office row: no number from the code; falls back to
 *     the first nepal_phone number; both blank -> the row is hidden.
 *  5. index.php SHG_BOOT.npOffice keeps 'phone' and adds a dialable 'tel'.
 *  6. The old Nepal number (986-6201375) is gone from includes/, admin/, api/,
 *     root *.php code (comment-only mentions in files outside this task are listed).
 *
 * Settings are overridden IN MEMORY only (no DB write), test numbers only.
 *
 *   php -c .claude/php-dev.ini -d extension=php_sodium.dll tests/av1-contacts-test.php
 */
declare(strict_types=1);
if (PHP_SAPI !== 'cli') { http_response_code(403); exit('CLI only.'); }

require_once dirname(__DIR__) . '/includes/bootstrap.php';
require_once INCLUDE_PATH . '/counterdesk.php';
require_once INCLUDE_PATH . '/sitefacts.php';
require_once INCLUDE_PATH . '/companylocations.php';

$PASS = 0; $FAIL = 0;
function check(string $l, bool $ok, string $extra = ''): void {
    global $PASS, $FAIL;
    if ($ok) { $PASS++; echo "  \033[32mPASS\033[0m  $l" . ($extra !== '' ? " — $extra" : '') . "\n"; }
    else     { $FAIL++; echo "  \033[31mFAIL\033[0m  $l" . ($extra !== '' ? " — $extra" : '') . "\n"; }
}
echo "\n=== av1 contacts (Nepal numbers from settings, never from code) ===\n\n";

/* in-memory settings: the cache row is replaced, nothing is written to the DB */
Settings::get('company_name');
$rp   = new ReflectionProperty('Settings', 'cache');
$orig = $rp->getValue();
$ov = static function (array $kv) use ($rp): void {
    $c = $rp->getValue();
    foreach ($kv as $k => $v) {
        $c[$k] = ['value' => $v, 'type' => 'string', 'public' => false];
    }
    $rp->setValue(null, $c);
    SiteFacts::flush();
};
$A = '+977 9800093311';            // test numbers only
$B = '980-0093312';

/* ---------- 1. firstDial ---------- */
check('firstDial("a / b") = the first number', CounterDesk::firstDial($A . ' / ' . $B, 'NP') === '9779800093311');
check('firstDial("bad / b") skips to the second', CounterDesk::firstDial('call us / ' . $B, 'NP') === '9779800093312');
check('firstDial("") = ""', CounterDesk::firstDial('', 'NP') === '');
check('dialDigits("a / b") alone was "" (the old bug)', CounterDesk::dialDigits($A . ' / ' . $B, 'NP') === '');

try {
    /* ---------- 2. nepal.tel with one / two numbers ---------- */
    $ov(['nepal_phone' => $A . ' / ' . $B, 'np_office_phone' => '']);
    $f = SiteFacts::all();
    check('two numbers: nepal.tel = the first', $f['nepal']['tel'] === '9779800093311', $f['nepal']['tel']);
    check('two numbers: nepal.phone shown as typed', $f['nepal']['phone'] === $A . ' / ' . $B, $f['nepal']['phone']);
    $tok = SiteFacts::tokens();
    check('two numbers: {{f:nepal.tel}} token is the digits', ($tok['{{f:nepal.tel}}'] ?? '') === '9779800093311');

    $ov(['nepal_phone' => $B]);
    $f = SiteFacts::all();
    check('one number: nepal.tel never empty', $f['nepal']['tel'] === '9779800093312', $f['nepal']['tel']);

    /* ---------- 3. empty nepal_phone: no bare tel:+ ---------- */
    $ov(['nepal_phone' => '', 'np_office_phone' => '']);
    $f   = SiteFacts::all();
    $tel = (string) $f['nepal']['tel'];
    check('empty setting: nepal.tel is "" or a real number (Locations row)', $tel === '' || preg_match('/^[1-9]\d{9,14}$/', $tel) === 1, $tel);
    $snip = '<a href="tel:+{{f:nepal.tel}}" data-fact-tel="nepal.tel"><span data-fact="nepal.phone">{{f:nepal.phone}}</span></a>';
    // the Locations row may still hold a number: force the facts empty so the no-number path really runs
    $memoProp = new ReflectionProperty('SiteFacts', 'memo');
    $memo = SiteFacts::all();
    $memo['nepal']['tel'] = '';
    $memo['nepal']['phone'] = '';
    $memoProp->setValue(null, $memo);
    $html = SiteFacts::apply($snip);
    check('empty setting: the facts really were empty for this check', SiteFacts::all()['nepal']['tel'] === '');
    check('empty setting: apply() leaves no tel:+ with nothing after it', !str_contains($html, 'tel:+"') && !str_contains($html, 'tel:"'), $html);
    check('empty setting: the fact link keeps data-fact-tel (JS can set it later)', str_contains($html, 'data-fact-tel="nepal.tel"'));
    $html = SiteFacts::apply('<a href="tel:+{{f:zz.none}}" data-fact-tel="zz.none">x</a>');
    check('an unknown phone token drops the dead href', $html === '<a data-fact-tel="zz.none">x</a>', $html);
    $html = SiteFacts::apply('<a href="tel:+{{f:nepal.tel}}">');
    check('apply() never prints "tel:+" with no digits', preg_match('/tel:\+(?!\d)/', $html) !== 1, $html);

    /* ---------- 4. nepalTeam office row ---------- */
    $ov(['nepal_phone' => $A . ' / ' . $B, 'np_office_phone' => '']);
    $off = array_values(array_filter(Settings::nepalTeam(), static fn(array $r): bool => $r['key'] === 'office'))[0] ?? null;
    check('office row: blank np_office_phone -> the first nepal_phone number', $off !== null && $off['phone'] === $A && $off['tel'] === '9779800093311', json_encode($off));
    $ov(['nepal_phone' => '', 'np_office_phone' => '']);
    $off = array_values(array_filter(Settings::nepalTeam(), static fn(array $r): bool => $r['key'] === 'office'))[0] ?? null;
    check('office row: both blank -> hidden (no number from the code)', $off === null, json_encode($off));
    $ov(['np_office_phone' => $B]);
    $off = array_values(array_filter(Settings::nepalTeam(), static fn(array $r): bool => $r['key'] === 'office'))[0] ?? null;
    check('office row: np_office_phone wins', $off !== null && $off['tel'] === '9779800093312', json_encode($off));
} finally {
    $rp->setValue(null, $orig);
    SiteFacts::flush();
}

/* ---------- 5. index.php npOffice ---------- */
$idx = (string) file_get_contents(dirname(__DIR__) . '/index.php');
$blk = substr($idx, (int) strpos($idx, "\$boot['npOffice'] = ["), 600);
check('index.php npOffice keeps phone (raw) and adds a dialable tel', str_contains($blk, "'phone' => trim(Settings::getString('nepal_phone', ''))")
    && str_contains($blk, "'tel'   => CounterDesk::firstDial(Settings::getString('nepal_phone', ''), 'NP')"));
$sf = (string) file_get_contents(INCLUDE_PATH . '/sitefacts.php');
check('sitefacts nepal.tel uses firstDial', str_contains($sf, "'tel'       => CounterDesk::firstDial(\$npPhone, 'NP')") && !str_contains($sf, "CounterDesk::dialDigits(\$npPhone, 'NP')"));

/* ---------- 6. the old number is gone from the code ---------- */
$root  = dirname(__DIR__);
$files = array_merge(glob($root . '/*.php') ?: []);
foreach (['includes', 'admin', 'api'] as $d) {
    $it = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($root . '/' . $d, FilesystemIterator::SKIP_DOTS));
    foreach ($it as $fi) {
        if ($fi->isFile() && strtolower($fi->getExtension()) === 'php') {
            $files[] = $fi->getPathname();
        }
    }
}
$re = '/9866201375|986-6201375|98662 01375|98662-01375|9866 201375/';
$code = [];
$notes = [];
foreach ($files as $file) {
    foreach (preg_split('/\R/', (string) file_get_contents($file)) ?: [] as $n => $line) {
        if (preg_match($re, $line, $m, PREG_OFFSET_CAPTURE) !== 1) {
            continue;
        }
        $t   = ltrim($line);
        $cmt = strpos($line, '//');
        $isComment = str_starts_with($t, '*') || str_starts_with($t, '/*') || str_starts_with($t, '//') || str_starts_with($t, '#')
            || ($cmt !== false && $cmt < $m[0][1]);
        $where = str_replace('\\', '/', substr($file, strlen($root) + 1)) . ':' . ($n + 1);
        if ($isComment) {
            $notes[] = $where;
        } else {
            $code[] = $where;
        }
    }
}
check('no old Nepal number (986-6201375) in code: includes/ admin/ api/ root *.php (' . count($files) . ' files)', $code === [], implode(', ', $code));
if ($notes !== []) {
    echo "  NOTE  comment-only mentions left (example text, not a value; outside this task's files): " . implode(', ', $notes) . "\n";
}

echo "\n  $PASS passed, $FAIL failed\n\n";
exit($FAIL === 0 ? 0 : 1);
