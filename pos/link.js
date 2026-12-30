/* pos/link.js - one counter, several devices (sf1, 27 Dec 2026): sounds, the counter's WiFi (Windows app), this device as the
   counter's printer through the server, and passengers who scan and write their own name. Made by pos.js with its tools (P). */
window.ShgLink = function (P) {
  'use strict';
  const { $, esc, cash, nice, day, W, DB } = P, cfg = () => P.cfg();

  /* ---------- sounds, made here: no file, no delay ---------- */
  let ac = null;
  const NOTE = { pick: [[660, 0, .05, .16, 'triangle'], [990, .04, .07, .12, 'triangle']], off: [[520, 0, .06, .1, 'triangle']], open: [[440, 0, .05, .12, 'sine'], [660, .05, .08, .1, 'sine']], tap: [[1500, 0, .018, .07, 'square']], no: [[190, 0, .13, .16, 'sawtooth']],
    ok: [[784, 0, .1, .16, 'sine'], [1047, .09, .1, .16, 'sine'], [1568, .18, .28, .14, 'sine']], bell: [[1319, 0, .35, .2, 'sine'], [1047, .25, .5, .2, 'sine']], boot: [[262, 0, .5, .1, 'sine'], [392, .12, .5, .1, 'sine'], [523, .24, .55, .11, 'sine'], [784, .36, .9, .1, 'sine']] };
  function fx(k) {
    if (!+cfg().snd) return;
    try {
      ac = ac || new (window.AudioContext || window.webkitAudioContext)(); if (ac.state === 'suspended') { ac.resume().catch(() => {}); if (k === 'boot' && ac.state === 'suspended') return; }
      NOTE[k].forEach(([f, t, d, v, w]) => { const o = ac.createOscillator(), g = ac.createGain(), a = ac.currentTime + t; o.type = w; o.frequency.value = f; g.gain.setValueAtTime(.0001, a); g.gain.exponentialRampToValueAtTime(v, a + .008); g.gain.exponentialRampToValueAtTime(.0001, a + d); o.connect(g).connect(ac.destination); o.start(a); o.stop(a + d + .02); });
    } catch (e) { /* no sound card: silent */ }
  }
  document.addEventListener('pointerdown', e => { const b = e.target.closest('button'); if (b && !b.disabled && !b.dataset.s) fx('tap'); }, { passive: true });

  /* ---------- requests of passengers ---------- */
  let asks = [], lan = null, seenOn = null, far = [], pinOpen = false;
  const LIVE = ['new', 'billed'];      // billed = its bill is written, the ticket is not made yet
  const open = () => asks.filter(a => a.st === 'new' && Date.now() - new Date(a.at) < 3 * 36e5), no = a => a.id.slice(0, 4).toUpperCase();
  const bad = m => ({ ok: false, message: m });
  const known = new Map();      // this day's own fares, as last answered to a passenger
  const fare = a => { const l = ((P.setup() || {}).stops || {})[a.dir] || [], x = l.find(s => s.name === a.stop); return ((a.fare || known.get([a.date, a.dir, a.sid, a.stop].join('|')) || (x && x.fare) || ((P.setup() || {}).fares || {})[a.dir] || 0)) * a.seats; };
  function unpaid(a) {
    const d = P.desk(), f = fare(a);
    return P.paperDoc(P.headHtml(d) + '<div class="inv">पैसा तिरेको छैन · NOT PAID</div><div class="no">' + no(a) + '</div><div class="nm c">' + esc(a.name) + '</div><table>' + P.tr('मोबाइल', a.phone) + P.tr('यात्रा', a.dir === 'toNepal' ? 'भारत → नेपाल' : 'नेपाल → भारत') + P.tr('मिति · Date', nice(a.date)) + P.tr('चढ्ने · Pickup', a.stop) + P.tr('सिट · Seats', (a.labels && a.labels.length ? a.labels.join(', ') + ' (' + a.seats + ')' : a.seats + ' जना')) + '</table>'
      + (f ? '<table>' + P.tr('तिर्नुपर्ने · To pay', cash(Math.round(f * d.rate), d.cur), 'tot') + '</table>' : '') + '<div class="box">यो टिकट होइन — काउन्टरमा पैसा दिनुहोस्<br><span class="sm">Not a ticket. Pay at the counter; the seat is yours after that.</span></div><div class="sm c">' + nice(day()) + ' ' + P.clock(Date.now()) + '</div>');
  }
  async function take(a) {      // once per id, however often it is sent
    if (asks.some(x => x.id === a.id)) return false;
    Object.assign(a, { t: 'ask', st: 'new', at: a.at || new Date().toISOString() });
    a.fare = a.fare || known.get([a.date, a.dir, a.sid, a.stop].join('|')) || 0; asks.push(a); await DB.put(a); draw(); fx('bell'); P.say('🔔 ' + a.name + ' (' + no(a) + ') — पैसा लिन बाँकी', 'ok');
    /* from the internet at most six papers in ten minutes by themselves; the rest wait on the screen */
    if (a.srv) { far = far.filter(t => Date.now() - t < 6e5); if (far.length >= 6) return true; far.push(Date.now()); }
    P.print(unpaid(a)).catch(P.bad); return true;
  }
  const text = (v, n) => String(v == null ? '' : v).replace(/[\u0000-\u001f<>]/g, ' ').replace(/\s+/g, ' ').trim().slice(0, n), byIp = new Map();
  async function answer(a, from) {
    if (!+cfg().kiosk || !may()) return bad('अहिले बन्द छ, काउन्टरमा सोध्नुहोस् · Closed');
    if (a.op === 'free') {
      const dir = a.dir === 'toIndia' ? 'toIndia' : 'toNepal', date = /^\d{4}-\d\d-\d\d$/.test(a.date) ? a.date : day();
      /* st1: no internet is known at once; a dead line behind a working router is given 6 seconds, the PC itself waits 12 */
      try { if (!P.live().net) throw 0; const r = await Promise.race([P.api('/api/pos-ask.php?c=' + encodeURIComponent(cfg().code) + '&k=' + key() + '&date=' + date + '&dir=' + dir), P.sleep(6000).then(() => ({ ok: false }))]); if (r.ok) { r.data.buses.forEach(b => b.stops.forEach(s => known.set([date, dir, b.sid, s.name].join('|'), s.fare))); if (known.size > 2000) known.clear(); return { ok: true, data: r.data }; } } catch (e) { /* no internet: below */ }
      const l = (((P.setup() || {}).stops || {})[dir] || []).map(s => ({ name: s.name, time: s.time, fare: s.fare || ((P.setup() || {}).fares || {})[dir] || 0 }));
      return { ok: true, data: { date, dir, buses: l.length ? [{ sid: 0, from: dir === 'toNepal' ? 'भारत' : 'नेपाल', to: dir === 'toNepal' ? 'नेपाल' : 'भारत', dep: '', free: [], stops: l }] : [] } };
    }
    const id = text(a.id, 40).toLowerCase(); if (!/^[0-9a-f]{8}(-[0-9a-f]{4}){3}-[0-9a-f]{12}$/.test(id)) return bad('?');
    const old = asks.find(x => x.id === id);
    if (a.op === 'state') return old ? { ok: true, data: { state: LIVE.includes(old.st) ? 'new' : old.st === 'sold' ? 'done' : 'failed', pnr: old.pnr || '', url: old.url || '' } } : bad('?');
    if (old) return { ok: true, data: { no: no(old), id } };
    const w = { id, name: text(a.name, 60), phone: text(a.phone, 20).replace(/\D/g, ''), country: a.country === 'NP' ? 'NP' : 'IN', gender: a.gender === 'Female' ? 'Female' : 'Male', dir: a.dir === 'toIndia' ? 'toIndia' : 'toNepal', date: text(a.date, 10), stop: text(a.stop, 120), sid: +a.sid || 0,
      seatNos: (Array.isArray(a.seatNos) ? a.seatNos : []).filter(s => /^[A-Z0-9]{1,6}$/.test(s)).slice(0, 6), labels: (Array.isArray(a.labels) ? a.labels : []).map(s => text(s, 6)).slice(0, 6), seats: Math.min(6, Math.max(1, +a.seats || 1)) };
    if (w.seatNos.length) w.seats = w.seatNos.length;
    if (w.name.length < 2) return bad('नाम लेख्नुहोस् · Enter your name'); if (w.phone.length !== 10) return bad('मोबाइल नम्बर १० अंकको लेख्नुहोस् · 10-digit mobile');
    if (!/^\d{4}-\d\d-\d\d$/.test(w.date) || w.date < day() || w.date > day(60)) return bad('मिति छान्नुहोस् · Choose the date');
    const o = open(), mine = (byIp.get(from) || []).filter(x => Date.now() - x < 6e5);
    if (o.some(x => x.phone === w.phone)) return bad('यो नम्बरको अनुरोध काउन्टरमा पुगिसक्यो, पैसा दिनुहोस् · Already at the counter');
    if (o.length >= 25 || mine.length >= 6) return bad('अहिले भीड छ, काउन्टरमा भन्नुहोस् · Please ask at the counter');
    byIp.set(from, mine.concat(Date.now())); take(w); return { ok: true, data: { no: no(w), id } };
  }
  const of = b => asks.find(a => a.id === b.ask);
  async function mark(b, s) { const a = of(b); if (a && LIVE.includes(a.st)) { a.st = s; await DB.put(a).catch(() => {}); draw(); } }
  async function close(a, st, pnr) {
    a.st = st; a.pnr = pnr || ''; await DB.put(a); draw();
    if (pnr && !a.srv && P.live().net) P.api('/api/pos-act.php?pnr=' + encodeURIComponent(pnr)).then(r => { if (r.ok && r.data.share) { a.url = r.data.share.url || ''; DB.put(a); } }, () => {});      // the phone on the counter's WiFi gets its ticket too
    if (a.srv) P.api('/api/pos-jobs.php', { action: 'ask', uuid: a.id, desk: a.srv, ok: st === 'sold', pnr: pnr || null }).catch(() => {}); }
  function draw() {
    const l = open(), b = $('asks'); b.hidden = !l.length;
    b.innerHTML = l.length ? '<h3>🔔 यात्रुको अनुरोध (' + l.length + ')</h3>' + l.map(a => '<button type="button" data-ask="' + a.id + '"><b>' + no(a) + '</b><span>' + esc(a.name) + '<small>' + nice(a.date) + ' · ' + esc(a.stop) + ' · ' + esc((a.labels || []).join(', ') || a.seats + ' जना') + '</small></span><em>' + (fare(a) ? esc(cash(Math.round(fare(a) * P.desk().rate), P.desk().cur)) : '') + '</em></button>').join('') : '';
  }
  async function serve(a) {
    if (P.busy()) return P.say('एकछिन — अघिल्लो टिकट बन्दैछ', 'bad');
    const f = Math.round(fare(a) * P.desk().rate), k = await P.ask(a.name + ' · ' + no(a), '<p>' + esc(a.phone) + ' · ' + nice(a.date) + ' · ' + esc(a.stop) + '</p><p>सिट: <b>' + esc((a.labels || []).join(', ') || a.seats + ' जना') + '</b></p>' + (f ? '<p class="seat">' + esc(cash(f, P.desk().cur)) + '</p>' : '') + '<p>पैसा हातमा आएपछि मात्र थिच्नुहोस्।</p>', [['हटाउने', 'no', 'red'], ['नगद लिएँ', 'cash', 'dark'], ['अनलाइन लिएँ', 'upi', 'dark'], ['मिलाउने', 'edit'], ['🖨️ कागज फेरि', 'paper']]);
    if (k === 'paper') return void P.print(unpaid(a)).then(() => P.say('🖨️ ' + no(a) + ' फेरि छापियो', 'ok'), P.bad);
    if (k === 'no') return close(a, 'void');
    if (k) await P.sellAsk(a, k === 'edit' ? '' : k, f);
  }

  /* ---------- this device prints for its counter, through the server ---------- */
  let polling = false, failed = 0;
  /* in the code on the counter only: a phone far away cannot make this counter print */
  /* st1: one QR for the whole counter. The server keeps it with the WiFi, so a new PC, or a second one, shows the same poster */
  const net = () => ((((P.setup() || {}).desks || []).concat((P.setup() || {}).desk || [])).find(d => d && d.code === cfg().code) || {}).wifi || null;
  /* what this device knows of the counter it stands at: { s, p, k, pend } - pend = not on the server yet ('first' | 'edit' | 'new').
     Per counter: a device that moves to another counter must not take the last one's WiFi or poster along. */
  const own = () => { const c = cfg(), n = c.nets = c.nets || {}, k = c.code || '-'; if (!n[k]) { n[k] = { s: '', p: '', k: '', pend: '' }; if (c.kk || c.ws) { n[k] = { s: c.ws || '', p: c.wp || '', k: c.kk || '', pend: 'first' }; delete c.kk; delete c.ws; delete c.wp; } DB.put(c); } return n[k]; };
  const now = () => { const o = own(), w = net(); return (o.pend && o.pend !== 'first') || !w || !w.k || (o.k && !P.live().staff) ? o : w; };
  const key = () => { const n = now(); if (n.k) return n.k; const o = own(); o.k = P.uuid().replace(/-/g, '').slice(0, 16); o.pend = o.pend || 'first'; DB.put(cfg()); return o.k; };
  /* an agent sells; the counter's printer and its passengers are the counter's own */
  const may = () => !(P.live().staff && P.live().staff.role === 'agent');
  const station = () => may() && (+cfg().stn || +cfg().kiosk);
  async function poll() {
    if (polling || !station() || !cfg().code || !P.live().net || !P.live().staff) return;
    polling = true;
    try {
      if (!cfg().sid) { cfg().sid = P.uuid(); await DB.put(cfg()); }
      const code = cfg().code, r = await P.api('/api/pos-jobs.php?desk=' + encodeURIComponent(code) + '&station=' + cfg().sid + (+cfg().stn ? '&print=1' : '') + (+cfg().kiosk ? '&kiosk=' + key() : ''));
      failed = r.ok ? 0 : failed + 1; if (seenOn !== (r.ok ? '' : r.msg)) { seenOn = r.ok ? '' : r.msg; if (P.page() === 'set') drawSet(); }
      if (!r.ok) return;
      for (const a of r.data.ask) { a.srv = code; if (!asks.some(x => x.id === a.id)) await take(a); }
      for (const j of r.data.print) {
        let e = ''; try { await P.print(await P.ticketHtml(j.pnr, j.pnr)); } catch (x) { e = String(x && x.message || x); }
        await P.api('/api/pos-jobs.php', { action: 'done', uuid: j.id, desk: code, ok: !e, note: e }).catch(() => {});
        e ? P.bad(new Error(e)) : P.say('🖨️ ' + j.pnr + ' (टाढाबाट काटेको) छापियो', 'ok');
      }
    } catch (e) { failed++; } finally { polling = false; }
  }
  let beat = 0; setInterval(() => { if (++beat % (failed > 3 ? 6 : 1) === 0) poll(); }, 5000);
  /* the day's chalani by itself, half an hour before the bus is at this counter's own town (a bus of yesterday may come after midnight) */
  let chAt = 0;
  async function chalani() {
    if (!may() || !+cfg().stn || !+cfg().ach || !cfg().code || !P.live().net || !P.live().staff || Date.now() - chAt < 24e4) return; chAt = Date.now();
    const town = P.desk().name.split(/[\s—–-]/)[0].toLowerCase(), done = cfg().chp || {};
    for (const date of [day(-1), day()]) for (const dir of ['toNepal', 'toIndia']) {
      const ask = sid => P.api('/api/pos-seats.php?stops=1&date=' + date + '&dir=' + dir + (sid ? '&sid=' + sid : '')); let r = await ask(0).catch(() => null); if (!r || !r.ok || r.data.own) continue;
      for (const b of r.data.buses) {
        if (b.off || !b.sold || done[b.sid]) continue; if (b.sid !== r.data.sid) r = await ask(b.sid).catch(() => null); if (!r || !r.ok || r.data.sid !== b.sid) break;
        const s = (r.data.stops || []).find(x => town && x.name.toLowerCase().includes(town)), t = (s && s.time) || b.dep; let at = new Date(date + 'T' + t + ':00').getTime(); if (t < b.dep && new Date(date + 'T' + b.dep + ':00') - at > 36e5) at += 864e5;
        const left = at - Date.now(); if (left > 18e5 || left < -6e5) continue;
        done[b.sid] = day(); Object.keys(done).forEach(k => { if (done[k] < day(-3)) delete done[k]; }); cfg().chp = done; await DB.put(cfg());
        await P.print(P.board().slip(r.data)).then(() => P.say('🖨️ चलानी आफैँ छापियो: ' + b.from + ' → ' + b.to, 'ok'), P.bad);
      }
    }
  }
  setInterval(() => { chalani().catch(() => {}); }, 6e4);
  /* print at the counter from another town; says plainly when nobody there took it */
  async function remote(pnr, code) {
    const id = P.uuid(), to = (P.desks().find(d => d.code === code) || {}).name || code, r = await P.api('/api/pos-jobs.php', { action: 'print', uuid: id, pnr, desk: code });
    if (!r.ok) throw new Error(r.msg || 'पठाइएन');
    for (let i = 0; i < 12; i++) { await P.sleep(i < 4 ? 900 : 2000); const s = await P.api('/api/pos-jobs.php?state=' + id); if (s.ok && s.data.state === 'done') return P.say('🖨️ ' + to + ' मा छापियो', 'ok'); if (s.ok && s.data.state === 'failed') throw new Error(to + ': ' + (s.data.note || '')); if (!r.data.alive && i > 2) break; }
    P.say('📡 ' + to + ' को app / printer अहिले बन्द छ। २ घण्टाभित्र खुल्यो भने आफैँ छापिन्छ।', 'bad', true);
  }

  /* ---------- setup ---------- */
  const lanUrl = () => 'http://' + lan.ips[0] + ':' + lan.port + '/';
  const ssid = () => { const n = now(); return { s: n.s, p: n.p }; };
  /* to the server: 'edit' = the WiFi, 'new' = a new QR, 'first' = this device's own, if the counter has none yet. false = kept here, sent when it can be */
  let sending = false;
  async function saveNet(what, x) {
    const code = cfg().code, o = own(); Object.assign(o, now(), x || {}, { pend: o.pend === 'new' ? 'new' : what }); if (!o.k) key(); await DB.put(cfg()); return pushNet(code, o);
  }
  async function pushNet(code, o) {
    const w = net(); if (!w || !P.live().net || !P.live().staff || sending || !o.k) return false; sending = true; const was = o.pend;
    try {
      const say = k => P.api('/api/pos-desk.php', { code, wifi: { do: k, s: o.s, p: o.p, k: o.k } }).catch(() => null); let r = await say(was || 'first'); if (r && r.ok && was === 'new' && (r.data.wifi.s !== o.s || r.data.wifi.p !== o.p)) r = await say('edit');
      if (!r || !r.ok) { if (r && r.msg) P.say(r.msg, 'bad'); return false; }
      Object.assign(o, r.data.wifi, { pend: '' }); Object.assign(w, r.data.wifi); await DB.put(cfg()); return true;
    } finally { sending = false; }
  }
  /* a switch turned on before this version, or without internet: the counter's QR reaches the server by itself */
  const settleNet = async () => { if (+cfg().kiosk && may() && cfg().code && net() && (own().pend || !net().k)) { key(); if (await pushNet(cfg().code, own()) && P.page() === 'set') drawSet(); } };
  setInterval(() => { settleNet().catch(() => {}); }, 3e4);
  const webUrl = () => 'https://www.shreehariglobal.in/pos/kiosk.html?c=' + encodeURIComponent(cfg().code) + '&k=' + key(), lanOn = () => !!(lan && lan.on && lan.ips[0]);
  const wifi = () => { const q = s => String(s).replace(/([\\;,:"])/g, '\\$1'); const w = ssid(); return w.s ? 'WIFI:T:' + (w.p ? 'WPA' : 'nopass') + ';S:' + q(w.s) + ';' + (w.p ? 'P:' + q(w.p) + ';' : '') + ';' : ''; };
  /* st1: one QR on top (the website: it shows the WiFi's name and password, then the form); with this PC's WiFi door open, the way without internet below it */
  const poster = () => {
    const w = ssid(), qr = (v, t) => '<div>' + window.ShgQr.svg(v) + t + '</div>';
    return P.paperDoc(P.headHtml(P.desk()) + '<div class="inv">आफ्नो टिकट आफैँ लेख्नुहोस्</div><div class="c b">स्क्यान गर्नुहोस् · Scan</div><div class="qrs one">' + qr(webUrl(), '') + '</div><div class="box">नाम लेख्नुहोस् → कागज लिनुहोस् → काउन्टरमा पैसा दिनुहोस्</div>'
      + (w.s ? '<div class="c b">WiFi: ' + esc(w.s) + '</div>' + (w.p ? '<div class="c b">Password: ' + esc(w.p) + '</div>' : '') : '')
      + (lanOn() ? '<hr><div class="c b">इन्टरनेट नचल्दा · No internet</div><div class="qrs">' + (wifi() ? qr(wifi(), '1. WiFi') : '') + qr(lanUrl(), (wifi() ? '2. ' : '') + 'टिकट') + '</div>' : '')).replace('</style>', '.qrs svg.qr{width:30mm;height:30mm}.qrs.one svg.qr{width:46mm;height:46mm}.qrs div{max-width:60mm}</style>');
  };
  let typed = null;      // half-typed WiFi outlives a redraw of the box
  async function drawSet() {
    const box = $('lnk'); if (!box) return; if ($('lws')) typed = $('lws').value !== $('lws').defaultValue || $('lwp').value !== $('lwp').defaultValue ? [cfg().code, $('lws').value, $('lwp').value] : null; const android = !!window.__shgAndroid;
    if (W && !android) lan = await W.call('lan', {}).catch(() => null);
    const T = (k, on, a, b) => '<label class="chk"><input type="checkbox" data-lk="' + k + '"' + (on ? ' checked' : '') + '><span>' + a + '<small>' + b + '</small></span></label>';
    box.innerHTML = '<h2>काउन्टर जोड्ने · Counter link</h2>'
      + '<div class="fld"><span>टिकट कहाँ छाप्ने · Print where</span><div class="seg" data-k="out"><button type="button" data-v="here">यही device को printer</button><button type="button" data-v="desk">टिकटकै काउन्टरमा (इन्टरनेटबाट)</button></div></div>'
      + (!may() ? '' : T('stn', +cfg().stn, 'यो device ले ' + esc(P.desk().name) + ' को टिकट छाप्ने', 'अर्को ठाउँबाट काटेको टिकट यहाँको printer मा आउँछ। App खुला राख्नुपर्छ।') + (+cfg().stn ? T('ach', +cfg().ach, 'चलानी पनि आफैँ छाप्ने', 'बस यहाँ आउनु ३० मिनेटअघि, एक पटक।') : '')) + (seenOn ? '<p class="oldn">' + esc(seenOn) + '</p>' : '')
      + (lan ? T('lan', lan.on, 'काउन्टरको WiFi: फोनले यो PC को printer चलाउने', lan.on ? 'खुला छ: ' + esc(lan.ips.join(', ')) + ' : ' + lan.port : 'पहिलो पटक Windows ले "Yes" सोध्छ। नेट नहुँदा पनि चल्छ।') + (lan.err ? '<p class="oldn">' + esc(lan.err) + '</p>' : '') + (lan.on ? '<div class="acts"><button type="button" class="btn dark" data-lp="pin">📱 फोन जोड्ने नम्बर</button></div>' + lan.phones.map(f => '<div class="prn-i"><span class="g">📱 ' + esc(f.name) + '</span><button type="button" class="btn red" data-lx="' + esc(f.id) + '">✕</button></div>').join('') : '') : '')
      + (android ? '<p class="hintp">काउन्टरको PC सँग जोड्न: माथिको "WiFi / LAN प्रिन्टर खोज्ने" थिच्नुहोस्, 🖥️ PC छान्नुहोस्, PC मा देखिएको ६ अंक हाल्नुहोस्।</p>' : '')
      + (!may() ? '' : T('own', +cfg().own, 'नेट नहुँदा पनि सिट पक्का दिने', 'यो काउन्टरको आफ्नै सिट यही device ले राख्छ। एउटा काउन्टरमा एउटा device मा मात्र खोल्नुहोस्। सिट कार्यालयले तोक्छ।'))
      + (!may() ? '' : T('kiosk', +cfg().kiosk, 'यात्रुले आफैँ नाम लेख्ने', 'Scan → नाम → कागज निस्कन्छ (पैसा तिरेको छैन) → तपाईंले पैसा लिएर पक्का गर्ने।'))
      + (may() && +cfg().kiosk ? '<div class="two"><label class="fld"><span>WiFi को नाम</span><input id="lws" maxlength="32" autocomplete="off" value="' + esc(ssid().s) + '"></label><label class="fld"><span>WiFi को password</span><input id="lwp" maxlength="63" autocomplete="off" value="' + esc(ssid().p) + '"></label></div><button type="button" class="btn dark" data-lp="wifi">WiFi सेभ · Save</button><p class="hintp">यात्रुले scan गरेपछि यही WiFi को नाम र password देख्छ। यात्रुको छुट्टै (Guest) WiFi राख्नु राम्रो।</p><div class="kq"><figure>' + window.ShgQr.svg(webUrl()) + '<figcaption>यात्रुको QR</figcaption></figure>' + (lanOn() ? (wifi() ? '<figure>' + window.ShgQr.svg(wifi()) + '<figcaption>नेट नचल्दा: 1. WiFi</figcaption></figure>' : '') + '<figure>' + window.ShgQr.svg(lanUrl()) + '<figcaption>नेट नचल्दा: ' + (wifi() ? '2. ' : '') + 'टिकट</figcaption></figure>' : '') + '</div><button type="button" class="btn dark" data-lp="poster">🖨️ यो QR छाप्ने</button> <button type="button" class="btn" data-lp="newkey">नयाँ QR</button>' : '')
      + T('snd', +cfg().snd, 'आवाज · Sound', 'क्लिक, टिकट काटेको र यात्रु आएको आवाज');
    if (typed && typed[0] === cfg().code && $('lws')) { $('lws').value = typed[1]; $('lwp').value = typed[2]; }
    P.segs();
  }
  document.addEventListener('change', async e => {
    const i = e.target, k = i.dataset && i.dataset.lk;
    if (!k) return;
    if (k === 'lan') { i.disabled = true; await W.call('lan', { on: i.checked }).then(() => W.call('lanStart', { desk: P.desk().name })).then(() => info(), x => P.say(x.message, 'bad')); return drawSet(); }
    if ((k === 'kiosk' || k === 'own') && i.checked && !cfg().code) { i.checked = false; return P.say('पहिले काउन्टर छानेर सेभ गर्नुहोस्', 'bad'); }
    cfg()[k] = i.checked ? 1 : 0; await DB.put(cfg()); awake(); info(); if (k === 'snd') fx('ok'); if (k === 'own') { await P.again(); const n = ((P.setup() || {}).own || []).length; if (i.checked) P.say(n ? '✅ ' + n + ' वटा बसमा आफ्नै सिट छ' : 'यो device लाई सिट मिलेको छैन — कार्यालयले तोकेको छैन वा अर्को device मा खुला छ', n ? 'ok' : 'bad', true); if (P.board()) P.board().load(1); } if (k === 'kiosk' && i.checked) await settleNet(); if (k === 'stn' || k === 'kiosk') poll(); drawSet();
  });
  document.addEventListener('click', async e => {
    const b = e.target.closest('button'); if (!b) return; const D = b.dataset;
    if (D.ask) { const a = asks.find(x => x.id === D.ask); if (a) serve(a); }
    if (D.lp === 'pin') { const p = await W.call('lanPin'); pinOpen = true; P.ask('फोनमा यो नम्बर हाल्नुहोस्', '<p class="seat">' + esc(p) + '</p><p>फोनको S Hari Global Private Limited → सेटिङ → "WiFi / LAN प्रिन्टर खोज्ने" → 🖥️ यो PC। फोन यही WiFi मा हुनुपर्छ। ५ मिनेट चल्छ।</p>', [['बन्द', 1, 'dark']]).then(() => { pinOpen = false; }); }
    if (D.lp === 'wifi') {
      const n = $('lws').value.trim(), w = $('lwp').value; if (w && w.length < 8) return P.say('WiFi को password कम्तीमा ८ अक्षर हुन्छ', 'bad'); if (w && !n) return P.say('WiFi को नाम लेख्नुहोस्', 'bad');
      b.disabled = true; const ok = await saveNet('edit', { s: n, p: w }); typed = null; drawSet(); P.say(ok ? '✅ WiFi सेभ भयो' : 'यो device मा सेभ भयो — नेट आएपछि सबैतिर मिल्छ', ok ? 'ok' : 'bad');
    }
    if (D.lp === 'poster') P.print(poster()).then(() => P.say('🖨️ QR पठाइयो', 'ok'), P.bad);
    if (D.lp === 'newkey' && await P.ask('नयाँ QR बनाउने?', '<p>पुरानो छापेको QR (इन्टरनेटबाट खुल्ने) चल्न छोड्छ।</p>', [['होइन', null], ['बनाउने', 1, 'dark']])) { if (!await saveNet('new', { k: P.uuid().replace(/-/g, '').slice(0, 16) })) P.say('नयाँ QR यहाँ बन्यो — नेट आएपछि आफैँ मिल्छ', 'bad'); drawSet(); for (const a of open().filter(x => x.srv)) await close(a, 'void'); poll(); }
    if (D.lx) { await W.call('lanDrop', { id: D.lx }); drawSet(); }
  });
  const awake = () => { if (W) W.call('awake', { on: !!(+cfg().stn || +cfg().kiosk || (lan && lan.on)) }).catch(() => {}); };
  /* the passengers' page on the counter's WiFi: closed unless the counter opened it */
  function info() { if (W && !window.__shgAndroid) W.call('lanInfo', { info: +cfg().kiosk && cfg().code ? { name: P.desk().name.split(/\s+[—–-]\s+/)[0], side: P.desk().side, today: day(), cur: P.desk().cur, rate: P.desk().rate } : null }).catch(() => {}); }
  setInterval(info, 3e5);
  if (W) {
    W.on.ask = async m => { let r; try { r = await answer(m.a || {}, m.from || ''); } catch (e) { r = bad('काउन्टरमा भन्नुहोस् · Please tell the counter'); } W.call('lanAnswer', { rid: m.rid, r }).catch(() => {}); };
    W.on.paired = m => { if (pinOpen) $('askA').lastChild.click(); P.say('✅ फोन जोडियो: ' + m.name, 'ok'); fx('ok'); if (P.page() === 'set') drawSet(); };
  }
  return { chalani, billed: b => mark(b, 'billed'), back: b => mark(b, 'new'), sold: b => { const a = of(b); if (a && a.st !== 'sold') close(a, 'sold', b.pnr); }, fx, remote, drawSet, draw, load(x) { asks.push(x); }, async start() { if (W && !window.__shgAndroid) { await W.call('lanStart', { desk: P.desk().name }).catch(() => {}); lan = await W.call('lan', {}).catch(() => null); } info(); awake(); draw(); poll(); } };
};
