/* wc1 SHGMotion (MO-2..MO-11): one gate + one small API. Switches (public, default OFF):
   motion_v2_on (html.shm-on: press, seat pop, burst, stagger), motion_vt_on (+v2: view glide),
   motion_lite_on (html.shm-lite on low tier / Save-Data; shm-still = lite or reduced, for 05/21/30/31),
   motion_ticket_one_on (tkMagic alone), motion_haptic_one_on (one tap = one buzz),
   motion_countup_on ([data-shm-count]; admin pages: data-shm-on != "0" on html/body or SHG_MOTION).
   All OFF = return at once. Reduced = final states. ES5 (old WebViews). */
(function () {
  'use strict';
  var W = window, D = document, de = D.documentElement;
  if (W.SHGMotion) return;
  var S = (W.SHG_BOOT && W.SHG_BOOT.settings) || null;
  function on(k) { var v = S && S[k]; return v === true || v === 1 || v === '1' || v === 'true'; }
  function attrOn(el) { var a = el ? el.getAttribute('data-shm-on') : null; return a !== null && a !== '0'; }
  var V2 = on('motion_v2_on'), VT = V2 && on('motion_vt_on'), LITE = on('motion_lite_on'),
      T1 = on('motion_ticket_one_on'), H1 = on('motion_haptic_one_on'),
      CNT = on('motion_countup_on') || (!S && (!!W.SHG_MOTION || attrOn(de) || attrOn(D.body)));
  if (!(V2 || LITE || T1 || H1 || CNT)) return;

  function reduced() {
    if (typeof W.shgReducedMotion === 'function') { try { return !!W.shgReducedMotion(); } catch (e) {} }
    if (de.getAttribute('data-motion') === 'reduced') return true;
    try { return !!(W.matchMedia && W.matchMedia('(prefers-reduced-motion: reduce)').matches); } catch (e) { return false; }
  }
  /* 01-boot.js tier (no second detector) + Save-Data */
  function lowEnd() {
    if (de.getAttribute('data-tier') === 'low') return true;
    try { var c = navigator.connection; return !!(c && c.saveData); } catch (e) { return false; }
  }
  function still() { return reduced() || lowEnd(); }
  function stamp() {
    var lo = lowEnd();
    de.classList.toggle('shm-on', V2);
    de.classList.toggle('shm-lw', LITE);
    de.classList.toggle('shm-lite', LITE && lo);
    de.classList.toggle('shm-still', LITE && (lo || reduced()));
    de.classList.toggle('shm-t1', T1);
  }
  stamp();
  /* in-app Motion switch / late tier change */
  if (W.MutationObserver) new MutationObserver(stamp).observe(de, { attributes: true, attributeFilter: ['data-motion', 'data-tier'] });

  function haptic(kind) { try { if (W.SHGFeel && W.SHGFeel.buzz) W.SHGFeel.buzz(kind); } catch (e) {} }

  /* MO-4: spring on 'scale' (WAAPI ignores redesign.css animation:none) */
  function pop(el) {
    if (!el || !el.animate || still()) return;
    try { el.animate([{ scale: '1' }, { scale: '1.12' }, { scale: '1' }], { duration: 260, easing: 'ease-out' }); } catch (e) {}
  }

  /* MO-5: 8 transform-only dots around the drawn check */
  function burst(el) {
    if (!el || still()) return;
    var s = D.createElement('span'), i, it;
    s.className = 'shm-burst';
    s.setAttribute('aria-hidden', 'true');
    for (i = 0; i < 8; i++) { it = D.createElement('i'); it.style.setProperty('--a', (i * 45) + 'deg'); s.appendChild(it); }
    el.appendChild(s);
    setTimeout(function () { if (s.parentNode) s.parentNode.removeChild(s); }, 1200);
  }

  /* MO-6: count up, then put back the exact server text */
  function count(el) {
    if (!el || el._shmC) return;
    el._shmC = 1;
    var to = parseFloat(el.getAttribute('data-shm-count'));
    if (!isFinite(to) || el.children.length || still() || D.hidden || !W.requestAnimationFrame) return;
    var fin = el.textContent, pre = el.getAttribute('data-shm-prefix') || '', neg = to < 0, a = Math.abs(to), t0 = -1, last;
    function fmt(n) { var s; try { s = n.toLocaleString('en-IN'); } catch (e) { s = String(n); } return (neg ? '-' : '') + pre + s; }
    function tick(ts) {
      if (el.textContent !== last) return;   // page wrote a newer figure
      if (t0 < 0) t0 = ts;
      var p = Math.min(1, (ts - t0) / 600);
      if (p < 1) { last = el.textContent = fmt(Math.round(a * (1 - Math.pow(1 - p, 3)))); W.requestAnimationFrame(tick); }
      else el.textContent = fin;
    }
    last = el.textContent = fmt(0);
    W.requestAnimationFrame(tick);
  }
  function countAll() {
    var els = D.querySelectorAll('[data-shm-count]'), i;
    if (!els.length) return;
    if (!W.IntersectionObserver) return;   // old browser: as printed
    var io = new IntersectionObserver(function (es) {
      for (var j = 0; j < es.length; j++) if (es[j].isIntersecting) { io.unobserve(es[j].target); count(es[j].target); }
    }, { threshold: 0.5 });
    for (i = 0; i < els.length; i++) io.observe(els[i]);
  }

  /* MO-7: only cards not seen before, max 8, 30 ms apart */
  function stagger(box, sel, keyOf) {
    if (!box || !W.MutationObserver) return;
    var seen = {};
    new MutationObserver(function () {
      if (still()) return;
      var els = box.querySelectorAll(sel), n = 0, i, k;
      for (i = 0; i < els.length; i++) {
        k = keyOf(els[i]);
        if (!k || seen[k]) continue;
        seen[k] = 1;
        if (n >= 8) continue;
        els[i].style.setProperty('--shm-i', String(n++));
        els[i].classList.add('shm-in');
        (function (c) { setTimeout(function () { c.classList.remove('shm-in'); }, 600); })(els[i]);
      }
    }).observe(box, { childList: true, subtree: true });
  }

  /* MO-3: router inside a view transition; direction = booking order */
  var RANK = { '': 0, results: 1, seats: 2, checkout: 3, ticket: 4, status: 4, trip: 4, my: 5 };
  function viewOf(h) { var m = /^#\/([a-z0-9-]*)/.exec(h || ''); var v = m ? m[1] : ''; return RANK.hasOwnProperty(v) ? v : 'x:' + v; }
  var curView = viewOf(location.hash), busy = false;
  /* the glide is the entry: end the view own viewIn (hiding it would replay it) */
  function settle() {
    var vs = D.querySelectorAll('.view.active'), i, j, an;
    for (i = 0; i < vs.length; i++) {
      an = vs[i].getAnimations ? vs[i].getAnimations() : [];
      for (j = 0; j < an.length; j++) if (an[j].animationName) { try { an[j].finish(); } catch (e) {} }
    }
  }
  function route(fn) {
    var to = viewOf(location.hash), from = curView;
    curView = to;
    if (busy || to === from || D.hidden || still() || !D.startViewTransition) { fn(); return; }
    var rf = RANK[from] || 0, rt = RANK[to] || 0, vt;
    de.setAttribute('data-shm-dir', rt >= rf ? 'fwd' : 'back');
    busy = true;
    de.classList.add('shm-vt');
    var done = function () { busy = false; de.classList.remove('shm-vt'); };
    try {
      vt = D.startViewTransition(function () {
        var t0 = Date.now();
        fn();
        if (Date.now() - t0 > 300 && vt && vt.skipTransition) { try { vt.skipTransition(); } catch (e) {} return; }
        settle();
      });
      vt.finished.then(done, done);
      /* an aborted transition (resize, rotate) rejects .ready: swallow it, the route already ran */
      if (vt.ready) vt.ready.then(null, function () {});
      if (vt.updateCallbackDone) vt.updateCallbackDone.then(null, function () {});
    } catch (e) { done(); fn(); }
  }

  /* MO-11: within 80 ms keep only the longest; stop calls pass */
  if (H1) {
    try {
      var nav = navigator, orig = nav.vibrate;
      if (typeof orig === 'function' && !orig._shm) {
        var lastAt = 0, lastLen = 0;
        var total = function (p) {
          if (typeof p === 'number') return p;
          var s = 0; for (var i = 0; p && i < p.length; i++) s += (+p[i] || 0);
          return s;
        };
        var wrap = function (p) {
          var len = total(p), now = Date.now();
          if (!len) { lastAt = 0; lastLen = 0; return orig.call(nav, p); }
          if (now - lastAt < 80 && len <= lastLen) return true;
          lastAt = now; lastLen = len;
          return orig.call(nav, p);
        };
        wrap._shm = 1;
        nav.vibrate = wrap;
      }
    } catch (e) { /* locked navigator: as today */ }
  }

  var API = { still: still, pop: pop, burst: burst, count: count, stagger: stagger, haptic: haptic };
  if (VT && D.startViewTransition) API.route = route;
  W.SHGMotion = API;

  if (V2) {
    /* seat pick: after grid.onclick (06-results.js), which buzzed */
    D.addEventListener('click', function (e) {
      var t = e.target, b = t && t.closest ? t.closest('.seat,.sx-seat') : null;
      if (!b || !b.classList.contains('sel')) return;
      var pair = b.closest('.berth-pair'), list = pair ? pair.querySelectorAll('.sel') : [b];
      for (var i = 0; i < list.length; i++) pop(list[i]);
    });
    /* the check draws (07-checkout .confirm-anim): burst once per PNR */
    var burstSeen = {};
    D.addEventListener('animationstart', function (e) {
      if (e.animationName !== 'ckCircle' || !e.target || !e.target.closest) return;
      var ck = e.target.closest('.confirm-checkmark'); if (!ck) return;
      var host = ck.closest('[data-pnr]'), key = host ? host.getAttribute('data-pnr') : '';
      if (key && burstSeen[key]) return;
      if (key) burstSeen[key] = 1;
      burst(ck);
    }, true);
    stagger(D.getElementById('resultsList'), '.bus-card:not(.skel-card)', function (el) {
      var d = ''; try { d = Flow.date || ''; } catch (e) {}
      return 'r' + (el.getAttribute('data-rid') || '') + '|' + (el.getAttribute('data-sid') || '') + '|' + d;
    });
    stagger(D.getElementById('myBody'), '.mybk-card', function (el) {
      var b = el.querySelector('.mybk-head b'); return b ? 'm' + b.textContent : '';
    });
  }
  if (CNT) countAll();
})();
