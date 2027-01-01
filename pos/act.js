/* pos/act.js - what can be done to one ticket and one bus from the board (tl1, 27 Dec 2026): take the balance, cancel, links, note,
   photo, where the bus is, and the ticket check at the door. The rules and every amount are the server's (api/pos-act.php); moving a
   seat stays board.js's own. Made by pos.js with its tools (P); board.js calls card() at the end of every paint. */
window.ShgAct = function (P) {
  'use strict';
  const { $, esc, cash, nice, clock, day } = P, B = P.board(), API = '/api/pos-act.php';

  /* tl1: text reaches the page only through h`..${x}..`, which escapes every x with the page's esc(); put() takes nothing else */
  class Html { constructor(s) { this.s = s; } }
  const one = v => v instanceof Html ? v.s : Array.isArray(v) ? v.map(one).join('') : v == null || v === true || v === false ? '' : esc(v);
  const h = (t, ...v) => new Html(t.reduce((a, x, i) => a + x + (i < v.length ? one(v[i]) : ''), ''));
  const put = (e, x) => { if (!(x instanceof Html)) throw new TypeError('Html'); e.innerHTML = x.s; };
  const el = (id, cls) => { const e = document.createElement('div'); e.id = id; e.className = cls || ''; e.hidden = true; return e; };
  const OFF = h` disabled`, bt = (act, text, cls, off) => h`<button type="button" class="btn ${cls || ''}" data-act="${act}"${off ? OFF : ''}>${text}</button>`;
  const up = () => !!(P.live().net && P.live().staff), web = u => /^https?:\/\//.test(u || '') ? u : '';
  const NONET = 'नेट छैन। पैसा, रद्द, लिङ्क, फोटो नेट आएपछि मिल्छ · Offline, these wait for the internet';

  async function post(body) {
    if (!P.live().net) return { ok: false, lost: 1, data: {}, msg: 'नेट छैन · No internet' };
    try { return await P.api(API, body); } catch (e) { return { ok: false, lost: 1, data: {}, msg: 'जवाफ आएन, नेट हेर्नुहोस् · No answer' }; }
  }
  /* in the same tap: the text is already here, nothing is asked first */
  async function copy(b, text) {
    let ok = false; if (!text) return;
    try { if (navigator.clipboard && window.isSecureContext) { await navigator.clipboard.writeText(text); ok = true; } } catch (e) { /* the old way, below */ }
    if (!ok) { const i = document.createElement('textarea'); i.value = text; i.readOnly = true; i.className = 'actclip'; document.body.append(i); i.select(); try { ok = document.execCommand('copy'); } catch (e) { ok = false; } i.remove(); }
    if (!ok) { open('यहाँबाट कपी गर्नुहोस् · Copy from here', h`<input id="actLink" readonly value="${text}">`); $('actLink').select(); return; }
    P.fx('ok'); P.say('✅ कपी भयो, अब जहाँ पनि टाँस्नुहोस् · Copied', 'ok'); const was = b.textContent; b.textContent = '✅ कपी भयो'; setTimeout(() => { if (b.isConnected) b.textContent = was; }, 1500);
  }
  const wa = (url, text) => { const u = web(url) || (text ? 'https://wa.me/?text=' + encodeURIComponent(text) : ''); if (u) window.open(u, '_blank', 'noopener'); };
  const pdf = s => { if (s && /^\/[^/]/.test(s.pdf || '')) window.open(location.origin + s.pdf, '_blank', 'noopener'); };      // the ticket's own keyed file
  const send = text => { if (text && navigator.share) navigator.share({ text }).catch(() => {}); };
  const canShare = !!navigator.share;

  /* ---------- one sheet over everything ---------- */
  const S = el('actSheet', 'ask'), Z = el('actScan'), T = el('actSold', 'card'), BUS = el('actBus'), MOVE = el('actMove'), BOX = el('actBox'); BOX.hidden = false;
  document.body.append(Z, S, T); $('sbTop').after(MOVE, BUS);
  let on = {}, busy = false, back = '';
  const freeze = () => { const x = !S.hidden || !Z.hidden; document.querySelectorAll('header.top,#nav,main,#actSold').forEach(e => { e.inert = x; }); Z.inert = !S.hidden; };
  function open(title, body, acts) {
    on = acts || {}; back = (document.activeElement && document.activeElement.dataset && document.activeElement.dataset.act) || '';
    put(S, h`<div class="box" role="dialog" aria-modal="true" aria-labelledby="actT"><div class="ch"><div><h2 id="actT">${title}</h2></div><button type="button" class="x" data-act="close" aria-label="बन्द · Close">✕</button></div><div id="actB">${body}</div><p id="actE" class="ae" role="alert" hidden></p></div>`);
    S.hidden = false; freeze(); const f = S.querySelector('[data-first]') || S.querySelector('.x'); f.focus();
  }
  function close(force) {
    if (busy && force !== true) return; S.hidden = true; on = {}; put(S, h``); freeze();
    if (sc.on) { if (fine()) $('zIn').focus(); } else { const f = back && document.querySelector('[data-act="' + back + '"]:not(:disabled)'); if (f) f.focus({ preventScroll: true }); }
  }
  const fail = m => { const e = $('actE'); P.fx('no'); if (!e) return P.say(m, 'bad', true); e.textContent = m; e.hidden = false; };
  /* one thing at a time: a second tap, or Enter held down, finds the sheet asleep */
  async function run(fn) {
    if (busy) return; busy = true; const box = S.firstElementChild; if (box) { box.inert = true; box.classList.add('busy'); } if ($('actE')) $('actE').hidden = true;
    try { await fn(); } catch (e) { fail(String(e && e.message || e)); } finally { busy = false; if (box) { box.inert = false; box.classList.remove('busy'); } }
  }
  const mine = d => B.d && (B.d.pax || []).find(x => x.pnr === d.pnr);

  /* ---------- the balance ---------- */
  const MODES = [['cash', '💵 नगद · Cash'], ['upi', '📲 UPI'], ['esewa', '🟢 eSewa'], ['bank', '🏦 Bank']];
  const rs = t => String(t || '').replace(/^INR\s*/, '₹ '), dueText = m => rs(m.text && m.text.due) || cash(m.due, m.cur);
  function pay(c, then) {
    let mode = ''; const due = dueText(c.money), dc = (mine(c) || {}).dc || '';
    const draw = () => {
      S.querySelectorAll('[data-mode]').forEach(b => { const y = b.dataset.mode === mode; b.classList.toggle('on', y); b.setAttribute('aria-pressed', y); });
      $('payRef').hidden = !mode || mode === 'cash'; const ok = S.querySelector('[data-act=payOk]'); ok.disabled = !mode; ok.textContent = mode ? '✅ ' + due + ' लिएँ · ' + MODES.find(m => m[0] === mode)[1] : 'कसरी तिर्‍यो, माथि छान्नुहोस् · Choose how';
    };
    open('बाँकी पैसा लिने · Take the balance', h`<p class="aw">${c.name} · ${c.pnr}</p><div class="abig">${due}</div><div class="agrid" role="group" aria-label="Paid by">${MODES.map((m, i) => h`<button type="button" class="btn" data-act="mode" data-mode="${m[0]}" aria-pressed="false"${i ? '' : h` data-first`}>${m[1]}</button>`)}</div><label class="fld" id="payRef" hidden><span>UTR / कारोबार नम्बर (नभए खाली) · Reference, may be empty</span><input id="actRef" maxlength="40" autocomplete="off" autocapitalize="characters"></label><button type="button" class="btn dark wide abuy" data-act="payOk" disabled></button>`, {
      mode: b => { mode = b.dataset.mode; draw(); if (mode !== 'cash') $('actRef').focus(); }, enter: () => S.querySelector('[data-act=payOk]').focus(),
      payOk: () => run(async () => {
        if (!mode) return; const r = await post({ action: 'pay', pnr: c.pnr, mode, ref: mode === 'cash' ? '' : $('actRef').value.trim() });
        if (!r.ok) return fail(r.lost ? 'जवाफ आएन। फेरि थिच्नुहोस्, पैसा दोहोरिँदैन · No answer: press again, it is never taken twice' : r.msg || 'पैसा राखिएन · Not saved');
        if (cur && cur.pnr === c.pnr && r.data.card) { cur.d = r.data.card; cur.at = 0; drawCard(); } close(true);
        P.fx(r.data.already ? 'no' : 'ok'); P.say(r.msg, r.data.already ? 'bad' : 'ok', !!r.data.already); B.load(1);
        if (!r.data.already) P.printNew(c.pnr, dc, r.data.slip, '✅ पैसा लिइयो, नयाँ टिकट प्रिन्टरमा पठाइयो · Paid, new ticket sent to the printer');
        if (then) then();
      })
    }); draw();
  }

  /* ---------- cancel: the refund is seen before anything happens ---------- */
  const WHY = ['यात्रु जान नमिलेको · Not travelling', 'मिति बदल्ने · Another date', 'गल्तीले काटेको · Made by mistake'];
  function cancel(c) {
    const legs = new Set(c.party.map(x => x.sid)), seats = legs.size === 1 ? c.party.filter((x, i, a) => x.seat && a.findIndex(y => y.seat === x.seat) === i) : [], many = seats.length > 1;
    const pick = new Set(seats.map(x => x.seat)); let q = null, n = 0, late = 0, my = null;
    const body = () => many ? { pnr: c.pnr, seats: [...pick] } : { pnr: c.pnr };      // never an empty list: to the server that is the whole ticket
    const draw = () => {
      S.querySelectorAll('[data-cut]').forEach(b => { const y = pick.has(b.dataset.cut); b.classList.toggle('on', y); b.setAttribute('aria-pressed', y); });
      put($('actQ'), many && !pick.size ? h`<span>कुन सिट रद्द गर्ने, छान्नुहोस् · Choose the seat</span>` : !q ? h`<span>फिर्ता कति हुन्छ, हेर्दैछ… · Working out the refund</span>` : q.request ? h`<span>अफिसलाई रद्द गर्ने अनुरोध जान्छ, त्यतिन्जेल टिकट चालु रहन्छ · This asks the office</span>` : h`<span>यात्रुलाई फिर्ता · Refund</span><b class="abig">${q.refund > 0 ? rs(q.text) || cash(q.refund) : 'फिर्ता छैन · None'}</b>${q.refund > 0 ? h`<span>${q.pct}%</span>` : ''}`);
      const ok = S.querySelector('[data-act=cutOk]'), all = !many || pick.size === seats.length; ok.disabled = !q || $('actWhy').value.trim().length < 3;
      ok.textContent = (q && q.request ? '📨 अनुरोध पठाउने · Ask the office' : '✖ ' + (all ? 'पूरै टिकट रद्द गर्ने · Cancel the ticket' : [...pick].map(s => seats.find(x => x.seat === s).label).join(', ') + ' रद्द गर्ने · Cancel'));
    };
    const quote = () => { const me = ++n; q = null; clearTimeout(late); draw(); if (many && !pick.size) return; late = setTimeout(async () => { const r = await post(Object.assign({ action: 'quote' }, body())); if (me !== n || on !== my) return; if (r.ok) { q = r.data; draw(); } else { fail(r.msg || 'हिसाब आएन · No quote'); } }, 150); };
    open('टिकट रद्द · Cancel', h`<p class="aw">${c.name} · ${c.pnr}</p>${many ? h`<div class="agrid" role="group" aria-label="Seats">${seats.map(x => h`<button type="button" class="btn" data-act="cut" data-cut="${x.seat}" aria-pressed="true">${x.label} <small>${x.name}</small></button>`)}</div>` : ''}<div id="actQ" class="aq" aria-live="polite"></div><label class="fld"><span>किन रद्द गर्ने · Why</span><input id="actWhy" maxlength="200" autocomplete="off" data-first></label><div class="agrid sm">${WHY.map(w => h`<button type="button" class="btn" data-act="why">${w}</button>`)}</div><button type="button" class="btn red wide abuy" data-act="cutOk" disabled></button>`, {
      cut: b => { const s = b.dataset.cut; pick.has(s) ? pick.delete(s) : pick.add(s); $('actE').hidden = true; quote(); }, why: b => { $('actWhy').value = b.textContent; draw(); }, input: draw, enter: () => S.querySelector('[data-act=cutOk]').focus(),
      cutOk: () => run(async () => {
        if (!q || (many && !pick.size)) return; const r = await post(Object.assign({ action: 'cancel', reason: $('actWhy').value.trim(), expect: q.refund }, body()));      // the refund the passenger was told
        if (!r.ok) { fail(r.lost ? 'जवाफ आएन। बन्द गरेर टिकट हेर्नुहोस्, रद्द भइसकेको हुन सक्छ · No answer: close this and look at the ticket, it may be cancelled already' : r.msg || 'रद्द भएन · Not cancelled'); if (r.lost) { q = null; draw(); again(); B.load(1); } else quote(); return; }
        close(true); P.fx('ok'); P.say(r.msg || '✅ रद्द भयो · Cancelled', 'ok', true); if (r.data.status === 'cancelled') B.open = 0; again(); B.load(1);
      })
    }); my = on; quote();
  }

  /* ---------- note, photo ---------- */
  function edit(c) {
    open('✏️ सच्याउने · Correct', h`<p class="aw">${c.pnr} · सिट, भाडा र पैसा फेरिँदैन</p>${c.party.map(x => h`<label class="fld"><span>नाम · सिट ${x.label}</span><input class="edN" data-id="${x.pax}" maxlength="120" value="${x.name}" autocomplete="off"></label>`)}<label class="fld"><span>मोबाइल</span><input id="edP" inputmode="tel" maxlength="15" value="${c.phone}" autocomplete="off"></label><label class="fld"><span>ठेगाना</span><input id="edA" maxlength="180" value="${c.addr || ''}" autocomplete="off"></label>${bt('edOk', '✅ सेभ र नयाँ ticket', 'dark wide abuy')}`, {
      edOk: () => run(async () => {
        const names = {}; S.querySelectorAll('.edN').forEach(i => { names[i.dataset.id] = i.value.trim(); });
        const r = await post({ action: 'edit', pnr: c.pnr, names, phone: $('edP').value, address: $('edA').value.trim() }); if (!r.ok) return fail(r.msg);
        close(true); P.fx('ok'); P.say(r.msg, 'ok'); again(); B.load(1);
        if (r.data.changed) { await P.forget(c.pnr); if (await P.ask('नयाँ ticket छाप्ने?', h`<p>पुरानो कागजमा पुरानै नाम छ।</p>`.s, [['होइन', null], ['🖨️ छाप्ने', 1, 'dark']])) P.printNew(c.pnr, (mine(c) || {}).dc || '', r.data.slip, '🖨️ नयाँ ticket छापियो'); }
      })
    });
  }
  function note(c) {
    open('टिप्पणी · Note', h`<p class="aw">${c.name} · ${c.pnr}</p>${c.note ? h`<p class="an">${c.note}</p>` : ''}<label class="fld"><span>नयाँ टिप्पणी (पुरानो मेटिँदैन) · Added under the old ones</span><input id="actNote" maxlength="180" autocomplete="off" data-first></label>${bt('noteOk', '📝 राख्ने · Save', 'dark wide abuy')}`, {
      enter: () => on.noteOk(), noteOk: () => run(async () => {
        const text = $('actNote').value.trim(); if (!text) return fail('टिप्पणी लेख्नुहोस् · Write the note');
        const r = await post({ action: 'note', pnr: c.pnr, text }); if (!r.ok) return fail(r.msg);
        c.note = r.data.note || c.note; close(true); P.fx('ok'); P.say(r.msg, 'ok'); again();
      })
    });
  }
  /* not wider or taller than 1600 px: a phone's own picture is several MB, a counter's line is not */
  async function shrink(file) {
    let im; try { im = await createImageBitmap(file, { imageOrientation: 'from-image' }); } catch (e) { throw new Error('यो फोटो खुलेन, अर्को खिच्नुहोस् · This picture does not open, take another'); }
    const k = Math.min(1, 1600 / Math.max(im.width, im.height)), c = document.createElement('canvas'); c.width = Math.max(1, Math.round(im.width * k)); c.height = Math.max(1, Math.round(im.height * k));
    const x = c.getContext('2d'); x.fillStyle = '#fff'; x.fillRect(0, 0, c.width, c.height); x.drawImage(im, 0, 0, c.width, c.height); if (im.close) im.close();
    const b = await new Promise(ok => c.toBlob(ok, 'image/jpeg', .85)); if (!b) throw new Error('फोटो बनेन · No picture'); return b;
  }
  function photo(c) {
    const K = { id: '🆔 परिचयपत्र · ID', pay: '💳 भुक्तानीको फोटो · Payment' }, kinds = (c.photoKinds || ['id', 'pay']).filter(k => K[k]), people = c.party.filter((x, i, a) => a.findIndex(y => y.name === x.name && y.seat === x.seat) === i);
    let kind = kinds.length === 1 ? kinds[0] : '', blob = null, url = '';
    /* the apps' file button opens the gallery only: there the page's own camera takes the picture. It stops with the sheet. */
    const inApp = !!(window.__shgAndroid || window.__shariPos) && !!(navigator.mediaDevices && navigator.mediaDevices.getUserMedia); let shot = null;
    const dark = () => { if (shot) shot.getTracks().forEach(t => t.stop()); shot = null; if ($('actLive')) $('actLive').hidden = true; };
    const take = async f => { blob = null; draw(); blob = await shrink(f); if (url) URL.revokeObjectURL(url); url = URL.createObjectURL(blob); $('actPic').src = url; $('actPic').hidden = false; draw(); };
    const draw = () => { S.querySelectorAll('[data-kind]').forEach(b => { const y = b.dataset.kind === kind; b.classList.toggle('on', y); b.setAttribute('aria-pressed', y); }); if ($('actPax')) $('actPaxF').hidden = kind !== 'id'; S.querySelector('[data-act=photoOk]').disabled = !kind || !blob; };
    open('फोटो राख्ने · Add a photo', h`<p class="aw">${c.name} · ${c.pnr}</p><div class="agrid" role="group" aria-label="Kind">${kinds.map(k => h`<button type="button" class="btn" data-act="kind" data-kind="${k}" aria-pressed="false">${K[k]}</button>`)}</div>${people.length > 1 ? h`<label class="fld" id="actPaxF"><span>कसको · Whose</span><select id="actPax">${people.map(x => h`<option value="${x.pax}">${x.label} ${x.name}</option>`)}</select></label>` : ''}<div class="agrid">${inApp ? h`<button type="button" class="btn" data-act="live">📷 खिच्ने · Camera</button>` : h`<label class="btn af">📷 खिच्ने · Camera<input type="file" accept="image/*" capture="environment" data-file="1"></label>`}<label class="btn af">🖼️ फोटोबाट · Gallery<input type="file" accept="image/*" data-file="1"></label></div><div id="actLive" hidden><video id="actV" playsinline muted></video>${bt('snap', '📸 अहिले खिच्ने · Take it now', 'dark wide')}</div><img id="actPic" alt="" hidden>${bt('photoOk', '⬆️ राख्ने · Save the photo', 'dark wide abuy', 1)}`, {
      kind: b => { kind = b.dataset.kind; draw(); },
      file: i => run(async () => { const f = i.files && i.files[0]; i.value = ''; if (!f) return; dark(); await take(f); }),
      live: () => run(async () => {
        if (shot) return; let s; try { s = await navigator.mediaDevices.getUserMedia({ audio: false, video: { facingMode: { ideal: 'environment' }, width: { ideal: 1920 }, height: { ideal: 1080 } } }); } catch (e) { return fail('क्यामेरा खुलेन, "फोटोबाट" थिच्नुहोस् · The camera did not open, use Gallery'); }
        const v = $('actV'); if (!v) { s.getTracks().forEach(t => t.stop()); return; }      // closed while the app was still asking
        shot = s; v.srcObject = s; $('actPic').hidden = true; $('actLive').hidden = false; await v.play().catch(() => {});
        const w = setInterval(() => { if (shot !== s || !v.isConnected || S.hidden || document.hidden) { clearInterval(w); if (shot === s) dark(); else s.getTracks().forEach(t => t.stop()); } }, 400);
      }),
      snap: () => run(async () => {
        const v = $('actV'); if (!shot || !v.videoWidth) return; const k = document.createElement('canvas'); k.width = v.videoWidth; k.height = v.videoHeight; k.getContext('2d').drawImage(v, 0, 0);
        const b = await new Promise(ok => k.toBlob(ok, 'image/jpeg', .92)); dark(); if (b) await take(b);
      }),
      photoOk: () => run(async () => {
        if (!kind || !blob) return; const f = new FormData(); f.append('action', 'photo'); f.append('pnr', c.pnr); f.append('kind', kind); if (kind === 'id' && $('actPax')) f.append('pax', $('actPax').value); f.append('file', blob, kind + '.jpg');
        let j, stop = new AbortController(), t = setTimeout(() => stop.abort(), 60000);
        try { const o = { credentials: 'same-origin', cache: 'no-store', signal: stop.signal }, k = await (await fetch('/api/csrf.php', o)).json(); j = await (await fetch(API, Object.assign(o, { method: 'POST', headers: { 'X-CSRF-Token': (k.data && k.data.csrf) || '' }, body: f }))).json(); } catch (e) { return fail('फोटो गएन, नेट हेर्नुहोस् · Not sent'); } finally { clearTimeout(t); }
        if (!j.ok) return fail(j.message || j.error || 'फोटो राखिएन · Not saved');
        URL.revokeObjectURL(url); close(true); P.fx('ok'); P.say(j.message || '✅ फोटो राखियो · Photo saved', 'ok'); again();
      })
    }); draw();
  }

  /* ---------- the card of a taken berth ---------- */
  let cur = null, seq = 0, focused = '';
  const again = () => { if (cur) { cur.at = 0; cur.key = ''; card(cur.p); } };
  async function fetchCard(c) {
    const me = ++seq; c.at = Date.now(); let r; try { r = await P.api(API + '?pnr=' + encodeURIComponent(c.pnr)); } catch (e) { r = { ok: false, msg: '' }; }
    if (me !== seq || cur !== c) return; if (r.ok) { c.d = r.data; c.err = ''; } else c.err = r.msg || 'टिकटको विवरण आएन · Not loaded'; drawCard();
  }
  function card(p) {      // tl1: board.js, after every paint
    strip(); moving(); if (p || B.sel.length) T.hidden = true;
    if (!p) { cur = null; return; }
    const key = [p.seat, p.due, p.on, p.pay].join('|'); if (!cur || cur.pnr !== p.pnr) cur = { pnr: p.pnr, key: '', at: 0, d: null, err: '' };
    cur.p = p; drawCard(); if (up() && (cur.key !== key || Date.now() - cur.at > 120000)) { cur.key = key; fetchCard(cur); }
  }
  function drawCard() {
    const C = $('sbCard'), chips = C.querySelector('.chips'), acts = C.querySelector('.acts'), d = cur.d, off = !up(), can = d ? d.can : {}, s = d ? d.share : {}, p = cur.p;
    if (!chips || !acts) return; const tk = C.querySelector('[data-tk]'), mv = C.querySelector('[data-mv]'); [mv, tk].forEach(b => { if (b) acts.prepend(b); }); const link = web(s.url), others = d ? d.party.filter(x => x.pax !== p.id) : [], here = id => ((B.d && B.d.pax) || []).some(x => x.id === id);
    put(BOX, h`${off ? h`<p class="oldn">${NONET}</p>` : ''}${!d ? h`<p class="hintp">${off ? '' : cur.err || 'टिकट खुल्दैछ… · Loading'}${cur.err && !off ? bt('again', '⟳ फेरि · Again') : ''}</p>` : h`${can.pay ? h`<button type="button" class="btn apay" data-act="pay"${off ? OFF : ''}><span>💵 बाँकी लिने · Take</span><b>${dueText(d.money)}</b></button>` : ''}
      <div class="agrid">${can.board ? bt('board', '🧍 चढ्यो · Boarded', 'agreen', off) : ''}${link ? h`${bt('wa', '💬 WhatsApp मा पठाउने', 'agreen wbig', off)}${bt('copyt', '📋 टिकट कपी · Copy', '', off)}${bt('copy', '🔗 लिङ्क कपी', '', off)}${d.share.png ? bt('png', '📷 फोटो पठाउने', '', off) : ''}${d.share.pdf ? bt('pdf', '📄 PDF', '', off) : ''}${d.share.family ? bt('fam', '👨‍👩‍👧 परिवारलाई live बस', '', off) : ''}${canShare ? bt('share', '📤 पठाउने · Share', '', off) : ''}` : ''}${can.edit ? bt('edit', '✏️ सच्याउने', '', off) : ''}${can.note ? bt('note', '📝 टिप्पणी · Note', '', off) : ''}${can.photo ? bt('photo', '📷 फोटो · Photo', '', off) : ''}${can.cancel ? bt('cancel', d.cancelAsk ? '✖ रद्द अनुरोध · Cancel' : '✖ रद्द · Cancel', 'red', off) : ''}</div>
      ${others.length ? h`<div class="apar"><small>यही टिकटका अरू सिट · Same ticket</small>${others.map(x => here(x.pax) ? h`<button type="button" class="btn" data-px1="${x.pax}"><b>${x.label}</b> ${x.name}${x.on ? ' ✓' : ''}</button>` : h`<span><b>${x.label}</b> ${x.name}${x.on ? ' ✓' : ''}${x.date && x.date !== B.date ? ' · ' + nice(x.date) : ''}</span>`)}</div>` : ''}${d.note ? h`<p class="an">📝 ${d.note}</p>` : ''}${d.ref ? h`<p class="hintp">UTR: ${d.ref}</p>` : ''}${d.photos && d.photos.length ? h`<p class="aph">${d.photos.filter(x => /^\/admin\/[\w.-]+\?[\w=&-]+$/.test(x.url || '')).map((x, i) => h`<a class="btn" href="${x.url}" target="_blank" rel="noopener">${x.kind === 'id' ? '🆔' : '💳'} ${i + 1}</a>`)}</p>` : ''}`}`);
    chips.after(BOX); BOX.after(acts); const grid = d && BOX.querySelector('.agrid'); if (grid) [mv, tk].forEach(b => { if (b) grid.prepend(b); });      // board.js's own paper and move buttons, with the others
    const pg = acts.querySelector('[data-path*="booking-view"]'), w = acts.querySelector('[data-wa]');
    if (d && w && link) w.remove(); if (d && mv && !can.move) { mv.remove(); BOX.querySelectorAll('.whym').forEach(x => x.remove()); if (d.moveWhy) { const t = document.createElement('p'); t.className = 'hintp whym'; t.textContent = '↔️ ' + d.moveWhy; BOX.append(t); } } else if (mv) mv.disabled = off;
    if (d && pg) pg.textContent = (d.money.due > 0 && !can.pay ? '💰 बाँकी लिने / ' : '') + '📄 पूरा विवरण · Open';
    if (focused && document.activeElement === document.body) { const f = C.querySelector('[data-act="' + focused + '"]:not(:disabled)'); if (f) f.focus({ preventScroll: true }); }
  }
  document.addEventListener('focusin', e => { focused = ($('sbCard').contains(e.target) && e.target.dataset.act) || ''; });      // the card is drawn again every 20 s: the keyboard keeps its place
  async function board(c) {
    const n = c.party.filter(x => !x.on).length;
    if (!await P.ask('बस चढ्यो? · Boarded?', h`<p>${c.name}${n > 1 ? ' · ' + n + ' जना (पूरै टिकट)' : ''}</p>`.s, [['होइन', null], ['🧍 चढ्यो · Boarded', 1, 'dark']])) return;
    run(async () => { const r = await post({ action: 'board', pnr: c.pnr }); P.fx(r.ok ? 'ok' : 'no'); P.say(r.msg || 'चिन्ह लागेन · Not marked', r.ok ? 'ok' : 'bad', !r.ok); again(); B.load(1); });
  }

  /* ---------- moving a seat: board.js does it, this only shows the way out ---------- */
  function moving() {
    if (B.move && !((B.d && B.d.pax) || []).some(x => x.id === B.move)) { B.move = null; P.say(''); }
    if (B.move && B.view !== 'seat') { B.view = 'seat'; B.paint(); return; }
    const p = B.move && B.d.pax.find(x => x.id === B.move); MOVE.hidden = !p; if (p) put(MOVE, h`<span>↔️ <b>${p.seat}</b> ${p.name}: खाली सिट थिचे सर्छ, यात्रुको सिट थिचे साटिन्छ · Free seat = move, taken seat = swap</span><button type="button" class="btn" data-act="mvx">‹ फर्कने · Back <small>Esc</small></button>`);
  }
  function leave() { const id = B.move; B.move = null; P.say(''); B.open = id; B.paint(); }

  /* ---------- where the bus is, and its links ---------- */
  const buses = new Map(); let links = false;
  const ago = m => m < 1 ? 'भर्खर · just now' : m < 60 ? m + ' मिनेट अघि' : m < 2880 ? Math.floor(m / 60) + ' घण्टा अघि' : Math.floor(m / 1440) + ' दिन अघि', TT = 'समयतालिका अनुसार · by timetable, not GPS';
  /* one place, said the way it is known. Both lines are TripNow's word; asked at different moments, the coach's own live GPS beats an "arrived" that is only the clock's */
  function where(w, got) {
    const st = (B.d && B.d.trip && B.d.trip.state) || '', since = Math.floor((Date.now() - got) / 60000), age = (w.ageMin || 0) + since, at = w.fixAt ? nice(day(0, w.fixAt)) + ' ' + clock(w.fixAt) : '';
    const next = w.next && st !== 'arrived' && since < 5 ? h`<small>अर्को · Next: ${w.next.name}${w.next.time ? ' ' + w.next.time : ''}${w.next.etaMin ? ' (करिब ' + w.next.etaMin + ' मिनेटमा)' : ''}</small>` : '', late = w.delayMin > 0 && st !== 'arrived' ? h`<small>⏱ ${w.delayMin} मिनेट ढिला · late</small>` : '';
    if (st === 'cancelled' || w.state === 'cancelled') return h`<b>🚫 यो बस रद्द छ · Cancelled</b>`;
    if (w.state === 'arrived' || (st === 'arrived' && (B.d.trip.sure || !w.live || since >= 5))) return h`<b>🏁 ${w.to || w.place}</b><small>${(st === 'arrived' && B.d.trip.sure) || (w.state === 'arrived' && w.placeKind !== 'timetable') ? 'बस पुगिसक्यो · Arrived' : TT}</small>`;
    if (w.live && since < 5) return h`<b>🚌 ${w.place || 'बाटोमा · On the road'}</b><small class="lv">● GPS ${ago(age)}${w.kmh ? ' · ' + w.kmh + ' km/h' : ''}</small>${next}${late}`;
    if (w.fixAt) return h`<b>📍 ${w.place || 'अन्तिम ठाउँ'}</b><small>अन्तिम पटक देखिएको ${at} (${ago(age)}), अहिलेको होइन · Last seen, not live</small>${late}`;
    if (st === 'road' && w.state === 'running' && w.place) return h`<b>🚌 ${w.place} तिर</b><small>${TT}</small>${next}${late}`;
    return h`<b>${st === 'road' ? '🚌 ' + w.from + ' बाट ' + w.dep + ' मा छुटेको · Left' : '🕐 अझै छुटेको छैन · Not left yet'}</b><small>${TT}</small>${late}`;
  }
  function strip() {
    const sid = B.d && B.d.sid && !B.old ? B.d.sid : 0; let x = buses.get(sid);
    if (sid && up() && !document.hidden && P.page() === 'seat' && (!x || Date.now() - x.at > 60000)) {
      if (buses.size > 12) buses.clear(); x = Object.assign(x || { d: null, got: 0 }, { at: Date.now() }); buses.set(sid, x);
      P.api(API + '?bus=' + sid).then(r => { if (r.ok) { x.d = r.data; x.got = Date.now(); } if (B.sid === sid) drawBus(); }, () => {});
    }
    drawBus();
  }
  function drawBus() {
    const sid = B.d && B.d.sid, x = buses.get(sid), w = x && x.d && x.d.where, L = (x && x.d && x.d.links) || {}; BUS.hidden = !w || !w.sid; if (BUS.hidden) return;
    const off = !up(), dead = Date.now() / 1000 > w.depTs + 216000, row = (k, a, b) => L[k] && web(L[k].url) ? h`<div class="blr"><span>${a}<small>${b}</small></span>${bt(k + 'copy', '🔗 कपी · Copy', '', off)}${bt(k + 'wa', '💬 WhatsApp', '', off)}${canShare ? bt(k + 'share', '📤', '', off) : ''}</div>` : '';
    const f = BUS.contains(document.activeElement) ? document.activeElement.dataset.act : '';
    put(BUS, h`<div class="bw"><div class="bwt">${where(w, x.got)}</div>${dead || (!L.p && !L.c) ? '' : h`<button type="button" class="btn" data-act="links" aria-expanded="${links ? 'true' : 'false'}">🔗 बसको लिङ्क</button>`}</div>${links && !dead ? h`<div class="bl">${off ? h`<p class="oldn">${NONET}</p>` : ''}${row('p', 'यात्रुको लिङ्क · Customer link', 'बस कहाँ छ मात्र, यात्रुको नाम छैन')}${row('c', 'ड्राइभरको लिङ्क · Driver link', 'यो बसका यात्रु र सिट देखिन्छ, ड्राइभरलाई मात्र')}${L.c ? bt('newlink', '♻️ नयाँ ड्राइभर लिङ्क · New driver link', '', off) : ''}</div>` : ''}`);
    if (f) { const b = BUS.querySelector('[data-act="' + f + '"]'); if (b) b.focus({ preventScroll: true }); }
  }
  const bl = k => { const x = buses.get(B.d && B.d.sid); return (x && x.d && x.d.links && x.d.links[k]) || {}; };
  async function newlink() {
    const sid = B.d.sid; if (!await P.ask('नयाँ लिङ्क बनाउने? · New link?', h`<p><b>यो बसका पुराना सबै लिङ्क बन्द हुन्छन्</b>, यात्रुलाई पठाएको बसको लिङ्क पनि। ड्राइभरलाई नयाँ लिङ्क फेरि पठाउनुपर्छ।</p><p>Every old link of this bus stops, the customers' bus link too. Send the new one again.</p>`.s, [['होइन · No', null], ['बनाउने · Make', 1, 'red']])) return;
    run(async () => { const r = await post({ action: 'newlink', sid }), x = buses.get(sid); if (!r.ok) { P.fx('no'); return P.say(r.msg || 'बनेन · Not made', 'bad', true); } if (x && x.d) x.d.links = r.data.links || r.data; P.fx('ok'); P.say(r.msg || '✅ नयाँ लिङ्क बन्यो · New link made', 'ok'); drawBus(); again(); });
  }

  /* ---------- just sold: its link while the passenger is still at the counter ---------- */
  let soldAt = 0, sold = null;
  function drawSold() {
    const b = sold.b, s = sold.s || {}, link = web(s.url), wait = !sold.s;
    put(T, h`<div class="ch"><b class="no">${(b.got || []).join(', ')}</b><div><h2>✅ ${b.name}</h2><small>${b.pnr}</small></div><button type="button" class="x" data-act="soldx" aria-label="बन्द · Close">✕</button></div><div class="agrid">${bt('swa', '💬 WhatsApp मा पठाउने', 'agreen wbig')}${bt('scopyt', '📋 टिकट कपी · Copy')}${bt('spng', '📷 फोटो पठाउने')}${bt('spdf', '📄 PDF', '', wait || !s.pdf)}${s.family ? bt('sfam', '👨‍👩‍👧 परिवारलाई live बस') : ''}${bt('scopy', '🔗 लिङ्क कपी', '', wait || !link)}${canShare ? bt('sshare', '📤 पठाउने · Share', '', wait || !link) : ''}</div>`);
  }
  document.addEventListener('shg:sold', async e => {
    const b = e.detail; if (!b || !b.pnr) return; const me = sold = { b, s: P.fresh(b) }; soldAt = Date.now(); drawSold(); T.hidden = false; freeze();
    /* qr1 (owner: "ek click ma print, WhatsApp"): the passenger's chat opens by itself. A browser allows that only for a few seconds after a press; later the green button does it */
    if (+P.cfg().wa && b.phone && (P.W || !navigator.userActivation || navigator.userActivation.isActive)) DO.swa();
    let r; try { r = await P.api(API + '?pnr=' + encodeURIComponent(b.pnr)); } catch (x) { r = { ok: false }; } if (sold !== me) return; me.s = r.ok ? r.data.share : me.s || {}; P.easy.ready(b.pnr, me.s.png); drawSold();
  });

  /* ---------- the ticket check: camera, a scanner gun, or typed ---------- */
  const fine = () => matchMedia('(pointer:fine)').matches; let sc = { on: false, run: 0 };
  const scanBtn = document.createElement('button'); scanBtn.type = 'button'; scanBtn.className = 'btn actsc'; scanBtn.dataset.act = 'scan'; scanBtn.textContent = '📷 टिकट जाँच · Scan'; document.querySelector('.sbh').append(scanBtn);
  const camMsg = t => { const m = $('zMsg'); if (m) { m.textContent = t; m.hidden = !t; } };
  /* the bus at the door is the one on the board, while it is today's (or came from yesterday) */
  const door = () => { const d = B.d, t = d && d.trip; if (!d || !d.sid || !t || !['wait', 'road'].includes(t.state) || (B.date !== day() && B.date !== day(-1))) return null; const b = d.buses.find(x => x.sid === d.sid); return b ? { sid: b.sid, name: b.from + ' → ' + b.to + ' ' + b.dep } : null; };
  function scan() {
    if (sc.on) return; sc = { on: true, run: sc.run + 1, door: door(), any: false, res: null, busy: false, last: '', lastAt: 0, code: '', at: 0, stream: null };
    put(Z, h`<div class="zt"><h2>📷 टिकट जाँच · Check a ticket</h2><button type="button" class="x" data-act="scanx" aria-label="बन्द · Close">✕</button></div><div id="zBus"></div><div class="zc"><video id="zV" playsinline muted></video><i aria-hidden="true"></i><p id="zMsg"></p><div id="zRes" role="alert" hidden></div></div><form id="zF" autocomplete="off"><input id="zIn" maxlength="2000" aria-label="PNR, ४ अंकको नम्बर वा कोड · PNR, 4-digit number or code" placeholder="PNR / ४ अंक / कोड (स्क्यानर गन पनि)" enterkeyhint="go"><button type="submit" class="btn dark">जाँच्ने · Check</button></form>`);
    Z.setAttribute('role', 'dialog'); Z.setAttribute('aria-modal', 'true'); Z.setAttribute('aria-label', 'टिकट जाँच · Check a ticket');
    $('zF').addEventListener('submit', e => { e.preventDefault(); const v = $('zIn').value.trim(); if (v) check(v); else if (sc.res && Date.now() - sc.at > 700) next(); });      // some guns send Enter twice
    Z.hidden = false; freeze(); drawDoor(); (fine() ? $('zIn') : Z.querySelector('.x')).focus(); cam();
  }
  function drawDoor() { put($('zBus'), sc.door ? h`<button type="button" class="btn" data-act="door" aria-pressed="${sc.any ? 'false' : 'true'}">${sc.any ? '🚌 कुनै पनि बस · Any bus' : '🚌 यो बसको मात्र: ' + sc.door.name}<small>बदल्ने · Change</small></button>` : h``); }
  function stopCam() { sc.run++; if (sc.stream) sc.stream.getTracks().forEach(t => t.stop()); sc.stream = null; if ($('zV')) $('zV').srcObject = null; }
  function unscan() { stopCam(); sc.on = false; Z.hidden = true; put(Z, h``); freeze(); scanBtn.focus({ preventScroll: true }); }
  let jsqrP = null;
  const jsqr = () => window.jsQR ? Promise.resolve(true) : jsqrP || (jsqrP = new Promise(ok => { const s = document.createElement('script'); s.src = '/assets/agentpro/vendor/jsQR.js'; s.onload = () => ok(!!window.jsQR); s.onerror = () => { jsqrP = null; s.remove(); ok(false); }; document.head.append(s); }));
  async function detector() {
    try { if (!window.BarcodeDetector) return null; const f = (await window.BarcodeDetector.getSupportedFormats()).filter(x => x === 'qr_code' || x === 'code_128'); return f.includes('qr_code') ? new window.BarcodeDetector({ formats: f }) : null; } catch (e) { return null; }
  }
  const TICKET = /^\s*(SHG-TICKET\||SHG\d+-[A-Z2-9]{6}\s*$)/i;      // Slip80 prints three QR codes side by side: only VERIFY is the ticket
  const TYPE = ' तल कोड वा PNR लेख्नुहोस्, स्क्यानर गन पनि चल्छ · Type the code or PNR below, a scanner gun works too';
  async function cam() {
    const me = ++sc.run, dead = () => me !== sc.run || !sc.on; camMsg('क्यामेरा खुल्दैछ… · Opening the camera'); let s;
    if (!navigator.mediaDevices || !navigator.mediaDevices.getUserMedia) return camMsg('यहाँ क्यामेरा चल्दैन।' + TYPE);
    try { s = await navigator.mediaDevices.getUserMedia({ audio: false, video: { facingMode: { ideal: 'environment' }, width: { ideal: 1280 }, height: { ideal: 720 } } }); } catch (e) { if (!dead()) camMsg((e && (e.name === 'NotAllowedError' || e.name === 'SecurityError') ? 'क्यामेराको अनुमति दिइएको छैन।' : 'क्यामेरा खुलेन।') + TYPE); return; }
    if (dead()) { s.getTracks().forEach(t => t.stop()); return; }      // closed while Windows / Android was still asking
    const v = $('zV'); sc.stream = s; v.srcObject = s; await v.play().catch(() => {}); let det = await detector(); if (dead()) return;
    if (!det && !await jsqr()) { if (!dead()) { stopCam(); camMsg('QR पढ्ने भाग खुलेन।' + TYPE); } return; } if (dead()) return; camMsg('');
    const cv = document.createElement('canvas'), cx = cv.getContext('2d', { willReadFrequently: true });
    while (!dead()) {
      await P.sleep(130); if (dead()) return; if (sc.res || sc.busy || !S.hidden || v.readyState < 2 || !v.videoWidth) continue;
      const k = Math.min(1, 800 / v.videoWidth); cv.width = Math.round(v.videoWidth * k); cv.height = Math.round(v.videoHeight * k); cx.drawImage(v, 0, 0, cv.width, cv.height); let t = '';
      try { if (det) { const l = (await det.detect(cv)).map(x => x.rawValue || ''); t = l.find(x => TICKET.test(x)) || l[0] || ''; } else { const i = cx.getImageData(0, 0, cv.width, cv.height), q = window.jsQR(i.data, i.width, i.height, { inversionAttempts: 'dontInvert' }); t = (q && q.data) || ''; } } catch (e) { if (det) { det = null; if (!await jsqr()) { if (!dead()) { stopCam(); camMsg('QR पढ्न सकिएन।' + TYPE); } return; } } }
      if (t && !TICKET.test(t) && Date.now() - (sc.odd = sc.odd || Date.now()) < 1200) continue;      // the map or LIVE QR beside it: the VERIFY one comes into the picture in a moment
      if (t && !dead() && !sc.busy && !sc.res && !(t === sc.last && Date.now() - sc.lastAt < 3000)) check(t);      // the same paper still in front of the camera
    }
  }
  async function check(code) {
    if (sc.busy || !sc.on) return; sc.busy = true; sc.code = code; const me = sc; $('zIn').value = ''; sc.res = null; drawRes(h`<b class="zw">जाँच्दैछ… · Checking</b>`, 'wait');
    const r = await post(Object.assign({ action: 'check', code }, sc.door && !sc.any ? { sid: sc.door.sid } : {})); if (sc !== me || !sc.on) return; sc.busy = false;
    verdict(r.ok ? r.data : { tone: 'warn', title: r.lost ? '📡 जाँच्न सकिएन, नेट हेर्नुहोस् · Not checked, no internet' : '⚠️ ' + (r.msg || 'जाँच्न सकिएन · Not checked'), lines: r.lost ? ['यो टिकट ठीक छ कि छैन थाहा छैन · Nothing is known about this ticket yet'] : [], canBoard: false, retry: 1 });
  }
  const NEED = { note: 'अर्को दिन / बसको टिकट: जाँच पेजमा कारण लेखेर मात्र चढाउने', id: 'परिचयपत्र हेरेर जाँच पेजबाट चढाउने · Check the ID, board on the scan page', cash: '' };
  function verdict(d) {
    const need = d.needs || [], tone = ['ok', 'warn', 'bad'].includes(d.tone) ? d.tone : 'warn'; sc.res = d; sc.at = Date.now();
    drawRes(h`<b class="zw">${d.title}</b>${(d.lines || []).map(x => h`<span>${x}</span>`)}${need.map(n => NEED[n] ? h`<span>${NEED[n]}</span>` : '')}<p id="zE" class="ae" hidden></p><div class="za">${d.canBoard === true && d.pnr ? bt('zboard', '🧍 चढ्यो · Boarded', 'zgo') : ''}${need.includes('cash') && d.due > 0 && d.pnr ? bt('zpay', '💵 पैसा लिने · Take the money', 'zgo') : ''}${need.includes('id') || need.includes('note') ? h`<button type="button" class="btn" data-path="/admin/scan.php?pnr=${encodeURIComponent(d.pnr || '')}">📄 जाँच पेज · Scan page</button>` : ''}${d.retry ? bt('zagain', '⟳ फेरि जाँच्ने · Again') : ''}${bt('znext', 'अर्को टिकट › · Next', 'dark')}</div>`, tone);
    P.fx(tone === 'ok' ? 'ok' : tone === 'warn' ? 'bell' : 'no'); try { if (navigator.vibrate) navigator.vibrate(tone === 'ok' ? 40 : [90, 60, 90]); } catch (e) { /* silent */ }
    if (S.hidden) (fine() ? $('zIn') : Z.querySelector('[data-act=znext]')).focus();      // never on "Boarded": a gun's second Enter would press it
  }
  function drawRes(x, tone) { const z = $('zRes'); z.className = tone; put(z, x); z.hidden = false; }
  function next() { sc.last = sc.code; sc.lastAt = Date.now(); sc.odd = 0; sc.res = null; $('zRes').hidden = true; $('zIn').value = ''; if (fine()) $('zIn').focus(); if (!sc.stream) cam(); }
  async function zboard() {
    const d = sc.res; if (sc.busy || !d || d.canBoard !== true) return; sc.busy = true; const me = sc, b = Z.querySelector('[data-act=zboard]'); b.disabled = true; b.textContent = '…';
    const r = await post(Object.assign({ action: 'board', pnr: d.pnr }, sc.door && !sc.any ? { sid: sc.door.sid } : {})); if (sc !== me || !sc.on) { B.load(1); return; } sc.busy = false;
    if (r.lost) { b.disabled = false; b.textContent = '🧍 चढ्यो · Boarded'; const e = $('zE'); e.hidden = false; e.textContent = 'जवाफ आएन, फेरि थिच्नुहोस् · No answer, press again'; P.fx('no'); return; }
    verdict(r.ok ? { tone: 'ok', title: r.msg || '✅ चढ्यो · Boarded', lines: d.lines, pnr: d.pnr } : { tone: 'bad', title: r.msg || 'चिन्ह लागेन · Not marked', lines: d.lines, pnr: d.pnr }); B.load(1);
  }
  async function zpay() {
    const d = sc.res; if (sc.busy || !d) return; sc.busy = true; const me = sc; let r; try { r = await P.api(API + '?pnr=' + encodeURIComponent(d.pnr)); } catch (e) { r = { ok: false }; } me.busy = false; if (sc !== me || !sc.on || sc.res !== d) return;
    if (r.ok && r.data.can.pay) return pay(r.data, () => { if (sc === me && sc.on) check(sc.code); });      // paid: the same paper is asked again, now it may board
    const e = $('zE'); e.hidden = false; e.textContent = (!r.ok && r.msg) || 'यहाँबाट पैसा लिन मिल्दैन, अफिसलाई भन्नुहोस् · The office takes this one'; P.fx('no');
  }

  /* ---------- wiring ---------- */
  const DO = {
    close: () => close(), pay: () => pay(cur.d), cancel: () => cancel(cur.d), note: () => note(cur.d), edit: () => edit(cur.d), photo: () => photo(cur.d), board: () => board(cur.d), again, mvx: leave,
    copy: b => copy(b, cur.d.share.url), wa: () => P.easy.chat({ phone: cur.d.phone, wa: cur.d.share.wa, text: cur.d.share.text || cur.d.share.url }), copyt: b => copy(b, cur.d.share.text || cur.d.share.url), scopyt: b => copy(b, (sold.s && sold.s.text) || P.words(sold.b)), share: () => send(cur.d.share.text || cur.d.share.url),
    links: () => { links = !links; drawBus(); }, pcopy: b => copy(b, bl('p').url), ccopy: b => copy(b, bl('c').url), pwa: () => wa('', bl('p').text), cwa: () => wa('', bl('c').text), pshare: () => send(bl('p').text), cshare: () => send(bl('c').text), newlink,
    spng: () => P.photo(sold.b, sold.s || undefined), png: () => P.photo(Object.assign({}, cur.p, { pnr: cur.d.pnr, name: cur.d.name, phone: cur.d.phone, got: [cur.p.seat], date: B.date }), cur.d.share),
    spdf: () => pdf(sold.s), pdf: () => pdf(cur.d.share),
    fam: () => wa('', cur.d && cur.d.share.family), sfam: () => wa('', sold.s && sold.s.family),
    scopy: b => copy(b, sold.s && sold.s.url), swa: async () => { const me = sold; for (let i = 0; i < 24 && !me.s && P.live().net; i++) await P.sleep(100); if (sold !== me) return; const s = me.s || {}; P.easy.chat({ phone: sold.b.phone, country: sold.b.country, wa: s.wa, text: s.text || P.words(sold.b) }); }, sshare: () => send(sold.s && (sold.s.text || sold.s.url)), soldx: () => { T.hidden = true; },
    scan, scanx: unscan, door: () => { sc.any = !sc.any; drawDoor(); if (sc.res && sc.code) check(sc.code); }, zboard, zpay, zagain: () => check(sc.code), znext: next
  };
  document.addEventListener('click', e => { const b = e.target.closest('[data-act]'); if (!b || b.disabled) return; const k = b.dataset.act, f = (S.contains(b) && on[k]) || DO[k]; if (f && (!busy || !S.contains(b))) f(b); });
  S.addEventListener('input', () => { if (on.input) on.input(); });
  S.addEventListener('change', e => { if (e.target.dataset.file && on.file) on.file(e.target); });
  window.addEventListener('keydown', e => {      // before the page's own keys: F9 must not sell under a sheet
    if (!e.key || !$('ask').hidden) return; const sheet = !S.hidden, x = e.target;
    if (e.key === 'Escape') { if (sheet) close(); else if (sc.on) unscan(); else if (B.move && P.page() === 'seat') leave(); else return; e.preventDefault(); e.stopPropagation(); return; }
    if (!sheet && !sc.on) return; if (/^F[2349]$/.test(e.key)) { e.preventDefault(); e.stopPropagation(); return; }
    if (sheet) { if (e.key === 'Enter' && x.tagName === 'INPUT' && x.type !== 'file' && on.enter) { e.preventDefault(); if (!e.repeat) on.enter(); } return; }
    if (e.key.length === 1 && e.key !== ' ' && !e.ctrlKey && !e.metaKey && !e.altKey && x !== $('zIn')) { $('zIn').value = ''; $('zIn').focus(); }      // the gun types wherever the focus is
  }, true);
  document.addEventListener('visibilitychange', () => { if (!sc.on) return; if (document.hidden) stopCam(); else if (!sc.stream) cam(); });
  window.addEventListener('pagehide', () => { if (sc.on) stopCam(); });
  let was = up(); setInterval(() => { const x = up(); if (!T.hidden && Date.now() - soldAt > 90000) T.hidden = true; if (x === was) return; was = x; if (cur) card(cur.p); else strip(); }, 1000);

  return { card, scan };
};
