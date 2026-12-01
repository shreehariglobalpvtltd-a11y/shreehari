<?php
/**
 * admin/wa-ai-agent.php — 🤖 WhatsApp AI Agent: the owner's one page
 * (waai1, 1 Dec 2026).
 *
 * Owner (1 Dec, Nepali): "AiSensy PRO kinē — AI agent lai marketing ra
 * sabai kaam deu; reminder aafai jaos, manche jasto kura garos, sikos,
 * notes linos; WhatsApp bata ticket book / cancel / feri book sajilo."
 *
 * Shows (read-only, counts only): chats, WhatsApp bookings, AI cost,
 * marketing, open help + cancel requests, what the AI learned, reviews,
 * the AiSensy key's SOURCE (never the key), template names. Switches:
 * WaAiDash::SWITCHES only, super-admin only. Everything else links to the
 * page that already owns it.
 */
declare(strict_types=1);
require __DIR__ . '/_guard.php';
require_once INCLUDE_PATH . '/waaidash.php';

$admin = admin_boot('dashboard.view');
if (Auth::isCounterAgent()) {
    admin_header('WhatsApp AI Agent', 'wa-ai-agent');
    echo '<div class="flash bad">This is an office page.</div>';
    admin_footer();
    exit;
}
$mayAct = Auth::isSuperadmin();
$e      = static fn ($v): string => Security::e((string) $v);
$flash  = null;

if (($_SERVER['REQUEST_METHOD'] ?? 'GET') === 'POST') {
    if (!Security::verifyCsrf()) {
        $flash = ['bad', 'Session expired — please try again.'];
    } elseif (!$mayAct) {
        $flash = ['bad', 'Only the owner (super-admin) can change these switches.'];
    } else {
        $changed = [];
        $bad = [];
        foreach (WaAiDash::SWITCHES as $key => $def) {
            if ($def[2] === 'bool') {
                $raw = isset($_POST['sw'][$key]) ? '1' : '0';
            } elseif (isset($_POST['sw'][$key])) {
                $raw = (string) $_POST['sw'][$key];
            } else {
                continue;
            }
            $before = (string) var_export(WaAiDash::value($key), true);
            $stored = WaAiDash::save($key, $raw);
            if ($stored === null) {
                $bad[] = $def[0];
                continue;
            }
            Settings::flush();
            if ((string) var_export(WaAiDash::value($key), true) !== $before) {
                $changed[$key] = $stored;
            }
        }
        if ($changed !== []) {
            Logger::audit('wa_ai_agent.switches', 'settings', 'waai1', null, $changed, 'by admin #' . (int) $admin['id']);
        }
        $flash = $bad !== []
            ? ['bad', 'Not saved (check the value): ' . implode(', ', $bad)]
            : ['ok', $changed === [] ? 'Nothing changed.' : 'Saved: ' . count($changed) . ' switch(es).'];
    }
}

$s    = WaAiDash::summary();
$key  = WaAiDash::aisensyKey();
$tpls = WaAiDash::templates();
$auto = [];
try {
    require_once INCLUDE_PATH . '/aisensyauto.php';
    $auto = AiSensyAuto::state();
} catch (Throwable $ignored) {
}
$num = static fn ($v): string => $v === null ? '—' : number_format((float) $v, is_float($v) && floor((float) $v) != (float) $v ? 2 : 0);

admin_header('🤖 WhatsApp AI Agent', 'wa-ai-agent');
?>
<style>
.wa-grid{display:grid;grid-template-columns:repeat(auto-fit,minmax(min(100%,210px),1fr));gap:12px;margin:0 0 16px}
.wa-card{background:var(--card);border:1px solid var(--line);border-radius:14px;padding:13px 15px;border-top:4px solid var(--line);min-width:0}
.wa-card.good{border-top-color:#16a34a}.wa-card.warn{border-top-color:#f59e0b}.wa-card.bad{border-top-color:#dc2626}
.wa-card h4{margin:0 0 6px;font-size:13.5px}
.wa-card .big{font-size:24px;font-weight:800;line-height:1.15}
.wa-card p{margin:6px 0 0;font-size:12.5px;color:var(--mut);line-height:1.45}
.wa-sec{background:var(--card);border:1px solid var(--line);border-radius:14px;padding:14px 16px;margin:0 0 16px}
.wa-sec h3{margin:0 0 8px;font-size:15px}
.wa-sw{display:grid;grid-template-columns:repeat(auto-fit,minmax(min(100%,300px),1fr));gap:10px}
.wa-sw label{display:flex;gap:10px;align-items:flex-start;border:1.5px solid var(--line);border-radius:12px;padding:10px 12px;font-size:13px;min-height:44px}
.wa-sw label small{display:block;color:var(--mut);font-size:12px;margin-top:2px}
.wa-sw input[type=text],.wa-sw input[type=number]{width:100%;min-height:40px;margin-top:6px}
.wa-rule{font-size:12.5px;padding:8px 10px;border-radius:10px;background:var(--ok-bg,#ecfdf5);margin:6px 0}
.wa-tpl{width:100%;border-collapse:collapse;font-size:13px}.wa-tpl td{border-top:1px solid var(--line);padding:6px 4px;overflow-wrap:anywhere}
.wa-links{display:flex;flex-wrap:wrap;gap:8px}.wa-links a{min-height:40px;display:inline-flex;align-items:center}
.wa-steps li{margin:4px 0;font-size:13.5px}
</style>

<?php if ($flash !== null): ?><div class="flash <?= $e($flash[0]) ?>"><?= $e($flash[1]) ?></div><?php endif; ?>

<p style="margin:0 0 12px;color:var(--mut);font-size:13px">
एउटै पेज: ग्राहक कुराकानी, WhatsApp बुकिङ, AI खर्च, मार्केटिङ, सहायता, AI ले सिकेको, अनि स्विचहरू।
One page for the WhatsApp AI agent. Numbers only — no customer's words or numbers.
</p>

<div class="wa-grid">
  <div class="wa-card good"><h4>💬 Chats (24 h)</h4><div class="big"><?= $num($s['chats24']) ?></div><p><?= $num($s['people24']) ?> people · 7 days: <?= $num($s['chats7']) ?></p></div>
  <div class="wa-card good"><h4>🎫 WhatsApp bookings</h4><div class="big"><?= $num($s['waToday']) ?> <small style="font-size:13px">today</small></div><p>7 days: <?= $num($s['waBook7']) ?> made · <?= $num($s['waConf7']) ?> confirmed</p></div>
  <div class="wa-card <?= ($s['aiBudget'] > 0 && (float) $s['aiUsdToday'] >= $s['aiBudget'] * 0.8) ? 'warn' : 'good' ?>"><h4>🤖 AI cost</h4><div class="big">$<?= $num($s['aiUsdToday']) ?></div><p>today · 30 days $<?= $num($s['aiUsd30']) ?> · cap $<?= $num($s['aiBudget']) ?>/day · <?= $num($s['aiCalls24']) ?> calls 24 h</p></div>
  <div class="wa-card <?= $s['mkMode'] === 'off' ? 'warn' : 'good' ?>"><h4>📣 Marketing</h4><div class="big"><?= $num($s['mkSent7']) ?></div><p>sent 7 days · autopilot <b><?= $e(strtoupper((string) $s['mkMode'])) ?></b> · STOP list <?= $num($s['optouts']) ?></p></div>
  <div class="wa-card <?= ((int) $s['helpOpen']) > 0 ? 'warn' : 'good' ?>"><h4>🙋 Needs a person</h4><div class="big"><?= $num($s['helpOpen']) ?></div><p>open help tickets · cancel/refund requests <?= $num($s['cancelReq']) ?></p></div>
  <div class="wa-card <?= ((int) $s['kbDrafts']) > 0 ? 'warn' : 'good' ?>"><h4>📚 AI learned</h4><div class="big"><?= $num($s['kbLearned']) ?></div><p>published · <?= $num($s['kbDrafts']) ?> drafts wait for your ✅ · <?= $num($s['unanswered']) ?> open questions</p></div>
  <div class="wa-card"><h4>⭐ Trip reviews (30 d)</h4><div class="big"><?= is_array($s['review']) && $s['review']['rated'] > 0 ? $e($s['review']['avg']) . ' ⭐' : '—' ?></div><p><?= is_array($s['review']) ? $num($s['review']['rated']) . ' rated of ' . $num($s['review']['asked']) . ' asked · ' . $num($s['review']['low']) . ' bad → Help Desk' : '—' ?></p></div>
  <div class="wa-card good"><h4>🆓 Free vs paid WhatsApp (30 d)</h4><div class="big"><?= $num($s['free30']) ?> <small style="font-size:13px">free</small></div><p>paid <?= $num($s['paid30']) ?> · 🇳🇵 Nepal paid <?= $num($s['npPaid30']) ?> · Nepal saver <b><?= WaAiDash::value('wa_np_saver_on') ? 'ON' : 'OFF' ?></b></p></div>
  <div class="wa-card"><h4>🧠 Memory · ⏳ Pay reminders</h4><div class="big"><?= $num($s['notesPeople']) ?></div><p>customers with saved notes · pay reminders 7 d: <?= $num($s['nudges7']) ?></p></div>
</div>

<div class="wa-sec">
  <h3>🔑 AiSensy (S Hari Global – 8735881507)</h3>
  <p style="margin:0 0 6px;font-size:13.5px">
    Project: <code><?= $e($key['project'] !== '' ? $key['project'] : '—') ?></code> ·
    API key: <b><?= $key['set'] ? 'set' : 'NOT set' ?></b> (from <?= $e($key['source']) ?>) ·
    Plan: <b><?= !empty($auto['active']) ? '✅ active' : '⛔ not active' ?></b><?= !empty($auto['why']) ? ' — ' . $e($auto['why']) : '' ?>
  </p>
  <?php if ($key['envFileWins']): ?><div class="flash bad" style="margin:6px 0">The key is read from the server's <code>.env</code> file, so a key typed into an admin box has no effect until the office/developer replaces that line.</div><?php endif; ?>
  <ol class="wa-steps">
    <li>app.aisensy.com मा लगइन → माथि बायाँ project छान्नुहोस्: <b>S Hari Global - 8735881507</b>.</li>
    <li>बायाँ मेनु <b>Manage</b> → <b>Developer API</b> (वा <b>API Key</b>) → <b>Copy</b> थिच्नुहोस्।</li>
    <li>त्यो key कुनै WhatsApp group / च्याटमा नपठाउनुहोस्। <?= is_file(__DIR__ . '/otp.php') ? '<a href="/admin/otp.php">OTP / AiSensy page</a> को key box मा राख्नुहोस्, वा' : '' ?> developer / Claude लाई सुरक्षित तरिकाले दिनुहोस् — उसले server को <code>.env</code> मा राख्छ।</li>
    <li>५ मिनेटपछि यो पेज फेरि खोल्नुहोस्: Plan ✅ active देखिनुपर्छ।</li>
  </ol>
  <div class="wa-rule">💡 AiSensy PRO = प्लेटफर्मको शुल्क मात्र। हरेक <b>मार्केटिङ</b> टेम्प्लेट Meta ले WCC wallet बाट काट्छ: भारत ≈ ₹0.88, नेपाल ≈ ₹6.45 प्रति मेसेज; <b>utility</b> (टिकट, रिमाइन्डर) भारत ≈ ₹0.13। ग्राहकले लेखेपछि २४ घण्टाभित्रको जवाफ निःशुल्क।</div>
</div>

<div class="wa-sec">
  <h3>🛡 नियम · Rules (always on)</h3>
  <div class="wa-rule">❌ रद्द र 💸 रिफन्ड: बोटले अनुरोध र रिफन्ड स्ल्याब मात्र देखाउँछ — रद्द र पैसा कार्यालयले हातैले मिलाउँछ।</div>
  <div class="wa-rule">💳 च्याटबाट कहिल्यै "paid" हुँदैन — pay page वा कार्यालयले मात्र।</div>
  <div class="wa-rule">📣 मार्केटिङ: STOP लेख्नेलाई कहिल्यै पठाइँदैन; wallet reserve नघटी मात्र।</div>
</div>

<form method="post" class="wa-sec">
  <?= Security::csrfField() ?>
  <h3>🎛 Switches <?= $mayAct ? '' : '<small style="font-weight:400;color:var(--mut)">(view only — the owner changes these)</small>' ?></h3>
  <div class="wa-sw">
  <?php foreach (WaAiDash::SWITCHES as $k => $d): $v = WaAiDash::value($k); ?>
    <label>
      <?php if ($d[2] === 'bool'): ?>
        <input type="checkbox" name="sw[<?= $e($k) ?>]" value="1" <?= $v ? 'checked' : '' ?> <?= $mayAct ? '' : 'disabled' ?>>
        <span><b><?= $e($d[0]) ?></b><small><?= $e($d[1]) ?></small></span>
      <?php else: ?>
        <span style="flex:1"><b><?= $e($d[0]) ?></b><small><?= $e($d[1]) ?></small>
        <input type="<?= $d[2] === 'int' ? 'number' : 'text' ?>" name="sw[<?= $e($k) ?>]" value="<?= $e($v) ?>" <?= $d[2] === 'int' ? 'min="' . (int) $d[4] . '" max="' . (int) $d[5] . '"' : '' ?> <?= $mayAct ? '' : 'disabled' ?>></span>
      <?php endif; ?>
    </label>
  <?php endforeach; ?>
  </div>
  <?php if ($mayAct): ?><p style="margin:12px 0 0"><button class="btn" type="submit">💾 Save</button></p><?php endif; ?>
</form>

<div class="wa-sec">
  <h3>📄 Templates (names set in the system)</h3>
  <table class="wa-tpl">
  <?php foreach ($tpls as $k => $name): ?>
    <tr><td><code><?= $e($k) ?></code></td><td><?= $name !== '' ? '✅ ' . $e($name) : '<span style="color:var(--mut)">— not set</span>' ?></td></tr>
  <?php endforeach; ?>
  </table>
  <p style="font-size:12.5px;color:var(--mut);margin:8px 0 0">Template texts to submit for Meta approval (Nepali + English) are in the owner's plan file; after approval put each name in <a href="/admin/wa-templates.php">WhatsApp Templates</a>.</p>
</div>

<div class="wa-sec">
  <h3>🔗 Where each part lives</h3>
  <div class="wa-links">
    <a class="btn ghost" href="/admin/wa-inbox.php">💬 Inbox</a>
    <a class="btn ghost" href="/admin/ai-marketing.php">📣 AI Marketing</a>
    <a class="btn ghost" href="/admin/ai-knowledge.php">📚 AI Knowledge</a>
    <a class="btn ghost" href="/admin/ai-center.php">💰 AI cost & cap</a>
    <a class="btn ghost" href="/admin/support-inbox.php">🙋 Help Desk</a>
    <a class="btn ghost" href="/admin/wa-routing.php">📝 Cancel requests</a>
    <a class="btn ghost" href="/admin/wa-templates.php">📄 Templates</a>
    <a class="btn ghost" href="/admin/ai-activity.php">🧾 AI Activity</a>
  </div>
</div>
<?php admin_footer(); ?>
