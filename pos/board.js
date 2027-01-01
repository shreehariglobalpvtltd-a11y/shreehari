/* pos/board.js - the first screen: the bus's berths for a day, like the tables of a restaurant POS (sf1, 27 Dec 2026).
   A taken berth opens its passenger; a free one is sold in the same place. Data: api/pos-seats.php. Made by pos.js with its own tools (P). */
/* pb1 (1 Jan 2027, owner: "counter wise alag alag color le fill"): one colour for each counter, the same on every screen and every day */
window.ShgDeskHue = (function () {
  var C = [['#5B6B85', '#E9EDF4'], ['#0A5FB4', '#DCEBFB'], ['#A24B00', '#FFE9D3'], ['#0B7A3B', '#DDF3E4'], ['#7A2E9E', '#F2E3FA'], ['#8A6D00', '#FFF3C4'], ['#B3261E', '#FBE3E1'], ['#00707A', '#D9F3F5'], ['#5A3E2B', '#F0E6DF'], ['#C2185B', '#FCE0EC'], ['#3949AB', '#E3E6F8'], ['#4E6B00', '#EAF3CF'], ['#37474F', '#E2E8EB']];
  var FIX = { MSA: 1, AMD: 2, SRT: 3, BRD: 4, RJT: 5, GDH: 6, HMT: 7, EMB: 8, NPJ: 9, NPJD: 10, RPD: 11, KHL: 12 };
  return function (code) { code = String(code || '').toUpperCase(); if (!code) return C[0]; if (FIX[code]) return C[FIX[code]]; for (var h = 0, i = 0; i < code.length; i++) h = (h * 31 + code.charCodeAt(i)) % 997; return C[h % 12 + 1]; };
})();
window.ShgBoard = function (P) {
  'use strict';
  const DH = window.ShgDeskHue;
  const { $, esc, cash, nice, clock, day } = P, DN = ['आइत', 'सोम', 'मंगल', 'बुध', 'बिहि', 'शुक्र', 'शनि'];
  const SRC = { online: ['🌐', 'अनलाइन · Website'], agent: ['🤝', 'एजेन्ट · Agent'], admin: ['🏢', 'S Hari Global · Admin'], counter: ['🏪', 'काउन्टर · Counter'] };
  const HUE = [['#5B6B85', '#E9EDF4'], ['#0A5FB4', '#DCEBFB'], ['#A24B00', '#FFE9D3'], ['#0B7A3B', '#DDF3E4'], ['#7A2E9E', '#F2E3FA'], ['#8A6D00', '#FFF3C4'], ['#B3261E', '#FBE3E1'], ['#00707A', '#D9F3F5'], ['#5A3E2B', '#F0E6DF']];
  const B = { date: day(), dir: 'toNepal', sid: 0, d: null, sel: [], gens: {}, view: 'seat', open: 0, err: '', tint: 'desk' };
  try { if (localStorage.getItem('sbTint') === 'place') B.tint = 'place'; } catch (e) { /* private window */ }
  /* pb1: how the money of a passenger came - बाँकी first, it is what the counter must act on */
  const how = p => p.due > 0 ? ['d', 'बाँकी'] : p.cash > 0 && p.online > 0 ? ['o', 'नगद+अन.'] : p.cash > 0 ? ['c', 'नगद'] : p.online > 0 ? ['o', 'अनलाइन'] : p.other > 0 ? ['a', 'एजेन्ट'] : ['a', '—'];
  const tintOf = (x, p) => B.tint === 'place' ? hue(x.c) : DH(p ? p.dc : '');
  let n = 0, last = 0, flash = '';
  const hue = c => HUE[c ? (c - 1) % 8 + 1 : 0], pax = id => ((B.d && B.d.pax) || []).find(p => p.id === id), seat = s => B.d && B.d.seats && B.d.seats[s];
  const key = sid => 'sb:' + B.date + ':' + B.dir + (sid ? ':' + sid : '');

  /* ---------- data ---------- */
  async function load(quiet) {
    const me = ++n, want = B.date + B.dir + B.sid; last = Date.now();
    if (!quiet) { $('sbMap').classList.add('busy'); }
    let r = null; try { r = await P.api('/api/pos-seats.php?date=' + B.date + '&dir=' + B.dir + (B.sid ? '&sid=' + B.sid : '') + (B.st !== want ? '&stops=1' : '') + (P.ownQ() ? '&' + P.ownQ() : '')); } catch (e) { r = null; }
    if (me !== n) return;
    $('sbMap').classList.remove('busy');
    if (r && r.ok && B.sid && r.data.sid !== B.sid) {      // that bus is closed: its berths and fares are not another bus's
      const had = B.sel.length; Object.assign(B, { sel: [], gens: {}, fares: [], st: '', open: 0, move: null, sid: r.data.sid }); form(); if (had) { P.fx('no'); P.say('छानेको बस अब छैन — सिट फेरि छान्नुहोस्', 'bad'); }
      return load(quiet);
    }
    if (r && r.ok) {
      if (r.data.stops) B.fares = r.data.stops; r.data.stops = B.fares || []; B.st = B.date + B.dir + r.data.sid;
      B.d = r.data; B.sid = r.data.sid; B.err = ''; B.old = 0;
      for (const k of [key(), key(r.data.sid)]) P.DB.put({ id: k, t: 'ticket', d: r.data }).catch(() => {});      // kept for a time without internet, not in the bill list
      const gone = B.sel.filter(s => !seat(s) || (seat(s).s !== 'open' && !(B.hold && seat(s).s === 'held')));      // qr1: held for our own QR is not gone
      if (gone.length) { P.say('सिट ' + gone.map(s => (seat(s) || {}).l || s).join(', ') + ' भर्खर गयो · just taken', 'bad'); B.sel = B.sel.filter(s => !gone.includes(s)); form(); }
    } else if (!B.d || B.d.date !== B.date || B.d.dir !== B.dir || (B.sid && B.d.sid !== B.sid)) {
      const k = (B.sid && await P.DB.get(key(B.sid)).catch(() => null)) || await P.DB.get(key()).catch(() => null); if (me !== n) return;
      B.d = k ? k.d : null; B.sid = k ? k.d.sid : 0; B.old = k ? 1 : 0; B.err = r && r.msg ? r.msg : '';
    } else B.old = 1;
    paint();
  }
  function at(date, dir) { if (date) B.date = date; if (dir) B.dir = dir; if (dir) $('stopOther').value = ''; B.sid = 0; B.sel = []; B.gens = {}; B.open = 0; B.move = null; B.d = B.d && B.d.date === B.date && B.d.dir === B.dir ? B.d : null; form(); paint(); return load(); }

  /* ---------- the bus ---------- */
  function tile(s) {
    const x = seat(s); if (!x) return '<span></span>';
    const mine = x.s === 'open' && gone(s);      // a bill of this device asked for it and is not sent yet
    const p = x.p ? pax(x.p) : null, on = B.sel.includes(s), h = tintOf(x, p), k = p ? how(p) : null, cl = ['bt', x.s === 'open' ? 'free' : x.s === 'booked' ? 'sold' : x.s];
    if (mine) cl.push('bill'); else if (ours(s)) cl.push('own'); if (on) cl.push('sel'); if (x.w && x.s === 'open') cl.push('w'); if (p && p.due > 0) cl.push('owe'); if (p && p.on) cl.push('in'); if (flash === s) cl.push('new'); if ((B.open || B.move) && x.p === (B.open || B.move)) cl.push('look');
    const who = mine ? 'ticket काटेको' : x.s === 'open' ? (ours(s) ? 'हाम्रो' : x.w ? 'महिला' : '') : p ? p.name.split(' ')[0] : x.s === 'booked' ? (x.g === 'F' ? 'महिला' : 'बिक्यो') : x.s === 'staff' ? 'स्टाफ' : x.s === 'held' ? 'होल्ड' : 'बन्द';
    return '<button type="button" class="' + cl.join(' ') + '" data-s="' + esc(s) + '"' + (x.s === 'booked' ? ' style="--h:' + h[0] + ';--l:' + h[1] + '"' : '') + ' aria-pressed="' + on + '" aria-label="' + esc('Seat ' + x.l + ' ' + (p ? p.name : x.s)) + '"><i>' + (p ? esc(p.dc || (p.by === 'online' ? 'WEB' : '')) : '') + '</i><b>' + esc(x.l) + '</b><span>' + esc(who) + '</span>' + (p ? '<small class="py ' + k[0] + '">' + esc(k[1]) + '</small>' : '') + '</button>';
  }
  /* os1: a berth this device has sold already, sent or not */
  const gone = s => (B.old ? P.soldHere(B.sid) : P.wished(B.sid)).has(s);
  /* all the chosen berths are this counter's own: the paper may promise them */
  const ours = s => !!(seat(s) && seat(s).o && P.ownOk(B.sid)), mine = () => B.sel.length > 0 && B.sel.every(ours), anyMine = () => B.sel.some(ours);
  /* with no internet nobody else checks it: no man in a cabin beside a woman of another ticket, and the other way round */
  function stranger(b) {
    const sex = s => (B.gens[s] || b.gender)[0];
    for (const s of b.seatNos) { const g = sex(s), cab = Object.keys(B.d.seats).filter(k => B.d.seats[k].u === seat(s).u);
      if (seat(s).w && g !== 'F' && !(cab.every(k => b.seatNos.includes(k)) && cab.some(k => sex(k) === 'F'))) return 'सिट ' + seat(s).l + ' महिलाको मात्र हो — अर्को सिट छान्नुहोस्';
      for (const [k, x] of Object.entries(B.d.seats)) {
      if (x.u !== seat(s).u || b.seatNos.includes(k)) continue; const o = P.bedOf(B.sid, k), og = o ? ((o.people || [])[(o.seatNos || []).indexOf(k)] || {}).gender || o.gender : x.s === 'booked' ? x.g : '';
      if (og && og[0] !== g) return 'सिट ' + x.l + ' मा ' + (og[0] === 'F' ? 'महिला' : 'पुरुष') + ' छ — त्यही क्याबिनमा ' + (g === 'F' ? 'महिला' : 'पुरुष') + ' राख्न मिल्दैन, अर्को सिट छान्नुहोस्'; } }
    return '';
  }
  /* the coming buses with our own berths, kept for a day without internet; one after the other, at most every 5 minutes */
  let kept = 0;
  async function keep(days) {
    if (Date.now() - kept < 300000) return; kept = Date.now();
    for (const d of days) try { const r = await P.api('/api/pos-seats.php?date=' + d.date + '&dir=' + d.dir + '&sid=' + d.sid + '&stops=1&' + P.ownQ()); if (!r.ok) continue; const id = 'sb:' + d.date + ':' + d.dir; await P.DB.put({ id: id + ':' + d.sid, t: 'ticket', d: r.data }); if (days.find(x => x.date === d.date && x.dir === d.dir) === d) await P.DB.put({ id, t: 'ticket', d: r.data }); } catch (e) { kept = 0; return; }
  }
  function trip() {
    const t = B.d.trip, dep = new Date(t.dep), h = (dep - Date.now()) / 36e5;
    if (t.state === 'cancelled') return ['🚫', 'यो बस रद्द छ', 'bad'];
    if (t.state === 'arrived') return ['🏁', t.sure ? 'बस पुग्यो · Arrived' : 'समयतालिका अनुसार पुगिसक्यो · Should have arrived, by timetable', 'ok'];
    if (t.state === 'road') return ['🚌', 'बाटोमा · On the way' + (t.border ? ' · रुपैडिहा बोर्डर पुग्यो ' + clock(t.border) : '') + (t.live ? ' — live ' + Math.max(1, Math.round(t.live.age / 60)) + ' मिनेट अघि' + (t.live.kmh ? ', ' + Math.round(t.live.kmh) + ' km/h' : '') : ' (समयतालिका अनुसार, GPS आएको छैन · by timetable)'), 'go'];
    return ['🕐', clock(t.dep) + ' मा छुट्छ' + (h < 48 ? ' · ' + (h >= 1 ? Math.floor(h) + ' घण्टा' : Math.max(0, Math.round(h * 60)) + ' मिनेट') + ' बाँकी' : ''), ''];
  }
  function paint() {
    const d = B.d, dt = new Date(B.date + 'T12:00');
    $('sbDate').value = B.date; $('sbDay').textContent = (B.date === day() ? 'आज · ' : B.date === day(1) ? 'भोलि · ' : '') + DN[dt.getDay()];
    document.querySelectorAll('#sbDir button').forEach(b => { const on = b.dataset.dir === B.dir; b.classList.toggle('on', on); b.setAttribute('aria-pressed', on); });
    document.querySelectorAll('#sbView button').forEach(b => { const on = b.dataset.view === B.view; b.classList.toggle('on', on); b.setAttribute('aria-pressed', on); });
    $('sbMap').hidden = B.view !== 'seat'; $('sbList').hidden = B.view !== 'list';
    $('sbBus').innerHTML = d && d.buses.length > 1 ? d.buses.map(x => '<button type="button" data-sid="' + x.sid + '" class="' + (x.sid === B.sid ? 'on' : '') + '">' + esc(x.from + ' → ' + x.to) + ' ' + x.dep + (x.bus ? '<small>' + esc(x.bus) + '</small>' : '') + '</button>').join('') : '';
    if (!d || !d.sid) {
      $('sbTop').innerHTML = ''; $('sbList').innerHTML = '';
      $('sbMap').innerHTML = '<p class="none">' + (!d && !B.err ? (P.live().net ? P.live().staff === null ? 'सिट हेर्न एक पटक लगइन गर्नुहोस्।' : 'खुल्दैछ…' : 'नेट छैन। यो मितिको सिट पहिले हेरिएको छैन — "टिकट" मा गएर अफलाइन ticket काट्न मिल्छ।') : esc(B.err || (d && d.why) || 'यो मितिमा बस छैन · No bus on this date')) + '</p>'; side(); return;
    }
    const t = trip(), bus = d.buses.find(x => x.sid === B.sid) || {}, s = d.sum, left = d.trip.state === 'arrived' ? 0 : s.n;
    $('sbTop').innerHTML = '<div class="tl ' + t[2] + '"><b>' + t[0] + ' ' + esc(t[1]) + '</b><span>' + esc(bus.bus || 'गाडी नम्बर पछि') + '<small>चलानी ' + esc(d.no || '') + '</small></span></div><div class="nums"><span><b>' + d.free + '</b>खाली</span><span><b>' + (bus.sold || 0) + '</b>बिक्यो</span><span title="टिकट काटेको, गन्तव्यमा पुग्न बाँकी"><b>' + left + '</b>पुग्न बाँकी</span><span><b>' + s.on + '</b>चढे</span>' + (s.due > 0 ? '<span class="owe"><b>' + esc(cash(s.due)) + '</b>पैसा बाँकी</span>' : '') + '</div>' + (B.old ? '<p class="oldn">⚠️ नेट छैन — ' + esc(clock(d.at)) + ' को सिट देखाइएको छ</p>' : '') + (d.off ? '<p class="oldn">यो मितिको बिक्री बन्द छ</p>' : '')
      + (d.desks.length ? '<div class="offs" aria-label="अफिस अनुसार">' + d.desks.map(x => '<span><b>' + esc(x.label.split(/\s+[—–-]\s+/)[0]) + '</b> ' + x.tickets + ' <small>' + esc(cash(x.cash + x.online + (x.other || 0))) + (x.due > 0 ? ' · बाँकी ' + esc(cash(x.due)) : '') + '</small></span>').join('') + '</div>' : '');
    $('sbMap').innerHTML = '<div class="decks">' + d.decks.map((k, i) => '<section class="deck"><h3>' + (i ? 'माथिल्लो तला · Upper' : 'तल्लो तला · Lower') + '</h3>' + (i ? '' : '<div class="front"><span>🚪 ढोका</span><span>ड्राइभर ◉</span></div>') + k.rows.map(r => '<div class="brow">' + r.right.map(tile).join('') + '<u></u>' + r.left.map(tile).join('') + '</div>').join('') + '</section>').join('') + '</div>'
      + '<div class="lg"><span class="k free">खाली</span><span class="k w">महिला</span><span class="k sel">छानेको</span></div>' + legend(d);
    list(); side();
  }

  /* pb1: whose colour is whose - by counter (the first choice) or by pickup place; and the three words under a berth's number */
  function legend(d) {
    const m = new Map(); d.pax.forEach(p => { const o = m.get(p.dc) || { name: p.dc ? (p.desk || p.dc).split(/\s+[—–-]\s+/)[0] : 'अनलाइन / अन्य', n: 0 }; o.n++; m.set(p.dc, o); });
    const chips = B.tint === 'place' ? d.places.map(p => '<span class="pl" style="background:' + hue(p.no)[0] + '">' + esc(p.name) + ' ' + p.n + '</span>') : [...m].sort((a, b) => b[1].n - a[1].n).map(([c, o]) => '<span class="pl" style="background:' + DH(c)[0] + '">' + esc(o.name) + (c ? ' (' + esc(c) + ')' : '') + ' ' + o.n + '</span>');
    return '<div class="seg" id="sbTint" role="group" aria-label="रङ"><button type="button" data-tint="desk" class="' + (B.tint === 'desk' ? 'on' : '') + '" aria-pressed="' + (B.tint === 'desk') + '">🎨 काउन्टरको रङ</button><button type="button" data-tint="place" class="' + (B.tint === 'place' ? 'on' : '') + '" aria-pressed="' + (B.tint === 'place') + '">📍 चढ्ने ठाउँको रङ</button></div>'
      + '<div class="lg">' + chips.join('') + '<span class="py c">नगद</span><span class="py o">अनलाइन</span><span class="py d">बाँकी</span><span class="py a">एजेन्ट</span></div>';
  }

  /* ---------- the day's passengers and chalani ---------- */
  function groups(d) { const g = new Map(); (d || B.d).pax.forEach(p => { const k = p.stop || '—'; if (!g.has(k)) g.set(k, []); g.get(k).push(p); }); return [...g]; }
  /* every rupee of the bus in one of four boxes; a difference is shown, never hidden */
  const tally = d => { const s = d.sum, x = Math.round((s.amt - s.cash - s.online - (s.other || 0) - s.due) * 100) / 100, p = Math.round((s.amt - d.pax.reduce((a, q) => a + q.amt, 0)) * 100) / 100; return Math.abs(x) < 1 && Math.abs(p) < 1 ? 0 : x || p; };
  let owe = false;
  function list() {
    const d = B.d, s = d.sum, T = (a, b) => '<div><span>' + a + '</span><b>' + esc(b) + '</b></div>';
    $('sbList').innerHTML = '<div class="acts"><button type="button" class="btn dark" data-ch="slip">🖨️ चलानी प्रिन्ट</button>' + (d.chalani ? '<button type="button" class="btn" data-path="/admin/manifest.php?format=chalanipdf&sid=' + B.sid + '&date=' + B.date + '">📄 PDF</button><button type="button" class="btn" data-path="/admin/manifest.php?format=chalanishare&sid=' + B.sid + '&date=' + B.date + '">WhatsApp</button>' : '') + '</div>'
      + '<div class="sum">' + T('यात्रु', s.n) + T('जम्मा', cash(s.amt)) + T('नगद', cash(s.cash)) + T('अनलाइन', cash(s.online)) + (s.other ? T('एजेन्टसँग / अन्य', cash(s.other)) : '') + T('बाँकी', cash(s.due)) + '</div>'
      + (d.desks.length ? '<div class="card tb"><table><thead><tr><th>काउन्टर</th><th>टिकट</th><th>नगद</th><th>अनलाइन</th><th>बाँकी</th></tr></thead><tbody>' + d.desks.map(x => '<tr><th>' + esc(x.label) + '</th><td>' + x.tickets + '</td><td>' + esc(cash(x.cash)) + '</td><td>' + esc(cash(x.online)) + '</td><td>' + esc(cash(x.due)) + '</td></tr>').join('') + '</tbody></table></div>' : '')
      + inner(d)
      + '<p class="' + (tally(d) ? 'oldn' : 'tok') + '">' + (tally(d) ? '⚠️ हिसाब मिलेन, फरक ' + esc(cash(tally(d))) : '✅ हिसाब मिल्यो: नगद + अनलाइन' + (s.other ? ' + एजेन्ट' : '') + ' + बाँकी = जम्मा') + '</p>'
      + (s.due > 0 || owe ? '<div class="seg"><button type="button" data-ow="0" class="' + (owe ? '' : 'on') + '">सबै यात्रु</button><button type="button" data-ow="1" class="' + (owe ? 'on' : '') + '">पैसा बाँकी मात्र (' + d.pax.filter(p => p.due > 0).length + ')</button></div>' : '')
      + (d.pax.length ? groups().map(([k, all]) => [k, owe ? all.filter(p => p.due > 0) : all, all]).filter(g => g[1].length).map(([k, l, all]) => '<h3 class="pk">📍 ' + esc(k) + (all[0].time ? ' · ' + esc(all[0].time) : '') + ' <small>' + all.length + ' जना · चढे ' + all.filter(p => p.on).length + '</small></h3>' + l.map(p => '<button type="button" class="px' + (p.due > 0 ? ' owe' : '') + '" data-px1="' + p.id + '"><b class="no" style="background:' + DH(p.dc)[0] + ';border-color:' + DH(p.dc)[0] + ';color:#fff">' + esc(p.seat) + '</b><span><b>' + (p.on ? '✅ ' : '') + esc(p.name) + '</b><small>' + esc([p.phone, SRC[p.by][0] + ' ' + (p.who || SRC[p.by][1]), p.desk, p.drop ? '→ ' + p.drop : '', p.addr].filter(Boolean).join(' · ')) + '</small></span><span class="am">' + (p.due > 0 ? 'उठाउने ' + esc(cash(p.due)) : esc(cash(p.amt))) + '<small>' + esc(p.pay) + '</small></span></button>').join('')).join('') : '<p class="none">अझै यात्रु छैन।</p>');
  }
  /* pe1: the office's own chalani - the price, the agent's part, the company's part. The server sends `cm` only to who may see it. */
  const inRows = d => { const m = new Map(); d.pax.filter(p => p.cm !== null && p.cm !== undefined).forEach(p => { const k = p.cm > 0 ? p.credit || p.who || 'एजेन्ट' : '— काउन्टर / अनलाइन'; const r = m.get(k) || { n: 0, amt: 0, cm: 0 }; r.n++; r.amt += p.amt; r.cm += p.cm; m.set(k, r); }); return [...m].sort((a, b) => b[1].cm - a[1].cm); };
  function inner(d) {
    const l = inRows(d); if (!l.length) return ''; const t = l.reduce((a, [, r]) => ({ n: a.n + r.n, amt: a.amt + r.amt, cm: a.cm + r.cm }), { n: 0, amt: 0, cm: 0 }), row = (k, r, h) => '<tr' + (h ? ' class="tt"' : '') + '><th>' + esc(k) + '</th><td>' + r.n + '</td><td>' + esc(cash(r.amt)) + '</td><td>' + esc(cash(r.cm)) + '</td><td><b>' + esc(cash(r.amt - r.cm)) + '</b></td></tr>';
    return '<details class="card tb inner"><summary>🔒 भित्री चलानी · एजेन्ट ' + esc(cash(t.cm)) + ' · कम्पनी ' + esc(cash(t.amt - t.cm)) + '</summary><table><thead><tr><th>एजेन्ट</th><th>यात्रु</th><th>ग्राहकको भाडा</th><th>एजेन्टको</th><th>कम्पनीको</th></tr></thead><tbody>' + l.map(([k, r]) => row(k, r)).join('') + row('जम्मा', t, 1) + '</tbody></table><button type="button" class="btn" data-ch="inner">🖨️ भित्री चलानी प्रिन्ट</button></details>';
  }
  function innerSlip() {
    const d = B.d, bus = d.buses.find(x => x.sid === d.sid) || {}, l = inRows(d), t = l.reduce((a, [, r]) => ({ amt: a.amt + r.amt, cm: a.cm + r.cm }), { amt: 0, cm: 0 });
    return P.paperDoc(P.headHtml(P.desk()) + '<div class="inv">भित्री चलानी · OFFICE ONLY</div><div class="no">' + esc(d.no || '') + '</div><div class="rt c">' + esc(bus.from + ' → ' + bus.to) + '</div><div class="c b">' + nice(d.date) + ' · ' + esc(bus.dep || '') + '</div><hr><table>' + d.pax.map(p => '<tr><td><b>' + esc(p.seat) + '</b> ' + esc(p.name) + '<br><span class="sm">' + esc(p.cm > 0 ? p.credit || p.who : p.desk || 'अनलाइन') + '</span></td><td class="n">' + esc(cash(p.amt)) + (p.cm > 0 ? '<br><span class="sm">− ' + esc(cash(p.cm)) + ' = ' + esc(cash(p.amt - p.cm)) + '</span>' : '') + '</td></tr>').join('') + '</table><hr><table>' + P.tr('ग्राहकको भाडा', cash(t.amt)) + P.tr('एजेन्टको', '− ' + cash(t.cm)) + P.tr('कम्पनीको', cash(t.amt - t.cm), 'tot') + '</table><div class="sm c">' + nice(day()) + ' ' + clock(Date.now()) + '</div>');
  }
  /* cs2: the crew's chalani. A box to tick, the berth big, and in black only what must be collected. Seat order inside each pickup. */
  const CH = '.cn{display:flex;gap:4px;margin:4px 0}.cn div{flex:1;border:2px solid #000;border-radius:6px;text-align:center;font-size:12px;font-weight:800;line-height:1.15;padding:2px}.cn b{display:block;font-size:25px;line-height:1.05}.pk{background:#000;color:#fff;font-weight:900;font-size:16px;padding:3px 6px;margin:5px 0 0;display:flex;justify-content:space-between}.pr{display:flex;gap:6px;align-items:center;border-bottom:1px solid #000;padding:3px 0;break-inside:avoid}.pr i{flex:0 0 17px;height:17px;border:2px solid #000;border-radius:3px}.pr .s{flex:0 0 40px;font-size:21px;font-weight:900;text-align:center;line-height:1}.pr .w{flex:1;min-width:0;font-size:15px;font-weight:800;line-height:1.15;overflow-wrap:anywhere}.pr .w small{display:block;font-size:12.5px;font-weight:600}.pr .d{flex:0 0 auto;font-size:13px;font-weight:800;text-align:right}.pr .d.o{background:#000;color:#fff;border-radius:4px;padding:2px 5px;font-size:15px}.sg{display:flex;gap:12px;margin:26px 0 4px}.sg div{flex:1;border-top:2px solid #000;text-align:center;font-size:12px;font-weight:700}';
  function slip(of) {
    const d = of || B.d, bus = d.buses.find(x => x.sid === d.sid) || {}, s = d.sum, tr = P.tr, bad = tally(d), key = p => (p.sn || p.seat).replace(/\d+/, n => n.padStart(3, '0'));
    return P.paperDoc('<style>' + CH + '</style>' + P.headHtml(P.desk()) + '<div class="inv">चलानी · CHALANI</div><div class="no">' + esc(d.no || '') + '</div><div class="rt c">' + esc(bus.from + ' → ' + bus.to) + '</div><div class="bus c">' + nice(d.date) + ' · ' + esc(bus.dep || '') + '</div>' + (bus.bus ? '<div class="c b">🚌 ' + esc(bus.bus) + '</div>' : '')
      + '<div class="cn"><div><b>' + s.n + '</b>यात्रु</div><div><b>' + d.pax.filter(p => p.due > 0).length + '</b>पैसा बाँकी</div><div><b>' + d.free + '</b>खाली</div></div>'
      + groups(d).map(([k, l]) => '<div class="pk"><span>' + esc(k) + (l[0].time ? ' ' + esc(l[0].time) : '') + '</span><span>' + l.length + ' जना</span></div>' + l.slice().sort((a, b) => key(a) < key(b) ? -1 : 1).map(p => '<div class="pr"><i></i><span class="s">' + esc(p.seat) + '</span><span class="w">' + esc(p.name) + '<small>' + esc([p.phone, p.drop ? '→ ' + p.drop : '', p.desk].filter(Boolean).join(' · ')) + '</small></span><span class="d' + (p.due > 0 ? ' o' : '') + '">' + (p.due > 0 ? esc(cash(p.due)) : '✓ ' + (p.cash > 0 ? 'नगद' : p.online > 0 ? 'अनलाइन' : 'एजेन्ट')) + '</span></div>').join('')).join('')
      + (d.desks.length ? '<hr><table><tr><td><b>काउन्टर</b></td><td><b>उठेको</b></td></tr>' + d.desks.map(x => '<tr><td>' + esc(x.label.split(/\s+[—–-]\s+/)[0]) + ' (' + x.tickets + ')</td><td class="n">' + esc(cash(x.cash + x.online + (x.other || 0))) + (x.due > 0 ? '<br><span class="sm">बाँकी ' + esc(cash(x.due)) + '</span>' : '') + '</td></tr>').join('') + '</table>' : '')
      + '<hr><table>' + tr('जम्मा', cash(s.amt), 'tot') + tr('नगद', cash(s.cash)) + tr('अनलाइन', cash(s.online)) + (s.other ? tr('एजेन्टसँग / अन्य', cash(s.other)) : '') + '</table>' + (s.due > 0 ? '<div class="inv">बसमा उठाउने ' + esc(cash(s.due)) + '</div>' : '<div class="box">सबैको पैसा आइसक्यो</div>') + '<div class="sm c b">' + (bad ? '⚠ हिसाब मिलेन, फरक ' + esc(cash(bad)) : '✓ हिसाब मिल्यो') + '</div>' + (d.own ? '<div class="box">मेरो बिक्री मात्र · Own sales only</div>' : '')
      + '<div class="sg"><div>काउन्टर</div><div>ड्राइभर / सहयोगी</div></div><div class="sm c">' + nice(day()) + ' ' + clock(Date.now()) + '</div>');
  }

  /* ---------- the side: a passenger, or the sale ---------- */
  function side() {
    const S = $('sbSide'), p = B.open ? pax(B.open) : null, sale = B.sel.length > 0 && !p;
    S.classList.toggle('up', !!p || sale); $('sbCard').hidden = !p; $('sbSale').hidden = !sale; $('sbHint').hidden = !!p || sale;
    if (sale) {
      const f = $('f'); if (f.parentNode !== $('sbForm')) $('sbForm').append(f);
      $('sbPick').innerHTML = B.sel.map(s => { const g = B.gens[s] || P.st.gender; return '<span class="pk1"><b>' + esc(seat(s) ? seat(s).l : s) + '</b><button type="button" data-g="' + s + '" class="' + (g === 'Female' ? 'fe' : '') + '" aria-label="पुरुष / महिला">' + (g === 'Female' ? '♀ महिला' : '♂ पुरुष') + '</button><button type="button" data-un="' + s + '" aria-label="हटाउने">✕</button></span>'; }).join('') + '<button type="button" class="btn dark nx" data-next="1">' + (B.sel.length > 1 ? B.sel.length + ' सिट · ' : '') + 'नाम लेख्ने ›</button>';
    }
    if (!p) return void (P.act && P.act.card(null));
    const l = SRC[p.by], t = B.d.trip, R = (a, b, c) => b ? '<div class="' + (c || '') + '"><span>' + a + '</span><b>' + b + '</b></div>' : '';
    const go = t.state === 'arrived' ? ['ok', t.sure ? '🏁 पुग्यो' : '🏁 समयतालिका अनुसार पुगिसक्यो'] : t.state === 'road' ? ['go', '🚌 बाटोमा, पुगेको छैन'] : ['', '🕐 यात्रा बाँकी'];
    $('sbCard').innerHTML = '<div class="ch"><b class="no">' + esc(p.seat) + '</b><div><h2>' + esc(p.name) + '</h2><small>' + esc(p.pnr) + '</small></div><button type="button" class="x" data-x="1" aria-label="बन्द">✕</button></div>'
      + '<div class="chips"><span class="' + (p.due > 0 ? 'bad' : 'ok') + '">' + (p.due > 0 ? '⏳ बाँकी ' + esc(cash(p.due)) : '✅ ' + esc(p.pay)) + '</span><span class="' + (p.on ? 'ok' : '') + '">' + (p.on ? '🧍 बस चढ्यो' : '🧍 चढेको छैन') + '</span><span class="' + go[0] + '">' + go[1] + '</span>' + (p.cm > 0 ? '<span class="ag">🤝 ' + esc(p.credit || p.who) + ' ' + esc(cash(p.cm)) + ' · कम्पनी ' + esc(cash(p.amt - p.cm)) + '</span>' : '') + '</div>'
      + '<div class="facts">' + R('फोन', p.phone ? '<a href="tel:' + (p.cc ? '+' + esc(p.cc) : '') + esc(p.phone) + '">' + esc(p.phone) + '</a>' : '') + (p.addr ? R('ठेगाना', esc(p.addr)) : '') + R('कसले काट्यो', l[0] + ' ' + esc(p.who || l[1]) + '<small>' + esc(l[1]) + (p.credit && p.credit !== p.who ? ' · खाता ' + esc(p.credit) : '') + '</small>') + (p.lnk ? R('लिङ्क', '🔗 ' + esc(p.lnk)) : '') + R('कहाँ', esc(p.desk)) + R('कहिले', p.when ? nice(p.when.slice(0, 10)) + ' ' + clock(p.when) : '') + R('चढ्ने', esc(p.stop + (p.time ? ' ' + p.time : ''))) + R('ओर्लने', esc(p.drop)) + R('भाडा', esc(cash(p.amt))) + R('नगद', p.cash ? esc(cash(p.cash)) : '') + R('अनलाइन', p.online ? esc(cash(p.online)) : '') + R('कागज', p.slip ? '🖨️ छापियो ' + clock(p.slip.replace(' ', 'T')) : 'छापिएको छैन') + '</div>'
      + '<div class="acts">' + (p.ok ? '<button type="button" class="btn dark" data-tk="' + esc(p.pnr) + '" data-dc="' + esc(p.dc || '') + '">🖨️ टिकट</button><button type="button" class="btn" data-wa="' + esc(p.pnr) + '">WhatsApp</button>' : '') + '<button type="button" class="btn" data-path="/admin/booking-view.php?pnr=' + encodeURIComponent(p.pnr) + '">' + (p.due > 0 ? '💰 बाँकी लिने / रद्द / खोल्ने' : 'रद्द / खोल्ने') + '</button>' + (p.ok && p.sn && t.state !== 'arrived' && t.state !== 'cancelled' ? '<button type="button" class="btn" data-mv="' + p.id + '">↔️ सिट सार्ने</button>' : '') + (t.state === 'road' ? '<button type="button" class="btn" data-path="/admin/map.php?sid=' + B.sid + '">🗺️ बस कहाँ छ</button>' : '') + '</div>';
    if (P.act) P.act.card(p);      // tl1: money, cancel, links, note, photo (act.js)
  }
  function form() {      // the sale form follows the berths
    if (!B.sel.length) { P.dropAsk(); $('sbSide').classList.remove('full'); }
    if (B.sel.length) { P.st.dir = B.dir; P.st.seats = String(B.sel.length); $('date').value = B.date; P.st.gender = B.gens[B.sel[0]] || P.st.gender; }
    P.pinned();
  }
  function tap(s) {
    const x = seat(s); if (!x) return;
    if (B.move) return moveTo(s, x);
    if (x.p) { P.fx('open'); B.sel = []; form(); B.open = x.p; paint(); return; }
    if (x.s !== 'open') { P.fx('no'); P.say(x.s === 'booked' ? 'सिट ' + x.l + ' बिकिसक्यो — अरूले काटेको, विवरण देखिँदैन' : x.s === 'staff' ? 'सिट ' + x.l + ' स्टाफको हो' : x.s === 'held' ? 'सिट ' + x.l + ' अहिले अर्कोले छान्दैछ' : 'सिट ' + x.l + ' बन्द छ', 'bad'); return; }
    if (gone(s)) { P.fx('no'); P.say('सिट ' + x.l + ' को अफलाइन ticket यहीँबाट काटिसकेको छ — अर्को सिट छान्नुहोस्', 'bad'); return; }
    if (B.d.off) { P.fx('no'); P.say('यो मितिको बिक्री बन्द छ', 'bad'); return; }
    B.open = 0; const had = B.sel.includes(s);
    if (!had && B.sel.length >= ((P.setup() || {}).maxSeats || 6)) { P.fx('no'); return; }
    P.fx(had ? 'off' : 'pick'); B.sel = had ? B.sel.filter(y => y !== s) : B.sel.concat(s);
    if (!had) B.gens[s] = x.w ? 'Female' : B.gens[B.sel[0]] || 'Male';
    form(); paint(); if (!had && B.sel.length === 1 && matchMedia('(pointer:fine)').matches) $('name').focus();
  }
  /* another berth on the same bus: the passenger's ticket, its QR and the message are the server's own (Seats::transferSeat) */
  async function moveTo(s, x) {
    const p = pax(B.move); if (x.p === B.move) { B.move = null; P.say(''); return paint(); }
    if (p && x.p && pax(x.p)) return swapWith(p, pax(x.p));
    if (!p || x.s !== 'open') { P.fx('no'); return P.say('खाली सिट थिच्नुहोस्', 'bad', true); }
    if (!await P.ask(p.name + ': ' + p.seat + ' → ' + x.l, '<p>टिकट नयाँ सिटमा बन्छ, यात्रुलाई खबर जान्छ र नयाँ कागज आफैँ छापिन्छ। पुरानो कागज फिर्ता लिनुहोस्।</p>', [['होइन', null], ['सार्ने', 1, 'dark']])) return;
    /* tl1: a lost answer is asked once more - the server knows its own move and answers "already moved" with the new paper */
    const go = () => P.api('/api/pos-move.php', { sid: B.sid, pnr: p.pnr, from: p.sn, to: s }).catch(() => null), net = P.live().net;
    let r = await go(), lost = !r && net; if (lost) { await P.sleep(1500); r = await go(); }
    B.move = null;
    if (!r) { P.fx('no'); if (lost) await P.forget(p.pnr); P.say(lost ? 'जवाफ आएन — सिट सरेको हुन सक्छ। नेट आएपछि बोर्डमा हेरेर मात्र टिकट दिनुहोस् · No answer, the seat may have moved: look at the board first' : 'नेट छैन, सिट सरेन · No internet, not moved', 'bad', true); return load(1); }
    if (!r.ok) { P.fx('no'); P.say(r.msg || 'सिट सरेन', 'bad', true); return load(1); }
    P.fx('ok'); flash = s; B.open = p.id; await load(1); setTimeout(() => { flash = ''; }, 2500); P.say('✅ ' + p.name + ' अब सिट ' + x.l, 'ok');
    P.printNew(p.pnr, p.dc, r.data.slip, '✅ ' + p.name + ' अब सिट ' + x.l + ', नयाँ टिकट प्रिन्टरमा पठाइयो · New ticket sent to the printer');      // tl1: by itself, the old paper says the old seat
  }
  /* cs2: two passengers change places in one step (Seats::swapSeats); both get a new ticket */
  async function swapWith(p, q) {
    if (!p.sn || !q.sn) { P.fx('no'); return P.say('यो सिट साट्न मिल्दैन (निजी क्याबिन) — बुकिङ पेजबाट सार्नुहोस्', 'bad', true); }
    if (!await P.ask('🔁 सिट साट्ने?', '<p><b>' + esc(p.name) + '</b>: ' + esc(p.seat) + ' → ' + esc(q.seat) + '</p><p><b>' + esc(q.name) + '</b>: ' + esc(q.seat) + ' → ' + esc(p.seat) + '</p><p>दुवैको नयाँ ticket छापिन्छ। पुरानो कागज फिर्ता लिनुहोस्।</p>', [['होइन', null], ['साट्ने', 1, 'dark']])) return;
    const go = () => P.api('/api/pos-act.php', { action: 'swap', sid: B.sid, pnr: p.pnr, pnr2: q.pnr, paxA: p.id, seatA: p.sn, paxB: q.id, seatB: q.sn }).catch(() => null), net = P.live().net;
    let r = await go(), lost = !r && net; if (lost) { await P.sleep(1500); r = await go(); } B.move = null;
    if (!r) { P.fx('no'); if (lost) { await P.forget(p.pnr); await P.forget(q.pnr); } P.say(lost ? 'जवाफ आएन — बोर्डमा हेरेर मात्र ticket दिनुहोस् · No answer, look at the board first' : 'नेट छैन, सिट साटिएन · Not swapped', 'bad', true); return load(1); }
    if (!r.ok) { P.fx('no'); P.say(r.msg || 'सिट साटिएन', 'bad', true); return load(1); }
    P.fx('ok'); B.open = 0; await load(1); P.say(r.msg, 'ok'); for (const t of r.data.tickets) await P.printNew(t.pnr, t.pnr === p.pnr ? p.dc : q.dc, t.slip, r.msg);
  }
  $('p-seat').addEventListener('click', e => {
    const b = e.target.closest('button'); if (!b) return; const D = b.dataset;
    if (D.s) return tap(D.s);
    if (D.sid) { B.sid = +D.sid; B.sel = []; B.open = 0; form(); load(); }
    if (D.dir) at(null, D.dir); if (D.step) { const x = new Date(B.date + 'T12:00'); at(day(+D.step, x)); }
    if (D.today) at(day());
    if (D.view) { B.view = D.view; paint(); }
    if (D.ow) { owe = D.ow === '1'; paint(); }
    if (D.tint) { B.tint = D.tint === 'place' ? 'place' : 'desk'; try { localStorage.setItem('sbTint', B.tint); } catch (e) { /* kept for this visit only */ } paint(); }
    if (D.px1) { B.open = +D.px1; B.sel = []; form(); paint(); }
    if (D.mv) { B.move = +D.mv; B.open = 0; paint(); P.say('↔️ खाली सिट थिचे सर्छ, अर्को यात्रुको सिट थिचे दुवै साटिन्छ (रद्द गर्न उही सिट)', '', true); }
    if (D.next) $('sbSide').classList.add('full');
    if (D.x && matchMedia('(max-width:980px)').matches && $('sbSide').classList.contains('full')) { $('sbSide').classList.remove('full'); return; }
    if (D.x) { B.open = 0; B.sel = []; form(); paint(); }
    if (D.un) { B.sel = B.sel.filter(y => y !== D.un); form(); paint(); }
    if (D.g) { B.gens[D.g] = (B.gens[D.g] || P.st.gender) === 'Female' ? 'Male' : 'Female'; form(); paint(); }
    if (D.tk) { b.disabled = true; P.printPnr(D.tk, D.dc).then(() => load(1)).finally(() => { b.disabled = false; }); }
    if (D.wa) P.wa(D.wa);
    if (D.ch) P.print(D.ch === 'inner' ? innerSlip() : slip()).then(() => P.say('🖨️ चलानी प्रिन्टरमा पठाइयो', 'ok'), P.bad);
  });
  $('sbDate').addEventListener('change', () => { if ($('sbDate').value) at($('sbDate').value); });
  /* fresh while it is looked at: every 20 s, and never more than one question at a time */
  setInterval(() => { if (P.page() === 'seat' && !document.hidden && P.live().net && P.live().staff && Date.now() - last > 19000) load(1); }, 5000);

  return Object.assign(B, {
    keep, mine, anyMine, stranger, slip, load, at, paint, form, seat, stops: () => (B.d && B.d.stops) || [], labels: () => B.sel.map(s => (seat(s) || {}).l || s),
    /* ec1: what a name says about the first passenger; a women's berth stays a woman's. True = the board now says so */
    sex: g => { const s = B.sel[0]; if (!s || (g === 'Male' && (seat(s) || {}).w)) return false; if (B.gens[s] !== g) { B.gens[s] = g; form(); paint(); } return true; },
    people: () => B.sel.map(s => ({ name: '', gender: B.gens[s] || P.st.gender })),
    sold() { flash = B.sel[0] || ''; B.sel = []; B.gens = {}; B.open = 0; form(); paint(); load(1).then(() => setTimeout(() => { flash = ''; }, 2500)); }
  });
};
