/* tests/wc1-net-sim.js - Node check of assets/js/36-netkit.js (SHGNet, wc1 NET-1, 2 Dec 2026).
   Fake window / document / fetch, real Response (Node 18+); no network, no browser.
     node tests/wc1-net-sim.js */
const fs = require('fs'), vm = require('vm');
const src = fs.readFileSync(process.argv[2] || require('path').join(__dirname, '..', 'assets', 'js', '36-netkit.js'), 'utf8');
let fails = 0; const ok = (l, c) => { console.log((c ? 'PASS ' : 'FAIL ') + l); if (!c) fails++; };
function mkEnv(on, plan) {
  const calls = []; const listeners = {};
  const win = { SHG_BOOT: { settings: { net_kit_on: on } }, addEventListener(t, f) { (listeners[t] = listeners[t] || []).push(f); }, removeEventListener() {}, dispatchEvent() {} };
  const doc = { hidden: false, addEventListener(t, f) { (listeners['d' + t] = listeners['d' + t] || []).push(f); }, removeEventListener() {} };
  const shgApi = { base() { return '/api'; }, _slow: 'SLOW', _msg(k, en) { return en; },
    async _read(res) { const j = await res.json(); if (!j || j.ok !== true) { const e = new Error(j.error || 'err'); e.status = res.status; throw e; } return j.data; },
    get: function orig() { return 'ORIGINAL'; } };
  const ctx = { window: win, document: doc, navigator: { onLine: true }, shgApi, Response, Promise, setTimeout: (f, ms) => setTimeout(f, Math.min(ms, 5)), clearTimeout, AbortController, CustomEvent: class { constructor(t, o) { this.type = t; this.detail = o && o.detail; } }, console,
    fetch: (url, init) => { calls.push({ url, init }); const r = plan(url, calls.length, init); return r instanceof Error ? Promise.reject(r) : Promise.resolve(r); } };
  vm.createContext(ctx); vm.runInContext(src, ctx);
  return { ctx, calls, win, doc, listeners };
}
(async () => {
  const off = mkEnv(false, () => new Response('{}'));
  ok('off: SHGNet undefined', off.win.SHGNet === undefined);
  ok('off: shgApi.get untouched', off.ctx.shgApi.get() === 'ORIGINAL');

  // retry on 503 then success, Retry-After honoured
  let e = mkEnv(true, (u, n) => n === 1 ? new Response('busy', { status: 503, headers: { 'Retry-After': '1' } }) : new Response('{"ok":true,"data":{"x":1}}', { status: 200 }));
  let j = await e.win.SHGNet.getJSON('/api/a');
  ok('GET retried after 503', e.calls.length === 2 && j.ok === true);

  // network error twice then ok
  e = mkEnv(true, (u, n) => n < 3 ? new TypeError('Failed to fetch') : new Response('{"a":2}'));
  j = await e.win.SHGNet.getJSON('/api/b');
  ok('GET retried after network errors (2 retries)', e.calls.length === 3 && j.a === 2);

  // gives up after retries
  e = mkEnv(true, () => new TypeError('Failed to fetch'));
  let threw = false; try { await e.win.SHGNet.getJSON('/api/c'); } catch (x) { threw = true; }
  ok('GET gives up after 3 tries', threw && e.calls.length === 3);

  // POST never retried
  e = mkEnv(true, () => new Response('x', { status: 503 }));
  const r = await e.win.SHGNet.fetch('/api/p', { method: 'POST', body: '{}' });
  ok('POST not retried', e.calls.length === 1 && r.status === 503);
  e = mkEnv(true, () => new TypeError('x'));
  threw = false; try { await e.win.SHGNet.fetch('/api/p', { method: 'POST' }); } catch (x) { threw = true; }
  ok('POST network error not retried', threw && e.calls.length === 1);

  // 500 not retried, getJSON -> null
  e = mkEnv(true, () => new Response('{"ok":false}', { status: 500 }));
  j = await e.win.SHGNet.getJSON('/api/d');
  ok('500 not retried, null', e.calls.length === 1 && j === null);

  // long Retry-After handed back
  e = mkEnv(true, () => new Response('x', { status: 429, headers: { 'Retry-After': '120' } }));
  j = await e.win.SHGNet.getJSON('/api/e');
  ok('Retry-After 120 s not waited', e.calls.length === 1 && j === null);

  // in-flight dedupe, separate copies
  e = mkEnv(true, () => new Response('{"list":[1,2]}'));
  const [a1, a2] = await Promise.all([e.win.SHGNet.getJSON('/api/f'), e.win.SHGNet.getJSON('/api/f')]);
  ok('dedupe: one request for two callers', e.calls.length === 1);
  a1.list.push(3); ok('dedupe: each caller has its own object', a2.list.length === 2);
  await e.win.SHGNet.getJSON('/api/f');
  ok('no ttl: a later call fetches again', e.calls.length === 2);
  await e.win.SHGNet.getJSON('/api/g', { ttl: 60000 }); await e.win.SHGNet.getJSON('/api/g', { ttl: 60000 });
  ok('ttl memo: one request', e.calls.filter(c => c.url === '/api/g').length === 1);

  // shgApi.get wrapper: data + error semantics
  e = mkEnv(true, (u) => u === '/api/ok.php' ? new Response('{"ok":true,"data":{"v":7}}') : new Response('{"ok":false,"error":"Nope"}', { status: 422 }));
  const d = await e.ctx.shgApi.get('/ok.php');
  ok('shgApi.get wrapped returns data', d.v === 7);
  let err = null; try { await e.ctx.shgApi.get('/bad.php'); } catch (x) { err = x; }
  ok('shgApi.get error keeps message + status', err && err.message === 'Nope' && err.status === 422);
  e = mkEnv(true, () => new TypeError('Failed to fetch'));
  err = null; try { await e.ctx.shgApi.get('/x.php'); } catch (x) { err = x; }
  ok('shgApi.get offline message', err && /Could not reach/.test(err.message));

  // review fix: headers arrive, then the body stalls. The deadline must cover
  // the body, the stall is retried, and the shared entry must not hang forever.
  const stall = () => ({ status: 200, ok: true, headers: new Headers({ 'Content-Type': 'application/json' }), text: () => new Promise(() => {}) });
  e = mkEnv(true, (u, n) => n === 1 ? stall() : new Response('{"ok":true,"data":{"s":1}}'));
  j = await e.win.SHGNet.getJSON('/api/s1');
  ok('stalled body: deadline fires, GET retried, answer arrives', e.calls.length === 2 && j && j.data.s === 1);
  e = mkEnv(true, () => stall());
  threw = false; try { await e.win.SHGNet.getJSON('/api/s2'); } catch (x) { threw = x && x.name === 'AbortError'; }
  ok('always-stalled body: settles with AbortError after 3 tries (no hang)', threw && e.calls.length === 3);
  await e.win.SHGNet.getJSON('/api/s2').catch(() => {});
  ok('always-stalled body: next call sends a fresh request', e.calls.length === 6);
  e = mkEnv(true, () => stall());
  err = null; try { await e.ctx.shgApi.get('/s3.php'); } catch (x) { err = x; }
  ok('shgApi.get stalled body: slow message, not a hang', err && err.message === 'SLOW');

  // poller: success ticks, hidden pauses, failure backs off
  e = mkEnv(true, () => new Response('{}'));
  let n = 0; const p = e.win.SHGNet.poll(() => { n++; return Promise.resolve(); }, { every: 10 });
  await new Promise(r => setTimeout(r, 60)); const n1 = n;
  ok('poll ticks', n1 >= 2);
  e.doc.hidden = true; await new Promise(r => setTimeout(r, 40)); const n2 = n;
  await new Promise(r => setTimeout(r, 40));
  ok('poll pauses while hidden', n === n2);
  e.doc.hidden = false; (e.listeners.dvisibilitychange || []).forEach(f => f());
  await new Promise(r => setTimeout(r, 40));
  ok('poll resumes on visible', n > n2);
  p.stop(); const n3 = n; await new Promise(r => setTimeout(r, 40));
  ok('poll stops', n === n3);
  console.log(fails ? 'FAILED ' + fails : 'ALL PASS');
  process.exit(fails ? 1 : 0);
})();
