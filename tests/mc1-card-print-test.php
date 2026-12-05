<?php
/**
 * =====================================================================
 *  mc1-card-print-test.php — admin/card-print.php (3 Dec 2026, mc1;
 *  mc2: the owner's PrintQueue canvas): "कार्ड प्रिन्ट · Card print",
 *  many people's cards on A4 in the office's own order.
 *
 *    1. the page, rendered in its own PHP process as a super-admin
 *       (ap_card_role_auto ON for the run): no PHP warning, the
 *       what-to-print choice in the list card header (both by default),
 *       the role chips = the five card designs (ApTpl::ROLE_DESIGNS order)
 *       with honest counts, the column header row, the search box, the
 *       list, the print + PDF buttons (off until someone is picked), the
 *       team-print.php URL builder, localStorage key shg:cardprint:v1,
 *       the A4 tiles (sheets of paper), the no-photo rule text, a bottom
 *       bar only with data-adm-bottom-bar, no emoji and no text under
 *       14 px in the page's own part;
 *    2. fixture people (made here, removed at the end): an active
 *       Nepal agent without a photo, a counter with a real photo file, a
 *       counter whose photo file is missing, a manager, a support login,
 *       a +977 counter, a login with a saved Card Studio design, an
 *       inactive and a suspended person - right design group, design #N
 *       (or "Studio …"), photo flags, the last two not listed, names
 *       escaped; with role designs OFF the page says so and names the
 *       office default;
 *    3. who may open it: super-admin, manager, accountant (commissions.
 *       view) yes; support / agent no (403 or the login door);
 *    4. the menu: admin_nav() row right after Card Studio, the People ->
 *       Agents & staff hub tab, the page's Nepali · English name; the
 *       Team -> Cards tab links here and keeps its own print form;
 *    5. the page's pure JS (sheet maths, order merge, up / down past
 *       hidden rows, selected-to-top, no-photo people held back, the 90
 *       cap, the URL with ready=1 / pdf=1) run in node (SKIP when node is
 *       not installed); the URL parses back in PHP to the same ids in the
 *       same order;
 *    6. admin/team-print.php: the sheets follow the ids[] order, role
 *       designs on the sheet, ready=1 leaves people without a photo out
 *       (400 with a reason when nobody is left), pdf=1 adds the
 *       "Save as PDF" note and the print window, without it neither.
 *
 *  Writes: the fixture admins / admin_profiles / ap_members /
 *  ap_card_design rows, their audit rows and one photo file, all removed;
 *  ap_card_role_auto and the super-admin's recent-pages row (kv_store
 *  nav_use) are put back as found.
 *
 *    php -c .claude/php-dev.ini tests/mc1-card-print-test.php
 * =====================================================================
 */
declare(strict_types=1);
if (PHP_SAPI !== 'cli') { http_response_code(403); exit('CLI only.'); }

/* ---- child: one page (or the menu) in its own process ---- */
if (($argv[1] ?? '') === '--child') {
    $cfg  = json_decode((string) base64_decode((string) ($argv[2] ?? '')), true) ?: [];
    $page = (string) ($cfg['page'] ?? 'card-print.php');
    $_SERVER['HTTP_HOST']      = 'localhost';
    $_SERVER['REMOTE_ADDR']    = '203.0.113.72';
    $_SERVER['SCRIPT_NAME']    = '/admin/' . $page;
    $_SERVER['REQUEST_URI']    = '/admin/' . $page;
    $_SERVER['REQUEST_METHOD'] = 'GET';
    $_GET = (array) ($cfg['get'] ?? []);
    define('SHG_APP', true);
    require_once dirname(__DIR__) . '/includes/bootstrap.php';
    $a = Database::fetch('SELECT * FROM admins WHERE id = :i', ['i' => (int) ($cfg['admin'] ?? 0)]);
    if ($a === null) { fwrite(STDERR, "no such admin\n"); exit(2); }
    $_SESSION[ADMIN_SESSION_KEY] = [
        'id' => (int) $a['id'], 'username' => (string) $a['username'], 'full_name' => (string) ($a['full_name'] ?? ''),
        'role' => (string) $a['role'], 'permissions' => jsonColumn($a['permissions'] ?? null), 'last_seen' => time(),
    ];
    if (isset($cfg['role'])) {                     // a hand-built session: this role, no extra grant
        $_SESSION[ADMIN_SESSION_KEY]['role'] = (string) $cfg['role'];
        $_SESSION[ADMIN_SESSION_KEY]['permissions'] = [];
    }
    if (($cfg['mode'] ?? '') === 'nav') {
        require_once dirname(__DIR__) . '/admin/_guard.php';
        $hubs = RoleMenu::hubs();
        echo json_encode([
            'nav'    => array_map(static fn(array $n): array => ['href' => (string) $n['href'], 'icon' => (string) $n['icon'], 'label' => (string) $n['label'],
                                                                   'perm' => (string) $n['perm'], 'section' => (string) $n['section']], admin_nav()),
            'tab'    => $hubs['people']['tabs']['agents'][2] ?? [],
            'labels' => RoleMenu::pageLabels()['card-print.php'] ?? null,
        ], JSON_UNESCAPED_UNICODE);
        exit(0);
    }
    // CLI: http_response_code() is false until a page sets one, i.e. a plain 200
    register_shutdown_function(static function (): void { echo "\n@@HTTP " . ((int) http_response_code() ?: 200) . "\n"; });
    require dirname(__DIR__) . '/admin/' . $page;
    exit(0);
}

define('SHG_APP', true);
chdir(dirname(__DIR__));
require 'includes/bootstrap.php';
require_once INCLUDE_PATH . '/agentwallet.php';
require_once INCLUDE_PATH . '/agentpro.php';
require_once INCLUDE_PATH . '/agentpro-card.php';
if (!str_contains((string) DB_NAME, 'test')) { exit("Refusing to run: DB_NAME is not a test database.\n"); }

$pass = 0; $fail = 0; $skip = 0;
$ok = static function (bool $c, string $what, string $extra = '') use (&$pass, &$fail): void {
    if ($c) { $pass++; echo "  ok    $what\n"; } else { $fail++; echo "  FAIL  $what" . ($extra !== '' ? "\n        " . $extra : '') . "\n"; }
};
$child = static function (array $cfg): string {
    $ini = php_ini_loaded_file();
    $cmd = escapeshellarg(PHP_BINARY) . ($ini ? ' -c ' . escapeshellarg($ini) : '') . ' ' . escapeshellarg(__FILE__)
         . ' --child ' . escapeshellarg(base64_encode((string) json_encode($cfg)));
    $p = proc_open($cmd, [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes);
    if (!is_resource($p)) { return ''; }
    $out = (string) stream_get_contents($pipes[1]);
    $err = (string) stream_get_contents($pipes[2]);
    fclose($pipes[1]); fclose($pipes[2]); proc_close($p);
    return $out . $err;
};
$httpOf = static fn(string $out): int => preg_match('/@@HTTP (\d+)\s*$/', $out, $m) === 1 ? (int) $m[1] : 0;
$phpErr = static fn(string $out): bool => preg_match('/(?:^|>|\n)\s*(?:<b>)?(?:Warning|Notice|Deprecated|Fatal error|Parse error)(?:<\/b>)?:|Uncaught|Application error|Something went wrong/', $out) === 1;
/** The <li> of one person in the list, or '' when not listed. */
$rowOf = static function (string $html, int $id): string {
    return preg_match('#<li class="cp-row" data-id="' . $id . '"[^>]*>.*?</li>#s', $html, $m) === 1 ? $m[0] : '';
};

$super = (int) Database::scalar("SELECT MIN(id) FROM admins WHERE is_active = 1 AND role = 'superadmin'", [], 0);
$tag   = 'mc1cp' . random_int(1000, 9999);
$made  = [];
$photoRel = 'agents/' . $tag . '-photo.jpg';
$photoAbs = UPLOAD_PATH . '/' . $photoRel;
$madeDir  = false;
$navUse   = Database::fetch("SELECT kvalue FROM kv_store WHERE kscope = 'nav_use' AND kkey = :k", ['k' => (string) $super]);
$hasCc    = AgentWallet::profileHasColumn('country_code');
$KEY      = 'ap_card_role_auto';
$wasRow   = Database::fetch('SELECT * FROM settings WHERE skey = :k', ['k' => $KEY]);
$printed  = [];                                   // team-print.php audit entity ids made here
$no       = static fn(string $k): int => (int) array_search($k, array_keys(ApTpl::ROLE_DESIGNS), true) + 1;   // design #N

$mk = static function (string $who, string $role, string $name, string $phone, int $active, array $profile) use ($tag, &$made): int {
    $id = (int) Database::insert('admins', ['username' => $tag . '_' . $who, 'password_hash' => password_hash('Mc1-' . $tag . '!x', PASSWORD_DEFAULT),
        'full_name' => $name, 'phone' => $phone, 'role' => $role, 'permissions' => json_encode([]), 'is_active' => $active, 'must_change_pw' => 0]);
    $made[] = $id;
    if ($profile !== []) {
        Database::insert('admin_profiles', ['admin_id' => $id] + $profile);
    }
    return $id;
};

try {
    $ok($super > 0, 'an active super-admin exists on the test database');

    /* ---------- fixtures ---------- */
    if (!is_dir(dirname($photoAbs))) { $madeDir = @mkdir(dirname($photoAbs), 0775, true); }
    file_put_contents($photoAbs, base64_decode('/9j/4AAQSkZJRgABAQAAAQABAAD/2wBDAAgGBgcGBQgHBwcJCQgKDBQNDAsLDBkSEw8UHRofHh0aHBwgJC4nICIsIxwcKDcpLDAxNDQ0Hyc5PTgyPC4zNDL/wAALCAABAAEBAREA/8QAFAABAAAAAAAAAAAAAAAAAAAACf/EABQQAQAAAAAAAAAAAAAAAAAAAAD/2gAIAQEAAD8AKp//2Q=='));
    $np     = $mk('np', 'agent', 'Mc1 Nepal Agent ' . $tag . ' <i>x</i>', '+97798' . random_int(10000000, 99999999), 1, $hasCc ? ['country_code' => '977'] : []);
    $staff  = $mk('ph', 'counter', 'Mc1 Photo Staff ' . $tag, '98' . random_int(10000000, 99999999), 1, ['photo_path' => $photoRel]);
    $gone   = $mk('gone', 'counter', 'Mc1 Missing Photo ' . $tag, '97' . random_int(10000000, 99999999), 1, ['photo_path' => 'agents/' . $tag . '-not-there.jpg']);
    $mgr    = $mk('mgr', 'manager', 'Mc1 Manager ' . $tag, '96' . random_int(10000000, 99999999), 1, []);
    $off    = $mk('off', 'counter', 'Mc1 Inactive ' . $tag, '95' . random_int(10000000, 99999999), 0, []);
    $susp   = $mk('susp', 'agent', 'Mc1 Suspended ' . $tag, '94' . random_int(10000000, 99999999), 1, ['suspended_reason' => 'mc1 test hold']);
    $sup    = $mk('sup', 'support', 'Mc1 Support Desk ' . $tag, '93' . random_int(10000000, 99999999), 1, []);
    $npc    = $mk('npc', 'counter', 'Mc1 Nepal Counter ' . $tag, '+97798' . random_int(10000000, 99999999), 1, $hasCc ? ['country_code' => '977'] : []);
    $std    = $mk('std', 'counter', 'Mc1 Studio Saved ' . $tag, '92' . random_int(10000000, 99999999), 1, []);
    $studioOk = ApTpl::ready();
    if ($studioOk) { ApTpl::save($std, ['tpl' => 'corp'], 0); }
    Settings::set($KEY, true, 'bool', 'agentpro');   // role designs ON for the page run (put back in finally)
    Settings::flush();
    $auto = ApTpl::roleAuto();                        // false only when ap_card_classic wins

    echo "\n1. The page as a super-admin (role designs ON)\n";
    $h = $child(['admin' => $super]);
    $ok($httpOf($h) === 200 && str_contains($h, '</html>'), 'renders, HTTP 200', 'HTTP ' . $httpOf($h) . ' ' . mb_substr(trim(strip_tags($h)), 0, 300));
    $ok(!$phpErr($h), 'no PHP warning / notice / error on the page', mb_substr(trim(strip_tags($h)), 0, 300));
    $ok(str_contains($h, '<h1>कार्ड प्रिन्ट · Card print</h1>'), 'title "कार्ड प्रिन्ट · Card print"');
    preg_match_all('/<input type="radio" name="cpw" value="(\w+)"( checked)?>/', $h, $w);
    $ok($w[1] === ['vc', 'id', 'all'] && $w[2] === ['', '', ' checked'], 'what to print: भिजिटिङ / ID / दुबै, "Both" picked by default',
        json_encode($w[1]) . ' ' . json_encode($w[2]));
    $ok(str_contains($h, '>भिजिटिङ · Visiting<') && str_contains($h, '>दुबै · Both<'), '…labels Nepali first');
    $pickAt = strpos($h, '<section class="cp-box cp-pick"');
    $wAt    = strpos($h, 'name="cpw"');
    $listAt = strpos($h, 'id="cpList"');
    $ok($pickAt !== false && $wAt !== false && $listAt !== false && $pickAt < $wAt && $wAt < $listAt
        && str_contains($h, '<h2 id="cpListH">को को को कार्ड? · Whose cards?</h2>'),
        '…sits in the list card header "को को को कार्ड? · Whose cards?" (canvas), before the list');
    $ok(!str_contains($h, 'class="cp-step"') && !str_contains($h, 'cp-what'), '…no 1 / 2 / 3 step boxes, no separate what-to-print card');
    preg_match_all('/<input type="radio" name="cpf" value="(\w+)"( checked)?><span>([^<]+)<small>(\d+)<\/small>/u', $h, $f);
    $wantChips = array_merge(['all'], array_keys(ApTpl::ROLE_DESIGNS));
    $ok($f[1] === $wantChips && ($f[2][0] ?? '') === ' checked', 'role chips = All + the five card designs in ApTpl order, "All" on', json_encode($f[1]));
    $labels = array_combine($f[1] ?: ['x'], array_map('trim', $f[3] ?: [''])) ?: [];
    $short = ['all' => 'सबै · All', 'lead' => 'निर्देशक / प्रबन्धक · Admin', 'office' => 'कार्यालय · Office', 'agent' => 'एजेन्ट · Agent',
              'crew' => 'चालक · Crew', 'nepal' => 'नेपाल डेस्क · Nepal desk'];
    $badLabel = array_filter($labels, static fn(string $l, string $k): bool => isset($short[$k]) ? $l !== $short[$k] : preg_match('/^\p{Devanagari}.* · [A-Za-z]/u', $l) !== 1, ARRAY_FILTER_USE_BOTH);
    $ok($labels !== [] && $badLabel === [], '…labels: सबै · All, निर्देशक / प्रबन्धक · Admin, कार्यालय · Office, एजेन्ट · Agent, चालक · Crew, नेपाल डेस्क · Nepal desk', json_encode($labels, JSON_UNESCAPED_UNICODE));
    $chip = array_combine($f[1] ?: ['x'], array_map('intval', $f[4] ?: [0])) ?: [];
    $nRows = preg_match_all('/<li class="cp-row" data-id="\d+" data-g="(\w+)" data-ph="([01])"/', $h, $rw);
    $byG = array_count_values($rw[1]);
    $chipOk = $nRows > 0 && ($chip['all'] ?? -1) === $nRows;
    foreach (array_keys(ApTpl::ROLE_DESIGNS) as $gk) {
        $chipOk = $chipOk && ($chip[$gk] ?? -1) === ($byG[$gk] ?? 0);
    }
    $ok($chipOk && array_diff(array_keys($byG), array_keys(ApTpl::ROLE_DESIGNS)) === [],
        "every chip's count is the number of rows it shows ($nRows rows), every row in one of the five groups", json_encode($chip) . ' rows ' . json_encode($byG));
    $ok(!str_contains($h, 'data-np='), '…no separate Nepal flag: the group is ApTpl::roleGroup(), what really prints');
    $ok(str_contains($h, 'id="cpQ"') && str_contains($h, 'placeholder="नाम, कोड वा फोन · Name, code or phone"'), 'search box: name, code or phone');
    $ok((bool) preg_match('#<div class="cp-head">\s*<label class="cp-c cp-hall"><input type="checkbox" id="cpAll" aria-label="देखिएका सबै छान्नुहोस् · Select all shown">#u', $h)
        && str_contains($h, 'देखिएका सबै · Select all shown'), 'select-all for the rows shown: the header row\'s first cell');
    $cols = ['क्रम · Order', 'नाम · Name', 'भूमिका · डिजाइन · Role · design', 'कोड · Code', 'फोटो · Photo'];
    $ok(array_filter($cols, static fn(string $c): bool => !str_contains($h, '>' . $c . '</span>')) === [], 'column headers: ' . implode(' | ', $cols));
    $ok(str_contains($h, 'छानिएका माथि · Selected to top'), '"छानिएका माथि · Selected to top" button');
    $ok((bool) preg_match('#<button type="button" class="btn cp-go" id="cpGo" disabled[^>]*>.*?क्रमअनुसार प्रिन्ट · Print in this order</button>#su', $h)
        && str_contains($h, 'पहिले कम्तीमा एक जना छान्नुहोस् · Pick at least one person first.'), 'main button "क्रमअनुसार प्रिन्ट · Print in this order", off with its reason until someone is picked');
    $ok((bool) preg_match('#<button type="button" class="btn ghost cp-pdf" id="cpPdf" disabled[^>]*>.*?PDF डाउनलोड · Download PDF</button>#su', $h)
        && str_contains($h, 'choose "Save as PDF" there'), 'secondary button "PDF डाउनलोड · Download PDF", off until someone is picked, says how the PDF is made');
    $ok(str_contains($h, "'/admin/team-print.php?what=' + w + ids.map(") && str_contains($h, "'&ids%5B%5D='")
        && str_contains($h, "'&ready=1' + (pdf ? '&pdf=1' : '')"), 'the team-print.php URL builder (what + ids[] in order, ready=1, pdf=1 for the PDF)');
    $ok(str_contains($h, "var KEY = 'shg:cardprint:v1'") && str_contains($h, 'localStorage.setItem(KEY'), 'order + picks kept in localStorage shg:cardprint:v1');
    $ok(str_contains($h, '<h2 id="cpSumH">प्रिन्ट सारांश · Print summary</h2>') && str_contains($h, '<span id="cpN">0</span> जना · people'),
        'summary card "प्रिन्ट सारांश · Print summary", selected as "N जना · people"');
    $ok(str_contains($h, 'id="cpSvc"') && str_contains($h, 'id="cpSid"') && str_contains($h, '<span class="cp-tc">10 / पाना · 10 per sheet</span>')
        && str_contains($h, '<span class="cp-tc">9 / पाना · 9 per sheet</span>') && str_contains($h, 'अगाडि + पछाडि'),
        'A4 tiles per kind: visiting 10 / ID 9 per sheet of paper (short captions), the both-sides note says front + back');
    $sumAt = strpos($h, '<h2 id="cpSumH">');
    $pos = static fn(string $needle): int => ($sumAt !== false && ($q = strpos($h, $needle, $sumAt)) !== false) ? $q : -1;
    $seq = [$pos('id="cpSvc"'), $pos('id="cpNoPh"'), $pos('प्रिन्ट क्रम: सूचीको क्रम'), $pos('id="cpGo"'), $pos('id="cpPdf"'), $pos('id="cpCap"'), $pos('अगाडि + पछाडि'), $pos('id="cpPdfT"')];
    $sorted = $seq;
    sort($sorted);
    $ok(!in_array(-1, $seq, true) && $seq === $sorted,
        'summary in the canvas order: tiles, warnings, print-order caption, Print, PDF; then the 90 cap, duplex and PDF notes below the buttons', json_encode($seq));
    $ok((bool) preg_match('#<div class="cp-act">\s*<button type="button" class="btn cp-go" id="cpGo"#u', $h)
        && str_contains($h, '.cp-act{position:sticky;bottom:0;'), '…Print + PDF sit in a sticky foot of the side box (in view on a 1366 x 768 laptop even with warnings)');
    $ok(str_contains($h, 'id="cpNoPh"') && str_contains($h, 'उनीहरूको कार्ड पछि बन्छ, बाँकी अहिले प्रिन्ट हुन्छ') && str_contains($h, 'the rest print now')
        && !str_contains($h, 'their cards print with initials'), 'no-photo rule: they wait, the rest print now (no more initials cards from this page)');
    $ok(str_contains($h, 'प्रिन्ट क्रम: सूचीको क्रम (१ पहिले) · Print order: the list order (1 first).'), 'print-order caption above the button');
    if ($auto) {
        $ok(!str_contains($h, 'id="cpRoleOff"') && str_contains($h, 'डिजाइन # भूमिकाअनुसार आफैं छानिन्छ'), 'role designs ON: footnote "डिजाइन # भूमिकाअनुसार आफैं छानिन्छ", no "designs off" warning');
    } else {
        $skip++;
        echo "  SKIP  ap_card_classic is on here, so role designs cannot be switched on\n";
    }
    $ok(str_contains($h, 'एकपटकमा बढीमा 90 जना · At most 90 people per print.'), 'the 90-person cap message');
    preg_match_all('/<[a-z]+\b[^>]*\bclass="(?:[^"]*\s)?cp-bar(?:\s[^"]*)?"[^>]*>/', $h, $bars);
    $ok($bars[0] !== [] && array_filter($bars[0], static fn(string $t): bool => !str_contains($t, 'data-adm-bottom-bar')) === [],
        'the phone bottom bar carries data-adm-bottom-bar (' . count($bars[0]) . ' bar)', implode(' ', $bars[0]));
    $ok($bars[0] !== [] && str_contains($bars[0][0], ' hidden'), '…and starts hidden (only a narrow screen shows it, so the AI link stays on desktop)');
    $ok((bool) preg_match('/\.cp-bar\{position:sticky;bottom:0;z-index:(\d+)/', $h, $zm) && (int) $zm[1] > 34, '…sticky, painted above the 🤖 AI link band (z-index > 34)');
    $own = preg_match('#<div class="cp-wrap">.*?/\*cp-core-end\*/.*?</script>#s', $h, $om) === 1 ? $om[0] : '';   // the page's own part, not the shared footer
    $ok($own !== '' && preg_match('/[\x{1F300}-\x{1FAFF}\x{2600}-\x{27BF}]/u', $own) !== 1, 'no emoji icons in the page itself (inline stroke SVG)');
    $wrapAt = strpos($h, '<div class="cp-wrap">');
    $styleAt = $wrapAt !== false ? strrpos(substr($h, 0, $wrapAt), '<style>') : false;
    $css = $styleAt !== false ? substr($h, $styleAt, $wrapAt - $styleAt) : '';
    preg_match_all('/font-size:\s*([\d.]+)px|font:\s*(?:\d+\s+)?([\d.]+)px/', $css, $fz);
    $sizes = array_map('floatval', array_filter(array_merge($fz[1], $fz[2]), static fn(string $v): bool => $v !== ''));
    $ok($css !== '' && $sizes !== [] && min($sizes) >= 14, 'the page\'s own style: no text under 14 px (owner rule; smallest ' . ($sizes !== [] ? min($sizes) : '?') . ' px)');
    $ok(!str_contains($own . $css, 'data-keep-size'), '…and no data-keep-size escape anywhere in it');
    /* the canvas's six columns must be reachable inside the shell: .wrap max 1150 px - 2 x 26 px padding = 1098 px page (read from the shell CSS),
       minus the summary column and the gap = the widest list; the "medium" container query must start below that */
    $page = preg_match('/(?<![\w-])\.wrap\{margin-left:\d+px;padding:\d+px (\d+)px;max-width:(\d+)px/', $h, $wm) === 1 ? (int) $wm[2] - 2 * (int) $wm[1] : 1098;
    $wrapMax = preg_match('/\.cp-grid\{display:grid;grid-template-columns:minmax\(0,1fr\) (\d+)px;gap:(\d+)px/', $css, $gm) === 1 ? $page - (int) $gm[1] - (int) $gm[2] : 0;
    $medAt = preg_match('/@container cplist \(max-width:(\d+)px\)\{\s*\.cp-head,\.cp-row\{grid-template-columns:([^;]+);/', $css, $cm) === 1 ? (int) $cm[1] : 99999;
    $full = preg_match('/\.cp-head,\.cp-row\{display:grid;grid-template-columns:([^;]+);/', $css, $fm) === 1 ? $fm[1] : '';
    $tracks = $full !== '' ? preg_split('/\s+(?![^(]*\))/', trim($full)) : [];
    $fixed = array_sum(array_map(static fn(string $t): int => preg_match('/^(\d+)px$/', $t, $tm) === 1 ? (int) $tm[1] : 0, $tracks));
    $ok($wrapMax > 0 && $medAt < $wrapMax && count($tracks) === 6 && $fixed + 5 * 8 + 26 + 200 <= $medAt + 1,
        'the six-column table (with कोड · Code) is reachable: widest list ' . $wrapMax . ' px > medium breakpoint ' . $medAt . ' px, and its fixed tracks + gaps leave >= 200 px for name + role',
        'tracks ' . $full . ' / medium ' . $medAt . ' / list ' . $wrapMax);
    $photoW = static fn(string $tpl): int => preg_match('/(\d+)px$/', trim($tpl), $pm) === 1 ? (int) $pm[1] : 0;
    $ok($photoW($full) >= 156 && $photoW($cm[2] ?? '') >= 156 && (bool) preg_match('/\.cp-tag\{[^}]*white-space:nowrap/', $css)
        && !str_contains($h, '<span class="cp-tag warn"><svg'),
        '"फोटो छैन · No photo" stays one pill line: photo column >= 156 px in both tables, .cp-tag nowrap, no icon in the warn pill (as the canvas)');
    $ok(preg_match_all('#<span class="cp-g" title="[^"]+"><i class="cp-dot d\d" aria-hidden="true"></i><span>([^<]+)</span></span>#u', $h, $gm2) > 0
        && array_diff(array_unique($gm2[1]), ['एडमिन · Admin', 'कार्यालय · Office', 'एजेन्ट · Agent', 'चालक · Crew', 'नेपाल · Nepal']) === [],
        'row role cell: a short bilingual word (the full chip name stays in the title)', json_encode(array_values(array_unique($gm2[1] ?? [])), JSON_UNESCAPED_UNICODE));
    $ok(preg_match_all('/<button type="button" class="cp-mv" data-dir="(-1|1)" aria-label="[^"]+"/', $h) === 2 * $nRows, 'every row: up + down buttons with an aria-label');
    $ok(str_contains($h, '.cp-mv{display:grid;place-items:center;width:44px;height:44px'), '…44 px touch targets');

    echo "\n2. Fixture people\n";
    $des = static fn(string $row): string => preg_match('#<span class="cp-des" title="[^"]*">([^<]*)</span>#u', $row, $dm) === 1 ? $dm[1] : '';
    $r = $rowOf($h, $np);
    $ok($r !== '' && str_contains($r, 'data-g="agent"') && str_contains($r, 'data-ph="0"') && str_contains($r, 'फोटो छैन · No photo'),
        'active agent without a photo: listed, Agent group, "फोटो छैन · No photo"', $r);
    if ($auto) {
        $ok($des($r) === '#' . $no('agent') && str_contains($r, 'title="' . Security::e(ApTpl::label((string) ApTpl::ROLE_DESIGNS['agent']['tpl'])) . '"'),
            '…a +977 agent prints the Agent design (#' . $no('agent') . '), named by ApTpl::label', $des($r));
    }
    $ok(str_contains($r, 'Mc1 Nepal Agent ' . $tag . ' &lt;i&gt;x&lt;/i&gt;') && !str_contains($h, '<i>x</i>'), '…the name is escaped');
    $ok(str_contains($r, '<code class="cp-c cp-cd">') && (bool) preg_match('#<code class="cp-c cp-cd">SHG-[^<]+</code>#', $h), '…a code cell in monospace (<code>; a new agent without a number shows —, coded people their SHG- code)');
    $r = $rowOf($h, $staff);
    $ok($r !== '' && str_contains($r, 'data-g="office"') && str_contains($r, 'data-ph="1"') && str_contains($r, 'तयार · Ready'),
        'counter with a real photo file: Office group, "तयार · Ready"', $r);
    if ($auto) {
        $ok($des($r) === '#' . $no('office'), '…prints the Office design (#' . $no('office') . ')', $des($r));
    }
    $r = $rowOf($h, $gone);
    $ok($r !== '' && str_contains($r, 'data-ph="0"') && str_contains($r, 'फोटो छैन · No photo'), 'counter whose photo file is missing: "No photo" (the file is checked, not just the path)', $r);
    $r = $rowOf($h, $mgr);
    $ok($r !== '' && str_contains($r, 'data-g="lead"') && (!$auto || $des($r) === '#' . $no('lead')), 'manager: Director / Admin group' . ($auto ? ', design #' . $no('lead') : ''), $r);
    $r = $rowOf($h, $sup);
    $ok($r !== '' && str_contains($r, 'data-g="nepal"') && (!$auto || $des($r) === '#' . $no('nepal')), 'support login (India): Nepal desk group' . ($auto ? ', design #' . $no('nepal') : ''), $r);
    $r = $rowOf($h, $npc);
    $ok($r !== '' && str_contains($r, 'data-g="' . ($hasCc ? 'nepal' : 'office') . '"'),
        $hasCc ? '+977 counter (Nepal profile): Nepal desk group, as ApTpl::roleGroup() prints it' : 'counter (no country_code column here): Office group', $r);
    if ($studioOk) {
        $r = $rowOf($h, $std);
        $ok($r !== '' && $des($r) === 'Studio · ' . Security::e(ApTpl::label('corp')) && !str_starts_with($des($r), '#'),
            'a saved Card Studio design wins: "Studio · ' . ApTpl::label('corp') . '", not a role #', $des($r));
    } else {
        $skip++;
        echo "  SKIP  ap_card_design table missing - no Studio fixture\n";
    }
    $ok($rowOf($h, $off) === '' && !str_contains($h, 'Mc1 Inactive ' . $tag), 'an inactive login is not listed');
    $ok($rowOf($h, $susp) === '' && !str_contains($h, 'Mc1 Suspended ' . $tag), 'a suspended person is not listed');
    if ($auto) {
        $okPick = true;
        foreach (['lead' => $mgr, 'office' => $staff, 'agent' => $np, 'nepal' => $sup] as $gk => $mid) {
            $pk = ApTpl::pick((array) AgentPro::member($mid, false), '');
            $okPick = $okPick && is_array($pk) && $pk['tpl'] === ApTpl::ROLE_DESIGNS[$gk]['tpl'];
        }
        $ok($okPick, 'in-process ApTpl::pick() draws the same design the page names (lead / office / agent / nepal fixtures)');
    }

    echo "\n2b. Role designs OFF\n";
    Settings::set($KEY, false, 'bool', 'agentpro');
    $h0 = $child(['admin' => $super]);
    $ofc = (string) (ApCard::ID_STYLES[ApCard::idStyle('')] ?? ApCard::idStyle(''));
    $ok($httpOf($h0) === 200 && !$phpErr($h0) && str_contains($h0, 'id="cpRoleOff"') && str_contains($h0, 'भूमिकाअनुसार डिजाइन बन्द छ')
        && str_contains($h0, '"' . Security::e($ofc) . '"'), 'the page says role designs are off and names the office default ("' . $ofc . '")');
    $r = $rowOf($h0, $mgr);
    $ok($r !== '' && $des($r) === Security::e($ofc) && str_contains($r, 'data-g="lead"'), '…a manager\'s row names the office default, no #', $des($r));
    if ($studioOk) {
        $ok(str_starts_with($des($rowOf($h0, $std)), 'Studio · '), '…a saved Studio design still wins');
    }
    Settings::set($KEY, true, 'bool', 'agentpro');

    echo "\n3. Who may open it\n";
    foreach (['manager' => true, 'accountant' => true, 'support' => false, 'agent' => false, 'viewer' => false] as $role => $in) {
        $o = $child(['admin' => $super, 'role' => $role]);
        $code = $httpOf($o);
        if ($in) {
            $ok($code === 200 && str_contains($o, 'id="cpList"') && !$phpErr($o), "$role: opens the page", 'HTTP ' . $code . ' ' . mb_substr(trim(strip_tags($o)), 0, 200));
        } else {
            $ok(!str_contains($o, 'id="cpList"') && !str_contains($o, 'Mc1 Photo Staff') && ($code === 403 || $code === 302) && !$phpErr($o),
                "$role: refused (HTTP $code), no list", mb_substr(trim(strip_tags($o)), 0, 200));
        }
    }
    $o = $child(['admin' => $super, 'role' => 'support']);
    $ok($httpOf($o) === 403 && str_contains($o, 'You do not have permission to print cards.'), 'support: HTTP 403 with the bilingual reason');

    echo "\n4. Menu and the Team -> Cards link\n";
    $navOut = $child(['admin' => $super, 'mode' => 'nav']);
    $nav = json_decode($navOut, true);
    $ok(is_array($nav), 'menu read', mb_substr($navOut, 0, 300));
    $items = (array) ($nav['nav'] ?? []);
    $hrefs = array_column($items, 'href');
    $iCards = array_search('agent-cards.php', $hrefs, true);
    $iPrint = array_search('card-print.php', $hrefs, true);
    // admin_nav() lifts what this person opens most inside a trunk (OpsHub::score), so the order is read from the source list
    $guardSrc = (string) file_get_contents(dirname(__DIR__) . '/admin/_guard.php');
    $ok($iCards !== false && $iPrint !== false
        && (bool) preg_match("/\\['href' => 'agent-cards\\.php',[^\\n]*\\n\\s*\\['href' => 'card-print\\.php',/", $guardSrc),
        'admin_nav(): card-print.php listed (super-admin), declared right after Card Studio', json_encode([$iCards, $iPrint]));
    $row = $iPrint !== false ? $items[$iPrint] : [];
    $ok(($row['label'] ?? '') === '🖨 कार्ड प्रिन्ट · Card print' && ($row['perm'] ?? '') === 'staff.manage'
        && $iCards !== false && ($row['section'] ?? '') === $items[$iCards]['section'] && ($row['icon'] ?? '') === $items[$iCards]['icon'],
        '…label "🖨 कार्ड प्रिन्ट · Card print", staff.manage, same section and icon as Card Studio', json_encode($row, JSON_UNESCAPED_UNICODE));
    $ok(in_array('card-print.php', (array) ($nav['tab'] ?? []), true) && in_array('agent-cards.php', (array) ($nav['tab'] ?? []), true),
        'RoleMenu: in the People -> Agents & staff tab with Card Studio');
    $ok(($nav['labels'] ?? null) === ['कार्ड प्रिन्ट', 'Card print'], "RoleMenu::pageLabels(): ['कार्ड प्रिन्ट', 'Card print']");
    $t = $child(['admin' => $super, 'page' => 'team.php', 'get' => ['tab' => 'cards']]);
    $link = strpos($t, 'href="/admin/card-print.php"');
    $form = strpos($t, 'action="/admin/team-print.php"');
    $ok($link !== false && str_contains($t, 'नयाँ: कार्ड प्रिन्ट लाइन — क्रम मिलाएर छाप्नुहोस् · New: card print queue, print in your order →') && $form !== false && $link < $form,
        'Team -> Cards: the bilingual "नयाँ: कार्ड प्रिन्ट लाइन · New: card print queue" link at the top, before the old form', 'HTTP ' . $httpOf($t));
    $ok(str_contains($t, 'Print cards on A4') && str_contains($t, 'name="ids[]"') && !$phpErr($t), '…the old print form is still there, no PHP warning');

    echo "\n5. The page's own JS (node)\n";
    $src = (string) file_get_contents(dirname(__DIR__) . '/admin/card-print.php');
    $core = preg_match('#/\*cp-core\*/(.*?)/\*cp-core-end\*/#s', $src, $cm) === 1 ? $cm[1] : '';
    $ok($core !== '' && !str_contains($core, 'document') && !str_contains($core, 'window'), 'the pure block (/*cp-core*/) has no DOM in it');
    $node = trim((string) shell_exec(PHP_OS_FAMILY === 'Windows' ? 'where node 2>NUL' : 'command -v node 2>/dev/null'));
    $node = $node !== '' ? strtok($node, "\r\n") : '';
    if ($node === '' || $core === '') {
        $skip++;
        echo "  SKIP  node is not installed - the JS block was not run\n";
    } else {
        $js = $core . <<<'JS'

var res = [];
function t(name, got, want) { var g = JSON.stringify(got), w = JSON.stringify(want); res.push({ name: name, ok: g === w, got: g, want: w }); }
t('sheets: nobody -> 0', CP.sheets(0, 'all'), { id: 0, vc: 0, total: 0, pages: 0 });
t('sheets: 1 person, both -> 1 ID + 1 visiting = 2 sheets of paper (4 printed sides)', CP.sheets(1, 'all'), { id: 1, vc: 1, total: 2, pages: 4 });
t('sheets: 9 ID -> 1 sheet', CP.sheets(9, 'id').total, 1);
t('sheets: 10 ID -> 2 sheets', CP.sheets(10, 'id').total, 2);
t('sheets: 10 visiting -> 1 sheet', CP.sheets(10, 'vc'), { id: 0, vc: 1, total: 1, pages: 2 });
t('sheets: 11 visiting -> 2 sheets', CP.sheets(11, 'vc'), { id: 0, vc: 2, total: 2, pages: 4 });
t('sheets: 90 both -> 10 ID + 9 visiting = 19 sheets (38 sides)', CP.sheets(90, 'all'), { id: 10, vc: 9, total: 19, pages: 38 });
t('merge: saved order kept, gone ids dropped, newcomers after', CP.merge([3, 7, '1'], [1, 2, 3]), [3, 1, 2]);
t('merge: nothing saved -> server order', CP.merge(null, [4, 5]), [4, 5]);
t('move up', CP.move([1, 2, 3, 4], 3, -1), [1, 3, 2, 4]);
t('move down', CP.move([1, 2, 3, 4], 2, 1), [1, 3, 2, 4]);
t('move up past a hidden row', CP.move([1, 2, 3, 4], 3, -1, { 1: 1, 3: 1, 4: 1 }), [3, 1, 2, 4]);
t('move down past a hidden row', CP.move([1, 2, 3, 4], 1, 1, { 1: 1, 3: 1 }), [2, 3, 1, 4]);
t('move: the first row cannot go up', CP.move([1, 2], 1, -1), [1, 2]);
t('move: the last row cannot go down', CP.move([1, 2], 2, 1), [1, 2]);
t('selected to top keeps both groups in order', CP.selectedFirst([1, 2, 3, 4], { 3: 1, 1: 1 }), [1, 3, 2, 4]);
t('print ids: the selected, in list order', CP.printIds([5, 4, 3], { 3: 1, 5: 1 }), [5, 3]);
t('print ids: a selected person without a photo waits', CP.printIds([5, 4, 3], { 3: 1, 5: 1, 4: 1 }, { 5: 1, 3: 1 }), [5, 3]);
t('print ids: nobody with a photo -> nothing to print', CP.printIds([5, 4], { 5: 1, 4: 1 }, {}), []);
var many = [], all = {}; for (var i = 1; i <= 100; i++) { many.push(i); all[i] = 1; }
t('print ids: never more than 90', CP.printIds(many, all).length, 90);
t('print ids: never more than 90 (all with a photo)', CP.printIds(many, all, all).length, 90);
t('cap is 90, 9 ID / 10 visiting per sheet', [CP.CAP, CP.PER.id, CP.PER.vc], [90, 9, 10]);
t('url', CP.url('id', [5, 3]), '/admin/team-print.php?what=id&ids%5B%5D=5&ids%5B%5D=3&ready=1');
t('url: PDF', CP.url('id', [5, 3], true), '/admin/team-print.php?what=id&ids%5B%5D=5&ids%5B%5D=3&ready=1&pdf=1');
t('url: unknown what -> all', CP.url('x<y', [1]), '/admin/team-print.php?what=all&ids%5B%5D=1&ready=1');
process.stdout.write(JSON.stringify(res));
JS;
        $tmp = tempnam(sys_get_temp_dir(), 'mc1cp') . '.js';
        file_put_contents($tmp, $js);
        $out = (string) shell_exec(escapeshellarg($node) . ' ' . escapeshellarg($tmp) . ' 2>&1');
        @unlink($tmp);
        $res = json_decode($out, true);
        $ok(is_array($res) && $res !== [], 'node ran the block', mb_substr($out, 0, 300));
        foreach ((array) $res as $x) {
            $ok(!empty($x['ok']), 'js: ' . $x['name'], 'got ' . $x['got'] . ' want ' . $x['want']);
        }
    }
    parse_str('what=id&ids%5B%5D=5&ids%5B%5D=3&ready=1&pdf=1', $q);
    $ok(($q['what'] ?? '') === 'id' && ($q['ids'] ?? null) === ['5', '3'] && ($q['ready'] ?? '') === '1' && ($q['pdf'] ?? '') === '1',
        'the URL reads back in PHP as ids[] = [5, 3], same order (team-print.php keeps it), ready=1, pdf=1');

    echo "\n6. admin/team-print.php (the sheets)\n";
    $tp = static function (array $get) use ($child, $super, &$printed): string {
        $printed[] = implode(',', array_map('intval', (array) ($get['ids'] ?? [])));
        return $child(['admin' => $super, 'page' => 'team-print.php', 'get' => $get]);
    };
    $nS = 'Mc1 Photo Staff ' . $tag;
    $nM = 'Mc1 Manager ' . $tag;
    $at = static function (string $out, string $name): int {
        $p = stripos($out, $name);
        return $p === false ? -1 : $p;
    };
    $a = $tp(['what' => 'id', 'ids' => [$staff, $mgr]]);
    $b = $tp(['what' => 'id', 'ids' => [$mgr, $staff]]);
    $ok($httpOf($a) === 200 && $httpOf($b) === 200 && !$phpErr($a) && substr_count($a, 'class="sheet"') === 2,
        'ID sheets for two people: HTTP 200, front + back sheet', 'HTTP ' . $httpOf($a) . ' ' . mb_substr(trim(strip_tags($a)), 0, 300));
    $ok($at($a, $nS) >= 0 && $at($a, $nM) > $at($a, $nS) && $at($b, $nS) > $at($b, $nM) && $at($b, $nM) >= 0,
        'the sheets follow the ids[] order (staff, manager / manager, staff)', json_encode([$at($a, $nS), $at($a, $nM), $at($b, $nS), $at($b, $nM)]));
    if ($auto) {
        $ok(str_contains($a, 'भूमिकाअनुसार ५ डिजाइन · By role (5 designs)'), 'role designs ON: the sheet says "भूमिकाअनुसार ५ डिजाइन · By role (5 designs)"');
    }
    $ok(!str_contains($a, 'Save as PDF') && !str_contains($a, 'pdf-autoprint'), 'without pdf=1: no PDF note, no automatic print window');
    $c = $tp(['what' => 'id', 'ids' => [$np, $staff, $gone], 'ready' => '1']);
    $ok($httpOf($c) === 200 && $at($c, $nS) >= 0 && $at($c, 'Mc1 Nepal Agent ' . $tag) < 0 && $at($c, 'Mc1 Missing Photo ' . $tag) < 0,
        'ready=1: people without a photo (or whose file is gone) are left out, the rest print', 'HTTP ' . $httpOf($c));
    $d = $tp(['what' => 'id', 'ids' => [$np, $gone], 'ready' => '1']);
    $ok($httpOf($d) === 400 && str_contains($d, 'Nobody picked has a photo yet') && str_contains($d, 'छानिएका कसैको फोटो छैन'),
        'ready=1 with nobody ready: HTTP 400 "छानिएका कसैको फोटो छैन … Nobody picked has a photo yet"', 'HTTP ' . $httpOf($d) . ' ' . mb_substr(trim(strip_tags($d)), 0, 200));
    $e2 = $tp(['what' => 'id', 'ids' => [$np]]);
    $ok($httpOf($e2) === 200 && $at($e2, 'Mc1 Nepal Agent ' . $tag) >= 0, 'without ready=1 (Team -> Cards form): a person without a photo still prints (initials)');
    $g = $tp(['what' => 'vc', 'ids' => [$staff], 'ready' => '1', 'pdf' => '1']);
    $bodyEnd = strripos($g, '</body>');
    $noteAt = strpos($g, 'class="pdf-note"');
    $ok($httpOf($g) === 200 && !$phpErr($g) && str_contains($g, 'प्रिन्ट झ्यालमा "Save as PDF" छान्नुहोस्') && str_contains($g, 'Save as PDF')
        && str_contains($g, '/*pdf-autoprint*/') && str_contains($g, 'window.print();') && $noteAt !== false && $bodyEnd !== false && $noteAt < $bodyEnd,
        'pdf=1: the "Save as PDF" note (Nepali · English) and the automatic print window, inside the page', 'HTTP ' . $httpOf($g));
    $ok(str_contains($g, '@media print{.pdf-note{display:none!important}}'), '…the note itself never prints');
} finally {
    try {
        Database::delete('settings', 'skey = :k', ['k' => $KEY]);
        if (is_array($wasRow)) { Database::insert('settings', $wasRow); }
    } catch (Throwable $sx) {
        echo "  !! could not put $KEY back: " . $sx->getMessage() . "\n";
    }
    Settings::flush();
    foreach ($made as $id) {
        foreach (['ap_card_design', 'ap_members', 'admin_profiles', 'admin_sessions'] as $t) {
            try { Database::delete($t, 'admin_id = :a', ['a' => $id]); } catch (Throwable $tx) { /* table not there */ }
        }
        try { Database::delete('audit_logs', "entity_type = 'admin' AND entity_id = :a AND action = 'agentpro.card_design'", ['a' => (string) $id]); } catch (Throwable $tx) {}
        Database::delete('admins', 'id = :i', ['i' => $id]);
        foreach (glob((defined('TICKET_PATH') ? TICKET_PATH : sys_get_temp_dir()) . '/apcard/m' . $id . '-*') ?: [] as $cf) { @unlink($cf); }
    }
    foreach (array_unique($printed) as $pe) {
        try { Database::delete('audit_logs', "entity_type = 'admin' AND entity_id = :e AND action = 'agentpro.cards_printed'", ['e' => $pe]); } catch (Throwable $tx) {}
    }
    if (is_file($photoAbs)) { @unlink($photoAbs); }
    if ($madeDir) { @rmdir(dirname($photoAbs)); }
    if ($navUse === null) {
        Database::delete('kv_store', "kscope = 'nav_use' AND kkey = :k", ['k' => (string) $super]);
    } else {
        Database::query("UPDATE kv_store SET kvalue = :v WHERE kscope = 'nav_use' AND kkey = :k", ['v' => $navUse['kvalue'], 'k' => (string) $super]);
    }
    $left = $made === [] ? 0 : (int) Database::scalar('SELECT COUNT(*) FROM admins WHERE username LIKE :u', ['u' => $tag . '\_%'], 0);
    $now = Database::fetch('SELECT * FROM settings WHERE skey = :k', ['k' => $KEY]);
    $back = $wasRow === null ? $now === null : ($now !== null && (string) $now['svalue'] === (string) $wasRow['svalue']);
    echo "\n  cleanup: " . count($made) . ' fixture logins removed' . ($left > 0 ? " ($left LEFT!)" : '') . ', photo file ' . (is_file($photoAbs) ? 'LEFT!' : 'removed')
        . ", $KEY " . ($back ? 'put back' : 'NOT put back!') . "\n";
    if (!$back) { $fail++; }
}

echo "\n  $pass passed, $fail failed" . ($skip > 0 ? ", $skip skipped" : '') . "\n\n";
exit($fail > 0 ? 1 : 0);
