<?php
/**
 * =====================================================================
 *  admin/pay-journey.php — Pay Journey demo lab (pj1, 1 Dec 2026). Super admin only.
 *
 *  Owner (1 Dec, Nepali): "AiSensy jasto payment animation - mobile ra
 *  computer, ICICI Bank ra Global IME Bank". Here the owner plays every
 *  screen of the journey (assets/js/payjourney.js) WITHOUT a bank, without a
 *  booking and without money: a demo summary card + Pay, the secure-page
 *  opening, confirming, the green receipt + countdown, back with "paid",
 *  and the failed / held / slow screens. Everything is stamped DEMO.
 *
 *  Also: the switch pay_journey_on (customers' pay page; default off) and
 *  which name the Nepal receipts carry (pay_journey_np_bank: np = "Nepal QR
 *  (Fonepay)", gibl = "Global IME Bank"). Every change is audited.
 *  Nothing here touches a booking or a payment.
 * =====================================================================
 */
declare(strict_types=1);
require __DIR__ . '/_guard.php';
$admin = admin_boot();
if (!Auth::isSuperadmin()) {
    http_response_code(403);
    exit('Super admin only');
}
require_once INCLUDE_PATH . '/payjourney.php';
require_once INCLUDE_PATH . '/sitefacts.php';

$e     = static fn($v): string => Security::e((string) $v);
$flash = [];
if (($_SERVER['REQUEST_METHOD'] ?? 'GET') === 'POST') {
    if (!Security::verifyCsrf()) {
        $flash[] = ['bad', 'Session expired — page फेरि खोल्नुहोस्।'];
    } else {
        $oldOn = PayJourney::on();
        $oldNp = (string) Settings::get('pay_journey_np_bank', 'np');
        $on    = !empty($_POST['on']);
        $np    = (string) ($_POST['np'] ?? 'np') === 'gibl' ? 'gibl' : 'np';
        Settings::set('pay_journey_on', $on ? '1' : '0', 'bool', 'payments');
        Settings::set('pay_journey_np_bank', $np, 'string', 'payments');
        Logger::audit('payjourney.switch', 'settings', 'pay_journey_on',
            ['pay_journey_on' => $oldOn ? 1 : 0, 'pay_journey_np_bank' => $oldNp],
            ['pay_journey_on' => $on ? 1 : 0, 'pay_journey_np_bank' => $np], 'Pay journey switch');
        $flash[] = ['ok', $on ? 'ग्राहकको pay page मा अब नयाँ animation देखिन्छ · journey ON' : 'नयाँ animation बन्द · journey OFF (pay page पहिले जस्तै)'];
    }
}
$isOn  = PayJourney::on();
$npSet = (string) Settings::get('pay_journey_np_bank', 'np');
$csrf  = Security::csrfToken();

admin_header('Pay Journey (demo)', 'payment-center');
?>
<style>
.pjl{max-width:900px}
.pjl-card{background:var(--card);border:1px solid var(--line);border-radius:16px;padding:14px;margin:0 0 12px}
.pjl-card h2{font-size:16px;margin:0 0 8px}
.pjl-flash{border-radius:12px;padding:10px 12px;margin:0 0 10px;font-weight:700}
.pjl-flash.ok{background:#e7f8f0;color:#0a5c37}.pjl-flash.bad{background:#fdecee;color:#8a1c2b}
.pjl-demo{display:grid;grid-template-columns:1fr;gap:12px}
@media (min-width:760px){.pjl-demo{grid-template-columns:1.2fr 1fr}}
.pjl-sum{border:1px solid var(--line);border-radius:16px;padding:14px;background:var(--card)}
.pjl-sum h3{margin:0 0 2px;font-size:16px}
.pjl-sum small{color:var(--mut)}
.pjl-row{display:flex;justify-content:space-between;gap:10px;padding:7px 0;border-bottom:1px solid var(--line);font-size:14px}
.pjl-tot{display:flex;justify-content:space-between;align-items:center;margin:10px 0;padding:10px 12px;border-radius:12px;background:rgba(0,84,168,.12);color:var(--ink);font-weight:900}
.pjl-tot b{font-size:20px}
.pjl-way{display:grid;gap:6px;margin:8px 0}
.pjl-way label{display:flex;gap:10px;align-items:center;min-height:46px;padding:8px 12px;border:1px solid var(--line);border-radius:12px;font-weight:700;cursor:pointer}
.pjl-way input{width:20px;height:20px}
.pjl-way em{font-style:normal;font-size:11.5px;color:#7a4b00;background:#fff4e5;border-radius:99px;padding:1px 8px;margin-left:auto}
.pjl-pay{width:100%;min-height:52px;border:0;border-radius:14px;background:linear-gradient(120deg,#0054A8,#0C306C);color:#fff;font:inherit;font-size:16px;font-weight:900;cursor:pointer}
.pjl-btns{display:grid;grid-template-columns:repeat(auto-fit,minmax(150px,1fr));gap:8px}
.pjl-btns button{min-height:46px;border-radius:12px;border:1px solid var(--line);background:var(--card);color:var(--ink);font:inherit;font-weight:800;cursor:pointer}
.pjl-t{width:100%;border-collapse:collapse;font-size:13px}.pjl-t th,.pjl-t td{border-bottom:1px solid var(--line);padding:6px 4px;text-align:left;vertical-align:top}
.pjl-ok{color:#0a7c4a;font-weight:800}.pjl-wait{color:#7a4b00;font-weight:800}
.pjl-chk{display:flex;gap:8px;align-items:center;font-weight:700;margin:8px 0}.pjl-chk input{width:22px;height:22px}
.pjl select{min-height:44px;font-size:15px;border-radius:10px;border:1px solid var(--line);padding:6px 8px;background:var(--card);color:var(--ink);max-width:100%}
.pjl-save{min-height:46px;padding:8px 18px;border-radius:12px;border:0;background:#0b9e71;color:#fff;font:inherit;font-weight:900;cursor:pointer}
</style>
<div class="pjl">
  <?php foreach ($flash as [$t, $m]): ?><div class="pjl-flash <?= $e($t) ?>" role="status"><?= $e($m) ?></div><?php endforeach; ?>

  <div class="pjl-card">
    <h2>🎬 Pay Journey — DEMO</h2>
    <p style="margin:0">ग्राहकले तिर्दा देखिने नयाँ animation यहाँ बैंक, बुकिङ र पैसा बिना हेर्नुहोस्। फोनमा र computer मा दुवैमा खोलेर हेर्नुहोस्।
      <br><small>Card नम्बर र OTP सधैं बैंककै पेजमा मात्र — हाम्रो पेजमा कहिल्यै होइन। "सफल" स्क्रिन बैंकले पक्का गरेपछि मात्र आउँछ।</small></p>
  </div>

  <div class="pjl-demo">
    <div class="pjl-sum" id="pjlSum">
      <h3>Booking summary</h3><small>DEMO-0001 · Rupaidiha → Surat · demo only</small>
      <div class="pjl-row"><span>2 × Sleeper (A3, A4)</span><b id="pjlBase">₹3,400</b></div>
      <div class="pjl-row"><span>Pickup fee</span><b>₹0</b></div>
      <div class="pjl-tot"><span>तिर्ने रकम</span><b id="pjlTot">₹3,400</b></div>
      <div class="pjl-way" role="radiogroup" aria-label="Way to pay">
        <label><input type="radio" name="w" value="icici" checked> 💳 ICICI Bank — Card / Net banking</label>
        <label><input type="radio" name="w" value="upi"> ⚡ ICICI Bank — UPI</label>
        <label><input type="radio" name="w" value="np"> 🇳🇵 Nepal QR (Fonepay)</label>
        <label><input type="radio" name="w" value="gibl"> 💳 Global IME Bank — Card <em>बैंक key चाहिन्छ</em></label>
      </div>
      <button type="button" class="pjl-pay" id="pjlPay">Pay ₹3,400 →</button>
    </div>
    <div class="pjl-card" style="margin:0">
      <h2>अरू स्क्रिन · other screens</h2>
      <div class="pjl-btns">
        <button type="button" data-d="ok">✅ सफल</button>
        <button type="button" data-d="bankok">🏦 बैंकमा पुग्यो (टिकट बाँकी)</button>
        <button type="button" data-d="fail">❌ भएन</button>
        <button type="button" data-d="held">✋ फेरि नतिर्नु</button>
        <button type="button" data-d="slow">⏳ बैंक ढिलो</button>
        <button type="button" data-d="open">🔒 बैंक पेज खुल्दै</button>
      </div>
      <p style="margin:10px 0 0"><small>Language: page को माथि भाषा फेर्नुहोस् (नेपाली / हिन्दी / English)। Phone मा "reduce motion" on भए animation बिना text मात्र।</small></p>
    </div>
  </div>

  <div class="pjl-card" style="margin-top:12px">
    <h2>⚙️ ग्राहकको pay page मा चलाउने? · switch</h2>
    <form method="post" action="/admin/pay-journey.php">
      <input type="hidden" name="<?= $e(CSRF_TOKEN_NAME) ?>" value="<?= $e($csrf) ?>">
      <label class="pjl-chk"><input type="checkbox" name="on" value="1"<?= $isOn ? ' checked' : '' ?>> pay_journey_on — ग्राहकको pay page मा नयाँ animation (अहिले: <b><?= $isOn ? 'ON' : 'OFF' ?></b>)</label>
      <label style="display:grid;gap:4px;font-weight:700;margin:6px 0 10px">नेपाल रसिदमा नाम · Nepal receipt says
        <select name="np"><option value="np"<?= $npSet !== 'gibl' ? ' selected' : '' ?>>Nepal QR (Fonepay)</option><option value="gibl"<?= $npSet === 'gibl' ? ' selected' : '' ?>>Global IME Bank (QR खाता Global IME मा भए मात्र)</option></select></label>
      <button type="submit" class="pjl-save">Save</button>
    </form>
  </div>

  <div class="pjl-card">
    <h2>🏦 बैंक — के अहिले चल्छ, के बाँकी</h2>
    <table class="pjl-t">
      <tr><th>Bank / way</th><th>अहिले</th><th>चाहिने कुरा</th></tr>
      <tr><td>ICICI Bank — Card / Net banking (hosted page)</td><td class="pjl-ok">तयार (UAT)</td><td>Production MID / key — Pay Lab मा</td></tr>
      <tr><td>ICICI Bank — UPI (Instant UPI / QR)</td><td class="pjl-ok">तयार (UAT)</td><td>उही production key</td></tr>
      <tr><td>Nepal QR — Fonepay network</td><td class="pjl-ok">चलिरहेको</td><td>अफिस / bank mail ले पक्का गर्छ (उस्तै)</td></tr>
      <tr><td>Global IME Bank — Card gateway (Visa / Mastercard, 3-D Secure)</td><td class="pjl-wait">Animation तयार, जोड्न बाँकी</td><td>बैंकबाट e-commerce merchant onboarding: UAT keys + document</td></tr>
      <tr><td>Fonepay dynamic QR (आफैं पक्का हुने)</td><td class="pjl-wait">बाँकी</td><td>Global IME मार्फत Fonepay merchant API code + secret</td></tr>
      <tr><td>ConnectIPS (bank account बाट)</td><td class="pjl-wait">बाँकी</td><td>NCHL merchant id (ऐच्छिक)</td></tr>
    </table>
  </div>
</div>
<?= PayJourney::tags(['amount' => 3400, 'cur' => 'INR', 'pnr' => 'DEMO-0001', 'route' => 'Rupaidiha → Surat', 'date' => '2 Dec 2026',
    'merchant' => 'S Hari Global Pvt Ltd', 'home' => '/admin/pay-journey.php', 'bank' => 'icici', 'demo' => true]) ?>
<script>
(function () {
  var J = window.PayJourney; if (!J) return;
  var NPR = 5440;   /* demo only: ₹3,400 × 1.6 */
  var way = function () { var r = document.querySelector('input[name=w]:checked'); return r ? r.value : 'icici'; };
  var setWay = function (w) {
    var np = w === 'np' || w === 'gibl';
    J.configure({ cur: np ? 'NPR' : 'INR', amount: np ? NPR : 3400, bank: w === 'upi' ? 'icici' : w, chipAt: 'pjlSum' });
    var s = np ? 'रू 5,440' : '₹3,400';
    document.getElementById('pjlTot').textContent = s; document.getElementById('pjlBase').textContent = s;
    document.getElementById('pjlPay').textContent = 'Pay ' + s + ' →';
  };
  document.querySelectorAll('input[name=w]').forEach(function (r) { r.addEventListener('change', function () { setWay(way()); }); });
  setWay(way());
  var via = function (w) { return { icici: 'ICICI Bank · Card', upi: 'ICICI Bank · UPI', np: 'Nepal QR (Fonepay)', gibl: 'Global IME Bank · Card' }[w]; };
  var okAfter = function (w, ms) { setTimeout(function () { if (J.state() === 'confirm') J.success({ via: via(w), bank: w === 'upi' ? 'icici' : w, stay: true }); }, ms); };
  document.getElementById('pjlPay').addEventListener('click', function () {
    var c = document.querySelector('#pjlSum .pj-chip'); if (c) c.remove();
    var w = way();
    if (w === 'icici' || w === 'gibl') {
      /* the real flow goes to the bank's own page here (card + OTP there); the demo comes straight back */
      J.opening('#', { bank: w, noGo: true, wait: 2600, after: function () { J.confirming({}); okAfter(w, 2600); } });
    } else {
      J.confirming({}); okAfter(w, 2400);
    }
  });
  document.querySelectorAll('[data-d]').forEach(function (b) {
    b.addEventListener('click', function () {
      var d = b.getAttribute('data-d'), w = way();
      if (d === 'ok') J.success({ via: via(w), href: '/admin/pay-journey.php', seconds: 5 });
      else if (d === 'bankok') J.success({ via: via(w), bankOnly: true, stay: true });
      else if (d === 'fail') J.fail({ retry: function () { J.confirming({}); okAfter(w, 2000); } });
      else if (d === 'held') J.held({ tel: <?= json_encode('+' . (string) (SiteFacts::all()['support']['tel'] ?? '')) ?> });
      else if (d === 'slow') J.confirming({ slowAfter: 1500 });
      else if (d === 'open') J.opening('#', { bank: w === 'upi' ? 'icici' : w, noGo: true, wait: 3200, after: function () { J.close(); } });
    });
  });
})();
</script>
<?php admin_footer();
