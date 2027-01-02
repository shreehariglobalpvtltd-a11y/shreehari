/* /pos/pos.js - the counter's ticket POS (pos2, 26 Dec 2026), for the S Hari Global Management Windows app and for phones.
 *
 * ORDER OF EVERYTHING: save on this device -> print -> send. A bill exists here before anything else happens.
 *   internet     the server gives the seat, the real ticket prints (admin/ticket-80mm.php)
 *   no internet  an OFFLINE TICKET prints (no seat on it, it says so); when the internet is back the bill is sent
 *                by itself and the real ticket prints by itself
 * A bill is sent with its own uuid and the server seats a uuid once, so trying again never makes a second ticket.
 *
 * `W` = the Windows app behind this page (window.chrome.webview): files on disk and the raw printer.
 * Without it (a phone, Chrome): IndexedDB and WebUSB / Bluetooth / RawBT / the print window.
 */
(function () {
  'use strict';
  const $ = id => document.getElementById(id);
  const esc = s => String(s == null ? '' : s).replace(/[&<>"']/g, c => ({ '&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;', "'": '&#39;' }[c]));
  const num = s => { const n = parseFloat(String(s).replace(/[^0-9.]/g, '')); return isFinite(n) ? Math.round(n * 100) / 100 : 0; };
  const day = (plus, d) => { const x = d ? new Date(d) : new Date(); x.setDate(x.getDate() + (plus || 0)); return x.getFullYear() + '-' + String(x.getMonth() + 1).padStart(2, '0') + '-' + String(x.getDate()).padStart(2, '0'); };
  const nice = d => { const m = /^(\d{4})-(\d\d)-(\d\d)$/.exec(d || ''); return m ? m[3] + '/' + m[2] + '/' + m[1] : (d || ''); };
  const clock = iso => new Date(iso).toLocaleTimeString('en-GB', { hour: '2-digit', minute: '2-digit' });
  const uuid = () => crypto.randomUUID ? crypto.randomUUID() : '10000000-1000-4000-8000-100000000000'.replace(/[018]/g, c => (+c ^ crypto.getRandomValues(new Uint8Array(1))[0] & 15 >> +c / 4).toString(16));
  const sleep = ms => new Promise(r => setTimeout(r, ms));
  const SIGN = { INR: '₹', NPR: 'रु' };
  const cash = (n, cur) => SIGN[cur || 'INR'] + ' ' + (Math.round(n * 100) / 100).toLocaleString('en-IN');
  const PAY = { cash: 'नगद · Cash', upi: 'UPI', esewa: 'eSewa', bank: 'Bank' };

  /* ---------- the Windows app, or the browser's own store ---------- */
  const W = (() => {
    const v = window.chrome && window.chrome.webview;
    if (!v || !window.__shariPos) return null;
    let n = 0; const wait = new Map(), on = {};
    v.addEventListener('message', e => {
      const m = e.data || {};
      if (m.id) { const p = wait.get(m.id); wait.delete(m.id); if (p) m.err ? p[1](new Error(m.err)) : p[0](m.r); }
      else if (m.ev && on[m.ev]) on[m.ev](m.r);
    });
    return { on, call: (op, a) => new Promise((ok, no) => { const id = ++n; wait.set(id, [ok, no]); v.postMessage({ pos: op, id, a: a || {} }); }) };
  })();
  const DB = W ? {
    all: () => W.call('load'), put: d => W.call('put', d), get: id => W.call('get', { id })
  } : (() => {
    const open = () => new Promise((ok, no) => { const r = indexedDB.open('shg-pos', 1); r.onupgradeneeded = () => r.result.createObjectStore('d', { keyPath: 'id' }); r.onsuccess = () => ok(r.result); r.onerror = () => no(r.error); });
    let db; const st = async m => (db = db || await open()).transaction('d', m, m === 'readwrite' ? { durability: 'strict' } : {});
    const done = r => new Promise((ok, no) => { r.onsuccess = () => ok(r.result); r.onerror = () => no(r.error); });
    return {
      /* pe1: the kept tickets (tk:…, sb:…) are big and many: they are stepped over, not read and thrown away at every start */
      all: async () => { const o = (await st('readonly')).objectStore('d'), K = IDBKeyRange; return (await Promise.all([K.upperBound('sb:', true), K.bound('sb;', 'tk:', false, true), K.lowerBound('tk;')].map(r => done(o.getAll(r))))).flat().filter(x => x.t !== 'ticket'); },
      tidy: async old => { const o = (await st('readwrite')).objectStore('d'); for (const p of ['tk:', 'sb:']) { const r = o.openCursor(IDBKeyRange.bound(p, p.slice(0, 2) + ';', false, true)); r.onsuccess = () => { const c = r.result; if (!c) return; if ((c.value.day || (c.value.d && c.value.d.date) || '') < old) c.delete(); c.continue(); }; } },
      get: async id => (await done((await st('readonly')).objectStore('d').get(id))) || null,
      put: async d => { const t = await st('readwrite'); t.objectStore('d').put(d); return new Promise((ok, no) => { t.oncomplete = () => ok(1); t.onerror = t.onabort = () => no(t.error || new Error('store')); }); }
    };
  })();

  /* ---------- what this device knows ---------- */
  const DESKS = [
    { code: 'NPJ', name: 'Nepalgunj', currency: 'NPR', rate: 1.6, side: 'NP' }, { code: 'AMD', name: 'Ahmedabad', currency: 'INR', rate: 1, side: 'IN' },
    { code: 'SRT', name: 'Surat', currency: 'INR', rate: 1, side: 'IN' }, { code: 'MSA', name: 'Mehsana', currency: 'INR', rate: 1, side: 'IN' }, { code: 'RJT', name: 'Rajkot', currency: 'INR', rate: 1, side: 'IN' }
  ];
  const DEF = { id: 'cfg', t: 'cfg', code: '', pc: '1', op: '', desks: {}, paper: 'auto', pv: 2, size: 'm', copies: '1', ink: '1', auto: 1, portal: 1, via: 'dialog', snd: '1', out: 'here', stn: 0, kiosk: 0, own: 0, ach: 1, d3: 0, drawer: 0, wa: 1 };
  let cfg = Object.assign({}, DEF), setup = null, bills = [], moves = [];
  let live = { net: navigator.onLine, staff: undefined, on: null, at: 0 };
  const st = { dir: 'toNepal', country: 'IN', seats: '1', gender: 'Male', pay: 'cash', ck: 'exp', sCur: 'INR', bk: 'live' };
  let touched = { total: false, taken: false }, selling = false, page = 'seat';
  let B = null, L = null;                                  // the seat board (board.js) and the links between devices (link.js)
  let pinKey = '', E = null, wipe = () => {};                // E = easy.js: sign in, the money step
  const pin = () => page === 'seat' && B && B.sel.length ? B : null;

  /* pe1: an agent with no counter of their own sells as the company's agent; they must never be sent to choose a counter */
  const OWN = { code: 'SHG', name: 'S Hari Global', currency: 'INR', rate: 1, side: 'IN' }, lone = () => !!(setup && setup.staff && setup.staff.role === 'agent' && !setup.desk);
  const deskList = () => { if (lone()) return [OWN]; const s = (setup && setup.desks && setup.desks.length ? setup.desks : (setup && setup.desk ? [setup.desk] : [])); const have = new Set(s.map(d => d.code)); return s.length ? s.concat(Object.keys(cfg.desks).filter(c => !have.has(c)).map(c => DESKS.find(d => d.code === c)).filter(Boolean)) : DESKS; };
  /* one counter as its bill prints it: what this PC typed wins, then the office's own row */
  function desk(code) {
    const c = code || cfg.code, o = deskList().find(d => d.code === c) || DESKS.find(d => d.code === c) || { code: c || 'SHG', name: 'S Hari Global', currency: 'INR', rate: 1, side: 'IN' };
    const own = cfg.desks[c] || {}, co = (setup && setup.company && setup.company[o.side]) || {};
    const pick = (k, d) => (own[k] !== undefined && own[k] !== '' ? own[k] : d) || '';
    const cur = pick('cur', o.currency);
    return { code: o.code, side: o.side, cur, rate: cur === 'NPR' ? (+o.rate > 1 ? +o.rate : 1.6) : 1, name: pick('name', o.name), town: own.name || o.town || o.name, qr: o.qr || '', qrb: +o.qrb || 0, title: pick('title', co.name || 'S Hari Global Pvt Ltd'), addr: pick('addr', o.address), phone: pick('phone', o.phone || co.phone), reg: pick('reg', co.reg), foot: own.foot || '' };
  }

  /* ---------- small screen helpers ---------- */
  function segs() {
    document.querySelectorAll('.seg[data-k]').forEach(g => { const k = g.dataset.k, v = String(k in st ? st[k] : cfg[k]); g.querySelectorAll('button').forEach(b => { const on = b.dataset.v === v; b.classList.toggle('on', on); b.setAttribute('aria-pressed', on); }); });
    document.querySelectorAll('#days button').forEach(b => b.classList.toggle('on', $('date').value === day(+b.dataset.d)));
  }
  let barT = 0;
  function say(text, kind, keep) { const b = $('bar'); b.className = 'bar ' + (kind || ''); b.textContent = text; b.hidden = !text; clearTimeout(barT); if (text && !keep) barT = setTimeout(state, 7000); }
  function ask(title, html, acts) {
    return new Promise(done => {
      $('askT').textContent = title; $('askB').innerHTML = html; $('askA').innerHTML = '';
      const end = v => { $('ask').hidden = true; document.removeEventListener('keydown', key, true); done(v); };
      const key = e => { if (e.key === 'Escape') { e.preventDefault(); end(null); } };
      acts.forEach(a => { const b = document.createElement('button'); b.type = 'button'; b.className = 'btn ' + (a[2] || ''); b.textContent = a[0]; b.onclick = () => end(a[1]); $('askA').append(b); });
      $('ask').hidden = false; document.addEventListener('keydown', key, true); $('askA').lastChild.focus();
    });
  }
  const waiting = () => bills.filter(b => b.st === 'queued' || b.st === 'received' || b.st === 'rejected').length;
  let seen;
  function state() {
    $('agentF').hidden = !!(live.staff && live.staff.role === 'agent');      // an agent sells as themself
    const who = live.staff ? live.staff.id : live.staff === null ? 'out' : ''; if (who !== seen) { seen = who; if (page === 'seat' && B) B.load(1); if (page === 'man') drawMan(); if (page === 'book') drawBook(); }   // just signed in or out
    const n = $('net'), w = waiting(), d = desk();
    $('cName').textContent = 'S Hari Global Management';
    $('opName').textContent = cfg.code ? d.name + ' · PC ' + cfg.pc + (cfg.op ? ' · ' + cfg.op : '') : 'पहिले काउन्टर छान्नुहोस्';
    $('wait').hidden = !w; $('wait').textContent = w;
    const ready = live.net && live.staff && live.on;
    n.className = 'pill ' + (!live.net ? 'off' : ready ? 'on' : 'warn');
    n.textContent = !live.net ? 'नेट छैन · Offline' : live.staff === undefined ? '…' : !live.staff ? 'लगइन · Sign in' : !live.on ? 'Sync बन्द' : 'Online';
    sellWords();
    drawerUi(); clearTimeout(barT);
    if (!live.net) say('नेट छैन। ticket काट्दै जानुहोस् — नेट आएपछि आफैँ जान्छ, सिट र टिकट आफैँ आउँछ।' + (w ? ' (' + w + ' बाँकी)' : ''), '', true);
    else if (live.staff === null) say('टिकट पठाउन एक पटक लगइन गर्नुहोस् — माथिको बटन।', '', true);
    else if (live.staff && !live.on) say('अफिसले अफलाइन sync बन्द गरेको छ। ticket यहीँ सुरक्षित छन्।', 'bad', true);
    else if (w) say(w + ' ticket पठाउन बाँकी · ' + w + ' waiting', '', true);
    else say('');
  }
  /* ec1: the two buttons say what will be taken, so one press is enough */
  function sellWords() {
    const k = num($('taken').value), c = k > 0 ? cash(k, desk().cur) + ' · ' : '', off = !(live.net && live.staff && live.on), put = (b, t) => { $(b).querySelector('small').textContent = t; };
    $('sellTxt').textContent = '💵 नगद'; $('upiTxt').textContent = desk().cur === 'NPR' ? '📲 eSewa' : '📲 अनलाइन'; put('sellBtn', c + (off ? 'अफलाइन' : 'प्रिन्ट')); put('sellUpi', c + (off ? 'अफलाइन' : desk().cur === 'NPR' ? 'प्रिन्ट' : 'QR'));
  }
  function go(p) {
    page = p; $('dsg').hidden = !(p === 'set' && isOffice() && live.net); if (p === 'set' && isOffice() && live.net && E) E.design();
    document.querySelectorAll('.page').forEach(x => { x.hidden = x.id !== 'p-' + p; });
    document.querySelectorAll('#nav button').forEach(b => { const on = b.dataset.go === p; b.classList.toggle('on', on); on ? b.setAttribute('aria-current', 'page') : b.removeAttribute('aria-current'); });
    if (p === 'bills') drawBills(); if (p === 'book') drawBook(); if (p === 'set') { fillSet(); if (L) L.drawSet().catch(() => {}); } if (p === 'man') drawMan();
    if (p === 'seat' && B) { B.form(); if (B.d) B.paint(); B.load(!!B.d); }
    if (p === 'sell') { const f = $('f'); if (f.parentNode !== $('p-sell')) { $('p-sell').prepend(f); f.classList.remove('pinned'); } fillStops(); money('fare'); }
    if (p === 'sell' && matchMedia('(pointer:fine)').matches) $('name').focus();
    document.querySelector('main').scrollTop = 0;
  }

  /* ---------- the fare ---------- */
  const stops = () => (pin() && B.stops().length ? B.stops() : (setup && setup.stops && setup.stops[st.dir])) || [];
  function fillStops() {
    const s = $('stop'), old = s.value, list = stops();
    s.innerHTML = list.map(x => '<option value="' + esc(x.name) + '">' + esc(x.name) + (x.time ? ' · ' + esc(x.time) : '') + '</option>').join('') + '<option value="__o">अर्को ठाउँ · Other…</option>';
    const town = desk().name.split(/[\s—-]/)[0].toLowerCase(), has = re => list.find(x => re.test(x.name)), mine = list.find(x => town && x.name.toLowerCase().includes(town)) || (/^barod/.test(town) && has(/vadodara/i)) || (/^ambli/.test(town) && has(/emli/i)) || (st.dir === 'toNepal' && has(/chiloda|ahmedabad/i));
    s.value = old === '__o' && $('stopOther').value.trim() ? old : list.some(x => x.name === old) ? old : mine ? mine.name : list.length ? list[0].name : '__o';
    other();
  }
  /* pe1: who brought the passenger. `cm` comes only to who may see commissions */
  function fillAgents() {
    const s = $('agent'), v = s.value, l = (setup && setup.agents) || [];
    s.innerHTML = '<option value="">काउन्टर आफैँ</option>' + l.map(a => '<option value="' + esc(a.code) + '">' + esc(a.name) + ' (' + esc(a.code.replace('SHG-', '')) + ')</option>').join(''); setAgent(v);
  }
  function setAgent(v) { const s = $('agent'); if (v && ![...s.options].some(o => o.value === v)) s.add(new Option(v, v)); s.value = v || ''; agentCm(); }
  let agRate = null;      // ar1: agreed for this one ticket; null = the agent's own rate
  function agentCm() {
    const a = ((setup && setup.agents) || []).find(x => x.code === $('agent').value), p = $('agCm'); p.hidden = !(a && a.cm !== undefined); if (p.hidden) { agRate = null; return; }
    const t = num($('total').value) / desk().rate, r = agRate === null ? a.cm : agRate, c = r * +st.seats, may = setup.mayRate;
    p.innerHTML = '<b>🔒 एजेन्ट ' + esc(cash(c)) + ' · कम्पनी ' + esc(cash(Math.max(0, t - c))) + '</b>' + (may ? '<small>यो ticket को दर, प्रति यात्रु</small><div class="seg wrap">' + [...new Set([200, 250, 300, 350, 400, a.cm, r])].sort((x, y) => x - y).map(x => '<button type="button" data-ar="' + x + '" class="' + (x === r ? 'on' : '') + '" aria-pressed="' + (x === r) + '">₹' + x + '</button>').join('') + '<button type="button" data-ar="?">अरू</button></div>' : '');
  }
  function other() { $('stopOther').hidden = $('stop').value !== '__o'; }
  const stopName = () => $('stop').value === '__o' ? $('stopOther').value.trim() : $('stop').value;
  function fareInr() { if (pin() && B.fix) return B.fix; const x = stops().find(s => s.name === $('stop').value), dy = !(pin() && B.stops().length) && setup && setup.dayFares && setup.dayFares[$('date').value + st.dir]; return (dy || (x && x.fare) || (setup && setup.fares && setup.fares[st.dir]) || 0) * +st.seats; }
  function money(why) {
    const d = desk();
    if (why === 'fare' && !touched.total) { const f = fareInr(); $('total').value = f ? Math.round(f * d.rate) : ''; }
    if (!touched.taken) $('taken').value = $('total').value;
    const t = num($('total').value), k = num($('taken').value), due = $('due');
    chips(t, k, d);
    due.hidden = !(t > 0 && k < t);
    due.textContent = 'बाँकी · Balance ' + cash(t - k, d.cur) + (k > 0 ? ' — बस चढ्दा लिने' : '');
    document.querySelectorAll('.cur').forEach(x => { x.textContent = d.cur; }); agentCm(); sellWords();
    preview();
  }
  /* full fare, or only an advance, with one press */
  function chips(t, k, d) {
    const a = setup && setup.advance, min = Math.max(500, (a && a.min) || 0), off = a && !a.on;
    const list = [['full', 'पूरा पैसा · Full', t]].concat(off ? [] : [...new Set([min, 1000])].filter(x => x >= min).map(x => [String(x), (x === min ? 'अग्रिम ' : '') + cash(Math.round(x * d.rate), d.cur), Math.round(x * d.rate)]).filter(x => !t || x[2] < t));
    $('advSeg').innerHTML = list.map(x => '<button type="button" data-adv="' + x[0] + '" class="' + (t > 0 && k === x[2] ? 'on' : '') + '" aria-pressed="' + (t > 0 && k === x[2]) + '">' + esc(x[1]) + '</button>').join('');
  }
  function draft() {
    const d = desk(), t = num($('total').value), k = Math.min(num($('taken').value), t), full = k >= t, inr = d.cur === 'INR' ? t : (t === Math.round(fareInr() * d.rate) ? fareInr() : Math.round(t / d.rate * 100) / 100);
    return { t: 'bill', cc: d.code, cn: d.name, op: cfg.op, name: $('name').value.trim(), phone: $('phone').value.replace(/[^0-9+]/g, ''), country: st.country, gender: st.gender, seats: +st.seats, dir: st.dir,
      date: $('date').value, stop: stopName(), time: (stops().find(s => s.name === $('stop').value) || {}).time || '', pay: st.pay, cur: d.cur, rate: d.rate, total: t, taken: k, totalInr: inr,
      takenInr: full ? inr : Math.round(k / d.rate * 100) / 100, part: full ? 0 : 1, note: $('note').value.trim(), addr: $('addr').value.trim(), agent: $('agent').value.trim().toUpperCase(), ...(agRate !== null && $('agent').value ? { agRate } : {}), ...(pin() ? { sid: B.sid, seatNos: B.sel.slice(), seatL: B.labels(), people: B.people(), expect: fareInr(), must: B.old ? 0 : 1, ...(B.mine() ? { own: 1 } : {}), ...(B.anyMine() ? { stn: cfg.sid } : {}) } : {}) };
  }

  /* ---------- the paper ---------- */
  let logo = '';
  /* the same lines as PosPrinter::SLIP_CSS on the server (tests/bp1-big-print-test.php) */
  const CSS = `
body{margin:0;width:72mm;font:600 14.5px/1.22 "Segoe UI","Nirmala UI","Noto Sans Devanagari",Arial,sans-serif;color:#000;background:#fff}
*{box-sizing:border-box}
.hd{display:flex;align-items:center;justify-content:center;gap:7px;margin:0 0 4px}.hd .logo{margin:0}.hd h1{text-align:left}
h1{font-size:16px;line-height:1.1;margin:0;text-align:center;font-weight:900}
.logo{display:block;margin:0 auto 3px;height:9mm;max-width:24mm;image-rendering:auto}
.c{text-align:center}.sm{font-size:12px;line-height:1.15}.b{font-weight:800}
hr{border:0;border-top:2px dashed #000;margin:4px 0}
table{width:100%;border-collapse:collapse}td{padding:1px 0;vertical-align:baseline}td:last-child{text-align:right;font-weight:800;padding-left:6px;overflow-wrap:break-word}.n{white-space:nowrap}.two td{white-space:nowrap}
.no,.pnr{font-size:20px;line-height:1.15;font-weight:900;text-align:center;letter-spacing:.02em;margin:1px 0}
.inv{background:#000;color:#fff;text-align:center;font-size:17px;line-height:1.2;font-weight:900;padding:3px;margin:3px 0}
.nm{font-size:25px;font-weight:900;line-height:1.12;margin:2px 0;overflow-wrap:anywhere}
.top{display:flex;gap:7px;align-items:stretch;margin:3px 0}.top small{display:block;font-size:12px;line-height:1.1;font-weight:700}.when{flex:1 1 0;min-width:0}.when b{display:block;font-size:24px;line-height:1.08;font-weight:900}
.seat{border:3px solid #000;border-radius:6px;padding:2px 6px;text-align:center;flex:0 1 auto;min-width:27mm;max-width:40mm}.seat b{display:block;font-size:38px;line-height:1.02;font-weight:900;overflow-wrap:anywhere}.seat.many b{font-size:25px}
.bus{font-size:23px;line-height:1.12;font-weight:900}.rt{font-size:18px;line-height:1.2;font-weight:900}
.qrs{display:flex;justify-content:space-around;align-items:flex-start;gap:6px;margin:2px 0 0}.qrs div{text-align:center;font-size:12px;line-height:1.15;font-weight:800;max-width:35mm}
.qr{display:block;margin:0 auto 1px;width:23mm;height:23mm;max-width:100%;image-rendering:pixelated}
.tot td,.big{font-size:22px;line-height:1.15;font-weight:900}
.seal{display:flex;align-items:center;justify-content:center;gap:8px;border:2px solid #000;border-radius:8px;padding:2px 6px;margin:3px 0;font-size:12px;line-height:1.2;font-weight:700}.seal img{height:11mm;max-width:22mm;filter:grayscale(1) contrast(3)}.seal b{font-size:17px;white-space:nowrap}
.box{border:2px solid #000;padding:2px 4px;text-align:center;font-weight:900;font-size:14.5px;line-height:1.2;margin:2px 0}.box .sm{font-weight:700}
`;
  const paperDoc = body => '<!doctype html><html lang="ne"><head><meta charset="utf-8"><style>@page{margin:0}' + CSS + '</style></head><body>' + body + '</body></html>';
  /* owner, 28 Dec 2026: only the logo (the one with TM) on top, no company name beside it. The legal line is at the foot. */
  const headHtml = d => (logo ? '<div class="c"><img src="' + logo + '" alt="" style="height:17mm;max-width:52mm"></div>' : '<h1>' + esc(d.title) + '</h1>') + '<div class="c b">' + esc([d.town, d.phone].filter(Boolean).join(' · ')) + '</div>' + (d.addr ? '<div class="c sm b">' + esc(d.addr) + '</div>' : '');
  const lawHtml = d => '<div class="c sm">' + esc([d.title, d.reg].filter(Boolean).join(' · ')) + '</div>';
  const placeQr = d => d.qr ? '<div><img class="qr" src="' + d.qr + '" alt="">' + (d.qrb ? 'फेरि टिकट' : 'काउन्टर') + '<br>' + esc(d.town) + '</div>' : '';
  const tr = (a, b, c) => b === '' || b == null ? '' : '<tr' + (c ? ' class="' + c + '"' : '') + '><td>' + a + '</td><td' + (/\d/.test(b) && String(b).length < 17 ? ' class="n"' : '') + '>' + esc(b) + '</td></tr>';
  function billHtml(b, again) {
    const d = Object.assign(desk(b.cc), { name: b.cn || desk(b.cc).name }), pq = placeQr(d);
    return paperDoc(headHtml(d) + '<hr><div class="inv">अफलाइन ticket · OFFLINE TICKET</div><div class="no">' + esc(b.no || 'नमुना · SAMPLE') + '</div>' +
      (b.id ? '<div class="c sm">कोड · Code <b>' + esc(b.id.slice(0, 8).toUpperCase()) + '</b></div>' : '') + '<div class="nm c">' + esc(b.name || '—') + '</div>' + (b.own ? '<div class="top"><div class="seat many" style="max-width:none;flex:1"><small>सिट · SEAT</small><b>' + esc(b.seatL.join(', ')) + '</b></div></div>' : '') + '<table>' +
      tr('मोबाइल', (b.phone && b.country === 'NP' ? '+977 ' : b.phone ? '+91 ' : '') + b.phone) + tr('यात्रा', b.dir === 'toNepal' ? 'भारत → नेपाल' : 'नेपाल → भारत') + tr('मिति · Date', nice(b.date)) +
      tr('चढ्ने · Pickup', b.stop + (b.time ? ' ' + b.time : '')) + tr('सिट · Seats', b.seats + ' जना') + (b.seatL && b.seatL.length && !b.own ? tr('मागेको सिट (पक्का होइन)', b.seatL.join(', ')) : '') + '</table><hr><table>' + tr('जम्मा · Total', cash(b.total, b.cur), 'tot') +
      tr('लिएको · ' + (PAY[b.pay] || ''), cash(b.taken, b.cur)) + (b.part ? tr('बाँकी · Balance', cash(b.total - b.taken, b.cur)) : '') + '</table>' +
      (b.own ? '<div class="box">यो सिट पक्का छ<br><span class="sm">Seat reserved by this counter · PNR नेट आएपछि</span></div>' : '<div class="box">सिट र पक्का टिकट नेट आएपछि<br><span class="sm">Not the final ticket — the seat comes with internet</span></div>') +
      (pq ? '<div class="qrs">' + pq + '</div>' : '') + (b.note ? '<div class="sm">' + esc(b.note) + '</div>' : '') + '<div class="c sm">' + (d.foot ? '<b>' + esc(d.foot) + '</b><br>' : '') + nice(day(0, b.at)) + ' ' + clock(b.at || Date.now()) + (b.op ? ' · ' + esc(b.op) : '') + (again ? ' · दोस्रो प्रति · COPY' : '') + '</div>' + lawHtml(d));
  }
  /* the printer's test: laid out as the real ticket (admin/ticket-80mm.php), TEST all over it, no booking behind it */
  const TESTQR = 'data:image/png;base64,iVBORw0KGgoAAAANSUhEUgAAAJQAAACUCAIAAAD6XpeDAAAACXBIWXMAAA7EAAAOxAGVKw4bAAADl0lEQVR4nO2dy27jMAwA14v+/y+nV10EkCUpe5yZY1aRtBmwhN7X5/P5J0z+390B+TvKA6M8MMoDozwwygOjPDA/u3+4rqu9sd2Ycm1rLbPrQ6RMpHy2PxFO/m5GHhjlgVEemG3OW6nMf+5yQCTP7T6vfDfSh0j/I7/JxO+2YuSBUR4Y5YEJ5byV7LgqUmaizkhblXyZpev/uGLkgVEeGOWBSee8u8jOc1Y+39X/NIw8MMoDozwwt+W8iXW1yjiv0s+7MPLAKA+M8sCkc17X3/3KvpJsfybW/7J9mMiXRh4Y5YFRHphQzpvYi9g1D/mEz3dM/G4rRh4Y5YFRHpjrafN1ESrjwiyVedFpjDwwygOjPDDbnDc9Ttq1tVLJZ08457cysX5p5IFRHhjlgQmN807mg0j92Xoq58qzuTNbfwTPpL8Q5YFRHpjQOC9L13pY13ioMsbqyt8T7Rp5YJQHRnlgSmcVJs4YdOXCSvmT+1wq64JGHhjlgVEemLa5zS4m7sDsomtOclen47wvQnlglAcmdMf0yTnGifLT94qtTO/3WTHywCgPjPLApPdtRspM75PclYlwct5yR9f8p5EHRnlglAcmfSZ9/fs7kZOydN3Duauz697qHZU9REYeGOWBUR6Y0ltClbHgxD6Uyjzh9LtFOyrrlEYeGOWBUR6Y9B6WiXPoXXOnE1TanR7jGnlglAdGeWBG9m1W1vZOzoV25fsKlflhIw+M8sAoD0x6bjOSA7ruZT65NpbNN13j1x3u23w5ygOjPDCPGOdl26qsBU7fcxZpt+uchpEHRnlglAcm/a7CybW6t67hde1xNfLAKA+M8sCUct7K9Dxets5s/V1riifv1zbywCgPjPLAtO3b3DGx7lUZF058N1t/F0YeGOWBUR6YtrnN6XcJVu5an+vCe1hEeWSUB+YR76RPr+1N75fpWsPzrMIXoTwwygMTumO6i+l3BrJ1TuyROXlvmZEHRnlglAemdPdYhEouidyHuZI9SzdBtq1Kn408MMoDozww6Tdjn3C+rYuJtxq6ypvzXo7ywCgPTOmd9AoT+xsr90rv6sl+N9KfrjOORh4Y5YFRHpjbcl72HZ+JvSSVfaddYzvfVfhSlAdGeWBKb8aGGhjY35gtP/G+a9dbSLvvOrf5cpQHRnlg0m/GdtG1njc9/psoH8G5zZejPDDKA/OI83nyN4w8MMoDozwwygOjPDDKA6M8ML/UYiIwnM2eNgAAAABJRU5ErkJggg==';
  function testHtml(where) {
    const d = desk(), now = new Date(), q = d.qr || TESTQR;
    return paperDoc(headHtml(d) + (where ? '<div class="inv">' + esc(where) + '</div>' : '') + '<div class="inv">TEST-0000 · नमुना</div><div class="nm c">TEST राम बहादुर थापा</div>' +
      '<div class="top"><div class="seat"><small>सिट · SEAT</small><b>A1</b><small>तल्लो · Lower</small></div><div class="when"><small>मिति · DATE</small><b>' + esc(now.toLocaleDateString('en-GB', { day: 'numeric', month: 'short' }) + ' ' + now.toLocaleDateString('en-GB', { weekday: 'short' })) + '</b><small>समय · TIME</small><b>13:00</b></div></div>' +
      '<div class="bus c">GJ-00-TEST-0000</div><div class="rt c">Surat → Rupaidiha</div><table>' + tr('चढ्ने · Pickup', 'Surat 13:00') + tr('ओर्लने · Drop', 'Rupaidiha') + '<tr class="two"><td>आइपुग्ने · Report <b>12:00</b></td><td>☎ 9800000000</td></tr></table>' +
      '<style>' + GO + '</style><div class="go"><div class="no"><small>चढ्ने नम्बर · BOARDING</small><b>4827</b><small>बस चढ्दा यो नम्बर भन्नुहोस्</small></div><div class="q"><img class="qr" src="' + q + '" alt="">' + (d.qrb ? 'फेरि टिकट' : 'चढ्ने ठाउँ') + '<br>' + esc(d.qr ? d.town : 'TEST') + '</div></div>' +
      '<table>' + tr('जम्मा · Total', cash(2200, d.cur), 'tot') + tr('नगद · Cash', cash(2200, d.cur)) + '</table><div class="box">TEST — यो टिकट होइन</div>' +
      '<div style="display:flex;justify-content:space-between"><span>|←</span><span class="sm">दुवै किनारा देखिनुपर्छ · ' + nice(day()) + ' ' + clock(now) + '</span><span>→|</span></div>' + lawHtml(d));
  }
  /* the boarding number's box, the same line as in includes/slip80.php */
  const GO = '.go{display:flex;align-items:center;justify-content:space-between;gap:7px;margin:3px 0}.go .no{flex:1 1 0;min-width:0;border:3px solid #000;border-radius:8px;padding:3px 4px;text-align:center}.go small{display:block;font-size:12px;line-height:1.2;font-weight:800}.go .no b{display:block;font-size:46px;line-height:1.05;font-weight:900;letter-spacing:4px;margin-right:-4px}.go .q{flex:0 0 auto;margin:0 auto;text-align:center;font-size:12px;line-height:1.15;font-weight:800;max-width:34mm}.go .qr{width:26mm;height:26mm}';
  /* pe1: the roll's width comes from the printer itself (the Windows driver says it); without an answer it is 80 mm */
  /* op2 (2 Jan 2027): "print at the ticket's counter" means another counter's ticket, or a phone with no printer. This device's own counter
     with a printer of its own prints here: sent round by the internet, the paper of the office PC never came. */
  let prnHere = false; const far = cc => cfg.out === 'desk' && !!cc && !(W && prnHere && cc === cfg.code);
  let mm = 80; const roll = () => cfg.paper === '58' || (cfg.paper === 'auto' && mm === 58) ? '58' : cfg.paper === 'auto' ? '80' : cfg.paper;
  const prof = () => ({ paper: roll() === '58' ? 58 : 80, size: cfg.size, v: 2, dark: +cfg.ink, copies: +cfg.copies, via: cfg.via, auto: 0, close: 0, baud: 115200 });
  let line = Promise.resolve();
  /* one paper at a time; resolves true when the printer took it */
  function print(html, to) { const p = line.then(() => printNow(html, to)); line = p.catch(() => {}); return p; }
  async function printNow(html, to) {
    const trial = W && to && to.startsWith('try:') ? to.slice(4) : '', wide = !trial && (cfg.paper === 'letter' || cfg.paper === 'a4'), f = $('slip');
    if (wide) {
      const css = '<style>@page{size:' + (cfg.paper === 'a4' ? 'A4' : 'letter') + ';margin:12mm}html{background:#fff}body{width:86mm!important;margin:0 auto!important;zoom:1.45!important;filter:grayscale(1);box-shadow:none!important}.np{display:none!important}</style>';
      html = html.replace(/@page\s*\{[^}]*\}/g, '').replace('</head>', css + '</head>');
      if (W) { await W.call('page', { html, paper: cfg.paper, copies: +cfg.copies, to: to || '' }); return true; }
    }
    await new Promise(ok => { f.onload = ok; f.srcdoc = html; });
    const doc = f.contentDocument, p = prof();
    await Promise.all(Array.from(doc.images).map(i => i.decode ? i.decode().catch(() => {}) : 0));
    if (!wide) { ShgPrinter.set('POS', p); ShgPrinter.apply(doc, 'POS', { print: false }); }
    if (wide || (!W && p.via === 'dialog')) { for (let i = 0; i < p.copies; i++) f.contentWindow.print(); return true; }
    /* pe1: one passenger, one paper, a cut after each */
    const tk = [...doc.querySelectorAll('.tk')], many = tk.length > 1 ? tk.length : 1;
    for (let i = 0; i < many; i++) {
      if (many > 1) tk.forEach((x, k) => { x.style.display = k === i ? '' : 'none'; });
      const fail = m => new Error((many > 1 ? 'यात्रु ' + (i + 1) + '/' + many + ' मा रोकियो — ' : '') + m), r = await ShgPrinter.raster(doc, p);
      if (W) { try { await (trial ? W.call('try', { w: r.w, h: r.h, bits: b64(r.bits), id: trial }) : W.call('print', { w: r.w, h: r.h, copies: p.copies, bits: b64(r.bits), to: to || '', job: uuid() })); } catch (e) { throw fail(e.message); } continue; }
      const sent = { n: 0 };
      try { await ShgPrinter.send(ShgPrinter.escpos(r, p.via === 'rawbt' ? 1 : p.copies), p, sent); }
      catch (e) { throw fail((sent.n ? ShgPrinter.SAY.half : ShgPrinter.SAY[e && e.code]) || ShgPrinter.SAY.busy); }
      if (many > 1 && p.via === 'rawbt') await sleep(1500);
    }
    return true;
  }
  function b64(u) { let s = ''; for (let i = 0; i < u.length; i += 32768) s += String.fromCharCode.apply(null, u.subarray(i, i + 32768)); return btoa(s); }
  const notPrinted = e => say('प्रिन्ट भएन: ' + (e && e.message || e) + ' — "काटेका" मा गएर फेरि प्रिन्ट गर्नुहोस्।', 'bad');

  /* the real ticket: the server's own 80 mm slip, kept so it prints again with no internet */
  async function ticketHtml(pnr, key) {
    try {
      const r = await fetch('/admin/ticket-80mm.php?pnr=' + encodeURIComponent(pnr), { credentials: 'same-origin', cache: 'no-store' });
      const t = await r.text();
      if (r.ok && t.includes('class="pnr"')) {
        const d = new DOMParser().parseFromString(t, 'text/html'); d.querySelectorAll('script,.np').forEach(x => x.remove());
        const html = '<!doctype html>' + d.documentElement.outerHTML;
        DB.put({ id: 'tk:' + key, t: 'ticket', day: day(), html }).catch(() => {});
        return html;
      }
      if (r.ok || r.status === 404) throw new Error(t.length < 200 ? t : 'टिकट खुलेन · Ticket did not open');
    } catch (e) { if (!(e instanceof TypeError) && e.message) { const k = await DB.get('tk:' + key).catch(() => null); if (!k || !k.html) throw e; return k.html; } }
    const k = await DB.get('tk:' + key);
    if (!k || !k.html) throw new Error('यो टिकट नेट आएपछि मात्र प्रिन्ट हुन्छ');      // empty = the ticket changed after it was kept
    return k.html;
  }
  async function printTicket(b, html) {
    if (far(b.cc)) { b.tkp = 1; await save(b); return L.remote(b.pnr, b.cc); }
    if (html && html.includes('class="pnr"')) { const d = new DOMParser().parseFromString(html, 'text/html'); d.querySelectorAll('script,.np').forEach(x => x.remove()); html = '<!doctype html>' + d.documentElement.outerHTML; DB.put({ id: 'tk:' + b.id, t: 'ticket', day: day(), html }).catch(() => {}); } else html = null;
    await print(html || await ticketHtml(b.pnr, b.id)); b.tkp = 1; await save(b);
  }
  /* tl1: a ticket that has changed, or may have: its kept copies say the old seat or the old balance and must not print again */
  async function forget(pnr) { for (const k of [pnr].concat(bills.filter(b => b.pnr === pnr).map(b => b.id))) await DB.put({ id: 'tk:' + k, t: 'ticket', day: day(), html: '' }).catch(() => {}); }
  /* the changed ticket's new paper; html = the server's. No html and no net = "not printed", never the kept one */
  async function printNew(pnr, dc, html, ok) {
    await forget(pnr);
    if (!html || !html.includes('class="pnr"') || far(dc)) return printPnr(pnr, dc);
    const d = new DOMParser().parseFromString(html, 'text/html'); d.querySelectorAll('script,.np').forEach(x => x.remove()); html = '<!doctype html>' + d.documentElement.outerHTML;
    DB.put({ id: 'tk:' + pnr, t: 'ticket', day: day(), html }).catch(() => {});
    try { await print(html); say(ok, 'ok'); } catch (e) { notPrinted(e); }
  }
  async function printPnr(pnr, dc) { try { if (far(dc)) await L.remote(pnr, dc); else { await print(await ticketHtml(pnr, pnr)); say('🖨️ ' + pnr + ' प्रिन्टरमा पठाइयो', 'ok'); } } catch (e) { notPrinted(e); } }

  /* ---------- dr1: the cash drawer on the printer's cable ----------
     It opens for a NEW ticket whose money came in cash, once a bill, or by hand with a reason. Never for UPI / eSewa / bank, a
     reprint, a cancel, a reload or an error. Written down BEFORE the pulse: what cannot be kept does not open. The office reads it
     in the activity log (api/pos-drawer.php); with no internet it waits here. */
  const PULSE = new Uint8Array([27, 112, 0, 25, 120]), openings = [];
  const drawerWay = () => W ? !window.__shgAndroid : cfg.via !== 'dialog' && ShgPrinter.can(cfg.via);
  const hasDrawer = () => !!+cfg.drawer && drawerWay() && !far(cfg.code) && !(live.staff && live.staff.role === 'agent');
  let kickedAt = 0;
  async function kick(why, b, reason) {
    if (!hasDrawer()) return false;
    const soon = Date.now() - kickedAt < 3000; if (soon && !b) { say('दराज भर्खरै खुल्यो — ३ सेकेन्ड पर्खिनुहोस्', 'bad'); return false; }
    kickedAt = Date.now(); const d = desk();
    const e = { id: 'dr:' + uuid(), t: 'drawer', day: day(), at: new Date().toISOString(), why, reason: reason || '', no: b ? b.no : '', pnr: b ? b.pnr || '' : '', amt: b ? b.taken : 0, cur: b ? b.cur : d.cur, cc: b ? b.cc : d.code, op: cfg.op, res: soon ? 'already' : 'try', sent: 0 };
    await DB.put(e); openings.push(e);
    if (!soon) {
      const job = line.then(async () => { if (W) await W.call('drawer', {}); else { if (cfg.via === 'rawbt') await sleep(1500); await ShgPrinter.send(PULSE, prof(), { n: 0 }); } }); line = job.catch(() => {});
      try { await job; e.res = 'open'; } catch (x) { e.res = 'fail'; say('नगदको दराज खुलेन — साँचोले खोल्नुहोस्। · Drawer did not open', 'bad'); }
      await DB.put(e).catch(() => {});
    }
    tellDrawer(); return e.res !== 'fail';
  }
  /* a new cash ticket: marked first, so nothing can open it a second time for the same bill */
  async function cashIn(b, paper) {
    if (b.dw || b.pay !== 'cash' || !(b.taken > 0) || !hasDrawer()) return;
    b.dw = 1; await save(b); await Promise.race([paper, sleep(4000)]); await kick('sale', b);
  }
  async function openByHand() {
    const r = await ask('दराज किन खोल्ने? · Why?', '<p>यो अफिसको रेकर्डमा बस्छ।</p>', [['खुद्रा दिन · Change', 'change', 'dark'], ['बाँकी पैसा लिन · Balance', 'balance', 'dark'], ['फिर्ता दिन · Refund', 'refund', 'dark'], ['गन्ती / दिन बन्द · Count', 'count', 'dark'], ['रद्द', null]]);
    if (r && await kick('manual', null, r)) say('💵 दराज खुल्यो', 'ok');
  }
  let telling = false;
  async function tellDrawer() {
    if (telling || !live.net || !live.staff || live.staff.role === 'agent') return; telling = true;
    try {
      for (let g = 0; g < 20; g++) {
        const l = openings.filter(e => !e.sent && e.res !== 'try').slice(0, 25); if (!l.length) break;
        const r = await api('/api/pos-drawer.php', { events: l.map(({ id, at, why, reason, no, pnr, amt, cur, cc, op, res }) => ({ id, at, why, reason, no, pnr, amt, cur, cc, op, res })) });
        if (!r.ok || !(r.data.kept || []).length) break;
        for (const e of l) if (r.data.kept.includes(e.id)) { e.sent = 1; await DB.put(e); }
      }
    } catch (e) { /* the next round */ } finally { telling = false; }
  }

  /* ---------- selling ---------- */
  async function save(b) { await DB.put(b); }
  function nextNo(d) { const pre = d.code + cfg.pc + '-' + day().slice(2).replace(/-/g, '') + '-'; let m = 0; bills.forEach(b => { if (b.no && b.no.startsWith(pre)) m = Math.max(m, +b.no.slice(pre.length) || 0); }); return pre + String(m + 1).padStart(3, '0'); }
  function mark(id, bad) { $(id).classList.toggle('bad', bad); if (bad) $(id).focus(); return bad; }
  /* the price typed is not the fare: put it right, or (lower, inside the office's limit) give it as a discount */
  function price(right, b, fare) {
    const off = fare - b.totalInr, max = fare * ((setup && setup.maxDisc) || 0) / 100, may = off > 1 && off <= max + 1, a = [['रद्द', null], ['ठीक पार्ने', 1, may ? '' : 'dark']];
    if (may) a.push([cash(Math.round(off * b.rate), b.cur) + ' छुट दिने', 'disc', 'dark']);
    return ask('भाडा ' + cash(right, b.cur) + ' हो', '<p>तपाईंले ' + esc(cash(b.total, b.cur)) + ' लेख्नुभएको छ।' + (off > 1 && !may ? ' छुट ' + esc(cash(Math.round(max * b.rate), b.cur)) + ' सम्म मात्र मिल्छ।' : '') + '</p>', a);
  }
  /* `way` = the button pressed on the form, cash or upi; without it the money step asks */
  async function sell(paid, way) {
    if (selling || (page === 'seat' && !pin())) return; const forAsk = asking;
    if (!cfg.code) { go('set'); say('पहिले यो PC को काउन्टर छानेर सेभ गर्नुहोस्।', 'bad'); return; }
    const b = draft();
    if (mark('name', b.name.length < 2)) return say('यात्रुको नाम लेख्नुहोस् · Enter the name', 'bad');
    const digits = b.phone.replace(/\D/g, '');
    /* owner, 27 Dec 2026: no ticket without the passenger's number */
    if (mark('phone', digits.length < 10)) return say('यात्रुको मोबाइल नम्बर चाहिन्छ (१० अंक) — नम्बर बिना टिकट बन्दैन', 'bad');
    if (!b.stop && mark('stopOther', true)) return say('चढ्ने ठाउँ लेख्नुहोस् · Enter the pickup', 'bad');
    if (mark('date', !b.date || b.date < day())) return say('मिति मिलाउनुहोस् · Check the date', 'bad');
    if (mark('total', b.total <= 0)) return say('जम्मा भाडा लेख्नुहोस् · Enter the total', 'bad');
    if (mark('taken', b.taken <= 0)) return say('लिएको पैसा लेख्नुहोस् · Enter the money taken', 'bad');
    const adv = setup && setup.advance;
    if (b.part && adv && !adv.on && mark('taken', true)) return say('अग्रिम मात्र लिने सुविधा बन्द छ — पूरा पैसा लिनुहोस्', 'bad');
    if (b.part && adv && mark('taken', b.takenInr < adv.min)) return say('कम्तीमा ₹' + adv.min + ' अग्रिम लिनुहोस्', 'bad');
    if (b.own) { const w = B.stranger(b) || (live.net && live.staff && live.on ? '' : closed(b)); if (w) return say(w, 'bad', true); }
    if (b.seatNos) b.must = live.net && live.staff && live.on ? 1 : 0;      // the line decides, not the age of the picture: the server says if a berth is gone
    if (forAsk && (forAsk.a.phone === digits || forAsk.a.name.trim().toLowerCase() === b.name.toLowerCase())) b.ask = forAsk.a.id;
    selling = true; $('sellBtn').disabled = $('sellUpi').disabled = true;
    try {
      if (live.net && live.staff && live.on) {
        if (!b.must) say('सिट हेर्दैछ… · Checking the bus…', '', true);
        const p = b.must ? { total: b.expect } : await plan(b);      // a tapped berth already carries its bus and fare
        if (p && p.err) { say(p.err, 'bad'); return; }
        if (p && Math.abs(p.total - b.totalInr) > 1) {
          const right = Math.round(p.total * b.rate), ok = await price(right, b, p.total);
          if (ok === 'disc') b.disc = Math.round((p.total - b.totalInr) * 100) / 100;
          else if (ok) { $('total').value = right; touched.total = true; if (!b.part) { $('taken').value = right; } money(); say('भाडा मिलाइयो — अब फेरि थिच्नुहोस्।', 'ok'); return; } else { state(); return; }
        }
      } else if (fareInr() - b.totalInr > 1) {
        const ok = await price(Math.round(fareInr() * b.rate), b, fareInr());
        if (ok !== 'disc') { if (ok) { touched.total = false; money('fare'); } return; }
        b.disc = Math.round((fareInr() - b.totalInr) * 100) / 100;
      }
      if (!paid) { const k = await E.money(b, way); if (!k) { state(); return; } b.pay = k; }      // pe1: the last question, when all the rest is right
      b.id = uuid(); b.at = new Date().toISOString(); b.day = day(); b.no = nextNo(desk()); b.st = 'queued'; b.tries = 0;
      try { await save(b); } catch (e) { say('ticket सेभ भएन — कागजमा लेख्नुहोस्: ' + e.message, 'bad', true); return; }
      const held = b.must; if (held) { holding = b.id; lock(true); }      // the background sender leaves this one alone
      bills.push(b); if (b.ask) L.billed(b); if (!held) { clearForm(); if (B) B.sold(); }
      if (live.net && live.staff && live.on) {
        say('टिकट बन्दैछ… · Issuing…', '', true);
        await Promise.race([sync(b.id), sleep(15000)]);
        holding = ''; lock(false);
        if (b.code) return void await again1(b);
        if (held) { clearForm(); if (B) B.sold(); }
        if (b.st === 'ticketed') { const paper = cfg.auto ? 0 : printTicket(b, slips.get(b.id)).catch(notPrinted); slips.delete(b.id); done(b); cashIn(b, paper).catch(() => {}); return b; }
        b.must = 0;                                         // no answer in time: the server takes these berths if they are free, else others
        if (b.st === 'failed') {
          state(); go('bills');
          return void ask('टिकट बनेन · No ticket', '<p><b>' + esc(b.name) + '</b></p><p>' + esc(b.reason) + '</p><p>पैसा लिनुभएको छ भने फिर्ता दिनुहोस् वा अर्को मितिमा काट्नुहोस्।</p>', [['ठीक छ', 1, 'dark']]);
        }
      }
      state();
      b.printed = 1; await save(b);
      await print(billHtml(b)).then(() => say('✅ अफलाइन ticket ' + b.no + ' प्रिन्ट भयो। नेट आएपछि टिकट आफैँ आउँछ।', 'ok'), notPrinted);
      cashIn(b).catch(() => {});
    } finally { selling = false; holding = ''; lock(false); $('sellBtn').disabled = $('sellUpi').disabled = false; }
  }
  let holding = '';
  /* while the ticket is being made nothing typed or tapped would be kept: better not to take it */
  function lock(on) { ['f', 'sbMap', 'sbPick'].forEach(i => { $(i).inert = on; }); }
  /* nothing was sold: the berth went, the fare changed, or a rule says no - the form stays as it was typed */
  async function again1(b) {
    if (L) L.fx('no');
    if (b.code === 'FARE' && b.right) { const r = Math.round(b.right * b.rate); if (await ask('भाडा ' + cash(r, b.cur) + ' हो', '<p>सबै सिटको मिलाएर server ले यति देखायो। ठीक पारेर फेरि थिच्नुहोस्।</p>', [['रद्द', null], ['ठीक पार्ने', 1, 'dark']])) { B.fix = b.right; $('total').value = r; touched.total = true; if (!b.part) $('taken').value = r; money(); } state(); return; }
    say(b.reason || 'यो सिट मिलेन', 'bad', true); if (B) await B.load(1);
  }
  function done(b) {
    if (L) L.fx('ok');
    say('✅ ' + b.name + ' · सिट ' + b.got.join(', ') + ' · ' + b.pnr, 'ok');
    document.dispatchEvent(new CustomEvent('shg:sold', { detail: b }));      // tl1: its link, while the passenger is here (act.js)
    if (page === 'bills') drawBills();
  }
  /* a passenger's own request, sold like any other ticket; `after` gets the ticket number */
  async function sellAsk(a, pay, shown) {
    if (selling) return say('एकछिन — अघिल्लो टिकट बन्दैछ', 'bad');
    go('seat'); await B.at(a.date, a.dir); if (a.sid && B.sid !== a.sid) { B.sid = a.sid; await B.load(); }
    B.sel = (a.seatNos || []).filter(s => B.seat(s) && B.seat(s).s === 'open'); const ok = (!a.sid || B.sid === a.sid) && B.sel.length === a.seats;
    if (!ok) B.sel = [];
    B.sel.forEach(s => { B.gens[s] = a.gender; });
    Object.assign(st, { dir: a.dir, country: a.country, gender: a.gender, seats: String(a.seats), pay: pay || 'cash' });
    if (!ok) go('sell'); else { B.form(); B.paint(); $('sbSide').classList.add('full'); }
    $('date').value = a.date; $('name').value = a.name; $('phone').value = a.phone; fillStops(); if (stops().some(s => s.name === a.stop)) $('stop').value = a.stop; other(); touched = { total: false, taken: false }; segs(); money('fare');
    asking = { a };
    if (!ok && (a.seatNos || []).length) return say('मागेको सिट गयो — अर्को सिट दिएर "टिकट काट्ने" थिच्नुहोस्।', 'bad', true);
    const now = num($('total').value); if (pay && shown && Math.abs(now - shown) > 1) return say('यो मितिको भाडा ' + cash(now, desk().cur) + ' हो (कागजमा ' + cash(shown, desk().cur) + ' थियो)। पैसा मिलाएर "टिकट काट्ने" थिच्नुहोस्।', 'bad', true);
    if (pay) await sell(true);
  }
  let asking = null;
  /* st1: what one line said goes into the form; on tapped berths the bus, the day and the number of seats are already chosen */
  /* answers what it could not put into the form */
  function fill(x) {
    const left = [], on = pin(), date = /^\d{4}-\d\d-\d\d$/.test(x.date || '') ? x.date : '', dir = ['toNepal', 'toIndia'].includes(x.dir) ? x.dir : '', n = +x.seats || 0;
    if (x.name) $('name').value = x.name.trim(); if (x.phone) $('phone').value = x.phone; if (x.country) st.country = x.country;
    if (['Male', 'Female'].includes(x.gender)) { st.gender = x.gender; if (on) { (B.sel.length > 1 ? B.sel.slice(0, 1) : B.sel).forEach(s => { B.gens[s] = x.gender; }); } }
    if (on) { if (date && date !== B.date) left.push('मिति ' + nice(date) + ' (छानेको सिट ' + nice(B.date) + ' को हो)'); if (dir && dir !== B.dir) left.push('जाने दिशा'); if (n > 1 && n !== B.sel.length) left.push(n + ' सिट (' + B.sel.length + ' छानिएको छ)'); }
    else { if (dir) st.dir = dir; if (n >= 1 && n <= 6) st.seats = String(n); else if (n > 6) left.push(n + ' सिट (एक ticket मा ६ सम्म)'); if (date && date >= day()) $('date').value = date; else if (date) left.push('मिति'); }
    fillStops(); const want = String(x.stop || '').split(' @ ')[0].toLowerCase(), s = want && stops().find(y => y.name.toLowerCase() === want || y.name.toLowerCase().startsWith(want) || want.startsWith(y.name.toLowerCase())); if (s) { $('stop').value = s.name; other(); } else if (want) left.push('चढ्ने ठाउँ ' + x.stop);
    ['name', 'phone'].forEach(i => $(i).classList.remove('bad')); touched = { total: false, taken: false }; if (on) { B.form(); B.paint(); } segs(); money('fare'); (!$('name').value ? $('name') : !$('phone').value ? $('phone') : $('sellBtn')).focus(); return left;
  }
  function clearForm() { asking = null; agRate = null; wipe(); ['name', 'phone', 'note', 'agent', 'addr', 'stopOther', 'line'].forEach(i => { $(i).value = ''; }); st.seats = '1'; st.gender = 'Male'; touched = { total: false, taken: false }; segs(); money('fare'); if (matchMedia('(pointer:fine)').matches && page === 'sell') $('name').focus(); }

  /* ---------- the server ---------- */
  let token = '';
  async function api(path, body) {
    const c = new AbortController(), t = setTimeout(() => c.abort(), 25000);
    try {
      const o = { credentials: 'same-origin', cache: 'no-store', signal: c.signal };
      if (body) {
        const fresh = !token; if (fresh) { const k = await (await fetch('/api/csrf.php', o)).json(); token = (k.data && k.data.csrf) || ''; }
        Object.assign(o, { method: 'POST', headers: { 'Content-Type': 'application/json', 'X-CSRF-Token': token }, body: JSON.stringify(body) });
        const r1 = await fetch(path, o);
        if (r1.ok || fresh || ![400, 401, 403, 419].includes(r1.status)) { live.net = true; const j = await r1.json(); if (!r1.ok) token = ''; return { http: r1.status, ok: !!j.ok, data: j.data || {}, msg: j.message || j.error || '' }; }
        token = '';                                   // an old token (signed in again since): once more with a new one
        clearTimeout(t); return api(path, body);
      }
      const r = await fetch(path, o), j = await r.json();
      live.net = true;
      return { http: r.status, ok: !!j.ok, data: j.data || {}, msg: j.message || j.error || '' };
    } finally { clearTimeout(t); }
  }
  /* ready before the first ticket, so it does not wait for it */
  async function csrf() { try { if (!token) token = ((await (await fetch('/api/csrf.php', { credentials: 'same-origin', cache: 'no-store' })).json()).data || {}).csrf || ''; } catch (e) { /* asked again at the sale */ } }
  /* os1: this device keeps its counter's own berths (switched on in the setup, one device per counter) */
  /* the list of buses whose berths are ours right now, for the counter this device stands at */
  const ownOk = sid => !!(+cfg.own && setup && setup.ownDesk === cfg.code && (setup.own || []).some(d => d.sid === sid));
  /* with no internet the counter's closing time still counts, or the ticket would be refused later */
  function closed(b) {
    const c = setup && setup.close && setup.close[b.dir]; if (!c || b.date !== day()) return '';
    const t = [c.all, (c.stops || {})[b.stop]].filter(x => x !== null && x !== undefined), n = new Date(Date.now() + 330 * 60000), now = n.getUTCHours() * 60 + n.getUTCMinutes();
    return t.length && now >= Math.min(...t) ? 'आजको बसको बिक्री बन्द भइसक्यो — अर्को मिति छान्नुहोस्' : '';
  }
  const ownQ = () => +cfg.own && cfg.code && cfg.sid ? 'desk=' + encodeURIComponent(cfg.code) + '&st=' + cfg.sid : '';
  async function hello() {
    try {
      if (+cfg.own && !cfg.sid) { cfg.sid = uuid(); await DB.put(cfg); }
      const at = cfg.code, r = await api('/api/pos-setup.php' + (ownQ() ? '?' + ownQ() : ''));
      if (!r.ok) return;
      live.at = Date.now();
      if (!r.data.staff) { live.staff = null; live.on = null; return; }
      live.staff = r.data.staff; live.on = r.data.on;
      if (r.data.own === null && setup) Object.assign(r.data, { own: setup.own, ownDesk: setup.ownDesk, close: r.data.close || setup.close });      // not read this time is not "none"
      setup = Object.assign({ id: 'setup', t: 'setup' }, r.data);
      const mine = setup.desk ? setup.desk.code : lone() ? 'SHG' : '';
      if ((!cfg.code && mine) || (setup.staff.role === 'agent' && cfg.code !== mine)) { cfg.code = mine; await DB.put(cfg); atDesk(); }
      if (!cfg.op) { cfg.op = setup.staff.name; await DB.put(cfg); }
      await DB.put(setup); fillStops(); fillAgents(); money('fare');
      if (+cfg.own && cfg.code && cfg.code !== at) return hello();      // the counter became known just now: its own berths are asked for at once
      if (B && setup.own && setup.own.length) B.keep(setup.own);
    } catch (e) { live.net = false; live.staff = live.staff || undefined; }
  }
  /* what the server would sell right now: the true fare, or why not. null = could not ask */
  async function plan(b) {
    try {
      const r = await api('/api/quick-ticket.php', { action: 'plan', direction: b.dir, date: b.date, boarding: b.stop, seats: b.seats, gender: b.gender, phone: b.phone });
      if (r.ok) { const f = r.data.fare || {}; return f.total ? { total: +f.total } : null; }
      return r.http === 409 || r.http === 422 || r.http === 400 ? { err: r.msg || 'बस भेटिएन' } : null;
    } catch (e) { live.net = false; return null; }
  }
  const slips = new Map();
  const shared1 = { id: '', s: null };      // qr1: the words of the ticket just made, for its WhatsApp press; never kept
  let busy = null, again = false;
  function sync(only) {
    if (busy) { again = true; return only ? busy.then(() => sync(only)) : busy; }
    const run = () => send(only);
    busy = (navigator.locks ? navigator.locks.request('shg-pos-sync', run) : run()).catch(() => {}).then(() => { busy = null; state(); if (page === 'bills') drawBills(); if (page === 'book') drawBook(); if (page === 'seat' && B && B.d) B.paint(); if (again) { again = false; return sync(); } });
    return busy;
  }
  async function send(only) {
    if (!live.staff || !live.on || Date.now() - live.at > 600000) await hello();
    if (!live.net || !live.staff || !live.on) return;
    const tried = new Set();
    for (let guard = 0; guard < 40; guard++) {
      const q = bills.filter(b => (b.st === 'queued' || b.st === 'received') && (only ? b.id === only : b.id !== holding && !tried.has(b.id))).slice(0, 5);
      if (!q.length) break;
      for (const b of q) { tried.add(b.id); b.tries = (b.tries || 0) + 1; }   // at once: from here on a bill can no longer be cancelled
      for (const b of q) await save(b);                                        // and written first: a lost answer still counts as sent
      let r;
      try {
        r = await api('/api/offline-sync.php', { items: q.map(b => ({ uuid: b.id, name: b.name, phone: b.phone, country: b.country, gender: b.gender, seats: b.seats, direction: b.dir, date: b.date, boarding: b.stop, pay: b.pay, cash: b.takenInr, part: b.part, desk: b.cc, disc: b.disc || 0, ...(b.seatNos ? { scheduleId: b.sid, seatNos: b.seatNos, people: b.people, must: only && b.must ? 1 : 0, expect: b.expect, ...(b.own ? { own: 1 } : {}), ...(b.stn && (b.own || (only && b.must)) ? { station: b.stn } : {}) } : {}), slip: only && q[0] && !far(q[0].cc) ? 1 : 0, share: only ? 1 : 0, agent: b.agent, ...(b.bref ? { bankRef: b.bref, ...(b.bsoft ? { bankSoft: 1 } : {}) } : {}), ...(b.agRate !== undefined ? { agentRate: b.agRate } : {}), address: b.addr || '', note: (b.no + ' ' + (b.note || '')).trim(), takenAt: b.at })) });
      } catch (e) { live.net = false; break; }
      if (!r.ok) { if (r.http === 401 || r.http === 403) live.staff = null; else if (r.http === 409) live.on = false; else say(r.msg || 'Server ले लिएन, फेरि पठाइन्छ', 'bad'); break; }
      for (const x of r.data.results || []) {
        const b = bills.find(y => y.id === x.uuid); if (!b) continue;
        b.st = x.status; b.reason = x.reason || '';
        if (x.code && !b.must) { b.st = 'queued'; b.reason = ''; await save(b); continue; }      // its paper is already with the passenger: it goes again, any berth will do
        if (x.code) { if (b.ask) L.back(b); b.st = 'void'; b.code = x.code; b.right = (x.data && x.data.total) || 0; await save(b); continue; }
        if (x.share) { shared1.id = b.id; shared1.s = x.share; }
        if (x.status === 'ticketed') { b.pnr = x.pnr; b.got = x.labels || []; b.srv = x.total; }
        await save(b); if (b.st === 'ticketed' && b.ask) L.sold(b);
        if (x.slip && !cfg.auto) slips.set(b.id, x.slip);      // pb1: the paper came with the answer - no second question to the server before it prints
        if (b.st === 'ticketed' && cfg.auto && !b.tkp) { const p = printTicket(b, x.slip).catch(notPrinted); if (!only) await p; }   // at the counter the next sale does not wait for the paper
      }
      if (only) break;
    }
  }

  /* ---------- bills ---------- */
  const LBL = { queued: 'पठाउन बाँकी', received: 'जाँच्दैछ', ticketed: 'टिकट भयो ✓', failed: 'सिट भएन', rejected: 'फेरि पठाउने', void: 'रद्द', returned: 'पैसा फिर्ता' };
  function drawBills() {
    const q = $('q').value.trim().toLowerCase();
    const l = bills.filter(b => !b.code && (!q || [b.name, b.phone, b.no, b.pnr].some(x => String(x || '').toLowerCase().includes(q)))).sort((a, b) => a.at < b.at ? 1 : -1).slice(0, 150);
    $('list').innerHTML = l.length ? l.map(b => {
      const a = [], B = (k, t, c) => a.push('<button type="button" class="btn ' + (c || '') + '" data-a="' + k + '" data-id="' + b.id + '">' + t + '</button>');
      if (b.st === 'ticketed') { B('tk', '🖨️ टिकट', 'dark'); B('wl', '💬 WhatsApp', 'agreen'); B('cp', '📋 कपी'); B('wa', '📷 फोटो पठाउने'); B('open', 'खोल्ने'); }
      else if (b.st !== 'void' && b.st !== 'returned') { B('bill', '🖨️ ticket', 'dark'); if (b.phone) B('wa', '💬 WhatsApp फोटो', 'agreen'); }
      if (b.st === 'queued' && !b.tries) B('void', 'रद्द', 'red');
      if (b.st === 'rejected') B('retry', '⟳ फेरि पठाउने');
      if (b.st === 'failed' || b.st === 'rejected') { B('redo', 'अर्को मितिमा काट्ने'); B('ret', 'पैसा फिर्ता दिएँ', 'red'); }
      const diff = b.st === 'ticketed' && b.srv != null && !b.part && Math.abs(b.srv - b.takenInr) > 1 ? '<div class="why">Server को भाडा ₹' + esc(b.srv) + ', लिएको ₹' + esc(b.takenInr) + ' — मिलाउनुहोस्</div>' : '';
      return '<div class="bill ' + b.st + '"><div><b>' + esc(b.name) + '</b> <span class="tag">' + LBL[b.st] + '</span><small>' + esc(b.no) + ' · ' + nice(b.day) + ' ' + clock(b.at) + (b.phone ? ' · ' + esc(b.phone) : '') + '</small><small>' + (b.dir === 'toNepal' ? '→ नेपाल' : '→ भारत') + ' · ' + nice(b.date) + ' · ' + esc(b.stop) + ' · ' + b.seats + ' सिट' + (b.pnr ? ' · <b style="font-size:14px">' + esc(b.pnr) + ' · ' + esc((b.got || []).join(', ')) + '</b>' : '') + '</small></div><div class="amt">' + esc(cash(b.taken, b.cur)) + (b.part ? '<small>जम्मा ' + esc(cash(b.total, b.cur)) + '</small>' : '') + '<small>' + esc(PAY[b.pay] || '') + '</small></div>' + (b.reason && b.st !== 'ticketed' ? '<div class="why">' + esc(b.reason) + '</div>' : '') + diff + '<div class="acts">' + a.join('') + '</div></div>';
    }).join('') : '<p class="none">' + (q ? 'भेटिएन · Nothing found' : 'अझै ticket छैन। "सिट" बाट काट्नुहोस्।') + '</p>';
  }
  /* wa2: the picture of the ticket to the passenger's own number; the paper this device kept when there is no internet, and for one not sent yet */
  async function whats(b, s) {
    const d = (b.phone || '').replace(/\D/g, ''), full = d.length === 10 ? (b.country === 'NP' ? '977' : '91') + d : d, no = b.pnr || b.no;
    if (!s && b.pnr && live.net) try { const r = await api('/api/pos-act.php?pnr=' + encodeURIComponent(b.pnr)); if (r.ok) s = r.data.share; } catch (e) { /* no internet */ }
    s = s || {}; const to = (/wa\.me\/(\d{11,15})/.exec(s.wa || '') || [])[1] || full;
    const own = 'S Hari Global: ' + b.name + (b.pnr ? '\nPNR ' + b.pnr + '\nSeat ' + (b.got || []).join(', ') : '\n' + b.no + '\nसिट र पक्का ticket पछि आउँछ') + '\n' + nice(b.date || b.trip) + (b.stop ? ' · ' + b.stop : '') + (b.time ? ' ' + b.time : '');
    return E.whatsapp({ pnr: no, name: b.name, phone: to, text: s.text || own, png: s.png || '', html: async () => b.pnr ? ticketHtml(b.pnr, b.id || b.pnr) : billHtml(b, 1) });
  }
  /* lp1: the words and the link of one ticket. Asked for when the finger comes down (or the mouse comes near), so the press itself
     opens WhatsApp at once; a browser also refuses a window that opens long after the press. Without internet: the short message. */
  const shr = new Map();
  const shareOf = pnr => { const o = shr.get(pnr); if (o && Date.now() - o.at < 120000) return o.p; const p = api('/api/pos-report.php?wa=' + encodeURIComponent(pnr)).then(r => { if (!r.ok || !r.data.wa) throw new Error('x'); const g = shr.get(pnr); if (g) g.v = r.data; return r.data; }); p.catch(() => shr.delete(pnr)); shr.set(pnr, { at: Date.now(), p, v: null }); return p; };
  const words = b => 'S Hari Global: ' + b.name + (b.pnr ? '\nPNR ' + b.pnr : '') + ((b.got || []).length ? '\nSeat ' + b.got.join(', ') : '') + '\n' + nice(b.date || b.trip) + (b.stop ? ' · ' + b.stop : '') + (b.time ? ' ' + b.time : '');
  async function shared(b) {
    if (!b.pnr || !live.net) return {}; const p = shareOf(b.pnr), o = shr.get(b.pnr); if (o && o.v) return o.v;
    try { return await Promise.race([p, sleep(2500).then(() => ({}))]); } catch (e) { return {}; }
  }
  async function link(b) { const s = await shared(b); E.chat({ phone: b.phone, country: b.country, wa: s.wa, text: s.text || words(b) }); }
  async function copyT(b) {
    const s = await shared(b), t = s.text || words(b);
    try { await navigator.clipboard.writeText(t); L.fx('ok'); say('✅ टिकट कपी भयो — जहाँ पनि टाँस्नुहोस्', 'ok'); } catch (e) { ask('यहाँबाट कपी गर्नुहोस्', '<textarea id="cpT" rows="9" readonly style="width:100%">' + esc(t) + '</textarea>', [['भयो', null, 'dark']]); $('cpT').select(); }
  }
  ['pointerover', 'pointerdown'].forEach(n => document.addEventListener(n, e => {
    const b = e.target.closest && e.target.closest('[data-a="wl"],[data-a="cp"],[data-lw],[data-lc]'); if (!b || !live.net || !live.staff) return;
    const x = b.dataset.lw || b.dataset.lc || (bills.find(y => y.id === b.dataset.id) || {}).pnr; if (x) shareOf(x).catch(() => {});
  }, { passive: true }));
  async function act(k, b) {
    if (k === 'tk') await printTicket(b).then(() => say('🖨️ टिकट प्रिन्टरमा पठाइयो', 'ok'), notPrinted);
    if (k === 'bill') await print(billHtml(b, b.printed)).then(() => { b.printed = 1; save(b); say('🖨️ ticket प्रिन्टरमा पठाइयो', 'ok'); }, notPrinted);
    if (k === 'open') site('/admin/booking-view.php?pnr=' + encodeURIComponent(b.pnr));
    if (k === 'wa') await whats(b); if (k === 'wl') await link(b); if (k === 'cp') await copyT(b);
    if (k === 'void' && b.st === 'queued' && !b.tries && await ask('यो ticket रद्द गर्ने?', '<p>' + esc(b.no + ' · ' + b.name + ' · ' + cash(b.taken, b.cur)) + '</p><p>पैसा यात्रुलाई फिर्ता दिनुहोस्।</p>', [['होइन', null], ['रद्द गर्ने', 1, 'red']]) && !b.tries) { b.st = 'void'; await save(b); if (b.ask) L.back(b); }
    if (k === 'ret' && await ask('पैसा फिर्ता दिनुभयो?', '<p>' + esc(b.name + ' · ' + cash(b.taken, b.cur)) + '</p>', [['अझै होइन', null], ['दिएँ', 1, 'dark']])) { b.st = 'returned'; await save(b); }
    if (k === 'retry') { b.st = 'queued'; await save(b); await sync(); }
    if (k === 'redo') {
      if (!await ask('अर्को मितिमा काट्ने?', '<p>यो ticket बन्द हुन्छ र नाम, पैसा नयाँ ticket मा जान्छ। मिति छानेर "टिकट काट्ने" थिच्नुहोस्।</p>', [['होइन', null], ['हो', 1, 'dark']])) return;
      b.st = 'returned'; b.reason = 'नयाँ ticket मा सारियो'; await save(b);
      Object.assign(st, { dir: b.dir, country: b.country, gender: b.gender, seats: String(b.seats), pay: b.pay }); fillStops();
      $('name').value = b.name; $('phone').value = b.phone; $('note').value = b.note || ''; $('addr').value = b.addr || ''; setAgent(b.agent || ''); if (stops().some(s => s.name === b.stop)) $('stop').value = b.stop; other();
      touched = { total: false, taken: false }; go('sell'); segs(); money('fare'); $('date').focus();
    }
    state(); drawBills();
  }

  /* ---------- hisab ---------- */
  const inHand = b => b.st !== 'void' && b.st !== 'returned';
  function sums() {
    const a = $('d1').value, z = $('d2').value, c = $('bc').value, g = {};
    const at = (code, name, cur) => g[code + cur] || (g[code + cur] = { code, name, cur, n: 0, seats: 0, total: 0, cash: 0, online: 0, due: 0, wait: 0, bad: 0, exp: 0, inc: 0, open: 0 });
    const ok = x => x.day >= a && x.day <= z && (!c || x.cc === c);
    const B = bills.filter(b => ok(b) && inHand(b)), M = moves.filter(m => ok(m) && !m.off);
    B.forEach(b => { const s = at(b.cc, b.cn, b.cur); s.n++; s.seats += b.seats; s.total += b.total; s[b.pay === 'cash' ? 'cash' : 'online'] += b.taken; s.due += b.total - b.taken; if (b.st === 'queued' || b.st === 'received' || b.st === 'rejected') s.wait++; if (b.st === 'failed') s.bad++; });
    M.forEach(m => { at(m.cc, m.cn, m.cur)[m.k] += m.amt; });
    return { g: Object.values(g).map(s => Object.assign(s, { hand: s.open + s.cash + s.inc - s.exp })), B, M };
  }
  function drawBook() {
    const cs = new Map(bills.concat(moves).map(x => [x.cc, x.cn])); if (cfg.code) cs.set(cfg.code, desk().name);
    const isLive = st.bk === 'live'; $('live').hidden = !isLive; $('thisPc').hidden = isLive; $('bcF').hidden = isLive; if (isLive) drawLive();
    const v = $('bc').value; $('bc').innerHTML = '<option value="">सबै · All</option>' + [...cs].map(([k, n]) => '<option value="' + esc(k) + '">' + esc(n) + '</option>').join(''); $('bc').value = cs.has(v) ? v : '';
    const s = sums(), T = (l, x, h) => '<div' + (h ? ' class="hero"' : '') + '><span>' + l + '</span><b>' + esc(x) + '</b></div>';
    $('sum').innerHTML = s.g.length ? s.g.map(x => '<h2 class="cn">📍 ' + esc(x.name) + ' <small>(' + x.cur + ')</small></h2><div class="sum">' + T('हातमा नगद · Cash in hand', cash(x.hand, x.cur), 1) + T('ticket / सिट', x.n + ' / ' + x.seats) + T('नगद बिक्री', cash(x.cash, x.cur)) + T('UPI / eSewa / Bank', cash(x.online, x.cur)) + T('खर्च', cash(x.exp, x.cur)) + (x.inc ? T('अरू आम्दानी', cash(x.inc, x.cur)) : '') + (x.open ? T('सुरुको नगद', cash(x.open, x.cur)) : '') + (x.due ? T('यात्रुसँग बाँकी', cash(x.due, x.cur)) : '') + (x.wait ? T('पठाउन बाँकी', x.wait + ' ticket') : '') + (x.bad ? T('सिट नभएको', x.bad + ' ticket') : '') + '</div>').join('') : '<p class="none">यो मितिमा हिसाब छैन।</p>';
    const K = { exp: '− खर्च', inc: '+ आम्दानी', open: 'सुरुको नगद' };
    $('clist').innerHTML = s.M.slice().reverse().map(m => '<div class="row"><span><b>' + K[m.k] + '</b> · ' + esc(m.note || '—') + '<br><small>' + nice(m.day) + ' ' + clock(m.at) + ' · ' + esc(m.cn) + '</small></span><span><b>' + esc(cash(m.amt, m.cur)) + '</b> <button type="button" class="btn red" data-off="' + m.id + '">हटाउने</button></span></div>').join('');
  }
  function bookHtml() {
    const s = sums(), a = $('d1').value, z = $('d2').value;
    return paperDoc(headHtml(desk()) + '<div class="inv">हिसाब · DAY REPORT</div><div class="c b">' + nice(a) + (z !== a ? ' – ' + nice(z) : '') + '</div>' + s.g.map(x => '<hr><div class="nm">' + esc(x.name) + '</div><table>' + tr('ticket / सिट', x.n + ' / ' + x.seats) + tr('जम्मा बिक्री', cash(x.total, x.cur)) + tr('नगद', cash(x.cash, x.cur)) + tr('UPI / अरू', cash(x.online, x.cur)) + (x.due ? tr('यात्रुसँग बाँकी', cash(x.due, x.cur)) : '') + (x.open ? tr('सुरुको नगद', cash(x.open, x.cur)) : '') + (x.inc ? tr('अरू आम्दानी', cash(x.inc, x.cur)) : '') + tr('खर्च', cash(x.exp, x.cur)) + tr('हातमा', cash(x.hand, x.cur), 'tot') + '</table>' + (x.wait ? '<div class="box">' + x.wait + ' ticket पठाउन बाँकी</div>' : '')).join('') + '<hr><div class="sm c">' + nice(day()) + ' ' + clock(Date.now()) + (cfg.op ? ' · ' + esc(cfg.op) : '') + '</div><br>सही · Sign ______________<br>');
  }
  function csv() {
    const s = sums(), q = v => { let t = String(v == null ? '' : v); if (/^[=+\-@\t]/.test(t) && isNaN(+t)) t = "'" + t; return '"' + t.replace(/"/g, '""') + '"'; };
    const rows = [['Bill', 'Date', 'Time', 'Counter', 'Operator', 'Name', 'Mobile', 'Travel date', 'Direction', 'Pickup', 'Seats', 'Pay', 'Currency', 'Total', 'Taken', 'Balance', 'Status', 'PNR', 'Seat no']]
      .concat(s.B.map(b => [b.no, b.day, clock(b.at), b.cn, b.op, b.name, b.phone, b.date, b.dir === 'toNepal' ? 'To Nepal' : 'To India', b.stop, b.seats, b.pay, b.cur, b.total, b.taken, b.total - b.taken, b.st, b.pnr, (b.got || []).join(' ')]))
      .concat(s.M.map(m => ['', m.day, clock(m.at), m.cn, m.op, m.note, '', '', '', '', '', m.k, m.cur, '', m.k === 'exp' ? -m.amt : m.amt, '', '', '', '']));
    if (st.bk === 'live') rows.splice(0, rows.length, ['PNR', 'Date', 'Time', 'Counter', 'Seller', 'Whose', 'Name', 'Mobile', 'Travel date', 'Seats', 'Total', 'Cash', 'Online', 'Discount', 'Balance'], ...rep.list.map(x => [x.pnr, x.at.slice(0, 10), clock(x.at), x.desk, x.by, VIA[x.via] || '', x.name, x.phone, x.trip, x.seats, x.total, x.cash, x.online, x.disc, x.due]));
    const text = '\ufeff' + rows.map(r => r.map(q).join(',')).join('\r\n'), name = 'hisab-' + $('d1').value + '_' + $('d2').value + '.csv';
    if (W) return W.call('csv', { name, text }).then(p => say('✅ सेभ भयो: ' + p, 'ok'), notPrinted);
    const l = document.createElement('a'); l.href = URL.createObjectURL(new Blob([text], { type: 'text/csv' })); l.download = name; l.click(); setTimeout(() => URL.revokeObjectURL(l.href), 9000);
  }

  /* ---------- every counter, from the server ---------- */
  let rep = { rows: [], list: [] }, repN = 0, way = '';
  /* cs1: every ticket says how it was paid and whether its paper came out */
  const WAYS = [['', 'सबै'], ['cash', '💵 नगद'], ['online', '📲 अनलाइन'], ['due', '⏳ बाँकी'], ['np', '🖨️ नछापिएको']], isWay = x => !way || (way === 'np' ? !x.printed : x[way] > 0);
  const SUM = [['tickets', 'टिकट'], ['seats', 'सिट'], ['total', 'जम्मा'], ['cash', 'नगद'], ['online', 'अनलाइन'], ['disc', 'छुट'], ['due', 'बाँकी']], RS = f => f !== 'tickets' && f !== 'seats';
  async function drawLive() {
    const n = ++repN, L = $('live');
    if (!live.net || !live.staff) { L.innerHTML = '<p class="none">' + (live.staff === null ? 'सबै काउन्टरको हिसाब हेर्न एक पटक लगइन गर्नुहोस्।' : 'नेट आएपछि सबै काउन्टरको हिसाब देखिन्छ।') + '</p>'; return; }
    L.classList.add('busy');
    let r; try { r = await api('/api/pos-report.php?from=' + $('d1').value + '&to=' + $('d2').value); } catch (e) { r = { ok: false, msg: 'नेट टुट्यो, फेरि हेर्नुहोस्' }; }
    if (n !== repN) return;
    L.classList.remove('busy');
    if (!r.ok) { L.innerHTML = '<p class="none">' + esc(r.msg || 'खुलेन') + '</p>'; return; }
    rep = r.data; paintLive();
  }
  /* lp1: an agent's ticket, the company's own, or the passenger's - and how many people each agent sent */
  const VIA = { agent: '🤝 एजेन्ट', company: '🏢 कम्पनी', individual: '🙋 यात्रु आफैँ' };
  function viaTable() {
    if (rep.scope === 'own' || !rep.list.length) return '';
    const F = ['tickets', 'seats', 'total', 'cash', 'online', 'due'], add = (m, k, x) => { const o = m.get(k) || Object.fromEntries(F.map(f => [f, 0])); F.forEach(f => { o[f] += f === 'tickets' ? 1 : x[f]; }); m.set(k, o); }, g = new Map(), a = new Map();
    rep.list.forEach(x => { add(g, x.via, x); if (x.via === 'agent') add(a, x.by || '—', x); });
    const rows = (m, t) => [...m].sort((x, y) => y[1].seats - x[1].seats).map(([k, o]) => '<tr><th>' + esc(t(k)) + '</th>' + F.map(f => '<td>' + (RS(f) ? esc(cash(o[f])) : o[f]) + '</td>').join('') + '</tr>').join(''), head = t => '<div class="card tb"><table><thead><tr><th>' + t + '</th><th>टिकट</th><th>मान्छे</th><th>जम्मा</th><th>नगद</th><th>अनलाइन</th><th>बाँकी</th></tr></thead><tbody>';
    return head('कसको टिकट') + rows(g, k => VIA[k] || k) + '</tbody></table></div>' + (a.size ? head('🤝 एजेन्ट अनुसार') + rows(a, k => k) + '</tbody></table></div>' : '') + (rep.more ? '<p class="none">पहिलो 1000 टिकटको मात्र हिसाब। मिति छोटो पार्नुहोस्।</p>' : '');
  }
  const repSum = f => rep.rows.reduce((a, x) => a + x[f], 0);
  function paintLive() {
    const q = ($('lq') ? $('lq').value : '').trim().toLowerCase(), T = (l, x, h) => '<div' + (h ? ' class="hero"' : '') + '><span>' + l + '</span><b>' + esc(x) + '</b></div>';
    const cell = (x, f) => '<td>' + (RS(f) ? esc(cash(x[f])) : x[f]) + (f === 'cash' && x.cur !== 'INR' && x.cashLocal ? '<small>' + esc(cash(x.cashLocal, x.cur)) + '</small>' : '') + '</td>';
    const hit = rep.list.filter(x => isWay(x) && (!q || [x.pnr, x.name, x.phone, x.desk, x.by].some(y => String(y || '').toLowerCase().includes(q))));
    $('live').innerHTML = '<div class="sum">' + T('जम्मा बिक्री · Total', cash(repSum('total')), 1) + T('टिकट / सिट', repSum('tickets') + ' / ' + repSum('seats')) + T('नगद · Cash', cash(repSum('cash'))) + T('अनलाइन · UPI', cash(repSum('online'))) + T('छुट · Discount', cash(repSum('disc'))) + T('बाँकी · Due', cash(repSum('due'))) + (rep.cancelled && rep.cancelled.n ? T('रद्द टिकट / फिर्ता', rep.cancelled.n + ' / ' + cash(rep.cancelled.back)) : '') + '</div>' +
      (rep.rows.length ? '<div class="card tb"><table><thead><tr><th>' + (rep.scope === 'own' ? 'मेरो बिक्री' : 'काउन्टर · Counter') + '</th>' + SUM.map(x => '<th>' + x[1] + '</th>').join('') + '</tr></thead><tbody>' + rep.rows.map(x => '<tr><th>' + esc(x.label) + '</th>' + SUM.map(y => cell(x, y[0])).join('') + '</tr>').join('') + '</tbody></table></div>' : '') + viaTable() +
      '<div class="card tools"><input id="lq" type="search" placeholder="नाम, PNR, काउन्टर खोज्नुहोस्" aria-label="Search tickets" value="' + esc(q) + '"></div><div class="seg ways" role="group" aria-label="Payment">' + WAYS.map(w => '<button type="button" data-way="' + w[0] + '" class="' + (way === w[0] ? 'on' : '') + '" aria-pressed="' + (way === w[0]) + '">' + w[1] + '</button>').join('') + '</div>' +
      (hit.slice(0, 200).map(x => '<div class="bill ' + (x.due > 0 ? '' : 'ticketed') + '"><div><b>' + esc(x.name) + '</b><small>' + esc(x.pnr) + ' · ' + nice(x.at.slice(0, 10)) + ' ' + clock(x.at) + ' · ' + x.seats + ' सिट · यात्रा ' + nice(x.trip) + '</small><small><span class="tag" style="background:' + window.ShgDeskHue(x.dc)[0] + ';color:#fff">📍 ' + esc(x.desk || 'काउन्टर छैन') + '</span>' + (x.by ? ' · ' + esc(x.by) : '') + (VIA[x.via] ? ' <span class="tag via-' + x.via + '">' + VIA[x.via] + '</span>' : '') + '</small><small class="vf' + (x.due > 0 ? ' owe' : '') + '">' + (x.due > 0 ? '⏳ पैसा बाँकी' : '✅ Verified') + (x.printed ? ' · 🖨️ छापियो ' + (x.printed.slice(0, 10) !== day() ? nice(x.printed.slice(0, 10)) + ' ' : '') + clock(x.printed) : ' · कागज छापिएको छैन') + '</small></div><div class="amt">' + esc(cash(x.total)) + '<small>' + [x.cash ? 'नगद ' + cash(x.cash) : '', x.online ? 'अनलाइन ' + cash(x.online) : '', x.disc ? 'छुट ' + cash(x.disc) : '', x.due ? 'बाँकी ' + cash(x.due) : ''].filter(Boolean).map(esc).join('<br>') + '</small></div><div class="acts"><button type="button" class="btn dark" data-lt="' + esc(x.pnr) + '">🖨️ टिकट</button><button type="button" class="btn agreen" data-lw="' + esc(x.pnr) + '">💬 WhatsApp</button><button type="button" class="btn" data-lc="' + esc(x.pnr) + '">📋 कपी</button><button type="button" class="btn" data-path="/admin/booking-view.php?pnr=' + encodeURIComponent(x.pnr) + '">खोल्ने</button></div></div>').join('') || '<p class="none">यो मितिमा टिकट छैन।</p>') +
      (hit.length > 200 || rep.more ? '<p class="none">पहिलो 200 मात्र देखाइयो। खोज्नुहोस् वा मिति छोटो पार्नुहोस्।</p>' : '');
    if (q) { const e = $('lq'); e.focus(); e.setSelectionRange(e.value.length, e.value.length); }
  }
  function liveHtml() {
    const a = $('d1').value, z = $('d2').value;
    return paperDoc(headHtml(desk()) + '<div class="inv">काउन्टर रिपोर्ट · REPORT</div><div class="c b">' + nice(a) + (z !== a ? ' – ' + nice(z) : '') + '</div>' + rep.rows.map(x => '<hr><div class="rt">' + esc(x.label) + '</div><table>' + tr('टिकट / सिट', x.tickets + ' / ' + x.seats) + tr('जम्मा', cash(x.total)) + tr('नगद', cash(x.cash)) + tr('अनलाइन', cash(x.online)) + (x.disc ? tr('छुट', cash(x.disc)) : '') + (x.due ? tr('बाँकी', cash(x.due)) : '') + '</table>').join('') + '<hr><table>' + tr('सबै जम्मा', cash(repSum('total')), 'tot') + tr('नगद', cash(repSum('cash'))) + tr('अनलाइन', cash(repSum('online'))) + '</table><div class="sm c">' + nice(day()) + ' ' + clock(Date.now()) + '</div>');
  }

  /* ---------- manage: the website's own pages; the server decides who may open each ---------- */
  const MAN = [
    ['ticket र चलानी', 0, [['🚌', 'चलानी', 'chalan.php'], ['📋', 'सबै बुकिङ', 'bookings.php'], ['🔎', 'ticket खोज्ने', 'ticket-find.php'], ['🧾', 'धेरै ticket एकै पटक', 'bulk-tickets.php'], ['🔗', 'यात्रुले आफैँ काट्ने लिङ्क', '#blink'], ['↩️', 'रद्द र फिर्ता', 'refunds.php', 1], ['🙂', 'ग्राहक', 'customers.php', 1], ['🤖', 'AI लाई सोध्ने', '#ai']]],
    ['पैसा', 0, [['🧮', 'आजको नगद मिलान', 'day-close.php'], ['💵', 'दराज कहिले खुल्यो', 'activity-log.php?q=drawer.', 1], ['✅', 'Payment जाँच', 'payments.php', 1], ['💰', 'अफिस अनुसार पैसा', 'office-box.php', 1], ['🏦', 'सबै काउन्टरको मिलान', 'branch-cash.php', 1], ['📊', 'रिपोर्ट', 'ops-reports.php', 1]]],
    ['मान्छे र काउन्टर', 1, [['👥', 'कर्मचारी', 'staff.php'], ['💸', 'एजेन्टको दर', '#rate'], ['🤝', 'एजेन्टको सूची', 'agents.php'], ['🏢', 'काउन्टर: नाम, ठेगाना', 'counters.php'], ['🔢', 'काउन्टरको PIN', 'counter-pins.php'], ['🪑', 'कसको कुन काउन्टर', 'people.php'], ['📍', 'लोकेसन लिङ्क (QR)', '#pin'], ['🏠', 'अफिस / पार्किङको नक्सा', 'locations.php']]],
    ['बस', 1, [['🗓️', 'बस चल्ने मिति', 'run-days.php'], ['🚍', 'बस / सिट / भाडा', 'bus-control.php'], ['💺', 'सिट नक्सा', 'seatmap.php'], ['🗺️', 'Live नक्सा', 'map.php'], ['🧭', 'अहमदाबाद आउने बाटो', '#map'], ['🛰️', 'बसमा फोन जोड्ने (GPS)', 'gps-center.php']]],
    ['यो PC / फोन', 0, [['🖨️', 'प्रिन्टर र काउन्टर', '#set'], ['⚙️', 'अरू सेटिङ', 'easy-settings.php', 1]]]
  ];
  /* ag1: an agent's own pages in place of the counter's drawer; the figures on top come from api/pos-me.php */
  const MINE = [['💰', 'मेरो हिसाब', 'agent-home.php'], ['🧾', 'कमिसन, ticket अनुसार', 'agent-statement.php'], ['👥', 'मेरा यात्रु', 'agent-passengers.php']];
  const isAgent = () => !!live.staff && live.staff.role === 'agent';
  let meN = 0;
  async function drawMe() {
    const n = ++meN, box = $('meBox'); if (!box) return;
    let r; try { r = await api('/api/pos-me.php'); } catch (e) { r = { ok: false, msg: 'नेट आएपछि कमिसन देखिन्छ' }; }
    if (n !== meN || !$('meBox')) return;
    if (!r.ok) { $('meBox').innerHTML = '<p class="none">' + esc(r.msg || 'खुलेन') + '</p>'; return; }
    const d = r.data, T = (a, b, c) => '<div' + (c ? ' class="hero"' : '') + '><span>' + a + '</span><b>' + esc(b) + '</b></div>';
    $('meBox').innerHTML = '<div class="sum">' + T('आजको कमिसन', cash(d.today.commission), 1) + T('आजका यात्रु', d.today.heads) + T('यो महिनाको कमिसन', cash(d.month.commission)) + T('यो महिनाका यात्रु', d.month.heads) + (d.give > 0 ? T('कम्पनीलाई दिनुपर्ने', cash(d.give)) : d.get > 0 ? T('कम्पनीबाट पाउनुपर्ने', cash(d.get)) : T('हिसाब', '✅ मिलेको')) + '</div>' + (d.sure ? '' : '<p class="oldn">⚠️ यो हिसाब पूरा मिलेको छैन, अफिसलाई सोध्नुहोस्।</p>') + (d.stop ? '<p class="oldn">⛔ ' + esc(d.stop) + '</p>' : '') + (d.rate ? '<p class="hintp">मेरो दर: ' + esc(d.rate) + '</p>' : '');
  }
  const isOffice = () => !!live.staff && ['superadmin', 'manager'].includes(live.staff.role);
  function drawMan() {
    const tile = x => '<button type="button" class="tile" ' + (x[2] === '#set' ? 'data-go="set"' : x[2] === '#pin' ? 'data-pins="1"' : x[2] === '#rate' ? 'data-rate="1"' : x[2] === '#blink' ? 'data-blink="1"' : x[2] === '#ai' ? 'data-ai="1"' : x[2] === '#map' ? 'data-path="/route-map.php"' : 'data-path="/admin/' + x[2] + '"') + '><i aria-hidden="true">' + x[0] + '</i>' + x[1] + '</button>', L = live.staff;
    $('man').innerHTML = L ? '<div class="card me"><b>' + esc(L.name) + '</b><span>' + (isOffice() ? 'एडमिन — सबै मिलाउन मिल्छ' : 'टिकट, ticket र आफ्नो हिसाब') + '</span></div>' + (isAgent() ? '<div id="meBox" aria-live="polite"><p class="none">हिसाब खुल्दैछ…</p></div>' : '') + MAN.filter(g => !g[1] || isOffice()).map(g => isAgent() && g[0] === 'पैसा' ? [g[0], 0, MINE] : g).map(g => '<h2 class="cn">' + g[0] + '</h2><div class="tiles">' + g[2].filter(x => !x[3] || isOffice()).map(tile).join('') + '</div>').join('')
      : '<div class="card login"><h2>लगइन एक पटक मात्र</h2><p>काउन्टर PIN ले, एजेन्ट ID र password ले खुल्छ।</p><button type="button" class="btn dark wide" data-door="1">लगइन · Sign in</button><button type="button" class="btn wide" data-go="sell">Skip — लगइन बिना ticket काट्ने</button></div>';
    if (isAgent()) drawMe();
  }
  async function pickDesk() {
    if (!isOffice()) return E.door();      // a counter changes with its PIN
    const l = deskList(); if (l.length < 2) return go('set');
    const c = await ask('कुन काउन्टरबाट काट्ने?', '', l.map(d => [d.name, d.code, d.code === cfg.code ? 'dark' : '']));
    if (c && c !== cfg.code) { cfg.code = c; atDesk(); await DB.put(cfg); if (+cfg.own) hello(); say('✅ ' + desk().name, 'ok'); }
  }
  /* signed in: the office without a counter chooses once, then everybody is on the seats */
  async function settle() { if (live.staff && !cfg.code && isOffice() && $('ask').hidden) await pickDesk(); if (live.staff && cfg.code && page === 'set') go('seat'); }
  function atDesk() { st.dir = desk().side === 'NP' ? 'toIndia' : 'toNepal'; st.country = desk().side; fillStops(); touched = { total: false, taken: false }; segs(); money('fare'); state(); if (B) B.at(null, st.dir); if (L) { L.start(); if (page === 'set') L.drawSet(); } }

  /* ---------- setup ---------- */
  const deskRow = c => (setup && ((setup.desks || []).find(d => d.code === c) || (setup.desk && setup.desk.code === c && setup.desk))) || {};
  const canDesk = c => !!(live.net && live.staff && setup && deskRow(c).code && (setup.mayDesk === '*' || setup.mayDesk === c));
  /* the counter's own details to the server, after one look at what changes; true = kept there, so this device keeps no copy */
  async function saveDesk(c) {
    if (!canDesk(c)) return false;
    const r = deskRow(c), v = { name: $('sName').value.trim(), address: $('sAddr').value.trim(), phone: $('sPhone').value.trim(), map: $('sMap').value.trim() }, was = { name: r.name, address: r.addr || '', phone: r.tel || '', map: r.map || '' }, L1 = { name: 'नाम', address: 'ठेगाना', phone: 'फोन', map: 'नक्सा' };
    const ch = Object.keys(v).filter(k => v[k] !== was[k]); if (!ch.length) return true;
    if (!await ask('सबै टिकटमा यही छापिने?', ch.map(k => '<p><b>' + L1[k] + '</b><br>' + esc(was[k] || '(खाली)') + ' → <b>' + esc(v[k] || '(खाली)') + '</b></p>').join(''), [['होइन', null], ['हो, सेभ', 1, 'dark']])) return null;
    let x; try { x = await api('/api/pos-desk.php', Object.assign({ code: c }, v)); } catch (e) { x = { ok: false, msg: 'नेट छैन — फेरि थिच्नुहोस्' }; }
    if (!x.ok) { say(x.msg || 'सेभ भएन', 'bad', true); return null; }
    await hello(); return true;
  }
  function fillSet(code) {
    const list = deskList(), c = code || cfg.code || list[0].code, d = desk(c), o = cfg.desks[c] || {};
    $('sCode').innerHTML = list.map(x => '<option value="' + esc(x.code) + '">' + esc(x.name) + ' (' + esc(x.code) + ')</option>').join(''); $('sCode').value = c;
    $('sPc').value = cfg.pc; $('sTitle').value = d.title; $('sName').value = d.name; $('sOp').value = cfg.op; $('sAddr').value = d.addr; $('sPhone').value = d.phone; $('sReg').value = d.reg; $('sFoot').value = o.foot || ''; st.sCur = d.cur;
    /* the office's own row (api/pos-desk.php): what is typed here is on every ticket of this counter; otherwise only on this device's bills */
    const r = deskRow(c), may = canDesk(c); $('sMapF').hidden = !may; $('sHere').hidden = !navigator.geolocation; if (may && !o.addr) $('sAddr').value = r.addr || ''; if (may && !o.phone) $('sPhone').value = r.tel || ''; $('sMap').value = may ? r.map || '' : '';
    $('sWho').textContent = may ? '✅ नाम, ठेगाना, फोन र नक्सा यो काउन्टरका सबै टिकटमा छापिन्छ।' : live.staff ? 'यो काउन्टरको नाम फेर्न अफिसलाई भन्नुहोस्। यहाँ लेखेको यही device को अफलाइन ticket मा मात्र छापिन्छ।' : 'लगइन गरेपछि मात्र टिकटमा जान्छ। अहिले लेखेको अफलाइन ticket मा मात्र छापिन्छ।';
    $('oAuto').checked = !!+cfg.auto; $('oPortal').checked = !!+cfg.portal;
    $('prnNative').hidden = !W; $('prnWeb').hidden = !!W; document.querySelectorAll('.nat').forEach(x => { x.hidden = !W || !!window.__shgAndroid; });   // Windows only
    $('pair').hidden = cfg.via !== 'usb' && cfg.via !== 'serial'; drawerUi();
    if (!W) document.querySelectorAll('[data-k=via] button').forEach(b => { b.disabled = !ShgPrinter.can(b.dataset.v); });
    segs(); if (W) drawPrinters();
  }
  function drawerUi() {
    $('oDr').checked = !!+cfg.drawer; $('oDrF').hidden = !!window.__shgAndroid; $('oDrNo').hidden = !+cfg.drawer || drawerWay();
    document.querySelectorAll('.drw').forEach(x => { x.hidden = !hasDrawer(); });
  }
  /* pb1 (1 Jan 2027, owner: "euta matra thermal printer use garne"): this PC has one printer. Another one chosen takes its place;
     what an older version kept beside it (up to three) is let go. The list is shown only with no printer, or when asked. */
  let prnPick = false;
  async function drawPrinters(found) {
    const p = await W.call('printers', { scan: found, ask: true }), a = p.now ? await W.call('alive', {}).catch(() => null) : null; if (a && a.moved) return drawPrinters(found);      // followed to its new address: read again
    prnHere = !!p.now; $('oStart').checked = !!p.start; $('ver').textContent = 'S Hari Global Management ' + p.version; $('ver').title = p.folder || '';      // li1: the folder's name in plain sight only confused the staff
    mm = +p.mm === 58 ? 58 : 80; $('prnMore').open = !p.now;      // one printer chosen: nothing else to look at
    if (p.now) for (const x of p.saved || []) if (x.id !== p.now) await W.call('drop', { id: x.id }).catch(() => {});
    const cur = p.now ? (p.saved || []).find(x => x.id === p.now) || { id: p.now, name: p.nowName || p.now, how: '' } : null, open = !cur || prnPick || !!found || !!(a && !a.ok);
    $('prnNow').hidden = !!cur; $('prnNow').textContent = cur ? '' : '⚠️ प्रिन्टर छानिएको छैन — तलबाट एउटा छान्नुहोस्';
    $('prnMine').innerHTML = cur ? '<div class="prn-i on"><span aria-hidden="true">🖨️</span><span class="g">' + esc(cur.name) + '<small>' + (a && !a.ok ? '⚠️ ' + esc(a.why) : '✅ तयार — सबै टिकट यही एउटा प्रिन्टरमा छापिन्छ') + '</small></span><span class="acts"><button type="button" class="btn" data-pchg="1">' + (open ? 'बन्द · Close' : '🔁 बदल्ने · Change') + '</button></span></div>' : '';
    const rest = p.list.filter(x => x.id !== p.now);
    $('prnList').innerHTML = !open ? '' : (cur ? '<p class="hintp">अर्को छान्दा पुरानो आफैँ हट्छ — एउटा मात्र रहन्छ।</p>' : '') + (rest.map(x => '<div class="prn-r"><button type="button" class="prn-i" data-p="' + esc(x.id) + '"><span aria-hidden="true">＋</span><span>' + esc(x.name) + '<small>' + esc(x.how) + '</small></span></button>' + (a || /Thermal|LAN/.test(x.how) ? '<button type="button" class="btn" data-ptry="' + esc(x.id) + '" data-n="' + esc(x.name) + '">TEST</button>' : '') + '</div>').join('') || '<p class="none">' + (window.__shgAndroid ? 'Bluetooth प्रिन्टर पहिले फोनको Bluetooth मा जोड्नुहोस्, WiFi प्रिन्टर तलको बटनले खोज्नुहोस्। प्रिन्टर नभए टिकट WhatsApp बाट पठाउनुहोस्।' : cur ? 'अर्को प्रिन्टर भेटिएन।' : 'प्रिन्टर भेटिएन। तार र बत्ती हेर्नुहोस्।') + '</p>');
    $('scan').hidden = !open;
  }
  /* a new PC: no printer chosen and just one thermal printer on the WiFi / LAN - it is taken by itself, once */
  async function autoPrinter() {
    const p = await W.call('printers', {});
    if (p.now) { const a = await W.call('alive', {}).catch(() => null); if (!a || a.ok) return; }      // there, or followed to its new address
    else if (cfg.looked) return;
    cfg.looked = 1; await DB.put(cfg);
    const l = (await W.call('printers', { scan: true })).list.filter(x => x.id.startsWith('lan:') && x.id !== p.now && !/थाहा भएन/.test(x.how));
    if (l.length === 1) { await W.call('choose', { id: l[0].id }); prnHere = true; for (const x of p.saved || []) if (x.id !== l[0].id) await W.call('drop', { id: x.id }).catch(() => {}); say('✅ प्रिन्टर आफैँ जोडियो: ' + l[0].name, 'ok'); if (page === 'set') drawPrinters(); return; }
    if (!p.now && !l.length) return;
    if (selling || $('name').value || [...document.querySelectorAll('.ask')].some(x => !x.hidden)) return void say('⚠️ प्रिन्टर भेटिएन — सेटिङ मा हेर्नुहोस्', 'bad', true);
    if (await ask('🖨️ प्रिन्टर भेटिएन', '<p>' + (l.length ? '<b>' + l.length + ' वटा</b> अर्को प्रिन्टर भेटियो। TEST थिचेर आफ्नो छान्नुहोस्।' : 'बत्ती र WiFi / LAN तार हेर्नुहोस्। टिकट काट्न मिल्छ, कागज पछि निकाल्न सकिन्छ।') + '</p>', [['पछि', null], ['छान्ने', 1, 'dark']])) { prnPick = true; go('set'); await drawPrinters(true).catch(() => {}); $('prn').scrollIntoView(); }
  }
  /* the Windows app prints the portal's tickets with these same choices */
  /* the counter's PC as this phone's printer: its six digits, once */
  async function choose(id) {
    const was = await W.call('printers', {}).catch(() => ({}));
    for (const x of was.saved || []) if (x.id !== was.now && x.id !== id) await W.call('drop', { id: x.id }).catch(() => {});      // room for the new one
    try { await W.call('choose', { id }); } catch (e) {
      if (e.message !== 'PAIR') return say(e.message, 'bad');
      const p = ask('PC मा देखिएको ६ अंक', '<p>PC को S Hari Global Management → सेटिङ → "फोन जोड्ने नम्बर"</p><input id="pinIn" inputmode="numeric" maxlength="6" autocomplete="off">', [['रद्द', null], ['जोड्ने', 1, 'dark']]); $('pinIn').focus(); let v = ''; $('pinIn').addEventListener('input', () => { v = $('pinIn').value; });
      if (!await p) return;
      try { await W.call('pair', { id, pin: v.trim() }); say('✅ काउन्टरको PC जोडियो', 'ok'); } catch (x) { return say(x.message, 'bad'); }
    }
    const now = await W.call('printers', {}).catch(() => ({}));
    if (now.now === id) { for (const x of now.saved || []) if (x.id !== id) await W.call('drop', { id: x.id }).catch(() => {}); prnPick = false; say('✅ प्रिन्टर: ' + (now.nowName || id) + ' — अब यही एउटामा छापिन्छ', 'ok'); }
    await askWidth(); drawPrinters();
  }
  async function askWidth() { if (W) try { const p = await W.call('printers', {}); prnHere = !!p.now; mm = +p.mm === 58 ? 58 : 80; } catch (e) { mm = 80; } tell(); }
  function tell() { if (W) W.call('prefs', { portal: !!+cfg.portal, ink: +cfg.ink, paper: roll(), size: cfg.size }).catch(notPrinted); }
  function site(path) { if (W) W.call('site', { path }); else location.href = path; }

  /* ---------- wiring ---------- */
  document.addEventListener('click', e => {
    const b = e.target.closest('button'); if (!b) return;
    const g = b.closest('.seg[data-k]');
    if (g) {
      const k = g.dataset.k;
      if (k === 'paper' && b.dataset.v === '58' && !b.dataset.sure) return void ask('58 mm को सानो कागज?', '<p>सामान्य ticket printer 80 mm को हुन्छ। 80 mm को कागजमा 58 mm छान्दा ticket एकातिर सर्छ र सानो आउँछ।</p>', [['58 mm नै हो', 1], ['होइन, आफैँ मिलाउने', null, 'dark']]).then(y => { const x = y ? '58' : 'auto'; cfg.paper = x; DB.put(cfg); tell(); segs(); });
      if (k in st) st[k] = b.dataset.v; else { cfg[k] = b.dataset.v; DB.put(cfg); tell(); }
      if (k === 'dir') { fillStops(); touched = { total: false, taken: false }; } if (k === 'seats') touched = { total: false, taken: false };
      if (k === 'via') { $('pair').hidden = cfg.via !== 'usb' && cfg.via !== 'serial'; drawerUi(); }
      segs(); money('fare'); if (k === 'bk') drawBook();
    }
    if (b.dataset.path) site(b.dataset.path); if (b.dataset.door) E.door(); if (b.dataset.rate) E.rates(); if (b.dataset.pins) E.pins(); if (b.dataset.blink) E.bookLink(); if (b.dataset.ai) E.ai();
    if (b.dataset.way !== undefined) { way = b.dataset.way; paintLive(); return; }
    if (b.dataset.lt) { b.disabled = true; ticketHtml(b.dataset.lt, b.dataset.lt).then(h => print(h)).then(() => { say('🖨️ ' + b.dataset.lt + ' प्रिन्टरमा पठाइयो', 'ok'); if (page === 'book' && st.bk === 'live') drawLive(); }, notPrinted).then(() => { b.disabled = false; }); }
    if (b.dataset.lw) link(rep.list.find(x => x.pnr === b.dataset.lw)); if (b.dataset.lc) copyT(rep.list.find(x => x.pnr === b.dataset.lc));
    if (b.dataset.go) go(b.dataset.go);
    if (b.dataset.d) { $('date').value = day(+b.dataset.d); segs(); preview(); }
    if (b.dataset.a) { const x = bills.find(y => y.id === b.dataset.id); b.disabled = true; if (x) act(b.dataset.a, x).catch(notPrinted).then(() => { b.disabled = false; }); }
    if (b.dataset.off) { const m = moves.find(y => y.id === b.dataset.off); ask('यो हटाउने?', '<p>' + esc((m.note || '') + ' · ' + cash(m.amt, m.cur)) + '</p>', [['होइन', null], ['हटाउने', 1, 'red']]).then(async y => { if (y) { m.off = 1; await DB.put(m); drawBook(); } }); }
    if (b.dataset.p) choose(b.dataset.p);
    if (b.dataset.pchg) { prnPick = !prnPick; drawPrinters().catch(notPrinted); }
    if (b.dataset.ptry) { b.disabled = true; print(testHtml(b.dataset.n), 'try:' + b.dataset.ptry).then(() => say('🖨️ ' + b.dataset.n + ' मा नमुना पठाइयो — कागज निस्क्यो भने यही छान्नुहोस्', 'ok', true), e => say(e.message, 'bad', true)).then(() => { b.disabled = false; }); }
    if (b.dataset.pt) print(testHtml(), b.dataset.pt).then(() => say('🖨️ नमुना पठाइयो — कागज हेर्नुहोस्', 'ok'), notPrinted);
    if (b.dataset.adv) { const t = num($('total').value), v = b.dataset.adv === 'full' ? t : Math.min(t, Math.round(+b.dataset.adv * desk().rate)); touched.taken = b.dataset.adv !== 'full'; $('taken').value = v || ''; $('taken').classList.remove('bad'); money(); }
  });
  $('f').addEventListener('submit', e => { e.preventDefault(); });
  $('sellBtn').addEventListener('click', e => { e.preventDefault(); sell(false, 'cash'); }); $('sellUpi').addEventListener('click', () => sell(false, 'upi'));
  $('line').addEventListener('keydown', async e => { if (e.key !== 'Enter') return; e.preventDefault(); e.stopPropagation(); const i = $('line'); if (i.readOnly || !i.value.trim()) return; i.readOnly = true; try { if (await E.line(i.value)) i.value = ''; } finally { i.readOnly = false; } });
  $('f').addEventListener('keydown', e => {      // Enter walks down the form; it sells only on the button itself
    if (e.key !== 'Enter' || !/^(INPUT|SELECT)$/.test(e.target.tagName)) return;
    e.preventDefault(); const l = [...$('f').querySelectorAll('input,select,#sellBtn')].filter(x => x.offsetParent); (l[l.indexOf(e.target) + 1] || $('sellBtn')).focus();
  });
  document.addEventListener('keydown', e => { const w = { F8: 'cash', F9: '', F10: 'upi' }[e.key]; if (w !== undefined && !e.repeat && ![...document.querySelectorAll('.ask')].some(x => !x.hidden)) { e.preventDefault(); if (page === 'sell' || pin()) sell(false, w); else go('seat'); } });
  const KEYS = { F2: 'seat', F3: 'bills', F4: 'book' };      // bk1: the pages a clerk opens all day, without the mouse
  document.addEventListener('keydown', e => { const p = KEYS[e.key]; if (!p || e.repeat || e.ctrlKey || e.altKey || [...document.querySelectorAll('.ask')].some(x => !x.hidden)) return; e.preventDefault(); go(p); if (p === 'bills' && page === 'bills') { $('q').focus(); $('q').select(); } });
  ['name', 'phone', 'note', 'stopOther'].forEach(i => $(i).addEventListener('input', () => { $(i).classList.remove('bad'); preview(); }));
  $('total').addEventListener('input', () => { touched.total = true; money(); }); $('taken').addEventListener('input', () => { touched.taken = true; money(); });
  $('total').addEventListener('focus', e => e.target.select()); $('taken').addEventListener('focus', e => e.target.select());
  $('date').addEventListener('change', () => { segs(); preview(); });
  $('stop').addEventListener('change', () => { other(); touched = { total: false, taken: false }; money('fare'); });
  $('agent').addEventListener('change', () => { agRate = null; agentCm(); });
  $('agCm').addEventListener('click', async e => {
    const b = e.target.closest('[data-ar]'); if (!b) return; if (b.dataset.ar !== '?') { agRate = +b.dataset.ar; return agentCm(); }
    const p = ask('यो ticket मा एजेन्टलाई कति?', '<p>प्रति यात्रु, ₹0 देखि ₹1,000 सम्म</p><input id="arIn" inputmode="numeric" maxlength="4" autocomplete="off">', [['रद्द', null], ['राख्ने', 1, 'dark']]); let v = ''; $('arIn').addEventListener('input', () => { v = $('arIn').value.replace(/\D/g, ''); $('arIn').value = v; }); $('arIn').focus();
    if (await p && v !== '' && +v <= 1000) { agRate = +v; agentCm(); }
  });
  const d3 = () => { $('sbMap').classList.toggle('d3', !!+cfg.d3); $('d3').setAttribute('aria-pressed', !!+cfg.d3); $('d3').textContent = +cfg.d3 ? '2D' : '3D'; };
  $('d3').addEventListener('click', () => { cfg.d3 = +cfg.d3 ? 0 : 1; d3(); DB.put(cfg); });
  $('q').addEventListener('input', drawBills);
  $('live').addEventListener('input', e => { if (e.target.id === 'lq') paintLive(); });
  $('who').addEventListener('click', pickDesk);
  $('syncBtn').addEventListener('click', async () => { $('syncBtn').disabled = true; await hello(); await sync(); $('syncBtn').disabled = false; });
  $('net').addEventListener('click', async () => { await hello(); state(); if (live.net && live.staff === null) return E.door(); await settle(); sync(); });
  ['d1', 'd2', 'bc'].forEach(i => $(i).addEventListener('change', drawBook));
  $('dayPrint').addEventListener('click', () => print(st.bk === 'live' ? liveHtml() : bookHtml()).then(() => say('🖨️ हिसाब प्रिन्टरमा पठाइयो', 'ok'), notPrinted)); $('csv').addEventListener('click', csv);
  $('cf').addEventListener('submit', async e => {
    e.preventDefault(); const amt = num($('cAmt').value); if (mark('cAmt', amt <= 0)) return; const d = desk();
    const m = { id: uuid(), t: 'move', k: st.ck, amt, note: $('cNote').value.trim(), cur: d.cur, cc: d.code, cn: d.name, op: cfg.op, day: day(), at: new Date().toISOString() };
    await DB.put(m); moves.push(m); $('cAmt').value = $('cNote').value = ''; $('d1').value = $('d1').value > day() ? day() : $('d1').value; $('d2').value = day(); drawBook(); say('✅ सेभ भयो', 'ok');
  });
  $('sCode').addEventListener('change', () => fillSet($('sCode').value));
  $('sf').addEventListener('submit', async e => {
    e.preventDefault(); const c = $('sCode').value, kept = await saveDesk(c); if (kept === null) return;
    if (+cfg.own && c !== cfg.code) setTimeout(hello, 400); cfg.code = c; cfg.pc = $('sPc').value; cfg.op = $('sOp').value.trim();
    /* only what was really changed is kept: the rest follows the office (a head saved before sign-in must not stay on a Nepal bill) */
    delete cfg.desks[c];
    const o = desk(c), own = { title: $('sTitle').value.trim(), name: $('sName').value.trim(), addr: $('sAddr').value.trim(), phone: $('sPhone').value.trim(), reg: $('sReg').value.trim(), foot: $('sFoot').value.trim(), cur: st.sCur };
    if (kept) { delete own.name; delete own.addr; delete own.phone; }
    Object.keys(own).forEach(k => { if (own[k] === o[k]) delete own[k]; });
    cfg.desks[c] = own; atDesk();      // the counter, its direction and its money change together, before the disk is asked
    try { await DB.put(cfg); say('✅ सेभ भयो · Saved', 'ok'); } catch (e) { say('सेभ भएन: ' + e.message, 'bad', true); }
  });
  [['oAuto', 'auto'], ['oPortal', 'portal']].forEach(([i, k]) => $(i).addEventListener('change', () => { cfg[k] = $(i).checked ? 1 : 0; DB.put(cfg); tell(); }));
  $('oDr').addEventListener('change', () => { cfg.drawer = $('oDr').checked ? 1 : 0; DB.put(cfg); drawerUi(); });
  document.querySelectorAll('.drw').forEach(x => x.addEventListener('click', () => openByHand().catch(notPrinted)));
  $('oStart').addEventListener('change', () => W.call('start', { on: $('oStart').checked }).catch(notPrinted));
  $('sHere').addEventListener('click', () => { $('sHere').disabled = true; navigator.geolocation.getCurrentPosition(p => { $('sHere').disabled = false; if (p.coords.accuracy > 150) return say('लोकेसन ठ्याक्क आएन (' + Math.round(p.coords.accuracy) + ' मिटर) — फोनबाट, GPS खोलेर गर्नुहोस्', 'bad'); $('sMap').value = 'https://www.google.com/maps?q=' + p.coords.latitude.toFixed(6) + ',' + p.coords.longitude.toFixed(6); say('📍 आयो — अब सेभ थिच्नुहोस्', 'ok'); }, () => { $('sHere').disabled = false; say('लोकेसन आएन — GPS खोल्नुहोस् वा Google Maps को लिंक राख्नुहोस्', 'bad'); }, { enableHighAccuracy: true, timeout: 15000 }); });
  $('scan').addEventListener('click', async () => { $('scan').disabled = true; $('scan').textContent = 'खोज्दैछ…'; await drawPrinters(true).catch(notPrinted); $('scan').disabled = false; $('scan').textContent = '🔎 WiFi / LAN प्रिन्टर खोज्ने · Find'; });
  $('pair').addEventListener('click', () => ShgPrinter.pair(cfg.via).then(n => say('✅ ' + n, 'ok'), () => say('प्रिन्टर जोडिएन · Not connected', 'bad')));
  $('test').addEventListener('click', () => { print(testHtml()).then(() => say('🖨️ नमुना पठाइयो — कागज हेर्नुहोस्', 'ok'), notPrinted); });
  let pvT = 0;
  function preview() { clearTimeout(pvT); pvT = setTimeout(() => { if (page === 'sell' && $('pv').offsetParent) $('pv').srcdoc = billHtml(Object.assign(draft(), { at: new Date().toISOString() })).replace('</head>', '<style>body{margin:8px auto}</style></head>'); }, 160); }

  window.addEventListener('online', async () => { await hello(); state(); sync(); });
  window.addEventListener('offline', () => { live.net = false; state(); });
  document.addEventListener('visibilitychange', async () => { if (!document.hidden) { if (!live.staff) await hello(); state(); sync(); } });
  setInterval(async () => { if (!live.net || !live.staff || !live.on || Date.now() - live.at > 600000) { await hello(); state(); } if (bills.some(b => b.st === 'queued' || b.st === 'received')) sync(); tellDrawer(); }, 20000);
  if (W) {
    W.on.shown = async () => { if (!live.staff) await hello(); state(); await settle(); sync(); if (page === 'seat' && B) B.load(1); };     // back from the website, perhaps just signed in
    /* ec1: a newer page is on this PC already (the app fetched it): taken as soon as nobody is in the middle of a ticket */
    W.on.page = () => { const t = setInterval(() => { if (selling || $('name').value || $('phone').value || (B && B.sel.length) || [...document.querySelectorAll('.ask')].some(x => !x.hidden) || document.activeElement && /^(INPUT|TEXTAREA|SELECT)$/.test(document.activeElement.tagName) && document.activeElement.value) return; clearInterval(t); line.then(() => location.reload()); }, 4000); };
    W.on.setup = () => go('set');     // Admin -> Printer setup, opened inside this app
    W.on.sold = async x => { try { await print(await ticketHtml(x.pnr, x.pnr)); say('🖨️ ' + x.pnr + ' आफैँ प्रिन्ट भयो', 'ok'); } catch (e) { notPrinted(e); } };
  }

  (async () => {
    $('seatSeg').innerHTML = [1, 2, 3, 4, 5, 6].map(n => '<button type="button" data-v="' + n + '">' + n + '</button>').join('');
    $('date').value = $('date').min = $('d1').value = $('d2').value = day();
    const asked = [];
    try {
      for (const x of await DB.all()) { if (x.t === 'cfg') { cfg = Object.assign({}, DEF, +x.dark && x.ink === undefined ? { ink: '2' } : {}, x); if (x.pv !== 2) { cfg.pv = 2; if (cfg.paper === '80' || cfg.paper === '58') cfg.paper = 'auto'; DB.put(cfg).catch(() => {}); } } else if (x.t === 'setup') setup = x; else if (x.t === 'bill') bills.push(x); else if (x.t === 'move') moves.push(x); else if (x.t === 'drawer') { if (!x.sent) { if (x.res === 'try') x.res = 'unknown'; openings.push(x); } } else if (x.t === 'ask') asked.push(x); }
    } catch (e) { say('यो फोन / PC मा सेभ खुलेन · Storage did not open: ' + e.message, 'bad', true); return; }
    if (navigator.storage && navigator.storage.persist) navigator.storage.persist().catch(() => {});
    if (cfg.code) { st.dir = desk().side === 'NP' ? 'toIndia' : 'toNepal'; st.country = desk().side; }
    const P = { $, esc, cash, nice, clock, day, uuid, sleep, W, DB, api, say, ask, print, paperDoc, headHtml, tr, desk, segs, st, ticketHtml, printPnr, printNew, forget, sellAsk, fill, pin: () => !!pin(), bad: notPrinted, cfg: () => cfg, setup: () => setup, live: () => live, page: () => page, desks: deskList, board: () => B, fx: k => L.fx(k),
      photo: whats, words, fresh: b => b.id === shared1.id ? shared1.s : null, wa: async pnr => { try { const r = await api('/api/pos-seats.php?wa=' + encodeURIComponent(pnr)); if (r.ok) return void window.open(r.data.wa, '_blank', 'noopener'); say(r.msg, 'bad'); } catch (e) { say('नेट छैन', 'bad'); } },
      ownQ, ownOk,
      /* os1: with no internet the kept picture is old - what this device sold since then is known here only */
      soldHere: sid => new Set(bills.filter(b => b.sid === sid && b.st !== 'void' && b.st !== 'returned' && b.st !== 'rejected').flatMap(b => b.seatNos || [])),
      bedOf: (sid, s) => bills.find(b => b.sid === sid && b.st !== 'void' && b.st !== 'returned' && b.st !== 'rejected' && (b.seatNos || []).includes(s)),
      wished: sid => new Set(bills.filter(b => b.sid === sid && b.id !== holding && (b.st === 'queued' || b.st === 'received')).flatMap(b => b.seatNos || [])),
      W, go, site,
      sex: g => { if (pin()) { if (!B.sex(g)) return false; } st.gender = g; segs(); return true; },
      stopTo: n => { const s = stops().find(x => x.name === n); if (s && $('stop').value !== n) { $('stop').value = n; other(); money('fare'); } },
      test: () => $('test').click(), onClear: f => { wipe = f; }, again: () => hello(),
      /* just signed in here: a new session, so a new key, and the counter that signed in is this device's counter */
      signed: async code => { token = ''; live.staff = undefined; await hello(); if (code && cfg.code !== code) { cfg.code = code; await DB.put(cfg); atDesk(); if (+cfg.own) await hello(); } state(); csrf(); sync(); await settle(); if (page === 'seat' && B) B.load(1); if (page === 'man') drawMan(); },
      busy: () => selling, dropAsk: () => { asking = null; },
      /* the money typed stays while the same number of berths of the same bus is chosen */
      pinned: () => { const f = $('f'), k = pin() ? [B.sid, B.date, B.dir, B.sel.length].join() : ''; f.classList.toggle('pinned', !!pin()); if (k !== pinKey) { pinKey = k; B && (B.fix = 0); if (k) touched = { total: false, taken: false }; } if (k) { fillStops(); money('fare'); } segs(); } };
    L = window.ShgLink(P); asked.forEach(L.load); B = window.ShgBoard(P); E = P.easy = window.ShgEasy(P); if (window.ShgAct) P.act = window.ShgAct(P); d3(); fillAgents(); B.dir = st.dir; L.fx('boot');
    fillStops(); segs(); money('fare'); state(); go(cfg.code ? 'seat' : 'set');
    fetch('/pos/logo-bw.png').then(r => r.ok ? r.blob() : null).then(b => { if (!b) return; const f = new FileReader(); f.onload = () => { logo = f.result; preview(); }; f.readAsDataURL(b); }).catch(() => {});
    askWidth();
    const had = cfg.code; await hello(); state(); if (!had && cfg.code) { st.dir = desk().side === 'NP' ? 'toIndia' : 'toNepal'; st.country = desk().side; fillStops(); segs(); money('fare'); }
    if (page === 'seat') B.load(1); L.start(); if (live.staff) csrf();
    document.documentElement.dataset.ready = '1'; sync();
    setTimeout(() => { $('boot').classList.add('off'); setTimeout(() => $('boot').remove(), 400); }, Math.max(0, 450 - performance.now()));
    if (W) autoPrinter().catch(() => {});
    if (!had) await settle();
    if (live.net && live.staff === null && !cfg.asked) { cfg.asked = 1; DB.put(cfg); E.door(true); }      // the first start: counter, PIN, printer
    if (DB.tidy) setTimeout(() => DB.tidy(day(-20)).catch(() => {}), 8000);
  })();
  if (!W && 'serviceWorker' in navigator) navigator.serviceWorker.register('/pos/sw.js', { scope: '/pos/' }).catch(() => {});
})();
