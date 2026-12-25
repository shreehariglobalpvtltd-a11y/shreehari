/* tests/tix2-pals-check.js - tix2 (25 Dec 2026): names of the other people on one ticket.
 *   node tests/tix2-pals-check.js        (called by tests/tix2-names-test.php)
 * The real assets/js/46-pals.js over a small DOM, alone and inside the real screens that use it:
 *   1 the box itself   2 one-tap card, desk (with the real 45-ticket-acts.js)   3 one-tap card, customer
 *   4 Sajilo quick ticket   5 the part of admin/quick-ticket.php that makes the box  */
'use strict';
var fs = require('fs'), path = require('path'), vm = require('vm');
var ROOT = path.join(__dirname, '..');
function rd(f) { return fs.readFileSync(path.join(ROOT, f), 'utf8').replace(/\r/g, ''); }
var PALS = rd('assets/js/46-pals.js'), CARD = rd('assets/js/43-onetap.js'), ACTS = rd('assets/js/45-ticket-acts.js');
var pass = 0, fail = 0;
function check(l, ok, x) { if (ok) { pass++; console.log('  PASS  ' + l); } else { fail++; console.log('  FAIL  ' + l + (x !== undefined ? ' - ' + x : '')); } }
function same(l, got, want) { check(l, JSON.stringify(got) === JSON.stringify(want), 'got ' + JSON.stringify(got) + ' want ' + JSON.stringify(want)); }
function tick(ms) { return new Promise(function (r) { setTimeout(r, ms || 20); }); }

/* ---------------- DOM ---------------- */
function mkDom() {
  var doc = { activeElement: null, readyState: 'complete', cookie: '', ls: {} };
  function El(t) {
    this.nodeType = 1; this.tagName = String(t).toUpperCase(); this.attrs = {}; this.childNodes = []; this.parentNode = null; this.ls = {}; this.disabled = false;
    this.style = { setProperty: function () {} };
    var me = this;
    this.classList = {
      list: function () { return me.className.split(/\s+/).filter(Boolean); }, contains: function (c) { return this.list().indexOf(c) >= 0; },
      add: function (c) { if (!this.contains(c)) me.className = (me.className + ' ' + c).trim(); }, remove: function (c) { me.className = this.list().filter(function (x) { return x !== c; }).join(' '); },
      toggle: function (c, f) { var on = f === undefined ? !this.contains(c) : !!f; if (on) this.add(c); else this.remove(c); return on; }
    };
  }
  El.prototype = {
    setAttribute: function (k, v) { this.attrs[k] = String(v); }, getAttribute: function (k) { return this.attrs.hasOwnProperty(k) ? this.attrs[k] : null; },
    removeAttribute: function (k) { delete this.attrs[k]; }, hasAttribute: function (k) { return this.attrs.hasOwnProperty(k); },
    appendChild: function (c) { return this.insertBefore(c, null); },
    removeChild: function (c) { var i = this.childNodes.indexOf(c); if (i < 0) throw new Error('not a child'); this.childNodes.splice(i, 1); c.parentNode = null; return c; },
    insertBefore: function (c, ref) { if (c.parentNode) c.parentNode.removeChild(c); var i = ref ? this.childNodes.indexOf(ref) : -1; c.parentNode = this; if (i < 0) this.childNodes.push(c); else this.childNodes.splice(i, 0, c); if (this.onAppend) this.onAppend(c); return c; },
    get children() { return this.childNodes.filter(function (n) { return n.nodeType === 1; }); },
    get firstChild() { return this.childNodes[0] || null; }, get lastChild() { return this.childNodes[this.childNodes.length - 1] || null; },
    get firstElementChild() { return this.children[0] || null; }, get nextElementSibling() { var k = this.parentNode ? this.parentNode.children : []; return k[k.indexOf(this) + 1] || null; },
    get textContent() { return this.childNodes.map(function (n) { return n.nodeType === 3 ? n.nodeValue : n.textContent; }).join(''); },
    set textContent(v) { this.childNodes.forEach(function (n) { n.parentNode = null; }); this.childNodes = []; if (v !== '' && v != null) this.appendChild(new Txt(String(v))); },
    get className() { return this.attrs['class'] || ''; }, set className(v) { this.attrs['class'] = String(v); },
    get id() { return this.attrs.id || ''; }, set id(v) { this.attrs.id = String(v); },
    get hidden() { return this.attrs.hasOwnProperty('hidden'); }, set hidden(v) { if (v) this.attrs.hidden = ''; else delete this.attrs.hidden; },
    get value() { return this._v !== undefined ? this._v : (this.attrs.value || ''); }, set value(v) { this._v = String(v); },
    addEventListener: function (t, f) { (this.ls[t] = this.ls[t] || []).push(f); }, removeEventListener: function (t, f) { var a = this.ls[t] || [], i = a.indexOf(f); if (i >= 0) a.splice(i, 1); },
    fire: function (t, ev) { ev = ev || {}; ev.type = t; ev.stopped = false; ev.preventDefault = function () { ev.stopped = true; }; ev.target = this; (this.ls[t] || []).slice().forEach(function (f) { f(ev); }); return ev; },
    click: function () { this.fire('click'); },
    focus: function () { doc.activeElement = this; }, blur: function () { if (doc.activeElement === this) doc.activeElement = null; },
    contains: function (x) { while (x) { if (x === this) return true; x = x.parentNode; } return false; },
    getBoundingClientRect: function () { return { top: 0, bottom: 0, left: 0, right: 360, width: 360, height: 100 }; }, scrollIntoView: function () {},
    querySelectorAll: function (sel) { var o = []; sel.split(',').forEach(function (q) { walk(this, function (n) { if (o.indexOf(n) < 0 && hit(n, q.trim().split(/\s+/).pop())) o.push(n); }); }, this); return o; },
    querySelector: function (s) { return this.querySelectorAll(s)[0] || null; }
  };
  function Txt(v) { this.nodeType = 3; this.nodeValue = v; this.parentNode = null; }
  function hit(n, q) {
    var at = /^(\w*)\[([\w-]+)(?:="([^"]*)")?\]$/.exec(q); if (at) return (!at[1] || n.tagName === at[1].toUpperCase()) && n.hasAttribute(at[2]) && (at[3] === undefined || n.getAttribute(at[2]) === at[3]);
    var m = /^([a-z0-9]*)((?:[.#][\w-]+)*)$/i.exec(q); if (!m || (m[1] && n.tagName !== m[1].toUpperCase())) return false;
    return (m[2].match(/[.#][\w-]+/g) || []).every(function (b) { return b[0] === '.' ? n.classList.contains(b.slice(1)) : n.id === b.slice(1); });
  }
  function walk(n, f) { n.childNodes.forEach(function (c) { if (c.nodeType === 1) { f(c); walk(c, f); } }); }
  doc.documentElement = new El('html'); doc.head = new El('head'); doc.body = new El('body'); doc.documentElement.appendChild(doc.head); doc.documentElement.appendChild(doc.body);
  doc.createElement = function (t) { return new El(t); }; doc.createTextNode = function (v) { return new Txt(String(v)); };
  doc.addEventListener = function (t, f) { (doc.ls[t] = doc.ls[t] || []).push(f); }; doc.removeEventListener = function () {}; doc.dispatchEvent = function () { return true; };
  doc.getElementById = function (id) { var r = null; walk(doc.documentElement, function (n) { if (!r && n.id === id) r = n; }); return r; };
  doc.querySelector = function (s) { return doc.documentElement.querySelector(s); };
  return doc;
}
function world(doc, more) {
  var ls = {}, ss = {}, st = function (o) { return { getItem: function (k) { return o.hasOwnProperty(k) ? o[k] : null; }, setItem: function (k, v) { o[k] = String(v); }, removeItem: function (k) { delete o[k]; } }; };
  var w = { document: doc, console: console, URLSearchParams: URLSearchParams, setTimeout: setTimeout, clearTimeout: clearTimeout, setInterval: setInterval, clearInterval: clearInterval,
    location: { search: '', hash: '', href: 'http://localhost/' }, navigator: {}, pageYOffset: 0, matchMedia: function () { return { matches: true }; }, scrollTo: function () {}, addEventListener: function () {},
    localStorage: st(ls), sessionStorage: st(ss), store: ls, session: ss, confirm: function () { return true; }, alert: function () {} };
  for (var k in more) w[k] = more[k];
  w.window = w; vm.createContext(w);
  w.run = function (src, name) { vm.runInContext(src, w, { filename: name || 'x.js' }); };
  return w;
}
function btn(root, re) { return root.querySelectorAll('button').filter(function (b) { return re.test(b.textContent); })[0]; }
function boxes(root) { return root.querySelectorAll('input').filter(function (i) { return i.getAttribute('autocapitalize') === 'words' && i.id !== 'otName'; }); }
function type(i, v) { i.value = v; i.fire('input'); }
function open(root) { btn(root, /^👥 .*(साथीको नाम|\/)/).click(); return boxes(root); }

(async function () {
  /* ================= 1 the box ================= */
  console.log('\n1 the box (46-pals.js)');
  var doc = mkDom(), w = world(doc); w.run(PALS);
  var p = w.SHGPals({ box: 'bx', chip: 'cp', input: 'in' }); doc.body.appendChild(p.el);
  var chip = p.el.children[0], list = p.el.children[1];
  p.sync(1);
  check('one person: nothing on the screen', p.el.style.display === 'none' && p.list(1) === null);
  p.sync(3);
  check('three people: one folded chip, no box yet', p.el.style.display === '' && list.style.display === 'none' && boxes(p.el).length === 0 && /ऐच्छिक/.test(chip.textContent));
  check('the chip is a button of 44 px that can not send a form, and wraps a long name', chip.type === 'button' && /min-height:44px/.test(chip.style.cssText) && /white-space:normal/.test(chip.style.cssText));
  chip.click();
  var b = boxes(p.el);
  check('a tap: one box per companion (2), numbered २ and ३ , cursor in the first', b.length === 2 && /^२\./.test(b[0].parentNode.textContent) && /^३\./.test(b[1].parentNode.textContent) && doc.activeElement === b[0] && chip.getAttribute('aria-expanded') === 'true');
  check('the hint is a div (views.css hides p on the customer home)', p.el.querySelectorAll('p').length === 0 && /खाली छोड्नुहोस्/.test(list.lastChild.textContent) && list.lastChild.tagName === 'DIV');
  type(b[1], '  Ram   Bahadur ');
  same('the third person typed: blanks before, spaces tidied', p.list(3), [{ name: '' }, { name: '' }, { name: 'Ram Bahadur' }]);
  check('the chip shows the name itself', /Ram Bahadur \(1\/2\)/.test(chip.textContent), chip.textContent);
  p.sync(3);
  check('a new plan keeps the same boxes (the cursor is not lost)', boxes(p.el)[0] === b[0] && boxes(p.el)[1] === b[1]);
  p.sync(2);
  check('3 to 2 people: the third name is neither shown nor sent', boxes(p.el).length === 1 && !/Ram Bahadur/.test(chip.textContent) && p.list(2) === null);
  p.sync(3);
  check('... back to 3: it is there again', boxes(p.el).length === 2 && boxes(p.el)[1].value === '  Ram   Bahadur ');
  b = boxes(p.el);
  var e1 = b[0].fire('keydown', { key: 'Enter' });
  check('Enter goes to the next box and never sends the form', e1.stopped && doc.activeElement === b[1]);
  check('... on the last one it only closes the keyboard', b[1].fire('keydown', { key: 'Enter' }).stopped && doc.activeElement === null);
  type(b[0], 'Sita <b>');
  p.drop([{ name: 'Buyer' }, { name: 'RAM bahadur' }, null, {}]);
  check('drop: only the people already on the other ticket go', b[1].value === '' && b[0].value === 'Sita <b>' && /Sita <b> \(1\/2\)/.test(chip.textContent) && chip.children.length === 0);
  var kept = p.get(); p.clear();
  check('clear: empty and folded', p.list(3) === null && list.style.display === 'none' && b[0].value === '');
  p.set(kept);
  same('get / set bring them back', p.list(3), [{ name: '' }, { name: 'Sita <b>' }, { name: '' }]);
  p.set(null); p.drop(undefined);
  check('set / drop with nothing do not fail', p.list(3) === null);
  check('ES5, no innerHTML, no paragraph', !/=>|\blet\s|\bconst\s|`|innerHTML|<p\b/.test(PALS));

  /* ================= one-tap card ================= */
  function plan(b) {
    var n = b.seats || 1, ids = ['A1', 'A2', 'A3', 'A4', 'A5'].slice(0, n), back = b.direction === 'toIndia';
    return { from: back ? 'Rupaidiha' : 'Surat', to: back ? 'Surat' : 'Rupaidiha', direction: back ? 'toIndia' : 'toNepal', date: b.date || '2099-01-01', dateLabel: '1 Jan 2099', depTime: '10:00', boardingTime: '10:00',
      boardingName: 'Surat', boarding: 'Surat @ 10:00', boardingCode: 'SRT', stops: [], seats: ids, seatCount: n, fare: { total: 2000 * n }, fields: {} };
  }
  function boot(cust, noPals) {
    var dc = mkDom(), sells = [], replies = [], live = { status: 'expired' }, card = dc.createElement('section'); card.id = 'otCard'; dc.body.appendChild(card);
    var more = cust ? { shgOneTapCust: function () { return true; }, SHG_BOOT: { user: {}, contact: { phone: '+91 79 0000 0000', wa: '9000000000' } } }
      : { OT_CFG: { agents: [], disc: 0, dir: '', cur: 'INR', rate: 1, company: 'SHG-0001', counter: true, csrf: 'x', cc: 'IN' } };
    more.shgApi = { post: function (u, b) {
      if (/paylive/.test(u)) return Promise.resolve(live);
      if (b.action === 'customer_plan') return Promise.resolve(plan(b));
      sells.push(JSON.parse(JSON.stringify(b))); var x = replies.shift(); return x.ok ? Promise.resolve(x.ok) : Promise.reject(x);
    } };
    more.fetch = function (u, o) {
      var b = JSON.parse(o.body), out = b.action === 'bot' ? { ok: true, data: { plan: plan(b), fields: {} } } : (sells.push(b), replies.shift());
      return Promise.resolve({ status: out.ok ? 200 : 409, json: function () { return Promise.resolve(out); } });
    };
    var W = world(dc, more); if (!noPals) W.run(PALS, '46'); if (!cust) W.run(ACTS, '45'); W.run(CARD, '43');
    return { w: W, card: card, sells: sells, replies: replies, $: function (i) { return dc.getElementById(i); }, doc: dc,
      box: function () { return card.querySelector('.ot-pals'); },
      fill: function (nm, ph) { type(dc.getElementById('otName'), nm); type(dc.getElementById('otPhone'), ph); },
      plus: function (n) { for (; n > 0; n--) card.querySelectorAll('.ot-chip--n')[1].click(); } };
  }
  function row(n, s, f) { return { name: n, seat: s, filler: !!f }; }

  console.log('\n2 one-tap card, a desk');
  var k = boot(false); await tick(500);
  check('one person: the card looks as before', !!k.box() && k.box().style.display === 'none');
  check('the box stands outside the AI stub (emptied on every plan)', !k.card.querySelector('.ot-ai').contains(k.box()));
  k.fill('Hari Lal', '9811111111'); k.plus(2); await tick(500);
  check('two taps on +: the chip is there', k.box().style.display === '');
  var nb = open(k.box()); type(nb[0], 'Sita Thapa'); type(nb[1], 'Gita Rai');
  btn(k.card, /भोलि/).click(); await tick(60);
  check('another day: the names and the boxes stay', boxes(k.box())[0] === nb[0] && nb[1].value === 'Gita Rai');
  k.replies.push({ ok: false, error: 'changed', fields: { code: 'plan_changed', plan: plan({ seats: 3, date: '2099-01-05' }) } });
  k.$('otGo').click(); await tick();
  same('the sale carries one row per person, the buyer blank', k.sells[0] && k.sells[0].passengers, [{ name: '' }, { name: 'Sita Thapa' }, { name: 'Gita Rai' }]);
  check('a changed plan: the names stay', /Sita Thapa, Gita Rai \(2\/2\)/.test(k.box().textContent));
  k.replies.push({ ok: false, error: 'busy', fields: { code: 'sale_busy', age: 90 } }, { ok: false, error: 'has one', fields: { code: 'already_sold', first: { pnr: 'P1', people: [row('Hari Lal', 'A1'), row('sita thapa', 'A2')] } } }, { ok: false, error: 'full' });
  k.$('otGo').click(); await tick(60);
  same('a half-dead first sale + OK: names kept (there is no first ticket)', k.sells[2] && k.sells[2].passengers, [{ name: '' }, { name: 'Sita Thapa' }, { name: 'Gita Rai' }]);
  same('"another ticket as well" + OK: nobody of the first ticket again', k.sells[3] && k.sells[3].passengers, [{ name: '' }, { name: '' }, { name: 'Gita Rai' }]);
  check('... with a new key each time', k.sells.length === 4 && k.sells[1].idem !== k.sells[2].idem && k.sells[2].idem !== k.sells[3].idem);
  await tick(60);
  check('no name is ever stored on the phone', !/Sita|Gita/.test(JSON.stringify(k.w.store) + JSON.stringify(k.w.session)));
  k.replies.push({ ok: true, data: { pnr: 'P2', status: 'confirmed', name: 'Hari Lal', phone: '9811111111', seats: ['L1', 'L2', 'L3'], seatLabels: ['A1', 'A2', 'A3'], total: 6000, adminUrl: '/admin/booking-view.php?pnr=P2',
    people: [row('Hari Lal', 'A1'), row('Hari Lal (2)', 'A2', 1), row('Gita <i>Rai</i>', 'A3')] } });
  k.$('otGo').click(); await tick(40);
  var pp = k.card.querySelector('.ot-ppl'), edit = pp && pp.querySelector('a');
  check('done: one line per person with the seat', !!pp && pp.children[0].textContent === '१. Hari Lal · A1' && pp.children[2].textContent === '३. Gita <i>Rai</i> · A3', pp && pp.textContent);
  check('... a missing name: the link opens the booking on its name box', !!edit && edit.getAttribute('href') === '/admin/booking-view.php?pnr=P2#qe-name' && edit.classList.contains('ot-act'));
  check('... no paragraph in it', !!pp && pp.querySelectorAll('p').length === 0);
  btn(k.card, /अर्को टिकट/).click(); await tick(20);
  k.plus(1); await tick(500);
  check('the next passenger starts with no name', k.box().style.display === '' && !/Gita/.test(k.box().textContent) && open(k.box())[0].value === '');
  k.fill('Next One', '9822222222'); await tick(500);
  k.replies.push({ ok: true, data: { pnr: 'P3', status: 'confirmed', name: 'Next One', seats: ['L1', 'L2'], total: 1, adminUrl: '/x', people: [row('Next One', 'A1'), row('Mina', 'A2')] } });
  k.$('otGo').click(); await tick(40);
  check('no name typed: the request is exactly as before', k.sells.length === 6 && !('passengers' in k.sells[5]));
  check('all names known: the list, no edit link', !!k.card.querySelector('.ot-ppl') && !k.card.querySelector('.ot-ppl').querySelector('a'));
  var o = boot(false, true); await tick(500); o.fill('Old Phone', '9811111111'); o.plus(1); await tick(500);
  o.replies.push({ ok: true, data: { pnr: 'P4', status: 'confirmed', seats: ['L1', 'L2'], total: 1, adminUrl: '/x', people: [row('Old Phone', 'A1'), row('Old Phone (2)', 'A2', 1)] } });
  o.$('otGo').click(); await tick(40);
  check('46-pals.js did not load: the card still sells', o.sells.length === 1 && !('passengers' in o.sells[0]) && o.card.classList.contains('is-done') && !!o.card.querySelector('.ot-ppl'));
  btn(o.card, /अर्को टिकट/).click();

  console.log('\n3 one-tap card, a customer');
  var c = boot(true); await tick(500); c.fill('Hari Lal', '9811111111'); c.plus(2); await tick(500);
  nb = open(c.box()); type(nb[0], 'Sita Thapa'); type(nb[1], 'Gita Rai');
  c.replies.push({ message: 'yours', status: 409, fields: { code: 'yours', pnr: 'P5', status: 'confirmed', customer: { passengers: [{ name: 'Hari Lal' }, { name: 'Sita Thapa' }] } } },
    { ok: { pnr: 'P6', status: 'pending', expiresIn: 1, name: 'Hari Lal', phone: '9811111111', seats: ['L4', 'L5', 'L6'], total: 6000, people: [row('Hari Lal', 'A4'), row('Hari Lal (2)', 'A5', 1), row('Gita Rai', 'A6')] } });
  c.$('otGo').click(); await tick(40);
  btn(c.card, /One more/).click(); await tick(40);
  same('"One more": only the people of that ticket are left out', c.sells[1] && [c.sells[1].more, c.sells[1].passengers], ['P5', [{ name: '' }, { name: '' }, { name: 'Gita Rai' }]]);
  check('an unpaid seat: no name list, paying comes first', c.card.classList.contains('is-done') && !c.card.querySelector('.ot-ppl'));
  await tick(1300);
  var hold = btn(c.card, /Hold a seat again/);
  check('the seat ran out: "hold a seat again" is there', !!hold);
  if (hold) hold.click();
  await tick(500);
  check('... and brings the same people', c.box().style.display === '' && /Gita Rai \(1\/2\)/.test(c.box().textContent), c.box().textContent);
  c.replies.push({ ok: { pnr: 'P7', status: 'confirmed', seats: ['L1', 'L2', 'L3'], total: 1, people: [row('Hari Lal', 'A1'), row('Hari Lal (2)', 'A2', 1), row('Gita Rai', 'A3')] } });
  c.$('otGo').click(); await tick(40);
  pp = c.card.querySelector('.ot-ppl'); var wa = pp && pp.querySelectorAll('a').map(function (a) { return a.getAttribute('href'); });
  check('a customer is given the office, no staff link', !!pp && /अफिसलाई भन्नुहोस्/.test(pp.textContent) && wa.length === 2 && /^tel:/.test(wa[0]) && wa[1].indexOf('P7') > 0 && !/admin/.test(wa.join()));
  btn(c.card, /अर्को टिकट/).click(); await tick(40); c.plus(1); await tick(500); type(open(c.box())[0], 'Left Over');
  c.w.shgOneTapSet({ dir: 'toIndia', date: '' }); await tick(30);
  check('another direction keeps the names', /Left Over/.test(c.box().textContent));
  c.w.shgOneTapSet({ name: 'Other Person', phone: '9833333333' }); await tick(30);
  check('"book again" for another passenger empties them', !/Left Over/.test(c.box().textContent));

  console.log('\n4 Sajilo quick ticket');
  var QS = rd('assets/js/42-sajilo-quick.js');
  async function sajilo(noPals) {
    var dc = mkDom(), sells = [], replies = [], host = dc.createElement('div'); host.id = 'sjHome'; dc.body.appendChild(host);
    var tag = dc.createElement('script'); tag.setAttribute('src', 'x'); tag.src = 'http://localhost/assets/js/42-sajilo-staff.js?v=1'; dc.querySelector = function (s) { return /42-sajilo-staff/.test(s) ? tag : null; };
    var get = dc.getElementById; dc.getElementById = function (i) { return i === 'sjHome' ? host : get(i); };
    var rep = function (j) { return Promise.resolve({ status: j.ok ? 200 : 409, json: function () { return Promise.resolve(j); } }); };
    var W = world(dc, { fetch: function (u, q) {
      if (/seats\.php/.test(u)) return rep({ ok: true, data: { layout: { decks: [{ rows: [{ left: ['A1'], right: ['A2', 'A3'] }] }] }, available: ['A1', 'A2', 'A3'], female: [] } });
      var b = JSON.parse(q.body); if (b.action === 'plan') { var pl = plan({ seats: (b.prefer || []).length || 1, date: b.date }); return rep({ ok: true, data: pl }); }
      sells.push(b); return rep(replies.shift());
    } });
    if (!noPals) W.run(PALS); W.run(ACTS); W.run(rd('assets/js/41-sajilo.js')); W.run(rd('assets/js/42-sajilo-staff.js'));
    host.setAttribute('data-role', 'quick');
    W.SHGSajilo.home(host, { v: 1, sj_role: 'quick', role: 'counter', name: 'Desk', code: null, csrf: 'x', npr_per_inr: 1.6, buses: [] });
    W.run(QS); (dc.head.querySelector('script') || { onload: function () {} }).onload();
    var cta = function () { return host.querySelector('.sj-cta'); }, set = function (i, v) { var x = get(i); x.value = v; (x.oninput || x.onchange).call(x); };
    cta().click(); await tick(40);
    var seats = host.querySelectorAll('.sj-seat').filter(function (x) { return x.tagName === 'BUTTON'; }); seats[0].click(); seats[1].click();
    set('sjN', 'Hari Lal'); set('sjP', '9811111111'); cta().click(); await tick(40); set('sjA', 'SHG-0001');
    return { host: host, sells: sells, replies: replies, cta: cta };
  }
  var sj = await sajilo(); var sb = open(sj.host); type(sb[0], 'Sita Thapa');
  sj.replies.push({ ok: false, error: 'has one', fields: { code: 'already_sold', first: { pnr: 'P1', people: [row('Hari Lal', 'A1'), row('Mina', 'A2')] } } },
    { ok: true, data: { pnr: 'P8', seats: ['A1', 'A2'], whatsapp: { sent: true }, adminUrl: '/admin/booking-view.php?pnr=P8', people: [row('Hari Lal', 'A1'), row('Hari Lal (2)', 'A2', 1)] } });
  sj.cta().click(); await tick(60);
  same('the confirm step sends the name, again after "another ticket"', sj.sells.map(function (x) { return x.passengers; }), [[{ name: '' }, { name: 'Sita Thapa' }], [{ name: '' }, { name: 'Sita Thapa' }]]);
  check('done: link to the name box', sj.host.querySelectorAll('a').some(function (a) { return a.getAttribute('href') === '/admin/booking-view.php?pnr=P8#qe-name'; }), sj.host.textContent.slice(0, 160));
  var s2 = await sajilo(true); s2.replies.push({ ok: true, data: { pnr: 'P9', seats: ['A1'], whatsapp: {} } }); s2.cta().click(); await tick(60);
  check('without 46-pals.js it sells as before', s2.sells.length === 1 && !('passengers' in s2.sells[0]) && /P9/.test(s2.host.textContent));
  check('42-sajilo-quick.js is inside its 15,360 bytes', fs.statSync(path.join(ROOT, 'assets/js/42-sajilo-quick.js')).size <= 15360);

  console.log('\n5 admin/quick-ticket.php');
  var page = rd('admin/quick-ticket.php'), from = page.indexOf('  var pals = null;'), cut = page.slice(from, page.indexOf('\n', page.indexOf('  function palRows()', from)) + 1);
  var qd = mkDom(), slot = qd.createElement('div'); slot.id = 'qtPals'; qd.body.appendChild(slot);
  var qw = world(qd); qw.run("var $=function(s){return document.getElementById(s.slice(1))},st={seats:2};" + cut);
  check('the page script runs before 46-pals.js: no box, no error, nothing sent', from > 0 && qw.palsBox() === null && qw.palRows() === null);
  qw.run(PALS); qw.palsBox().sync(2); qw.palsBox();
  check('... once the file is there the box comes, one time', slot.children.length === 1 && slot.children[0].style.display === '');
  type(open(slot)[0], 'Sita Thapa');
  same('... and its names go with the sale', qw.palRows(), [{ name: '' }, { name: 'Sita Thapa' }]);

  console.log('\n  tix2-pals: ' + pass + ' passed, ' + fail + ' failed');
  process.exit(fail ? 1 : 0);
})().catch(function (e) { console.log('  FAIL  crashed - ' + (e && e.stack || e)); process.exit(1); });
