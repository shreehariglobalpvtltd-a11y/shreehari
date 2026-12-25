<?php
/**
 * admin/pickup-calls.php - "📞 यात्रुलाई फोन · Call pickup passengers" (journey1, owner 30 Nov 2026, #56a).
 *
 * About pickup_call_minutes before the bus reaches a pickup town the agent who sold the tickets, the
 * counter desk of that town or the office is rung (AlertBus 'pickup_call'); the ring opens this page
 * with ?t=<task>. One big card per booking: names, seats, paid / due, 📞 Call, 💬 WhatsApp (Nepali text
 * typed, a person presses send) and the four answers ✅ Coming / 📵 No answer / ❌ Not coming /
 * ☎️ Wrong number (admin/api/pickup-calls.php, CSRF). Without ?t: today's open lists.
 *
 * REALISTIC ONLY: the minutes always say where they came from - "📡 GPS" (a fresh live fix of this
 * coach) or "🕒 तालिका अनुसार · by timetable" (the timetable + the bus's recorded delay). Nothing else.
 * SCOPE (server side, includes/pickupcalls.php): an agent sees only own sales, a counter only its own
 * desk, the office everything. Phone numbers are shown only here, to the person who must call.
 * Mobile first (360 px), big buttons, Nepali first. This page has no POST handler.
 */
declare(strict_types=1);
require __DIR__ . '/_guard.php';
$admin = admin_boot('pickups.call');
require_once INCLUDE_PATH . '/pickupcalls.php';

$e     = static fn($v): string => Security::e((string) $v);
$now   = time();
$ready = PickupCalls::ready();
$on    = $ready && Settings::getBool('pickup_call_on', true);
$scope = PickupCalls::scope($admin);
$tid   = (int) ($_GET['t'] ?? 0);
$task  = null;
$pax   = [];
if ($ready && $tid > 0) {
    $t = PickupCalls::task($tid);
    if ($t !== null && PickupCalls::mayView($admin, $t)) {
        $task = $t;
        $pax  = PickupCalls::pax($t, $admin);
    }
}
$list = ($ready && $task === null) ? PickupCalls::openFor($admin, $now) : [];

/** The bus line of a task (route + number). */
$busOf = static function (array $t): string {
    $s = Database::fetch('SELECT s.bus_id, r.from_city, r.to_city FROM schedules s JOIN routes r ON r.id = s.route_id WHERE s.id = :i',
        ['i' => (int) $t['schedule_id']]);
    return $s !== null ? PickupCalls::busLabel((int) ($s['bus_id'] ?? 0), (string) $s['from_city'], (string) $s['to_city']) : '';
};
/** "करिब 25 मिनेट · about 25 min" or "अहिले · now". */
$minText = static function (int $min): array {
    if ($min <= 0) {
        return ['अहिले', 'बस आइपुग्ने बेला · Bus due now'];
    }
    $s = PickupCalls::said($min);
    return [(string) $s, 'मिनेट · min (करिब · about)'];
};
$closedText = [
    'done'   => '✅ सबैको जवाफ आयो · Everyone is answered',
    'passed' => '🚌 बस यो स्टप पार गर्‍यो · The bus passed this stop',
    'time'   => '⏱️ समय सकियो · Time is over',
    'empty'  => '🙂 फोन गर्नुपर्ने कोही बाँकी छैन · Nobody left to call',
];

admin_header('📞 यात्रुलाई फोन · Pickup calls', 'pickup-calls');
?>
<style>
.pc{max-width:640px;margin:0 auto;padding:0 2px 40px;font-size:16px;color:var(--ink,#1b2433)}
.pc *{box-sizing:border-box}
.pc-hero{position:relative;border-radius:20px;padding:16px 16px 14px;color:#fff;
  background:linear-gradient(160deg,#14315c 0%,#1d4f91 60%,#2a6fc9 100%);
  box-shadow:0 10px 0 -4px rgba(10,30,60,.35),0 14px 28px rgba(10,30,60,.28);margin:4px 0 18px;overflow:hidden}
.pc-hero:after{content:"";position:absolute;right:-40px;top:-40px;width:140px;height:140px;border-radius:50%;background:rgba(255,255,255,.08)}
.pc-hero h1{margin:0;font-size:24px;line-height:1.2;font-weight:900;overflow-wrap:anywhere}
.pc-hero .sub{margin-top:4px;font-size:14px;opacity:.92;overflow-wrap:anywhere}
.pc-eta{display:flex;align-items:center;gap:12px;margin-top:12px;flex-wrap:wrap}
.pc-num{min-width:84px;height:84px;border-radius:50%;display:flex;flex-direction:column;align-items:center;justify-content:center;
  background:#fff;color:#14315c;font-weight:900;font-size:30px;line-height:1;box-shadow:inset 0 -5px 0 rgba(0,0,0,.12),0 6px 14px rgba(0,0,0,.25)}
.pc-num small{font-size:11px;font-weight:700;margin-top:3px}
.pc-eta .txt{flex:1 1 160px;min-width:0;font-size:15px;font-weight:700}
.pc-chip{display:inline-block;padding:5px 11px;border-radius:999px;font-size:13px;font-weight:800;margin:3px 4px 0 0;white-space:nowrap}
.pc-chip.gps{background:#d9f7e6;color:#065c31}
.pc-chip.tt{background:#fff1cc;color:#7a4d00}
.pc-chip.due{background:#ffe1de;color:#9b1c10}
.pc-chip.paid{background:#d9f7e6;color:#065c31}
.pc-chip.pend{background:#eceff4;color:#3b4658}
.pc-chip.seat{background:#e8f0fb;color:#14315c}
.pc-chip.on{background:#14315c;color:#fff}
.pc-left{margin-top:10px;font-size:14px;font-weight:800;background:rgba(255,255,255,.14);border-radius:12px;padding:8px 10px}
.pc-done{margin:0 0 14px;padding:14px;border-radius:16px;background:#e6f7ee;color:#065c31;font-weight:800;font-size:16px;border:2px solid #9fdcb9}
.pc-card{background:var(--card,#fff);border:1px solid var(--line,#dfe5ee);border-radius:18px;padding:14px;margin:0 0 16px;
  box-shadow:0 6px 0 -2px var(--line,#dfe5ee),0 10px 20px rgba(20,49,92,.10)}
.pc-card.ok{border-color:#9fdcb9}
.pc-card.gone{opacity:.55}
.pc-name{font-size:20px;font-weight:900;line-height:1.25;overflow-wrap:anywhere}
.pc-meta{margin-top:6px}
.pc-pnr{font-size:12px;color:var(--mut,#6b7686);margin-top:4px}
.pc-act{display:grid;grid-template-columns:1fr 1fr;gap:10px;margin-top:12px}
.pc-btn{display:flex;align-items:center;justify-content:center;gap:6px;min-height:56px;padding:8px 10px;border-radius:14px;border:0;
  font:900 18px/1.1 system-ui,sans-serif;text-decoration:none;cursor:pointer;color:#fff;text-align:center;
  transition:transform .06s ease,box-shadow .06s ease}
.pc-btn small{display:block;font-size:12px;font-weight:700;opacity:.9}
.pc-btn:active{transform:translateY(3px)}
.pc-call{background:#0a8b4b;box-shadow:0 5px 0 #06642f}
.pc-call:active{box-shadow:0 2px 0 #06642f}
.pc-wa{background:#1f9d55;box-shadow:0 5px 0 #15703c}
.pc-wa:active{box-shadow:0 2px 0 #15703c}
.pc-marks{display:grid;grid-template-columns:1fr 1fr;gap:10px;margin-top:12px}
.pc-m{min-height:54px;border-radius:14px;border:2px solid var(--line,#dfe5ee);background:var(--head,#f4f6fa);color:var(--ink,#1b2433);
  font:800 16px/1.15 system-ui,sans-serif;cursor:pointer;box-shadow:0 4px 0 var(--line,#dfe5ee);padding:6px}
.pc-m small{display:block;font-size:12px;font-weight:700;color:var(--mut,#6b7686)}
.pc-m:active{transform:translateY(2px);box-shadow:0 2px 0 var(--line,#dfe5ee)}
.pc-m[aria-pressed="true"]{background:#14315c;border-color:#14315c;color:#fff;box-shadow:0 4px 0 #0a1b33}
.pc-m[aria-pressed="true"] small{color:#dbe6f7}
.pc-m:disabled{opacity:.6}
.pc-said{margin-top:10px;font-size:14px;font-weight:700;color:var(--ink,#1b2433);min-height:1em}
.pc-said.err{color:#c0392b}
.pc-list a.pc-card{display:block;text-decoration:none;color:inherit}
.pc-list .row{display:flex;gap:12px;align-items:center}
.pc-list .pc-num{min-width:68px;height:68px;font-size:24px;background:#14315c;color:#fff;box-shadow:inset 0 -5px 0 rgba(0,0,0,.25)}
.pc-list .grow{flex:1 1 auto;min-width:0}
.pc-note{font-size:13.5px;color:var(--mut,#6b7686);margin:0 0 14px;line-height:1.45}
.pc-empty{padding:22px 16px;text-align:center;font-size:17px;font-weight:800}
.pc-back{display:inline-block;margin:0 0 10px;font-weight:800;text-decoration:none;color:var(--navy,#14315c);min-height:44px;line-height:44px}
@media(max-width:380px){.pc-hero h1{font-size:21px}.pc-num{min-width:72px;height:72px;font-size:25px}.pc-btn{font-size:16px}.pc-m{font-size:15px}.pc-name{font-size:18px}}
@media(prefers-reduced-motion:reduce){.pc-btn,.pc-m{transition:none}}
</style>

<div class="pc">
<?php if (!$ready): ?>
  <div class="pc-card pc-empty">यो सुविधा अझै तयार छैन · Not set up on this server yet.<br><small class="pc-note">database/upgrade-2026-11-30-journey1-pickup-calls.sql</small></div>
<?php elseif ($task !== null):
    $due   = (int) strtotime((string) $task['due_at']);
    $min   = (int) floor(($due - $now) / 60);
    [$big, $unit] = $minText($min);
    $gps   = (string) $task['basis'] === 'gps';
    $prog  = PickupCalls::progress($task);
    $closed = $task['closed_at'] !== null;
    $cfg = ['api' => '/admin/api/pickup-calls.php', 'task' => (int) $task['id'], 'csrf' => Security::csrfToken(), 'closed' => $closed];
?>
  <a class="pc-back" href="/admin/pickup-calls.php">← सबै सूची · All lists</a>
  <div class="pc-hero" id="pcHero">
    <h1>📍 <?= $e($task['stop_name']) ?></h1>
    <div class="sub"><?= $e($busOf($task)) ?> · <?= $e(date('d M', (int) strtotime((string) $task['travel_date']))) ?></div>
    <div class="pc-eta">
      <div class="pc-num" id="pcNum"><?= $e($big) ?><small><?= $min > 0 ? 'मिनेट' : '' ?></small></div>
      <div class="txt">
        <div id="pcUnit"><?= $e($unit) ?> · <?= $e(date('H:i', $due)) ?></div>
        <span class="pc-chip <?= $gps ? 'gps' : 'tt' ?>" id="pcBasis"><?= $e(PickupCalls::basisLabel((string) $task['basis'])) ?></span>
        <div style="font-size:12px;opacity:.85;margin-top:4px" id="pcUpd">
          <?= $gps ? 'बसको लाइभ GPS बाट · from the bus\'s live GPS' : 'समय तालिका + ढिलाइ अनुसार अनुमान · timetable + recorded delay (estimate)' ?>
          · <?= $e(date('H:i', (int) strtotime((string) $task['updated_at']))) ?>
        </div>
      </div>
    </div>
    <div class="pc-left" id="pcLeft"><?= (int) $prog['left'] ?> जना बाँकी / <?= (int) $prog['live'] ?> · <?= (int) $prog['left'] ?> of <?= (int) $prog['live'] ?> left to call</div>
  </div>
  <?php /* tix2 (25 Dec 2026): the person who was rung is the one who sees the bus come - the boarding list is one tap away */
  if (Auth::can('tickets.scan') && Auth::can('bookings.view')): ?>
  <a class="pc-btn pc-call" style="margin:0 0 18px;min-height:60px" href="/admin/manifest.php?view=board&amp;sid=<?= (int) $task['schedule_id'] ?>">✅ बस आयो? चढाउने सूची<small>Bus here? Boarding list</small></a>
  <?php endif; ?>

  <div class="pc-done" id="pcDone"<?= $closed ? '' : ' hidden' ?>><?= $e($closedText[(string) ($task['close_reason'] ?? '')] ?? $closedText['done']) ?></div>

  <?php if ($pax === []): ?>
    <div class="pc-card pc-empty">यस सूचीमा तपाईंको यात्रु छैन · None of your passengers on this list.</div>
  <?php endif; ?>

  <?php foreach ($pax as $p):
      $mk = $p['mark']['status'] ?? '';
      $fin = $p['boarded'] || in_array($mk, PickupCalls::DONE, true); ?>
  <div class="pc-card<?= $fin ? ' ok' : '' ?><?= !$p['live'] ? ' gone' : '' ?>" data-b="<?= (int) $p['bookingId'] ?>">
    <div class="pc-name"><?= $e($p['names'] !== [] ? implode(', ', $p['names']) : $p['pnr']) ?></div>
    <div class="pc-meta">
      <?php foreach ($p['seats'] as $s): ?><span class="pc-chip seat">🪑 <?= $e($s) ?></span><?php endforeach; ?>
      <?php if ($p['boarded']): ?><span class="pc-chip on">🚌 चढिसके · On board</span><?php endif; ?>
      <?php if (!$p['live']): ?><span class="pc-chip pend">रद्द · Cancelled</span>
      <?php elseif ($p['status'] === 'pending'): ?><span class="pc-chip pend">⏳ पक्का भएको छैन · Not confirmed</span>
      <?php endif; ?>
      <?php if ($p['pay'] !== null && $p['pay']['due'] > 0): ?>
        <span class="pc-chip due">💰 बाँकी · Due <?= $e($p['pay']['dueLabel']) ?></span>
      <?php elseif ($p['live'] && $p['status'] === 'confirmed'): ?>
        <span class="pc-chip paid">✅ तिरेको · Paid</span>
      <?php endif; ?>
    </div>
    <div class="pc-pnr"><?= $e($p['pnr']) ?></div>
    <?php if ($p['live'] && !$p['boarded']): ?>
      <div class="pc-act">
        <?php if ($p['phone'] !== ''): ?>
          <a class="pc-btn pc-call" href="tel:<?= $e($p['phone']) ?>" data-call="1">📞 फोन<small>Call</small></a>
        <?php else: ?>
          <span class="pc-btn pc-call" style="opacity:.5">📵<small>नम्बर छैन · No number</small></span>
        <?php endif; ?>
        <?php if ($p['wa'] !== ''): ?>
          <a class="pc-btn pc-wa" href="<?= $e($p['wa']) ?>" target="_blank" rel="noopener">💬 WhatsApp<small>सन्देश · Message</small></a>
        <?php endif; ?>
      </div>
      <div class="pc-marks" role="group" aria-label="जवाफ · Answer">
        <?php foreach (PickupCalls::MARKS as $st => [$ic, $ne, $en]): ?>
          <button type="button" class="pc-m" data-s="<?= $e($st) ?>" aria-pressed="<?= $mk === $st ? 'true' : 'false' ?>"><?= $ic ?> <?= $e($ne) ?><small><?= $e($en) ?></small></button>
        <?php endforeach; ?>
      </div>
    <?php endif; ?>
    <div class="pc-said" aria-live="polite"><?php
      if ($p['mark'] !== null && isset(PickupCalls::MARKS[$mk])) {
          $m = PickupCalls::MARKS[$mk];
          echo $e($m[0] . ' ' . $m[1] . ' · ' . $m[2] . ' — ' . ($p['mark']['by'] !== '' ? $p['mark']['by'] . ' · ' : '') . date('H:i', (int) strtotime($p['mark']['at'])));
      } elseif ($mk === 'called') {
          echo $e('📞 फोन गरियो, जवाफ छान्नुहोस् · Called - pick the answer');
      } ?></div>
  </div>
  <?php endforeach; ?>

  <script>
  (function () {
    var C = <?= json_encode($cfg, JSON_UNESCAPED_SLASHES | JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT) ?>;
    var M = <?= json_encode(PickupCalls::MARKS, JSON_UNESCAPED_UNICODE | JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT) ?>;
    var busy = false, touched = 0;
    function post(body, keep) {
      return fetch(C.api, { method: 'POST', credentials: 'same-origin', keepalive: !!keep,
        headers: { 'Content-Type': 'application/json', 'X-CSRF-Token': C.csrf, 'Accept': 'application/json' },
        body: JSON.stringify(body) }).then(function (r) { return r.json().catch(function () { return { ok: false }; }); });
    }
    function hhmm() { var d = new Date(); return ('0' + d.getHours()).slice(-2) + ':' + ('0' + d.getMinutes()).slice(-2); }
    document.querySelectorAll('.pc-card[data-b]').forEach(function (card) {
      var bid = +card.getAttribute('data-b'), said = card.querySelector('.pc-said');
      var call = card.querySelector('[data-call]');
      if (call) {
        call.addEventListener('click', function () {
          touched = Date.now();
          post({ action: 'called', task: C.task, booking: bid }, true).catch(function () {});
          if (said && !said.textContent.trim()) { said.textContent = '📞 फोन गरियो, जवाफ छान्नुहोस् · Called - pick the answer'; }
        });
      }
      card.querySelectorAll('.pc-m').forEach(function (btn) {
        btn.addEventListener('click', function () {
          if (busy) { return; }
          busy = true; touched = Date.now();
          var st = btn.getAttribute('data-s'), all = card.querySelectorAll('.pc-m');
          all.forEach(function (b) { b.disabled = true; });
          said.className = 'pc-said'; said.textContent = '…';
          post({ action: 'mark', task: C.task, booking: bid, status: st }).then(function (j) {
            if (!j || !j.ok) { throw new Error((j && j.error) || 'Could not save'); }
            all.forEach(function (b) { b.setAttribute('aria-pressed', b === btn ? 'true' : 'false'); });
            var m = M[st] || ['', st, ''];
            said.textContent = m[0] + ' ' + m[1] + ' · ' + m[2] + ' — ' + hhmm();
            card.classList.add('ok');
            if (j.data && j.data.closed) { var d = document.getElementById('pcDone'); if (d) { d.hidden = false; } }
            if (navigator.vibrate) { try { navigator.vibrate(30); } catch (x) {} }
          }).catch(function (err) {
            said.className = 'pc-said err';
            said.textContent = '⚠️ ' + (err && err.message ? err.message : 'सेभ भएन · Not saved');
          }).then(function () { busy = false; all.forEach(function (b) { b.disabled = false; }); });
        });
      });
    });
    /* the minutes move: refresh the header every minute (never while someone is tapping) */
    setInterval(function () {
      if (document.hidden || busy || Date.now() - touched < 20000) { return; }
      fetch(C.api + '?t=' + C.task, { credentials: 'same-origin', headers: { 'Accept': 'application/json' } })
        .then(function (r) { return r.json(); }).then(function (j) {
          if (!j || !j.ok) { return; }
          var t = j.data.task, n = document.getElementById('pcNum'), u = document.getElementById('pcUnit'),
              b = document.getElementById('pcBasis'), l = document.getElementById('pcLeft'), d = document.getElementById('pcDone');
          var at = t.dueHm || '';   /* journey1 review: the server's clock (IST), same as the first page load */
          if (t.minutes > 0) {
            var s = Math.max(5, Math.ceil(t.minutes / 5) * 5);
            n.innerHTML = s + '<small>मिनेट</small>'; u.textContent = 'मिनेट · min (करिब · about) · ' + at;
          } else { n.textContent = 'अहिले'; u.textContent = 'बस आइपुग्ने बेला · Bus due now · ' + at; }
          b.textContent = t.basisLabel; b.className = 'pc-chip ' + (t.basis === 'gps' ? 'gps' : 'tt');
          l.textContent = t.left + ' जना बाँकी / ' + t.total + ' · ' + t.left + ' of ' + t.total + ' left to call';
          if (t.closed && d) { d.hidden = false; }
        }).catch(function () {});
    }, 60000);
  })();
  </script>

<?php else: ?>
  <div class="pc-hero">
    <h1>📞 आज फोन गर्नुपर्ने यात्रु</h1>
    <div class="sub">Passengers to call before the bus</div>
  </div>
  <p class="pc-note">
    बस आइपुग्नुभन्दा करिब <?= (int) PickupCalls::windowMinutes() ?> मिनेट अगाडि यहाँ सूची आउँछ र फोनमा घण्टी बज्छ।
    About <?= (int) PickupCalls::windowMinutes() ?> minutes before the bus, the list appears here and your phone rings
    (tap "Ring on this phone" once).
    <?php if ($scope['kind'] === 'agent'): ?> तपाईंले बेचेको टिकट मात्र · Only tickets you sold.<?php elseif ($scope['kind'] === 'desk'): ?> तपाईंको काउन्टर <?= $e($scope['desk']) ?> को मात्र · Your desk only.<?php endif; ?>
  </p>
  <?php if (!$on): ?>
    <div class="pc-card pc-empty">यो सुविधा बन्द छ · This is switched off (pickup_call_on).</div>
  <?php elseif ($scope['kind'] === 'none'): ?>
    <div class="pc-card pc-empty">तपाईंको काउन्टर तोकिएको छैन · No desk is set for your login.</div>
  <?php elseif ($list === []): ?>
    <div class="pc-card pc-empty">🙂 अहिले फोन गर्नुपर्ने कोही छैन<br><small style="font-weight:600">Nobody to call right now.</small></div>
  <?php else: ?>
    <div class="pc-list">
    <?php foreach ($list as $t):
        $due = (int) strtotime((string) $t['due_at']);
        $min = (int) floor(($due - $now) / 60);
        $gps = (string) $t['basis'] === 'gps'; ?>
      <a class="pc-card" href="/admin/pickup-calls.php?t=<?= (int) $t['id'] ?>">
        <div class="row">
          <div class="pc-num"><?= $min > 0 ? (int) PickupCalls::said($min) : 'अहिले' ?><small><?= $min > 0 ? 'मिनेट' : '' ?></small></div>
          <div class="grow">
            <div class="pc-name">📍 <?= $e($t['stop_name']) ?></div>
            <div class="pc-pnr"><?= $e($busOf($t)) ?> · <?= $e(date('H:i', $due)) ?></div>
            <span class="pc-chip <?= $gps ? 'gps' : 'tt' ?>"><?= $e(PickupCalls::basisLabel((string) $t['basis'])) ?></span>
            <span class="pc-chip seat"><?= (int) $t['progress']['left'] ?> जना बाँकी · <?= (int) $t['progress']['left'] ?> left</span>
          </div>
        </div>
      </a>
    <?php endforeach; ?>
    </div>
  <?php endif; ?>
  <script>
  /* the list fills by itself: look again every minute while the page is open */
  setInterval(function () { if (!document.hidden) { location.reload(); } }, 60000);
  </script>
<?php endif; ?>
</div>
<?php admin_footer();
