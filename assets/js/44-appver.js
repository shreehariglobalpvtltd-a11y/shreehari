/* =====================================================================
 * tk1 (owner 5 Dec 2026): "pura app lai version update di rahana paros -
 * purano version na chalos, naya version aaos".
 *
 * A staff page left open all day (the counter's ticket screen, the app kept
 * in the phone's memory) kept running the code it was opened with. This
 * watcher asks the server which build is live (api/build.php, a few
 * bytes) when the screen comes back to the front, when the net returns and
 * every few minutes. A newer build -> the page loads itself again, on its
 * own, the moment nothing would be lost:
 *   - never while a sale is running or a ticket is on the screen (.ot),
 *   - never while a box holds something typed and not saved yet,
 *   - never while a dialog is open.
 * Until then an orange chip says "new version - tap"; a tap updates now.
 * One reload per build (sessionStorage), so it can never loop.
 *
 * Page side: window.SHG_BUILD = 'shg-vNNN' (admin_footer). ES5.
 * ===================================================================== */
(function (w, d) {
  'use strict';
  var MINE = String(w.SHG_BUILD || '');
  if (!/^shg-v\d+$/.test(MINE) || w.__shgAppVer) return;
  w.__shgAppVer = 1;

  var URL_ = '/api/build.php', EVERY = 4 * 60 * 1000, QUIET = 45 * 1000;
  var lastAsk = 0, asking = false, target = '', chip = null, waitTmr = 0, going = false;

  function num(v) { var m = /(\d+)$/.exec(String(v || '')); return m ? +m[1] : 0; }
  function ss(k, v) {
    try {
      if (v === undefined) return w.sessionStorage.getItem(k);
      w.sessionStorage.setItem(k, v);
    } catch (e) { /* private mode */ }
    return null;
  }

  /* what a box held just before the person first touched it (scripts fill dates, codes and saved
     choices on their own - that is not somebody's work). Only a box that was touched AND now holds
     something else counts as unsaved. */
  function val(e) {
    var t = (e.type || '').toLowerCase();
    if (t === 'checkbox' || t === 'radio') return e.checked ? '1' : '0';
    if (e.tagName === 'SELECT') return String(e.selectedIndex);
    return String(e.value || '');
  }
  function field(n) {
    while (n && n.nodeType === 1) {
      if (n.tagName === 'INPUT' || n.tagName === 'TEXTAREA' || n.tagName === 'SELECT') return n;
      if (n.tagName === 'LABEL') { return n.control || (n.htmlFor ? d.getElementById(n.htmlFor) : n.querySelector('input, textarea, select')); }
      n = n.parentNode;
    }
    return null;
  }
  function touch(ev) {
    try {
      var e = field(ev.target);
      if (e && typeof e.__av0 !== 'string') e.__av0 = val(e);
    } catch (x) { /* ignore */ }
  }
  ['focusin', 'pointerdown', 'touchstart', 'keydown'].forEach(function (n) {
    d.addEventListener(n, touch, { capture: true, passive: true });
  });
  /* something typed that a reload would wipe? */
  function dirty() {
    try {
      /* a ticket on the screen, a sale running, a dialog that is really showing (some sit in the page hidden) */
      var m = d.querySelectorAll('.ot.is-done, .ot-go.is-busy, dialog[open], .modal.open, .sheet.open, [aria-modal="true"]'), i, e, t;
      for (i = 0; i < m.length; i++) if (m[i].getClientRects().length) return true;
      var f = d.querySelectorAll('input, textarea, select');
      for (i = 0; i < f.length; i++) {
        e = f[i];
        if (e.disabled || e.readOnly || e.hasAttribute('data-appver-skip')) continue;
        t = (e.type || '').toLowerCase();
        if (t === 'hidden' || t === 'submit' || t === 'button' || t === 'reset' || t === 'image' || t === 'search') continue;
        if (t === 'file' || t === 'password') { if (e.value) return true; continue; }
        if (typeof e.__av0 === 'string' && val(e) !== e.__av0) return true;
      }
    } catch (x) { return false; }
    return false;
  }

  function go() {
    if (going) return;
    going = true;
    ss('shg:appver:went', target);
    showChip('🔄 नयाँ version खुल्दैछ… · Updating', true);
    var fin = function () { try { w.location.replace(w.location.href.split('#')[0] + w.location.hash); } catch (e) { w.location.reload(); } };
    /* let the new service worker in first (it brings the new offline files), but never wait on it */
    try {
      if (w.navigator.serviceWorker && w.navigator.serviceWorker.getRegistration) {
        w.navigator.serviceWorker.getRegistration().then(function (r) { if (r) { try { r.update(); } catch (e) { /* ignore */ } } }, function () { /* ignore */ });
      }
    } catch (e) { /* ignore */ }
    setTimeout(fin, 900);
  }

  function showChip(text, still) {
    try {
      if (!chip) {
        chip = d.createElement('button');
        chip.type = 'button'; chip.id = 'shgVerChip';
        chip.setAttribute('aria-live', 'polite');
        chip.style.cssText = 'position:fixed;left:50%;top:calc(10px + env(safe-area-inset-top,0px));transform:translateX(-50%);z-index:2147483000;'
          + 'max-width:calc(100vw - 24px);white-space:nowrap;overflow:hidden;text-overflow:ellipsis;'
          + 'background:#F07C1F;color:#fff;border:0;border-radius:999px;padding:11px 18px;'
          + 'font:800 15px/1.2 system-ui,-apple-system,"Segoe UI","Noto Sans Devanagari",sans-serif;'
          + 'box-shadow:0 8px 24px rgba(0,0,0,.28);cursor:pointer';
        chip.addEventListener('click', function () { go(); });
        (d.body || d.documentElement).appendChild(chip);
      }
      chip.textContent = text;
      chip.disabled = !!still;
    } catch (e) { /* no chip, the reload still happens */ }
  }

  function settle() {
    if (!target || going) return;
    if (ss('shg:appver:went') === target) return;   // already reloaded once for this build: never loop
    if (!dirty() && !d.hidden) { go(); return; }
    showChip('🆕 नयाँ version आयो — ट्याप गर्नुहोस् · Update');
    clearTimeout(waitTmr);
    waitTmr = setTimeout(settle, 15000);
  }

  function ask(force) {
    var now = Date.now();
    if (asking || going || (!force && now - lastAsk < QUIET)) return;
    if (w.navigator.onLine === false) return;
    asking = true; lastAsk = now;
    var done = function () { asking = false; };
    try {
      w.fetch(URL_, { cache: 'no-store', credentials: 'omit' }).then(function (r) { return r.ok ? r.json() : null; }).then(function (j) {
        done();
        var v = j && j.ok ? String(j.v || '') : '';
        /* only a NEWER build moves the page (a rollback or a half-finished deploy never yanks a desk) */
        if (/^shg-v\d+$/.test(v) && num(v) > num(MINE)) { target = v; settle(); }
      }, done);
    } catch (e) { done(); }
  }

  d.addEventListener('visibilitychange', function () { if (!d.hidden) { ask(false); if (target) settle(); } });
  w.addEventListener('focus', function () { ask(false); });
  w.addEventListener('online', function () { ask(true); });
  w.addEventListener('pageshow', function (e) { if (e && e.persisted) ask(true); });   // back-button copy of an old page
  setInterval(function () { if (!d.hidden) ask(false); }, EVERY);
  setTimeout(function () { ask(true); }, 8000);

  w.shgAppVer = { mine: MINE, check: function () { ask(true); }, pending: function () { return target; } };
}(window, document));
