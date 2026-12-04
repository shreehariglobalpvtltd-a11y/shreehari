<?php
/**
 * =====================================================================
 *  mc1-home-test.php — 3 Dec 2026 (owner: big easy icons on the staff
 *  home launcher, admin/home.php; the Android "S Hari Manage" app is a
 *  TWA of this same page).
 *
 *    - home.php renders in CLI as a superadmin and as an agent (each in
 *      its own PHP process, the tests/one-door-test.php --render way):
 *      no PHP warning, the os-grid launcher is there
 *    - every launcher tile (.os-app) draws an inline line <svg>, and its
 *      icon box <i> holds no emoji; the sheet header takes the tile's
 *      own svg (data-icon = an icon name, no emoji)
 *    - every dock link draws an <svg>; the agent's Account app = wallet
 *    - markers other suites need are still in the file
 *
 *  mc2 (3 Dec 2026, the owner's "Home" canvas): the same suite now pins
 *  the canvas - "नमस्ते, <name>" + Nepali date, the 52px search field,
 *  the "मेनु" heading, the 12 tiles in canvas order with their tints
 *  (each only with its page's permission; an agent gets no office tile),
 *  card tiles with a tinted chip in light AND dark, the flat bottom bar
 *  गृह · बुकिङ · टिकट · सबै (सबै opens every app, so the five that left
 *  the first screen stay one tap away), no top search pill on Home.
 *
 *  Two throw-away accounts (mc1_home_*), deleted again at the end.
 *
 *    php -c <ini> tests/mc1-home-test.php
 * =====================================================================
 */
declare(strict_types=1);
if (PHP_SAPI !== 'cli') { http_response_code(403); exit('CLI only.'); }

/* ---- child mode: render admin/home.php for one account with a hand-built session ---- */
if (($argv[1] ?? '') === '--render') {
    $_SERVER['REQUEST_METHOD'] = 'GET';
    $_SERVER['SCRIPT_NAME']    = '/admin/home.php';
    $_SERVER['REQUEST_URI']    = '/admin/home.php';
    $_SERVER['HTTP_HOST']      = 'localhost';
    require_once dirname(__DIR__) . '/includes/bootstrap.php';
    ob_start();
    @session_start();
    $a = Database::fetch('SELECT * FROM admins WHERE id = :i', ['i' => (int) ($argv[2] ?? 0)]);
    if ($a === null) { echo "NO ACCOUNT\n"; exit(2); }
    $_SESSION[ADMIN_SESSION_KEY] = [
        'id' => (int) $a['id'], 'username' => (string) $a['username'], 'full_name' => (string) $a['full_name'],
        'role' => (string) $a['role'], 'permissions' => jsonColumn($a['permissions'] ?? null), 'last_seen' => time(),
        'must_change_pw' => false, 'via_otp' => false,
    ];
    register_shutdown_function(static function (): void { $o = (string) ob_get_clean(); echo $o; });
    require dirname(__DIR__) . '/admin/home.php';
    exit;
}

require_once dirname(__DIR__) . '/includes/bootstrap.php';

$PASS = 0; $FAIL = 0;
function check(string $l, bool $ok, string $extra = ''): void {
    global $PASS, $FAIL;
    if ($ok) { $PASS++; echo "  PASS  $l" . ($extra !== '' ? " — $extra" : '') . "\n"; }
    else     { $FAIL++; echo "  FAIL  $l" . ($extra !== '' ? " — $extra" : '') . "\n"; }
}
function section(string $s): void { echo "-- $s --\n"; }

/* emoji / pictographs / variation selector / joiner - none may sit in a tile's icon box */
const MC1_EMOJI = '/[\x{1F000}-\x{1FAFF}\x{2600}-\x{27BF}\x{2B00}-\x{2BFF}\x{2300}-\x{23FF}\x{FE0F}\x{200D}]/u';

$tag = 'mc1_home_' . getmypid() . '_';
$cleanup = static function () use ($tag): void {
    foreach (Database::fetchAll('SELECT id FROM admins WHERE username LIKE :u', ['u' => $tag . '%']) as $r) {
        $id = (int) $r['id'];
        foreach (['ap_members' => 'admin_id', 'admin_profiles' => 'admin_id', 'admin_sessions' => 'admin_id', 'agent_ledger' => 'agent_admin_id'] as $t => $c) {
            try { Database::delete($t, $c . ' = :i', ['i' => $id]); } catch (Throwable $e) {}
        }
        Database::delete('admins', 'id = :i', ['i' => $id]);
    }
};
register_shutdown_function($cleanup);

$mk = static function (string $role) use ($tag): int {
    return (int) Database::insert('admins', ['username' => $tag . $role, 'password_hash' => password_hash('Mc1#' . $role . '2026', PASSWORD_DEFAULT),
        'full_name' => 'MC1 ' . ucfirst($role), 'phone' => null, 'role' => $role, 'is_active' => 1, 'must_change_pw' => 0]);
};

$render = static function (int $id): string {
    $php = PHP_BINARY;
    $ini = (string) php_ini_loaded_file();
    $cmd = escapeshellarg($php) . ($ini !== '' ? ' -c ' . escapeshellarg($ini) : '') . ' ' . escapeshellarg(__FILE__) . ' --render ' . $id . ' 2>&1';
    return (string) shell_exec($cmd);
};

echo "\n=== mc1 big easy icons + mc2 canvas home (admin/home.php) ===\n\n";
/* mc2 (3 Dec 2026): the owner's "Home" canvas - the 12 tiles in this order, each with its tint */
const MC2_ORDER = ['n', 't', 'c', 's', 'v', 'a', 'q', 'y', 'l', 'm', 'h', 'f', 'g'];
const MC2_NE    = ['n' => 'नयाँ बुकिङ', 't' => 'टिकट', 'c' => 'चलानी', 's' => 'सिट चार्ट', 'v' => 'भुक्तानी', 'a' => 'एजेन्ट', 'q' => 'कार्ड प्रिन्ट', 'y' => 'भिजिटिङ कार्ड',
                   'l' => 'बस ट्र्याक', 'm' => 'हिसाब', 'h' => 'रिपोर्ट', 'f' => 'स्टाफ', 'g' => 'सेटिङ'];
const MC2_TONE  = ['v' => 'green', 'm' => 'green', 'q' => 'warm', 'y' => 'warm'];   // vc1 (4 Dec 2026): + 'y' visiting cards after card print
try {
    $ids = ['superadmin' => $mk('superadmin'), 'agent' => $mk('agent')];

    foreach ($ids as $role => $id) {
        section("home.php as $role (CLI)");
        $out = $render($id);
        $sect = static fn(string $k): string => preg_match('~<section data-osw="' . $k . '"[^>]*>(.*?)</section>~s', $out, $sm) === 1 ? $sm[1] : '';
        $bad = preg_match('/Application error|Warning:|Notice:|Deprecated:|Fatal error|Uncaught/i', $out) === 1;
        check("$role: renders, no PHP warning", !$bad && str_contains($out, 'mg-me') && str_contains($out, 'Management'),
            $bad ? mb_substr(strip_tags($out), 0, 300) : strlen($out) . ' bytes');
        check("$role: the launcher grid is there, under the 'मेनु' heading", str_contains($out, '<nav class="os-grid" aria-label="Apps">')
            && (bool) preg_match('~<div class="os-head"><h2>मेनु <small>Menu</small></h2><span>एप र वेबसाइट उस्तै[^<]*</span></div>\s*<nav class="os-grid"~u', $out));

        /* the greeting: "नमस्ते, <first name>" over today's date in Nepali (Devanagari day) */
        $me = preg_match('~<section class="mg-me" aria-label="You">(.*?)</section>~s', $out, $mm) === 1 ? $mm[1] : '';
        check("$role: greeting 'नमस्ते, <name>' + Nepali weekday, Devanagari day and month", str_contains($me, '<h2>नमस्ते, MC1</h2>')
            && (bool) preg_match('~<p>(आइतबार|सोमबार|मङ्गलबार|बुधबार|बिहीबार|शुक्रबार|शनिबार) [०-९]{1,2} (जनवरी|फेब्रुअरी|मार्च|अप्रिल|मे|जुन|जुलाई|अगस्ट|सेप्टेम्बर|अक्टोबर|नोभेम्बर|डिसेम्बर)~u', $me),
            mb_substr(trim(strip_tags($me)), 0, 80));
        check("$role: no desk on file = no office part (never a guessed town); no avatar / Lock pill in the greeting",
            !str_contains($me, 'कार्यालय:') && !str_contains($me, 'mg-av') && !str_contains($me, 'mg-ini') && !str_contains($me, 'logout.php'));

        /* the search: one 52px field, the magnifier inside, no visible button */
        $find = preg_match('~<form method="get" action="/admin/home.php" class="mg-bar mg-find" role="search">(.*?)</form>~s', $out, $fm) === 1 ? $fm[1] : '';
        check("$role: search field = label with the svg magnifier + type=search, canvas placeholder, the submit only for screen readers",
            str_contains($find, '<label><svg ') && str_contains($find, 'type="search" name="q"') && str_contains($find, 'placeholder="PNR, मोबाइल, नाम खोज्नुहोस्"')
            && str_contains($find, '<button type="submit" class="mg-sr" tabindex="-1">') && !str_contains($find, 'AI ➜'));
        check("$role: the hidden submit takes no Tab stop (no invisible focus, WCAG 2.4.7); Enter still sends the one-field form",
            substr_count($find, '<button') === 1 && substr_count($find, '<input') === 1);
        check("$role: Home's top bar shows the brand, not a second search pill", str_contains($out, '<header class="tb') && !str_contains($out, 'class="tb-search"')
            && str_contains($out, 'class="brand-logo"'));
        /* mc2 review: the live-number chips go under the tiles, so the 12 tiles fill the first screen (canvas) */
        $pGrid  = strpos($out, '<nav class="os-grid"');
        $pStrip = strpos($out, '<div class="mg-strip">');
        check("$role: the number chips (mg-strip), when there are any, sit under the tiles, not between search and 'मेनु'",
            $pGrid !== false && ($pStrip === false || $pStrip > $pGrid), $pStrip === false ? 'no chips for this account' : 'chips after the grid');

        /* the 12 canvas tiles: a page tile is an <a>, an app tile a <button> that opens its window */
        $grid = preg_match('~<nav class="os-grid" aria-label="Apps">(.*?)</nav>~s', $out, $gm) === 1 ? $gm[1] : '';
        preg_match_all('~<(a|button)(?: type="button")? class="os-app" (?:href="([^"]+)"|data-os="([a-z])") data-tone="([a-z]+)"[^>]*>(.*?)</\1>~s', $grid, $tl, PREG_SET_ORDER);
        $keys = [];
        $noSvg = []; $emoji = []; $tone = []; $lang = [];
        foreach ($tl as [, $tag, $href, $k, $tn, $inner]) {
            $b = preg_match('~<b>(.*?)</b>~s', $inner, $bm) === 1 ? $bm[1] : '';
            $key = $b === 'मेरो वालेट' ? 'a' : (string) (array_search($b, MC2_NE, true) ?: '?');   // an agent's Agents slot = own wallet
            $keys[] = $key;
            $icon = preg_match('~<i aria-hidden="true">(.*?)</i>~s', $inner, $im) === 1 ? $im[1] : '';
            if (!str_contains($icon, '<svg') || !str_contains($icon, 'viewBox="0 0 24 24"') || !str_contains($icon, 'stroke="currentColor"') || !str_contains($icon, 'aria-hidden="true"')) {
                $noSvg[] = $key;
            }
            if ($icon === '' || preg_match(MC1_EMOJI, $icon) === 1) {
                $emoji[] = $key;
            }
            if ($tn !== (MC2_TONE[$key] ?? 'blue')) {
                $tone[] = $key . '=' . $tn;
            }
            if (!preg_match('~<small>[A-Za-z][^<]*</small>~', $inner)) {
                $lang[] = $key;
            }
            if ($tag === 'button' && $k === '') {
                $noSvg[] = $key . '(no data-os)';
            }
        }
        check("$role: at least one tile, all of them canvas tiles in the canvas order", $keys !== [] && !in_array('?', $keys, true)
            && $keys === array_values(array_intersect(MC2_ORDER, $keys)), implode(',', $keys));
        check("$role: every tile draws an inline line <svg> (viewBox 24, currentColor, hidden from screen readers)", $noSvg === [], $noSvg === [] ? '' : 'missing: ' . implode(',', $noSvg));
        check("$role: no emoji inside any tile's icon chip <i>", $emoji === [], $emoji === [] ? '' : 'emoji in: ' . implode(',', $emoji));
        check("$role: tints - blue, green for भुक्तानी / हिसाब, warm for कार्ड प्रिन्ट", $tone === [], implode(',', $tone));
        check("$role: every tile is bilingual (Nepali name + English line)", $lang === [], implode(',', $lang));
        check("$role: the English line follows the 14px staff floor (no data-keep-size)", !preg_match('/<[a-z][^>]*\sdata-keep-size[\s=>]/i', $out));
        check("$role: pickup calls / bus / pickup-drop / messages / Me are not on the first screen", !preg_match('~data-os="[kbpwux]"~', $grid));

        /* every app window is opened by something: a grid tile, a row under सबै, or the bottom bar */
        preg_match_all('~<section data-osw="([a-z])" data-icon="([^"]*)"~', $out, $sw, PREG_SET_ORDER);
        $odd = array_filter($sw, static fn(array $s): bool => preg_match('/^[a-z]+$/', $s[2]) !== 1);
        $orphan = array_filter($sw, static fn(array $s): bool => !preg_match('~<(?:button|a)[^>]* data-os="' . $s[1] . '"~', $out));
        preg_match_all('~<button type="button" class="os-app" data-os="([a-z])"~', $grid, $gb);
        $noWin = array_diff($gb[1], array_column($sw, 1));
        check("$role: every app tile has its window, every window has a way in, each data-icon a plain icon name",
            $odd === [] && $orphan === [] && $noWin === [] && in_array('x', array_column($sw, 1), true),
            implode(',', array_map(static fn(array $s): string => $s[1] . '=' . $s[2], $sw)) . ($orphan !== [] ? ' orphan:' . implode(',', array_column($orphan, 1)) : ''));
        $xs = $sect('x');
        $offGrid = array_values(array_intersect(['k', 'b', 'p', 'w', 'u'], array_column($sw, 1)));
        $missing = array_filter($offGrid, static fn(string $k): bool => !str_contains($xs, 'data-os="' . $k . '"'));
        check("$role: 'सबै · All' lists every app that left the first screen (" . implode(',', $offGrid) . ') + the menu apps + shortcuts',
            $missing === [] && in_array('u', $offGrid, true) && str_contains($xs, 'थप एप · More apps') && str_contains($xs, 'मेनु · Menu') && str_contains($xs, 'data-tone='),
            $missing === [] ? '' : 'missing: ' . implode(',', $missing));
        $meS = $sect('u');
        check("$role: 'म · Me' carries who you are (initials / photo, name, role) above its links", str_contains($meS, '<div class="mg-who">') && str_contains($meS, 'MC1 ' . ucfirst($role))
            && strpos($meS, 'mg-who') < strpos($meS, 'mg-list'));

        /* the bottom bar: गृह (this page) · बुकिङ · टिकट · सबै */
        $dock = preg_match('~<nav class="os-dock"[^>]*>(.*?)</nav>~s', $out, $dm) === 1 ? $dm[1] : null;
        check("$role: the bottom bar is there", $dock !== null);
        if ($dock !== null) {
            preg_match_all('~<a href="([^"]+)" aria-label="([^"]+)"( aria-current="page")?>(.*?)</a>~s', $dock, $dl, PREG_SET_ORDER);
            $plain = array_filter($dl, static fn(array $l): bool => !str_contains($l[4], '<svg') || preg_match(MC1_EMOJI, $l[4]) === 1);
            check("$role: every bottom-bar link draws an <svg>, no emoji, a bilingual aria-label", count($dl) > 0 && $plain === []
                && array_filter($dl, static fn(array $l): bool => !str_contains($l[2], ' · ')) === [], count($dl) . ' links');
            check("$role: गृह first, marked as this page", ($dl[0][1] ?? '') === '/admin/home.php' && ($dl[0][3] ?? '') !== '' && str_contains($dl[0][4], 'गृह')
                && count(array_filter($dl, static fn(array $l): bool => $l[3] !== '')) === 1);
            check("$role: सबै = a button that opens the All window (menu icon)", (bool) preg_match('~<button type="button" data-os="x" aria-haspopup="dialog" aria-label="सबै · All apps[^"]*"><i aria-hidden="true"><svg [^>]*>.*?</svg></i>सबै~s', $dock));
            if ($role === 'superadmin') {
                check('superadmin: the bottom bar = Home, Booking (SmartBook), Tickets + सबै', array_column($dl, 1) === ['/admin/home.php', '/admin/smartbook.php', '/admin/bookings.php'],
                    implode(',', array_column($dl, 1)));
            }
        }

        $tileA = preg_match('~<button type="button" class="os-app" data-os="a"[^>]*>(.*?)</button>~s', $grid, $am) === 1 ? $am[1] : '';
        if ($role === 'agent') {
            check('agent: the Agents slot is the agent\'s own wallet (wallet icon, "मेरो वालेट · My wallet")', $tileA !== '' && str_contains($tileA, 'M17 9V4H5.5')
                && str_contains($tileA, '<b>मेरो वालेट</b><small>My wallet</small>'));
            check('agent: no office tiles (कार्ड प्रिन्ट, स्टाफ, सेटिङ)', !in_array('q', $keys, true) && !in_array('f', $keys, true) && !in_array('g', $keys, true) && !str_contains($grid, 'card-print.php'),
                implode(',', $keys));
            check('agent: भुक्तानी, when shown, is "Pay company" (agent-deposits.php), never the office\'s payments check',
                !str_contains($grid, '/admin/payments.php') && (!in_array('v', $keys, true) || str_contains($grid, 'href="/admin/agent-deposits.php"')));
        }
        if ($role === 'superadmin') {
            check('superadmin: all 12 canvas tiles, in the canvas order', $keys === MC2_ORDER, implode(',', $keys));
            /* mc2 review: "S Hari Global" greeted "नमस्ते, S" - an initial takes the next word along */
            Database::update('admins', ['full_name' => 'S MC1 Global'], 'id = :i', ['i' => $id]);
            $outS = $render($id);
            Database::update('admins', ['full_name' => 'MC1 Superadmin'], 'id = :i', ['i' => $id]);
            check("superadmin: a name that starts with an initial ('S MC1 Global') is greeted 'नमस्ते, S MC1', never a lone 'S'",
                str_contains($outS, '<h2>नमस्ते, S MC1</h2>'), preg_match('~<h2>नमस्ते[^<]*</h2>~u', $outS, $gm) === 1 ? $gm[0] : 'no greeting');
            check('superadmin: the Agents app (a) draws the canvas people icon', $tileA !== '' && str_contains($tileA, 'M9 11a4 4 0 1 0 0-8 4 4 0 0 0 0 8zM2 21c0-4 3-6 7-6s7 2 7 6'));
            check('superadmin: नयाँ बुकिङ / भुक्तानी / कार्ड प्रिन्ट open their pages straight away',
                str_contains($grid, '<a class="os-app" href="/admin/smartbook.php" data-tone="blue">') && str_contains($grid, '<a class="os-app" href="/admin/payments.php" data-tone="green">')
                && str_contains($grid, '<a class="os-app" href="/admin/card-print.php" data-tone="warm">'));
            $fS = $sect('f');
            check('superadmin: स्टाफ = staff logins, roles, easy login, drivers (moved out of the Agents app)', str_contains($fS, '/admin/staff.php') && str_contains($fS, '/admin/permissions.php')
                && str_contains($fS, '/admin/login-reset.php') && str_contains($fS, '/admin/drivers.php')
                && $sect('a') !== '' && !str_contains($sect('a'), '/admin/staff.php') && !str_contains($sect('a'), '/admin/permissions.php'));
            check('superadmin: रिपोर्ट holds Analytics (moved from the money app, now हिसाब)', str_contains($sect('h'), '/admin/analytics.php')
                && $sect('m') !== '' && !str_contains($sect('m'), '/admin/analytics.php'));
        }
    }

    section('phone / tablet CSS (admin/home.php)');
    $src = str_replace("\r\n", "\n", (string) file_get_contents(dirname(__DIR__) . '/admin/home.php'));
    $phone = preg_match('~/\* mc1 \(3 Dec 2026\): phones.*?\n@media \(max-width:600px\)\{(.*?)\n\}~s', $src, $pm) === 1 ? $pm[1] : '';
    check('a phone block (max-width:600px) for the launcher', $phone !== '');
    check('phone: 3 columns, gap 10px (canvas)', str_contains($phone, '.os-grid{grid-template-columns:repeat(3,minmax(0,1fr));gap:10px}'));
    /* mc2 review: 48px chip + 28px icon + 6px gaps keep the tile about 108px with its English line, so all 4 rows
       clear the bottom bar on a 390x844 phone (at 120px the last row hid behind it) */
    check('phone: 104px card min (about 108 with the English line), 48px chip radius 15, 28px icon, gap 6',
        str_contains($phone, '.os-app{min-height:104px;padding:8px 4px 6px;gap:6px}') && str_contains($phone, '.os-app i{width:48px;height:48px;border-radius:15px}')
        && str_contains($phone, '.os-app i svg{width:28px;height:28px}'));
    check('phone: Nepali 15px / 600, 2 lines (clamp), no ellipsis, line-height 20px',
        (bool) preg_match('/body \.os-app b\{font-size:15px!important;font-weight:600;line-height:20px;white-space:normal;overflow:hidden;text-overflow:clip;display:-webkit-box;-webkit-box-orient:vertical;-webkit-line-clamp:2\}/', $phone));
    check('phone: English 14px, one line', (bool) preg_match('/body \.os-app small\{font-size:14px!important;[^}]*white-space:nowrap/', $phone));
    check('phone: the bottom bar is flat - full width on the bottom edge, equal items, 64px, 14px label',
        (bool) preg_match('/\.os-dock\{left:0;right:0;bottom:0;[^}]*grid-auto-flow:column;grid-auto-columns:minmax\(0,1fr\)[^}]*border-top:1px solid var\(--line\);border-radius:0;background:var\(--card\)/', $phone)
        && str_contains($phone, '.os-dock a,.os-dock button{width:auto;min-width:0;min-height:64px;border-radius:0}')
        && str_contains($phone, 'body .os-dock a,body .os-dock button{font-size:14px!important}'));
    $baseB = preg_match('/\n\.os-app b\{([^}]*)\}/', $src, $bm) === 1 ? $bm[1] : '';
    check('tablet/desktop: the Nepali label may wrap (no ellipsis, no nowrap)', $baseB !== '' && !str_contains($baseB, 'ellipsis') && !str_contains($baseB, 'nowrap') && str_contains($baseB, 'white-space:normal'));
    check('tablet/desktop: 4 columns under 620px, 6 from 620px (also on a desktop: 12 tiles = 2 rows)',
        str_contains($src, '.os-grid{display:grid;grid-template-columns:repeat(4,minmax(0,1fr))') && str_contains($src, '@media (min-width:620px){.os-grid{grid-template-columns:repeat(6,minmax(0,1fr))')
        && !preg_match('/\.os-grid\{grid-template-columns:repeat\(8/', $src));
    check('tile = a card (surface, line, shadow, radius 18) on every width, not only on a phone',
        (bool) preg_match('/\n\.os-app\{position:relative;[^}]*min-height:104px;[^}]*border-radius:18px;border:1px solid var\(--line\);background:var\(--card\);box-shadow:var\(--fx-shadow-1/', $src));
    check('icon chip tinted from the theme tokens (no white-on-colour square any more)', (bool) preg_match('/\n\.os-app i\{[^}]*background:var\(--tb\);color:var\(--tf\)\}/', $src)
        && !preg_match('/\n\.os-app i\{[^}]*color:#fff/', $src)
        && str_contains($src, '.os-app,.mg-a{--tb:var(--fx-primary-tint,#EEF4FC);--tf:var(--fx-primary,#0054A8)}')
        && str_contains($src, '.os-app[data-tone=green],.mg-a[data-tone=green]{--tb:var(--fx-success-soft,#E4F6EC);--tf:var(--fx-success,#11703F)}')
        && str_contains($src, '.os-app[data-tone=warm],.mg-a[data-tone=warm]{--tb:var(--fx-accent-soft,#FFE4C7);'));
    check('dark theme: its own tints and bottom-bar pill (follows the per-device theme, never forced light)',
        str_contains($src, ':root[data-theme="dark"] .os-app,:root[data-theme="dark"] .mg-a{--tb:var(--fx-primary-tint,#152645)')
        && str_contains($src, ':root[data-theme="dark"] .os-app[data-tone=green],') && str_contains($src, ':root[data-theme="dark"] .os-app[data-tone=warm],')
        && str_contains($src, ':root[data-theme="dark"] .os-dock [aria-current=page] i{') && !preg_match('/setAttribute\(["\']data-theme["\'],\s*["\']light/', $src));
    check('bottom bar: this page in royal with the soft pill behind its icon', str_contains($src, '.os-dock [aria-current=page]{color:var(--fx-primary-strong,#003C90);font-weight:700}')
        && str_contains($src, '.os-dock [aria-current=page] i{background:var(--fx-primary-soft,#D9E7FA)}'));
    check('search field: 52px, radius 14, control line, 16px text', str_contains($src, '.mg-find label{display:flex;align-items:center;gap:10px;height:52px;padding:0 14px;border-radius:14px;border:1px solid var(--fx-line-control,#7D8AA0)')
        && (bool) preg_match('/main\.wrap \.mg-find input\{[^}]*font-size:16px/', $src));
    check("greeting 22px, caption 14px; the 'Management' h1 kept for screen readers only",
        str_contains($src, '.mg-me h2{margin:0;font-size:22px;') && str_contains($src, '.mg-me p{margin:2px 0 0;font-size:14px;')
        && str_contains($src, 'main.wrap>h1{position:absolute;width:1px;height:1px;margin:-1px;padding:0;overflow:hidden;clip:rect(0,0,0,0)'));
    check('no text under 14px in the new canvas parts (tiles, bar, heading, greeting, search, सबै rows)',
        !preg_match('/\n(?:\.os-app (?:b|small|em)|\.os-dock (?:a|em)[^{]*|\.os-head [^{]*|\.mg-me [hp]2?|\.mg-a (?:b|small))\{[^}]*font-size:1[0-3](?:\.\d+)?px/', $src));
    check('the sheet header copies the svg of whatever opened it (tile, सबै row or the bar; no emoji text)', str_contains($src, "document.querySelector('[data-os=\"'+k+'\"] i svg')") && !str_contains($src, "ic.textContent=hit.getAttribute('data-icon')"));

    section('markers other suites need');
    check('class="os-grid"', str_contains($src, 'class="os-grid"'));
    check('#mgInst install chip', str_contains($src, '<div class="mg-inst" id="mgInst" hidden>') && str_contains($src, '📲 एप राख्नुहोस् · Install app'));
    check("'mg-me' + 'Management' + the Switch ID button", str_contains($src, 'mg-me') && str_contains($src, "admin_header('Management', 'home.php')") && str_contains($src, 'aria-label="Switch ID"'));
    check('_sajilo-host include exactly once', substr_count($src, "require __DIR__ . '/_sajilo-host.php';") === 1
        && (bool) preg_match("/_sajilo-host\\.php'; \\/\\*[^*]*\\*\\/ \\?>\\n/", $src));
    check("'counter-form.php' + 'Pickup calls — every open list'", str_contains($src, "'counter-form.php'") && str_contains($src, 'Pickup calls — every open list'));
    check('the app keys keep their emoji at index 0 (array shape kept)', (bool) preg_match("/\\\$apps\\['t'\\] = \\['🎫', 'टिकट', 'Tickets', '#0054A8',/", $src));
    check('the bottom bar keeps class os-dock (the AI link lifts above it, _guard.php)', str_contains($src, '<nav class="os-dock"')
        && str_contains((string) file_get_contents(dirname(__DIR__) . '/admin/_guard.php'), 'body:has(.os-dock){--admin-fab-bottom:calc(88px'));
    $tbPhone = preg_match('~/\* mc2 review: on a phone Home\'s bar.*?\n@media \(max-width:600px\)\{(.*?)\n\}~s', $src, $tm) === 1 ? $tm[1] : '';
    check("phone top bar on Home: the short wordmark 'S HARI GLOBAL' (brand font), not the cut-off company name + Manage",
        $tbPhone !== '' && str_contains($tbPhone, '.tb .brand span{display:none}') && str_contains($tbPhone, 'font-size:0!important')
        && str_contains($tbPhone, '.tb .brand::after{content:"S HARI GLOBAL";font-family:var(--font-brand,') && str_contains($tbPhone, 'font-size:17px'));
    check('360px phones: the wordmark steps down to 15px (still above the 14px floor) so the whole word fits',
        (bool) preg_match('~@media \(max-width:399px\)\{[^@]*\.tb \.brand::after\{font-size:15px;letter-spacing:0\}~', $src));
    check("_guard.php: the top search pill is skipped only on home.php", str_contains((string) file_get_contents(dirname(__DIR__) . '/admin/_guard.php'), "if (Auth::can('bookings.view') && admin_current_href() !== 'home.php') {"));
} catch (Throwable $ex) {
    check('no exception', false, get_class($ex) . ': ' . $ex->getMessage());
} finally {
    $cleanup();
}
$left = (int) Database::scalar('SELECT COUNT(*) FROM admins WHERE username LIKE :u', ['u' => $tag . '%'], 0);
check('clean-up: no test account left', $left === 0);

echo "\n  $PASS passed, $FAIL failed\n";
exit($FAIL === 0 ? 0 : 1);
