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
 *    - the phone CSS: 3 columns, 72px icon box with a 34px svg, the
 *      Nepali label 15px on 2 lines (no ellipsis), English 14px one
 *      line, dock = 4 equal items, 24px icon, 14px label, 56px tall
 *    - markers other suites need are still in the file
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

echo "\n=== mc1 big easy icons (admin/home.php) ===\n\n";
try {
    $ids = ['superadmin' => $mk('superadmin'), 'agent' => $mk('agent')];

    foreach ($ids as $role => $id) {
        section("home.php as $role (CLI)");
        $out = $render($id);
        $bad = preg_match('/Application error|Warning:|Notice:|Deprecated:|Fatal error|Uncaught/i', $out) === 1;
        check("$role: renders, no PHP warning", !$bad && str_contains($out, 'mg-me') && str_contains($out, 'Management'),
            $bad ? mb_substr(strip_tags($out), 0, 300) : strlen($out) . ' bytes');
        check("$role: the launcher grid is there", str_contains($out, '<nav class="os-grid" aria-label="Apps">'));

        preg_match_all('~<button type="button" class="os-app" data-os="([a-z])"[^>]*>(.*?)</button>~s', $out, $bt, PREG_SET_ORDER);
        check("$role: at least one app tile", count($bt) > 0, count($bt) . ' tiles');
        $noSvg = []; $emoji = [];
        foreach ($bt as [, $k, $inner]) {
            $icon = preg_match('~<i aria-hidden="true">(.*?)</i>~s', $inner, $im) === 1 ? $im[1] : '';
            if (!str_contains($icon, '<svg') || !str_contains($icon, 'viewBox="0 0 24 24"') || !str_contains($icon, 'stroke="currentColor"')) {
                $noSvg[] = $k;
            }
            if ($icon === '' || preg_match(MC1_EMOJI, $icon) === 1) {
                $emoji[] = $k;
            }
        }
        check("$role: every tile draws an inline line <svg> (viewBox 24, currentColor)", $noSvg === [], $noSvg === [] ? '' : 'missing: ' . implode(',', $noSvg));
        check("$role: no emoji inside any tile's icon box <i>", $emoji === [], $emoji === [] ? '' : 'emoji in: ' . implode(',', $emoji));
        $allTiles = implode('', array_column($bt, 2));
        check("$role: every tile svg is hidden from screen readers", substr_count($allTiles, '<svg ') > 0
            && substr_count($allTiles, '<svg ') === preg_match_all('~<svg [^>]*aria-hidden="true"[^>]*>~', $allTiles));
        check("$role: the English line follows the 14px staff floor (no data-keep-size)", !preg_match('/<[a-z][^>]*\sdata-keep-size[\s=>]/i', $out));

        preg_match_all('~<section data-osw="([a-z])" data-icon="([^"]*)"~', $out, $sw, PREG_SET_ORDER);
        $odd = array_filter($sw, static fn(array $s): bool => preg_match('/^[a-z]+$/', $s[2]) !== 1);
        check("$role: one sheet per tile, each data-icon a plain icon name (no emoji)", count($sw) === count($bt) && $odd === [],
            implode(',', array_map(static fn(array $s): string => $s[1] . '=' . $s[2], $sw)));

        $dock = preg_match('~<nav class="os-dock"[^>]*>(.*?)</nav>~s', $out, $dm) === 1 ? $dm[1] : null;
        if ($role === 'superadmin') {
            check('superadmin: the dock is there', $dock !== null);
        }
        if ($dock !== null) {
            preg_match_all('~<a href="([^"]+)">(.*?)</a>~s', $dock, $dl, PREG_SET_ORDER);
            $plain = array_filter($dl, static fn(array $l): bool => !str_contains($l[2], '<svg') || preg_match(MC1_EMOJI, $l[2]) === 1);
            check("$role: every dock link draws an <svg>, no emoji", count($dl) > 0 && $plain === [], count($dl) . ' links');
            if ($role === 'superadmin') {
                check('superadmin: the dock has its 4 links', array_column($dl, 1) === ['/admin/quick-ticket.php', '/admin/manifest.php', '/admin/map.php', '/admin/bookings.php'],
                    implode(',', array_column($dl, 1)));
            }
        }

        $tileA = '';
        foreach ($bt as [, $k, $inner]) {
            if ($k === 'a') { $tileA = $inner; }
        }
        if ($role === 'agent' && $tileA !== '') {
            check('agent: the Account app (a) draws the wallet', str_contains($tileA, 'M17 9V4H5.5') && str_contains($tileA, 'Account'));
        }
        if ($role === 'superadmin') {
            check('superadmin: the Agents app (a) draws the people icon', $tileA !== '' && str_contains($tileA, 'M2.5 20.5a6.5 6.5 0 0 1 13 0'));
        }
    }

    section('phone / tablet CSS (admin/home.php)');
    $src = str_replace("\r\n", "\n", (string) file_get_contents(dirname(__DIR__) . '/admin/home.php'));
    $phone = preg_match('~/\* mc1 \(3 Dec 2026\): phones.*?\n@media \(max-width:600px\)\{(.*?)\n\}~s', $src, $pm) === 1 ? $pm[1] : '';
    check('a phone block (max-width:600px) for the launcher', $phone !== '');
    check('phone: 3 columns, gap 18px 10px', str_contains($phone, '.os-grid{grid-template-columns:repeat(3,minmax(0,1fr));gap:18px 10px}'));
    check('phone: icon box 72x72, radius 20, svg 34px', str_contains($phone, '.os-app i{width:72px;height:72px;border-radius:20px}') && str_contains($phone, '.os-app i svg{width:34px;height:34px}'));
    check('phone: Nepali 15px bold, 2 lines (clamp), no ellipsis, line-height 1.25',
        (bool) preg_match('/body \.os-app b\{font-size:15px!important;font-weight:800;line-height:1\.25;white-space:normal;overflow:hidden;text-overflow:clip;display:-webkit-box;-webkit-box-orient:vertical;-webkit-line-clamp:2\}/', $phone));
    check('phone: English 14px, one line', (bool) preg_match('/body \.os-app small\{font-size:14px!important;[^}]*white-space:nowrap/', $phone));
    check('phone: dock = 4 equal items, 56px tall, 24px icon, 14px label',
        (bool) preg_match('/\.os-dock a\{flex:1 1 0;width:auto;min-width:0;min-height:56px/', $phone) && str_contains($phone, '.os-dock a i svg{width:24px;height:24px}')
        && str_contains($phone, 'body .os-dock a{font-size:14px!important}'));
    $baseB = preg_match('/\n\.os-app b\{([^}]*)\}/', $src, $bm) === 1 ? $bm[1] : '';
    check('tablet/desktop: the Nepali label may wrap (no ellipsis, no nowrap)', $baseB !== '' && !str_contains($baseB, 'ellipsis') && !str_contains($baseB, 'nowrap') && str_contains($baseB, 'white-space:normal'));
    check('tablet: 4 columns under 620px, 6 from 620px, 8 from 980px (as before)',
        str_contains($src, '.os-grid{display:grid;grid-template-columns:repeat(4,minmax(0,1fr))') && str_contains($src, '@media (min-width:620px){.os-grid{grid-template-columns:repeat(6,minmax(0,1fr))')
        && str_contains($src, '@media (min-width:980px){.os-grid{grid-template-columns:repeat(8,minmax(0,1fr))'));
    check('icons are white on the coloured tile, and on the sheet header', (bool) preg_match('/\n\.os-app i\{[^}]*color:#fff;background:var\(--c\)/', $src)
        && (bool) preg_match('/\.os-sheet header i\{[^}]*color:#fff;background:var\(--osc\)/', $src));
    check('the sheet header copies the tile svg (no emoji text)', str_contains($src, "document.querySelector('.os-app[data-os=\"'+k+'\"] i svg')") && !str_contains($src, "ic.textContent=hit.getAttribute('data-icon')"));

    section('markers other suites need');
    check('class="os-grid"', str_contains($src, 'class="os-grid"'));
    check('#mgInst install chip', str_contains($src, '<div class="mg-inst" id="mgInst" hidden>') && str_contains($src, '📲 एप राख्नुहोस् · Install app'));
    check("'mg-me' + 'Management'", str_contains($src, 'mg-me') && str_contains($src, "admin_header('Management', 'home.php')"));
    check('_sajilo-host include exactly once', substr_count($src, "require __DIR__ . '/_sajilo-host.php';") === 1
        && (bool) preg_match("/_sajilo-host\\.php'; \\/\\*[^*]*\\*\\/ \\?>\\n/", $src));
    check("'counter-form.php' + 'Pickup calls — every open list'", str_contains($src, "'counter-form.php'") && str_contains($src, 'Pickup calls — every open list'));
    check('the 14 app keys keep their emoji at index 0 (array shape kept)', (bool) preg_match("/\\\$apps\\['t'\\] = \\['🎫', 'टिकट', 'Tickets', '#0054A8',/", $src));
} catch (Throwable $ex) {
    check('no exception', false, get_class($ex) . ': ' . $ex->getMessage());
} finally {
    $cleanup();
}
$left = (int) Database::scalar('SELECT COUNT(*) FROM admins WHERE username LIKE :u', ['u' => $tag . '%'], 0);
check('clean-up: no test account left', $left === 0);

echo "\n  $PASS passed, $FAIL failed\n";
exit($FAIL === 0 ? 0 : 1);
