<?php
/**
 * admin/voice-reminders.php — 🔊 "बोल्ने सहायक" (wc1 B3 VR7, 2 Dec 2026).
 *
 * The app reads aloud the reminders the server ALREADY sends (push /
 * WhatsApp): no new schedule, no cron (includes/voicefeed.php). Here the
 * owner (super-admin) turns the layer on step by step, and anyone on staff
 * can HEAR every line on this phone first ("🔊 सुन्नुहोस्" buttons, sample
 * place / time, never a real ticket) and switch voice on/off for this phone.
 *
 * Switches (database/upgrade-2026-12-02-voice-remind.sql, default 0):
 * voice_remind_on, voice_remind_customer_on, voice_remind_staff_on,
 * voice_quiet_from / voice_quiet_to (21:30-07:00), voice_rate (0.9).
 */
declare(strict_types=1);
require __DIR__ . '/_guard.php';
require_once INCLUDE_PATH . '/voicefeed.php';

$admin  = admin_boot('dashboard.view');
$mayAct = Auth::isSuperadmin();
$e      = static fn ($v): string => Security::e((string) $v);
$flash  = null;

/* key => [label (Nepali · English), type, is_public] */
const VR_SWITCHES = [
    'voice_remind_on'          => ['मुख्य स्विच · Master switch', 'Reminder feed + voice. Off = nothing speaks anywhere.', 'bool', true],
    'voice_remind_customer_on' => ['ग्राहक एप + ट्र्याक पेज · Customer app + track page', 'Shows the "बोल्ने सहायक" card; each phone opts in.', 'bool', true],
    'voice_remind_staff_on'    => ['स्टाफ / एजेन्ट प्यानल · Staff / agent panel', 'Speaks the ring (new ticket, pickup call, SOS); each phone opts in.', 'bool', false],
    'voice_quiet_from'         => ['चुप सुरु · Quiet from', 'HH:MM — no speech after this (urgent still speaks).', 'hm', true],
    'voice_quiet_to'           => ['चुप अन्त्य · Quiet until', 'HH:MM', 'hm', true],
    'voice_rate'               => ['बोल्ने गति · Speed', '0.6 – 1.3 (0.9 = a little slower than normal).', 'rate', true],
];

if (($_SERVER['REQUEST_METHOD'] ?? 'GET') === 'POST') {
    if (!Security::verifyCsrf()) {
        $flash = ['bad', 'Session expired — please try again.'];
    } elseif (!$mayAct) {
        $flash = ['bad', 'Only the owner (super-admin) can change these switches.'];
    } else {
        $changed = [];
        $bad     = [];
        foreach (VR_SWITCHES as $key => $d) {
            $raw = $_POST['sw'][$key] ?? null;
            if ($d[2] === 'bool') {
                $val = $raw !== null;
                if ($val !== Settings::getBool($key, false)) {
                    Settings::set($key, $val, 'bool', 'voice', $d[3]);
                    $changed[$key] = $val ? 1 : 0;
                }
                continue;
            }
            if ($raw === null) {
                continue;
            }
            $raw = trim((string) $raw);
            if ($d[2] === 'hm') {
                if (preg_match('/^([01]\d|2[0-3]):[0-5]\d$/', $raw) !== 1) {
                    $bad[] = $d[0];
                    continue;
                }
                if ($raw !== Settings::getString($key, '')) {
                    Settings::set($key, $raw, 'string', 'voice', $d[3]);
                    $changed[$key] = $raw;
                }
            } else {
                $f = (float) $raw;
                if (!is_numeric($raw) || $f < 0.6 || $f > 1.3) {
                    $bad[] = $d[0];
                    continue;
                }
                if (abs($f - Settings::getFloat($key, 0.9)) > 0.001) {
                    Settings::set($key, round($f, 2), 'float', 'voice', $d[3]);
                    $changed[$key] = round($f, 2);
                }
            }
        }
        Settings::flush();
        if ($changed !== []) {
            Logger::audit('voice_remind.switches', 'settings', 'wc1', null, $changed, 'by admin #' . (int) $admin['id']);
        }
        $flash = $bad !== []
            ? ['bad', 'Not saved (check the value): ' . implode(', ', $bad)]
            : ['ok', $changed === [] ? 'Nothing changed.' : 'Saved: ' . count($changed) . ' setting(s).'];
    }
}

$cfg = VoiceFeed::config();
$val = static function (string $k, array $d) {
    return $d[2] === 'bool' ? Settings::getBool($k, false) : ($d[2] === 'rate' ? (string) Settings::getFloat($k, 0.9) : Settings::getString($k, ''));
};
$coreUrl = admin_asset_url('assets/js/38-voice.js');

admin_header('🔊 बोल्ने सहायक · Voice reminders', 'voice-reminders');
?>
<style>
.vr-sec{background:var(--card);border:1px solid var(--line);border-radius:14px;padding:14px 16px;margin:0 0 16px;min-width:0}
.vr-sec h3{margin:0 0 8px;font-size:15px}
.vr-sw{display:grid;grid-template-columns:repeat(auto-fit,minmax(min(100%,280px),1fr));gap:10px}
.vr-sw label{display:flex;gap:10px;align-items:flex-start;border:1.5px solid var(--line);border-radius:12px;padding:10px 12px;font-size:13px;min-height:44px}
.vr-sw label small{display:block;color:var(--mut);font-size:12px;margin-top:2px}
.vr-sw input[type=text],.vr-sw input[type=number]{width:100%;min-height:40px;margin-top:6px}
.vr-rule{font-size:12.5px;padding:8px 10px;border-radius:10px;background:var(--ok-bg,#ecfdf5);margin:6px 0}
.vr-list{list-style:none;margin:0;padding:0}
.vr-list li{border-top:1px solid var(--line);padding:10px 0;display:grid;gap:6px;min-width:0}
.vr-list code{font-size:12px;color:var(--mut)}
.vr-list p{margin:0;font-size:13.5px;overflow-wrap:anywhere}
.vr-btns{display:flex;flex-wrap:wrap;gap:8px}
.vr-btns button{min-height:44px}
#vrDevice b{display:inline-block;margin-right:6px}
</style>

<?php if ($flash !== null): ?><div class="flash <?= $e($flash[0]) ?>"><?= $e($flash[1]) ?></div><?php endif; ?>

<p style="margin:0 0 12px;color:var(--mut);font-size:13px">
सर्भरले पठाइसकेको सूचना (push / WhatsApp) नै एपले बोलेर सुनाउँछ — नयाँ तालिका छैन, नयाँ cron छैन।
Phones speak only while the app / page is open; a closed app shows the normal notification, and a tap on it offers "🔊 सुन्नुहोस्".
</p>

<div class="vr-sec">
  <h3>🛡 नियम · Rules (always on)</h3>
  <div class="vr-rule">🔇 राति <?= $e($cfg['qf']) ?> – <?= $e($cfg['qt']) ?> चुप — "बस आउँदैछ / नजिक", यात्रुलाई फोन र SOS बाहेक।</div>
  <div class="vr-rule">👤 नाम, फोन नम्बर, रकम कहिल्यै बोलिँदैन; टिकट नम्बरको अन्तिम ४ अङ्क मात्र।</div>
  <div class="vr-rule">💳 "भुक्तानी बाँकी" मात्र भन्छ — कहिल्यै "paid" भन्दैन। "देखेँ / Seen" आफैं थिच्दैन।</div>
  <div class="vr-rule">📵 फोनमा नेपाली/हिन्दी आवाज नभए सन्देश लेखेर देखाइन्छ र सानो घण्टी बज्छ।</div>
</div>

<form method="post" class="vr-sec">
  <?= Security::csrfField() ?>
  <h3>🎛 Switches <?= $mayAct ? '' : '<small style="font-weight:400;color:var(--mut)">(view only — the owner changes these)</small>' ?></h3>
  <div class="vr-sw">
  <?php foreach (VR_SWITCHES as $k => $d): $v = $val($k, $d); ?>
    <label>
      <?php if ($d[2] === 'bool'): ?>
        <input type="checkbox" name="sw[<?= $e($k) ?>]" value="1" <?= $v ? 'checked' : '' ?> <?= $mayAct ? '' : 'disabled' ?>>
        <span><b><?= $e($d[0]) ?></b><small><?= $e($d[1]) ?></small></span>
      <?php else: ?>
        <span style="flex:1"><b><?= $e($d[0]) ?></b><small><?= $e($d[1]) ?></small>
        <input type="<?= $d[2] === 'rate' ? 'number' : 'text' ?>" name="sw[<?= $e($k) ?>]" value="<?= $e($v) ?>" <?= $d[2] === 'rate' ? 'min="0.6" max="1.3" step="0.05"' : 'pattern="[0-2][0-9]:[0-5][0-9]" inputmode="numeric"' ?> <?= $mayAct ? '' : 'disabled' ?>></span>
      <?php endif; ?>
    </label>
  <?php endforeach; ?>
  </div>
  <?php if ($mayAct): ?><p style="margin:12px 0 0"><button class="btn" type="submit">💾 Save</button></p><?php endif; ?>
</form>

<div class="vr-sec" id="vrDevice">
  <h3>📱 यो फोन · This phone</h3>
  <p style="margin:0 0 8px;font-size:13.5px" id="vrVoice">…</p>
  <div class="vr-btns">
    <button type="button" class="btn ghost" data-dev="shg:vr:on">ग्राहक आवाज · Customer voice</button>
    <button type="button" class="btn ghost" data-dev="shg:vr:staff">स्टाफ आवाज · Staff voice</button>
    <button type="button" class="btn ghost" id="vrUnmute">🔔 चुप हटाउनुहोस् · Unmute</button>
  </div>
</div>

<div class="vr-sec">
  <h3>🔢 संख्या र समय जाँच · Numbers and times</h3>
  <div class="vr-btns">
    <input type="text" id="vrTime" value="07:30" inputmode="numeric" style="min-height:44px;width:110px" aria-label="HH:MM">
    <button type="button" class="btn ghost" id="vrTimeNe">🔊 नेपाली</button>
    <button type="button" class="btn ghost" id="vrTimeHi">🔊 हिन्दी</button>
  </div>
  <p style="margin:8px 0 0;font-size:13.5px" id="vrTimeOut"></p>
</div>

<div class="vr-sec">
  <h3>🧳 ग्राहकका वाक्य · Customer lines <small style="font-weight:400;color:var(--mut)">(नमुना: सुरत, बिहान ७:३० — not a real ticket)</small></h3>
  <ul class="vr-list" id="vrCust"><li><p>…</p></li></ul>
</div>

<div class="vr-sec">
  <h3>🔔 स्टाफका वाक्य · Staff lines</h3>
  <ul class="vr-list" id="vrStaff"><li><p>…</p></li></ul>
</div>

<script defer src="<?= $e(admin_asset_url('assets/js/voice-pick.js')) ?>"></script><?php /* voice1: female voice chooser, before the speaker */ ?>
<script defer src="<?= $e($coreUrl) ?>" data-cfg="<?= $e((string) json_encode(['on' => 1, 'qf' => $cfg['qf'], 'qt' => $cfg['qt'], 'rate' => $cfg['rate']])) ?>"></script>
<script defer src="<?= $e(admin_asset_url('assets/js/39-voice-remind.js')) ?>" data-preview="1"></script>
<script defer src="<?= $e(admin_asset_url('assets/js/admin-voice.js')) ?>" data-preview="1"></script>
<script>
document.addEventListener('DOMContentLoaded', function () {
  var V = window.SHGVoice, CL = window.SHGVoiceLines, SL = window.SHGVoiceStaffLines;
  var $ = function (id) { return document.getElementById(id); };
  if (!V) { $('vrVoice').textContent = 'Voice script did not load.'; return; }
  function lsGet(k) { try { return localStorage.getItem(k); } catch (e) { return null; } }
  function lsSet(k, v) { try { localStorage.setItem(k, v); } catch (e) {} }
  /* tests always speak: a tap is the permission, quiet hours and mute do not apply */
  function hear(text, lang) { var r = V.say(text, { lang: lang, force: true }); if (r === 'novoice') { V.card({ title: '🔊 बोल्ने सहायक', text: text, sub: 'यो फोनमा यो भाषाको आवाज छैन — लेखेर देखाइयो, घण्टी बज्यो।' }); } }
  function btn(label, fn) { var b = document.createElement('button'); b.type = 'button'; b.className = 'btn ghost'; b.textContent = label; b.addEventListener('click', fn); return b; }

  function voiceLine() {
    var ne = V.pick('ne'), hi = V.pick('hi'), VP = window.SHGVoicePick;
    /* voice1: say whether the chosen voice is a woman's (voice-pick.js prefers one) */
    var who = function (v) { return v.name + (VP && VP.female(v) ? ' 👩 (महिला आवाज)' : ''); };
    $('vrVoice').textContent = !V.tts ? '❌ यो ब्राउजरले बोल्न सक्दैन — सन्देश + घण्टी मात्र।'
      : (ne && /^ne/i.test(ne.lang) ? '✅ नेपाली आवाज: ' + who(ne) : (ne || hi ? '🟡 नेपाली आवाज छैन — हिन्दी आवाजले नेपाली पढ्छ: ' + who(ne || hi) : '❌ नेपाली/हिन्दी आवाज छैन — सन्देश लेखेर देखाइन्छ र घण्टी बज्छ।'))
      + (V.muted() ? ' · 🔕 चुप गरिएको' : '');
    var bs = document.querySelectorAll('[data-dev]');
    for (var i = 0; i < bs.length; i++) {
      var k = bs[i].getAttribute('data-dev'), on = lsGet(k) === '1';
      bs[i].textContent = (k === 'shg:vr:on' ? 'ग्राहक आवाज · Customer voice' : 'स्टाफ आवाज · Staff voice') + (on ? ': ✅ खुला' : ': बन्द');
    }
  }
  voiceLine();
  try { speechSynthesis.addEventListener('voiceschanged', voiceLine); } catch (e) {}
  var ds = document.querySelectorAll('[data-dev]');
  for (var i = 0; i < ds.length; i++) {
    ds[i].addEventListener('click', function () { var k = this.getAttribute('data-dev'); lsSet(k, lsGet(k) === '1' ? '0' : '1'); V.prime(); voiceLine(); });
  }
  $('vrUnmute').addEventListener('click', function () { V.mute(0); voiceLine(); });

  function sayTime(lang) {
    var t = $('vrTime').value, w = V.time(t, lang);
    $('vrTimeOut').textContent = w ? V.timeShown(t, lang) + ' → ' + w + ' · ' + V.dur(90, lang) + ' · टिकट …4207 → ' + V.pnrTail('SHG4207', lang) : 'HH:MM';
    if (w) hear(w, lang);
  }
  $('vrTimeNe').addEventListener('click', function () { sayTime('ne'); });
  $('vrTimeHi').addEventListener('click', function () { sayTime('hi'); });

  /* sample values only - never a real passenger */
  var SAMPLE = { stop: 'सुरत', t: '07:30', d: 1, late: 45, text: 'खाना बिसौनी — ३० मिनेट', basis: 'timetable' };
  var MIN = { reminder_2h: 120, jn_board_1h: 60, bus_near_15: 15, bus_near_5: 5, pickup_call: 30, pay_due: 25 };
  if (CL) {
    var ul = $('vrCust'); ul.textContent = '';
    Object.keys(CL.P.ne).forEach(function (ev) {
      if (!/^[a-z0-9_]+$/.test(ev) || typeof CL.P.ne[ev] !== 'string' || /^(tt|stop|some|welcome|ann)$/.test(ev)) return;
      var v = {}; for (var k in SAMPLE) v[k] = SAMPLE[k];
      if (MIN[ev]) v.min = MIN[ev];
      if (ev === 'pay_due') { v.t = '10:30'; v.d = 0; }
      var ne = CL.line(ev, v, 'ne'), hi = CL.line(ev, v, 'hi');
      if (!ne) return;
      var li = document.createElement('li'), c = document.createElement('code'), p1 = document.createElement('p'), p2 = document.createElement('p'), row = document.createElement('div');
      c.textContent = ev; p1.textContent = ne.show; p2.textContent = hi ? hi.show : ''; row.className = 'vr-btns';
      row.appendChild(btn('🔊 सुन्नुहोस् (नेपाली)', function () { hear(ne.say, 'ne'); }));
      if (hi) row.appendChild(btn('🔊 सुनिए (हिन्दी)', function () { hear(hi.say, 'hi'); }));
      li.appendChild(c); li.appendChild(p1); li.appendChild(p2); li.appendChild(row); ul.appendChild(li);
    });
    var ann = CL.line('jn_ann_custom', { text: SAMPLE.text }, 'ne', SAMPLE.text);
    if (ann) { var li2 = document.createElement('li'), p3 = document.createElement('p'); p3.textContent = ann.show; li2.appendChild(p3); li2.appendChild(btn('🔊 सुन्नुहोस्', function () { hear(ann.say, 'ne'); })); ul.appendChild(li2); }
  }
  if (SL) {
    var us = $('vrStaff'); us.textContent = '';
    Object.keys(SL).forEach(function (ev) {
      var L = SL[ev], li = document.createElement('li'), c = document.createElement('code'), p = document.createElement('p'), row = document.createElement('div');
      var full = L[0] + (/ticket$|^new_booking$/.test(ev) ? ' अन्तिम अङ्क ' + V.pnrTail('4207', 'ne') + '।' : '');
      c.textContent = ev + (L[2] ? ' · urgent' : ''); p.textContent = full + '  /  ' + L[1]; row.className = 'vr-btns';
      row.appendChild(btn('🔊 सुन्नुहोस्', function () { hear(full, 'ne'); }));
      row.appendChild(btn('🔊 छोटो · short', function () { hear(L[1], 'ne'); }));
      li.appendChild(c); li.appendChild(p); li.appendChild(row); us.appendChild(li);
    });
  }
});
</script>
<?php admin_footer(); ?>
