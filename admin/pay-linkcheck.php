<?php
/**
 * =====================================================================
 *  admin/pay-linkcheck.php — UPI लिंक जाँच · UPI link check (pg3-00, 30 Nov 2026).
 *  Super admin only.
 *
 *  Live data 1 Oct - 30 Nov 2026: 13 online UPI attempts, 0 paid (11 real
 *  customers, ₹44,200). The first suspect is the link: upiLink() sends pa, pn,
 *  am, cu, tn only and was never tried at a real fare. This page is the owner's
 *  step O0:
 *
 *   1. today's exact link + QR for a chosen amount and PNR (pay it from GPay,
 *      PhonePe, Paytm and BHIM into the company's own eazypay account);
 *   2. a box for the text the ICICI eazypay QR reads as (any QR reader);
 *   3. the parameter diff (pa, pn, am, cu, tn, mc, tr, mode, sign, others) and
 *      a warning when the bank QR is signed (an added amount breaks it);
 *   4. the O0 grid: 4 apps x ₹1,800 / ₹3,400 - opened / warning / limit /
 *      refused, the payee name seen, the PNR in the alert mail;
 *   5. the decision (keep / switch to the bank fields / wait for ICICI
 *      production) and the guarded switch upi_link_bankqr_on (default OFF).
 *
 *  A new file because pg2 is editing admin/pay-lab.php. Every save is audited.
 *  Nothing here confirms a booking or moves money.
 * =====================================================================
 */
declare(strict_types=1);
require __DIR__ . '/_guard.php';
$admin = admin_boot();
if (!Auth::isSuperadmin()) {
    http_response_code(403);
    exit('Super admin only');
}
require_once INCLUDE_PATH . '/qr.php';
require_once INCLUDE_PATH . '/upilinkcheck.php';
if (!class_exists('BankApi') && is_file(INCLUDE_PATH . '/bankapi.php')) {
    require_once INCLUDE_PATH . '/bankapi.php';   // only to say whether pay.php uses its own dynamic link
}

$e   = static fn($v): string => Security::e((string) $v);
$str = static fn($v): string => is_string($v) ? $v : '';   // a form field sent as an array is ''
$me  = (int) ($admin['id'] ?? 0);

/* ------------------------------ saves ------------------------------ */
$flash = [];
if (($_SERVER['REQUEST_METHOD'] ?? 'GET') === 'POST') {
    $act = $str($_POST['act'] ?? '');
    if (!Security::verifyCsrf()) {
        $flash[] = ['bad', 'Session expired — page फेरि खोल्नुहोस् · reload the page'];
    } elseif (!Security::rateLimit('paylinkcheck', (string) $me, 60, 600)) {
        $flash[] = ['bad', 'धेरै पटक भयो — केही मिनेट पर्खनुहोस् · too many tries'];
    } elseif ($act === 'template') {
        $notice = '';
        $why = UpiLinkCheck::saveTemplate($str($_POST['bankqr'] ?? ''), $me, $notice);
        $flash[] = $why === '' ? ['ok', 'बैंक QR text सेभ भयो · saved'] : ['bad', $why];
        if ($why === '' && $notice !== '') {
            $flash[] = ['bad', $notice];
        }
    } elseif ($act === 'grid') {
        $n = UpiLinkCheck::saveGrid(is_array($_POST['o0'] ?? null) ? $_POST['o0'] : [], $me);
        $flash[] = ['ok', $n > 0 ? 'O0 नतिजा सेभ भयो · saved (' . $n . ' changed)' : 'केही फेरिएन · nothing changed'];
    } elseif ($act === 'decision') {
        $why = UpiLinkCheck::saveDecision($str($_POST['choice'] ?? ''), $str($_POST['note'] ?? ''), $me);
        $flash[] = $why === '' ? ['ok', 'निर्णय लेखियो · decision written down'] : ['bad', $why];
    } elseif ($act === 'switch') {
        $on  = $str($_POST['on'] ?? '') === '1';
        $why = UpiLinkCheck::setSwitch($on, !empty($_POST['tested']), $me);
        $flash[] = $why === '' ? ['ok', $on ? 'ग्राहकको UPI लिंक अब बैंक फिल्डमा · the bank-field link is ON' : 'ग्राहकको UPI लिंक आजकै · the ordinary link is back'] : ['bad', $why];
    }
}

/* ------------------------------ what to show ------------------------------ */
$amount = is_numeric($_GET['amount'] ?? null) ? (float) $_GET['amount'] : 1800.0;
$amount = $amount >= 1 && $amount <= 100000 ? round($amount, 2) : 1800.0;
$pnr    = strtoupper(trim($str($_GET['pnr'] ?? '')));
$pnr    = Security::isValidPnr($pnr) ? $pnr : 'SHG-O0-TEST';

$payee    = UpiLinkCheck::payee();
$template = UpiLinkCheck::template();
$info     = UpiLinkCheck::templateInfo($template, $payee['vpa']);
$switchOn = UpiLinkCheck::switchOn();
$tested   = UpiLinkCheck::testedMatches($template);
$plain    = $payee['vpa'] !== '' ? upiLinkPlain($payee['vpa'], $payee['name'], $amount, $pnr) : '';
$bankLink = $payee['vpa'] !== '' && $info['ok'] ? upiLinkBankQr($template, $payee['vpa'], $amount, $pnr) : null;
$live     = $payee['vpa'] !== '' ? upiLink($payee['vpa'], $payee['name'], $amount, $pnr) : '';
$diff     = $template !== '' && $plain !== '' ? UpiLinkCheck::diff($plain, $template) : [];
$grid     = UpiLinkCheck::grid();
$prog     = UpiLinkCheck::gridProgress($grid);
$dec      = UpiLinkCheck::decision();
$bankApi  = class_exists('BankApi') && BankApi::upiOn();
$qr       = static function (string $text): string {
    try {
        return $text !== '' ? QrCode::dataUri($text, 6, 4) : '';
    } catch (Throwable $ex) {
        return '';
    }
};
$stateLabel = ['same' => '= उस्तै · same', 'encoding' => '≈ उही मान, फरक लेखाइ · same value, written differently', 'differ' => '≠ फरक · differs', 'only_a' => 'आजको मात्र · today only', 'only_b' => 'बैंक QR मात्र · bank only', 'none' => '—'];

admin_header('UPI लिंक जाँच · UPI link check', 'payment-center');
?>
<style>
.lc{max-width:920px}
.lc-card{background:var(--card);border:1px solid var(--line);border-radius:16px;padding:14px;margin:0 0 12px;min-width:0}
.lc-card h2{font-size:16px;margin:0 0 8px}
.lc-hint{font-size:13px;color:var(--mut);margin:0 0 8px}
.lc-flash{border-radius:12px;padding:10px 12px;margin:0 0 10px;font-weight:700}
.lc-flash.ok{background:#e7f8f0;color:#0a5c37}.lc-flash.bad{background:#fdecee;color:#8a1c2b}
.lc-chips{display:flex;flex-wrap:wrap;gap:6px}
.lc-chip{display:inline-block;padding:4px 10px;border-radius:999px;font-size:12.5px;font-weight:800;border:1px solid var(--line)}
.lc-chip.on{background:#e7f8f0;color:#0a5c37;border-color:#7fd3ab}.lc-chip.off{background:#f4f6fb;color:#3b4a63}
.lc-chip.warn{background:#fff4e5;color:#7a4b00;border-color:#f0c27a}.lc-chip.bad{background:#fdecee;color:#8a1c2b;border-color:#f0a3ad}
.lc-form{display:grid;grid-template-columns:repeat(auto-fit,minmax(150px,1fr));gap:8px;align-items:end}
.lc-form label,.lc-cell label{display:grid;gap:4px;font-size:12.5px;font-weight:700;color:var(--mut);min-width:0}
.lc input[type=text],.lc input[type=number],.lc select,.lc textarea{min-height:44px;font-size:16px;padding:8px 10px;border:1px solid var(--line);border-radius:10px;background:var(--card);color:var(--ink);min-width:0;max-width:100%;box-sizing:border-box;width:100%}
.lc textarea{min-height:90px;font-family:ui-monospace,Menlo,Consolas,monospace;font-size:13.5px}
.lc button,.lc .lc-btn{min-height:46px;border-radius:12px;border:1px solid var(--line);background:var(--card);color:var(--ink);font:inherit;font-weight:800;cursor:pointer;padding:0 14px;text-decoration:none;display:inline-flex;align-items:center;justify-content:center}
.lc .pri{background:#0054A8;color:#fff;border-color:#0054A8}
.lc-links{display:grid;grid-template-columns:repeat(auto-fit,minmax(260px,1fr));gap:10px}
.lc-link{border:1px solid var(--line);border-radius:14px;padding:10px;min-width:0}
.lc-link h3{font-size:14px;margin:0 0 6px}
.lc-link code{display:block;word-break:break-all;font-size:12.5px;background:rgba(127,127,127,.08);border-radius:8px;padding:6px 8px;margin:0 0 8px}
.lc-qr{display:block;width:100%;max-width:240px;height:auto;background:#fff;border-radius:12px;padding:8px;box-sizing:border-box;image-rendering:pixelated}
.lc-row{display:flex;gap:6px;flex-wrap:wrap;margin:6px 0 0}
.lc-warn{border-radius:12px;padding:10px 12px;margin:8px 0;font-size:13.5px;background:#fff4e5;color:#7a4b00;border:1px solid #f0c27a}
.lc-warn.bad{background:#fdecee;color:#8a1c2b;border-color:#f0a3ad}
.lc-t{width:100%;border-collapse:collapse;font-size:13px}
.lc-t th,.lc-t td{border-bottom:1px solid var(--line);padding:6px 4px;text-align:left;vertical-align:top;word-break:break-all}
.lc-t th{font-size:12px;color:var(--mut)}
.lc-t td small{display:block;color:var(--mut)}
.lc-t tr.differ td:last-child,.lc-t tr.only_a td:last-child,.lc-t tr.only_b td:last-child{color:#8a1c2b;font-weight:800}
.lc-t tr.same td:last-child{color:#0a5c37;font-weight:800}
.lc-t tr.encoding td:last-child{color:#7a4b00;font-weight:800}
.lc-grid{display:grid;grid-template-columns:repeat(auto-fit,minmax(280px,1fr));gap:10px}
.lc-app{border:1px solid var(--line);border-radius:14px;padding:10px;min-width:0}
.lc-app h3{font-size:14.5px;margin:0 0 6px}
.lc-cell{border-top:1px dashed var(--line);padding:8px 0 0;margin:8px 0 0;display:grid;gap:6px}
.lc-cell b{font-size:13.5px}
.lc-radio{display:flex;gap:8px;align-items:center;min-height:44px;font-weight:700}
.lc-radio input,.lc-chk input{width:22px;height:22px;flex:0 0 22px}
.lc-chk{display:flex;gap:8px;align-items:flex-start;font-weight:700;margin:8px 0;font-size:13.5px}
@media (max-width:560px){
  .lc-t thead{display:none}
  .lc-t tr{display:block;border-bottom:1px solid var(--line);padding:6px 0}
  .lc-t td{display:block;border:0;padding:2px 0}
  .lc-t td[data-h]::before{content:attr(data-h) ' ';font-weight:800;color:var(--mut);font-size:11.5px}
}
</style>
<div class="lc">
  <?php foreach ($flash as [$t, $m]): ?><div class="lc-flash <?= $e($t) ?>" role="status"><?= $e($m) ?></div><?php endforeach; ?>

  <div class="lc-card">
    <h2>🔗 UPI लिंक जाँच · UPI link check (O0)</h2>
    <p class="lc-hint">₹1,800 र ₹3,400 आजकै लिंकबाट GPay, PhonePe, Paytm र BHIM मा कम्पनीकै eazypay खातामा तिर्नुहोस्, नतिजा तल लेख्नुहोस्। ICICI को eazypay QR कुनै QR reader ले पढेर text टाँस्नुहोस्। · Pay ₹1,800 and ₹3,400 through today's link from 4 apps into the company's own account, write the results below, and paste the text of the ICICI eazypay QR.</p>
    <div class="lc-chips">
      <span class="lc-chip <?= $switchOn ? 'on' : 'off' ?>">upi_link_bankqr_on: <?= $switchOn ? 'ON · बैंक फिल्ड' : 'OFF · आजकै लिंक' ?></span>
      <span class="lc-chip <?= !$info['present'] ? 'off' : ($info['ok'] ? 'on' : ($info['signed'] ? 'bad' : 'warn')) ?>">बैंक QR · bank QR: <?= !$info['present'] ? '— टाँसिएको छैन · not pasted' : ($info['ok'] ? '✓ प्रयोग गर्न मिल्छ · usable' : ($info['signed'] ? '✗ signed' : '! ' . 'problem')) ?></span>
      <span class="lc-chip <?= $prog['filled'] === $prog['of'] ? 'on' : 'off' ?>">O0: <?= (int) $prog['filled'] ?>/<?= (int) $prog['of'] ?> · paid <?= (int) $prog['paid'] ?></span>
      <span class="lc-chip <?= $dec['choice'] !== '' ? 'on' : 'off' ?>">निर्णय · decision: <?= $e($dec['choice'] !== '' ? UpiLinkCheck::DECISIONS[$dec['choice']] : '—') ?></span>
    </div>
    <?php if ($bankApi): ?><div class="lc-warn">BankApi dynamic QR (bankapi_* live) is ON: pay.php builds its own link (tr = PNR) instead of upiLink().</div><?php endif; ?>
    <?php if ($payee['vpa'] === ''): ?><div class="lc-warn bad">Settings मा upi_id छैन — कुनै UPI लिंक बन्दैन · no upi_id in Settings.</div><?php endif; ?>
  </div>

  <div class="lc-card">
    <h2>1 · आजको लिंक · Today's link</h2>
    <form method="get" class="lc-form">
      <label>रकम · Amount (₹)<input type="number" name="amount" min="1" max="100000" step="1" inputmode="numeric" value="<?= $e(rtrim(rtrim(number_format($amount, 2, '.', ''), '0'), '.')) ?>"></label>
      <label>PNR (note)<input type="text" name="pnr" maxlength="40" autocapitalize="characters" value="<?= $e($pnr) ?>"></label>
      <button type="submit">↻ बनाउनुहोस् · Build</button>
    </form>
    <div class="lc-row"><a class="lc-btn" href="?amount=1800&amp;pnr=<?= $e(rawurlencode($pnr)) ?>">₹1,800</a><a class="lc-btn" href="?amount=3400&amp;pnr=<?= $e(rawurlencode($pnr)) ?>">₹3,400</a></div>
    <?php if ($plain !== ''): ?>
    <div class="lc-links" style="margin-top:10px">
      <div class="lc-link" data-link="plain">
        <h3>आजको लिंक · today's link <small>(upiLink, switch OFF)</small></h3>
        <code id="lcPlain"><?= $e($plain) ?></code>
        <?php $src = $qr($plain); if ($src !== ''): ?><img class="lc-qr" src="<?= $e($src) ?>" alt="QR: today's UPI link" width="240" height="240"><?php endif; ?>
        <div class="lc-row"><a class="lc-btn pri" href="<?= $e($plain) ?>">📱 UPI app मा खोल्नुहोस् · Open</a><button type="button" data-copy="lcPlain">📋 Copy</button></div>
      </div>
      <?php if ($bankLink !== null): ?>
      <div class="lc-link" data-link="bank">
        <h3>बैंक फिल्ड लिंक · bank-field link <small>(<?= $switchOn ? 'LIVE' : 'preview — not live' ?>)</small></h3>
        <code id="lcBank"><?= $e($bankLink) ?></code>
        <?php $src = $qr($bankLink); if ($src !== ''): ?><img class="lc-qr" src="<?= $e($src) ?>" alt="QR: bank-field UPI link" width="240" height="240"><?php endif; ?>
        <div class="lc-row"><a class="lc-btn" href="<?= $e($bankLink) ?>">📱 Open</a><button type="button" data-copy="lcBank">📋 Copy</button></div>
      </div>
      <?php endif; ?>
    </div>
    <p class="lc-hint" style="margin-top:8px">ग्राहकले अहिले पाउने · customers get now: <b><?= $live === $plain ? 'आजको लिंक · today\'s link' : 'बैंक फिल्ड लिंक · bank-field link' ?></b></p>
    <?php endif; ?>
  </div>

  <div class="lc-card">
    <h2>2 · ICICI eazypay QR को text · the bank QR's text</h2>
    <p class="lc-hint">ICICI ले दिएको eazypay QR कुनै QR reader (Google Lens, phone camera) ले पढ्नुहोस्, आएको <code>upi://pay?…</code> यहाँ टाँस्नुहोस्। खाली सेभ = हटाउने। · Read the eazypay QR with any QR reader and paste the upi://pay?… text. Saving it empty clears it.</p>
    <form method="post">
      <?= Security::csrfField() ?><input type="hidden" name="act" value="template">
      <textarea name="bankqr" rows="3" maxlength="1000" spellcheck="false" autocapitalize="off" placeholder="upi://pay?pa=…@icici&amp;pn=…&amp;mc=…&amp;tr=…"><?= $e($template) ?></textarea>
      <div class="lc-row"><button class="pri" type="submit">💾 सेभ · Save</button></div>
      <?php if ($switchOn): ?><p class="lc-hint" data-retest="1">⚠️ बैंक फिल्ड लिंक ON छ: text फेर्दा लिंक आफैं OFF हुन्छ, फेरि जाँचेर ON गर्नुपर्छ। · The bank-field link is ON: changing this text turns it OFF until the new text is tested and turned ON again.</p><?php endif; ?>
    </form>
    <?php if ($info['signed']): ?>
      <div class="lc-warn bad" data-signed="1"><b>⚠️ यो QR signed छ (sign=…)।</b> रकम थप्दा बैंकको हस्ताक्षर बिग्रन्छ, त्यसैले बैंक फिल्डमा सार्न मिल्दैन। विकल्प: (क) बैंकको QR जस्ताको तस्तै देखाउने, ग्राहकले रकम आफैं लेख्ने, वा (ख) ICICI production (O2) पर्खने। · This QR is signed: adding an amount breaks the signature, so the link cannot be switched to the bank fields. Either show the bank QR as it is (the customer types the amount) or wait for ICICI production (O2).</div>
    <?php endif; ?>
    <?php foreach ($info['problems'] as $p): ?><div class="lc-warn"><?= $e($p) ?></div><?php endforeach; ?>
  </div>

  <?php if ($diff !== []): ?>
  <div class="lc-card">
    <h2>3 · प्यारामिटर तुलना · Parameter diff</h2>
    <p class="lc-hint">बायाँ = आजको लिंक (₹<?= $e(number_format($amount, 2)) ?>, <?= $e($pnr) ?>), दायाँ = बैंक QR। सानो अक्षरमा = लेखिएजस्तै (encoded) — "S+Hari" र "S%20Hari" फरक देखिन्छ। · Left = today's link, right = the bank QR; the small line is the value exactly as written.</p>
    <table class="lc-t">
      <thead><tr><th>param</th><th>आजको · today</th><th>बैंक QR · bank QR</th><th></th></tr></thead>
      <tbody>
      <?php foreach ($diff as $r): ?>
        <tr class="<?= $e($r['state']) ?>" data-param="<?= $e($r['key']) ?>">
          <td><b><?= $e($r['key']) ?></b></td>
          <td data-h="today:"><?= $r['a'] !== null ? $e($r['a']) . '<small>' . $e($r['aRaw']) . '</small>' : '—' ?></td>
          <td data-h="bank:"><?= $r['b'] !== null ? $e($r['b']) . '<small>' . $e($r['bRaw']) . '</small>' : '—' ?></td>
          <td><?= $e($stateLabel[$r['state']] ?? $r['state']) ?></td>
        </tr>
      <?php endforeach; ?>
      </tbody>
    </table>
  </div>
  <?php endif; ?>

  <div class="lc-card">
    <h2>4 · O0 नतिजा · O0 results (4 apps × ₹1,800 / ₹3,400)</h2>
    <p class="lc-hint">हरेक app र रकमका लागि: खुल्यो/तिर्यो, चेतावनी, सीमा, वा मानेन; app मा देखिएको <b>payee नाम अक्षरशः</b>; eazypay alert mail मा PNR आयो कि आएन। · For each app and amount: the outcome, the payee name exactly as shown, and whether the alert mail showed the PNR.<?php if ($grid['at'] !== ''): ?> <small>(saved <?= $e($grid['at']) ?>)</small><?php endif; ?></p>
    <form method="post">
      <?= Security::csrfField() ?><input type="hidden" name="act" value="grid">
      <div class="lc-grid">
        <?php foreach (UpiLinkCheck::APPS as $app => $label): ?>
        <fieldset class="lc-app" data-app="<?= $e($app) ?>">
          <h3><?= $e($label) ?></h3>
          <?php foreach (UpiLinkCheck::AMOUNTS as $amt): $c = $grid['cells'][$app][$amt]; $nm = 'o0[' . $app . '][' . $amt . ']'; ?>
          <div class="lc-cell">
            <b>₹<?= $e(number_format($amt)) ?></b>
            <label>नतिजा · outcome<select name="<?= $e($nm) ?>[out]"><?php foreach (UpiLinkCheck::OUTCOMES as $k => $v): ?><option value="<?= $e($k) ?>"<?= $c['out'] === $k ? ' selected' : '' ?>><?= $e($v) ?></option><?php endforeach; ?></select></label>
            <label>देखिएको payee नाम · payee name seen<input type="text" name="<?= $e($nm) ?>[payee]" maxlength="80" spellcheck="false" value="<?= $e($c['payee']) ?>"></label>
            <label>alert mail मा PNR · PNR in alert mail<select name="<?= $e($nm) ?>[mail]"><?php foreach (UpiLinkCheck::MAIL as $k => $v): ?><option value="<?= $e($k) ?>"<?= $c['mail'] === $k ? ' selected' : '' ?>><?= $e($v) ?></option><?php endforeach; ?></select></label>
          </div>
          <?php endforeach; ?>
        </fieldset>
        <?php endforeach; ?>
      </div>
      <div class="lc-row"><button class="pri" type="submit">💾 नतिजा सेभ · Save results</button></div>
    </form>
  </div>

  <div class="lc-card">
    <h2>5 · निर्णय · Decision</h2>
    <form method="post">
      <?= Security::csrfField() ?><input type="hidden" name="act" value="decision">
      <?php foreach (UpiLinkCheck::DECISIONS as $k => $v): ?>
        <label class="lc-radio"><input type="radio" name="choice" value="<?= $e($k) ?>"<?= $dec['choice'] === $k ? ' checked' : '' ?><?= $k === 'switch' && !$info['ok'] ? ' disabled' : '' ?>> <?= $e($v) ?><?= $k === 'switch' && !$info['ok'] ? ' <small>(' . ($info['signed'] ? 'signed QR' : 'bank QR first') . ')</small>' : '' ?></label>
      <?php endforeach; ?>
      <label style="display:grid;gap:4px;font-size:12.5px;font-weight:700;color:var(--mut);margin-top:6px">कारण · why (optional)<input type="text" name="note" maxlength="300" value="<?= $e($dec['note']) ?>"></label>
      <div class="lc-row"><button class="pri" type="submit">✍️ निर्णय लेख्नुहोस् · Write it down</button></div>
      <?php if ($dec['at'] !== ''): ?><p class="lc-hint" style="margin-top:6px">Written <?= $e($dec['at']) ?></p><?php endif; ?>
    </form>
  </div>

  <div class="lc-card">
    <h2>6 · ग्राहकको लिंक · The customers' link (upi_link_bankqr_on)</h2>
    <p class="lc-hint">अहिले · now: <b><?= $switchOn ? 'ON — बैंक फिल्ड लिंक' : 'OFF — आजकै लिंक (पहिलेजस्तै)' ?></b>. ON गर्न: प्रयोग गर्न मिल्ने बैंक QR, निर्णय "switch", र बैंक फिल्ड लिंकले ₹1,800 र ₹3,400 चारै app मा तिरेको। OFF जहिले पनि। · To turn ON: a usable bank QR, the decision "switch", and the bank-field link paid ₹1,800 and ₹3,400 in all 4 apps. OFF always works.</p>
    <form method="post">
      <?= Security::csrfField() ?><input type="hidden" name="act" value="switch"><input type="hidden" name="on" value="<?= $switchOn ? '0' : '1' ?>">
      <?php if (!$switchOn): ?>
        <label class="lc-chk"><input type="checkbox" name="tested" value="1"> बैंक फिल्ड लिंकले ₹1,800 र ₹3,400 GPay, PhonePe, Paytm र BHIM मा तिर्यो · the bank-field link paid ₹1,800 and ₹3,400 in GPay, PhonePe, Paytm and BHIM</label>
        <button type="submit"<?= !$info['ok'] || $dec['choice'] !== 'switch' ? ' disabled' : '' ?>>⚡ बैंक फिल्ड लिंक ON · Turn ON</button>
      <?php else: ?>
        <?php if (!$tested): ?><div class="lc-warn bad" data-untested="1">⚠️ ON छ, तर सेभ भएको text जाँचिएको text होइन — ग्राहकले आजकै लिंक पाउँछन्। OFF गरेर, नयाँ text जाँचेर फेरि ON गर्नुहोस्। · ON, but the saved text is not the tested one, so customers get the ordinary link. Turn OFF, test the new text, then turn ON again.</div><?php endif; ?>
        <button class="pri" type="submit">↩ आजकै लिंकमा फर्काउनुहोस् · Turn OFF</button>
      <?php endif; ?>
    </form>
  </div>
</div>
<script>
document.querySelectorAll('.lc [data-copy]').forEach(function (b) {
  b.addEventListener('click', function () {
    var el = document.getElementById(b.getAttribute('data-copy')); if (!el) return;
    var t = el.textContent || '';
    var done = function () { var o = b.textContent; b.textContent = '✓ Copied'; setTimeout(function () { b.textContent = o; }, 1400); };
    if (navigator.clipboard && navigator.clipboard.writeText) { navigator.clipboard.writeText(t).then(done, function () {}); }
    else { var r = document.createRange(); r.selectNodeContents(el); var s = getSelection(); s.removeAllRanges(); s.addRange(r); try { document.execCommand('copy'); done(); } catch (x) {} }
  });
});
</script>
<?php admin_footer();
