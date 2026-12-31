<?php
/**
 * admin/_board-list.php - "✅ चढाउने सूची · Boarding list" (tix2, 25 Dec 2026): admin/manifest.php?view=board&sid=N.
 *
 * The bus is standing at a pickup: every passenger by pickup, one big "✓ चढे", "all here are on board", a call
 * button and undo. A tap is a LIST MARK (CrewBoard::listMark): it says who is on the bus and nothing else -
 * the ticket can still be scanned, the cash is still to collect, no message goes to anybody.
 *
 * Included by manifest.php after it knows the departure; answers the whole page, or with ?part=1 only the list
 * (the page asks every 30 s and after each save). The saves are manifest.php's mf_action=board | board_undo.
 * View: bookings.view. Mark: tickets.scan. An agent sees and marks own sales only (server side, $scopeId).
 * Expects: $trip, $departures, $stillRunning, $scopeId.
 */
declare(strict_types=1);

if (!defined('SHG_APP')) {
    http_response_code(403);
    exit('Direct access forbidden.');
}
require_once INCLUDE_PATH . '/crewboard.php';
require_once INCLUDE_PATH . '/tripevents.php';

$e      = static fn($v): string => Security::e((string) $v);
$blSid  = $trip !== null ? (int) $trip['schedule_id'] : 0;
$blUrl  = static fn(int $sid): string => '/admin/manifest.php?' . http_build_query(['view' => 'board', 'sid' => $sid]);
$blOff  = $trip !== null && (string) $trip['status'] === 'cancelled';
$blDay  = $trip !== null && in_array((string) $trip['travel_date'], CrewBoard::listDays(), true);
$blMark = $blDay && !$blOff && Auth::can('tickets.scan') && CrewBoard::listOn();
$blBoss = Auth::can('bookings.edit');   // may take a mark back later than 15 minutes

/* ---- the list box ---------------------------------------------------- */
ob_start();
if ($trip !== null) {
    $blM   = TripEvents::manifest($blSid, (int) $trip['route_id'], true, ['seller' => $scopeId, 'desk' => Auth::deskScopeCode(), 'office' => true]);
    $blNow = time();
    $blOn = $blLeft = $blPend = 0;
    $blDue = [];   // booking id => what it still owes (the manifest says it on the booking's first row only)
    foreach ($blM['groups'] as $g) {
        foreach ($g['pax'] as $p) {
            if ($p['pending']) { $blPend++; } elseif ($p['boarded']) { $blOn++; } else { $blLeft++; }
            if (($p['pay']['due'] ?? 0) > 0) { $blDue[$p['bid']] = $p['pay']; }
        }
    } ?>
<div id="blIn" data-on="<?= $blOn ?>">
  <div class="bl-top">
    <div class="bl-bus"><?= $e($trip['from_city'] . ' → ' . $trip['to_city']) ?> · <?= $e(substr((string) $trip['dep_time'], 0, 5)) ?> <small><?= $e(date('d M', (int) strtotime((string) $trip['travel_date']))) ?></small></div>
    <div class="bl-cnt" role="status"><b class="ok">चढे <?= $blOn ?></b> · <b>बाँकी <?= $blLeft ?></b> <small>· on board / left</small><?php if ($blPend > 0): ?> <small class="pd">⏳ पक्का नभएको <?= $blPend ?> · not confirmed</small><?php endif; ?></div>
    <div class="bl-tabs">
      <button type="button" data-act="tab" data-tab="miss" aria-pressed="false">बाँकी मात्र · Missing</button>
      <button type="button" data-act="tab" data-tab="all" aria-pressed="false">सबै · All</button>
    </div>
  </div>
  <?php if ($blOff): ?><p class="bl-note">🚫 यो बस रद्द भएको छ · This departure is cancelled</p>
  <?php elseif (!$blDay): ?><p class="bl-note">यो बसको दिन होइन, चिन्ह लगाउन मिल्दैन · Not this bus's day, nothing can be marked</p>
  <?php elseif (!CrewBoard::listOn()): ?><p class="bl-note">सूचीबाट चिन्ह लगाउने सुविधा बन्द छ · Marking from the list is switched off</p><?php endif; ?>
  <?php if ($blM['groups'] === []): ?>
    <p class="bl-note"><?= $scopeId !== null ? 'यो बसमा तपाईंको यात्रु छैन · None of your passengers on this bus' : 'अहिलेसम्म कुनै यात्रु छैन · No passengers on this bus yet' ?></p>
  <?php elseif ($blLeft + $blPend === 0): ?>
    <p class="bl-note good bl-alldone">✓ सबै चढिसके · Everyone is on board</p>
  <?php endif; ?>
  <?php foreach ($blM['groups'] as $i => $g):
      $gn = $gon = 0;
      $gLeft = [];
      foreach ($g['pax'] as $p) {
          if ($p['pending']) { continue; }
          $gn++;
          if ($p['boarded']) { $gon++; } elseif (!$p['noShow']) { $gLeft[] = $p['pax']; }
      }
      $gts  = (int) ($g['ts'] ?? 0);
      $full = count(array_filter($g['pax'], static fn(array $p): bool => !$p['boarded'])) === 0; ?>
  <section class="bl-g<?= $full ? ' full' : '' ?>"<?= $gts > $blNow + 1800 ? ' data-ask="' . $e(date('H:i', $gts)) . '"' : '' ?>>
    <h2><?= $i + 1 ?> · <?= $e($g['stop']) ?><?= $gts > 0 ? ' · ' . $e(date('H:i', $gts)) : '' ?> · <?= $gon ?>/<?= $gn ?></h2>
    <?php if ($blMark && count($gLeft) >= 2): ?>
      <button type="button" class="bl-all" data-act="all" data-ids="<?= $e(implode(',', $gLeft)) ?>">✓ बाँकी <?= count($gLeft) ?> जना सबै चढे<small>All <?= count($gLeft) ?> on board</small></button>
    <?php endif; ?>
    <?php $said = [];
    foreach ($g['pax'] as $p):
        $due  = $blDue[$p['bid']] ?? null;
        $undo = $blMark && $p['listed'] && ($blBoss || $blNow - (int) strtotime($p['stamp']) <= CrewBoard::UNDO_MIN * 60); ?>
    <div class="bl-r<?= $p['boarded'] ? ' on' : '' ?>" data-p="<?= (int) $p['pax'] ?>" data-b="<?= (int) $p['bid'] ?>"<?= $due !== null ? ' data-due="' . $e($due['due']) . '" data-dl="' . $e($due['dueLabel']) . '"' : '' ?>>
      <b class="bl-s"><?= $e($p['seatLabel']) ?></b>
      <div class="bl-n">
        <?php if ($p['boarded'] && !$p['listed']): ?><a href="/admin/booking-view.php?pnr=<?= rawurlencode($p['pnr']) ?>"><?= $e($p['fullName']) ?></a><?php else: ?><?= $e($p['fullName']) ?><?php endif; ?>
        <?php if ($due !== null && !isset($said[$p['bid']])): $said[$p['bid']] = 1; ?><small class="due">💵 <?= $e($due['dueLabel']) ?> बाँकी · Due</small><?php endif; ?>
        <?php if ($p['pending']): ?><small class="pd">⏳ पक्का भएको छैन · Not confirmed</small>
        <?php elseif ($p['noShow']): ?><small class="ns">✗ आएनन् · Did not come</small>
        <?php elseif ($p['boarded'] && !$p['listed']): ?><small class="ok">✓ टिकट स्क्यान भयो · Scanned <?= $e($p['boardedAt']) ?></small><?php endif; ?>
      </div>
      <?php if ($p['phone'] !== ''): ?><a class="bl-c" href="tel:<?= $e($p['phone']) ?>" aria-label="<?= $e('फोन · Call ' . $p['fullName']) ?>">📞</a><?php else: ?><span class="bl-c none" aria-hidden="true"></span><?php endif; ?>
      <div class="bl-d">
        <?php if ($p['listed']): ?><span class="ok">✓ चढे <?= $e($p['boardedAt']) ?></span><?php if ($undo): ?><button type="button" class="bl-u" data-act="undo" data-stamp="<?= $e($p['stamp']) ?>">↩ फिर्ता<small>Undo</small></button><?php endif; ?>
        <?php elseif (!$p['boarded'] && !$p['pending'] && $blMark): ?><button type="button" class="bl-m" data-act="one"<?= $p['noShow'] ? ' data-ns="1"' : '' ?>>✓ चढे<small>On board</small></button><?php endif; ?>
      </div>
    </div>
    <?php endforeach; ?>
  </section>
  <?php endforeach; ?>
</div>
<?php
}
$blBox = trim((string) ob_get_clean());

if ((string) ($_GET['part'] ?? '') === '1') {
    header('Content-Type: text/html; charset=utf-8');
    header('Cache-Control: private, no-store');
    echo $blBox;
    return;
}

/* the other buses of this date and those still on the road since yesterday: after midnight the pickups are the OLD date's bus */
$blOther = [];
foreach (array_merge($stillRunning, $departures) as $d) {
    if ((int) $d['schedule_id'] !== $blSid && (string) ($d['status'] ?? '') !== 'cancelled') { $blOther[(int) $d['schedule_id']] = $d; }
}

admin_header('चढाउने सूची · Boarding list', 'manifest');
?>
<style>
.bl{--g:#0a6b3b;--gb:#e6f7ee;--a:#7a4500;--ab:#fff1d6;--r:#9b1c10;max-width:680px;margin:0 auto;padding-bottom:96px;font-size:16px;color:var(--ink)}
:root[data-theme="dark"] .bl,:root[data-theme="dark"] .bl-bar{--g:#7fe0ad;--gb:#12331f;--a:#ffd591;--ab:#3a2a10;--r:#ffb0a6}
.bl *{box-sizing:border-box}
.bl button,.bl-bar button{font:800 15px/1.15 inherit;font-family:inherit;cursor:pointer;touch-action:manipulation}
.bl button small,.bl-bar button small{display:block;font-size:12px;font-weight:600}
.bl-nav{display:flex;gap:8px;overflow-x:auto;scrollbar-width:none;margin:0 0 10px;padding-bottom:2px}
.bl-nav a{flex:0 0 auto;display:inline-flex;align-items:center;min-height:44px;padding:4px 14px;border:1px solid var(--line);border-radius:999px;background:var(--card);color:var(--ink);font-size:14px;font-weight:700;text-decoration:none;white-space:nowrap}
.bl-top{position:sticky;top:var(--bl-top,56px);z-index:5;background:var(--card);border:1px solid var(--line);border-radius:14px;padding:10px 12px;box-shadow:0 6px 14px -8px rgba(0,0,0,.35)}
.bl-bus{font-weight:800;font-size:17px;overflow-wrap:anywhere}
.bl-bus small,.bl-cnt small{color:var(--mut);font-weight:600}
.bl-cnt{font-size:18px;margin:2px 0 8px}
.bl .ok{color:var(--g)}
.bl small.pd,.bl small.due{color:var(--a)}
.bl small.ns{color:var(--r)}
.bl-tabs{display:grid;grid-template-columns:1fr 1fr;gap:8px}
.bl-tabs button{min-height:48px;border-radius:12px;border:1px solid var(--line);background:var(--head);color:var(--ink)}
.bl-tabs button[aria-pressed="true"]{background:#1d4f91;border-color:#1d4f91;color:#fff}
.bl-note{margin:12px 0 0;padding:12px 14px;border-radius:12px;background:var(--ab);color:var(--a);font-weight:700}
.bl-note.good{background:var(--gb);color:var(--g)}
.bl-g{margin:14px 0 0;padding:4px 12px 8px;background:var(--card);border:1px solid var(--line);border-radius:14px}
.bl-g h2{margin:10px 0;font-size:17px;line-height:1.3;overflow-wrap:anywhere}
.bl-all{display:block;width:100%;min-height:56px;margin:0 0 8px;border:0;border-radius:12px;background:#0a6b3b;color:#fff;font-size:17px!important}
.bl-r{display:grid;grid-template-columns:38px minmax(0,1fr) 48px auto;gap:8px;align-items:center;min-height:64px;padding:8px 0;border-top:1px solid var(--line)}
.bl-s{font-variant-numeric:tabular-nums}
.bl-n{overflow-wrap:anywhere;font-weight:700;line-height:1.3}
.bl-n a{color:inherit;text-decoration:underline;display:inline-block;min-height:24px}
.bl-n small{display:block;font-size:13px;font-weight:700}
.bl-c{display:flex;align-items:center;justify-content:center;width:48px;height:48px;border-radius:12px;background:var(--gb);font-size:20px;text-decoration:none}
.bl-c.none{background:none}
.bl-d{display:flex;flex-direction:column;align-items:stretch;gap:4px;font-weight:800;font-size:14px;text-align:center}
.bl-m{min-width:86px;min-height:52px;border:0;border-radius:12px;background:#0a6b3b;color:#fff;font-size:17px!important}
.bl-u{min-width:86px;min-height:48px;border-radius:12px;border:1px solid var(--line);background:var(--head);color:var(--ink)}
.bl.busy button{opacity:.55}
.bl button:focus-visible,.bl a:focus-visible,.bl-bar button:focus-visible{outline:3px solid var(--orange);outline-offset:2px}
.bl.miss .bl-r.on:not(.keep),.bl.miss .bl-g.full:not(.keep),.bl:not(.miss) .bl-alldone{display:none}
.bl-bar{position:fixed;left:8px;right:8px;bottom:calc(var(--admin-fab-bottom,12px));z-index:40;max-width:664px;margin:0 auto;display:flex;align-items:center;gap:10px;padding:10px 12px;border-radius:14px;background:#12264E;color:#fff;box-shadow:0 10px 28px rgba(0,0,0,.45);font-size:15px;font-weight:700}
.bl-bar[hidden]{display:none}
.bl-bar.bad{background:#7d1a10}
.bl-bar div{flex:1;min-width:0;overflow-wrap:anywhere}
.bl-bar p{margin:4px 0 0;font-size:13.5px;font-weight:600}
.bl-bar button{flex:0 0 auto;min-height:48px;padding:4px 14px;border:0;border-radius:12px;background:#fff;color:#12264E}
/* the AI button would sit on the ✓ buttons */
.adm-ai-go,.shg-aib-fab{display:none!important}
@media print{.bl-nav,.bl-tabs,.bl-m,.bl-u,.bl-all,.bl-c,.bl-bar{display:none!important}.bl-top{position:static}}
</style>
<div class="bl" id="bl">
  <nav class="bl-nav" aria-label="अरू बस · Other buses">
    <a href="/admin/manifest.php?<?= $e(http_build_query(array_filter(['date' => $trip !== null ? (string) $trip['travel_date'] : null, 'sid' => $blSid]))) ?>">← चलानी · Chalani</a>
    <?php foreach ($blOther as $sid => $d): ?>
      <a href="<?= $e($blUrl($sid)) ?>">🚌 <?= $e(date('d M', (int) strtotime((string) $d['travel_date'])) . ' · ' . substr((string) $d['dep_time'], 0, 5) . ' · ' . $d['from_city'] . ' → ' . $d['to_city']) ?></a>
    <?php endforeach; ?>
  </nav>
  <?php if ($trip === null): ?>
    <p class="bl-note">बस भेटिएन, माथिबाट छान्नुहोस् · Bus not found, choose one above</p>
  <?php else: ?>
    <div id="blBox"><?= $blBox ?></div>
  <?php endif; ?>
</div>
<div class="bl-bar" id="blBar" role="status" aria-live="polite" hidden></div>
<?php if ($trip !== null): ?>
<script>
(function () {
  var C = <?= json_encode([
      'sid' => $blSid, 'csrfName' => CSRF_TOKEN_NAME, 'csrf' => Security::csrfToken(), 'url' => '/admin/manifest.php', 'part' => $blUrl($blSid) . '&part=1',
      'why' => ['pending' => 'पक्का भएको छैन · Not confirmed', 'cancelled' => 'टिकट रद्द वा बन्द भयो · Cancelled or closed', 'void' => 'टिकट अमान्य छ · Ticket not valid',
                'noshow' => 'आएनन् भनेर चिन्ह छ · Marked as did not come', 'not_here' => 'यो बसमा वा तपाईंको सूचीमा छैन · Not on this bus or not yours',
                'scanned' => 'टिकट स्क्यान भइसक्यो · Ticket already scanned', 'changed' => 'अरूले बदलिसक्यो · Somebody changed it already',
                'late' => '१५ मिनेट नाघ्यो, अफिसलाई भन्नुहोस् · Over 15 minutes, ask the office'],
  ], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT) ?>;
  var W = document.getElementById('bl'), box = document.getElementById('blBox'), bar = document.getElementById('blBar');
  var keep = {}, tab = '', busy = false, seq = 0, barT = 0, out = false;

  function each(sel, fn) { Array.prototype.forEach.call(box.querySelectorAll(sel), fn); }
  function row(id) { return box.querySelector('.bl-r[data-p="' + (+id) + '"]'); }
  /* "Missing" is the default once anyone is marked; whom this page just marked stays in place until the bar goes,
     so the next name never slides under the finger */
  function show() {
    var inn = document.getElementById('blIn'), miss = tab ? tab === 'miss' : !!inn && +inn.getAttribute('data-on') > 0;
    W.classList.toggle('miss', miss);
    each('[data-act="tab"]', function (b) { b.setAttribute('aria-pressed', (b.getAttribute('data-tab') === 'miss') === miss ? 'true' : 'false'); });
    each('.bl-r', function (r) {
      var k = !!keep[r.getAttribute('data-p')]; r.classList.toggle('keep', k);
      if (k) r.parentNode.classList.add('keep');
    });
  }
  function closeBar() { bar.hidden = true; keep = {}; each('.keep', function (x) { x.classList.remove('keep'); }); show(); }
  function say(text, more, bad, btn, fn) {
    clearTimeout(barT); bar.textContent = ''; bar.className = 'bl-bar' + (bad ? ' bad' : '');
    var d = document.createElement('div'); d.textContent = text;
    (more || []).forEach(function (m) { var p = document.createElement('p'); p.textContent = m; d.appendChild(p); });
    bar.appendChild(d);
    if (btn) { var b = document.createElement('button'); b.type = 'button'; b.textContent = btn; b.addEventListener('click', fn); bar.appendChild(b); }
    bar.hidden = false;
    if (!out) barT = setTimeout(closeBar, 15000);
  }
  function signIn() { out = true; say('फेरि लगइन गर्नुहोस् · Sign in again', [], true, 'लगइन · Sign in', function () { location.reload(); }); }

  function load() {
    if (busy || out || document.hidden) return;
    var my = ++seq;
    fetch(C.part, { credentials: 'same-origin' }).then(function (r) { if (!r.ok) throw new Error('http'); return r.text(); }).then(function (t) {
      if (my !== seq || busy) return;
      if (t.indexOf('id="blIn"') < 0) { signIn(); return; }
      var y = window.pageYOffset;
      box.innerHTML = t; show(); window.scrollTo(0, y);
    }).catch(function () {});
  }
  function post(f, done) {
    var over = false, body = [encodeURIComponent(C.csrfName) + '=' + encodeURIComponent(C.csrf), 'sid=' + C.sid];
    Object.keys(f).forEach(function (k) { body.push(k + '=' + encodeURIComponent(f[k])); });
    busy = true; seq++; W.classList.add('busy');
    function fin(kind, j) {
      if (over) return;
      over = true; clearTimeout(t); busy = false; W.classList.remove('busy');
      if (kind === 'login') { signIn(); return; }
      if (kind === 'net') { say('सेभ भएन, फेरि थिच्नुहोस् · Not saved, tap again', [], true); load(); return; }
      if (!j.ok) { say(j.msg || 'सेभ भएन · Not saved', [], true); load(); return; }
      done(j); load();
    }
    var t = setTimeout(function () { fin('net'); }, 20000);
    fetch(C.url, { method: 'POST', credentials: 'same-origin', headers: { 'Content-Type': 'application/x-www-form-urlencoded' }, body: body.join('&') })
      .then(function (r) { return r.text().then(function (x) { var j = null; try { j = JSON.parse(x); } catch (e) {} fin(j ? 'json' : r.status >= 500 ? 'net' : 'login', j); }); })
      .catch(function () { fin('net'); });
  }
  function whyNot(sk) {
    var n = {}, l = [];
    Object.keys(sk || {}).forEach(function (id) { n[sk[id]] = (n[sk[id]] || 0) + 1; });
    Object.keys(n).forEach(function (k) { l.push(n[k] + ' जना: ' + (C.why[k] || k)); });
    return l;
  }
  function owed(ids) {
    var seen = {}, sum = 0, n = 0, one = '';
    ids.forEach(function (id) {
      var r = row(id), b = r && r.getAttribute('data-b'), d = r ? +(r.getAttribute('data-due') || 0) : 0;
      if (d > 0 && !seen[b]) { seen[b] = 1; n++; sum += d; one = r.getAttribute('data-dl'); }
    });
    if (!n) return '';
    return 'नगद ' + (n === 1 && one ? one : '₹' + Math.round(sum).toLocaleString('en-IN'))
      + ' अझै लिन बाँकी — यहाँ थिच्दा पैसा लिएको मानिँदैन · Cash still to collect. This does not mark it received.';
  }
  function undo(ids, stamp) {
    post({ mf_action: 'board_undo', pax: ids.join(','), stamp: stamp }, function (j) {
      j.done.forEach(function (id) { delete keep[id]; });
      say(j.done.length ? '↩ ' + j.done.length + ' जना फिर्ता · ' + j.done.length + ' taken back' : 'फिर्ता भएन · Not taken back', whyNot(j.skipped), !j.done.length);
    });
  }
  function markThem(ids, all) {
    post({ mf_action: 'board', pax: ids.join(','), all: all ? 1 : 0 }, function (j) {
      var on = j.done.concat(j.already), more = whyNot(j.skipped), cash = owed(j.done);
      on.forEach(function (id) {
        keep[id] = 1;
        var r = row(id), d = r && r.querySelector('.bl-d'), s;
        if (d) { r.classList.add('on'); d.textContent = ''; s = document.createElement('span'); s.className = 'ok'; s.textContent = '✓ चढे'; d.appendChild(s); }
      });
      show();
      if (cash) more.push('💵 ' + cash);
      if (!on.length) { say('चिन्ह लागेन · Not marked', more, true); return; }
      try { navigator.vibrate(40); } catch (e) {}
      if (j.done.length) say('✓ ' + j.done.length + ' जना चढे · ' + j.done.length + ' on board', more, false, '↩ फिर्ता · Undo', function () { if (!busy) undo(j.done, j.stamp); });
      else say('✓ पहिल्यै चिन्ह लागेको छ · Already marked', more);
    });
  }
  W.addEventListener('click', function (ev) {
    var b = ev.target.closest ? ev.target.closest('[data-act]') : null;
    if (!b || busy) return;
    var act = b.getAttribute('data-act'), r = b.closest('.bl-r'), g = b.closest('.bl-g'), at = g && g.getAttribute('data-ask');
    if (act === 'tab') { tab = b.getAttribute('data-tab'); keep = {}; show(); each('.bl-g.keep', function (x) { x.classList.remove('keep'); }); return; }
    if (act === 'undo') { undo([+r.getAttribute('data-p')], b.getAttribute('data-stamp')); return; }
    if (at && !window.confirm('यो ठाउँको समय ' + at + ' हो। बस पुग्यो? · Bus reached here?')) return;
    if (b.getAttribute('data-ns') && !window.confirm('आउनुभयो? · Came after all?')) return;
    markThem(act === 'all' ? b.getAttribute('data-ids').split(',') : [+r.getAttribute('data-p')], act === 'all');
  });
  /* the panel's own top bar is one to three rows high: stick right under it */
  function fit() {
    var tb = document.querySelector('.tb'), on = tb && getComputedStyle(tb).position === 'sticky';
    W.style.setProperty('--bl-top', (on ? tb.offsetHeight : 0) + 'px');
  }
  fit(); window.addEventListener('resize', fit);
  show();
  setInterval(load, 30000);
  document.addEventListener('visibilitychange', function () { if (!document.hidden) load(); });
})();
</script>
<?php endif; ?>
<?php admin_footer();
