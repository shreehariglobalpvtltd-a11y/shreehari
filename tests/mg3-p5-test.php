<?php
/**
 * =====================================================================
 *  mg3-p5-test.php — 5 Dec 2026 (mg3-p5, owner: "app ma jata gaye pani
 *  ek thichma ghar; net gayo bhane Chrome ko dinosaur hoina").
 *
 *  1. Every staff page's phone top bar has a 🏠 key beside ☰ that goes to
 *     /admin/home.php#mg2 (the one-click manage grid) - not on home.php
 *     itself, not when one door is off, hidden above 600px. The bar grid
 *     gets a "home" column only where the key is drawn (avatar on or off).
 *  2. The agent's own-account menu row reads "💰 मेरो हिसाब · My account".
 *  3. sw.js (shg-v354): on the staff door an /admin NAVIGATION that has no
 *     network at all gets a Nepali "no internet" card (503); online the
 *     answer is passed through untouched and nothing is cached; other
 *     requests and the customer door are not touched.
 *
 *  Static checks + CLI renders of admin_header() as throw-away superadmin
 *  and agent accounts (mg3p5t_*, deleted at the end) + sw.js run in node.
 *
 *    php -c <ini> tests/mg3-p5-test.php
 * =====================================================================
 */
declare(strict_types=1);
if (PHP_SAPI !== 'cli') { http_response_code(403); exit('CLI only.'); }

/* ---- child: admin_header() for one page as one account ---------------- */
if (($argv[1] ?? '') === '--render') {
    $script = preg_replace('/[^a-z0-9_.-]/i', '', (string) ($argv[3] ?? 'seatmap.php'));
    $_SERVER['HTTP_HOST']      = 'localhost';
    $_SERVER['REMOTE_ADDR']    = '203.0.113.67';
    $_SERVER['REQUEST_METHOD'] = 'GET';
    $_SERVER['SCRIPT_NAME']    = '/admin/' . $script;
    $_SERVER['REQUEST_URI']    = '/admin/' . $script;
    define('SHG_APP', true);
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
    require_once dirname(__DIR__) . '/admin/_guard.php';
    admin_header('mg3-p5 test');
    echo "\n<!--ONEDOOR:" . (Auth::oneDoorOn() ? '1' : '0') . "-->\n";
    echo (string) ob_get_clean();
    exit(0);
}

$ROOT = dirname(__DIR__);
require_once $ROOT . '/includes/bootstrap.php';
require_once $ROOT . '/admin/_guard.php';

$PASS = 0; $FAIL = 0;
function check(string $l, bool $ok, string $extra = ''): void {
    global $PASS, $FAIL;
    if ($ok) { $PASS++; echo "  PASS  $l" . ($extra !== '' ? " — $extra" : '') . "\n"; }
    else     { $FAIL++; echo "  FAIL  $l" . ($extra !== '' ? " — $extra" : '') . "\n"; }
}
function section(string $s): void { echo "-- $s --\n"; }

/** every rule in $css that sets both columns and areas: the column count must equal each row's area count */
function grid_rules(string $css): array {
    $out = [];
    $css = (string) preg_replace('~/\*.*?\*/~s', '', $css);
    preg_match_all('/([^{}]+)\{([^{}]*grid-template-columns:([^;}]+)[^{}]*grid-template-areas:([^;}]+)[^{}]*)\}/', $css, $m, PREG_SET_ORDER);
    foreach ($m as $r) {
        $cols  = preg_split('/\s+(?![^(]*\))/', trim($r[3])) ?: [];
        preg_match_all('/"([^"]*)"/', $r[4], $rows);
        $okAll = true;
        foreach ($rows[1] as $row) {
            if (count(preg_split('/\s+/', trim($row)) ?: []) !== count($cols)) { $okAll = false; }
        }
        $out[] = ['sel' => trim($r[1]), 'cols' => count($cols), 'areas' => $rows[1], 'ok' => $okAll];
    }
    return $out;
}

echo "\n=== mg3-p5: 🏠 key on the staff phone bar + offline card ===\n\n";

/* ---- 1. static: admin/_guard.php ----------------------------------------- */
section('admin/_guard.php');
$g = (string) file_get_contents($ROOT . '/admin/_guard.php');
check('🏠 key is drawn only off home.php and with one door on',
    str_contains($g, "if (admin_current_href() !== 'home.php' && Auth::oneDoorOn()) {"));
check('🏠 key links to /admin/home.php#mg2 with a Nepali-first label',
    str_contains($g, '<a class="tb-home" href="\' . $base . \'/admin/home.php#mg2" aria-label="गृह · Home" title="गृह · Home">🏠</a>'));
$pMenu = strpos($g, 'aria-label="Menu">☰</button>');
$pHome = strpos($g, '<a class="tb-home"');
$pBrand = strpos($g, "echo '<a class=\"brand\"");
check('🏠 sits right after ☰ (before the brand / search)', $pMenu !== false && $pHome !== false && $pBrand !== false && $pMenu < $pHome && $pHome < $pBrand);
check('agent menu row renamed to 💰 मेरो हिसाब · My account', str_contains($g, "'label' => '💰 मेरो हिसाब · My account'") && !str_contains($g, 'मेरो घर · My home'));
// the hub menu (on by default) names rows through admin_hub_label() -> RoleMenu::pageLabel(), not the raw label
$hubLbl = admin_hub_label(['href' => 'agent-home.php', 'label' => '💰 मेरो हिसाब · My account']);
check('hub menu names the agent row मेरो हिसाब · My account (RoleMenu::pageLabels)', $hubLbl === 'मेरो हिसाब · My account', $hubLbl);
check('no "मेरो घर" / "My home" left in includes/rolemenu.php', !str_contains((string) file_get_contents($ROOT . '/includes/rolemenu.php'), 'मेरो घर') && !str_contains((string) file_get_contents($ROOT . '/includes/rolemenu.php'), "'My home'"));

$phone = admin_phone_css();
$phoneOn = Settings::getBool('staff_phone_min_on', true);
check('outside the phone query the 🏠 key is hidden (desktop has the sidebar)', str_starts_with($phone, '.tb-lock,.side-me,.tb-home{display:none}'));
check('staff_phone_min_on = 0 branch hides it too', substr_count($g, "return '.tb-lock,.side-me,.tb-home{display:none}';") === 2);
if ($phoneOn) {
    $p600 = strpos($phone, '@media(max-width:600px){');
    $pRule = strpos($phone, '.tb:has(.tb-home) .tb-home{grid-area:home;display:flex');
    check('🏠 shown only inside @media(max-width:600px) and only via :has() (no :has = stays hidden)', $p600 !== false && $pRule !== false && $pRule > $p600);
    check('🏠 is 44 x 44', (bool) preg_match('/\.tb:has\(\.tb-home\) \.tb-home\{[^}]*width:44px;height:44px/', $phone));
    check('bar with 🏠 + search: menu home search lock', str_contains($phone, '.tb:has(.tb-home){grid-template-columns:44px 44px minmax(0,1fr) 44px;grid-template-areas:"menu home search lock"}'));
    check('bar with 🏠, no search: menu home brand lock', str_contains($phone, '.tb:has(.tb-home):not(:has(.tb-search)){grid-template-areas:"menu home brand lock"}'));
    check('home.php (no 🏠): the old bar is untouched', str_contains($phone, 'grid-template-areas:"menu search lock"') && str_contains($phone, '.tb:not(:has(.tb-search)){grid-template-rows:44px;grid-template-areas:"menu brand lock";top:0}'));
    $mo = strpos($phone, '@media (prefers-reduced-motion:no-preference){');
    $pa = strpos($phone, 'html:not([data-motion=reduced]) .tb-home:active{transform:scale(.94)');
    check('press animation only with motion allowed (media + html[data-motion=reduced])', $mo !== false && $pa !== false && $pa > $mo);
    $homeRule = preg_match('/\.tb:has\(\.tb-home\) \.tb-home\{([^}]*)\}/', $phone, $hr) === 1 ? $hr[1] : '';
    check('the always-on 🏠 rule has no transform / transition', $homeRule !== '' && !str_contains($homeRule, 'transform') && !str_contains($homeRule, 'transition'));
    foreach (grid_rules($phone) as $r) {
        check('grid columns match areas: ' . $r['sel'], $r['ok'], $r['cols'] . ' cols / ' . implode(' | ', $r['areas']));
    }
} else {
    echo "        (staff_phone_min_on is 0 here: phone bar rules not drawn, skipped)\n";
}

/* ---- 2. static: includes/staffavatar.php -------------------------------- */
section('includes/staffavatar.php (avatar in the bar)');
$sa = StaffAvatar::phoneCss();
check('avatar bar with 🏠 + search: menu home search me lock', str_contains($sa, '.tb.tb-av:has(.tb-home){grid-template-columns:44px 44px minmax(0,1fr) 36px 44px;grid-template-areas:"menu home search me lock"}'));
check('avatar bar with 🏠, no search: menu home brand me lock', str_contains($sa, '.tb.tb-av:has(.tb-home):not(:has(.tb-search)){grid-template-areas:"menu home brand me lock"}'));
check('avatar bar without 🏠 (home.php): the old 4-column bar is kept', str_contains($sa, '.tb.tb-av{grid-template-columns:44px minmax(0,1fr) 36px 44px;grid-template-areas:"menu search me lock"}'));
foreach (grid_rules($sa) as $r) {
    check('grid columns match areas: ' . $r['sel'], $r['ok'], $r['cols'] . ' cols / ' . implode(' | ', $r['areas']));
}
// at 360px: 10+10 padding, 8px gaps; the search field keeps >= 120px in the widest (avatar) bar
$w = 360 - 20 - 4 * 8 - (44 + 44 + 36 + 44);
check('360px phone, avatar bar: search keeps >= 120px', $w >= 120, $w . 'px');

/* ---- 3. renders ---------------------------------------------------------- */
$tag = 'mg3p5t_';
$cleanup = static function () use ($tag): void {
    foreach (Database::fetchAll('SELECT id FROM admins WHERE username LIKE :u', ['u' => $tag . '%']) as $r) {
        $id = (int) $r['id'];
        foreach (['ap_members' => 'admin_id', 'admin_profiles' => 'admin_id', 'admin_sessions' => 'admin_id', 'agent_ledger' => 'agent_admin_id'] as $t => $c) {
            try { Database::delete($t, $c . ' = :i', ['i' => $id]); } catch (Throwable $e) {}
        }
        // admin_header() remembers the page for the recent-first menu (OpsHub::trackPage)
        try { Database::query("DELETE FROM kv_store WHERE kscope = 'nav_use' AND kkey = :k", ['k' => 'a' . $id]); } catch (Throwable $e) {}
        Database::delete('admins', 'id = :i', ['i' => $id]);
    }
};
$cleanup();
register_shutdown_function($cleanup);
$mk = static function (string $role) use ($tag): int {
    return (int) Database::insert('admins', ['username' => $tag . $role, 'password_hash' => password_hash('Mg3#' . $role . '2026x', PASSWORD_DEFAULT),
        'full_name' => 'Mg3 ' . ucfirst($role), 'phone' => null, 'role' => $role, 'is_active' => 1, 'must_change_pw' => 0]);
};
$render = static function (int $id, string $page): string {
    $ini = (string) php_ini_loaded_file();
    return (string) shell_exec(escapeshellarg(PHP_BINARY) . ($ini !== '' ? ' -c ' . escapeshellarg($ini) : '') . ' ' . escapeshellarg(__FILE__) . ' --render ' . $id . ' ' . escapeshellarg($page) . ' 2>&1');
};

try {
    $ids = ['superadmin' => $mk('superadmin'), 'agent' => $mk('agent')];
    echo '        throw-away accounts: ' . implode(', ', array_map(static fn($r, $i) => "$r #$i", array_keys($ids), $ids)) . "\n";
    foreach ($ids as $role => $id) {
        section("admin_header() as $role");
        foreach (['smartbook.php', 'seatmap.php', 'visiting-cards.php', 'home.php'] as $pg) {
            $out = $render($id, $pg);
            $bad = preg_match('/Warning:|Notice:|Deprecated:|Fatal error|Uncaught/i', $out) === 1;
            $bar = preg_match('~<header class="tb[^"]*">(.*?)</header>~s', $out, $bm) === 1 ? $bm[1] : '';
            check("$role $pg: header renders, no PHP warning", !$bad && $bar !== '', $bad ? mb_substr(strip_tags($out), 0, 300) : strlen($out) . ' bytes');
            $oneDoor = str_contains($out, '<!--ONEDOOR:1-->');
            $hasHome = str_contains($bar, '<a class="tb-home" href="/admin/home.php#mg2"');
            if ($role === 'agent' && str_contains($out, 'agent-home.php')) {
                // the rendered menu (sidebar / hub rows / search) must not show the old 'home' name beside the 🏠 key
                check("agent $pg: menu row for agent-home.php reads मेरो हिसाब, no मेरो घर / My home", str_contains($out, 'मेरो हिसाब') && !str_contains($out, 'मेरो घर') && !str_contains($out, 'My home'));
            }
            if ($pg === 'home.php') {
                check("$role home.php: no 🏠 on Home itself", !str_contains($bar, 'tb-home'));
            } elseif ($oneDoor) {
                check("$role $pg: 🏠 right after ☰", $hasHome && strpos($bar, 'class="menu"') < strpos($bar, 'class="tb-home"')
                    && strpos($bar, 'class="tb-home"') < strpos($bar, 'class="brand"'));
                check("$role $pg: exactly one 🏠, lock still there", substr_count($bar, 'class="tb-home"') === 1 && str_contains($bar, 'class="tb-lock"'));
            } else {
                check("$role $pg: one door off - no 🏠", !$hasHome);
            }
        }
    }
} catch (Throwable $ex) {
    check('no exception', false, get_class($ex) . ': ' . $ex->getMessage());
}

/* ---- 4. sw.js ------------------------------------------------------------ */
section('sw.js');
$sw = (string) file_get_contents($ROOT . '/sw.js');
/* tk1 (5 Dec 2026): later releases bump it again - v354 or newer, the v354 / v353 lines kept as comments */
check('VERSION is shg-v354 or newer, the old line kept as a comment',
    (bool) preg_match("/^var VERSION = 'shg-v(\d+)';/m", $sw, $vm) && (int) $vm[1] >= 354 && (bool) preg_match("~^// var VERSION = 'shg-v353';~m", $sw));
check('only ONE live VERSION line', preg_match_all("/^var VERSION = /m", $sw) === 1);
check('offline card is a built-in string (Nepali first)', str_contains($sw, 'var OFFLINE_STAFF_HTML = ') && str_contains($sw, 'इन्टरनेट छैन · No internet')
    && str_contains($sw, 'नेट आएपछि फेरि थिच्नुहोस् · Tap retry when online.') && str_contains($sw, 'फेरि · Retry') && str_contains($sw, 'अफलाइन डेस्क · Offline desk'));
$pBranch = strpos($sw, "if (STAFF_DOOR && req.mode === 'navigate' && url.origin === self.location.origin && url.pathname.indexOf('/admin') === 0) {");
$pPass   = strpos($sw, '// Booking / admin / API surface — pure passthrough, never cached.');
check('the staff-door branch sits before the generic /admin passthrough', $pBranch !== false && $pPass !== false && $pBranch < $pPass);
$branch = $pBranch !== false && $pPass !== false ? substr($sw, $pBranch, $pPass - $pBranch) : '';
check('the branch stores nothing (no caches.* / cache.put)', $branch !== '' && !str_contains($branch, 'caches.') && !str_contains($branch, '.put('));
check('/offline-desk.html is in the precache list (the card links to it)', str_contains($sw, "  '/offline-desk.html'") && is_file($ROOT . '/offline-desk.html'));

$node = trim((string) shell_exec((PHP_OS_FAMILY === 'Windows' ? 'where node' : 'command -v node') . ' 2>' . (PHP_OS_FAMILY === 'Windows' ? 'NUL' : '/dev/null')));
$node = $node !== '' ? strtok($node, "\r\n") : '';
if ($node === '') {
    echo "        (node not found: the sw.js run below is skipped)\n";
} else {
    $js = <<<'JS'
'use strict';
const fs = require('fs'), vm = require('vm');
const src = fs.readFileSync(process.argv[2], 'utf8');
class H { constructor(o) { this.m = {}; Object.keys(o || {}).forEach(k => { this.m[k.toLowerCase()] = String(o[k]); }); } get(k) { const v = this.m[String(k).toLowerCase()]; return v === undefined ? null : v; } }
class R { constructor(b, i) { i = i || {}; this.body = b == null ? '' : String(b); this.status = i.status || 200; this.statusText = i.statusText || ''; this.ok = this.status >= 200 && this.status < 300; this.headers = new H(i.headers); } async text() { return this.body; } clone() { return new R(this.body, { status: this.status, headers: this.headers.m }); } }
function load(host, fetchImpl) {
  const L = {}, opened = [];
  const caches = { open: async n => { opened.push(n); return { match: async () => undefined, put: async () => { opened.push('PUT ' + n); }, keys: async () => [], delete: async () => true }; }, keys: async () => [], delete: async () => true, match: async () => undefined };
  const self_ = { location: new URL('https://' + host + '/sw.js'), addEventListener: (t, f) => { L[t] = f; }, skipWaiting: async () => {}, clients: { claim: async () => {}, matchAll: async () => [] }, registration: {} };
  const sb = { self: self_, caches, fetch: fetchImpl, Response: R, Request: function (u) { return { url: String(u), method: 'GET' }; }, URL, console, setTimeout, clearTimeout, AbortController };
  sb.globalThis = sb; vm.createContext(sb); vm.runInContext(src, sb, { filename: 'sw.js' });
  return { L, opened, sb };
}
async function go(w, host, path, mode) {
  let p = null;
  w.L.fetch({ request: { url: 'https://' + host + path, method: 'GET', mode, destination: mode === 'navigate' ? 'document' : 'script' }, respondWith: x => { p = x; }, waitUntil: () => {} });
  return p ? await p : null;
}
(async () => {
  const out = {};
  const STAFF = 'www.shreehariglobal.network', CUST = 'www.shreehariglobal.in';
  const down = async () => { throw new TypeError('Failed to fetch'); };
  let w = load(STAFF, down);
  out.staffDoor = w.sb.STAFF_DOOR === true;
  let r = await go(w, STAFF, '/admin/seatmap.php', 'navigate');
  out.offStatus = r ? r.status : null;
  out.offType = r ? r.headers.get('content-type') : null;
  out.offCache = r ? r.headers.get('cache-control') : null;
  out.offBody = r ? r.body : '';
  out.offOpened = w.opened.slice();
  r = await go(w, STAFF, '/admin/api/search.php?q=1', 'cors');
  out.apiTouched = r !== null;
  const page = new R('<html>LIVE</html>', { status: 200, headers: { 'Content-Type': 'text/html' } });
  w = load(STAFF, async () => page);
  r = await go(w, STAFF, '/admin/home.php', 'navigate');
  out.onlineSame = r === page;
  out.onlineOpened = w.opened.slice();
  w = load(CUST, down);
  r = await go(w, CUST, '/admin/seatmap.php', 'navigate');
  out.custTouched = r !== null;
  process.stdout.write(JSON.stringify(out));
})().catch(e => { process.stdout.write(JSON.stringify({ error: String(e && e.stack || e) })); });
JS;
    $tmp = tempnam(sys_get_temp_dir(), 'mg3p5') . '.js';
    file_put_contents($tmp, $js);
    $raw = (string) shell_exec(escapeshellarg($node) . ' ' . escapeshellarg($tmp) . ' ' . escapeshellarg($ROOT . '/sw.js') . ' 2>&1');
    @unlink($tmp);
    @unlink(substr($tmp, 0, -3));
    $j = json_decode($raw, true);
    if (!is_array($j) || isset($j['error'])) {
        check('sw.js runs in node', false, mb_substr($raw, 0, 400));
    } else {
        check('the .network host is the staff door', $j['staffDoor'] === true);
        check('staff door, /admin page, no network: 503 card', $j['offStatus'] === 503, (string) $j['offStatus']);
        check('…as html, never stored by the browser (no-store)', str_starts_with((string) $j['offType'], 'text/html') && $j['offCache'] === 'no-store');
        $b = (string) $j['offBody'];
        check('…Nepali first: इन्टरनेट छैन · No internet', str_contains($b, '<h1>इन्टरनेट छैन · No internet</h1>'));
        check('…Retry button >= 48px that reloads', str_contains($b, 'onclick="location.reload()">फेरि · Retry</button>') && str_contains($b, 'button{min-height:48px'));
        check('…link to the offline desk, 48px line', str_contains($b, '<a href="/offline-desk.html">अफलाइन डेस्क · Offline desk</a>') && str_contains($b, 'line-height:48px'));
        check('…text >= 14px (16px body, no smaller font-size)', str_contains($b, 'font:16px/1.5 system-ui') && !preg_match('/font-size:(1[0-3]|[0-9])px/', $b));
        check('…no animation in the card', !str_contains($b, 'animation') && !str_contains($b, 'transition'));
        check('offline card opened no cache', $j['offOpened'] === [], implode(',', $j['offOpened']));
        check('online: the network answer is passed through as it is', $j['onlineSame'] === true);
        check('online: nothing cached', $j['onlineOpened'] === [], implode(',', $j['onlineOpened']));
        check('staff door /admin API fetch (not a navigation): untouched', $j['apiTouched'] === false);
        check('customer door /admin navigation: untouched (as before)', $j['custTouched'] === false);
    }
}

echo "\n  $PASS passed, $FAIL failed\n";
exit($FAIL === 0 ? 0 : 1);
