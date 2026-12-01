/* assets/js/agent-earn.js — "तपाईंको कमिसन ≈ ₹X" before an agent sells (wc1 AE2, 2 Dec 2026).
 *
 * Loaded ONLY on admin/smartbook.php in Agent mode while agent_earn_preview_on = 1
 * (the page prints the tag), never on the customer app. It reads the exported
 * window.SmartBook.quote() (27-smartbook.js is not edited) and asks the server
 * (admin/api/agent-earn.php) what this ticket earns: the server runs the same
 * AgentWallet::commissionForBooking that pays the commission, so no rate logic
 * lives here. Shown as an estimate (≈); the ledger is final. ES5 for old phones.
 */
(function () {
  'use strict';
  if (!window.fetch || !document.querySelector) return;
  var URL_ = '/admin/api/agent-earn.php', meta = document.querySelector('meta[name="csrf"]');
  var csrf = meta ? meta.getAttribute('content') : '';
  var chip = null, lastSig = '', sentSig = '', timer = null, busy = false, last = null, tries = 0, off = false;

  function sb() { return window.SmartBook || null; }
  function txt(el, t) { if (el) el.textContent = t; }

  /* the quote's own figures; '' while there is no priced quote */
  function sigOf(q) {
    if (!q || !q.ok || !q.price || !q.seats || !q.seats.length) return '';
    return [Number(q.price.total) || 0, q.seats.length, Number(q.price.desk) || 0].join('|');
  }

  function ensureChip() {
    if (chip) return chip;
    var rail = document.getElementById('sbRail'); if (!rail) return null;
    chip = document.createElement('div');
    chip.id = 'aexChip'; chip.className = 'aex'; chip.hidden = true;
    chip.setAttribute('role', 'status'); chip.setAttribute('aria-live', 'polite');
    chip.innerHTML = '<b class="aex-v"></b><small class="aex-s"></small>';
    var bar = document.getElementById('sbBar');
    if (bar && bar.parentNode === rail) rail.insertBefore(chip, bar); else rail.appendChild(chip);
    var st = document.createElement('style');
    st.textContent = '.aex{margin:10px 0;padding:10px 12px;border-radius:12px;border:1.5px solid #0a8b4b;background:var(--card,#fff);color:var(--ink,#122)}'
      + '.aex b{display:block;font-size:16px;font-weight:800;font-variant-numeric:tabular-nums}'
      + '.aex small{display:block;font-size:12px;color:var(--mut,#667);margin-top:2px}';
    document.head.appendChild(st);
    return chip;
  }

  function paint(d) {
    last = d;
    var c = ensureChip(); if (!c) return;
    if (!d) { c.hidden = true; return; }
    txt(c.querySelector('.aex-v'), d.headline);
    txt(c.querySelector('.aex-s'), d.sub);
    c.hidden = false;
    sheetRow();
  }

  /* the Cash confirm sheet (#sbCv): one more row in its summary list */
  function sheetRow() {
    var dl = document.querySelector('#sbCv .sb-ok-sum dl'); if (!dl || !last) return;
    var row = dl.querySelector('.aex-row');
    if (!row) {
      row = document.createElement('div'); row.className = 'aex-row';
      row.appendChild(document.createElement('dt')); row.appendChild(document.createElement('dd'));
      dl.appendChild(row);
    }
    txt(row.firstChild, '💰 तपाईंको कमिसन · Your commission');
    txt(row.lastChild, last.short);
  }

  function ask(q, sig) {
    if (busy) return;
    busy = true; sentSig = sig;
    fetch(URL_, { method: 'POST', credentials: 'same-origin', cache: 'no-store',
      headers: { 'Content-Type': 'application/json', 'X-CSRF-Token': csrf, 'Accept': 'application/json' },
      body: JSON.stringify({ total: Number(q.price.total) || 0, seats: q.seats.length, desk: Number(q.price.desk) || 0 }) })
      .then(function (r) { return r.json(); })
      .then(function (j) {
        if (j && j.ok && j.data) { if (sig === lastSig) paint(j.data); }
        else if (j && (j.why === 'off' || j.why === 'role')) { off = true; paint(null); }
      })
      .catch(function () {})
      .then(function () {
        busy = false;
        /* the quote changed while this one was in flight: ask once more for the new one */
        if (!off && lastSig !== '' && lastSig !== sentSig) {
          var s2 = sb(), q2 = s2 && s2.quote ? s2.quote() : null;
          if (sigOf(q2) === lastSig) ask(q2, lastSig);
        }
      });
  }

  function tick() {
    if (off || document.hidden) return;
    var s = sb();
    if (!s) { if (++tries > 40) off = true; return; }
    if (s.mode && s.mode !== 'agent') { off = true; return; }
    var q = s.quote ? s.quote() : null, sig = sigOf(q);
    if (sig === '') { if (lastSig !== '') { lastSig = ''; paint(null); } return; }
    if (sig === lastSig) { if (last) sheetRow(); return; }
    lastSig = sig;
    clearTimeout(timer);
    timer = setTimeout(function () { if (sig === lastSig && sig !== sentSig) ask(q, sig); }, 400);
  }

  setInterval(tick, 700);
})();
