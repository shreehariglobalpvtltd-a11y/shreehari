/* =====================================================================
 *  admin-voice.js — the staff / agent panel SPEAKS the ring (wc1 B3 VR6,
 *  2 Dec 2026). ES5. Printed by admin/_guard.php only while
 *  voice_remind_on + voice_remind_staff_on are on (VoiceFeed::staffScriptTag);
 *  then each phone still opts in (localStorage shg:vr:staff).
 *
 *  Inputs - both are events the server already raised (AlertBus):
 *   (a) a ring push while this panel is open (sw.js 'shg-push', ring:1,
 *       event from AlertBus::pushPayload);
 *   (b) the ring bar admin-ring.js draws (#shgRing / #shgRingT), for a
 *       handset without push. admin-ring.js itself is not touched.
 *  Never presses Seen / ack. SOS and pickup calls speak in quiet hours
 *  (AlertBus LOUD list). The speaker is 38-voice.js (SHGVoice), loaded on
 *  demand from data-cfg.core so there is one voice code, not two.
 * ===================================================================== */
(function () {
  'use strict';
  var me = document.currentScript, C = null;
  var PREVIEW = !!(me && me.getAttribute('data-preview') === '1');   // admin/voice-reminders.php: the lines only
  try { C = JSON.parse((me && me.getAttribute('data-cfg')) || 'null'); } catch (e) { C = null; }
  if (!PREVIEW && (!C || !C.on || !C.core)) return;
  var LS = 'shg:vr:staff';
  function lsGet(k) { try { return localStorage.getItem(k); } catch (e) { return null; } }
  function lsSet(k, v) { try { localStorage.setItem(k, v); } catch (e) {} }
  function on() { return lsGet(LS) === '1'; }

  /* event -> [line, short line for a selling screen, urgent] */
  var LINES = {
    new_booking: ['नयाँ टिकट आयो।', 'नयाँ टिकट।', false],
    agent_ticket: ['एजेन्टको नयाँ टिकट आयो।', 'नयाँ टिकट।', false],
    desk_ticket: ['काउन्टरको नयाँ टिकट आयो।', 'नयाँ टिकट।', false],
    pickup_call: ['यात्रुलाई फोन गर्नुहोस्। बस नजिक छ।', 'यात्रुलाई फोन गर्नुहोस्।', true],
    pickup_call_office: ['यात्रुलाई फोन गर्नुहोस्। एजेन्टले अझै फोन गरेको छैन।', 'यात्रुलाई फोन गर्नुहोस्।', true],
    driver_sos: ['आपत्काल! चालकको SOS, तुरुन्त हेर्नुहोस्।', 'आपत्काल! SOS।', true],
    proof_waiting: ['भुक्तानी प्रमाण पर्खिरहेको छ।', 'भुक्तानी प्रमाण।', false],
    agent_credit_low: ['एजेन्टको उधारो सीमा नजिक छ।', 'उधारो सीमा नजिक।', false],
    payment_confirmed: ['भुक्तानी पक्का भयो।', 'भुक्तानी पक्का।', false],
    change_request: ['टिकट परिवर्तनको अनुरोध आयो।', 'परिवर्तन अनुरोध।', false],
    hold_expired: ['होल्ड गरिएको सिटको समय सकियो।', 'होल्ड सकियो।', false],
    bus_late: ['बस ढिलो छ।', 'बस ढिलो।', false],
    report_ready: ['रिपोर्ट तयार छ।', 'रिपोर्ट तयार।', false],
    gps_silent: ['बसको GPS चुप छ, जाँच गर्नुहोस्।', 'GPS चुप।', false],
    many: ['धेरै नयाँ सूचना आएका छन्।', 'धेरै सूचना।', false]
  };
  if (PREVIEW) { window.SHGVoiceStaffLines = LINES; return; }
  /* a ring without an event (older push, or the bar): guess from the words the office already sees */
  function classify(text, sos) {
    var t = String(text || '');
    if (sos || /SOS|आपत्काल|emergency/i.test(t)) return 'driver_sos';
    if (/फोन गर|call the passenger|pickup call/i.test(t)) return 'pickup_call';
    if (/प्रमाण|proof/i.test(t)) return 'proof_waiting';
    if (/टिकट|ticket|booking/i.test(t)) return 'new_booking';
    return '';
  }
  function selling() { var s = document.getElementById('smartBook'); return !!(s && s.offsetParent !== null); }

  var last = {};
  function speak(ev, title, pnr4, loud) {
    var V = window.SHGVoice;
    if (!V || !on()) return;
    var L = LINES[ev], key = ev || ('t:' + String(title || '').slice(0, 40));
    if (last[key] && Date.now() - last[key] < 120000) return;   // the push and the bar are one ring
    last[key] = Date.now();
    var urgent = !!loud || !!(L && L[2]);
    var text = L ? (selling() ? L[1] : L[0]) : V.plain(title);
    if (!text) return;
    if (pnr4 && !selling() && /^(new_booking|agent_ticket|desk_ticket)$/.test(ev)) {
      text += ' अन्तिम अङ्क ' + V.pnrTail(pnr4, 'ne') + '।';
    }
    var r = V.say(text, { lang: 'ne', urgent: urgent });
    if (r === 'spoke' && ev === 'driver_sos') V.say(text, { lang: 'ne', urgent: true });   // SOS: said twice
    if (r === 'gesture' || r === 'novoice') {
      V.card({ title: '🔊 बोल्ने सहायक', text: text, urgent: urgent,
        sub: r === 'novoice' ? 'यो फोनमा नेपाली/हिन्दी आवाज छैन — लेखेर देखाइयो।' : '',
        onListen: r === 'gesture' ? function () { V.closeCard(); V.say(text, { lang: 'ne', urgent: true, force: true }); } : null });
    }
  }

  function watchPush() {
    if (!('serviceWorker' in navigator)) return;
    try {
      navigator.serviceWorker.addEventListener('message', function (e) {
        var d = (e && e.data) || {};
        if (d.type !== 'shg-push' || !d.ring) return;
        var ev = d.event && LINES[d.event] ? d.event : classify(d.title + ' ' + d.body, false);
        speak(ev, d.title, d.pnr4, d.loud);
      });
    } catch (e) {}
  }
  /* the ring bar: speak when it starts ringing (class 'ringing' / 'sos') */
  function watchBar() {
    var ring = document.getElementById('shgRing');
    if (!ring || !window.MutationObserver) return false;
    var was = false;
    var check = function () {
      var now = /\bringing\b/.test(ring.className) || /\bsos\b/.test(ring.className);
      if (now && !was) {
        var tEl = document.getElementById('shgRingT'), t = tEl ? tEl.textContent : '';
        speak(classify(t, /\bsos\b/.test(ring.className)), t, '', /\bsos\b/.test(ring.className));
      }
      was = now;
    };
    new MutationObserver(check).observe(ring, { attributes: true, attributeFilter: ['class'] });
    check();
    return true;
  }
  /* admin-ring.js builds #shgRing on its first ring: wait for it without polling */
  function waitBar() {
    if (watchBar() || !window.MutationObserver || !document.body) return;
    var mo = new MutationObserver(function () { if (document.getElementById('shgRing')) { mo.disconnect(); watchBar(); } });
    mo.observe(document.body, { childList: true });
  }

  function ask() {
    var V = window.SHGVoice, v = lsGet(LS);
    if (!V || v === '1' || v === '0') return;
    try { if (sessionStorage.getItem('shg:vr:staff:later') === '1') return; } catch (e) {}
    /* 26 Dec 2026: the card sat on top of the ticket button of the one-tap card and SmartBook - ask on the other pages */
    if (document.getElementById('otCard') || document.getElementById('smartBook')) return;
    var el = V.card({
      title: '🔊 बोल्ने सहायक',
      text: 'नयाँ टिकट, यात्रुलाई फोन, SOS — यो फोनमा बोलेर सुनाउने?',
      sub: 'प्यानल खुला भएको बेला मात्र बोल्छ। राति चुप (SOS र फोन बाहेक)। "देखेँ" आफैं थिच्दैन।',
      buttons: [['हो · Yes', function () { lsSet(LS, '1'); V.closeCard(); V.say('ठीक छ। अब सूचना बोलेर सुनाउँछु।', { lang: 'ne', force: true }); }, true],
                ['पर्दैन · No', function () { lsSet(LS, '0'); V.closeCard(); }]]
    });
    if (el) { var x = el.querySelector('.vr-x'); if (x) x.addEventListener('click', function () { try { sessionStorage.setItem('shg:vr:staff:later', '1'); } catch (e) {} }); }
  }

  function start() { watchPush(); waitBar(); setTimeout(ask, 1500); }
  if (window.SHGVoice) { start(); return; }
  var s = document.createElement('script');
  s.src = C.core; s.defer = true;
  s.setAttribute('data-cfg', JSON.stringify({ on: 1, qf: C.qf, qt: C.qt, rate: C.rate }));
  s.onload = start;
  (document.head || document.documentElement).appendChild(s);
})();
