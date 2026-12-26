/* =====================================================================
   25-onboard.js — FIRST-OPEN WELCOME SHEET  (1 Dec 2026, app1 A1)

   Switch onboard_on (Admin settings, default OFF). Sent to the browser
   only while on (Settings::publicSettings), so with it off this file reads
   one flag and returns - nothing is drawn, stored or listened to.

   Who sees it: a customer on the customer door, once per phone - never the
   S Hari Manage app (SHG_BOOT.door = 'staff'), a signed-in staff / agent /
   counter (SHG_BOOT.staff), a signed-in account (it already holds the name
   and mobile), ?nob=1, ?counter=1, a crawler, a deep link (#/ticket/...),
   or a phone where localStorage shg:onboard = 'done' or shg:pax already
   holds a passenger.

   When: AFTER the boot scene. The boot owner fires window 'shg:boot-done'
   and sets <html data-booted="1">; this also notices the old #appSplash
   leaving, and opens anyway after 3.5 s.

   Three steps, "Skip" on each (Skip / Esc / Close = done for good):
     1 language  - नेपाली / हिन्दी / English / ગુજરાતી, applied at once
                   through 04-i18n.js setLang() (the header picker's setter)
     2 name + mobile - +91 India (6-9...) / +977 Nepal (97/98...), 10 digits;
                   saved to localStorage shg:pax in PaxMemory's format
                   (07-checkout.js), so the first checkout is pre-filled
     3 ready     - a check mark (transform / opacity only) and Close
   Light, full screen, 44 px+ targets, focus trap, prefers-reduced-motion.
   ===================================================================== */
(function () {
  'use strict';

  var B = window.SHG_BOOT || {};
  var S = B.settings || {};
  var onv = S.onboard_on;
  if (!(onv === true || onv === 1 || onv === '1')) return;

  var DONE_KEY = 'shg:onboard', PAX_KEY = 'shg:pax';

  function lsGet(k) { try { return localStorage.getItem(k); } catch (e) { return null; } }
  function lsSet(k, v) { try { localStorage.setItem(k, v); } catch (e) {} }
  function tr(k) { try { var s = typeof t === 'function' ? t(k) : k; return (s == null || s === k) ? '' : s; } catch (e) { return ''; } }
  function curLang() { try { if (typeof LANG === 'string' && LANG) return LANG; } catch (e) {} return lsGet('shg:lang') || 'ne'; }
  function paxRec() {
    try { var v = JSON.parse(lsGet(PAX_KEY) || 'null'); return (v && Array.isArray(v.people) && v.people.length) ? v : null; }
    catch (e) { return null; }
  }

  function eligible() {
    if (B.door === 'staff' || B.staff) return false;           /* S Hari Manage / staff, agent, counter */
    if (B.user) return false;                                   /* an account already has name + mobile */
    var q = location.search || '';
    if (/[?&](nob|counter)=1(&|$)/.test(q)) return false;
    if (lsGet(DONE_KEY) === 'done') return false;
    if (/bot|crawl|spider|slurp|lighthouse|pagespeed/i.test(navigator.userAgent || '')) return false;
    if (paxRec()) { lsSet(DONE_KEY, 'done'); return false; }   /* booked here before: nothing to ask */
    return true;
  }
  function onHome() { var h = location.hash || ''; return h === '' || h === '#' || h === '#/' || h === '#/home'; }

  /* web1 (25 Dec 2026): the one-tap form can be used from the first second, this sheet comes seconds
     later. A visitor who has already touched the page or typed is not covered over: the sheet stays
     away for this visit and asks next time. (Taps on the boot scene itself do not count.) */
  var busy = false;
  function onUse(e) {
    var n = e.target;
    if (e.isTrusted === false) return;                     /* a script filled a box, not the visitor */
    if (n && n.closest && n.closest('#appSplash')) return;
    busy = true; stopUse();
  }
  function stopUse() { ['pointerdown', 'keydown', 'input'].forEach(function (k) { document.removeEventListener(k, onUse, true); }); }
  ['pointerdown', 'keydown', 'input'].forEach(function (k) { document.addEventListener(k, onUse, true); });
  function inUse() {
    if (busy || window.SHG_IN_USE) return true;
    /* not document.activeElement: the page itself puts the cursor in the name box */
    return ['otName', 'otPhone'].some(function (id) { var f = document.getElementById(id); return !!(f && f.value); });
  }

  /* ---------- wait for the boot scene ---------- */
  function afterBoot(fn) {
    var fired = false, poll = 0, timer = 0;
    function go() {
      if (fired) return; fired = true;
      clearInterval(poll); clearTimeout(timer);
      window.removeEventListener('shg:boot-done', go);
      setTimeout(fn, 250);   /* let the home paint first */
    }
    function bootGone() {
      if (document.documentElement.dataset.booted === '1') return true;
      var s = document.getElementById('appSplash');
      return !s || !s.isConnected;   /* the old splash removes itself when it ends */
    }
    if (bootGone()) { go(); return; }
    window.addEventListener('shg:boot-done', go);
    poll = setInterval(function () { if (bootGone()) go(); }, 250);
    timer = setTimeout(go, 3500);
  }

  /* ---------- styles (injected once, only when the sheet opens) ---------- */
  var CSS = ''
    + 'html.shg-ob-open,html.shg-ob-open body{overflow:hidden}'
    + '#shgOb{position:fixed;inset:0;z-index:2147482000;display:flex;flex-direction:column;overflow-y:auto;-webkit-overflow-scrolling:touch;'
    + 'background:linear-gradient(160deg,#FFF1E2 0%,#FFFFFF 46%,#E8F2FF 100%);color:#13244A;color-scheme:light;'
    + 'font-family:Poppins,"Noto Sans Devanagari","Noto Sans Gujarati",system-ui,-apple-system,"Segoe UI",sans-serif;opacity:0;transition:opacity .25s ease}'
    + '#shgOb.in{opacity:1}'
    + '#shgOb::before,#shgOb::after{content:"";position:fixed;border-radius:50%;pointer-events:none;z-index:0}'
    + '#shgOb::before{width:260px;height:260px;top:-90px;right:-80px;background:radial-gradient(closest-side,rgba(240,122,46,.28),transparent)}'
    + '#shgOb::after{width:300px;height:300px;bottom:-120px;left:-110px;background:radial-gradient(closest-side,rgba(31,95,214,.2),transparent)}'
    + '#shgOb *{box-sizing:border-box}'
    + '#shgOb .ob-top{position:relative;z-index:1;display:flex;align-items:center;gap:10px;width:100%;max-width:460px;margin:0 auto;padding:10px 16px 0}'
    + '#shgOb .ob-dots{display:flex;gap:6px;flex:1;align-items:center}'
    + '#shgOb .ob-dots i{display:block;height:6px;width:22px;border-radius:3px;background:#D5DEEC;transition:background-color .25s,width .25s}'
    + '#shgOb .ob-dots i.on{background:#EA580C;width:34px}'
    + '#shgOb .ob-steplbl{font-size:12.5px;color:#4A5B7E;white-space:nowrap}'
    + '#shgOb .ob-skip{min-height:44px;min-width:44px;padding:0 14px;border:0;border-radius:22px;background:rgba(19,36,74,.06);color:#13244A;font:inherit;font-size:15px;font-weight:600;cursor:pointer}'
    + '#shgOb .ob-body{position:relative;z-index:1;flex:1;width:100%;max-width:460px;margin:0 auto;padding:14px 16px 28px;display:flex;flex-direction:column}'
    + '#shgOb .ob-step{display:none;flex:1;flex-direction:column}'
    + '#shgOb .ob-step.on{display:flex;animation:obIn .32s ease-out both}'
    + '#shgOb .ob-eyebrow{font-size:13px;font-weight:700;letter-spacing:.3px;color:#C2410C;margin:6px 0 4px}'
    + '#shgOb h2{font-size:25px;line-height:1.25;margin:0 0 6px;font-weight:800;color:#13244A}'
    + '#shgOb .ob-sub{font-size:15px;line-height:1.45;color:#4A5B7E;margin:0 0 18px}'
    + '#shgOb .ob-langs{display:grid;grid-template-columns:1fr 1fr;gap:12px}'
    + '#shgOb .ob-lang{--c:#1F5FD6;position:relative;min-height:96px;padding:12px 8px;border:2px solid #D5DEEC;border:2px solid color-mix(in srgb,var(--c) 30%,#fff);border-radius:18px;background:#fff;color:#13244A;cursor:pointer;'
    + 'display:flex;flex-direction:column;align-items:center;justify-content:center;gap:4px;font:inherit;box-shadow:0 6px 16px -10px rgba(19,36,74,.35);transition:transform .15s ease}'
    + '#shgOb .ob-lang:active{transform:scale(.97)}'
    + '#shgOb .ob-lang b{font-size:24px;line-height:1.2;color:var(--c)}'
    + '#shgOb .ob-lang small{font-size:12.5px;color:#4A5B7E}'
    + '#shgOb .ob-lang[aria-pressed="true"]{background:var(--c);border-color:var(--c)}'
    + '#shgOb .ob-lang[aria-pressed="true"] b,#shgOb .ob-lang[aria-pressed="true"] small{color:#fff}'
    + '#shgOb .ob-lang[data-l="ne"]{--c:#C8102E}#shgOb .ob-lang[data-l="hi"]{--c:#C2410C}#shgOb .ob-lang[data-l="en"]{--c:#1F5FD6}#shgOb .ob-lang[data-l="gu"]{--c:#0F7A3A}'
    + '#shgOb .ob-field{margin:0 0 14px}'
    + '#shgOb .ob-field>label,#shgOb .ob-lbl{display:block;font-size:14px;font-weight:600;margin:0 0 6px;color:#13244A}'
    + '#shgOb input{width:100%;min-height:50px;padding:0 14px;border:2px solid #CBD5E6;border-radius:12px;background:#fff;color:#13244A;font:inherit;font-size:18px}'
    + '#shgOb input:focus{outline:none;border-color:#1F5FD6;box-shadow:0 0 0 3px rgba(31,95,214,.2)}'
    + '#shgOb input[aria-invalid="true"]{border-color:#B3261E}'
    + '#shgOb .ob-cc{display:flex;gap:10px;margin:0 0 14px}'
    + '#shgOb .ob-ccb{flex:1;min-height:48px;padding:0 10px;border:2px solid #CBD5E6;border-radius:12px;background:#fff;color:#13244A;font:inherit;font-size:15.5px;font-weight:600;cursor:pointer}'
    + '#shgOb .ob-ccb[aria-checked="true"]{border-color:#1F5FD6;background:#EAF1FF;color:#123F9C}'
    + '#shgOb .ob-err{min-height:20px;margin:4px 0 0;font-size:13.5px;color:#B3261E}'
    + '#shgOb .ob-actions{display:flex;gap:12px;margin-top:auto;padding-top:18px}'
    + '#shgOb .ob-go{flex:1;min-height:52px;border:0;border-radius:14px;background:linear-gradient(135deg,#EA580C,#C2410C);color:#fff;font:inherit;font-size:17px;font-weight:700;cursor:pointer;box-shadow:0 10px 20px -12px rgba(194,65,12,.9)}'
    + '#shgOb .ob-back{min-height:52px;min-width:88px;padding:0 16px;border:2px solid #CBD5E6;border-radius:14px;background:#fff;color:#13244A;font:inherit;font-size:16px;font-weight:600;cursor:pointer}'
    + '#shgOb button:focus-visible,#shgOb input:focus-visible{outline:3px solid #1F5FD6;outline-offset:2px}'
    + '#shgOb .ob-done{align-items:center;text-align:center;justify-content:center}'
    + '#shgOb .ob-tick{position:relative;width:118px;height:118px;margin:20px auto 18px}'
    + '#shgOb .ob-tick .c{position:absolute;inset:0;border-radius:50%;background:radial-gradient(circle at 35% 30%,#3DD68C,#12924F);box-shadow:0 16px 30px -14px rgba(18,146,79,.9);animation:obPop .45s cubic-bezier(.34,1.56,.64,1) both}'
    + '#shgOb .ob-tick .m{position:absolute;left:43px;top:24px;width:30px;height:56px;border-right:9px solid #fff;border-bottom:9px solid #fff;border-radius:2px;transform:rotate(45deg);transform-origin:50% 50%;animation:obMark .35s .3s ease-out both}'
    + '#shgOb .ob-tick i{position:absolute;left:50%;top:50%;width:10px;height:10px;margin:-5px;border-radius:50%;opacity:0;animation:obBurst .7s .35s ease-out both}'
    + '@keyframes obIn{from{opacity:0;transform:translateY(12px)}to{opacity:1;transform:none}}'
    + '@keyframes obPop{from{opacity:0;transform:scale(.3)}to{opacity:1;transform:scale(1)}}'
    + '@keyframes obMark{from{opacity:0;transform:rotate(45deg) scale(.2)}to{opacity:1;transform:rotate(45deg) scale(1)}}'
    + '@keyframes obBurst{0%{opacity:0;transform:translate(0,0) scale(.4)}30%{opacity:1}100%{opacity:0;transform:translate(var(--x),var(--y)) scale(1)}}'
    + '@media (prefers-reduced-motion:reduce){#shgOb,#shgOb *{animation:none!important;transition:none!important}#shgOb .ob-tick i{display:none}}'
    + 'html[data-motion="reduced"] #shgOb,html[data-motion="reduced"] #shgOb *{animation:none!important;transition:none!important}'
    + 'html[data-motion="reduced"] #shgOb .ob-tick i{display:none}'
    + '@media (max-width:359px){#shgOb h2{font-size:22px}#shgOb .ob-lang b{font-size:21px}}';

  /* ---------- validation ---------- */
  var NAME_RE = null;
  try { NAME_RE = new RegExp("^[\\p{L}\\p{M}][\\p{L}\\p{M} .'-]*$", 'u'); } catch (e) { NAME_RE = null; }
  function nameOk(v) {
    v = String(v || '').trim();
    if (v.length < 2 || v.length > 60) return false;
    if (NAME_RE) return NAME_RE.test(v);
    return !/[0-9!@#$%^&*()_+=\[\]{};:"\\|,<>\/?~`]/.test(v);
  }
  function normPhone(v) {
    var d = String(v || '').replace(/\D/g, '');
    if (d.length === 13 && d.indexOf('977') === 0) d = d.slice(3);
    else if (d.length === 12 && d.indexOf('91') === 0) d = d.slice(2);
    else if (d.length === 11 && d.charAt(0) === '0') d = d.slice(1);
    return d;
  }
  function phoneOk(d, cc) { return cc === '977' ? /^9[78]\d{8}$/.test(d) : /^[6-9]\d{9}$/.test(d); }

  /* ---------- the sheet ---------- */
  var root = null, step = 1, cc = '91', saved = false, lastFocus = null;
  var LANGS = [['ne', 'नेपाली', 'Nepali'], ['hi', 'हिन्दी', 'Hindi'], ['en', 'English', 'English'], ['gu', 'ગુજરાતી', 'Gujarati']];

  function el(tag, cls, text) { var e = document.createElement(tag); if (cls) e.className = cls; if (text != null) e.textContent = text; return e; }
  function q(sel) { return root ? root.querySelector(sel) : null; }

  function build() {
    if (!document.getElementById('shgObCss')) {
      var st = document.createElement('style'); st.id = 'shgObCss'; st.textContent = CSS; document.head.appendChild(st);
    }
    root = el('div');
    root.id = 'shgOb';
    root.setAttribute('role', 'dialog');
    root.setAttribute('aria-modal', 'true');
    root.setAttribute('aria-labelledby', 'obH1');

    var top = el('div', 'ob-top');
    var dots = el('div', 'ob-dots'); dots.setAttribute('aria-hidden', 'true');
    for (var i = 0; i < 3; i++) dots.appendChild(el('i'));
    var lbl = el('span', 'ob-steplbl'); lbl.setAttribute('aria-live', 'polite');
    var skip = el('button', 'ob-skip'); skip.type = 'button'; skip.setAttribute('data-ob-act', 'skip');
    top.appendChild(dots); top.appendChild(lbl); top.appendChild(skip);

    var body = el('div', 'ob-body');

    /* step 1 - language */
    var s1 = el('section', 'ob-step'); s1.setAttribute('data-step', '1');
    s1.appendChild(el('p', 'ob-eyebrow'));
    var h1 = el('h2'); h1.id = 'obH1'; s1.appendChild(h1);
    s1.appendChild(el('p', 'ob-sub'));
    var grid = el('div', 'ob-langs'); grid.setAttribute('role', 'group');
    LANGS.forEach(function (L) {
      var b = el('button', 'ob-lang'); b.type = 'button'; b.setAttribute('data-l', L[0]); b.setAttribute('lang', L[0]);
      b.setAttribute('aria-label', L[1] + ' (' + L[2] + ')');
      b.appendChild(el('b', null, L[1])); b.appendChild(el('small', null, L[2]));
      grid.appendChild(b);
    });
    s1.appendChild(grid);
    var a1 = el('div', 'ob-actions'); var n1 = el('button', 'ob-go'); n1.type = 'button'; n1.setAttribute('data-ob-act', 'next1'); a1.appendChild(n1); s1.appendChild(a1);

    /* step 2 - name + mobile */
    var s2 = el('section', 'ob-step'); s2.setAttribute('data-step', '2');
    var h2 = el('h2'); h2.id = 'obH2'; s2.appendChild(h2);
    s2.appendChild(el('p', 'ob-sub'));
    var f1 = el('div', 'ob-field');
    var l1 = el('label'); l1.setAttribute('for', 'obName'); f1.appendChild(l1);
    var inName = el('input'); inName.id = 'obName'; inName.type = 'text'; inName.autocomplete = 'name'; inName.maxLength = 60;
    inName.setAttribute('autocapitalize', 'words'); inName.setAttribute('aria-describedby', 'obErrName'); inName.required = true;
    f1.appendChild(inName);
    var e1 = el('p', 'ob-err'); e1.id = 'obErrName'; e1.setAttribute('aria-live', 'polite'); f1.appendChild(e1);
    s2.appendChild(f1);
    var ccl = el('span', 'ob-lbl'); ccl.id = 'obCcLbl'; s2.appendChild(ccl);
    var ccw = el('div', 'ob-cc'); ccw.setAttribute('role', 'radiogroup'); ccw.setAttribute('aria-labelledby', 'obCcLbl');
    [['91', '🇮🇳 +91 India'], ['977', '🇳🇵 +977 Nepal']].forEach(function (c) {
      var b = el('button', 'ob-ccb', c[1]); b.type = 'button'; b.setAttribute('role', 'radio'); b.setAttribute('data-cc', c[0]);
      ccw.appendChild(b);
    });
    s2.appendChild(ccw);
    var f2 = el('div', 'ob-field');
    var l2 = el('label'); l2.setAttribute('for', 'obPhone'); f2.appendChild(l2);
    var inPh = el('input'); inPh.id = 'obPhone'; inPh.type = 'tel'; inPh.autocomplete = 'tel-national'; inPh.inputMode = 'numeric';
    inPh.maxLength = 14; inPh.setAttribute('aria-describedby', 'obErrPhone'); inPh.required = true; inPh.setAttribute('dir', 'ltr');
    f2.appendChild(inPh);
    var e2 = el('p', 'ob-err'); e2.id = 'obErrPhone'; e2.setAttribute('aria-live', 'polite'); f2.appendChild(e2);
    s2.appendChild(f2);
    var a2 = el('div', 'ob-actions');
    var bk = el('button', 'ob-back'); bk.type = 'button'; bk.setAttribute('data-ob-act', 'back');
    var n2 = el('button', 'ob-go'); n2.type = 'button'; n2.setAttribute('data-ob-act', 'save');
    a2.appendChild(bk); a2.appendChild(n2); s2.appendChild(a2);

    /* step 3 - ready */
    var s3 = el('section', 'ob-step ob-done'); s3.setAttribute('data-step', '3');
    var tick = el('div', 'ob-tick'); tick.setAttribute('aria-hidden', 'true');
    tick.appendChild(el('span', 'c'));
    var cols = ['#F07A2E', '#1F5FD6', '#C8102E', '#0F7A3A', '#F5B700', '#7C3AED', '#EA580C', '#0EA5E9'];
    for (var k = 0; k < 8; k++) {
      var dot = el('i'), ang = k * Math.PI / 4;
      dot.style.background = cols[k];
      dot.style.setProperty('--x', Math.round(Math.cos(ang) * 84) + 'px');
      dot.style.setProperty('--y', Math.round(Math.sin(ang) * 84) + 'px');
      tick.appendChild(dot);
    }
    tick.appendChild(el('span', 'm'));
    s3.appendChild(tick);
    var h3 = el('h2'); h3.id = 'obH3'; s3.appendChild(h3);
    s3.appendChild(el('p', 'ob-sub'));
    var a3 = el('div', 'ob-actions'); a3.style.width = '100%';
    var cl = el('button', 'ob-go'); cl.type = 'button'; cl.setAttribute('data-ob-act', 'close');
    a3.appendChild(cl); s3.appendChild(a3);

    body.appendChild(s1); body.appendChild(s2); body.appendChild(s3);
    root.appendChild(top); root.appendChild(body);

    /* prefill from what this phone already knows */
    var u = (typeof USER !== 'undefined' && USER) ? USER : null;
    if (u && u.country === 'NP') cc = '977';
    if (u && u.name) inName.value = String(u.name).slice(0, 60);
    if (u && u.phone) inPh.value = normPhone(u.phone);

    root.addEventListener('click', onClick);
    root.addEventListener('keydown', onKey);
    inPh.addEventListener('input', function () {
      var d = inPh.value.replace(/[^\d+]/g, ''); if (d !== inPh.value) inPh.value = d;
      if (inPh.getAttribute('aria-invalid') === 'true') { inPh.removeAttribute('aria-invalid'); e2.textContent = ''; }
    });
    inName.addEventListener('input', function () {
      if (inName.getAttribute('aria-invalid') === 'true') { inName.removeAttribute('aria-invalid'); e1.textContent = ''; }
    });
    root.addEventListener('submit', function (e) { e.preventDefault(); });
  }

  /* speed2 (1 Dec 2026): the words of a language this phone did not hold yet arrive a moment
     after the tap (04-i18n.js setLang fetches them) - draw the sheet again when they are here */
  try { window.addEventListener('shg:lang-ready', function () { try { paint(); } catch (e) {} }); } catch (e) {}

  /* every word on the sheet, in the language the page is in now */
  function paint() {
    if (!root) return;
    var L = curLang();
    root.setAttribute('aria-label', tr('obAria') || 'Welcome');
    q('.ob-steplbl').textContent = (tr('obStep') || 'Step {n} of 3').split('{n}').join(String(step));
    q('.ob-skip').textContent = tr('obSkip') || 'Skip';
    var s1 = q('[data-step="1"]'), s2 = q('[data-step="2"]'), s3 = q('[data-step="3"]');
    s1.querySelector('.ob-eyebrow').textContent = tr('obWelcome');
    s1.querySelector('h2').textContent = tr('obTitle1');
    s1.querySelector('.ob-sub').textContent = tr('obSub1');
    s1.querySelector('.ob-langs').setAttribute('aria-label', tr('obTitle1'));
    s1.querySelector('[data-ob-act="next1"]').textContent = tr('obNext') + ' →';
    Array.prototype.forEach.call(root.querySelectorAll('.ob-lang'), function (b) {
      var me = b.getAttribute('data-l');
      b.setAttribute('aria-pressed', (picking ? me === picking : me === L) ? 'true' : 'false');
      if (picking && me === picking) b.setAttribute('aria-busy', 'true'); else b.removeAttribute('aria-busy');
    });
    s2.querySelector('h2').textContent = tr('obTitle2');
    s2.querySelector('.ob-sub').textContent = tr('obSub2');
    s2.querySelector('label[for="obName"]').textContent = tr('obName');
    s2.querySelector('label[for="obPhone"]').textContent = tr('obMobile');
    s2.querySelector('#obCcLbl').textContent = tr('obCountry');
    s2.querySelector('#obPhone').placeholder = cc === '977' ? '98XXXXXXXX' : '9XXXXXXXXX';
    Array.prototype.forEach.call(root.querySelectorAll('.ob-ccb'), function (b) {
      var on = b.getAttribute('data-cc') === cc;
      b.setAttribute('aria-checked', on ? 'true' : 'false'); b.tabIndex = on ? 0 : -1;
    });
    s2.querySelector('[data-ob-act="back"]').textContent = '← ' + tr('obBack');
    s2.querySelector('[data-ob-act="save"]').textContent = tr('obNext') + ' →';
    s3.querySelector('h2').textContent = tr('obDoneT') || 'Ready!';
    s3.querySelector('.ob-sub').textContent = saved ? tr('obDoneS') : tr('obDoneSkip');
    s3.querySelector('[data-ob-act="close"]').textContent = tr('obClose') || 'Close';
    var dots = root.querySelectorAll('.ob-dots i');
    for (var i = 0; i < dots.length; i++) dots[i].className = i < step ? 'on' : '';
    root.setAttribute('aria-labelledby', 'obH' + step);
  }

  function show(n) {
    step = n;
    Array.prototype.forEach.call(root.querySelectorAll('.ob-step'), function (s) { s.classList.toggle('on', s.getAttribute('data-step') === String(n)); });
    paint();
    var f = n === 1 ? root.querySelector('.ob-lang[aria-pressed="true"]') || root.querySelector('.ob-lang')
          : n === 2 ? q('#obName')
          : q('[data-ob-act="close"]');
    if (f) { try { f.focus({ preventScroll: true }); } catch (e) { f.focus(); } }
    try { root.scrollTop = 0; } catch (e) {}
  }

  var picking = '';
  function pickLang(l) {
    /* speed2 (1 Dec 2026): the words of l may still be on their way (04-i18n.js SHG_I18N_STUB).
       setLang() is called for EVERY pick, so the last pick is the one it waits for (a pick of the
       page's own language after a slow one must win); while they load the tapped button is marked
       and the sheet stays on this step - it never moves on in the old language. */
    var late = false;
    try { late = !!(window.SHG_I18N_STUB && window.SHG_I18N_STUB[l]) && typeof shgLangLoad === 'function'; } catch (e) {}
    if (typeof setLang === 'function' && (l !== curLang() || late || picking)) { try { setLang(l); } catch (e) {} }
    else lsSet('shg:lang', l);   /* the page language was a guess; make it a choice */
    if (!late) {
      picking = '';
      paint();
      setTimeout(function () { if (root && step === 1) show(2); }, 260);
      return;
    }
    picking = l;
    paint();
    shgLangLoad(l).then(function () {
      if (picking !== l) return;
      picking = '';
      setTimeout(function () { paint(); if (root && step === 1) show(2); }, 60);   /* after setLang's own switch */
    }, function () {
      if (picking !== l) return;
      picking = '';
      paint();
      /* the toast is under this sheet: say it here, in both scripts */
      try { if (root) root.querySelector('[data-step="1"] .ob-sub').textContent = '📶 इन्टरनेट चाहिन्छ — फेरि थिच्नुहोस् · Needs internet — tap again'; } catch (e) {}
    });
  }

  function save() {
    var inName = q('#obName'), inPh = q('#obPhone'), e1 = q('#obErrName'), e2 = q('#obErrPhone');
    var name = inName.value.replace(/\s+/g, ' ').trim(), ph = normPhone(inPh.value), ok = true;
    if (!nameOk(name)) { ok = false; inName.setAttribute('aria-invalid', 'true'); e1.textContent = tr('obErrName'); }
    if (!phoneOk(ph, cc)) { ok = false; inPh.setAttribute('aria-invalid', 'true'); e2.textContent = tr(cc === '977' ? 'obErrNp' : 'obErrIn'); }
    if (!ok) { (inName.getAttribute('aria-invalid') === 'true' ? inName : inPh).focus(); return; }
    inPh.value = ph;
    /* PaxMemory's record (07-checkout.js) - never over a real booking's record */
    if (!paxRec()) {
      lsSet(PAX_KEY, JSON.stringify({
        people: [{ name: name, age: '', gender: '' }],
        phone: ph, email: '', idType: '', idNum: '',
        country: cc === '977' ? 'NP' : 'IN', src: 'onboard', at: Date.now()
      }));
    }
    saved = true;
    try { window.dispatchEvent(new CustomEvent('shg:onboarded', { detail: { country: cc === '977' ? 'NP' : 'IN' } })); } catch (e) {}
    show(3);
  }

  function finish() {
    lsSet(DONE_KEY, 'done');
    if (!root) return;
    var r = root; root = null;
    document.removeEventListener('focusin', keepFocus, true);
    r.classList.remove('in');
    setTimeout(function () { if (r.parentNode) r.parentNode.removeChild(r); document.documentElement.classList.remove('shg-ob-open'); }, 260);
    if (lastFocus && document.contains(lastFocus)) { try { lastFocus.focus({ preventScroll: true }); } catch (e) {} }
  }

  function onClick(e) {
    var lb = e.target.closest('.ob-lang');
    if (lb) { pickLang(lb.getAttribute('data-l')); return; }
    var cb = e.target.closest('.ob-ccb');
    if (cb) { cc = cb.getAttribute('data-cc'); paint(); var ip = q('#obPhone'); if (ip.getAttribute('aria-invalid') === 'true') { ip.removeAttribute('aria-invalid'); q('#obErrPhone').textContent = ''; } return; }
    var a = e.target.closest('[data-ob-act]'); if (!a) return;
    var act = a.getAttribute('data-ob-act');
    if (act === 'skip' || act === 'close') finish();
    else if (act === 'next1') { lsSet('shg:lang', curLang()); show(2); }
    else if (act === 'back') show(1);
    else if (act === 'save') save();
  }

  function focusables() {
    var stepEl = q('.ob-step.on');
    var list = [q('.ob-skip')];
    if (stepEl) list = list.concat(Array.prototype.slice.call(stepEl.querySelectorAll('button:not([disabled]),input:not([disabled])')));
    return list.filter(function (x) { return x && x.tabIndex !== -1 && x.offsetParent !== null; });
  }
  function onKey(e) {
    if (e.key === 'Escape' || e.key === 'Esc') { e.preventDefault(); finish(); return; }
    if (e.key === 'Enter' && step === 2 && e.target && e.target.tagName === 'INPUT') {
      e.preventDefault();
      if (e.target.id === 'obName') q('#obPhone').focus(); else save();
      return;
    }
    if ((e.key === 'ArrowLeft' || e.key === 'ArrowRight') && e.target.classList && e.target.classList.contains('ob-ccb')) {
      e.preventDefault(); cc = cc === '91' ? '977' : '91'; paint(); var on = q('.ob-ccb[aria-checked="true"]'); if (on) on.focus(); return;
    }
    if (e.key !== 'Tab') return;
    var f = focusables(); if (!f.length) return;
    var first = f[0], last = f[f.length - 1];
    if (e.shiftKey && document.activeElement === first) { e.preventDefault(); last.focus(); }
    else if (!e.shiftKey && document.activeElement === last) { e.preventDefault(); first.focus(); }
  }
  function keepFocus(e) { if (root && !root.contains(e.target)) { var f = focusables(); if (f.length) f[0].focus(); } }

  function open(force) {
    if (root) return;
    if (!force && (!onHome() || !eligible() || inUse())) return;
    stopUse();
    lastFocus = document.activeElement;
    build();
    document.body.appendChild(root);
    document.documentElement.classList.add('shg-ob-open');
    document.addEventListener('focusin', keepFocus, true);
    show(1);
    /* speed2 (1 Dec 2026): the phone was sent English and one language (04-i18n.js, SHG_I18N_STUB).
       The sheet asks which language - fetch the others now, while the question is being read,
       so the tap answers at once (a tap that is faster still works: setLang waits for the words). */
    try {
      if (window.SHG_I18N_STUB && typeof shgLangLoad === 'function') {
        Object.keys(window.SHG_I18N_STUB).forEach(function (l) { shgLangLoad(l).catch(function () {}); });
      }
    } catch (e) {}
    requestAnimationFrame(function () { if (root) root.classList.add('in'); });
  }

  /* re-paint if the language changes from somewhere else while the sheet is open */
  try { new MutationObserver(function () { paint(); }).observe(document.documentElement, { attributes: true, attributeFilter: ['lang'] }); } catch (e) {}

  /* for the office / testing: window.shgOnboardOpen() shows it again on this phone */
  window.shgOnboardOpen = function () { open(true); };

  if (eligible() && onHome()) afterBoot(function () { open(false); });
})();
