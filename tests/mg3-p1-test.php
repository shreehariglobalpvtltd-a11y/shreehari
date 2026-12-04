<?php
/**
 * =====================================================================
 *  mg3-p1-test.php — 5 Dec 2026 (mg3-p1, privacy fix).
 *
 *  The Agents register (admin/agents.php) made up an 'AGR-<admins.id>' ref
 *  for an agent with no agent_applications row, and an 'STF-<admins.id>'
 *  ref for staff with no staff_applications row. IdCard::lookupPerson reads
 *  AGR-n / STF-n as an APPLICATION id, so the 🪪 button could open someone
 *  else's card. Now:
 *    - a real application ref  → the ID-card modal, as before;
 *    - no application          → a plain link to Card Studio
 *                                 /admin/agent-cards.php?id=<admins.id>;
 *    - openIdModal() returns on an empty ref (never id-card.php?ref=);
 *    - admin/agent.php links its ID card button to agent-cards.php?id=,
 *      not id-card.php?ref=<agent code>.
 *  Static checks + CLI renders as a throw-away superadmin, with throw-away
 *  agents / staff / applications (mg3p1t_*, MG3P1T*), deleted at the end.
 *
 *    php -c <ini> tests/mg3-p1-test.php
 * =====================================================================
 */
declare(strict_types=1);
if (PHP_SAPI !== 'cli') { http_response_code(403); exit('CLI only.'); }

if (($argv[1] ?? '') === '--render') {
    $page = (string) ($argv[3] ?? 'agents.php');
    if (!in_array($page, ['agents.php', 'agent.php'], true)) { echo "BAD PAGE\n"; exit(2); }
    $qs = (string) ($argv[4] ?? '');
    parse_str($qs, $get);
    $_GET = $get;
    $_SERVER['REQUEST_METHOD'] = 'GET';
    $_SERVER['SCRIPT_NAME']    = '/admin/' . $page;
    $_SERVER['REQUEST_URI']    = '/admin/' . $page . ($qs !== '' ? '?' . $qs : '');
    $_SERVER['QUERY_STRING']   = $qs;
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
    require dirname(__DIR__) . '/admin/' . $page;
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

$agents = (string) file_get_contents(dirname(__DIR__) . '/admin/agents.php');
$agent  = (string) file_get_contents(dirname(__DIR__) . '/admin/agent.php');

echo "\n=== mg3-p1: Agents register ID-card button never shows another person's card ===\n\n";
section('static');
check('agents.php: no AGR- ref made up from admins.id', !str_contains($agents, "('AGR-' . str_pad((string) \$r['id']"));
check('agents.php: no STF- ref made up from admins.id', !str_contains($agents, "('STF-' . str_pad((string) \$st['id']"));
check('agents.php: $appRef is the application ref or empty', str_contains($agents, "\$appRef = (string) (\$r['app_ref'] ?? '');"));
check('agents.php: $sRef is the application ref or empty', str_contains($agents, "\$sRef = (string) (\$st['app_ref'] ?? '');"));
check('agents.php: modal only when there is a ref (2 agent spots + 1 staff)',
    substr_count($agents, "<?php if (\$appRef !== ''): ?>") === 2 && substr_count($agents, "<?php if (\$sRef !== ''): ?>") === 1);
check('agents.php: fallback links go to Card Studio by admins.id',
    substr_count($agents, 'href="/admin/agent-cards.php?id=<?= (int) $r[\'id\'] ?>"') === 2
    && substr_count($agents, 'href="/admin/agent-cards.php?id=<?= (int) $st[\'id\'] ?>"') === 1);
check('agents.php: openIdModal returns on an empty ref', (bool) preg_match('/function openIdModal\([^)]*\) \{\s*if \(!ref\) return;/', $agents));
check('agent.php: no id-card.php?ref=<agent code>', !str_contains($agent, '/admin/id-card.php?ref=<?= urlencode($agCode) ?>'));
check('agent.php: ID card button -> agent-cards.php?id=$viewId under staff.manage',
    str_contains($agent, "<?php if (Auth::can('staff.manage')):") && str_contains($agent, 'href="/admin/agent-cards.php?id=<?= (int) $viewId ?>"'));

$tag = 'mg3p1t_';
$refTag = 'MG3P1T';
$cleanup = static function () use ($tag, $refTag): void {
    try { Database::delete('agent_applications', 'ref LIKE :r', ['r' => $refTag . '%']); } catch (Throwable $e) {}
    try { Database::delete('staff_applications', 'full_name LIKE :n', ['n' => $tag . '%']); } catch (Throwable $e) {}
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
$mk = static function (string $name, string $role) use ($tag): int {
    return (int) Database::insert('admins', ['username' => $tag . $name, 'password_hash' => password_hash('Mg3p1#' . $name . '2026x', PASSWORD_DEFAULT),
        'full_name' => 'Mg3p1 ' . ucfirst($name), 'phone' => null, 'role' => $role, 'is_active' => 1, 'must_change_pw' => 0]);
};
$render = static function (int $id, string $page, string $qs = ''): string {
    $ini = (string) php_ini_loaded_file();
    return (string) shell_exec(escapeshellarg(PHP_BINARY) . ($ini !== '' ? ' -c ' . escapeshellarg($ini) : '') . ' ' . escapeshellarg(__FILE__)
        . ' --render ' . $id . ' ' . escapeshellarg($page) . ' ' . escapeshellarg($qs) . ' 2>&1');
};
$bad = static fn(string $out): bool => preg_match('/Application error|Warning:|Notice:|Deprecated:|Fatal error|Uncaught/i', $out) === 1;
/** The main register row of one agent: from its checkbox to the closing </tr>, plus its expand-view row. */
$agentRows = static function (string $out, int $id): string {
    $p = strpos($out, 'class="agent-cb" value="' . $id . '"');
    if ($p === false) { return ''; }
    $s = strrpos(substr($out, 0, $p), '<tr ');
    $v = strpos($out, 'id="a' . $id . 'v"', $p);
    $end = $v !== false ? strpos($out, '</tr>', $v) : strpos($out, '</tr>', $p);
    return substr($out, (int) $s, (int) $end - (int) $s);
};
/** One staff-table row, found by its "#<id>" cell. */
$staffRow = static function (string $out, int $id): string {
    $p = strpos($out, '<td class="num"><b>#' . $id . '</b></td>');
    if ($p === false) { return ''; }
    $end = strpos($out, '</tr>', $p);
    return substr($out, $p, (int) $end - $p);
};

try {
    $boss    = $mk('boss', 'superadmin');
    $agNoApp = $mk('agnoapp', 'agent');
    $agApp   = $mk('agapp', 'agent');
    $stNoApp = $mk('stnoapp', 'counter');
    $stApp   = $mk('stapp', 'counter');
    $agRef   = $refTag . substr((string) mt_rand(100000, 999999), 0, 6);
    $hasAgApps = true;
    try {
        Database::insert('agent_applications', ['ref' => $agRef, 'type' => 'ind', 'name' => $tag . 'agapp', 'phone' => '9100031501', 'admin_id' => $agApp, 'status' => 'approved']);
    } catch (Throwable $ex) { $hasAgApps = false; echo '        (no agent_applications table: ' . $ex->getMessage() . ")\n"; }
    $sapId = 0;
    try {
        $sapId = (int) Database::insert('staff_applications', ['full_name' => $tag . 'stapp', 'phone' => '9100031502', 'role_applied' => 'office',
            'id_type' => 'citizenship', 'id_number' => 'MG3P1T-1', 'admin_id' => $stApp, 'status' => 'approved']);
    } catch (Throwable $ex) { echo '        (no staff_applications table: ' . $ex->getMessage() . ")\n"; }

    section('agents.php (master agents) as superadmin');
    $out = $render($boss, 'agents.php', 'tier=master_agents');
    check('renders, no PHP warning', !$bad($out) && str_contains($out, 'function openIdModal'), $bad($out) ? mb_substr(strip_tags($out), 0, 300) : strlen($out) . ' bytes');
    $rowNo = $agentRows($out, $agNoApp);
    check('agent with no application: row found', $rowNo !== '');
    check('agent with no application: 2 Card Studio links (row + expand view)', substr_count($rowNo, 'href="/admin/agent-cards.php?id=' . $agNoApp . '"') === 2);
    check('agent with no application: no openIdModal, no id-card.php', !str_contains($rowNo, 'openIdModal(') && !str_contains($rowNo, 'id-card.php'));
    check('agent with no application: label ID कार्ड · ID card', str_contains($rowNo, '🪪 ID कार्ड · ID card</a>'));
    $madeUp = 'AGR-' . str_pad((string) $agNoApp, 6, '0', STR_PAD_LEFT);
    check("page has no made-up $madeUp", !str_contains($out, $madeUp));
    if ($hasAgApps) {
        $rowApp = $agentRows($out, $agApp);
        check('agent WITH application: modal opens with its own ref (row + expand view)', substr_count($rowApp, 'openIdModal(&quot;' . $agRef . '&quot;') === 2, $agRef);
        check('agent WITH application: no Card Studio fallback link', !str_contains($rowApp, 'agent-cards.php?id=' . $agApp));
    }

    section('agents.php?tier=staff as superadmin');
    $out = $render($boss, 'agents.php', 'tier=staff');
    check('renders, no PHP warning', !$bad($out) && str_contains($out, 'Staff ID Card'), $bad($out) ? mb_substr(strip_tags($out), 0, 300) : strlen($out) . ' bytes');
    $sNo = $staffRow($out, $stNoApp);
    check('staff with no application: Card Studio link', $sNo !== '' && str_contains($sNo, 'href="/admin/agent-cards.php?id=' . $stNoApp . '"'));
    check('staff with no application: no openIdModal', $sNo !== '' && !str_contains($sNo, 'openIdModal('));
    $madeUpS = 'STF-' . str_pad((string) $stNoApp, 6, '0', STR_PAD_LEFT);
    check("staff with no application: no made-up $madeUpS", $sNo !== '' && !str_contains($sNo, $madeUpS));
    if ($sapId > 0) {
        $sApp = $staffRow($out, $stApp);
        $sRef = 'STF-' . str_pad((string) $sapId, 6, '0', STR_PAD_LEFT);
        check('staff WITH application: modal with its application ref', str_contains($sApp, 'openIdModal(&quot;' . $sRef . '&quot;'), $sRef);
        check('staff WITH application: no Card Studio fallback link', !str_contains($sApp, 'agent-cards.php?id=' . $stApp));
    }

    section('agent.php?agent=<id> as superadmin');
    $out = $render($boss, 'agent.php', 'agent=' . $agNoApp);
    check('renders, no PHP warning', !$bad($out) && strlen($out) > 2000, $bad($out) ? mb_substr(strip_tags($out), 0, 300) : strlen($out) . ' bytes');
    check('ID card button -> agent-cards.php?id=<agent>', str_contains($out, 'href="/admin/agent-cards.php?id=' . $agNoApp . '"'));
    check('no id-card.php?ref= link', !str_contains($out, 'id-card.php?ref='));
} catch (Throwable $ex) {
    check('no exception', false, get_class($ex) . ': ' . $ex->getMessage());
}
$cleanup();
check('clean-up: no test account left', (int) Database::scalar('SELECT COUNT(*) FROM admins WHERE username LIKE :u', ['u' => $tag . '%'], 0) === 0);
check('clean-up: no test application left',
    (int) Database::scalar('SELECT COUNT(*) FROM agent_applications WHERE ref LIKE :r', ['r' => $refTag . '%'], 0) === 0
    && (int) Database::scalar('SELECT COUNT(*) FROM staff_applications WHERE full_name LIKE :n', ['n' => $tag . '%'], 0) === 0);
echo "\n  $PASS passed, $FAIL failed\n";
exit($FAIL > 0 ? 1 : 0);
