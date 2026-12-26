
/* ================================================================
   [JS] 10b. SIGN-IN (phone + OTP, mocked locally) & MY BOOKINGS
   🔁 SMS UPGRADE PATH: replace the two marked lines in sendOtp()
   with a fetch() to your SMS gateway — the rest stays the same.
================================================================ */
let USER = (function () {
  try { return JSON.parse(localStorage.getItem('shg:user') || 'null'); } catch (e) { return null; }
})();
/* getUser() used to live in 12-admin-panel.js, which left the customer
   bundle in the §2 purge (shg-v56) — every sign-in click since then threw
   "getUser is not defined". Defined here, guarded, so nothing else can
   take it away again. */
if (typeof getUser !== 'function') { window.getUser = function () { return USER; }; }
/* Adopt the language stored against the account, if the traveller has not
   already chosen one on THIS device. Local choice wins — someone who just
   tapped "EN" on a borrowed phone should not be overridden by a preference
   they set months ago. */
function adoptAccountLang(su) {
  try {
    const stored = (su && su.lang) || '';
    if (!stored) return;
    let local = null;
    try { local = localStorage.getItem('shg:lang'); } catch (e) {}
    if (!local && typeof setLang === 'function' && stored !== (typeof LANG !== 'undefined' ? LANG : '')) {
      setLang(stored);
    }
  } catch (e) {}
}

function setUser(u) {
  USER = u;
  try { if (u) localStorage.setItem('shg:user', JSON.stringify(u)); else localStorage.removeItem('shg:user'); } catch (e) {}
  /* Signing out drops any ticket kept for offline use. These are cached on
     phones but also on the shared counter machine, and the next passenger
     at that desk must not be able to open the previous one's ticket. */
  if (!u) { try { swMsg({ type: 'shg-clear-tickets' }); } catch (e) {} }
  updateNavUser();
}
function updateNavUser() {
  /* A signed-in traveller sees their own first name on the button (that is
     what "sign in with name + mobile" promises); the masked number is the
     fallback for an account that has no name on file yet. */
  const first = USER && USER.name ? String(USER.name).trim().split(/\s+/)[0] : '';
  /* 7 Oct 2026: the profile photo (when saved) instead of the 👤. */
  const ava = USER && USER.photoUrl ? '<img class="nav-ava" src="' + esc(USER.photoUrl) + '" alt="" width="22" height="22"> ' : '👤 ';
  const label = USER
    ? (ava + (first ? esc(first.length > 14 ? first.slice(0, 13) + '…' : first) : (USER.phone.slice(0, 2) + '•••' + USER.phone.slice(7))))
    : '👤 Sign in';
  const b1 = $('#navUserBtn'); if (b1) b1.innerHTML = label;
  const b2 = $('#mmUserBtn'); if (b2) b2.innerHTML = label;
}
document.addEventListener('click', (e) => {
  if (!e.target.closest('#navUserBtn') && !e.target.closest('#mmUserBtn')) return;
  e.preventDefault();
  document.body.classList.remove('menu-open');
  /* Already signed in as a customer? That button is their account, so go
     straight to their bookings. Otherwise this is a Login click — open the
     OTP modal directly. Staff sign in at /admin/ via a bookmark; the old
     3-portal picker is gone (master-prompt §2, 2026-08-29). */
  if (USER) { location.hash = '#/my'; return; }
  if (typeof openLoginModal === 'function') openLoginModal();
});
/* mmRoleBtn handler removed 2026-08-29 — the "Switch portal" menu entry
   is gone; staff bookmark /admin/. */

/* ---------------------------------------------------------------------
   CUSTOMER LOGIN = PHOTO + NAME + ADDRESS + MOBILE, code on WhatsApp
   (owner, 7 Oct 2026: "name, address, number liyera OTP WhatsApp throw
   AiSensy le gardela. Photo bhaye jhan ramro. Tyo data ticket ma use hune").

   Step 1 collects the details, api/otp.php `request` sends the code through
   AiSensy, step 2 checks it (`verify` saves the address, then the photo
   goes to api/profile.php). When WhatsApp refuses at once (empty wallet,
   not a WhatsApp number) or the code does not come, "continue without
   code" signs in the old name + mobile way (`quick`) — the traveller can
   book either way, but the saved address / photo stay locked until the
   number is proven.
   ------------------------------------------------------------------- */
/* Gender / current location / ID document / email — the extra profile
   boxes (owner, 7 Oct 2026: "mahila, afno current location, document
   number save garna milos, optional email ID"). One block for the sign-in
   sheet and the profile editor; `px` keeps their ids apart. */
const LG_ID_TYPES = ['Passport', 'Voter ID', 'Aadhaar Card', 'Nepali Citizenship Card', 'Driving Licence'];
function lgExtraFieldsHTML(u, px, open) {
  u = u || {};
  const g = u.gender || '';
  const gBtn = (v, label) => '<button type="button" class="lg-g' + (g === v ? ' on' : '') + '" data-g="' + v + '" aria-pressed="' + (g === v) + '">' + label + '</button>';
  return `
    <div class="field"><label id="${px}GenderLbl">${t('lgGender')} <small>(${t('lgOpt')})</small></label>
      <div class="lg-gender" id="${px}Gender" role="group" aria-labelledby="${px}GenderLbl" data-val="${esc(g)}">${gBtn('Male', '👨 ' + t('gM'))}${gBtn('Female', '👩 ' + t('gF'))}${gBtn('Other', t('gO'))}</div></div>
    <div class="field"><label for="${px}Loc">${t('lgLoc')} <small>(${t('lgOpt')})</small></label>
      <div class="lg-loc"><input id="${px}Loc" maxlength="255" placeholder="${esc(t('lgLocPh'))}" value="${esc(u.location || '')}">
        <button type="button" class="btn btn-ghost btn-sm" id="${px}LocBtn">📍 ${t('lgLocBtn')}</button></div></div>
    <details class="lg-more"${open ? ' open' : ''}>
      <summary>🪪 ${t('lgMoreId')}</summary>
      <div class="form-2col">
        <div class="field"><label for="${px}IdType">${t('lgIdType')}</label><select id="${px}IdType">${LG_ID_TYPES.map(v => '<option' + (u.idType === v ? ' selected' : '') + '>' + v + '</option>').join('')}</select></div>
        <div class="field"><label for="${px}IdNum">${t('lgIdNum')}</label><input id="${px}IdNum" maxlength="60" autocapitalize="characters" placeholder="${esc(t('lgIdNumPh'))}" value="${esc(u.idNumber || '')}"></div>
      </div>
      <div class="field"><label for="${px}Email">${t('lgEmail')} <small>(${t('lgOpt')})</small></label><input id="${px}Email" type="email" inputmode="email" autocomplete="email" maxlength="191" placeholder="you@example.com" value="${esc(u.email || '')}"><div class="err">${t('lgEmailBad')}</div></div>
    </details>`;
}
function lgBindExtras(px) {
  const box = $('#' + px + 'Gender');
  if (box) box.querySelectorAll('[data-g]').forEach(b => b.onclick = () => {
    const v = box.dataset.val === b.dataset.g ? '' : b.dataset.g;   // tap again = unselect
    box.dataset.val = v;
    box.querySelectorAll('[data-g]').forEach(x => { const on = x.dataset.g === v; x.classList.toggle('on', on); x.setAttribute('aria-pressed', String(on)); });
  });
  const lb = $('#' + px + 'LocBtn'), li = $('#' + px + 'Loc');
  if (lb && li) lb.onclick = () => {
    if (!navigator.geolocation) { toast(t('lgLocFail')); return; }
    const label = lb.innerHTML; lb.disabled = true; lb.textContent = t('lgLocBusy');
    navigator.geolocation.getCurrentPosition(async (pos) => {
      const la = pos.coords.latitude.toFixed(5), lo = pos.coords.longitude.toFixed(5);
      let name = '';
      try {
        const r = await fetch('/api/nav-search.php?city=' + la + ',' + lo, { credentials: 'same-origin' });
        const j = await r.json(); name = (j && j.name) || '';
      } catch (e) {}
      li.value = name ? name + ' (' + la + ', ' + lo + ')' : la + ', ' + lo;
      lb.disabled = false; lb.innerHTML = label;
    }, () => { lb.disabled = false; lb.innerHTML = label; toast(t('lgLocFail')); }, { enableHighAccuracy: true, timeout: 15000, maximumAge: 60000 });
  };
}
/* Read the block; null when the email is mistyped (the box is marked). */
function lgReadExtras(px) {
  const v = id => { const el = $('#' + px + id); return el ? el.value.trim() : ''; };
  const em = v('Email');
  const emEl = $('#' + px + 'Email');
  const emOk = !em || /^[^\s@]+@[^\s@]+\.[^\s@]{2,}$/.test(em);
  if (emEl) emEl.closest('.field').classList.toggle('invalid', !emOk);
  if (!emOk) { const d = emEl.closest('details'); if (d) d.open = true; emEl.focus(); return null; }
  const num = v('IdNum');
  return { gender: (($('#' + px + 'Gender') || {}).dataset || {}).val || '', location: v('Loc'),
           idType: num ? v('IdType') : '', idNumber: num, email: em };
}

/* The account's own details onto the open checkout — only into empty boxes
   unless `force` (the "For me" tap). */
function shgFillMine(force) {
  if (!USER || (typeof isCounterSale === 'function' && isCounterSale())) return;
  const set = (el, val, ev) => { if (el && val && (force || !String(el.value || '').trim())) { el.value = val; el.dispatchEvent(new Event(ev || 'input', { bubbles: true })); } };
  const lead = $('#paxRows .grp-lead') || $('#paxRows .pax-row');
  if (lead) set($('.pxGender', lead), USER.gender, 'change');
  set($('#cEmail'), USER.email);
  if (USER.idNumber) {
    const it = $('#idType');
    if (it && (force || !(($('#idNum') || {}).value || '').trim()) && USER.idType) it.value = USER.idType;
    set($('#idNum'), USER.idNumber);
  }
}

let _lgPhoto = null;   // the File picked in step 1, uploaded after the code is right

function lgAvatarHTML(u, size) {
  const px = size || 40;
  const nm = (u && u.name) ? String(u.name).trim() : '';
  const ini = nm ? nm.split(/\s+/).slice(0, 2).map(w => w.charAt(0)).join('').toUpperCase() : '👤';
  return u && u.photoUrl
    ? '<img class="lg-ava" src="' + esc(u.photoUrl) + '" alt="" width="' + px + '" height="' + px + '" style="width:' + px + 'px;height:' + px + 'px">'
    : '<span class="lg-ava lg-ava-i" style="width:' + px + 'px;height:' + px + 'px;font-size:' + Math.round(px * 0.38) + 'px">' + esc(ini) + '</span>';
}

/* ---------------------------------------------------------------------
   otp2 (1 Dec 2026): the customer sign-in sheet, "number first -> code ->
   done" (Zepto / Blinkit style). Step 1 = the +91/+977 picker and ONE big
   mobile box; the name is asked only after the code, and only when the
   account has none (verify -> needsName). The office switches come from
   SHG_BOOT.login: otpOn (WhatsApp code is the main door), fbOn (Facebook),
   skipOn ("continue without code"). Styles: views.css "otp2 sign-in".
   ------------------------------------------------------------------- */
function lgBootLogin() {
  const L = (window.SHG_BOOT && window.SHG_BOOT.login) || null;
  return { otpOn: !!(L && L.otpOn), fbOn: !!(L && L.fbOn), skipOn: !(L && L.skipOn === false),
    botOn: !!(L && L.botOn && /^\d{11,15}$/.test(String(L.waTo || ''))), waTo: String((L && L.waTo) || '') };
}
/* One flow at a time: every step bumps _lgGen, so an older WhatsApp poll, resend
   countdown or WebOTP wait sees it is stale and ends (reopening the sheet or
   "start again" can never leave two poll loops running). */
let _lgGen = 0, _lgWaT = 0, _lgResendT = 0, _lgAbort = null, _lgVis = null;
let _lgCtx = { name: '', fbName: '', prefill: '' };
function lgStopAll() {
  _lgGen++;
  if (_lgWaT) { clearTimeout(_lgWaT); _lgWaT = 0; }
  if (_lgResendT) { clearInterval(_lgResendT); _lgResendT = 0; }
  if (_lgAbort) { try { _lgAbort.abort(); } catch (e) {} _lgAbort = null; }
  if (_lgVis) { document.removeEventListener('visibilitychange', _lgVis); _lgVis = null; }
}
function lgSheetOpen() { const m = document.getElementById('shgModal'); return !!(m && m.classList.contains('open')); }
/* Devanagari digits (०-९) typed on a Nepali keyboard count as digits too. */
function lgAsciiDigits(v) { return String(v == null ? '' : v).replace(/[०-९]/g, (d) => String(d.charCodeAt(0) - 0x0966)); }
/* Autofill / paste gives "+91 98765 43210", "977 98…", "0098…", "098…": the last
   10 digits are the mobile, a 91 / 977 in front picks the country. */
function lgNormPhone(raw) {
  let d = lgAsciiDigits(raw).replace(/\D/g, '');
  if (d.length <= 10) return { p: d, cc: '' };
  if (d.indexOf('00') === 0) d = d.slice(2);
  if (d.length <= 10) return { p: d, cc: '' };
  const pre = d.slice(0, d.length - 10);
  const cc = /^977/.test(pre) || /^977/.test(d) && d.length >= 13 ? '977' : (/^91/.test(pre) ? '91' : '');
  return { p: d.slice(-10), cc: cc };
}
function lgApplyPhone(inp, ccEl) {
  if (!inp) return;
  const n = lgNormPhone(inp.value);
  const raw = lgAsciiDigits(inp.value).replace(/\D/g, '');
  if (raw.length > 10 || /[^\d]/.test(inp.value)) inp.value = n.p;
  if (n.cc && ccEl) ccEl.value = n.cc;
}

function openLoginModal(opts) {
  opts = opts || {};
  lgStopAll();
  const savedU = opts.u ? Object.assign({}, getUser() || {}, opts.u) : getUser();
  /* The name sent with the code: only one the traveller gave for THIS sign-in
     (the booking nudge) or the signed-in account's own - never the Facebook
     name (the server applies that itself to an empty account). A remembered
     checkout name only pre-fills the visible name boxes later. */
  let prefill = (savedU && savedU.name) || '';
  if (!prefill) { try { prefill = (JSON.parse(localStorage.getItem('shg_cust_contact') || 'null') || {}).name || ''; } catch (e) {} }
  _lgCtx = { name: (savedU && savedU.name) || '', fbName: String(opts.fbName || '').trim().slice(0, 80), prefill: prefill };
  if (_lgCtx.fbName && !_lgCtx.prefill) _lgCtx.prefill = _lgCtx.fbName;
  const savedPhone = digits((savedU && savedU.phone) || '');
  _lgPhoto = null;
  const L = lgBootLogin();
  /* otpOn: the WhatsApp CODE is the big button, WhatsApp "hi" the small one.
     Off: today's order - WhatsApp "hi" (needs no credit) first, the code second. */
  const codeBtn = (cls) => `<button type="button" class="${cls}" id="otpSendBtn">${cls.indexOf('lg2-primary') >= 0 ? '💬 ' + esc(t('lg2GetCode')) : '📩 ' + esc(t('lgSendOtp'))}</button>`;
  const hiBtn = (cls) => `<button type="button" class="${cls}" id="lgWaDoor">${cls.indexOf('lg2-primary') >= 0 ? '💬 ' + esc(t('lgWaDoor')) : '👋 ' + esc(t('lg2WaHi'))}</button>`;
  const primCls = 'btn btn-orange lg2-primary lg2-green';
  const back = (location.pathname || '/') + (location.search || '');
  const fbHref = '/api/fb-login.php?start=1&back=' + encodeURIComponent(back);
  const hello = _lgCtx.fbName ? tf('lg2Hello', { n: esc(_lgCtx.fbName) }) : esc(t('lgTitle'));
  /* 23 Oct 2026 (owner: "customer login ekchoti, direct, dherai option le confuse nagarau") still holds:
     one box, one big button; the other doors are one small row. */
  openModal(`
    <div class="lg2" data-lg2-step="phone">
    <h3 class="m-title lg2-title">${_lgCtx.fbName ? '👋' : '👤'} ${hello}</h3>
    <p class="m-sub lg2-sub">${esc(_lgCtx.fbName ? t('lg2FbSub') : (L.otpOn ? t('lg2Sub') : t('lgP')))}</p>
    <div class="field lg2-phone-f"><label for="otpPhone">${esc(t('lg2PhoneLbl'))}</label>
      <div class="lg2-phone">
        <select id="otpCC" class="lg2-cc" aria-label="Country code">
          <option value="91">🇮🇳 +91</option>
          <option value="977">🇳🇵 +977</option>
        </select>
        <input id="otpPhone" class="lg2-num" type="tel" inputmode="tel" autocomplete="tel" enterkeyhint="go" placeholder="98XXXXXXXX" value="${esc(savedPhone)}">
      </div>
      <div class="err">${t('errPhone')}</div></div>
    <div class="m-actions lg2-go">${L.otpOn ? codeBtn(primCls) : hiBtn(primCls)}</div>
    <div class="lg2-alts" id="lgDoors" role="group" aria-label="Other ways to sign in">
      <small class="lg-doors-or lg2-or">${t('lgPkOr')}</small>
      ${L.otpOn ? hiBtn('lg2-alt') : codeBtn('lg2-alt')}
      ${L.botOn ? '<button type="button" class="lg2-alt" id="lgBotDoor">🤖 ' + esc(t('lg2Bot')) + '</button>' : ''}
      <button type="button" class="lg2-alt" id="lgEmDoor">📧 ${esc(t('lgEmDoor'))}</button>
      <button type="button" class="lg2-alt" id="lgPkDoor" hidden>👆 ${esc(t('lgPkDoor'))}</button>
      ${L.fbOn ? '<a class="lg2-alt lg2-fb" id="lgFbDoor" href="' + esc(fbHref) + '" rel="nofollow"><b aria-hidden="true">f</b> ' + esc(t('lg2Fb')) + '</a>' : ''}
    </div>
    <div class="lg-links lg-guest-row"><button type="button" class="lg-link" id="lgGuest">${t('lgGuest')}</button></div>
    <p class="lg-note">🔒 ${t('lgNote')}</p>
    </div>`);
  /* A visible way on without an account (D4-15): booking never needs one. */
  const gl = $('#lgGuest'); if (gl) gl.onclick = () => closeModal();
  const savedCC = (savedU && savedU.country) || '';
  const ccEl = $('#otpCC'), ph = $('#otpPhone');
  if (savedCC === 'NP' || savedCC === 'IN') { if (ccEl) ccEl.value = savedCC === 'NP' ? '977' : '91'; }
  else if (/^9[6-9]/.test(savedPhone) && !/^9[0-5]/.test(savedPhone) && L.otpOn === false && false) { /* never guess */ }
  ph.focus();
  /* paste / autofill arrive as one jump of several characters: tidy at once.
     Plain typing is tidied on blur and on submit, so "977…" typed by hand is
     not cut before it is complete. */
  let lastLen = ph.value.length;
  ph.addEventListener('input', (e) => {
    const jump = ph.value.length - lastLen > 1 || (e && e.inputType && e.inputType !== 'insertText' && e.inputType.indexOf('delete') !== 0);
    if (jump) lgApplyPhone(ph, ccEl);
    lastLen = ph.value.length;
    const f = ph.closest('.field'); if (f) f.classList.remove('invalid');
  });
  ph.addEventListener('blur', () => { lgApplyPhone(ph, ccEl); lastLen = ph.value.length; });
  if (savedPhone) lgApplyPhone(ph, ccEl);
  $('#otpSendBtn').onclick = sendOtp;
  /* 23 Oct 2026: WhatsApp "hi" (no credit needed), e-mail code, the phone's own lock */
  const wd = $('#lgWaDoor'); if (wd) wd.onclick = () => lgDoor('wa');
  const ed = $('#lgEmDoor'); if (ed) ed.onclick = () => lgDoor('email');
  const bd = $('#lgBotDoor'); if (bd) bd.onclick = lgBotCode;
  lgPkShow();
  const primary = L.otpOn ? sendOtp : () => lgDoor('wa');
  ph.addEventListener('keydown', (e) => { if (e.key === 'Enter') { e.preventDefault(); primary(); } });
}

/* After a sign-in: keep the account object in one shape everywhere. */
function lgSetUserFrom(su, p, extra) {
  su = su || {};
  const keep = (USER && USER.phone === (su.phone || p)) ? USER : {};
  setUser(Object.assign({}, keep, {
    phone: su.phone || p, name: su.name || (extra && extra.name) || keep.name || '', role: su.role || 'customer',
    points: su.points || 0, tier: su.tier || 'Silver', country: su.country || keep.country || '',
    address: su.otpVerified ? (su.address || '') : ((extra && extra.address) || keep.address || ''),
    gender: su.otpVerified ? (su.gender || '') : ((extra && extra.gender) || keep.gender || ''),
    location: su.otpVerified ? (su.location || '') : ((extra && extra.location) || keep.location || ''),
    email: su.otpVerified ? (su.email || '') : ((extra && extra.email) || keep.email || ''),
    idType: su.otpVerified ? (su.idType || '') : ((extra && extra.idType) || keep.idType || ''),
    idNumber: su.otpVerified ? (su.idNumber || '') : ((extra && extra.idNumber) || keep.idNumber || ''),
    photoUrl: su.otpVerified ? (su.photoUrl || '') : (keep.otpVerified ? '' : (keep.photoUrl || '')),
    otpVerified: !!su.otpVerified,
    /* 8 Oct 2026: the WhatsApp code proved the number (api/otp.php
       user.verified). Only this opens the full history, keyless tickets and
       cancel; a name + mobile session is signed in for booking only. */
    verified: !!(su.verified || su.otpVerified),
    at: Date.now(), srvAt: Date.now()
  }));
  ensureUser(su.phone || p);
  adoptAccountLang(su);
}

function lgAfterSignIn() {
  closeModal();
  toast(t('otpOkT'));
  try { if (typeof window.shgQuickMe === 'function') window.shgQuickMe(USER); } catch (e) {}
  /* a new session: ask the server again (a verified one may now see more) */
  _myBkAt = 0; MY_NEEDS_OTP = null;
  const h = location.hash || '';
  if (h === '#/my' || h.indexOf('#/my?') === 0) renderMyBookings();
  else if (h === '#/checkout') { applyUserToCheckout(); shgFillMine(false); if (typeof shgWhoBar === 'function') shgWhoBar(); }
  else if (h.indexOf('#/ticket/') === 0 && typeof renderStatus === 'function') {
    const id = decodeURIComponent(h.split('/')[2] || '');
    renderStatus(id);
    if (typeof syncBookings === 'function') syncBookings([id]).then(ch => { if (ch && location.hash === h) renderStatus(id); });
  }
}

/* ---------------------------------------------------------------------
   19 Nov 2026 (u7, LG-2): after an app booking, a passenger whose number is
   not proven yet sees ONE card — "वाट्सएपमा पुष्टि गर्नुहोस् · Verify on
   WhatsApp" — that opens the usual sign-in sheet with the name, number and
   country already filled. Proving it once keeps the tickets on this phone
   (the server remembers a proven phone: customer_remember_days). Booking
   never waits for it; "Later" hides it for this booking.
   ------------------------------------------------------------------- */
function shgVerifyNudge(info) {
  info = info || {};
  const p = digits(info.phone || '');
  if (!/^\d{10}$/.test(p)) return;
  const u = getUser();
  if (u && u.verified && digits(u.phone || '') === p) return;   // already proven on this phone
  const key = 'shg_vnudge_' + (info.pnr || p);
  try { if (sessionStorage.getItem(key)) return; } catch (e) {}
  const old = document.getElementById('shgVNudge'); if (old) old.remove();
  const box = document.createElement('div');
  box.id = 'shgVNudge';
  box.setAttribute('role', 'region');
  box.setAttribute('aria-label', 'Verify on WhatsApp');
  box.style.cssText = 'position:fixed;left:12px;right:12px;bottom:calc(84px + env(safe-area-inset-bottom,0px));z-index:60;max-width:460px;margin:0 auto;'
    + 'background:var(--card,#fff);color:inherit;border:1.5px solid #1faa59;border-radius:16px;padding:14px 14px 12px;box-shadow:0 10px 30px rgba(0,0,0,.18)';
  box.innerHTML = '<div style="font-weight:800;font-size:15.5px;line-height:1.35">💬 वाट्सएपमा पुष्टि गर्नुहोस् · Verify on WhatsApp</div>'
    + '<div style="font-size:13px;opacity:.8;margin:4px 0 10px;line-height:1.4">टिकट यो फोनमा सधैं — एक पटक मात्र · Keep your tickets on this phone — once only. +'
    + (info.country === 'NP' ? '977' : '91') + ' ' + esc(p.slice(0, 2) + '•••••' + p.slice(-3)) + '</div>'
    + '<div style="display:flex;gap:8px"><button type="button" class="btn" id="shgVNGo" style="flex:1;min-height:44px;background:#1faa59 !important;background-image:none !important;color:#fff !important">💬 पुष्टि गर्नुहोस् · Verify</button>'
    + '<button type="button" class="btn btn-ghost" id="shgVNLater" style="min-height:44px">पछि · Later</button></div>';
  document.body.appendChild(box);
  const done = () => { try { sessionStorage.setItem(key, '1'); } catch (e) {} box.remove(); };
  document.getElementById('shgVNLater').onclick = done;
  document.getElementById('shgVNGo').onclick = () => {
    done();
    openLoginModal({ u: { phone: p, name: info.name || '', country: info.country === 'NP' ? 'NP' : (info.country === 'IN' ? 'IN' : '') } });
  };
  /* the card belongs to this booking's screen: leaving it removes the card */
  const h0 = location.hash;
  const off = () => { if (location.hash !== h0) { box.remove(); window.removeEventListener('hashchange', off); } };
  window.addEventListener('hashchange', off);
}
window.shgVerifyNudge = shgVerifyNudge;
/* pay1 (30 Nov 2026, E1-b): the app checkout went straight to the one payment page after booking, so the
   "Verify on WhatsApp" card it would have shown waits (shg:nudgeNext) for THAT booking's ticket screen
   when the passenger comes back - once, then it is forgotten. Nothing is stored with the switch off. */
(function () {
  let raw = null;
  try { raw = localStorage.getItem('shg:nudgeNext'); } catch (e) { return; }
  if (!raw) return;
  let info = null;
  try { info = JSON.parse(raw); } catch (e) { info = null; }
  const drop = () => { try { localStorage.removeItem('shg:nudgeNext'); } catch (e) {} };
  if (!info || !info.pnr || !(Date.now() - (Number(info.at) || 0) < 2 * 86400000)) { drop(); return; }
  const on = () => {
    const h = location.hash || '', p = String(info.pnr), q = encodeURIComponent(p);
    if (!['#/?ticket=' + p, '#/?ticket=' + q, '#/ticket/' + p, '#/ticket/' + q].some(x => h.indexOf(x) === 0)) return;
    window.removeEventListener('hashchange', on);
    drop();
    setTimeout(() => { try { shgVerifyNudge(info); } catch (e) {} }, 1200);
  };
  window.addEventListener('hashchange', on);
  if (document.readyState === 'complete') on(); else window.addEventListener('load', on);
})();

/* otp4 (1 Dec 2026): a phone already registered for this number opens at once - asked before
   every door, so nothing is sent and no WhatsApp has to be opened. true = signed in. */
async function lgTrustedFirst(s) {
  try {
    const r = await shgApi.post('/otp.php', { action: 'device', phone: s.p, country: s.country });
    if (r && r.trusted && r.signedIn && r.user) {
      lgFinish(r, s);
      setTimeout(() => { try { toast(t('devTrusted')); } catch (e) {} }, 300);
      return true;
    }
  } catch (e) {}
  return false;
}

/* Step 1 → ask the server to send the code on WhatsApp. */
async function sendOtp() {
  const s = lgCollect(); if (!s) return;
  const sendBtn = $('#otpSendBtn');
  const label = sendBtn ? sendBtn.innerHTML : '';
  if (sendBtn) { if (sendBtn.disabled) return; sendBtn.disabled = true; sendBtn.textContent = t('lgSending'); }
  let result;
  try {
    result = await shgApi.post('/otp.php', { action: 'request', phone: s.p, name: '', purpose: 'login', country: s.country });
  } catch (e) {
    if (sendBtn) { sendBtn.disabled = false; sendBtn.innerHTML = label; }
    toast((e && e.message) || t('errOtpSend'));
    return;
  }
  /* 30 Nov 2026 (otp1): this phone already proved this number with a code
     (trusted_devices) - the server signed it in, no code to type. */
  if (result && result.trusted && result.signedIn && result.user) {
    lgFinish(result, s);
    setTimeout(() => { try { toast(t('devTrusted')); } catch (e) {} }, 300);
    return;
  }
  lgOtpStep(s, result || {});
}

/* ---------------------------------------------------------------------
   23 Oct 2026 (owner: "customer login: email ma OTP, natra WhatsApp ma hi,
   natra phone ko fingerprint / face"): three doors beside the WhatsApp code,
   none of them needs AiSensy credit. api/customer-login.php.
   otp2 (1 Dec 2026): step 1 is the number only - no name, no address; the
   name is asked after the proof, and only when the account has none.
   ------------------------------------------------------------------- */
/* Step 1's number, checked the same way everywhere; null = the box is marked. */
function lgCollect() {
  const ph = $('#otpPhone'), ccEl = $('#otpCC');
  if (!ph) return null;
  lgApplyPhone(ph, ccEl);
  const p = digits(ph.value);
  const cc = (ccEl && ccEl.value) || '91';
  const f = ph.closest('.field');
  /* The same mobile shape as the checkout (D4-15): India 6-9…, Nepal 9[6-9]… */
  const pOk = (typeof phoneShapeOk === 'function') ? phoneShapeOk(p, cc) : /^\d{10}$/.test(p);
  if (f) f.classList.toggle('invalid', !pOk);
  if (!pOk) { ph.focus(); return null; }
  /* name = only the one this sign-in was opened with (the booking nudge / the account's own) */
  return { p: p, cc: cc, country: cc === '977' ? 'NP' : 'IN', name: _lgCtx.name || '', address: '', extras: {} };
}

/* Every proven door ends here: a brand-new account (needsName) gives its name first. */
function lgFinish(v, s) {
  let su = (v && v.user) || { phone: s.p };
  if (v && v.needsName) { lgNameStep(su, s); return; }
  lgStopAll();
  lgSetUserFrom(su, s.p, { name: s.name, address: '' });
  lgAfterSignIn(); lgAppOrPk();
}

/* otp3 (1 Dec 2026, owner: "app install garna focus"): after a sign-in in the browser, the
   install sheet once a day (the app keeps the phone registered); inside the app the passkey offer. */
function lgAppOrPk() {
  try {
    const I = window.SHGInstall;
    let last = 0; try { last = Number(localStorage.getItem('shg:installNudge') || 0); } catch (e) {}
    if (I && typeof I.available === 'function' && I.available() && Date.now() - last > 86400000) {
      try { localStorage.setItem('shg:installNudge', String(Date.now())); } catch (e) {}
      setTimeout(() => { try { I.show(); } catch (e) {} }, 1400);
      return;
    }
  } catch (e) {}
  lgPkOffer();
}

/* otp3: the free bot door - the traveller writes "code" to our WhatsApp, the bot answers with a
   login code in that chat; the code step takes it like any WhatsApp code. */
function lgBotCode() {
  const s = lgCollect(); if (!s) return;   // opens WhatsApp in this tap (a wait first would get it blocked)
  const L = lgBootLogin();
  const text = 'code';
  const url = 'https://wa.me/' + L.waTo + '?text=' + encodeURIComponent(text);
  try {
    if (window.ShgWa && typeof window.ShgWa.open === 'function') window.ShgWa.open(L.waTo, text, url);
    else window.open(url, '_blank', 'noopener');
  } catch (e) { location.href = url; }
  lgOtpStep(Object.assign({ via: 'bot', botUrl: url }, s), { sent: true, channel: 'bot', resendIn: 30, canSkip: L.skipOn });
}

/* Step 3 (only for an account with no name): one big box, then done. */
function lgNameStep(su, s) {
  lgStopAll();
  const pre = String(_lgCtx.prefill || _lgCtx.fbName || '').slice(0, 120);
  openModal(`
    <div class="lg2" data-lg2-step="name">
    <h3 class="m-title lg2-title">🙏 ${esc(t('lg2NameT'))}</h3>
    <p class="m-sub lg2-sub">${esc(t('lg2NameP'))}</p>
    <div class="field"><label for="lg2Name">${esc(t('lblName'))}</label>
      <input id="lg2Name" class="lg2-num lg2-name" autocomplete="name" autocapitalize="words" enterkeyhint="done" maxlength="120" value="${esc(pre)}">
      <div class="err">${t('errName')}</div></div>
    <div class="m-actions lg2-go"><button class="btn btn-orange lg2-primary lg2-green" type="button" id="lg2NameGo">${esc(t('lg2NameGo'))}</button></div>
    </div>`);
  const inp = $('#lg2Name'), go = $('#lg2NameGo');
  inp.focus();
  let busy = false;
  const save = async () => {
    const nm = inp.value.trim();
    if (nm.length < 2) { inp.closest('.field').classList.add('invalid'); inp.focus(); return; }
    if (busy) return; busy = true; go.disabled = true;
    try {
      const r = await shgApi.post('/profile.php', { action: 'name', name: nm });
      su = Object.assign({}, su, (r && r.profile) || {}, { name: nm });
      lgSetUserFrom(su, s.p, { name: nm, address: '' });
      lgAfterSignIn(); lgAppOrPk();
    } catch (e) { busy = false; go.disabled = false; toast((e && e.message) || t('apiErr')); }
  };
  go.onclick = save;
  inp.addEventListener('input', () => inp.closest('.field').classList.remove('invalid'));
  inp.addEventListener('keydown', (e) => { if (e.key === 'Enter') { e.preventDefault(); save(); } });
}
async function lgDoor(kind, again) {
  const s = again || lgCollect(); if (!s) return;
  if (kind === 'wa-again') kind = 'wa';
  if (!again && kind === 'wa' && await lgTrustedFirst(s)) return;   // otp4: registered phone
  const btn = again ? $('#lgWaAgain') : $(kind === 'wa' ? '#lgWaDoor' : '#lgEmDoor'); const label = btn ? btn.innerHTML : '';
  if (btn) { if (btn.disabled) return; btn.disabled = true; btn.textContent = '…'; }
  try {
    if (kind === 'wa') {
      const d = await shgApi.post('/customer-login.php', { action: 'wa-start', phone: s.p, cc: s.cc });
      /* otp5 (1 Dec 2026): WhatsApp opens in the same tap on a phone - no second "Open WhatsApp" tap
         (the waiting screen keeps the button for a browser that held it back, and the QR on a PC). */
      try { if (d && d.to && d.text && window.ShgWa && window.ShgWa.mobile) window.ShgWa.open(d.to, d.text, d.url); } catch (e) {}
      lgWaStep(s, d || {});
    } else {
      const d = await shgApi.post('/customer-login.php', { action: 'email-request', phone: s.p, cc: s.cc });
      if (!d || d.sent !== true) {
        toast(d && d.reason === 'no_email' ? t('lgEmNone') : (d && d.error) || t('lgEmFail'));
        if (btn) { btn.disabled = false; btn.innerHTML = label; }
        return;
      }
      lgOtpStep(Object.assign({ via: 'email' }, s), d);
    }
  } catch (e) {
    if (btn) { btn.disabled = false; btn.innerHTML = label; }
    toast((e && e.message) || t('errOtpSend'));
  }
}
/* WhatsApp: one tap opens the app with "hi VERIFY …" typed to the company number; a computer shows the QR;
   the sheet asks the server every 3 s and signs in the moment the message arrived from that number.
   otp2 (1 Dec 2026): ONE poll loop per sheet (_lgGen - reopening or "start again" ends the old one),
   'confirm' shows the YES hint, 'unknown' / 'used' / 'expired' stop with a "start again" button. */
function lgWaStep(s, d) {
  lgStopAll();
  const gen = _lgGen;
  const pc = !(window.ShgWa && window.ShgWa.mobile);
  openModal(`
    <div class="lg2" data-lg2-step="wa">
    <h3 class="m-title lg2-title">💬 ${t('lgWaT')}</h3>
    <p class="m-sub lg2-sub">${tf('lgWaP', { p: '+' + esc(s.cc) + ' ' + esc(s.p) })}</p>
    <a class="btn btn-orange lg2-primary lg2-green" id="lgWaGo" href="${esc(d.url || '#')}" ${pc ? 'target="_blank" rel="noopener"' : ''}>💬 ${t('lgWaOpen')}</a>
    ${pc && d.qr ? '<div class="lg-wa-qr"><img src="' + esc(d.qr) + '" width="168" height="168" alt="WhatsApp QR"><small>' + t('lgWaScan') + '</small></div>' : ''}
    <ol class="lg2-steps"><li>${t('lg2Step1')}</li><li>${t('lg2Step2')}</li></ol>
    <p class="lg-wa-wait" id="lgWaWait" aria-live="polite">⏳ ${t('lgWaWait')}</p>
    <div class="lg-links"><button type="button" class="lg-link" id="lgWaAgain" hidden>🔄 ${esc(t('lg2Again'))}</button><button type="button" class="lg-link" id="lgBack">✏️ ${t('lgChange')}</button></div>
    </div>`);
  const go = $('#lgWaGo');
  if (go) go.addEventListener('click', (e) => { if (window.ShgWa && d.to && d.text) { e.preventDefault(); window.ShgWa.open(d.to, d.text, d.url); } });
  const live = () => gen === _lgGen && document.body.contains(go);
  const end = (msg) => {
    if (gen === _lgGen) lgStopAll();
    const w = $('#lgWaWait'); if (w) w.textContent = msg;
    const a = $('#lgWaAgain'); if (a) { a.hidden = false; a.onclick = () => lgDoor('wa-again', s); }
  };
  let n = 0, busy = false;
  const tick = async () => {
    if (!live() || busy) return;
    if (++n > 400) { end('⌛ ' + t('lgWaExp')); return; }
    busy = true;
    try {
      const r = await shgApi.post('/customer-login.php', { action: 'wa-check', token: d.token, phone: s.p, cc: s.cc, name: s.name });
      busy = false;
      if (!live()) return;
      if (r && r.signedIn) { lgFinish(r, s); return; }
      const st = r && r.status, w = $('#lgWaWait');
      if (st === 'mismatch' && w) w.textContent = '❌ ' + t('lgWaMis');
      if (st === 'confirm' && w) w.textContent = '✅ ' + t('lg2WaConfirm');
      if (st === 'expired') { end('⌛ ' + t('lgWaExp')); return; }
      if (st === 'unknown' || st === 'used') { end('🔄 ' + t('lg2WaUsed')); return; }
    } catch (e) { busy = false; }
    if (live()) _lgWaT = setTimeout(tick, document.hidden ? 6000 : 3000);
  };
  _lgWaT = setTimeout(tick, 2500);
  /* one listener per sheet (review B9), removed by lgStopAll */
  _lgVis = () => { if (!live()) return; if (!document.hidden) { clearTimeout(_lgWaT); tick(); } };
  document.addEventListener('visibilitychange', _lgVis);
  $('#lgBack').onclick = () => { lgStopAll(); openLoginModal({ u: { name: s.name, phone: s.p, country: s.country } }); const c = $('#otpCC'); if (c) c.value = s.cc; };
}
/* The phone's own lock (WebAuthn passkey): shown only where the browser has one. */
function lgPkB2u(buf) { let o = '', b = new Uint8Array(buf); for (let i = 0; i < b.length; i++) o += String.fromCharCode(b[i]); return btoa(o).replace(/\+/g, '-').replace(/\//g, '_').replace(/=+$/, ''); }
function lgPkU2b(str) { const s = atob(String(str).replace(/-/g, '+').replace(/_/g, '/') + '==='.slice((str.length + 3) % 4)); const b = new Uint8Array(s.length); for (let i = 0; i < s.length; i++) b[i] = s.charCodeAt(i); return b.buffer; }
let _lgPkOk = null;
function lgPkAvail() {
  if (_lgPkOk) return _lgPkOk;
  _lgPkOk = (window.PublicKeyCredential && navigator.credentials && window.PublicKeyCredential.isUserVerifyingPlatformAuthenticatorAvailable)
    ? window.PublicKeyCredential.isUserVerifyingPlatformAuthenticatorAvailable().catch(() => false) : Promise.resolve(false);
  return _lgPkOk;
}
function lgPkShow() {
  const b = $('#lgPkDoor'); if (!b) return;
  /* only on a phone that added its lock here (shg:pk-added) - a door that cannot open is noise */
  let added = false; try { added = !!localStorage.getItem('shg:pk-added'); } catch (e) {}
  if (!added) return;
  lgPkAvail().then(ok => { if (ok && document.body.contains(b)) { b.hidden = false; b.onclick = lgPkLogin; } });
}
async function lgPkLogin() {
  const b = $('#lgPkDoor'); if (b) { b.disabled = true; }
  try {
    const o = await shgApi.post('/customer-login.php', { action: 'pk-login-options' });
    const pk = o.publicKey; pk.challenge = lgPkU2b(pk.challenge);
    const c = await navigator.credentials.get({ publicKey: pk });
    if (!c) throw new Error('cancelled');
    const r = c.response;
    const v = await shgApi.post('/customer-login.php', { action: 'pk-login', cred: { id: c.id, clientDataJSON: lgPkB2u(r.clientDataJSON), authenticatorData: lgPkB2u(r.authenticatorData), signature: lgPkB2u(r.signature) } });
    if (!v || !v.signedIn) throw new Error(t('lgPkFail'));
    lgSetUserFrom(v.user, (v.user && v.user.phone) || '', null);
    lgAfterSignIn();
  } catch (e) {
    if (b) b.disabled = false;
    const cancelled = e && (e.name === 'NotAllowedError' || /cancel/i.test(String(e.message || '')));
    if (!cancelled) toast((e && e.message) || t('lgPkFail'));
  }
}
/* After a proven sign-in: once per device, offer to add the phone's lock. */
function lgPkOffer() {
  lgPkAvail().then(ok => {
    if (!ok || !USER || !USER.verified) return;
    try { if (localStorage.getItem('shg:pk-offered') === USER.phone) return; localStorage.setItem('shg:pk-offered', USER.phone); } catch (e) {}
    setTimeout(() => { if (typeof openModal !== 'function') return;
      openModal(`<h3 class="m-title">👆 ${t('lgPkAdd')}</h3><p class="m-sub">${t('lgPkAddP')}</p>
        <div class="m-actions"><button class="btn btn-orange" type="button" id="lgPkAddGo" style="width:100%">👆 ${t('lgPkAdd')}</button></div>
        <div class="lg-links lg-guest-row"><button type="button" class="lg-link" id="lgPkLater">${t('lgPkLater')}</button></div>`);
      $('#lgPkAddGo').onclick = () => lgPkAdd($('#lgPkAddGo'));
      $('#lgPkLater').onclick = () => closeModal();
    }, 900);
  });
}
async function lgPkAdd(btn) {
  if (btn) btn.disabled = true;
  try {
    const o = await shgApi.post('/customer-login.php', { action: 'pk-reg-options' });
    const pk = o.publicKey; pk.challenge = lgPkU2b(pk.challenge); pk.user.id = lgPkU2b(pk.user.id);
    pk.excludeCredentials = (pk.excludeCredentials || []).map(c => Object.assign({}, c, { id: lgPkU2b(c.id) }));
    const c = await navigator.credentials.create({ publicKey: pk });
    if (!c) throw new Error('cancelled');
    const r = c.response, tr = (r.getTransports ? r.getTransports() : []) || [];
    await shgApi.post('/customer-login.php', { action: 'pk-register', label: (navigator.userAgentData && navigator.userAgentData.platform) || navigator.platform || 'This phone', cred: { id: c.id, clientDataJSON: lgPkB2u(r.clientDataJSON), attestationObject: lgPkB2u(r.attestationObject), transports: tr } });
    toast(t('lgPkAdded')); closeModal();
    try { localStorage.setItem('shg:pk-added', (USER && USER.phone) || '1'); } catch (e) {}
    const h = location.hash || ''; if (h === '#/my' || h.indexOf('#/my?') === 0) renderMyBookings();
  } catch (e) {
    if (btn) btn.disabled = false;
    const cancelled = e && (e.name === 'NotAllowedError' || /cancel/i.test(String(e.message || '')));
    if (!cancelled) toast((e && e.message) || t('lgPkFail'));
  }
}
document.addEventListener('click', (e) => { const b = e.target && e.target.closest && e.target.closest('#lgPkAddBtn'); if (b) lgPkAdd(b); });

/* Step 2 → the code from WhatsApp. otp2 (1 Dec 2026): one input drawn as 6 boxes
   (autocomplete=one-time-code, so the keyboard / SMS autofill offers it), paste of
   "Code: 482 611" works, the 6th digit submits - and verify can never run twice at
   once (button, Enter, autofill and WebOTP share one in-flight flag). */
function lgOtpStep(s, result) {
  lgStopAll();
  const gen = _lgGen;
  const demoNote = result.debugCode ? tf('otpDemo', { c: esc(result.debugCode) }) : '';
  /* "Continue without code" only when WhatsApp did NOT take the code (sent:
     false — refused, or the global send ceiling) AND the office allows it
     (canSkip). 8 Oct 2026 (D4-M4): no more 40-second timer that offered the
     skip while a delivered code was on its way. */
  const failed = result.sent === false;
  const via = { aisensy: 'WhatsApp', meta: 'WhatsApp', free: 'WhatsApp', sms: 'SMS' }[result.channel] || 'WhatsApp';
  openModal(`
    <div class="lg2" data-lg2-step="code">
    <h3 class="m-title lg2-title">🔐 ${s.via === 'email' ? t('lgEmT') : t('lgOtpTitle')}</h3>
    <p class="m-sub lg2-sub">${s.via === 'bot' ? tf('lg2BotSub', { p: '+' + esc(s.cc) + ' ' + esc(s.p) }) : s.via === 'email' ? tf('lgEmSent', { e: esc(result.to || '') }) : failed ? t('lgOtpFail') : tf('lgOtpSent', { p: '+' + esc(s.cc) + ' ' + esc(s.p) }) + (via === 'SMS' ? ' (SMS)' : '')}</p>
    ${demoNote ? '<div class="verify-note" style="margin-bottom:14px">🧪 <span>' + demoNote + '</span></div>' : ''}
    <div class="field lg2-code-f"><label for="otpCode">${t('lblOtpCode')}</label>
      <div class="lg2-boxes"><input id="otpCode" class="lg2-code" type="text" inputmode="numeric" pattern="[0-9]*" autocomplete="one-time-code" enterkeyhint="done" maxlength="12" aria-describedby="lg2CodeHelp">
        <span class="lg2-cells" aria-hidden="true"><i></i><i></i><i></i><i></i><i></i><i></i></span></div>
      <small id="lg2CodeHelp" class="lg2-help">${esc(t('lg2CodeHelp'))}</small>
      <div class="err">${t('otpBad')}</div></div>
    <div class="m-actions lg2-go"><button class="btn btn-orange lg2-primary" type="button" id="otpVerifyBtn">${t('otpVerify')}</button></div>
    <div class="lg-links">
      <button type="button" class="lg-link" id="lgResend" disabled>${t('lgResend')}</button>
      <button type="button" class="lg-link" id="lgBack">✏️ ${t('lgChange')}</button>
    </div>
    <div class="lg-skip" id="lgSkipBox" ${failed ? '' : 'hidden'}>
      <small>${t('lgSkipP')}</small>
      <div class="field"><label for="lgSkipName">${t('lblName')}</label><input id="lgSkipName" autocomplete="name" autocapitalize="words" maxlength="120" value="${esc(String(_lgCtx.prefill || '').slice(0, 120))}"><div class="err">${t('errName')}</div></div>
      <button type="button" class="btn btn-ghost btn-sm" id="lgSkip" style="width:100%;min-height:44px">${t('lgSkip')}</button>
    </div>
    </div>`);
  const code = $('#otpCode');
  const cells = Array.from(document.querySelectorAll('.lg2-cells i'));
  const live = () => gen === _lgGen && document.body.contains(code);
  /* the 6 drawn boxes follow the one real input */
  const paint = () => {
    const v = code.value;
    cells.forEach((c, i) => { c.textContent = v[i] || ''; c.classList.toggle('on', i === Math.min(v.length, 5) && document.activeElement === code); c.classList.toggle('full', !!v[i]); });
  };
  const clean = () => {
    const d = lgAsciiDigits(code.value).replace(/\D/g, '');
    const v = d.length > 6 ? d.slice(-6) : d;   // "Code 482611 · 5 min" pasted whole: the 6 digits
    if (code.value !== v) code.value = v;
    paint();
  };
  code.addEventListener('focus', paint); code.addEventListener('blur', paint);
  code.focus(); paint();
  if (!result.canSkip) { const sb = $('#lgSkipBox'); if (sb) sb.remove(); }

  /* Resend countdown (the resend button says why it waits: "Resend in 23 s"). */
  /* 10 Oct 2026 (perf): counted from a deadline, not tick by tick. */
  let until = Date.now() + Math.max(30, Number(result.resendIn) || 60) * 1000;
  const rs = $('#lgResend');
  _lgResendT = setInterval(() => {
    if (!live()) { clearInterval(_lgResendT); _lgResendT = 0; return; }
    if (document.hidden) return;
    const left = Math.ceil((until - Date.now()) / 1000);
    if (left > 0) { rs.disabled = true; rs.textContent = tf('lgResendIn', { s: left }); }
    else { rs.disabled = false; rs.textContent = t('lgResend'); }
  }, 1000);
  rs.textContent = tf('lgResendIn', { s: Math.ceil((until - Date.now()) / 1000) });
  rs.onclick = async () => {
    rs.disabled = true;
    if (s.via === 'bot') {   // otp3: ask the bot again
      until = Date.now() + 30000;
      try { if (window.ShgWa) window.ShgWa.open(lgBootLogin().waTo, 'code', s.botUrl); else window.open(s.botUrl, '_blank', 'noopener'); } catch (e) {}
      return;
    }
    try {
      const r = s.via === 'email' ? await shgApi.post('/customer-login.php', { action: 'email-request', phone: s.p, cc: s.cc })
        : await shgApi.post('/otp.php', { action: 'request', phone: s.p, name: '', purpose: 'login', country: s.country });
      until = Date.now() + Math.max(30, Number(r && r.resendIn) || 60) * 1000;
      toast(r && r.sent === false ? t('lgOtpFail') : t('lgResent'));
      if (r && r.sent === false && r.canSkip) { const sb = $('#lgSkipBox'); if (sb) sb.hidden = false; }
    } catch (e) { rs.disabled = false; toast((e && e.message) || t('errOtpSend')); }
  };
  $('#lgBack').onclick = () => { lgStopAll(); openLoginModal({ u: { name: s.name, phone: s.p, country: s.country } }); const c = $('#otpCC'); if (c) c.value = s.cc; };

  const skip = $('#lgSkip');
  if (skip) skip.onclick = async () => {
    const ne = $('#lgSkipName'); const nm = ne ? ne.value.trim() : '';
    if (ne && nm !== '' && nm.length < 2) { ne.closest('.field').classList.add('invalid'); ne.focus(); return; }
    skip.disabled = true;
    try {
      const q = await shgApi.post('/otp.php', { action: 'quick', phone: s.p, name: nm || s.name, country: s.country });
      /* q.signedIn = may book; q.verified is false here (no code) */
      if (!q || !q.signedIn) throw new Error(t('errOtpSend'));
      lgStopAll();
      lgSetUserFrom(q && q.user, s.p, { name: nm || s.name, address: '' });
      lgAfterSignIn();
    } catch (e) { skip.disabled = false; toast((e && e.message) || (e && e.fields && e.fields.name) || t('errOtpSend')); }
  };

  let inFlight = false;
  const verify = async () => {
    clean();
    const c = code.value;
    if (!/^\d{4,6}$/.test(c)) { code.closest('.field').classList.add('invalid'); return; }
    if (inFlight || !live()) return;
    inFlight = true;
    const vbtn = $('#otpVerifyBtn');
    if (vbtn) { vbtn.disabled = true; vbtn.textContent = '…'; }
    try {
      const v = s.via === 'email'
        ? await shgApi.post('/customer-login.php', { action: 'email-verify', phone: s.p, cc: s.cc, code: c, name: s.name })
        : await shgApi.post('/otp.php', { action: 'verify', phone: s.p, code: c, purpose: 'login', country: s.country, name: s.name });
      lgFinish(v, s);
    } catch (e) {
      inFlight = false;
      if (!live()) return;
      if (vbtn) { vbtn.disabled = false; vbtn.textContent = t('otpVerify'); }
      code.closest('.field').classList.add('invalid');
      code.value = ''; paint(); code.focus();
      toast((e && e.message) || t('otpBad'));
    }
  };
  $('#otpVerifyBtn').onclick = verify;
  code.addEventListener('input', () => { code.closest('.field').classList.remove('invalid'); clean(); if (code.value.length === 6) verify(); });
  code.addEventListener('keydown', (e) => { if (e.key === 'Enter') { e.preventDefault(); verify(); } });

  /* WebOTP: Android Chrome reads an SMS code by itself (only SMS carries the
     "@host #code" line - a WhatsApp code is typed, pasted or autofilled). */
  if (s.via !== 'email' && 'OTPCredential' in window && navigator.credentials && window.AbortController) {
    _lgAbort = new AbortController();
    navigator.credentials.get({ otp: { transport: ['sms'] }, signal: _lgAbort.signal })
      .then((o) => { if (o && o.code && live() && !inFlight) { code.value = String(o.code); clean(); verify(); } })
      .catch(() => {});
  }
}

/* ---------------------------------------------------------------------
   MY PROFILE (My Bookings page) — photo, name, address, number; edit.
   ------------------------------------------------------------------- */
function profileCardHTML() {
  if (!USER) return '';
  const cc = USER.country === 'NP' ? '977' : '91';
  return `<div class="c-card lg-prof">
    <div class="lg-prof-top">
      ${lgAvatarHTML(USER, 64)}
      <div class="lg-prof-id">
        <b>${esc(USER.name || t('lgNoName'))}</b>
        <small>📱 +${cc} ${esc(USER.phone)} ${USER.otpVerified ? '<span class="badge ok">✓ ' + t('lgVerified') + '</span>' : ''}</small>
        ${USER.gender ? '<small>' + (USER.gender === 'Female' ? '👩 ' + t('gF') : USER.gender === 'Male' ? '👨 ' + t('gM') : t('gO')) + '</small>' : ''}
        ${USER.address ? '<small>🏠 ' + esc(USER.address) + '</small>' : ''}
        ${USER.location ? '<small>📍 ' + esc(USER.location) + '</small>' : ''}
        ${USER.idNumber ? '<small>🪪 ' + esc(USER.idType || '') + ' · ' + esc(String(USER.idNumber).replace(/.(?=.{4})/g, '•')) + '</small>' : ''}
        ${USER.email ? '<small>✉️ ' + esc(USER.email) + '</small>' : ''}
      </div>
    </div>
    <div class="lg-prof-actions">
      ${USER.otpVerified
        ? '<button class="btn btn-ghost btn-sm" type="button" id="lgEditBtn">✏️ ' + t('lgEdit') + '</button>' + '<button class="btn btn-ghost btn-sm" type="button" id="lgDevBtn">📱 ' + t('devT') + '</button>' + (window.PublicKeyCredential ? '<button class="btn btn-ghost btn-sm" type="button" id="lgPkAddBtn">👆 ' + t('lgPkAdd') + '</button>' : '')
        : '<button class="btn btn-orange btn-sm" type="button" id="lgVerifyBtn">🟢 ' + t('lgVerifyNow') + '</button>'}
      <button class="btn btn-ghost btn-sm" type="button" id="myLogoutBtn">${t('myLogout')}</button>
    </div>
  </div>`;
}

/* 30 Nov 2026 (otp1): "My phones" - the phones registered to this number
   (api/devices.php). Remove one = it asks the WhatsApp code again. */
async function openMyDevices() {
  let d;
  try { d = await shgApi.get('/devices.php'); } catch (e) { toast((e && e.message) || t('apiErr')); return; }
  const appLbl = { travel: 'S Hari Travel app', manage: 'S Hari Manage app', driver: 'Driver app', web: 'Browser' };
  const day = (s) => String(s || '').slice(0, 10);
  /* otp2 (1 Dec 2026): my last sign-ins - when, how, on what */
  const howLbl = (h) => t({ otp: 'lg2HowOtp', whatsapp: 'lg2HowWa', device: 'lg2HowDev', email: 'lg2HowEmail', passkey: 'lg2HowPk', facebook: 'lg2HowFb', quick: 'lg2HowQuick' }[h] || 'lg2HowOtp');
  const hist = (d.history || []).map((x) => `<li class="dev-row"><div class="dev-id"><b>${esc(howLbl(x.how))}</b>
      <small>${esc(String(x.when || '').slice(0, 16))} · ${esc(x.device || '')} · ${esc(appLbl[x.app] || x.app || '')}</small></div></li>`).join('');
  const rows = (d.devices || []).map((x) => `<li class="dev-row">
      <div class="dev-id"><b>${x.current ? '📍 ' : '📱 '}${esc(x.label || 'Phone')}</b>
        <small>${esc(appLbl[x.app] || x.app)}${x.current ? ' · <span class="badge ok">' + t('devThis') + '</span>' : ''}</small>
        <small>${t('devLast')}: ${esc(day(x.last))} · ${t('devUntil')}: ${esc(x.expires)}</small></div>
      <button class="btn btn-ghost btn-sm" type="button" data-dev="${x.id}">${x.current ? t('devForget') : t('devRemove')}</button>
    </li>`).join('');
  openModal(`
    <h3 class="m-title">📱 ${t('devT')}</h3>
    <p class="m-sub">${t('devP')}</p>
    ${rows ? '<ul class="dev-list">' + rows + '</ul>' : '<p class="m-sub">' + t('devNone') + '</p>'}
    ${(d.devices || []).filter((x) => !x.current).length > 1 ? '<button class="btn btn-ghost btn-block" type="button" id="devAllBtn">' + t('devRemoveAll') + '</button>' : ''}
    ${hist ? '<h4 class="lg2-hist-t">🕘 ' + esc(t('lg2Hist')) + '</h4><ul class="dev-list lg2-hist">' + hist + '</ul>' : ''}
    <style>.dev-list{list-style:none;margin:8px 0;padding:0}.dev-row{display:flex;gap:8px;align-items:center;justify-content:space-between;padding:10px 0;border-bottom:1px solid var(--line,#e5e7eb)}.dev-id{display:flex;flex-direction:column;min-width:0}.dev-id b{overflow:hidden;text-overflow:ellipsis;white-space:nowrap}.dev-id small{color:var(--muted,#6b7280);font-size:12px}.dev-row .btn{flex:0 0 auto;min-height:40px}</style>`);
  document.querySelectorAll('[data-dev]').forEach((b) => {
    b.onclick = async () => {
      const id = Number(b.getAttribute('data-dev'));
      const cur = (d.devices || []).find((x) => x.id === id);
      b.disabled = true;
      try {
        await shgApi.post('/devices.php', cur && cur.current ? { action: 'forget_this' } : { action: 'revoke', id: id });
        toast(t('devRemoved'));
        openMyDevices();
      } catch (e) { b.disabled = false; toast((e && e.message) || t('apiErr')); }
    };
  });
  const all = $('#devAllBtn');
  if (all) all.onclick = async () => {
    all.disabled = true;
    try { await shgApi.post('/devices.php', { action: 'revoke_all' }); toast(t('devRemoved')); openMyDevices(); }
    catch (e) { all.disabled = false; toast((e && e.message) || t('apiErr')); }
  };
}

function openProfileEdit() {
  if (!USER) return;
  _lgPhoto = null;
  openModal(`
    <h3 class="m-title">✏️ ${t('lgEdit')}</h3>
    <p class="m-sub">${t('lgEditP')}</p>
    <div class="lg-photo-row">
      <label class="lg-photo" for="lgPhoto"><span id="lgPhotoPrev">${USER.photoUrl ? lgAvatarHTML(USER, 72) : '<span class="lg-photo-plus">📷</span>'}</span>
        <input id="lgPhoto" type="file" accept="image/jpeg,image/png,image/webp" hidden></label>
      <div class="lg-photo-txt"><b>${t('lgPhoto')}</b><small>${t('lgPhotoHint')}</small>
        ${USER.photoUrl ? '<button type="button" class="lg-link" id="lgPhotoRm">🗑️ ' + t('lgPhotoRm') + '</button>' : ''}</div>
    </div>
    <div class="field"><label for="peName">${t('lblName')}</label><input id="peName" maxlength="120" autocapitalize="words" value="${esc(USER.name || '')}"><div class="err">${t('errName')}</div></div>
    <div class="field"><label for="peAddr">${t('lgAddr')}</label><input id="peAddr" maxlength="255" placeholder="${esc(t('lgAddrPh'))}" value="${esc(USER.address || '')}"></div>
    ${lgExtraFieldsHTML(USER, 'pe', true)}
    <div class="m-actions"><button class="btn btn-orange" type="button" id="peSave" style="width:100%">${t('lgSave')}</button></div>`);
  lgBindExtras('pe');
  $('#lgPhoto').addEventListener('change', function () {
    const f = this.files && this.files[0];
    if (!f) return;
    if (!/^image\/(jpeg|png|webp)$/.test(f.type) || f.size > 6 * 1024 * 1024) { toast(t('lgPhotoBad')); this.value = ''; return; }
    _lgPhoto = f;
    $('#lgPhotoPrev').innerHTML = '<img class="lg-ava" src="' + URL.createObjectURL(f) + '" alt="" style="width:72px;height:72px">';
  });
  const rm = $('#lgPhotoRm');
  if (rm) rm.onclick = async () => {
    try { const r = await shgApi.post('/profile.php', { action: 'photo_remove' }); lgSetUserFrom(r.profile, USER.phone); openProfileEdit(); }
    catch (e) { toast((e && e.message) || t('apiErr')); }
  };
  $('#peSave').onclick = async () => {
    const nm = $('#peName').value.trim();
    if (nm.length < 2) { $('#peName').closest('.field').classList.add('invalid'); return; }
    const ex = lgReadExtras('pe');
    if (!ex) return;
    const btn = $('#peSave'); btn.disabled = true; btn.textContent = '…';
    try {
      let r = await shgApi.post('/profile.php', Object.assign({ action: 'save', name: nm, address: $('#peAddr').value.trim() }, ex));
      if (_lgPhoto) {
        const fd = new FormData(); fd.append('action', 'photo'); fd.append('photo', _lgPhoto);
        r = await shgApi.postForm('/profile.php', fd);
        _lgPhoto = null;
      }
      lgSetUserFrom(r.profile, USER.phone);
      closeModal(); toast(t('lgSaved'));
      if (isMyHash()) renderMyBookings();
    } catch (e) {
      btn.disabled = false; btn.textContent = t('lgSave');
      if (e && e.status === 403) { setUser(Object.assign({}, USER, { otpVerified: false })); closeModal(); openLoginModal(); }
      toast((e && e.message) || t('apiErr'));
    }
  };
}

/* ---------------------------------------------------------------------
   CHECKOUT — "Who is this ticket for?" (owner: "arko ko lagi ticket katna
   milne"). Me = the saved name / number / country. Someone else = blank
   boxes (or a person booked for before); the booking stays on this
   account and the account's number gets a copy of the ticket (api/book.php
   forOther). Typing a different number flips it to "someone else" by itself.
   ------------------------------------------------------------------- */
let _whoOthers = null;
let _whoMode = '';   // 'other' once the traveller tapped "Someone else" (boxes may still be empty)
function shgForOther() {
  if (!USER || (typeof isCounterSale === 'function' && isCounterSale())) return false;
  const ph = $('#cPhone');
  const p = ph ? digits(ph.value) : '';
  return p ? p !== USER.phone : _whoMode === 'other';
}
function shgWhoBar() {
  const old = $('#whoBar');
  if (!USER || (typeof isCounterSale === 'function' && isCounterSale())) { if (old) old.remove(); return; }
  const card = $('#coStep1 .co-card');
  if (!card) return;
  const bar = old || document.createElement('div');
  bar.id = 'whoBar';
  bar.className = 'who-bar';
  const other = shgForOther();
  const cc = USER.country === 'NP' ? '977' : '91';
  bar.innerHTML = `
    <div class="who-t">🎫 ${t('whoT')}</div>
    <div class="who-opts" role="radiogroup">
      <button type="button" class="who-btn${other ? '' : ' on'}" data-who="me" role="radio" aria-checked="${!other}">
        ${lgAvatarHTML(USER, 34)}<span><b>${t('forMe')}</b><small>${esc((USER.name || '').split(/\s+/)[0] || ('+' + cc + ' ' + USER.phone))}</small></span></button>
      <button type="button" class="who-btn${other ? ' on' : ''}" data-who="other" role="radio" aria-checked="${other}">
        <span class="lg-ava lg-ava-i" style="width:34px;height:34px;font-size:16px">👥</span><span><b>${t('forOther')}</b><small>${t('forOtherS')}</small></span></button>
    </div>
    <div class="who-more" ${other ? '' : 'hidden'}>
      <div class="who-chips" id="whoChips"></div>
      <small class="who-hint">📲 ${tf('forOtherHint', { p: '+' + cc + ' ' + USER.phone })}</small>
    </div>
    ${!other && USER.address ? '<small class="who-hint">📍 ' + esc(USER.address) + '</small>' : ''}`;
  if (!old) { const h = card.querySelector('.hint'); (h || card.firstElementChild).insertAdjacentElement('afterend', bar); }
  bar.querySelectorAll('[data-who]').forEach(b => b.onclick = () => shgWhoPick(b.getAttribute('data-who')));
  if (other) shgWhoChips();
  const ph = $('#cPhone');
  if (ph && !ph.dataset.whoBound) {
    ph.dataset.whoBound = '1';
    ph.addEventListener('input', () => { const want = shgForOther(); const on = bar.querySelector('.who-btn.on'); if (on && (on.getAttribute('data-who') === 'other') !== want) shgWhoBar(); });
  }
}
function shgWhoPick(who) {
  const ph = $('#cPhone');
  const nm = $('#paxRows .grp-lead .pxName') || $('#paxRows .pxName');
  _whoMode = who;
  if (who === 'me') {
    if (ph) ph.value = USER.phone;
    const cc = $('#cCountry'); if (cc && (USER.country === 'NP' || USER.country === 'IN')) { cc.value = USER.country === 'NP' ? '977' : '91'; cc.dataset.trusted = '1'; }
    if (nm) { nm.value = USER.name || ''; nm.dispatchEvent(new Event('input', { bubbles: true })); }
    shgFillMine(true);
  } else {
    const lead = $('#paxRows .grp-lead') || $('#paxRows .pax-row');
    const clr = (el, mine, ev) => { if (el && mine && String(el.value || '').trim() === String(mine)) { el.value = ''; el.dispatchEvent(new Event(ev || 'input', { bubbles: true })); } };
    if (lead) clr($('.pxGender', lead), USER.gender, 'change');
    clr($('#cEmail'), USER.email);
    clr($('#idNum'), USER.idNumber);
    if (ph && digits(ph.value) === USER.phone) ph.value = '';
    if (nm && nm.value.trim() === (USER.name || '').trim()) { nm.value = ''; nm.dispatchEvent(new Event('input', { bubbles: true })); }
    shgWhoBar();
    if (nm) { try { nm.focus({ preventScroll: false }); } catch (e) {} }
    if (typeof coSyncContinue === 'function') coSyncContinue();
    return;
  }
  if (typeof checkWelcomeBack === 'function') checkWelcomeBack();
  if (typeof coSyncContinue === 'function') coSyncContinue();
  shgWhoBar();
}
async function shgWhoChips() {
  const box = $('#whoChips');
  if (!box) return;
  if (_whoOthers === null) {
    _whoOthers = [];
    try { const d = await shgApi.get('/profile.php'); _whoOthers = (d && d.others) || []; } catch (e) {}
  }
  if (!_whoOthers.length) { box.innerHTML = ''; return; }
  box.innerHTML = '<small>' + t('recentPax') + '</small>' + _whoOthers.map((o, i) =>
    '<button type="button" class="chip who-chip" data-oi="' + i + '">👤 ' + esc(o.name) + ' · ' + esc(String(o.phone).slice(-4).padStart(6, '•')) + '</button>').join('');
  box.querySelectorAll('[data-oi]').forEach(b => b.onclick = () => {
    const o = _whoOthers[+b.getAttribute('data-oi')];
    const ph = $('#cPhone'), nm = $('#paxRows .grp-lead .pxName') || $('#paxRows .pxName');
    if (ph) ph.value = o.phone;
    if (nm) { nm.value = o.name; nm.dispatchEvent(new Event('input', { bubbles: true })); }
    if (typeof checkWelcomeBack === 'function') checkWelcomeBack();
    if (typeof coSyncContinue === 'function') coSyncContinue();
  });
}

/* Put the signed-in traveller's details onto an open checkout form: phone
   and lead-passenger name, only where the box is still empty, then poke the
   group mirror + Continue gate so they notice. */
function applyUserToCheckout() {
  if (!USER) return;
  const ph = $('#cPhone');
  if (ph && !digits(ph.value) && USER.phone) { ph.value = USER.phone; if (typeof checkWelcomeBack === 'function') checkWelcomeBack(); }
  /* Route the ticket to the account's country, so a Nepali traveller who just
     signed in is not left on the +91 default. Marks the picker trusted. */
  const cc = $('#cCountry');
  if (cc && !(typeof isCounterSale === 'function' && isCounterSale()) && (USER.country === 'NP' || USER.country === 'IN')) {
    cc.value = USER.country === 'NP' ? '977' : '91';
    cc.dataset.trusted = '1';
  }
  const nm = $('#paxRows .grp-lead .pxName') || $('#paxRows .pxName');
  if (nm && !nm.value.trim() && USER.name) {
    nm.value = USER.name;
    nm.dispatchEvent(new Event('input', { bubbles: true }));
  }
  if (typeof coSyncContinue === 'function') coSyncContinue();
  if (typeof coAdvPaint === 'function') coAdvPaint();   // app1226: the account's country decides the advance choice
}

/* Make sure the SERVER session belongs to this traveller before a booking
   is written, so the ticket's contact number is bound to the account. A
   fresh sign-in is skipped when one happened in the last few minutes; any
   failure is swallowed — the booking still goes through as a guest and the
   server keeps its own guards. */
async function ensureCustomerSession(name, phone, country) {
  const p = digits(phone || '');
  if (!/^\d{10}$/.test(p)) return false;
  /* A staff counter session (index.php?counter=1) must NEVER sign the shared
     office browser in as the passenger it is selling to — otherwise USER
     becomes the last customer, the app greets the clerk by that name and
     pre-fills the next ticket with the previous passenger (owner, 6 Sep 2026:
     "app le passenger jasto treat garirax, arko ticket katna miliraxoina").
     The booking is still bound to the passenger server-side by phone; the
     desk stays itself. */
  if (window.SHG_BOOT && window.SHG_BOOT.staff && window.SHG_BOOT.staff.canSell) return false;
  /* 8 Oct 2026 (D4-03, owner: name + phone is never proof): a GUEST is never
     signed in by the number typed at checkout — a son booking on his
     mother's number, or one wrong digit, used to become "signed in" as that
     person and pull their whole history onto this phone. api/book.php binds
     the new PNR to this browser session instead. Only an existing sign-in
     is kept fresh below. */
  if (!USER) return false;
  /* 7 Oct 2026: a ticket for SOMEBODY ELSE (their number in the contact
     box) must not sign this browser in as them - the booking stays on the
     account and api/book.php (forOther) sends the account a copy. Keep the
     account's own session fresh instead. */
  if (USER && USER.phone && USER.phone !== p) {
    return /^\d{10}$/.test(USER.phone) ? ensureCustomerSession(USER.name || '', USER.phone, USER.country || '') : false;
  }
  const nm = String(name || '').trim();
  if (USER && USER.phone === p && USER.srvAt && (Date.now() - USER.srvAt) < 5 * 60 * 1000) return true;
  try {
    const q = await shgApi.post('/otp.php', { action: 'quick', phone: p, name: nm.length >= 2 ? nm : ((USER && USER.phone === p && USER.name) || ''), country: country || USER.country || '' });
    /* q.signedIn = the session may book; q.verified / q.user.verified = the
       WhatsApp code proved the number (8 Oct 2026 — a quick sign-in is
       signedIn but never verified). */
    if (q && q.signedIn) {
      lgSetUserFrom(q.user || {}, p, { name: nm });
      return true;
    }
  } catch (e) { /* guest checkout still works */ }
  return false;
}

/* One account, many tickets: pull every booking the server holds for this
   number and merge it into the local list (a phone that booked at the
   counter, on another device, or before a cleared cache sees them all). */
let _myBkAt = 0, _myBkBusy = false;
/* The server's answer to "may this session see every ticket on the number?"
   (api/my-bookings.php needsOtp). null = not asked yet this page. */
let MY_NEEDS_OTP = null;
/* Which slice of My Bookings is on screen. The server filters the same
   four ways (api/my-bookings.php?tab=), but the list is also rendered from
   the local cache so the page still works with no network — so the rule
   has to exist on both sides and agree. */
let MY_TAB = 'all';

/* "Upcoming" is about the JOURNEY, not the booking row: a confirmed ticket
   for tomorrow is upcoming, the same ticket next week is completed.
   Mirrors the SQL in api/my-bookings.php. */
/* pro1 (24 Dec 2026): the trip is still ahead or under way - India's date, and day 2 of the journey counts
   until the coach is marked arrived (it stood under "Completed" while the passenger was on the bus). */
/* pro1 (24 Dec 2026): my own ticket = my number on it, or booked by / shown to my signed-in account for somebody else (b.acct) */
function isMyBooking(b) {
  const me = USER && USER.phone ? digits(USER.phone) : '';
  return !!(b && me && (digits(b.contact && b.contact.phone) === me || b.acct === me));
}
window.isMyBooking = isMyBooking;
function tripOpen(b) {
  const d = ((b && b.date) || '').slice(0, 10), now = Date.now() + 19800000;
  if (d === '') return false;
  if (d >= new Date(now).toISOString().slice(0, 10)) return true;
  return !b.arrived && d >= new Date(now - 2 * 86400000).toISOString().slice(0, 10);   // includes/helpers.php SHG_TRIP_OPEN_DAYS
}
window.tripOpen = tripOpen;
function myTabMatch(b, tab) {
  if (!b || tab === 'all') return true;
  const st = b.status || 'pending';
  const d  = (b.date || '').slice(0, 10);
  const future = tripOpen(b);
  if (tab === 'upcoming')  return (st === 'pending' || st === 'confirmed') && future;
  if (tab === 'completed') return st === 'completed' || (st === 'confirmed' && !future);
  if (tab === 'cancelled') return st === 'cancelled' || st === 'rejected' || st === 'expired';
  return true;
}

function myTabBar(counts) {
  const tabs = [['all', t('tabAll')], ['upcoming', t('tabUpcoming')],
                ['completed', t('tabDone')], ['cancelled', t('tabCancelled')]];
  return '<div class="my-tabs" role="tablist">' + tabs.map(function (x) {
    const on = MY_TAB === x[0];
    return '<button type="button" role="tab" aria-selected="' + on + '" class="my-tab'
      + (on ? ' on' : '') + '" data-mytab="' + x[0] + '">' + esc(x[1])
      + '<i>' + (counts[x[0]] || 0) + '</i></button>';
  }).join('') + '</div>';
}

async function refreshMyBookingsFromServer(force) {
  if (!USER || _myBkBusy) return false;
  if (!force && (Date.now() - _myBkAt) < 20000) return false;
  _myBkBusy = true;
  try {
    let d;
    const q = '/my-bookings.php?tab=' + encodeURIComponent(MY_TAB);
    try { d = await shgApi.get(q); }
    catch (e) {
      if (!(e && e.status === 401)) throw e;
      /* Server session idled out while the browser still remembers the
         traveller — sign in again silently with the same name + number. */
      if (USER) USER.srvAt = 0;
      const ok = await ensureCustomerSession(USER.name, USER.phone, USER.country || '');
      if (!ok) {
        /* no server session and no way back without the code (the office
           may have closed the no-code door): say so on the page */
        const wasNeed = MY_NEEDS_OTP;
        MY_NEEDS_OTP = true; _myBkAt = Date.now();
        if (USER && USER.verified) setUser(Object.assign({}, USER, { verified: false, otpVerified: false }));
        return wasNeed !== true;
      }
      d = await shgApi.get(q);
    }
    _myBkAt = Date.now();
    let changed = false;
    /* 8 Oct 2026: an unverified (name + mobile) session gets ONLY the tickets
       this browser booked, plus needsOtp — a thinner list than this device
       may already hold. Merging only ever adds or refreshes, so a fuller
       local copy is never replaced by the thinner one; the page shows the
       "verify on WhatsApp" banner instead. */
    const wasNeed = MY_NEEDS_OTP;
    MY_NEEDS_OTP = !!d.needsOtp;
    if (wasNeed !== MY_NEEDS_OTP) changed = true;
    if (typeof d.verified === 'boolean' && USER && !!USER.verified !== d.verified) {
      setUser(Object.assign({}, USER, { verified: d.verified, otpVerified: d.verified }));
      changed = true;
    }
    (d.bookings || []).forEach(sb => {
      const b = bookingFromServer(sb, d.phone || USER.phone);
      /* bank1 (30 Nov 2026): the server's pay box (due / being checked / paid, the Pay link, bank account) */
      if (sb.pay !== undefined) b.pay = sb.pay || null;
      if (USER && USER.phone) b.acct = digits(USER.phone);
      const at = DB.bookings.findIndex(x => x && x.id === b.id);
      if (at < 0) { DB.bookings.push(b); changed = true; return; }
      const cur = DB.bookings[at];
      const pay = Object.assign({}, cur.payment || {}, {
        status: b.payment.status || (cur.payment || {}).status,
        method: b.payment.method || (cur.payment || {}).method,
        reason: b.payment.reason
      });
      const next = Object.assign({}, cur, { status: b.status, total: b.total, codFlag: b.codFlag, acct: b.acct || cur.acct || '',
        ticketNumber: b.ticketNumber || cur.ticketNumber || '', payment: pay,
        trackUrl: b.trackUrl || cur.trackUrl || null,
        paidAmount: b.paidAmount,
        pay: b.pay !== undefined ? b.pay : (cur.pay || null),
        dlKey: b.dlKey || cur.dlKey || '', verifyUrl: b.verifyUrl || cur.verifyUrl || null,
        delayMin: b.delayMin, delayNote: b.delayNote, tripStatus: b.tripStatus, arrived: b.arrived,
        canRate: b.canRate, refund: b.refund, ticketPage: b.ticketPage || cur.ticketPage || '', advance: b.advance,
        live_status: b.live_status || cur.live_status || null,
        contact: Object.assign({}, cur.contact || {}, b.contact && b.contact.cc ? { cc: b.contact.cc } : {}),
        createdAt: cur.createdAt || b.createdAt });
      /* the live pill's minutes tick: compare without it, so it alone never redraws */
      const cmp = (o) => JSON.stringify(Object.assign({}, o, { live_status: o.live_status ? o.live_status.key : null }));
      if (cmp(next) !== cmp(cur)) changed = true;
      DB.bookings[at] = next;
    });
    if (changed || (d.bookings || []).length) persist('bookings');
    return changed;
  } catch (e) {
    return false;
  } finally {
    _myBkBusy = false;
  }
}

/* Shared pending/confirmed/cancelled/rejected badge markup (was independently duplicated
   here and in renderAdminBookings). Labels are passed in, not hardcoded here, because the
   two call sites deliberately differ: customer-facing myBookingCard is trilingual via t(),
   while the Admin panel stays English-only by design — see project conventions. */
function bookingStatusBadge(status, labels) {
  const cls = status === 'pending' ? 'pend' : status === 'confirmed' ? 'ok' : status === 'cancelled' ? '' : 'bad';
  const text = status === 'pending' ? labels.pending : status === 'confirmed' ? labels.confirmed : status === 'cancelled' ? labels.cancelled : labels.rejected;
  return '<span class="badge' + (cls ? ' ' + cls : '') + '">' + text + '</span>';
}

/* Live-status pill styles for My Bookings — one-time injection, keyed by
   id so it stays idempotent no matter how many cards render. Kept inline
   in this JS file so no other file has to change to pick up the pill. */
(function ensureLivePillCss() {
  if (typeof document === 'undefined' || document.getElementById('live-pill-css')) return;
  const s = document.createElement('style');
  s.id = 'live-pill-css';
  s.textContent =
      '.live-pill{display:inline-block;padding:2px 9px;border-radius:999px;'
    +   'font-size:11px;font-weight:700;letter-spacing:.02em;margin-left:6px;'
    +   'vertical-align:middle;line-height:1.4}'
    + '.live-pill.upcoming{background:var(--blue-50,#e6efff);color:var(--blue-800,#1f4bb8);border:1px solid var(--blue-100,#cddaf5)}'
    + '.live-pill.departing{background:var(--orange-100,#fff2e0);color:var(--orange-600,#a35700);border:1px solid var(--orange-100,#f8dcb0)}'
    + '.live-pill.departed{background:var(--bg,#f0f0f2);color:var(--muted,#666);border:1px solid var(--line,#dcdce2)}'
    /* 8 Oct 2026: the server's own colour wins (Departed is red since the
       pickup-time fix), and a trip the office cancelled is always red. */
    + '.live-pill.c-red,.live-pill.trip_cancelled{background:var(--danger-soft,#FBE3E3);color:var(--danger,#B42525);border:1px solid var(--danger,#B42525)}'
    + '.live-pill.c-orange{background:var(--warning-soft,#FFF4D6);color:var(--warning,#8A5A00);border:1px solid var(--warning,#8A5A00)}';
  (document.head || document.documentElement).appendChild(s);
})();

/* bank1 (30 Nov 2026): the pay box on a My Tickets card - from the server's b.pay
   (shg_customer_pay_state): a status chip (बाँकी / जाँच हुँदैछ / भुक्तानी भयो), what is due
   (रू for a Nepal sale), the Pay button (SmartPay / pay.php / the ticket), "seen in bank"
   and the company bank account when one is set up. Display only - the office verifies. */
(function ensureMyPayCss() {
  if (typeof document === 'undefined' || document.getElementById('mypay-css')) return;
  const s = document.createElement('style');
  s.id = 'mypay-css';
  s.textContent =
      '.mybk-pay{display:flex;flex-wrap:wrap;gap:6px 8px;align-items:center;margin:8px 0;font-size:13px;min-width:0}'
    + '.mybk-pay b{font-variant-numeric:tabular-nums}.mybk-pay .btn{min-height:40px}'
    + '.mybk-pay small{flex:1 1 100%;color:var(--muted,#666)}'
    + '.mybk-pay details{flex:1 1 100%;min-width:0}.mybk-pay dl{display:grid;grid-template-columns:auto 1fr;gap:2px 10px;margin:6px 0 0}'
    + '.mybk-pay dt{color:var(--muted,#666)}.mybk-pay dd{margin:0;overflow-wrap:anywhere;font-family:var(--f-code,monospace)}';
  (document.head || document.documentElement).appendChild(s);
})();
function myPayBox(b) {
  const p = b && b.pay;
  if (!p || !p.state) return '';
  const cls = p.state === 'paid' ? 'ok' : (p.state === 'checking' ? 'pend' : 'bad');
  const safeUrl = (u) => (typeof u === 'string' && /^(\/(?!\/)|#\/)/.test(u)) ? u : '';
  let h = '<div class="mybk-pay" data-mypay="' + esc(p.state) + '"><span class="badge ' + cls + '">' + esc(p.label || '') + '</span>';
  if (p.state !== 'paid' && p.dueLabel) h += '<b>' + esc(p.dueLabel) + '</b>';
  const url = safeUrl(p.url);
  if (url && (p.state === 'due' || p.state === 'rejected')) h += '<a class="btn btn-orange btn-sm" href="' + esc(url) + '">' + esc(p.btn || 'Pay') + '</a>';
  if (p.bankSeen) h += '<small>🏦 बैंकमा देखियो, अफिसले जाँच्दैछ · the bank shows it, the office is confirming</small>';
  if (p.state !== 'paid' && Array.isArray(p.bank) && p.bank.length) {
    h += '<details><summary>🏛️ बैंक ट्रान्सफर · Bank transfer</summary><dl>'
      + p.bank.map(r => '<dt>' + esc(String((r && r[0]) || '')) + '</dt><dd>' + esc(String((r && r[1]) || '')) + '</dd>').join('')
      + '</dl><small>' + esc(p.remarks || '') + '</small></details>';
  }
  return h + '</div>';
}
window.myPayBox = myPayBox;

function myBookingCard(b) {
  const r = routeById(b.routeId) || {};
  /* V5: a COD/offline booking is "pending" until staff phone-confirm it — show
     a distinct "awaiting call" badge instead of the generic verification one. */
  const isCodPending = b.status === 'pending' && (b.codFlag || (b.payment && b.payment.method === 'cod'));
  const stBadge = isCodPending
    ? '<span class="badge pend">📞 Awaiting call · पुष्टि बाँकी</span>'
    : bookingStatusBadge(b.status, { pending: t('stPendT'), confirmed: t('stConfT'), cancelled: t('stCancT'), rejected: t('stRejT') });
  /* Server-computed live-trip pill (Ticket::liveStatus → api/track.php).
     Local-only bookings that never round-tripped through the server simply
     don't have b.live_status — fallback: render nothing. */
  const live = b && b.live_status;
  const liveCls = live && live.key ? String(live.key).replace(/[^a-z_]/g, '') : '';
  const liveCol = live && live.color ? String(live.color).replace(/[^a-z]/g, '') : '';
  const livePill = (live && live.key && live.label)
    ? '<span class="live-pill ' + liveCls + (liveCol ? ' c-' + liveCol : '') + '" title="' + esc(live.description || '') + '">' + esc(live.label) + '</span>'
    : '';
  const tripCx = b.tripStatus === 'cancelled' || liveCls === 'trip_cancelled';
  /* ONE track button (D6-10): this passenger's own keyed tracker (trackUrl,
     k = track token) — the same door as the bottom bar's TRACK, never the
     anonymous map. Without a key yet, the Trip Companion. */
  const trackHref = b.trackUrl ? String(b.trackUrl) : '#/trip/' + b.id;
  return `<div class="mybk-card">
    <div class="mybk-head">
      <b style="font-family:var(--f-code)">${esc(b.id)}</b>
      ${b.ret ? '<span class="chip orange">⇄</span>' : ''}
      ${stBadge}
      ${livePill}
      ${(function () { try { return window.SHGBorder ? window.SHGBorder.badge(b) : ''; } catch (e) { return ''; } })()}
      <small>${fmtDate(b.date)}</small>
    </div>
    <div class="mybk-route">${esc(parseBP(b.boarding).name || r.from || '?')} <em>→</em> ${esc(parseBP(b.drop).name || r.to || '?')} · ${seatLabelJoin(b.seats, r.type, b.bookingType)} · <b>${inr(b.total)}</b>${b.agentCode ? ' · <span style="font-family:var(--f-code);font-size:12px;color:var(--orange-800,#7a3d00)">🏷️ ' + esc(b.agentCode) + '</span>' : ''}</div>
    ${myPayBox(b)}
    ${typeof refundBox === 'function' ? refundBox(b) : ''}
    <div class="mybk-actions">
      <a class="btn btn-blue btn-sm" href="#/ticket/${esc(b.id)}">🎫 ${t('st5')}</a>
      ${b.status === 'confirmed' ? '<button class="btn btn-ghost btn-sm" type="button" data-mypdf="' + esc(b.id) + '">' + t('btnPdf') + '</button>' : ''}
      ${b.status === 'confirmed' && !tripCx ? '<a class="btn btn-ghost btn-sm" href="' + esc(trackHref) + '">' + esc(t('myTrackOne')) + '</a>' : ''}
      ${b.status === 'confirmed' ? '<button class="btn btn-ghost btn-sm" type="button" data-mywa="' + esc(b.id) + '">🟢 WhatsApp</button>' : ''}
      <button class="btn btn-orange btn-sm" type="button" data-myrebook="${esc(b.id)}">${t('btnRebook')}</button>
      ${typeof moveDateBtn === 'function' ? moveDateBtn(b, ' btn-sm') : ''}
      ${canCancel(b) ? '<button class="btn btn-danger-ghost btn-sm" type="button" data-mycancel="' + esc(b.id) + '">' + t('btnCancel') + '</button>' : ''}
      ${b.status === 'confirmed' && !tripCx && b.trackUrl && typeof famShareBtn === 'function' && typeof famShareOn === 'function' && famShareOn() ? famShareBtn(b.trackUrl) : ''}
    </div>
    ${(b.status === 'pending' || b.status === 'confirmed') && depTimestamp(b) > Date.now() && !tripCx ? distanceWidgetHTML(b) : ''}
  </div>`;
}

/* Sign-out on a shared phone (8 Oct 2026, D4-11): the next person must not
   find the previous traveller's tickets, saved passengers (with the ID
   number) or contact pre-filled. Removes every ticket that came from the
   server or belongs to the signed-out number, the remembered travellers, the
   saved contact, any half-typed checkout and the local loyalty record. A
   never-signed-in guest's own tickets on their own phone are untouched. */
function shgSignOutPurge() {
  try {
    const was = USER && USER.phone ? digits(USER.phone) : '';
    DB.bookings = (DB.bookings || []).filter(b => !(b && (b.fromServer || (was && (digits(b.contact && b.contact.phone) === was || b.acct === was)))));
    persist('bookings');
    if (was && Array.isArray(DB.users)) { DB.users = DB.users.filter(u => !(u && digits(u.phone) === was)); persist('users'); }
  } catch (e) {}
  try { if (typeof PaxMemory !== 'undefined') PaxMemory.clear(); } catch (e) {}
  try { localStorage.removeItem('shg_cust_contact'); } catch (e) {}
  try { if (typeof CheckoutDraft !== 'undefined' && CheckoutDraft.clearAll) CheckoutDraft.clearAll(); } catch (e) {}
}
window.shgSignOutPurge = shgSignOutPurge;
/* '#/my' or '#/my?pnr=…' (an older keyless ticket link, D4-13) */
function isMyHash(h) { h = h === undefined ? (location.hash || '') : h; return h === '#/my' || h.indexOf('#/my?') === 0; }
let _myPrefilled = '';
function renderMyBookings() {
  const box = $('#myBody');
  /* One account, many tickets: ask the server for this number's bookings
     and redraw once if anything new arrived (throttled inside). */
  if (USER && typeof refreshMyBookingsFromServer === 'function') {
    refreshMyBookingsFromServer().then(ch => { if (ch && isMyHash()) renderMyBookings(); });
  }
  /* Visible labels above both boxes (D2-07): the placeholder vanishes the
     moment typing starts, so an elderly passenger forgot what the box was. */
  const trackCard = `
    <div class="c-card" style="margin-top:18px">
      <b style="font-family:var(--f-display);font-size:17px">🔎 ${t('myTrackT')}</b>
      <p style="font-size:13.5px;color:var(--muted);margin:6px 0 14px">${t('myTrackP')}</p>
      <div class="trk-fields" style="display:flex;gap:10px;flex-wrap:wrap;align-items:flex-end">
        <div class="trk-f" style="flex:1;min-width:160px"><label class="trk-lbl" for="trackId">${esc(t('trkPnrLbl'))}</label>
        <input id="trackId" placeholder="SHG-2026-XXXXX" autocomplete="off" spellcheck="false" style="width:100%;padding:12px 14px;border:1.5px solid var(--line);border-radius:12px;background:var(--bg,#FBFCFE);font-family:var(--f-code);text-transform:uppercase"></div>
        <div class="trk-f" style="flex:1;min-width:160px"><label class="trk-lbl" for="trackPhone">${esc(t('trkPhoneLbl'))}</label>
        <input id="trackPhone" inputmode="tel" autocomplete="tel" placeholder="${esc(t('trkPhone'))}" value="${esc(USER ? USER.phone : '')}" style="width:100%;padding:12px 14px;border:1.5px solid var(--line);border-radius:12px;background:var(--bg,#FBFCFE)"></div>
        <button class="btn btn-blue" type="button" id="trackBtn">${t('myTrackBtn')}</button>
      </div>
      <div id="trackMsg" role="status" style="font-size:12.5px;color:var(--bad);margin-top:8px"></div>
    </div>`;
  {
    const uPhone = USER ? USER.phone : '';
    const mine = uPhone
      ? DB.bookings.filter(isMyBooking).sort((a, b2) => b2.createdAt - a.createdAt)
      : DB.bookings.slice().sort((a, b2) => b2.createdAt - a.createdAt);
    const shown = mine.filter(function (b) { return myTabMatch(b, MY_TAB); });
    const trips = uPhone ? tripsForPhone(uPhone) : DB.bookings.length;
    /* A name + mobile session sees only this browser's own tickets from the
       server: say so, and offer the WhatsApp code that unlocks the rest. */
    const needOtp = !!(USER && (MY_NEEDS_OTP === true || (MY_NEEDS_OTP === null && !USER.verified)));
    let loyaltyCard = '';
    if (uPhone) {
      /* points = the SERVER balance (USER.points from api/otp.php, 0 until
         the code proved the number — D4-04); the history list stays local */
      const u = Object.assign({}, ensureUser(uPhone), { loyaltyPoints: Math.max(0, Math.floor(Number(USER.points) || 0)) });
      const ti = tierFor(u.loyaltyPoints || 0);
      const histRows = (u.loyaltyHistory || []).slice(0, 8).map(h =>
        '<div class="sum-row"><span>' + new Date(h.date).toLocaleDateString('en-IN', { day: 'numeric', month: 'short' }) + ' · ' + esc(h.reason) + '</span><b style="color:' + (h.change > 0 ? 'var(--ok)' : 'var(--bad)') + '">' + (h.change > 0 ? '+' : '') + h.change + '</b></div>').join('');
      loyaltyCard = `
        <div class="c-card loy-card" style="margin-bottom:16px">
          <div class="loy-head">
            <div><small>${t('loyTitle')}</small><b class="loy-n">${(u.loyaltyPoints || 0).toLocaleString('en-IN')} <span>${t('loyPts')}</span></b></div>
            <span class="loy-tier">${ti.tier.icon} ${esc(ti.tier.name)}${ti.tier.discountPct ? ' · −' + ti.tier.discountPct + '%' : ''}</span>
          </div>
          ${ti.next ? '<div class="loy-bar"><i style="width:' + Math.min(100, Math.round(((u.loyaltyPoints || 0) - ti.tier.min) / Math.max(1, ti.next.min - ti.tier.min) * 100)) + '%"></i></div><small style="color:var(--muted)">' + tf('loyNextTier', { n: ti.next.min - (u.loyaltyPoints || 0), t: ti.next.icon + ' ' + ti.next.name }) + '</small>' : ''}
          ${histRows ? '<details style="margin-top:10px"><summary style="cursor:pointer;font-size:13px;font-weight:700">' + t('loyHistT') + '</summary>' + histRows + '</details>' : ''}
        </div>`;
    }
    box.innerHTML = `
      ${uPhone ? profileCardHTML() : ''}
      <div class="my-hello">
        <div>
          <b>${uPhone ? t('myHello') + ' +' + ((USER && USER.country === 'NP') ? '977' : '91') + ' ' + esc(uPhone) : '🎫 All Bookings'}</b>
          ${trips ? '<small>⭐ ' + tf('myTripsN', { n: trips }) + '</small>' : ''}
        </div>
        ${uPhone ? '' : '<button class="btn btn-orange btn-sm" type="button" id="mySignInBtn">👤 ' + t('lgTitle') + '</button>'}
      </div>
      ${needOtp ? '<div class="my-otp-banner" role="status"><div><b>🔐 ' + esc(t('myNeedsOtp')) + '</b><small>' + esc(t('myNeedsOtpP')) + '</small></div>'
        + '<button class="btn btn-orange btn-sm" type="button" id="myVerifyBtn">' + esc(t('myVerifyBtn')) + '</button></div>' : ''}
      ${loyaltyCard}
      ${mine.length ? myTabBar({
          all:       mine.length,
          upcoming:  mine.filter(x => myTabMatch(x, 'upcoming')).length,
          completed: mine.filter(x => myTabMatch(x, 'completed')).length,
          cancelled: mine.filter(x => myTabMatch(x, 'cancelled')).length
        }) : ''}
      ${mine.length
        ? (shown.length
            ? shown.map(myBookingCard).join('')
            : '<div class="empty-state"><div class="big">🗂️</div><p>' + t('tabEmpty') + '</p></div>')
        : '<div class="empty-state"><div class="big">🎫</div><p>' + t('myNone') + '</p></div>'}
      ${trackCard}`;
    /* Sign out ends the SERVER session too (6 Sep 2026): a shared phone must
       not keep booking against the previous passenger's number after the
       app has "forgotten" them locally. Same door as the Quick Ticket card's
       "Not you?". */
    if ($('#myLogoutBtn')) $('#myLogoutBtn').onclick = () => { shgSignOutPurge(); setUser(null); _whoOthers = null; MY_NEEDS_OTP = null; shgApi.post('/otp.php', { action: 'logout' }).catch(() => {}); renderMyBookings(); };
    if ($('#lgEditBtn')) $('#lgEditBtn').onclick = openProfileEdit;
    if ($('#lgVerifyBtn')) $('#lgVerifyBtn').onclick = () => openLoginModal();
    if ($('#myVerifyBtn')) $('#myVerifyBtn').onclick = () => openLoginModal();
    if ($('#mySignInBtn')) $('#mySignInBtn').onclick = () => openLoginModal();
    box.querySelectorAll('[data-mytab]').forEach(function (btn) {
      btn.addEventListener('click', function () {
        MY_TAB = btn.getAttribute('data-mytab');
        renderMyBookings();
      });
    });
  }
  const tb = $('#trackBtn');
  if (tb) tb.onclick = async () => {
    const raw = ($('#trackId').value || '').trim().toUpperCase();
    if (!raw) return;
    const pnr = raw.indexOf('SHG-') === 0 ? raw : 'SHG-' + raw;
    const phone = digits(($('#trackPhone') && $('#trackPhone').value) || '');
    const msg = $('#trackMsg');
    if (msg) msg.textContent = '';

    // Already in this browser — nothing to fetch, just open it.
    if (DB.bookings.some(b => b && b.id === pnr)) { location.hash = '#/ticket/' + pnr; return; }

    if (!phone) { if (msg) msg.textContent = t('trkNeedPhone'); return; }

    const label = tb.textContent;
    tb.disabled = true; tb.textContent = t('trkBusy');
    try {
      await recoverBooking(pnr, phone);
      location.hash = '#/ticket/' + pnr;
    } catch (e) {
      if (msg) msg.textContent = (e && e.message) || t('trkNotFound');
    } finally {
      tb.disabled = false; tb.textContent = label;
    }
  };
  /* An older keyless ticket link lands on '#/my?pnr=SHG-…' (download-ticket.php,
     D4-13): put the PNR in the box, say what is needed and focus the phone. */
  try {
    const h = location.hash || '';
    const qs = h.indexOf('#/my?') === 0 ? new URLSearchParams(h.split('?')[1] || '') : null;
    const pnr = qs ? String(qs.get('pnr') || '').toUpperCase() : '';
    if (pnr && /^SHG-[A-Z0-9-]{4,30}$/.test(pnr)) {
      /* the box is redrawn by every refresh: refill it each time, but take
         the focus only once per link */
      const ti = $('#trackId'), tp = $('#trackPhone'), tm = $('#trackMsg');
      if (ti && !ti.value) ti.value = pnr;
      if (tm && !tm.textContent) { tm.textContent = t('trkNeedPhone'); tm.style.color = 'var(--ink-2, inherit)'; }
      if (_myPrefilled !== pnr) {
        _myPrefilled = pnr;
        if (tp) { try { tp.focus({ preventScroll: true }); tp.scrollIntoView({ block: 'center' }); } catch (e) { try { tp.focus(); } catch (e2) {} } }
      }
    }
  } catch (e) {}
  box.onclick = (e) => {
    const pdf = e.target.closest('[data-mypdf]');
    if (pdf) { const b = DB.bookings.find(x => x.id === pdf.getAttribute('data-mypdf')); if (b) downloadTicketPDF(b); return; }
    const wa = e.target.closest('[data-mywa]');
    if (wa) { waShare(wa.getAttribute('data-mywa')); return; }
    const cx = e.target.closest('[data-mycancel]');
    if (cx) { openCancelModal(cx.getAttribute('data-mycancel')); return; }
    const rb = e.target.closest('[data-myrebook]');
    if (rb) { rebookFrom(rb.getAttribute('data-myrebook')); return; }
  };
}

/* ================================================================
   [JS] 10c. WAITLIST — join from sold-out coaches; admin promotes
   the next person manually when a cancellation frees seats.
================================================================ */
function openWaitlistModal(routeId, date) {
  const r = routeById(routeId); if (!r) return;
  openModal(`
    <h3 class="m-title">📋 ${t('wlTitle')}</h3>
    <p class="m-sub">${esc(r.from + ' → ' + r.to)} · ${fmtDate(date)}</p>
    <p style="font-size:13px;color:var(--muted);margin-bottom:14px">${t('wlP')}</p>
    <div class="field"><label>${t('lblName')}</label><input id="wlName"><div class="err">${t('errName')}</div></div>
    <div class="form-2col">
      <div class="field"><label>${t('lblPhone')}</label><input id="wlPhone" inputmode="numeric" maxlength="10"><div class="err">${t('errPhone')}</div></div>
      <div class="field"><label>${t('wlSeatsN')}</label><select id="wlSeats">${[1,2,3,4,5,6].map(n => '<option>' + n + '</option>').join('')}</select></div>
    </div>
    <div class="m-actions"><button class="btn btn-orange" type="button" id="wlJoinBtn" style="width:100%">${t('wlJoin')}</button></div>`);
  $('#wlJoinBtn').onclick = () => {
    const name = $('#wlName').value.trim(), phone = digits($('#wlPhone').value);
    const nOk = name.length >= 2, pOk = /^\d{10}$/.test(phone);
    $('#wlName').closest('.field').classList.toggle('invalid', !nOk);
    $('#wlPhone').closest('.field').classList.toggle('invalid', !pOk);
    if (!nOk || !pOk) return;
    DB.waitlist.unshift({
      id: 'W' + Date.now(), routeId: routeId, date: date,
      name: name, phone: phone, seats: parseInt($('#wlSeats').value, 10) || 1,
      at: Date.now(), status: 'waiting'
    });
    persist('waitlist');
    closeModal();
    toast(t('wlOk'));
  };
}
/* A cancellation frees seats → flag the next waiting person for admin. */
function promoteWaitlist(routeId, date) {
  const w = (DB.waitlist || []).filter(x => x.status === 'waiting' && x.routeId === routeId && x.date === date)
    .sort((a, b) => a.at - b.at)[0];
  if (!w) return;
  w.status = 'notify';
  persist('waitlist');
}
/* Modal overlay close (backdrop / ✕) */
document.addEventListener('click', (e) => {
  if (e.target.id === 'shgModal' || e.target.closest('.m-close')) closeModal();
});
document.addEventListener('keydown', (e) => { if (e.key === 'Escape') closeModal(); });

/* ---------------------------------------------------------------------
   NO SIGN-IN SHEET ON OPEN (30 Oct 2026, owner: "customer portal lai login
   chahidaina jasto" - the home page is the booking card only). The 7 Oct
   "first open = the login sheet" (shgFirstOpenLogin, asked once per browser,
   switch btn_login_popup_on) is gone: the sheet opens only when the visitor
   asks - the header / menu 👤 (#navUserBtn, #mmUserBtn above), My Tickets
   (#mySignInBtn / #myVerifyBtn), a cancellation or "save to my account" in
   checkout - and a booking never needs it (SmartBook books as a guest and
   remembers the name + mobile on this phone).
   ------------------------------------------------------------------- */

/* otp2 (1 Dec 2026): back from "Continue with Facebook" (?fb=ok / err / off). The
   server keeps only the NAME in this session; the sheet greets with it and asks the
   number - the code still proves who it is (the name fills an empty account name). */
(function () {
  let q;
  try { q = new URLSearchParams(location.search); } catch (e) { return; }
  const fb = q.get('fb');
  if (!fb) return;
  q.delete('fb');
  try { history.replaceState(history.state, '', location.pathname + (q.toString() ? '?' + q.toString() : '') + location.hash); } catch (e) {}
  const run = async () => {
    if (fb !== 'ok') { try { toast(t(fb === 'off' ? 'lg2FbOff' : 'lg2FbErr')); } catch (e) {} return; }
    let nm = '';
    try { const r = await shgApi.get('/fb-login.php?action=name'); nm = String((r && r.name) || '').slice(0, 80); } catch (e) {}
    if (!nm) { try { toast(t('lg2FbErr')); } catch (e) {} return; }
    try { openLoginModal({ fbName: nm }); } catch (e) {}
  };
  if (document.readyState === 'complete') setTimeout(run, 600); else window.addEventListener('load', () => setTimeout(run, 600));
})();
