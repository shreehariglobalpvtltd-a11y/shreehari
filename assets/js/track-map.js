/* =====================================================================
 *  track-map.js — the road map on track.php (20 Oct 2026, live tracking
 *  phase 2). Loaded ONLY when the passenger taps "Show map", so a 3G phone
 *  pays nothing for it until then.
 *
 *  · the route's stored road line (api/track-map.php?part=line, cached by
 *    version) — grey where the coach has driven, blue where it still goes
 *  · the route's stops that have coordinates; the passenger's own pickup
 *    (and drop) highlighted; a pickup without coordinates is said, not drawn
 *  · the coach where WhereIs::status() says it is. Between two answers it
 *    GLIDES along the road — the km number is animated, never a straight
 *    lat/lng line across fields — and it never moves on its own: no live
 *    fix = no moving bus; a "last seen" coach is grey and still.
 *  · auto-fit to bus + pickup until the passenger moves the map.
 *  · 15 Nov 2026: the coach is the real coach photo (owner rule: realistic
 *    only) with a small arrow badge turned to its heading - the phone's /
 *    tracker's course, else the road's direction under it, else the step
 *    between two fixes.
 *  · 30 Nov 2026 (Map Wave 0, #93): the map is OUR /navdata style
 *    (assets/nav/own-style.js); our map server down = a plain background
 *    with the route, stops and bus, and a Nepali + English line saying so -
 *    no public tile server is asked instead. "© OpenStreetMap contributors"
 *    stays visible.
 *  · 1 Dec 2026 (Map Wave 2, owner: "Google Maps jasto, tyo bhanda ramro"):
 *      - Map / Satellite / Hybrid (the imagery api/track-map.php names while
 *        map_satellite_on is 1; hybrid = the picture under our roads + names)
 *      - "Where am I?": the phone's position ONLY after this tap, a blue dot,
 *        and the way to THEIR pickup from our own routing engine
 *        (api/track-walk.php, POST) - on foot when near, else by road - with
 *        "leave by" from the bus's live ETA (or the timetable, said so)
 *      - the halts (tea / meals) and the India-Nepal border on the road
 *      - follow the bus, full screen, a heading beam on a moving coach
 *      - off the stored road but within the 25 km route band: the coach where
 *        it really is, a dashed line to the road and "times are approximate"
 *      - the glide lasts as long as the gap between two real answers (never
 *        ahead of the last real fix - no dead-reckoning guess)
 *
 *  Updates ride on the page's own refresh (track.php paint() calls
 *  SHG_TRACK.mapUpdate) — no second poll.
 * ===================================================================== */
(function (S) {
  'use strict';
  if (!S || !S.mapCfg || S.mapOn) return;
  S.mapOn = true;
  var T = S.T, C = S.mapCfg, fill = S.fill;
  var card = document.getElementById('mapCard'), btn = document.getElementById('mapBtn'), sub = document.getElementById('mapSub');
  var MLG = '4.7.1', OWN = '/assets/vendor/maplibre-gl-' + MLG + '/maplibre-gl', CDN = 'https://unpkg.com/maplibre-gl@' + MLG + '/dist/maplibre-gl';
  var GREY = '#9AA5B8', BLUE = '#2F7BE5';
  var COACH = '/assets/img/bus-shg-sm.webp', HD = '<svg viewBox="0 0 16 16" aria-hidden="true"><path d="M8 1.5l5.2 12.8L8 11.2l-5.2 3.1z"/></svg>';
  var OWNSTYLE = C.ownStyle || '/assets/nav/own-style.js';
  var CREDIT = '<a href="https://openmaptiles.org/" target="_blank" rel="noopener">© OpenMapTiles</a> <a href="https://www.openstreetmap.org/copyright" target="_blank" rel="noopener">© OpenStreetMap contributors</a>';   /* = SHGOwnStyle.credit */
  var reduce = !!(window.matchMedia && matchMedia('(prefers-reduced-motion: reduce)').matches);
  var map = null, ready = false, box = null, V = null, line = null, cum = [], merc = [], stops = [], stopEls = [];
  var bus = null, busEl = null, busLbl = null, busKm = null, anim = 0, userMoved = false, fitBtn = null, chip = null, lastD = null;
  var hd = null, lastLL = null;
  /* Map Wave 2 */
  var INFO = null, styleIds = [], styleVis = {}, base = 'map', follow = false, full = false;
  var places = [], placeEls = [], tools = null, menu = null, panel = null, panelTxt = null, panelSub = null;
  var me = null, meWatch = null, meMk = null, meOn = false, way = null, wayAt = 0, wayFrom = null, wayBusy = false;
  var lastFixKey = '', lastFixAt = 0, gap = 0, busView = false;
  /* review (1 Dec): the newest fix drawn, on the SERVER clock (ms) - an older answer (the hub's replayed frame,
     a slow poll) never moves the coach back; skew = this phone's clock minus the server's (from the polls) */
  var lastFixMs = 0, skew = 0, followZoom = null, wayFitted = false, wayHold = 0, satBefore = null;

  function css(href) { var l = document.createElement('link'); l.rel = 'stylesheet'; l.href = href; document.head.appendChild(l); }
  function ownCss() {
    var s = document.createElement('style');
    s.textContent = '.tm-bus img{width:100%;height:100%;border-radius:50%;object-fit:cover;display:block;background:#fff}'
      + '.tm-hd{position:absolute;top:-9px;right:-9px;width:20px;height:20px;border-radius:50%;background:#fff;box-shadow:0 1px 4px rgba(0,0,0,.4);display:flex;align-items:center;justify-content:center;pointer-events:none}'
      + '.tm-hd[hidden],.tm-bus.last .tm-hd{display:none}.tm-hd svg{width:13px;height:13px;display:block}.tm-hd path{fill:#1F4FA3}';
    document.head.appendChild(s);
  }
  function store(k, v) { try { if (v === undefined) return localStorage.getItem(k); localStorage.setItem(k, v); } catch (e) {} return null; }
  /* minutes as the page prints them: 45 min / 2 h / 2 h 15 min */
  function dur(m) { m = Math.max(0, Math.round(+m)); return m < 60 ? fill(T.mins, [m]) : (m % 60 ? fill(T.hm, [Math.floor(m / 60), m % 60]) : fill(T.hrs, [m / 60])); }
  function hhmm(ms) { try { return new Date(ms).toLocaleTimeString('en-GB', { timeZone: 'Asia/Kolkata', hour: '2-digit', minute: '2-digit' }); } catch (e) { return ''; } }
  function km1(k) { k = +k; return k >= 100 ? String(Math.round(k)) : (Math.round(k * 10) / 10).toString(); }
  function el(tag, cls, txt) { var e = document.createElement(tag); if (cls) e.className = cls; if (txt != null) e.textContent = txt; return e; }

  /* Our own style (assets/nav/own-style.js, loaded on this tap only). Our map server
     down = a plain background (route, stops and bus still draw) + a line saying so. */
  var DOWN = 'नक्सा अहिले खुलेन (हाम्रो नक्सा सर्भर ढिलो छ) - बाटो र बस देखिन्छ · Map did not open (our map server is slow) - the route and bus still show';
  function blankStyle(dark) {
    return { version: 8, sources: {}, layers: [{ id: 'background', type: 'background', paint: { 'background-color': dark ? '#0B1426' : '#EEF0F3' } }] };
  }
  function ownStyleLib() {
    return new Promise(function (res) {
      if (window.SHGOwnStyle) { res(); return; }
      var s = document.createElement('script'); s.src = OWNSTYLE;
      s.onload = function () { res(); }; s.onerror = function () { res(); };
      document.head.appendChild(s);
    });
  }
  function pickStyle(dark) {
    return ownStyleLib().then(function () { return window.SHGOwnStyle ? window.SHGOwnStyle.load(dark) : null; })
      .then(function (st) {
        if (st) return st;
        if (sub) {
          var had = sub.classList.contains('hidden') ? '' : sub.textContent;
          sub.textContent = (had ? had + ' · ' : '') + ((window.SHGOwnStyle && window.SHGOwnStyle.downText) || DOWN);
          sub.classList.remove('hidden');
        }
        return window.SHGOwnStyle ? window.SHGOwnStyle.blank(dark) : blankStyle(dark);
      }, function () { return blankStyle(dark); });
  }
  function fail() {
    if (box) box.remove();
    btn.classList.remove('hidden'); btn.disabled = false; btn.textContent = T.mapFail;
    S.mapOn = false; S.mapUpdate = null;
  }
  /* MapLibre from our own server (assets/vendor, as the app's loadMapLibre), unpkg only if that fails. */
  function lib() {
    return new Promise(function (res, rej) {
      if (window.maplibregl) { res(); return; }
      function add(base, last) {
        var q = base === OWN ? '?v=' + MLG : '';
        css(base + '.css' + q);
        var s = document.createElement('script');
        s.src = base + '.js' + q;
        s.onload = function () { if (window.maplibregl) res(); else if (!last) add(CDN, true); else rej(); };
        s.onerror = function () { if (!last) add(CDN, true); else rej(); };
        document.head.appendChild(s);
      }
      add(OWN, false);
    });
  }
  function getJSON(u) {
    return fetch(u, { credentials: 'same-origin' }).then(function (r) { if (!r.ok) throw new Error(r.status); return r.json(); })
      .then(function (j) { if (!j || !j.ok) throw new Error('bad'); return j.data; });
  }

  /* ---------- the line: decode, km and Web-Mercator length at every point ---------- */
  function decode(s) {
    var pts = [], i = 0, lat = 0, lng = 0, n = s.length;
    while (i < n) {
      for (var k = 0; k < 2; k++) {
        var sh = 0, res = 0, b;
        do { b = s.charCodeAt(i++) - 63; res |= (b & 31) << sh; sh += 5; } while (b >= 32 && i < n);
        var v = (res & 1) ? ~(res >> 1) : (res >> 1);
        if (k === 0) lat += v; else lng += v;
      }
      pts.push([lng / 1e6, lat / 1e6]);
    }
    return pts;
  }
  function rad(d) { return d * Math.PI / 180; }
  function hav(a, b) {
    var dLat = rad(b[1] - a[1]), dLng = rad(b[0] - a[0]);
    var h = Math.sin(dLat / 2) * Math.sin(dLat / 2) + Math.cos(rad(a[1])) * Math.cos(rad(b[1])) * Math.sin(dLng / 2) * Math.sin(dLng / 2);
    return 2 * 6371.0088 * Math.asin(Math.min(1, Math.sqrt(h)));
  }
  /* MapLibre's line-progress runs along the line in Mercator units, not km; keep both so grey ends exactly under the bus. */
  function prep(pts) {
    line = pts; cum = [0]; merc = [0];
    var py = Math.log(Math.tan(Math.PI / 4 + rad(pts[0][1]) / 2)), px = rad(pts[0][0]);
    for (var i = 1; i < pts.length; i++) {
      cum[i] = cum[i - 1] + hav(pts[i - 1], pts[i]);
      var x = rad(pts[i][0]), y = Math.log(Math.tan(Math.PI / 4 + rad(pts[i][1]) / 2));
      merc[i] = merc[i - 1] + Math.sqrt((x - px) * (x - px) + (y - py) * (y - py));
      px = x; py = y;
    }
  }
  function at(km) {
    var n = cum.length, total = cum[n - 1];
    km = Math.max(0, Math.min(total, km));
    var lo = 0, hi = n - 1;
    while (hi - lo > 1) { var mid = (lo + hi) >> 1; if (cum[mid] <= km) lo = mid; else hi = mid; }
    var span = cum[hi] - cum[lo], t = span > 0 ? (km - cum[lo]) / span : 0;
    return {
      ll: [line[lo][0] + t * (line[hi][0] - line[lo][0]), line[lo][1] + t * (line[hi][1] - line[lo][1])],
      frac: (merc[lo] + t * (merc[hi] - merc[lo])) / merc[n - 1]
    };
  }
  function split(frac) {
    if (!ready) return;
    var f = Math.max(0.000001, Math.min(0.999999, frac));
    map.setPaintProperty('tm-road', 'line-gradient', ['step', ['line-progress'], GREY, f, BLUE]);
  }
  function geo(id, data) { var s = map && map.getSource(id); if (s) s.setData(data); }
  var NONE = { type: 'FeatureCollection', features: [] };

  /* ---------- the coach ---------- */
  function busAt(ll) {
    if (!bus) {
      busEl = document.createElement('div'); busEl.className = 'tm-bus';
      busEl.innerHTML = '<u class="tm-beam" hidden></u><i></i><img alt="" decoding="async"><b class="tm-hd" hidden>' + HD + '</b><span></span>';
      busEl.querySelector('img').src = COACH;
      busLbl = busEl.querySelector('span');
      bus = new maplibregl.Marker({ element: busEl }).setLngLat(ll).addTo(map);
      setHd(hd);
    } else {
      bus.setLngLat(ll);
    }
  }
  function busOff() { cancelAnimationFrame(anim); anim = 0; busKm = null; hd = null; lastLL = null; if (bus) { bus.remove(); bus = null; } geo('tm-off', NONE); }
  /* Heading A -> B ([lng, lat]); null under 25 m (GPS jitter, or standing still). */
  function brgOf(a, b) {
    if (!a || !b || hav(a, b) * 1000 < 25) return null;
    var p1 = rad(a[1]), p2 = rad(b[1]), dl = rad(b[0] - a[0]);
    var deg = Math.atan2(Math.sin(dl) * Math.cos(p2), Math.cos(p1) * Math.sin(p2) - Math.sin(p1) * Math.cos(p2) * Math.cos(dl)) * 180 / Math.PI;
    return (Math.round(deg) % 360 + 360) % 360;
  }
  /* The road's own direction at km (the line runs in travel order). */
  function roadBrg(km) {
    var n = cum.length;
    if (n < 2) return null;
    km = Math.max(0, Math.min(cum[n - 1], km));
    var lo = 0, hi = n - 1;
    while (hi - lo > 1) { var mid = (lo + hi) >> 1; if (cum[mid] <= km) lo = mid; else hi = mid; }
    for (var j = lo + 1; j < n && j <= lo + 50; j++) { var b = brgOf(line[lo], line[j]); if (b !== null) return b; }
    return null;
  }
  /* The badge and (Map Wave 2) the beam - a soft cone ahead of a moving, live coach - turn with the map. */
  function setHd(v) {
    var i = busEl && busEl.querySelector('.tm-hd'), u = busEl && busEl.querySelector('.tm-beam');
    if (!i) return;
    if (v === null) { i.hidden = true; if (u) u.hidden = true; return; }
    var deg = Math.round(v - (map ? map.getBearing() : 0));
    i.hidden = false;
    i.style.transform = 'rotate(' + deg + 'deg)';
    if (u) { u.hidden = !(busEl.classList.contains('live') && lastD && lastD.kmh != null && lastD.kmh >= 3); u.style.transform = 'rotate(' + deg + 'deg)'; }
  }
  /* The phone's / tracker's course while it moves; else the road under the coach; else the step since the last fix. */
  function heading(d, road) {
    var b = null, rep = d.bearing;
    if (rep !== null && rep !== undefined && isFinite(rep) && (d.kmh == null || d.kmh >= 3 || hd === null)) b = (Math.round(+rep) % 360 + 360) % 360;
    else if (road) b = roadBrg(road.km);
    else b = brgOf(lastLL, [d.lng, d.lat]);
    if (b !== null) hd = b;
    lastLL = [d.lng, d.lat];
    setHd(hd);
  }
  function paintStops(km) {
    stopEls.forEach(function (el, i) { el.classList.toggle('done', km != null && stops[i].km <= km + 0.5); });
    placeEls.forEach(function (el, i) { el.classList.toggle('done', km != null && places[i].km <= km + 0.5); });
  }
  /* Glide: animate the km number from where the bus is drawn to the new fix. Map Wave 2: over the time
     between the last two real answers (1.6-12 s), so the coach keeps rolling smoothly - it is never drawn
     past the newest real fix, and it never moves on its own. */
  var glideKm = null;
  function glideTo(km) {
    if (anim && glideKm !== null && Math.abs(km - glideKm) < 0.001) return;   // the same fix again (push, then the page's refresh): keep rolling
    cancelAnimationFrame(anim); anim = 0; glideKm = km;
    var from = busKm;
    if (from === null || reduce || Math.abs(km - from) > 30) {
      busKm = km; var p = at(km); busAt(p.ll); split(p.frac); paintStops(km); afterMove(); return;
    }
    var t0 = performance.now(), dur = Math.max(1600, Math.min(12000, gap ? gap * 0.9 : 1600));
    function step(now) {
      var u = Math.min(1, (now - t0) / dur), e = dur > 2000 ? u : (u < 0.5 ? 2 * u * u : 1 - Math.pow(-2 * u + 2, 2) / 2);
      busKm = from + (km - from) * e;
      var p = at(busKm); busAt(p.ll); split(p.frac);
      if (follow && ready) map.jumpTo(followZoom !== null ? { center: p.ll, zoom: followZoom } : { center: p.ll });
      if (u < 1) anim = requestAnimationFrame(step); else { anim = 0; paintStops(km); }
    }
    anim = requestAnimationFrame(step);
  }

  /* a tool button's on / off state (a button the page did not offer is simply not there) */
  function press(k, on) { var b = tools && tools.querySelector('[data-k="' + k + '"]'); if (b) b.setAttribute('aria-pressed', on ? 'true' : 'false'); }
  function showChip(txt) { chip.textContent = txt || ''; chip.classList.toggle('hidden', !txt); }
  function mine(kind) { for (var i = 0; i < stops.length; i++) if (stops[i].mine === kind) return stops[i]; return null; }
  function fit(d) {
    if (!ready || userMoved || follow) return;
    var pts = [], pick = mine('board'), wayPts = !busView && way && !way.far && way.line ? decode(way.line) : [];
    /* Map Wave 2: "where am I?" with a way found = the way to the pickup fills the map (like directions);
       "Bus + my stop" brings the coach back */
    if (me && wayPts.length > 1 && !(d && (d.onBoard || d.passed))) {
      pts = wayPts.concat([[me.lng, me.lat]]);
      if (pick) pts.push([pick.lng, pick.lat]);
    } else {
      if (bus) pts.push(bus.getLngLat().toArray());
      if (d && d.onBoard) pick = mine('drop');   // on board: the bus and where they get off
      if (pick && !(d && d.passed)) pts.push([pick.lng, pick.lat]);
      if (me && !(d && d.onBoard)) pts.push([me.lng, me.lat]);   // "where am I?" on = me in view too
    }
    if (!pts.length) {
      var b = new maplibregl.LngLatBounds(line[0], line[0]);
      line.forEach(function (p) { b.extend(p); });
      map.fitBounds(b, { padding: 30, duration: 0 });
    } else if (pts.length === 1) {
      map.easeTo({ center: pts[0], zoom: Math.max(map.getZoom(), 10), duration: reduce ? 0 : 800 });
    } else {
      var bb = new maplibregl.LngLatBounds(pts[0], pts[0]);
      pts.forEach(function (p) { bb.extend(p); });
      var under = panel && !panel.hidden ? panel.offsetHeight + 74 : 76, H = map.getContainer().clientHeight || 340;
      map.fitBounds(bb, { padding: { top: 70, bottom: Math.min(under, Math.max(76, H - 150)), left: 50, right: tools ? 110 : 60 }, maxZoom: 16, duration: reduce ? 0 : 800 });
    }
  }
  /* Map Wave 2: follow = the camera stays on the coach (any drag ends it). */
  function afterMove() { if (follow && ready && bus) map.easeTo({ center: bus.getLngLat(), zoom: followZoom !== null ? followZoom : map.getZoom(), duration: reduce ? 0 : 600 }); }
  function setFollow(on) {
    follow = !!on && !!bus;
    press('follow', follow);
    followZoom = follow ? Math.max(map.getZoom(), 13) : null;   // the glide's per-frame jumpTo keeps this zoom (an ease would be cut)
    if (follow) { userMoved = false; fitBtn.classList.add('hidden'); map.easeTo({ center: bus.getLngLat(), zoom: followZoom, duration: reduce ? 0 : 700 }); }
  }
  /* the fix an answer carries, on the server clock: a pushed frame's fixAt; a poll's updatedAt - fixAge */
  function fixTime(d) {
    if (d._fixMs) return d._fixMs;
    var u = d.updatedAt ? Date.parse(d.updatedAt) : NaN;
    return isFinite(u) && d.fixAge != null ? u - (+d.fixAge) * 1000 : 0;
  }

  /* One status answer (the page's refresh, or api/track-map.php's first one) → the map. */
  function update(d) {
    if (!d) return;
    lastD = d;
    if (!d._fixMs && !d.aged && d.updatedAt) { var su = Date.parse(d.updatedAt); if (isFinite(su)) skew = Date.now() - su; }   // a fresh poll: the server's clock
    if (!ready) return;
    var fms = d.live ? fixTime(d) : 0;
    if (d.live && fms && lastFixMs && fms < lastFixMs - 500 && bus) {
      pickBadge(d);   // an older fix than the one drawn: the rest of the answer counts, the coach stays where it is
      if (me) wayText();
      return;
    }
    if (fms > lastFixMs) lastFixMs = fms;
    /* the gap between two real answers paces the glide (the same fix again - by push, then by the page's
       refresh - does not count); after a silence of 20 s+ the coach catches up in 1.6 s, never crawls */
    var fk = d.live ? (fms ? String(Math.round(fms / 1000)) : (+d.lat).toFixed(6) + ',' + (+d.lng).toFixed(6)) : '';
    if (fk && fk !== lastFixKey) {
      var nowT = Date.now();
      gap = lastFixAt && nowT - lastFixAt <= 20000 ? nowT - lastFixAt : 0;
      lastFixAt = nowT; lastFixKey = fk;
    }
    var r = d.road && (d.road.v == null || d.road.v === V) ? d.road : null;
    var done = d.state === 'arrived' || d.state === 'completed';
    var txt = '';
    if (done) {
      busOff(); split(1); paintStops(1e9); setFollow(false); pushOff();
    } else if (d.live && d.lat != null) {
      var onRoad = !!(r && r.on && (r.off == null || r.off <= 1));
      if (onRoad) {
        geo('tm-off', NONE);
        glideTo(r.km);   // on the road: glide along it
      } else {
        cancelAnimationFrame(anim); anim = 0; busKm = null;
        busAt([d.lng, d.lat]);   // near the route but not on the stored road: where it really is
        if (r) {
          var rp = at(r.km);
          split(rp.frac); paintStops(r.km);
          /* Map Wave 2: off the usual road (more than 1 km, still inside the 25 km route band) - a dashed
             line to where the route goes on and an honest chip; the ETA engine keeps measuring along the
             route. on = false: placed by the line of STOPS (far from the road line) - then road.off is the
             distance to that line, not to the road, so no number is printed. */
          if (!r.on || (r.off != null && r.off > 1)) {
            geo('tm-off', { type: 'Feature', properties: {}, geometry: { type: 'LineString', coordinates: [[d.lng, d.lat], rp.ll] } });
            txt = r.on ? fill(T.offRoad, [km1(r.off)]) : T.offRoad0;
          } else geo('tm-off', NONE);
        } else geo('tm-off', NONE);
        afterMove();
      }
      busEl.className = 'tm-bus live';
      heading(d, onRoad ? r : null);
      busLbl.textContent = d.kmh != null ? d.kmh + ' km/h' : '';
    } else if (d.lastKnown && d.lastLat != null) {
      cancelAnimationFrame(anim); anim = 0; busKm = null;
      busAt([d.lastLng, d.lastLat]);
      busEl.className = 'tm-bus last';
      setHd(hd);
      txt = fill(T.mapLast, [d.lastAt]);
      busLbl.textContent = txt;
      geo('tm-off', NONE);
      if (r) { split(at(r.km).frac); paintStops(r.km); }
    } else {
      busOff(); split(0); paintStops(null); setFollow(false);
      txt = T.mapNotLive;
    }
    showChip(txt);
    pickBadge(d);
    if (me) wayText();
    fit(d);
  }
  /* Map Wave 2: "bus in ~35 min" on the passenger's own pickup pin - live GPS only (the headline's own number). */
  function pickBadge(d) {
    for (var i = 0; i < stops.length; i++) {
      if (stops[i].mine !== 'board') continue;
      var b = stopEls[i].querySelector('b');
      if (!b) return;
      var on = d && d.live && d.etaMin != null && !d.passed && !d.onBoard;
      b.textContent = T.you;   // two short lines, so the pin's label stays narrow beside the tool buttons
      if (on) b.appendChild(el('i', '', fill(T.busIn, [dur(d.etaMin)])));
      return;
    }
  }

  /* ---------- Map Wave 2: map types ---------- */
  /* Only when api/track-map.php said map_satellite_on is 1 AND own-style.js can name the imagery
     (SHGOwnStyle.satSource - the one allow-listed line). Layer visibility only, never setStyle (that
     would drop the route layers). The imagery asks Esri as <img> tiles: refreshExpiredTiles stays false
     (the page's CSP lets https images in; a fetch() would be blocked). */
  function satOk() { return !!(INFO && INFO.sat === true && window.SHGOwnStyle && typeof SHGOwnStyle.satSource === 'function'); }
  var HYB = ['transportation', 'transportation_name', 'place', 'boundary', 'water_name'], textPaint = {};
  function setBase(m, keepSaved) {
    if (!satOk()) m = 'map';
    if (meOn && m !== 'map') { say(T.satMe, '', false); m = 'map'; keepSaved = true; }   // never pictures around "me"
    base = m;
    if (!keepSaved) store('shg:tmBase', m);
    if (!ready) return;
    var sat = m !== 'map';
    if (sat && !map.getSource('tm-sat')) {
      map.addSource('tm-sat', SHGOwnStyle.satSource());
      /* under every layer of our style except its background: our roads and names can sit on top (hybrid) */
      var before = null;
      for (var i = 0; i < styleIds.length; i++) { if (map.getLayer(styleIds[i]) && map.getLayer(styleIds[i]).type !== 'background') { before = styleIds[i]; break; } }
      if (!before) before = 'tm-case';
      map.addLayer({ id: 'tm-sat', type: 'raster', source: 'tm-sat', paint: { 'raster-fade-duration': 0 } }, before);
    }
    if (map.getLayer('tm-sat')) map.setLayoutProperty('tm-sat', 'visibility', sat ? 'visible' : 'none');
    var keepList = (window.SHGOwnStyle && SHGOwnStyle.hybKeep) || HYB;
    styleIds.forEach(function (id) {
      var L = map.getLayer(id);
      if (!L || L.type === 'background') return;
      var src = L.sourceLayer || L['source-layer'] || '';
      var keep = m === 'map' || (m === 'hybrid' && (L.type === 'line' || L.type === 'symbol') && keepList.indexOf(src) >= 0);
      map.setLayoutProperty(id, 'visibility', keep ? styleVis[id] : 'none');
      /* names on a photo: white letters on a dark edge (the navigator's hybrid look); back to the style's own on Map */
      if (L.type === 'symbol') {
        try {
          if (!textPaint[id]) textPaint[id] = [map.getPaintProperty(id, 'text-color'), map.getPaintProperty(id, 'text-halo-color'), map.getPaintProperty(id, 'text-halo-width')];
          var hy = m === 'hybrid';
          map.setPaintProperty(id, 'text-color', hy ? '#FFFFFF' : textPaint[id][0]);
          map.setPaintProperty(id, 'text-halo-color', hy ? 'rgba(0,0,0,0.85)' : textPaint[id][1]);
          map.setPaintProperty(id, 'text-halo-width', hy ? 1.4 : textPaint[id][2]);
        } catch (e) {}
      }
    });
    if (box) box.classList.toggle('tm-on-sat', sat);
    if (menu) menu.querySelectorAll('button[data-m]').forEach(function (b) { b.setAttribute('aria-checked', b.getAttribute('data-m') === m ? 'true' : 'false'); });
  }
  function toggleMenu(open) {
    if (!menu) return;
    menu.hidden = open === undefined ? !menu.hidden : !open;
    var lb = tools && tools.querySelector('[data-k="layers"]');
    if (lb) lb.setAttribute('aria-expanded', menu.hidden ? 'false' : 'true');
  }

  /* ---------- Map Wave 2: where am I, and the way to my pickup ---------- */
  function circle(lng, lat, m) {
    var pts = [], R = 6371008.8, n = 40;
    for (var i = 0; i <= n; i++) {
      var a = 2 * Math.PI * i / n, dx = m * Math.cos(a), dy = m * Math.sin(a);
      pts.push([lng + (dx / (R * Math.cos(rad(lat)))) * 180 / Math.PI, lat + (dy / R) * 180 / Math.PI]);
    }
    return { type: 'Feature', properties: {}, geometry: { type: 'Polygon', coordinates: [pts] } };
  }
  function say(txt, subTxt, warn) {
    if (!panel) return;
    panelTxt.textContent = txt || '';
    panelSub.textContent = subTxt || '';
    var was = panel.hidden;
    panel.hidden = !txt;
    panel.classList.toggle('warn', !!warn);
    if (was !== panel.hidden && ready && !userMoved) fit(lastD);   // the map makes room for the panel (or takes it back)
  }
  function meStop() {
    if (meWatch !== null && navigator.geolocation) navigator.geolocation.clearWatch(meWatch);
    meWatch = null;
  }
  function meOff() {
    meOn = false; meStop(); me = null; way = null; wayFrom = null;
    if (satBefore) { var sb = satBefore; satBefore = null; setBase(sb, true); }
    if (meMk) { meMk.remove(); meMk = null; }
    geo('tm-me-acc', NONE); geo('tm-way', NONE);
    say('');
    press('me', false);
  }
  function meStart() {
    if (!navigator.geolocation) { say(T.meFail, '', true); return; }
    meOn = true; busView = false; wayFitted = false; wayHold = 0;
    /* the picture tiles would be asked around the passenger's own position: the map is ours while "me" is on */
    if (base !== 'map') { satBefore = base; setBase('map', true); }
    press('me', true);
    if (!me) say(T.meAsk, T.mePriv);
    meStop();
    meWatch = navigator.geolocation.watchPosition(meFix, function (e) {
      if (e && e.code === 1) { meOff(); say(T.meDenied, '', true); }
      else if (!me) say(T.meFail, '', true);
    }, { enableHighAccuracy: true, maximumAge: 15000, timeout: 20000 });
  }
  function meFix(p) {
    if (!meOn || !p || !p.coords) return;
    var first = !me;
    me = { lat: p.coords.latitude, lng: p.coords.longitude, acc: Math.min(2000, Math.max(5, p.coords.accuracy || 50)) };
    if (!meMk) {
      var e = el('div', 'tm-me'); e.setAttribute('aria-label', T.meYou); e.title = T.meYou;
      meMk = new maplibregl.Marker({ element: e }).setLngLat([me.lng, me.lat]).addTo(map);
    } else meMk.setLngLat([me.lng, me.lat]);
    geo('tm-me-acc', circle(me.lng, me.lat, me.acc));
    var moved = wayFrom ? hav(wayFrom, [me.lng, me.lat]) * 1000 : 1e9;
    /* a weak fix (indoors) is said here and never sent; after a refusal (busy / no road) wait a minute */
    if (me.acc > 250) { if (!way) say(fill(T.weakGps, [Math.round(me.acc)]), T.mePriv, true); }
    else if (!wayBusy && Date.now() >= wayHold && (moved > 150 && Date.now() - wayAt > 45000 || !way && Date.now() - wayAt > 15000)) askWay();
    if (first) { userMoved = false; setFollow(false); fit(lastD); }
  }
  function askWay() {
    var pick = mine('board');
    if (!pick) { say(T.meNoPick, T.mePriv, true); return; }
    if (lastD && (lastD.onBoard || lastD.state === 'arrived' || lastD.state === 'completed')) { way = null; geo('tm-way', NONE); say(''); return; }
    wayBusy = true; wayAt = Date.now(); wayFrom = [me.lng, me.lat];
    fetch(C.walk, { method: 'POST', credentials: 'same-origin', cache: 'no-store', headers: { 'Content-Type': 'application/json', Accept: 'application/json' },
      body: JSON.stringify({ pnr: C.pnr, k: C.k, lat: Math.round(me.lat * 1e6) / 1e6, lng: Math.round(me.lng * 1e6) / 1e6, acc: Math.round(me.acc) }) })
      .then(function (r) { return r.json().catch(function () { return null; }).then(function (j) { return { s: r.status, j: j }; }); })
      .then(function (x) {
        if (!meOn) return;
        if (x.j && x.j.ok && x.j.data && x.j.data.weak) { way = null; geo('tm-way', NONE); say(fill(T.weakGps, [x.j.data.acc]), T.mePriv, true); }
        else if (x.j && x.j.ok && x.j.data) { way = x.j.data; drawWay(); }
        else {
          way = null; geo('tm-way', NONE); wayHold = Date.now() + 60000;
          var busyNow = x.s === 429 || (x.s === 503 && x.j && /^Busy/.test(String(x.j.error || '')));
          say(x.s === 404 ? T.meNoPick : (busyNow ? T.busy : T.wayFail), T.mePriv, true);
        }
      })
      .catch(function () { if (meOn) { way = null; geo('tm-way', NONE); wayHold = Date.now() + 30000; say(T.wayFail, T.mePriv, true); } })
      .then(function () { wayBusy = false; });
  }
  function drawWay() {
    if (!way) return;
    var pts = way.line ? decode(way.line) : [];
    geo('tm-way', pts.length > 1 ? { type: 'Feature', properties: { mode: way.mode }, geometry: { type: 'LineString', coordinates: pts } } : NONE);
    if (map.getLayer('tm-way')) {
      var walk = way.mode === 'walk';
      map.setPaintProperty('tm-way', 'line-dasharray', walk ? [0.2, 2] : [2, 1.2]);
      map.setPaintProperty('tm-way-case', 'line-dasharray', walk ? [0.2, 1.2667] : null);   // by road: grey dashes on a white band
      map.setPaintProperty('tm-way', 'line-color', walk ? '#1A73E8' : '#4A5568');
    }
    wayText();
    if (!busView && !wayFitted) { wayFitted = true; userMoved = false; setFollow(false); fit(lastD); }   // once; later re-routes leave the view alone
  }
  /* "leave by": the bus's own live ETA to this pickup first; without it the timetable pickup (+ the
     office's delay), labelled so; never when the bus has passed or the passenger is on board */
  function wayText() {
    if (!way || !meOn) return;
    var to = (way.to && way.to.name) || '';
    if (way.far) { say(fill(T.farTo, [km1(way.straightKm), to]), T.mePriv); return; }
    if (!way.km && !way.min) { say(fill(T.atStop, [to]), ''); return; }
    /* by road: our engine's car minutes x 1.3, still a free-road estimate - said with "≈" */
    var main = (way.walkKm ? fill(T.walkFar, [km1(way.walkKm)]) + ' ' : '')
      + fill(way.mode === 'walk' ? T.walkTo : T.driveTo, [km1(way.km), (way.approx ? T.apx + ' ' : '') + dur(way.min), to]), more = '', warn = false, d = lastD || {};
    if (!d.onBoard && !d.passed && d.state !== 'arrived' && d.state !== 'completed' && d.state !== 'cancelled') {
      if (d.live && d.etaMin != null) {
        var slack = d.etaMin - way.min - 5;
        if (slack <= 0) { more = fill(T.leaveNow, [dur(d.etaMin)]); warn = true; }
        else more = fill(T.leaveBy, [hhmm(Date.now() + slack * 60000), dur(d.etaMin)]);
      } else if (d.pickupTs && !d.pickupPassed) {
        var due = (d.pickupTs + (d.delayMin || 0) * 60) * 1000, leave = due - (way.min + 10) * 60000;
        more = leave <= Date.now() ? fill(T.leaveNow, [dur((due - Date.now()) / 60000)]) : fill(T.leaveTt, [hhmm(leave), hhmm(due)]);
        warn = leave <= Date.now();
      }
    }
    say(main, more || T.mePriv, warn);
  }

  /* ---------- Map Wave 2: halts and the border ---------- */
  var KIND_ICON = { tea: '☕', breakfast: '🍽️', lunch: '🍽️', dinner: '🍽️', meal: '🍽️', fuel: '⛽', rest: '🅿️', border: '🛂' };
  function popBody(lines) {
    var d = el('div', 'tm-pop');
    lines.forEach(function (x, i) { if (x) d.appendChild(el(i ? 'div' : 'strong', i ? 'tm-pop-l' : '', x)); });
    return d;
  }
  function drawPlaces(list) {
    places = list || [];
    placeEls = places.map(function (p) {
      var e = el('div', 'tm-halt' + (p.border ? ' border' : '') + (p.approx ? ' apx' : ''), KIND_ICON[p.kind] || '🅿️');
      var kindTxt = (T.hk && T.hk[p.kind]) || p.kind;
      e.setAttribute('role', 'img'); e.setAttribute('aria-label', kindTxt + ' · ' + p.name);
      var lines = [p.name, kindTxt + (p.haltMin ? ' · ' + fill(T.haltMin, [p.haltMin]) : ''),
        p.time ? fill(T.ttAt, [p.time]) + (p.dayPlus ? ' ' + fill(T.dayPlus, [p.dayPlus]) : '') : '',
        p.border ? T.borderId : '', p.approx ? '≈ ' + T.apxPlace : ''];
      new maplibregl.Marker({ element: e }).setLngLat([p.lng, p.lat]).setPopup(new maplibregl.Popup({ offset: 14, closeButton: false }).setDOMContent(popBody(lines))).addTo(map);
      return e;
    });
  }

  /* ---------- Map Wave 2: live push ----------
     The page hands the map ONE channel name (track.php, after the ticket's door): this departure's coach,
     pushed by our own hub (wss://<host>/live/, the navigator's) the moment a fix arrives. The name goes in a
     frame after the socket opens, never in the URL. A frame only moves the coach: a fresh fix (fixAt within
     the page's stale limit - the hub replays its last frame for 2 min, so an old one never makes the coach
     live) on top of the page's last answer, which stays the authority for the ETA, the stops and "not live".
     Three failed opens = the page's 15 s refresh only, as before. Hidden tab = no socket. */
  var ws = null, wsFails = 0, wsTimer = 0;
  function push() {
    if (!C.trk || !window.WebSocket || document.hidden || wsFails >= 3 || ws) return;
    var d = lastD || {};
    if (d.state === 'arrived' || d.state === 'completed' || d.state === 'cancelled') return;
    var opened = false, sock;
    try { sock = new WebSocket((location.protocol === 'https:' ? 'wss://' : 'ws://') + location.host + '/live/'); } catch (e) { wsFails++; return; }
    ws = sock;
    sock.onopen = function () { opened = true; wsFails = 0; try { sock.send(JSON.stringify({ sub: [C.trk] })); } catch (e) {} };
    sock.onmessage = function (ev) {
      var m = null;
      try { m = JSON.parse(ev.data); } catch (e) { return; }
      if (m && m.ch === C.trk && m.d && typeof m.d === 'object') frame(m.d);
    };
    sock.onerror = function () {};
    sock.onclose = function () {
      if (ws === sock) ws = null;
      if (!opened) wsFails++;
      clearTimeout(wsTimer);
      if (!document.hidden && wsFails < 3 && S.mapOn) wsTimer = setTimeout(push, 2000 + Math.floor(Math.random() * 7000));
    };
  }
  function pushOff() {
    clearTimeout(wsTimer);
    var sock = ws; ws = null;
    if (sock) { sock.onclose = null; try { sock.close(); } catch (e) {} }
  }
  function frame(f) {
    var d0 = lastD;
    if (!d0 || !f.live || f.lat == null || f.lng == null) return;   // "not live" is the page's own refresh's to say
    if (d0.aged) return;   // the page itself says "no new update - not live" (its own network): its refresh decides
    if (d0.state === 'arrived' || d0.state === 'completed' || d0.state === 'cancelled' || d0.bookingStatus && d0.bookingStatus !== 'confirmed') return;
    /* age on the SERVER clock (a phone whose clock is wrong still gets push), never older than the server's
       own 5-minute fix rule nor the page's stale limit; and only a fix newer than the one drawn */
    var fx = +f.fixAt || 0, age = Math.round((Date.now() - skew - fx) / 1000), limit = Math.min(C.stale > 0 ? C.stale : 300, 300);
    if (!(age > -30 && age <= limit) || (lastFixMs && fx <= lastFixMs)) return;
    var d = {}, k;
    for (k in d0) if (Object.prototype.hasOwnProperty.call(d0, k)) d[k] = d0[k];
    d.live = true; d.lastKnown = false; d.lat = +f.lat; d.lng = +f.lng; d.kmh = f.kmh == null ? null : +f.kmh;
    d.bearing = f.brg == null ? null : +f.brg; d.road = f.road || null; d.fixAge = Math.max(0, age); d._fixMs = fx;
    update(d);
  }

  /* ---------- Map Wave 2: the tool buttons ---------- */
  function addTools() {
    tools = el('div', 'tm-tools');
    var defs = [['layers', '🗺️', T.mType], ['me', '◎', T.mMe], ['follow', '🎯', T.mFollow], ['full', '⛶', T.mFull]];
    defs.forEach(function (d) {
      if (d[0] === 'layers' && !satOk()) return;
      if (d[0] === 'me' && !(INFO && INFO.walk && window.isSecureContext && navigator.geolocation && C.walk)) return;
      var b = el('button', 'tm-tool', d[1]);
      b.type = 'button'; b.setAttribute('data-k', d[0]); b.title = d[2]; b.setAttribute('aria-label', d[2]);
      if (d[0] !== 'layers' && d[0] !== 'full') b.setAttribute('aria-pressed', 'false');
      if (d[0] === 'layers') { b.setAttribute('aria-haspopup', 'true'); b.setAttribute('aria-expanded', 'false'); }
      tools.appendChild(b);
    });
    tools.addEventListener('click', function (e) {
      var b = e.target.closest && e.target.closest('button[data-k]');
      if (!b) return;
      var k = b.getAttribute('data-k');
      if (k === 'layers') toggleMenu();
      else if (k === 'me') { if (meOn) meOff(); else meStart(); }
      else if (k === 'follow') setFollow(!follow);
      else if (k === 'full') setFull(!full);
    });
    box.appendChild(tools);
    if (satOk()) {
      menu = el('div', 'tm-menu'); menu.hidden = true; menu.setAttribute('role', 'radiogroup'); menu.setAttribute('aria-label', T.mType);
      [['map', T.mBase], ['sat', T.mSat], ['hybrid', T.mHyb]].forEach(function (o) {
        var b = el('button', '', o[1]); b.type = 'button'; b.setAttribute('role', 'radio'); b.setAttribute('data-m', o[0]);
        b.setAttribute('aria-checked', o[0] === base ? 'true' : 'false');
        menu.appendChild(b);
      });
      menu.addEventListener('click', function (e) {
        var b = e.target.closest && e.target.closest('button[data-m]');
        if (b) { setBase(b.getAttribute('data-m')); toggleMenu(false); }
      });
      box.appendChild(menu);
    }
    panel = el('div', 'tm-panel'); panel.hidden = true; panel.setAttribute('aria-live', 'polite');
    panelTxt = el('div', 'tm-panel-t'); panelSub = el('div', 'tm-panel-s');
    var x = el('button', 'tm-panel-x', '×'); x.type = 'button'; x.setAttribute('aria-label', T.mClose);
    x.onclick = function () { meOff(); };
    panel.appendChild(panelTxt); panel.appendChild(panelSub); panel.appendChild(x);
    box.appendChild(panel);
  }
  /* Full screen: the map box fills the phone; the phone's Back closes it. */
  function setFull(on) {
    on = !!on;
    if (on === full) return;
    full = on;
    box.classList.toggle('tm-full', full);
    document.documentElement.classList.toggle('tm-noscroll', full);
    var b = tools && tools.querySelector('[data-k="full"]');
    if (b) { b.textContent = full ? '✕' : '⛶'; b.title = full ? T.mClose : T.mFull; b.setAttribute('aria-label', b.title); }
    if (full) { try { history.pushState({ tmFull: 1 }, ''); } catch (e) {} }
    else if (history.state && history.state.tmFull) { try { history.back(); } catch (e) {} }
    setTimeout(function () { if (map) { map.resize(); fit(lastD); } }, 60);
  }
  window.addEventListener('popstate', function () { if (full) { full = true; setFull(false); } });
  document.addEventListener('keydown', function (e) { if (e.key === 'Escape') { if (menu && !menu.hidden) toggleMenu(false); else if (full) setFull(false); } });
  document.addEventListener('visibilitychange', function () {
    if (document.hidden) { meStop(); pushOff(); }
    else { lastFixAt = 0; gap = 0; if (meOn) meStart(); if (ready) { wsFails = Math.min(wsFails, 2); push(); } }
  });

  function draw(info, style) {
    var dark = document.documentElement.getAttribute('data-theme') === 'dark';
    try {
      map = new maplibregl.Map({
        container: 'tmMap', style: style, refreshExpiredTiles: false,
        bounds: [line.reduce(function (a, p) { return [Math.min(a[0], p[0]), Math.min(a[1], p[1])]; }, [180, 90]),
                 line.reduce(function (a, p) { return [Math.max(a[0], p[0]), Math.max(a[1], p[1])]; }, [-180, -90])],
        fitBoundsOptions: { padding: 30 }, maxBounds: [[61.0, 4.5], [99.5, 38.5]], minZoom: 3.8, maxZoom: 18,
        dragRotate: false, pitchWithRotate: false, touchPitch: false, attributionControl: { compact: true, customAttribution: CREDIT }
      });
    } catch (e) { fail(); return; }
    map.touchZoomRotate.disableRotation();
    map.addControl(new maplibregl.NavigationControl({ showCompass: false }), 'top-right');
    map.addControl(new maplibregl.ScaleControl({ maxWidth: 90, unit: 'metric' }), 'bottom-right');
    function moved(e) { if (e && e.originalEvent) { userMoved = true; fitBtn.classList.remove('hidden'); if (follow) setFollow(false); } }
    map.on('dragstart', moved); map.on('zoomstart', moved);
    map.on('click', function () { toggleMenu(false); });
    map.on('error', function () {});   // a missing tile is not a broken page
    map.on('load', function () {
      addTools();   // own-style.js is loaded by now: it decides whether Satellite / Hybrid can be offered
      /* our style's own layers (before ours are added): the map types turn these on and off */
      styleIds = (map.getStyle().layers || []).map(function (l) { return l.id; });
      styleIds.forEach(function (id) { styleVis[id] = map.getLayoutProperty(id, 'visibility') || 'visible'; });
      map.addSource('tm-road', { type: 'geojson', lineMetrics: true, data: { type: 'Feature', properties: {}, geometry: { type: 'LineString', coordinates: line } } });
      map.addLayer({ id: 'tm-case', type: 'line', source: 'tm-road', layout: { 'line-cap': 'round', 'line-join': 'round' },
        paint: { 'line-color': dark ? '#0B1220' : '#FFFFFF', 'line-width': 8, 'line-opacity': 0.9 } });
      map.addLayer({ id: 'tm-road', type: 'line', source: 'tm-road', layout: { 'line-cap': 'round', 'line-join': 'round' },
        paint: { 'line-width': 4.5, 'line-gradient': ['step', ['line-progress'], GREY, 0.000001, BLUE] } });
      /* Map Wave 2: the way to my pickup, my position's accuracy, and an off-road coach's line to the road */
      map.addSource('tm-way', { type: 'geojson', data: NONE });
      /* white-edged dots (on foot) / dashes (by road), so the way reads on the map, the picture and the blue route */
      map.addLayer({ id: 'tm-way-case', type: 'line', source: 'tm-way', layout: { 'line-cap': 'round', 'line-join': 'round' },
        paint: { 'line-color': '#FFFFFF', 'line-width': 9, 'line-dasharray': [0.2, 1.2667] } });   // same 13.2 px rhythm as the blue dots
      map.addLayer({ id: 'tm-way', type: 'line', source: 'tm-way', layout: { 'line-cap': 'round', 'line-join': 'round' },
        paint: { 'line-color': '#1A73E8', 'line-width': 6, 'line-dasharray': [0.2, 2] } });
      map.addSource('tm-me-acc', { type: 'geojson', data: NONE });
      map.addLayer({ id: 'tm-me-acc', type: 'fill', source: 'tm-me-acc', paint: { 'fill-color': '#1A73E8', 'fill-opacity': 0.12, 'fill-outline-color': '#1A73E8' } });
      map.addSource('tm-off', { type: 'geojson', data: NONE });
      map.addLayer({ id: 'tm-off', type: 'line', source: 'tm-off', paint: { 'line-color': '#E8710A', 'line-width': 2.5, 'line-dasharray': [1.5, 1.5] } });
      stops = info.stops || [];
      stopEls = stops.map(function (s) {
        var el = document.createElement('div');
        el.className = 'tm-stop' + (s.mine ? ' ' + s.mine : '') + (s.border ? ' border' : '');
        el.title = s.name;
        if (s.mine) { var b = document.createElement('b'); b.textContent = s.mine === 'board' ? T.you : T.youOff; el.appendChild(b); }
        var pop = document.createElement('div'); pop.className = 'tm-pop'; pop.textContent = s.name;
        /* the border stop; "keep your ID ready" only where the coach still has to cross (not where a from-Nepal coach starts) */
        if (s.border) { var bl = document.createElement('div'); bl.className = 'tm-pop-l'; bl.textContent = '🛂 ' + T.border + (s.start ? '' : ' · ' + T.borderId); pop.appendChild(bl); }
        new maplibregl.Marker({ element: el }).setLngLat([s.lng, s.lat]).setPopup(new maplibregl.Popup({ offset: 12, closeButton: false }).setDOMContent(pop)).addTo(map);
        return el;
      });
      drawPlaces(info.places);
      /* Map Wave 0: the OpenStreetMap credit stays open at first (MapLibre folds it on the first drag) */
      ready = true;
      /* a saved Satellite / Hybrid comes back - not on a phone in data-saver mode (the pictures cost ~1 MB) */
      var saved = store('shg:tmBase'), lean = !!(navigator.connection && navigator.connection.saveData);
      setBase(!lean && (saved === 'sat' || saved === 'hybrid') ? saved : 'map');
      push();
      update(S.D && S.D.updatedAt && info.pos && info.pos.updatedAt && S.D.updatedAt > info.pos.updatedAt ? S.D : (info.pos || S.D));
    });
  }

  css(C.css);
  ownCss();
  Promise.all([lib(), getJSON(C.url)]).then(function (res) {
    var info = res[1];
    if (!info || !info.v) throw new Error('no road line');
    V = info.v; INFO = info;
    return getJSON(C.url + '&part=line&v=' + encodeURIComponent(info.v)).then(function (g) {
      var pts = decode(g.line || '');
      if (pts.length < 2) throw new Error('empty line');
      prep(pts);
      box = document.createElement('div'); box.className = 'tm-box';
      box.innerHTML = '<div id="tmMap" class="tm-map"></div><div class="tm-chip hidden"></div><button type="button" class="tm-fit hidden">⤢ </button>';
      chip = box.querySelector('.tm-chip'); fitBtn = box.querySelector('.tm-fit');
      fitBtn.textContent = '⤢ ' + T.mapFit;
      fitBtn.onclick = function () { userMoved = false; busView = true; setFollow(false); fitBtn.classList.add('hidden'); fit(lastD); };
      card.insertBefore(box, btn);
      btn.classList.add('hidden');
      var notes = [];
      if (info.mineMissing) notes.push(T.mapNoPick);
      if (info.unplaced > 0) notes.push(fill(T.unplaced, [info.unplaced]));
      if (notes.length && sub) sub.textContent = notes.join(' · ');
      else if (sub) sub.classList.add('hidden');
      S.mapUpdate = update;
      return pickStyle(document.documentElement.getAttribute('data-theme') === 'dark')
        .then(function (st) { draw(info, st); });
    });
  }).catch(fail);
})(window.SHG_TRACK);
