/* =====================================================================
 *  fx5 CLIENT PDF / JPG FALLBACK TICKET — behavioural test (29 Nov 2026)
 *
 *      node tests/fx5-clientpdf-test.js          the checks (exit 1 on a FAIL)
 *      node tests/fx5-clientpdf-test.js --json   the helper outputs for the PHP
 *                                                parity test (fx5-clientpdf-test.php)
 *
 *  assets/js/11-pdf-ticket.js draws the ticket in the browser when the
 *  server PNG / PDF cannot be fetched (offline, refused). It must say what
 *  the server ticket says:
 *    - the BS date under the AD date (nepaliBS from 02-config.js),
 *    - ONE flag by direction (Nepal town -> outside Nepal = NP, else IN),
 *      both flags only while ticket_clean_v2_on is off (like the server),
 *    - the pay-at-boarding band in Nepali + English.
 *  The real buildTicketCanvas() and downloadTicketPDF() run here against a
 *  recording canvas context and a recording jsPDF, so the assertions are on
 *  what is drawn, not on source strings. No DB, no network, no files written.
 * ===================================================================== */
'use strict';

const fs = require('fs');
const path = require('path');
const vm = require('vm');

const JSON_MODE = process.argv.includes('--json');
let PASS = 0;
let FAIL = 0;
function check(label, ok, extra) {
  if (JSON_MODE) { if (!ok) FAIL++; return; }
  if (ok) { PASS++; console.log('  \x1b[32mPASS\x1b[0m  ' + label + (extra ? ' — ' + extra : '')); }
  else { FAIL++; console.log('  \x1b[31mFAIL\x1b[0m  ' + label + (extra ? ' — ' + extra : '')); }
}

const ROOT = path.join(__dirname, '..');
const cfgSrc = fs.readFileSync(path.join(ROOT, 'assets', 'js', '02-config.js'), 'utf8');
const bsFrom = cfgSrc.indexOf('var BS_DATA');
const bsTo = cfgSrc.indexOf('/* Departure timestamp');
if (bsFrom < 0 || bsTo < bsFrom) { console.log('FAIL  BS block not found in 02-config.js'); process.exit(1); }
const BS_SRC = cfgSrc.slice(bsFrom, bsTo);
const TICKET_SRC = fs.readFileSync(path.join(ROOT, 'assets', 'js', '11-pdf-ticket.js'), 'utf8');

/* ---------------- recording canvas + jsPDF ---------------- */
function noopProxy(target) {
  return new Proxy(target, {
    get(t, k) {
      if (k in t) return t[k];
      return function () { return undefined; };
    }
  });
}
function makeCanvasCtx(log) {
  const ctx = {
    font: '10px sans-serif',
    fillText(t) { log.text.push(String(t)); },
    drawImage(img) { log.images.push(img && img.src); },
    measureText(t) {
      const m = /(\d+)px/.exec(this.font); const px = m ? +m[1] : 10;
      return { width: String(t).length * px * 0.55 };
    },
    createRadialGradient() { return { addColorStop() {} }; }
  };
  return noopProxy(ctx);
}
function makeJsPdf(log) {
  return function jsPDF() {
    let size = 10;
    const doc = {
      text(t) { (Array.isArray(t) ? t : [t]).forEach(function (s) { log.text.push(String(s)); }); },
      addImage(img) { log.images.push(img && img.src ? img.src : String(img)); },
      setFontSize(s) { size = s; },
      getTextWidth(t) { return String(t).length * size * 0.5; },
      splitTextToSize(t) { return [String(t)]; },
      GState: function GState() {},
      save(name) { log.saved = name; }
    };
    return noopProxy(doc);
  };
}

/* ---------------- sandbox ---------------- */
function loadApp(opts) {
  const log = { text: [], images: [], saved: null };
  class FakeImage {
    constructor() { this.naturalWidth = 0; this.naturalHeight = 0; this.onload = null; this.onerror = null; this._src = ''; }
    set src(v) {
      this._src = String(v); const self = this;
      setTimeout(function () { self.naturalWidth = 60; self.naturalHeight = 40; self.complete = true; if (self.onload) self.onload(); }, 0);
    }
    get src() { return this._src; }
  }
  const routes = [
    { id: 'r2', from: 'Surat', to: 'Rupaidiha', type: 'sleeper', depTime: '18:00', arrTime: '08:00', dayOffset: 2, busName: 'Bus 1', busNo: 'GJ05' },
    { id: 'r7', from: 'Rupaidiha', to: 'Surat', type: 'sleeper', depTime: '16:00', arrTime: '06:00', dayOffset: 2, busName: 'Bus 2', busNo: 'GJ06' }
  ];
  const sb = {
    console, setTimeout, clearTimeout, URL, Promise, Math, Date, JSON, Array, String, Number, Object, Set, RegExp,
    Image: FakeImage,
    location: { origin: 'http://x', pathname: '/' },
    navigator: {},
    fetch: function () { return Promise.reject(new Error('offline')); },
    document: {
      createElement: function (tag) {
        if (tag === 'canvas') return { width: 0, height: 0, getContext: function () { return makeCanvasCtx(log); } };
        return { click() {}, style: {} };
      },
      getElementById: function () { return null; },
      head: { appendChild() {} }
    },
    CONFIG: { company: { name: 'S Hari Global Pvt Ltd', address: '', cin: '' }, mainPoints: { nepal: ['Rupaidiha', 'Nepalgunj'], india: ['Surat'] } },
    SHG_BOOT: { settings: Object.assign({}, opts.settings || {}), help: [] },
    DB: { agents: [], routes: routes },
    routeById: function (id) { return routes.find(function (r) { return r.id === id; }); },
    fmtDate: function (d) { return 'AD ' + d; },
    seatLabelJoin: function (s) { return (s || []).join(', '); },
    seatLabel: function (s) { return String(s); },
    bpShort: function (s) { return s ? String(s) : ''; },
    parseBP: function () { return null; },
    makeQR: function () { return Promise.resolve(''); },
    toast: function () {},
    inr: function (n) { return '₹' + Number(n || 0).toLocaleString('en-IN'); },
    $: function () { return null; }
  };
  sb.window = sb;
  vm.createContext(sb);
  vm.runInContext(BS_SRC, sb, { filename: '02-config.js (BS block)' });
  vm.runInContext(TICKET_SRC, sb, { filename: '11-pdf-ticket.js' });
  sb.jspdf = { jsPDF: makeJsPdf(log) };
  return { sb, log };
}

function booking(over) {
  return Object.assign({
    id: 'SHG-2026-90001', routeId: 'r7', date: '2026-11-03', status: 'confirmed',
    seats: ['L1'], passengers: [{ name: 'ZZTEST Ram', age: 30, gender: '' }],
    contact: { idType: 'Citizenship', idNum: '123', phone: '9800000000' },
    total: 1800, paidAmount: 0, codFlag: true, payment: { method: 'cod' },
    boarding: '', drop: ''
  }, over || {});
}
const flagSrcs = function (imgs) { return imgs.filter(function (s) { return /flag-(in|np)\.png/.test(String(s)); }); };

/* Cases shared with the PHP parity test */
const FLAG_CASES = [
  ['Rupaidiha', 'Surat'], ['Surat', 'Rupaidiha'], ['Nepalgunj', 'Ahmedabad'], ['Ahmedabad', 'Nepalgunj'],
  ['Rupaidiha — Bus Stand [28.1,81.6]', 'Surat'], ['Kathmandu', 'Rupaidiha'], ['Surat', 'Ahmedabad'], ['', 'Surat'],
  ['Dhangadhi · Office @ 16:00', 'Rajkot']
];
const BS_CASES = ['2026-11-03', '2026-04-14', '2026-04-13', '2027-04-13', '2028-04-13', '2023-04-13', '', '2026-11', '2026-11-03T10:00'];

(async function main() {
  const A = loadApp({});
  const s = A.sb;

  if (JSON_MODE) {
    const out = { flags: [], bs: [] };
    FLAG_CASES.forEach(function (c) { out.flags.push({ from: c[0], to: c[1], cc: s.fbFlagCc({}, { from: c[0], to: c[1] }) }); });
    BS_CASES.forEach(function (d) { out.bs.push({ date: d, ne: s.fbBsDate(d, false), ro: s.fbBsDate(d, true) }); });
    process.stdout.write(JSON.stringify(out));
    return;
  }

  console.log('\n=== fx5 client fallback ticket (11-pdf-ticket.js) ===\n');

  console.log('-- helpers --');
  check('BS date in Devanagari (3 Nov 2026 = कार्तिक १८, २०८३)', s.fbBsDate('2026-11-03', false) === 'कार्तिक १८, २०८३', s.fbBsDate('2026-11-03', false));
  check('BS date romanised for jsPDF', s.fbBsDate('2026-11-03', true) === 'BS 2083 Kartik 18', s.fbBsDate('2026-11-03', true));
  check('BS new year 2083 = 14 Apr 2026', s.fbBsDate('2026-04-14', true) === 'BS 2083 Baishakh 1');
  check('outside the BS table -> no BS date (never a guess)', s.fbBsDate('2031-01-01', false) === '' && s.fbBsDate('2031-01-01', true) === '');
  check('empty / partial / timestamp date -> no BS date', s.fbBsDate('', false) === '' && s.fbBsDate('2026-11', true) === '' && s.fbBsDate('2026-11-03T10:00', true) === '');
  check('Rupaidiha -> Surat flies NP', s.fbFlagCc({}, { from: 'Rupaidiha', to: 'Surat' }) === 'NP');
  check('Surat -> Rupaidiha flies IN', s.fbFlagCc({}, { from: 'Surat', to: 'Rupaidiha' }) === 'IN');
  check('Nepal -> Nepal flies IN (server rule)', s.fbFlagCc({}, { from: 'Kathmandu', to: 'Rupaidiha' }) === 'IN');
  check('stop label "Rupaidiha — Bus Stand [lat,lng]" keys to rupaidiha', s.fbTownKey('Rupaidiha — Bus Stand [28.1,81.6]') === 'rupaidiha');
  check('booking from/to win over the route', s.fbFlagCc({ fromCity: 'Nepalgunj', toCity: 'Surat' }, { from: 'Surat', to: 'Rupaidiha' }) === 'NP');
  check('a Nepal main point from settings counts', (function () {
    const B = loadApp({ settings: { main_points: { nepal: ['Tulsipur'] } } });
    return B.sb.fbFlagCc({}, { from: 'Tulsipur', to: 'Surat' }) === 'NP';
  })());

  const codBand = s.fbPayBand(booking());
  check('COD band canvas: Nepali + English', /बसमा तिर्ने/.test(codBand.canvas) && /PAY ON BOARDING/.test(codBand.canvas) && /नगद वा अनलाइन/.test(codBand.canvas), codBand.canvas);
  check('COD band pdf: romanised Nepali + English, no Devanagari', /^BASMA TIRNE · PAY ON BOARDING/.test(codBand.pdf) && !/[ऀ-ॿ]/.test(codBand.pdf), codBand.pdf);
  check('COD band kind stays cash, amount = due', codBand.kind === 'cash' && /1,800/.test(codBand.canvas));
  const paidBand = s.fbPayBand(booking({ codFlag: false, payment: { method: 'upi' }, paidAmount: 1800 }));
  check('PAID band stays PAID (Nepali + English)', paidBand.kind === 'paid' && /^भुक्तानी भयो · PAID/.test(paidBand.canvas) && /^BHUKTANI BHAYO · PAID/.test(paidBand.pdf));
  const dueBand = s.fbPayBand(booking({ codFlag: false, payment: { method: 'upi' }, paidAmount: 800 }));
  check('confirmed + balance due band', dueBand.kind === 'due' && /BALANCE DUE/.test(dueBand.canvas) && /तिर्न बाँकी/.test(dueBand.canvas));
  const pendBand = s.fbPayBand(booking({ status: 'pending', codFlag: false, payment: { method: 'upi' } }));
  check('pending band keeps the "not valid" words', pendBand.kind === 'pending' && /Not valid for travel until approved/.test(pendBand.pdf));

  console.log('\n-- canvas JPG (buildTicketCanvas) --');
  {
    const C = loadApp({});
    await C.sb.buildTicketCanvas(booking());
    const fl = flagSrcs(C.log.images);
    check('Rupaidiha -> Surat: ONE flag, Nepal', fl.length === 1 && /flag-np/.test(fl[0]), fl.join(','));
    check('DATE tile carries the BS date', C.log.text.indexOf('कार्तिक १८, २०८३') >= 0);
    check('pay band drawn in Nepali + English', C.log.text.some(function (t) { return /^बसमा तिर्ने · PAY ON BOARDING/.test(t); }));
  }
  {
    const C = loadApp({});
    await C.sb.buildTicketCanvas(booking({ routeId: 'r2' }));
    const fl = flagSrcs(C.log.images);
    check('Surat -> Rupaidiha: ONE flag, India', fl.length === 1 && /flag-in/.test(fl[0]), fl.join(','));
  }
  {
    const C = loadApp({ settings: { ticket_clean_v2_on: false } });
    await C.sb.buildTicketCanvas(booking());
    const fl = flagSrcs(C.log.images);
    check('ticket_clean_v2_on off: both flags, as the server old layout', fl.length === 2, fl.join(','));
  }
  {
    const C = loadApp({});
    await C.sb.buildTicketCanvas(booking({ date: '2031-01-01' }));
    check('out-of-table date: no BS line drawn, AD kept', !C.log.text.some(function (t) { return /[ऀ-ॿ]+ [०-९]+, [०-९]+$/.test(t); }) && C.log.text.indexOf('AD 2031-01-01') >= 0);
  }

  console.log('\n-- jsPDF fallback (downloadTicketPDF) --');
  {
    const P = loadApp({});
    await P.sb.downloadTicketPDF(booking());
    const fl = flagSrcs(P.log.images);
    check('PDF saved (server refused -> jsPDF drawing ran)', P.log.saved === 'SHG-Ticket-SHG-2026-90001.pdf', String(P.log.saved));
    check('PDF: ONE flag, Nepal', fl.length === 1 && /flag-np/.test(fl[0]), fl.join(','));
    check('PDF: DATE tile has the romanised BS date', P.log.text.indexOf('BS 2083 Kartik 18') >= 0);
    check('PDF: COD band romanised Nepali + English', P.log.text.some(function (t) { return /^BASMA TIRNE · PAY ON BOARDING\s+·\s+Rs 1,800\s+·\s+NAGAD WA ONLINE · CASH OR ONLINE$/.test(t); }));
    check('PDF: no Devanagari reaches jsPDF', !P.log.text.some(function (t) { return /[ऀ-ॿ]/.test(t); }));
  }
  {
    const P = loadApp({});
    await P.sb.downloadTicketPDF(booking({ routeId: 'r2', ret: { routeId: 'r7', date: '2026-11-10', seats: ['L2'], bookingType: '' } }));
    const fl = flagSrcs(P.log.images);
    check('PDF Surat -> Rupaidiha: ONE flag, India', fl.length === 1 && /flag-in/.test(fl[0]), fl.join(','));
    check('PDF return leg line carries its BS date', P.log.text.some(function (t) { return /AD 2026-11-10 \(BS 2083 Kartik 25\)/.test(t); }));
  }
  {
    const P = loadApp({ settings: { ticket_clean_v2_on: false } });
    await P.sb.downloadTicketPDF(booking());
    check('PDF ticket_clean_v2_on off: both flags', flagSrcs(P.log.images).length === 2);
  }

  console.log('\n' + PASS + ' passed, ' + FAIL + ' failed\n');
  process.exit(FAIL ? 1 : 0);
})().catch(function (e) { console.log('FAIL  crashed: ' + (e && e.stack || e)); process.exit(1); });
