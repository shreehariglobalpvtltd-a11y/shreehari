/* =====================================================================
 *  voice-pick.js — window.SHGVoicePick, the ONE place that chooses the
 *  phone's own text-to-speech voice (voice1, 5 Dec 2026; owner: "ali
 *  ramro awaz ... keti ko sweet AI jasto"). ES5, no library, ~2 KB.
 *
 *  Every spoken line of the web app asks here: 38-voice.js (SHGVoice),
 *  track-simple.js, 27-smartbook.js, 19-premium.js, 16-lazy.js,
 *  admin/quick-ticket.php, navigate.html sayText (SHARI NAV's recorded
 *  voice pack stays first; this is only its phone-voice fallback).
 *  A caller that finds no SHGVoicePick (an old cached page) keeps its own
 *  old choice, so nothing breaks while phones update.
 *
 *  - language first, as before: ne -> ne-NP / ne-* then hi-IN / hi-*,
 *    hi -> hi, gu -> gu then hi, en -> en;
 *  - inside that language a FEMALE voice wins: known names (Google हिन्दी,
 *    Microsoft Swara / Kalpana / Heera / Hemkala / Neerja / Dhwani, Apple
 *    Lekha / Veena, Samsung "...f00") or a name with "female"; a name we
 *    know is male loses; unknown names keep today's order (exact region
 *    first, then the list order);
 *  - Nepali only: when the best Nepali voice is a KNOWN man and a known
 *    female Hindi voice is there, the Hindi woman reads the Devanagari;
 *  - tune(u, lang) sets voice + lang + a softer pitch 1.1; the rate stays
 *    whatever the caller set. No voice = null: the caller's chime / text
 *    path is unchanged.
 * ===================================================================== */
(function () {
  'use strict';
  if (window.SHGVoicePick) return;
  var OK = false;
  try { OK = !!window.speechSynthesis && typeof window.SpeechSynthesisUtterance === 'function'; } catch (e) {}
  var PITCH = 1.1;
  var ORDER = { ne: ['ne', 'hi'], hi: ['hi'], gu: ['gu', 'hi'], en: ['en'] };
  var TAG = { ne: 'ne-NP', hi: 'hi-IN', gu: 'gu-IN', en: 'en-IN' };
  var FEMALE = /female|woman|swara|kalpana|heera|hemkala|neerja|dhwani|lekha|veena|aditi|raveena|kajal|zira|aria\b|jenny|samantha|google (हिन्दी|hindi)|smtf\d/i;
  var MALE = /(^|[^e])male\b|\bman\b|hemant|madhur|prabhat|sagar|niranjan|ravi\b|rishi|david|mark\b|guy\b|smtm\d/i;

  function L(lang) { lang = String(lang || '').toLowerCase().split(/[-_]/)[0]; return ORDER[lang] ? lang : 'ne'; }
  function tagOf(v) { return String((v && v.lang) || '').replace('_', '-').toLowerCase(); }
  /* 2 = a woman we know, 0 = a man we know, 1 = cannot tell */
  function sex(v) { var n = String((v && v.name) || ''); return FEMALE.test(n) ? 2 : (MALE.test(n) ? 0 : 1); }

  var voices = [], memo = {};
  function list() {
    if (!OK) return voices;
    try { var v = window.speechSynthesis.getVoices() || []; if (v.length !== voices.length) { voices = v; memo = {}; } } catch (e) {}
    return voices;
  }
  if (OK) { list(); try { window.speechSynthesis.addEventListener('voiceschanged', function () { memo = {}; list(); }); } catch (e) {} }

  /* the best voice of ONE language (prefix), or null */
  function best(pre) {
    var vs = list(), want = TAG[pre].toLowerCase(), top = null, topS = -1;
    for (var i = 0; i < vs.length; i++) {
      var l = tagOf(vs[i]);
      if (l.split('-')[0] !== pre) continue;
      var s = sex(vs[i]) * 2 + (l === want ? 1 : 0);
      if (s > topS) { top = vs[i]; topS = s; }
    }
    return top;
  }

  function pick(lang) {
    if (!OK) return null;
    lang = L(lang);
    list();
    if (Object.prototype.hasOwnProperty.call(memo, lang)) return memo[lang];
    var tiers = ORDER[lang], v = null, i;
    for (i = 0; i < tiers.length && !v; i++) v = best(tiers[i]);
    if (v && lang === 'ne' && sex(v) === 0) {
      var h = best('hi');
      if (h && sex(h) === 2) v = h;
    }
    memo[lang] = v || null;
    return memo[lang];
  }

  /* put the chosen voice on an utterance; returns the voice (or null) */
  function tune(u, lang, v) {
    if (!u) return null;
    if (v === undefined) v = pick(lang);
    try {
      if (v) { u.voice = v; u.lang = v.lang || TAG[L(lang)]; } else { u.lang = TAG[L(lang)]; }
      u.pitch = PITCH;
    } catch (e) {}
    return v || null;
  }

  window.SHGVoicePick = { ok: OK, pick: pick, tune: tune, female: function (v) { return sex(v) === 2; }, pitch: PITCH };
})();
