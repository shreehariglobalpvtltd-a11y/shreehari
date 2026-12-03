<?php
/**
 * admin/counter-form.php — "दैनिक काउन्टर हिसाब · Daily counter account" paper form, signed in
 * (cc1, owner 1 Dec 2026; includes/counterform.php, includes/counterformview.php).
 *
 *   ?day=YYYY-MM-DD   the day's saved forms (a counter: its own, today / yesterday; the office: every counter)
 *   ?desk=CODE        the office fills / reads for another counter
 *   ?id=N             open a saved form
 *
 * The page is the A4 sheet itself (fill, ⚡ auto-fill, save, print / PDF), the day's saved forms, and for
 * the office: every counter's MORNING LINK (copy / WhatsApp / reset) and the blank print links.
 * A counter needs bookings.view (the same people who take money); the office: BranchCash::mayViewBoard.
 */
declare(strict_types=1);
require __DIR__ . '/_guard.php';
$admin = admin_boot();
require_once INCLUDE_PATH . '/counterformview.php';

$actor = CounterForm::actorAdmin($admin);
if (!$actor['office'] && !Auth::can('bookings.view')) {
    admin_boot('bookings.view');
    http_response_code(403);
    exit('Not for your role.');
}
$e = static fn($v): string => Security::e((string) $v);
$isChk = BranchCash::mayCheck($admin);

if (!CounterForm::ready()) {
    echo CounterFormView::pageOpen('Counter form') . '<div class="cf-msg err">Not set up yet: database/upgrade-2026-12-01-cc1-counter-forms.sql</div>' . CounterFormView::pageClose();
    exit;
}

$err = '';
$own = CounterShift::dayKeyFor((int) $admin['id']);
$askDesk = CounterForm::cleanKey($_GET['desk'] ?? '');
if ($askDesk === '' && $actor['office'] && ($own === '' || str_starts_with($own, 'AG:'))) {
    $askDesk = 'MSA';   // the office with no desk of its own starts at the head office's counter
}
try {
    $desk = CounterForm::deskFor($actor, $askDesk !== '' ? $askDesk : null);
} catch (CounterFormError $x) {
    $desk = $own;
    $err  = $x->getMessage();
}
try {
    $day = CounterForm::dayFor($actor, (string) ($_GET['day'] ?? ''));
} catch (CounterFormError $x) {
    $day = todayISO();
    $err = $x->getMessage();
}

$form = null;
$id = (int) ($_GET['id'] ?? 0);
if ($id > 0) {
    $row = CounterForm::get($id);
    if ($row !== null && CounterForm::mayOpen($actor, $row)) {
        $form = CounterForm::view($row);
        $desk = $form['desk'];
    } else {
        $err = 'यो फारम खोल्न मिलेन · This form cannot be opened.';
    }
}
$data = $form !== null ? $form['data'] : CounterForm::emptyData($desk, $day);
if ($form === null) {
    $me = trim((string) ($admin['full_name'] ?? ''));
    $data['filled_by'] = $me;
}
$list = CounterForm::listDay($day, $actor['office'] ? null : $desk);
$info = CounterForm::desk($desk);

$cfg = ['api' => '/api/counter-form.php', 'csrf' => Security::csrfToken(), 'desk' => $desk, 'day' => $day, 'office' => $actor['office'],
    'form' => $form === null ? null : ['id' => $form['id'], 'version' => $form['version'], 'status' => $form['status'],
        'statusNe' => $form['statusNe'], 'statusEn' => $form['statusEn']], 'data' => $data];
$m = static fn($v, string $dk = ''): string => CounterForm::money((float) $v, $dk !== '' ? CounterForm::currencyOf($dk) : 'INR');   // cs1: a Nepal counter in रू
$simple = CounterForm::simpleOn();
/* cs1 (owner 3 Dec 2026): the simple form for a signed-in counter (?simple=1) - the same save as the morning link */
if ($simple && (string) ($_GET['simple'] ?? '') === '1' && $form === null) {
    $scfg = ['api' => '/api/counter-form.php', 'csrf' => Security::csrfToken(), 'desk' => $desk, 'deskName' => $info['name'], 'deskMob' => $info['mobile'],
        'day' => $day, 'cur' => CounterForm::currencyOf($desk)];
    echo CounterFormView::pageOpen('आजको हिसाब · ' . $info['name'], CounterFormView::simpleCss());
    echo '<div class="cs-top no-print"><a href="/admin/counter-form.php?desk=' . $e(rawurlencode($desk)) . '&amp;day=' . $e($day) . '">← पूरा फारम र सूची · Full form &amp; list</a></div>';
    echo CounterFormView::simpleSheet($info, $day);
    echo CounterFormView::pageClose('window.CSC=' . CounterFormView::json($scfg) . ';' . CounterFormView::simplePageJs());
    exit;
}
echo CounterFormView::pageOpen('दैनिक काउन्टर हिसाब · ' . $info['name']);
?>
<div class="cf-nav no-print">
  <a href="/admin/">← प्यानल · Panel</a>
  <h1>🧾 दैनिक काउन्टर हिसाब · <?= $e($info['name'] !== '' ? $info['name'] : $desk) ?></h1>
  <?php if ($actor['office']): ?><a href="/admin/counter-ho-report.php?day=<?= $e($day) ?>">🏢 HO रिपोर्ट · HO report →</a><?php endif; ?>
</div>
<?php if ($err !== ''): ?><div class="cf-msg err"><?= $e($err) ?></div><?php endif; ?>
<?php if ($simple): ?>
<div class="cf-bar no-print"><a class="cf-btn or" href="?simple=1&amp;desk=<?= $e(rawurlencode($desk)) ?>&amp;day=<?= $e($day) ?>">✏️ सजिलो फारम (मान्छे र पैसा) · Simple form</a></div>
<?php endif; ?>
<?php if ($simple && $actor['office']):
    $mh = CounterForm::mainHisab($day); ?>
<div class="cf-list no-print" id="main-hisab">
  <h2>📊 मुख्य हिसाब · Main account — <?= $e($day) ?> <?= $e(CounterForm::bs($day)) ?></h2>
  <p class="muted">काउन्टरले सेभ गर्नासाथ यहाँ आफैं जोडिन्छ। भारत (₹) र नेपाल (रू) छुट्टाछुट्टै - कहिल्यै मिसिँदैन। · Every saved counter form adds here by itself; India ₹ and Nepal रू are two accounts, never added together.</p>
  <?php foreach (['IN' => '🇮🇳 भारत हिसाब (₹) · India', 'NP' => '🇳🇵 नेपाल हिसाब (रू) · Nepal'] as $ak => $alabel):
      $a = $mh[$ak]; $mm = static fn($v): string => CounterForm::money((float) $v, $a['cur']); ?>
  <h2 style="margin-top:12px"><?= $e($alabel) ?></h2>
  <?php if ($a['rows'] === []): ?><p class="muted">आज कुनै काउन्टरले भरेको छैन · No counter has filled yet.</p><?php else: ?>
  <div class="scroll"><table><thead><tr><th>काउन्टर</th><th class="r">यात्रु</th><th class="r">नगद</th><th class="r">QR/अनलाइन</th><th class="r">जम्मा</th><th class="r">खर्च</th><th class="r">पठाएको</th><th class="r">बाँकी</th><th>भर्ने</th></tr></thead><tbody>
  <?php foreach ($a['rows'] as $r): ?>
    <tr><td><?= $e($r['name']) ?></td><td class="r"><?= (int) $r['pax'] ?></td><td class="r"><?= $mm($r['cash']) ?></td><td class="r"><?= $mm($r['online']) ?></td>
      <td class="r"><b><?= $mm($r['total']) ?></b></td><td class="r"><?= $mm($r['expenses']) ?></td><td class="r"><?= $mm($r['handover']) ?></td><td class="r"><?= $mm($r['left']) ?></td>
      <td><?= $e(implode(', ', $r['by'])) ?></td></tr>
  <?php endforeach; $t = $a['tot']; ?>
    <tr style="background:#f3f6fb;font-weight:800"><td>जम्मा · Total</td><td class="r"><?= (int) $t['pax'] ?></td><td class="r"><?= $mm($t['cash']) ?></td><td class="r"><?= $mm($t['online']) ?></td>
      <td class="r"><?= $mm($t['total']) ?></td><td class="r"><?= $mm($t['expenses']) ?></td><td class="r"><?= $mm($t['handover']) ?></td><td class="r"><?= $mm($t['left']) ?></td><td></td></tr>
  </tbody></table></div>
  <?php endif; endforeach; ?>
</div>
<?php endif; ?>
<?php if ($actor['office']): ?>
<form class="cf-bar no-print" method="get">
  <select name="desk" aria-label="Counter">
    <?php foreach (CounterForm::linkDesks() as $d): ?>
    <option value="<?= $e($d['key']) ?>"<?= $d['key'] === $desk ? ' selected' : '' ?>><?= $e($d['key'] . ' · ' . $d['name']) ?></option>
    <?php endforeach; ?>
    <?php if (str_starts_with($desk, 'AG:')): ?><option value="<?= $e($desk) ?>" selected><?= $e($info['name']) ?></option><?php endif; ?>
  </select>
  <input type="date" name="day" value="<?= $e($day) ?>" max="<?= $e(todayISO()) ?>" aria-label="Day">
  <button class="cf-btn" type="submit">खोल्ने · Open</button>
</form>
<?php endif; ?>
<div class="cf-bar no-print">
  <button type="button" class="cf-btn or" id="cf-auto">⚡ सिस्टमबाट भर्ने · Auto-fill</button>
  <button type="button" class="cf-btn pri" id="cf-save">💾 सेभ · Save</button>
  <button type="button" class="cf-btn gr" id="cf-pdf">⬇ PDF डाउनलोड</button>
  <button type="button" class="cf-btn" id="cf-print">🖨️ प्रिन्ट · Print</button>
  <button type="button" class="cf-btn" id="cf-new">📄 नयाँ फारम · New</button>
  <a class="cf-btn" href="/counter-form.php?desk=<?= $e(str_starts_with($desk, 'AG:') ? '' : $desk) ?>" target="_blank" rel="noopener">⬜ खाली प्रिन्ट · Blank</a>
  <a class="cf-btn" href="/counter-form.php?demo=1" target="_blank" rel="noopener">👀 नमूना · Demo</a>
  <span class="cf-chip" id="cf-status"></span>
</div>
<div class="cf-msg info no-print">बस ✓ र मिति छानेर ⚡ थिच्नुहोस् - सिस्टमको बिक्री, खर्च र हस्तान्तरण आउँछ। जाँचेर मिलाउनुहोस्, "फारम भर्ने" मा नाम, अनि 💾 सेभ। · Tick the bus, pick the date, ⚡ auto-fill, correct, Save, Print.</div>
<div class="cf-msg" id="cf-msg"></div>
<?= CounterFormView::counterSheet($data) ?>

<div class="cf-list no-print">
  <h2>📂 <?= $e($day) ?> <?= $e(CounterForm::bs($day)) ?> · सेभ भएका फारम · Saved forms (<?= count($list) ?>)</h2>
  <?php if ($list === []): ?><p class="muted">अहिलेसम्म कुनै फारम छैन · No form saved for this day yet.</p><?php else: ?>
  <div class="scroll"><table><thead><tr><th>#</th><th>काउन्टर · Counter</th><th>बस · Bus</th><th class="r">यात्रु</th><th class="r">नगद</th><th class="r">अनलाइन</th><th class="r">खर्च</th><th class="r">हस्तान्तरण</th><th class="r">बाँकी</th><th>भर्ने · By</th><th>स्थिति</th><th></th></tr></thead><tbody>
  <?php foreach ($list as $f): ?>
    <tr><td><?= (int) $f['id'] ?></td><td><?= $e($f['desk']) ?></td><td><?= $e($f['bus'] !== '' ? $f['bus'] : '—') ?></td>
      <td class="r"><?= (int) $f['pax'] ?></td><td class="r"><?= $m($f['cash'], $f['desk']) ?></td><td class="r"><?= $m($f['online'], $f['desk']) ?></td><td class="r"><?= $m($f['expenses'], $f['desk']) ?></td>
      <td class="r"><?= $m($f['handover'], $f['desk']) ?></td><td class="r"><b><?= $m($f['left'], $f['desk']) ?></b></td>
      <td><?= $e($f['filledBy']) ?><br><span class="muted"><?= $f['via'] === 'link' ? '☀️ लिंक' : '🔐 ' . $e($f['byName']) ?> · <?= $e(substr($f['updatedAt'], 11, 5)) ?></span></td>
      <td><span class="cf-chip <?= $e($f['status']) ?>"><?= $e($f['statusNe']) ?></span></td>
      <td><a class="cf-btn" href="?id=<?= (int) $f['id'] ?>&amp;day=<?= $e($day) ?>">खोल्ने · Open</a></td></tr>
  <?php endforeach; ?>
  </tbody></table></div>
  <?php endif; ?>
</div>

<?php if ($actor['office']): ?>
<div class="cf-list no-print" id="links">
  <h2>☀️ बिहानको लिंक (लगइन बिना) · Morning links, no login</h2>
  <p class="muted">हरेक काउन्टरको आफ्नै लिंक: आज / हिजोको फारम भर्ने, ⚡ सिस्टमबाट भर्ने र सेभ गर्ने मात्र - अरू हिसाब देखिँदैन। फोन हरायो वा लिंक अरूले पायो भने "🔄 नयाँ लिंक" थिच्नुहोस्, पुरानो लिंक बन्द हुन्छ।
    · One link per counter: fill today's / yesterday's form, auto-fill and save - nothing else. Lost phone? Press Reset: the old link stops.
    <?= CounterForm::linkOn() ? '' : '<b style="color:#b42318">लिंक बन्द छ (counter_form_link_on = 0) · Links are switched off.</b>' ?><br>
    📲 सजिलो बाटो: काउन्टरको आफ्नै (दर्ता भएको) फोनबाट WhatsApp +<?= $e(Settings::chatWhatsApp()) ?> मा <b>हिसाब</b> पठाउँदा बोटले यही लिंक फर्काउँछ। नम्बर यहाँको काउन्टर फोन, WhatsApp, इन्चार्ज फोन वा काउन्टरमा राखिएको स्टाफको फोन हुनुपर्छ।
    · Easy way: from the counter's own registered phone, send "hisab" to our WhatsApp - the bot replies with this link.</p>
  <div class="scroll"><table><tbody>
  <?php foreach (CounterForm::linkDesks() as $d): $url = CounterForm::linkUrl($d['key']); ?>
    <tr><td><b><?= $e($d['key']) ?></b><br><span class="muted"><?= $e($d['name']) ?> <?= $e($d['mobile']) ?></span></td>
      <td><input readonly value="<?= $e($url) ?>" style="width:100%;min-width:220px;min-height:40px;border:1px solid #c4d2e6;border-radius:10px;padding:0 8px;font-size:13px" data-url aria-label="Link"></td>
      <td style="white-space:nowrap">
        <button type="button" class="cf-btn" data-copy="<?= $e($url) ?>">📋 कपी</button>
        <a class="cf-btn" target="_blank" rel="noopener" href="https://wa.me/<?= $e(preg_replace('/\D/', '', $d['mobile'])) ?>?text=<?= rawurlencode('☀️ S Hari Global - ' . $d['name'] . ' को दैनिक काउन्टर हिसाब फारम (लगइन चाहिँदैन): ' . $url) ?>">💬 WhatsApp</a>
        <?php if ($isChk): ?><button type="button" class="cf-btn" data-reset="<?= $e($d['key']) ?>">🔄 नयाँ लिंक</button><?php endif; ?>
        <a class="cf-btn" target="_blank" rel="noopener" href="/counter-form.php?desk=<?= $e($d['key']) ?>">⬜</a>
      </td></tr>
  <?php endforeach; ?>
  </tbody></table></div>
  <p class="muted">⬜ खाली फारम (सबैका लागि): <a href="/counter-form.php">/counter-form.php</a> · HO: <a href="/counter-form.php?form=ho">/counter-form.php?form=ho</a></p>
</div>
<?php endif; ?>
<?php
$extra = <<<'JS'
document.querySelectorAll('[data-copy]').forEach(function(b){b.addEventListener('click',function(){
  var t=b.getAttribute('data-copy');(navigator.clipboard?navigator.clipboard.writeText(t):Promise.reject()).then(function(){b.textContent='✅ कपी भयो';},function(){var i=b.closest('tr').querySelector('[data-url]');i.select();document.execCommand('copy');b.textContent='✅';});});});
document.querySelectorAll('[data-reset]').forEach(function(b){b.addEventListener('click',function(){
  if(!confirm('पुरानो लिंक बन्द गरेर नयाँ बनाउने? · Stop the old link and make a new one?'))return;
  CF.api(CFC.api,{action:'link_reset',desk:b.getAttribute('data-reset')},{'X-CSRF-Token':CFC.csrf}).then(function(r){
    if(!r||!r.ok){alert((r&&r.error)||'Failed');return;}
    var tr=b.closest('tr');tr.querySelector('[data-url]').value=r.data.url;tr.querySelector('[data-copy]').setAttribute('data-copy',r.data.url);b.textContent='✅ नयाँ लिंक बन्यो';});});});
JS;
echo CounterFormView::pageClose('window.CFC=' . CounterFormView::json($cfg) . ';' . CounterFormView::counterPageJs() . $extra);
