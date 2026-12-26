<?php
/**
 * pay1 (30 Nov 2026): the ONE payment page's body - smartpay.php includes this inside <main>
 * only when pay_one_page_on = 1 (PayPage, includes/paypage.php). Display only: every form posts
 * to pay.php's two existing handlers (pending proof / pay-at-boarding claim), nothing here
 * confirms money. Variables come from smartpay.php's scope.
 *
 * @var callable $e
 * @var string $pnr @var array $booking @var string $state @var bool $owns @var bool $staff
 * @var float $due @var float $npr @var bool $npFirst @var bool $np @var array $methods
 * @var ?array $leg @var int $left @var bool $hasExp @var ?array $claim @var string $key
 * @var string $csrf @var bool $instant @var string $merchant @var string $help @var string $helpT
 * @var string $paidDest @var array $bank @var bool $onePost
 */
declare(strict_types=1);

$home     = PayPage::homeLinks();
$fl       = PayPage::$flash;
$level    = $staff ? 'staff' : ($owns ? 'owner' : 'public');
$selfQ    = 'pnr=' . rawurlencode($pnr) . ($owns && $key !== '' ? '&k=' . rawurlencode($key) : '');
$action   = '/pay.php?' . $selfQ;
$askPhone = !CodPayClaim::owns($booking, $owns ? $key : '');
$sentNow  = isset($_GET['sent']) || !empty($fl['sent']);
$shotOn   = Settings::getBool('pay_claim_screenshot_on', true);
$isCod    = (int) ($booking['is_cod'] ?? 0) === 1;
$posted   = static fn(string $f): string => $onePost ? (string) ($_POST[$f] ?? '') : '';
$cust     = !PayPage::onStaffHost();
$waNo     = Settings::officeWhatsApp() !== '';

/* the ways to pay the adapters gave (QR adapter first; the card / bank page only where PayPage::methods allowed it) */
$hasUpi = false; $hasEsewa = false; $gw = []; $qr = null;
foreach ($methods as $m) {
    if (($m['data']['kind'] ?? '') === 'qr') {
        $hasUpi = ($m['data']['upi'] ?? null) !== null;
        $hasEsewa = ($m['data']['esewa'] ?? null) !== null;
        $qr = $m['data'];
    } else {
        $gw[] = $m;
    }
}
$npW   = $hasEsewa ? (string) ($qr['esewa']['kind'] ?? 'eSewa') : 'eSewa';
$upiOn = $hasUpi && !($npFirst && $hasEsewa);

/* How the customer says they paid. A refused POST keeps the method it sent (and its tab), so an eSewa
   code is never re-checked as a 12-digit UPI UTR; a correction (rejected / verifying) offers a visible
   "Paid by" that starts at the last proof's own method. pay.php decides what it accepts, as before. */
$mDef   = $npFirst && $hasEsewa ? 'esewa' : 'upi';
$mPost  = $onePost ? strtolower((string) ($_POST['method'] ?? '')) : '';
$mPost  = in_array($mPost, ['upi', 'esewa', 'bank'], true) ? $mPost : '';
$mSel   = $mPost !== '' && (($mPost === 'upi' && $hasUpi) || ($mPost === 'esewa' && $hasEsewa) || ($mPost === 'bank' && $bank !== [])) ? $mPost : $mDef;
$lastM  = in_array($state, ['rejected', 'verifying'], true)
    ? (string) Database::scalar('SELECT method FROM payments WHERE booking_id = :b ORDER BY id DESC LIMIT 1', ['b' => (int) $booking['id']], '') : '';
$mPick  = $mPost !== '' ? $mPost : (in_array($lastM, ['upi', 'esewa', 'bank'], true) ? $lastM : $mDef);
$dueBig   = $npFirst ? 'NPR ' . number_format($npr) : '₹' . number_format($due);
$dueSmall = $npFirst ? '₹' . number_format($due) : '≈ NPR ' . number_format($npr);
$askUrl   = shg_pay_url($pnr);   // the PUBLIC link (no k) - safe to pass on
$askText  = 'S Hari Global · ' . $pnr . ' · ' . ($npFirst ? 'रू ' . number_format($npr) : '₹' . number_format($due, 2));

/** The ways-to-pay card (tabs). $form = a proof form follows (bank tab only then), $gwOk = the card / bank page tab. */
$ways = static function (bool $withBank, bool $gwOk) use ($e, $pnr, $due, $hasUpi, $hasEsewa, $qr, $gw, $npW, $upiOn, $npFirst, $bank, $onePost, $mSel): void {
    if (!$hasUpi && !$hasEsewa && ($gw === [] || !$gwOk) && ($bank === [] || !$withBank)) {
        return;
    }
    $bankOn = $withBank && $bank !== [];
    $gwShow = $gwOk && $gw !== [];
    $first  = $hasEsewa && $npFirst ? 'esewa' : ($hasUpi ? 'upi' : ($hasEsewa ? 'esewa' : ($bankOn ? 'bank' : 'gw')));
    if ($onePost && (($mSel === 'upi' && $hasUpi) || ($mSel === 'esewa' && $hasEsewa) || ($mSel === 'bank' && $bankOn))) {
        $first = $mSel;   // a refused POST: the tab the customer paid with stays open
    }
    ?>
  <div class="card" id="pp1Ways">
    <div class="tabs" role="tablist">
      <?php if ($hasEsewa && $npFirst): ?><button type="button" class="<?= $first === 'esewa' ? 'on' : '' ?>" data-pane="esewa" role="tab">🇳🇵 <?= $e($npW) ?></button><?php endif; ?>
      <?php if ($hasUpi): ?><button type="button" class="<?= $first === 'upi' ? 'on' : '' ?>" data-pane="upi" role="tab">🇮🇳 UPI</button><?php endif; ?>
      <?php if ($hasEsewa && !$npFirst): ?><button type="button" class="<?= $first === 'esewa' ? 'on' : '' ?>" data-pane="esewa" role="tab">🇳🇵 <?= $e($npW) ?></button><?php endif; ?>
      <?php if ($bankOn): ?><button type="button" class="<?= $first === 'bank' ? 'on' : '' ?>" data-pane="bank" role="tab" data-t="bankT">Bank transfer</button><?php endif; ?>
      <?php if ($gwShow): ?><button type="button" class="<?= $first === 'gw' ? 'on' : '' ?>" data-pane="gw" role="tab" data-t="card">Card / Bank</button><?php endif; ?>
    </div>
    <?php if ($hasUpi): $u = $qr['upi']; ?>
    <div class="pane" id="p-upi" <?= $first === 'upi' ? '' : 'hidden' ?>>
      <?php if ((string) ($u['qr'] ?? '') !== ''): ?><img class="qr" src="<?= $e($u['qr']) ?>" alt="UPI QR for ₹<?= $e(number_format($due)) ?>" width="260" height="260"><?php endif; ?>
      <?php if ((string) ($u['static'] ?? '') !== ''): ?>
      <p class="note" style="text-align:center"><?= $u['static'] !== '-' ? 'UPI ID: ' . $e($u['static']) . ' — ' : '' ?>₹<?= $e(number_format($due, 2)) ?> आफैं भर्नुहोस्, remarks मा <?= $e($pnr) ?> · type ₹<?= $e(number_format($due, 2)) ?> yourself, put <?= $e($pnr) ?> in the remarks</p>
      <?php else: ?>
      <p class="note" style="text-align:center" data-t="scan">Scan with GPay / PhonePe / Paytm / BHIM — amount and PNR are filled in.</p>
      <?php endif; ?>
      <p class="note pp1-mupi" id="pp1Mupi" role="status" hidden data-t="mupiNote">That app did not open — scan the QR or copy the UPI ID.</p>
      <?php if ((string) ($u['link'] ?? '') !== ''): ?>
      <div class="pp1-apps" id="pp1Apps" data-link="<?= $e($u['link']) ?>" role="group" aria-label="UPI apps">
        <a href="<?= $e($u['link']) ?>" data-app="gpay" rel="nofollow"><span style="background:#1a73e8">G</span>GPay</a>
        <a href="<?= $e($u['link']) ?>" data-app="phonepe" rel="nofollow"><span style="background:#5f259f">Pe</span>PhonePe</a>
        <a href="<?= $e($u['link']) ?>" data-app="paytm" rel="nofollow"><span style="background:#00b9f1">Pt</span>Paytm</a>
        <a href="<?= $e($u['link']) ?>" data-app="bhim" rel="nofollow"><span style="background:#f47920">B</span>BHIM</a>
      </div>
      <?php endif; ?>
      <div class="row"><span>UPI ID</span><code id="upiId"><?= $e($u['id']) ?></code></div>
      <?php if ((string) ($u['name'] ?? '') !== ''): ?><div class="row"><span data-t="payee">Payee</span><b><?= $e($u['name']) ?></b></div><?php endif; ?>
      <button type="button" class="btn alt" data-copy="upiId" data-t="copyUpi">Copy UPI ID</button>
      <?php if ((string) ($u['link'] ?? '') !== ''): ?><a class="btn pp1-go" href="<?= $e($u['link']) ?>" data-keep="1" data-t="openUpi">Open UPI app</a><?php endif; ?>
    </div>
    <?php endif; ?>
    <?php if ($hasEsewa): $w = $qr['esewa']; ?>
    <div class="pane" id="p-esewa" <?= $first === 'esewa' ? '' : 'hidden' ?>>
      <?php if ((string) $w['qr'] !== ''): ?><img class="qr" src="<?= $e($w['qr']) ?>" alt="<?= $e($npW) ?> QR" width="260" height="260"><?php endif; ?>
      <?php if ((string) $w['id'] !== ''): ?><div class="row"><span><?= $e($npW) ?> ID</span><code id="esewaId"><?= $e($w['id']) ?></code></div><?php endif; ?>
      <?php if ((string) $w['name'] !== ''): ?><div class="row"><span data-t="payee">Payee</span><b><?= $e($w['name']) ?></b></div><?php endif; ?>
      <div class="row"><span data-t="amtNpr">Amount (NPR)</span><b>NPR <?= $e(number_format((float) $w['npr'])) ?></b></div>
      <p class="note" data-t="esewaNote" data-w="<?= $e($npW) ?>">Send this amount from the <?= $e($npW) ?> app with your PNR in the remarks, then type only the RRN / transaction number of the receipt in the box below.</p>
      <?php if ((string) $w['qr'] !== ''):
          $qsrc = (string) $w['qr'];
          $qext = preg_match('~^data:image/(jpe?g|png|webp|gif)~i', $qsrc, $qm) === 1 ? strtolower($qm[1]) : strtolower((string) pathinfo((string) parse_url($qsrc, PHP_URL_PATH), PATHINFO_EXTENSION));
          $qext = in_array($qext, ['jpg', 'jpeg', 'png', 'webp', 'gif'], true) ? ($qext === 'jpeg' ? 'jpg' : $qext) : 'png';
          $qname = $pnr . '-' . (strtolower((string) preg_replace('/[^A-Za-z0-9]+/', '', $npW)) ?: 'wallet') . '-qr.' . $qext; ?>
      <div class="qa">
        <a class="btn alt" id="npSave" href="#" download="<?= $e($qname) ?>" data-keep="1" data-t="saveQr">Save QR to photos</a>
        <button type="button" class="btn alt" id="npShare" data-name="<?= $e($qname) ?>" data-keep="1" data-t="shareQr">Share</button>
      </div>
      <?php endif; ?>
      <div class="row"><span data-t="remarks">Remarks</span><code id="npRem"><?= $e($pnr) ?></code></div>
      <button type="button" class="btn alt" data-copy="npRem" data-t="copyRem">Copy remarks (PNR)</button>
      <?php if ((string) $w['id'] !== ''): ?><button type="button" class="btn alt" data-copy="esewaId" data-t="copyEsewa" data-w="<?= $e($npW) ?>">Copy <?= $e($npW) ?> ID</button><?php endif; ?>
    </div>
    <?php endif; ?>
    <?php if ($bankOn): ?>
    <div class="pane" id="p-bank" <?= $first === 'bank' ? '' : 'hidden' ?>>
      <dl class="pp1-bank">
        <?php foreach ($bank as $r): ?><dt><?= $e((string) ($r[0] ?? '')) ?></dt><dd><?= $e((string) ($r[1] ?? '')) ?></dd><?php endforeach; ?>
      </dl>
      <div class="row"><span data-t="remarks">Remarks</span><code id="bkRem"><?= $e($pnr) ?></code></div>
      <button type="button" class="btn alt" data-copy="bkRem" data-t="copyRem">Copy remarks (PNR)</button>
      <p class="note" data-t="bankNote">After the transfer, attach the bank receipt below.</p>
    </div>
    <?php endif; ?>
    <?php if ($gwShow): ?>
    <div class="pane" id="p-gw" <?= $first === 'gw' ? '' : 'hidden' ?>>
      <?php foreach ($gw as $g): ?>
        <a class="btn" href="<?= $e($g['data']['url']) ?>" data-keep="1"><?= $e($g['label']['en']) ?></a>
      <?php endforeach; ?>
      <p class="note" data-t="gwNote">You return here after the bank page. The office confirms the ticket.</p>
    </div>
    <?php endif; ?>
  </div>
<?php
};

/** The pending / rejected proof form - pay.php's own handler (UTR shape, one use per UTR, screenshot alone always accepted). */
$proofForm = static function (string $id, string $title, bool $pick = false) use ($e, $action, $askPhone, $shotOn, $fl, $posted, $due, $hasEsewa, $npW, $bank, $mSel, $mPick, $csrf): void {
    ?>
  <form class="card pp1-form" id="<?= $e($id) ?>" method="post" enctype="multipart/form-data" action="<?= $e($action) ?>" autocomplete="off">
    <b data-t="<?= $e($title) ?>"><?= $title === 'fixUtr' ? 'Send a corrected UTR' : 'Paid? Tell us' ?></b>
    <?php if ((string) $fl['err'] !== ''): ?>
    <p class="err" role="alert"><?= $e($fl['err']) ?><?php if ((int) $fl['code'] === 422): ?><br><span data-t="hint422">Leave the number empty and attach the screenshot.</span><?php endif; ?></p>
    <?php endif; ?>
    <?php if ($pick): /* a correction: how it was paid, visible (no tabs above this form to say it) */ ?>
    <label id="<?= $e($id) ?>PaidBy" data-t="paidBy">Paid by</label>
    <div class="seg" role="radiogroup" aria-labelledby="<?= $e($id) ?>PaidBy">
      <label><input type="radio" name="method" value="upi"<?= $mPick === 'upi' ? ' checked' : '' ?>> UPI</label>
      <?php if ($hasEsewa || $mPick === 'esewa'): ?><label><input type="radio" name="method" value="esewa"<?= $mPick === 'esewa' ? ' checked' : '' ?>> <?= $e($npW) ?></label><?php endif; ?>
      <?php if ($bank !== [] || $mPick === 'bank'): ?><label><input type="radio" name="method" value="bank"<?= $mPick === 'bank' ? ' checked' : '' ?>> <span data-t="bankW">Bank</span></label><?php endif; ?>
    </div>
    <?php endif; ?>
    <div class="pp1-utr">
      <label for="<?= $e($id) ?>Utr" data-t="utr">UTR / RRN / transaction number</label>
      <input type="text" id="<?= $e($id) ?>Utr" name="utr" inputmode="text" maxlength="40" autocapitalize="characters" spellcheck="false" placeholder="e.g. 4321 8765 1234" value="<?= $e($posted('utr')) ?>">
    </div>
    <?php if ($shotOn): ?>
    <label for="<?= $e($id) ?>Shot" class="pp1-shotl" data-t="shot">or a screenshot</label>
    <input type="file" id="<?= $e($id) ?>Shot" name="shot" accept="image/jpeg,image/png,image/webp">
    <p class="note pp1-bankhint" hidden data-t="bankShot">Attach the bank transfer receipt (picture) - no number needed.</p>
    <?php endif; ?>
    <?php if ($askPhone): ?>
    <label for="<?= $e($id) ?>Phone" data-t="phone">Booking mobile</label>
    <input type="tel" id="<?= $e($id) ?>Phone" name="phone" maxlength="15" required inputmode="numeric" autocomplete="tel" value="<?= $e($posted('phone')) ?>">
    <?php endif; ?>
    <input type="hidden" name="amount" value="<?= $e($due) ?>">
    <?php if (!$pick): ?>
    <input type="hidden" name="method" id="method" value="<?= $e($mSel) ?>">
    <?php endif; ?>
    <input type="hidden" name="<?= $e(CSRF_TOKEN_NAME) ?>" value="<?= $e($csrf) ?>">
    <button type="submit" class="btn ok" data-t="send">Send for verification</button>
    <p class="note" data-t="officeOnly">Only the office confirms it, after checking the bank.</p>
  </form>
<?php
};

/** "Ask someone to pay": the public link (no key), the share sheet or WhatsApp. */
$askCard = static function () use ($e, $askUrl, $askText): void {
    ?>
  <div class="card pp1-ask">
    <a class="btn alt" id="pp1Ask" href="<?= $e('https://wa.me/?text=' . rawurlencode($askText . ' · ' . $askUrl)) ?>" data-url="<?= $e($askUrl) ?>" data-text="<?= $e($askText) ?>" target="_blank" rel="noopener" data-t="askT">Ask someone to pay</a>
  </div>
<?php
};

/** The office WhatsApp button; $en = its English words (the script builds EN from the markup). */
$waBtn = static function (string $text, string $label, string $en = 'WhatsApp the office') use ($e): void {
    $u = PayPage::officeWa($text);
    if ($u === '') {
        return;
    }
    echo '    <a class="btn wa" href="' . $e($u) . '" target="_blank" rel="noopener" data-t="' . $e($label) . '">' . $e($en) . '</a>' . "\n";
};
?>
<?php if ((string) $fl['err'] !== '' && !in_array($state, ['pay', 'rejected', 'verifying', 'board'], true)): ?>
  <div class="card pp1-flash" role="alert"><p class="err"><?= $e($fl['err']) ?></p></div>
<?php endif; ?>
<?php if (in_array($state, ['pay', 'rejected', 'board', 'board_sent', 'due_after', 'verifying'], true)): ?>
  <div class="card" id="pp1Head" data-state="<?= $e($state) ?>" data-level="<?= $e($level) ?>" data-keepon="<?= $owns && !$staff && $state === 'pay' && !$isCod ? '1' : '0' ?>" data-csrfn="<?= $e(CSRF_TOKEN_NAME) ?>">
    <?php if ($state === 'board' || $state === 'board_sent'): ?><div class="pp1-chip" data-t="board">🚌 Pay on boarding</div><?php endif; ?>
    <div class="amt"><div><small data-t="<?= $state === 'due_after' ? 'stillDue' : 'pay' ?>"><?= $state === 'due_after' ? 'Still due' : 'Amount to pay' ?></small><b><?= $e($dueBig) ?></b><small><?= $e($dueSmall) ?></small></div>
      <div style="text-align:right"><small>PNR</small><div class="pnr"><?= $e($pnr) ?></div></div></div>
    <?php if ((float) ($booking['advance_amount'] ?? 0) > 0 && in_array($state, ['pay', 'rejected', 'verifying'], true)):
        /* adv1 (20 Dec 2026): the advance holds the berth; the rest at boarding or online; it is not refunded */
        require_once INCLUDE_PATH . '/advancepay.php'; ?>
      <div class="note" style="margin-top:6px;font-weight:700">💵 अग्रिम · Advance ₹<?= $e(number_format((float) $booking['advance_amount'])) ?> — बाँकी · Balance ₹<?= $e(number_format(max(0, (float) $booking['total_amount'] - (float) $booking['advance_amount']))) ?> बस चढ्दा वा online · at boarding or online<br><?= $e(AdvancePay::NO_REFUND) ?></div>
    <?php endif; ?>
    <?php if ($owns && $leg !== null): ?>
      <div class="note" style="margin-top:6px"><?= $e($leg['from_city'] . ' → ' . $leg['to_city']) ?> · <?= $e(formatDate((string) $leg['travel_date'])) ?> · <?= $e((string) Boarding::stopDisplay((string) $leg['boarding_stop'])['name']) ?><?= $leg['boarding_time'] ? ' ' . $e(substr((string) $leg['boarding_time'], 0, 5)) : '' ?></div>
    <?php endif; ?>
    <?php if ($owns && $state === 'pay' && $left > 0): ?>
      <div class="timer" id="timer" data-left="<?= (int) $left ?>"><span data-t="held">Berths held for</span><span id="clock">--:--</span></div>
    <?php elseif ($owns && $state === 'pay' && $hasExp): ?>
      <div class="timer"><span data-t="late">Hold time is over — if you already paid, send the UTR now.</span></div>
    <?php endif; ?>
    <div class="steps" aria-hidden="true"><i class="on"></i><i class="<?= $state !== 'pay' ? 'on' : '' ?>"></i><i></i></div>
  </div>
<?php endif; ?>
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
  <?php $ways($owns && !$staff, $owns && !$staff); ?>
  <?php if (!$staff): $proofForm('pp1Proof', 'paid', false); endif; ?>
  <?php $askCard(); ?>
  <?php if ($owns && !$staff && $cust && PayPage::splitOk($booking, $due)): ?>
  <div class="card pp1-ask"><a class="btn alt" href="/#/ticket/<?= $e(rawurlencode($pnr)) ?>" data-t="split">🤝 Split the fare with friends</a></div>
  <?php endif; ?>
<?php elseif ($state === 'rejected'): ?>
  <div class="card pp1-warn" role="status"><div class="big">⚠️</div>
    <p><b data-t="rejT">Your last payment proof could not be verified.</b></p>
    <p class="note" data-t="rejS">Send a clearer UTR or screenshot below — or pay now if you have not paid yet.</p></div>
  <?php if (!$staff): $proofForm('pp1Proof', 'paid', true); endif; ?>
  <details class="card pp1-more"<?= $staff ? ' open' : '' ?>><summary data-t="notPaid">I have not paid yet — show ways to pay</summary>
  <?php $ways($owns && !$staff, false); ?>
  </details>
  <?php $waBtn('मेरो बुकिङ ' . $pnr . ' को भुक्तानी बारे सोध्नु छ।', 'waOffice'); ?>
<?php elseif ($state === 'verifying'): ?>
  <?php if ($sentNow): ?><div class="card pp1-sent" role="status" data-t="sent">✅ Sent — the office is checking it</div><?php endif; ?>
  <?php if ($owns && !$staff): /* id="verifying" opens the full-screen "checking" sheet - never over a refused correction (its error is in the form below) */ ?>
  <div class="card state" id="<?= (string) $fl['err'] === '' ? 'verifying' : 'pp1Verifying' ?>"><div class="big">⏳</div>
    <p><b data-t="verifying">Payment verify hudai chha</b></p>
    <p class="note"><span data-t="verifyNote">The office checks it, usually within</span> <?= $e(Settings::getString('verify_time_text', '1–3 minutes')) ?>. <span data-t="leave">You can leave this page — the ticket comes on WhatsApp and in My Bookings.</span></p>
    <a class="btn alt" href="<?= $e($home['my']) ?>" data-t="myB">My Bookings</a></div>
  <?php else: ?>
  <div class="card state" id="pp1Checking"><div class="big">⏳</div>
    <p><b data-t="verPubT">Your payment is being checked — please do not pay again.</b></p>
    <p class="note" data-t="leave">You can leave this page — the ticket comes on WhatsApp and in My Bookings.</p></div>
  <?php endif; ?>
  <?php if (!$staff): ?>
  <details class="card pp1-more"<?= (string) $fl['err'] !== '' ? ' open' : '' ?>><summary data-t="fixUtr">Send a corrected UTR</summary>
  <?php $proofForm('pp1Fix', 'fixUtr', true); ?>
  </details>
  <?php endif; ?>
<?php elseif ($state === 'board'): ?>
  <?php if ($owns && !$staff && (float) ($booking['advance_amount'] ?? 0) > 0):   /* app1226: say what WAS paid before asking for the rest */ ?>
  <div class="card state" id="pp1Adv"><div class="big">✅</div>
    <p><b>अग्रिम ₹<?= $e(number_format((float) $booking['total_amount'] - $due)) ?> पुग्यो — सिट पक्का भयो</b><br><small>Advance received, your seat is confirmed</small></p>
    <p class="note">बाँकी ₹<?= $e(number_format($due)) ?> बस चढ्दा तिर्नुहोस्, चाहे अहिले नै · Pay the balance at boarding, or now below</p>
    <a class="btn ok" href="<?= $e(PayPage::ticketDest($pnr)) ?>">🎫 टिकट खोल्नुहोस् · Open ticket</a></div>
  <?php endif; ?>
  <p class="note pp1-lead" data-t="boardNote">Pay cash when you board, or online now — UPI / Nepal QR, no fee.</p>
  <?php $ways(false, false); ?>
  <?php if (!$staff): ?>
  <form class="card pp1-form" id="pp1Claim" method="post" action="<?= $e($action) ?>" autocomplete="off"<?= $shotOn ? ' enctype="multipart/form-data"' : '' ?>>
    <b data-t="claimT">Paid? Send the UTR</b>
    <?php if ((string) $fl['err'] !== ''): ?><p class="err" role="alert"><?= $e($fl['err']) ?></p><?php endif; ?>
    <label id="pp1PaidBy" data-t="paidBy">Paid by</label>
    <div class="seg" role="radiogroup" aria-labelledby="pp1PaidBy">
      <?php $mDef = $npFirst && $hasEsewa ? 'esewa' : 'upi'; $mNow = $onePost ? (string) ($_POST['method'] ?? $mDef) : $mDef; ?>
      <label><input type="radio" name="method" value="upi"<?= $mNow !== 'esewa' ? ' checked' : '' ?>> UPI</label>
      <?php if ($hasEsewa): ?><label><input type="radio" name="method" value="esewa"<?= $mNow === 'esewa' ? ' checked' : '' ?>> <?= $e($npW) ?></label><?php endif; ?>
    </div>
    <label for="pp1ClaimUtr" data-t="utr">UTR / RRN / transaction number</label>
    <input type="text" id="pp1ClaimUtr" name="utr" maxlength="40" required inputmode="text" autocapitalize="characters" spellcheck="false" placeholder="UPI: १२ अङ्क · 12 digits" value="<?= $e($posted('utr')) ?>">
    <?php if ($askPhone): ?>
    <label for="pp1ClaimPhone" data-t="phone">Booking mobile</label>
    <input type="tel" id="pp1ClaimPhone" name="phone" maxlength="15" required inputmode="numeric" autocomplete="tel" value="<?= $e($posted('phone')) ?>">
    <?php endif; ?>
    <?php if ($shotOn): ?>
    <label for="pp1ClaimShot" data-t="shot2">Payment screenshot (optional)</label>
    <input type="file" id="pp1ClaimShot" name="shot" accept="image/jpeg,image/png,image/webp">
    <?php endif; ?>
    <input type="hidden" name="<?= $e(CSRF_TOKEN_NAME) ?>" value="<?= $e($csrf) ?>">
    <button type="submit" class="btn ok" data-t="send">Send for verification</button>
    <p class="note" data-t="officeOnly">Only the office confirms it, after checking the bank.</p>
  </form>
  <?php endif; ?>
  <?php $askCard(); ?>
<?php elseif ($state === 'board_sent'): ?>
  <?php if ($sentNow): ?><div class="card pp1-sent" role="status" data-t="sent">✅ Sent — the office is checking it</div><?php endif; ?>
  <div class="card pp1-chk" role="status">
    <b data-t="boardSentT">⏳ Your payment is being checked</b>
    <p><?= $e(($claim['method'] ?? '') === 'esewa' ? $npW : 'UPI') ?> · UTR …<?= $e(substr((string) ($claim['utr'] ?? ''), -4)) ?><?= (float) ($claim['amount'] ?? 0) > 0 ? ' · ₹' . $e(number_format((float) $claim['amount'], 2)) : '' ?></p>
    <p data-t="boardSentS">Once the office matches it with the bank, the ticket shows PAID. Please do not pay again meanwhile; if it is not found, pay cash on the bus.</p>
  </div>
  <?php $waBtn('मेरो बुकिङ ' . $pnr . ' को भुक्तानी बारे सोध्नु छ।', 'waOffice'); ?>
<?php elseif ($state === 'due_after'): ?>
  <p class="note pp1-lead" data-t="dueNote">Pay what is still due with the QR, then send the UTR to the office on WhatsApp.</p>
  <?php $ways(false, false); ?>
  <?php $waBtn('मेरो बुकिङ ' . $pnr . ' को बाँकी ' . ($npFirst ? 'रू ' . number_format($npr) : '₹' . number_format($due, 2)) . ' तिरें। UTR: ', 'waSendUtr', 'Send the UTR on WhatsApp'); ?>
<?php elseif ($state === 'attempt'): ?>
  <div class="card state" data-state="attempt" data-level="<?= $e($level) ?>"><div class="big">⏳</div>
    <p><b data-t="attT">If you just paid on the bank page, do not pay again — it is being checked.</b></p>
    <p class="note" data-t="attS">The ticket comes on WhatsApp and in My Bookings once the bank confirms it.</p>
    <?php $waBtn('मेरो बुकिङ ' . $pnr . ' को भुक्तानी बैंक पेजबाट गरें।', 'waOffice'); ?>
    <a class="btn alt" href="<?= $e(appUrl('#/my')) ?>" data-t="myB">My Bookings</a>
    <p class="note"><a href="/pay.php?pnr=<?= $e(rawurlencode($pnr)) ?>" data-t="attNo">Not paid yet? Show ways to pay</a></p></div>
<?php elseif ($state === 'paid'): ?>
  <?php if ($paidDest !== '' && !$onePost): ?>
  <div class="card state" id="paidok" data-state="paid" data-level="<?= $e($level) ?>"><div class="big">✅</div>
    <p><b data-t="paidT">Payment successful</b></p>
    <a class="btn ok" href="<?= $e($paidDest) ?>" data-t="openT">Open ticket</a></div>
  <?php elseif ($owns && $staff): ?>
  <div class="card state" id="pp1Desk" data-state="paid" data-level="<?= $e($level) ?>"><div class="big">✅</div>
    <p><b data-t="paidDesk">Paid. Back to desk</b></p>
    <a class="btn ok" href="/admin/" data-t="deskBtn">Back to desk</a></div>
  <?php else: ?>
  <div class="card state" data-state="paid" data-level="<?= $e($level) ?>"><div class="big">✅</div>
    <p><b data-t="paidPub">Payment approved — this ticket is fully paid. Please do not pay again.</b></p>
    <?php if ($owns && $onePost): $td = PayPage::ticketDest($pnr); if ($td !== ''): ?><a class="btn ok" href="<?= $e($td) ?>" data-t="openT">Open ticket</a><?php endif; endif; ?>
    <?php $waBtn('मेरो बुकिङ ' . $pnr . ' बारे सोध्नु छ।', 'waOffice'); ?>
  </div>
  <?php endif; ?>
<?php else: /* over: cancelled / expired */ ?>
  <div class="card state" data-state="over" data-level="<?= $e($level) ?>"><div class="big">⌛</div>
    <?php if ((string) ($booking['status'] ?? '') === 'cancelled'): ?>
    <p data-t="cancelled">This booking is cancelled.</p>
    <?php else: ?>
    <p data-t="over">Time is over — the berths went back on sale. Your details are kept on the booking card.</p>
    <?php endif; ?>
    <?php if (PayPage::expiredRecently($booking)): ?>
    <?php $waBtn('मेरो बुकिङ ' . $pnr . ' को भुक्तानी गरें। UTR: ', 'waUtr', 'Paid already? Send the UTR on WhatsApp'); ?>
    <?php elseif ((string) ($booking['status'] ?? '') === 'cancelled'): ?>
    <?php $waBtn('मेरो बुकिङ ' . $pnr . ' बारे सोध्नु छ।', 'waOffice'); ?>
    <?php endif; ?>
    <a class="btn" href="<?= $e($home['home']) ?>" data-t="again">Book again</a></div>
<?php endif; ?>
  <p class="note" style="text-align:center"><span data-t="help">Help</span>: <a href="tel:+<?= $e($helpT) ?>"><?= $e($help) ?></a> · <a href="<?= $e($home['home']) ?>" data-t="home">Home</a><?php if ($home['desk'] !== ''): ?> · <a href="<?= $e($home['desk']) ?>" data-t="deskBtn">Back to desk</a><?php endif; ?></p>
