
/* ================================================================
   [JS] 9. CHECKOUT — passenger form (live validation), fare
   breakdown, UPI / eSewa payment, payment proof, welcome-back.
================================================================ */
let PAY_METHOD = 'upi';

/* A selling staff session (index.php?counter=1, see 14-counter.js) sells to
   a DIFFERENT stranger every few minutes. The repeat-customer conveniences
   in this file — remembered contact, PaxMemory chips, "welcome back", the
   signed-in account's own name and phone — exist so one passenger never
   retypes their details; at a desk they carry the PREVIOUS passenger onto
   the next ticket (owner's report, 6 Sep 2026: "the app treats me like the
   passenger"). They are all off for staff; the customer app is unchanged. */
function isCounterSale() {
  return !!(window.SHG_BOOT && window.SHG_BOOT.staff && window.SHG_BOOT.staff.canSell);
}

/* The country the customer chose for their number ('NP'/'IN'), or '' when we
   are not sure. India and Nepal share 10-digit mobiles, so the server cannot
   read the country off the number — but it CAN fall back to the country on the
   account. So we send an explicit value ONLY when the picker is trusted (it was
   pre-set from a known account, or the customer touched it); otherwise '' lets
   the server use the account on file rather than a guessed default. */
function contactCountry() {
  var s = document.getElementById('cCountry');
  if (!s || s.dataset.trusted !== '1') return '';
  return s.value === '977' ? 'NP' : 'IN';
}

/* ── Voice input — adds a mic button to any text input (Web Speech API).
   Graceful degradation: the button never appears on unsupported browsers. ── */
function shgVoice(el) {
  var SR = window.SpeechRecognition || window.webkitSpeechRecognition;
  if (!SR || !el) return;
  var wrap = document.createElement('div');
  wrap.className = 'field-voice';
  el.parentNode.insertBefore(wrap, el);
  wrap.appendChild(el);
  var btn = document.createElement('button');
  btn.type = 'button';
  btn.className = 'mic-btn';
  btn.setAttribute('aria-label', t('micLbl'));
  btn.innerHTML = '<svg width="20" height="20" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.5" stroke-linecap="round" stroke-linejoin="round"><path d="M12 1a3 3 0 0 0-3 3v8a3 3 0 0 0 6 0V4a3 3 0 0 0-3-3z"/><path d="M19 10v2a7 7 0 0 1-14 0v-2"/><line x1="12" y1="19" x2="12" y2="23"/><line x1="8" y1="23" x2="16" y2="23"/></svg>';
  wrap.appendChild(btn);
  var active = null;
  btn.onclick = function() {
    if (active) { active.stop(); return; }
    var rec = new SR();
    rec.lang = 'hi-IN'; /* Hindi recogniser covers Nepali names too */
    rec.interimResults = false;
    rec.maxAlternatives = 1;
    active = rec;
    btn.classList.add('listening');
    btn.setAttribute('aria-label', t('micListening'));
    try { rec.start(); } catch(e) { toast(t('micNA')); active = null; btn.classList.remove('listening'); return; }
    rec.onresult = function(e) {
      el.value = e.results[0][0].transcript;
      el.dispatchEvent(new Event('input', {bubbles: true}));
      el.focus();
    };
    var done = function() { active = null; btn.classList.remove('listening'); btn.setAttribute('aria-label', t('micLbl')); };
    rec.onerror = done;
    rec.onend = done;
  };
}

/* A field's error is HEARD, not only painted red (8 Oct 2026, D2-07): the
   input says aria-invalid and points at its own .err line, so a screen
   reader names the problem instead of "edit text". */
function coAria(inp, ok) {
  if (!inp || !inp.setAttribute) return;
  inp.setAttribute('aria-invalid', ok ? 'false' : 'true');
  const f = inp.closest('.field');
  const err = f ? f.querySelector('.err') : null;
  if (err && !err.id && inp.id) err.id = inp.id + 'Err';
  if (!ok && err && err.id) inp.setAttribute('aria-describedby', err.id);
  else inp.removeAttribute('aria-describedby');
}
function liveField(el, testFn) {
  const f = el.closest('.field');
  const run = () => { const ok = !!testFn(); f.classList.toggle('invalid', !ok); coAria(el, ok); };
  el.addEventListener('input', run);
  el.addEventListener('blur', run);
}
function wireLiveValidation() {
  $$('.pax-row').forEach(row => {
    const n = $('.pxName', row), a = $('.pxAge', row);
    liveField(n, () => n.value.trim() === '' || n.value.trim().length >= 2);
    /* age and ID are optional (lean checkout) — an empty field must stay
       neutral here, or it turns red while submit happily accepts it */
    liveField(a, () => { if (a.value.trim() === '') return true; const v = parseInt(a.value, 10); return v >= 1 && v <= 99; });
  });
  const ph = $('#cPhone'), em = $('#cEmail'), idn = $('#idNum');
  /* The country's own mobile shape (D4-10): a 6xxxxxxxxx with +977 picked
     used to keep Continue dead while the box showed no red at all. The
     desk keeps its looser rule (walk-ins, international numbers). */
  liveField(ph, () => {
    const v = digits(ph.value);
    return isCounterSale() ? (v === '' || /^\d{8,15}$/.test(v)) : coPhoneShapeOk(v);
  });
  const ccSel = $('#cCountry');
  if (ccSel && !ccSel._shapeBound) {
    ccSel._shapeBound = true;
    ccSel.addEventListener('change', () => { const p = $('#cPhone'); if (p && digits(p.value)) p.dispatchEvent(new Event('blur')); });
  }
  liveField(em, () => !em.value.trim() || /^[^\s@]+@[^\s@]+\.[^\s@]+$/.test(em.value.trim()));
  liveField(idn, () => idn.value.trim() === '' || idn.value.trim().length >= 4);
  ph.addEventListener('input', checkWelcomeBack);
  ph.addEventListener('input', autoFillFromPhone);
}
/* What goes on the ticket when the passenger left the name box empty.
   The account holder's own name is used for the first berth when we have
   it — that is a real name, and it is the one the border desk will match
   against the ID they are carrying. The rest are numbered. */
function autoPaxName(index) {
  if (index === 0 && !isCounterSale()) {
    const mine = (typeof USER !== 'undefined' && USER && (USER.name || '').trim()) || '';
    if (mine.length >= 2) return mine;
  }
  return t('paxAuto') + ' ' + (index + 1);
}

function checkWelcomeBack() {
  const box = $('#wbNote'); if (!box) return;
  if (isCounterSale()) { box.classList.add('hide'); return; }
  const p = digits($('#cPhone').value);
  if (p.length === 10) {
    const n = tripsForPhone(p);
    if (n >= CONFIG.booking.loyaltyTrips) {
      box.classList.remove('hide');
      $('#wbText').innerHTML = tf('wbText', { n: n + 1 });
      return;
    }
  }
  box.classList.add('hide');
}

/* Auto-fill passenger name from PaxMemory when a known phone is entered */
/* 13 Nov 2026 (mg13, owner: "full form ma naam, female / male, umer automatic"):
   a staff sale has no PaxMemory (every sale starts blank), so the typed mobile
   is looked up on the server instead — SmartBook::who, staff only. The last
   ticket's party fills the rows that are still EMPTY; a typed box is kept. */
let whoTimer = 0;
function staffFillFromPhone() {
  clearTimeout(whoTimer);
  const p = digits(($('#cPhone') || {}).value || '');
  if (p.length !== 10) return;
  if (typeof shgApi === 'undefined' || !shgApi || typeof shgApi.post !== 'function') return;
  whoTimer = setTimeout(() => {
    shgApi.post('/smartbook.php', { action: 'who', phone: p, mode: 'counter' }).then(r => {
      if (!r || !r.found || !r.people || digits(($('#cPhone') || {}).value || '') !== p) return;
      const rows = $$('#paxRows .pax-row');
      let filled = 0;
      rows.forEach((row, i) => {
        const person = r.people[i], n = $('.pxName', row);
        if (!person || !n || n.value.trim()) return;
        if (!person.name && !person.gender && !person.age) return;
        fillPaxRow(row, person);
        filled++;
      });
      if (filled && typeof toast === 'function') toast('🤖 ' + tf('coWhoFilled', { n: r.name || p, c: r.trips }));
    }).catch(() => {});
  }, 350);
}

function autoFillFromPhone() {
  if (isCounterSale()) { staffFillFromPhone(); return; }
  const rec = PaxMemory.read();
  if (!rec) return;
  const p = digits($('#cPhone').value);
  if (p.length !== 10 || p !== digits(rec.phone || '')) return;
  /* Only fill if the first passenger name is still empty */
  const rows = $$('#paxRows .pax-row');
  if (!rows.length) return;
  const firstName = $('.pxName', rows[0]);
  if (firstName && !firstName.value.trim() && rec.people && rec.people[0]) {
    fillPaxRow(rows[0], rec.people[0]);
  }
  /* Also fill contact fields */
  const setIfBlank = (sel, val) => { const el = $(sel); if (el && !el.value && val) el.value = val; };
  setIfBlank('#cEmail', rec.email);
  setIfBlank('#idNum', rec.idNum);
  const idT = $('#idType');
  if (idT && rec.idType && $$('option', idT).some(o => o.value === rec.idType)) idT.value = rec.idType;
}

/* ── §1 two-step checkout ─────────────────────────────────────────
   Step 1 = passenger + contact details, Step 2 = payment. Both feed the
   SAME submitBooking() payload — this is a UI/state split, not a new model.
   validateCheckoutDetails() is the single details validator, shared by the
   "Continue to Payment" gate and the final submit, so they never drift. */
/* 23 Sep 2026 (UI v3 brief §7, ported 24 Sep): a customer's number must look
   like a real mobile for the country picked - India +91 starts 6-9, Nepal +977
   starts 9 (96/97/98 today) - not merely be ten digits. Staff counters keep
   their looser rule (walk-ins, international numbers). */
/* One shape rule for every customer phone box (8 Oct 2026, D4-15): the
   checkout, the sign-in sheet (08-signin.js) and anything else that knows
   which country was picked ('91' / '977'). */
function phoneShapeOk(phv, cc) {
  if (!/^\d{10}$/.test(phv)) return false;
  return cc === '977' ? /^9[6-9]/.test(phv) : /^[6-9]/.test(phv);
}
function coPhoneShapeOk(phv) {
  if (!/^\d{10}$/.test(phv)) return false;
  const cc = ($('#cCountry') && $('#cCountry').value) || '91';
  return cc === '977' ? /^9[6-9]/.test(phv) : /^[6-9]/.test(phv);
}

function validateCheckoutDetails() {
  let ok = true;
  const passengers = $$('.pax-row').map((row, i) => {
    const nameF = $('.pxName', row), ageF = $('.pxAge', row);
    const name = nameF.value.trim(), ageRaw = ageF.value.trim(), age = parseInt(ageRaw, 10);
    /* Names are OPTIONAL. Typing four names is the slowest part of a group
       booking and the counter can add them later, so a blank box is
       accepted and auto-filled instead of blocking the sale. A name that IS
       typed still has to be a real one — a single stray letter is a slip,
       not an intention, and would print on the ticket. */
    /* 4 Sep 2026: the LEAD name is required — it is the sign-in name and the
       name that prints on the ticket. Extra seats in a group stay optional
       (they mirror the lead). */
    const nOk = i === 0 ? name.length >= 2 : (name === '' || name.length >= 2);
    /* lean checkout: age optional — blank ok; if given must be 1–99 */
    const aOk = ageRaw === '' || (age >= 1 && age <= 99);
    nameF.closest('.field').classList.toggle('invalid', !nOk);
    ageF.closest('.field').classList.toggle('invalid', !aOk);
    coAria(nameF, nOk); coAria(ageF, aOk);
    if (!nOk || !aOk) ok = false;
    return { seat: row.getAttribute('data-seat'), name: name || autoPaxName(i), age: ageRaw === '' ? 0 : (age || 0), gender: $('.pxGender', row).value };
  });
  /* Group booking (Task 6): one name + one gender for the whole party. The
     lead passenger's resolved values are applied to every seat, so the ticket
     reads "Name · N passengers" and the shared-cabin lock sees one gender. */
  /* Unless "Different names per seat" is on (Flow.paxIndividual, 17 Sep
     2026) — then every row is its own passenger and nothing is mirrored. */
  if (!Flow.paxIndividual && passengers.length > 1 && $('#paxRows .grp-extra')) {
    const gName = passengers[0].name, gGender = passengers[0].gender;
    passengers.forEach(p => { p.name = gName; p.gender = gGender; });
  }
  /* Name the failures (5 Sep 2026): "check the highlighted fields" told a
     hurried counter nothing — collect human labels so the toast can say
     WHICH field is wrong even when it sits above the fold. */
  const fails = [];
  $$('.pax-row').forEach((row, i) => {
    if (row.querySelector('.field.invalid .pxName')) fails.push('नाम / Name');
    if (row.querySelector('.field.invalid .pxAge')) fails.push('उमेर / Age');
  });
  const phone = $('#cPhone'), email = $('#cEmail'), idNum = $('#idNum');
  const phoneVal = digits(phone.value);
  /* Counter sale (5 Sep 2026): a walk-in may have NO phone (the server
     stores its placeholder for staff sales) and a Nepali passenger's
     number with +977 is 12-13 digits — both were failing the strict
     10-digit rule and blocking the desk with "check the highlighted
     fields". Customers online keep the strict Indian-mobile rule. */
  const ctrSell = !!(window.SHG_BOOT && window.SHG_BOOT.staff && window.SHG_BOOT.staff.canSell);
  const pOk = ctrSell ? (phoneVal === '' || /^\d{8,15}$/.test(phoneVal)) : coPhoneShapeOk(phoneVal);
  const eOk = !email.value.trim() || /^[^\s@]+@[^\s@]+\.[^\s@]+$/.test(email.value.trim());
  const iOk = idNum.value.trim() === '' || idNum.value.trim().length >= 4;
  phone.closest('.field').classList.toggle('invalid', !pOk);
  email.closest('.field').classList.toggle('invalid', !eOk);
  idNum.closest('.field').classList.toggle('invalid', !iOk);
  coAria(phone, pOk); coAria(email, eOk); coAria(idNum, iOk);
  if (!pOk) fails.push('मोबाइल / Mobile');
  if (!eOk) fails.push('इमेल / Email');
  if (!iOk) fails.push('ID');
  if (!pOk || !eOk || !iOk) ok = false;

  let blocked = false;
  const blk = (DB.settings && DB.settings.blacklist) || [];
  if (pOk && blk.indexOf(phoneVal) >= 0) { phone.closest('.field').classList.add('invalid'); blocked = true; ok = false; }

  /* T&C (5 Sep 2026): the tick is the CUSTOMER's electronic signature.
     At a staff counter the desk paperwork covers it, so the requirement is
     dropped ENTIRELY for a selling session — not merely auto-ticked, which
     depended on decorate-timing and could resurrect as an invisible
     "highlighted field" (owner: the toast kept naming T&C). The box is also
     force-ticked + hidden by 14-counter, but this is the real gate. */
  const tncEl = $('#agreeTnc');
  const tnc = ctrSell ? true : (tncEl && tncEl.checked);
  const tncErrEl = $('#tncErr'); if (tncErrEl) tncErrEl.style.display = (ctrSell || tnc) ? 'none' : 'block';
  if (tncEl) {
    tncEl.setAttribute('aria-invalid', tnc ? 'false' : 'true');
    if (!tnc && tncErrEl) tncEl.setAttribute('aria-describedby', 'tncErr'); else tncEl.removeAttribute('aria-describedby');
  }
  if (!tnc) { fails.push('नियम / T&C'); ok = false; }

  if (ctrSell) {
    const agEl = $('#cAgentCode');
    const agOk = !agEl || (agEl.value || '').trim().length > 0;
    if (agEl) agEl.closest('.field').classList.toggle('invalid', !agOk);
    if (!agOk) { fails.push('एजेन्ट कोड / Agent Code'); ok = false; }
  }

  return { ok: ok, blocked: blocked, passengers: passengers, phone: phone, email: email, idNum: idNum, phoneVal: phoneVal, fails: fails };
}
/* The specific version of "fix the highlighted fields": name the fields. */
function coFixToast(dv) {
  const list = (dv && dv.fails && dv.fails.length) ? dv.fails.filter((v, i, a) => a.indexOf(v) === i).join(' · ') : '';
  toast(t('tFixFields') + (list ? '  →  ' + list : ''));
  coScrollInvalid();
}
/* Enable "Continue to Payment" only once the minimum required details are in
   (every seat named, a valid 10-digit phone, T&C accepted). Full validation
   still runs on click via validateCheckoutDetails(). */
function coSyncContinue() {
  const btn = $('#coContinueBtn'); if (!btn) return;
  let ready = true;
  /* What is still missing, in words (8 Oct 2026, D2-01 / D4-10): the button
     used to go grey and silent. It now stays tappable (the tap names and
     scrolls to the field — coGoStep(2) → coFixToast) and a live line under it
     says what is left. */
  const why = [];
  const need = (k) => { const s = t(k); if (why.indexOf(s) < 0) why.push(s); };
  const rows = $$('.pax-row');
  if (!rows.length) ready = false;
  rows.forEach((row, i) => {
    const n = $('.pxName', row), a = $('.pxAge', row);
    /* Lead name is required (it signs the traveller in and prints on the
       ticket); the rest may stay blank. One stray character is never fine. */
    if (n && i === 0 && n.value.trim().length < 2) { ready = false; need('coWhyName'); }
    if (n && n.value.trim() !== '' && n.value.trim().length < 2) { ready = false; need('coWhyName'); }
    /* age is optional, but a filled-in age must be in range — otherwise the
       button would look clickable and then be refused by the click gate */
    if (a && a.value.trim() !== '') {
      const av = parseInt(a.value, 10);
      if (!(av >= 1 && av <= 99)) { ready = false; need('coWhyAge'); }
    }
  });
  const ph = $('#cPhone');
  const phv = ph ? digits(ph.value) : '';
  // Counter sale: phone optional / international (mirrors validateCheckoutDetails).
  const ctrSell2 = !!(window.SHG_BOOT && window.SHG_BOOT.staff && window.SHG_BOOT.staff.canSell);
  if (ctrSell2 ? (phv !== '' && !/^\d{8,15}$/.test(phv)) : !coPhoneShapeOk(phv)) { ready = false; need('coWhyPhone'); }
  /* blacklisted numbers are refused on click, so don't offer an enabled button */
  if (ready && ((DB.settings && DB.settings.blacklist) || []).indexOf(phv) >= 0) { ready = false; need('coWhyPhone'); }
  const em = $('#cEmail');
  if (em && em.value.trim() !== '' && !/^[^\s@]+@[^\s@]+\.[^\s@]+$/.test(em.value.trim())) { ready = false; need('coWhyEmail'); }
  const idn = $('#idNum');
  if (idn && idn.value.trim() !== '' && idn.value.trim().length < 4) { ready = false; need('coWhyId'); }
  // Counter session: T&C is the desk's responsibility, not a gate (mirrors
  // validateCheckoutDetails — the two entry points must never disagree).
  if (!ctrSell2) { const tnc = $('#agreeTnc'); if (!tnc || !tnc.checked) { ready = false; need('coWhyTnc'); } }
  if (ctrSell2) {
    const acEl = $('#cAgentCode');
    if (acEl && !(acEl.value || '').trim()) ready = false;
  }
  /* Never a silent dead button: aria-disabled + a dimmed look, but the tap
     still runs coGoStep(2), which names the failures and takes the person
     to the first one. */
  btn.disabled = false;
  btn.setAttribute('aria-disabled', ready ? 'false' : 'true');
  btn.classList.toggle('is-wait', !ready);
  const w = $('#coWhy');
  if (w) {
    const show = !ready && !ctrSell2 && why.length > 0;
    w.hidden = !show;
    w.textContent = show ? t('coWhyLead') + ' ' + why.join(' · ') : '';
    if (show) btn.setAttribute('aria-describedby', 'coWhy'); else btn.removeAttribute('aria-describedby');
  }
}
/* Switch between step 1 (details) and step 2 (payment). Going forward runs the
   details validator; going back preserves everything — the panels are only
   hidden/shown, never re-rendered, so no entered data is lost. */
/* Take the person TO the mistake (5 Sep 2026): "check the highlighted
   fields" was useless when the invalid field sat above the fold — the
   counter stared at the confirm button and saw nothing highlighted. */
function coScrollInvalid() {
  var bad = document.querySelector('#view-checkout .field.invalid, #view-checkout .invalid');
  if (!bad) return;
  try { bad.scrollIntoView({ block: 'center', behavior: 'smooth' }); } catch (e) { bad.scrollIntoView(); }
  var inp = bad.querySelector('[aria-invalid="true"]') || bad.querySelector('input,select,textarea');
  if (inp) { try { inp.focus({ preventScroll: true }); } catch (e) {} }
}
/* "Is this a Nepal (+977) number?" (8 Oct 2026, D4-05). India and Nepal
   share 10-digit mobiles, and an untouched picker reads +91 — so a Nepali
   passenger's WhatsApp ticket went to a stranger in India. When nobody chose
   the country, the number fits a Nepal mobile and the trip or the page
   language points at Nepal, ask once. Either answer marks the picker as
   chosen (trusted) and carries on to payment. Returns true when it asked. */
function coAskNepal(p) {
  if (isCounterSale()) return false;
  const sel = $('#cCountry');
  if (!sel || sel.dataset.trusted === '1' || sel.value !== '91') return false;
  if (!/^9[678]\d{8}$/.test(String(p || ''))) return false;
  const l0 = (Flow.legs && Flow.legs[0]) || {};
  const r0 = routeById(l0.routeId) || {};
  const toNepal = typeof isNepalPoint === 'function' && isNepalPoint(r0.to);
  const ne = (typeof LANG !== 'undefined' && LANG === 'ne');
  if (!toNepal && !ne) return false;
  openModal(`
    <h3 class="m-title">🇳🇵 ${esc(t('coNpAskT'))}</h3>
    <p class="m-sub">${esc(tf('coNpAskP', { p: p }))}</p>
    <div class="m-actions" style="flex-direction:column;gap:10px">
      <button class="btn btn-orange" type="button" id="coNpYes" style="width:100%">${esc(t('coNpYes'))}</button>
      <button class="btn btn-ghost" type="button" id="coNpNo" style="width:100%">${esc(t('coNpNo'))}</button>
    </div>`);
  const pick = (cc) => {
    sel.value = cc; sel.dataset.trusted = '1';
    try { sel.dispatchEvent(new Event('change', { bubbles: true })); } catch (e) {}
    /* closeModal() walks its own history entry (async); step 2 pushes one
       too — so carry on only once that walk has landed. */
    let done = false;
    const go = () => { if (done) return; done = true; window.removeEventListener('popstate', go); setTimeout(() => coGoStep(2), 0); };
    window.addEventListener('popstate', go);
    closeModal();
    setTimeout(go, 600);
  };
  const y = $('#coNpYes'), no = $('#coNpNo');
  if (y) { y.onclick = () => pick('977'); try { y.focus(); } catch (e) {} }
  if (no) no.onclick = () => pick('91');
  return true;
}
function coGoStep(n) {
  if (n === 2) {
    const dv = validateCheckoutDetails();
    if (dv.blocked) { toast('⛔ ' + tf('tBlockedNum', { p: S().phone })); SFX.error(); return; }   // 26 Nov 2026 (fx2 #14): 3 languages, the office's own number
    if (!dv.ok) { coFixToast(dv); return; }
    if (coAskNepal(dv.phoneVal)) return;   // its two buttons come back here
    /* A SIGNED-IN traveller's session is refreshed in the background while
       they look at the payment step (8 Oct 2026, D4-03: a guest is never
       signed in by what they type — ensureCustomerSession refuses). */
    if (dv.phoneVal && typeof ensureCustomerSession === 'function') {
      const leadEl = $('#paxRows .pxName');
      ensureCustomerSession(leadEl ? leadEl.value : '', dv.phoneVal, contactCountry());
    }
    /* Push history entry so Android back-button returns to step 1 */
    if (typeof window._shgCoStepPush === 'function') window._shgCoStepPush();
  }
  if (n === 2) { try { coEnsureAmountField(); } catch (e) {} }
  const s1 = $('#coStep1'), pc = $('#payCard'), ind = $('#co2Step');
  if (s1) s1.classList.toggle('hide', n !== 1);
  if (pc) pc.classList.toggle('hide', n !== 2);
  if (ind) $$('.cs2', ind).forEach(el => {
    const st = parseInt(el.getAttribute('data-step'), 10);
    el.classList.toggle('on', st === n);
    el.classList.toggle('done', st < n);
  });
  Flow.coStep = n;
  if (n === 2) coAdvPaint();   // app1226: the number's country may have changed on step 1
  try { window.scrollTo({ top: 0, behavior: 'smooth' }); } catch (e) { try { window.scrollTo(0, 0); } catch (e2) {} }
}

/* pay1 (30 Nov 2026): the one payment page. SHG_BOOT.pay.one = pay_one_page_on; bookFirst = the app
   checkout books first and then opens /pay.php (pay_checkout_book_first_on, only under the master
   switch) - never a staff / counter sale. Both off: nothing below changes. */
function coOnePay() { try { return !!(window.SHG_BOOT && SHG_BOOT.pay && SHG_BOOT.pay.one); } catch (e) { return false; } }
function coBookFirst() { try { return coOnePay() && !!SHG_BOOT.pay.bookFirst && !isCounterSale(); } catch (e) { return false; } }
/* E1-a: the company's Nepal QR only when this checkout makes a NEPAL sale (रू NPR picked -> fx NPR). An INR
   checkout is an India-company sale: qa1's money rule (payadapter.php) never shows it the Nepal QR - that
   would pay an India ticket into the Nepal company's account - so it keeps the India eSewa id, as the pay page does. */
function coNpQr() { try { const s = (window.SHG_BOOT && SHG_BOOT.settings) || {}; return coOnePay() && !!s.nepal_esewa_qr_url && coCur() === 'NPR'; } catch (e) { return false; } }
/* E1-b: "Online (UPI / Nepal QR / bank)" + Cash only - the money is paid on the next page, after the booking exists */
function coBookFirstUi(m) {
  ['#payMethodEsewa', '#payMethodLink'].forEach(s => { const b = $(s); if (b) b.hidden = true; });
  const u = $('#payMethodUpi');
  if (u && !u.dataset.pay1) { u.dataset.pay1 = '1'; u.innerHTML = '<span class="pm-flag">💳</span><b>Online</b><small class="pm-sub">UPI · Nepal QR · बैंक / bank</small>'; }
  ['#upiPanel', '#esewaPanel', '#linkPayPanel', '#proofSection'].forEach(s => { const el = $(s); if (el) el.classList.add('hide'); });
  const pp = $('#ppCard'); if (pp) pp.style.display = 'none';
  let note = $('#coOnlineNote');
  if (!note) {
    note = document.createElement('div'); note.id = 'coOnlineNote'; note.className = 'verify-note';
    note.innerHTML = '💳<span><b>अर्को पेजमा तिर्नुहोस् · अगले पेज पर भुगतान · Pay on the next page</b><br>'
      + 'बुकिङपछि UPI / नेपाल QR / बैंक — सिट तिर्दासम्म राखिन्छ · बुकिंग के बाद UPI / नेपाल QR / बैंक — भुगतान तक सीटें रुकी रहती हैं · Seats stay held while you pay.</span>';
    const cp = $('#codPanel'); if (cp && cp.parentNode) cp.parentNode.insertBefore(note, cp);
  }
  note.classList.toggle('hide', m === 'cod');
}
/* app1226: "₹500 now, the seat is yours" on this checkout too (it was only on the one-tap card). Two choices under
   Online; the server keeps the rules (AdvancePay::accept, api/book.php). India, ₹, Gujarat -> Nepal, one way. */
function coAdvMin() { const s = (window.SHG_BOOT && SHG_BOOT.settings) || {}; return s.advance_pay_on ? Math.max(1, Number(s.advance_pay_min) || 100) : 0; }
function coAdvOk() {
  try {
    const min = coAdvMin(), ls = Flow.legs || [], r = ls[0] ? (routeById(ls[0].routeId) || {}) : {};
    const x = Flow.checkoutTotals ? Flow.checkoutTotals() : null;
    return !!(min && coBookFirst() && PAY_METHOD !== 'cod' && ls.length === 1 && coCur() === 'INR' && contactCountry() !== 'NP'
      && (isNepalPoint(r.to) || /rupaidiha|nepalgunj|nepalganj|kohalpur|nepal/i.test(String(r.to || '')))
      && x && !x.fareBad && x.total > min);
  } catch (e) { return false; }
}
/* ic1 (owner 31 Dec 2026: "500 advance tes vanda mathi collect garna milos"): any sum from the smallest advance up to
   the fare, typed by the passenger; it belongs to this draft only. null = untouched (the smallest). */
function coAdvAmt() { const a = Flow.advAmt; return a && a.id === Flow.draftId ? a.v : coAdvMin(); }
function coAdvPart() { return coAdvOk() && Flow.advFull !== Flow.draftId; }                       // "advance" is the chosen one
function coAdvLow() { return coAdvPart() && coAdvAmt() < coAdvMin(); }                            // typed, but too little
function coAdvAsk() { const v = coAdvAmt(); return coAdvPart() && v < Flow.checkoutTotals().total ? v : 0; }   // 0 = the whole fare
function coAdvPaint() {
  let box = $('#coAdv');
  const on = coAdvOk(), btn = $('#submitBookingBtn');
  if (!box && on) {
    const note = $('#coOnlineNote'); if (!note || !note.parentNode) return;
    box = document.createElement('div'); box.id = 'coAdv'; box.className = 'co-adv';
    note.parentNode.insertBefore(box, note);
    box.innerHTML = '<div class="co-adv-opts" role="radiogroup" aria-label="अहिले कति तिर्ने? · Pay now"></div>'
      + '<label class="co-adv-amt" for="coAdvIn"><span>कति तिर्ने? · Amount ₹</span><input id="coAdvIn" type="tel" inputmode="numeric" maxlength="6" autocomplete="off" aria-describedby="coAdvMsg"></label>'
      + '<p id="coAdvMsg" role="status"></p>';
    box.addEventListener('click', e => {
      const b = e.target.closest('[data-adv]'); if (!b) return;
      Flow.advFull = b.getAttribute('data-adv') === 'full' ? Flow.draftId : '';
      coAdvPaint();
    });
    box.querySelector('#coAdvIn').addEventListener('input', e => {
      const v = digits(e.target.value).slice(0, 6); if (e.target.value !== v) e.target.value = v;
      Flow.advAmt = { id: Flow.draftId, v: Number(v) || 0 };
      coAdvPaint();
    });
    const cc = $('#cCountry'); if (cc) cc.addEventListener('change', coAdvPaint);
  }
  if (box) box.hidden = !on;
  if (on) {
    const min = coAdvMin(), tot = Flow.checkoutTotals().total, adv = coAdvPart(), amt = coAdvAmt(), low = coAdvLow(), left = Math.max(0, tot - amt);
    const opt = (k, sel, big, small) => '<button type="button" role="radio" data-adv="' + k + '" aria-checked="' + sel + '"><b>' + big + '</b><small>' + small + '</small></button>';
    box.querySelector('.co-adv-opts').innerHTML = opt('min', adv, inr(min) + ' वा बढी अग्रिम · Advance', low ? 'सिट पक्का · Seat is held' : 'सिट पक्का · बाँकी ' + inr(left) + ' बस चढ्दा वा online')
      + opt('full', !adv, inr(tot) + ' पूरा · Full', 'बस चढ्दा केही तिर्नु पर्दैन · Nothing at boarding');
    const inp = box.querySelector('#coAdvIn'), msg = box.querySelector('#coAdvMsg');
    inp.parentNode.hidden = msg.hidden = !adv;
    if (document.activeElement !== inp) inp.value = String(amt || '');
    inp.setAttribute('aria-invalid', low ? 'true' : 'false');
    msg.classList.toggle('bad', low);
    const say = low ? '⚠️ कम्तीमा ' + inr(min) + ' · At least ' + inr(min) : left > 0 ? 'अग्रिम रकम फिर्ता हुँदैन · Advance is non-refundable' : '✅ पूरा भाडा · Full fare';
    if (msg.textContent !== say) msg.textContent = say;
  }
  if (btn && !btn.disabled) {
    const a = coAdvAsk();
    if (a) { btn.dataset.adv = '1'; btn.textContent = '⚡ ' + inr(a) + ' तिरेर सिट राख्नुहोस् · Hold seat'; }
    else if (btn.dataset.adv) { delete btn.dataset.adv; btn.textContent = t('paySubmit'); }
  }
}
function setPayMethod(m) {
  if (coBookFirst() && m !== 'cod') m = 'upi';   // pay1 E1-b: Online (the next page) or Cash
  PAY_METHOD = m;
  ['upi', 'esewa', 'link', 'cod'].forEach(k => {
    const btn = $('#payMethod' + k.charAt(0).toUpperCase() + k.slice(1));
    if (btn) btn.classList.toggle('on', m === k);
  });
  $('#upiPanel').classList.toggle('hide', m !== 'upi');
  $('#esewaPanel').classList.toggle('hide', m !== 'esewa');
  const lp = $('#linkPayPanel'); if (lp) lp.classList.toggle('hide', m !== 'link');
  const cp = $('#codPanel'); if (cp) cp.classList.toggle('hide', m !== 'cod');
  const ps = $('#proofSection'); if (ps) ps.classList.toggle('hide', m === 'cod');
  var ppC = $('#ppCard'); var tsBtn = $('#tabShot');
  if (ppC) ppC.style.display = (m === 'cod' || (tsBtn && !tsBtn.classList.contains('on'))) ? 'none' : '';
  if (m !== 'cod') ppUpdateLinks();
  if (m === 'upi' || m === 'esewa') $('#refLbl').innerHTML = t(m === 'upi' ? 'lblUtr' : 'lblRef');
  if (coBookFirst()) coBookFirstUi(m);
  if (m === 'link') {
    const upiId = (DB.settings && DB.settings.upiId) || '9104801507.eazypay@icici';
    const lt = Flow.checkoutTotals ? Flow.checkoutTotals() : null;
    const amt = lt && !lt.fareBad ? lt.total : 0;
    const linkUrl = 'upi://pay?pa=' + encodeURIComponent(upiId).replace(/%40/g,'@') + '&pn=' + encodeURIComponent('S Hari Global') + (amt ? '&am=' + amt : '') + '&cu=INR';
    const el = $('#linkPayUrl'); if (el) el.textContent = linkUrl;
    const wa = $('#linkPayWa');
    if (wa) wa.href = 'https://wa.me/?text=' + encodeURIComponent('S Hari Global Bus Booking Payment\nAmount: ' + (amt ? inr(amt) : '—') + '\nPay via UPI: ' + linkUrl);
    $('#copyLinkPayBtn').onclick = () => { navigator.clipboard.writeText(linkUrl).then(() => toast(t('copied'))); };
  }
  if (m === 'cod') {
    /* checkoutTotals is a function; this read .grand off it, which never
       existed, so the cash panel always told the passenger ₹0. */
    const ct = Flow.checkoutTotals ? Flow.checkoutTotals() : null;
    /* fx2 #25: the cash panel follows the chosen money, as the headline does (the sale is frozen in it) */
    const el = $('#codAmount'); if (el) el.textContent = ct && !ct.fareBad ? (coCur() === 'NPR' ? coNpr(Math.round(ct.total * CONFIG.nprPerInr)) : inr(ct.total)) : '—';
  }
  coAdvPaint();
}

/* 25 Nov 2026 (wx1-a): the ₹ INR | रू NPR choice on the CLASSIC checkout, as SmartBook's
   #sbCur. Customers only (a desk sale has its own desk currency), owner's switch
   customer_currency_choice_on (SHG_BOOT.settings; fails CLOSED - a missing key = off, so
   the chips never show NPR that api/book.php would then drop; index.php must boot the key).
   NPR follows Nepal -> India (searchDir 'back' / a route from a Nepal town) or a Nepal
   browser clock until a chip is tapped; the choice is kept per draft (Flow.coCur).
   The server freezes NPR only for a customer with the switch on (api/book.php ->
   BookingService::customerFxStamp); INR stays what the books run in. */
function coCurOn() {
  if (isCounterSale()) return false;
  const s = (window.SHG_BOOT && SHG_BOOT.settings) || {};
  const v = s.customer_currency_choice_on;
  return v === true || v === 1 || v === '1';
}
function coCurDefault(rOut) {
  let tz = '';
  try { tz = Intl.DateTimeFormat().resolvedOptions().timeZone || ''; } catch (e) {}
  if (/^Asia\/Katha?mandu$/.test(tz)) return 'NPR';
  if (typeof searchDir !== 'undefined' && searchDir === 'back') return 'NPR';
  const from = String((rOut && rOut.from) || '').toLowerCase();
  const np = ((typeof CONFIG !== 'undefined' && CONFIG.mainPoints && CONFIG.mainPoints.nepal) || []).map(n => String(n).toLowerCase());
  return from !== '' && (np.some(n => n && from.indexOf(n) === 0) || /nepalgunj|kohalpur|nepal/.test(from)) ? 'NPR' : 'INR';
}
/* the money the customer chose for this draft ('INR' when the chips are off) */
function coCur() { return coCurOn() && Flow.coCur && Flow.coCur.id === Flow.draftId && Flow.coCur.cur === 'NPR' ? 'NPR' : 'INR'; }
/* 26 Nov 2026 (fx2 #25): 'NPR ' like the eSewa panel, SmartBook and the ticket (it was 'रू ' here only) */
const coNpr = (n) => 'NPR ' + Math.round(Number(n) || 0).toLocaleString('en-IN');
/* build (once) + paint the chips next to the payment methods; onPick re-runs the totals */
function coCurChips(rOut, onPick) {
  const tabs = $('.pm-tabs');
  let box = $('#coCur');
  if (!coCurOn()) { if (box) box.hidden = true; return; }
  if (!Flow.coCur || Flow.coCur.id !== Flow.draftId) {
    Flow.coCur = { id: Flow.draftId, cur: coCurDefault(rOut), touched: false };
    // NPR makes eSewa the online default, INR makes UPI (only while an online method is on)
    if (PAY_METHOD === 'upi' || PAY_METHOD === 'esewa') PAY_METHOD = Flow.coCur.cur === 'NPR' ? 'esewa' : 'upi';
  }
  if (!box && tabs && tabs.parentNode) {
    box = document.createElement('div');
    box.id = 'coCur'; box.className = 'co-cur';
    box.setAttribute('role', 'radiogroup'); box.setAttribute('aria-label', 'तिर्ने मुद्रा · Pay in');
    box.style.cssText = 'display:flex;align-items:center;justify-content:center;gap:8px;flex-wrap:wrap;margin:0 0 12px';
    const lbl = document.createElement('span');
    lbl.style.cssText = 'font-size:12.5px;font-weight:700;color:var(--muted)';
    lbl.textContent = 'तिर्ने मुद्रा · Pay in';
    box.appendChild(lbl);
    [['INR', '₹ INR'], ['NPR', 'रू NPR']].forEach(([v, txt]) => {
      const b = document.createElement('button');
      b.type = 'button'; b.setAttribute('data-cur', v); b.setAttribute('role', 'radio'); b.textContent = txt;
      b.style.cssText = 'min-height:44px;padding:0 16px;border-radius:999px;border:1px solid var(--line,#d0d7e2);font:inherit;font-size:14px;font-weight:800;cursor:pointer;touch-action:manipulation';
      box.appendChild(b);
    });
    tabs.parentNode.insertBefore(box, tabs);
  }
  if (!box) return;
  box.hidden = false;
  box.onclick = (e) => {
    const b = e.target.closest('[data-cur]'); if (!b) return;
    const cur = b.getAttribute('data-cur') === 'NPR' ? 'NPR' : 'INR';
    Flow.coCur = { id: Flow.draftId, cur: cur, touched: true };
    if (PAY_METHOD === 'upi' || PAY_METHOD === 'esewa') setPayMethod(cur === 'NPR' ? 'esewa' : 'upi');
    coCurPaint();
    if (typeof onPick === 'function') onPick();
  };
  coCurPaint();
}
function coCurPaint() {
  const box = $('#coCur'); if (!box) return;
  const cur = coCur();
  box.querySelectorAll('[data-cur]').forEach(b => {
    const on = b.getAttribute('data-cur') === cur;
    b.setAttribute('aria-checked', on ? 'true' : 'false');
    b.style.background = on ? 'var(--nblue,#003893)' : 'transparent';
    b.style.color = on ? '#fff' : 'inherit';
    b.style.borderColor = on ? 'transparent' : 'var(--line,#d0d7e2)';
  });
}

/* ================================================================
   V6 §"Smart customer features" — remembered travellers.

   A repeat passenger on this route is nearly always the same person
   with the same phone and the same citizenship/Aadhaar number. Making
   them retype all of it every trip is the single biggest reason a
   booking takes minutes instead of seconds, so the last set of
   travellers is kept in this browser and offered back with one tap.

   Stored locally only — it never leaves the device, and "Forget these"
   removes it. Nothing here is authoritative: the server still validates
   every field at /api/book.php.
================================================================ */
const PaxMemory = {
  KEY: 'shg:pax',
  MAX: 6,
  read() {
    try {
      const v = JSON.parse(localStorage.getItem(this.KEY) || 'null');
      return (v && Array.isArray(v.people) && v.people.length) ? v : null;
    } catch (e) { return null; }
  },
  save(rec) { try { localStorage.setItem(this.KEY, JSON.stringify(rec)); } catch (e) {} },
  clear()   { try { localStorage.removeItem(this.KEY); } catch (e) {} },
  /* Called once a booking actually succeeds — never from a half-filled form. */
  remember(booking) {
    if (!booking || !booking.passengers || isCounterSale()) return;   // never keep the desk's customers in the office browser
    const seen = {}, people = [];
    booking.passengers.forEach((p) => {
      const name = (p.name || '').trim();
      const key  = name.toLowerCase();
      if (!name || seen[key]) return;
      seen[key] = 1;
      people.push({ name: name, age: p.age || '', gender: p.gender || '' });
    });
    if (!people.length) return;
    const c = booking.contact || {};
    this.save({
      people: people.slice(0, this.MAX),
      phone: c.phone || '', email: c.email || '',
      idType: c.idType || '', idNum: c.idNum || '',
      country: c.cc === '977' ? 'NP' : (c.cc === '91' ? 'IN' : ''),   // app1 B3: keep the number's country
      at: Date.now()
    });
  }
};

/* ================================================================
   CheckoutDraft — sessionStorage form persistence DURING checkout.

   PaxMemory (above) only writes AFTER a successful booking. If the tab is
   killed mid-form (Android background eviction, accidental pull-to-refresh,
   OS memory pressure), a passenger three pax rows deep loses everything
   and abandons the booking. This module debounce-saves the whole visible
   form state to sessionStorage keyed by route+date+seats, restores it on
   renderCheckout(), and clears it on successful book. Session-scoped so a
   clean tab-close forgets (privacy on shared devices); prune drops
   anything older than 6h. Runs AFTER applyPaxMemory so a fresh chip-pick
   wins over an old draft via setIfBlank semantics.
================================================================ */
const CheckoutDraft = {
  /* Keyed by route + date only (8 Oct 2026, D4-12): the seat list used to be
     part of the key, so "← Back to seats", swap one berth, continue lost every
     name, age and gender typed for the family. restore() fills by row index;
     a row the new seat list does not have is simply left blank. */
  keyFor() {
    var out = Flow.legs && Flow.legs[0]; if (!out) return '';
    var parts = ['shg:codraft', out.routeId || '', out.date || ''];
    var ret = Flow.legs && Flow.legs[1];
    if (ret) parts.push(ret.routeId || '', ret.date || '');
    return parts.join(':');
  },
  read() {
    try { return JSON.parse(sessionStorage.getItem(this.keyFor()) || 'null'); }
    catch (e) { return null; }
  },
  save() {
    try {
      var key = this.keyFor(); if (!key) return;
      var data = {
        pxName:   $$('#paxRows .pxName').map(function (el) { return el.value || ''; }),
        pxAge:    $$('#paxRows .pxAge').map(function (el) { return el.value || ''; }),
        pxGender: $$('#paxRows .pxGender').map(function (el) { return el.value || ''; }),
        cPhone: ($('#cPhone') || {}).value || '',
        cEmail: ($('#cEmail') || {}).value || '',
        idType: ($('#idType') || {}).value || '',
        idNum:  ($('#idNum')  || {}).value || '',
        tnc:    !!(($('#agreeTnc') || {}).checked),
        /* the number's country (and whether someone chose it), so a +977
           choice no longer flips back to +91 on restore (D4-12) */
        cCountry: ($('#cCountry') || {}).value || '',
        ccTrusted: !!($('#cCountry') && $('#cCountry').dataset.trusted === '1'),
        cAltPhone: ($('#cAltPhone') || {}).value || '',
        cAltCountry: ($('#cAltCountry') || {}).value || '',
        at: Date.now()
      };
      /* Only save if anything meaningful was typed — a blank restore is worse
         than no restore (it can overwrite Quick-Booking hand-offs). */
      var anyTyped = data.pxName.some(Boolean) || data.pxAge.some(Boolean) || data.pxGender.some(Boolean)
                  || data.cEmail || data.idNum || data.cPhone;
      if (!anyTyped) return;
      sessionStorage.setItem(key, JSON.stringify(data));
    } catch (e) {}
  },
  restore() {
    var d = this.read(); if (!d) return;
    var names   = $$('#paxRows .pxName');
    var ages    = $$('#paxRows .pxAge');
    var genders = $$('#paxRows .pxGender');
    (d.pxName || []).forEach(function (v, i) {
      if (names[i] && !names[i].value.trim() && v) {
        names[i].value = v;
        names[i].dispatchEvent(new Event('input', { bubbles: true }));
      }
    });
    (d.pxAge || []).forEach(function (v, i) {
      if (ages[i] && !ages[i].value.trim() && v) ages[i].value = v;
    });
    (d.pxGender || []).forEach(function (v, i) {
      if (genders[i] && !genders[i].value && v) {
        genders[i].value = v;
        genders[i].dispatchEvent(new Event('change', { bubbles: true }));
      }
    });
    var setIfBlank = function (sel, v) { var el = $(sel); if (el && !el.value && v) el.value = v; };
    setIfBlank('#cEmail', d.cEmail);
    setIfBlank('#idNum',  d.idNum);
    setIfBlank('#cPhone', d.cPhone);
    if (d.idType) {
      var idT = $('#idType');
      if (idT && $$('option', idT).some(function (o) { return o.value === d.idType; })) idT.value = d.idType;
    }
    if (d.tnc) { var tnc = $('#agreeTnc'); if (tnc && !tnc.checked) { tnc.checked = true; tnc.dispatchEvent(new Event('change', { bubbles: true })); } }
    /* Country picker: only over an untouched (untrusted) picker — a country
       from the signed-in account or a fresh tap always wins. */
    var cc = $('#cCountry');
    if (cc && d.cCountry && cc.dataset.trusted !== '1' && $$('option', cc).some(function (o) { return o.value === d.cCountry; })) {
      cc.value = d.cCountry;
      if (d.ccTrusted) cc.dataset.trusted = '1';
    }
    setIfBlank('#cAltPhone', d.cAltPhone);
    if (d.cAltPhone && d.cAltCountry) {
      var ac = $('#cAltCountry');
      if (ac && $$('option', ac).some(function (o) { return o.value === d.cAltCountry; })) ac.value = d.cAltCountry;
      var det = ac && ac.closest('details'); if (det) det.open = true;
    }
  },
  clear() { try { sessionStorage.removeItem(this.keyFor()); } catch (e) {} },
  /* Every draft in this tab (sign-out on a shared phone, D4-11). */
  clearAll() {
    try {
      var kill = [];
      for (var i = 0; i < sessionStorage.length; i++) { var k = sessionStorage.key(i); if (k && k.indexOf('shg:codraft:') === 0) kill.push(k); }
      kill.forEach(function (k) { try { sessionStorage.removeItem(k); } catch (e) {} });
    } catch (e) {}
  },
  /* Kill any draft older than 6h — the tab may have crashed mid-booking
     on a totally different route; leave nothing dangling. */
  prune() {
    try {
      var cutoff = Date.now() - 6 * 60 * 60 * 1000, kill = [];
      for (var i = 0; i < sessionStorage.length; i++) {
        var k = sessionStorage.key(i);
        if (!k || k.indexOf('shg:codraft:') !== 0) continue;
        try {
          var d = JSON.parse(sessionStorage.getItem(k) || 'null');
          if (!d || !d.at || d.at < cutoff) kill.push(k);
        } catch (e) { kill.push(k); }
      }
      kill.forEach(function (k) { try { sessionStorage.removeItem(k); } catch (e) {} });
    } catch (e) {}
  }
};

/* Fill one passenger row from a remembered traveller. */
function fillPaxRow(row, person) {
  if (!row || !person) return;
  const n = $('.pxName', row), a = $('.pxAge', row), g = $('.pxGender', row);
  if (n) { n.value = person.name || ''; n.dispatchEvent(new Event('input', { bubbles: true })); }
  if (a && person.age) a.value = person.age;
  if (g && person.gender) { g.value = person.gender; g.dispatchEvent(new Event('change', { bubbles: true })); }
}

/* Prefill checkout from memory and offer the rest as one-tap chips. */
function applyPaxMemory() {
  const rec  = PaxMemory.read();
  const rows = $$('#paxRows .pax-row');
  const host = $('#paxRows');
  const old  = $('#paxMemory');
  if (old) old.remove();
  if (isCounterSale() || !rec || !host || !rows.length) return;

  /* Contact details: only ever fill a field the passenger left empty. */
  const setIfBlank = (sel, val) => { const el = $(sel); if (el && !el.value && val) el.value = val; };
  setIfBlank('#cPhone', rec.phone);
  setIfBlank('#cEmail', rec.email);
  setIfBlank('#idNum',  rec.idNum);
  const idT = $('#idType');
  if (idT && rec.idType && $$('option', idT).some(o => o.value === rec.idType)) idT.value = rec.idType;
  /* app1 B3 (1 Dec 2026): the remembered number's own country (the onboarding's +91 / +977 pick)
     - only over an untouched picker, and only while the box still holds THAT number. */
  const ccSel = $('#cCountry');
  if (ccSel && ccSel.dataset.trusted !== '1' && (rec.country === 'NP' || rec.country === 'IN')
      && digits(($('#cPhone') || {}).value || '') === digits(rec.phone || '')) {
    ccSel.value = rec.country === 'NP' ? '977' : '91';
    ccSel.dispatchEvent(new Event('change', { bubbles: true }));   // marks it trusted (a real choice)
  }

  /* The booker is almost always seat 1 — fill that row outright. */
  const first = $('.pxName', rows[0]);
  if (first && !first.value.trim()) fillPaxRow(rows[0], rec.people[0]);

  /* Everyone else is offered, not assumed. */
  const strip = document.createElement('div');
  strip.id = 'paxMemory';
  strip.className = 'pax-memory';
  strip.innerHTML = '<small>' + esc(t('savedPaxT')) + '</small>'
    + '<div class="pm-chips">'
    + rec.people.map((p, i) => '<button type="button" class="pm-chip" data-pm="' + i + '">👤 ' + esc(p.name) + '</button>').join('')
    + '<button type="button" class="pm-chip pm-clear" data-pm-clear="1">✕ ' + esc(t('savedPaxClear')) + '</button>'
    + '</div>';
  host.parentNode.insertBefore(strip, host);

  strip.addEventListener('click', (e) => {
    const clear = e.target.closest('[data-pm-clear]');
    if (clear) { PaxMemory.clear(); strip.remove(); return; }
    const chip = e.target.closest('[data-pm]');
    if (!chip) return;
    const person = rec.people[parseInt(chip.getAttribute('data-pm'), 10)];
    const target = $$('#paxRows .pax-row').find(r => { const n = $('.pxName', r); return n && !n.value.trim(); })
                || $$('#paxRows .pax-row').slice(-1)[0];
    fillPaxRow(target, person);
    toast(t('tPaxFilled'));
  });
}

/* ================================================================
   V6 §"One-click rebook previous trip".
   Loads the same route straight into the results view for tomorrow,
   with that trip's passengers already remembered for checkout.

   reverse = true (17 Sep 2026, "Book return journey" on a confirmed
   ticket): the OPPOSITE direction instead — the Nepal hub ⇄ the
   passenger's own Gujarat stop — dated after the outbound bus arrives,
   with the lead passenger handed to the checkout through the same
   SHG_QUICK prefill the home-page card uses. Still one ticket per leg:
   the engine books no return leg yet (round_trip_on gate, 05-router).
================================================================ */
function rebookFrom(bookingId, reverse) {
  const b = DB.bookings.find(x => x.id === bookingId);
  if (!b) return;
  const r = routeById(b.routeId);
  if (!r) { toast(t('errRouteNotFound') || 'That route is no longer available.'); return; }

  PaxMemory.remember(b);

  /* 26 Nov 2026 (fx2 #4): SmartBook is the booking door (html.sb-on): #/results is steered
     straight back to the home card (27-smartbook.js steerClassic), which knew nothing of this
     and stayed on its old direction while the toast said "route loaded". Put the direction on
     the card itself - its own button, so its own reset runs - and toast only once the card
     shows it. A staff session (card hidden) or a failed engine boot keeps the classic path. */
  /* pro1 (24 Dec 2026): the one-tap card is the booking door now and SmartBook under it is hidden - the button changed the
     hidden form and said "route loaded" while the card still sold the other direction. Same passenger, right direction,
     and the toast only after the card on screen has taken it. */
  if (document.documentElement.classList.contains('ot-cust-on') && !document.documentElement.classList.contains('ot-full') && typeof window.shgOneTapLand === 'function') {
    const np1 = (typeof isNepalPoint === 'function') ? isNepalPoint : (() => false);
    const lead1 = (b.passengers || [])[0] || {}, cc1 = String((b.contact && b.contact.cc) || '');
    const who1 = { name: String(lead1.name || '').trim(), phone: digits((b.contact && b.contact.phone) || ''), cc: cc1 === '977' ? 'NP' : (cc1 === '91' ? 'IN' : '') };
    if (location.hash !== '#/') location.hash = '#/';
    setTimeout(function () {
      if (window.shgOneTapLand(np1(reverse ? r.to : r.from) ? 'toIndia' : 'toNepal', '', who1)) toast(t(reverse ? 'tRebookRet' : 'tRebookOn'));
    }, 150);
    return;
  }

  const sbRoot = document.getElementById('smartBook');
  if (document.documentElement.classList.contains('sb-on') && sbRoot && !sbRoot.hidden && window.SmartBook && window.SmartBook.state) {
    const nepFn = (typeof isNepalPoint === 'function') ? isNepalPoint : (() => false);
    const sbDir = nepFn(reverse ? r.to : r.from) ? 'toIndia' : 'toNepal';
    if (location.hash !== '#/') location.hash = '#/';
    setTimeout(function () {
      const btn = sbRoot.querySelector('.sb-dir-b[data-dir="' + sbDir + '"]');
      if (btn && window.SmartBook.state.dir !== sbDir) btn.click();
      try { sbRoot.scrollIntoView({ behavior: 'smooth', block: 'start' }); } catch (e) {}
      if (window.SmartBook.state.dir === sbDir) toast(t(reverse ? 'tRebookRet' : 'tRebookOn'));
    }, 150);
    return;
  }

  const setVal = (sel, v) => { const el = $(sel); if (el && $$('option', el).some(o => o.value === v)) el.value = v; };
  let from = r.from, to = r.to;
  let date = addDaysISO(todayISO(), 1);
  if (reverse) {
    from = r.to; to = r.from;
    /* The passenger's own Gujarat stop (boarding going out, drop coming
       back) is where the return starts or ends — not the route's nominal
       end city. The Nepal side stays the hub the search understands. */
    const nep = (typeof isNepalPoint === 'function') ? isNepalPoint : (() => false);
    const ownTown = nep(r.from) ? (parseBP(b.drop || '').name || '') : (parseBP(b.boarding || '').name || '');
    if (ownTown && !nep(ownTown)) { if (nep(from)) to = ownTown; else from = ownTown; }
    /* Earliest sensible day: the one after the outbound bus arrives. */
    const arrive = addDaysISO(b.date || todayISO(), (parseInt(r.dayOffset, 10) || 0) + 1);
    if (arrive > date) date = arrive;
    /* Drive the simple search (direction + town) when it is there, so the
       hidden #fromSel/#toSel it mirrors onto are set exactly as a tap would. */
    if (typeof setSearchDir === 'function' && $('#pointSel')) {
      const dir = nep(from) ? 'back' : 'go';
      const town = dir === 'back' ? to : from;
      setSearchDir(dir);
      const ps = $('#pointSel');
      if (ps && $$('option', ps).some(o => o.value === town)) { ps.value = town; if (typeof applyDirection === 'function') applyDirection(); }
      from = ($('#fromSel') || {}).value || from; to = ($('#toSel') || {}).value || to;
    } else { setVal('#fromSel', from); setVal('#toSel', to); }
    /* Same lead passenger on the return ticket (renderCheckout reads SHG_QUICK). */
    try {
      const lead = (b.passengers || [])[0] || {};
      const nm = String(lead.name || '').trim();
      window.SHG_QUICK = {
        name: (nm && nm.indexOf(t('paxAuto')) !== 0) ? nm : '',
        phone: digits((b.contact && b.contact.phone) || ''),
        gender: lead.gender || '', age: lead.age || ''
      };
    } catch (e) {}
  } else {
    setVal('#fromSel', from);
    setVal('#toSel', to);
  }

  const di = $('#dateInput'); if (di) di.value = date;
  markDateChip();

  setTripType('one');
  releaseMyLocks();
  Flow.from = from; Flow.to = to; Flow.date = date; Flow.retDate = '';
  Flow.route = null; Flow.seats = []; Flow.legs = []; Flow.legIndex = 0; Flow.draftId = ''; Flow.fareOverride = 0;
  Flow.paxIndividual = false;

  toast(t(reverse ? 'tRebookRet' : 'tRebookOn'));
  location.hash = '#/results';
  if (location.hash === '#/results') router();
}

/* The refund slabs the server uses (SHG_BOOT.settings.refund_slabs, the same
   rows Fare::refundFor reads), newest-first; the packaged CONFIG list only
   when the page has no boot data. */
function coRefundSlabs() {
  return liveRefundSlabs().map(x => ({ h: x.minHrs, p: x.pct }));
}
/* "↩️ Refund: ≥48h 75% · ≥24h 50% · <24h 0%" */
function coRefundChipText() {
  const sl = coRefundSlabs();
  if (!sl.length) return '↩️ ' + t('payPolicyT').replace(/&amp;/g, '&');
  const pos = sl.filter(x => x.h > 0);
  const low = pos.length ? pos[pos.length - 1].h : 0;
  return '↩️ ' + t('coRefundLbl') + ': ' + sl.map(x => (x.h > 0 ? '≥' + x.h + 'h ' : '<' + low + 'h ') + x.p + '%').join(' · ');
}
function renderCheckout() {
  const legs = Flow.legs;
  const out = legs[0]; if (!out) { location.hash = '#/'; return; }
  const rOut = routeById(out.routeId) || {};
  const ret = legs[1] || null;
  const rRet = ret ? (routeById(ret.routeId) || {}) : null;
  if (!Flow.draftId) {
    Flow.draftId = genId(rOut);  // ticket ID reserved up-front
    Flow.paxIndividual = false;  // a new draft starts as a one-name group booking (17 Sep 2026)
  }

  let info = (rOut.from || '') + ' → ' + (rOut.to || '') + ' · ' + fmtDate(out.date) + ' · ' + seatLabelJoin(out.seats, rOut.type, out.bookingType);
  if (ret) info += '   |   ↩ ' + (rRet.from || '') + ' → ' + (rRet.to || '') + ' · ' + fmtDate(ret.date) + ' · ' + seatLabelJoin(ret.seats, rRet.type, ret.bookingType);
  $('#coRouteInfo').textContent = info;
  /* One refund policy on the page (D4-09): the always-visible chip is drawn
     from the live refund_slabs the server prices cancellations with, not a
     hard-coded "<24h = no refund". The refund itself stays manual. */
  const rch = $('#coRefundChip'); if (rch) rch.textContent = coRefundChipText();

  /* GROUP BOOKING under ONE name (Task 6). "Hari, 4 passengers" is a single
     name box — not a separate name/ID form per seat. The per-seat rows still
     exist in the DOM (so live validation, the draft autosave, PaxMemory and the
     one-passenger-per-seat POST are all unchanged), but only the FIRST row's
     fields are visible; the rest are hidden and MIRROR the lead, so every berth
     is booked under the one name. Contact fields (phone/email/document) stay
     single-entry exactly as before. */
  const grpN = out.seats.length;
  /* Labels tied to their boxes and the optional ones SAID in the page's own
     language (8 Oct 2026, D2-02 / D2-07): the lead name is required — it
     prints on the ticket — and used to carry a 9px English "· OPTIONAL" from
     the stylesheet. The words live in their own data-i18n spans so a
     language switch re-translates them without wiping the marker. */
  const optMark = ' <small class="opt">(<span data-i18n="lgOpt">' + t('lgOpt') + '</span>)</small>';
  $('#paxRows').innerHTML = out.seats.map((s, i) => `
    <div class="pax-row${i === 0 ? ' grp-lead' : ' grp-extra'}" data-seat="${s}" data-ret-seat="${ret ? esc((ret.seats || [])[i] || '') : ''}">
      <span class="seat-tag">${seatLabel(s, rOut.type, out.bookingType)}${ret ? '<small>↩ ' + esc(seatLabel((ret.seats || [])[i] || '', rRet.type, ret.bookingType)) + '</small>' : ''}</span>
      <div class="field${i === 0 ? '' : ' field-optional'} grp-fields"><label for="px${i}Name"><span data-i18n="lblName">${i === 0 && grpN > 1 ? tf('lblGroupName', { n: grpN }) : t('lblName')}</span>${i === 0 ? '' : optMark}</label><input id="px${i}Name" class="pxName" placeholder="${esc(t('paxAuto'))} ${i + 1}" autocomplete="name" autocapitalize="words"${i === 0 ? ' required aria-required="true"' : ''}><div class="err" id="px${i}NameErr" data-i18n="errName">${t('errName')}</div></div>
      <div class="field field-optional grp-fields"><label for="px${i}Age"><span data-i18n="lblAge">${t('lblAge')}</span>${optMark}</label><input id="px${i}Age" class="pxAge" type="number" min="1" max="99" inputmode="numeric" placeholder="—"><div class="err" id="px${i}AgeErr" data-i18n="errAge">${t('errAge')}</div></div>
      <div class="field field-optional grp-fields"><label for="px${i}Gender"><span data-i18n="lblGender">${t('lblGender')}</span>${optMark}</label><select id="px${i}Gender" class="pxGender"><option value="">—</option><option value="Male">${t('gM')}</option><option value="Female">${t('gF')}</option><option value="Other">${t('gO')}</option></select></div>
    </div>`).join('') + (grpN > 1 ? `<p class="pax-group-note" data-i18n="paxGroupNote">${tf('paxGroupNote', { n: grpN })}</p><button type="button" class="btn btn-ghost btn-sm pax-names-toggle" id="paxNamesToggle" aria-pressed="false">${esc(t('paxNamesOn'))}</button>` : '');

  /* Mirror the lead passenger onto the hidden extra seats so the whole party
     books under ONE name + one gender (Task 6). Gender flows to every seat too,
     which keeps the shared-cabin lock and solo-female protection working for a
     same-party group without four separate forms. */
  if (grpN > 1) {
    const lead = $('#paxRows .grp-lead');
    const syncGroup = () => {
      if (Flow.paxIndividual) return;   // per-seat names on (17 Sep 2026): every row is its own passenger
      const nm = $('.pxName', lead).value, ag = $('.pxAge', lead).value, gd = $('.pxGender', lead).value;
      $$('#paxRows .grp-extra').forEach(row => {
        $('.pxName', row).value = nm; $('.pxAge', row).value = ag; $('.pxGender', row).value = gd;
      });
    };
    ['input', 'change'].forEach(ev => lead.addEventListener(ev, syncGroup));
    syncGroup();

    /* "Different names per seat" (17 Sep 2026): an opt-in that shows the
       hidden rows as full passenger rows (#paxRows.pax-names-on, views.css)
       and stops the mirroring — a mixed party, or a manifest that needs
       every name, no longer has to travel under one name. Same inputs,
       same one-passenger-per-seat POST, server unchanged; the default is
       exactly as before. Switching on clears the mirrored copies so each
       row shows its own placeholder; switching off re-mirrors the lead. */
    const pnt = $('#paxNamesToggle');
    const applyPaxMode = () => {
      const on = !!Flow.paxIndividual;
      $('#paxRows').classList.toggle('pax-names-on', on);
      if (pnt) { pnt.setAttribute('aria-pressed', on ? 'true' : 'false'); pnt.textContent = t(on ? 'paxNamesOff' : 'paxNamesOn'); }
      const leadLbl = $('#paxRows .grp-lead .grp-fields label span') || $('#paxRows .grp-lead .grp-fields label');
      if (leadLbl) leadLbl.textContent = on ? t('lblName') : tf('lblGroupName', { n: grpN });
      if (!on) syncGroup();
    };
    if (pnt) pnt.onclick = () => {
      Flow.paxIndividual = !Flow.paxIndividual;
      if (Flow.paxIndividual) {
        $$('#paxRows .grp-extra').forEach(row => { $('.pxName', row).value = ''; $('.pxAge', row).value = ''; $('.pxGender', row).value = ''; });
      }
      applyPaxMode();
      if (Flow.paxIndividual) { const f = $('#paxRows .grp-extra .pxName'); if (f) { try { f.focus({ preventScroll: true }); } catch (e) {} } }
      coSyncContinue();
    };
    applyPaxMode();
  } else {
    Flow.paxIndividual = false;
  }

  /* A fresh checkout must never inherit the previous sale's button state.
     submitBooking() disables + spins #submitBookingBtn and, on SUCCESS,
     navigates to the ticket without re-enabling it — only the failure paths
     do. One booking per visit hid that for years; a counter selling ticket
     after ticket in one tab found the next "Confirm counter sale" dead
     (owner, 6 Sep 2026: "euta kate paxi arko katna mildaina"). Reset it
     here, on every render. */
  const sbtn = $('#submitBookingBtn');
  if (sbtn) {
    sbtn.disabled = false;
    sbtn.classList.remove('loading');
    if (sbtn.dataset.i18n) sbtn.textContent = t(sbtn.dataset.i18n);
  }

  wireLiveValidation();

  /* Voice input on the (single) name field and document-number (Web Speech API) */
  $$('#paxRows .grp-lead .pxName').forEach(function(el) { shgVoice(el); });
  shgVoice($('#idNum'));

  /* ── Customer contact persistence (localStorage) ─────────────────
     Save name + phone after a successful booking and pre-fill them next
     time so repeat customers don't retype their details every trip.     */
  (function() {
    const KEY = 'shg_cust_contact';
    if (isCounterSale()) { window._shgSaveContact = function () {}; return; }
    function saveContact() {
      try {
        const ph  = digits($('#cPhone').value);
        const nm  = ($('#paxRows .pxName') || {}).value || '';
        if (ph.length === 10 || nm.length >= 2) {
          localStorage.setItem(KEY, JSON.stringify({ phone: ph, name: nm }));
        }
      } catch(e) {}
    }
    function loadContact() {
      try {
        const saved = JSON.parse(localStorage.getItem(KEY) || 'null');
        if (!saved) return;
        const phEl = $('#cPhone');
        const nmEl = $('#paxRows .pxName');
        if (phEl && !phEl.value && saved.phone) { phEl.value = saved.phone; checkWelcomeBack(); }
        if (nmEl && !nmEl.value && saved.name)  { nmEl.value = saved.name; }
      } catch(e) {}
    }
    loadContact();
    // Save whenever user types phone or name
    const phEl2 = $('#cPhone');
    if (phEl2) phEl2.addEventListener('blur', saveContact);
    // Also save on submit success (called from booking confirmation code)
    window._shgSaveContact = saveContact;
  })();

  if (!isCounterSale() && typeof USER !== 'undefined' && USER && !$('#cPhone').value) { $('#cPhone').value = USER.phone; checkWelcomeBack(); }
  /* Sign-in details auto-copy onto the ticket: the account's name fills the
     lead passenger box when it is still empty (4 Sep 2026). */
  if (!isCounterSale() && typeof USER !== 'undefined' && USER && USER.name) {
    const leadNm = $('#paxRows .grp-lead .pxName') || $('#paxRows .pxName');
    if (leadNm && !leadNm.value.trim()) { leadNm.value = USER.name; leadNm.dispatchEvent(new Event('input', { bubbles: true })); }
  }
  /* 7 Oct 2026: "Who is this ticket for?" - me / someone else (08-signin.js). */
  if (typeof shgWhoBar === 'function') setTimeout(function () { try { shgWhoBar(); if (!shgForOther()) shgFillMine(false); } catch (e) {} }, 0);

  /* Number-country picker. India and Nepal share the 10-digit mobile format,
     so the WhatsApp/SMS ticket cannot be routed by the number alone. Pre-select
     the picker from the account on file (server-fresh SHG_BOOT wins over any
     cached USER) so a Nepali traveller is not defaulted to +91. We mark it
     "trusted" only when it came from a known account or the customer touched
     it; the submit sends an explicit country ONLY when trusted, so a stale
     client can never override the correct account country server-side. */
  (function () {
    var sel = $('#cCountry');
    if (!sel) return;
    var acc = (window.SHG_BOOT && SHG_BOOT.user && SHG_BOOT.user.country) ||
              (typeof USER !== 'undefined' && USER && USER.country) || '';
    if (!isCounterSale() && (acc === 'NP' || acc === 'IN')) {
      sel.value = acc === 'NP' ? '977' : '91';
      sel.dataset.trusted = '1';
    }
    sel.addEventListener('change', function () { sel.dataset.trusted = '1'; });
  })();

  /* Quick-Booking hand-off (homepage card) + IndiGo-style boarding summary */
  try {
    var _q = window.SHG_QUICK || null;
    if (_q) {
      var firstName = $('#paxRows .pxName');
      /* 5 Oct 2026 (owner: "seat page ma name number haleni arko page ma
         aaudaina"): the name / mobile typed for THIS ticket on the seat page
         (or the Quick card) must win over the signed-in account and the
         remembered contact, which had already filled both boxes above - so
         the typed passenger was silently replaced. Forced once per typed
         value; coming back from the seat page without retyping never undoes
         a correction made here on the checkout. */
      var _sig = String(_q.name || '') + '|' + String(_q.phone || '');
      var _force = _sig !== '|' && window._shgQuickApplied !== ((typeof Flow !== 'undefined' && Flow && Flow.draftId) || '') + '#' + _sig;
      _sig = ((typeof Flow !== 'undefined' && Flow && Flow.draftId) || '') + '#' + _sig;   // a new sale (new draft) applies it afresh
      window._shgQuickApplied = _sig;
      if (firstName && _q.name && (_force || !firstName.value)) {
        firstName.value = _q.name;
        try { firstName.dispatchEvent(new Event('input', { bubbles: true })); } catch (e2) {}
      }
      if (_q.phone && (_force || !$('#cPhone').value)) $('#cPhone').value = String(_q.phone).replace(/[^0-9+]/g, '');
      var g0 = $('#paxRows .pxGender'), a0 = $('#paxRows .pxAge');
      if (g0 && !g0.value && _q.gender) g0.value = _q.gender;
      if (a0 && !a0.value && _q.age) a0.value = _q.age;
    }
  } catch (e) {}

  /* Remembered travellers — runs after the Quick-Booking hand-off so an
     explicit name typed on the homepage always wins over memory. */
  try { applyPaxMemory(); } catch (e) {}

  /* Restore any in-progress draft from a killed tab / pull-to-refresh /
     background eviction. Uses setIfBlank semantics inside restore(), so
     a fresh PaxMemory chip-pick or a Quick-Booking hand-off always wins.
     Prune first to avoid resurrecting anything older than 6h. */
  try { CheckoutDraft.prune(); if (!isCounterSale()) CheckoutDraft.restore(); } catch (e) {}   // a desk never inherits an abandoned customer's typing
  /* Debounced auto-save on every input/change inside the checkout form,
     so a tab that dies mid-typing preserves what was already there. */
  try {
    var _coDraftTimer;
    var _coDraftSave = function () {
      clearTimeout(_coDraftTimer);
      _coDraftTimer = setTimeout(function () { CheckoutDraft.save(); }, 350);
    };
    var _coDraftRoot = $('#coStep1');
    if (_coDraftRoot) {
      _coDraftRoot.addEventListener('input',  _coDraftSave);
      _coDraftRoot.addEventListener('change', _coDraftSave);
    }
    /* #paxRows may live outside #coStep1 in some layouts — bind it too, no-op
       if it's already inside (event handlers on the same element are
       distinct objects; browsers do not dedupe automatically but the
       500ms debounce collapses duplicate ticks into one save). */
    var _coDraftPax = $('#paxRows');
    if (_coDraftPax && (!_coDraftRoot || !_coDraftRoot.contains(_coDraftPax))) {
      _coDraftPax.addEventListener('input',  _coDraftSave);
      _coDraftPax.addEventListener('change', _coDraftSave);
    }
  } catch (e) {}
  function updateCoSummary() {
    var names = [];
    $$('#paxRows .pxName').forEach(function (n) { if (n.value.trim()) names.push(n.value.trim()); });
    var nm = names.length ? names.join(', ')
             : ((window.SHG_QUICK && window.SHG_QUICK.name) || t('coPax') || 'Passenger');
    var elN = $('#bpName'); if (elN) elN.textContent = nm;
    var elR = $('#bpRoute'); if (elR) elR.textContent = (rOut.from || '') + ' → ' + (rOut.to || '');
    var elM = $('#bpMeta'); if (elM) elM.textContent = fmtDate(out.date) + ' · ' + out.seats.length + ' seat' + (out.seats.length > 1 ? 's' : '') + ' · ' + seatLabelJoin(out.seats, rOut.type, out.bookingType);
    var elA = $('#bpAmt'), pa = $('#payAmount'); if (elA && pa) elA.textContent = pa.textContent;
    /* Sticky recap in the step-1 action bar (17 Sep 2026): route · seats ·
       amount — step 1 otherwise shows no amount at all. data-val is the
       tween's true target (flipNumber), so a mid-animation read never
       leaves a half-way number here. */
    var rc = $('#coRecap');
    if (rc) {
      var dv = pa ? pa.getAttribute('data-val') : null;
      /* 26 Nov 2026 (fx2 #24): data-val holds the NPR figure when NPR is the pay money - label it NPR, not ₹ */
      var amt = (dv != null && dv !== '' && !isNaN(parseInt(dv, 10))) ? (coCur() === 'NPR' ? coNpr : inr)(parseInt(dv, 10)) : ((pa && pa.textContent) || '');
      rc.textContent = (rOut.from || '') + ' → ' + (rOut.to || '') + ' · ' + seatLabelJoin(out.seats, rOut.type, out.bookingType) + (amt ? ' · ' + amt : '');
    }
  }
  $$('#paxRows .pxName').forEach(function (n) { n.addEventListener('input', updateCoSummary); });
  updateCoSummary();

  /* Feature A — warn inline the moment a chosen gender clashes with a
     shared-cabin lock, so the passenger fixes it here instead of being
     rejected (server-side) at submit. One delegated listener on #paxRows. */
  (function () {
    const pr = $('#paxRows');
    if (!pr || pr.__glBound) return;
    pr.__glBound = true;
    pr.addEventListener('change', function (e) {
      const sel = e.target.closest && e.target.closest('.pxGender');
      if (!sel) return;
      const row = sel.closest('.pax-row'); if (!row) return;
      const g = sel.value;
      const lockFor = function (seat, leg) {
        /* A private cabin is the party's own — exempt from the shared-cabin
           gender rule server-side (Seats::isSharedBooking), and the client's
           unitKeyJS reads a private label as a bed (D5-09). */
        if (!seat || !leg || leg.bookingType === 'private') return 'none';
        return (unitGenderLocksFor(leg.routeId, leg.date)[unitKeyJS(seat)]) || 'none';
      };
      /* Operator's women-only seats (server list; enforced at sale time since
         4 Sep 2026 for sharing/seater bookings) — warn here, before submit. */
      const femFor = function (seat, leg) {
        if (!seat || !leg || leg.bookingType === 'private') return false;
        const sn = SeatSrv.snap(leg.routeId, leg.date, leg.bookingType) || SeatSrv.snap(leg.routeId, leg.date);
        const list = (sn && Array.isArray(sn.female) && sn.female.length) ? sn.female
          : (CONFIG.femaleSeats[(routeById(leg.routeId) || {}).type] || []);
        return list.indexOf(seat) >= 0;
      };
      const checks = [
        { seat: row.getAttribute('data-seat'), leg: Flow.legs[0] },
        { seat: row.getAttribute('data-ret-seat'), leg: Flow.legs[1] || null },
      ];
      let msg = '';
      /* 26 Nov 2026 (fx2 #14): the refusal in the customer's language (it was English + a Nepali
         tag, no Hindi). Its own keys - the seat map's text says "tap 👩 Woman", a button this
         form does not have. */
      const warnMsg = (key, c) => '⚠️ ' + tf(key, { s: seatLabel(c.seat, (routeById(c.leg.routeId) || {}).type, c.leg.bookingType) });
      for (let j = 0; j < checks.length; j++) {
        const lk = lockFor(checks[j].seat, checks[j].leg);
        if (lk === 'female_only' && g === 'Male') { msg = warnMsg('coWomenOnly', checks[j]); break; }
        if (lk === 'male_only' && g === 'Female') { msg = warnMsg('coMenOnly', checks[j]); break; }
        if (g === 'Male' && femFor(checks[j].seat, checks[j].leg)) { msg = warnMsg('coWomenOnly', checks[j]); break; }
      }
      let warn = row.querySelector('.gender-lock-warn');
      if (msg) {
        if (!warn) { warn = document.createElement('div'); warn.className = 'gender-lock-warn'; warn.style.cssText = 'grid-column:1/-1;color:var(--bad);font-size:12px;font-weight:600;margin-top:4px'; row.appendChild(warn); }
        warn.textContent = msg; sel.style.borderColor = 'var(--bad)';
      } else if (warn) { warn.remove(); sel.style.borderColor = ''; }
    });
  })();

  /* Fare breakdown + payable amount (no surprise charges).
     Loyalty: a signed-in user's tier discount is applied automatically;
     point redemption is opt-in (checkbox). Both recompute in one place. */
  const f = calcFare(legs);
  const st = S();
  /* Loyalty preview from the SERVER's points only (8 Oct 2026, D4-04 stopgap):
     the browser-local tally drifted from users.loyalty_points, so a customer
     could pay a UPI amount the server never charged. USER.points comes from
     api/otp.php — 0 unless the WhatsApp code proved the number. A guest (and
     the desk) sees no points at all. */
  const me = (!isCounterSale() && typeof USER !== 'undefined' && USER && USER.phone)
    ? { phone: USER.phone, loyaltyPoints: Math.max(0, Math.floor(Number(USER.points) || 0)) }
    : null;
  const tierInfo = me ? tierFor(me.loyaltyPoints || 0) : null;
  const redeemCfg = CONFIG.booking.loyaltyRedeem;
  Flow.usePoints = false;

  /* Cabin fare for sleeper legs */
  const cabinLegs = legs.filter(l => l.bookingType && l.cabinType);
  let cabinTotal = 0;
  const cabinRows = cabinLegs.map(l => {
    const cf = calcCabinFare(l.cabinType, l.bookingType, l.seats.length, true, (routeById(l.routeId) || {}).to, l.fareOverride, l.stopFare);
    cabinTotal += cf.total;
    return '<div class="sum-row"><span>' + cf.emoji + ' ' + cf.label + '</span><b>' + inr(cf.total) + '</b></div>'
      + (l.sharingTier ? '<div class="sum-row"><span>' + esc(t('rowShareTier')) + '</span><b>' + sharingTierLabel(l.sharingTier) + '</b></div>' : '')
      + (cf.saved > 0 ? '<div class="sum-row disc"><span>🌐 ' + esc(t('rowOnlineDisc')) + '</span><b>− ' + inr(cf.saved) + '</b></div>' : '')
      /* Fare by passenger count — "2 passengers × ₹2,000" — so the total is never a surprise. */
      + '<div class="sum-row"><span>' + tf('rowPaxFare', { n: l.seats.length, f: inr(cf.perPerson) }) + '</span><b>' + inr(cf.total) + '</b></div>';
  }).join('');
  const useCabin = cabinLegs.length > 0;
  const fareBase = useCabin ? cabinTotal : f.total;

  /* Cabin Intelligence — VIP gold theme on the checkout pay card when any
     leg is a private cabin. Null-safe: non-sleeper flows clear both. */
  const coView = $('#view-checkout');
  if (coView) {
    const hasPrivateLeg = cabinLegs.some(l => l.bookingType === 'private');
    coView.classList.toggle('premium-mode', hasPrivateLeg);
    coView.classList.toggle('sharing-mode', !hasPrivateLeg && cabinLegs.some(l => l.bookingType === 'sharing'));
  }

  /* The office's running offer (Admin → Offers, auto-apply; 6 Oct 2026) —
     the SAME rule Fare::couponDiscount() applies at the sale: percent/flat,
     the max, the minimum, and "booked N hours before departure" against the
     first leg's bus time. Without it the UPI amount here was the full fare
     while the server charged the offer price. */
  const offerFor = (amount) => {
    const list = (window.SHG_BOOT && Array.isArray(window.SHG_BOOT.offers)) ? window.SHG_BOOT.offers : [];
    if (!list.length || !(amount > 0)) return { amt: 0, title: '' };
    const l0 = legs[0] || {};
    const r0 = routeById(l0.routeId) || {};
    const hm = (String(l0.depTime || r0.depTime || '').match(/(\d{1,2}):(\d{2})/) || [null, '00', '00']);
    const dep = Date.parse(String(l0.date || '') + 'T' + String(hm[1]).padStart(2, '0') + ':' + hm[2] + ':00+05:30');
    let best = { amt: 0, title: '' };
    list.forEach((o) => {
      if (!(Number(o.value) > 0) || amount < Number(o.min || 0)) return;
      const h = Number(o.ahead) || 0;
      if (h > 0 && (isNaN(dep) || dep - Date.now() < h * 3600000)) return;
      let a = o.type === 'percent' ? Math.round(amount * Number(o.value) / 100) : Number(o.value);
      if (Number(o.max) > 0) a = Math.min(a, Number(o.max));
      a = Math.min(a, amount);
      if (a > best.amt) best = { amt: a, title: String(o.title || o.code || '') };
    });
    return best;
  };

  /* 16 Nov 2026 (P4-5d): the return-journey discount, as Fare::quote() takes it -
     after the group discount, before the offer. Flow.returnPct is set only by the
     server's answer (askReturn below) and only while the office has switched
     return_discount_pct on; 0 = nothing changes on this page. */
  Flow.returnPct = 0; Flow.returnFor = '';
  const returnBase = useCabin ? fareBase : Math.max(0, f.base - f.discount);
  const checkoutTotals = () => {
    const retDisc = Flow.returnPct > 0 ? Math.min(returnBase, Math.round(returnBase * Flow.returnPct / 100)) : 0;
    const offer = offerFor(fareBase - retDisc);
    const afterOffer = fareBase - retDisc - offer.amt;
    const tierDisc = (CONFIG.loyaltyTierDiscountOn && tierInfo && tierInfo.tier.discountPct > 0) ? Math.round(afterOffer * tierInfo.tier.discountPct / 100) : 0;
    const afterTier = afterOffer - tierDisc;
    const red = Flow.usePoints ? loyaltyRedemption(me, (me && me.loyaltyPoints) || 0, afterTier) : { points: 0, rupees: 0 };
    return { tierDisc: tierDisc, tierName: tierInfo ? tierInfo.tier.icon + ' ' + tierInfo.tier.name : '',
             retDisc: retDisc,
             offerDisc: offer.amt, offerTitle: offer.title,
             points: red.points, pointsValue: red.rupees, total: Math.max(1, afterTier - red.rupees),
             fareBad: !fareOk(fareBase) };
  };

  /* Number-flip: tween a money element from its current value to the new
     one (easeOutCubic, ~450ms). Re-entrancy-safe (cancels an in-flight
     tween), reads the true target from data-val so rapid changes don't
     accumulate rounding, mirrors an optional second element (the
     boarding-pass summary), and honours prefers-reduced-motion. */
  const flipNumber = (el, to, fmt, mirror) => {
    if (!el) return;
    fmt = fmt || (v => String(Math.round(v)));
    to = Math.round(to);
    let from = parseInt(String(el.getAttribute('data-val') != null ? el.getAttribute('data-val') : el.textContent).replace(/[^0-9.\-]/g, ''), 10);
    if (isNaN(from)) from = to;
    el.setAttribute('data-val', String(to));
    if (mirror) mirror.setAttribute('data-val', String(to));
    const reduce = window.matchMedia && window.matchMedia('(prefers-reduced-motion: reduce)').matches;
    if (reduce || from === to) { el.textContent = fmt(to); if (mirror) mirror.textContent = fmt(to); return; }
    if (el._flipRAF) cancelAnimationFrame(el._flipRAF);
    const dur = 450; let start = null;
    const step = (ts) => {
      if (start === null) start = ts;
      const p = Math.min(1, (ts - start) / dur);
      const eased = 1 - Math.pow(1 - p, 3);
      const val = Math.round(from + (to - from) * eased);
      el.textContent = fmt(val);
      if (mirror) mirror.textContent = fmt(val);
      if (p < 1) { el._flipRAF = requestAnimationFrame(step); }
      else { el.textContent = fmt(to); if (mirror) mirror.textContent = fmt(to); el._flipRAF = null; }
    };
    el._flipRAF = requestAnimationFrame(step);
  };

  const updatePayment = () => {
    const x = checkoutTotals();
    let rows = useCabin ? cabinRows : fareRowsHTML(f);
    if (x.retDisc > 0) rows += '<div class="sum-row disc"><span>↩️ फिर्ती छुट · Return journey (' + Flow.returnPct + '%)</span><b>− ' + inr(x.retDisc) + '</b></div>';
    if (x.offerDisc > 0) rows += '<div class="sum-row disc offer-row"><span>🪔 ' + esc(x.offerTitle) + '</span><b>− ' + inr(x.offerDisc) + '</b></div>';
    if (x.tierDisc > 0) rows += '<div class="sum-row disc"><span>' + tf('loyRowTier', { t: tierInfo.tier.icon + ' ' + tierInfo.tier.name }) + '</span><b>− ' + inr(x.tierDisc) + '</b></div>';
    if (x.pointsValue > 0) rows += '<div class="sum-row disc"><span>' + t('loyRowPoints') + ' (' + x.points + ')</span><b>− ' + inr(x.pointsValue) + '</b></div>';
    /* opt-in points checkbox — only when the user has enough points */
    if (me && (me.loyaltyPoints || 0) >= redeemCfg.points) {
      const preview = loyaltyRedemption(me, me.loyaltyPoints, f.total - x.tierDisc);
      rows += '<label class="loy-use"><input type="checkbox" id="loyUseChk"' + (Flow.usePoints ? ' checked' : '') + '> '
        + tf('loyUseChk', { p: preview.points, a: inr(preview.rupees) }) + '</label>';
    }
    /* Math.max(1, …) above would turn a fare that failed to load into a
       payable ₹1; say so instead and let submitBooking refuse. */
    $('#coFareRows').innerHTML = x.fareBad
      ? '<div class="sum-row total"><span style="color:var(--bad)">' + esc(t('fareNA')) + '</span><b>—</b></div>'
      : rows + '<div class="sum-row total"><span>' + t('rowTotal') + '</span><b>' + inr(x.total) + '</b></div>';
    const chk = $('#loyUseChk');
    if (chk) chk.onchange = () => { Flow.usePoints = chk.checked; updatePayment(); };
    // 25 Nov 2026 (wx1-a): the chosen money big, the other small (NPR at CONFIG.nprPerInr, the estimate the eSewa panel uses)
    const coNp = coCur() === 'NPR';
    flipNumber($('#payAmount'), coNp ? Math.round(x.total * CONFIG.nprPerInr) : x.total, x.fareBad ? (() => '—') : (coNp ? coNpr : inr), $('#bpAmt'));
    $('#payAmountNpr').textContent = x.fareBad ? '' : (coNp ? '≈ ' + inr(x.total) : nprEst(x.total));
    const codEl = $('#codAmount'); if (codEl) codEl.textContent = x.fareBad ? '—' : (coNp ? coNpr(Math.round(x.total * CONFIG.nprPerInr)) : inr(x.total));   // fx2 #25
    if (typeof updateCoSummary === 'function') updateCoSummary();
    coAdvPaint();   // app1226: the balance follows the fare

    /* — UPI panel — */
    $('#upiIdText').textContent = st.upiId;
    const upiUrl = 'upi://pay?pa=' + encodeURIComponent(st.upiId).replace(/%40/g,'@') + '&pn=' + encodeURIComponent(st.upiName) + '&am=' + x.total + '&cu=INR&tn=' + encodeURIComponent('Bus ' + Flow.draftId);
    const dl = $('#upiDeepLink'); if (dl) dl.href = upiUrl;
    /* UPI app buttons (13 Sep 2026): an iPhone has no system handler for
       upi://, so the generic link often does nothing there; each app's own
       scheme does. Android keeps the generic chooser and gets the same
       shortcuts (GPay's Android scheme is tez://). Same amount, same note. */
    const upiApps = $('#upiApps');
    if (upiApps) {
      const qs = upiUrl.split('?')[1] || '';
      const ios = /iPhone|iPad|iPod/i.test(navigator.userAgent || '');
      const apps = [['GPay', ios ? 'gpay://upi/pay?' : 'tez://upi/pay?', '🟢'], ['PhonePe', 'phonepe://pay?', '🟣'], ['Paytm', 'paytmmp://pay?', '🔵']];
      upiApps.innerHTML = '<span class="upi-apps-lbl">' + esc(t('payApps')) + '</span>'
        + apps.map(a => '<a class="upi-app" href="' + esc(a[1] + qs) + '"><i aria-hidden="true">' + a[2] + '</i>' + a[0] + '</a>').join('');
    }
    if (CONFIG.customQrImage) { $('#qrImg').src = CONFIG.customQrImage; }
    else makeQR(upiUrl, 220).then(url => { if (url) $('#qrImg').src = url; else $('#qrImg').alt = 'QR unavailable — pay to the UPI ID shown below'; });

    /* — eSewa panel — default receiver Dileep Sunar; official QR image
       (esewa-qr.jpg beside the HTML) wins, else an info-QR is generated */
    const nprAmt = Math.round(x.total * CONFIG.nprPerInr);
    $('#esewaAmt').textContent = 'NPR ' + nprAmt.toLocaleString('en-IN');
    const eqi = $('#esewaQrImg');
    /* pay1 E1-a (pay_one_page_on): the company's own Nepal QR (the NP default of Payment Management - today
       Fonepay), its payee and wallet word - the same source as the ticket's pay QR (tkGoldPay) - never the
       personal eSewa id, and no made-up info-QR */
    const bsNp = (window.SHG_BOOT && SHG_BOOT.settings) || {};
    if (coNpQr()) {   // a Nepal sale only (रू NPR): see coNpQr
      const npKindC = String(bsNp.nepal_pay_qr_kind || 'eSewa');
      $('#esewaIdText').textContent = (bsNp.nepal_esewa_id ? String(bsNp.nepal_esewa_id) + ' · ' : '') + npKindC + ' QR';
      eqi.onerror = null; eqi.src = String(bsNp.nepal_esewa_qr_url); eqi.alt = npKindC + ' QR';
      const cpE = $('#copyEsewaBtn'); if (cpE) cpE.hidden = !bsNp.nepal_esewa_id;
      return;
    }
    if (coOnePay()) {   // back to ₹ INR after रू: the India eSewa id below, its copy button shown again
      const cpE = $('#copyEsewaBtn'); if (cpE) cpE.hidden = false;
      eqi.alt = 'eSewa payment QR code';
    }
    $('#esewaIdText').textContent = st.esewaId + ' (' + (st.esewaName || CONFIG.esewaName) + ')';
    const esewaPayload = 'eSewa|' + st.esewaId + '|' + st.esewaName + '|NPR ' + nprAmt + '|Bus ' + Flow.draftId;
    if (CONFIG.customEsewaQrImage) {
      eqi.onerror = () => { eqi.onerror = null; makeQR(esewaPayload, 220).then(url => { if (url) eqi.src = url; }); };
      eqi.src = CONFIG.customEsewaQrImage;
    } else {
      makeQR(esewaPayload, 220).then(url => { if (url) eqi.src = url; });
    }
  };
  Flow.checkoutTotals = checkoutTotals;   // submitBooking reads the same maths
  coCurChips(rOut, updatePayment);         // 25 Nov 2026 (wx1-a): ₹ INR | रू NPR (before the first paint)
  updatePayment();

  /* 16 Nov 2026 (P4-5d): ask the server once per mobile + bus whether this booking is
     a return journey (api/quote.php {returnCheck}). Only while the office's public
     return_discount_pct is above 0 and for a one-bus booking; the number asked about is
     the one the booking will carry (a signed-in customer's own, unless booking for
     somebody else). submitBooking sends returnSeen only when the row was shown. */
  const retOn = (() => { try { return Number(window.SHG_BOOT.settings.return_discount_pct) > 0; } catch (e) { return false; } })();
  const askReturn = () => {
    if (!retOn || legs.length !== 1 || !legs[0]) return;
    const own = (typeof USER !== 'undefined' && USER && USER.phone && !(typeof shgForOther === 'function' && shgForOther()));
    const p = digits(own ? USER.phone : (($('#cPhone') || {}).value || '')).slice(-10);
    const key = p + '|' + legs[0].routeId + '|' + legs[0].date + '|' + (legs[0].sid || 0);
    if (p.length !== 10) {
      if (Flow.returnPct) { Flow.returnPct = 0; Flow.returnFor = ''; updatePayment(); }
      return;
    }
    if (key === Flow.returnFor) return;
    Flow.returnFor = key;
    shgApi.post('/quote.php', { returnCheck: 1, phone: p, routeCode: legs[0].routeId, travelDate: legs[0].date, scheduleId: legs[0].sid || 0 })
      .then((r) => {
        if (Flow.returnFor !== key) return;   // the number changed meanwhile
        const pct = Math.max(0, Math.min(100, Number(r && r.returnPct) || 0));
        if (pct !== Flow.returnPct) { Flow.returnPct = pct; updatePayment(); }
      })
      .catch(() => { if (Flow.returnFor === key) Flow.returnFor = ''; });
  };
  if (retOn) {
    const rp = $('#cPhone');
    if (rp) {
      // one listener per field: a re-rendered checkout replaces the last one's
      if (rp._shgRet) { rp.removeEventListener('blur', rp._shgRet); rp.removeEventListener('change', rp._shgRet); }
      rp._shgRet = askReturn;
      rp.addEventListener('blur', askReturn); rp.addEventListener('change', askReturn);
    }
    askReturn();
  }

  setPayMethod(PAY_METHOD);
  $('#payMethodUpi').onclick = () => setPayMethod('upi');
  $('#payMethodEsewa').onclick = () => setPayMethod('esewa');
  $('#payMethodLink').onclick = () => setPayMethod('link');
  $('#payMethodCod').onclick = () => setPayMethod('cod');

  const copyText = (txt) => {
    const tmp = document.createElement('textarea'); tmp.value = txt;
    document.body.appendChild(tmp); tmp.select();
    try { document.execCommand('copy'); toast(t('tCopied')); } catch (e) { toast(txt); }
    tmp.remove();
  };
  $('#copyUpiBtn').onclick = () => copyText(st.upiId);
  $('#copyEsewaBtn').onclick = () => {
    const bsNp = (window.SHG_BOOT && SHG_BOOT.settings) || {};   // pay1 E1-a: the company Nepal QR's own payee, never the personal id
    copyText(coNpQr() ? String(bsNp.nepal_esewa_id || '') : st.esewaId);
  };

  /* Proof tabs: screenshot ⇄ transaction reference */
  const showShot = (on) => {
    $('#tabShot').classList.toggle('on', on); $('#tabUtr').classList.toggle('on', !on);
    $('#panelUtr').classList.toggle('hide', on);
    /* The screenshot-upload card (#ppCard) is the single screenshot control —
       show it on the Screenshot tab, hide it on the UTR tab so a customer on
       the UTR tab can't attach a photo submitBooking() then silently ignores. */
    var ppC = $('#ppCard');
    /* pay1: with "book first" the proof goes on the pay page after booking - never here */
    if (ppC && PAY_METHOD !== 'cod') { ppC.style.display = on && !coBookFirst() ? '' : 'none'; }
  };
  $('#tabShot').onclick = () => showShot(true);
  $('#tabUtr').onclick = () => showShot(false);

  /* §2: screenshot proof is captured by the single #ppCard uploader (ppSetupCard),
     which writes Flow.shotThumb. Reset BOTH the payload and the card's view on each
     render so a re-entered checkout never shows a stale "Screenshot Ready" card with
     an empty payload. */
  ppResetCard();

  $('#checkoutBackBtn').onclick = () => {
    const li = Flow.legs.length - 1;
    const leg = Flow.legs[li];
    Flow.legIndex = li;
    Flow.route = routeById(leg.routeId);
    Flow.scheduleId = leg.sid || 0;   // back onto the same departure (extra bus or daily)
    Flow.seats = leg.seats.slice();
    location.hash = '#/seats';
  };
  $('#submitBookingBtn').onclick = submitBooking;
  startHoldTicker();

  /* Hold keep-alive (4 Sep 2026): a traveller who is actively filling the
     form no longer loses the seats at the 30-minute mark. Every 8 minutes,
     while this checkout is on screen, the tab is visible and the person has
     touched the page in the last 5 minutes, the same holds are re-asserted
     (the server extends expires_at for the same token). An idle or
     backgrounded tab is left to expire exactly as before. */
  clearInterval(window._shgHoldKeep);
  window._shgHoldKeep = setInterval(function () {
    if ((location.hash || '') !== '#/checkout') { clearInterval(window._shgHoldKeep); return; }
    if (document.hidden) return;
    if (typeof LAST_ACTIVITY !== 'undefined' && (Date.now() - LAST_ACTIVITY) > 5 * 60000) return;
    if ((DB.locks || []).some(l => l.sid === SID)) SeatLock.schedule();
  }, 8 * 60000);

  /* Payment Proof Card — populate WhatsApp & Email links with booking details */
  ppUpdateLinks();
  var ppCard = $('#ppCard');
  if (ppCard) {
    var isCodMode = PAY_METHOD === 'cod';
    var shotTabOn = $('#tabShot') ? $('#tabShot').classList.contains('on') : true;
    ppCard.style.display = (isCodMode || !shotTabOn || coBookFirst()) ? 'none' : '';   // pay1: book first = proof on the pay page
  }

  /* §1 two-step: wire the Continue / Edit-details nav and open on step 1. The
     step panels are hidden/shown (never re-rendered), so switching back to
     details never loses entered data. */
  var coCont = $('#coContinueBtn'); if (coCont) coCont.onclick = () => coGoStep(2);
  var coBackD = $('#coBackToDetailsBtn'); if (coBackD) coBackD.onclick = () => coGoStep(1);
  /* 1 Oct 2026: the agent code is OPTIONAL for a direct customer. The
     button only clears a typed code (shown while something is typed); the
     old 'OTHER' sentinel is gone — an empty code IS a direct sale. */
  var agOtherBtn = $('#cAgentOther');
  var agCodeIn = $('#cAgentCode');
  if (agOtherBtn && agCodeIn && agCodeIn.tagName === 'INPUT') {
    var agSync = function () { agOtherBtn.hidden = !(agCodeIn.value || '').trim(); };
    agCodeIn.addEventListener('input', agSync); agSync();
    agOtherBtn.onclick = function () {
      agCodeIn.value = ''; agCodeIn.closest('.field').classList.remove('invalid'); agSync(); coSyncContinue();
    };
  }
  var coS1 = $('#coStep1');
  if (coS1 && !coS1._coSynced) { coS1.addEventListener('input', coSyncContinue); coS1.addEventListener('change', coSyncContinue); coS1._coSynced = true; }
  coSyncContinue();
  coGoStep(1);
}

/* Send a payment proof to /api/payment.php, retrying a flaky network (8 Oct
   2026, D4-M1): 3 tries, 1.5 s then 3 s apart. A refusal that a retry cannot
   change (403 not yours, 404, 413/422 a bad file) stops at once. The
   booking's own mobile rides along as `phone` — the server accepts it as the
   owner's proof even when this browser's session has gone. Resolves true /
   false; never throws. */
async function coSendProof(p) {
  const waits = [0, 1500, 3000];
  for (let i = 0; i < waits.length; i++) {
    if (waits[i]) await new Promise(res => setTimeout(res, waits[i]));
    try {
      const fd = new FormData();
      fd.append('pnr', p.pnr);
      fd.append('method', p.method || 'upi');
      fd.append('payerName', p.payerName || '');
      if (p.phone) fd.append('phone', String(p.phone));
      if (p.k) fd.append('k', String(p.k));
      if (p.utr) fd.append('utr', p.utr);
      if (p.amount) fd.append('amount', String(p.amount));   // optional "Amount paid" (9 Oct 2026) - advisory, a person verifies
      if (p.shot) fd.append('screenshot', p.shot, 'payment.jpg');
      await shgApi.postForm('/payment.php', fd);
      return true;
    } catch (e) {
      if (e && [400, 403, 404, 413, 422].indexOf(e.status) >= 0) return false;
    }
  }
  return false;
}
/* Optional "Amount paid" on the proof step (9 Oct 2026, anti-fake). The
   passenger types what their payment app shows; the office queue compares it
   with the fare (PaymentRisk AMOUNT_MISMATCH). Never required, never decides
   anything by itself - a person still verifies every payment. Injected here
   (not in the template) so the field travels with the code that sends it. */
const CO_AMT_TXT = {
  ne: { l: 'तिरेको रकम (₹) — ऐच्छिक', h: 'भुक्तानी एपमा देखिएको रकम लेख्नुहोस्। यसले जाँच छिटो हुन्छ।', p: 'जस्तै 2200' },
  en: { l: 'Amount paid (₹) — optional', h: 'Type the amount your payment app shows. It helps us verify faster.', p: 'e.g. 2200' },
  hi: { l: 'भुगतान राशि (₹) — वैकल्पिक', h: 'पेमेंट ऐप में दिखी राशि लिखें। इससे जाँच जल्दी होगी।', p: 'जैसे 2200' }
};
function coEnsureAmountField() {
  const sec = document.getElementById('proofSection');
  if (!sec) return;
  const tx = CO_AMT_TXT[(typeof LANG !== 'undefined' && CO_AMT_TXT[LANG]) ? LANG : 'ne'];
  let wrap = document.getElementById('paidAmtField');
  if (!wrap) {
    wrap = document.createElement('div');
    wrap.className = 'field';
    wrap.id = 'paidAmtField';
    wrap.style.margin = '10px 0 0';
    wrap.innerHTML = '<label for="paidAmtInput"></label><input id="paidAmtInput" inputmode="decimal" autocomplete="off" maxlength="9"><small class="hint" style="display:block;margin-top:4px;font-size:12px;color:var(--muted)"></small>';
    const anchor = sec.querySelector('.verify-note');
    if (anchor) sec.insertBefore(wrap, anchor); else sec.appendChild(wrap);
    wrap.querySelector('input').addEventListener('input', function () { this.value = this.value.replace(/[^\d.]/g, '').slice(0, 9); });
  }
  wrap.querySelector('label').textContent = tx.l;
  wrap.querySelector('input').placeholder = tx.p;
  wrap.querySelector('small').textContent = tx.h;
}
function coClaimedAmount() {
  const el = document.getElementById('paidAmtInput');
  const v = el ? parseFloat(String(el.value || '').replace(/[^\d.]/g, '')) : NaN;
  return (isFinite(v) && v > 0 && v < 1000000) ? String(Math.round(v * 100) / 100) : '';
}
/* "Resend payment proof" on the ticket's red band: the saved UTR or the
   saved screenshot again; with neither, the full proof form. */
async function coResendProof(id) {
  const b = DB.bookings.find(x => x.id === id); if (!b) return;
  const pp = b.proofPending || {};
  const pay = b.payment || {};
  const utr = pp.utr || pay.utr || '';
  let shot = null;
  try { if (!utr && pay.shotThumb) shot = shgApi.dataUrlToBlob(pay.shotThumb); } catch (e) { shot = null; }
  if (!utr && !shot) { if (typeof pvOpenForm === 'function') pvOpenForm(b.id); return; }
  const btn = $('#proofResendBtn');
  const label = btn ? btn.textContent : '';
  if (btn) { btn.disabled = true; btn.textContent = t('subBtnBusy'); }
  const ok = await coSendProof({ pnr: b.id, method: pp.method || pay.method || 'upi', payerName: ((b.passengers || [])[0] || {}).name || '',
    utr: utr, shot: shot, phone: digits((b.contact && b.contact.phone) || ''), k: b.dlKey || '' });
  if (ok) {
    b.proofPending = null;
    persist('bookings');
    toast(t('proofResent'));
    if ((location.hash || '') === '#/ticket/' + b.id) renderStatus(b.id);
  } else {
    if (btn) { btn.disabled = false; btn.textContent = label; }
    toast(t('errProofUpload'));
  }
}
window.coResendProof = coResendProof;

/* Validate everything, save the booking as PENDING, go to status page.
   🔁 PAYMENT UPGRADE PATH: to use Razorpay/PhonePe (or the eSewa API)
   later, collect payment here via their SDK, set payment.status =
   'verified' on success and skip the manual proof — the rest of the
   flow stays identical. */
async function submitBooking() {
  const legs = Flow.legs;
  const out = legs[0]; if (!out) return;
  const ret = legs[1] || null;
  let ok = true;

  /* §1: run the shared step-1 details validator — identical checks to the
     Continue-to-Payment gate, so the two entry points never drift. */
  const dv = validateCheckoutDetails();
  const passengers = dv.passengers;
  const phone = dv.phone, email = dv.email, idNum = dv.idNum;
  const phoneVal = dv.phoneVal;
  if (dv.blocked) {
    toast('⛔ ' + tf('tBlockedNum', { p: S().phone }));
    SFX.error(); shgHaptic('error');
    return;
  }
  if (!dv.ok) ok = false;

  /* Payment proof: screenshot / transaction ref / COD (no proof needed) */
  const isCod = PAY_METHOD === 'cod';
  const isLink = PAY_METHOD === 'link';
  const usingShot = $('#tabShot').classList.contains('on');
  const utr = $('#utrInput').value.trim();
  const utrOk = /^[A-Za-z0-9-]{8,22}$/.test(utr);
  const bookFirst = coBookFirst() && !isCod;   // pay1 E1-b: book now, pay on the one page next (no proof gate here)
  let payMode = '', payUtr = '', payShot = '';
  if (isCod) {
    payMode = 'cod';
  } else if (bookFirst) {
    payMode = 'later';
  } else if (usingShot) {
    if (!Flow.shotThumb) { toast(t('tShotNeed')); ok = false; }
    payMode = 'screenshot'; payShot = Flow.shotThumb;
  } else {
    $('#utrInput').closest('.field').classList.toggle('invalid', !utrOk);
    if (!utrOk) ok = false;
    payMode = 'utr'; payUtr = utr;
  }
  if (!ok) {
    /* If a details field is the problem, jump back to step 1 so the hidden
       passenger/contact form (and its error cues) are visible again; when
       the details are fine the blocker is the payment proof (UTR /
       screenshot) — say THAT instead of a generic "check the fields". */
    if (!dv.ok) {
      if (Flow.coStep === 2) coGoStep(1);
      setTimeout(function () { coFixToast(dv); }, 200);
    } else {
      toast(t('tFixFields') + '  →  UTR / भुक्तानी प्रमाण');
      setTimeout(coScrollInvalid, 200);
    }
    return;
  }

  /* ic1: a typed advance below the smallest one - said here, before anything is sent */
  if (coAdvLow()) {
    toast('कम्तीमा ' + inr(coAdvMin()) + ' अग्रिम लेख्नुहोस् · Pay at least ' + inr(coAdvMin()));
    const ai = $('#coAdvIn'); if (ai) { ai.scrollIntoView({ behavior: 'smooth', block: 'center' }); ai.focus({ preventScroll: true }); }
    return;
  }

  /* Duplicate-booking guard: same phone + route + date already active →
     warn (non-blocking), don't silently allow an accidental double. */
  const dup = DB.bookings.find(x => x.id !== Flow.draftId
    && digits(x.contact && x.contact.phone) === phoneVal
    && x.routeId === out.routeId && x.date === out.date
    && (x.status === 'pending' || x.status === 'confirmed'));
  /* A staff counter sells to the same number all day (a family's tickets,
     the office number for a blank phone) — the double-booking question is
     noise there and it stops a bulk sale dead. Staff skip it (6 Sep 2026). */
  const staffSale = !!(window.SHG_BOOT && window.SHG_BOOT.staff && window.SHG_BOOT.staff.canSell);
  if (dup && !staffSale && !confirm(tf('dupAsk', { id: dup.id }))) return;

  /* Last-moment safety: were any of these seats taken meanwhile? */
  const clash = [];
  legs.forEach(l => {
    const taken = bookedSeatsFor(l.routeId, l.date).concat(lockedSeatsFor(l.routeId, l.date));
    l.seats.forEach(s => { if (taken.indexOf(s) >= 0 && clash.indexOf(s) < 0) clash.push(s); });
  });
  if (clash.length) {
    toast(tf('tSeatGone', { s: seatLabelJoin(clash, (routeById(out.routeId) || {}).type, out.bookingType) }));
    const lg = legs[0];
    Flow.legIndex = 0; Flow.route = routeById(lg.routeId); Flow.scheduleId = lg.sid || 0; Flow.seats = []; Flow.legs = [];
    releaseMyLocks();
    location.hash = '#/seats';
    return;
  }

  /* Referral / agent-code tag. In priority order:
     1) Optional #cAgentCode text field the customer typed on this checkout
        (master-prompt §3 — plain string only, server resolves SHG-NNN to
        an admin_id and writes sold_by_admin_id; invalid codes never block
        the booking, they just fall through to a normal direct sale).
     2) A ?ref=CODE affiliate link (legacy referral-agent path).
     3) A signed-in customer-side agent (users.role='agent'), the old
        counter-agent-on-web fallback.
     Only the plain string leaves the browser — never any admin_id or
     commission field. */
  const me = USER ? userByPhone(USER.phone) : null;
  const agentCodeEl = $('#cAgentCode');
  let agentCodeInput = agentCodeEl ? (agentCodeEl.value || '').trim().toUpperCase() : '';
  if (agentCodeInput === 'OTHER') agentCodeInput = '';   // legacy sentinel = direct sale
  const refCode = agentCodeInput || pendingRefCode() || (me && me.role === 'agent' ? me.refCode : '');
  // Remember a typed agent code so future searches already surface departed
  // buses (agent late-booking).
  // (persisted below only once the server confirms the code resolved to a real agent)

  const f = calcFare(legs);
  const x = Flow.checkoutTotals ? Flow.checkoutTotals() : { tierDisc: 0, points: 0, pointsValue: 0, total: f.total };
  if (x.fareBad) { toast('⚠️ ' + t('fareNA')); SFX.error(); shgHaptic('error'); return; }

  /* ---- Create the real booking on the server (authoritative) --------
     This is the actual reservation: server-side price quote, the DB-level
     UNIQUE(schedule_id, seat_no) double-booking firewall, and the row the
     staff Admin Panel and ticket/PDF/QR pipeline all read from. Everything
     above this point was client-side pre-validation for instant feedback;
     this call is what actually secures the seats. */
  const submitBtn = $('#submitBookingBtn');
  const submitBtnLabel = submitBtn ? submitBtn.textContent : '';
  if (submitBtn) { submitBtn.disabled = true; submitBtn.textContent = t('subBtnBusy'); submitBtn.classList.add('loading'); }

  /* A signed-in traveller's server session is refreshed before the booking
     is written, so it lands on their account. A GUEST is never signed in by
     the number they type (8 Oct 2026, D4-03) — api/book.php binds the new
     PNR to this browser session instead. Never blocks. */
  if (typeof ensureCustomerSession === 'function') {
    try {
      const leadEl0 = $('#paxRows .pxName');
      await ensureCustomerSession(leadEl0 ? leadEl0.value : '', phoneVal, contactCountry());
    } catch (e) {}
  }

  /* The client's route catalogue uses its own string ids ('r1','r2'...);
     the server's routes table uses numeric ids, joined by route_code
     (which equals that same string). Resolve the real id via the live
     search endpoint right before booking — this also confirms the route
     is still active and gives us its current server-side schedule. */
  const rOut = routeById(out.routeId) || {};
  let realRouteId;
  try {
    // Pass the agent code so the pre-book re-search can still find a bus that
    // has already departed (a valid agent within its 24h window); without this
    // a departed trip would throw errRouteNotFound here.
    const searchRes = await shgApi.post('/search.php', refCode ? { from: rOut.from, to: rOut.to, date: out.date, agentCode: refCode } : { from: rOut.from, to: rOut.to, date: out.date });
    // An extra bus (Bus Calendar) is matched by its schedule id; the daily bus by route code.
    const match = out.sid
      ? (searchRes.results || []).find(rr => rr.scheduleId === out.sid)
      : (searchRes.results || []).find(rr => rr.routeCode === out.routeId && !rr.extraBus);
    if (!match) throw new Error(t('errRouteNotFound'));
    realRouteId = match.routeId;
  } catch (e) {
    if (submitBtn) { submitBtn.disabled = false; submitBtn.textContent = submitBtnLabel; submitBtn.classList.remove('loading'); }
    toast(e.message || t('errRouteVerify'));
    SFX.error(); shgHaptic('error');
    return;
  }

  /* Patient / birami mode flags the lead passenger for priority boarding. */
  if (Flow.patient && passengers[0]) passengers[0].special = 'patient';
  const apiPassengers = passengers.map(p => ({ seat: p.seat, name: p.name, age: p.age, gender: p.gender, special: p.special || undefined }));
  let apiResult;
  const advAsk = coAdvAsk();   // app1226: what the button said
  try {
    apiResult = await shgApi.post('/book.php', {
      advance: advAsk ? String(advAsk) : undefined,
      routeId: realRouteId, travelDate: out.date, seats: out.seats.slice(),
      scheduleId: out.sid || 0,   // extra bus on the same date (Bus Calendar, 5 Sep 2026); 0 = daily bus
      passengers: apiPassengers,
      contact: { phone: phoneVal, email: email.value.trim(), idType: $('#idType').value, idNum: idNum.value.trim(), country: contactCountry(),
        // 4 Oct 2026: optional second WhatsApp number (the other country) - the ticket goes to both.
        altPhone: (($('#cAltPhone') || {}).value || '').replace(/\D/g, '').slice(-10),
        altCountry: (($('#cAltCountry') || {}).value === '91') ? 'IN' : 'NP' },
      // 7 Oct 2026: a signed-in customer booking for somebody else - their
      // number stays the contact and the account gets a copy (api/book.php).
      forOther: typeof shgForOther === 'function' ? shgForOther() : false,
      bookingMode: out.bookingType || 'sharing',
      cabinType: out.cabinType || null,
      sharingTier: out.sharingTier || null,
      // "Other" pickup / drop (17 Sep 2026): the select posts the '__other__'
      // sentinel and the typed text travels in its own field — the server
      // accepts free text only behind the sentinel (BookingService::BOARDING_OTHER).
      boarding: out.boardingOther ? BOARD_OTHER : out.boarding, drop: out.dropOther ? BOARD_OTHER : out.drop,
      boardingOther: out.boardingOther || '', dropOther: out.dropOther || '',
      // Search-origin town; server backfills boarding_stop from it when
      // the client posted an empty boarding (SHG-2026-00056 fix).
      originTown: Flow.from || '',
      pointsRequested: x.points || 0,
      // 16 Nov 2026 (P4-5d): the return-journey discount was on the screen the passenger paid from
      returnSeen: x.retDisc > 0 ? 1 : 0,
      referralCode: refCode,
      paymentMethod: PAY_METHOD,
      isCod: isCod,
      // 25 Nov 2026 (wx1-a): the money the customer chose (api/book.php -> payCurrency; the server freezes NPR)
      cur: coCur(),
      // 5 Oct 2026: where this visitor came from (Google Ads / Facebook / a campaign link), if anywhere.
      ad: (window.ShgAds && window.ShgAds.forBooking) ? window.ShgAds.forBooking() : {}
    });
  } catch (e) {
    if (submitBtn) { submitBtn.disabled = false; submitBtn.textContent = submitBtnLabel; submitBtn.classList.remove('loading'); }
    if (window.ShgCodOtp && ShgCodOtp.handle(e, submitBooking)) return;   // app1 A3: cash booking - WhatsApp code first (26-codotp.js)
    /* pay1 E1-b: these seats are on THIS browser's own unpaid booking (a double tap, a reload) - its pay page, not "seat gone" */
    if (bookFirst && e && e.fields && e.fields.existingPnr && /^\/(?!\/)/.test(String(e.fields.payPage || ''))) {
      toast(String(e.fields.existingPnr) + ' — तिर्ने पेज खुल्दैछ · भुगतान पेज खुल रहा है · Opening its pay page');
      location.href = String(e.fields.payPage);
      return;
    }
    /* Show the SERVER's per-field reason, not the generic top-level message
       (5 Sep 2026): api/book.php returns e.g. {passengers:"Enter a name..."}
       with the top-level "Please check the highlighted fields." — surfacing
       only the top line told a hurried counter nothing. */
    var srvReason = '';
    try { if (e && e.fields && typeof e.fields === 'object') srvReason = Object.keys(e.fields).map(function (k) { return e.fields[k]; }).filter(Boolean).join(' · '); } catch (e2) {}
    toast(srvReason || e.message || t('errBookCreate'));
    SFX.error(); shgHaptic('error');
    /* 5 Oct 2026: a seat the passenger may not take (women-only berth for a
       man) can only be fixed on the seat map - go there, don't leave them
       staring at a form with nothing to change. */
    if (/reserved for women|women-only|महिला/i.test(String(e && e.message || ''))) {
      setTimeout(function () { location.hash = '#/seats'; }, 1600);
    }
    return;
  }

  const pnr = apiResult.pnr;   // the real, permanent booking reference
  /* Google Ads conversion (only when the owner set the id; a counter sale is not an ad sale). */
  if (!apiResult.counter && window.ShgAds) { try { window.ShgAds.booked(pnr, apiResult.total); } catch (e) {} }

  /* Agent-code applied/rejected notice (§3). Server sends only a display
     label like "SHG-027" — never the agent's name, branch, or admin id. */
  if (apiResult.agent) {
    const msgEl = $('#cAgentCodeMsg');
    if (apiResult.agent.applied) {
      const label = apiResult.agent.label || 'Agent code applied';
      if (agentCodeInput && typeof persistAgentCode === 'function') { persistAgentCode(agentCodeInput); }
      toast('🎟️ ' + label + ' · applied');
      if (msgEl) { msgEl.textContent = '✓ ' + label + ' · applied'; msgEl.style.color = 'var(--good)'; msgEl.hidden = false; }
    } else if (agentCodeInput) {
      toast('Agent code not recognised — booked as direct sale.');
      if (msgEl) { msgEl.textContent = 'Agent code not recognised — booked as direct sale.'; msgEl.style.color = 'var(--muted)'; msgEl.hidden = false; }
    }
  }

  /* These berths are sold now. Drop the cached occupancy for every leg so
     the next seat map is drawn from the database, not from the snapshot
     taken before this sale. */
  legs.forEach(l => SeatSrv.invalidate(l.routeId, l.date));

  const ccNow = contactCountry();
  const booking = {
    id: pnr, createdAt: Date.now(), routeId: out.routeId, date: out.date,
    seats: out.seats.slice(),
    passengers: passengers,
    contact: { phone: phoneVal, email: email.value.trim(), idType: $('#idType').value, idNum: idNum.value.trim(),
      cc: ccNow === 'NP' ? '977' : (ccNow === 'IN' ? '91' : '') },
    /* booked in THIS browser (api/book.php remembered the PNR in the session),
       so the cancel modal may offer the cancel directly (D4-03 / identity rule) */
    ownBrowser: true,
    boarding: out.boarding, drop: out.drop,
    farePerSeat: out.fare, baseTotal: f.base, discount: f.discount, fee: f.fee,
    total: apiResult.total,   // server-authoritative amount — may include coupon/tier/points math the client preview approximated
    tierDiscount: x.tierDisc, tierName: x.tierDisc > 0 ? x.tierName : '',
    offerDiscount: x.offerDisc || 0, offerTitle: x.offerDisc > 0 ? x.offerTitle : '',
    pointsUsed: x.points, pointsValue: x.pointsValue,
    pointsBy: (x.points > 0 && USER) ? USER.phone : '',
    referralCode: refCode,
    payment: { method: PAY_METHOD, mode: payMode, utr: payUtr, shotThumb: payShot, status: isCod ? 'cod_pending' : 'pending' },
    status: apiResult.status || 'pending',
    advance: Number(apiResult.advance) || 0,
    codFlag: isCod
  };
  /* 19 Nov 2026 (u3 TK-5): the NPR a Nepal window froze on the sale (book.php), for fbMoney() / tkGoldPay() */
  if (apiResult.fxCurrency) { booking.fxCurrency = String(apiResult.fxCurrency); booking.fxTotal = Number(apiResult.fxTotal) || 0; booking.fxRate = Number(apiResult.fxRate) || 0; }
  if (out.bookingType) {
    booking.bookingType = out.bookingType;
    booking.cabinType = out.cabinType;
    if (out.sharingTier) booking.sharingTier = out.sharingTier;
    const cf = calcCabinFare(out.cabinType, out.bookingType, out.seats.length, true, (routeById(out.routeId) || {}).to, out.fareOverride, out.stopFare);
    booking.cabinFare = cf.total;
    booking.cabinLabel = cf.label;
  }
  /* Points are deducted the moment they're spent; refunded automatically
     if the booking is later rejected or cancelled. */
  if (x.points > 0 && USER && USER.phone) {
    const local = userByPhone(USER.phone);
    if (local) awardPoints(local, -x.points, 'Redeemed at checkout ' + booking.id, booking.id);
    /* the server balance the preview reads (D4-04) */
    try { if (USER && typeof setUser === 'function') setUser(Object.assign({}, USER, { points: Math.max(0, (Number(USER.points) || 0) - x.points) })); } catch (e) {}
  }
  if (ret) booking.ret = { routeId: ret.routeId, date: ret.date, seats: ret.seats.slice(), boarding: ret.boarding, drop: ret.drop, farePerSeat: ret.fare };

  /* ---- Forward the payment proof already collected above ------------
     Non-COD submission is blocked above unless a UTR or screenshot was
     given, so we always have proof to send the instant the booking
     exists. This is what makes it show up in Admin → Verify Payments.
     8 Oct 2026 (D4-M1): the customer has ALREADY PAID at this point, so a
     failed upload is retried (3 tries, 1.5 s / 3 s apart) and, if it still
     fails, the booking remembers it (proofPending) — the ticket shows a red
     "proof NOT received — resend" band that survives a reload, instead of a
     toast that the next toast overwrote and a fake "waiting for
     verification" while the booking quietly expired. */
  let proofOk = true;
  if (!isCod && !bookFirst) {   // pay1 E1-b: nothing was paid yet - the proof goes on the pay page
    /* The uploader already produced this exact jpeg as a Blob. Prefer it:
       dataUrlToBlob() decodes ~200 KB of base64 back into the same bytes,
       and it runs here — on the tap that submits the booking — which is
       the one moment the passenger is watching. Fall back to decoding
       only for a proof restored from a saved draft, where no live Blob
       exists. */
    let shotBlob = null;
    try { if (payMode === 'screenshot' && payShot) shotBlob = (Flow.shotBlob instanceof Blob) ? Flow.shotBlob : shgApi.dataUrlToBlob(payShot); } catch (e) {}
    proofOk = await coSendProof({ pnr: pnr, method: PAY_METHOD, payerName: (passengers[0] && passengers[0].name) || '',
      utr: payMode === 'utr' ? payUtr : '', shot: shotBlob, phone: phoneVal, amount: coClaimedAmount() });
    if (!proofOk) booking.proofPending = { method: PAY_METHOD, mode: payMode, utr: payUtr, at: Date.now() };
  }

  DB.bookings.unshift(booking);
  persist('bookings');
  /* Remember these travellers for next time — only now that the booking
     actually exists on the server, never from a half-filled form. */
  try { PaxMemory.remember(booking); } catch (e) {}
  /* Consumed — the draft is no longer needed and would otherwise linger
     until prune (6h) or a fresh checkout on the same route overwrites it. */
  try { CheckoutDraft.clear(); } catch (e) {}
  releaseMyLocks();

  const id = pnr;
  /* 5 Oct 2026 (owner: "ticket katepachhi Home nathichi next ticket aaos" +
     "naam dohoryaera lekhnu parchha"): remember this sale's bus for the ticket
     screen's Next-ticket button, and start the NEXT passenger clean - the seat
     page's name box was filled once per page life, so every later ticket
     opened with the previous passenger's name in it. */
  try {
    window.SHG_JUST_BOOKED = { pnr: id, at: Date.now(), from: Flow.from || '', to: Flow.to || '',
      date: (Flow.legs && Flow.legs[0] && Flow.legs[0].date) || Flow.date || '', agent: !!(typeof refCode !== 'undefined' && refCode) };
    shgNextPassengerReset();
  } catch (e) {}
  Flow.route = null; Flow.seats = []; Flow.legs = []; Flow.legIndex = 0; Flow.draftId = ''; Flow.fareOverride = 0; Flow.shotThumb = ''; Flow.shotBlob = null;
  Flow.sharingTier = null; Flow.tierManual = false; Flow.patient = false;
  Flow.paxIndividual = false;   // the next party starts under one name again
  /* pay1 E1-b: straight to the one payment page of THIS booking (this browser owns it: api/book.php
     rememberOwnPnr). The "Verify on WhatsApp" card waits for the ticket screen (08-signin.js shg:nudgeNext). */
  if (bookFirst && /^\/(?!\/)/.test(String(apiResult.payPage || ''))) {
    try {
      if (!staffSale) localStorage.setItem('shg:nudgeNext', JSON.stringify({ pnr: id, phone: phoneVal, name: (passengers[0] && passengers[0].name) || '',
        country: (typeof contactCountry === 'function' ? contactCountry() : ''), at: Date.now() }));
    } catch (e) {}
    SFX.success(); shgHaptic('success');
    location.href = String(apiResult.payPage);
    return;
  }
  location.hash = '#/ticket/' + id;
  /* 19 Nov 2026 (u7, LG-2): an app booking by a passenger whose number is not proven yet gets
     ONE "Verify on WhatsApp" card, prefilled (08-signin.js shgVerifyNudge). Never for a staff sale. */
  try {
    if (!staffSale && typeof window.shgVerifyNudge === 'function') {
      window.shgVerifyNudge({ pnr: id, phone: phoneVal, name: (passengers[0] && passengers[0].name) || '',
        country: (typeof contactCountry === 'function' ? contactCountry() : '') });
    }
  } catch (e) {}
  /* One honest message (D4-06 / D4-M1): cash at the counter for COD, the
     proof-not-received warning when the upload failed, else "verifying". */
  if (!isCod && !proofOk) { toast(t('proofFailToast')); SFX.error(); shgHaptic('error'); }
  else { toast(isCod ? t('tSubmittedCod') : t('tSubmitted')); SFX.success(); shgHaptic('success'); }
  /* Notification centre entry (additive — guarded so booking flow never breaks) */
  try {
    if (typeof pushNotif === 'function') {
      if (isCod) pushNotif('🎫', 'Booking submitted · बुकिंग दर्ज', id + ' — COD: बोर्डिङ काउन्टरमा नगद तिर्नुहोस् · काउंटर पर नकद दें · pay cash at the counter before departure.');
      else if (!proofOk) pushNotif('⚠️', 'Payment proof not received · भुक्तानी प्रमाण पुगेन', id + ' — ' + t('proofFailT'));
      else pushNotif('🎫', 'Booking submitted · बुकिंग दर्ज', id + ' — payment under verification · भुक्तानी जाँच हुँदैछ · भुगतान सत्यापित हो रहा है.');
    }
  } catch (e) {}
  // Payment proof was already sent to the server above — no follow-up prompt needed.
  pvLoadEmailJS();
}

/* ================================================================
   [JS] 10. STATUS / TICKET VIEW — letterhead card, QR, cancel with
   refund message, WhatsApp share, print, crew contact.
================================================================ */
/* ================================================================
   TICKET TRUTH — the database decides what a ticket says.

   A ticket's status used to be frozen in this browser at the moment it was
   created. Staff would verify the payment, the bookings row would flip to
   confirmed, and the passenger's screen would still read "Waiting for
   verification" forever — there was no code path that ever asked the server
   again. Clearing the browser lost the ticket outright, and opening it on a
   second device showed "not found" even though the row existed.

   /api/track.php is the authority. It answers a guest with no account as
   long as they can supply the PNR together with the mobile number used at
   booking, which is the verification the no-login flow is built on.
================================================================ */

/* The ticket key out of a keyed download link (D6-03): the app used to throw
   ticketUrl away, so the server PNG / PDF / offline copy only worked while a
   signed-in session lasted. The key is already in every WhatsApp link the
   passenger holds, so keeping it on this device adds no new exposure. */
function dlKeyFrom(u) {
  try { return u ? (new URL(u, location.origin).searchParams.get('k') || '') : ''; } catch (e) { return ''; }
}
/* "+977 98…" / "+91 98…" from the number's own country, never an assumed
   +91 (D6-14). Unknown country = the bare number. */
function fmtContact(b) {
  const p = digits((b && b.contact && b.contact.phone) || '');
  if (!p) return '';
  const cc = String((b && b.contact && b.contact.cc) || '').replace(/\D/g, '');
  return (cc ? '+' + cc + ' ' : '') + p;
}
/* The fields the 8 Oct 2026 payload added (helpers.php shg_customer_payload +
   api/track.php), copied in one place for the adapter and the re-sync. */
function coServerExtras(d, out) {
  return {
    dlKey: dlKeyFrom(d.ticketUrl),
    verifyUrl: d.verifyUrl || null,
    pickupMap: (d.pickupMap === undefined) ? undefined : (d.pickupMap || null),
    delayMin: Math.max(0, Number(d.delayMin) || 0),
    delayNote: String(d.delayNote || ''),
    tripStatus: String(d.tripStatus || (out && out.tripStatus) || ''),
    live_status: (d.live_status && d.live_status.key) ? d.live_status : null,
    depTime: (out && out.depTime) || '',
    arrived: !!d.arrived,
    canRate: !!d.canRate, refund: d.refund || null, ticketPage: String(d.ticketPage || ''), advance: Number(d.advance) || 0,   /* pro1 */
    /* 19 Nov 2026 (u3 TK-5): the NPR a Nepal window froze on this sale (track.php /
       book.php) - 11-pdf-ticket.js fbMoney() prints 'NPR …' from it, tkGoldPay() keeps
       a UPI-amount code off it. undefined = an older server; nothing is guessed. */
    fxCurrency: d.fxCurrency === undefined ? undefined : String(d.fxCurrency || ''),
    fxTotal: d.fxTotal === undefined ? undefined : (Number(d.fxTotal) || 0),
    fxRate: d.fxRate === undefined ? undefined : (Number(d.fxRate) || 0),
    /* 26 Nov 2026 (mp4): this sale's own Nepal pay QR + its payee + wallet word (track.php,
       PayQr::resolve - the issuing desk's QR, else the NP default). undefined = older server. */
    npPay: (d.npPay && d.npPay.url) ? { url: String(d.npPay.url), payee: String(d.npPay.payee || ''), kind: String(d.npPay.kind || 'eSewa') } : undefined,
    /* pay1: the server's pay box (shg_customer_pay_state: its keyed /pay.php link) - the ticket's tap link; one page only */
    pay: (coOnePay() && d.pay && d.pay.url) ? d.pay : undefined,
    /* app1 (A4): "Your bus" (shg_customer_bus_line) - only when the server sends it (ticket_bus_line_on) */
    busLine: d.busLine === undefined ? undefined : (d.busLine || null)
  };
}
/* Turn a track.php payload into the shape the app renders. Used both to
   refresh a known ticket and to recover one this browser has never seen. */
function bookingFromServer(d, phone) {
  const legs = d.legs || [];
  const out  = legs.find(l => l.type === 'outbound') || legs[0] || {};
  const ret  = legs.find(l => l.type === 'return');
  // Per-leg seats when the server sends them (round trips need the split);
  // the flat booking-wide list is the fallback for older responses.
  const seats = ((out.seats && out.seats.length) ? out.seats : (d.seats || [])).slice();
  const b = {
    id: d.pnr,
    currency: d.currency || 'INR',
    paidAmount: Number(d.paidAmount || 0),
    createdAt: (typeof d.createdAt === 'number' && d.createdAt > 0) ? d.createdAt : Date.now(),
    routeId: out.routeCode || '',
    date: out.date || '',
    seats: seats,
    passengers: (d.passengers || []).map(p => ({ seat: p.seat, name: p.name, age: p.age, gender: p.gender, special: p.special || null })),
    contact: { phone: digits(phone || ''), email: '', idType: '', idNum: '', cc: String(d.contactCountry || '').replace(/\D/g, '') },
    boarding: out.boarding || '', drop: out.drop || '',
    farePerSeat: seats.length ? Math.round((d.total || 0) / seats.length) : (d.total || 0),
    baseTotal: d.total || 0, discount: 0, fee: 0, total: d.total || 0,
    payment: {
      method: (d.payment && d.payment.method) || '', mode: '',
      utr: (d.payment && d.payment.utr) || '', shotThumb: '',
      status: (d.payment && d.payment.status) || 'pending',
      reason: (d.payment && d.payment.reason) || ''
    },
    status: d.status,
    codFlag: !!d.isCod,
    ticketNumber: d.ticketNumber || '',
    trackUrl: d.trackUrl || null,
    /* WhatsApp delivery of the ticket (track.php → shg_wa_last, 17 Sep 2026):
       null = nothing sent yet, {ok,last4,status,code} otherwise. 8 Oct 2026:
       also {state:'delivered'|'pending'|'failed'} — ok now means delivered. */
    wa: (d.wa === undefined) ? undefined : (d.wa || null),
    fromServer: true
  };
  /* 26 Nov 2026 (fx2 #2): has the office ANY proof (UTR / screenshot) for this booking?
     Only when the server says so (payment.proof true/false) - an older payload leaves it
     undefined and nothing is guessed. See payNotSent(). */
  if (d.payment && typeof d.payment.proof === 'boolean') b.payment.proof = d.payment.proof;
  Object.assign(b, coServerExtras(d, out));
  if (b.pickupMap === undefined) delete b.pickupMap;
  ['fxCurrency', 'fxTotal', 'fxRate', 'npPay', 'pay', 'busLine'].forEach(k => { if (b[k] === undefined) delete b[k]; });
  if (ret) {
    b.ret = {
      routeId: ret.routeCode || '', date: ret.date || '',
      seats: (ret.seats || []).slice(),
      boarding: ret.boarding || '', drop: ret.drop || '',
      farePerSeat: (ret.seats && ret.seats.length) ? Math.round((d.total || 0) / ((seats.length + ret.seats.length) || 1)) : 0
    };
  }
  return b;
}

/* Re-read one ticket. Returns true when anything the passenger can see
   moved, so the caller knows whether a redraw is worth it. */
async function syncBooking(b) {
  if (!b || typeof b.id !== 'string' || b.id.indexOf('SHG-') !== 0) return false;
  let d;
  try {
    d = await shgApi.post('/track.php', { pnr: b.id, phone: digits((b.contact && b.contact.phone) || '') });
  } catch (e) {
    return false;   // offline, or a locally-created id the server never saw
  }
  if (!d || d.partial) return false;

  let changed = false;
  if (d.status && b.status !== d.status) { b.status = d.status; changed = true; }
  if (typeof d.total === 'number' && b.total !== d.total) { b.total = d.total; changed = true; }
  if (typeof d.paidAmount === 'number' && b.paidAmount !== d.paidAmount) { b.paidAmount = d.paidAmount; changed = true; }
  if (d.currency && b.currency !== d.currency) { b.currency = d.currency; changed = true; }
  if (d.ticketNumber && b.ticketNumber !== d.ticketNumber) { b.ticketNumber = d.ticketNumber; changed = true; }
  /* pro1: refund state, rating, the ticket's own page */
  ['canRate', 'advance', 'ticketPage'].forEach(k => { if (d[k] !== undefined && b[k] !== d[k]) { b[k] = d[k]; changed = true; } });
  if (d.refund !== undefined && JSON.stringify(b.refund || null) !== JSON.stringify(d.refund || null)) { b.refund = d.refund || null; changed = true; }
  if (d.trackUrl !== undefined && b.trackUrl !== (d.trackUrl || null)) { b.trackUrl = d.trackUrl || null; changed = true; }
  if (typeof d.isCod === 'boolean' && !!b.codFlag !== d.isCod) { b.codFlag = d.isCod; changed = true; }
  b.payment = b.payment || {};
  if (d.payment) {
    if (b.payment.utr !== (d.payment.utr || '')) { b.payment.utr = d.payment.utr || ''; changed = true; }
    if (d.payment.status && b.payment.status !== d.payment.status) { b.payment.status = d.payment.status; changed = true; }
    if (d.payment.method && b.payment.method !== d.payment.method) { b.payment.method = d.payment.method; changed = true; }
    /* The rejection reason is what the ticket page shows a customer whose
       payment was refused — without syncing it they only ever see the
       generic fallback. */
    if (b.payment.reason !== (d.payment.reason || '')) { b.payment.reason = d.payment.reason || ''; changed = true; }
    /* fx2 #2: the proof flag flips the ticket from "pay now" to "being checked" - redraw */
    if (typeof d.payment.proof === 'boolean' && b.payment.proof !== d.payment.proof) { b.payment.proof = d.payment.proof; changed = true; }
  }
  /* WhatsApp delivery state (17 Sep 2026) — informational, never flips `changed`
     on its own, the ticket page re-renders itself when it asked for it. */
  if (d.wa !== undefined) b.wa = d.wa || null;
  /* 8 Oct 2026: the ticket key, the keyed verify link, directions, the
     number's country, the office's delay / trip cancellation and the live
     pill — each a visible change on the ticket when it moves. */
  const legs = d.legs || [];
  const out = legs.find(l => l.type === 'outbound') || legs[0] || {};
  const ex = coServerExtras(d, out);
  Object.keys(ex).forEach(k => {
    if (ex[k] === undefined) return;
    if (k === 'dlKey' && !ex[k]) return;            // a pending ticket has no key yet; keep any we hold
    if (k === 'live_status') {                       // "Upcoming in 2h 14m" ticks every minute: redraw only on a new state
      const was = (b.live_status && b.live_status.key) || '';
      b.live_status = ex[k];
      if (was !== ((ex[k] && ex[k].key) || '')) changed = true;
      return;
    }
    if (JSON.stringify(b[k] === undefined ? null : b[k]) !== JSON.stringify(ex[k])) { b[k] = ex[k]; changed = true; }
  });
  if (d.contactCountry !== undefined) {
    const cc = String(d.contactCountry || '').replace(/\D/g, '');
    b.contact = b.contact || {};
    if ((b.contact.cc || '') !== cc && cc) { b.contact.cc = cc; changed = true; }
  }
  return changed;
}

/* Refresh the tickets on screen. Capped so a browser holding a long history
   cannot fire an unbounded burst of requests on every view change.

   The bulk sweep (no ids — the My Bookings list) skips cancelled tickets:
   cancellation is terminal server-side, so re-asking about a whole history of
   them is wasted traffic on a phone. Opening ONE ticket always re-asks,
   whatever this browser thinks its status is — that view is the passenger
   checking a specific claim, and a stale local 'cancelled' is exactly the
   answer they must not be given. */
async function syncBookings(ids) {
  const live = (DB.bookings || []).filter(b =>
    b && typeof b.id === 'string' && b.id.indexOf('SHG-') === 0
    && (ids ? ids.indexOf(b.id) >= 0 : b.status !== 'cancelled'));
  if (!live.length) return false;
  /* P2-3e (16 Nov 2026): the small top-right ring while this is on the way (05-router.js SHGSync). */
  const ring = window.SHGSync;
  if (ring) ring.begin();
  try {
    const res = await Promise.all(live.slice(0, 12).map(syncBooking));
    const changed = res.some(Boolean);
    if (changed) persist('bookings');
    return changed;
  } finally {
    if (ring) ring.end();
  }
}

/* Recover a ticket this browser does not have — a cleared cache, a new
   phone, a booking made at the counter. PNR alone is not enough: it is
   printed on the ticket, so the mobile number used at booking is what
   proves ownership (track.php enforces this server-side too). */
async function recoverBooking(pnr, phone) {
  const d = await shgApi.post('/track.php', { pnr: pnr, phone: digits(phone || '') });
  if (!d || d.partial) {
    throw new Error(t('trkNeedPhone'));
  }
  const b = bookingFromServer(d, phone);
  const at = DB.bookings.findIndex(x => x && x.id === b.id);
  if (at >= 0) DB.bookings[at] = Object.assign({}, DB.bookings[at], b);
  else DB.bookings.unshift(b);
  persist('bookings');
  return b;
}

/* What to print in the ticket's "Payment ref" row. COD has no transaction
   reference at all — it used to fall through to the UPI branch and print
   "UPI · —" on screen, in the PDF and on the printed ticket, which reads as a
   failed online payment rather than cash owed at the counter. */
function payRefLabel(b) {
  var p = (b && b.payment) || {};
  if (b && (b.codFlag || p.method === 'cod')) {
    return 'Cash at counter · ' + (p.status === 'verified' || p.status === 'settled' ? 'paid ✓' : 'due');
  }
  var pre = p.method === 'esewa' ? 'eSewa · ' : 'UPI · ';
  return pre + (p.utr || (p.mode === 'screenshot' ? 'Screenshot ✓' : '—'));
}
function canCancel(b) {
  return (b.status === 'pending' || b.status === 'confirmed') && depTimestamp(b) > Date.now();
}
function waShare(id) {
  const b = DB.bookings.find(x => x.id === id); if (!b) return;
  const r = routeById(b.routeId) || {};
  let msg = '🚌 S HARI GLOBAL PVT LTD\n' + t('tkId') + ': ' + b.id
    + '\n' + (parseBP(b.boarding || '').name || r.from || '') + ' → ' + (parseBP(b.drop || '').name || r.to || '') + ' · ' + fmtDate(b.date)
    + '\n' + t('tkSeats') + ': ' + seatLabelJoin(b.seats, r.type, b.bookingType)
    + '\n' + t('tkBoard') + ': ' + bpShort(b.boarding);
  if (b.ret) {
    const rr = routeById(b.ret.routeId) || {};
    msg += '\n↩ ' + (rr.from || '') + ' → ' + (rr.to || '') + ' · ' + fmtDate(b.ret.date) + ' · ' + seatLabelJoin(b.ret.seats, rr.type, b.ret.bookingType);
  }
  msg += '\n' + t('tkFareT') + ': ' + inr(b.total)
    + '\n' + t('supportLbl') + ': ' + S().phone
    /* Self-service open-ticket link — recipient (family, driver, checkpoint)
       can tap through to the live ticket page. Not a signed verify URL (that
       needs Ticket::downloadToken server-side), just the SPA route which the
       recover-booking flow will validate on open. */
    /* pro1: the ticket's short page opens on any phone; '#/ticket/PNR' only on the phone that booked */
    + '\n' + (b.ticketPage || (location.origin + location.pathname + '#/my?pnr=' + encodeURIComponent(b.id)));

  /* Send the TICKET, not a description of it.
     On a phone, navigator.share with a File hands WhatsApp the actual
     boarding-pass image — which is what a passenger shows at the counter and
     what they forward to whoever is paying. Text-only wa.me stays as the
     desktop fallback, because Chrome on a laptop cannot attach a file to a
     wa.me link at all. buildTicketCanvas() already draws the image for the
     Download-JPG button, so this reuses it rather than drawing a second. */
  var openText = function () {
    window.open('https://wa.me/?text=' + encodeURIComponent(msg), '_blank', 'noopener');
  };

  if (typeof navigator.canShare !== 'function' || typeof buildTicketCanvas !== 'function') {
    openText();
    return;
  }

  /* Server PNG first (5 Sep 2026) — the centralized HD design; the client
     canvas remains as the offline fallback. */
  (typeof serverTicketPngBlob === 'function' ? serverTicketPngBlob(b) : Promise.reject(new Error('no srv')))
    .catch(function () {
      return buildTicketCanvas(b).then(function (cv) {
        return new Promise(function (res) { cv.toBlob(res, 'image/png'); });
      });
    }).then(function (blob) {
    if (!blob) throw new Error('no blob');
    var file = new File([blob], 'SHG-Ticket-' + b.id + '.png', { type: 'image/png' });
    if (!navigator.canShare({ files: [file] })) throw new Error('files unsupported');
    return navigator.share({ files: [file], text: msg, title: 'S Hari Global E-Ticket' });
  }).catch(function (e) {
    /* Closing the share sheet is not a failure — do not then shove a second
       WhatsApp window at them. Anything else means this device cannot share
       files, so fall back to the text link. */
    if (e && e.name === 'AbortError') return;
    openText();
  });
}
/* The cancel door when this device cannot prove the number (8 Oct 2026,
   identity rule): the visible reason, the WhatsApp code (the sign-in sheet,
   pre-filled with the booking's number) and the office's phone. No cancel
   button that the server would only refuse. */
function cxNeedOtpHTML(b) {
  return '<div class="verify-note cx-otp" role="status" style="margin:14px 0">🔐 <span>' + esc(t('cxNeedOtp')) + '</span></div>'
    + '<div class="m-actions" style="flex-direction:column;gap:10px">'
    + '<button class="btn btn-orange" type="button" id="mCxCode" style="width:100%">🟢 ' + esc(t('cxSendCode')) + '</button>'
    + '<a class="btn btn-ghost" style="width:100%" href="tel:' + esc(digits(S().phone)) + '">' + esc(t('cxCall')) + ' · ' + esc(S().phone) + '</a>'
    + '<button class="btn btn-ghost" type="button" id="mKeep" style="width:100%">' + esc(t('cancelKeep')) + '</button>'
    + '</div>';
}
function wireCxNeedOtp(b) {
  const k = $('#mKeep'); if (k) k.onclick = closeModal;
  const c = $('#mCxCode');
  if (c) c.onclick = () => {
    const cc = String((b.contact && b.contact.cc) || '');
    const u = { phone: digits((b.contact && b.contact.phone) || '') };
    if (cc === '977') u.country = 'NP'; else if (cc === '91') u.country = 'IN';
    if (typeof openLoginModal === 'function') openLoginModal({ u: u });
  };
}
/* pro1 (24 Dec 2026): "change the date" beside Cancel - the request form was only on the WhatsApp ticket page, so a
   passenger whose leave moved saw Cancel alone and lost the money. The office answers; nothing changes by itself. */
function moveDateBtn(b, cls) {
  if (!b || !b.ticketPage || !canCancel(b) || !(depTimestamp(b) > Date.now())) return '';
  return '<a class="btn btn-ghost' + (cls || '') + '" href="' + esc(b.ticketPage) + '#treq">' + esc(t('btnMoveDate')) + '</a>';
}
/* pro1: where the refund stands, on the cancelled ticket and in My Bookings (the refund desk's own state) */
function refundBox(b) {
  const f = b && b.refund; if (!f || !f.state) return '';
  const k = { checking: 'rfCheck', approved: 'rfOk', sent: 'rfSent', denied: 'rfDenied', none: 'rfNone' }[f.state];
  return k ? '<div class="verify-note" data-refund="' + esc(f.state) + '" style="margin:8px 0">💰 <span>' + esc(tf(k, { a: inr(f.amount), r: f.ref || '' })) + '</span></div>' : '';
}
function openCancelModal(id) {
  const b = DB.bookings.find(x => x.id === id); if (!b || !canCancel(b)) return;
  const r = routeById(b.routeId) || {};
  const ri = refundInfo(b);
  const refundMsg = ri.checking ? t('rfChecking') : ri.nothingPaid ? t('rfNothing') : ri.advanceOnly ? t('rfAdvance') : ri.pct > 0 ? tf('refundLine', { a: inr(ri.amount), p: ri.pct }) : t('noRefund');
  /* May THIS device cancel? A WhatsApp-code-verified session, or the ticket
     was booked in this browser (the server remembers it for the session).
     Otherwise say so up front instead of a button the server refuses. */
  const verified = typeof USER !== 'undefined' && USER && USER.verified;
  const mayTry = verified || !!b.ownBrowser || isCounterSale();
  openModal(`
    <h3 class="m-title">${t('cancelAsk')}</h3>
    <p class="m-sub">${esc((parseBP(b.boarding || '').name || r.from || '') + ' → ' + (parseBP(b.drop || '').name || r.to || ''))} · ${fmtDate(b.date)} · ${seatLabelJoin(b.seats, r.type, b.bookingType)} · <b>${inr(b.total)}</b></p>
    <div class="verify-note" style="margin:14px 0">💰 <span>${refundMsg}</span></div>
    <div id="mCxBody">${mayTry ? `<div class="m-actions">
      <button class="btn btn-ghost" type="button" id="mKeep">${t('cancelKeep')}</button>
      <button class="btn btn-danger" type="button" id="mCancelYes">${t('cancelYes')}</button>
    </div>` : cxNeedOtpHTML(b)}</div>`);
  if (!mayTry) { wireCxNeedOtp(b); return; }
  $('#mKeep').onclick = closeModal;
  $('#mCancelYes').onclick = async () => {
    const yesBtn = $('#mCancelYes');
    if (yesBtn) { yesBtn.disabled = true; yesBtn.textContent = '…'; }
    /* Real refund-slab math and seat release happen server-side
       (BookingService::cancel) — this is what the Admin Panel and any
       future booking on the freed seat actually see. */
    let res;
    try {
      res = await shgApi.post('/cancel.php', {
        pnr: b.id, phone: (b.contact && b.contact.phone) || '', reason: 'Cancelled by customer'
      });
    } catch (e) {
      /* 403 needs_otp: this session cannot prove the number — show why and
         offer the WhatsApp code, never a bare error. */
      if (e && e.status === 403 && e.fields && e.fields.code === 'needs_otp') {
        b.ownBrowser = false; persist('bookings');
        const box = $('#mCxBody'); if (box) { box.innerHTML = cxNeedOtpHTML(b); wireCxNeedOtp(b); }
        return;
      }
      if (yesBtn) { yesBtn.disabled = false; yesBtn.textContent = t('cancelYes'); }
      toast(e.message || t('errCancelFail'));
      return;
    }
    b.status = 'cancelled';
    b.cancelledAt = Date.now();
    b.refundNote = (res && res.message) || refundMsg;
    reverseCommissionFor(b);   // cancelled after confirm → commission reversed
    persist('bookings');
    promoteWaitlist(b.routeId, b.date);
    if (b.ret) promoteWaitlist(b.ret.routeId, b.ret.date);
    closeModal();
    toast(t('cancelDone'));
    if ((location.hash || '').indexOf('#/ticket/') === 0) renderStatus(b.id);
    else if (typeof isMyHash === 'function' ? isMyHash() : location.hash === '#/my') renderMyBookings();
  };
}

/* Decorative code-128-style barcode, deterministic from the booking id.
   barcodeWidths(id) is the SHARED widths logic: even indexes = dark bars,
   odd indexes = gaps (widths in units). Used by barcodeSVG() on screen
   and by downloadTicketPDF() which draws the same bars via doc.rect. */
function barcodeWidths(id) {
  const s = String(id || 'SHG');
  const w = [2, 1, 1, 2];                                   // start guard
  for (let i = 0; i < s.length; i++) {
    const c = s.charCodeAt(i);
    w.push((c % 3) + 1, ((c >> 2) % 3) + 1, ((c >> 4) % 3) + 1, ((c >> 6) % 2) + 1);
  }
  w.push(2, 1, 1, 2);                                       // stop guard
  return w;                                                 // ~40 bars for a typical id
}
function barcodeSVG(id) {
  const w = barcodeWidths(id);
  const total = w.reduce((a, b) => a + b, 0);
  let x = 0, bars = '';
  w.forEach((u, i) => {
    if (i % 2 === 0) bars += '<rect x="' + x + '" y="0" width="' + u + '" height="44"/>';
    x += u;
  });
  return '<svg class="bp-bars" viewBox="0 0 ' + total + ' 44" preserveAspectRatio="none" aria-hidden="true" xmlns="http://www.w3.org/2000/svg" fill="currentColor">' + bars + '</svg>';
}

/* Payment progress strip — the four states a customer actually asks about.
   "Has my payment gone through?" is the most common support message on a
   manually-verified system, and until now the ticket screen answered it
   with a single band: you could see WHERE you were but not what came next
   or how far along you were.

   Nothing new is fetched. Every input already arrives in the payload:
   b.status, b.payment.status and b.codFlag (see shg_customer_payload in
   includes/helpers.php). Purely a rendering of what the server already
   said, so it cannot disagree with the band above it. */
/* ---------------------------------------------------------------------
   Post-journey rating. Shown on the ticket screen only once the trip is
   marked 'arrived' (server-computed b.arrived — a rating collected before
   the journey ends is not a rating of the journey).

   One overall star score is required; the three sub-scores and the comment
   are optional and are sent only if the passenger actually chose them, so
   a skipped question stores NULL rather than a number nobody picked.
   ------------------------------------------------------------------- */
function ratingCard(b) {
  if (!b || !(b.arrived || b.canRate) || (b.status !== 'confirmed' && b.status !== 'completed')) return '';
  if (b._rated) {
    return '<div class="rate-card done"><div class="rate-h"><b>' + esc(t('rateDone')) + '</b></div></div>';
  }
  function row(key, label) {
    var stars = '';
    for (var i = 1; i <= 5; i++) {
      stars += '<button type="button" class="rate-star" data-rk="' + key + '" data-rv="' + i
             + '" aria-label="' + i + '">☆</button>';
    }
    return '<div class="rate-row"><span>' + esc(label) + '</span><span class="rate-stars" data-rrow="'
         + key + '">' + stars + '</span></div>';
  }
  return '<div class="rate-card" id="rateCard" data-pnr="' + esc(b.id) + '">'
    + '<div class="rate-h"><b>' + esc(t('rateTitle')) + '</b><small>' + esc(t('rateSub')) + '</small></div>'
    + row('rating', '★')
    + row('comfort', t('rateComfort'))
    + row('punctuality', t('ratePunctual'))
    + row('staff', t('rateStaff'))
    + '<textarea id="rateComment" rows="2" maxlength="1000" placeholder="' + esc(t('rateComment')) + '"></textarea>'
    + '<button type="button" class="btn btn-blue" id="rateSend">' + esc(t('rateSend')) + '</button>'
    + '</div>';
}

/* Wire the stars + submit. Called after the ticket HTML is in the DOM. */
function wireRatingCard(b) {
  var card = document.getElementById('rateCard');
  if (!card) return;
  var picked = {};

  card.querySelectorAll('.rate-star').forEach(function (btn) {
    btn.addEventListener('click', function () {
      var k = btn.getAttribute('data-rk');
      var v = parseInt(btn.getAttribute('data-rv'), 10);
      picked[k] = v;
      card.querySelectorAll('[data-rrow="' + k + '"] .rate-star').forEach(function (s2) {
        var on = parseInt(s2.getAttribute('data-rv'), 10) <= v;
        s2.textContent = on ? '★' : '☆';
        s2.classList.toggle('on', on);
      });
    });
  });

  var send = document.getElementById('rateSend');
  send.addEventListener('click', async function () {
    if (!picked.rating) { toast(t('rateNeedStars')); return; }
    send.disabled = true;
    send.classList.add('loading');
    try {
      var body = { pnr: b.id, rating: picked.rating };
      ['comfort', 'punctuality', 'staff'].forEach(function (k) { if (picked[k]) body[k] = picked[k]; });
      var c = (document.getElementById('rateComment') || {}).value || '';
      if (c.trim()) body.comment = c.trim();

      await shgApi.post('/feedback.php', body);

      b._rated = true;
      persist('bookings');
      card.outerHTML = '<div class="rate-card done"><div class="rate-h"><b>'
                     + esc(t('rateThanks')) + '</b></div></div>';
    } catch (e) {
      send.disabled = false;
      send.classList.remove('loading');
      toast((e && e.message) ? e.message : t('errRateFail'));
    }
  });
}

/* 26 Nov 2026 (fx2 #2): an ONLINE booking the server says has NO proof yet (SmartBook books
   first and asks for the money after - the customer may have closed the pay popup). Strict
   === false: a classic-checkout booking and an older payload (no flag) keep today's wording.
   Never true for pay-at-boarding, a paid or a confirmed ticket. */
function payNotSent(b) {
  return !!b && b.status === 'pending' && !b.codFlag && !(b.payment && b.payment.method === 'cod')
    && !b.proofPending && !!b.payment && b.payment.proof === false && !(Number(b.paidAmount) > 0)
    /* fx2 review: proof sent from THIS browser (UTR, or a pending pvSubmit entry) wins over a stale flag until the next sync */
    && !b.payment.utr && !(typeof PV !== 'undefined' && PV.submissions && PV.submissions.some(s => s.bookingId === b.id && s.status === 'pending'));
}
function paymentStepper(b) {
  if (!b) return '';

  var st   = b.status || 'pending';
  var pay  = (b.payment && b.payment.status) || '';
  var cod  = !!b.codFlag;

  // Cancelled/expired never reached verification — a 4-step "progress" bar
  // would imply it is still moving. Say it stopped instead.
  if (st === 'cancelled' || st === 'expired') {
    return '<ol class="paystep stopped" aria-label="' + esc(t('pstStopped')) + '">'
      + '<li class="done"><i>✓</i><b>' + esc(t('pstBooked')) + '</b></li>'
      + '<li class="off"><i>–</i><b>' + esc(t('pstStopped')) + '</b></li>'
      + '</ol>';
  }

  var conf = (st === 'confirmed');
  var rej  = (st === 'rejected' || pay === 'rejected');

  // Step 2 is "money has left the customer" — for COD that has not happened
  // yet by design, so it stays an instruction rather than a completed step.
  var step2Label = cod ? t('pstCounter') : t('pstSent');
  var step2State = cod ? (conf ? 'done' : 'now') : 'done';

  /* On a COD booking nothing is being checked until the cash is actually
     handed over, so step 3 stays inactive rather than pulsing alongside
     step 2 — two "in progress" markers at once reads as a stalled bar. */
  var step3State = conf ? 'done' : (rej ? 'bad' : (cod ? 'off' : 'now'));
  var step3Label = rej ? t('pstRejected') : (conf ? t('pstVerified') : t('pstCheck'));

  var step4State = conf ? 'done' : 'off';

  /* 8 Oct 2026 (D4-06): a confirmed cash-at-counter seat has NOT been paid
     or verified — the ticket is ready, the cash is still due. */
  var dueC = Math.max(0, Number(b.total || 0) - Number(b.paidAmount || 0));
  var paidOk = (pay === 'verified' || pay === 'settled') || (typeof b.paidAmount === 'number' && Number(b.total || 0) > 0 && dueC <= 0);
  if (cod && conf && !paidOk) {
    step2State = 'now'; step2Label = tf('pstCounterDue', { a: inr(dueC) });
    step3State = 'off'; step3Label = t('pstCheck');
    step4State = 'done';
  }
  /* D4-M1: the proof never reached the office — say so, not "sent". */
  if (!cod && st === 'pending' && b.proofPending) {
    step2State = 'bad'; step2Label = t('pstProofMissing');
    step3State = 'off';
  }
  /* fx2 #2: nothing was sent yet - step 2 is the customer's to do, nothing is being checked */
  if (payNotSent(b)) { step2State = 'now'; step2Label = t('pstPayNow'); step3State = 'off'; }

  function li(state, label) {
    var mark = state === 'done' ? '✓' : (state === 'bad' ? '!' : (state === 'now' ? '•' : '–'));
    return '<li class="' + state + '"'
      + (state === 'now' ? ' aria-current="step"' : '')
      + '><i>' + mark + '</i><b>' + esc(label) + '</b></li>';
  }

  return '<ol class="paystep' + (rej ? ' has-bad' : '') + '" aria-label="'
    + esc(t('pstBooked') + ' → ' + t('pstTicket')) + '">'
    + li('done', t('pstBooked'))
    + li(step2State, step2Label)
    + li(step3State, step3Label)
    + li(step4State, t('pstTicket'))
    + '</ol>';
}

/* ---- Live security band on the on-screen ticket (9 Oct 2026) ----------
   Owner: "ticket fake badi hun layo". A moving holographic band with the
   S HARI emblem, the India + Nepal flags, a ticking clock and a 4-digit code
   that changes every 30 s (api/ticket-live.php, HMAC of PNR + time window).
   A screenshot or an edited picture freezes the shimmer, the seconds and the
   code; the gate scanner (admin/scan.php) shows what a live screen must read.
   Offline it says so ("OFFLINE — scan the QR") and NEVER shows a cached code.
   Reduced motion: the band is static, the clock still ticks (information,
   not decoration). CSS is injected once as <style id="shg-secure-css">. */
const TK_SEC_TXT = {
  ne: { live: 'लाइभ', time: 'लाइभ समय', code: 'लाइभ कोड', sec: 'सुरक्षा कोड', check: 'जाँच हुँदै…', off: 'अफलाइन — QR स्क्यान गर्नुहोस्', deny: 'लाइभ कोड बुक गर्ने फोनमा देखिन्छ — QR स्क्यान गर्नुहोस्', bad: 'यो टिकट मान्य छैन — कार्यालयमा सम्पर्क गर्नुहोस्', hint: 'स्क्रिनसट होइन — कोड हरेक ३० सेकेन्डमा फेरिन्छ', aria: 'टिकटको लाइभ सुरक्षा पट्टी' },
  en: { live: 'LIVE', time: 'Live time', code: 'Live code', sec: 'Security code', check: 'Checking…', off: 'OFFLINE — scan the QR', deny: 'The live code shows on the booking phone — scan the QR', bad: 'This ticket is NOT valid — contact the office', hint: 'Not a screenshot — the code changes every 30 s', aria: 'Live ticket security band' },
  hi: { live: 'लाइव', time: 'लाइव समय', code: 'लाइव कोड', sec: 'सुरक्षा कोड', check: 'जाँच हो रही है…', off: 'ऑफलाइन — QR स्कैन करें', deny: 'लाइव कोड बुकिंग वाले फोन पर दिखता है — QR स्कैन करें', bad: 'यह टिकट मान्य नहीं है — कार्यालय से संपर्क करें', hint: 'स्क्रीनशॉट नहीं — कोड हर 30 सेकंड बदलता है', aria: 'टिकट की लाइव सुरक्षा पट्टी' }
};
function tkSecTxt() { return TK_SEC_TXT[(typeof LANG !== 'undefined' && TK_SEC_TXT[LANG]) ? LANG : 'ne']; }
function tkSecCss() {
  if (document.getElementById('shg-secure-css')) return;
  const st = document.createElement('style');
  st.id = 'shg-secure-css';
  st.textContent = [
    '.shg-sec{position:relative;overflow:hidden;isolation:isolate;margin:12px 0 4px;border-radius:18px;padding:11px 14px 9px;color:#fff;',
    'background:radial-gradient(120% 140% at 0% 0%,#1E4FA8 0%,rgba(30,79,168,0) 55%),linear-gradient(135deg,#0A1B45 0%,#123275 52%,#0A1B45 100%);',
    'border:1px solid rgba(255,255,255,.22);box-shadow:0 10px 26px -12px rgba(8,22,60,.7),inset 0 1px 0 rgba(255,255,255,.25)}',
    '.shg-sec::before{content:"";position:absolute;inset:0;z-index:-1;opacity:.18;background:repeating-radial-gradient(circle at 85% 120%,transparent 0 6px,rgba(255,255,255,.9) 6px 7px),repeating-linear-gradient(120deg,transparent 0 9px,rgba(255,255,255,.35) 9px 10px)}',
    '.shg-sec-holo{position:absolute;inset:-60%;z-index:-1;pointer-events:none;background:conic-gradient(from 0deg,rgba(255,64,160,.55),rgba(255,206,64,.5),rgba(64,255,190,.5),rgba(64,170,255,.55),rgba(176,96,255,.5),rgba(255,64,160,.55));filter:blur(22px) saturate(1.25);mix-blend-mode:screen;opacity:.42;animation:shgSecSpin 10s linear infinite}',
    '.shg-sec::after{content:"";position:absolute;inset:0;pointer-events:none;background:linear-gradient(105deg,transparent 35%,rgba(255,255,255,.34) 47%,rgba(255,255,255,0) 58%);transform:translateX(-120%);animation:shgSecSheen 3.6s ease-in-out infinite}',
    '@keyframes shgSecSpin{to{transform:rotate(360deg)}}@keyframes shgSecSheen{0%,35%{transform:translateX(-120%)}75%,100%{transform:translateX(120%)}}',
    '@keyframes shgSecMicro{to{transform:translateX(-50%)}}@keyframes shgSecDot{50%{opacity:.25}}',
    '.shg-sec-row{display:flex;align-items:center;gap:10px}',
    '.shg-sec-mark{display:inline-flex;align-items:center;gap:7px;font:800 12px/1 var(--f-ui,system-ui);letter-spacing:.14em;text-shadow:0 1px 2px rgba(0,0,0,.4)}',
    '.shg-sec-mark img{height:22px;width:auto;filter:drop-shadow(0 1px 2px rgba(0,0,0,.45))}',
    '.shg-sec-flags{display:inline-flex;gap:5px;align-items:center}.shg-sec-flags img,.shg-sec-flags svg{height:15px;width:auto;border-radius:2px;box-shadow:0 0 0 1px rgba(255,255,255,.5)}',
    '.shg-sec-live{margin-left:auto;display:inline-flex;align-items:center;gap:6px;font:800 11px/1 var(--f-ui,system-ui);letter-spacing:.12em;background:rgba(17,160,90,.9);padding:5px 9px;border-radius:999px;box-shadow:0 0 0 1px rgba(255,255,255,.35)}',
    '.shg-sec-live i{width:7px;height:7px;border-radius:50%;background:#fff;animation:shgSecDot 1s steps(2,start) infinite}',
    '.shg-sec-main{display:flex;align-items:flex-end;justify-content:space-between;gap:12px;margin:9px 0 6px}',
    '.shg-sec-main small{display:block;font:700 10.5px/1.2 var(--f-ui,system-ui);letter-spacing:.06em;text-transform:uppercase;opacity:.82;margin-bottom:3px}',
    '.shg-sec-clock b{display:block;font:800 26px/1 var(--f-code,ui-monospace,monospace);letter-spacing:.04em;font-variant-numeric:tabular-nums;text-shadow:0 2px 8px rgba(0,0,0,.35)}',
    '.shg-sec-clock em{display:block;font:600 11.5px/1.3 var(--f-ui,system-ui);font-style:normal;opacity:.85;margin-top:3px}',
    '.shg-sec-code{display:flex;align-items:center;gap:9px;text-align:right}',
    '.shg-sec-code b{display:block;font:900 30px/1 var(--f-code,ui-monospace,monospace);letter-spacing:.2em;margin-right:-.2em;font-variant-numeric:tabular-nums;color:#FFE27A;text-shadow:0 0 14px rgba(255,214,90,.55),0 2px 4px rgba(0,0,0,.4)}',
    '.shg-sec-ring{width:34px;height:34px;flex:0 0 auto;transform:rotate(-90deg)}.shg-sec-ring circle{fill:none;stroke-width:4}.shg-sec-ring .bg{stroke:rgba(255,255,255,.22)}.shg-sec-ring .fg{stroke:#FFE27A;stroke-linecap:round;transition:stroke-dashoffset .9s linear}',
    '.shg-sec-msg{font:700 12.5px/1.35 var(--f-ui,system-ui);margin:2px 0 4px}',
    '.shg-sec-foot{display:flex;flex-wrap:wrap;gap:4px 10px;align-items:center;justify-content:space-between;font:600 11px/1.35 var(--f-ui,system-ui);opacity:.92}',
    '.shg-sec-foot b{font:800 13px/1 var(--f-code,ui-monospace,monospace);letter-spacing:.14em;background:rgba(255,255,255,.14);padding:3px 7px;border-radius:6px}',
    '.shg-sec-micro{overflow:hidden;white-space:nowrap;font:700 7.5px/1.4 var(--f-code,ui-monospace,monospace);letter-spacing:.14em;opacity:.5;margin-top:6px}',
    '.shg-sec-micro span{display:inline-block;animation:shgSecMicro 22s linear infinite}',
    '.shg-sec.off{background:linear-gradient(135deg,#3A414E 0%,#262B34 100%)}.shg-sec.off .shg-sec-holo,.shg-sec.off::after{display:none}.shg-sec.off .shg-sec-live{background:rgba(120,128,140,.95)}.shg-sec.off .shg-sec-live i{animation:none}',
    '.shg-sec.bad{background:linear-gradient(135deg,#8A1325 0%,#4E0A15 100%)}.shg-sec.bad .shg-sec-holo,.shg-sec.bad::after{display:none}.shg-sec.bad .shg-sec-live{background:#B42525}',
    '.shg-sec.off .shg-sec-code,.shg-sec.bad .shg-sec-code{display:none}',
    '@media (max-width:359px){.shg-sec-clock b{font-size:22px}.shg-sec-code b{font-size:25px}}',
    '@media (prefers-reduced-motion:reduce){.shg-sec-holo,.shg-sec::after,.shg-sec-micro span,.shg-sec-live i{animation:none}.shg-sec::after{display:none}}',
    'html[data-motion="reduced"] .shg-sec-holo,html[data-motion="reduced"] .shg-sec-micro span,html[data-motion="reduced"] .shg-sec-live i{animation:none}html[data-motion="reduced"] .shg-sec::after{display:none}',
    '@media print{.shg-sec-holo,.shg-sec::after{display:none}}'
  ].join('');
  document.head.appendChild(st);
}
function tkSecFlag(cc) {
  try { if (typeof window.shgFlag === 'function') { const s = window.shgFlag(cc, 15); if (s) return s; } } catch (e) {}
  return '<img src="/assets/img/flag-' + (cc === 'IN' ? 'in' : 'np') + '.svg" alt="' + (cc === 'IN' ? 'India' : 'Nepal') + '" width="' + (cc === 'IN' ? 23 : 12) + '" height="15">';
}
function tkSecureBandHTML(b) {
  const x = tkSecTxt();
  const micro = ('S HARI GLOBAL · GENUINE E-TICKET · ' + b.id + ' · शुभ यात्रा · ').repeat(6);
  return '<section class="shg-sec" id="tkSecure" data-pnr="' + esc(b.id) + '" role="group" aria-label="' + esc(x.aria) + '">'
    + '<div class="shg-sec-holo" aria-hidden="true"></div>'
    + '<div class="shg-sec-row"><span class="shg-sec-mark"><img src="/assets/img/logo-mark-96h-tm.webp" alt="" width="42" height="22" decoding="async">S HARI</span>'
    + '<span class="shg-sec-flags">' + tkSecFlag('IN') + tkSecFlag('NP') + '</span>'
    + '<span class="shg-sec-live"><i aria-hidden="true"></i><span id="tkSecLive">' + esc(x.live) + '</span></span></div>'
    + '<div class="shg-sec-main"><div class="shg-sec-clock"><small>' + esc(x.time) + ' · IST</small><b id="tkSecClock" aria-live="off">--:--:--</b><em id="tkSecDate"></em></div>'
    + '<div class="shg-sec-code"><div><small>' + esc(x.code) + '</small><b id="tkSecCode" aria-live="polite">····</b></div>'
    + '<svg class="shg-sec-ring" viewBox="0 0 36 36" aria-hidden="true"><circle class="bg" cx="18" cy="18" r="15"/><circle class="fg" id="tkSecRing" cx="18" cy="18" r="15" stroke-dasharray="94.25" stroke-dashoffset="0"/></svg></div></div>'
    + '<div class="shg-sec-msg" id="tkSecMsg" role="status">' + esc(x.check) + '</div>'
    + '<div class="shg-sec-foot"><span id="tkSecSecWrap" hidden>' + esc(x.sec) + ' <b id="tkSecSec"></b></span><span>' + esc(x.hint) + '</span></div>'
    + '<div class="shg-sec-micro" aria-hidden="true"><span>' + esc(micro + micro) + '</span></div>'
    + '</section>';
}
/* One live band at a time: start() replaces whatever ran before; every tick
   checks the band is still on screen for the same PNR, else it stops. */
const TkLive = (function () {
  let pnr = '', key = '', offset = 0, expiresAt = 0, fetchT = 0, tickT = 0, state = 'check', busy = false;
  function el(id) { return document.getElementById(id); }
  function alive() { const s = el('tkSecure'); return !!s && s.getAttribute('data-pnr') === pnr; }
  function fmtClock(ms) {
    try { return new Intl.DateTimeFormat('en-GB', { timeZone: 'Asia/Kolkata', hour: '2-digit', minute: '2-digit', second: '2-digit', hour12: false }).format(new Date(ms)); }
    catch (e) { const d = new Date(ms); return [d.getHours(), d.getMinutes(), d.getSeconds()].map(n => String(n).padStart(2, '0')).join(':'); }
  }
  function fmtDate(ms) {
    try { return new Intl.DateTimeFormat(({ en: 'en-IN', hi: 'hi-IN' })[(typeof LANG !== 'undefined') ? LANG : ''] || 'ne-NP', { timeZone: 'Asia/Kolkata', weekday: 'short', day: 'numeric', month: 'short', year: 'numeric' }).format(new Date(ms)); }
    catch (e) { return new Date(ms).toDateString(); }
  }
  function setState(s, msg) {
    state = s;
    const band = el('tkSecure'); if (!band) return;
    band.classList.toggle('off', s === 'off' || s === 'deny');
    band.classList.toggle('bad', s === 'bad');
    const x = tkSecTxt();
    const live = el('tkSecLive'); if (live) live.textContent = s === 'live' ? x.live : (s === 'bad' ? '⛔' : (s === 'check' ? '…' : 'OFF'));
    const m = el('tkSecMsg'); if (m) { m.textContent = msg || ''; m.hidden = !msg; }
    if (s !== 'live') { const c = el('tkSecCode'); if (c) c.textContent = '····'; expiresAt = 0; }
  }
  function tick() {
    clearTimeout(tickT);
    if (!alive()) { stop(); return; }
    const now = Date.now() + offset;
    const c = el('tkSecClock'); if (c) c.textContent = fmtClock(now);
    const d = el('tkSecDate'); if (d && !d._set) { d.textContent = fmtDate(now); d._set = 1; }
    if (state === 'live') {
      const left = Math.max(0, expiresAt - Date.now());
      const ring = el('tkSecRing'); if (ring) ring.setAttribute('stroke-dashoffset', String(94.25 * (1 - left / 30000)));
      /* past its window and no fresh code: never keep showing the old one */
      if (left <= 0 && Date.now() - expiresAt > 2500) setState('off', tkSecTxt().off);
    }
    tickT = setTimeout(tick, 1000 - ((Date.now() + offset) % 1000) + 15);
  }
  function schedule(ms) { clearTimeout(fetchT); fetchT = setTimeout(load, Math.max(400, ms)); }
  function load() {
    clearTimeout(fetchT);
    if (!alive()) { stop(); return; }
    if (document.visibilityState === 'hidden' || busy) return;
    if (navigator.onLine === false) { setState('off', tkSecTxt().off); return; }
    busy = true;
    const url = '/api/ticket-live.php?pnr=' + encodeURIComponent(pnr) + (key ? '&k=' + encodeURIComponent(key) : '');
    const ctl = (typeof AbortController === 'function') ? new AbortController() : null;
    const to = setTimeout(function () { try { ctl && ctl.abort(); } catch (e) {} }, 8000);
    fetch(url, { credentials: 'same-origin', cache: 'no-store', signal: ctl ? ctl.signal : undefined })
      .then(function (r) { return r.json().catch(function () { return {}; }).then(function (j) { return { s: r.status, j: j }; }); })
      .then(function (res) {
        busy = false; clearTimeout(to);
        if (!alive()) return;
        const x = tkSecTxt();
        if (res.s === 403 || res.s === 401) { setState('deny', x.deny); return; }   // no key / not this phone: no code, never a fake one
        const d = (res.j && res.j.data) || null;
        if (!d) { setState('off', x.off); schedule(15000); return; }
        if (d.serverMs) offset = Number(d.serverMs) - Date.now();
        if (d.status !== 'confirmed') { setState('bad', x.bad); return; }
        if (!d.live || !d.code) { setState('deny', x.deny); return; }
        const sw = el('tkSecSecWrap'), sc = el('tkSecSec');
        if (d.securityCode && sw && sc) { sc.textContent = String(d.securityCode).replace(/^(.{3})(.{3})$/, '$1 $2'); sw.hidden = false; }
        const code = el('tkSecCode'); if (code) code.textContent = String(d.code);
        expiresAt = Date.now() + (Number(d.validFor) || 30) * 1000;
        setState('live', '');
        schedule((Number(d.validFor) || 30) * 1000 + 350);
        tick();
      })
      .catch(function () { busy = false; clearTimeout(to); if (alive()) { setState('off', tkSecTxt().off); schedule(15000); } });
  }
  function onVis() { if (document.visibilityState === 'visible' && pnr) load(); }
  function onOnline() { if (pnr) load(); }
  function onOffline() { if (pnr && alive()) setState('off', tkSecTxt().off); }
  function stop() {
    clearTimeout(fetchT); clearTimeout(tickT); pnr = ''; key = ''; expiresAt = 0;
    document.removeEventListener('visibilitychange', onVis);
    window.removeEventListener('online', onOnline);
    window.removeEventListener('offline', onOffline);
  }
  function start(b) {
    stop();
    if (!b || !b.id || !document.getElementById('tkSecure')) return;
    pnr = b.id; key = b.dlKey || ''; offset = 0; state = 'check'; busy = false;
    document.addEventListener('visibilitychange', onVis);
    window.addEventListener('online', onOnline);
    window.addEventListener('offline', onOffline);
    tick(); load();
  }
  return { start: start, stop: stop };
})();
window.TkLive = TkLive;

/* ---- GOLD TICKET (9 Oct 2026, owner) ------------------------------------
   Every ticket carries a PAYMENT QR beside the verify QR, a mantra line on
   top and a blessing near the bottom. One rule, shared with the client PDF
   (11-pdf-ticket.js), so the screen and the paper never disagree:
     • money still owed (INR, UPI set up)  -> UPI link WITH the amount
     • nothing owed / no amount to collect -> the company UPI, no amount
       (+ a gold "PAID" badge once the ticket really is paid)
     • no UPI configured, or a non-INR balance -> the office WhatsApp
       ("Pay via office"); a phone call when there is no WhatsApp either.
   Display only: the money is the server's (paidAmount = verified payments),
   read the same way as fbPayBand() - confirmed + unknown + not cash = paid. */
/* 25 Nov 2026 (wx1): "share live bus location with family" as ONE big green
   WhatsApp-style button (ticket view + My Trips card). The phone's own share
   sheet when it has one (navigator.share), else the wa.me link. Switch
   family_share_btn_on (default on); off = the old small ghost link. */
function famShareOn() {
  const s = (window.SHG_BOOT && SHG_BOOT.settings) || {};
  return !(s.family_share_btn_on === false || s.family_share_btn_on === 0 || s.family_share_btn_on === '0');
}
function famShareBtn(url) {
  const u = String(url || '');
  return '<a class="btn btn-wa tk-famshare" data-famshare="' + esc(u) + '" href="https://wa.me/?text=' + encodeURIComponent(t('tkWhereShare') + ' ' + u)
    + '" target="_blank" rel="noopener" style="display:flex;width:100%;justify-content:center;align-items:center;gap:8px;margin-top:8px;min-height:44px;background:#25d366 !important;border-color:#1ebe5b !important;color:#fff !important;font-weight:700">'
    + '🟢 ' + esc(t('tkWhereFam')) + '</a>';
}
if (!window.__shgFamShare) { window.__shgFamShare = true; document.addEventListener('click', function (e) {
  const a = e.target && e.target.closest ? e.target.closest('[data-famshare]') : null;
  if (!a || !navigator.share) return;          // no share sheet: the wa.me link opens as before
  e.preventDefault();
  const u = a.getAttribute('data-famshare') || '';
  navigator.share({ title: 'S Hari Global', text: t('tkWhereShare'), url: u }).catch(function (err) {
    if (!err || err.name !== 'AbortError') { try { window.open(a.href, '_blank', 'noopener'); } catch (x) {} }
  });
}); }
/* pay1 E3: "Pay now" / "Resend proof" / "Send again" open the one payment page (pay_one_page_on) - this
   booking's own keyed link when the server gave one - else the old in-app proof form, exactly as before. */
function shgPayGo(id) {
  if (!coOnePay()) { pvOpenForm(id); return; }
  const b = (DB.bookings || []).find(x => x && x.id === id);
  let u = '';
  try { const gp = b ? tkGoldPay(b) : null; u = (gp && gp.tap) || ''; } catch (e) { u = ''; }
  if (!u && b && b.pay && /^\/(?!\/)/.test(String(b.pay.url || ''))) u = String(b.pay.url);
  if (!u) u = '/pay.php?pnr=' + encodeURIComponent(id) + (b && b.dlKey ? '&k=' + encodeURIComponent(b.dlKey) : '');
  location.href = u;
}
window.shgPayGo = shgPayGo;
/* app1226: what this ticket asks for NOW. A pending advance booking owes only its advance (₹500), not the whole
   fare - the ticket said ₹2,200 and the next page ₹500 (server: AdvancePay::dueNow, the same rule). */
function coDueNow(b) {
  const paid = Math.max(0, Number(b.paidAmount || 0)), adv = Math.max(0, Number(b.advance) || 0), total = Math.max(0, Number(b.total || 0));
  return Math.max(0, (b.status === 'pending' && adv > 0 && !b.codFlag ? Math.min(adv, total) : total) - paid);
}
function tkGoldPay(b) {
  const st = (typeof S === 'function') ? S() : {};
  const enc = encodeURIComponent;
  const cur = (b && b.currency) || 'INR';
  const known = typeof b.paidAmount === 'number';
  const isCod = !!(b.codFlag || (b.payment && b.payment.method === 'cod'));
  const total = Math.max(0, Number(b.total || 0));
  const open = b.status === 'confirmed' || b.status === 'pending';
  let due = known ? coDueNow(b)
    : ((b.status === 'confirmed' && !isCod) ? 0 : coDueNow(b));
  if (!open) due = 0;                         // cancelled / expired / rejected: nothing to collect here
  /* 25 Nov 2026 (wx1, owner): a pay-at-boarding (cash) ticket carries NO pay QR -
     the crew takes the cash on the bus (Ticket::paymentQr mode 'cod'). Switch
     ticket_cod_no_payqr (default on); tkGoldPayFigure() draws the stamp instead. */
  if (isCod && due > 0 && (((window.SHG_BOOT && SHG_BOOT.settings) || {}).ticket_cod_no_payqr !== false)) return null;
  const paid = due <= 0 && (b.status === 'confirmed' || b.status === 'completed' || (b.status === 'expired' && known && total > 0 && Number(b.paidAmount) >= total));
  const upi = String(st.upiId || '').trim();
  const name = String(st.upiName || '');
  const biz = String(st.adminWhatsApp || (typeof CONFIG !== 'undefined' && CONFIG.adminWhatsApp) || '').replace(/\D/g, '');
  /* 19 Nov 2026 (TK-1 parity with Ticket::paymentQr / rawUpiQrOk): a sale the window
     took in NPR (fxCurrency NPR + fxTotal) never gets a UPI-amount code - it goes to the
     office ("Pay via office", the NPR due). The raw upi:// code with the amount only on a
     CONFIRMED, not pay-at-boarding ticket with no proof already waiting, and only while
     ticket_pay_qr_upi is on (default on); otherwise the live pay link (pay.php), which
     records the UTR and can never take the money twice. */
  const nprSale = String(b.fxCurrency || b.fx_currency || '').toUpperCase() === 'NPR' && Number(b.fxTotal || b.fx_total || 0) > 0;
  /* 25 Nov 2026 (mp1 tk, Ticket::paymentQr parity): a fully paid ticket - cash or online -
     shows NO payment QR anywhere (ticket_cash_no_payqr, default on); the PAID stamp only.
     While money is due the QR follows the country: a trip from the Nepal side or an NPR
     sale -> the office's Nepal QR image (eSewa / Fonepay, amount in NPR words), India -> UPI. */
  const bs0 = (window.SHG_BOOT && SHG_BOOT.settings) || {};
  if (bs0.ticket_cash_no_payqr !== false && due <= 0) return null;
  const rr0 = (typeof routeById === 'function' && b.routeId) ? (routeById(b.routeId) || {}) : {};
  const fromNp = typeof isNepalPoint === 'function' && isNepalPoint(rr0.from) && !isNepalPoint(rr0.to);
  /* 26 Nov 2026 (mp4 review fix, money): the picture, the id under it and its wallet word come
     from ONE QR row - this sale's own (b.npPay, track.php) else the boot's NP default (PayQr). */
  const npP = (b.npPay && b.npPay.url) ? b.npPay : null;
  const npQr = npP ? String(npP.url) : String(bs0.nepal_esewa_qr_url || '');
  const npId = npP ? String(npP.payee || '') : String(bs0.nepal_esewa_id || '');
  const npKind = String((npP ? npP.kind : bs0.nepal_pay_qr_kind) || 'eSewa');
  /* review (money, = Ticket::staticPayQrOk): the static Nepal QR records nothing, so on an INR
     ticket it stands in only where a raw UPI code would - confirmed, not pay-at-boarding, no
     proof waiting. A COD / pending ticket keeps the live pay.php link below (UTR -> COD queue). */
  const pay0 = b.payment || {};
  const staticOk = b.status === 'confirmed' && !isCod && !(pay0.status === 'pending' && !!(pay0.utr || pay0.shotThumb));
  /* pay1 (one payment page): the pay link a TAP opens - this booking's own keyed /pay.php (the server's pay
     box, b.pay.url) else the public /pay.php link; the QR content stays without a key while pending */
  const one = typeof coOnePay === 'function' && coOnePay();
  const liveQr = (one ? String((window.SHG_BOOT && SHG_BOOT.appUrl) || location.origin).replace(/\/+$/, '') : location.origin)
    + '/pay.php?pnr=' + enc(b.id) + (isCod && b.dlKey ? '&k=' + enc(b.dlKey) : '');
  const liveRel = '/pay.php?pnr=' + enc(b.id) + (isCod && b.dlKey ? '&k=' + enc(b.dlKey) : '');   // a tap stays on this site
  const tapOf = function () { return (b.pay && /^\/(?!\/)/.test(String(b.pay.url || ''))) ? String(b.pay.url) : liveRel; };
  if (due > 0 && open && npQr && (nprSale || (bs0.ticket_pay_qr_by_country !== false && fromNp && staticOk))) {
    const rate = nprSale && Number(b.total) > 0 ? Number(b.fxTotal || b.fx_total) / Number(b.total) : Number((typeof CONFIG !== 'undefined' && CONFIG.nprPerInr) || 1.6);
    return { kind: 'npr', due: due, paid: false, upi: '', name: name, img: true, url: npQr,
      npr: Math.round(due * rate), esewa: npId, esewaKind: npKind === 'eSewa' ? 'eSewa / Fonepay' : npKind,
      tap: one && b.status === 'pending' ? tapOf() : undefined };
  }
  if (due > 0 && upi && cur === 'INR' && !nprSale) {
    const bs = bs0;
    const pay = b.payment || {};
    const proofWaiting = pay.status === 'pending' && !!(pay.utr || pay.shotThumb);
    const rawOk = bs.ticket_pay_qr_upi !== false && b.status === 'confirmed' && !isCod && !proofWaiting;
    const live = liveQr;
    return { kind: 'due', due: due, paid: false, upi: upi, name: name,
      url: rawOk ? 'upi://pay?pa=' + enc(upi) + '&pn=' + enc(name) + '&am=' + due.toFixed(2) + '&cu=INR&tn=' + enc(b.id) : live,
      tap: one && !rawOk ? tapOf() : undefined };
  }
  if (due <= 0 && upi) {
    return { kind: 'upi', due: 0, paid: paid, upi: upi, name: name,
      url: 'upi://pay?pa=' + enc(upi) + '&pn=' + enc(name) + '&cu=INR' };
  }
  const tel = String(st.phone || '').replace(/[^\d+]/g, '');
  return { kind: 'office', due: due, paid: paid, upi: '', name: name,
    url: biz ? 'https://wa.me/' + biz + '?text=' + enc('Payment for booking ' + b.id + (due > 0 ? ' - ' + cur + ' ' + due : ''))
      : (tel ? 'tel:' + tel : 'https://' + location.host + '/#/ticket/' + enc(b.id)) };
}
/* The company name set like the logo (15 Oct 2026, owner: name with the
   trademark sign): the brand + ™, its legal form on a line of its own -
   "S Hari Global Pvt Ltd" -> S HARI GLOBAL™ / PRIVATE LIMITED. The same
   split as Ticket::brandParts() on the PNG / PDF ticket. */
function tkBrandHtml(name) {
  const n = String(name || 'S HARI GLOBAL PRIVATE LIMITED').replace(/\s+/g, ' ').trim().toUpperCase();
  const m = n.match(/^(.*?)[\s,.]*\b(?:PVT|PRIVATE)\.?\s*(?:LTD|LIMITED)\b\.?\s*(.*)$/);
  const brand = m && m[1].trim() ? m[1].trim() : n;
  const rest = m ? m[2].replace(/^[\s.,-]+|[\s.,-]+$/g, '') : '';
  const legal = m && m[1].trim() ? 'PRIVATE LIMITED' + (rest ? ' · ' + rest : '') : '';
  return '<b class="tk-brandname">' + esc(brand) + '<sup class="tk-tm">™</sup></b>'
    + (legal ? '<span class="tk-legal">' + esc(legal) + '</span>' : '');
}
/* The mantra line: the office's own wording when the server ever sends one
   (doc_mantra_line), else the i18n default (same Devanagari in every language). */
function tkMantraLine() {
  try { if (typeof fact === 'function') { const f = fact('doc.mantra_line', '') || fact('doc_mantra_line', ''); if (f) return String(f); } } catch (e) {}
  try {
    const s = (window.SHG_BOOT && SHG_BOOT.settings && SHG_BOOT.settings.doc_mantra_line) || (DB.settings && DB.settings.doc_mantra_line);
    if (s) return String(s);
  } catch (e) {}
  return t('tkMantra');
}
/* The pay half of the gold QR stub (the verify half is #tkQrBox). */
function tkGoldPayFigure(b, gp, money) {
  /* mp1 tk: no pay QR on a paid ticket - the PAID stamp in its place (cash: नगद प्राप्त भयो). */
  if (!gp) {
    if (b.status !== 'confirmed' && b.status !== 'completed') return '';   // cancelled / expired: no QR and no stamp
    /* wx1: pay-at-boarding with money due - the बसमा तिर्ने stamp, no QR */
    if (!!(b.codFlag || (b.payment && b.payment.method === 'cod'))) {
      const dueC = Math.max(0, Number(b.total || 0) - Math.max(0, Number(b.paidAmount || 0)));
      if (dueC > 0) {
        return '<figure class="tkg-qr tkg-qr-pay is-cod">'
          + '<div class="tkg-qr-frame tkg-cod-stamp" style="display:flex;flex-direction:column;align-items:center;justify-content:center;text-align:center;border:3px double #c2410c;border-radius:14px;color:#9a3412;font-weight:800;transform:rotate(-4deg);padding:10px;min-height:120px">'
          + '<span lang="ne" style="font-size:20px">बसमा तिर्ने</span><span style="font-size:13px;letter-spacing:.06em">PAY ON BOARDING</span></div>'
          + '<figcaption><b>' + esc('बसमा तिर्ने · Pay on boarding') + '</b>' + (dueC > 0 ? '<small>' + esc(money(dueC)) + '</small>' : '') + '</figcaption></figure>';
      }
    }
    const cash = !!(b.payment && b.payment.method === 'cash');
    return '<figure class="tkg-qr tkg-qr-pay is-paid tkg-paid-only"><div class="tkg-qr-frame" style="display:flex;flex-direction:column;align-items:center;justify-content:center;gap:4px;border-radius:50%;border:4px solid #177A48;color:#177A48;aspect-ratio:1;max-width:190px;margin:0 auto">'
      + '<b style="font-size:34px;line-height:1">PAID</b><small lang="ne" style="font-weight:700">' + esc(cash ? 'नगद प्राप्त भयो' : 'भुक्तानी भयो') + '</small>'
      + '<small>' + esc(cash ? 'Cash received' : 'Paid') + '</small></div>'
      + '<figcaption><b>' + esc(t('tkgPaid')) + '</b></figcaption></figure>';
  }
  if (gp.kind === 'npr') {
    return '<figure class="tkg-qr tkg-qr-pay is-due is-npr"><a class="tkg-qr-frame" id="tkPayQrBox" href="' + esc(gp.url) + '" target="_blank" rel="noopener" aria-label="eSewa QR">'
      + '<img src="' + esc(gp.url) + '" width="240" height="240" alt="' + esc(gp.esewaKind || 'eSewa / Fonepay') + ' QR" style="width:100%;height:auto"></a>'
      + '<figcaption><b>तिर्न बाँकी · NPR ' + esc(Number(gp.npr || 0).toLocaleString('en-IN')) + '</b><small>' + esc(gp.esewaKind || 'eSewa / Fonepay') + (gp.esewa ? ' · ' + esc(gp.esewa) : '') + '</small>'
      /* qa1 (30 Nov 2026): a static merchant QR carries no reference - ask for the PNR in the remarks */
      + (b.id ? '<small lang="ne">Remarks मा ' + esc(b.id) + ' लेख्नुहोस् · Write PNR in remarks</small>' : '')
      /* pay1: the pending Nepal ticket's way to the one payment page (pay / send the UTR) */
      + (gp.tap ? '<a class="tkg-pay-go" href="' + esc(gp.tap) + '" style="display:inline-block;margin-top:6px;font-weight:800">💳 तिर्नुहोस् / UTR पठाउनुहोस् · भुगतान करें / UTR भेजें · Pay / send UTR</a>' : '') + '</figcaption></figure>';
  }
  const cap = gp.kind === 'due' ? tf('tkgPayDue', { a: money(gp.due) })
    : (gp.kind === 'office' ? t('tkgPayOffice') : t('tkgPayUpi'));
  const sub = gp.kind === 'office' ? (gp.due > 0 ? money(gp.due) : '') : gp.upi;
  return '<figure class="tkg-qr tkg-qr-pay is-' + gp.kind + (gp.paid ? ' is-paid' : '') + '">'
    + '<a class="tkg-qr-frame" id="tkPayQrBox" href="' + esc(gp.tap || gp.url) + '"' + (gp.kind === 'office' ? ' target="_blank" rel="noopener"' : '')
    + ' aria-label="' + esc(cap) + '"><span class="tkg-qr-ph" aria-hidden="true">QR</span></a>'
    + (gp.paid ? '<span class="tkg-paid">' + esc(t('tkgPaid')) + '</span>' : '')
    + '<figcaption><b>' + esc(cap) + '</b>' + (sub ? '<small>' + esc(sub).replace('@', '@<wbr>') + '</small>' : '') + '</figcaption></figure>';
}

function renderStatus(id) {
  const b = DB.bookings.find(x => x.id === id);
  const body = $('#statusBody');
  try { TkLive.stop(); } catch (e) {}
  if (!b) {
    if (typeof TicketPoll !== 'undefined') TicketPoll.stop();
    body.innerHTML = '<div class="empty-state"><div class="big">🔍</div><h3>' + t('stNotFoundT') + '</h3><p>'
      + tf('stNotFoundP', { id: esc(id) }) + '</p>'
      /* pro1: a shared or old link on another phone - ticket number + mobile opens it */
      + (/^SHG-[A-Za-z0-9-]{4,30}$/.test(String(id || '')) ? '<a class="btn btn-orange" style="margin:0 8px 8px 0" href="#/my?pnr=' + encodeURIComponent(id) + '">' + esc(t('stOpenPhone')) + '</a>' : '')
      + '<a class="btn btn-blue" href="#/">' + t('btnHome') + '</a></div>';
    return;
  }
  /* A ticket this browser just sold (the checkout or the Quick Ticket card)
     is in this session's own-PNR list server-side — remember that here so the
     cancel modal does not ask for the WhatsApp code first. */
  try { if (!b.ownBrowser && window.SHG_JUST_BOOKED && window.SHG_JUST_BOOKED.pnr === b.id) { b.ownBrowser = true; persist('bookings'); } } catch (e) {}
  const r = routeById(b.routeId) || {};
  const rr = b.ret ? (routeById(b.ret.routeId) || {}) : null;
  /* The office cancelled this DEPARTURE (Admin -> Trips, D7-M2). The booking
     row stays 'confirmed' by design (the owner settles each one by hand), so
     the ticket says it plainly — no track, no countdown, no refund promise. */
  const tripCancelled = b.tripStatus === 'cancelled' || !!(b.live_status && b.live_status.key === 'trip_cancelled');
  /* 26 Nov 2026 (fx2 #13): the stored gender in the customer's language - only the exact
     known values; a blank or anything else prints as stored (a gender is never guessed). */
  const gWord = g => { const k = { Male: 'gM', Female: 'gF', Other: 'gO' }[g]; return k ? t(k) : (g || ''); };
  const paxRows = b.passengers.map((p, i) => '<tr><td>' + esc(seatLabel(p.seat, r.type, b.bookingType)) + (b.ret ? ' <small style="color:var(--muted)">/ ↩ ' + esc(seatLabel((b.ret.seats || [])[i] || '', rr.type, b.ret.bookingType)) + '</small>' : '') + '</td><td>' + esc(p.name) + (p.special ? ' <span class="chip" style="font-size:11px;padding:2px 8px">' + esc(t('patientTag')) + '</span>' : '') + '</td><td>' + esc(p.age) + '</td><td>' + esc(gWord(p.gender)) + '</td></tr>').join('');

  let band = '', extra = '', bpHeader = '';
  const stepper = paymentStepper(b);
  const rateBox = ratingCard(b);
  if (b.status === 'pending') {
    if (b.codFlag) {
      band = '<div class="status-band pending" style="border-color:#FF9800"><div class="big-ico">💵</div><h2>COD — Pay at Counter</h2><p>Seats ' + seatLabelJoin(b.seats, r.type, b.bookingType) + ' held. बोर्डिङ पोइन्टमा ' + inr(b.total) + ' नगद तिर्नुहोस्।<br>Pay <b>' + inr(b.total) + '</b> cash at the boarding counter before departure.</p></div>';
    } else {
      band = '<div class="status-band pending"><div class="big-ico">⏳</div><h2>' + t('stPendT') + '</h2><p>' + tf('stPendP', { s: seatLabelJoin(b.seats, r.type, b.bookingType) }) + '</p></div>';
      /* Proof was already sent inline during checkout (submitBooking → /api/payment.php),
         so the default state is "waiting" — no second upload prompt. A tiny
         "Resend proof" link is still available in case the first upload was
         unclear or the customer wants to re-share via WhatsApp. */
      var pvSub = PV.submissions.find(function(s) { return s.bookingId === b.id && s.status === 'pending'; });
      var verId = pvSub ? esc(pvSub.id) : esc(b.id);
      /* No fake "waiting for verification" when the proof never arrived
         (D4-M1) — the red resend band at the top says what to do instead. */
      /* 26 Nov 2026 (fx2 #2): the server says NO proof has arrived (payNotSent) - a "pay now"
         box with the proof entry as a real button, not "waiting for verification".
         fx2 #13: the waiting box speaks the customer's language (it was English only). */
      if (payNotSent(b)) extra = '<div class="pp-status show" style="margin-bottom:14px;background:#FFF8E1;border:1.5px solid #FFE082"><div class="pp-st-ico">💳</div><div class="pp-st-title">' + esc(t('stPayNowT')) + '</div>'
        + '<div class="pp-st-sub">' + esc(tf('stPayNowP', { s: seatLabelJoin(b.seats, r.type, b.bookingType) })) + '<br>'
        + '<button class="btn btn-orange" type="button" style="min-height:44px;margin-top:10px" onclick="shgPayGo(\'' + esc(b.id) + '\')">' + esc(t('stPayNowBtn')) + '</button></div></div>';
      else if (!b.proofPending) extra = '<div class="pp-status show waiting" style="margin-bottom:14px"><div class="pp-st-ico">⏳</div><div class="pp-st-title">' + esc(t('pvPending')) + '</div>'
        /* fx2 review: the office window (CONFIG.verifyTimeText, English) on an English page, its translation otherwise */
        + '<div class="pp-st-sub">' + tf('tkWaitWin', { w: '<b>' + esc((LANG === 'en' && CONFIG.verifyTimeText) || t('tkWaitWinDef')) + '</b>' }) + '<br>' + esc(t('tkWaitRef')) + ': <b>' + verId + '</b><br>'
        + '<a href="#" onclick="event.preventDefault(); shgPayGo(\'' + esc(b.id) + '\')" style="font-size:12px;color:var(--muted);text-decoration:underline">' + esc(t('proofResendBtn')) + '</a></div></div>';
    }
  } else if (b.status === 'confirmed') {
    band = '<div class="status-band confirmed"><div class="confetti-burst"><i></i><i></i><i></i><i></i><i></i><i></i><i></i><i></i></div><div class="confirm-checkmark"><svg viewBox="0 0 44 44"><circle class="ck-circle" cx="22" cy="22" r="20"/><polyline class="ck-check" points="13,23 20,30 32,16"/></svg></div><h2>' + t('stConfT') + '</h2><p>' + t('stConfP') + '</p></div>';
    /* Luxury boarding-pass header — Nepali-first design with city codes + bus arrow.
       Known cities map to airline-style codes; anything else falls back
       to the first three letters uppercased. */
    /* Codes + names come from stopDisplay() (02-config), the mirror of the
       server's Boarding::stopDisplay(): the passenger's OWN boarding and drop
       points, not the route's ends. */
    const fromD = stopDisplay(b.boarding, r.from), toD = stopDisplay(b.drop, r.to);
    const bpParsed = parseBP(b.boarding);
    const bpTimeFull = bpParsed.time ? nepaliTimeFull(bpParsed.time) : '';
    bpHeader = '<div class="bp-band' + (b.bookingType === 'private' ? ' bp-vip' : '') + '">'
      + (b.bookingType === 'private' ? '<span class="bp-ribbon" aria-hidden="true">VIP ⭐</span>' : '')
      + '<div class="bp-band-top"><span class="bp-title">' + t('tkBoardPass') + '</span><span class="bp-id">' + esc(b.id) + '</span></div>'
      + '<div class="bp-codes">'
      + '<div class="bp-code">' + esc(fromD.code) + '<small>' + esc(fromD.name || r.from || '') + '</small></div>'
      + '<span class="bp-arrow" aria-hidden="true"><i class="ln"></i><span class="pl">🚌</span><i class="ln arr"></i></span>'
      + '<div class="bp-code">' + esc(toD.code) + '<small>' + esc(toD.name || r.to || '') + '</small></div>'
      + '</div>'
      + (bpTimeFull ? '<div class="bp-time-hero"><span class="bp-time-np">' + esc(bpTimeFull) + '</span><span class="bp-time-en">' + esc(bpParsed.time) + ' IST</span></div>' : '')
      + '</div>';
  } else if (b.status === 'cancelled') {
    band = '<div class="status-band cancelled"><div class="big-ico">✕</div><h2>' + t('stCancT') + '</h2><p>' + t('stCancP') + (b.refundNote ? ' ' + esc(b.refundNote) : '') + '</p></div>';
  } else if (b.status === 'expired' || b.status === 'completed') {
    /* An expired hold is NOT a rejected payment: the seats were released by the
       expiry sweep and may already be resold, so offering to re-send proof
       would take money for a seat the passenger no longer holds. Send them to
       a fresh search instead. */
    band = '<div class="status-band cancelled"><div class="big-ico">⏱</div><h2>' + t('stExpT') + '</h2><p>' + t('stExpP') + ' — ' + t('supportLbl') + ': ' + esc(S().phone) + '</p></div>';
    extra = '<div class="pp-status show waiting" style="margin-bottom:14px"><div class="pp-st-ico">🔄</div><div class="pp-st-title">' + t('stExpT') + '</div>'
      + '<div class="pp-st-sub">' + t('stExpP') + '<br><a href="#/" style="font-size:13px;color:var(--orange);font-weight:700;text-decoration:underline">' + t('stExpBtn') + '</a></div></div>';
  } else {
    band = '<div class="status-band rejected"><div class="big-ico">!</div><h2>' + t('stRejT') + '</h2><p>' + esc(b.payment.reason || t('stRejP')) + ' — ' + t('supportLbl') + ': ' + esc(S().phone) + '</p></div>';
    /* Rejected payments get a clear re-submit path (§3): no ticket actions,
       but the customer can re-send a clearer proof for review, or call support. */
    extra = '<div class="pp-status show waiting" style="margin-bottom:14px;background:#FDECEC;border-color:#F3C6C6"><div class="pp-st-ico">🔄</div><div class="pp-st-title">' + t('rejResubT') + '</div>'
      + '<div class="pp-st-sub">' + t('rejResubP') + '<br><a href="#" onclick="event.preventDefault(); shgPayGo(\'' + esc(b.id) + '\')" style="font-size:13px;color:var(--orange);font-weight:700;text-decoration:underline">' + t('rejResubBtn') + '</a></div></div>';
  }

  /* Cabin class strip under the status band — gold VIP band for private
     cabins, blue chip for sharing. Null-safe: seater bookings skip both. */
  if (b.bookingType === 'private') {
    band += '<div class="vip-band">VIP ⭐ Private Cabin · Priority Boarding<small>👑 पूरा केबिन तपाईंको मात्र · पूरी केबिन सिर्फ आपकी · The whole cabin is exclusively yours — board first with VIP support.</small></div>';
  } else if (b.bookingType === 'sharing') {
    band += '<div class="share-band"><span class="share-chip">🤝 Sharing Sleeper' + (b.sharingTier ? ' · ' + esc(sharingTierLabel(b.sharingTier)) : '') + '</span></div>';
  }

  /* Fare by passenger count on the ticket itself (4 Sep 2026): the per-seat
     rate × the party size, shown above the breakdown for any multi-seat
     booking. Cabin bookings use the per-person share of the cabin price. */
  const paxN = (b.seats || []).length;
  const paxRate = b.bookingType && b.cabinLabel
    ? (paxN ? Math.round((b.cabinFare || b.total) / paxN) : 0)
    : (b.farePerSeat || (paxN ? Math.round((b.baseTotal || b.total) / paxN) : 0));
  const paxFareRow = paxN > 1 && paxRate > 0
    ? '<div class="sum-row"><span>' + tf('rowPaxFare', { n: paxN, f: inr(paxRate) }) + '</span><b>' + inr(paxRate * paxN) + '</b></div>'
    : '';
  let fareRows;
  if (b.bookingType && b.cabinLabel) {
    fareRows = paxFareRow + '<div class="sum-row"><span>' + esc(b.cabinLabel) + '</span><b>' + inr(b.cabinFare || b.total) + '</b></div>'
      + '<div class="sum-row"><span>' + esc(t('rowBookingType')) + '</span><b>' + esc(b.bookingType === 'private' ? t('cabPriv') : (b.bookingType === 'sharing' ? t('cabShare') : b.bookingType.charAt(0).toUpperCase() + b.bookingType.slice(1))) + '</b></div>'
      + (b.sharingTier ? '<div class="sum-row"><span>' + esc(t('rowShareTier')) + '</span><b>' + sharingTierLabel(b.sharingTier) + '</b></div>' : '')
      + (b.offerDiscount > 0 ? '<div class="sum-row disc"><span>🪔 ' + esc(b.offerTitle || '') + '</span><b>− ' + inr(b.offerDiscount) + '</b></div>' : '')
      + (b.tierDiscount > 0 ? '<div class="sum-row disc"><span>' + tf('loyRowTier', { t: esc(b.tierName || '⭐') }) + '</span><b>− ' + inr(b.tierDiscount) + '</b></div>' : '')
      + (b.pointsValue > 0 ? '<div class="sum-row disc"><span>' + t('loyRowPoints') + ' (' + b.pointsUsed + ')</span><b>− ' + inr(b.pointsValue) + '</b></div>' : '')
      + '<div class="sum-row"><span>' + t('tkFareT') + '</span><b>' + inr(b.total) + '</b></div>';
  } else {
    fareRows = paxFareRow + ((b.discount > 0 || b.fee > 0 || b.tierDiscount > 0 || b.pointsValue > 0 || b.offerDiscount > 0)
      ? '<div class="sum-row"><span>' + t('rowBase') + '</span><b>' + inr(b.baseTotal || b.total) + '</b></div>'
        + (b.discount > 0 ? '<div class="sum-row disc"><span>' + t('rowGroup') + '</span><b>− ' + inr(b.discount) + '</b></div>' : '')
        + (b.offerDiscount > 0 ? '<div class="sum-row disc"><span>🪔 ' + esc(b.offerTitle || '') + '</span><b>− ' + inr(b.offerDiscount) + '</b></div>' : '')
        + (b.tierDiscount > 0 ? '<div class="sum-row disc"><span>' + tf('loyRowTier', { t: esc(b.tierName || '⭐') }) + '</span><b>− ' + inr(b.tierDiscount) + '</b></div>' : '')
        + (b.pointsValue > 0 ? '<div class="sum-row disc"><span>' + t('loyRowPoints') + ' (' + b.pointsUsed + ')</span><b>− ' + inr(b.pointsValue) + '</b></div>' : '')
        + (b.fee > 0 ? '<div class="sum-row"><span>' + t('rowFee') + '</span><b>' + inr(b.fee) + '</b></div>' : '')
        + '<div class="sum-row"><span>' + t('tkFareT') + '</span><b>' + inr(b.total) + '</b></div>'
      : '<div class="sum-row"><span>' + t('tkFareT') + '</span><b>' + inr(b.total) + '</b></div>');
  }
  /* Who booked — the sign-in name + mobile, copied onto the ticket. */
  const bookedByName = ((b.passengers || [])[0] || {}).name || '';
  const bookedByPhone = fmtContact(b);   // "+977 98…" from the booking's own country (D6-14)
  const bookedByRow = (bookedByName || bookedByPhone)
    ? '<div class="sum-row"><span>' + t('tkBookedBy') + '</span><b>' + esc(bookedByName) + (bookedByPhone ? (bookedByName ? ' · ' : '') + esc(bookedByPhone) : '') + '</b></div>'
    : '';

  const retBlock = b.ret ? `
    <div class="ret-block">
      <div class="ret-tag">↩ ${t('tkRet')}</div>
      <div class="tk-route" style="margin-bottom:10px">
        <div class="city">${esc(rr.from || '—')}<small>${esc(t('tkDep'))} ${esc(rr.depTime || '')}</small></div>
        <span class="route-dash" style="flex:1;max-width:110px"><span class="dot"></span><span class="line"></span><span class="dot end"></span></span>
        <div class="city" style="text-align:right">${esc(rr.to || '—')}<small>${esc(t('tkArr'))} ${esc(rr.arrTime || '')}${rr.dayOffset ? ' (+' + rr.dayOffset + 'd)' : ''}</small></div>
      </div>
      <div class="tk-grid">
        <div class="sum-row"><span>${t('tkDate')}</span><b>${fmtDate(b.ret.date)}</b></div>
        <div class="sum-row"><span>${t('tkSeats')}</span><b>${seatLabelJoin(b.ret.seats, rr.type, b.ret.bookingType)}</b></div>
        <div class="sum-row"><span>${t('tkBoard')}</span><b>${esc(bpShort(b.ret.boarding))}</b></div>
        <div class="sum-row"><span>${t('tkDrop')}</span><b>${esc(bpShort(b.ret.drop))}</b></div>
      </div>
    </div>` : '';

  const crewBits = [];
  if (r.crewName) crewBits.push('<b>' + esc(r.crewName) + '</b> · <a href="tel:' + esc(digits(r.crewPhone)) + '">' + esc(r.crewPhone || '') + '</a>' + (b.ret ? ' <small>(' + t('tkOut') + ')</small>' : ''));
  if (rr && rr.crewName && (rr.crewName !== r.crewName || rr.crewPhone !== r.crewPhone)) {
    crewBits.push('<b>' + esc(rr.crewName) + '</b> · <a href="tel:' + esc(digits(rr.crewPhone)) + '">' + esc(rr.crewPhone || '') + '</a> <small>(' + t('tkRet') + ')</small>');
  }
  const crewBox = crewBits.length ? '<div class="crew-box">👨‍✈️ <div><small>' + t('tkCrew') + '</small>' + crewBits.join('<br>') + '</div></div>' : '';

  /* "Where is my bus?" (24 Sep 2026): the keyed public page with the live
     position and minutes to THIS passenger's stop, plus a one-tap share so
     the family at home can watch the same page. Only on a confirmed ticket. */
  const whereBox = (b.status === 'confirmed' && b.trackUrl && !tripCancelled)
    ? '<div class="crew-box where-box">📍 <div><small>' + t('tkWhereT') + '</small>'
      + '<a class="btn btn-blue btn-sm" href="' + esc(b.trackUrl) + '" target="_blank" rel="noopener" style="margin:6px 8px 0 0">' + t('tkWhereBtn') + '</a>'
      + (famShareOn() ? famShareBtn(b.trackUrl)
        : '<a class="btn btn-ghost btn-sm" href="https://wa.me/?text=' + encodeURIComponent(t('tkWhereShare') + ' ' + b.trackUrl) + '" target="_blank" rel="noopener" style="margin-top:6px">' + t('tkWhereFam') + '</a>')
      + '</div></div>'
    : '';

  /* Delay banner (8 Oct 2026, D7-M2): the office's delay from Admin -> Trips
     (schedules.delay_minutes, shipped on the booking as delayMin / delayNote).
     Nothing has written the old KV 'shg:delays' list since the S2 purge; it
     stays only as a fallback for an older cached copy. */
  let delay = null;
  if (b.status === 'confirmed' && !tripCancelled) {
    if (Number(b.delayMin) > 0) delay = { delayMinutes: Number(b.delayMin), note: b.delayNote || '' };
    else delay = (DB.delays || []).find(d => d.routeId === b.routeId && d.date === b.date) || null;
  }
  let delayBanner = delay
    ? '<div class="verify-note tk-delay" role="status" style="margin:0 0 14px">⏰ <span><b>'
      + tf('delayLine', { m: delay.delayMinutes }) + '</b>' + (delay.note ? ' ' + esc(delay.note) : '') + '</span></div>'
    : '';
  if (b.status === 'confirmed' && tripCancelled) {
    delayBanner = '<div class="tk-trip-cx" role="alert"><b>' + esc(t('tripCxT')) + '</b><span>' + esc(tf('tripCxP', { p: S().phone }))
      + (b.delayNote ? ' · ' + esc(b.delayNote) : '') + '</span>'
      + '<a class="btn btn-sm" href="tel:' + esc(digits(S().phone)) + '">📞 ' + esc(S().phone) + '</a></div>';
  }
  /* The payment proof never reached the office (D4-M1): a red band with a
     resend that survives a reload, until the server has it. */
  const proofBand = (b.status === 'pending' && b.proofPending)
    ? '<div class="tk-proof-fail" role="alert"><b>⚠️ ' + esc(t('proofFailT')) + '</b><span>' + esc(t('proofFailP')) + '</span>'
      + '<button class="btn btn-danger" type="button" id="proofResendBtn">' + esc(t('proofResendBtn')) + '</button></div>'
    : '';

  /* Bikram Sambat alongside the AD date — see nepaliBS() in 02-config.js.
     Empty string outside the BS table, so the strip degrades to AD-only. */
  const bsHero = (typeof nepaliBSFull === 'function') ? nepaliBSFull(b.date) : '';
  const heroStrip = b.status === 'confirmed' ? '<div class="status-hero-strip"><span class="sh-pnr">' + esc(b.id) + '</span><span class="sh-route">' + esc(parseBP(b.boarding || '').name || r.from || '') + ' → ' + esc(parseBP(b.drop || '').name || r.to || '') + '</span><span class="sh-date">' + nepaliDateFull(b.date) + (bsHero ? ' <small>· ' + esc(bsHero) + '</small>' : '') + '</span><span class="sh-total">' + inr(b.total) + '</span></div>' : '';
  /* ---- TICKET v2 (4 Sep 2026): simple, modern ------------------------
     One card: brand + status pill, route hero, QR beside the four things a
     passenger needs, three primary actions, everything else under "More".
     Every element id the handlers below bind to is kept (#ticketCard,
     #tkQrBox, #pdfBtn, #imgBtn, #shareBtn, #printBtn, #waBtn, #refreshBtn,
     #cancelBtn, #wxBox, .status-actions for the reminder button). */
  /* Route hero reads the passenger's own boarding + drop (stopDisplay, 02-config). */
  const fromD2 = stopDisplay(b.boarding || '', r.from), toD2 = stopDisplay(b.drop || '', r.to);
  const isCod2 = !!(b.codFlag || (b.payment && b.payment.method === 'cod'));
  const conf = b.status === 'confirmed';
  const soon = (b.status === 'pending' || conf) && depTimestamp(b) > Date.now() && !tripCancelled;
  let pill2;
  if (conf) pill2 = '<span class="tk2-pill ok">' + esc(t('stConfT')) + '</span>';
  else if (b.status === 'pending') pill2 = '<span class="tk2-pill pend">' + (isCod2 ? '💵 ' : '⏳ ') + esc(t(payNotSent(b) ? 'stPayNowT' : 'stPendT')) + '</span>';   // fx2 #2: no proof yet = not "under verification"
  else if (b.status === 'cancelled') pill2 = '<span class="tk2-pill off">✕ ' + esc(t('stCancT')) + '</span>';
  else if (b.status === 'expired' || b.status === 'completed') pill2 = '<span class="tk2-pill off">⏱ ' + esc(t('stExpT')) + '</span>';
  else pill2 = '<span class="tk2-pill bad">! ' + esc(t('stRejT')) + '</span>';
  let note2 = '';
  if (b.status === 'pending' && !isCod2 && b.proofPending) note2 = '';   // the red resend band above says it
  else if (b.status === 'pending' && !isCod2) note2 = '<div class="tk2-note wait">⏳ ' + tf(payNotSent(b) ? 'stPayNowP' : 'stPendP', { s: seatLabelJoin(b.seats, r.type, b.bookingType) }) + '</div>';
  else if (b.status === 'pending' && isCod2) note2 = '<div class="tk2-note cash">💵 ' + esc(seatLabelJoin(b.seats, r.type, b.bookingType)) + ' · ' + t('codCashNote') + '</div>';
  else if (conf && isCod2) note2 = '<div class="tk2-note cash">' + t('codCashNote') + '</div>';
  else if (b.status === 'cancelled') note2 = '<div class="tk2-note">' + t('stCancP') + (b.refundNote ? ' ' + esc(b.refundNote) : '') + '</div>' + refundBox(b);
  else if (b.status === 'expired' || b.status === 'completed') note2 = '<div class="tk2-note">' + t('stExpP') + ' — ' + t('supportLbl') + ': ' + esc(S().phone) + '</div>';
  else if (!conf) note2 = '<div class="tk2-note">' + esc(b.payment.reason || t('stRejP')) + ' — ' + t('supportLbl') + ': ' + esc(S().phone) + '</div>';
  /* Did the office's WhatsApp ticket reach the passenger? (17 Sep 2026.) Known
     once the ticket has been read back from track.php (b.wa defined); a
     confirmed ticket that has never synced asks the server once. */
  /* 8 Oct 2026 (D6-01): b.wa.state is the REAL delivery state (msg_ledger):
     ✅ only once WhatsApp says delivered/read; accepted/queued is "sending";
     failed keeps the warning. An older payload without `state` reads ok as
     before. */
  const waState = (b.wa && b.wa.state) ? b.wa.state : (b.wa ? (b.wa.ok ? 'delivered' : 'failed') : (b.wa === null ? 'none' : ''));
  /* "We are sending your ticket to WhatsApp (…1234)" — only while nothing is
     known yet or the send is pending; never next to the failed note. */
  const waDigits = String((b.contact && b.contact.phone) || '').replace(/\D/g, '');
  const showWaDirect = conf && !!(window.SHG_BOOT && SHG_BOOT.waDirect) && /^[1-9]\d{9,12}$/.test(waDigits)
    && (b.wa === null || waState === 'pending');
  if (conf) {
    if (b.wa === undefined) {
      if (!b._waSync && typeof syncBooking === 'function') {
        b._waSync = true;
        try { syncBooking(b).then(function () { if (b.wa !== undefined && location.hash === '#/ticket/' + b.id) renderStatus(b.id); }).catch(function () {}); } catch (e) {}
      }
    } else if (waState === 'delivered') {
      note2 += '<div class="tk2-note wa ok">📲 ' + tf('tkWaSent', { n: esc(b.wa.last4 || '') }) + '</div>';
    } else if (waState === 'failed') {
      note2 += '<div class="tk2-note wa warn">⚠️ ' + tf('tkWaFailed', { n: esc(b.wa.last4 || '') }) + '</div>';
    } else if (!showWaDirect && (waState === 'pending' || digits((b.contact && b.contact.phone) || ''))) {
      note2 += '<div class="tk2-note wa">📲 ' + t('tkWaPending') + '</div>';
    }
  }
  const bp2 = parseBP(b.boarding || '');
  const bpNp2 = bp2.time ? nepaliTimeFull(bp2.time) : '';
  const lead2 = (b.passengers || [])[0] || {};
  const paxN2 = (b.seats || []).length;
  const rate2 = b.farePerSeat || (paxN2 ? Math.round((b.baseTotal || b.total) / paxN2) : 0);
  const fareSub2 = (paxN2 > 1 && rate2 > 0 ? tf('rowPaxFare', { n: paxN2, f: inr(rate2) }) + ' · ' : '') + esc(payRefLabel(b));
  /* PWA layer (13 Sep 2026, 17-pwa.js): the Border Crossing Prep card for an
     India → Nepal ticket (opens itself 24 h before departure), the delay-alert
     push card, and the split-pay button on a pending group booking. Each is a
     guarded string — a missing 17-pwa.js leaves the ticket exactly as before.
     Declared BEFORE primary2: a pending ticket reads splitBtn there. */
  let borderCard = '', pushCard = '', splitBtn = '';
  try { if (window.SHGBorder && !tripCancelled) borderCard = window.SHGBorder.card(b) || ''; } catch (e) {}   // no "departure in 62 h" on a cancelled trip
  try { if (window.SHGPush) pushCard = window.SHGPush.card(b) || ''; } catch (e) {}
  try { if (window.SHGSplit) splitBtn = window.SHGSplit.button(b) || ''; } catch (e) {}
  /* One tap into OUR WhatsApp with the message already written, so the
     passenger only presses send. That inbound message opens the 24 h
     service window - the only way a ticket reaches a new customer while
     Meta has no payment method on the account (error 131042). */
  let waGetBtn = '';
  try {
    const bizWa = String((typeof S === 'function' && S().adminWhatsApp) || (typeof CONFIG !== 'undefined' && CONFIG.adminWhatsApp) || '').replace(/[^0-9]/g, '');
    if (bizWa) {
      const waAsk = conf
        ? 'मेरो बुकिङ ' + b.id + ' को टिकट पठाउनुहोस्।'
        : 'मेरो बुकिङ ' + b.id + ' को भुक्तानी QR र टिकट पठाउनुहोस्।';
      waGetBtn = '<a class="btn btn-wa tk2-wide" target="_blank" rel="noopener" href="https://wa.me/'
        + bizWa + '?text=' + encodeURIComponent(waAsk) + '">' + esc(t('tkWaGet')) + '</a>';   // fx2 #13: was Nepali for every language
    }
  } catch (e) {}

  /* Track = this passenger's OWN keyed tracker (trackUrl, k = track token),
     the same door as the bottom bar's TRACK; the Trip Companion stays in
     "More". Nothing to track on a departure the office cancelled. */
  const trackBtn2 = tripCancelled ? ''
    : '<a class="btn btn-blue" href="' + esc(b.trackUrl ? String(b.trackUrl) : '#/trip/' + b.id) + '">' + t('tkTrackBtn') + '</a>';
  /* 📍 Directions only from the OFFICIAL pickup coordinates (pickupMap is
     null when the stop has none — never a guessed position, D6-11). */
  const dirBtn2 = (conf && b.pickupMap && !tripCancelled)
    ? '<a class="btn btn-ghost" id="tkDirBtn" target="_blank" rel="noopener" href="' + esc(b.pickupMap) + '">' + esc(t('tkDirections')) + '</a>' : '';
  /* ✏️ Request correction: the WhatsApp request sheet with the PNR filled in
     — a message to the office, nothing changes by itself. */
  const fixBtn2 = (conf || b.status === 'pending')
    ? '<button class="btn btn-ghost" id="tkFixBtn" type="button">' + esc(t('tkFixReq')) + '</button>' : '';
  /* A guest's ticket can join their account once the WhatsApp code proves
     the number (D4-03): booking itself never signs anybody in. */
  const saveAcct2 = ((typeof USER === 'undefined' || !USER) && !isCounterSale() && digits((b.contact && b.contact.phone) || '') && (conf || b.status === 'pending'))
    ? '<button class="btn btn-ghost tk2-wide" id="tkSaveAcct" type="button">' + esc(t('tkSaveAcct')) + '</button>' : '';
  const primary2 = conf
    ? '<button class="btn btn-orange" id="imgBtn" type="button">' + t('btnImg') + '</button>'
      + '<button class="btn btn-wa" id="waBtn" type="button">🟢 ' + t('btnWa') + '</button>'
      /* mp1 tk (25 Nov 2026): Print beside Image + WhatsApp, visible the moment the ticket shows
         (it was folded inside "More"); the copy under More is gone so the id stays unique. */
      + '<button class="btn btn-ghost" id="printBtn" type="button">' + t('btnPrint') + '</button>'
      + trackBtn2
      + dirBtn2
      /* Return journey as its own ticket (17 Sep 2026): the engine books one
         leg per ticket (round_trip_on gate), so this starts a fresh search in
         the opposite direction with the same lead passenger — rebookFrom(id, true). */
      + '<button class="btn btn-ghost tk2-wide" id="retBookBtn" type="button">' + t('btnRetBook') + '</button>'
      + waGetBtn
      + saveAcct2
    : (b.status === 'pending' ? '<button class="btn btn-blue" id="refreshBtn" type="button">' + t('btnRefresh') + '</button>' + splitBtn : '')
      + (canCancel(b) ? '<button class="btn btn-danger-ghost" id="cancelBtn" type="button">' + t('btnCancel') + '</button>' : '')
      + waGetBtn
      + saveAcct2
      + '<a class="btn btn-orange" href="#/">' + t('tkNewTicket') + '</a>';
  const secondary2 = (conf ? '<button class="btn btn-ghost" id="pdfBtn" type="button">' + t('btnPdf') + '</button>'
      + (soon ? '<button class="btn btn-ghost" type="button" data-ics="' + esc(b.id) + '">' + t('btnCal') + '</button>' : '')
      + ((typeof navigator.share === 'function') ? '<button class="btn btn-ghost" id="shareBtn" type="button">' + t('btnShare') + '</button>' : '')
      + (tripCancelled ? '' : '<a class="btn btn-ghost" href="#/trip/' + esc(b.id) + '">🚌 ' + esc(t('tcMyTrip')) + '</a>')
      + moveDateBtn(b, '')
      + (canCancel(b) ? '<button class="btn btn-danger-ghost" id="cancelBtn" type="button">' + t('btnCancel') + '</button>' : '')
      + '<a class="btn btn-ghost" href="#/">' + t('tkNewTicket') + '</a>' : '')
    + fixBtn2
    + '<a class="btn btn-ghost" href="#/terms">' + esc(t('tkPolicy')) + '</a>'
    + '<a class="btn btn-ghost" href="#/">' + t('btnHome') + '</a>';
  const pax2 = (lead2.name ? esc(lead2.name) : '—') + (lead2.special ? ' <span class="chip" style="font-size:11px;padding:2px 8px">' + esc(t('patientTag')) + '</span>' : '');
  const phone2 = digits((b.contact && b.contact.phone) || '');
  /* 26 Nov 2026 (fx2 #9): the card's money as its own PDF and the server ticket print it -
     fbMoney() (11-pdf-ticket.js, a later deferred script, hence the guard): '₹2,200', or
     'NPR 2,880' at the frozen rate for an NPR sale. It was 'INR 2,200.00' on every ticket. */
  const money2 = amount => (typeof fbMoney === 'function') ? fbMoney(b, amount) : inr(amount);
  const paymentKnown2 = typeof b.paidAmount === 'number';
  const paid2 = Math.max(0, Number(b.paidAmount || 0));
  const due2 = coDueNow(b);
  const advLeft2 = b.status === 'pending' ? Math.max(0, Number(b.total || 0) - paid2 - due2) : 0;   // app1226: stays for boarding
  const merchant2 = S();
  /* Gold ticket (9 Oct 2026): the payment QR is on EVERY ticket, beside the
     verify QR (confirmed only) - see tkGoldPay() for the rule. */
  const gp2 = tkGoldPay(b);
  /* 26 Nov 2026 (fx2 #7): the pay card takes its link from tkGoldPay() - ONE rule. It built
     its own raw upi:// amount link, also on a pay-at-boarding ticket, while a proof was
     waiting and on an NPR sale (money paid twice, nothing recorded). Now: raw UPI only on a
     confirmed, not-COD ticket with no proof waiting; pending / proof waiting -> pay.php
     (records the UTR); COD (switch on), NPR sale, Nepal QR -> no card. */
  const payUrl2 = (paymentKnown2 && due2 > 0 && gp2 && gp2.kind === 'due') ? (gp2.tap || gp2.url) : '';   // pay1: the tap link (one page) when there is one
  /* A confirmed cash-on-boarding seat (D6-13): ONE message — cash due on
     boarding — instead of "verification pending" + SCAN & PAY + the cash note
     side by side. Paying now by UPI stays possible, folded away. */
  const codDue2 = isCod2 && due2 > 0 && (conf || b.status === 'pending');
  let paymentCard2 = payUrl2 ? '<section class="premium-pay-card"><div><h3>' + esc(t('premiumPay')) + '</h3><b>' + esc(inr(due2)) + '</b>' + (advLeft2 > 0 ? '<p>' + esc('अग्रिम · Advance — बाँकी ' + inr(advLeft2) + ' बस चढ्दा वा online') + '</p>' : '') + '<p>' + esc(merchant2.upiName || '') + '<br>' + esc(merchant2.upiId) + '</p><a class="btn btn-orange" href="' + esc(payUrl2) + '">' + esc(t('premiumPay')) + '</a></div><div id="premiumPayQr"><small>' + esc(codDue2 ? t('payScanUpi') : t('premiumPending')) + '</small></div></section>' : '';
  if (paymentCard2 && codDue2) paymentCard2 = '<details class="premium-pay-opt"><summary>' + esc(t('payNowUpiQ')) + '</summary>' + paymentCard2 + '</details>';
  const payStateLbl2 = codDue2 ? tf('codDueLbl', { a: money2(due2) }) : t(due2 <= 0 ? 'premiumPaid' : 'premiumPending');
  /* Live security band (9 Oct 2026) - confirmed tickets only, never on a
     departure the office cancelled. */
  let secBand = '';
  try { if (conf && !tripCancelled) { tkSecCss(); secBand = tkSecureBandHTML(b); } } catch (e) { secBand = ''; }
  /* mp1 tk: the clean ticket (ticket_clean_v2_on): no mantra / blessing, ONE flag by direction */
  const tkClean = !!(window.SHG_BOOT && SHG_BOOT.settings && SHG_BOOT.settings.ticket_clean_v2_on !== false);
  const tkFromNp = typeof isNepalPoint === 'function' && isNepalPoint(r.from) && !isNepalPoint(r.to);
  const qrStub2 = '<div class="tkg-perf" aria-hidden="true"></div>'
    + '<div class="tkg-stub' + (conf ? '' : ' solo') + '">'
    + (conf ? '<figure class="tkg-qr tkg-qr-verify"><div class="tk2-qr tkg-qr-frame" id="tkQrBox"></div><figcaption><b>' + esc(t('tkgVerify')) + '</b><small>' + t('tkQrNote') + '</small></figcaption></figure>' : '')
    + tkGoldPayFigure(b, gp2, money2)
    + '</div>';

  body.innerHTML = `
  ${proofBand}
  ${delayBanner}
  ${stepper}
  <div class="status-card tk2 tk2-gold${conf ? ' confirm-success' : ''}" id="ticketCard" data-pnr="${esc(b.id)}">
    ${tkClean ? '' : '<div class="tkg-mantra" lang="sa"><span aria-hidden="true">❖</span> ' + esc(tkMantraLine()) + ' <span aria-hidden="true">❖</span></div>'}
    <div class="tk2-head premium-ticket-head">
      <div class="tk2-brand">
        <img src="/assets/img/logo-mark-tm.webp?v=20261226a" width="439" height="228" alt="" loading="lazy" decoding="async">
        <div>${tkBrandHtml(CONFIG.company.name)}<small>${esc(t('tkEticket'))} · ${esc(t('tkServiceLine'))}</small><em>${esc(t('premiumTrust'))}</em></div>
      </div>
      ${tkClean ? '<img class="tk-flag1" src="/assets/img/flag-' + (tkFromNp ? 'np' : 'in') + '.png?v=20261226a" height="56" alt="' + (tkFromNp ? 'Nepal' : 'India') + '" style="height:56px;width:auto;border:2px solid #fff;box-shadow:0 1px 4px rgba(0,0,0,.25);align-self:center">' : '<img class="premium-ticket-bus" src="/assets/img/bus-shg-sm.webp?v=20261226a" width="600" height="312" alt="" decoding="async">'}
    </div>
    <div class="premium-ticket-status">${pill2}${b.ticketNumber ? '<span>' + esc(b.ticketNumber) + '</span>' : ''}${b.agentCode ? '<span style="background:var(--orange-100,#fff2e0);color:var(--orange-800,#7a3d00);padding:2px 10px;border-radius:20px;font-size:12px;font-family:var(--f-code)">🏷️ ' + esc(b.agentCode) + '</span>' : ''}</div>
    ${secBand}
    ${(typeof routeOverviewSVG === 'function') ? routeOverviewSVG({ from: (isNepalPoint(r.from) ? r.from : (parseBP(b.boarding || '').name || r.from)), to: (isNepalPoint(r.to) ? r.to : (parseBP(b.drop || '').name || r.to)), compact: true }) : ''}
    <div class="tk2-hero">
      <div class="tk2-pnr"><span>${esc(b.id)}</span><small>${esc(r.busName || '')}${r.busNo ? ' · ' + esc(r.busNo) : ''}</small></div>
      <div class="tk2-route">
        <div class="tk2-city"><b>${esc(fromD2.code)}</b><span>${esc(fromD2.name || r.from || '—')}</span><small>${esc(t('tkDep'))} ${esc(fromD2.time || r.depTime || '')} IST</small></div>
        <div class="tk2-arrow"><span>🚌</span><i></i></div>
        <div class="tk2-city to"><b>${esc(toD2.code)}</b><span>${esc(toD2.name || r.to || '—')}</span><small>${esc(t('tkArr'))} ${esc(r.arrTime || '')}${r.dayOffset ? ' (+' + r.dayOffset + 'd)' : ''}</small></div>
      </div>
      <div class="tk2-date"><span>📅 ${nepaliDateFull(b.date)}</span><span>${esc(fmtDate(b.date))}${bsHero ? ' · ' + esc(bsHero) : ''}</span></div>
    </div>
    ${note2}
    ${window.SHGBusLine ? SHGBusLine.html(b) : ''}
    <div class="tk2-ess">
      <div class="tk2-tiles">
        <div class="tk2-tile wide"><small>📍 ${esc(t('tkBoard'))}</small><b>${esc(bp2.name || bpShort(b.boarding))}</b>${bp2.time ? '<em><span class="np">' + esc(bpNp2) + '</span> · ' + esc(bp2.time) + ' IST</em>' : ''}</div>
        <div class="tk2-tile"><small>💺 ${esc(t('tkSeats'))}</small><b>${esc(seatLabelJoin(b.seats, r.type, b.bookingType))}</b><em>${paxN2} ${esc(t(paxN2 > 1 ? 'rowSeats' : 'qtSeatLbl'))}${b.bookingType === 'private' ? ' · 🔒 ' + esc(t('cabPriv')) : ''}</em></div>
        <div class="tk2-tile"><small>🏁 ${esc(t('tkDrop'))}</small><b>${esc(parseBP(b.drop || '').name || bpShort(b.drop) || '—')}</b></div>
        <div class="tk2-tile wide"><small>👤 ${esc(t('tkPaxLbl'))}</small><b>${pax2}</b>${phone2 ? '<em>' + esc(fmtContact(b)) + (paxN2 > 1 ? ' · ' + paxN2 + ' ' + esc(t('coPax')) : '') + '</em>' : ''}</div>
      </div>
    </div>
    <div class="tk2-fare"><div><span class="lbl">${esc(t('tkFareT'))}</span><div class="amt">${esc(money2(b.total))}</div></div><div class="sub">${fareSub2}</div></div>
    <div class="premium-passengers"><table class="pax-table"><thead><tr><th>${t('tkSeats')}</th><th>${t('coPax')}</th><th>${t('lblAge')}</th><th>${t('lblGender')}</th></tr></thead><tbody>${paxRows}</tbody></table></div>
    <div class="premium-payment-state ${due2 <= 0 ? 'paid' : ''}${codDue2 ? ' cod-due' : ''}"><b>${esc(payStateLbl2)}</b><span>${esc(money2(paid2))} · ${esc(t('premiumDue'))}: ${esc(money2(due2))}</span><span>${esc(payRefLabel(b))}</span></div>
    ${qrStub2}
    ${paymentCard2}
    <div class="tk2-actions">${primary2}</div>
    ${showWaDirect ? '<div id="tkWaDirect" role="status">' + esc(tf('tkWaDirect', { n: waDigits.slice(-4) })) + '</div>' : ''}
    ${conf && window.SHG_BOOT && SHG_BOOT.waHi ? '<a class="btn btn-block" id="tkWaHi" style="margin:8px 0 0;background:#11703F;border-color:#11703F;color:#fff" target="_blank" rel="noopener" href="https://wa.me/' + esc(String(SHG_BOOT.waHi).replace(/\D/g, '')) + '?text=' + encodeURIComponent('Hi ' + b.id) + '">💬 ' + esc(t('waHiBtn')) + '</a><p class="hint" style="margin:4px 2px 0;font-size:12px">' + esc(t('waHiNote')) + '</p>' : ''}
    <details class="tk2-more">
      <summary>${esc(t('tkMore'))}</summary>
      <div class="status-actions tk2-links">${secondary2}</div>
      <div class="tk-grid">
        <div class="sum-row"><span>${t('tkCoach')}</span><b>${esc(r.busName || '')} · ${esc(r.busNo || '')}</b></div>
        <div class="sum-row"><span>${t('tkPayRef')}</span><b style="font-family:var(--f-code)">${esc(payRefLabel(b))}</b></div>
        ${bookedByRow}
        ${b.agentCode ? '<div class="sum-row"><span>एजेन्ट कोड · Agent</span><b style="font-family:var(--f-code)">' + esc(b.agentCode) + '</b></div>' : ''}
        <div class="sum-row"><span>${t('tkBoard')}</span><b>${esc(bpShort(b.boarding))}</b></div>
        <div class="sum-row"><span>${t('tkDrop')}</span><b>${esc(bpShort(b.drop))}</b></div>
        ${fareRows}
      </div>
      ${retBlock}
      ${whereBox}
      ${crewBox}
      ${soon ? distanceWidgetHTML(b) : ''}
      ${soon ? '<div class="wx-box" id="wxBox"><small>' + tf('wxTitle', { c: esc(parseBP(b.drop).name || '') }) + '</small><b>…</b></div>' : ''}
      ${conf ? checklistHTML() : ''}
      ${conf ? '<div class="verify-note" style="margin:12px 0 0;background:#E9F8EF;border-color:#BFE8CF">💾 <span>' + t('saveTicketNote') + '</span></div>' : ''}
      <div class="tk2-company"><b>🇮🇳 S HARI GLOBAL PVT LTD 🇳🇵</b> · ${esc(CONFIG.company.mantra)}<br>CIN: ${esc(CONFIG.company.cin)}${CONFIG.company.gstin ? ' · GSTIN: ' + esc(CONFIG.company.gstin) : ''} · CEO: ${esc(CONFIG.company.ceo || '')}<br>☎ ${t('supportLbl')}: <a href="tel:${esc(digits(S().phone))}">${esc(S().phone)}</a> · <a href="mailto:${esc(S().email)}">${esc(S().email)}</a></div>
    </details>
    ${conf ? '<div class="tk2-foot"><div class="bp-barcode">' + barcodeSVG(b.id) + '<span class="bp-bc-id">' + esc(b.id) + '</span></div><div class="tk2-thanks">' + t('tkThanks') + '</div></div>' : ''}
    ${tkClean ? '' : '<div class="tkg-bless" lang="ne"><i aria-hidden="true"></i><span>' + esc(t('tkBless')) + '</span><i aria-hidden="true"></i></div>'}
    <div class="premium-ticket-support"><b>${esc(t('premiumTrust'))}</b><a href="tel:${esc(digits(S().phone))}">${esc(S().phone)}</a><span>${esc(location.host)}</span></div>
    ${extra}
  </div>
  ${borderCard /* tk3: the ticket first, the border check-list under it */}
  ${pushCard}
  ${rateBox}`;

  /* The pay QR lives in the gold stub now (tkGoldPay - the same UPI link
     with the amount when money is owed), so the pay card keeps its button
     and amount but no second copy of the same QR. */
  if (gp2 && !gp2.img) makeQR(gp2.url, 240).then(url => {
    const box = $('#tkPayQrBox');
    if (!box || box.closest('[data-pnr]').dataset.pnr !== b.id || !url) return;
    const img = new Image(); img.src = url; img.width = 240; img.height = 240; img.alt = gp2.kind === 'office' ? t('tkgPayOffice') : t('premiumPay');
    box.textContent = ''; box.appendChild(img);
  });
  if (b.status === 'confirmed') { var tc = $('#ticketCard'); if (tc) requestAnimationFrame(function () { tc.classList.add('confirm-anim'); }); }
  if (secBand) { try { TkLive.start(b); } catch (e) {} }
  if ((b.status === 'pending' || b.status === 'confirmed') && depTimestamp(b) > Date.now()) loadDestinationWeather(b);
  if (b.status === 'confirmed') {
    /* The SAME QR the PNG / PDF carry (D6-18): the keyed verify page, so a
       phone camera at a checkpoint opens the live status. The old unsigned
       text payload only when the server has not sent the link yet. */
    makeQR(b.verifyUrl || ticketQrPayload(b, r), 150).then(url => {
      if (!url) return;
      const box = $('#tkQrBox'); if (!box || box.closest('[data-pnr]').dataset.pnr !== b.id) return;
      const img = new Image(); img.src = url; img.width = 150; img.height = 150; img.alt = 'Ticket QR';
      box.insertBefore(img, box.firstChild);
    });
    $('#pdfBtn').onclick = () => downloadTicketPDF(b);
    /* §4 Auto-download the TICKET the first time a booking shows up
       confirmed — since 5 Sep 2026 that is the PNG image (opens straight
       in the gallery / WhatsApp; the PDF button stays for printing).
       Guarded by a persisted flag so it fires once per booking. */
    if (!b._autoDownloaded) {
      b._autoDownloaded = true;
      persist('bookings');
      setTimeout(() => { toast(t('autoDlToast')); try { downloadTicketImage(b); } catch (e) {} }, 600);   // the toast and the file arrive together, once the ticket itself is on screen
    }
    /* Keep this ticket readable with no network. The border crossing at
       Rupaidiha is the whole reason: the passenger is asked for it in the
       one place their phone has no data. Fire-and-forget — the worker
       fetches and stores it, and everything still works if there is no
       service worker at all. */
    if (typeof cacheTicketOffline === 'function') { try { cacheTicketOffline(b); } catch (e) {} }

    try { wireRatingCard(b); } catch (e) {}

    $('#printBtn').onclick = () => window.print();
    const imgBtn = $('#imgBtn'); if (imgBtn) imgBtn.onclick = () => downloadTicketImage(b);
    const shareBtn = $('#shareBtn'); if (shareBtn) shareBtn.onclick = () => shareTicket(b);
    if (typeof window.wireBoardingReminder === 'function' && !tripCancelled) window.wireBoardingReminder(b);
  }
  /* 8 Oct 2026 ticket actions: resend proof (D4-M1), request a correction
     (D6-11, the WhatsApp request sheet with this PNR), save to my account
     (D4-03, the WhatsApp-code sign-in pre-filled with the booking's number). */
  const prb = $('#proofResendBtn'); if (prb) prb.onclick = () => coResendProof(b.id);
  const fxb = $('#tkFixBtn');
  if (fxb) fxb.onclick = () => {
    if (typeof window.shgOpenWaReq === 'function' && window.shgOpenWaReq('correction', b.id)) return;
    const biz = String((S().adminWhatsApp) || (CONFIG && CONFIG.adminWhatsApp) || '').replace(/\D/g, '');
    if (biz) window.open('https://wa.me/' + biz + '?text=' + encodeURIComponent('Correct my ticket. PNR: ' + b.id), '_blank', 'noopener');
  };
  const sab = $('#tkSaveAcct');
  if (sab) sab.onclick = () => {
    const cc = String((b.contact && b.contact.cc) || '');
    const u = { phone: digits((b.contact && b.contact.phone) || ''), name: ((b.passengers || [])[0] || {}).name || '' };
    if (cc === '977') u.country = 'NP'; else if (cc === '91') u.country = 'IN';
    if (typeof openLoginModal === 'function') openLoginModal({ u: u });
  };
  if (b.status === 'pending') {
    /* Refresh now ASKS the server (17 Sep 2026) — it used to only redraw the
       local copy — and the same ticket is re-read every 20 s while it stays
       pending and on screen (TicketPoll, 05-router.js), so an approval shows
       up here without navigating away and back. */
    const rfBtn = $('#refreshBtn');
    if (rfBtn) rfBtn.onclick = () => {
      rfBtn.disabled = true; rfBtn.classList.add('loading');
      syncBookings([id]).then((changed) => {
        renderStatus(id);
        if (!changed) toast(t('tStatusFresh'));
      }).catch(() => { renderStatus(id); });
    };
    if (typeof TicketPoll !== 'undefined') TicketPoll.start(id);
  } else if (typeof TicketPoll !== 'undefined') {
    TicketPoll.stop();
  }
  const rbk = $('#retBookBtn'); if (rbk) rbk.onclick = () => rebookFrom(id, true);
  const wb = $('#waBtn'); if (wb) wb.onclick = () => waShare(id);
  const cb = $('#cancelBtn'); if (cb) cb.onclick = () => openCancelModal(id);
  /* 17-pwa.js wiring (13 Sep 2026): border checklist ticks + print, push
     opt-in, split-pay modal. Each guarded — the ticket never depends on them. */
  try { if (window.SHGBorder) window.SHGBorder.wire(b); } catch (e) {}
  /* Scoped to this view: a SmartBook ticket on the home page (27-smartbook.js, P2-2c)
     keeps its own hidden #pushCard earlier in the page, and a document-wide lookup
     would wire that one and leave this card's button dead. */
  try { if (window.SHGPush) window.SHGPush.wire(b, $('#statusBody')); } catch (e) {}
  try { if (window.SHGSplit) window.SHGSplit.wire(b); } catch (e) {}

  /* 🔔 Boarding reminder — browser Notification at departure − 90 min.
     In-session only (setTimeout, nothing persisted); every Notification
     API touch is guarded so unsupported browsers just see a toast. */
  const rb = $('#remindBtn');
  if (rb) rb.onclick = () => {
    try {
      if (!('Notification' in window)) { toast('⚠️ यो ब्राउजरमा सूचना छैन · इस ब्राउज़र में नोटिफिकेशन नहीं · notifications not supported.'); return; }
      const handlePerm = (perm) => {
        if (perm !== 'granted') { toast('⚠️ अनुमति अस्वीकृत — ब्राउजर सेटिङबाट अनुमति दिनुहोस् · ब्राउज़र सेटिंग से अनुमति दें · permission denied.'); return; }
        const dep = depTimestamp(b);
        const fireIn = dep - 90 * 60000 - Date.now();
        if (dep - Date.now() <= 12 * 3600000 && fireIn > 0) {
          setTimeout(() => {
            try { new Notification('🚌 Boarding soon — S Hari Global', { body: b.id + ' · Report 60 min early · ६० मिनेट अगाडि आउनुहोस् · ६० मिनट पहले पहुँचें' }); } catch (e2) {}
          }, fireIn);
          toast('🔔 Reminder set ✓ प्रस्थानभन्दा ९० मिनेट अगाडि सूचना आउँछ · प्रस्थान से 90 मिनट पहले सूचना आएगी (यो ट्याब खुला राख्नुहोस् · टैब खुला रखें)');
        } else {
          toast('🔔 Reminder on ✓ प्रस्थानको १२ घण्टाभित्र यो टिकट फेरि खोल्नुहोस् · प्रस्थान के 12 घंटे के भीतर यह टिकट फिर खोलें — reopen this ticket within 12h of departure.');
        }
      };
      const ret = Notification.requestPermission(handlePerm);
      if (ret && typeof ret.then === 'function') ret.then(handlePerm).catch(() => {});
    } catch (e) {}
  };
}

/* ----------------------------------------------------------------
   NEXT TICKET (5 Oct 2026). After a sale the ticket screen offers the next
   one at the very top - same route and date, straight back to the bus / seat
   map - instead of Home -> search again. A staff desk has its own bar
   (14-counter.js), so this one is for the public flow, where agents sell with
   their agent code.
---------------------------------------------------------------- */
function shgNextPassengerReset() {
  try { window.SHG_QUICK = null; window._shgQuickApplied = ''; } catch (e) {}
  try {
    const box = document.getElementById('seatQuick'); if (box) delete box.dataset.filled;
    ['sqName', 'sqPhone', 'qtName', 'qtPhone'].forEach(function (i) { const el = document.getElementById(i); if (el) el.value = ''; });
  } catch (e) {}
}
function shgNextTicket() {
  const j = window.SHG_JUST_BOOKED || {};
  try { if (typeof releaseMyLocks === 'function') releaseMyLocks(); } catch (e) {}
  const f = document.getElementById('searchForm'), fs = document.getElementById('fromSel'),
        ts = document.getElementById('toSel'), di = document.getElementById('dateInput');
  try {
    if (fs && j.from && [].some.call(fs.options, function (o) { return o.value === j.from; })) fs.value = j.from;
    if (ts && j.to && [].some.call(ts.options, function (o) { return o.value === j.to; })) ts.value = j.to;
    if (di && j.date) di.value = j.date;
    if (typeof setTripType === 'function') setTripType('one');
  } catch (e) {}
  if (f && fs && ts && di && fs.value && ts.value && di.value && fs.value !== ts.value) {
    try { f.dispatchEvent(new Event('submit', { bubbles: true, cancelable: true })); return; } catch (e) {}
  }
  location.hash = '#/';
}
(function () {
  function mount() {
    const m = /^#\/ticket\/(.+)$/.exec(location.hash || ''), j = window.SHG_JUST_BOOKED;
    if (!m || !j || decodeURIComponent(m[1]) !== j.pnr || Date.now() - j.at > 30 * 60000) return;
    if (typeof isCounterSale === 'function' && isCounterSale()) return;
    const body = document.getElementById('statusBody');
    if (!body || document.getElementById('nextTicketBar')) return;
    const el = document.createElement('div');
    el.id = 'nextTicketBar';
    el.style.cssText = 'display:flex;gap:10px;flex-wrap:wrap;margin:0 0 14px;position:sticky;top:8px;z-index:6';
    el.innerHTML = '<button type="button" class="btn btn-orange" id="nextTicketBtn" style="flex:1 1 220px;font-size:16px;padding:14px 16px">🎫 Next ticket · अर्को टिकट</button>'
      + '<a class="btn btn-blue" href="#/" style="flex:0 0 auto;padding:14px 16px">🏠 Home</a>';
    body.insertBefore(el, body.firstChild);
    document.getElementById('nextTicketBtn').addEventListener('click', shgNextTicket);
  }
  const rs = window.renderStatus;
  if (typeof rs === 'function') {
    window.renderStatus = function () { const r = rs.apply(this, arguments); try { mount(); } catch (e) {} return r; };
  }
})();
