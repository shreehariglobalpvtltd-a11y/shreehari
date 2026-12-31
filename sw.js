/* =====================================================================
 *  sw.js — S Hari Global offline service worker (navigator / PWA).
 *
 *  SAFE BY DESIGN — this controls the whole origin, so it is deliberately
 *  conservative:
 *    • /api/* and /admin/* and every non-GET request are NEVER touched
 *      (pure network passthrough) — booking, payments, admin and the
 *      per-session CSRF are never cached or served stale.
 *      (mg3-p5: on the staff door an /admin page that cannot reach the
 *      network at all gets a built-in "no internet" card - still nothing
 *      cached, the online answer is passed through untouched.)
 *    • The app document is NETWORK-FIRST: fresh (correct CSRF) whenever
 *      online, and only falls back to the last-good shell when offline.
 *    • Only static map assets — MapLibre's own tiles / glyphs / sprites /
 *      fonts and the MapLibre library itself — are CACHE-FIRST, with a
 *      hard size cap. That is the actual offline-navigation win.
 *    • Anything not explicitly matched is left as a normal network fetch.
 *
 *  Bump VERSION to invalidate old caches on the next deploy.
 * ===================================================================== */

var VERSION = 'shg-v405';   // ic1: any advance from Rs 500 in every form, the bank page opens from .in only
// var VERSION = 'shg-v404';   // fb1: fare book, new counter page, a counter's own offline berths
// var VERSION = 'shg-v385';   // app1226: Rs 500 advance in every form, office UPI box, crew pairing
// var VERSION = 'shg-v362';   // cb1: SHG Sahayak number menu (web widget + WhatsApp "0") + admin/chatbot.php
// var VERSION = 'shg-v360';   // tc1: one-tap ticket in the logo's colours (navy/blue + orange/yellow/red), ticket shows at once, counter closing time per town
// var VERSION = 'shg-v359';   // voice1: every spoken line prefers a female voice (voice-pick.js), softer pitch 1.1
// var VERSION = 'shg-v358';   // ob1b: GPS changes the direction only near a pickup (Delhi stays India -> Nepal)
// var VERSION = 'shg-v357';   // ob1: one-page ticket - GPS / time-zone direction + nearest pickup, pickup map QR + bank UPI QR + UPI apps, mantra on every ticket
// var VERSION = 'shg-v356';   // tk1: the ticket saves itself after a one-tap sale; open staff pages update themselves (api/build.php)
// var VERSION = 'shg-v355';   // sp3: cp1 home script out of the HTML (42-cphome.js), navigation preload, splash pictures on demand
// var VERSION = 'shg-v354';   // mg3-p5: the staff door shows a Nepali "no internet" card for /admin pages offline
// var VERSION = 'shg-v353';   // ot1c: the customer home opens on the same one-tap card + 📍 pickup chooser
// var VERSION = 'shg-v352';   // ot1: one-tap ticket card + the customer card adopts the AI's ♂/♀
// shg-v351   // g4b: the navigator page is always re-asked (no-cache)
// shg-v350   // map4: SHARI NAV opens offline (NAVPAGE_CACHE) + the driving notification tap (nav:1)
/* 13 Nov 2026 (owner: "two distinct apps"): the staff door (S Hari Manage,
   shreehariglobal.network) keeps its caches under its own names (shm-…), the
   customer app (S Hari Travel) under shg-…. The two were already apart - a
   cache belongs to one origin - this makes it visible and testable, and
   activate() below drops what the staff door once stored under the customer
   names. Only code caches move: the saved-ticket cache keeps its fixed name. */
var STAFF_DOOR = /(^|\.)shreehariglobal\.network$/.test(self.location.hostname);
var CACHE_NS = STAFF_DOOR ? 'shm-' : 'shg-';
/* mg3-p5 (5 Dec 2026, owner: "net gayo bhane Chrome ko dinosaur hoina, hamro Nepali card"): what a
   staff-door /admin page shows when the phone has no internet at all. A plain string built here -
   nothing is cached, so an online admin page is exactly as before (see the fetch handler). */
var OFFLINE_STAFF_HTML = '<!doctype html><html lang="ne"><head><meta charset="utf-8">' +
  '<meta name="viewport" content="width=device-width,initial-scale=1">' +
  '<meta name="theme-color" content="#0B1220"><title>इन्टरनेट छैन · No internet</title>' +
  '<style>html,body{margin:0;background:#0B1220;color:#fff}' +
  'body{font:16px/1.5 system-ui,-apple-system,"Segoe UI",Roboto,"Noto Sans Devanagari",sans-serif;' +
  'min-height:100vh;display:flex;flex-direction:column;align-items:center;justify-content:center;text-align:center;padding:24px;box-sizing:border-box}' +
  'h1{font-size:24px;margin:0 0 8px}p{margin:0 0 24px;color:#cdd6e6}' +
  'button{min-height:48px;min-width:200px;padding:0 24px;border:0;border-radius:24px;background:#F07C1F;color:#fff;font:inherit;font-weight:700;cursor:pointer}' +
  'a{display:inline-block;line-height:48px;min-height:48px;margin-top:12px;padding:0 16px;color:#9ec5ff;font-size:16px}</style></head>' +
  '<body><div style="font-size:48px" aria-hidden="true">📶</div>' +
  '<h1>इन्टरनेट छैन · No internet</h1>' +
  '<p>नेट आएपछि फेरि थिच्नुहोस् · Tap retry when online.</p>' +
  '<button type="button" onclick="location.reload()">फेरि · Retry</button>' +
  '<a href="/offline-desk.html">अफलाइन डेस्क · Offline desk</a></body></html>';
var SHELL_CACHE = CACHE_NS + 'shell-' + VERSION;
/* How long a returning visitor waits for a fresh document before the
   cached app shell opens instead (see the navigate handler).
   16 Nov 2026 (P2-5a): 3500 -> 1500 ms. On slow 3G a returning visitor now
   opens the cached shell of THIS same VERSION after 1.5 s; the network
   fetch keeps running and refreshes the cache for the next open. A first
   visit (no shell yet) still waits for the network. */
var SHELL_WAIT_MS = 1500;
var TILE_CACHE = CACHE_NS + 'tiles-' + VERSION;
/* speed1 (owner 1 Dec 2026: "speed ni gardeu"): the CODE cache is no longer
   dropped with every VERSION. It used to be 'assets-' + VERSION, so each
   deploy (13 on 1 Dec alone) made every phone download the whole ~0.9 MB
   bundle again although two or three files had changed. Now:
     - the page names each script / stylesheet by its CONTENT
       (/assets/m/<hash>-name.js, includes/assetpipe.php): an unchanged file
       keeps its URL and is simply found here;
     - a file still named by the build stamp (pictures, the font, the staff
       desk script) is asked for with If-None-Match when an older stamp of
       it is stored: "304 Not Modified" costs ~200 bytes instead of the file
       (fetchAsset below);
     - activate() removes only what was replaced (pruneAssets).
   An older worker (or a rollback to one) still deletes this cache by its own
   rule - it does not carry its VERSION - so it can never serve a stale app. */
var ASSET_CACHE = CACHE_NS + 'assets-p1';
var KEEP_KEY = '/__shg-precache-keep__';   // the URLs of the last install, kept inside ASSET_CACHE
var MAX_ASSETS = 400;                      // beyond this the oldest entries that are not part of the app shell go
var MAX_TILES = 1500; // cap on cached map assets (FIFO eviction)

/* The passenger's own ticket, kept for the border.
   DELIBERATELY NOT VERSION-SCOPED. Every other cache here is
   'shg-<kind>-' + VERSION so a deploy drops it — correct for code, fatal
   for this one: bumping VERSION the night before travel would silently
   delete the ticket the passenger is relying on. It is therefore a fixed
   name and is explicitly spared in activate() below. The stored object is
   a rendered PNG of an already-issued ticket, so it cannot go "stale" the
   way a JS bundle can; a reschedule re-issues under the same PNR and
   Ticket::reissue() unlinks the old render, so the next online fetch
   replaces it. */
var TICKET_CACHE = 'shg-tickets-v1';

/* 21 Nov 2026 (owner: "Nepalgunj office bata parking samma map offline ma
   herna milos"): the satellite / road pictures of our own places
   (uploads/locations/sat-*.jpg, route-*.jpg - the file name is a hash of
   the picture, so it never changes under one URL). Cache-first and, like
   the ticket, NOT version-scoped: a deploy must not wipe the map a counter
   relies on with no signal. Spared in activate() below.
   30 Nov 2026 (Map Wave 0 + crew1 merge): owner decision pending -
   map_satellite_on. While it is 1 (the default) the pictures are linked as
   before, so the cache keeps its name and phones keep their offline copies.
   Should the owner switch satellite off for good, move the name v1 -> v2
   here: activate() then deletes the copies phones still hold. */
var PLACES_CACHE = 'shg-places-v1';
/* map4 (3 Dec 2026): the last good /navigate.html, so SHARI NAV opens with no signal (its tiles
   and voice already live in its own caches). One entry; not tied to VERSION, so a deploy keeps it. */
var NAVPAGE_CACHE = 'shg-navpage-v1';
var NAVPAGE_WAIT_MS = 2500;  // a slow network after this long: open the kept copy, refresh it behind
var PLACE_PIC = /^\/uploads\/locations\/(sat|area|route|approach)-[0-9a-f]{16}\.jpg$/;
var TICKET_WAIT_MS = 4000;   // how long a fresh ticket may take before the saved copy answers
var MAX_TICKETS = 10;

/* Our own versioned JS/CSS. Every URL carries ?v=, so a cached entry can
   never go stale: a new build changes the URL and the old cache is dropped
   with the old VERSION. This is what makes a re-open feel instant — the
   ~1 MB of app code is read from disk instead of the network. */
var ASSET_VER = '20261226a';
var PRECACHE = [
  /* 16 Oct 2026 (owner, the logo): the full lockup WITH the ™ sign is now
     logo-tm.png (tools/make-logo-tm.php cuts it from logo.png). Neither is
     precached any more: no page loads them - the documents and the PDF read
     the file from disk on the server. */
  /* 8 Oct 2026: the 10 KB nav / home-hero logo */
  '/assets/img/logo-nav-tmw.png?v=' + ASSET_VER,
  /* 9 Oct 2026: emblem-only mark (tickets, footer) + the small push badge */
  '/assets/img/logo-mark-96h-tm.png?v=' + ASSET_VER,
  '/assets/img/badge-96.png?v=' + ASSET_VER,
  '/assets/css/app.css?v=' + ASSET_VER,
  '/assets/css/views.css?v=' + ASSET_VER,
  '/assets/css/premium.css?v=' + ASSET_VER,
  '/assets/css/ds.css?v=' + ASSET_VER,
  '/assets/css/redesign.css?v=' + ASSET_VER,
  /* 4 Oct 2026: homepage animation scenes (artwork itself is not precached) */
  '/assets/css/anim.css?v=' + ASSET_VER,
  '/assets/css/themes.css?v=' + ASSET_VER,
  '/assets/css/showcase.css?v=' + ASSET_VER,
  '/assets/css/homeinfo.css?v=' + ASSET_VER,
  '/assets/css/smartbook.css?v=' + ASSET_VER,
  /* 17 Oct 2026: the premium 3D layer (hero band + glass polish) */
  '/assets/css/premium3d.css?v=' + ASSET_VER,
  '/assets/js/28-hero3d.js?v=' + ASSET_VER,
  '/assets/js/29-scrollfx.js?v=' + ASSET_VER,
  '/assets/css/hyperos.css?v=' + ASSET_VER,
  '/assets/js/30-hyperos.js?v=' + ASSET_VER,
  /* 17 Oct 2026: the liquid layer (spring motion, colour drops, vibration pill) */
  '/assets/css/liquid.css?v=' + ASSET_VER,
  '/assets/js/31-liquid.js?v=' + ASSET_VER,
  '/assets/js/34-roles.js?v=' + ASSET_VER,
  '/assets/js/35-homehub.js?v=' + ASSET_VER,
  /* 2 Dec 2026 wc1: net kit, motion, voice reminders, offers strip (each inert until its switch is on) */
  '/assets/css/motion.css?v=' + ASSET_VER,
  '/assets/js/36-netkit.js?v=' + ASSET_VER,
  '/assets/js/37-motion.js?v=' + ASSET_VER,
  '/assets/js/voice-pick.js?v=' + ASSET_VER,   /* voice1: the female-voice chooser */
  '/assets/js/38-voice.js?v=' + ASSET_VER,
  '/assets/js/39-voice-remind.js?v=' + ASSET_VER,
  '/assets/js/40-promo.js?v=' + ASSET_VER,
  /* 10 Oct 2026: the HD visual pack styles (the artwork itself is NOT precached) */
  '/assets/css/hd.css?v=' + ASSET_VER,
  /* 10 Oct 2026: touch / compositor / TV / device-tier hygiene (right before depth.css) */
  '/assets/css/perf.css?v=' + ASSET_VER,
  /* 4 Oct 2026: pop-out depth + the AMOLED display (loads last, both apps) */
  '/assets/css/depth.css?v=' + ASSET_VER,
  /* 18 Oct 2026: surgical polish top-up (loads after depth.css) */
  '/assets/css/polish.css?v=' + ASSET_VER,
  '/assets/js/20-anim.js?v=' + ASSET_VER,
  '/assets/js/21-showcase.js?v=' + ASSET_VER,
  '/assets/js/22-routeline.js?v=' + ASSET_VER,
  '/assets/js/23-flags.js?v=' + ASSET_VER,
  '/assets/js/24-homeinfo.js?v=' + ASSET_VER,
  '/assets/js/24b-busline.js?v=' + ASSET_VER,
  '/assets/js/25-onboard.js?v=' + ASSET_VER,
  '/assets/js/26-codotp.js?v=' + ASSET_VER,
  '/assets/js/27-smartbook.js?v=' + ASSET_VER,
  '/assets/js/19-premium.js?v=' + ASSET_VER,
  /* sp3 (5 Dec 2026): the cp1 customer home, out of the inline HTML; the first deferred script */
  '/assets/js/42-cphome.js?v=' + ASSET_VER,
  '/assets/js/01-boot.js?v=' + ASSET_VER,
  '/assets/js/02-config.js?v=' + ASSET_VER,
  '/assets/js/03-accounts.js?v=' + ASSET_VER,
  '/assets/js/04-i18n.js?v=' + ASSET_VER,
  '/assets/js/05-router.js?v=' + ASSET_VER,
  '/assets/js/06-results.js?v=' + ASSET_VER,
  '/assets/js/07-checkout.js?v=' + ASSET_VER,
  '/assets/js/14-counter.js?v=' + ASSET_VER,
  '/assets/js/08-signin.js?v=' + ASSET_VER,

  '/assets/js/10-track.js?v=' + ASSET_VER,
  '/assets/js/11-pdf-ticket.js?v=' + ASSET_VER,

  '/assets/js/13-admin-routes.js?v=' + ASSET_VER,
  /* 22 Oct 2026: the old in-app navigator (15-nav.js, 26-navpro.js) is gone -
     every map link opens SHARI NAV, /navigate.html (its own offline caches). */
  /* 11 Sep 2026: trip companion + assistant + maps chunk, loaded on idle. */
  '/assets/js/16-lazy.js?v=' + ASSET_VER,
  /* 13 Sep 2026: PWA layer (install sheet, push, border card, split-pay,
     seat-fill chart) + the static page shown when even the shell is gone. */
  '/assets/js/17-pwa.js?v=' + ASSET_VER,
  '/assets/js/18-journey.js?v=' + ASSET_VER,
  '/assets/css/journey.css?v=' + ASSET_VER,
  '/assets/img/bus-side.svg?v=' + ASSET_VER,
  /* 20 Sep 2026: the brand face and the splash portrait, so the very
     first frame of a repeat visit needs no network at all. */
  '/assets/fonts/cinzel-latin.woff2?v=' + ASSET_VER,
  '/assets/img/ceo-sm.webp?v=' + ASSET_VER,
  '/offline.html',
  /* 19 Sep 2026: the counter's offline desk - must open with no signal. */
  '/offline-desk.html'
];

/* Cross-origin hosts whose GET responses are safe, static, cacheable map
   assets. Everything else cross-origin is intentionally absent → passthrough.
   30 Nov 2026 (Map Wave 0, #93): the topo raster host is gone - our maps
   are our own /navdata tiles (same origin, cached above). Part 2: the
   navigator's opt-in terrain tiles (AWS) are no longer kept on the phone
   either. Outside map hosts left: the zoomed-out planet tile every map
   still needs below our zoom 8 (until our own world map, #94), and the
   satellite imagery, which only navigate.html's Satellite / Hybrid map
   types ask for - and only while map_satellite_on is 1. */
var TILE_HOSTS = [
  'tiles.openfreemap.org',            // OpenFreeMap planet vector tiles, zoomed out below our zoom 8 (until #94)
  'server.arcgisonline.com',          // owner decision pending - map_satellite_on: Esri imagery (navigator Satellite / Hybrid, switch 1 only)
  'unpkg.com'                         // maplibre-gl.js + maplibre-gl.css (backup copy of our own vendor file)
];

self.addEventListener('install', function (event) {
  /* Warm the asset cache, one entry at a time so a single 404 can never
     fail the whole install (cache.addAll is all-or-nothing). */
  event.waitUntil((async function () {
    try {
      var cache = await caches.open(ASSET_CACHE);
      /* 4 Sep 2026: no more `cache:'reload'` — every URL here is versioned
         and served immutable, so the HTTP cache the page just filled is the
         right source. It used to download the whole bundle a second time on
         every first visit. */
      /* speed1 (1 Dec 2026): the list above is by build stamp; the page loads
         content-named copies. The server says which (api/asset-map.php) - no
         answer = the stamped list, as before. A URL already stored is not
         asked for again. */
      var map = await assetMap();
      var keep = [];
      await Promise.all(PRECACHE.map(function (u) {
        var named = map[u.split('?')[0]];
        var url = (typeof named === 'string' && named.indexOf('/assets/') === 0) ? named : u;
        keep.push(url);
        return warmAsset(cache, url).catch(function () {});
      }));
      try {
        await cache.put(KEEP_KEY, new Response(JSON.stringify(keep), { headers: { 'Content-Type': 'application/json' } }));
      } catch (e) {}
    } catch (e) {}
    try { await self.skipWaiting(); } catch (e) {}
  })());
});

self.addEventListener('activate', function (event) {
  event.waitUntil((async function () {
    /* sp3 (5 Dec 2026): navigation preload - the browser starts the page request while this worker
       is still waking up (a cold start costs 50-500 ms on a cheap phone); the navigate branches
       below answer with event.preloadResponse instead of a second fetch. */
    try { if (self.registration && self.registration.navigationPreload) await self.registration.navigationPreload.enable(); } catch (e) {}
    try {
      var keys = await caches.keys();
      await Promise.all(keys.map(function (k) {
        // drop our own older-version caches; leave anything else alone.
        // TICKET_CACHE is spared on purpose — see its declaration above.
        if (k === TICKET_CACHE) return null;
        if (k === PLACES_CACHE) return null;   // our places' map pictures, same reason
        if (k === NAVPAGE_CACHE) return null;  // map4: the navigator's offline page
        if (k === ASSET_CACHE) return null;    // speed1: the code cache survives a deploy (pruned below)
        // staff door: the code caches it held under the customer names before 13 Nov 2026
        if (STAFF_DOOR && /^shg-(shell|tiles|assets)-/.test(k)) return caches.delete(k);
        if ((k.indexOf('shg-') === 0 || k.indexOf('shm-') === 0) && k.indexOf(VERSION) === -1) return caches.delete(k);
        return null;
      }));
    } catch (e) {}
    try { await pruneAssets(); } catch (e) {}
    try { await self.clients.claim(); } catch (e) {}
  })());
});

/* ---- speed1 (1 Dec 2026): the code cache that survives a deploy ---- */

/* path -> the URL the page loads for it. {} when the server cannot say. */
async function assetMap() {
  try {
    var ctl = (typeof AbortController === 'function') ? new AbortController() : null;
    var timer = setTimeout(function () { try { if (ctl) ctl.abort(); } catch (e) {} }, 8000);
    /* speed2: with the cookies - shg_lang tells the server which language file this phone's page loads */
    var res = await fetch('/api/asset-map.php', { cache: 'no-store', credentials: 'same-origin', signal: ctl ? ctl.signal : undefined });
    clearTimeout(timer);
    if (!res || !res.ok) return {};
    var j = await res.json();
    return (j && j.ok && j.map && typeof j.map === 'object') ? j.map : {};
  } catch (e) { return {}; }
}

/* Store one asset unless it is already here. */
async function warmAsset(cache, url) {
  var req = new Request(url);
  var hit = null;
  try { hit = await cache.match(req); } catch (e) {}
  if (hit) return;
  await fetchAsset(cache, req);
}

/* The same file under another ?v= (an older build stamp), if we hold one. */
async function siblingOf(cache, req) {
  try {
    var u = new URL(req.url);
    if (!u.search) return null;
    var old = await cache.match(req, { ignoreSearch: true });
    if (!old || !old.url || old.url === req.url || old.status !== 200) return null;
    if (new URL(old.url).pathname !== u.pathname) return null;
    return old;
  } catch (e) { return null; }
}

/* Fetch an asset into the cache. When an older stamp of the SAME path is
   stored, ask with its ETag: an unchanged file answers 304 and the stored
   bytes are kept under the new URL - nothing is downloaded. Rejects only
   when the network does. */
async function fetchAsset(cache, req) {
  var old = await siblingOf(cache, req);
  var etag = old ? old.headers.get('ETag') : null;
  var res;
  if (old && etag) {
    try {
      res = await fetch(req.url, { headers: { 'If-None-Match': etag }, credentials: 'same-origin' });
    } catch (e) { res = null; }
    if (res && res.status === 304) {
      try {
        var fresh = new Response(await old.clone().blob(), { status: 200, statusText: 'OK', headers: old.headers });
        try { await cache.put(req, fresh.clone()); await cache.delete(old.url); } catch (e) {}
        return fresh;
      } catch (e) { res = null; }
    }
    if (res && res.ok) {
      try { await cache.put(req, res.clone()); await cache.delete(old.url); } catch (e) {}
      return res;
    }
    if (res && res.status !== 304) return res;   // 404 / 5xx: the caller sees it as it is
  }
  res = await fetch(req);
  if (res && res.ok) {
    try { await cache.put(req, res.clone()); } catch (e) {}
    if (old) { try { await cache.delete(old.url); } catch (e) {} }
  }
  return res;
}

/* speed2 (1 Dec 2026): the offline shell and its code are kept as a pair.
   The page names its scripts and stylesheets by content, and 04-i18n.js by
   the phone's language - so a page fetched in the background (the 1.5 s race
   lost, the old shell shown) can name a file no page has loaded yet: the
   Hindi language file right after its user switched from Nepali, or any
   changed script after a deploy. Stored as the shell without that file, the
   next open with no signal would be a dead page. So: every script and
   stylesheet the new page names is stored first (already here = nothing is
   asked), and only then the page replaces the shell; if one cannot be had
   now, the old shell - which still matches what is stored - stays. A page
   that cannot be read at all is stored as before. */
var SHELL_CODE_KEY = '/__shg-shell-code__';   // the list of files the stored shell names, kept beside it
async function storeShell(shellCache, res) {
  var keep = res.clone();
  var urls = [];
  try {
    var html = await res.text();
    var seen = {}, m, re = /(?:src|href)="(\/assets\/[A-Za-z0-9_.\/\-]+\.(?:js|css)\?v=[A-Za-z0-9]+)"/g;
    while ((m = re.exec(html))) { if (!seen[m[1]]) { seen[m[1]] = 1; urls.push(m[1]); } }
  } catch (e) { urls = null; }
  var list = urls ? urls.join('\n') : '';
  if (urls && urls.length) {
    /* The usual open: the page names exactly the files the stored shell names - they were stored
       with it, so nothing is looked up (review, 1 Dec: ~100 cache reads during first paint on every
       open were too much for a slow phone). Only a page with another list is checked file by file. */
    var same = false;
    try { var was = await shellCache.match(SHELL_CODE_KEY); same = !!was && (await was.text()) === list; } catch (e) {}
    if (!same) {
      try {
        var assets = await caches.open(ASSET_CACHE);
        for (var i = 0; i < urls.length; i++) {
          var req = new Request(urls[i]);
          if (await assets.match(req)) continue;
          var got = await fetchAsset(assets, req);        // rejects when there is no network
          if (!got || got.status >= 500) return;          // not to be had now: the old shell stays
          /* a 404 is the page's own fault and the same with a signal - it must not freeze the shell for ever */
        }
      } catch (e) { return; }
    }
  }
  try {
    await shellCache.put('/', keep);
    if (urls && urls.length) await shellCache.put(SHELL_CODE_KEY, new Response(list));
  } catch (e) {}
}

/* A stored file whose URL carries no ?v= (a picture named by hand, a vendor
   file) may have been replaced on the server. Ask again - at most once in
   ten minutes per URL, with the ETag, so "unchanged" is a 304 - and store
   the new bytes for the next open. Never throws. */
var UNSTAMPED_SEEN = {};
async function refreshUnstamped(cache, req, hit) {
  try {
    var now = Date.now();
    if (UNSTAMPED_SEEN[req.url] && now - UNSTAMPED_SEEN[req.url] < 600000) return;
    UNSTAMPED_SEEN[req.url] = now;
    var etag = hit && hit.headers ? hit.headers.get('ETag') : null;
    var res = await fetch(req.url, etag ? { headers: { 'If-None-Match': etag }, credentials: 'same-origin' } : { cache: 'no-cache', credentials: 'same-origin' });
    if (res && res.ok) { await cache.put(req, res.clone()); }
  } catch (e) {}
}

/* After a new worker took over: drop the copies its install replaced (the
   same script under an older content name or stamp), and keep the cache
   bounded - never by removing a file of the current app shell. */
async function pruneAssets() {
  var cache = await caches.open(ASSET_CACHE);
  var keepRes = await cache.match(KEEP_KEY);
  if (!keepRes) return;
  var keep = [];
  try { keep = await keepRes.json(); } catch (e) { return; }
  if (!Array.isArray(keep) || !keep.length) return;
  /* speed2: 04-i18n.js is sent as one file per language (04-i18n.ne.js …) plus
     packs fetched on demand (04-i18n.pack-hi.js): all of them are "04-i18n.js".
     A member of the family with the CURRENT content name stays (a pack this
     phone fetched); one with an older content name was replaced. */
  var nameOf = function (pathname) {
    var m = /^\/assets\/m\/[0-9a-f]{10}-(.+)$/.exec(pathname);
    var n = m ? m[1] : pathname;                // the content name is not part of "which file is this"
    return n.replace(/^\/assets\/(js|css)\//, '').replace(/^04-i18n\.(?:en|hi|ne|pack-hi|pack-ne)\.js$/, '04-i18n.js');
  };
  var hashOf = function (pathname) {
    var m = /^\/assets\/m\/([0-9a-f]{10})-/.exec(pathname);
    return m ? m[1] : '';
  };
  var keepUrl = {}, keepName = {}, keepHash = {};
  keep.forEach(function (u) {
    try { var a = new URL(u, self.location.origin); keepUrl[a.pathname + a.search] = 1; keepName[nameOf(a.pathname)] = 1; keepHash[nameOf(a.pathname)] = hashOf(a.pathname); } catch (e) {}
  });
  var keys = await cache.keys();
  var rest = [];
  for (var i = 0; i < keys.length; i++) {
    var u = new URL(keys[i].url);
    var id = u.pathname + u.search;
    if (u.pathname === KEEP_KEY || keepUrl[id]) continue;
    var isCode = /^\/assets\/(m|js|css)\//.test(u.pathname);
    var name = nameOf(u.pathname);
    if (isCode && keepName[name]) {
      /* the same content under another name of its family (a language pack fetched on demand): it is current */
      if (keepHash[name] && hashOf(u.pathname) === keepHash[name]) continue;
      await cache.delete(keys[i]);              // replaced by the copy the new install stored
      continue;
    }
    rest.push(keys[i]);
  }
  var over = (keys.length - MAX_ASSETS);
  for (var k = 0; k < rest.length && over > 0; k++, over--) { await cache.delete(rest[k]); }
}

/* FIFO-trim a cache to a maximum number of entries (Cache API preserves
   insertion order, so the first keys are the oldest). */
async function trimCache(name, max) {
  try {
    var c = await caches.open(name);
    var keys = await c.keys();
    if (keys.length > max) {
      for (var i = 0; i < keys.length - max; i++) { await c.delete(keys[i]); }
    }
  } catch (e) {}
}

/* Is this the passenger's ticket IMAGE? Not the PDF, not the invoice. */
function isTicketImage(url) {
  return url.pathname === '/download-ticket.php' && url.searchParams.has('img') && !url.searchParams.has('dup');
}

/* Cache key for a ticket, with the HMAC download key stripped.
   Ticket::downloadToken() is derived from APP_KEY, so if that is ever
   rotated every stored URL would miss and the passenger would silently
   lose their offline ticket. Keying on the PNR alone keeps one entry per
   ticket no matter which link it arrived through (WhatsApp, email, the
   app's own button all carry different query orders). */
function ticketKey(url) {
  var pnr = (url.searchParams.get('pnr') || '').toUpperCase();
  return new Request(url.origin + '/download-ticket.php?pnr=' + encodeURIComponent(pnr) + '&img=1');
}

/* The static offline fallback, precached with the assets (13 Sep 2026):
   what a phone with no network AND no cached shell sees - it reads the
   tickets already saved in this browser instead of the browser's dinosaur. */
async function offlinePage() {
  try {
    var c = await caches.open(ASSET_CACHE);
    return (await c.match('/offline.html')) || null;
  } catch (e) { return null; }
}
function netError() {
  try { if (typeof Response.error === 'function') return Response.error(); } catch (e) {}
  return new Response('', { status: 504, statusText: 'offline' });
}
/* 8 Oct 2026 (D3-19): when CacheStorage itself is broken (a corrupted cache
   backend throws on caches.open / match), every cache-first branch below
   falls back to the plain network instead of rejecting respondWith - the
   page loads styled, just without the offline copy. */
async function plainNetwork(req) {
  try { return await fetch(req); } catch (e) { return netError(); }
}

self.addEventListener('fetch', function (event) {
  var req = event.request;
  if (req.method !== 'GET') return; // never intercept POST/PUT/etc.

  /* sp3 (5 Dec 2026): navigation preload. For a page navigation the browser has already sent the
     request (activate enabled it); netFetch(req) answers with that response and only fetches again
     when there is none. Every navigation also keeps the worker alive until the preload settles, so
     a branch that does not use it never cancels it half-way (console warning). */
  var preload = (req.mode === 'navigate' && event.preloadResponse) ? Promise.resolve(event.preloadResponse).catch(function () { return undefined; }) : null;
  if (preload) { try { event.waitUntil(preload); } catch (e) {} }
  var netFetch = function (r) {
    if (!preload || r !== req) return fetch(r);
    return preload.then(function (p) { return p || fetch(r); });
  };

  var url;
  try { url = new URL(req.url); } catch (e) { return; }

  /* The passenger's own ticket image — the ONE carve-out from the
     never-cache rule below, and it is deliberately narrow:
       - same origin, exactly /download-ticket.php, and only with ?img=
       - the PDF and the invoice are untouched and stay passthrough
     Rationale: the stated use case is a border post with no data. Without
     this the app falls back to buildTicketCanvas(), which redraws the OLD
     client-side design from localStorage — so the passenger presents a
     ticket that does not match the one the office issued and WhatsApp'd.
     A mismatched ticket at an international border is worse than none.

     Cache-first, because at the border there is no network to revalidate
     against; when there IS a network the response is refreshed in the
     background so a reissue propagates. */
  /* Network first (19 Sep 2026, owner: 'seat / name / number change garepachhi
     ni ticket puranai aunchha'): cache-first showed the pre-edit ticket on the
     first open after a correction. Online, the fresh render wins and refreshes
     the saved copy; the saved copy answers only when the network fails or is
     slower than TICKET_WAIT_MS (the border with no data still works). */
  if (url.origin === self.location.origin && isTicketImage(url)) {
    event.respondWith((async function () {
      var cache;
      try { cache = await caches.open(TICKET_CACHE); } catch (e) {
        try { return await netFetch(req); } catch (e2) { return new Response('', { status: 504, statusText: 'offline' }); }
      }
      var key   = ticketKey(url);
      var net   = netFetch(req).then(async function (res) {
        if (res && res.ok && (res.headers.get('content-type') || '').indexOf('image/') === 0) {
          try { await cache.put(key, res.clone()); } catch (e) {}
          await trimCache(TICKET_CACHE, MAX_TICKETS);
        } else if (res && (res.status === 403 || res.status === 410)) {
          /* 1 Oct 2026: the server says this ticket is not (or no longer)
             valid - cancelled, rejected, voided. The saved copy must not be
             shown at the gate, so it is dropped here. */
          try { await cache.delete(key); } catch (e) {}
        }
        return res;
      });
      var hit = null;
      try { hit = await cache.match(key); } catch (e) { hit = null; }
      if (!hit) {
        try { return await net; }
        catch (e) { return new Response('', { status: 504, statusText: 'offline' }); }
      }
      event.waitUntil(net.catch(function () {}));
      var slow = new Promise(function (r) { setTimeout(function () { r(null); }, TICKET_WAIT_MS); });
      try {
        var res = await Promise.race([net, slow]);
        // A definite 403/410 (voided / not confirmed) outranks the saved copy.
        return (res && (res.ok || res.status === 403 || res.status === 410)) ? res : hit;
      } catch (e) {
        return hit;
      }
    })());
    return;
  }

  // Our places' map pictures → cache-first in PLACES_CACHE (offline at the counter).
  if (url.origin === self.location.origin && PLACE_PIC.test(url.pathname)) {
    event.respondWith((async function () {
      var cache, hit;
      try { cache = await caches.open(PLACES_CACHE); hit = await cache.match(url.pathname); } catch (e) { return plainNetwork(req); }
      if (hit) return hit;
      try {
        var res = await netFetch(req);
        if (res && res.ok) { try { await cache.put(url.pathname, res.clone()); } catch (e) {} }
        return res;
      } catch (e) {
        return netError();
      }
    })());
    return;
  }

  /* 25 Dec 2026: the counter portals (/counter, /counter/<town>) are a staff page on BOTH hosts - the same
     "no internet" card, and never the customer app's saved shell. */
  var COUNTER_DOOR = url.origin === self.location.origin && /^\/counter(\/|$)/.test(url.pathname);
  if (COUNTER_DOOR && req.mode === 'navigate') {
    event.respondWith(netFetch(req).catch(function () {
      return new Response(OFFLINE_STAFF_HTML, { status: 503, statusText: 'offline', headers: { 'Content-Type': 'text/html; charset=utf-8', 'Cache-Control': 'no-store' } });
    }));
    return;
  }
  /* mg3-p5: a staff-door /admin PAGE (a navigation, nothing else) with no network at all gets the
     Nepali "no internet" card instead of the browser's own error page. Online the network answer is
     returned untouched and nothing is stored; fetches, scripts and the customer door are unchanged. */
  if (STAFF_DOOR && req.mode === 'navigate' && url.origin === self.location.origin && url.pathname.indexOf('/admin') === 0) {
    event.respondWith(netFetch(req).catch(function () {
      return new Response(OFFLINE_STAFF_HTML, { status: 503, statusText: 'offline', headers: { 'Content-Type': 'text/html; charset=utf-8', 'Cache-Control': 'no-store' } });
    }));
    return;
  }

  // Booking / admin / API surface — pure passthrough, never cached.
  if (url.origin === self.location.origin &&
      (url.pathname.indexOf('/api/') === 0 ||
       url.pathname.indexOf('/admin') === 0 ||
       COUNTER_DOOR ||
       url.pathname.indexOf('/download-ticket') === 0 ||
       url.pathname.indexOf('/invoice') === 0 ||
       url.pathname.indexOf('/uploads') === 0)) {
    /* sp3: a page navigation here (a ticket PDF link, the customer-domain /admin) uses the preload
       the browser already sent - still never cached; everything else stays a pure passthrough */
    if (preload) event.respondWith(netFetch(req));
    return;
  }

  // Our own versioned app code → cache-first. Safe because the ?v= in the
  // URL changes on every build, so a cached copy is never the wrong build.
  if (url.origin === self.location.origin && url.pathname.indexOf('/assets/') === 0) {
    event.respondWith((async function () {
      var cache, hit;
      try { cache = await caches.open(ASSET_CACHE); hit = await cache.match(req); } catch (e) { return plainNetwork(req); }
      if (hit) {
        /* speed1: a URL with no ?v= can change under its name, and this cache
           is no longer emptied by a deploy - look again, in the background */
        if (!url.searchParams.has('v')) { try { event.waitUntil(refreshUnstamped(cache, req, hit)); } catch (e) {} }
        return hit;
      }
      /* speed1 (1 Dec 2026): a new build stamp on an unchanged file costs a
         304, not a download - fetchAsset above. */
      try {
        return await fetchAsset(cache, req);
      } catch (e) {
        return netError();
      }
    })());
    return;
  }

  /* 5 Oct 2026 — SHARI NAV data from our own server (/navdata/): tiles,
     fonts and icons never change under the same URL → cache-first in the
     tile cache (so a route seen once also works with no signal); the style
     and coverage files are refreshed from the network when there is one. */
  if (url.origin === self.location.origin && url.pathname.indexOf('/navdata/') === 0) {
    var navStatic = /^\/navdata\/(tiles|fonts|sprites)\//.test(url.pathname);
    event.respondWith((async function () {
      var cache, hit;
      try { cache = await caches.open(TILE_CACHE); hit = await cache.match(req); } catch (e) { return plainNetwork(req); }
      /* Map Wave 0 review: a host with no /navdata of its own answers the app's HTML with a
         200 (the staff domain did) - that is never kept, nor served from an older copy */
      var isPage = function (r) { return /text\/html/i.test((r && r.headers && r.headers.get('content-type')) || ''); };
      if (hit && navStatic && !isPage(hit)) return hit;
      try {
        var res = await fetch(req);
        if (res && res.status === 200 && !isPage(res)) {
          try { await cache.put(req, res.clone()); } catch (e) {}
          if (navStatic) trimCache(TILE_CACHE, MAX_TILES);
        }
        return res;
      } catch (e) {
        return hit && !isPage(hit) ? hit : netError();
      }
    })());
    return;
  }

  // Static map assets (cross-origin) → cache-first, capped.
  if (TILE_HOSTS.indexOf(url.hostname) !== -1) {
    event.respondWith((async function () {
      var cache, hit;
      try { cache = await caches.open(TILE_CACHE); hit = await cache.match(req); } catch (e) { return plainNetwork(req); }
      if (hit) return hit;
      try {
        var res = await fetch(req);
        if (res && (res.ok || res.type === 'opaque')) {
          try { await cache.put(req, res.clone()); } catch (e) {}
          trimCache(TILE_CACHE, MAX_TILES);
        }
        return res;
      } catch (e) {
        return hit || netError();
      }
    })());
    return;
  }

  /* The offline desk (19 Sep 2026): fresh from the network when there is one,
     the precached copy when there is not. It is the one page whose whole job
     is to open with no signal, so it must never fall through to a net error. */
  if (url.origin === self.location.origin && url.pathname === '/offline-desk.html') {
    event.respondWith(netFetch(req).catch(function () {
      return caches.open(ASSET_CACHE).then(function (c) { return c.match('/offline-desk.html'); })
        .then(function (r) { return r || netError(); });
    }));
    return;
  }

  /* map4 (3 Dec 2026, owner: "offline ni chalos"): SHARI NAV itself opens with no signal.
     /navigate.html (any ?to=... query) is network-first; each good answer is kept under the one
     key '/navigate.html'. No network, an error, or silence past NAVPAGE_WAIT_MS on a kept copy =
     the kept copy opens and the fetch keeps going to refresh it. A first visit still waits. */
  if (url.origin === self.location.origin && url.pathname === '/navigate.html' && req.method === 'GET') {
    event.respondWith((async function () {
      var cache = null, hit = null;
      try { cache = await caches.open(NAVPAGE_CACHE); hit = await cache.match('/navigate.html'); } catch (e) {}
      /* g4b: 'no-cache' = always ask the server (an ETag answer, 304, costs ~200 bytes) - the page
         carries no Cache-Control, so a browser could otherwise keep an old copy after a deploy */
      /* sp3: not the navigation preload - that one may come from the HTTP cache (g4b: always ask the server) */
      var net = fetch(req, { cache: 'no-cache' }).then(function (res) {
        var html = res && /text\/html/i.test((res.headers && res.headers.get('content-type')) || '');
        if (cache && res && res.status === 200 && res.type === 'basic' && html) {
          try { event.waitUntil(cache.put('/navigate.html', res.clone()).catch(function () {})); } catch (e) {}
        }
        return res;
      });
      if (!hit) {
        try { return await net; }
        catch (e0) { var off = await offlinePage(); if (off) return off; return netError(); }
      }
      var timer;
      var slow = new Promise(function (resolve) { timer = setTimeout(function () { resolve('slow'); }, NAVPAGE_WAIT_MS); });
      var won = await Promise.race([net.then(function (r) { return r; }, function () { return 'error'; }), slow]);
      clearTimeout(timer);
      if (won === 'slow' || won === 'error' || !won || won.status >= 500) {
        try { event.waitUntil(net.catch(function () {})); } catch (e) {}
        return hit;
      }
      return won;
    })());
    return;
  }

  // Same-origin document / SPA navigation → network-first, cache fallback.
  if (req.mode === 'navigate' ||
      (url.origin === self.location.origin && req.destination === 'document')) {
    /* Only the app itself is the "shell". This used to store EVERY navigated
       document under '/', so after opening verify-ticket.php or
       agent-signup.php an offline start of the app rendered that page
       instead (perf pass, 11 Sep 2026). */
    /* 12 Nov 2026: the staff door (.network) is its own app - its "/" is the
       lock screen, never the customer shell. */
    var isShell = url.origin === self.location.origin &&
                  !/(^|\.)shreehariglobal\.network$/.test(self.location.hostname) &&
                  (url.pathname === '/' || url.pathname === '/index.php');
    event.respondWith((async function () {
      var cache = null;
      try { cache = await caches.open(SHELL_CACHE); } catch (e) {}
      /* ?counter=1 is staff-only and needs the signed-in page — never race it
         against the stored anonymous shell (it would open without counter mode). */
      var isCounter = url.searchParams.has('counter');
      var shellPromise = (isShell && cache && !isCounter) ? cache.match('/').catch(function () { return null; }) : Promise.resolve(null);
      var netPromise = netFetch(req).then(function (res) {
        /* Oct 2026: never keep a personalised page (signed-in customer or
           staff — index.php marks it X-SHG-Personal) as the offline shell. */
        var personal = res && res.headers && res.headers.get('X-SHG-Personal') === '1';
        if (isShell && cache && res && res.ok && res.type !== 'opaqueredirect' && !personal) {
          /* speed2: the shell is kept only together with the code it names - storeShell() below */
          try { event.waitUntil(storeShell(cache, res.clone())); } catch (e) {}
        } else if (isShell && cache && res && res.ok && personal && res.headers.get('X-SHG-Staff') !== '1') {
          /* app1226: a signed-in passenger had no saved page after an update (theirs is never kept), so every open waited
             for the network. Keep the plain page once, asked for without cookies - nothing personal is stored. */
          try {
            event.waitUntil(cache.match('/').then(function (have) {
              if (have) return null;
              return fetch('/', { credentials: 'omit', cache: 'no-store' }).then(function (r2) {
                return r2 && r2.ok && r2.headers.get('X-SHG-Personal') !== '1' ? storeShell(cache, r2) : null;
              });
            }).catch(function () {}));
          } catch (e) {}
        }
        return res;
      });
      /* Network-first, but not network-ONLY: on a slow border-town 3G the
         document used to be the one thing every open waited on, even
         though the whole bundle was already on disk. If the network has not
         answered within SHELL_WAIT_MS and a last-good shell exists, open on
         the shell now; the fetch above keeps running and refreshes the
         cache for the next open. A first visit (no shell) still waits. */
      try {
        var shell = await shellPromise;
        if (!shell) {
          try { return await netPromise; }
          catch (e0) {
            if (isShell) { var off = await offlinePage(); if (off) return off; }
            throw e0;
          }
        }
        var timer;
        var timeout = new Promise(function (resolve) {
          timer = setTimeout(function () { resolve('timeout'); }, SHELL_WAIT_MS);
        });
        var winner = await Promise.race([
          netPromise.then(function (r) { return r; }, function () { return 'error'; }),
          timeout
        ]);
        clearTimeout(timer);
        if (winner === 'timeout' || winner === 'error') {
          event.waitUntil(netPromise.catch(function () {}));
          return shell;
        }
        /* A 5xx mid-deploy (php-fpm reload, opcache window) used to paint the
           nginx error page over an app that was fully cached. */
        if (winner && winner.status >= 500) return shell;
        return winner;
      } catch (e) {
        try {
          var shell2 = cache ? await cache.match('/') : null;
          return shell2 || (cache ? await cache.match(req) : null) || (isShell ? await offlinePage() : null) || netError();
        } catch (e3) { return netError(); }
      }
    })());
    return;
  }

  // Everything else → default network passthrough (no respondWith).
});

/* The page can ask the worker to pre-download a batch of tile URLs so a
   planned route works fully offline. Bounded + best-effort; failures are
   swallowed so a flaky tile never blocks the rest. */
self.addEventListener('message', function (event) {
  var data = event.data || {};
  /* Auto-update: the page asks the freshly-installed worker to take over
     right now instead of waiting for every tab to close. Paired with
     clients.claim() in activate and a controllerchange reload on the page,
     this is what makes a new deploy reach an already-open app on its own. */
  if (data.type === 'shg-skip-waiting') {
    self.skipWaiting();
    return;
  }
  if (data.type === 'shg-prefetch' && Array.isArray(data.urls)) {
    event.waitUntil((async function () {
      var cache = await caches.open(TILE_CACHE);
      var done = 0, urls = data.urls;
      for (var i = 0; i < urls.length; i++) {
        try {
          var existing = await cache.match(urls[i]);
          if (!existing) {
            var r = await fetch(urls[i]);
            if (r && (r.ok || r.type === 'opaque')) { await cache.put(urls[i], r.clone()); }
          }
        } catch (e) {}
        done++;
      }
      await trimCache(TILE_CACHE, Math.max(MAX_TILES, urls.length + 200));
      try {
        var list = await self.clients.matchAll();
        list.forEach(function (c) { c.postMessage({ type: 'shg-prefetch-done', count: done, total: urls.length }); });
      } catch (e) {}
    })());
  } else if (data.type === 'shg-clear-tiles') {
    event.waitUntil(caches.delete(TILE_CACHE).catch(function () {}));

  /* Store one ticket for offline use. Population is message-driven ONLY —
     the fetch handler above caches what it is asked for, but nothing walks
     the network opportunistically. That matters on a shared office or
     counter device, where silently hoarding every ticket that passed
     through the browser would be a privacy problem. The page asks, once,
     for the ticket it just confirmed. */
  } else if (data.type === 'shg-cache-ticket' && typeof data.pnr === 'string' && data.pnr) {
    event.waitUntil((async function () {
      try {
        var u = new URL('/download-ticket.php', self.location.origin);
        u.searchParams.set('pnr', data.pnr);
        u.searchParams.set('img', '1');
        u.searchParams.set('view', '1');
        if (data.k) { u.searchParams.set('k', data.k); }

        var res = await fetch(u.toString(), { credentials: 'same-origin' });
        // Only a real image is worth keeping: an HTML error page or the
        // keyless 302 into #/my would otherwise be cached AS the ticket.
        var ok = res && res.ok &&
                 (res.headers.get('content-type') || '').indexOf('image/') === 0;
        if (ok) {
          var cache = await caches.open(TICKET_CACHE);
          await cache.put(ticketKey(u), res.clone());
          await trimCache(TICKET_CACHE, MAX_TICKETS);
        }
        var list = await self.clients.matchAll();
        list.forEach(function (c) {
          c.postMessage({ type: 'shg-ticket-cached', pnr: data.pnr, ok: !!ok });
        });
      } catch (e) {}
    })());

  /* Signing out on a shared device must not leave the last passenger's
     ticket readable by the next one. */
  } else if (data.type === 'shg-clear-tickets') {
    event.waitUntil(caches.delete(TICKET_CACHE).catch(function () {}));
  }
});

/* =====================================================================
 *  WEB PUSH (13 Sep 2026) - delay alerts, reminders, "ticket ready".
 *  The payload is JSON encrypted by includes/webpush.php: {title, body,
 *  url, tag, icon, badge, lang}. A tap focuses the open app (and routes it
 *  to the ticket) or opens a new window on it. pushsubscriptionchange
 *  re-registers a rotated endpoint with the server so a phone never goes
 *  silently quiet. Everything is guarded: a worker running where push is
 *  absent (the test harness, an old WebView) just never fires these.
 * ===================================================================== */
self.addEventListener('push', function (event) {
  var data = {};
  try { data = event.data ? (event.data.json() || {}) : {}; }
  catch (e) { try { data = { body: event.data ? event.data.text() : '' }; } catch (e2) { data = {}; } }
  if (!self.registration || typeof self.registration.showNotification !== 'function') return;
  var title = data.title || 'S Hari Global';
  var opts = {
    body: data.body || '',
    icon: data.icon || '/assets/img/icon-192.png',
    badge: data.badge || '/assets/img/badge-96.png',
    tag: data.tag || 'shg',
    renotify: !!data.tag,
    lang: data.lang || 'ne',
    data: { url: data.url || '/#/my' },
    vibrate: [120, 60, 120]
  };
  /* fx1 (26 Nov 2026): the staff "new ticket" ring (includes/alertbus.php). Every field below is
     OPTIONAL - a payload without them (every older push) builds exactly the options above.
     requireInteraction keeps it on screen until tapped, actions = Seen / Open, the longer
     vibrate is the "phone call" buzz, alertId + ackToken let Seen work with no page open. */
  try {
    if (data.requireInteraction === true) { opts.requireInteraction = true; }
    if (typeof data.renotify === 'boolean') { opts.renotify = data.renotify && !!opts.tag; }
    if (Array.isArray(data.vibrate) && data.vibrate.length) {
      opts.vibrate = data.vibrate.slice(0, 16).map(function (n) { return Math.max(0, Math.min(5000, parseInt(n, 10) || 0)); });
    }
    if (data.silent === true) { opts.silent = true; delete opts.vibrate; }
    if (Array.isArray(data.actions)) {
      var acts = [];
      for (var ai = 0; ai < data.actions.length && acts.length < 2; ai++) {
        var a = data.actions[ai];
        if (a && typeof a.action === 'string' && typeof a.title === 'string' && a.action && a.title) {
          acts.push({ action: a.action.slice(0, 20), title: a.title.slice(0, 40) });
        }
      }
      if (acts.length) { opts.actions = acts; }
    }
    if (data.alertId && typeof data.ackUrl === 'string' && typeof data.ackToken === 'string') {
      opts.data.alertId = data.alertId;
      opts.data.adminId = data.adminId || 0;
      opts.data.ackUrl = data.ackUrl;
      opts.data.ackToken = data.ackToken;
      opts.data.ackAll = data.ackAll ? 1 : 0;
    }
    /* journey1 (owner 30 Nov): a big picture under the text - only this site's own /uploads/ or
       /assets/ files (a real halt / office photo), never another site's address. */
    if (typeof data.image === 'string' && data.image) {
      var im = data.image, base = self.location.origin;
      if (im.indexOf(base + '/') === 0) { im = im.slice(base.length); }
      if (/^\/(uploads|assets)\/[A-Za-z0-9_\-\/.]+$/.test(im) && im.indexOf('..') === -1) { opts.image = im; }
    }
    /* ops3 (owner 1 Dec): "your bus in ~1 hour" alarm - the pickup map rides as a second button
       (Google Maps only, https), so an elderly passenger finds the stop in one tap */
    if (data.alarm && typeof data.mapUrl === 'string' && /^https:\/\/www\.google\.com\/maps\//.test(data.mapUrl)) {
      opts.data.mapUrl = data.mapUrl;
      opts.actions = (opts.actions || []).slice(0, 1).concat([{ action: 'map', title: '📍 नक्सा · Map' }]);
      opts.requireInteraction = true;
    }
  } catch (e) {}
  /* wc1 VR2 (2 Dec 2026): the "बोल्ने सहायक" voice. The event name rides in the notification (for the
     tap) and every push is also handed to the open windows, so an open app can SAY it at once.
     A worker cannot speak itself (no speech in a service worker); nobody listening = no change. */
  try {
    if (data.event) { opts.data.ev = String(data.event).slice(0, 40); }
    if (data.bookingId) { opts.data.bookingId = parseInt(data.bookingId, 10) || 0; }
  } catch (e) {}
  var shown = self.registration.showNotification(title, opts);
  event.waitUntil(shown.then(function () { return shgVoiceTell(data, title, opts); }, function () { return shgVoiceTell(data, title, opts); }));
});

/* wc1 VR2: one message to every open window of this site - read by assets/js/39-voice-remind.js and
   assets/js/admin-voice.js only (17-pwa.js listens for 'shg-open' alone). Never throws. */
function shgVoiceTell(data, title, opts) {
  try {
    return self.clients.matchAll({ type: 'window', includeUncontrolled: true }).then(function (list) {
      var msg = {
        type: 'shg-push', event: String(data.event || '').slice(0, 40), bookingId: parseInt(data.bookingId, 10) || 0,
        tag: String(opts.tag || ''), title: String(title || '').slice(0, 160), body: String(opts.body || '').slice(0, 300),
        lang: String(opts.lang || ''), alarm: !!data.alarm, ring: !!data.ring, loud: !!data.loud,
        alertId: data.alertId || 0, pnr4: String(data.pnr4 || '').slice(0, 4), silent: data.silent === true
      };
      for (var i = 0; i < list.length; i++) { try { list[i].postMessage(msg); } catch (e) {} }
    }).catch(function () {});
  } catch (e) { return Promise.resolve(); }
}

self.addEventListener('notificationclick', function (event) {
  var nd = (event.notification && event.notification.data) || {};
  try { event.notification.close(); } catch (e) {}
  var url = nd.url || '/#/my';
  /* fx1: a ring notification. "Seen" (or any tap) tells the server, which stops the ring on every
     phone and panel. Only ever posts to this site's own /api/alert-ack.php. */
  var ack = null;
  if (nd.alertId && typeof nd.ackUrl === 'string' && nd.ackUrl.indexOf('/api/alert-ack.php') === 0 && nd.ackToken) {
    ack = function () {
      return fetch('/api/alert-ack.php', {
        method: 'POST', credentials: 'same-origin',
        headers: { 'Content-Type': 'application/json' },
        body: JSON.stringify({ id: nd.alertId, admin: nd.adminId || 0, t: nd.ackToken, all: nd.ackAll ? 1 : 0 })
      }).catch(function () {});
    };
  }
  if (ack && event.action === 'seen') {
    event.waitUntil(ack());
    return;
  }
  /* journey1 (owner 30 Nov): the big "हेर्नुहोस् · Open" button of a journey notice is a tap -
     it falls through to the same path below (focus the app on the track page, or open it). */
  if (event.action === 'open') { /* same as a plain tap */ }
  /* map4 (3 Dec 2026): the navigator's driving notification (assets/nav/nav-g4.js, tag shg-nav).
     "Stop" tells the navigator window to end the drive; a tap brings that window back (never
     another window of the site), or opens the navigator when none is open. */
  if (nd.nav === 1) {
    event.waitUntil((async function () {
      try {
        var nw = await self.clients.matchAll({ type: 'window', includeUncontrolled: true }), mine = null;
        for (var n = 0; n < nw.length; n++) {
          try { if (new URL(nw[n].url).pathname === '/navigate.html') { mine = nw[n]; break; } } catch (e) {}
        }
        if (event.action === 'navstop') { if (mine) { try { mine.postMessage({ type: 'shg-nav-stop' }); } catch (e) {} } return; }
        if (mine && 'focus' in mine) { await mine.focus(); return; }
        if (self.clients.openWindow) { await self.clients.openWindow('/navigate.html'); }
      } catch (e) {}
    })());
    return;
  }
  /* ops3: the alarm's "📍 नक्सा · Map" button opens the pickup pin in Google Maps */
  if (event.action === 'map' && typeof nd.mapUrl === 'string' && /^https:\/\/www\.google\.com\/maps\//.test(nd.mapUrl)) {
    event.waitUntil((async function () { try { if (self.clients.openWindow) { await self.clients.openWindow(nd.mapUrl); } } catch (e) {} })());
    return;
  }
  /* journey1: a track link on the OTHER public host (.in / .network) cannot be routed by this
     host's open window - open it directly. */
  if (!ack && typeof url === 'string' && /^https:\/\//.test(url) && url.indexOf(self.location.origin + '/') !== 0) {
    event.waitUntil((async function () { try { if (self.clients.openWindow) { await self.clients.openWindow(url); } } catch (e) {} })());
    return;
  }
  /* fx1: a staff link (/admin/...). The old path only focused whatever window was open and posted
     a message that no panel page listens for, so the tap never opened the ticket or the chat.
     It now opens the link itself with openWindow (a new tab on a computer, so a half-typed sale
     in the old tab is left alone). Customer links (everything else) keep the path below unchanged. */
  var staff = typeof url === 'string' && url.indexOf('/admin/') === 0;
  if (ack || staff) {
    event.waitUntil((async function () {
      try { if (ack) { await ack(); } } catch (e) {}
      try {
        if (staff && self.clients.openWindow) { await self.clients.openWindow(url); return; }
      } catch (e) {}
      try {
        var wins = await self.clients.matchAll({ type: 'window', includeUncontrolled: true });
        for (var w = 0; w < wins.length; w++) {
          if (wins[w].url && wins[w].url.indexOf(self.location.origin) === 0 && 'focus' in wins[w]) { await wins[w].focus(); return; }
        }
        if (self.clients.openWindow) { await self.clients.openWindow(url); }
      } catch (e) {}
    })());
    return;
  }
  event.waitUntil((async function () {
    try {
      var list = await self.clients.matchAll({ type: 'window', includeUncontrolled: true });
      for (var i = 0; i < list.length; i++) {
        var c = list[i];
        if (c.url && c.url.indexOf(self.location.origin) === 0) {
          /* wc1 VR2: + the event, so the voice can offer "🔊 सुन्नुहोस्" for the reminder just tapped */
          var om = { type: 'shg-open', url: url };
          if (nd.ev) {
            om.ev = nd.ev; om.bookingId = nd.bookingId || 0;
            om.title = (event.notification && event.notification.title) || ''; om.body = (event.notification && event.notification.body) || '';
          }
          try { c.postMessage(om); } catch (e) {}
          if ('focus' in c) { await c.focus(); }
          return;
        }
      }
      /* wc1 VR2: a NEW window has no tap of its own for speech - leave the tapped reminder (10 min) for its card */
      if (nd.ev) {
        try {
          var vc = await caches.open('shg-voice-tap-v1');
          await vc.put('/__voice_tap', new Response(JSON.stringify({ ev: nd.ev, bookingId: nd.bookingId || 0,
            title: (event.notification && event.notification.title) || '', body: (event.notification && event.notification.body) || '',
            at: Date.now() }), { headers: { 'Content-Type': 'application/json' } }));
        } catch (e) {}
      }
      if (self.clients.openWindow) { await self.clients.openWindow(url); }
    } catch (e) {}
  })());
});

self.addEventListener('pushsubscriptionchange', function (event) {
  event.waitUntil((async function () {
    try {
      var old  = event.oldSubscription || null;
      var opts = (old && old.options) || (event.newSubscription && event.newSubscription.options) || null;
      var sub  = event.newSubscription
        || (opts && self.registration && self.registration.pushManager ? await self.registration.pushManager.subscribe(opts) : null);
      if (!sub || !old) return;
      await fetch('/api/push.php', {
        method: 'POST', credentials: 'same-origin',
        headers: { 'Content-Type': 'application/json' },
        body: JSON.stringify({ action: 'resubscribe', oldEndpoint: old.endpoint, subscription: sub.toJSON() })
      });
    } catch (e) {}
  })());
});
