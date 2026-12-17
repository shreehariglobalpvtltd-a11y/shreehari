/* =====================================================================
 *  39-voice-remind.js — "बोल्ने सहायक", the customer's speaking reminder
 *  bot (wc1 B3 VR5 + VR9, 2 Dec 2026). ES5. Needs 38-voice.js (SHGVoice).
 *
 *  It SPEAKS only what the server already sent - never a schedule of its own:
 *   (a) a push arriving while the app is open (sw.js 'shg-push' message),
 *   (b) /api/reminders.php (the claim rows of the existing crons), asked on
 *       open, when the page comes back to the front, and every `poll` s
 *       only while a trip is near (the server says how often),
 *   (c) a notification tapped while the app was closed (sw.js leaves it
 *       in Cache 'shg-voice-tap-v1') -> a "🔊 सुन्नुहोस्" card, because a
 *       freshly opened page may not speak before a tap.
 *  Opt-in per phone (localStorage shg:vr:on), shown on #/my, the ticket
 *  view and the track page (track.php passes data-pnr / data-k / data-lang).
 *  Never says "paid", never an amount, never a name or a whole PNR.
 *  Switches voice_remind_on + voice_remind_customer_on off = returns at once.
 * ===================================================================== */
(function () {
  'use strict';
  var V = window.SHGVoice;
  if (!V || !V.cfg) return;
  var me = document.currentScript;
  /* admin/voice-reminders.php loads this file with data-preview="1" to hear the lines before customers do */
  var PREVIEW = !!(me && me.getAttribute('data-preview') === '1');
  var c = V.cfg.cust;
  if (!PREVIEW && !(c === true || c === 1 || c === '1' || c === 'true')) return;

  var PNR = (me && me.getAttribute('data-pnr')) || '', KEY = (me && me.getAttribute('data-k')) || '';
  var TRACK = !!PNR;
  var LS_ON = 'shg:vr:on', LS_SAID = 'shg:vr:said';
  function lsGet(k) { try { return localStorage.getItem(k); } catch (e) { return null; } }
  function lsSet(k, v) { try { localStorage.setItem(k, v); } catch (e) {} }
  function ssGet(k) { try { return sessionStorage.getItem(k); } catch (e) { return null; } }
  function ssSet(k, v) { try { sessionStorage.setItem(k, v); } catch (e) {} }
  function isOn() { return lsGet(LS_ON) === '1'; }
  function lang() {
    var l = TRACK ? me.getAttribute('data-lang') : (typeof LANG === 'string' ? LANG : '');
    return l === 'hi' || l === 'en' ? l : 'ne';
  }

  /* ---------- the lines (Nepali first; Hindi, English) ---------- */
  var P = {
    ne: {
      reminder_24h: 'नमस्ते। {DAY} {T} तपाईंको बस छ। चढ्ने ठाउँ {STOP}। टिकट र परिचयपत्र तयार राख्नुहोस्।',
      reminder_12h: 'सम्झना: {DAY} {T} {STOP}बाट तपाईंको बस छ। टिकट र परिचयपत्र तयार राख्नुहोस्।',
      reminder_2h: 'तपाईंको बस करिब {DUR}मा {STOP}बाट छुट्छ। समयमै पुग्नुहोस्।',
      jn_board_1h: 'ध्यान दिनुहोस्! तपाईंको बस करिब {DUR}मा {STOP} आउँछ। सामान र परिचयपत्र तयार राख्नुहोस्।',
      bus_near_15: 'बस करिब {DUR}मा तपाईंको स्टप {STOP} आइपुग्छ।',
      bus_near_5: 'ध्यान दिनुहोस्! बस करिब {DUR}मा तपाईंको स्टप {STOP} आइपुग्छ।',
      pickup_call: 'तालिका अनुसार बस करिब {DUR}मा {STOP} आउँछ, ढिलो हुन सक्छ।',
      pay_due: 'तपाईंको सिट {DAY} {T}सम्म राखिएको छ। भुक्तानी बाँकी छ।',
      departed: 'तपाईंको बस यात्रामा निस्कियो।',
      border: 'बस सीमामा पुग्दैछ। परिचयपत्र तयार राख्नुहोस्।',
      arrived: 'बस {STOP} पुग्यो। धन्यवाद!',
      jn_started: 'नमस्ते! यात्रा सुरु भयो। तपाईंको यात्रा सुरक्षित रहोस्।',
      jn_late: 'माफ गर्नुहोस्, बस करिब {LATE} ढिलो छ।',
      jn_halt_next: 'बस केही बेरमा खाना वा विश्रामका लागि रोकिन्छ।',
      jn_halt_on: 'बस विश्रामका लागि रोकिएको छ। समयमै बसमा फर्कनुहोस्।',
      jn_halt_end: 'बस छिट्टै हिँड्छ। आफ्नो सिटमा फर्कनुहोस्।',
      jn_border_near: 'बस सीमा नजिक आइपुग्यो। परिचयपत्र तयार राख्नुहोस्।',
      jn_drop_near: 'ध्यान दिनुहोस्! तपाईं झर्ने ठाउँ {STOP} नजिक आयो। सामान तयार राख्नुहोस्।',
      jn_reached: 'बस {STOP} पुग्यो। सुरक्षित यात्राका लागि धन्यवाद!',
      ticket_ready: 'तपाईंको टिकट तयार छ।',
      ann: 'बसबाट सूचना: {TEXT}',
      tt: ' (तालिका अनुसार)', stop: 'तपाईंको स्टप', day: ['आज', 'भोलि', 'पर्सि'], some: 'केही समय',
      welcome: 'नमस्ते! अब तपाईंको यात्राको सम्झना म बोलेर सुनाउँछु।'
    },
    hi: {
      reminder_24h: 'नमस्ते। {DAY} {T} आपकी बस है। चढ़ने की जगह {STOP}। टिकट और पहचान पत्र तैयार रखें।',
      reminder_12h: 'याद दिलाना: {DAY} {T} {STOP} से आपकी बस है। टिकट और पहचान पत्र तैयार रखें।',
      reminder_2h: 'आपकी बस लगभग {DUR} में {STOP} से निकलेगी। समय पर पहुँचें।',
      jn_board_1h: 'ध्यान दें! आपकी बस लगभग {DUR} में {STOP} आएगी। सामान और पहचान पत्र तैयार रखें।',
      bus_near_15: 'बस लगभग {DUR} में आपके स्टॉप {STOP} पहुँचेगी।',
      bus_near_5: 'ध्यान दें! बस लगभग {DUR} में आपके स्टॉप {STOP} पहुँचेगी।',
      pickup_call: 'समय-सारणी के अनुसार बस लगभग {DUR} में {STOP} आएगी, देर हो सकती है।',
      pay_due: 'आपकी सीट {DAY} {T} तक रखी गई है। भुगतान बाकी है।',
      departed: 'आपकी बस यात्रा पर निकल चुकी है।',
      border: 'बस सीमा पर पहुँच रही है। पहचान पत्र तैयार रखें।',
      arrived: 'बस {STOP} पहुँच गई। धन्यवाद!',
      jn_started: 'नमस्ते! यात्रा शुरू हो गई। आपकी यात्रा सुरक्षित रहे।',
      jn_late: 'माफ़ कीजिए, बस लगभग {LATE} देर से है।',
      jn_halt_next: 'बस थोड़ी देर में खाने या आराम के लिए रुकेगी।',
      jn_halt_on: 'बस आराम के लिए रुकी है। समय पर बस में लौटें।',
      jn_halt_end: 'बस जल्दी चलेगी। अपनी सीट पर लौटें।',
      jn_border_near: 'बस सीमा के पास पहुँच गई। पहचान पत्र तैयार रखें।',
      jn_drop_near: 'ध्यान दें! आपके उतरने की जगह {STOP} पास है। सामान तैयार रखें।',
      jn_reached: 'बस {STOP} पहुँच गई। सुरक्षित यात्रा के लिए धन्यवाद!',
      ticket_ready: 'आपका टिकट तैयार है।',
      ann: 'बस से सूचना: {TEXT}',
      tt: ' (समय-सारणी के अनुसार)', stop: 'आपका स्टॉप', day: ['आज', 'कल', 'परसों'], some: 'कुछ समय',
      welcome: 'नमस्ते! अब आपकी यात्रा की याद मैं बोलकर सुनाऊँगा।'
    },
    en: {
      reminder_24h: 'Hello. Your bus is {DAY} at {T}. Boarding point {STOP}. Keep your ticket and ID ready.',
      reminder_12h: 'Reminder: your bus is {DAY} at {T} from {STOP}. Keep your ticket and ID ready.',
      reminder_2h: 'Your bus leaves {STOP} in about {DUR}. Please be on time.',
      jn_board_1h: 'Attention! Your bus reaches {STOP} in about {DUR}. Keep your luggage and ID ready.',
      bus_near_15: 'The bus reaches your stop {STOP} in about {DUR}.',
      bus_near_5: 'Attention! The bus reaches your stop {STOP} in about {DUR}.',
      pickup_call: 'As per the timetable the bus reaches {STOP} in about {DUR}. It may be late.',
      pay_due: 'Your seat is held until {T} {DAY}. Payment is still due.',
      departed: 'Your bus has set off.',
      border: 'The bus is reaching the border. Keep your ID ready.',
      arrived: 'The bus has reached {STOP}. Thank you!',
      jn_started: 'Hello! The journey has started. Have a safe trip.',
      jn_late: 'Sorry, the bus is running about {LATE} late.',
      jn_halt_next: 'The bus will stop soon for food or rest.',
      jn_halt_on: 'The bus has stopped for a rest. Please be back on time.',
      jn_halt_end: 'The bus leaves soon. Please go back to your seat.',
      jn_border_near: 'The bus is near the border. Keep your ID ready.',
      jn_drop_near: 'Attention! Your drop point {STOP} is near. Keep your luggage ready.',
      jn_reached: 'The bus has reached {STOP}. Thank you for travelling with us!',
      ticket_ready: 'Your ticket is ready.',
      ann: 'Message from the bus: {TEXT}',
      tt: ' (as per timetable)', stop: 'your stop', day: ['today', 'tomorrow', 'the day after tomorrow'], some: 'a little while',
      welcome: 'Hello! I will now read your trip reminders aloud.'
    }
  };

  /* {say, show} for one feed item (or a push with no feed row: ev + empty vars) */
  function line(ev, v, l, text) {
    var T = P[l] || P.ne, tpl = T[ev];
    if (!tpl && /^jn_ann_/.test(ev) && text) tpl = T.ann;
    if (!tpl) return null;
    v = v || {};
    var day = T.day[Math.max(0, Math.min(2, +v.d || 0))];
    var durMin = v.min != null ? v.min : null;
    /* a function replacement: a '$' in a stop name or crew text is never read as a pattern */
    function rep(s, k, val) { return s.replace(k, function () { return String(val); }); }
    function fill(shown) {
      var s = rep(tpl, '{DAY}', v.t ? day : '');
      s = rep(s, '{T}', v.t ? (shown ? V.timeShown(v.t, l) : V.time(v.t, l)) : '');
      s = rep(s, '{STOP}', v.stop || T.stop);
      s = rep(s, '{DUR}', durMin != null ? V.dur(durMin, l) : T.some);
      s = rep(s, '{LATE}', V.dur(v.late || 30, l));
      s = rep(s, '{TEXT}', V.plain(text || v.text || ''));
      if (v.basis === 'timetable' && ev === 'jn_board_1h') s += T.tt;
      /* a push with no feed row has no stop name: "तपाईंको स्टप तपाईंको स्टप" -> once */
      if (!v.stop) s = s.split(T.stop + ' ' + T.stop).join(T.stop);
      return s.replace(/\s+/g, ' ').replace(/\s([।.,!])/g, '$1').trim();
    }
    return { say: fill(false), show: fill(true) };
  }
  if (PREVIEW) { window.SHGVoiceLines = { P: P, line: line }; return; }

  /* ---------- said list (dedupe, last 50) ---------- */
  function said() { try { var a = JSON.parse(lsGet(LS_SAID) || '[]'); return a && a.length != null ? a : []; } catch (e) { return []; } }
  function markSaid(id) { var a = said(); if (a.indexOf(id) === -1) { a.push(id); lsSet(LS_SAID, JSON.stringify(a.slice(-50))); } }

  var NOVOICE = {
    ne: 'यो फोनमा नेपाली/हिन्दी आवाज छैन — सम्झना यहाँ लेखेर देखाइन्छ र सानो घण्टी बज्छ।',
    hi: 'इस फ़ोन में हिन्दी आवाज़ नहीं है — याद यहाँ लिखकर दिखाई जाती है और छोटी घंटी बजती है।',
    en: 'This phone has no Nepali/Hindi voice - the reminder is shown here with a soft chime.'
  };
  var TITLE = '🔊 बोल्ने सहायक';

  /* speak one line; when the browser will not speak, show it */
  function deliver(ln, o) {
    if (!ln) return 'none';
    o = o || {};
    var l = lang(), r = V.say(ln.say, { lang: l, urgent: !!o.urgent, force: !!o.force });
    if (r === 'gesture') {
      V.card({ title: TITLE, text: ln.show, urgent: o.urgent, sub: o.sub, onListen: function () { V.closeCard(); V.say(ln.say, { lang: l, urgent: true, force: true }); } });
    } else if (r === 'novoice') {
      V.card({ title: TITLE, text: ln.show, urgent: o.urgent, sub: NOVOICE[l] });
    }
    return r;
  }

  /* ---------- the feed ---------- */
  var lastItems = [], pollT = 0, busy = false, lastAt = 0;
  function url() { return '/api/reminders.php' + (TRACK ? '?pnr=' + encodeURIComponent(PNR) + '&k=' + encodeURIComponent(KEY) : ''); }
  function refresh(force) {
    if (!isOn() || busy || document.hidden) return Promise.resolve(lastItems);
    if (!force && Date.now() - lastAt < 20000) return Promise.resolve(lastItems);
    busy = true; lastAt = Date.now();
    return fetch(url(), { credentials: 'same-origin', cache: 'no-store' })
      .then(function (r) { return r.ok ? r.json() : null; })
      .then(function (j) {
        busy = false;
        var d = j && j.data;
        if (!d || !d.on) return lastItems;
        lastItems = d.items || [];
        handle(lastItems);
        clearTimeout(pollT);
        if (d.poll > 0) pollT = setTimeout(function () { refresh(true); }, Math.max(60, d.poll) * 1000);
        return lastItems;
      }, function () { busy = false; return lastItems; });
  }
  function handle(items) {
    var seen = said(), fresh = [], l = lang();
    for (var i = items.length - 1; i >= 0; i--) {         // oldest first
      var it = items[i];
      if (!it || seen.indexOf(it.id) !== -1) continue;
      if (it.age > (it.urgent ? 15 : 30)) { markSaid(it.id); continue; }   // old news: never read out late
      fresh.push(it);
    }
    fresh = fresh.slice(-2);                                 // a backlog never becomes a speech
    for (var k = 0; k < fresh.length; k++) {
      var f = fresh[k];
      /* the track page's own siren is already shouting "board now" */
      if (f.ev === 'jn_board_1h' && document.querySelector('.sx-siren-stop')) { markSaid(f.id); continue; }
      var r = deliver(line(f.ev, f.v, l, f.v && f.v.text), { urgent: f.urgent, sub: f.pnr4 ? 'टिकट …' + f.pnr4 : '' });
      if (r !== 'hidden') markSaid(f.id);
    }
  }

  /* ---------- pushes while the app is open + taps ---------- */
  var pushSaid = {};
  function onPush(d) {
    if (!isOn() || d.ring || d.silent) return;              // staff rings belong to admin-voice.js; a silent push stays silent
    var ev = String(d.event || '');
    /* only the reminders in the phrase table are ever said - never a promo, a staff note or a push title */
    if (!line(ev, {}, lang()) && !/^jn_ann_/.test(ev)) return;
    setTimeout(function () {
      refresh(true).then(function (items) {
        for (var i = 0; i < items.length; i++) { if (items[i].ev === ev) return; }   // the feed spoke it
        var key = ev + '|' + (d.tag || '');
        if (pushSaid[key] && Date.now() - pushSaid[key] < 600000) return;
        pushSaid[key] = Date.now();
        var ln = line(ev, {}, lang());
        if (!ln) return;                                     // no phrase (e.g. a crew notice not in the feed): say nothing
        deliver(ln, { urgent: !!d.alarm || ev === 'bus_near_5' || ev === 'pickup_call' || ev === 'jn_drop_near' });
      });
    }, 1500);
  }
  /* a reminder the person tapped: offer to read it (a tap on the card = permission to speak) */
  function offerTapped(d) {
    var ev = String(d.ev || ''), item = null;
    for (var i = 0; i < lastItems.length; i++) { if (lastItems[i].ev === ev) { item = lastItems[i]; break; } }
    /* only an event with a phrase is offered - never a push title (promo, staff note, amounts) */
    var ln = item ? line(ev, item.v, lang(), item.v && item.v.text) : line(ev, {}, lang());
    if (!ln) return;
    if (item) markSaid(item.id);
    var l = lang();
    V.card({ title: TITLE, text: ln.show, sub: V.hasVoice(l) ? '' : NOVOICE[l], onListen: V.hasVoice(l) ? function () { V.closeCard(); V.say(ln.say, { lang: l, urgent: true, force: true }); } : null });
  }
  if ('serviceWorker' in navigator) {
    try {
      navigator.serviceWorker.addEventListener('message', function (e) {
        var d = (e && e.data) || {};
        if (d.type === 'shg-push') onPush(d);
        else if (d.type === 'shg-open' && d.ev && isOn()) refresh(true).then(function () { offerTapped(d); });
      });
    } catch (e) {}
  }
  function tapCache() {
    if (!window.caches || !isOn()) return;
    try {
      caches.open('shg-voice-tap-v1').then(function (cc) {
        return cc.match('/__voice_tap').then(function (r) {
          if (!r) return null;
          cc['delete']('/__voice_tap');
          return r.json();
        });
      }).then(function (d) {
        if (d && d.ev && Date.now() - (+d.at || 0) < 600000) refresh(true).then(function () { offerTapped(d); });
      })['catch'](function () {});
    } catch (e) {}
  }

  /* ---------- opt-in card + the on/off row ---------- */
  function quietText(l) {
    var a = V.timeShown(V.cfg.qf || '21:30', l), b = V.timeShown(V.cfg.qt || '07:00', l);
    return l === 'en' ? 'Quiet ' + a + ' - ' + b + ' (urgent still speaks).' : (l === 'hi' ? a + ' से ' + b + ' तक चुप (ज़रूरी को छोड़कर)।' : a + 'देखि ' + b + 'सम्म चुप (जरुरी बाहेक)।');
  }
  function turnOn() {
    lsSet(LS_ON, '1'); V.closeCard(); drawRow();
    var l = lang();
    deliver({ say: P[l].welcome, show: P[l].welcome }, { force: true });
    refresh(true);
  }
  function turnOff() { lsSet(LS_ON, '0'); V.stop(); V.closeCard(); drawRow(); }
  /* tk2 (17 Dec 2026): on My Bookings / a ticket the question waits until this phone has a ticket to remind about and
     the person has touched or scrolled the page - it used to slide over the ticket a second after it opened. */
  var touched = false, asking = false;
  function ready() {
    if (!touched) {
      if (!asking) {
        asking = true;
        var ev = ['pointerdown', 'scroll', 'keydown'], go = function () { touched = true; ev.forEach(function (n) { window.removeEventListener(n, go, true); }); setTimeout(offer, 1200); };
        ev.forEach(function (n) { window.addEventListener(n, go, true); });
      }
      return false;
    }
    var a; try { a = JSON.parse(localStorage.getItem('shg:bookings') || '[]'); } catch (e) { a = []; }
    if (!(a && a.length)) return false;
    /* not over an open sheet (cancel, sign in, contact): asked again when it is closed */
    if (/(^|\s)ov-(menu|modal|ai|ct|pwa)(\s|$)/.test(document.body.className)) { clearTimeout(asking); asking = setTimeout(offer, 2500); return false; }
    return true;
  }
  function offer() {
    var v = lsGet(LS_ON);
    if (v === '1' || v === '0' || ssGet('shg:vr:later') === '1') return;
    if (!TRACK && !/^#\/(my|ticket\/)/.test(location.hash || '')) return;
    if (!TRACK && !ready()) return;
    var l = lang();
    var sub = (l === 'en' ? 'Speaks only while the app or this page is open. When it is closed you get the notification - tap it to listen. '
      : l === 'hi' ? 'ऐप या यह पेज खुला होने पर ही बोलता है। बंद होने पर सूचना आती है — दबाकर सुन सकते हैं। '
      : 'एप वा यो पेज खुला भएको बेला मात्र बोल्छ। बन्द हुँदा सूचना आउँछ — थिचेपछि सुन्न सकिन्छ। ') + quietText(l) + (V.hasVoice(l) ? '' : ' ' + NOVOICE[l]);
    var el = V.card({
      title: TITLE,
      text: l === 'en' ? 'Reads your trip reminders aloud - tomorrow\'s bus, boarding time, bus near.'
        : l === 'hi' ? 'आपकी यात्रा की याद बोलकर सुनाता है — कल की बस, चढ़ने का समय, बस पास आई।'
        : 'तपाईंको यात्राको सम्झना बोलेर सुनाउँछ — भोलिको बस, चढ्ने समय, बस नजिक आएको।',
      sub: sub,
      buttons: [[l === 'en' ? 'Yes, read aloud' : l === 'hi' ? 'हाँ, सुनाइए' : 'हो, सुनाउनुहोस् · Yes', turnOn, true],
                [l === 'en' ? 'No thanks' : l === 'hi' ? 'नहीं' : 'पर्दैन · No', turnOff]]
    });
    if (el) { var x = el.querySelector('.vr-x'); if (x) x.addEventListener('click', function () { ssSet('shg:vr:later', '1'); }); }
  }
  /* a small row under My Bookings / at the end of the track page, so the choice can be changed later */
  var row = null;
  function drawRow() {
    var anchor = TRACK ? document.querySelector('p.meta') : document.getElementById('myBody');
    if (!anchor || !anchor.parentNode) return;
    if (!row) {
      row = document.createElement('p');
      row.style.cssText = 'display:flex;align-items:center;gap:8px;flex-wrap:wrap;margin:12px 0;font-size:14px';
      anchor.parentNode.insertBefore(row, anchor.nextSibling);
    }
    while (row.firstChild) row.removeChild(row.firstChild);
    var on = isOn(), t = document.createElement('span'), b = document.createElement('button');
    t.textContent = TITLE + (on ? ': खुला · On' : ': बन्द · Off');
    b.type = 'button'; b.className = 'btn';
    b.style.cssText = 'min-height:44px;padding:0 14px;border-radius:12px';
    b.textContent = on ? 'बन्द गर्नुहोस् · Turn off' : 'खोल्नुहोस् · Turn on';
    b.addEventListener('click', function () { V.prime(); if (isOn()) turnOff(); else turnOn(); });
    row.appendChild(t); row.appendChild(b);
  }

  function onRoute() {
    if (!TRACK && !/^#\/my/.test(location.hash || '') && row && row.parentNode) { row.parentNode.removeChild(row); row = null; }
    if (TRACK || /^#\/my/.test(location.hash || '')) drawRow();
    setTimeout(offer, 1200);                               // voices load a moment after the page
  }
  window.addEventListener('hashchange', onRoute);
  document.addEventListener('visibilitychange', function () { if (!document.hidden) refresh(false); });
  function boot() { onRoute(); tapCache(); refresh(true); }
  if (document.readyState === 'loading') document.addEventListener('DOMContentLoaded', boot); else boot();
})();
