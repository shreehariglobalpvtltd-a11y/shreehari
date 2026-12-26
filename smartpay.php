<?php
/**
 * =====================================================================
 *  smartpay.php?pnr=SHG-2026-01234 — the Online payment page (15 Oct
 *  2026, SmartBook v5 §7). The SmartBook card's Online button holds the
 *  berths (smartbook_online_hold_min, default 15) and lands here:
 *
 *    amount + PNR, a countdown to the hold's end, the company UPI QR with
 *    the amount and PNR pre-filled, Copy UPI ID, Open UPI app, the eSewa
 *    ID for Nepal, then the UTR / screenshot (api/payment.php - the office
 *    verifies it) and a live status: "Payment verify hudai chha". When the
 *    office confirms, the page opens the ticket on the home page
 *    (/#/?ticket=PNR). The passenger may leave: My Bookings has it.
 *
 *  Gateways plug in through includes/payadapter.php (no change here).
 *  Who may see it: the browser that booked it, the signed-in owner, or
 *  the keyed ticket link's k - the same rule api/payment.php applies.
 *  Nothing on this page confirms a booking.
 * =====================================================================
 */

declare(strict_types=1);
defined('SHG_APP') || define('SHG_APP', true);   // pay1: pay.php (the main door) defines it before it includes this page
require_once __DIR__ . '/includes/bootstrap.php';
require_once INCLUDE_PATH . '/qr.php';
require_once INCLUDE_PATH . '/ticket.php';
require_once INCLUDE_PATH . '/booking.php';
require_once INCLUDE_PATH . '/boarding.php';
require_once INCLUDE_PATH . '/sitefacts.php';
require_once INCLUDE_PATH . '/payadapter.php';
require_once INCLUDE_PATH . '/advancepay.php';
require_once INCLUDE_PATH . '/payintents.php';
require_once INCLUDE_PATH . '/paysheet.php';

header('Content-Type: text/html; charset=UTF-8');
header('Cache-Control: no-store');
header('X-Robots-Tag: noindex');

$e   = static fn($v): string => htmlspecialchars((string) $v, ENT_QUOTES, 'UTF-8');
$pnr = strtoupper(trim((string) ($_GET['pnr'] ?? '')));
if (!Security::isValidPnr($pnr)) {
    http_response_code(400);
    exit('Invalid booking reference.');
}
/* pay1 (30 Nov 2026, owner: "sabai ticketing system .in ra .network eutai payment system page
   follow garos"): with pay_one_page_on = 1 the one page lives at /pay.php?pnr= - an old
   smartpay.php link (no ?pg) moves there with its whole query string BEFORE any rate limit;
   the bank's way back (payment_return.php, frozen: always with ?pg) renders here in place.
   pay.php includes this file as the renderer (SHG_PAY_DOOR) and has counted the open already.
   Switch off: nothing below changes (every pay1 branch is skipped). */
$one     = Settings::getBool('pay_one_page_on', false);
$door    = defined('SHG_PAY_DOOR');
$onePost = $one && strtoupper((string) ($_SERVER['REQUEST_METHOD'] ?? 'GET')) === 'POST';   // a refused POST re-rendered by pay.php
if ($one && !$door && in_array(strtoupper((string) ($_SERVER['REQUEST_METHOD'] ?? 'GET')), ['GET', 'HEAD'], true) && (string) ($_GET['pg'] ?? '') === '') {
    header('Location: /pay.php?' . (string) ($_SERVER['QUERY_STRING'] ?? ''), true, 302);
    exit;
}
if (!$door) {
    Security::requireRateLimit('smartpay_view', Security::clientIp(), 60, 300);
}

$booking = BookingService::findByPnr($pnr);
$key     = Security::clean((string) ($_GET['k'] ?? ''), 64);
$me      = Auth::user();
$owns    = $booking !== null && (
    in_array($pnr, Auth::ownPnrs(), true)
    || ($me !== null && (int) ($booking['user_id'] ?? 0) > 0 && (int) $booking['user_id'] === (int) ($me['id'] ?? 0))
    || ($me !== null && !isPlaceholderPhone((string) $booking['contact_phone']) && normalisePhone((string) ($me['phone'] ?? '')) === normalisePhone((string) $booking['contact_phone']))
    || ($key !== '' && Ticket::checkDownloadToken($pnr, $key))
    || PayIntents::returnOwns($pnr)      // pg2 review: back from the bank page this browser opened (pay page only)
);
$staff = false;
if ($one) {
    /* pay1: one owner rule for the page, the poll and Instant UPI (= api/paylive.php paylive_owns) -
       an unverified name + mobile session is the PUBLIC level here (no OTP proved that phone). */
    require_once INCLUDE_PATH . '/paypage.php';
    require_once INCLUDE_PATH . '/payevents.php';
    if ($booking === null) {
        http_response_code(404);
        exit('Booking not found');
    }
    $owns  = PayPage::owner($booking, $key);
    $staff = PayPage::staffMode();
}
/* pg1: ?pg=ok|wait|fail - the way back from the bank's page (payment/payment_return.php).
   pg2: + held; and the sheet is decided below from what the SERVER knows, never from ?pg alone */
$pg = in_array((string) ($_GET['pg'] ?? ''), ['ok', 'wait', 'fail', 'held'], true) ? (string) $_GET['pg'] : '';
$pgRaw = $pg;   // pay1: before pg2's reconciliation below resets it (a non-owner's ?pg = the "attempt" card)
$paidDest = '';
if ($booking !== null && (string) $booking['status'] === 'confirmed' && $owns
    && !($one && (CodPayClaim::eligible($booking) || CodPayClaim::current((int) $booking['id']) !== null || PaymentAdapters::due($booking) > 0))) {
    // the browser that booked opens the ticket on the home page; a keyed link (an agent's customer) gets the ticket itself
    $dest = in_array($pnr, Auth::ownPnrs(), true) ? '/#/?ticket=' . rawurlencode($pnr) : Ticket::imageUrl($pnr) . '&view=1';
    if ($one) {
        $dest = PayPage::ticketDest($pnr);   // staff mode: '' = the "Paid. Back to desk" card, never another domain
    }
    if ($pg !== 'ok' && $dest !== '' && !$onePost) {
        header('Location: ' . $dest, true, 302);
        exit;
    }
    $paidDest = $dest;   // just paid at the bank: the tick + confetti first, then the ticket
}

$F       = SiteFacts::all();
$state   = 'pay';
$due     = 0.0;
$methods = [];
$leg     = null;
$left    = 0;
$holdOk  = true;
/* pay1: every variable the one page reads is set before any branch (a warning is a 500 here) */
$proof   = false;
$claim   = null;
$np      = false;
$bank    = [];
$hasExp  = false;
if ($one) {
    /* pay1: the one state machine (PayPage::state) - both levels, every status; the clock, the
       route and the bank rows only for the owner. Nothing here decides money. */
    $due   = PaymentAdapters::due($booking);
    $proof = SmartPay::hasProof((int) $booking['id']);
    $claim = (int) ($booking['is_cod'] ?? 0) === 1 ? CodPayClaim::current((int) $booking['id']) : null;
    $state = PayPage::state($booking, $due, $owns, $pgRaw, $proof, $claim);
    if ($paidDest !== '') {
        $state = 'paid';
        $due   = (float) $booking['total_amount'];
    }
    $np = PayPage::nepal($booking);
    if (in_array($state, ['pay', 'rejected', 'board', 'due_after', 'verifying'], true)) {
        $methods = PayPage::methods($booking, $due, $owns, $staff);
    }
    if ($owns) {
        $leg = Database::fetch(
            "SELECT l.travel_date, l.boarding_stop, l.boarding_time, r.from_city, r.to_city FROM booking_legs l
               JOIN schedules s ON s.id = l.schedule_id JOIN routes r ON r.id = s.route_id
              WHERE l.booking_id = :b ORDER BY l.id LIMIT 1",
            ['b' => (int) $booking['id']]
        );
        $exp    = strtotime((string) ($booking['expires_at'] ?? ''));
        $hasExp = $exp !== false;
        $left   = $exp !== false ? max(0, $exp - time()) : 0;
        $holdOk = $exp === false || $left > 120;
        if (in_array($state, ['pay', 'rejected'], true) && !$staff) {
            $bank = PayPage::bankRows($booking);
        }
    }
    /* the desk's intent trail (pay.php:505's rule): a GET that shows a way to pay, not staff */
    if (!$onePost && $pgRaw === '' && !$staff && in_array($state, ['pay', 'rejected', 'board', 'due_after'], true)) {
        PayEvents::log((int) $booking['id'], $pnr, 'pay_open');
    }
} elseif ($booking === null || !$owns) {
    $state = 'who';
} else {
    $st = (string) $booking['status'];
    if (in_array($st, ['cancelled', 'expired', 'rejected'], true)) {
        $state = $st === 'rejected' ? 'rejected' : 'over';
    }
    $due = PaymentAdapters::due($booking);
    $leg = Database::fetch(
        "SELECT l.travel_date, l.boarding_stop, l.boarding_time, r.from_city, r.to_city FROM booking_legs l
           JOIN schedules s ON s.id = l.schedule_id JOIN routes r ON r.id = s.route_id
          WHERE l.booking_id = :b ORDER BY l.id LIMIT 1",
        ['b' => (int) $booking['id']]
    );
    $exp  = strtotime((string) ($booking['expires_at'] ?? ''));
    $left = $exp !== false ? max(0, $exp - time()) : 0;
    /* pg2: Instant UPI only while the hold has time for it (a QR never outlives the seat) */
    $holdOk = $exp === false || $left > 120;
    $proof = SmartPay::hasProof((int) $booking['id']);
    // While the booking is still pending the proof form stays open, even after
    // the hold's clock ran out (cron/expire.php has the last word, and a
    // passenger who paid at minute 14 must still be able to send the UTR).
    if ($state === 'pay' && $proof) {
        $state = 'verifying';
    }
    foreach (PaymentAdapters::all() as $a) {
        $methods[] = ['key' => $a->key(), 'label' => $a->label(), 'data' => $a->start($booking, $due)];
    }
    if ($paidDest !== '') {
        $state = 'paid';
        $due   = (float) $booking['total_amount'];
    }
}
/* pg1: was the last online attempt a bank TEST (UAT)? - the sheet then says so plainly */
$pgUat = false;
if ($booking !== null && $owns && PayIntents::ready()) {
    $lastEnv = Database::scalar('SELECT env FROM pay_intents WHERE booking_id = :b ORDER BY id DESC LIMIT 1', ['b' => (int) $booking['id']], null);
    $pgUat   = $lastEnv !== null && (string) $lastEnv !== 'production';
}
/* pg2: "Money received from the bank" only when the server knows it: the booking is confirmed,
   an online attempt turned paid, or a bank-signed proof (only the ICICI path writes these
   match hints). 'held' (paid at the bank, the booking could not take it) likewise. A stranger,
   or a hand-typed &pg=ok on an unpaid booking, gets no sheet / the waiting sheet. */
$money  = $booking !== null && $owns ? PayIntents::moneyState((int) $booking['id']) : '';
$signed = $booking !== null && $owns && Database::exists(
    "SELECT 1 FROM payments WHERE booking_id = :b AND match_hint IN ('icici_paid', 'icici_uat_test')", ['b' => (int) $booking['id']]
);
$canWait = in_array($state, ['pay', 'verifying'], true);
if (!$owns || $state === 'who') {
    $pg = '';
} elseif ($pg === 'ok') {
    if ($state !== 'paid' && !($canWait && ($money === 'paid' || $signed))) {
        $pg = $money === 'held' ? 'held' : ($canWait ? 'wait' : '');
    }
} elseif ($pg === 'held') {
    if ($money !== 'held') {
        $pg = $canWait ? (($money === 'paid' || $signed) ? 'ok' : 'wait') : '';
    }
} elseif ($pg === 'wait') {
    if (!$canWait) {
        $pg = $money === 'held' ? 'held' : '';
    }
} elseif ($pg === 'fail' && $state !== 'pay') {
    $pg = '';
}
$csrf  = Security::csrfToken();
$npr   = round($due * (float) $F['npr']);
/* qa1 (30 Nov 2026): a NEPAL sale (NPR frozen, Nepal desk / company) opens on its Nepal QR
   (Fonepay / eSewa) with the रू big - the India UPI tab stays one tap away, never first. */
$npFirst = false;
if ($booking !== null && $owns) {
    foreach ($methods as $m) {
        if (($m['data']['kind'] ?? '') === 'qr' && ($m['data']['esewa'] ?? null) !== null) {
            require_once INCLUDE_PATH . '/payqr.php';
            $npFirst = PayQr::isNepalSale($booking);
            if ($npFirst) {
                $npr = (float) $m['data']['esewa']['npr'];
            }
        }
    }
}
if ($one) {
    /* pay1: the Nepal decision and the रू for BOTH levels (it was worked out for the owner only) */
    $npFirst = false;
    foreach ($methods as $m) {
        if (($m['data']['kind'] ?? '') === 'qr' && ($m['data']['esewa'] ?? null) !== null && $np) {
            $npFirst = true;
            $npr     = (float) $m['data']['esewa']['npr'];
        }
    }
}
/* pg1 (30 Nov 2026): Instant UPI - ICICI's dynamic UPI QR / the UPI apps opened directly, then the
   animated sheet asks the bank until the money is in. Only when the owner switched ICICI on
   (payment_gateway has "icici"), for an India sale, nothing part-paid, not cash-on-boarding. */
$instant = $state === 'pay' && !$npFirst && $booking !== null && $owns && $holdOk && $money === ''
    && in_array('icici', PaymentAdapters::enabledKeys(), true) && Settings::getBool('icici_upi_qr_on', true)
    && PayIntents::ready() && is_file(ROOT_PATH . '/payment/icici_config.php')
    && (int) ($booking['is_cod'] ?? 0) === 0 && $due > 0 && abs($due - AdvancePay::askNow($booking)) < 0.01
    && (!$one || ($owns && !$staff && (string) $booking['status'] === 'pending'));   // pay1: never public / staff mode (this also stops pg2's prefetch)
$brand = (string) $F['brand']['name'];
/* pg2: the trust line names the company the money goes to (its legal name from settings) */
$merchant = trim((string) ($F['brand']['legal'] ?? '')) !== '' ? (string) $F['brand']['legal'] : $brand;
/* pg2: what the customer sees big - रू for a Nepal sale (qa1), ₹ otherwise - on every sheet too */
$showCur = $npFirst && $npr > 0 ? 'NPR' : 'INR';
$showAmt = $showCur === 'NPR' ? (float) $npr : (float) $due;
/* pg2 review: the verify sheet shows the money the customer actually sent - the Nepal wallet tab
   in रू, the UPI tab / the bank in ₹ - whatever the sale's own currency */
$vCur = $showCur;
$vAmt = $showAmt;
if ($state === 'verifying' && $booking !== null) {
    $pm = (string) Database::scalar('SELECT method FROM payments WHERE booking_id = :b ORDER BY id DESC LIMIT 1', ['b' => (int) $booking['id']], '');
    if (($pm === 'esewa' || ($one && $pm === 'bank' && $np)) && $npr > 0) {   // pay1: a Nepal sale's bank transfer went to the Nepal account, in रू
        $vCur = 'NPR';
        $vAmt = (float) $npr;
    } elseif (in_array($pm, ['upi', 'bank'], true)) {
        $vCur = 'INR';
        $vAmt = (float) $due;
    }
}
$help  = (string) $F['support']['phone'];
$helpT = (string) $F['support']['tel'];
?><!DOCTYPE html>
<html lang="ne">
<head>
<meta charset="UTF-8">
<meta name="viewport" content="width=device-width, initial-scale=1, viewport-fit=cover">
<meta name="robots" content="noindex">
<title>Pay <?= $e($pnr) ?> — <?= $e($brand) ?></title>
<?php if ($one): echo PayPage::brandHead(), "\n"; else: ?>
<link rel="icon" type="image/png" sizes="32x32" href="/assets/img/favicon-32.png">
<?php endif; ?>
<script>try{var t=localStorage.getItem('shg:theme');if(t==='dark'||t==='amoled'||(!t&&matchMedia('(prefers-color-scheme: dark)').matches))document.documentElement.setAttribute('data-theme','dark');}catch(e){}</script>
<style>
:root{--bg:#edf3fa;--panel:#fff;--text:#122445;--muted:#637491;--line:#e0e8f2;--primary:#185bed;--grad:linear-gradient(120deg,#216af8,#0d47c6);--ok:#0b9e71;--gold:#f0b54a;--err:#cd4154;--chip:#f3f7fc}
:root[data-theme="dark"]{--bg:#060b15;--panel:#101928;--text:#eff5ff;--muted:#9caec9;--line:#293750;--chip:#16233a}
*{box-sizing:border-box}
body{margin:0;background:var(--bg);color:var(--text);font:15px/1.45 Inter,-apple-system,BlinkMacSystemFont,"Segoe UI",Roboto,Arial,"Noto Sans Devanagari",sans-serif}
.top{background:#071a40;color:#fff;padding:12px 16px;display:flex;align-items:center;justify-content:space-between;gap:10px}
.top b{font-weight:800;letter-spacing:.02em}.top small{display:block;font-size:11px;opacity:.75;letter-spacing:.08em}
.lang{display:flex;gap:4px}.lang button{border:1px solid rgba(255,255,255,.3);background:transparent;color:#fff;border-radius:8px;min-width:40px;min-height:34px;font:inherit;font-size:12px;cursor:pointer}
.lang button.on{background:#fff;color:#071a40}
main{max-width:560px;margin:0 auto;padding:14px 16px 40px}
.card{background:var(--panel);border:1px solid var(--line);border-radius:23px;box-shadow:0 18px 55px rgba(21,52,105,.07);padding:16px;margin:0 0 12px}
.amt{display:flex;justify-content:space-between;align-items:flex-end;gap:10px}
.amt b{font-size:30px;font-weight:800}.amt small{color:var(--muted);display:block}
.pnr{font-weight:800;color:var(--primary);letter-spacing:.04em}
.timer{margin-top:10px;padding:10px 12px;border-radius:12px;background:#fff4e5;color:#7a4b00;font-weight:700;display:flex;justify-content:space-between}
:root[data-theme="dark"] .timer{background:#33240d;color:#ffd79a}
.tabs{display:flex;gap:6px;background:var(--chip);border-radius:11px;padding:4px;margin:0 0 12px}
.tabs button{flex:1;min-height:42px;border:0;border-radius:9px;background:transparent;color:var(--muted);font:inherit;font-weight:700;cursor:pointer}
.tabs button.on{background:var(--panel);color:var(--primary);box-shadow:0 2px 10px rgba(24,91,237,.14)}
.pane[hidden]{display:none}
.qr{display:block;margin:0 auto 10px;width:min(260px,72vw);height:auto;border-radius:14px;border:1px solid var(--line);background:#fff;padding:8px}
.row{display:flex;gap:8px;align-items:center;justify-content:space-between;padding:8px 0;border-bottom:1px dashed var(--line);font-size:14px}
.row span{color:var(--muted)}.row code{font-size:14px;word-break:break-all}
.btn{display:flex;align-items:center;justify-content:center;width:100%;min-height:50px;border:0;border-radius:12px;background:var(--grad);color:#fff;font:inherit;font-weight:800;text-decoration:none;cursor:pointer;margin-top:10px}
.btn.alt{background:var(--chip);color:var(--text);border:1px solid var(--line)}
.btn.ok{background:linear-gradient(120deg,#12b886,#0b9e71)}
label{display:block;font-size:12px;font-weight:700;color:var(--muted);margin:10px 0 4px;text-transform:uppercase;letter-spacing:.02em}
input[type=text],input[type=tel]{width:100%;height:46px;border:1px solid var(--line);border-radius:11px;background:var(--panel);color:var(--text);font:inherit;padding:0 12px}
input[type=file]{width:100%;font:inherit;color:var(--muted)}
.note{font-size:13px;color:var(--muted)}
.state{text-align:center}.state .big{font-size:44px}
.err{color:var(--err);font-weight:700;font-size:13px;min-height:18px}
.steps{display:flex;gap:6px;font-size:12px;color:var(--muted);margin:10px 0 0}.steps i{flex:1;height:4px;border-radius:4px;background:var(--line)}.steps i.on{background:var(--ok)}
a{color:var(--primary)}
.other-h{font-size:12px;font-weight:800;color:var(--muted);text-transform:uppercase;letter-spacing:.06em;margin:4px 4px 8px}
.other-h[hidden],.ps-hero[hidden]{display:none!important}
.qa{display:grid;grid-template-columns:1fr 1fr;gap:8px}.qa .btn{margin-top:8px;text-align:center;padding:6px 10px;line-height:1.25}
</style>
<?= PaySheet::css() ?>
<?php if ($one): echo PayPage::css(); endif; ?>
</head>
<body>
<?php if ($one): ?>
<div class="top"><?= PayPage::brandBar($brand) ?>
<?php else: ?>
<div class="top"><div><b><?= $e(strtoupper($brand)) ?></b><small>INDIA ⇄ NEPAL · SMARTBOOK</small></div>
<?php endif; ?>
  <div class="lang" role="group" aria-label="Language"><button type="button" data-l="ne">ने</button><button type="button" data-l="hi">हि</button><button type="button" data-l="en">EN</button></div></div>
<main>
<?php if ($one): require INCLUDE_PATH . '/paypage-view.php'; else: ?>
<?php if ($state === 'who'): ?>
  <div class="card state"><div class="big">🔒</div>
    <p data-t="who">Open this page from the phone that made the booking, or find it in My Bookings with your mobile number.</p>
    <a class="btn" href="/#/my" data-t="myB">My Bookings</a></div>
<?php else: ?>
  <div class="card">
    <?php if ($npFirst): ?>
    <div class="amt"><div><small data-t="pay">Amount to pay</small><b>NPR <?= $e(number_format($npr)) ?></b><small>₹<?= $e(number_format($due)) ?></small></div>
    <?php else: ?>
    <div class="amt"><div><small data-t="pay">Amount to pay</small><b>₹<?= $e(number_format($due)) ?></b><small>≈ NPR <?= $e(number_format($npr)) ?></small></div>
    <?php endif; ?>
      <div style="text-align:right"><small>PNR</small><div class="pnr"><?= $e($pnr) ?></div></div></div>
    <?php if ((float) ($booking['advance_amount'] ?? 0) > 0 && in_array((string) ($booking['status'] ?? ''), ['pending', 'rejected'], true)):
        /* adv1 (20 Dec 2026): the advance holds the berth; the rest at boarding or online; not refunded */
        require_once INCLUDE_PATH . '/advancepay.php'; ?>
      <div class="note" style="margin-top:6px;font-weight:700">💵 अग्रिम · Advance ₹<?= $e(number_format((float) $booking['advance_amount'])) ?> — बाँकी · Balance ₹<?= $e(number_format(max(0, (float) $booking['total_amount'] - (float) $booking['advance_amount']))) ?> बस चढ्दा वा online · at boarding or online<br><?= $e(AdvancePay::NO_REFUND) ?></div>
    <?php endif; ?>
    <?php if ($leg !== null): ?>
      <div class="note" style="margin-top:6px"><?= $e($leg['from_city'] . ' → ' . $leg['to_city']) ?> · <?= $e(formatDate((string) $leg['travel_date'])) ?> · <?= $e((string) Boarding::stopDisplay((string) $leg['boarding_stop'])['name']) ?><?= $leg['boarding_time'] ? ' ' . $e(substr((string) $leg['boarding_time'], 0, 5)) : '' ?></div>
    <?php endif; ?>
    <?php if ($state === 'pay' && $left > 0): ?>
      <div class="timer" id="timer" data-left="<?= (int) $left ?>"><span data-t="held">Berths held for</span><span id="clock">--:--</span></div>
    <?php elseif ($state === 'pay'): ?>
      <div class="timer"><span data-t="late">Hold time is over — if you already paid, send the UTR now.</span></div>
    <?php endif; ?>
    <div class="steps" aria-hidden="true"><i class="on"></i><i class="<?= $state !== 'pay' ? 'on' : '' ?>"></i><i></i></div>
  </div>

  <?php if ($state === 'pay'): ?>
  <?php if ($instant): ?>
  <div class="card ps-hero" id="instant">
    <div class="ps-h"><span class="ps-bolt" aria-hidden="true">⚡</span>
      <div><b data-t="instT">Instant UPI — ticket in seconds</b><small data-t="instS">Pay in your UPI app; the bank confirms it here by itself.</small></div></div>
    <div class="ps-apps" id="psApps" hidden>
      <a href="#" data-app="gpay"><span style="background:#1a73e8">G</span>GPay</a>
      <a href="#" data-app="phonepe"><span style="background:#5f259f">Pe</span>PhonePe</a>
      <a href="#" data-app="paytm"><span style="background:#00b9f1">Pt</span>Paytm</a>
      <a href="#" data-app="bhim"><span style="background:#f47920">B</span>BHIM</a>
    </div>
    <div class="ps-act">
      <button type="button" class="pri" id="psAny"><span aria-hidden="true">⚡</span><span id="psAnyL" data-t="instAny">Pay with any UPI app</span><span id="psAnyA">· ₹<?= $e(number_format($due)) ?></span></button>
      <button type="button" id="psScan" data-t="instQr">Show QR to scan</button>
    </div>
    <p class="ps-err" id="psErr" role="alert"></p>
    <p class="ps-trust"><span data-t="trust">🔒 ICICI Bank · Secure payment · money goes straight to the company account</span> · <?= $e($merchant) ?></p>
  </div>
  <p class="other-h" data-t="otherWays">Other ways to pay</p>
  <?php endif; ?>
  <div class="card">
    <?php $hasUpi = false; $hasEsewa = false; $gw = [];
      foreach ($methods as $m) {
          if ($m['data']['kind'] === 'qr') { $hasUpi = $m['data']['upi'] !== null; $hasEsewa = $m['data']['esewa'] !== null; $qr = $m['data']; }
          else { $gw[] = $m; }
      }
      $npW = $hasEsewa ? (string) ($qr['esewa']['kind'] ?? 'eSewa') : 'eSewa';   // mp4 review fix: the QR row's own wallet word ?>
    <div class="tabs" role="tablist">
      <?php $upiOn = $hasUpi && !($npFirst && $hasEsewa); ?>
      <?php if ($hasEsewa && $npFirst): ?><button type="button" class="on" data-pane="esewa" role="tab">🇳🇵 <?= $e($npW) ?></button><?php endif; ?>
      <?php if ($hasUpi): ?><button type="button" class="<?= $upiOn ? 'on' : '' ?>" data-pane="upi" role="tab">🇮🇳 UPI</button><?php endif; ?>
      <?php if ($hasEsewa && !$npFirst): ?><button type="button" class="<?= $hasUpi ? '' : 'on' ?>" data-pane="esewa" role="tab">🇳🇵 <?= $e($npW) ?></button><?php endif; ?>
      <?php if ($gw !== []): ?><button type="button" data-pane="gw" role="tab" data-t="card">Card / Bank</button><?php endif; ?>
    </div>
    <?php if ($hasUpi): ?>
    <div class="pane" id="p-upi" <?= $upiOn ? '' : 'hidden' ?>>
      <img class="qr" src="<?= $e($qr['upi']['qr']) ?>" alt="UPI QR for ₹<?= $e(number_format($due)) ?>" width="260" height="260">
      <p class="note" style="text-align:center" data-t="scan">Scan with GPay / PhonePe / Paytm / BHIM — amount and PNR are filled in.</p>
      <div class="row"><span>UPI ID</span><code id="upiId"><?= $e($qr['upi']['id']) ?></code></div>
      <div class="row"><span data-t="payee">Payee</span><b><?= $e($qr['upi']['name']) ?></b></div>
      <button type="button" class="btn alt" data-copy="upiId" data-t="copyUpi">Copy UPI ID</button>
      <a class="btn" href="<?= $e($qr['upi']['link']) ?>" data-t="openUpi">Open UPI app</a>
    </div>
    <?php endif; ?>
    <?php if ($hasEsewa): ?>
    <div class="pane" id="p-esewa" <?= $upiOn ? 'hidden' : '' ?>>
      <?php if ($qr['esewa']['qr'] !== ''): ?><img class="qr" src="<?= $e($qr['esewa']['qr']) ?>" alt="<?= $e($npW) ?> QR" width="260" height="260"><?php endif; ?>
      <?php if ($qr['esewa']['id'] !== ''): /* mp4: a library QR without a payee shows the picture only */ ?><div class="row"><span><?= $e((string) ($qr['esewa']['kind'] ?? 'eSewa')) ?> ID</span><code id="esewaId"><?= $e($qr['esewa']['id']) ?></code></div><?php endif; ?>
      <?php if ($qr['esewa']['name'] !== ''): ?><div class="row"><span data-t="payee">Payee</span><b><?= $e($qr['esewa']['name']) ?></b></div><?php endif; ?>
      <div class="row"><span data-t="amtNpr">Amount (NPR)</span><b>NPR <?= $e(number_format((float) $qr['esewa']['npr'])) ?></b></div>
      <p class="note" data-t="esewaNote" data-w="<?= $e($npW) ?>">Send this amount from the <?= $e($npW) ?> app with your PNR in the remarks, then type only the RRN / transaction number of the receipt in the box below.</p>
      <?php if ($qr['esewa']['qr'] !== ''):
          /* pg2: save the QR to the gallery / share it, so the wallet app can scan it from the photos
             (pg2 review: the link takes the picture from the <img> at the tap - never a second copy in the page) */
          $qsrc = (string) $qr['esewa']['qr'];
          $qext = preg_match('~^data:image/(jpe?g|png|webp|gif)~i', $qsrc, $qm) === 1 ? strtolower($qm[1]) : strtolower((string) pathinfo((string) parse_url($qsrc, PHP_URL_PATH), PATHINFO_EXTENSION));
          $qext = in_array($qext, ['jpg', 'jpeg', 'png', 'webp', 'gif'], true) ? ($qext === 'jpeg' ? 'jpg' : $qext) : 'png';
          $qname = $pnr . '-' . (strtolower((string) preg_replace('/[^A-Za-z0-9]+/', '', $npW)) ?: 'wallet') . '-qr.' . $qext; ?>
      <div class="qa">
        <a class="btn alt" id="npSave" href="#" download="<?= $e($qname) ?>" data-t="saveQr">Save QR to photos</a>
        <button type="button" class="btn alt" id="npShare" data-name="<?= $e($qname) ?>" data-t="shareQr">Share</button>
      </div>
      <?php endif; ?>
      <div class="row"><span data-t="remarks">Remarks</span><code id="npRem"><?= $e($pnr) ?></code></div>
      <button type="button" class="btn alt" data-copy="npRem" data-t="copyRem">Copy remarks (PNR)</button>
      <?php if ($qr['esewa']['id'] !== ''): ?><button type="button" class="btn alt" data-copy="esewaId" data-t="copyEsewa" data-w="<?= $e($npW) ?>">Copy <?= $e($npW) ?> ID</button><?php endif; ?>
    </div>
    <?php endif; ?>
    <?php if ($gw !== []): ?>
    <div class="pane" id="p-gw" hidden>
      <?php foreach ($gw as $g): ?>
        <a class="btn" href="<?= $e($g['data']['url']) ?>"><?= $e($g['label']['en']) ?></a>
      <?php endforeach; ?>
      <p class="note" data-t="gwNote">You return here after the bank page. The office confirms the ticket.</p>
    </div>
    <?php endif; ?>
  </div>

  <form class="card" id="proof" enctype="multipart/form-data" autocomplete="off">
    <b data-t="paid">Paid? Tell us</b>
    <label for="utr" data-t="utr">UTR / RRN / transaction number</label>
    <input type="text" id="utr" name="utr" inputmode="text" maxlength="40" placeholder="e.g. 4321 8765 1234">
    <label for="shot" data-t="shot">or a screenshot</label>
    <input type="file" id="shot" name="screenshot" accept="image/*">
    <input type="hidden" name="pnr" value="<?= $e($pnr) ?>">
    <input type="hidden" name="k" value="<?= $e($key) ?>">
    <input type="hidden" name="amount" value="<?= $e($due) ?>">
    <input type="hidden" name="method" id="method" value="<?= isset($upiOn) && !$upiOn && $hasEsewa ? 'esewa' : 'upi' ?>">
    <input type="hidden" name="<?= $e(CSRF_TOKEN_NAME) ?>" value="<?= $e($csrf) ?>">
    <p class="err" id="err" role="alert"></p>
    <button type="submit" class="btn ok" data-t="send">Send for verification</button>
  </form>
  <?php elseif ($state === 'paid'): ?>
  <div class="card state" id="paidok"><div class="big">✅</div>
    <p><b data-t="paidT">Payment successful</b></p>
    <a class="btn ok" href="<?= $e($paidDest) ?>" data-t="openT">Open ticket</a></div>
  <?php elseif ($state === 'verifying'): ?>
  <div class="card state" id="verifying"><div class="big">⏳</div>
    <p><b data-t="verifying">Payment verify hudai chha</b></p>
    <p class="note"><span data-t="verifyNote">The office checks it, usually within</span> <?= $e(Settings::getString('verify_time_text', '1–3 minutes')) ?>. <span data-t="leave">You can leave this page — the ticket comes on WhatsApp and in My Bookings.</span></p>
    <a class="btn alt" href="/#/my" data-t="myB">My Bookings</a></div>
  <?php elseif ($state === 'rejected'): ?>
  <div class="card state"><div class="big">⚠️</div><p data-t="rejected">The payment could not be verified. Please call the office.</p>
    <a class="btn" href="tel:+<?= $e($helpT) ?>">📞 <?= $e($help) ?></a></div>
  <?php else: ?>
  <div class="card state"><div class="big">⌛</div><p data-t="over">Time is over — the berths went back on sale. Your details are kept on the booking card.</p>
    <a class="btn" href="/#/" data-t="again">Book again</a></div>
  <?php endif; ?>
  <p class="note" style="text-align:center"><span data-t="help">Help</span>: <a href="tel:+<?= $e($helpT) ?>"><?= $e($help) ?></a> · <a href="/#/" data-t="home">Home</a></p>
<?php endif; ?>
<?php endif; ?>
</main>
<?= PaySheet::markup() ?>
<?= PaySheet::js() ?>
<?php /* pj1 (1 Dec 2026): the full-screen pay journey on top of PaySheet - switch pay_journey_on, default off (includes/payjourney.php) */
require_once INCLUDE_PATH . '/payjourney.php';
if ($booking !== null && PayJourney::on()) {
    echo PayJourney::tags(['amount' => $showAmt, 'cur' => $showCur, 'pnr' => $pnr, 'merchant' => $merchant, 'brand' => $brand,
        'route' => $owns && $leg ? $leg['from_city'] . ' → ' . $leg['to_city'] : '', 'date' => $owns && $leg ? formatDate((string) $leg['travel_date']) : '']);
} ?>
<script>
(function () {
  var W = {
    en: { late: 'Hold time is over — if you already paid, send the UTR now.', // the rest of the English is the markup
      payWith: 'Pay ₹{amt} with {app}', lastUsed: 'Last used', errOff: 'Instant UPI is off just now — please pay with the QR below.',
      errHold: 'The hold is almost over — pay with the QR below and send the UTR.', errPart: 'Part of this booking is already paid — use the QR below.',
      errBank: 'The bank did not give a QR just now — tap again in a moment, or use the QR below.', errMany: 'Too many tries — please wait a minute.',
      errNet: 'No internet — check the connection and tap again.', errOld: 'This page is out of date — opening it again…',
      shareText: '{brand} bus ticket {pnr} — amount {amt}. Scan this QR from the gallery in your wallet app and write {pnr} in the remarks.', copied: 'Copied',
      errPaid: 'This booking already has a payment — it is being confirmed. Please do not pay again.', holdQr: 'Long-press the QR to save it' },
    hi: { who: 'यह पेज बुकिंग करने वाले फ़ोन से खोलें, या मोबाइल से My Bookings में देखें।', myB: 'My Bookings', pay: 'भुगतान राशि', held: 'बर्थ रखी गई है', card: 'कार्ड / बैंक',
      scan: 'GPay / PhonePe / Paytm / BHIM से स्कैन करें — राशि और PNR भरे हुए हैं।', payee: 'प्राप्तकर्ता', copyUpi: 'UPI ID कॉपी करें', openUpi: 'UPI ऐप खोलें',
      amtNpr: 'राशि (NPR)', esewaNote: 'eSewa ऐप से यह राशि भेजें, remarks में PNR लिखें, फिर रसीद का सिर्फ़ RRN / ट्रांज़ैक्शन नंबर नीचे के बॉक्स में लिखें।', copyEsewa: 'eSewa ID कॉपी करें', gwNote: 'बैंक पेज के बाद आप यहीं लौटेंगे। टिकट ऑफिस पक्का करता है।',
      paid: 'भुगतान किया? बताइए', utr: 'UTR / RRN / ट्रांज़ैक्शन नंबर', shot: 'या स्क्रीनशॉट', send: 'जाँच के लिए भेजें', verifying: 'भुगतान की जाँच हो रही है',
      verifyNote: 'ऑफिस जाँचता है, आमतौर पर', leave: 'आप यह पेज छोड़ सकते हैं — टिकट WhatsApp और My Bookings में आएगा।', rejected: 'भुगतान सत्यापित नहीं हुआ। कृपया ऑफिस को फ़ोन करें।',
      over: 'समय खत्म — बर्थ फिर बिक्री में। आपकी जानकारी बुकिंग कार्ड में है।', late: 'होल्ड का समय खत्म — भुगतान कर दिया हो तो अभी UTR भेजें।', again: 'फिर बुक करें', help: 'मदद', home: 'होम', copied: 'कॉपी हुआ', need: 'UTR लिखें या स्क्रीनशॉट जोड़ें',
      paidT: 'भुगतान सफल', openT: 'टिकट खोलें', instT: 'Instant UPI — सेकंडों में टिकट', instS: 'UPI ऐप में भुगतान करें; बैंक यहीं अपने आप पक्का करता है।', instAny: 'किसी भी UPI ऐप से भुगतान', instQr: 'स्कैन के लिए QR दिखाएँ', otherWays: 'भुगतान के दूसरे तरीके',
      payWith: '{app} से ₹{amt} भुगतान करें', lastUsed: 'पिछली बार', trust: '🔒 ICICI Bank · सुरक्षित भुगतान · पैसा सीधे कंपनी के खाते में',
      errOff: 'Instant UPI अभी बंद है — नीचे के QR से भुगतान करें।', errHold: 'होल्ड का समय खत्म होने वाला है — नीचे के QR से भुगतान कर UTR भेजें।', errPart: 'कुछ राशि पहले ही दी जा चुकी है — नीचे का QR इस्तेमाल करें।',
      errBank: 'बैंक ने अभी QR नहीं दिया — थोड़ी देर में फिर दबाएँ, या नीचे का QR लें।', errMany: 'बहुत बार हो गया — एक मिनट रुकें।', errNet: 'नेट नहीं — कनेक्शन देखकर फिर दबाएँ।', errOld: 'पेज पुराना हो गया — फिर खोल रहे हैं…',
      saveQr: 'QR फ़ोटो में सेव करें', shareQr: 'शेयर करें', remarks: 'Remarks', copyRem: 'Remarks (PNR) कॉपी करें',
      shareText: '{brand} बस टिकट {pnr} — राशि {amt}। यह QR वॉलेट ऐप में गैलरी से स्कैन करें और remarks में {pnr} लिखें।',
      errPaid: 'इस बुकिंग का भुगतान पहले ही आ चुका है — पक्का हो रहा है। दोबारा भुगतान न करें।', holdQr: 'QR को देर तक दबाकर सेव करें' },
    ne: { who: 'यो पेज बुकिङ गरेको फोनबाट खोल्नुहोस्, वा मोबाइलले My Bookings मा हेर्नुहोस्।', myB: 'My Bookings', pay: 'तिर्नुपर्ने रकम', held: 'बर्थ राखिएको छ', card: 'कार्ड / बैंक',
      scan: 'GPay / PhonePe / Paytm / BHIM ले स्क्यान गर्नुहोस् — रकम र PNR भरिएको छ।', payee: 'पाउने', copyUpi: 'UPI ID कपी', openUpi: 'UPI एप खोल्नुहोस्',
      amtNpr: 'रकम (NPR)', esewaNote: 'eSewa एपबाट यो रकम पठाउनुहोस्, remarks मा PNR लेख्नुहोस्, अनि रसिदको RRN / कारोबार नम्बर मात्र तलको बक्समा लेख्नुहोस्।', copyEsewa: 'eSewa ID कपी', gwNote: 'बैंक पेजपछि यहीँ फर्किनुहुन्छ। टिकट अफिसले पक्का गर्छ।',
      paid: 'तिर्नुभयो? भन्नुहोस्', utr: 'UTR / RRN / कारोबार नम्बर', shot: 'वा स्क्रिनसट', send: 'जाँचका लागि पठाउनुहोस्', verifying: 'भुक्तानी जाँच हुँदैछ',
      verifyNote: 'अफिसले जाँच्छ, प्रायः', leave: 'यो पेज छोड्न सक्नुहुन्छ — टिकट WhatsApp र My Bookings मा आउँछ।', rejected: 'भुक्तानी पुष्टि भएन। कृपया अफिसमा फोन गर्नुहोस्।',
      over: 'समय सकियो — बर्थ फेरि बिक्रीमा। तपाईंको विवरण बुकिङ कार्डमा छ।', late: 'होल्ड समय सकियो — तिरिसक्नुभएको भए अहिले UTR पठाउनुहोस्।', again: 'फेरि बुक गर्नुहोस्', help: 'सहयोग', home: 'होम', copied: 'कपी भयो', need: 'UTR लेख्नुहोस् वा स्क्रिनसट थप्नुहोस्',
      paidT: 'भुक्तानी सफल', openT: 'टिकट खोल्नुहोस्', instT: 'Instant UPI — सेकेन्डमै टिकट', instS: 'UPI एपमा तिर्नुहोस्; बैंकले यहीँ आफैँ पक्का गर्छ।', instAny: 'जुनसुकै UPI एपबाट तिर्नुहोस्', instQr: 'स्क्यान गर्न QR देखाउनुहोस्', otherWays: 'तिर्ने अरू तरिका',
      payWith: '₹{amt} {app} बाट तिर्नुहोस्', lastUsed: 'पछिल्लो पटक', trust: '🔒 ICICI Bank · सुरक्षित भुक्तानी · पैसा सिधै कम्पनीको खातामा',
      errOff: 'Instant UPI अहिले बन्द छ — तलको QR बाट तिर्नुहोस्।', errHold: 'होल्ड समय सकिन लाग्यो — तलको QR बाट तिरेर UTR पठाउनुहोस्।', errPart: 'केही रकम तिरिसकिएको छ — तलको QR प्रयोग गर्नुहोस्।',
      errBank: 'बैंकले अहिले QR दिएन — केही बेरपछि फेरि थिच्नुहोस्, वा तलको QR प्रयोग गर्नुहोस्।', errMany: 'धेरै पटक भयो — एक मिनेट पर्खनुहोस्।', errNet: 'नेट छैन — जडान हेरेर फेरि थिच्नुहोस्।', errOld: 'पेज पुरानो भयो — फेरि खोल्दैछौं…',
      saveQr: 'QR फोटोमा सेभ गर्नुहोस्', shareQr: 'सेयर गर्नुहोस्', remarks: 'Remarks', copyRem: 'Remarks (PNR) कपी',
      shareText: '{brand} बस टिकट {pnr} — रकम {amt}। यो QR वालेट एपमा ग्यालरीबाट स्क्यान गर्नुहोस्, remarks मा {pnr} लेख्नुहोस्।',
      errPaid: 'यो बुकिङको भुक्तानी आइसकेको छ — पक्का हुँदैछ। फेरि नतिर्नुहोस्।', holdQr: 'QR मा लामो थिचेर सेभ गर्नुहोस्' }
  };
<?php if ($one): echo PayPage::i18nJs(); endif; ?>
  var EN = {}; document.querySelectorAll('[data-t]').forEach(function (el) { EN[el.getAttribute('data-t')] = el.textContent; });
  /* pj5: the phone's language is also kept in the shg_lang cookie (speed2 sends the app only that language's words) -
     this page reads it when the app never stored one here, and writes it when the customer picks a language */
  var LANGS = { ne: 1, hi: 1, en: 1 }, lang = '';
  try { lang = localStorage.getItem('shg:lang') || ''; } catch (e) {}
  if (!LANGS[lang]) { var lm = /(?:^|;\s*)shg_lang=(ne|hi|en)(?:;|$)/.exec(document.cookie || ''); lang = lm ? lm[1] : 'ne'; }
  var keepLang = function (l) {
    if (!LANGS[l]) return;
    try { localStorage.setItem('shg:lang', l); } catch (e) {}
    try { document.cookie = 'shg_lang=' + l + '; path=/; max-age=31536000; SameSite=Lax' + (location.protocol === 'https:' ? '; Secure' : ''); } catch (e) {}
  };
  if (!W[lang]) lang = 'en';
  function tr(k) { return (W[lang] && W[lang][k]) || EN[k] || k; }
  var hooks = [];   /* pg2: parts drawn by script (the remembered UPI app) follow the language too */
  function apply() {
    document.documentElement.lang = lang;
    /* mp4: data-w = the QR row's own wallet word (Khalti, Global IME) - never "eSewa" over another wallet */
    document.querySelectorAll('[data-t]').forEach(function (el) { var t = tr(el.getAttribute('data-t')), w = el.getAttribute('data-w'); el.textContent = w ? t.split('eSewa').join(w) : t; });
    document.querySelectorAll('.lang button').forEach(function (b) { b.classList.toggle('on', b.getAttribute('data-l') === lang); });
    hooks.forEach(function (f) { f(); });
  }
  document.querySelectorAll('.lang button').forEach(function (b) { b.addEventListener('click', function () { var l = b.getAttribute('data-l'); if (!LANGS[l]) return; lang = l; keepLang(l); apply(); }); });
  apply();

  document.querySelectorAll('.tabs button').forEach(function (b) {
    b.addEventListener('click', function () {
      document.querySelectorAll('.tabs button').forEach(function (x) { x.classList.toggle('on', x === b); });
      document.querySelectorAll('.pane').forEach(function (p) { p.hidden = p.id !== 'p-' + b.getAttribute('data-pane'); });
      var m = document.getElementById('method'); if (m) m.value = b.getAttribute('data-pane') === 'esewa' ? 'esewa' : 'upi';
    });
  });
  /* pg2 review: the clipboard, else the old copy command (in-app browsers), else the caller's own fallback */
  var copyText = function (text, ok, no) {
    var old = function () {
      var r = false;
      try { var ta = document.createElement('textarea'); ta.value = text; ta.setAttribute('readonly', ''); ta.style.cssText = 'position:fixed;top:0;left:0;opacity:0';
        document.body.appendChild(ta); ta.select(); r = document.execCommand('copy'); ta.remove(); } catch (e) { r = false; }
      if (r) ok(); else if (no) no();
    };
    try { if (navigator.clipboard && window.isSecureContext) { navigator.clipboard.writeText(text).then(ok, old); return; } } catch (e) {}
    old();
  };
  document.querySelectorAll('[data-copy]').forEach(function (b) {
    b.addEventListener('click', function () {
      copyText(document.getElementById(b.getAttribute('data-copy')).textContent, function () { b.textContent = tr('copied') + ' ✓'; });
    });
  });

  var timer = document.getElementById('timer'), end = 0, ticking = false;
  var tick = function () {
    var s = Math.max(0, Math.round((end - Date.now()) / 1000)), c = document.getElementById('clock');
    if (s <= 0 || !c) { ticking = false; timer.innerHTML = '<span data-t="late"></span>'; timer.firstChild.textContent = tr('late'); return; }
    c.textContent = Math.floor(s / 60) + ':' + ('0' + (s % 60)).slice(-2);
    setTimeout(tick, 1000);
  };
  /* pg2 review: a tap keeps the hold longer (the bank page / Instant UPI) - the page's clock follows the server */
  var holdTo = function (sec) {
    if (!timer || !(sec > 0)) return;
    var n = Date.now() + sec * 1000;
    if (n < end + 5000) return;
    end = n;
    if (!ticking) { timer.innerHTML = '<span data-t="held"></span><span id="clock"></span>'; timer.firstChild.textContent = tr('held'); ticking = true; tick(); }
  };
  if (timer) { end = Date.now() + (+timer.getAttribute('data-left') || 0) * 1000; ticking = true; tick(); }

  /* pg2: what the server decided for the way back from the bank; the URL forgets it (a reload never replays it) */
  var PNR = <?= json_encode($pnr) ?>, KEY = <?= json_encode($one && !$owns ? '' : $key) ?>, CSRF = <?= json_encode($csrf) ?>;
  var PG = <?= json_encode($pg) ?>, PGUAT = <?= json_encode($pgUat) ?>, AMT = <?= json_encode((float) $due) ?>;
  var SHOWN = <?= json_encode($showAmt) ?>, CUR = <?= json_encode($showCur) ?>, TEL = <?= json_encode($helpT) ?>, MERCHANT = <?= json_encode($merchant) ?>, BRAND = <?= json_encode($brand) ?>;
  var NPRA = <?= json_encode((float) $npr) ?>, AMTF = <?= json_encode(number_format($due)) ?>;
  var VAMT = <?= json_encode($vAmt) ?>, VCUR = <?= json_encode($vCur) ?>, cA = SHOWN, cC = CUR;   /* the amount / currency the sheets show */
  var QS = null; try { QS = new URLSearchParams(location.search); } catch (e) {}
  var BACK = QS ? QS.get('upi') : null;
  if (QS && (QS.has('pg') || QS.has('upi'))) { QS.delete('pg'); QS.delete('upi'); try { history.replaceState(null, '', location.pathname + (QS.toString() ? '?' + QS : '')); } catch (e) {} }

  var form = document.getElementById('proof');
  if (form) form.addEventListener('submit', function (e) {
    e.preventDefault();
    var err = document.getElementById('err'); err.textContent = '';
    if (!form.utr.value.trim() && !(form.screenshot.files && form.screenshot.files.length)) { err.textContent = tr('need'); return; }
    var btn = form.querySelector('button[type=submit]'); btn.disabled = true;
    var fd = new FormData(form);
    fetch('/api/payment.php', { method: 'POST', credentials: 'same-origin', headers: { 'X-CSRF-Token': fd.get('<?= $e(CSRF_TOKEN_NAME) ?>') }, body: fd })
      .then(function (r) { return r.json(); })
      .then(function (j) {
        if (j && j.ok) {
          if (!window.PaySheet) { location.reload(); return; }
          var mv = document.getElementById('method'), nep = !!mv && mv.value === 'esewa' && NPRA > 0;
          cA = nep ? NPRA : AMT; cC = nep ? 'NPR' : 'INR';
          PaySheet.open('verify', { amount: cA, cur: cC, onClose: function () { location.reload(); } });
          watch(false);
        } else { err.textContent = (j && j.error) || 'Error'; btn.disabled = false; }
      })
      .catch(function () { err.textContent = tr('errNet'); btn.disabled = false; });
  });

  /* pg1: one watcher for every way the money can arrive (office check, bank e-mail bot, ICICI
     status) - the animated sheet shows it the moment the server knows. pg2: a decline of the QR
     on screen shows at once (fail + a fresh QR); paid at the bank but not takeable = held. */
  var sheetRef = '', retry = null, onIntent = null;
  /* app1226: the money is in and the ticket is confirmed -> the ticket itself. A reload stays on this page when a
     balance is left (an advance: ₹500 paid, ₹1,700 at boarding) and asked the passenger to pay again. */
  var TICKET = <?= json_encode($one && $owns && !$staff && $booking !== null ? PayPage::ticketDest($pnr) : '') ?>;
  function toTicket() { if (TICKET) { location.href = TICKET; } else { location.reload(); } }
  function held(d) { PaySheet.held({ amount: cA, cur: cC, tel: TEL ? '+' + TEL : '', uat: !!(d && d.uat) || PGUAT }); }
  function watch(fast) {
    if (!window.PaySheet) return;
<?php if ($one && (!$owns || $staff)): ?>
    return;   /* pay1: the public level and staff mode never poll */
<?php endif; ?>
    PaySheet.poll({ pnr: PNR, k: KEY, csrf: CSRF, fast: fast, ref: sheetRef,
      onTick: function (d) {
        holdTo(d.expiresIn);
        var it = d.intent;
        if (onIntent) onIntent(it);                     /* a QR kept for this tab that the bank closed is dropped */
        if (!it || !sheetRef || it.ref !== sheetRef) return;
        if (it.state === 'failed') { PaySheet.stop(); PaySheet.fail({ uat: !!d.uat, retry: retry }); }
        else if (it.state === 'expired') { PaySheet.retime(0); }
        else if (it.state === 'held') { PaySheet.stop(); held(d); }
      },
      onPaid: function (d) {
        if (d.status === 'confirmed') { PaySheet.success({ amount: cA, cur: cC, href: TICKET || location.href.split('#')[0] }); return; }
        /* the bank says paid, the ticket is still being confirmed (UAT test, or a person checks it) */
        PaySheet.success({ amount: cA, cur: cC, bankOnly: true, uat: !!d.uat, stay: true, trust: sheetRef ? MERCHANT : '' });
        if (!d.uat) { PaySheet.poll({ pnr: PNR, k: KEY, csrf: CSRF, fast: false, confirmedOnly: true, onPaid: toTicket }); }
      },
      onHeld: held,
      onOver: function () { location.reload(); } });
  }
  if (document.getElementById('paidok')) {
    PaySheet.success({ amount: SHOWN, cur: CUR, href: <?= json_encode($paidDest) ?> });
  } else if (PG === 'ok' && window.PaySheet) {
    /* back from the bank: money received (the server checked), the ticket is being confirmed (or a UAT test) */
    PaySheet.success({ amount: SHOWN, cur: CUR, bankOnly: true, uat: PGUAT, stay: true, trust: MERCHANT });
    if (!PGUAT) { PaySheet.poll({ pnr: PNR, k: KEY, csrf: CSRF, fast: true, confirmedOnly: true, onPaid: toTicket }); }
  } else if (PG === 'held' && window.PaySheet) {
    held(null);
  } else if (PG === 'wait' && window.PaySheet) {
    PaySheet.open('wait', { amount: SHOWN, cur: CUR, uat: PGUAT, trust: MERCHANT });
    watch(true);
  } else if (PG === 'fail' && window.PaySheet) {
<?php if ($one && (!$owns || $staff)): /* pay1: no bank page for the public level or staff mode, not even its URL */ ?>
    PaySheet.fail({ uat: PGUAT });
<?php else: ?>
    PaySheet.fail({ uat: PGUAT, retry: function () { location.href = '/payment/initiate_payment.php?pnr=' + encodeURIComponent(PNR) + (KEY ? '&k=' + encodeURIComponent(KEY) : ''); } });
<?php endif; ?>
  } else if (document.getElementById('verifying')) {
    cA = VAMT; cC = VCUR;
    PaySheet.open('verify', { amount: cA, cur: cC });
    watch(false);
  } else if (timer) {
    watch(false);
  }

  /* pg1: Instant UPI. pg2: zero wait (the QR is fetched while the page is idle and kept for this
     tab), the last UPI app first, "did not open" -> QR + other apps, errors in the page's language. */
  var hero = document.getElementById('instant');
  if (hero && window.PaySheet) {
    var APPS = PaySheet.apps, perr = document.getElementById('psErr'), busy = null, busyPre = false, tapping = false, upi = null, CK = 'shg:upi:' + PNR + ':' + AMT;
    var store = function (u) { try { if (u) sessionStorage.setItem(CK, JSON.stringify(u)); else sessionStorage.removeItem(CK); } catch (e) {} };
    var forget = function () { upi = null; store(null); };
    var fresh = function () {
      if (!upi) { try { upi = JSON.parse(sessionStorage.getItem(CK) || 'null'); } catch (e) { upi = null; } }
      return upi && upi.upi && upi.until - Date.now() > 90000 ? upi : null;
    };
    /* pg2 review: the bank closed the QR this tab keeps (declined / expired / paid) - never launch it again */
    onIntent = function (it) { if (it && it.state !== 'open' && fresh() && it.ref === upi.ref) forget(); };
    var lastApp = function () { var a = ''; try { a = localStorage.getItem('shg:upiApp') || ''; } catch (e) {} return APPS[a] ? a : ''; };
    /* pg2 review: an app is remembered only once it really opened; one that did not open is forgotten */
    var remember = function (app) { if (!APPS[app]) return; try { localStorage.setItem('shg:upiApp', app); } catch (e) {} paint(); };
    var unremember = function (app) { if (app && lastApp() === app) { try { localStorage.removeItem('shg:upiApp'); } catch (e) {} paint(); } };
    var errText = function (e) {
      var c = e && e.code, m = (e && e.msg) || '';
      if (c === 409) return tr(/hold/i.test(m) ? 'errHold' : (/part/i.test(m) ? 'errPart' : (/already/i.test(m) ? 'errPaid' : 'errOff')));
      if (c === 429) return tr('errMany');
      if (c === 419) return tr('errOld');
      return c ? tr('errBank') : tr('errNet');
    };
    var post = function (body) {
      return fetch('/api/paylive.php', { method: 'POST', credentials: 'same-origin', keepalive: body.action === 'open',
        headers: { 'Content-Type': 'application/json', 'X-CSRF-Token': CSRF }, body: JSON.stringify(body) })
        .then(function (r) { return r.json().then(function (j) { return [r.status, j]; }, function () { return [r.status, null]; }); })
        .then(function (x) { if (!x[1] || !x[1].ok) { var er = new Error('paylive'); er.code = x[0]; er.msg = (x[1] && x[1].error) || ''; throw er; } return x[1].data; });
    };
    var getUpi = function (prefetch, app, again) {
      if (busy) return busy;
      busyPre = !!prefetch;
      busy = post({ action: 'upi', pnr: PNR, k: KEY, prefetch: prefetch ? 1 : 0, app: app || 'any', again: again ? 1 : 0 })
        .then(function (d) { d.until = Date.now() + (d.expiresIn || 0) * 1000; upi = d; store(d); return d; });
      busy.then(function () { busy = null; busyPre = false; }, function () { busy = null; busyPre = false; });
      return busy;
    };
    /* one tap at a time: the buttons AND the app tiles wait while the bank makes the QR */
    var setBusy = function (on) {
      tapping = on;
      ['psAny', 'psScan'].forEach(function (id) { var b = document.getElementById(id); b.disabled = on; b.setAttribute('aria-busy', on ? 'true' : 'false'); });
      var box = document.getElementById('psApps'); box.classList.toggle('busy', on); box.setAttribute('aria-busy', on ? 'true' : 'false');
      box.querySelectorAll('a').forEach(function (a) { if (on) a.setAttribute('aria-disabled', 'true'); else a.removeAttribute('aria-disabled'); });
    };
    var launch = function (u, app) {
      var gone = false, off = function () { gone = true; }, away = function () { gone = true; remember(app); }, vis = function () { if (document.hidden) away(); };
      window.addEventListener('pagehide', away); window.addEventListener('blur', off); document.addEventListener('visibilitychange', vis);
      location.href = app ? PaySheet.appLink(u.upi, app) : u.upi;
      setTimeout(function () {
        window.removeEventListener('pagehide', away); window.removeEventListener('blur', off); document.removeEventListener('visibilitychange', vis);
        if (!gone && !document.hidden) { unremember(app); PaySheet.noApp(app ? APPS[app][0] : 'UPI'); }
      }, app ? 1500 : 2500);
    };
    var tell = function (u, app, again) { /* the tap: keep the hold, grow this QR's window, count the funnel - never blocks the app */
      post({ action: 'open', pnr: PNR, k: KEY, ref: u.ref, app: app, again: again ? 1 : 0 }).then(function (d) {
        u.until = Date.now() + d.expiresIn * 1000; store(u); if (sheetRef === u.ref) PaySheet.retime(d.expiresIn);
      }, function (e) {
        if (e.code !== 410 && e.code !== 409) return;
        forget();
        if (sheetRef !== u.ref) return;
        if (e.code === 409) PaySheet.warn(errText(e)); else PaySheet.retime(0);
      });
    };
    var sheet = function (u, app, showQr) {
      sheetRef = u.ref;
      retry = function () { forget(); start(app, !PaySheet.touch); };
      PaySheet.open('wait', { amount: u.amount, seconds: Math.max(0, Math.round((u.until - Date.now()) / 1000)), uat: u.uat, qr: u.qr,
        showQr: showQr || !PaySheet.touch, trust: MERCHANT, app: app, apps: PaySheet.touch ? Object.keys(APPS) : null,
        onApp: function (k) { start(k, false); }, again: PaySheet.touch ? function () { launch(u, app); } : null,
        renew: function () { forget(); start(app, showQr); } });
      watch(true);
    };
    var start = function (app, showQr, after, again) {
      if (tapping) return;                               /* a second tap while the bank makes the QR: ignored */
      perr.textContent = '';
      var how = app || (showQr ? 'qr' : 'any'), go = function (u, told) {
        sheet(u, app, showQr);
        if (told) tell(u, how, again);
        if (PaySheet.touch && !showQr) setTimeout(function () { launch(u, app); }, 200);
        if (after) after();
      };
      var u = fresh();
      if (u) { go(u, true); return; }
      var joined = !!busy && busyPre;                    /* the tap met the idle fetch: the tap still tells the server */
      setBusy(true);
      getUpi(false, how, again).then(function (u2) { setBusy(false); go(u2, joined); }, function (e) {
        setBusy(false);
        /* the sheet may be waiting for money already on its way: a note there, never "did not go through" */
        if (PaySheet.isOpen()) PaySheet.warn(errText(e), e.code === 409 ? null : function () { start(app, showQr); });
        else perr.textContent = errText(e);
        if (e.code === 419) setTimeout(function () { location.reload(); }, 1500);
      });
    };
    var paint = function () { /* the remembered UPI app first, highlighted; the big button names it */
      var a = lastApp(), box = document.getElementById('psApps'), L = document.getElementById('psAnyL'), A = document.getElementById('psAnyA');
      box.querySelectorAll('a').forEach(function (x) { x.classList.remove('last'); var s = x.querySelector('.ps-last'); if (s) s.remove(); });
      if (!a || !PaySheet.touch) { L.setAttribute('data-t', 'instAny'); L.textContent = tr('instAny'); A.hidden = false; return; }
      var tile = box.querySelector('[data-app="' + a + '"]');
      if (tile) { box.insertBefore(tile, box.firstChild); tile.classList.add('last'); var s = document.createElement('span'); s.className = 'ps-last'; s.textContent = tr('lastUsed'); tile.appendChild(s); }
      L.removeAttribute('data-t'); L.textContent = tr('payWith').split('{app}').join(APPS[a][0]).split('{amt}').join(AMTF); A.hidden = true;
    };
    if (PaySheet.touch) document.getElementById('psApps').hidden = false;
    paint(); hooks.push(paint);
    document.querySelectorAll('#psApps a').forEach(function (a) { a.addEventListener('click', function (ev) { ev.preventDefault(); start(a.getAttribute('data-app'), false); }); });
    document.getElementById('psAny').addEventListener('click', function () { start(PaySheet.touch ? lastApp() : '', false); });
    document.getElementById('psScan').addEventListener('click', function () { start('', true); });
    /* back from an app that is not installed (Android fallback ?upi=<app>, or the old #upi): that app is
       not remembered, the same tap goes on with the QR (not counted twice) */
    var missed = function (name, app) { unremember(app); start('', true, function () { PaySheet.noApp(name); }, true); };
    if (BACK !== null) missed(APPS[BACK] ? APPS[BACK][0] : 'UPI', BACK);
    else if (location.hash === '#upi') { try { history.replaceState(null, '', location.pathname + location.search); } catch (e) {} missed('UPI', ''); }
    window.addEventListener('hashchange', function () { if (location.hash === '#upi') { try { history.replaceState(null, '', location.pathname + location.search); } catch (e) {} missed('UPI', ''); } });
    /* zero wait: the bank's QR is fetched once the page is idle (never for a Nepal sale / ICICI off - no hero then) */
    var pre = function () {
      if (fresh() || BACK !== null) return;
      getUpi(true, '').then(null, function (e) {
        if (e.code === 409 && !/hold|part/i.test(e.msg || '')) { hero.hidden = true; var oh = document.querySelector('.other-h'); if (oh) oh.hidden = true; }
      });
    };
    if (window.requestIdleCallback) requestIdleCallback(pre, { timeout: 2500 }); else setTimeout(pre, 1200);
  }

  /* pg2: Nepal QR - save it to the gallery / share it (the wallet app scans from photos), copy the remarks */
  var npImg = document.querySelector('#p-esewa img.qr'), npSave = document.getElementById('npSave');
  if (npSave) npSave.addEventListener('click', function (ev) { if (npImg && npImg.src) npSave.href = npImg.src; else ev.preventDefault(); });
  var share = document.getElementById('npShare');
  if (share) share.addEventListener('click', function () {
    var img = npImg, name = share.getAttribute('data-name') || (PNR + '-qr.png');
    var text = tr('shareText').split('{brand}').join(BRAND).split('{pnr}').join(PNR).split('{amt}').join('रू ' + Number(NPRA).toLocaleString('en-IN'));
    /* no share sheet and no clipboard (some in-app browsers): say how to keep the QR */
    var copy = function () { copyText(text, function () { share.textContent = tr('copied') + ' ✓'; }, function () { share.textContent = tr('holdQr'); }); };
    var plain = function () { if (navigator.share) navigator.share({ title: PNR, text: text }).then(null, function (e) { if (!e || e.name !== 'AbortError') copy(); }); else copy(); };
    if (!img || !window.File || !navigator.canShare) { plain(); return; }
    fetch(img.src).then(function (r) { return r.blob(); }).then(function (b) {
      var f = new File([b], name, { type: b.type || 'image/png' });
      if (!navigator.canShare({ files: [f] })) { plain(); return; }
      return navigator.share({ files: [f], title: PNR, text: text }).then(null, function (e) { if (!e || e.name !== 'AbortError') plain(); });
    }).catch(plain);
  });
<?php if ($one): echo PayPage::js(); endif; ?>
})();
</script>
</body>
</html>
