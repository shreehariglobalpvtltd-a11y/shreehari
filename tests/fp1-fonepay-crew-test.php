<?php
/**
 * =====================================================================
 *  fp1-fonepay-crew-test.php — Fonepay Gmail alerts auto-accepted by the
 *  customer's own RRN, and the ground-staff (crew) live chalani link
 *  (1 Dec 2026, fp1).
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
 *   B  BankMailAccounts: a fonepay.com box is ready with no account digits (isToBox), a
 *      Global IME box still is not; mailbox() folds Gmail dots / +tag / googlemail
 *   T  toBoxWhy reasons; refSame / refKey / isSystemRef matrix
 *   E  end to end on shari_test (a Fonepay box, real bookings, BankMail::handle):
 *      claim first -> PAID (match_kind ref, GIME- proof verified, chalani "Gmail Auto");
 *      auto switch off -> a 'ref' suggestion whose page view shows "To:" ✓ and can confirm;
 *      alert first (amount-only suggestion / several-bookings unmatched) -> the claim
 *      re-checks it -> PAID; money that came BEFORE the booking, To: another address,
 *      h= without to, two bookings with one RRN, a wrong amount -> a person; amount-only
 *      never auto; pay_bankmail_claim_ref_on = 0 -> amount-only as before
 *   C  chalani-live.php?c=<crew key>: "Ground Staff Chalani", full phone tap-to-call +
 *      WhatsApp, every name, the day total and the money strip; ?k= public copy still
 *      masked, no money; wrong c -> 404; crew switched off -> 404; crew days -1 .. +3
 *   A  admin/bus-control.php Share link: the crew card for the office, never for an agent;
 *      admin/payment-center.php: the Fonepay quick-add form on the Nepal tab
 *
 *    php -c .claude/php-dev.ini tests/fp1-fonepay-crew-test.php
 *  Creates its own bookings (phone 9000019101), boxes (…@fp1test.example) and removes them,
 *  their credits, logs, bells, audit rows, rate-limit rows and the settings it touched.
 * =====================================================================
 */
declare(strict_types=1);
if (PHP_SAPI !== 'cli') { http_response_code(403); exit('CLI only.'); }

$ROOT = dirname(__DIR__);
const FP1_PHONE = '9000019101';
const FP1_DOM   = 'fp1test.example';
const FP1_IP    = '203.0.113.91';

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

$pass = 0; $fail = 0;
function check(string $l, bool $ok, string $extra = ''): void {
    global $pass, $fail;
    if ($ok) { $pass++; echo "  PASS  $l\n"; } else { $fail++; echo "  FAIL  $l" . ($extra !== '' ? ' — ' . mb_substr($extra, 0, 900) : '') . "\n"; }
}
$keep = [];
function setKeep(string $k, string $v, string $t = 'string', string $g = 'payments'): void {
    global $keep;
    if (!array_key_exists($k, $keep)) { $keep[$k] = Database::fetch('SELECT * FROM settings WHERE skey = :k', ['k' => $k]); }
    Settings::set($k, $v, $t, $g, false);
    Settings::flush();
}
function unsetKeep(string $k): void {
    global $keep;
    if (!array_key_exists($k, $keep)) { $keep[$k] = Database::fetch('SELECT * FROM settings WHERE skey = :k', ['k' => $k]); }
    Database::delete('settings', 'skey = :k', ['k' => $k]);
    Settings::flush();
}
$rrns = [];
$bellFloor  = (int) Database::scalar('SELECT COALESCE(MAX(id), 0) FROM notifications', [], 0);
$auditFloor = (int) Database::scalar('SELECT COALESCE(MAX(id), 0) FROM audit_logs', [], 0);
function cleanup(): void {
    global $keep, $rrns, $bellFloor, $auditFloor;
    foreach (Database::fetchAll('SELECT id, pnr FROM bookings WHERE contact_phone = :p', ['p' => FP1_PHONE]) as $r) {
        foreach (glob(TICKET_PATH . '/ticket_' . $r['pnr'] . '*') ?: [] as $f) { @unlink($f); }
        foreach (['booking_collections', 'agent_ledger', 'pay_events', 'payment_reviews', 'notifications', 'payment_screenshots', 'payments'] as $t) {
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
        foreach (Database::fetchAll('SELECT id FROM bank_credits WHERE mail_account_id = :a', ['a' => $aid]) as $c) {
            try { Database::run("DELETE FROM audit_logs WHERE entity_type = 'bank_credit' AND entity_id = :i", ['i' => (string) $c['id']]); } catch (Throwable $e) {}
        }
        try { Database::run('DELETE FROM bank_credits WHERE mail_account_id = :a', ['a' => $aid]); } catch (Throwable $e) {}
        try { Database::run('DELETE FROM bank_mail_log WHERE account_id = :a', ['a' => $aid]); } catch (Throwable $e) {}
        try { Database::run('DELETE FROM bank_mail_accounts WHERE id = :a', ['a' => $aid]); } catch (Throwable $e) {}
    }
    foreach ($rrns as $t) {
        try { Database::run('DELETE FROM bank_credits WHERE txn_id = :t', ['t' => $t]); } catch (Throwable $e) {}
    }
    try { Database::run("DELETE FROM notifications WHERE id > :f AND (title LIKE 'Bank credit needs a person%' OR title LIKE 'बैंक इमेल:%' OR title LIKE 'Auto-confirmed%' OR title LIKE '%Payment proof%')", ['f' => $bellFloor]); } catch (Throwable $e) {}
    try { Database::run("DELETE FROM audit_logs WHERE id > :f AND (action LIKE 'chalani.crew%' OR action LIKE 'bank_mail.%' OR action = 'payment.auto_confirmed')", ['f' => $auditFloor]); } catch (Throwable $e) {}
    try { Database::run('DELETE FROM rate_limits WHERE identifier = :i', ['i' => FP1_IP]); } catch (Throwable $e) {}
    foreach ($keep as $k => $row) {
        Database::delete('settings', 'skey = :k', ['k' => $k]);
        if ($row !== null) { try { Database::insert('settings', $row); } catch (Throwable $e) {} }
    }
    $keep = [];
    Settings::flush();
}
register_shutdown_function('cleanup');

function child(array $cfg): array
{
    global $ROOT;
    $ini = php_ini_loaded_file();
    $cmd = [PHP_BINARY];
    if ($ini) { $cmd[] = '-c'; $cmd[] = $ini; }
    array_push($cmd, __FILE__, '--page', base64_encode((string) json_encode($cfg)));
    $p = proc_open($cmd, [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes, $ROOT);
    if (!is_resource($p)) { return ['', 0]; }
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
foreach (['chalani_public_key', 'chalani_public_on', 'chalani_crew_key', 'chalani_crew_on', 'chalani_money_strip_on'] as $k) {
    $keep[$k] = Database::fetch('SELECT * FROM settings WHERE skey = :k', ['k' => $k]);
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
            return $r;
        }
    }
    throw new RuntimeException('no free RRN');
};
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
        . '<p style="color:#212121;font-size:14px">Received Rs.' . $o['amt'] . ' from N/A for RRN ' . $o['rrn'] . ', My. Download: onelink.to/s4a5mj Watch: https://bit.ly/BizAppTutorial   </div>'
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

/* ================================================================== */
echo "\n-- B box rules\n";
$fpBox = ['dkim_domain' => 'fonepay.com', 'account_hint' => '', 'senders' => 'noreply@fonepay.com', 'email' => $BOX];
$gimeBox = ['dkim_domain' => 'gibl.com.np', 'account_hint' => '', 'senders' => '', 'email' => $BOX];
check('B a fonepay.com box is ready with no account digits (isToBox); a Global IME box with no digits is not',
    BankMailAccounts::isToBox($fpBox) && BankMailAccounts::isReady($fpBox) && !BankMailAccounts::isToBox($gimeBox) && !BankMailAccounts::isReady($gimeBox)
    && BankMailAccounts::isToBox(['dkim_domain' => 'mail.fonepay.com']) && !BankMailAccounts::isToBox(['dkim_domain' => 'notfonepay.com']));
check('B mailbox(): Gmail dots / +tag / googlemail fold to one inbox; other domains only lower-case',
    BankMailAccounts::mailbox('S.Hari.Global+fp@GoogleMail.com') === 'shariglobal@gmail.com' && BankMailAccounts::mailbox('a.b+c@Example.com') === 'a.b+c@example.com'
    && BankMailAccounts::mailbox('nobody') === '');

/* ================================================================== */
echo "\n-- T reasons and references\n";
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

/* ================================================================== */
echo "\n-- E end to end (a Fonepay box, real bookings)\n";
cleanup();   // the leftovers of a killed earlier run
foreach (['whatsapp_notify_customer' => '0', 'whatsapp_notify_admin' => '0', 'email_enabled' => '0'] as $k => $v) { setKeep($k, $v, 'bool'); }
setKeep('npr_per_inr', '1.6', 'float');
unsetKeep('pay_bankmail_claim_ref_on');
foreach (['chalani_public_key', 'chalani_public_on', 'chalani_crew_key', 'chalani_crew_on', 'chalani_money_strip_on'] as $k) {
    $keep[$k] = Database::fetch('SELECT * FROM settings WHERE skey = :k', ['k' => $k]);
}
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
$seatList = array_merge(array_map(static fn(int $n): string => 'L' . $n, range(12, 36, 2)), array_map(static fn(int $n): string => 'U' . $n, range(2, 36, 2)));   // L2-L10: women-reserved
$uniq = static function (): float {
    for ($k = 0; $k < 60; $k++) {
        $v = (float) random_int(3001, 9899) + random_int(1, 98) / 100;
        if (!Database::exists('SELECT 1 FROM bookings WHERE ABS(total_amount - :v) < 0.005 OR ABS(ROUND(total_amount * 1.6) - :w) < 1', ['v' => $v, 'w' => round($v * 1.6)])) { return $v; }
    }
    return 7777.77;
};
$mk = static function (?float $total = null) use ($route, $TD, &$seatList, $uniq): array {
    $res = BookingService::create(['routeId' => (int) $route['id'], 'travelDate' => $TD, 'seats' => [(string) array_shift($seatList)],
        'passengers' => [['name' => 'ZZTEST fp1 Fonepay', 'age' => 30, 'gender' => 'Male']],
        'contact' => ['phone' => FP1_PHONE], 'bookingMode' => 'sharing', 'paymentMethod' => 'upi', 'isCod' => false, 'boarding' => '']);
    Database::update('bookings', ['total_amount' => $total ?? $uniq()], 'pnr = :p', ['p' => $res['pnr']]);
    return Database::fetch('SELECT * FROM bookings WHERE pnr = :p', ['p' => $res['pnr']]);
};
$nprOf  = static fn(array $b): string => number_format(round((float) $b['total_amount'] * 1.6), 1, '.', '');
$status = static fn(array $b): string => (string) Database::scalar('SELECT status FROM bookings WHERE id = :i', ['i' => (int) $b['id']], '');
$credit = static fn(string $txn): ?array => Database::fetch('SELECT * FROM bank_credits WHERE txn_id = :t ORDER BY id DESC LIMIT 1', ['t' => $txn]);
$claim  = static fn(array $b, string $ref): array => BookingService::submitPaymentProof((string) $b['pnr'], ['utr' => $ref, 'method' => 'esewa', 'payerName' => 'ZZTEST fp1']);
$handle = static function (string $raw) use ($aid): array {
    $res = ['seen' => 0, 'credits' => 0, 'new' => 0, 'duplicates' => 0, 'debits' => 0, 'other' => 0, 'confirmed' => 0, 'suggested' => 0, 'unmatched' => 0, 'failed' => 0];
    BankMail::handle($raw, $res, BankMailAccounts::get($aid), 'uid:' . random_int(1000, 999999));
    return $res;
};
$lastLog = static fn(): string => (string) Database::scalar('SELECT outcome FROM bank_mail_log WHERE account_id = :a ORDER BY id DESC LIMIT 1', ['a' => $aid], '');
$autoOn = static function (bool $on): void {
    if ($on) { setKeep('pay_bankmail_autoconfirm_on', '1', 'bool'); setKeep('bankmail_on', '1', 'bool'); }
    else { unsetKeep('pay_bankmail_autoconfirm_on'); setKeep('bankmail_on', '0', 'bool'); }
};

/* E1: claim first, auto switches ON -> PAID */
$autoOn(true);
$b1 = $mk(); $r1 = $newRrn();
$claim($b1, 'RRN ' . $r1);
$res1 = $handle($fpMail(['amt' => $nprOf($b1), 'rrn' => $r1]));
$c1 = $credit($r1);
$pay1 = Database::fetch("SELECT * FROM payments WHERE booking_id = :b ORDER BY id DESC LIMIT 1", ['b' => (int) $b1['id']]);
check('E1 claim "RRN …" first, then the Fonepay alert (switches ON) -> booking confirmed, credit matched kind "ref", To: mark stored, log "confirmed"',
    $res1['confirmed'] === 1 && $status($b1) === 'confirmed' && $c1 !== null && (string) $c1['state'] === 'matched' && (string) $c1['match_kind'] === 'ref'
    && !empty($c1['acted_at']) && (string) $c1['credit_account'] === BankMailAccounts::TO_BOX_MARK && $lastLog() === 'confirmed'
    && str_contains((string) $c1['note'], PayCredits::REF_NOTE), json_encode([$res1, $c1, $status($b1)], JSON_UNESCAPED_UNICODE));
check('E1 the proof is GIME-<RRN>, verified, NPR on the payment; chalani tick "PAID - Nepali online (Gmail Auto)"',
    $pay1 !== null && (string) $pay1['utr_number'] === 'GIME-' . $r1 && (string) $pay1['status'] === 'verified'
    && (string) Database::scalar('SELECT mode FROM booking_collections WHERE booking_id = :b', ['b' => (int) $b1['id']], '') === 'PAID - Nepali online (Gmail Auto)',
    json_encode($pay1, JSON_UNESCAPED_UNICODE));
$dup = $handle($fpMail(['amt' => $nprOf($b1), 'rrn' => $r1, 'mid' => (string) $c1['message_id']]));
check('E1 the same alert again is a replay - nothing changes', $dup['duplicates'] === 1 && $dup['confirmed'] === 0);

/* E2: auto-PAID off -> a 'ref' suggestion the page can confirm */
$autoOn(false);
$b2 = $mk(); $r2 = $newRrn();
$claim($b2, $r2);
$res2 = $handle($fpMail(['amt' => $nprOf($b2), 'rrn' => $r2]));
$c2 = $credit($r2);
$sv2 = $c2 !== null ? PayCredits::suggestionView($c2) : null;
$toChk = $sv2 !== null ? array_values(array_filter($sv2['checks'], static fn(array $x): bool => str_starts_with($x[0], 'To: '))) : [];
check('E2 auto-PAID off -> a suggestion kind "ref" (booking still pending), log "suggestion"', $res2['suggested'] === 1 && $c2 !== null && PayCredits::isSuggestion($c2)
    && (string) $c2['match_kind'] === 'ref' && (int) $c2['booking_id'] === (int) $b2['id'] && $status($b2) === 'pending' && $lastLog() === 'suggestion', json_encode([$res2, $c2], JSON_UNESCAPED_UNICODE));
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
$res3 = $handle($fpMail(['amt' => $nprOf($b3), 'rrn' => $r3]));
$c3 = $credit($r3);
check('E3 alert first, nobody sent its RRN yet -> amount-only suggestion for the one booking owing it (never auto)', $res3['suggested'] === 1 && $res3['confirmed'] === 0
    && $c3 !== null && (string) $c3['match_kind'] === 'amount' && $status($b3) === 'pending', json_encode([$res3, $c3], JSON_UNESCAPED_UNICODE));
$claim($b3, 'Fonepay RRN ' . substr($r3, 0, 4) . ' ' . substr($r3, 4));
$c3b = PayCredits::get((int) $c3['id']);
check('E3 the customer then sends "Fonepay RRN 1234 5678" -> the waiting credit is looked at again -> PAID, kind ref', $status($b3) === 'confirmed' && (string) $c3b['state'] === 'matched'
    && (string) $c3b['match_kind'] === 'ref' && !empty($c3b['acted_at']), json_encode([$c3b, $status($b3)], JSON_UNESCAPED_UNICODE));
/* E3b: several bookings owe the amount (unmatched) -> one of them sends the RRN -> PAID */
$u3 = $uniq();
$b3a = $mk($u3); $b3c = $mk($u3); $r3b = $newRrn();
$res3b = $handle($fpMail(['amt' => $nprOf($b3a), 'rrn' => $r3b]));
$c3c = $credit($r3b);
check('E3b two bookings owe the same amount -> unmatched (several)', $res3b['unmatched'] === 1 && $c3c !== null && (string) $c3c['state'] === 'unmatched'
    && str_contains((string) $c3c['note'], (string) $b3a['pnr']), json_encode($c3c, JSON_UNESCAPED_UNICODE));
$claim($b3c, $r3b);
check('E3b the second booking sends the RRN -> that one is PAID, the other stays pending', $status($b3c) === 'confirmed' && $status($b3a) === 'pending'
    && (string) (PayCredits::get((int) $c3c['id'])['match_kind'] ?? '') === 'ref');

/* E4: money that came BEFORE the booking was made */
$b4 = $mk(); $r4 = $newRrn();
$claim($b4, $r4);
$res4 = $handle($fpMail(['amt' => $nprOf($b4), 'rrn' => $r4, 'date' => date('D, d M Y H:i:s O', time() - 7200)]));
$c4 = $credit($r4);
check('E4 the alert is 2 h older than the booking (an old payment\'s RRN) -> a person, booking pending', $res4['confirmed'] === 0 && $c4 !== null && (string) $c4['state'] === 'unmatched'
    && str_contains((string) $c4['note'], 'came before this booking') && $status($b4) === 'pending', json_encode($c4, JSON_UNESCAPED_UNICODE));

/* E5: addressed To: another Gmail (a forwarded alert) */
$b5 = $mk(); $r5 = $newRrn();
$claim($b5, $r5);
$res5 = $handle($fpMail(['amt' => $nprOf($b5), 'rrn' => $r5, 'to' => 'other' . $tag . '@' . FP1_DOM]));
$c5 = $credit($r5);
check('E5 To: another address -> kept for a person with the reason, no To: mark, booking pending', $res5['confirmed'] === 0 && $c5 !== null && (string) $c5['state'] === 'unmatched'
    && str_contains((string) $c5['note'], 'not addressed to this Gmail') && (string) ($c5['credit_account'] ?? '') === '' && $status($b5) === 'pending', json_encode($c5, JSON_UNESCAPED_UNICODE));
$claim($b5, 'RRN ' . $r5);   // the customer sends it again: the re-check still refuses
$c5b = PayCredits::get((int) $c5['id']);
check('E5 a second claim re-checks it -> still refused ("not proved to be ours"), booking pending', $status($b5) === 'pending' && (string) $c5b['state'] === 'unmatched'
    && str_contains((string) $c5b['note'], 'not proved to be ours'), json_encode($c5b, JSON_UNESCAPED_UNICODE));

/* E6: the signature does not cover To: */
$b6 = $mk(); $r6 = $newRrn();
$claim($b6, $r6);
$res6 = $handle($fpMail(['amt' => $nprOf($b6), 'rrn' => $r6, 'h' => 'from:subject:date']));
$c6 = $credit($r6);
check('E6 h= without to -> kept for a person ("does not cover To:")', $res6['confirmed'] === 0 && $c6 !== null && str_contains((string) $c6['note'], 'does not cover To:') && $status($b6) === 'pending');

/* E7: two bookings sent one RRN */
$b7a = $mk(); $b7b = $mk(); $r7 = $newRrn();
$claim($b7a, $r7); $claim($b7b, 'RRN ' . $r7);
$res7 = $handle($fpMail(['amt' => $nprOf($b7a), 'rrn' => $r7]));
$c7 = $credit($r7);
check('E7 two bookings claimed the same RRN -> a person chooses (several bookings), both pending', $res7['confirmed'] === 0 && $c7 !== null && str_contains((string) $c7['note'], 'several bookings')
    && $status($b7a) === 'pending' && $status($b7b) === 'pending', json_encode($c7, JSON_UNESCAPED_UNICODE));

/* E8: the right RRN, the wrong amount */
$b8 = $mk(); $r8 = $newRrn();
$claim($b8, $r8);
$res8 = $handle($fpMail(['amt' => number_format(round((float) $b8['total_amount'] * 1.6) - 100, 1, '.', ''), 'rrn' => $r8]));
$c8 = $credit($r8);
check('E8 RRN matches, amount 100 short -> a person ("Amount …"), booking pending', $res8['confirmed'] === 0 && $c8 !== null && str_starts_with((string) $c8['note'], 'Amount ') && $status($b8) === 'pending');

/* E9: pay_bankmail_claim_ref_on = 0 -> the amount-only suggestion as before */
setKeep('pay_bankmail_claim_ref_on', '0', 'bool');
$b9 = $mk(); $r9 = $newRrn();
$claim($b9, $r9);
$res9 = $handle($fpMail(['amt' => $nprOf($b9), 'rrn' => $r9]));
$c9 = $credit($r9);
check('E9 claim match switched off -> amount-only suggestion, never auto', $res9['confirmed'] === 0 && $c9 !== null && (string) $c9['match_kind'] === 'amount' && $status($b9) === 'pending');
unsetKeep('pay_bankmail_claim_ref_on');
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
    Settings::set('chalani_crew_on', '1', 'bool', 'chalani'); Settings::set('chalani_public_on', '1', 'bool', 'chalani'); Settings::flush();
    $ck = OpsHub::crewKey();
    $pk = OpsHub::publicKey();
    [$crewHtml, $crewCode] = child(['script' => '/chalani-live.php', 'get' => ['c' => $ck, 'd' => $CD]]);
    check('C ?c=<crew key> -> 200 "Ground Staff Chalani"', $crewCode === 200 && str_contains($crewHtml, 'Ground Staff Chalani'), 'HTTP ' . $crewCode . ' ' . substr($crewHtml, 0, 300));
    check('C the full phone: tap to call +91 and WhatsApp', str_contains($crewHtml, 'href="tel:+91' . FP1_PHONE . '"') && str_contains($crewHtml, 'href="https://wa.me/91' . FP1_PHONE . '"'));
    check('C every passenger named (Sita ♀ with her seat)', str_contains($crewHtml, 'ZZTEST Crew Sita ♀ (') && str_contains($crewHtml, 'ZZTEST Crew Ram ('));
    check('C the day total and the money strip (cash / online / due)', str_contains($crewHtml, 'aria-label="Day total"') && str_contains($crewHtml, 'नगद · Cash') && str_contains($crewHtml, 'ड्यू बाँकी · Due'));
    check('C the day links keep the crew key, -1 .. +3 days only', substr_count($crewHtml, '?c=' . $ck . '&amp;d=') === 5 && !str_contains($crewHtml, '?k='));
    [$pubHtml, $pubCode] = child(['script' => '/chalani-live.php', 'get' => ['k' => $pk, 'd' => $CD]]);
    check('C ?k= agents\' copy: phone masked, no tel:, no money strip, no names list', $pubCode === 200 && str_contains($pubHtml, OpsHub::maskPhone(FP1_PHONE))
        && !str_contains($pubHtml, 'tel:+91' . FP1_PHONE) && !str_contains($pubHtml, 'नगद · Cash') && !str_contains($pubHtml, 'Ground Staff') && !str_contains($pubHtml, 'ZZTEST Crew Sita ♀ ('),
        'HTTP ' . $pubCode);
    [, $wrongCode] = child(['script' => '/chalani-live.php', 'get' => ['c' => 'wrong-' . $ck]]);
    [, $pubAsCrew] = child(['script' => '/chalani-live.php', 'get' => ['c' => $pk]]);
    check('C a wrong crew key -> 404; the public key is not a crew key', $wrongCode === 404 && $pubAsCrew === 404);
    [$farHtml, $farCode] = child(['script' => '/chalani-live.php', 'get' => ['c' => $ck, 'd' => date('Y-m-d', strtotime(todayISO() . ' +10 days'))]]);
    check('C a date past +3 days on the crew copy opens today instead', $farCode === 200 && str_contains($farHtml, formatDate(todayISO(), 'l, j F Y')));
    Settings::set('chalani_crew_on', '0', 'bool', 'chalani'); Settings::flush();
    [, $offCode] = child(['script' => '/chalani-live.php', 'get' => ['c' => $ck]]);
    check('C crew link switched off -> 404', $offCode === 404);
    Settings::set('chalani_crew_on', '1', 'bool', 'chalani'); Settings::flush();
    $old = OpsHub::crewKey();
    OpsHub::rotateCrewKey(0);
    [, $rotCode] = child(['script' => '/chalani-live.php', 'get' => ['c' => $old]]);
    check('C "New link" -> the old crew link shows nothing (404); the key never changes by itself', $rotCode === 404 && OpsHub::crewKey(false) !== $old && OpsHub::crewKey(false) === OpsHub::crewKey());
    check('C dialPhone: Nepal 977 kept, a placeholder / short number gives nothing', (OpsHub::dialPhone('9812345678', '977')['tel'] ?? '') === '+9779812345678'
        && OpsHub::dialPhone('0000000000') === null && OpsHub::dialPhone('12345') === null && (OpsHub::dialPhone('+91 90000 19101')['wa'] ?? '') === '919000019101');
}

/* ================================================================== */
echo "\n-- A admin pages\n";
$boss = Database::fetch("SELECT id FROM admins WHERE role = 'superadmin' AND is_active = 1 ORDER BY id LIMIT 1");
[$bcHtml, $bcCode] = child(['script' => '/admin/bus-control.php', 'admin' => (int) $boss['id'], 'get' => ['tab' => 'link']]);
check('A Bus Control -> Share link (super-admin): the crew card with its link, WhatsApp share and its own switch / New link',
    $bcCode === 200 && str_contains($bcHtml, 'id="crewLink"') && str_contains($bcHtml, 'chalani-live.php?c=' . OpsHub::crewKey(false)) && str_contains($bcHtml, 'value="crew_toggle"') && str_contains($bcHtml, 'value="crew_new"'),
    'HTTP ' . $bcCode);
$agent = Database::fetch("SELECT id FROM admins WHERE role = 'agent' AND is_active = 1 ORDER BY id LIMIT 1");
if ($agent === null) {
    echo "  SKIP  A no agent login on the test DB\n";
} else {
    [$bcA, $bcACode] = child(['script' => '/admin/bus-control.php', 'admin' => (int) $agent['id'], 'get' => ['tab' => 'link']]);
    check('A an agent login never sees the crew link', !str_contains($bcA, 'chalani-live.php?c=') && !str_contains($bcA, 'id="crewLink"'), 'HTTP ' . $bcACode);
}
$keep['pay_qr_legacy_imported'] ??= Database::fetch('SELECT * FROM settings WHERE skey = :k', ['k' => 'pay_qr_legacy_imported']);
[$pcHtml, $pcCode] = child(['script' => '/admin/payment-center.php', 'admin' => (int) $boss['id'], 'get' => ['tab' => 'np']]);
check('A Payment Management (Nepal tab): the Fonepay quick-add form (DKIM fonepay.com, sender noreply@fonepay.com, no digits) and the box shows "Fonepay"',
    $pcCode === 200 && str_contains($pcHtml, 'id="pc-fonepay"') && str_contains($pcHtml, 'name="dkim_domain" value="fonepay.com"') && str_contains($pcHtml, 'value="noreply@fonepay.com"')
    && str_contains($pcHtml, '<b>Fonepay</b>: To: यही Gmail'), 'HTTP ' . $pcCode);

echo "\n  $pass passed, $fail failed\n";
exit($fail > 0 ? 1 : 0);
