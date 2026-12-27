<?php
/**
 * =====================================================================
 *  driver/ - SHG Driver app (20 Oct 2026).
 *
 *  The phone in the driver's cabin: sign in once (mobile + PIN from the
 *  office), tap START TRIP on today's bus, and the coach's position goes to
 *  api/driver.php every live_ping_sec seconds - into live_trips for the
 *  office Live Map, the passenger's track page and the "bus is near"
 *  WhatsApp (includes/livetrips.php, EtaAlerts::fixForTrip).
 *
 *  Built for the road, not for looks:
 *    - no map on this screen: the GPS is the only battery cost
 *    - every fix is queued in IndexedDB first and sent oldest-first, so a
 *      dead zone near the border loses nothing - it arrives late, in order
 *    - a screen wake lock keeps the GPS alive (a web page gets no GPS once
 *      the screen is off). The screen tells the driver to keep the phone on
 *      the charger, and says how long tracking was paused if it ever was.
 *
 *  15 Nov 2026 (SHARI NAV driver actions, includes/tripevents.php):
 *    - buttons on the trip screen: "Stop pugyo", "Dhilo", "Bus bigriyo",
 *      rest start / end and a red SOS behind a confirm step. Each tap is
 *      queued like a GPS fix (localStorage) and sent with the phone's last
 *      position; SOS / breakdown reach the owner and the office at once.
 *    - the passengers by pickup (seat, first name, call, boarded tick)
 *    - "Google Maps ma kholnu": directions through the stops still ahead
 *    - continuous-driving timer (4 h gentle, 5 h strong), speed warning
 *      above driver_speed_warn_kmh, low-battery banner; the battery level
 *      rides on each GPS ping. The page is already dark, day and night,
 *      so there is no separate night style.
 *
 *  Static page (no database on load) so the service worker can open it
 *  with no network at all.
 * ===================================================================== */
declare(strict_types=1);
header('Content-Type: text/html; charset=utf-8');
header('Cache-Control: no-cache');
header('X-Content-Type-Options: nosniff');
header('Referrer-Policy: same-origin');
header('Permissions-Policy: geolocation=(self), camera=(self)');   // tkt: the camera scans tickets at boarding
/* acct1 (owner 1 Dec 2026): बस कर्मचारीका मुख्य नियम on the crew's own phone. This page stays database-free
   (offline via the service worker): CompanyRules without Settings / Database gives the poster's own words. */
$crewRules = '';
try {
    if (!defined('SHG_APP')) { define('SHG_APP', true); }
    require_once dirname(__DIR__) . '/includes/companyrules.php';
    $crewRules = CompanyRules::card('crew', false, 'dark');
} catch (Throwable $e) {
    $crewRules = '';
}
?><!doctype html>
<html lang="hi">
<head>
<meta charset="utf-8">
<meta name="viewport" content="width=device-width, initial-scale=1, viewport-fit=cover">
<meta name="theme-color" content="#08122A">
<meta name="robots" content="noindex">
<title>SHG Driver</title>
<link rel="manifest" href="/driver/manifest.php">
<link rel="icon" href="/assets/img/icon-192.png">
<link rel="apple-touch-icon" href="/assets/img/apple-touch-icon.png">
<style>
:root{--bg:#08122A;--card:#0F1C3A;--line:#22345C;--ink:#EEF1F8;--mut:#9BA7C0;--gold:#E3BE4F;--go:#1FA463;--go2:#168A52;--stop:#D9452B;--warn:#F2C35A;--bad:#FF7A6B;color-scheme:dark}
*{box-sizing:border-box}
html,body{margin:0;background:var(--bg);color:var(--ink);font:16px/1.45 system-ui,-apple-system,"Segoe UI",Roboto,sans-serif;-webkit-tap-highlight-color:transparent}
body{padding:max(14px,env(safe-area-inset-top)) max(16px,env(safe-area-inset-right)) max(18px,env(safe-area-inset-bottom)) max(16px,env(safe-area-inset-left));min-height:100vh;display:flex;flex-direction:column;gap:14px}
header{display:flex;align-items:center;gap:10px}
header img{width:34px;height:34px;border-radius:9px}
header b{font-size:17px}
header small{display:block;color:var(--mut);font-size:12.5px}
header .who{margin-left:auto;text-align:right;font-size:12.5px;color:var(--mut)}
header .who button{background:none;border:0;color:var(--gold);font:inherit;padding:2px 0;cursor:pointer}
/* 14 Nov 2026 (staff 360px audit): Sign out was a 22px line of text - 40px to tap */
header .who button{min-height:40px;padding:0 0 0 12px}
.card{background:var(--card);border:1px solid var(--line);border-radius:16px;padding:16px}
h1{font-size:20px;margin:0 0 4px}
p{margin:6px 0}
.mut{color:var(--mut);font-size:14px}
label{display:block;font-size:14px;color:var(--mut);margin:12px 0 6px}
input{width:100%;font:600 20px/1.2 system-ui,sans-serif;padding:14px;border-radius:12px;border:1px solid var(--line);background:#0A1530;color:var(--ink);letter-spacing:.04em}
input:focus{outline:2px solid var(--gold);outline-offset:1px}
.btn{display:block;width:100%;border:0;border-radius:14px;padding:16px;font:700 18px/1.2 system-ui,sans-serif;color:#fff;background:#2B4C8C;cursor:pointer;margin-top:14px}
.btn:disabled{opacity:.5}
.btn.go{background:linear-gradient(180deg,var(--go),var(--go2));font-size:24px;padding:26px 16px}
.btn small{display:block;font-weight:500;font-size:14px;opacity:.9;margin-top:4px}
.trip{display:block;width:100%;text-align:left;background:#0A1530;border:1px solid var(--line);border-radius:14px;padding:14px;color:var(--ink);font:inherit;margin-top:10px;cursor:pointer}
.trip b{font-size:17px}
.trip .m{color:var(--mut);font-size:14px;margin-top:2px}
.trip.on{border-color:var(--go);box-shadow:0 0 0 2px rgba(31,164,99,.35)}
.err{color:var(--bad);font-weight:600;min-height:1.4em;margin-top:10px}
.big{font-size:30px;font-weight:800;letter-spacing:-.01em}
.row{display:grid;grid-template-columns:1fr 1fr;gap:10px;margin-top:12px}
.stat{background:#0A1530;border:1px solid var(--line);border-radius:12px;padding:10px 12px;min-width:0}
.stat span{display:block;color:var(--mut);font-size:12.5px}
.stat b{font-size:19px;font-variant-numeric:tabular-nums;display:block;overflow:hidden;text-overflow:ellipsis;white-space:nowrap}
.dot{display:inline-block;width:12px;height:12px;border-radius:50%;background:var(--mut);margin-right:8px;vertical-align:middle}
.dot.ok{background:var(--go);box-shadow:0 0 0 4px rgba(31,164,99,.25)}
.dot.warn{background:var(--warn)}
.dot.bad{background:var(--bad)}
.note{border-left:3px solid var(--warn);padding:8px 12px;background:#14203F;border-radius:0 10px 10px 0;font-size:14px}
.end{position:relative;overflow:hidden;background:var(--stop);margin-top:auto;user-select:none;-webkit-user-select:none;touch-action:none}
.end i{position:absolute;inset:0;width:0;background:rgba(0,0,0,.28);transition:width .1s linear}
.end span{position:relative}
/* 15 Nov 2026: trip-screen buttons, banners, passengers, sheets (every target >= 44px, fits 360px) */
.acts{display:grid;grid-template-columns:1fr 1fr;gap:10px}
.act{min-height:60px;border:1px solid var(--line);border-radius:14px;background:#13254A;color:var(--ink);font:700 16px/1.2 system-ui,sans-serif;padding:10px 8px;cursor:pointer;min-width:0}
.act small{display:block;font-weight:500;font-size:12.5px;color:var(--mut);margin-top:3px}
.act.on{border-color:var(--gold);background:#2A2410}
.btn.nav{background:#1A73E8;text-decoration:none;text-align:center}
.btn.sos{background:linear-gradient(180deg,#E5352B,#B71C1C);font-size:26px;letter-spacing:.08em;padding:18px 16px;min-height:72px}
.btn.sos small{letter-spacing:0}
.btn.warnb{background:#B8641A}
.btn.ghost{background:transparent;border:1px solid var(--line);color:var(--ink)}
.btn.call2{background:#163A2A;color:#BFF5D6;text-decoration:none;text-align:center}
.ban{border-radius:12px;padding:12px 14px;font-weight:700;font-size:15px}
.ban+.ban{margin-top:10px}
.ban.warn{background:#3A2F0B;border:1px solid var(--warn);color:#FFE6A3}
.ban.bad{background:#3B1212;border:1px solid var(--bad);color:#FFD2CC}
#rBanners:empty{display:none}
.mf summary{min-height:44px;cursor:pointer;font-weight:700;display:flex;flex-wrap:wrap;align-items:center;gap:4px 10px;list-style:none}
.mf summary::-webkit-details-marker{display:none}
.mf summary::before{content:'▸';color:var(--gold)}
.mf[open] summary::before{content:'▾'}
.mf h3{font-size:14px;color:var(--gold);margin:16px 0 4px}
.pax{display:grid;grid-template-columns:46px minmax(0,1fr) auto 44px;gap:8px;align-items:center;padding:4px 0;border-top:1px solid var(--line);min-height:52px}
.pax .seat{font-weight:800;font-variant-numeric:tabular-nums}
.pax-em{display:flex;align-items:center;justify-content:space-between;gap:8px;padding:0 0 6px 54px;font-size:12.5px;color:var(--warn)}
.pax-em span{overflow:hidden;text-overflow:ellipsis;white-space:nowrap;min-width:0}
.pax-em a.call{width:44px;height:44px;display:inline-flex;align-items:center;justify-content:center;border-radius:12px;background:#3A1616;color:#F5BFBF;text-decoration:none;font-size:18px;flex:none}
.pax .nm{overflow:hidden;text-overflow:ellipsis;white-space:nowrap}
.pax .tag{font-size:11.5px;color:var(--warn);margin-left:6px;font-weight:700}
.pax a.call{width:44px;height:44px;display:inline-flex;align-items:center;justify-content:center;border-radius:12px;background:#163A2A;color:#BFF5D6;text-decoration:none;font-size:18px}
.mf-scan{width:100%;margin:8px 0}
.pax.sub{border-top:0}
.pax-do{display:flex;gap:8px;padding:0 0 8px 54px}
.pax-do button{flex:1;min-height:48px;border-radius:12px;border:0;font:700 14px/1.2 inherit;font-family:inherit;cursor:pointer}
.pax-do .yes{background:#1E7A46;color:#fff}.pax-do .no{background:#3A2A16;color:#FFD9A8}
.pax-do .undo{background:transparent;color:inherit;border:1px solid var(--line)}
.pax button.tick{min-width:44px;min-height:44px;padding:4px 10px;border-radius:12px;border:1px solid var(--line);background:transparent;font-family:inherit;cursor:pointer}
.mf-all{width:100%;min-height:52px;margin:4px 0 8px;border:0;border-radius:12px;background:#1E7A46;color:#fff;font:700 15px/1.25 inherit;font-family:inherit;cursor:pointer}
.scan-v{width:100%;max-height:48vh;border-radius:12px;background:#000;display:block;object-fit:cover}
.scan-r{margin:8px 0;padding:14px;border-radius:12px;font-weight:800;font-size:20px;text-align:center;border:1px solid var(--line)}
.scan-r.ok{background:#1E7A46;color:#fff}.scan-r.no{background:#B3261E;color:#fff}
.scan-i{width:100%;min-height:52px;border-radius:12px;border:1px solid var(--line);padding:0 12px;font-size:17px;margin:10px 0}
/* bc1 (27 Dec 2026): the 4-digit boarding number, the passenger's card, what is still to collect */
.code-i{width:100%;height:84px;border-radius:14px;border:2px solid var(--line);background:#fff;color:#0B1220;text-align:center;font:800 48px/1 system-ui,sans-serif;letter-spacing:14px;padding:0 0 0 14px;margin:8px 0}
.code-c{border:1px solid var(--line);border-radius:14px;padding:12px 14px;margin:8px 0}
.code-c .top{display:flex;justify-content:space-between;gap:10px;align-items:baseline}
.code-c .top b{font-size:22px;line-height:1.2;overflow-wrap:anywhere}.code-c .top b+b{font-size:26px;white-space:nowrap}
.code-c .r{display:flex;justify-content:space-between;gap:12px;padding:7px 0 0;font-size:16px}.code-c .r span{color:var(--mut)}.code-c .r b,.code-c .r a{text-align:right;color:inherit;font-weight:700}
.code-c .pay{margin-top:10px;padding:10px;border-radius:10px;text-align:center;font-weight:800;font-size:18px;background:#1E7A46;color:#fff}.code-c .pay.owe{background:#FFC24B;color:#221500}
.pax-i{padding:0 0 6px 54px;font-size:13.5px;line-height:1.35;color:var(--mut)}.pax-i b{color:#7FE0A8}.pax-i b.owe{color:var(--warn)}
.mf-sum{display:grid;grid-template-columns:repeat(3,1fr);gap:8px;margin:8px 0}.mf-sum div{border:1px solid var(--line);border-radius:12px;padding:8px 6px;text-align:center;font-size:12px;color:var(--mut)}.mf-sum b{display:block;font-size:18px;color:var(--ink,#fff)}
.tick{font-size:13px;font-weight:700;color:var(--go)}
.left{font-size:13px;color:var(--mut)}
.sheet{position:fixed;inset:0;background:rgba(3,8,20,.72);display:flex;align-items:flex-end;justify-content:center;z-index:20}
.sheet .box{background:var(--card);border:1px solid var(--line);border-radius:18px 18px 0 0;width:100%;max-width:560px;max-height:88vh;overflow:auto;padding:18px 16px max(18px,env(safe-area-inset-bottom))}
.sheet h2{font-size:19px;margin:0 0 6px}
.chips{display:flex;flex-wrap:wrap;gap:8px;margin-top:4px}
.chip{min-height:44px;padding:0 14px;border-radius:22px;border:1px solid var(--line);background:#0A1530;color:var(--ink);font:600 15px system-ui,sans-serif;cursor:pointer}
.chip.on{border-color:var(--gold);background:#2A2410}
.sheet input{font-size:17px;letter-spacing:0;margin-top:10px}
.stopb{display:block;width:100%;text-align:left;min-height:52px;background:#0A1530;border:1px solid var(--line);border-radius:12px;padding:10px 12px;color:var(--ink);font:inherit;margin-top:8px;cursor:pointer}
.stopb small{display:block;color:var(--mut);font-size:13px}
.stopb.past{opacity:.55}
.stopb.next{border-color:var(--go);box-shadow:0 0 0 2px rgba(31,164,99,.35)}
.toast{position:fixed;left:16px;right:16px;bottom:max(16px,env(safe-area-inset-bottom));z-index:30;background:#14324F;border:1px solid #2F5F8F;color:var(--ink);border-radius:12px;padding:12px 14px;font-weight:600;box-shadow:0 8px 24px rgba(0,0,0,.4)}
.toast.bad{background:#3B1212;border-color:var(--bad)}
[hidden]{display:none!important}
</style>
</head>
<body>
<?php require_once dirname(__DIR__) . '/includes/bootflags.php'; echo BootFlags::html('S Hari Driver', true, 'shgDrv:trip'); /* app1226: Nepal + India flags when the app opens */ ?>
<header>
  <img src="/assets/img/icon-192.png" alt="">
  <div><b>SHG Driver</b><small>S Hari Global · बस लोकेशन</small></div>
  <div class="who" id="who" hidden><span id="whoName"></span><br><button type="button" id="logout">Sign out · लॉग आउट</button></div>
</header>

<!-- 1. Sign in -->
<section class="card" id="vLogin" hidden>
  <h1>Sign in · लॉग इन</h1>
  <p class="mut">मोबाइल नम्बर वा चालक नम्बर, र पासवर्ड वा PIN (कार्यालयले दिएको) · Mobile or driver number, and your password or PIN.</p>
  <form id="fLogin" autocomplete="off">
    <label for="phone">मोबाइल वा नम्बर · Mobile or number</label>
    <input id="phone" type="tel" inputmode="numeric" maxlength="15" required>
    <label for="pin">पासवर्ड / PIN · Password or PIN</label>
    <input id="pin" type="password" maxlength="64" required autocomplete="current-password">
    <button class="btn" type="submit" id="bLogin">Sign in · लॉग इन</button>
    <div class="err" id="eLogin" role="alert"></div>
  </form>
  <!-- app1226: the app keeps the GPS on with the screen off; the page cannot -->
  <p class="mut" style="margin-top:14px">📱 स्क्रिन बन्द हुँदा पनि लोकेसन पठाउन app राख्नुहोस् · With the screen off, use the app:</p>
  <a class="btn ghost" href="/downloads/S-Hari-Driver.apk" download style="text-align:center;text-decoration:none">🚌 S Hari Driver app</a>
</section>

<!-- pro1 (24 Dec 2026): the office's messages to this crew (crew_alerts) - only the Android app showed them -->
<div id="crewMsgs" aria-live="assertive"></div>

<!-- 2. Pick today's bus -->
<section class="card" id="vPick" hidden>
  <h1 id="pickT">Which bus are you driving? · कौन सी बस?</h1>
  <p class="mut">Tap your bus, then START TRIP. · अपनी बस चुनें, फिर START TRIP दबाएं।</p>
  <p class="note" id="gpsWhy">📍 लोकेसन अनुमति माग्दा <b>Allow / अनुमति दिनुहोस्</b> थिच्नुहोस्। बस कहाँ पुग्यो भनेर अफिस र टिकट भएका यात्रुले मात्र देख्छन् — यात्रा सकिएपछि END TRIP थिच्नुहोस्, त्यसपछि लोकेसन जाँदैन। · Allow location when asked: only the office and this bus's passengers see where the bus is, and only until END TRIP.</p>
  <div id="tripList"></div>
  <button class="btn go" type="button" id="bStart" disabled>START TRIP<small>यात्रा शुरू करें</small></button>
  <div class="err" id="ePick" role="alert"></div>
  <button type="button" class="btn sos" id="aSos0" style="margin-top:12px">SOS<small>आपतकाल · Emergency</small></button>
  <?= $crewRules ?>
</section>

<!-- 3. Trip running -->
<section id="vRun" hidden style="display:flex;flex-direction:column;gap:14px;flex:1">
  <div class="card">
    <div class="mut" id="rRoute"></div>
    <div class="big" id="rState"><span class="dot" id="rDot"></span>Starting GPS…</div>
    <div class="row">
      <div class="stat"><span>Speed · गति</span><b id="rSpeed">–</b></div>
      <div class="stat"><span>GPS accuracy · सटीकता</span><b id="rAcc">–</b></div>
      <div class="stat"><span>Last sent · भेजा</span><b id="rSent">–</b></div>
      <div class="stat"><span>Waiting to send · बाकी</span><b id="rQueue">0</b></div>
      <div class="stat"><span id="rDriveL">Driving · लगातार ड्राइभ</span><b id="rDrive">–</b></div>
      <div class="stat" id="stNext" hidden><span>Next stop · अर्को स्टप</span><b id="rNext">–</b></div>
    </div>
  </div>
  <div id="rBanners" aria-live="polite"></div>
  <div class="card" id="rActs" hidden>
    <div class="acts">
      <button type="button" class="act" id="aStop">📍 स्टप पुग्यो<small>Stop reached</small></button>
      <button type="button" class="act" id="aDelay">⏱ ढिलो<small>Delay</small></button>
      <button type="button" class="act" id="aBreak">🛠 बस बिग्रियो<small>Breakdown</small></button>
      <button type="button" class="act" id="aRest">☕ आराम सुरु<small>Start rest</small></button>
    </div>
    <a class="btn nav" id="bMaps" href="#" target="_blank" rel="noopener" hidden>Google Maps मा खोल्नुहोस्<small>बाँकी स्टपहरू हुँदै · directions through the stops ahead</small></a>
    <p class="mut" id="mapsWhy" hidden>Maps खोल्दा यो app पछाडि जान्छ र लोकेसन रोकिन सक्छ — छिट्टै यहीँ फर्कनुहोस्। · Tracking may pause while Maps is in front: come back to this screen soon.</p>
    <button type="button" class="btn sos" id="aSos">SOS<small>आपतकाल · Emergency</small></button>
  </div>
  <button type="button" class="btn mf-scan" id="bCode" hidden>🔢 चढ्ने नम्बर हाल्नुहोस् · Boarding number</button>
  <button type="button" class="btn ghost mf-scan" id="bScan2" hidden>📷 टिकट स्क्यान · Scan ticket</button>
  <details class="card mf" id="rMf" hidden>
    <summary><span>यात्रु सूची · Passengers</span><span class="mut" id="mfTot"></span></summary>
    <button type="button" class="btn mf-scan" id="bScan">📷 टिकट स्क्यान · Scan ticket</button>
    <div id="mfList"></div>
  </details>
  <?= $crewRules ?>
  <div class="note" id="rNote">Keep this screen open and the phone on the charger. · यह स्क्रीन खुली रखें और फोन चार्जर पर लगाएं।</div>
  <div class="err" id="eRun" role="alert"></div>
  <button type="button" class="btn ghost" id="bWrong">↩ गलत बस परेछ · Wrong bus — go back</button>
  <button class="btn end" type="button" id="bEnd"><i id="endFill"></i><span>Hold to END TRIP · दबाकर रखें: यात्रा समाप्त</span></button>
</section>

<!-- one sheet for every button that needs a choice or a confirm -->
<div class="sheet" id="sheet" hidden role="dialog" aria-modal="true" aria-labelledby="shT">
  <div class="box">
    <h2 id="shT"></h2>
    <div id="shBody"></div>
    <div class="err" id="shErr" role="alert"></div>
    <button type="button" class="btn ghost" id="shClose">रद्द · Cancel</button>
  </div>
</div>
<div class="toast" id="toast" hidden role="status" aria-live="polite"></div>

<script>
(function () {
  'use strict';
  var API = '/api/driver.php';
  var K = { token: 'shgDrv:token', trip: 'shgDrv:trip', seq: 'shgDrv:seq', name: 'shgDrv:name', role: 'shgDrv:role',
            info: 'shgDrv:info', evq: 'shgDrv:evq', cfg: 'shgDrv:cfg', net: 'shgDrv:net' };
  /* 26 Nov 2026 (fx1): netTimeout = seconds before a stuck request is given up (server: driver_net_timeout_sec,
     0 = never), clockFix = correct the GPS times of a phone whose clock is wrong (driver_clock_fix_on), clk = how
     far this phone's clock is from the server's (ms, plus = ahead; null = not measured yet), batch = points per
     upload (halved when an upload fails, doubled when one gets through, 10..200). */
  var S = { netTimeout: 20, clockFix: true, clk: null, batch: 200,
            token: null, trip: null, pingSec: 15, pick: null, watchId: null, fix: null, lastRec: 0,
            lastSentAt: 0, sending: false, wake: null, hiddenAt: 0, timer: null, ending: false,
            cfg: {}, info: null, infoAt: 0, infoLoading: false, skew: 0, rest: null, batt: null, battInit: false,
            speedHits: 0, evSending: false, toastT: 0, sosT: 0, buzzHard: false, sheetAt: 0 };
  var $ = function (id) { return document.getElementById(id); };

  function lsGet(k) { try { return localStorage.getItem(k); } catch (e) { return null; } }
  function lsSet(k, v) { try { if (v == null) localStorage.removeItem(k); else localStorage.setItem(k, v); } catch (e) {} }
  function show(v) { var same = !$(v).hidden; ['vLogin', 'vPick', 'vRun'].forEach(function (id) { $(id).hidden = id !== v; }); $('who').hidden = v === 'vLogin'; if (v !== 'vRun' && !same) hideSheet(); }   // pro1: the same page drawn again never closes an open SOS sheet
  function el(tag, text) { var e = document.createElement(tag); if (text != null) e.textContent = text; return e; }

  /* ---------- queue: IndexedDB, memory if the browser refuses ---------- */
  var mem = [], dbp = null;
  function idb() {
    if (dbp) return dbp;
    dbp = new Promise(function (res) {
      try {
        var r = indexedDB.open('shg-driver', 1);
        r.onupgradeneeded = function () { r.result.createObjectStore('q', { keyPath: 'seq' }); };
        r.onsuccess = function () { res(r.result); };
        r.onerror = function () { res(null); };
      } catch (e) { res(null); }
    });
    return dbp;
  }
  function qPut(p) {
    return idb().then(function (db) {
      if (!db) { mem.push(p); return; }
      return new Promise(function (res) { var tx = db.transaction('q', 'readwrite'); tx.objectStore('q').put(p); tx.oncomplete = res; tx.onerror = function () { mem.push(p); res(); }; });
    });
  }
  function qAll() {
    return idb().then(function (db) {
      if (!db) return mem.slice();
      return new Promise(function (res) {
        var out = [], tx = db.transaction('q', 'readonly'), cur = tx.objectStore('q').openCursor();
        cur.onsuccess = function () { var c = cur.result; if (c) { out.push(c.value); c.continue(); } else res(out.concat(mem)); };
        cur.onerror = function () { res(mem.slice()); };
      });
    });
  }
  /* drop everything acknowledged for this trip, and anything left from another trip */
  function qDrop(tripId, ack) {
    mem = mem.filter(function (p) { return p.tripId === tripId && p.seq > ack; });
    return idb().then(function (db) {
      if (!db) return;
      return new Promise(function (res) {
        var tx = db.transaction('q', 'readwrite'), cur = tx.objectStore('q').openCursor();
        cur.onsuccess = function () { var c = cur.result; if (!c) return; if (c.value.tripId !== tripId || c.value.seq <= ack) c.delete(); c.continue(); };
        tx.oncomplete = res; tx.onerror = res;
      });
    });
  }

  function nextSeq() { var n = (parseInt(lsGet(K.seq) || '0', 10) || 0) + 1; lsSet(K.seq, String(n)); return n; }
  function bumpSeq(min) { if ((parseInt(lsGet(K.seq) || '0', 10) || 0) < min) lsSet(K.seq, String(min)); }

  /* ---------- server ---------- */
  /* 26 Nov 2026 (fx1): on a weak network one request can hang for minutes, and while it hangs no later GPS
     upload (S.sending) and no SOS (S.evSending) can leave the phone. These calls are given up after
     S.netTimeout seconds and tried again on the next tick; each is safe to repeat (a point is stored once
     per seq, the server knows a repeated tap, a trip ends once). Sign-in, the office link and Start Trip
     are left to finish on their own. */
  var TIMED = { me: 1, trip: 1, ping: 1, event: 1, end: 1, board: 1, sos: 1 };
  function api(method, body) {
    var opt = { method: method, headers: { 'X-Driver-Token': S.token || '' }, cache: 'no-store' };
    var url = API, ctl = null, tm = 0, t0 = Date.now();
    if (method === 'GET') url += '?' + Object.keys(body).map(function (k) { return encodeURIComponent(k) + '=' + encodeURIComponent(body[k]); }).join('&');
    else { opt.headers['Content-Type'] = 'application/json'; opt.body = JSON.stringify(body); }
    if (S.netTimeout > 0 && TIMED[body.action] && window.AbortController) {
      ctl = new AbortController(); opt.signal = ctl.signal;
      if (body.action === 'board') S.brdCtl = ctl;   // an SOS gives this one up (report)
      /* an SOS / breakdown gets twice the time: on a weak link it may be slow, and giving it up early only
         shows "no signal" for a tap that is often already with the office */
      var mul = body.action === 'sos' || body.action === 'event' && (body.kind === 'sos' || body.kind === 'breakdown') ? 2 : 1;
      tm = setTimeout(function () { ctl.abort(); }, S.netTimeout * 1000 * mul);
    }
    return fetch(url, opt).then(function (r) {
      var t1 = Date.now();
      return r.json().catch(function () { if (ctl && ctl.signal.aborted) throw new Error('timeout'); return {}; })
        .then(function (j) { clearTimeout(tm); j.status = r.status; clockSeen(j.data ? j.data.nowMs : null, t0, t1); return j; });
    }).catch(function (e) {
      clearTimeout(tm);
      /* given up by our own timer (the request may have reached the server) - not "no network at all" */
      if (ctl && ctl.signal.aborted) { var g = new Error('timeout'); g.gaveUp = true; throw g; }
      throw e;
    });
  }
  /* 26 Nov 2026 (fx1): a phone whose clock is wrong was never live ("position is 10 min old" for a fix taken
     this second). The answers carry the server's clock (nowMs); from one that came back within 10 s the page
     knows how far the phone's clock is off, right to 5 s. The first reading is kept, so every upload is
     corrected by the SAME amount; it is replaced only when a later reading is more than 10 s away from it
     (someone changed the phone's clock). */
  var CLK_MIN = 150000, CLK_MAX = 43200000, CLK_NEAR = 10000;
  function clockSeen(serverMs, t0, t1) {
    if (typeof serverMs !== 'number' || !(t1 - t0 >= 0 && t1 - t0 <= 10000)) return;
    var k = Math.round((t0 + t1) / 2 - serverMs);
    if (S.clk == null || Math.abs(k - S.clk) > 10000) S.clk = k;
  }
  /* ms to take off this phone's clock; 0 = send the times as measured (switch off, not measured yet, a clock
     that is right to 2.5 min - the server calls a fix live for 5 min - or a gap over 12 h, which is no clock) */
  function clockOff() {
    var k = S.clk;
    return S.clockFix && k != null && Math.abs(k) >= CLK_MIN && Math.abs(k) <= CLK_MAX ? k : 0;
  }
  /* The time of one queued fix on the SERVER's clock. p.t is the fix time the browser gave: on some phones the
     phone's own clock, on others real (satellite) time. p.r is the phone's clock when the fix reached this page.
     A fix is never made newer than it can be: the reading that puts it just before its arrival is its clock;
     when neither does, the fix is an old one (a last-known place handed over first) and the OLDER reading is
     sent, so an old place stays old and is never shown as live. */
  function fixTime(p, off) {
    if (!off || p.r == null) return p.t;
    var arr = p.r - off, a = [p.t - off, p.t], i, old = null;
    for (i = 0; i < 2; i++) if (Math.abs(arr - a[i]) <= CLK_NEAR) return a[i];
    for (i = 0; i < 2; i++) if (a[i] < arr && (old == null || a[i] < old)) old = a[i];
    return old != null ? old : arr;   // a time after its own arrival on both clocks: the arrival moment
  }
  /* the server's word on the two switches rides on the answers the app already reads; kept for an offline reload */
  function netCfg(d) {
    if (!d) return;
    var n = d.netTimeoutSec, was = S.netTimeout + '|' + S.clockFix;
    if (typeof n === 'number' && n >= 0 && n <= 120) S.netTimeout = n;
    if (typeof d.clockFix === 'boolean') S.clockFix = d.clockFix;
    if (was !== S.netTimeout + '|' + S.clockFix) lsSet(K.net, JSON.stringify({ t: S.netTimeout, c: S.clockFix }));
  }
  /* what belongs to one trip only: the screen's data and its unsent taps */
  function clearTripData() { S.info = null; S.infoAt = 0; S.rest = null; lsSet(K.info, null); lsSet(K.evq, null); hideSheet(); }
  function signedOut() {
    stopGps(); S.token = null; S.trip = null; lsSet(K.token, null); lsSet(K.trip, null); lsSet(K.role, null);
    clearTripData();
    show('vLogin');
  }

  /* ---------- connect by office link / QR (19 Nov 2026): /driver/?pair=CODE ---------- */
  (function () {
    var m = /[?&]pair=([a-f0-9]{32})/.exec(location.search);
    if (!m) return;
    S.pairing = true;   /* app1226: an old sign-in on this phone must not answer "sign in again" over the new link */
    try { history.replaceState(null, '', location.pathname); } catch (e) {}   // the code never stays in the address bar
    $('eLogin').textContent = 'जोड्दैछ… · Connecting…';
    api('POST', { action: 'pair', code: m[1] }).then(function (j) {
      S.pairing = false;
      if (!j.ok) { if (S.token) { if (S.trip) run(); if (lsGet(SOSK)) sosResume(); loadMe(); } else show('vLogin'); $('eLogin').textContent = j.error || 'Link not valid.'; toast(j.error || 'Link not valid.', true); return; }
      if (S.trip) { stopGps(); S.trip = null; lsSet(K.trip, null); clearTripData(); }
      S.token = j.data.token; lsSet(K.token, S.token); lsSet(K.name, j.data.driver.name); lsSet(K.role, j.data.driver.role || 'driver');
      $('eLogin').textContent = '';
      loadMe();
    }).catch(function () {
      S.pairing = false; var no = 'No internet. Open the link again. · इन्टरनेट छैन, लिंक फेरि खोल्नुहोस्।';
      if (!S.token) { show('vLogin'); $('eLogin').textContent = no; return; }
      $('eLogin').textContent = '';
      if (S.trip) run();   /* this phone was connected already: its running trip goes on */
      if (lsGet(SOSK)) sosResume();
      loadMe(); toast(no, true);
    });
  })();

  /* ---------- sign in ---------- */
  $('fLogin').addEventListener('submit', function (e) {
    e.preventDefault();
    $('eLogin').textContent = ''; $('bLogin').disabled = true;
    api('POST', { action: 'login', phone: $('phone').value, pin: $('pin').value }).then(function (j) {
      $('bLogin').disabled = false;
      if (!j.ok) { $('eLogin').textContent = j.error || 'Could not sign in.'; return; }
      S.token = j.data.token; lsSet(K.token, S.token); lsSet(K.name, j.data.driver.name); lsSet(K.role, j.data.driver.role || 'driver');
      $('pin').value = '';
      loadMe();
    }).catch(function () { $('bLogin').disabled = false; $('eLogin').textContent = 'No internet. Try again. · इंटरनेट नहीं है।'; });
  });
  $('logout').addEventListener('click', function () {
    if (S.trip && !window.confirm('A trip is running. Sign out and stop sending the position?')) return;
    api('POST', { action: 'logout' }).catch(function () {});
    signedOut();
  });

  /* ---------- pick + start ---------- */
  function fmtDate(d) { var p = String(d).split('-'); return p.length === 3 ? p[2] + '/' + p[1] : d; }
  /* 26 Nov 2026 (fx1): `me` is given up after netTimeout like the other calls, and on the list screen nothing
     else asks again (the 1 s tick only runs during a trip). So a list that did not load is asked for again by
     itself: every 8 s, and at once when the phone says it is back online. */
  var meT = 0, meBusy = 0, NO_NET = 'No internet. The list needs a connection once. · इंटरनेट नहीं है।';
  function meAgain() {
    meT = 0;
    if (!S.token || S.trip || $('vPick').hidden) return;
    /* one at a time; never under a START that is on its way; nothing to try while the phone itself says "offline" */
    if (meBusy || (S.pick && $('bStart').disabled) || navigator.onLine === false) { meT = setTimeout(meAgain, 8000); return; }
    loadMe();
  }
  function loadMe() {
    $('whoName').textContent = lsGet(K.name) || '';
    if (meT) { clearTimeout(meT); meT = 0; }
    var req = api('GET', { action: 'me' }), free = function () { meBusy--; }, had = S.trip;
    meBusy++; req.then(free, free);
    return req.then(function (j) {
      if (j.status === 401) { signedOut(); return; }
      if (!j.ok) { $('ePick').textContent = j.error || 'Could not load.'; show('vPick'); return; }
      if ($('ePick').textContent === NO_NET) $('ePick').textContent = '';   // the line of a try that failed
      S.pingSec = j.data.pingSec || 15;
      crewMsgs(j.data.alerts);
      netCfg(j.data);
      $('whoName').textContent = j.data.driver.name;
      lsSet(K.role, j.data.driver.role || 'driver'); roleText();
      if (j.data.crew) { S.cfg = j.data.crew; lsSet(K.cfg, JSON.stringify(S.cfg)); renderActs(); }
      if (j.data.trip) {
        var t = (j.data.trips || []).find(function (x) { return x.scheduleId === j.data.trip.scheduleId; }) || {};
        var prev = S.trip && S.trip.tripId === j.data.trip.tripId ? S.trip : null;
        S.trip = { tripId: j.data.trip.tripId, scheduleId: j.data.trip.scheduleId, route: t.route || '', bus: t.bus || '', dep: t.dep || '', date: t.date || '',
                   since: prev && prev.since ? prev.since : null, startedTs: j.data.trip.startedTs || null };
        bumpSeq(j.data.trip.lastSeq || 0);
        lsSet(K.trip, JSON.stringify(S.trip));
        run();
        return;
      }
      if (S.trip && S.trip !== had) return;   // START went through while this was on its way: the answer is older than the trip
      if (S.trip) {
        // The server has no running trip for this phone any more (ended by the office): stop.
        stopGps(); S.trip = null; lsSet(K.trip, null); qDrop(-1, 0); clearTripData();
      }
      renderTrips(j.data.trips || []);
    }).catch(function () {
      // Offline with a trip already running: keep tracking from the saved trip.
      if (S.trip) { run(); return; }
      $('ePick').textContent = NO_NET;
      show('vPick');
      if (S.token && !meT) meT = setTimeout(meAgain, 8000);
    });
  }
  /* a conductor (or host) shares the bus location exactly like the driver - only the words differ */
  function roleText() {
    var r = lsGet(K.role) || 'driver', crew = r === 'conductor' || r === 'host';
    $('pickT').textContent = crew ? 'Which bus are you on? · कुन बसमा हुनुहुन्छ?' : 'Which bus are you driving? · कौन सी बस?';
  }
  function renderTrips(list) {
    var box = $('tripList'), keepId = S.pick && S.pickTap ? S.pick.scheduleId : 0; box.innerHTML = ''; S.pick = null; S.pickTap = false; $('bStart').disabled = true;
    if (!list.length) { box.innerHTML = '<p class="mut">No bus is due now. Ask the office. · अभी कोई बस नहीं है।</p>'; }
    list.forEach(function (t, i) {
      var b = document.createElement('button'); b.type = 'button'; b.className = 'trip';
      b.innerHTML = '<b></b><div class="m"></div>';
      b.querySelector('b').textContent = t.route;
      b.querySelector('.m').textContent = fmtDate(t.date) + ' · ' + t.dep + (t.bus ? ' · ' + t.bus : '') + (t.tripStatus === 'running' ? ' · already running (other phone)' : '');
      b.setAttribute('aria-label', t.route + ', ' + b.querySelector('.m').textContent);
      b.addEventListener('click', function () {
        box.querySelectorAll('.trip').forEach(function (x) { x.classList.remove('on'); });
        b.classList.add('on'); S.pick = t; S.pickTap = true; $('bStart').disabled = false;
      });
      box.appendChild(b);
      if (i === 0 && list.length === 1) { b.click(); S.pickTap = false; }   // chosen by the page, not by a person
      else if (keepId && t.scheduleId === keepId) b.click();
    });
    show('vPick');
  }
  $('bStart').addEventListener('click', function () {
    if (!S.pick) return;
    var pick = S.pick;   // the list may be drawn again (and S.pick emptied) while START is on its way
    $('bStart').disabled = true; $('ePick').textContent = '';
    askGps().then(function () {
      var b = { action: 'start', scheduleId: pick.scheduleId };
      if (!pick.takeOk) b.askTakeover = 1;
      return api('POST', b);
    }).then(function (j) {
      $('bStart').disabled = false;
      /* app1226: another phone runs this bus - the trip used to move here without a word */
      if (j.status === 409 && j.fields && j.fields.need === 'takeover') {
        sheet('📡 ' + (j.fields.name || 'अर्को फोन') + ' ले पठाइरहेको छ', function (b) {
          b.appendChild(el('p', 'यो बसको लोकेसन अर्को फोनबाट आइरहेको छ। तपाईंले लिनुभयो भने त्यो फोनको बन्द हुन्छ। · Another phone is sending this bus. If you take it, that phone stops.'));
          var ok = el('button', 'म चलाउँछु, मेरो फोनबाट पठाउने · Use my phone'); ok.type = 'button'; ok.className = 'btn go'; ok.style.fontSize = '18px'; b.appendChild(ok);
          ok.addEventListener('click', function () { if (!armed()) return; hideSheet(); pick.takeOk = 1; S.pick = pick; $('bStart').disabled = false; $('bStart').click(); });
        });
        return;
      }
      if (j.status === 401) { signedOut(); return; }
      if (!j.ok) { $('ePick').textContent = j.error || 'Could not start.'; return; }
      S.pingSec = j.data.pingSec || S.pingSec;
      netCfg(j.data);
      clearTripData();
      /* since = when THIS phone took the wheel: a co-driver taking the trip over starts a fresh driving timer */
      S.trip = { tripId: j.data.trip.tripId, scheduleId: pick.scheduleId, route: pick.route, bus: pick.bus, dep: pick.dep, date: pick.date,
                 since: Date.now(), startedTs: null };
      bumpSeq(j.data.trip.lastSeq || 0);
      lsSet(K.trip, JSON.stringify(S.trip));
      run();
    }).catch(function (err) {
      $('bStart').disabled = false;
      $('ePick').textContent = err && err.gps ? err.gps : 'No internet. Try again when you have signal. · इंटरनेट नहीं है।';
    });
  });
  /* Ask for location once, from the tap, so the permission prompt appears now and not mid-journey. */
  function askGps() {
    return new Promise(function (res, rej) {
      if (!navigator.geolocation) { rej({ gps: 'This phone has no GPS in the browser. Use Chrome.' }); return; }
      navigator.geolocation.getCurrentPosition(function () { res(); }, function (e) {
        if (e && e.code === 1) rej({ gps: 'Location is blocked. Allow location for this site in Chrome settings. · लोकेशन की अनुमति दें।' });
        else res();   // a slow first fix is fine: the trip starts and the GPS keeps trying
      }, { enableHighAccuracy: true, timeout: 15000, maximumAge: 60000 });
    });
  }

  /* ---------- running ---------- */
  function run() {
    show('vRun');
    $('rRoute').textContent = [S.trip.route, S.trip.bus, S.trip.dep ? fmtDate(S.trip.date) + ' ' + S.trip.dep : ''].filter(Boolean).join(' · ');
    startGps(); keepAwake(); initBattery();
    if (S.timer) clearInterval(S.timer);
    S.timer = setInterval(tick, 1000);
    renderActs();
    if (!S.info) {
      // the last copy of this trip's screen, so a reload in a dead zone still shows the stops and passengers
      try { var c = JSON.parse(lsGet(K.info) || 'null'); if (c && c.tripId === S.trip.tripId && c.data) applyInfo(c.data); } catch (e) {}
    }
    flush(); flushEvents(false); loadInfo();
  }
  function startGps() {
    if (S.watchId != null || !navigator.geolocation) return;
    S.watchId = navigator.geolocation.watchPosition(onFix, function (e) {
      setState(e && e.code === 1 ? 'bad' : 'warn', e && e.code === 1 ? 'Location blocked' : 'Searching GPS…');
      if (e && e.code === 1) {
        $('eRun').textContent = 'फोनको Settings → Location → Allow गरेर यहाँ फर्कनुहोस् · Allow location for this site in Chrome settings, then come back here.';
        /* app1226: a refused watch is dead for good - drop it, so that coming back here (or 20 s) asks again */
        if (S.watchId != null) { navigator.geolocation.clearWatch(S.watchId); S.watchId = null; }
        clearTimeout(S.gpsT); S.gpsT = setTimeout(function () { if (S.trip) startGps(); }, 20000);
      }
    }, { enableHighAccuracy: true, maximumAge: 5000, timeout: 30000 });
  }
  function stopGps() {
    if (S.watchId != null && navigator.geolocation) navigator.geolocation.clearWatch(S.watchId);
    S.watchId = null; if (S.timer) { clearInterval(S.timer); S.timer = null; }
    if (S.wake) { try { S.wake.release(); } catch (e) {} S.wake = null; }
  }
  function onFix(pos) {
    var c = pos.coords;
    S.fix = { lat: c.latitude, lng: c.longitude, acc: c.accuracy, kmh: c.speed != null && c.speed >= 0 ? c.speed * 3.6 : null, brg: c.heading != null && !isNaN(c.heading) ? c.heading : null, t: pos.timestamp || Date.now() };
    $('eRun').textContent = '';
    /* speed warning: two fixes in a row above the office's limit (one GPS spike is not speeding) */
    var lim = (S.cfg && S.cfg.speedWarnKmh) || 80;
    if (S.fix.kmh != null && S.fix.kmh > lim && (S.fix.acc == null || S.fix.acc <= 100)) { S.speedHits++; if (S.speedHits === 2) buzz(); }
    else S.speedHits = 0;
    var now = Date.now();
    /* parked: one point a minute is enough; moving: one per ping interval */
    var gap = (S.fix.kmh != null && S.fix.kmh < 3) ? 60000 : S.pingSec * 1000;
    if (S.trip && now - S.lastRec >= gap - 500) {
      S.lastRec = now;
      /* r = this phone's own clock when the fix arrived (t is the GPS fix time, which some phones keep on another clock): fixTime() */
      qPut({ seq: nextSeq(), tripId: S.trip.tripId, t: S.fix.t, r: now, lat: +S.fix.lat.toFixed(7), lng: +S.fix.lng.toFixed(7),
             kmh: S.fix.kmh != null ? Math.round(S.fix.kmh * 10) / 10 : null, brg: S.fix.brg != null ? Math.round(S.fix.brg) : null,
             acc: S.fix.acc != null ? Math.round(S.fix.acc) : null });
    }
  }
  function flush() {
    if (S.sending || !S.trip || !S.token) return;
    var trip = S.trip;
    S.sending = true;
    qAll().then(function (all) {
      var lim = S.batch;
      var mine = all.filter(function (p) { return p.tripId === trip.tripId; }).sort(function (a, b) { return a.seq - b.seq; }).slice(0, lim);
      if (!mine.length) { S.sending = false; return; }
      /* 26 Nov 2026 (fx1): on a phone whose clock is wrong the times go out on the server's clock (fixTime);
         on every other phone exactly as measured, as before */
      var off = clockOff();
      var pts = mine.map(function (p) {
        return { seq: p.seq, t: fixTime(p, off), lat: p.lat, lng: p.lng, kmh: p.kmh, brg: p.brg, acc: p.acc };
      });
      /* the phone's battery rides along (optional: the server keeps it for the office) */
      var body = { action: 'ping', tripId: trip.tripId, points: pts, battery: S.batt || undefined };
      return api('POST', body).then(function (j) {
        if (j.status === 401) { S.sending = false; signedOut(); return; }
        if (j.status === 409) { S.sending = false; tripGone('This trip is now running on another phone. · यह यात्रा दूसरे फोन पर चल रही है।'); return; }
        if (!j.ok) { S.sending = false; $('eRun').textContent = j.error || 'Server refused the position.'; return; }
        S.lastSentAt = Date.now();
        S.batch = Math.min(200, lim * 2);   // it got through: the next upload may carry more
        if (j.data.pingSec) S.pingSec = j.data.pingSec;
        crewMsgs(j.data.alerts);
        netCfg(j.data);
        return qDrop(trip.tripId, j.data.ack).then(function () {
          S.sending = false;
          if (j.data.ended) { tripGone('The office ended this trip. · ऑफिस ने यात्रा समाप्त की।'); return; }
          if (mine.length === lim) flush();   // more waiting after a dead zone: keep going
        });
      });
    }).catch(function () {
      /* no answer (no network, or given up after netTimeout): a smaller upload has a better chance on a weak signal */
      S.sending = false; S.batch = Math.max(10, Math.floor(S.batch / 2));
    });
  }
  function tripGone(msg) {
    stopGps(); S.trip = null; lsSet(K.trip, null);
    qDrop(-1, 0); clearTripData();
    loadMe().then(function () { $('ePick').textContent = msg; });
  }
  var lastFlush = 0, lastQ = -1, lastEvFlush = 0, lastWakeTry = 0;
  function tick() {
    var now = Date.now();
    if (now - lastFlush >= S.pingSec * 1000) { lastFlush = now; flush(); }
    if (now - lastEvFlush >= S.pingSec * 1000) { lastEvFlush = now; flushEvents(false); }
    showAsk();
    /* 26 Nov 2026 (fx1): Android drops the screen lock on battery saver / low battery without the page being
       hidden; ask again (keepAwake does nothing while it is held or the page is hidden) */
    if (!S.wake && now - lastWakeTry >= 10000) { lastWakeTry = now; keepAwake(); }
    if (S.trip && !S.infoLoading && now - S.infoAt > 300000 && navigator.onLine !== false && document.visibilityState === 'visible') loadInfo();
    var f = S.fix, age = f ? Math.round((now - f.t) / 1000) : null;
    if (!f) setState('warn', 'Searching GPS… · GPS खोज रहा है');
    else if (age > 60) setState('bad', 'No GPS for ' + Math.round(age / 60) + ' min');
    else if (f.acc > 100) setState('warn', 'Weak GPS · कमजोर GPS');
    else setState('ok', 'Tracking ON · चालू');
    $('rSpeed').textContent = f && f.kmh != null ? Math.round(f.kmh) + ' km/h' : '–';
    $('rAcc').textContent = f && f.acc != null ? '±' + Math.round(f.acc) + ' m' : '–';
    $('rSent').textContent = S.lastSentAt ? ago(now - S.lastSentAt) : (navigator.onLine === false ? 'offline' : '–');
    if (now % 5000 < 1000) {
      qAll().then(function (all) { var n = all.filter(function (p) { return S.trip && p.tripId === S.trip.tripId; }).length; if (n !== lastQ) { lastQ = n; $('rQueue').textContent = String(n); } });
    }
    renderDrive(now); banners(now);
  }
  function ago(ms) { var s = Math.round(ms / 1000); return s < 60 ? s + ' s ago' : Math.round(s / 60) + ' min ago'; }
  function setState(kind, text) {
    $('rDot').className = 'dot ' + kind;
    var st = $('rState'); if (st.lastChild && st.lastChild.nodeType === 3) st.lastChild.nodeValue = text; else st.appendChild(document.createTextNode(text));
  }

  /* keep the screen (and so the GPS) on */
  function keepAwake() {
    if (!('wakeLock' in navigator) || S.wake || document.visibilityState !== 'visible') return;
    navigator.wakeLock.request('screen').then(function (w) { S.wake = w; w.addEventListener('release', function () { S.wake = null; }); }).catch(function () {});
  }
  /* pro1 (24 Dec 2026): on the bus-choice page the office's messages come by asking: once a minute while somebody looks at
     it, every 15 s for ten minutes after an SOS. A chosen bus (START about to be pressed) is left alone. */
  var pickAt = Date.now(), sosAt = 0;
  setInterval(function () {
    if (S.trip || !S.token || (S.pick && (S.pickTap || $('bStart').disabled) && Date.now() - sosAt > 600000) || (S.pick && $('bStart').disabled) || meBusy || !$('sheet').hidden || document.visibilityState !== 'visible') return;
    if (Date.now() - pickAt < (Date.now() - sosAt < 600000 ? 15000 : 60000)) return;
    pickAt = Date.now(); loadMe();
  }, 5000);
  document.addEventListener('visibilitychange', function () {
    if (document.visibilityState === 'visible' && S.trip && S.watchId == null) startGps();
    if (!S.trip) { if (document.visibilityState === 'visible') pickAt = 0; return; }
    if (document.visibilityState === 'hidden') { S.hiddenAt = Date.now(); return; }
    keepAwake(); flush(); flushEvents(false);
    if (S.hiddenAt && Date.now() - S.hiddenAt > 90000) {
      $('rNote').textContent = 'Tracking was paused for ' + Math.round((Date.now() - S.hiddenAt) / 60000) + ' min while the screen was off. Keep this screen open. · स्क्रीन बंद होने पर लोकेशन रुक जाती है।';
    }
    S.hiddenAt = 0;
  });
  window.addEventListener('online', function () { flush(); flushEvents(false); if (S.trip) loadInfo(); else if (meT) { clearTimeout(meT); meAgain(); } });

  /* ---------- the trip screen: stops, passengers, rest (api ?action=trip) ---------- */
  function loadInfo() {
    if (!S.trip || !S.token || S.infoLoading) return;
    var trip = S.trip;
    S.infoLoading = true; S.infoAt = Date.now();
    api('GET', { action: 'trip', tripId: trip.tripId }).then(function (j) {
      S.infoLoading = false;
      if (!S.trip || S.trip.tripId !== trip.tripId) return;
      if (j.status === 401) { signedOut(); return; }
      if (j.status === 409) { tripGone('This trip is now running on another phone. · यह यात्रा दूसरे फोन पर चल रही है।'); return; }
      if (!j.ok || !j.data) return;
      lsSet(K.info, JSON.stringify({ tripId: trip.tripId, data: j.data }));
      applyInfo(j.data);
    }).catch(function () { S.infoLoading = false; });
  }
  function applyInfo(d) {
    S.info = d;
    if (d.now) S.skew = Date.now() - d.now * 1000;
    if (S.trip && d.startedTs && !S.trip.startedTs) { S.trip.startedTs = d.startedTs; lsSet(K.trip, JSON.stringify(S.trip)); }
    if (d.rest && !evPending('rest')) S.rest = d.rest;   // a rest tap not sent yet wins over the server's older answer
    renderInfo();
  }
  function renderActs() {
    // hidden only when the server says the buttons are off / not set up (unknown = shown)
    $('rActs').hidden = !!(S.cfg && S.cfg.actions === false);
    renderRestBtn();
  }
  function renderInfo() {
    var d = S.info || {}, nav = d.nav;
    $('stNext').hidden = !(nav && nav.next);
    if (nav && nav.next) $('rNext').textContent = nav.next;
    var maps = !!(nav && nav.mapsUrl);
    $('bMaps').hidden = !maps; $('mapsWhy').hidden = !maps;
    if (maps) $('bMaps').href = nav.mapsUrl;
    renderManifest(d.manifest);
    renderRestBtn();
  }
  function renderManifest(m) {
    var box = $('mfList');
    if (!m || !m.groups) { $('rMf').hidden = $('bScan2').hidden = $('bCode').hidden = true; return; }
    $('rMf').hidden = false; $('bScan2').hidden = !m.groups.length;
    $('bCode').hidden = !m.groups.some(function (g) { return g.pax.some(function (p) { return p.code; }); });
    if (codeOpen()) codeLook();
    var askBid = {}; asks().forEach(function (e) { askBid[e.ask.bid] = 1; });
    var t = m.totals || { booked: 0, boarded: 0, left: 0 };
    $('mfTot').textContent = 'बुक ' + t.booked + ' · चढे ' + t.boarded + ' · बाँकी ' + t.left;
    box.textContent = '';
    if (!m.groups.length) { var e = el('p', 'No passengers booked on this bus yet. · अहिलेसम्म कुनै यात्रु छैन।'); e.className = 'mut'; box.appendChild(e); return; }
    sumBox(box, m);
    var did = {}, told = {};   // one pair of buttons per booking (one ticket boards all its seats)
    m.groups.forEach(function (g) {
      box.appendChild(el('h3', g.stop + ' · ' + g.boarded + '/' + g.booked));
      allBtn(box, g, askBid);
      g.pax.forEach(function (p) {
        var row = el('div'); row.className = 'pax';
        var s = el('b', p.seatLabel || p.seat); s.className = 'seat';
        var n = el('span', p.full || p.name || '—'); n.className = 'nm';
        if (p.pending) { var tg = el('span', 'pending'); tg.className = 'tag'; n.appendChild(tg); }
        var qd = p.bid && (!p.boarded || p.listed) ? brdPending(p.bid, p.pax) : '';   // tapped here, not sent yet
        var back = p.listed && p.bid && !qd;   // tix2: on the list only, not scanned - the tick itself takes it back
        var tk = el(back ? 'button' : 'span', back ? '✓ चढे ↩' : p.boarded && qd === 'board_undo' ? '↩ ⏳' : p.boarded ? '✓ चढे' : qd === 'board' ? '✓ ⏳' : (qd ? qd === 'noshow' : p.noShow) ? '✗ आएनन्' : askBid[p.bid] ? '✋ बाँकी' : 'बाँकी');
        tk.className = p.boarded || qd === 'board' ? 'tick' : 'left';
        if (back) {
          tk.type = 'button'; tk.setAttribute('aria-label', '↩ चढेका छैनन् · Undo ' + (p.name || '') + ', seat ' + (p.seatLabel || p.seat));
          tk.addEventListener('click', function () { undoSheet(p); });
        }
        row.appendChild(s); row.appendChild(n); row.appendChild(tk);
        if (p.phone) {
          var a = el('a', '📞'); a.className = 'call'; a.href = 'tel:' + p.phone;
          a.setAttribute('aria-label', 'Call ' + (p.name || '') + ', seat ' + (p.seatLabel || p.seat));
          row.appendChild(a);
        } else row.appendChild(el('span', ''));
        box.appendChild(row);
        if (p.full && !told[p.bid]) { told[p.bid] = 1; box.appendChild(infoLine(p)); }
        if (p.bid && !p.boarded && !p.pending && !did[p.bid] && qd !== 'board') { did[p.bid] = 1; box.appendChild(boardBtns(p, qd ? qd === 'noshow' : p.noShow, m)); }
        /* tix2: marked by the office but the fare is still to collect - only the ✓, which asks for the cash */
        else if (back && !did[p.bid] && !bookingOf(m, p.bid).left && (bookingOf(m, p.bid).due || (S.info && S.info.duesHidden))) { did[p.bid] = 1; box.appendChild(boardBtns(p, false, m)); }
        else if (p.bid && p.boarded && !p.listed && !did[p.bid] && mayUndo(p.bid)) {
          did[p.bid] = 1;
          var ud = el('div'), ub = el('button', '↩ गल्ती भयो, चढेका छैनन् · Undo'); ud.className = 'pax-do'; ub.type = 'button'; ub.className = 'undo';
          ub.addEventListener('click', function () { undoSheet(p); });
          ud.appendChild(ub); box.appendChild(ud);
        }
        /* 15 Nov 2026: the booking's emergency contact - for an accident, kept small */
        if (p.emergency && p.emergency.phone) {
          var em = el('div'); em.className = 'pax-em';
          em.appendChild(el('span', '🆘 ' + (p.emergency.name || '') + (p.emergency.relation ? ' (' + p.emergency.relation + ')' : '')));
          var ea = el('a', '📞'); ea.className = 'call'; ea.href = 'tel:' + p.emergency.phone;
          ea.setAttribute('aria-label', 'Call emergency contact of seat ' + (p.seatLabel || p.seat));
          em.appendChild(ea);
          box.appendChild(em);
        }
      });
    });
  }
  /* bc1 (27 Dec 2026): one booking's money in words - [text, still to take] (server: TripEvents::crewFacts) */
  function payWords(p) {
    if (p.pending) return ['⏳ टिकट पक्का भएको छैन · Not confirmed', true];
    if (p.got > 0) return ['👜 ₹' + p.got.toLocaleString('en-IN') + ' तपाईंहरूले लिनुभयो · Taken on the bus', false];
    if (p.pay && p.pay.due > 0) return ['💵 ' + (p.pay.dueLabel || '₹' + p.pay.due) + ' लिनुहोस् · Collect' + (p.way ? ' (अग्रिम ' + p.way + ')' : ''), true];
    if (S.info && S.info.duesHidden && !p.way) return ['', false];
    return ['✅ तिरेको · Paid' + (p.way ? ' — ' + p.way : ''), false];
  }
  function infoLine(p) {
    var d = el('div'), w = payWords(p), b = el('b', w[0]); d.className = 'pax-i'; if (w[1]) b.className = 'owe';
    d.appendChild(document.createTextNode((p.drop ? '→ ' + p.drop : '') + (p.phone ? ' · ' + p.phone : '') + (w[0] ? ' · ' : ''))); d.appendChild(b); return d;
  }
  function sumBox(box, m) {
    var t = m.totals || {}, owe = 0, n = 0, d = el('div'); if (t.gotSum === undefined) return;
    m.groups.forEach(function (g) { g.pax.forEach(function (p) { if (p.pay && p.pay.due > 0 && !p.got && !p.pending) { owe += p.pay.due; n++; } }); });
    d.className = 'mf-sum';
    [[t.boarded + '/' + t.booked, 'चढे · On board'], ['₹' + owe.toLocaleString('en-IN'), 'लिन बाँकी · To collect (' + n + ')'], ['₹' + t.gotSum.toLocaleString('en-IN'), 'अफिसमा बुझाउने · Hand in (' + t.gotCount + ')']].forEach(function (x) { var c = el('div'); c.appendChild(el('b', x[0])); c.appendChild(document.createTextNode(x[1])); d.appendChild(c); });
    box.appendChild(d);
  }
  function undoSheet(p) {
    var seats = [];   // a scanned ticket goes back as a whole: name every seat
    if (!p.listed && S.info && S.info.manifest) S.info.manifest.groups.forEach(function (g) { g.pax.forEach(function (x) { if (x.bid === p.bid && x.boarded) seats.push(x.seatLabel || x.seat); }); });
    sheet('↩ ' + p.name + ' · ' + (seats.length ? seats.join(', ') : p.seatLabel || p.seat), function (b) {
      b.appendChild(el('p', 'नगद लिनुभएको भए फिर्ता दिनुहोस् · If you took cash, give it back.'));
      var ok = el('button', 'चढेका छैनन् · Not on the bus'); ok.type = 'button'; ok.className = 'btn';
      ok.addEventListener('click', function () { if (!armed()) return; hideSheet(); mark('board_undo', p.listed && p.pax ? { bid: p.bid, pax: [p.pax] } : { bid: p.bid }); });
      b.appendChild(ok);
    });
  }
  /* tix2: one booking on this bus - who is still to board, and what it owes (the server says it on its first row only) */
  function bookingOf(m, bid) {
    var o = { left: 0, due: 0, dueLabel: '' };
    m.groups.forEach(function (g) { g.pax.forEach(function (x) {
      if (x.bid !== bid) return;
      if (!x.boarded) o.left++;
      if (x.pay && x.pay.due > 0) { o.due = x.pay.due; o.dueLabel = x.pay.dueLabel || ('₹' + x.pay.due); }
    }); });
    return o;
  }
  /* tix2: "all here are on board" - a list mark (server: CrewBoard::listMark). Who still owes keeps the own button,
     which asks for the cash. */
  function allBtn(box, g, askBid) {
    if (!S.info || !S.info.boardList) return;
    var bk = {}, ids = [], owe = 0, pax = [], names = [];
    g.pax.forEach(function (p) {
      if (!p.bid || !p.pax) return;
      var o = bk[p.bid] = bk[p.bid] || { skip: false, due: false, left: [] };
      if (p.pending || p.noShow || askBid[p.bid] || brdPending(p.bid)) o.skip = true;
      if (p.pay && p.pay.due > 0) o.due = true;
      if (!p.boarded) o.left.push(p);
    });
    Object.keys(bk).forEach(function (k) {
      var o = bk[k];
      if (o.skip || !o.left.length) return;
      if (o.due) { owe += o.left.length; return; }
      ids.push(+k);
      o.left.forEach(function (p) { pax.push(p.pax); names.push((p.seatLabel || p.seat) + ' ' + (p.name || '')); });
    });
    if (ids.length < 2) return;
    var a = el('button', '✓ बाँकी ' + pax.length + ' जना सबै चढे · All on board'); a.type = 'button'; a.className = 'mf-all';
    a.addEventListener('click', function () {
      sheet('✓ ' + g.stop + ' · ' + pax.length + ' जना', function (b) {
        b.appendChild(el('p', names.join(', ')));
        if (owe) b.appendChild(el('p', '💵 ' + owe + ' जनाको पैसा लिन बाँकी — आफ्नै बटनबाट · ' + owe + ' still owe, use their own button'));
        var ok = el('button', 'सबै चढे · All ' + pax.length + ' on board'); ok.type = 'button'; ok.className = 'btn';
        ok.addEventListener('click', function () { if (!armed()) return; hideSheet(); mark('board_list', { pax: pax, bids: ids }); });
        b.appendChild(ok);
      });
    });
    box.appendChild(a);
  }
  /* Google Maps from where the phone is now, through the stops ahead */
  $('bMaps').addEventListener('click', function (e) {
    var nav = S.info && S.info.nav;
    if (!nav || !nav.mapsUrl) { e.preventDefault(); return; }
    var url = nav.mapsUrl;
    try {
      if (S.fix && Date.now() - S.fix.t < 120000) {
        var u = new URL(url); u.searchParams.set('origin', S.fix.lat.toFixed(6) + ',' + S.fix.lng.toFixed(6)); url = u.toString();
      }
    } catch (x) {}
    this.href = url;
  });

  /* ---------- continuous driving, speed, battery ---------- */
  function hm(min) { min = Math.max(0, Math.floor(min)); return Math.floor(min / 60) + ' h ' + (min % 60 < 10 ? '0' : '') + (min % 60) + ' m'; }
  function driveFromMs() {
    var c = [];
    if (S.trip && S.trip.since) c.push(S.trip.since);
    else if (S.trip && S.trip.startedTs) c.push(S.trip.startedTs * 1000 + S.skew);
    if (S.rest && S.rest.lastEndTs) c.push(S.rest.lastEndTs * 1000 + S.skew);
    return c.length ? Math.max.apply(null, c) : null;
  }
  function renderDrive(now) {
    if (S.rest && S.rest.resting) {
      $('rDriveL').textContent = 'Resting · आराम';
      $('rDrive').textContent = S.rest.sinceTs ? hm((now - (S.rest.sinceTs * 1000 + S.skew)) / 60000) : '–';
      return;
    }
    $('rDriveL').textContent = 'Driving · लगातार ड्राइभ';
    var from = driveFromMs();
    $('rDrive').textContent = from ? hm((now - from) / 60000) : '–';
  }
  var lastBan = null;   // null = draw on the next call, even when there is nothing to show
  function banners(now) {
    var out = [], cfg = S.cfg || {};
    if (!(S.rest && S.rest.resting)) {
      var from = driveFromMs();
      if (from) {
        var min = (now - from) / 60000;
        if (min >= (cfg.restHardMin || 300)) {
          out.push(['bad', '⛔ ' + hm(min) + ' लगातार ड्राइभ — अब रोकेर आराम गर्नुहोस्। · Stop the bus and rest now.']);
          if (!S.buzzHard) { S.buzzHard = true; buzz(); }
        } else if (min >= (cfg.restSoftMin || 240)) {
          out.push(['warn', '☕ ' + hm(min) + ' ड्राइभ भयो — आराम गर्नुहोस्। · Please take a rest.']);
        } else S.buzzHard = false;
      }
    }
    if (S.speedHits >= 2 && S.fix && S.fix.kmh != null && now - S.fix.t < 60000) {   // a lost GPS leaves no stale "slow down"
      out.push(['bad', '🐢 गति कम गर्नुहोस् · Slow down: ' + Math.round(S.fix.kmh) + ' km/h (सीमा ' + (cfg.speedWarnKmh || 80) + ')']);
    }
    if (S.batt && !S.batt.charging && S.batt.pct < (cfg.batteryLowPct || 20)) {
      out.push(['warn', '🔋 फोन चार्ज गर्नुहोस् · Charge the phone (' + S.batt.pct + '%)']);
    }
    var key = out.map(function (b) { return b[0] + b[1]; }).join('|');
    if (key === lastBan) return;
    lastBan = key;
    var box = $('rBanners'); box.textContent = '';
    out.forEach(function (b) { var d = el('div', b[1]); d.className = 'ban ' + b[0]; box.appendChild(d); });
  }
  function buzz() { try { if (navigator.vibrate) navigator.vibrate([300, 150, 300]); } catch (e) {} }
  function initBattery() {
    if (S.battInit || !navigator.getBattery) return;
    S.battInit = true;
    navigator.getBattery().then(function (b) {
      function upd() { S.batt = { pct: Math.round(b.level * 100), charging: !!b.charging }; }
      upd(); b.addEventListener('levelchange', upd); b.addEventListener('chargingchange', upd);
    }).catch(function () {});
  }

  /* ---------- buttons: every tap is queued, sent with the phone's last position ---------- */
  function evQ() { try { var q = JSON.parse(lsGet(K.evq) || '[]'); return Array.isArray(q) ? q : []; } catch (e) { return []; } }
  function evSave(q) { lsSet(K.evq, q.length ? JSON.stringify(q) : null); }
  function evPending(prefix) { return evQ().some(function (e) { return S.trip && e.tripId === S.trip.tripId && String(e.kind).indexOf(prefix) === 0; }); }
  function report(kind, extra) {
    if (!S.trip) return;
    var ev = { tripId: S.trip.tripId, kind: kind, t: Date.now() };
    if (S.fix && Date.now() - S.fix.t < 300000) { ev.lat = +S.fix.lat.toFixed(7); ev.lng = +S.fix.lng.toFixed(7); }
    Object.keys(extra || {}).forEach(function (k) { ev[k] = extra[k]; });
    var q = evQ(); q.push(ev); evSave(q);
    if (isAlert(ev) && S.evSending && S.brdCtl) S.brdCtl.abort();   // an SOS never waits behind a boarding tap (that one is sent again)
    flushEvents(true);
  }
  function isAlert(e) { return e.kind === 'sos' || e.kind === 'breakdown'; }
  function flushEvents(fromTap) {
    if (S.evSending || !S.token) return;
    var all = evQ(), q = all.filter(function (e) { return S.trip && e.tripId === S.trip.tripId; });
    if (q.length !== all.length) evSave(q);   // a finished trip's leftovers
    q = q.filter(function (e) { return !e.ask; });   // waiting for the crew's answer, not for the network
    if (!q.length) return;
    /* SOS / breakdown first: a tap the server holds back (429) stays at the head of the
       queue, and an emergency must never wait behind it (the server gives alerts their own budget) */
    var ev = q.filter(isAlert)[0] || q[0];
    S.evSending = true;
    var body = { action: isBoard(ev) ? 'board' : 'event' };
    Object.keys(ev).forEach(function (k) { body[k] = ev[k]; });
    api('POST', body).then(function (j) {
      S.evSending = false; S.brdCtl = null;
      if (j.status === 401) { signedOut(); return; }
      if (isBoard(ev) && j.status === 422 && j.fields && j.fields.need) { askKeep(ev, j.fields); renderInfo(); if (scanOpen()) { S.scanBack = codeOpen() ? 'code' : 'scan'; scanStop(); hideSheet(); } showAsk(); flushEvents(false); return; }
      /* kept for a retry: too many taps (429) or a server hiccup; anything else is final */
      var keep = j.status === 429 || (j.status >= 500 && j.status !== 503);
      if (!keep) evSave(evQ().filter(function (x) { return !(x.t === ev.t && x.kind === ev.kind); }));
      if (j.ok) { onEventDone(ev, j.data || {}); flushEvents(false); return; }
      if (isBoard(ev) && !keep) { renderInfo(); S.infoAt = 0; loadInfo(); }   // refused: the office marked it meanwhile - fetch the list as it is now
      if (j.status === 409) { tripGone('This trip has ended or moved to another phone. · यात्रा अर्को फोनमा छ।'); return; }
      if (isBoard(ev) && !keep && scanSay(false, j.error || 'Not sent')) return;
      if (fromTap || !keep) toast(j.error || 'Not sent. · पठाउन सकिएन।', true);
    }).catch(function (e) {
      S.evSending = false; S.brdCtl = null;
      if (!isAlert(ev) && evQ().some(isAlert)) { flushEvents(true); return; }
      if (!fromTap) return;
      if (isAlert(ev)) sosOffline(!!(e && e.gaveUp));
      else if (!isBoard(ev) || !scanSay(null, '📶 नेट आएपछि पठाइन्छ · Saved, no signal')) toast('📶 नेट आएपछि पठाइन्छ · Saved: it goes when the phone has signal.');
    });
  }
  /* ---------- tkt: boarded / did not come (server: includes/crewboard.php) ---------- */
  function isBoard(e) { return e.kind === 'board' || e.kind === 'board_list' || e.kind === 'noshow' || e.kind === 'noshow_undo' || e.kind === 'board_undo'; }
  /* pro1 (24 Dec 2026): a wrong ✓ - this phone may take it back for 10 minutes (server: CrewBoard::undo) */
  var undoT = {};
  function mayUndo(bid) { return undoT[bid] && Date.now() - undoT[bid] < 570000 && brdPending(bid) !== 'board_undo'; }
  function brdPending(bid, pax) {
    var k = '';
    evQ().forEach(function (e) {
      if (!isBoard(e) || e.ask || !S.trip || e.tripId !== S.trip.tripId) return;
      if (e.kind === 'board_undo' && e.pax && e.pax.indexOf(pax) < 0) return;   // one member of the party
      if (e.kind === 'board_list' ? (e.bids || []).indexOf(bid) >= 0 : e.bid === bid) k = e.kind === 'board_list' ? 'board' : e.kind;
    });
    return k;
  }
  function mark(kind, extra) { if (extra.bid) askDrop(function (e) { return e.ask.bid === extra.bid; }); report(kind, extra); renderInfo(); }
  /* "collect the cash / check the ID first": the tap stays on the phone, marked, until the crew answers.
     One question at a time, and never over another open sheet (an SOS above all). */
  function asks() { return evQ().filter(function (e) { return e.ask && S.trip && e.tripId === S.trip.tripId; }); }
  function askKeep(ev, need) { evSave(evQ().map(function (x) { if (x.t === ev.t && x.kind === ev.kind) x.ask = need; return x; })); }
  function askDrop(hit) { evSave(evQ().filter(function (x) { return !(x.ask && hit(x)); })); }
  function showAsk() { var a = asks()[0]; if (a && $('sheet').hidden) { boardAsk(a.ask); S.askT = a.t; } }
  function boardBtns(p, gone, m) {
    var d = el('div'), n = 0, seats = [], miss = [], bk = bookingOf(m, p.bid);
    d.className = 'pax-do';
    m.groups.forEach(function (g) { g.pax.forEach(function (x) { if (x.bid === p.bid) { n++; seats.push(x.seatLabel || x.seat); if (!x.boarded) miss.push(x.seatLabel || x.seat); } }); });
    function add(txt, cls, fn) { var b = el('button', txt); b.type = 'button'; b.className = cls; b.addEventListener('click', fn); d.appendChild(b); }
    if (gone) { add('↩ आउनुभयो · Take back', 'undo', function () { mark('noshow_undo', { bid: p.bid }); }); return d; }
    add('✓ चढ्नुभयो' + (n > 1 ? ' (' + seats.join(', ') + ')' : ''), 'yes', function () {
      var due = bk.due > 0;
      sheet('✓ ' + p.name + ' · ' + seats.join(', '), function (b) {
        if (due) b.appendChild(el('p', '💵 पहिला ' + bk.dueLabel + ' लिनुहोस् · Collect this first'));
        var ok = el('button', due ? 'पैसा लिएँ, चढाउनुहोस् · Collected, board' : 'चढाउनुहोस् · Board'); ok.type = 'button'; ok.className = 'btn';
        ok.addEventListener('click', function () { if (!armed()) return; hideSheet(); mark('board', { bid: p.bid, cash: due ? 1 : 0, idok: 1 }); });
        b.appendChild(ok);
      });
    });
    if (p.listed && !bk.left) return d;   // on board already, only the cash is open
    add('✗ आएनन् · No-show', 'no', function () {
      sheet('✗ ' + p.name + ' · ' + miss.join(', '), function (b) {
        b.appendChild(el('p', 'अफिसलाई मात्र खबर हुन्छ; टिकट रद्द हुँदैन। · Only a note for the office: the ticket is not cancelled.'));
        var ok = el('button', 'आएनन् · Did not come'); ok.type = 'button'; ok.className = 'btn';
        ok.addEventListener('click', function () { if (!armed()) return; hideSheet(); mark('noshow', { bid: p.bid }); });
        b.appendChild(ok);
      });
    });
    return d;
  }
  /* the server wants the cash / photo ID confirmed first */
  function boardAsk(q) {
    sheet('✋ ' + (q.name || '') + ' · ' + (q.seats || []).join(', '), function (b) {
      if (q.cash) b.appendChild(el('p', '💵 पहिला ' + q.cash + ' नगद लिनुहोस् · Collect this cash first'));
      if (q.need === 'id') b.appendChild(el('p', '🪪 परिचयपत्रको नाम मिलाउनुहोस् · Match the name with a photo ID'));
      var ok = el('button', 'भयो, चढाउनुहोस् · Done, board'); ok.type = 'button'; ok.className = 'btn';
      ok.addEventListener('click', function () { if (!armed()) return; hideSheet(); mark('board', { bid: q.bid, cash: 1, idok: 1 }); });
      b.appendChild(ok);
    });
  }
  /* Scan: the phone's own barcode reader where it has one; typing the code under the barcode always works. */
  var scanStream = null;
  function scanStop() { if (scanStream) { scanStream.getTracks().forEach(function (t) { t.stop(); }); scanStream = null; } }
  /* pro1 (24 Dec 2026): the camera stays open - one ticket after the other, the answer big and coloured over it.
     The WhatsApp / UPI QR printed on the same ticket is not a ticket code and is passed over. */
  var scanSent = 0, scanAt = {};   // code -> last seen: the same ticket held in front of the camera is one scan
  function scanOpen() { return !$('sheet').hidden && !!document.querySelector('#shBody .scan-v, #shBody .code-i'); }
  function scanSay(ok, text) {
    var n = scanOpen() && document.querySelector('#shBody .scan-r');
    if (!n) return false;
    n.textContent = (ok ? '✓ ' : ok === false ? '✗ ' : '') + text;
    n.hidden = false; n.className = 'scan-r ' + (ok ? 'ok' : ok === false ? 'no' : '');
    try { navigator.vibrate(ok ? 80 : [80, 60, 160]); } catch (e) {}
    return true;
  }
  function scanSeen(code) {
    /* only what can be a ticket: the map, WhatsApp and UPI QR printed beside the barcode are passed over */
    if (!/^SHG\d+-[A-Z0-9]{4,}$/i.test(code) && code.indexOf('SHG-') < 0) return;
    var was = scanAt[code] || 0; scanAt[code] = Date.now();
    if (Date.now() - was < 8000) return;
    if (S.evSending && Date.now() - scanSent < 3000) { scanAt[code] = 0; return; }   // one answer at a time, but a weak signal never stops the queue
    scanSent = Date.now();
    scanSay(null, '⏳ …'); mark('board', { qr: code });
  }
  function scanned(code) { scanStop(); hideSheet(); try { navigator.vibrate(80); } catch (e) {} mark('board', { qr: code }); }
  function openScan() {
    scanStop();
    sheet('📷 टिकट स्क्यान · Scan ticket', function (b) {
      var i = el('input'), ok = el('button', 'चढाउनुहोस् · Board');
      i.className = 'scan-i'; i.placeholder = 'SHG1801-PCSXNZ'; i.autocomplete = 'off'; i.setAttribute('autocapitalize', 'characters');
      i.setAttribute('aria-label', 'बारकोड मुनिको कोड · Code under the barcode');
      ok.type = 'button'; ok.className = 'btn';
      ok.addEventListener('click', function () { var v = i.value.trim().toUpperCase(); if (v) scanned(v); else i.focus(); });
      if ('BarcodeDetector' in window && navigator.mediaDevices && navigator.mediaDevices.getUserMedia) {
        var v = document.createElement('video'); v.className = 'scan-v'; v.muted = true; v.setAttribute('playsinline', ''); b.appendChild(v);
        var r = el('p', 'टिकट क्यामेरा अगाडि राख्नुहोस् · Show the ticket'); r.className = 'scan-r'; r.setAttribute('role', 'status'); b.appendChild(r);
        navigator.mediaDevices.getUserMedia({ video: { facingMode: 'environment' } }).then(function (st) {
          if (!v.isConnected || $('sheet').hidden) { st.getTracks().forEach(function (t) { t.stop(); }); return; }
          scanStream = st; v.srcObject = st; v.play();
          var det = new window.BarcodeDetector({ formats: ['qr_code', 'code_128'] });
          (function look() {
            if (scanStream !== st) return;
            if (!v.isConnected || $('sheet').hidden) { scanStop(); return; }
            det.detect(v).then(function (r) { if (r && scanStream === st) r.slice(0, 3).forEach(function (x) { scanSeen(x.rawValue); }); setTimeout(look, 250); },
              function () { setTimeout(look, 500); });
          })();
        }).catch(function () { v.remove(); });
      }
      b.appendChild(el('p', 'वा बारकोड मुनिको कोड लेख्नुहोस् · Or type the code under the barcode'));
      b.appendChild(i); b.appendChild(ok);
    }, 'बन्द · Close');
  }
  /* bc1 (27 Dec 2026, owner: "4 anka ko number bus app ma halera chadhyo bhanne"): the number printed on the paper. Looked up in the
     list this phone already has, so the passenger's card shows with no signal too; the tap is queued like every other one. */
  function codeOpen() { return !$('sheet').hidden && !!document.querySelector('#shBody .code-i'); }
  function codeHit(v) {
    var by = {}, m = S.info && S.info.manifest;
    if (m && m.groups) m.groups.forEach(function (g) { g.pax.forEach(function (p) { if (p.code === v) (by[p.bid] = by[p.bid] || []).push({ p: p, stop: g.stop }); }); });
    return Object.keys(by).map(function (k) { return by[k]; });
  }
  function codeLook() {
    var i = document.querySelector('#shBody .code-i'), c = $('codeC'), r = document.querySelector('#shBody .scan-r'), v = i.value;
    c.textContent = ''; if (v.length !== 4) return;
    r.hidden = true;
    var h = codeHit(v);
    if (h.length !== 1) {
      if (!h.length && S.codeFor !== v) { S.codeFor = v; S.infoAt = 0; loadInfo(); }   // sold a minute ago: read the list once more
      scanSay(false, h.length ? 'दुई टिकटमा यही नम्बर — सूचीबाट नाम छान्नुहोस् · Two tickets: pick from the list' : 'यो बसमा यो नम्बर छैन · Not on this bus'); return;
    }
    var all = h[0], p = all[0].p, bk = bookingOf(S.info.manifest, p.bid), w = payWords(all.map(function (x) { return x.p; }).filter(function (x) { return x.pay; })[0] || p), q = brdPending(p.bid);
    var d = el('div'), t = el('div'); d.className = 'code-c'; t.className = 'top';
    t.appendChild(el('b', all.map(function (x) { return x.p.full || x.p.name; }).filter(function (x, k, a) { return a.indexOf(x) === k; }).join(', '))); t.appendChild(el('b', all.map(function (x) { return x.p.seatLabel || x.p.seat; }).join(' · '))); d.appendChild(t);
    [['चढ्ने · Pickup', all[0].stop], ['ओर्लने · Drop', p.drop], ['फोन · Phone', p.phone]].forEach(function (x) {
      if (!x[1]) return; var l = el('div'), b = el(x[1] === p.phone ? 'a' : 'b', x[1]); l.className = 'r'; if (x[1] === p.phone) b.href = 'tel:' + p.phone; l.appendChild(el('span', x[0])); l.appendChild(b); d.appendChild(l);
    });
    if (w[0]) { var y = el('div', w[0]); y.className = 'pay' + (w[1] ? ' owe' : ''); d.appendChild(y); }
    c.appendChild(d);
    if (p.pending) return;
    if (p.boarded && !p.listed) { scanSay(false, 'पहिल्यै चढिसक्यो · Already on board'); return; }
    if (q === 'board') { scanSay(null, '⏳ पठाउँदै · Sending'); return; }
    var due = bk.due > 0 && !p.got, ok = el('button', due ? bk.dueLabel + ' लिएँ, चढाउनुहोस् · Collected, board' : '✓ चढाउनुहोस् · Board'); ok.type = 'button'; ok.className = 'btn';
    S.sheetAt = Date.now() - 400;   // the last digit's tap never lands on the button
    ok.addEventListener('click', function () {
      if (!armed()) return;
      i.value = ''; c.textContent = ''; scanSay(null, '⏳ …'); mark('board', { bid: p.bid, qr: v, cash: due ? 1 : 0, idok: 1 }); i.focus();
    });
    c.appendChild(ok); i.blur();   // the keypad goes away, the card and the button are seen
  }
  function openCode() {
    scanStop(); S.codeFor = '';
    sheet('🔢 चढ्ने नम्बर · Boarding number', function (b) {
      var i = el('input'), c = el('div'), r = el('p', ''); i.className = 'code-i'; i.type = 'text'; i.inputMode = 'numeric'; i.maxLength = 4; i.autocomplete = 'off'; i.placeholder = '––––'; i.setAttribute('aria-label', 'टिकटको 4 अंकको नम्बर · The 4 digits on the ticket');
      r.className = 'scan-r'; r.hidden = true; r.setAttribute('role', 'status'); c.id = 'codeC';
      i.addEventListener('input', function () { i.value = i.value.replace(/[०-९]/g, function (x) { return x.charCodeAt(0) - 2406; }).replace(/\D/g, '').slice(0, 4); codeLook(); });
      b.appendChild(el('p', 'टिकटमा लेखेको 4 अंक सोध्नुहोस् · Ask for the 4 digits on the ticket')); b.appendChild(i); b.appendChild(r); b.appendChild(c);
    }, 'बन्द · Close');
    document.querySelector('#shBody .code-i').focus();
  }
  $('bCode').addEventListener('click', openCode);
  $('bScan').addEventListener('click', openScan); $('bScan2').addEventListener('click', openScan);
  function onEventDone(ev, d) {
    if (isBoard(ev)) {
      if (d.bid) { if (ev.kind === 'board' && !d.repeat) undoT[d.bid] = Date.now(); else if (ev.kind === 'board_undo') delete undoT[d.bid]; }
      if (S.scanBack === 'code' && $('sheet').hidden) { S.scanBack = false; openCode(); }
      if (S.scanBack && $('sheet').hidden) { S.scanBack = false; Object.keys(scanAt).forEach(function (c) { scanAt[c] = Date.now() + 20000; }); openScan(); }   // the ticket just settled is still in front of the camera
      S.infoAt = 0; loadInfo(); renderInfo();
      if (d.list) {
        var sk = Object.keys(d.skipped || {}).length;
        toast('✓ चढे · On board: ' + (d.name || '') + (sk ? ' — ' + sk + ' जना छुट्यो, सूची हेर्नुहोस् · ' + sk + ' left out, check the list' : ''), sk > 0);
        return;
      }
      if (d.state === 'boarded' && scanSay(true, (d.name || '') + ' · ' + (d.seats || []).join(', ') + (d.cut ? ' · 📍 ' + d.cut : ''))) return;
      toast((d.state === 'boarded' ? '✓ चढ्नुभयो · Boarded: ' : d.state === 'noshow' ? '✗ आएनन् · No-show: ' : '↩ ') + (d.name || '') + ' ' + (d.seats || []).join(', ') + (d.cut ? ' · 📍 ' + d.cut : ''));
      return;
    }
    if (d.nav && S.info) { S.info.nav = d.nav; renderInfo(); }
    if (d.rest) { S.rest = d.rest; renderRestBtn(); }
    S.infoAt = 0;   // fresh stops / passengers on the next tick
    /* a re-sent SOS the server already had: its first answer was lost (the driver saw
       "No signal"), so this is the first word that it reached the office */
    if (isAlert(ev)) { alertSent(ev.kind); return; }
    if (d.repeat) return;
    var msg = { stop_reached: '✓ ' + (ev.stop || '') + ' — पुग्यो · reached',
                delay: '✓ ढिलो ' + ev.minutes + ' मिनेट — अफिसलाई थाहा भयो · Office told',
                rest_start: '☕ आराम सुरु · Rest started', rest_end: '▶ आराम सकियो · Rest over — safe driving' }[ev.kind];
    if (msg) toast(msg);
  }
  function callOffice(box) {
    var c = S.cfg || {};
    if (!c.officeTel) return;
    var a = el('a', '📞 अफिसलाई फोन · Call office ' + (c.officePhone || ''));
    a.className = 'btn call2'; a.href = 'tel:' + c.officeTel;
    box.appendChild(a);
  }
  function alertSent(kind) {
    sheet(kind === 'sos' ? '✓ SOS पठाइयो · SOS sent' : '✓ अफिसलाई खबर गरियो · Office told', function (b) {
      var p = el('p', 'Owner र अफिसलाई बस, ठाउँ र समय सहित खबर गयो। सम्भव भए फोन पनि गर्नुहोस्। · The owner and the office have the bus, the place and the time. Call them too if you can.');
      p.className = 'mut'; b.appendChild(p); callOffice(b);
    }, 'बन्द · Close');
  }
  /* slow = the request was given up by the time limit: it may already be with the office, so the sheet says
     "may have been sent, trying again" instead of "no signal" (the re-send answers alertSent when it lands) */
  function sosOffline(slow) {
    sheet(slow ? '📶 नेट कमजोर · Weak signal' : '📶 नेट छैन · No signal', function (b) {
      var p = el('p', slow
        ? 'खबर पुगेको हुन सक्छ — फेरि पठाउँदै छ, पुगेपछि यहाँ देखिन्छ। अहिले नै अफिसलाई फोन गर्नुहोस्। · It may have been sent; trying again, you will see here when it lands. Call the office now.'
        : 'खबर फोनमा सुरक्षित छ — नेट आउनासाथ आफैँ जान्छ। अहिले नै अफिसलाई फोन गर्नुहोस्। · Saved on the phone; it goes by itself when there is signal. Call the office now.');
      p.className = 'mut'; b.appendChild(p); callOffice(b);
    }, 'बन्द · Close');
  }
  function toast(msg, bad) {
    var t = $('toast'); t.textContent = msg; t.className = 'toast' + (bad ? ' bad' : ''); t.hidden = false;
    clearTimeout(S.toastT); S.toastT = setTimeout(function () { t.hidden = true; }, 4500);
  }

  /* one bottom sheet: title + body built by the caller */
  function sheet(title, build, closeText) {
    clearTimeout(S.sosT); S.askT = 0;
    S.sheetAt = Date.now();
    $('shT').textContent = title; $('shErr').textContent = '';
    $('shClose').textContent = closeText || 'रद्द · Cancel';
    $('toast').hidden = true;   // never over the sheet's buttons
    var b = $('shBody'); b.textContent = '';
    build(b);
    $('sheet').hidden = false;
    var f = b.querySelector('button, a') || $('shClose');
    try { f.focus(); } catch (e) {}
  }
  function hideSheet() { clearTimeout(S.sosT); $('sheet').hidden = true; }
  /* the confirm buttons wake up 0.7 s after their sheet opens: the second tap of a double tap
     (or a pocket press) on SOS / Bus bigriyo lands on the new sheet and must not confirm it */
  function armed() { return Date.now() - (S.sheetAt || 0) >= 700; }
  /* closed by the crew: a boarding question closed this way means "not boarded" */
  function closeSheet() {
    var t = S.askT; S.askT = 0; S.scanBack = false; hideSheet();
    if (t) { askDrop(function (e) { return e.t === t; }); renderInfo(); toast('चढाइएन · Not boarded', true); }
  }
  $('shClose').addEventListener('click', closeSheet);
  $('sheet').addEventListener('click', function (e) { if (e.target === this) closeSheet(); });
  document.addEventListener('keydown', function (e) { if (e.key === 'Escape' && !$('sheet').hidden) closeSheet(); });
  function chip(text, onPick) {
    var c = el('button', text); c.type = 'button'; c.className = 'chip';
    c.addEventListener('click', function () { onPick(c); });
    return c;
  }
  function only(box, on) { box.querySelectorAll('.chip').forEach(function (x) { x.classList.toggle('on', x === on); }); }
  function textBox(ph) { var i = document.createElement('input'); i.type = 'text'; i.maxLength = 120; i.placeholder = ph; i.setAttribute('aria-label', ph); return i; }

  /* Stop pugyo: the route's stops, the next one marked */
  $('aStop').addEventListener('click', function () {
    var nav = S.info && S.info.nav;
    sheet('📍 कुन स्टप पुग्नुभयो? · Which stop?', function (b) {
      if (!nav || !nav.stops || !nav.stops.length) {
        var p = el('p', 'The stop list needs the internet once. · स्टप सूची आउन नेट चाहिन्छ।'); p.className = 'mut'; b.appendChild(p); return;
      }
      var nextIdx = nav.passedIdx + 1;
      nav.stops.forEach(function (s, i) {
        var x = el('button'); x.type = 'button';
        x.className = 'stopb' + (i <= nav.passedIdx ? ' past' : '') + (i === nextIdx ? ' next' : '');
        x.appendChild(el('b', s.name));
        x.appendChild(el('small', (s.type === 'drop' ? 'Drop · झर्ने' : 'Pickup · चढ्ने') + (s.time ? ' · ' + s.time : '') + (i === nextIdx ? ' · अर्को · next' : '')));
        x.addEventListener('click', function () {
          hideSheet();
          nav.passedIdx = i; nav.next = nav.stops[i + 1] ? nav.stops[i + 1].name : null;
          nav.stops.forEach(function (st, k) { st.passed = k <= i; });
          renderInfo();
          report('stop_reached', { stop: s.name });
        });
        b.appendChild(x);
      });
      var nx = b.querySelector('.next');
      if (nx) setTimeout(function () { try { nx.scrollIntoView({ block: 'center' }); nx.focus(); } catch (e) {} }, 30);
    });
  });

  /* Dhilo: minutes + why */
  $('aDelay').addEventListener('click', function () {
    var pick = { m: null, why: '' };
    sheet('⏱ कति ढिलो? · How late?', function (b) {
      b.appendChild(el('label', 'Minutes late · मिनेट'));
      var mins = el('div'); mins.className = 'chips';
      var inp = document.createElement('input'); inp.type = 'number'; inp.inputMode = 'numeric'; inp.min = '5'; inp.max = '600';
      inp.placeholder = 'अरू · other (5-600)'; inp.setAttribute('aria-label', 'Minutes late');
      [15, 30, 45, 60, 90, 120].forEach(function (m) { mins.appendChild(chip(m + ' मि', function (c) { pick.m = m; inp.value = ''; only(mins, c); })); });
      inp.addEventListener('input', function () { pick.m = parseInt(inp.value, 10) || null; only(mins, null); });
      b.appendChild(mins); b.appendChild(inp);
      b.appendChild(el('label', 'Why · किन'));
      var why = el('div'); why.className = 'chips';
      ['जाम · Traffic', 'बोर्डर · Border', 'यात्रु पर्खाइ · Waiting for passengers', 'बाटो खराब · Bad road', 'मौसम · Weather', 'खाना · Meal halt']
        .forEach(function (r) { why.appendChild(chip(r, function (c) { pick.why = pick.why === r ? '' : r; only(why, pick.why ? c : null); })); });
      b.appendChild(why);
      var note = textBox('छोटो कुरा · short note (optional)'); b.appendChild(note);
      var go = el('button', 'अफिसलाई पठाउनुहोस् · Send'); go.type = 'button'; go.className = 'btn';
      go.addEventListener('click', function () {
        var m = pick.m;
        if (!m || m < 5 || m > 600) { $('shErr').textContent = '5 देखि 600 मिनेट छान्नुहोस् · Pick 5 to 600 minutes.'; return; }
        hideSheet();
        report('delay', { minutes: m, note: [pick.why, note.value.trim()].filter(Boolean).join(' — ').slice(0, 200) });
      });
      b.appendChild(go);
    });
  });

  /* Bus bigriyo: what broke, then the office is told at once */
  $('aBreak').addEventListener('click', function () {
    var pick = '';
    sheet('🛠 बस बिग्रियो · Bus breakdown', function (b) {
      var p = el('p', 'Owner र अफिसलाई तुरुन्त खबर जान्छ, ठाउँ (GPS) सहित। · The owner and the office are told at once, with the place.'); p.className = 'mut'; b.appendChild(p);
      var what = el('div'); what.className = 'chips';
      ['टायर पन्चर · Puncture', 'इन्जिन · Engine', 'ब्रेक · Brakes', 'AC', 'दुर्घटना · Accident', 'अरू · Other']
        .forEach(function (r) { what.appendChild(chip(r, function (c) { pick = pick === r ? '' : r; only(what, pick ? c : null); })); });
      b.appendChild(what);
      var note = textBox('के भयो? · what happened (optional)'); b.appendChild(note);
      var go = el('button', 'खबर पठाउनुहोस् · Tell the office'); go.type = 'button'; go.className = 'btn warnb';
      go.addEventListener('click', function () {
        if (!armed()) return;
        hideSheet();
        report('breakdown', { note: [pick, note.value.trim()].filter(Boolean).join(' — ').slice(0, 200) });
      });
      b.appendChild(go);
      callOffice(b);
    });
  });

  /* SOS: a second, deliberate tap - a pocket or a bump on the dashboard never sends it */
  /* pro1 (24 Dec 2026): the office's messages stay on top until the crew taps "Seen" (that is what the office reads back) */
  var msgSeen = {};
  function crewMsgs(list) {
    var box = $('crewMsgs');
    if (!box || !Array.isArray(list)) return;
    var fresh = false;
    list.forEach(function (m) {
      if (!m || !m.id || msgSeen[m.id]) return;
      msgSeen[m.id] = 1; fresh = true;
      var c = el('div', ''); c.className = 'card'; c.setAttribute('role', 'alert');
      c.style.cssText = 'margin-bottom:12px;border-left:6px solid ' + (m.urgent ? '#DC2626' : '#F07C1F');
      var t = el('b', '📣 ' + (m.title || '')); t.style.cssText = 'display:block;font-size:18px';
      var p = el('p', m.body || ''); p.style.cssText = 'margin:6px 0 10px;font-size:16px';
      c.appendChild(t); c.appendChild(p);
      if (m.tel) { var a = el('a', '📞 ' + m.tel); a.href = 'tel:' + m.tel; a.className = 'btn call2'; c.appendChild(a); }
      var b = el('button', '✓ देखेँ · Seen'); b.type = 'button'; b.className = 'btn go';
      b.addEventListener('click', function () {
        b.disabled = true;
        api('POST', { action: 'ack', ids: [m.id] }).then(function (j) {
          if (j.ok) c.remove(); else { b.disabled = false; toast(j.error || 'फेरि थिच्नुहोस् · Tap again', true); }
        }).catch(function () { b.disabled = false; toast('सिग्नल छैन — फेरि थिच्नुहोस् · No signal, tap again', true); });
      });
      c.appendChild(b); box.appendChild(c);
    });
    if (fresh) buzz();
  }
  /* pro1: an SOS from the bus-choice page. The server takes it without a trip (api/driver.php action sos). It is sent
     until the server answers: `t` names this one tap, so a second try is never a second alarm. */
  var SOSK = 'shg_drv_sos0';
  function sosNoTrip(ev, again) {
    sosAt = Date.now();
    lsSet(SOSK, JSON.stringify(ev));   // the page may be closed before it got through
    var place = function (lat, lng) { if (lat != null) { ev.lat = +lat.toFixed(7); ev.lng = +lng.toFixed(7); } };
    var go = function (n) {
      toast('🆘 पठाउँदै… · Sending…');
      api('POST', ev).then(function (j) {
        if (j.ok) { lsSet(SOSK, null); alertSent('sos'); return; }
        if (j.status >= 500 && n < 20) { setTimeout(function () { go(n + 1); }, 4000); return; }
        if (j.status < 500) lsSet(SOSK, null);
        toast(j.error || 'अफिसमा फोन गर्नुहोस् · Call the office', true);
      }).catch(function () {
        toast('सिग्नल छैन — फेरि पठाउँदै, फोन पनि गर्नुहोस् · No signal, trying again. Call too.', true);
        if (n < 100) setTimeout(function () { go(n + 1); }, 4000);
      });
    };
    if (again) { go(0); return; }
    var sent = false, once = function () { if (!sent) { sent = true; go(0); } };
    if (navigator.geolocation) navigator.geolocation.getCurrentPosition(function (p) { place(p.coords.latitude, p.coords.longitude); once(); }, once, { enableHighAccuracy: true, timeout: 5000, maximumAge: 120000 });
    setTimeout(once, 5500);   // never waits longer for a place
  }
  function sosResume() {   // an SOS of the last 30 minutes that never got through is sent now (same `t` = the same alarm)
    var e0 = null; try { e0 = JSON.parse(lsGet(SOSK) || 'null'); } catch (e) {}
    if (e0 && e0.t && Date.now() - e0.t < 1800000) sosNoTrip(e0, true); else lsSet(SOSK, null);
  }
  $('aSos0').addEventListener('click', function () { askSos(); });
  $('aSos').addEventListener('click', function () { askSos(); });
  function askSos() {
    sheet('🆘 SOS पठाउने? · Send SOS?', function (b) {
      var p = el('p', 'Owner र अफिसलाई तुरुन्त खबर जान्छ — बस, ठाउँ र समय सहित। गल्तीले थिच्नुभयो भने रद्द थिच्नुहोस्। · The owner and the office are alerted at once with the bus, the place and the time. Tapped by mistake? Press Cancel.');
      p.className = 'mut'; b.appendChild(p);
      var go = el('button', 'हो, SOS पठाउनुहोस् · YES, SEND SOS'); go.type = 'button'; go.className = 'btn sos';
      go.style.fontSize = '20px';
      go.addEventListener('click', function () { if (!armed()) return; hideSheet(); if (S.trip) report('sos'); else sosNoTrip({ action: 'sos', t: Date.now() }); });
      b.appendChild(go);
      callOffice(b);
    });
    $('shClose').focus();   // Cancel first: Enter on a stray keyboard cancels, never sends
    S.sosT = setTimeout(hideSheet, 15000);
  }

  /* Aaram suru / Aaram sakiyo */
  function renderRestBtn() {
    var r = !!(S.rest && S.rest.resting), b = $('aRest');
    b.textContent = ''; b.appendChild(document.createTextNode(r ? '▶ आराम सकियो' : '☕ आराम सुरु')); b.appendChild(el('small', r ? 'End rest' : 'Start rest'));
    b.classList.toggle('on', r);
    b.setAttribute('aria-pressed', r ? 'true' : 'false');
  }
  $('aRest').addEventListener('click', function () {
    var resting = !!(S.rest && S.rest.resting), nowS = Math.round((Date.now() - S.skew) / 1000);
    S.rest = resting ? { resting: false, sinceTs: null, lastEndTs: nowS } : { resting: true, sinceTs: nowS, lastEndTs: S.rest ? S.rest.lastEndTs : null };
    renderRestBtn(); renderDrive(Date.now()); lastBan = null; banners(Date.now());
    report(resting ? 'rest_end' : 'rest_start');
  });

  /* END TRIP: hold for 2 seconds, so a bump on the dashboard never ends it */
  (function () {
    var b = $('bEnd'), fill = $('endFill'), t0 = 0, raf = 0;
    function step() {
      var p = Math.min(1, (Date.now() - t0) / 2000); fill.style.width = (p * 100) + '%';
      if (p >= 1) { cancel(); endTrip(); return; }
      raf = requestAnimationFrame(step);
    }
    function cancel() { t0 = 0; cancelAnimationFrame(raf); fill.style.width = '0'; }
    b.addEventListener('pointerdown', function (e) { e.preventDefault(); t0 = Date.now(); raf = requestAnimationFrame(step); });
    ['pointerup', 'pointerleave', 'pointercancel'].forEach(function (ev) { b.addEventListener(ev, function () { if (t0) cancel(); }); });
    b.addEventListener('keydown', function (e) { if (e.key === 'Enter' || e.key === ' ') { e.preventDefault(); endTrip(); } });
  })();
  function endTrip() {
    if (!S.trip || S.ending) return;
    S.ending = true; $('eRun').textContent = 'Ending… · समाप्त हो रही है…';
    var trip = S.trip;
    var tries = 0;
    (function sendRest() {
      /* the fixes AND the button taps still on the phone go first (10 s at most): after END TRIP
         the taps are wiped, so an SOS saved in a dead zone must not be lost behind it */
      flush(); flushEvents(false);
      if (asks().length) { S.ending = false; $('eRun').textContent = '✋ पहिला यात्रुको जवाफ दिनुहोस् · Answer the boarding question first'; showAsk(); return; }
      if ((S.sending || S.evSending || evPending('')) && tries++ < 20) { setTimeout(sendRest, 500); return; }
      api('POST', { action: 'end', tripId: trip.tripId }).then(function (j) {
        S.ending = false;
        if (j.ok || j.status === 409) { stopGps(); S.trip = null; lsSet(K.trip, null); qDrop(-1, 0); clearTripData(); $('eRun').textContent = ''; loadMe(); }
        else $('eRun').textContent = j.error || 'Could not end the trip.';
      }).catch(function () { S.ending = false; $('eRun').textContent = 'No internet. The trip ends when you have signal; tracking stays on. · इंटरनेट आने पर दोबारा दबाएं।'; });
    })();
  }

  /* app1226: leaving a wrong bus used to END that bus's trip for its real crew */
  $('bWrong').addEventListener('click', function () {
    if (!S.trip) return;
    var trip = S.trip;
    sheet('↩ यो बस होइन? · Wrong bus?', function (b) {
      b.appendChild(el('p', (trip.bus || trip.route || '') + ' — यो बसको यात्रा समाप्त हुँदैन, यो फोनले मात्र छोड्छ। · The trip is not ended, only this phone leaves it.'));
      var ok = el('button', 'हो, अर्को बस छान्छु · Yes, pick another'); ok.type = 'button'; ok.className = 'btn warnb'; b.appendChild(ok);
      ok.addEventListener('click', function () {
        if (!armed()) return; hideSheet();
        api('POST', { action: 'release', tripId: trip.tripId }).then(function (j) {
          if (!j.ok && j.status !== 409) { toast(j.error || 'भएन · Not done', true); return; }
          stopGps(); S.trip = null; lsSet(K.trip, null); qDrop(-1, 0); clearTripData(); loadMe();
        }).catch(function () { toast('सिग्नल छैन — फेरि थिच्नुहोस् · No signal, tap again', true); });
      });
    });
  });

  /* ---------- boot ---------- */
  if ('serviceWorker' in navigator) {
    navigator.serviceWorker.register('/driver/sw.php', { scope: '/driver/' }).catch(function () {});
  }
  /* Opened from the member portal (/me/ → Start bus location) when this browser refused to
     store the sign-in: the token comes once in the #fragment (never sent to the server, never
     in a Referer) and is wiped from the address bar at once. */
  var hm0 = /^#t=([a-f0-9]{48})$/.exec(location.hash || '');
  if (hm0) {
    lsSet(K.token, hm0[1]); S.token = hm0[1];
    try { history.replaceState(null, '', location.pathname); } catch (e) {}
  }
  S.token = S.token || lsGet(K.token);
  try { S.cfg = JSON.parse(lsGet(K.cfg) || '{}') || {}; } catch (e) { S.cfg = {}; }
  try { var nc = JSON.parse(lsGet(K.net) || 'null'); if (nc) netCfg({ netTimeoutSec: nc.t, clockFix: nc.c }); } catch (e) {}
  roleText();
  try { S.trip = JSON.parse(lsGet(K.trip) || 'null'); } catch (e) { S.trip = null; }
  if (S.pairing && S.token && S.trip) startGps();   /* the points are kept while the link is being opened */
  if (S.pairing || !S.token) { show('vLogin'); return; }
  if (S.trip) run();       // resume at once, even with no network
  if (lsGet(SOSK)) sosResume();
  loadMe();
})();
</script>
</body>
</html>
