/* =====================================================================
 *  sj0c (3 Dec 2026) — Nepal WhatsApp buttons chat on the Nepal office's
 *  WhatsApp number (FACTS.offices NP .wa = Company details -> nepal_whatsapp),
 *  not on the Nepalgunj call line. Calls stay on the call line.
 *
 *      node tests/sajilo1-sj0c-nepal-wa-check.js
 *      SHG_TEST_BASE=http://localhost:9013 node tests/sajilo1-sj0c-nepal-wa-check.js   (adds served-page checks)
 * ===================================================================== */
'use strict';
const fs = require('fs');
const path = require('path');
const vm = require('vm');

const ROOT = path.join(__dirname, '..');
const read = (f) => fs.readFileSync(path.join(ROOT, f), 'utf8');
let PASS = 0, FAIL = 0;
function check(label, ok, extra) {
  if (ok) { PASS++; console.log('  PASS  ' + label); }
  else { FAIL++; console.log('  FAIL  ' + label + (extra ? ' — ' + extra : '')); }
}

const cfg = read('assets/js/02-config.js');
const router = read('assets/js/05-router.js');
const show = read('assets/js/21-showcase.js');

/* ---- 1. nepalWa() / waDisplay() behaviour (sandboxed copy of the two functions) ---- */
function grab(src, name) {
  const i = src.indexOf('function ' + name + '(');
  if (i < 0) return '';
  let depth = 0, j = src.indexOf('{', i);
  for (let k = j; k < src.length; k++) {
    if (src[k] === '{') depth++;
    else if (src[k] === '}') { depth--; if (depth === 0) return src.slice(i, k + 1); }
  }
  return '';
}
const fnSrc = grab(cfg, 'nepalWa') + '\n' + grab(cfg, 'waDisplay');
check('02-config defines nepalWa() and waDisplay()', /function nepalWa\(/.test(fnSrc) && /function waDisplay\(/.test(fnSrc));
check('02-config exports both on window', /window\.nepalWa = nepalWa;/.test(cfg) && /window\.waDisplay = waDisplay;/.test(cfg));

function run(facts, tel, key) {
  const ctx = { window: { FACTS: facts } };
  vm.createContext(ctx);
  vm.runInContext(fnSrc + '\nvar __r = [nepalWa(' + JSON.stringify(tel) + ', ' + JSON.stringify(key) + ')];', ctx);
  return ctx.__r[0];
}
function show_(w) {
  const ctx = { window: {} };
  vm.createContext(ctx);
  vm.runInContext(fnSrc + '\nvar __r = waDisplay(' + JSON.stringify(w) + ');', ctx);
  return ctx.__r;
}
const LIVE = {   // shape of the live boot on 3 Dec 2026 (values from the office record, test only)
  nepal: { tel: '9779717980844', phone: '+977 97179 80844 / 98257 88450' },
  offices: [
    { code: 'MSA', country: 'IN', tel: '919104801507', wa: '919104801507' },
    { code: 'NPJ', country: 'NP', tel: '9779717980844', wa: '9779825788450' },
  ],
};
check('office row -> office WhatsApp', run(LIVE, '9779717980844', 'office') === '9779825788450');
check('a row dialling the Nepal office line -> office WhatsApp', run(LIVE, '+977 97179 80844', 'extra1') === '9779825788450');
check('CEO row keeps his own number', run(LIVE, '919726401507', 'ceo') === '919726401507');
check('another Nepal person keeps their own number', run(LIVE, '9779812345678', 'ops') === '9779812345678');
check('no NP office wa -> the call line (old behaviour)', run({ nepal: LIVE.nepal, offices: [{ country: 'NP', tel: '9779717980844', wa: '' }] }, '9779717980844', 'office') === '9779717980844');
check('no FACTS at all -> the call line', run(null, '9779717980844', 'office') === '9779717980844');
/* review (3 Dec): the office that OWNS the line, never just the first Nepal desk listed */
const TWO = { nepal: LIVE.nepal, offices: [
  { code: 'GDH', country: 'NP', tel: '9779800000001', wa: '9779800000002' },
  { code: 'NPJ', country: 'NP', tel: '9779717980844', wa: '9779825788450' },
] };
check('two Nepal desks: office row -> NPJ wa, not the first desk', run(TWO, '9779717980844', 'office') === '9779825788450');
check('two Nepal desks: the other desk line -> its own wa', run(TWO, '9779800000001', 'extra1') === '9779800000002');
check('two Nepal desks, office row on an unknown line -> NPJ (owns F.nepal.tel)', run(TWO, '9779811111111', 'office') === '9779825788450');
const SELF = { nepal: LIVE.nepal, offices: [{ code: 'NPJ', country: 'NP', tel: '9779717980844', wa: '9779717980844' }] };
check('office wa = its own call line -> keep the row number', run(SELF, '9779811111111', 'office') === '9779811111111');
check('office wa = its own call line, row on that line -> that line', run(SELF, '9779717980844', 'office') === '9779717980844');
check('waDisplay formats a Nepal mobile', show_('9779825788450') === '+977 98257 88450');
check('waDisplay formats an India mobile', show_('919726401507') === '+91 97264 01507');

/* ---- 2. every Nepal WhatsApp target goes through nepalWa ---- */
check('router: np-wa button uses nepalWa(p.tel, p.key)', /np-wa" href="https:\/\/wa\.me\/' \+ esc\(nepalWa\(p\.tel, p\.key\)\)/.test(router));
check('router: no np-wa button on the raw p.tel', !/np-wa" href="https:\/\/wa\.me\/' \+ esc\(p\.tel\)/.test(router));
check('showcase: Nepal card wa = npWa(p.tel, p.key)', /p\.phone, p\.tel, npWa\(p\.tel, p\.key\)\)/.test(show));
check('showcase: Nepal card fallback wa = npWa(F.nepal.tel, \'office\')', /F\.nepal\.tel, npWa\(F\.nepal\.tel, 'office'\)\)/.test(show));
check('showcase: no WhatsApp target is the raw F.nepal.tel', !/F\.nepal\.tel, F\.nepal\.tel\)/.test(show) && !/F\.nepal\.phone, F\.nepal\.tel, 'Nepalgunj'\)/.test(show));
check('showcase: WA sheet people rows use npWa', /var wa = npWa\(p\.tel, p\.key\);/.test(show) && !/p\.phone, p\.tel, 'Nepalgunj'\)/.test(show));
check('showcase: helpers guard a missing 02-config', /typeof window\.nepalWa === 'function'/.test(show) && /typeof window\.waDisplay === 'function'/.test(show));

/* ---- 3. nothing typed ---- */
const added = grab(cfg, 'nepalWa') + grab(cfg, 'waDisplay') + grab(show, 'npWa') + grab(show, 'npWaShown');
check('no phone number typed into the new code', !/\d{8,}/.test(added));

/* ---- 4. served page (optional) ---- */
function served() {
  const base = process.env.SHG_TEST_BASE;
  if (!base) { console.log('  (skip served checks: SHG_TEST_BASE not set)'); return Promise.resolve(); }
  return fetch(base + '/?sj0c=' + Date.now()).then((r) => r.text()).then((html) => {
    check('S page carries nepalWa in the 02-config asset', /02-config\.js/.test(html));
    const m = html.match(/"offices":(\[.*?\]),"places"/);
    const offs = m ? JSON.parse(m[1]) : [];
    const np = offs.find((o) => o && o.country === 'NP');
    check('S boot has a Nepal office with its own WhatsApp number', !!(np && String(np.wa || '').length >= 10));
  });
}
served().then(() => {
  console.log('\n  ' + PASS + ' passed, ' + FAIL + ' failed');
  process.exit(FAIL ? 1 : 0);
});
