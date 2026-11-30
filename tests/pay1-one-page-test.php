<?php
/**
 * =====================================================================
 *  pay1-one-page-test.php — the ONE payment page (pay1, 30 Nov 2026).
 *  Owner: "sabai ticketing system .in ra .network eutai payment system
 *  page follow garos, main page jai bhaye ni, bank payment ma asar na
 *  paros". Every case runs over real HTTP (php -S, tests/pay1-lib.php)
 *  through the real bootstrap error handler - a warning would be a 500.
 *
 *   A  render: 14 fixtures (India / Nepal pending, proof sent, rejected,
 *      pay on boarding, claim sent, settled-then-raised, part-paid India /
 *      Nepal, paid, cancelled, expired, no upi_id, placeholder phone) x
 *      owner by k / owner by this browser / public / unverified name+mobile
 *      session / staff session, on .in and .network: data-state, the level,
 *      no key / card page / route for the public, Nepal first, no poll /
 *      clock where none belongs, no "/#/" on .network, paid -> ticket or
 *      "Back to desk"
 *   B  the one page and legacy pay.php carry the SAME pa / am / cu / tn / tr
 *      in every upi link, the same Nepal QR, payee and रू
 *   C  POST (multipart, PRG): proof -> 303 sent=1 (+ claimed amount only
 *      when sent), bad UTR 422 + the screenshot hint, screenshot alone ok,
 *      duplicate / agent-deposit UTR refused, pay-on-boarding claim on its
 *      cod_pending row only, rejected re-opened, paid -> 409, action=keep
 *      (owner 204 + clock moves, public / COD / staff refused, 21st = 429),
 *      switch off = the old handlers as before; round 2: the 409 words
 *      follow the state (expired / part-paid / paid), a refused correction
 *      never sits under the "checking" sheet, the method sent (eSewa /
 *      bank) is kept on a refusal and offered on a correction, the bank
 *      tab stores 'bank', English WhatsApp words, keep beacons and the
 *      proof never use up the per-PNR open limit
 *   D  smartpay.php without ?pg -> 302 /pay.php?<same query> before any
 *      limit; ?pg as owner = pg2's sheet; ?pg as a stranger = the attempt
 *      card only after a recent online attempt; pay.php switch on = 200
 *      (no upi:// 302), switch off = the same 302 as always
 *   E  rate limits: 31 opens of one PNR from one IP -> 429 card; 31 PNRs
 *      fine; a staff session never limited; PayEvents only for a visitor
 *   F  (PAY1_BASE_ROOT = a checkout of the base) switch OFF: pay.php and
 *      smartpay.php answer byte for byte as the base tree does
 *
 *    php -c .claude/php-dev.ini tests/pay1-one-page-test.php
 *  Rows: PNR SHG-2099-661xx, phones 90000661xx / 98000661xx; every row,
 *  setting and file it touched is restored at the end.
 * =====================================================================
 */
declare(strict_types=1);
if (PHP_SAPI !== 'cli') { http_response_code(403); exit('CLI only.'); }

define('SHG_APP', true);
require_once dirname(__DIR__) . '/includes/bootstrap.php';
if (!defined('DB_NAME') || DB_NAME !== 'shari_test') { echo "  SKIP  not shari_test\n"; exit(0); }
require_once INCLUDE_PATH . '/qr.php';
require_once INCLUDE_PATH . '/ticket.php';
require_once INCLUDE_PATH . '/booking.php';
require_once INCLUDE_PATH . '/payadapter.php';
require_once INCLUDE_PATH . '/payqr.php';
require_once INCLUDE_PATH . '/payintents.php';
require_once INCLUDE_PATH . '/paypage.php';
require_once __DIR__ . '/pay1-lib.php';

$pass = 0; $fail = 0;
function check(string $l, bool $ok, string $extra = ''): void {
    global $pass, $fail;
    if ($ok) { $pass++; echo "  PASS  $l\n"; } else { $fail++; echo "  FAIL  $l" . ($extra !== '' ? ' — ' . mb_substr($extra, 0, 500) : '') . "\n"; }
}
if (!function_exists('curl_init')) { echo "  SKIP  curl missing\n"; exit(0); }

const P1_PFX = 'SHG-2099-661';
const P1_IN  = 'pay1test@upi';
const P1_NM  = 'PAY1 TEST';

/* ---------- settings: the stored rows come back at the end ---------- */
$keep = [];
function p1set(string $k, string $v, string $t = 'string'): void {
    global $keep;
    if (!array_key_exists($k, $keep)) { $keep[$k] = Database::fetch('SELECT * FROM settings WHERE skey = :k', ['k' => $k]); }
    Settings::set($k, $v, $t, 'payments', false);
    Settings::flush();
}
$ids = [];
$srv = null; $base = null; $tmpFiles = [];
$agentDep = 0;
function p1_cleanup(): void {
    global $keep, $ids, $srv, $base, $tmpFiles, $agentDep;
    foreach ($ids as $b) {
        try {
            foreach (Database::fetchAll('SELECT file_path FROM payment_screenshots WHERE booking_id = :b', ['b' => $b]) as $f) { @unlink(UPLOAD_PATH . '/' . $f['file_path']); }
        } catch (Throwable $e) {}
        foreach (['payment_screenshots', 'payments', 'pay_events', 'pay_intents', 'notifications', 'message_logs', 'booking_legs', 'loyalty_transactions'] as $t) {
            try { Database::run("DELETE FROM $t WHERE booking_id = :b", ['b' => $b]); } catch (Throwable $e) {}
        }
        try { Database::run("DELETE FROM audit_logs WHERE entity_id IN (SELECT pnr FROM bookings WHERE id = :b)", ['b' => $b]); } catch (Throwable $e) {}
        Database::delete('bookings', 'id = :i', ['i' => $b]);
    }
    $ids = [];
    try { Database::run("DELETE FROM users WHERE phone LIKE '90000661%'"); } catch (Throwable $e) {}
    if ($agentDep > 0) { try { Database::delete('agent_deposits', 'id = :i', ['i' => $agentDep]); } catch (Throwable $e) {} $agentDep = 0; }
    try { Database::run("DELETE FROM rate_limits WHERE identifier LIKE '198.18.%' OR identifier LIKE '203.0.11%'"); } catch (Throwable $e) {}
    foreach ($keep as $k => $row) {
        if ($row === null) { try { Database::delete('settings', 'skey = :k', ['k' => $k]); } catch (Throwable $e) {} }
        else { try { Database::update('settings', ['svalue' => (string) $row['svalue'], 'stype' => (string) $row['stype'], 'sgroup' => (string) $row['sgroup'], 'is_public' => (int) $row['is_public']], 'skey = :k', ['k' => $k]); } catch (Throwable $e) {} }
    }
    $keep = [];
    Settings::flush();
    foreach ($tmpFiles as $f) { @unlink($f); }
    $tmpFiles = [];
    if ($srv instanceof Pay1Srv) { $srv->stop(); $srv = null; }
    if ($base instanceof Pay1Srv) { $base->stop(); $base = null; }
}
register_shutdown_function('p1_cleanup');
foreach (Database::fetchAll("SELECT id FROM bookings WHERE pnr LIKE 'SHG-2099-661%'") as $r) { $ids[] = (int) $r['id']; }
p1_cleanup();

p1set('pay_one_page_on', '0', 'bool');
p1set('pay_checkout_book_first_on', '0', 'bool');
p1set('upi_id', P1_IN);
p1set('upi_name', P1_NM);
p1set('esewa_id', 'pay1esewa');
p1set('nepal_esewa_id', '9800066100');
p1set('nepal_esewa_name', 'PAY1 NP');
p1set('payment_gateway', 'icici');
p1set('pay_app_chooser_on', '0', 'bool');
p1set('pay_nepal_chooser_on', '1', 'bool');
p1set('pay_pending_proof_on', '1', 'bool');
p1set('pay_claim_screenshot_on', '1', 'bool');
p1set('pay_upi_app_buttons', '1', 'bool');
p1set('split_pay_enabled', '1', 'bool');
p1set('company_whatsapp', '919000066199');
p1set('staff_domain', 'shreehariglobal.network');
p1set('bankapi_on', '0', 'bool');
p1set('booking_expiry_minutes', '120', 'int');
p1set('seat_hold_autorelease_on', '1', 'bool');
p1set('gateway_hold_extend_on', '1', 'bool');
p1set('bank_in_holder', 'PAY1 TEST CO');
p1set('bank_in_account', '000066100001');
p1set('bank_in_ifsc', 'PAYT0000661');
p1set('npr_per_inr', '1.6', 'float');
p1set('whatsapp_notify_customer', '0', 'bool');
p1set('whatsapp_notify_admin', '0', 'bool');
p1set('aisensy_mode', 'off');
p1set('sms_enabled', '0', 'bool');

/* ---------- fixtures ---------- */
$mk = static function (string $tail, array $extra = []) use (&$ids): array {
    $id = Database::insert('bookings', $extra + ['pnr' => P1_PFX . $tail, 'contact_phone' => '90000661' . $tail, 'contact_country_code' => '91',
        'status' => 'pending', 'total_amount' => 2200, 'source' => 'web', 'expires_at' => date('Y-m-d H:i:s', time() + 1500)]);
    $ids[] = (int) $id;
    $row = Database::fetch('SELECT * FROM bookings WHERE id = :i', ['i' => (int) $id]) ?? [];
    if ((string) ($row['status'] ?? '') === 'pending') {
        /* the money row every real booking gets at creation (BookingService::create): pending, no proof yet */
        Database::insert('payments', ['booking_id' => (int) $id, 'payment_ref' => 'P1T' . bin2hex(random_bytes(5)), 'method' => 'upi',
            'amount' => (float) $row['total_amount'], 'status' => 'pending']);
    }
    return $row;
};
$pay = static fn(array $b, array $f): int => (int) Database::insert('payments', $f + ['booking_id' => (int) $b['id'],
    'payment_ref' => 'P1T' . bin2hex(random_bytes(5)), 'method' => 'upi', 'amount' => (float) $b['total_amount'], 'status' => 'pending']);
$utrN = 0;
$utr  = static function () use (&$utrN): string { $utrN++; return '4466' . str_pad((string) (random_int(1000, 9999)), 4, '0') . str_pad((string) $utrN, 4, '0', STR_PAD_LEFT); };

$F = [];
$F['in']    = $mk('01');
$F['proof'] = $mk('02'); $pay($F['proof'], ['utr_number' => $utr()]);
$F['np']    = $mk('03', ['contact_phone' => '98000661' . '03', 'contact_country_code' => '977', 'fx_currency' => 'NPR', 'fx_total' => 3520, 'fx_rate' => 1.6]);
$F['rej']   = $mk('04', ['status' => 'rejected', 'expires_at' => null]); $pay($F['rej'], ['utr_number' => $utr(), 'status' => 'rejected']);
$F['board'] = $mk('05', ['status' => 'confirmed', 'is_cod' => 1, 'expires_at' => null]); $pay($F['board'], ['method' => 'cod', 'mode' => 'offline', 'status' => 'cod_pending']);
$F['bsent'] = $mk('06', ['status' => 'confirmed', 'is_cod' => 1, 'expires_at' => null]);
$pay($F['bsent'], ['method' => 'cod', 'mode' => 'utr', 'status' => 'cod_pending', 'utr_number' => $utr(), 'claimed_amount' => 2200, 'admin_note' => 'ONLINE CLAIM · UPI test']);
$F['raise'] = $mk('07', ['status' => 'confirmed', 'is_cod' => 1, 'total_amount' => 2400, 'expires_at' => null]); $pay($F['raise'], ['method' => 'cash', 'amount' => 2200, 'status' => 'verified']);
$F['part']  = $mk('08', ['status' => 'confirmed', 'expires_at' => null]); $pay($F['part'], ['amount' => 1000, 'status' => 'verified', 'utr_number' => $utr()]);
$F['partnp'] = $mk('09', ['status' => 'confirmed', 'expires_at' => null, 'contact_phone' => '98000661' . '09', 'contact_country_code' => '977', 'fx_currency' => 'NPR', 'fx_total' => 3520, 'fx_rate' => 1.6]);
$pay($F['partnp'], ['amount' => 1100, 'status' => 'verified', 'method' => 'esewa', 'utr_number' => $utr()]);
$F['paid']  = $mk('10', ['status' => 'confirmed', 'expires_at' => null]); $pay($F['paid'], ['status' => 'verified', 'utr_number' => $utr()]);
$F['canc']  = $mk('11', ['status' => 'cancelled', 'expires_at' => null]);
$F['exp']   = $mk('12', ['status' => 'expired', 'expires_at' => date('Y-m-d H:i:s', time() - 3600)]);
$F['noupi'] = $mk('13');
$F['ph']    = $mk('14', ['contact_phone' => '0000000000']);
/* a route line for the owner (never the public): the first schedule on file */
$sch = Database::fetch('SELECT s.id, r.from_city, r.to_city FROM schedules s JOIN routes r ON r.id = s.route_id ORDER BY s.id DESC LIMIT 1');
if ($sch !== null) {
    Database::insert('booking_legs', ['booking_id' => (int) $F['in']['id'], 'schedule_id' => (int) $sch['id'], 'travel_date' => addDaysISO(todayISO(), 3), 'boarding_stop' => 'PAY1 STOP']);
}
$routeLine = $sch !== null ? $sch['from_city'] . ' → ' . $sch['to_city'] : '';
$admin = Database::fetch("SELECT * FROM admins WHERE role = 'superadmin' AND is_active = 1 ORDER BY id LIMIT 1");
try { $uid = (int) Database::insert('users', ['phone' => '9000066101', 'full_name' => 'Pay1 Unverified']); }
catch (Throwable $e) { $uid = (int) Database::insert('users', ['phone' => '9000066101']); }

$srv = Pay1Srv::start(ROOT_PATH);
if ($srv === null) { check('php -S started', false); exit(1); }
$CSRF = 'pay1-csrf-' . bin2hex(random_bytes(6));
$S = [   // sessions (one file each, written fresh per call)
    'none'  => static fn(array $b): array => [CSRF_TOKEN_NAME => $CSRF],
    'own'   => static fn(array $b): array => [CSRF_TOKEN_NAME => $CSRF, Auth::OWN_PNRS_KEY => [(string) $b['pnr']]],
    'unv'   => static fn(array $b): array => [CSRF_TOKEN_NAME => $CSRF, USER_SESSION_KEY => ['id' => $uid, 'phone' => (string) $b['contact_phone'], 'name' => 'Pay1 Unverified', 'role' => 'customer', 'logged_in' => time(), 'last_seen' => time()]],
    'staff' => static fn(array $b): array => [CSRF_TOKEN_NAME => $CSRF, ADMIN_SESSION_KEY => ['id' => (int) ($admin['id'] ?? 0), 'username' => (string) ($admin['username'] ?? ''),
        'full_name' => (string) ($admin['full_name'] ?? ''), 'role' => 'superadmin', 'permissions' => [], 'last_seen' => time(), 'must_change_pw' => false]],
];
$HOST = ['in' => 'www.shreehariglobal.in', 'net' => 'shreehariglobal.network'];
/** GET a page as one level: k = the ticket key in the URL; own / unv / staff = that session. */
$get = static function (Pay1Srv $sv, string $page, array $b, string $lvl, string $host = 'in', array $q = []) use ($S, $HOST): array {
    $useK = in_array($lvl, ['k', 'staff'], true);
    $sessFn = $S[$lvl === 'k' || $lvl === 'pub' ? 'none' : $lvl];
    $qs = ['pnr' => (string) $b['pnr']] + ($useK ? ['k' => Ticket::downloadToken((string) $b['pnr'])] : []) + $q;
    return $sv->req('GET', '/' . $page . '?' . http_build_query($qs), ['host' => $HOST[$host], 'sid' => $sv->session($sessFn($b))]);
};
$state = static fn(string $html): string => preg_match('/data-state="([a-z_]+)"/', $html, $m) === 1 ? $m[1] : '';
$level = static fn(string $html): string => preg_match('/data-level="([a-z]+)"/', $html, $m) === 1 ? $m[1] : '';
$clean = static fn(array $r): bool => !in_array($r['code'], [0, 500], true) && !str_contains($r['body'], 'Something went wrong')
    && preg_match('/<b>(Warning|Notice|Deprecated|Fatal error)<\/b>|^(Warning|Notice|Deprecated|Fatal error): /m', $r['body']) !== 1 && !str_contains($r['body'], 'Uncaught');

try {
    p1set('pay_one_page_on', '1', 'bool');
    echo "\n-- A. render (switch on) --\n";
    $expect = ['in' => 'pay', 'proof' => 'verifying', 'np' => 'pay', 'rej' => 'rejected', 'board' => 'board', 'bsent' => 'board_sent', 'raise' => 'due_after',
        'part' => 'due_after', 'partnp' => 'due_after', 'paid' => 'paid', 'canc' => 'over', 'exp' => 'over', 'noupi' => 'pay', 'ph' => 'pay'];
    $bad = [];
    foreach ($expect as $fx => $want) {
        $b = $F[$fx];
        $tok = Ticket::downloadToken((string) $b['pnr']);
        foreach (['in', 'net'] as $host) {
            foreach (['k', 'own', 'pub', 'unv', 'staff'] as $lvl) {
                if ($fx === 'noupi') { p1set('upi_id', ''); }
                $r = $get($srv, 'pay.php', $b, $lvl, $host);
                if ($fx === 'noupi') { p1set('upi_id', P1_IN); }
                $tag = "$fx/$host/$lvl";
                $isOwner = in_array($lvl, ['k', 'own', 'staff'], true);
                $staffNow = $lvl === 'staff' || $host === 'net';
                if (!$clean($r)) { $bad[] = "$tag unclean HTTP {$r['code']} " . mb_substr(strip_tags($r['body']), 0, 160); continue; }
                /* paid owner on the customer host: straight to the ticket */
                if ($fx === 'paid' && $isOwner && !$staffNow) {
                    $wantLoc = $lvl === 'own' ? '/#/?ticket=' . rawurlencode((string) $b['pnr']) : Ticket::imageUrl((string) $b['pnr']) . '&view=1';
                    if ($r['code'] !== 302 || $r['loc'] !== $wantLoc) { $bad[] = "$tag want 302 $wantLoc got {$r['code']} {$r['loc']}"; }
                    continue;
                }
                if ($r['code'] !== 200 || $r['loc'] !== '') { $bad[] = "$tag HTTP {$r['code']} loc {$r['loc']}"; continue; }
                $h = $r['body'];
                if ($state($h) !== $want) { $bad[] = "$tag state " . $state($h) . " want $want"; }
                $lv = $staffNow ? 'staff' : ($isOwner ? 'owner' : 'public');
                if (preg_match('/data-level="/', $h) === 1 && $level($h) !== $lv) { $bad[] = "$tag level " . $level($h) . " want $lv"; }
                if ($lv !== 'owner') {
                    if (str_contains($h, 'initiate_payment')) { $bad[] = "$tag card page shown to $lv"; }
                    if ($lv === 'public' && str_contains($h, $tok)) { $bad[] = "$tag the ticket key leaks to the public"; }
                    if (str_contains($h, 'id="instant"')) { $bad[] = "$tag Instant UPI for $lv"; }
                    if (!str_contains($h, 'var PNR = ') || preg_match('/KEY = "[^"]+"/', $h) === 1 && $lv === 'public') { $bad[] = "$tag KEY set for the public"; }
                    if ($lv === 'public' && $routeLine !== '' && $fx === 'in' && str_contains($h, $routeLine)) { $bad[] = "$tag route line shown to $lv"; }
                    if (in_array($want, ['pay', 'verifying'], true) && !str_contains($h, 'return;   /* pay1: the public level and staff mode never poll */')) { $bad[] = "$tag poll not stopped for $lv"; }
                }
                if ($lv === 'owner' && $fx === 'in') {
                    if (!str_contains($h, 'href="/payment/initiate_payment.php')) { $bad[] = "$tag the owner's card / bank page is missing (India, full due, pending)"; }
                    if ($routeLine !== '' && !str_contains($h, $routeLine)) { $bad[] = "$tag the owner's route line is missing"; }
                    if (!str_contains($h, 'id="timer"')) { $bad[] = "$tag the owner's hold clock is missing"; }
                    if (!str_contains($h, 'data-keepon="1"')) { $bad[] = "$tag keep-alive not armed for the owner"; }
                }
                if (in_array($fx, ['np', 'board', 'bsent', 'raise', 'part', 'partnp', 'rej', 'proof'], true) && str_contains($h, 'href="/payment/initiate_payment.php')) { $bad[] = "$tag card page on a $fx booking"; }
                if (in_array($want, ['rejected', 'board', 'board_sent', 'due_after'], true)) {
                    if (str_contains($h, 'id="timer"') || str_contains($h, 'id="verifying"') || str_contains($h, 'id="instant"') || preg_match('/var PG = "[a-z]+"/', $h) === 1) { $bad[] = "$tag a clock / poll in $want"; }
                }
                if (in_array($want, ['due_after', 'board_sent'], true) && (str_contains($h, 'id="pp1Proof"') || str_contains($h, 'id="pp1Claim"') || str_contains($h, 'id="pp1Fix"'))) { $bad[] = "$tag a form in $want"; }
                if ($want === 'board' && !$staffNow && !str_contains($h, 'id="pp1Claim"')) { $bad[] = "$tag the claim form is missing"; }
                if ($want === 'rejected' && !$staffNow) {
                    $pf = strpos($h, 'id="pp1Proof"'); $pw = strpos($h, 'id="pp1Ways"');
                    if ($pf === false || ($pw !== false && $pw < $pf)) { $bad[] = "$tag rejected: the proof form must come first"; }
                }
                if ($want === 'verifying') {
                    $poll = $lv === 'owner';
                    if ($poll !== str_contains($h, 'id="verifying"')) { $bad[] = "$tag verifying: the sheet poll only for the owner"; }
                    if (!$staffNow && !str_contains($h, 'id="pp1Fix"')) { $bad[] = "$tag verifying: the corrected-UTR form is missing"; }
                }
                if ($host === 'net' && str_contains($h, 'href="/#/')) { $bad[] = "$tag a /#/ link on .network"; }
                if ($fx === 'paid' && $lv === 'public' && (str_contains($h, 'download-ticket') || str_contains($h, 'data-t="openT"') || str_contains($h, $tok))) { $bad[] = "$tag a ticket link for the public"; }
                if ($fx === 'paid' && $staffNow && $isOwner && !str_contains($h, 'id="pp1Desk"')) { $bad[] = "$tag the paid staff owner needs the Back to desk card"; }
                if (in_array($fx, ['np', 'partnp'], true) && $want !== 'paid') {
                    if (preg_match('/<div class="tabs" role="tablist">\s*<button type="button" class="on" data-pane="esewa"/', $h) !== 1) { $bad[] = "$tag Nepal: the Nepal tab must come first"; }
                }
                if ($fx === 'np' && !$staffNow && !str_contains($h, 'name="method" id="method" value="esewa"')) { $bad[] = "$tag Nepal: the hidden method must be esewa"; }
            }
        }
    }
    check('A every fixture x level x host renders the right state, level and parts (' . (count($expect) * 10) . ' pages)', $bad === [], implode(' | ', array_slice($bad, 0, 8)));

    $r = $get($srv, 'pay.php', $F['partnp'], 'pub');
    $nprDue = number_format(PayQr::nprDue($F['partnp'], PaymentAdapters::due($F['partnp'])));
    check('A due_after Nepal: the Nepal QR with PayQr::nprDue (NPR ' . $nprDue . ')', str_contains($r['body'], 'NPR ' . $nprDue) && str_contains($r['body'], 'id="p-esewa"'));
    $r = $get($srv, 'pay.php', $F['part'], 'pub');
    check('A due_after India: the QR asks only the ₹1,200 still due (am=1200.00), office WhatsApp for the UTR', str_contains($r['body'], 'am=1200.00')
        && !str_contains($r['body'], 'am=2200.00') && str_contains($r['body'], 'wa.me/919000066199'));
    $r = $get($srv, 'pay.php', $F['exp'], 'pub');
    check('A expired < 24 h: a WhatsApp button prefilled with the PNR and "UTR"', str_contains($r['body'], 'data-t="waUtr"') && str_contains($r['body'], rawurlencode((string) $F['exp']['pnr'])));
    $r = $get($srv, 'pay.php', $F['in'], 'k');
    check('A owner pay: bank-transfer tab with the company account, "Ask someone to pay" with the PUBLIC link (no key)',
        str_contains($r['body'], 'data-pane="bank"') && str_contains($r['body'], '000066100001')
        && preg_match('/id="pp1Ask"[^>]*data-url="([^"]+)"/', $r['body'], $am) === 1 && !str_contains(html_entity_decode($am[1]), 'k='));
    check('A manual app buttons carry the adapter\'s own upi link (PaySheet.appLink(…, \'mupi\') at run time)', str_contains($r['body'], 'id="pp1Apps" data-link="upi://pay?')
        && str_contains($r['body'], "PaySheet.appLink(link, a.getAttribute('data-app'), 'mupi')"));
    $r = $get($srv, 'pay.php', $F['in'], 'pub');
    check('A public pay: no bank rows, no split entry, the booking mobile is asked', !str_contains($r['body'], 'data-pane="bank"') && !str_contains($r['body'], 'data-t="split"')
        && str_contains($r['body'], 'name="phone"'));
    $r = $get($srv, 'pay.php', $F['ph'], 'own');
    check('A a placeholder-phone booking is still the browser\'s own (ownPnrs)', $level($r['body']) === 'owner');

    /* ---------------- B: the same payment details as legacy pay.php ---------------- */
    echo "\n-- B. the same payment details as the legacy page --\n";
    $links = static function (string $h): array {
        preg_match_all('~(?:upi://pay|tez://upi/pay|phonepe://pay|paytmmp://pay|intent://pay)\?([^"\'#\s<]+)~', html_entity_decode($h, ENT_QUOTES | ENT_HTML5), $m);
        $out = [];
        foreach ($m[1] as $q) { parse_str($q, $p); if (isset($p['pa'])) { $out[] = $p; } }   // a comment's "upi://pay?…" is not a link
        return $out;
    };
    foreach (['in' => 2200.0, 'part' => 1200.0] as $fx => $amt) {
        p1set('pay_one_page_on', '1', 'bool');
        $one = $links($get($srv, 'pay.php', $F[$fx], 'pub')['body']);
        p1set('pay_one_page_on', '0', 'bool');
        p1set('pay_app_chooser_on', '1', 'bool');
        $legR = $get($srv, 'pay.php', $F[$fx], 'pub');
        p1set('pay_app_chooser_on', '0', 'bool');
        $leg = $links($legR['body']);
        if ($fx === 'part') { $leg = $legR['code'] === 302 ? [] : $leg; }   // a confirmed non-COD part-paid ticket has no legacy page
        $sig = static fn(array $ls): array => array_values(array_unique(array_map(static fn($p) => ($p['pa'] ?? '') . '|' . ($p['am'] ?? '') . '|' . ($p['cu'] ?? '') . '|' . ($p['tn'] ?? '') . '|' . ($p['tr'] ?? ''), $ls)));
        $s1 = $sig($one); $s2 = $sig($leg);
        check("B $fx: every link on the one page = pa " . P1_IN . ", am " . number_format($amt, 2, '.', '') . ', cu INR, tn PNR, no tr (bank API off)',
            $s1 === [P1_IN . '|' . number_format($amt, 2, '.', '') . '|INR|' . $F[$fx]['pnr'] . '|'], json_encode($s1));
        if ($leg !== []) {
            check("B $fx: legacy pay.php carries the very same pa / am / cu / tn / tr", $s1 === $s2, json_encode($s2));
            $pn1 = array_values(array_unique(array_map(static fn($p) => $p['pn'] ?? '', $one)));
            $pn2 = array_values(array_unique(array_map(static fn($p) => $p['pn'] ?? '', $leg)));
            echo '        (pn on the one page ' . json_encode($pn1) . ', legacy ' . json_encode($pn2) . ($pn1 === $pn2 ? ' - equal' : ' - DIFFERENT, owner item 9') . ")\n";
        }
    }
    p1set('pay_one_page_on', '1', 'bool');
    $oneNp = $get($srv, 'pay.php', $F['np'], 'pub')['body'];
    p1set('pay_one_page_on', '0', 'bool');
    $legNp = $get($srv, 'pay.php', $F['np'], 'pub')['body'];   // pay_nepal_chooser_on: the legacy Nepal page
    p1set('pay_one_page_on', '1', 'bool');
    $adNp = (new ManualQrAdapter())->start($F['np'], 2200.0)['esewa'] ?? [];
    $npr = number_format((float) ($adNp['npr'] ?? 0));
    $qrSrc = (string) ($adNp['qr'] ?? '');
    check('B Nepal: the one page shows the QR adapter\'s own Nepal payee, wallet word, picture and रू ' . $npr . ' (= PayQr::nprDue)',
        (string) ($adNp['id'] ?? '') !== '' && str_contains($oneNp, htmlspecialchars((string) $adNp['id'], ENT_QUOTES)) && str_contains($oneNp, '🇳🇵 ' . ($adNp['kind'] ?? 'eSewa'))
        && str_contains($oneNp, 'NPR ' . $npr) && $npr === number_format(PayQr::nprDue($F['np'], 2200))
        && ($qrSrc === '' || str_contains($oneNp, htmlspecialchars($qrSrc, ENT_QUOTES))), json_encode($adNp, JSON_UNESCAPED_UNICODE));
    check('B Nepal: legacy pay.php asks the same रू ' . $npr . ' with the same wallet word', str_contains($legNp, 'रू ' . $npr) && str_contains($legNp, (string) ($adNp['kind'] ?? 'eSewa')));
    $legPayee = str_contains($legNp, htmlspecialchars((string) ($adNp['id'] ?? ''), ENT_QUOTES));
    echo '        (Nepal payee on legacy pay.php: ' . ($legPayee ? 'equal' : 'DIFFERENT - with no Nepal QR library row legacy pay.php falls back to the company eSewa id while the QR adapter (smartpay / the one page) uses nepal_esewa_id; live has the NP library row, which both read') . ")\n";

    /* ---------------- C: POST ---------------- */
    echo "\n-- C. POST (native forms, PRG) --\n";
    $png = sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'pay1shot' . bin2hex(random_bytes(4)) . '.png';
    $im = imagecreatetruecolor(240, 240); imagefill($im, 0, 0, imagecolorallocate($im, 20, 120, 60)); imagestring($im, 5, 20, 100, 'PAY1 ' . random_int(1000, 9999), imagecolorallocate($im, 255, 255, 255)); imagepng($im, $png); imagedestroy($im);
    $tmpFiles[] = $png;
    $post = static function (array $b, array $fields, string $lvl = 'k', string $host = 'in', ?string $ip = null) use ($srv, $S, $HOST, $CSRF): array {
        $useK = in_array($lvl, ['k', 'staff'], true);
        $sessFn = $S[$lvl === 'k' || $lvl === 'pub' ? 'none' : $lvl];
        $url = '/pay.php?pnr=' . rawurlencode((string) $b['pnr']) . ($useK ? '&k=' . rawurlencode(Ticket::downloadToken((string) $b['pnr'])) : '');
        return $srv->req('POST', $url, ['host' => $HOST[$host], 'sid' => $srv->session($sessFn($b)), 'post' => $fields + [CSRF_TOKEN_NAME => $CSRF]] + ($ip !== null ? ['ip' => $ip] : []));
    };
    $lastPay = static fn(array $b): ?array => Database::fetch('SELECT * FROM payments WHERE booking_id = :b ORDER BY id DESC LIMIT 1', ['b' => (int) $b['id']]);
    $u1 = $utr();
    $r = $post($F['in'], ['utr' => $u1, 'method' => 'upi', 'amount' => '2200']);
    $p = $lastPay($F['in']);
    check('C proof -> 303 to pay.php …&sent=1 (PRG), the UTR on the money row, claimed ₹2,200 (the amount the form sent)',
        $r['code'] === 303 && str_ends_with($r['loc'], '&sent=1') && str_starts_with($r['loc'], 'pay.php?pnr=') && ($p['utr_number'] ?? '') === $u1
        && abs((float) ($p['claimed_amount'] ?? 0) - 2200) < 0.01, $r['code'] . ' ' . $r['loc'] . ' ' . json_encode($p));
    $r2 = $get($srv, 'pay.php', $F['in'], 'k', 'in', ['sent' => 1]);
    check('C …the PRG landing is "verifying" with the sent banner', $state($r2['body']) === 'verifying' && str_contains($r2['body'], 'data-t="sent"'));
    $r = $post($F['noupi'], ['utr' => $utr(), 'method' => 'upi']);
    $p = $lastPay($F['noupi']);
    check('C no amount sent -> claimed amount stays NULL (today\'s value)', $r['code'] === 303 && $p !== null && $p['claimed_amount'] === null, json_encode($p));
    $r = $post($F['ph'], ['utr' => '12345', 'method' => 'upi'], 'own');
    check('C a bad UPI UTR -> 422 on the same page with "leave the number empty and attach the screenshot"', $r['code'] === 422 && $state($r['body']) === 'pay'
        && str_contains($r['body'], 'data-t="hint422"') && str_contains($r['body'], 'value="12345"'), $r['code'] . ' ' . mb_substr(strip_tags($r['body']), 0, 200));
    $r = $post($F['ph'], ['utr' => '', 'method' => 'upi', 'shot' => new CURLFile($png, 'image/png', 'shot.png')], 'own');
    check('C a screenshot with no UTR is accepted (303) and stored', $r['code'] === 303 && Database::exists('SELECT 1 FROM payment_screenshots WHERE booking_id = :b', ['b' => (int) $F['ph']['id']]), $r['code'] . ' ' . mb_substr(strip_tags($r['body']), 0, 200));
    $dupOf = (string) ($lastPay($F['proof'])['utr_number'] ?? '');
    $hasUtr = static fn(array $b, string $u): bool => Database::exists('SELECT 1 FROM payments WHERE booking_id = :b AND utr_number = :u', ['b' => (int) $b['id'], 'u' => $u]);
    $r = $post($F['np'], ['utr' => $dupOf, 'method' => 'upi', 'phone' => (string) $F['np']['contact_phone']], 'pub');
    check('C a UTR already on another booking -> 409, nothing stored', $r['code'] === 409 && !$hasUtr($F['np'], $dupOf), (string) $r['code']);
    if ($admin !== null) {
        $depUtr = $utr();
        try {
            $agentDep = (int) Database::insert('agent_deposits', ['agent_admin_id' => (int) $admin['id'], 'amount' => 500, 'amount_inr' => 500, 'utr' => $depUtr]);
        } catch (Throwable $e) { $agentDep = 0; }
        if ($agentDep > 0) {
            $r = $post($F['np'], ['utr' => $depUtr, 'method' => 'upi', 'phone' => (string) $F['np']['contact_phone']], 'pub');
            check('C an agent-deposit UTR -> refused (409), nothing stored', $r['code'] === 409 && !$hasUtr($F['np'], $depUtr), (string) $r['code']);
        }
    }
    $u403 = $utr();
    $r = $post($F['np'], ['utr' => $u403, 'method' => 'esewa'], 'pub');
    check('C public without the booking mobile -> 403 on the page, nothing stored', $r['code'] === 403 && !$hasUtr($F['np'], $u403) && str_contains($r['body'], 'name="phone"'), (string) $r['code']);
    $nBefore = (int) Database::scalar('SELECT COUNT(*) FROM payments WHERE booking_id = :b', ['b' => (int) $F['board']['id']]);
    $cu = $utr();
    $r = $post($F['board'], ['utr' => $cu, 'method' => 'upi', 'phone' => (string) $F['board']['contact_phone']], 'pub');
    $row = $lastPay($F['board']);
    $bk  = Database::fetch('SELECT status, is_cod FROM bookings WHERE id = :i', ['i' => (int) $F['board']['id']]);
    check('C pay-on-boarding claim -> 303; the UTR on the SAME cod_pending row, no new money row, the ticket untouched',
        $r['code'] === 303 && ($row['status'] ?? '') === 'cod_pending' && ($row['utr_number'] ?? '') === $cu
        && (int) Database::scalar('SELECT COUNT(*) FROM payments WHERE booking_id = :b', ['b' => (int) $F['board']['id']]) === $nBefore
        && ($bk['status'] ?? '') === 'confirmed' && (int) ($bk['is_cod'] ?? 0) === 1, $r['code'] . ' ' . json_encode($row));
    $r = $get($srv, 'pay.php', $F['board'], 'pub', 'in', ['sent' => 1]);
    check('C …and the page now says "being checked" (board_sent) with no form and no poll', $state($r['body']) === 'board_sent' && !str_contains($r['body'], 'id="pp1Claim"'));
    $r = $post($F['rej'], ['utr' => $utr(), 'method' => 'upi']);
    check('C a rejected booking re-opened by a new proof (303, status pending)', $r['code'] === 303
        && (string) Database::scalar('SELECT status FROM bookings WHERE id = :i', ['i' => (int) $F['rej']['id']]) === 'pending');
    $r = $post($F['paid'], ['utr' => $utr(), 'method' => 'upi']);
    check('C a POST on a paid booking -> 409 on the one page (no redirect)', $r['code'] === 409 && $r['loc'] === '' && $state($r['body']) === 'paid' && str_contains($r['body'], 'pp1-flash'));
    check('C …paid: "No payment is due - please do not pay again" (Nepali + Hindi + English)', str_contains($r['body'], 'No payment is due on this booking') && str_contains($r['body'], 'कोई भुगतान बाकी नहीं'));

    /* review fixes (pay1 round 2) */
    $r = $post($F['exp'], ['utr' => $utr(), 'method' => 'upi'], 'pub');
    check('C a POST on an expired booking -> 409 "no longer active - send the UTR on WhatsApp", never "no payment is due"', $r['code'] === 409 && $state($r['body']) === 'over'
        && str_contains($r['body'], 'This booking is no longer active') && !str_contains($r['body'], 'No payment is due'));
    $r = $post($F['part'], ['utr' => $utr(), 'method' => 'upi'], 'pub');
    check('C a POST on a part-paid confirmed ticket -> 409 "pay what is still due below", never "no payment is due" above "Still due"', $r['code'] === 409 && $state($r['body']) === 'due_after'
        && str_contains($r['body'], 'pay what is still due below') && !str_contains($r['body'], 'No payment is due'));
    $r = $post($F['proof'], ['utr' => '12345', 'method' => 'upi']);
    check('C verifying owner, a refused corrected UTR (422): no full-screen "checking" sheet over it (no #verifying), the form open with the error',
        $r['code'] === 422 && $state($r['body']) === 'verifying' && !str_contains($r['body'], 'id="verifying"') && str_contains($r['body'], 'id="pp1Verifying"')
        && str_contains($r['body'], '<details class="card pp1-more" open>') && str_contains($r['body'], 'UPI को UTR'), $r['code'] . ' ' . mb_substr(strip_tags($r['body']), 0, 200));
    $r = $get($srv, 'pay.php', $F['proof'], 'k');
    check('C verifying owner GET (no error): the "checking" sheet still opens (#verifying), the correction has a visible "Paid by" (UPI checked = the last proof\'s method)',
        str_contains($r['body'], 'id="verifying"') && preg_match('/id="pp1Fix".*?name="method" value="upi" checked/s', $r['body']) === 1 && !preg_match('/id="pp1Fix".*?type="hidden" name="method"/s', $r['body']));
    $esB = $mk('21');
    $esCode = 'ESW' . random_int(100000, 999999) . 'X';
    $r0 = $get($srv, 'pay.php', $esB, 'pub');
    $r = $post($esB, ['utr' => $esCode, 'method' => 'esewa', 'phone' => '9999999999'], 'pub');
    check('C India sale paid by eSewa, refused (403 wrong mobile): the re-render keeps method=esewa and the eSewa tab open, the code kept',
        str_contains($r0['body'], 'data-pane="esewa"') && $r['code'] === 403 && str_contains($r['body'], 'name="method" id="method" value="esewa"')
        && preg_match('/<button type="button" class="on" data-pane="esewa"/', $r['body']) === 1 && str_contains($r['body'], 'value="' . $esCode . '"'), $r['code'] . ' ' . mb_substr(strip_tags($r['body']), 0, 200));
    $r = $post($esB, ['utr' => $esCode, 'method' => 'esewa', 'phone' => (string) $esB['contact_phone']], 'pub');
    $p = $lastPay($esB);
    check('C …sent again with the right mobile: 303, stored as an eSewa code (never re-checked as a 12-digit UPI UTR)', $r['code'] === 303 && ($p['method'] ?? '') === 'esewa' && ($p['utr_number'] ?? '') === $esCode,
        $r['code'] . ' ' . json_encode($p) . ' ' . mb_substr(strip_tags($r['body']), 0, 200));
    $r = $get($srv, 'pay.php', $esB, 'k');
    $es2 = 'ESW' . random_int(100000, 999999) . 'Y';
    $r2 = $post($esB, ['utr' => $es2, 'method' => 'esewa']);
    $p = $lastPay($esB);
    check('C …the correction form starts at eSewa (the last proof\'s method) and an eSewa correction is accepted (303)',
        preg_match('/id="pp1Fix".*?name="method" value="esewa" checked/s', $r['body']) === 1 && $r2['code'] === 303 && ($p['method'] ?? '') === 'esewa' && ($p['utr_number'] ?? '') === $es2,
        $r2['code'] . ' ' . json_encode($p));
    $bkB = $mk('22');
    $png2 = sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'pay1rcpt' . bin2hex(random_bytes(4)) . '.png';
    $im = imagecreatetruecolor(240, 240); imagefill($im, 0, 0, imagecolorallocate($im, 30, 60, 140)); imagestring($im, 5, 20, 100, 'BANK ' . random_int(1000, 9999), imagecolorallocate($im, 255, 255, 255)); imagepng($im, $png2); imagedestroy($im);
    $tmpFiles[] = $png2;
    $r = $post($bkB, ['utr' => '', 'method' => 'bank', 'shot' => new CURLFile($png2, 'image/png', 'receipt.png')]);
    $p = $lastPay($bkB);
    check('C the Bank transfer tab: a receipt alone -> 303, stored as method bank (not upi)', $r['code'] === 303 && ($p['method'] ?? '') === 'bank', $r['code'] . ' ' . json_encode($p));
    $bkC = $mk('23');
    $r = $post($bkC, ['utr' => '12345', 'method' => 'bank']);
    check('C a bad bank UTR -> 422 with the bank rule, the Bank tab stays open (method bank)', $r['code'] === 422 && str_contains($r['body'], 'बैंकको UTR')
        && str_contains($r['body'], 'name="method" id="method" value="bank"') && preg_match('/class="on" data-pane="bank"/', $r['body']) === 1, $r['code'] . ' ' . mb_substr(strip_tags($r['body']), 0, 200));
    $r = $get($srv, 'pay.php', $F['exp'], 'pub');
    $r2 = $get($srv, 'pay.php', $F['part'], 'pub');
    check('C English words of the WhatsApp buttons: "Paid already? Send the UTR on WhatsApp" (expired < 24 h), "Send the UTR on WhatsApp" (still due)',
        str_contains($r['body'], 'data-t="waUtr">Paid already? Send the UTR on WhatsApp</a>') && str_contains($r2['body'], 'data-t="waSendUtr">Send the UTR on WhatsApp</a>'));
    check('C a hidden label inside the form really hides (.pp1-form [hidden])', str_contains($r['body'], '.pp1-form [hidden]{display:none!important}'));
    $rlB = $mk('24');
    $rlIp = '203.0.113.' . random_int(10, 250);
    $rlOk = false; $rlSeen = '';
    foreach ([1, 2] as $try) {   // shared database: a second try on a fresh IP before blaming the code
        $rlIp = '203.0.' . (116 + $try) . '.' . random_int(10, 250);
        $cs = [];
        for ($i = 0; $i < 30; $i++) { $cs[] = $srv->req('GET', '/pay.php?pnr=' . rawurlencode((string) $rlB['pnr']), ['ip' => $rlIp])['code']; }
        for ($i = 0; $i < 3; $i++) { $cs[] = $post($rlB, ['action' => 'keep'], 'k', 'in', $rlIp)['code']; }
        $pr = $post($rlB, ['utr' => $utr(), 'method' => 'upi'], 'k', 'in', $rlIp);
        $last = $srv->req('GET', '/pay.php?pnr=' . rawurlencode((string) $rlB['pnr']), ['ip' => $rlIp]);
        $rlSeen = implode(',', $cs) . ' proof ' . $pr['code'] . ' next GET ' . $last['code'];
        if (count(array_filter(array_slice($cs, 0, 30), static fn($c) => $c === 200)) === 30 && $pr['code'] === 303 && $last['code'] === 429) { $rlOk = true; break; }
    }
    check('C 30 opens + keep beacons, then the UTR: the proof still goes through (303) - only page loads count as opens; the 31st load is 429', $rlOk, $rlSeen);

    /* action=keep */
    $keepB = $mk('15', ['expires_at' => date('Y-m-d H:i:s', time() + 60)]);
    $exp0 = strtotime((string) $keepB['expires_at']);
    $r = $post($keepB, ['action' => 'keep']);
    $exp1 = strtotime((string) Database::scalar('SELECT expires_at FROM bookings WHERE id = :i', ['i' => (int) $keepB['id']], ''));
    check('C keep (owner): 204, the clock moves later (≈ +20 min, capped)', $r['code'] === 204 && $r['body'] === '' && $exp1 > $exp0 + 600 && $exp1 <= time() + 20 * 60 + 5, $r['code'] . ' ' . ($exp1 - $exp0));
    $r = $post($keepB, ['action' => 'keep'], 'pub');
    check('C keep (public): 403', $r['code'] === 403 && $r['body'] === '');
    $r = $post($F['board'], ['action' => 'keep']);
    check('C keep (pay-on-boarding): 409 - a COD / confirmed booking is never extended', $r['code'] === 409);
    $r = $post($keepB, ['action' => 'keep'], 'k', 'net');
    check('C keep (staff door): 403', $r['code'] === 403);
    $r = $srv->req('POST', '/pay.php?pnr=' . rawurlencode((string) $keepB['pnr']) . '&k=' . rawurlencode(Ticket::downloadToken((string) $keepB['pnr'])),
        ['sid' => $srv->session([CSRF_TOKEN_NAME => $CSRF]), 'post' => ['action' => 'keep', CSRF_TOKEN_NAME => 'wrong']]);
    check('C keep without the CSRF token: 403', $r['code'] === 403);
    $kip = '203.0.113.' . random_int(10, 250);
    $codes = [];
    for ($i = 0; $i < 21; $i++) { $codes[] = $post($keepB, ['action' => 'keep'], 'k', 'in', $kip)['code']; }
    check('C keep is rate-limited: 20 pass, the 21st is 429', count(array_filter(array_slice($codes, 0, 20), static fn($c) => $c === 204)) === 20 && $codes[20] === 429, json_encode($codes));

    /* switch off: the old handlers */
    p1set('pay_one_page_on', '0', 'bool');
    $offB = $mk('16', ['contact_phone' => '98000661' . '16', 'contact_country_code' => '977', 'fx_currency' => 'NPR', 'fx_total' => 3520, 'fx_rate' => 1.6]);
    $r = $post($offB, ['utr' => $utr(), 'method' => 'esewa', 'amount' => '2200', 'phone' => (string) $offB['contact_phone']], 'pub');
    $p = $lastPay($offB);
    check('C switch off: a one-page form posted to pay.php meets the old Nepal handler (303) and the amount is ignored as before',
        $r['code'] === 303 && $p !== null && $p['claimed_amount'] === null, $r['code'] . ' ' . json_encode($p));
    $offI = $mk('17');
    $uOff = $utr();
    $r = $post($offI, ['utr' => $uOff, 'method' => 'upi', 'amount' => '2200']);
    check('C switch off: an India pending POST gets today\'s 302 into the UPI app, nothing stored', $r['code'] === 302 && str_starts_with($r['loc'], 'upi://pay?') && !$hasUtr($offI, $uOff), $r['code'] . ' ' . $r['loc']);
    p1set('pay_one_page_on', '1', 'bool');

    /* ---------------- D: old URLs and ?pg ---------------- */
    echo "\n-- D. old URLs and the way back from the bank --\n";
    $dIp = '203.0.113.' . random_int(10, 250);
    $k01 = Ticket::downloadToken((string) $F['in']['pnr']);
    $qs  = 'pnr=' . rawurlencode((string) $F['in']['pnr']) . '&k=' . $k01 . '&mupi=gpay';
    $r = $srv->req('GET', '/smartpay.php?' . $qs, ['ip' => $dIp]);
    check('D smartpay.php (no pg) -> 302 /pay.php?<the same query string>', $r['code'] === 302 && $r['loc'] === '/pay.php?' . $qs, $r['code'] . ' ' . $r['loc']);
    check('D …before any rate limit (no smartpay_view count for that visitor)', !Database::exists("SELECT 1 FROM rate_limits WHERE bucket = 'smartpay_view' AND identifier = :i", ['i' => $dIp]));
    $r = $get($srv, 'pay.php', $mk('20'), 'pub', 'in', ['mupi' => 'gpay']);
    check('D ?mupi=: the page renders (the manual-app note path, never Instant UPI)', $r['code'] === 200 && str_contains($r['body'], 'id="pp1Mupi"') && !str_contains($r['body'], 'id="instant"'));
    $pIn = $mk('18');
    $pgw = [];
    foreach (['ok' => 'wait', 'wait' => 'wait', 'fail' => 'fail', 'held' => 'wait'] as $pg => $want) {
        $r = $get($srv, 'smartpay.php', $pIn, 'k', 'in', ['pg' => $pg]);
        $got = preg_match('/var PG = "([a-z]*)"/', $r['body'], $m) === 1 ? $m[1] : '?';
        if ($r['code'] !== 200 || $got !== $want || $state($r['body']) !== 'pay') { $pgw[] = "$pg -> {$r['code']} PG=$got " . $state($r['body']); }
    }
    check('D ?pg=ok|wait|fail|held as the owner: rendered in place, pg2\'s sheet decides from the server (no money yet: ok / held -> wait)', $pgw === [], implode(' | ', $pgw));
    $r = $get($srv, 'smartpay.php', $pIn, 'pub', 'in', ['pg' => 'ok']);
    check('D ?pg=ok as a stranger with no recent attempt: the normal public page', $r['code'] === 200 && $state($r['body']) === 'pay' && $level($r['body']) === 'public');
    $okIntent = false;
    if (PayIntents::ready()) {
        try {
            Database::insert('pay_intents', ['booking_id' => (int) $pIn['id'], 'provider' => 'icici', 'kind' => 'sale', 'ref' => 'P1T' . bin2hex(random_bytes(6)), 'amount' => 2200]);
            $okIntent = true;
        } catch (Throwable $e) { $okIntent = false; }
    }
    if ($okIntent) {
        $r = $get($srv, 'smartpay.php', $pIn, 'pub', 'in', ['pg' => 'ok']);
        check('D ?pg=ok as a stranger after an online attempt: the "do not pay again" card, no QR, no upi link',
            $state($r['body']) === 'attempt' && !str_contains($r['body'], 'class="qr"') && !str_contains($r['body'], 'upi://pay?pa=') && str_contains($r['body'], 'data-t="attNo"'),
            $r['code'] . ' ' . $state($r['body']) . ' ' . (str_contains($r['body'], 'class="qr"') ? 'qr ' : '') . (str_contains($r['body'], 'upi://pay?pa=') ? 'upi ' : ''));
    }
    $r = $get($srv, 'pay.php', $F['in'], 'pub');
    check('D pay.php GET with the switch on: 200, never a Location: upi:', $r['code'] === 200 && $r['loc'] === '');
    p1set('pay_one_page_on', '0', 'bool');
    $r = $get($srv, 'pay.php', $pIn, 'pub');
    parse_str((string) substr($r['loc'], strlen('upi://pay?')), $lq);
    parse_str((string) substr(upiLink(P1_IN, P1_NM, 2200, (string) $pIn['pnr']), strlen('upi://pay?')), $wq);
    unset($lq['pn'], $wq['pn']);   // the payee NAME follows upi_name, which other suites on this shared database may rewrite meanwhile
    check('D switch off: India pending -> 302 to upiLink(upi_id, upi_name, due, PNR) as always (pa / am / cu / tn)', $r['code'] === 302 && str_starts_with($r['loc'], 'upi://pay?') && $lq === $wq, $r['loc']);
    $r = $srv->req('GET', '/smartpay.php?pnr=' . rawurlencode((string) $pIn['pnr']));
    check('D switch off: smartpay.php renders itself (the old lock card for a stranger), no redirect', $r['code'] === 200 && $r['loc'] === '' && str_contains($r['body'], 'data-t="who"') && !str_contains($r['body'], 'pp1'));
    p1set('pay_one_page_on', '1', 'bool');

    /* ---------------- E: rate limits + PayEvents ---------------- */
    echo "\n-- E. rate limits and the intent trail --\n";
    /* the database is shared with other runs (one may empty rate_limits mid-loop): a second try on a fresh IP before blaming the code */
    $limitOk = false; $seen = '';
    foreach ([1, 2] as $try) {
        $eIp = '203.0.' . (114 + $try) . '.' . random_int(10, 250);
        $codes = [];
        for ($i = 0; $i < 31; $i++) { $codes[] = $srv->req('GET', '/pay.php?pnr=' . rawurlencode((string) $F['canc']['pnr']), ['ip' => $eIp]); }
        $last = end($codes);
        $seen = implode(',', array_map(static fn($c) => (string) $c['code'], $codes));
        if (count(array_filter(array_slice($codes, 0, 30), static fn($c) => $c['code'] === 200)) === 30 && $last['code'] === 429 && str_contains($last['body'], 'data-state="busy"')) { $limitOk = true; break; }
    }
    check('E 31 opens of one PNR from one IP: 30 pages, the 31st a 429 card (HTML, not raw text)', $limitOk, $seen);
    $e2 = '203.0.113.' . random_int(10, 250);
    $okAll = true;
    for ($i = 0; $i < 31; $i++) { $c = $srv->req('GET', '/pay.php?pnr=SHG-2099-669' . str_pad((string) $i, 2, '0', STR_PAD_LEFT), ['ip' => $e2])['code']; if ($c === 429) { $okAll = false; } }
    check('E 31 different PNRs from one IP: none limited', $okAll);
    if ($admin !== null) {
        $e3 = '203.0.113.' . random_int(10, 250);
        $sid = $srv->session($S['staff']($F['canc']));
        $okStaff = true;
        for ($i = 0; $i < 35; $i++) { if ($srv->req('GET', '/pay.php?pnr=' . rawurlencode((string) $F['canc']['pnr']), ['ip' => $e3, 'sid' => $sid])['code'] !== 200) { $okStaff = false; } }
        check('E a staff session is never limited (35 opens)', $okStaff);
    }
    $evOn = Database::exists("SELECT 1 FROM information_schema.tables WHERE table_schema = DATABASE() AND table_name = 'pay_events'");
    $ev = static fn(array $b): int => $evOn ? (int) Database::scalar("SELECT COUNT(*) FROM pay_events WHERE booking_id = :b AND kind = 'pay_open'", ['b' => (int) $b['id']], 0) : 0;
    $evB = $mk('19');
    $n0 = $ev($evB);
    $get($srv, 'pay.php', $evB, 'pub');
    $n1 = $ev($evB);
    $get($srv, 'pay.php', $evB, 'staff');
    $get($srv, 'pay.php', $evB, 'k', 'net');
    $n2 = $ev($evB);
    if ($evOn) {
        check('E PayEvents pay_open: once for a visitor, never in staff mode', $n1 === $n0 + 1 && $n2 === $n1, "$n0 $n1 $n2");
    } else {
        echo "  SKIP  E PayEvents (no pay_events table on this database)
";
    }

    /* ---------------- F: switch off = the base tree ---------------- */
    $baseRoot = (string) getenv('PAY1_BASE_ROOT');
    if ($baseRoot !== '' && is_file($baseRoot . '/pay.php')) {
        echo "\n-- F. switch off: byte for byte = the base tree ($baseRoot) --\n";
        p1set('pay_one_page_on', '0', 'bool');
        $base = Pay1Srv::start($baseRoot);
        if ($base === null) {
            check('F base server started', false);
        } else {
            /* the clock's second, each tree's own file times, and the one allowed paysheet.php change (the optional
               appLink fallback argument, pinned by pay1-bank-freeze-test.php B) undone */
            $norm = static fn(string $s): string => str_replace([
                "  function appLink(upi, app, fb) {
    var q = upi.slice(upi.indexOf('?') + 1), a = APPS[app];
    fb = fb || 'upi';   /* pay1: 'mupi' = a manual app button's way back (never starts Instant UPI) */
",
                "replace(new RegExp('([?&])' + fb + '=[^&]*(&|$)'), function",
                "(u.indexOf('?') < 0 ? '?' : '&') + fb + '=' + app) + ';end';",
            ], [
                "  function appLink(upi, app) {
    var q = upi.slice(upi.indexOf('?') + 1), a = APPS[app];
",
                "replace(/([?&])upi=[^&]*(&|$)/, function",
                "(u.indexOf('?') < 0 ? '?' : '&') + 'upi=' + app) + ';end';",
            ], (string) preg_replace(['/data-left="\d+"/', '/\?m=\d+/'], ['data-left="N"', '?m=MTIME'], $s));
            $diff = [];
            $n = 0;
            foreach (['pay.php', 'smartpay.php'] as $page) {
                foreach ($F as $fx => $b) {
                    foreach (['k', 'own', 'pub', 'unv', 'staff'] as $lvl) {
                        foreach (['in', 'net'] as $host) {
                            $sessFn = $S[$lvl === 'k' || $lvl === 'pub' ? 'none' : $lvl];
                            $sv = $sessFn($b);
                            $qs = ['pnr' => (string) $b['pnr']] + (in_array($lvl, ['k', 'staff'], true) ? ['k' => Ticket::downloadToken((string) $b['pnr'])] : []);
                            $path = '/' . $page . '?' . http_build_query($qs);
                            $a = $srv->req('GET', $path, ['host' => $HOST[$host], 'sid' => $srv->session($sv)]);
                            $c = $base->req('GET', $path, ['host' => $HOST[$host], 'sid' => $base->session($sv)]);
                            $n++;
                            if ($a['code'] !== $c['code'] || $a['loc'] !== $c['loc'] || $norm($a['body']) !== $norm($c['body'])) {
                                $diff[] = "$page $fx/$lvl/$host ({$a['code']} vs {$c['code']})";
                                if (count($diff) === 1 && getenv('PAY1_DUMP')) { file_put_contents(getenv('PAY1_DUMP') . '/new.txt', $a['loc'] . "
" . $norm($a['body'])); file_put_contents(getenv('PAY1_DUMP') . '/base.txt', $c['loc'] . "
" . $norm($c['body'])); }
                            }
                        }
                    }
                }
            }
            check("F switch off: $n responses of pay.php + smartpay.php equal the base tree's (code, Location, body)", $diff === [], implode(' | ', array_slice($diff, 0, 6)));
        }
        p1set('pay_one_page_on', '1', 'bool');
    } else {
        echo "\n-- F. (skipped: set PAY1_BASE_ROOT to a checkout of the base to compare switch-off output byte for byte)\n";
    }
} catch (Throwable $e) {
    check('suite ran without an exception: ' . $e->getMessage() . ' @' . basename($e->getFile()) . ':' . $e->getLine(), false);
} finally {
    p1_cleanup();
}

echo "\n  $pass passed, $fail failed\n";
exit($fail > 0 ? 1 : 0);
