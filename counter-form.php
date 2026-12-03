<?php
/**
 * counter-form.php — the owner's paper forms, no login (cc1, owner 1 Dec 2026; includes/counterform.php).
 *
 *   /counter-form.php                    BLANK "DAILY COUNTER ACCOUNT" (A4, for pen filling). Anyone.
 *   /counter-form.php?desk=AMD[&bus=…]   the same, with that counter's printed name / number / mobile.
 *   /counter-form.php?form=ho            BLANK "HEAD OFFICE DAILY COLLECTION REPORT". Anyone.
 *   /counter-form.php?k=<morning link>   FILL + auto-fill + SAVE for ONE counter, today / yesterday, no login.
 *   /counter-form.php?demo=1[&form=ho]   cc2: the owner's DEMO sheet ("नमूना - यसरी भर्नुहोस्"), filled with his example figures.
 *
 * cc2 (owner 2 Dec 2026): the layout is SHariGlobal_Daily_*_with_Demo.pdf, and every page has "⬇ PDF" (a real A4 PDF
 * drawn by the server: api/counter-form.php?action=pdf) next to Print.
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
/* cs1 (owner 3 Dec 2026): with counter_simple_on the link opens the SIMPLE form (people + money) - &full=1 = the A4 sheet */
if ($desk !== null && CounterForm::simpleOn() && (string) ($_GET['full'] ?? '') !== '1') {
    $info = CounterForm::desk($desk);
    $day  = todayISO();
    $cfg  = ['api' => '/api/counter-form.php', 'k' => $k, 'desk' => $desk, 'deskName' => $info['name'], 'deskMob' => $info['mobile'],
        'day' => $day, 'cur' => CounterForm::currencyOf($desk)];
    echo CounterFormView::pageOpen('आजको हिसाब · ' . $info['name'], CounterFormView::simpleCss());
    ?>
<div class="cs-top no-print"><h1>🧾 आजको हिसाब · Today's account</h1><a href="/counter-form.php?k=<?= $e(rawurlencode($k)) ?>&amp;full=1">📄 पूरा फारम · Full form</a></div>
<?= CounterFormView::simpleSheet($info, $day) ?>
<?php
    echo CounterFormView::pageClose('window.CSC=' . CounterFormView::json($cfg) . ';' . CounterFormView::simplePageJs());
    exit;
}

if ($desk !== null) {
    $info = CounterForm::desk($desk);
    $day  = todayISO();
    $data = CounterForm::emptyData($desk, $day);
    $cfg  = ['api' => '/api/counter-form.php', 'k' => $k, 'desk' => $desk, 'day' => $day, 'office' => false, 'form' => null, 'data' => $data];
    echo CounterFormView::pageOpen('दैनिक काउन्टर हिसाब · ' . $info['name']);
    ?>
<div class="cf-nav no-print"><h1>🧾 <?= $e($info['name']) ?> · दैनिक काउन्टर हिसाब</h1><span class="cf-chip" id="cf-status">नयाँ फारम · New form</span></div>
<div class="cf-msg info no-print">☀️ बिहानको लिंक: लगइन चाहिँदैन। मिति, बस ✓, यात्रु र रकम भर्नुहोस् (वा ⚡ सिस्टमबाट भर्ने) - जोड/घटाउ आफैं हुन्छ। तल "Counter Incharge" मा नाम, अनि 💾 सेभ र ⬇ PDF।
  · Morning link, no login: fill (or ⚡ auto-fill) - totals work themselves out; write your name at the bottom, Save, then download the PDF.
  <a href="/counter-form.php?demo=1" target="_blank" rel="noopener">👀 नमूना हेर्नुहोस् · See the demo</a></div>
<div class="cf-bar no-print">
  <button type="button" class="cf-btn or" id="cf-auto"<?= CounterForm::linkAutofillOn() ? '' : ' hidden' ?>>⚡ सिस्टमबाट भर्ने · Auto-fill</button>
  <button type="button" class="cf-btn pri" id="cf-save">💾 सेभ · Save</button>
  <button type="button" class="cf-btn gr" id="cf-pdf">⬇ PDF डाउनलोड</button>
  <button type="button" class="cf-btn" id="cf-print">🖨️ प्रिन्ट · Print</button>
  <button type="button" class="cf-btn" id="cf-new">📄 नयाँ फारम · New</button>
  <a class="cf-btn" href="/counter-form.php?desk=<?= $e($desk) ?>" target="_blank" rel="noopener">⬜ खाली प्रिन्ट · Blank</a>
  <?php if (CounterForm::simpleOn()): ?><a class="cf-btn or" href="/counter-form.php?k=<?= $e(rawurlencode($k)) ?>">✏️ सजिलो फारम · Simple form</a><?php endif; ?>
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
$demo  = (string) ($_GET['demo'] ?? '') === '1';
$title = ($form === 'ho' ? 'दैनिक संकलन विवरण' : 'दैनिक काउन्टर हिसाब') . ($demo ? ' · नमूना Demo' : ' · Blank');
$pdfQ  = '/api/counter-form.php?action=pdf&form=' . $form . ($demo ? '&demo=1' : '&blank=1' . ($deskQ !== '' && $form !== 'ho' ? '&desk=' . rawurlencode($deskQ) : ''));
$other = $form === 'ho' ? 'counter' : 'ho';
echo CounterFormView::pageOpen($title);
?>
<div class="cf-nav no-print">
  <h1><?= $demo ? '👀' : '⬜' ?> <?= $form === 'ho' ? 'दैनिक संकलन विवरण (HO)' : 'दैनिक काउन्टर हिसाब' ?> · <?= $demo ? 'नमूना - यसरी भर्नुहोस्' : 'खाली फारम' ?></h1>
  <a href="/admin/counter-form.php">🔐 लगइन गरेर भर्ने · Sign in to fill &amp; save →</a>
</div>
<div class="cf-bar no-print">
  <a class="cf-btn gr" href="<?= $e($pdfQ) ?>">⬇ <?= $demo ? 'नमूना PDF' : 'खाली PDF' ?> डाउनलोड</a>
  <button type="button" class="cf-btn" id="cf-pdf">⬇ टाइप गरेको PDF · Typed PDF</button>
  <button type="button" class="cf-btn" onclick="window.print()">🖨️ प्रिन्ट · Print</button>
  <?php if ($demo): ?>
  <a class="cf-btn or" href="/counter-form.php<?= $form === 'ho' ? '?form=ho' : '' ?>">⬜ खाली फारम · Blank form</a>
  <?php else: ?>
  <a class="cf-btn or" href="/counter-form.php?demo=1<?= $form === 'ho' ? '&amp;form=ho' : '' ?>">👀 नमूना हेर्ने · See demo</a>
  <?php endif; ?>
  <a class="cf-btn" href="/counter-form.php?<?= $demo ? 'demo=1&amp;' : '' ?>form=<?= $other ?>"><?= $form === 'ho' ? '🧾 काउन्टर फारम · Counter form' : '🏢 HO संकलन फारम · HO report' ?></a>
</div>
<?php if ($demo): ?>
<div class="cf-msg info no-print">👀 यो <b>नमूना</b> हो - यसरी भर्नुहोस्। नीलो अंक बदलेर हेर्नुहोस्: जम्मा, खुद भाडा, बाँकी नगद आफैं मिल्छ। यहाँबाट केही सेभ हुँदैन।
  · A DEMO: change any figure and watch the totals work themselves out. Nothing is saved from this page.</div>
<?php else: ?>
<div class="cf-msg info no-print">🖊️ यो खाली फारम हो - प्रिन्ट / PDF गरेर कलमले भर्नुहोस्। यहाँ टाइप गरे जोड/घटाउ आफैं हुन्छ र "⬇ टाइप गरेको PDF" ले त्यही PDF दिन्छ, तर यहाँबाट सेभ हुँदैन।
  · A blank form: print or download it and fill by pen - or type here (totals are automatic) and download that as PDF. Nothing is saved from this page.</div>
<?php endif; ?>
<div class="cf-msg" id="cf-msg"></div>
<div class="cf-msg ok no-print">📲 काउन्टरको आफ्नै फोनबाट WhatsApp <b>+<?= $e(Settings::chatWhatsApp()) ?></b> मा <b>हिसाब</b> लेखेर पठाउनुहोस् - भर्ने र सेभ गर्ने लिंक तुरुन्तै आउँछ (लगइन चाहिँदैन)।
  · From the counter's own phone, send "hisab" to our WhatsApp - the fill-and-save link comes back at once.</div>
<?php
$pdfJs = 'var M=document.getElementById("cf-msg"),b=document.getElementById("cf-pdf");'
    . 'if(b)b.addEventListener("click",function(){ if(!f.valid()){CF.msg(M,"❌ रातो बक्सको अंक मिलेन · A number looks wrong.","err");return;} CF.pdf(' . CounterFormView::json($form) . ',f.data(),b,M); });';
if ($form === 'ho') {
    $ho = $demo ? CounterForm::demoHo() : CounterForm::hoBlank();
    echo CounterFormView::hoSheet($ho, ['blank' => !$demo, 'demo' => $demo]);
    echo CounterFormView::pageClose('var f=new CF.Form(document.querySelector(".cf-sheet"),' . CounterFormView::json($ho) . ');' . $pdfJs);
} else {
    $data = $demo ? CounterForm::demoCounter() : CounterForm::emptyData($deskQ, '', $busQ);
    echo CounterFormView::counterSheet($data, ['blank' => !$demo && $busQ === '', 'demo' => $demo]);
    echo CounterFormView::pageClose('var f=new CF.Form(document.querySelector(".cf-sheet"),' . CounterFormView::json($data) . ');' . $pdfJs);
}
