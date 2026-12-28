/* =====================================================================
 *  16-lazy.js — the parts of the customer app that no first screen needs.
 *
 *  Split out of 13-admin-routes.js on 11 Sep 2026 (perf pass): the unified
 *  live map + full India/Nepal map (Leaflet, dead since #/track redirected
 *  to #/nav), the Trip Companion (#/trip/PNR, live GPS rail, checklist) and
 *  the SHG Sahayak assistant (rule-based chat, voice search, the agent
 *  application form and the home timetable box). Loaded by shgLazyLoad()
 *  in 13-admin-routes.js: on the first tap that needs it, else on the first
 *  idle moment after `load`. Classic script — same globals as the bundle;
 *  it REPLACES the stubs renderTrip / cleanupTrip / cleanupTracker.
 *  Nothing here runs before the DOM is complete, so no load listeners.
 * ===================================================================== */
/* 5 Oct 2026 cleanup: the old Leaflet live map / full India-Nepal map (#/track,
   ~49 KB, unreachable since #/track redirects to #/nav — 15-nav.js) was removed.
   cleanupTracker() stays as the no-op stub in 13-admin-routes.js. */

/* ================================================================
   [JS] 13b. TRIP COMPANION — ixigo-style "My Trip" per PNR
   Firebase live tracking, weather, leave-by, phase management.
   Replaces the old static Track My Bus with a rich trip experience.
================================================================ */
var TC = {
  pnr: null, booking: null, tripId: null,
  phase: 0,  // 0=pre-trip, 1=departure, 2=live, 3=arrived
  map: null, busMarker: null, paxMarker: null,
  watchId: null, fbRef: null, fbUnsub: null,
  countdownT: null, geoT: null, manualT: null, wxFetched: false,
  lastBusPos: null, targetBusPos: null, interpFrame: null,
  routeCoords: null, routeCumKm: null, routeTotalKm: 1375
};

function renderTrip(pnr) {
  TC.pnr = pnr;
  TC.booking = null;
  if (DB && DB.bookings) {
    TC.booking = DB.bookings.find(function(b) { return b.id === pnr; }) || null;
  }
  tcPopulateHero();
  tcPopulateChecklist();
  tcDeterminePhase();
  tcPopulateCards();
  tcFetchWeather();
  tcStartLeaveBy();
  tcStartCountdown();
  tcInitLiveTimeline();
  tcInitFirebase();
  tcInitManualLive();
}

/* ---------------------------------------------------------------------
   8 Oct 2026 — the Trip Companion counts to THIS passenger's pickup and
   shows THIS passenger's bus (D6-10, D6-M1, D7-03, D7-04).

   tcPickupTs(b) is the client twin of the server's Boarding::pickupTs():
   the "@ HH:MM" on the passenger's own stop label, else the leg / route
   departure, as India time (IST, +05:30) whatever the phone's own zone; a
   pickup more than an hour EARLIER than the departure is past midnight on
   the same run (a 13:00 coach reaches a 00:30 pickup the next day). It used
   to be a hard-coded 08:15 from Surat for everybody. depTimestamp() is left
   alone: refunds / cancellation are the owner's, by hand.
   ------------------------------------------------------------------- */
function tcHm(s) {
  var m = String(s || '').match(/^\s*([0-2]?\d):([0-5]\d)/);
  return (m && +m[1] < 24) ? [+m[1], +m[2]] : null;
}
function tcPickupTs(b) {
  if (!b || !/^\d{4}-\d{2}-\d{2}$/.test(String(b.date || ''))) return 0;
  var rt = (typeof routeById === 'function' && routeById(b.routeId)) || {};
  var dep = tcHm(b.depTime) || tcHm(rt.depTime);
  var pick = tcHm(b.boardingTime) || tcHm((typeof parseBP === 'function' ? parseBP(b.boarding || '') : {}).time) || dep;
  if (!pick) return 0;
  var p = String(b.date).split('-').map(Number);
  var ts = Date.UTC(p[0], p[1] - 1, p[2], pick[0], pick[1]) - 330 * 60000;
  if (dep && (pick[0] * 60 + pick[1]) < (dep[0] * 60 + dep[1]) - 60) ts += 86400000;
  return ts;
}
/* When the coach reaches the end of the line: the route's arrival time plus
   its day offset (from the route's own departure day). The server's
   'arrived' flag wins; with no arrival time on the route, 40 h after the
   departure is the generous fallback (the run takes ~30 h). */
function tcArriveTs(b) {
  if (!b || !/^\d{4}-\d{2}-\d{2}$/.test(String(b.date || ''))) return 0;
  var rt = (typeof routeById === 'function' && routeById(b.routeId)) || {};
  var p = String(b.date).split('-').map(Number);
  var dep = tcHm(b.depTime) || tcHm(rt.depTime) || [0, 0];
  var depTs = Date.UTC(p[0], p[1] - 1, p[2], dep[0], dep[1]) - 330 * 60000;
  var arr = tcHm(rt.arrTime);
  if (!arr) return depTs + 40 * 3600000;
  var ts = Date.UTC(p[0], p[1] - 1, p[2] + (parseInt(rt.dayOffset, 10) || 0), arr[0], arr[1]) - 330 * 60000;
  return ts > depTs ? ts : depTs + 40 * 3600000;
}
/* "21:00 IST" for an epoch, whatever the phone's zone. */
function tcIst(ts) {
  var d = new Date(ts + 330 * 60000);
  var h = d.getUTCHours(), m = d.getUTCMinutes();
  return (h < 10 ? '0' : '') + h + ':' + (m < 10 ? '0' : '') + m + ' IST';
}
/* The key the tracker accepts: the track token in trackUrl (Ticket::trackToken),
   else the ticket download key; a signed-in owner needs neither. */
function tcTrackKey(b) {
  var k = '';
  try { if (b && b.trackUrl) k = new URL(String(b.trackUrl), location.origin).searchParams.get('k') || ''; } catch (e) {}
  return k || (b && b.dlKey) || '';
}
function tcTownKey(label) {
  var s = String(label || '').replace(/\[[^\]]*\]/g, ' ').replace(/@.*$/, ' ');
  s = s.split(/[—–\-·|,(]/)[0] || s;
  try { return s.replace(/[^\p{L}\p{N}]+/gu, '').toLowerCase(); } catch (e) { return s.replace(/\W+/g, '').toLowerCase(); }
}
/* The OFFICIAL coordinates of the passenger's pickup, or null: the
   [lat,lng] the office set on the stop label, else the route's own pickup
   row (/api/timetable.php, the same route_stops the server uses). Never the
   Surat / ROUTE_STOPS fallback — a guessed position is worse than none. */
function tcPickupGeo(b) {
  var bp = (typeof parseBP === 'function') ? parseBP((b && b.boarding) || '') : {};
  if (bp.lat != null && bp.lng != null && isFinite(bp.lat) && isFinite(bp.lng)) return Promise.resolve({ lat: bp.lat, lng: bp.lng });
  return tcRouteStopsFromDb().then(function (stops) {
    var mine = tcTownKey(b && b.boarding);
    var hit = (stops || []).filter(function (s) { return s.kind === 'pickup' && mine && tcTownKey(s.name) === mine; })[0];
    return hit ? { lat: hit.lat, lng: hit.lng } : null;
  }).catch(function () { return null; });
}

/* "Where is my bus?" banner (D7-03): asks /api/whereis.php for THIS ticket
   (pnr + its track key) — the server answers live only when the coach's fix
   is fresh, on this route and the only trip of it on the road, and gives an
   honest "last seen … not live" during a signal gap. The old banner showed
   the anonymous `livebus` key (any coach, any day) as everybody's bus, and
   the /api/eta.php guess for "a route". Polled only around travel time. */
function tcRenderWhere(d) {
  var box = document.getElementById('tcManualLive');
  if (!box) return;
  var stopEl = document.getElementById('tlbStop'), nextEl = document.getElementById('tlbNext'), agoEl = document.getElementById('tlbAgo');
  box.classList.remove('not-live', 'trip-cx');
  if (!d || (!d.live && !d.lastKnown)) { box.hidden = true; TC.liveGps = false; return; }
  if (d.live) {
    var s = d.stop || '';
    if (stopEl) stopEl.textContent = d.passed ? tf('tcLivePassed', { s: s }) : (d.etaMin != null && s ? tf('tcLiveAt', { n: d.etaMin, s: s }) : t('tcLiveOn'));
    if (nextEl) nextEl.textContent = (d.km != null && !d.passed) ? '~' + d.km + ' km' : '';
    if (agoEl) {
      var age = (d.fixAge != null) ? Math.round(d.fixAge / 60) : null;
      agoEl.textContent = (age == null ? '' : (age < 1 ? 'just now' : age + 'm ago')) + (d.kmh != null ? ' · ' + d.kmh + ' km/h' : '');
    }
    TC.liveGps = true;
    if (TC.map && d.lat != null && d.lng != null && typeof tcUpdateBusPosition === 'function') {
      var key = String(d.lat) + ',' + String(d.lng);
      if (TC.lastLiveKey !== key) { TC.lastLiveKey = key; try { tcUpdateBusPosition({ lat: d.lat, lng: d.lng, bearing: null, speed: d.kmh != null ? d.kmh / 3.6 : null }); } catch (e) {} }
    }
  } else {
    if (stopEl) stopEl.textContent = tf('tcLastSeen', { s: d.lastStop || '—', m: d.lastAgeMin != null ? d.lastAgeMin : '?' });
    if (nextEl) nextEl.textContent = '';
    if (agoEl) agoEl.textContent = '';
    box.classList.add('not-live');
    TC.liveGps = false;
  }
  box.hidden = false;
}
function tcInitManualLive() {
  if (TC.manualT != null) { clearInterval(TC.manualT); TC.manualT = null; }
  var box = document.getElementById('tcManualLive');
  if (box) { box.hidden = true; box.classList.remove('not-live', 'trip-cx'); }
  TC.liveGps = false;
  var b = TC.booking;
  if (!b || b.status !== 'confirmed') return;
  /* the office cancelled this departure: say so, nothing to track */
  if (b.tripStatus === 'cancelled' || (b.live_status && b.live_status.key === 'trip_cancelled')) {
    var se = document.getElementById('tlbStop'), ne = document.getElementById('tlbNext'), ae = document.getElementById('tlbAgo');
    if (se) se.textContent = t('tripCxT');
    if (ne) ne.textContent = tf('tripCxP', { p: (typeof S === 'function' ? S().phone : '') });
    if (ae) ae.textContent = '';
    if (box) { box.classList.add('trip-cx'); box.hidden = false; }
    return;
  }
  var pick = tcPickupTs(b);
  var now = Date.now();
  /* next week's ticket has no bus on the road: no position at all */
  if (!pick || now < pick - 6 * 3600000 || now > tcArriveTs(b) + 2 * 3600000) return;
  var k = tcTrackKey(b), pnr = b.id;
  var pull = function () {
    if (TC.pnr !== pnr) return;
    fetch('/api/whereis.php?pnr=' + encodeURIComponent(pnr) + (k ? '&k=' + encodeURIComponent(k) : ''), { credentials: 'same-origin', cache: 'no-store' })
      .then(function (r) { return r.ok ? r.json() : null; })
      .then(function (j) { if (TC.pnr === pnr) tcRenderWhere(j && j.ok ? j.data : null); })
      .catch(function () {});
  };
  pull();
  /* whereis allows 120 / min per IP. 10 Oct 2026 (perf): no request and no
     redraw while the tab is hidden - the next 45 s tick after it is back. */
  TC.manualT = setInterval(function () { if (!document.hidden) pull(); }, 45000);
}

function cleanupTrip() {
  if (TC.watchId != null) { navigator.geolocation.clearWatch(TC.watchId); TC.watchId = null; }
  if (TC.fbUnsub) { TC.fbUnsub(); TC.fbUnsub = null; }
  if (TC.interpFrame != null) { cancelAnimationFrame(TC.interpFrame); TC.interpFrame = null; }
  if (TC.countdownT != null) { clearInterval(TC.countdownT); TC.countdownT = null; }
  if (TC.manualT != null) { clearInterval(TC.manualT); TC.manualT = null; }
  if (TC.geoT != null) { clearInterval(TC.geoT); TC.geoT = null; }
  TC.map = null; TC.busMarker = null; TC.paxMarker = null;
  TC.wxFetched = false; TC.lastBusPos = null; TC.targetBusPos = null;
  if (typeof ltStop === 'function') ltStop(false);
}

/* ================================================================
   [JS] 13b-LT. LIVE GPS TIMELINE — self-contained, phone-GPS-driven
   all-stops tracker inside the Trip Companion. NO map library, NO
   Firebase: the passenger's own phone GPS drives the bus position,
   projected onto the ROUTE_STOPS corridor (cumulative km) to give
   progress · speed · distance-remaining · ETA · next halt. Runs even
   offline. Kept fully independent of the MapLibre live section
   (tcLiveSection) so it can never break it. Cleared by cleanupTrip().
================================================================ */
/* destKm / endKm: Surat -> Rupaidiha road km (measured 9 Oct 2026); the rail
   rebuilds from the API values once shgSyncRouteStops() (10-track.js) lands. */
var LT = { watchId: null, built: false, lastFix: null, spd: [], destKm: 1688, endKm: 1688, synced: false };

function ltAmenStr(s) {
  if (!s || !s.amen) return '';
  var a = [];
  if (s.amen.meal || s.amen.lunch) a.push('🍽️');
  if (s.amen.fuel) a.push('⛽');
  if (s.amen.wash) a.push('🚻');
  if (s.amen.prayer) a.push('🙏');
  if (s.amen.hosp) a.push('🏥');
  if (s.amen.police) a.push('👮');
  if (s.amen.hotel) a.push('🏨');
  if (s.amen.border) a.push('🛃');
  return a.join(' ');
}

function ltStatus(msg, cls) {
  var el = $('#ltStatus'); if (!el) return;
  el.textContent = msg || '';
  el.className = 'lt-status' + (cls ? ' ' + cls : '');
}

/* Build the all-stops rail once and wire the Start/Pause buttons. */
function tcInitLiveTimeline() {
  var rail = $('#ltRail'); if (!rail) return;
  /* 9 Oct 2026: km + halts from /api/timetable.php (10-track.js keeps the
     arrays in step); the hard-coded corridor is only the offline copy. Rebuild
     once when the API answer lands, unless the passenger already pressed Start. */
  if (!LT.synced && typeof shgSyncRouteStops === 'function') {
    LT.synced = true;
    shgSyncRouteStops().then(function (ok) { if (ok && !LT.watchId && $('#ltRail')) tcInitLiveTimeline(); });
  }
  var cnt = $('#ltCount'); if (cnt) cnt.textContent = ROUTE_STOPS.length;
  LT.endKm = ROUTE_STOPS[ROUTE_STOPS.length - 1].km || 1688;

  var b = TC.booking;
  var destName = tcDestName(b) || 'Rupaidiha';
  var destStop = ROUTE_STOPS.find(function (s) { return s.name === destName; }) || ROUTE_STOPS[ROUTE_STOPS.length - 1];
  LT.destKm = destStop.km || LT.endKm;

  var html = '<div class="lt-fill" id="ltFill"></div><div class="lt-bus" id="ltBus" style="display:none">🚌</div>';
  /* Halts (≈ approximate) sit between the stops by road km; they carry no
     data-i, so the progress painter below only ever counts real stops. */
  var halts = (typeof ROUTE_HALTS !== 'undefined' ? ROUTE_HALTS : []).filter(function (h) { return h.km != null; });
  var hIcon = { breakfast: '🍳', lunch: '🍛', dinner: '🍽️', meal: '🍽️', tea: '☕', fuel: '⛽', rest: '🛏️', border: '🛂' };
  var hi = 0;
  ROUTE_STOPS.forEach(function (s, i) {
    while (hi < halts.length && halts[hi].km < s.km) {
      var h = halts[hi++];
      html += '<div class="lt-stop lt-halt" style="opacity:.86"><div class="lt-marker"><span class="lt-dot" style="width:9px;height:9px;left:9px;top:6px;border-color:var(--orange)"></span></div>'
        + '<div class="lt-info"><div class="lt-name" style="font-weight:600">' + (hIcon[h.kind] || '•') + ' ' + esc(h.name)
        + ' <span class="lt-km">' + [h.time ? (h.approx ? '≈' : '') + esc(h.time) : '', h.haltMin ? h.haltMin + ' min' : ''].filter(Boolean).join(' · ') + '</span></div></div></div>';
    }
    var amen = ltAmenStr(s);
    html += '<div class="lt-stop" data-i="' + i + '">'
      + '<div class="lt-marker"><span class="lt-dot"></span></div>'
      + '<div class="lt-info"><div class="lt-name">' + (s.flag ? s.flag + ' ' : '') + esc(s.name)
      + '</div>'
      + (amen ? '<div class="lt-amen">' + amen + '</div>' : '')
      + '</div></div>';
  });
  rail.innerHTML = html;
  LT.built = true;

  var startBtn = $('#ltStartBtn'), stopBtn = $('#ltStopBtn');
  if (startBtn) startBtn.onclick = ltStart;
  if (stopBtn) stopBtn.onclick = function () { ltStop(true); };

  // Static starting state: highlight the boarding stop, no bus yet.
  var board = (b && b.boarding && parseBP ? parseBP(b.boarding).name : (b && b.boarding)) || ROUTE_STOPS[0].name;
  var bi = ROUTE_STOPS.findIndex(function (s) { return s.name === board; });
  if (bi < 0) bi = 0;
  requestAnimationFrame(function () { ltMarkProgress(ROUTE_STOPS[bi].km, bi, 0, false); });
}

/* Vertical pixel centre of stop i's dot, relative to the rail. */
function ltDotCenterY(i) {
  var rail = $('#ltRail'); if (!rail) return 0;
  var row = rail.querySelector('.lt-stop[data-i="' + i + '"]');
  return row ? row.offsetTop + 11 : 0;
}

/* Repaint stop states + move the bus marker / progress fill. */
function ltMarkProgress(progressKm, segIdx, t, moving) {
  var rail = $('#ltRail'); if (!rail) return;
  var last = ROUTE_STOPS.length - 1;
  if (segIdx < 0) segIdx = 0; if (segIdx > last) segIdx = last;
  $$('.lt-stop[data-i]', rail).forEach(function (r) {
    var i = +r.getAttribute('data-i');
    r.classList.remove('done', 'here', 'next');
    if (ROUTE_STOPS[i].km <= progressKm + 0.5) r.classList.add('done');
  });
  var hereRow = rail.querySelector('.lt-stop[data-i="' + segIdx + '"]');
  var nextRow = rail.querySelector('.lt-stop[data-i="' + Math.min(segIdx + 1, last) + '"]');
  if (hereRow) hereRow.classList.add('here');
  if (nextRow && segIdx < last) nextRow.classList.add('next');

  var bus = $('#ltBus'), fill = $('#ltFill');
  var y0 = ltDotCenterY(0);
  var ya = ltDotCenterY(segIdx), yb = ltDotCenterY(Math.min(segIdx + 1, last));
  var busY = ya + (yb - ya) * Math.max(0, Math.min(1, t || 0));
  if (fill) { fill.style.top = y0 + 'px'; fill.style.height = Math.max(0, busY - y0) + 'px'; }
  if (bus && moving) { bus.style.display = 'block'; bus.style.top = (busY - 9) + 'px'; }
}

/* Project a lat/lng onto the route polyline (equirectangular planar
   approximation — accurate enough over this corridor). Returns the
   travelled km, the segment index + fraction, off-route km, and the
   index of the nearest named stop. */
function ltProject(lat, lng) {
  var refLat = lat * Math.PI / 180, R = 6371;
  function xy(la, lo) { return { x: R * (lo * Math.PI / 180) * Math.cos(refLat), y: R * (la * Math.PI / 180) }; }
  var P = xy(lat, lng);
  var best = { d: Infinity, seg: 0, t: 0, km: 0 };
  for (var i = 0; i < ROUTE_STOPS.length - 1; i++) {
    var A = xy(ROUTE_STOPS[i].lat, ROUTE_STOPS[i].lng), B = xy(ROUTE_STOPS[i + 1].lat, ROUTE_STOPS[i + 1].lng);
    var ABx = B.x - A.x, ABy = B.y - A.y, APx = P.x - A.x, APy = P.y - A.y;
    var len2 = ABx * ABx + ABy * ABy || 1e-9;
    var tt = Math.max(0, Math.min(1, (APx * ABx + APy * ABy) / len2));
    var cx = A.x + tt * ABx, cy = A.y + tt * ABy;
    var d = Math.sqrt((P.x - cx) * (P.x - cx) + (P.y - cy) * (P.y - cy));
    if (d < best.d) { best = { d: d, seg: i, t: tt, km: ROUTE_STOPS[i].km + tt * (ROUTE_STOPS[i + 1].km - ROUTE_STOPS[i].km) }; }
  }
  var nd = Infinity, ni = 0;
  ROUTE_STOPS.forEach(function (s, i) { var d = haversineKm(lat, lng, s.lat, s.lng); if (d < nd) { nd = d; ni = i; } });
  return { progressKm: best.km, t: best.t, segIdx: best.seg, offKm: best.d, nearIdx: ni };
}

function ltStart() {
  if (!navigator.geolocation) { ltStatus('GPS not supported on this device', 'err'); return; }
  ltStatus('📡 Locating you…', 'on');
  var sb = $('#ltStartBtn'), tb = $('#ltStopBtn');
  if (sb) sb.style.display = 'none';
  if (tb) tb.style.display = '';
  LT.spd = []; LT.lastFix = null;
  LT.watchId = navigator.geolocation.watchPosition(ltOnFix, function (err) {
    ltStatus(err && err.code === 1 ? '⚠️ Location permission denied — allow it to track' : '⚠️ Location unavailable — retrying…', 'err');
  }, { enableHighAccuracy: true, maximumAge: 2000, timeout: 15000 });
}

function ltStop(userPaused) {
  if (LT.watchId != null) { navigator.geolocation.clearWatch(LT.watchId); LT.watchId = null; }
  var sb = $('#ltStartBtn'), tb = $('#ltStopBtn');
  if (sb) sb.style.display = '';
  if (tb) tb.style.display = 'none';
  if (userPaused) ltStatus('⏸️ Tracking paused', '');
}

function ltOnFix(pos) {
  var lat = pos.coords.latitude, lng = pos.coords.longitude;
  var now = pos.timestamp || Date.now();
  var proj = ltProject(lat, lng);

  // Speed: prefer the device value, else derive from the previous fix.
  var spd = (pos.coords.speed != null && pos.coords.speed >= 0) ? pos.coords.speed * 3.6 : null;
  if (spd == null && LT.lastFix) {
    var dtH = (now - LT.lastFix.t) / 3600000;
    if (dtH > 0) spd = haversineKm(lat, lng, LT.lastFix.lat, LT.lastFix.lng) / dtH;
  }
  LT.lastFix = { lat: lat, lng: lng, t: now };
  if (spd != null && isFinite(spd)) { LT.spd.push(spd); if (LT.spd.length > 5) LT.spd.shift(); }
  var avgSpd = LT.spd.length ? LT.spd.reduce(function (a, c) { return a + c; }, 0) / LT.spd.length : 0;

  var progressKm = proj.progressKm;
  var pct = Math.max(0, Math.min(100, progressKm / (LT.endKm || 1) * 100));
  var remain = Math.max(0, LT.destKm - progressKm);

  ltMarkProgress(progressKm, proj.segIdx, proj.t, true);

  var setTxt = function (id, v) { var e = $(id); if (e) e.textContent = v; };
  setTxt('#ltProg', Math.round(pct) + '%');
  setTxt('#ltSpeed', avgSpd > 1 ? Math.round(avgSpd) : (spd != null ? Math.max(0, Math.round(spd)) : '0'));
  setTxt('#ltRemain', remain > 10 ? Math.round(remain) + ' km' : remain.toFixed(1) + ' km');
  var useSpd = Math.max(avgSpd, 35);
  var etaH = remain / useSpd, eh = Math.floor(etaH), em = Math.round((etaH - eh) * 60);
  var etaStr = remain < 1 ? 'Arrived' : (eh > 0 ? eh + 'h ' + em + 'm' : em + 'm');
  setTxt('#ltEta', etaStr);
  // The prominent headline banner (Zomato-style). "Arrived 🎉" when there,
  // otherwise the same ETA string, larger and first.
  setTxt('#ltEtaBig', remain < 1 ? 'Arrived 🎉' : etaStr);
  var lehLbl = $('#ltEtaHeroLbl'); if (lehLbl) lehLbl.textContent = remain < 1 ? 'Your bus has' : 'Arriving in';
  var lehDest = $('#ltEtaDest'); if (lehDest && TC.booking && tcDestName(TC.booking)) lehDest.textContent = tcDestName(TC.booking);

  var nextStop = null;
  for (var i = 0; i < ROUTE_STOPS.length; i++) { if (ROUTE_STOPS[i].km > progressKm + 0.5) { nextStop = ROUTE_STOPS[i]; break; } }
  var nb = $('#ltNext');
  if (nb) {
    if (nextStop && remain > 0.5) {
      nb.style.display = '';
      setTxt('#ltNextName', 'Next: ' + (nextStop.flag ? nextStop.flag + ' ' : '') + nextStop.name);
      var toNext = nextStop.km - progressKm, nmin = Math.round(toNext / useSpd * 60), amen = ltAmenStr(nextStop);
      setTxt('#ltNextMeta', (toNext < 10 ? toNext.toFixed(1) : Math.round(toNext)) + ' km · ~' + nmin + ' min' + (amen ? ' · ' + amen : ''));
    } else { nb.style.display = 'none'; }
  }

  var off = proj.offKm > 25 ? ' · ⚠️ ' + Math.round(proj.offKm) + ' km off route' : '';
  ltStatus('🟢 Live · nearest ' + ROUTE_STOPS[proj.nearIdx].name + off, 'on');
}

/* The passenger's OWN boarding and drop (D6-10): booking objects never had
   b.from / b.to, so every trip read Surat → Rupaidiha — a return passenger
   included. stopDisplay() gives the same code + short name as the ticket. */
function tcOriginD(b) {
  var rt = (b && typeof routeById === 'function' && routeById(b.routeId)) || {};
  return (typeof stopDisplay === 'function') ? stopDisplay((b && b.boarding) || '', rt.from || '') : { code: '', name: rt.from || '' };
}
function tcDestD(b) {
  var rt = (b && typeof routeById === 'function' && routeById(b.routeId)) || {};
  return (typeof stopDisplay === 'function') ? stopDisplay((b && b.drop) || '', rt.to || '') : { code: '', name: rt.to || '' };
}
function tcDestName(b) { return b ? (tcDestD(b).name || '') : ''; }
function tcPopulateHero() {
  var b = TC.booking;
  var o = b ? tcOriginD(b) : { code: '—', name: '' };
  var d = b ? tcDestD(b) : { code: '—', name: '' };
  $('#tcOriginCity').innerHTML = esc(o.code || '—') + '<small>' + esc(o.name || '') + '</small>';
  $('#tcDestCity').innerHTML = esc(d.code || '—') + '<small>' + esc(d.name || '') + '</small>';
  $('#tcPnrCode').textContent = TC.pnr || '—';   // the whole PNR, not "SHG-2026-0"
  if (b) {
    $('#tcTripDate').textContent = b.date ? fmtDate(b.date) : '—';
    $('#tcCabinType').textContent = b.cabinLabel || b.seatLabel || 'AC Sleeper';
  }
}

function tcPopulateChecklist() {
  var items = CONFIG.booking.checklist;
  var stored = {};
  try { stored = JSON.parse(localStorage.getItem('tc:chk:' + TC.pnr) || '{}'); } catch (e) {}
  var html = '';
  items.forEach(function(item, i) {
    var checked = stored[i] ? 'checked' : '';
    var cls = stored[i] ? 'checked' : '';
    html += '<li><input type="checkbox" data-chk="' + i + '" ' + checked + '><span class="' + cls + '">' + esc(item) + '</span></li>';
  });
  $('#tcChecklist').innerHTML = html;
  $$('#tcChecklist input[type=checkbox]').forEach(function(cb) {
    cb.addEventListener('change', function() {
      var idx = cb.getAttribute('data-chk');
      var s = {}; try { s = JSON.parse(localStorage.getItem('tc:chk:' + TC.pnr) || '{}'); } catch (e) {}
      if (cb.checked) s[idx] = true; else delete s[idx];
      try { localStorage.setItem('tc:chk:' + TC.pnr, JSON.stringify(s)); } catch (e) {}
      var span = cb.nextElementSibling;
      if (span) span.classList.toggle('checked', cb.checked);
    });
  });
}

function tcDeterminePhase() {
  var b = TC.booking;
  if (!b || !b.date) { TC.phase = 0; return; }
  var pick = tcPickupTs(b);   // THIS passenger's pickup, IST (was a fixed 08:15)
  if (!pick) { TC.phase = 0; return; }
  var now = Date.now();
  if (b.status === 'cancelled' || b.tripStatus === 'cancelled') { TC.phase = 0; return; }
  if (b.arrived === true || now >= tcArriveTs(b)) { TC.phase = 3; return; }
  if (now >= pick) { TC.phase = 2; return; }
  if (now >= pick - 2 * 3600000) { TC.phase = 1; return; }
  TC.phase = 0;
}

function tcPopulateCards() {
  // Update timeline dots
  for (var i = 0; i <= 3; i++) {
    var el = $('#tcPhase' + i);
    if (!el) continue;
    el.classList.remove('done', 'active', 'future');
    if (i < TC.phase) { el.classList.add('done'); el.querySelector('.dot').textContent = '✓'; }
    else if (i === TC.phase) { el.classList.add('active'); el.querySelector('.dot').textContent = '✓'; }
    else { el.classList.add('future'); el.querySelector('.dot').textContent = (i + 1); }
  }
  // Show/hide cards by phase
  var show = function(id, yes) { var e = $(id); if (e) e.style.display = yes ? '' : 'none'; };
  show('#tcChecklistCard', TC.phase <= 1);
  show('#tcWeatherCard', TC.phase <= 1);
  show('#tcLeaveByCard', TC.phase <= 1);
  show('#tcBoardingCard', TC.phase <= 1);
  show('#tcCabinCard', TC.phase <= 1);
  show('#tcCountdownCard', TC.phase === 1);
  show('#tcLiveSection', TC.phase === 2);
  show('#tcHaltBanner', false);
  show('#tcArrivedSection', TC.phase === 3);

  // Cabin info
  var b = TC.booking;
  if (b) {
    $('#tcCabinTypeFull').textContent = b.cabinLabel || b.seatLabel || 'Sleeper';
    $('#tcCabinPax').textContent = (b.passengers ? b.passengers.length : b.seats ? b.seats.length : 1) + ' pax';
    $('#tcCabinFare').textContent = (Number(b.total) > 0) ? inr(b.total) : '—';   // bookings carry `total` (was always "₹—")
    $('#tcCabinStatus').textContent = b.status === 'confirmed' ? 'Confirmed' : (b.status || 'Booked');
    $('#tcCabinStatus').style.color = b.status === 'confirmed' ? 'var(--ok)' : 'var(--warn)';
  }

  // Boarding point: the passenger's own stop (name · landmark) and pickup
  // time — never the raw "@ 21:00 [lat,lng]" label, never a guessed address.
  var bp = (typeof parseBP === 'function') ? parseBP((b && b.boarding) || '') : { name: '' };
  var pick = b ? tcPickupTs(b) : 0;
  $('#tcBoardingName').textContent = (bp.name || (b ? tcOriginD(b).name : '') || '—') + (pick ? ' · ' + tcIst(pick) : '');
  $('#tcBoardingAddr').textContent = bp.landmark || '';

  // Arrived
  if (TC.phase === 3) {
    var dest = tcDestName(b) || 'Rupaidiha';
    $('#tcArrivedTitle').textContent = 'Arrived at ' + dest;
    $('#tcArrivedTs').textContent = 'Journey completed';
  }

  // Live map
  if (TC.phase === 2) tcInitLiveMap();
}

/* ── WEATHER ── Map Wave 0 (#93, 30 Nov 2026): the OpenWeatherMap card is gone
   (it never had a key, so it never showed). The ticket's destination weather
   comes from our own server (10-track.js -> /api/nav-weather.php, MET Norway). */
function tcFetchWeather() {
  var wc = $('#tcWeatherCard'); if (wc) wc.style.display = 'none';
}

/* ── LEAVE-BY CALCULATOR ── */
/* 8 Oct 2026 (D7-04): measured to the passenger's OWN pickup — from its
   official coordinates only (tcPickupGeo); a stop with none hides the card
   instead of measuring to Surat — and counted back from their pickup time.
   GPS is asked for only when the passenger taps "Calculate from my
   location", never as the page opens. */
function tcStartLeaveBy() {
  var b = TC.booking;
  var card = $('#tcLeaveByCard');
  if (!card) return;
  var timeEl = $('#tcLeaveByTime'), distEl = $('#tcLeaveByDist');
  card.classList.remove('urgent');
  if (timeEl) { timeEl.textContent = '—'; timeEl.style.color = ''; }
  var oldBtn = document.getElementById('tcLeaveCalc'); if (oldBtn) oldBtn.remove();
  if (!b || !b.date || TC.phase > 1) return;
  var pick = tcPickupTs(b);
  var pnr = b.id;
  if (distEl) distEl.textContent = '…';
  tcPickupGeo(b).then(function (geo) {
    if (TC.pnr !== pnr) return;
    if (!geo || !pick) { card.style.display = 'none'; return; }   // never a guessed position
    if (distEl) distEl.textContent = '';
    if (!navigator.geolocation) { if (distEl) distEl.textContent = 'GPS not available'; return; }
    var btn = document.createElement('button');
    btn.type = 'button'; btn.id = 'tcLeaveCalc'; btn.className = 'btn btn-ghost btn-sm';
    btn.textContent = t('tcLeaveCalc');
    var host = card.querySelector('.tc-leaveby .details') || card;
    host.insertBefore(btn, host.firstChild);
    btn.onclick = function () {
      btn.disabled = true;
      navigator.geolocation.getCurrentPosition(function (pos) {
        btn.disabled = false;
        if (TC.pnr !== pnr) return;
        var dist = haversineKm(pos.coords.latitude, pos.coords.longitude, geo.lat, geo.lng);
        var speedKmh = CONFIG.booking.assumedTravelSpeedKmh || 40;
        var travelMin = Math.ceil((dist / speedKmh) * 60);
        var bufferMin = 60;
        var leaveBy = pick - (travelMin + bufferMin) * 60000;
        if (timeEl) timeEl.textContent = tcIst(leaveBy);
        if (distEl) distEl.textContent = tf('tcLeaveDist', { km: dist.toFixed(1), min: travelMin });
        if (Date.now() > leaveBy) {
          card.classList.add('urgent');
          if (timeEl) timeEl.style.color = 'var(--warn)';
        }
      }, function () {
        btn.disabled = false;
        if (distEl) distEl.textContent = 'Allow GPS to calculate';
      }, { enableHighAccuracy: false, timeout: 8000 });
    };
  });
}

/* ── COUNTDOWN ── (to THIS passenger's pickup, D6-M1) */
function tcStartCountdown() {
  if (TC.countdownT) clearInterval(TC.countdownT);
  if (TC.phase !== 1) return;
  var b = TC.booking;
  if (!b || !b.date) return;
  var pickTs = tcPickupTs(b);
  if (!pickTs) return;
  var dep = new Date(pickTs);
  function tick() {
    var diff = dep.getTime() - Date.now();
    if (diff <= 0) { $('#tcCountdown').textContent = 'Departing now!'; clearInterval(TC.countdownT); return; }
    var h = Math.floor(diff / 3600000);
    var m = Math.floor((diff % 3600000) / 60000);
    var s = Math.floor((diff % 60000) / 1000);
    $('#tcCountdown').textContent = (h > 0 ? h + 'h ' : '') + (m < 10 ? '0' : '') + m + 'm ' + (s < 10 ? '0' : '') + s + 's';
  }
  tick();
  /* 10 Oct 2026 (perf): a hidden tab skips the redraw (the time left is
     read from the clock, so nothing drifts) */
  TC.countdownT = setInterval(function () { if (!document.hidden) tick(); }, 1000);
}

/* ── FIREBASE INIT (passenger side — read only) ── */
function tcInitFirebase() {
  /* 4 Sep 2026: Firebase was never configured (placeholder project) and the
     security policy blocked its scripts anyway — every trip page paid two
     failed downloads for nothing. The passenger side now reads the shared
     `livebus` store (tcInitManualLive) plus the same-browser shim below.
     The dormant Firebase listener was removed on 5 Oct 2026. */
  /* 8 Oct 2026 (D7-03): the same-browser `shari:livebus` shim is not this
     passenger's bus either — the map's 🚌 is fed only by /api/whereis.php
     (tcRenderWhere), which answers for THIS ticket. */
  return;
}

function tcFallbackToLocalTracking() {
  TC.fbUnsub = subscribeLocation(function(loc) {
    if (loc && loc.lat) tcUpdateBusPosition(loc);
  });
}

/* ================================================================
   V7 UPGRADE — one MapLibre GL engine, loaded once (Aug 2026).
   The library used to be fetched twice at two different versions
   (4.5.0 here for the Trip Companion map, 4.7.1 in the Nav app), so
   visiting both views downloaded and parsed the whole engine twice.
   One pinned version + one shared promise: every caller awaits the
   same load, and a second view reuses the already-parsed engine.
   This also fixes two real bugs in the old loaders — a double
   <script> append here, and a dropped callback in Nav's
   ensureMapLibre() when a load was already in flight.
================================================================ */

/* ── LIVE MAP ── */
function tcInitLiveMap() {
  if (TC.map) return;
  var mapDiv = $('#tcMap');
  if (!mapDiv) return;
  loadMapLibre()
    .then(tcOwnStyle)
    .then(function (st) { if (!TC.map) tcBuildMap(mapDiv, st); })
    .catch(function () { toast('Failed to load map engine'); });
}

/* Map Wave 0 (#93, 30 Nov 2026): OUR /navdata style (assets/nav/own-style.js,
   stamped like this chunk). Our map server down = a plain background - the
   route and the bus still draw - and a Nepali line says so; no public map
   server is asked instead. */
function tcOwnStyle() {
  return new Promise(function (res) {
    if (window.SHGOwnStyle) { res(); return; }
    var me = document.querySelector('script[src*="13-admin-routes.js"]');
    var ver = me ? ((me.getAttribute('src') || '').split('?v=')[1] || '') : '';
    var s = document.createElement('script');
    s.src = (window.SHG_ASSET_URLS && window.SHG_ASSET_URLS['/assets/nav/own-style.js']) || ('/assets/nav/own-style.js' + (ver ? '?v=' + encodeURIComponent(ver) : ''));   // speed1: content-named when the page says so
    s.onload = function () { res(); }; s.onerror = function () { res(); };
    document.head.appendChild(s);
  }).then(function () {
    var O = window.SHGOwnStyle;
    return O ? O.load(false) : null;
  }).then(function (st) {
    if (st) return st;
    var O = window.SHGOwnStyle;
    try { toast(O ? O.downText : 'नक्सा अहिले खुलेन · Map did not open'); } catch (e) {}
    return O ? O.blank(false) : { version: 8, sources: {}, layers: [{ id: 'background', type: 'background', paint: { 'background-color': '#EEF0F3' } }] };
  });
}

function tcBuildMap(container, style) {
  TC.map = new maplibregl.Map({
    container: container,
    style: style,
    center: [77.5, 25.5],
    zoom: 5,
    attributionControl: false,
    /* 5 Sep 2026: same feel as the navigator — tiles cross-fade, a sensible
       tilt ceiling, fenced to the India + Nepal corridor. */
    fadeDuration: 250, maxPitch: 60, maxBounds: [[61.0, 4.5], [99.5, 38.5]], minZoom: 3.8
  });
  TC.map.addControl(new maplibregl.AttributionControl({ compact: true, customAttribution: '<a href="https://openmaptiles.org/" target="_blank" rel="noopener">© OpenMapTiles</a> <a href="https://www.openstreetmap.org/copyright" target="_blank" rel="noopener">© OpenStreetMap contributors</a>' }), 'bottom-left');
  TC.map.on('load', function() {
    tcDrawRouteOnMap();
    tcStartPaxTracking();
  });
  if (TC.map.loaded()) {
    tcDrawRouteOnMap();
    tcStartPaxTracking();
  }
}

/* Route + stops from the DATABASE (4 Sep 2026). /api/timetable.php ships
   every pickup and drop with its coordinates — the same route_stops rows the
   boarding cut-off uses — so the map no longer depends on a hand-typed list.
   The passenger's OWN pickup and drop are drawn bigger, in brand orange,
   with a label; other stops are small blue (pickup) / green (drop) dots.
   ROUTE_STOPS stays as the offline fallback. */
function tcRouteStopsFromDb() {
  var b = TC.booking;
  if (!b || !b.routeId || typeof shgApi === 'undefined') return Promise.resolve(null);
  if (TC.ttStops && TC.ttStops.routeId === b.routeId) return Promise.resolve(TC.ttStops.stops.length >= 2 ? TC.ttStops.stops : null);
  return ((typeof shgTimetableGet === 'function') ? shgTimetableGet(b.date || '') : shgApi.get('/timetable.php?date=' + encodeURIComponent(b.date || ''))).then(function (d) {
    var r = ((d && d.routes) || []).find(function (x) { return x.routeCode === b.routeId; });
    if (!r) return null;
    var stops = [];
    (r.boarding || []).forEach(function (s) { if (s.lat != null && s.lng != null) stops.push({ name: s.name, lat: s.lat, lng: s.lng, time: s.time || '', kind: 'pickup' }); });
    (r.drop || []).forEach(function (s) { if (s.lat != null && s.lng != null) stops.push({ name: s.name, lat: s.lat, lng: s.lng, time: s.time || '', kind: 'drop' }); });
    TC.ttStops = { routeId: b.routeId, stops: stops };
    return stops.length >= 2 ? stops : null;
  }).catch(function () { return null; });
}
function tcDrawRouteOnMap() {
  if (!TC.map || TC.map.getSource('tc-route')) return;
  tcRouteStopsFromDb().then(function (dbStops) {
    if (!TC.map || TC.map.getSource('tc-route')) return;
    var stops = dbStops || ROUTE_STOPS.map(function (s) { return { name: s.name, lat: s.lat, lng: s.lng, time: '', kind: 'pickup' }; });
    var coords = stops.map(function (s) { return [s.lng, s.lat]; });
    TC.map.addSource('tc-route', {
      type: 'geojson',
      data: { type: 'Feature', geometry: { type: 'LineString', coordinates: coords } }
    });
    TC.map.addLayer({ id: 'tc-route-glow', type: 'line', source: 'tc-route',
      paint: { 'line-color': '#F07C1F', 'line-width': 10, 'line-opacity': 0.18, 'line-blur': 4 } });
    TC.map.addLayer({ id: 'tc-route-line', type: 'line', source: 'tc-route',
      paint: { 'line-color': '#F07C1F', 'line-width': 4, 'line-opacity': 0.85 } });

    var b = TC.booking || {};
    var myBoard = (typeof parseBP === 'function' ? (parseBP(b.boarding || '').name || '') : '');
    var myDrop  = (typeof parseBP === 'function' ? (parseBP(b.drop || '').name || '') : '');
    var norm = function (x) { return String(x || '').toLowerCase().replace(/[^a-z0-9]+/g, ''); };
    var isMine = function (s, mine) { var a = norm(s.name), m = norm(mine); return !!m && !!a && (a === m || a.indexOf(m) >= 0 || m.indexOf(a) >= 0); };
    var bounds = new maplibregl.LngLatBounds(coords[0], coords[0]);
    stops.forEach(function (s) {
      var mineB = s.kind === 'pickup' && isMine(s, myBoard);
      var mineD = s.kind === 'drop' && isMine(s, myDrop);
      var mine = mineB || mineD;
      var col = mine ? '#F07C1F' : (s.kind === 'drop' ? '#178A50' : '#2E5FA8');
      var el = document.createElement('div');
      el.style.cssText = 'width:' + (mine ? 18 : 10) + 'px;height:' + (mine ? 18 : 10) + 'px;background:' + (mine ? col : '#fff')
        + ';border:' + (mine ? 3 : 2) + 'px solid ' + col + ';border-radius:50%;box-shadow:0 2px 8px rgba(0,0,0,.25)';
      el.title = s.name + (s.time ? ' · ' + s.time : '');
      var mk = new maplibregl.Marker({ element: el, anchor: 'center' }).setLngLat([s.lng, s.lat]);
      if (mine) {
        mk.setPopup(new maplibregl.Popup({ offset: 14, closeButton: false, closeOnClick: false })
          .setText((mineB ? '🚏 Your pickup · ' : '🏁 Your drop · ') + s.name + (s.time ? ' · ' + s.time : '')));
      }
      mk.addTo(TC.map);
      if (mine) { try { mk.togglePopup(); } catch (e) {} }
      bounds.extend([s.lng, s.lat]);
    });
    try { TC.map.fitBounds(bounds, { padding: 48, maxZoom: 9, duration: 600 }); } catch (e) {}
  });
}

function tcStartPaxTracking() {
  if (!navigator.geolocation || TC.watchId != null) return;
  /* Only when the passenger already allowed location — opening the map must
     never pop a permission prompt by itself (D7-04 / D7-07). The 🛰️ Start
     live GPS button below asks on a tap. */
  if (!(navigator.permissions && navigator.permissions.query)) return;
  navigator.permissions.query({ name: 'geolocation' }).then(function (st) {
    if (st && st.state === 'granted' && TC.watchId == null && TC.map) tcWatchPax();
  }).catch(function () {});
}
function tcWatchPax() {
  TC.watchId = navigator.geolocation.watchPosition(function(pos) {
    var lat = pos.coords.latitude, lng = pos.coords.longitude;
    if (!TC.paxMarker) {
      var el = document.createElement('div');
      el.style.cssText = 'width:14px;height:14px;background:#4285F4;border:2.5px solid #fff;border-radius:50%;box-shadow:0 0 8px rgba(66,133,244,.5)';
      TC.paxMarker = new maplibregl.Marker({ element: el }).setLngLat([lng, lat]).addTo(TC.map);
    } else {
      TC.paxMarker.setLngLat([lng, lat]);
    }
    tcCheckBusNearMe(lat, lng);
  }, null, { enableHighAccuracy: true, maximumAge: 3000 });
}

/* ── BUS POSITION UPDATE + INTERPOLATION ── */
function tcUpdateBusPosition(data) {
  TC.lastBusPos = TC.targetBusPos || data;
  TC.targetBusPos = data;
  if (TC.interpFrame) cancelAnimationFrame(TC.interpFrame);
  tcInterpolate(TC.lastBusPos, TC.targetBusPos, 0);
  tcUpdateLiveStats(data);
  tcCheckGeofences(data.lat, data.lng);
}

function tcInterpolate(from, to, progress) {
  if (progress > 1 || !TC.map) return;
  /* 5 Sep 2026: time-based ease-out (~1.1 s per fix) instead of +0.05 per
     frame, so the bus glides identically on 60 Hz and 120 Hz screens and
     decelerates into each fix like a real vehicle. */
  if (progress === 0) { TC._interpT0 = performance.now(); }
  var _el = performance.now() - (TC._interpT0 || performance.now());
  var _k = Math.min(1, _el / 1100), eased = 1 - Math.pow(1 - _k, 3);
  var lat = from.lat + (to.lat - from.lat) * eased;
  var lng = from.lng + (to.lng - from.lng) * eased;
  progress = _k;
  if (!TC.busMarker) {
    var el = document.createElement('div');
    el.style.cssText = 'width:30px;height:30px;display:flex;align-items:center;justify-content:center';
    /* The rotation lives on an INNER span (4 Sep 2026): MapLibre positions
       the marker by writing `transform` on the element itself, so rotating
       that element used to throw the bus off its coordinates. */
    el.innerHTML = '<span class="tc-bus-ico" style="display:block;font-size:22px;line-height:1;filter:drop-shadow(0 2px 4px rgba(0,0,0,.35))">🚌</span>';
    TC.busMarker = new maplibregl.Marker({ element: el, anchor: 'center' }).setLngLat([lng, lat]).addTo(TC.map);
    TC.map.flyTo({ center: [lng, lat], zoom: 10, duration: 1000 });
  } else {
    TC.busMarker.setLngLat([lng, lat]);
  }
  if (to.bearing != null) {
    /* Shortest-arc rotation (359° → 1° turns 2°, not 358°), eased with the position. */
    var fromB = (from.bearing != null) ? from.bearing : to.bearing;
    var delta = ((to.bearing - fromB) % 360 + 540) % 360 - 180;
    var rot   = fromB + delta * Math.min(1, progress);
    var ico   = TC.busMarker.getElement().querySelector('.tc-bus-ico');
    if (ico) ico.style.transform = 'rotate(' + rot + 'deg)';
  }
  if (progress >= 1) { TC.interpFrame = null; return; }
  TC.interpFrame = requestAnimationFrame(function() { tcInterpolate(from, to, progress + 0.0001); });
}

function tcUpdateLiveStats(data) {
  var b = TC.booking;
  var dest = ROUTE_STOPS.find(function(s) { return s.name === (tcDestName(b) || 'Rupaidiha'); }) || ROUTE_STOPS[ROUTE_STOPS.length - 1];
  var remaining = haversineKm(data.lat, data.lng, dest.lat, dest.lng);
  $('#tcLiveDist').textContent = remaining > 10 ? Math.round(remaining) + ' km' : remaining.toFixed(1) + ' km';
  var speedKmh = data.speed != null ? Math.round(data.speed * 3.6) : 0;
  $('#tcLiveSpeed').textContent = speedKmh || '—';
  var avgSpeed = Math.max(speedKmh, 35);
  var etaH = remaining / avgSpeed;
  var h = Math.floor(etaH), m = Math.round((etaH - h) * 60);
  $('#tcLiveEta').textContent = h > 0 ? h + 'h ' + m + 'm' : m + ' min';

  // Next halt
  var bestStop = null, bestDist = Infinity;
  ROUTE_STOPS.forEach(function(s) {
    var d = haversineKm(data.lat, data.lng, s.lat, s.lng);
    if (d > 5 && d < bestDist) { bestDist = d; bestStop = s; }
  });
  if (bestStop) {
    var amenStr = '';
    if (bestStop.amen) {
      if (bestStop.amen.meal || bestStop.amen.lunch) amenStr += '🍽️ Meal ';
      if (bestStop.amen.fuel) amenStr += '⛽ Fuel ';
      if (bestStop.amen.wash) amenStr += '🚻 Washroom ';
      if (bestStop.amen.border) amenStr += '🛃 Border ';
      if (bestStop.amen.prayer) amenStr += '🙏 Prayer ';
      if (bestStop.amen.hosp) amenStr += '🏥 Hospital ';
    }
    $('#tcNextHaltName').textContent = 'Next: ' + bestStop.name;
    var etaMin = Math.round((bestDist / avgSpeed) * 60);
    $('#tcNextHaltMeta').textContent = bestDist.toFixed(0) + ' km · ~' + etaMin + ' min' + (amenStr ? ' · ' + amenStr.trim() : '');
  }
}

function tcUpdateHaltStatus(status) {
  var show = status === 'halted';
  var el = $('#tcHaltBanner');
  if (el) el.style.display = show ? '' : 'none';
  if (show) {
    var nearest = null, bestD = Infinity;
    if (TC.targetBusPos) {
      ROUTE_STOPS.forEach(function(s) {
        var d = haversineKm(TC.targetBusPos.lat, TC.targetBusPos.lng, s.lat, s.lng);
        if (d < bestD) { bestD = d; nearest = s; }
      });
    }
    var name = nearest ? nearest.name : 'a stop';
    $('#tcHaltText').textContent = 'Bus is halted at ' + name;
  }
  if (status === 'complete') {
    TC.phase = 3;
    tcPopulateCards();
  }
}

/* ── GEOFENCE BANNERS ── */
function tcCheckGeofences(lat, lng) {
  var banner = $('#tcGeoBanner');
  if (!banner) return;
  var closest = null, closestDist = Infinity;
  ROUTE_STOPS.forEach(function(s) {
    if (!s.amen || Object.keys(s.amen).length === 0) return;
    var d = haversineKm(lat, lng, s.lat, s.lng);
    if (d < 5 && d < closestDist) { closestDist = d; closest = s; }
  });
  if (closest) {
    var etaMin = Math.round((closestDist / 40) * 60);
    var msg = '';
    var cls = 'show ';
    if (closest.amen.border) { msg = '🛃 Approaching ' + closest.name + ' border — prepare documents'; cls += 'border'; }
    else if (closest.amen.meal || closest.amen.lunch) { msg = '🍽️ Meal halt in ~' + etaMin + ' min — ' + closest.name; cls += 'meal'; }
    else if (closest.amen.fuel) { msg = '⛽ Fuel stop in ~' + etaMin + ' min — ' + closest.name; cls += 'fuel'; }
    else { msg = '📍 Approaching ' + closest.name + ' in ~' + etaMin + ' min'; cls += 'meal'; }
    banner.textContent = msg;
    banner.className = 'tc-geobanner ' + cls;
    if (TC.geoT) clearTimeout(TC.geoT);
    TC.geoT = setTimeout(function() { banner.classList.remove('show'); }, 8000);
  }
}

/* ── BUS NEAR ME ALERT ── */
function tcCheckBusNearMe(paxLat, paxLng) {
  if (!TC.targetBusPos || TC.phase !== 2) return;
  var dist = haversineKm(paxLat, paxLng, TC.targetBusPos.lat, TC.targetBusPos.lng);
  if (dist < 10) {
    var banner = $('#tcGeoBanner');
    if (banner && !banner.classList.contains('show')) {
      banner.textContent = '🚌 Your bus is ' + dist.toFixed(1) + ' km away!';
      banner.className = 'tc-geobanner show near';
      if (TC.geoT) clearTimeout(TC.geoT);
      TC.geoT = setTimeout(function() { banner.classList.remove('show'); }, 6000);
    }
  }
}

/* ── BACK BUTTON ── */
document.addEventListener('click', function(e) {
  if (e.target.id === 'tcBack' || e.target.closest('#tcBack')) {
    location.hash = '#/my';
  }
});


/* ================================================================
   [JS] AI ASSISTANT — "SHG Sahayak". 100% offline rule-based intent
   engine (EN/HI/NE/GU) + Web Speech API voice input + voice search.
   No external AI calls — answers come from live DB data (fares,
   timings) and the policies already published on this site.
================================================================ */
(function () {
  const fab = $('#aiFab'), panel = $('#aiPanel');
  if (!fab || !panel) return;
  const msgs = $('#aiMsgs'), input = $('#aiInput'), chipsBox = $('#aiChips'), langSel = $('#aiLang');

  /* — live data helpers — */
  function depTimes() {
    // Boarding cities on the to-Nepal leg — the info a passenger actually
    // wants ("where does it stop"), from the real schedule so it never drifts.
    var r = (DB.routes || []).find(function(x){ return x && x.active && isNepalPoint(x.to); });
    if (r && r.boarding && r.boarding.length) {
      return r.boarding.map(function(b){ return String(b).split(' [')[0]; }).join(' · ');
    }
    return (DB.routes || []).filter(r => r.active).map(r => r.from + ' → ' + r.to + ': ' + r.depTime).join(' · ') || 'No active routes';
  }
  function cp() { try { return CONFIG.cabinPricing; } catch (e) { return null; } }
  function privFrom() { const p = cp(); return p ? inr(p.private.single_1pax.online) : '₹3,800'; }
  /* Sharing fares by direction (13 Sep 2026): the same public settings the
     server prices with (fare_to_nepal / fare_to_india, Fare::dirFares), then
     the active route's own fare, then the published 2000 / 1800. The chat used
     to quote a seater that no longer runs and a legacy per-person share. */
  function dirFareNum(dir) {
    try {
      const st = (window.SHG_BOOT && window.SHG_BOOT.settings) || {};
      const v = Number(st[dir === 'toIndia' ? 'fare_to_india' : 'fare_to_nepal']);
      if (v > 0) return v;
    } catch (e) {}
    const r = (DB.routes || []).find(function (x) {
      return x && x.active && (dir === 'toIndia' ? isNepalPoint(x.from) : isNepalPoint(x.to));
    });
    if (r && Number(r.fare) > 0) return Number(r.fare);
    return dir === 'toIndia' ? 1800 : 2000;
  }
  function shareFrom() { return inr(Math.min(dirFareNum('toNepal'), dirFareNum('toIndia'))); }
  /* The real per-pickup sharing fares (8 Oct 2026, D7-14): each Gujarat
     pickup can carry its own fare (Admin -> Routes), shipped on the page boot
     (SHG_BOOT.locations go / back) and with the searched routes
     (boardingFares / dropFares — what stopFareFor() reads). A stop without
     its own fare costs the direction default. The offline answer used to be
     one flat figure, so a Surat passenger was quoted ₹2,050 and charged
     ₹2,300 at checkout. */
  function fareRange(dir) {
    var base = dirFareNum(dir), vals = [];
    try {
      var L = window.SHG_BOOT && window.SHG_BOOT.locations;
      var list = L ? (dir === 'toIndia' ? L.back : L.go) : null;
      (list || []).forEach(function (x) { var f = Number(x && x.fare); vals.push(f > 0 ? Math.round(f) : base); });
    } catch (e) {}
    if (!vals.length) {
      var r = (DB.routes || []).find(function (x) { return x && x.active && (dir === 'toIndia' ? isNepalPoint(x.from) : isNepalPoint(x.to)); });
      var stops = r ? (dir === 'toIndia' ? r.drop : r.boarding) : null;
      var fares = r ? (dir === 'toIndia' ? r.dropFares : r.boardingFares) : null;
      (stops || []).forEach(function (s, i) { var f = Number(fares && fares[i]); vals.push(f > 0 ? Math.round(f) : base); });
    }
    if (!vals.length) return { min: base, max: base };
    return { min: Math.min.apply(null, vals), max: Math.max.apply(null, vals) };
  }
  function fareTxt(dir) { var r = fareRange(dir); return r.min === r.max ? inr(r.min) : inr(r.min) + '–' + inr(r.max); }
  function fareVaries() { var a = fareRange('toNepal'), b = fareRange('toIndia'); return a.min !== a.max || b.min !== b.max; }

  /* — intents: [keywords], answers per lang — */
  function A(en, hi, ne, gu) { return { en: en, hi: hi, ne: ne, gu: gu }; }
  const INTENTS = [
    { k: ['fare', 'price', 'rate', 'cost', 'kiraya', 'kiraaya', 'bhada', 'bhaada', 'kitne ka', 'kitne rupay', 'kitne rupaye', 'kati parcha', 'kati parchha', 'kati lagcha', 'kati lagchha', 'ticket kitne', 'daam', 'किराया', 'कीमत', 'दाम', 'भाडा', 'कति पर्छ', 'पैसा', 'ભાડું', 'કિંમત', 'કેટલા'],
      a: () => {
        const go = '<b>' + fareTxt('toNepal') + '</b>', back = '<b>' + fareTxt('toIndia') + '</b>';
        const v = fareVaries();
        return A(
          '🛏️ Sleeper, sharing: Gujarat → Rupaidiha ' + go + '/person · Rupaidiha → Gujarat ' + back + '/person' + (v ? ' (depends on your pickup)' : '') + ' · 🔒 Private cabin from ' + privFrom() + '. Same price online and at the counter. <a href="#/" data-scroll="pricing">Full pricing →</a>',
          '🛏️ स्लीपर, शेयरिंग: Gujarat → Rupaidiha ' + go + '/व्यक्ति · Rupaidiha → Gujarat ' + back + '/व्यक्ति' + (v ? ' (आपके पिकअप के हिसाब से)' : '') + ' · 🔒 प्राइवेट केबिन ' + privFrom() + ' से। ऑनलाइन और काउंटर पर एक ही किराया। <a href="#/" data-scroll="pricing">पूरी कीमतें →</a>',
          '🛏️ स्लिपर, सेयरिङ: Gujarat → Rupaidiha ' + go + '/व्यक्ति · Rupaidiha → Gujarat ' + back + '/व्यक्ति' + (v ? ' (तपाईंको पिकअप अनुसार)' : '') + ' · 🔒 प्राइभेट क्याबिन ' + privFrom() + ' देखि। अनलाइन र काउन्टरमा एउटै भाडा। <a href="#/" data-scroll="pricing">पूरा मूल्य →</a>',
          '🛏️ સ્લીપર, શેરિંગ: Gujarat → Rupaidiha ' + go + '/વ્યક્તિ · Rupaidiha → Gujarat ' + back + '/વ્યક્તિ' + (v ? ' (તમારા પિકઅપ પ્રમાણે)' : '') + ' · 🔒 પ્રાઇવેટ કેબિન ' + privFrom() + ' થી. ઓનલાઇન અને કાઉન્ટર પર એક જ ભાડું. <a href="#/" data-scroll="pricing">સંપૂર્ણ ભાવ →</a>');
      } },
    { k: ['private', 'sharing', 'cabin', 'प्राइवेट', 'प्राईभेट', 'शेयरिंग', 'सेयरिङ', 'साझा', 'केबिन', 'क्याबिन', 'ખાનગી', 'શેરિંગ', 'કેબિન'],
      a: () => A(
        '🔒 <b>Private</b> = entire cabin only yours (couple/family, full privacy, VIP) from ' + privFrom() + '. 🤝 <b>Sharing</b> = per-berth booking with co-passengers, cheapest, from ' + shareFrom() + '/person.',
        '🔒 <b>प्राइवेट</b> = पूरा केबिन सिर्फ आपका (कपल/परिवार, पूरी प्राइवेसी, VIP) — ' + privFrom() + ' से। 🤝 <b>शेयरिंग</b> = बर्थ के हिसाब से, सबसे सस्ता — ' + shareFrom() + '/व्यक्ति से।',
        '🔒 <b>प्राइभेट</b> = पूरा क्याबिन तपाईंको मात्र (couple/family, पूर्ण गोपनीयता, VIP) — ' + privFrom() + ' देखि। 🤝 <b>सेयरिङ</b> = बर्थ अनुसार, सबैभन्दा किफायती — ' + shareFrom() + '/व्यक्ति।',
        '🔒 <b>પ્રાઇવેટ</b> = આખી કેબિન ફક્ત તમારી (કપલ/પરિવાર, સંપૂર્ણ પ્રાઇવસી, VIP) — ' + privFrom() + ' થી. 🤝 <b>શેરિંગ</b> = બર્થ પ્રમાણે, સૌથી સસ્તું — ' + shareFrom() + '/વ્યક્તિ.') },
    { k: ['cancel', 'refund', 'रद्द', 'रिफंड', 'रिफण्ड', 'फिर्ता', 'कैंसिल', 'क्यान्सिल', 'રદ', 'રિફંડ'],
      a: () => A(
        '❌ ' + factPolicyIn('en') + ' <a href="#/terms">Full T&amp;C →</a>',
        '❌ ' + factPolicyIn('hi') + ' <a href="#/terms">पूरी शर्तें →</a>',
        '❌ ' + factPolicyIn('ne') + ' <a href="#/terms">पूरा सर्त →</a>',
        '❌ ' + factPolicyIn('gu') + ' <a href="#/terms">સંપૂર્ણ શરતો →</a>') },
    { k: ['luggage', 'baggage', 'bag', 'सामान', 'झोला', 'लगेज', 'સામાન', 'બેગ'],
      a: () => A('1 suitcase (20 kg) + 1 cabin bag per passenger travels FREE. Excess baggage is charged. Valuables are your responsibility.',
        'प्रति यात्री 1 सूटकेस (20 किलो) + 1 केबिन बैग मुफ़्त। अतिरिक्त सामान पर शुल्क। कीमती सामान आपकी ज़िम्मेदारी।',
        'प्रति यात्रु 1 सुटकेस (20 kg) + 1 झोला निःशुल्क। बढी सामानमा शुल्क लाग्छ। बहुमूल्य सामान आफ्नै जिम्मेवारी।',
        'દરેક મુસાફર દીઠ 1 સૂટકેસ (20 કિલો) + 1 કેબિન બેગ મફત. વધારાના સામાન પર ચાર્જ. કિંમતી વસ્તુઓ તમારી જવાબદારી.') },
    { k: ['passport', 'border', 'document', ' id', 'आधार', 'दस्तावेज', 'कागजात', 'सीमा', 'नाका', 'बॉर्डर', 'બોર્ડર', 'દસ્તાવેજ'],
      a: () => A('A valid govt photo ID (passport / voter ID / Nepali citizenship) matching the ticket name is MANDATORY — checked at the Rupaidiha ⇄ Jamunaha border.',
        'टिकट के नाम से मेल खाता सरकारी फोटो ID (पासपोर्ट/वोटर ID/नेपाली नागरिकता) अनिवार्य — रुपईडिहा ⇄ जमुनाहा बॉर्डर पर जाँच होती है।',
        'टिकटको नामसँग मिल्ने सरकारी फोटो ID (राहदानी/मतदाता परिचयपत्र/नागरिकता) अनिवार्य — रुपईडिहा ⇄ जमुनाहा नाकामा जाँच हुन्छ।',
        'ટિકિટના નામ સાથે મેળ ખાતું સરકારી ફોટો ID (પાસપોર્ટ/વોટર ID/નેપાળી નાગરિકતા) ફરજિયાત — રૂપઈડિહા બોર્ડર પર ચેક થાય છે.') },
    { k: ['track', 'location', 'where', 'कहाँ', 'कहां', 'ट्र्याक', 'ट्रैक', 'लोकेशन', 'ક્યાં', 'ટ્રેક'],
      a: () => A('Open <a href="#/my">My Bookings</a> → your ticket → 🛰️ Track — live route progress, journey timeline and ETA.',
        '<a href="#/my">मेरी बुकिंग</a> → अपना टिकट → 🛰️ ट्रैक खोलें — लाइव प्रगति, यात्रा टाइमलाइन और ETA।',
        '<a href="#/my">मेरो बुकिङ</a> → आफ्नो टिकट → 🛰️ Track खोल्नुहोस् — लाइभ प्रगति, यात्रा समयरेखा र ETA।',
        '<a href="#/my">મારી બુકિંગ</a> → તમારી ટિકિટ → 🛰️ ટ્રેક ખોલો — લાઇવ પ્રગતિ અને ETA.') },
    { k: ['payment', 'upi', 'esewa', 'cod', 'cash', 'link', 'भुक्तानी', 'भुगतान', 'पेमेंट', 'नगद', 'ચુકવણી', 'રોકડ'],
      a: () => A('Pay by 🇮🇳 UPI, 🇳🇵 eSewa, 🔗 payment link (send to family), or 💵 cash at the boarding counter (COD). One fixed fare either way. Ticket releases after payment verification.',
        '🇮🇳 UPI, 🇳🇵 eSewa, 🔗 पेमेंट लिंक (परिवार को भेजें), या 💵 बोर्डिंग काउंटर पर नकद (COD)। एक तय किराया। भुगतान सत्यापन के बाद टिकट जारी।',
        '🇮🇳 UPI, 🇳🇵 eSewa, 🔗 भुक्तानी लिंक (परिवारलाई पठाउनुहोस्), वा 💵 बोर्डिङ काउन्टरमा नगद (COD)। एउटै तय भाडा। भुक्तानी प्रमाणित भएपछि टिकट जारी हुन्छ।',
        '🇮🇳 UPI, 🇳🇵 eSewa, 🔗 પેમેન્ટ લિંક, અથવા 💵 બોર્ડિંગ કાઉન્ટર પર રોકડ (COD). ચુકવણી ચકાસ્યા પછી ટિકિટ મળે છે.') },
    { k: ['contact', 'phone', 'office', 'number', 'call', 'whatsapp', 'सम्पर्क', 'संपर्क', 'फोन', 'नम्बर', 'नंबर', 'कार्यालय', 'ऑफिस', 'સંપર્ક', 'ફોન', 'નંબર'],
      a: () => {
        // Live from the contact strip so it always matches Admin -> Settings.
        var nums = (typeof contactNumbers === 'function') ? contactNumbers().filter(function(n){ return n.show && n.num; }) : [];
        var lines = nums.length
          ? nums.map(function(n){ return '📞 ' + (n.label ? n.label + ': ' : '') + n.num; }).join('<br>')
          : '📞 +91 91048 01507 (24×7)';
        var body = lines + '<br>✉️ shreehariglobalpvtltd@gmail.com<br><a href="#/" data-scroll="contact">Details →</a>';
        return A(body, body, body, body);
      } },
    { k: ['time', 'timing', 'departure', 'schedule', 'boarding', 'stop', 'stops', 'kaha', 'where', 'समय', 'कति बजे', 'कब', 'टाइम', 'बोर्डिङ', 'बोर्डिंग', 'कहाँ', 'कहां', 'ટાઈમ', 'ક્યારે'],
      a: () => A('Departures — ' + depTimes() + '. Report 60 min early at your boarding point (international route).',
        'प्रस्थान — ' + depTimes() + '। बोर्डिंग पॉइंट पर 60 मिनट पहले पहुँचें।',
        'प्रस्थान — ' + depTimes() + '। बोर्डिङ पोइन्टमा 60 मिनेट अगाडि आउनुहोस्।',
        'પ્રસ્થાન — ' + depTimes() + '. બોર્ડિંગ પોઇન્ટ પર 60 મિનિટ વહેલા પહોંચો.') },
    { k: ['sos', 'safety', 'women', 'emergency', 'महिला', 'सुरक्षा', 'આપાતકાલ', 'મહિલા', 'સુરક્ષા'],
      a: () => A('🛡️ Women-safe travel: reserved seats, CCTV, experienced crew, and a red 🆘 SOS button on your ticket & tracking pages (police, driver, live-location share).',
        '🛡️ महिला-सुरक्षित यात्रा: आरक्षित सीटें, CCTV, अनुभवी क्रू, और टिकट/ट्रैकिंग पेज पर लाल 🆘 SOS बटन (पुलिस, ड्राइवर, लाइव लोकेशन)।',
        '🛡️ महिला-सुरक्षित यात्रा: आरक्षित सिट, CCTV, अनुभवी चालक दल, र टिकट/ट्र्याकिङ पेजमा रातो 🆘 SOS बटन (प्रहरी, चालक, लाइभ लोकेसन)।',
        '🛡️ મહિલા-સુરક્ષિત મુસાફરી: અનામત સીટ, CCTV, અનુભવી ક્રૂ, અને ટિકિટ પેજ પર લાલ 🆘 SOS બટન.') },
    { k: ['become agent', 'become an agent', 'agent program', 'agent banna', 'agent banne', 'commission', 'कमीशन', 'कमिसन', 'एजेंट बनना', 'एजेन्ट बन्न', 'एजेन्ट बन्ने', 'એજન્ટ બનવું', 'કમિશન'],
      a: () => A('Join our agent program: earn commission on every booking. <a href="/agreements/apply.html" target="_blank">🤝 Apply here</a> to register, then sign in at the <a href="/admin/" target="_blank">Agent Panel</a>.',
        'एजेंट प्रोग्राम: हर बुकिंग पर कमीशन कमाएँ। <a href="/agreements/apply.html" target="_blank">🤝 यहाँ आवेदन करें</a>, फिर <a href="/admin/" target="_blank">एजेंट पैनल</a> में साइन इन करें।',
        'एजेन्ट कार्यक्रम: हरेक बुकिङमा कमिसन कमाउनुहोस्। <a href="/agreements/apply.html" target="_blank">🤝 यहाँ आवेदन दिनुहोस्</a>, अनि <a href="/admin/" target="_blank">एजेन्ट प्यानल</a> मा साइन इन गर्नुहोस्।',
        'એજન્ટ પ્રોગ્રામ: દરેક બુકિંગ પર કમિશન કમાઓ. <a href="/agreements/apply.html" target="_blank">🤝 અહીં અરજી કરો</a>, પછી <a href="/admin/" target="_blank">એજન્ટ પેનલ</a> માં સાઇન ઇન કરો.') },
    { k: ['book', 'seat', 'booking', 'बुक', 'सिट', 'सीट', 'બુક', 'સીટ'],
      a: () => A('Booking is easy: pick From/To & date above → choose seats or cabin → passenger details → pay by UPI/eSewa/link/COD → digital QR ticket. <a href="#/" data-scroll="search-anchor">Start →</a>',
        'बुकिंग आसान है: ऊपर From/To और तारीख चुनें → सीट/केबिन चुनें → यात्री विवरण → UPI/eSewa/लिंक/COD से भुगतान → डिजिटल QR टिकट। <a href="#/" data-scroll="search-anchor">शुरू करें →</a>',
        'बुकिङ सजिलो छ: माथि From/To र मिति छान्नुहोस् → सिट/क्याबिन → यात्रु विवरण → भुक्तानी → डिजिटल QR टिकट। <a href="#/" data-scroll="search-anchor">सुरु गर्नुहोस् →</a>',
        'બુકિંગ સરળ છે: ઉપર From/To અને તારીખ પસંદ કરો → સીટ/કેબિન → મુસાફર વિગતો → ચુકવણી → ડિજિટલ QR ટિકિટ. <a href="#/" data-scroll="search-anchor">શરૂ કરો →</a>') }
  ];
  const GREET = A('🙏 Namaste! I am SHG Sahayak. Ask me about fares, private/sharing cabins, refunds, tracking, payments, timings…',
    '🙏 नमस्ते! मैं SHG सहायक हूँ। किराया, प्राइवेट/शेयरिंग केबिन, रिफंड, ट्रैकिंग, भुगतान, समय — कुछ भी पूछें…',
    '🙏 नमस्ते! म SHG सहायक हुँ। भाडा, प्राइभेट/सेयरिङ क्याबिन, फिर्ता, ट्र्याकिङ, भुक्तानी, समय — जे पनि सोध्नुहोस्…',
    '🙏 નમસ્તે! હું SHG સહાયક છું. ભાડું, પ્રાઇવેટ/શેરિંગ કેબિન, રિફંડ, ટ્રેકિંગ, ચુકવણી — કંઈપણ પૂછો…');
  const FALLBACK = A('Sorry, I did not understand that. Try the quick buttons below, or call 📞 +91 91048 01507 (24×7).',
    'माफ़ कीजिए, समझ नहीं पाया। नीचे के बटन आज़माएँ, या 📞 +91 91048 01507 (24×7) पर कॉल करें।',
    'माफ गर्नुहोस्, बुझिनँ। तलका बटन प्रयोग गर्नुहोस्, वा 📞 +91 91048 01507 (24×7) मा फोन गर्नुहोस्।',
    'માફ કરશો, સમજાયું નહીં. નીચેના બટન અજમાવો, અથવા 📞 +91 91048 01507 પર કૉલ કરો.');
  /* Quick replies (13 Sep 2026, master prompt): Book · Track · Cancel/Refund ·
     Call agent · Route info · Luggage first, then Fares and the Complaint desk.
     The second string is what gets "typed", so each chip lands on an intent
     that already exists (or on the human handoff for Call Agent). */
  const CHIPS = {
    en: [['🎫 Book Ticket', 'book ticket'], ['🛰️ Track Bus', 'track bus'], ['↩️ Cancel / Refund', 'cancel refund'], ['📞 Call Agent', 'talk to agent'], ['🗺️ Route Info', 'route stops timing'], ['🧳 Luggage Rules', 'luggage'], ['💰 Fares', 'fare'], ['❌ Complaint', 'complaint']],
    hi: [['🎫 टिकट बुक', 'बुक टिकट'], ['🛰️ बस ट्रैक', 'ट्रैक'], ['↩️ रद्द / रिफंड', 'रद्द रिफंड'], ['📞 एजेंट से बात', 'एजेंट से बात करनी'], ['🗺️ रूट जानकारी', 'बोर्डिंग समय'], ['🧳 सामान नियम', 'सामान'], ['💰 किराया', 'किराया'], ['❌ शिकायत', 'शिकायत']],
    ne: [['🎫 टिकट बुक', 'बुक गर्नु'], ['🛰️ बस ट्र्याक', 'ट्र्याक'], ['↩️ रद्द / फिर्ता', 'रद्द फिर्ता'], ['📞 कर्मचारीसँग कुरा', 'कर्मचारीसँग कुरा गर्नु'], ['🗺️ रुट जानकारी', 'बोर्डिङ समय'], ['🧳 सामान नियम', 'सामान'], ['💰 भाडा', 'भाडा'], ['❌ गुनासो', 'गुनासो']],
    gu: [['🎫 ટિકિટ બુક', 'બુક'], ['🛰️ બસ ટ્રેક', 'ટ્રેક'], ['↩️ રદ / રિફંડ', 'રદ રિફંડ'], ['📞 વ્યક્તિ સાથે વાત', 'વ્યક્તિ સાથે વાત કરવી'], ['🗺️ રૂટ માહિતી', 'ટાઈમ'], ['🧳 સામાન', 'સામાન'], ['💰 ભાડું', 'ભાડું'], ['❌ ફરિયાદ', 'ફરિયાદ']]
  };

  /* Reply language (13 Sep 2026). The dropdown stays the user's choice, but a
     message that clearly shows its language sets the reply language, so
     "bus kitne baje hai?" is answered in Hindi and "bus kati baje chha?" in
     Nepali whatever the panel is set to. Sticky until the dropdown changes;
     chips always follow the dropdown. Whole-word markers only, so a "छ"
     inside a Hindi word never reads as Nepali; a tie means "not sure" and the
     current language stays. var, not let: lang() must never hit a TDZ. */
  var msgLang = '';
  function lang() { return msgLang || langSel.value || 'en'; }
  const LANG_MARKS = {
    hi: ['hai', 'hain', 'kitne', 'kitna', 'kitni', 'kya', 'kab', 'kahan', 'mujhe', 'mera', 'meri', 'mere', 'chahiye', 'nahi', 'nahin',
         'karna', 'karni', 'kaise', 'aaj', 'hoga', 'hogi', 'milega', 'milegi', 'wala', 'wali', 'raha', 'rahi', 'kaun', 'kyun',
         'bataiye', 'batao', 'chalegi', 'jayegi', 'hamein', 'humein', 'apna', 'apni',
         'है', 'हैं', 'कितने', 'कितना', 'कितनी', 'क्या', 'कब', 'मुझे', 'मेरा', 'मेरी', 'मेरे', 'चाहिए', 'नहीं', 'करना', 'कैसे',
         'होगा', 'होगी', 'मिलेगा', 'मिलेगी', 'वाला', 'रहा', 'रही', 'कौन', 'क्यों', 'बताइए', 'बताओ', 'चलेगी', 'जाएगी', 'हमें', 'अपना'],
    ne: ['cha', 'chha', 'chhan', 'chan', 'chaina', 'chhaina', 'kati', 'kahile', 'mero', 'garnu', 'garne', 'huncha', 'hunchha',
         'bhayo', 'kasari', 'parcha', 'parchha', 'sakchu', 'bholi', 'aaja', 'hola', 'paincha', 'aune', 'kata', 'bhannu', 'dinu',
         'hajur', 'chhutcha', 'chalcha', 'pugcha', 'hidcha', 'tapai', 'tapain', 'tapaiko', 'malai', 'hami', 'hamro',
         'छ', 'छन्', 'छैन', 'कति', 'कहिले', 'मेरो', 'गर्नु', 'गर्ने', 'हुन्छ', 'भयो', 'कसरी', 'पर्छ', 'सक्छु', 'भोलि', 'होला',
         'पाइन्छ', 'आउने', 'कता', 'छुट्छ', 'चल्छ', 'पुग्छ', 'तपाईं', 'तपाईंको', 'मलाई', 'हामी', 'हाम्रो'],
    en: ['what', 'when', 'where', 'how', 'which', 'who', 'why', 'is', 'are', 'does', 'do', 'can', 'the', 'please', 'will',
         'there', 'much', 'many', 'my', 'i', 'am', 'want', 'need']
  };
  function detectLang(text) {
    const s = String(text || '');
    if (/[\u0A80-\u0AFF]/.test(s)) return 'gu';
    const toks = s.toLowerCase().split(/[\s,.!?;:()"'\u0964\u0965\u2018\u2019\u201C\u201D\/-]+/).filter(Boolean);
    let hi = 0, ne = 0, en = 0;
    toks.forEach(function (w) {
      if (LANG_MARKS.hi.indexOf(w) >= 0) hi++;
      if (LANG_MARKS.ne.indexOf(w) >= 0) ne++;
      if (LANG_MARKS.en.indexOf(w) >= 0) en++;
    });
    if (hi > ne) return 'hi';
    if (ne > hi) return 'ne';
    if (hi === 0 && en > 0 && !/[\u0900-\u097F]/.test(s)) return 'en';
    return '';
  }

  /* ================================================================
     LIVE ANSWERS — the assistant reading the app's own data.

     The intents above are good at policy ("what is the refund rule")
     but they cannot answer the questions people actually type: "where
     is my ticket", "SHG-2026-00042 ko status", "bholi seat cha?",
     "next bus kahile?". Those need the data already sitting in DB, and
     it is all right here in the browser — no server round-trip, so the
     reply is instant even on a bad connection.

     Tried BEFORE the keyword intents; returns null when nothing here
     applies, and the keyword matcher takes over unchanged.
  ================================================================ */

  /* Pick a string for the active language, falling back to English. */
  function L(en, hi, ne, gu) { const m = { en: en, hi: hi, ne: ne, gu: gu }; return m[lang()] || en; }

  /* Keyword test that actually works in Devanagari and Gujarati.

     `\b` in JavaScript is defined on ASCII word characters only, so a
     pattern like /\bसिट\b/ can never match — which is how "भोलि सिट खाली
     छ?" used to fall through to a generic answer while the English "is
     there a seat tomorrow" worked fine. That is backwards for this route.
     ASCII words still get a boundary check (so "id" doesn't match
     "video"); everything else is a plain substring test. */
  function has(q, words) {
    return words.some(function (w) {
      if (/^[\x00-\x7F]+$/.test(w)) {
        return new RegExp('(^|[^a-z0-9])' + w.replace(/[.*+?^${}()|[\]\\]/g, '\\$&') + '([^a-z0-9]|$)', 'i').test(q);
      }
      return q.indexOf(w) >= 0;
    });
  }

  /** today / tomorrow / a written date mentioned in the question. */
  function dateFromText(q) {
    if (has(q, ['today', 'aaj', 'आज', 'આજ'])) return todayISO();
    if (has(q, ['tomorrow', 'kal', 'bholi', 'भोलि', 'कल', 'આવતીકાલ'])) return addDaysISO(todayISO(), 1);
    const iso = q.match(/(20\d{2}-\d{2}-\d{2})/);
    if (iso) return iso[1];
    return null;
  }

  /** Routes whose city names appear in the question. */
  function routesFromText(q) {
    const active = (DB.routes || []).filter(r => r.active);
    const hits = active.filter(r =>
      q.indexOf(String(r.from).toLowerCase()) >= 0 || q.indexOf(String(r.to).toLowerCase()) >= 0);
    return hits.length ? hits : active;
  }

  /** A booking summary line the passenger can act on. */
  function bookingCard(b) {
    const r = routeById(b.routeId) || {};
    const st = b.status === 'confirmed' ? '✅' : b.status === 'pending' ? '⏳' : '❌';
    return st + ' <b>' + esc(b.id) + '</b> — ' + esc((r.from || '?') + ' → ' + (r.to || '?'))
      + '<br>' + fmtDate(b.date) + ' · ' + L('Seat', 'सीट', 'सिट', 'સીટ') + ' ' + esc(seatLabelJoin(b.seats, r.type, b.bookingType))
      + ' · <b>' + inr(b.total) + '</b>'
      + '<br><a href="#/ticket/' + esc(b.id) + '">' + L('Open ticket →', 'टिकट खोलें →', 'टिकट खोल्नुहोस् →', 'ટિકિટ ખોલો →') + '</a>';
  }

  /* Where everything lives, so "X kaha cha?" always has an answer. */
  const WHERE = [
    { k: ['download', 'pdf', 'डाउनलोड', 'ડાઉનલોડ'],
      a: () => L('Your ticket PDF: <a href="#/my">My Bookings</a> → the booking → <b>PDF</b>. It also auto-downloads the moment a booking is confirmed.',
                 'टिकट PDF: <a href="#/my">मेरी बुकिंग</a> → बुकिंग → <b>PDF</b>। पुष्टि होते ही अपने-आप भी डाउनलोड होता है।',
                 'टिकट PDF: <a href="#/my">मेरो बुकिङ</a> → बुकिङ → <b>PDF</b>। पुष्टि हुनेबित्तिकै आफैं पनि डाउनलोड हुन्छ।',
                 'ટિકિટ PDF: <a href="#/my">મારી બુકિંગ</a> → બુકિંગ → <b>PDF</b>.') },
    { k: ['cancel', 'रद्द', 'कैंसिल', 'क्यान्सिल', 'રદ'],
      a: () => L('Cancel: <a href="#/my">My Bookings</a> → the booking → <b>Cancel</b>. The refund amount is shown before you confirm.',
                 'रद्द करें: <a href="#/my">मेरी बुकिंग</a> → बुकिंग → <b>Cancel</b>। पुष्टि से पहले रिफंड रकम दिखती है।',
                 'रद्द गर्न: <a href="#/my">मेरो बुकिङ</a> → बुकिङ → <b>Cancel</b>। पुष्टि गर्नुअघि फिर्ता रकम देखिन्छ।',
                 'રદ કરો: <a href="#/my">મારી બુકિંગ</a> → બુકિંગ → <b>Cancel</b>.') },
    { k: ['rebook', 'again', 'फिर से', 'फेरि', 'दोबारा', 'ફરીથી'],
      a: () => L('One-tap rebook: <a href="#/my">My Bookings</a> → <b>🔁 Book again</b> — same route, tomorrow\'s date, your details already filled.',
                 'एक टैप में दोबारा: <a href="#/my">मेरी बुकिंग</a> → <b>🔁 फिर से बुक करें</b> — वही रूट, कल की तारीख, विवरण भरा हुआ।',
                 'एक ट्यापमा फेरि: <a href="#/my">मेरो बुकिङ</a> → <b>🔁 फेरि बुक गर्नुहोस्</b> — उही रुट, भोलिको मिति, विवरण भरिएको।',
                 'એક ટેપમાં ફરીથી: <a href="#/my">મારી બુકિંગ</a> → <b>🔁 ફરી બુક કરો</b>.') },
    { k: ['language', 'भाषा', 'ભાષા'],
      a: () => L('Language: the 🌐 buttons in the header — English / हिन्दी / नेपाली. Your choice is remembered.',
                 'भाषा: हेडर में 🌐 बटन — English / हिन्दी / नेपाली। आपकी पसंद याद रहती है।',
                 'भाषा: हेडरमा 🌐 बटन — English / हिन्दी / नेपाली। तपाईंको छनोट सम्झिन्छ।',
                 'ભાષા: હેડરમાં 🌐 બટન.') },
    { k: ['dark', 'night', 'डार्क', 'डार्क मोड', 'ડાર્ક'],
      a: () => L('Dark mode: the 🌙 toggle in the header.', 'डार्क मोड: हेडर में 🌙 बटन।',
                 'डार्क मोड: हेडरमा 🌙 बटन।', 'ડાર્ક મોડ: હેડરમાં 🌙 બટન.') },
    { k: ['proof', 'screenshot', 'utr', 'स्क्रीनशॉट', 'प्रमाण', 'સ્ક્રીનશોટ'],
      a: () => L('Payment proof: at checkout, paste the 12-digit UTR <i>or</i> upload the payment screenshot — either one is enough.',
                 'भुगतान प्रमाण: चेकआउट पर 12-अंकों का UTR डालें <i>या</i> स्क्रीनशॉट अपलोड करें — कोई एक ही काफ़ी है।',
                 'भुक्तानी प्रमाण: चेकआउटमा 12 अंकको UTR हाल्नुहोस् <i>वा</i> स्क्रिनसट अपलोड गर्नुहोस् — कुनै एक भए पुग्छ।',
                 'ચુકવણી પુરાવો: ચેકઆઉટ પર UTR અથવા સ્ક્રીનશોટ.') },
    { k: ['agent', 'commission', 'एजेन्ट', 'एजेंट', 'कमिसन', 'कमीशन', 'એજન્ટ'],
      a: () => L('Agents sign in with their own username and password: <a href="/admin/" target="_blank">Agent Panel</a> → sales, wallet, commission and cash-in-hand.',
                 'एजेंट अपने यूज़रनेम-पासवर्ड से साइन इन करें: <a href="/admin/" target="_blank">एजेंट पैनल</a> → बिक्री, वॉलेट, कमीशन।',
                 'एजेन्टले आफ्नै युजरनेम-पासवर्डबाट साइन इन गर्नुहोस्: <a href="/admin/" target="_blank">एजेन्ट प्यानल</a> → बिक्री, वालेट, कमिसन।',
                 'એજન્ટ પોતાના યુઝરનેમ-પાસવર્ડથી: <a href="/admin/" target="_blank">એજન્ટ પેનલ</a>.') },
  ];

  function liveAnswer(text) {
    const raw = String(text || '');
    const q   = ' ' + raw.toLowerCase() + ' ';

    /* ---- 1. A PNR in the message — the most specific thing anyone can ask */
    const pnrHit = raw.toUpperCase().match(/\bSHG[-\s]?[A-Z0-9][A-Z0-9-]{3,}/);
    if (pnrHit) {
      const pnr = pnrHit[0].replace(/\s+/g, '-').replace(/-+/g, '-');
      const b = (DB.bookings || []).find(x => String(x.id).toUpperCase() === pnr);
      if (b) {
        const when = depTimestamp(b) - Date.now();
        const soon = when > 0 && when < 36 * 3600 * 1000
          ? '<br>🕒 ' + L('Departs in about ', 'लगभग ', 'लगभग ', 'લગભગ ') + Math.round(when / 3600000)
            + L(' hours.', ' घंटे में प्रस्थान।', ' घण्टामा प्रस्थान।', ' કલાકમાં પ્રસ્થાન.')
          : '';
        return bookingCard(b) + soon;
      }
      return L('I could not find ' + esc(pnr) + ' on this device. Open <a href="#/my">My Bookings</a> and sign in with the mobile number used at booking.',
               esc(pnr) + ' इस डिवाइस पर नहीं मिला। <a href="#/my">मेरी बुकिंग</a> खोलें और बुकिंग वाले मोबाइल से साइन इन करें।',
               esc(pnr) + ' यो डिभाइसमा भेटिएन। <a href="#/my">मेरो बुकिङ</a> खोली बुकिङ गरेको मोबाइलबाट साइन इन गर्नुहोस्।',
               esc(pnr) + ' આ ડિવાઇસ પર મળ્યું નહીં. <a href="#/my">મારી બુકિંગ</a> ખોલો.');
    }

    /* ---- 2. "my ticket / my booking" — their own trips */
    if (has(q, ['my ticket', 'my tickets', 'my booking', 'my bookings', 'my trip', 'my trips',
                'mero ticket', 'mera ticket', 'mero booking',
                'मेरो टिकट', 'मेरो बुकिङ', 'मेरा टिकट', 'मेरी बुकिंग', 'मेरी टिकट', 'મારી ટિકિટ', 'મારી બુકિંગ'])) {
      const mine = (DB.bookings || []).slice().sort((a, b2) => b2.createdAt - a.createdAt);
      if (!mine.length) {
        return L('No bookings on this device yet. <a href="#/" data-scroll="search-anchor">Book a seat →</a>',
                 'इस डिवाइस पर अभी कोई बुकिंग नहीं। <a href="#/" data-scroll="search-anchor">सीट बुक करें →</a>',
                 'यो डिभाइसमा अहिलेसम्म बुकिङ छैन। <a href="#/" data-scroll="search-anchor">सिट बुक गर्नुहोस् →</a>',
                 'આ ડિવાઇસ પર હજી કોઈ બુકિંગ નથી.');
      }
      const head = L('You have ', 'आपकी ', 'तपाईंका ', 'તમારી ') + mine.length
        + L(' booking(s). Most recent:', ' बुकिंग हैं। नवीनतम:', ' बुकिङ छन्। पछिल्लो:', ' બુકિંગ છે. તાજેતરની:');
      return head + '<br>' + bookingCard(mine[0])
        + '<br><a href="#/my">' + L('See all →', 'सभी देखें →', 'सबै हेर्नुहोस् →', 'બધી જુઓ →') + '</a>';
    }

    /* ---- 3. Seats free on a date — a real count, not a promise */
    if (has(q, ['seat', 'seats', 'khali', 'khaali', 'available', 'availability',
                'सिट', 'सीट', 'खाली', 'उपलब्ध', 'સીટ', 'ખાલી'])
        && !has(q, ['seat map', 'seat no', 'seat number'])) {
      const date = dateFromText(q) || addDaysISO(todayISO(), 1);
      /* This route runs five buses each way, so the city pair alone would
         print the same line five times. The departure time is what actually
         tells them apart to a passenger. */
      const lines = routesFromText(q).slice(0, 5).map(r => {
        const total = seatIdsFor(r).length;
        const taken = bookedSeatsFor(r.id, date).length + lockedSeatsFor(r.id, date).length;
        const free  = Math.max(0, total - taken);
        const dot   = free === 0 ? '🔴' : free < 6 ? '🟠' : '🟢';
        return dot + ' ' + esc(r.depTime || '') + ' ' + esc(r.from + ' → ' + r.to)
          + ' · <b>' + free + '</b>/' + total
          + L(' free', ' खाली', ' खाली', ' ખાલી');
      }).join('<br>');
      return '📅 ' + fmtDate(date) + '<br>' + lines
        + '<br><a href="#/" data-scroll="search-anchor">' + L('Pick a seat →', 'सीट चुनें →', 'सिट छान्नुहोस् →', 'સીટ પસંદ કરો →') + '</a>';
    }

    /* ---- 4. Next departure — with a live countdown */
    if (has(q, ['next bus', 'next departure', 'next trip', 'kahile', 'kab jayegi', 'kab hai',
                'अर्को बस', 'अर्को', 'अगली बस', 'कहिले', 'कब जाएगी', 'હવે પછી'])) {
      const now = Date.now();
      let best = null;
      (DB.routes || []).filter(r => r.active).forEach(r => {
        [0, 1, 2].forEach(d => {
          const iso = addDaysISO(todayISO(), d);
          const ts  = new Date(iso + 'T' + (r.depTime || '00:00') + ':00').getTime();
          if (ts > now && (!best || ts < best.ts)) best = { ts: ts, r: r, iso: iso };
        });
      });
      if (best) {
        const hrs = (best.ts - now) / 3600000;
        return '🚌 ' + esc(best.r.from + ' → ' + best.r.to) + '<br>'
          + fmtDate(best.iso) + ' · ' + esc(best.r.depTime)
          + ' — ' + (hrs < 24 ? L('in about ', 'लगभग ', 'लगभग ', 'લગભગ ') + Math.round(hrs) + L(' hours', ' घंटे में', ' घण्टामा', ' કલાકમાં')
                              : L('in ', '', '', '') + Math.round(hrs / 24) + L(' days', ' दिन में', ' दिनमा', ' દિવસમાં'))
          + '<br><a href="#/" data-scroll="search-anchor">' + L('Book it →', 'बुक करें →', 'बुक गर्नुहोस् →', 'બુક કરો →') + '</a>';
      }
    }

    /* ---- 3b. Today's buses (v4.0 A4) — the whole board in one reply.
       DB.routes is local, so this answers offline too; when the server
       occupancy snapshot is warm (SeatSrv) the seat counts are the
       database's, not this browser's guess. */
    if (has(q, ["today's buses", 'todays buses', 'aaj ki bus', 'aajko bus', 'aaj ka bus',
                'आज की बस', 'आजको बस', 'आजका बस', 'આજની બસ'])) {
      const today = todayISO();
      const rows = (DB.routes || []).filter(r => r.active).slice(0, 10).map(r => {
        const srv = (typeof SeatSrv !== 'undefined') && SeatSrv.snap(r.id, today);
        const total = seatIdsFor(r).length;
        const free = srv ? Math.max(0, total - srv.booked.length - srv.locked.length)
                         : Math.max(0, total - bookedSeatsFor(r.id, today).length - lockedSeatsFor(r.id, today).length);
        const dot = free === 0 ? '🔴' : free < 6 ? '🟠' : '🟢';
        return dot + ' <b>' + esc(r.depTime || '') + '</b> ' + esc(r.from + ' → ' + r.to)
          + ' <small>(' + esc(r.busName || '') + ')</small> · ' + free + L(' free', ' खाली', ' खाली', ' ખાલી');
      });
      if (!rows.length) return L('No buses on the board today.', 'आज कोई बस नहीं।', 'आज कुनै बस छैन।', 'આજે કોઈ બસ નથી.');
      return '🚌 ' + fmtDate(today) + '<br>' + rows.join('<br>')
        + '<br><a href="#/" data-scroll="search-anchor">' + L('Book a seat →', 'सीट बुक करें →', 'सिट बुक गर्नुहोस् →', 'સીટ બુક કરો →') + '</a>';
    }

    /* ---- 4a. Complaint desk — category menu, then the flow in send() */
    if (has(q, ['complaint', 'complain', 'shikayat', 'gunaso', 'शिकायत', 'गुनासो', 'ફરિયાદ'])) {
      return Complaint.menuHtml();
    }
    if (has(q, ['still not resolved', 'not resolved', 'हल नहीं', 'समाधान भएन'])) {
      return L('Taking you straight to the office — they answer complaints personally:',
               'सीधे ऑफिस से जोड़ रहा हूँ:', 'सीधै अफिससँग जोड्दैछु:', 'સીધા ઓફિસ સાથે:')
        + '<br>' + waForwardHtml('Complaint escalation — still not resolved');
    }

    /* ---- 4b. District transit advisor — "म Surkhet मा छु, kasari aaune?"
       Pure cached data (works offline), but the leave-by time is computed
       from the LIVE departure in DB.routes, so a rescheduled bus reprices
       the advice automatically instead of quoting a stale 6 AM. */
    {
      const hit = SHG_DISTRICTS.find(d => has(q, d.k));
      if (hit) {
        // Earliest departure from the district's boarding city, today's board.
        let dep = null;
        (DB.routes || []).filter(r => r.active && r.from === hit.city).forEach(r => {
          if (!dep || String(r.depTime) < String(dep)) dep = r.depTime;
        });
        const opts = hit.opts ? '<br>' + hit.opts : '';
        let leaveLine = '';
        if (dep) {
          const [dh, dm] = String(dep).split(':').map(Number);
          const mins = dh * 60 + dm - Math.round(hit.h * 60) - 45;   // 45 min buffer
          const lm = ((mins % 1440) + 1440) % 1440;
          const leaveAt = String(Math.floor(lm / 60)).padStart(2, '0') + ':' + String(lm % 60).padStart(2, '0');
          leaveLine = '<br>⏰ ' + L('Bus departs ' + esc(hit.city) + ' at <b>' + esc(dep) + '</b> — leave ' + esc(hit.name) + ' by <b>' + leaveAt + '</b>' + (mins < 0 ? ' (the previous day)' : '') + '.',
            'बस ' + esc(hit.city) + ' से <b>' + esc(dep) + '</b> बजे छूटती है — ' + esc(hit.name) + ' से <b>' + leaveAt + '</b>' + (mins < 0 ? ' (एक दिन पहले)' : '') + ' तक निकलें।',
            'बस ' + esc(hit.city) + 'बाट <b>' + esc(dep) + '</b> बजे छुट्छ — ' + esc(hit.name) + 'बाट <b>' + leaveAt + '</b>' + (mins < 0 ? ' (अघिल्लो दिन)' : '') + ' सम्ममा निस्कनुहोस्।',
            'બસ ' + esc(hit.city) + 'થી <b>' + esc(dep) + '</b> વાગ્યે ઉપડે છે.');
        }
        return '📍 ' + esc(hit.name) + ' → ' + esc(hit.city) + ': <b>~' + hit.km + ' km</b> ('
          + L('about ', 'लगभग ', 'लगभग ', 'લગભગ ') + hit.h + L(' h by road', ' घंटे सड़क से', ' घण्टा सडकबाट', ' કલાક') + ')'
          + opts + leaveLine
          + '<br><a href="#/" data-scroll="search-anchor">' + L('Book your seat →', 'सीट बुक करें →', 'सिट बुक गर्नुहोस् →', 'સીટ બુક કરો →') + '</a>';
      }
    }

    /* ---- 5. "Where is X?" — the app's own map */
    if (has(q, ['where', 'kaha', 'kahan', 'kata', 'how do i', 'how to', 'kasari', 'kaise',
                'कहाँ', 'कहां', 'कता', 'कैसे', 'कसरी', 'ક્યાં', 'કેવી રીતે'])) {
      for (let i = 0; i < WHERE.length; i++) {
        if (has(q, WHERE[i].k)) return WHERE[i].a();
      }
    }

    return null;
  }

  /* Feeder-district table for the transit advisor above. Cached in the app
     bundle itself, so it answers offline — exactly the passengers (Surkhet,
     Dailekh, Jumla hill roads) who most often have no signal. km/h are road
     figures for the standard route; `city` is the S Hari boarding city the
     district feeds into, and `opts` lists local transport with fares. */
  const SHG_DISTRICTS = [
    { k: ['surkhet', 'सुर्खेत', 'birendranagar', 'बिरेन्द्रनगर'], name: 'Surkhet', city: 'Nepalgunj', km: 89, h: 2.5,
      opts: '🚌 Local bus ~NPR 250 (3h) · 🚕 Taxi ~NPR 2500 (2.5h)' },
    { k: ['dailekh', 'दैलेख'], name: 'Dailekh', city: 'Nepalgunj', km: 120, h: 3.5,
      opts: '🚌 Local bus ~NPR 350 (4h)' },
    { k: ['jumla', 'जुम्ला'], name: 'Jumla', city: 'Nepalgunj', km: 240, h: 7,
      opts: '🚌 ~7h hill road — अघिल्लो दिन नै Nepalgunj आएर बस्नु राम्रो · previous-day travel recommended' },
    { k: ['dang', 'tulsipur', 'ghorahi', 'दाङ', 'तुल्सीपुर', 'घोराही'], name: 'Dang', city: 'Nepalgunj', km: 110, h: 3,
      opts: '🚌 Local bus ~NPR 300 (3h)' },
    { k: ['kohalpur', 'कोहलपुर'], name: 'Kohalpur', city: 'Nepalgunj', km: 20, h: 0.5,
      opts: '🛺 Auto ~NPR 100 (30 min)' },
    { k: ['bardiya', 'gulariya', 'बर्दिया', 'गुलरिया'], name: 'Bardiya', city: 'Nepalgunj', km: 55, h: 1.5,
      opts: '🚌 Local bus ~NPR 150 (1.5h)' },
    { k: ['salyan', 'सल्यान'], name: 'Salyan', city: 'Nepalgunj', km: 100, h: 3, opts: '' },
    { k: ['rolpa', 'रोल्पा', 'liwang'], name: 'Rolpa', city: 'Nepalgunj', km: 150, h: 4.5, opts: '' },
    { k: ['bahraich', 'बहराइच'], name: 'Bahraich', city: 'Nepalgunj', km: 97, h: 2,
      opts: '🚌 Rupaidiha border ~97 km — S Hari bus stops at Bahraich itself; check your boarding list.' },
    { k: ['lucknow', 'लखनऊ', 'लखनउ'], name: 'Lucknow', city: 'Nepalgunj', km: 180, h: 3.5,
      opts: '🚌 The bus has a Lucknow (Alambagh) stop — board there instead of travelling to the border.' },
    { k: ['mehsana', 'मेहसाणा', 'महेसाणा', 'મહેસાણા'], name: 'Mehsana', city: 'Ahmedabad', km: 75, h: 1.5,
      opts: '🚌 Mehsana का यात्रुले अहमदाबाद (Nana Chiloda) आएर बस चढ्नुपर्छ · Board at Ahmedabad (S Hari Parking, Nana Chiloda), about 64 km. Map: www.shreehariglobal.in/route-map.php' },
  ];

  function answerIntent(text) {
    const q = ' ' + String(text || '').toLowerCase() + ' ';

    /* Live data first — a real answer about this passenger's own trip
       always beats a general one. Guarded so a data hiccup can never
       take the assistant down; it just falls through to the intents. */
    try {
      const live = liveAnswer(text);
      if (live) return { a: live, matched: true, live: true };
    } catch (e) {}

    /* Human handoff (13 Sep 2026): "agent", "human", "talk to someone" and
       their Hindi / Nepali / Gujarati forms go straight to the office on
       WhatsApp plus a call button. A person asking for a person must never
       get a FAQ paragraph. */
    if (has(q, HUMAN_WORDS)) return { a: humanHandoffHtml(text), matched: true, human: true };

    /* Timing questions (13 Sep 2026, "bus kitne baje hai?"): an o'clock word in
       any of the four languages, checked before the keyword intents so the
       Gujarati "કેટલા" (how many) cannot land on the fare answer. */
    if (has(q, TIME_WORDS)) return { a: timeAnswer(q), matched: true };

    /* SmartBook v5 (15 Oct 2026, §10): a line that reads like a booking ("Ram
       98xxxxxxxx, 2 seats, Vadodara bholi") is handed to the ONE engine - the
       home card is filled on the server's reading and the passenger books
       there with Cash / Online. Sahayak itself never books or prices. */
    if (window.SmartBook && typeof window.SmartBook.fillText === 'function'
        && (/(?:^|\D)[6-9]\d{9}(?!\d)|(?:^|\D)9[678]\d{8}(?!\d)/.test(text.replace(/[\s-]/g, ' ')) || (has(q, ['book', 'seat', 'ticket', 'बुक', 'सिट', 'सीट', 'टिकट', 'बुकिङ']) && /\d/.test(text)))) {
      var safe = String(text).replace(/[&<>"']/g, function (c) { return { '&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;', "'": '&#39;' }[c]; });
      var cardMsg = { en: 'I can fill the booking card for you — check it and tap Cash or Online.', hi: 'मैं बुकिंग कार्ड भर देता हूँ — जाँचकर Cash या Online दबाएँ।',
        ne: 'म बुकिङ कार्ड भरिदिन्छु — हेरेर Cash वा Online थिच्नुहोस्।', gu: 'હું બુકિંગ કાર્ડ ભરી દઉં — તપાસીને Cash અથવા Online દબાવો.' };
      return { a: (cardMsg[lang()] || cardMsg.en) + ' <button type="button" class="btn btn-sm" data-sb-fill="' + safe + '">📝 Card ma herau</button>', matched: true };
    }
    for (let i = 0; i < INTENTS.length; i++) {
      if (INTENTS[i].k.some(kw => q.indexOf(kw.toLowerCase()) >= 0)) return { a: INTENTS[i].a()[lang()], matched: true };
    }
    if (/^\s*(hi|hello|hey|namaste|नमस्ते|नमस्कार|નમસ્તે)\b/i.test(text)) return { a: GREET[lang()], matched: true };
    return { a: FALLBACK[lang()], matched: false };
  }
  /* Every pickup with its time, both runs, from the app's own route data (the
     same strings the booking flow reads), so a retimed stop reprices this
     answer by itself. Arrival is never promised: the office confirms it. */
  const TIME_WORDS = ['baje', 'baaje', 'bajey', 'what time', 'which time', 'departure time', 'bus time', 'bus timing', 'arrival time',
    'kab chalegi', 'kab chalti', 'kab niklegi', 'kab nikalti', 'kab jaati', 'kab jati', 'kab chhutegi', 'kab chutegi', 'kab pahunchegi',
    'kahile chalcha', 'kahile chalchha', 'kahile chhutcha', 'kahile chhutchha', 'kahile hidcha', 'kahile pugcha', 'kahile pugchha',
    'बजे', 'कब चलेगी', 'कब निकलेगी', 'कब छूटेगी', 'कब पहुँचेगी', 'कहिले छुट्छ', 'कहिले हिँड्छ', 'कहिले पुग्छ',
    'વાગે', 'ક્યારે ઉપડે', 'ક્યારે ઉપડશે', 'ક્યારે પહોંચ'];
  const ARRIVE_WORDS = ['arrive', 'arrives', 'arrival', 'reach', 'reaches', 'pahunchegi', 'pahuchegi', 'pahunchti', 'pahunchta',
    'pugcha', 'pugchha', 'pugne', 'पहुँच', 'पहुंच', 'पुग्छ', 'पुग्ने', 'પહોંચ'];
  function timeAnswer(q) {
    const routes = (DB.routes || []).filter(function (r) { return r && r.active; });
    const go = routes.find(function (r) { return isNepalPoint(r.to); });
    const back = routes.find(function (r) { return isNepalPoint(r.from); });
    if (!go && !back) {
      const ti = INTENTS.find(function (x) { return x.k.indexOf('timing') >= 0; });
      return ti ? (ti.a()[lang()] || ti.a().en) : FALLBACK[lang()];
    }
    const line = function (r) {
      const stops = (r.boarding || []).map(function (b) {
        const bp = parseBP(b);
        return bp.name ? esc(bp.name) + (bp.time ? ' <b>' + esc(bp.time) + '</b>' : '') : '';
      }).filter(Boolean);
      return '🚌 ' + esc(r.from + ' → ' + r.to) + ': ' + (stops.length ? stops.join(' · ') : '<b>' + esc(r.depTime || '') + '</b>');
    };
    let out = [go, back].filter(Boolean).map(line).join('<br>')
      + '<br>' + L('Reach your pickup 60 minutes early.', 'बोर्डिंग पॉइंट पर 60 मिनट पहले पहुँचें।',
                   'बोर्डिङ पोइन्टमा ६० मिनेट अगाडि आउनुहोस्।', 'બોર્ડિંગ પોઇન્ટ પર 60 મિનિટ વહેલા પહોંચો.');
    if (has(q, ARRIVE_WORDS)) {
      out += '<br>' + L('The arrival time is confirmed by the office on the day of travel.',
                        'पहुँचने का समय यात्रा के दिन ऑफिस बताता है।',
                        'पुग्ने समय यात्राको दिन कार्यालयले पुष्टि गर्छ।',
                        'પહોંચવાનો સમય મુસાફરીના દિવસે ઓફિસ જણાવે છે.');
    }
    return out + '<br><a href="#/" data-scroll="search-anchor">'
      + L('Book a seat →', 'सीट बुक करें →', 'सिट बुक गर्नुहोस् →', 'સીટ બુક કરો →') + '</a>';
  }
  const HUMAN_WORDS = ['human', 'agent', 'real person', 'talk to', 'speak to', 'call me', 'operator', 'customer care', 'helpline',
    'manav', 'insaan', 'aadmi', 'baat karni', 'baat karo', 'kura garna', 'manche', 'karmachari',
    'मानिस', 'मान्छे', 'कर्मचारी', 'कुरा गर्न', 'एजेन्ट', 'इंसान', 'आदमी', 'बात करनी', 'बात करो', 'एजेंट',
    'માણસ', 'વ્યક્તિ સાથે', 'વાત કરવી', 'એજન્ટ'];
  function humanHandoffHtml(q) {
    const num = (typeof digits === 'function' ? digits(S().phone) : '') || '919104801507';
    const wa = 'https://wa.me/' + num + '?text=' + encodeURIComponent(
      L('Namaste, I need to talk to a person about: ', 'नमस्ते, मुझे किसी व्यक्ति से बात करनी है: ', 'नमस्ते, मलाई कर्मचारीसँग कुरा गर्नु छ: ', 'નમસ્તે, મને વ્યક્તિ સાથે વાત કરવી છે: ') + String(q || '').slice(0, 300));
    return L('Connecting you to our team 🙏 A real person replies on WhatsApp within minutes (7 AM – 11 PM).',
             'आपको हमारी टीम से जोड़ रहे हैं 🙏 WhatsApp पर एक व्यक्ति कुछ मिनटों में जवाब देगा (सुबह 7 – रात 11)।',
             'तपाईंलाई हाम्रो टिमसँग जोड्दैछु 🙏 WhatsApp मा कर्मचारीले केही मिनेटमा जवाफ दिन्छन् (बिहान ७ – राति ११)।',
             'તમને અમારી ટીમ સાથે જોડી રહ્યા છીએ 🙏 WhatsApp પર વ્યક્તિ થોડી મિનિટોમાં જવાબ આપશે (સવારે 7 – રાત્રે 11).')
      + '<br><a class="ai-wa-cta" href="' + wa + '" target="_blank" rel="noopener">💬 WhatsApp</a>'
      + '<a class="ai-wa-cta ai-call-cta" href="tel:+' + num + '">📞 ' + L('Call', 'कॉल', 'फोन', 'કૉલ') + '</a>';
  }
  /* When the rule-based bot can't answer, hand off to a human on WhatsApp
     with the user's own question pre-filled — a miss becomes a lead. */
  function waForwardHtml(q) {
    const num = (typeof digits === 'function' ? digits(S().phone) : '') || '919104801507';
    const url = 'https://wa.me/' + num + '?text=' + encodeURIComponent('SHG Sahayak — ' + q);
    const label = { en: '💬 Ask us on WhatsApp', hi: '💬 WhatsApp पर पूछें', ne: '💬 WhatsApp मा सोध्नुहोस्', gu: '💬 WhatsApp પર પૂછો' }[lang()] || '💬 Ask us on WhatsApp';
    return '<a class="ai-wa-cta" href="' + url + '" target="_blank" rel="noopener">' + label + '</a>';
  }
  function addMsg(html, who) {
    const d = document.createElement('div');
    d.className = 'ai-msg ' + who;
    if (who === 'user') d.textContent = html; else d.innerHTML = html;
    msgs.appendChild(d);
    msgs.scrollTop = msgs.scrollHeight;
    persistChat(who, html);
    if (who === 'bot') markUnread();
  }
  /* Transcript memory (13 Sep 2026): the last 20 bubbles survive a reload,
     so a passenger who comes back sees the answer they were given, and the
     Claude fallback gets the same context (rebuilt in restoreChat()).
     Cleared by the 🗑️ button. User bubbles are restored as text, never HTML. */
  const CHAT_KEY = 'shg:chat';
  function chatLoad() { try { return JSON.parse(localStorage.getItem(CHAT_KEY) || '[]'); } catch (e) { return []; } }
  function chatSave(list) { try { localStorage.setItem(CHAT_KEY, JSON.stringify(list.slice(-20))); } catch (e) {} }
  function persistChat(who, html) {
    const list = chatLoad();
    list.push({ w: who === 'user' ? 'user' : 'bot', h: String(html).slice(0, 2000), t: Date.now() });
    chatSave(list);
  }
  function restoreChat() {
    const list = chatLoad();
    if (!list.length) return false;
    list.forEach(function (m) {
      const d = document.createElement('div');
      d.className = 'ai-msg ' + (m.w === 'user' ? 'user' : 'bot');
      if (m.w === 'user') d.textContent = m.h; else d.innerHTML = m.h;
      msgs.appendChild(d);
      remember(m.w === 'user' ? 'user' : 'assistant', m.h);
    });
    msgs.scrollTop = msgs.scrollHeight;
    return true;
  }
  /* Unread dot on the floating button, only while the panel is closed. */
  function markUnread() { if (!panel.classList.contains('open')) fab.classList.add('has-unread'); }
  /* Claude answers arrive as plain text: make app routes and links tappable
     AFTER escaping, so nothing the model writes can inject markup. */
  function linkify(escaped) {
    return String(escaped)
      .replace(/(https?:\/\/[^\s<]+)/g, '<a href="$1" target="_blank" rel="noopener">$1</a>')
      .replace(/(^|[\s(])(#\/[a-z][a-z0-9\/-]*)/gi, '$1<a href="$2">$2</a>');
  }
  /* ================================================================
     v4.0 PATCH A — session conversation memory + Claude API fallback.

     The rule engine stays the first line (free, instant, offline). Only
     a MISS escalates — and only when the operator has configured a key
     (SHG_BOOT.ai, set server-side; the key itself never reaches the
     browser — api/ai-proxy.php owns it and the system prompt). If the
     proxy fails or we're offline, the old behavior is untouched: the
     static fallback + WhatsApp handoff. History is capped at 10 turns.
  ================================================================ */
  const SHG_CHAT_HISTORY = [];   // {role:'user'|'assistant', content:string}
  function remember(role, content) {
    SHG_CHAT_HISTORY.push({ role: role, content: String(content).replace(/<[^>]*>/g, ' ').slice(0, 2000) });
    while (SHG_CHAT_HISTORY.length > 20) SHG_CHAT_HISTORY.shift();
  }
  const aiOn = () => !!(window.SHG_BOOT && window.SHG_BOOT.ai) && navigator.onLine;

  /* ================================================================
     24 Sep 2026 — SHG SAHAYAK WITH HANDS (api/ai-chat.php).

     Owner ask: "website ko AI advance — sabai kura ko answer, image,
     report, graph, real-time data; Agent / Admin / Customer; Nepali,
     Hindi, English". The WhatsApp assistant already had tools; this
     points the widget at the same agent. WHO is asking comes from the
     signed-in session on the server (never from this script), so the
     office gets reports and graphs, an agent their own book, a passenger
     their own tickets, and a guest the public answers + a fare quote.

     Order of answering, per message:
       1. the agent (when SHG_BOOT.aiAgent and online)
       2. the offline rule engine (instant, free)      — on any failure
       3. the plain relay api/ai-proxy.php (old path) — only for a MISS
       4. the static line + WhatsApp handoff
     Nothing below removes a path that existed before.
  ================================================================ */
  const agentOn = () => !!(window.SHG_BOOT && window.SHG_BOOT.aiAgent) && navigator.onLine;
  /* office = superadmin/manager (reports for the whole company); staff =
     counter agent (their own book); else customer. Mirrors AiTools::whoIsWeb. */
  function roleOf() {
    const st = window.SHG_BOOT && window.SHG_BOOT.staff;
    if (st && st.role) return (st.role === 'agent' || st.role === 'counter') ? 'staff' : ((st.role === 'superadmin' || st.role === 'manager') ? 'office' : 'customer');
    return 'customer';
  }
  function whoName() {
    const st = window.SHG_BOOT && window.SHG_BOOT.staff;
    if (st && st.name) return String(st.name).split(' ')[0];
    const u = window.SHG_BOOT && window.SHG_BOOT.user;
    return (u && u.name) ? String(u.name).split(' ')[0] : '';
  }

  /* Chart.js, on demand and only once — the same lazy pattern as loadQRCode(). */
  function loadChartJs() {
    if (window._chartJsPromise) return window._chartJsPromise;
    window._chartJsPromise = new Promise(function (resolve) {
      if (typeof Chart !== 'undefined') { resolve(true); return; }
      const srcs = [
        'https://cdn.jsdelivr.net/npm/chart.js@4.4.1/dist/chart.umd.min.js',
        'https://cdnjs.cloudflare.com/ajax/libs/Chart.js/4.4.1/chart.umd.min.js'
      ];
      let i = 0;
      (function next() {
        if (i >= srcs.length) { resolve(false); return; }
        const sc = document.createElement('script');
        sc.src = srcs[i++];
        sc.onload = function () { resolve(typeof Chart !== 'undefined'); };
        sc.onerror = next;
        document.head.appendChild(sc);
      })();
    });
    return window._chartJsPromise;
  }

  /* The agent may write light markdown (**bold**, "- " bullets). Everything
     is escaped FIRST; only these shapes are turned back into markup, so
     nothing the model writes can inject HTML. */
  function mdLite(text) {
    const lines = String(text || '').split('\n');
    let html = '', inList = false;
    lines.forEach(function (ln) {
      let e = linkify(esc(ln)).replace(/\*\*(.+?)\*\*/g, '<b>$1</b>');
      const m = e.match(/^\s*(?:[-*•]|\d+[.)])\s+(.*)$/);
      if (m) {
        if (!inList) { html += '<ul class="ai-ul">'; inList = true; }
        html += '<li>' + m[1] + '</li>';
      } else {
        if (inList) { html += '</ul>'; inList = false; }
        html += (html && !/<\/ul>$/.test(html) ? '<br>' : '') + e;
      }
    });
    if (inList) html += '</ul>';
    return html.replace(/^(<br>)+/, '');
  }

  /* Brand colours for the charts (the logo palette in views.css). */
  const CHART_COLORS = ['#0054A8', '#F07800', '#138808', '#DC143C', '#5B4FA8', '#FFB703'];
  function fmtVal(v, f) {
    if (f === 'money') return '₹' + Number(v).toLocaleString('en-IN', { maximumFractionDigits: 0 });
    if (f === 'percent') return Math.round(Number(v)) + '%';
    return Number(v).toLocaleString('en-IN');
  }
  /* One chart block → a bubble with a live canvas and a ⬇ PNG button.
     The bubble is remembered as text only (a canvas cannot be replayed). */
  function addChart(spec) {
    if (!spec || !Array.isArray(spec.labels) || !Array.isArray(spec.series) || !spec.series.length) return;
    const d = document.createElement('div');
    d.className = 'ai-msg bot ai-chart';
    const title = esc(spec.title || 'Chart');
    d.innerHTML = '<div class="ai-chart-head"><b>📊 ' + title + '</b><button type="button" class="ai-chart-dl" title="Download PNG">⬇ PNG</button></div>'
      + '<div class="ai-chart-box"><canvas></canvas></div>';
    msgs.appendChild(d);
    msgs.scrollTop = msgs.scrollHeight;
    persistChat('bot', '📊 ' + title);
    loadChartJs().then(function (ok) {
      if (!ok) {
        /* No chart library (offline, CDN blocked): the numbers still arrive,
           as a small table, so the answer is never an empty box. */
        const box = d.querySelector('.ai-chart-box');
        box.classList.add('ai-chart-txt');
        const rows = spec.labels.slice(0, 31).map(function (lb, i) {
          return '<tr><td>' + esc(lb) + '</td>' + spec.series.map(function (sr) {
            return '<td class="n">' + fmtVal((sr.data || [])[i] || 0, sr.format || spec.format || 'count') + '</td>';
          }).join('') + '</tr>';
        }).join('');
        box.innerHTML = '<table class="ai-tbl"><thead><tr><th></th>' + spec.series.map(function (sr) { return '<th>' + esc(sr.name || '') + '</th>'; }).join('') + '</tr></thead><tbody>' + rows + '</tbody></table>'
          + '<small>' + L('Chart library did not load — figures shown instead.', 'चार्ट लोड नहीं हुआ — आँकड़े दिखाए गए।', 'चार्ट लोड भएन — अङ्क देखाइयो।', 'ચાર્ટ લોડ ન થયો — આંકડા બતાવ્યા.') + '</small>';
        d.querySelector('.ai-chart-dl').style.display = 'none';
        return;
      }
      const dark = document.documentElement.getAttribute('data-theme') === 'dark';
      const ink = dark ? '#c7d2e5' : '#4a5568';
      const isDough = spec.type === 'doughnut';
      const datasets = spec.series.map(function (sr, i) {
        const c = CHART_COLORS[i % CHART_COLORS.length];
        const line = spec.type === 'line' || sr.axis === 'y2';
        return {
          label: sr.name || ('Series ' + (i + 1)), data: (sr.data || []).map(Number),
          type: isDough ? undefined : (line ? 'line' : 'bar'),
          backgroundColor: isDough ? CHART_COLORS : (line ? c : c + 'CC'),
          borderColor: isDough ? '#fff' : c, borderWidth: isDough ? 2 : (line ? 3 : 0),
          borderRadius: line ? 0 : 5, maxBarThickness: 28, tension: .3, pointRadius: 3,
          yAxisID: sr.axis === 'y2' ? 'y2' : 'y', order: line ? 0 : 1, _fmt: sr.format || spec.format || 'count'
        };
      });
      const hasY2 = datasets.some(function (x) { return x.yAxisID === 'y2'; });
      const scales = isDough ? {} : {
        x: { grid: { display: false }, ticks: { color: ink, maxRotation: 0, autoSkip: true, maxTicksLimit: 8 } },
        y: { beginAtZero: true, max: spec.max || undefined, ticks: { color: ink, callback: function (v) { return fmtVal(v, datasets[0]._fmt); } }, grid: { color: dark ? '#22314A' : '#E2E9F4' } }
      };
      if (hasY2) scales.y2 = { position: 'right', beginAtZero: true, ticks: { color: ink, precision: 0 }, grid: { drawOnChartArea: false } };
      const ch = new Chart(d.querySelector('canvas'), {
        type: isDough ? 'doughnut' : 'bar',
        data: { labels: spec.labels, datasets: datasets },
        options: {
          responsive: true, maintainAspectRatio: false, animation: { duration: 400 },
          plugins: {
            legend: { display: datasets.length > 1 || isDough, position: 'bottom', labels: { color: ink, boxWidth: 12, padding: 10 } },
            tooltip: { callbacks: { label: function (c) { const ds = c.dataset; return ' ' + ds.label + ': ' + fmtVal(isDough ? c.parsed : (c.parsed.y), ds._fmt); } } }
          },
          scales: scales, cutout: isDough ? '58%' : undefined
        }
      });
      d.querySelector('.ai-chart-dl').onclick = function () {
        try {
          const a = document.createElement('a');
          a.download = 'SHG-' + String(spec.title || 'chart').replace(/[^\w\u0900-\u097F]+/g, '-').slice(0, 60) + '.png';
          a.href = ch.toBase64Image('image/png', 1);
          a.click();
        } catch (e) {}
      };
    });
  }
  /* A picture the tools returned (a ticket, a chart for WhatsApp). */
  function addMedia(url) {
    if (!url || !/^https?:\/\//i.test(url)) return;
    addMsg('<a class="ai-media" href="' + esc(url) + '" target="_blank" rel="noopener"><img src="' + esc(url) + '" alt="" loading="lazy"></a>', 'bot');
  }
  /* Buttons under the reply: only what the server derived from what the
     tools actually did. In-app routes (#/…) stay in the app; the panel
     closes so the screen is visible. */
  function addActions(acts) {
    if (!Array.isArray(acts) || !acts.length) return;
    const html = acts.slice(0, 4).map(function (a) {
      const href = String(a.href || ''), label = esc(a.label || href);
      if (!/^(#\/|https?:\/\/|\/admin\/|tel:)/i.test(href)) return '';
      const ext = /^https?:\/\//i.test(href) || /^\/admin\//.test(href);
      return '<a class="ai-act" href="' + esc(href) + '"' + (ext ? ' target="_blank" rel="noopener"' : '') + '>' + label + '</a>';
    }).join('');
    if (html) addMsg('<div class="ai-actions">' + html + '</div>', 'bot');
  }
  /* One turn with the agent. Resolves true when it answered, false when the
     caller should fall back. Never throws. */
  function askAgent(q) {
    return shgApi.post('/ai-chat.php', { message: q, lang: lang() })
      .then(function (d) {
        const text = d && d.text ? String(d.text) : '';
        if (!text) return false;
        addMsg(mdLite(text), 'bot');
        remember('assistant', text);
        (d.charts || []).forEach(addChart);
        addMedia(d.media);
        addActions(d.actions);
        speakBot(text);
        return true;
      })
      .catch(function () { return false; });
  }

  function typingDots() {
    const t = document.createElement('div');
    t.className = 'ai-typing';
    t.innerHTML = '<span></span><span></span><span></span>';
    msgs.appendChild(t); msgs.scrollTop = msgs.scrollHeight;
    return t;
  }

  /* Speak bot replies aloud (A6) — off by default, toggled from the header. */
  function speakBot(html) {
    try {
      if (localStorage.getItem('shg:botVoice') !== 'on' || !window.speechSynthesis) return;
      const plain = String(html).replace(/<[^>]*>/g, ' ').replace(/\s+/g, ' ').trim().slice(0, 300);
      if (!plain) return;
      const u = new SpeechSynthesisUtterance(plain);
      u.lang = ({ en: 'en-IN', hi: 'hi-IN', ne: 'ne-NP', gu: 'gu-IN' })[lang()] || 'en-IN';
      if (window.SHGVoicePick && /^(en|hi|ne|gu)$/.test(lang())) window.SHGVoicePick.tune(u, lang());   /* voice1: female voice (voice-pick.js) */
      speechSynthesis.cancel(); speechSynthesis.speak(u);
    } catch (e) {}
  }

  function botReply(q) {
    remember('user', q);
    const typing = typingDots();
    if (agentOn()) {
      askAgent(q).then(function (answered) {
        typing.remove();
        if (answered) { try { SFX.pop(); } catch (e) {} return; }
        // The agent is busy or off: the rule engine answers exactly as before.
        const r = answerIntent(q);
        addMsg(r.a, 'bot');
        if (!r.matched) addMsg(waForwardHtml(q), 'bot');
        else remember('assistant', r.a);
        try { SFX.pop(); } catch (e) {}
      });
      return;
    }
    setTimeout(function () {
      const r = answerIntent(q);
      if (r.matched) {
        typing.remove();
        addMsg(r.a, 'bot');
        remember('assistant', r.a);
        speakBot(r.a);
        try { SFX.pop(); } catch (e) {}
        return;
      }
      /* Rule engine missed. Escalate to Claude when configured + online;
         the dots stay up while the API thinks. */
      if (!aiOn()) {
        typing.remove();
        addMsg(r.a, 'bot');
        addMsg(waForwardHtml(q), 'bot');
        try { SFX.pop(); } catch (e) {}
        return;
      }
      shgApi.post('/ai-proxy.php', { messages: SHG_CHAT_HISTORY.slice() })
        .then(function (d) {
          typing.remove();
          const text = (d && d.text) ? linkify(esc(d.text)).replace(/\n/g, '<br>') : '';
          if (!text) throw new Error('empty');
          addMsg(text, 'bot');
          remember('assistant', d.text);
          speakBot(d.text);
        })
        .catch(function () {
          // Same landing as before AI existed: static answer + WhatsApp.
          typing.remove();
          addMsg(r.a, 'bot');
          addMsg(waForwardHtml(q), 'bot');
        })
        .then(function () { try { SFX.pop(); } catch (e) {} });
    }, 420);
  }
  /* Booking-ID lookup (13 Sep 2026): a PNR this phone does not hold is
     fetched from /api/track.php. Without the booking mobile the server only
     confirms the status (a PNR is printed on every ticket, so it is no
     secret); the bot then asks for the mobile and shows the full card, the
     same two-step bar the My Bookings track box uses. */
  const PnrAsk = { pending: null };
  function pnrIn(text) {
    const m = String(text || '').toUpperCase().match(/\bSHG[-\s]?[A-Z0-9][A-Z0-9-]{3,}/);
    return m ? m[0].replace(/\s+/g, '-').replace(/-+/g, '-') : '';
  }
  function statusWord(st) {
    const map = {
      confirmed: L('✅ Confirmed', '✅ कन्फर्म', '✅ पुष्टि भयो', '✅ કન્ફર્મ'),
      pending: L('⏳ Payment being checked', '⏳ भुगतान जाँच बाकी', '⏳ भुक्तानी जाँच बाँकी', '⏳ ચુકવણી તપાસ બાકી'),
      cancelled: L('❌ Cancelled', '❌ रद्द', '❌ रद्द', '❌ રદ'),
      expired: L('⏱ Expired', '⏱ समाप्त', '⏱ म्याद सकियो', '⏱ સમાપ્ત'),
      completed: L('🏁 Completed', '🏁 पूरी हुई', '🏁 सम्पन्न', '🏁 પૂર્ણ'),
      rejected: L('⚠️ Payment not verified', '⚠️ भुगतान सत्यापित नहीं', '⚠️ भुक्तानी प्रमाणित भएन', '⚠️ ચુકવણી ચકાસાઈ નહીં')
    };
    return map[st] || esc(st || '');
  }
  function lookupPnr(pnr, phone) {
    const typing = typingDots();
    return shgApi.post('/track.php', phone ? { pnr: pnr, phone: phone } : { pnr: pnr })
      .then(function (d) {
        typing.remove();
        if (!d || d.partial) {
          const live = (d && d.live_status && d.live_status.label) ? ' · ' + esc(d.live_status.label) : '';
          const head = '🎫 <b>' + esc(pnr) + '</b> — ' + (d ? statusWord(d.status) : '') + live + '<br>';
          if (!phone) {
            PnrAsk.pending = { pnr: pnr };
            addMsg(head + L('Send the mobile number used at booking and I will show the full ticket.',
                            'बुकिंग वाला मोबाइल नंबर भेजें, पूरा टिकट दिखा दूँगा।',
                            'बुकिङ गर्दा दिएको मोबाइल नम्बर पठाउनुहोस्, पूरा टिकट देखाउँछु।',
                            'બુકિંગ વખતનો મોબાઇલ નંબર મોકલો, આખી ટિકિટ બતાવીશ.'), 'bot');
          } else {
            addMsg(head + L('That mobile number does not match this booking. Check the number, or ask the office:',
                            'यह मोबाइल नंबर इस बुकिंग से मेल नहीं खाता। नंबर जाँचें या ऑफिस से पूछें:',
                            'यो मोबाइल नम्बर यो बुकिङसँग मिलेन। नम्बर जाँच्नुहोस् वा अफिसलाई सोध्नुहोस्:',
                            'આ મોબાઇલ નંબર આ બુકિંગ સાથે મેળ ખાતો નથી:') + '<br>' + waForwardHtml('Ticket ' + pnr), 'bot');
          }
          return;
        }
        const owner = phone || ((typeof USER !== 'undefined' && USER && USER.phone) || '');
        const b = bookingFromServer(d, owner);
        const at = DB.bookings.findIndex(function (x) { return x && x.id === b.id; });
        if (at >= 0) DB.bookings[at] = Object.assign({}, DB.bookings[at], b); else DB.bookings.unshift(b);
        try { persist('bookings'); } catch (e) {}
        const html = bookingCard(b);
        addMsg(html, 'bot');
        remember('assistant', html);
      })
      .catch(function (e) {
        typing.remove();
        const nf = e && e.status === 404;
        addMsg(nf
          ? L('No booking found with ' + esc(pnr) + '. Check the ID on your ticket or WhatsApp message.',
              esc(pnr) + ' से कोई बुकिंग नहीं मिली। टिकट या WhatsApp संदेश पर ID जाँचें।',
              esc(pnr) + ' को बुकिङ भेटिएन। टिकट वा WhatsApp सन्देशमा ID जाँच्नुहोस्।',
              esc(pnr) + ' બુકિંગ મળ્યું નહીં.')
          : L('Could not check right now — please try again in a moment.', 'अभी जाँच नहीं हो सकी — थोड़ी देर में फिर कोशिश करें।', 'अहिले जाँच्न सकिएन — केही बेरमा फेरि प्रयास गर्नुहोस्।', 'હમણાં તપાસી શકાયું નહીં.'), 'bot');
      });
  }
  function send(text) {
    const q = String(text == null ? input.value : text).trim();
    if (!q) return;
    { const dl = detectLang(q); if (dl) msgLang = dl; }
    addMsg(q, 'user');
    input.value = '';
    /* A complaint mid-flight owns the next message(s): first the phone if we
       don't know one, then the description. Everything else falls through to
       the normal intent engine. */
    if (Complaint.pending && Complaint.consume(q)) return;
    /* cb1 (12 Dec 2026): the SHG सहायक number menu (api/chatbot.php). "menu" / "0" opens it; while it is
       open every message goes to it first, and a message it does not know ("miss") comes back here. */
    if (CB.isStart(q)) { CB.start(); return; }
    if (CB.active) { CB.send(q, true); return; }
    if (PnrAsk.pending) {
      const d10 = digits(q);
      const held = PnrAsk.pending.pnr;
      PnrAsk.pending = null;               // one follow-up only; anything else is a new question
      if (d10.length >= 10) { remember('user', 'mobile for ' + held); return lookupPnr(held, d10); }
    }
    {
      const pnr = pnrIn(q);
      if (pnr && navigator.onLine && !agentOn() && !(DB.bookings || []).some(function (x) { return String(x.id).toUpperCase() === pnr; })) {
        remember('user', q);
        return lookupPnr(pnr, (typeof USER !== 'undefined' && USER && USER.phone) || '');
      }
    }
    if (has(q.toLowerCase(), ['where am i', 'mero location', 'मैं कहाँ हूँ', 'म कहाँ छु', 'हुं क्यां छुं', 'હું ક્યાં છું', 'najik ko boarding', 'nearest boarding'])) {
      return locateMe();
    }
    botReply(q);
  }

  /* ================================================================
     cb1 (12 Dec 2026) — SHG सहायक NUMBER MENU (owner blueprint: tap a
     number, no typing; 0 = back). The server (includes/chatmenu.php)
     keeps where this chat is and reads every answer live — fares,
     timetable, free berths, PNR status, agents, FAQ, staff हिसाब. The
     last booking step fills the SmartBook card ([data-sb-fill]) so the
     seat, price and payment are the checkout's own. Offline or switched
     off (503) = the old assistant, untouched.
  ================================================================ */
  var CB = {
    active: false, busy: false, off: false,
    START: ['menu', 'मेनु', 'मेनू', 'મેનુ', '0', '०', 'sahayak', 'सहायक', 'main menu', 'full menu', 'पूरा मेनु'],
    sid: function () {
      var k = 'shg:cbSid', v = '';
      try { v = localStorage.getItem(k) || ''; } catch (e) {}
      if (!/^[A-Za-z0-9_-]{16,64}$/.test(v)) {
        var a = new Uint8Array(16);
        try { crypto.getRandomValues(a); } catch (e) { for (var i = 0; i < 16; i++) a[i] = Math.floor(Math.random() * 256); }
        v = Array.prototype.map.call(a, function (x) { return ('0' + x.toString(16)).slice(-2); }).join('');
        try { localStorage.setItem(k, v); } catch (e) {}
      }
      return v;
    },
    isStart: function (q) {
      if (this.off) return false;
      var t = String(q || '').trim().toLowerCase();
      if (this.active && (t === '0' || t === '०')) return false;     // inside the menu 0 = back
      return this.START.indexOf(t) >= 0;
    },
    start: function () { this.active = true; this.call('__open', false, true); },
    send: function (q, echoed) {
      if (!echoed) addMsg(q, 'user');
      this.call(q, true, false);
    },
    call: function (input, fromUser, opening) {
      var self = this;
      if (self.busy || !navigator.onLine) {
        if (!navigator.onLine && fromUser) { self.active = false; botReply(input); }
        return;
      }
      self.busy = true;
      var typing = typingDots();
      shgApi.post('/chatbot.php', { sid: self.sid(), input: opening ? (input === '__open' ? '' : input) : input, lang: lang() })
        .then(function (d) {
          typing.remove(); self.busy = false;
          if (d && d.miss) { self.active = false; self.oldGrids(); if (fromUser) botReply(input); return; }
          self.active = true;
          self.oldGrids();
          (d && d.msgs || []).forEach(function (m) { self.render(m); });
          /* cb2: a soft sound for each menu reply (a louder chime + 🚌 bounce if the chat is closed) */
          if (d && d.msgs && d.msgs.length) {
            try { if (panel.classList.contains('open')) SFX.pop(); else { SFX.notify(); CBFab.bounce(); } } catch (e) {}
          }
          if (d && d.act && d.act.type === 'fill' && d.act.text) self.fill(d.act.text);
        })
        .catch(function (er) {
          typing.remove(); self.busy = false;
          if (er && er.status === 503) self.off = true;
          self.active = false;
          if (fromUser) botReply(input);
          else if (opening && !self.off) addMsg(greetLine(), 'bot');
        });
    },
    /* a text bubble + the number buttons + tap-to-call + links */
    render: function (m) {
      var h = '<div class="cb-msg">' + this.textHtml(m.text || '') + '</div>';
      if (m.calls && m.calls.length) {
        h += '<div class="cb-calls">' + m.calls.map(function (c) {
          return '<a class="cb-call" data-keep="1" href="tel:' + esc(c.tel) + '">' + esc(c.label) + '<small>' + esc(c.show || c.tel) + '</small></a>';
        }).join('') + '</div>';
      }
      if (m.links && m.links.length) {
        h += '<div class="cb-links">' + m.links.map(function (l) {
          if (l.fill) return '<a class="cb-link cb-fill" href="#/" data-sb-fill="' + esc(l.fill) + '">' + esc(l.label) + '</a>';
          return '<a class="cb-link" href="' + esc(l.url) + '" target="_blank" rel="noopener">' + esc(l.label) + '</a>';
        }).join('') + '</div>';
      }
      if (m.buttons && m.buttons.length) {
        var nb = m.buttons.filter(function (b) { return b.n !== '0'; });
        var zero = m.buttons.filter(function (b) { return b.n === '0'; });
        h += '<div class="cb-grid' + (nb.length > 6 ? ' cb-one' : '') + '">' + nb.map(function (b) {
          return '<button type="button" class="cb-btn" data-cb="' + esc(b.n) + '"><b>' + esc(b.n) + '</b><span>' + esc(b.label) + '</span></button>';
        }).join('') + '</div>';
        if (zero.length || m.home) {
          h += '<div class="cb-nav">' + zero.map(function (b) {
            return '<button type="button" class="cb-btn cb-back" data-cb="0"><b>0</b><span>' + esc(b.label) + '</span></button>';
          }).join('') + (m.home ? '<button type="button" class="cb-btn cb-back" data-cb="menu"><b>🏠</b><span>' + esc(m.home) + '</span></button>' : '') + '</div>';
        }
      }
      if (m.input === 'text' || m.input === 'tel') {
        h += '<div class="cb-hint">⌨️ ' + L('Type it below and press ➤', 'नीचे लिखकर ➤ दबाइए', 'तल लेखेर ➤ थिच्नुहोस्', 'નીચે લખી ➤ દબાવો') + '</div>';
        setTimeout(function () { try { input.setAttribute('inputmode', m.input === 'tel' ? 'tel' : 'text'); input.focus(); } catch (e) {} }, 60);
      } else {
        try { input.removeAttribute('inputmode'); } catch (e) {}
      }
      addMsg(h, 'bot');
      remember('assistant', m.text || '');
    },
    /* escaped text; links and phone numbers become tappable */
    textHtml: function (t) {
      var x = esc(String(t));
      x = x.replace(/(https?:\/\/[^\s<]+)/g, '<a href="$1" target="_blank" rel="noopener">$1</a>');
      x = x.replace(/(^|[\s(:])(\+?(?:91|977)[\s-]?\d{5}[\s-]?\d{5}|\+?(?:91|977)[\s-]?\d{10}|\b[6-9]\d{9}\b)/g, function (all, pre, num) {
        var d = num.replace(/\D/g, '');
        var tel = num.charAt(0) === '+' ? '+' + d : (d.length === 10 ? (/^9[78]/.test(d) ? '+977' : '+91') + d : '+' + d);
        return pre + '<a data-keep="1" href="tel:' + tel + '">' + num + '</a>';
      });
      return x.replace(/\n/g, '<br>');
    },
    oldGrids: function () {
      msgs.querySelectorAll('.cb-grid,.cb-nav').forEach(function (g) { g.classList.add('cb-old'); });
    },
    fill: function (text) {
      var a = document.createElement('a');
      a.href = '#/'; a.setAttribute('data-sb-fill', text); a.style.display = 'none';
      document.body.appendChild(a);
      setTimeout(function () { a.click(); a.remove(); }, 450);
    }
  };
  msgs.addEventListener('click', function (e) {
    var b = e.target.closest('[data-cb]');
    if (!b) return;
    e.stopPropagation();
    if (b.closest('.cb-old') || CB.busy) return;
    var n = b.getAttribute('data-cb');
    var label = (b.querySelector('span') || b).textContent;
    addMsg(n === 'menu' ? '🏠' : n + ' — ' + label, 'user');
    if (n === 'menu') { CB.active = true; CB.call('menu', false, false); return; }
    CB.active = true;
    CB.call(n, false, false);
  });
  window.shgChatMenu = function () { if (!panel.classList.contains('open')) fab.click(); CB.start(); };

  /* cb2 (13 Dec 2026, owner blueprint item 1): the round 🚌 "सहायक" button (#cbFab) — opens the
     chat straight on the number menu. Customers only (a staff login keeps its own chat), public
     switch chatmenu_fab_on. It rides just above the "⚡ S Hari AI" pill wherever the page puts that
     pill (SOS, bottom bar and booking card all move it) and hides whenever the pill hides or the
     chat is open, so it never covers a booking screen. */
  var CBFab = (function () {
    var b = document.getElementById('cbFab'), queued = false;
    function allowed() {
      if (!b || CB.off) return false;
      var s = (window.SHG_BOOT && window.SHG_BOOT.settings) || {}, v = s.chatmenu_fab_on;
      if (!(v === true || v === 1 || v === '1')) return false;
      return !(agentOn() && roleOf() !== 'customer');
    }
    function sync() {
      queued = false;
      var show = allowed() && !panel.classList.contains('open');
      if (show) {
        var r = fab.getBoundingClientRect(), cs = getComputedStyle(fab);
        show = r.width > 0 && r.height > 0 && cs.display !== 'none' && cs.visibility !== 'hidden' && parseFloat(cs.opacity || '1') > 0.2;
        if (show) {
          var w = b.offsetWidth || 56;
          b.style.setProperty('right', Math.max(8, Math.round((document.documentElement.clientWidth || window.innerWidth) - r.right + (r.width > w + 8 ? 0 : (r.width - w) / 2))) + 'px', 'important');
          b.style.setProperty('bottom', Math.round((document.documentElement.clientHeight || window.innerHeight) - r.top + 12) + 'px', 'important');
        }
      }
      if (b.hidden === show) b.hidden = !show;
    }
    function later() { if (b && !queued) { queued = true; requestAnimationFrame(sync); } }
    if (b) {
      b.addEventListener('click', function () {
        b.classList.remove('cb-unread', 'cb-bounce');
        window.shgChatMenu();
        later();
      });
      window.addEventListener('resize', later, { passive: true });
      window.addEventListener('scroll', later, { passive: true });
      window.addEventListener('hashchange', later);
      try {
        var mo = new MutationObserver(later);
        mo.observe(document.documentElement, { attributes: true, attributeFilter: ['class', 'data-off'] });
        mo.observe(document.body, { attributes: true, attributeFilter: ['class', 'style'] });
        mo.observe(panel, { attributes: true, attributeFilter: ['class'] });
        mo.observe(fab, { attributes: true, attributeFilter: ['class', 'style', 'hidden'] });
      } catch (e) {}
      setInterval(later, 1500);
      later();
    }
    return {
      sync: later,
      bounce: function () {
        if (!b || b.hidden) return;
        b.classList.remove('cb-bounce'); void b.offsetWidth; b.classList.add('cb-bounce', 'cb-unread');
      }
    };
  })();

  /* ================================================================
     DAILY TIMETABLE (#ttBox) — rendered from /api/timetable.php.

     One board a passenger can read for the whole run. The server marks
     each pickup `open` using the SAME cut-off booking enforces, so a
     stop shown as already-served here is exactly a stop checkout will
     refuse. Departed stops are struck through rather than removed.
  ================================================================= */
  (function wireTimetable() {
    const box = document.getElementById('ttBox');
    if (!box) return;

    const esc2 = (s) => esc(s == null ? '' : s);

    const stopRow = (s, isBoard) => {
      const gone = isBoard && s.open === false;
      const tags = (s.isBorder ? ' <span class="tt-tag">🛂 border</span>' : '')
                 + (s.isMeal   ? ' <span class="tt-tag">🍽️ meal halt</span>' : '');
      return '<li class="tt-stop' + (gone ? ' tt-gone' : '') + '">'
        + '<span class="tt-time">' + esc2(s.time || '—') + '</span>'
        + '<span class="tt-name">' + esc2(s.name) + tags
        + (gone ? ' <span class="tt-gone-tag">बस गइसक्यो · already departed</span>' : '')
        + '</span></li>';
    };

    /* 9 Oct 2026: the run in travel order from r.line — pickups with their
       road km, the usual halts (≈, with how long the bus stands) and the
       border — plus one facts line (km · stops · halts · ≈ journey time).
       The old two lists stay as the fallback for an older API answer. */
    const HK = { breakfast: ['🍳', 'नास्ता · breakfast'], lunch: ['🍛', 'खाना · lunch'], dinner: ['🍽️', 'बेलुकीको खाना · dinner'], meal: ['🍽️', 'खाना · meal'],
                 tea: ['☕', 'चिया · tea'], fuel: ['⛽', 'इन्धन · fuel'], rest: ['🛏️', 'विश्राम · rest'], border: ['🛂', 'सीमा · border'] };
    const kmT = (v) => Math.round(+v).toLocaleString('en-IN') + ' km';
    const lineRow = (it) => {
      if (it.kind === 'halt') {
        const k = HK[it.halt] || HK.rest;
        return '<li class="tt-stop tt-halt" style="opacity:.92">'
          + '<span class="tt-time">' + (it.time ? (it.approx ? '≈' : '') + esc2(it.time) + (it.dayPlus > 0 ? '<sup>+' + (it.dayPlus | 0) + '</sup>' : '') : '—') + '</span>'
          + '<span class="tt-name">' + k[0] + ' ' + esc2(it.name) + ' <span class="tt-tag">' + esc2(k[1]) + (it.haltMin ? ' · ' + (it.haltMin | 0) + ' min' : '') + '</span>'
          + '</span></li>';
      }
      const gone = it.role === 'board' && it.open === false;
      return '<li class="tt-stop' + (gone ? ' tt-gone' : '') + '">'
        + '<span class="tt-time">' + esc2(it.time || '—') + '</span>'
        + '<span class="tt-name">' + esc2(it.name) + (it.border ? ' 🇮🇳 <span class="tt-tag">🛂 भारत–नेपाल सीमा · border</span>' : '')
        + (gone ? ' <span class="tt-gone-tag">बस गइसक्यो · already departed</span>' : '')
        + '</span></li>';
    };
    const facts = (r) => {
      const bits = [];
      bits.push('≈ ' + kmT(+r.displayKm || factRouteKm()));   // D9: one corridor distance
      if (r.stopCount != null) bits.push(r.stopCount + ' स्टप · stops');
      if (r.haltCount) bits.push(r.haltCount + ' बिसौनी · halts');
      if (r.durationMin > 0) { const h = Math.round(r.durationMin / 30) / 2; bits.push('≈ ' + Math.floor(h) + (h % 1 ? '½' : '') + ' घण्टा · h'); }
      return bits.length ? '<div class="tt-sub" style="text-transform:none">📏 ' + esc2(bits.join(' · ')) + '</div>' : '';
    };

    const card = (r) => {
      const useLine = Array.isArray(r.line) && r.line.length;
      const board = useLine ? r.line.map(lineRow).join('') : (r.boarding || []).map(s => stopRow(s, true)).join('');
      const drop  = useLine ? '' : (r.drop || []).map(s => stopRow(s, false)).join('');
      const halfNote = useLine && r.line.some(it => it.kind === 'halt' && it.approx)
        ? '<p class="muted" style="font-size:12px;margin:6px 0 0">≈ अनुमानित — खाना/चियाको ठाउँ चालक दलले छान्छ · approximate, the crew picks the exact dhaba. समय तालिका अनुसार · as per timetable.</p>' : '';
      return '<div class="tt-card' + (r.sellable ? '' : ' tt-done') + '">'
        + '<div class="tt-head">'
        +   '<b>' + esc2(r.from) + ' → ' + esc2(r.to) + '</b>'
        +   '<span class="tt-dep">🕒 ' + esc2(r.depTime) + '</span>'
        +   (r.sellable
              ? '<span class="tt-live">आज बुक हुन्छ · booking open</span>'
              : '<span class="tt-off">आजको बस गइसक्यो · today’s bus has gone</span>')
        + '</div>'
        + facts(r)
        + (board ? '<div class="tt-sub">' + (useLine ? 'पूरा यात्रा · The whole run' : 'बोर्डिङ · Pickup points') + '</div><ul class="tt-list">' + board + '</ul>' : '')
        + (drop  ? '<div class="tt-sub">ओर्लने · Drop points</div><ul class="tt-list">' + drop + '</ul>' : '')
        + halfNote
        + '</div>';
    };

    ((typeof shgTimetableGet === 'function') ? shgTimetableGet('') : shgApi.get('/timetable.php')).then(function (res) {
      const d = (res && res.data) || res || {};
      const routes = (d.routes || []).filter(r => (r.boarding || []).length || (r.drop || []).length);
      if (!routes.length) {
        box.innerHTML = '<p class="muted" style="text-align:center;padding:18px">'
          + 'समय तालिका अहिले उपलब्ध छैन — कृपया हामीलाई फोन गर्नुहोस्. · Timetable unavailable right now — please call us.</p>';
        return;
      }
      box.innerHTML = routes.map(card).join('');
    }).catch(function () {
      box.innerHTML = '<p class="muted" style="text-align:center;padding:18px">'
        + 'समय तालिका लोड भएन — इन्टरनेट जाँच्नुहोस्. · Could not load the timetable — check your connection.</p>';
    });
  })();

  /* ================================================================
     BECOME AN AGENT — the public application form (#agentApplyForm).
     Posts to the same api/enquiry.php the complaint desk uses, with
     source='agent_apply', so it lands in the one admin Enquiries inbox
     staff already watch instead of a second disconnected queue. The
     office then phones the applicant and creates the real account by
     hand — this form never grants a login.
  ================================================================= */
  (function wireAgentApply() {
    const form = document.getElementById('agentApplyForm');
    if (!form) return;

    const msg = document.getElementById('aaMsg');
    const btn = document.getElementById('aaSubmit');

    const say = (text, ok) => {
      if (!msg) return;
      msg.textContent = text;
      msg.style.color = ok ? '#0a6b3b' : '#b3261e';
    };

    form.addEventListener('submit', function (e) {
      e.preventDefault();

      const name  = (document.getElementById('aaName')  || {}).value || '';
      const phone = (document.getElementById('aaPhone') || {}).value || '';
      const area  = (document.getElementById('aaArea')  || {}).value || '';
      const about = (document.getElementById('aaNote')  || {}).value || '';

      if (!name.trim()) { say('कृपया आफ्नो नाम लेख्नुहोस् · Please enter your name.', false); return; }
      // The server validates the number too; this is just a fast local check.
      if (String(phone).replace(/\D/g, '').length < 10) {
        say('१० अङ्कको मोबाइल नम्बर लेख्नुहोस् · Enter a valid 10-digit mobile number.', false);
        return;
      }

      // The enquiries row has no dedicated area/about columns, so both are
      // folded into `note` (255 chars server-side) with a clear prefix the
      // office can read at a glance in the inbox.
      const note = ('AGENT APPLY'
        + (area.trim()  ? ' · ' + area.trim()  : '')
        + (about.trim() ? ' · ' + about.trim() : '')).slice(0, 250);

      if (btn) { btn.disabled = true; btn.textContent = 'पठाउँदै… · Sending…'; }
      say('', true);

      shgApi.post('/enquiry.php', {
        name: name.trim(),
        phone: phone,
        note: note,
        source: 'agent_apply'
      }).then(function () {
        form.reset();
        say('✅ आवेदन प्राप्त भयो — हाम्रो कार्यालयबाट यही नम्बरमा फोन आउनेछ। · Application received, our office will call you.', true);
      }).catch(function (err) {
        say('पठाउन सकिएन — इन्टरनेट जाँच्नुहोस् वा फोन गर्नुहोस्। · Could not send'
          + (err && err.message ? ' (' + err.message + ')' : '') + ' — please check your connection or call us.', false);
      }).finally(function () {
        if (btn) { btn.disabled = false; btn.textContent = 'आवेदन पठाउनुहोस् · Send application'; }
      });
    });
  })();

  /* ================================================================
     COMPLAINT DESK (Blueprint Module 1.2 / 4) — files into the SAME
     admin Enquiries inbox staff already watch, via api/enquiry.php
     with source='complaint'. Offline it queues in this browser and
     auto-sends when the connection returns; the passenger gets their
     reference number either way, because the reference is minted
     locally — exactly what the blueprint asks for.
  ================================================================ */
  const Complaint = {
    pending: null,
    QKEY: 'shg:cq',
    CATS: [
      ['late',    '🚌', ['Late bus', 'बस लेट', 'बस ढिलो', 'બસ મોડી']],
      ['staff',   '😤', ['Staff behaviour', 'स्टाफ व्यवहार', 'स्टाफ व्यवहार', 'સ્ટાફ વર્તન']],
      ['luggage', '🧳', ['Luggage', 'सामान', 'सामान', 'સામાન']],
      ['seat',    '💺', ['Seat issue', 'सीट समस्या', 'सिट समस्या', 'સીટ સમસ્યા']],
      ['refund',  '💸', ['Refund delay', 'रिफंड देरी', 'फिर्ता ढिलाइ', 'રિફંડ વિલંબ']],
      ['border',  '🛃', ['Border issue', 'बॉर्डर समस्या', 'बोर्डर समस्या', 'બોર્ડર સમસ્યા']],
      ['ac',      '🌡️', ['AC not working', 'AC खराब', 'AC बिग्रेको', 'AC ખરાબ']],
      ['other',   '⚡', ['Other', 'अन्य', 'अन्य', 'અન્ય']],
    ],
    catLabel(id) {
      const c = this.CATS.find(x => x[0] === id);
      const i = { en: 0, hi: 1, ne: 2, gu: 3 }[lang()] || 0;
      return c ? c[1] + ' ' + c[2][i] : id;
    },
    menuHtml() {
      return L('What went wrong? Pick one:', 'क्या समस्या हुई? चुनें:', 'के समस्या भयो? छान्नुहोस्:', 'શું સમસ્યા થઈ? પસંદ કરો:')
        + '<div style="display:flex;flex-wrap:wrap;gap:6px;margin-top:8px">'
        + this.CATS.map(c => {
            const i = { en: 0, hi: 1, ne: 2, gu: 3 }[lang()] || 0;
            return '<button type="button" class="ai-chip" data-aicat="' + c[0] + '">' + c[1] + ' ' + c[2][i] + '</button>';
          }).join('')
        + '</div>';
    },
    start(cat) {
      // Phone: the latest booking's, else the signed-in user's, else ask.
      const b = (DB.bookings || [])[0];
      const known = digits((b && b.contact && b.contact.phone) || (window.USER ? USER.phone : '') || '');
      this.pending = { cat: cat, phone: known, pnr: b ? b.id : '' };
      if (!known) {
        this.pending.step = 'phone';
        addMsg(L('Your mobile number? (so we can call you back)', 'आपका मोबाइल नंबर? (ताकि हम संपर्क कर सकें)', 'तपाईंको मोबाइल नम्बर? (सम्पर्कका लागि)', 'તમારો મોબાઇલ નંબર?'), 'bot');
      } else {
        this.pending.step = 'desc';
        addMsg(L('Tell me what happened — one message is enough.', 'क्या हुआ बताएं — एक संदेश काफी है।', 'के भयो भन्नुहोस् — एउटै सन्देश पुग्छ।', 'શું થયું કહો — એક સંદેશ પૂરતો છે.'), 'bot');
      }
    },
    /* Returns true when the message was eaten by the flow. */
    consume(q) {
      const p = this.pending;
      if (p.step === 'phone') {
        const d = digits(q);
        if (d.length < 10) {
          addMsg(L('That does not look like a mobile number — 10 digits please.', '10 अंकों का मोबाइल नंबर लिखें।', '१० अङ्कको मोबाइल नम्बर लेख्नुहोस्।', '10 અંકનો નંબર લખો.'), 'bot');
          return true;
        }
        p.phone = d; p.step = 'desc';
        addMsg(L('Got it. Now tell me what happened.', 'ठीक है। अब बताएं क्या हुआ।', 'भयो। अब के भयो भन्नुहोस्।', 'બરાબર. હવે કહો શું થયું.'), 'bot');
        return true;
      }
      if (p.step === 'desc') {
        this.pending = null;
        this.file(p, q);
        return true;
      }
      return false;
    },
    timeline(cat) {
      if (cat === 'refund') return L('Refunds resolve in ' + factDaysIn('en') + ' working days.', 'रिफंड ' + factDaysIn('hi') + ' कार्यदिवस में।', 'फिर्ता ' + factDaysIn('ne') + ' कार्यदिनमा।', 'રિફંડ ' + factDaysIn('gu') + ' દિવસમાં.');
      if (cat === 'staff')  return L('Senior staff will review within 24 hours.', 'सीनियर स्टाफ 24 घंटे में देखेंगे।', 'सिनियर स्टाफले २४ घण्टामा हेर्नेछन्।', '24 કલાકમાં રિવ્યૂ.');
      return L('You will hear back within 24–48 hours.', '24–48 घंटे में जवाब मिलेगा।', '२४–४८ घण्टामा जवाफ पाउनुहुनेछ।', '24–48 કલાકમાં જવાબ.');
    },
    file(p, desc) {
      const ref = 'SHG-C-' + Date.now().toString(36).toUpperCase();
      const b = (DB.bookings || []).find(x => x.id === p.pnr);
      const item = {
        name: (b && b.passengers && b.passengers[0] && b.passengers[0].name) || 'Sahayak guest',
        phone: p.phone,
        note: ('[' + ref + '] ' + p.cat + (p.pnr ? ' · ' + p.pnr : '') + ' · ' + desc).slice(0, 250),
        source: 'complaint'
      };
      const done = L('Complaint <b>' + ref + '</b> registered — ' + this.catLabel(p.cat) + '.',
        'शिकायत <b>' + ref + '</b> दर्ज — ' + this.catLabel(p.cat) + '।',
        'गुनासो <b>' + ref + '</b> दर्ता — ' + this.catLabel(p.cat) + '।',
        'ફરિયાદ <b>' + ref + '</b> નોંધાઈ.');
      const escal = '<br><small>' + L('Not resolved? Say "still not resolved" and I will hand you straight to the office on WhatsApp.',
        'हल नहीं हुआ? "still not resolved" लिखें — सीधे WhatsApp पर ऑफिस से जोड़ दूँगा।',
        'समाधान भएन? "still not resolved" लेख्नुहोस् — सीधै WhatsApp मा अफिससँग जोडिदिन्छु।',
        'ઉકેલ ન આવ્યો? "still not resolved" લખો.') + '</small>';
      shgApi.post('/enquiry.php', item).then((d) => {
        /* 5 Oct 2026 — the server now opens a Help Desk ticket and returns its
           REAL number (HD-0051); the made-up SHG-C ref is only the offline fallback. */
        const tk = d && d.ticket;
        if (tk && tk.ref) {
          const safeRef = String(tk.ref).replace(/[^A-Z0-9-]/gi, '');
          const link = '/help.php?ref=' + encodeURIComponent(safeRef);
          addMsg('✅ ' + L('Help desk number <b>' + safeRef + '</b>' + (tk.token ? ' · token #' + (+tk.token) : '') + ' — ' + this.catLabel(p.cat) + '.',
            'सहायता नंबर <b>' + safeRef + '</b>' + (tk.token ? ' · टोकन #' + (+tk.token) : '') + ' — ' + this.catLabel(p.cat) + '।',
            'सहायता नम्बर <b>' + safeRef + '</b>' + (tk.token ? ' · टोकन #' + (+tk.token) : '') + ' — ' + this.catLabel(p.cat) + '।',
            'સહાય નંબર <b>' + safeRef + '</b>.')
            + '<br>' + L('Keep this number — check the status any time: ', 'यह नंबर संभालें — स्थिति कभी भी देखें: ', 'यो नम्बर राख्नुहोस् — स्थिति जहिले पनि हेर्नुहोस्: ', 'સ્થિતિ જુઓ: ')
            + '<a href="' + link + '" target="_blank" rel="noopener">' + L('Help Desk', 'सहायता केंद्र', 'सहायता केन्द्र', 'હેલ્પ ડેસ્ક') + '</a>'
            + '<br>⏱️ ' + this.timeline(p.cat) + escal, 'bot');
          return;
        }
        addMsg('✅ ' + done + '<br>⏱️ ' + this.timeline(p.cat) + escal, 'bot');
      }).catch(() => {
        // Offline or server said no — keep it, send it later, same reference.
        try {
          const qd = JSON.parse(localStorage.getItem(this.QKEY) || '[]');
          qd.push(item); localStorage.setItem(this.QKEY, JSON.stringify(qd));
        } catch (e) {}
        addMsg('📵 ' + done + '<br>' + L('You are offline — it is saved on this phone and will send itself when the network returns.',
          'आप ऑफलाइन हैं — फोन में सेव है, नेटवर्क आते ही अपने-आप भेज दी जाएगी।',
          'तपाईं अफलाइन हुनुहुन्छ — फोनमै सुरक्षित छ, नेटवर्क आउनासाथ आफैं पठाइनेछ।',
          'ઑફલાઇન છો — નેટવર્ક આવતાં આપમેળે મોકલાશે.') + escal, 'bot');
      });
    },
    /* 16 Nov 2026 (P2-4e / P2-4g): the SmartBook card's offline call-back request
       (27-smartbook.js, source 'callback') shares this queue, so the flush is safe with
       two callers at once ('online' there and here, the 4 s timer): one flush at a time;
       a sent item is taken out of the CURRENT stored queue (a request saved while a
       flush runs is kept, never overwritten by an old copy); an item the server refuses
       for good (400 / 422) is dropped instead of blocking everything behind it forever;
       each change is announced ('shg:cq') so the offline pill can count what waits. */
    busy: false,
    changed() { try { window.dispatchEvent(new CustomEvent('shg:cq')); } catch (e) {} },
    take(item) {
      try {
        const cur = JSON.parse(localStorage.getItem(this.QKEY) || '[]');
        const s = JSON.stringify(item);
        const i = Array.isArray(cur) ? cur.findIndex(x => JSON.stringify(x) === s) : -1;
        if (i >= 0) { cur.splice(i, 1); localStorage.setItem(this.QKEY, JSON.stringify(cur)); }
      } catch (e) {}
      this.changed();
    },
    again: false,
    flush() {
      if (this.busy) { this.again = true; return; }   // asked again mid-flush (a request saved meanwhile): one more pass after this one
      this.again = false;
      let qd = [];
      try { qd = JSON.parse(localStorage.getItem(this.QKEY) || '[]'); } catch (e) { return; }
      if (!Array.isArray(qd) || !qd.length) return;
      this.busy = true;
      const next = () => {
        if (!qd.length) { this.busy = false; this.changed(); if (this.again) this.flush(); return; }
        const item = qd[0];
        shgApi.post('/enquiry.php', item)
          .then((d) => {
            this.take(item); qd.shift();
            if (item && item.source === 'callback') {   // the passenger's own screen only - no message goes anywhere
              const tk = d && d.ticket && d.ticket.ref ? ' · ' + String(d.ticket.ref).replace(/[^A-Z0-9-]/gi, '') : '';
              try { if (typeof toast === 'function') toast((typeof t === 'function' ? t('cbSent') : 'Call-back request sent — the office will call you. It is not a ticket.') + tk); } catch (e) {}
            }
            next();
          })
          .catch((err) => {
            const st = err && err.status;
            if (st === 400 || st === 422) { this.take(item); qd.shift(); next(); return; }
            this.busy = false; this.changed();   // offline again / server busy: kept, sent next time
          });
      };
      next();
    }
  };
  window.addEventListener('online', function () { Complaint.flush(); });
  setTimeout(function () { Complaint.flush(); }, 4000);   // queued while offline last visit
  window.shgCqFlush = function () { Complaint.flush(); };   // P2-4e: the SmartBook call-back sheet sends at once when online

  /* ================================================================
     "WHERE AM I?" (Blueprint Module 1.1) — GPS → nearest boarding
     point, measured against the stop coordinates already embedded in
     the route catalogue. Asked-for only (a chip / typed question);
     never requested silently on open.
  ================================================================ */
  function boardingPoints() {
    const pts = [];
    (DB.routes || []).forEach(r => {
      (r.boarding || []).forEach(s => {
        const m = String(s).match(/^(.*?)(?:\s*@[^\[]*)?\[([\d.\-]+),([\d.\-]+)\]\s*$/);
        if (m) pts.push({ name: m[1].trim(), lat: +m[2], lng: +m[3], city: r.from });
      });
    });
    return pts;
  }
  function havKm(a, b, c, d) {
    const R = 6371, dLat = (c - a) * Math.PI / 180, dLng = (d - b) * Math.PI / 180;
    const x = Math.sin(dLat / 2) ** 2 + Math.cos(a * Math.PI / 180) * Math.cos(c * Math.PI / 180) * Math.sin(dLng / 2) ** 2;
    return 2 * R * Math.asin(Math.sqrt(x));
  }
  function locateMe() {
    if (!navigator.geolocation) {
      return addMsg(L('This device has no GPS. Type your district (e.g. "Surkhet") and I will guide you.',
        'GPS नहीं है। जिला लिखें (जैसे "Surkhet")।', 'GPS छैन। जिल्ला लेख्नुहोस् (जस्तै "Surkhet")।', 'GPS નથી. જિલ્લો લખો.'), 'bot');
    }
    addMsg('📡 ' + L('Finding you…', 'ढूंढ रहा हूँ…', 'खोज्दैछु…', 'શોધી રહ્યો છું…'), 'bot');
    navigator.geolocation.getCurrentPosition(function (pos) {
      const me = pos.coords;
      let best = null;
      boardingPoints().forEach(p => {
        const km = havKm(me.latitude, me.longitude, p.lat, p.lng);
        if (!best || km < best.km) best = { p: p, km: km };
      });
      if (!best) {
        return addMsg(L('Route data is still loading — try again in a moment.', 'डेटा लोड हो रहा है — फिर कोशिश करें।', 'डाटा लोड हुँदैछ — फेरि प्रयास गर्नुहोस्।', 'ડેટા લોડ થાય છે.'), 'bot');
      }
      const km = Math.round(best.km);
      addMsg('📍 ' + L('Nearest boarding point: <b>' + esc(best.p.name) + '</b> (' + esc(best.p.city) + ' side) — about <b>' + km + ' km</b> from you.',
        'नज़दीकी बोर्डिंग: <b>' + esc(best.p.name) + '</b> — आपसे लगभग <b>' + km + ' km</b>।',
        'नजिकको बोर्डिङ: <b>' + esc(best.p.name) + '</b> — तपाईंबाट लगभग <b>' + km + ' km</b>।',
        'નજીકનું બોર્ડિંગ: <b>' + esc(best.p.name) + '</b> — <b>' + km + ' km</b>.')
        + '<br><a href="#/" data-scroll="search-anchor">' + L('Book your seat →', 'सीट बुक करें →', 'सिट बुक गर्नुहोस् →', 'સીટ બુક કરો →') + '</a>', 'bot');
    }, function () {
      addMsg(L('Could not read GPS (permission denied?). Type your district instead — e.g. "Surkhet".',
        'GPS नहीं मिला (अनुमति नहीं?)। जिला लिखें — जैसे "Surkhet"।',
        'GPS पढ्न सकिएन (अनुमति छैन?)। जिल्ला लेख्नुहोस् — जस्तै "Surkhet"।',
        'GPS ન મળ્યું. જિલ્લો લખો.'), 'bot');
    }, { timeout: 8000, maximumAge: 120000 });
  }
  /* Staff / office chips (24 Sep 2026): what the agent can now answer for
     them — sales, visitors, occupancy, ranking, alerts. Only shown when the
     agent is on; otherwise the passenger chips stay. */
  const CHIPS_STAFF = {
    en: [['📊 My sales today', 'my sales today'], ['🧑‍🤝‍🧑 My passengers', 'my passengers today'], ['💰 Wallet & commission', 'my wallet and commission'], ['🚌 Occupancy 7 days', 'occupancy next 7 days'], ['🎫 Quote a ticket', 'quote 1 seat for tomorrow']],
    hi: [['📊 आज मेरी बिक्री', 'आज मेरी बिक्री'], ['🧑‍🤝‍🧑 मेरे यात्री', 'आज मेरे यात्री'], ['💰 वॉलेट/कमीशन', 'मेरा वॉलेट और कमीशन'], ['🚌 7 दिन का ऑक्युपेंसी', '7 दिन का ऑक्युपेंसी'], ['🎫 टिकट कोट', 'कल 1 सीट का कोट']],
    ne: [['📊 आज मेरो बिक्री', 'आज मेरो बिक्री'], ['🧑‍🤝‍🧑 मेरा यात्रु', 'आज मेरा यात्रु'], ['💰 वालेट/कमिसन', 'मेरो वालेट र कमिसन'], ['🚌 ७ दिनको सिट', '७ दिनको occupancy'], ['🎫 टिकट कोट', 'भोलि १ सिटको भाडा']],
    gu: [['📊 આજનું વેચાણ', 'my sales today'], ['🧑‍🤝‍🧑 મારા મુસાફરો', 'my passengers today'], ['💰 વૉલેટ', 'my wallet and commission'], ['🚌 ઑક્યુપન્સી', 'occupancy next 7 days'], ['🎫 ટિકિટ ક્વોટ', 'quote 1 seat for tomorrow']]
  };
  const CHIPS_OFFICE = {
    en: [['📊 Sales today', 'sales report today'], ['📈 This week graph', 'sales report this week by day with graph'], ['👥 Visitors', 'website visitors last 7 days'], ['🚌 Occupancy', 'occupancy next 7 days'], ['🏆 Top agents', 'agent leaderboard this month'], ['⚠️ Alerts', 'what needs attention today'], ['🛣️ Route earnings', 'sales this month by route']],
    hi: [['📊 आज की बिक्री', 'आज की बिक्री रिपोर्ट'], ['📈 हफ्ते का ग्राफ', 'इस हफ्ते की बिक्री दिन के हिसाब से ग्राफ'], ['👥 विज़िटर', 'पिछले 7 दिन के वेबसाइट विज़िटर'], ['🚌 ऑक्युपेंसी', '7 दिन का ऑक्युपेंसी'], ['🏆 टॉप एजेंट', 'इस महीने के टॉप एजेंट'], ['⚠️ अलर्ट', 'आज क्या ध्यान देना है'], ['🛣️ रूट कमाई', 'इस महीने रूट के हिसाब से बिक्री']],
    ne: [['📊 आजको बिक्री', 'आजको बिक्री रिपोर्ट'], ['📈 हप्ताको ग्राफ', 'यो हप्ताको बिक्री दिन अनुसार ग्राफ'], ['👥 भिजिटर', 'पछिल्लो ७ दिनको वेबसाइट भिजिटर'], ['🚌 सिट भरिएको', '७ दिनको occupancy'], ['🏆 टप एजेन्ट', 'यो महिनाको टप एजेन्ट'], ['⚠️ अलर्ट', 'आज के मा ध्यान दिने'], ['🛣️ रुट कमाइ', 'यो महिना रुट अनुसार बिक्री']],
    gu: [['📊 આજનું વેચાણ', 'sales report today'], ['📈 અઠવાડિયું', 'sales report this week by day with graph'], ['👥 વિઝિટર', 'website visitors last 7 days'], ['🚌 ઑક્યુપન્સી', 'occupancy next 7 days'], ['🏆 ટોપ એજન્ટ', 'agent leaderboard this month'], ['⚠️ અલર્ટ', 'what needs attention today']]
  };
  function chipSet() {
    const r = roleOf();
    if (agentOn() && r === 'office') return CHIPS_OFFICE[langSel.value] || CHIPS_OFFICE.en;
    if (agentOn() && r === 'staff') return CHIPS_STAFF[langSel.value] || CHIPS_STAFF.en;
    return CHIPS[langSel.value] || CHIPS.en;
  }
  function renderChips() {
    chipsBox.innerHTML = '';
    chipSet().forEach(function (c) {
      const b = document.createElement('button');
      b.type = 'button'; b.className = 'ai-chip'; b.textContent = c[0];
      b.onclick = function () { send(c[1]); };
      chipsBox.appendChild(b);
    });
  }
  let greeted = false;
  const NUDGE = A('👋 Namaste! Booking a seat, checking a ticket or the bus timing? Ask me here, or tap 📞 Call Agent to talk to a person.',
    '👋 नमस्ते! सीट बुक करनी है, टिकट देखना है या बस का समय? यहाँ पूछें, या व्यक्ति से बात के लिए 📞 दबाएँ।',
    '👋 नमस्ते! सिट बुक गर्नु, टिकट हेर्नु वा बसको समय? यहाँ सोध्नुहोस्, वा कर्मचारीसँग कुरा गर्न 📞 थिच्नुहोस्।',
    '👋 નમસ્તે! સીટ બુક કરવી છે, ટિકિટ જોવી છે કે બસનો સમય? અહીં પૂછો.');
  (function nudge() {
    try {
      if (chatLoad().length) return;                        // they have talked to us before
      const last = +(localStorage.getItem('shg:aiNudge') || 0);
      if (Date.now() - last < 7 * 86400000) return;        // once a week at most
      setTimeout(function () {
        if (panel.classList.contains('open') || greeted || (location.hash || '#/') !== '#/') return;
        try { localStorage.setItem('shg:aiNudge', String(Date.now())); } catch (e) {}
        greeted = true;
        addMsg(NUDGE[lang()], 'bot');                      // panel closed, so the dot lights up
      }, 30000);
    } catch (e) {}
  })();
  /* The office and an agent are greeted as colleagues, with what the
     assistant can now do for them; a passenger keeps the old greeting. */
  function greetLine() {
    const r = roleOf(), n = whoName();
    if (!agentOn() || r === 'customer') return GREET[lang()];
    const hi = n ? ' ' + n : '';
    if (r === 'office') return L('🙏 Namaste' + hi + '! Ask me for today\'s sales, this week\'s graph, live visitors, bus occupancy, top agents or any booking — Nepali, Hindi or English.',
      '🙏 नमस्ते' + hi + '! आज की बिक्री, हफ्ते का ग्राफ, लाइव विज़िटर, बस ऑक्युपेंसी, टॉप एजेंट या कोई भी बुकिंग — पूछिए।',
      '🙏 नमस्ते' + hi + '! आजको बिक्री, हप्ताको ग्राफ, लाइभ भिजिटर, बस कति भरियो, टप एजेन्ट वा कुनै पनि बुकिङ — सोध्नुहोस्।',
      '🙏 નમસ્તે' + hi + '! આજનું વેચાણ, અઠવાડિયાનો ગ્રાફ, વિઝિટર, ઑક્યુપન્સી — પૂછો.');
    return L('🙏 Namaste' + hi + '! Ask me for your sales today, your passengers, your wallet, or a fare quote for a passenger.',
      '🙏 नमस्ते' + hi + '! आज की आपकी बिक्री, आपके यात्री, वॉलेट, या किसी यात्री का किराया — पूछिए।',
      '🙏 नमस्ते' + hi + '! आज तपाईंको बिक्री, तपाईंका यात्रु, वालेट, वा कुनै यात्रुको भाडा — सोध्नुहोस्।',
      '🙏 નમસ્તે' + hi + '! આજનું તમારું વેચાણ, મુસાફરો, વૉલેટ — પૂછો.');
  }
  fab.addEventListener('click', function () {
    panel.classList.toggle('open');
    fab.classList.remove('has-unread');
    if (panel.classList.contains('open')) {
      renderChips();
      if (!greeted) {
        greeted = true;
        if (!restoreChat()) {
          /* cb1: a first visit opens on the number menu (a staff / office login keeps its own greeting + chips) */
          if (!(agentOn() && roleOf() !== 'customer') && navigator.onLine) CB.start(); else addMsg(greetLine(), 'bot');
        } else {
          CB.oldGrids();
        }
      }
      input.focus();
      try { SFX.pop(); } catch (e) {}
    }
  });
  $('#aiClose').addEventListener('click', function () { panel.classList.remove('open'); });
  $('#aiSend').addEventListener('click', function () { send(); });
  input.addEventListener('keydown', function (e) { if (e.key === 'Enter') send(); });
  langSel.addEventListener('change', function () {
    msgLang = ''; renderChips();
    if (CB.active) { CB.oldGrids(); CB.call('__lang', false, false); } else addMsg(greetLine(), 'bot');
  });
  /* cb1: the "📋 मेनु" key in the quick row (app.template.html) */
  document.addEventListener('shg:cbmenu', function () { CB.start(); });
  /* links inside bot replies use data-scroll — close the panel so the scroll is visible */
  msgs.addEventListener('click', function (e) {
    var a = e.target.closest('a');
    if (a && !a.hasAttribute('data-keep')) panel.classList.remove('open');
  });
  /* complaint category buttons rendered inside bot replies */
  msgs.addEventListener('click', function (e) {
    const c = e.target.closest('[data-aicat]');
    if (c) Complaint.start(c.getAttribute('data-aicat'));
  });

  /* — v4.0 header controls: AI badge, clear history, voice-reply toggle — */
  (function () {
    const badge = $('#aiPoweredBadge');
    if (badge && window.SHG_BOOT && (window.SHG_BOOT.ai || window.SHG_BOOT.aiAgent)) badge.classList.remove('hide');
    /* Who the assistant sees (from the server's own session, shown here so
       an agent never wonders whether the office view leaked to them). */
    const rb = $('#aiRoleBadge');
    if (rb && agentOn() && roleOf() !== 'customer') {
      rb.textContent = roleOf() === 'office' ? L('OFFICE', 'ऑफिस', 'अफिस', 'ઓફિસ') : L('AGENT', 'एजेंट', 'एजेन्ट', 'એજન્ટ');
      rb.classList.remove('hide');
    }
    const ex = $('#aiExpand');
    if (ex) ex.addEventListener('click', function () {
      panel.classList.toggle('max');
      ex.textContent = panel.classList.contains('max') ? '🗗' : '⛶';
      msgs.scrollTop = msgs.scrollHeight;
    });
    const clr = $('#aiClearHist');
    if (clr) clr.addEventListener('click', function () {
      SHG_CHAT_HISTORY.length = 0;
      chatSave([]);
      msgs.innerHTML = '';
      // The server keeps a short memory per person too — forget it as well.
      if (agentOn()) shgApi.post('/ai-chat.php', { reset: true, message: 'reset' }).catch(function () {});
      addMsg(greetLine(), 'bot');
      try { SFX.pop(); } catch (e) {}
    });
    const vt = $('#aiVoiceTog');
    const paint = () => { if (vt) vt.textContent = localStorage.getItem('shg:botVoice') === 'on' ? '🔊' : '🔇'; };
    if (vt) {
      if (!window.speechSynthesis) vt.style.display = 'none';
      vt.addEventListener('click', function () {
        const on = localStorage.getItem('shg:botVoice') === 'on';
        try { localStorage.setItem('shg:botVoice', on ? 'off' : 'on'); } catch (e) {}
        if (on) { try { speechSynthesis.cancel(); } catch (e) {} }
        paint();
      });
      paint();
    }
  })();

  /* — voice input (Web Speech API, guarded) — */
  const SR = window.SpeechRecognition || window.webkitSpeechRecognition;
  const SR_LANGS = { en: 'en-IN', hi: 'hi-IN', ne: 'ne-NP', gu: 'gu-IN' };
  const mic = $('#aiMic');
  if (!SR) { if (mic) mic.style.display = 'none'; }
  else if (mic) {
    let rec = null, listening = false;
    mic.addEventListener('click', function () {
      if (listening && rec) { try { rec.stop(); } catch (e) {} return; }
      rec = new SR();
      rec.lang = SR_LANGS[lang()] || 'en-IN';
      rec.interimResults = false; rec.maxAlternatives = 1;
      rec.onstart = function () { listening = true; mic.classList.add('listening'); };
      rec.onend = function () { listening = false; mic.classList.remove('listening'); };
      rec.onerror = function () { listening = false; mic.classList.remove('listening'); toast('🎤 Voice not available — कृपया टाइप गर्नुहोस् · कृपया टाइप करें'); };
      rec.onresult = function (ev) {
        const said = ev.results[0][0].transcript;
        input.value = said;
        send(said);
      };
      try { rec.start(); } catch (e) { toast('🎤 Voice not available'); }
    });
  }

  /* — voice search on the home search card — */
  const vsBtn = $('#voiceSearchBtn');
  if (vsBtn && SR) {
    vsBtn.classList.remove('hide');
    const CITY_ALIASES = {
      'surat': 'Surat', 'सूरत': 'Surat', 'सुरत': 'Surat', 'સુરત': 'Surat',
      'rupaidiha': 'Rupaidiha', 'rupaidia': 'Rupaidiha', 'rupediha': 'Rupaidiha',
      'रुपईडीहा': 'Rupaidiha', 'रुपैडिहा': 'Rupaidiha', 'रुपइडिहा': 'Rupaidiha', 'રૂપૈડીહા': 'Rupaidiha'
    };
    vsBtn.addEventListener('click', function () {
      const rec = new SR();
      rec.lang = 'hi-IN'; rec.interimResults = false;
      vsBtn.textContent = '🔴';
      rec.onend = function () { vsBtn.textContent = '🎤'; };
      rec.onerror = function () { vsBtn.textContent = '🎤'; toast('🎤 Voice not available — please type'); };
      rec.onresult = function (ev) {
        const said = (ev.results[0][0].transcript || '').toLowerCase();
        toast('🎤 "' + said + '"');
        const found = [];
        Object.keys(CITY_ALIASES).forEach(function (alias) {
          const idx = said.indexOf(alias);
          if (idx >= 0 && found.every(f => f.city !== CITY_ALIASES[alias])) found.push({ city: CITY_ALIASES[alias], idx: idx });
        });
        found.sort((a, b) => a.idx - b.idx);
        const from = $('#fromSel'), to = $('#toSel');
        function setSel(sel, city) {
          if (!sel) return false;
          for (let i = 0; i < sel.options.length; i++) {
            if (sel.options[i].value.toLowerCase().indexOf(city.toLowerCase()) >= 0) { sel.value = sel.options[i].value; return true; }
          }
          return false;
        }
        if (found.length >= 2) {
          setSel(from, found[0].city); setSel(to, found[1].city);
          try { SFX.success(); } catch (e) {}
          const form = from && from.closest('form');
          if (form) { if (form.requestSubmit) form.requestSubmit(); else form.dispatchEvent(new Event('submit', { cancelable: true, bubbles: true })); }
        } else if (found.length === 1) {
          if (from && from.value.toLowerCase().indexOf(found[0].city.toLowerCase()) >= 0) setSel(to, found[0].city);
          else setSel(to, found[0].city) || setSel(from, found[0].city);
          toast('✅ ' + found[0].city + ' set — अब date चुनें और Search दबाएँ');
        } else {
          toast('⚠️ City बुझिएन — Surat वा Rupaidiha भन्नुहोस् · सूरत या रुपईडीहा बोलें');
        }
      };
      try { rec.start(); } catch (e) { vsBtn.textContent = '🎤'; }
    });
  }

  /* — 📍 Location button: distance to Mehsana office — */
  var OFFICE = { lat: 23.588, lng: 72.369, name: 'SHG Office, Mehsana' };
  var locBtn = document.createElement('button');
  locBtn.type = 'button'; locBtn.className = 'ai-chip'; locBtn.textContent = '📍 My distance';
  locBtn.style.cssText = 'background:var(--orange-100);color:var(--orange-600);border-color:var(--orange)';
  locBtn.onclick = function () {
    if (!navigator.geolocation) { addMsg('📍 Geolocation is not supported by your browser.', 'bot'); return; }
    addMsg('📍 Finding your location…', 'bot');
    navigator.geolocation.getCurrentPosition(function (pos) {
      var km = haversineKm(pos.coords.latitude, pos.coords.longitude, OFFICE.lat, OFFICE.lng);
      var L = lang();
      var msg = L === 'hi' ? '📍 आप ' + OFFICE.name + ' से <b>' + km.toFixed(1) + ' km</b> दूर हैं।'
        : L === 'ne' ? '📍 तपाईं ' + OFFICE.name + ' बाट <b>' + km.toFixed(1) + ' km</b> टाढा हुनुहुन्छ।'
        : L === 'gu' ? '📍 તમે ' + OFFICE.name + ' થી <b>' + km.toFixed(1) + ' km</b> દૂર છો.'
        : '📍 You are <b>' + km.toFixed(1) + ' km</b> from ' + OFFICE.name + '.';
      addMsg(msg, 'bot');
    }, function () {
      addMsg('📍 Location access denied. Please enable location in your browser settings and try again.', 'bot');
    }, { enableHighAccuracy: false, timeout: 8000 });
  };
  chipsBox.parentNode.insertBefore(locBtn, chipsBox.nextSibling);

  /* — 📊 Chat Analytics (session-only, for admin) — */
  var chatStats = { opens: 0, intents: {}, langs: {} };
  var origFabClick = fab.onclick;
  fab.addEventListener('click', function () { chatStats.opens++; });
  var origSend = send;
  send = function (t) {
    var q = String(t == null ? input.value : t).trim();
    if (q) {
      var matched = false;
      var ql = ' ' + q.toLowerCase() + ' ';
      for (var i = 0; i < INTENTS.length; i++) {
        if (INTENTS[i].k.some(function (kw) { return ql.indexOf(kw.toLowerCase()) >= 0; })) {
          var key = INTENTS[i].k[0]; chatStats.intents[key] = (chatStats.intents[key] || 0) + 1; matched = true; break;
        }
      }
      if (!matched) chatStats.intents['_unknown'] = (chatStats.intents['_unknown'] || 0) + 1;
      var cl = lang(); chatStats.langs[cl] = (chatStats.langs[cl] || 0) + 1;
    }
    origSend(t);
  };
  window.getChatAnalytics = function () { return chatStats; };
})();
