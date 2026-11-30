<?php
/**
 * admin/agent-deposits.php — एजेन्ट बैंक जम्मा · Agent bank deposits (30 Nov 2026, bank1).
 *
 * TWO VIEWS, one door:
 *   - an AGENT (role agent) sees only their own "🏦 कम्पनीलाई तिर्नुहोस् · Pay the company"
 *     card (admin/_agent-pay.php: what they owe, the company UPI / Nepal QR / bank account,
 *     the report form, their own deposits) and may only REPORT (act=report) for themself;
 *   - the OFFICE (commissions.view) sees the deposits waiting, each with what the bank
 *     ledger shows ("🏦 बैंकमा देखियो · seen in bank": a bank_credits row with the same UTR,
 *     or the agent's AGT code in the remarks and the same amount - a suggestion only), and -
 *     with commissions.pay or as super-admin - Confirm (ONE AgentWallet cash_handover, ref
 *     AGD-<id>, row-locked, idempotent) or Reject (with a reason).
 *
 * Every POST: CSRF, the role check, audited in AgentDeposits (agent.deposit_reported /
 * _confirmed / _rejected, plus AgentWallet's own agent.cash_handover). Post-redirect-get.
 * ?proof=<id> streams the screenshot (the agent: own only; the office: commissions.view).
 * Works before the migration: the page says it is not set up and writes nothing.
 */
declare(strict_types=1);
require __DIR__ . '/_guard.php';
$admin = admin_boot('bookings.view');
require_once INCLUDE_PATH . '/agentdeposits.php';
require_once __DIR__ . '/_agent-pay.php';

$e       = static fn($v): string => Security::e((string) $v);
$me      = (int) ($admin['id'] ?? 0);
$isAgent = Auth::isCounterAgent();
if (!$isAgent) {
    Auth::requireAdmin('commissions.view');
}
$canDecide = !$isAgent && (Auth::isSuperadmin() || Auth::can('commissions.pay'));
$ready     = AgentDeposits::ready();

/* ---- the screenshot ---- */
if (isset($_GET['proof'])) {
    $d = AgentDeposits::get((int) $_GET['proof']);
    if ($d === null || ($isAgent && (int) $d['agent_admin_id'] !== $me) || (string) ($d['proof_file'] ?? '') === '') {
        http_response_code(404);
        exit('Not found');
    }
    require_once INCLUDE_PATH . '/agentpro.php';
    $abs = AgentPro::privateAbs((string) $d['proof_file']);
    if ($abs === null) {
        http_response_code(404);
        exit('Not found');
    }
    header('Content-Type: image/jpeg');
    header('X-Content-Type-Options: nosniff');
    header('Cache-Control: private, no-store');
    header('Content-Disposition: inline; filename="deposit-' . (int) $d['id'] . '.jpg"');
    readfile($abs);
    exit;
}

/* ---- POST: report (agent) / confirm / reject (office) ---- */
/* bank2 review: AgentDeposits::confirm / reject tell the member on WhatsApp themselves - the flash says whether it went */
$toldNote = static fn(bool $told): string => $told
    ? ' · सदस्यलाई WhatsApp गयो · the member was told'
    : ' · ⚠️ सदस्यलाई WhatsApp जान सकेन — आफैं खबर गर्नुहोस् · tell the member yourself';
if (($_SERVER['REQUEST_METHOD'] ?? 'GET') === 'POST') {
    $act  = (string) ($_POST['act'] ?? '');
    $back = (string) ($_POST['back'] ?? '') === 'home' ? 'admin/agent-home.php#ahPay' : 'admin/agent-deposits.php' . ($isAgent ? '#ahPay' : '');
    $msg  = ['bad', ''];
    try {
        if (!Security::verifyCsrf()) {
            throw new RuntimeException('Session expired — फेरि खोल्नुहोस् · open the page again');
        }
        if ($act === 'report') {
            if (!$isAgent) {
                throw new RuntimeException('एजेन्टले आफ्नै जम्मा मात्र पठाउँछ · only an agent reports their own deposit');
            }
            if (!Security::rateLimit('agent_deposit_report', (string) $me, 12, 3600)) {
                throw new RuntimeException('धेरै पटक भयो — एक घण्टापछि · too many tries, wait an hour');
            }
            $f  = isset($_FILES['proof']) && is_array($_FILES['proof']) ? $_FILES['proof'] : null;
            $id = AgentDeposits::create($me, [
                'amount'  => (string) ($_POST['amount'] ?? ''),
                'utr'     => (string) ($_POST['utr'] ?? ''),
                'paid_on' => (string) ($_POST['paid_on'] ?? ''),
                'note'    => (string) ($_POST['note'] ?? ''),
            ], $f, $me);
            $msg = ['ok', '✅ पठाइयो — अफिसले बैंकमा हेरेर Confirm गर्छ · sent, the office will check the bank and confirm (#' . $id . ')'];
        } elseif ($act === 'confirm' || $act === 'reject') {
            if (!$canDecide) {
                throw new RuntimeException('Confirm / Reject: commissions.pay चाहिन्छ · you need the settle permission');
            }
            $id = (int) ($_POST['id'] ?? 0);
            if ($act === 'confirm') {
                if (empty($_POST['bank_checked'])) {
                    throw new RuntimeException('"मैले बैंकमा हेरेँ" मा टिक लगाउनुहोस् · tick "I checked the bank" first');
                }
                $inrRaw = trim(str_replace(',', '', (string) ($_POST['amount_inr'] ?? '')));
                if ($inrRaw !== '' && (!is_numeric($inrRaw) || (float) $inrRaw <= 0)) {
                    throw new RuntimeException('खातामा घटाउने INR मिलेन (० भन्दा बढी अंक) · INR to credit must be a number above 0');
                }
                $lid = AgentDeposits::confirm($id, $me, $inrRaw !== '' ? (float) $inrRaw : null, (string) ($_POST['note'] ?? ''), !empty($_POST['part']), !empty($_POST['not_same']));
                $msg = ['ok', '✅ जम्मा #' . $id . ' Confirm भयो — एजेन्ट खातामा हस्तान्तरण ' . AgentWallet::voucherFor($lid) . ' · confirmed, handover written' . $toldNote(AgentDeposits::lastTold())];
            } else {
                AgentDeposits::reject($id, $me, (string) ($_POST['reason'] ?? ''));
                $msg = ['ok', '✗ जम्मा #' . $id . ' Reject भयो · rejected' . $toldNote(AgentDeposits::lastTold())];
            }
        } else {
            throw new RuntimeException('Unknown action.');
        }
    } catch (Throwable $ex) {
        $msg = ['bad', $ex->getMessage()];
    }
    $_SESSION['agd_flash'] = $msg;
    Response::redirect($back);
}

$flash = [];
if (isset($_SESSION['agd_flash']) && is_array($_SESSION['agd_flash']) && count($_SESSION['agd_flash']) === 2) {
    $flash[] = [(string) $_SESSION['agd_flash'][0] === 'ok' ? 'ok' : 'bad', (string) $_SESSION['agd_flash'][1]];
    unset($_SESSION['agd_flash']);
}

/* ================= the agent's own page ================= */
if ($isAgent) {
    admin_header('कम्पनीलाई तिर्नुहोस् · Pay the company', 'agent-deposits');
    echo agent_pay_css();
    echo '<div style="max-width:720px;margin:0 auto">';
    foreach ($flash as [$t, $m]) {
        echo '<div class="agd-flash ' . $e($t) . '" role="status" style="padding:10px 12px;border-radius:12px;margin:0 0 10px;border:1px solid ' . ($t === 'ok' ? '#0a8b4b' : '#c0392b') . ';color:var(--ink);background:var(--card)">' . $e($m) . '</div>';
    }
    echo agent_pay_card($me, 'page');
    echo '<p style="font-size:12.5px;color:var(--mut)"><a href="/admin/agent-home.php">← मेरो घर · My home</a> · <a href="/admin/agent-statement.php">📜 स्टेटमेन्ट · Statement</a></p>';
    echo '</div>';
    admin_footer();
    exit;
}

/* ================= the office ================= */
$status = in_array((string) ($_GET['status'] ?? ''), ['pending', 'confirmed', 'rejected'], true) ? (string) $_GET['status'] : 'pending';
$rows   = $ready ? AgentDeposits::listOffice($status, $status === 'pending' ? 200 : 60) : [];
$nPend  = AgentDeposits::pendingCount();

admin_header('एजेन्ट बैंक जम्मा · Agent bank deposits', 'agent-deposits');
?>
<style>
.agd{max-width:900px;margin:0 auto}
.agd-tabs{display:flex;flex-wrap:wrap;gap:6px;margin:0 0 12px}
.agd-tabs a{min-height:40px;display:inline-flex;align-items:center;padding:6px 14px;border:1px solid var(--line);border-radius:99px;background:var(--card);color:var(--ink);text-decoration:none;font-weight:700;font-size:13.5px}
.agd-tabs a.on{background:var(--navy,#13224F);border-color:var(--navy,#13224F);color:#fff}
.agd-flash{padding:10px 12px;border-radius:12px;margin:0 0 10px;border:1px solid var(--line);background:var(--card);color:var(--ink)}
.agd-flash.ok{border-color:#0a8b4b}.agd-flash.bad{border-color:#c0392b}
.agd-card{background:var(--card);border:1px solid var(--line);border-radius:16px;padding:14px;margin:0 0 12px;color:var(--ink);min-width:0;overflow-wrap:anywhere}
.agd-top{display:flex;flex-wrap:wrap;justify-content:space-between;gap:6px 10px;align-items:baseline}
.agd-top b.amt{font-size:22px;font-variant-numeric:tabular-nums}
.agd-meta{font-size:12.5px;color:var(--mut);margin-top:4px}
.agd-kv{display:grid;grid-template-columns:auto 1fr;gap:4px 10px;font-size:13px;margin:8px 0}.agd-kv dt{color:var(--mut)}.agd-kv dd{margin:0;min-width:0}
.agd-bank{border:1px solid var(--line);border-radius:12px;padding:8px 10px;margin:8px 0;font-size:13px}
.agd-bank.seen{border-color:#0a8b4b}.agd-bank.warn{border-color:#c0392b}
.agd-chip{display:inline-block;padding:2px 8px;border-radius:99px;border:1px solid var(--line);font-size:11.5px;font-weight:700;margin:2px 4px 2px 0}
.agd-chip.ok{color:#0a8b4b;border-color:#0a8b4b}.agd-chip.no{color:#c0392b;border-color:#c0392b}
.agd-forms{display:grid;grid-template-columns:1fr 1fr;gap:10px;margin-top:10px}
.agd-forms form{display:grid;gap:6px;border:1px solid var(--line);border-radius:12px;padding:10px;min-width:0}
.agd-forms label{display:grid;gap:4px;font-size:12.5px;font-weight:700;color:var(--mut)}
.agd-forms input[type=number],.agd-forms input[type=text]{min-height:44px;font-size:16px;padding:8px 10px;border:1px solid var(--line);border-radius:10px;background:var(--card);color:var(--ink);min-width:0;box-sizing:border-box;max-width:100%}
.agd-forms .btn{min-height:44px}
.agd-chk{display:flex!important;gap:8px;align-items:center;color:var(--ink)!important}
.agd-chk input{width:22px;height:22px}
.agd-empty{text-align:center;color:var(--mut);font-size:13.5px}
@media(max-width:560px){.agd-forms{grid-template-columns:1fr}}
</style>
<div class="agd">
  <p style="font-size:13px;color:var(--mut);margin:0 0 10px">एजेन्टले कम्पनीलाई बैंक / UPI / QR बाट तिरेको पैसा। बैंक app मा हेरेर मात्र Confirm गर्नुहोस् — Confirm गर्दा एजेन्टको खातामा एउटा नगद हस्तान्तरण (AGD-#) लेखिन्छ। · Money agents paid the company by bank / UPI / QR. Confirm only after you see it in the bank app.</p>
  <nav class="agd-tabs" aria-label="Deposit status">
    <a href="?status=pending" class="<?= $status === 'pending' ? 'on' : '' ?>">⏳ जाँच्न बाँकी · Pending<?= $nPend > 0 ? ' (' . $nPend . ')' : '' ?></a>
    <a href="?status=confirmed" class="<?= $status === 'confirmed' ? 'on' : '' ?>">✅ Confirmed</a>
    <a href="?status=rejected" class="<?= $status === 'rejected' ? 'on' : '' ?>">✗ Rejected</a>
    <?php if (Auth::isSuperadmin()): ?><a href="/admin/payment-center.php">💳 Payment Management</a><?php endif; ?>
  </nav>
  <?php foreach ($flash as [$t, $m]): ?><div class="agd-flash <?= $e($t) ?>" role="status"><?= $e($m) ?></div><?php endforeach; ?>
  <?php if (!$ready): ?>
    <div class="agd-card">⚙️ Migration <b>database/upgrade-2026-11-30-bank1-agent-deposits.sql</b> बाँकी — एजेन्टको "मैले तिरेँ" फारम अहिले बन्द छ · not set up yet.</div>
  <?php elseif ($rows === []): ?>
    <div class="agd-card agd-empty"><?= $status === 'pending' ? 'जाँच्न बाँकी जम्मा छैन · nothing waiting' : 'केही छैन · nothing here' ?></div>
  <?php endif; ?>

  <?php foreach ($rows as $d):
      $id   = (int) $d['id'];
      $aid  = (int) $d['agent_admin_id'];
      $cur  = (string) $d['currency'];
      $name = trim((string) (($d['full_name'] ?? '') ?: ($d['username'] ?? ('#' . $aid))));
      $held = $status === 'pending' ? AgentDeposits::owed($aid)['cash'] : 0.0;
      $matches = $status === 'pending' ? AgentDeposits::bankMatches($d) : [];
      /* bank2 review: an older "I paid" request (no UTR, the same amount) may be this very money */
      $twins = $status === 'pending' ? AgentDeposits::legacyTwinsOf($d) : [];
      $isAgentRow = AgentWallet::isAgentRow($aid);
  ?>
    <div class="agd-card" id="agd-<?= $id ?>" data-deposit="<?= $id ?>">
      <div class="agd-top">
        <div><b><?= $e($name) ?></b> <span class="agd-chip"><?= $e(AgentDeposits::refFor($aid)) ?></span> <span class="agd-chip"><?= $d['country'] === 'NP' ? '🇳🇵 NP' : '🇮🇳 IN' ?></span></div>
        <b class="amt"><?= $e(AgentDeposits::money($cur, (float) $d['amount'])) ?></b>
      </div>
      <dl class="agd-kv">
        <dt>UTR</dt><dd><code><?= $e(AgentDeposits::displayUtr((string) $d['utr'])) ?></code></dd>
        <dt>मिति · Paid on</dt><dd><?= $e((string) ($d['paid_on'] ?? '')) ?> <span class="agd-meta">(पठाएको · sent <?= $e(formatDate((string) $d['created_at'], 'j M H:i')) ?>)</span></dd>
        <?php if ($cur === 'NPR' || $status !== 'pending'): ?><dt>INR</dt><dd><?= $e(inr((float) $d['amount_inr'])) ?></dd><?php endif; ?>
        <?php if ($status === 'confirmed'): $crd = AgentDeposits::creditedOf($d); ?><dt>खातामा · Credited</dt><dd><?= $e(inr($crd['credited'])) ?><?= $crd['short'] > 0.009 ? ' <span class="agd-chip no">⚠️ ' . $e(inr($crd['short'])) . ' लेखिएन · not credited</span>' : '' ?></dd><?php endif; ?>
        <?php if ($status === 'pending'): ?><dt>हातमा नगद · Cash held</dt><dd><?= $e(inr($held)) ?><?= (float) $d['amount_inr'] > $held + 0.009 ? ' <span class="agd-chip no">जम्मा बढी · more than held</span>' : '' ?></dd><?php endif; ?>
        <?php if ((string) ($d['note'] ?? '') !== ''): ?><dt>नोट</dt><dd><?= $e($d['note']) ?></dd><?php endif; ?>
        <?php if ((string) ($d['proof_file'] ?? '') !== ''): ?><dt>Screenshot</dt><dd><a href="?proof=<?= $id ?>" target="_blank" rel="noopener">🖼️ हेर्नुहोस् · view</a></dd><?php endif; ?>
        <?php if ($status !== 'pending'): ?><dt>निर्णय · Decided</dt><dd><?= $e(trim((string) (($d['decided_name'] ?? '') ?: ($d['decided_user'] ?? '')))) ?> · <?= $e((string) ($d['decided_at'] ?? '')) ?><?= (string) ($d['decided_note'] ?? '') !== '' ? ' — ' . $e($d['decided_note']) : '' ?><?= $d['ledger_id'] !== null ? ' · ' . $e(AgentWallet::voucherFor((int) $d['ledger_id'])) : '' ?></dd><?php endif; ?>
      </dl>

      <?php if ($status === 'pending'): ?>
        <?php if ($matches === []): ?>
          <div class="agd-bank">🔎 बैंक ledger मा अझै देखिएन — बैंक app मा आफैं हेर्नुहोस् · not seen in the bank ledger (Gmail alert / bank API) yet — check the bank app yourself.</div>
        <?php else: foreach (array_slice($matches, 0, 3) as $m): $cr = $m['credit']; $bad = $m['usedByTicket'] || $m['otherDeposit'] > 0 || !$m['amountOk']; ?>
          <div class="agd-bank <?= $bad ? 'warn' : 'seen' ?>">
            <b>🏦 बैंकमा देखियो · seen in bank</b> — credit #<?= (int) $cr['id'] ?> · <?= $e($cr['currency'] . ' ' . number_format((float) $cr['amount'], 2)) ?> · <?= $cr['source'] === 'gmail' ? '📧 Gmail' : '🔗 Bank API' ?> · <?= $e((string) ($cr['received_at'] ?? '')) ?>
            <div>
              <span class="agd-chip <?= $m['utr'] ? 'ok' : 'no' ?>"><?= $m['utr'] ? '✓' : '✗' ?> UTR</span>
              <span class="agd-chip <?= $m['ref'] ? 'ok' : 'no' ?>"><?= $m['ref'] ? '✓' : '✗' ?> <?= $e(AgentDeposits::refFor($aid)) ?></span>
              <span class="agd-chip <?= $m['amountOk'] ? 'ok' : 'no' ?>"><?= $m['amountOk'] ? '✓' : '✗' ?> रकम · amount</span>
              <span class="agd-chip <?= (int) $cr['dkim_ok'] === 1 ? 'ok' : 'no' ?>"><?= (int) $cr['dkim_ok'] === 1 ? '✓' : '✗' ?> <?= $cr['source'] === 'gmail' ? 'DKIM' : 'signature' ?></span>
              <?php if ($m['usedByTicket']): ?><span class="agd-chip no">⚠️ टिकट तिरिसकेको · already paid a ticket</span><?php endif; ?>
              <?php if ($m['otherDeposit'] > 0): ?><span class="agd-chip no">⚠️ जम्मा #<?= (int) $m['otherDeposit'] ?> सँग जोडिएको · on another deposit</span><?php endif; ?>
              <?php if ((int) ($d['bank_credit_id'] ?? 0) === (int) $cr['id']): ?><span class="agd-chip ok">🔗 सुझाव · suggested</span><?php endif; ?>
            </div>
            <?php if ((string) ($cr['ref_text'] ?? '') !== ''): ?><div class="agd-meta">Remarks: <?= $e(mb_substr((string) $cr['ref_text'], 0, 120)) ?></div><?php endif; ?>
          </div>
        <?php endforeach; endif; ?>

        <?php if ($twins !== []): ?>
          <div class="agd-bank warn" data-twins="<?= count($twins) ?>">
            <b>⚠️ एउटै पैसा हुन सक्छ · maybe the same money</b> — यही सदस्यको पुरानो "मैले तिरेँ" (UTR बिना, उही रकम) · an older "I paid" request with no UTR and the same amount:
            <?php foreach ($twins as $tw): ?><div><a href="/admin/team.php?tab=money&amp;m=<?= $aid ?>#hist"><?= $e(AgentDeposits::legacyLabel($tw)) ?></a></div><?php endforeach; ?>
            <div class="agd-meta">दुवै Confirm गरे नगद दुई पटक घट्छ · confirming both hands the cash over twice.</div>
          </div>
        <?php endif; ?>

        <?php if ($canDecide):
            $want = (float) $d['amount_inr'];
            $over = $want > $held + 0.009;
        ?>
          <div class="agd-forms">
            <form method="post" autocomplete="off">
              <?= Security::csrfField() ?><input type="hidden" name="act" value="confirm"><input type="hidden" name="id" value="<?= $id ?>">
              <p class="agd-meta" style="margin:0">बैंकमा आएको · Bank received: <b style="color:var(--ink)"><?= $e(inr($want)) ?></b><?= $cur === 'NPR' ? ' (' . $e(AgentDeposits::money($cur, (float) $d['amount'])) . ')' : '' ?></p>
              <?php if ($over): ?>
                <p class="agd-meta" style="margin:0;color:#c0392b"><?= $held < 0.01
                    ? 'यो एजेन्टको हातमा अहिले नगद छैन (₹0) — Confirm हुँदैन; स्टेटमेन्ट हेर्नुहोस् वा Reject · the agent holds no cash now'
                    : $e('हातमा ' . inr($held) . ' मात्र — बढीमा त्यति लेखिन्छ; बाँकी ' . inr($want - $held) . ' "आंशिक मात्र" + कारण सहित · the agent holds only ' . inr($held) . ': credit part, with a reason') ?></p>
              <?php endif; ?>
              <label>खातामा घटाउने INR · INR to credit<input type="number" name="amount_inr" step="0.01" min="0.01" max="<?= $e(number_format($want * ($cur === 'NPR' ? 1.05 : 1.0), 2, '.', '')) ?>" value="<?= $e(number_format($want, 2, '.', '')) ?>"></label>
              <label class="agd-chk"><input type="checkbox" name="part" value="1"> आंशिक मात्र खातामा · credit only part (कारण नोटमा · reason in the note)</label>
              <label>नोट · Note<input type="text" name="note" maxlength="200"></label>
              <?php if ($twins !== []): ?><label class="agd-chk"><input type="checkbox" name="not_same" value="1"> माथिको पुरानो अनुरोधभन्दा फरक पैसा हो · not the same money as the older request above</label><?php endif; ?>
              <label class="agd-chk"><input type="checkbox" name="bank_checked" value="1" required> मैले बैंक app मा पैसा आएको हेरेँ · I saw it in the bank</label>
              <button class="btn btn-orange" type="submit">✅ Confirm</button>
            </form>
            <form method="post" autocomplete="off">
              <?= Security::csrfField() ?><input type="hidden" name="act" value="reject"><input type="hidden" name="id" value="<?= $id ?>">
              <label>किन मिलेन · Reason<input type="text" name="reason" required minlength="3" maxlength="200" placeholder="बैंकमा भेटिएन · not in the bank"></label>
              <button class="btn" type="submit">✗ Reject</button>
            </form>
          </div>
        <?php else: ?>
          <p class="agd-meta">Confirm / Reject: commissions.pay भएको व्यक्तिले मात्र · only someone with the settle permission.</p>
        <?php endif; ?>
      <?php endif; ?>
      <?php /* bank2 review: counters / staff report here too - the agent statement opens agents only, so they get their Team money history */ ?>
      <p class="agd-meta" style="margin:6px 0 0"><?php if ($isAgentRow): ?><a href="/admin/agent-statement.php?agent=<?= $aid ?>">📜 Statement</a><?php if (Auth::can('customers.view')): ?> · <a href="/admin/agent-360.php?agent=<?= $aid ?>">🗂️ Agent 360</a><?php endif; ?><?php else: ?><a href="/admin/team.php?tab=money&amp;m=<?= $aid ?>#hist">📜 खाताको इतिहास · Money history</a><?php endif; ?></p>
    </div>
  <?php endforeach; ?>
</div>
<?php
admin_footer();
