/* =====================================================================
   36-netkit.js - SHGNet, one place for network manners on cheap phones
   and bad 3G links (2 Dec 2026, wc1 NET-1; switch net_kit_on, public,
   default OFF).

   Switch off: this file returns at once and defines nothing, so every
   caller (they all test `window.SHGNet && SHGNet.on`) keeps its old path.

   Switch on:
     SHGNet.fetch(url, o)    fetch with a deadline (AbortController). A GET is
                             retried on no answer / timeout / 502 / 503 / 504 /
                             429, after 1 s then 3 s (+-30 % jitter) or what
                             Retry-After says (<= 20 s). POST / PUT / DELETE are
                             NEVER retried. Offline: waits for 'online' first
                             (at most 15 s), then tries anyway.
     SHGNet.getJSON(url, o)  GET -> parsed JSON (null when the answer is not
                             2xx). The deadline covers the body too (a stalled
                             body is retried like no answer), and a shared entry
                             is dropped after a hard ceiling whatever happens.
                             Identical GETs in flight share ONE request;
                             o.ttl (ms) also keeps the answer that long. Every
                             caller parses its own copy, so nobody can change
                             another caller's object.
     SHGNet.poll(fn, o)      a poller that sleeps while the tab is hidden or the
                             phone is offline, ticks once (0-2 s jitter) when it
                             comes back, doubles its gap on a failure (up to
                             o.maxBackoff, 2 min) and resets on success.
   It also wraps shgApi.get (02-config.js) from outside, so its callers gain
   retry + in-flight sharing without that file changing.
   ES5 syntax on purpose (old Android WebViews); no library.
   ===================================================================== */
(function () {
  'use strict';
  var st = (window.SHG_BOOT && window.SHG_BOOT.settings) || {};
  var v = st.net_kit_on;
  if (!(v === true || v === 1 || v === '1')) return;   // switch off: nothing changes
  if (typeof fetch !== 'function' || typeof Promise !== 'function') return;

  var RETRY_TEXT = 'नेटवर्क ढिलो छ — फेरि प्रयास गर्दैछौं · Retrying';
  var RETRY_STATUS = { 429: 1, 502: 1, 503: 1, 504: 1 };
  var NULL_BODY = { 101: 1, 204: 1, 205: 1, 304: 1 };
  var inflight = {}, memo = {};

  function sleep(ms) { return new Promise(function (r) { setTimeout(r, ms); }); }
  function jitter(ms) { return Math.round(ms * (0.7 + Math.random() * 0.6)); }

  /* Offline: wait for the 'online' event, but never longer than ms. */
  function whenOnline(ms) {
    if (navigator.onLine !== false) return Promise.resolve();
    return new Promise(function (done) {
      var t = setTimeout(fin, ms);
      function fin() { clearTimeout(t); window.removeEventListener('online', fin); done(); }
      window.addEventListener('online', fin);
    });
  }

  /* Retry-After in ms (seconds or an HTTP date); -1 when absent or unreadable. */
  function retryAfter(res) {
    var h = res && res.headers && res.headers.get ? res.headers.get('Retry-After') : null;
    if (!h) return -1;
    if (/^\s*\d+\s*$/.test(h)) return parseInt(h, 10) * 1000;
    var at = Date.parse(h);
    return isNaN(at) ? -1 : Math.max(0, at - Date.now());
  }

  /* One try with a hard deadline. read=true keeps the deadline armed until the
     whole body is in (a stalled body on 3G must not hang a shared request
     forever) and resolves {status, ok, headers, text} instead of a Response.
     The deadline is a race, so it also holds where AbortController is missing. */
  function once(url, init, ms, read) {
    var ctl = typeof AbortController === 'function' ? new AbortController() : null;
    var o = {}, k, timer = null;
    for (k in init) { if (Object.prototype.hasOwnProperty.call(init, k)) o[k] = init[k]; }
    if (ctl) o.signal = ctl.signal;
    var dead = new Promise(function (ok, no) {
      timer = setTimeout(function () {
        if (ctl) { try { ctl.abort(); } catch (x) {} }
        var e = new Error('timeout'); e.name = 'AbortError'; no(e);
      }, ms);
    });
    var work = fetch(url, o).then(function (res) {
      if (!read) return res;
      return res.text().then(function (text) {
        return { status: res.status, ok: res.ok, headers: res.headers, text: text };
      });
    });
    return Promise.race([work, dead]).then(function (r) { clearTimeout(timer); return r; },
      function (e) { clearTimeout(timer); throw e; });
  }

  /* fetch with a deadline; GET only: retry with backoff + jitter + Retry-After. */
  function netFetch(url, opt) {
    opt = opt || {};
    var method = String(opt.method || 'GET').toUpperCase();
    var ms = opt.timeout > 0 ? opt.timeout : 12000;
    var retries = method === 'GET' ? (opt.retries >= 0 ? opt.retries : 2) : 0;   // never re-send a write
    var budget = opt.budget > 0 ? opt.budget : 0;   // no NEW attempt after this many ms
    var t0 = Date.now();
    var init = { method: method, credentials: opt.credentials || 'same-origin' };
    if (opt.headers) init.headers = opt.headers;
    if (opt.body != null && method !== 'GET') init.body = opt.body;
    if (opt.cache) init.cache = opt.cache;

    function attempt(n) {
      var gate = method === 'GET' ? whenOnline(Math.min(ms, 15000)) : Promise.resolve();
      return gate.then(function () { return once(url, init, ms, opt.read === true); }).then(function (res) {
        if (!RETRY_STATUS[res.status] || n >= retries) return res;
        var wait = retryAfter(res);
        if (wait > 20000) return res;   // the server asked for a long pause: hand the answer back
        return again(n, wait, res);
      }, function (e) {
        if (n >= retries) throw e;
        return again(n, -1, null, e);
      });
    }
    function again(n, wait, res, err) {
      var ms2 = wait >= 0 ? wait + Math.round(Math.random() * 500) : jitter(1000 * Math.pow(3, n));
      if (budget && Date.now() - t0 + ms2 > budget) { if (res) return res; throw err; }
      try { window.dispatchEvent(new CustomEvent('shg:net-retry', { detail: { url: url, n: n + 1, text: RETRY_TEXT } })); } catch (x) {}
      return sleep(ms2).then(function () { return attempt(n + 1); });
    }
    return attempt(0);
  }

  /* One shared GET per key: resolves {status, ct, text} - text, not a parsed
     object, so each caller gets its own copy. */
  function shared(url, opt) {
    opt = opt || {};
    var key = url;
    var hit = memo[key];
    if (hit && Date.now() - hit.at < hit.ttl) return hit.p;
    if (inflight[key]) return inflight[key];
    var ms = opt.timeout > 0 ? opt.timeout : 12000;
    var tries = (opt.retries >= 0 ? opt.retries : 2) + 1;
    // read:true = the body is read inside each attempt's deadline (and a stall is retried)
    var p = netFetch(url, { timeout: ms, retries: opt.retries, budget: opt.budget, read: true, headers: opt.headers || { Accept: 'application/json' } })
      .then(function (r) {
        return { status: r.status, ok: r.ok, ct: (r.headers && r.headers.get && r.headers.get('Content-Type')) || '', text: r.text };
      });
    inflight[key] = p;
    var drop = function () { clearTimeout(cap); if (inflight[key] === p) delete inflight[key]; };
    // Belt and braces: whatever happens, this entry stops being shared after the
    // worst case (each try: online wait + deadline + longest pause), so a later
    // caller always gets a fresh request.
    var cap = setTimeout(drop, tries * (Math.min(ms, 15000) + ms + 21000));
    p.then(function (a) {
      drop();
      if (opt.ttl > 0 && a.ok) memo[key] = { p: p, at: Date.now(), ttl: opt.ttl };
    }, drop);
    return p;
  }

  function getJSON(url, opt) {
    return shared(url, opt).then(function (a) { return a.ok ? JSON.parse(a.text) : null; });
  }

  function poll(fn, opt) {
    opt = opt || {};
    var every = opt.every > 0 ? opt.every : 30000;
    var max = opt.maxBackoff > 0 ? opt.maxBackoff : 120000;
    var gap = every, timer = null, busy = false, stopped = false;
    function paused() { return document.hidden === true || navigator.onLine === false; }
    function plan(ms) {
      if (timer) { clearTimeout(timer); timer = null; }
      if (!stopped && !paused()) timer = setTimeout(tick, ms);
    }
    function tick() {
      timer = null;
      if (stopped || paused()) return;          // woken again by visibilitychange / online
      if (busy) { plan(gap); return; }
      busy = true;
      var p;
      try { p = Promise.resolve(fn()); } catch (e) { p = Promise.reject(e); }
      p.then(function () { busy = false; gap = every; plan(gap); },
        function () { busy = false; gap = Math.min(gap * 2, max); plan(gap); });
    }
    function wake() { if (!stopped && !paused() && !busy) plan(Math.round(Math.random() * 2000)); }
    document.addEventListener('visibilitychange', wake);
    window.addEventListener('online', wake);
    plan(opt.immediate === false ? every : 0);
    return {
      stop: function () {
        stopped = true;
        if (timer) clearTimeout(timer);
        document.removeEventListener('visibilitychange', wake);
        window.removeEventListener('online', wake);
      },
      now: function () { if (!busy) plan(0); }
    };
  }

  window.SHGNet = { on: true, fetch: netFetch, getJSON: getJSON, poll: poll, retryText: RETRY_TEXT };

  /* shgApi.get (02-config.js): same answer and the same error texts as before,
     plus GET retry and one request per path in flight. A fresh Response is
     built for every caller so shgApi._read parses its own copy. */
  try {
    if (typeof shgApi === 'undefined' || !shgApi || typeof shgApi.get !== 'function') return;
    if (typeof Response !== 'function') return;
    shgApi.get = function (path) {
      var api = shgApi;
      return shared(api.base() + path, { timeout: 25000, retries: 2, budget: 30000, headers: { Accept: 'application/json' } })
        .then(function (a) {
          var body = NULL_BODY[a.status] ? null : a.text;
          return api._read(new Response(body, { status: a.status, headers: { 'Content-Type': a.ct || 'application/json' } }));
        }, function (e) {
          if (e && e.name === 'AbortError') throw new Error(api._slow);
          if (e && e.name === 'TypeError') throw new Error(api._msg('apiOffline', 'Could not reach S Hari Global — check your internet and try again.'));
          throw e;
        });
    };
  } catch (e) {}
})();
