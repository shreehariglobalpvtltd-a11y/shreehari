<?php
/**
 * counter-form.php — the owner's paper forms, no login (cc1, owner 1 Dec 2026; includes/counterform.php).
 *
 *   /counter-form.php                    BLANK "DAILY COUNTER ACCOUNT" (A4, for pen filling). Anyone.
 *   /counter-form.php?desk=AMD[&bus=…]   the same, with that counter's printed name / number / mobile.
 *   /counter-form.php?form=ho            BLANK "HEAD OFFICE DAILY COLLECTION REPORT". Anyone.
 *   /counter-form.php?k=<morning link>   FILL + auto-fill + SAVE for ONE counter, today / yesterday, no login.
 *
 * A blank page shows no money figure ever (the boxes may be typed into and printed, nothing is saved).
 * The morning link is per counter and signed (CounterForm::linkToken); the office resets it from
 * admin/counter-form.php. Saved forms and the HO report stay in the panel (login + permission).
 */
declare(strict_types=1);

if (!defined('SHG_APP')) {
    define('SHG_APP', true);
}
require_once __DIR__ . '/includes/bootstrap.php';
require_once INCLUDE_PATH . '/counterformview.php';

header('Cache-Control: no-store');
header('X-Robots-Tag: noindex, nofollow');
header('Referrer-Policy: no-referrer');   // the morning link never leaks to another site
$e = static fn($v): string => Security::e((string) $v);

$k    = trim((string) ($_GET['k'] ?? ''));
$form = (string) ($_GET['form'] ?? '') === 'ho' ? 'ho' : 'counter';
$desk = null;
if ($k !== '') {
    if (!Security::rateLimit('cform_page', 'ip:' . Security::clientIp(), 60, 60)) {
        http_response_code(429);
        exit('एकछिन पर्खनुहोस् · Wait a moment.');
    }
    $desk = CounterForm::ready() && CounterForm::on() ? CounterForm::parseLink($k) : null;
    if ($desk === null) {
        http_response_code(403);
        echo CounterFormView::pageOpen('लिंक चल्दैन · Link not valid')
            . '<div class="cf-msg err" style="margin-top:30px">🔒 यो लिंक अब चल्दैन (पुरानो वा बन्द)। हेड अफिस (' . $e(CounterForm::HO_PHONE) . ') बाट नयाँ लिंक माग्नुहोस्।<br>'
            . 'This link no longer works. Ask the head office for the new one.<br><br>'
            . '<a class="cf-btn" style="display:inline-block;padding:12px 16px;background:#10285a;color:#fff;border-radius:12px;text-decoration:none" href="/counter-form.php">⬜ खाली फारम प्रिन्ट · Blank form</a></div>'
            . CounterFormView::pageClose();
        exit;
    }
}

/* ------------------------------------------------------------ the morning link: fill + save */
if ($desk !== null) {
    $info = CounterForm::desk($desk);
    $day  = todayISO();
    $data = CounterForm::emptyData($desk, $day);
    $cfg  = ['api' => '/api/counter-form.php', 'k' => $k, 'desk' => $desk, 'day' => $day, 'office' => false, 'form' => null, 'data' => $data];
    echo CounterFormView::pageOpen('दैनिक काउन्टर हिसाब · ' . $info['name']);
    ?>
<div class="cf-nav no-print"><h1>🧾 <?= $e($info['name']) ?> · दैनिक काउन्टर हिसाब</h1><span class="cf-chip" id="cf-status">नयाँ फारम · New form</span></div>
<div class="cf-msg info no-print">☀️ बिहानको लिंक: लगइन चाहिँदैन। मिति, बस ✓, यात्रु र रकम भर्नुहोस् (वा ⚡ सिस्टमबाट भर्ने), "फारम भर्ने" मा नाम, अनि 💾 सेभ र 🖨️ प्रिन्ट।
  · Morning link, no login: fill (or ⚡ auto-fill), write your name, Save, then Print / PDF.</div>
<div class="cf-bar no-print">
  <button type="button" class="cf-btn or" id="cf-auto"<?= CounterForm::linkAutofillOn() ? '' : ' hidden' ?>>⚡ सिस्टमबाट भर्ने · Auto-fill</button>
  <button type="button" class="cf-btn pri" id="cf-save">💾 सेभ · Save</button>
  <button type="button" class="cf-btn gr" id="cf-print">🖨️ प्रिन्ट / PDF</button>
  <button type="button" class="cf-btn" id="cf-new">📄 नयाँ फारम · New</button>
  <a class="cf-btn" href="/counter-form.php?desk=<?= $e($desk) ?>" target="_blank" rel="noopener">⬜ खाली प्रिन्ट · Blank</a>
</div>
<div class="cf-msg" id="cf-msg"></div>
<?= CounterFormView::counterSheet($data) ?>
<div class="cf-list no-print" style="display:none"><h2>📂 यो फोनबाट सेभ गरेका फारम · Saved from this phone (today / yesterday)</h2><div id="cf-mine"></div></div>
<?php
    echo CounterFormView::pageClose('window.CFC=' . CounterFormView::json($cfg) . ';' . CounterFormView::counterPageJs());
    exit;
}

/* ------------------------------------------------------------ blank print (anyone, no money data) */
$deskQ = CounterForm::cleanKey($_GET['desk'] ?? '');
if ($deskQ !== '' && (str_starts_with($deskQ, 'AG:') || CounterDesk::get($deskQ) === null)) {
    $deskQ = '';   // a seller's own line is not printed on a public page
}
$busQ = strtoupper(trim((string) ($_GET['bus'] ?? '')));
$busQ = CounterForm::busByCode($busQ) !== null ? $busQ : '';
$title = $form === 'ho' ? 'HO दैनिक संकलन विवरण · Blank' : 'दैनिक काउन्टर हिसाब · Blank';
echo CounterFormView::pageOpen($title);
?>
<div class="cf-nav no-print">
  <h1>⬜ <?= $form === 'ho' ? 'हेड अफिस दैनिक संकलन विवरण' : 'दैनिक काउन्टर हिसाब' ?> · खाली फारम</h1>
  <a href="/admin/counter-form.php">🔐 लगइन गरेर भर्ने · Sign in to fill &amp; save →</a>
</div>
<div class="cf-bar no-print">
  <button type="button" class="cf-btn gr" onclick="window.print()">🖨️ खाली प्रिन्ट · Print blank</button>
  <?php if ($form === 'ho'): ?>
  <a class="cf-btn" href="/counter-form.php">🧾 काउन्टर फारम · Counter form</a>
  <?php else: ?>
  <a class="cf-btn" href="/counter-form.php?form=ho">🏢 HO रिपोर्ट फारम · HO report form</a>
  <?php endif; ?>
</div>
<div class="cf-msg info no-print">🖊️ यो खाली फारम हो - प्रिन्ट गरेर कलमले भर्नुहोस्। यहाँ टाइप गरेर पनि प्रिन्ट गर्न सकिन्छ, तर यहाँबाट सेभ हुँदैन।
  · A blank form: print it and fill by pen. You may type and print too, but nothing is saved from this page.</div>
<div class="cf-msg ok no-print">📲 काउन्टरको आफ्नै फोनबाट WhatsApp <b>+<?= $e(Settings::chatWhatsApp()) ?></b> मा <b>हिसाब</b> लेखेर पठाउनुहोस् - भर्ने र सेभ गर्ने लिंक तुरुन्तै आउँछ (लगइन चाहिँदैन)।
  · From the counter's own phone, send "hisab" to our WhatsApp - the fill-and-save link comes back at once.</div>
<?php
if ($form === 'ho') {
    $ho = CounterForm::hoBlank();
    echo CounterFormView::hoSheet($ho, ['blank' => true]);
    echo CounterFormView::pageClose('new CF.Form(document.querySelector(".cf-sheet"),' . CounterFormView::json($ho) . ');');
} else {
    $data = CounterForm::emptyData($deskQ, '', $busQ);
    echo CounterFormView::counterSheet($data, ['blank' => $busQ === '']);
    echo CounterFormView::pageClose('new CF.Form(document.querySelector(".cf-sheet"),' . CounterFormView::json($data) . ');');
}
