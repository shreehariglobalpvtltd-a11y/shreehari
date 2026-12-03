<?php
/**
 * =====================================================================
 *  sajilo2-users-gate-test.php — sj2 (3 Dec 2026, owner: "मेरो लागि मात्र").
 *
 *  sajilo_ui_users = comma list of staff ids. With the switch ON:
 *    blank list  -> everyone (staff hosts, customer site, drivers) as before;
 *    with ids    -> only those signed-in staff get the Sajilo screen; any other
 *                   staff, the customer site (index.php) and drivers keep the
 *                   old page exactly.
 *  Switch OFF -> nothing for anyone, whatever the list says.
 *
 *     php -c .claude/php-dev.ini tests/sajilo2-users-gate-test.php
 *     SHG_TEST_BASE=http://localhost:9014 ... (adds the served customer page)
 * =====================================================================
 */
declare(strict_types=1);
if (PHP_SAPI !== 'cli') { http_response_code(403); exit('CLI only.'); }

require_once dirname(__DIR__) . '/includes/bootstrap.php';
require_once dirname(__DIR__) . '/admin/_guard.php';
require_once INCLUDE_PATH . '/sajilohome.php';

$PASS = 0; $FAIL = 0;
function check(string $l, bool $ok, string $extra = ''): void {
    global $PASS, $FAIL;
    if ($ok) { $PASS++; echo "  \033[32mPASS\033[0m  $l\n"; }
    else     { $FAIL++; echo "  \033[31mFAIL\033[0m  $l" . ($extra !== '' ? ' — ' . mb_substr($extra, 0, 300) : '') . "\n"; }
}
function render(string $role): string {
    $sjRole = $role;
    ob_start();
    require dirname(__DIR__) . '/admin/_sajilo-host.php';
    return (string) ob_get_clean();
}
function setSj(bool $on, string $users): void {
    Settings::set('sajilo_ui_on', $on, 'bool', 'general', false);
    Settings::set('sajilo_ui_users', $users, 'string', 'general', false);
    Settings::flush();
}
function asStaff(int $id, string $role): void {
    $_SESSION = [ADMIN_SESSION_KEY => ['id' => $id, 'username' => 'sj2_' . $id, 'full_name' => 'Sj2 ' . $id, 'role' => $role,
        'permissions' => [], 'must_change_pw' => false, 'via_otp' => true, 'via' => 'test', 'logged_in_at' => time(), 'last_seen' => time()]];
}
function served(): ?string {
    $base = getenv('SHG_TEST_BASE');
    if (!$base) { return null; }
    $ctx = stream_context_create(['http' => ['timeout' => 30, 'header' => "User-Agent: Mozilla/5.0 (Linux; Android 13)\r\n"]]);
    return (string) @file_get_contents(rtrim($base, '/') . '/?sj2=' . mt_rand(), false, $ctx);
}

$ROOT = dirname(__DIR__);
$savedOn = Database::fetch("SELECT svalue, stype FROM settings WHERE skey = 'sajilo_ui_on'");
$savedUs = Database::fetch("SELECT svalue, stype FROM settings WHERE skey = 'sajilo_ui_users'");
Database::run("DELETE FROM admins WHERE username IN ('sj2_owner_t', 'sj2_agent_t')");
$owner = (int) Database::insert('admins', ['username' => 'sj2_owner_t', 'password_hash' => password_hash('Sj2-Own#2026', PASSWORD_DEFAULT),
    'full_name' => 'Sj2 Owner', 'role' => 'superadmin', 'phone' => '+977 9812300091', 'is_active' => 1, 'must_change_pw' => 0]);
$agent = (int) Database::insert('admins', ['username' => 'sj2_agent_t', 'password_hash' => password_hash('Sj2-Agt#2026', PASSWORD_DEFAULT),
    'full_name' => 'Sj2 Agent', 'role' => 'agent', 'phone' => '+977 9812300092', 'is_active' => 1, 'must_change_pw' => 0]);

echo "\n=== sj2 Sajilo for named staff only ===\n\n";
try {
    /* source pins */
    $idx = (string) file_get_contents($ROOT . '/index.php');
    $drv = (string) file_get_contents($ROOT . '/api/driver.php');
    $es  = (string) file_get_contents($ROOT . '/admin/easy-settings.php');
    check('index.php: customer flag needs a BLANK sajilo_ui_users', str_contains($idx, "Settings::getBool('sajilo_ui_on', false) && trim(Settings::getString('sajilo_ui_users', '')) === ''"));
    check('api/driver.php: crew.sajiloUi needs a BLANK sajilo_ui_users', str_contains($drv, "Settings::getBool('sajilo_ui_on', false) && trim(Settings::getString('sajilo_ui_users', '')) === ''"));
    check('easy-settings lists sajilo_ui_users (text, digits + commas)', str_contains($es, "'sajilo_ui_users' => [") && str_contains($es, "'re' => '/^[1-9]\\d{0,8}(\\s*,\\s*[1-9]\\d{0,8}){0,49}$/'"));

    $qk = (string) file_get_contents($ROOT . '/assets/js/42-sajilo-quick.js');
    check('quick ticket hides the old #sbBar only while its card is on screen', str_contains($qk, "getElementById('sbBar')") && str_contains($qk, 'IntersectionObserver') && str_contains($qk, "rootMargin:'-90px 0px 0px 0px'") && str_contains($qk, "getComputedStyle(sb).position==='fixed'"));
    check('quick ticket JS within budget (<= 15 KB)', strlen($qk) <= 15360, (string) strlen($qk));

    /* only() parsing */
    setSj(true, ' 1, 22 ,1 ');
    check('only(): " 1, 22 ,1 " -> [1, 22]', SajiloHome::only() === [1, 22], json_encode(SajiloHome::only()));
    setSj(true, '');
    check('only(): blank -> []', SajiloHome::only() === []);

    $re = '/^[1-9]\d{0,8}(\s*,\s*[1-9]\d{0,8}){0,49}$/';
    check('easy-settings regex: "1" and "1, 22" ok; "0", "01", "hari", "1,,2" refused',
        preg_match($re, '1') === 1 && preg_match($re, '1, 22') === 1
        && preg_match($re, '0') === 0 && preg_match($re, '01') === 0 && preg_match($re, 'hari') === 0 && preg_match($re, '1,,2') === 0);

    /* review fix: a list with no valid id = NOBODY (a list never opens the screen wider) */
    foreach (['0', '0, 00', 'hari', ' me only '] as $bad) {
        setSj(true, $bad);
        asStaff($owner, 'superadmin');
        $a = SajiloHome::on();
        asStaff($agent, 'agent');
        check('ON + list "' . $bad . '": nobody (owner, agent), not for everyone', !$a && !SajiloHome::on() && render('agent') === '' && SajiloHome::listed() && !SajiloHome::forEveryone());
    }
    setSj(true, '   ');
    check('ON + list of spaces only = blank = everyone', !SajiloHome::listed() && SajiloHome::forEveryone());
    $_SESSION = [];

    /* switch OFF: nothing for anyone */
    setSj(false, (string) $owner);
    asStaff($owner, 'superadmin');
    check('OFF + owner listed: owner gets nothing', render('admin') === '' && !SajiloHome::on());
    check('OFF: forEveryone() false', SajiloHome::forEveryone() === false);

    /* ON + owner only */
    setSj(true, (string) $owner);
    asStaff($owner, 'superadmin');
    $h = render('admin');
    check('ON + owner listed: owner gets #sjHome (admin)', str_contains($h, 'id="sjHome"') && str_contains($h, 'data-role="admin"'), $h);
    check('ON + owner listed: owner gets the quick ticket host too', str_contains(render('quick'), 'data-role="quick"'));
    $_GET['classic'] = '1';
    check('ON + owner listed + ?classic=1: old page', render('admin') === '');
    unset($_GET['classic']);
    asStaff($agent, 'agent');
    check('ON + owner listed: another staff (agent) gets NOTHING', render('agent') === '' && render('quick') === '' && !SajiloHome::on());
    $_SESSION = [];
    check('ON + owner listed: nobody signed in gets nothing', !SajiloHome::on());
    check('ON + owner listed: forEveryone() false (customer site + drivers stay old)', SajiloHome::forEveryone() === false);

    /* ON + blank list = everyone, as before */
    setSj(true, '');
    asStaff($agent, 'agent');
    check('ON + blank list: agent gets it (old behaviour)', str_contains(render('agent'), 'data-role="agent"'));
    check('ON + blank list: forEveryone() true', SajiloHome::forEveryone() === true);

    /* served customer page */
    setSj(true, (string) $owner);
    $page = served();
    if ($page === null) {
        echo "  (skip served checks: SHG_TEST_BASE not set)\n";
    } else {
        check('served: ON + owner listed -> customer page has no sajilo bytes', $page !== '' && stripos($page, 'sajilo') === false && !str_contains($page, 'sjCust'));
        setSj(true, '');
        $page2 = (string) served();
        check('served: ON + blank list -> customer page has the sajilo home', str_contains($page2, 'id="sjCust"') && str_contains($page2, '"sajilo_ui_on":true'));
        setSj(false, '');
        $page3 = (string) served();
        check('served: OFF -> no sajilo bytes', $page3 !== '' && stripos($page3, 'sajilo') === false);
    }
} finally {
    foreach (['sajilo_ui_on' => $savedOn, 'sajilo_ui_users' => $savedUs] as $k => $row) {
        if ($row === null) {
            Database::run('DELETE FROM settings WHERE skey = ?', [$k]);
        } else {
            Database::run('UPDATE settings SET svalue = ?, stype = ? WHERE skey = ?', [$row['svalue'], $row['stype'], $k]);
        }
    }
    Settings::flush();
    Database::run("DELETE FROM admins WHERE username IN ('sj2_owner_t', 'sj2_agent_t')");
    $_SESSION = [];
}
echo "\n  $PASS passed, $FAIL failed\n";
exit($FAIL ? 1 : 0);
