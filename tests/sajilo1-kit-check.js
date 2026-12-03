/* tests/sajilo1-kit-check.js - sj1 (2 Dec 2026): assets/js/41-sajilo.js in node's vm with a tiny DOM stub.
 *
 *   node tests/sajilo1-kit-check.js
 *
 * 1. pure kit helpers: money / npr / num / pick / lang fallback / t fallback / add;
 * 2. the customer home stays silent while the switch is OFF (or #sjCust is missing);
 * 3. switch ON: the customer home draws next buses, 3 steps, ONE CTA, offers and the local tickets
 *    with no DOM errors (fake elements, no network). */
'use strict';
var fs = require('fs'), path = require('path'), vm = require('vm');
var SRC = fs.readFileSync(path.join(__dirname, '..', 'assets', 'js', '41-sajilo.js'), 'utf8');
var pass = 0, fail = 0;
function check(name, ok, extra) {
  if (ok) { pass++; console.log('  PASS  ' + name); } else { fail++; console.log('  FAIL  ' + name + (extra !== undefined ? ' — ' + extra : '')); }
}

/* ---- a tiny DOM: enough for h(), mount() and the renderers ---- */
function El(tag) {
  this.tagName = String(tag).toUpperCase(); this.children = []; this.attrs = {}; this.className = ''; this.hidden = false;
  this.listeners = {}; this._text = ''; this.parentNode = null;
  var self = this, st = {};
  st.setProperty = function (k, v) { st[k] = v; };
  this.style = st;
  this.classList = {
    add: function (c) { if (!this.contains(c)) self.className = (self.className + ' ' + c).trim(); },
    remove: function (c) { self.className = self.className.split(/\s+/).filter(function (x) { return x && x !== c; }).join(' '); },
    contains: function (c) { return (' ' + self.className + ' ').indexOf(' ' + c + ' ') >= 0; },
    toggle: function (c, on) { if (on === undefined) on = !this.contains(c); if (on) this.add(c); else this.remove(c); return on; }
  };
}
El.prototype.nodeType = 1;
El.prototype.appendChild = function (c) { if (c.parentNode) c.parentNode.removeChild(c); c.parentNode = this; this.children.push(c); return c; };
El.prototype.removeChild = function (c) { var i = this.children.indexOf(c); if (i >= 0) this.children.splice(i, 1); c.parentNode = null; return c; };
Object.defineProperty(El.prototype, 'firstChild', { get: function () { return this.children[0] || null; } });
Object.defineProperty(El.prototype, 'textContent', {
  get: function () { return this._text + this.children.map(function (c) { return c.textContent; }).join(''); },
  set: function (v) { this.children = []; this._text = String(v); }
});
El.prototype.setAttribute = function (k, v) { this.attrs[k] = String(v); if (k === 'id') this.id = String(v); };
El.prototype.getAttribute = function (k) { return Object.prototype.hasOwnProperty.call(this.attrs, k) ? this.attrs[k] : null; };
El.prototype.removeAttribute = function (k) { delete this.attrs[k]; };
El.prototype.addEventListener = function (t, f) { (this.listeners[t] = this.listeners[t] || []).push(f); };
El.prototype.querySelector = function () { return null; };
El.prototype.querySelectorAll = function () { return []; };
El.prototype.focus = function () {};
function Txt(s) { this.data = s; this.parentNode = null; }
Txt.prototype.nodeType = 3;
Object.defineProperty(Txt.prototype, 'textContent', { get: function () { return this.data; } });
function all(e, out) { out = out || []; out.push(e); (e.children || []).forEach(function (c) { if (c.nodeType === 1) all(c, out); }); return out; }
function byClass(root, c) { return all(root).filter(function (e) { return e.classList && e.classList.contains(c); }); }

function world(opts) {
  opts = opts || {};
  var html = new El('html'), body = new El('body'), mountEl = opts.noMount ? null : new El('div'), timers = [];
  html.lang = opts.htmlLang || '';
  if (mountEl) { mountEl.id = 'sjCust'; mountEl.className = 'sj'; mountEl.hidden = true; }
  var doc = {
    cookie: opts.cookie || '', documentElement: html, body: body, activeElement: null,
    createElement: function (t) { return new El(t); },
    createTextNode: function (s) { return new Txt(s); },
    getElementById: function (id) { return id === 'sjCust' ? mountEl : null; },
    querySelector: function () { return null; },
    addEventListener: function () {}, removeEventListener: function () {}
  };
  var store = {};
  var win = {
    document: doc, console: { error: function (e) { win.errors.push(e); }, log: function () {} }, errors: [],
    setTimeout: function (f) { timers.push(f); return timers.length; }, clearTimeout: function () {}, setInterval: function () { return 1; },
    addEventListener: function () {}, location: { hash: '#/' },
    /* no host Array / Object / Date here: the vm realm brings its own, and a host Array would break instanceof */
    localStorage: { getItem: function (k) { return Object.prototype.hasOwnProperty.call(store, k) ? store[k] : null; }, setItem: function (k, v) { store[k] = String(v); } }
  };
  if (opts.boot) win.SHG_BOOT = opts.boot;
  if (opts.facts) win.FACTS = opts.facts;
  if (opts.bookings) store['shg:bookings'] = JSON.stringify(opts.bookings);
  if (opts.user) win.USER = opts.user;
  win.window = win;
  var ctx = vm.createContext(win);
  vm.runInContext(SRC, ctx, { filename: '41-sajilo.js' });
  return { win: win, doc: doc, el: mountEl, K: win.SHGSajilo, timers: timers, ctx: ctx };
}

console.log('-- 1. kit helpers --');
var W = world({ boot: { settings: {} } }), K = W.K;
check('SHGSajilo defined', !!K && typeof K.mount === 'function');
check('money(18450) = ₹18,450', K.money(18450) === '₹18,450', K.money(18450));
check('money(1234567) = ₹12,34,567 (en-IN groups)', K.money(1234567) === '₹12,34,567', K.money(1234567));
check('money(-500) = -₹500', K.money(-500) === '-₹500', K.money(-500));
check('money(999) = ₹999', K.money(999) === '₹999');
check('num(123456) = 1,23,456', K.num(123456) === '1,23,456', K.num(123456));
check('npr(18450) default 1.6 = ≈ NPR 29,520', K.npr(18450) === '≈ NPR 29,520', K.npr(18450));
W.win.FACTS = { npr: 1.6015 };
check('npr uses FACTS.npr when no currency', K.npr(1000) === '≈ NPR 1,602', K.npr(1000));
K.mount(W.doc.createElement('div'), 'none', { currency: { npr_per_inr: 2 } });
check('npr uses data.currency.npr_per_inr first', K.npr(1000) === '≈ NPR 2,000', K.npr(1000));
K.mount(W.doc.createElement('div'), 'none', { lang: 'en' });
check('pick label_<lang>', K.pick({ label_ne: 'नयाँ', label_en: 'New' }, 'label') === 'New');
check('pick falls back to _ne then _en then bare', K.pick({ label_ne: 'नयाँ' }, 'label') === 'नयाँ' && K.pick({ label: 'x' }, 'label') === 'x' && K.pick(null, 'label') === '');
check('lang from data', K.lang() === 'en');
K.mount(W.doc.createElement('div'), 'none', { lang: 'gu' });
check("lang 'gu' -> 'en'", K.lang() === 'en');
K.mount(W.doc.createElement('div'), 'none', {});
W.doc.cookie = 'a=1; shg_lang=hi';
check('lang from cookie shg_lang', K.lang() === 'hi', K.lang());
W.doc.cookie = ''; W.doc.documentElement.lang = 'en-IN';
check('lang from <html lang>', K.lang() === 'en', K.lang());
W.doc.documentElement.lang = 'fr';
check("lang default 'ne'", K.lang() === 'ne', K.lang());
check('t(key) in ne', K.t('close') === 'बन्द');
W.doc.documentElement.lang = 'hi';
check('t falls back hi -> ne for a missing hi string', K.t('today') === 'आज', K.t('today'));
check('t unknown key -> the key', K.t('zz_none') === 'zz_none');
K.add({ en: { zz_x: 'X-en' }, ne: { zz_x: 'X-ne' } });
check('add merges; hi falls back to ne', K.t('zz_x') === 'X-ne');
W.doc.documentElement.lang = 'en';
check('add merges en', K.t('zz_x') === 'X-en');
var a = K.h('a', { href: 'javascript:alert(1)', html: '<b>x</b>', 'class': 'q' }, vm.runInContext("['t', null, 5]", W.ctx));   // an array of the page's own realm
check('h() neutralises javascript: hrefs and ignores html', a.getAttribute('href') === '#' && a.children.length === 2 && a.textContent === 't5');
var box = W.doc.createElement('div');
K.register('boom', function () { throw new Error('x'); });
K.mount(box, 'boom', {});
check('mount: a throwing renderer shows .sj-empty + retry, never blank', byClass(box, 'sj-empty').length === 1 && byClass(box, 'sj-btn').length === 1);

console.log('-- 2. customer home gate --');
var off = world({ boot: { settings: { sajilo_ui_on: false } } });
check('OFF: #sjCust stays hidden and empty', off.el.hidden === true && off.el.children.length === 0);
var str = world({ boot: { settings: { sajilo_ui_on: '1' } } });
check("'1' (not true) does not switch it on", str.el.hidden === true && str.el.children.length === 0);
var noEl = world({ noMount: true, boot: { settings: { sajilo_ui_on: true } } });
check('ON without #sjCust: no error', noEl.win.errors.length === 0);

console.log('-- 3. customer home ON --');
var today = new Date(Date.now() + (new Date().getTimezoneOffset() + 330) * 6e4);
function iso(d) { return d.getFullYear() + '-' + ('0' + (d.getMonth() + 1)).slice(-2) + '-' + ('0' + d.getDate()).slice(-2); }
var tomorrow = iso(new Date(today.getTime() + 864e5));
var facts = { npr: 1.6, fares: { go: [{ name: 'Surat', time: '13:00', fare: 2200 }], range: { go: { min: 2000 }, back: { min: 1800 } } } };
var on = world({
  htmlLang: 'ne', facts: facts,
  boot: { npr: 1.6, settings: { sajilo_ui_on: true }, offers: [{ code: 'DIWALI', title: 'Diwali offer', type: 'percent', value: 5, until: '2026-12-31' }] },
  bookings: [
    { id: 'SHG-2026-AAAA1', date: tomorrow, routeId: 'r2', boarding: 'Surat · Bus stand @ 13:00', drop: 'Rupaidiha · border', status: 'confirmed', createdAt: 3 },
    { id: 'SHG-2026-AAAA0', date: '2026-01-01', routeId: 'r2', status: 'confirmed', createdAt: 1 }
  ]
});
var E = on.el, txt = E ? E.textContent : '';
check('mounted with no errors', on.win.errors.length === 0, String(on.win.errors[0]));
check('#sjCust shown (hidden=false, display block !important)', E.hidden === false && E.style.display === 'block');
check('next bus r2 from FACTS (no DB / seed in the stub): Surat → Rupaidiha 13:00', txt.indexOf('Surat → Rupaidiha') >= 0 && txt.indexOf('13:00') >= 0);
check('fare in ₹ with ≈ NPR', txt.indexOf('₹2,000+') >= 0 && txt.indexOf('≈ NPR 3,200') >= 0);
check('countdown text', /\d+h \d+m बाँकी/.test(txt));
check('three steps in Nepali numerals', byClass(E, 'sj-todo__n').map(function (e) { return e.textContent; }).join('') === '१२३');
check('ONE saffron CTA', byClass(E, 'sj-cta').length === 1 && txt.indexOf('टिकट बुक गर्नुहोस्') >= 0);
check('offer drawn with −5%', txt.indexOf('Diwali offer') >= 0 && txt.indexOf('−5%') >= 0);
var links = all(E).filter(function (e) { return e.tagName === 'A'; }).map(function (e) { return e.getAttribute('href'); });
check('upcoming local ticket links to #/ticket/', links.indexOf('#/ticket/SHG-2026-AAAA1') >= 0 && links.indexOf('#/ticket/SHG-2026-AAAA0') < 0, links.join(','));
check('"All tickets" -> #/my + offline note', links.indexOf('#/my') >= 0 && txt.indexOf('Offline मा पनि खुल्छ') >= 0);
check('no bottom nav drawn on the SPA', byClass(E, 'sj-nav').length === 0);
var none = world({ htmlLang: 'en', facts: facts, boot: { settings: { sajilo_ui_on: true } } });
check('no tickets -> empty state + #/my, no offers section', byClass(none.el, 'sj-empty').length === 1 && none.el.textContent.indexOf('Offers') < 0 && none.el.textContent.indexOf('No tickets yet') >= 0);

console.log('-- 4. scope: signed-in phone, staff door, staff session --');
var two = [
  { id: 'SHG-2026-MINE1', date: tomorrow, routeId: 'r2', contact: { phone: '11 01' }, status: 'confirmed', createdAt: 5 },
  { id: 'SHG-2026-OTHR1', date: tomorrow, routeId: 'r2', contact: { phone: '1102' }, status: 'confirmed', createdAt: 9 }
];
function hrefs(W2) { return all(W2.el).filter(function (e) { return e.tagName === 'A'; }).map(function (e) { return e.getAttribute('href'); }); }
var me = world({ htmlLang: 'en', facts: facts, boot: { settings: { sajilo_ui_on: true } }, bookings: two, user: { phone: '1101' } });
var mh = hrefs(me);
check('signed in: only this phone\'s tickets (as #/my)', mh.indexOf('#/ticket/SHG-2026-MINE1') >= 0 && mh.indexOf('#/ticket/SHG-2026-OTHR1') < 0, mh.join(','));
var nobody = world({ htmlLang: 'en', facts: facts, boot: { settings: { sajilo_ui_on: true } }, bookings: two, user: { phone: '1103' } });
check('signed in, none of the tickets are mine -> empty state', byClass(nobody.el, 'sj-empty').length === 1 && hrefs(nobody).join(',').indexOf('#/ticket/') < 0);
var door = world({ facts: facts, boot: { door: 'staff', settings: { sajilo_ui_on: true } }, bookings: two });
check('staff door: #sjCust stays hidden and empty', door.el.hidden === true && door.el.children.length === 0);
var staff = world({ facts: facts, boot: { door: 'customer', staff: { id: 7 }, settings: { sajilo_ui_on: true } }, bookings: two });
check('staff session: #sjCust stays hidden and empty', staff.el.hidden === true && staff.el.children.length === 0);

console.log('\n  ' + pass + ' passed, ' + fail + ' failed');
process.exit(fail ? 1 : 0);
