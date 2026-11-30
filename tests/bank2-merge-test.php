<?php
/**
 * =====================================================================
 *  bank2-merge-test.php — ONE pay-the-company system (bank2, 30 Nov 2026,
 *  owner: "Yes, merge them").
 *
 *   A  who may report: an agent, a counter, a staff member holding company cash - never an
 *      office login without cash, never a super-admin
 *   B  /me/ api/agentpro.php?a=deposit (a child process, signed in as the member) writes
 *      agent_deposits (AgentDeposits::create), never ap_deposit_requests; wallet JSON lists
 *      it with AGD-<id> + status; pay_ways = the agent card's pay ways; a security deposit and
 *      a bad UTR are refused; a counter (not an agent) may report too
 *   C  WhatsApp member "jama <amount> UTR …" + "ho" -> agent_deposits, reply carries AGD-<id>
 *      and the Nepali status words; a UTR already used on any path is refused
 *   D  WhatsApp office: "deposits" lists AGD-<id>; "jama ok AGD-<id>" + "ho" writes nothing
 *      (CONFIRM = "I checked the bank" must be typed); + CONFIRM = exactly ONE handover (ref
 *      AGD-<id>), audited agent.deposit_wa_confirmed with bank_checked; a repeat writes nothing;
 *      "jama no <id> why" + CONFIRM rejects; nobody decides their own (WhatsApp or core)
 *   E  the rollback switch ap_deposit_legacy_on = 1: /me/ and WhatsApp write the old
 *      ap_deposit_requests again (exactly the old path); a UTR on either side refused on the other
 *   F  admin/team.php money tab: the one queue (AGD rows + link to agent-deposits.php), an older
 *      legacy row still open is listed with its own Received / Not found; team-doc.php?agd=<id>
 *      serves the proof to the office, 403 to an agent (no IDOR)
 *  review fixes (30 Nov 2026):
 *   G  deciding needs commissions.pay everywhere: a manager whose role lost it in the matrix is
 *      refused on WhatsApp (preview AND CONFIRM), in the core and on the page; the list needs
 *      commissions.view; a person's own extra permission counts
 *   H  an older "I paid" request with no UTR + a deposit of the same amount = maybe the same money:
 *      the core / WhatsApp / page refuse the deposit's Confirm without "not the same money", the
 *      Team page refuses the older request's "✓ Received" without it (the double handover), a
 *      request whose UTR is on a deposit never confirms; WhatsApp (switch on) sends it to the page
 *   I  the rollback switch on: a manager never confirms their own WhatsApp "jama … UTR" (handover
 *      or security deposit) - nothing written
 *   J  the member hears every decision once: page Confirm / Reject and the WhatsApp CONFIRM
 *   K  every report (WhatsApp, /me/, the agent card) sends the office ONE WhatsApp alert
 *   L  a Nepal member: "jama" shows रू (cash × rate) + the AGT remarks, never the India UPI card;
 *      "₹2400" refused, "2400" previewed as रू 2,400 = ₹1,500 and filed in रू; an India member's
 *      "रू" refused; /me/ gets oweLocal
 *   M  "jama ok|no" by prefix: an older request #n still open goes to the Team page (merged), "#n"
 *      is never read as AGD-n, "AGD-n" means agent_deposits even with the switch on, no "#AGD-"
 *   N  agent-deposits.php: a counter's card links its Team money history; agent-statement.php of a
 *      non-agent says so (never another agent's statement)
 *   O/P team.php one-queue row wraps at 360px; me.js speaks the page language, prefills रू
 *
 *    php -c .claude/php-dev.ini -d extension=sodium tests/bank2-merge-test.php
 *  Rows: admins "bank2t-*", phones 70000004xx, UTR 4/5/6 + 11 digits; every row and setting it
 *  touched is removed / restored at the end. WhatsApp runs on click_to_chat (nothing is sent).
 * =====================================================================
 */
declare(strict_types=1);
if (PHP_SAPI !== 'cli') { http_response_code(403); exit('CLI only.'); }

$ROOT = dirname(__DIR__);

/* ---------- child: ONE request (an admin page or api/agentpro.php) as ONE signed-in admin ---------- */
if (($argv[1] ?? '') === '--hit') {
    $spec = json_decode((string) base64_decode((string) ($argv[2] ?? ''), true), true);
    if (!is_array($spec)) { fwrite(STDERR, "bad spec\n"); exit(2); }
    ob_start();
    require_once $ROOT . '/includes/bootstrap.php';
    if (!defined('DB_NAME') || DB_NAME !== 'shari_test') { exit(0); }
    $page = (string) $spec['page'];
    if (preg_match('#^(admin|api)/[a-z0-9\-]+\.php$#', $page) !== 1 || !is_file($ROOT . '/' . $page)) { fwrite(STDERR, "bad page\n"); exit(2); }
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
    if ($isPost) { $_POST[CSRF_TOKEN_NAME] = Security::csrfToken(); $_SERVER['HTTP_X_CSRF_TOKEN'] = Security::csrfToken(); }
    $_REQUEST = $_GET + $_POST;
    $_SERVER['REQUEST_METHOD'] = $isPost ? 'POST' : 'GET';
    $_SERVER['CONTENT_TYPE']   = $isPost ? 'application/x-www-form-urlencoded' : '';
    $_SERVER['REQUEST_URI']    = '/' . $page . ($_GET !== [] ? '?' . http_build_query($_GET) : '');
    $_SERVER['SCRIPT_NAME']    = '/' . $page;
    $_SERVER['PHP_SELF']       = '/' . $page;
    $_SERVER['HTTP_HOST']      = 'localhost';
    $_SERVER['SERVER_NAME']    = 'localhost';
    $_SERVER['REMOTE_ADDR']    = '127.0.0.1';
    $_SERVER['HTTP_USER_AGENT'] = 'bank2-merge-test';
    // api/_init.php defines SHG_APP again (bootstrap already did): that one notice is not the page's
    $prev = set_error_handler(static function (int $no, string $str, string $file = '', int $line = 0) use (&$prev): bool {
        if (str_contains($str, 'SHG_APP already defined')) { return true; }
        return is_callable($prev) ? (bool) $prev($no, $str, $file, $line) : false;
    });
    register_shutdown_function(static function (): void {
        $body = '';
        while (ob_get_level() > 0) { $body = (string) ob_get_clean() . $body; }
        $code = http_response_code();
        $flash = $_SESSION['agd_flash'] ?? null;
        echo '@@B2@@' . base64_encode((string) json_encode(['code' => $code === false ? 200 : (int) $code,
            'flash' => is_array($flash) ? [(string) ($flash[0] ?? ''), (string) ($flash[1] ?? '')] : null, 'body' => base64_encode($body)])) . '@@';
    });
    chdir($ROOT . '/' . dirname($page));
    require $ROOT . '/' . $page;
    exit(0);
}
/** @return array{code:int, flash:?array, body:string, json:?array} */
function hit(int $asId, string $page, array $get = [], ?array $post = null): array {
    global $ROOT;
    $ini  = $ROOT . DIRECTORY_SEPARATOR . '.claude' . DIRECTORY_SEPARATOR . 'php-dev.ini';
    if (!is_file($ini)) { $ini = (string) php_ini_loaded_file(); }
    $spec = base64_encode((string) json_encode(['as' => $asId, 'page' => $page, 'get' => $get, 'post' => $post]));
    $cmd  = escapeshellarg(PHP_BINARY) . (is_file($ini) ? ' -c ' . escapeshellarg($ini) : '') . ' -d extension=sodium ' . escapeshellarg(__FILE__) . ' --hit ' . $spec;
    $proc = proc_open($cmd, [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes, $ROOT);
    if (!is_resource($proc)) { return ['code' => 0, 'flash' => null, 'body' => '(no child)', 'json' => null]; }
    $out = (string) stream_get_contents($pipes[1]);
    $err = (string) stream_get_contents($pipes[2]);
    fclose($pipes[1]); fclose($pipes[2]);
    proc_close($proc);
    if (preg_match('/@@B2@@([A-Za-z0-9+\/=]+)@@/', $out, $m) !== 1) {
        return ['code' => 0, 'flash' => null, 'body' => '(no result) ' . substr($out . ' ' . $err, 0, 600), 'json' => null];
    }
    $r = json_decode((string) base64_decode($m[1]), true) ?: [];
    $body = (string) base64_decode((string) ($r['body'] ?? ''));
    $j = json_decode($body, true);
    return ['code' => (int) ($r['code'] ?? 0), 'flash' => $r['flash'] ?? null, 'body' => $body, 'json' => is_array($j) ? $j : null];
}
function noWarn(string $body): bool {
    return stripos($body, 'Warning:') === false && stripos($body, 'Fatal error') === false && stripos($body, 'Deprecated:') === false && stripos($body, 'Notice:') === false;
}

define('SHG_APP', true);
require_once $ROOT . '/includes/bootstrap.php';
if (!defined('DB_NAME') || DB_NAME !== 'shari_test') { echo "  SKIP  not shari_test\n"; exit(0); }
foreach (['fare', 'seats', 'qr', 'pdf', 'ticket', 'booking', 'notify', 'agentwallet', 'agentpro', 'agentpro-wa', 'agentdeposits'] as $f) {
    require_once INCLUDE_PATH . '/' . $f . '.php';
}

$pass = 0; $fail = 0;
function check(string $l, bool $ok, string $extra = ''): void {
    global $pass, $fail;
    if ($ok) { $pass++; echo "  PASS  $l\n"; } else { $fail++; echo "  FAIL  $l" . ($extra !== '' ? ' — ' . mb_substr($extra, 0, 500) : '') . "\n"; }
}
function throwsMsg(callable $f): string {
    try { $f(); return ''; } catch (Throwable $e) { return $e->getMessage() !== '' ? $e->getMessage() : get_class($e); }
}
function wa(string $from, string $text): string { $r = ApWa::reply('+' . $from, $text, 'text'); return (string) ($r['text'] ?? ''); }

$tag = bin2hex(random_bytes(3));
$keep = [];
function setKeep(string $k, string $v, string $t = 'string'): void {
    global $keep;
    if (!array_key_exists($k, $keep)) { $keep[$k] = Database::fetch('SELECT * FROM settings WHERE skey = :k', ['k' => $k]); }
    Settings::set($k, $v, $t, 'agentpro', false);
    Settings::flush();
}
$PH = ['ag' => '7000000401', 'ct' => '7000000402', 'mgr' => '7000000403', 'st' => '7000000404', 'np' => '7000000405', 'tw' => '7000000406'];
$mlMax = (int) Database::scalar('SELECT COALESCE(MAX(id), 0) FROM message_logs', [], 0);
$admins = [];
$utr = static fn(string $first): string => $first . str_pad((string) random_int(0, 99999999999), 11, '0', STR_PAD_LEFT);
$mk = static function (string $role, string $name, string $phone = '') use (&$admins, $tag): int {
    $id = (int) Database::insert('admins', ['username' => 'bank2t-' . $role . count($admins) . '-' . $tag,
        'password_hash' => password_hash(bin2hex(random_bytes(8)), PASSWORD_DEFAULT), 'full_name' => $name,
        'phone' => $phone !== '' ? $phone : null, 'role' => $role, 'is_active' => 1, 'must_change_pw' => 0]);
    $admins[] = $id;
    AgentWallet::saveProfile($id, ['country_code' => '91', 'agent_kind' => 'person']);
    return $id;
};
$ledger = static fn(int $aid, string $ref = ''): int => (int) Database::scalar(
    "SELECT COUNT(*) FROM agent_ledger WHERE agent_admin_id = :a AND entry_type = 'cash_handover'" . ($ref !== '' ? ' AND ref = :r' : ''),
    ['a' => $aid] + ($ref !== '' ? ['r' => $ref] : []), 0);
$apRows = static fn(int $aid): int => (int) Database::scalar('SELECT COUNT(*) FROM ap_deposit_requests WHERE admin_id = :a', ['a' => $aid], 0);
$agdRows = static fn(int $aid): int => (int) Database::scalar('SELECT COUNT(*) FROM agent_deposits WHERE agent_admin_id = :a', ['a' => $aid], 0);
$noteMax = (int) Database::scalar('SELECT COALESCE(MAX(id), 0) FROM notifications', [], 0);
$proofs = [];

function bank2_cleanup(): void {
    global $keep, $admins, $PH, $noteMax, $proofs, $mlMax;
    try { Database::run("DELETE FROM notifications WHERE id > :m AND audience = 'admin' AND link = '/admin/agent-deposits.php'", ['m' => $noteMax]); } catch (Throwable $e) {}
    try { Database::run("DELETE FROM message_logs WHERE id > :m AND to_number LIKE '%70000004%'", ['m' => $mlMax]); } catch (Throwable $e) {}
    foreach ($admins as $a) {
        try { AgentWallet::setAgentCode($a, null); } catch (Throwable $e) {}
        foreach (['agent_deposits' => 'agent_admin_id', 'ap_deposit_requests' => 'admin_id', 'agent_ledger' => 'agent_admin_id',
                  'ap_members' => 'admin_id', 'admin_profiles' => 'admin_id', 'ap_wa_links' => 'admin_id'] as $t => $c) {
            try { Database::run("DELETE FROM $t WHERE $c = :a", ['a' => $a]); } catch (Throwable $e) {}
        }
        try { Database::delete('admins', 'id = :i', ['i' => $a]); } catch (Throwable $e) {}
    }
    foreach ($PH as $p) {
        foreach (['ap_wa_state', 'ap_wa_links'] as $t) { try { Database::delete($t, 'phone = :p', ['p' => normalisePhone('+' . $p)]); Database::delete($t, 'phone = :p', ['p' => $p]); } catch (Throwable $e) {} }
        try { Database::delete('kv_store', "kkey = :p AND kscope IN ('wa_stage','wa_ticket_fix','wa_agent','wa_booking')", ['p' => $p]); } catch (Throwable $e) {}
    }
    try { Database::run("DELETE FROM rate_limits WHERE bucket LIKE 'agent_deposit%' OR bucket LIKE 'ap\\_%' OR bucket LIKE 'apapi%'"); } catch (Throwable $e) {}
    foreach ($proofs as $p) { $abs = AgentPro::privateAbs($p); if ($abs !== null) { @unlink($abs); } }
    foreach ($keep as $k => $row) {
        Database::delete('settings', 'skey = :k', ['k' => $k]);
        if (is_array($row)) { Database::insert('settings', $row); }
    }
    Settings::flush();
}

try {
    check('setup: agent_deposits + ap_deposit_requests are there', AgentDeposits::ready() && AgentPro::available());
    foreach (['whatsapp_driver' => 'click_to_chat', 'ap_wa_on' => '1', 'ap_wa_admin_on' => '1', 'ap_ai_on' => '0', 'ap_ai_ack' => '0',
              'agent_kyc_required' => '0', 'ap_deposit_legacy_on' => '0'] as $k => $v) {
        setKeep($k, $v, in_array($v, ['0', '1'], true) ? 'bool' : 'string');
    }
    Database::run("DELETE FROM rate_limits WHERE bucket LIKE 'agent_deposit%' OR bucket LIKE 'ap\\_%' OR bucket LIKE 'apapi%'");
    $AG  = $mk('agent', 'Bank2 Test Agent', $PH['ag']);
    AgentWallet::setAgentCode($AG, AgentWallet::nextFreeAgentCode('person'), 0);
    $CT  = $mk('counter', 'Bank2 Test Counter', $PH['ct']);
    $ST  = $mk('support', 'Bank2 Test Staff Cash', $PH['st']);
    $SN  = $mk('support', 'Bank2 Test Staff NoCash');
    $MGR = $mk('manager', 'Bank2 Test Office', $PH['mgr']);
    $SUP = $mk('superadmin', 'Bank2 Test Super');
    foreach ([$AG => 6000, $CT => 3000, $ST => 1000, $SUP => 500] as $who => $cash) {
        AgentWallet::record($who, 'cash_due', $cash, ['note' => 'bank2 test cash', 'by' => $MGR]);
    }
    foreach ([$AG, $CT, $ST, $MGR] as $m) { try { AgentPro::ensureMember($m, $m === $AG ? 'agent' : 'staff'); } catch (Throwable $e) {} }
    check('setup: the switch is off = merged', AgentDeposits::merged() && !AgentDeposits::legacyOn());

    /* ================= A ================= */
    echo "\n-- A who may report\n";
    check('A agent / counter / staff holding company cash may report',
        AgentDeposits::mayPay($AG) && AgentDeposits::mayPay($CT) && AgentDeposits::mayPay($ST));
    check('A an office login without cash, a super-admin (even with ledger rows), an unknown id may not',
        !AgentDeposits::mayPay($SN) && !AgentDeposits::mayPay($MGR) && !AgentDeposits::mayPay($SUP) && !AgentDeposits::mayPay(0) && !AgentDeposits::mayPay(999999999));
    check('A AgentDeposits::create refuses them too',
        throwsMsg(static fn() => AgentDeposits::create($SN, ['amount' => '100', 'utr' => '4' . '12345678901'], null, $SN)) !== ''
        && throwsMsg(static fn() => AgentDeposits::create($SUP, ['amount' => '100', 'utr' => '4' . '12345678902'], null, $SUP)) !== '' && $agdRows($SN) === 0 && $agdRows($SUP) === 0);

    /* ================= B ================= */
    echo "\n-- B /me/ Pay company -> agent_deposits\n";
    $u1 = $utr('4');
    $r = hit($AG, 'api/agentpro.php', ['a' => 'deposit'], ['amount' => '1500', 'utr' => $u1, 'paid_on' => todayISO(), 'note' => 'bank2 me', 'purpose' => 'handover', 'method' => 'upi']);
    $did = (int) ($r['json']['data']['id'] ?? 0);
    $row = $did > 0 ? (AgentDeposits::get($did) ?? []) : [];
    check('B /me/ deposit: ok, one agent_deposits row pending with the UTR, ref AGD-<id> in the answer',
        ($r['json']['ok'] ?? false) === true && ($row['status'] ?? '') === 'pending' && ($row['utr'] ?? '') === $u1 && (int) ($row['agent_admin_id'] ?? 0) === $AG
        && ($r['json']['data']['ref'] ?? '') === 'AGD-' . $did, mb_substr($r['body'], 0, 400));
    check('B ...and NOTHING in ap_deposit_requests; the ledger untouched', $apRows($AG) === 0 && $ledger($AG) === 0);
    $w = hit($AG, 'api/agentpro.php', ['a' => 'wallet']);
    $deps = (array) ($w['json']['data']['deposits'] ?? []);
    check('B wallet JSON: the member sees it (AGD ref, "open" pill, the Nepali status words) and payIn merged',
        ($deps[0]['ref'] ?? '') === 'AGD-' . $did && ($deps[0]['status'] ?? '') === 'open' && str_contains((string) ($deps[0]['label'] ?? ''), 'अफिसको जाँचमा')
        && ($w['json']['data']['payIn']['merged'] ?? false) === true && ($w['json']['data']['payIn']['may'] ?? false) === true
        && ($w['json']['data']['payIn']['ref'] ?? '') === AgentDeposits::refFor($AG), mb_substr($w['body'], 0, 400));
    $pw = hit($AG, 'api/agentpro.php', ['a' => 'pay_ways'], ['amount' => '1500']);
    check('B pay_ways = AgentDeposits::payWays (the AGT reference; UPI when the company has one)',
        ($pw['json']['ok'] ?? false) === true && ($pw['json']['data']['ref'] ?? '') === AgentDeposits::refFor($AG)
        && (Settings::getString('upi_id', '') === '' || str_contains((string) ($pw['json']['data']['upi']['uri'] ?? ''), 'tn=' . AgentDeposits::refFor($AG))), mb_substr($pw['body'], 0, 300));
    $dupMe = hit($AG, 'api/agentpro.php', ['a' => 'deposit'], ['amount' => '1500', 'utr' => substr($u1, 0, 6) . ' ' . substr($u1, 6)]);
    check('B the same UTR again (spaced) is refused, nothing new', ($dupMe['json']['ok'] ?? true) === false && $agdRows($AG) === 1, mb_substr($dupMe['body'], 0, 300));
    $sec = hit($AG, 'api/agentpro.php', ['a' => 'deposit'], ['amount' => '500', 'utr' => $utr('4'), 'purpose' => 'security']);
    $bad = hit($AG, 'api/agentpro.php', ['a' => 'deposit'], ['amount' => '500', 'utr' => 'PHONEPE']);
    check('B a "security deposit" and a word for a UTR are refused (nothing written)',
        ($sec['json']['ok'] ?? true) === false && ($bad['json']['ok'] ?? true) === false && $agdRows($AG) === 1 && $apRows($AG) === 0);
    $rc = hit($CT, 'api/agentpro.php', ['a' => 'deposit'], ['amount' => '700', 'utr' => $utr('4')]);
    check('B a counter (not an agent) reports from /me/ too', ($rc['json']['ok'] ?? false) === true && $agdRows($CT) === 1 && $apRows($CT) === 0, mb_substr($rc['body'], 0, 300));
    $rn = hit($SN, 'api/agentpro.php', ['a' => 'deposit'], ['amount' => '700', 'utr' => $utr('4')]);
    check('B an office login with no company cash is refused', ($rn['json']['ok'] ?? true) === false && $agdRows($SN) === 0 && $apRows($SN) === 0);
    $js = str_replace("\r\n", "\n", (string) file_get_contents($ROOT . '/assets/agentpro/me.js'));
    check('B me.js: the merged sheet asks pay_ways, needs the UTR, posts deposit; the old sheet only when not merged',
        str_contains($js, "api('pay_ways'") && str_contains($js, 'S.wallet.payIn.merged') && str_contains($js, 'function sheetPayMerged(pi)'));

    /* ================= C ================= */
    echo "\n-- C WhatsApp member jama -> agent_deposits\n";
    $u2 = $utr('5');
    $t = wa($PH['ag'], 'jama 2000 UTR ' . $u2);
    check('C "jama 2000 UTR …" is a preview first (nothing filed)', str_contains($t, '*ho*') && str_contains($t, $u2) && $agdRows($AG) === 1, $t);
    $t = wa($PH['ag'], 'ho');
    $wd = (int) Database::scalar('SELECT id FROM agent_deposits WHERE utr = :u', ['u' => $u2], 0);
    check('C "ho" files ONE agent_deposits row; the reply has AGD-<id> and "अफिसको जाँचमा"',
        $wd > 0 && $agdRows($AG) === 2 && $apRows($AG) === 0 && str_contains($t, 'AGD-' . $wd) && str_contains($t, 'अफिसको जाँचमा'), $t);
    $t = wa($PH['ag'], 'jama 2000 UTR ' . $u1);
    check('C a UTR already reported from /me/ is refused on WhatsApp (nothing recorded)', str_contains($t, '⚠️') && $agdRows($AG) === 2, $t);
    $t = wa($PH['ag'], 'jama 200 UTR 12AB');
    check('C a short / made-up UTR files nothing', $agdRows($AG) === 2 && $apRows($AG) === 0, $t);
    $dupX = throwsMsg(static fn() => AgentDeposits::create($CT, ['amount' => '2000', 'utr' => $u2], null, $CT));
    check('C ...and the WhatsApp UTR is refused on the card / /me/ for anyone', str_contains($dupX, 'UTR'), $dupX);

    /* ================= D ================= */
    echo "\n-- D WhatsApp office list / confirm / decline\n";
    Database::run("INSERT INTO ap_wa_links (phone, admin_id, via, verified_at, revoked_at) VALUES (:p, :a, 'otp', NOW(), NULL)
                   ON DUPLICATE KEY UPDATE admin_id = VALUES(admin_id), via = 'otp', revoked_at = NULL", ['p' => normalisePhone('+' . $PH['mgr']), 'a' => $MGR]);
    $t = wa($PH['mgr'], 'deposits');
    check('D "deposits" lists the one queue (AGD-<id>)', str_contains($t, 'AGD-' . $did) && str_contains($t, 'AGD-' . $wd), $t);
    $t = wa($PH['mgr'], 'jama ok AGD-' . $wd);
    check('D "jama ok AGD-<id>" previews and says CONFIRM = "I checked the bank"', str_contains($t, 'AGD-' . $wd) && str_contains($t, 'CONFIRM') && (str_contains($t, 'बैंकमा हेरेँ') || str_contains($t, 'checked the bank')) && $ledger($AG) === 0, $t);
    $t = wa($PH['mgr'], 'ho');
    check('D a plain "ho" is not enough: nothing written, asked to type CONFIRM', $ledger($AG) === 0 && str_contains($t, 'CONFIRM') && ((AgentDeposits::get($wd) ?? [])['status'] ?? '') === 'pending', $t);
    $t = wa($PH['mgr'], 'CONFIRM');
    $rw = AgentDeposits::get($wd) ?? [];
    check('D CONFIRM writes exactly ONE handover (ref AGD-<id>), decided by the office member',
        $ledger($AG) === 1 && $ledger($AG, 'AGD-' . $wd) === 1 && ($rw['status'] ?? '') === 'confirmed' && (int) ($rw['decided_by'] ?? 0) === $MGR && str_contains($t, '✅'), $t);
    $aud = Database::fetch("SELECT new_value FROM audit_logs WHERE action = 'agent.deposit_wa_confirmed' AND entity_id = :a ORDER BY id DESC LIMIT 1", ['a' => (string) $AG]);
    check('D audited agent.deposit_wa_confirmed with bank_checked (and the core agent.deposit_confirmed)',
        $aud !== null && str_contains((string) $aud['new_value'], '"bank_checked":true')
        && Database::exists("SELECT 1 FROM audit_logs WHERE action = 'agent.deposit_confirmed' AND entity_id = :a", ['a' => (string) $AG]));
    $t = wa($PH['mgr'], 'CONFIRM');
    $t2 = wa($PH['mgr'], 'jama ok ' . $wd);
    wa($PH['mgr'], 'CONFIRM');
    check('D a repeated CONFIRM / a second "jama ok" writes nothing twice', $ledger($AG, 'AGD-' . $wd) === 1 && $ledger($AG) === 1, $t . ' | ' . $t2);
    $t = wa($PH['mgr'], 'jama no ' . $did);
    check('D "jama no <id>" without a reason asks for it', str_contains($t, '✍️') && ((AgentDeposits::get($did) ?? [])['status'] ?? '') === 'pending', $t);
    wa($PH['mgr'], 'jama no ' . $did . ' bank ma bhetiyena');
    $t = wa($PH['mgr'], 'CONFIRM');
    check('D "jama no <id> why" + CONFIRM rejects with the reason, no ledger row',
        ((AgentDeposits::get($did) ?? [])['status'] ?? '') === 'rejected' && $ledger($AG) === 1, $t);
    /* nobody decides their own */
    $own = AgentDeposits::create($ST, ['amount' => '300', 'utr' => $utr('6')], null, $ST);
    check('D core: a member never confirms their own deposit', throwsMsg(static fn() => AgentDeposits::confirm($own, $ST)) !== '' && $ledger($ST) === 0);
    $mgrOwn = 0;
    AgentWallet::record($MGR, 'cash_due', 800, ['note' => 'bank2 test office cash', 'by' => $SUP]);
    $mgrOwn = AgentDeposits::create($MGR, ['amount' => '400', 'utr' => $utr('6')], null, $MGR);
    $t = wa($PH['mgr'], 'jama ok ' . $mgrOwn);
    wa($PH['mgr'], 'CONFIRM');
    check('D WhatsApp: the office member cannot confirm their OWN deposit', ((AgentDeposits::get($mgrOwn) ?? [])['status'] ?? '') === 'pending' && $ledger($MGR) === 0, $t);
    $t = wa($PH['ag'], 'jama ok ' . $own);
    check('D an agent typing "jama ok <id>" has no permission (nothing written)', $ledger($ST) === 0 && ((AgentDeposits::get($own) ?? [])['status'] ?? '') === 'pending', $t);

    /* ================= E ================= */
    echo "\n-- E rollback: ap_deposit_legacy_on = 1\n";
    setKeep('ap_deposit_legacy_on', '1', 'bool');
    check('E switch on: not merged', !AgentDeposits::merged() && AgentDeposits::legacyOn());
    $u3 = $utr('4');
    $rl = hit($CT, 'api/agentpro.php', ['a' => 'deposit'], ['amount' => '600', 'purpose' => 'handover', 'method' => 'upi', 'utr' => $u3]);
    check('E /me/ deposit writes ap_deposit_requests again (the old path), not agent_deposits',
        ($rl['json']['ok'] ?? false) === true && $apRows($CT) === 1 && $agdRows($CT) === 1, mb_substr($rl['body'], 0, 300));
    $wl = hit($CT, 'api/agentpro.php', ['a' => 'wallet']);
    check('E wallet: payIn not merged (the old sheet); the old request is listed', ($wl['json']['data']['payIn']['merged'] ?? true) === false
        && in_array('open', array_column((array) ($wl['json']['data']['deposits'] ?? []), 'status'), true));
    $u4 = $utr('5');
    wa($PH['ag'], 'jama 900 UTR ' . $u4);
    $t = wa($PH['ag'], 'ho');
    check('E WhatsApp "jama … UTR" + ho writes ap_deposit_requests again', $apRows($AG) === 1 && $agdRows($AG) === 2, $t);
    $dupL = throwsMsg(static fn() => AgentDeposits::create($AG, ['amount' => '900', 'utr' => $u4], null, $AG));
    check('E a UTR on the old queue is refused on the new one (and the reverse)', str_contains($dupL, 'UTR')
        && throwsMsg(static fn() => AgentPro::requestDeposit($CT, 100, 'handover', 'upi', $u2)) !== '');
    setKeep('ap_deposit_legacy_on', '0', 'bool');

    /* ================= F ================= */
    echo "\n-- F office pages\n";
    $proofDep = 0;
    $pngPath = '';
    try {
        /* a re-encoded JPG where storePrivate keeps them (a CLI run cannot pass is_uploaded_file) */
        $img = imagecreatetruecolor(40, 40);
        ensureDir(UPLOAD_PATH . '/agents-kyc');
        $pngPath = 'agents-kyc/bank2t-' . $tag . '.jpg';
        imagejpeg($img, UPLOAD_PATH . '/' . $pngPath, 80);
        $proofs[] = $pngPath;
        $proofDep = AgentDeposits::create($CT, ['amount' => '250', 'utr' => $utr('6')], null, $CT);
        Database::update('agent_deposits', ['proof_file' => $pngPath], 'id = :i', ['i' => $proofDep]);
    } catch (Throwable $e) {
        echo '  (proof image not made: ' . $e->getMessage() . ")\n";
    }
    $tp = hit($SUP, 'admin/team.php', ['tab' => 'money']);
    check('F team.php money: the one queue (AGD rows, link to agent-deposits.php), the legacy row still open with its own buttons, no warning',
        $tp['code'] === 200 && str_contains($tp['body'], 'one queue') && str_contains($tp['body'], 'AGD-' . $own) && str_contains($tp['body'], '/admin/agent-deposits.php')
        && str_contains($tp['body'], 'Older "I paid" requests') && str_contains($tp['body'], 'value="confirm_dep"') && noWarn($tp['body']), mb_substr(strip_tags($tp['body']), 0, 300));
    $legacyId = (int) Database::scalar("SELECT id FROM ap_deposit_requests WHERE admin_id = :a AND status = 'open' LIMIT 1", ['a' => $CT], 0);
    $tc = hit($MGR, 'admin/team.php', ['tab' => 'money'], ['action' => 'confirm_dep', 'dep' => (string) $legacyId]);
    check('F the legacy row is still confirmable through the old path (one handover)',
        $legacyId > 0 && (string) Database::scalar('SELECT status FROM ap_deposit_requests WHERE id = :i', ['i' => $legacyId], '') === 'confirmed' && $ledger($CT) === 1, mb_substr(strip_tags($tc['body']), 0, 200));
    if ($proofDep > 0) {
        $doc = hit($SUP, 'admin/team-doc.php', ['agd' => (string) $proofDep]);
        check('F team-doc.php?agd=<id> serves the screenshot to the office', $doc['code'] === 200 && strlen($doc['body']) > 20 && !str_contains($doc['body'], 'may not'), (string) $doc['code']);
        $docA = hit($AG, 'admin/team-doc.php', ['agd' => (string) $proofDep]);
        check('F ...403 to an agent (another member\'s proof - no IDOR)', $docA['code'] === 403, (string) $docA['code'] . ' ' . mb_substr($docA['body'], 0, 100));
        $docN = hit($SN, 'admin/team-doc.php', ['agd' => (string) $proofDep]);
        check('F ...403 to staff without the money permission', $docN['code'] === 403, (string) $docN['code']);
    }
    $src = str_replace("\r\n", "\n", (string) file_get_contents($ROOT . '/api/agentpro.php'));
    check('F api/agentpro.php deposit: CSRF on every POST, merged path = AgentDeposits::create with the member\'s own id + rate limit',
        str_contains($src, "Security::requireCsrf();") && str_contains($src, '$did = AgentDeposits::create($mid, [') && str_contains($src, "Security::rateLimit('agent_deposit_report', (string) \$mid, 12, 3600)"));

    /* ================= review fixes ================= */
    $mlTo = static fn(string $ph): int => (int) Database::scalar("SELECT COUNT(*) FROM message_logs WHERE channel = 'whatsapp' AND to_number LIKE :p", ['p' => '%' . $ph], 0);
    $mlLast = static fn(string $ph): string => (string) Database::scalar("SELECT body FROM message_logs WHERE channel = 'whatsapp' AND to_number LIKE :p ORDER BY id DESC LIMIT 1", ['p' => '%' . $ph], '');
    $status = static fn(int $id): string => (string) ((AgentDeposits::get($id) ?? [])['status'] ?? '');
    $apStatus = static fn(int $id): string => (string) Database::scalar('SELECT status FROM ap_deposit_requests WHERE id = :i', ['i' => $id], '');

    /* ================= G ================= */
    echo "\n-- G deciding needs commissions.pay (the page's rule) on WhatsApp and in the core\n";
    check('G mayDecide: a super-admin and a manager (default) yes; an agent, a support login, an unknown id no',
        AgentDeposits::mayDecide($SUP) && AgentDeposits::mayDecide($MGR) && !AgentDeposits::mayDecide($AG) && !AgentDeposits::mayDecide($SN) && !AgentDeposits::mayDecide(0) && !AgentDeposits::mayDecide(999999999));
    Database::update('admins', ['permissions' => json_encode(['commissions.pay'])], 'id = :i', ['i' => $SN]);
    check('G ...a person\'s own extra commissions.pay counts (admins.permissions)', AgentDeposits::mayDecide($SN));
    Database::update('admins', ['permissions' => null], 'id = :i', ['i' => $SN]);
    setKeep('role_permissions_override', (string) json_encode(['manager' => ['commissions.pay' => false]]), 'json');
    check('G the super-admin unticks commissions.pay for "manager" in the matrix: the manager may no longer decide', !AgentDeposits::mayDecide($MGR) && AgentDeposits::mayView($MGR));
    $t = wa($PH['mgr'], 'jama ok AGD-' . $own);
    $t2 = wa($PH['mgr'], 'CONFIRM');
    check('G WhatsApp "jama ok AGD-<id>" is refused at the preview (🔒) and a CONFIRM after it writes nothing',
        str_contains($t, '🔒') && !str_contains($t, 'CONFIRM*') && $status($own) === 'pending' && $ledger($ST) === 0, $t . ' | ' . $t2);
    $t = wa($PH['mgr'], 'jama no AGD-' . $own . ' not in the bank');
    wa($PH['mgr'], 'CONFIRM');
    check('G ..."jama no AGD-<id> why" too', str_contains($t, '🔒') && $status($own) === 'pending', $t);
    $x = throwsMsg(static fn() => AgentDeposits::confirm($own, $MGR));
    $y = throwsMsg(static fn() => AgentDeposits::reject($own, $MGR, 'not in the bank'));
    check('G core: AgentDeposits::confirm / reject refuse the manager (commissions.pay), nothing written',
        str_contains($x, 'commissions.pay') && str_contains($y, 'commissions.pay') && $status($own) === 'pending' && $ledger($ST) === 0, $x . ' | ' . $y);
    $pg = hit($MGR, 'admin/agent-deposits.php', [], ['act' => 'confirm', 'id' => (string) $own, 'bank_checked' => '1']);
    check('G the page refuses them as before (same rule)', ($pg['flash'][0] ?? '') === 'bad' && $status($own) === 'pending', json_encode($pg['flash']));
    $t = wa($PH['mgr'], 'deposits');
    check('G the "deposits" list still opens with commissions.view (as the page shows it)', str_contains($t, 'AGD-' . $own), $t);
    setKeep('role_permissions_override', (string) json_encode(['manager' => ['commissions.pay' => false, 'commissions.view' => false]]), 'json');
    $t = wa($PH['mgr'], 'deposits');
    check('G ...and is refused (🔒) without commissions.view: no member\'s UTR / amount shown', str_contains($t, '🔒') && !str_contains($t, 'AGD-' . $own), $t);
    setKeep('role_permissions_override', '[]', 'json');
    check('G matrix restored: the manager decides again', AgentDeposits::mayDecide($MGR));

    /* ================= H ================= */
    echo "\n-- H an older \"I paid\" request with no UTR + a deposit of the same amount = maybe the same money\n";
    $HA = $mk('agent', 'Bank2 Test Agent Twin', $PH['tw']);
    AgentWallet::record($HA, 'cash_due', 5000, ['note' => 'bank2 test cash', 'by' => $SUP]);
    try { AgentPro::ensureMember($HA, 'agent'); } catch (Throwable $e) {}
    $L = (int) Database::insert('ap_deposit_requests', ['admin_id' => $HA, 'amount' => 2000, 'purpose' => 'handover', 'method' => 'upi',
        'utr' => null, 'note' => 'bank2 twin test - a /me/ report with only a screenshot']);
    $A1 = AgentDeposits::create($HA, ['amount' => '2000', 'utr' => $utr('4')], null, $HA);
    check('H the later "jama 2000 UTR …" is filed (the older request has no UTR to match)', $A1 > 0 && $L > 0);
    $Lrow = Database::fetch('SELECT * FROM ap_deposit_requests WHERE id = :i', ['i' => $L]) ?? [];
    check('H twinsOfLegacy / legacyTwinsOf see the pair both ways',
        array_column(AgentDeposits::twinsOfLegacy($Lrow), 'id') == [$A1] && array_column(AgentDeposits::legacyTwinsOf(AgentDeposits::get($A1) ?? []), 'id') == [$L]);
    $x = throwsMsg(static fn() => AgentDeposits::confirm($A1, $MGR));
    check('H core: the deposit\'s Confirm is refused while the older request may be the same money (no handover)',
        str_contains($x, 'not the same money') && $ledger($HA) === 0 && $status($A1) === 'pending', $x);
    $t = wa($PH['mgr'], 'jama ok AGD-' . $A1);
    $t2 = wa($PH['mgr'], 'CONFIRM');
    check('H WhatsApp: "jama ok AGD-<id>" sends such a pair to the page; a CONFIRM after it writes nothing',
        str_contains($t, '#' . $L) && str_contains($t, 'agent-deposits.php') && $ledger($HA) === 0 && $status($A1) === 'pending', $t . ' | ' . $t2);
    $pg = hit($SUP, 'admin/agent-deposits.php');
    check('H the page shows the older request beside the deposit, with the "not the same money" tick',
        $pg['code'] === 200 && str_contains($pg['body'], 'maybe the same money') && str_contains($pg['body'], 'name="not_same"') && str_contains($pg['body'], '#' . $L) && noWarn($pg['body']));
    $p1 = hit($SUP, 'admin/agent-deposits.php', [], ['act' => 'confirm', 'id' => (string) $A1, 'bank_checked' => '1']);
    check('H page Confirm without the tick: refused, nothing written', ($p1['flash'][0] ?? '') === 'bad' && $ledger($HA) === 0, json_encode($p1['flash']));
    $p2 = hit($SUP, 'admin/agent-deposits.php', [], ['act' => 'confirm', 'id' => (string) $A1, 'bank_checked' => '1', 'not_same' => '1']);
    $aud = Database::fetch("SELECT new_value FROM audit_logs WHERE action = 'agent.deposit_confirmed' AND entity_id = :a ORDER BY id DESC LIMIT 1", ['a' => (string) $HA]);
    check('H ...with "not the same money": ONE handover; the choice is in the decided note and the audit',
        ($p2['flash'][0] ?? '') === 'ok' && $ledger($HA, 'AGD-' . $A1) === 1 && $ledger($HA) === 1
        && str_contains((string) ((AgentDeposits::get($A1) ?? [])['decided_note'] ?? ''), 'not the same money')
        && str_contains((string) ($aud['new_value'] ?? ''), '"not_same_as_requests":[' . $L . ']'), json_encode([$p2['flash'], $aud]));
    $tg = hit($MGR, 'admin/team.php', ['tab' => 'money']);
    check('H team.php: the older request shows the deposit of the same amount next to it, with the tick',
        str_contains($tg['body'], 'maybe the same money') && str_contains($tg['body'], 'AGD-' . $A1) && str_contains($tg['body'], 'name="not_same"') && noWarn($tg['body']));
    hit($MGR, 'admin/team.php', ['tab' => 'money'], ['action' => 'confirm_dep', 'dep' => (string) $L]);
    check('H team.php "✓ Received" on the older request is refused: no second handover for one transfer (the finding)',
        $apStatus($L) === 'open' && $ledger($HA) === 1);
    hit($MGR, 'admin/team.php', ['tab' => 'money'], ['action' => 'confirm_dep', 'dep' => (string) $L, 'not_same' => '1']);
    check('H ...only the explicit "not the same money" confirms it, audited',
        $apStatus($L) === 'confirmed' && $ledger($HA) === 2
        && Database::exists("SELECT 1 FROM audit_logs WHERE action = 'agentpro.deposit_confirmed' AND entity_id = :a AND new_value LIKE :v", ['a' => (string) $HA, 'v' => '%not_same_as_deposits%' . $A1 . '%']));
    $uS = $utr('5');
    $A2 = AgentDeposits::create($HA, ['amount' => '300', 'utr' => $uS], null, $HA);
    $L2 = (int) Database::insert('ap_deposit_requests', ['admin_id' => $HA, 'amount' => 300, 'purpose' => 'handover', 'method' => 'upi', 'utr' => $uS]);
    hit($MGR, 'admin/team.php', ['tab' => 'money'], ['action' => 'confirm_dep', 'dep' => (string) $L2, 'not_same' => '1']);
    check('H an older request whose UTR is on a deposit never confirms, even with the tick', $A2 > 0 && $apStatus($L2) === 'open' && $ledger($HA) === 2);
    hit($MGR, 'admin/team.php', ['tab' => 'money'], ['action' => 'decline_dep', 'dep' => (string) $L2, 'note' => 'same as AGD-' . $A2]);
    check('H ...it is declined instead', $apStatus($L2) === 'declined');
    setKeep('ap_deposit_legacy_on', '1', 'bool');
    $L3 = (int) Database::insert('ap_deposit_requests', ['admin_id' => $HA, 'amount' => 400, 'purpose' => 'handover', 'method' => 'cash', 'utr' => null]);
    $A3 = AgentDeposits::create($HA, ['amount' => '400', 'utr' => $utr('4')], null, $HA);
    $t = wa($PH['mgr'], 'jama ok ' . $L3);
    $t2 = wa($PH['mgr'], 'CONFIRM');
    check('H switch on: WhatsApp "jama ok <#>" on an older request with a deposit of the same money goes to the Team page, nothing written',
        str_contains($t, 'AGD-' . $A3) && str_contains($t, 'team.php') && $apStatus($L3) === 'open' && $ledger($HA) === 2, $t . ' | ' . $t2);
    setKeep('ap_deposit_legacy_on', '0', 'bool');

    /* ================= I ================= */
    echo "\n-- I switch on: a manager never confirms their own WhatsApp \"I paid\"\n";
    setKeep('ap_deposit_legacy_on', '1', 'bool');
    $uI = $utr('5');
    $t0 = wa($PH['mgr'], 'jama 300 UTR ' . $uI);
    $t1 = wa($PH['mgr'], 'ho');
    $Lm = (int) Database::scalar('SELECT id FROM ap_deposit_requests WHERE admin_id = :a AND utr = :u', ['a' => $MGR, 'u' => $uI], 0);
    check('I (old path) a manager\'s own "jama 300 UTR …" + ho is filed on their own account', $Lm > 0, $t0 . ' | ' . $t1);
    $t = wa($PH['mgr'], 'jama ok ' . $Lm);
    $t2 = wa($PH['mgr'], 'ho');
    $t3 = wa($PH['mgr'], 'CONFIRM');
    check('I ..."jama ok <own>" is refused at the preview; "ho" / CONFIRM after it write nothing',
        str_contains($t, '⚠️') && $apStatus($Lm) === 'open' && $ledger($MGR) === 0, $t . ' | ' . $t2 . ' | ' . $t3);
    $uI2 = $utr('5');
    wa($PH['mgr'], 'jama 50000 UTR ' . $uI2);
    wa($PH['mgr'], 'ho');
    $Ls = (int) Database::scalar('SELECT id FROM ap_deposit_requests WHERE admin_id = :a AND utr = :u', ['a' => $MGR, 'u' => $uI2], 0);
    $t = wa($PH['mgr'], 'jama ok ' . $Ls);
    wa($PH['mgr'], 'ho');
    check('I ...nor their own ₹50,000 "security deposit" (no deposit credited to themself)',
        $Ls > 0 && (string) Database::scalar('SELECT purpose FROM ap_deposit_requests WHERE id = :i', ['i' => $Ls], '') === 'security'
        && $apStatus($Ls) === 'open' && str_contains($t, '⚠️'), $t);
    setKeep('ap_deposit_legacy_on', '0', 'bool');

    /* ================= J ================= */
    echo "\n-- J the member hears every decision, once\n";
    $j1 = AgentDeposits::create($AG, ['amount' => '120', 'utr' => $utr('4')], null, $AG);
    $j2 = AgentDeposits::create($AG, ['amount' => '130', 'utr' => $utr('4')], null, $AG);
    $m0 = $mlTo($PH['ag']);
    $pc = hit($SUP, 'admin/agent-deposits.php', [], ['act' => 'confirm', 'id' => (string) $j1, 'bank_checked' => '1']);
    $m1 = $mlTo($PH['ag']);
    $b1 = $mlLast($PH['ag']);
    check('J page Confirm: ONE WhatsApp to the member ("received", AGD-<id>); the flash says whether it went',
        ($pc['flash'][0] ?? '') === 'ok' && $m1 === $m0 + 1 && str_contains($b1, 'AGD-' . $j1) && str_contains($b1, 'received')
        && str_contains((string) ($pc['flash'][1] ?? ''), 'WhatsApp'), json_encode([$pc['flash'], $m0, $m1, $b1]));
    $pr = hit($SUP, 'admin/agent-deposits.php', [], ['act' => 'reject', 'id' => (string) $j2, 'reason' => 'not in the bank statement']);
    $m2 = $mlTo($PH['ag']);
    $b2 = $mlLast($PH['ag']);
    check('J page Reject: ONE WhatsApp with the reason', ($pr['flash'][0] ?? '') === 'ok' && $m2 === $m1 + 1 && str_contains($b2, 'AGD-' . $j2)
        && str_contains($b2, 'not in the bank statement'), json_encode([$pr['flash'], $b2]));
    $j3 = AgentDeposits::create($AG, ['amount' => '110', 'utr' => $utr('4')], null, $AG);
    wa($PH['mgr'], 'jama ok AGD-' . $j3);
    $m3 = $mlTo($PH['ag']);
    $t = wa($PH['mgr'], 'CONFIRM');
    check('J WhatsApp CONFIRM: the member is told once (not twice)', $status($j3) === 'confirmed' && $mlTo($PH['ag']) === $m3 + 1, $t);

    /* ================= K ================= */
    echo "\n-- K every report rings the office on WhatsApp\n";
    setKeep('whatsapp_notify_admin', '1', 'bool');
    setKeep('admin_whatsapp', '917000000499');
    $k0 = $mlTo('7000000499');
    $uK = $utr('4');
    wa($PH['ag'], 'jama 140 UTR ' . $uK);
    $k1 = $mlTo('7000000499');
    wa($PH['ag'], 'ho');
    $k2 = $mlTo('7000000499');
    $kb = $mlLast('7000000499');
    $kd = (int) Database::scalar('SELECT id FROM agent_deposits WHERE utr = :u', ['u' => $uK], 0);
    check('K WhatsApp "jama … UTR" + ho: ONE office alert, on the "ho" (not the preview), naming AGD-<id> and the page',
        $kd > 0 && $k1 === $k0 && $k2 === $k0 + 1 && str_contains($kb, 'AGD-' . $kd) && str_contains($kb, $uK) && str_contains($kb, 'agent-deposits.php'), $kb);
    $rk = hit($CT, 'api/agentpro.php', ['a' => 'deposit'], ['amount' => '150', 'utr' => $utr('4')]);
    check('K /me/ "Pay company": ONE office alert', ($rk['json']['ok'] ?? false) === true && $mlTo('7000000499') === $k2 + 1, mb_substr($rk['body'], 0, 200));
    AgentDeposits::create($ST, ['amount' => '160', 'utr' => $utr('4')], null, $ST);
    check('K the agent card (AgentDeposits::create) rings the office too', $mlTo('7000000499') === $k2 + 2);
    setKeep('whatsapp_notify_admin', '0', 'bool');

    /* ================= L ================= */
    echo "\n-- L a Nepal member on WhatsApp pays and reports in रू\n";
    $NP = $mk('agent', 'Bank2 Test Agent Nepal', $PH['np']);
    AgentWallet::saveProfile($NP, ['country_code' => '977']);
    AgentWallet::record($NP, 'cash_due', 2400, ['note' => 'bank2 test cash', 'by' => $SUP]);
    try { AgentPro::ensureMember($NP, 'agent'); } catch (Throwable $e) {}
    $cNP = AgentDeposits::countryFor($NP);
    check('L setup: a +977 agent with no desk reports in NPR', $cNP['currency'] === 'NPR' && $cNP['rate'] > 0);
    $r = ApWa::reply('+' . $PH['np'], 'jama', 'text');
    $t = (string) ($r['text'] ?? '');
    $upiId = Settings::getString('upi_id', '');
    check('L "jama" (no UTR): रू (≈ cash × rate), the AGT reference for the remarks - never the India UPI line or its ₹ QR card',
        str_contains($t, AgentDeposits::money('NPR', round(2400 * $cNP['rate']))) && str_contains($t, AgentDeposits::refFor($NP))
        && ($upiId === '' || !str_contains($t, $upiId)) && !str_contains((string) ($r['media'] ?? ''), 'agentpro-card.php'), $t . ' | ' . (string) ($r['media'] ?? ''));
    $uN = '5' . str_pad((string) random_int(0, 99999999999), 11, '0', STR_PAD_LEFT);
    $t = wa($PH['np'], 'jama ₹2400 UTR ' . $uN);
    $t2 = wa($PH['np'], 'ho');
    check('L "jama ₹2400 UTR …" is refused (their reports are in रू), and a "ho" after it files nothing',
        str_contains($t, '⚠️') && str_contains($t, 'रू') && $agdRows($NP) === 0, $t . ' | ' . $t2);
    $t = wa($PH['np'], 'jama 2400 UTR ' . $uN);
    $inrOf = inr(round(2400 / $cNP['rate'], 2));
    check('L "jama 2400 UTR …": the preview shows both monies (रू 2,400 = ' . $inrOf . ')', str_contains($t, 'रू 2,400') && str_contains($t, $inrOf), $t);
    wa($PH['np'], 'ho');
    $rowN = Database::fetch('SELECT * FROM agent_deposits WHERE agent_admin_id = :a', ['a' => $NP]) ?? [];
    check('L "ho" files रू 2,400 (amount_inr = 2400 / rate)', ($rowN['currency'] ?? '') === 'NPR' && abs((float) ($rowN['amount'] ?? 0) - 2400) < 0.01
        && abs((float) ($rowN['amount_inr'] ?? 0) - round(2400 / $cNP['rate'], 2)) < 0.01, json_encode($rowN));
    $t = wa($PH['ag'], 'jama रू 500 UTR ' . $utr('4'));
    check('L an India member writing "रू" is refused too (nothing filed)', str_contains($t, '⚠️') && str_contains($t, '₹'), $t);
    $wN = hit($NP, 'api/agentpro.php', ['a' => 'wallet']);
    check('L /me/ wallet: payIn carries the रू figure to prefill (oweLocal = cash × rate) and the rate',
        ($wN['json']['data']['payIn']['currency'] ?? '') === 'NPR' && abs((float) ($wN['json']['data']['payIn']['oweLocal'] ?? 0) - round(2400 * $cNP['rate'])) < 0.01
        && (float) ($wN['json']['data']['payIn']['rate'] ?? 0) > 0, mb_substr($wN['body'], 0, 300));

    /* ================= M ================= */
    echo "\n-- M \"jama ok|no\" goes by the prefix typed\n";
    $Lr = (int) Database::insert('ap_deposit_requests', ['admin_id' => $CT, 'amount' => 111, 'purpose' => 'handover', 'method' => 'cash']);
    $t = wa($PH['mgr'], 'jama ok ' . $Lr);
    check('M merged: "jama ok <n>" with an older request #n still open -> the Team page, nothing pending', str_contains($t, '#' . $Lr) && str_contains($t, 'team.php'), $t);
    $t = wa($PH['mgr'], 'jama no #' . $Lr . ' bank ma nahi aayo');
    wa($PH['mgr'], 'CONFIRM');
    check('M ..."jama no #<n> why" too (the wa-desk-sim case); a CONFIRM after it writes nothing',
        str_contains($t, '#' . $Lr) && str_contains($t, 'team.php') && !str_contains($t, '#AGD-') && $apStatus($Lr) === 'open', $t);
    $t = wa($PH['mgr'], 'deposits');
    check('M merged "deposits": the one queue, plus a line that older requests are still open on the Team page',
        str_contains($t, 'AGD-') && str_contains($t, 'team.php?tab=money') && count(AgentPro::openDeposits(null)) > 0, $t);
    $P = $proofDep > 0 ? $proofDep : (int) Database::scalar("SELECT id FROM agent_deposits WHERE agent_admin_id = :a AND status = 'pending' ORDER BY id LIMIT 1", ['a' => $CT], 0);
    if ($P > 0 && !Database::exists("SELECT 1 FROM ap_deposit_requests WHERE id = :i AND status = 'open'", ['i' => $P])) {
        $t = wa($PH['mgr'], 'jama ok #' . $P);
        check('M "jama ok #<n>" (an older list\'s number) is never read as AGD-<n>: refused, with the AGD hint', str_contains($t, 'AGD-' . $P) && !str_contains($t, 'CONFIRM*'), $t);
    }
    setKeep('ap_deposit_legacy_on', '1', 'bool');
    $t = wa($PH['mgr'], 'jama ok AGD-' . $P);
    check('M switch on: "jama ok AGD-<n>" previews the agent deposit AGD-<n> (typed CONFIRM), never request #n',
        str_contains($t, 'AGD-' . $P) && str_contains($t, 'CONFIRM') && (str_contains($t, 'बैंकमा हेरेँ') || str_contains($t, 'बैंक में देखा') || str_contains($t, 'checked the bank')), $t);
    wa($PH['mgr'], 'no');
    setKeep('ap_deposit_legacy_on', '0', 'bool');
    $t = wa($PH['mgr'], 'jama ok AGD-' . $wd);
    check('M a decided deposit reads "AGD-<n>", never "#AGD-<n>"', str_contains($t, 'AGD-' . $wd) && !str_contains($t, '#AGD-'), $t);

    /* ================= N / O / P ================= */
    echo "\n-- N / O / P pages and the /me/ sheet\n";
    $pgN = hit($SUP, 'admin/agent-deposits.php');
    check('N agent-deposits.php: a counter\'s card links its Team money history, never agent-statement.php?agent=<counter>',
        str_contains($pgN['body'], 'team.php?tab=money&amp;m=' . $CT . '#hist') && !str_contains($pgN['body'], 'agent-statement.php?agent=' . $CT . '"')
        && str_contains($pgN['body'], 'agent-statement.php?agent=' . $AG . '"'));   // an agent's card (AGD from K) keeps its statement
    $st = hit($SUP, 'admin/agent-statement.php', ['agent' => (string) $CT]);
    check('N agent-statement.php?agent=<a counter> says it is not an agent account (no other agent\'s statement)',
        $st['code'] === 200 && str_contains($st['body'], 'is not an agent account') && noWarn($st['body']), mb_substr(strip_tags($st['body']), 0, 300));
    $tp2 = hit($SUP, 'admin/team.php', ['tab' => 'money']);
    check('O team.php one-queue row: the line wraps, the seen-in-bank / screenshot sit on their own line (360px)',
        str_contains($tp2['body'], 'class="tp-agd-x"') && str_contains($tp2['body'], 'white-space:normal') && noWarn($tp2['body']));
    $js = str_replace("\r\n", "\n", (string) file_get_contents($ROOT . '/assets/agentpro/me.js'));
    check('P me.js: the merged sheet speaks the page language (t(), en / ne / hi words, no bi()) and prefills from oweLocal',
        !str_contains($js, 'function bi(') && preg_match_all('/\bpmLead:/', $js) === 3 && str_contains($js, 'pi.oweLocal') && str_contains($js, "t('pmSend')"));
} catch (Throwable $e) {
    check('no exception', false, $e->getMessage() . ' @ ' . $e->getFile() . ':' . $e->getLine());
} finally {
    bank2_cleanup();
}

echo "\n  $pass passed, $fail failed\n";
exit($fail === 0 ? 0 : 1);
