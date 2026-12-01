<?php
/**
 * admin/company-rules.php — "📋 नियमहरू · Company rules" (acct1, owner 1 Dec 2026; includes/companyrules.php).
 *
 * The three rule lists in one place: bus crew (the owner's poster), passenger (printed on every ticket),
 * counter (the day account form). Everyone on the staff side can read and print; settings.manage edits
 * (one rule per line; empty = the built-in list). ?poster=crew prints the A4 poster for the bus wall,
 * the same words and the four bus phones; "WhatsApp" sends the list to the office / crew group by hand.
 */
declare(strict_types=1);
require __DIR__ . '/_guard.php';
$admin = admin_boot('bookings.view');
require_once INCLUDE_PATH . '/companyrules.php';
require_once INCLUDE_PATH . '/branchcash.php';

$e      =static fn($v): string => Security::e((string) $v);
$canEdit = Auth::isSuperadmin() || Auth::can('settings.manage');
$flash  = '';
if (($_SERVER['REQUEST_METHOD'] ?? 'GET') === 'POST') {
    if (!$canEdit) {
        http_response_code(403);
        exit('Not for your role.');
    }
    if (!Security::verifyCsrf()) {
        $flash = '⚠️ पेज पुरानो भयो - फेरि खोल्नुहोस् · Page expired, reload.';
    } else {
        $kind = (string) ($_POST['kind'] ?? '');
        if (in_array($kind, CompanyRules::KINDS, true)) {
            $before = CompanyRules::get($kind);
            $text   = isset($_POST['reset']) ? '' : (string) ($_POST['text'] ?? '');
            $after  = CompanyRules::save($kind, $text);
            Logger::audit('rules.save', 'settings', CompanyRules::key($kind), ['list' => $before], ['list' => $after], 'Rules (' . $kind . ') saved by admin #' . (int) $admin['id']);
            if ($kind === 'passenger') {
                Settings::set('ticket_identity_changed_at', (string) time(), 'int', 'company');   // every ticket redraws once with the new words (Ticket::staleBefore)
            }
            $flash = '✅ बचत भयो · Saved (' . count($after) . ')';
        }
    }
}

$poster = (string) ($_GET['poster'] ?? '') === 'crew';
[$hoPhone, $waPhone] = CompanyRules::phones();
$company = Settings::getString('company_name', 'S Hari Global Pvt. Ltd.');
$cin = trim(Settings::getString('company_cin', Settings::getString('company_reg_no', '')));
$email = trim(Settings::getString('company_email', ''));

if ($poster) {
    header('Content-Type: text/html; charset=utf-8');
    $icons = ['📋', '📲', '💺', '🎫', '🪪', '📢', '🤝', '🧳', '✅', '⭐', '⭐', '⭐', '⭐', '⭐', '⭐'];
    ?><!doctype html><html lang="ne"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width,initial-scale=1">
<title>Crew rules poster</title>
<style>
*{box-sizing:border-box;-webkit-print-color-adjust:exact;print-color-adjust:exact}
body{margin:0;background:#eef2f8;font-family:"Noto Sans Devanagari","Mukta",system-ui,sans-serif;color:#0b1f4a}
.p{max-width:820px;margin:0 auto;background:#fff;min-height:100vh}
.hd{background:linear-gradient(160deg,#0b2a63,#14408f);color:#fff;padding:22px 22px 30px;display:flex;gap:16px;align-items:center}
.hd img{width:110px}.hd h1{margin:0;font-size:38px;font-weight:900;letter-spacing:.5px;line-height:1}.hd .s{font-size:18px;margin-top:8px;display:flex;flex-wrap:wrap;gap:10px;align-items:center}
.hd .w{background:#e8701a;border-radius:999px;padding:3px 14px;font-weight:800;font-size:15px}
.rib{margin:-18px 30px 14px;background:#e8701a;color:#fff;text-align:center;font-weight:900;font-size:28px;padding:10px;border-radius:6px;box-shadow:0 6px 12px rgba(0,0,0,.18)}
.r{display:flex;gap:14px;align-items:center;margin:10px 18px;padding:12px 14px;border:2px solid #f1d2a8;border-radius:14px;box-shadow:0 2px 0 #f6e3c8}
.r i{font-style:normal;font-size:38px;width:56px;text-align:center}.r div{font-size:21px;font-weight:700;line-height:1.35}.r b{font-weight:900}
.sv{margin:12px 18px;background:#f6d9a8;border-radius:10px;padding:10px;text-align:center;font-weight:900;font-size:17px;color:#7a3d00}
.bx{margin:18px 18px 12px;border:2px solid #9fc0ef;border-radius:14px;padding:22px 12px 10px;position:relative}
.bx h2{position:absolute;top:-20px;left:50%;transform:translateX(-50%);margin:0;background:#0b2a63;color:#fff;border-radius:8px;padding:4px 18px;font-size:20px;white-space:nowrap}
.bs{display:grid;grid-template-columns:1fr 1fr;gap:6px 16px;font-size:17px}.bs div{border-bottom:1px solid #dfe7f5;padding:6px 2px}.bs b{font-weight:900}
.ft{background:#0b2a63;color:#d6e2ff;text-align:center;padding:12px;font-size:14px;line-height:1.6;border-top:4px solid #e8701a}.ft b{color:#ffc58f}
.no{max-width:820px;margin:10px auto;display:flex;gap:8px}.no button,.no a{min-height:46px;padding:0 16px;border-radius:12px;border:0;background:#0b2a63;color:#fff;font:800 15px system-ui;cursor:pointer;text-decoration:none;display:inline-flex;align-items:center}
@media print{.no{display:none}body{background:#fff}@page{size:A4 portrait;margin:6mm}}
@media(max-width:560px){.hd h1{font-size:26px}.rib{font-size:20px}.r div{font-size:17px}.bs{grid-template-columns:1fr}}
</style></head><body>
<div class="no"><button onclick="window.print()">🖨️ Print / PDF</button><a href="/admin/company-rules.php">← Back</a></div>
<div class="p">
  <div class="hd"><img src="/assets/img/logo-mark-tm.png" alt=""><div><h1>S. HARI GLOBAL PVT. LTD.</h1>
    <div class="s">India - Nepal AC Sleeper Bus Service <span class="w">www.shreehariglobal.in</span></div></div></div>
  <div class="rib"><?= $e(CompanyRules::TITLE['crew'][0]) ?></div>
  <?php foreach (CompanyRules::get('crew') as $i => $r): $parts = explode(':', $r, 2); ?>
    <div class="r"><i><?= $e($icons[$i] ?? '⭐') ?></i><div><?= $e(CompanyRules::digits((string) ($i + 1))) ?>. <?php if (count($parts) === 2): ?><b><?= $e($parts[0]) ?>:</b><?= $e($parts[1]) ?><?php else: ?><?= $e($r) ?><?php endif; ?></div></div>
  <?php endforeach; ?>
  <div class="sv"><?= $e(CompanyRules::SERVICES) ?></div>
  <div class="bx"><h2>हाम्रा <?= $e(CompanyRules::digits((string) count(CompanyRules::buses()))) ?> बसहरूको सम्पर्क नम्बर</h2>
    <div class="bs"><?php foreach (CompanyRules::buses() as $b): ?><div><b><?= $e($b['code']) ?></b> | <?= $e($b['name']) ?>: <?= $e($b['phone']) ?></div><?php endforeach; ?></div></div>
  <div class="ft"><b>CEO &amp; Director:</b> Sher B. Bishwokarma (<?= $e($waPhone) ?>) | <b>Head Office:</b> <?= $e($hoPhone) ?><br>
    <?= $cin !== '' ? '<b>CIN:</b> ' . $e($cin) . ' | ' : '' ?><?= $email !== '' ? $e($email) . ' | ' : '' ?>www.shreehariglobal.in</div>
</div>
</body></html><?php
    exit;
}

admin_header('📋 नियमहरू · Company rules', 'company-rules');
?>
<style>
.cr{max-width:980px;margin:0 auto 60px;font-size:15px}.cr *{box-sizing:border-box}
.cr-hero{border-radius:18px;padding:16px;color:#fff;background:linear-gradient(160deg,#0b2a63,#1d4f91);margin:4px 0 12px}
.cr-hero h1{margin:0;font-size:22px}.cr-hero p{margin:6px 0 0;opacity:.95}
.cr-tools{display:flex;flex-wrap:wrap;gap:8px;margin:0 0 12px}.cr-tools a{min-height:46px;padding:0 14px;border-radius:12px;border:2px solid #dfe5ee;background:#fff;color:#0b1f4a;font-weight:800;text-decoration:none;display:inline-flex;align-items:center}
.cr-msg{font-weight:800;padding:10px 12px;border-radius:12px;background:#e8f6ee;color:#0d5a33;margin:0 0 10px}
.cr-ed{background:#fff;border:1px solid #dfe5ee;border-radius:14px;padding:12px;margin:0 0 12px}
.cr-ed textarea{width:100%;min-height:200px;border:1px solid #c9d4e6;border-radius:10px;padding:10px;font:15px/1.6 system-ui,sans-serif}
.cr-ed button{min-height:46px;padding:0 16px;border-radius:12px;border:0;background:#0b2a63;color:#fff;font-weight:800;cursor:pointer;margin:8px 8px 0 0}.cr-ed button.g{background:#eef1f5;color:#0b1f4a}
.cr-ed .w{font-size:13px;color:#4a5878;margin-top:6px}
</style>
<div class="cr">
  <div class="cr-hero"><h1>📋 नियमहरू · Company rules</h1>
    <p>बस स्टाफ (ड्राइभर एप, चलानी, Bus Control), यात्रु (हरेक टिकटमा) र काउन्टर हिसाब फारममा यही नियम देखिन्छ। · These lists show on the driver app, the chalani, every ticket and the counter form.</p></div>
  <div class="cr-tools">
    <a href="/admin/company-rules.php?poster=crew" target="_blank" rel="noopener">🖨️ बसमा टाँस्ने पोस्टर · Crew poster (A4)</a>
    <a href="/admin/counter-form.php">📄 काउन्टर फारम · Counter form</a>
    <?php if (BranchCash::mayViewBoard($admin)): ?><a href="/admin/counter-ho-report.php">🏢 HO रिपोर्ट</a><?php endif; ?>
  </div>
  <?php if ($flash !== ''): ?><div class="cr-msg"><?= $e($flash) ?></div><?php endif; ?>
  <?php foreach (CompanyRules::KINDS as $k): ?>
    <?= CompanyRules::card($k, true) ?>
    <?php if ($canEdit): ?>
    <form class="cr-ed" method="post" action="/admin/company-rules.php">
      <?= Security::csrfField() ?><input type="hidden" name="kind" value="<?= $e($k) ?>">
      <label><b>✏️ <?= $e(CompanyRules::TITLE[$k][0]) ?></b> — एक लाइनमा एउटा नियम · one rule per line</label>
      <textarea name="text"><?= $e(implode("\n", CompanyRules::raw($k))) ?></textarea>
      <button type="submit">💾 बचत · Save</button><button type="submit" name="reset" value="1" class="g" onclick="return confirm('मूल नियममा फर्काउने? · Back to the built-in list?')">↺ मूल नियम · Built-in</button>
      <div class="w"><?= $k === 'passenger' ? 'टिकटको फोटोमा पहिलो ८ नियम छोटो लाइनमा देखिन्छ; {report} = रिपोर्टिङ मिनेट (सेटिङबाट)। · The ticket picture shows the first 8; {report} = the report-before minutes.' : ($k === 'counter' ? '{office} र {wa} = हेड अफिस र WhatsApp नम्बर। काउन्टर हिसाब फारममा देखिन्छ। · Shown on the counter form.' : '') ?></div>
    </form>
    <?php endif; ?>
  <?php endforeach; ?>
</div>
<?php admin_footer();
