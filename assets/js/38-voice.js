/* =====================================================================
 *  38-voice.js — window.SHGVoice, the ONE small speaker of "बोल्ने सहायक"
 *  (wc1 B3 VR4, 2 Dec 2026). ES5, no library.
 *
 *  - voice pick: ne-NP > hi-IN (reads the Devanagari text) > no voice =
 *    the text is shown with a soft chime (many cheap phones have neither);
 *  - its own queue: never cuts the navigator's / track page's speech, stop()
 *    cancels only while one of OUR lines is playing;
 *  - quiet hours from settings (default 21:30-07:00), urgent lines pass;
 *    one-tap mute chip while speaking (tap = stop, tap again = 8 h quiet);
 *  - Nepali / Hindi words for numbers, clock times ("बिहान साढे सात बजे"),
 *    durations, and a PNR tail read digit by digit (never the whole PNR);
 *  - browsers speak only after the person tapped the page once: say()
 *    then answers 'gesture' and the caller shows a "🔊 सुन्नुहोस्" card.
 *
 *  Config: this tag's data-cfg (track page / staff panel) or
 *  SHG_BOOT.settings (app). Switch voice_remind_on off = this file returns
 *  at once and defines nothing.
 * ===================================================================== */
(function () {
  'use strict';
  if (window.SHGVoice) return;
  var me = document.currentScript;
  var C = null;
  try { if (me && me.getAttribute('data-cfg')) C = JSON.parse(me.getAttribute('data-cfg')); } catch (e) { C = null; }
  if (!C) {
    var s = (window.SHG_BOOT && window.SHG_BOOT.settings) || {};
    C = { on: s.voice_remind_on, qf: s.voice_quiet_from, qt: s.voice_quiet_to, rate: s.voice_rate, cust: s.voice_remind_customer_on };
  }
  function yes(v) { return v === true || v === 1 || v === '1' || v === 'true'; }
  if (!C || !yes(C.on)) return;

  var TTS = false;
  try { TTS = !!window.speechSynthesis && typeof window.SpeechSynthesisUtterance === 'function'; } catch (e) {}
  var RATE = parseFloat(C.rate); if (!(RATE >= 0.6 && RATE <= 1.3)) RATE = 0.9;
  var LS_MUTE = 'shg:vr:mute';
  function lsGet(k) { try { return localStorage.getItem(k); } catch (e) { return null; } }
  function lsSet(k, v) { try { localStorage.setItem(k, v); } catch (e) {} }

  /* ---------- words ---------- */
  var NE = ('शून्य एक दुई तीन चार पाँच छ सात आठ नौ दस एघार बाह्र तेह्र चौध पन्ध्र सोह्र सत्र अठार उन्नाइस बीस ' +
    'एक्काइस बाइस तेइस चौबीस पच्चीस छब्बीस सत्ताइस अट्ठाइस उनन्तीस तीस एकतीस बत्तीस तेत्तीस चौँतीस पैँतीस छत्तीस सैँतीस अठतीस उनन्चालीस चालीस ' +
    'एकचालीस बयालीस त्रिचालीस चवालीस पैँतालीस छयालीस सतचालीस अठचालीस उनन्चास पचास एकाउन्न बाउन्न त्रिपन्न चवन्न पचपन्न छपन्न सन्ताउन्न अन्ठाउन्न उनन्साठी साठी ' +
    'एकसट्ठी बयसट्ठी त्रिसट्ठी चौसट्ठी पैँसट्ठी छयसट्ठी सतसट्ठी अठसट्ठी उनन्सत्तरी सत्तरी एकहत्तर बहत्तर त्रिहत्तर चौहत्तर पचहत्तर छयहत्तर सतहत्तर अठहत्तर उनासी असी ' +
    'एकासी बयासी त्रियासी चौरासी पचासी छयासी सतासी अठासी उनान्नब्बे नब्बे एकानब्बे बयानब्बे त्रियानब्बे चौरानब्बे पन्चानब्बे छयानब्बे सन्तानब्बे अन्ठानब्बे उनान्सय').split(' ');
  var HI = ('शून्य एक दो तीन चार पाँच छह सात आठ नौ दस ग्यारह बारह तेरह चौदह पंद्रह सोलह सत्रह अठारह उन्नीस बीस ' +
    'इक्कीस बाईस तेईस चौबीस पच्चीस छब्बीस सत्ताईस अट्ठाईस उनतीस तीस इकतीस बत्तीस तैंतीस चौंतीस पैंतीस छत्तीस सैंतीस अड़तीस उनतालीस चालीस ' +
    'इकतालीस बयालीस तैंतालीस चवालीस पैंतालीस छियालीस सैंतालीस अड़तालीस उनचास पचास इक्यावन बावन तिरपन चौवन पचपन छप्पन सत्तावन अट्ठावन उनसठ साठ ' +
    'इकसठ बासठ तिरसठ चौंसठ पैंसठ छियासठ सड़सठ अड़सठ उनहत्तर सत्तर इकहत्तर बहत्तर तिहत्तर चौहत्तर पचहत्तर छिहत्तर सतहत्तर अठहत्तर उन्यासी अस्सी ' +
    'इक्यासी बयासी तिरासी चौरासी पचासी छियासी सत्तासी अट्ठासी नवासी नब्बे इक्यानवे बानवे तिरानवे चौरानवे पंचानवे छियानवे सत्तानवे अट्ठानवे निन्यानवे').split(' ');

  function L(lang) { return lang === 'hi' || lang === 'en' ? lang : 'ne'; }
  /* 0..99 999 as words; bigger numbers stay digits */
  function num(n, lang) {
    n = Math.floor(Math.abs(+n || 0)); lang = L(lang);
    if (lang === 'en') return String(n);
    var T = lang === 'hi' ? HI : NE;
    if (n < 100) return T[n];
    if (n < 1000) { var r = n % 100; return T[Math.floor(n / 100)] + (lang === 'hi' ? ' सौ' : ' सय') + (r ? ' ' + T[r] : ''); }
    if (n < 100000) { var r2 = n % 1000; return num(Math.floor(n / 1000), lang) + ' हजार' + (r2 ? ' ' + num(r2, lang) : ''); }
    return String(n);
  }
  function deva(s) { return String(s).replace(/[0-9]/g, function (d) { return '०१२३४५६७८९'.charAt(+d); }); }
  function hm(s) { var m = /^(\d{1,2}):(\d{2})/.exec(String(s || '')); return m ? [+m[1] % 24, +m[2] % 60] : null; }
  function part(h, lang) {
    if (lang === 'hi') return h >= 4 && h <= 11 ? 'सुबह' : (h >= 12 && h <= 15 ? 'दोपहर' : (h >= 16 && h <= 19 ? 'शाम' : 'रात'));
    return h >= 4 && h <= 11 ? 'बिहान' : (h >= 12 && h <= 15 ? 'दिउँसो' : (h >= 16 && h <= 19 ? 'साँझ' : 'राति'));
  }
  /* '07:30' -> 'बिहान साढे सात बजे' / 'सुबह साढ़े सात बजे' / '7:30 AM' */
  function time(s, lang) {
    var t = hm(s); if (!t) return ''; lang = L(lang);
    var h = t[0], m = t[1], h12 = h % 12 || 12, nx = h12 % 12 + 1;
    if (lang === 'en') return h12 + (m ? ':' + (m < 10 ? '0' : '') + m : '') + (h < 12 ? ' AM' : ' PM');
    var hi = lang === 'hi', P = part(h, lang), N = function (x) { return num(x, lang); }, B = ' बजे';
    if (m === 0) return P + ' ' + N(h12) + B;
    if (m === 15) return P + ' सवा ' + N(h12) + B;
    if (m === 30) return P + ' ' + (h12 === 1 ? (hi ? 'डेढ़' : 'डेढ') : h12 === 2 ? (hi ? 'ढाई' : 'अढाई') : (hi ? 'साढ़े ' : 'साढे ') + N(h12)) + B;
    if (m === 45) return P + ' पौने ' + N(nx) + B;
    return P + ' ' + N(h12) + (hi ? ' बजकर ' + N(m) + ' मिनट' : ' बजेर ' + N(m) + ' मिनेट');
  }
  /* the same clock for the screen: 'राति ९:३० बजे' */
  function timeShown(s, lang) {
    var t = hm(s); if (!t) return ''; lang = L(lang);
    var h12 = t[0] % 12 || 12, clock = h12 + ':' + (t[1] < 10 ? '0' : '') + t[1];
    if (lang === 'en') return clock + (t[0] < 12 ? ' AM' : ' PM');
    return part(t[0], lang) + ' ' + deva(clock) + ' बजे';
  }
  /* 120 -> 'दुई घण्टा', 90 -> 'डेढ घण्टा', 15 -> 'पन्ध्र मिनेट' */
  function dur(min, lang) {
    min = Math.max(0, Math.round(+min || 0)); lang = L(lang);
    var hi = lang === 'hi';
    if (lang === 'en') return min < 60 ? min + ' minutes' : (Math.round(min / 30) / 2) + ' hours';
    if (min < 60) return num(min, lang) + (hi ? ' मिनट' : ' मिनेट');
    var h = Math.floor(min / 60), r = min % 60, H = hi ? ' घंटे' : ' घण्टा';
    if (r < 15) return num(h, lang) + H;
    if (r >= 45) return num(h + 1, lang) + H;
    return (h === 1 ? (hi ? 'डेढ़' : 'डेढ') : h === 2 ? (hi ? 'ढाई' : 'अढाई') : (hi ? 'साढ़े ' : 'साढे ') + num(h, lang)) + H;
  }
  /* the last 4 characters, one by one ('SHG-1234' -> 'एक दुई तीन चार'); never the whole PNR */
  function pnrTail(p, lang) {
    var t = String(p || '').replace(/[^A-Za-z0-9]/g, '').slice(-4).split(''), out = [];
    for (var i = 0; i < t.length; i++) out.push(/\d/.test(t[i]) ? num(+t[i], lang) : t[i].toUpperCase());
    return out.join(' ');
  }
  /* push titles: no emoji, and only the first language before ' · ' */
  function plain(s) {
    s = String(s == null ? '' : s).split(' · ')[0];
    return s.replace(/[\uD800-\uDBFF][\uDC00-\uDFFF]|[←-⇿⌀-➿⬀-⯿️‍⃣]/g, ' ').replace(/\s+/g, ' ').trim();
  }

  /* ---------- voices ---------- */
  var voices = [];
  function list() { try { var v = window.speechSynthesis.getVoices() || []; if (v.length) voices = v; } catch (e) {} return voices; }
  if (TTS) { list(); try { window.speechSynthesis.addEventListener('voiceschanged', list); } catch (e) {} }
  function find(test) {
    var vs = list();
    for (var i = 0; i < vs.length; i++) { var l = String(vs[i].lang || '').replace('_', '-').toLowerCase(); if (test(l)) return vs[i]; }
    return null;
  }
  /* voice1 (5 Dec 2026): ask voice-pick.js (a female voice inside the language) when it is here;
     admin pages and track.php load this file alone, so it fetches its sibling once */
  if (TTS && !window.SHGVoicePick && me && me.src) {
    try { var vp = document.createElement('script'); vp.src = me.src.replace(/38-voice\.js/, 'voice-pick.js'); vp.async = true; (document.head || document.documentElement).appendChild(vp); } catch (e) {}
  }
  /* ne: ne-NP > ne > hi-IN > hi ; hi: hi-IN > hi ; en: en-IN > en */
  function pick(lang) {
    if (!TTS) return null;
    if (window.SHGVoicePick) return window.SHGVoicePick.pick(L(lang));
    lang = L(lang);
    var hi = function () { return find(function (l) { return l === 'hi-in'; }) || find(function (l) { return l.split('-')[0] === 'hi'; }); };
    if (lang === 'ne') return find(function (l) { return l === 'ne-np'; }) || find(function (l) { return l.split('-')[0] === 'ne'; }) || hi();
    if (lang === 'hi') return hi();
    return find(function (l) { return l === 'en-in'; }) || find(function (l) { return l.split('-')[0] === 'en'; });
  }

  /* ---------- quiet hours + mute ---------- */
  function mins(s, def) { var t = hm(s) || hm(def); return t[0] * 60 + t[1]; }
  var QF = mins(C.qf, '21:30'), QT = mins(C.qt, '07:00');
  function quiet(d) {
    d = d || new Date(); var m = d.getHours() * 60 + d.getMinutes();
    if (QF === QT) return false;
    return QF < QT ? (m >= QF && m < QT) : (m >= QF || m < QT);
  }
  function muted() { var u = parseInt(lsGet(LS_MUTE), 10); return u > Date.now(); }
  function mute(hours) { lsSet(LS_MUTE, hours > 0 ? String(Date.now() + hours * 3600000) : '0'); }

  /* ---------- activation: Chrome speaks only after a tap on this page ---------- */
  var tapped = false;
  function onTap() { tapped = true; }
  try { document.addEventListener('pointerdown', onTap, true); document.addEventListener('keydown', onTap, true); } catch (e) {}
  function activated() {
    if (tapped) return true;
    try { if (navigator.userActivation) return !!navigator.userActivation.hasBeenActive; } catch (e) {}
    return true;   // an old browser without the API: try, it fails silently
  }
  /* call inside a tap: unlocks speech for the page (a silent blank line) */
  function prime() {
    tapped = true;
    if (!TTS) return;
    try { var u = new SpeechSynthesisUtterance(' '); u.volume = 0; window.speechSynthesis.speak(u); } catch (e) {}
  }

  /* ---------- soft chime (WebAudio, no file) ---------- */
  var ac = null;
  function chime() {
    if (window.SHGFeel && SHGFeel.clip && SHGFeel.clip('remind')) return;   /* tk5: a ready-made file never holds the page */
    try {
      var A = window.AudioContext || window.webkitAudioContext; if (!A) return;
      ac = ac || new A(); if (ac.state === 'suspended' && ac.resume) ac.resume();
      [[660, 0], [880, 0.18]].forEach(function (p) {
        var o = ac.createOscillator(), g = ac.createGain(), t0 = ac.currentTime + p[1];
        o.type = 'sine'; o.frequency.value = p[0];
        g.gain.setValueAtTime(0.0001, t0); g.gain.exponentialRampToValueAtTime(0.18, t0 + 0.03); g.gain.exponentialRampToValueAtTime(0.0001, t0 + 0.35);
        o.connect(g); g.connect(ac.destination); o.start(t0); o.stop(t0 + 0.4);
      });
    } catch (e) {}
  }

  /* ---------- UI: mute chip + listen card (inline styles, 44 px targets, 360 px safe) ---------- */
  var css = false;
  function style() {
    if (css) return; css = true;
    var st = document.createElement('style');
    st.textContent = '.vr-chip{position:fixed;right:12px;bottom:calc(84px + env(safe-area-inset-bottom,0px));z-index:9998;min-height:44px;padding:0 16px;border-radius:22px;border:0;' +
      'background:#111827;color:#fff;font:600 15px/44px system-ui,sans-serif;box-shadow:0 4px 14px rgba(0,0,0,.25)}' +
      '.vr-card{position:fixed;left:12px;right:12px;bottom:calc(84px + env(safe-area-inset-bottom,0px));z-index:9997;max-width:520px;margin:0 auto;background:#fff;color:#111827;' +
      'border-radius:16px;padding:14px 14px 12px;box-shadow:0 8px 28px rgba(0,0,0,.22);font:15px/1.5 system-ui,sans-serif;border-top:4px solid #f59e0b}' +
      '.vr-card.urgent{border-top-color:#dc2626}.vr-card b{display:block;font-size:15px;margin:0 32px 4px 0;min-height:30px}.vr-card p{margin:0 0 10px;overflow-wrap:anywhere}' +
      '.vr-card small{display:block;color:#6b7280;font-size:12.5px;margin:-4px 0 10px}' +
      '.vr-card .vr-row{display:flex;gap:8px;flex-wrap:wrap}.vr-card button{min-height:44px;padding:0 16px;border-radius:12px;border:1.5px solid #d1d5db;background:#fff;color:#111827;font:600 15px system-ui,sans-serif}' +
      '.vr-card button.vr-go{background:#16a34a;border-color:#16a34a;color:#fff}.vr-card .vr-x{position:absolute;top:6px;right:6px;width:44px;padding:0;border:0;font-size:20px}' +
      '@media (prefers-color-scheme:dark){.vr-card{background:#1f2937;color:#f9fafb}.vr-card button{background:#111827;color:#f9fafb;border-color:#374151}.vr-card small{color:#9ca3af}}';
    (document.head || document.documentElement).appendChild(st);
  }
  var chip = null, chipT = 0, armed = false;
  function chipShow() {
    if (!document.body) return;
    style();
    if (!chip) {
      chip = document.createElement('button'); chip.type = 'button'; chip.className = 'vr-chip';
      chip.addEventListener('click', function () {
        if (!armed) { stop(); armed = true; chip.textContent = '🔕 ८ घण्टा चुप? · Mute 8 h'; chipLater(5000); return; }
        mute(8); armed = false; chip.textContent = '🔕 ८ घण्टा चुप · Muted'; chipLater(1800);
      });
    }
    armed = false; chip.textContent = '🔇 चुप · Stop';
    if (!chip.parentNode) document.body.appendChild(chip);
    chipLater(0);
  }
  function chipLater(ms) { clearTimeout(chipT); if (ms > 0) chipT = setTimeout(chipHide, ms); }
  function chipHide() { clearTimeout(chipT); armed = false; if (chip && chip.parentNode) chip.parentNode.removeChild(chip); }

  var cardEl = null;
  /* o = {title, text, sub, urgent, listen: label, onListen: fn, buttons: [[label, fn, primary]]} */
  function card(o) {
    if (!document.body) return null;
    style(); closeCard();
    var el = document.createElement('div'); el.className = 'vr-card' + (o.urgent ? ' urgent' : '');
    el.setAttribute('role', 'status'); el.setAttribute('aria-live', o.urgent ? 'assertive' : 'polite');
    var x = document.createElement('button'); x.type = 'button'; x.className = 'vr-x'; x.setAttribute('aria-label', 'बन्द · Close'); x.textContent = '✕';
    x.addEventListener('click', closeCard); el.appendChild(x);
    if (o.title) { var b = document.createElement('b'); b.textContent = o.title; el.appendChild(b); }
    if (o.text) { var p = document.createElement('p'); p.textContent = o.text; el.appendChild(p); }
    if (o.sub) { var sm = document.createElement('small'); sm.textContent = o.sub; el.appendChild(sm); }
    var row = document.createElement('div'); row.className = 'vr-row';
    var btns = (o.buttons || []).slice();
    if (o.onListen) btns.unshift([o.listen || '🔊 सुन्नुहोस् · Listen', o.onListen, true]);
    btns.forEach(function (d) {
      var bt = document.createElement('button'); bt.type = 'button'; bt.textContent = d[0]; if (d[2]) bt.className = 'vr-go';
      bt.addEventListener('click', function () { prime(); try { d[1](); } catch (e) {} });
      row.appendChild(bt);
    });
    if (btns.length) el.appendChild(row);
    document.body.appendChild(el); cardEl = el;
    return el;
  }
  function closeCard() { if (cardEl && cardEl.parentNode) cardEl.parentNode.removeChild(cardEl); cardEl = null; }

  /* ---------- speaking ---------- */
  var ours = 0;   // our lines queued or playing
  /* say(text, {lang, urgent, force}) -> 'spoke' | 'muted' | 'quiet' | 'hidden' | 'gesture' | 'novoice'
     force = the person just tapped "listen": no quiet / mute / activation checks. */
  function say(text, o) {
    o = o || {}; text = String(text || '').trim();
    if (!text) return 'novoice';
    if (!o.force) {
      if (muted()) return 'muted';
      if (!o.urgent && quiet()) return 'quiet';
      if (document.hidden) return 'hidden';
    }
    var v = pick(o.lang);
    if (!v) { chime(); return 'novoice'; }
    if (!o.force && !activated()) return 'gesture';
    try {
      var u = new SpeechSynthesisUtterance(text);
      u.voice = v; u.lang = v.lang || (L(o.lang) === 'ne' ? 'ne-NP' : L(o.lang) === 'hi' ? 'hi-IN' : 'en-IN'); u.rate = RATE;
      if (window.SHGVoicePick) u.pitch = window.SHGVoicePick.pitch;
      var done = function () { ours = Math.max(0, ours - 1); if (!ours && !armed) chipHide(); };
      u.onend = done; u.onerror = done;
      ours++;
      window.speechSynthesis.speak(u);
      chipShow(); chipLater(Math.min(30000, 4000 + text.length * 110));   // Android may never fire onend
      return 'spoke';
    } catch (e) { ours = 0; return 'novoice'; }
  }
  function stop() {
    if (ours > 0) { ours = 0; try { window.speechSynthesis.cancel(); } catch (e) {} }
  }
  function hasVoice(lang) { return !!pick(lang); }

  window.SHGVoice = {
    cfg: C, tts: TTS, say: say, stop: stop, pick: pick, hasVoice: hasVoice, prime: prime, chime: chime,
    quiet: quiet, muted: muted, mute: mute, activated: activated,
    num: num, time: time, timeShown: timeShown, dur: dur, pnrTail: pnrTail, plain: plain, deva: deva,
    card: card, closeCard: closeCard
  };
  try { document.dispatchEvent(new CustomEvent('shg-voice-ready')); } catch (e) {}
})();
