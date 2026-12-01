/* =====================================================================
 *  speed1 (owner 1 Dec 2026) — the service worker's code cache survives a
 *  deploy.
 *
 *      node tests/speed1-sw-cache-test.js
 *
 *  sw.js is loaded into a stubbed worker global (same idea as
 *  tests/offline-ticket-test.js - the php -S dev server cannot answer the
 *  304s this is about) and its real install / activate / fetch handlers are
 *  driven directly. What must hold:
 *    - install stores the files the SERVER names (api/asset-map.php), not a
 *      second copy under the build stamp; no answer = the stamped list;
 *    - a URL that is already stored is not asked for again;
 *    - a file under a new build stamp is asked for with the ETag of the
 *      stored copy: 304 = the stored bytes move to the new URL, nothing is
 *      downloaded; 200 = the new bytes replace it;
 *    - activate keeps the code cache, deletes the old shell / tile caches,
 *      and removes only the copies the install replaced.
 * ===================================================================== */

'use strict';

const fs = require('fs');
const path = require('path');
const vm = require('vm');

let PASS = 0, FAIL = 0;
function check(label, ok, extra) {
  if (ok) { PASS++; console.log('  PASS  ' + label); }
  else { FAIL++; console.log('  FAIL  ' + label + (extra ? ' — ' + extra : '')); }
}

const ORIGIN = 'http://localhost:8899';
const abs = (u) => new URL(u, ORIGIN).href;

class Headers_ {
  constructor(init) { this.m = new Map(); if (init instanceof Headers_) init.m.forEach((v, k) => this.m.set(k, v)); else Object.keys(init || {}).forEach(k => this.m.set(k.toLowerCase(), String(init[k]))); }
  get(k) { const v = this.m.get(String(k).toLowerCase()); return v === undefined ? null : v; }
}
class Response_ {
  constructor(body, init) {
    init = init || {};
    this._body = body == null ? '' : body;
    this.status = init.status || 200;
    this.ok = this.status >= 200 && this.status < 300;
    this.headers = new Headers_(init.headers);
    this.url = init._url || '';
    this.type = 'basic';
  }
  clone() { const r = new Response_(this._body, { status: this.status, headers: this.headers, _url: this.url }); return r; }
  async blob() { return this._body; }
  async json() { return JSON.parse(this._body); }
  async text() { return String(this._body); }
}
class FakeCache {
  constructor() { this.map = new Map(); }
  _url(req) { return abs(typeof req === 'string' ? req : req.url); }
  async put(req, res) { const u = this._url(req); if (!res.url) res.url = u; this.map.set(u, res); }
  async match(req, opt) {
    const u = this._url(req);
    if (opt && opt.ignoreSearch) {
      const p = new URL(u).pathname;
      for (const [k, v] of this.map) { if (new URL(k).pathname === p) return v.clone(); }
      return undefined;
    }
    const hit = this.map.get(u);
    return hit ? hit.clone() : undefined;
  }
  async keys() { return [...this.map.keys()].map(u => ({ url: u })); }
  async delete(req) { return this.map.delete(this._url(req)); }
}
class FakeCaches {
  constructor() { this.stores = new Map(); }
  async open(name) { if (!this.stores.has(name)) this.stores.set(name, new FakeCache()); return this.stores.get(name); }
  async keys() { return [...this.stores.keys()]; }
  async delete(name) { return this.stores.delete(name); }
}

/* A tiny "server": path -> { body, etag }. The asset map is what includes/assetpipe.php would answer. */
function makeServer(files, map) {
  const log = [];
  const fetchImpl = async (req, init) => {
    const url = abs(typeof req === 'string' ? req : req.url);
    const u = new URL(url);
    const inm = init && init.headers ? (init.headers['If-None-Match'] || null) : null;
    if (u.pathname === '/api/asset-map.php') {
      if (map === null) { log.push('MAP 500'); return new Response_('', { status: 500, _url: url }); }
      log.push('MAP 200');
      return new Response_(JSON.stringify({ ok: true, pipe: 'p1', map }), { status: 200, _url: url });
    }
    const f = files[u.pathname];
    if (!f) { log.push('404 ' + u.pathname); return new Response_('', { status: 404, _url: url }); }
    if (inm && inm === f.etag) { log.push('304 ' + u.pathname + u.search); return new Response_('', { status: 304, _url: url }); }
    log.push('200 ' + u.pathname + u.search);
    return new Response_(f.body, { status: 200, headers: { 'ETag': f.etag, 'Content-Type': 'text/javascript' }, _url: url });
  };
  return { fetchImpl, log };
}

function loadWorker(fetchImpl, caches, swSource) {
  const listeners = {};
  const self_ = {
    location: new URL(ORIGIN + '/sw.js'),
    addEventListener: (t, fn) => { listeners[t] = fn; },
    skipWaiting: async () => {},
    clients: { claim: async () => {}, matchAll: async () => [] },
    registration: {}
  };
  const sandbox = {
    self: self_, caches, fetch: fetchImpl,
    Response: Response_, Request: function (url) { return { url: abs(String(url)), method: 'GET' }; },
    URL, console, setTimeout, clearTimeout, AbortController
  };
  sandbox.globalThis = sandbox;
  vm.createContext(sandbox);
  vm.runInContext(swSource, sandbox, { filename: 'sw.js' });
  return { sandbox, listeners };
}
async function lifecycle(w, type) {
  const waits = [];
  w.listeners[type]({ waitUntil: p => waits.push(p) });
  await Promise.all(waits);
}
async function doFetch(w, url) {
  let responded = null; const waits = [];
  w.listeners.fetch({ request: { url: abs(url), method: 'GET', mode: 'no-cors', destination: 'script' }, respondWith: p => { responded = p; }, waitUntil: p => waits.push(p) });
  const res = responded ? await responded : null;
  await Promise.all(waits.map(p => p.catch(() => {})));
  return res;
}

/* sw.js with a small PRECACHE, so the test names every file it expects */
const real = fs.readFileSync(path.join(__dirname, '..', 'sw.js'), 'utf8');
function swWith(version, stamp) {
  let s = real.replace(/var VERSION = 'shg-v\d+';/, "var VERSION = '" + version + "';").replace(/var ASSET_VER = '[^']+';/, "var ASSET_VER = '" + stamp + "';");
  const a = s.indexOf('var PRECACHE = ['), b = s.indexOf('];', a);
  if (a < 0 || b < 0) throw new Error('PRECACHE not found in sw.js');
  return s.slice(0, a) + "var PRECACHE = [\n  '/assets/css/app.css?v=' + ASSET_VER,\n  '/assets/js/05-router.js?v=' + ASSET_VER,\n  '/assets/js/14-counter.js?v=' + ASSET_VER,\n  '/assets/img/logo.png?v=' + ASSET_VER,\n  '/offline.html'\n" + s.slice(b);
}

(async () => {
  console.log('\n=== speed1: the code cache survives a deploy ===\n');
  check('sw.js names the code cache without the VERSION', /var ASSET_CACHE = CACHE_NS \+ 'assets-p1';/.test(real));

  const caches = new FakeCaches();
  const files = {
    '/assets/m/aaaaaaaaaa-app.css': { body: 'CSS-A', etag: 'W/"css-a"' },
    '/assets/m/bbbbbbbbbb-05-router.js': { body: 'ROUTER-B', etag: 'W/"r-b"' },
    '/assets/js/14-counter.js': { body: 'COUNTER', etag: '"c-1"' },
    '/assets/img/logo.png': { body: 'LOGO', etag: '"l-1"' },
    '/offline.html': { body: 'OFF', etag: '"o-1"' },
    '/assets/img/extra.png': { body: 'EXTRA', etag: '"x-1"' }
  };
  const map1 = { '/assets/css/app.css': '/assets/m/aaaaaaaaaa-app.css?v=aaaaaaaaaa', '/assets/js/05-router.js': '/assets/m/bbbbbbbbbb-05-router.js?v=bbbbbbbbbb' };

  /* ---- deploy 1 (first install) ---- */
  let srv = makeServer(files, map1);
  let w = loadWorker(srv.fetchImpl, caches, swWith('shg-v500', '29990101a'));
  await lifecycle(w, 'install');
  await lifecycle(w, 'activate');
  const store = await caches.open('shg-assets-p1');
  const has = (u) => store.map.has(abs(u));
  check('install stores the content-named copies the server names', has('/assets/m/aaaaaaaaaa-app.css?v=aaaaaaaaaa') && has('/assets/m/bbbbbbbbbb-05-router.js?v=bbbbbbbbbb'));
  check('no second copy under the build stamp', !has('/assets/css/app.css?v=29990101a') && !has('/assets/js/05-router.js?v=29990101a'));
  check('files the server does not name keep their stamp (desk script, picture)', has('/assets/js/14-counter.js?v=29990101a') && has('/assets/img/logo.png?v=29990101a') && has('/offline.html'));
  /* the page loads one more picture through the worker */
  await doFetch(w, '/assets/img/extra.png?v=29990101a');
  check('a picture the page asks for is stored', has('/assets/img/extra.png?v=29990101a'));
  await store.put('/assets/m/9999999999-05-router.js?v=9999999999', new Response_('ROUTER-OLD', { headers: { ETag: 'W/"r-old"' } }));

  /* ---- deploy 2: only 05-router.js changed; every stamp moved ---- */
  files['/assets/m/cccccccccc-05-router.js'] = { body: 'ROUTER-C', etag: 'W/"r-c"' };
  const map2 = { '/assets/css/app.css': map1['/assets/css/app.css'], '/assets/js/05-router.js': '/assets/m/cccccccccc-05-router.js?v=cccccccccc' };
  srv = makeServer(files, map2);
  w = loadWorker(srv.fetchImpl, caches, swWith('shg-v501', '29990101b'));
  await (await caches.open('shg-shell-shg-v500')).put('/', new Response_('old shell'));
  await (await caches.open('shg-tickets-v1')).put('/t', new Response_('ticket'));
  /* the page reloads first (old worker gone in this harness: the new one answers) */
  const r1 = await doFetch(w, '/assets/m/aaaaaaaaaa-app.css?v=aaaaaaaaaa');
  check('an unchanged content-named file is served from the phone, no request', r1 && r1._body === 'CSS-A' && !srv.log.some(l => l.indexOf('app.css') >= 0), srv.log.join(' | '));
  const r2 = await doFetch(w, '/assets/img/extra.png?v=29990101b');
  check('a picture under the new stamp: asked with its ETag, answered 304, stored bytes reused', r2 && r2._body === 'EXTRA' && r2.status === 200 && srv.log.includes('304 /assets/img/extra.png?v=29990101b') && !srv.log.some(l => l.indexOf('200 /assets/img/extra.png') === 0), srv.log.join(' | '));
  check('the picture moved to its new URL, the old entry is gone', has('/assets/img/extra.png?v=29990101b') && !has('/assets/img/extra.png?v=29990101a'));
  await lifecycle(w, 'install');
  const dl = srv.log.filter(l => l.indexOf('200 /assets/') === 0 || l.indexOf('200 /offline') === 0);
  check('the new install downloads ONLY the changed script', dl.length === 1 && dl[0] === '200 /assets/m/cccccccccc-05-router.js?v=cccccccccc', dl.join(' | '));
  check('the desk script and the logo cost a 304 each', srv.log.includes('304 /assets/js/14-counter.js?v=29990101b') && srv.log.includes('304 /assets/img/logo.png?v=29990101b'), srv.log.join(' | '));
  await lifecycle(w, 'activate');
  const names = await caches.keys();
  check('activate keeps the code cache and the tickets, drops the old shell', names.includes('shg-assets-p1') && names.includes('shg-tickets-v1') && !names.includes('shg-shell-shg-v500'), names.join(','));
  check('the replaced script copies are removed', !has('/assets/m/bbbbbbbbbb-05-router.js?v=bbbbbbbbbb') && !has('/assets/m/9999999999-05-router.js?v=9999999999') && has('/assets/m/cccccccccc-05-router.js?v=cccccccccc'));
  check('everything of the current app is still there', has('/assets/m/aaaaaaaaaa-app.css?v=aaaaaaaaaa') && has('/assets/js/14-counter.js?v=29990101b') && has('/assets/img/logo.png?v=29990101b') && has('/offline.html') && has('/assets/img/extra.png?v=29990101b'));

  /* ---- deploy 3: the picture changed; the server cannot answer the map ---- */
  files['/assets/img/extra.png'] = { body: 'EXTRA-2', etag: '"x-2"' };
  files['/assets/css/app.css'] = { body: 'CSS-A-full', etag: 'W/"css-a"' };
  files['/assets/js/05-router.js'] = { body: 'ROUTER-C-full', etag: 'W/"r-c"' };
  srv = makeServer(files, null);
  w = loadWorker(srv.fetchImpl, caches, swWith('shg-v502', '29990101c'));
  const r3 = await doFetch(w, '/assets/img/extra.png?v=29990101c');
  check('a changed picture is downloaded and replaces the old one', r3 && r3._body === 'EXTRA-2' && has('/assets/img/extra.png?v=29990101c') && !has('/assets/img/extra.png?v=29990101b'));
  await lifecycle(w, 'install');
  check('no map from the server: the stamped list is stored, as before', has('/assets/css/app.css?v=29990101c') && has('/assets/js/05-router.js?v=29990101c'), srv.log.join(' | '));
  await lifecycle(w, 'activate');
  check('…and the content-named copies it replaced are removed', !has('/assets/m/aaaaaaaaaa-app.css?v=aaaaaaaaaa') && !has('/assets/m/cccccccccc-05-router.js?v=cccccccccc'));

  /* ---- a file with no ?v= can change under its name ---- */
  files['/assets/img/hand.webp'] = { body: 'HAND-1', etag: '"h-1"' };
  srv = makeServer(files, null);
  w = loadWorker(srv.fetchImpl, caches, swWith('shg-v502', '29990101c'));
  const h1 = await doFetch(w, '/assets/img/hand.webp');
  files['/assets/img/hand.webp'] = { body: 'HAND-2', etag: '"h-2"' };
  w = loadWorker(srv.fetchImpl, caches, swWith('shg-v502', '29990101c'));   // a later open (the worker restarted)
  const h2 = await doFetch(w, '/assets/img/hand.webp');
  const h3 = await doFetch(w, '/assets/img/hand.webp');
  check('an unstamped file: the stored copy answers at once, the new one is fetched behind it for the next open', h1._body === 'HAND-1' && h2._body === 'HAND-1' && h3._body === 'HAND-2', [h1._body, h2._body, h3._body].join(','));
  const before = srv.log.length;
  await doFetch(w, '/assets/img/hand.webp');
  check('…and it is not asked again within ten minutes', srv.log.length === before);
  const before2 = srv.log.length;
  await doFetch(w, '/assets/img/logo.png?v=29990101c');
  check('a stamped file that is stored is never asked again', srv.log.length === before2);

  /* ---- offline ---- */
  w = loadWorker(async () => { throw new Error('offline'); }, caches, swWith('shg-v502', '29990101c'));
  const r4 = await doFetch(w, '/assets/js/05-router.js?v=29990101c');
  check('offline: a stored file still answers', r4 && r4._body === 'ROUTER-C-full');
  const r5 = await doFetch(w, '/assets/js/never-seen.js?v=29990101c');
  check('offline: a file never stored is a network error, not a crash', r5 && (r5.status === 504 || r5.type === 'error' || r5.ok === false));

  console.log('\n  ' + PASS + ' passed, ' + FAIL + ' failed\n');
  process.exit(FAIL ? 1 : 0);
})().catch(e => { console.error(e); process.exit(1); });
