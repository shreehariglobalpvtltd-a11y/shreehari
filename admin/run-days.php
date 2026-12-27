<?php
/**
 * admin/run-days.php - बस क्यालेन्डर · bus calendar (sf1, 27 Dec 2026; the odd / even page of the same day grew into this).
 * Each date has one line per direction: on / off, time, bus. A pattern (every 2 days, two buses that swap) fills many dates.
 * Nothing changes until "Save", and Save shows what will change first. Rules and safety: includes/dayplan.php.
 * Permission: schedules.manage.
 */
declare(strict_types=1);
require __DIR__ . '/_guard.php';
require_once INCLUDE_PATH . '/dayplan.php';
require_once INCLUDE_PATH . '/rundays.php';
$admin = admin_boot('schedules.manage');
$e     = static fn($v): string => Security::e((string) $v);

if (($_SERVER['REQUEST_METHOD'] ?? '') === 'POST' && ($_POST['do'] ?? '') === 'norule') {      // only the rule: the days it closed stay closed
    Security::requireCsrf();
    Logger::audit('bus.run_days', 'settings', RunDays::KEY, RunDays::rule(), ['mode' => 'all'], 'rule cleared by admin #' . (int) $admin['id']);
    Settings::set(RunDays::KEY, json_encode(['mode' => 'all', 'on' => [], 'off' => [], 'closed' => []]), 'json', 'booking', false);
    header('Location: /admin/run-days.php');
    exit;
}
if (($_SERVER['REQUEST_METHOD'] ?? '') === 'POST') {
    header('Content-Type: application/json; charset=utf-8');
    header('Cache-Control: no-store');
    try {
        Security::requireCsrf();
        $in  = json_decode((string) ($_POST['j'] ?? ''), true);
        $out = ($_POST['do'] ?? '') === 'save' ? DayPlan::save($in, (string) ($_POST['token'] ?? ''), (int) $admin['id']) : DayPlan::check($in);
        echo json_encode(['ok' => true] + $out, JSON_UNESCAPED_UNICODE);
    } catch (Throwable $x) {
        $plain = $x instanceof RuntimeException && !($x instanceof PDOException);
        if (!$plain) { Logger::error('bus calendar failed', ['e' => $x->getMessage()]); }
        echo json_encode(['ok' => false, 'error' => $plain ? $x->getMessage() : 'सेभ भएन, फेरि थिच्नुहोस् · Not saved, try again.'], JSON_UNESCAPED_UNICODE);
    }
    exit;
}
$rule  = RunDays::rule();
$until = (string) Database::scalar("SELECT MAX(s.travel_date) FROM audit_logs a JOIN schedules s ON s.id = CAST(a.entity_id AS UNSIGNED) WHERE a.action = 'trip.day_plan' AND s.travel_date >= :t", ['t' => todayISO()], '');
$data = ['today' => todayISO(), 'routes' => DayPlan::routes(), 'buses' => DayPlan::buses(), 'grid' => DayPlan::grid(todayISO(), DayPlan::DAYS)];
admin_header('बस क्यालेन्डर · Bus calendar', 'run-days');
?>
<style>
.bc{max-width:1180px;margin:0 auto}.bc .c{background:var(--card,#fff);border:1px solid var(--line,#dfe5ef);border-radius:16px;padding:14px 16px;margin:0 0 14px}.bc h3{margin:0 0 8px;font-size:16px}
.bc button,.bc input,.bc select{font:inherit;min-height:44px;border-radius:11px;border:1.5px solid var(--line,#ccd5e3);background:var(--card,#fff);color:inherit;padding:0 12px}.bc button{font-weight:700;cursor:pointer}.bc .p{background:#0A2A5E;color:#fff;border-color:#0A2A5E}.bc .o{background:#DD5F06;color:#fff;border-color:#DD5F06}
.bc .f{display:flex;gap:10px;flex-wrap:wrap;align-items:end}.bc .f label{display:grid;gap:3px;font-size:12.5px;font-weight:700}.bc .f label.i{display:flex;gap:7px;align-items:center;min-height:44px;font-size:14px}.bc .f label.i input{min-height:0;width:20px;height:20px}
.mn{display:grid;grid-template-columns:repeat(7,minmax(0,1fr));gap:5px}.mn small{text-align:center;font-weight:700;font-size:12px;color:var(--mut,#5c6b80)}
.dy{border:1px solid var(--line,#dfe5ef);border-radius:11px;padding:4px;min-height:92px;min-width:0}.dy.t{border-color:#DD5F06;border-width:2px}.dy>b{display:block;font-size:14px;padding:0 3px 2px}
.bc .dy button{display:block;width:100%;min-height:34px;padding:2px 5px;margin:0 0 3px;font-size:12px;line-height:1.15;border-radius:8px;text-align:left;overflow:hidden;white-space:nowrap;text-overflow:ellipsis;background:#e9edf3;color:#5c6b80;border-color:transparent}
.bc .dy .on{background:#0F7A3D;color:#fff}.bc .dy .on.b{background:#0a5fb4}.bc .dy .ch{box-shadow:0 0 0 3px #F59E0B}.dy i{font-style:normal;font-weight:800;float:right}.dy em{font-style:normal}
.go{position:sticky;bottom:8px;display:flex;gap:10px;z-index:3}.go button{flex:1;min-height:56px;font-size:17px;box-shadow:0 8px 24px #0A2A5E33}
.ms{border-radius:12px;padding:12px 14px;margin:0 0 12px;font-weight:700}.ms.ok{background:#DDF3E4;color:#0B7A3B}.ms.bad{background:#FBE3E1;color:#B3261E}.ms a{color:inherit}
.bc dialog{border:0;border-radius:18px;padding:18px;width:min(560px,94vw);max-height:88vh;overflow:auto;background:var(--card,#fff);color:inherit}.bc dialog::backdrop{background:#0008}.bc table{width:100%;border-collapse:collapse;font-size:14px}.bc td{padding:7px 5px;border-bottom:1px solid var(--line,#dfe5ef);vertical-align:top}.bc .er{color:#B3261E;font-weight:700}.bc .wn{color:#8a5200;font-weight:700}
@media(max-width:640px){.dy em{display:none}.mn{gap:3px}.dy{padding:2px;min-height:84px}.bc .dy button{font-size:10.5px;padding:2px 3px}.bc .c{padding:12px 9px}}
</style>
<div class="bc"><div id="ms" role="status"></div>
<?php if ($rule['mode'] !== 'all' || $rule['on'] !== [] || $rule['off'] !== []): ?><div class="ms bad">पुरानो नियम अझै चालु छ: <?= $e(RunDays::MODES[$rule['mode']]) ?> — क्यालेन्डरमा नदेखिएका पछिका मिति यसैले चल्छन्। <form method="post" style="display:inline"><?= Security::csrfField() ?><button name="do" value="norule">पुरानो नियम हटाउने</button></form></div><?php endif; ?>
<?php if ($until !== ''): ?><div class="ms <?= $until < addDaysISO(todayISO(), 14) ? 'bad' : 'ok' ?>">क्यालेन्डर भरेको अन्तिम मिति: <?= $e(formatDate($until)) ?>। त्यसपछिका मिति <b>हरेक दिन खुला</b> हुन्छन् — सकिनुअघि फेरि भर्नुहोस्।</div><?php endif; ?>
<div class="c"><h3>दोहोर्‍याउने · Repeat</h3><div class="f">
  <label>देखि<input type="date" id="a"></label><label>सम्म<input type="date" id="z"></label>
  <label>कति दिनमा<select id="n"><option value="1">हरेक दिन</option><option value="2" selected>२ दिनमा एक पटक</option><option value="3">३ दिनमा</option><option value="4">४ दिनमा</option><option value="odd">बिजोड मिति</option><option value="even">जोड मिति</option></select></label>
  <label>भारत → नेपाल समय<input type="time" id="t1"></label><label>नेपाल → भारत समय<input type="time" id="t2"></label>
  <label>गाडी १<select id="b1"></select></label><label>गाडी २<select id="b2"></select></label>
  <label class="i"><input type="checkbox" id="gap" checked> बीचका मितिमा बस बन्द</label><button type="button" class="p" id="fill">क्यालेन्डरमा भर्ने</button></div>
  <p class="muted" style="margin:8px 0 0">उदाहरण: १ गते दुवैतिरबाट बस छुट्छ, ३ गते तिनै दुई गाडी साटिएर फर्किन्छन्। गाडी नम्बर पछि हाल्न मिल्छ। हरियो = नेपाल जाने, निलो = भारत जाने। भरेपछि पनि सेभ नथिचेसम्म केही फेरिँदैन।</p></div>
<div id="cal"></div>
<div class="go" id="go" hidden><button type="button" id="undo">फर्काउने</button><button type="button" class="o" id="look"></button></div>
<dialog id="dl"></dialog></div>
<script<?= function_exists('csp_nonce_attr') ? csp_nonce_attr() : '' ?>>
(function () {
  var D = <?= json_encode($data, JSON_UNESCAPED_UNICODE | JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS) ?>, C = {}, F = <?= json_encode(Security::csrfToken()) ?>, FN = <?= json_encode(CSRF_TOKEN_NAME) ?>, R = {}, B = {}, $ = function (i) { return document.getElementById(i); };
  var esc = function (s) { return String(s).replace(/[&<>"']/g, function (c) { return '&#' + c.charCodeAt(0) + ';'; }); }, W = ['आइत', 'सोम', 'मंगल', 'बुध', 'बिही', 'शुक्र', 'शनि'];
  D.routes.forEach(function (r) { R[r.id] = r; }); D.buses.forEach(function (b) { B[b.id] = b; }); var days = Object.keys(D.grid), first = {}; D.routes.forEach(function (r) { first[r.dir] = first[r.dir] || r; });
  var was = function (d, r) { return D.grid[d][r]; }, now = function (d, r) { return C[d + '|' + r] || was(d, r); };
  function put(d, r, on, time, bus) { var w = was(d, r), n = { on: on, time: time === R[r].time ? '' : time, bus: bus }; if (n.on === w.on && n.time === w.time && n.bus === w.bus) delete C[d + '|' + r]; else C[d + '|' + r] = n; }
  var nm = function (d) { return +d.slice(8) + '/' + +d.slice(5, 7); }, bus = function (i) { return i && B[i] ? B[i].name.split(' · ')[0] : ''; };
  function draw() {
    var h = '', m = ''; days.forEach(function (d) { var t = new Date(d + 'T12:00');
      if (d.slice(0, 7) !== m) { if (m) h += '</div></div>'; m = d.slice(0, 7); h += '<div class="c"><h3>' + t.toLocaleDateString('en-GB', { month: 'long', year: 'numeric' }) + '</h3><div class="mn">' + W.map(function (x) { return '<small>' + x + '</small>'; }).join('') + new Array(t.getDay() + 1).join('<span></span>'); }
      h += '<div class="dy' + (d === D.today ? ' t' : '') + '"><b>' + +d.slice(8) + '</b>' + D.routes.map(function (r) { var x = now(d, r.id), w = was(d, r.id); return '<button type="button" data-d="' + d + '" data-r="' + r.id + '" class="' + (x.on ? 'on ' : '') + (r.dir === 'toIndia' ? 'b ' : '') + (C[d + '|' + r.id] ? 'ch' : '') + '"' + (w.lock ? ' disabled' : '') + ' aria-label="' + esc(d + ' ' + r.from + ' ' + (x.on ? 'on' : 'off')) + '">' + (w.sold ? '<i>' + w.sold + '</i>' : '') + '<em>' + (r.dir === 'toNepal' ? '🇳🇵' : '🇮🇳') + ' </em>' + (x.on ? (x.time || r.time) + (bus(x.bus) ? '<br>' + esc(bus(x.bus)) : '') : 'बन्द') + '</button>'; }).join('') + '</div>'; });
    $('cal').innerHTML = h + '</div></div>'; var n = Object.keys(C).length; $('go').hidden = !n; $('look').textContent = n + ' वटा फेरिएको हेर्ने र सेभ गर्ने';
  }
  var opts = function (coach, keep) { return '<option value="0">नम्बर पछि राख्ने</option>' + D.buses.filter(function (b) { return !coach || b.coach === coach; }).map(function (b) { return '<option value="' + b.id + '"' + (b.id === keep ? ' selected' : '') + '>' + esc(b.name) + '</option>'; }).join(''); };
  function msg(t, k) { $('ms').innerHTML = t ? '<div class="ms ' + k + '">' + t + '</div>' : ''; if (t) $('ms').scrollIntoView({ block: 'center' }); }
  $('cal').onclick = function (e) { var b = e.target.closest('button'); if (!b) return; var d = b.dataset.d, r = +b.dataset.r, x = now(d, r), w = was(d, r), q = $('dl');
    q.innerHTML = '<h3>' + nm(d) + ' · ' + esc(R[r].from + ' → ' + R[r].to) + '</h3><div class="f"><label class="i"><input type="checkbox" id="x1"' + (x.on ? ' checked' : '') + '> बस चल्छ</label><label>समय<input type="time" id="x2" value="' + (x.time || R[r].time) + '"' + (w.sold ? ' disabled' : '') + '></label><label>गाडी<select id="x3"' + (w.sold ? ' disabled' : '') + '>' + opts(R[r].coach, x.bus) + '</select></label></div>' + (w.sold ? '<p class="wn">' + w.sold + ' सिट बिकिसक्यो। गाडी फेर्न: <a href="/admin/trip-dashboard.php?sid=' + w.sid + '">यात्राको पाना</a>। समय फेर्न: <a href="/admin/schedule.php?date=' + d + '">Schedule पाना</a> (यात्रुलाई खबर जाँदैन, फोन गर्नुहोस्)।</p>' : '') + '<div class="f" style="margin-top:14px"><button type="button" data-k="0">रद्द</button><button type="button" class="p" data-k="1">ठीक छ</button></div>';
    q.onclick = function (v) { var k = v.target.dataset && v.target.dataset.k; if (k === undefined) return; if (k === '1') { put(d, r, $('x1').checked, w.sold ? w.time : $('x2').value, w.sold ? w.bus : +$('x3').value); draw(); } q.close(); }; q.showModal(); };
  $('fill').onclick = function () { var a = $('a').value, z = $('z').value, n = $('n').value, i = 0, k = 0, skip = 0, bs = [+$('b1').value, +$('b2').value]; if (!a || !z || a > z) return msg('मिति मिलाउनुहोस्।', 'bad'); msg('');
    days.forEach(function (d) { if (d < a || d > z) return; var on = n === 'odd' ? +d.slice(8) % 2 === 1 : n === 'even' ? +d.slice(8) % 2 === 0 : i % +n === 0; i++; if (!on && !$('gap').checked) return;
      if (!on) return D.routes.forEach(function (r) { var w = was(d, r.id); if (w.lock) return; if (w.sold) { if (w.on) skip++; return; } put(d, r.id, false, w.time, w.bus); });
      ['toNepal', 'toIndia'].forEach(function (dir, j) { var r = first[dir]; if (!r) return; var w = was(d, r.id); if (w.lock) return; if (w.sold) { if (!w.on) skip++; return; } var b = bs[(k + j) % 2]; put(d, r.id, true, $(j ? 't2' : 't1').value || r.time, b >= 0 ? b : w.bus); });
      k++; }); draw(); if (skip) msg(skip + ' वटा मितिमा टिकट बिकिसकेकाले नछोई राखियो — चाहिए एक-एक गरेर थिच्नुहोस्।', 'bad'); };
  function send(o) { var f = new FormData(); f.append(FN, F); Object.keys(o).forEach(function (k) { f.append(k, o[k]); }); return fetch(location.pathname, { method: 'POST', body: f, credentials: 'same-origin' }).then(function (r) { return r.json(); }); }
  var list = function () { return JSON.stringify(Object.keys(C).map(function (k) { var p = k.split('|'), x = C[k]; return { d: p[0], r: +p[1], on: x.on, time: x.time, bus: x.bus }; })); };
  $('look').onclick = function () { var j = list(); $('look').disabled = true; send({ 'do': 'check', j: j }).then(function (x) { $('look').disabled = false; if (!x.ok) return msg(esc(x.error), 'bad'); var q = $('dl'), T = function (s, r) { return s.on ? '✅ ' + (s.time || r.base) + (bus(s.bus) ? ' · ' + esc(bus(s.bus)) : '') : '⛔ बन्द'; };
      q.innerHTML = '<h3>यति फेरिन्छ (' + x.rows.length + ')</h3><table>' + x.rows.map(function (r) { return '<tr><td><b>' + nm(r.d) + '</b></td><td>' + (r.dir === 'toNepal' ? '🇳🇵' : '🇮🇳') + ' ' + T(r.was, r) + ' → <b>' + T(r['new'], r) + '</b>' + (r.why ? '<div class="er">' + esc(r.why) + '</div>' : '') + (r.warn ? '<div class="wn">⚠️ ' + esc(r.warn) + '</div>' : '') + '</td></tr>'; }).join('') + '</table><div class="f" style="margin-top:14px"><button type="button" data-k="0">पछाडि</button>' + (x.bad || !x.rows.length ? '' : '<button type="button" class="o" data-k="1">सेभ गर्ने</button>') + '</div>';
      q.onclick = function (v) { var k = v.target.dataset && v.target.dataset.k; if (k === undefined) return; if (k !== '1') return q.close(); v.target.disabled = true; send({ 'do': 'save', j: j, token: x.token }).then(function (y) { q.close(); if (!y.ok) return msg(esc(y.error), 'bad'); Object.keys(C).forEach(function (c) { var p = c.split('|'); Object.assign(D.grid[p[0]][p[1]], C[c]); }); C = {}; draw(); msg('✅ सेभ भयो — ' + y.saved + ' वटा' + (y.off.length ? '<br>⚠️ बन्द गरेको मितिमा यात्रु छन्, टिकट रद्द भएको छैन: ' + y.off.map(function (o) { return '<a href="/admin/trip-dashboard.php?sid=' + o.sid + '">' + nm(o.d) + ' (' + o.sold + ' सिट)</a>'; }).join(', ') : ''), 'ok'); }); };
      q.showModal(); }, function () { $('look').disabled = false; msg('नेट छैन, फेरि थिच्नुहोस्।', 'bad'); }); };
  $('undo').onclick = function () { C = {}; draw(); msg(''); };
  window.addEventListener('beforeunload', function (e) { if (Object.keys(C).length) e.preventDefault(); });
  $('b1').innerHTML = $('b2').innerHTML = '<option value="-1">जस्ताको तस्तै</option>' + opts(D.routes[0] ? D.routes[0].coach : ''); if (first.toNepal) $('t1').value = first.toNepal.time; if (first.toIndia) $('t2').value = first.toIndia.time; $('a').min = $('z').min = $('a').value = D.today; $('a').max = $('z').max = days[days.length - 1]; $('z').value = days[30]; draw();
})();
</script>
<?php admin_footer();
