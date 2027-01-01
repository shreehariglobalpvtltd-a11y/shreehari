/* /pos/sw.js - keeps the ticket POS (/pos/) on this phone so it opens with no internet. Only these files, only
   GET; tickets, money and sign-in always go to the server. Raise V with every change under /pos/. */
var V = 'pos-28';
var FILES = ['/pos/index.html', '/pos/pos.css?v=17', '/pos/act.css?v=2', '/pos/pos.js?v=26', '/pos/qr.js?v=1', '/pos/link.js?v=4', '/pos/board.js?v=10', '/pos/act.js?v=9', '/pos/easy.js?v=12', '/assets/js/pos-printer.js?v=20261228a', '/pos/logo-bw.png', '/pos/icon-192.png', '/pos/icon-512.png', '/pos/manifest.webmanifest'];
self.addEventListener('install', function (e) {
  e.waitUntil(caches.open(V).then(function (c) { return c.addAll(FILES.map(function (f) { return new Request(f, { cache: 'reload' }); })); }).then(function () { return self.skipWaiting(); }));
});
self.addEventListener('activate', function (e) {
  e.waitUntil(caches.keys().then(function (k) { return Promise.all(k.filter(function (n) { return /^pos-/.test(n) && n !== V; }).map(function (n) { return caches.delete(n); })); }).then(function () { return self.clients.claim(); }));
});
self.addEventListener('fetch', function (e) {
  var u = new URL(e.request.url);
  if (e.request.method !== 'GET' || u.origin !== self.location.origin) return;
  var key = e.request.mode === 'navigate' && /^\/pos\/(index\.html)?$/.test(u.pathname) ? '/pos/index.html' : u.pathname + u.search;
  if (FILES.indexOf(key) < 0) return;
  e.respondWith(caches.open(V).then(function (c) { return c.match(key); }).then(function (r) { return r || fetch(e.request); }));
});
