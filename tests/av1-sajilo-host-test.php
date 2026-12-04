<?php
/**
 * =====================================================================
 *  av1-sajilo-host-test.php — Sajilo host snippet (2 Dec 2026, av1 item k).
 *
 *  OFF (sajilo_ui_on = 0, the default) the snippet prints nothing at all, so
 *  admin/home.php and admin/smartbook.php are byte-identical (mg3-p6:
 *  admin/agent-home.php no longer hosts it); ?classic=1 also prints nothing; ON it prints #sjHome with the
 *  role, window.SJ_HOME = HomeFeed data + v/sj_role/csrf/more, and B's three
 *  assets. An agent's SJ_HOME never carries a company figure.
 *
 *     php -c .claude/php-dev.ini tests/av1-sajilo-host-test.php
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
    else     { $FAIL++; echo "  \033[31mFAIL\033[0m  $l" . ($extra !== '' ? ' — ' . mb_substr($extra, 0, 400) : '') . "\n"; }
}
function render(string $role): string {
    $sjRole = $role;
    ob_start();
    require dirname(__DIR__) . '/admin/_sajilo-host.php';
    return (string) ob_get_clean();
}

$ROOT = dirname(__DIR__);
$saved = Database::fetch("SELECT svalue FROM settings WHERE skey = 'sajilo_ui_on'");
$savedUs = Database::fetch("SELECT svalue, stype FROM settings WHERE skey = 'sajilo_ui_users'");   // sj2: a staff list would hide the host from this test's agent
Settings::set('sajilo_ui_users', '', 'string', 'general', false); Settings::flush();
Database::run("DELETE FROM admins WHERE username = 'av1_sj_agent'");
$aid = (int) Database::insert('admins', ['username' => 'av1_sj_agent', 'password_hash' => password_hash('Av1-Sj#2026', PASSWORD_DEFAULT),
    'full_name' => 'Sajilo Agent', 'role' => 'agent', 'phone' => '+977 9812300074', 'is_active' => 1, 'must_change_pw' => 0]);
$_SESSION = [ADMIN_SESSION_KEY => ['id' => $aid, 'username' => 'av1_sj_agent', 'full_name' => 'Sajilo Agent', 'role' => 'agent',
    'permissions' => [], 'must_change_pw' => false, 'via_otp' => true, 'via' => 'test', 'logged_in_at' => time(), 'last_seen' => time()]];

echo "\n=== av1 Sajilo host ===\n\n";
try {
    foreach (['admin/home.php', 'admin/smartbook.php'] as $f) {
        $src = (string) file_get_contents($ROOT . '/' . $f);
        check("$f includes _sajilo-host.php once", substr_count($src, "require __DIR__ . '/_sajilo-host.php';") === 1);
        check("$f: the include line ends in ?> + newline (PHP eats it: no stray output)", (bool) preg_match("/_sajilo-host\\.php'; \\/\\*[^*]*\\*\\/ \\?>\\r?\\n/", $src));
    }
    // mg3-p6: agent-home.php is the agent's Wallet / account page now (Home = home.php draws the Sajilo home)
    check('admin/agent-home.php no longer includes _sajilo-host.php (mg3-p6)', !str_contains((string) file_get_contents($ROOT . '/admin/agent-home.php'), '_sajilo-host.php'));

    Settings::set('sajilo_ui_on', false, 'bool', 'general', false); Settings::flush();
    foreach (['agent', 'quick', 'admin'] as $r) {
        check("OFF: role $r prints nothing", render($r) === '');
    }
    Settings::set('sajilo_ui_on', true, 'bool', 'general', false); Settings::flush();
    $_GET['classic'] = '1';
    check('ON + ?classic=1 prints nothing', render('agent') === '');
    unset($_GET['classic']);

    $html = render('agent');
    check('ON: #sjHome with data-role', str_contains($html, '<div id="sjHome" class="sj" data-role="agent"></div>'), $html);
    check('ON: sajilo.css + 41 + 42 scripts', str_contains($html, 'assets/css/sajilo.css') && str_contains($html, 'assets/js/41-sajilo.js') && str_contains($html, 'assets/js/42-sajilo-staff.js'));
    $json = preg_match('/window\.SJ_HOME = (.*);<\/script>/', $html, $m) === 1 ? json_decode($m[1], true) : null;
    check('ON: window.SJ_HOME is valid JSON', is_array($json), $m[1] ?? '');
    check('SJ_HOME: v 1, sj_role, role agent', ($json['v'] ?? 0) === 1 && ($json['sj_role'] ?? '') === 'agent' && ($json['role'] ?? '') === 'agent', json_encode($json));
    check('SJ_HOME: csrf = the session token', ($json['csrf'] ?? '') === Security::csrfToken() && strlen((string) $json['csrf']) === 64);
    check('SJ_HOME: wallet / today / buses (HomeFeed agent)', array_key_exists('wallet', $json) && isset($json['today'], $json['buses']));
    check('SJ_HOME: more[] rows with group/label/href', is_array($json['more'] ?? null) && ($json['more'] === [] || isset($json['more'][0]['href'], $json['more'][0]['label'])));
    $sub = ['kind' => 'staff', 'id' => $aid, 'role' => 'agent', 'perms' => [], 'name' => 'Sajilo Agent'];
    $api = HomeFeed::for($sub);
    $page = $json;
    unset($page['v'], $page['sj_role'], $page['csrf'], $page['more']);
    check('SJ_HOME minus page keys == /api/v2/home data for the same person', json_encode($page) === json_encode($api), json_encode(array_keys($page)) . ' vs ' . json_encode(array_keys($api)));
    check('an agent\'s SJ_HOME has no company figure', !str_contains($m[1] ?? '', 'active_agents') && !isset($json['numbers']));
    check('</script> inside data cannot break out (JSON_HEX_TAG)', !preg_match('/<\/script>.*<\/script>.*window/s', $html));
    $q = render('quick');
    check('quick: order:0 rule for smartbook', str_contains($q, 'main.wrap>#sjHome{order:0}'));
} finally {
    if ($saved === null) {
        Database::run("DELETE FROM settings WHERE skey = 'sajilo_ui_on'");
    } else {
        Database::run("UPDATE settings SET svalue = :v WHERE skey = 'sajilo_ui_on'", ['v' => $saved['svalue']]);
    }
    if ($savedUs === null) {
        Database::run("DELETE FROM settings WHERE skey = 'sajilo_ui_users'");
    } else {
        Database::run("UPDATE settings SET svalue = :v, stype = :t WHERE skey = 'sajilo_ui_users'", ['v' => $savedUs['svalue'], 't' => $savedUs['stype']]);
    }
    Settings::flush();
    Database::run('DELETE FROM admins WHERE id = :i', ['i' => $aid]);
}

echo "\n" . ($FAIL === 0 ? "\033[32mALL PASSED\033[0m" : "\033[31mFAILED: $FAIL\033[0m") . " ($PASS passed)\n";
exit($FAIL === 0 ? 0 : 1);
