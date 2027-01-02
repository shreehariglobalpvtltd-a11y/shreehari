/* bus-live.js - the signed bus page (tl1, 27 Dec 2026; bus-live.php, api/bus-live.php).
   One answer from the server -> the headline, the next stop, the journey, and for the crew the people of this bus.
   Three states that never look alike: live GPS (green), an older GPS place (orange, with its time), the timetable (blue, says so).
   A fix that grows old while the phone has no network turns orange by itself; the timetable goes on without a network. */
(function () {
  'use strict';
  var C = window.SHG_BUS; if (!C || !C.d) return;
  var $ = function (id) { return document.getElementById(id); };
  var FRESH = 300, EVERY = 15000, PEOPLE = 60000, OFF_AFTER = 45000;          // FRESH = EtaAlerts::FIX_MAX_AGE_SEC
  var W = C.d.where, P = C.d.seats || null, off = !!C.d.paused, skew = Date.now() - C.d.at, okAt = Date.now(), peopleAt = Date.now();
  var fails = 0, timer = 0, busy = false, over = false, pick = 0, open = 0, was = {};
  var DN = ['आइत', 'सोम', 'मंगल', 'बुध', 'बिहि', 'शुक्र', 'शनि'];
  var HUE = [['#5B6B85', '#E9EDF4'], ['#0A5FB4', '#DCEBFB'], ['#A24B00', '#FFE9D3'], ['#0B7A3B', '#DDF3E4'], ['#7A2E9E', '#F2E3FA'], ['#8A6D00', '#FFF3C4'], ['#B3261E', '#FBE3E1'], ['#00707A', '#D9F3F5'], ['#5A3E2B', '#F0E6DF']];   // = pos/board.js
  function hue(n) { return HUE[n ? (n - 1) % 8 + 1 : 0]; }
  function esc(s) { return String(s == null ? '' : s).replace(/[&<>"']/g, function (c) { return { '&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;', "'": '&#39;' }[c]; }); }
  function put(id, html) { var n = $(id); if (n && was[id] !== html) { was[id] = html; n.innerHTML = html; } }
  /* every clock here is India time, whatever the phone is set to */
  function ist(ms) { return new Date(ms + 19800000); }
  function two(n) { return (n < 10 ? '0' : '') + n; }
  function hm(ms) { var d = ist(ms); return two(d.getUTCHours()) + ':' + two(d.getUTCMinutes()); }
  function dayOf(ms) { var d = ist(ms); return d.getUTCDate() + ' ' + ['Jan', 'Feb', 'Mar', 'Apr', 'May', 'Jun', 'Jul', 'Aug', 'Sep', 'Oct', 'Nov', 'Dec'][d.getUTCMonth()] + ', ' + DN[d.getUTCDay()]; }
  function span(m) { m = Math.max(0, Math.round(m)); if (m < 60) return m + ' मिनेट'; var h = Math.floor(m / 60); m = m % 60; return h >= 48 ? Math.floor(h / 24) + ' दिन' : h + ' घण्टा' + (m && h < 10 ? ' ' + m + ' मिनेट' : ''); }
  function now() { return Date.now() - skew; }                                 // the server's clock

  /* what is true NOW of the last answer */
  function view() {
    var v = {}, k, n = now(); for (k in W) v[k] = W[k];
    if (v.fixAt) v.ageMin = Math.max(0, Math.floor((n - v.fixAt) / 60000));
    if (v.live && n - v.fixAt > (FRESH + 30) * 1000) { v.live = false; v.lastKnown = true; v.next = v.next ? { name: v.next.name, time: v.next.time, etaMin: null } : null; }
    if (Date.now() - okAt > OFF_AFTER && !v.fixAt && (v.state === 'before' || v.state === 'running')) {   // no network, no GPS: the timetable goes on by itself
      if (n >= v.depTs * 1000) v.state = 'running';
      if (v.state === 'running') {
        var last = -1; v.stops.forEach(function (s, i) { if (s.done || (s.ts && s.ts * 1000 <= n)) last = i; });
        v.stops = v.stops.map(function (s, i) { return { name: s.name, time: s.time, ts: s.ts, kind: s.kind, lat: s.lat, lng: s.lng, done: i <= last }; });
        v.place = v.stops.length ? v.stops[Math.max(0, last)].name : null; v.placeKind = 'timetable';
        v.next = v.stops[last + 1] ? { name: v.stops[last + 1].name, time: v.stops[last + 1].time, etaMin: null } : null;
      }
    }
    return v;
  }

  function head(v) {
    var tone = 'tt', tag, big, sub = '', seen = v.fixAt ? hm(v.fixAt) + (dayOf(v.fixAt) === dayOf(now()) ? '' : ', ' + dayOf(v.fixAt)) : '';
    var pl = v.place ? esc(v.place) : '', by = pl.indexOf(' – ') > 0 ? ' को बीचमा' : ' नजिक';      // two stops: BusWhere has no town name here
    if (v.state === 'cancelled') { tone = 'bad'; tag = '🚫 रद्द · Cancelled'; big = 'यो बस रद्द भएको छ'; sub = 'This bus is cancelled. काउन्टरमा सोध्नुहोस्।'; }
    else if (v.state === 'arrived') {
      tone = 'done'; tag = '🏁 यात्रा सकियो · Arrived'; big = pl + (v.placeKind === 'timetable' ? ' पुगिसकेको हुनुपर्छ' : ' पुग्यो');
      sub = v.placeKind === 'timetable' ? 'समयतालिका अनुसार, GPS होइन · by timetable, not GPS' : 'The bus has arrived.';
    } else if (v.live) {
      tone = 'live'; tag = '<i class="dot"></i>अहिले GPS बाट · LIVE'; big = pl ? pl + by : 'बस नक्सामा देखिन्छ';
      sub = (v.state === 'before' ? 'बस अझै छुटेको छैन · Not left yet, leaves ' + esc(hm(v.depTs * 1000)) : 'The bus is near here now') + (v.kmh ? ' · ' + v.kmh + ' km/h' : '');
    } else if (v.lastKnown) {
      tone = 'old'; tag = '⏸ पुरानो GPS · Not live'; big = pl ? pl + by + ' देखिएको थियो' : 'पहिलेको ठाउँ नक्सामा छ';
      sub = '<b>' + esc(span(v.ageMin)) + ' अघि</b> (' + esc(seen) + ') · Last seen then. अहिले अगाडि बढेको हुन सक्छ।';
      var t = plan(v); if (t && v.state === 'running') sub += '<br>समयतालिका अनुसार अहिले: <b>' + esc(t) + '</b> · by timetable, not GPS';
    } else if (v.state === 'before') {
      var left = (v.depTs * 1000 - now()) / 60000; tag = '🕐 छुट्न बाँकी · Not left yet'; big = esc(v.from) + ' बाट ' + esc(hm(v.depTs * 1000)) + ' मा छुट्छ';
      sub = esc(dayOf(v.depTs * 1000)) + (left > 0 ? ' · ' + esc(span(left)) + ' बाँकी' : '') + ' · Leaves then';
    } else { tag = '📋 समयतालिका अनुसार · by timetable, not GPS'; big = pl ? pl + ' पुगेको हुनुपर्छ' : 'बस बाटोमा छ'; sub = off ? 'लाइभ ठाउँ कार्यालयले बन्द गरेको छ, यो समयतालिकाको अनुमान हो · Live tracking is paused by the office; this is what the timetable says.' : 'बसको GPS आएको छैन, यो समयतालिकाको अनुमान हो · No GPS from the bus; this is what the timetable says.'; }
    $('blHero').className = 'hero ' + tone; put('blTag', tag); put('blPlace', big); put('blSub', sub);
    var nx = v.next && (v.state === 'running' || v.state === 'before') ? v.next : null, s = nx ? v.stops.filter(function (x) { return !x.done && x.name === nx.name; })[0] : null;
    $('blNext').hidden = !nx || v.state === 'before';
    if (nx) put('blNext', '<span>अब · Next</span><b>' + esc(nx.name) + '</b><em>' + (nx.etaMin != null ? 'लगभग ' + esc(span(nx.etaMin)) + ' · ~' + esc(hm(now() + nx.etaMin * 60000)) : s && s.ts ? esc(hm(s.ts * 1000)) + ' <small>तालिका · timetable</small>' : '') + '</em>');
    put('blMeta', (v.delayMin > 0 ? '<span class="late">⏰ ' + esc(span(v.delayMin)) + ' ढिला · late</span>' : '') + (v.state === 'running' || v.state === 'before' ? 'पुग्ने समय · Arrival: <b>' + esc(hm(v.endTs * 1000)) + ', ' + esc(dayOf(v.endTs * 1000)) + '</b> (तालिका · timetable)<br>' : '') + 'हेरिएको · Checked ' + esc(hm(okAt - skew)));
  }
  function plan(v) { var t = '', n = now(); v.stops.forEach(function (s) { if (s.ts && s.ts * 1000 <= n) t = s.name; }); return t; }

  function rail(v) {
    var d0 = '', nextI = -1, out = '';
    v.stops.some(function (s, i) { if (!s.done) { nextI = i; return true; } return false; });
    v.stops.forEach(function (s, i) {
      var d = s.ts ? dayOf(s.ts * 1000) : d0;
      if (d && d !== d0) { out += '<li class="dy">' + esc(d) + '</li>'; d0 = d; }
      out += '<li class="' + (s.done ? 'dn' : i === nextI && v.state === 'running' ? 'nx' : '') + (s.kind === 'halt' ? ' ht' : '') + '"><i></i><b>' + esc(s.name) + '</b>' + (s.kind === 'halt' ? '<small>बिसौनी · halt</small>' : '') + '<span>' + (s.ts ? esc(hm(s.ts * 1000)) : '') + '</span></li>';
    });
    put('blRail', out || '<li>—</li>');
  }

  /* ---------- the crew: the berths like the tables of a restaurant ---------- */
  function tel(p) { var d = p.phone.replace(/\D/g, ''); return d.length > 10 && d.indexOf(p.cc) === 0 ? '+' + d : '+' + p.cc + d.replace(/^0+/, ''); }
  function shown(p) { return pick === 0 || (pick === -1 ? p.due > 0 : pick === -2 ? !p.on : p.place === pick); }
  function people(v) {
    if (!P || !$('blCrew')) return;
    var by = {}; P.pax.forEach(function (p) { by[p.id] = p; });
    var s = P.sum, wait = s.n - s.on;
    put('blTot', '<span><b>' + s.n + '</b>यात्रु · persons</span><span><b>' + s.on + '</b>चढे · on board</span><span class="' + (s.due > 0 ? 'owe' : '') + '"><b>' + esc(s.dueTxt) + '</b>उठाउन बाँकी · to collect' + (s.dueN ? ' (' + s.dueN + ')' : '') + '</span>');
    var chip = function (k, t, n, st) { return '<button type="button" data-k="' + k + '" aria-pressed="' + (pick === k) + '"' + (st || '') + '>' + t + ' <b>' + n + '</b></button>'; };
    put('blChips', chip(0, 'सबै · All', s.n) + P.places.map(function (x) { var h = hue(x.no); return chip(x.no, '📍 ' + esc(x.name) + (x.time ? ' ' + esc(x.time) : ''), x.n, ' style="--h:' + h[0] + ';--l:' + h[1] + '"'); }).join('') + (s.dueN ? chip(-1, '💰 पैसा बाँकी', s.dueN) : '') + (wait && s.on ? chip(-2, '⏳ नचढेका', wait) : ''));
    var tile = function (b) {
      var p = by[P.bed[b]], h = hue(p ? p.place : 0);
      if (!p) return '<span class="bt free"><b>' + esc(P.labels[b]) + '</b></span>';
      return '<button type="button" class="bt' + (p.due > 0 ? ' owe' : '') + (p.on ? ' in' : '') + (shown(p) ? '' : ' dim') + (open === p.id ? ' look' : '') + '" data-p="' + p.id + '" style="--h:' + h[0] + ';--l:' + h[1] + '" aria-label="' + esc(P.labels[b] + ' ' + p.name) + '"><b>' + esc(P.labels[b]) + '</b><span>' + esc(p.name.split(' ')[0]) + '</span></button>';
    };
    put('blBus', P.decks.map(function (d, i) {
      return '<div class="deck">' + (P.decks.length > 1 ? '<h3>' + (i ? 'माथिल्लो तला · Upper' : 'तल्लो तला · Lower') + '</h3>' : '') + d.rows.map(function (r) { return '<div class="row" style="grid-template-columns:repeat(' + r[0].length + ',minmax(0,1fr)) 12px repeat(' + r[1].length + ',minmax(0,1fr))">' + r[0].map(tile).join('') + '<u></u>' + r[1].map(tile).join('') + '</div>'; }).join('') + '</div>';
    }).join('') + '<p class="lg"><span class="k owe">पैसा बाँकी</span><span class="k in">✓ चढ्यो</span><span class="k free">खाली</span></p>');
    var list = P.pax.filter(shown).sort(function (a, b) { return a.seat.localeCompare(b.seat, 'en', { numeric: true }) || a.id - b.id; });
    put('blList', list.map(function (p) {
      var h = hue(p.place);
      return '<article id="p' + p.id + '" class="' + (p.due > 0 ? 'owe' : '') + (open === p.id ? ' look' : '') + '"><b class="no" style="--h:' + h[0] + ';--l:' + h[1] + '">' + esc(p.seat || '—') + '</b><div><b>' + esc(p.name) + (p.g === 'F' ? ' <small>महिला</small>' : '') + '</b><span>📍 ' + esc(p.stop) + (p.time ? ' · ' + esc(p.time) : '') + (p.drop ? ' → ' + esc(p.drop) : '') + '</span>'
        + (p.due > 0 ? '<strong>' + esc(p.dueTxt) + ' उठाउनुहोस् · collect</strong>' : '') + (p.on ? '<em>✓ चढ्यो · on board</em>' : '') + (p.ok ? '' : '<span class="wait">टिकट पक्का हुन बाँकी · not confirmed</span>') + '</div>'
        + (p.phone ? '<a class="call" href="tel:' + esc(tel(p)) + '" aria-label="' + esc('Call ' + p.name) + '">📞<small>' + esc(p.phone) + '</small></a>' : '<span class="call no">फोन छैन</span>') + '</article>';
    }).join('') || '<p class="note">' + (s.n ? 'यस्तो यात्रु छैन · Nobody here' : 'यो बसमा अझै यात्रु छैन · No passengers yet') + '</p>');
    var to = v.stops.filter(function (x) { return !x.done && x.lat != null && x.lng != null; })[0], nav = $('blNav');
    nav.hidden = !to || v.state === 'arrived' || v.state === 'cancelled';
    if (to) { nav.href = '/navigate.html?to=' + (+to.lat).toFixed(6) + ',' + (+to.lng).toFixed(6) + '&name=' + encodeURIComponent(to.name) + '&start=1'; nav.textContent = '🧭 बाटो देखाउनुहोस्: ' + to.name + ' · Navigate'; }
  }
  if (C.crew) {
    $('blChips').addEventListener('click', function (e) { var b = e.target.closest('button'); if (!b) return; pick = +b.dataset.k; open = 0; paint(); });
    $('blBus').addEventListener('click', function (e) {
      var b = e.target.closest('[data-p]'); if (!b) return;
      open = +b.dataset.p; var p = P.pax.filter(function (x) { return x.id === open; })[0]; if (p && !shown(p)) pick = 0; paint();
      var n = $('p' + open); if (n) n.scrollIntoView({ block: 'center', behavior: still() ? 'auto' : 'smooth' });
    });
  }
  /* ---------- cl1 (2 Jan 2027): this phone is the bus's GPS - one press, no app, no PIN ---------- */
  if (C.crew && $('blSend')) (function () {
    var KEY = 'shg:crewlive', ME = (/(?:^|&)s=(\d+)/.exec(C.q) || [])[1], id = null, lock = null, q = [], sending = false, last = 0, sent = 0, st = '', acc = 0, done = false, hold = 0, from = 0;
    function keep(on) { try { if (on) localStorage.setItem(KEY, ME); else if (localStorage.getItem(KEY) === ME) localStorage.removeItem(KEY); } catch (e) { /* private mode */ } }
    function kept() { try { return localStorage.getItem(KEY) === ME; } catch (e) { return false; } }
    function say(c, a, b) { $('blSend').className = 'card send ' + c; put('sdSay', '<b>' + a + '</b>' + b); }
    function awake() { if (navigator.wakeLock && !document.hidden && id !== null) navigator.wakeLock.request('screen').then(function (l) { lock = l; }, function () { /* battery saver */ }); }
    function show() {
      if (id === null || done) return;
      var ago = sent ? Math.round((Date.now() - sent) / 1000) : -1;
      if (st === 'driver') return say('ok', '✅ चालकको app ले पठाइरहेको छ', 'यो फोनबाट पठाउनु पर्दैन · The driver\'s app is sending already');
      if (st === 'wait') return say('wait', '🕐 अझै समय भएको छैन', (from ? esc(hm(from)) + ' बजेदेखि आफैं सुरु हुन्छ · Starts by itself then' : 'समय भएपछि आफैं सुरु हुन्छ · Starts by itself'));
      if (acc > 100) return say('wait', '⚠️ ठाउँ ठ्याक्क आएन', 'फोनको Settings मा Location → Precise खोल्नुहोस् · Turn on precise location');
      if (ago >= 0 && ago < 90) return say('ok', '✅ बसको ठाउँ पठाइँदैछ', 'भर्खरै ' + ago + ' सेकेन्ड अघि · Sent ' + ago + ' s ago');
      say('wait', navigator.onLine === false ? '📡 नेट छैन' : '⏳ ठाउँ खोज्दैछ…', navigator.onLine === false ? 'नेट आएपछि आफैं पठाउँछ · Sends by itself when the network is back' : 'खुला ठाउँमा राख्नुहोस् · Finding the place');
    }
    function flush() {
      if (sending || !q.length || done || Date.now() < hold) return;
      sending = true; var part = q.slice(0, 200), ctl = window.AbortController ? new AbortController() : null, kill = setTimeout(function () { if (ctl) ctl.abort(); }, 15000);
      fetch('/api/bus-live.php?' + C.q, { method: 'POST', credentials: 'omit', cache: 'no-store', signal: ctl ? ctl.signal : undefined, headers: { 'Content-Type': 'application/json' }, body: JSON.stringify({ points: part }) }).then(function (r) {
        return r.json().catch(function () { return null; }).then(function (j) {
          if (r.status === 404) return finish('🔗 यो लिङ्क सकियो', 'कार्यालयबाट नयाँ लिङ्क लिनुहोस् · Ask the office for a new link');
          if (r.status === 429) { hold = Date.now() + 60000; return; }
          if (!j || !j.ok || !j.data) { hold = Date.now() + 15000; return; }
          q = q.slice(part.length); st = j.data.state; from = j.data.from || 0;
          if (st === 'over') return finish('🏁 यो यात्रा सकियो', 'अब यो फोनले ठाउँ पठाउँदैन · This journey is over, nothing more is sent');
          if (st === 'off') return finish('यो बसमा अहिले मिल्दैन', 'कार्यालयमा फोन गर्नुहोस् · Please call the office');
          if (st === 'on') { var was0 = sent; sent = Date.now(); if (!was0) { fails = 0; plus(800); } }      // the first one: the headline turns LIVE at once
        });
      }).catch(function () { hold = Date.now() + 10000; }).then(function () { clearTimeout(kill); sending = false; show(); });
    }
    function got(p) {
      var c = p.coords, n = Date.now(); acc = Math.round(c.accuracy || 0); if (n - last < 12000) return show(); last = n;
      var x = { t: Math.round(p.timestamp || n), lat: +c.latitude.toFixed(6), lng: +c.longitude.toFixed(6), acc: acc };
      if (c.speed != null && c.speed >= 0) x.kmh = Math.round(c.speed * 36) / 10; if (c.heading != null && !isNaN(c.heading)) x.brg = Math.round(c.heading);
      q.push(x); if (q.length > 600) q.splice(1, 1); flush(); show();
    }
    function bad(e) { if (e.code === 1) { stop(); keep(0); say('no', '📍 Location खोल्नुहोस्', 'फोनले सोध्दा Allow थिच्नुहोस्, अनि फेरि सुरु गर्नुहोस् · Allow location, then press again'); } else show(); }
    function stop() { if (id !== null) navigator.geolocation.clearWatch(id); id = null; if (lock) lock.release().catch(function () { /* gone */ }); lock = null; $('sdOn').hidden = false; $('sdOff').hidden = $('sdTip').hidden = true; }
    function finish(a, b) { stop(); keep(0); done = true; q = []; $('sdOn').hidden = true; say('', a, b); }
    function start() {
      if (id !== null || done) return;
      if (!navigator.geolocation) return say('no', 'यो फोनमा GPS छैन', 'अर्को फोन चलाउनुहोस् · Use another phone');
      id = navigator.geolocation.watchPosition(got, bad, { enableHighAccuracy: true, maximumAge: 5000, timeout: 60000 }); keep(1);
      $('sdOn').hidden = true; $('sdOff').hidden = $('sdTip').hidden = false; awake(); show();
    }
    $('sdOn').addEventListener('click', start);
    $('sdOff').addEventListener('click', function () { stop(); keep(0); q = []; sent = 0; say('', '✋ बन्द छ', 'फेरि पठाउन तल थिच्नुहोस् · Stopped'); });
    document.addEventListener('visibilitychange', function () { if (!document.hidden) { awake(); flush(); } });
    window.addEventListener('online', function () { hold = 0; flush(); });
    setInterval(function () { if (over && !done) return finish('🔗 यो लिङ्क सकियो', 'This link has ended'); show(); flush(); }, 5000);
    if (W.state === 'arrived' || W.state === 'cancelled') { keep(0); $('blSend').hidden = true; } else if (kept()) start();
  })();
  function still() { return !!(window.matchMedia && matchMedia('(prefers-reduced-motion: reduce)').matches); }

  function net() {
    var n = $('blNet'), gap = Date.now() - okAt, off = fails > 0 && gap > OFF_AFTER;      // an arrived bus is asked about every 2 minutes: silence alone is no fault
    n.hidden = !off; if (off) n.textContent = '📡 इन्टरनेट छैन वा ढिलो छ। यो ' + hm(okAt - skew) + ' को जानकारी हो, आफैं फेरि प्रयास हुँदैछ · No internet; shown as of ' + hm(okAt - skew) + '.';
  }
  function paint() {
    var v = view(); head(v); rail(v); people(v); net();
    if (S.mapUpdate) S.mapUpdate(track(v));
  }

  /* ---------- the refresh: only while looked at, one request at a time, slower after each failure ---------- */
  function plus(ms) { clearTimeout(timer); if (!over && !document.hidden) timer = setTimeout(ask, ms); }
  function pace() { return fails ? Math.min(120000, EVERY * Math.pow(2, fails)) * (0.85 + Math.random() * 0.3) : W.state === 'arrived' || W.state === 'cancelled' ? 120000 : EVERY; }
  function ask() {
    if (busy || over || document.hidden) return;
    busy = true;
    var ctl = window.AbortController ? new AbortController() : null, kill = setTimeout(function () { if (ctl) ctl.abort(); }, 12000), all = C.crew && Date.now() - peopleAt >= PEOPLE;
    fetch('/api/bus-live.php?' + C.q + (C.crew && !all ? '&only=where' : ''), { cache: 'no-store', credentials: 'omit', signal: ctl ? ctl.signal : undefined }).then(function (r) {
      return r.json().catch(function () { return null; }).then(function (j) { return { s: r.status, j: j }; });
    }).then(function (x) {
      if ((x.s === 404 || x.s === 503) && x.j && x.j.ok === false) { end(x.s === 503); return; }
      if (!x.j || !x.j.ok || !x.j.data || !x.j.data.where) throw new Error(String(x.s));
      W = x.j.data.where; off = !!x.j.data.paused; skew = Date.now() - x.j.data.at; okAt = Date.now(); fails = 0;
      if (x.j.data.seats) { P = x.j.data.seats; peopleAt = Date.now(); }
      paint();
    }).catch(function () { fails = Math.min(6, fails + 1); net(); }).then(function () { clearTimeout(kill); busy = false; plus(pace()); });
  }
  /* the link ran out, the office made a new one, or it paused public tracking while the page was open: nothing of it stays on the screen */
  function end(paused) {
    over = true; clearTimeout(timer); S.mapUpdate = null; P = null;
    $('blMain').innerHTML = paused ? '<section class="card gone"><div class="gi">⏸️</div><h1>लाइभ ठाउँ अहिले बन्द गरिएको छ</h1><p>Live tracking is paused.</p><p>बसको बारेमा कार्यालयमा फोन गर्नुहोस् · Please call the office about your bus.</p></section>' : '<section class="card gone"><div class="gi">🔗</div><h1>यो लिङ्क चल्दैन वा सकिसक्यो</h1><p>This link does not work or has ended.</p><p>नयाँ लिङ्क काउन्टरबाट माग्नुहोस् · Ask the counter for a new link.</p></section>';
  }
  document.addEventListener('visibilitychange', function () { if (document.hidden) clearTimeout(timer); else if (!over) { paint(); plus(Date.now() - okAt > EVERY ? 0 : EVERY); } });
  window.addEventListener('online', function () { fails = 0; plus(0); });
  setInterval(function () { if (!document.hidden && !over) paint(); }, 5000);   // ages and clocks

  /* ---------- the map: assets/js/track-map.js as it is on the ticket's page, for a bus instead of a ticket ---------- */
  function fill(s, a) { return String(s).replace(/%(\d)\$[ds]/g, function (m, n) { var v = a[+n - 1]; return v == null ? '' : String(v); }).replace(/%[ds]/, function () { return a[0] == null ? '' : String(a[0]); }); }
  function track(v) {
    var t = { live: v.live, state: v.state === 'running' ? 'on_route' : v.state, lat: v.live ? v.lat : null, lng: v.live ? v.lng : null, kmh: v.kmh, bearing: v.brg, road: v.road, fixAge: v.fixAt ? Math.round((now() - v.fixAt) / 1000) : null, updatedAt: new Date(now()).toISOString(), lastKnown: v.lastKnown };
    if (v.lastKnown) { t.lastLat = v.lat; t.lastLng = v.lng; t.lastAt = hm(v.fixAt); }
    return t;
  }
  var S = window.SHG_TRACK = {
    fill: fill, D: null, mapUpdate: null, mapOn: false,
    T: {
      mapFail: 'नक्सा खुलेन, फेरि थिच्नुहोस् · The map did not open, tap again', mapFit: 'बस देखाउनुहोस् · Show the bus', mapLast: 'पुरानो ठाउँ, %s बजे · last seen', mapNotLive: 'GPS छैन, बाटो मात्र · No GPS, the route only',
      mins: '%s मिनेट', hrs: '%s घण्टा', hm: '%1$s घण्टा %2$s मिनेट', offRoad: 'सधैंको बाटोबाट %s km टाढा · off the usual road', offRoad0: 'सधैंको बाटोभन्दा बाहिर · off the usual road',
      mapNoPick: 'यो सडकको ठ्याक्कै बाटो होइन, स्टप जोड्ने सिधा रेखा हो · A straight line between the stops, not the exact road',
      you: '', youOff: '', busIn: '', mType: 'नक्साको प्रकार · Map type', mBase: 'नक्सा · Map', mSat: 'स्याटेलाइट · Satellite', mHyb: 'मिश्रित · Hybrid', mFollow: 'बससँगै हेर्ने · Follow the bus', mFull: 'पूरा स्क्रिन · Full screen', mClose: 'बन्द · Close', mMe: '',
      hk: { breakfast: 'नास्ता', lunch: 'दिउँसोको खाना', dinner: 'बेलुकाको खाना', meal: 'खाना', tea: 'चिया', fuel: 'इन्धन', rest: 'आराम', border: 'सीमा' }, haltMin: '%s मिनेट', ttAt: 'तालिका %s', dayPlus: '+%s दिन', border: 'सीमा · Border', borderId: 'परिचयपत्र तयार राख्नुहोस् · keep your ID ready', apx: '≈', apxPlace: 'अनुमानित ठाउँ · about here'
    }
  };
  var btn = $('mapBtn');
  function map() {
    if (btn.disabled || S.mapOn) return;
    btn.disabled = true; btn.textContent = 'नक्सा खुल्दैछ… · Opening';
    S.D = track(view());
    S.mapCfg = { url: '/api/bus-live.php?' + C.q + '&part=map', css: C.map.css, ownStyle: C.map.style };
    var s = document.createElement('script'); s.src = C.map.js + (map.n ? '&t=' + map.n : ''); map.n = (map.n || 0) + 1;
    s.onerror = function () { btn.disabled = false; btn.textContent = S.T.mapFail; };
    document.head.appendChild(s);
  }
  btn.addEventListener('click', map);
  /* by itself only when there is a place to show and the phone is not saving data */
  var cn = navigator.connection || {};
  if (W.fixAt && !cn.saveData && !/2g|3g/.test(cn.effectiveType || '')) window.addEventListener('load', function () { (window.requestIdleCallback || function (f) { setTimeout(f, 1500); })(map, { timeout: 4000 }); });

  paint(); plus(EVERY);
})();
