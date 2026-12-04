<?php
/**
 * =====================================================================
 *  mg3-p6-test.php — 5 Dec 2026 (mg3 pick p6): ONE Home + ONE Wallet
 *  for agents, Nepali-first "My ..." names.
 *
 *    includes/rolemenu.php
 *      - Home hub = home.php only (the mg2 grid) for every role;
 *      - agent-home.php (मेरो हिसाब · My account) leads Money > Agents' money,
 *        and an agent's पैसा row opens it (settlements.php while it is off);
 *      - agent rows: book, home, tickets, money, ... so the phone bar
 *        (first four) is Book / गृह / Tickets / पैसा;
 *      - an agent's "My ..." pages: Nepali first, admin_nav()'s English kept.
 *    assets/js/42-sajilo-staff.js
 *      - Sajilo staff screen: Home -> /admin/home.php for every role,
 *        an agent's Wallet nav / tile / card -> /admin/agent-home.php.
 *
 *  Static checks + RoleMenu::build() on made-up lists + a CLI render as a
 *  throw-away agent (mg3p6t_agent), deleted at the end. Reads settings only.
 *
 *    php -c <ini> tests/mg3-p6-test.php
 * =====================================================================
 */
declare(strict_types=1);
if (PHP_SAPI !== 'cli') { http_response_code(403); exit('CLI only.'); }

$_SERVER['SCRIPT_NAME']    = '/admin/settlements.php';
$_SERVER['REQUEST_METHOD'] = 'GET';
$_SERVER['HTTP_HOST']      = 'localhost';
require_once dirname(__DIR__) . '/admin/_guard.php';

$PASS = 0; $FAIL = 0;
function check(string $l, bool $ok, string $extra = ''): void {
    global $PASS, $FAIL;
    if ($ok) { $PASS++; echo "  PASS  $l\n"; }
    else     { $FAIL++; echo "  FAIL  $l" . ($extra !== '' ? " — $extra" : '') . "\n"; }
}
function section(string $s): void { echo "-- $s --\n"; }

echo "\n=== mg3-p6: one Home + one Wallet for agents ===\n\n";

section('rolemenu config');
$hubs = RoleMenu::hubs();
check('Home hub holds home.php only (one Home for every role)', ($hubs['home']['tabs']['home'][2] ?? null) === ['home.php'], json_encode($hubs['home']['tabs']['home'][2] ?? null));
check("agent-home.php leads Money > Agents' money", (($hubs['money']['tabs']['agents'][2] ?? [])[0] ?? '') === 'agent-home.php'
    && in_array('settlements.php', $hubs['money']['tabs']['agents'][2] ?? [], true));
check('index: agent-home.php sits in money / agents', (RoleMenu::index()['agent-home.php'] ?? null) === ['money', 'agents']);
check('agent-home.php is named मेरो हिसाब · My account', (RoleMenu::pageLabels()['agent-home.php'] ?? null) === ['मेरो हिसाब', 'My account']);
$def = RoleMenu::defaultRoles();
check('agent rows: book, home, tickets, money, buses, people, reports', ($def['agent'] ?? []) === ['book', 'home', 'tickets', 'money', 'buses', 'people', 'reports'], json_encode($def['agent'] ?? null));
check('agent phone bar (first 4): book / home / tickets / money', array_slice($def['agent'] ?? [], 0, 4) === ['book', 'home', 'tickets', 'money']);
check('counter rows unchanged', ($def['counter'] ?? []) === ['book', 'tickets', 'buses', 'money', 'home']);
check('super-admin rows unchanged', ($def['superadmin'] ?? []) === ['home', 'book', 'tickets', 'buses', 'money', 'people', 'reports', 'settings']);
check('agent rows within the cap', count($def['agent'] ?? []) <= RoleMenu::MAX_MAIN);

section('"My ..." names');
$plain = static fn(string $s): string => $s;
$lbl = static fn(string $href, string $label): array => RoleMenu::pageLabel(['href' => $href, 'label' => $label], $plain);
$wantMy = [
    ['bookings.php', 'My Tickets', 'मेरा टिकट'], ['agent-sales.php', 'My Sales', 'मेरो बिक्री'],
    ['agent-passengers.php', 'My Passengers', 'मेरा यात्रु'], ['settlements.php', 'My Settlements', 'मेरो सेटलमेन्ट'],
    ['agent-statement.php', 'My Monthly Statement', 'मेरो स्टेटमेन्ट'], ['agent.php', 'My Agent Dashboard', 'मेरो प्यानल'],
    ['/me/', 'My ID & Wallet', 'मेरो ID र वालेट'],
];
foreach ($wantMy as [$h, $en, $ne]) {
    $got = $lbl($h, $en);
    check("$h: [$ne, $en] (English kept as admin_nav() wrote it)", $got === [$ne, $en], json_encode($got, JSON_UNESCAPED_UNICODE));
}
check('a "My ..." label with its own Nepali after "·" keeps it (ticket statement)', $lbl('ticket-statement.php', 'My Ticket Statement · मेरो टिकट') === ['मेरो टिकट', 'My Ticket Statement']);
check('a "My ..." page not on the list keeps the old rule (no Nepali invented)', $lbl('nope.php', 'My Thing') === ['', 'My Thing']);
check('the office name is untouched (Tickets Register -> टिकट रजिस्टर)', $lbl('bookings.php', 'Tickets Register') === ['टिकट रजिस्टर', 'Tickets register']);
check('the office settlements name is untouched', $lbl('settlements.php', 'Commission & Wallet Settlements') === ['कमिसन र सेटलमेन्ट', 'Settlements']);

section('build() on made-up lists');
$it = static fn(string $h): array => ['href' => $h, 'label' => $h, 'icon' => 'doc', 'section' => ''];
$base = array_map($it, ['home.php', 'quick-ticket.php', 'bookings.php', 'settlements.php', 'agent-statement.php', 'shift.php', 'map.php', '/me/', 'ticket-statement.php']);
$rows = static fn(array $items): array => array_column(RoleMenu::build($items, 'agent', ['hidden' => [], 'role_hubs' => RoleMenu::defaultFor('agent')])['main'], 'href', 'key');
$withHome = $rows(array_merge($base, [$it('agent-home.php')]));
check('agent: Home row opens home.php', ($withHome['home'] ?? '') === 'home.php', json_encode($withHome));
check('agent: Money row opens agent-home.php when it is in the menu', ($withHome['money'] ?? '') === 'agent-home.php', json_encode($withHome));
check('agent: first four rows book / home / tickets / money', array_slice(array_keys($withHome), 0, 4) === ['book', 'home', 'tickets', 'money'], json_encode(array_keys($withHome)));
$noHome = $rows($base);
check('agent_home_on = 0 (no agent-home.php): Money opens settlements.php as before', ($noHome['money'] ?? '') === 'settlements.php', json_encode($noHome));
$office = array_column(RoleMenu::build(array_map($it, ['home.php', 'payments.php', 'settlements.php', 'cash-book.php']), 'accountant', ['hidden' => []])['main'], 'href', 'key');
check('accountant: Money row still opens payments.php', ($office['money'] ?? '') === 'payments.php', json_encode($office));

section('JS: Sajilo staff screen');
$js = (string) file_get_contents(dirname(__DIR__) . '/assets/js/42-sajilo-staff.js');
check('Home nav -> /admin/home.php for every role, label t(home)', str_contains($js, "{key:'home',icon:'🏠',label:t('home'),href:AD+'home.php'}") && !str_contains($js, "(ag?'agent-':'')"));
check('agent Wallet nav -> agent-home.php, label t(wal)', str_contains($js, "ag?{key:'wallet',icon:'💰',label:t('wal'),href:AW}") && str_contains($js, "AW=AD+'agent-home.php'"));
check('agent wal tile + wallet card -> agent-home.php', str_contains($js, "ag?T('wal','💰',AW,t('wals'))") && str_contains($js, "rb:td.commission!=Z?M(td.commission):'',href:AW}"));
check('no settlements.php link left in the staff screen', !str_contains($js, 'settlements.php'));
// review fix: Wallet (agent-home.php) must not draw the Sajilo home again - else Wallet looks like a second Home
$ah = (string) file_get_contents(dirname(__DIR__) . '/admin/agent-home.php');
check('agent-home.php (Wallet) does not host the Sajilo home; home.php still does',
    !str_contains($ah, '_sajilo-host.php') && str_contains((string) file_get_contents(dirname(__DIR__) . '/admin/home.php'), "require __DIR__ . '/_sajilo-host.php';"));
check('agent-home.php: the replaced line still ends in ?> + newline (no stray output)', (bool) preg_match("~<\\?php /\\* mg3-p6: no Sajilo home[^*]*\\*/ \\?>\\r?\\n~", $ah));
check("a 'home' key: गृह / होम / Home; 'Agent' -> एजेन्ट", str_contains($js, " old home',{") && str_contains($js, "पुरानो Home|गृह'") && str_contains($js, "पुराना Home|होम'")
    && str_contains($js, 'Classic home|Home"') && str_contains($js, '|बस|एजेन्ट|बिक्री|'));
if (preg_match("~tb\('([^']+)',\{\nne:'([^']*)',\nhi:'([^']*)',\nen:\"([^\"]*)\"~u", $js, $tm) === 1) {
    $nk = count(explode(' ', $tm[1]));
    check("the ne / hi / en tables line up with the $nk keys", count(explode('|', $tm[2])) === $nk && count(explode('|', $tm[3])) === $nk && count(explode('|', $tm[4])) === $nk,
        count(explode('|', $tm[2])) . '/' . count(explode('|', $tm[3])) . '/' . count(explode('|', $tm[4])));
} else {
    check('the staff string table is found', false);
}
check('staff script within its byte budget (15,360)', strlen($js) <= 15360, (string) strlen($js));

section('real agent login (throw-away account)');
$tag = 'mg3p6t_';
$cleanup = static function () use ($tag): void {
    foreach (Database::fetchAll('SELECT id FROM admins WHERE username LIKE :u', ['u' => $tag . '%']) as $r) {
        $id = (int) $r['id'];
        foreach (['ap_members' => 'admin_id', 'admin_profiles' => 'admin_id', 'admin_sessions' => 'admin_id', 'agent_ledger' => 'agent_admin_id'] as $t => $c) {
            try { Database::delete($t, $c . ' = :i', ['i' => $id]); } catch (Throwable $e) {}
        }
        Database::delete('admins', 'id = :i', ['i' => $id]);
    }
};
$cleanup();
register_shutdown_function($cleanup);
if (session_status() !== PHP_SESSION_ACTIVE) { @session_start(); }
$signIn = static function (int $id, string $role, string $user): void {
    $_SESSION[ADMIN_SESSION_KEY] = [
        'id' => $id, 'username' => $user, 'full_name' => 'Mg3p6 ' . ucfirst($role), 'role' => $role, 'permissions' => [],
        'must_change_pw' => false, 'logged_in_at' => time(), 'last_seen' => time(), 'checked_at' => time(),
    ];
};
try {
    $agId = (int) Database::insert('admins', ['username' => $tag . 'agent', 'password_hash' => password_hash('Mg3p6#agent2026x', PASSWORD_DEFAULT),
        'full_name' => 'Mg3p6 Agent', 'phone' => null, 'role' => 'agent', 'is_active' => 1, 'must_change_pw' => 0]);
    check('throw-away agent created', $agId > 0);
    $signIn($agId, 'agent', $tag . 'agent');
    $nav = admin_nav();
    $hrefs = array_column($nav, 'href');
    $agHomeOn = in_array('agent-home.php', $hrefs, true);
    echo '        agent_home_on: ' . ($agHomeOn ? 'on' : 'off') . ', one door: ' . (in_array('home.php', $hrefs, true) ? 'on' : 'off') . "\n";
    $built = RoleMenu::build($nav, 'agent', ['role_hubs' => RoleMenu::defaultFor('agent')]);
    $main = array_column($built['main'], 'href', 'key');
    if (in_array('home.php', $hrefs, true)) {
        check('agent: Home row -> home.php (the mg2 grid)', ($main['home'] ?? '') === 'home.php', json_encode($main));
        check('agent: rows start book / home / tickets / money', array_slice(array_keys($main), 0, 4) === ['book', 'home', 'tickets', 'money'], json_encode(array_keys($main)));
    }
    check('agent: Money row -> ' . ($agHomeOn ? 'agent-home.php' : 'settlements.php'), ($main['money'] ?? '') === ($agHomeOn ? 'agent-home.php' : 'settlements.php'), json_encode($main));
    $names = [];
    foreach ($nav as $n) { $names[(string) $n['href']] = admin_hub_label($n); }
    foreach (['bookings.php' => 'मेरा टिकट · My Tickets', 'settlements.php' => 'मेरो सेटलमेन्ट · My Settlements', '/me/' => 'मेरो ID र वालेट · My ID & Wallet',
              'agent-sales.php' => 'मेरो बिक्री · My Sales', 'agent-passengers.php' => 'मेरा यात्रु · My Passengers'] as $h => $want) {
        if (isset($names[$h])) {
            check("agent menu + search name: $want", $names[$h] === $want, $names[$h]);
        }
    }
    if ($agHomeOn) {
        check('agent menu name: मेरो हिसाब · My account', ($names['agent-home.php'] ?? '') === 'मेरो हिसाब · My account', (string) ($names['agent-home.php'] ?? ''));
    }

    // the drawn page: the phone bar (only when the owner has not ticked agent rows by hand)
    $over = RoleMenu::roleOverrides();
    if (RoleMenu::bottomBarOn() && !isset($over['agent'])) {
        $_SERVER['SCRIPT_NAME'] = '/admin/settlements.php';
        admin_hub_menu(null, true);
        ob_start();
        admin_header('My Settlements', 'settlements');
        admin_footer();
        $html = (string) ob_get_clean();
        $bar = preg_match('~<nav class="hm-bar".*?</nav>~s', $html, $bm) === 1 ? $bm[0] : '';
        preg_match_all('~<a[^>]*href="([^"]+)"~', $bar, $am);
        $barHrefs = $am[1] ?? [];
        echo '        bar: ' . implode(' ', $barHrefs) . "\n";
        check('phone bar drawn with 4 rows', count($barHrefs) === 4);
        if (in_array('home.php', $hrefs, true)) {
            check('phone bar: गृह (2nd) -> /admin/home.php', ($barHrefs[1] ?? '') === '/admin/home.php' && str_contains($bar, '<b>गृह</b>'));
        }
        check('phone bar: पैसा (4th) -> ' . ($agHomeOn ? '/admin/agent-home.php' : '/admin/settlements.php'),
            ($barHrefs[3] ?? '') === ($agHomeOn ? '/admin/agent-home.php' : '/admin/settlements.php') && str_contains($bar, '<b>पैसा</b>'));
        check('the drawn menu names the page Nepali first', str_contains($html, 'मेरो सेटलमेन्ट · My Settlements'));
    } else {
        echo "        (bar render skipped: bottom bar off or agent rows ticked by hand in rolemenu_roles)\n";
    }

    // the office: unchanged
    $signIn(1, 'superadmin', 'mg3p6_superadmin');
    $saNav = admin_nav();
    check('super-admin: agent-home.php is not in the menu', !in_array('agent-home.php', array_column($saNav, 'href'), true));
    $sa = RoleMenu::build($saNav, 'superadmin', ['role_hubs' => RoleMenu::defaultFor('superadmin')]);
    check('super-admin: all eight rows, Home first, Home -> home.php', array_column($sa['main'], 'key') === ['home', 'book', 'tickets', 'buses', 'money', 'people', 'reports', 'settings']
        && (array_column($sa['main'], 'href', 'key')['home'] ?? '') === 'home.php');
    $saNames = [];
    foreach ($saNav as $n) { $saNames[(string) $n['href']] = admin_hub_label($n); }
    check('super-admin: office names unchanged (टिकट रजिस्टर · Tickets register)', ($saNames['bookings.php'] ?? '') === 'टिकट रजिस्टर · Tickets register', (string) ($saNames['bookings.php'] ?? ''));
} catch (Throwable $ex) {
    check('no exception', false, get_class($ex) . ': ' . $ex->getMessage() . ' @' . basename($ex->getFile()) . ':' . $ex->getLine());
} finally {
    unset($_SESSION[ADMIN_SESSION_KEY]);
}
$cleanup();
check('clean-up: no test account left', (int) Database::scalar('SELECT COUNT(*) FROM admins WHERE username LIKE :u', ['u' => $tag . '%'], 0) === 0);
echo "\n  $PASS passed, $FAIL failed\n";
exit($FAIL > 0 ? 1 : 0);
