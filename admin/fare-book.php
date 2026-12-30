<?php
/** admin/fare-book.php - भाडा घटाउने, बढाउने · fares, with a look before Save and a history (fb1, 30 Dec 2026). Rules: includes/farebook.php. */
declare(strict_types=1);
require __DIR__ . '/_guard.php';
require_once INCLUDE_PATH . '/farebook.php';
$admin = admin_boot('routes.edit');
if (!Auth::isSuperadmin() && !(Auth::can('settings.manage') && Auth::can('schedules.manage'))) { http_response_code(403); exit('यो पाना एडमिनको हो · Admin only.'); }
$e = static fn($v): string => Security::e((string) $v);

if (($_SERVER['REQUEST_METHOD'] ?? '') === 'POST') {
    header('Content-Type: application/json; charset=utf-8');
    header('Cache-Control: no-store');
    try {
        Security::requireCsrf();
        $in = json_decode((string) ($_POST['j'] ?? ''), true);
        echo json_encode(['ok' => true] + (($_POST['do'] ?? '') === 'save' ? ['saved' => FareBook::save($in, (string) ($_POST['token'] ?? ''), (int) $admin['id'])] : FareBook::check($in)), JSON_UNESCAPED_UNICODE);
    } catch (Throwable $x) {
        $plain = $x instanceof RuntimeException && !($x instanceof PDOException);
        if (!$plain) { Logger::error('fare book failed', ['e' => $x->getMessage()]); }
        echo json_encode(['ok' => false, 'error' => $plain ? $x->getMessage() : 'सेभ भएन, फेरि थिच्नुहोस् · Not saved, try again.'], JSON_UNESCAPED_UNICODE);
    }
    exit;
}
$now  = FareBook::now();
$hist = FareBook::history();
$rs   = static fn(?float $v): string => $v === null ? 'सामान्य' : '₹' . number_format($v);
admin_header('भाडा · Fares', 'fare-book');
$box  = static fn(string $k, string $id, ?float $v, string $ph = ''): string => '<input inputmode="numeric" maxlength="7" autocomplete="off" data-k="' . $k . '" data-id="' . $id . '" data-was="' . ($v === null ? '' : (string) (0 + $v)) . '" value="' . ($v === null ? '' : (string) (0 + $v)) . '" placeholder="' . $ph . '">';
?>
<style>
.fb{max-width:900px;margin:0 auto}.fb .c{background:var(--card,#fff);border:1px solid var(--line,#dfe5ef);border-radius:16px;padding:14px 16px;margin:0 0 14px}.fb h3{margin:0 0 8px;font-size:17px}
.fb button,.fb input,.fb select{font:inherit;min-height:46px;border-radius:11px;border:1.5px solid var(--line,#ccd5e3);background:var(--card,#fff);color:inherit;padding:0 12px;box-sizing:border-box}.fb button{font-weight:700;cursor:pointer}.fb .p{background:#C24A00;border-color:#C24A00;color:#fff}
.fb .r{display:flex;gap:10px;align-items:center;justify-content:space-between;padding:6px 0;border-bottom:1px solid var(--line,#e6ebf3)}.fb .r input{width:120px;text-align:right;font-weight:800;font-size:17px}.fb .r input.ch{border-color:#C24A00;box-shadow:0 0 0 2px #C24A0033}
.fb .q{display:flex;gap:8px;flex-wrap:wrap;margin:10px 0 0}.fb .f{display:flex;gap:10px;flex-wrap:wrap;align-items:end}.fb .f label{display:grid;gap:3px;font-size:13px;font-weight:700}.fb .ms{border-radius:12px;padding:12px 14px;margin:0 0 12px;font-weight:700}.fb .ok{background:#DDF3E4;color:#0B6B34}.fb .bad{background:#FBE3E1;color:#9E1C14}
.fb dialog{border:0;border-radius:18px;padding:18px;width:min(560px,94vw);max-height:88vh;overflow:auto;background:var(--card,#fff);color:inherit}.fb dialog::backdrop{background:#0008}.fb table{width:100%;border-collapse:collapse}.fb td{padding:8px 4px;border-bottom:1px solid var(--line,#e6ebf3);vertical-align:top}.fb td:last-child{text-align:right;white-space:nowrap;font-weight:800}.fb .hi{color:#9E1C14}.fb small{color:var(--mut,#56657c)}
.go{position:sticky;bottom:8px;z-index:3}.go button{width:100%;min-height:56px;font-size:17px;box-shadow:0 8px 24px #0A2A5E33}
</style>
<div class="fb"><div id="ms" role="status"></div>
<p>बिकिसकेको टिकटको भाडा फेरिँदैन। सेभ गर्नुअघि के फेरिन्छ देखाइन्छ।</p>
<?php foreach (['toNepal' => ['🇳🇵 भारत → नेपाल', 'चढ्ने ठाउँ'], 'toIndia' => ['🇮🇳 नेपाल → भारत', 'ओर्लने ठाउँ']] as $d => [$t, $w]): ?>
<div class="c" data-dir="<?= $d ?>"><h3><?= $t ?></h3>
<div class="r"><b>सामान्य भाडा<br><small>आफ्नो भाडा नभएका सबै ठाउँ</small></b><?= $box('dir', $d, $now['dir'][$d]) ?></div>
<?php if ($d === 'toIndia'): ?><p><small>काउन्टरको app ले यो दिशामा सामान्य भाडा लिन्छ। ओर्लने ठाउँको भाडा website मा लाग्छ।</small></p><?php endif; ?><?php foreach ($now['stops'][$d] as $s): ?><div class="r"><span><?= $e($s['name']) ?> <small><?= $w ?></small></span><?= $box('stops', (string) $s['id'], $s['fare'], (string) (0 + $now['dir'][$d])) ?></div><?php endforeach; ?>
<div class="q"><?php foreach ([-200, -100, 100, 200] as $n): ?><button type="button" data-add="<?= $n ?>">सबै <?= $n > 0 ? '+' : '−' ?>₹<?= abs($n) ?></button><?php endforeach; ?></div></div>
<?php endforeach; ?>
<div class="c"><h3>🔒 पूरा क्याबिन</h3><div class="r"><span>एक जनाको</span><?= $box('cabin', 'single', $now['cabin']['single']) ?></div><div class="r"><span>दुई जनाको</span><?= $box('cabin', 'double', $now['cabin']['double']) ?></div></div>
<div class="go" id="go" hidden><button type="button" class="p" id="look"></button></div>
<div class="c"><h3>📅 मितिअनुसार भाडा</h3><p><small>चाडबाड वा खाली बसका लागि। ती मितिमा सबै ठाउँबाट एउटै भाडा लाग्छ। खाली छोडे सामान्य भाडामा फर्किन्छ। पूरा क्याबिनको भाडा फेरिँदैन।</small></p><div class="f">
<label>कता<select id="dd"><option value="">दुवैतिर</option><option value="toNepal">भारत → नेपाल</option><option value="toIndia">नेपाल → भारत</option></select></label>
<label>देखि<input type="date" id="da" min="<?= todayISO() ?>"></label><label>सम्म<input type="date" id="dz" min="<?= todayISO() ?>"></label><label>एक सिटको भाडा<input id="df" inputmode="numeric" maxlength="7" style="width:130px" placeholder="सामान्य"></label><button type="button" class="p" id="dl2">हेर्ने</button></div></div>
<div class="c"><h3>🕘 पहिले के फेरियो</h3><?php if ($hist === []): ?><p>अहिलेसम्म केही छैन।</p><?php endif; ?>
<?php foreach ($hist as $h): ?><details><summary style="min-height:44px;display:flex;align-items:center;gap:8px;cursor:pointer"><b><?= $e(formatDate(substr($h['at'], 0, 10))) ?> <?= $e(substr($h['at'], 11, 5)) ?></b> <?= $e($h['who']) ?> · <?= count($h['lines']) ?> वटा</summary><table><?php foreach ($h['lines'] as $l): ?><tr><td><?= $e($l['name']) ?></td><td><?= $e($rs($l['was'])) ?> → <?= $e($rs($l['new'])) ?></td></tr><?php endforeach; ?></table></details><?php endforeach; ?></div>
<dialog id="dg"></dialog></div>
<script<?= function_exists('csp_nonce_attr') ? csp_nonce_attr() : '' ?>>
(function () {
  var $ = function (i) { return document.getElementById(i); }, F = <?= json_encode(Security::csrfToken()) ?>, FN = <?= json_encode(CSRF_TOKEN_NAME) ?>, dirty = false;
  var esc = function (s) { return String(s).replace(/[&<>"']/g, function (c) { return '&#' + c.charCodeAt(0) + ';'; }); }, rs = function (v) { return v === null ? 'सामान्य' : '₹' + Number(v).toLocaleString('en-IN'); }, all = [].slice.call(document.querySelectorAll('.fb input[data-k]'));
  function msg(t, k) { $('ms').innerHTML = t ? '<div class="ms ' + k + '">' + esc(t) + '</div>' : ''; if (t) $('ms').scrollIntoView({ block: 'center' }); }
  function send(o) { var f = new FormData(); f.append(FN, F); Object.keys(o).forEach(function (k) { f.append(k, o[k]); }); return fetch(location.pathname, { method: 'POST', body: f, credentials: 'same-origin' }).then(function (r) { return r.json(); }); }
  function mark() { var n = 0; all.forEach(function (i) { var c = i.value.trim() !== i.dataset.was; i.classList.toggle('ch', c); n += c ? 1 : 0; }); dirty = n > 0; $('go').hidden = !n; $('look').textContent = n + ' वटा फेरिएको हेर्ने'; }
  function look(b, o) {
    var j = JSON.stringify(o); b.disabled = true; msg('');
    send({ 'do': 'check', j: j }).then(function (x) {
      b.disabled = false; if (!x.ok) return msg(x.error, 'bad'); var q = $('dg');
      if (!x.rows.length) return msg('फेर्नुपर्ने केही छैन।' + (x.skip ? ' ' + x.skip + ' मितिमा बस खुलेको छैन।' : ''), 'bad');
      q.innerHTML = '<h3>यति फेरिन्छ (' + x.rows.length + ')</h3>' + (x.skip ? '<p class="hi">' + x.skip + ' मितिमा बस अझै खुलेको छैन, ती फेरिँदैनन्।</p>' : '') + '<table>' + x.rows.map(function (r) { return '<tr><td>' + esc(r.name) + (r.sold ? '<br><small>' + r.sold + ' सिट बिकिसक्यो, तिनको भाडा उही रहन्छ</small>' : '') + (r.big ? '<br><b class="hi">⚠️ धेरै फरक छ, अंक जाँच्नुहोस्</b>' : '') + '</td><td>' + rs(r.was) + ' → ' + rs(r['new']) + '</td></tr>'; }).join('') + '</table><div class="q"><button type="button" data-n>फर्कने</button><button type="button" class="p" data-y style="flex:1">✅ सेभ गर्ने</button></div>';
      q.querySelector('[data-n]').onclick = function () { q.close(); };
      q.querySelector('[data-y]').onclick = function () { this.disabled = true; send({ 'do': 'save', j: j, token: x.token }).then(function (y) { q.close(); if (!y.ok) return msg(y.error, 'bad'); dirty = false; location.href = location.pathname + '?ok=' + y.saved; }, function () { q.close(); msg('नेट छैन। पाना फेरि खोलेर सेभ भयो कि हेर्नुहोस्।', 'bad'); }); };
      q.showModal();
    }, function () { b.disabled = false; msg('नेट छैन, फेरि थिच्नुहोस्।', 'bad'); });
  }
  all.forEach(function (i) { i.oninput = mark; });
  document.querySelectorAll('[data-add]').forEach(function (b) { b.onclick = function () { b.closest('[data-dir]').querySelectorAll('input[data-k]').forEach(function (i) { if (i.value.trim() !== '') i.value = Math.max(0, +i.value.replace(/[^0-9.]/g, '') + +b.dataset.add); }); mark(); }; });
  $('look').onclick = function () { var o = { dir: {}, stops: {}, cabin: {} }; all.forEach(function (i) { if (i.value.trim() !== i.dataset.was) o[i.dataset.k][i.dataset.id] = i.value.trim(); }); look(this, o); };
  $('dl2').onclick = function () { look(this, { days: { dir: $('dd').value, from: $('da').value, to: $('dz').value || $('da').value, fare: $('df').value.trim() } }); };
  window.addEventListener('beforeunload', function (e) { if (dirty) e.preventDefault(); });
  mark(); var m = /[?&]ok=(\d+)/.exec(location.search); if (m) { msg('✅ ' + m[1] + ' वटा भाडा सेभ भयो', 'ok'); history.replaceState(null, '', location.pathname); }
})();
</script>
<?php admin_footer();
