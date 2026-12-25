<?php
/**
 * admin/printer-setup.php — set the ticket printer of THIS computer / phone
 * (pos1, 25 Dec 2026).
 *
 * Owner: "thermal printer ticket ko lagi setup garna milne, Nepal ra India ko
 * alag, login jastai portal anusar farak."
 *
 * Four profiles: India / Nepal x Agent / Office. The one that matches the
 * signed-in person (their desk's side, their account's portal) is marked
 * "yours" and is the one admin/ticket-80mm.php uses. The choice is saved on
 * the device (assets/js/pos-printer.js) - no database, no setting, no ticket
 * fact changes. ?test=1&p=NP:agent prints a sample slip, never a real ticket.
 * Any signed-in staff member or agent may open it.
 */
declare(strict_types=1);
require __DIR__ . '/_guard.php';
require_once INCLUDE_PATH . '/posprinter.php';

$admin = admin_boot();
$e     = static fn($v): string => htmlspecialchars((string) $v, ENT_QUOTES, 'UTF-8');
$mine  = PosPrinter::profileFor($admin);

if (isset($_GET['test'])) {
    $p = (string) ($_GET['p'] ?? $mine);
    if (!isset(PosPrinter::PROFILES[$p])) {
        $p = $mine;
    }
    ?><!doctype html>
<html lang="ne"><head><meta charset="utf-8"><meta name="robots" content="noindex"><title>Test print</title>
<style>
@page{size:80mm auto;margin:3mm}
*{box-sizing:border-box}
body{margin:0;width:74mm;font:12px/1.35 "Segoe UI",Arial,"Noto Sans Devanagari",sans-serif;color:#000}
h1{font-size:15px;margin:0;text-align:center}
.logo{display:block;margin:0 auto 4px;max-width:36mm;max-height:20mm;filter:grayscale(1) contrast(1.25)}
.c{text-align:center}.sm{font-size:10px}
.pnr{font-size:18px;font-weight:800;text-align:center;margin:4px 0}
hr{border:0;border-top:1px dashed #000;margin:5px 0}
.qr{display:block;margin:4px auto;width:34mm;height:34mm;border:3px solid #000;background:repeating-conic-gradient(#000 0 25%,#fff 0 50%) 0 0/6mm 6mm}
.seat{border:2px solid #000;border-radius:4px;padding:2px 4px;margin:4px 0;text-align:center}
.seat b{display:block;font-size:26px;font-weight:900}
.rule{display:flex;justify-content:space-between;font-size:9px}
@media screen{body{margin:10px auto;box-shadow:0 0 0 1px #ccc;padding:6px}}
</style></head>
<body data-prn="<?= $e($p) ?>">
<?php if (($logo = PosPrinter::logoUri(['entity' => str_starts_with($p, 'NP') ? 'NP' : 'IN'])) !== ''): ?><img class="logo" src="<?= $e($logo) ?>" alt=""><?php endif; ?>
<h1>TEST PRINT · नमुना</h1>
<div class="c sm"><?= $e(PosPrinter::PROFILES[$p]) ?></div>
<hr>
<div class="pnr">SAMPLE-0000</div>
<div class="qr"></div>
<div class="seat"><small>सिट · SEAT</small><b>L12 · U3</b></div>
<div class="rule"><span>|← बायाँ · left</span><span>दायाँ · right →|</span></div>
<hr>
<div class="c sm">दुवै किनारा र तलको लाइन पूरा देखियो भने कागज ठीक छ।<br>Both edges and this line visible = the paper fits.<br>यो टिकट होइन · This is not a ticket.</div>
<script src="/assets/js/pos-printer.js?v=20261225q"></script>
<script>window.addEventListener('load', function () { if (window.ShgPrinter) ShgPrinter.apply(document, document.body.getAttribute('data-prn')); });</script>
</body></html><?php
    exit;
}

admin_header('Printer setup');
?>
<style>
.pp-wrap{max-width:860px;margin:0 auto;display:grid;gap:14px}
.pp-card{background:var(--card,#fff);border:1px solid var(--line,#dfe5ef);border-radius:16px;padding:16px}
.pp-card.mine{border:2px solid #F07C1F}
.pp-card h2{margin:0 0 10px;font-size:17px;display:flex;gap:8px;align-items:center;flex-wrap:wrap}
.pp-tag{font-size:12px;font-weight:800;padding:3px 10px;border-radius:999px;background:#F07C1F;color:#fff}
.pp-row{display:flex;flex-wrap:wrap;gap:8px;align-items:center;margin:8px 0}
.pp-row>span{flex:0 0 150px;font-weight:700;font-size:14px}
.pp-row label{display:inline-flex;align-items:center;gap:6px;min-height:44px;padding:0 14px;border:1.5px solid var(--line,#dfe5ef);border-radius:12px;cursor:pointer;font-size:14px}
.pp-row input:checked+b{color:#d4570c}
.pp-act{display:flex;gap:8px;flex-wrap:wrap;margin-top:10px}
.pp-act button{min-height:46px;padding:0 18px;border-radius:12px;border:0;font:inherit;font-weight:800;cursor:pointer}
.pp-save{background:#1A3A6A;color:#fff}.pp-test{background:#eef2f8;color:#142033}
.pp-ok{font-weight:800;color:#0B7A3B;align-self:center}
.pp-note{font-size:13.5px;color:var(--mut,#5C6B80);line-height:1.5}
</style>
<div class="pp-wrap">
  <div class="pp-card pp-note">
    <b>🖨️ टिकट प्रिन्टर · Ticket printer</b><br>
    यो सेटिङ <b>यही कम्प्युटर / फोनमा</b> मात्र बस्छ। नेपाल र भारतको, Agent र Office को प्रिन्टर छुट्टै राख्न मिल्छ।
    प्रिन्टर Windows / Android मा पहिले जोडिएको हुनुपर्छ (USB, Bluetooth वा LAN), र प्रिन्ट गर्दा त्यही प्रिन्टर छान्नुहोस्।<br>
    Saved on this device only. Pair the printer with Windows / Android first, then pick it in the print window.
  </div>
<?php foreach (PosPrinter::PROFILES as $key => $label): ?>
  <form class="pp-card<?= $key === $mine ? ' mine' : '' ?>" data-prof="<?= $e($key) ?>" onsubmit="return false">
    <h2><?= $e($label) ?><?php if ($key === $mine): ?> <span class="pp-tag">तपाईंको · yours</span><?php endif; ?></h2>
    <div class="pp-row"><span>कागज · Paper</span>
      <label><input type="radio" name="paper" value="80"><b>80 mm</b></label>
      <label><input type="radio" name="paper" value="58"><b>58 mm</b></label></div>
    <div class="pp-row"><span>अक्षर · Letter size</span>
      <label><input type="radio" name="size" value="s"><b>सानो · Small</b></label>
      <label><input type="radio" name="size" value="m"><b>ठीक · Normal</b></label>
      <label><input type="radio" name="size" value="l"><b>ठूलो · Large</b></label></div>
    <div class="pp-row"><span>प्रति · Copies</span>
      <label><input type="radio" name="copies" value="1"><b>1</b></label>
      <label><input type="radio" name="copies" value="2"><b>2</b></label>
      <label><input type="radio" name="copies" value="3"><b>3</b></label></div>
    <div class="pp-row"><span>आफैँ · Automatic</span>
      <label><input type="checkbox" name="auto"><b>टिकट खुल्नासाथ प्रिन्ट · Print as the slip opens</b></label>
      <label><input type="checkbox" name="close"><b>प्रिन्टपछि बन्द · Close after printing</b></label></div>
    <div class="pp-act">
      <button type="button" class="pp-save">सेभ · Save</button>
      <button type="button" class="pp-test">नमुना प्रिन्ट · Test print</button>
      <span class="pp-ok" hidden>✅ सेभ भयो · Saved</span>
    </div>
  </form>
<?php endforeach; ?>
</div>
<script src="/assets/js/pos-printer.js?v=20261225q"></script>
<script>
(function () {
  if (!window.ShgPrinter) return;
  function read(f) {
    return {
      paper: (f.querySelector('[name=paper]:checked') || {}).value,
      size: (f.querySelector('[name=size]:checked') || {}).value,
      copies: (f.querySelector('[name=copies]:checked') || {}).value,
      auto: f.querySelector('[name=auto]').checked ? 1 : 0,
      close: f.querySelector('[name=close]').checked ? 1 : 0
    };
  }
  Array.prototype.forEach.call(document.querySelectorAll('form[data-prof]'), function (f) {
    var key = f.getAttribute('data-prof'), p = ShgPrinter.get(key), ok = f.querySelector('.pp-ok');
    ['paper', 'size', 'copies'].forEach(function (n) {
      var el = f.querySelector('[name=' + n + '][value="' + p[n] + '"]'); if (el) el.checked = true;
    });
    f.querySelector('[name=auto]').checked = !!p.auto;
    f.querySelector('[name=close]').checked = !!p.close;
    function save() { var done = ShgPrinter.set(key, read(f)); ok.hidden = !done; return done; }
    f.querySelector('.pp-save').addEventListener('click', save);
    f.querySelector('.pp-test').addEventListener('click', function () {
      save();
      window.open('/admin/printer-setup.php?test=1&p=' + encodeURIComponent(key), '_blank', 'width=420,height=700');
    });
    f.addEventListener('change', function () { ok.hidden = true; });
  });
})();
</script>
<?php
admin_footer();
