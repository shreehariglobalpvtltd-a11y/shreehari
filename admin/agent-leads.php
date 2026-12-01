<?php
/**
 * admin/agent-leads.php — फर्कने यात्रु · return-trip leads (wc1 AE4, 2 Dec 2026).
 *
 * The agent's own customers who went one way and have not booked back yet, with
 * 📞 call, 💬 WhatsApp (click-to-chat, the agent presses send) and 🔁 फेरि
 * काट्नुहोस् (SmartBook prefilled via ?cphone=&cname=; it never books by itself).
 *
 * READ-ONLY, no POST. PRIVACY: only bookings.sold_by_admin_id = the agent
 * (includes/agentleads.php). WHO SEES WHAT - the agent-home rule
 * (AgentEarnings::viewFor). An office viewer gets the list without the
 * WhatsApp text in the agent's name and without the book-again button.
 * Switch agent_leads_on (default 0): off = forwards to the agent home.
 */
declare(strict_types=1);
require __DIR__ . '/_guard.php';
$admin = admin_boot('bookings.view');
if (!Auth::isCounterAgent()) { Auth::requireAdmin('commissions.view'); }
require_once INCLUDE_PATH . '/agentearnings.php';
require_once INCLUDE_PATH . '/agentleads.php';

$e = static fn($v): string => Security::e((string) $v);
if (!AgentLeads::enabled()) {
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
[$dMin, $dMax] = AgentLeads::window();
$leads   = AgentLeads::returnLeads($viewId);
$canBook = $isOwn && Auth::isSellingStaff();

admin_header($isOwn ? 'फर्कने यात्रु · Return leads' : 'फर्कने यात्रु · ' . $name, 'agent-home');
?>
<style>
.alx{max-width:720px;margin:0 auto}
.alx-note{font-size:12.5px;color:var(--mut);margin:0 0 12px}
.alx-r{background:var(--card);border:1px solid var(--line);border-radius:14px;padding:12px 14px;margin:0 0 10px}
.alx-top{display:flex;justify-content:space-between;align-items:baseline;gap:8px;flex-wrap:wrap}
.alx-top b{font-size:16px;color:var(--ink);overflow-wrap:anywhere}
.alx-top span{font-size:12.5px;font-weight:700;color:var(--mut)}
.alx-m{font-size:13.5px;color:var(--ink);margin-top:4px;overflow-wrap:anywhere}
.alx-m small{color:var(--mut)}
.alx-b{display:grid;grid-template-columns:1fr 1fr 1fr;gap:8px;margin-top:10px}
.alx-b a{display:flex;align-items:center;justify-content:center;gap:6px;min-height:48px;padding:8px;border-radius:12px;border:1px solid var(--line);background:var(--head);color:var(--ink);font-size:14px;font-weight:800;text-decoration:none;text-align:center}
.alx-b a.go{background:var(--orange);border-color:var(--orange);color:#fff}
@media(max-width:380px){.alx-b a{font-size:13px;padding:6px}}
</style>
<div class="alx">
  <p class="alx-note">
    <?= $isOwn ? 'मेरा ग्राहक' : $e($name) . ' का ग्राहक' ?> जो <?= (int) $dMin ?>–<?= (int) $dMax ?> दिनअघि एकतर्फी गए र अझै फर्कने टिकट काटेका छैनन्।
    <span>Your own customers who travelled one way <?= (int) $dMin ?>–<?= (int) $dMax ?> days ago and have not booked back.</span>
  </p>
  <?php if ($leads === []): ?>
    <div class="alx-r alx-m" style="text-align:center">अहिले कोही बाँकी छैन · Nobody waiting right now</div>
  <?php else: foreach ($leads as $l):
      $tel = preg_replace('/[^0-9+]/', '', $l['phone']) ?? '';
      $wa  = $isOwn ? AgentLeads::waLink($l, $name) : ''; ?>
    <div class="alx-r">
      <div class="alx-top"><b><?= $e($l['name'] !== '' ? $l['name'] : '—') ?></b><span><?= (int) $l['days'] ?> दिनअघि · days ago</span></div>
      <div class="alx-m"><?= $e($l['from'] . ' → ' . $l['to']) ?> · <?= $e(formatDate($l['travel'], 'j M Y')) ?> · <?= (int) $l['seats'] ?> जना
        <small> · <?= $e($l['phone']) ?> · <?= $e($l['pnr']) ?></small></div>
      <div class="alx-b">
        <?php if ($tel !== ''): ?><a href="tel:<?= $e($tel) ?>" aria-label="Call">📞 फोन</a><?php endif; ?>
        <?php if ($wa !== ''): /* show the dial code so the agent sees which country it opens */ ?><a href="<?= $e($wa) ?>" target="_blank" rel="noopener">💬 WhatsApp <?= str_starts_with($wa, 'https://wa.me/977') ? '+977' : '+91' ?></a><?php endif; ?>
        <?php if ($canBook): ?><a class="go" href="<?= $e(AgentLeads::bookAgainUrl($l['phone'], $l['name'])) ?>">🔁 फेरि काट्नुहोस्</a><?php endif; ?>
      </div>
    </div>
  <?php endforeach; endif; ?>
  <p class="alx-note">WhatsApp: सन्देश तयार हुन्छ, पठाउने बटन तपाईं आफैं थिच्नुहोस् · the text is typed for you; you press send. देश (+91/+977) थाहा नभएको नम्बरमा WhatsApp बटन आउँदैन, फोन गर्नुहोस् · no WhatsApp button when the country is unknown.</p>
  <a class="alx-r" style="display:block;text-align:center;font-weight:700;color:var(--ink);text-decoration:none" href="/admin/agent-home.php<?= $e($q) ?>">🏠 मेरो हिसाब · Home</a>
</div>
<?php
admin_footer();
