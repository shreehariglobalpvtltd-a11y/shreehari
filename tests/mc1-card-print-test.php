<?php
/**
 * =====================================================================
 *  mc1-card-print-test.php — admin/card-print.php (3 Dec 2026, mc1):
 *  "कार्ड प्रिन्ट · Card print", many people's cards on A4 in the
 *  office's own order.
 *
 *    1. the page, rendered in its own PHP process as a super-admin:
 *       no PHP warning, the what-to-print choice (both by default), the
 *       role chips with honest counts, the search box, the list, the
 *       print button (off until someone is picked), the team-print.php
 *       URL builder, localStorage key shg:cardprint:v1, a bottom bar
 *       only with data-adm-bottom-bar, no emoji in the page's own part;
 *    2. fixture people (made here, removed at the end): an active
 *       Nepal agent without a photo, a counter with a real photo file, a
 *       counter whose photo file is missing, a manager, an inactive and
 *       a suspended person - right group / Nepal / photo flags, the last
 *       two not listed, names escaped;
 *    3. who may open it: super-admin, manager, accountant (commissions.
 *       view) yes; support / agent no (403 or the login door);
 *    4. the menu: admin_nav() row right after Card Studio, the People ->
 *       Agents & staff hub tab, the page's Nepali · English name; the
 *       Team -> Cards tab links here and keeps its own print form;
 *    5. the page's pure JS (sheet maths, order merge, up / down past
 *       hidden rows, selected-to-top, the 90 cap, the URL) run in node
 *       (SKIP when node is not installed); the URL parses back in PHP to
 *       the same ids in the same order.
 *
 *  Writes: the fixture admins / admin_profiles rows and one photo file,
 *  all removed; the super-admin's recent-pages row (kv_store nav_use) is
 *  put back as found.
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

    echo "\n1. The page as a super-admin\n";
    $h = $child(['admin' => $super]);
    $ok($httpOf($h) === 200 && str_contains($h, '</html>'), 'renders, HTTP 200', 'HTTP ' . $httpOf($h) . ' ' . mb_substr(trim(strip_tags($h)), 0, 300));
    $ok(!$phpErr($h), 'no PHP warning / notice / error on the page', mb_substr(trim(strip_tags($h)), 0, 300));
    $ok(str_contains($h, '<h1>कार्ड प्रिन्ट · Card print</h1>'), 'title "कार्ड प्रिन्ट · Card print"');
    preg_match_all('/<input type="radio" name="cpw" value="(\w+)"( checked)?>/', $h, $w);
    $ok($w[1] === ['vc', 'id', 'all'] && $w[2] === ['', '', ' checked'], 'what to print: भिजिटिङ / ID / दुबै, "Both" picked by default',
        json_encode($w[1]) . ' ' . json_encode($w[2]));
    $ok(str_contains($h, '>भिजिटिङ · Visiting<') && str_contains($h, '>दुबै · Both<'), '…labels Nepali first');
    preg_match_all('/<input type="radio" name="cpf" value="(\w+)"( checked)?><span>([^<]+)<small>(\d+)<\/small>/u', $h, $f);
    $ok($f[1] === ['all', 'agent', 'staff', 'crew', 'admin', 'np'] && $f[2][0] === ' checked', 'role chips: सबै / एजेन्ट / स्टाफ / चालक / एडमिन / नेपाल, "All" on', json_encode($f[1]));
    $ok(isset($f[3][5]) && trim($f[3][5]) === 'नेपाल · Nepal' && trim($f[3][3]) === 'चालक · Crew', '…Nepali first, short English after " · "');
    $chip = array_combine($f[1] ?: ['x'], array_map('intval', $f[4] ?: [0])) ?: [];
    $nRows = preg_match_all('/<li class="cp-row" data-id="\d+" data-g="(\w+)" data-np="([01])" data-ph="([01])"/', $h, $rw);
    $byG = array_count_values($rw[1]);
    $ok($nRows > 0 && ($chip['all'] ?? -1) === $nRows && ($chip['np'] ?? -1) === count(array_keys($rw[2], '1', true))
        && ($chip['agent'] ?? -1) === ($byG['agent'] ?? 0) && ($chip['staff'] ?? -1) === ($byG['staff'] ?? 0)
        && ($chip['crew'] ?? -1) === ($byG['crew'] ?? 0) && ($chip['admin'] ?? -1) === ($byG['admin'] ?? 0),
        "every chip's count is the number of rows it shows ($nRows rows)", json_encode($chip) . ' rows ' . json_encode($byG));
    $ok(str_contains($h, 'id="cpQ"') && str_contains($h, 'placeholder="नाम, कोड वा फोन · Name, code or phone"'), 'search box: name, code or phone');
    $ok(str_contains($h, 'id="cpAll"') && str_contains($h, 'देखिएका सबै · Select all shown'), 'select-all for the rows shown');
    $ok(str_contains($h, 'छानिएका माथि · Selected to top'), '"छानिएका माथि · Selected to top" button');
    $ok((bool) preg_match('#<button type="button" class="btn cp-go" id="cpGo" disabled[^>]*>.*?क्रमअनुसार प्रिन्ट · Print in this order</button>#su', $h)
        && str_contains($h, 'पहिले कम्तीमा एक जना छान्नुहोस् · Pick at least one person first.'), 'main button "क्रमअनुसार प्रिन्ट · Print in this order", off with its reason until someone is picked');
    $ok(str_contains($h, "'/admin/team-print.php?what=' + w + ids.map(") && str_contains($h, "'&ids%5B%5D='"), 'the team-print.php URL builder (what + ids[] in order)');
    $ok(str_contains($h, "var KEY = 'shg:cardprint:v1'") && str_contains($h, 'localStorage.setItem(KEY'), 'order + picks kept in localStorage shg:cardprint:v1');
    $ok(str_contains($h, 'अगाडि + पछाडि') && str_contains($h, '9 per sheet') && str_contains($h, '10 per sheet'), 'summary says front + back (अगाडि + पछाडि), 9 ID / 10 visiting per sheet');
    $ok(str_contains($h, 'id="cpNoPh"') && str_contains($h, 'their cards print with initials'), 'no-photo warning is there (shown by the script when such people are picked)');
    $ok(str_contains($h, 'एकपटकमा बढीमा 90 जना · At most 90 people per print.'), 'the 90-person cap message');
    preg_match_all('/<[a-z]+\b[^>]*\bclass="(?:[^"]*\s)?cp-bar(?:\s[^"]*)?"[^>]*>/', $h, $bars);
    $ok($bars[0] !== [] && array_filter($bars[0], static fn(string $t): bool => !str_contains($t, 'data-adm-bottom-bar')) === [],
        'the phone bottom bar carries data-adm-bottom-bar (' . count($bars[0]) . ' bar)', implode(' ', $bars[0]));
    $ok($bars[0] !== [] && str_contains($bars[0][0], ' hidden'), '…and starts hidden (only a narrow screen shows it, so the AI link stays on desktop)');
    $ok((bool) preg_match('/\.cp-bar\{position:sticky;bottom:0;z-index:(\d+)/', $h, $zm) && (int) $zm[1] > 34, '…sticky, painted above the 🤖 AI link band (z-index > 34)');
    $own = preg_match('#<div class="cp-wrap">.*?/\*cp-core-end\*/.*?</script>#s', $h, $om) === 1 ? $om[0] : '';   // the page's own part, not the shared footer
    $ok($own !== '' && preg_match('/[\x{1F300}-\x{1FAFF}\x{2600}-\x{27BF}]/u', $own) !== 1, 'no emoji icons in the page itself (inline stroke SVG)');
    $ok(preg_match_all('/<button type="button" class="cp-mv" data-dir="(-1|1)" aria-label="[^"]+"/', $h) === 2 * $nRows, 'every row: up + down buttons with an aria-label');
    $ok(str_contains($h, '.cp-mv{display:grid;place-items:center;width:44px;height:44px'), '…44 px touch targets');

    echo "\n2. Fixture people\n";
    $r = $rowOf($h, $np);
    $ok($r !== '' && str_contains($r, 'data-g="agent"') && str_contains($r, 'data-ph="0"') && str_contains($r, 'फोटो छैन · No photo'),
        'active agent without a photo: listed, agent, "फोटो छैन · No photo"', $r);
    $ok(str_contains($r, 'data-np="1"'), '…a +977 number counts as Nepal' . ($hasCc ? ' (and the Nepal profile)' : ''));
    $ok(str_contains($r, 'Mc1 Nepal Agent ' . $tag . ' &lt;i&gt;x&lt;/i&gt;') && !str_contains($h, '<i>x</i>'), '…the name is escaped');
    $ok(str_contains($r, '<code>') && (bool) preg_match('#<code>SHG-[^<]+</code>#', $h), '…a code cell in monospace (<code>; a new agent without a number shows —, coded people their SHG- code)');
    $r = $rowOf($h, $staff);
    $ok($r !== '' && str_contains($r, 'data-g="staff"') && str_contains($r, 'data-ph="1"') && str_contains($r, 'तयार · Ready') && str_contains($r, 'data-np="0"'),
        'counter with a real photo file: staff, "तयार · Ready", not Nepal', $r);
    $r = $rowOf($h, $gone);
    $ok($r !== '' && str_contains($r, 'data-ph="0"') && str_contains($r, 'फोटो छैन · No photo'), 'counter whose photo file is missing: "No photo" (the file is checked, not just the path)', $r);
    $r = $rowOf($h, $mgr);
    $ok($r !== '' && str_contains($r, 'data-g="admin"'), 'manager: in the Admin group', $r);
    $ok($rowOf($h, $off) === '' && !str_contains($h, 'Mc1 Inactive ' . $tag), 'an inactive login is not listed');
    $ok($rowOf($h, $susp) === '' && !str_contains($h, 'Mc1 Suspended ' . $tag), 'a suspended person is not listed');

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
    $ok($link !== false && str_contains($t, 'नयाँ: कार्ड प्रिन्ट लाइन — क्रम मिलाएर छाप्नुहोस् →') && $form !== false && $link < $form,
        'Team -> Cards: "नयाँ: कार्ड प्रिन्ट लाइन — क्रम मिलाएर छाप्नुहोस् →" at the top, before the old form', 'HTTP ' . $httpOf($t));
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
t('sheets: nobody -> 0', CP.sheets(0, 'all'), { id: 0, vc: 0, total: 0 });
t('sheets: 1 person, both -> 1 ID + 1 visiting, front + back = 4', CP.sheets(1, 'all'), { id: 1, vc: 1, total: 4 });
t('sheets: 9 ID -> 1 + 1 back', CP.sheets(9, 'id'), { id: 1, vc: 0, total: 2 });
t('sheets: 10 ID -> 2 + 2 back', CP.sheets(10, 'id'), { id: 2, vc: 0, total: 4 });
t('sheets: 10 visiting -> 1 + 1 back', CP.sheets(10, 'vc'), { id: 0, vc: 1, total: 2 });
t('sheets: 11 visiting -> 2 + 2 back', CP.sheets(11, 'vc'), { id: 0, vc: 2, total: 4 });
t('sheets: 90 both -> 10 ID + 9 visiting, x2 = 38', CP.sheets(90, 'all'), { id: 10, vc: 9, total: 38 });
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
var many = [], all = {}; for (var i = 1; i <= 100; i++) { many.push(i); all[i] = 1; }
t('print ids: never more than 90', CP.printIds(many, all).length, 90);
t('cap is 90, 9 ID / 10 visiting per sheet', [CP.CAP, CP.PER.id, CP.PER.vc], [90, 9, 10]);
t('url', CP.url('id', [5, 3]), '/admin/team-print.php?what=id&ids%5B%5D=5&ids%5B%5D=3');
t('url: unknown what -> all', CP.url('x<y', [1]), '/admin/team-print.php?what=all&ids%5B%5D=1');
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
    parse_str('what=id&ids%5B%5D=5&ids%5B%5D=3', $q);
    $ok(($q['what'] ?? '') === 'id' && ($q['ids'] ?? null) === ['5', '3'], 'the URL reads back in PHP as ids[] = [5, 3], same order (team-print.php keeps it)');
} finally {
    foreach ($made as $id) {
        Database::delete('admin_profiles', 'admin_id = :a', ['a' => $id]);
        Database::delete('admins', 'id = :i', ['i' => $id]);
    }
    if (is_file($photoAbs)) { @unlink($photoAbs); }
    if ($madeDir) { @rmdir(dirname($photoAbs)); }
    if ($navUse === null) {
        Database::delete('kv_store', "kscope = 'nav_use' AND kkey = :k", ['k' => (string) $super]);
    } else {
        Database::query("UPDATE kv_store SET kvalue = :v WHERE kscope = 'nav_use' AND kkey = :k", ['v' => $navUse['kvalue'], 'k' => (string) $super]);
    }
    $left = $made === [] ? 0 : (int) Database::scalar('SELECT COUNT(*) FROM admins WHERE username LIKE :u', ['u' => $tag . '\_%'], 0);
    echo "\n  cleanup: " . count($made) . ' fixture logins removed' . ($left > 0 ? " ($left LEFT!)" : '') . ', photo file ' . (is_file($photoAbs) ? 'LEFT!' : 'removed') . "\n";
}

echo "\n  $pass passed, $fail failed" . ($skip > 0 ? ", $skip skipped" : '') . "\n\n";
exit($fail > 0 ? 1 : 0);
