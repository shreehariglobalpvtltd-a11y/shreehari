<?php
/**
 * admin/qr-codes.php - ticket QR codes to print and share: the office's, each counter's, each agent's (qc1, 2 Jan 2027).
 * Website QR = b.php, WhatsApp QR = wa.php: the pages that sell today. ?print=<code> is one A4 sheet. An agent or a counter sees
 * only its own. The code in the QR is sealed (includes/salecode.php).
 */
declare(strict_types=1);
require __DIR__ . '/_guard.php';
foreach (['qr', 'salecode', 'counterdesk', 'agentwallet'] as $f) { require_once INCLUDE_PATH . '/' . $f . '.php'; }
$admin = admin_boot('bookings.view');
$e  = static fn($v): string => Security::e((string) $v);
$me = (int) $admin['id'];
$all = Auth::seesEveryone() && !in_array((string) $admin['role'], ['agent', 'counter'], true);
$list = [];
$myDesk = (string) CounterDesk::forAdmin($me)['code'];
if ($all) { $list['OFFICE'] = ['name' => 'S Hari Global', 'sub' => 'कार्यालय', 'code' => '', 'agent' => false, 'town' => '']; }
foreach (CounterDesk::all(true) as $d) {
    if ($all || (string) $d['code'] === $myDesk) { $list[(string) $d['code']] = ['name' => (string) $d['name'], 'sub' => 'काउन्टर', 'code' => (string) $d['code'], 'agent' => false, 'town' => CounterDesk::townOf((string) $d['name'])]; }
}
foreach (Database::fetchAll("SELECT id, full_name, username FROM admins WHERE role = 'agent' AND is_active = 1" . ($all ? '' : ' AND id = ' . $me) . ' ORDER BY full_name') as $a) {
    $code = AgentWallet::agentCodeLabel((int) $a['id']);
    if ((string) $code !== '') { $list[(string) $code] = ['name' => (string) ($a['full_name'] ?: $a['username']), 'sub' => 'एजेन्ट ' . $code, 'code' => (string) $code, 'agent' => true, 'town' => '']; }
}
$one = is_string($_GET['print'] ?? null) ? ($list[strtoupper($_GET['print'])] ?? null) : null;
if ($one !== null) {
    $l = SaleCode::links($one['code'], $one['agent'], $one['town']);
    ?><!doctype html><html lang="ne"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width,initial-scale=1"><meta name="robots" content="noindex"><title>QR · <?= $e($one['name']) ?></title>
<style>@page{size:A4;margin:14mm}*{box-sizing:border-box}body{margin:0 auto;max-width:180mm;padding:14px;font:18px/1.45 Poppins,"Noto Sans Devanagari","Nirmala UI",system-ui,sans-serif;color:#0B1F4D;background:#fff;text-align:center}h1{font-size:34px;margin:6px 0 0;line-height:1.25}p{margin:6px 0}.q{display:grid;grid-template-columns:repeat(auto-fit,minmax(230px,1fr));gap:22px;margin:26px 0}.q div{border:3px solid #0B1F4D;border-radius:18px;padding:16px}.q b{font-size:24px;display:block}.q img{width:100%;max-width:72mm;image-rendering:pixelated}.q .w{border-color:#11703F;color:#0c5730}button{min-height:48px;padding:0 24px;font:700 17px system-ui}@media print{button{display:none}}</style></head><body>
<h1>टिकट यहीँबाट काट्नुहोस्</h1><p>भारत ⇄ नेपाल बस · S Hari Global</p>
<div class="q"><div><b>वेबसाइट</b><img src="<?= $e(QrCode::dataUri($l['web'], 10, 3)) ?>" alt="वेबसाइटको QR"><p>Scan गर्नुहोस्, नाम र मोबाइल लेख्नुहोस्</p></div><div class="w"><b>WhatsApp</b><img src="<?= $e(QrCode::dataUri($l['wa'], 10, 3)) ?>" alt="WhatsApp को QR"><p>Scan गर्नुहोस्, फारम भरेर Send थिच्नुहोस्</p></div></div>
<p><b><?= $e($one['name']) ?></b><?= $one['code'] !== '' ? ' · ' . $e($one['code']) : '' ?></p><button type="button" onclick="print()">छाप्ने / PDF</button></body></html><?php
    exit;
}
admin_header('टिकटको QR · Ticket QR codes', 'qr-codes');
?>
<style>.qc .r{display:flex;flex-wrap:wrap;align-items:center;gap:10px;padding:12px 0;border-bottom:1px solid var(--line,#e6ebf3)}.qc .r>span{flex:1;min-width:190px;overflow-wrap:anywhere}.qc small{display:block;font-size:13px}</style>
<div class="qc"><p>एजेन्टको QR बाट काटिएको टिकट त्यही एजेन्टको खातामा जान्छ। काउन्टरको QR ले चढ्ने ठाउँ भरिदिन्छ, तर यात्रु आफैँले काटेको टिकट कम्पनीको बिक्रीमा गनिन्छ।</p>
<?php foreach ($list as $k => $x): $l = SaleCode::links($x['code'], $x['agent'], $x['town']); ?><div class="r"><span><b><?= $e($x['name']) ?></b><small><?= $e($x['sub']) ?></small></span><a class="btn" target="_blank" href="/admin/qr-codes.php?print=<?= $e(rawurlencode((string) $k)) ?>">🖨 QR छाप्ने</a><button type="button" class="btn ghost" data-copy="<?= $e($l['web']) ?>">लिङ्क कपी</button><button type="button" class="btn ghost" data-copy="<?= $e($l['wa']) ?>">WhatsApp लिङ्क कपी</button></div><?php endforeach; ?></div>
<script>document.querySelectorAll('[data-copy]').forEach(function (b) { b.addEventListener('click', function () { var t = b.textContent; navigator.clipboard.writeText(b.dataset.copy).then(function () { b.textContent = '✅ कपी भयो'; setTimeout(function () { b.textContent = t; }, 1500); }, function () { prompt('Copy:', b.dataset.copy); }); }); });</script>
<?php admin_footer();
