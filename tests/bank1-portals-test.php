<?php
/**
 * =====================================================================
 *  bank1-portals-test.php — banking in BOTH portals (bank1, 30 Nov 2026).
 *
 *   A  AgentDeposits: the agent's AGT reference + the remark parser (AGT0042, AGTID<id>,
 *      the old "SHG SHG-0042"; a PNR SHG-2026-00842 is never an agent)
 *   B  the agent reports a deposit: one pending row, the ledger untouched, an office bell;
 *      the same UTR (any spelling) refused - again, by another agent, on an "I paid" request
 *   C  agents see only their own (listFor) + the pages' role walls (source)
 *   D  the office: the agent / another agent cannot confirm; Confirm writes EXACTLY ONE
 *      cash_handover (ref AGD-<id>) and a repeat writes nothing; Reject needs a reason
 *   E  a Nepal desk agent: NPR, amount_inr = रू / rate, the Nepal pay way (Remarks AGT…)
 *   F  the bank ledger: a no-PNR credit with the AGT code (or a pending deposit's UTR) is
 *      LINKED to the deposit as a suggestion - stays unmatched, confirms nothing, never a
 *      customer booking; bankMatches() shows it as "seen in bank"
 *   G  BankUrls: every bank / provider URL is https://, never http://
 *   H  the customer pay box (shg_customer_pay_state): INR due -> SmartPay + ₹, NPR sale ->
 *      रू, proof sent -> checking, paid, pay-at-boarding -> pay.php, bank account when set;
 *      the app JS draws it
 *   I  the pages in a child process (agent / office / super-admin): agent-deposits.php,
 *      agent-home.php, payment-center.php - roles, CSRF posts, PRG, no PHP warning
 *   J  review fixes: a word is never a UTR; a UTR matches a bank credit only as its txn id or a
 *      WHOLE remarks token; the UTR is checked again at Confirm (a ticket proof typed with
 *      spaces, a bank proof ref GIME-) and customer proof paths refuse an agent's UTR; a
 *      rejected UTR can be reported again; crediting less than the deposit needs "part" + a
 *      reason and the shortfall stays visible; 0 / junk INR refused; Rs 0 held = a clear
 *      message; an agent with no desk but a Nepal profile / phone is NP / NPR
 *
 *    php -c .claude/php-dev.ini -d extension=sodium tests/bank1-portals-test.php
 *  Rows: admins "bank1t-*", PNR SHG-2099-881xx, UTR BANK1T*; every row and setting it
 *  touched is removed / restored at the end. No message is sent anywhere.
 * =====================================================================
 */
declare(strict_types=1);
if (PHP_SAPI !== 'cli') { http_response_code(403); exit('CLI only.'); }

$ROOT = dirname(__DIR__);

/* ---------- child: render ONE admin page as ONE signed-in admin (the fx1-agent-test harness) ---------- */
if (($argv[1] ?? '') === '--hit') {
    $spec = json_decode((string) base64_decode((string) ($argv[2] ?? ''), true), true);
    if (!is_array($spec)) { fwrite(STDERR, "bad spec\n"); exit(2); }
    ob_start();
    require_once $ROOT . '/includes/bootstrap.php';
    if (!defined('DB_NAME') || DB_NAME !== 'shari_test') { exit(0); }
    $page = (string) $spec['page'];
    if (preg_match('#^admin/[a-z0-9\-]+\.php$#', $page) !== 1 || !is_file($ROOT . '/' . $page)) { fwrite(STDERR, "bad page\n"); exit(2); }
    $a = Database::fetch('SELECT * FROM admins WHERE id = :i', ['i' => (int) $spec['as']]);
    if ($a === null) { fwrite(STDERR, "no such admin\n"); exit(2); }
    $_SESSION[ADMIN_SESSION_KEY] = [
        'id' => (int) $a['id'], 'username' => (string) $a['username'], 'full_name' => (string) $a['full_name'],
        'role' => (string) $a['role'], 'permissions' => jsonColumn($a['permissions'] ?? null), 'last_seen' => time(),
        'must_change_pw' => false, 'via_otp' => false,
    ];
    $_GET  = is_array($spec['get'] ?? null) ? $spec['get'] : [];
    $_POST = is_array($spec['post'] ?? null) ? $spec['post'] : [];
    $isPost = is_array($spec['post'] ?? null);
    if ($isPost) { $_POST[CSRF_TOKEN_NAME] = Security::csrfToken(); }
    $_REQUEST = $_GET + $_POST;
    $_SERVER['REQUEST_METHOD'] = $isPost ? 'POST' : 'GET';
    $_SERVER['REQUEST_URI']    = '/' . $page . ($_GET !== [] ? '?' . http_build_query($_GET) : '');
    $_SERVER['SCRIPT_NAME']    = '/' . $page;
    $_SERVER['PHP_SELF']       = '/' . $page;
    $_SERVER['HTTP_HOST']      = 'localhost';
    $_SERVER['SERVER_NAME']    = 'localhost';
    $_SERVER['REMOTE_ADDR']    = '127.0.0.1';
    $_SERVER['HTTP_USER_AGENT'] = 'bank1-portals-test';
    register_shutdown_function(static function (): void {
        $body = '';
        while (ob_get_level() > 0) { $body = (string) ob_get_clean() . $body; }
        $code = http_response_code();
        $loc  = '';
        foreach (headers_list() as $h) { if (stripos($h, 'Location:') === 0) { $loc = trim(substr($h, 9)); } }
        $flash = $_SESSION['agd_flash'] ?? null;
        echo '@@B1@@' . base64_encode((string) json_encode(['code' => $code === false ? 200 : (int) $code, 'loc' => $loc,
            'flash' => is_array($flash) ? [(string) ($flash[0] ?? ''), (string) ($flash[1] ?? '')] : null, 'body' => base64_encode($body)])) . '@@';
    });
    chdir($ROOT . '/' . dirname($page));
    require $ROOT . '/' . $page;
    exit(0);
}
/** Run one admin page in a child process as $asId. @return array{code:int, loc:string, flash:?array, body:string} */
function hit(int $asId, string $page, array $get = [], ?array $post = null): array {
    global $ROOT;
    $ini  = $ROOT . DIRECTORY_SEPARATOR . '.claude' . DIRECTORY_SEPARATOR . 'php-dev.ini';
    if (!is_file($ini)) { $ini = (string) php_ini_loaded_file(); }
    $spec = base64_encode((string) json_encode(['as' => $asId, 'page' => $page, 'get' => $get, 'post' => $post]));
    $cmd  = escapeshellarg(PHP_BINARY) . (is_file($ini) ? ' -c ' . escapeshellarg($ini) : '') . ' ' . escapeshellarg(__FILE__) . ' --hit ' . $spec;
    $proc = proc_open($cmd, [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes, $ROOT);
    if (!is_resource($proc)) { return ['code' => 0, 'loc' => '', 'flash' => null, 'body' => '(no child)']; }
    $out = (string) stream_get_contents($pipes[1]);
    $err = (string) stream_get_contents($pipes[2]);
    fclose($pipes[1]); fclose($pipes[2]);
    proc_close($proc);
    if (preg_match('/@@B1@@([A-Za-z0-9+\/=]+)@@/', $out, $m) !== 1) {
        return ['code' => 0, 'loc' => '', 'flash' => null, 'body' => '(no result) ' . substr($out . ' ' . $err, 0, 600)];
    }
    $r = json_decode((string) base64_decode($m[1]), true) ?: [];
    return ['code' => (int) ($r['code'] ?? 0), 'loc' => (string) ($r['loc'] ?? ''), 'flash' => $r['flash'] ?? null,
            'body' => (string) base64_decode((string) ($r['body'] ?? ''))];
}
function noWarn(string $body): bool {
    return stripos($body, 'Warning:') === false && stripos($body, 'Fatal error') === false && stripos($body, 'Deprecated:') === false && stripos($body, 'Notice:') === false;
}

define('SHG_APP', true);
require_once $ROOT . '/includes/bootstrap.php';
if (!defined('DB_NAME') || DB_NAME !== 'shari_test') { echo "  SKIP  not shari_test\n"; exit(0); }
require_once INCLUDE_PATH . '/agentwallet.php';
require_once INCLUDE_PATH . '/agentdeposits.php';
require_once INCLUDE_PATH . '/companybank.php';
require_once INCLUDE_PATH . '/bankurls.php';
require_once INCLUDE_PATH . '/paycredits.php';
require_once INCLUDE_PATH . '/payqr.php';
require_once INCLUDE_PATH . '/ticket.php';

$pass = 0; $fail = 0;
function check(string $l, bool $ok, string $extra = ''): void {
    global $pass, $fail;
    if ($ok) { $pass++; echo "  PASS  $l\n"; } else { $fail++; echo "  FAIL  $l" . ($extra !== '' ? ' — ' . mb_substr($extra, 0, 500) : '') . "\n"; }
}
function throwsMsg(callable $f): string {
    try { $f(); return ''; } catch (Throwable $e) { return $e->getMessage() !== '' ? $e->getMessage() : get_class($e); }
}

$tag = bin2hex(random_bytes(3));
$keep = [];
function setKeep(string $k, string $v, string $t = 'string'): void {
    global $keep;
    if (!array_key_exists($k, $keep)) { $keep[$k] = Database::fetch('SELECT * FROM settings WHERE skey = :k', ['k' => $k]); }
    Settings::set($k, $v, $t, 'payments', false);
    Settings::flush();
}
foreach (['agent_codes'] as $k) { $keep[$k] = Database::fetch('SELECT * FROM settings WHERE skey = :k', ['k' => $k]); }
$admins = []; $bookings = []; $credits = [];
$noteMax = (int) Database::scalar('SELECT COALESCE(MAX(id), 0) FROM notifications', [], 0);
$mkAdmin = static function (string $role, string $name) use (&$admins, $tag): int {
    $id = (int) Database::insert('admins', ['username' => 'bank1t-' . $role . count($admins) . '-' . $tag,
        'password_hash' => password_hash(bin2hex(random_bytes(8)), PASSWORD_DEFAULT),
        'full_name' => $name, 'role' => $role, 'is_active' => 1, 'must_change_pw' => 0]);
    $admins[] = $id;
    return $id;
};
$mkBooking = static function (string $pnr, array $extra = []) use (&$bookings): array {
    Database::run('DELETE FROM bookings WHERE pnr = :p', ['p' => $pnr]);
    $id = (int) Database::insert('bookings', $extra + ['pnr' => $pnr, 'contact_phone' => '9000088101', 'contact_country_code' => '91',
        'status' => 'pending', 'total_amount' => 2200, 'source' => 'web']);
    $bookings[] = $id;
    return Database::fetch('SELECT * FROM bookings WHERE id = :i', ['i' => $id]) ?? [];
};
$ledgerRows = static fn(int $aid, string $ref = ''): int => (int) Database::scalar(
    "SELECT COUNT(*) FROM agent_ledger WHERE agent_admin_id = :a AND entry_type = 'cash_handover'" . ($ref !== '' ? ' AND ref = :r' : ''),
    ['a' => $aid] + ($ref !== '' ? ['r' => $ref] : []), 0);

function bank1_cleanup(): void {
    global $keep, $admins, $bookings, $credits, $noteMax;
    try { Database::run("DELETE FROM notifications WHERE id > :m AND audience = 'admin' AND link IN ('/admin/agent-deposits.php', '/admin/payment-center.php?tab=in', '/admin/payment-center.php?tab=np')", ['m' => $noteMax]); } catch (Throwable $e) {}
    foreach ($credits as $c) { try { Database::run('DELETE FROM bank_credits WHERE id = :i', ['i' => $c]); } catch (Throwable $e) {} }
    foreach ($bookings as $b) {
        foreach (['payments', 'payment_screenshots', 'notifications', 'bank_credits'] as $t) {
            try { Database::run("DELETE FROM $t WHERE booking_id = :b", ['b' => $b]); } catch (Throwable $e) {}
        }
        Database::delete('bookings', 'id = :i', ['i' => $b]);
    }
    foreach ($admins as $a) {
        try { Database::run('DELETE FROM agent_deposits WHERE agent_admin_id = :a', ['a' => $a]); } catch (Throwable $e) {}
        try { Database::run('DELETE FROM ap_deposit_requests WHERE admin_id = :a', ['a' => $a]); } catch (Throwable $e) {}
        try { Database::run('DELETE FROM agent_ledger WHERE agent_admin_id = :a', ['a' => $a]); } catch (Throwable $e) {}
        try { Database::run('DELETE FROM admin_profiles WHERE admin_id = :a', ['a' => $a]); } catch (Throwable $e) {}
        Database::delete('admins', 'id = :i', ['i' => $a]);
    }
    try { Database::run("DELETE FROM notifications WHERE link = '/admin/agent-deposits.php' AND (title LIKE '%Bank1 Test%' OR body LIKE '%Bank1 Test%')"); } catch (Throwable $e) {}
    try { Database::run("DELETE FROM rate_limit WHERE bucket LIKE 'agent_deposit%'"); } catch (Throwable $e) {}
    foreach ($keep as $k => $row) {
        Database::delete('settings', 'skey = :k', ['k' => $k]);
        if (is_array($row)) { Database::insert('settings', $row); }
    }
    Settings::flush();
}

try {
    check('setup: agent_deposits table is there (migration applied)', AgentDeposits::ready());

    $A   = $mkAdmin('agent', 'Bank1 Test Agent A');
    $B   = $mkAdmin('agent', 'Bank1 Test Agent B');
    $N   = $mkAdmin('agent', 'Bank1 Test Agent Nepal');
    $OFF = $mkAdmin('manager', 'Bank1 Test Office');
    $codeA = AgentWallet::nextFreeAgentCode('person');
    AgentWallet::setAgentCode($A, $codeA, 0);
    $codeN = AgentWallet::nextFreeAgentCode('person');
    AgentWallet::setAgentCode($N, $codeN, 0);
    AgentWallet::record($A, 'cash_due', 5000, ['note' => 'bank1 test cash', 'by' => $OFF]);
    AgentWallet::record($B, 'cash_due', 1000, ['note' => 'bank1 test cash', 'by' => $OFF]);
    AgentWallet::record($N, 'cash_due', 3000, ['note' => 'bank1 test cash', 'by' => $OFF]);
    $refA = 'AGT' . str_pad((string) $codeA, 4, '0', STR_PAD_LEFT);

    /* ================= A ================= */
    echo "\n-- A reference + remark parser\n";
    check('A refFor = AGT + the 4-digit SHG number; no number = AGTID<id>', AgentDeposits::refFor($A) === $refA && AgentDeposits::refFor($B) === 'AGTID' . $B, AgentDeposits::refFor($A));
    check('A agentIn reads AGT0042 / "agt 42" / AGTID<id> / the old "SHG SHG-0042"',
        AgentDeposits::agentIn('NEFT ' . $refA . ' cash') === $A && AgentDeposits::agentIn('upi agt ' . $codeA) === $A
        && AgentDeposits::agentIn('AGTID' . $B) === $B && AgentDeposits::agentIn('SHG SHG-' . str_pad((string) $codeA, 4, '0', STR_PAD_LEFT)) === $A);
    check('A a PNR is never an agent; a free number is nobody; the company code is not an agent deposit',
        AgentDeposits::agentIn('SHG-2026-00842') === null && AgentDeposits::agentIn('SHG2026 0842') === null
        && AgentDeposits::agentIn('AGT0999') === (AgentWallet::adminForAgentCode(999) !== null && AgentWallet::isAgentRow((int) AgentWallet::adminForAgentCode(999)) ? AgentWallet::adminForAgentCode(999) : null)
        && AgentDeposits::agentIn(Settings::getString('company_agent_code', 'SHG-0001')) === null);
    $waysA = AgentDeposits::payWays($A, 1500);
    if (Settings::getString('upi_id', '') !== '') {
        check('A an India agent pays by UPI: the link carries the amount and the AGT note, with a QR picture',
            $waysA['country'] === 'IN' && $waysA['upi'] !== null && str_contains($waysA['upi']['uri'], 'am=1500.00') && str_contains($waysA['upi']['uri'], 'tn=' . $refA)
            && str_starts_with((string) $waysA['upi']['qr'], 'data:image/png;base64,') && $waysA['np'] === null, json_encode($waysA['upi']));
    } else {
        check('A no company UPI id: no UPI way (nothing made up)', $waysA['upi'] === null);
    }

    /* ================= B ================= */
    echo "\n-- B the agent reports a deposit\n";
    $utr1 = 'BANK1T' . strtoupper($tag) . '0001';
    $before = (float) AgentWallet::balances($A)['cash'];
    $bells0 = (int) Database::scalar("SELECT COUNT(*) FROM notifications WHERE link = '/admin/agent-deposits.php'", [], 0);
    $d1 = AgentDeposits::create($A, ['amount' => '1500', 'utr' => strtolower($utr1), 'paid_on' => todayISO(), 'note' => 'bank1 test'], null, $A);
    $row1 = AgentDeposits::get($d1) ?? [];
    check('B one pending row, INR, UTR stored upper-case, amount_inr = amount',
        ($row1['status'] ?? '') === 'pending' && $row1['currency'] === 'INR' && $row1['utr'] === $utr1 && (float) $row1['amount_inr'] === 1500.0 && (int) $row1['agent_admin_id'] === $A, json_encode($row1));
    check('B the ledger is untouched (no handover, the same cash held)', $ledgerRows($A) === 0 && abs((float) AgentWallet::balances($A)['cash'] - $before) < 0.001);
    check('B the office gets a bell to admin/agent-deposits.php', (int) Database::scalar("SELECT COUNT(*) FROM notifications WHERE link = '/admin/agent-deposits.php'", [], 0) === $bells0 + 1);
    $dup = throwsMsg(static fn() => AgentDeposits::create($A, ['amount' => '1500', 'utr' => substr($utr1, 0, 6) . '-' . substr($utr1, 6)], null, $A));
    check('B the same UTR again (spelt with a dash) is refused', str_contains($dup, 'UTR'), $dup);
    $dupB = throwsMsg(static fn() => AgentDeposits::create($B, ['amount' => '900', 'utr' => $utr1], null, $B));
    check('B …and by another agent', str_contains($dupB, 'UTR'), $dupB);
    $utrAp = 'BANK1T' . strtoupper($tag) . '00AP';
    $apOk = false;
    try { Database::insert('ap_deposit_requests', ['admin_id' => $B, 'amount' => 500, 'purpose' => 'handover', 'method' => 'upi', 'utr' => $utrAp]); $apOk = true; } catch (Throwable $e) {}
    if ($apOk) {
        $dupAp = throwsMsg(static fn() => AgentDeposits::create($B, ['amount' => '500', 'utr' => $utrAp], null, $B));
        check('B a UTR already on an "I paid" request (/me/) is refused', $dupAp !== '' && str_contains($dupAp, 'UTR'), $dupAp);
    }
    check('B a short UTR, a zero amount, a future date and a non-agent are refused',
        throwsMsg(static fn() => AgentDeposits::create($A, ['amount' => '100', 'utr' => '12AB'], null, $A)) !== ''
        && throwsMsg(static fn() => AgentDeposits::create($A, ['amount' => '0', 'utr' => 'BANK1T' . $tag . 'Z1'], null, $A)) !== ''
        && throwsMsg(static fn() => AgentDeposits::create($A, ['amount' => '100', 'utr' => 'BANK1T' . $tag . 'Z2', 'paid_on' => addDaysISO(todayISO(), 2)], null, $A)) !== ''
        && throwsMsg(static fn() => AgentDeposits::create($OFF, ['amount' => '100', 'utr' => 'BANK1T' . $tag . 'Z3'], null, $OFF)) !== '');

    /* ================= C ================= */
    echo "\n-- C own data only\n";
    $d2 = AgentDeposits::create($B, ['amount' => '400', 'utr' => 'BANK1T' . strtoupper($tag) . '0002'], null, $B);
    $idsA = array_map(static fn(array $r): int => (int) $r['id'], AgentDeposits::listFor($A));
    $idsB = array_map(static fn(array $r): int => (int) $r['id'], AgentDeposits::listFor($B));
    check('C listFor(agent) holds only that agent\'s deposits', in_array($d1, $idsA, true) && !in_array($d2, $idsA, true) && in_array($d2, $idsB, true) && !in_array($d1, $idsB, true));
    $pg = str_replace("\r\n", "\n", (string) file_get_contents($ROOT . '/admin/agent-deposits.php'));
    check('C agent-deposits.php: an agent reports only for themself, sees only their own card and screenshot',
        str_contains($pg, 'AgentDeposits::create($me,') && str_contains($pg, 'agent_pay_card($me, \'page\')')
        && str_contains($pg, "(\$isAgent && (int) \$d['agent_admin_id'] !== \$me)") && str_contains($pg, "if (!\$isAgent) {\n    Auth::requireAdmin('commissions.view');"));
    check('C agent-deposits.php: CSRF on every POST, Confirm / Reject need commissions.pay (never an agent), "I checked the bank" tick, PRG',
        str_contains($pg, 'Security::verifyCsrf()') && str_contains($pg, "\$canDecide = !\$isAgent && (Auth::isSuperadmin() || Auth::can('commissions.pay'))")
        && str_contains($pg, "empty(\$_POST['bank_checked'])") && str_contains($pg, 'Response::redirect($back)'));
    $home = str_replace("\r\n", "\n", (string) file_get_contents($ROOT . '/admin/agent-home.php'));
    check('C agent-home.php shows the Pay card only on the agent\'s own home', str_contains($home, "if (\$isOwn && \$isAgent && is_file(__DIR__ . '/_agent-pay.php')") && str_contains($home, "agent_pay_card(\$selfId, 'home')"));
    $card = '';
    try {
        if (session_status() !== PHP_SESSION_ACTIVE) { @session_start(); }
        require_once $ROOT . '/admin/_agent-pay.php';
        $card = agent_pay_card($A, 'page');
        $cardHome = agent_pay_card($A, 'home');
    } catch (Throwable $e) { $card = 'ERR ' . $e->getMessage(); $cardHome = ''; }
    check('C on the home the card stays read-only (no POST form) with an "I paid" button to the form',
        $cardHome !== '' && !str_contains($cardHome, '<form method="post"') && str_contains($cardHome, 'id="apIPaid"') && str_contains($cardHome, '/admin/agent-deposits.php'));
    check('C the card: due cash, the AGT reference, the report form (UTR required) and the agent\'s own deposit only',
        str_contains($card, '🏦 कम्पनीलाई तिर्नुहोस् · Pay the company') && str_contains($card, $refA) && str_contains($card, 'name="utr" required')
        && str_contains($card, 'data-deposit="' . $d1 . '"') && !str_contains($card, 'data-deposit="' . $d2 . '"') && str_contains($card, 'value="report"'), mb_substr($card, 0, 300));

    /* ================= D ================= */
    echo "\n-- D the office decides\n";
    check('D the agent cannot confirm their own deposit', throwsMsg(static fn() => AgentDeposits::confirm($d1, $A)) !== '' && $ledgerRows($A) === 0);
    check('D another agent cannot confirm either', throwsMsg(static fn() => AgentDeposits::confirm($d1, $B)) !== '' && $ledgerRows($A) === 0);
    $lid = AgentDeposits::confirm($d1, $OFF, null, 'seen in bank app');
    $row1 = AgentDeposits::get($d1) ?? [];
    check('D Confirm: exactly one cash_handover, ref AGD-<id>, the deposit confirmed with its ledger id',
        $lid > 0 && $ledgerRows($A) === 1 && $ledgerRows($A, 'AGD-' . $d1) === 1 && $row1['status'] === 'confirmed' && (int) $row1['ledger_id'] === $lid && (int) $row1['decided_by'] === $OFF);
    check('D the agent\'s cash held went down by ₹1,500', abs((float) AgentWallet::balances($A)['cash'] - ($before - 1500)) < 0.001);
    $again = throwsMsg(static fn() => AgentDeposits::confirm($d1, $OFF));
    check('D a second Confirm (double click / second tab) writes nothing', $again !== '' && $ledgerRows($A) === 1, $again);
    check('D Reject needs a reason', throwsMsg(static fn() => AgentDeposits::reject($d2, $OFF, '')) !== '');
    AgentDeposits::reject($d2, $OFF, 'not found in the bank');
    $row2 = AgentDeposits::get($d2) ?? [];
    check('D Reject: rejected with the reason, no ledger row; confirming it afterwards is refused',
        $row2['status'] === 'rejected' && $row2['decided_note'] === 'not found in the bank' && $ledgerRows($B) === 0
        && throwsMsg(static fn() => AgentDeposits::confirm($d2, $OFF)) !== '' && $ledgerRows($B) === 0);
    $d3 = AgentDeposits::create($B, ['amount' => '1000', 'utr' => 'BANK1T' . strtoupper($tag) . '0003'], null, $B);
    check('D Confirm can never credit more than the deposit', throwsMsg(static fn() => AgentDeposits::confirm($d3, $OFF, 5000.0)) !== '' && $ledgerRows($B) === 0);
    $audits = (int) Database::scalar("SELECT COUNT(*) FROM audit_logs WHERE action IN ('agent.deposit_reported','agent.deposit_confirmed','agent.deposit_rejected') AND entity_id IN (:a, :b)",
        ['a' => (string) $A, 'b' => (string) $B], 0);
    check('D reported / confirmed / rejected are audited', $audits >= 5, (string) $audits);

    /* ================= E ================= */
    echo "\n-- E a Nepal desk agent\n";
    $npDesk = '';
    foreach (CounterDesk::all(true) as $code => $d) { if (CounterDesk::currency((string) $code) === 'NPR') { $npDesk = (string) $code; break; } }
    if ($npDesk !== '') {
        Database::insert('admin_profiles', ['admin_id' => $N, 'counter_code' => $npDesk]);
        $rate = CounterDesk::rate($npDesk);
        $dn = AgentDeposits::create($N, ['amount' => '3200', 'utr' => 'BANK1T' . strtoupper($tag) . '00NP'], null, $N);
        $rn = AgentDeposits::get($dn) ?? [];
        check('E a Nepal desk agent: NP, NPR, amount_inr = रू / rate', $rn['country'] === 'NP' && $rn['currency'] === 'NPR' && abs((float) $rn['amount_inr'] - round(3200 / $rate, 2)) < 0.01, json_encode($rn));
        $wn = AgentDeposits::payWays($N, 3200);
        check('E the Nepal pay way: no UPI; the Nepal QR (when one is set up) says "Remarks मा AGT…"',
            $wn['upi'] === null && $wn['currency'] === 'NPR' && ($wn['np'] === null || str_contains($wn['np']['note'], 'Remarks मा ' . AgentDeposits::refFor($N))), json_encode($wn['np'] ? array_diff_key($wn['np'], ['qr' => 1]) : null));
        check('E money label in रू', AgentDeposits::money('NPR', 3200) === 'रू 3,200');
    } else {
        check('E SKIP no NPR desk in this database', true);
    }

    /* ================= F ================= */
    echo "\n-- F the bank ledger suggests, never confirms\n";
    setKeep('bankapi_on', '1', 'bool');
    setKeep('bankapi_mode', 'live');
    $d4 = AgentDeposits::create($A, ['amount' => '2200', 'utr' => 'BANK1T' . strtoupper($tag) . '0004'], null, $A);
    $cust = $mkBooking('SHG-2099-88101', ['created_at' => date('Y-m-d H:i:s')]);   // a customer booking owing the SAME ₹2,200
    $c1 = PayCredits::record(['source' => 'bankapi', 'currency' => 'INR', 'amount' => 2200, 'txn_id' => 'B1TXN' . strtoupper($tag) . 'A',
        'ref_text' => 'IMPS ' . $refA . ' deposit', 'dkim_ok' => 1, 'received_at' => date('Y-m-d H:i:s')]);
    $credits[] = $c1;
    $r = PayCredits::tryAutoConfirm($c1);
    $cr1 = PayCredits::get($c1) ?? [];
    $row4 = AgentDeposits::get($d4) ?? [];
    check('F a credit with the AGT code and no PNR is linked to the agent\'s deposit (bank_credit_id)', (int) ($row4['bank_credit_id'] ?? 0) === $c1, json_encode($row4));
    check('F …stays unmatched with the agent note, no booking, nothing confirmed',
        !$r['ok'] && ($cr1['state'] ?? '') === 'unmatched' && $cr1['booking_id'] === null && str_contains((string) $cr1['note'], 'Agent deposit ' . $refA), json_encode($cr1));
    check('F …the deposit is still pending and the ledger unchanged; the customer booking is still pending',
        $row4['status'] === 'pending' && $ledgerRows($A) === 1
        && (string) Database::scalar('SELECT status FROM bookings WHERE id = :i', ['i' => (int) $cust['id']], '') === 'pending');
    $m = AgentDeposits::bankMatches($row4);
    check('F bankMatches: "seen in bank" - the credit, by the AGT code, amount ok', $m !== [] && (int) $m[0]['credit']['id'] === $c1 && $m[0]['ref'] && $m[0]['amountOk'] && !$m[0]['usedByTicket']);
    $utr5 = 'BANK1T' . strtoupper($tag) . '0005';
    $d5 = AgentDeposits::create($B, ['amount' => '300', 'utr' => $utr5], null, $B);
    $c2 = PayCredits::record(['source' => 'bankapi', 'currency' => 'INR', 'amount' => 300, 'txn_id' => $utr5, 'ref_text' => 'UPI transfer', 'dkim_ok' => 1]);
    $credits[] = $c2;
    PayCredits::tryAutoConfirm($c2);
    check('F a credit whose transaction id is a pending deposit\'s UTR is linked to it too (and stays unmatched)',
        (int) ((AgentDeposits::get($d5) ?? [])['bank_credit_id'] ?? 0) === $c2 && (PayCredits::get($c2)['state'] ?? '') === 'unmatched' && $ledgerRows($B) === 0);
    $d6 = AgentDeposits::create($B, ['amount' => '777', 'utr' => 'BANK1T' . strtoupper($tag) . '0006'], null, $B);
    $c3 = PayCredits::record(['source' => 'bankapi', 'currency' => 'INR', 'amount' => 777, 'txn_id' => 'B1TXN' . strtoupper($tag) . 'T', 'ref_text' => 'AGTID' . $B, 'dkim_ok' => 1, 'state' => 'test']);
    $credits[] = $c3;
    check('F a sandbox (test) credit never links a deposit', ((AgentDeposits::get($d6) ?? [])['bank_credit_id'] ?? null) === null);
    $pcs = str_replace("\r\n", "\n", (string) file_get_contents(INCLUDE_PATH . '/paycredits.php'));
    $tac = substr($pcs, (int) strpos($pcs, 'public static function tryAutoConfirm'));
    check('F in tryAutoConfirm the agent check runs BEFORE the amount-only customer match', strpos($tac, 'self::agentHit($id)') !== false && strpos($tac, 'self::agentHit($id)') < strpos($tac, 'self::amountOnly('));

    /* ================= G ================= */
    echo "\n-- G HTTPS URLs for the bank\n";
    check('G https() upgrades http:// and a bare host, keeps https, leaves empty empty',
        BankUrls::https('http://www.x.in/payment/a.php') === 'https://www.x.in/payment/a.php' && BankUrls::https('https://a/b') === 'https://a/b'
        && BankUrls::https('www.x.in/p') === 'https://www.x.in/p' && BankUrls::https('') === '' && BankUrls::https('HTTP://X/y') === 'https://X/y');
    $all = BankUrls::all();
    $keys = array_column($all, 'key');
    check('G the card lists the bank API webhook, ICICI return + webhook and the Google redirect',
        in_array('bank_webhook', $keys, true) && in_array('icici_return', $keys, true) && in_array('icici_webhook', $keys, true) && in_array('google_oauth', $keys, true), implode(',', $keys));
    $allHttps = true;
    foreach ($all as $u) { if (!str_starts_with($u['url'], 'https://') || str_contains($u['url'], 'http://')) { $allHttps = false; } }
    check('G every URL shown is https:// (never http://), paths kept', $allHttps
        && str_ends_with($all[array_search('bank_webhook', $keys, true)]['url'], '/payment/bank-webhook.php')
        && str_ends_with($all[array_search('google_oauth', $keys, true)]['url'], '/admin/gmail-oauth.php'));
    check('G a base still on http is flagged (ok = false) though the URL shown is https',
        BankUrls::baseOk() === str_starts_with(APP_URL, 'https://') && ($all[0]['ok'] === str_starts_with($all[0]['raw'], 'https://')));
    $pc = (string) file_get_contents($ROOT . '/admin/payment-center.php');
    check('G Payment Management carries the card with Copy buttons', str_contains($pc, '🔐 बैंकलाई दिने HTTPS ठेगाना · Bank URLs') && str_contains($pc, 'BankUrls::all()') && str_contains($pc, 'pcCopy(this)'));

    /* ================= H ================= */
    echo "\n-- H the customer pay box\n";
    $bIn = $mkBooking('SHG-2099-88102');
    $pIn = shg_customer_pay_state($bIn + ['payment' => []]);
    check('H INR pending, no proof: बाँकी, ₹2,200, the Pay button to SmartPay with the ticket key',
        is_array($pIn) && $pIn['state'] === 'due' && $pIn['dueLabel'] === inr(2200) && !$pIn['nepal']
        && str_starts_with($pIn['url'], '/smartpay.php?pnr=SHG-2099-88102&k=') && str_contains($pIn['btn'], 'Pay'), json_encode($pIn));
    $bNp = $mkBooking('SHG-2099-88103', ['fx_currency' => 'NPR', 'fx_total' => 3520]);
    $pNp = shg_customer_pay_state($bNp + ['payment' => []]);
    check('H a Nepal (NPR) sale: रू 3,520, nepal = true, PNR in remarks', is_array($pNp) && $pNp['nepal'] && $pNp['dueLabel'] === 'रू 3,520' && str_contains($pNp['remarks'], 'SHG-2099-88103'), json_encode($pNp));
    Database::insert('payments', ['booking_id' => (int) $bIn['id'], 'payment_ref' => 'B1P' . $tag, 'method' => 'upi', 'amount' => 2200, 'status' => 'pending', 'utr_number' => '4335' . random_int(10000000, 99999999)]);
    $pChk = shg_customer_pay_state($bIn + ['payment' => []]);
    check('H proof sent: जाँच हुँदैछ (no Pay button state)', is_array($pChk) && $pChk['state'] === 'checking');
    $bPaid = $mkBooking('SHG-2099-88104', ['status' => 'confirmed']);
    Database::insert('payments', ['booking_id' => (int) $bPaid['id'], 'payment_ref' => 'B1Q' . $tag, 'method' => 'upi', 'amount' => 2200, 'status' => 'verified', 'utr_number' => '4336' . random_int(10000000, 99999999)]);
    $pPaid = shg_customer_pay_state($bPaid + ['payment' => []]);
    check('H confirmed and paid: भुक्तानी भयो', is_array($pPaid) && $pPaid['state'] === 'paid' && str_contains($pPaid['label'], 'भुक्तानी भयो'));
    $bCod = $mkBooking('SHG-2099-88105', ['status' => 'confirmed', 'is_cod' => 1]);
    $pCod = shg_customer_pay_state($bCod + ['payment' => []]);
    check('H pay-at-boarding with money due: the free pay page (pay.php with the key)', is_array($pCod) && $pCod['state'] === 'due' && str_starts_with($pCod['url'], '/pay.php?pnr=SHG-2099-88105&k='));
    $bX = $mkBooking('SHG-2099-88106', ['status' => 'cancelled']);
    check('H a cancelled booking: no pay box', shg_customer_pay_state($bX + ['payment' => []]) === null);
    setKeep('bank_in_holder', 'S HARI GLOBAL TEST');
    setKeep('bank_in_account', '000123456789');
    setKeep('bank_in_ifsc', 'ICIC0001234');
    $pBank = shg_customer_pay_state($bCod + ['payment' => []]);
    check('H the company bank account shows once it is set up (and never while empty)',
        is_array($pBank) && count($pBank['bank']) >= 3 && in_array('000123456789', array_column($pBank['bank'], 1), true) && $pIn['bank'] === []);
    check('H CompanyBank refuses a wrong IFSC / account, tidies a good one',
        throwsMsg(static fn() => CompanyBank::clean('bank_in_ifsc', 'ICIC1234')) !== '' && throwsMsg(static fn() => CompanyBank::clean('bank_in_account', '12')) !== ''
        && CompanyBank::clean('bank_in_ifsc', 'icic0001234') === 'ICIC0001234' && CompanyBank::clean('bank_in_account', '0001 2345 6789') === '000123456789');
    $c4 = PayCredits::record(['source' => 'bankapi', 'currency' => 'INR', 'amount' => 2200, 'txn_id' => 'B1TXN' . strtoupper($tag) . 'S', 'ref_text' => 'SHG-2099-88102', 'dkim_ok' => 1]);
    $credits[] = $c4;
    Database::update('bank_credits', ['state' => 'matched', 'booking_id' => (int) $bIn['id'], 'acted_at' => null], 'id = :i', ['i' => $c4]);
    $pSeen = shg_customer_pay_state($bIn + ['payment' => []]);
    check('H a bank SUGGESTION for the booking shows "seen in bank" - the booking stays pending',
        is_array($pSeen) && $pSeen['bankSeen'] === true && (string) Database::scalar('SELECT status FROM bookings WHERE id = :i', ['i' => (int) $bIn['id']], '') === 'pending');
    $hs = str_replace("\r\n", "\n", (string) file_get_contents(INCLUDE_PATH . '/helpers.php'));
    check('H shg_customer_payload carries the pay box', str_contains($hs, "'pay'         => shg_customer_pay_state(\$detail)"));
    $js = (string) file_get_contents($ROOT . '/assets/js/08-signin.js');
    check('H My Tickets draws it: chip, due, Pay button (same-site links only), bank transfer, "seen in bank"; kept on refresh',
        str_contains($js, 'function myPayBox(b)') && str_contains($js, '${myPayBox(b)}') && str_contains($js, 'data-mypay=')
        && str_contains($js, "if (sb.pay !== undefined) b.pay = sb.pay || null;") && str_contains($js, 'pay: b.pay !== undefined ? b.pay : (cur.pay || null)')
        && str_contains($js, '🏛️ बैंक ट्रान्सफर · Bank transfer') && str_contains($js, '#\\/'));
    $rj = (string) file_get_contents($ROOT . '/assets/js/05-router.js');
    check('H the home screen shows the pay card for a booking with money due', str_contains($rj, "b.pay.state === 'due'") && str_contains($rj, 'window.myPayBox(dueBk)'));

    /* ================= I ================= */
    echo "\n-- I the pages, as the people who use them\n";
    $SUP = $mkAdmin('superadmin', 'Bank1 Test Super');
    $pgA = hit($A, 'admin/agent-deposits.php');
    check('I agent-deposits.php as the agent: 200, the Pay card with the report form, own deposits only, no PHP warning',
        $pgA['code'] === 200 && str_contains($pgA['body'], 'id="apForm"') && str_contains($pgA['body'], $refA)
        && str_contains($pgA['body'], 'data-deposit="' . $d4 . '"') && !str_contains($pgA['body'], 'data-deposit="' . $d5 . '"') && noWarn($pgA['body']), substr($pgA['body'], 0, 300));
    $hmA = hit($A, 'admin/agent-home.php');
    check('I agent-home.php as the agent: the Pay card + "I paid" button, still no POST form, no warning',
        $hmA['code'] === 200 && str_contains($hmA['body'], 'id="ahPay"') && str_contains($hmA['body'], 'id="apIPaid"') && !str_contains($hmA['body'], '<form method="post"') && noWarn($hmA['body']), substr($hmA['body'], 0, 300));
    $utr7 = 'BANK1T' . strtoupper($tag) . '0007';
    $pr = hit($A, 'admin/agent-deposits.php', [], ['act' => 'report', 'back' => 'home', 'amount' => '250', 'utr' => $utr7, 'paid_on' => todayISO(), 'note' => 'page test']);
    $d7 = (int) Database::scalar('SELECT id FROM agent_deposits WHERE utr = :u', ['u' => $utr7], 0);
    check('I the agent posts "I paid": a pending row and an ok flash for the page it redirects to (PRG)', $d7 > 0 && ($pr['flash'][0] ?? '') === 'ok' && ((AgentDeposits::get($d7) ?? [])['status'] ?? '') === 'pending', json_encode([$pr['loc'], $pr['flash'], substr($pr['body'], 0, 200)]));
    $pc = hit($A, 'admin/agent-deposits.php', [], ['act' => 'confirm', 'id' => (string) $d7, 'bank_checked' => '1']);
    check('I the agent posting Confirm is refused, nothing written', ($pc['flash'][0] ?? '') === 'bad' && ((AgentDeposits::get($d7) ?? [])['status'] ?? '') === 'pending' && $ledgerRows($A, 'AGD-' . $d7) === 0, json_encode($pc['flash']));
    $pp = hit($B, 'admin/agent-deposits.php', ['proof' => (string) $d7]);
    check('I another agent cannot open the deposit\'s screenshot (404)', $pp['code'] === 404);
    $po = hit($SUP, 'admin/agent-deposits.php');
    check('I agent-deposits.php as the office: the pending list with "seen in bank" for the AGT-code credit and Confirm / Reject, no warning',
        $po['code'] === 200 && str_contains($po['body'], 'id="agd-' . $d4 . '"') && str_contains($po['body'], 'बैंकमा देखियो · seen in bank') && str_contains($po['body'], 'credit #' . $c1)
        && str_contains($po['body'], 'value="confirm"') && str_contains($po['body'], 'value="reject"') && noWarn($po['body']), substr($po['body'], 0, 300));
    $nc = hit($SUP, 'admin/agent-deposits.php', [], ['act' => 'confirm', 'id' => (string) $d7]);
    check('I Confirm without the "I checked the bank" tick is refused', ($nc['flash'][0] ?? '') === 'bad' && $ledgerRows($A, 'AGD-' . $d7) === 0);
    $ok1 = hit($SUP, 'admin/agent-deposits.php', [], ['act' => 'confirm', 'id' => (string) $d7, 'bank_checked' => '1', 'amount_inr' => '250']);
    $ok2 = hit($SUP, 'admin/agent-deposits.php', [], ['act' => 'confirm', 'id' => (string) $d7, 'bank_checked' => '1', 'amount_inr' => '250']);
    check('I the office Confirm on the page writes one handover; the same POST again writes none',
        ($ok1['flash'][0] ?? '') === 'ok' && ($ok2['flash'][0] ?? '') === 'bad' && $ledgerRows($A, 'AGD-' . $d7) === 1, json_encode([$ok1['flash'], $ok2['flash']]));
    $pcp = hit($SUP, 'admin/payment-center.php', ['tab' => 'in']);
    $at = strpos($pcp['body'], 'id="pc-bank-urls"');
    $end = $at === false ? false : strpos($pcp['body'], '<div class="pc-card', $at + 10);
    $urlCard = $at === false ? '' : substr($pcp['body'], $at, $end === false ? 6000 : $end - $at);
    check('I Payment Management (India tab): Bank URLs card (https only, Copy), company bank account card, agent deposits card, no warning',
        $pcp['code'] === 200 && $urlCard !== '' && str_contains($urlCard, 'data-bank-url="icici_return"') && str_contains($urlCard, 'pcCopy(this)')
        && str_contains($urlCard, 'value="https://') && !str_contains($urlCard, 'value="http://')
        && str_contains($pcp['body'], 'id="pc-bank-acct-IN"') && str_contains($pcp['body'], 'id="pc-agent-deposits"') && noWarn($pcp['body']), substr($urlCard, 0, 300));
    foreach (['bank_np_holder', 'bank_np_account', 'bank_np_bank', 'bank_np_branch'] as $k) {
        if (!array_key_exists($k, $keep)) { $keep[$k] = Database::fetch('SELECT * FROM settings WHERE skey = :k', ['k' => $k]); }
    }
    $sv = hit($SUP, 'admin/payment-center.php', [], ['act' => 'bank_acct_save', 'tab' => 'np', 'country' => 'NP', 'bank_np_holder' => 'S HARI NP TEST', 'bank_np_account' => '01234567890', 'bank_np_bank' => 'Global IME', 'bank_np_branch' => 'Nepalgunj']);
    Settings::flush();
    check('I Payment Management saves the Nepal company account (CSRF + super-admin), shown by CompanyBank',
        $sv['code'] === 200 && str_contains($sv['body'], 'bank account saved') && in_array('01234567890', array_column(CompanyBank::rows('NP'), 1), true) && noWarn($sv['body']), substr(strip_tags($sv['body']), 0, 200));
    $mgrPc = hit($OFF, 'admin/payment-center.php');
    check('I a manager still cannot open Payment Management (super-admin only)', $mgrPc['code'] === 403);

    /* ================= J ================= */
    echo "\n-- J review fixes\n";
    require_once INCLUDE_PATH . '/booking.php';
    require_once INCLUDE_PATH . '/wapayproof.php';
    $dig = static fn(int $n): string => (string) random_int((int) (10 ** ($n - 1)), (int) (10 ** $n - 1));
    check('J a word is never a UTR ("PHONEPE", "PAYMENTFROM"); India needs 10+, Nepal 6+, with digits; one digit repeated = made up',
        AgentDeposits::utrProblem('PHONEPE', 'IN') !== '' && AgentDeposits::utrProblem('PAYMENTFROM', 'NP') !== ''
        && AgentDeposits::utrProblem('433512345678', 'IN') === '' && AgentDeposits::utrProblem('0A1B2C3', 'NP') === ''
        && AgentDeposits::utrProblem('0A1B2C3', 'IN') !== '' && AgentDeposits::utrProblem('111111111111', 'IN') !== '');
    check('J create() refuses a word as the UTR', str_contains(throwsMsg(static fn() => AgentDeposits::create($B, ['amount' => '100', 'utr' => 'PAYMENT FROM'], null, $B)), 'UTR'));
    check('J "AGT" inside a word names nobody', AgentDeposits::agentIn('XAGT' . $codeA) === null && AgentDeposits::agentIn('PRAGT ' . $codeA) === null);

    /* whole-token match only */
    $C = $mkAdmin('agent', 'Bank1 Test Agent C');
    AgentWallet::record($C, 'cash_due', 800, ['note' => 'bank1 test cash', 'by' => $OFF]);
    $utrT = '4' . $dig(11);
    $dT = AgentDeposits::create($C, ['amount' => '613.37', 'utr' => $utrT], null, $C);
    $cSub = PayCredits::record(['source' => 'bankapi', 'currency' => 'INR', 'amount' => 613.37, 'txn_id' => 'B1TXN' . strtoupper($tag) . 'J1',
        'ref_text' => 'UPI/9' . $utrT . '7/PAYMENT FROM PHONEPE', 'dkim_ok' => 1]);
    $credits[] = $cSub;
    PayCredits::tryAutoConfirm($cSub);
    $mSub = AgentDeposits::bankMatches(AgentDeposits::get($dT) ?? []);
    check('J the UTR inside a LONGER number in the remarks is no match (not linked, no "seen in bank")',
        ((AgentDeposits::get($dT) ?? [])['bank_credit_id'] ?? null) === null && $mSub === [] && !str_contains((string) (PayCredits::get($cSub)['note'] ?? ''), 'Agent deposit'), json_encode($mSub));
    $cTok = PayCredits::record(['source' => 'bankapi', 'currency' => 'INR', 'amount' => 613.37, 'txn_id' => 'B1TXN' . strtoupper($tag) . 'J2',
        'ref_text' => 'UPI/' . $utrT . '/PAYMENT FROM PHONEPE', 'dkim_ok' => 1]);
    $credits[] = $cTok;
    PayCredits::tryAutoConfirm($cTok);
    check('J the UTR as a whole token of the remarks IS a match (linked as a suggestion, still unmatched)',
        (int) ((AgentDeposits::get($dT) ?? [])['bank_credit_id'] ?? 0) === $cTok && (PayCredits::get($cTok)['state'] ?? '') === 'unmatched');

    /* the same money twice: agent deposit vs ticket proof, both orders, any spelling */
    $utrX = '5' . $dig(11);
    $dX = AgentDeposits::create($C, ['amount' => '500', 'utr' => $utrX], null, $C);
    $bX2 = $mkBooking('SHG-2099-88107');
    Database::insert('payments', ['booking_id' => (int) $bX2['id'], 'payment_ref' => 'B1R' . $tag, 'method' => 'upi', 'amount' => 2200, 'status' => 'pending']);
    $sp = throwsMsg(static fn() => BookingService::submitPaymentProof('SHG-2099-88107', ['utr' => substr($utrX, 0, 4) . ' ' . substr($utrX, 4, 4) . '-' . substr($utrX, 8), 'method' => 'upi']));
    check('J a customer proof with an agent\'s reported UTR (spaces / dash) is refused; the payment row stays empty',
        $sp !== '' && str_contains($sp, 'UTR') && (string) Database::scalar('SELECT COALESCE(utr_number, \'\') FROM payments WHERE booking_id = :b', ['b' => (int) $bX2['id']], 'x') === '', $sp);
    check('J WhatsApp proof dedupe names the agent deposit (AGD-<id>)', WaPayProof::utrUsedElsewhere($utrX, (int) $bX2['id']) === 'AGD-' . $dX);
    $pa = str_replace("\r\n", "\n", (string) file_get_contents(INCLUDE_PATH . '/payadapter.php'));
    check('J pay-at-boarding UTR claim (CodPayClaim) checks agent deposits too', str_contains($pa, 'AgentDeposits::depositWithUtr($utr) > 0'));
    /* the other order: a ticket proof stored with spaces AFTER the agent reported -> Confirm refuses */
    Database::update('payments', ['utr_number' => substr($utrX, 0, 4) . ' ' . substr($utrX, 4, 4) . ' ' . substr($utrX, 8)], 'booking_id = :b', ['b' => (int) $bX2['id']]);
    $cx = throwsMsg(static fn() => AgentDeposits::confirm($dX, $OFF, null, '', false));
    check('J Confirm re-checks the UTR under the lock: now on a ticket payment (typed with spaces) = refused, no handover',
        str_contains($cx, 'ticket') && $ledgerRows($C, 'AGD-' . $dX) === 0 && ((AgentDeposits::get($dX) ?? [])['status'] ?? '') === 'pending', $cx);
    $utrG = '6' . $dig(11);
    Database::update('payments', ['utr_number' => 'GIME-' . $utrG], 'booking_id = :b', ['b' => (int) $bX2['id']]);
    check('J a UTR a bank credit already put on a ticket (GIME-<txn>) is refused for a deposit',
        str_contains(throwsMsg(static fn() => AgentDeposits::create($C, ['amount' => '100', 'utr' => $utrG], null, $C)), 'ticket'));
    $utrNp = '7' . $dig(9);
    $apOk2 = false;
    try { Database::insert('ap_deposit_requests', ['admin_id' => $C, 'amount' => 100, 'purpose' => 'handover', 'method' => 'esewa', 'utr' => 'NP-' . $utrNp]); $apOk2 = true; } catch (Throwable $e) {}
    if ($apOk2) {
        check('J an "I paid" UTR stored with a dash (NP-123...) is the same as NP123... here',
            str_contains(throwsMsg(static fn() => AgentDeposits::create($C, ['amount' => '100', 'utr' => 'NP' . $utrNp], null, $C)), 'I paid'));
    }

    /* a rejected UTR may be reported again */
    $utrR = '8' . $dig(11);
    $dR = AgentDeposits::create($C, ['amount' => '5000', 'utr' => $utrR], null, $C);
    AgentDeposits::reject($dR, $OFF, 'wrong amount - send again');
    $rowR = AgentDeposits::get($dR) ?? [];
    $dR2 = 0;
    $again2 = throwsMsg(static function () use (&$dR2, $C, $utrR): void { $dR2 = AgentDeposits::create($C, ['amount' => '500', 'utr' => $utrR], null, $C); });
    check('J a rejected deposit\'s UTR can be reported again (the old row keeps it as <utr>-R<id>, shown without)',
        $again2 === '' && $dR2 > 0 && $rowR['utr'] === $utrR . '-R' . $dR && AgentDeposits::displayUtr((string) $rowR['utr']) === $utrR, $again2 . ' ' . json_encode($rowR));
    check('J ...but a pending one still cannot', str_contains(throwsMsg(static fn() => AgentDeposits::create($C, ['amount' => '500', 'utr' => $utrR], null, $C)), 'UTR'));
    AgentDeposits::reject($dR2, $OFF, 'test tidy');

    /* crediting less than the deposit is explicit, the shortfall stays visible */
    $utrP = '9' . $dig(11);
    $dP = AgentDeposits::create($C, ['amount' => '1000', 'utr' => $utrP], null, $C);   // C holds Rs 800
    $p1 = throwsMsg(static fn() => AgentDeposits::confirm($dP, $OFF));
    check('J more than the cash held: a clear Nepali message, nothing written', str_contains($p1, 'मात्र नगद छ') && $ledgerRows($C, 'AGD-' . $dP) === 0, $p1);
    $p2 = throwsMsg(static fn() => AgentDeposits::confirm($dP, $OFF, 800.0, 'x'));
    check('J crediting 800 of 1,000 without "credit only part" is refused', str_contains($p2, 'आंशिक') && $ledgerRows($C, 'AGD-' . $dP) === 0, $p2);
    $p3 = throwsMsg(static fn() => AgentDeposits::confirm($dP, $OFF, 800.0, '', true));
    check('J ..."part" without a reason is refused', $p3 !== '' && $ledgerRows($C, 'AGD-' . $dP) === 0, $p3);
    check('J 0 / negative INR is refused (never a silent full credit)',
        throwsMsg(static fn() => AgentDeposits::confirm($dP, $OFF, 0.0)) !== '' && throwsMsg(static fn() => AgentDeposits::confirm($dP, $OFF, -5.0)) !== '' && $ledgerRows($C, 'AGD-' . $dP) === 0);
    $pj = hit($SUP, 'admin/agent-deposits.php', [], ['act' => 'confirm', 'id' => (string) $dP, 'bank_checked' => '1', 'amount_inr' => 'abc']);
    check('J the page refuses junk INR ("abc")', ($pj['flash'][0] ?? '') === 'bad' && $ledgerRows($C, 'AGD-' . $dP) === 0, json_encode($pj['flash']));
    $pgO = hit($SUP, 'admin/agent-deposits.php');
    check('J the office form shows what the bank received, the "credit only part" tick and the cash-held warning, no warning',
        $pgO['code'] === 200 && str_contains($pgO['body'], 'Bank received') && str_contains($pgO['body'], 'name="part"') && str_contains($pgO['body'], 'credit part, with a reason') && noWarn($pgO['body']));
    AgentDeposits::confirm($dP, $OFF, 800.0, 'rest is an advance, office to settle', true);
    $rowP = null;
    foreach (AgentDeposits::listFor($C) as $r) { if ((int) $r['id'] === $dP) { $rowP = $r; } }
    $cp = $rowP !== null ? AgentDeposits::creditedOf($rowP) : ['credited' => 0, 'short' => 0];
    $audP = Database::fetch("SELECT new_value FROM audit_logs WHERE action = 'agent.deposit_confirmed' AND entity_id = :a ORDER BY id DESC LIMIT 1", ['a' => (string) $C]);
    check('J part confirm: one 800 handover, the deposit keeps 1,000 received, 200 "not credited" in the note, the list and the audit',
        $ledgerRows($C, 'AGD-' . $dP) === 1 && $rowP !== null && (float) $rowP['amount_inr'] === 1000.0 && abs($cp['credited'] - 800) < 0.001 && abs($cp['short'] - 200) < 0.001
        && str_contains((string) $rowP['decided_note'], 'not credited') && preg_match('/"not_credited_inr":200(.0+)?[,}]/', (string) ($audP['new_value'] ?? '')) === 1, json_encode([$cp, $audP]));
    $cardC = agent_pay_card($C, 'page');
    check('J the agent\'s list shows the 200 not credited', str_contains($cardC, 'खातामा लेखिएन') && str_contains($cardC, inr(200)));
    $Z = $mkAdmin('agent', 'Bank1 Test Agent Zero');
    $dZ = AgentDeposits::create($Z, ['amount' => '500', 'utr' => '3' . $dig(11)], null, $Z);
    $z1 = throwsMsg(static fn() => AgentDeposits::confirm($dZ, $OFF));
    check('J an agent holding 0: a clear Nepali message (no English AgentWallet error), nothing written', str_contains($z1, 'नगद छैन') && $ledgerRows($Z) === 0, $z1);

    /* no desk: the agent's own country */
    $NP2 = $mkAdmin('agent', 'Bank1 Test Agent NoDesk');
    Database::insert('admin_profiles', ['admin_id' => $NP2, 'country_code' => '977']);
    $NP3 = $mkAdmin('agent', 'Bank1 Test Agent NpPhone');
    Database::update('admins', ['phone' => '9779812' . $dig(6)], 'id = :i', ['i' => $NP3]);
    $c2c = AgentDeposits::countryFor($NP2);
    $c3c = AgentDeposits::countryFor($NP3);
    check('J no desk + profile country 977 / a +977 phone = Nepal (NPR, the peg rate); India stays India',
        $c2c['country'] === 'NP' && $c2c['currency'] === 'NPR' && $c2c['rate'] > 1 && $c3c['country'] === 'NP' && AgentDeposits::countryFor($C)['country'] === 'IN', json_encode([$c2c, $c3c]));
    $wNp2 = AgentDeposits::payWays($NP2, 1600);
    check('J ...and is shown the Nepal way (no UPI)', $wNp2['upi'] === null && $wNp2['currency'] === 'NPR');
} catch (Throwable $e) {
    check('no exception', false, $e->getMessage() . ' @ ' . $e->getFile() . ':' . $e->getLine());
} finally {
    bank1_cleanup();
}

echo "\n  $pass passed, $fail failed\n";
exit($fail === 0 ? 0 : 1);
