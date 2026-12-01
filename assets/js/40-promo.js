/* wc1 B6: offers strip (MK2), refer-a-friend (MK3), offer choices (MK4), each behind its
   public switch; words come from the server. No seat counts, no timers. ?fr= is no agent code. */
(function () {
  'use strict';
  var S = (window.SHG_BOOT && window.SHG_BOOT.settings) || {};
  function on(k) { return S[k] === true || S[k] === 1; }
  var STRIP = on('promo_strip_on'), FR = on('friend_ref_on'), PREFS = on('promo_prefs_on');
  if (!(STRIP || FR || PREFS) || typeof shgApi === 'undefined') return;

  function lg() { var l = typeof LANG === 'string' ? LANG : 'ne'; return /^(ne|hi)$/.test(l) ? l : 'en'; }
  function pick(o) { return (o && (o[lg()] || o.ne || o.en)) || ''; }
  function lsG(k) { try { return JSON.parse(localStorage.getItem(k) || 'null'); } catch (e) { return null; } }
  function lsS(k, v) { try { if (v == null) localStorage.removeItem(k); else localStorage.setItem(k, JSON.stringify(v)); } catch (e) {} }
  function el(t, c, x) { var n = document.createElement(t); if (c) n.className = c; if (x != null) n.textContent = x; return n; }
  function $(id) { return document.getElementById(id); }
  function btn(c, x, fn) { var b = el('button', c, x); b.type = 'button'; b.onclick = fn; return b; }
  function msg(m) { if (m && typeof toast === 'function') toast(m); }
  function nop() {}
  function oops(e) { msg('⚠️ ' + (e && e.message || '')); }
  function usr() { return typeof USER !== 'undefined' && USER ? USER : {}; }
  function vPhone() { var u = usr(); return (u.verified && u.phone) || ''; }
  function at(rx) { return rx.test(location.hash || ''); }
  var HOME = /^(#\/?(home)?)?($|\?)/, MY = /^#\/my($|\?)/;

  var css = el('style'), LN = '1px solid var(--line,#E2E9F4)', MU = 'color:var(--muted,#5C6B85);';
  css.textContent = '.pm-strip{display:flex;gap:10px;overflow-x:auto;padding:8px 16px}html.pj-open .pm-strip{display:none!important}'
    + '.pm-it{flex:0 0 min(86%,340px);display:flex;gap:6px;align-items:center;min-height:56px;border-radius:14px;padding:6px 4px 6px 12px;background:#FDEFD8;border:1px solid #F3D9B0;color:#6b3d05;font-size:13.5px;font-weight:700}'
    + '.pm-it small{display:block;font-weight:600}.pm-tx{flex:1;min-width:0}.pm-it button{min-width:44px;min-height:44px;border:0;background:none;color:inherit;font:inherit}'
    + '.pm-card{background:var(--card,#fff);border:' + LN + ';border-radius:16px;padding:14px 16px;margin-top:16px}.pm-card b{display:block;font-size:16px}.pm-card p{font-size:13px;' + MU + 'margin:4px 0 10px}'
    + '.pm-row{display:flex;gap:10px;align-items:center;min-height:48px;border-top:' + LN + '}.pm-row span{flex:1}.pm-row small{display:block;font-size:12px;' + MU + '}'
    + '.pm-btns{display:flex;flex-wrap:wrap;gap:8px}';
  document.head.appendChild(css);

  /* MK2: strip below the notices, home only */
  var box = null, items = null;
  function closed() { var m = lsG('shg:promo:x') || {}, n = Date.now(), k; for (k in m) if (m[k] < n) delete m[k]; return m; }
  function book(it) {
    if (it.dir && typeof setSearchDir === 'function') { try { setSearchDir(it.dir); } catch (e) {} }
    var sel = $('pointSel'), t = String(it.town || '').toLowerCase(), o = sel ? sel.options : [], i;
    for (i = 0; t && i < o.length; i++) if (!o[i].value.toLowerCase().indexOf(t)) { sel.value = o[i].value; try { sel.dispatchEvent(new Event('change')); } catch (e) {} break; }
    if (typeof scrollHomeTarget === 'function') scrollHomeTarget('search-anchor');
  }
  function strip() {
    if (!items) return;
    var x = closed(), n = 0;
    if (!box) {
      var a = $('noticeBar') || $('offerRibbon');
      if (!a) return;
      box = el('div', 'pm-strip hide'); box.id = 'promoStrip';
      a.parentNode.insertBefore(box, a.nextSibling);
    }
    box.textContent = '';
    items.forEach(function (it) {
      if (x[it.id]) return;
      var c = el('div', 'pm-it'), tx = el('div', 'pm-tx', pick(it.text)), sub = pick(it.sub);
      c.appendChild(el('span', '', it.kind === 'offer' ? '🏷' : it.kind === 'festival' ? '🪔' : '📢'));
      if (sub) tx.appendChild(el('small', '', sub));
      c.appendChild(tx);
      if (it.cta === 'book') c.appendChild(btn('', '→', function () { book(it); }));
      // ✕ = hidden 7 days, this phone only
      c.appendChild(btn('', '✕', function () { var m = closed(); m[it.id] = Date.now() + 7 * 864e5; lsS('shg:promo:x', m); strip(); }));
      box.appendChild(c); n++;
    });
    box.classList.toggle('hide', !(n && at(HOME)));
  }
  function loadStrip() {
    var c = usr().country;
    shgApi.get('/promos.php' + (c === 'NP' || c === 'IN' ? '?c=' + c : '')).then(function (d) { items = (d && d.items) || []; strip(); }).catch(nop);
  }

  /* MK3: refer-a-friend, claimed after the WhatsApp code */
  var mm = FR && (location.search + location.hash).match(/[?&]fr=(F[A-Za-z0-9]{6})(?![A-Za-z0-9])/);
  if (mm) lsS('shg:fr', { c: mm[1].toUpperCase(), at: Date.now() });
  var busy = false, mine = null, mineFor = '';
  function claim() {
    var p = lsG('shg:fr');
    if (!p || !vPhone() || busy) return;
    if (!(Date.now() - p.at < 30 * 864e5)) { lsS('shg:fr', null); return; }
    busy = true;
    shgApi.post('/friend-ref.php', { action: 'claim', code: p.c }).then(function (r) {
      if (r && r.why !== 'off') { lsS('shg:fr', null); msg((r.ok ? '🤝 ' : '') + r.msg); }
    }).catch(nop).then(function () { busy = false; });
  }
  function card(id) {
    var c = $(id) || el('div', 'pm-card');
    c.id = id; c.textContent = ''; if (!c.parentNode) wrap.appendChild(c);
    return c;
  }
  function friend() {
    var ph = vPhone(), o = $('pmFriend');
    if (!ph) { if (o) o.parentNode.removeChild(o); return; }
    if (mine && mineFor === ph) { drawFriend(); return; }
    shgApi.get('/friend-ref.php?action=mine&lang=' + lg()).then(function (d) {
      if (d && d.code) { mine = d; mineFor = ph; drawFriend(); }
    }).catch(nop);
  }
  function drawFriend() {
    var d = mine, u = d.ui || {}, c = card('pmFriend');
    c.appendChild(el('b', '', u.t)); c.appendChild(el('p', '', d.rewardText || u.p));
    if (d.invited) c.appendChild(el('p', '', u.n + d.invited));
    var bs = el('div', 'pm-btns'), wa = el('a', 'btn btn-blue', u.wa);
    wa.href = 'https://wa.me/?text=' + encodeURIComponent(d.shareText); wa.target = '_blank'; wa.rel = 'noopener';
    bs.appendChild(wa);
    if (navigator.share) bs.appendChild(btn('btn btn-ghost', u.share, function () { navigator.share({ text: d.shareText }).catch(nop); }));
    c.appendChild(bs);
  }

  /* MK4: offer choices (trip alerts stay on the ticket card) */
  var ep = '', P = null;
  function canPush() { P = window.SHGPush; return !!(P && P.supported()); }
  function prefs() {
    (canPush() ? P.current().then(function (s) { ep = s ? s.endpoint : ''; }).catch(nop) : Promise.resolve())
      .then(function () { return shgApi.post('/promo-prefs.php', { action: 'status', endpoint: ep, lang: lg() }); })
      .then(function (st) { if (st && st.on) drawPrefs(st); }).catch(nop);
  }
  function setPref(b) {
    b.action = 'set'; b.endpoint = ep; b.lang = lg();
    shgApi.post('/promo-prefs.php', b).then(drawPrefs).catch(function (e) { oops(e); prefs(); });
  }
  function drawPrefs(st) {
    var t = st.ui || [], c = card('pmPrefs'), cp = canPush(), anon = !st.signedIn && !st.pushSub;
    c.appendChild(el('b', '', t[0])); c.appendChild(el('p', '', t[1]));
    function row(label, val, dis, note, k) {
      var r = el('label', 'pm-row'), s = el('span', '', label), i = el('input');
      i.type = 'checkbox'; i.checked = !!val; i.disabled = !!dis;
      if (note) s.appendChild(el('small', '', note));
      i.onchange = function () {
        i.disabled = true;
        var b = {}; b[k] = i.checked;
        if (k !== 'push' || !i.checked || st.pushSub) { setPref(b); return; }
        // register the server row first
        P.subscribe().then(function (s) { ep = s.endpoint; setPref(b); })
          .catch(function (e) { oops(e); drawPrefs(st); });
      };
      r.appendChild(s); r.appendChild(i); c.appendChild(r);
    }
    row(t[2], st.push, !cp || anon, cp ? anon ? t[6] : '' : t[5], 'push');
    row(t[3], st.wa === 'on', st.wa === 'signin' || st.wa === 'stop', { signin: t[6], stop: t[7] }[st.wa], 'wa');
    row(t[4], st.voice, anon, anon ? t[6] : '', 'voice');
  }

  /* beside #myBody (redrawn often) */
  var wrap = null, tmr = 0, prefsFor = null;
  function my() {
    if (!at(MY)) { if (wrap) wrap.classList.add('hide'); return; }
    if (!mb) return;
    if (!wrap) { wrap = el('div'); wrap.id = 'promoMy'; mb.parentNode.insertBefore(wrap, mb.nextSibling); }
    wrap.classList.remove('hide');
    if (FR) friend();
    if (PREFS && (!$('pmPrefs') || prefsFor !== vPhone())) { prefsFor = vPhone(); prefs(); }
  }
  function route() { if (STRIP) strip(); if (FR) claim(); my(); }
  window.addEventListener('hashchange', route);
  var mb = $('myBody');
  if (mb && window.MutationObserver) new MutationObserver(function () { clearTimeout(tmr); tmr = setTimeout(my, 300); }).observe(mb, { childList: true });
  function go() { if (STRIP) loadStrip(); route(); }
  if (window.requestIdleCallback) window.requestIdleCallback(go, { timeout: 3000 }); else setTimeout(go, 1200);
})();
