/* wc1 B3: node harness for assets/js/38-voice.js + 39-voice-remind.js (run by tests/wc1-voice-test.php).
   A tiny fake browser per scene: no DOM library, prints one JSON line. */
'use strict';
const fs = require('fs');
const vm = require('vm');
const core = fs.readFileSync(process.argv[2], 'utf8');
const bot = fs.readFileSync(process.argv[3], 'utf8');

function scene(o) {
  o = o || {};
  const spoken = [], listeners = {}, swMsg = [], ls = Object.assign({}, o.ls || {});
  const el = (tag) => ({ tagName: tag, style: {}, children: [], attrs: {}, className: '', textContent: '',
    setAttribute(k, v) { this.attrs[k] = String(v); }, getAttribute(k) { return this.attrs[k] == null ? null : this.attrs[k]; },
    appendChild(c) { this.children.push(c); c.parentNode = this; return c; }, removeChild(c) { this.children = this.children.filter((x) => x !== c); c.parentNode = null; },
    insertBefore(c) { this.children.push(c); c.parentNode = this; }, addEventListener() {}, querySelector() { return null; } });
  const body = el('body'), head = el('head');
  const script = (attrs) => { const s = el('script'); Object.assign(s.attrs, attrs || {}); return s; };
  const document = {
    hidden: !!o.hidden, readyState: 'complete', body, head, documentElement: head, currentScript: null,
    createElement: el, getElementById() { return null; }, querySelector(q) { return o.siren && q === '.sx-siren-stop' ? {} : null; },
    addEventListener(t, f) { (listeners[t] = listeners[t] || []).push(f); }, dispatchEvent() {}
  };
  class Utt { constructor(t) { this.text = t; } }
  const voices = o.voices || [];
  const win = {
    document, SpeechSynthesisUtterance: Utt,
    speechSynthesis: { getVoices: () => voices, speak: (u) => { spoken.push({ text: u.text, lang: u.lang, rate: u.rate, voice: u.voice && u.voice.name }); }, cancel() {}, addEventListener() {} },
    localStorage: { getItem: (k) => (k in ls ? ls[k] : null), setItem: (k, v) => { ls[k] = String(v); }, removeItem: (k) => { delete ls[k]; } },
    sessionStorage: { getItem: () => null, setItem() {} },
    navigator: { userActivation: { hasBeenActive: o.active !== false }, serviceWorker: { addEventListener: (t, f) => swMsg.push(f) } },
    location: { hash: o.hash || '#/' }, addEventListener() {}, setTimeout: () => 0, clearTimeout() {},
    fetch: () => new Promise(() => {}), CustomEvent: function () {}, Date, JSON, Math, Promise, Object, String, Array, RegExp, parseInt, parseFloat, encodeURIComponent
  };
  win.window = win; win.self = win;
  if (o.boot) win.SHG_BOOT = { settings: o.boot };
  const ctx = vm.createContext(win);
  document.currentScript = script(o.coreAttrs);
  vm.runInContext(core, ctx);
  if (o.bot) { document.currentScript = script(o.botAttrs); vm.runInContext(bot, ctx); }
  return { win, spoken, swMsg, ls };
}

const ON = { voice_remind_on: true, voice_quiet_from: '21:30', voice_quiet_to: '07:00', voice_rate: 0.9, voice_remind_customer_on: true };
const NEV = [{ name: 'Nepali', lang: 'ne-NP' }, { name: 'Hindi', lang: 'hi-IN' }];
const out = {};
try {
  out.offDefined = typeof scene({ boot: { voice_remind_on: false } }).win.SHGVoice;
  const s = scene({ boot: ON, voices: NEV });
  const V = s.win.SHGVoice;
  out.n = { 0: V.num(0), 11: V.num(11), 21: V.num(21), 45: V.num(45), 79: V.num(79), 99: V.num(99), 250: V.num(250), 1500: V.num(1500), hi21: V.num(21, 'hi'), hi99: V.num(99, 'hi') };
  const all = []; for (let i = 0; i < 100; i++) all.push(V.num(i)); out.neUnique = new Set(all).size;
  const allH = []; for (let i = 0; i < 100; i++) allH.push(V.num(i, 'hi')); out.hiUnique = new Set(allH).size;
  out.t = { a: V.time('07:30'), b: V.time('21:30'), c: V.time('07:00'), d: V.time('13:30'), e: V.time('19:45'), f: V.time('06:10'), g: V.time('14:30'),
    h: V.time('12:15'), hi: V.time('07:30', 'hi'), en: V.time('21:30', 'en'), shown: V.timeShown('21:30'), shownAm: V.timeShown('07:05') };
  out.dur = { a: V.dur(120), b: V.dur(90), c: V.dur(15), d: V.dur(150), hi: V.dur(90, 'hi') };
  out.pnr = V.pnrTail('SHG-261201-4207'); out.pnrA = V.pnrTail('AB12cd');
  out.plain = V.plain('🚌 बस नजिक · Bus near');
  const at = (h, m) => { const d = new Date(2026, 11, 2, h, m); return V.quiet(d); };
  out.quiet = { q2200: at(22, 0), q1200: at(12, 0), q0659: at(6, 59), q0700: at(7, 0), q2129: at(21, 29), q2130: at(21, 30) };
  out.pickNe = V.pick('ne') && V.pick('ne').name;
  out.pickHiOnly = scene({ boot: ON, voices: [{ name: 'Hindi', lang: 'hi-IN' }] }).win.SHGVoice.pick('ne').name;
  const nv = scene({ boot: ON, voices: [{ name: 'Eng', lang: 'en-US' }] });
  out.noVoice = nv.win.SHGVoice.say('नमस्ते', { lang: 'ne', urgent: true }); out.noVoiceSpoken = nv.spoken.length;
  const day = scene({ boot: Object.assign({}, ON, { voice_quiet_from: '00:00', voice_quiet_to: '23:59' }), voices: NEV });
  out.quietSay = day.win.SHGVoice.say('x', { lang: 'ne' }); out.quietUrgent = day.win.SHGVoice.say('y', { lang: 'ne', urgent: true });
  out.quietSpoken = day.spoken.map((u) => u.text);
  const open = scene({ boot: Object.assign({}, ON, { voice_quiet_from: '03:00', voice_quiet_to: '03:00' }), voices: NEV });
  out.spoke = open.win.SHGVoice.say('नमस्ते', { lang: 'ne' }); out.spokeU = open.spoken[0];
  open.win.SHGVoice.mute(8); out.muted = open.win.SHGVoice.say('a', { lang: 'ne', urgent: true });
  out.forced = open.win.SHGVoice.say('b', { lang: 'ne', force: true });
  open.win.SHGVoice.mute(0); out.unmuted = open.win.SHGVoice.say('c', { lang: 'ne' });
  const g = scene({ boot: Object.assign({}, ON, { voice_quiet_from: '03:00', voice_quiet_to: '03:00' }), voices: NEV, active: false });
  out.gesture = g.win.SHGVoice.say('a', { lang: 'ne' });
  const hid = scene({ boot: Object.assign({}, ON, { voice_quiet_from: '03:00', voice_quiet_to: '03:00' }), voices: NEV, hidden: true });
  out.hidden = hid.win.SHGVoice.say('a', { lang: 'ne' });
  const cfgTag = scene({ coreAttrs: { 'data-cfg': JSON.stringify({ on: 1, qf: '22:00', qt: '06:00', rate: 1.1 }) }, voices: NEV });
  out.cfgTag = cfgTag.win.SHGVoice ? [cfgTag.win.SHGVoice.cfg.qf, cfgTag.win.SHGVoice.cfg.rate] : null;

  /* 39: customer switch off -> no listener, nothing exposed */
  const off39 = scene({ boot: Object.assign({}, ON, { voice_remind_customer_on: false }), voices: NEV, bot: true });
  out.bot39Off = { sw: off39.swMsg.length, lines: typeof off39.win.SHGVoiceLines };
  const on39 = scene({ boot: Object.assign({}, ON), voices: NEV, bot: true, hash: '#/my' });
  out.bot39On = { sw: on39.swMsg.length };
  const pv = scene({ boot: { voice_remind_on: false }, coreAttrs: { 'data-cfg': JSON.stringify({ on: 1 }) }, voices: NEV, bot: true, botAttrs: { 'data-preview': '1' } });
  const CL = pv.win.SHGVoiceLines;
  out.previewSw = pv.swMsg.length;
  out.l = {
    b1h: CL.line('jn_board_1h', { stop: 'Surat', min: 60, basis: 'timetable' }, 'ne'),
    r24: CL.line('reminder_24h', { stop: 'सुरत', t: '07:30', d: 1 }, 'ne'),
    pay: CL.line('pay_due', { t: '10:30', d: 0, min: 25 }, 'ne'),
    payHi: CL.line('pay_due', { t: '10:30', d: 0 }, 'hi'),
    near5: CL.line('bus_near_5', { stop: 'Mehsana', min: 5 }, 'ne'),
    dollar: CL.line('arrived', { stop: 'A$&B' }, 'ne'),
    ann: CL.line('jn_ann_food', { text: '🍛 खाना · Food' }, 'ne', '🍛 खाना · Food'),
    unknown: CL.line('nope', {}, 'ne'),
    noStop: CL.line('reminder_2h', { min: 120 }, 'ne')
  };
  out.paidFree = !/\bpaid\b|भुक्तानी भयो|भुक्तानी पक्का|भुगतान हो गया/i.test(JSON.stringify(CL.P));
  const evs = Object.keys(CL.P.ne);
  out.missingHi = evs.filter((k) => !(k in CL.P.hi)); out.missingEn = evs.filter((k) => !(k in CL.P.en));
} catch (e) { out.error = String(e && e.stack || e); }

/* fix 2 Dec (review): a push or a tap with no phrase (promo, staff note, any title with an amount) is
   never said or shown; a silent push stays silent; a real reminder push still speaks. Timers run at
   once and the feed answers "on, no items" so onPush reaches its own decision. */
async function pushScenes() {
  const mk = () => {
    const s = scene({ boot: Object.assign({}, ON, { voice_quiet_from: '03:00', voice_quiet_to: '03:00' }), voices: NEV, bot: true, hash: '#/', ls: { 'shg:vr:on': '1' } });
    s.win.setTimeout = (f) => { f(); return 0; };
    s.win.fetch = () => Promise.resolve({ ok: true, json: () => ({ data: { on: true, items: [], poll: 0 } }) });
    return s;
  };
  const cards = (s) => s.win.document.body.children.filter((c) => /vr-card/.test(c.className)).length;
  const tick = () => new Promise((r) => setImmediate(r));
  const run = async (msg) => {
    const s = mk(); const c0 = cards(s);
    s.swMsg.forEach((f) => f({ data: msg }));
    for (let i = 0; i < 6; i++) await tick();
    return { spoken: s.spoken.map((u) => u.text), cards: cards(s) - c0 };
  };
  out.pushPromo = await run({ type: 'shg-push', event: 'promo', title: 'S Hari Global', body: 'Festival offer ₹500', silent: true });
  out.pushPromoLoud = await run({ type: 'shg-push', event: 'promo', title: 'S Hari Global', body: 'Festival offer ₹500' });
  out.pushNoEv = await run({ type: 'shg-push', event: '', title: 'Payment ₹4321 received', body: 'x' });
  out.pushSilentReal = await run({ type: 'shg-push', event: 'bus_near_5', title: 'Bus near', body: 'x', silent: true });
  out.pushReal = await run({ type: 'shg-push', event: 'bus_near_5', title: 'Bus near', body: 'x' });
  out.tapPromo = await run({ type: 'shg-open', url: '/#/', ev: 'promo', title: 'S Hari Global', body: 'Festival offer ₹500' });
  out.tapReal = await run({ type: 'shg-open', url: '/#/', ev: 'pay_due', title: 'Pay', body: 'x' });
}
pushScenes().catch((e) => { out.error = String(e && e.stack || e); }).then(() => console.log(JSON.stringify(out)));
