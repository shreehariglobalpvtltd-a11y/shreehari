<?php
/**
 * =====================================================================
 *  acct2 (4 Dec 2026) - simple agent + password management.
 *
 *  Owner: "agent management, password management smooth, ramro, easily, sajilo, simple,
 *  khulla banaidinu". Checks:
 *
 *   A  static: people.php big search (56px / 18px, "नाम, कोड वा मोबाइल · Name, code or
 *      mobile"), cards with the 3 buttons + "+ नयाँ एजेन्ट · New agent"; login-reset.php
 *      ?id=, one big reset, copy + WhatsApp, open code login 1 h; every guard still there:
 *      staff.manage, CSRF, the credentials right, never your own, never the super-admin
 *      (page + EasyLogin::resetAdmin), login-requests.php CSRF + credentials gate before
 *      'open'; each file lints.
 *   B  live (shari_test only, throwaway accounts, deleted at the end):
 *      people.php search by name and by code shows the card and its 3 links;
 *      login-reset.php?id= shows the person + one reset button; POST resets to
 *      FirstName@2026 and shows it big with copy + wa.me; a super-admin's account and your
 *      own are refused (page and POST); a manager without the credentials right sees no
 *      button and is refused; a POST without the CSRF token is refused;
 *      login-requests.php act=open back=reset opens for 1 h and comes back (302),
 *      a manager's is still 403 with nothing opened.
 *
 *    php -c .claude/php-dev.ini tests/acct2-simple-accounts-test.php
 * =====================================================================
 */
declare(strict_types=1);
if (PHP_SAPI !== 'cli') { http_response_code(403); exit('CLI only.'); }

/* ---- child: one page in its own PHP process --------------------------------
   argv: --child <base64 json {admin, script, get, post, nocsrf}> */
if (($argv[1] ?? '') === '--child') {
    $cfg    = json_decode((string) base64_decode((string) ($argv[2] ?? '')), true) ?: [];
    $script = basename((string) ($cfg['script'] ?? 'people.php'));
    $post   = (array) ($cfg['post'] ?? []);
    $_SERVER['HTTP_HOST']      = 'localhost';
    $_SERVER['REMOTE_ADDR']    = '203.0.113.72';
    $_SERVER['REQUEST_METHOD'] = $post === [] ? 'GET' : 'POST';
    $_SERVER['SCRIPT_NAME']    = '/admin/' . $script;
    $_SERVER['REQUEST_URI']    = '/admin/' . $script;
    $_GET  = (array) ($cfg['get'] ?? []);
    $_POST = [];
    if (!defined('SHG_APP')) { define('SHG_APP', true); }
    require_once dirname(__DIR__) . '/includes/bootstrap.php';
    if (DB_NAME !== 'shari_test') { exit(2); }
    register_shutdown_function(static function (): void {
        $loc = '';
        foreach (headers_list() as $h) {
            if (stripos($h, 'Location:') === 0) { $loc = trim(substr($h, 9)); }
        }
        echo "\n<!--STATUS:" . (int) (http_response_code() ?: 200) . "-->\n<!--LOCATION:" . $loc . "-->\n";
    });
    $a = Database::fetch('SELECT * FROM admins WHERE id = :i', ['i' => (int) ($cfg['admin'] ?? 0)]);
    if ($a === null) { fwrite(STDERR, "no admin\n"); exit(3); }
    $_SESSION[ADMIN_SESSION_KEY] = [
        'id' => (int) $a['id'], 'username' => (string) $a['username'], 'full_name' => (string) ($a['full_name'] ?? ''),
        'role' => (string) $a['role'], 'permissions' => jsonColumn($a['permissions'] ?? null), 'last_seen' => time(),
    ];
    if ($post !== []) {
        $_POST = $post;
        if (empty($cfg['nocsrf'])) {
            $_POST[CSRF_TOKEN_NAME] = Security::csrfToken();
        }
    }
    $prev = null;
    $prev = set_error_handler(static function (int $sev, string $msg, string $f = '', int $l = 0) use (&$prev): bool {
        if (str_contains($msg, 'SHG_APP') && str_contains($msg, 'already defined')) { return true; }
        return is_callable($prev) ? (bool) $prev($sev, $msg, $f, $l) : false;
    });
    require dirname(__DIR__) . '/admin/' . $script;
    exit(0);
}

$ROOT = dirname(__DIR__);
$PASS = 0; $FAIL = 0;
function check(string $l, bool $ok, string $extra = ''): void {
    global $PASS, $FAIL;
    if ($ok) { $PASS++; echo "  PASS  $l\n"; } else { $FAIL++; echo "  FAIL  $l" . ($extra !== '' ? " — $extra" : '') . "\n"; }
}
function run(string $args): string {
    $ini = php_ini_loaded_file();
    $cmd = escapeshellarg(PHP_BINARY) . ($ini ? ' -c ' . escapeshellarg($ini) : '') . ' ' . $args;
    $p = proc_open($cmd, [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes);
    if (!is_resource($p)) { return ''; }
    $out = (string) stream_get_contents($pipes[1]) . (string) stream_get_contents($pipes[2]);
    fclose($pipes[1]); fclose($pipes[2]); proc_close($p);
    return $out;
}
function child(array $cfg): string {
    return run(escapeshellarg(__FILE__) . ' --child ' . escapeshellarg(base64_encode((string) json_encode($cfg))));
}
function status(string $out): int {
    return preg_match('/<!--STATUS:(\d+)-->/', $out, $m) === 1 ? (int) $m[1] : 0;
}
function location(string $out): string {
    return preg_match('/<!--LOCATION:([^>]*)-->/', $out, $m) === 1 ? trim($m[1]) : '';
}

echo "\n=== acct2: simple agent + password management ===\n\n";

/* ===================================================================== */
echo "-- A. static\n";
$pp = (string) file_get_contents($ROOT . '/admin/people.php');
$lr = (string) file_get_contents($ROOT . '/admin/login-reset.php');
$rq = (string) file_get_contents($ROOT . '/admin/login-requests.php');
$el = (string) file_get_contents($ROOT . '/includes/easylogin.php');
foreach (['admin/people.php', 'admin/login-reset.php', 'admin/login-requests.php'] as $f) {
    $o = run('-l ' . escapeshellarg($ROOT . '/' . $f));
    check("$f lints", str_contains($o, 'No syntax errors'), trim(substr($o, 0, 160)));
}
check('people.php: still staff.manage', str_contains($pp, "admin_boot('staff.manage')"));
check('people.php: big search box (56px, 18px) with the Nepali · English label',
    str_contains($pp, 'placeholder="नाम, कोड वा मोबाइल · Name, code or mobile"')
    && preg_match('/\.pp-big input\[type=search\]\{[^}]*min-height:56px;font-size:18px/', $pp) === 1);
check('people.php: card buttons - password (login-reset ?id=), details (team-member), card (visiting-cards ?id=)',
    str_contains($pp, 'href="/admin/login-reset.php?id=<?= $id ?>">🔑 पासवर्ड / PIN · Password</a>')
    && str_contains($pp, 'href="/admin/team-member.php?id=<?= $id ?>">📝 विवरण · Details</a>')
    && str_contains($pp, 'href="/admin/visiting-cards.php?id=<?= $id ?>">🪪 कार्ड · Card</a>'));
check('people.php: your own card goes to change-password.php, not the office reset', str_contains($pp, 'href="/admin/change-password.php">🔑 मेरो पासवर्ड · My password</a>'));
check('people.php: big "+ नयाँ एजेन्ट · New agent" to agent-quick.php', str_contains($pp, '<a class="pp-new" href="/admin/agent-quick.php">+ नयाँ एजेन्ट · New agent</a>'));
check('people.php: buttons >= 48px (cards 52px, search / new 56px)', preg_match('/\.pp-b\{[^}]*min-height:52px/', $pp) === 1 && preg_match('/\.pp-go,\.pp-new\{[^}]*min-height:56px/', $pp) === 1);
check('people.php: commission save still CSRF-checked + permission-checked', str_contains($pp, "if (!Security::verifyCsrf())") && str_contains($pp, '} elseif (!$canComm) {'));
check('people.php: the full table is kept (one tap away)', str_contains($pp, '📋 पूरा तालिका · Full table') && str_contains($pp, '<td data-label="Actions"><?= $actions($r) ?></td>'));
check('login-reset.php: still staff.manage + the credentials right', str_contains($lr, "admin_boot('staff.manage')") && str_contains($lr, "Auth::mayEditCredentials('staff.manage')"));
check('login-reset.php: CSRF checked first on POST, then the right', preg_match('/if \(!Security::verifyCsrf\(\)\) \{.*?\} elseif \(!\$may\) \{/s', $lr) === 1);
check('login-reset.php: never your own account (POST guard)', str_contains($lr, 'if ($id === $me) {') && str_contains($lr, 'आफ्नै खाता यहाँबाट रिसेट हुँदैन'));
check('login-reset.php: the reset is still EasyLogin::resetAdmin / resetDriver', str_contains($lr, 'EasyLogin::resetAdmin($id, $me)') && str_contains($lr, 'EasyLogin::resetDriver($id, $me)'));
check('login-reset.php: the one-person page blocks the super-admin and your own', str_contains($lr, "if ((string) \$p['role'] === 'superadmin') {") && str_contains($lr, "return 'owner';") && str_contains($lr, "return 'own';"));
check('login-reset.php: the list still leaves the super-admin out', str_contains($lr, "WHERE role <> 'superadmin' AND is_active = 1"));
check('easylogin.php: resetAdmin still refuses a super-admin + audits', preg_match("/function resetAdmin\(.*?if \(\(string\) \\\$a\['role'\] === 'superadmin'\) \{\s*throw new RuntimeException/s", $el) === 1
    && str_contains($el, "Logger::audit('admin.password_reset_default'"));
check('login-reset.php: forms carry the CSRF field', substr_count($lr, '<?= $csrf ?>') >= 4 && str_contains($lr, '$csrf = Security::csrfField();'));
check('login-reset.php: ?id= pre-fill, big result with copy + WhatsApp',
    str_contains($lr, "\$pick = max(0, (int) (\$_GET['id'] ?? 0));") && str_contains($lr, 'data-copy=') && str_contains($lr, '📲 WhatsApp मा पठाउनुहोस् · Send on WhatsApp') && str_contains($lr, "'https://wa.me/'"));
check('login-reset.php: second choice = existing "open code login" (login-requests act=open, back=reset)',
    str_contains($lr, 'action="/admin/login-requests.php"') && str_contains($lr, 'name="act" value="open"') && str_contains($lr, 'name="back" value="reset"'));
check('login-reset.php: big search 56px / 18px', preg_match('/\.lz-find input\{min-height:56px;font-size:18px/', $lr) === 1);
check('login-requests.php: CSRF + credentials gate still before "open"', preg_match("/if \(!Security::verifyCsrf\(\)\) \{.*?elseif \(in_array\(\\\$act, \['open', 'approve', 'issue', 'details'\], true\) && !\\\$mayCred\) \{.*?\} elseif \(\\\$act === 'open'\) \{/s", $rq) === 1);
check('login-requests.php: back=reset only after the open (its audit is in CodeLogin::officeOpen)', preg_match("/CodeLogin::officeOpen\(\\\$aid, \\\$me, \\\$rid\).*?\\\$_POST\['back'\] \?\? ''\) === 'reset'.*?Response::redirect\('admin\/login-reset\.php\?id=' \. \\\$aid\)/s", $rq) === 1);

/* ===================================================================== */
echo "\n-- B. live pages\n";
ob_start();
require_once $ROOT . '/includes/bootstrap.php';
if (session_status() !== PHP_SESSION_ACTIVE) { @session_start(); }
register_shutdown_function(static function (): void { while (ob_get_level() > 0) { ob_end_flush(); } });
ob_end_flush();
if (!defined('DB_NAME') || DB_NAME !== 'shari_test') {
    echo "  SKIP  not shari_test\n\n  $PASS passed, $FAIL failed\n";
    exit($FAIL === 0 ? 0 : 1);
}
require_once INCLUDE_PATH . '/codelogin.php';
require_once INCLUDE_PATH . '/easylogin.php';
require_once INCLUDE_PATH . '/agentwallet.php';

$PFX = 'acct2t_';
$codeUsed = 0;
$cleanup = static function () use ($PFX, &$codeUsed): void {
    foreach (Database::fetchAll("SELECT id FROM admins WHERE username LIKE '{$PFX}%'") as $r) {
        $id = (int) $r['id'];
        try { AgentWallet::setAgentCode($id, null); } catch (Throwable $e) {}
        foreach (['ap_members', 'admin_profiles', 'admin_sessions', 'login_recovery_requests', 'admin_devices', 'admin_remember'] as $t) {
            try { Database::delete($t, 'admin_id = :i', ['i' => $id]); } catch (Throwable $e) {}
        }
        try { Database::delete('admins', 'id = :i', ['i' => $id]); } catch (Throwable $e) { echo "  !! could not delete admin $id: " . $e->getMessage() . "\n"; }
    }
};
$cleanup();
register_shutdown_function($cleanup);

$mk = static function (string $u, string $role, string $name, array $perms = [], string $phone = '') use ($PFX): int {
    return (int) Database::insert('admins', [
        'username' => $PFX . $u, 'password_hash' => password_hash('Ac2@' . $u . '#9z', PASSWORD_BCRYPT),
        'full_name' => $name, 'role' => $role, 'phone' => $phone !== '' ? $phone : null, 'is_active' => 1, 'must_change_pw' => 0,
        'permissions' => $perms !== [] ? json_encode($perms) : null,
    ]);
};
$aSa    = $mk('sa', 'superadmin', 'Acct Two Owner');
$aSa2   = $mk('sa2', 'superadmin', 'Acct Two Partner');
$aAgent = $mk('agent', 'agent', 'Zubin Acctwo Kumar', [], '9000000412');
$aMgr   = $mk('mgr', 'manager', 'Acct Two Manager');
$hashOf = static fn(int $id): string => (string) Database::scalar('SELECT password_hash FROM admins WHERE id = :i', ['i' => $id], '');

// an agent code from the top of the range nobody holds
for ($n = AgentWallet::AGENT_CODE_MAX; $n > AgentWallet::AGENT_CODE_MAX - 200; $n--) {
    if (AgentWallet::adminForAgentCode($n) === null) { $codeUsed = $n; break; }
}
if ($codeUsed > 0) {
    try { AgentWallet::setAgentCode($aAgent, $codeUsed); } catch (Throwable $e) { $codeUsed = 0; }
}

$o = child(['admin' => $aSa, 'script' => 'people.php', 'get' => ['tab' => 'agents', 'q' => 'Acctwo']]);
check('people.php search by name: 200 + the agent\'s card', status($o) === 200 && str_contains($o, 'class="pp-card') && str_contains($o, 'Zubin Acctwo Kumar'), 'status ' . status($o));
check('people.php card: the 3 one-tap links for this person',
    str_contains($o, 'href="/admin/login-reset.php?id=' . $aAgent . '"') && str_contains($o, 'href="/admin/team-member.php?id=' . $aAgent . '"')
    && str_contains($o, 'href="/admin/visiting-cards.php?id=' . $aAgent . '"'));
check('people.php: big search + new agent on the page', str_contains($o, 'placeholder="नाम, कोड वा मोबाइल · Name, code or mobile"') && str_contains($o, '+ नयाँ एजेन्ट · New agent'));
if ($codeUsed > 0) {
    $o = child(['admin' => $aSa, 'script' => 'people.php', 'get' => ['tab' => 'agents', 'q' => (string) $codeUsed]]);
    check('people.php search by the bare agent number finds the card', str_contains($o, 'href="/admin/login-reset.php?id=' . $aAgent . '"'), 'code ' . $codeUsed);
    $o = child(['admin' => $aSa, 'script' => 'people.php', 'get' => ['tab' => 'agents', 'q' => 'SHG-' . str_pad((string) $codeUsed, 4, '0', STR_PAD_LEFT)]]);
    check('people.php search by SHG-code finds the card and shows the code', str_contains($o, 'href="/admin/login-reset.php?id=' . $aAgent . '"') && str_contains($o, 'SHG-' . str_pad((string) $codeUsed, 4, '0', STR_PAD_LEFT)));
} else {
    echo "  SKIP  no free agent code for the code search\n";
}
$o = child(['admin' => $aSa, 'script' => 'people.php', 'get' => ['tab' => 'all', 'q' => 'Acct Two Owner']]);
check('people.php: your own card has "My password", not the office reset', str_contains($o, '/admin/change-password.php') && !str_contains($o, 'href="/admin/login-reset.php?id=' . $aSa . '"'));

$o = child(['admin' => $aSa, 'script' => 'login-reset.php', 'get' => ['id' => $aAgent]]);
check('login-reset.php?id=: the person big + ONE reset button to Zubin@2026',
    status($o) === 200 && str_contains($o, 'class="lz-nm">Zubin Acctwo Kumar') && substr_count($o, 'Reset password to Zubin@2026') === 1
    && str_contains($o, 'name="kind" value="admin"'), 'status ' . status($o));
if (CodeLogin::ready()) {
    check('login-reset.php?id=: second choice "open code login for 1 h"', str_contains($o, 'Open code login for 1 h') && str_contains($o, 'name="aid" value="' . $aAgent . '"'));
}
$before = $hashOf($aAgent);
$o = child(['admin' => $aSa, 'script' => 'login-reset.php', 'get' => ['id' => $aAgent], 'post' => ['kind' => 'admin', 'id' => $aAgent]]);
check('POST reset: the new password shown large, copy + WhatsApp',
    str_contains($o, 'class="lz-pw" id="lzPw">Zubin@2026<') && str_contains($o, 'data-copy="Zubin@2026"') && str_contains($o, 'https://wa.me/')
    && str_contains($o, 'Send on WhatsApp'));
check('POST reset: the password really is Zubin@2026 now', $hashOf($aAgent) !== $before && password_verify('Zubin@2026', $hashOf($aAgent)));
check('POST reset: audited', (int) Database::scalar("SELECT COUNT(*) FROM audit_logs WHERE action = 'admin.password_reset_default' AND entity_id = :i", ['i' => (string) $aAgent], 0) >= 1);

$o = child(['admin' => $aSa, 'script' => 'login-reset.php', 'get' => ['id' => $aSa2]]);
check('another super-admin: page says never here, no reset button', str_contains($o, 'never reset here') && !str_contains($o, 'Reset password to'));
$before = $hashOf($aSa2);
$o = child(['admin' => $aSa, 'script' => 'login-reset.php', 'get' => ['id' => $aSa2], 'post' => ['kind' => 'admin', 'id' => $aSa2]]);
check('another super-admin: a forged POST is refused, password unchanged', $hashOf($aSa2) === $before && !str_contains($o, 'class="lz-pw"'));
$o = child(['admin' => $aSa, 'script' => 'login-reset.php', 'get' => ['id' => $aSa]]);
check('own account: no reset button, "change my password" instead', str_contains($o, '/admin/change-password.php') && !str_contains($o, 'Reset password to'));
$before = $hashOf($aSa);
child(['admin' => $aSa, 'script' => 'login-reset.php', 'post' => ['kind' => 'admin', 'id' => $aSa]]);
check('own account: a forged POST is refused, password unchanged', $hashOf($aSa) === $before);

$o = child(['admin' => $aMgr, 'script' => 'login-reset.php', 'get' => ['id' => $aAgent]]);
check('manager without the credentials right: no reset / open button', status($o) === 200 && !str_contains($o, 'Reset password to') && !str_contains($o, 'Open code login') && str_contains($o, 'Only the owner can reset logins'), 'status ' . status($o));
$before = $hashOf($aAgent);
child(['admin' => $aMgr, 'script' => 'login-reset.php', 'post' => ['kind' => 'admin', 'id' => $aAgent]]);
check('manager: a forged POST is refused, password unchanged', $hashOf($aAgent) === $before);
$o = child(['admin' => $aSa, 'script' => 'login-reset.php', 'post' => ['kind' => 'admin', 'id' => $aAgent], 'nocsrf' => true]);
check('POST without the CSRF token is refused', $hashOf($aAgent) === $before && !str_contains($o, 'class="lz-pw"'));

if (CodeLogin::ready()) {
    $openRows = static fn(int $id): int => (int) Database::scalar("SELECT COUNT(*) FROM login_recovery_requests WHERE admin_id = :a AND status = 'opened'", ['a' => $id], 0);
    $o = child(['admin' => $aMgr, 'script' => 'login-requests.php', 'post' => ['act' => 'open', 'aid' => $aAgent, 'back' => 'reset']]);
    check('manager: open code login with back=reset is still 403, nothing opened', status($o) === 403 && $openRows($aAgent) === 0, 'status ' . status($o));
    $o = child(['admin' => $aSa, 'script' => 'login-requests.php', 'post' => ['act' => 'open', 'aid' => $aAgent, 'back' => 'reset']]);
    check('super-admin: open code login opens for the hour and comes back to the person', $openRows($aAgent) === 1 && CodeLogin::openUntil($aAgent) !== ''
        && (location($o) === '/admin/login-reset.php?id=' . $aAgent || status($o) === 302), 'status ' . status($o) . ' loc ' . location($o));
    check('open code login: audited', (int) Database::scalar("SELECT COUNT(*) FROM audit_logs WHERE action = 'admin.login.office_opened' AND entity_id = :i", ['i' => (string) $aAgent], 0) >= 1);
} else {
    echo "  SKIP  code-login tables missing (database/upgrade-2026-11-15-code-login.sql)\n";
}

echo "\n  $PASS passed, $FAIL failed\n";
exit($FAIL === 0 ? 0 : 1);
