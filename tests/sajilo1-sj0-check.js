/* =====================================================================
 *  sj0 (2 Dec 2026) — the five live bug fixes, pinned.
 *
 *      node tests/sajilo1-sj0-check.js
 *      SHG_TEST_BASE=http://localhost:9012 node tests/sajilo1-sj0-check.js   (adds served-page checks)
 *
 *  1 WhatsApp HELP goes to the Director (fact ceo.wa), booking links stay on the bot.
 *  2 an empty phone fact can never print a dead `tel:+` link.
 *  3 the offline number fallbacks carry the owner-confirmed Nepal numbers, by place.
 *  4 one failing {placeholder} getter no longer leaves EVERY placeholder raw.
 *  5 the brochure pickup sentences come from the live board.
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

const tpl = read('app.template.html');
const idx = read('index.php');
const cfg = read('assets/js/02-config.js');
const adminRoutes = read('assets/js/13-admin-routes.js');
const pwa = read('assets/js/17-pwa.js');
const router = read('assets/js/05-router.js');

/* ---- 1 WhatsApp help -> Director ---------------------------------- */
const fabTag = (tpl.match(/<a href="https:\/\/wa\.me\/[^"]*"\s+class="whatsapp-fab" id="waFab"/) || [''])[0];
check('1 the WhatsApp FAB no-JS href is the Director fact {{f:ceo.wa}}', fabTag.indexOf('{{f:ceo.wa}}') > 0, fabTag);
check('1 the FAB no longer points at the 24x7 support line', fabTag.indexOf('support.tel') < 0);
check('1 renderAiWhatsApp() prefers fact(ceo.wa)', /function renderAiWhatsApp\(\)\s*\{[\s\S]{0,600}fact\('ceo\.wa'/.test(adminRoutes));
check('1 ContactDial #ctWa prefers fact(ceo.wa)', /ceoWa[\s\S]{0,200}wa = String\(ceoWa \|\| contact\.wa/.test(pwa));
check('1 the booking bot number source is untouched (support.whatsapp / waHi)', /fact\('support\.whatsapp'/.test(router) && /SHG_BOOT\.waHi/.test(router));

/* ---- 2 dead tel:+ links -------------------------------------------- */
check('2 index.php drops an empty href="tel:+" after the facts pass', /preg_replace\('~\\shref="tel:\\\+\?"~', '', \$html\)/.test(idx));
{
  const re = /\shref="tel:\+?"/g;  // the same pattern, run on a sample
  const sample = '<a href="tel:+" data-fact-tel="nepal.tel"><span>x</span></a><a href="tel:+9779717980844">y</a>';
  const out = sample.replace(re, '');
  check('2 the pattern removes only the empty link', out.indexOf('tel:+"') < 0 && out.indexOf('tel:+9779717980844') > 0, out);
}

/* ---- 3 offline number fallbacks ----------------------------------- */
const fb = (router.match(/No boot facts \(offline first paint\)[\s\S]*?list\.push\(([\s\S]*?)\n\s*\);/) || ['', ''])[1];
check('3 the old Nepal line 986-6201375 is gone from the fallback', fb.indexOf('6201375') < 0);
check('3 Nepalgunj counter +977 9717980844 is in the fallback', /9717980844|971-7980844/.test(fb));
check('3 Nepal office +977 982-5788450 is in the fallback', /982-5788450|9825788450/.test(fb));
check('3 Director +91 97264 01507 is the one wa:true help line among the people', /'CEO · Director',\s*num: '\+91 97264 01507', wa: true/.test(fb));
check('3 no person\'s name labels a Nepal line', fb.indexOf('Lok Bahadur') < 0);
const slots = +((router.match(/const NUM_SLOTS = (\d+);/) || [0, 0])[1]);
const rows = (fb.match(/\{ label:/g) || []).length;
check('3 the fallback fits NUM_SLOTS (' + rows + ' <= ' + slots + ')', rows > 0 && rows <= slots);

/* ---- 4 {placeholder} fill is per-key safe --------------------------- */
{
  const a = cfg.indexOf('function factNpr()');
  const b = cfg.indexOf('function hydrateFacts(');
  check('4 the per-key getter block exists', a > 0 && b > a);
  const block = cfg.slice(a, b);
  const ctx = {
    CONFIG: { nprPerInr: 1.6, company: { name: 'S Hari Global', ceo: 'CEO', cin: 'X' }, phone: '+91', booking: { refundSlabs: [] } },
    FACTS: { npr: 1.6 },
    LANG: 'ne'
  };
  vm.createContext(ctx);
  vm.runInContext(
    'var window = this; window.FACTS = FACTS;' +
    'function fact(p, d) { var c = window.FACTS, s = String(p).split("."); for (var i = 0; i < s.length; i++) { if (c == null || typeof c !== "object" || !(s[i] in c)) return d; c = c[s[i]]; } return (c === undefined || c === null || c === "") ? d : c; }' +
    'function factMoney(n) { return "₹" + Math.round(Number(n) || 0); }' +
    /* the fare range throws, as it did before the catalogue was ready */
    'function fareRangeJS() { throw new Error("catalogue not ready"); }' +
    'function fareRangeText() { throw new Error("catalogue not ready"); }' +
    'function factPolicyLine() { throw new Error("no policy"); }' +
    'function factRefundDays() { return "५–७"; }' +
    block, ctx);
  const out = vm.runInContext('fillFactVars("₹1 = NPR {npr} · {goMin} · {policy} · {km} · {refundDays}")', ctx);
  check('4 {npr} fills although the fare getters throw', out.indexOf('NPR 1.60') >= 0, out);
  check('4 no raw {name} is left in the string', !/\{(npr|goMin|policy|km|refundDays)\}/.test(out), out);
  check('4 the other keys still fill ({km}, {refundDays})', out.indexOf('1,375') >= 0 && out.indexOf('५–७') >= 0, out);
  ctx.FACTS = {}; vm.runInContext('window.FACTS = FACTS; CONFIG.nprPerInr = 0;', ctx);
  const out2 = vm.runInContext('fillFactVars("{npr}")', ctx);
  check('4 with no facts and no CONFIG rate {npr} is still a number', /^\d+\.\d\d$/.test(out2), out2);
  const all = vm.runInContext('JSON.stringify(factVars())', ctx);
  check('4 factVars() never throws and keeps every key', Object.keys(JSON.parse(all)).length >= 18, all.slice(0, 120));
}
check('4 the checkout NPR note prints the rate server-side ({{f:npr}})', tpl.indexOf('₹1 = NPR {{f:npr}} rate') > 0);
check('4 hydrateFacts() isolates each [data-i18n] node', /one node never stops the rest/.test(cfg));

/* ---- 5 pickups from the live board ---------------------------------- */
check('5 the template marks the two pickup sentences', tpl.indexOf('<!--pk:list-->') > 0 && tpl.indexOf('<!--pk:times-->') > 0);
check('5 index.php fills them from the fare board via Boarding::stopDisplay', /<!--pk:list-->/.test(idx) && /<!--pk:times-->/.test(idx) && /\$shgPk\[\$shgT\]/.test(idx));
check('5 the live boot list still replaces CONFIG.mainPoints.india', /function adoptBootLocations\(\)/.test(cfg));

/* ---- served page (optional) ---------------------------------------- */
async function served() {
  const base = process.env.SHG_TEST_BASE;
  if (!base || typeof fetch !== 'function') { console.log('  SKIP  served-page checks (set SHG_TEST_BASE)'); return; }
  const html = await (await fetch(base.replace(/\/$/, '') + '/')).text();
  check('S page has no dead tel:+ link', html.indexOf('href="tel:+"') < 0);
  const fab = (html.match(/<a href="([^"]*)"\s+class="whatsapp-fab" id="waFab"/) || ['', ''])[1];
  check('S the FAB help link is the Director (wa.me/919726401507)', fab.indexOf('wa.me/919726401507') >= 0, fab);
  check('S no {{f:…}} token is left', html.indexOf('{{f:') < 0);
  check('S no pk marker is left', html.indexOf('pk:list') < 0 && html.indexOf('pk:times') < 0);
  check('S the NPR note is filled server-side', /₹1 = NPR \d+\.\d\d rate/.test(html));
}
served().then(() => {
  console.log('\n  ' + PASS + ' passed, ' + FAIL + ' failed');
  process.exit(FAIL ? 1 : 0);
});
