/**
 * =====================================================================
 *  pay1-js-test.js — the browser side of the one payment page (pay1,
 *  30 Nov 2026), run in node on the real source (functions are cut out of
 *  the shipped files and run in a sandbox with small stubs).
 *
 *   A  PaySheet.appLink(u, app) = pg2's own output byte for byte;
 *      appLink(u, app, 'mupi') differs ONLY in the fallback parameter name
 *   B  27-smartbook.js: with onePay the Online answer never opens the popup;
 *      showPayLink sends r.payUrl (the .in link); watchHeld hands the
 *      confirmed booking to showTicket (+ SB_AFTER) and stops on expiry
 *   C  07-checkout.js: shgPayGo -> the keyed pay page with the switch on,
 *      pvOpenForm with it off; coServerExtras keeps the server's pay box
 *      only with the switch on; tkGoldPay's tap link (QR content unkeyed)
 *   D  08-signin.js: the "Verify on WhatsApp" card waits for THAT ticket's
 *      screen (shg:nudgeNext), once
 *
 *    node tests/pay1-js-test.js
 * =====================================================================
 */
'use strict';
const fs = require('fs');
const path = require('path');
const vm = require('vm');

const ROOT = path.join(__dirname, '..');
let pass = 0, fail = 0;
function check(label, ok, extra) {
  if (ok) { pass++; console.log('  PASS  ' + label); }
  else { fail++; console.log('  FAIL  ' + label + (extra ? ' — ' + String(extra).slice(0, 400) : '')); }
}
const read = (f) => fs.readFileSync(path.join(ROOT, f), 'utf8');

/** Cut "function name(...) { ... }" out of a source (strings, comments and regex literals skipped while counting braces). */
function cut(src, name) {
  const start = src.indexOf('function ' + name + '(');
  if (start < 0) throw new Error('no function ' + name);
  let i = src.indexOf('{', start), depth = 0, prev = '';
  for (; i < src.length; i++) {
    const c = src[i];
    if (c === '"' || c === "'" || c === '`') {
      const q = c; i++;
      while (i < src.length && src[i] !== q) { if (src[i] === '\\') i++; i++; }
      prev = q; continue;
    }
    if (c === '/' && src[i + 1] === '/') { while (i < src.length && src[i] !== '\n') i++; continue; }
    if (c === '/' && src[i + 1] === '*') { i = src.indexOf('*/', i + 2) + 1; continue; }
    if (c === '/' && /[(,=:[!&|?{};]/.test(prev)) {            // a regex literal
      i++; let cls = false;
      while (i < src.length && (src[i] !== '/' || cls)) { if (src[i] === '\\') i++; else if (src[i] === '[') cls = true; else if (src[i] === ']') cls = false; i++; }
      prev = '/'; continue;
    }
    if (c === '{') depth++;
    if (c === '}') { depth--; if (depth === 0) return src.slice(start, i + 1); }
    if (!/\s/.test(c)) prev = c;
  }
  throw new Error('unbalanced ' + name);
}

/* ---------------- A. PaySheet.appLink ---------------- */
console.log('\n-- A. PaySheet.appLink --');
const ps = read('includes/paysheet.php');
const APPS = { gpay: ['GPay', '#1a73e8', 'G', 'com.google.android.apps.nbu.paisa.user', 'gpay://upi/pay?'], phonepe: ['PhonePe', '#5f259f', 'Pe', 'com.phonepe.app', 'phonepe://pay?'] };
/* pg2's own appLink (the base, c3a3977c) - the reference the shipped one must equal with no third argument */
const BASE = `function appLink(upi, app) {
    var q = upi.slice(upi.indexOf('?') + 1), a = APPS[app];
    if (!a) return upi;
    if (android) {
      var u = location.href.split('#')[0].replace(/([?&])upi=[^&]*(&|$)/, function (m, x, y) { return y ? x : ''; });
      return 'intent://pay?' + q + '#Intent;scheme=upi;package=' + a[3] + ';S.browser_fallback_url=' + encodeURIComponent(u + (u.indexOf('?') < 0 ? '?' : '&') + 'upi=' + app) + ';end';
    }
    if (ios) return a[4] + q;
    return upi;
  }`;
const mk = (fnSrc, android, ios, href) => vm.runInNewContext('(' + fnSrc + ')', { APPS, android, ios, location: { href }, encodeURIComponent });
const NEW = cut(ps, 'appLink');
const U = 'upi://pay?pa=lk%40upi&pn=LK&am=2200.00&cu=INR&tn=SHG-2099-1';
let same = true, onlyFb = true;
for (const [android, ios] of [[true, false], [false, true], [false, false]]) {
  for (const href of ['https://x.in/pay.php?pnr=SHG-1&k=abc', 'https://x.in/pay.php?pnr=SHG-1&upi=gpay#upi', 'https://x.in/pay.php?pnr=SHG-1&mupi=phonepe&k=abc']) {
    for (const app of ['gpay', 'phonepe', 'nope']) {
      const b = mk(BASE, android, ios, href)(U, app), n = mk(NEW, android, ios, href)(U, app);
      if (b !== n) same = false;
      const m = mk(NEW, android, ios, href)(U, app, 'mupi');
      if (href.indexOf('upi=gpay') >= 0) continue;   // smartpay drops ?upi= from the address at load (history.replaceState)
      if (android && APPS[app]) {
        if (!/S\.browser_fallback_url=[^;]*mupi%3D/.test(m) || /S\.browser_fallback_url=[^;]*%26upi%3D/.test(m) || m.split(';S.browser_fallback_url=')[0] !== b.split(';S.browser_fallback_url=')[0]) onlyFb = false;
        if ((m.match(/mupi%3D/g) || []).length !== 1 || m.indexOf('mupi%3D' + app + ';') < 0) onlyFb = false;   // the old ?mupi= is replaced, never doubled
      } else if (m !== b) onlyFb = false;
    }
  }
}
check('A appLink(u, app) = pg2\'s output, Android / iPhone / desktop, every app', same);
check('A appLink(u, app, \'mupi\') differs only in the way back (?mupi=<app>, the old one replaced)', onlyFb);

/* ---------------- B. SmartBook ---------------- */
console.log('\n-- B. SmartBook Online --');
const sb = read('assets/js/27-smartbook.js');
check('B the Online answer opens the popup only without onePay', sb.includes("else if (r.pay && !S.onePay) { openPay(r); }") && sb.includes('S.onePay = !!d.onePay;'));
{
  const calls = [];
  const els = {};
  const ctx = {
    S: { onePay: true, cc: 'IN', name: 'N', phone: '9000000001' }, STAFF: { id: 1 }, MODE: 'agent', printNext: false, lastTicket: null,
    esc: (s) => String(s), digits: (s) => String(s).replace(/\D/g, ''), wide: () => true,
    $: (id) => els[id] || (els[id] = { innerHTML: '', hidden: true }),
    document: { querySelector: (q) => (q === '[data-held]' && /data-held="([^"]+)"/.test(els.sbTicket ? els.sbTicket.innerHTML : '') ? { getAttribute: () => /data-held="([^"]+)"/.exec(els.sbTicket.innerHTML)[1] } : (q === '[data-held] .sb-tk-row' ? { textContent: '' } : null)) },
    location: { origin: 'https://shreehariglobal.network' }, window: {}, setTimeout: (f) => { calls.push(['timer']); ctx.__t = f; return 1; }, clearTimeout: () => {},
    api: () => Promise.resolve(ctx.__status), payTicket: () => ({ view: 'v' }), tkMagic: () => calls.push(['magic']), showTicket: (r, fresh) => calls.push(['ticket', r.status, fresh]),
    staffPrint: () => false, say: (m) => calls.push(['say', m]), encodeURIComponent
  };
  ctx.window.SB_AFTER = (r) => calls.push(['after', r.pnr]);
  vm.createContext(ctx);
  vm.runInContext('var HELD = null;\n' + cut(sb, 'showPayLink') + '\n' + cut(sb, 'watchHeld') + '\nthis.showPayLink = showPayLink;', ctx);
  const r = { pnr: 'SHG-2099-1', payPage: '/pay.php?pnr=SHG-2099-1&k=K', payUrl: 'https://www.shreehariglobal.in/pay.php?pnr=SHG-2099-1&k=K', totalLabel: '₹2,200', phone: '9000000001', payKey: 'K' };
  ctx.showPayLink(r);
  const html = els.sbTicket.innerHTML;
  check('B showPayLink sends r.payUrl (.in) on WhatsApp / Copy, the page itself opens relative', html.includes('data-copylink="https://www.shreehariglobal.in/pay.php?pnr=SHG-2099-1&k=K"')
    && html.includes(encodeURIComponent('https://www.shreehariglobal.in/pay.php')) && html.includes('href="/pay.php?pnr=SHG-2099-1&k=K"') && html.includes('Show pay page (QR)') && !html.includes('shreehariglobal.network'));
  ctx.__status = { status: 'pending' };
  (async () => {
    ctx.__t(); await new Promise((res) => setImmediate(res));
    const pendingOk = !calls.some((c) => c[0] === 'ticket');
    ctx.__status = { status: 'confirmed' };
    ctx.__t(); await new Promise((res) => setImmediate(res));
    const t = calls.find((c) => c[0] === 'ticket');
    check('B watchHeld: pending keeps watching; confirmed -> tkMagic + showTicket + SB_AFTER (the desk hand-off)', pendingOk && !!t && t[1] === 'confirmed'
      && calls.some((c) => c[0] === 'magic') && calls.some((c) => c[0] === 'after'), JSON.stringify(calls));
    /* expiry */
    calls.length = 0;
    ctx.showPayLink(r);
    ctx.__status = { status: 'expired' };
    ctx.__t(); await new Promise((res) => setImmediate(res));
    check('B watchHeld: expired -> "held seats released", no ticket', calls.some((c) => c[0] === 'say' && /released/.test(c[1])) && !calls.some((c) => c[0] === 'ticket'), JSON.stringify(calls));
    ctx.S.onePay = false; calls.length = 0; els.sbTicket.innerHTML = '';
    ctx.showPayLink(r);
    check('B onePay off: today\'s card (location.origin + payPage, "Open QR", no watcher)', els.sbTicket.innerHTML.includes('data-copylink="https://shreehariglobal.network/pay.php?pnr=SHG-2099-1&k=K"')
      && els.sbTicket.innerHTML.includes('>Open QR<') && !calls.some((c) => c[0] === 'timer'));
    partC();
  })().catch((e) => { check('B ran: ' + e.message, false); partC(); });
}

/* ---------------- C. checkout / ticket ---------------- */
function partC() {
  console.log('\n-- C. checkout / ticket --');
  const co = read('assets/js/07-checkout.js');
  const ctx = {
    window: { SHG_BOOT: { pay: { one: true, bookFirst: false }, appUrl: 'https://www.shreehariglobal.in', settings: {} } },
    location: { origin: 'https://shreehariglobal.network', href: '' }, DB: { bookings: [] }, URL, encodeURIComponent, String, Number, Math, isCounterSale: () => false,
    pvOpenForm: (id) => { ctx.__pv = id; }, S: () => ({ upiId: 'lk@upi', upiName: 'LK', adminWhatsApp: '919000000000' }), CONFIG: { nprPerInr: 1.6 }
  };
  ctx.SHG_BOOT = ctx.window.SHG_BOOT;
  vm.createContext(ctx);
  vm.runInContext([cut(co, 'coOnePay'), cut(co, 'coBookFirst'), cut(co, 'dlKeyFrom'), cut(co, 'coServerExtras'), cut(co, 'coDueNow'), cut(co, 'tkGoldPay'), cut(co, 'shgPayGo'),
    'this.coServerExtras = coServerExtras; this.tkGoldPay = tkGoldPay; this.shgPayGo = shgPayGo;'].join('\n'), ctx);
  const pend = { id: 'SHG-2099-2', status: 'pending', total: 2200, paidAmount: 0, currency: 'INR', payment: { method: 'upi' },
    pay: { state: 'due', url: '/pay.php?pnr=SHG-2099-2&k=KEY2' } };
  ctx.DB.bookings.push(pend);
  const gp = ctx.tkGoldPay(pend);
  check('C tkGoldPay (pending): the QR content = the PUBLIC pay link on the customer site, the tap = the keyed link',
    gp && gp.kind === 'due' && gp.url === 'https://www.shreehariglobal.in/pay.php?pnr=SHG-2099-2' && gp.tap === '/pay.php?pnr=SHG-2099-2&k=KEY2', JSON.stringify(gp));
  const conf = { id: 'SHG-2099-3', status: 'confirmed', total: 2200, paidAmount: 1000, currency: 'INR', payment: { method: 'upi', status: 'verified' } };
  const gc = ctx.tkGoldPay(conf);
  check('C tkGoldPay (confirmed, part-paid): the raw upi:// code as before, no tap link', gc && /^upi:\/\/pay\?/.test(gc.url) && gc.tap === undefined, JSON.stringify(gc));
  ctx.shgPayGo('SHG-2099-2');
  check('C shgPayGo (switch on): the keyed pay page', ctx.location.href === '/pay.php?pnr=SHG-2099-2&k=KEY2' && ctx.__pv === undefined, ctx.location.href);
  ctx.DB.bookings.push({ id: 'SHG-2099-4', status: 'pending', total: 2200, paidAmount: 0, currency: 'INR', payment: {} });
  ctx.shgPayGo('SHG-2099-4');
  check('C shgPayGo with no server link yet: the public /pay.php (the page knows this browser by its session)', ctx.location.href === '/pay.php?pnr=SHG-2099-4', ctx.location.href);
  const ex1 = ctx.coServerExtras({ pay: { state: 'due', url: '/pay.php?pnr=X&k=Y' } }, {});
  check('C coServerExtras keeps the server pay box (switch on)', ex1.pay && ex1.pay.url === '/pay.php?pnr=X&k=Y');
  ctx.window.SHG_BOOT.pay.one = false;
  ctx.location.href = ''; ctx.__pv = undefined;
  ctx.shgPayGo('SHG-2099-2');
  check('C shgPayGo (switch off): the old in-app proof form, no navigation', ctx.__pv === 'SHG-2099-2' && ctx.location.href === '');
  const ex0 = ctx.coServerExtras({ pay: { state: 'due', url: '/pay.php?pnr=X&k=Y' } }, {});
  check('C coServerExtras (switch off): no pay key (today)', ex0.pay === undefined);
  const g0 = ctx.tkGoldPay(pend);
  check('C tkGoldPay (switch off): location.origin + /pay.php as today, no tap', g0.url === 'https://shreehariglobal.network/pay.php?pnr=SHG-2099-2' && g0.tap === undefined, JSON.stringify(g0));
  check('C the three pay buttons go through shgPayGo', (co.match(/onclick="(?:event\.preventDefault\(\); )?shgPayGo\(\\'/g) || []).length === 3 && !/onclick="[^"]*pvOpenForm\(\\'/.test(co));
  check('C book first: online = "later", no proof sent, straight to apiResult.payPage; a seat clash with this browser\'s own booking opens its pay page',
    co.includes("payMode = 'later';") && co.includes('if (!isCod && !bookFirst) {') && co.includes('location.href = String(apiResult.payPage);') && co.includes('e.fields.existingPnr'));
  partD();
}

/* ---------------- D. the verify nudge after the pay page ---------------- */
function partD() {
  console.log('\n-- D. Verify-on-WhatsApp after the pay page --');
  const si = read('assets/js/08-signin.js');
  const start = si.indexOf('/* pay1 (30 Nov 2026, E1-b)');
  const body = si.slice(si.indexOf('(function () {', start), si.indexOf('})();', start) + 5);
  const store = { 'shg:nudgeNext': JSON.stringify({ pnr: 'SHG-2099-5', phone: '9000000005', name: 'N', country: 'IN', at: Date.now() }) };
  const listeners = {}; const calls = [];
  const ctx = {
    localStorage: { getItem: (k) => (k in store ? store[k] : null), removeItem: (k) => { delete store[k]; } },
    location: { hash: '#/' }, document: { readyState: 'complete' }, Date, JSON, Number, encodeURIComponent, String,
    window: { addEventListener: (ev, f) => { listeners[ev] = f; }, removeEventListener: (ev) => { delete listeners[ev]; } },
    setTimeout: (f) => f(), shgVerifyNudge: (i) => calls.push(i.pnr)
  };
  vm.createContext(ctx);
  vm.runInContext(body, ctx);
  const waited = calls.length === 0 && 'shg:nudgeNext' in store;
  ctx.location.hash = '#/?ticket=SHG-2099-5';
  if (listeners.hashchange) listeners.hashchange();
  check('D the card waits for THAT ticket\'s screen, shows once, then is forgotten', waited && calls.length === 1 && calls[0] === 'SHG-2099-5' && !('shg:nudgeNext' in store), JSON.stringify(calls));
  partE();
}

/* ---------------- E. the checkout's eSewa panel: the company Nepal QR only for a Nepal sale ---------------- */
function partE() {
  console.log('\n-- E. checkout eSewa panel: the Nepal company QR only for a रू NPR (Nepal) sale --');
  const co = read('assets/js/07-checkout.js');
  const boot = { pay: { one: true }, settings: { nepal_esewa_qr_url: '/uploads/payqr/np.png', nepal_esewa_id: 'NP-1', customer_currency_choice_on: '1' } };
  const ctx = { Flow: { draftId: 'D1', coCur: null }, isCounterSale: () => false, String, Intl };
  ctx.window = { SHG_BOOT: boot }; ctx.SHG_BOOT = boot;
  vm.createContext(ctx);
  vm.runInContext(cut(co, 'coOnePay') + '\n' + cut(co, 'coCurOn') + '\n' + cut(co, 'coCur') + '\n' + cut(co, 'coNpQr'), ctx);
  const at = (cur) => { ctx.Flow.coCur = cur ? { id: 'D1', cur: cur, touched: true } : null; return vm.runInContext('coNpQr()', ctx); };
  check('E switch on, ₹ INR (an India-company sale): never the Nepal QR', at(null) === false && at('INR') === false);
  check('E switch on, रू NPR (a Nepal sale): the Nepal company QR', at('NPR') === true);
  boot.settings.customer_currency_choice_on = '0';
  check('E currency chips off (every checkout INR): never the Nepal QR', at('NPR') === false);
  boot.settings.customer_currency_choice_on = '1';
  boot.pay.one = false;
  check('E switch off: never (the old panel)', at('NPR') === false);
  boot.pay.one = true; boot.settings.nepal_esewa_qr_url = '';
  check('E no Nepal QR uploaded: the old panel', at('NPR') === false);
  check('E the panel and its copy button both ask coNpQr (no other Nepal-QR door)', co.includes('if (coNpQr()) {') && co.includes('copyText(coNpQr() ?')
    && (co.match(/nepal_esewa_qr_url/g) || []).length === 3);
  console.log('\n  ' + pass + ' passed, ' + fail + ' failed');
  process.exit(fail > 0 ? 1 : 0);
}
