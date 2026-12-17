/* 25 Nov 2026 (cp1, customer portal): the customer home - offices + fares, verified agents, the PNR box
 * of the live bus, the 4-tab bar, the booking GPS (BookGeo) and PayWatch (an online ticket confirms on
 * screen by itself the moment the office / the payment mail reader confirms it). Every part fails quietly.
 * sp3 (5 Dec 2026): moved out of app.template.html (54 KB inline, re-sent with every no-store HTML) into
 * this cached, content-hashed file. Loaded as the FIRST deferred script, before 01-boot.js: it wraps
 * window.fetch (X-SHG-Geo on the booking POST), so it must be in place before any app code keeps a
 * reference to fetch. */
(function () {
  'use strict';
  var D = document, H = D.documentElement;
  var CP = H.classList.contains('cp1');
  function lang() { var l = (H.getAttribute('lang') || 'ne').slice(0, 2); return l === 'en' || l === 'hi' ? l : 'ne'; }
  var T = {
    ne: { offEb: 'कार्यालय · Offices', offH: 'हाम्रो कार्यालय, सम्पर्क र भाडा', offSub: 'भारत र नेपालका कार्यालय - एक ट्यापमा कल वा नक्सा।', offAll: 'सबै कार्यालय र पार्किङ नक्सा →',
          agEb: 'आधिकारिक एजेन्ट · Verified agents', agH: 'कम्पनीबाट प्रमाणित एजेन्ट', agSub: 'यी व्यक्तिबाट मात्र टिकट लिनुहोस्। शंका लागे कार्यालयमा फोन गर्नुहोस्।', agLoad: 'लोड हुँदैछ…', agMore: 'सबै एजेन्ट देखाउनुहोस्', agNone: 'एजेन्ट लिस्ट छिट्टै। अहिले कार्यालयमा फोन गर्नुहोस्।',
          trkGo: 'बस हेर्नुहोस्', trkNote: 'टिकटको PNR र बुक गर्दाको मोबाइल हाल्नुहोस् - टिकट डाउनलोड, बस कहाँ छ र परिवारलाई लोकेसन।',
          /* 25 Nov 2026 (wx1-c2) */
          agVid: "एजेन्टको ID कार्डको QR स्क्यान गर्नुहोस् वा नम्बर जाँच्नुहोस् · Check an agent's ID card", partner: 'साझेदार · Partner', other: 'अन्य ठाउँ',
          stEb: 'बस स्टाफ · Bus crew', stH: 'चालक, सह-चालक र स्टाफ', stMore: 'सबै हेर्नुहोस् · Show all', waEasy: 'WhatsApp बाट सजिलो बुकिङ · Easy WhatsApp booking',
          gdEb: 'यात्रा गाइड · Travel guide', gdH: 'सीमा पार र आगेको यात्रा', gdDocs: 'सीमा पार गर्दा चाहिने कागजात · Border documents', gdOnw: 'नेपालगञ्जपछि · After Nepalgunj',
          lgEb: 'सामान र बसका सुविधा · Luggage & facilities', lgH: 'कति सामान लैजान मिल्छ?', lgRule: 'प्रति यात्री निःशुल्क: १ झोला {F} किलोसम्म + १ ह्यान्ड झोला {C} किलोसम्म। पैसा, गहना र कागजात आफूसँगै राख्नुहोस्।',
          trkDl: 'टिकट डाउनलोड · Download ticket', trkBus: 'बस कहाँ छ · Track bus', trkShare: 'परिवारलाई लोकेसन पठाउनुहोस् · Share live location', trkBusy: 'खोज्दै…', trkOk: 'टिकट भेटियो',
          trkNotFound: 'यो PNR भेटिएन। टिकटमा छापिएको नम्बर जाँच्नुहोस्।', trkPhoneBad: 'PNR र बुक गर्दाको मोबाइल नम्बर मिलेन।', trkPhoneShort: 'पूरा १० अंकको मोबाइल नम्बर लेख्नुहोस्।',
          trkMany: 'धेरै पटक प्रयास भयो - केही बेरपछि फेरि गर्नुहोस् वा कार्यालयमा फोन गर्नुहोस्।', trkErr: 'अहिले जाँच गर्न सकिएन - इन्टरनेट जाँचेर फेरि प्रयास गर्नुहोस्।',
          trkPending: 'टिकट अझै पुष्टि भएको छैन - पुष्टि भएपछि डाउनलोड र ट्र्याक खुल्छ।', trkCancel: 'यो टिकट रद्द भइसकेको छ।', trkRejected: 'यो टिकट मान्य छैन - कार्यालयमा फोन गर्नुहोस्।', trkExpired: 'यो टिकटको म्याद सकियो - मान्य छैन, कार्यालयमा फोन गर्नुहोस्।', trkDone: 'यो यात्रा पूरा भइसकेको छ। टिकट मेरो टिकटमा हेर्नुहोस्।', trkMy: 'मेरो टिकट · My Tickets', shareTx: 'मेरो S Hari Global बस लाइभ यहाँ हेर्नुहोस्:',
          call: 'कल', map: 'नक्सा', wa: 'WhatsApp', head: 'मुख्य कार्यालय', soon: 'छिट्टै', ok: 'प्रमाणित',
          fGo: 'गुजरात → नेपाल', fBack: 'नेपाल → गुजरात', fPriv: 'प्राइभेट केबिन', office: 'अफिस',
          geoAsk: 'टिकट काटेको स्थान र नजिकको बोर्डिङ पोइन्ट देखाउन लोकेशन अनुमति दिनुहोस्।',
          payWait: 'भुक्तानी जाँच हुँदैछ…', payWaitSub: 'पैसा आएपछि टिकट आफैँ CONFIRMED हुन्छ।', payOk: 'भुक्तानी पुष्टि भयो!', payOkSub: 'टिकट CONFIRMED - टिकट हेर्नुहोस्।', open: 'टिकट हेर्नुहोस्' },
    hi: { offEb: 'ऑफ़िस · Offices', offH: 'हमारे ऑफ़िस, संपर्क और किराया', offSub: 'भारत और नेपाल के ऑफ़िस - एक टैप में कॉल या नक्शा।', offAll: 'सभी ऑफ़िस और पार्किंग नक्शा →',
          agEb: 'आधिकारिक एजेंट · Verified agents', agH: 'कंपनी से प्रमाणित एजेंट', agSub: 'टिकट सिर्फ़ इन्हीं से लें। शक हो तो ऑफ़िस को फ़ोन करें।', agLoad: 'लोड हो रहा है…', agMore: 'सभी एजेंट दिखाएँ', agNone: 'एजेंट सूची जल्द। अभी ऑफ़िस को फ़ोन करें।',
          trkGo: 'बस देखें', trkNote: 'टिकट का PNR और बुकिंग वाला मोबाइल डालें - टिकट डाउनलोड, बस कहाँ है और परिवार को लोकेशन।',
          agVid: 'एजेंट के ID कार्ड का QR स्कैन करें या नंबर जाँचें · Check an agent\'s ID card', partner: 'पार्टनर · Partner', other: 'अन्य जगह',
          stEb: 'बस स्टाफ · Bus crew', stH: 'ड्राइवर, सह-ड्राइवर और स्टाफ', stMore: 'सभी देखें · Show all', waEasy: 'WhatsApp से आसान बुकिंग · Easy WhatsApp booking',
          gdEb: 'यात्रा गाइड · Travel guide', gdH: 'बॉर्डर पार और आगे की यात्रा', gdDocs: 'बॉर्डर पार करने के कागज़ · Border documents', gdOnw: 'नेपालगंज के बाद · After Nepalgunj',
          lgEb: 'सामान और बस की सुविधाएँ · Luggage & facilities', lgH: 'कितना सामान ले जा सकते हैं?', lgRule: 'हर यात्री के लिए मुफ़्त: 1 बैग {F} किलो तक + 1 हैंड बैग {C} किलो तक। पैसे, गहने और कागज़ अपने पास रखें।',
          trkDl: 'टिकट डाउनलोड · Download ticket', trkBus: 'बस कहाँ है · Track bus', trkShare: 'परिवार को लोकेशन भेजें · Share live location', trkBusy: 'खोज रहे हैं…', trkOk: 'टिकट मिल गया',
          trkNotFound: 'यह PNR नहीं मिला। टिकट पर छपा नंबर जाँचें।', trkPhoneBad: 'PNR और बुकिंग वाला मोबाइल नंबर मेल नहीं खाता।', trkPhoneShort: 'पूरा 10 अंकों का मोबाइल नंबर लिखें।',
          trkMany: 'बहुत बार कोशिश हुई - थोड़ी देर बाद फिर करें या ऑफ़िस को फ़ोन करें।', trkErr: 'अभी जाँच नहीं हो पाई - इंटरनेट देखकर फिर कोशिश करें।',
          trkPending: 'टिकट अभी पक्का नहीं हुआ - पक्का होने पर डाउनलोड और ट्रैक खुलेगा।', trkCancel: 'यह टिकट रद्द हो चुका है।', trkRejected: 'यह टिकट मान्य नहीं है - ऑफिस को फोन करें।', trkExpired: 'इस टिकट की अवधि खत्म हो गई - मान्य नहीं है, ऑफिस को फोन करें।', trkDone: 'यह यात्रा पूरी हो चुकी है। टिकट मेरी टिकट में देखें।', trkMy: 'मेरी टिकट · My Tickets', shareTx: 'मेरी S Hari Global बस यहाँ लाइव देखें:',
          call: 'कॉल', map: 'नक्शा', wa: 'WhatsApp', head: 'मुख्य ऑफ़िस', soon: 'जल्द', ok: 'प्रमाणित',
          fGo: 'गुजरात → नेपाल', fBack: 'नेपाल → गुजरात', fPriv: 'प्राइवेट केबिन', office: 'ऑफ़िस',
          geoAsk: 'टिकट बुक करने की जगह और पास का बोर्डिंग पॉइंट दिखाने के लिए लोकेशन की अनुमति दें।',
          payWait: 'भुगतान जाँच हो रहा है…', payWaitSub: 'पैसा आते ही टिकट अपने-आप CONFIRMED होगा।', payOk: 'भुगतान पक्का हुआ!', payOkSub: 'टिकट CONFIRMED - टिकट देखें।', open: 'टिकट देखें' },
    en: { offEb: 'Offices', offH: 'Our offices, contacts and fares', offSub: 'Offices in India and Nepal - call or open the map in one tap.', offAll: 'All offices and parking maps →',
          agEb: 'Verified agents', agH: 'Agents verified by the company', agSub: 'Buy tickets only from these people. In doubt, call the office.', agLoad: 'Loading…', agMore: 'Show all agents', agNone: 'Agent list coming soon. Call the office for now.',
          trkGo: 'Show my bus', trkNote: 'Type the ticket PNR and the booking mobile - download the ticket, see the bus, share the live location.',
          agVid: "Scan the QR on an agent's ID card or check the number", partner: 'Partner', other: 'Other places',
          stEb: 'Bus crew', stH: 'Drivers, co-drivers and staff', stMore: 'Show all', waEasy: 'Easy WhatsApp booking',
          gdEb: 'Travel guide', gdH: 'Crossing the border and travelling on', gdDocs: 'Documents for the border', gdOnw: 'After Nepalgunj',
          lgEb: 'Luggage & facilities', lgH: 'How much luggage can I bring?', lgRule: 'Free per passenger: 1 bag up to {F} kg + 1 cabin bag up to {C} kg. Keep money, jewellery and documents with you.',
          trkDl: 'Download ticket', trkBus: 'Track bus', trkShare: 'Share live location', trkBusy: 'Checking…', trkOk: 'Ticket found',
          trkNotFound: 'This PNR was not found. Check the number printed on the ticket.', trkPhoneBad: 'The PNR and the booking mobile do not match.', trkPhoneShort: 'Type the full 10-digit mobile number.',
          trkMany: 'Too many tries - try again in a while or call the office.', trkErr: 'Could not check right now - check the internet and try again.',
          trkPending: 'The ticket is not confirmed yet - download and tracking open once it is.', trkCancel: 'This ticket has been cancelled.', trkRejected: 'This ticket is not valid - please call the office.', trkExpired: 'This ticket has expired and is not valid - please call the office.', trkDone: 'This trip is already completed. See the ticket in My Tickets.', trkMy: 'My Tickets', shareTx: 'Follow my S Hari Global bus live here:',
          call: 'Call', map: 'Map', wa: 'WhatsApp', head: 'Head office', soon: 'Soon', ok: 'Verified',
          fGo: 'Gujarat → Nepal', fBack: 'Nepal → Gujarat', fPriv: 'Private cabin', office: 'Office',
          geoAsk: 'Allow location to record where the ticket was booked and show the nearest boarding point.',
          payWait: 'Checking your payment…', payWaitSub: 'The ticket confirms by itself when the money arrives.', payOk: 'Payment confirmed!', payOkSub: 'Ticket CONFIRMED - open your ticket.', open: 'Open ticket' }
  };
  function t(k) { var x = T[lang()] || T.ne; return x[k] || T.en[k] || ''; }
  function esc(s) { return String(s == null ? '' : s).replace(/[&<>"']/g, function (c) { return { '&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;', "'": '&#39;' }[c]; }); }
  function inr(n) { n = Number(n) || 0; try { return '₹' + n.toLocaleString('en-IN', { maximumFractionDigits: 0 }); } catch (e) { return '₹' + Math.round(n); } }
  function words() { var n = D.querySelectorAll('[data-cp]'); for (var i = 0; i < n.length; i++) { var v = t(n[i].getAttribute('data-cp')); if (v) n[i].textContent = v; } }

  /* ---- 2. offices + fares ---- */
  function fares(F) {
    var box = D.getElementById('cpFares'); if (!box || !F || !F.fares) return;
    var r = F.fares.range || {}, p = F.fares['private'] || {}, out = [];
    function span(x) { if (!x) return ''; return x.min === x.max ? inr(x.min) : inr(x.min) + '–\u200B' + inr(x.max); }
    if (r.go) out.push('<div class="cp-fare"><b>' + esc(span(r.go)) + '</b><small>' + esc(t('fGo')) + '</small></div>');
    if (r.back) out.push('<div class="cp-fare"><b>' + esc(span(r.back)) + '</b><small>' + esc(t('fBack')) + '</small></div>');
    var lo = Number(p.single) || 0, hi = Number(p['double']) || 0;
    if (lo || hi) out.push('<div class="cp-fare"><b>' + esc(lo && hi && lo !== hi ? inr(Math.min(lo, hi)) + '–\u200B' + inr(Math.max(lo, hi)) : inr(lo || hi)) + '</b><small>' + esc(t('fPriv')) + '</small></div>');
    box.innerHTML = out.join('');
    box.hidden = !out.length;
  }
  /* 25 Nov 2026 (wx1-c1): every office card the same - name + town, the in-charge (कार्यालय प्रमुख)
     with a round photo, then Call · WhatsApp · Map in that order. Data: SiteFacts (Admin -> Counters);
     switches home_office_incharge_on / home_pickup_maps_on live on the server side of the facts. */
  var OW = {
    ne: { inc: 'कार्यालय प्रमुख · In-charge', pickH: 'मुख्य चढ्ने ठाउँ · Main pickup points', mapB: 'नक्सा · Map', noNum: '☎️ नम्बर छिट्टै - मुख्य कार्यालयलाई सोध्नुहोस्।' },
    hi: { inc: 'कार्यालय प्रमुख · In-charge', pickH: 'मुख्य बोर्डिंग स्थान · Main pickup points', mapB: 'नक्शा · Map', noNum: '☎️ नंबर जल्द - मुख्य ऑफ़िस से पूछें।' },
    en: { inc: 'Office in-charge', pickH: 'Main pickup points', mapB: 'Map', noNum: '☎️ Number coming soon - ask the head office.' }
  };
  function ow(k) { var x = OW[lang()] || OW.ne; return x[k] || OW.ne[k] || ''; }
  /* app1 (1 Dec 2026, A4): "बाटो देखाउ · Directions" beside the map pin - Google Maps driving directions
     to the SAVED pin (lat / lng, else the pin inside the map link); Google takes the origin from the
     phone. Only a real pin, never a text search. Switch place_directions_on (default OFF). */
  var DIRW = { ne: 'बाटो देखाउ · Directions', hi: 'रास्ता दिखाएँ · Directions', en: 'Directions' };
  function dirUrl(lat, lng, mapUrl) {
    var v = ((window.SHG_BOOT && SHG_BOOT.settings) || {}).place_directions_on;
    if (!(v === true || v === 1 || v === '1')) return '';
    var a = parseFloat(lat), b = parseFloat(lng);
    if (!(isFinite(a) && isFinite(b)) || (lat == null || lng == null)) {
      var u = ''; try { u = decodeURIComponent(String(mapUrl || '')); } catch (e) { u = String(mapUrl || ''); }
      var m = /(?:[?&](?:q|query|ll|destination|daddr)=|@)(-?\d{1,3}(?:\.\d+)?),\s*(-?\d{1,3}(?:\.\d+)?)(?![\d.])/.exec(u) || /!3d(-?\d{1,3}(?:\.\d+)?)!4d(-?\d{1,3}(?:\.\d+)?)/.exec(u);
      if (!m || !/^https:\/\//i.test(u)) return '';
      a = parseFloat(m[1]); b = parseFloat(m[2]);
    }
    if (!isFinite(a) || !isFinite(b) || !a || !b || Math.abs(a) > 90 || Math.abs(b) > 180) return '';
    return 'https://www.google.com/maps/dir/?api=1&destination=' + a.toFixed(6) + ',' + b.toFixed(6) + '&travelmode=driving';
  }
  function dirBtn(url, nm) { return url ? '<a class="cp-btn l cp-dir" href="' + esc(url) + '" target="_blank" rel="noopener" aria-label="' + esc((DIRW[lang()] || DIRW.ne) + ' - ' + nm) + '">🧭 ' + esc(DIRW[lang()] || DIRW.ne) + '</a>' : ''; }
  /* ---- crew1 (owner 30 Nov 2026): "Our buses" - bus staff phones, the first block of the home ---- */
  var BW = {
    ne: { h: 'हाम्रा बसहरू · Our buses - call the bus staff', call: 'कल', next: 'कार्यालय नम्बर तल · Office numbers below ↓', sat: '🛰️ स्याटेलाइट तस्बिर · Satellite view', greet: 'नमस्ते {B} बस स्टाफ, बस यात्राबारे सोध्न चाहन्छु।' },
    hi: { h: 'हमारी बसें · Our buses - call the bus staff', call: 'कॉल', next: 'ऑफ़िस नंबर नीचे · Office numbers below ↓', sat: '🛰️ सैटेलाइट तस्वीर · Satellite view', greet: 'नमस्ते {B} बस स्टाफ़, बस यात्रा के बारे में पूछना है।' },
    en: { h: 'Our buses - call the bus staff', call: 'Call', next: 'Office numbers below ↓', sat: '🛰️ Satellite view', greet: 'Namaste {B} bus staff, I have a question about my bus trip.' }
  };
  function bw(k) { var x = BW[lang()] || BW.ne; return x[k] || BW.ne[k] || ''; }
  function buses(F) {
    var sec = D.getElementById('cpBuses'), ul = D.getElementById('cpBusList'); if (!sec || !ul) return;
    var list = F && Array.isArray(F.buses) ? F.buses.filter(function (b) { return b && b.name && /^[1-9]\d{9,14}$/.test(String(b.tel || '')); }) : [];
    if (!list.length || !sOn('home_bus_lines_on')) { sec.hidden = true; return; }
    var h = D.getElementById('cpBusTitle'); if (h) h.textContent = bw('h');
    var nx = D.getElementById('cpBusNext');
    if (nx) {
      nx.textContent = bw('next');
      if (!nx._w) { nx._w = 1; nx.addEventListener('click', function () { var o = D.getElementById('cpOffices'); if (o && o.scrollIntoView) o.scrollIntoView({ behavior: 'smooth', block: 'start' }); }); }
    }
    ul.innerHTML = list.map(function (b) {
      var tel = String(b.tel).replace(/\D/g, ''), wa = String(b.wa || '').replace(/\D/g, '');
      if (!/^[1-9]\d{9,14}$/.test(wa)) wa = tel;
      var greet = bw('greet').replace('{B}', String(b.name));
      /* the registration and the number on their own lines - a 360 px card is ~130 px wide */
      var code = /^[A-Z0-9-]{2,12}$/.test(String(b.code || '')) ? String(b.code) : '';
      return '<li>' + (code ? '<span class="cp-bcode">' + esc(code) + '</span>' : '') + '<b>🚌 ' + esc(b.name) + '</b>' + (b.number ? '<small>' + esc(b.number) + '</small>' : '') + (b.phone ? '<small>' + esc(b.phone) + '</small>' : '')
        + '<span class="acts"><a class="cp-btn" href="tel:+' + esc(tel) + '" aria-label="' + esc(bw('call') + ' ' + b.name) + '">📞 ' + esc(bw('call')) + '</a>'
        + '<a class="cp-btn g" href="https://wa.me/' + esc(wa) + '?text=' + esc(encodeURIComponent(greet)) + '" target="_blank" rel="noopener" aria-label="WhatsApp ' + esc(b.name) + '">💬<span class="wl"> WhatsApp</span></a></span></li>';
    }).join('');
    sec.hidden = false;
  }
  function samePhoto(u) { u = String(u || ''); return /^\/uploads\/[A-Za-z0-9\/_.-]+\.(webp|jpe?g|png)$/.test(u) && u.indexOf('..') < 0 ? u : ''; }
  function offices(F) {
    var ul = D.getElementById('cpOffList'); if (!ul || !F || !Array.isArray(F.offices)) return;
    var L = lang(), rows = F.offices.slice().sort(function (a, b) { return (a.kind === 'head' ? 0 : 1) - (b.kind === 'head' ? 0 : 1); });
    /* wx1: an office with no number yet (e.g. EMB) gets the head office's Call + WhatsApp (F.head, else the MSA / head row) */
    var hqRow = rows.filter(function (o) { return o && (o.kind === 'head' || String(o.code || '').toUpperCase() === 'MSA'); })[0] || {}, HQ = F.head || {};
    var hqTel = String(HQ.tel || hqRow.tel || '').replace(/\D/g, ''), hqWa = String(HQ.wa || hqRow.wa || '').replace(/\D/g, '');
    ul.innerHTML = rows.map(function (o) {
      var nm = (L === 'ne' && o.nameNe) ? o.nameNe : (L === 'hi' && o.nameHi) ? o.nameHi : (o.city || o.name || '');
      var flag = o.country === 'NP' ? '🇳🇵' : '🇮🇳';
      var addr = (L !== 'en' && o.addressNe) ? o.addressNe : (o.address || '');
      var tel = String(o.tel || '').replace(/\D/g, ''), wa = String(o.wa || '').replace(/\D/g, '');
      var viaHq = !tel && !wa && o !== hqRow, hqTag = viaHq ? ' · ' + t('head') : '';
      if (viaHq) { tel = hqTel; wa = hqWa; }
      var badge = o.kind === 'head' ? '<small>' + esc(t('head')) + '</small>' : (o.status === 'coming_soon' ? '<small>' + esc(t('soon')) + '</small>' : '');
      var town = o.city && o.city !== nm ? o.city : '';
      var inName = String(o.inchargeName || ''), inRow = '';
      if (inName) {
        var ph = samePhoto(o.inchargePhoto), inTel = String(o.inchargeTel || '').replace(/\D/g, '');
        inRow = '<div class="cp-in"><span class="av" aria-hidden="true">' + (ph ? '<img src="' + esc(ph) + '" alt="" loading="lazy" width="44" height="44">' : esc(inName.trim().charAt(0).toUpperCase() || 'S')) + '</span>'
          + '<span class="tx"><b>' + esc(inName) + '</b><small>' + esc(ow('inc'))
          + (o.inchargePhone && inTel ? ' · <a href="tel:+' + esc(inTel) + '">' + esc(o.inchargePhone) + '</a>' : '') + '</small></span></div>';
      }
      var greet = 'नमस्ते ' + (o.nameNe || o.city || o.name || '') + ' कार्यालय, बस टिकटबारे सोध्न चाहन्छु।';
      /* wx1 (owner): the company is the title (o.brand: S Hari Global Pvt Ltd / Nepal Shree Hari Global Pvt Ltd),
         the town / branch the line under it - 'मेहसाणा · मुख्य कार्यालय'. No o.brand (switch office_brand_title_on OFF) = the old title. */
      var brand = String(o.brand || '');
      var lbl = o.kind === 'head' ? t('head') : (o.status === 'coming_soon' ? t('soon') : '');
      var head = brand
        ? '<h3><i aria-hidden="true">' + flag + '</i>' + esc(brand) + '</h3><p class="cp-town"><b>' + esc(nm) + '</b>' + (lbl ? ' · ' + esc(lbl) : '') + (town ? ' · ' + esc(town) : '') + '</p>'
        : '<h3><i aria-hidden="true">' + flag + '</i>' + esc(nm) + badge + '</h3>' + (town ? '<p>' + esc(town) + '</p>' : '');
      /* wx5 (owner: a photo for each office): the building / signboard on top, only a same-origin
         /uploads/ path (switch home_office_photo_on lives on the server side); none = the card as before */
      var oph = samePhoto(o.officePhoto), osat = o.officePhotoKind === 'satellite';
      /* crew1 (30 Nov): no uploaded photo = the town place photo or a saved satellite view - a satellite one says so */
      var ophHtml = oph ? (osat ? '<div class="cp-ophw">' : '') + '<img class="cp-oph" src="' + esc(oph) + '" alt="' + esc(nm) + (osat ? ' - ' + esc(bw('sat')) : '') + '" loading="lazy" decoding="async" width="640" height="360">'
        + (osat ? '<span class="cp-sat">' + esc(bw('sat')) + '</span></div>' : '') : '';
      return '<li class="cp-off">' + ophHtml + head
        + inRow
        + (addr ? '<p>' + esc(addr) + '</p>' : '')
        + (o.phone ? '<p><b>' + esc(o.phone) + '</b>' + (!inName && o.contact ? ' · ' + esc(o.contact) : '') + '</p>' : (o.status !== 'coming_soon' ? '<p>' + esc(ow('noNum')) + '</p>' : ''))
        + '<div class="cp-acts">'
        + (tel ? '<a class="cp-btn" href="tel:+' + esc(tel) + '">📞 ' + esc(t('call') + hqTag) + '</a>' : '')
        + (wa ? '<a class="cp-btn g" href="https://wa.me/' + esc(wa) + '?text=' + esc(encodeURIComponent(greet)) + '" target="_blank" rel="noopener">💬 ' + esc(t('wa') + hqTag) + '</a>' : '')
        + (o.mapUrl ? '<a class="cp-btn l" href="' + esc(o.mapUrl) + '" target="_blank" rel="noopener">📍 ' + esc(t('map')) + '</a>' : '')
        + dirBtn(dirUrl(o.lat, o.lng, o.mapUrl), nm)
        + '</div></li>';
    }).join('');
    pickups(F);
  }
  /* main pickup points: only places / stops with a real saved pin (SiteFacts::pickupPlaces) */
  function pickups(F) {
    var box = D.getElementById('cpPicks'), ul = D.getElementById('cpPickList'), h = D.getElementById('cpPickH'); if (!box || !ul) return;
    var L = lang(), list = F && Array.isArray(F.places) ? F.places.filter(function (p) { return p && p.name && /^https:\/\//i.test(String(p.map || '')); }) : [];
    if (h) h.textContent = ow('pickH');
    ul.innerHTML = list.map(function (p) {
      var nm = (L !== 'en' && p.nameNe) ? p.nameNe : p.name, town = String(p.town || '');
      var tel = String(p.tel || '').replace(/\D/g, '');
      if (town && String(nm).toLowerCase().indexOf(town.toLowerCase()) >= 0) town = '';
      /* crew1 (30 Nov): the place photo, else its satellite view (🛰️ on the corner + in the alt text) */
      var pph = samePhoto(p.photo), psat = p.photoKind === 'satellite';
      var thumb = pph ? '<span class="cp-pkw"><img class="cp-pkph" src="' + esc(pph) + '" alt="' + esc(nm + (psat ? ' - ' + bw('sat') : '')) + '" width="56" height="42" loading="lazy" decoding="async">'
        + (psat ? '<i title="' + esc(bw('sat')) + '" aria-hidden="true">🛰️</i>' : '') + '</span>' : '';
      return '<li>' + thumb + '<span class="tx"><b>' + esc(nm) + '</b>' + (town ? '<small>' + esc(town) + '</small>' : '') + '</span>'
        + (tel ? '<a class="cp-btn" href="tel:+' + esc(tel) + '" aria-label="' + esc(t('call') + ' ' + nm) + '">📞</a>' : '')
        + '<a class="cp-btn l" href="' + esc(p.map) + '" target="_blank" rel="noopener">📍 ' + esc(ow('mapB')) + '</a>'
        + (function (u) { return u ? '<a class="cp-btn l cp-dir" href="' + esc(u) + '" target="_blank" rel="noopener" aria-label="' + esc((DIRW[lang()] || DIRW.ne) + ' - ' + nm) + '">🧭</a>' : ''; })(dirUrl(p.lat, p.lng, p.map)) + '</li>';
    }).join('');
    box.hidden = !list.length;
    /* wx1: first 6 places, the rest behind one tap so the home stays short */
    var lis = ul.children, mp = D.getElementById('cpPickMoreP'), mb = D.getElementById('cpPickMore');
    for (var i = 6; i < lis.length; i++) lis[i].hidden = true;
    if (mp) mp.hidden = lis.length <= 6;
    if (mb && !mb._w) { mb._w = 1; mb.addEventListener('click', function () { for (var j = 0; j < ul.children.length; j++) ul.children[j].hidden = false; if (mp) mp.hidden = true; }); }
  }

  /* ---- 4. verified agents (names + area + phone only) ---- */
  /* 25 Nov 2026 (wx1-c2, owner: "ek jana agent ko matra naam aauchha"): every listed agent AND
     partner (agent_kind 'org' comes back as kind 'partner' - it used to be dropped), grouped by
     town, a small partner badge + its logo, WhatsApp when the API gives a.wa, call only with the
     full (consented) phone. The API shape is unchanged. */
  var agents = [], agAll = false;
  function dialOf(p) {
    var full = p && String(p.phone || '').indexOf('•') < 0, dial = full ? String(p.tel || p.phone || '').replace(/[^\d+]/g, '') : '';
    if (dial && dial.charAt(0) !== '+') dial = (dial.length === 10 ? (/^9[678]/.test(dial) ? '+977' : '+91') : '+') + dial;
    return /^\+\d{8,15}$/.test(dial) ? dial : '';
  }
  function waOf(p) { var w = String((p && p.wa) || '').replace(/\D/g, ''); return /^[1-9]\d{9,14}$/.test(w) ? w : ''; }
  function avatar(src, nm) {
    var ini = String(nm || '').trim().charAt(0).toUpperCase() || 'S';
    return src && /^\/api\//.test(String(src)) ? '<img src="' + esc(src) + '" alt="" loading="lazy" width="40" height="40">' : esc(ini);
  }
  function personRow(nm, pic, badge, smallHtml, dial, wa) {
    return '<li><span class="av" aria-hidden="true">' + pic + '</span><span class="tx"><b>' + badge + '</b>'
      + '<small>' + smallHtml + '</small></span>'
      + (wa ? '<a class="wa" href="https://wa.me/' + esc(wa) + '" target="_blank" rel="noopener" aria-label="' + esc(t('wa') + ' ' + nm) + '">💬</a>' : '')
      + (dial ? '<a class="call" href="tel:' + esc(dial) + '" aria-label="' + esc(t('call') + ' ' + nm) + '">📞</a>' : '') + '</li>';
  }
  function drawAgents() {
    var ul = D.getElementById('cpAgList'), mp = D.getElementById('cpAgMoreP'); if (!ul) return;
    if (!agents.length) { ul.innerHTML = '<li><span class="tx"><small>' + esc(t('agNone')) + '</small></span></li>'; if (mp) mp.hidden = true; return; }
    var list = agAll ? agents : agents.slice(0, 8), last = null, lastV = null, out = [];
    /* wx1: verified agents first; the office-registered ones whose KYC is not done come last with a grey tag */
    var kyc = { ne: 'कार्यालयमा दर्ता · KYC बाँकी', hi: 'ऑफ़िस में दर्ज · KYC बाकी', en: 'Registered at the office · KYC pending' }[lang()];
    list.forEach(function (a) {
      var area = String(a.area || '').trim(), nm = String(a.name || ''), part = a.kind === 'partner', v = !!a.verified;
      if (area.toLowerCase() !== last || v !== lastV) { last = area.toLowerCase(); lastV = v; out.push('<li class="grp">📍 ' + esc(area || t('other')) + '</li>'); }
      var pic = avatar(part && a.logo ? a.logo : a.photo, nm);
      var badge = esc(nm) + (v ? ' <span class="ok" title="' + esc(t('ok')) + '">✔</span>' : '');
      var tag = v ? '' : '<span class="kyc" style="display:inline-block;margin-right:2px;padding:0 7px;border-radius:999px;font-size:10.5px;font-weight:800;vertical-align:middle;color:var(--muted,#5b6b8c);background:rgba(91,107,140,.14)">' + esc(kyc) + '</span> ';
      out.push(personRow(nm, pic, badge, tag + (part ? '<span class="pt">' + esc(t('partner')) + '</span> ' : '') + esc([a.addr, a.phone].filter(Boolean).join(' · ')), dialOf(a), waOf(a)));
    });
    ul.innerHTML = out.join('');
    if (mp) mp.hidden = agAll || agents.length <= 8;
  }
  function loadAgents() {
    fetch('/api/agent-directory.php', { credentials: 'same-origin', headers: { Accept: 'application/json' } })
      .then(function (r) { return r.json(); })
      .then(function (j) {
        agents = (j && j.ok && Array.isArray(j.items)) ? j.items.filter(function (a) { return a && a.name; }) : [];
        // wx1: verified first (KYC pending last), then by town (no town last), then name - a stable, readable list
        agents.sort(function (a, b) {
          var dv = (b.verified ? 1 : 0) - (a.verified ? 1 : 0); if (dv) return dv;
          var x = String(a.area || '').trim().toLowerCase(), y = String(b.area || '').trim().toLowerCase();
          if (!x !== !y) return x ? -1 : 1;
          return x < y ? -1 : x > y ? 1 : String(a.name).localeCompare(String(b.name));
        });
        drawAgents();
      })
      .catch(function () { agents = []; drawAgents(); });
  }

  /* ---- wx1-c2: switches from SHG_BOOT.settings (rows: database/upgrade-2026-11-25-wx1-c2.sql, public) - missing = ON ---- */
  function sOn(k) { try { var s = (window.SHG_BOOT && SHG_BOOT.settings) || {}, v = s[k]; return !(v === false || v === 0 || v === '0'); } catch (e) { return true; } }
  function sVal(k) { try { return ((window.SHG_BOOT && SHG_BOOT.settings) || {})[k]; } catch (e) { return undefined; } }
  function ne(n) { return lang() === 'ne' ? String(n).replace(/\d/g, function (d) { return '०१२३४५६७८९'.charAt(+d); }) : String(n); }

  /* ---- wx1-c2: the bus crew - only /api/staff-list.php (the office's consent-filtered website list) ---- */
  var crew = [], crewAll = false;
  function crewRank(r) { r = String(r || '').toLowerCase().replace(/[\s_-]+/g, ''); return r === 'driver' ? 0 : (r === 'codriver' || r === 'helper') ? 1 : r === 'conductor' ? 2 : 3; }
  function drawStaff() {
    var sec = D.getElementById('cpStaff'), ul = D.getElementById('cpStList'), mp = D.getElementById('cpStMoreP'); if (!sec || !ul) return;
    if (!crew.length) { sec.hidden = true; return; }
    var L = lang(), list = crewAll ? crew : crew.slice(0, 8);
    ul.innerHTML = list.map(function (p) {
      var nm = String(p.name || ''), role = L === 'en' ? (p.roleEn || p.roleNe || '') : [p.roleNe, p.roleEn].filter(Boolean).join(' · ');
      return personRow(nm, avatar(p.photo, nm), esc(nm), esc([role, p.loc || p.district, p.phone].filter(Boolean).join(' · ')), dialOf(p), waOf(p));
    }).join('');
    if (mp) mp.hidden = crewAll || crew.length <= 8;
    sec.hidden = false;
  }
  function loadStaff() {
    if (!sOn('home_staff_list_on')) return;
    fetch('/api/staff-list.php?for=home', { credentials: 'same-origin', headers: { Accept: 'application/json' } })
      .then(function (r) { return r.json(); })
      .then(function (j) {
        crew = (j && j.ok && Array.isArray(j.items)) ? j.items.filter(function (p) { return p && p.name; }) : [];
        crew = crew.map(function (p, i) { return { p: p, i: i }; })
          .sort(function (a, b) { return crewRank(a.p.role) - crewRank(b.p.role) || a.i - b.i; })
          .map(function (x) { return x.p; });
        drawStaff();
      })
      .catch(function () { crew = []; drawStaff(); });
  }

  /* ---- wx1-c2: travel guide, luggage + facilities, easy WhatsApp booking (each one switch) ---- */
  function extras() {
    var g = D.getElementById('cpGuide'), w = D.getElementById('cpWaEasy'), l = D.getElementById('cpLuggage');
    if (g) g.hidden = !sOn('home_travel_guide_on');
    /* wx1: the guide opens in the page's language (the #onward anchor kept) */
    if (g) { var gl = g.querySelectorAll('a[href^="/travel-info"]'); for (var gi = 0; gi < gl.length; gi++) { var hs = gl[gi].getAttribute('href').split('#')[1]; gl[gi].setAttribute('href', '/travel-info?lang=' + lang() + (hs ? '#' + hs : '')); } }
    if (w) w.hidden = !sOn('home_wa_easy_on');
    if (!l) return;
    if (!sOn('home_luggage_card_on')) { l.hidden = true; return; }
    var f = parseInt(sVal('luggage_free_kg'), 10), c = parseInt(sVal('cabin_bag_kg'), 10);
    f = f >= 1 && f <= 100 ? f : 20; c = c >= 0 && c <= 50 ? c : 7;
    var rule = D.getElementById('cpLugRule'); if (rule) rule.textContent = '🧳 ' + t('lgRule').replace('{F}', ne(f)).replace('{C}', ne(c));
    var fac = sVal('bus_facilities_json');
    if (typeof fac === 'string') { try { fac = JSON.parse(fac); } catch (e) { fac = null; } }
    if (!Array.isArray(fac)) fac = ['AC स्लिपर · AC sleeper', 'मोबाइल चार्जिङ · Mobile charging', 'पिउने पानी · Drinking water', 'CCTV सुरक्षा · CCTV security'];
    var ul = D.getElementById('cpFacList');
    if (ul) { ul.innerHTML = fac.slice(0, 12).filter(function (x) { return typeof x === 'string' && x.trim(); }).map(function (x) { return '<li>✔ ' + esc(x.trim().slice(0, 60)) + '</li>'; }).join(''); ul.hidden = !ul.innerHTML; }
  }

  /* ---- 3. live bus: PNR -> My Tickets opens it with its tracker ----
     25 Nov 2026 (wx1-c2): PNR + the booking mobile -> /api/track.php (as 07-checkout.js
     recoverBooking does) -> download ticket, track bus, share live location. PNR alone
     never downloads: without a mobile it opens My Tickets as before (it asks there).
     Switch cp_track_download_on off = the old PNR-only box. */
  function trkSay(html) { var o = D.getElementById('cpTrkOut'); if (!o) return; o.innerHTML = html; o.hidden = !html; }
  function trkFail(k) { trkSay('<p class="bad">⚠️ ' + esc(t(k)) + '</p>'); }
  function trkShow(d, phone) {
    var st = String(d.status || '');
    if (st === 'cancelled') { trkFail('trkCancel'); return; }
    // wx1-c2: only a pending ticket is told it opens later; rejected / expired / completed get their own line
    if (st === 'completed') { trkSay('<p>✅ ' + esc(d.pnr || '') + ' · ' + esc(t('trkDone')) + '</p><a class="cp-btn l" href="#/my?pnr=' + encodeURIComponent(d.pnr || '') + '">🎫 ' + esc(t('trkMy')) + '</a>'); return; }
    if (st === 'pending') { trkSay('<p>⏳ ' + esc(d.pnr || '') + ' · ' + esc(t('trkPending')) + '</p>'); return; }
    if (st === 'expired') { trkFail('trkExpired'); return; }
    if (st !== 'confirmed') { trkFail('trkRejected'); return; }
    var dl = typeof d.ticketUrl === 'string' && /\/download-ticket\.php\?/.test(d.ticketUrl) ? d.ticketUrl : '';
    var tr = typeof d.trackUrl === 'string' && /\/track\.php\?/.test(d.trackUrl) ? d.trackUrl : '';
    trkSay('<p>✅ ' + esc(t('trkOk')) + ' · ' + esc(d.pnr || '') + '</p>'
      + (dl ? '<a class="cp-btn" href="' + esc(dl) + '" download>⬇️ ' + esc(t('trkDl')) + '</a>' : '')
      + (tr ? '<a class="cp-btn l" href="' + esc(tr) + '" target="_blank" rel="noopener">🚌 ' + esc(t('trkBus')) + '</a>'
            : '<a class="cp-btn l" href="#/my?pnr=' + encodeURIComponent(d.pnr || '') + '">🚌 ' + esc(t('trkBus')) + '</a>')
      + (tr ? '<button type="button" class="cp-btn g" data-cp-share="' + esc(tr) + '">📍 ' + esc(t('trkShare')) + '</button>' : ''));
    /* keep it in My Tickets too, the way recoverBooking() does (07-checkout.js) */
    try {
      // DB is a script-level const (02-config.js), not window.DB
      if (typeof bookingFromServer === 'function' && typeof persist === 'function' && typeof DB !== 'undefined' && DB && Array.isArray(DB.bookings)) {
        var b = bookingFromServer(d, phone), at = DB.bookings.findIndex(function (x) { return x && x.id === b.id; });
        if (at >= 0) DB.bookings[at] = Object.assign({}, DB.bookings[at], b); else DB.bookings.unshift(b);
        persist('bookings');
      }
    } catch (e) {}
  }
  function wireTrack() {
    var f = D.getElementById('cpTrackForm'); if (!f) return;
    var ph = D.getElementById('cpTrackPhone'), dlOn = sOn('cp_track_download_on');
    if (ph && !dlOn) ph.hidden = true;
    f.addEventListener('submit', function (e) {
      e.preventDefault();
      var v = String((D.getElementById('cpTrackPnr') || {}).value || '').trim().toUpperCase().replace(/\s+/g, '');
      var phone = String((ph && ph.value) || '').replace(/[०-९]/g, function (d) { return String(d.charCodeAt(0) - 0x0966); }).replace(/\D/g, '');
      if (!v) return;
      if (!dlOn || !phone) { trkSay(''); location.hash = '#/my?pnr=' + encodeURIComponent(v); return; }
      if (phone.length < 10) { trkFail('trkPhoneShort'); return; }
      var btn = f.querySelector('button[type="submit"]'); if (btn) btn.disabled = true;
      trkSay('<p>' + esc(t('trkBusy')) + '</p>');
      var call = (typeof shgApi !== 'undefined' && shgApi && typeof shgApi.post === 'function')
        ? shgApi.post('/track.php', { pnr: v, phone: phone })
        : fetch('/api/track.php', { method: 'POST', credentials: 'same-origin', headers: { 'Content-Type': 'application/json', 'X-CSRF-Token': (window.SHG_BOOT && SHG_BOOT.csrf) || '' }, body: JSON.stringify({ pnr: v, phone: phone }) })
            .then(function (r) { return r.json().then(function (j) { if (!j || j.ok !== true) { var er = new Error('x'); er.status = r.status; throw er; } return j.data; }); });
      call.then(function (d) {
        if (!d || d.partial) { trkFail('trkPhoneBad'); return; }
        trkShow(d, phone);
      }).catch(function (err) {
        var s = err && err.status;
        trkFail((s === 404 || s === 422) ? 'trkNotFound' : s === 429 ? 'trkMany' : s === 403 ? 'trkPhoneBad' : 'trkErr');
      }).then(function () { if (btn) btn.disabled = false; });
    });
    D.addEventListener('click', function (e) {
      var b = e.target && e.target.closest ? e.target.closest('[data-cp-share]') : null; if (!b) return;
      var u = b.getAttribute('data-cp-share'), tx = t('shareTx');
      if (navigator.share) { navigator.share({ title: 'S Hari Global', text: tx, url: u }).catch(function () {}); return; }
      window.open('https://wa.me/?text=' + encodeURIComponent(tx + ' ' + u), '_blank', 'noopener');
    });
  }

  /* ---- the tab bar: Office scrolls to part 2 (the other tabs are 05-router.js) ---- */
  D.addEventListener('click', function (e) {
    var b = e.target && e.target.closest ? e.target.closest('.bn-item[data-bn="office"]') : null; if (!b) return;
    e.preventDefault(); e.stopImmediatePropagation();
    function go() { var el = D.getElementById('cpOffices'); if (el) el.scrollIntoView({ behavior: 'smooth', block: 'start' }); }
    if (location.hash && location.hash !== '#/' && location.hash !== '#') { location.hash = '#/'; setTimeout(go, 120); } else go();
    try { if (typeof shgLightTab === 'function') setTimeout(function () { shgLightTab('office'); }, 90); } catch (x) {}
  }, true);

  /* ---- BookGeo: where the ticket was cut (asked when booking starts, never on load) ---- */
  var GEO_KEY = 'shg:geo', geoBusy = false;
  function geoGet() { try { var g = JSON.parse(sessionStorage.getItem(GEO_KEY) || 'null'); return g && g.at && Date.now() - g.at < 2 * 3600e3 ? g : null; } catch (e) { return null; } }
  /* Map Wave 0 (#93/#99, 30 Nov 2026): the area name comes from OUR place index
     (/api/nav-search.php, reads nav_places, stores nothing), asked with a
     ~100 m rounded point in a POST body (never in a URL / the web server's
     access log) - the customer's position is never sent to a public
     server any more (was: the public Nominatim reverse lookup) */
  function geoPlace(g) {
    var pt = (+g.lat).toFixed(3) + ',' + (+g.lng).toFixed(3);
    fetch('/api/nav-search.php', { method: 'POST', credentials: 'same-origin', headers: { Accept: 'application/json', 'Content-Type': 'application/json' },
      body: JSON.stringify({ city: pt }) }).then(function (r) { return r.ok ? r.json() : null; }).then(function (j) {
      var out = j && j.name ? String(j.name) : '';
      if (out) { g.place = out.slice(0, 110); try { sessionStorage.setItem(GEO_KEY, JSON.stringify(g)); } catch (e) {} }
    }).catch(function () {});
  }
  function geoNote() {
    try { if (localStorage.getItem('shg:geoNote') === '1') return; localStorage.setItem('shg:geoNote', '1'); } catch (e) {}
    try { if (typeof toast === 'function') toast('📍 ' + t('geoAsk')); } catch (e) {}
  }
  function geoAsk() {
    if (geoBusy || geoGet() || !navigator.geolocation) return;
    try { if ((window.SHG_BOOT && SHG_BOOT.settings && (SHG_BOOT.settings.booking_geo_on === false || SHG_BOOT.settings.booking_geo_on === 0 || SHG_BOOT.settings.booking_geo_on === '0'))) return; } catch (e) {}
    geoBusy = true;
    function ask() {
      navigator.geolocation.getCurrentPosition(function (p) {
        geoBusy = false;
        var g = { lat: +p.coords.latitude.toFixed(6), lng: +p.coords.longitude.toFixed(6), acc: Math.min(999999, Math.round(p.coords.accuracy || 0)), place: '', at: Date.now() };
        try { sessionStorage.setItem(GEO_KEY, JSON.stringify(g)); } catch (e) {}
        geoPlace(g);
      }, function () { geoBusy = false; }, { enableHighAccuracy: true, timeout: 15000, maximumAge: 600000 });
    }
    try {
      if (navigator.permissions && navigator.permissions.query) {
        navigator.permissions.query({ name: 'geolocation' }).then(function (s) {
          if (s.state === 'denied') { geoBusy = false; return; }
          if (s.state === 'prompt') geoNote();
          ask();
        }, function () { geoNote(); ask(); });
        return;
      }
    } catch (e) {}
    geoNote(); ask();
  }
  function geoStart(e) {
    var el = e.target; if (!el || !el.closest) return;
    if (el.closest('#smartBook, #sbDesk, #quick-ticket, #search-anchor, #view-checkout, #view-seats')) geoAsk();
  }
  D.addEventListener('focusin', geoStart, true);
  D.addEventListener('pointerdown', geoStart, true);
  /* the booking POST carries the fix as two headers (includes/bookgeo.php) */
  if (window.fetch && !window.fetch.__cpGeo) {
    var nf = window.fetch;
    var wf = function (input, init) {
      try {
        var url = typeof input === 'string' ? input : (input && input.url) || '';
        var m = String((init && init.method) || (input && input.method) || 'GET').toUpperCase();
        var g = m === 'POST' && /\/api\/(book|smartbook)\.php/.test(url) ? geoGet() : null;
        if (g) {
          init = init || {};
          var h = new Headers(init.headers || (typeof input !== 'string' && input.headers) || {});
          h.set('X-SHG-Geo', g.lat + ',' + g.lng + (g.acc ? ',' + g.acc : ''));
          if (g.place) h.set('X-SHG-Geo-Place', encodeURIComponent(g.place));
          init.headers = h;
        }
      } catch (e) {}
      return nf.call(this, input, init);
    };
    wf.__cpGeo = true;
    window.fetch = wf;
  }

  /* ---- PayWatch: an online ticket waiting for its money flips to CONFIRMED on screen ---- */
  var watch = { pnr: '', key: '', t: null, n: 0, el: null };
  function payBar(state, pnr) {
    var el = watch.el || D.getElementById('cpPay');
    if (!state) { if (el) el.parentNode.removeChild(el); watch.el = null; return; }
    if (!el) { el = D.createElement('div'); el.id = 'cpPay'; el.setAttribute('role', 'status'); el.setAttribute('aria-live', 'polite'); D.body.appendChild(el); watch.el = el; }
    el.className = state === 'ok' ? 'ok' : '';
    el.innerHTML = '<span class="sp" aria-hidden="true"></span><span class="tx">' + esc(state === 'ok' ? t('payOk') : t('payWait')) + '<small>' + esc(pnr + ' · ' + (state === 'ok' ? t('payOkSub') : t('payWaitSub'))) + '</small></span>'
      + (state === 'ok' ? '<button type="button" data-cp-open>' + esc(t('open')) + '</button>' : '') + '<button type="button" class="x" data-cp-x aria-label="Close">×</button>';
  }
  D.addEventListener('click', function (e) {
    var x = e.target && e.target.closest;
    if (!x) return;
    if (e.target.closest('[data-cp-x]')) { giveUp(watch.pnr, false); }
    else if (e.target.closest('[data-cp-open]')) { var p = watch.pnr; stopWatch(); payBar(null); location.hash = '#/my?pnr=' + encodeURIComponent(p); setTimeout(function () { location.reload(); }, 60); }
  });
  function chime() {
    try { if (navigator.vibrate) navigator.vibrate([60, 40, 120]); } catch (e) {}
    if (window.SHGFeel && SHGFeel.clip && SHGFeel.clip('paid-home')) return;   /* tk5: a ready-made file never holds the page */
    try {
      var C = window.AudioContext || window.webkitAudioContext; if (!C) return; var c = new C(); if (c.state !== 'running') { c.close(); return; }
      [[880, 0], [1320, .14]].forEach(function (n) { var o = c.createOscillator(), g = c.createGain(); o.type = 'sine'; o.frequency.value = n[0]; g.gain.setValueAtTime(0, c.currentTime + n[1]); g.gain.linearRampToValueAtTime(.18, c.currentTime + n[1] + .02); g.gain.exponentialRampToValueAtTime(.001, c.currentTime + n[1] + .5); o.connect(g); g.connect(c.destination); o.start(c.currentTime + n[1]); o.stop(c.currentTime + n[1] + .55); });
      setTimeout(function () { try { c.close(); } catch (e) {} }, 1200);
    } catch (e) {}
  }
  function stopWatch() { clearTimeout(watch.t); watch.t = null; watch.pnr = ''; }
  /* 26 Nov 2026 (fx2): a PNR that was closed (X), refused (401/403/404), answered as no longer
     pending, or polled out is remembered for this page load, so the 20 s scan cannot bring the
     bar back. `resync` lets the app's own track.php sync correct the stale local 'pending' row. */
  var done = {};
  function giveUp(p, resync) {
    if (p) done[p] = 1;
    stopWatch(); payBar(null);
    if (resync && p) { try { if (typeof syncBookings === 'function') syncBookings([p]).catch(function () {}); } catch (e) {} }
  }
  function poll() {
    if (!watch.pnr) return;
    if (D.visibilityState === 'hidden') { watch.t = setTimeout(poll, 5000); return; }
    if (++watch.n > 200) { giveUp(watch.pnr, false); return; }   // ~35 min, then the normal My Tickets refresh carries on
    var p = watch.pnr;
    fetch('/api/ticket-live.php?pnr=' + encodeURIComponent(p) + (watch.key ? '&k=' + encodeURIComponent(watch.key) : ''), { credentials: 'same-origin', cache: 'no-store' })
      .then(function (r) { return r.json().catch(function () { return {}; }).then(function (j) { return { s: r.status, j: j }; }); })
      .then(function (res) {
        if (watch.pnr !== p) return;
        if (res.s === 401 || res.s === 403 || res.s === 404) { giveUp(p, true); return; }
        var d = res.j && res.j.data;
        if (d && d.status === 'confirmed') {
          stopWatch(); watch.pnr = p; payBar('ok', p);
          /* wx6: the ticket animation plays when an online payment is confirmed (its own chord), else the chime */
          var magic = false;
          try {
            if (typeof window.shgTicketMagic === 'function' && !(window.SHG_BOOT && window.SHG_BOOT.settings && window.SHG_BOOT.settings.ticket_magic_on === false)) {
              var bk = null; (((typeof DB !== 'undefined' && DB) ? DB.bookings : null) || []).forEach(function (b) { if (b && b.id === p) bk = b; });
              window.shgTicketMagic({ pnr: p, route: d.route || (bk ? [bk.from || bk.boarding || '', bk.to || bk.drop || ''].filter(Boolean).join(' → ') : ''),
                dateLabel: d.dateLabel || (bk && bk.date) || '', seatLabels: d.seats || (bk && bk.seats) || [], totalLabel: d.totalLabel || '' });
              magic = true;
            }
          } catch (e) { magic = false; }
          if (!magic) chime();
          try { var B = (typeof DB !== 'undefined' && DB) ? DB.bookings : null; if (B) B.forEach(function (b) { if (b && b.id === p) b.status = 'confirmed'; }); } catch (e) {}
          return;
        }
        if (d && d.status && d.status !== 'pending') { giveUp(p, true); return; }
        watch.t = setTimeout(poll, 10000);
      })
      .catch(function () { watch.t = setTimeout(poll, 15000); });
  }
  function scanPending() {
    if (watch.pnr) return;
    var list = []; try { list = (typeof DB !== 'undefined' && DB && Array.isArray(DB.bookings)) ? DB.bookings : [];   /* wx1: DB is a script-level let (02-config.js), never window.DB */ } catch (e) {}
    var now = Date.now(), b = null;
    for (var i = 0; i < list.length; i++) {
      var x = list[i]; if (!x || x.status !== 'pending' || done[x.id]) continue;
      /* fx2: payment is an object ({method,status,utr}) and createdAt a number of ms - the old string / Date.parse checks never matched */
      if (x.codFlag || String((x.payment && x.payment.method) || '').toLowerCase() === 'cod') continue;
      var at = typeof x.createdAt === 'number' ? x.createdAt : Date.parse(x.createdAt);
      if (!isFinite(at)) at = now;
      if (now - at > 6 * 3600e3) continue;
      b = x; break;
    }
    if (!b) return;
    watch.pnr = String(b.id); watch.key = String(b.dlKey || ''); watch.n = 0;
    payBar('wait', watch.pnr);
    watch.t = setTimeout(poll, 4000);
  }
  if (!(window.SHG_BOOT && SHG_BOOT.settings && (SHG_BOOT.settings.pay_watch_on === false || SHG_BOOT.settings.pay_watch_on === 0 || SHG_BOOT.settings.pay_watch_on === '0'))) {
    window.addEventListener('hashchange', function () { setTimeout(scanPending, 800); });
    setTimeout(function () { scanPending(); setInterval(scanPending, 20000); }, 3000);
  }

  function boot() {
    var F = window.FACTS || (window.SHG_BOOT && SHG_BOOT.facts) || null;
    words(); wireTrack();
    if (!CP) return;
    buses(F); fares(F); offices(F); loadAgents(); loadStaff(); extras();
    var more = D.getElementById('cpAgMore'); if (more) more.addEventListener('click', function () { agAll = true; drawAgents(); });
    var smore = D.getElementById('cpStMore'); if (smore) smore.addEventListener('click', function () { crewAll = true; drawStaff(); });
  }
  /* sp3 (5 Dec 2026): this file is now the FIRST deferred script (it was inline in the body). A deferred
     script runs while readyState is already 'interactive', so the old `=== 'loading'` test would boot here,
     before 01-boot.js .. 43-onetap.js. Keep the old moment instead: DOMContentLoaded (after every deferred
     script); 'load' and 'complete' are the safety nets, once. */
  var booted = false, bootOnce = function () { if (booted) return; booted = true; boot(); };
  if (D.readyState === 'complete') bootOnce(); else { D.addEventListener('DOMContentLoaded', bootOnce); window.addEventListener('load', bootOnce); }
  /* the language buttons re-draw the words */
  function redrawWords() { words(); if (CP) { var F = window.FACTS || (window.SHG_BOOT && SHG_BOOT.facts); buses(F); fares(F); offices(F); drawAgents(); drawStaff(); extras(); } }
  D.addEventListener('click', function (e) { if (e.target && e.target.closest && e.target.closest('.lang-btn,[data-lang]')) setTimeout(redrawWords, 150); });
  /* speed2 (1 Dec 2026): the words of a language the phone did not hold arrive AFTER the tap
     (04-i18n.js setLang fetches them, then switches) - draw again when the switch has happened */
  window.addEventListener('shg:lang-ready', function () { try { redrawWords(); } catch (e) {} });
})();
