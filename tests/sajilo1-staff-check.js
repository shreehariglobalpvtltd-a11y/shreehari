/* tests/sajilo1-staff-check.js - sjb2 (3 Dec 2026): the staff screens on Session A's real SJ_HOME shape.
 *
 *   node tests/sajilo1-staff-check.js
 *
 * Loads assets/js/41-sajilo.js + 42-sajilo-staff.js (+ the lazy 42-sajilo-quick.js / 42-sajilo-driver.js) in node's vm
 * with a tiny DOM stub and checks:
 *  1. SHGSajilo.adapt() on A's payloads (docs/api-v2/examples/getHome.json data, hand-built office / counter / driver /
 *     guest payloads in HomeFeed's shape): tiles (4, hrefs that exist in admin/), wallet text by net sign, bus state by
 *     seats_left, todo (n > 0, labelled, tone), kpis (4, null -> "—"), more grouped in order, nav, search, driver mapping;
 *  2. the rev-1 shape (tiles / kpis / user) is kept;
 *  3. rendering: agent / admin / guest / quick / driver draw with no error, one .sj-cta (driver: ring + SOS, no CTA);
 *  3b. permission gate: viewer / support / accountant / scanner / official get only the tiles, nav, CTA and search
 *     whose page is in their `more` (RoleMenu, perm-filtered) - smartbook / search stand on bookings.php / quick-ticket.php;
 *  4. the loader finds script[src*="42-sajilo-staff.js"], appends the sibling with the same ?v=, mounts on load;
 *  5. ES5 lint (no =>, let, const, backticks, document.currentScript, innerHTML) and byte budgets (<= 15,360 each);
 *  6. quick in live mode (fetch stubbed): no browser total on step 2, `expect` on sell, 409 handling. */
'use strict';
var fs = require('fs'), path = require('path'), vm = require('vm');
var ROOT = path.join(__dirname, '..'), JS = path.join(ROOT, 'assets', 'js');
function rd(f) { return fs.readFileSync(path.join(JS, f), 'utf8'); }
var KIT = rd('41-sajilo.js'), FILES = ['42-sajilo-staff.js', '42-sajilo-quick.js', '42-sajilo-driver.js'], SRC = {};
FILES.forEach(function (f) { SRC[f] = rd(f); });
var pass = 0, fail = 0;
function check(name, ok, extra) {
  if (ok) { pass++; console.log('  PASS  ' + name); } else { fail++; console.log('  FAIL  ' + name + (extra !== undefined ? ' — ' + extra : '')); }
}
function eq(name, got, want) { check(name, JSON.stringify(got) === JSON.stringify(want), 'got ' + JSON.stringify(got) + ', want ' + JSON.stringify(want)); }

/* ---- tiny DOM ---- */
function El(tag) {
  this.tagName = String(tag).toUpperCase(); this.children = []; this.attrs = {}; this.className = ''; this._text = '';
  this.parentNode = null; this.listeners = {}; this.style = { setProperty: function () {} };
  var self = this;
  this.classList = {
    add: function (c) { if (!this.contains(c)) self.className = (self.className + ' ' + c).trim(); },
    remove: function (c) { self.className = self.className.split(/\s+/).filter(function (x) { return x && x !== c; }).join(' '); },
    contains: function (c) { return (' ' + self.className + ' ').indexOf(' ' + c + ' ') >= 0; },
    toggle: function (c, on) { if (on === undefined) on = !this.contains(c); if (on) this.add(c); else this.remove(c); return on; }
  };
}
El.prototype.nodeType = 1;
El.prototype.appendChild = function (c) { if (c.parentNode) c.parentNode.removeChild(c); c.parentNode = this; this.children.push(c); if (this.onAppend) this.onAppend(c); return c; };
El.prototype.removeChild = function (c) { var i = this.children.indexOf(c); if (i >= 0) this.children.splice(i, 1); c.parentNode = null; return c; };
Object.defineProperty(El.prototype, 'firstChild', { get: function () { return this.children[0] || null; } });
Object.defineProperty(El.prototype, 'lastChild', { get: function () { return this.children[this.children.length - 1] || null; } });
Object.defineProperty(El.prototype, 'textContent', {
  get: function () { return this._text + this.children.map(function (c) { return c.textContent; }).join(''); },
  set: function (v) { this.children.forEach(function (c) { c.parentNode = null; }); this.children = []; this._text = String(v); }
});
El.prototype.setAttribute = function (k, v) { this.attrs[k] = String(v); if (k === 'id') this.id = String(v); };
El.prototype.getAttribute = function (k) { return Object.prototype.hasOwnProperty.call(this.attrs, k) ? this.attrs[k] : null; };
El.prototype.removeAttribute = function (k) { delete this.attrs[k]; };
El.prototype.addEventListener = function (t, f) { (this.listeners[t] = this.listeners[t] || []).push(f); };
El.prototype.click = function () { var self = this; (this.listeners.click || []).forEach(function (f) { f.call(self, {}); }); };
El.prototype.querySelector = function (s) { return this.querySelectorAll(s)[0] || null; };
El.prototype.querySelectorAll = function (s) { var m = /^\.([\w-]+)$/.exec(s), at = /^\[([\w-]+)="([^"]*)"\]$/.exec(s);
  if (at) return all(this).filter(function (e) { return e !== this && e.getAttribute && e.getAttribute(at[1]) === at[2]; }, this);
  return m ? byClass(this, m[1]).filter(function (e) { return e !== this; }, this) : []; };
El.prototype.focus = function () {};
function Txt(s) { this.data = s; this.parentNode = null; }
Txt.prototype.nodeType = 3;
Object.defineProperty(Txt.prototype, 'textContent', { get: function () { return this.data; } });
function all(e, out) { out = out || []; out.push(e); (e.children || []).forEach(function (c) { if (c.nodeType === 1) all(c, out); }); return out; }
function byClass(root, c) { return all(root).filter(function (e) { return e.classList && e.classList.contains(c); }); }
function byTag(root, t) { return all(root).filter(function (e) { return e.tagName === t; }); }

function world() {
  var html = new El('html'), head = new El('head'), body = new El('body'), staffScript = new El('script'), el = new El('div');
  staffScript.src = 'http://localhost:9012/assets/js/42-sajilo-staff.js?v=1733200000';
  el.id = 'sjHome';
  var doc = {
    readyState: 'complete', cookie: '', documentElement: html, head: head, body: body, activeElement: null,
    createElement: function (t) { return new El(t); }, createTextNode: function (s) { return new Txt(s); },
    getElementById: function (id) { return id === 'sjHome' ? el : null; },
    querySelector: function (s) { return /script\[src\*="42-sajilo-staff\.js"\]/.test(s) ? staffScript : null; },
    addEventListener: function () {}, removeEventListener: function () {}, dispatchEvent: function () { return true; }
  };
  var win = { document: doc, errors: [], console: { error: function (e) { win.errors.push(e); }, log: function () {} },
    setTimeout: function () { return 1; }, clearTimeout: function () {}, scrollTo: function () {}, addEventListener: function () {},
    localStorage: { getItem: function () { return null; } }, location: { hash: '' },
    fetch: function () { win.fetches = (win.fetches || 0) + 1; return new Promise(function () {}); } };
  win.window = win;
  var ctx = vm.createContext(win);
  vm.runInContext(KIT, ctx, { filename: '41-sajilo.js' });
  vm.runInContext(SRC['42-sajilo-staff.js'], ctx, { filename: '42-sajilo-staff.js' });
  head.onAppend = function (s) { win.loaded = s.src; };
  win.load = function (f) { vm.runInContext(SRC[f], ctx, { filename: f }); };
  return { win: win, doc: doc, el: el, head: head, K: win.SHGSajilo };
}
function J(o) { return JSON.parse(JSON.stringify(o)); }
function exists(href) { var p = String(href).split(/[?#]/)[0]; return /^\/admin\/[\w-]+\.php$/.test(p) && fs.existsSync(path.join(ROOT, p)); }

/* ---- A's payloads (HomeFeed shape; agent = docs/api-v2/examples/getHome.json data on a-p1-20261202) ---- */
var AGENT = { v: 1, sj_role: 'agent', role: 'agent', name: 'Ram Bahadur', code: 'SHG-0042', npr_per_inr: 1.6,
  wallet: { commission: 1200, cash: 4400, net: 3200 }, today: { commission: 450, tickets: 3, seats: 4, sales: 8800 },
  buses: [{ schedule_id: 74629, route_id: 2, from: 'Surat', to: 'Rupaidiha', dep_time: '13:00:00', delay_minutes: 0, seats_left: 32, total_seats: 36, bus_no: 'GJ-02-T-5580' }],
  csrf: 'x', more: [] };
var OFFICE = { v: 1, sj_role: 'admin', role: 'operations', name: 'Desk One', code: null, npr_per_inr: 1.6,
  today: { date: '2026-12-03', numbers: { sales: { value: 240000, yesterday: 214000 }, tickets: { value: 146, yesterday: 137 },
    buses_running: { value: 1, yesterday: null }, active_agents: { value: null, yesterday: null } },
    todo: [{ key: 'payouts', n: 4, href: '/admin/agent-payouts.php' }, { key: 'deposits', n: 0, href: '/admin/agent-deposits.php' },
      { key: 'kyc', n: null, href: '/admin/team.php?tab=agents&kyc=submitted' }, { key: 'payments', n: 3, href: '/admin/bookings.php?status=pending' },
      { key: 'late_buses', n: 1, href: '/admin/bus-control.php' }, { key: 'health', n: 2, critical: 1, href: '/admin/health.php' }] },
  csrf: 'x', more: [{ group: 'टिकटहरू · Tickets', label: 'टिकट रजिस्टर · Tickets register', href: '/admin/bookings.php', icon: 'ticket' },
    { group: 'बस र चलानी · Buses & Chalani', label: 'Bus Control', href: '/admin/bus-control.php', icon: 'bus' },
    { group: 'टिकटहरू · Tickets', label: 'स्क्यान · Scan', href: '/admin/scan.php', icon: 'camera' },
    { group: 'सेटिङ · Settings', label: 'Health', href: '/admin/health.php', icon: '🩺' },
    { group: 'एजेन्ट · Agents', label: 'Team', href: '/admin/team.php', icon: 'id-card' }] };
var COUNTER = { v: 1, sj_role: 'agent', role: 'counter', name: 'Surat Counter', code: null, npr_per_inr: 1.6,
  drawer: { shift_id: 9, opened_at: '2026-12-03 08:00:00', expected: 5200 }, today: { tickets: 5, cash: 5200, upi: 1800 }, buses: [] };
var DRIVER = { v: 1, sj_role: 'driver', role: 'driver', gps_age_s: 12, stops: [{ name: 'Surat', done: true }, { name: 'Nana Chiloda', done: false }, { name: 'Rupaidiha', done: false }],
  progress: 0.333, trip: { trip_id: 812, schedule_id: 74629, route_id: 2 }, next_stop: 'Nana Chiloda', eta_min: 80, maps_url: '' };
var GUEST = { v: 1, sj_role: 'admin', role: 'guest' };

console.log('sajilo staff check (42-sajilo-staff / quick / driver)');
var W = world(), K = W.K, v;
check('kit + staff loaded: adapt / home / u', typeof K.adapt === 'function' && typeof K.home === 'function' && !!K.u);

/* 1. agent */
v = K.adapt(J(AGENT));
eq('agent: 4 tiles', v.tiles.length, 4);
eq('agent: tile hrefs', v.tiles.map(function (t) { return t.href; }), ['/admin/smartbook.php', '/admin/bookings.php?mine=1', '/admin/agent-home.php', '/admin/scan.php']);
check('agent: every tile href exists in admin/', v.tiles.every(function (t) { return exists(t.href); }));
eq('agent: my tickets sub from today.tickets', v.tiles[1].sub, 'आज 3 वटा');
eq('agent: net > 0 -> owes the company', [v.wallet.k, v.wallet.l, v.wallet.big], ['owe', 'कम्पनीलाई तिर्न बाँकी', '₹3,200']);
eq('agent: today commission on the wallet', v.wallet.rb, '₹450');
var a2 = J(AGENT); a2.wallet.net = -500; v = K.adapt(a2);
eq('agent: net < 0 -> company owes the agent, |net|', [v.wallet.k, v.wallet.l, v.wallet.big], ['get', 'तपाईंले पाउने', '₹500']);
a2.wallet.net = 0; v = K.adapt(a2);
eq('agent: net 0 -> settled', [v.wallet.k, v.wallet.l], ['even', 'हिसाब मिल्यो']);
a2.wallet = null; v = K.adapt(a2);
check('agent: wallet null -> no card', !v.wallet);
a2 = J(AGENT); a2.buses = [0, 5, 20, null].map(function (n, i) { return { from: 'Surat', to: 'Rupaidiha', dep_time: '13:00:00', delay_minutes: i === 1 ? 25 : 0, seats_left: n, total_seats: 36, bus_no: 'GJ-02-T-5580' }; });
v = K.adapt(a2);
eq('buses: state by seats_left (0 full, 5/36 filling, 20/36 open, null open)', v.buses.map(function (b) { return b.state; }), ['full', 'filling', 'open', 'open']);
eq('buses: 12h time, free / total, bus no', v.buses[2].s, '1:00 PM · 20 / 36 सिट खाली · GJ-02-T-5580');
eq('buses: delay note', [v.buses[0].late, v.buses[1].late], ['', '⏱ 25 मिनेट ढिला']);
v = K.adapt(J(AGENT));
eq('agent: user from name / code / role', [v.user.name, v.user.code, v.user.initials, v.user.role_label], ['Ram Bahadur', 'SHG-0042', 'RB', 'Agent']);
eq('agent: nav 4 (Home, टिकट, Wallet, थप) - one Home for all (mg2 grid), Wallet = own account page', v.nav.map(function (n) { return n.href; }), ['/admin/home.php', '/admin/smartbook.php', '/admin/agent-home.php', '#more']);
eq('agent: nav labels Nepali first (mg3-p6)', v.nav.slice(0, 3).map(function (n) { return n.label; }), ['गृह', 'टिकट', 'पैसा / Wallet']);
eq('agent: wallet card opens the own account page (mg3-p6)', v.wallet.href, '/admin/agent-home.php');
eq('agent: npr rate carried', v.currency.npr_per_inr, 1.6);
eq('agent: empty more -> classic home link', [v.more.length, v.more[0].items[0].href], [1, '/admin/home.php?classic=1']);
check('agent: not admin', v.admin === false);

/* counter */
v = K.adapt(J(COUNTER));
eq('counter: tiles', v.tiles.map(function (t) { return t.href; }), ['/admin/smartbook.php', '/admin/bookings.php?mine=1', '/admin/shift.php', '/admin/scan.php']);
check('counter: every tile href exists', v.tiles.every(function (t) { return exists(t.href); }));
eq('counter: cash card + drawer open', [v.wallet.k, v.wallet.big, v.wallet.sub, v.wallet.rb], ['cash', '₹5,200', 'दराज खुला', '₹1,800']);
eq('counter: nav drawer', v.nav[2].href, '/admin/shift.php');
eq('counter: role label', v.user.role_label, 'Counter');

/* office */
v = K.adapt(J(OFFICE));
check('office: admin renderer', v.admin === true);
eq('office: 4 kpis', v.kpis.map(function (k) { return k.key; }), ['sales', 'tickets', 'buses_running', 'active_agents']);
eq('office: kpi values / prev', v.kpis.map(function (k) { return [k.value, k.prev, k.format]; }), [[240000, 214000, 'money'], [146, 137, 'int'], [1, null, 'int'], [0, null, 'int']]);
eq('office: null value -> nil', v.kpis[3].nil, true);
eq('office: todo n > 0 only, in order', v.todo.map(function (o) { return o.key; }), ['payouts', 'payments', 'late_buses', 'health']);
eq('office: todo labels', v.todo.map(function (o) { return o.text; }), ['Agent payout स्वीकृत', 'भुक्तानी जाँच बाँकी', 'ढिला बस', 'System health']);
eq('office: todo sub', v.todo[0].sub, '4 वटा');
eq('office: tone warn for late buses + critical health', v.todo.map(function (o) { return o.tone; }), ['info', 'info', 'warn', 'warn']);
eq('office: nav', v.nav.map(function (n) { return n.href; }), ['/admin/home.php', '/admin/bus-control.php', '/admin/team.php?tab=agents', '#more']);
check('office: nav hrefs exist', v.nav.slice(0, 3).every(function (n) { return exists(n.href); }));
check('office: search -> /admin/search.php?q=', v.search.action === '/admin/search.php' && v.search.param === 'q' && exists(v.search.action));
eq('office: more grouped by group, order kept', v.more.map(function (g) { return g.group + ':' + g.items.length; }), ['टिकटहरू · Tickets:2', 'बस र चलानी · Buses & Chalani:1', 'सेटिङ · Settings:1', 'एजेन्ट · Agents:1']);
eq('office: more icons (name -> emoji, emoji kept)', v.more[0].items.map(function (o) { return o.icon; }).concat(v.more[2].items[0].icon), ['🎫', '📷', '🩺']);
eq('office: role label', v.user.role_label, 'Office/Admin');
var o2 = J(OFFICE); o2.today.todo = []; v = K.adapt(o2);
eq('office: empty todo', v.todo.length, 0);

/* driver */
v = K.adapt(J(DRIVER)).driver;
eq('driver: trip / next stop / eta', [v.trip_id, v.next_stop.name, v.next_stop.eta_min, v.duty], [812, 'Nana Chiloda', 80, 'on']);
eq('driver: gps ok at 12 s', v.gps.ok, true);
eq('driver: route from stops', v.route, 'Surat → Rupaidiha');
check('driver: no speed, no sos tel', v.speed_kmh === undefined && !v.sos.tel);
var d2 = J(DRIVER); d2.gps_age_s = 200; d2.trip = null; d2.sos_tel = '+1'; v = K.adapt(d2).driver;
eq('driver: gps stale, duty off, sos tel from data', [v.gps.ok, v.duty, !!v.sos.tel], [false, 'off', true]);
d2.gps_age_s = null; eq('driver: gps null -> not ok', K.adapt(d2).driver.gps.ok, false);

/* guest */
check('guest: flagged', K.adapt(J(GUEST)).guest === true);

/* 2. rev-1 shape kept */
var R1 = { v: 1, role: 'agent', user: { name: 'Ram Travels', initials: 'RT' }, wallet: { balance: 18450, commission_today: 1240 },
  tiles: [{ key: 'a', label_ne: 'A', href: '/admin/scan.php' }], kpis: [{ key: 'x', value: 1, format: 'int' }], todo: [{ id: 'payouts', text_ne: 'X' }] };
v = K.adapt(R1);
check('rev-1: tiles / kpis / user / todo kept', v.tiles === R1.tiles && v.kpis === R1.kpis && v.user === R1.user && v.todo === R1.todo);
eq('rev-1: wallet balance', [v.wallet.k, v.wallet.big, v.wallet.rb], ['wbal', '₹18,450', '₹1,240']);

/* 3. rendering */
function render(payload, role) {
  var w = world(); w.el.setAttribute('data-role', role || payload.sj_role); w.K.home(w.el, J(payload)); return w;
}
function ctas(w) { return byClass(w.el, 'sj-cta').length; }
var r = render(AGENT);
check('render agent: no errors', r.win.errors.length === 0, String(r.win.errors[0]));
eq('render agent: 4 tiles, 0 extra cta (the saffron tile is the one main action), 1 wallet, 1 nav', [byClass(r.el, 'sj-tile').length, ctas(r), byClass(r.el, 'sj-wallet').length, byClass(r.el, 'sj-nav').length], [4, 0, 1, 1]);
check('render agent: wallet text', /कम्पनीलाई तिर्न बाँकी/.test(r.el.textContent) && /₹3,200/.test(r.el.textContent) && /≈ NPR 5,120/.test(r.el.textContent));
check('render agent: no raw {placeholder} / # ', !/\{[a-z_]+\}|#\s/.test(r.el.textContent));
r = render(OFFICE);
check('render office: no errors', r.win.errors.length === 0, String(r.win.errors[0]));
eq('render office: 4 kpis, 4 todo rows (+more rows), 1 cta', [byClass(r.el, 'sj-kpi').length, byClass(r.el, 'sj-todo__row').length, ctas(r)], [4, 4 + 5, 1]);
check('render office: sales short + null kpi "—"', /₹2\.4L/.test(r.el.textContent) && byClass(r.el, 'sj-kpi__v')[3].textContent === '—');
r = render(o2);
check('render office: empty todo -> done state', /सबै काम सकियो ✓/.test(r.el.textContent) && ctas(r) === 1);
r = render(COUNTER);
check('render counter: no errors, 0 extra cta, drawer text', r.win.errors.length === 0 && ctas(r) === 0 && /दराज खुला/.test(r.el.textContent));
r = render(GUEST);
var lg = byClass(r.el, 'sj-cta')[0];
check('render guest: login CTA only', ctas(r) === 1 && lg && lg.getAttribute('href') === '/admin/login.php' && byClass(r.el, 'sj-nav').length === 0);

/* 3b. permission gate (review: viewer / support / accountant / scanner / official must not see pages that refuse them).
   `more` = the rows RoleMenu gives each role (perm 'also' + Auth::VIEWER_PAGES applied), from admin_nav() in admin/_guard.php. */
function rows(list) { return list.map(function (h) { return { group: 'g', label: h, href: '/admin/' + h, icon: 'doc' }; }); }
var NUMS = { sales: { value: 1, yesterday: 1 }, tickets: { value: 1, yesterday: 1 }, buses_running: { value: 1, yesterday: 1 }, active_agents: { value: 1, yesterday: 1 } };
var ROLES = {
  viewer: { v: 1, sj_role: 'admin', role: 'viewer', name: 'Partner', today: { date: '2026-12-03', numbers: NUMS, todo: [] },
    more: rows(['home.php', 'analytics.php', 'agent-ranking.php', 'feedback.php', 'counters.php']) },
  support: { v: 1, sj_role: 'admin', role: 'support', name: 'Help Desk', today: { date: '2026-12-03', numbers: NUMS, todo: [] },
    more: rows(['home.php', 'quick-ticket.php', 'bookings.php', 'refunds.php', 'scan.php', 'customers.php', 'shift.php']) },
  accountant: { v: 1, sj_role: 'admin', role: 'accountant', name: 'Accounts', today: { date: '2026-12-03', numbers: NUMS, todo: [] },
    more: rows(['home.php', 'quick-ticket.php', 'bookings.php', 'team.php', 'payments.php', 'settlements.php', 'agent-deposits.php']) },
  scanner: { v: 1, sj_role: 'admin', role: 'scanner', name: 'Gate', buses: [], more: rows(['home.php', 'scan.php']) },
  official: { v: 1, sj_role: 'admin', role: 'official', name: 'Office Staff', buses: [],
    more: rows(['home.php', 'payments.php', 'payment-center.php', 'offers.php']) }
};
function allowed(p, href) { var u = String(href).split(/[?#]/)[0]; if (u === '/admin/smartbook.php') { u = '/admin/bookings.php'; } return u === '' || u.charAt(0) === '#' || /^\/admin\/(agent-)?home\.php$/.test(u)
  || p.more.some(function (o) { return o.href === u; }); }
var want = {
  viewer: { admin: true, nav: ['/admin/home.php', '#more'], search: false, sell: false },
  support: { admin: true, nav: ['/admin/home.php', '#more'], search: true, sell: true },
  accountant: { admin: true, nav: ['/admin/home.php', '/admin/team.php?tab=agents', '#more'], search: true, sell: true },
  scanner: { admin: false, nav: ['/admin/home.php', '#more'], tiles: ['/admin/scan.php'], sell: false },
  official: { admin: false, nav: ['/admin/home.php', '#more'], tiles: ['/admin/payments.php', '/admin/payment-center.php', '/admin/offers.php'], sell: false }
};
Object.keys(ROLES).forEach(function (k) {
  var p = ROLES[k], w = want[k], a = K.adapt(J(p));
  eq(k + ': renderer', a.admin, w.admin);
  eq(k + ': nav only pages it may open', a.nav.map(function (n) { return n.href; }), w.nav);
  eq(k + ': sell CTA', a.sell, w.sell);
  if (w.search !== undefined) { eq(k + ': search box', !!a.search, w.search); }
  if (w.tiles) { eq(k + ': tiles (refused ones dropped, topped up from more)', a.tiles.map(function (t) { return t.href; }), w.tiles); }
  var rr = render(p), links = byTag(rr.el, 'A').map(function (e) { return e.getAttribute('href'); }), forms = byTag(rr.el, 'FORM');
  check(k + ': render no errors', rr.win.errors.length === 0, String(rr.win.errors[0]));
  eq(k + ': render cta / search form', [ctas(rr), forms.length], [w.sell ? 1 : 0, w.search ? 1 : 0]);
  var bad = links.filter(function (hr) { return !allowed(p, hr); });
  check(k + ': every link on screen is a page it may open', bad.length === 0, bad.join(' '));
});
eq('official: topped-up tile label ne / en', [K.adapt(J({ v: 1, role: 'official', more: [{ href: '/admin/payments.php', label: 'भुक्तानी · Verify payments', icon: 'card' }] })).tiles[0].label_ne,
  K.adapt(J({ v: 1, role: 'official', more: [{ href: '/admin/payments.php', label: 'भुक्तानी · Verify payments', icon: 'card' }] })).tiles[0].label_en], ['भुक्तानी', 'Verify payments']);
var sa = J(OFFICE); sa.role = 'superadmin'; sa.more = rows(['home.php']);
eq('superadmin: never gated', K.adapt(sa).nav.map(function (n) { return n.href; }), ['/admin/home.php', '/admin/bus-control.php', '/admin/team.php?tab=agents', '#more']);
eq('agent (no more rows): default tiles kept', K.adapt(J(AGENT)).tiles.length, 4);

/* 4. loader + quick + driver */
var mq = JSON.parse(fs.readFileSync(path.join(ROOT, 'docs', 'ui', 'screens', 'mock-quick.json'), 'utf8'));
r = render(mq, 'quick');
eq('loader: sibling quick script, same ?v=', r.win.loaded, 'http://localhost:9012/assets/js/42-sajilo-quick.js?v=1733200000');
check('loader: skeleton while loading', byClass(r.el, 'sj-skel').length > 0);
r.win.load('42-sajilo-quick.js'); byTag(r.head, 'SCRIPT')[0].onload();
check('quick: no errors after load', r.win.errors.length === 0, String(r.win.errors[0]));
eq('quick step 1: one CTA, steps, route', [ctas(r), byClass(r.el, 'sj-steps').length, byClass(r.el, 'sj-route').length], [1, 1, 1]);
byClass(r.el, 'sj-cta')[0].click();
eq('quick step 2: 36 berths + 6 aisle gaps, one CTA', [byClass(r.el, 'sj-seat').filter(function (s) { return s.tagName === 'BUTTON'; }).length, byClass(r.el, 'is-gap').length, ctas(r)], [36, 6, 1]);
eq('quick step 2: 2 ladies, 6 booked', [byClass(r.el, 'is-ladies').filter(function (s) { return s.tagName === 'BUTTON'; }).length, byClass(r.el, 'is-booked').filter(function (s) { return s.tagName === 'BUTTON'; }).length], [2, 6]);
check('quick: mock never fetches', !r.win.fetches);
var dw = render(DRIVER, 'driver');
eq('loader: sibling driver script', dw.win.loaded, 'http://localhost:9012/assets/js/42-sajilo-driver.js?v=1733200000');
dw.win.load('42-sajilo-driver.js'); byTag(dw.head, 'SCRIPT')[0].onload();
check('driver: no errors', dw.win.errors.length === 0, String(dw.win.errors[0]));
eq('driver: ring 1, sos 1, quick 4, no cta, dark', [byClass(dw.el, 'sj-ring').length, byClass(dw.el, 'sj-sos').length, byClass(dw.el, 'sj-quick4')[0].children.length, ctas(dw), dw.el.classList.contains('sj--dark')], [1, 1, 4, 0, true]);
check('driver: speed "—", gps ✓, next stop + eta', /— km\/h/.test(dw.el.textContent) && /GPS ✓/.test(dw.el.textContent) && /Nana Chiloda · 1h 20m/.test(dw.el.textContent));
check('driver: no tel link without data', byTag(dw.el, 'A').every(function (a) { return !/^tel:/.test(a.getAttribute('href') || ''); }));
var rg = byClass(dw.el, 'sj-ring')[0];
check('driver: duty ring is a status, not a dead control', rg.tagName === 'DIV' && rg.getAttribute('role') === 'status' && !rg.listeners.click && /यात्रा चलिरहेको/.test(rg.textContent) && !/रोक्नु/.test(dw.el.textContent));
var fl = world(); fl.el.setAttribute('data-role', 'driver'); fl.K.home(fl.el, J(DRIVER)); byTag(fl.head, 'SCRIPT')[0].onerror();
check('loader: load error -> empty state + retry', byClass(fl.el, 'sj-empty').length === 1 && byClass(fl.el, 'sj-btn').length === 1);

/* 5. lint + budgets */
FILES.forEach(function (f) {
  var s = SRC[f], bad = [/=>/, /\blet\s/, /\bconst\s/, /`/, /document\.currentScript/, /innerHTML/].filter(function (re) { return re.test(s); });
  check('ES5 lint ' + f, bad.length === 0, bad.join(' '));
  var n = Buffer.byteLength(s, 'utf8');
  check('budget ' + f + ' ' + n + ' <= 15360', n <= 15360);
  check('no typed phone number ' + f, !/\+?(91|977)?[6-9]\d{9}\b/.test(s.replace(/\d{10,}e\d/g, '')));
});

/* 6. quick, live (fetch stubbed): no browser total on step 2, sell pins the step-3 plan (expect),
      a plain 409 stays on step 3, 409 plan_changed shows the fresh plan for one more tap */
function flush(n) { var p = Promise.resolve(); for (var i = 0; i < (n || 8); i++) p = p.then(function () { return new Promise(function (r) { setImmediate(r); }); }); return p; }
function byId(root, id) { return all(root).filter(function (e) { return e.id === id; })[0]; }
function type(e, v) { e.value = v; (e.oninput || e.onchange).call(e); }
function liveQuick() {
  var LQ = { v: 1, sj_role: 'quick', role: 'counter', name: 'Surat Counter', code: null, csrf: 'x', npr_per_inr: 1.6,
    buses: [{ from: 'Surat', to: 'Rupaidiha', dep_time: '13:00:00', delay_minutes: 0, seats_left: 3, total_seats: 36, bus_no: 'GJ-02-T-5580' }] };
  var q = render(LQ, 'quick'), sells = [], replies = [];
  function plan(b) { var sn = (b.prefer || []).length ? b.prefer : ['A3'];
    return { routeId: 2, scheduleId: 7, date: b.date, dateLabel: 'Thu 3 Dec', direction: 'toNepal', from: 'Surat', to: 'Rupaidiha', busName: 'GJ-02-T-5580',
      depTime: '13:00', boarding: 'Surat @ 13:00', boardingName: 'Surat', boardingCode: 'SRT', boardingTime: '13:00', seats: sn, seatCount: sn.length,
      stops: [{ name: 'Surat', short: 'Surat', code: 'SRT', time: '13:00' }], fare: { perSeat: 2100, total: 2000 * sn.length } }; }
  function res(st, j) { return Promise.resolve({ status: st, json: function () { return Promise.resolve(j); } }); }
  q.win.fetch = function (u, o) {
    if (/seats\.php/.test(u)) return res(200, { ok: true, data: { layout: { decks: [{ rows: [{ left: ['A1'], right: ['A2', 'A3'] }] }] }, available: ['A1', 'A2', 'A3'], female: [] } });
    var b = JSON.parse(o.body);
    if (b.action === 'plan') return res(200, { ok: true, data: plan(b) });
    sells.push(b); var x = replies.shift(); return res(x[0], x[1]);
  };
  function cta() { return byClass(q.el, 'sj-cta')[0]; }
  function toast() { var t = byClass(q.doc.body, 'sj-toast').concat(byClass(q.el, 'sj-toast'))[0]; return t ? t.textContent : ''; }
  q.win.load('42-sajilo-quick.js'); byTag(q.head, 'SCRIPT')[0].onload();
  cta().click();
  return flush().then(function () {
    var seats = byClass(q.el, 'sj-seat').filter(function (e) { return e.tagName === 'BUTTON'; });
    check('quick live: step 2 seat map from /api/seats.php', seats.length === 3, seats.length);
    seats[0].click(); seats[1].click();
    check('quick live: step 2 CTA shows no browser-made amount', /2/.test(cta().textContent) && !/₹/.test(cta().textContent), cta().textContent);
    type(byId(q.el, 'sjN'), 'Sita Devi'); type(byId(q.el, 'sjP'), String(9e9));
    cta().click(); return flush();
  }).then(function () {
    check('quick live: step 3 shows the server total', /₹4,000/.test(q.el.textContent) && /A1, A2/.test(q.el.textContent), q.el.textContent.slice(0, 200));
    type(byId(q.el, 'sjA'), 'shg-0042');
    replies.push([409, { ok: false, error: 'Sales closed for this bus', code: 409 }]);
    cta().click(); return flush();
  }).then(function () {
    eq('quick live: sell pins the step-3 plan (expect)', sells[0] && sells[0].expect, { date: sells[0] && sells[0].date, direction: 'toNepal', boardingCode: 'SRT', seats: 2, total: 4000 });
    check('quick live: plain 409 stays on step 3, button live, seats kept, server text',
      /पक्का गर्नुहोस्/.test(q.el.textContent) && !cta().disabled && /A1, A2/.test(q.el.textContent) && /Sales closed/.test(toast()), toast());
    var fp = { routeId: 2, date: sells[0].date, dateLabel: 'Thu 3 Dec', direction: 'toNepal', boardingName: 'Surat', boardingCode: 'SRT',
      boardingTime: '13:00', seats: ['A1', 'A2'], seatCount: 2, fare: { total: 4100 } };
    replies.push([409, { ok: false, error: 'changed', code: 409, fields: { code: 'plan_changed', plan: fp } }]);
    cta().click(); return flush();
  }).then(function () {
    check('quick live: 409 plan_changed -> fresh plan on step 3 + toast', /₹4,100/.test(q.el.textContent) && /विवरण बदलियो/.test(toast()) && !cta().disabled, toast());
    replies.push([200, { ok: true, data: { pnr: 'SHG-T1', seats: ['A1', 'A2'], whatsapp: { sent: true } } }]);
    cta().click(); return flush();
  }).then(function () {
    eq('quick live: second tap pins the fresh total', sells[2] && sells[2].expect.total, 4100);
    check('quick live: sold -> PNR', /SHG-T1/.test(q.el.textContent));
    check('quick live: no errors', q.win.errors.length === 0, String(q.win.errors[0]));
  });
}
liveQuick().catch(function (e) { check('quick live: ran', false, e && e.stack); }).then(function () {
  console.log('\n' + pass + ' passed, ' + fail + ' failed');
  process.exit(fail ? 1 : 0);
});
