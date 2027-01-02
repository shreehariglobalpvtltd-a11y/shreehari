<?php
/**
 * =====================================================================
 *  fp1-fonepay-crew-test.php — Fonepay Gmail alerts auto-accepted by the
 *  customer's own RRN / the PNR in the remark, and the ground-staff (crew)
 *  live chalani link (1 Dec 2026, fp1).
 *
 *  Owner: "yei gmail ma aunx payment notification nepali account ma ayko
 *  paisa ko, tyo watcher auto accept system chalos; chalani ma daily payment
 *  cash online update bhairakhos; permanent ticket ground staff lai whatsapp
 *  live link chalani ko - kati xa, name, number, pura details, kati jana aaja;
 *  change nahos".
 *
 *   P  BankMail::parse of the real Fonepay alert ("Received Rs.6000.0 from N/A for RRN
 *      12394165"): amount, the RRN as the one txn id, credit, To: list, To:/From: counts,
 *      dkim_to (the PASSING fonepay.com signature lists "to", no l=, tied by selector + b=);
 *      no "to" in h=, l=, a selector / b= that ties to no signature, a tag twice, DKIM fail,
 *      two To: headers -> not proved
 *   B  BankMailAccounts: a fonepay.com box on the NEPAL tab is ready with no account digits
 *      (isToBox) - never on the India tab; a Global IME box still needs digits; mailbox()
 *      folds Gmail dots / +tag / googlemail
 *   T  toBoxWhy reasons; refSame / refKey / isSystemRef matrix; OpsHub::dialPhone matrix
 *   E  end to end on shari_test (a Fonepay box, real bookings, BankMail::handle):
 *      claim first + an alert 10 min old -> PAID (match_kind ref, GIME- proof verified,
 *      chalani "Gmail Auto"); a FRESH alert waits (no bell) and the cron's releaseWaiting pays
 *      it after 10 min; a counter QR sale of the same NPR around the money -> a person, also
 *      when the clerk records it during the wait; auto switch off -> a 'ref' suggestion whose
 *      page view shows "To:" ✓ and can confirm; alert first (amount-only suggestion / several
 *      bookings 'open') -> the claim re-checks it; an amount-only guess for A is taken over by
 *      B's exact claim; money BEFORE the booking, To: another address, h= without to, an
 *      unclear alert, a wrong amount -> a person and NEVER re-opened by a later claim; two
 *      claims on one RRN -> a person, and after one is approved by hand the other is refused
 *      (any spelling); an agent's confirmed deposit is never a ticket's; a credit being
 *      checked is never reset; "Link to PNR" leaves the alert's own PNR alone; the PNR in
 *      the remark pays by the PNR rule, a booking 20 days older / made after the money does not;
 *      pay_bankmail_claim_ref_on = 0 -> amount-only as before
 *   C  chalani-live.php?c=<crew key>: "Ground Staff Chalani", full phone tap-to-call +
 *      WhatsApp (no country saved: bare number + both codes), every name, the day total and
 *      the money strip, days -2 .. +3 with a notice for a refused date, its own rate bucket;
 *      ?k= public copy still masked, no money; wrong c (even beside a right k) -> 404; crew
 *      switched off -> 404; New link -> old 404
 *   A  admin/bus-control.php Share link: the crew card for the office (with the opens line),
 *      never for an agent - also with the agents' link tab open - and an agent's POST is
 *      refused; admin/payment-center.php: the Fonepay quick-add form, its POST makes a ready
 *      box, never overwrites a box with other rules, never on the India tab;
 *      admin/settings.php: link keys are not drawn and a stale Save cannot bring one back
 *
 *    php -c .claude/php-dev.ini tests/fp1-fonepay-crew-test.php
 *  Creates its own bookings (phone 9000019101), boxes (…@fp1test.example), one agent deposit
 *  (note "ZZTEST fp1") and removes them, their credits, logs, bells, audit rows, rate-limit
 *  rows and the settings it touched - also after a killed run (sidecar file in the temp dir).
 * =====================================================================
 */
declare(strict_types=1);
if (PHP_SAPI !== 'cli') { http_response_code(403); exit('CLI only.'); }

$ROOT = dirname(__DIR__);
const FP1_PHONE = '9000019101';
const FP1_DOM   = 'fp1test.example';
const FP1_IP    = '203.0.113.91';
const FP1_NOTE  = 'ZZTEST fp1';

/* ---------- child: one page (chalani-live.php bootstraps itself; an admin page gets a signed-in admin) ---------- */
if (($argv[1] ?? '') === '--page') {
    $cfg = json_decode((string) base64_decode((string) ($argv[2] ?? '')), true) ?: [];
    $script = (string) ($cfg['script'] ?? '/chalani-live.php');
    $_SERVER['HTTP_HOST'] = 'localhost';
    $_SERVER['REMOTE_ADDR'] = FP1_IP;
    $_SERVER['REQUEST_METHOD'] = 'GET';
    $_SERVER['SCRIPT_NAME'] = $script;
    $_SERVER['REQUEST_URI'] = $script;
    $_GET = (array) ($cfg['get'] ?? []);
    register_shutdown_function(static function (): void { echo "\n<!--HTTP:" . http_response_code() . "-->\n"; });
    if ((int) ($cfg['admin'] ?? 0) > 0) {
        define('SHG_APP', true);
        require_once $ROOT . '/includes/bootstrap.php';
        $a = Database::fetch('SELECT * FROM admins WHERE id = :i', ['i' => (int) $cfg['admin']]);
        if ($a === null) { exit(2); }
        $_SESSION[ADMIN_SESSION_KEY] = ['id' => (int) $a['id'], 'username' => (string) $a['username'], 'full_name' => (string) ($a['full_name'] ?? ''),
            'role' => (string) $a['role'], 'permissions' => jsonColumn($a['permissions'] ?? null), 'last_seen' => time()];
        if (isset($cfg['post']) && is_array($cfg['post'])) {
            $_SERVER['REQUEST_METHOD'] = 'POST';
            $_POST = $cfg['post'] + [CSRF_TOKEN_NAME => Security::csrfToken()];
        }
    }
    require $ROOT . $script;
    exit(0);
}

define('SHG_APP', true);
require_once $ROOT . '/includes/bootstrap.php';
if (!defined('DB_NAME') || DB_NAME !== 'shari_test') { echo "  SKIP  not shari_test\n"; exit(0); }
require_once INCLUDE_PATH . '/fare.php';
require_once INCLUDE_PATH . '/seats.php';
require_once INCLUDE_PATH . '/booking.php';
require_once INCLUDE_PATH . '/bankmail.php';
require_once INCLUDE_PATH . '/opshub.php';
if (is_file(INCLUDE_PATH . '/agentdeposits.php')) { require_once INCLUDE_PATH . '/agentdeposits.php'; }

$pass = 0; $fail = 0;
function check(string $l, bool $ok, string $extra = ''): void {
    global $pass, $fail;
    if ($ok) { $pass++; echo "  PASS  $l\n"; } else { $fail++; echo "  FAIL  $l" . ($extra !== '' ? ' — ' . mb_substr($extra, 0, 900) : '') . "\n"; }
}
function skip(string $l, string $why): void { echo "  SKIP  $l — $why\n"; }

/* ---------- what this run changes, written to a sidecar BEFORE it changes: a killed run is undone by the next one ---------- */
define('FP1_KEEP_FILE', rtrim(sys_get_temp_dir(), '\\/') . DIRECTORY_SEPARATOR . 'shg_fp1_crew_keep.json');
$keep = [];
$rrns = [];
$bellFloor  = (int) Database::scalar('SELECT COALESCE(MAX(id), 0) FROM notifications', [], 0);
$auditFloor = (int) Database::scalar('SELECT COALESCE(MAX(id), 0) FROM audit_logs', [], 0);
function saveKeep(): void {
    global $keep, $rrns, $bellFloor, $auditFloor;
    @file_put_contents(FP1_KEEP_FILE . '.tmp', (string) json_encode(['keep' => $keep, 'rrns' => $rrns, 'bell' => $bellFloor, 'audit' => $auditFloor, 'pid' => getmypid()]));
    @rename(FP1_KEEP_FILE . '.tmp', FP1_KEEP_FILE);
}
/** Remember a setting's row as it is NOW (once), before this suite touches it. */
function keepRow(string $k): void {
    global $keep;
    if (array_key_exists($k, $keep)) { return; }
    $keep[$k] = Database::fetch('SELECT * FROM settings WHERE skey = :k', ['k' => $k]);
    saveKeep();
}
function setKeep(string $k, string $v, string $t = 'string', string $g = 'payments'): void {
    keepRow($k);
    Settings::set($k, $v, $t, $g, false);
    Settings::flush();
}
function unsetKeep(string $k): void {
    keepRow($k);
    Database::delete('settings', 'skey = :k', ['k' => $k]);
    Settings::flush();
}
function cleanup(): void {
    global $keep, $rrns, $bellFloor, $auditFloor;
    $creditAudit = static function (array $credits): void {
        foreach ($credits as $c) {
            try { Database::run("DELETE FROM audit_logs WHERE entity_type = 'bank_credit' AND entity_id = :i", ['i' => (string) $c['id']]); } catch (Throwable $e) {}
        }
    };
    foreach (Database::fetchAll('SELECT id, pnr FROM bookings WHERE contact_phone = :p', ['p' => FP1_PHONE]) as $r) {
        foreach (glob(TICKET_PATH . '/ticket_' . $r['pnr'] . '*') ?: [] as $f) { @unlink($f); }
        /* seats first, the app's own way: schedule counts and the shared-cabin gender locks go back */
        try { Database::transaction(static fn(): int => Seats::releaseBooking((int) $r['id'])); } catch (Throwable $e) {}
        try { $creditAudit(Database::fetchAll('SELECT id FROM bank_credits WHERE booking_id = :b', ['b' => (int) $r['id']])); } catch (Throwable $e) {}
        foreach (['booking_collections', 'agent_ledger', 'pay_events', 'payment_reviews', 'notifications', 'payment_screenshots', 'payment_shares', 'payments'] as $t) {
            try { Database::run("DELETE FROM $t WHERE booking_id = :b", ['b' => (int) $r['id']]); } catch (Throwable $e) {}
        }
        try { Database::run('DELETE FROM bank_credits WHERE booking_id = :b', ['b' => (int) $r['id']]); } catch (Throwable $e) {}
        try { Database::run('DELETE FROM audit_logs WHERE entity_id = :p', ['p' => $r['pnr']]); } catch (Throwable $e) {}
        try { Database::run('DELETE FROM booking_seats WHERE booking_id = :b', ['b' => (int) $r['id']]); } catch (Throwable $e) {}
        try { Database::run('DELETE FROM booking_passengers WHERE booking_id = :b', ['b' => (int) $r['id']]); } catch (Throwable $e) {}
        try { Database::run('DELETE FROM booking_legs WHERE booking_id = :b', ['b' => (int) $r['id']]); } catch (Throwable $e) {}
        try { Database::delete('bookings', 'id = :i', ['i' => (int) $r['id']]); } catch (Throwable $e) {}
    }
    foreach (Database::fetchAll('SELECT id FROM bank_mail_accounts WHERE email LIKE :d', ['d' => '%@' . FP1_DOM]) as $a) {
        $aid = (int) $a['id'];
        try { $creditAudit(Database::fetchAll('SELECT id FROM bank_credits WHERE mail_account_id = :a', ['a' => $aid])); } catch (Throwable $e) {}
        try { Database::run('DELETE FROM bank_credits WHERE mail_account_id = :a', ['a' => $aid]); } catch (Throwable $e) {}
        try { Database::run('DELETE FROM bank_mail_log WHERE account_id = :a', ['a' => $aid]); } catch (Throwable $e) {}
        try { Database::run('DELETE FROM bank_mail_accounts WHERE id = :a', ['a' => $aid]); } catch (Throwable $e) {}
        try { Database::run("DELETE FROM audit_logs WHERE entity_type = 'bank_mail_account' AND entity_id = :i", ['i' => (string) $aid]); } catch (Throwable $e) {}
    }
    foreach ($rrns as $t) {
        try { $creditAudit(Database::fetchAll('SELECT id FROM bank_credits WHERE txn_id = :t', ['t' => $t])); } catch (Throwable $e) {}
        try { Database::run('DELETE FROM bank_credits WHERE txn_id = :t', ['t' => $t]); } catch (Throwable $e) {}
        /* this run's own "needs a person" bells that carry no booking (the body ends "(txn …<last 6>, Gmail).") */
        try { Database::run("DELETE FROM notifications WHERE id > :f AND booking_id IS NULL AND title LIKE 'Bank credit needs a person%' AND body LIKE :b",
            ['f' => $bellFloor, 'b' => '%(txn …' . substr($t, -6) . ', %']); } catch (Throwable $e) {}
    }
    try { Database::run('DELETE FROM agent_deposits WHERE note = :n', ['n' => FP1_NOTE]); } catch (Throwable $e) {}
    /* only this suite writes chalani.crew* audit rows */
    try { Database::run("DELETE FROM audit_logs WHERE id > :f AND action LIKE 'chalani.crew%' AND entity_type = 'settings'", ['f' => $auditFloor]); } catch (Throwable $e) {}
    try { Database::run('DELETE FROM rate_limits WHERE identifier = :i', ['i' => FP1_IP]); } catch (Throwable $e) {}
    foreach ($keep as $k => $row) {
        Database::delete('settings', 'skey = :k', ['k' => $k]);
        if ($row !== null) { try { Database::insert('settings', $row); } catch (Throwable $e) {} }
    }
    $keep = [];
    Settings::flush();
    @unlink(FP1_KEEP_FILE);
}
/* a killed earlier run (Ctrl+C / taskkill never reaches the shutdown function on Windows): undo it first */
if (is_file(FP1_KEEP_FILE)) {
    $st = json_decode((string) file_get_contents(FP1_KEEP_FILE), true);
    /* ...unless that run is still ALIVE (two fp1 runs at once would wipe each other's rows) */
    $otherPid = is_array($st) ? (int) ($st['pid'] ?? 0) : 0;
    if ($otherPid > 0 && $otherPid !== getmypid()) {
        $alive = PHP_OS_FAMILY === 'Windows'
            ? preg_match('/\b' . $otherPid . '\b/', (string) shell_exec('tasklist /FI "PID eq ' . $otherPid . '" /NH 2>NUL')) === 1
            : is_dir('/proc/' . $otherPid);
        if ($alive) {
            echo "  SKIP  another fp1 run is in progress (pid $otherPid) - not starting a second one on the shared database\n";
            exit(0);
        }
    }
    if (is_array($st)) {
        $keep = (array) ($st['keep'] ?? []);
        $rrns = array_values(array_map('strval', (array) ($st['rrns'] ?? [])));
        $bellFloor  = min($bellFloor, (int) ($st['bell'] ?? $bellFloor));
        $auditFloor = min($auditFloor, (int) ($st['audit'] ?? $auditFloor));
    }
    cleanup();
    $rrns = [];
    echo "  NOTE  an earlier killed run was undone first\n";
}
register_shutdown_function('cleanup');
if (function_exists('sapi_windows_set_ctrl_handler')) {
    sapi_windows_set_ctrl_handler(static function (int $ev): void { exit(130); });   // Ctrl+C -> the shutdown function runs
} elseif (function_exists('pcntl_async_signals') && function_exists('pcntl_signal')) {
    pcntl_async_signals(true);
    pcntl_signal(SIGINT, static function (): void { exit(130); });
    pcntl_signal(SIGTERM, static function (): void { exit(143); });
}

/* ext-sodium for the child pages that seal an app password (php-dev.ini does not load it) */
$iniFile = php_ini_loaded_file();
$sodiumDll = rtrim((string) ini_get('extension_dir'), '\\/') . DIRECTORY_SEPARATOR . (PHP_OS_FAMILY === 'Windows' ? 'php_sodium.dll' : 'sodium.so');
$probe = (string) shell_exec(escapeshellarg(PHP_BINARY) . ($iniFile ? ' -c ' . escapeshellarg($iniFile) : '') . ' -r ' . escapeshellarg('echo extension_loaded("sodium") ? 1 : 0;') . ' 2>&1');
$sodiumArgs = trim($probe) === '1' ? [] : (is_file($sodiumDll) ? ['-d', 'extension=sodium'] : null);   // null = no sodium at all

function child(array $cfg, array $phpArgs = []): array
{
    global $ROOT, $iniFile;
    $cmd = [PHP_BINARY];
    if ($iniFile) { $cmd[] = '-c'; $cmd[] = $iniFile; }
    foreach ($phpArgs as $a) { $cmd[] = $a; }
    array_push($cmd, __FILE__, '--page', base64_encode((string) json_encode($cfg)));
    $p = proc_open($cmd, [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes, $ROOT);
    if (!is_resource($p)) { return ['', 0, '']; }
    $out = (string) stream_get_contents($pipes[1]);
    $err = (string) stream_get_contents($pipes[2]);
    fclose($pipes[1]); fclose($pipes[2]);
    proc_close($p);
    /* http_response_code() is false (prints nothing) in the CLI when no page set one: that is a plain 200 */
    $code = preg_match('/<!--HTTP:(\d*)-->\s*$/', $out, $m) === 1 ? ($m[1] === '' ? 200 : (int) $m[1]) : 0;
    return [$out, $code, $err];
}

echo "\n=== fp1: Fonepay Gmail alerts + ground-staff chalani link ===\n";
foreach (['whatsapp_notify_customer' => '0', 'whatsapp_notify_admin' => '0', 'email_enabled' => '0'] as $k => $v) { setKeep($k, $v, 'bool'); }
setKeep('npr_per_inr', '1.6', 'float');
unsetKeep('pay_bankmail_claim_ref_on');      // the code default: ON
foreach (['pay_bankmail_autoconfirm_on', 'bankmail_on', 'chalani_public_key', 'chalani_public_on', 'chalani_crew_key', 'chalani_crew_on',
          'chalani_money_strip_on', 'chalani_link_agent_block_on', 'pay_qr_legacy_imported'] as $k) {
    keepRow($k);
}

if (!BankMailAccounts::ready() || !BankMailAccounts::logReady() || !PayCredits::ready() || !PayCredits::mailCols() || !PayCredits::accountCol()) {
    check('migrations mp1-pay-credits + mp2-bank-gmail applied', false);
    exit(1);
}
$tag = strtolower(substr(bin2hex(random_bytes(3)), 0, 5));
$BOX = 'fp1box' . $tag . '@' . FP1_DOM;
$newRrn = static function () use (&$rrns): string {
    for ($k = 0; $k < 40; $k++) {
        $r = (string) random_int(10000000, 99999999);
        if (!Database::exists('SELECT 1 FROM bank_credits WHERE txn_id = :t', ['t' => $r]) && !Database::exists('SELECT 1 FROM payments WHERE utr_number LIKE :t', ['t' => '%' . $r . '%'])) {
            $rrns[] = $r;
            saveKeep();
            return $r;
        }
    }
    throw new RuntimeException('no free RRN');
};
$ago = static fn(int $min): string => date('D, d M Y H:i:s O', time() - $min * 60);
/* the real Fonepay alert (Gmail, 26 Nov 2026) with the headers Gmail stores */
$fpMail = static function (array $o) use (&$BOX): string {
    $to   = $o['to'] ?? $BOX;
    $sel  = $o['sel'] ?? 'fp1';
    $bpre = $o['bpre'] ?? 'AbCdEfGh';
    $h    = $o['h'] ?? 'from:to:subject:date:message-id';
    $auth = $o['auth'] ?? "mx.google.com; dkim=pass header.i=@fonepay.com header.s=$sel header.b=$bpre; spf=pass (google.com: domain of noreply@fonepay.com designates 1.2.3.4 as permitted sender) smtp.mailfrom=noreply@fonepay.com; dmarc=pass (p=NONE sp=NONE dis=NONE) header.from=fonepay.com";
    $sig  = $o['sig'] ?? ("v=1; a=rsa-sha256; c=relaxed/relaxed; d=fonepay.com; s=fp1;\r\n\th=$h; bh=47DEQpj8HBSa+/TImW+5JCeuQeRkm5NMpJWZG3hSuFU=;\r\n\tb=AbCdEfGh" . "IjKlMnOp\r\n\t QrStUvWxYz0123456789+/ab==" . ($o['sigExtra'] ?? ''));
    $date = $o['date'] ?? date('D, d M Y H:i:s O');
    $hdr = "Delivered-To: $to\r\n" . ($auth !== '' ? "Authentication-Results: $auth\r\n" : '') . ($sig !== '' ? "DKIM-Signature: $sig\r\n" : '')
        . ($o['sig2'] ?? '')
        . "From: noreply@fonepay.com\r\n" . ($o['extraHeaders'] ?? '') . "To: $to\r\nSubject: PAYMENT\r\nDate: $date\r\n"
        . 'Message-ID: <' . ($o['mid'] ?? bin2hex(random_bytes(8))) . ">\r\nMIME-Version: 1.0\r\nContent-Type: text/html; charset=utf-8\r\n\r\n";
    $body = '<!DOCTYPE html><html><head><meta charset="utf-8"><title>$title</title></head><body><table><tr><td>'
        . '<img src="https://dev-presigned.fonepay.com/f1-fonepay-pub/others/Capture.PNG" alt=" FonePay"></td></tr><tr><td>'
        . '<p style="color:#212121;font-size:14px">Received Rs.' . $o['amt'] . ' from ' . ($o['payer'] ?? 'N/A') . ' for RRN ' . $o['rrn'] . ', ' . ($o['rem'] ?? 'My') . '. Download: onelink.to/s4a5mj Watch: https://bit.ly/BizAppTutorial   </div>'
        . '</td></tr><tr><td><p style="color:#999999">Thank you.</p></td></tr><tr><td><p>&#169; <span id="date"></span> Thank you for using Fonepay</p></td></tr></table></body></html>';
    return $hdr . $body . "\r\n";
};
$opts = ['dkim_domain' => 'fonepay.com', 'authserv' => 'mx.google.com', 'amount_regex' => '', 'txn_regex' => '', 'account_regex' => '', 'currency' => 'NPR'];

/* ================================================================== */
echo "\n-- P parse the Fonepay alert\n";
$p = BankMail::parse($fpMail(['amt' => '6000.0', 'rrn' => '12394165']), $opts);
check('P the real wording: NPR 6000.00, RRN 12394165 the one txn id, a credit, no account, no PNR, no hold',
    abs((float) $p['amount'] - 6000.0) < 0.001 && $p['txn_id'] === '12394165' && $p['is_credit'] && !$p['is_debit'] && $p['account'] === '' && $p['pnr'] === '' && $p['hold'] === '',
    json_encode(array_intersect_key($p, array_flip(['amount', 'amounts', 'txn_id', 'txns', 'is_credit', 'account', 'pnr', 'hold'])), JSON_UNESCAPED_UNICODE));
check('P DKIM pass for fonepay.com; one To: (the box), one From:; the passing signature covers To:',
    $p['dkim_ok'] === true && $p['to'] === [$BOX] && $p['to_n'] === 1 && $p['from_n'] === 1 && $p['dkim_to'] === true,
    json_encode(array_intersect_key($p, array_flip(['dkim_ok', 'to', 'to_n', 'from_n', 'dkim_to', 'dkim_why'])), JSON_UNESCAPED_UNICODE));
$pNoTo = BankMail::parse($fpMail(['amt' => '6000.0', 'rrn' => '12394165', 'h' => 'from:subject:date:message-id']), $opts);
check('P h= without "to" -> DKIM still passes, but dkim_to false', $pNoTo['dkim_ok'] === true && $pNoTo['dkim_to'] === false);
$pL = BankMail::parse($fpMail(['amt' => '6000.0', 'rrn' => '12394165', 'sigExtra' => '; l=200']), $opts);
check('P a body length limit (l=) on the signature -> dkim_to false', $pL['dkim_ok'] === true && $pL['dkim_to'] === false);
$pSel = BankMail::parse($fpMail(['amt' => '6000.0', 'rrn' => '12394165', 'sel' => 'other']), $opts);
check('P the passing unit names a selector no signature has -> dkim_to false (cannot be tied)', $pSel['dkim_ok'] === true && $pSel['dkim_to'] === false);
$pB = BankMail::parse($fpMail(['amt' => '6000.0', 'rrn' => '12394165', 'bpre' => 'ZZZZZZZZ']), $opts);
check('P header.b that starts no signature\'s b= -> dkim_to false', $pB['dkim_ok'] === true && $pB['dkim_to'] === false);
$pTwice = BankMail::parse($fpMail(['amt' => '6000.0', 'rrn' => '12394165', 'sigExtra' => '; h=from:to']), $opts);
check('P a DKIM-Signature with a tag written twice -> dkim_to false', $pTwice['dkim_to'] === false);
$pSig2 = BankMail::parse($fpMail(['amt' => '6000.0', 'rrn' => '12394165', 'sig2' => "DKIM-Signature: v=1; a=rsa-sha256; d=fonepay.com; s=fp1; h=from:subject; bh=x; b=AbCdEfGhXXXX\r\n"]), $opts);
check('P a second fonepay.com signature (same selector / b= prefix) WITHOUT to -> dkim_to false (every tied signature must cover To:)', $pSig2['dkim_to'] === false);
$pFail = BankMail::parse($fpMail(['amt' => '6000.0', 'rrn' => '12394165', 'auth' => 'mx.google.com; dkim=fail header.i=@fonepay.com header.s=fp1 header.b=AbCdEfGh; dmarc=fail header.from=fonepay.com']), $opts);
check('P DKIM fail -> dkim_ok false, dkim_to false', $pFail['dkim_ok'] === false && $pFail['dkim_to'] === false);
$pTwoTo = BankMail::parse($fpMail(['amt' => '6000.0', 'rrn' => '12394165', 'extraHeaders' => 'To: thief@' . FP1_DOM . "\r\n"]), $opts);
check('P two To: headers (one added above the signed one) -> no To: list read, to_n 2', $pTwoTo['to'] === [] && $pTwoTo['to_n'] === 2);
$pList = BankMail::addressList('"Doe, Jane" <jane@x.example>, other@y.example (Comma, inside), <third@z.example>');
check('P addressList: quoted names and comments with commas never split', $pList === ['jane@x.example', 'other@y.example', 'third@z.example'], json_encode($pList));
$pMixed = BankMail::parse($fpMail(['amt' => '6000.0', 'rrn' => '12394165', 'rem' => 'refund debited']), $opts);
check('P credit AND debit words in one alert -> held for a person (hold reason set)', $pMixed['hold'] !== '' && $pMixed['mixed'] === true, (string) $pMixed['hold']);

/* ================================================================== */
echo "\n-- B box rules\n";
$fpBox = ['dkim_domain' => 'fonepay.com', 'account_hint' => '', 'senders' => 'noreply@fonepay.com', 'email' => $BOX];
$gimeBox = ['dkim_domain' => 'gibl.com.np', 'account_hint' => '', 'senders' => '', 'email' => $BOX];
check('B a fonepay.com box is ready with no account digits (isToBox); a Global IME box with no digits is not',
    BankMailAccounts::isToBox($fpBox) && BankMailAccounts::isReady($fpBox) && !BankMailAccounts::isToBox($gimeBox) && !BankMailAccounts::isReady($gimeBox)
    && BankMailAccounts::isToBox(['dkim_domain' => 'mail.fonepay.com']) && !BankMailAccounts::isToBox(['dkim_domain' => 'notfonepay.com']));
check('B Fonepay money is NPR: a fonepay.com box on the India tab is NOT a to-the-box box and is not ready without digits',
    !BankMailAccounts::isToBox($fpBox + ['country' => 'IN', 'currency' => 'INR']) && !BankMailAccounts::isReady($fpBox + ['country' => 'IN', 'currency' => 'INR'])
    && !BankMailAccounts::isToBox($fpBox + ['country' => 'NP', 'currency' => 'INR']) && BankMailAccounts::isToBox($fpBox + ['country' => 'NP', 'currency' => 'NPR']));
check('B mailbox(): Gmail dots / +tag / googlemail fold to one inbox; other domains only lower-case',
    BankMailAccounts::mailbox('S.Hari.Global+fp@GoogleMail.com') === 'shariglobal@gmail.com' && BankMailAccounts::mailbox('a.b+c@Example.com') === 'a.b+c@example.com'
    && BankMailAccounts::mailbox('nobody') === '');

/* ================================================================== */
echo "\n-- T reasons, references, phone numbers\n";
check('T toBoxWhy: proved -> ""', BankMail::toBoxWhy($p, $BOX) === '');
check('T toBoxWhy: addressed to another Gmail', str_contains(BankMail::toBoxWhy(BankMail::parse($fpMail(['amt' => '1.0', 'rrn' => '12394165', 'to' => 'someone@' . FP1_DOM]), $opts), $BOX), 'not addressed to this Gmail'));
check('T toBoxWhy: signature does not cover To:', str_contains(BankMail::toBoxWhy($pNoTo, $BOX), 'does not cover To:'));
check('T toBoxWhy: two To: headers', str_contains(BankMail::toBoxWhy($pTwoTo, $BOX), '2 To:'));
check('T toBoxWhy: no DKIM pass', str_contains(BankMail::toBoxWhy($pFail, $BOX), 'No DKIM pass'));
$same = [
    ['12394165', '12394165', true], ['RRN 12394165', '12394165', true], ['RRN:12394165', '12394165', true], ['rrn-1239-4165', '12394165', true],
    ['12394165 (Fonepay)', '12394165', true], ['१२३९४१६५', '12394165', true], [' 1239 4165 ', '12394165', true],
    ['GIME-12394165', '12394165', false], ['ICICI-12394165', '12394165', false], ['2026 12394165', '12394165', false], ['1239416', '12394165', false],
    ['123941650', '12394165', false], ['', '12394165', false], ['12345', '12345', false],
    ['Txn: FT26-ABC-123', 'FT26ABC123', true], ['XFT26ABC123', 'FT26ABC123', false], ['FT26ABC1234', 'FT26ABC123', false],
];
$bad = [];
foreach ($same as [$c, $t, $want]) {
    if (PayCredits::refSame($c, $t) !== $want) { $bad[] = "$c vs $t"; }
}
check('T refSame: a label word / separators / Devanagari digits / "(Fonepay)" match; a system proof, another number, a short id never', $bad === [], implode(' | ', $bad));
$d977 = OpsHub::dialPhone('9812345678', '977');
$dNone = OpsHub::dialPhone('9812345678', '');
check('T dialPhone: the saved country is used (977 -> +977…, one WhatsApp link)', $d977 !== null && $d977['tel'] === '+9779812345678' && $d977['wa'] === '9779812345678'
    && $d977['show'] === '+977 9812345678' && $d977['wa2'] === [], json_encode($d977));
check('T dialPhone: NO saved country -> the bare number to call (never a guessed +91), both WhatsApp codes offered', $dNone !== null && $dNone['tel'] === '9812345678'
    && $dNone['show'] === '9812345678' && $dNone['wa'] === '' && $dNone['wa2'] === ['+977' => '9779812345678', '+91' => '919812345678'], json_encode($dNone));
check('T dialPhone: 00 / trunk 0 dropped, a full international number kept, a placeholder / short number gives nothing',
    (OpsHub::dialPhone('009779812345678')['tel'] ?? '') === '+9779812345678' && (OpsHub::dialPhone('09812345678', '977')['tel'] ?? '') === '+9779812345678'
    && (OpsHub::dialPhone('+91 90000 19101')['wa'] ?? '') === '919000019101' && OpsHub::dialPhone('0000000000') === null && OpsHub::dialPhone('12345') === null);

/* ================================================================== */
echo "\n-- E end to end (a Fonepay box, real bookings)\n";
$aid = BankMailAccounts::save(['country' => 'NP', 'email' => $BOX, 'method' => 'app_password', 'senders' => 'noreply@fonepay.com', 'dkim_domain' => 'fonepay.com', 'account_hint' => ''], 0);
$acct = BankMailAccounts::get($aid);
check('E the Fonepay box row is ready (no account digits) and reads as a to-the-box box', $acct !== null && BankMailAccounts::isReady($acct) && BankMailAccounts::isToBox($acct));

$TD = '';
for ($i = 161; $i >= 121; $i--) {
    $d = date('Y-m-d', strtotime(todayISO() . " +$i days"));
    if ((int) Database::scalar('SELECT COUNT(*) FROM booking_legs WHERE travel_date = :d', ['d' => $d], 0) === 0) { $TD = $d; break; }
}
$route = Database::fetch("SELECT * FROM routes WHERE coach_type='sleeper' AND is_active=1 ORDER BY id LIMIT 1");
Seats::schedule((int) $route['id'], $TD);
$seatList = array_merge(array_map(static fn(int $n): string => 'L' . $n, range(12, 36, 2)), array_map(static fn(int $n): string => 'U' . $n, range(2, 36, 2)),
    array_map(static fn(int $n): string => 'L' . $n, range(11, 35, 2)), array_map(static fn(int $n): string => 'U' . $n, range(1, 35, 2)));   // L2-L10: women-reserved
$uniq = static function (): float {
    for ($k = 0; $k < 60; $k++) {
        $v = (float) random_int(3001, 9899) + random_int(1, 98) / 100;
        if (!Database::exists('SELECT 1 FROM bookings WHERE ABS(total_amount - :v) < 0.005 OR ABS(ROUND(total_amount * 1.6) - :w) < 1', ['v' => $v, 'w' => round($v * 1.6)])) { return $v; }
    }
    return 7777.77;
};
/* qc1: this suite books many times from one number; the limits are for the public */
foreach (['public_unpaid_hour', 'public_unpaid_day', 'public_proof_day'] as $k) { if (!Database::exists('SELECT 1 FROM settings WHERE skey = :k', ['k' => $k])) { Settings::set($k, '0', 'int'); register_shutdown_function(static function () use ($k): void { Database::delete('settings', 'skey = :k', ['k' => $k]); }); } } Settings::flush();
/* a pending online booking; $ageMin = how long ago it was made (30: an alert 11 minutes old comes AFTER it) */
$mk = static function (?float $total = null, int $ageMin = 30) use ($route, $TD, &$seatList, $uniq): array {
    $res = null;
    while ($seatList !== []) {
        $seat = (string) array_shift($seatList);
        try {
            $res = BookingService::create(['routeId' => (int) $route['id'], 'travelDate' => $TD, 'seats' => [$seat],
                'passengers' => [['name' => 'ZZTEST fp1 Fonepay', 'age' => 30, 'gender' => 'Male']],
                'contact' => ['phone' => FP1_PHONE], 'bookingMode' => 'sharing', 'paymentMethod' => 'upi', 'isCod' => false, 'boarding' => '']);
            break;
        } catch (Throwable $e) {
            continue;   // a berth the cabin rule keeps for someone else: the next one
        }
    }
    if ($res === null) { throw new RuntimeException('no free seat for the fp1 suite'); }
    Database::update('bookings', ['total_amount' => $total ?? $uniq(), 'created_at' => date('Y-m-d H:i:s', time() - $ageMin * 60)], 'pnr = :p', ['p' => $res['pnr']]);
    return Database::fetch('SELECT * FROM bookings WHERE pnr = :p', ['p' => $res['pnr']]);
};
/* a counter / desk sale: the money already in hand on a QR (verified, offline, no RRN written) */
$counterSale = static function (float $total, int $minAgo, string $method = 'esewa') use ($mk): array {
    $b = $mk($total, 90);
    Database::update('payments', ['status' => 'verified', 'mode' => 'offline', 'method' => $method, 'amount' => $total,
        'verified_at' => date('Y-m-d H:i:s', time() - $minAgo * 60)], 'booking_id = :b', ['b' => (int) $b['id']]);
    Database::update('bookings', ['status' => 'confirmed'], 'id = :i', ['i' => (int) $b['id']]);
    return $b;
};
$nprF   = static fn(float $total): string => number_format(round($total * 1.6), 1, '.', '');
$nprOf  = static fn(array $b): string => $nprF((float) $b['total_amount']);
$status = static fn(array $b): string => (string) Database::scalar('SELECT status FROM bookings WHERE id = :i', ['i' => (int) $b['id']], '');
$credit = static fn(string $txn): ?array => Database::fetch('SELECT * FROM bank_credits WHERE txn_id = :t ORDER BY id DESC LIMIT 1', ['t' => $txn]);
$claim  = static fn(array $b, string $ref): array => BookingService::submitPaymentProof((string) $b['pnr'], ['utr' => $ref, 'method' => 'esewa', 'payerName' => 'ZZTEST fp1']);
$handle = static function (string $raw) use ($aid): array {
    $res = ['seen' => 0, 'credits' => 0, 'new' => 0, 'duplicates' => 0, 'debits' => 0, 'other' => 0, 'confirmed' => 0, 'suggested' => 0, 'unmatched' => 0, 'failed' => 0];
    BankMail::handle($raw, $res, BankMailAccounts::get($aid), 'uid:' . random_int(1000, 999999));
    return $res;
};
$lastLog = static fn(): string => (string) Database::scalar('SELECT outcome FROM bank_mail_log WHERE account_id = :a ORDER BY id DESC LIMIT 1', ['a' => $aid], '');
$bells   = static fn(array $b, string $like): int => (int) Database::scalar('SELECT COUNT(*) FROM notifications WHERE booking_id = :b AND title LIKE :t', ['b' => (int) $b['id'], 't' => $like], 0);
$autoOn = static function (bool $on): void {
    if ($on) { setKeep('pay_bankmail_autoconfirm_on', '1', 'bool'); setKeep('bankmail_on', '1', 'bool'); }
    else { unsetKeep('pay_bankmail_autoconfirm_on'); setKeep('bankmail_on', '0', 'bool'); }
};
/* ten minutes later: the alert and the booking as they will be then */
$later = static function (array $c, array $b): void {
    Database::update('bank_credits', ['received_at' => date('Y-m-d H:i:s', time() - 11 * 60)], 'id = :i', ['i' => (int) $c['id']]);
    Database::update('bookings', ['created_at' => date('Y-m-d H:i:s', time() - 30 * 60)], 'id = :i', ['i' => (int) $b['id']]);
};

/* E1: claim first, the alert 11 minutes old, auto switches ON -> PAID at once */
$autoOn(true);
$b1 = $mk(); $r1 = $newRrn();
$claim($b1, 'RRN ' . $r1);
$res1 = $handle($fpMail(['amt' => $nprOf($b1), 'rrn' => $r1, 'date' => $ago(11)]));
$c1 = $credit($r1);
$pay1 = Database::fetch("SELECT * FROM payments WHERE booking_id = :b ORDER BY id DESC LIMIT 1", ['b' => (int) $b1['id']]);
check('E1 claim "RRN …" first, then a Fonepay alert 11 min old (switches ON) -> booking confirmed, credit matched kind "ref", To: mark stored, log "confirmed"',
    $res1['confirmed'] === 1 && $status($b1) === 'confirmed' && $c1 !== null && (string) $c1['state'] === 'matched' && (string) $c1['match_kind'] === 'ref'
    && !empty($c1['acted_at']) && (string) $c1['credit_account'] === BankMailAccounts::TO_BOX_MARK && $lastLog() === 'confirmed'
    && str_contains((string) $c1['note'], PayCredits::REF_NOTE), json_encode([$res1, $c1, $status($b1)], JSON_UNESCAPED_UNICODE));
check('E1 the proof is GIME-<RRN>, verified, NPR on the payment; chalani tick "PAID - Nepali online (Gmail Auto)"',
    $pay1 !== null && (string) $pay1['utr_number'] === 'GIME-' . $r1 && (string) $pay1['status'] === 'verified'
    && (string) ($pay1['local_currency'] ?? '') === 'NPR' && abs((float) ($pay1['local_amount'] ?? 0) - (float) $nprOf($b1)) < 0.005
    && (string) Database::scalar('SELECT mode FROM booking_collections WHERE booking_id = :b', ['b' => (int) $b1['id']], '') === 'PAID - Nepali online (Gmail Auto)',
    json_encode($pay1, JSON_UNESCAPED_UNICODE));
/* the proof now reads GIME-<RRN>: the id the customer typed must still be refused on a SECOND booking */
$b1x = $mk((float) $b1['total_amount']);
$thr1 = '';
try { $claim($b1x, 'RRN ' . $r1); } catch (Throwable $e) { $thr1 = $e->getMessage(); }
check('E1 the same RRN typed on a second booking is refused at once: a bank credit already paid a ticket with it (any spelling)',
    str_contains($thr1, 'already been used') && PayCredits::creditPaidElsewhere($r1, (int) $b1x['id']) === (string) $b1['pnr'] && PayCredits::creditPaidElsewhere($r1, (int) $b1['id']) === ''
    && (string) Database::scalar('SELECT COALESCE(utr_number, \'\') FROM payments WHERE booking_id = :b ORDER BY id DESC LIMIT 1', ['b' => (int) $b1x['id']], 'x') === '' && $status($b1x) === 'pending', $thr1);
$dup = $handle($fpMail(['amt' => $nprOf($b1), 'rrn' => $r1, 'mid' => (string) $c1['message_id'], 'date' => $ago(11)]));
check('E1 the same alert again is a replay - nothing changes', $dup['duplicates'] === 1 && $dup['confirmed'] === 0);

/* E1w: a FRESH alert waits its 10 minutes (a walk-in counter sale of the same money is seen first) */
$bw = $mk(null, 5); $rw = $newRrn();
$claim($bw, $rw);
$resW = $handle($fpMail(['amt' => $nprOf($bw), 'rrn' => $rw]));
$cw = $credit($rw);
check('E1w a fresh alert: NOT paid yet - it waits as a suggestion (WAIT note, kind ref), booking pending, log "waiting", no "Confirm" bell',
    $resW['confirmed'] === 0 && $resW['suggested'] === 1 && $cw !== null && PayCredits::isSuggestion($cw) && str_starts_with((string) $cw['note'], PayCredits::WAIT_NOTE)
    && (string) $cw['match_kind'] === 'ref' && $status($bw) === 'pending' && $lastLog() === 'waiting' && $bells($bw, 'बैंक इमेल:%') === 0, json_encode([$resW, $cw], JSON_UNESCAPED_UNICODE));
PayCredits::releaseWaiting();
check('E1w the cron looks again too early -> still waiting', $status($bw) === 'pending' && str_starts_with((string) (PayCredits::get((int) $cw['id'])['note'] ?? ''), PayCredits::WAIT_NOTE));
$claim($bw, 'RRN ' . $rw);
check('E1w the customer sends the RRN again meanwhile -> the waiting credit is left alone (the cron releases it)', $status($bw) === 'pending'
    && str_starts_with((string) (PayCredits::get((int) $cw['id'])['note'] ?? ''), PayCredits::WAIT_NOTE));
$later($cw, $bw);
$relN = PayCredits::releaseWaiting();
$cw2 = PayCredits::get((int) $cw['id']);
check('E1w ten minutes later the cron (releaseWaiting) pays it: confirmed, kind ref, acted', $relN >= 1 && $status($bw) === 'confirmed' && (string) $cw2['state'] === 'matched'
    && !empty($cw2['acted_at']) && (string) $cw2['match_kind'] === 'ref', json_encode([$relN, $cw2], JSON_UNESCAPED_UNICODE));

/* E1c: a person verified a payment of the same NPR on another booking around this money -> never by itself */
$uc = $uniq();
$bc = $mk($uc); $rc = $newRrn();
$cs = $counterSale($uc, 5);
$near = static fn(float $add = 0.0): string => PayCredits::verifiedNear((float) $nprF($uc) + $add, 'NPR', time() - 11 * 60, (int) $bc['id']);
check('E1c verifiedNear: the counter QR sale of the same NPR 5 min ago is found; another amount is not; the INR side compares INR',
    str_starts_with($near(), (string) $cs['pnr']) && $near(7.0) === ''
    && str_starts_with(PayCredits::verifiedNear($uc, 'INR', time() - 11 * 60, (int) $bc['id']), (string) $cs['pnr']) && PayCredits::verifiedNear($uc + 1.0, 'INR', time() - 11 * 60, (int) $bc['id']) === '', $near());
$claim($bc, $rc);
$resC = $handle($fpMail(['amt' => $nprOf($bc), 'rrn' => $rc, 'date' => $ago(11)]));
$cc = $credit($rc);
check('E1c RRN + amount match, but a counter QR sale took the same amount -> a suggestion for a person naming that sale (bell), booking pending',
    $resC['confirmed'] === 0 && $resC['suggested'] === 1 && $cc !== null && PayCredits::isSuggestion($cc) && str_contains((string) $cc['note'], (string) $cs['pnr'])
    && !str_starts_with((string) $cc['note'], PayCredits::WAIT_NOTE) && $status($bc) === 'pending' && $bells($bc, '%counter मा पनि उही रकम%') === 1, json_encode([$resC, $cc], JSON_UNESCAPED_UNICODE));
PayCredits::releaseWaiting();
$claim($bc, 'RRN ' . $rc);
check('E1c neither the cron nor a second claim pays it', $status($bc) === 'pending' && PayCredits::isSuggestion(PayCredits::get((int) $cc['id'])));
Database::update('payments', ['method' => 'cash'], 'booking_id = :b', ['b' => (int) $cs['id']]);
check('E1c a counter sale ticked CASH counts too (a QR sale mis-ticked as cash)', str_starts_with($near(), (string) $cs['pnr']));
Database::update('payments', ['method' => 'cod', 'mode' => 'offline'], 'booking_id = :b', ['b' => (int) $cs['id']]);
check('E1c a pay-at-boarding fare settled by staff (method cod) counts', str_starts_with($near(), (string) $cs['pnr']));
Database::update('payments', ['method' => 'upi', 'mode' => 'utr', 'utr_number' => '412345678901'], 'booking_id = :b', ['b' => (int) $cs['id']]);
check('E1c a proof a person approved by hand (mode utr) counts', str_starts_with($near(), (string) $cs['pnr']));
Database::update('payments', ['utr_number' => 'GIME-99990000'], 'booking_id = :b', ['b' => (int) $cs['id']]);
check('E1c a payment carrying its own system proof (GIME-…) is tied to its own bank transaction: not counted', $near() === '');
Database::update('payments', ['method' => 'esewa', 'mode' => 'offline', 'utr_number' => null, 'verified_at' => date('Y-m-d H:i:s', time() - 180 * 60)], 'booking_id = :b', ['b' => (int) $cs['id']]);
check('E1c a sale 3 h before the money is not it', $near() === '');
/* E1d: the clerk records the walk-in sale DURING the wait */
$ud = $uniq();
$bd = $mk($ud, 5); $rd = $newRrn();
$claim($bd, $rd);
$handle($fpMail(['amt' => $nprOf($bd), 'rrn' => $rd]));
$cd = $credit($rd);
$csd = $counterSale($ud, 0);
$later($cd, $bd);
PayCredits::releaseWaiting();
$cd2 = PayCredits::get((int) $cd['id']);
check('E1d waiting, then a counter QR sale of the same amount is recorded -> at release it goes to a person, not PAID', $status($bd) === 'pending' && PayCredits::isSuggestion($cd2)
    && str_contains((string) $cd2['note'], (string) $csd['pnr']) && !str_starts_with((string) $cd2['note'], PayCredits::WAIT_NOTE), json_encode($cd2, JSON_UNESCAPED_UNICODE));

/* E2: auto-PAID off -> a 'ref' suggestion the page can confirm */
$autoOn(false);
$b2 = $mk(); $r2 = $newRrn();
$claim($b2, $r2);
$res2 = $handle($fpMail(['amt' => $nprOf($b2), 'rrn' => $r2]));
$c2 = $credit($r2);
$sv2 = $c2 !== null ? PayCredits::suggestionView($c2) : null;
$toChk = $sv2 !== null ? array_values(array_filter($sv2['checks'], static fn(array $x): bool => str_starts_with($x[0], 'To: '))) : [];
check('E2 auto-PAID off -> a suggestion kind "ref" (booking still pending), log "suggestion", a bell', $res2['suggested'] === 1 && $c2 !== null && PayCredits::isSuggestion($c2)
    && (string) $c2['match_kind'] === 'ref' && (int) $c2['booking_id'] === (int) $b2['id'] && $status($b2) === 'pending' && $lastLog() === 'suggestion'
    && $bells($b2, 'बैंक इमेल:%') === 1, json_encode([$res2, $c2], JSON_UNESCAPED_UNICODE));
check('E2 the page view: kind ref, a "To: <box>" check ✓ in place of A/C, Confirm allowed', $sv2 !== null && $sv2['kind'] === 'ref' && count($toChk) === 1 && $toChk[0][1] === true
    && $sv2['can_confirm'] === true, json_encode($sv2, JSON_UNESCAPED_UNICODE));
$suAdmin = Database::fetch("SELECT id FROM admins WHERE role = 'superadmin' AND is_active = 1 ORDER BY id LIMIT 1");
$lk2 = PayCredits::link((int) $c2['id'], (string) $b2['pnr'], (int) $suAdmin['id'], true);
$c2b = PayCredits::get((int) $c2['id']);
check('E2 a person presses Confirm -> confirmed, proof tag says Fonepay, customer RRN', $lk2['ok'] === true && $status($b2) === 'confirmed' && (string) $c2b['state'] === 'linked'
    && str_contains((string) Database::scalar("SELECT payer_name FROM payments WHERE booking_id = :b AND utr_number = :u", ['b' => (int) $b2['id'], 'u' => 'GIME-' . $r2], ''), 'Fonepay credit (Gmail, confirmed, customer RRN)'),
    json_encode([$lk2, $c2b], JSON_UNESCAPED_UNICODE));

/* E3: the alert first (amount-only suggestion) -> the claim re-checks it -> PAID */
$autoOn(true);
$b3 = $mk(); $r3 = $newRrn();
$res3 = $handle($fpMail(['amt' => $nprOf($b3), 'rrn' => $r3, 'date' => $ago(11)]));
$c3 = $credit($r3);
check('E3 alert first, nobody sent its RRN yet -> amount-only suggestion for the one booking owing it (never auto)', $res3['suggested'] === 1 && $res3['confirmed'] === 0
    && $c3 !== null && (string) $c3['match_kind'] === 'amount' && $status($b3) === 'pending', json_encode([$res3, $c3], JSON_UNESCAPED_UNICODE));
PayCredits::releaseWaiting();
check('E3 the cron never pays an amount-only suggestion', $status($b3) === 'pending' && (string) (PayCredits::get((int) $c3['id'])['match_kind'] ?? '') === 'amount');
$claim($b3, 'Fonepay RRN ' . substr($r3, 0, 4) . ' ' . substr($r3, 4));
$c3b = PayCredits::get((int) $c3['id']);
check('E3 the customer then sends "Fonepay RRN 1234 5678" -> the waiting credit is looked at again -> PAID, kind ref', $status($b3) === 'confirmed' && (string) $c3b['state'] === 'matched'
    && (string) $c3b['match_kind'] === 'ref' && !empty($c3b['acted_at']), json_encode([$c3b, $status($b3)], JSON_UNESCAPED_UNICODE));
/* E3b: several bookings owe the amount ('open') -> one of them sends the RRN -> PAID; a credit being checked is never reset */
$u3 = $uniq();
$b3a = $mk($u3); $b3c = $mk($u3); $r3b = $newRrn();
$res3b = $handle($fpMail(['amt' => $nprOf($b3a), 'rrn' => $r3b, 'date' => $ago(11)]));
$c3c = $credit($r3b);
check('E3b two bookings owe the same amount -> unmatched (several), marked "open" (waits for a booking to be named)', $res3b['unmatched'] === 1 && $c3c !== null
    && (string) $c3c['state'] === 'unmatched' && (string) $c3c['match_kind'] === PayCredits::OPEN_KIND && str_contains((string) $c3c['note'], (string) $b3a['pnr']), json_encode($c3c, JSON_UNESCAPED_UNICODE));
$noteWas = (string) $c3c['note'];
Database::update('bank_credits', ['note' => 'checking…'], 'id = :i', ['i' => (int) $c3c['id']]);   // the cron is inside tryAutoConfirm right now
$claim($b3c, $r3b);
$c3d = PayCredits::get((int) $c3c['id']);
check('E3b a claim arriving while the credit is being checked (note "checking…") does NOT reset it', $status($b3c) === 'pending' && (string) $c3d['state'] === 'unmatched'
    && (string) $c3d['note'] === 'checking…', json_encode($c3d, JSON_UNESCAPED_UNICODE));
Database::update('bank_credits', ['note' => $noteWas], 'id = :i', ['i' => (int) $c3c['id']]);
$claim($b3c, $r3b);
check('E3b the second booking sends the RRN -> that one is PAID, the other stays pending', $status($b3c) === 'confirmed' && $status($b3a) === 'pending'
    && (string) (PayCredits::get((int) $c3c['id'])['match_kind'] ?? '') === 'ref');
/* E3c: an amount-only guess for A; B (booked after the alert was read) sends the exact RRN -> B takes it over */
$u3c = $uniq();
$bA = $mk($u3c); $rAB = $newRrn();
$handle($fpMail(['amt' => $nprOf($bA), 'rrn' => $rAB, 'date' => $ago(3)]));
$cAB = $credit($rAB);
$bB = $mk($u3c, 0);
$claim($bB, $rAB);
$cAB2 = PayCredits::get((int) $cAB['id']);
check('E3c the guess for A (amount only) is taken over by B, who sent the exact RRN: now B\'s (kind ref, waiting its 10 min), A no longer suggested, nobody paid yet',
    (string) $cAB['match_kind'] === 'amount' && (int) $cAB['booking_id'] === (int) $bA['id'] && (int) $cAB2['booking_id'] === (int) $bB['id'] && (string) $cAB2['match_kind'] === 'ref'
    && str_starts_with((string) $cAB2['note'], PayCredits::WAIT_NOTE) && $status($bA) === 'pending' && $status($bB) === 'pending', json_encode([$cAB, $cAB2], JSON_UNESCAPED_UNICODE));

/* E4: money that came BEFORE the booking was made - and a later claim never re-opens it */
$b4 = $mk(null, 0); $r4 = $newRrn();
$claim($b4, $r4);
$res4 = $handle($fpMail(['amt' => $nprOf($b4), 'rrn' => $r4, 'date' => $ago(120)]));
$c4 = $credit($r4);
check('E4 the alert is 2 h older than the booking (an old payment\'s RRN) -> a person, booking pending, not "open"', $res4['confirmed'] === 0 && $c4 !== null && (string) $c4['state'] === 'unmatched'
    && str_contains((string) $c4['note'], 'came before this booking') && $c4['match_kind'] === null && $status($b4) === 'pending', json_encode($c4, JSON_UNESCAPED_UNICODE));
$n4 = $bells($b4, 'Bank credit needs a person%');
$claim($b4, 'RRN ' . $r4);
check('E4 the customer sends it again -> NOT looked at again (same note, no second bell, still a person\'s)', (string) (PayCredits::get((int) $c4['id'])['note'] ?? '') === (string) $c4['note']
    && $bells($b4, 'Bank credit needs a person%') === $n4 && $n4 === 1 && $status($b4) === 'pending');

/* E5: addressed To: another Gmail (a forwarded alert) */
$b5 = $mk(); $r5 = $newRrn();
$claim($b5, $r5);
$res5 = $handle($fpMail(['amt' => $nprOf($b5), 'rrn' => $r5, 'to' => 'other' . $tag . '@' . FP1_DOM, 'date' => $ago(11)]));
$c5 = $credit($r5);
check('E5 To: another address -> kept for a person with the reason, no To: mark, booking pending', $res5['confirmed'] === 0 && $c5 !== null && (string) $c5['state'] === 'unmatched'
    && str_contains((string) $c5['note'], 'not addressed to this Gmail') && (string) ($c5['credit_account'] ?? '') === '' && $status($b5) === 'pending', json_encode($c5, JSON_UNESCAPED_UNICODE));
$claim($b5, 'RRN ' . $r5);
$c5b = PayCredits::get((int) $c5['id']);
check('E5 a second claim does NOT re-open a credit held for the To: proof (same note), booking pending', $status($b5) === 'pending' && (string) $c5b['state'] === 'unmatched'
    && (string) $c5b['note'] === (string) $c5['note'], json_encode($c5b, JSON_UNESCAPED_UNICODE));

/* E6: the signature does not cover To: */
$b6 = $mk(); $r6 = $newRrn();
$claim($b6, $r6);
$res6 = $handle($fpMail(['amt' => $nprOf($b6), 'rrn' => $r6, 'h' => 'from:subject:date', 'date' => $ago(11)]));
$c6 = $credit($r6);
check('E6 h= without to -> kept for a person ("does not cover To:")', $res6['confirmed'] === 0 && $c6 !== null && str_contains((string) $c6['note'], 'does not cover To:') && $status($b6) === 'pending');
/* E6b: an unclear alert BankMail held (credit AND debit words) is never re-opened by a claim */
$b6b = $mk(); $r6b = $newRrn();
$res6b = $handle($fpMail(['amt' => $nprOf($b6b), 'rrn' => $r6b, 'rem' => 'refund debited', 'date' => $ago(11)]));
$c6b = $credit($r6b);
$claim($b6b, $r6b);
$c6c = $c6b !== null ? PayCredits::get((int) $c6b['id']) : null;
check('E6b an alert with credit and debit words is held; the exact RRN claimed afterwards does NOT pay (held credits never re-open)', $res6b['confirmed'] === 0 && $c6b !== null
    && (string) $c6b['state'] === 'unmatched' && str_contains((string) $c6b['note'], 'credit and debit words') && $c6c !== null && (string) $c6c['note'] === (string) $c6b['note']
    && $status($b6b) === 'pending', json_encode([$res6b, $c6b], JSON_UNESCAPED_UNICODE));

/* E7: two bookings sent one RRN; after one is approved by hand the other is refused, whatever the spelling */
$b7a = $mk(); $b7b = $mk(); $r7 = $newRrn();
$claim($b7a, 'RRN ' . $r7); $claim($b7b, $r7);
$res7 = $handle($fpMail(['amt' => $nprOf($b7a), 'rrn' => $r7, 'date' => $ago(11)]));
$c7 = $credit($r7);
check('E7 two bookings claimed the same RRN -> a person chooses (several bookings), both pending', $res7['confirmed'] === 0 && $c7 !== null && str_contains((string) $c7['note'], 'several bookings')
    && $status($b7a) === 'pending' && $status($b7b) === 'pending', json_encode($c7, JSON_UNESCAPED_UNICODE));
/* the office approves 7a by hand on Verify Payments (its claim reads "RRN 1234…") */
Database::update('payments', ['status' => 'verified', 'verified_at' => date('Y-m-d H:i:s')], 'booking_id = :b', ['b' => (int) $b7a['id']]);
Database::update('bookings', ['status' => 'confirmed'], 'id = :i', ['i' => (int) $b7a['id']]);
Database::update('bookings', ['total_amount' => (float) $b7a['total_amount']], 'id = :i', ['i' => (int) $b7b['id']]);   // 7b owes the same amount
check('E7 txnClaimedElsewhere finds the other spelling ("RRN 1234…") on the approved booking', PayCredits::txnClaimedElsewhere($r7, (int) $b7b['id']) === (string) $b7a['pnr']);
$claim($b7b, $r7);
$c7b = PayCredits::get((int) $c7['id']);
check('E7 7b sends the RRN again -> NOT paid: the id was also sent on 7a (one payment never pays two tickets)', $status($b7b) === 'pending' && (string) $c7b['state'] === 'unmatched'
    && str_contains((string) $c7b['note'], 'was also sent on ' . $b7a['pnr']), json_encode($c7b, JSON_UNESCAPED_UNICODE));
$thr7 = '';
try { PayCredits::link((int) $c7['id'], (string) $b7b['pnr'], (int) $suAdmin['id'], true); } catch (Throwable $e) { $thr7 = $e->getMessage(); }
check('E7 a person\'s "Link to PNR" onto 7b is refused as well: the RRN already paid 7a', str_contains($thr7, 'already paid ' . $b7a['pnr']) && $status($b7b) === 'pending', $thr7);
/* E7b: the RRN was typed on X (since approved by hand); the alert's amount fits only Y -> never a guess for Y */
$bX = $mk(); $bY = $mk(); $rXY = $newRrn();
$claim($bX, 'RRN ' . $rXY);
Database::update('payments', ['status' => 'verified', 'verified_at' => date('Y-m-d H:i:s', time() - 300 * 60)], 'booking_id = :b', ['b' => (int) $bX['id']]);
Database::update('bookings', ['status' => 'confirmed'], 'id = :i', ['i' => (int) $bX['id']]);
$resXY = $handle($fpMail(['amt' => $nprOf($bY), 'rrn' => $rXY, 'date' => $ago(11)]));
$cXY = $credit($rXY);
check('E7b an alert whose RRN was typed on another booking is never an amount-only guess for the one booking that owes the amount', $resXY['suggested'] === 0 && $cXY !== null
    && (string) $cXY['state'] === 'unmatched' && str_contains((string) $cXY['note'], 'was sent on ' . $bX['pnr']) && $cXY['match_kind'] === null && $status($bY) === 'pending', json_encode([$resXY, $cXY], JSON_UNESCAPED_UNICODE));
/* E7c: a friend's part-payment (payment_shares) carries the id */
$bS = $mk(); $rS = $newRrn();
try {
    Database::insert('payment_shares', ['booking_id' => (int) $bS['id'], 'share_no' => 1, 'amount' => 100, 'utr' => 'RRN ' . $rS, 'status' => 'claimed', 'note' => FP1_NOTE]);
    check('E7c txnClaimedElsewhere also reads part-payment shares ("RRN 1234…" on another booking\'s share)', PayCredits::txnClaimedElsewhere($rS, (int) $bY['id']) === (string) $bS['pnr']
        && PayCredits::txnClaimedElsewhere($rS, (int) $bS['id']) === '');
} catch (Throwable $e) {
    skip('E7c part-payment shares', 'no payment_shares table here: ' . $e->getMessage());
}

/* E8: the right RRN, the wrong amount */
$b8 = $mk(); $r8 = $newRrn();
$claim($b8, $r8);
$res8 = $handle($fpMail(['amt' => number_format(round((float) $b8['total_amount'] * 1.6) - 100, 1, '.', ''), 'rrn' => $r8, 'date' => $ago(11)]));
$c8 = $credit($r8);
check('E8 RRN matches, amount 100 short -> a person ("Amount …"), booking pending', $res8['confirmed'] === 0 && $c8 !== null && str_starts_with((string) $c8['note'], 'Amount ') && $status($b8) === 'pending');
/* E8b: "Link to PNR" stopped by the risk gate leaves no PNR on the credit */
$b8b = $mk(); $r8b = $newRrn();
$handle($fpMail(['amt' => number_format(round((float) $b8b['total_amount'] * 1.6), 1, '.', ''), 'rrn' => $r8b, 'date' => $ago(200 * 60)]));   // an old alert, no PNR: "old alert … link it by hand"
$c8b = $credit($r8b);
if ($c8b === null || (string) $c8b['state'] !== 'unmatched') {
    skip('E8b link stopped by the gate', 'the old alert was not kept unmatched');
} else {
    $thrown = '';
    try { PayCredits::link((int) $c8b['id'], (string) $b8b['pnr'], (int) $suAdmin['id'], false); } catch (Throwable $e) { $thrown = $e->getMessage(); }
    $c8c = PayCredits::get((int) $c8b['id']);
    if ($thrown === '') {
        skip('E8b link stopped by the gate', 'the risk gate approved without the bank tick on this database');
    } else {
        check('E8b "Link to PNR" the gate stops (no bank tick): the credit keeps the booking it was tried for, but NO PNR is written as if the alert carried it',
            (string) $c8c['state'] === 'unmatched' && (int) $c8c['booking_id'] === (int) $b8b['id'] && ($c8c['pnr'] === null || (string) $c8c['pnr'] === ''), json_encode([$thrown, $c8c], JSON_UNESCAPED_UNICODE));
    }
}

/* E9: pay_bankmail_claim_ref_on = 0 -> the amount-only suggestion as before */
setKeep('pay_bankmail_claim_ref_on', '0', 'bool');
$b9 = $mk(); $r9 = $newRrn();
$claim($b9, $r9);
$res9 = $handle($fpMail(['amt' => $nprOf($b9), 'rrn' => $r9, 'date' => $ago(11)]));
$c9 = $credit($r9);
check('E9 claim match switched off -> amount-only suggestion, never auto', $res9['confirmed'] === 0 && $c9 !== null && (string) $c9['match_kind'] === 'amount' && $status($b9) === 'pending');
unsetKeep('pay_bankmail_claim_ref_on');

/* E11 (peer check 1 Dec: the remark the payer types follows the RRN - "…, SHG-2026-38195."): a Fonepay alert
   naming the PNR pays that booking by the PNR rule (no claim needed) - after the same 10 minutes */
$b11 = $mk(); $r11 = $newRrn();
$res11 = $handle($fpMail(['amt' => $nprOf($b11), 'rrn' => $r11, 'payer' => 'RAM BAHADUR', 'rem' => (string) $b11['pnr'], 'date' => $ago(11)]));
$c11 = $credit($r11);
check('E11 the PNR in the Fonepay remark, alert 11 min old -> PAID by the PNR rule (kind pnr), To: mark stored', $res11['confirmed'] === 1 && $status($b11) === 'confirmed'
    && $c11 !== null && (string) $c11['match_kind'] === 'pnr' && (string) $c11['credit_account'] === BankMailAccounts::TO_BOX_MARK, json_encode([$res11, $c11], JSON_UNESCAPED_UNICODE));
$b11w = $mk(null, 5); $r11w = $newRrn();
Database::update('bookings', ['expires_at' => date('Y-m-d H:i:s', time() + 120)], 'id = :i', ['i' => (int) $b11w['id']]);   // the hold would end in 2 minutes
$res11w = $handle($fpMail(['amt' => $nprOf($b11w), 'rrn' => $r11w, 'rem' => (string) $b11w['pnr']]));
$c11w = $credit($r11w);
$exp11 = strtotime((string) Database::scalar('SELECT expires_at FROM bookings WHERE id = :i', ['i' => (int) $b11w['id']], ''));
check('E11 while the money waits its 10 minutes the booking\'s hold is pushed past the wait (the customer sent no proof to stop the clock)', $exp11 !== false && $exp11 >= time() + 14 * 60 && $exp11 <= time() + 18 * 60,
    (string) date('H:i:s', (int) $exp11));
$wasWaiting = $c11w !== null && str_starts_with((string) $c11w['note'], PayCredits::WAIT_NOTE) && $status($b11w) === 'pending' && (string) $c11w['match_kind'] === 'pnr';
$later($c11w, $b11w);
PayCredits::releaseWaiting();
check('E11 the PNR in the remark of a FRESH alert waits too, then the cron pays it (the alert\'s own PNR is kept through the re-check)', $wasWaiting && $res11w['confirmed'] === 0
    && $status($b11w) === 'confirmed' && (string) (PayCredits::get((int) $c11w['id'])['match_kind'] ?? '') === 'pnr', json_encode([$res11w, $c11w], JSON_UNESCAPED_UNICODE));
/* E12: a remark cut short can name a much OLDER booking - a Fonepay PNR match must be booked in the 15 days before the money */
$b12 = $mk(null, 20 * 24 * 60); $r12 = $newRrn();
$res12 = $handle($fpMail(['amt' => $nprOf($b12), 'rrn' => $r12, 'rem' => (string) $b12['pnr'], 'date' => $ago(11)]));
$c12 = $credit($r12);
check('E12 the PNR names a booking made 20 days before the money -> a person ("more than 15 days"), booking pending', $res12['confirmed'] === 0 && $c12 !== null
    && str_contains((string) $c12['note'], 'more than ' . PayCredits::CLAIM_WINDOW_D . ' days') && $status($b12) === 'pending', json_encode($c12, JSON_UNESCAPED_UNICODE));
/* E13: the PNR of a booking made AFTER the money came */
$b13 = $mk(null, 0); $r13 = $newRrn();
$res13 = $handle($fpMail(['amt' => $nprOf($b13), 'rrn' => $r13, 'rem' => (string) $b13['pnr'], 'date' => $ago(60)]));
$c13 = $credit($r13);
check('E13 Fonepay PNR match with the money an hour older than the booking -> a person', $res13['confirmed'] === 0 && $c13 !== null
    && str_contains((string) $c13['note'], 'came before this booking') && $status($b13) === 'pending', json_encode($c13, JSON_UNESCAPED_UNICODE));

/* E14: money an agent reported as their deposit - already CONFIRMED by the office - is never a ticket's */
$agentRow = Database::fetch("SELECT id FROM admins WHERE role = 'agent' AND is_active = 1 ORDER BY id LIMIT 1");
if ($agentRow === null || !class_exists('AgentDeposits') || !AgentDeposits::ready()) {
    skip('E14 agent deposit', 'no agent login / no agent_deposits table on the test DB');
} else {
    $b14 = $mk(); $r14 = $newRrn();
    Database::insert('agent_deposits', ['agent_admin_id' => (int) $agentRow['id'], 'country' => 'NP', 'currency' => 'NPR', 'amount' => (float) $nprOf($b14),
        'amount_inr' => (float) $b14['total_amount'], 'utr' => $r14, 'note' => FP1_NOTE, 'status' => 'confirmed', 'decided_at' => date('Y-m-d H:i:s'), 'created_at' => date('Y-m-d H:i:s')]);
    $claim($b14, 'RRN ' . $r14);
    $res14 = $handle($fpMail(['amt' => $nprOf($b14), 'rrn' => $r14, 'date' => $ago(11)]));
    $c14 = $credit($r14);
    check('E14 the RRN is an agent\'s CONFIRMED deposit (the customer typed "RRN 1234…") -> never a ticket: a person, with the agent-deposit note, booking pending', $res14['confirmed'] === 0 && $c14 !== null
        && (string) $c14['state'] === 'unmatched' && str_contains((string) $c14['note'], 'Agent deposit') && $status($b14) === 'pending', json_encode([$res14, $c14], JSON_UNESCAPED_UNICODE));
    $thr14 = '';
    try { PayCredits::link((int) $c14['id'], (string) $b14['pnr'], (int) $suAdmin['id'], true); } catch (Throwable $e) { $thr14 = $e->getMessage(); }
    check('E14 a person cannot "Link to PNR" an agent\'s deposit onto a ticket either', str_contains($thr14, 'Agent deposit') && $status($b14) === 'pending', $thr14);
    /* a WAITING deposit in another spelling, and the alert even names a PNR */
    $b14b = $mk(); $r14b = $newRrn();
    Database::insert('agent_deposits', ['agent_admin_id' => (int) $agentRow['id'], 'country' => 'NP', 'currency' => 'NPR', 'amount' => (float) $nprOf($b14b),
        'amount_inr' => (float) $b14b['total_amount'], 'utr' => 'RRN' . $r14b, 'note' => FP1_NOTE, 'status' => 'pending', 'created_at' => date('Y-m-d H:i:s')]);
    $res14b = $handle($fpMail(['amt' => $nprOf($b14b), 'rrn' => $r14b, 'rem' => (string) $b14b['pnr'], 'date' => $ago(11)]));
    $c14b = $credit($r14b);
    check('E14 a waiting agent deposit written "RRN1234…" + an alert that names a PNR -> still the agent\'s money, never the ticket\'s', $res14b['confirmed'] === 0 && $c14b !== null
        && (string) $c14b['state'] === 'unmatched' && str_contains((string) $c14b['note'], 'Agent deposit') && $status($b14b) === 'pending', json_encode([$res14b, $c14b], JSON_UNESCAPED_UNICODE));
}

/* E15: what the cron (releaseWaiting) must and must not touch */
$autoOn(false);
$b15 = $mk(); $r15 = $newRrn();
$claim($b15, $r15);
$handle($fpMail(['amt' => $nprOf($b15), 'rrn' => $r15, 'date' => $ago(11)]));   // auto OFF: a plain suggestion for a person
$autoOn(true);
PayCredits::releaseWaiting();
$c15 = $credit($r15);
check('E15 a suggestion made while auto-PAID was off is a person\'s: the cron never pays it after auto is switched on', $c15 !== null && PayCredits::isSuggestion($c15)
    && !str_starts_with((string) $c15['note'], PayCredits::WAIT_NOTE) && $status($b15) === 'pending', json_encode($c15, JSON_UNESCAPED_UNICODE));
/* a person approves the booking by hand while its money waits -> the credit is that booking's, no false alarm */
$b15b = $mk(null, 5); $r15b = $newRrn();
$claim($b15b, $r15b);
$handle($fpMail(['amt' => $nprOf($b15b), 'rrn' => $r15b]));
$c15b = $credit($r15b);
Database::update('payments', ['status' => 'verified', 'verified_at' => date('Y-m-d H:i:s')], 'booking_id = :b', ['b' => (int) $b15b['id']]);
Database::update('bookings', ['status' => 'confirmed'], 'id = :i', ['i' => (int) $b15b['id']]);
$n15 = $bells($b15b, 'Bank credit needs a person%');
$later($c15b, $b15b);
PayCredits::releaseWaiting();
$c15c = PayCredits::get((int) $c15b['id']);
check('E15 the booking was confirmed by hand during the wait -> the credit closes on it (linked, "Confirmed by hand while this waited"), no "needs a person" bell, the RRN is spent',
    (string) $c15c['state'] === 'linked' && (int) $c15c['booking_id'] === (int) $b15b['id'] && !empty($c15c['acted_at']) && str_contains((string) $c15c['note'], 'Confirmed by hand while this waited')
    && $bells($b15b, 'Bank credit needs a person%') === $n15 && PayCredits::creditPaidElsewhere($r15b, 0) === (string) $b15b['pnr'], json_encode($c15c, JSON_UNESCAPED_UNICODE));
/* the booking named by a typed reference expired during the wait -> a person, with the reason - never a guess for somebody else */
$u15 = $uniq();
$b15d = $mk($u15, 5); $r15d = $newRrn();
$other15 = $mk($u15);   // somebody else owes the same amount
$claim($b15d, $r15d);
$handle($fpMail(['amt' => $nprOf($b15d), 'rrn' => $r15d]));
$c15d = $credit($r15d);
Database::update('bookings', ['status' => 'expired'], 'id = :i', ['i' => (int) $b15d['id']]);
$later($c15d, $b15d);
PayCredits::releaseWaiting();
$c15e = PayCredits::get((int) $c15d['id']);
check('E15 the booking the customer named expired during the wait -> a person ("is expired now"), never an amount-only guess for the other booking owing the same',
    (string) $c15e['state'] === 'unmatched' && $c15e['match_kind'] === null && str_contains((string) $c15e['note'], 'is expired now') && (int) $c15e['booking_id'] === (int) $b15d['id']
    && $status($other15) === 'pending', json_encode($c15e, JSON_UNESCAPED_UNICODE));
Database::update('bookings', ['status' => 'pending'], 'id = :i', ['i' => (int) $b15d['id']]);   // so the cleanup releases its seat the normal way

/* E16: a typed reference on an ACCOUNT-DIGIT box (Global IME style) waits and is guarded too - only a PNR the bank's own remark carries pays at once there */
$BOX2 = 'fp1gime' . $tag . '@' . FP1_DOM;
$aid2 = BankMailAccounts::save(['country' => 'NP', 'email' => $BOX2, 'method' => 'app_password', 'senders' => '', 'dkim_domain' => 'fp1bank.test', 'account_hint' => '9012'], 0);
$bankMail = static function (string $amt, string $txn, string $date) use ($BOX2): string {
    return "Delivered-To: $BOX2\r\nAuthentication-Results: mx.google.com; dkim=pass header.i=@fp1bank.test header.s=s1 header.b=AbC; spf=pass smtp.mailfrom=alerts@fp1bank.test\r\n"
        . "From: Bank Alerts <alerts@fp1bank.test>\r\nMessage-ID: <" . bin2hex(random_bytes(6)) . "@fp1bank.test>\r\nDate: $date\r\nSubject: Credit Alert\r\nMIME-Version: 1.0\r\n"
        . "Content-Type: text/plain; charset=UTF-8\r\n\r\nDear Customer,\nYour A/C 0123456789012 has been credited by NPR $amt.\nTxn ID: $txn\nAvailable Balance: NPR 55,000.00\nThank you\r\n";
};
$b16 = $mk(null, 5); $r16 = $newRrn();
$claim($b16, 'Txn ' . $r16);
$res16 = ['seen' => 0, 'credits' => 0, 'new' => 0, 'duplicates' => 0, 'debits' => 0, 'other' => 0, 'confirmed' => 0, 'suggested' => 0, 'unmatched' => 0, 'failed' => 0];
BankMail::handle($bankMail(number_format((float) $nprOf($b16), 2), $r16, date('D, d M Y H:i:s O')), $res16, BankMailAccounts::get($aid2), 'uid:' . random_int(1000, 999999));
$c16 = $credit($r16);
check('E16 account-digit box, no PNR, the customer typed the Txn id: named by the claim (kind ref) but NOT paid at once - it waits its 10 minutes like Fonepay',
    $res16['confirmed'] === 0 && $c16 !== null && PayCredits::isSuggestion($c16) && (string) $c16['match_kind'] === 'ref' && str_starts_with((string) $c16['note'], PayCredits::WAIT_NOTE)
    && $status($b16) === 'pending', json_encode([$res16, $c16], JSON_UNESCAPED_UNICODE));
$later($c16, $b16);
PayCredits::releaseWaiting();
check('E16 …and is PAID by the cron after the wait', $status($b16) === 'confirmed' && (string) (PayCredits::get((int) $c16['id'])['match_kind'] ?? '') === 'ref');
$autoOn(false);

/* E10: claimFor never takes a system proof as a claim */
$b10 = $mk(); $r10 = $newRrn();
Database::update('payments', ['utr_number' => 'GIME-' . $r10, 'status' => 'pending'], 'booking_id = :b', ['b' => (int) $b10['id']]);
check('E10 claimFor ignores a GIME- proof left pending on a booking (only a customer claim names a booking)', PayCredits::claimFor($r10) === null && PayCredits::claimFor($r1) === null);

/* ================================================================== */
echo "\n-- C the ground-staff (crew) chalani link\n";
$CD = date('Y-m-d', strtotime(todayISO() . ' +3 days'));
Seats::schedule((int) $route['id'], $CD);
$crewB = null;
foreach ([['U36', 'U34'], ['U32', 'U30'], ['U28', 'U26'], ['L36', 'L34'], ['L32', 'L30'], ['U24', 'U22']] as $pair) {
    try {
        $rs = BookingService::create(['routeId' => (int) $route['id'], 'travelDate' => $CD, 'seats' => $pair,
            'passengers' => [['name' => 'ZZTEST Crew Ram', 'age' => 40, 'gender' => 'Male'], ['name' => 'ZZTEST Crew Sita', 'age' => 38, 'gender' => 'Female']],
            'contact' => ['phone' => FP1_PHONE], 'bookingMode' => 'sharing', 'paymentMethod' => 'upi', 'isCod' => false, 'boarding' => '']);
        $crewB = Database::fetch('SELECT * FROM bookings WHERE pnr = :p', ['p' => $rs['pnr']]);
        break;
    } catch (Throwable $e) {
        continue;
    }
}
if ($crewB === null) {
    check('C a booking on ' . $CD . ' for the crew page', false, 'no free seat pair');
} else {
    setKeep('chalani_crew_on', '1', 'bool', 'chalani');
    setKeep('chalani_public_on', '1', 'bool', 'chalani');
    setKeep('chalani_money_strip_on', '1', 'bool', 'reports');
    $ck = OpsHub::crewKey();
    $pk = OpsHub::publicKey();
    Database::update('bookings', ['contact_country_code' => null], 'id = :i', ['i' => (int) $crewB['id']]);
    [$crewHtml, $crewCode] = child(['script' => '/chalani-live.php', 'get' => ['c' => $ck, 'd' => $CD]]);
    check('C ?c=<crew key> -> 200 "Ground Staff Chalani"', $crewCode === 200 && str_contains($crewHtml, 'Ground Staff Chalani'), 'HTTP ' . $crewCode . ' ' . substr($crewHtml, 0, 300));
    check('C no country saved on the booking: the bare number to call (never a guessed +91) and BOTH WhatsApp codes', str_contains($crewHtml, 'href="tel:' . FP1_PHONE . '"')
        && !str_contains($crewHtml, 'tel:+91' . FP1_PHONE) && str_contains($crewHtml, 'href="https://wa.me/977' . FP1_PHONE . '"') && str_contains($crewHtml, 'href="https://wa.me/91' . FP1_PHONE . '"'));
    check('C every passenger named (Sita ♀ with her seat)', str_contains($crewHtml, 'ZZTEST Crew Sita ♀ (') && str_contains($crewHtml, 'ZZTEST Crew Ram ('));
    check('C the day total and the money strip (cash / online / due)', str_contains($crewHtml, 'aria-label="Day total"') && str_contains($crewHtml, 'नगद · Cash') && str_contains($crewHtml, 'ड्यू बाँकी · Due'));
    check('C the day links keep the crew key: the day before yesterday .. +3 days (6), never ?k=', substr_count($crewHtml, '?c=' . $ck . '&amp;d=') === 6 && !str_contains($crewHtml, '?k=')
        && str_contains($crewHtml, '&amp;d=' . date('Y-m-d', strtotime(todayISO() . ' -2 days')) . '"') && str_contains($crewHtml, 'अस्ति'));
    check('C a crew open is counted in its own bucket (Bus Control shows how widely the link is opened)',
        (int) Database::scalar("SELECT COUNT(*) FROM rate_limits WHERE bucket = 'chalani_crew' AND identifier = :i", ['i' => FP1_IP], 0) === 1);
    Database::update('bookings', ['contact_country_code' => '977'], 'id = :i', ['i' => (int) $crewB['id']]);
    [$crewNp] = child(['script' => '/chalani-live.php', 'get' => ['c' => $ck, 'd' => $CD]]);
    check('C country 977 saved: +977 to call, one WhatsApp link', str_contains($crewNp, 'href="tel:+977' . FP1_PHONE . '"') && str_contains($crewNp, 'href="https://wa.me/977' . FP1_PHONE . '"')
        && !str_contains($crewNp, 'wa.me/91' . FP1_PHONE));
    [$pubHtml, $pubCode] = child(['script' => '/chalani-live.php', 'get' => ['k' => $pk, 'd' => $CD]]);
    check('C ?k= agents\' copy: the number is masked and appears NOWHERE in full, no money strip, no names list', $pubCode === 200 && str_contains($pubHtml, '90•••••101')
        && !str_contains($pubHtml, FP1_PHONE) && !str_contains($pubHtml, 'नगद · Cash') && !str_contains($pubHtml, 'Ground Staff') && !str_contains($pubHtml, 'ZZTEST Crew Sita ♀ ('),
        'HTTP ' . $pubCode);
    [, $wrongCode] = child(['script' => '/chalani-live.php', 'get' => ['c' => 'wrong-' . $ck]]);
    [, $pubAsCrew] = child(['script' => '/chalani-live.php', 'get' => ['c' => $pk]]);
    [, $bothCode] = child(['script' => '/chalani-live.php', 'get' => ['k' => $pk, 'c' => 'wrong-' . $ck]]);
    check('C a wrong crew key -> 404; the public key is not a crew key; a wrong ?c= beside a RIGHT ?k= is still a bad key (404)', $wrongCode === 404 && $pubAsCrew === 404 && $bothCode === 404,
        "$wrongCode $pubAsCrew $bothCode");
    [$farHtml, $farCode] = child(['script' => '/chalani-live.php', 'get' => ['c' => $ck, 'd' => date('Y-m-d', strtotime(todayISO() . ' +10 days'))]]);
    check('C a date past +3 days on the crew copy opens today instead, and says so', $farCode === 200 && str_contains($farHtml, formatDate(todayISO(), 'l, j F Y'))
        && str_contains($farHtml, 'This date is outside this link'));
    $d2 = date('Y-m-d', strtotime(todayISO() . ' -2 days'));
    [$oldHtml, $oldCode] = child(['script' => '/chalani-live.php', 'get' => ['c' => $ck, 'd' => $d2]]);
    check('C the day before yesterday opens (a bus arrives two days after it leaves), no notice', $oldCode === 200 && str_contains($oldHtml, formatDate($d2, 'l, j F Y'))
        && !str_contains($oldHtml, 'This date is outside this link'));
    setKeep('chalani_crew_on', '0', 'bool', 'chalani');
    [, $offCode] = child(['script' => '/chalani-live.php', 'get' => ['c' => $ck]]);
    check('C crew link switched off -> 404', $offCode === 404);
    setKeep('chalani_crew_on', '1', 'bool', 'chalani');
    $old = OpsHub::crewKey();
    OpsHub::rotateCrewKey(0);
    Settings::flush();
    [, $rotCode] = child(['script' => '/chalani-live.php', 'get' => ['c' => $old]]);
    check('C "New link" -> the old crew link shows nothing (404); the key never changes by itself', $rotCode === 404 && OpsHub::crewKey(false) !== $old && OpsHub::crewKey(false) === OpsHub::crewKey());
}

/* ================================================================== */
echo "\n-- A admin pages\n";
$boss = Database::fetch("SELECT id FROM admins WHERE role = 'superadmin' AND is_active = 1 ORDER BY id LIMIT 1");
[$bcHtml, $bcCode] = child(['script' => '/admin/bus-control.php', 'admin' => (int) $boss['id'], 'get' => ['tab' => 'link']]);
check('A Bus Control -> Share link (super-admin): the crew card with its link, WhatsApp share, its own switch / New link and the "opened from N addresses" line',
    $bcCode === 200 && str_contains($bcHtml, 'id="crewLink"') && str_contains($bcHtml, 'chalani-live.php?c=' . OpsHub::crewKey(false)) && str_contains($bcHtml, 'value="crew_toggle"')
    && str_contains($bcHtml, 'value="crew_new"') && str_contains($bcHtml, 'addresses in the last 24 h'), 'HTTP ' . $bcCode);
$agent = Database::fetch("SELECT id FROM admins WHERE role = 'agent' AND is_active = 1 ORDER BY id LIMIT 1");
if ($agent === null) {
    skip('A agent logins', 'no agent login on the test DB');
} else {
    unsetKeep('chalani_link_agent_block_on');   // the default: agents have no Share-link tab at all
    [$bcA, $bcACode] = child(['script' => '/admin/bus-control.php', 'admin' => (int) $agent['id'], 'get' => ['tab' => 'link']]);
    check('A agent, link tab blocked (default): the page opens (200), no Share-link tab, no crew link', $bcACode === 200 && !str_contains($bcA, 'id="pubLink"')
        && !str_contains($bcA, 'id="crewLink"') && !str_contains($bcA, 'chalani-live.php?c='), 'HTTP ' . $bcACode);
    setKeep('chalani_link_agent_block_on', '0', 'bool', 'chalani');   // agents get their masked link back - the crew card must still stay away
    [$bcA2, $bcA2Code] = child(['script' => '/admin/bus-control.php', 'admin' => (int) $agent['id'], 'get' => ['tab' => 'link']]);
    check('A agent, link tab open: reaches Share link (the masked public link is there) but NEVER the crew card / crew key', $bcA2Code === 200 && str_contains($bcA2, 'id="pubLink"')
        && !str_contains($bcA2, 'id="crewLink"') && !str_contains($bcA2, 'chalani-live.php?c=') && !str_contains($bcA2, OpsHub::crewKey(false)), 'HTTP ' . $bcA2Code);
    $keyWas = OpsHub::crewKey(false);
    child(['script' => '/admin/bus-control.php', 'admin' => (int) $agent['id'], 'get' => ['tab' => 'link'], 'post' => ['act' => 'crew_new', 'date' => todayISO()]]);
    child(['script' => '/admin/bus-control.php', 'admin' => (int) $agent['id'], 'get' => ['tab' => 'link'], 'post' => ['act' => 'crew_toggle', 'date' => todayISO()]]);
    Settings::flush();
    check('A an agent\'s POST of crew_new / crew_toggle is refused: the key and the switch are unchanged', OpsHub::crewKey(false) === $keyWas && OpsHub::crewOn() === true);
    unsetKeep('chalani_link_agent_block_on');
}
$keyWas = OpsHub::crewKey(false);
[, $rotPost] = child(['script' => '/admin/bus-control.php', 'admin' => (int) $boss['id'], 'get' => ['tab' => 'link'], 'post' => ['act' => 'crew_new', 'date' => todayISO()]]);
Settings::flush();
check('A the super-admin\'s "New link" POST changes the crew key (a fresh 32-character key)', OpsHub::crewKey(false) !== $keyWas && strlen(OpsHub::crewKey(false)) === 32, 'HTTP ' . $rotPost);

/* Settings: link keys are not configuration */
$keyNow = OpsHub::crewKey(false);
[$stHtml, $stCode] = child(['script' => '/admin/settings.php', 'admin' => (int) $boss['id']]);
check('A Settings: the link keys are not drawn (no input, the key itself nowhere on the page)', $stCode === 200 && !str_contains($stHtml, 's[chalani_crew_key]')
    && !str_contains($stHtml, 's[chalani_public_key]') && !str_contains($stHtml, $keyNow) && str_contains($stHtml, 'name="s['), 'HTTP ' . $stCode);
child(['script' => '/admin/settings.php', 'admin' => (int) $boss['id'], 'post' => ['s' => ['chalani_crew_key' => $keyWas, 'chalani_public_key' => 'short']]]);
child(['script' => '/admin/settings.php', 'admin' => (int) $boss['id'], 'post' => ['_boolkeys' => 'chalani_crew_key,chalani_public_key']]);   // the checkbox list is no way in either
Settings::flush();
check('A Settings: a stale Save posting an old crew key / a short public key changes neither', OpsHub::crewKey(false) === $keyNow && OpsHub::publicKey(false) !== 'short');

/* Payment Management: the Fonepay quick-add */
[$pcHtml, $pcCode] = child(['script' => '/admin/payment-center.php', 'admin' => (int) $boss['id'], 'get' => ['tab' => 'np']]);
$qa = (string) strstr((string) substr($pcHtml, (int) strpos($pcHtml, 'id="pc-fonepay"')), '</details>', true);
check('A Payment Management (Nepal tab): the Fonepay quick-add form posts acct_add_pw for NP with DKIM fonepay.com, sender noreply@fonepay.com and blank digits',
    $pcCode === 200 && str_contains($pcHtml, 'id="pc-fonepay"') && str_contains($qa, 'name="act" value="acct_add_pw"') && str_contains($qa, 'name="country" value="NP"')
    && str_contains($qa, 'name="dkim_domain" value="fonepay.com"') && str_contains($qa, 'name="senders" value="noreply@fonepay.com"') && str_contains($qa, 'name="account_hint" value=""'), 'HTTP ' . $pcCode);
check('A the suite\'s Fonepay box shows as Fonepay ("To: यही Gmail", no account digits asked)', str_contains($pcHtml, '<b>Fonepay</b>: To: यही Gmail'));
[$pcIn] = child(['script' => '/admin/payment-center.php', 'admin' => (int) $boss['id'], 'get' => ['tab' => 'in']]);
check('A the India tab has no Fonepay quick-add', !str_contains($pcIn, 'id="pc-fonepay"'));
$inBox = BankMailAccounts::save(['country' => 'IN', 'email' => 'fp1inbox' . $tag . '@' . FP1_DOM, 'method' => 'app_password', 'senders' => '', 'dkim_domain' => 'fp1bank.test', 'account_hint' => '1234'], 0);
[$edHtml] = child(['script' => '/admin/payment-center.php', 'admin' => (int) $boss['id'], 'get' => ['tab' => 'in'],
    'post' => ['act' => 'acct_edit', 'tab' => 'in', 'id' => $inBox, 'label' => '', 'senders' => 'noreply@fonepay.com', 'dkim_domain' => 'fonepay.com', 'account_hint' => '']]);
check('A Edit on an India box refuses DKIM fonepay.com too (the box keeps its rules)', str_contains($edHtml, 'add a Fonepay Gmail on the Nepal tab')
    && (string) (BankMailAccounts::get($inBox)['dkim_domain'] ?? '') === 'fp1bank.test');
if ($sodiumArgs === null) {
    skip('A quick-add POST', 'ext-sodium is not available: an app password cannot be sealed here');
} else {
    $addMail = 'fp1add' . $tag . '@' . FP1_DOM;
    $post = ['act' => 'acct_add_pw', 'tab' => 'np', 'country' => 'NP', 'dkim_domain' => 'fonepay.com', 'senders' => 'noreply@fonepay.com', 'account_hint' => '',
        'email' => $addMail, 'app_password' => 'abcd efgh ijkl mnop'];
    [$addHtml, $addCode] = child(['script' => '/admin/payment-center.php', 'admin' => (int) $boss['id'], 'get' => ['tab' => 'np'], 'post' => $post], $sodiumArgs);
    $added = Database::fetch('SELECT * FROM bank_mail_accounts WHERE email = :e', ['e' => $addMail]);
    check('A POST the quick-add: a READY Fonepay box (to-the-box, no digits stored, the app password sealed - never plain)', $addCode === 200 && $added !== null
        && BankMailAccounts::isReady($added) && BankMailAccounts::isToBox($added) && ($added['account_hint'] === null || (string) $added['account_hint'] === '')
        && (string) $added['senders'] === 'noreply@fonepay.com' && (string) $added['secret_enc'] !== '' && !str_contains((string) $added['secret_enc'], 'abcdefghijklmnop'),
        'HTTP ' . $addCode . ' ' . json_encode(array_diff_key((array) $added, ['secret_enc' => 1])));
    /* the same Gmail again with OTHER rules (the generic form: Global IME) must not replace the box */
    [$ovHtml] = child(['script' => '/admin/payment-center.php', 'admin' => (int) $boss['id'], 'get' => ['tab' => 'np'],
        'post' => ['act' => 'acct_add_pw', 'tab' => 'np', 'country' => 'NP', 'dkim_domain' => 'gibl.com.np', 'senders' => '', 'account_hint' => '9012', 'email' => $addMail, 'app_password' => 'abcd efgh ijkl mnop']], $sodiumArgs);
    $after = Database::fetch('SELECT * FROM bank_mail_accounts WHERE email = :e', ['e' => $addMail]);
    check('A adding the same Gmail with other rules is refused - the box keeps its rules (no silent overwrite)', $after !== null && (string) $after['dkim_domain'] === 'fonepay.com'
        && ($after['account_hint'] === null || (string) $after['account_hint'] === '') && str_contains($ovHtml, 'this Gmail is already a box with other rules'));
    /* a Fonepay Gmail on the India tab */
    $inMail = 'fp1in' . $tag . '@' . FP1_DOM;
    [$inHtml] = child(['script' => '/admin/payment-center.php', 'admin' => (int) $boss['id'], 'get' => ['tab' => 'in'],
        'post' => ['act' => 'acct_add_pw', 'tab' => 'in', 'country' => 'IN', 'dkim_domain' => 'fonepay.com', 'senders' => 'noreply@fonepay.com', 'account_hint' => '', 'email' => $inMail, 'app_password' => 'abcd efgh ijkl mnop']], $sodiumArgs);
    check('A a Fonepay Gmail on the India tab is refused (Fonepay money is NPR)', !Database::exists('SELECT 1 FROM bank_mail_accounts WHERE email = :e', ['e' => $inMail])
        && str_contains($inHtml, 'add a Fonepay Gmail on the Nepal tab'));
}

/* the cron: waiting Fonepay matches are released on every run - also while no box is active */
$cronSrc = (string) file_get_contents($ROOT . '/cron/bank-mail.php');
check('A cron/bank-mail.php releases waiting Fonepay matches (PayCredits::releaseWaiting) BEFORE the "no active box" exit, and reports it',
    str_contains($cronSrc, 'PayCredits::releaseWaiting()') && strpos($cronSrc, 'PayCredits::releaseWaiting()') < strpos($cronSrc, 'BankMail::anythingToRun()')
    && substr_count($cronSrc, "'released'") === 2);

echo "\n  $pass passed, $fail failed\n";
exit($fail > 0 ? 1 : 0);
