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
 * portal1 (25 Dec 2026): straight to the printer (USB / Bluetooth / RawBT), and
 * ?winapp=1 = the Windows counter app that prints with no window (PosPrinter::winApp).
 * Any signed-in staff member or agent may open it.
 */
declare(strict_types=1);
require __DIR__ . '/_guard.php';
require_once INCLUDE_PATH . '/posprinter.php';

$admin = admin_boot();
$e     = static fn($v): string => htmlspecialchars((string) $v, ENT_QUOTES, 'UTF-8');
$mine  = PosPrinter::profileFor($admin);

if (isset($_GET['winapp'])) {
    $w = PosPrinter::winApp($admin, (string) $_GET['winapp'] === 'edge' ? 'msedge' : 'chrome');
    header('Content-Type: application/octet-stream');
    header('Content-Disposition: attachment; filename="' . $w['file'] . '"');
    header('Cache-Control: no-store');
    exit($w['body']);
}

if (isset($_GET['test'])) {
    $p = (string) ($_GET['p'] ?? $mine);
    require_once INCLUDE_PATH . '/qr.php';
    if (!isset(PosPrinter::PROFILES[$p])) {
        $p = $mine;
    }
    ?><!doctype html>
<html lang="ne"><head><meta charset="utf-8"><meta name="robots" content="noindex"><title>Test print</title>
<style>
@page{margin:0}
<?= PosPrinter::SLIP_CSS ?>

@media screen{body{margin:10px auto;box-shadow:0 0 0 1px #ccc;padding:6px}}
</style></head>
<body data-prn="<?= $e($p) ?>">
<?php $logo = PosPrinter::logoUri(['entity' => str_starts_with($p, 'NP') ? 'NP' : 'IN']); $tq = $e(QrCode::dataUri('SHG TEST PRINT - NOT A TICKET - S HARI GLOBAL PVT LTD', 4, 2)); ?>
<div class="hd"><?php if ($logo !== ''): ?><img class="logo" src="<?= $e($logo) ?>" alt=""><?php endif; ?><div><h1>TEST PRINT · नमुना</h1><div class="sm b"><?= $e(PosPrinter::PROFILES[$p]) ?></div></div></div>
<div class="inv pnr">TEST-0000</div>
<div class="nm c">TEST राम बहादुर थापा</div>
<div class="top"><div class="seat"><small>सिट · SEAT</small><b>A1</b></div><div class="when"><small>मिति · DATE</small><b><?= $e(date('j M D')) ?></b><small>समय · TIME</small><b>13:00</b></div></div>
<div class="bus c">GJ-00-TEST-0000</div>
<div class="qrs"><div><img class="qr" src="<?= $tq ?>" alt="">LOCATION</div><div><img class="qr" src="<?= $tq ?>" alt="">VERIFY</div></div>
<div style="display:flex;justify-content:space-between"><span>|←</span><span class="sm">Both edges visible = the paper fits</span><span>→|</span></div>
<div class="box">यो टिकट होइन · This is not a ticket</div>
<script src="/assets/js/pos-printer.js?v=20261228a"></script>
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
.pp-card[hidden]{display:none}
.pp-ok{font-weight:800;color:#0B7A3B;align-self:center}
.pp-row [hidden],.pp-row[hidden]{display:none}
.pp-row input:disabled+b{opacity:.45}
.pp-btn,.pp-dl{display:inline-flex;align-items:center;min-height:44px;padding:0 16px;border-radius:12px;border:1.5px solid #1A3A6A;background:transparent;color:inherit;font:inherit;font-size:14px;font-weight:700;cursor:pointer;text-decoration:none}
.pp-row select{font:inherit;min-height:36px}
.pp-said{font-style:normal;font-weight:700;font-size:14px}
.pp-ol{margin:8px 0 0;padding-left:20px;display:grid;gap:10px}
.pp-note{font-size:13.5px;color:var(--mut,#5C6B80);line-height:1.5}
</style>
<div class="pp-wrap">
  <?php /* bp1 (27 Dec 2026): inside the S Hari Global Private Limited app the app's own printers print, so its one settings page is the one to open */ ?>
  <div class="pp-card mine" id="ppApp" hidden>
    <h2>🖨️ यो PC को प्रिन्टर · Printers of this PC</h2>
    <p class="pp-note">३ वटासम्म प्रिन्टर, अक्षरको size, गाढापन र Test print — सबै एकै ठाउँमा। एउटा प्रिन्टर भए पनि पुग्छ।</p>
    <div class="pp-act"><button type="button" class="pp-save" id="ppAppGo">प्रिन्टर सेटिङ खोल्ने · Open</button></div>
  </div>
  <div class="pp-card pp-note">
    <b>🖨️ टिकट प्रिन्टर · Ticket printer</b><br>
    यो सेटिङ <b>यही कम्प्युटर / फोनमा</b> मात्र बस्छ। नेपाल र भारतको, Agent र Office को प्रिन्टर छुट्टै राख्न मिल्छ।
    <br>Saved on this device only.
  </div>
  <?php /* pos2 (26 Dec 2026): the ticket POS - the Windows app is placed on the server by hand, like the APKs */
  $posExe = 'downloads/S-Hari-POS-Setup.exe'; ?>
  <div class="pp-card pp-note">
    <b>🎫 S Hari Global Private Limited — नेट नहुँदा पनि टिकट, बिल, हिसाब</b><br>
    Thermal प्रिन्टरमा driver बिना, click बिना छाप्छ। नेट आएपछि बिल आफैँ जान्छ र टिकट आफैँ आउँछ।
    <span class="pp-act"><?php if (is_file(ROOT_PATH . '/' . $posExe)): ?><a class="pp-dl" href="/<?= $e($posExe) ?>?v=<?= (int) filemtime(ROOT_PATH . '/' . $posExe) ?>">⬇️ Windows app</a><?php endif; ?><?php if (is_file(ROOT_PATH . '/downloads/S-Hari-POS.apk')): /* and1 (27 Dec 2026) */ ?><a class="pp-dl" href="/downloads/S-Hari-POS.apk?v=<?= (int) filemtime(ROOT_PATH . '/downloads/S-Hari-POS.apk') ?>">⬇️ Android app</a><?php endif; ?><a class="pp-dl" href="/pos/index.html">📱 फोनको Chrome मा खोल्ने</a></span>
  </div>
  <div class="pp-card pp-note">
    <b>⚡ POS जस्तो सीधै प्रिन्ट · Print with no window</b>
    <ol class="pp-ol">
      <li><b>Windows (USB, LAN, जुनसुकै प्रिन्टर):</b> Windows मा प्रिन्टर install गरेर <b>Default printer</b> बनाउनुहोस्। अनि तलको file डाउनलोड गरी Desktop मा राख्नुहोस् र त्यसैबाट काउन्टर खोल्नुहोस्। तल "Print window" नै राख्नुहोस्।
        <span class="pp-act"><a class="pp-dl" href="?winapp=chrome">⬇️ Chrome</a><a class="pp-dl" href="?winapp=edge">⬇️ Edge</a></span></li>
      <li><b>Bluetooth प्रिन्टर (Windows को Chrome / Edge):</b> पहिले Windows मा pair गर्नुहोस्, तल <b>Bluetooth / COM</b> छानेर "प्रिन्टर जोड्नुहोस्" थिच्नुहोस्।</li>
      <li><b>Android फोन / ट्याब्लेट:</b> USB cable (OTG) भए <b>USB</b>; Bluetooth वा WiFi प्रिन्टर भए Play Store को <b>RawBT</b> app मा प्रिन्टर जोडेर तल <b>RawBT</b> छान्नुहोस्।</li>
    </ol>
  </div>
<?php foreach (PosPrinter::PROFILES as $key => $label): ?>
  <form class="pp-card<?= $key === $mine ? ' mine' : '' ?>" data-prof="<?= $e($key) ?>" onsubmit="return false">
    <h2><?= $e($label) ?><?php if ($key === $mine): ?> <span class="pp-tag">तपाईंको · yours</span><?php endif; ?></h2>
    <div class="pp-row"><span>तरिका · Way</span>
      <label><input type="radio" name="via" value="dialog"><b>Print window</b></label>
      <label><input type="radio" name="via" value="usb"><b>USB</b></label>
      <label><input type="radio" name="via" value="serial"><b>Bluetooth / COM</b></label>
      <label><input type="radio" name="via" value="rawbt"><b>RawBT (Android)</b></label></div>
    <div class="pp-row pp-pair" hidden><span>प्रिन्टर · Printer</span>
      <button type="button" class="pp-btn">🔌 प्रिन्टर जोड्नुहोस् · Connect</button>
      <label class="pp-baud">Speed <select name="baud"><option>115200</option><option>38400</option><option>19200</option><option>9600</option></select></label>
      <em class="pp-said" role="status"></em></div>
    <div class="pp-row"><span>कागज · Paper</span>
      <label><input type="radio" name="paper" value="80"><b>80 mm</b></label>
      <label><input type="radio" name="paper" value="58"><b>58 mm</b></label></div>
    <div class="pp-row"><span>अक्षर · Letter size</span>
      <label><input type="radio" name="size" value="s"><b>सानो · Small</b></label>
      <label><input type="radio" name="size" value="m"><b>ठीक · Normal</b></label>
      <label><input type="radio" name="size" value="l"><b>ठूलो · Large</b></label>
      <label><input type="radio" name="size" value="x"><b>धेरै ठूलो · Extra large</b></label></div>
    <div class="pp-row"><span>गाढापन · Darkness</span>
      <label><input type="radio" name="dark" value="0"><b>हल्का · Light</b></label>
      <label><input type="radio" name="dark" value="1"><b>गाढा · Dark</b></label>
      <label><input type="radio" name="dark" value="2"><b>धेरै गाढा · Extra dark</b></label></div>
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
<script src="/assets/js/pos-printer.js?v=20261228a"></script>
<script>
(function () {
  if (window.__shariSetup && window.chrome && window.chrome.webview) {
    Array.prototype.forEach.call(document.querySelectorAll('.pp-wrap>.pp-card'), function (c) { c.hidden = c.id !== 'ppApp'; });
    document.getElementById('ppAppGo').addEventListener('click', function () { window.chrome.webview.postMessage({ shd: 'setup' }); });
    return;
  }
  if (!window.ShgPrinter) return;
  function read(f) {
    return {
      v: 2,
      paper: (f.querySelector('[name=paper]:checked') || {}).value,
      size: (f.querySelector('[name=size]:checked') || {}).value,
      copies: (f.querySelector('[name=copies]:checked') || {}).value,
      via: (f.querySelector('[name=via]:checked') || {}).value,
      dark: (f.querySelector('[name=dark]:checked') || {}).value,
      baud: f.querySelector('[name=baud]').value,
      auto: f.querySelector('[name=auto]').checked ? 1 : 0,
      close: f.querySelector('[name=close]').checked ? 1 : 0
    };
  }
  Array.prototype.forEach.call(document.querySelectorAll('form[data-prof]'), function (f) {
    var key = f.getAttribute('data-prof'), p = ShgPrinter.get(key), ok = f.querySelector('.pp-ok');
    ['paper', 'size', 'copies', 'via', 'dark'].forEach(function (n) {
      var el = f.querySelector('[name=' + n + '][value="' + p[n] + '"]'); if (el) el.checked = true;
    });
    f.querySelector('[name=auto]').checked = !!p.auto;
    f.querySelector('[name=close]').checked = !!p.close;
    f.querySelector('[name=baud]').value = String(p.baud);
    var said = f.querySelector('.pp-said');
    Array.prototype.forEach.call(f.querySelectorAll('[name=via]'), function (r) { if (!ShgPrinter.can(r.value) && !r.checked) r.disabled = true; });
    function way() {
      var v = read(f).via;
      f.querySelector('.pp-pair').hidden = v !== 'usb' && v !== 'serial';
      f.querySelector('.pp-baud').hidden = v !== 'serial';
    }
    way();
    f.querySelector('.pp-btn').addEventListener('click', function () {
      said.textContent = '';
      ShgPrinter.pair(read(f).via).then(function (n) { save(); said.textContent = '✅ ' + n; },
        function (e) { said.textContent = e && e.name === 'NotFoundError' ? 'प्रिन्टर छानिएन · No printer picked' : '⚠️ जोडिएन · Could not connect'; });
    });
    function save() { var done = ShgPrinter.set(key, read(f)); ok.hidden = !done; return done; }
    f.querySelector('.pp-save').addEventListener('click', save);
    f.querySelector('.pp-test').addEventListener('click', function () {
      save();
      window.open('/admin/printer-setup.php?test=1&p=' + encodeURIComponent(key), '_blank', 'width=420,height=700');
    });
    f.addEventListener('change', function () { ok.hidden = true; way(); });
  });
})();
</script>
<?php
admin_footer();
