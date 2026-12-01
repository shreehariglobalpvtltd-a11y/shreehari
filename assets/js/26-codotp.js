/* =====================================================================
   26-codotp.js — the WhatsApp code sheet for a customer's CASH booking
   (1 Dec 2026, app1 A3; server switch cod_otp_on, default OFF).

   The booking endpoints (api/book.php, api/smartbook.php,
   api/quick-ticket.php) answer 428 { data: { need_otp, phone_masked,
   resendIn } } when a pay-at-boarding booking's mobile is not proven yet
   and a code was just sent. The caller's catch does one line:

     if (window.ShgCodOtp && ShgCodOtp.handle(err, retryFn)) return;

   The sheet takes the 6 digits (auto-advance, paste, one-time-code
   autofill), checks them at /api/cod-otp.php, then calls retryFn() — the
   SAME booking again, which the server now lets through (10-minute proof).
   Resend after 30 s; a resend nothing could deliver re-sends the booking,
   which the server then makes as "📞 call to confirm" (it never blocks).
   Words: coOtp* keys in 04-i18n.js. With the switch off no 428 ever comes,
   so nothing here runs.
   ===================================================================== */
(function () {
  'use strict';
  if (window.ShgCodOtp) return;

  var TX = function (k, en) { try { var s = typeof t === 'function' ? t(k) : ''; return s && s !== k ? s : en; } catch (e) { return en; } };
  var TF = function (k, en, vars) { var s = TX(k, en); Object.keys(vars || {}).forEach(function (v) { s = s.split('{' + v + '}').join(vars[v]); }); return s; };
  var post = function (body) { return shgApi.post('/cod-otp.php', body); };

  var css = ''
    + '.cdo-back{position:fixed;inset:0;z-index:2147483000;background:rgba(10,18,32,.55);display:flex;align-items:flex-end;justify-content:center}'
    + '@media (min-width:640px){.cdo-back{align-items:center}}'
    + '.cdo{background:var(--card,#fff);color:var(--ink,#16233C);width:100%;max-width:420px;border-radius:18px 18px 0 0;padding:18px 16px calc(16px + env(safe-area-inset-bottom,0px));box-shadow:0 -8px 30px rgba(0,0,0,.25);font:inherit}'
    + '@media (min-width:640px){.cdo{border-radius:18px}}'
    + '.cdo h2{margin:0 0 4px;font-size:18px;line-height:1.3}'
    + '.cdo p{margin:0 0 14px;color:var(--muted,#5C6B85);font-size:14px;line-height:1.45}'
    + '.cdo-boxes{display:flex;gap:8px;justify-content:center;margin:4px 0 10px}'
    + '.cdo-boxes input{width:44px;height:52px;flex:0 0 auto;text-align:center;font-size:22px;font-weight:700;border:1.5px solid var(--line,#C9D3E3);border-radius:10px;background:var(--bg,#F6F8FC);color:inherit;padding:0}'
    + '.cdo-boxes input:focus{outline:none;border-color:#0054A8;box-shadow:0 0 0 3px rgba(0,84,168,.2)}'
    + '@media (max-width:360px){.cdo-boxes{gap:6px}.cdo-boxes input{width:40px;height:48px}}'
    + '.cdo-err{min-height:20px;color:var(--bad,#C53030);font-size:13.5px;text-align:center;margin:0 0 8px}'
    + '.cdo-row{display:flex;gap:10px;justify-content:space-between;align-items:center}'
    + '.cdo-row button{min-height:44px;border-radius:10px;font:inherit;font-size:14.5px;padding:0 14px;cursor:pointer}'
    + '.cdo-resend{background:none;border:0;color:#0054A8;font-weight:600}'
    + '.cdo-resend:disabled{color:var(--muted,#5C6B85);cursor:default;font-weight:400}'
    + '.cdo-x{background:none;border:1px solid var(--line,#C9D3E3);color:inherit}'
    + '.cdo.busy .cdo-boxes input{opacity:.6}';

  var st = { box: null, retry: null, timer: 0, left: 0, busy: false };

  function ensureCss() {
    if (document.getElementById('cdoCss')) return;
    var s = document.createElement('style'); s.id = 'cdoCss'; s.textContent = css; document.head.appendChild(s);
  }
  function inputs() { return st.box ? Array.prototype.slice.call(st.box.querySelectorAll('.cdo-boxes input')) : []; }
  function code() { return inputs().map(function (i) { return i.value; }).join(''); }
  function setErr(m) { var e = st.box && st.box.querySelector('.cdo-err'); if (e) e.textContent = m || ''; }

  function tick() {
    var b = st.box && st.box.querySelector('.cdo-resend'); if (!b) return;
    if (st.left > 0) { b.disabled = true; b.textContent = TF('coOtpResendIn', 'Resend in {s} s', { s: st.left }); st.left--; st.timer = setTimeout(tick, 1000); }
    else { b.disabled = false; b.textContent = TX('coOtpResend', 'Resend code'); }
  }
  function countdown(sec) { clearTimeout(st.timer); st.left = Math.max(0, Math.min(900, sec | 0)); tick(); }

  function close() {
    clearTimeout(st.timer);
    if (st.box && st.box.parentNode) st.box.parentNode.removeChild(st.box);
    st.box = null; st.busy = false;
    document.removeEventListener('keydown', onKey, true);
  }
  function onKey(e) { if (e.key === 'Escape' && st.box) { e.preventDefault(); close(); } }

  function fill(digits, from) {
    var ins = inputs(), d = String(digits || '').replace(/\D/g, ''), i = from || 0;
    for (var k = 0; k < d.length && i < ins.length; k++, i++) ins[i].value = d.charAt(k);
    var next = ins[Math.min(i, ins.length - 1)]; if (next) next.focus();
    if (code().length === ins.length) submit();
  }

  function submit() {
    if (st.busy) return;
    var c = code(), n = inputs().length;
    if (c.length !== n) { setErr(TX('coOtpNeed', 'Type all 6 digits.')); return; }
    st.busy = true; st.box.classList.add('busy'); setErr(TX('coOtpChecking', 'Checking…'));
    post({ action: 'verify', code: c }).then(function () {
      var again = st.retry; close();
      try { if (typeof toast === 'function') toast('✅ ' + TX('coOtpOk', 'Mobile confirmed')); } catch (e) {}
      if (typeof again === 'function') again();
    }).catch(function (e) {
      if (e && e.status === 410) { var again0 = st.retry; close(); if (typeof again0 === 'function') again0(); return; }   // session forgot the number: book again (new code)
      st.busy = false; if (st.box) st.box.classList.remove('busy');
      setErr(e && e.status === 401 ? TX('coOtpBad', 'That code is not right — check WhatsApp and try again.') : ((e && e.message) || TX('coOtpBad', 'That code is not right.')));
      inputs().forEach(function (i) { i.value = ''; }); var f = inputs()[0]; if (f) f.focus();
    });
  }

  function resend() {
    var b = st.box && st.box.querySelector('.cdo-resend'); if (b) b.disabled = true;
    setErr('');
    post({ action: 'request' }).then(function (d) {
      if (d && d.sent) { setErr(''); try { if (typeof toast === 'function') toast(TX('coOtpSentT', 'A new code is on WhatsApp')); } catch (e) {} countdown(d.resendIn || 30); return; }
      // nothing could be delivered: the booking goes ahead and the office calls to confirm
      var again = st.retry; close(); if (typeof again === 'function') again();
    }).catch(function (e) {
      if (e && e.status === 410) { var again0 = st.retry; close(); if (typeof again0 === 'function') again0(); return; }
      setErr((e && e.message) || '');
      countdown((e && e.data && e.data.resendIn) || 30);
    });
  }

  function open(info, retry) {
    ensureCss(); close();
    st.retry = retry;
    var n = Math.max(4, Math.min(8, (info && info.length) | 0 || 6));
    var back = document.createElement('div'); back.className = 'cdo-back';
    var boxes = '';
    for (var i = 0; i < n; i++) {
      boxes += '<input type="text" inputmode="numeric" pattern="[0-9]*" maxlength="' + (i === 0 ? n : 1) + '"'
        + (i === 0 ? ' autocomplete="one-time-code"' : ' autocomplete="off"')
        + ' aria-label="' + TF('coOtpDigit', 'Digit {n}', { n: i + 1 }) + '">';
    }
    var masked = String((info && info.phone_masked) || '').replace(/[<>&"]/g, '');
    back.innerHTML = '<form class="cdo" role="dialog" aria-modal="true" aria-labelledby="cdoT" novalidate>'
      + '<h2 id="cdoT">🔐 ' + TX('coOtpT', 'Confirm your mobile') + '</h2>'
      + '<p>' + TF('coOtpS', 'Cash booking: we sent a 6-digit code to WhatsApp {p}. Type it to confirm your seat.', { p: '<b dir="ltr">+' + masked + '</b>' }) + '</p>'
      + '<div class="cdo-boxes">' + boxes + '</div>'
      + '<div class="cdo-err" role="alert" aria-live="polite"></div>'
      + '<div class="cdo-row"><button type="button" class="cdo-resend"></button>'
      + '<button type="button" class="cdo-x">' + TX('coOtpCancel', 'Cancel') + '</button></div>'
      + '</form>';
    document.body.appendChild(back);
    st.box = back;
    var form = back.querySelector('form');
    form.addEventListener('submit', function (e) { e.preventDefault(); submit(); });
    back.addEventListener('click', function (e) { if (e.target === back) close(); });
    back.querySelector('.cdo-x').addEventListener('click', close);
    back.querySelector('.cdo-resend').addEventListener('click', resend);
    inputs().forEach(function (inp, idx) {
      inp.addEventListener('input', function () {
        var v = inp.value.replace(/\D/g, '');
        if (v.length > 1) { inp.value = ''; fill(v, idx); return; }   // autofill / fast typing into one box
        inp.value = v;
        if (v && idx < n - 1) inputs()[idx + 1].focus();
        if (code().length === n) submit();
      });
      inp.addEventListener('keydown', function (e) {
        if (e.key === 'Backspace' && !inp.value && idx > 0) { var p = inputs()[idx - 1]; p.value = ''; p.focus(); e.preventDefault(); }
        else if (e.key === 'ArrowLeft' && idx > 0) inputs()[idx - 1].focus();
        else if (e.key === 'ArrowRight' && idx < n - 1) inputs()[idx + 1].focus();
      });
      inp.addEventListener('paste', function (e) {
        var txt = (e.clipboardData || window.clipboardData);
        txt = txt ? txt.getData('text') : '';
        if (txt) { e.preventDefault(); fill(txt, idx); }
      });
    });
    document.addEventListener('keydown', onKey, true);
    countdown((info && info.resendIn) || 30);
    setTimeout(function () { var f = inputs()[0]; if (f) f.focus(); }, 60);
  }

  window.ShgCodOtp = {
    /** true = the error was "type the code" and the sheet took over; the caller stops. */
    handle: function (err, retry) {
      var d = err && err.data;
      if (!d || d.need_otp !== true || typeof document === 'undefined') return false;
      open(d, retry);
      return true;
    },
    close: close
  };
})();
