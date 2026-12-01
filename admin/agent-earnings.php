<?php
/**
 * admin/agent-earnings.php — मेरो कमाइ · an agent's earnings trend (wc1 AE1, 2 Dec 2026).
 *
 * Today / this week / this month, the same days of last month, 14 daily bars,
 * the desk discounts taken from commission, the sales that came through the
 * agent's link and the month target with the agent's OWN rank.
 *
 * READ-ONLY: no POST handler, no money logic. Every figure is
 * includes/agentearnings.php, which repeats the statement's commission rule
 * and AgentWallet::headcount() - so this page, the agent home and the
 * statement say the same number.
 *
 * WHO SEES WHAT - the agent-home rule: an agent sees only self; an office
 * user needs commissions.view and, with dashboard.view, picks ?agent=<id>.
 * Switch agent_earnings_on (default 0): off = forwards to the agent home.
 */
declare(strict_types=1);
require __DIR__ . '/_guard.php';
$admin = admin_boot('bookings.view');
if (!Auth::isCounterAgent()) { Auth::requireAdmin('commissions.view'); }
require_once INCLUDE_PATH . '/agentearnings.php';
require_once INCLUDE_PATH . '/sellerday.php';

$e = static fn($v): string => Security::e((string) $v);
if (!AgentEarnings::enabled()) {
    Response::redirect('admin/agent-home.php');
}
$v      = AgentEarnings::viewFor($admin, $_GET['agent'] ?? null);
$viewId = $v['id'];
$isOwn  = $v['own'];
if ($viewId <= 0) {
    Response::redirect('admin/agent-home.php');   // the home has the office's agent picker
}
$q       = $isOwn ? '' : '?agent=' . $viewId;
$viewing = Database::fetch('SELECT full_name, username FROM admins WHERE id = :id', ['id' => $viewId]) ?? [];
$name    = (string) (($viewing['full_name'] ?? '') !== '' ? $viewing['full_name'] : ($viewing['username'] ?? ''));
$s       = AgentEarnings::summary($viewId);
[$chg, $chgCls] = AgentEarnings::changeLabel($s['change']);

admin_header($isOwn ? 'मेरो कमाइ · My earnings' : 'कमाइ · ' . $name, 'agent-home');
echo AgentEarnings::css();
?>
<style>
.aep{max-width:720px;margin:0 auto}
.aep-t{display:grid;grid-template-columns:1fr 1fr;gap:10px;margin:0 0 12px}
.aep-t>div{background:var(--card);border:1px solid var(--line);border-radius:16px;padding:14px;min-width:0}
.aep-t .k{font-size:12px;font-weight:700;color:var(--mut)}
.aep-t .n{font-size:24px;font-weight:800;line-height:1.2;color:var(--ink);font-variant-numeric:tabular-nums;overflow-wrap:anywhere}
.aep-t .s{font-size:12.5px;color:var(--mut);margin-top:2px}
.aep-card{background:var(--card);border:1px solid var(--line);border-radius:16px;padding:16px;margin:0 0 12px}
.aep-h{margin:0 0 4px;font-size:15px;font-weight:800;color:var(--ink)}
.aep-row{display:flex;justify-content:space-between;gap:8px;align-items:center;min-height:40px;border-bottom:1px solid var(--line);font-size:14px}
.aep-row:last-child{border-bottom:0}
.aep-row b{font-variant-numeric:tabular-nums}
.aep-bar{height:12px;border-radius:99px;background:var(--line);overflow:hidden;margin:8px 0 6px}
.aep-bar span{display:block;height:100%;background:#0a8b4b}
.aep-note{font-size:12px;color:var(--mut);margin:0 0 12px}
.aep-btns{display:grid;grid-template-columns:1fr 1fr;gap:10px;margin:0 0 12px}
.aep-btns a{display:flex;align-items:center;justify-content:center;min-height:48px;padding:10px;border-radius:12px;border:1px solid var(--line);background:var(--card);color:var(--ink);font-weight:700;font-size:14px;text-decoration:none;text-align:center}
@media(max-width:380px){.aep-t .n{font-size:21px}.aep-t>div{padding:12px}}
</style>
<div class="aep">
  <?php if (!$isOwn): ?><p class="aep-note"><b><?= $e($name) ?></b> · अफिसको दृश्य · office view</p><?php endif; ?>
  <?php if ($s['staff']): ?><p class="aep-note">यो लगइनलाई नयाँ कमिसन लाग्दैन — यात्रु गन्ती मात्र · this login earns no new commission, passenger count only.</p><?php endif; ?>

  <div class="aep-t">
    <?php foreach ([['आज · Today', $s['today']], ['यो हप्ता · This week', $s['week']], ['यो महिना · This month', $s['month']], ['गत महिना यति बेला · Last month, same days', $s['last']]] as [$lbl, $sp]): ?>
    <div>
      <div class="k"><?= $e($lbl) ?></div>
      <div class="n"><?= $e(inr((float) $sp['commission'])) ?></div>
      <div class="s"><?= (int) $sp['tickets'] ?> टिकट · <?= (int) $sp['heads'] ?> जना · <?= $e(inr((float) $sp['sales'])) ?></div>
    </div>
    <?php endforeach; ?>
  </div>

  <div class="aep-card">
    <p class="aep-h">गत महिनाभन्दा · Against last month: <span class="<?= $chgCls !== '' ? 'ae-' . $chgCls : '' ?>"><?= $e($chg) ?></span></p>
    <p class="aep-note" style="margin:0"><?= $e(formatDate((string) $s['month']['from'], 'j M')) ?> – <?= $e(formatDate((string) $s['month']['to'], 'j M')) ?> · <?= $e(formatDate((string) $s['last']['from'], 'j M')) ?> – <?= $e(formatDate((string) $s['last']['to'], 'j M')) ?></p>
  </div>

  <div class="aep-card">
    <p class="aep-h">पछिल्ला <?= count($s['series']) ?> दिन · Last <?= count($s['series']) ?> days</p>
    <?= AgentEarnings::barsHtml($s['series'], (float) $s['max']) ?>
    <?php foreach (array_reverse($s['series']) as $d): if ($d['tickets'] === 0 && abs($d['commission']) < 0.005) { continue; } ?>
      <div class="aep-row"><span><?= $e(AgentEarnings::dayLabel($d['date'])) ?> · <?= (int) $d['tickets'] ?> टिकट · <?= (int) $d['heads'] ?> जना</span><b><?= $e(inr($d['commission'])) ?></b></div>
    <?php endforeach; ?>
  </div>

  <?php if ($s['target'] !== null): $t = $s['target']; ?>
  <div class="aep-card" id="aepTarget">
    <p class="aep-h">🎯 महिनाको लक्ष्य · Month target — <?= (int) $t['pct'] ?>%</p>
    <div class="aep-bar" role="img" aria-label="<?= (int) $t['pct'] ?>%"><span style="width:<?= max(0, min(100, (int) $t['pct'])) ?>%"></span></div>
    <div class="aep-row"><span>बिक्री / लक्ष्य · Sales / target</span><b><?= $e(inr($t['sales'])) ?> / <?= $e(inr($t['amount'])) ?></b></div>
    <?php if ($t['left'] > 0.009): ?><div class="aep-row"><span>बाँकी · Left (<?= (int) $t['daysLeft'] ?> दिन · days)</span><b><?= $e(inr($t['left'])) ?><?= $t['perDay'] > 0 ? ' · ' . $e(inr($t['perDay'])) . '/दिन' : '' ?></b></div><?php endif; ?>
    <?php if ($t['rank'] > 0): ?><div class="aep-row"><span>मेरो स्थान · My place</span><b>#<?= (int) $t['rank'] ?> / <?= (int) $t['of'] ?></b></div><?php endif; ?>
  </div>
  <?php endif; ?>

  <div class="aep-card">
    <div class="aep-row"><span>🏷️ छुट कमिसनबाट (यो महिना) · Discounts from commission</span><b><?= $s['month']['discount'] > 0.004 ? '− ' . $e(inr($s['month']['discount'])) : $e(inr(0)) ?></b></div>
    <div class="aep-row"><span>🔗 मेरो लिङ्कबाट बुकिङ (यो महिना) · Bookings via my link</span><b><?= (int) $s['link'] ?></b></div>
  </div>

  <p class="aep-note">कमिसन: स्टेटमेन्टअनुसार, लेजरमा चढेको मितिमा (रद्द भए फिर्ता घटाइएको)। टिकट र मूल्य: काटेको मितिअनुसार। हप्ता सोमबारदेखि। हिसाब INR (₹) मा।
    <span>Commission as on the statement, by ledger date, net of reversals. Tickets by the day they were cut. Week starts Monday.</span></p>

  <div class="aep-btns">
    <a href="/admin/agent-statement.php<?= $e($q) ?>">📜 स्टेटमेन्ट · Statement</a>
    <a href="/admin/agent-sales.php<?= $e($q) ?>">📊 बिक्री · Sales report</a>
    <a href="/admin/agent-home.php<?= $e($q) ?>">🏠 मेरो हिसाब · Home</a>
    <?php if (Settings::getBool('agent_payouts_page_on', false)): ?><a href="/admin/agent-payouts.php<?= $e($q) ?>">💸 भुक्तानी माग · Payouts</a><?php endif; ?>
  </div>
</div>
<?php
admin_footer();
