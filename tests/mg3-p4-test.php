<?php
/**
 * =====================================================================
 *  mg3-p4-test.php — 5 Dec 2026 (mg3 pick p4). The customer one-tap
 *  card (43-onetap.js #otCard on the app home):
 *
 *    A  name + mobile start from shg:pax (the onboarding / last ticket),
 *       browser autofill on the customer card only, the first ticket
 *       leaves shg:pax for the next visit (never over an existing one)
 *    B  the Sajilo home's "सिट हेर्नुहोस्" carries the bus row's direction
 *       + date to the card (shgOneTapSet / shgOneTapLand) and lands with
 *       focus and one orange ring; its 3 steps read name · mobile · ⚡
 *    C  the card stands right under #sjCust (order -8), not a screen below
 *    D  no dead ⚡: greyed-but-tappable while not ready, a tap shakes and
 *       focuses the missing box and NEVER sends customer_sell
 *    E  motion: html[data-motion=reduced] and prefers-reduced-motion stop
 *       the ring / shake / flash and the sale's vibration
 *    F  the ⚡AI / 📞 FABs step aside over #otCard and #sjCust (fab-quiet)
 *
 *  Static checks + the real 43-onetap.js run in node's vm over a small DOM
 *  shim with a fake shgApi (no network, no database rows, no real sale).
 *
 *    php -c <ini> tests/mg3-p4-test.php
 * =====================================================================
 */
declare(strict_types=1);
if (PHP_SAPI !== 'cli') { http_response_code(403); exit('CLI only.'); }

$ROOT = dirname(__DIR__);
$PASS = 0; $FAIL = 0;
function check(string $l, bool $ok, string $extra = ''): void {
    global $PASS, $FAIL;
    if ($ok) { $PASS++; echo "  PASS  $l" . ($extra !== '' ? " — $extra" : '') . "\n"; }
    else     { $FAIL++; echo "  FAIL  $l" . ($extra !== '' ? " — $extra" : '') . "\n"; }
}
function section(string $s): void { echo "-- $s --\n"; }

$js  = (string) file_get_contents($ROOT . '/assets/js/43-onetap.js');
$css = (string) file_get_contents($ROOT . '/assets/css/onetap.css');
$sj  = (string) file_get_contents($ROOT . '/assets/js/41-sajilo.js');
$rt  = (string) file_get_contents($ROOT . '/assets/js/05-router.js');

echo "\n=== mg3-p4: customer one-tap card ===\n\n";

section('static: 43-onetap.js');
check('ES5: no arrow functions / let / const', !preg_match('~=>|\blet\s|\bconst\s~', $js));
check('no innerHTML', !str_contains($js, 'innerHTML'));
check('A seed from shg:pax only on the customer card, only while both boxes are empty', str_contains($js, "if (!C.cust || s.name.trim() || digits(s.phone)) return false;") && str_contains($js, "localStorage.getItem('shg:pax')"));
check('A re-seed on shg:onboarded', str_contains($js, "w.addEventListener('shg:onboarded'"));
check('A autocomplete name / tel-national on the customer card, off on a desk', str_contains($js, "autocomplete: C.cust ? 'name' : 'off'") && str_contains($js, "autocomplete: C.cust ? 'tel-national' : 'off'"));
check('A the first ticket keeps shg:pax, never over an existing record', str_contains($js, "if (w.localStorage.getItem('shg:pax')) return;") && str_contains($js, 'if (C.cust) paxKeep(x);'));
check('B shgOneTapSet + shgOneTapLand (customer mode only)', str_contains($js, 'w.shgOneTapSet = function (o)') && str_contains($js, 'w.shgOneTapLand = function (dir, date, who)') && strpos($js, 'w.shgOneTapSet') > strpos($js, "  if (C.cust) {\n    /* the onboarding"));
check('D the button locks only while selling; aria-disabled + is-wait otherwise', str_contains($js, 'el.go.disabled = !!s.busy;') && str_contains($js, "el.go.setAttribute('aria-disabled', r.ok ? 'false' : 'true');") && str_contains($js, "el.go.classList.toggle('is-wait', !r.ok);"));
check('D sell() returns before any request when not ready', (bool) preg_match('~if \(!r\.ok\) \{.*?return;\s*\}\s*el\.name\.removeAttribute~s', $js));
check('E motion asked at each use (RMf, html[data-motion])', str_contains($js, 'function RMf()') && str_contains($js, "getAttribute('data-motion') === 'reduced'") && !preg_match('~\bRM\b(?!f)~', $js));
check('E the sale only vibrates with motion on', str_contains($js, 'if (!RMf() && w.navigator.vibrate)'));

section('static: onetap.css');
check('C card + its button order -10 on the customer home (hf1: before the Sajilo card)', str_contains($css, 'html.ot-cust-on #view-home > #quick-ticket,html.ot-cust-on #view-home > #otMore{order:-10 !important}'));
check('D greyed while waiting (:disabled or .is-wait)', str_contains($css, '.ot-go:disabled,.ot-go.is-wait{'));
check('ring / shake / pop / flash keyframes', str_contains($css, '.ot-land{animation:otLand') && str_contains($css, '.ot-shake{animation:otShake') && str_contains($css, '.ot-chg{animation:otChg') && str_contains($css, '@keyframes otLand') && str_contains($css, '@keyframes otShake') && str_contains($css, '@keyframes otChg') && str_contains($css, '@keyframes otStubIn'));
check('E prefers-reduced-motion covers the card itself (.ot-land) too', str_contains($css, '.ot,.ot *,.ot *::before,.ot *::after{animation:none!important;transition:none!important}'));
check("E html[data-motion='reduced'] block", str_contains($css, ":root[data-motion='reduced'] .ot,:root[data-motion='reduced'] .ot *"));
check('the stub pop does not reuse .ot-in (the input class)', !str_contains($js, "classList.add('ot-in')") && str_contains($js, "classList.add('ot-pop-in')"));

section('static: 41-sajilo.js + 05-router.js');
check('B bus row passes its date; go() lands on the one-tap card first', str_contains($sj, 'go(dir)') && str_contains($sj, "function go(dir,dt){if(fn('shgOneTapLand')&&w.shgOneTapLand(dir,dt))return;"));
check('B steps read name · mobile · ⚡ with the one-tap card', str_contains($sj, "fn('shgOneTapLand')?['c_o1','c_o2','c_o3']:['c_s1','date','c_s3']") && str_contains($js, "c_o1: 'नाम · Name'") && str_contains($js, "c_o3: '⚡ एक ट्याप · One tap'"));
check('B the Sajilo home can be redrawn (shgSjCust)', str_contains($sj, 'w.shgSjCust=mount;') && str_contains($js, 'w.shgSjCust()'));
check('41-sajilo.js stays <= 15 KB (sajilo1 budget)', strlen($sj) <= 15360, strlen($sj) . ' B');
check('41-sajilo.js ES5', !str_contains($sj, '=>') && preg_match('/(?<![\w$.])(let|const|class)\s+[A-Za-z_$]/', $sj) !== 1 && !str_contains($sj, '`'));
check('F fab-quiet watches #otCard and #sjCust', str_contains($rt, "document.getElementById('otCard'), document.getElementById('sjCust')].filter(Boolean)"));

/* ---------------- the real script in node ---------------- */
$node = trim((string) @shell_exec(stripos(PHP_OS, 'WIN') === 0 ? 'where node 2>NUL' : 'command -v node 2>/dev/null'));
$node = $node === '' ? '' : (string) strtok($node, "\r\n");
if ($node === '') {
    section('node run (skipped: no node)');
} else {
    section('node run: 43-onetap.js over a DOM shim, fake shgApi');
    foreach (['assets/js/43-onetap.js', 'assets/js/41-sajilo.js', 'assets/js/05-router.js'] as $f) {
        $o = []; $rc = 0;
        exec(escapeshellarg($node) . ' --check ' . escapeshellarg($ROOT . '/' . $f) . ' 2>&1', $o, $rc);
        check("node --check $f", $rc === 0, implode(' ', $o));
    }
    $harness = <<<'JS'
'use strict';
var vm = require('vm'), fs = require('fs');
var SRC = fs.readFileSync(process.argv[2], 'utf8');
function out(ok, l, x) { console.log((ok ? 'OK ' : 'NO ') + l + (x !== undefined ? ' :: ' + x : '')); }
function tick(ms) { return new Promise(function (r) { setTimeout(r, ms || 30); }); }

function mkDom() {
  var doc = { activeElement: null };
  function El(tag) {
    this.nodeType = 1; this.tagName = String(tag).toUpperCase(); this.attrs = {}; this.childNodes = []; this.parentNode = null;
    this.ls = {}; this._value = undefined; this.disabled = false; this.offsetWidth = 0;
    var me = this;
    this.classList = {
      list: function () { return (me.attrs['class'] || '').split(/\s+/).filter(Boolean); },
      contains: function (c) { return this.list().indexOf(c) >= 0; },
      add: function (c) { var l = this.list(); if (l.indexOf(c) < 0) l.push(c); me.attrs['class'] = l.join(' '); },
      remove: function (c) { me.attrs['class'] = this.list().filter(function (x) { return x !== c; }).join(' '); },
      toggle: function (c, f) { var on = f === undefined ? !this.contains(c) : !!f; if (on) this.add(c); else this.remove(c); return on; }
    };
  }
  El.prototype = {
    setAttribute: function (k, v) { this.attrs[k] = String(v); },
    getAttribute: function (k) { return this.attrs.hasOwnProperty(k) ? this.attrs[k] : null; },
    removeAttribute: function (k) { delete this.attrs[k]; },
    hasAttribute: function (k) { return this.attrs.hasOwnProperty(k); },
    appendChild: function (c) { if (c.parentNode) c.parentNode.removeChild(c); c.parentNode = this; this.childNodes.push(c); return c; },
    removeChild: function (c) { var i = this.childNodes.indexOf(c); if (i >= 0) this.childNodes.splice(i, 1); c.parentNode = null; return c; },
    insertBefore: function (c, ref) { if (c.parentNode) c.parentNode.removeChild(c); var i = this.childNodes.indexOf(ref); c.parentNode = this; if (i < 0) this.childNodes.push(c); else this.childNodes.splice(i, 0, c); return c; },
    get children() { return this.childNodes.filter(function (n) { return n.nodeType === 1; }); },
    get firstChild() { return this.childNodes[0] || null; },
    get nextElementSibling() { var p = this.parentNode; if (!p) return null; var k = p.children, i = k.indexOf(this); return k[i + 1] || null; },
    get textContent() { return this.childNodes.map(function (n) { return n.nodeType === 3 ? n.nodeValue : n.textContent; }).join(''); },
    set textContent(v) { this.childNodes.forEach(function (n) { n.parentNode = null; }); this.childNodes = []; if (v !== '' && v != null) this.appendChild(new Txt(String(v))); },
    get className() { return this.attrs['class'] || ''; },
    set className(v) { this.attrs['class'] = String(v); },
    get id() { return this.attrs.id || ''; },
    get hidden() { return this.attrs.hasOwnProperty('hidden'); },
    set hidden(v) { if (v) this.attrs.hidden = ''; else delete this.attrs.hidden; },
    get value() { return this._value !== undefined ? this._value : (this.attrs.value || ''); },
    set value(v) { this._value = String(v); },
    addEventListener: function (t, f) { (this.ls[t] = this.ls[t] || []).push(f); },
    removeEventListener: function (t, f) { var a = this.ls[t] || []; var i = a.indexOf(f); if (i >= 0) a.splice(i, 1); },
    fire: function (t, ev) { ev = ev || {}; ev.type = t; ev.preventDefault = function () {}; ev.target = this; (this.ls[t] || []).slice().forEach(function (f) { f(ev); }); },
    focus: function () { doc.activeElement = this; },
    getBoundingClientRect: function () { return { top: 400, bottom: 900, left: 0, right: 375, width: 375, height: 500 }; },
    scrollIntoView: function () {},
    querySelectorAll: function (sel) { var res = [], parts = parse(sel); walk(this, function (n) { if (matches(n, parts)) res.push(n); }); return res; },
    querySelector: function (sel) { return this.querySelectorAll(sel)[0] || null; }
  };
  function Txt(v) { this.nodeType = 3; this.nodeValue = v; this.parentNode = null; }
  function walk(n, f) { n.childNodes.forEach(function (c) { if (c.nodeType === 1) { f(c); walk(c, f); } }); }
  function parse(sel) { return sel.trim().replace(/\s*>\s*/g, ' > ').split(/\s+/); }
  function simple(n, s) {
    var m = s.match(/^([a-z0-9]*)((?:[.#][\w-]+)*)$/i); if (!m) return false;
    if (m[1] && n.tagName !== m[1].toUpperCase()) return false;
    var bits = m[2].match(/[.#][\w-]+/g) || [];
    for (var i = 0; i < bits.length; i++) {
      if (bits[i][0] === '.' && !n.classList.contains(bits[i].slice(1))) return false;
      if (bits[i][0] === '#' && n.id !== bits[i].slice(1)) return false;
    }
    return true;
  }
  function matches(n, parts) {
    var i = parts.length - 1;
    if (!simple(n, parts[i])) return false;
    var cur = n; i--;
    while (i >= 0) {
      if (parts[i] === '>') { i--; cur = cur.parentNode; if (!cur || cur.nodeType !== 1 || !simple(cur, parts[i])) return false; i--; continue; }
      cur = cur.parentNode;
      while (cur && cur.nodeType === 1 && !simple(cur, parts[i])) cur = cur.parentNode;
      if (!cur || cur.nodeType !== 1) return false;
      i--;
    }
    return true;
  }
  doc.documentElement = new El('html');
  doc.body = new El('body'); doc.documentElement.appendChild(doc.body);
  doc.createElement = function (t) { return new El(t); };
  if (!doc.addEventListener) doc.addEventListener = function () {}; // tix1: the card listens for the page coming back into view
  doc.createTextNode = function (v) { return new Txt(String(v)); };
  doc.getElementById = function (id) { var r = null; walk(doc.documentElement, function (n) { if (!r && n.id === id) r = n; }); return r; };
  doc.querySelector = function (s) { return doc.documentElement.querySelector(s); };
  return doc;
}

function plan(dir) {
  var back = dir === 'toIndia';
  return { from: back ? 'Rupaidiha' : 'Surat', to: back ? 'Surat' : 'Rupaidiha', direction: back ? 'toIndia' : 'toNepal', date: '2099-01-01', dateLabel: '1 Jan',
    depTime: '10:00', boardingTime: '10:00', boardingName: back ? 'Rupaidiha' : 'Surat', boarding: (back ? 'Rupaidiha' : 'Surat') + ' @ 10:00', boardingCode: 'X',
    stops: [], seats: ['A1'], seatCount: 1, fare: { total: back ? 2600 : 2500 }, fields: {} };
}

function boot(o) {
  o = o || {};
  var doc = mkDom(), calls = [], ls = {}, vib = [], hap = [], sjAdd = [], sjMount = 0, wls = {};
  if (o.pax) ls['shg:pax'] = JSON.stringify(o.pax);
  if (o.motion) doc.documentElement.setAttribute('data-motion', o.motion);
  var qt = doc.createElement('section'); qt.setAttribute('id', 'quickTicket');
  var card = doc.createElement('section'); card.setAttribute('id', 'otCard'); card.setAttribute('class', 'ot ot--cust'); card.hidden = true;
  qt.appendChild(card); doc.body.appendChild(qt);
  var w = {
    document: doc, console: console, Date: Date, Math: Math, JSON: JSON, Object: Object, String: String, Array: Array, RegExp: RegExp, Promise: Promise,
    URLSearchParams: URLSearchParams, setTimeout: setTimeout, clearTimeout: clearTimeout, setInterval: setInterval, clearInterval: clearInterval, encodeURIComponent: encodeURIComponent,
    location: { search: '' }, pageYOffset: 0,
    navigator: { vibrate: function (p) { vib.push(p); return true; } },
    matchMedia: function () { return { matches: !!o.osReduce }; },
    scrollTo: function () {},
    localStorage: { getItem: function (k) { return ls.hasOwnProperty(k) ? ls[k] : null; }, setItem: function (k, v) { ls[k] = String(v); }, removeItem: function (k) { delete ls[k]; } },
    addEventListener: function (t, f) { (wls[t] = wls[t] || []).push(f); },
    dispatch: function (t) { (wls[t] || []).forEach(function (f) { f({ type: t }); }); },
    SHG_BOOT: { user: o.user || {} },
    shgHaptic: function (k) { hap.push(k); },
    SHGSajilo: { add: function (x) { sjAdd.push(x); } },
    shgSjCust: function () { sjMount++; },
    shgApi: { post: function (path, body) {
      calls.push(body);
      if (body.action === 'customer_plan') return Promise.resolve(plan(body.direction || 'toNepal'));
      if (body.action === 'customer_sell') return new Promise(function (res) { setTimeout(function () { res({ pnr: 'MG3P4', seats: ['A1'], name: body.name, phone: body.phone, route: 'Surat → Rupaidiha', dateLabel: '1 Jan', total: 2500, status: 'confirmed', whatsapp: {} }); }, 40); });
      return Promise.reject(new Error('unexpected'));
    } }
  };
  if (o.desk) w.OT_CFG = { cust: false, me: {}, cc: 'IN', agents: [], disc: 0, dir: '', cur: 'INR', rate: 1, company: 'CO', counter: true, csrf: '' };
  else w.shgOneTapCust = function () { return true; };
  if (o.desk) w.fetch = function (u, req) { calls.push(JSON.parse(req.body)); return Promise.resolve({ status: 200, json: function () { return Promise.resolve({ ok: true, data: { plan: plan('toNepal'), fields: {} } }); } }); };
  w.window = w;
  vm.createContext(w);
  vm.runInContext(SRC, w);
  var $ = function (id) { return doc.getElementById(id); };
  return { w: w, doc: doc, $: $, calls: calls, ls: ls, vib: vib, hap: hap, sjAdd: sjAdd, sjMount: function () { return sjMount; },
    sells: function () { return calls.filter(function (c) { return c.action === 'customer_sell' || c.action === 'sell'; }).length; },
    plans: function () { return calls.filter(function (c) { return c.action === 'customer_plan' || c.action === 'bot'; }); } };
}

(async function () {
  /* A fresh phone: empty card, ⚡ tappable but waiting, a tap never sells */
  var a = boot();
  await tick();
  var go = a.$('otGo'), nm = a.$('otName'), ph = a.$('otPhone');
  out(!!go && !!nm && !!ph, 'A0 the card is drawn (otName, otPhone, otGo)');
  out(nm.value === '' && ph.value === '', 'A1 fresh phone: name + mobile empty');
  out(nm.getAttribute('autocomplete') === 'name' && ph.getAttribute('autocomplete') === 'tel-national', 'A2 customer autofill: name / tel-national', nm.getAttribute('autocomplete') + ' / ' + ph.getAttribute('autocomplete'));
  out(go.disabled === false && go.getAttribute('aria-disabled') === 'true' && go.classList.contains('is-wait'), 'D1 ⚡ not disabled, aria-disabled + is-wait while not ready', go.disabled + ' ' + go.getAttribute('aria-disabled') + ' ' + go.className);
  go.focus();   // the finger is on ⚡, not in a box
  go.fire('click');
  out(a.sells() === 0, 'D2 tap with an empty name: no customer_sell request');
  out(a.doc.activeElement === nm && nm.getAttribute('aria-invalid') === 'true', 'D3 the tap focuses #otName (aria-invalid)');
  out(nm.classList.contains('ot-shake') && a.hap.indexOf('error') >= 0, 'D4 the name box shakes + error buzz');
  nm.value = 'Sita Sharma'; nm.fire('input');
  ph.value = '98000'; ph.fire('input');
  go.fire('click');
  out(a.sells() === 0 && a.doc.activeElement === ph && ph.classList.contains('ot-shake'), 'D5 a 5-digit mobile: no request, #otPhone focused + shaking');
  ph.fire('keydown', { key: 'Enter' });
  out(a.sells() === 0, 'D6 Enter in the mobile box with 5 digits: no request');
  out(a.sjAdd.length === 1 && a.sjAdd[0].ne && a.sjAdd[0].ne.c_o1 === 'नाम · Name' && a.sjAdd[0].en.c_o3 === '⚡ One tap' && a.sjMount() === 1, 'B1 the Sajilo steps get name · mobile · ⚡ and the home redraws');
  out(typeof a.w.shgOneTapSet === 'function' && typeof a.w.shgOneTapLand === 'function', 'B2 shgOneTapSet / shgOneTapLand exist in customer mode');

  /* B a Sajilo bus row lands here: direction + date, a fresh plan, focus, one ring */
  var b = boot();
  await tick();
  b.doc.documentElement.classList.add('ot-cust-on');
  var n0 = b.plans().length;
  var landed = b.w.shgOneTapLand('toIndia', '2099-01-02');
  var bgo = b.$('otGo');
  out(landed === true, 'B3 shgOneTapLand handles the tap (41-sajilo keeps its old path only when it returns false)');
  out(bgo.getAttribute('aria-disabled') === 'true', 'B4 the old plan can not be sold while the new one loads');
  bgo.fire('click');
  out(b.sells() === 0, 'B5 a tap meanwhile sends no sale');
  out(b.$('otCard').classList.contains('ot-land') && b.doc.activeElement === b.$('otName'), 'B6 orange ring + focus in #otName');
  await tick();
  var pl = b.plans().slice(n0);
  var lastPlan = pl[pl.length - 1] || {};
  out(lastPlan.direction === 'toIndia' && lastPlan.date === '2099-01-02', 'B7 the new plan asks for the row\'s direction + date', JSON.stringify({ d: lastPlan.direction, t: lastPlan.date }));
  out(/Rupaidiha\s*→\s*Surat/.test((b.$('otCard').querySelector('.ot-route') || { textContent: '' }).textContent), 'B8 the card route reads Rupaidiha → Surat');
  out(!!b.$('otCard').querySelector('.ot-fare b.ot-chg'), 'B9 the changed fare flashes once (.ot-chg)');
  await tick(950);
  out(!b.$('otCard').classList.contains('ot-land'), 'B10 the ring is gone after 900 ms');
  b.w.shgOneTapLand('toNepal', '1999-01-01');
  await tick();
  var lp = b.plans()[b.plans().length - 1];
  out(lp.direction === 'toNepal' && lp.date === '', 'B11 a past date is dropped (the AI picks the next bus)');
  b.doc.documentElement.classList.remove('ot-cust-on');
  out(b.w.shgOneTapLand('toIndia', '') === false, 'B12 without html.ot-cust-on the Sajilo row keeps its SmartBook path');
  /* "Choose my own seat" (#otMore -> html.ot-full) hides the card: the row must open SmartBook, not the hidden card */
  b.doc.documentElement.classList.add('ot-cust-on');
  b.doc.documentElement.classList.add('ot-full');
  var nF = b.plans().length;
  b.$('otCard').classList.remove('ot-land');
  out(b.w.shgOneTapLand('toIndia', '2099-01-03') === false, 'B15 html.ot-full (card hidden): shgOneTapLand returns false so go() opens SmartBook');
  await tick();
  out(b.plans().length === nF && !b.$('otCard').classList.contains('ot-land'), 'B16 html.ot-full: no new plan, no ring on the hidden card');
  b.doc.documentElement.classList.remove('ot-full');
  b.doc.documentElement.classList.remove('ot-cust-on');

  /* A shg:pax prefill, ready ⚡, the sale vibrates, the record is kept */
  var c = boot({ pax: { people: [{ name: 'Test Ram' }], phone: '9800000000', country: 'NP' } });
  await tick();
  var cgo = c.$('otGo');
  out(c.$('otName').value === 'Test Ram' && c.$('otPhone').value === '9800000000', 'A3 shg:pax prefills name + mobile');
  var np = c.$('otCard').querySelectorAll('button').filter(function (x) { return x.getAttribute('data-cc') === 'NP'; })[0];
  out(!!np && np.getAttribute('aria-pressed') === 'true', 'A4 the country follows shg:pax (NP)');
  out(c.plans()[0] && c.plans()[0].phone === '9800000000' && c.plans()[0].country === 'NP', 'A5 the first plan already uses the remembered mobile');
  out(cgo.getAttribute('aria-disabled') === 'false' && !cgo.classList.contains('is-wait') && cgo.disabled === false, 'D7 ⚡ ready after the plan');
  out(!!c.$('otCard').querySelector('.ot-stub.ot-pop-in'), 'E1 the first plan pops in (motion on)');
  c.doc.documentElement.classList.add('ot-cust-on');
  c.w.shgOneTapLand('', '');
  out(c.doc.activeElement === cgo, 'B13 name + mobile filled: the landing focuses ⚡');
  cgo.fire('click');
  out(c.sells() === 1 && cgo.disabled === true, 'D8 ready: exactly one customer_sell, the button locks while selling');
  cgo.fire('click');
  out(c.sells() === 1, 'D9 a second tap while selling sends nothing');
  await tick(80);
  out(c.$('otCard').classList.contains('is-done') && c.vib.length === 1, 'E2 ticket shown, one vibration (motion on)');
  out(JSON.parse(c.ls['shg:pax']).people[0].name === 'Test Ram' && !JSON.parse(c.ls['shg:pax']).src, 'A6 an existing shg:pax is never overwritten');

  /* A no shg:pax yet: the first ticket keeps one */
  var e = boot();
  await tick();
  e.$('otName').value = 'Hari Lal'; e.$('otName').fire('input');
  e.$('otPhone').value = '9811111111'; e.$('otPhone').fire('input');
  await tick(300);
  e.$('otGo').fire('click');
  await tick(80);
  var rec = e.ls['shg:pax'] ? JSON.parse(e.ls['shg:pax']) : null;
  out(e.sells() === 1 && !!rec && rec.people[0].name === 'Hari Lal' && rec.phone === '9811111111' && rec.country === 'IN' && rec.src === 'onetap', 'A7 the first ticket leaves shg:pax (name, phone, IN)', JSON.stringify(rec));

  /* A shg:onboarded after the card was drawn */
  var f = boot();
  await tick();
  f.ls['shg:pax'] = JSON.stringify({ people: [{ name: 'Gita Rai' }], phone: '9822222222', country: 'NP' });
  f.w.dispatch('shg:onboarded');
  out(f.$('otName').value === 'Gita Rai' && f.$('otPhone').value === '9822222222', 'A8 shg:onboarded fills the still-empty card');
  var g2 = boot();
  await tick();
  g2.$('otName').value = 'Typed Name'; g2.$('otName').fire('input');
  g2.ls['shg:pax'] = JSON.stringify({ people: [{ name: 'Gita Rai' }], phone: '9822222222', country: 'NP' });
  g2.w.dispatch('shg:onboarded');
  out(g2.$('otName').value === 'Typed Name' && g2.$('otPhone').value === '', 'A9 never over a typed box');

  /* E html[data-motion=reduced]: no ring, no shake, no flash, no vibration */
  var m = boot({ motion: 'reduced', pax: { people: [{ name: 'Test Ram' }], phone: '9800000000', country: 'IN' } });
  await tick();
  out(!m.$('otCard').querySelector('.ot-pop-in'), 'E3 reduced: no pop-in');
  m.doc.documentElement.classList.add('ot-cust-on');
  m.w.shgOneTapLand('toIndia', '');
  out(!m.$('otCard').classList.contains('ot-land'), 'E4 reduced: no orange ring');
  await tick();
  out(!m.$('otCard').querySelector('.ot-chg'), 'E5 reduced: no flash');
  m.$('otName').value = ''; m.$('otName').fire('input');
  m.$('otGo').fire('click');
  out(m.sells() === 0 && !m.$('otName').classList.contains('ot-shake') && m.hap.length === 0 && m.doc.activeElement === m.$('otName'), 'E6 reduced: focus without shake or buzz, no request');
  m.$('otName').value = 'Test Ram'; m.$('otName').fire('input');
  await tick(500);
  m.$('otGo').fire('click');
  await tick(80);
  out(m.sells() === 1 && m.$('otCard').classList.contains('is-done') && m.vib.length === 0, 'E7 reduced: the sale does not vibrate');
  var os = boot({ osReduce: true });
  await tick();
  os.doc.documentElement.classList.add('ot-cust-on');
  os.w.shgOneTapLand('toIndia', '');
  out(!os.$('otCard').classList.contains('ot-land'), 'E8 phone reduce-motion: no orange ring');

  /* G a desk: no seed from shg:pax, no autofill, no customer hooks */
  var dk = boot({ desk: true, pax: { people: [{ name: 'Test Ram' }], phone: '9800000000', country: 'NP' } });
  await tick();
  out(dk.$('otName').value === '' && dk.$('otPhone').value === '', 'G1 a desk never starts from shg:pax');
  out(dk.$('otName').getAttribute('autocomplete') === 'off' && dk.$('otPhone').getAttribute('autocomplete') === 'off', 'G2 a desk keeps autocomplete off');
  out(typeof dk.w.shgOneTapSet !== 'function' && typeof dk.w.shgOneTapLand !== 'function' && dk.sjAdd.length === 0, 'G3 no Sajilo hooks on a desk');
  dk.$('otGo').fire('click');
  out(dk.sells() === 0, 'G4 a desk tap with no name sends nothing');
  console.log('END');
})().catch(function (e) { console.log('NO harness crashed :: ' + (e && e.stack || e)); console.log('END'); });
JS;
    $tmp = tempnam(sys_get_temp_dir(), 'mg3p4');
    $hf = $tmp . '.js';
    @unlink($tmp);
    file_put_contents($hf, $harness);
    $o = []; $rc = 0;
    exec(escapeshellarg($node) . ' ' . escapeshellarg($hf) . ' ' . escapeshellarg($ROOT . '/assets/js/43-onetap.js') . ' 2>&1', $o, $rc);
    @unlink($hf);
    $ended = false;
    foreach ($o as $line) {
        if ($line === 'END') { $ended = true; continue; }
        if (str_starts_with($line, 'OK ') || str_starts_with($line, 'NO ')) {
            $parts = explode(' :: ', substr($line, 3), 2);
            check($parts[0], str_starts_with($line, 'OK '), $parts[1] ?? '');
        } else {
            echo "        $line\n";
        }
    }
    check('the node run finished', $ended && $rc === 0, 'exit ' . $rc);
}

echo "\n  mg3-p4: $PASS passed, $FAIL failed\n";
exit($FAIL > 0 ? 1 : 0);
