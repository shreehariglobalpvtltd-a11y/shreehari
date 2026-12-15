/* =====================================================================
 * assets/js/payjourney.js — PayJourney (pj1, 1 Dec 2026)
 *
 * Owner (1 Dec, Nepali): "AiSensy ko payment jasto animation system -
 * mobile ra computer, ICICI Bank (India) ra Global IME Bank (Nepal)".
 *
 * A full-screen journey drawn ON TOP of PaySheet (includes/paysheet.php):
 *   open    : the bank's secure page is opening (shield, then a card picture
 *             with "taking you to the bank • • •"), then the browser goes there.
 *             Card number and OTP are typed ONLY on the bank's own page.
 *   confirm : back from the bank - a spinning coin while PaySheet asks the
 *             server (signed bank Status Check); slow after 60 s.
 *   ok      : the panel turns green, the tick is drawn, a receipt card
 *             (merchant, amount, date / time, PNR with copy, paid via) and
 *             "the ticket opens in N s".
 *   held    : the bank has the money, the booking could not take it - do
 *             not pay again, call the office.
 *   fail    : a short shake, try again.
 *
 * It decorates window.PaySheet: every original method runs FIRST (polling,
 * state, the ticket rules stay PaySheet's); this layer only shows what
 * PaySheet was told. Nothing here can mark money paid.
 * Reduced motion honoured; no images, no libraries; Nepali first.
 * window.SHG_PJ = {amount, cur, pnr, route, date, merchant, bank, demo, home}
 * ===================================================================== */
(function () {
  'use strict';
  if (window.PayJourney) return;
  var CFG = window.SHG_PJ || {};
  var reduce = !!(window.matchMedia && matchMedia('(prefers-reduced-motion: reduce)').matches);
  var BANKS = {
    icici: { ne: 'ICICI Bank', hi: 'ICICI Bank', en: 'ICICI Bank' },
    gibl: { ne: 'Global IME Bank', hi: 'Global IME Bank', en: 'Global IME Bank' },
    np: { ne: 'नेपाल QR (Fonepay)', hi: 'नेपाल QR (Fonepay)', en: 'Nepal QR (Fonepay)' },
    upi: { ne: 'UPI', hi: 'UPI', en: 'UPI' }
  };
  var T = {
    ne: {
      sum: 'तिर्ने रकम', pnr: 'PNR', route: 'यात्रा', date: 'मिति', to: 'भुक्तानी', lock: '🔒 {bank} को सुरक्षित भुक्तानी',
      open: 'सुरक्षित पेज खुल्दैछ', openSub: '{bank} को आफ्नै पेज खुल्छ।',
      bank: '{bank} तिर लैजाँदै', bankSub: 'कार्ड नम्बर र OTP बैंककै पेजमा मात्र हाल्नुहोस् — हाम्रो पेजमा होइन।', bankBar: 'बैंक पेज खुल्दैछ',
      s1: 'बैंकको पेज', s2: 'बैंकले पक्का गर्छ', s3: 'टिकट',
      confirm: 'भुक्तानी पक्का गर्दै…', confirmSub: 'केही सेकेन्ड लाग्छ। यो पेज बन्द नगर्नुहोस्।',
      slow: 'बैंकले अझै जवाफ दिएन', slowSub: 'पैसा काटिएको भए फेरि नतिर्नुहोस्। पक्का भएपछि टिकट WhatsApp मा आउँछ — पेज बन्द गरे पनि हुन्छ।',
      ok: 'भुक्तानी सफल', okSub: 'धन्यवाद! पैसा {merchant} को खातामा पुग्यो।', bankOk: 'बैंकमा पैसा पुग्यो', bankOkSub: 'टिकट पक्का हुँदैछ — एकछिनमा खुल्छ।',
      paidTo: 'प्राप्तकर्ता', when: 'मिति / समय', via: 'माध्यम', ref: 'सन्दर्भ', copy: 'कपी', copied: 'कपी भयो ✓',
      rcNote: '✓ बैंकले पक्का गरेको भुक्तानी', rcNoteN: '✓ भुक्तानी पक्का भयो', lockN: '🔒 सुरक्षित भुक्तानी', footN: '🔒 पैसा सिधै कम्पनीको खातामा', redirect: '{n} सेकेन्डमा टिकट खुल्छ', ticket: 'टिकट हेर्नुहोस्', done: 'ठीक छ',
      held: 'बैंकमा पैसा पुग्यो — फेरि नतिर्नुहोस्', heldSub: 'बुकिङमा केही फेरिएकाले अफिसले तपाईंलाई सम्पर्क गर्छ (टिकट वा फिर्ता)।', call: 'अफिसमा फोन',
      fail: 'भुक्तानी भएन', failSub: 'पैसा काटिएको छैन भने फेरि प्रयास गर्नुहोस्। काटिएको भए फेरि नतिर्नुहोस् — अफिसलाई भन्नुहोस्।', retry: 'फेरि प्रयास', close: 'बन्द',
      h1: 'बैंकसँग कुरा गर्दै…', h2: 'भुक्तानी जाँच्दै…', h3: 'लगभग भयो…', otherWay: 'अर्को तरिकाले तिर्ने',
      chip: 'भुक्तानी सफल ✓', demo: 'DEMO — पैसा होइन', foot: '🔒 {bank} · पैसा सिधै कम्पनीको खातामा'
    },
    hi: {
      sum: 'देय राशि', pnr: 'PNR', route: 'यात्रा', date: 'तारीख', to: 'भुगतान', lock: '🔒 {bank} का सुरक्षित भुगतान',
      open: 'सुरक्षित पेज खुल रहा है', openSub: '{bank} का अपना पेज खुलेगा।',
      bank: '{bank} पर ले जा रहे हैं', bankSub: 'कार्ड नंबर और OTP सिर्फ़ बैंक के पेज पर डालें — हमारे पेज पर नहीं।', bankBar: 'बैंक पेज खुल रहा है',
      s1: 'बैंक का पेज', s2: 'बैंक पुष्टि करेगा', s3: 'टिकट',
      confirm: 'भुगतान की पुष्टि हो रही है…', confirmSub: 'कुछ सेकंड लगेंगे। यह पेज बंद न करें।',
      slow: 'बैंक का जवाब अभी नहीं आया', slowSub: 'पैसा कटा है तो दोबारा न भरें। पुष्टि होते ही टिकट WhatsApp पर आएगा — पेज बंद कर सकते हैं।',
      ok: 'भुगतान सफल', okSub: 'धन्यवाद! पैसा {merchant} के खाते में पहुँच गया।', bankOk: 'बैंक में पैसा पहुँच गया', bankOkSub: 'टिकट पक्का हो रहा है — थोड़ी देर में खुलेगा।',
      paidTo: 'प्राप्तकर्ता', when: 'तारीख / समय', via: 'माध्यम', ref: 'संदर्भ', copy: 'कॉपी', copied: 'कॉपी हुआ ✓',
      rcNote: '✓ बैंक द्वारा पुष्टि किया गया भुगतान', rcNoteN: '✓ भुगतान पक्का हो गया', lockN: '🔒 सुरक्षित भुगतान', footN: '🔒 पैसा सीधे कंपनी के खाते में', redirect: '{n} सेकंड में टिकट खुलेगा', ticket: 'टिकट देखें', done: 'ठीक है',
      held: 'बैंक में पैसा पहुँच गया — दोबारा भुगतान न करें', heldSub: 'बुकिंग में कुछ बदला है, ऑफिस आपसे संपर्क करेगा (टिकट या वापसी)।', call: 'ऑफिस को फ़ोन',
      fail: 'भुगतान नहीं हुआ', failSub: 'पैसा नहीं कटा है तो फिर से कोशिश करें। कटा है तो दोबारा न भरें — ऑफिस को बताएं।', retry: 'फिर से कोशिश', close: 'बंद',
      h1: 'बैंक से बात हो रही है…', h2: 'भुगतान जाँच रहे हैं…', h3: 'लगभग हो गया…', otherWay: 'दूसरे तरीके से भुगतान',
      chip: 'भुगतान सफल ✓', demo: 'DEMO — असली पैसा नहीं', foot: '🔒 {bank} · पैसा सीधे कंपनी के खाते में'
    },
    en: {
      sum: 'Amount to pay', pnr: 'PNR', route: 'Trip', date: 'Date', to: 'Paying', lock: '🔒 Secure payment by {bank}',
      open: 'Opening the secure page', openSub: '{bank}\'s own page opens next.',
      bank: 'Taking you to {bank}', bankSub: 'Type the card number and OTP only on the bank\'s page — never on ours.', bankBar: 'Opening the bank page',
      s1: 'Bank page', s2: 'Bank confirms', s3: 'Ticket',
      confirm: 'Confirming payment…', confirmSub: 'This takes a few seconds. Please keep this page open.',
      slow: 'The bank has not answered yet', slowSub: 'If money was taken, do not pay again. The ticket comes on WhatsApp once confirmed — you may close this page.',
      ok: 'Payment successful', okSub: 'Thank you! The money reached {merchant}.', bankOk: 'The bank has your payment', bankOkSub: 'Your ticket is being confirmed — it opens shortly.',
      paidTo: 'Paid to', when: 'Date / time', via: 'Paid via', ref: 'Reference', copy: 'Copy', copied: 'Copied ✓',
      rcNote: '✓ Payment confirmed by the bank', rcNoteN: '✓ Payment confirmed', lockN: '🔒 Secure payment', footN: '🔒 Money goes straight to the company account', redirect: 'The ticket opens in {n} seconds', ticket: 'View ticket', done: 'Done',
      held: 'The bank has your money — do not pay again', heldSub: 'Something on the booking changed — our office contacts you (ticket or refund).', call: 'Call the office',
      fail: 'Payment did not go through', failSub: 'If no money was taken, try again. If it was taken, do not pay again — tell our office.', retry: 'Try again', close: 'Close',
      h1: 'Talking to the bank…', h2: 'Checking the payment…', h3: 'Almost there…', otherWay: 'Pay another way',
      chip: 'Payment successful ✓', demo: 'DEMO — no real money', foot: '🔒 {bank} · money goes straight to the company account'
    }
  };
  function lang() {
    var l = (document.documentElement.getAttribute('lang') || '').slice(0, 2);
    try { var s = localStorage.getItem('shg:lang'); if (s && T[s.slice(0, 2)]) l = s.slice(0, 2); } catch (e) {}
    return T[l] ? l : 'ne';
  }
  function t(k, v) {
    var l = lang(), s = (T[l] && T[l][k]) || T.en[k] || k;
    v = v || {};
    return s.replace(/\{(\w+)\}/g, function (m, n) { return v[n] != null ? String(v[n]) : (n === 'bank' ? bankName() : n === 'merchant' ? (CFG.merchant || 'S Hari Global Pvt Ltd') : m); });
  }
  function bankName(k) { var b = BANKS[k || CFG.bank] || BANKS.icici; return b[lang()] || b.en; }
  function money(n, c) {
    c = c || CFG.cur; var s = c === 'NPR' ? 'रू ' : '₹';
    try { return s + Number(n || 0).toLocaleString('en-IN', { maximumFractionDigits: 2 }); } catch (e) { return s + n; }
  }
  function esc(s) { return String(s == null ? '' : s).replace(/[&<>"']/g, function (c) { return { '&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;', "'": '&#39;' }[c]; }); }

  /* ---------- the layer (built once) ---------- */
  var MARK = '<svg viewBox="0 0 40 40" aria-hidden="true"><rect width="40" height="40" rx="10" fill="#fff"/><path d="M27 12.5c-1.6-1.4-3.9-2.3-6.6-2.3-4.4 0-7.4 2.3-7.4 5.7 0 3.2 2.4 4.5 6.4 5.4 3 .7 4 1.3 4 2.6 0 1.4-1.4 2.3-3.6 2.3-2.4 0-4.5-1-6-2.6l-2.2 3c1.9 1.9 4.8 3.1 8 3.1 4.7 0 7.7-2.4 7.7-6 0-3.2-2.2-4.6-6.5-5.5-2.9-.6-3.9-1.2-3.9-2.4 0-1.2 1.2-2 3.2-2 1.8 0 3.5.7 4.8 1.9z" fill="#C2410C"/></svg>';
  var SHIELD = '<svg viewBox="0 0 96 112" aria-hidden="true"><defs><linearGradient id="pjSg" x1="0" y1="0" x2="1" y2="1"><stop offset="0" stop-color="#EA580C"/><stop offset="1" stop-color="#9A3412"/></linearGradient></defs><path d="M48 4 88 18v34c0 26-17 46-40 56C25 98 8 78 8 52V18z" fill="url(#pjSg)"/><path d="M48 4 88 18v34c0 26-17 46-40 56z" fill="#fff" opacity=".08"/><path d="M58 38c-2.4-2-5.6-3.2-9.4-3.2-6.2 0-10.4 3.2-10.4 8 0 4.5 3.4 6.4 9 7.6 4.2 1 5.6 1.8 5.6 3.6 0 2-2 3.2-5.1 3.2-3.4 0-6.3-1.4-8.4-3.6l-3.1 4.2c2.7 2.7 6.7 4.3 11.3 4.3 6.6 0 10.9-3.4 10.9-8.4 0-4.5-3.1-6.5-9.2-7.8-4.1-.9-5.5-1.7-5.5-3.4 0-1.7 1.7-2.8 4.5-2.8 2.5 0 4.9 1 6.8 2.7z" fill="#fff"/></svg>';
  var root = null, el = {}, state = '', cur = {}, timers = [], lastFocus = null, slowT = 0, fromBank = '';

  function build() {
    if (root) return;
    root = document.createElement('div');
    root.className = 'pj'; root.setAttribute('role', 'dialog'); root.setAttribute('aria-modal', 'true'); root.setAttribute('aria-labelledby', 'pjT');
    root.innerHTML =
      '<div class="pj-card">' +
        '<i class="pj-wash" id="pjWash"></i><i class="pj-top" id="pjTop"></i>' +
        '<button type="button" class="pj-x" id="pjX">×</button>' +
        '<aside class="pj-side"><div class="pj-brand">' + MARK + '<span id="pjBrand"></span></div>' +
          '<div class="pj-sum"><small id="pjSumL"></small><div class="pj-amt" id="pjAmt"></div></div>' +
          '<p class="pj-meta" id="pjMeta"></p><p class="pj-lock" id="pjLock"></p><i class="pj-art-side"></i></aside>' +
        '<section class="pj-main"><div class="pj-stage">' +
          '<span class="pj-tag" id="pjTag" hidden></span>' +
          '<div class="pj-art" aria-hidden="true">' +
            '<div class="pj-shield">' + SHIELD + '</div>' +
            '<div class="pj-bcard"><i></i><b>•••• •••• ••••</b><small id="pjCardB"></small></div>' +
            '<svg class="pj-ring" viewBox="0 0 128 128"><circle class="tr" cx="64" cy="64" r="58"/><circle class="ar" cx="64" cy="64" r="58"/></svg>' +
            '<div class="pj-coin"><b id="pjCoin">₹</b></div>' +
            '<div class="pj-sparks"><i></i><i></i><i></i><i></i><i></i><i></i><i></i><i></i></div>' +
            '<div class="pj-tick"><svg viewBox="0 0 110 110"><circle cx="55" cy="55" r="48"/><path d="M34 57l14 14 28-30"/></svg></div>' +
            '<div class="pj-bad">!</div><div class="pj-held" id="pjHeldC">₹</div>' +
          '</div>' +
          '<h2 id="pjT" tabindex="-1"></h2><div class="pj-big" id="pjBig"></div><p id="pjS"></p>' +
          '<div class="pj-bar" id="pjBar"><span id="pjBarT"></span><span class="pj-dots"><i></i><i></i><i></i></span></div>' +
          '<ol class="pj-steps" id="pjSteps" hidden></ol>' +
          '<div class="pj-rc" id="pjRc"></div>' +
          '<p class="pj-cd" id="pjCd" aria-hidden="true"></p>' +
          '<div class="pj-act"><button type="button" class="pri" id="pjPri" hidden></button><button type="button" id="pjSec" hidden></button></div>' +
        '</div><p class="pj-foot" id="pjFoot"></p><p class="pj-sr" id="pjLive" aria-live="polite"></p></section>' +
      '</div>';
    document.body.appendChild(root);
    ['pjX', 'pjWash', 'pjTop', 'pjBig', 'pjBrand', 'pjSumL', 'pjAmt', 'pjMeta', 'pjLock', 'pjTag', 'pjCardB', 'pjCoin', 'pjHeldC', 'pjT', 'pjS', 'pjBar', 'pjBarT', 'pjSteps', 'pjRc', 'pjCd', 'pjPri', 'pjSec', 'pjFoot', 'pjLive']
      .forEach(function (id) { el[id] = document.getElementById(id); });
    el.pjX.onclick = function () { close(); };
    document.addEventListener('keydown', function (e) {
      if ((e.key === 'Escape' || e.key === 'Esc') && isOpen() && state !== 'open' && state !== 'bank') close();
      if (e.key === 'Tab' && isOpen()) trap(e);
    });
  }
  function trap(e) {
    var f = root.querySelectorAll('button:not([hidden]),a[href]:not([hidden])'), a = [];
    for (var i = 0; i < f.length; i++) { if (f[i].offsetParent !== null) a.push(f[i]); }
    if (!a.length) return;
    var first = a[0], last = a[a.length - 1];
    if (e.shiftKey && document.activeElement === first) { e.preventDefault(); last.focus(); }
    else if (!e.shiftKey && document.activeElement === last) { e.preventDefault(); first.focus(); }
  }
  function later(fn, ms) { var id = setTimeout(fn, ms); timers.push(id); return id; }
  function clear() { timers.forEach(clearTimeout); timers = []; clearInterval(slowT); slowT = 0; }
  function isOpen() { return !!root && root.className.indexOf(' on') >= 0; }

  /** The bank this screen may name: the one the caller gave (the bank page / Instant UPI flows), the
      page's own in the demo lab - otherwise none (a UTR / QR payment the office confirmed names no bank). */
  function named(o) { return (o && o.bank) || (CFG.demo ? CFG.bank : ''); }
  function side(o) {
    var c = o.cur || CFG.cur;
    el.pjBrand.textContent = CFG.brand || 'S HARI GLOBAL';
    el.pjSumL.textContent = t('sum');
    el.pjAmt.textContent = money(o.amount != null ? o.amount : CFG.amount, c);
    var m = [];
    if (CFG.pnr) m.push('<span>' + esc(t('pnr')) + ' <b>' + esc(CFG.pnr) + '</b></span>');
    if (CFG.route) m.push('<span>' + esc(CFG.route) + '</span>');
    if (CFG.date) m.push('<span>' + esc(CFG.date) + '</span>');
    el.pjMeta.innerHTML = m.join(' ');
    var b = named(o);   /* a bank is named only when this payment really went through it */
    el.pjLock.textContent = b ? t('lock', { bank: bankName(b) }) : t('lockN');
    el.pjFoot.textContent = b ? t('foot', { bank: bankName(b) }) : t('footN');
    el.pjCoin.textContent = el.pjHeldC.textContent = c === 'NPR' ? 'रू' : '₹';
    el.pjTag.hidden = !(o.uat || CFG.demo); el.pjTag.textContent = CFG.demo ? t('demo') : 'UAT TEST';
  }
  function show(s, o) {
    build(); clear();
    var was = isOpen();
    cur = o || {}; state = s; root.setAttribute('data-s', s);
    side(cur);
    root.className = 'pj on'; document.documentElement.classList.add('pj-open');
    el.pjBar.hidden = false; el.pjSteps.hidden = true; el.pjRc.innerHTML = ''; el.pjCd.textContent = ''; el.pjBig.textContent = '';
    if (s !== 'ok') el.pjWash.className = 'pj-wash';
    bar(0);
    btn(el.pjPri, '', null); btn(el.pjSec, '', null);
    el.pjX.hidden = s === 'open' || s === 'bank';
    el.pjX.setAttribute('aria-label', t('close'));
    if (!was) { lastFocus = document.activeElement; later(function () { try { el.pjT.focus({ preventScroll: true }); } catch (e) {} }, 60); }
  }
  function text(k, sub, v) { el.pjT.textContent = t(k, v); el.pjS.textContent = sub ? t(sub, v) : ''; el.pjLive.textContent = el.pjT.textContent + '. ' + el.pjS.textContent; }
  function btn(b, label, fn) { b.hidden = !label; b.textContent = label || ''; b.onclick = fn || null; }
  /** The thin line on top: fills over ms (opening the bank page) or drains over ms (the countdown to the ticket). 0 = off. */
  function bar(ms, drain) {
    var b = el.pjTop; b.style.transitionDuration = '0ms'; b.className = 'pj-top' + (ms && drain ? ' full' : '');
    if (!ms || reduce) return;
    void b.offsetWidth;                                   /* the start state is painted before the run */
    b.style.transitionDuration = ms + 'ms'; b.className = 'pj-top ' + (drain ? 'drain' : 'run');
  }
  /** The amount counts up once (0.6 s); with reduced motion it is simply there. */
  function countUp(node, to, c) {
    if (reduce || !(to > 0) || !window.requestAnimationFrame) { node.textContent = money(to, c); return; }
    var s0 = performance.now(), d = 600;
    (function f(n) { var k = Math.max(0, Math.min(1, (n - s0) / d)), e = 1 - Math.pow(1 - k, 3); if (k < 1 && state === 'ok') { node.textContent = money(Math.round(to * e), c); requestAnimationFrame(f); } else { node.textContent = money(to, c); } })(s0);
  }
  /** Success: the green grows out of the tick until it fills the panel (one small disc, scaled on the GPU). */
  function wash() {
    var w = el.pjWash, card = root.firstChild, a = root.querySelector('.pj-art');
    if (!card || !a || !card.getBoundingClientRect) { w.className = 'pj-wash go'; return; }
    var c = card.getBoundingClientRect(), r = a.getBoundingClientRect();
    var x = r.left + r.width / 2 - c.left, y = r.top + r.height / 2 - c.top;
    var far = Math.sqrt(Math.pow(Math.max(x, c.width - x), 2) + Math.pow(Math.max(y, c.height - y), 2));
    w.style.left = (x - 50) + 'px'; w.style.top = (y - 50) + 'px';
    w.style.setProperty('--pj-s', String(Math.ceil(far / 50) + 1));
    if (w.className.indexOf(' go') < 0) { void w.offsetWidth; w.className = 'pj-wash go'; }
  }
  function steps(now) {
    var k = ['s1', 's2', 's3'], h = '';
    for (var i = 0; i < k.length; i++) h += '<li class="' + (i < now ? 'done' : i === now ? 'now' : '') + '">' + esc(t(k[i])) + '</li>';
    el.pjSteps.innerHTML = h; el.pjSteps.hidden = false;
  }
  function close(keepSheet) {
    if (!isOpen()) return;
    clear(); var was = state, o = cur; state = '';
    root.className = 'pj'; document.documentElement.classList.remove('pj-open');
    try { if (lastFocus && lastFocus.focus) lastFocus.focus(); } catch (e) {}
    if (!keepSheet && window.PaySheet && orig.close && (was === 'ok' || was === 'held' || was === 'fail')) { try { orig.close(); } catch (e) {} }
    if (was === 'ok') chip(o);
    if (o.onClose) o.onClose();
  }

  /* ---------- the moments ---------- */
  /** A. the bank's secure page is opening: shield → card picture → go. */
  function opening(href, o) {
    o = o || {}; show('open', o);
    text('open', 'openSub', { bank: bankName(o.bank) });
    el.pjCardB.textContent = (CFG.brand || 'S HARI GLOBAL');
    steps(0);
    var go = function () { if (o.noGo) { if (o.after) o.after(); return; } try { location.href = href; } catch (e) {} };
    if (reduce) { later(go, 250); return; }
    bar(o.wait || 2200);
    later(function () {
      if (state !== 'open') return;
      state = 'bank'; root.setAttribute('data-s', 'bank');
      text('bank', 'bankSub', { bank: bankName(o.bank) });
      el.pjBarT.textContent = t('bankBar');
    }, 900);
    later(go, o.wait || 2200);
  }
  /** C. back from the bank: the coin spins while PaySheet asks the server. */
  function confirming(o) {
    o = o || {}; if (state === 'ok' || state === 'held') return;
    if (o.bank) fromBank = o.bank;
    show('confirm', o); text('confirm', 'confirmSub'); steps(1);
    var t0 = Date.now(), hint = function () {
      if (state !== 'confirm') return;
      var sec = Math.floor((Date.now() - t0) / 1000);
      el.pjCd.textContent = t(sec < 6 ? 'h1' : sec < 20 ? 'h2' : 'h3') + ' · ' + Math.floor(sec / 60) + ':' + ('0' + (sec % 60)).slice(-2);
    };
    hint(); slowT = setInterval(hint, 1000);
    later(function () { if (state === 'confirm') { state = 'slow'; root.setAttribute('data-s', 'slow'); clearInterval(slowT); slowT = 0; el.pjCd.textContent = ''; text('slow', 'slowSub'); btn(el.pjSec, t('close'), function () { close(true); }); el.pjX.hidden = false; } }, o.slowAfter || 60000);
  }
  /** D. the server said paid (PaySheet.success): green, tick, receipt, countdown. */
  function success(o) {
    o = o || {};
    if (state === 'ok' && !(cur.bankOnly && !o.bankOnly)) return;   /* only an upgrade (bank → ticket confirmed) redraws */
    show('ok', o);
    text(o.bankOnly ? 'bankOk' : 'ok', o.bankOnly ? 'bankOkSub' : 'okSub');
    wash();
    countUp(el.pjBig, Number(o.amount != null ? o.amount : CFG.amount) || 0, o.cur);
    var now = new Date(), when = '';
    try { when = now.toLocaleDateString('en-GB', { day: 'numeric', month: 'short', year: 'numeric' }) + ', ' + now.toLocaleTimeString('en-IN', { hour: 'numeric', minute: '2-digit' }); } catch (e) { when = now.toString(); }
    var ref = o.ref || CFG.pnr || '';
    el.pjRc.innerHTML =
      '<div class="pj-rc-h"><b>' + esc(CFG.merchant || 'S Hari Global Pvt Ltd') + '</b><strong>' + esc(money(o.amount != null ? o.amount : CFG.amount, o.cur)) + '</strong></div>' +
      '<dl><dt>' + esc(t('when')) + '</dt><dd>' + esc(when) + '</dd>' +
      (o.via || named(o) ? '<dt>' + esc(t('via')) + '</dt><dd>' + esc(o.via || bankName(named(o))) + '</dd>' : '') +
      (ref ? '<dt>' + esc(t('ref')) + '</dt><dd><span id="pjRef">' + esc(ref) + '</span><button type="button" class="pj-cp" id="pjCp">' + esc(t('copy')) + '</button></dd>' : '') +
      '</dl><p class="pj-rc-n">' + esc(t(named(o) ? 'rcNote' : 'rcNoteN')) + '</p>';
    var cp = document.getElementById('pjCp');
    if (cp) cp.onclick = function () {
      var ok = function () { cp.textContent = t('copied'); };
      try { navigator.clipboard.writeText(ref).then(ok, ok); } catch (e) { ok(); }
    };
    buzz([18, 40, 26]);
    var href = o.href;
    if (href && !o.stay) {
      var n = o.seconds || 5;
      btn(el.pjPri, t('ticket'), function () { goTo(href); });
      bar(n * 1000, true);
      var tick = function () { el.pjCd.textContent = t('redirect', { n: n }); if (n <= 0) { goTo(href); return; } n--; later(tick, 1000); };
      tick();
    } else {
      btn(el.pjPri, t('done'), function () { close(); });
      if (href) btn(el.pjSec, t('ticket'), function () { goTo(href); });
    }
  }
  /* a short buzz - only after the customer touched the page (browsers refuse it before), never with reduced motion */
  function buzz(p) {
    try { if (!reduce && navigator.vibrate && navigator.userActivation && navigator.userActivation.hasBeenActive) navigator.vibrate(p); } catch (e) {}
  }
  function goTo(href) { clear(); try { location.replace(href); } catch (e) { location.href = href; } }
  function held(o) {
    o = o || {}; if (state === 'ok') return;
    show('held', o); text('held', 'heldSub');
    if (o.tel) btn(el.pjPri, t('call'), function () { location.href = 'tel:' + o.tel; });
    btn(el.pjSec, t('close'), function () { close(); });
  }
  function fail(o) {
    o = o || {}; if (state === 'ok' || state === 'held') return;
    show('fail', o); el.pjT.textContent = o.title || t('fail'); el.pjS.textContent = o.sub || t('failSub');
    el.pjLive.textContent = el.pjT.textContent + '. ' + el.pjS.textContent;
    if (o.retry) btn(el.pjPri, t('retry'), function () { var r = o.retry; close(true); r(); });
    btn(el.pjSec, t(o.retry ? 'otherWay' : 'close'), function () { close(); });
    buzz(60);
  }
  /** H. back on the page: the summary card says paid, with Done. */
  function chip(o) {
    var head = document.getElementById('pp1Head') || document.getElementById(CFG.chipAt || '') || document.querySelector('main .card');
    if (!head || head.querySelector('.pj-chip')) return;
    var d = document.createElement('div'); d.className = 'pj-chip'; d.setAttribute('role', 'status');
    var s = document.createElement('span'); s.textContent = o && o.bankOnly ? t('bankOk') + ' ✓' : t('chip'); d.appendChild(s);
    var a = document.createElement('a'); a.textContent = t('done'); a.href = (o && o.href) || CFG.home || '/'; d.appendChild(a);
    head.appendChild(d);
  }

  /* ---------- decorate PaySheet (its method runs first, always) ---------- */
  var orig = {};
  /* held / failed come only from the bank flows today (ICICI bank page, Instant UPI) */
  function withBank(o) { var c = {}; o = o || {}; for (var k in o) c[k] = o[k]; if (!c.bank) c.bank = fromBank || 'icici'; return c; }
  function wrap() {
    var P = window.PaySheet;
    if (!P || P.__pj) return !!P;
    P.__pj = true;
    ['open', 'success', 'held', 'fail', 'close'].forEach(function (k) { orig[k] = P[k]; });
    P.open = function (m, o) {
      var r = orig.open.apply(P, arguments);
      /* only the way back from a bank page (no QR, no apps to tap): UPI / QR / office-check sheets stay PaySheet's */
      if (m !== 'verify' && o && !o.qr && !o.apps && !o.again && !o.other) confirming({ amount: o.amount, cur: o.cur, uat: o.uat, bank: 'icici' });
      return r;
    };
    P.success = function (o) {
      o = o || {};
      var mine = {}; for (var k in o) mine[k] = o[k];
      if (o.href && !o.stay) mine.stay = true;          /* the journey's countdown opens the ticket, not PaySheet's 2 s timer */
      var r = orig.success.call(P, mine);
      /* the bank is named only when the money came through it: back from the bank page, or PaySheet's own bank trust line */
      var shown = {}; for (var j in o) shown[j] = o[j];
      if (!shown.bank && (fromBank || o.trust)) shown.bank = fromBank || 'icici';
      success(shown);
      return r;
    };
    P.held = function (o) { var r = orig.held.apply(P, arguments); held(withBank(o)); return r; };
    P.fail = function (o) { var r = orig.fail.apply(P, arguments); fail(withBank(o)); return r; };
    P.close = function () { var r = orig.close.apply(P, arguments); if (isOpen()) close(true); return r; };
    return true;
  }
  /* A. any link to the bank's page plays the opening first (left click, no modifier keys) */
  document.addEventListener('click', function (e) {
    if (e.defaultPrevented || e.button !== 0 || e.metaKey || e.ctrlKey || e.shiftKey || e.altKey) return;
    var a = e.target && e.target.closest ? e.target.closest('a[href*="/payment/initiate_payment.php"]') : null;
    if (!a || a.target === '_blank') return;
    e.preventDefault();
    /* p1: already on the way to the bank - a second tap / Enter must not open a second bank payment */
    if (state === 'open' || state === 'bank') return;
    opening(a.href, { bank: 'icici' });
  }, false);
  /* the bank page came back via the browser's back button (bfcache): never leave the layer up */
  window.addEventListener('pageshow', function (e) { if (e.persisted && (state === 'open' || state === 'bank')) close(true); });

  var api = {
    configure: function (c) { for (var k in c) CFG[k] = c[k]; },
    opening: opening, confirming: confirming, success: success, held: held, fail: fail, chip: chip,
    close: function () { close(true); }, isOpen: isOpen, state: function () { return state; }, t: t, wrap: wrap
  };
  window.PayJourney = api;
  if (!wrap()) document.addEventListener('DOMContentLoaded', wrap);
})();
