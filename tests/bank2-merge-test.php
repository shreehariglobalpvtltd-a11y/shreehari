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
$PH = ['ag' => '7000000401', 'ct' => '7000000402', 'mgr' => '7000000403', 'st' => '7000000404'];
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
    global $keep, $admins, $PH, $noteMax, $proofs;
    try { Database::run("DELETE FROM notifications WHERE id > :m AND audience = 'admin' AND link = '/admin/agent-deposits.php'", ['m' => $noteMax]); } catch (Throwable $e) {}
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
} catch (Throwable $e) {
    check('no exception', false, $e->getMessage() . ' @ ' . $e->getFile() . ':' . $e->getLine());
} finally {
    bank2_cleanup();
}

echo "\n  $pass passed, $fail failed\n";
exit($fail === 0 ? 0 : 1);
