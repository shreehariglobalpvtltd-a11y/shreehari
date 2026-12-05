/* voice1 (5 Dec 2026): node test for assets/js/voice-pick.js (window.SHGVoicePick) and
   38-voice.js speaking through it. Run: node tests/voice1-pick-test.js  -> "N pass, 0 fail". */
'use strict';
const fs = require('fs');
const vm = require('vm');
const path = require('path');
const ROOT = path.join(__dirname, '..');
const PICK = fs.readFileSync(path.join(ROOT, 'assets/js/voice-pick.js'), 'utf8');
const CORE = fs.readFileSync(path.join(ROOT, 'assets/js/38-voice.js'), 'utf8');

let pass = 0, fail = 0;
function ok(name, cond, got) { if (cond) pass++; else { fail++; console.log('FAIL ' + name + (got !== undefined ? '  got: ' + JSON.stringify(got) : '')); } }

function win(voices, opt) {
  opt = opt || {};
  const spoken = [], added = [];
  const el = (t) => ({ tagName: t, attrs: {}, style: {}, children: [], setAttribute(k, v) { this.attrs[k] = v; }, getAttribute(k) { return this.attrs[k] == null ? null : this.attrs[k]; }, appendChild(c) { this.children.push(c); added.push(c); return c; }, addEventListener() {} });
  const head = el('head');
  class Utt { constructor(t) { this.text = t; } }
  const w = {
    document: { hidden: false, head, documentElement: head, body: el('body'), currentScript: null, createElement: el, addEventListener() {}, dispatchEvent() {}, getElementById() { return null; }, querySelector() { return null; } },
    SpeechSynthesisUtterance: opt.noTts ? undefined : Utt,
    speechSynthesis: opt.noTts ? undefined : { getVoices: () => voices, speak: (u) => spoken.push(u), cancel() {}, addEventListener() {} },
    localStorage: { getItem: () => null, setItem() {} }, navigator: { userActivation: { hasBeenActive: true } },
    setTimeout: () => 0, clearTimeout() {}, CustomEvent: function () {}, Date, JSON, Math, Object, String, Array, RegExp, parseInt, parseFloat
  };
  w.window = w;
  const ctx = vm.createContext(w);
  return { w, ctx, spoken, added, run(src, attrs) { const s = el('script'); Object.assign(s.attrs, attrs || {}); if (attrs && attrs.src) s.src = attrs.src; w.document.currentScript = s; vm.runInContext(src, ctx); } };
}
const V = (name, lang) => ({ name, lang });

/* 1. Windows Edge: Madhur (male) listed first, Swara (female) second -> Swara */
let t = win([V('Microsoft Madhur Online (Natural) - Hindi (India)', 'hi-IN'), V('Microsoft Swara Online (Natural) - Hindi (India)', 'hi-IN')]);
t.run(PICK);
ok('hi: Swara over Madhur', t.w.SHGVoicePick.pick('hi').name.indexOf('Swara') > 0, t.w.SHGVoicePick.pick('hi'));
/* 2. Nepali: Sagar (male) + Hemkala (female) -> Hemkala */
t = win([V('Microsoft Sagar Online (Natural) - Nepali (Nepal)', 'ne-NP'), V('Microsoft Hemkala Online (Natural) - Nepali (Nepal)', 'ne-NP'), V('Microsoft Swara', 'hi-IN')]);
t.run(PICK);
ok('ne: Hemkala over Sagar', /Hemkala/.test(t.w.SHGVoicePick.pick('ne').name));
/* 3. Nepali: only a known male ne voice + a female hi voice -> the Hindi woman reads it */
t = win([V('Microsoft Sagar Online (Natural) - Nepali (Nepal)', 'ne-NP'), V('Microsoft Hemant - Hindi (India)', 'hi-IN'), V('Microsoft Kalpana - Hindi (India)', 'hi-IN')]);
t.run(PICK);
ok('ne: male ne -> female hi', /Kalpana/.test(t.w.SHGVoicePick.pick('ne').name), t.w.SHGVoicePick.pick('ne'));
/* 4. Nepali: an unknown-sex ne voice (Android "Nepali Nepal") stays Nepali even with a female hi voice */
t = win([V('Google हिन्दी', 'hi-IN'), V('Nepali Nepal', 'ne_NP')]);
t.run(PICK);
ok('ne: unknown ne voice kept', t.w.SHGVoicePick.pick('ne').name === 'Nepali Nepal');
ok('hi: Google हिन्दी', t.w.SHGVoicePick.pick('hi').name === 'Google हिन्दी');
/* 5. no ne voice -> hi (today's fallback), unknown names keep list order + exact region */
t = win([V('Hindi x', 'hi'), V('Hindi India', 'hi-IN'), V('English', 'en-US')]);
t.run(PICK);
ok('ne -> hi-IN exact region first', t.w.SHGVoicePick.pick('ne').name === 'Hindi India');
/* 6. en: Google UK English Female wins over Rishi */
t = win([V('Rishi', 'en-IN'), V('Google UK English Male', 'en-GB'), V('Google UK English Female', 'en-GB')]);
t.run(PICK);
ok('en: female over male', t.w.SHGVoicePick.pick('en').name === 'Google UK English Female', t.w.SHGVoicePick.pick('en'));
ok('"female" is not read as male', t.w.SHGVoicePick.female(V('Google UK English Female', 'en-GB')) === true);
ok('Samsung SMTf00 = female', t.w.SHGVoicePick.female(V('hi-IN-SMTf00', 'hi-IN')) === true);
/* 7. gu: no gu voice -> hi */
t = win([V('Microsoft Swara', 'hi-IN')]);
t.run(PICK);
ok('gu -> hi', t.w.SHGVoicePick.pick('gu').name === 'Microsoft Swara');
ok('en with no English voice = null', t.w.SHGVoicePick.pick('en') === null);
/* 8. tune(): voice, lang, pitch 1.1, rate untouched */
const u = { rate: 0.9 }; t.w.SHGVoicePick.tune(u, 'hi');
ok('tune voice+lang', u.voice && u.voice.name === 'Microsoft Swara' && u.lang === 'hi-IN');
ok('tune pitch 1.1, rate kept', u.pitch === 1.1 && u.rate === 0.9, u);
const u2 = {}; t.w.SHGVoicePick.tune(u2, 'en');
ok('tune with no voice: lang only', !u2.voice && u2.lang === 'en-IN' && u2.pitch === 1.1, u2);
/* 9. no voices at all / no speech API */
t = win([]); t.run(PICK);
ok('empty list -> null', t.w.SHGVoicePick.pick('ne') === null);
t = win([], { noTts: true }); t.run(PICK);
ok('no TTS -> ok false, null', t.w.SHGVoicePick.ok === false && t.w.SHGVoicePick.pick('hi') === null);
/* 10. voices arrive late (voiceschanged) -> memo refreshed */
const late = [];
t = win(late); t.run(PICK);
ok('late: null first', t.w.SHGVoicePick.pick('hi') === null);
late.push(V('Microsoft Kalpana', 'hi-IN'));
ok('late: found after list grows', t.w.SHGVoicePick.pick('hi') && t.w.SHGVoicePick.pick('hi').name === 'Microsoft Kalpana');

/* 11. 38-voice.js speaks through the picker: female voice + pitch, rate from settings */
t = win([V('Microsoft Madhur', 'hi-IN'), V('Microsoft Swara', 'hi-IN')]);
t.run(PICK);
t.run(CORE, { 'data-cfg': JSON.stringify({ on: 1, qf: '00:00', qt: '00:00', rate: 0.85 }), src: '/assets/js/38-voice.js?v=1' });
let r = t.w.SHGVoice.say('नमस्ते', { lang: 'ne', force: true });
ok('38-voice says', r === 'spoke', r);
const s0 = t.spoken[0] || {};
ok('38-voice: Swara + pitch 1.1 + rate 0.85', s0.voice && s0.voice.name === 'Microsoft Swara' && s0.pitch === 1.1 && s0.rate === 0.85, { v: s0.voice, p: s0.pitch, r: s0.rate });
ok('38-voice did not fetch the picker again', !t.added.some((x) => x.tagName === 'script'));
/* 12. 38-voice alone (admin / track page): it fetches voice-pick.js next to itself, and still speaks with its own pick meanwhile */
t = win([V('Microsoft Madhur', 'hi-IN')]);
t.run(CORE, { 'data-cfg': JSON.stringify({ on: 1, qf: '00:00', qt: '00:00' }), src: '/assets/js/38-voice.js?v=77' });
const sc = t.added.filter((x) => x.tagName === 'script')[0];
ok('38-voice alone fetches /assets/js/voice-pick.js?v=77', sc && sc.src === '/assets/js/voice-pick.js?v=77', sc && sc.src);
r = t.w.SHGVoice.say('hello', { lang: 'hi', force: true });
ok('38-voice alone still speaks (old pick)', r === 'spoke' && t.spoken[0].voice.name === 'Microsoft Madhur');
/* 13. 38-voice with no voice -> chime path ('novoice'), unchanged */
t = win([]); t.run(PICK);
t.run(CORE, { 'data-cfg': JSON.stringify({ on: 1, qf: '00:00', qt: '00:00' }), src: '/assets/js/38-voice.js' });
r = t.w.SHGVoice.say('नमस्ते', { lang: 'ne', force: true });
ok('no voice -> novoice (chime + text)', r === 'novoice' && t.spoken.length === 0, r);

console.log(pass + ' pass, ' + fail + ' fail');
process.exit(fail ? 1 : 0);
