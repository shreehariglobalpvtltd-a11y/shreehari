/* pos/easy.js - the short way through the ticket POS (pe1, 28 Dec 2026): first start in three steps (counter, PIN, printer), sign in
 * without leaving the page, how the money came asked once at the end, the returning passenger's name, the ticket's picture.
 * Every rule stays where it was: PIN and password = api/pos-door.php, the sale = pos.js, commission = the server. */
window.ShgEasy = function (P) {
  'use strict';
  const { $, esc, cash } = P, el = (id, c) => { const d = document.createElement('div'); d.id = id; d.className = c; d.hidden = true; document.body.append(d); return d; };
  const D = el('door', 'ask door'), M = el('payStep', 'ask'); let pend = null;
  const freeze = () => { const x = !D.hidden || !M.hidden; document.querySelectorAll('header.top,#nav,main').forEach(e => { e.inert = x; }); };
  const box = (d, title, body, step) => { d.innerHTML = '<div class="box" role="dialog" aria-modal="true" aria-label="' + esc(title) + '">' + (step ? '<ol class="steps">' + ['काउन्टर', 'PIN', 'प्रिन्टर'].map((t, i) => '<li class="' + (i + 1 < step ? 'ok' : i + 1 === step ? 'on' : '') + '">' + t + '</li>').join('') + '</ol>' : '') + '<h2>' + title + '</h2>' + body + '<p class="ae" role="alert" hidden></p></div>'; d.hidden = false; freeze(); };
  const bad = (d, m) => { const e = d.querySelector('.ae'); if (e) { e.textContent = m; e.hidden = false; } P.fx('no'); };
  const shut = d => { d.hidden = true; d.innerHTML = ''; freeze(); };

  /* ---------- sign in: a counter by PIN, an agent by ID and password, the office on the full page ---------- */
  let list = [], people = null, mode = '', digits = '', pick = '', first = false, sending = false;
  async function door(start) {
    first = !!start; pick = P.cfg().code || ''; if (!D.hidden) return;
    try { const r = await P.api('/api/pos-door.php'); if (r.ok) { list = r.data.counters; people = r.data.people || null; } } catch (e) { /* no internet: the counters this page knows */ }
    if (!list.length) list = P.desks().map(d => ({ code: d.code, name: d.name }));
    people ? modes() : first ? counters() : pin();
  }
  /* li1 (2 Jan 2027, owner: mode, name, mobile and date of birth): only while the server sends the names (login_dob_on) */
  const MODES = { counter: '🏢 काउन्टर', agent: '🤝 एजेन्ट', admin: '👑 एडमिन' };
  function modes() {
    box(D, 'को हुनुहुन्छ?', '<div class="cgrid">' + Object.keys(MODES).map(m => '<button type="button" class="btn" data-ez="mode" data-v="' + m + '"><b>' + MODES[m] + '</b></button>').join('') + '</div><div class="acts"><button type="button" class="btn" data-ez="oldway">PIN वा पासवर्ड</button><button type="button" class="btn" data-ez="skip">पछि</button></div>');
  }
  function names(m) {
    mode = m; const l = people[m] || [];
    box(D, 'आफ्नो नाम छान्नुहोस्', l.length ? '<div class="cgrid">' + l.map(p => '<button type="button" class="btn" data-ez="name" data-v="' + p.id + '"><b>' + esc(p.name) + '</b><small>' + esc(p.sub) + '</small></button>').join('') + '</div>' : '<p>एडमिनले मोबाइल र जन्म मिति राखेपछि नाम देखिन्छ।</p>');
    D.querySelector('.box').insertAdjacentHTML('beforeend', '<div class="acts"><button type="button" class="btn" data-ez="modes">‹ फर्कने</button><button type="button" class="btn" data-ez="oldway">PIN वा पासवर्ड</button></div>');
  }
  function facts(id) {
    const p = (people[mode] || []).find(x => x.id === +id); if (!p) return names(mode); pick = p.id;
    const n = (i, l, x) => '<label class="fld"><span>' + l + '</span><input id="' + i + '" inputmode="numeric" maxlength="' + x + '" autocomplete="off"></label>';
    box(D, esc(p.name), n('ezMob', 'मोबाइल नम्बर', 16) + '<div style="display:grid;grid-template-columns:1fr 1fr 1.4fr;gap:10px">' + n('ezDd', 'जन्म गते', 2) + n('ezMm', 'महिना', 2) + n('ezYy', 'साल (AD)', 4) + '</div>' + (p.pin ? '<label class="fld"><span>एडमिन PIN</span><input id="ezPin" type="password" inputmode="numeric" maxlength="6" autocomplete="off"></label>' : '') + '<button type="button" class="btn dark wide" data-ez="factsgo">खोल्ने · Sign in</button><button type="button" class="btn wide" data-ez="mode" data-v="' + mode + '">‹ अर्को नाम</button>');
    $('ezMob').focus();
  }
  const sendFacts = () => enter({ person: pick, mode, mobile: $('ezMob').value, dd: $('ezDd').value, mm: $('ezMm').value, yy: $('ezYy').value, pin: $('ezPin') ? $('ezPin').value : '' });
  function counters() {
    box(D, 'कुन काउन्टर?', '<div class="cgrid">' + list.map(d => { const n = d.name.split(/\s+[—–-]\s+/); return '<button type="button" class="btn' + (d.code === pick ? ' dark' : '') + '" data-ez="desk" data-v="' + esc(d.code) + '"><b>📍 ' + esc(n[0]) + '</b><small>' + esc(n.slice(1).join(' · ') || d.code) + '</small></button>'; }).join('') + '</div>' + foot(), first ? 1 : 0);
  }
  const foot = () => '<div class="acts"><button type="button" class="btn" data-ez="agent">🤝 एजेन्ट</button><button type="button" class="btn" data-ez="full">🏢 एडमिन · पूरा login</button><button type="button" class="btn" data-ez="skip">पछि</button></div>';
  function pin() {
    if (!list.some(d => d.code === pick)) return counters();
    digits = ''; const n = (list.find(d => d.code === pick) || {}).name || pick;
    box(D, '📍 ' + esc(n), '<p>यो काउन्टरको PIN थिच्नुहोस्</p><div class="dots" aria-live="polite" aria-label="PIN"></div><div class="pad">' + [1, 2, 3, 4, 5, 6, 7, 8, 9, '⌫', 0, '✓'].map(k => '<button type="button" class="btn' + (k === '✓' ? ' dark' : '') + '" data-ez="key" data-v="' + k + '" aria-label="' + (k === '⌫' ? 'मेटाउने · Delete' : k === '✓' ? 'खोल्ने · Open' : k) + '">' + k + '</button>').join('') + '</div><button type="button" class="btn wide" data-ez="back">‹ अर्को काउन्टर</button>' + foot(), first ? 2 : 0);
    dots();
  }
  const dots = () => { const e = D.querySelector('.dots'); if (e) e.innerHTML = '<i class="f"></i>'.repeat(digits.length) + '<i></i>'.repeat(Math.max(0, 4 - digits.length)); };
  function key(k) {
    if (sending) return; const a = D.querySelector('.ae'); if (a) a.hidden = true;
    if (k === '⌫') digits = digits.slice(0, -1); else if (k === '✓') { if (digits.length < 4) return bad(D, '4 वा 6 अंक थिच्नुहोस्'); return void enter({ counter: pick, pin: digits }); } else if (digits.length < 6) digits += k;
    dots(); if (digits.length === 6) enter({ counter: pick, pin: digits });
  }
  function agent() {
    box(D, '🤝 एजेन्ट login', '<label class="fld"><span>एजेन्ट ID वा मोबाइल</span><input id="ezId" maxlength="60" autocomplete="username" autocapitalize="characters"></label><label class="fld"><span>PIN वा Password</span><input id="ezPw" type="password" maxlength="120" autocomplete="current-password"></label><button type="button" class="btn dark wide" data-ez="agentgo">खोल्ने · Sign in</button><button type="button" class="btn wide" data-ez="back">‹ काउन्टर</button>');
    $('ezId').focus();
  }
  async function enter(body) {
    if (sending) return; sending = true; D.firstElementChild.classList.add('busy'); let r;
    try { r = await P.api('/api/pos-door.php', body); } catch (e) { r = { ok: false, msg: 'नेट छैन — नेट आएपछि खोल्नुहोस्' }; }
    sending = false; if (D.firstElementChild) D.firstElementChild.classList.remove('busy');
    if (!r.ok) { digits = ''; dots(); return bad(D, r.msg || 'मिलेन'); }
    D.hidden = true; freeze();      // li1: the counter question of an office login opens now, never under this box
    await P.signed(body.counter || (r.data && r.data.desk) || ''); P.fx('ok');
    if (first && P.W) return printer(); shut(D); P.say('✅ खुल्यो — अब सिट थिचेर ticket काट्नुहोस्', 'ok');
  }

  /* ---------- the printer: found by itself, one tap, one test ---------- */
  async function printer(scan) {
    box(D, '🖨️ प्रिन्टर', '<p>' + (scan ? 'WiFi / LAN मा खोज्दैछ…' : 'हेर्दैछ…') + '</p>', first ? 3 : 0);
    let p; try { p = await P.W.call('printers', { scan: !!scan }); } catch (e) { p = { list: [], saved: [] }; }
    if (D.hidden) return; const now = (p.saved || []).concat(p.list || []).find(x => x.id === p.now);
    if (now) return box(D, '🖨️ ' + esc(now.name), '<p>✅ यही प्रिन्टर सेभ छ। Ticket सधैं यसैमा छापिन्छ।</p><div class="acts"><button type="button" class="btn" data-ez="other">अर्को छान्ने</button><button type="button" class="btn" data-ez="test">नमुना छाप्ने</button><button type="button" class="btn dark" data-ez="done">सुरु गर्ने</button></div>', first ? 3 : 0);
    const l = p.list || []; if (!scan && !l.some(x => x.id.startsWith('lan:'))) return printer(true);
    box(D, '🖨️ कुन प्रिन्टर?', l.length ? '<div class="cgrid">' + l.map(x => '<button type="button" class="btn" data-ez="prn" data-v="' + esc(x.id) + '"><b>' + esc(x.name) + '</b><small>' + esc(x.how) + '</small></button>').join('') + '</div>' : '<p>प्रिन्टर भेटिएन। बत्ती र तार हेरेर फेरि खोज्नुहोस्।</p>', first ? 3 : 0);
    D.querySelector('.box').insertAdjacentHTML('beforeend', '<div class="acts"><button type="button" class="btn" data-ez="find">🔎 फेरि खोज्ने</button><button type="button" class="btn" data-ez="done">पछि राख्ने</button></div>');
  }

  /* ---------- the money, asked once when everything else is ready ---------- */
  function money(b, way) {
    return new Promise(ok => {
      const np = b.cur === 'NPR', u = (P.setup() || {}).upi, amt = b.takenInr;
      /* qr1: `live` = the bank's QR on the screen now; the berths are held for it and let go when it is closed without a sale */
      let live = null; const Q = (o) => P.api('/api/pos-qr.php', o), beds = b.sid && b.seatNos && !b.own && !b.stn ? { sid: b.sid, seatNos: b.seatNos } : {};
      const leave = () => { live = null; P.board().hold = 0; if (beds.sid) Q(Object.assign({ action: 'drop' }, beds)).then(() => P.board().load(1)).catch(() => {}); };
      const end = v => { if (live && v !== 'upi') leave(); live = null; P.board().hold = 0; document.removeEventListener('keydown', k, true); shut(M); pend = null; ok(v); };
      const ways = () => box(M, 'पैसा कसरी आयो?', '<p class="big">' + esc(cash(b.taken, b.cur)) + (b.part ? '<small>बाँकी ' + esc(cash(b.total - b.taken, b.cur)) + '</small>' : '') + '</p><p class="c">' + esc(b.name) + (b.seatL && b.seatL.length ? ' · सिट ' + esc(b.seatL.join(', ')) : '') + '</p><div class="pays"><button type="button" class="btn cashb" data-pay="cash">💵 नगद<small>1</small></button><button type="button" class="btn onb" data-pay="' + (np ? 'esewa' : 'upi') + '">📲 ' + (np ? 'eSewa' : 'UPI अनलाइन') + '<small>2</small></button></div><div class="acts"><button type="button" class="btn" data-pay="">‹ फर्कने</button><button type="button" class="btn" data-pay="' + (np ? 'upi' : 'esewa') + '">' + (np ? 'UPI' : 'eSewa') + '</button><button type="button" class="btn" data-pay="bank">Bank</button></div><label class="chk wa1"><input type="checkbox" id="mWa"' + (+P.cfg().wa ? ' checked' : '') + '> 💬 टिकट बन्नेबित्तिकै WhatsApp पनि खोल्ने</label>');
      /* the bank's own QR for exactly this money: made now, followed here, and the ticket is made by itself when the bank says "paid" */
      async function bankQr() {
        const me = live = { ref: '' }; P.board().hold = 1; const big = '<p class="big">' + esc(cash(b.taken, b.cur)) + '</p>', back = '<button type="button" class="btn" data-pay="back">‹ फर्कने</button>', hand = '<button type="button" class="btn" data-pay="got">आफैँ हेरेँ, पैसा आयो</button>';
        box(M, '📲 बैंकको QR', big + '<p class="c">QR बन्दैछ…</p><div class="acts">' + back + '</div>');
        let r; try { r = await Q(Object.assign({ action: 'make', amount: amt.toFixed(2), name: b.name, phone: b.phone }, beds)); } catch (e) { r = { ok: false, msg: 'नेट छैन' }; }
        if (live !== me) return;
        if (!r.ok) { box(M, '📲 बैंकको QR', big + '<p class="c">अर्को तरिकाले लिनुहोस् वा फेरि थिच्नुहोस्।</p><div class="acts">' + back + hand + '<button type="button" class="btn dark" data-pay="new">⟳ फेरि QR</button></div>'); return bad(M, r.msg || 'QR बनेन'); }
        me.ref = r.data.ref; const paid = () => { P.fx('ok'); b.bref = me.ref; end('upi'); }; if (r.data.state === 'paid') { P.say('✅ यो यात्रुको पैसा बैंकमा आइसकेको छ', 'ok'); return paid(); }
        const till = Date.now() + r.data.left * 1000; me.png = r.data.qr; me.till = new Date(till).toTimeString().slice(0, 5);
        box(M, '📲 ' + esc(b.name), big + '<img id="upiQ" alt="UPI QR" width="260" height="260"><p class="c" aria-live="polite"><b id="upiS">⏳ पैसाको बाटो हेर्दै…</b> <span id="upiT"></span><br>पैसा आउनेबित्तिकै टिकट आफैँ बन्छ। केही थिच्नु पर्दैन।</p><div class="acts">' + back + '<button type="button" class="btn" data-pay="print">🖨️ QR छाप्ने</button>' + hand + '</div>'); $('upiQ').src = me.png;
        for (let n = 0; live === me; n++) {
          const s = Math.max(0, Math.round((till - Date.now()) / 1000)); if ($('upiT')) $('upiT').textContent = Math.floor(s / 60) + ':' + String(s % 60).padStart(2, '0');
          if (n % (n > 300 ? 10 : 3) === 2 || !s) {
            let x; try { x = await Q({ action: 'state', ref: me.ref }); } catch (e) { x = { ok: false }; } if (live !== me) return;
            if (x.ok && x.data.state === 'paid') return paid();
            if (x.ok && x.data.state !== 'open') { box(M, '📲 बैंकको QR', big + '<div class="acts">' + back + hand + '<button type="button" class="btn dark" data-pay="new">⟳ नयाँ QR</button></div>'); return bad(M, { failed: 'पैसा गएन · Payment failed', expired: 'QR को समय सकियो · QR expired', held: 'बैंकमा अर्कै रकम आयो — अफिसलाई भन्नुहोस्' }[x.data.state] || ''); }
            if ($('upiS')) $('upiS').textContent = x.ok ? '⏳ पैसाको बाटो हेर्दै…' : '⚠️ नेट ढिलो छ, हेर्दैछ…';
          }
          await P.sleep(1000);
        }
      }
      const qrPaper = () => P.print(P.paperDoc(P.headHtml(P.desk()) + '<div class="inv">यो QR मा तिर्नुहोस् · SCAN &amp; PAY</div><div class="nm c">' + esc(b.name) + '</div><div class="c sm b">' + esc(b.phone) + '</div><div class="c big">' + esc(cash(b.taken, b.cur)) + '</div><img class="qr" style="width:46mm;height:46mm" src="' + live.png + '" alt=""><div class="c sm">' + live.till + ' बजेसम्म · कुनै पनि UPI app बाट<br>यो टिकट होइन। पैसा आएपछि टिकट छापिन्छ।</div>')).then(() => P.say('🖨️ QR छापियो', 'ok'), P.bad);
      const qr = () => { box(M, '📲 ' + esc(cash(b.taken, b.cur)), '<canvas id="upiQ" width="260" height="260" role="img" aria-label="UPI QR"></canvas><p class="c"><b>' + esc(u.name) + '</b><br>यात्रुलाई यो QR scan गर्न दिनुहोस्। <b>पैसा आएको हेरेर मात्र</b> तल थिच्नुहोस्।</p><div class="acts"><button type="button" class="btn" data-pay="back">‹ फर्कने</button><button type="button" class="btn dark" data-pay="got">✅ पैसा आयो</button></div>'); draw($('upiQ'), 'upi://pay?pa=' + encodeURIComponent(u.id) + '&pn=' + encodeURIComponent(u.name) + '&am=' + amt.toFixed(2) + '&cu=INR&tn=' + encodeURIComponent('Bus ticket ' + b.name.slice(0, 20))); };
      const go = v => {
        if (v === 'new' || (v === 'upi' && !np && (P.setup() || {}).bankQr && P.live().net && P.live().staff)) return void bankQr(); if (v === 'print') return void (live && live.png && qrPaper());
        if (v === 'got' && live && live.ref) { b.bref = live.ref; b.bsoft = 1; } if (v === 'got' && live) return end('upi'); if (v === 'back' && live) leave();
        if (v === 'upi' && u && u.id && !np) return qr(); if (v === 'back') { ways(); return M.querySelector('.cashb').focus(); } end(v === 'got' ? 'upi' : v || null); };
      const k = e => { if (e.key === 'Escape') { e.preventDefault(); e.stopPropagation(); end(null); } else if (!live && $('upiQ') === null && (e.key === '1' || e.key === '2')) { e.preventDefault(); go(e.key === '1' ? 'cash' : np ? 'esewa' : 'upi'); } else if (/^F[2349]$/.test(e.key)) { e.preventDefault(); e.stopPropagation(); } };
      M.onchange = e => { if (e.target.id === 'mWa') { P.cfg().wa = e.target.checked ? 1 : 0; P.DB.put(P.cfg()); } };
      pend = go; document.addEventListener('keydown', k, true); M.dataset.at = Date.now();
      /* ec1: the button pressed on the form already said how: cash is done, online goes straight to its QR */
      if (way) return void go(way === 'cash' ? 'cash' : np ? 'esewa' : 'upi'); ways(); M.querySelector('.cashb').focus();
    });
  }
  function draw(c, text) { try { const q = window.ShgQr(text), s = Math.floor(260 / (q.n + 8)), o = Math.floor((260 - s * q.n) / 2), x = c.getContext('2d'); x.fillStyle = '#fff'; x.fillRect(0, 0, 260, 260); x.fillStyle = '#000'; for (let i = 0; i < q.n; i++) for (let j = 0; j < q.n; j++) if (q.get(i, j)) x.fillRect(o + i * s, o + j * s, s, s); } catch (e) { c.hidden = true; } }

  /* ---------- the passenger who came before ---------- */
  let asked = ''; const HINT = document.createElement('button'); HINT.type = 'button'; HINT.id = 'whoHint'; HINT.className = 'btn hint'; HINT.hidden = true; $('phone').closest('.two').after(HINT);
  $('phone').addEventListener('input', async () => {
    const p = $('phone').value.replace(/\D/g, '').slice(-10); if (p.length < 10) { asked = ''; HINT.hidden = true; return; } if (p === asked || !P.live().net || !P.live().staff) return; asked = p;
    let r; try { r = await P.api('/api/pos-who.php?phone=' + p); } catch (e) { return; } if (asked !== p || !r.ok || !r.data.who) return void (HINT.hidden = true);
    const w = r.data.who; if (!$('name').value.trim()) { fill(w); P.say('👋 ' + w.name + ' — पहिले पनि आउनुभएको', 'ok'); return; }
    HINT.textContent = '👤 ' + w.name + ' · ' + w.stop + ' — यही हो? थिच्नुहोस्'; HINT.hidden = false; HINT.onclick = () => { fill(w); HINT.hidden = true; };
  });
  const fill = w => { $('name').value = w.name; $('name').classList.remove('bad'); const b = document.querySelector('.seg[data-k=gender] [data-v="' + (w.gender === 'Female' ? 'Female' : 'Male') + '"]'); if (b && !b.classList.contains('on')) b.click(); if (sexBy !== 'hand' && ['Male', 'Female'].includes(w.gender)) { P.sex(w.gender); sexBy = 'known'; sexSay(''); } if (stopBy !== 'hand' && w.stop) P.stopTo(w.stop); };
  /* ec1 (owner: "name wise ai le male female, location guess garos"): the office's own reader of names (NameGuess, taught by every ticket
   * sold) sets man / woman while the name is typed. What a person pressed, and what an earlier ticket says, is never changed by it. */
  let sexBy = '', stopBy = '', nameT = 0, nameOf = ''; const SEX = $('sexHint'), sexSay = t => { SEX.textContent = t; SEX.hidden = !t; };
  document.addEventListener('click', e => { if (e.isTrusted && e.target.closest('.seg[data-k=gender] button,[data-g]')) { sexBy = 'hand'; sexSay(''); } }, true);
  $('stop').addEventListener('change', e => { if (e.isTrusted) stopBy = 'hand'; });
  $('name').addEventListener('input', () => {
    clearTimeout(nameT); const n = $('name').value.trim(); if (n.length < 3) { nameOf = ''; if (sexBy === 'name') { sexBy = ''; sexSay(''); } return; }
    nameT = setTimeout(async () => {
      if (sexBy === 'hand' || sexBy === 'known' || n === nameOf || !P.live().net || !P.live().staff) return; nameOf = n; let r;
      try { r = await P.api('/api/smartbook.php', { action: 'guess', name: n }); } catch (e) { return; }
      if (nameOf !== n || $('name').value.trim() !== n || sexBy === 'hand' || sexBy === 'known' || !r.ok) return;
      const g = r.data.gender; if (!g) return sexSay(''); if (!P.sex(g)) return; sexBy = 'name'; sexSay('🤖 नाम हेर्दा ' + (g === 'Female' ? 'महिला' : 'पुरुष') + ' — नमिले थिचेर बदल्नुहोस्');
    }, 300);
  });
  P.onClear(() => { asked = ''; HINT.hidden = true; clearTimeout(nameT); sexBy = stopBy = nameOf = ''; sexSay(''); });

  /* ---------- the ticket's picture to the passenger's own WhatsApp (wa2, 28 Dec 2026) ----------
   * phone app    straight into that chat, the message under the picture
   * Windows app  WhatsApp's page in a window of the app, signed in once; the picture is ready to paste
   * a browser    a phone shares the picture; a computer opens that chat and has the picture on its clipboard
   * The person always presses WhatsApp's own Send. With no internet the picture is made here from the paper this device kept. */
  const later = (p, ms) => Promise.race([p, new Promise((_, no) => setTimeout(() => no(new Error('late')), ms))]);
  async function drawn(html) {
    const f = document.createElement('iframe'); f.style.cssText = 'position:fixed;left:-3000px;top:0;width:340px;height:1200px;border:0'; f.tabIndex = -1; document.body.append(f);
    try {
      await new Promise(ok => { f.onload = ok; f.srcdoc = html; }); const d = f.contentDocument; await Promise.all([...d.images].map(i => i.decode().catch(() => {})));
      ShgPrinter.set('PIC', { v: 2, paper: 80, size: 'm', dark: 1 }); ShgPrinter.apply(d, 'PIC', { print: false }); const r = await ShgPrinter.raster(d, ShgPrinter.get('PIC')), M = 28;
      const c = document.createElement('canvas'); c.width = r.w + 2 * M; c.height = r.h + 2 * M; const x = c.getContext('2d'); x.fillStyle = '#fff'; x.fillRect(0, 0, c.width, c.height); const m = x.getImageData(M, M, r.w, r.h);
      for (let y = 0; y < r.h; y++) for (let q = 0; q < r.w; q++) if (r.bits[y * r.row + (q >> 3)] & (128 >> (q & 7))) { const i = (y * r.w + q) * 4; m.data[i] = m.data[i + 1] = m.data[i + 2] = 0; }
      x.putImageData(m, M, M); return await new Promise(ok => c.toBlob(ok, 'image/png'));
    } finally { f.remove(); }
  }
  let warm = { pnr: '', p: null };
  const fetched = async url => { const r = await fetch(url, { credentials: 'same-origin', cache: 'no-store' }), b = await r.blob(); if (!r.ok || !b.type.startsWith('image/')) throw new Error('png'); return b; };
  /* asked for as soon as the ticket is made, so the press does not wait for it */
  function ready(pnr, png) { if (png) { const p = fetched(png); p.catch(() => {}); warm = { pnr, p }; } }
  async function photo(o) {
    if (o.png) try { return await later(warm.pnr === o.pnr ? warm.p : fetched(o.png), 12000); } catch (e) { warm = { pnr: '', p: null }; }
    return drawn(await o.html());
  }
  const b64 = async b => { const u = new Uint8Array(await b.arrayBuffer()); let s = ''; for (let i = 0; i < u.length; i += 32768) s += String.fromCharCode.apply(null, u.subarray(i, i + 32768)); return btoa(s); };
  let waBusy = false;
  /* o = { pnr, name, phone: digits with the country, text, png, html: () => the kept paper } */
  async function whatsapp(o) {
    if (waBusy) return; waBusy = true; P.say('ticket को फोटो तयार हुँदैछ…', '', true);
    try {
      const phone = String(o.phone || '').replace(/\D/g, ''); if (phone.length < 11) return void (P.fx('no'), P.say('यात्रुको WhatsApp नम्बर मिलेन — "सच्याउने" बाट मिलाउनुहोस्', 'bad'));
      let b; try { b = await photo(o); } catch (e) { return void (P.fx('no'), P.say('फोटो बनेन — ' + (e.message || 'फेरि थिच्नुहोस्'), 'bad')); }
      const f = new File([b], o.pnr + '.png', { type: 'image/png' }), touch = matchMedia('(pointer:coarse)').matches;
      if (P.W) {
        const how = await P.W.call('wa', { phone, name: o.name || o.pnr, text: o.text, img: await b64(b) });
        P.fx('ok'); return P.say(how === 'window' ? '💬 WhatsApp खुल्यो — "फोटो टाँस्ने" थिचेर Send गर्नुहोस्' : '💬 ' + o.name + ' को chat मा फोटो राखियो — Send थिच्नुहोस्', 'ok');
      }
      if (touch && navigator.canShare && navigator.canShare({ files: [f] })) { try { await navigator.share({ files: [f], text: o.text }); P.say(''); return; } catch (e) { if (e.name === 'AbortError') return P.say(''); } }
      let copied = false; try { await navigator.clipboard.write([new ClipboardItem({ 'image/png': b })]); copied = true; } catch (e) { const a = document.createElement('a'); a.href = URL.createObjectURL(b); a.download = o.pnr + '.png'; a.click(); setTimeout(() => URL.revokeObjectURL(a.href), 9000); }
      const url = (touch ? 'https://wa.me/' + phone + '?text=' : 'https://web.whatsapp.com/send?phone=' + phone + '&text=') + encodeURIComponent(o.text), tell = copied ? '📋 फोटो कपी भयो — WhatsApp मा Ctrl+V थिचेर Send गर्नुहोस्' : 'फोटो सेभ भयो (' + o.pnr + '.png) — WhatsApp मा जोडेर पठाउनुहोस्';
      if (await P.ask('💬 ' + (o.name || o.pnr) + ' · +' + phone, '<p>' + esc(tell) + '</p>', [['रद्द', null], ['WhatsApp खोल्ने', 1, 'dark']])) window.open(url, '_blank', 'noopener');
      P.say(tell, 'ok');
    } catch (e) { P.fx('no'); P.say((e && e.message) || 'WhatsApp खुलेन', 'bad'); } finally { waBusy = false; }
  }

  /* ---------- the paper ticket's design: the office chooses, sees it at once, saves it for every counter ---------- */
  let ds = null, dt = 0;
  async function design(save) {
    const C = $('dsg'); let r; try { r = await P.api('/api/pos-design.php', ds ? { design: ds, save: save ? 1 : 0 } : undefined); } catch (e) { r = { ok: false }; }
    if (!r.ok) { if (!ds) C.hidden = true; else P.say(r.msg || 'सेभ भएन', 'bad'); return; }
    const first = !ds; ds = r.data.design; if (save) { P.fx('ok'); P.say('✅ सबै काउन्टरको ticket अब यस्तै छापिन्छ', 'ok'); }
    if (first) {
      const seg = (k, t, l) => '<div class="fld"><span>' + t + '</span><div class="seg">' + l.map((x, i) => '<button type="button" data-ds="' + k + '" data-v="' + 'sml'[i] + '">' + x + '</button>').join('') + '</div></div>';
      C.innerHTML = '<h2>🎫 Ticket को design</h2><div class="dsw"><div>' + seg('logo', 'Logo', ['सानो', 'ठीक', 'ठूलो']) + seg('name', 'यात्रुको नाम', ['सानो', 'ठीक', 'ठूलो']) + seg('code', 'चढ्ने नम्बर', ['सानो', 'ठीक', 'ठूलो']) + '<label class="chk"><input type="checkbox" data-dc="each"> प्रत्येक यात्रुको छुट्टै ticket</label>' + Object.entries(r.data.names).map(([k, t]) => '<label class="chk"><input type="checkbox" data-dc="' + k + '"> ' + esc(t) + '</label>').join('') + '<label class="fld"><span>तल लेख्ने कुरा (नचाहिए खाली)</span><input id="dsF" maxlength="120"></label><div class="acts"><button type="button" class="btn" data-ds="try">🖨️ नमुना छाप्ने</button><button type="button" class="btn dark" data-ds="save">सेभ · सबै काउन्टर</button></div></div><iframe id="dsP" title="Ticket preview" tabindex="-1"></iframe></div>';
      $('dsF').value = ds.foot; $('dsF').addEventListener('input', () => { ds.foot = $('dsF').value; soon(); });
      C.addEventListener('change', e => { const k = e.target.dataset.dc; if (!k) return; if (k === 'each') ds.each = e.target.checked; else ds.show[k] = e.target.checked; soon(); });
      C.addEventListener('click', e => { const b = e.target.closest('[data-ds]'); if (!b) return; const k = b.dataset.ds; if (k === 'save') return design(true); if (k === 'try') return P.print(C.html).then(() => P.say('🖨️ नमुना छापियो', 'ok'), P.bad); ds[k] = b.dataset.v; draw2(); soon(); });
    }
    C.html = r.data.html.replace(/<script[\s\S]*?<\/script>/g, '').replace(/<a class="np"[\s\S]*?<\/a>/, '').replace('class="pnr">', 'class="no2" style="font-size:17px">TEST '); $('dsP').srcdoc = C.html; draw2();
  }
  const soon = () => { clearTimeout(dt); dt = setTimeout(() => design(false), 350); };
  function draw2() { $('dsg').querySelectorAll('[data-ds][data-v]').forEach(b => { const on = ds[b.dataset.ds] === b.dataset.v; b.classList.toggle('on', on); b.setAttribute('aria-pressed', on); }); $('dsg').querySelectorAll('[data-dc]').forEach(i => { i.checked = i.dataset.dc === 'each' ? ds.each : !!ds.show[i.dataset.dc]; }); }

  /* ---------- what each agent earns a passenger (api/pos-agent-rate.php): from the PC or a phone ---------- */
  let rt = [], cmp = 0;
  async function rates() {
    box(D, '💸 एजेन्टको दर', '<p>खोल्दैछ…</p>'); let r; try { r = await P.api('/api/pos-agent-rate.php'); } catch (e) { r = { ok: false, msg: 'नेट छैन' }; }
    if (D.hidden) return; if (!r.ok) { shut(D); return P.say(r.msg || 'खुलेन', 'bad'); } rt = r.data.agents; cmp = r.data.company; drawRates();
  }
  function drawRates(note) {
    const y = D.querySelector('.rates') ? D.querySelector('.box').scrollTop : 0;
    box(D, '💸 एजेन्टको दर', '<p>प्रति यात्रु। थिच्नेबित्तिकै सेभ हुन्छ र <b>नयाँ ticket मा मात्र</b> लाग्छ।</p><div class="rates">' + rt.map(a => '<div class="rate"><b>' + esc(a.name) + '<small>' + esc(a.code) + (a.own ? '' : ' · कम्पनीको दर') + '</small></b><div class="seg wrap">' + [...new Set([200, 250, 300, 350, 400, a.rate])].sort((x, z) => x - z).map(x => '<button type="button" data-ez="rate" data-v="' + a.id + ':' + x + '" class="' + (x === a.rate ? 'on' : '') + '" aria-pressed="' + (x === a.rate) + '">₹' + x + '</button>').join('') + '<input inputmode="numeric" maxlength="4" placeholder="अरू" aria-label="' + esc(a.name) + ' को अर्को दर" data-rid="' + a.id + '"></div></div>').join('') + '</div><div class="acts"><button type="button" class="btn dark" data-ez="skip">भयो</button></div>');
    D.querySelector('.box').scrollTop = y; if (note) P.fx('ok');
  }
  async function setRate(v) {
    if (sending) return; const [id, r] = v.split(':'), a = rt.find(x => x.id === +id); if (!a || (+r === a.rate && a.own)) return; sending = true; let x;
    try { x = await P.api('/api/pos-agent-rate.php', { id: +id, rate: r }); } catch (e) { x = { ok: false, msg: 'नेट छैन — सेभ भएन' }; } sending = false;
    if (!x.ok) return bad(D, x.msg || 'सेभ भएन'); rt = x.data.agents; drawRates(true); P.say('✅ ' + a.name + ': ₹' + r + ' प्रति यात्रु', 'ok'); P.again();
  }
  D.addEventListener('change', e => { const i = e.target.dataset && e.target.dataset.rid; if (!i) return; const v = e.target.value.replace(/\D/g, ''); if (v === '') return; if (+v > 1000) return bad(D, 'दर ₹1,000 भन्दा माथि मिल्दैन'); setRate(i + ':' + (+v)); });

  /* ---------- the map link of every pickup and counter (api/pos-pins.php): put in, changed, taken away ---------- */
  let pn = null;
  async function pins() {
    box(D, '📍 लोकेसन लिङ्क', '<p>खोल्दैछ…</p>'); let r; try { r = await P.api('/api/pos-pins.php'); } catch (e) { r = { ok: false, msg: 'नेट छैन' }; }
    if (D.hidden) return; if (!r.ok) { shut(D); return P.say(r.msg || 'खुलेन', 'bad'); } pn = r.data; drawPins();
  }
  function drawPins() {
    const y = D.querySelector('.pins') ? D.querySelector('.box').scrollTop : 0, row = (k, id, name, sub, map) => '<div class="pin' + (map ? '' : ' blank') + '"><b>' + (map ? '✅ ' : '⬜ ') + esc(name) + (sub ? ' <small>' + esc(sub) + '</small>' : '') + '</b><div class="rw"><input data-pk="' + k + '" data-id="' + esc(id) + '" maxlength="2000" autocomplete="off" aria-label="' + esc(name) + ' — Google Maps link" placeholder="' + (map ? 'नयाँ लिङ्क टाँसेर बदल्ने' : 'Google Maps को लिङ्क टाँस्नुहोस्') + '"><button type="button" class="btn dark" data-ez="pinok">सेभ</button>' + (map ? '<button type="button" class="btn" data-ez="pinsee" data-v="' + esc(map) + '" aria-label="नक्सा हेर्ने">🗺️</button><button type="button" class="btn red" data-ez="pindel" aria-label="हटाउने">🗑️</button>' : '') + '</div></div>';
    box(D, '📍 लोकेसन लिङ्क', '<p>यही लिङ्क टिकटको QR मा छापिन्छ। खाली ठाउँमा QR आउँदैन।</p><p class="ae" role="alert" hidden></p><div class="pins"><h3>चढ्ने / ओर्लने ठाउँ</h3>' + pn.stops.map(x => row('stop', x.name, x.name, x.mark, x.map)).join('') + '<h3>काउन्टर</h3>' + pn.desks.map(x => row('desk', x.code, x.name, '', x.map)).join('') + '</div><div class="acts"><button type="button" class="btn" data-ez="pinnew">➕ नयाँ ठाउँ थप्ने</button><button type="button" class="btn dark" data-ez="done">भयो</button></div>');
    D.querySelector('.box').scrollTop = y;
  }
  async function pinSave(i, map) {
    if (sending) return; sending = true; let x; try { x = await P.api('/api/pos-pins.php', { [i.dataset.pk]: i.dataset.id, map }); } catch (e) { x = { ok: false, msg: 'नेट छैन — सेभ भएन' }; } sending = false; if (D.hidden) return;
    if (!x.ok) return bad(D, x.msg || 'सेभ भएन'); pn = x.data; drawPins(); P.fx('ok'); P.say(map ? '✅ लोकेसन सेभ भयो' : '🗑️ लोकेसन हटाइयो', 'ok');
  }

  const DO = { modes, mode: names, name: facts, factsgo: sendFacts, oldway: () => { people = null; counters(); }, pinok: (v, b) => { const i = b.parentNode.querySelector('input'), t = i.value.trim(); if (!t) return bad(D, 'पहिले लिङ्क टाँस्नुहोस्'); pinSave(i, t); }, pindel: async (v, b) => { const i = b.parentNode.querySelector('input'); if (b.dataset.sure) return pinSave(i, ''); b.dataset.sure = 1; b.textContent = 'हटाउने?'; }, pinsee: v => window.open(v, '_blank', 'noopener'), pinnew: () => { shut(D); P.site('/admin/routes.php'); }, rate: setRate, desk: v => { pick = v; pin(); }, back: counters, agent, key, skip: () => shut(D), full: () => { shut(D); P.site('/admin/login.php?app=2'); }, agentgo: () => { const i = $('ezId').value.trim(), w = $('ezPw').value; if (!i || !w) return bad(D, 'ID र PIN दुवै लेख्नुहोस्'); enter({ id: i, password: w }); },
    prn: async v => { try { await P.W.call('choose', { id: v }); P.fx('ok'); } catch (e) { return bad(D, e.message === 'PAIR' ? 'यो फोन जोड्न सेटिङमा जानुहोस्' : e.message); } printer(); }, find: () => printer(true), other: async () => { shut(D); P.go('set'); }, test: () => P.test(), done: () => { shut(D); P.go('seat'); } };
  D.addEventListener('click', e => { const b = e.target.closest('[data-ez]'); if (b) DO[b.dataset.ez](b.dataset.v, b); });
  M.addEventListener('click', e => { const b = e.target.closest('[data-pay]'); if (b && pend && Date.now() - M.dataset.at > 250) pend(b.dataset.pay); });      // the second half of a double tap is not an answer
  document.addEventListener('keydown', e => { if (D.hidden) return; if (/^F[2349]$/.test(e.key)) { e.preventDefault(); e.stopPropagation(); return; } if (e.key === 'Escape') { e.preventDefault(); shut(D); return; } if (D.querySelector('.pad') && /^(\d|Backspace|Enter)$/.test(e.key)) { e.preventDefault(); key(e.key === 'Backspace' ? '⌫' : e.key === 'Enter' ? '✓' : e.key); } else if (e.key === 'Enter' && $('ezPw') && e.target.tagName === 'INPUT') { e.preventDefault(); DO.agentgo(); } else if (e.key === 'Enter' && $('ezMob') && e.target.tagName === 'INPUT') { e.preventDefault(); sendFacts(); } }, true);
  /* ---------- the ticket link: name and number, on any phone (st1, b.php) ---------- */
  async function bookLink() {
    const s = P.setup() || {}, L = P.live().staff, code = L && L.role === 'agent' ? s.agentCode || '' : P.cfg().code || '', url = 'https://www.shreehariglobal.in/b' + (code ? '/' + encodeURIComponent(code) : ''), text = '🎫 S Hari Global — भारत ⇄ नेपाल बस\nनाम र नम्बर हालेर टिकट काट्नुहोस्:\n' + url;
    const k = await P.ask('🔗 यात्रुले आफैँ ticket काट्ने लिङ्क', '<div class="kq"><figure>' + window.ShgQr.svg(url) + '<figcaption>' + esc(url.replace('https://www.', '')) + '</figcaption></figure></div><p>यो लिङ्कबाट काटेको ticket यहीँ सिट नक्सामा आउँछ।' + (L && L.role === 'agent' && code ? ' Ticket तपाईंकै नाममा हुन्छ।' : '') + '</p>', [['बन्द', null], ['🔗 कपी', 'copy'], ['Facebook', 'fb', 'dark'], ['💬 WhatsApp', 'wa', 'dark']]);
    if (k === 'copy') { try { await navigator.clipboard.writeText(url); P.fx('ok'); P.say('✅ लिङ्क कपी भयो', 'ok'); } catch (e) { P.say(url, '', true); } }
    if (k === 'fb') window.open('https://www.facebook.com/sharer/sharer.php?u=' + encodeURIComponent(url), '_blank', 'noopener');
    if (k === 'wa') window.open('https://wa.me/?text=' + encodeURIComponent(text), '_blank', 'noopener');
  }
  /* ---------- one line for the whole form: "राम थापा 9812345678 2 seat Surat bholi" ----------
   * Read by the same reader as the WhatsApp bot and the quick ticket desk (TicketBot, api/quick-ticket.php bot). It only fills the form;
   * what the line did not say stays as it was. Without internet the number and the name are taken out here. */
  async function line(t) {
    t = String(t || '').trim(); if (t.length < 3) return false; const L = P.live(), eng = t.replace(/[०-९]/g, c => c.charCodeAt(0) - 0x966);
    /* ten digits standing alone: a number with one digit too many is no number */
    const m = /(^|[^\d])((?:\+?(977|91)[\s-]?)?([6-9]\d{4}[\s-]?\d{5}))(?!\d)/.exec(eng), a = m ? m.index + m[1].length : -1, front = m ? eng.slice(0, a) : eng, tail = m ? eng.slice(a + m[2].length) : '', nm = x => ((/^[\s,]*([\p{L}\p{M}.' ]{2,60})/u.exec(x) || [])[1] || '').trim();
    const own = { phone: m ? m[4].replace(/\D/g, '') : '', country: m && m[3] ? (m[3] === '977' ? 'NP' : 'IN') : '', name: nm(front) || nm(tail) }; let f = null;
    if (L.net && L.staff) try {
      /* the way is sent only when berths are tapped: asked for, it would win over the way the line says */
      const pin = P.pin(), r = await later(P.api('/api/quick-ticket.php', Object.assign({ action: 'bot', text: eng }, pin ? { direction: P.st.dir } : {})), 9000);
      if (r.ok && r.data.parsed) { const p = r.data.parsed, x = r.data.fields || {}, said = k => ((x[k] || {}).source === 'text' ? x[k].value : p[k]) || ''; f = { name: said('name'), phone: p.phone || own.phone, country: own.country, gender: said('gender'), seats: said('seats'), dir: p.direction || '', date: said('date'), stop: said('boarding') }; }
    } catch (e) { /* the simple way */ }
    const left = P.fill(f || own); if (!f && /[\p{L}\p{N}]/u.test((nm(front) ? front.replace(nm(front), '') + tail : tail.replace(nm(tail), '')))) left.push('मिति, सिट, ठाउँ');
    if (!left.length) { P.fx('ok'); return true; }
    P.fx('no'); P.say('यो भरिएन, आफैँ हेर्नुहोस्: ' + left.join(', '), 'bad', true); return false;
  }

  /* ---------- ask the assistant (cs2): the same one as in the office (api/ai-chat.php); it knows who asks and answers only that much ---------- */
  const talk = [];
  function ai() {
    if (!P.live().net || !P.live().staff) return P.say('AI लाई नेट र लगइन चाहिन्छ', 'bad');
    const show = () => talk.map(x => '<p class="' + (x.me ? 'me' : '') + '">' + esc(x.t) + '</p>').join('') || '<p>सोध्नुहोस्: आज कति सिट खाली छ? बस कहाँ पुग्यो? आजको बिक्री कति?</p>'; let busy = false;
    P.ask('🤖 AI लाई सोध्नुहोस्', '<div class="aib" id="aiB" aria-live="polite">' + show() + '</div><form id="aiF"><input id="aiQ" maxlength="400" autocomplete="off" aria-label="प्रश्न" placeholder="यहाँ लेख्नुहोस्"><button type="submit" class="btn dark">सोध्ने</button></form>', [['बन्द', null]]);
    const b = $('aiB'), q = $('aiQ'), put = () => { if (b.isConnected) { b.innerHTML = show(); b.scrollTop = b.scrollHeight; } }; q.focus();
    $('aiF').addEventListener('submit', async e => {
      e.preventDefault(); const t = q.value.trim(); if (!t || busy) return; busy = true; q.value = ''; talk.push({ me: 1, t }, { t: '…' }); if (talk.length > 40) talk.splice(0, 2); put();
      let r; try { r = await P.api('/api/ai-chat.php', { message: t, lang: 'ne' }); } catch (x) { r = { ok: false, msg: '' }; }
      talk[talk.length - 1] = { t: r.ok && r.data.text ? String(r.data.text).replace(/\*+/g, '') : r.http === 503 ? 'AI अहिले बन्द छ, अफिसलाई भन्नुहोस्।' : r.msg || 'जवाफ आएन, फेरि सोध्नुहोस्।' }; busy = false; put(); if (q.isConnected) q.focus();
    });
  }

  /* lp1 (owner: "WhatsApp bata ticket smooth, fast, copy paste hos, link ni tei, customer ko number bata khulos"): the words and
   * the link, straight into the passenger's own chat in the same tap. The same words are copied too, for any other chat.
   * o = { phone: digits, country, text, wa: the server's wa.me address when known } */
  function chat(o) {
    const d = String(o.phone || '').replace(/\D/g, ''), to = (/wa\.me\/(\d{11,15})/.exec(o.wa || '') || [])[1] || (d.length === 10 ? (o.country === 'NP' ? '977' : '91') + d : d.length > 10 ? d : ''), q = encodeURIComponent(o.text || '');
    try { navigator.clipboard.writeText(o.text || '').catch(() => {}); } catch (e) { /* only a help */ }
    window.open(P.W || matchMedia('(pointer:coarse)').matches || !to ? 'https://wa.me/' + to + '?text=' + q : 'https://web.whatsapp.com/send?phone=' + to + '&text=' + q, '_blank', 'noopener');
    P.say(to ? '💬 +' + to + ' को WhatsApp खुल्यो — Send थिच्नुहोस्' : 'नम्बर छैन — WhatsApp मा मान्छे छान्नुहोस्', to ? 'ok' : '');
  }
  return { chat, door, money, ai, bookLink, line, whatsapp, ready, printer, design, rates, pins };
};
