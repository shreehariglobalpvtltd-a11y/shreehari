/* track-simple.js - journey1 (owner 30 Nov 2026): "सजिलो यात्रा · Simple journey" on track.php.

   Owner (Nepali): after a ticket the app knows when the journey starts and tells; bus late ->
   update; on board every place (next stop, meal / rest halt, border); family live share; stylish
   but SIMPLE so an elderly or barely-literate passenger understands; alerts ring with sound.

   track.php hands this file window.SHG_TRACK = {T (strings, T.sx = this screen), D (the
   WhereIs answer, refreshed every 15 s through S.extra), P (first-paint extras: pictures per
   stop, border steps, share text, push key), okAt, stale}. Plan numbers (map-100 Part B):
   #5 timeline, #7 bus near, #8 one updating notification, #9 family, #10 delay chip,
   #11 halt card, #6 border, #77 offline, #81 / #86 voice.

   REALISTIC ONLY: every line comes from D. A position / ETA is "GPS" only when the server
   said source = gps; the timetable is always labelled as the timetable or an estimate; a
   halt is "stopped here" only when the server's atHalt says so (live fix, slow, near it).
   Spoken updates fire only on a REAL change between two fresh answers, and only after the
   passenger turned sound on (phones allow sound only after a tap). */
(function (S) {
  'use strict';
  var CLIP_VER = '20261021a';   // journey1: same clip files as navigate.html's voice pack
  if (!S || !S.T || !S.T.sx || !S.P) return;
  var T = S.T, X = T.sx, P = S.P, fill = S.fill, root = document.documentElement;
  var LANG = P.lang || 'ne', PNR = P.pnr || '';
  function $(id) { return document.getElementById(id); }
  function esc(s) { return String(s == null ? '' : s).replace(/[<>&"]/g, function (c) { return { '<': '&lt;', '>': '&gt;', '&': '&amp;', '"': '&quot;' }[c]; }); }
  function lsGet(k) { try { return localStorage.getItem(k); } catch (e) { return null; } }
  function lsSet(k, v) { try { localStorage.setItem(k, v); } catch (e) {} }
  function dur(m) {
    m = Math.max(0, Math.round(m));
    var h = Math.floor(m / 60), r = m % 60;
    if (h >= 36) return fill(T.dd, [Math.floor(h / 24)]) + (h % 24 ? ' ' + fill(T.hrs, [h % 24]) : '');
    return h ? (r ? fill(T.hm, [h, r]) : fill(T.hrs, [h])) : fill(T.mins, [r]);
  }
  function hm(ms) { try { return new Date(ms).toLocaleTimeString('en-GB', { timeZone: 'Asia/Kolkata', hour: '2-digit', minute: '2-digit' }); } catch (e) { return ''; } }
  function kmf(v) { return Math.round(v).toLocaleString('en-IN'); }
  var HI = { breakfast: '🍳', lunch: '🍛', dinner: '🍽️', meal: '🍛', tea: '☕', fuel: '⛽', rest: '🛏️', border: '🛂' };
  function hk(k) { return (T.hk || {})[k] || ''; }
  var FL = '<svg class="fl" aria-hidden="true"><use href="#fIN"/></svg><svg class="fl np" aria-hidden="true"><use href="#fNP"/></svg>';
  function fresh() { return Date.now() - (S.okAt || 0) < 25000; }
  function done(d) { return d.state === 'arrived' || d.state === 'completed'; }
  function started(d) { return d.live || d.runningSinceMin != null || ['departed', 'on_route', 'delayed'].indexOf(d.state) >= 0 || d.tripStatus === 'departed'; }
  function src(d) { return (d.progress && d.progress.source) || 'none'; }
  function nextRow(d) { var tl = d.timeline || []; for (var i = 0; i < tl.length; i++) if (tl[i].next) return tl[i]; return null; }
  function rowName(r) { return r ? ((r.kind === 'halt' || r.halt) ? fill(T.near, [r.name]) : r.name) : ''; }

  /* Simple | Details (remembered on this phone) */
  function mode(v, save) {
    root.setAttribute('data-simple', v);
    var on = $('sxOn'), off = $('sxOff');
    if (on) on.setAttribute('aria-pressed', v === '1' ? 'true' : 'false');
    if (off) off.setAttribute('aria-pressed', v === '1' ? 'false' : 'true');
    if (save) lsSet('shg:trkSimple', v);
  }
  [$('sxOn'), $('sxOff')].forEach(function (b) { if (b) b.addEventListener('click', function () { mode(b.getAttribute('data-v'), true); }); });
  mode(root.getAttribute('data-simple') === '1' ? '1' : '0', false);

  /* ---------- 1. the one big sentence: where is the bus now ---------- */
  function lateMin(d) {
    if (d.delayMin > 0) return { m: d.delayMin, by: X.byOffice };
    var p = d.pace;
    if (d.live && p && p.lateMin != null && p.lateMin > 10) return { m: p.lateMin, by: 'GPS' };
    return null;
  }
  function status(d) {
    var s = src(d), name = (d.pace && d.pace.liveName) || '', o = { t: X.notLeft, s: '', tone: 'muted' };
    if (d.bookingStatus !== 'confirmed') return { t: T.ticketOnly, s: '', tone: 'muted' };
    if (d.state === 'cancelled') return { t: T.cancelled, s: '', tone: 'bad' };
    if (done(d)) return { t: T.arrived, s: '', tone: 'ok' };
    if (d.live && d.atHalt) {
      o = { t: fill(X.atHalt, [d.atHalt.name, hk(d.atHalt.kind)]), s: d.atHalt.haltMin ? fill(X.haltFor, [dur(d.atHalt.haltMin)]) + ' · ' + X.estimate : '', tone: 'ok' };
    } else if (d.live && d.onBoard) {
      o = { t: fill(T.onWay, [d.drop]), s: d.dropEtaMin != null ? fill(X.toDrop, [d.drop, dur(d.dropEtaMin)]) + ' · GPS' : (name ? fill(X.nearNow, [name]) : ''), tone: 'ok' };
    } else if (d.live && d.passed) {
      o = { t: T.passed, s: '', tone: 'warn' };
    } else if (d.live && d.notLeft) {   // map3: still at its start before the departure - the timetable time, not a countdown
      o = { t: X.notLeft, s: d.pickupTs ? fill(X.comesAt, [hm((+d.pickupTs + (+d.delayMin || 0) * 60) * 1000), d.stop || '']) : '', tone: 'muted' };
    } else if (d.live && d.etaMin != null) {
      o = { t: fill(X.minsAway, [dur(d.etaMin)]), s: name ? fill(X.nearNow, [name]) : '', tone: 'ok' };
    } else if (d.live) {
      o = { t: name ? fill(X.nearNow, [name]) : T.live, s: '', tone: 'ok' };
    } else if (d.lastKnown) {
      o = { t: d.lastStop ? fill(T.lastKnown, [d.lastAt, d.lastStop, d.lastAgeMin]) : fill(T.lastSeen, [d.lastAt, d.lastAgeMin]), s: '', tone: 'muted' };
    } else if (s === 'timetable') {
      var pn = (d.pace && d.pace.planName) || '';
      o = { t: pn ? fill(X.ttNow, [pn]) : T.ttTitle, s: T.leftSub, tone: 'muted' };
    } else if (d.delayMin > 0) {
      o = { t: fill(T.delay, [d.delayMin]), s: d.delayNote || '', tone: 'warn' };
    } else if (started(d)) {
      o = { t: d.pickupPassed ? T.gone : T.ttTitle, s: '', tone: 'muted' };
    } else if (d.pickupTs) {
      o.s = fill(X.comesAt, [hm(d.pickupTs * 1000 + (d.delayMin || 0) * 60000), d.stop || '']);
    }
    var lt = lateMin(d);
    if (lt && o.tone === 'ok') o.tone = 'warn';
    return o;
  }

  function drawStatus(d) {
    var st = status(d), box = $('sxStatus'); if (!box) return st;
    box.className = 'sx-status tone-' + st.tone;
    $('sxTitle').textContent = st.t;
    $('sxSub').textContent = st.s;
    var c = '', lt = lateMin(d);
    if (d.live) c += '<span class="live">● ' + esc(T.liveB) + ' GPS</span>';
    else if (src(d) === 'timetable') c += '<span class="tt">🕒 ' + esc(T.tt) + '</span>';
    if (lt) c += '<span class="warn">⏰ ' + esc(fill(X.late, [dur(lt.m)])) + ' · ' + esc(lt.by) + '</span>';   // #10
    /* map3 (#10): the reason - what a person said or the GPS saw, and who */
    if (d.why && T.why && T.why[d.why.k]) c += '<span class="why">' + esc(T.why[d.why.k]) + (d.why.txt && d.why.k !== 'note' ? ' — ' + esc(d.why.txt) : (d.why.txt ? ': ' + esc(d.why.txt) : ''))
      + (T.whyBy && T.whyBy[d.why.by] ? ' · ' + esc(T.whyBy[d.why.by]) : '') + '</span>';
    $('sxChips').innerHTML = c;
    return st;
  }

  /* ---------- 2. the road scene: the bus at the REAL progress ---------- */
  function drawScene(d) {
    var sc = $('sxScene'); if (!sc) return;
    var s = src(d), pr = d.progress || {}, on = (s === 'gps' || s === 'timetable' || s === 'done') && pr.pct != null;
    var pct = on ? Math.max(0, Math.min(100, pr.pct)) : 0;
    sc.style.setProperty('--p', String(pct / 100));
    sc.className = 'sx-scene ' + (s === 'gps' && !d.atHalt ? 'run' : (s === 'timetable' ? 'tt' : 'idle'));
    var tot = d.displayKm || d.totalKm, tag = '';
    if (done(d)) tag = '🏁 ' + T.arrived;
    else if (s === 'gps') tag = T.gps + (tot && on ? ' · ' + fill(T.kmOf, [kmf(tot * pct / 100), kmf(tot)]) : '');
    else if (s === 'timetable') tag = '🕒 ' + T.tt + ' — ' + X.estimate;
    else if (!started(d)) tag = X.notLeft;
    $('sxTag').textContent = tag;
  }

  /* ---------- 3. next halt (#11) - "stopped here" only from atHalt ---------- */
  function drawHalt(d) {
    var box = $('sxHalt'); if (!box) return;
    var h = d.live && d.atHalt ? d.atHalt : d.nextHalt, now = !!(d.live && d.atHalt);
    if (!h || done(d) || d.state === 'cancelled' || d.bookingStatus !== 'confirmed') { box.classList.add('hidden'); return; }
    var l1 = '', l2 = h.haltMin ? fill(X.haltFor, [dur(h.haltMin)]) : '';
    if (now) l1 = '<em>' + esc(X.haltNow) + '</em>';
    else if (h.eta != null && d.live) l1 = esc(fill(X.haltGps, [dur(h.eta)]));   // a GPS ETA only while the fix is live
    else if (h.time) l1 = esc(fill(X.haltTt, [h.time])) + (h.dayPlus > 0 ? '<sup>+' + (h.dayPlus | 0) + '</sup>' : '');
    box.className = 'card sx-halt' + (now ? ' now' : '');
    box.innerHTML = '<div class="sx-hic" aria-hidden="true">' + (HI[h.kind] || '🛑') + '</div><div><small>' + esc(now ? X.haltNow : X.nextHaltH) + '</small>'
      + '<b>' + esc(hk(h.kind)) + ' · ' + esc(fill(T.near, [h.name])) + '</b>'
      + (l1 && !now ? '<span>' + l1 + '</span>' : '') + (l2 ? '<span>' + esc(l2) + (now ? ' · ' + esc(X.estimate) : '') + '</span>' : '') + '</div>';
  }

  /* ---------- 4. the big timeline with pictures (#5) ---------- */
  var railKey = '';
  function pic(r, last) {
    var p = (r.kind !== 'halt' && !r.halt && P.pics) ? P.pics[r.name] : null;
    if (p && p[0]) return '<span class="sx-pic"><img src="' + esc(p[0]) + '" alt="" loading="lazy" decoding="async" width="72" height="72">'
      + '<i>' + esc(p[1] === 'satellite' ? X.sat : X.photo) + '</i></span>';
    var ic = (r.kind === 'halt' || r.halt) ? (HI[r.halt] || '🛑') : (r.border ? '🛂' : (r.mine === 'board' ? '🧍' : (last ? '🏁' : '🚏')));
    return '<span class="sx-pic" aria-hidden="true">' + ic + '</span>';
  }
  function drawRail(d) {
    var ol = $('sxRail'); if (!ol) return;
    var tl = (d.timeline || []).filter(function (r) { return (r.kind === 'halt' || r.halt) || r.time || r.km != null || r.mine || r.border; });
    var s = src(d), key = JSON.stringify([s, tl.map(function (r) { return [r.name, r.passed, r.next, r.eta, r.time, r.mine, r.act ? r.act.t : '']; })]);
    if (key === railKey) return;
    railKey = key;
    var h = '', lastStop = -1;
    tl.forEach(function (r, i) { if (!(r.kind === 'halt' || r.halt)) lastStop = i; });
    tl.forEach(function (r, i) {
      var isHalt = r.kind === 'halt' || !!r.halt;
      if (r.next && (s === 'gps' || s === 'timetable')) {
        h += '<li class="sx-here' + (s === 'gps' ? '' : ' tt') + '"><span>🚌 ' + esc(s === 'gps' ? X.busHere : X.busHereTt) + '</span></li>';
      }
      var nm = isHalt ? (HI[r.halt] || '') + ' ' + esc(hk(r.halt)) + ' · ' + esc(fill(T.near, [r.name])) : esc(r.name) + (r.border ? FL : '');
      var t = [];
      if (r.time) t.push((r.approx ? '≈ ' : '') + esc(r.time) + (r.dayPlus > 0 ? '<sup>+' + (r.dayPlus | 0) + '</sup>' : ''));
      if (r.eta != null && !r.passed) t.push('~' + esc(dur(r.eta)) + ' · GPS');
      /* map3 (#5): reached at - only from the GPS log */
      if (r.act && r.act.t) t.push('<b class="sx-act">' + (r.act.how === 'interp' ? '≈' : '') + '✓ ' + esc(r.act.t) + '</b> · GPS');
      if (isHalt && r.haltMin) t.push(esc(fill(X.haltFor, [dur(r.haltMin)])));
      var em = '';
      if (r.mine) em += '<em>' + esc(r.mine === 'board' ? T.you : T.youOff) + '</em> ';
      if (r.next) em += '<em class="n">' + esc(X.nextStop) + '</em>';
      else if (r.passed && !(r.act && r.act.t)) em += '<em class="d">✓ ' + esc(T.done) + '</em>';
      h += '<li class="' + (r.passed ? 'ps' : '') + (r.next ? ' nx' : '') + '"' + (r.next ? ' aria-current="step"' : '') + '>'
        + pic(r, i === lastStop) + '<div><b>' + nm + '</b>' + (t.length ? '<span class="sx-t">' + t.join(' · ') + '</span>' : '') + em + '</div></li>';
    });
    ol.innerHTML = h;
  }

  /* ---------- 5. border status (#6) - the steps are drawn by the server ---------- */
  function drawBorder(d) {
    var el = $('sxBStat'), b = d.nextBorder; if (!el) return;
    var txt = '', cls = 'sx-bstat';
    if (!b) { el.classList.add('hidden'); return; }
    if (b.at && d.live) { txt = '🛂 ' + X.bAt; cls += ' at'; }
    else if (b.passed) { txt = '✓ ' + X.bPassed + (b.source === 'timetable' ? ' (' + T.tt + ')' : ''); cls += ' ok'; }
    else if (b.eta != null && d.live) txt = '🛂 ' + fill(X.bEta, [dur(b.eta)]);
    else if (b.time) txt = '🛂 ' + fill(X.bTime, [b.time]);
    el.className = cls + (txt ? '' : ' hidden');
    el.textContent = txt;
  }

  /* ---------- 6. family share (#9): route + arrival + the live link + until when ---------- */
  function shareMsg(d) {
    var de = d.destEta, eta = '';
    if (de && de.min != null && !done(d)) eta = fill(X.shareEta, [(de.source === 'gps' ? '~' : '≈ ') + hm(Date.now() + de.min * 60000) + ' IST (' + (de.source === 'gps' ? T.gps : T.tt) + ')']);
    return [P.shareText, '🚌 ' + (P.ends || []).join(' → ') + (d.bus ? ' · ' + d.bus : ''), eta, P.until ? fill(X.validUntil, [P.until]) : '']
      .filter(Boolean).join('\n');
  }
  var fam = $('sxFamily');
  if (fam) fam.addEventListener('click', function (e) {
    var msg = shareMsg(S.D || {});
    if (navigator.share) {
      e.preventDefault();
      navigator.share({ title: P.shareText, text: msg, url: P.self }).catch(function () {});
    } else {
      fam.href = 'https://wa.me/?text=' + encodeURIComponent(msg + '\n' + P.self);
    }
  });

  /* ---------- 7. sound: chime, recorded Nepali clips, the phone's own voice (#81 / #86) ---------- */
  var A = { ctx: null, bufs: {}, armed: lsGet('shg:trkSound:' + PNR) === '1', unlocked: false, voices: [] };
  function actx() {
    if (A.ctx) return A.ctx;
    var AC = window.AudioContext || window.webkitAudioContext;
    if (!AC) return null;
    try { A.ctx = new AC(); } catch (e) { A.ctx = null; }
    return A.ctx;
  }
  /* must run inside a tap: phones allow page sound only after the user touched it */
  function unlock() {
    var c = actx();
    if (c) { try { if (c.state !== 'running') c.resume(); var b = c.createBuffer(1, 1, 22050), s = c.createBufferSource(); s.buffer = b; s.connect(c.destination); s.start(0); } catch (e) {} }
    try { if (window.speechSynthesis && !A.tts) { A.tts = 1; var u = new SpeechSynthesisUtterance(' '); u.volume = 0; speechSynthesis.speak(u); } } catch (e) {}
    A.unlocked = true;
  }
  /* two rising notes, 660 then 990 Hz, 120 ms each with a 40 ms gap (plan Part A --pay-sound-ok) */
  function chime() {
    var c = actx(); if (!c) return;
    try {
      if (c.state !== 'running') c.resume();
      var t0 = c.currentTime + 0.03;
      [660, 990].forEach(function (f, i) {
        var o = c.createOscillator(), g = c.createGain(), s = t0 + i * 0.16;
        o.type = 'sine'; o.frequency.value = f;
        g.gain.setValueAtTime(0.0001, s);
        g.gain.exponentialRampToValueAtTime(0.25, s + 0.008);
        g.gain.setValueAtTime(0.25, s + 0.1);
        g.gain.exponentialRampToValueAtTime(0.0001, s + 0.16);
        o.connect(g); g.connect(c.destination); o.start(s); o.stop(s + 0.18);
      });
    } catch (e) {}
  }
  function buzz() { try { if (navigator.vibrate) navigator.vibrate([200, 100, 200]); } catch (e) {} }

  /* ops3 (owner 1 Dec): an ALARM like an ambulance siren for "board now" moments - a two-tone wail
     (650 <-> 1300 Hz, 1.2 s a cycle) that keeps going until the passenger taps the big red Stop
     (at most 60 s), plus a long call-like buzz. Only after "alerts with sound" was turned on and the
     page was touched (phones allow page sound only then); otherwise the banner + buzz only. */
  var SIREN = { on: false, osc: null, gain: null, t: null, vib: null, btn: null };
  var SW = {
    /* map3 review: positional tokens - fill() replaces only the FIRST bare %s */
    ne: { stop: '🔕 रोक्नुहोस् · Stop alarm', near: '⏰ बस करिब %1$s मा तपाईंको स्टप %2$s आइपुग्छ — तयार हुनुहोस्', hour: '⏰ तपाईंको बस करिब 1 घण्टामा आउँछ (तालिका अनुसार) — ID र सामान तयार राख्नुहोस्',
          now5: '🚌 बस करिब %1$s मा %2$s आइपुग्छ — अहिले नै सडकछेउ आउनुहोस्' },
    hi: { stop: '🔕 बंद करें · Stop alarm', near: '⏰ बस करीब %1$s में आपके स्टॉप %2$s पहुँचेगी — तैयार रहें', hour: '⏰ आपकी बस करीब 1 घंटे में आएगी (समय सारिणी) — ID और सामान तैयार रखें',
          now5: '🚌 बस करीब %1$s में %2$s पहुँचेगी — अभी सड़क किनारे आ जाएँ' },
    en: { stop: '🔕 Stop alarm', near: '⏰ The bus reaches your stop %1$s in about %2$s — please be ready', hour: '⏰ Your bus comes in about 1 hour (timetable) — keep your ID and bags ready',
          now5: '🚌 The bus reaches %1$s in about %2$s — come to the roadside now' }
  }[LANG === 'hi' ? 'hi' : (LANG === 'en' ? 'en' : 'ne')];
  function sirenStop() {
    SIREN.on = false;
    clearTimeout(SIREN.t); clearInterval(SIREN.vib);
    try { if (SIREN.gain && A.ctx) SIREN.gain.gain.setTargetAtTime(0.0001, A.ctx.currentTime, 0.05); } catch (e) {}
    try { if (SIREN.osc) SIREN.osc.stop((A.ctx ? A.ctx.currentTime : 0) + 0.2); } catch (e) {}
    SIREN.osc = SIREN.gain = null;
    try { if (navigator.vibrate) navigator.vibrate(0); } catch (e) {}
    if (SIREN.btn) SIREN.btn.classList.add('hidden');
  }
  function siren() {
    var long = [800, 250, 800, 250, 800, 250, 1600];
    try { if (navigator.vibrate) navigator.vibrate(long); } catch (e) {}
    if (!A.unlocked || SIREN.on) return;
    var c = actx(); if (!c) return;
    try {
      if (c.state !== 'running') c.resume();
      var o = c.createOscillator(), g = c.createGain(), t0 = c.currentTime + 0.03, n = 50;   // 50 x 1.2 s = 60 s
      o.type = 'sawtooth';
      for (var i = 0; i < n; i++) {
        o.frequency.setValueAtTime(650, t0 + i * 1.2);
        o.frequency.linearRampToValueAtTime(1300, t0 + i * 1.2 + 0.6);
        o.frequency.linearRampToValueAtTime(650, t0 + i * 1.2 + 1.2);
      }
      g.gain.setValueAtTime(0.0001, t0);
      g.gain.exponentialRampToValueAtTime(0.18, t0 + 0.15);
      o.connect(g); g.connect(c.destination); o.start(t0); o.stop(t0 + n * 1.2);
      SIREN.on = true; SIREN.osc = o; SIREN.gain = g;
      SIREN.vib = setInterval(function () { try { if (navigator.vibrate) navigator.vibrate(long); } catch (e) {} }, 5200);
      SIREN.t = setTimeout(sirenStop, 60000);
      if (!SIREN.btn) {
        var b = document.createElement('button');
        b.type = 'button'; b.className = 'sx-siren-stop'; b.textContent = SW.stop;
        b.setAttribute('style', 'position:fixed;left:12px;right:12px;bottom:16px;z-index:9999;min-height:64px;border:0;border-radius:18px;background:#C62828;color:#fff;font:800 20px/1.2 system-ui,sans-serif;box-shadow:0 8px 24px rgba(0,0,0,.35)');
        b.addEventListener('click', sirenStop);
        document.body.appendChild(b); SIREN.btn = b;
      }
      SIREN.btn.classList.remove('hidden');
    } catch (e) { SIREN.on = false; }
  }
  document.addEventListener('visibilitychange', function () { if (document.hidden && SIREN.on) sirenStop(); });
  /* a recorded clip of the navigate.html Nepali voice pack (ne-leda), resolved when it has played */
  function clip(id) {
    var c = actx();
    if (!id || !P.clips || !c) return Promise.resolve(false);
    var url = P.clips + id + '.mp3?' + 'v=' + CLIP_VER;   // the navigator's voice-pack version, not the site asset stamp
    var get = A.bufs[id] ? Promise.resolve(A.bufs[id]) : fetch(url).then(function (r) {
      if (!r.ok || !/audio|mpeg|octet/i.test(r.headers.get('content-type') || '')) throw new Error('clip');
      return r.arrayBuffer();
    }).then(function (ab) {
      return new Promise(function (ok, no) { var p = c.decodeAudioData(ab, ok, no); if (p && p.then) p.then(ok, no); });
    }).then(function (b) { A.bufs[id] = b; return b; });
    return Promise.race([get, new Promise(function (_, no) { setTimeout(function () { no(new Error('slow')); }, 2500); })]).then(function (b) {
      return new Promise(function (ok) {
        try { var s = c.createBufferSource(); s.buffer = b; s.connect(c.destination); s.onended = function () { ok(true); }; s.start(0); setTimeout(function () { ok(true); }, (b.duration + 0.5) * 1000); }
        catch (e) { ok(false); }
      });
    }).catch(function () { return false; });
  }
  function loadVoices() { try { A.voices = speechSynthesis.getVoices() || []; } catch (e) {} }
  if (window.speechSynthesis) { loadVoices(); try { speechSynthesis.addEventListener('voiceschanged', loadVoices); } catch (e) {} }
  /* the phone's own voice: Nepali if it has one, else Hindi reads the Devanagari (navigate.html sayText) */
  function say(text) {
    if (!window.speechSynthesis || !text) return;
    try {
      var want = LANG === 'ne' ? ['ne-NP', 'ne', 'hi-IN', 'hi'] : LANG === 'hi' ? ['hi-IN', 'hi'] : ['en-IN', 'en-GB', 'en-US', 'en'], v = null;
      var VP = window.SHGVoicePick;   /* voice1: a female voice inside the language (voice-pick.js) */
      if (VP) v = VP.pick(LANG);
      else want.some(function (l) {
        v = A.voices.filter(function (x) { return x.lang === l || String(x.lang).replace('_', '-') === l; })[0]
          || A.voices.filter(function (x) { return x.lang && x.lang.indexOf(l) === 0; })[0] || null;
        return !!v;
      });
      var u = new SpeechSynthesisUtterance(text);
      u.lang = v ? v.lang : want[0]; if (v) u.voice = v;
      u.rate = 0.9; u.volume = 1; if (VP) u.pitch = VP.pitch;
      u.onend = function () { var b = $('sxSpeak'); if (b) b.classList.remove('on'); };
      speechSynthesis.cancel(); speechSynthesis.speak(u);
    } catch (e) {}
  }
  function plain(s) { return String(s || '').replace(/[☀-➿️‍]|\uD83C[\uDC00-\uDFFF]|\uD83D[\uDC00-\uDFFF]|\uD83E[\uDC00-\uDFFF]/g, '').replace(/[·•|~≈]/g, ', ').replace(/\s*,\s*(,\s*)+/g, ', ').replace(/\s+/g, ' ').trim(); }
  function speech(d) {
    var st = status(d), parts = [st.t, st.s], n = nextRow(d), lt = lateMin(d);
    if (lt) parts.push(fill(X.annLate, [dur(lt.m)]));
    if (n && !done(d) && src(d) === 'gps') parts.push(fill(X.annNext, [rowName(n)]) + (n.eta != null ? ', ' + dur(n.eta) : ''));
    var h = d.live && d.atHalt ? null : d.nextHalt;
    if (h && !done(d) && started(d)) parts.push(X.nextHaltH + ': ' + hk(h.kind) + ', ' + fill(T.near, [h.name]) + (h.eta != null && d.live ? ', ' + fill(X.haltGps, [dur(h.eta)]) : (h.time ? ', ' + fill(X.haltTt, [h.time]) : '')));
    if (d.live && d.nextBorder && d.nextBorder.at) parts.push(X.bAt);
    return plain(parts.filter(Boolean).join('. '));
  }
  /* which recorded clip fits the situation (Nepali only; the details always follow in words) */
  function clipFor(d) {
    if (d.live && d.onBoard && d.dropEtaMin != null && d.dropEtaMin <= 30) return 'a_dest_soon';
    if (d.live && !d.passed && !d.onBoard && !d.notLeft && d.etaMin != null && d.etaMin <= 15) return 'a_stop_soon';   // map3: GPS says ahead - a late bus too
    return '';
  }
  var sp = $('sxSpeak');
  if (sp) sp.addEventListener('click', function () {
    unlock();
    if (sp.classList.contains('on')) { sp.classList.remove('on'); try { speechSynthesis.cancel(); } catch (e) {} return; }
    sp.classList.add('on');
    var d = S.D || {};
    clip(clipFor(d)).then(function () { say(speech(d)); setTimeout(function () { sp.classList.remove('on'); }, 30000); });
  });

  /* ---------- 8. "Turn on alerts with sound": web push (#8) + sound on this open page (#7) ---------- */
  function b64u(s) {
    var pad = '='.repeat((4 - s.length % 4) % 4), raw = atob((s + pad).replace(/-/g, '+').replace(/_/g, '/')), out = new Uint8Array(raw.length);
    for (var i = 0; i < raw.length; i++) out[i] = raw.charCodeAt(i);
    return out;
  }
  function withTimeout(p, ms) { return Promise.race([p, new Promise(function (_, no) { setTimeout(function () { no(new Error('timeout')); }, ms); })]); }
  /* 'on' = this phone gets push for this ticket, 'denied' = the phone blocks it, 'page' = sound only while open */
  function pushOn() {
    if (!P.push || !P.push.on || !P.push.key || !('serviceWorker' in navigator) || !('PushManager' in window) || !('Notification' in window)) return Promise.resolve('page');
    var perm = new Promise(function (ok) { try { var r = Notification.requestPermission(ok); if (r && r.then) r.then(ok); } catch (e) { ok('default'); } });
    return perm.then(function (p) {
      if (p === 'denied') return 'denied';
      if (p !== 'granted') return 'page';
      return withTimeout(navigator.serviceWorker.getRegistration('/').then(function (r) { return r || navigator.serviceWorker.register('/sw.js', { scope: '/' }); })
        .then(function () { return navigator.serviceWorker.ready; }), 12000)
        .then(function (reg) { return reg.pushManager.getSubscription().then(function (s) { return s || reg.pushManager.subscribe({ userVisibleOnly: true, applicationServerKey: b64u(P.push.key) }); }); })
        .then(function (sub) {
          return fetch('/api/push.php', { method: 'POST', credentials: 'same-origin', headers: { 'Content-Type': 'application/json', 'X-CSRF-Token': P.csrf || '' },
            body: JSON.stringify({ action: 'subscribe', subscription: sub.toJSON(), pnr: PNR, k: P.k || '', lang: LANG }) })
            .then(function (r) { return r.ok ? 'on' : 'page'; });
        });
    }).catch(function () { return 'page'; });
  }
  var ab = $('sxAlerts'), am = $('sxAlertMsg');
  function paintAlerts(msg) {
    if (!ab) return;
    ab.classList.toggle('on', A.armed);
    ab.textContent = A.armed ? '🔕 ' + X.alertsOff : '🔔 ' + X.alertsOn;
    if (am) { am.textContent = msg || ''; am.classList.toggle('hidden', !msg); }
  }
  if (ab) ab.addEventListener('click', function () {
    if (A.armed) { A.armed = false; lsSet('shg:trkSound:' + PNR, '0'); paintAlerts(''); return; }
    unlock(); chime(); buzz();
    A.armed = true; lsSet('shg:trkSound:' + PNR, '1');
    paintAlerts(X.alertsPage);
    pushOn().then(function (st) { paintAlerts(st === 'on' ? X.alertsDone : (st === 'denied' ? X.alertsDenied + ' · ' + X.alertsPage : X.alertsPage)); });
  });
  paintAlerts('');
  /* sound was turned on during an earlier visit: the first touch anywhere opens the audio again */
  if (A.armed) document.addEventListener('pointerdown', function first() { unlock(); document.removeEventListener('pointerdown', first); }, { passive: true });

  var bn = $('sxBanner'), bt = $('sxBannerT'), bnT = null;
  function banner(txt) {
    if (!bn) return;
    bt.textContent = txt; bn.classList.remove('hidden');
    clearTimeout(bnT); bnT = setTimeout(function () { bn.classList.add('hidden'); }, 15000);
  }
  if ($('sxBannerX')) $('sxBannerX').addEventListener('click', function () { bn.classList.add('hidden'); });

  /* journey1 review: "the bus has left" only from a REAL departure - the office / driver pressed
     "Bus started" (tripStatus departed, state on_route), or a live GPS fix moving after the departure
     time. TripStatus 'departed' / 'delayed' alone are the CLOCK ("Departure time reached", "Overdue"),
     and a driver phone that now runs all day is live at the depot long before the bus leaves. */
  function leftReal(d) {
    return d.state === 'on_route' || d.tripStatus === 'departed'
      || (!!d.live && src(d) === 'gps' && d.runningSinceMin != null && (+d.kmh || 0) >= 10);
  }
  /* journey1 review: each piece of news is said ONCE per open page - GPS jitter (a coach crawling
     past a stop, speed hovering around 5 km/h at a halt, the pace delay swinging around 10 min)
     must not repeat the same alert every 15 s. Lateness: again only when it grows by a new
     half hour (GPS pace) or the office sets a bigger delay. */
  var said = {}, lateHW = -1, officeHW = 0;
  function once(k) { if (said[k]) return false; said[k] = 1; return true; }
  function changes(a, b) {
    var out = [];
    if (!a || !b) return out;
    if (!done(a) && done(b) && once('arr')) out.push({ t: T.arrived });
    if (!leftReal(a) && leftReal(b) && !done(b) && once('dep')) out.push({ t: X.departed, clip: 'm_start' });
    if (b.live && b.atHalt && !(a.live && a.atHalt) && once('halt:' + b.atHalt.name)) out.push({ t: fill(X.atHalt, [b.atHalt.name, hk(b.atHalt.kind)]) });
    if (b.live && b.nextBorder && b.nextBorder.at && !(a.live && a.nextBorder && a.nextBorder.at) && once('border')) out.push({ t: X.bAt });
    var na = nextRow(a), nb = nextRow(b);
    if (b.live && src(b) === 'gps' && nb && (!na || na.name !== nb.name) && once('next:' + nb.name)) out.push({ t: fill(X.annNext, [rowName(nb)]) + (nb.eta != null ? ' · ~' + dur(nb.eta) : '') });
    /* ops3 (owner 1 Dec): "board now" alarms for a passenger still waiting - GPS: the coach is
       <= 15 min from THEIR stop; timetable: their pickup time is <= 60 min away (labelled). Once each. */
    /* map3 (#7, 2 Dec 2026): the GPS alarms follow the GPS, not the clock - a LATE bus whose stop is still
       ahead (etaMin is set only then) alarms too; 5 min = "come to the roadside now"; never for a coach
       that has not left the depot yet (notLeft). The timetable alarm counts the office's delay. */
    if (!b.onBoard && !done(b) && b.state !== 'cancelled' && b.bookingStatus === 'confirmed') {
      var gpsNear = b.live && src(b) === 'gps' && b.etaMin != null && !b.passed && !b.notLeft;
      if (gpsNear && +b.etaMin <= 5 && once('board5')) {
        said.board15 = 1;
        out.push({ t: fill(SW.now5, LANG === 'en' ? [b.stop || '', dur(+b.etaMin)] : [dur(+b.etaMin), b.stop || '']), alarm: 1 });
      } else if (gpsNear && +b.etaMin <= 15 && once('board15')) {
        out.push({ t: fill(SW.near, LANG === 'en' ? [b.stop || '', dur(+b.etaMin)] : [dur(+b.etaMin), b.stop || '']), alarm: 1 });
      } else if (b.pickupTs && !b.live) {   // the office's delay counts (pickupPassed is the bare clock)
        var left = ((+b.pickupTs + (+b.delayMin || 0) * 60) * 1000 - Date.now()) / 60000;
        if (left > 0 && left <= 60 && once('board60')) out.push({ t: SW.hour, alarm: 1 });
      }
    }
    var lb = lateMin(b);
    if (lb) {
      var bk = Math.floor(lb.m / 30), od = +b.delayMin || 0;
      if (bk > lateHW || od > officeHW) out.push({ t: fill(X.annLate, [dur(lb.m)]) + ' · ' + lb.by });
      lateHW = Math.max(lateHW, bk); officeHW = Math.max(officeHW, od);
    }
    return out;
  }
  /* map3 (#7): while the alarm is armed and the bus is near (<= 30 min by GPS, or the pickup within the
     hour), keep the screen on so the page can ring - released when the bus has passed / arrived. */
  var wl = null;
  function keepAwake(d) {
    var due = d.pickupTs ? (+d.pickupTs + (+d.delayMin || 0) * 60) * 1000 - Date.now() : -1;
    var want = A.armed && !document.hidden && !d.aged && !d.onBoard && !done(d) && !d.passed && d.state !== 'cancelled' && d.bookingStatus === 'confirmed'
      && ((d.live && !d.notLeft && d.etaMin != null && +d.etaMin <= 30) || (due > 0 && due <= 3600000));
    if (want && !wl && navigator.wakeLock && navigator.wakeLock.request) {
      navigator.wakeLock.request('screen').then(function (l) { wl = l; l.addEventListener('release', function () { wl = null; }); }, function () {});
    } else if (!want && wl) { try { wl.release(); } catch (e) {} wl = null; }
  }
  var prev = null;
  function announce(d) {
    keepAwake(d);                                // map3: an offline copy releases the screen too
    if (!fresh()) return;                        // an aged / offline copy is never news
    if (!prev) {                                 // what the first paint already shows is not news later
      var l0 = lateMin(d), n0 = nextRow(d);
      if (l0) { lateHW = Math.floor(l0.m / 30); officeHW = +d.delayMin || 0; }
      if (leftReal(d) || (d.live && d.runningSinceMin != null)) said.dep = 1;   // the first paint carries no kmh
      if (done(d)) said.arr = 1;
      if (d.live && d.atHalt) said['halt:' + d.atHalt.name] = 1;
      if (d.live && d.nextBorder && d.nextBorder.at) said.border = 1;
      if (d.live && n0) said['next:' + n0.name] = 1;
    }
    var ev = changes(prev, d);
    prev = d;
    if (!ev.length) return;
    /* map3: an alarm is SHOWN even when sound was never turned on (no sound without the tap) */
    if (!A.armed) { var al = ev.filter(function (e) { return e.alarm; }); if (al.length) banner(al[0].t); return; }
    var txt = ev.slice(0, 2).map(function (e) { return e.t; }).join(' · ');
    banner(txt); buzz();
    if (!A.unlocked) return;                     // no tap yet on this visit: the banner + buzz only
    if (ev.some(function (e) { return e.alarm; })) { siren(); setTimeout(function () { say(plain(txt)); }, 2500); return; }   // ops3
    chime();
    var c = ev[0].clip && LANG === 'ne' ? ev[0].clip : '';
    setTimeout(function () { clip(c).then(function () { say(plain(txt)); }); }, 500);
  }

  /* ---------- 8b. ops1 (owner 30 Nov): announcements a PERSON sent (bus crew / office) ----------
     D.announcements = [{id, kind, minutes, text, by, at}] (WhereIs::announcements, last 6 h, newest first).
     The card shows the newest + up to 4 earlier; every text goes through esc() / textContent. A NEW id
     on a fresh answer (never the first paint) = the banner, and with sound on: buzz + a double chime +
     the words read out. Who sent it is always shown (बस स्टाफ / कार्यालय). */
  var AK = X.ann || {}, A0 = X.ann0 || {}, AB = X.annBy || {}, annMax = null, annHtml = null;
  var AI = { meal: '🍛', tea: '☕', toilet: '🚻', fuel: '⛽', late: '⏰', board_back: '🚌', border: '🛂', halt_over: '✅', custom: '📢' };
  function annLine(a) {
    var k = String(a.kind || 'custom'), m = +a.minutes || 0, f = AK[k] || '';
    if (m > 0 && f.indexOf('%s') >= 0) return fill(f, [dur(m)]);
    return A0[k] || (f.indexOf('%s') >= 0 ? '' : f) || AK.custom || '';
  }
  function annBy(a) { return AB[a.by] || AB.office || ''; }
  function annAt(a) { var t = Date.parse(a.at || ''); return isNaN(t) ? '' : hm(t); }
  function drawAnn(d) {
    var box = $('sxAnn'); if (!box) return;
    var L = Array.isArray(d.announcements) ? d.announcements : [];
    if (!L.length || d.bookingStatus !== 'confirmed') { box.classList.add('hidden'); if (annHtml !== '') { box.innerHTML = ''; annHtml = ''; } return; }
    var a = L[0], h = '<div class="sx-hic" aria-hidden="true">' + (AI[a.kind] || '📢') + '</div><div>'
      + '<small>📢 ' + esc(X.annH || '') + ' · ' + esc(annBy(a)) + (annAt(a) ? ' · ' + esc(annAt(a)) : '') + '</small>'
      + '<b>' + esc(annLine(a)) + '</b>' + (a.text ? '<span>' + esc(a.text) + '</span>' : '');
    if (L.length > 1) {
      h += '<ul aria-label="' + esc(X.annOld || '') + '">';
      L.slice(1, 5).forEach(function (o) {
        h += '<li>' + esc(annAt(o)) + ' · ' + (AI[o.kind] || '📢') + ' ' + esc(annLine(o)) + (o.text ? ' — ' + esc(o.text) : '') + ' · ' + esc(annBy(o)) + '</li>';
      });
      h += '</ul>';
    }
    h += '</div>';
    /* ops1 review: the card is a live region - rewritten on every 15 s poll, a screen reader read it out again
       and again; now only when an announcement really changed */
    if (h !== annHtml) { box.innerHTML = h; annHtml = h; }
    box.classList.remove('hidden');
  }
  function annNews(d) {
    var L = Array.isArray(d.announcements) ? d.announcements : [], top = 0;
    L.forEach(function (a) { top = Math.max(top, +a.id || 0); });
    if (annMax === null || !fresh()) { annMax = Math.max(annMax || 0, top); return; }   // the first paint / an aged copy is not news
    var nw = L.filter(function (a) { return (+a.id || 0) > annMax; });
    annMax = Math.max(annMax, top);
    if (!nw.length || d.bookingStatus !== 'confirmed') return;
    var a = nw[0], txt = (AI[a.kind] || '📢') + ' ' + annLine(a) + (a.text ? ' — ' + a.text : '') + ' · ' + annBy(a);
    banner(txt);
    if (!A.armed) return;                        // sound only after the passenger turned it on
    buzz();
    if (!A.unlocked) return;
    if (a.kind === 'board_back') { siren(); setTimeout(function () { say(plain(txt)); }, 2500); return; }   // ops3: "back to the bus" = alarm
    chime(); setTimeout(chime, 450);
    setTimeout(function () { say(plain(txt)); }, 1200);
  }

  /* ---------- 9. offline (#77): the last answer is kept; a stale screen says "saved HH:MM" ---------- */
  var SK = 'shg:trk:' + PNR;
  if (!S.D) { try { var c0 = JSON.parse(lsGet(SK) || 'null'); if (c0 && c0.d) { S.D = c0.d; S.okAt = c0.at; } } catch (e) {} }
  function saved() {
    var el = $('sxSaved'); if (!el) return;
    var lim = (S.stale > 0 ? S.stale : 60) * 1000, old = Date.now() - (S.okAt || 0) > lim;
    el.classList.toggle('hidden', !old);
    if (old) el.textContent = '📶 ' + fill(X.saved, [hm(S.okAt)]);
  }

  function draw(d) {
    if (!d) return;
    drawStatus(d); drawScene(d); drawHalt(d); drawRail(d); drawBorder(d); saved();
    try { drawAnn(d); annNews(d); } catch (e) {}   // ops1
    if (fam && !navigator.share) fam.href = 'https://wa.me/?text=' + encodeURIComponent(shareMsg(d) + '\n' + P.self);
    if (fresh()) lsSet(SK, JSON.stringify({ at: S.okAt || Date.now(), d: d }));
    announce(d);
  }
  var base = S.extra;
  S.extra = function (d) { if (base) base(d); try { draw(d); } catch (e) {} };
  draw(S.D);
  setInterval(function () { if (!document.hidden) saved(); }, 5000);
})(window.SHG_TRACK);
