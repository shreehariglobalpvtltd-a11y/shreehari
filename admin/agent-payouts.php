<?php
/**
 * admin/agent-payouts.php — मेरो भुक्तानी माग · an agent's own payout-request history (wc1 AE3, 2 Dec 2026).
 *
 * Every request the agent ever made (माग गरियो → भुक्तानी भयो / अस्वीकृत + the
 * office's reason), the voucher on a paid one and what is due right now, so
 * the agent does not have to phone the office to ask.
 *
 * READ-ONLY: no POST handler. It never pays and never decides - a new request
 * still goes through the existing form (admin/agent.php?tab=wallet#payoutRequest
 * -> AgentWallet::requestPayout) and the office decides by hand on its own pages.
 * Data: AgentWallet::payoutRequests() / voucherFor() / balances(), read only.
 *
 * WHO SEES WHAT - the agent-home rule (AgentEarnings::viewFor).
 * Switch agent_payouts_page_on (default 0): off = forwards to the agent home.
 */
declare(strict_types=1);
require __DIR__ . '/_guard.php';
$admin = admin_boot('bookings.view');
if (!Auth::isCounterAgent()) { Auth::requireAdmin('commissions.view'); }
require_once INCLUDE_PATH . '/agentearnings.php';

$e = static fn($v): string => Security::e((string) $v);
if (!Settings::getBool('agent_payouts_page_on', false)) {
    Response::redirect('admin/agent-home.php');
}
$v      = AgentEarnings::viewFor($admin, $_GET['agent'] ?? null);
$viewId = $v['id'];
$isOwn  = $v['own'];
if ($viewId <= 0) {
    Response::redirect('admin/agent-home.php');
}
$q       = $isOwn ? '' : '?agent=' . $viewId;
$viewing = Database::fetch('SELECT full_name, username FROM admins WHERE id = :id', ['id' => $viewId]) ?? [];
$name    = (string) (($viewing['full_name'] ?? '') !== '' ? $viewing['full_name'] : ($viewing['username'] ?? ''));
$rows    = AgentWallet::payoutRequests($viewId, 50);
$due     = (float) (AgentWallet::balances($viewId)['commission'] ?? 0);
$hasOpen = false;
foreach ($rows as $r) {
    if ((string) $r['status'] === 'open') { $hasOpen = true; break; }
}

/** The state chip: [icon + Nepali · English, class]. */
function apState(string $st): array
{
    return match ($st) {
        'paid'     => ['✅ भुक्तानी भयो · Paid', 'paid'],
        'declined' => ['❌ अस्वीकृत · Declined', 'no'],
        default    => ['⏳ माग गरियो — अफिसले हेर्दैछ · Requested, waiting', 'open'],
    };
}
/** Only the last 4 of a UPI id / account number on screen. */
function apMask(string $to): string
{
    $to = trim($to);
    if ($to === '') { return ''; }
    return mb_strlen($to) <= 4 ? $to : '••••' . mb_substr($to, -4);
}

admin_header($isOwn ? 'मेरो भुक्तानी माग · My payouts' : 'भुक्तानी माग · ' . $name, 'agent-home');
?>
<style>
.apx{max-width:720px;margin:0 auto}
.apx-due{background:var(--card);border:1px solid var(--line);border-radius:16px;padding:16px;margin:0 0 12px}
.apx-due .k{font-size:12px;font-weight:700;color:var(--mut)}
.apx-due .n{font-size:30px;font-weight:800;line-height:1.15;color:var(--ink);font-variant-numeric:tabular-nums;overflow-wrap:anywhere}
.apx-go{display:flex;align-items:center;justify-content:center;min-height:52px;margin-top:12px;border-radius:14px;background:var(--navy);color:#fff;font-size:16px;font-weight:800;text-decoration:none}
.apx-r{background:var(--card);border:1px solid var(--line);border-radius:14px;padding:12px 14px;margin:0 0 8px}
.apx-top{display:flex;justify-content:space-between;align-items:center;gap:8px;flex-wrap:wrap}
.apx-top b{font-size:20px;font-variant-numeric:tabular-nums;color:var(--ink)}
.apx-chip{display:inline-block;padding:4px 10px;border-radius:99px;font-size:12.5px;font-weight:800;border:1px solid var(--line);background:var(--head);color:var(--ink)}
.apx-chip.paid{border-color:#0a8b4b;color:#0a8b4b}.apx-chip.no{border-color:#c0392b;color:#c0392b}.apx-chip.open{border-color:var(--orange)}
.apx-m{font-size:13px;color:var(--mut);margin-top:6px;overflow-wrap:anywhere}
.apx-m b{color:var(--ink)}
.apx-note{font-size:12px;color:var(--mut);margin:0 0 12px}
</style>
<div class="apx">
  <?php if (!$isOwn): ?><p class="apx-note"><b><?= $e($name) ?></b> · अफिसको दृश्य · office view</p><?php endif; ?>
  <div class="apx-due">
    <div class="k"><?= $due >= 0 ? 'कमिसन पाउन बाँकी · Commission due now' : 'अग्रिम कट्न बाँकी · Advance to recover' ?></div>
    <div class="n"><?= $e(inr(abs($due))) ?></div>
    <?php if ($isOwn && !$hasOpen && $due > 0.009): ?>
      <a class="apx-go" href="/admin/agent.php?tab=wallet#payoutRequest">💸 कमिसन माग्नुहोस् · Request payout</a>
    <?php elseif ($hasOpen): ?>
      <p class="apx-m">एउटा माग खुला छ — अफिसले निर्णय गरेपछि यहाँ र च्याटमा देखिन्छ · One request is open; the decision shows here and in the office chat.</p>
    <?php endif; ?>
  </div>

  <?php if ($rows === []): ?>
    <div class="apx-r apx-m" style="text-align:center">अहिलेसम्म भुक्तानी माग छैन · No payout requests yet</div>
  <?php else: foreach ($rows as $r):
      [$lbl, $cls] = apState((string) $r['status']);
      $voucher = (string) $r['status'] === 'paid' && (int) ($r['ledger_id'] ?? 0) > 0 ? AgentWallet::voucherFor((int) $r['ledger_id']) : ''; ?>
    <div class="apx-r" id="apx<?= (int) $r['id'] ?>">
      <div class="apx-top"><b><?= $e(inr((float) $r['amount'])) ?></b><span class="apx-chip <?= $e($cls) ?>"><?= $e($lbl) ?></span></div>
      <div class="apx-m">माग · Asked: <b><?= $e(formatDate(substr((string) $r['created_at'], 0, 10), 'j M Y')) ?></b>
        <?php if ((string) ($r['pay_method'] ?? '') !== ''): ?> · <?= $e(strtoupper((string) $r['pay_method'])) ?> <?= $e(apMask((string) ($r['pay_to'] ?? ''))) ?><?php endif; ?></div>
      <?php if ((string) ($r['note'] ?? '') !== ''): ?><div class="apx-m">नोट · Note: <?= $e($r['note']) ?></div><?php endif; ?>
      <?php if ((string) $r['status'] !== 'open'): ?>
        <div class="apx-m">निर्णय · Decided: <b><?= $e(formatDate(substr((string) ($r['decided_at'] ?? ''), 0, 10), 'j M Y')) ?></b><?= (string) ($r['decided_by_name'] ?? '') !== '' ? ' · ' . $e($r['decided_by_name']) : '' ?></div>
        <?php if ($voucher !== ''): ?><div class="apx-m">भौचर · Voucher: <b><?= $e($voucher) ?></b></div><?php endif; ?>
        <?php if ((string) ($r['decided_note'] ?? '') !== ''): ?><div class="apx-m"><?= (string) $r['status'] === 'declined' ? 'कारण · Reason' : 'अफिसको नोट · Office note' ?>: <b><?= $e($r['decided_note']) ?></b></div><?php endif; ?>
      <?php endif; ?>
    </div>
  <?php endforeach; endif; ?>

  <p class="apx-note">भुक्तानी अफिसले हातैले गर्छ; एपबाट पैसा जाँदैन · The office pays by hand; nothing is paid from the app.</p>
  <a class="apx-r" style="display:block;text-align:center;font-weight:700;color:var(--ink);text-decoration:none" href="/admin/agent-home.php<?= $e($q) ?>">🏠 मेरो हिसाब · Home</a>
</div>
<?php
admin_footer();
