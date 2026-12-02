<?php
/**
 * admin/counter-ho-report.php — "HEAD OFFICE – DAILY COLLECTION REPORT / हेड अफिस – दैनिक संकलन विवरण"
 * (cc1, owner 1 Dec 2026; includes/counterform.php, includes/counterformview.php).
 *
 *   ?day=YYYY-MM-DD [&bus=JAE-01]
 *
 * The owner's A4 sheet: the counter rows come from every counter's saved form of the day (+ bus); the
 * office may correct a cell, add the location-wise pax and the HO / en-route extra expenses, then
 * 💾 save (prepared) -> 🔍 check -> 🔒 approve (BranchCash::mayCheck, never the preparer; approve
 * also locks the day's counter forms) and print / PDF. Read: BranchCash::mayViewBoard (never a
 * counter / agent).
 */
declare(strict_types=1);
require __DIR__ . '/_guard.php';
$admin = admin_boot();
require_once INCLUDE_PATH . '/counterformview.php';
if (!BranchCash::mayViewBoard($admin)) {
    admin_boot('reports.view');
    http_response_code(403);
    exit('Not for your role.');
}
$e = static fn($v): string => Security::e((string) $v);
if (!CounterForm::ready()) {
    echo CounterFormView::pageOpen('HO report') . '<div class="cf-msg err">Not set up yet: database/upgrade-2026-12-01-cc1-counter-forms.sql</div>' . CounterFormView::pageClose();
    exit;
}
$day = Security::isValidDate((string) ($_GET['day'] ?? '')) && (string) $_GET['day'] <= todayISO() ? (string) $_GET['day'] : todayISO();
$bus = strtoupper(trim((string) ($_GET['bus'] ?? '')));
$bus = CounterForm::busByCode($bus) !== null ? $bus : '';
$st  = CounterForm::hoState($day, $bus);
$isChk = BranchCash::mayCheck($admin);
$me = (int) $admin['id'];
$cfg = ['api' => '/api/counter-form.php', 'csrf' => Security::csrfToken(), 'day' => $day, 'bus' => $bus, 'state' => $st,
    'mayCheck' => $isChk, 'me' => $me, 'super' => (string) ($admin['role'] ?? '') === 'superadmin'];

echo CounterFormView::pageOpen('HO दैनिक संकलन विवरण · ' . $day);
?>
<div class="cf-nav no-print">
  <a href="/admin/">← प्यानल · Panel</a>
  <h1>🏢 हेड अफिस दैनिक संकलन विवरण · HO daily collection report</h1>
  <a href="/admin/counter-form.php?day=<?= $e($day) ?>">🧾 काउन्टर फारमहरू · Counter forms →</a>
</div>
<form class="cf-bar no-print" method="get">
  <input type="date" name="day" value="<?= $e($day) ?>" max="<?= $e(todayISO()) ?>" aria-label="Day">
  <select name="bus" aria-label="Bus"><option value="">सबै बस · All buses</option>
    <?php foreach (CounterForm::buses() as $b): ?><option value="<?= $e($b['code']) ?>"<?= $b['code'] === $bus ? ' selected' : '' ?>><?= $e($b['code'] . ' · ' . $b['name']) ?></option><?php endforeach; ?>
  </select>
  <button class="cf-btn" type="submit">खोल्ने · Open</button>
  <span class="cf-chip <?= $e($st['status']) ?>" id="cf-status"><?= $e($st['statusNe'] . ' · ' . $st['statusEn']) ?></span>
</form>
<div class="cf-bar no-print">
  <button type="button" class="cf-btn or" id="ho-refill">🔄 काउन्टर फारमबाट भर्ने · Fill from counter forms</button>
  <button type="button" class="cf-btn pri" id="ho-save">💾 सेभ (तयार) · Save</button>
  <?php if ($isChk): ?>
  <button type="button" class="cf-btn" id="ho-check">🔍 जाँचियो · Checked</button>
  <button type="button" class="cf-btn gr" id="ho-approve">🔒 स्वीकृत · Approve</button>
  <?php endif; ?>
  <button type="button" class="cf-btn gr" id="ho-pdf">⬇ PDF डाउनलोड</button>
  <button type="button" class="cf-btn" onclick="window.print()">🖨️ प्रिन्ट · Print</button>
  <a class="cf-btn" href="/counter-form.php?form=ho" target="_blank" rel="noopener">⬜ खाली प्रिन्ट · Blank</a>
  <a class="cf-btn" href="/counter-form.php?demo=1&amp;form=ho" target="_blank" rel="noopener">👀 नमूना · Demo</a>
</div>
<div class="cf-msg info no-print" id="ho-info">
  <?= (int) $st['fresh']['forms'] ?> काउन्टर फारम भेटियो · counter forms found for <?= $e($day) ?> <?= $e(CounterForm::bs($day)) ?><?= $bus !== '' ? ' · ' . $e($bus) : '' ?>.
  <?php if ($st['preparerName'] !== ''): ?> · तयार: <?= $e($st['preparerName']) ?><?php endif; ?>
  <?php if ($st['checkerName'] !== ''): ?> · जाँच: <?= $e($st['checkerName']) ?><?php endif; ?>
  <?php if ($st['approverName'] !== ''): ?> · स्वीकृत: <?= $e($st['approverName']) ?><?php endif; ?>
  <?php if ($st['formsChanged']): ?><br>⚠️ सेभ गरेपछि काउन्टर फारम बदलिए - "🔄 काउन्टर फारमबाट भर्ने" थिचेर मिलाउनुहोस् · Counter forms changed after this report was saved.<?php endif; ?>
</div>
<div class="cf-msg" id="cf-msg"></div>
<?= CounterFormView::hoSheet($st['data']) ?>
<?php
$js = <<<'JS'
(function(){
  var C=window.CFC,M=document.getElementById('cf-msg'),st=C.state;
  var form=new CF.Form(document.querySelector('.cf-sheet[data-form="ho"]'),st.data,{onDate:function(v){ if(v&&v!==C.day){ location.href='?day='+encodeURIComponent(v)+(C.bus?'&bus='+encodeURIComponent(C.bus):''); } }});
  var H={'X-CSRF-Token':C.csrf};
  function ro(){ var a=st.status==='approved';['ho-save','ho-refill','ho-check','ho-approve'].forEach(function(id){var b=document.getElementById(id);if(b)b.disabled=a;});
    var c=document.getElementById('ho-check');if(c&&st.status==='checked')c.disabled=true; }
  function chip(){ var el=document.getElementById('cf-status');el.textContent=st.statusNe+' · '+st.statusEn;el.className='cf-chip '+st.status;ro(); }
  ro();
  function post(body,ok){ CF.msg(M,'⏳ …','info'); body.day=C.day;body.bus=C.bus;body.version=st.version||null;
    CF.api(C.api,body,H).then(function(r){ if(!r||!r.ok){CF.msg(M,'❌ '+((r&&r.error)||'मिलेन · Failed'),'err');return;} st=r.data;form.load(st.data);chip();CF.msg(M,ok,'ok'); })
      .catch(function(){CF.msg(M,'📶 नेट छैन · No connection.','err');}); }
  document.getElementById('ho-refill').addEventListener('click',function(){
    var f=JSON.parse(JSON.stringify(st.fresh)),cur=form.data();
    f.extra=cur.extra;f.sign=cur.sign;f.given=cur.given;f.received=cur.received;
    ['bus_no','route','driver'].forEach(function(k){ if(cur[k]) f[k]=cur[k]; });
    form.load(f);CF.msg(M,'✅ काउन्टर फारमबाट भरियो - जाँचेर 💾 सेभ गर्नुहोस् · Filled from the counter forms - check, then Save.','ok'); });
  document.getElementById('ho-save').addEventListener('click',function(){ if(!form.valid()){CF.msg(M,'❌ रातो बक्सको अंक मिलेन · A number looks wrong.','err');return;}
    post({action:'ho_save',data:form.data()},'✅ सेभ भयो (तयार) · Saved as prepared.'); });
  var pd=document.getElementById('ho-pdf');pd.addEventListener('click',function(){ if(!form.valid()){CF.msg(M,'❌ रातो बक्सको अंक मिलेन · A number looks wrong.','err');return;} CF.pdf('ho',form.data(),pd,M); });
  var c=document.getElementById('ho-check');if(c)c.addEventListener('click',function(){ post({action:'ho_check'},'✅ जाँचियो · Marked checked.'); });
  var a=document.getElementById('ho-approve');if(a)a.addEventListener('click',function(){ if(!confirm('स्वीकृत गरेपछि यो दिनका काउन्टर फारम पनि लक हुन्छन्। अगाडि बढ्ने? · Approving also locks the day\'s counter forms. Go on?'))return;
    post({action:'ho_approve'},'🔒 स्वीकृत भयो · Approved.'); });
})();
JS;
echo CounterFormView::pageClose('window.CFC=' . CounterFormView::json($cfg) . ';' . $js);
