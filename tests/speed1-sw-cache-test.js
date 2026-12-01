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
    if (f.fail) { log.push('ERR ' + u.pathname); throw new Error('no network'); }
    if (f.status) { log.push(f.status + ' ' + u.pathname); return new Response_('', { status: f.status, _url: url }); }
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
function swWith(version, stamp, list) {
  let s = real.replace(/var VERSION = 'shg-v\d+';/, "var VERSION = '" + version + "';").replace(/var ASSET_VER = '[^']+';/, "var ASSET_VER = '" + stamp + "';");
  const a = s.indexOf('var PRECACHE = ['), b = s.indexOf('];', a);
  if (a < 0 || b < 0) throw new Error('PRECACHE not found in sw.js');
  const body = list
    ? list.map(p => "  '" + p + "?v=' + ASSET_VER").join(',\n') + '\n'
    : "  '/assets/css/app.css?v=' + ASSET_VER,\n  '/assets/js/05-router.js?v=' + ASSET_VER,\n  '/assets/js/14-counter.js?v=' + ASSET_VER,\n  '/assets/img/logo.png?v=' + ASSET_VER,\n  '/offline.html'\n";
  return s.slice(0, a) + 'var PRECACHE = [\n' + body + s.slice(b);
}

/* speed2 (1 Dec 2026): 04-i18n.js is one file per page language plus packs fetched on demand -
   all of them one family for the worker's clean-up. Its own cache store, its own three deploys. */
async function languageFamily() {
  console.log('\n=== speed2: the language files are one family ===\n');
  const caches = new FakeCaches();
  const LIST = ['/assets/js/04-i18n.js', '/assets/js/05-router.js'];
  const f = h => ({
    ['/assets/m/' + h + '-04-i18n.ne.js']: { body: 'NE-PAGE-' + h, etag: 'W/"ne-' + h + '"' },
    ['/assets/m/' + h + '-04-i18n.hi.js']: { body: 'HI-PAGE-' + h, etag: 'W/"hi-' + h + '"' },
    ['/assets/m/' + h + '-04-i18n.pack-hi.js']: { body: 'HI-PACK-' + h, etag: 'W/"ph-' + h + '"' },
    ['/assets/m/' + h + '-04-i18n.pack-ne.js']: { body: 'NE-PACK-' + h, etag: 'W/"pn-' + h + '"' },
  });
  const files = Object.assign({ '/assets/m/rrrrrrrrrr-05-router.js': { body: 'ROUTER', etag: 'W/"r"' } }, f('1111111111'), f('2222222222'));
  delete files['/assets/m/rrrrrrrrrr-05-router.js'];
  files['/assets/m/aaaaaaaaaa-05-router.js'] = { body: 'ROUTER', etag: 'W/"r"' };
  const mapFor = (h, lang) => ({ '/assets/js/04-i18n.js': '/assets/m/' + h + '-04-i18n.' + lang + '.js?v=' + h, '/assets/js/05-router.js': '/assets/m/aaaaaaaaaa-05-router.js?v=aaaaaaaaaa' });
  const store = await caches.open('shg-assets-p1');
  const has = u => store.map.has(abs(u));

  /* deploy 1: a Nepali phone */
  let credentials = null;
  let srv = makeServer(files, mapFor('1111111111', 'ne'));
  const spy = async (req, init) => { const u = typeof req === 'string' ? req : req.url; if (String(u).indexOf('asset-map.php') >= 0) credentials = init && init.credentials; return srv.fetchImpl(req, init); };
  let w = loadWorker(spy, caches, swWith('shg-v600', '29990102a', LIST));
  await lifecycle(w, 'install'); await lifecycle(w, 'activate');
  check('the map is asked for with the cookies (shg_lang tells the server the language)', credentials === 'same-origin', String(credentials));
  check('install stores the page file of THIS phone only', has('/assets/m/1111111111-04-i18n.ne.js?v=1111111111') && !has('/assets/m/1111111111-04-i18n.hi.js?v=1111111111') && !has('/assets/m/1111111111-04-i18n.pack-hi.js?v=1111111111'));
  /* its user taps Hindi: the page fetches the pack through the worker */
  const pk = await doFetch(w, '/assets/m/1111111111-04-i18n.pack-hi.js?v=1111111111');
  check('a pack fetched on demand is stored', pk && pk._body === 'HI-PACK-1111111111' && has('/assets/m/1111111111-04-i18n.pack-hi.js?v=1111111111'));

  /* deploy 2: other files changed, 04-i18n.js did not; the phone is a Hindi phone now (cookie) */
  srv = makeServer(files, mapFor('1111111111', 'hi'));
  w = loadWorker(srv.fetchImpl, caches, swWith('shg-v601', '29990102b', LIST));
  await lifecycle(w, 'install'); await lifecycle(w, 'activate');
  check('same content, new worker: the pack it fetched is still there (offline language switch keeps working)', has('/assets/m/1111111111-04-i18n.pack-hi.js?v=1111111111'));
  check('…and both page files of the current content (Nepali from before, Hindi now)', has('/assets/m/1111111111-04-i18n.ne.js?v=1111111111') && has('/assets/m/1111111111-04-i18n.hi.js?v=1111111111'));

  /* a phone that came from speed1 still holds the whole, unsplit file of an older content */
  await store.put('/assets/m/0000000000-04-i18n.js?v=0000000000', new Response_('WHOLE-OLD', { headers: { ETag: 'W/"w0"' } }));

  /* deploy 3: 04-i18n.js changed */
  srv = makeServer(files, mapFor('2222222222', 'hi'));
  w = loadWorker(srv.fetchImpl, caches, swWith('shg-v602', '29990102c', LIST));
  await doFetch(w, '/assets/m/2222222222-04-i18n.pack-ne.js?v=2222222222');   // the new page already asked for a pack
  await lifecycle(w, 'install'); await lifecycle(w, 'activate');
  check('changed content: every file of the old content is removed (page files and pack)',
    !has('/assets/m/1111111111-04-i18n.ne.js?v=1111111111') && !has('/assets/m/1111111111-04-i18n.hi.js?v=1111111111') && !has('/assets/m/1111111111-04-i18n.pack-hi.js?v=1111111111'));
  check('…the new page file and the pack of the new content stay', has('/assets/m/2222222222-04-i18n.hi.js?v=2222222222') && has('/assets/m/2222222222-04-i18n.pack-ne.js?v=2222222222'));
  check('…and the unsplit file of an older content is removed as well (360 KB on every phone that had speed1)', !has('/assets/m/0000000000-04-i18n.js?v=0000000000'));
  check('…and the other script was never touched', has('/assets/m/aaaaaaaaaa-05-router.js?v=aaaaaaaaaa'));
}

/* speed2: the offline shell is stored only together with every script / stylesheet it names. */
async function shellAndItsCode() {
  console.log('\n=== speed2: the offline shell and its code are a pair ===\n');
  const caches = new FakeCaches();
  const pageFor = lang => '<html><head><link rel="stylesheet" href="/assets/m/cccccccccc-app.css?v=cccccccccc">'
    + '<script defer src="/assets/m/1111111111-04-i18n.' + lang + '.js?v=1111111111"></script>'
    + '<script defer src="/assets/js/18-journey.js?v=29990103a"></script></head><body>' + lang + '</body></html>';
  const files = {
    '/': { body: pageFor('ne'), etag: '"p1"' },
    '/assets/m/cccccccccc-app.css': { body: 'CSS', etag: 'W/"c"' },
    '/assets/m/1111111111-04-i18n.ne.js': { body: 'NE', etag: 'W/"n"' },
    '/assets/js/18-journey.js': { body: 'JOURNEY', etag: '"j"' },
  };
  const srv = makeServer(files, {});
  const w = loadWorker(srv.fetchImpl, caches, swWith('shg-v700', '29990103a', ['/assets/js/05-router.js']));
  const nav = async () => {
    let responded = null; const waits = [];
    w.listeners.fetch({ request: { url: abs('/'), method: 'GET', mode: 'navigate', destination: 'document' }, respondWith: p => { responded = p; }, waitUntil: p => waits.push(p) });
    const res = await responded; await Promise.all(waits.map(p => Promise.resolve(p).catch(() => {})));
    return res;
  };
  const shell = async () => { const c = await caches.open('shg-shell-shg-v700'); const r = c.map.get(abs('/')); return r ? r._body : null; };
  const assets = await caches.open('shg-assets-p1');
  const has = u => assets.map.has(abs(u));

  let r = await nav();
  check('the page is answered from the network', r && r._body === pageFor('ne'));
  check('it becomes the shell, and every script / stylesheet it names is stored with it (content-named and stamped)',
    (await shell()) === pageFor('ne') && has('/assets/m/1111111111-04-i18n.ne.js?v=1111111111') && has('/assets/m/cccccccccc-app.css?v=cccccccccc') && has('/assets/js/18-journey.js?v=29990103a'));

  /* the usual open: the same page again - nothing is asked, nothing is looked up file by file */
  let before = srv.log.length;
  assets.match = (orig => async function (req, opt) { assets.lookups = (assets.lookups || 0) + 1; return orig.call(assets, req, opt); })(assets.match);
  r = await nav();
  check('the same page again: no request for any file and no file-by-file look-up (cheap on every open)',
    srv.log.slice(before).filter(l => l.indexOf('/assets/') >= 0).length === 0 && (assets.lookups || 0) === 0 && (await shell()) === pageFor('ne'), 'lookups ' + assets.lookups);

  /* its user switched to Hindi: the next page names the Hindi file - and the signal is gone for it */
  files['/'] = { body: pageFor('hi'), etag: '"p2"' };
  files['/assets/m/1111111111-04-i18n.hi.js'] = { fail: true };
  r = await nav();
  check('a page naming a file that cannot be fetched now is shown, but does NOT replace the shell', r && r._body === pageFor('hi') && (await shell()) === pageFor('ne'), String(await shell()).slice(-30));
  check('…so an open with no signal still has a complete app (the old shell + its files)', has('/assets/m/1111111111-04-i18n.ne.js?v=1111111111'));
  files['/assets/m/1111111111-04-i18n.hi.js'] = { status: 503 };
  r = await nav();
  check('…the same while the server answers 503 for it', (await shell()) === pageFor('ne'));

  /* now the Hindi file can be fetched */
  files['/assets/m/1111111111-04-i18n.hi.js'] = { body: 'HI', etag: 'W/"h"' };
  before = srv.log.length;
  r = await nav();
  check('when it can be stored the page becomes the shell, together with that file', (await shell()) === pageFor('hi') && has('/assets/m/1111111111-04-i18n.hi.js?v=1111111111'));
  const asked = srv.log.slice(before).filter(l => l.indexOf('/assets/') >= 0);
  check('…and only the missing file was asked for', asked.length === 1 && asked[0].indexOf('04-i18n.hi.js') >= 0, asked.join(' | '));

  /* a page that names a file which does not exist (a typo in the template) must not freeze the shell for ever */
  const typo = pageFor('hi').replace('</head>', '<script defer src="/assets/js/no-such-file.js?v=29990103a"></script></head>');
  files['/'] = { body: typo, etag: '"p3"' };
  r = await nav();
  check('a 404 for one named file does not stop the page from becoming the shell', (await shell()) === typo);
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

  await languageFamily();
  await shellAndItsCode();

  console.log('\n  ' + PASS + ' passed, ' + FAIL + ' failed\n');
  process.exit(FAIL ? 1 : 0);
})().catch(e => { console.error(e); process.exit(1); });
