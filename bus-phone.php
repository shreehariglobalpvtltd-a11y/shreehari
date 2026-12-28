<?php
/**
 * bus-phone.php?id=&e=&sig= - the bus's phone with no app at all (st1, 28 Dec 2026, owner: "admin le euta mobile ma link attach gareko,
 * tyahiko GPS dekhairahos, 48 ghanta samma"). The office sends this signed link (GpsLoggerProfile, 24 h to OPEN it); the page then sends
 * the phone's place to /api/gps.php every few seconds for as long as it stays open, also after the link itself has run out, until the
 * office takes the phone off the bus (admin/gps-center.php, "छुटाउने") or the person here presses stop.
 *
 * A web page can only do this with the screen on: it keeps the screen awake and says so. With the screen off the phone needs the app
 * (owntracks-setup.php / bus-phone-setup.php, the same signed link), offered at the bottom.
 */
declare(strict_types=1);
require_once __DIR__ . '/includes/bootstrap.php';
require_once INCLUDE_PATH . '/gpsloggerprofile.php';
header('Cache-Control: no-store, private');
header('Referrer-Policy: no-referrer');
header('X-Robots-Tag: noindex, nofollow');
Security::requireRateLimit('bus_phone', Security::clientIp(), 60, 300);
if (session_status() === PHP_SESSION_ACTIVE) { session_write_close(); }
$t = GpsLoggerProfile::authorizedTracker($_GET);
$q = $t !== null ? http_build_query(['id' => (int) $_GET['id'], 'e' => (int) $_GET['e'], 'sig' => (string) $_GET['sig']]) : '';
$boot = $t !== null ? ['uid' => (string) $t['device_uid'], 'bus' => (string) $t['bus_number'], 'tid' => (int) $t['id']] : null;
$asked = is_scalar($_GET['id'] ?? null) ? (int) $_GET['id'] : 0;
?><!doctype html>
<html lang="ne"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width,initial-scale=1"><meta name="theme-color" content="#0A2A5E"><title>बसको फोन · S Hari Global</title>
<style>*{box-sizing:border-box}[hidden]{display:none!important}body{margin:0;background:#0A2A5E;color:#fff;font:18px/1.5 system-ui,"Noto Sans Devanagari","Nirmala UI",sans-serif;text-align:center}main{max-width:520px;margin:0 auto;padding:22px 16px 40px}h1{font-size:34px;margin:4px 0}
.st{border-radius:20px;padding:22px 14px;margin:16px 0;background:#5B6B87;font-weight:800;font-size:22px}.st.ok{background:#0B7A3B}.st.no{background:#9E1C14}.st small{display:block;font-weight:500;font-size:16px}
button,a.b{display:block;width:100%;min-height:62px;border:0;border-radius:16px;font:800 20px/1.3 inherit;font-family:inherit;margin:12px 0;padding:16px 10px;background:#DD5F06;color:#fff;text-decoration:none}button.w,a.w{background:transparent;border:2px solid #fff;font-size:17px;min-height:52px}p{margin:8px 0}</style></head><body><main>
<p>S HARI GLOBAL · बसको फोन</p><h1 id="bus"></h1>
<div id="st" class="st" role="status" aria-live="polite">तयार</div>
<button type="button" id="on">📍 यो बसमा जोड्ने · Start</button>
<p id="tip" hidden>🔆 यो पाना खुला राख्नुहोस् र फोन charger मा राख्नुहोस्।<br>Keep this page open and the phone on charge.</p>
<button type="button" id="off" class="w" hidden>✋ बन्द गर्ने · Stop</button>
<?php if ($q !== ''): ?><p style="margin-top:26px">फोनको screen बन्द भए पनि चलाउन:</p><a class="b w" href="/owntracks-setup.php?<?= Security::e($q) ?>">📱 App बाट जोड्ने (OwnTracks)</a><?php endif; ?>
</main><script>
(function () {
  'use strict';
  var B = <?= json_encode($boot, JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT | JSON_UNESCAPED_UNICODE) ?>, ASKED = <?= $asked ?>, KEY = 'shg:busphone', $ = function (i) { return document.getElementById(i); };
  /* the bus this phone was given stays known here: the link runs out in a day, the journey does not */
  try { if (B) { var o = JSON.parse(localStorage.getItem(KEY) || 'null'); if (o && o.uid === B.uid) B.run = o.run; } else { B = JSON.parse(localStorage.getItem(KEY) || 'null'); if (B && ASKED && B.tid !== ASKED) B = null; } }      // another bus's old link is never answered with this phone's last bus
  catch (e) { /* private mode */ }
  function st(t, s, c) { $('st').className = 'st ' + (c || ''); $('st').textContent = t; if (s) { var m = document.createElement('small'); m.textContent = s; $('st').append(m); } }
  if (!B || !B.uid) { st('यो लिङ्क सकियो', 'अफिसबाट नयाँ लिङ्क लिनुहोस् · Ask the office for a new link', 'no'); $('on').hidden = true; return; }
  $('bus').textContent = '🚌 ' + B.bus;
  var id = null, lock = null, last = 0, queue = [], sending = false, okAt = 0, batt = null, ended = false, drain = 0, waitTo = 0, acc = 0;
  function mine() { try { var o = JSON.parse(localStorage.getItem(KEY) || 'null'); return !o || o.uid === B.uid; } catch (e) { return true; } }
  /* starting takes the phone for this bus; stopping writes only over its own bus, never over one given in another tab */
  function keep(r) { B.run = r; if (!r && !mine()) return; try { localStorage.setItem(KEY, JSON.stringify(B)); } catch (e) { /* private mode */ } }
  function awake() { if (navigator.wakeLock && document.visibilityState === 'visible' && id !== null) navigator.wakeLock.request('screen').then(function (l) { lock = l; }, function () {}); }
  if (navigator.getBattery) navigator.getBattery().then(function (b) { batt = b; }, function () {});
  function flush() {
    if (sending || !queue.length || Date.now() < waitTo) return; clearTimeout(drain); drain = 0; sending = true; var p = queue[0], a = new AbortController(), t = setTimeout(function () { a.abort(); }, 15000);
    fetch('/api/gps.php', { method: 'POST', credentials: 'omit', cache: 'no-store', signal: a.signal, headers: { 'Content-Type': 'application/x-www-form-urlencoded' }, body: new URLSearchParams(p) }).then(function (r) {
      clearTimeout(t); sending = false;
      if (r.status === 403) { queue = []; stop(); ended = true; keep(0); $('on').hidden = true; return st('अफिसले यो फोन छुटायो', 'यो फोन अब बसको ठाउँ पठाउँदैन · Taken off by the office', 'no'); }
      if (r.ok || r.status === 400) { queue.shift(); if (r.ok) { okAt = Date.now(); if (id !== null) show(); } if (queue.length) drain = setTimeout(flush, 600); } else if (r.status === 429) waitTo = Date.now() + 61000;      // a refused point is dropped, a dead zone keeps them
    }, function () { clearTimeout(t); sending = false; show(); });
  }
  function show() {
    if (id === null || ended) return; var s = okAt ? Math.round((Date.now() - okAt) / 1000) : -1; if (acc > 100 && s >= 0 && s < 90) return st('⚠️ ठाउँ ठ्याक्क आएन', 'Settings मा Location → Precise खोल्नुहोस्, फोन झ्याल नजिक राख्नुहोस् · Turn on Precise location (' + acc + ' m)', 'no');
    if (s >= 0 && s < 90) st('✅ चलिरहेको छ', 'बसको ठाउँ सबैलाई देखिन्छ · Sent ' + s + ' s ago', 'ok'); else st('⏳ ' + (navigator.onLine === false ? 'नेट छैन' : 'ठाउँ खोज्दैछ'), queue.length ? queue.length + ' ठाउँ नेट आएपछि जान्छ · waiting for internet' : 'आकाश देखिने ठाउँमा राख्नुहोस् · Waiting for GPS');
  }
  function got(p) {
    var c = p.coords, now = Date.now(); if (now - last < 10000) return; last = now; acc = Math.round(c.accuracy || 0);
    var x = { id: B.uid, lat: c.latitude.toFixed(6), lon: c.longitude.toFixed(6), timestamp: Math.round(p.timestamp / 1000), accuracy: Math.round(c.accuracy || 0) }; if (c.speed !== null && c.speed >= 0) x.speed = (c.speed * 1.943844).toFixed(1); if (c.heading !== null && !isNaN(c.heading)) x.bearing = Math.round(c.heading); if (batt) x.batt = Math.round(batt.level * 100);
    queue.push(x); if (queue.length > 400) queue.splice(1, 1); flush();
  }
  function bad(e) { if (e.code === 1) { stop(); keep(0); st('Location को अनुमति दिनुहोस्', 'फोनको Settings मा Location खोलेर फेरि थिच्नुहोस् · Allow location', 'no'); } else show(); }
  function start() { if (id !== null) return; if (!navigator.geolocation) return st('यो फोनमा GPS छैन', '', 'no'); id = navigator.geolocation.watchPosition(got, bad, { enableHighAccuracy: true, maximumAge: 5000, timeout: 60000 }); keep(1); $('on').hidden = true; $('off').hidden = $('tip').hidden = false; awake(); show(); }
  function stop() { if (id !== null) navigator.geolocation.clearWatch(id); id = null; if (lock) lock.release().catch(function () {}); lock = null; $('on').hidden = false; $('off').hidden = $('tip').hidden = true; }
  $('on').onclick = start; $('off').onclick = function () { stop(); keep(0); st('बन्द छ', 'फेरि चलाउन माथिको बटन थिच्नुहोस् · Stopped'); };
  document.addEventListener('visibilitychange', function () { if (document.visibilityState === 'visible') { awake(); flush(); } }); addEventListener('online', flush);
  /* the phone was given to another bus in another tab: this one lets go */
  addEventListener('storage', function (e) { if (e.key === KEY && !mine() && id !== null) { stop(); queue = []; ended = true; $('on').hidden = true; st('यो फोन अब अर्को बसको हो', 'यो पाना बन्द गर्नुहोस् · This phone now belongs to another bus', 'no'); } });
  setInterval(function () { show(); if (!drain) flush(); }, 5000); if (B.run) start();
})();
</script></body></html>
