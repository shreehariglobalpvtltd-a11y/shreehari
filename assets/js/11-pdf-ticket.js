
/* ================================================================
   [JS] 11. PDF TICKET — branded blue→orange header, logo, QR,
   watermark, fare breakdown, return leg & crew contact.
   Modular: edit only this function to restyle tickets.
================================================================ */
/* jsPDF is ~350KB, so it is injected only when a PDF button is actually
   clicked (cdnjs → jsdelivr fallback). All 4 PDF generators await this. */
var jsPdfPromise = null;
function waitForJsPDF(btn) {
  if (window.jspdf && window.jspdf.jsPDF) return Promise.resolve(true);
  var origHTML = btn ? btn.innerHTML : '';
  if (btn) { btn.disabled = true; btn.innerHTML = '⏳ Loading PDF engine…'; }
  if (!jsPdfPromise) {
    jsPdfPromise = new Promise(function (resolve) {
      var s = document.createElement('script');
      s.src = 'https://cdnjs.cloudflare.com/ajax/libs/jspdf/2.5.1/jspdf.umd.min.js';
      s.onload = function () { resolve(true); };
      s.onerror = function () {
        var s2 = document.createElement('script');
        s2.src = 'https://cdn.jsdelivr.net/npm/jspdf@2.5.1/dist/jspdf.umd.min.js';
        s2.onload = function () { resolve(true); };
        s2.onerror = function () { jsPdfPromise = null; resolve(false); };
        document.head.appendChild(s2);
      };
      document.head.appendChild(s);
    });
  }
  return jsPdfPromise.then(function (ok) {
    if (btn) { btn.disabled = false; btn.innerHTML = origHTML; }
    if (!ok) toast('PDF library failed to load — check your internet connection and retry.');
    return ok;
  });
}
/* 17 Dec 2026 (gst1): 'CIN: X  ·  GSTIN: Y' - both registrations in one place, each only when set */
function companyRegLine() { var c = CONFIG.company; return [c.cin ? 'CIN: ' + c.cin : '', c.gstin ? 'GSTIN: ' + c.gstin : ''].filter(Boolean).join('  ·  '); }
/* What Helvetica can print (24 Sep 2026). jsPDF has no Devanagari shaping, and
   a Devanagari string handed to its standard fonts comes out as symbols
   ('सीता शर्मा' -> '8@$> 60M.>'), letter-spaced with the rest of the line —
   every pickup line did that, because bpShort() appends the Nepali time of
   day. The jsPDF ticket is only the fallback now (server PDF first, see
   downloadTicketPDF), so it drops the Devanagari and the arrows the font
   lacks instead of printing them broken. */
function pdfSafe(t) {
  if (Array.isArray(t)) return t.map(pdfSafe);
  if (typeof t !== 'string') return t;
  /* Helvetica has no rupee sign: '₹4,000' printed as '¹4,000' and spread the
     whole line letter by letter (9 Oct 2026) - write 'Rs ' instead. */
  var kept = t.replace(/₹\s?/g, 'Rs ').replace(/→/g, '->').replace(/⇄|↔/g, '<->').replace(/▶/g, '>').replace(/↩/g, '<-');
  var out = kept.replace(/[\u0900-\u097F\u200C\u200D]+/g, '');
  if (out === kept) return kept;            // nothing dropped: spacing untouched
  out = out.replace(/\(\s*\)/g, '').replace(/ {2,}/g, ' ').replace(/\s+·\s*$/, '').trim();
  return out === '' ? '-' : out;
}
/* Write text in Devanagari font if loaded, else keep current font with Roman fallback.
   Caller must setFontSize/setTextColor before calling.
   After the call, font is restored to helvetica. */
function _dt(doc, hasDev, x, y, nepali, roman, opts) {
  if (hasDev) {
    doc.setFont('NotoSansDevanagari', 'normal');
    doc.text(nepali, x, y, opts);
    doc.setFont('helvetica', 'normal');
  } else {
    doc.text(roman, x, y, opts);
  }
}
/* The payment band of the fallback ticket (8 Oct 2026, D6-02). "confirmed"
   is not "paid": a cash-on-boarding seat is confirmed with the fare still
   owed, and the old band printed PAID · CASH on it. Display only — the money
   is the server's (paidAmount = verified payments). */
/* 19 Nov 2026 (TK-5): a sale the Nepal window took in NPR prints NPR - the rate frozen
   on the sale (fx_total for the whole fare, fx_rate for a part), the same rule as the
   server's Ticket::money(); every other ticket keeps inr(). Reads b.fxCurrency /
   b.fxTotal / b.fxRate (or the snake_case columns) when the booking JSON carries them. */
function fbMoney(b, amount) {
  var a = Number(amount || 0);
  var cur = String((b && (b.fxCurrency || b.fx_currency)) || '').toUpperCase();
  var fxT = Number((b && (b.fxTotal || b.fx_total)) || 0);
  if (cur !== 'NPR' || !(fxT > 0)) return inr(a);
  var tot = Number((b && b.total) || 0), rate = Number((b && (b.fxRate || b.fx_rate)) || 0);
  if (!(rate > 0) && tot > 0) rate = fxT / tot;
  var npr = tot > 0 && Math.abs(a - tot) < 0.005 ? fxT : a * rate;
  return 'NPR ' + Math.round(npr).toLocaleString('en-IN');
}
/* fx5 (29 Nov 2026): every band also carries its Nepali words, the server's
   (Ticket::payWords) - `canvas` in Devanagari for the JPG, `pdf` romanised
   for jsPDF (no Devanagari shaping, pdfSafe() would strip it). `text` stays
   the English line it always was. A pay-at-boarding seat reads like the
   server ticket: बसमा तिर्ने · PAY ON BOARDING · <due> · नगद वा अनलाइन · CASH OR ONLINE. */
function fbPayBand(b) {
  var pay = (b && b.payment) || {};
  var known = typeof b.paidAmount === 'number';
  var due = known ? Math.max(0, Number(b.total || 0) - b.paidAmount) : null;
  var isCod = !!(b.codFlag || pay.method === 'cod');
  var S = '  ·  ';
  if (b.status === 'confirmed' && (due === 0 || (due === null && !isCod))) {
    var methodTxt = pay.method === 'esewa' ? 'eSewa' : (pay.method === 'cod' ? 'CASH' : 'UPI');
    var paidTxt = 'PAID' + S + fbMoney(b, b.total) + S + methodTxt;
    return { kind: 'paid', text: paidTxt,
      canvas: 'भुक्तानी भयो · ' + paidTxt, pdf: 'BHUKTANI BHAYO · ' + paidTxt };
  }
  if (isCod && (b.status === 'pending' || b.status === 'confirmed')) {
    var codAmt = fbMoney(b, due === null ? b.total : due);
    return { kind: 'cash', text: 'CASH ON BOARDING' + S + 'Pay ' + codAmt + ' to the crew',
      canvas: 'बसमा तिर्ने · PAY ON BOARDING' + S + codAmt + S + 'नगद वा अनलाइन · CASH OR ONLINE',
      pdf: 'BASMA TIRNE · PAY ON BOARDING' + S + codAmt + S + 'NAGAD WA ONLINE · CASH OR ONLINE' };
  }
  if (b.status === 'confirmed' && due > 0) {
    var dueTxt = 'CONFIRMED' + S + 'BALANCE DUE ' + fbMoney(b, due);
    return { kind: 'due', text: dueTxt,
      canvas: 'तिर्न बाँकी · ' + dueTxt, pdf: 'TIRNA BAANKI · ' + dueTxt };
  }
  return { kind: 'pending', text: 'PAYMENT PENDING' + S + 'Not valid until approved',
    canvas: 'भुक्तानी बाँकी · PAYMENT PENDING' + S + 'Not valid until approved',
    pdf: 'BHUKTANI BAANKI · PAYMENT PENDING' + S + 'Not valid for travel until approved' };
}
/* fx5 (29 Nov 2026): the BS date of the travel day, as the server ticket prints
   it (Ticket::bsDate), from the app's own table (nepaliBS / bsDevanagari in
   02-config.js - no second copy of the calendar). roman=false -> "कार्तिक १८, २०८३"
   for the canvas; roman=true -> "BS 2083 Kartik 18" for jsPDF. '' outside the
   table or for a date that is not a plain YYYY-MM-DD: never a guessed date. */
var FB_BS_ROMAN = ['Baishakh', 'Jeth', 'Asar', 'Saun', 'Bhadau', 'Asoj', 'Kartik', 'Mangsir', 'Push', 'Magh', 'Fagun', 'Chait'];
function fbBsDate(iso, roman) {
  var s = String(iso || '').trim();
  if (!/^\d{4}-\d{2}-\d{2}$/.test(s) || typeof nepaliBS !== 'function') return '';
  var bs = null;
  try { bs = nepaliBS(s); } catch (e) { bs = null; }
  if (!bs || !bs.m) return '';
  if (roman) return 'BS ' + bs.y + ' ' + FB_BS_ROMAN[bs.m - 1] + ' ' + bs.d;
  var dv = typeof bsDevanagari === 'function' ? bsDevanagari : String;
  return bs.monthName + ' ' + dv(bs.d) + ', ' + dv(bs.y);
}
/* fx5 (29 Nov 2026): ONE flag by direction, the server's rule
   (TicketClean::flagByDirection): a trip that leaves a Nepal town for a town
   outside Nepal flies NP, everything else IN. Towns are matched like
   Boarding::isNepalTown - the town key (first part of the label, letters and
   digits only, lower case) against the fixed Nepal keys and the Nepal main
   points. */
var FB_NEPAL_KEYS = ['rupaidiha', 'jamunaha', 'nepalgunj', 'nepalganj', 'kohalpur',
  'kathmandu', 'lumbini', 'butwal', 'bhairahawa', 'dhangadhi'];
function fbTownKey(label) {
  var s = String(label || '').replace(/\[[^\]]*\]/g, ' ').replace(/@.*$/, ' ');
  var town = s.split(/[—–\-·|,(]/)[0];
  return town.replace(/[^\p{L}\p{N}]+/gu, '').toLowerCase().trim();
}
function fbIsNepalTown(city) {
  var k = fbTownKey(city);
  if (!k) return false;
  if (FB_NEPAL_KEYS.indexOf(k) >= 0) return true;
  var lists = [];
  try { if (typeof CONFIG !== 'undefined' && CONFIG.mainPoints && Array.isArray(CONFIG.mainPoints.nepal)) lists.push(CONFIG.mainPoints.nepal); } catch (e) {}
  try {
    var mp = window.SHG_BOOT && SHG_BOOT.settings && SHG_BOOT.settings.main_points;
    if (mp && Array.isArray(mp.nepal)) lists.push(mp.nepal);
  } catch (e) {}
  for (var li = 0; li < lists.length; li++) {
    for (var ni = 0; ni < lists[li].length; ni++) {
      if (typeof lists[li][ni] === 'string' && fbTownKey(lists[li][ni]) === k) return true;
    }
  }
  return false;
}
/* 'NP' | 'IN' for the booking's route ends (the booking's own from/to when
   the JSON carries them, else its route's) - not the chosen pickup. */
function fbFlagCc(b, r) {
  var from = (b && (b.fromCity || b.from_city)) || (r && r.from) || '';
  var to   = (b && (b.toCity || b.to_city)) || (r && r.to) || '';
  return fbIsNepalTown(from) && !fbIsNepalTown(to) ? 'NP' : 'IN';
}
/* One flag follows the server's own switch: ticket_clean_v2_on (default ON,
   rides SHG_BOOT.settings) draws ONE flag there, OFF keeps both - so the
   fallback never disagrees with the ticket the server would have sent. */
function fbOneFlag() {
  var st = window.SHG_BOOT && SHG_BOOT.settings;
  return !(st && st.ticket_clean_v2_on === false);
}
/* The flag images to draw beside the PNR, left to right: [in, np] from
   _flagImgs() -> the direction's one flag, or both (old layout) with the side
   the bus leaves from first. */
function fbFlagOrder(fl, b, r) {
  if (fbOneFlag()) return [fbFlagCc(b, r) === 'NP' ? fl[1] : fl[0]];
  var toIndia = /rupaidiha|nepal/i.test(String((r && r.from) || ''));
  return toIndia ? [fl[1], fl[0]] : [fl[0], fl[1]];
}
/* "+977 98…" from the booking's own country; the bare number when unknown
   (D6-14) — never an assumed +91. */
function fbContact(b) {
  if (typeof fmtContact === 'function') return fmtContact(b) || '—';
  var p = String((b && b.contact && b.contact.phone) || '').replace(/\D/g, '');
  return p || '—';
}
/* ================================================================
   [JS] 11B. TICKET IMAGE — canvas-drawn JPG of the e-ticket (no new
   dependency: hand-rolled canvas + toDataURL). Reused by both
   the direct download button and the Web Share button below.
================================================================ */
/* Brand facts for the client-drawn fallback tickets (9 Oct 2026): the live
   company name / head-office address (FACTS → SHG_BOOT → CONFIG), never a
   typed literal, and the emblem + flag images (the emblem carries no name
   any more, so the name is always drawn as text beside it). */
function _coName() {
  try { if (typeof fact === 'function') { var n = fact('brand.name', ''); if (n) return String(n); } } catch (e) {}
  try { var s = window.SHG_BOOT && SHG_BOOT.settings && SHG_BOOT.settings.company_name; if (s) return String(s); } catch (e) {}
  return (window.CONFIG && CONFIG.company && CONFIG.company.name) || 'S Hari Global Pvt Ltd';
}
function _coAddr() {
  try { if (typeof fact === 'function') { var a = fact('head.address', ''); if (a) return String(a); } } catch (e) {}
  return (window.CONFIG && CONFIG.company && CONFIG.company.address) || '';
}
function _imgLoad(src) {
  return new Promise(function (res) {
    try {
      var i = new Image();
      i.onload = function () { res(i.naturalWidth ? i : null); };
      i.onerror = function () { res(null); };
      i.src = src;
    } catch (e) { res(null); }
  });
}
/* The transparent emblem: the nav's own <img> when it has decoded (#logoNav
   is the emblem since 9 Oct 2026), else the file itself. */
async function _markImg() {
  var el = document.getElementById('logoNav');
  if (el && el.complete && el.naturalWidth > 0) return el;
  return _imgLoad('/assets/img/logo-mark-96h-tm.png');
}
function _flagImgs() {
  return Promise.all([_imgLoad('/assets/img/flag-in.png'), _imgLoad('/assets/img/flag-np.png')]);
}

async function buildTicketCanvas(b) {
  /* Minimal airline-style JPG ticket — same layout as the PDF, so a
     WhatsApp share, a printed A4 and a phone-download all read the same.
     The selected boarding city is the origin (same helpers). */
  const r = routeById(b.routeId) || {};
  const W = 1240, H = 1754, pad = 60, colW = (W - pad * 2);
  const cv = document.createElement('canvas'); cv.width = W; cv.height = H;
  const g = cv.getContext('2d');

  const NAVY = '#1A3A6A', ORANGE = '#F07C1F', INK = '#1E1E1E', MUTE = '#787888', LINE = '#DEE0E8';

  g.fillStyle = '#FFFFFF'; g.fillRect(0, 0, W, H);

  /* Header */
  g.fillStyle = NAVY; g.fillRect(0, 0, W, 200);
  g.fillStyle = ORANGE; g.fillRect(0, 200, W, 6);
  /* Emblem on a soft glow, no white chip; the name stays live text (9 Oct 2026). */
  var tx = pad;
  var mk = await _markImg();
  if (mk) {
    var mh = 110, mw = Math.round(mh * (mk.naturalWidth / (mk.naturalHeight || 1)));
    var gR = mw * 0.62, gCx = pad + mw / 2;
    var glow = g.createRadialGradient(gCx, 100, 10, gCx, 100, gR);
    glow.addColorStop(0, 'rgba(190,214,255,0.45)'); glow.addColorStop(1, 'rgba(190,214,255,0)');
    /* the fill covers the whole gradient circle (clipped to the band), so no box edge shows */
    g.fillStyle = glow; g.fillRect(gCx - gR, 0, gR * 2, 200);
    try { g.drawImage(mk, pad, 100 - mh / 2, mw, mh); tx = pad + mw + 26; } catch (e) {}
  }
  g.fillStyle = '#FFD268'; g.font = 'bold 40px sans-serif';
  g.fillText(_coName().toUpperCase(), tx, 76);
  g.fillStyle = '#C8D2E6'; g.font = '20px sans-serif';
  g.fillText('भारत–नेपाल बस सेवा  ·  India–Nepal Bus Service', tx, 110);
  if (companyRegLine()) {
    g.font = '16px sans-serif';
    g.fillText(companyRegLine(), tx, 138);
  }
  g.fillStyle = '#FFD268'; g.font = 'bold 22px sans-serif'; g.textAlign = 'right';
  g.fillText('यात्रा टिकट · BOARDING PASS', W - pad, 66);
  g.fillStyle = '#fff'; g.font = 'bold 38px monospace';
  g.fillText(String(b.id), W - pad, 116);
  /* the direction's one flag beside the PNR (fx5, fbFlagOrder - both flags
     only while ticket_clean_v2_on is off, like the server) */
  var fl = await _flagImgs();
  var fOrder = fbFlagOrder(fl, b, r);
  var fx = W - pad - g.measureText(String(b.id)).width - 18;
  for (var fi = fOrder.length - 1; fi >= 0; fi--) {
    var fimg = fOrder[fi]; if (!fimg) continue;
    var fh = 30, fw = Math.round(fh * fimg.naturalWidth / (fimg.naturalHeight || 1));
    fx -= fw; try { g.drawImage(fimg, fx, 116 - 28, fw, fh); } catch (e) {}
    fx -= 8;
  }
  g.fillStyle = '#C8D2E6'; g.font = '17px sans-serif';
  g.fillText('Issued ' + new Date().toLocaleDateString('en-IN'), W - pad, 146);
  g.textAlign = 'left';

  /* Payment band (D6-02: paid only when the money is in, see fbPayBand) */
  var pb = fbPayBand(b);
  var band = pb.canvas || pb.text;   // Nepali + English (fx5)
  var bandBg = pb.kind === 'paid' ? '#0E7A42' : (pb.kind === 'pending' ? '#B02A2A' : '#C46A00');
  g.fillStyle = bandBg; g.fillRect(0, 206, W, 40);
  g.fillStyle = '#fff'; g.textAlign = 'center';
  var bandPx = 20;
  g.font = 'bold ' + bandPx + 'px sans-serif';
  while (bandPx > 13 && g.measureText(band).width > W - pad * 2) { bandPx -= 1; g.font = 'bold ' + bandPx + 'px sans-serif'; }
  g.fillText(band, W / 2, 232); g.textAlign = 'left';

  /* Route — BOARDING CITY → DROP CITY (selected pickup drives the ticket) */
  var boardCity = _boardName(b, r).toUpperCase();
  var dropCity  = _dropName(b, r).toUpperCase();
  var depHHMM   = _boardTimeHHMM(b, r);

  var y = 320;
  g.fillStyle = NAVY; g.font = 'bold 60px sans-serif';
  g.fillText(boardCity, pad, y);
  g.textAlign = 'right';
  g.fillText(dropCity, W - pad, y);
  g.textAlign = 'left';

  /* dashed rule between cities */
  var fromW = g.measureText(boardCity).width;
  var toW   = g.measureText(dropCity).width;
  g.strokeStyle = ORANGE; g.lineWidth = 3; g.setLineDash([8, 6]);
  g.beginPath(); g.moveTo(pad + fromW + 20, y - 20); g.lineTo(W - pad - toW - 20, y - 20); g.stroke();
  g.setLineDash([]);
  g.fillStyle = ORANGE; g.font = 'bold 26px sans-serif'; g.textAlign = 'center';
  g.fillText('▶', W / 2, y - 12); g.textAlign = 'left';

  y += 34;
  g.fillStyle = MUTE; g.font = '20px sans-serif';
  g.fillText('Dep ' + (depHHMM || '—') + ' IST', pad, y);
  g.textAlign = 'right';
  /* every stop of this service is in India (Rupaidiha too) — India time (D3-11) */
  if (r.arrTime) g.fillText('Arr ' + r.arrTime + ' IST' + (r.dayOffset ? ' (+' + r.dayOffset + 'd)' : ''), W - pad, y);
  g.textAlign = 'center'; g.fillStyle = INK;
  g.fillText(fmtDate(b.date) + '  ·  ' + (r.busName || '—') + '  (' + (r.busNo || '') + ')', W / 2, y);
  g.textAlign = 'left';

  /* Passenger name */
  y += 60;
  g.strokeStyle = LINE; g.lineWidth = 1;
  g.beginPath(); g.moveTo(pad, y - 24); g.lineTo(W - pad, y - 24); g.stroke();
  g.fillStyle = MUTE; g.font = '16px sans-serif';
  g.fillText('यात्री  ·  PASSENGER', pad, y);
  var primary = (b.passengers && b.passengers[0]) || {};
  g.fillStyle = NAVY; g.font = 'bold 34px sans-serif';
  g.fillText(String(primary.name || '').toUpperCase(), pad, y + 40);
  if ((b.passengers || []).length > 1) {
    g.fillStyle = MUTE; g.font = '17px sans-serif';
    g.fillText('+ ' + (b.passengers.length - 1) + ' more — see the list below', pad, y + 66);
  }
  g.textAlign = 'right';
  g.fillStyle = MUTE; g.font = '18px sans-serif';
  g.fillText('ID: ' + (b.contact.idType || '—') + '  ·  ' + (b.contact.idNum || '—'), W - pad, y + 40);
  g.textAlign = 'left';

  /* 4 tiles */
  y += 100;
  var tiles = [
    ['मिति · DATE',       fmtDate(b.date), fbBsDate(b.date, false)],
    ['चढ्ने · BOARDING', (depHHMM || '—') + ' IST'],
    [(b.seats && b.seats.length > 1 ? 'सिट' : 'सिट नं.'), seatLabelJoin(b.seats, r.type, b.bookingType) || '—'],
    ['भाडा · FARE',      fbMoney(b, b.total)]
  ];
  var tileW = (colW - 24) / 4, tileH = 110;
  tiles.forEach(function (t, i) {
    var tx = pad + i * (tileW + 8);
    g.fillStyle = '#F6F7FB';
    g.beginPath(); g.roundRect(tx, y, tileW, tileH, 10); g.fill();
    g.fillStyle = MUTE; g.font = '15px sans-serif';
    g.fillText(t[0], tx + 20, y + 32);
    g.fillStyle = NAVY; g.font = 'bold 28px sans-serif';
    g.fillText(String(t[1]), tx + 20, y + 72);
    if (t[2]) {   // fx5: the BS date under the AD date
      g.fillStyle = MUTE; g.font = '17px sans-serif';
      g.fillText(String(t[2]), tx + 20, y + 98);
    }
  });

  /* Boarding + Drop */
  y += tileH + 60;
  g.strokeStyle = LINE; g.beginPath(); g.moveTo(pad, y - 24); g.lineTo(W - pad, y - 24); g.stroke();
  g.fillStyle = MUTE; g.font = '15px sans-serif';
  g.fillText('चढ्ने ठाउँ  ·  PICKUP POINT', pad, y);
  g.fillText('गन्तव्य  ·  DESTINATION', pad + colW / 2 + 20, y);
  g.fillStyle = INK; g.font = 'bold 22px sans-serif';
  g.fillText(bpShort(b.boarding) || '—', pad, y + 34);
  g.fillText(bpShort(b.drop) || '—',     pad + colW / 2 + 20, y + 34);

  /* Passenger table (only if multi) */
  y += 90;
  if ((b.passengers || []).length > 1) {
    /* Group booking (Task 6): one shared name → one summary row (name · N
       passengers · all seats), not the same name repeated down the table. */
    var pnames = b.passengers.map(function (p) { return String(p.name || '').trim(); });
    var isGroup = (new Set(pnames)).size === 1 && pnames[0] !== '';
    g.fillStyle = NAVY; g.fillRect(pad, y, colW, 40);
    g.fillStyle = '#fff'; g.font = 'bold 17px sans-serif';
    g.fillText('SEAT', pad + 20, y + 26);
    g.fillText('यात्री · NAME', pad + 140, y + 26);
    if (!isGroup) { g.fillText('AGE', pad + 700, y + 26); g.fillText('GENDER', pad + 820, y + 26); }
    y += 40;
    if (isGroup) {
      g.fillStyle = '#F6F7FB'; g.fillRect(pad, y, colW, 38);
      g.fillStyle = INK; g.font = 'bold 18px sans-serif';
      g.fillText(pnames[0] + '  ·  ' + b.passengers.length + ' passengers · ' + seatLabelJoin(b.seats, r.type, b.bookingType)
        + (b.farePerSeat ? '  ·  ' + b.passengers.length + ' × ' + fbMoney(b, b.farePerSeat) : ''), pad + 20, y + 26);
      y += 38;
    } else {
      b.passengers.forEach(function (p, i) {
        if (i % 2 === 0) { g.fillStyle = '#F6F7FB'; g.fillRect(pad, y, colW, 38); }
        g.fillStyle = INK; g.font = 'bold 18px monospace';
        g.fillText((p.seat ? seatLabel(p.seat, r.type, b.bookingType) : '—') + (b.ret ? ' / ' + seatLabel((b.ret.seats || [])[i] || '', routeById(b.ret.routeId) && routeById(b.ret.routeId).type, b.ret.bookingType) : ''), pad + 20, y + 26);
        g.font = '18px sans-serif';
        g.fillText(String(p.name || ''), pad + 140, y + 26);
        g.fillText(String(p.age  || ''), pad + 700, y + 26);
        g.fillText(String(p.gender || ''), pad + 820, y + 26);
        y += 38;
      });
    }
    y += 20;
  }

  /* QR + offices */
  y += 40;
  g.strokeStyle = LINE; g.beginPath(); g.moveTo(pad, y - 24); g.lineTo(W - pad, y - 24); g.stroke();
  /* The keyed verify page when the server sent it (D6-18) — the same QR the
     server PNG carries — else the website. */
  try {
    var qrUrl = await makeQR(b.verifyUrl || 'https://shreehariglobal.in/', 300);
    if (qrUrl) {
      await new Promise(function (res) {
        var img = new Image();
        img.onload = function () { g.drawImage(img, pad, y, 220, 220); res(); };
        img.onerror = res; img.src = qrUrl;
      });
    }
  } catch (e) {}
  g.fillStyle = MUTE; g.font = '16px sans-serif'; g.textAlign = 'center';
  g.fillText(b.verifyUrl ? 'Scan to verify this ticket' : 'Scan to visit  ·  shreehariglobal.in', pad + 110, y + 244);
  g.textAlign = 'left';

  var infoX = pad + 260;
  g.fillStyle = NAVY; g.font = 'bold 20px sans-serif';
  g.fillText('सम्पर्क  ·  OFFICE CONTACTS', infoX, y + 24);
  var offices = ((window.SHG_BOOT && Array.isArray(SHG_BOOT.help)) ? SHG_BOOT.help : [])   /* one contact list, from the server (4 Oct 2026) */;
  g.fillStyle = INK; g.font = '18px sans-serif';
  offices.forEach(function (o, i) {
    var ox = infoX + (i % 2) * ((W - pad - infoX) / 2);
    var oy = y + 60 + Math.floor(i / 2) * 32;
    g.font = 'bold 18px sans-serif'; g.fillText(o[0] + ':', ox, oy);
    g.font = '18px sans-serif';      g.fillText(o[1], ox + 130, oy);
  });
  g.fillStyle = MUTE; g.font = '15px sans-serif';
  if (_coAddr()) g.fillText('Head Office: ' + _coAddr(), infoX, y + 156);
  g.fillStyle = INK; g.font = '16px sans-serif';
  g.fillText('Your contact: ' + fbContact(b), infoX, y + 188);
  if (b.agentCode) {
    var ag = (DB.agents || []).find(function (a) { return a.code === b.agentCode; });
    g.fillStyle = ORANGE; g.font = 'bold 17px sans-serif';
    g.fillText('Booked via Agent: ' + b.agentCode + (ag ? '  (' + ag.name + ')' : ''), infoX, y + 214);
  }

  /* Footer */
  y = H - 120;
  g.strokeStyle = LINE; g.beginPath(); g.moveTo(pad, y - 20); g.lineTo(W - pad, y - 20); g.stroke();
  g.fillStyle = MUTE; g.font = '15px sans-serif'; g.textAlign = 'center';
  g.fillText('कृपया बोर्डिङ समयभन्दा ३० मिनेट अगाडि पुग्नुहोस्  ·  Reach the boarding point 30 min early.', W / 2, y + 4);
  g.fillText('भारत–नेपाल सीमामा मान्य सरकारी फोटो ID राख्नुहोस्  ·  Carry a valid photo ID at the border.', W / 2, y + 26);
  g.fillStyle = NAVY; g.font = 'bold 18px sans-serif';
  g.fillText('धन्यवाद  ·  Thank you for travelling with ' + _coName(), W / 2, y + 62);
  g.textAlign = 'left';

  return cv;
}
/* Server PNG first (5 Sep 2026): ONE centralized HD ticket image for
   customer, agent and counter — rendered by Ticket::pngPath() so WhatsApp,
   the download button and the future auto-send all ship the same design.
   The session (owner / staff) authorizes the keyless URL; if the server
   says no, the old client canvas still draws a fallback. */
/* Post a message to the service worker, if there is one. Silent no-op
   when the SW is absent (first visit, private window, unsupported). */
function swMsg(msg) {
  try {
    if (navigator.serviceWorker && navigator.serviceWorker.controller) {
      navigator.serviceWorker.controller.postMessage(msg);
      return true;
    }
  } catch (e) {}
  return false;
}
window.swMsg = swMsg;

/* Ask the worker to keep this ticket for offline use.
   Only ever called for a CONFIRMED booking: a pending one has no ticket to
   show, and caching it would hand the passenger an image that says
   "pending" at the border long after it was approved. */
/* 8 Oct 2026 (D6-03): the ticket key (b.dlKey, from the keyed ticketUrl the
   server sends) rides on every ticket fetch, so the server PNG / PDF and the
   offline border copy work for a guest, a relative's booking and the next
   day — not only while a signed-in session lasts. sw.js already accepts k
   and strips it from the cache key. */
function dlKeyQs(b) {
  return (b && b.dlKey) ? '&k=' + encodeURIComponent(b.dlKey) : '';
}
function cacheTicketOffline(b) {
  if (!b || !b.id || b.status !== 'confirmed') return;
  swMsg({ type: 'shg-cache-ticket', pnr: b.id, k: b.dlKey || '' });
}
window.cacheTicketOffline = cacheTicketOffline;

function serverTicketPngBlob(b) {
  return fetch('/download-ticket.php?pnr=' + encodeURIComponent(b.id) + '&img=1&view=1' + dlKeyQs(b), {
    credentials: 'same-origin', redirect: 'error'
  }).then(function (r) {
    if (!r.ok || (r.headers.get('content-type') || '').indexOf('image/png') !== 0) throw new Error('no png');
    return r.blob();
  });
}
/* The server's A4 PDF (download-ticket.php without img), as a Blob. */
function serverTicketPdfBlob(b) {
  return fetch('/download-ticket.php?pnr=' + encodeURIComponent(b.id) + dlKeyQs(b), {
    credentials: 'same-origin', redirect: 'error'
  }).then(function (r) {
    if (!r.ok || (r.headers.get('content-type') || '').indexOf('application/pdf') !== 0) throw new Error('no pdf');
    return r.blob();
  });
}
function downloadTicketImage(b) {
  serverTicketPngBlob(b).then(function (blob) {
    const a = document.createElement('a');
    a.download = 'SHG-Ticket-' + b.id + '.png';
    a.href = URL.createObjectURL(blob);
    a.click();
    setTimeout(function () { URL.revokeObjectURL(a.href); }, 30000);
  }).catch(function () {
    // Old client-side canvas as the offline / refused fallback.
    buildTicketCanvas(b).then(cv => {
      const a = document.createElement('a');
      a.download = 'SHG-Ticket-' + b.id + '.jpg';
      a.href = cv.toDataURL('image/jpeg', 0.92);
      a.click();
    }).catch(() => toast('Could not generate ticket image — try the PDF instead.'));
  });
}
async function shareTicket(b) {
  const r = routeById(b.routeId) || {};
  const text = 'S Hari Global Pvt Ltd — E-Ticket ' + b.id + '\n'
    + (r.from || '') + ' → ' + (r.to || '') + ' · ' + fmtDate(b.date) + ' · Seats ' + seatLabelJoin(b.seats, r.type, b.bookingType) + '\n'
    + (b.ticketPage || (location.origin + location.pathname + '#/my?pnr=' + encodeURIComponent(b.id)));   // tix1: #/trip/ opens only on the buyer's own phone
  try {
    let shareData = { title: 'S Hari Global E-Ticket', text: text };
    if (navigator.canShare) {
      // Server PNG first; the local canvas only if the server refuses.
      let blob = null;
      try { blob = await serverTicketPngBlob(b); } catch (e2) {}
      if (!blob && typeof buildTicketCanvas === 'function') {
        const cv = await buildTicketCanvas(b);
        blob = await new Promise(res => cv.toBlob(res, 'image/png'));
      }
      if (blob) {
        const file = new File([blob], 'SHG-Ticket-' + b.id + '.png', { type: 'image/png' });
        if (navigator.canShare({ files: [file] })) shareData.files = [file];
      }
    }
    await navigator.share(shareData);
  } catch (e) {
    if (e && e.name !== 'AbortError') toast('Sharing was cancelled or is not available on this device.');
  }
}

/* --- ticket helpers ---
   The passenger's SELECTED boarding point IS the ticket's origin. Reading
   this from b.boarding (parseBP → the town name) — not from the route's
   endpoint city — means the ticket says "EMLI BHUPAL → RUPAIDIHA" when
   they picked Emli Bhupal, not the route's default "SURAT". Every downstream
   text on the ticket reads through these helpers so nothing can drift.

   Labels are bilingual Nepali·English (Rule 3: dual-label format).
   NotoSansDevanagari.ttf is lazy-loaded into jsPDF for Devanagari rendering
   (Rule 4). If font loading fails, labels fall back to romanized Nepali
   "Yatri", "Bhada" etc. so they still print correctly (Rule 5: no mojibake).
   Place names, person names, ID types stay in Roman (Rule 2). */
function _boardName(b, r) {
  var raw = b && b.boarding ? bpShort(b.boarding) : '';
  var name = raw ? String(raw).split(' · ')[0].trim() : '';
  return name || (r && r.from) || '';
}
function _boardTimeHHMM(b, r) {
  if (b && b.boarding) {
    var p = parseBP(b.boarding);
    if (p && p.time) return p.time;
  }
  return (r && r.depTime) || '';
}
function _dropName(b, r) {
  var raw = b && b.drop ? bpShort(b.drop) : '';
  var name = raw ? String(raw).split(' · ')[0].trim() : '';
  return name || (r && r.to) || '';
}

async function downloadTicketPDF(b) {
  /* Server PDF first (24 Sep 2026). The server shapes Nepali with HarfBuzz
     (includes/devshape.php); jsPDF cannot, and printed यात्‌रा, मति, सटि.
     Same access rule as the PNG (the booking's own signed-in customer, or
     staff); when the server says no, or we are offline, the jsPDF drawing
     below is the fallback. */
  try {
    var pdfBlob = await serverTicketPdfBlob(b);
    var pa = document.createElement('a');
    pa.download = 'SHG-Ticket-' + b.id + '.pdf';
    pa.href = URL.createObjectURL(pdfBlob);
    pa.click();
    setTimeout(function () { URL.revokeObjectURL(pa.href); }, 30000);
    return;
  } catch (e) { /* refused / offline: draw it here */ }
  if (!(await waitForJsPDF($('#pdfBtn')))) return;
  toast('Preparing your ticket…');
  const r = routeById(b.routeId) || {};
  const rr = b.ret ? (routeById(b.ret.routeId) || {}) : null;
  const doc = new window.jspdf.jsPDF({ unit: 'pt', format: 'a4' });
  /* No Devanagari font here any more (24 Sep 2026): jsPDF draws its glyphs
     unshaped (यात्‌रा, मति), so the fallback prints the Roman labels, and
     every string goes through pdfSafe() on its way to the page. Saves the
     647 KB font download too. */
  var hasDev = false;
  (function (orig) {
    doc.text = function (t, x, y, o, tf) { return orig.call(this, pdfSafe(t), x, y, o, tf); };
  })(doc.text);
  const W = 595.28, PH = 841.89;
  /* #logoNav used to carry a 52KB base64 blob purely so this check could
     require a data: URI. It now points at /assets/img/logo.png — the same
     file the page already preloads and the SW precaches — which keeps 52KB
     out of every no-store HTML load. So test for a DECODED image instead of
     a data: URI, and hand jsPDF the element (same-origin, so rasterising it
     never taints the canvas). naturalWidth is 0 until it decodes; a
     display:none <img> still decodes, but this guard keeps a cold cache
     from drawing a blank box. */
  const logo = document.getElementById('logoNav');
  const logoOk = !!(logo && logo.src && logo.complete && logo.naturalWidth > 0);
  const logoAsp = logoOk && logo.naturalHeight ? (logo.naturalWidth / logo.naturalHeight) : 1.37;

  /* GOLD TICKET (9 Oct 2026, owner): ivory paper, navy -> royal header in a
     gold-foil double rule, the emblem on a gold seal, a mantra strip on top,
     the payment QR beside the verify QR (tkGoldPay, 07-checkout.js - the
     same rule as the screen) and the blessing above the footer. jsPDF has no
     Devanagari shaping, so the mantra / blessing print in Roman here. */
  const NAVY = [10, 42, 143], ROYAL = [26, 68, 200], MAROON = [194, 84, 10],   // logo colours (16 Oct 2026)
    GOLD_DEEP = [138, 106, 31], GOLD = [201, 162, 39],
    GOLD_LIGHT = [243, 222, 138], CREAM = [255, 248, 231], ORANGE = GOLD_DEEP, INK = [26, 26, 46], MUTE = [107, 94, 69], LINE = [221, 201, 140];
  const fill = function (c) { doc.setFillColor(c[0], c[1], c[2]); };
  const draw = function (c) { doc.setDrawColor(c[0], c[1], c[2]); };

  /* ivory paper + a faint mandala watermark + the gold double frame */
  fill(CREAM); doc.rect(0, 0, W, PH, 'F');
  /* a faint watermark: very light gold, at low opacity where jsPDF allows it */
  var gsOk = false;
  try { if (doc.GState && doc.setGState) { doc.setGState(new doc.GState({ opacity: 0.35, 'stroke-opacity': 0.35 })); gsOk = true; } } catch (e) {}
  doc.setDrawColor(226, 204, 140); doc.setLineWidth(0.35);
  (function (cx, cy) {
    for (var mr = 30; mr <= 150; mr += 30) doc.circle(cx, cy, mr, 'S');
    for (var mi = 0; mi < 12; mi++) {
      var ma = mi * Math.PI / 6;
      doc.circle(cx + Math.sin(ma) * 105, cy - Math.cos(ma) * 105, 16, 'S');
      doc.circle(cx + Math.sin(ma) * 60, cy - Math.cos(ma) * 60, 8, 'S');
    }
  })(W / 2, 420);
  if (gsOk) { try { doc.setGState(new doc.GState({ opacity: 1, 'stroke-opacity': 1 })); } catch (e) {} }
  draw(GOLD); doc.setLineWidth(1.6); doc.rect(12, 12, W - 24, PH - 24, 'S');
  draw(GOLD_DEEP); doc.setLineWidth(0.5); doc.rect(17, 17, W - 34, PH - 34, 'S');
  [[12, 12, 1, 1], [W - 12, 12, -1, 1], [12, PH - 12, 1, -1], [W - 12, PH - 12, -1, -1]].forEach(function (k) {
    draw(GOLD_DEEP); doc.setLineWidth(1.2);
    doc.line(k[0] + k[2] * 8, k[1] + k[3] * 8, k[0] + k[2] * 30, k[1] + k[3] * 8);
    doc.line(k[0] + k[2] * 8, k[1] + k[3] * 8, k[0] + k[2] * 8, k[1] + k[3] * 30);
    fill(GOLD_LIGHT); doc.circle(k[0] + k[2] * 8, k[1] + k[3] * 8, 2.6, 'FD');
  });

  /* mantra strip (maroon, gold text) */
  fill(MAROON); doc.rect(0, 0, W, 16, 'F');
  fill(GOLD); doc.rect(0, 16, W, 0.8, 'F');
  doc.setFont('helvetica', 'bold'); doc.setFontSize(7.5); doc.setTextColor(GOLD_LIGHT[0], GOLD_LIGHT[1], GOLD_LIGHT[2]);
  /* mp1 tk (25 Nov 2026): the clean ticket (ticket_clean_v2_on) keeps the strip but drops the mantra words */
  var tkClean = !!(window.SHG_BOOT && SHG_BOOT.settings && SHG_BOOT.settings.ticket_clean_v2_on !== false);
  if (!tkClean) doc.text('*  Om Shri Ganeshaya Namah  ·  Om Namo Narayanaya  ·  Jai Shri Ram  ·  Jai Ambe  *', W / 2, 10.8, { align: 'center' });

  /* header: navy -> royal (drawn as thin slices; jsPDF has no gradient fill) */
  for (var gi = 0; gi < 60; gi++) {
    var gt = gi / 59;
    doc.setFillColor(Math.round(NAVY[0] + (ROYAL[0] - NAVY[0]) * gt), Math.round(NAVY[1] + (ROYAL[1] - NAVY[1]) * gt), Math.round(NAVY[2] + (ROYAL[2] - NAVY[2]) * gt));
    doc.rect(gi * W / 60, 16.8, W / 60 + 0.6, 79.2, 'F');
  }
  /* the gold-foil double rule */
  fill(GOLD); doc.rect(0, 96, W, 1.6, 'F');
  fill(NAVY); doc.rect(0, 97.6, W, 0.8, 'F');
  fill(GOLD_LIGHT); doc.rect(0, 98.4, W, 0.6, 'F');

  /* the emblem on an embossed gold seal (#logoNav is the transparent emblem) */
  var hx = 24;
  if (logoOk) {
    const lh = 38, lw = Math.min(80, lh * logoAsp), lh2 = lw / logoAsp;
    const sx = 22, sy = 57, sw = lw + 22, sh = lh2 + 14;
    fill(GOLD_DEEP); doc.roundedRect(sx - 3, sy - sh / 2 - 3, sw + 6, sh + 6, (sh + 6) / 2, (sh + 6) / 2, 'F');
    fill(GOLD_LIGHT); doc.roundedRect(sx - 1.6, sy - sh / 2 - 1.6, sw + 3.2, sh + 3.2, (sh + 3.2) / 2, (sh + 3.2) / 2, 'F');
    fill(GOLD); doc.roundedRect(sx - 0.6, sy - sh / 2 - 0.6, sw + 1.2, sh + 1.2, (sh + 1.2) / 2, (sh + 1.2) / 2, 'F');
    fill(CREAM); doc.roundedRect(sx + 1, sy - sh / 2 + 1, sw - 2, sh - 2, (sh - 2) / 2, (sh - 2) / 2, 'F');
    try { doc.addImage(logo, 'PNG', sx + 11, sy - lh2 / 2, lw, lh2); hx = sx + sw + 14; } catch (e) {}
  }

  doc.setTextColor(GOLD_LIGHT[0], GOLD_LIGHT[1], GOLD_LIGHT[2]);
  doc.setFont('helvetica', 'bold'); doc.setFontSize(17);
  doc.text(pdfSafe(_coName()).toUpperCase(), hx, 46);
  doc.setFont('helvetica', 'normal'); doc.setFontSize(8.5);
  doc.setTextColor(200, 210, 230);
  _dt(doc, hasDev, hx, 61,'भारत–नेपाल बस सेवा  ·  India–Nepal Bus Service', 'Bharat-Nepal Bus Sewa  ·  India-Nepal Bus Service');
  if (companyRegLine()) {
    doc.text(pdfSafe(companyRegLine()), hx, 74);
  }

  /* PNR block on the right, airline-style */
  doc.setFont('helvetica', 'bold'); doc.setFontSize(10);
  doc.setTextColor(GOLD_LIGHT[0], GOLD_LIGHT[1], GOLD_LIGHT[2]);
  _dt(doc, hasDev, W - 24, 36,'यात्रा टिकट · BOARDING PASS', 'YATRA TICKET / BOARDING PASS', { align: 'right' });
  doc.setFont('courier', 'bold'); doc.setFontSize(16);
  doc.setTextColor(255, 255, 255);
  doc.text(String(b.id || ''), W - 24, 58, { align: 'right' });
  /* the direction's one flag beside the PNR (fx5, fbFlagOrder - both flags,
     the side the bus leaves from first, only while ticket_clean_v2_on is off) */
  try {
    var pdfFl = await _flagImgs();
    var pOrder = fbFlagOrder(pdfFl, b, r);
    var pfx = W - 24 - doc.getTextWidth(String(b.id || '')) - 8;
    for (var pi = pOrder.length - 1; pi >= 0; pi--) {
      var pim = pOrder[pi]; if (!pim) continue;
      var pfh = 12, pfw = pfh * pim.naturalWidth / (pim.naturalHeight || 1);
      pfx -= pfw; doc.addImage(pim, 'PNG', pfx, 47, pfw, pfh); pfx -= 4;
    }
  } catch (e) {}
  doc.setFont('helvetica', 'normal'); doc.setFontSize(8);
  doc.setTextColor(200, 210, 230);
  doc.text('Issued ' + new Date().toLocaleDateString('en-IN'), W - 24, 76, { align: 'right' });

  /* Payment status band (green paid / orange cash or balance due / red
     pending) — the same rule as the image (fbPayBand, D6-02). */
  var pb = fbPayBand(b);
  /* fx5: romanised Nepali + English (pb.pdf), e.g. BASMA TIRNE · PAY ON BOARDING */
  var band = pb.pdf || (pb.kind === 'pending' ? 'PAYMENT PENDING  ·  Not valid for travel until approved' : pb.text);
  var bandBg = pb.kind === 'paid' ? [14, 122, 66] : (pb.kind === 'pending' ? [176, 42, 42] : [196, 106, 0]);
  doc.setFillColor(bandBg[0], bandBg[1], bandBg[2]);
  doc.rect(0, 99, W, 18, 'F');
  doc.setTextColor(255, 255, 255); doc.setFont('helvetica', 'bold');
  var bandPt = 9;
  doc.setFontSize(bandPt);
  while (bandPt > 6.5 && doc.getTextWidth(pdfSafe(band)) > W - 48) { bandPt -= 0.5; doc.setFontSize(bandPt); }
  doc.text(band, W / 2, 111, { align: 'center' });

  /* ROUTE — big airline-style: BOARDING CITY (selected) → DROP CITY.
     THIS is the "selected city sync" fix: we no longer print r.from
     unconditionally. */
  var boardCity = _boardName(b, r).toUpperCase();
  var dropCity  = _dropName(b, r).toUpperCase();
  var depHHMM   = _boardTimeHHMM(b, r);

  var y = 148;
  doc.setTextColor(NAVY[0], NAVY[1], NAVY[2]);
  doc.setFont('helvetica', 'bold'); doc.setFontSize(24);
  doc.text(boardCity, 40, y);
  doc.text(dropCity,  W - 40, y, { align: 'right' });

  var fromW2 = doc.getTextWidth(boardCity);
  var toW2   = doc.getTextWidth(dropCity);
  doc.setDrawColor(ORANGE[0], ORANGE[1], ORANGE[2]); doc.setLineWidth(1.4);
  doc.setLineDashPattern([3, 3], 0);
  doc.line(48 + fromW2, y - 7, W - 48 - toW2, y - 7);
  doc.setLineDashPattern([], 0);

  /* Small "airplane" style arrow over the dashes */
  doc.setFont('helvetica', 'bold'); doc.setFontSize(11);
  doc.setTextColor(ORANGE[0], ORANGE[1], ORANGE[2]);
  doc.text('▶', W / 2, y - 3, { align: 'center' });

  /* Sub-line: departure time + travel date + coach */
  doc.setFont('helvetica', 'normal'); doc.setFontSize(9);
  doc.setTextColor(MUTE[0], MUTE[1], MUTE[2]);
  doc.text('Dep ' + (depHHMM || '—') + ' IST', 40, y + 16);
  if (r.arrTime) {
    doc.text('Arr ' + r.arrTime + ' IST' + (r.dayOffset ? ' (+' + r.dayOffset + 'd)' : ''), W - 40, y + 16, { align: 'right' });
  }
  doc.setTextColor(INK[0], INK[1], INK[2]);
  doc.text(fmtDate(b.date) + '  ·  ' + (r.busName || '—') + '  (' + (r.busNo || '') + ')', W / 2, y + 16, { align: 'center' });

  /* PASSENGER name, big */
  y += 46;
  doc.setDrawColor(LINE[0], LINE[1], LINE[2]); doc.setLineWidth(0.5);
  doc.line(40, y - 12, W - 40, y - 12);
  doc.setFont('helvetica', 'normal'); doc.setFontSize(7.5);
  doc.setTextColor(MUTE[0], MUTE[1], MUTE[2]);
  _dt(doc, hasDev, 40, y, 'यात्री  ·  PASSENGER', 'YATRI  ·  PASSENGER');
  var primaryPax = (b.passengers && b.passengers[0]) || {};
  doc.setFont('helvetica', 'bold'); doc.setFontSize(15);
  doc.setTextColor(NAVY[0], NAVY[1], NAVY[2]);
  doc.text(String(primaryPax.name || '').toUpperCase(), 40, y + 16);
  if ((b.passengers || []).length > 1) {
    doc.setFont('helvetica', 'normal'); doc.setFontSize(8);
    doc.setTextColor(MUTE[0], MUTE[1], MUTE[2]);
    doc.text('+ ' + (b.passengers.length - 1) + ' more — see the list below', 40, y + 30);
  }
  doc.setFont('helvetica', 'normal'); doc.setFontSize(8);
  doc.setTextColor(MUTE[0], MUTE[1], MUTE[2]);
  doc.text('ID: ' + (b.contact.idType || '—') + '  ·  ' + (b.contact.idNum || '—'), W - 40, y + 16, { align: 'right' });

  /* 4-tile info strip: MITI / CHADNE / SEAT / BHADA */
  y += 50;
  var tiles = [
    [hasDev ? 'मिति · DATE' : 'MITI · DATE',               fmtDate(b.date), fbBsDate(b.date, !hasDev)],
    [hasDev ? 'चढ्ने · BOARDING' : 'CHADNE · BOARDING',     (depHHMM || '—') + ' IST'],
    [hasDev ? (b.seats && b.seats.length > 1 ? 'सिट' : 'सिट नं.') : (b.seats && b.seats.length > 1 ? 'SEATS' : 'SEAT'), seatLabelJoin(b.seats, r.type, b.bookingType) || '—'],
    [hasDev ? 'भाडा · FARE' : 'BHADA · FARE',              fbMoney(b, b.total)]
  ];
  var tileW = (W - 80) / 4, tileH = 46, tileGap = 2;
  tiles.forEach(function (t, i) {
    var tx = 40 + i * tileW;
    doc.setFillColor(255, 253, 246); draw(GOLD); doc.setLineWidth(0.6);
    doc.roundedRect(tx + tileGap, y, tileW - tileGap * 2, tileH, 5, 5, 'FD');
    doc.setFontSize(6.8);
    doc.setTextColor(MAROON[0], MAROON[1], MAROON[2]);
    if (hasDev) { doc.setFont('NotoSansDevanagari', 'normal'); } else { doc.setFont('helvetica', 'normal'); }
    doc.text(t[0], tx + 10, y + 14);
    doc.setFont('helvetica', 'bold'); doc.setFontSize(11);
    doc.setTextColor(NAVY[0], NAVY[1], NAVY[2]);
    /* shrink to fit */
    var size = 12;
    while (size > 7.5 && doc.getTextWidth(String(t[1])) > tileW - 20) { size -= 0.5; doc.setFontSize(size); }
    doc.text(String(t[1]), tx + 10, y + 32);
    if (t[2]) {   // fx5: the BS date under the AD date (romanised here)
      doc.setFont('helvetica', 'normal'); doc.setFontSize(6.8);
      doc.setTextColor(MUTE[0], MUTE[1], MUTE[2]);
      doc.text(String(t[2]), tx + 10, y + 42);
    }
  });

  /* BOARDING / DROP full details (with time) — the passenger's exact pickup */
  y += tileH + 24;
  doc.setDrawColor(LINE[0], LINE[1], LINE[2]); doc.setLineWidth(0.5);
  doc.line(40, y - 12, W - 40, y - 12);
  doc.setFont('helvetica', 'normal'); doc.setFontSize(7.5);
  doc.setTextColor(MUTE[0], MUTE[1], MUTE[2]);
  _dt(doc, hasDev, 40, y, 'चढ्ने ठाउँ  ·  PICKUP POINT', 'CHADNE THAUN  ·  PICKUP POINT');
  _dt(doc, hasDev, W / 2 + 10, y, 'गन्तव्य  ·  DESTINATION', 'GANTAVYA  ·  DESTINATION');
  doc.setFont('helvetica', 'bold'); doc.setFontSize(10.5);
  doc.setTextColor(INK[0], INK[1], INK[2]);
  doc.text(bpShort(b.boarding) || '—', 40, y + 15, { maxWidth: (W - 80) / 2 - 10 });
  doc.text(bpShort(b.drop) || '—',     W / 2 + 10, y + 15, { maxWidth: (W - 80) / 2 - 10 });

  /* Passenger table — only if more than one, keeps the ticket lean */
  if ((b.passengers || []).length > 1) {
    /* Group booking (Task 6): one shared name → one summary row. */
    var jpn = b.passengers.map(function (p) { return String(p.name || '').trim(); });
    var jGroup = (new Set(jpn)).size === 1 && jpn[0] !== '';
    y += 40;
    doc.setFillColor(NAVY[0], NAVY[1], NAVY[2]);
    doc.rect(40, y, W - 80, 18, 'F');
    doc.setTextColor(255, 255, 255); doc.setFont('helvetica', 'bold'); doc.setFontSize(8.5);
    doc.text('SEAT',     50,  y + 12);
    if (hasDev) { doc.setFont('NotoSansDevanagari', 'normal'); doc.text('यात्री · NAME', 110, y + 12); doc.setFont('helvetica', 'bold'); }
    else doc.text('YATRI · NAME', 110, y + 12);
    if (!jGroup) { doc.text('AGE', 360, y + 12); doc.text('GENDER',  420, y + 12); }
    y += 18;
    if (jGroup) {
      doc.setFillColor(251, 243, 222); doc.rect(40, y, W - 80, 18, 'F');
      doc.setTextColor(INK[0], INK[1], INK[2]); doc.setFont('helvetica', 'bold'); doc.setFontSize(9);
      doc.text(jpn[0] + '  ·  ' + b.passengers.length + ' passengers · ' + seatLabelJoin(b.seats, r.type, b.bookingType)
        + (b.farePerSeat ? '  ·  ' + b.passengers.length + ' x ' + fbMoney(b, b.farePerSeat) : ''), 50, y + 12, { maxWidth: W - 100 });
      y += 18;
    } else {
      b.passengers.forEach(function (p, i) {
        if (i % 2 === 0) { doc.setFillColor(251, 243, 222); doc.rect(40, y, W - 80, 18, 'F'); }
        doc.setTextColor(INK[0], INK[1], INK[2]); doc.setFont('courier', 'bold'); doc.setFontSize(9);
        doc.text((p.seat ? seatLabel(p.seat, r.type, b.bookingType) : '—') + (b.ret ? ' / ' + seatLabel((b.ret.seats || [])[i] || '', rr.type, b.ret.bookingType) : ''), 50, y + 12);
        doc.setFont('helvetica', 'normal'); doc.setFontSize(9);
        doc.text(String(p.name || ''), 110, y + 12);
        doc.text(String(p.age  || ''), 360, y + 12);
        doc.text(String(p.gender || ''), 420, y + 12);
        y += 18;
      });
    }
  }

  /* Return leg (compact one-liner, only if present) */
  if (b.ret && rr) {
    y += 20;
    doc.setFont('helvetica', 'bold'); doc.setFontSize(9);
    doc.setTextColor(ORANGE[0], ORANGE[1], ORANGE[2]);
    doc.text('↩ RETURN', 40, y);
    doc.setFont('helvetica', 'normal'); doc.setFontSize(9);
    doc.setTextColor(INK[0], INK[1], INK[2]);
    var retLine = _boardName(b.ret, rr).toUpperCase() + ' → ' + _dropName(b.ret, rr).toUpperCase()
      + '  ·  ' + fmtDate(b.ret.date) + (fbBsDate(b.ret.date, true) ? ' (' + fbBsDate(b.ret.date, true) + ')' : '') + '  ·  Seats ' + seatLabelJoin(b.ret.seats, rr.type, b.ret.bookingType);
    doc.text(retLine, 90, y);
  }

  /* QR + support block. Website QR is PERMANENT — always shreehariglobal.in */
  /* perforated tear line, then the QR stub: verify QR + PAYMENT QR side by
     side (gold ticket, 9 Oct 2026 - the payment QR is on every ticket) */
  y += 40;
  draw(GOLD_DEEP); doc.setLineWidth(0.8);
  doc.setLineDashPattern([4, 3], 0); doc.line(32, y - 16, W - 32, y - 16); doc.setLineDashPattern([], 0);
  fill(CREAM); draw(GOLD); doc.setLineWidth(0.8);
  doc.circle(17, y - 16, 7, 'FD'); doc.circle(W - 17, y - 16, 7, 'FD');

  var qrY = y;
  var qrCard = function (x, cap, sub) {
    fill([255, 253, 246]); draw(GOLD); doc.setLineWidth(1);
    doc.roundedRect(x, qrY - 4, 112, 142, 8, 8, 'FD');
    draw(GOLD_DEEP); doc.setLineWidth(0.4); doc.roundedRect(x + 3, qrY - 1, 106, 136, 6, 6, 'S');
    doc.setFont('helvetica', 'bold'); doc.setFontSize(7.6); doc.setTextColor(NAVY[0], NAVY[1], NAVY[2]);
    doc.text(cap, x + 56, qrY + 116, { align: 'center', maxWidth: 104 });
    if (sub) { doc.setFont('helvetica', 'normal'); doc.setFontSize(6.6); doc.setTextColor(MUTE[0], MUTE[1], MUTE[2]); doc.text(sub, x + 56, qrY + 126, { align: 'center', maxWidth: 104 }); }
  };
  qrCard(40, b.verifyUrl ? 'SCAN TO VERIFY' : 'SCAN TO VISIT', b.verifyUrl ? 'Show at boarding' : 'shreehariglobal.in');
  try {
    var webQr = await makeQR(b.verifyUrl || 'https://shreehariglobal.in/', 240);
    if (webQr) doc.addImage(webQr, 'PNG', 51, qrY + 6, 90, 90);
  } catch (e) {}
  var gpay = (typeof tkGoldPay === 'function') ? tkGoldPay(b) : null;
  if (gpay) {
    var gcur = b.currency || 'INR';
    /* mp4 (26 Nov 2026): the QR row's own wallet word (tkGoldPay esewaKind), never "eSewa" over a Khalti QR */
    var gkind = gpay.esewaKind || 'eSewa / Fonepay';
    var gcap = gpay.kind === 'npr' ? gkind + '  NPR ' + Number(gpay.npr || 0).toLocaleString('en-IN')
      : gpay.kind === 'due' ? 'SCAN & PAY ' + gcur + ' ' + Number(gpay.due).toLocaleString('en-IN')
      : (gpay.kind === 'office' ? 'PAY VIA OFFICE' : 'COMPANY UPI');
    /* qa1 (30 Nov 2026): the Nepal QR is a static merchant QR - its line asks for the PNR in the remarks */
    qrCard(164, gcap, gpay.kind === 'office' ? 'WhatsApp the office' : (gpay.kind === 'npr' ? (b.id ? 'Remarks: ' + b.id : (gpay.esewa ? (gkind === 'eSewa / Fonepay' ? 'eSewa' : gkind) + ' ' + gpay.esewa : 'Nepal QR')) : gpay.upi));
    try {
      /* mp1 tk (25 Nov 2026): the Nepal QR is the office's own image, drawn as it is (never re-encoded) */
      if (gpay.img) {
        var npImg = await _imgLoad(gpay.url);
        if (npImg) doc.addImage(npImg, 'PNG', 175, qrY + 6, 90, 90);
      } else {
        var payQr = await makeQR(gpay.url, 240);
        if (payQr) doc.addImage(payQr, 'PNG', 175, qrY + 6, 90, 90);
      }
    } catch (e) {}
    if (gpay.paid) {
      fill(GOLD_DEEP); doc.roundedRect(226, qrY - 12, 56, 17, 8.5, 8.5, 'F');
      fill(GOLD); doc.roundedRect(227.2, qrY - 10.8, 53.6, 14.6, 7.3, 7.3, 'F');
      doc.setFont('helvetica', 'bold'); doc.setFontSize(8.5); doc.setTextColor(NAVY[0], NAVY[1], NAVY[2]);
      doc.text('PAID', 254, qrY - 0.6, { align: 'center' });
    }
  }
  /* 25 Nov 2026 (wx1): the pickup map QR - the place the passenger chose to board
     (b.pickupMap = the printed ticket's own map link, from api/track.php). It takes
     the next free card; the contacts block moves right and goes one column wide. */
  var mapX = gpay ? 288 : 164;
  var mapOn = !!b.pickupMap && !(window.SHG_BOOT && SHG_BOOT.settings && SHG_BOOT.settings.ticket_maps_qr === false);
  if (mapOn) {
    qrCard(mapX, '', 'Open in Maps');
    doc.setFontSize(7.6); doc.setTextColor(NAVY[0], NAVY[1], NAVY[2]);
    _dt(doc, hasDev, mapX + 56, qrY + 116, 'चढ्ने ठाउँ · PICKUP MAP', 'CHADHNE THAU · PICKUP MAP', { align: 'center', maxWidth: 104 });
    try {
      var mapQr = await makeQR(String(b.pickupMap), 240);
      if (mapQr) doc.addImage(mapQr, 'PNG', mapX + 11, qrY + 6, 90, 90);
    } catch (e) {}
  }

  /* Office contacts, next to the QRs — clean 4-line block */
  var infoX = (mapOn && gpay) ? 412 : 292;
  var infoCols = infoX > 300 ? 1 : 2, infoRowH = infoCols === 1 ? 12 : 14;
  doc.setFont('helvetica', 'bold'); doc.setFontSize(9);
  doc.setTextColor(NAVY[0], NAVY[1], NAVY[2]);
  _dt(doc, hasDev, infoX, qrY + 10, 'सम्पर्क  ·  OFFICE CONTACTS', 'SAMPARK  ·  OFFICE CONTACTS');
  doc.setFont('helvetica', 'normal'); doc.setFontSize(8.5);
  doc.setTextColor(INK[0], INK[1], INK[2]);
  var offices = ((window.SHG_BOOT && Array.isArray(SHG_BOOT.help)) ? SHG_BOOT.help : [])   /* one contact list, from the server (4 Oct 2026) */;
  offices.forEach(function (o, i) {
    var ox = infoX + (i % infoCols) * ((W - 40 - infoX) / infoCols);
    var oy = qrY + 28 + Math.floor(i / infoCols) * infoRowH;
    doc.setFontSize(8); doc.setFont('helvetica', 'bold'); doc.text(o[0] + ':', ox, oy);
    doc.setFont('helvetica', 'normal'); doc.text(o[1], ox + 58, oy);
  });
  doc.setFontSize(7.5); doc.setTextColor(MUTE[0], MUTE[1], MUTE[2]);
  var addrLines = _coAddr() ? doc.splitTextToSize(pdfSafe('Head Office: ' + _coAddr()), W - 40 - infoX) : [];
  var addrY = qrY + Math.max(66, 28 + Math.ceil(offices.length / infoCols) * infoRowH + 4);   // one column (wx1, 3 QR cards) runs longer
  if (addrLines.length) doc.text(addrLines, infoX, addrY);
  var infoY = addrY + Math.max(0, addrLines.length - 1) * 9;

  /* Agent — one clean line if applicable */
  if (b.agentCode) {
    var ag = (DB.agents || []).find(function (a) { return a.code === b.agentCode; });
    doc.setFont('helvetica', 'bold'); doc.setFontSize(8.5);
    doc.setTextColor(ORANGE[0], ORANGE[1], ORANGE[2]);
    doc.text('Booked via Agent: ' + b.agentCode + (ag ? '  (' + ag.name + ')' : ''), infoX, infoY + 16, { maxWidth: W - 40 - infoX });
  }

  /* Contact number */
  doc.setFont('helvetica', 'normal'); doc.setFontSize(8);
  doc.setTextColor(MUTE[0], MUTE[1], MUTE[2]);
  doc.text('Your contact: ' + fbContact(b), infoX, infoY + (b.agentCode ? 30 : 16));

  /* Footer — clean, minimal, only essentials */
  var footY = PH - 52;
  /* the blessing (gold ticket): maroon, between two gold flourishes */
  if (!tkClean) {   /* mp1 tk: no blessing line on the clean ticket */
    doc.setFont('helvetica', 'bold'); doc.setFontSize(11); doc.setTextColor(MAROON[0], MAROON[1], MAROON[2]);
    var blessTxt = 'Shubh Yatra  ·  Surakshit Yatra  ·  Sukhad Yatra';
    doc.text(blessTxt, W / 2, footY - 18, { align: 'center' });
    var blessW = doc.getTextWidth(blessTxt) / 2 + 12;
    draw(GOLD); doc.setLineWidth(0.8);
    doc.line(W / 2 - blessW - 60, footY - 22, W / 2 - blessW, footY - 22);
    doc.line(W / 2 + blessW, footY - 22, W / 2 + blessW + 60, footY - 22);
    fill(GOLD); doc.circle(W / 2 - blessW, footY - 22, 1.8, 'F'); doc.circle(W / 2 + blessW, footY - 22, 1.8, 'F');
  }
  doc.setDrawColor(LINE[0], LINE[1], LINE[2]); doc.setLineWidth(0.5);
  doc.line(40, footY - 6, W - 40, footY - 6);
  doc.setFont('helvetica', 'normal'); doc.setFontSize(7.5);
  doc.setTextColor(MUTE[0], MUTE[1], MUTE[2]);
  _dt(doc, hasDev, W / 2, footY + 4,
    'कृपया बोर्डिङ समयभन्दा ३० मिनेट अगाडि पुग्नुहोस्  ·  Reach the boarding point 30 min early.',
    'Kripaya boarding time bhanda 30 min agadi thau ma pugnuhos  ·  Reach the boarding point 30 min early.',
    { align: 'center' });
  _dt(doc, hasDev, W / 2, footY + 14,
    'भारत–नेपाल सीमामा मान्य सरकारी फोटो ID राख्नुहोस्  ·  Carry a valid photo ID at the border.',
    'Bharat–Nepal border ma manya sarkari photo ID sathama rakhnuhos  ·  Carry a valid government photo ID at the border.',
    { align: 'center' });
  doc.setFont('helvetica', 'bold'); doc.setFontSize(8);
  doc.setTextColor(NAVY[0], NAVY[1], NAVY[2]);
  _dt(doc, hasDev, W / 2, footY + 28,
    'धन्यवाद  ·  Thank you for travelling with ' + _coName(),
    'Dhanyabad  ·  Thank you for travelling with ' + _coName(),
    { align: 'center' });

  doc.save('SHG-Ticket-' + b.id + '.pdf');
}

async function downloadTimetablePDF() {
  if (!(await waitForJsPDF(null))) return;
  toast('Preparing timetable…');
  var doc = new window.jspdf.jsPDF({ unit: 'pt', format: 'a4', orientation: 'landscape' });
  var W = 841.89, H = 595.28, mx = 40, y = 40;
  doc.setFillColor(18, 38, 78); doc.rect(0, 0, W, 60, 'F');
  doc.setTextColor(255); doc.setFontSize(18); doc.setFont('helvetica', 'bold');
  doc.text('S Hari Global Pvt Ltd — Bus Timetable', mx, 38);
  doc.setFontSize(10); doc.setFont('helvetica', 'normal');
  doc.text(pdfSafe('Surat / Gujarat ⇄ Rupaidiha · India–Nepal Border'), mx, 54);
  doc.text('Generated: ' + new Date().toLocaleDateString('en-IN'), W - mx, 38, { align: 'right' });
  y = 80;
  var routes = DB.routes.filter(function (r) { return r.active; });
  routes.forEach(function (r, ri) {
    if (y > H - 120) { doc.addPage(); y = 40; }
    doc.setFillColor(46, 95, 168); doc.rect(mx, y, W - mx * 2, 22, 'F');
    doc.setTextColor(255); doc.setFontSize(11); doc.setFont('helvetica', 'bold');
    doc.text(pdfSafe(r.busName + ' (' + r.busNo + ') — ' + r.from + ' → ' + r.to + ' · ' + r.type.toUpperCase()), mx + 8, y + 15);
    doc.text('Dep: ' + r.depTime + '  Arr: ' + r.arrTime + ' (+' + (r.dayOffset || 0) + 'd)  Duration: ' + r.duration, W - mx - 8, y + 15, { align: 'right' });
    y += 30;
    doc.setTextColor(60); doc.setFontSize(9); doc.setFont('helvetica', 'bold');
    doc.text('BOARDING POINTS (Entry)', mx + 4, y + 10);
    y += 16;
    doc.setFont('helvetica', 'normal');
    (r.boarding || []).forEach(function (bp) {
      var p = parseBP(bp);
      doc.setFillColor(ri % 2 === 0 ? 245 : 250, 248, 255); doc.rect(mx + 4, y - 2, (W - mx * 2) / 2 - 16, 14, 'F');
      doc.text(pdfSafe((p.time ? p.time + '  ' : '') + p.name + (p.landmark ? ' · ' + p.landmark : '')), mx + 8, y + 8);
      y += 16;
    });
    y -= (r.boarding || []).length * 16;
    var dx = W / 2 + 20;
    doc.setFont('helvetica', 'bold');
    doc.text('DROP POINTS (Exit)', dx, y - 6 + 10);
    y += 0;
    doc.setFont('helvetica', 'normal');
    (r.drop || []).forEach(function (bp) {
      var p = parseBP(bp);
      doc.setFillColor(255, ri % 2 === 0 ? 248 : 252, 240); doc.rect(dx, y - 2, (W - mx * 2) / 2 - 16, 14, 'F');
      doc.text(pdfSafe((p.time ? p.time + '  ' : '') + p.name + (p.landmark ? ' · ' + p.landmark : '')), dx + 4, y + 8);
      y += 16;
    });
    var maxRows = Math.max((r.boarding || []).length, (r.drop || []).length);
    y = y + (maxRows - (r.drop || []).length) * 16 + 20;
  });
  y += 10;
  doc.setFontSize(8); doc.setTextColor(120);
  doc.text('CEO: ' + (CONFIG.company.ceo || '') + '  |  ' + pdfSafe(companyRegLine()) + '  |  Contact: ' + S().phone, mx, y);
  doc.save('SHG-Bus-Timetable.pdf');
  toast('Timetable downloaded!');
}

async function downloadRouteMapPDF() {
  if (!(await waitForJsPDF(null))) return;
  toast('Preparing route map…');
  var doc = new window.jspdf.jsPDF({ unit: 'pt', format: 'a4' });
  var W = 595.28, mx = 40, y = 40;
  doc.setFillColor(18, 38, 78); doc.rect(0, 0, W, 55, 'F');
  doc.setTextColor(255); doc.setFontSize(16); doc.setFont('helvetica', 'bold');
  doc.text('S Hari Global — Route Map', mx, 35);
  doc.setFontSize(9); doc.setFont('helvetica', 'normal');
  /* Display-only corridor summary (short names — canonical stop names would overflow the line) */
  doc.text(pdfSafe('Surat → Bharuch → Vadodara → Nadiad → Ahmedabad (Nana Chiloda) → Rupaidiha'), mx, 48);
  doc.text(new Date().toLocaleDateString('en-IN'), W - mx, 35, { align: 'right' });
  y = 70;
  var paths = [
    { id: 'via_gorakhpur', label: 'Route A — Via Gorakhpur' },
    { id: 'via_bahraich', label: 'Route B — Via Bahraich' }
  ];
  paths.forEach(function (route) {
    var stops = TRACKER_PATHS[route.id];
    if (!stops) return;
    doc.setFillColor(240, 124, 31); doc.rect(mx, y, W - mx * 2, 20, 'F');
    doc.setTextColor(255); doc.setFontSize(11); doc.setFont('helvetica', 'bold');
    doc.text(route.label + ' — ' + stops.length + ' stops, ~' + stops[stops.length - 1].km + ' km', mx + 8, y + 14);
    y += 30;
    var lineX = mx + 14, dataX = mx + 32;
    stops.forEach(function (s, i) {
      var isFirst = i === 0, isLast = i === stops.length - 1, isBorder = s.flag === '🛃';
      if (i > 0) { doc.setDrawColor(180); doc.setLineWidth(1); doc.line(lineX, y - 6, lineX, y + 2); }
      if (isBorder) { doc.setFillColor(220, 50, 50); }
      else if (isFirst || isLast) { doc.setFillColor(46, 95, 168); }
      else if (s.landmark) { doc.setFillColor(240, 124, 31); }
      else { doc.setFillColor(160, 175, 200); }
      doc.circle(lineX, y + 6, isFirst || isLast || isBorder ? 5 : 3.5, 'F');
      doc.setTextColor(30); doc.setFontSize(s.landmark || isFirst || isLast || isBorder ? 10 : 8.5);
      doc.setFont('helvetica', s.landmark || isFirst || isLast || isBorder ? 'bold' : 'normal');
      var label = pdfSafe(s.name) + '  —  ' + s.km + ' km';   // tkt: Helvetica has no emoji flags, they printed as stray letters
      if (isBorder) label += '  [BORDER CHECKPOINT]';
      doc.text(label, dataX, y + 9);
      y += (s.landmark || isFirst || isLast || isBorder) ? 22 : 17;
      if (y > 780) { doc.addPage(); y = 40; }
    });
    y += 16;
  });
  doc.setFontSize(8); doc.setTextColor(120);
  doc.text('S Hari Global Pvt Ltd · ' + pdfSafe(companyRegLine()) + ' · CEO: ' + (CONFIG.company.ceo || ''), mx, y);
  doc.text('Route data from OpenStreetMap. Distances approximate.', mx, y + 12);
  doc.save('SHG-Route-Map.pdf');
  toast('Route map downloaded!');
}
