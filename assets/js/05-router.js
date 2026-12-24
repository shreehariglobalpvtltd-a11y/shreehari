
/* ================================================================
   [JS] 5. ROUTER — swaps the .view sections based on the URL hash.
   #/  #/results  #/seats  #/checkout  #/ticket/<ID>  #/my  #/terms  #/admin
================================================================ */
const Flow = {
  tripType: 'one',              // 'one' | 'round'
  from: '', to: '', date: '', retDate: '',
  legIndex: 0,                  // 0 = outbound, 1 = return
  legs: [],                     // finished legs: {routeId,date,seats,boarding,drop,fare,sid}
  route: null, seats: [],       // the leg being picked right now
  scheduleId: 0,                // extra bus on the same date (Bus Calendar, 5 Sep 2026); 0 = the daily bus
  fareOverride: 0,              // this departure's own per-seat price (4 Sep 2026); 0 = the normal fare
  draftId: '', shotThumb: '',
  /* The compressed jpeg from the screenshot uploader, kept so the submit
     step uploads it directly instead of rebuilding it from shotThumb's
     base64 while the passenger waits. */
  shotBlob: null
};

/* §1.3/§10 Booking progress line — fills as the passenger advances through the
   booking flow (Results 40 → Seats 60 → Checkout 80 → Ticket 100) and stays
   hidden on every other view. The bar element is created on first use so this
   is fully additive (no markup edit). On reaching the ticket it snaps to 100%,
   pulses once, then fades away. */
const BOOK_PROGRESS_PCT = { results: 40, seats: 60, checkout: 80, status: 100 };
function updateBookProgress(name) {
  const pct = BOOK_PROGRESS_PCT[name];
  let bar = document.getElementById('bookProgress');
  if (pct == null) { if (bar) bar.classList.remove('on', 'pulse'); return; }
  if (!bar) {
    bar = document.createElement('div');
    bar.id = 'bookProgress'; bar.className = 'book-progress'; bar.setAttribute('aria-hidden', 'true');
    bar.innerHTML = '<i></i>';
    document.body.appendChild(bar);
  }
  const fill = bar.firstElementChild;
  bar.classList.add('on');
  requestAnimationFrame(function () { if (fill) fill.style.transform = 'scaleX(' + (pct / 100) + ')'; });
  if (pct >= 100) {
    bar.classList.add('pulse');
    setTimeout(function () { bar.classList.remove('on', 'pulse'); }, 1500);
  } else {
    bar.classList.remove('pulse');
  }
}
/* 8 Oct 2026 (D2-M1): the tab title names the step, and a view change moves
   keyboard / screen-reader focus to the new view's heading instead of
   dropping it on <body> (the clicked control is now inside a hidden view).
   The home keeps the page's own SEO title. */
const SHG_HOME_TITLE = document.title;
const SHG_VIEW_TITLE = { results: 'ttlResults', seats: 'ttlSeats', checkout: 'ttlCheckout', status: 'ttlStatus', my: 'ttlMy', trip: 'ttlTrip', nav: 'ttlNav', terms: 'ttlTerms' };
let shgViewName = 'home', shgViewFirst = true;
function shgViewTitle() {
  const k = SHG_VIEW_TITLE[shgViewName];
  try { document.title = k && typeof t === 'function' ? (t(k) + ' | S Hari Global') : SHG_HOME_TITLE; } catch (e) {}
}
function shgFocusView(name) {
  if (shgViewFirst) { shgViewFirst = false; return; }        // the first paint keeps the browser's own focus
  const view = document.getElementById('view-' + name);
  if (!view) return;
  const ae = document.activeElement;
  if (ae && ae !== document.body && view.contains(ae)) return;   // already inside the new view
  if (ae && ae !== document.body && !ae.closest('.view')) return; // header / sheet / nav keeps focus
  const h = view.querySelector('h1, h2, .flow-head h2');
  if (!h) return;
  if (!h.hasAttribute('tabindex')) h.setAttribute('tabindex', '-1');
  try { h.focus({ preventScroll: true }); } catch (e) {}
}
function showView(name) {
  if (name !== 'track' && typeof cleanupTracker === 'function') cleanupTracker();
  if (name !== 'trip' && typeof cleanupTrip === 'function') cleanupTrip();
  $$('.view').forEach(v => v.classList.toggle('active', v.id === 'view-' + name));
  document.documentElement.classList.remove('go-wait');   // p2e: the loading shape of a direct link (app.template.html)
  shgViewName = name;
  shgViewTitle();
  shgFocusView(name);
  /* JS-set flow marker. The CSS that hides the bottom tab-bar + FABs
     during seat/checkout also has :has() selectors, but :has() needs
     Chrome 105+/Safari 15.4+ — a big slice of budget Androids here run
     older WebViews where those rules silently do nothing and the tab-bar
     would sit over the sticky Continue bar. A plain body class works on
     every browser that can run this app at all. */
  /* RESULTS IS PART OF THE FLOW TOO (30 Aug, 4th report of "the next
     button doesn't work"). Measured at 412x915: the moment results
     render, the page is at scrollTop 0 and the card's CTA lands at
     y=865-909 — but the fixed tab-bar starts at y=832, so
     elementFromPoint over the button returned .bn-item and the tap
     activated "बुक" instead. Every OTHER scroll offset was fine, which
     is why it kept surviving our tests: the one broken position is the
     one the user always lands on. Giving results the same treatment as
     seats/checkout hands those bottom pixels back to the content (and
     also drops the FABs that were sitting over the card). */
  document.body.classList.toggle('in-flow', name === 'results' || name === 'seats' || name === 'checkout');
  /* 11 Sep 2026 perf pass: a view switch is new content, not a move within
     a page. The smooth scroll from deep in the home page to the top ran
     ~300ms BEFORE the next view's fade could be seen, which read as a slow
     page transition on phones. Jump, then animate the new view in. */
  window.scrollTo(0, 0);
  observeReveals();
  updateBookProgress(name);
  /* 17 Sep 2026: the "bus on the road" strip (18-journey.js) — shown on
     results/seats, detached everywhere else. Optional file, so guarded. */
  if (window.SHG_JOURNEY && typeof window.SHG_JOURNEY.show === 'function') { try { window.SHG_JOURNEY.show(name); } catch (e) {} }
}
function router() {
  captureReferralFromURL();   // a #/?ref=CODE link can arrive mid-session too
  const h = location.hash || '#/';
  $('#mobileMenu').classList.remove('open');
  $('#hamburger').classList.remove('open');
  $('#hamburger').setAttribute('aria-expanded', 'false');   // D2-M1: a followed menu link closes the menu for AT too
  /* The pending-ticket poll (TicketPoll, below) lives only on its own view. */
  if (typeof TicketPoll !== 'undefined' && TicketPoll._id && h.indexOf('#/ticket/') !== 0) TicketPoll.stop();
  if (typeof MyPoll !== 'undefined' && MyPoll._t && !MyPoll.onMy(h)) MyPoll.stop();   // P2-3a: My Trips only
  /* Both ticket views re-read the database before trusting what this browser
     remembers, so an approval, rejection or cancellation made by staff shows
     up on the passenger's next look instead of never. Fire-and-forget: the
     cached copy paints immediately and is corrected only if it was wrong. */
  if (h.indexOf('#/ticket/') === 0) {
    const tid = h.split('/')[2] || '';
    showView('status'); renderStatus(tid);
    syncBookings([tid]).then((changed) => {
      if (changed && location.hash === '#/ticket/' + tid) renderStatus(tid);
    });
  }
  else if (h.indexOf('#/trip/') === 0) {
    const pid = h.split('/')[2] || '';
    /* The Trip Companion is a ticket action (boarding hero, live-GPS rail,
       checklist), so it is gated on 'confirmed' exactly like the download
       buttons. Hiding the anchors is not enough: the PNR is printed on the
       pending band and embedded in shared ticket text, so this URL is
       guessable and has to be checked here too. Unknown PNRs are allowed
       through optimistically and corrected by the sync below, matching the
       ticket view's behaviour. */
    const tb = DB.bookings.find(x => x.id === pid);
    if (tb && tb.status !== 'confirmed') { location.hash = '#/ticket/' + pid; return; }
    showView('trip'); renderTrip(pid);
    syncBookings([pid]).then((changed) => {
      if (!changed || location.hash !== '#/trip/' + pid) return;
      const nb = DB.bookings.find(x => x.id === pid);
      if (nb && nb.status !== 'confirmed') location.hash = '#/ticket/' + pid;
      else renderTrip(pid);
    });
  }
  else if (h === '#/results')  { if (!Flow.date)  { location.hash = '#/'; return; } showView('results');  renderResults(); }
  else if (h === '#/seats')    { if (!Flow.route) { location.hash = '#/'; return; } showView('seats');    renderSeats(); }
  else if (h === '#/checkout') { if (!Flow.legs.length) { location.hash = '#/'; return; } showView('checkout'); renderCheckout(); }
  else if (h === '#/my' || h.indexOf('#/my?') === 0) {   // '#/my?pnr=…' = an older keyless ticket link (D4-13)
    showView('my'); renderMyBookings();
    syncBookings().then((changed) => { if (changed && location.hash === h) renderMyBookings(); });
    if (typeof MyPoll !== 'undefined') { MyPoll._at = Date.now(); MyPoll.start(); }   // P2-3a: then quietly every 60 s
  }
  else if (h === '#/admin')    { window.open('/admin/', '_blank'); location.hash = '#/'; return; }
  /* 22 Oct 2026 (owner: "AI wala map matra rakhideu, purano map delete"): the
     old in-app navigator is gone - every map link opens SHARI NAV, the AI map
     (/navigate.html: live coaches, route, temples, search, voice). #/track
     is the rider's OWN coach: the keyed tracker, else the PNR box. */
  else if (h === '#/nav' || h === '#/nav3d' || h === '#/analog') { location.replace('/navigate.html'); return; }
  else if (h === '#/track' || h.indexOf('#/track/') === 0) { openTrackMyBus(); return; }
  else if (h === '#/terms')    { showView('terms'); renderTerms(); }
  else if (h === '#/shg-ctrl') { window.open('/admin/', '_blank'); location.hash = '#/'; return; }
  else                         { showView('home'); try { renderNextTrip(); } catch (e) {} }
  updateBottomNav(h);
}
window.addEventListener('hashchange', () => { if (window.SHGMotion && window.SHGMotion.route) window.SHGMotion.route(router); else router(); });   // wc1 MO-3: view glide (motion_vt_on), else as before

/* Scroll to a home-page section (8 Oct 2026, D3-01): one function for the
   menu / footer [data-scroll] links, the bottom bar and the offer ribbon.
   A target inside the collapsed "About" brochure (#homeMore / #homeExtra)
   opens it first - otherwise the scroll lands on a hidden element and the
   tap appears to do nothing (the old bottom-bar Help tab). From any other
   view it goes home first. */
function scrollHomeTarget(target) {
  /* 30 Oct 2026: a "Book" link that names a booking card lands on the card that is
     actually showing (SmartBook, the staff desk, or the classic fallback) - a
     hidden one would be taken for a folded section and open "+ थप" instead. */
  if (target === 'search-anchor' || target === 'quick-ticket' || target === 'smartBook') {
    if (document.getElementById('sbDesk')) target = 'sbDesk';
    /* ot1c: the one-tap card stands in SmartBook's place until "🪑 सिट आफैँ छान्नुहोस्" */
    else if (document.documentElement.classList.contains('ot-cust-on') && !document.documentElement.classList.contains('ot-full')) target = 'quick-ticket';
    else if (document.documentElement.classList.contains('sb-on')) target = 'smartBook';
    else if (target === 'smartBook') target = 'search-anchor';
  }
  const go = () => {
    if (target === 'top') { window.scrollTo({ top: 0, behavior: 'smooth' }); return; }
    const el = document.getElementById(target);
    if (!el) return;
    var more = document.getElementById('homeMore');
    var extra = document.getElementById('homeExtra');
    /* The brochure's sections are content-visibility:auto with a 720px
       placeholder height, so the ones above the target change size as they
       render and a jump lands short - re-aim until the section's top sits
       under the header (the scroll is instant there: it is a long way). */
    var settle = function (n) {
      setTimeout(function () {
        var tp = el.getBoundingClientRect().top;
        if ((tp < 0 || tp > 200) && n < 8) { el.scrollIntoView({ block: 'start' }); settle(n + 1); }
      }, 300);
    };
    /* 29 Oct 2026: the ticket-first home folds its long sections too (#homeHub
       note in app.template.html) - a link into one of them opens the fold. */
    var vh = document.getElementById('view-home');
    var folded = vh && !vh.classList.contains('home-full') && vh.contains(el) && el.offsetParent === null;
    if ((folded || (more && more.hidden && more.contains(el)) || (extra && extra.hidden && extra.contains(el))) && typeof window.openHomeMore === 'function') {
      window.openHomeMore();
      setTimeout(function () { el.scrollIntoView({ block: 'start' }); settle(0); }, 80);
      return;
    }
    el.scrollIntoView({ behavior: 'smooth', block: 'start' });
  };
  if (!$('#view-home').classList.contains('active')) { location.hash = '#/'; setTimeout(go, 60); }
  else go();
}
window.scrollHomeTarget = scrollHomeTarget;
/* Smooth-scroll links that point at home-page sections */
document.addEventListener('click', (e) => {
  const a = e.target.closest('[data-scroll],[data-scroll-home]');
  if (!a) return;
  e.preventDefault();
  scrollHomeTarget(a.getAttribute('data-scroll') || a.getAttribute('data-scroll-home'));
});

/* TRACK MY BUS (8 Oct 2026, owner prompt): the passenger's OWN bus, never
   the anonymous map. The nearest today-or-later confirmed booking this
   device holds that carries its keyed tracker link (trackUrl, k= token)
   opens that tracker; otherwise My Tickets with the PNR box focused and a
   one-line hint. The keyed link is the private-access proof (COMMON rule 7). */
function openTrackMyBus() {
  const today = (typeof todayISO === 'function') ? todayISO() : new Date().toISOString().slice(0, 10);
  /* 23 Oct 2026: a trip runs 30-36 h, so on day 2 the ticket dated yesterday IS the bus to track -
     keep bookings from the last two days (the tracker itself says "journey over" when it is). */
  const since = (function () { const d = new Date(today + 'T12:00:00'); d.setDate(d.getDate() - 2); return d.toISOString().slice(0, 10); })();
  const list = (typeof DB !== 'undefined' && DB && Array.isArray(DB.bookings)) ? DB.bookings : [];
  const next = list
    .filter(b => b && b.status === 'confirmed' && b.trackUrl && /[?&]k=/.test(String(b.trackUrl)) && String(b.date || '') >= since)
    .sort((a, b) => String(a.date).localeCompare(String(b.date)))
    .sort((a, b) => (String(a.date) >= today ? 0 : 1) - (String(b.date) >= today ? 0 : 1) || String(a.date).localeCompare(String(b.date)))[0];
  if (next) {
    try { toast(tf('trkOpening', { pnr: next.id })); } catch (e) {}
    location.href = String(next.trackUrl);
    return true;
  }
  const show = () => {
    const box = document.getElementById('view-my');
    const pnr = document.getElementById('trackId');
    if (!box || !pnr) return false;
    let hint = document.getElementById('trkHint');
    if (!hint) {
      hint = document.createElement('p');
      hint.id = 'trkHint'; hint.className = 'trk-hint'; hint.setAttribute('role', 'status');
      const host = pnr.closest('form, .card, .c-card, div') || pnr.parentNode;
      host.parentNode.insertBefore(hint, host);
    }
    hint.textContent = '🛰️ ' + t('trkHint');
    try { pnr.focus({ preventScroll: true }); pnr.scrollIntoView({ block: 'center', behavior: 'smooth' }); } catch (e) { try { pnr.focus(); } catch (e2) {} }
    return true;
  };
  if (location.hash !== '#/my') location.hash = '#/my';
  /* My Bookings is drawn by renderMyBookings() (08-signin.js) - wait for it */
  let tries = 0;
  const iv = setInterval(() => { if (show() || ++tries > 20) clearInterval(iv); }, 120);
  return false;
}
window.openTrackMyBus = openTrackMyBus;
/* D1-13 (8 Oct 2026): while the booking card is on screen the floating
   WhatsApp / assistant buttons step aside (body.fab-quiet, depth.css) - in
   the right-hand column they would cover the date strip, the town picker
   and Search. Leaving home hides the card, which clears the flag. */
/* p2 (15 Dec 2026): body.ov-* while a panel is open, for the floating buttons (depth.css). It replaced
   body:has(#panel.open), which cost a style check of the whole page on every change. The observer runs
   before the next paint, so nothing flashes. */
(function panelFlags() {
  if (!window.MutationObserver || !document.body) return;
  const flag = (c, on) => { if (document.body.classList.contains(c) !== on) document.body.classList.toggle(c, on); };
  [['mobileMenu', 'ov-menu', 'open'], ['sosFab', 'ov-sos', 'show'], ['shgModal', 'ov-modal', 'open'], ['aiPanel', 'ov-ai', 'open'], ['ctSheet', 'ov-ct', '']].forEach(([id, cls, on]) => {
    const el = document.getElementById(id);
    if (!el) return;
    const sync = () => flag(cls, on ? el.classList.contains(on) : !el.hidden);
    sync();
    new MutationObserver(sync).observe(el, { attributes: true, attributeFilter: ['class', 'hidden'] });
  });
  /* the install sheet is added to and removed from <body> itself (17-pwa.js) */
  new MutationObserver(() => flag('ov-pwa', !!document.getElementById('pwaSheet'))).observe(document.body, { childList: true });
})();
(function fabQuietOverBookingCard() {
  /* the booking card, and the two office lists full of call / WhatsApp keys */
  /* mg3-p4: + the customer one-tap card (#otCard, 43-onetap.js) and the Sajilo home (#sjCust, 41-sajilo.js) -
     the ⚡AI pill and 📞 would sit over their 📍 pickup and 👥 + keys */
  const cards = [document.getElementById('searchForm'), document.querySelector('#topHero .th-brand'), document.getElementById('contact'), document.getElementById('smartBook'),
    document.getElementById('otCard'), document.getElementById('sjCust')].filter(Boolean);
  if (!cards.length || !('IntersectionObserver' in window)) return;
  const seen = new Set();
  const io = new IntersectionObserver((es) => {
    es.forEach(en => { if (en.isIntersecting) seen.add(en.target); else seen.delete(en.target); });
    const home = document.getElementById('view-home');
    document.body.classList.toggle('fab-quiet', seen.size > 0 && !!home && home.classList.contains('active'));
  }, { rootMargin: '0px 0px -96px 0px' });
  cards.forEach(c => io.observe(c));
})();
document.addEventListener('click', (e) => {
  const a = e.target.closest('[data-track-bus]');
  if (!a) return;
  e.preventDefault();
  openTrackMyBus();
});

/* Bottom nav (mobile) — active state + actions */
/* Which bottom-nav tab is the passenger actually in?

   This used to light "Home" for every screen except My Trips and the
   navigator — so through the entire booking flow (results → seats →
   checkout) the bar claimed you were on the home page, and the "Book"
   and "Help" tabs could never light at all. The bar is the only
   orientation a phone user has once the header scrolls away, so it has
   to tell the truth about where they are. */
function updateBottomNav(h) {
  h = h || '#/';
  const is = (...hashes) => hashes.some(x => h === x);
  const starts = (p) => h.indexOf(p) === 0;

  const map = {
    home:  is('#/', '', '#', '#/home'),
    // The whole booking funnel is "Book".
    book:  is('#/results', '#/seats', '#/checkout'),
    // 8 Oct 2026: the bar is Home · Book · Track · My Tickets · Help. The live
    // trip and the map are "Track"; a ticket and the list are "My Tickets".
    track: is('#/nav') || starts('#/trip/'),
    trips: is('#/my') || starts('#/my?') || starts('#/ticket/'),
    help:  is('#/terms'),
  };
  shgLightTab(Object.keys(map).filter(k => map[k])[0] || '');
}
/* One lit tab, announced as the current page (D2-M1). */
function shgLightTab(key) {
  $$('.bn-item').forEach(b => {
    const on = b.getAttribute('data-bn') === key;
    b.classList.toggle('on', on);
    if (on) b.setAttribute('aria-current', 'page'); else b.removeAttribute('aria-current');
  });
}
document.addEventListener('click', (e) => {
  const b = e.target.closest('.bn-item'); if (!b) return;
  e.preventDefault();
  const k = b.getAttribute('data-bn');
  if (k === 'trips') { location.hash = '#/my'; return; }
  if (k === 'nav') { location.href = '/navigate.html'; return; }
  if (k === 'track') {
    /* the keyed tracker, else My Tickets with the PNR box (lit from the URL) */
    openTrackMyBus();
    return;
  }
  /* Book / Help / Home scroll within home (updateBottomNav only runs on a
     hash change, so the tapped tab is lit here, D3-01). */
  /* 23 Oct 2026: with SmartBook on, #search-anchor is hidden - the Book tab lands on the card itself */
  scrollHomeTarget(k === 'book' ? (document.getElementById('smartBook') ? 'smartBook' : 'search-anchor') : (k === 'help' ? 'contact' : 'top'));
  setTimeout(() => shgLightTab(k), 90);
});

/* Map controls ⚙️ toggle — collapses the right button stack so the
   default map view is clean: just bus position, locate, and ETA. */
(function() {
  var moreBtn = document.getElementById('snMore');
  var morePanel = document.getElementById('snRstackMore');
  if (moreBtn && morePanel) {
    moreBtn.addEventListener('click', function() {
      var show = morePanel.hidden;
      morePanel.hidden = !show;
      moreBtn.classList.toggle('open', show);
    });
  }
})();

/* Android back-button — step back through checkout sub-steps AND close
   any open modal before leaving the view entirely (hash-based routing
   handles the rest). Modal-close is programmatic: closeModal walks its
   own history entry, flagging window._shgModalClosingBack so this
   handler skips its own re-close and doesn't recurse. */
(function() {
  var pushed = false;
  window._shgCoStepPush = function() {
    if (!pushed) { history.pushState({ shgCo: 2 }, '', '#/checkout'); pushed = true; }
  };
  window.addEventListener('popstate', function(e) {
    /* Programmatic modal close is walking its own pushed entry — skip. */
    if (window._shgModalClosingBack) { window._shgModalClosingBack = false; return; }
    /* Modal open at the moment of a real user back-tap? Dismiss the
       sheet instead of navigating away. closeModal(true) removes .open
       without re-walking history (the browser has already popped). */
    var m = document.getElementById('shgModal');
    if (m && m.classList.contains('open') && typeof closeModal === 'function') {
      closeModal(true);
      return;
    }
    if (e.state && e.state.shgCo === 2) { pushed = false; return; }
    if (location.hash === '#/checkout' && typeof Flow !== 'undefined' && Flow.coStep === 2) {
      if (typeof coGoStep === 'function') coGoStep(1);
      pushed = false;
    }
  });
})();

/* "Where am I?" — Help section lightweight location lookup (see getLightLocation()
   in the GEO HELPERS block). Single-shot, low-power — does not start any
   continuous GPS watch, unlike the live navigator. */
document.addEventListener('click', (e) => {
  const btn = e.target.closest('#whereAmIBtn'); if (!btn) return;
  const out = document.getElementById('whereAmIText');
  describeWhereAmI((u) => { if (out) out.textContent = u.text; });
});

/* ================================================================
   [JS] 6. HOME PAGE BEHAVIOUR
================================================================ */
/* Scroll-reveal */
const io = new IntersectionObserver((es) => {
  es.forEach(en => { if (en.isIntersecting) { en.target.classList.add('in'); io.unobserve(en.target); } });
}, { threshold: 0.12 });
function observeReveals() { $$('.reveal:not(.in)').forEach(el => io.observe(el)); }

/* Number counters in the route-story facts */
const cio = new IntersectionObserver((es) => {
  es.forEach(en => {
    if (!en.isIntersecting) return;
    cio.unobserve(en.target);
    const el = en.target, end = parseInt(el.getAttribute('data-count'), 10) || 0;
    if (window.SHGMotion && window.SHGMotion.still()) { el.textContent = end.toLocaleString('en-IN'); return; }   // wc1 MO-6: reduced / low-end = final figure
    const t0 = performance.now(), dur = 1400;
    (function tick(t) {
      const p = Math.min(1, (t - t0) / dur);
      el.textContent = Math.round(end * (1 - Math.pow(1 - p, 3))).toLocaleString('en-IN');
      if (p < 1) requestAnimationFrame(tick);
    })(t0);
  });
}, { threshold: 0.5 });

/* Hero parallax — a continuous rAF loop tuned for high-refresh (120/144/165Hz)
   displays. Instead of snapping the transform once per mouse event, it eases
   every element toward its target every single frame, so a 165Hz panel draws
   165 smooth in-between steps a second. The easing is frame-rate INDEPENDENT
   (time-delta exponential smoothing), so the motion feels identical at 60Hz
   and 165Hz — only smoother on the faster screen. Everything is written as a
   translate3d so it stays on the GPU/compositor and never touches layout.
   The loop pauses itself when the hero scrolls away or the tab is hidden, and
   drifts gently on its own when the pointer is idle. */
const reduceMotion = window.matchMedia('(prefers-reduced-motion: reduce)').matches;
if (!reduceMotion) {
  const hero = $('.hero');
  /* 10 Oct 2026 (HD pack): the blurred orbs that carried data-parallax are gone from
     the hero, so the frame loop only starts when something is left to move. */
  if (hero && hero.querySelector('[data-parallax]')) {
    const parallaxEls = $$('[data-parallax]', hero).map(el => {
      // The JS loop now owns the motion, so drop the CSS transition that would
      // otherwise fight it and add ~0.6s of lag on every frame.
      el.style.transition = 'none';
      el.style.willChange = 'transform';
      return { el, f: parseFloat(el.getAttribute('data-parallax')) || 0 };
    });

    const tgt = { x: 0, y: 0 };   // where the pointer wants things (-0.5..0.5)
    const cur = { x: 0, y: 0 };   // where they currently are (eased)
    let lastPointer = -1e9;       // timestamp of the last real pointer move
    let last = performance.now();
    let rafId = null;

    const clamp = (v) => v < -0.5 ? -0.5 : (v > 0.5 ? 0.5 : v);

    hero.addEventListener('pointermove', (e) => {
      const r = hero.getBoundingClientRect();
      if (r.width === 0 || r.height === 0) return;
      tgt.x = clamp((e.clientX - r.left) / r.width - 0.5);
      tgt.y = clamp((e.clientY - r.top) / r.height - 0.5);
      lastPointer = performance.now();
    }, { passive: true });

    function frame(now) {
      const dt = Math.min(64, now - last) / 1000;   // seconds, capped after a stall
      last = now;

      // No pointer for a beat -> breathe on a slow Lissajous path so the hero
      // stays subtly alive (and shows off the smoothness) without a mouse.
      if (now - lastPointer > 2200) {
        tgt.x = Math.sin(now * 0.00022) * 0.16;
        tgt.y = Math.cos(now * 0.00017) * 0.12;
      }

      // Exponential smoothing with a fixed time constant (tau ~ 0.14s).
      const a = 1 - Math.exp(-dt / 0.14);
      cur.x += (tgt.x - cur.x) * a;
      cur.y += (tgt.y - cur.y) * a;

      for (let i = 0; i < parallaxEls.length; i++) {
        const p = parallaxEls[i];
        p.el.style.transform = 'translate3d(' + (cur.x * p.f).toFixed(2) + 'px,' + (cur.y * p.f).toFixed(2) + 'px,0)';
      }
      rafId = requestAnimationFrame(frame);
    }

    const start = () => { if (rafId === null && document.visibilityState !== 'hidden') { last = performance.now(); rafId = requestAnimationFrame(frame); } };
    const stop  = () => { if (rafId !== null) { cancelAnimationFrame(rafId); rafId = null; } };

    // Only animate while the hero is actually on screen and the tab is visible.
    let heroVisible = true;
    if ('IntersectionObserver' in window) {
      new IntersectionObserver((entries) => {
        heroVisible = entries[0].isIntersecting;
        heroVisible ? start() : stop();
        parallaxEls.forEach(p => { p.el.style.willChange = heroVisible ? 'transform' : 'auto'; });
      }, { threshold: 0 }).observe(hero);
    }
    document.addEventListener('visibilitychange', () => {
      if (document.visibilityState === 'hidden') stop();
      else if (heroVisible) start();
    });

    start();
  }
}

/* Navbar shadow — throttled via requestAnimationFrame. */
let scrollTick = false;
window.addEventListener('scroll', () => {
  if (scrollTick) return;
  scrollTick = true;
  requestAnimationFrame(() => {
    scrollTick = false;
    $('#nav').classList.toggle('scrolled', window.scrollY > 8);
  });
}, { passive: true });
$('#hamburger').addEventListener('click', () => {
  const open = $('#mobileMenu').classList.toggle('open');
  $('#hamburger').classList.toggle('open', open);
  $('#hamburger').setAttribute('aria-expanded', open ? 'true' : 'false');
});

/* Ripple on primary buttons (CSS does the animation) */
document.addEventListener('pointerdown', (e) => {
  const b = e.target.closest('.btn'); if (!b || b.disabled) return;
  if (document.documentElement.classList.contains('shm-still')) return;   // wc1 MO-10: lite / reduced (motion_lite_on)
  const r = b.getBoundingClientRect();
  const rip = document.createElement('span');
  rip.className = 'ripple';
  const d = Math.max(r.width, r.height) * 2;
  rip.style.width = rip.style.height = d + 'px';
  rip.style.left = (e.clientX - r.left - d / 2) + 'px';
  rip.style.top = (e.clientY - r.top - d / 2) + 'px';
  b.appendChild(rip);
  setTimeout(() => rip.remove(), 650);
});

/* Running offer ribbon (6 Oct 2026). The offer itself is decided on the
   server (Fare::quote / couponDiscount) — this only SAYS it, from
   SHG_BOOT.offers, and disappears when no offer is running. */
function renderOfferRibbon() {
  const bar = $('#offerRibbon'); if (!bar) return;
  const list = (window.SHG_BOOT && Array.isArray(window.SHG_BOOT.offers)) ? window.SHG_BOOT.offers : [];
  const o = list[0];
  if (!o || !(Number(o.value) > 0)) { bar.classList.add('hide'); return; }
  const L = (typeof LANG === 'string' && (LANG === 'ne' || LANG === 'hi')) ? LANG : 'en';
  const fest = /dashain|tihar|dasain|दशैं|तिहार/i.test(String(o.title || '') + ' ' + String(o.code || ''));
  const amt = o.type === 'percent' ? (String(+o.value) + '%') : ('₹' + Number(o.value).toLocaleString('en-IN'));
  const h = Number(o.ahead) || 0;
  let until = '';
  if (o.until) {
    const d = new Date(String(o.until) + 'T00:00:00');
    if (!isNaN(d)) until = d.getDate() + ' ' + ['Jan','Feb','Mar','Apr','May','Jun','Jul','Aug','Sep','Oct','Nov','Dec'][d.getMonth()];
  }
  const name = fest ? { ne: 'दशैं–तिहार अफर', hi: 'दशहरा–दिवाली ऑफ़र', en: 'Dashain–Tihar offer' }[L] : String(o.title || '');
  const how = h > 0
    ? { ne: 'यात्रा भन्दा ' + h + ' घण्टा अगाडि बुक गर्दा ' + amt + ' छुट',
        hi: 'यात्रा से ' + h + ' घंटे पहले बुक करें, ' + amt + ' छूट',
        en: 'book ' + h + '+ hours before departure and save ' + amt }[L]
    : { ne: amt + ' छुट', hi: amt + ' छूट', en: amt + ' off' }[L];
  const till = until ? { ne: ' · ' + until + ' सम्म', hi: ' · ' + until + ' तक', en: ' · till ' + until }[L] : '';
  $('#offerRibbonText').textContent = name + ' — ' + how + till;
  $('#offerRibbonCta').textContent = { ne: 'अहिले बुक गर्नुहोस् →', hi: 'अभी बुक करें →', en: 'Book now →' }[L];
  bar.classList.remove('hide');
}
/* D3-M1 (8 Oct 2026): "Book now" works on the FIRST tap. A fresh visit has
   the hash '' or '#/', so the old check (hash === 'home') let the link
   navigate to #/home, which re-showed home and scrolled nowhere. */
document.addEventListener('click', (e) => {
  if (!e.target.closest('#offerRibbon')) return;
  e.preventDefault();
  scrollHomeTarget('search-anchor');
});

/* Seasonal notice banner (text managed from Admin → Settings).
   16 Nov 2026 (P5-6): the office's "Notice banner text" (Settings → Website,
   notice_text, public) is the source - it used to reach nothing. It shows for
   24 h after it was saved (SHG_BOOT.notice_since = when that row last changed,
   0 = unknown: no expiry), and ✕ is remembered on this phone for THAT text only
   (a short hash), so a new notice shows again. The old local kv notice
   (S().noticeOn / noticeText) stays as the fallback. A plain info icon, no emoji. */
const NOTICE_KEY = 'shg:noticeDismissed';
let noticeTimer = 0;
function noticeHash(s) {
  let h = 5381;
  for (let i = 0; i < s.length; i++) h = ((h << 5) + h + s.charCodeAt(i)) | 0;
  return (h >>> 0).toString(36);
}
function noticeNow() {
  const B = window.SHG_BOOT || {};
  const txt = String((B.settings && B.settings.notice_text) || '').trim();
  if (txt) {
    const since = Number(B.notice_since) || 0;
    const ends = since > 0 ? (since + 86400) * 1000 : 0;
    if (ends && Date.now() >= ends) return null;   // older than 24 h
    return { text: txt, ends: ends };
  }
  const st = S();
  const old = String(st.noticeText || '').trim();
  return st.noticeOn && old ? { text: old, ends: 0 } : null;
}
/* 16 Nov 2026 (X2, P5-3): a special date's banner (Admin -> Colours & Themes,
   festival_dates; switch festival_theme_on, default OFF). index.php hands over
   only the row covering today (SHG_BOOT.festival); it rides in this strip when
   no office notice is showing, Nepali first, then English, and leaves at the
   end of its last day (India time). Its ✕ is kept apart from the office
   notice's (FEST_KEY), so closing one never brings the other back. */
const FEST_KEY = 'shg:festDismissed';
function festivalNotice() {
  const B = window.SHG_BOOT || {}, f = B.festival, on = B.settings && B.settings.festival_theme_on;
  if (!f || !(on === true || on === 1 || on === '1')) return null;
  const IST = 19800000, today = new Date(Date.now() + IST).toISOString().slice(0, 10);
  if (!(String(f.from) <= today && today <= String(f.to))) return null;
  const text = [String(f.ne || '').trim(), String(f.en || '').trim()].filter(Boolean).join(' · ');
  const ends = Date.parse(String(f.to) + 'T00:00:00Z') + 86400000 - IST;   // midnight IST after the last day
  return text ? { text: text, ends: isNaN(ends) ? 0 : ends, fest: true } : null;
}
function renderNotice() {
  const bar = $('#noticeBar'); if (!bar) return;
  clearTimeout(noticeTimer);
  let n = noticeNow();
  let h = n ? noticeHash(n.text) : '';
  let hidden = false;
  try { hidden = !!h && localStorage.getItem(NOTICE_KEY) === h; } catch (e) {}
  if (!n || hidden) {
    const f = festivalNotice(), fh = f ? noticeHash(f.text) : '';
    let fHidden = false;
    try { fHidden = !!fh && localStorage.getItem(FEST_KEY) === fh; } catch (e) {}
    if (f && !fHidden) { n = f; h = fh; hidden = false; }
  }
  if (!n || hidden) { bar.classList.add('hide'); return; }
  const txt = $('#noticeText');
  if (txt && !bar.querySelector('.notice-ico')) {
    txt.insertAdjacentHTML('beforebegin', '<svg class="notice-ico" viewBox="0 0 24 24" width="18" height="18" aria-hidden="true" focusable="false">'
      + '<circle cx="12" cy="12" r="9.25" fill="none" stroke="currentColor" stroke-width="1.8"/>'
      + '<path d="M12 10.8v5.6" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round"/>'
      + '<circle cx="12" cy="7.7" r="1.2" fill="currentColor"/></svg>');
  }
  bar.setAttribute('data-nh', h);
  bar.setAttribute('data-nk', n.fest ? 'fest' : 'office');
  bar.classList.toggle('is-fest', !!n.fest);
  bar.classList.remove('hide');
  if (txt) txt.textContent = n.text;
  // Still open when the 24 h run out: leave on time (setTimeout caps near 24.8 days).
  if (n.ends) noticeTimer = setTimeout(renderNotice, Math.min(Math.max(1000, n.ends - Date.now() + 500), 2147000000));
}
document.addEventListener('click', (e) => {
  if (!e.target.closest('#noticeClose')) return;
  const bar = $('#noticeBar'); if (!bar) return;
  try {
    if (bar.getAttribute('data-nk') === 'fest') localStorage.setItem(FEST_KEY, bar.getAttribute('data-nh') || '');
    else localStorage.setItem(NOTICE_KEY, bar.getAttribute('data-nh') || '');
  } catch (e2) {}
  bar.classList.add('hide');
});

/* FAQ accordion */
$('#faqList').addEventListener('click', (e) => {
  const q = e.target.closest('.faq-q'); if (!q) return;
  const item = q.parentElement, wasOpen = item.classList.contains('open');
  $$('#faqList .faq-item.open').forEach(i => i.classList.remove('open'));
  if (!wasOpen) item.classList.add('open');
});

/* Contact form → saved to admin Messages inbox */
$('#contactForm').addEventListener('submit', (e) => {
  e.preventDefault();
  const name = $('#cfName'), phone = $('#cfPhone'), msg = $('#cfMsg');
  let ok = true;
  [[name, name.value.trim().length >= 2], [phone, /^\d{10}$/.test(phone.value.trim())], [msg, msg.value.trim().length >= 5]]
    .forEach(pair => { pair[0].closest('.field').classList.toggle('invalid', !pair[1]); if (!pair[1]) ok = false; });
  if (!ok) return;
  /* 5 Oct 2026: the message used to be saved in this browser only — it now
     opens a Help Desk ticket, and the sender gets its number. */
  const topic = $('#cfTopic').value || '';
  const btn = e.target.querySelector('button[type=submit]');
  if (btn) btn.disabled = true;
  shgApi.post('/helpdesk.php', { action: 'open', name: name.value.trim(), phone: phone.value.trim(), via: 'web',
    category: /bus|booking|ticket/i.test(topic) ? 'booking_help' : '', message: '[' + topic + '] ' + msg.value.trim() })
    .then(d => {
      e.target.reset();
      const ref = d && d.ref ? String(d.ref).replace(/[^A-Z0-9-]/gi, '') : '';
      toast(t('tMsgSent') + (ref ? ' · ' + ref : ''));
    })
    .catch(err => toast('⚠️ ' + ((err && err.message) || 'Could not send — please call the office.')))
    .then(() => { if (btn) btn.disabled = false; });
});

/* Search box — one-way / round-trip */
function populateCitySelects() {
  const froms = [], tos = [];
  DB.routes.filter(r => r.active).forEach(r => {
    if (froms.indexOf(r.from) < 0) froms.push(r.from);
    if (tos.indexOf(r.to) < 0) tos.push(r.to);
  });
  const fill = (sel, list, want) => {
    sel.innerHTML = list.map(c => '<option' + (c === want ? ' selected' : '') + '>' + esc(c) + '</option>').join('');
  };
  var mp = CONFIG.mainPoints || {};
  var defFrom = ((mp.india || [])[0]) || '';
  var defTo   = ((mp.nepal || [])[0]) || '';
  fill($('#fromSel'), froms.length ? froms : (defFrom ? [defFrom] : []), Flow.from || defFrom);
  fill($('#toSel'), tos.length ? tos : (defTo ? [defTo] : []), Flow.to || defTo);
}
$('#swapBtn').addEventListener('click', () => {
  const f = $('#fromSel'), tsel = $('#toSel'), fv = f.value, tv = tsel.value;
  const setVal = (sel, v) => { if ($$('option', sel).some(o => o.value === v)) sel.value = v; };
  setVal(f, tv); setVal(tsel, fv);
  renderFareLive();
});

/* ================================================================
   SIMPLE DIRECTION + TOWN SEARCH (redesign 2026-08-25)

   This coach runs one road: Gujarat ⇄ Rupaidiha. The passenger picks a
   DIRECTION (जाने / फर्किने) and ONE Gujarat town; there is no free-form
   city pair to get wrong. This block owns the visible controls (#dirGo,
   #dirBack, #pointSel) and keeps the hidden #fromSel / #toSel in sync —
   those two selects stay the single source of truth every downstream
   screen (results, fare, checkout) already reads, so nothing else changes.

   The town list is built from the LIVE routes, split by direction, so
   every option always returns at least one bus (results match on an exact
   from/to pair) and new origins added in Admin → Routes appear on their own.
================================================================ */
const SHG_NEP_HUB = 'Rupaidiha';    // fixed Nepal-side endpoint of every trip
let searchDir = 'go';               // 'go' = to Nepal (जाने), 'back' = to Gujarat (फर्किने)

/* The bookable Gujarat towns for a direction.

   These are the five PERMANENT stops of the daily run, in the order the
   coach reaches them (CONFIG.mainPoints.india) — Surat, Baroda,
   Emli Bhupal, S Hari Parking (Nana Chiloda) and Mehsana (Silver Complex).

   It used to list only the routes' ENDPOINT cities, because search matched
   an exact from/to city pair and anything else returned no buses. Search
   now matches a town against the route's real STOPS, so a passenger can
   pick the point they actually board at and still get the same one bus.
   The endpoint cities remain the fallback if the canonical list is ever
   empty, so the picker can never render blank. */
/* Mirror of Boarding::townKey() on the server: strip "[lat,lng]", strip
   "@ 23:00", keep the leading town before the first dash/·/comma, then
   drop punctuation. Lets a canonical name be compared with a decorated
   stop line ("Mehsana @ 23:00 [...]"). */
function townKeyJS(label) {
  let s = String(label || '').replace(/\[[^\]]*\]/g, ' ').replace(/@.*$/, ' ');
  s = s.split(/[—–\-·|,(]/)[0] || s;
  return s.replace(/[^\p{L}\p{N}]+/gu, '').toLowerCase();
}

/* Stop names the SERVER says each direction really calls at, loaded once
   from /api/timetable.php (the same route_stops rows the booking cut-off
   uses). The local catalogue only carries the seeded boarding lines, so
   without this the picker could not see stops added by a migration until
   a search had been run. Fire-and-forget: the picker paints immediately
   from local data and re-paints if the server knows more. */
const SrvStops = { go: null, back: null, _tried: false };
/* One /api/timetable.php request per minute, shared by every caller (the
   stops picker, the home timetable box, the trip map): the same public
   payload was being fetched up to 5× on one page load (5 Sep 2026). */
const _ttMemo = Object.create(null);
function shgTimetableGet(date) {
  const k = String(date || '');
  const hit = _ttMemo[k];
  if (hit && (Date.now() - hit.at) < 60000) return hit.p;
  const p = shgApi.get('/timetable.php' + (k ? '?date=' + encodeURIComponent(k) : ''))
    .catch(function (e) { delete _ttMemo[k]; throw e; });
  _ttMemo[k] = { p: p, at: Date.now() };
  return p;
}
function loadSrvStops() {
  if (SrvStops._tried) return;
  SrvStops._tried = true;
  shgTimetableGet('').then(function (d) {
    const data = (d && d.routes) ? d : (d && d.data) || {};
    const go = Object.create(null), back = Object.create(null);
    /* Also store the raw stop names and times the server sent, keyed by
       direction. gujaratTownsFor() uses the names to populate the picker
       directly — no CONFIG intersection needed, and no naming-convention
       mismatch can shrink the list. (30 Sep 2026) */
    const goNames = [], backNames = [];
    const goTimes = Object.create(null), backTimes = Object.create(null);
    (data.routes || []).forEach(function (r) {
      const outbound = isNepalPoint(r.to) && !isNepalPoint(r.from);
      const inbound  = isNepalPoint(r.from) && !isNepalPoint(r.to);
      if (outbound) (r.boarding || []).forEach(function (b) {
        var k = townKeyJS(b.name);
        if (!go[k]) { go[k] = true; goNames.push(b.name); }
        if (b.time) goTimes[k] = b.time;
      });
      if (inbound) (r.drop || []).forEach(function (b) {
        var k = townKeyJS(b.name);
        if (!back[k]) { back[k] = true; backNames.push(b.name); }
        if (b.time) backTimes[k] = b.time;
      });
    });
    SrvStops.go = go; SrvStops.back = back;
    SrvStops.goNames = goNames; SrvStops.backNames = backNames;
    SrvStops.goTimes = goTimes; SrvStops.backTimes = backTimes;
    if (typeof populatePointSel === 'function') populatePointSel();
  }).catch(function () { /* offline — local catalogue still drives the picker */ });
}

function gujaratTownsFor(dir) {
  /* 1 Oct 2026 (owner R3g): the server's ONE location list first — the
     pickups switched ON in Admin -> Routes, in Admin order (Rajkot included,
     an OFF stop never). 'back' lists the return route's own destination
     first, so a Rupaidiha -> Surat search still finds the bus whose only
     drop row is "Gujarat". */
  const L = (window.SHG_BOOT && window.SHG_BOOT.locations) || null;
  const bootList = L ? (dir === 'back' ? L.back : L.go) : null;
  if (bootList && bootList.length) {
    const names = bootList.map(s => s && s.name).filter(Boolean);
    if (names.length) return names;
  }
  if (dir !== 'back' && SrvStops.goNames && SrvStops.goNames.length) return SrvStops.goNames.slice();
  /* Last resort: the packaged list (offline first paint, no boot payload). */
  const canonical = ((CONFIG.mainPoints || {}).india || []).filter(Boolean);
  if (canonical.length) {
    return canonical;
  }

  // mainPoints misconfigured/empty — fall back to the routes' endpoint cities
  const out = [];
  (DB.routes || []).forEach(r => {
    if (!r || !r.active) return;
    if (dir === 'go') {
      // buses heading INTO Nepal — their Gujarat origin is a boarding town
      if (isNepalPoint(r.to) && !isNepalPoint(r.from) && out.indexOf(r.from) < 0) out.push(r.from);
    } else {
      // buses coming BACK to Gujarat — their Gujarat destination is a drop town
      if (isNepalPoint(r.from) && !isNepalPoint(r.to) && out.indexOf(r.to) < 0) out.push(r.to);
    }
  });
  if (out.length) return out;
  var mp = CONFIG.mainPoints || {};
  return (dir === 'go' ? (mp.india || []) : (mp.india || [])).slice(0, 1);
}

/* Pickup-time lookup: maps a townKey to its departure time (24h string)
   from the route boarding/drop arrays. Shared by the fare board, the
   town picker and any future schedule display. Built once, rebuilt when
   DB.routes changes. This IS the single source of truth for display times. */
var _pickupTimes = {};
function rebuildPickupTimes() {
  _pickupTimes = {};
  (DB.routes || []).forEach(function (r) {
    (r.boarding || []).concat(r.drop || []).forEach(function (raw) {
      var bp = parseBP(raw);
      if (bp.time) _pickupTimes[townKeyJS(bp.name)] = bp.time;
    });
  });
}
function pickupTimeFor(city) {
  var k = townKeyJS(city);
  /* Prefer the server-provided times from route_stops (they match the
     names gujaratTownsFor now returns); fall back to seed data. */
  if (SrvStops.goTimes && SrvStops.goTimes[k]) return SrvStops.goTimes[k];
  if (SrvStops.backTimes && SrvStops.backTimes[k]) return SrvStops.backTimes[k];
  try {
    var L = window.SHG_BOOT && window.SHG_BOOT.locations;
    var hit = L && (L.go || []).concat(L.back || []).filter(function (s) { return s && s.time && townKeyJS(s.name) === k; })[0];
    if (hit) return hit.time;
  } catch (e) { /* fall through */ }
  return _pickupTimes[k] || '';
}
/* Format a 24h time as 12h AM/PM for customer-facing display. */
function fmt12h(t24) {
  if (!t24) return '';
  var parts = t24.split(':'), h = parseInt(parts[0], 10), m = parts[1] || '00';
  var ampm = h >= 12 ? 'PM' : 'AM';
  h = h % 12 || 12;
  return h + ':' + m + ' ' + ampm;
}

/* Fill the single town picker for the current direction, keeping the
   passenger's choice if it is still valid.
   Shows "Surat — 1:00 PM" so the passenger knows when the bus departs. */
function populatePointSel() {
  const sel = $('#pointSel'); if (!sel) return;
  const towns = gujaratTownsFor(searchDir);
  const keep  = towns.indexOf(sel.value) >= 0 ? sel.value : towns[0];
  sel.innerHTML = towns.map(function (c) {
    var tm = pickupTimeFor(c);
    var label = tm ? c + ' — ' + fmt12h(tm) : c;
    return '<option value="' + esc(c) + '"' + (c === keep ? ' selected' : '') + '>' + esc(label) + '</option>';
  }).join('');
  applyDirection();
}

/* Mirror (direction + town) onto the hidden #fromSel / #toSel that the rest
   of the app reads, then refresh the live summary and the label. */
function applyDirection() {
  const townSel = $('#pointSel');
  const town = (townSel && townSel.value) || (((CONFIG.mainPoints || {}).india || [])[0] || '');
  const from = $('#fromSel'), to = $('#toSel');
  const setOpt = (sel, v) => {
    if (!sel) return;
    if (!$$('option', sel).some(o => o.value === v)) sel.insertAdjacentHTML('beforeend', '<option>' + esc(v) + '</option>');
    sel.value = v;
  };
  if (searchDir === 'go') { setOpt(from, town); setOpt(to, SHG_NEP_HUB); }
  else                    { setOpt(from, SHG_NEP_HUB); setOpt(to, town); }
  const lbl = $('#pointLabel');
  if (lbl) lbl.textContent = searchDir === 'go' ? t('sBoard') : t('sDrop');
  renderFareLive();
  if (typeof renderHomeRouteMap === 'function') { try { renderHomeRouteMap(); } catch (e) {} }
}

/* Switch direction and re-fill the town list for it. */
function setSearchDir(dir) {
  searchDir = (dir === 'back') ? 'back' : 'go';
  const g = $('#dirGo'), b = $('#dirBack');
  if (g) g.classList.toggle('on', searchDir === 'go');
  if (b) b.classList.toggle('on', searchDir === 'back');
  populatePointSel();
}

/* One-time wiring, called from the boot sequence after routes are loaded. */
function initSimpleSearch() {
  loadSrvStops();   // ask the server which stops the run really has
  const g = $('#dirGo'), b = $('#dirBack'), p = $('#pointSel');
  if (g && !g._wired) { g._wired = true; g.addEventListener('click', () => setSearchDir('go')); }
  if (b && !b._wired) { b._wired = true; b.addEventListener('click', () => setSearchDir('back')); }
  if (p && !p._wired) { p._wired = true; p.addEventListener('change', applyDirection); }
  setSearchDir(searchDir);   // first paint: fill towns + sync hidden selects
  if (!applyCampaignLink() && !applyLastSearch()) {
    /* 25 Nov 2026 (wx1, owner: "Nepal bata kholda Nepal -> India"): no last search and no
       campaign / deep link - a browser on Nepal time opens on Rupaidiha -> Gujarat.
       Switch: geo_direction_on (public setting, default on). */
    try {
      const st = (window.SHG_BOOT && window.SHG_BOOT.settings) || {}, gv = st.geo_direction_on;
      const tz = String(Intl.DateTimeFormat().resolvedOptions().timeZone || '');
      if (!(gv === false || gv === 0 || gv === '0') && /^Asia\/Katha?mandu$/.test(tz)
          && !/[?&](from|to|dir|town|counter)=/.test(location.search || '')) setSearchDir('back');
    } catch (e) {}
  }
  try { ShgAds.landing(); } catch (e) {}
}

/* ================================================================
   REMEMBERED SEARCH (8 Oct 2026, owner prompt): the last direction, town
   and (while still ahead) date this device searched, in localStorage
   'shg:lastSearch'. Pre-filled only when the URL carries no deep link,
   campaign or ad parameter; never once the visitor touches a control.
================================================================ */
const LAST_SEARCH_KEY = 'shg:lastSearch';
function saveLastSearch() {
  try {
    localStorage.setItem(LAST_SEARCH_KEY, JSON.stringify({
      dir: searchDir === 'back' ? 'back' : 'go',
      town: String(($('#pointSel') || {}).value || '').slice(0, 80),
      date: String(($('#dateInput') || {}).value || '').slice(0, 10),
      at: Date.now()
    }));
  } catch (e) {}
}
function applyLastSearch() {
  let s = null;
  try { s = JSON.parse(localStorage.getItem(LAST_SEARCH_KEY) || 'null'); } catch (e) { s = null; }
  if (!s || typeof s !== 'object') return false;
  try {
    const q = location.search || '';
    if (/[?&](from|to|dir|town|date|src|gclid|gbraid|wbraid|gad_source|fbclid|utm_source|counter)=/.test(q)) return false;
  } catch (e) {}
  if (s.dir === 'back' || s.dir === 'go') setSearchDir(s.dir);
  const sel = $('#pointSel'), di = $('#dateInput');
  const today = (typeof todayISO === 'function') ? todayISO() : '';
  const wantDate = /^\d{4}-\d{2}-\d{2}$/.test(String(s.date || '')) && String(s.date) >= today ? String(s.date) : '';
  const put = () => {
    if (s.town && sel && sel.value !== s.town && $$('option', sel).some(o => o.value === s.town)) { sel.value = s.town; applyDirection(); }
    if (wantDate && di && di.value !== wantDate && (!di.max || wantDate <= di.max)) {
      di.value = wantDate;
      try { di.dispatchEvent(new Event('change', { bubbles: true })); } catch (e) {}
      const strip = document.getElementById('dateStrip30');
      if (strip) shgCentreDateChip(strip);
    }
  };
  /* The town list is refilled when the server's stop list arrives and the
     boot sets a default date after this runs - re-apply for a few seconds,
     the same way applyCampaignLink does, until the visitor touches a control. */
  let touched = false;
  const mark = (e) => { if (e.isTrusted) touched = true; };
  if (sel) sel.addEventListener('change', mark);
  if (di) di.addEventListener('input', mark);
  ['#dirGo', '#dirBack', '#dateStrip30'].forEach(id => { const el = $(id); if (el) el.addEventListener('click', mark); });
  put();
  let tries = 0;
  const tm = setInterval(() => { if (touched || ++tries > 10) { clearInterval(tm); return; } put(); }, 400);
  return true;
}

/* ================================================================
   PAID-AD VISITORS (5 Oct 2026, owner: "Google Ads bata ticket kinna
   aaudainan"). Three things the site never did for an ad click:
   1. remember WHERE the visitor came from (gclid / gad_source / utm_* /
      fbclid / ?src=) for 30 days, so the booking can say "Google Ads";
   2. put the booking card FIRST for that visitor - the offices card and
      the coach animation sit above it for everyone else (owner's 5 Oct
      layout), which on a phone is a whole screen before the date picker;
   3. tell Google Ads when a booking (or a call / WhatsApp tap) happens,
      once the owner pastes the conversion id in Admin -> Settings -> Website
      (google_ads_conversion). Without that id nothing Google loads.
================================================================ */
const ShgAds = {
  KEY: 'shg_ad',
  read() {
    try {
      const a = JSON.parse(localStorage.getItem(this.KEY) || 'null');
      if (a && a.t && (Date.now() - a.t) < 30 * 86400000) return a;
    } catch (e) {}
    return null;
  },
  /* What this URL says about where the visitor came from, or null. */
  fromUrl() {
    let p;
    try { p = new URLSearchParams(location.search); } catch (e) { return null; }
    const g = function (k) { return String(p.get(k) || '').replace(/[^A-Za-z0-9_.:\/-]/g, '').slice(0, 80); };
    const click = g('gclid') || g('gbraid') || g('wbraid');
    if (click || g('gad_source') || g('gad_campaignid')) {
      return { src: 'google-ads', campaign: g('utm_campaign') || g('gad_campaignid'), click: click };
    }
    if (g('fbclid')) return { src: 'facebook', campaign: g('utm_campaign'), click: '' };
    if (g('utm_source')) return { src: g('utm_source').toLowerCase().slice(0, 40), campaign: g('utm_campaign'), click: '' };
    if (g('src')) return { src: 'link:' + g('src').slice(0, 34), campaign: '', click: '' };
    return null;
  },
  landing() {
    const a = this.fromUrl();
    if (a) {
      a.t = Date.now();
      try { localStorage.setItem(this.KEY, JSON.stringify(a)); } catch (e) {}
      if (a.src === 'google-ads' || a.src === 'facebook') {
        /* Booking card first, for this visit only (redesign.css html.shg-from-ad). */
        document.documentElement.classList.add('shg-from-ad');
        try { if (typeof window.shgBeacon === 'function') window.shgBeacon('landing', { source: a.src, reason: a.campaign ? 'campaign' : '' }); } catch (e) {}
      }
    }
    this.loadTag();
  },
  /* What checkout sends with the booking ({} when the visitor came direct). */
  forBooking() {
    const a = this.read();
    return a ? { src: a.src || '', campaign: a.campaign || '', click: a.click || '' } : {};
  },
  _ids() {
    const b = (window.SHG_BOOT && window.SHG_BOOT.gads) || null;
    return b && b.book ? b : null;
  },
  /* Google's tag loads after the page is up, never in the critical path. */
  loadTag() {
    const ids = this._ids();
    if (!ids || window.gtag) return;
    const aw = ids.book.split('/')[0];
    window.dataLayer = window.dataLayer || [];
    window.gtag = function () { window.dataLayer.push(arguments); };
    window.gtag('js', new Date());
    window.gtag('config', aw);
    const go = function () {
      const s = document.createElement('script');
      s.async = true; s.src = 'https://www.googletagmanager.com/gtag/js?id=' + encodeURIComponent(aw);
      document.head.appendChild(s);
    };
    if (document.readyState === 'complete') setTimeout(go, 1500);
    else window.addEventListener('load', function () { setTimeout(go, 1500); });
    if (ids.contact) {
      document.addEventListener('click', function (ev) {
        const el = ev.target && ev.target.closest ? ev.target.closest('a[href^="tel:"], a[href*="wa.me/"], a[href*="api.whatsapp.com"]') : null;
        if (el) { try { window.gtag('event', 'conversion', { send_to: ids.contact }); } catch (e) {} }
      }, true);
    }
  },
  booked(pnr, total) {
    const ids = this._ids();
    if (!ids || typeof window.gtag !== 'function') return;
    try { window.gtag('event', 'conversion', { send_to: ids.book, value: Number(total) || 0, currency: 'INR', transaction_id: String(pnr || '') }); } catch (e) {}
  }
};
window.ShgAds = ShgAds;

/* ================================================================
   CAMPAIGN DEEP LINKS (4 Oct 2026, owner's point 9)
   ?src=fb-surat&dir=back&town=Ahmedabad&date=2026-10-12 opens the booking
   card already pointed at that run, town and day, and reports one
   'landing' beacon with the source - so a poster, a WhatsApp status or a
   desk's QR can be counted. NOT ?ref= (that is the agent referral code).
   Counter mode's own ?from/?to links are left to 14-counter.js. Anything
   that does not match is ignored; the visitor can change all of it.
================================================================ */
function applyCampaignLink() {
  let p;
  try { p = new URLSearchParams(location.search); } catch (e) { return false; }
  if (p.get('from') || p.get('to')) return true;   // counter / deep link: 14-counter.js owns it
  const src = (p.get('src') || '').replace(/[^A-Za-z0-9_.-]/g, '').slice(0, 40);
  const dirRaw = (p.get('dir') || '').toLowerCase();
  const town = (p.get('town') || '').trim().toLowerCase();
  const date = p.get('date') || '';
  if (!src && !dirRaw && !town && !date) return false;

  const dir = /^(back|return|toindia|nepal|np)$/.test(dirRaw) ? 'back'
            : (/^(go|going|tonepal|india|in)$/.test(dirRaw) ? 'go' : '');
  if (dir && typeof setSearchDir === 'function') setSearchDir(dir);

  const pickTown = function () {
    const sel = $('#pointSel');
    if (!town || !sel) return true;
    const opt = $$('option', sel).find(function (o) { return o.value.toLowerCase().indexOf(town) === 0; })
             || $$('option', sel).find(function (o) { return o.value.toLowerCase().indexOf(town) >= 0; });
    if (!opt) return false;
    if (sel.value !== opt.value) { sel.value = opt.value; applyDirection(); }
    return true;
  };
  const di = $('#dateInput');
  const today = new Date(); today.setHours(0, 0, 0, 0);
  const d = /^\d{4}-\d{2}-\d{2}$/.test(date) ? new Date(date + 'T00:00:00') : null;
  const wantDate = (di && d && !isNaN(d) && d >= today) ? date : '';
  const putDate = function () {
    if (!wantDate || di.value === wantDate) return;
    di.value = wantDate;
    try { di.dispatchEvent(new Event('change', { bubbles: true })); } catch (e) {}
  };
  /* The town list is refilled when the server's stop list arrives and the
     boot sets a default date after this runs, so both are re-applied for a
     few seconds - and never again once the visitor touches either control. */
  let touched = false;
  const mark = function () { touched = true; };
  const sel0 = $('#pointSel');
  if (sel0) sel0.addEventListener('change', function (e) { if (e.isTrusted) mark(); });
  if (di) di.addEventListener('input', function (e) { if (e.isTrusted) mark(); });
  pickTown(); putDate();
  let tries = 0;
  const tm = setInterval(function () {
    if (touched || ++tries > 12) { clearInterval(tm); return; }
    pickTown(); putDate();
  }, 500);

  try {
    if (typeof window.shgBeacon === 'function') {
      window.shgBeacon('landing', { source: src || 'link', direction: dir || 'auto', from: town ? town.slice(0, 30) : '' });
    }
  } catch (e) {}
  return true;
}

/* ================================================================
   MAIN-POINT FARES — "kati parcha?" answered on the home page.

   Every price the passenger sees here comes from sharingDir(), the same
   pair of numbers checkout charges on, so the board can never quote one
   fare and the ticket print another. Both renderers are pure string work
   over a four-item list — no network, no layout thrash — so they are
   safe to call on every dropdown change.
================================================================ */
/* ================================================================
   [JS] CONTACT NUMBERS STRIP
   Up to 8 booking lines across the top of the home page, each one shown or
   hidden from Admin -> Settings. The list lives in the shared settings blob,
   so every device sees the same numbers the moment the owner saves - no
   deploy, and nothing hardcoded about which ones are hidden today.
================================================================ */
const NUM_SLOTS = 8;

/* The strip's default is the two numbers already printed in the markup, so a
   site that has never opened Settings looks exactly as it did. Slots 3-8
   start empty and hidden, ready for the owner to fill in. */
function defaultContactNumbers() {
  /* 9 Oct 2026 (site facts): the default strip is built from the SAME facts
     the tickets print — every listed office with its number (desk phone,
     else the company line), the CEO, the 24x7 helpline and the Nepal
     office people from Admin -> Company details. The operator can still
     re-label, hide or replace any line in Admin -> Settings (that saved list
     wins); this is only what a site that never saved one shows. */
  const list = [];
  const F = window.FACTS;
  if (F && Array.isArray(F.offices)) {
    F.offices.forEach(o => {
      if (o && o.status === 'open' && o.phone) list.push({ label: (o.name || o.city || '') + ' Office', num: o.phone, wa: false, show: true });
    });
    if (F.ceo && F.ceo.phone) list.push({ label: 'CEO · Director', num: F.ceo.phone, wa: true, show: true });
    if (F.support && F.support.phone) list.push({ label: '24×7 Support', num: F.support.phone, wa: true, show: true });
    const seen = list.map(n => digits(n.num));
    ((window.SHG_BOOT && SHG_BOOT.npTeam) || []).forEach(p => {
      if (!p || p.key === 'ceo' || !p.phone || seen.indexOf(digits(p.phone)) >= 0) return;
      seen.push(digits(p.phone));
      list.push({ label: (p.name || p.role || '') + (p.country === 'NP' ? ' · Nepal' : ''), num: p.phone, wa: false, show: true });
    });
  } else {
    /* No boot facts (offline first paint): the numbers the company line and
       the Nepal office record carry — never the old website-only spellings.
       (Pinned by tests/home-premium-test.php; counted in the site-facts ratchet.) */
    list.push(
      { label: 'Mehsana Office',   num: '+91 91048 01507', wa: false, show: true },
      { label: 'Ahmedabad Office', num: '+91 91570 01507', wa: false, show: true },
      { label: 'Surat Office',     num: '+91 73059 01507', wa: false, show: true },
      { label: 'Rajkot Office',    num: '+91 94268 27507', wa: false, show: true },
      { label: 'CEO · Director',   num: '+91 97264 01507', wa: true,  show: true },
      { label: '24×7 Support',     num: '+91 91734 01507', wa: true,  show: true },
      /* sj0 (2 Dec 2026, owner-confirmed numbers): labelled by place, not by a person. */
      { label: 'Nepalgunj Counter', num: '+977 971-7980844', wa: false, show: true },
      { label: 'Nepal Office',      num: '+977 982-5788450', wa: false, show: true }
    );
  }
  while (list.length > NUM_SLOTS) list.pop();
  while (list.length < NUM_SLOTS) list.push({ label: '', num: '', wa: false, show: false });
  return list;
}

function contactNumbers() {
  const saved = S().contactNumbers;
  if (!Array.isArray(saved) || !saved.length) return defaultContactNumbers();
  const out = saved.slice(0, NUM_SLOTS).map(n => ({
    label: String((n && n.label) || ''),
    num:   String((n && n.num) || ''),
    wa:    !!(n && n.wa),
    show:  !!(n && n.show)
  }));
  while (out.length < NUM_SLOTS) out.push({ label: '', num: '', wa: false, show: false });
  return out;
}

/* The collapsible company/route brochure on the home page (minimal home).
   openHomeMore() is also called by the scroll handler when a menu or footer
   link points at a section inside it.
   30 Oct 2026 (owner: "home page ma ticket booking system matra - '+' thichepachhi
   matra baaki button, video, agent ko licence"): "+ थप · More" is the one door to
   everything except the booking card, the verified agents and the guiding video
   (<style id="homeFold"> in app.template.html). The open state is kept for this
   TAB only (sessionStorage 'shg:homeMore'): a reload keeps what the visitor chose,
   but every new visit starts on the booking-only page the owner asked for - a
   localStorage flag would bring the long page back to everyone who opened it once. */
var HOME_MORE_KEY = 'shg:homeMore';
window.openHomeMore = function () {
  var more = document.getElementById('homeMore');
  var extra = document.getElementById('homeExtra');
  var btn = document.getElementById('homeMoreToggle');
  if (!more) return;
  var vh = document.getElementById('view-home');
  if (vh) vh.classList.add('home-full');
  more.hidden = false;
  if (extra) extra.hidden = false;
  if (btn) { btn.setAttribute('aria-expanded', 'true'); btn.classList.add('open'); }
  try { sessionStorage.setItem(HOME_MORE_KEY, '1'); } catch (e) {}
};
function closeHomeMore() {
  var more = document.getElementById('homeMore');
  var btn = document.getElementById('homeMoreToggle');
  if (more) more.hidden = true;
  var vh = document.getElementById('view-home');
  if (vh) vh.classList.remove('home-full');
  var extra = document.getElementById('homeExtra');
  if (extra) extra.hidden = true;
  if (btn) { btn.setAttribute('aria-expanded', 'false'); btn.classList.remove('open'); }
  try { sessionStorage.removeItem(HOME_MORE_KEY); } catch (e) {}
}
function wireHomeMore() {
  var btn = document.getElementById('homeMoreToggle');
  var more = document.getElementById('homeMore');
  if (!btn || !more || btn._wired) return;
  btn._wired = true;
  btn.addEventListener('click', function () {
    var bar = document.getElementById('homeMoreBar') || btn;
    var calm = document.documentElement.getAttribute('data-motion') === 'reduced'
      || (window.matchMedia && window.matchMedia('(prefers-reduced-motion: reduce)').matches);
    if (more.hidden) {
      window.openHomeMore();
      /* the button to the top, the opened front group right under it */
      try { bar.scrollIntoView({ behavior: calm ? 'auto' : 'smooth', block: 'start' }); } catch (e) {}
    } else {
      closeHomeMore();
      /* the page just got much shorter: jump (html is scroll-behavior:smooth) back to the button */
      try { bar.scrollIntoView({ behavior: 'instant', block: 'nearest' }); } catch (e) { try { bar.scrollIntoView(false); } catch (x) {} }
    }
  });
  /* a reload in the same tab, or a shared /#more link, opens it */
  var keep = false;
  try { keep = sessionStorage.getItem(HOME_MORE_KEY) === '1'; } catch (e) {}
  var link = /^#\/?more$/i.test(location.hash || '');
  if (keep || link) window.openHomeMore();
  if (link) setTimeout(function () { var b = document.getElementById('homeMoreBar'); if (b) b.scrollIntoView({ block: 'start' }); }, 400);
}

/* 5 Oct 2026: the Nepal office's people (CEO / Operations / Parking in-charge)
   as a card under the office list - call + WhatsApp per person, from Admin ->
   Company details (Settings::nepalTeam()). The flag is drawn: Windows has no
   flag emoji and prints the letters "NP" instead. Returns true when shown. */
const NP_FLAG_SVG = '<svg class="np-flag" viewBox="0 0 26 32" width="16" height="20" aria-hidden="true" focusable="false"><path d="M2 2 23 15H9.6L23 30H2Z" fill="#DC143C" stroke="#003893" stroke-width="2.4" stroke-linejoin="round"/><circle cx="8" cy="12.4" r="2.2" fill="#fff"/><circle cx="8.3" cy="23.4" r="2.7" fill="#fff"/></svg>';
const NP_WA_SVG = '<svg viewBox="0 0 24 24" width="17" height="17" aria-hidden="true" focusable="false"><path fill="none" stroke="currentColor" stroke-width="1.8" stroke-linejoin="round" d="M12 2.8a9.2 9.2 0 0 0-7.9 13.9L3 21l4.4-1.1A9.2 9.2 0 1 0 12 2.8Z"/><path fill="currentColor" d="M9 7.4c.2-.3.5-.4.8-.4h.5c.2 0 .4.2.5.4l.7 1.7c.1.2 0 .5-.1.6l-.5.6c-.1.2-.1.4 0 .5.5.9 1.4 1.7 2.4 2.2.2.1.4.1.5-.1l.6-.7c.2-.2.4-.2.6-.1l1.7.8c.2.1.4.3.4.5 0 .8-.6 1.7-1.5 1.9-1 .2-2.3-.1-3.9-1.1-1.7-1.1-2.9-2.7-3.3-4-.3-1.1 0-2.1.6-2.8Z"/></svg>';
function renderNepalTeam() {
  const card = document.getElementById('npTeam');
  if (!card) return false;
  const team = (window.SHG_BOOT && Array.isArray(SHG_BOOT.npTeam) ? SHG_BOOT.npTeam : []).filter(p => p && /^\d{10,15}$/.test(String(p.tel || '')));
  if (!team.length) { card.hidden = true; card.innerHTML = ''; return false; }
  const hello = encodeURIComponent('नमस्ते 🙏 S Hari Global');
  const row = p => '<li class="np-p"><a class="np-main" href="tel:+' + esc(p.tel) + '"><span class="np-role">' + esc(p.role) + '</span><b>' + esc(p.name) + '</b>'
      + '<span class="np-num">' + esc(p.phone) + '</span></a>'
      + '<a class="np-btn np-call" href="tel:+' + esc(p.tel) + '" aria-label="Call ' + esc(p.name) + '">📞</a>'
      + '<a class="np-btn np-wa" href="https://wa.me/' + esc(nepalWa(p.tel, p.key)) + '?text=' + hello + '" target="_blank" rel="noopener noreferrer" aria-label="WhatsApp ' + esc(p.name) + '">' + NP_WA_SVG + '</a></li>';
  /* 7 Oct 2026 (owner: "CEO lai alag desh sita najodera rakha"): the CEO
     gets a block of his own; the Nepal office list carries only the office
     people (Nepalgunj line + the extra Nepal numbers from Admin). */
  const ceo = team.filter(p => p.key === 'ceo');
  const office = team.filter(p => p.key !== 'ceo');
  /* the Nepal partner company's own name once Admin has it (site facts), else just the office */
  const npCo = String((typeof fact === 'function' && fact('nepal.company', '')) || '');
  card.innerHTML = (office.length
      ? '<p class="th-nph">' + NP_FLAG_SVG + '<b>Nepal Office</b><small>' + (npCo ? esc(npCo) + ' · ' : '') + 'नेपाल कार्यालय</small></p><ul class="th-npl">' + office.map(row).join('') + '</ul>'
      : '')
    + (ceo.length
      ? '<div class="np-ceo"><p class="th-nph"><b>👤 CEO</b><small>प्रमुख कार्यकारी · ' + (ceo[0].country === 'NP' ? '🇳🇵 Nepal' : ceo[0].country === 'IN' ? '🇮🇳 India' : '') + '</small></p><ul class="th-npl">'
        + ceo.map(row).join('') + '</ul></div>'
      : '');
  card.hidden = false;
  return true;
}

/* 9 Oct 2026 (owner: "office haru kaha kaha xa sabai lai listed banau —
   Mehsana head, NPJ, Rajkot, AMD, Surat … expand hudai xa vandinu paryo"):
   the brand panel lists EVERY office the office ticked "show on website"
   (Admin -> Counters & collection), head office first, from the site facts
   (CounterDesk::publicOffices) - the same numbers the tickets print - plus a
   "network expanding" chip to /offices. Same markup as the server's first
   paint (SiteFacts::officeListHtml); no facts (offline shell) = the markup
   already on the page stays. Styled by the home stylesheets; the few new
   pieces get a token-only fallback style here. */
const OFFICE_WORDS = {
  /* tag: the owner's "Mehsana (HEAD)" badge - a Roman code in every language, like the server's first paint */
  ne: { tag: 'HEAD', map: 'नक्सा · ठेगाना', head: 'प्रधान कार्यालय', branch: 'शाखा कार्यालय', partner: 'नेपाल कार्यालय', border: 'सीमा कार्यालय', soon: 'छिट्टै खुल्दै', more: 'नयाँ कार्यालय छिट्टै', moreSub: 'नेटवर्क विस्तार हुँदैछ · Network expanding', call: 'फोन गर्नुहोस्' },
  hi: { tag: 'HEAD', map: 'नक्शा · पता', head: 'मुख्यालय', branch: 'शाखा कार्यालय', partner: 'नेपाल कार्यालय', border: 'सीमा कार्यालय', soon: 'जल्द खुल रहा है', more: 'नेटवर्क बढ़ रहा है', moreSub: 'नए ऑफ़िस जल्द · नयाँ कार्यालय छिट्टै', call: 'कॉल करें' },
  en: { tag: 'HEAD', map: 'Map · exact location', head: 'Office', branch: 'Branch office', partner: 'Nepal office', border: 'Border office', soon: 'Opening soon', more: 'Network expanding', moreSub: 'नयाँ कार्यालय छिट्टै · new offices soon', call: 'Call' }
};
function officeFlag(cc) {
  try { if (typeof window.shgFlag === 'function') { const s = window.shgFlag(cc, 16); if (s) return s; } } catch (e) {}
  return cc === 'NP' ? NP_FLAG_SVG : '';
}
function renderOffices() {
  const sbo = document.getElementById('saOffices');
  const F = window.FACTS;
  if (!sbo || !F || !Array.isArray(F.offices) || !F.offices.length) return false;
  const L = (typeof LANG !== 'undefined' && OFFICE_WORDS[LANG]) ? LANG : 'en';
  const W = OFFICE_WORDS[L];
  if (!document.getElementById('shg-offices-css')) {
    const st = document.createElement('style');
    st.id = 'shg-offices-css';
    /* the HEAD chip sits on the (always navy) brand panel: gold on deep ink reads in every theme */
    st.textContent = '#saOffices .th-tagk{display:inline-block;margin-right:5px;padding:0 6px;border-radius:999px;font-size:9.5px;line-height:15px;font-weight:900;letter-spacing:.06em;vertical-align:1px;background:var(--gold-lite,#f6d67c);color:var(--gold-deep,#6e4f12)}'
      + '#saOffices .th-badge svg{display:block;width:16px;height:auto;margin:auto}'
      + '#saOffices .th-a{display:flex;align-items:center;gap:inherit;width:100%}'
      + '#saOffices .th-soon{opacity:.8}'
      + '#saOffices .th-more{grid-column:1/-1}'
      + '#saOffices .th-more a{border-style:dashed;min-height:60px}'
      /* 17 Oct 2026: the map pill. showcase.css styles EVERY "#topHero .th-o a" as a full card
         (grid, padding, min-height 48px), so this selector outranks it and puts the pill back in flow */
      + '#view-home #topHero #saOffices .th-o a.th-map{display:flex;flex-direction:row;flex-wrap:nowrap;white-space:nowrap;position:static;grid-template-columns:none;align-items:center;justify-content:center;gap:4px;min-height:28px;height:auto;margin:5px 0 0;padding:3px 10px;border-radius:999px;font:800 11.5px/1.2 var(--font-sans,sans-serif);color:#0a2a8f;background:rgba(255,255,255,.92);border:1px solid rgba(26,68,200,.25);text-decoration:none;box-shadow:0 2px 6px -2px rgba(10,42,143,.4);overflow:hidden;transform:none}'
      /* the card link is height:100% (showcase.css): stack card + pill in a column so the pill never spills */
      + '#view-home #topHero #saOffices .th-o{display:flex;flex-direction:column}#view-home #topHero #saOffices .th-o > a:not(.th-map),#view-home #topHero #saOffices .th-o > .th-a{height:auto;flex:1 1 auto}'
      + '#view-home #topHero #saOffices .th-o a.th-map span{overflow:hidden;text-overflow:ellipsis;white-space:nowrap}#view-home #topHero #saOffices .th-o a.th-map:hover{background:#fff;border-color:#f07a1e;transform:none}'
      /* the sub-line ("शाखा कार्यालय", "HEAD प्रधान कार्यालय", "नेपाल कार्यालय · Puspalal Chowk") wraps
         to two lines instead of ending in "…" on a 360-420px phone (the right padding keeps it clear of the call dot) */
      + '#view-home #topHero #saOffices .th-o .th-sub{white-space:normal;overflow:hidden;display:-webkit-box;-webkit-box-orient:vertical;-webkit-line-clamp:3;line-clamp:3}';
    document.head.appendChild(st);
  }
  const nameOf = o => (L === 'ne' && o.nameNe) ? o.nameNe : (L === 'hi' && (o.nameHi || o.nameNe)) ? (o.nameHi || o.nameNe) : (o.name || o.city || '');
  const subOf = o => {
    if (o.status !== 'open') return W.soon;
    if (o.kind === 'head') return W.head;
    if (o.kind === 'partner' || o.country === 'NP') {
      const place = String(o.address || '').split(',')[0].trim();
      return W.partner + (place ? ' · ' + place : '');
    }
    return o.kind === 'border' ? W.border : W.branch;
  };
  const rows = F.offices.map(o => {
    if (!o) return '';
    const np = o.country === 'NP', head = o.kind === 'head', soon = o.status !== 'open';
    const badge = np ? (officeFlag('NP') || '📍') : '<span aria-hidden="true">📍</span>';
    const inner = '<span class="th-badge">' + badge + '</span>'
      + '<span class="th-l">' + esc(nameOf(o)) + '</span>'
      + '<span class="th-sub">' + (head ? '<b class="th-tagk">' + esc(W.tag) + '</b>' : '') + esc(subOf(o)) + '</span>'
      + (o.phone ? '<span class="th-n">' + esc(o.phone) + '</span><span class="th-call" aria-hidden="true">📞</span>' : '');
    const tel = String(o.tel || '').replace(/\D/g, '');
    return '<li class="th-o ' + (np ? 'th-np' : 'th-in') + (head ? ' th-head' : '') + (soon ? ' th-soon' : '') + '" data-office="' + esc(o.code || '') + '">'
      + (tel ? '<a href="tel:+' + esc(tel) + '" aria-label="' + esc(W.call + ' ' + nameOf(o) + ' ' + (o.phone || '')) + '">' + inner + '</a>' : '<span class="th-a">' + inner + '</span>')
      /* 17 Oct 2026 (owner): the exact spot - Admin -> Counters sets map_url or the lat/lng pin; the server falls back to a city search */
      + (!soon && o.mapUrl ? '<a class="th-map" href="' + esc(o.mapUrl) + '" target="_blank" rel="noopener noreferrer" aria-label="' + esc(W.map + ' · ' + nameOf(o)) + '">📍 <span>' + esc(W.map) + '</span></a>' : '')
      + '</li>';
  }).join('');
  const more = F.expanding
    ? '<li class="th-o th-more"><a href="' + (L === 'en' ? '/offices' : '/' + L + '/offices') + '"><span class="th-badge">+</span>'
      + '<span class="th-l">' + esc(W.more) + '</span><span class="th-sub">' + esc(W.moreSub) + '</span>'
      + '<span class="th-call" aria-hidden="true">→</span></a></li>'
    : '';
  sbo.innerHTML = rows + more;
  if (!sbo._feel) {
    sbo._feel = true;
    sbo.addEventListener('click', e => {
      if (e.target.closest('a') && window.SHGFeel && typeof window.SHGFeel.play === 'function') { try { window.SHGFeel.play('tap'); } catch (er) {} }
    });
  }
  return true;
}

function renderContactStrip() {
  renderNepalTeam();
  renderOffices();
  const strip = $('#numStrip'), inner = $('#numInner');
  if (!strip || !inner) return;
  /* A number with no digits cannot be dialled, so it stays hidden whatever
     the checkbox says - otherwise ticking Show on an empty slot publishes a
     dead tel: link. */
  const live = contactNumbers().filter(n => n.show && digits(n.num).length >= 7);
  /* html.ns-done releases the space depth.css reserves for the strip on
     wide screens until this has run (8 Oct 2026, CLS). */
  document.documentElement.classList.add('ns-done');
  if (!live.length) { strip.hidden = true; inner.innerHTML = ''; return; }
  inner.innerHTML = live.map(n => {
    const d = digits(n.num);
    const href = n.wa ? 'https://wa.me/' + esc(d) : 'tel:+' + esc(d);
    const ext  = n.wa ? ' target="_blank" rel="noopener noreferrer"' : '';
    return '<a class="num-pill' + (n.wa ? ' wa' : '') + '" href="' + href + '"' + ext + '>'
      + '<span class="np-ic">' + (n.wa ? '💬' : '📞') + '</span>'
      + (n.label ? '<span class="np-lbl">' + esc(n.label) + '</span>' : '')
      + '<span class="np-num">' + esc(n.num) + '</span></a>';
  }).join('');
  strip.hidden = false;
}

/* ⚡ QUICK TICKET SERVICE (6 Sep 2026) — the home banner. A passenger types
   name + mobile and the request goes to the office WhatsApp with the trip
   they have set in the search card; the desk then issues the ticket from
   /admin/quick-ticket.php (name + mobile → auto bus / seat / fare → PNG on
   WhatsApp). For a signed-in SELLING staff member the same banner opens
   that desk directly, pre-filled. */
/* ================================================================
   BOOKING MODE (12 Sep 2026) — ⚡ QuickBot or 🪑 the seat map.
   Owner: customers and agents who do not want the quick option must have
   the regular booking right there. The regular search card has always
   been directly under the QuickBot card; it was just below the fold. The
   switch folds the card into one strip (body.bk-regular) so the search
   card is the first thing on screen, remembers the choice, and any
   "QuickBot" link on the page switches back. Also fills the ticket
   counter in the card's AI strip (SHG_BOOT.stats.tickets, counted by
   index.php) with a short count-up.
================================================================ */
function initBookMode() {
  var KEY = 'shg:bookMode';
  var $id = function (i) { return document.getElementById(i); };   // initQuickTicket's helper is local to it
  function apply(mode, scroll) {
    var regular = mode === 'regular';
    document.body.classList.toggle('bk-regular', regular);
    var col = $id('qtCollapsed'); if (col) col.hidden = !regular;
    try { localStorage.setItem(KEY, mode); } catch (e) {}
    if (!scroll) return;
    var target = document.getElementById(regular ? 'search-anchor' : 'quick-ticket');
    if (target) {
      var y = target.getBoundingClientRect().top + window.scrollY - 60;
      try { window.scrollTo({ top: Math.max(0, y), behavior: 'smooth' }); } catch (e) { window.scrollTo(0, Math.max(0, y)); }
    }
    if (regular) {
      var sc = document.querySelector('#search-anchor .search-card');
      if (sc) { sc.classList.remove('bk-flash'); void sc.offsetWidth; sc.classList.add('bk-flash'); }
    }
  }
  document.addEventListener('click', function (e) {
    var b = e.target.closest('[data-bkmode]');
    if (b) { e.preventDefault(); apply(b.getAttribute('data-bkmode'), true); return; }
    // Any "QuickBot" link (hero CTA, menu, quick-action card) unfolds the card.
    if (e.target.closest('[data-scroll="quick-ticket"]') && document.body.classList.contains('bk-regular')) apply('quick', false);
  });
  var saved = null; try { saved = localStorage.getItem(KEY); } catch (e) {}
  apply(saved === 'regular' ? 'regular' : 'quick', false);

  var st = (window.SHG_BOOT && window.SHG_BOOT.stats) || null;
  var wrap = $id('qtAiCountWrap'), el = $id('qtAiCount');
  if (st && wrap && el && st.tickets > 0) {
    wrap.hidden = false;
    var target = st.tickets, t0 = null, dur = 1200;
    var fmt = function (n) { try { return n.toLocaleString('en-IN'); } catch (e) { return String(n); } };
    /* rAF is frozen in a background tab / hidden pane, so the real number is
       also written on a plain timer - the animation is a bonus, never the
       only way the figure appears. */
    var done = false;
    var finish = function () { if (done) return; done = true; el.textContent = fmt(target); };
    setTimeout(finish, dur + 200);
    if (!window.requestAnimationFrame) { finish(); return; }
    var step = function (ts) {
      if (done) return;
      if (t0 === null) t0 = ts;
      var pr = Math.min(1, (ts - t0) / dur), ease = 1 - Math.pow(1 - pr, 3);
      el.textContent = fmt(Math.round(target * ease));
      if (pr < 1) requestAnimationFrame(step); else finish();
    };
    requestAnimationFrame(step);
  }
}

/* ot1c (4 Dec 2026, owner: "customer app ma same one click ticket"): the customer home shows the SAME
   one-tap card as every desk (43-onetap.js, #otCard) instead of this QuickBot form. Off with the public
   setting onetap_cust_on = 0, and never for a selling staff session (their door to the desk stays below). */
function shgOneTapCust() {
  try {
    var B = window.SHG_BOOT || {}, s = B.settings || {}, v = s.onetap_cust_on;
    if (v === false || v === 0 || v === '0') return false;
    if (B.staff && B.staff.canSell) return false;
    return !!document.getElementById('otCard') && !!document.getElementById('quickTicket');
  } catch (e) { return false; }
}
/* ot1c: what the QuickBot card did after a customer_sell, for the one-tap card: the booking joins this
   phone's list (bookingFromServer), the free-undo window and the "next ticket" state are kept. */
function shgQtAdopt(d, phone) {
  try {
    var b = d && d.customer ? bookingFromServer(d.customer, phone) : null;
    if (b) {
      b.ownBrowser = true;
      if (typeof USER !== 'undefined' && USER && USER.phone) b.acct = digits(USER.phone);   // pro1: bought by me, for whoever
      var at = -1;
      for (var i = 0; i < DB.bookings.length; i++) { if (DB.bookings[i] && DB.bookings[i].id === b.id) { at = i; break; } }
      if (at >= 0) DB.bookings[at] = Object.assign({}, DB.bookings[at], b); else DB.bookings.unshift(b);
      persist('bookings');
    }
  } catch (e1) {}
  try {
    if (d && d.undoMin > 0) sessionStorage.setItem('shg_qt_undo', JSON.stringify({ pnr: d.pnr, until: Date.now() + d.undoMin * 60000 }));
    else sessionStorage.removeItem('shg_qt_undo');
  } catch (e2) {}
  try {
    var jr = ((d && d.route) || '').split(/\s*→\s*/);
    window.SHG_JUST_BOOKED = { pnr: d.pnr, at: Date.now(), from: jr[0] || '', to: jr[1] || '', date: d.date || '', agent: false };
    if (typeof shgNextPassengerReset === 'function') shgNextPassengerReset();
  } catch (e3) {}
}
function initQuickTicket() {
  var form = document.getElementById('qtForm');
  if (!form || form._wired) return;
  if (shgOneTapCust()) return;   // ot1c: the one-tap card owns the customer home
  form._wired = true;
  var $id = function (i) { return document.getElementById(i); };
  var staff = (window.SHG_BOOT && window.SHG_BOOT.staff && window.SHG_BOOT.staff.canSell) ? window.SHG_BOOT.staff : null;

  /* A selling staff session: the card is a door to the desk, pre-filled
     (the desk runs the same QuickBot engine with the desk's own options). */
  if (staff) {
    var badge = $id('qtBadge');
    if (badge) { badge.textContent = '🤖 QuickBot desk · staff'; badge.removeAttribute('data-i18n'); }
    var btn = $id('qtSend');
    if (btn) { btn.textContent = '🤖 Open the QuickBot desk →'; btn.removeAttribute('data-i18n'); }
    var cta = $id('heroQtCta');
    if (cta) { cta.textContent = '⚡ SmartBook desk →'; cta.removeAttribute('data-i18n'); cta.removeAttribute('data-scroll'); cta.href = '/admin/smartbook.php'; }
    form.classList.remove('qt-onetap');
    var lineS = $id('qtLine'); if (lineS) lineS.hidden = true;
    var lineW = $id('qtLineWrap'); if (lineW) lineW.hidden = true;
    form.addEventListener('submit', function (e) {
      e.preventDefault();
      var name  = String(($id('qtName') || {}).value || '').trim();
      var phone = digits(String(($id('qtPhone') || {}).value || ''));
      location.href = '/admin/smartbook.php' + (phone ? '?cphone=' + encodeURIComponent(phone) + (name ? '&cname=' + encodeURIComponent(name) : '') : '');
    });
    return;
  }

  /* 🤖 QUICKBOT TICKET — 10-SECOND BOOKING (owner brief, 7 Sep 2026).
     ONE smart line — "Ram 9876543210, 2 seats, Mehsana tomorrow" or just
     name + mobile — is read by the server (TicketBot::parse) and merged
     with the signed-in passenger's own verified history and the company
     defaults (S Hari Parking, 1 passenger, next bus); the card shows every
     detail with in-place editors and ONE button: Confirm & Issue Ticket.
     The sale is PINNED to the facts shown (expect{}), the bus / berth /
     fare are the server's on every call, an optional agent code rides
     along, a mistaken tap is undone free, and the WhatsApp goes with the
     ticket. History is session-bound: a typed number never reveals
     another phone's habits. */
  var qt = { name: '', phone: '', seats: 0, direction: '', boarding: '', gender: '', date: '', text: '', agentCode: '',
             plan: null, personal: null, parsed: null, busy: false, req: 0, timer: null, off: false, submitAfterPlan: false,
             prefer: [], ask: null, sameAsLast: null, missing: [] };
  var me = (window.SHG_BOOT && window.SHG_BOOT.user && window.SHG_BOOT.user.phone) ? window.SHG_BOOT.user : null;
  var meBox = $id('qtMe'), line = $id('qtLine'), pair = $id('qtPair');
  form.classList.add('qt-onetap');
  var understood = document.createElement('div');
  understood.className = 'qt-understood'; understood.id = 'qtUnderstood'; understood.hidden = true;
  if (pair && pair.parentNode) pair.parentNode.insertBefore(understood, pair.nextSibling);

  function err(msg) { var e = $id('qtFormErr'); if (!e) return; e.textContent = msg || ''; e.hidden = !msg; }
  /* D4-05 (8 Oct 2026): the number's country is a choice, never a guess.
     A typed 977 / 91 prefix wins (and moves the picker); otherwise the
     picker, which starts on the signed-in account's own country. */
  function qtCountry() {
    var cc = $id('qtCC'), d = digits(String(($id('qtPhone') || {}).value || ''));
    if (d.length === 13 && d.indexOf('977') === 0) { if (cc) cc.value = '977'; return 'NP'; }
    if (d.length === 12 && d.indexOf('91') === 0) { if (cc) cc.value = '91'; return 'IN'; }
    return cc && cc.value === '977' ? 'NP' : 'IN';
  }
  function qtPresetCountry(c) {
    var cc = $id('qtCC'); if (!cc || !c) return;
    cc.value = (c === 'NP' || c === '977') ? '977' : '91';
  }
  try { qtPresetCountry((window.SHG_BOOT && window.SHG_BOOT.user && window.SHG_BOOT.user.country) || ((typeof USER !== 'undefined' && USER && USER.country) || '')); } catch (e0) {}
  function maxSeats() {
    var n = (window.CONFIG && CONFIG.booking && CONFIG.booking.maxSeats) || 6;
    var staff = !!(window.SHG_BOOT && window.SHG_BOOT.staff && window.SHG_BOOT.staff.canSell);   // 7 Oct 2026: staff up to their cap (20)
    return Math.max(1, Math.min(staff ? 20 : 6, n));
  }
  function codAllowed() {
    var s = window.SHG_BOOT && window.SHG_BOOT.settings;
    if (!s || !('allow_cod' in s)) return true;
    var v = s.allow_cod; return !(v === false || v === 0 || v === '0' || v === '');
  }
  function money(n) { return '₹' + Number(n || 0).toLocaleString('en-IN'); }
  function stopValue(label) { return String(label || '').replace(/\s*\[[^\]]*\]\s*$/, '').replace(/\s*@.*$/, '').trim(); }
  function isoAdd(iso, n) {
    var p = String(iso || '').split('-'); var d = new Date(+p[0], (+p[1] || 1) - 1, +p[2] || 1);
    d.setDate(d.getDate() + n);
    return d.getFullYear() + '-' + String(d.getMonth() + 1).padStart(2, '0') + '-' + String(d.getDate()).padStart(2, '0');
  }
  function isoDiff(a, b) {
    var pa = String(a).split('-'), pb = String(b).split('-');
    return Math.round((new Date(+pb[0], +pb[1] - 1, +pb[2]) - new Date(+pa[0], +pa[1] - 1, +pa[2])) / 86400000);
  }
  function fmtShort(iso) {
    var p = String(iso).split('-'); var d = new Date(+p[0], +p[1] - 1, +p[2]);
    try { return d.toLocaleDateString(undefined, { weekday: 'short', day: 'numeric', month: 'short' }); } catch (e) { return iso; }
  }
  function whenLabel(iso, today) {
    if (!iso) return '';
    var n = isoDiff(today, iso);
    if (n === 0) return t('qtToday');
    if (n === 1) return t('qtTomorrow');
    return fmtShort(iso);
  }
  function valid(silent) {
    qt.name  = String(($id('qtName') || {}).value || '').trim();
    qt.phone = digits(String(($id('qtPhone') || {}).value || ''));
    // A line that was read carries the name / mobile the boxes did not get yet.
    if ((qt.name.length < 2 || qt.phone.length < 10) && qt.parsed) {
      if (qt.name.length < 2 && qt.parsed.name) { qt.name = qt.parsed.name; $id('qtName').value = qt.name; }
      if (qt.phone.length < 10 && qt.parsed.phone) { qt.phone = digits(qt.parsed.phone); $id('qtPhone').value = qt.phone; }
    }
    if (qt.name.length < 2 || qt.phone.length < 10 || qt.phone.length > 13) {
      if (!silent) {
        if (me) { showForm(); }
        err((line && line.value.trim() !== '') ? t('qtNeedLine') : t('qtErr'));
        (qt.name.length < 2 ? $id('qtName') : $id('qtPhone')).focus();
      }
      return false;
    }
    err('');
    return true;
  }
  function opts() {
    return { text: qt.text, seats: qt.seats, direction: qt.direction, boarding: qt.boarding, gender: qt.gender, date: qt.date,
             lang: (typeof LANG !== 'undefined' ? LANG : 'en'), prefer: qt.prefer,
             agentCode: qt.agentCode, name: String(($id('qtName') || {}).value || '').trim(), phone: digits(String(($id('qtPhone') || {}).value || '')) };
  }

  /* ---- identity: a signed-in passenger books as themselves ---------- */
  function showForm() { if (meBox) meBox.hidden = true; if (pair) pair.hidden = false; }
  function showIdentity() {
    if (!me || !meBox) return;
    var p = digits(me.phone || '');
    $id('qtName').value = me.name || ''; $id('qtPhone').value = p;
    meBox.innerHTML = '<span>👤 ' + esc(t('qtFor')) + ' <b>' + esc(me.name || p) + '</b> · ' + esc(p.replace(/^(\d{2})\d+(\d{3})$/, '$1•••••$2')) + '</span>'
      + '<a href="#" id="qtNotMe">' + esc(t('qtNotYou')) + '</a>';
    meBox.hidden = false; if (pair) pair.hidden = true;
    $id('qtNotMe').addEventListener('click', function (e) {
      e.preventDefault();
      /* Not this person: end the SERVER session too (otherwise the sale
         would still bind to the previous number), forget the local user,
         and re-plan without their history. */
      me = null; showForm();
      qt.prefer = []; qt.sameAsLast = null; qt.ask = null; qt.missing = [];   // the next person is not this passenger
      $id('qtName').value = ''; $id('qtPhone').value = ''; if (line) line.focus(); else $id('qtName').focus();
      try { if (typeof setUser === 'function') setUser(null); } catch (e1) {}
      shgApi.post('/otp.php', { action: 'logout' }).catch(function () {}).then(function () { qt.personal = null; qt.plan = null; plan(); });
    });
  }
  showIdentity();
  /* app1 B3 (1 Dec 2026): no account here - start from the onboarding's shg:pax (name + mobile +
     country, 25-onboard.js) while both boxes are empty. Staff never get here (returned above). */
  if (!me) {
    try {
      var px = JSON.parse(localStorage.getItem('shg:pax') || 'null'), n0 = $id('qtName'), p0 = $id('qtPhone');
      if (px && Array.isArray(px.people) && px.people[0] && n0 && p0 && !n0.value.trim() && !p0.value.trim() && digits(px.phone || '')) {
        n0.value = String(px.people[0].name || ''); p0.value = digits(px.phone);
        if (px.country === 'NP' || px.country === 'IN') qtPresetCountry(px.country);
      }
    } catch (ePx) {}
  }
  /* 7 Oct 2026: signing in on the login sheet (08-signin.js) re-points this
     card at the new account at once - no reload. */
  window.shgQuickMe = function (u) {
    if (!u || !u.phone) return;
    me = u; showIdentity();
    if (u.country) qtPresetCountry(u.country);
    qt.prefer = []; qt.sameAsLast = null; qt.ask = null; qt.missing = []; qt.personal = null; qt.plan = null;
    try { plan(); } catch (e) {}
  };

  /* ---- the office switched self-service off: the old WhatsApp request -- */
  function whatsappFallback() {
    var dirGo = $id('dirGo');
    var going = !dirGo || dirGo.classList.contains('on');
    var date  = String(($id('dateInput') || {}).value || '');
    var town  = String(($id('pointSel') || {}).value || '');
    var msg = '⚡ Quick Ticket\n'
      + 'Name: ' + qt.name + '\n'
      + 'Mobile: ' + qt.phone + '\n'
      + (qt.text ? 'Request: ' + qt.text + '\n' : '')
      + 'Trip: ' + (going ? 'Gujarat → Rupaidiha' : 'Rupaidiha → Gujarat') + (date ? ' · ' + date : '') + '\n'
      + (town ? 'Boarding: ' + town + '\n' : '')
      + '— ' + t('qtWaTail');
    window.open('https://wa.me/' + quickTicketNumber() + '?text=' + encodeURIComponent(msg), '_blank', 'noopener');
    toast(t('qtSent'));
  }

  /* ---- what the line said ------------------------------------------- */
  function renderUnderstood(p) {
    if (!understood) return;
    if (!p || !p.found || !p.found.length) { understood.hidden = true; understood.textContent = ''; return; }
    var bits = [];
    if (p.name) bits.push('👤 ' + p.name);
    if (p.phone) bits.push('📱 ' + p.phone + (p.country === 'NP' ? ' (+977)' : ''));
    if (p.seats) bits.push('👥 ' + p.seats);
    if (p.boarding) bits.push('📍 ' + stopValue(p.boarding).split(/\s[—–-]\s|,|·/)[0].trim());
    if (p.date) bits.push('📅 ' + p.date);
    if (p.direction) bits.push(p.direction === 'toNepal' ? '🇮🇳→🇳🇵' : '🇳🇵→🇮🇳');
    if (p.gender) bits.push(p.gender === 'Female' ? '♀' : '♂');
    if (p.agentCode) bits.push('🎫 ' + p.agentCode);
    understood.textContent = tf('qtUnderstood', { what: bits.join(' · ') });
    understood.hidden = false;
  }

  /* ---- the plan --------------------------------------------------------- */
  function plan() {
    if (qt.off) return;
    var id = ++qt.req, card = $id('qtPlanCard');
    if (!card) return;
    card.hidden = false;
    /* 12 Sep 2026: the wait state reads as the AI at work (three bouncing
       dots, one small element each), and the first plan lands tile by tile
       (.qt-fresh, dropped after the entrance so chip taps do not replay it). */
    var first = !qt.plan;
    if (first) card.innerHTML = '<div class="qt-plan-wait qt-think"><span class="qt-think-dots"><i></i><i></i><i></i></span><span>🧠 ' + esc(t('qtChecking')) + '</span></div>';
    card.classList.add('qt-thinking');
    shgApi.post('/quick-ticket.php', Object.assign({ action: 'customer_plan' }, opts()))
      .then(function (d) {
        if (id !== qt.req) return;
        card.classList.remove('qt-thinking');
        if (first) { card.classList.add('qt-fresh'); setTimeout(function () { card.classList.remove('qt-fresh'); }, 700); }
        qt.plan = d; qt.personal = d.personal || null; qt.parsed = d.parsed || null;
        qt.ask = d.ask || null; qt.sameAsLast = d.sameAsLast || null; qt.missing = d.missing || [];
        /* What the line supplied becomes the card's state, so a chip tap
           afterwards re-plans on the same facts; explicit chips still win. */
        var f = d.fields || {}, pf = d.prefill || {};
        if (f.seats && f.seats.source === 'text') qt.seats = pf.seats || qt.seats;
        if (f.date && f.date.source === 'text') qt.date = pf.date || qt.date;
        if (f.boarding && f.boarding.source === 'text') qt.boarding = pf.boarding || qt.boarding;
        if (f.direction && f.direction.source === 'text') qt.direction = pf.direction || qt.direction;
        if (f.gender && f.gender.source === 'text') qt.gender = pf.gender || qt.gender;
        /* ot1 (4 Dec 2026, owner: "male/female S Hari AI le decide"): a clear name's ♂/♀ (NameGuess, the
           plan already used it) becomes the card's choice until the passenger taps one - so the sale books
           on the same facts the card showed. A new name re-guesses (qtName input below). */
        if (f.gender && f.gender.source === 'name' && f.gender.value && (!qt.gender || qt.genderAuto)) { qt.gender = f.gender.value; qt.genderAuto = true; }
        if (qt.parsed) {
          if (qt.parsed.name && (!me || pair && !pair.hidden)) $id('qtName').value = qt.parsed.name;
          if (qt.parsed.phone && !me) $id('qtPhone').value = qt.parsed.phone;
          if (qt.parsed.country && !me) qtPresetCountry(qt.parsed.country);
          if (qt.parsed.agentCode) qt.agentCode = qt.parsed.agentCode;
        }
        renderUnderstood(qt.parsed);
        renderPlan('');
        if (qt.submitAfterPlan) { qt.submitAfterPlan = false; confirmSale(); }
      })
      .catch(function (e) {
        if (id !== qt.req) return;
        card.classList.remove('qt-thinking');
        qt.submitAfterPlan = false;
        if (e && e.status === 503) {
          // Self-service off in Settings: back to the name + mobile request on WhatsApp.
          qt.off = true; card.hidden = true; form.classList.remove('qt-onetap'); showForm();
          return;
        }
        /* 422 = name / mobile refused; the server's generic line for it is English-only. */
        var why = (e && e.status !== 422 && e.message) || t('qtErr');
        if (qt.plan) renderPlan(why);      // keep the last good card, show the reason
        else card.innerHTML = '<div class="qt-plan-err">' + esc(why) + '</div>';
      });
  }
  function replan(ms) { clearTimeout(qt.timer); qt.timer = setTimeout(plan, ms == null ? 200 : ms); }

  function renderPlan(msg) {
    var p = qt.plan, card = $id('qtPlanCard');
    if (!p || !card) return;
    var f = p.fare || {}, cod = codAllowed();
    var today = p.today || isoAdd(new Date().getFullYear() + '-' + String(new Date().getMonth() + 1).padStart(2, '0') + '-' + String(new Date().getDate()).padStart(2, '0'), 0);
    var stops = (p.stops || []).filter(function (s) { return s.ahead; });
    var chosen = stopValue(p.boarding);
    var when = whenLabel(p.date, today);
    var stopShort = p.boardingName + (p.boardingTime ? ' ' + p.boardingTime : '');

    // Why these defaults — the assistant explains itself in one line.
    var why;
    var a = (qt.personal && qt.personal.applied) || {};
    if (qt.personal && (a.boarding || a.seats || a.direction)) {
      var bits = [];
      if (a.boarding) bits.push(tf('qtUsualStop', { stop: p.boardingName }));
      if (a.seats) bits.push(tf('qtUsualParty', { n: p.seatCount }));
      if (a.direction) bits.push(t('qtUsualDir'));
      why = qt.personal.trips === 1 ? tf('qtUsual1', { what: bits.join(' · ') }) : tf('qtUsual', { n: qt.personal.trips, what: bits.join(' · ') });
    } else {
      why = tf('qtDefaults', { stop: p.boardingName || '' });   // D3-15: the stop this plan really books
    }

    /* ONE clarifying question (SHG AI BRAIN Phase 2, 10 Sep 2026): the fact the
       line did not settle, in the writer's language, answered with a tap. An
       answer is explicit input on the re-plan, so the question retires itself. */
    var askHtml = '';
    if (qt.ask && qt.ask.field && (qt.ask.options || []).length) {
      askHtml = '<div class="qt-ask" role="group"><div class="qt-ask-q">❓ ' + esc(qt.ask.question) + '</div>'
        + '<div class="qt-chips" data-k="' + esc(qt.ask.field) + '">'
        + qt.ask.options.map(function (o) { return '<button type="button" data-v="' + esc(o.value) + '">' + esc(o.label) + '</button>'; }).join('')
        + '</div></div>';
    }
    /* "Same as last time" — a returning passenger's usual pickup, direction,
       party and berths in one tap (the plan takes the berths when free). */
    var sameHtml = '';
    if (qt.sameAsLast && !(qt.prefer || []).length && (qt.sameAsLast.seats || []).length) {
      sameHtml = '<button type="button" class="qt-same" id="qtSame">🔁 ' + esc(t('qtSameLast')) + ' · ' + esc(seatLabelJoin(qt.sameAsLast.seats, 'sleeper', 'sharing'))
        + (qt.sameAsLast.lastTrip ? ' · ' + esc(qt.sameAsLast.lastTrip) : '') + '</button>';
    }
    // 0.60-0.84 band: the facts the assistant chose by itself carry a small "auto" tag.
    var autoTag = function (k) { return (p.ladder === 'highlight' && (qt.missing || []).indexOf(k) >= 0) ? ' <i class="qt-auto">' + esc(t('qtAuto')) + '</i>' : ''; };
    var html = askHtml + sameHtml
      + '<div class="qt-plan-head"><b>' + esc(t('qtPlanT')) + '</b><span>' + esc(p.seatsLeft != null ? tf('qtLeft', { n: p.seatsLeft }) : '') + '</span></div>'
      + (p.from && p.to ? '<div class="qt-route" aria-hidden="true"><span>' + esc(p.boardingCode || p.from) + '</span><i><b><img src="/assets/img/bus-side.svg?v=20261224a" alt="" width="640" height="200" decoding="async"></b></i><span>' + esc(p.to) + '</span></div>' : '')
      + '<div class="qt-plan-facts">'
      + '<div><small>' + esc(t('qtDateLbl')) + '</small><b>' + esc(when) + autoTag('date') + '</b><em>' + esc(p.dateLabel) + '</em></div>'
      + '<div><small>' + esc(t('qtBoardLbl')) + '</small><b>' + esc(p.boardingCode) + ' · ' + esc(p.boardingName) + autoTag('boarding') + '</b><em>' + esc(p.boardingTime || p.depTime || '') + ' · ' + esc(p.from) + ' → ' + esc(p.to) + '</em></div>'
      + '<div><small>' + esc(t('qtSeatsLbl')) + '</small><b>' + esc(p.seatCount) + autoTag('seats') + '</b><em>' + esc(t('qtSeatLbl')) + ' ' + esc(seatLabelJoin(p.seats, p.coach, p.bookingMode)) + '</em></div>'
      + '<div class="big"><small>' + esc(t('qtFareLbl')) + '</small><b>' + money(f.total) + '</b><em>' + esc(p.seatCount) + ' × ' + money(f.perSeat) + '</em></div>'
      + '</div>'
      + '<div class="qt-why">' + esc(why) + '</div>';

    /* Editors — built into their own block, COLLAPSED by default so the card
       is a one-tap booking (owner ask 8 Sep 2026: keep it simple, hide the
       options until the customer wants to change something). qt.showEditors
       survives a replan, so the panel stays open while they adjust. */
    var ed = '';
    var dates = '', otherOn = false;
    for (var i = 0; i < 7; i++) {
      var iso = isoAdd(today, i);
      if (p.window && p.window.to && iso > p.window.to) break;
      dates += '<button type="button" data-v="' + iso + '" class="' + (iso === p.date ? 'on' : '') + '">' + esc(i === 0 ? t('qtToday') : (i === 1 ? t('qtTomorrow') : fmtShort(iso))) + '</button>';
    }
    if (p.date && isoDiff(today, p.date) > 6) otherOn = true;
    dates += '<button type="button" data-v="other" class="' + (otherOn ? 'on' : '') + '">' + esc(t('qtOther')) + '</button>';
    ed += '<div class="qt-plan-row"><span>' + esc(t('qtDateLbl')) + '</span><div class="qt-chips qt-dates" data-k="date">' + dates + '</div></div>'
      + '<div class="qt-plan-row qt-date-other" id="qtDateOther"' + (otherOn ? '' : ' hidden') + '><span></span><input type="date" id="qtDateIn" min="' + esc((p.window && p.window.from) || today) + '" max="' + esc((p.window && p.window.to) || '') + '" value="' + esc(otherOn ? p.date : '') + '"></div>';
    if (stops.length > 1) {
      ed += '<label class="qt-plan-row"><span>' + esc(t('qtBoardLbl')) + '</span><select id="qtBoardSel">'
        + stops.map(function (s) {
            return '<option value="' + esc(s.name) + '"' + (s.name === chosen ? ' selected' : '') + '>' + esc(s.code + ' · ' + s.short + (s.time ? ' · ' + s.time : '')) + '</option>';
          }).join('')
        + '</select></label>';
    }
    var max = maxSeats(), chips = '';
    for (var n = 1; n <= max; n++) chips += '<button type="button" data-v="' + n + '" class="' + (p.seatCount === n ? 'on' : '') + '">' + n + '</button>';
    ed += '<div class="qt-plan-row"><span>' + esc(t('qtSeatsLbl')) + '</span><div class="qt-chips" data-k="seats">' + chips + '</div></div>';
    if ((p.directions || []).length > 1) {
      ed += '<div class="qt-plan-row"><span>↔</span><div class="qt-chips" data-k="direction">'
        + '<button type="button" data-v="toNepal" class="' + (p.direction === 'toNepal' ? 'on' : '') + '">' + esc(t('qtDirGo')) + '</button>'
        + '<button type="button" data-v="toIndia" class="' + (p.direction === 'toIndia' ? 'on' : '') + '">' + esc(t('qtDirBack')) + '</button></div></div>';
    }
    ed += '<div class="qt-plan-row"><span>' + esc(t('qtPaxLbl')) + '</span><div class="qt-chips" data-k="gender">'
      + '<button type="button" data-v="" class="' + (!qt.gender ? 'on' : '') + '">' + esc(t('qtGAny')) + '</button>'
      + '<button type="button" data-v="Female" class="' + (qt.gender === 'Female' ? 'on' : '') + '">' + esc(t('qtGF')) + '</button>'
      + '<button type="button" data-v="Male" class="' + (qt.gender === 'Male' ? 'on' : '') + '">' + esc(t('qtGM')) + '</button></div></div>'
      // Optional agent code — staff sessions only (SmartBook v5 D13: no code entry on the customer site).
      + ((window.SHG_BOOT && window.SHG_BOOT.staff) ? '<div class="qt-agent"><label for="qtAgentIn">' + esc(t('qtAgentLbl')) + '</label><input id="qtAgentIn" maxlength="10" placeholder="' + esc(t('qtAgentPh')) + '" value="' + esc(qt.agentCode) + '" autocomplete="off"></div>' : '');

    var edOpen = !!qt.showEditors;
    /* 11 Sep 2026 perf pass: the ONE button that sells the ticket now comes
       BEFORE the "change date / seats / pickup" toggle and its editors. On a
       375x812 phone the confirm sat at y=947 under a collapsed toggle; the
       primary action is the first thing after the fare line now, and the
       editors still open right under their toggle. */
    html += '<div class="qt-pay">' + esc(tf(cod ? 'qtPayCod' : 'qtPayOnline', { amt: money(f.total) })) + '</div>'
      + (msg ? '<div class="qt-plan-msg" role="alert">' + esc(msg) + '</div>' : '')
      + '<button type="button" class="btn btn-orange qt-confirm qt-go" id="qtConfirm"' + (qt.busy ? ' disabled' : '') + '>'
      + esc(t('qtCta') + ' — ' + money(f.total) + ' · ' + when + ' · ' + stopShort) + '</button>'
      + '<button type="button" class="qt-modify" id="qtModify" aria-expanded="' + (edOpen ? 'true' : 'false') + '" aria-controls="qtEditors">'
      + esc(edOpen ? t('qtModifyHide') : t('qtModify')) + '</button>'
      + '<div class="qt-editors" id="qtEditors"' + (edOpen ? '' : ' hidden') + '>' + ed + '</div>'
      + '<div class="qt-tnc">' + esc(t('qtTnc')) + ' <a href="#/terms">T&amp;C</a></div>';
    card.innerHTML = html;

    var same = $id('qtSame');
    if (same) same.addEventListener('click', function () {
      var s = qt.sameAsLast || {};
      qt.prefer = (s.seats || []).slice(0, 4);
      if (s.boarding) qt.boarding = s.boarding;
      if (s.direction) qt.direction = s.direction;
      if (s.party > 0) qt.seats = s.party;
      replan(0);
    });
    var mod = $id('qtModify');
    if (mod) mod.addEventListener('click', function () {
      qt.showEditors = !qt.showEditors;
      var box = $id('qtEditors');
      if (box) box.hidden = !qt.showEditors;
      this.setAttribute('aria-expanded', qt.showEditors ? 'true' : 'false');
      this.textContent = qt.showEditors ? t('qtModifyHide') : t('qtModify');
    });

    Array.prototype.forEach.call(card.querySelectorAll('.qt-chips'), function (box) {
      box.addEventListener('click', function (e) {
        var b = e.target.closest('button[data-v]'); if (!b) return;
        var k = box.getAttribute('data-k'), v = b.getAttribute('data-v');
        if (k === 'date' && v === 'other') {
          // The date box lives inside the (collapsed) editors: open them so the tap leads somewhere.
          qt.showEditors = true; var box0 = $id('qtEditors'); if (box0) box0.hidden = false;
          var mod0 = $id('qtModify'); if (mod0) { mod0.setAttribute('aria-expanded', 'true'); mod0.textContent = t('qtModifyHide'); }
          var row = $id('qtDateOther'); if (row) { row.hidden = false; var inp = $id('qtDateIn'); if (inp) { try { inp.showPicker(); } catch (e2) {} inp.focus(); } }
          Array.prototype.forEach.call(box.querySelectorAll('button'), function (x) { x.classList.toggle('on', x === b); });
          return;
        }
        Array.prototype.forEach.call(box.querySelectorAll('button'), function (x) { x.classList.toggle('on', x === b); });
        qt[k] = k === 'seats' ? (parseInt(v, 10) || 1) : v;
        if (k === 'gender') qt.genderAuto = false;   // ot1: the passenger's own choice wins over the AI's guess
        replan();
      });
    });
    var din = $id('qtDateIn');
    if (din) din.addEventListener('change', function () { if (this.value) { qt.date = this.value; replan(); } });
    var sel = $id('qtBoardSel');
    if (sel) sel.addEventListener('change', function () { qt.boarding = this.value; replan(); });
    var ag = $id('qtAgentIn');
    if (ag) ag.addEventListener('input', function () { qt.agentCode = this.value.trim().toUpperCase(); });
    $id('qtConfirm').addEventListener('click', confirmSale);
  }

  /* ---- the ONE tap -------------------------------------------------------- */
  function confirmSale() {
    if (qt.busy) return;
    var p = qt.plan;
    if (!p) { qt.submitAfterPlan = true; plan(); return; }
    if (!valid(false)) return;
    qt.busy = true;
    clearTimeout(qt.timer); qt.req++;          // nothing may re-plan alongside the sale (session regeneration)
    var b0 = $id('qtConfirm'); if (b0) { b0.disabled = true; b0.textContent = t('qtIssuing'); }
    var a = (qt.personal && qt.personal.applied) || {};
    var payload = {
      action: 'customer_sell', name: qt.name, phone: qt.phone, country: qtCountry(), gender: qt.gender, agentCode: qt.agentCode, prefer: qt.prefer,
      // pinned to the card: the plan's own day, direction, pickup and party
      seats: p.seatCount, direction: p.direction, boarding: stopValue(p.boarding), date: p.date,
      expect: { date: p.date, direction: p.direction, boardingCode: p.boardingCode, seats: p.seatCount, total: (p.fare || {}).total }
    };
    if (a.boarding || a.seats || a.direction) {
      // what the assistant pre-filled, so the outcome loop can score it
      payload.bot = { boarding: a.boarding ? stopValue(p.boarding) : '', direction: a.direction ? p.direction : '', seats: a.seats ? p.seatCount : 0 };
    }
    shgApi.post('/quick-ticket.php', payload)
      .then(function (d) {
        var b = d && d.customer ? bookingFromServer(d.customer, qt.phone) : null;
        if (b) {
          b.ownBrowser = true;   // api/quick-ticket.php remembered this PNR for this browser's session
          var at = -1;
          for (var i = 0; i < DB.bookings.length; i++) { if (DB.bookings[i] && DB.bookings[i].id === b.id) { at = i; break; } }
          if (at >= 0) DB.bookings[at] = Object.assign({}, DB.bookings[at], b); else DB.bookings.unshift(b);
          persist('bookings');
        }
        if (d && d.user && typeof setUser === 'function') {
          try {
            setUser({ phone: d.user.phone || qt.phone, name: d.user.name || qt.name, role: d.user.role || 'customer',
                      points: d.user.points || 0, tier: d.user.tier || 'Silver', at: Date.now(), srvAt: Date.now() });
            if (typeof ensureUser === 'function') ensureUser(qt.phone);
            if (typeof adoptAccountLang === 'function') adoptAccountLang(d.user);
          } catch (e2) {}
          // The sale signed them in: the card now greets them by name (no reload needed).
          me = { phone: d.user.phone || qt.phone, name: d.user.name || qt.name };
          try { showIdentity(); } catch (e4) {}
        }
        // Free undo window for a mistaken tap (rendered on the ticket screen).
        try {
          if (d && d.undoMin > 0) sessionStorage.setItem('shg_qt_undo', JSON.stringify({ pnr: d.pnr, until: Date.now() + d.undoMin * 60000 }));
          else sessionStorage.removeItem('shg_qt_undo');
        } catch (e3) {}
        // Next-ticket button on the ticket screen + a clean next passenger (07-checkout.js)
        try {
          var jr = (d.route || '').split(/\s*\u2192\s*/);
          window.SHG_JUST_BOOKED = { pnr: d.pnr, at: Date.now(), from: jr[0] || '', to: jr[1] || '', date: d.date || '', agent: !!qt.agentCode };
          if (typeof shgNextPassengerReset === 'function') shgNextPassengerReset();
        } catch (e5) {}
        toast(tf('qtDone', { s: ((d && d.elapsedMs) ? d.elapsedMs / 1000 : 0).toFixed(1) }));
        // Agent code + WhatsApp outcome, said once each.
        if (d && d.agent) setTimeout(function () { toast(d.agent.applied ? tf('qtAgentOk', { code: d.agent.label }) : t('qtAgentNo')); }, 1800);
        if (d && d.whatsapp && d.whatsapp.sent) setTimeout(function () { toast(tf('qtWaSent', { to: d.whatsapp.to || '' })); }, 3400);
        if (line) line.value = '';
        qt.text = ''; qt.parsed = null; renderUnderstood(null);
        var card = $id('qtPlanCard'); if (card) card.hidden = true;
        qt.plan = null;
        location.hash = '#/ticket/' + encodeURIComponent(d.pnr);
      })
      .catch(function (e) {
        var f = e && e.fields;
        // app1 A3: pay-at-boarding one-tap ticket - the WhatsApp code first (26-codotp.js), then the same tap
        if (window.ShgCodOtp && ShgCodOtp.handle(e, function () { qt.busy = false; confirmSale(); })) { qt.busy = false; renderPlan(); return; }
        if (f && f.code === 'plan_changed' && f.plan) {
          qt.plan = f.plan; qt.personal = f.plan.personal || qt.personal;
          renderPlan(t('qtChanged'));
        } else {
          renderPlan((e && e.message) || t('qtErr'));
        }
        var b1 = $id('qtConfirm'); if (b1) b1.disabled = false;
      })
      .then(function () { qt.busy = false; });
  }

  /* ---- free undo on the ticket screen --------------------------------- */
  function undoRecord() {
    try { var r = JSON.parse(sessionStorage.getItem('shg_qt_undo') || 'null'); return (r && r.pnr && r.until > Date.now()) ? r : null; } catch (e) { return null; }
  }
  function mountUndo() {
    var r = undoRecord(), m = /^#\/ticket\/(.+)$/.exec(location.hash || '');
    if (!r || !m) return;
    var pnr = decodeURIComponent(m[1]);
    if (pnr !== r.pnr) return;
    var body = $id('statusBody');
    if (!body || $id('qtUndo')) return;
    var box = document.createElement('div'); box.className = 'qt-undo'; box.id = 'qtUndo';
    body.insertBefore(box, body.firstChild);
    var doUndo = function () {
      var b = $id('qtUndoBtn'); if (b) b.disabled = true;
      shgApi.post('/quick-ticket.php', { action: 'customer_undo', pnr: r.pnr }).then(function () {
        try { sessionStorage.removeItem('shg_qt_undo'); } catch (e) {}
        for (var i = 0; i < DB.bookings.length; i++) { if (DB.bookings[i] && DB.bookings[i].id === r.pnr) DB.bookings[i].status = 'cancelled'; }
        persist('bookings');
        box.remove();
        toast(t('qtUndone'));
        location.hash = '#/';
      }).catch(function (e) { toast((e && e.message) || t('qtErr')); var b2 = $id('qtUndoBtn'); if (b2) b2.disabled = false; });
    };
    var tick = function () {
      if (!document.body.contains(box)) return false;
      var left = Math.max(0, r.until - Date.now());
      if (!left) { box.remove(); return false; }
      var mm = Math.floor(left / 60000), ss = Math.floor((left % 60000) / 1000);
      var btnEl = $id('qtUndoBtn');
      if (!btnEl) {
        box.innerHTML = '<span id="qtUndoTxt"></span><button type="button" class="btn" id="qtUndoBtn">' + esc(t('qtUndoBtn')) + '</button>';
        $id('qtUndoBtn').addEventListener('click', doUndo);
      }
      $id('qtUndoTxt').textContent = tf('qtUndoQ', { m: mm + ':' + (ss < 10 ? '0' : '') + ss });
      return true;
    };
    tick();
    /* 10 Oct 2026 (perf): a hidden tab skips the text redraw (the time left
       is read from the clock, so the first tick back is right again), but
       the deadline is still kept: once the undo window closes the button
       goes, so nobody comes back to an Undo the server will refuse. */
    var iv = setInterval(function () {
      if (document.hidden) { if (Date.now() >= r.until) { box.remove(); clearInterval(iv); } return; }
      if (!tick()) clearInterval(iv);
    }, 1000);
  }
  window.addEventListener('hashchange', function () {
    var h = location.hash || '#/';
    if (h.indexOf('#/ticket/') === 0) {
      setTimeout(mountUndo, 60); setTimeout(mountUndo, 800);
    } else {
      var stale = $id('qtUndo'); if (stale) stale.remove();     // the ticket view keeps its DOM when hidden
      // Back on the home after a sale or an undo: the card plans itself again.
      if (h === '#/' && !qt.plan && !qt.busy && !qt.off) plan();
    }
  });
  setTimeout(mountUndo, 300);

  /* ---- wiring ------------------------------------------------------------- */
  form.addEventListener('submit', function (e) {
    e.preventDefault();
    if (qt.off) { if (valid(false)) whatsappFallback(); return; }
    confirmSale();                                   // Enter in a box = the one tap
  });
  /* 🎤 Voice (12 Sep 2026): Chrome Android + iOS 14.5+ expose SpeechRecognition.
     The transcript is dropped into the SAME smart line and dispatched as input,
     so the parser, the plan and Enter-to-confirm work exactly as when typed.
     Language follows the app's own language switch. No browser support = no
     button, nothing else changes. */
  (function () {
    var mic = $id('qtMic'), wrap = $id('qtLineWrap');
    var SR = window.SpeechRecognition || window.webkitSpeechRecognition;
    if (!mic || !line || !SR || line.hidden) return;
    mic.hidden = false; if (wrap) wrap.classList.add('has-mic');
    var rec = null, hush = null, cap = null;

    /* 24 Sep 2026 (owner: "understand different speaking styles … short or
       incomplete sentences"). The single biggest accuracy problem here was
       not the parser — it was that this ran in the default one-shot mode.
       Android ends recognition at the FIRST pause, and a booking is spoken
       with pauses in it: "Ram Bahadur … nau aath saat … dui sit … bholi".
       Everything after the first gap was simply never heard, and the desk
       blamed the parser for a line it was never given.

       continuous:true keeps the session open across those gaps; a 2.2s
       hush timer after the last FINAL result closes it so nobody has to
       find the stop button, and a 20s cap means a phone left face-down in
       a pocket cannot hold the microphone open. */
    function stopSoon(ms) {
      clearTimeout(hush);
      hush = setTimeout(function () { try { if (rec) rec.stop(); } catch (e) {} }, ms);
    }
    function done() {
      clearTimeout(hush); clearTimeout(cap);
      mic.classList.remove('listening');
      mic.setAttribute('aria-pressed', 'false');
      rec = null;
    }

    mic.addEventListener('click', function () {
      if (rec) { try { rec.stop(); } catch (e) {} return; }
      try {
        rec = new SR();
        var map = { en: 'en-IN', hi: 'hi-IN', ne: 'ne-NP', gu: 'gu-IN' };
        rec.lang = map[typeof LANG === 'string' ? LANG : 'ne'] || 'en-IN';
        rec.interimResults = true; rec.maxAlternatives = 1;
        try { rec.continuous = true; } catch (e) { /* older engines ignore it */ }
        mic.classList.add('listening');
        mic.setAttribute('aria-pressed', 'true');
        try { if (window.SHGFeel) window.SHGFeel.fire('select'); } catch (e) {}

        rec.onresult = function (ev) {
          var out = '', final = false;
          for (var i = 0; i < ev.results.length; i++) {
            out += ev.results[i][0].transcript;
            if (ev.results[i].isFinal) final = true;
          }
          line.value = out;
          line.dispatchEvent(new Event('input', { bubbles: true }));
          /* A pause AFTER something was actually heard ends the turn; while
             the speaker is still mid-phrase the timer keeps being pushed
             out, which is what lets a sentence with gaps arrive whole. */
          if (final) stopSoon(2200);
        };
        rec.onspeechend = function () { stopSoon(1200); };
        rec.onend = function () {
          done();
          try { if (window.SHGFeel) window.SHGFeel.fire('tap'); } catch (e) {}
        };
        rec.onerror = function (ev) {
          var why = ev && ev.error;
          done();
          /* "aborted" is the user tapping stop — not a failure to report.
             A refused microphone needs its own sentence, because telling
             somebody to "speak again" when the browser has blocked the mic
             is the most frustrating message the app could give. */
          if (why === 'aborted') return;
          if (why === 'not-allowed' || why === 'service-not-allowed') {
            toast('🎤 ' + t('qtMicErr'));
            return;
          }
          toast(t('qtMicErr'));
          try { if (window.SHGFeel) window.SHGFeel.fire('error'); } catch (e) {}
        };
        rec.start();
        cap = setTimeout(function () { try { if (rec) rec.stop(); } catch (e) {} }, 20000);
      } catch (e) { done(); }
    });
  })();
  if (line) {
    // The smart line is read on every pause; Enter = confirm (after it is read).
    line.addEventListener('input', function () {
      err('');
      qt.text = this.value.trim();
      replan(qt.text === '' ? 200 : 650);
    });
    line.addEventListener('keydown', function (e) {
      if (e.key !== 'Enter') return;
      e.preventDefault();
      qt.text = this.value.trim();
      clearTimeout(qt.timer);
      if (qt.off) { if (valid(false)) whatsappFallback(); return; }
      qt.submitAfterPlan = true;
      plan();
    });
  }
  ['qtName', 'qtPhone'].forEach(function (i) { var el = $id(i); if (el) el.addEventListener('input', function () { err(''); }); });
  /* ot1: typing the name lets the AI pick ♂/♀ (and the seat that goes with it) - one quiet re-plan */
  (function () { var nm = $id('qtName'); if (!nm) return;
    nm.addEventListener('input', function () {
      if (qt.gender && !qt.genderAuto) return;
      if (qt.genderAuto) { qt.gender = ''; qt.genderAuto = false; }
      if (String(nm.value || '').trim().length >= 2) replan(700);
    }); })();

  /* Auto-plan for everyone, a moment after boot: the card sits right under
     the hero and must already read "tomorrow · S Hari Parking · 1 · ₹2,000"
     when the passenger reaches it — a signed-in passenger at once, a
     first-time visitor after the boot work has settled. (The plan call is
     read-only and cheap; its bucket is sized for shared carrier NATs.) */
  var started = false;
  function start() { if (started) return; started = true; plan(); }
  if (me) {
    start();
  } else if (typeof requestIdleCallback === 'function') {
    requestIdleCallback(start, { timeout: 1200 });
  } else {
    setTimeout(start, 400);
  }
}
/* The office WhatsApp the Quick Ticket request goes to: the first admin-set
   WhatsApp number on the contact strip, else the Get Help card's number. */
function quickTicketNumber() {
  try {
    var live = contactNumbers().filter(function (n) { return n.wa && n.show && digits(n.num).length >= 7; });
    if (live.length) return digits(live[0].num);
  } catch (e) {}
  var help = document.querySelector('.ha-help[data-wa]');
  var m = help && String(help.getAttribute('data-wa') || '').match(/wa\.me\/(\d+)/);
  /* last resort: the head office WhatsApp from the site facts (Admin -> Company details) */
  return m ? m[1] : String(fact('head.wa', digits(CONFIG.phone))).replace(/\D/g, '');
}

function onlinePct() {
  const pct = CONFIG.cabinPricing && CONFIG.cabinPricing.onlineDiscountPct;
  /* `|| 5` would turn a deliberate 0% into 5% and advertise a discount the
     server will not honour, so only a missing/invalid value falls back. */
  return (typeof pct === 'number' && pct >= 0 && pct < 100) ? pct : 5;
}
function onlinePP(base) {
  return Math.round(base * (1 - onlinePct() / 100));
}

/* The live strip inside the search card. */
function renderFareLive() {
  const box = $('#fareLive'); if (!box) return;
  const fromEl = $('#fromSel'), toEl = $('#toSel');
  if (!fromEl || !toEl) return;
  const from = fromEl.value, to = toEl.value;
  if (!from || !to || from === to) { box.classList.remove('on'); return; }

  const goingOut = isNepalPoint(to);
  /* The picked pickup's own fare (Admin -> Routes, 1 Oct 2026) — the price
     the checkout will charge for THAT town; else the direction default. */
  const ownFare = locationFare(goingOut ? from : to, goingOut ? 'go' : 'back');
  const base = ownFare > 0 ? ownFare : sharingBasePP(to);
  const now  = ownFare > 0 ? ownFare : onlinePP(base);
  const save = base - now;
  /* How many buses actually serve this pair. Exact from/to equality alone
     showed "0 बस" for Baroda / S Hari Parking / Nana Chiloda / Mehsana — genuine
     pickups of the one daily run whose from is Surat — so a mid-route town
     also counts when its townKeyJS matches one of the route's boarding
     stops (going) / drop stops (coming). Pure local data, no network. */
  const townK = townKeyJS(goingOut ? from : to);
  const nBuses = (DB.routes || []).filter(r => {
    if (!r || !r.active) return false;
    if (r.from === from && r.to === to) return true;
    if (goingOut) {
      return isNepalPoint(r.to) && !isNepalPoint(r.from)
        && (r.boarding || []).some(s => townKeyJS(s) === townK);
    }
    return isNepalPoint(r.from) && !isNepalPoint(r.to)
      && (r.drop || []).some(s => townKeyJS(s) === townK);
  }).length;

  box.innerHTML =
      '<span class="fl-dir">' + esc(from) + ' → ' + esc(to) + '</span>'
    + '<span class="fl-buses' + (nBuses ? '' : ' none') + '"><svg class="ic" aria-hidden="true"><use href="#i-bus"/></svg> ' + (nBuses === 1 ? t('flBus1') : tf('flBusN', { n: nBuses })) + '</span>'
    + '<span style="flex:1"></span>'
    + '<span><span class="fl-lbl">' + t('flPerPerson') + '</span><br>'
    + '<span class="fl-amt">' + inr(now) + '</span> '
    + (save > 0 ? '<span class="fl-was">' + inr(base) + '</span>' : '')
    + '<br><span class="fl-npr">' + nprEst(now) + '</span></span>'
    + (save > 0
        ? '<span class="fl-save"><b class="fl-off">' + tf('offPill', { pct: onlinePct() }) + '</b>'
          + tf('flSave', { a: inr(save) }) + '</span>'
        : '');
  box.classList.add('on');
}

/* The two fare-structure tables under the board. Sharing is priced per
   person by direction; private is priced per cabin, so the two tables are
   genuinely different shapes rather than one table with a flag. */
function renderPricingCards() {
  const box = $('#pricingCards'); if (!box) return;
  const pct  = onlinePct();
  const d    = sharingDir();
  const priv = (CONFIG.cabinPricing && CONFIG.cabinPricing.private) || {};
  /* 9 Oct 2026 (site facts): each direction quotes the RANGE its pickups /
     drops really pay (fareRangeJS = the server's fare board), not the one
     direction default - most pickups pay more than the default, the old
     card under-quoted them. */
  const goR = fareRangeJS('go'), backR = fareRangeJS('back');
  const rangeTxt = (r, f) => r.min === r.max ? inr(f(r.min)) : inr(f(r.min)) + '–' + inr(f(r.max));

  const shareRow = (label, r) =>
    '<tr><td>' + esc(label) + '</td><td>' + rangeTxt(r, x => x) + '</td>'
    + '<td class="online-col">' + rangeTxt(r, onlinePP) + '</td>'
    + '<td>' + nprEst(onlinePP(r.min)) + (r.max > r.min ? '+' : '') + '</td></tr>';

  const privRow = (p, note) => p ? '<tr><td>' + esc(p.label) + '</td><td>' + p.capacity + '</td>'
    + '<td>' + inr(p.offline) + '</td><td class="online-col">' + inr(p.online) + '</td>'
    + '<td>' + esc(note) + '</td></tr>' : '';

  box.innerHTML =
      '<div class="pricing-card sharing reveal">'
    +   '<div class="pc-head"><span class="pc-ico">🤝</span>'
    +     '<div><h3>' + t('pcShareT') + '</h3><small>' + t('pcShareS') + '</small></div></div>'
    +   '<table><thead><tr><th>' + t('pcDir') + '</th><th>' + t('pcCounter') + '</th>'
    +     '<th>' + tf('pcOnline', { pct: pct }) + '</th><th>NPR</th></tr></thead><tbody>'
    +     shareRow(t('fbGoing'),  goR)
    +     shareRow(t('fbComing'), backR)
    +   '</tbody></table>'
    +   '<p style="font-size:12px;color:var(--muted);margin:10px 2px 0">' + esc(tf('pcShareNote', factVars())) + '</p>'
    + '</div>'
    + '<div class="pricing-card private reveal d1">'
    +   '<div class="pc-head"><span class="pc-ico">🔒</span>'
    +     '<div><h3>' + t('pcPrivT') + '</h3><small>' + t('pcPrivS') + '</small></div></div>'
    +   '<table><thead><tr><th>' + t('pcCabin') + '</th><th>' + t('pcCap') + '</th>'
    +     '<th>' + t('pcCounter') + '</th><th>' + tf('pcOnline', { pct: pct }) + '</th><th>' + t('pcNote') + '</th></tr></thead><tbody>'
    +     privRow(priv.single_1pax, t('pcSolo'))
    +     privRow(priv.double_2pax, t('pcCouple'))
    +   '</tbody></table>'
    + '</div>';

  /* D3-03 (8 Oct 2026): the "Choose your travel style" card quotes the real
     lowest per-pickup sharing fare, never a typed price; no fare known = no
     price line at all. 9 Oct 2026: from the fare board (fareRangeJS), which
     also counts the rows that pay the direction default. */
  try {
    const low = Math.min(goR.min || 0, backR.min || 0) || Math.max(goR.min || 0, backR.min || 0);
    const sp = $('#styleSharePrice'), sf = $('#styleShareFrom');
    if (sp && sf) {
      if (low > 0) { sf.textContent = inr(low); sp.hidden = false; }
      else sp.hidden = true;
    }
  } catch (e) {}

  /* The "you save" headline, from the biggest real saving on the page rather
     than a number typed in once and never revisited. */
  const line = $('#pricingSaveLine');
  if (line) {
    const best = Math.max(
      d.toNepal - onlinePP(d.toNepal),
      d.toIndia - onlinePP(d.toIndia),
      (priv.double_2pax ? priv.double_2pax.offline - priv.double_2pax.online : 0)
    );
    // Flat pricing (no online discount): there is nothing to advertise, so the
    // "you save" headline is hidden rather than showing "saves up to ₹0".
    if (best > 0) { line.textContent = tf('pcSaveLine', { a: inr(best) }); line.hidden = false; }
    else { line.textContent = ''; line.hidden = true; }
  }

  /* 29 Sep 2026: both cards above are written with class="reveal", which is
     opacity:0 until the IntersectionObserver adds .in. A redraw replaces the
     old (already-revealed) nodes with fresh invisible ones, so whoever fired
     the redraw has to hand them back to the observer. Boot happens to call
     observeReveals() later; the admin fare-save path (13-admin-routes.js)
     does not, so saving a fare made both pricing cards VANISH until reload.
     renderResults() has always done this for its own cards — same rule. */
  if (typeof observeReveals === 'function') observeReveals();
}

/* Only advertise a town a bus actually calls at.
   CONFIG.mainPoints is the operator's wish-list of towns; the routes are
   what the fleet really does. Those two drifted — the board was quoting a
   per-person fare for towns that appear on no route as a city, a boarding
   point or a drop, so a passenger could tap a price for a stop the coach
   never makes. A quoted fare has to correspond to a seat someone can
   actually board, so the board is now built from the routes.

   Add the stop in Admin -> Routes (with a real time) and the town comes
   back on its own; nothing here needs editing. If a mismatch ever empties
   a side completely, fall back to the configured list rather than render a
   blank card. */
function servedPoints(points) {
  /* The operator's CONFIG.mainPoints (Admin -> Settings -> Main points) is
     the DECLARED list of boarding/drop towns, and it is authoritative — the
     owner confirmed all four Gujarat points (Surat, Vadodara, Ahmedabad,
     Mehsana) are real pickups. An earlier build filtered this list against
     the per-route stop text and hid a town whose boarding TIME had not been
     entered yet; that dropped genuine pickups off the board. The fare is by
     direction, not by stop, so every declared main point is bookable and
     priced correctly whether or not its pickup time is filled in — that time
     is an operational detail set per route in Admin, not a reason to hide the
     town from the price board. */
  return Array.isArray(points) ? points : [];
}

/* The full board under the search card. */
function renderFareBoard() {
  const box = $('#fareBoard'); if (!box) return;
  const mp   = CONFIG.mainPoints || { india: [], nepal: [] };
  const d    = sharingDir();
  const hub  = (mp.nepal || ['Rupaidiha'])[0];
  const pct  = onlinePct();

  /* Use the shared pickup-time lookup (rebuildPickupTimes) to show
     "Baroda · 5:00 PM" instead of just "Baroda" on each fare row. */
  var pointWithTime = function (p) {
    var tm = pickupTimeFor(p);
    return tm ? p + ' · ' + fmt12h(tm) : p;
  };

  /* One direction card: the headline per-person price, then one row per
     Gujarat stop with ITS price. priceOf (1 Oct 2026): each pickup / drop may
     carry its own fare from Admin -> Routes; the headline then reads "from"
     the cheapest row. 9 Oct 2026: rows are {from, to, label, town} so the
     RETURN card lists every Gujarat drop with its own fare (it used to show
     one "Rupaidiha → Surat" row at the flat return default, while the
     checkout charged per drop). */
  const card = (cls, flagFrom, flagTo, title, rows, base, priceOf) => {
    const rowPrice = (r) => { const f = priceOf ? priceOf(r.town) : 0; return f > 0 ? f : onlinePP(base); };
    const prices = rows.map(rowPrice);
    const now = prices.length ? Math.min.apply(null, prices) : onlinePP(base);
    const varies = prices.some(v => v !== now);
    return '<div class="fb-dir ' + cls + '">'
      + '<div class="fb-dir-t"><b>' + flagFrom + ' ' + esc(title) + ' ' + flagTo + '</b>'
      + '<span class="fb-price"><span class="p">' + (varies ? '<small>' + esc(t('fbFrom')) + '</small> ' : '') + inr(now) + '</span>'
      + (!varies && base > now ? '<span class="w">' + inr(base) + '</span>' : '')
      + '<span class="n">' + nprEst(now) + ' · ' + t('fbPerPerson') + '</span></span></div>'
      + rows.map((r, i) => '<button type="button" class="fb-row" data-fb-from="' + esc(r.from) + '" data-fb-to="' + esc(r.to) + '">'
          + '<span class="c">' + esc(r.label) + '</span>'
          /* price over its NPR estimate (two tidy lines on a phone instead of a mid-number wrap) */
          + '<span class="k" style="text-align:right;white-space:nowrap">' + inr(prices[i])
          + '<small style="display:block;font-weight:600;opacity:.75;font-size:.86em">' + nprEst(prices[i]) + '</small></span></button>').join('')
      + '</div>';
  };
  const goRows = servedPoints(gujaratTownsFor('go')).map(p => ({ from: p, to: hub, town: p, label: pointWithTime(p) + ' → ' + hub }));
  /* Return: Rupaidiha → every Gujarat drop (no times: drop times are not
     published, and the pickup lookup would print the OUTBOUND time). */
  const backRows = servedPoints(gujaratTownsFor('back')).map(p => ({ from: hub, to: p, town: p, label: hub + ' → ' + p }));

  box.innerHTML =
      '<div class="fb-head"><h3>💰 ' + t('fbTitle') + '</h3><small>' + t('fbSub') + '</small>'
    + (pct > 0 ? '<span class="fb-off">' + tf('offPill', { pct: pct }) + '</span>' : '') + '</div>'
    + '<p class="fb-sub">' + esc(tf('fbLead', Object.assign({ pct: pct }, factVars()))) + '</p>'
    + '<div class="fb-dirs">'
    + card('go',   '🇮🇳', '🇳🇵', t('fbGoing'),  goRows,   d.toNepal, p => locationFare(p, 'go'))
    + card('back', '🇳🇵', '🇮🇳', t('fbComing'), backRows, d.toIndia, p => locationFare(p, 'back'))
    + '</div>'
    + '<div class="fb-foot"><span class="fb-chip">🤝 ' + t('fbSharing') + '</span>'
    + '<span>' + t('fbNote') + '</span></div>';

  /* Tapping a row is the shortest path from "what does it cost" to "book it":
     it pre-fills the search with that pair where a bus actually runs, and
     otherwise falls back to the served hub on the same side rather than
     leaving a dropdown on a city with no departures. */
  box.onclick = (e) => {
    const row = e.target.closest('[data-fb-from]'); if (!row) return;
    const want = { from: row.getAttribute('data-fb-from'), to: row.getAttribute('data-fb-to') };
    const has  = (sel, v) => $$('option', $(sel)).some(o => o.value === v);
    const pick = (sel, v, fallbackNepal) => {
      const el = $(sel); if (!el) return;
      if (has(sel, v)) { el.value = v; return; }
      /* No bus is listed from this town yet — fall back to the hub on the
         same side of the border so the search still returns something. */
      const alt = fallbackNepal ? SHG_NEP_HUB : (((CONFIG.mainPoints || {}).india || [])[0] || '');
      if (has(sel, alt)) el.value = alt;
    };
    pick('#fromSel', want.from, isNepalPoint(want.from));
    pick('#toSel',   want.to,   isNepalPoint(want.to));
    renderFareLive();
    const anchor = document.getElementById('search-anchor');
    if (anchor) anchor.scrollIntoView({ behavior: 'smooth', block: 'start' });
  };
}
function setTripType(type) {
  /* Round trip gate (17 Sep 2026): the engine books ONE leg per ticket, so
     until the office switches round_trip_on on (CONFIG.roundTripOn) a round
     trip is not selectable — the return is sold as its own ticket from the
     confirmed ticket's "Book return journey" button. */
  if (type === 'round' && !(typeof CONFIG !== 'undefined' && CONFIG.roundTripOn)) {
    type = 'one';
    try { toast(t('roundOffNote')); } catch (e) {}
  }
  Flow.tripType = type;
  $('#tripOne').classList.toggle('on', type === 'one');
  $('#tripRound').classList.toggle('on', type === 'round');
  $('#retField').classList.toggle('hide', type !== 'round');
  $('#searchForm').classList.toggle('round', type === 'round');
}
$('#tripOne').addEventListener('click', () => setTripType('one'));
$('#tripRound').addEventListener('click', () => setTripType('round'));
/* Hide the pill (and show the one-line note in its place) while the gate is
   off; when it is on the search card is exactly as before. */
(function gateRoundTrip() {
  const on = !!(typeof CONFIG !== 'undefined' && CONFIG.roundTripOn);
  const pill = $('#tripRound'), note = $('#roundOffNote');
  if (pill) { pill.classList.toggle('hide', !on); pill.disabled = !on; pill.setAttribute('aria-disabled', on ? 'false' : 'true'); }
  if (note) note.classList.toggle('hide', on);
  if (!on && Flow.tripType === 'round') setTripType('one');
})();
/* Repricing on every From/To change is what makes the fare feel "automatic" —
   the passenger never has to press Search to find out what it costs. */
['#fromSel', '#toSel'].forEach(sel => {
  const el = $(sel);
  if (el) el.addEventListener('change', renderFareLive);
});
$('#dateInput').addEventListener('change', () => {
  const ri = $('#retInput');
  ri.min = $('#dateInput').value || todayISO();
  if (ri.value && ri.value < ri.min) ri.value = ri.min;
  markDateChip();
});

/* ================================================================
   V6 §"fewest possible clicks" — 30-day quick-date strip (Round 3).
   The passenger sees a DATE first. A horizontal scroll-snap strip of
   30 tap targets removes the calendar entirely for the common case
   (any journey inside the sellable window). Renders into
   #dateStrip30 when present (Builder VIS's new container), with a
   graceful fallback to the legacy #dateChips container so old markup
   still works. The strip drives the same #dateInput the calendar
   does — nothing downstream changes.
================================================================ */
/* Your next journey — one card at the top of home for a signed-in
   traveller with an upcoming confirmed ticket.

   It links to #/trip/<PNR>; it does NOT restate the journey. The trip
   companion there already has the phase timeline, live ETA and stop rail,
   and a second copy of that on home would be two views of one trip drifting
   apart. Hidden entirely for anonymous visitors, so the marketing home page
   is unchanged for them. */
function renderNextTrip() {
  const box = document.getElementById('nextTripBox');
  if (!box) return;

  const phone = (typeof USER !== 'undefined' && USER) ? USER.phone : '';
  if (!phone) { box.hidden = true; box.innerHTML = ''; return; }

  const today = new Date(Date.now() + 19800000).toISOString().slice(0, 10);   // pro1: India's date
  /* bank1 (30 Nov 2026): money still due on one of my bookings = one pay card on top (b.pay from
     my-bookings, the same box My Tickets shows); display only, the office verifies. */
  const dueBk = (DB.bookings || []).find(b => b && b.pay && (b.pay.state === 'due' || b.pay.state === 'rejected')
                 && (digits(b.contact && b.contact.phone) === phone || b.acct === phone) && (b.date || '') >= today);
  const dueHtml = (dueBk && typeof window.myPayBox === 'function')
    ? '<div class="next-trip" style="display:block"><span class="nt-when">💳 ' + esc(dueBk.id) + '</span>' + window.myPayBox(dueBk) + '</div>'
    : '';
  const next = (DB.bookings || [])
    .filter(b => b && b.status === 'confirmed' && (typeof tripOpen === 'function' ? tripOpen(b) : (b.date || '') >= today)
                 && (digits(b.contact && b.contact.phone) === phone || b.acct === phone))
    .sort((a, b) => String(a.date).localeCompare(String(b.date)))[0];

  if (!next) { box.innerHTML = dueHtml; box.hidden = !dueHtml; return; }

  const r    = routeById(next.routeId) || {};
  const days = Math.round((new Date(next.date + 'T00:00:00') - new Date(today + 'T00:00:00')) / 86400000);
  const when = days < 0 ? t('ntOnWay') : days === 0 ? t('ntToday') : (days === 1 ? t('ntTomorrow') : tf('ntInDays', { n: days }));

  box.innerHTML = dueHtml +
    '<a class="next-trip" href="#/trip/' + esc(next.id) + '">'
    + '<span class="nt-when">' + esc(when) + '</span>'
    + '<span class="nt-route"><b>' + esc(r.from || '') + '</b> → <b>' + esc(r.to || '') + '</b></span>'
    + '<span class="nt-meta">' + esc(fmtDate(next.date)) + ' · '
      + esc(t('ntSeat')) + ' ' + esc(seatLabelJoin(next.seats, (routeById(next.routeId) || {}).type, next.bookingType)) + ' · ' + esc(next.id) + '</span>'
    + '<span class="nt-go">' + esc(t('ntOpen')) + ' →</span>'
    + '</a>';
  box.hidden = false;
}
window.renderNextTrip = renderNextTrip;

function renderDateChips() {
  const strip = document.getElementById('dateStrip30') || document.getElementById('dateChips');
  const di = $('#dateInput');
  if (!strip || !di) return;

  /* Same locale map fmtDate() uses, so a chip never disagrees with the
     date printed on the results card two taps later. */
  const loc = LANG === 'hi' ? 'hi-IN' : (LANG === 'ne' ? 'ne-NP' : 'en-IN');
  const fmt = (d, opts) => {
    try { return d.toLocaleDateString(loc, opts); }
    catch (e) { return d.toLocaleDateString('en-IN', opts); }
  };

  /* Strip starts at whichever of today / openFrom is later — the first
     SELLABLE day. Before the inauguration (bookingWindow.openFrom) any
     earlier date is refused by the server. */
  const bw = (typeof CONFIG !== 'undefined' && CONFIG.bookingWindow) || {};
  const openFrom = bw.openFrom || '';
  const today = todayISO();
  const base = (openFrom && openFrom > today) ? openFrom : today;

  /* Sold-out hint — display only, and only from what we already have
     cached. We never fire an extra fetch per date (API contract must not
     change). If the current from/to has a SrvCatalog snap for the ISO and
     every route there reports zero seatsLeft, mark it dim. */
  let fromV = '', toV = '';
  try { fromV = ($('#fromSel') && $('#fromSel').value) || ''; } catch (e) {}
  try { toV   = ($('#toSel')   && $('#toSel').value)   || ''; } catch (e) {}
  const soldOutIso = (iso) => {
    if (!fromV || !toV || typeof SrvCatalog === 'undefined') return false;
    const snap = SrvCatalog.snap(fromV, toV, iso);
    if (!snap || !snap.byCode) return false;
    const codes = Object.keys(snap.byCode);
    if (!codes.length) return false;
    return codes.every(c => (snap.byCode[c].seatsLeft || 0) <= 0);
  };

  const selectedIso = di.value;

  /* D8-09 (8 Oct 2026): nothing to redraw when the language, the first day,
     the route and the sold-out picture are what the strip already shows -
     just move the highlight. */
  const sig = [LANG, base, bw.horizonDays || 30, fromV, toV, (typeof SrvCatalog !== 'undefined' && SrvCatalog.snap) ? (function () {
    try { return Array.from({ length: (bw.horizonDays || 30) }, (_, n) => soldOutIso(addDaysISO(base, n)) ? 1 : 0).join(''); } catch (e) { return ''; }
  })() : ''].join('|');
  if (strip.dataset.sig === sig && strip.children.length) { markDateChip(); shgCentreDateChip(strip); return; }
  strip.dataset.sig = sig;

  strip.innerHTML = Array.from({ length: (bw.horizonDays || 30) }, (_, n) => {
    const iso = addDaysISO(base, n);
    const d   = new Date(iso + 'T00:00:00');
    const isToday = iso === today;
    const isPast  = !!(openFrom && iso < openFrom);
    const isOn    = iso === selectedIso;
    const isSold  = !isPast && soldOutIso(iso);
    const disabled = isPast || isSold;
    const day = fmt(d, { weekday: 'short' });
    const num = fmt(d, { day: 'numeric' });
    const mo  = fmt(d, { month: 'short' });
    const cls = ['d-btn',
      isToday ? 'today' : '',
      isOn ? 'on' : '',
      isPast ? 'past' : '',
      isSold ? 'sold-out' : ''
    ].filter(Boolean).join(' ');
    const dis = disabled ? ' disabled aria-disabled="true"' : '';
    /* Bikram Sambat line — Nepali passengers pick dates in BS ("भदौ १७"),
       so each chip carries the AD date it books plus the BS date it means.
       Out-of-table years return null and the chip stays AD-only. */
    const bs = (typeof nepaliBS === 'function') ? nepaliBS(iso) : null;
    const bsLine = bs
      ? '<span class="d-bs">' + esc(bs.monthName + ' ' + bsDevanagari(bs.d)) + '</span>'
      : '';
    return '<button type="button" class="' + cls + '" data-iso="' + iso + '"' + dis
      + (bs ? ' title="' + esc(nepaliBSWithDay(iso)) + ' · ' + iso + '"' : '') + '>'
      + '<span class="d-day">' + esc(day) + '</span>'
      + '<span class="d-num">' + esc(num) + '</span>'
      + '<span class="d-mo">'  + esc(mo)  + '</span>'
      + bsLine
      + '</button>';
  }).join('');

  markDateChip();
  shgCentreDateChip(strip);
}
/* Keep the chosen day in view - after the next paint, by setting the strip's
   own scrollLeft (D8-09). scrollIntoView() here forced a full-document style
   + layout in the middle of the boot task and could also scroll the PAGE;
   today's chip (index 0) needs no scroll at all. */
function shgCentreDateChip(strip) {
  const target = strip.querySelector('.d-btn.on');
  const idx = target ? Array.prototype.indexOf.call(strip.children, target) : 0;
  if (idx <= 0) return;
  const run = () => { try { const tr = target.getBoundingClientRect(), sr = strip.getBoundingClientRect(); strip.scrollLeft += (tr.left + tr.width / 2) - (sr.left + sr.width / 2); } catch (e) {} };
  if (typeof requestAnimationFrame === 'function') requestAnimationFrame(() => requestAnimationFrame(run)); else setTimeout(run, 0);
}
/* Highlight whichever chip matches the field — including after the
   passenger picks a date from the calendar instead. Works for both the
   30-day strip and the legacy 3-chip container. */
function markDateChip() {
  const di = $('#dateInput'); if (!di) return;
  const strip = document.getElementById('dateStrip30') || document.getElementById('dateChips');
  if (!strip) return;
  strip.querySelectorAll('button').forEach((b) =>
    b.classList.toggle('on', b.getAttribute('data-iso') === di.value)
  );
}
document.addEventListener('click', (e) => {
  const chip = e.target.closest('#dateStrip30 button, #dateChips button'); if (!chip) return;
  /* Past / sold-out days are visible but not sellable — the button carries
     `disabled`/`aria-disabled`, so the browser already blocks the click on
     real button elements, but check explicitly for safety. */
  if (chip.disabled || chip.getAttribute('aria-disabled') === 'true') return;
  const di = $('#dateInput'), ri = $('#retInput');
  di.value = chip.getAttribute('data-iso');
  if (ri) { ri.min = di.value; if (ri.value && ri.value < ri.min) ri.value = ri.min; }
  /* Programmatic `.value =` does NOT fire `change`, so any listener wired
     to #dateInput's change (the return-min sync, markDateChip, downstream
     search flow) would miss a strip tap. Dispatch it explicitly. */
  try { di.dispatchEvent(new Event('change', { bubbles: true })); } catch (_) {}
  markDateChip();
});
/* Passengers stepper on the booking panel (Oct 2026 redesign). Defaults to 1,
   remembered for this tab, capped by the configured seats-per-booking limit.
   It is a hint for the seat screen only: it never holds a seat by itself. */
(function initPaxStepper() {
  const out = $('#paxCount'), minus = $('#paxMinus'), plus = $('#paxPlus');
  if (!out || !minus || !plus) return;
  const cap = () => Math.max(1, Math.min((window.SHG_BOOT && window.SHG_BOOT.staff && window.SHG_BOOT.staff.canSell) ? 20 : 10, parseInt(CONFIG.booking.maxSeats, 10) || 6));
  let n = 1;
  try { n = parseInt(sessionStorage.getItem('shg:pax'), 10) || 1; } catch (_) {}
  const paint = () => {
    n = Math.max(1, Math.min(cap(), n));
    out.textContent = String(n);
    minus.disabled = n <= 1;
    plus.disabled = n >= cap();
    Flow.pax = n;
    try { sessionStorage.setItem('shg:pax', String(n)); } catch (_) {}
  };
  minus.addEventListener('click', () => { n--; paint(); });
  plus.addEventListener('click', () => { n++; paint(); });
  paint();
})();
$('#searchForm').addEventListener('submit', (e) => {
  e.preventDefault();
  const paxOut = $('#paxCount');
  Flow.pax = paxOut ? Math.max(1, parseInt(paxOut.textContent, 10) || 1) : 1;
  Flow.from = $('#fromSel').value; Flow.to = $('#toSel').value; Flow.date = $('#dateInput').value;
  Flow.retDate = $('#retInput').value;
  if (!Flow.date) { toast(t('tPickDate')); return; }
  if (Flow.from === Flow.to) { toast(t('tSameCity')); return; }
  saveLastSearch();   // the next visit opens on this run, town and (future) date
  if (Flow.tripType === 'round') {
    if (!Flow.retDate) { toast(t('tPickRetDate')); return; }
    if (Flow.retDate < Flow.date) { Flow.retDate = Flow.date; $('#retInput').value = Flow.date; }
  }
  releaseMyLocks();
  Flow.route = null; Flow.seats = []; Flow.legs = []; Flow.legIndex = 0; Flow.draftId = ''; Flow.fareOverride = 0;
  Flow.autoSkip = true;   // one bookable coach on the board -> straight to its seat map (06-results.js)
  location.hash = '#/results';
  if (location.hash === '#/results') router(); // re-render if hash unchanged
});

/* ================================================================
   [JS] 6b. SEAT LOCKS — session-based hold with countdown.
   A picked seat is locked for CONFIG.booking.seatHoldMinutes so a
   second visitor (another tab / device on the same storage) cannot
   select it. Locks expire on their own.
================================================================ */
function activeLocks() {
  const now = Date.now();
  const live = (DB.locks || []).filter(l => l.expires > now);
  if (live.length !== (DB.locks || []).length) { DB.locks = live; persist('locks'); }
  return live;
}
/* ================================================================
   SERVER SEAT TRUTH — who actually holds which berth.

   Availability used to be computed from DB.bookings / DB.locks, which for
   a guest is nothing but their own browser. Two visitors therefore saw two
   different buses: seats another customer had genuinely bought still looked
   free, and the sale only failed at the last step when /api/book.php hit the
   UNIQUE(schedule_id, seat_no) firewall. This pulls the real occupancy from
   /api/seats.php and overlays it, so the map matches the database.

   Cached per route+date for TTL_MS, de-duplicated while a request is in
   flight, and non-fatal: if the network is down the old local computation
   still runs, so the app keeps working offline.
================================================================ */
const SeatSrv = {
  TTL_MS: 20000,
  _snap: Object.create(null),      // 'r1|2026-08-16|sharing' -> {booked,locked,blocked,staff,female,units,layout,at}
  _inflight: Object.create(null),

  /* Cache key includes bookingMode — sharing and private have different seat
     namespaces AND geometry (sharing = 72 berths in 4+2 rows; private = 30
     berths in 2+1 rows), so they are cached separately and the toggle in
     renderSeats always paints the right layout. Callers that only care about
     occupancy (locked, blocked, female) may omit bookingMode and get the
     'sharing' bucket, which is the superset and thus always contains the
     seat IDs they will ask about. */
  key(routeId, date, bookingMode) {
    return String(routeId) + '|' + String(date) + '|' + (bookingMode || 'sharing');
  },

  /* The cached snapshot, or null when we have never fetched this one.
     A stale snapshot is still returned — showing 20-second-old truth beats
     falling back to this browser's private fiction while the refetch runs. */
  snap(routeId, date, bookingMode) { return this._snap[this.key(routeId, date, bookingMode)] || null; },

  /* Which departure the visitor is looking at: 0 = the daily bus, else the
     schedule id of an extra bus picked on the results board (Bus Calendar,
     5 Sep 2026). A snapshot fetched for another departure is never "fresh". */
  _sid() { return (typeof Flow !== 'undefined' && Flow.scheduleId) ? (parseInt(Flow.scheduleId, 10) || 0) : 0; },

  fresh(routeId, date, bookingMode) {
    const s = this.snap(routeId, date, bookingMode);
    return !!s && (Date.now() - s.at) < this.TTL_MS && (s.sid || 0) === this._sid();
  },

  /* Fetch (or reuse) the snapshot. Resolves true when the occupancy actually
     changed, so the caller only redraws when there is something to redraw —
     that is what keeps renderSeats() from looping on itself. */
  load(routeId, date, force, bookingMode) {
    bookingMode = bookingMode || 'sharing';
    const k = this.key(routeId, date, bookingMode);
    if (!routeId || !date) return Promise.resolve(false);
    if (!force && this.fresh(routeId, date, bookingMode)) return Promise.resolve(false);
    if (this._inflight[k]) return this._inflight[k];

    const prev = this._snap[k];
    const sid = this._sid();
    const body = sid
        ? { routeCode: routeId, date: date, bookingMode: bookingMode, scheduleId: sid }
        : { routeCode: routeId, date: date, bookingMode: bookingMode };
    /* Tell the server which seat version we hold: when nothing changed it
       answers "unchanged" in ~200 bytes instead of re-sending the map. */
    if (prev && prev.ver) body.ver = prev.ver;
    const p = shgApi.post('/seats.php', body)
      .then((d) => {
        if (d && d.unchanged) {
          if (prev) prev.at = Date.now();
          return false;
        }
        const next = {
          sid: sid,
          ver: d.ver || '',
          booked:  d.booked  || [],
          locked:  d.locked  || [],
          blocked: (d.blocked || []).concat(d.staff || []),
          /* Out of service (Admin seat block, seat_blocks) — painted "not
             available", never as "held by someone else" (8 Oct 2026). Still
             inside `blocked` above, so every count stays as it was. */
          outOfService: d.blocked || [],
          female:  d.female  || [],
          units:   d.units   || {},
          /* Taken in the OTHER seat type (sharing <-> private) — a subset of
             booked, painted distinctly (SHG AI BRAIN 1.4, 10 Sep 2026). */
          crossMode: d.crossMode || [],
          /* Physical seat geometry — decks[i].rows[j].{left,right,aisle,cabinKey}.
             Feeds the unified renderer in 06-results.js so admin, customer and
             every future seat surface draw the SAME shape. Null on old servers
             (pre-Round 1 of the seat-unification rollout, 29 Aug 2026); the
             renderer falls back to its legacy math in that case. */
          layout:  d.layout  || null,
          /* Extra seats EX1..EXn (8 Oct 2026) — {all,booked,locked,available}
             for a signed-in counter / agent; null for every customer. */
          extra:   d.extra   || null,
          at: Date.now()
        };
        this._snap[k] = next;
        return !prev || JSON.stringify([prev.booked, prev.locked, prev.blocked, prev.extra])
                     !== JSON.stringify([next.booked, next.locked, next.blocked, next.extra]);
      })
      .catch(() => false)
      .then((changed) => { delete this._inflight[k]; return changed; });

    this._inflight[k] = p;
    return p;
  },

  /* Called the moment this visitor books, so the next map they see already
     has their own seats on it rather than the pre-purchase snapshot. Sweeps
     BOTH bookingMode variants for this route+date — an admin who tacked
     something onto the sharing map still needs the private map to reflect it. */
  invalidate(routeId, date) {
    const prefix = String(routeId) + '|' + String(date) + '|';
    Object.keys(this._snap).forEach(k => { if (k.indexOf(prefix) === 0) delete this._snap[k]; });
  }
};

/* ================================================================
   SERVER ROUTE CATALOGUE — which buses actually run, per the database.

   The results board used to render purely from the client catalogue
   (seedRoutes → DB.routes, ids 'r2'/'r7') while admin/routes.php edits the
   `routes` TABLE. They only agreed because both were written to match: a
   route added on the server never appeared to customers, and one
   deactivated there was still offered until /api/book.php refused it at
   the very end. This overlay makes /api/search.php the authority whenever
   it can be reached:

     · a route the server returns but the catalogue lacks is synthesised
       into DB.routes (runtime only — never persisted), so the whole
       downstream flow (seat map, checkout, booking) just works;
     · a catalogue route the server does NOT return for that from/to/date
       is dropped from the board;
     · live fields (times, fare, bus, seatsLeft) come from the server row.

   Offline the board still renders from the local catalogue — degraded,
   never blank. One request also replaces the per-bus seats.php burst the
   board used to fire, because search.php already reports seatsLeft.
================================================================ */
const SrvCatalog = {
  TTL_MS: 30000,
  _snap: Object.create(null),
  _inflight: Object.create(null),
  key(from, to, date) { return from + '|' + to + '|' + date; },
  snap(from, to, date) { return this._snap[this.key(from, to, date)] || null; },
  fresh(from, to, date) {
    const s = this.snap(from, to, date);
    return !!s && (Date.now() - s.at) < this.TTL_MS;
  },

  load(from, to, date, force) {
    const k = this.key(from, to, date);
    if (!from || !to || !date) return Promise.resolve(false);
    if (!force && this.fresh(from, to, date)) return Promise.resolve(false);
    if (this._inflight[k]) return this._inflight[k];

    const prev = this._snap[k];
    // Agent late-booking: send the known agent code so a valid agent's search
    // surfaces a bus within 24h of departure. Empty for ordinary customers →
    // server behaves exactly as before.
    const _ac = (typeof agentSearchCode === 'function') ? agentSearchCode() : '';
    const p = shgApi.post('/search.php', _ac ? { from: from, to: to, date: date, agentCode: _ac } : { from: from, to: to, date: date })
      .then((d) => {
        const byCode = {};
        const extras = [];
        (d.results || []).forEach(res => {
          /* Bus Calendar (5 Sep 2026): an EXTRA bus on the same date is its
             own card (own schedule id, own time, own seats). It must never
             overwrite the daily bus's catalogue entry, so it is kept aside. */
          if (res.extraBus) { extras.push(res); return; }
          byCode[res.routeCode] = res; this._absorb(res);
        });
        this._snap[k] = { byCode: byCode, extras: extras, at: Date.now(),
          // Task 1 (Surat 24×7): the server rolled a spent departure forward to
          // the next available date. Keep the flag + that date so renderResults
          // can show the banner and the select handler can adopt it as Flow.date.
          nextAvailable: !!d.nextAvailable, nextDate: d.date || date,
          requestedDate: d.requestedDate || date, nextStop: d.nextAvailableStop || '',
          // P4-2f (16 Nov 2026): that stop's own time on the rolled bus, 'HH:MM' ('' = an older server)
          nextTime: /^\d{2}:\d{2}$/.test(String(d.nextAvailableTime || '')) ? String(d.nextAvailableTime) : '',
          // Master switch (4 Sep 2026): the office paused the daily service.
          serviceOff: !!d.serviceOff, offNote: d.note || '' };
        const sig = (s) => s ? Object.keys(s.byCode).sort().map(c =>
          c + ':' + s.byCode[c].seatsLeft + ':' + s.byCode[c].fare + ':' + (s.byCode[c].fareOverride || 0)).join(',')
          + '|' + (s.extras || []).map(x => x.scheduleId + ':' + x.seatsLeft + ':' + x.depTime + ':' + (x.fareOverride || 0)).join(',') : '';
        return sig(prev) !== sig(this._snap[k]);
      })
      .catch(() => false)
      .then((changed) => { delete this._inflight[k]; return changed; });

    this._inflight[k] = p;
    return p;
  },

  /* Fold one server result into the runtime catalogue so routeById() finds
     it everywhere downstream. Deliberately never calls persist() — the
     shared kv catalogue stays whatever the admin last saved. */
  _absorb(res) {
    /* api/search.php now returns each stop as a canonical single-string
       label ("Name · Landmark @ HH:MM [lat,lng]") — pass those through
       unchanged. The object form kept here for back-compat with anything
       still shipping raw route_stops rows (an older admin API, a stale
       response replayed from cache). */
    const stopLine = (s) => {
      if (typeof s === 'string') return s;
      return (s.stop_name || '')
        + (s.landmark ? ' · ' + s.landmark : '')
        + (s.stop_time ? ' @ ' + String(s.stop_time).slice(0, 5) : '')
        + (s.latitude != null && s.longitude != null ? ' [' + s.latitude + ',' + s.longitude + ']' : '');
    };
    let r = routeById(res.routeCode);
    if (!r) {
      r = { id: res.routeCode, pathId: 'via_bahraich', amenities: [], _srv: true };
      DB.routes.push(r);
    }
    r.from = res.from; r.to = res.to; r.active = true;
    r.type = res.coachType === 'sleeper' ? 'sleeper' : 'seater';
    if (res.busName) r.busName = res.busName;
    if (res.busNumber) r.busNo = res.busNumber;
    if (res.depTime) r.depTime = res.depTime;
    /* Assigned UNCONDITIONALLY, unlike the fields above: the server must be
       able to CLEAR these, not just change them. Rupaidiha is the last point
       now, so the old Nepalgunj arrival ("00:39 +2 day, 31h 54m") was blanked
       server-side — but `if (res.x) r.x = res.x` silently kept the stale KV
       value, and the board went on promising a time the bus will never keep. */
    r.arrTime  = res.arrTime  || '';
    r.duration = res.duration || '';
    if (res.dayOffset != null) r.dayOffset = res.dayOffset;
    if (res.fare) r.fare = res.fare;
    if (res.crewName) r.crewName = res.crewName;
    if (res.crewPhone) r.crewPhone = res.crewPhone;
    /* The server's stop lists are FINAL (1 Oct 2026): they carry only the
       pickups switched ON in Admin, and create() refuses any other label —
       so an empty list must clear the seeded catalogue lines, never keep
       them. Each list travels with its index-aligned per-pickup fares. */
    if (Array.isArray(res.boarding)) r.boarding = res.boarding.map(stopLine);
    if (Array.isArray(res.drop)) r.drop = res.drop.map(stopLine);
    r.boardingFares = Array.isArray(res.boardingFares) ? res.boardingFares.slice() : [];
    r.dropFares = Array.isArray(res.dropFares) ? res.dropFares.slice() : [];
    r.fareDefault = Number(res.fareDefault) || 0;
    /* Propagate boardingIdx/dropIdx so the seat-map dropdown pre-selects
       the stop matching the customer's searched origin. Without this the
       dropdown always fell back to index 0 (Surat). */
    if (res.boardingIdx != null) r.boardingIdx = res.boardingIdx;
    if (res.dropIdx != null) r.dropIdx = res.dropIdx;
    if (!r.busName) r.busName = 'SHG Bus';
    if (!r.busNo) r.busNo = '';
    if (!r.duration) r.duration = '';
  }
};

function lockedSeatsFor(routeId, date) {
  const local = activeLocks().filter(l => l.routeId === routeId && l.date === date && l.sid !== SID).map(l => l.seat);
  // Read the snapshot for the CURRENT booking mode, not the default 'sharing'
  // bucket. Since blocked/staff are now resolved per mode (private L5/L6 ->
  // cabin L3), the sharing bucket's blocked pair (L5/L6) is NOT valid in the
  // private namespace — using it wrongly held a real private L5/L6.
  const mode = (typeof Flow !== 'undefined' && Flow.bookingType) ? Flow.bookingType : undefined;
  const srv = SeatSrv.snap(routeId, date, mode) || SeatSrv.snap(routeId, date);
  if (!srv) return local;
  // Union, never intersection: a seat held in either place is not sellable.
  // The server already omits THIS visitor's own holds, so their own picks
  // stay selectable.
  return srv.locked.concat(srv.blocked).concat(local);
}
/* The office's out-of-service seats in the shown mode (subset of the
   blocked list above). The map paints them "not available" rather than
   "held by someone else": nobody is going to release them. */
function outOfServiceFor(routeId, date) {
  const mode = (typeof Flow !== 'undefined' && Flow.bookingType) ? Flow.bookingType : undefined;
  const srv = SeatSrv.snap(routeId, date, mode) || SeatSrv.snap(routeId, date);
  return (srv && srv.outOfService) || [];
}
/* ================================================================
   SERVER-BACKED SEAT HOLDS

   A hold used to live ONLY in DB.locks — localStorage, keyed by this
   browser's SID. That made it a private fiction: two customers could
   each "hold" L4 on their own phone, both fill in passenger details,
   and only the loser found out at the final submit, when the database's
   UNIQUE(schedule_id, seat_no) refused the second claim. The seat was
   never double-sold — the loss just happened as late as it possibly
   could, after the customer had already done all the work.

   seat_locks and /api/lock.php were built for exactly this and were
   called by nothing. This wires them together:

     · DB.locks stays as an OPTIMISTIC MIRROR, so a tap paints instantly
       and the countdown keeps running through a dropped connection;
     · the SERVER is the authority — a seat it refuses is rolled back out
       of the selection and the map repainted from its snapshot;
     · the pill counts down the server's own expiresAt, never a local
       guess, so it cannot promise time the database will not honour.

   Taps are coalesced: picking four berths quickly sends one request,
   not four. Every call is best-effort — offline the local mirror still
   drives the UI, and /api/book.php stays the final arbiter regardless.
================================================================ */
const SeatLock = {
  FLUSH_MS: 150,
  _rel: [],           // seats deselected since the last flush
  _timer: null,
  _inflight: false,
  serverExpiry: 0,    // ms epoch, taken from the server's expiresAt

  /* Grouped by route + date + BOOKING MODE (4 Sep 2026): a seat label only
     means something together with the mode it was picked in (private L4 is
     the sharing beds L7+L8), so every hold and every release carries the
     mode it was created with instead of whatever Flow.bookingType is now. */
  /* schId (5 Sep 2026) = the extra bus a hold belongs to (0 = the daily
     bus), so a hold on "bus 2" is never sent as a hold on bus 1. */
  _key(routeId, date, mode, schId) { return String(routeId) + '|' + String(date) + '|' + (mode || '') + '|' + (schId || 0); },

  /* This visitor's live mirror rows, grouped by route+date+mode+departure. */
  _mine() {
    const out = Object.create(null);
    activeLocks().filter(l => l.sid === SID).forEach(l => {
      const k = this._key(l.routeId, l.date, l.mode, l.schId);
      if (!out[k]) out[k] = { routeId: l.routeId, date: l.date, mode: l.mode || null, schId: l.schId || 0, seats: [] };
      out[k].seats.push(l.seat);
    });
    return out;
  },

  schedule() {
    clearTimeout(this._timer);
    this._timer = setTimeout(() => this.flush(), this.FLUSH_MS);
  },

  flush() {
    if (this._inflight) { this.schedule(); return; }

    const rel  = this._rel.splice(0);
    const mine = this._mine();
    const jobs = [];

    /* Releases go first: a seat toggled off has to be free for the next
       customer before we re-assert whatever is still selected. */
    const relByKey = Object.create(null);
    rel.forEach(r => {
      const k = this._key(r.routeId, r.date, r.mode, r.schId);
      if (!relByKey[k]) relByKey[k] = { routeId: r.routeId, date: r.date, mode: r.mode || null, schId: r.schId || 0, seats: [] };
      relByKey[k].seats.push(r.seat);
    });
    const relJobs = [];
    Object.keys(relByKey).forEach(k => {
      const j = relByKey[k];
      relJobs.push(shgApi.post('/lock.php', {
        action: 'release', routeCode: j.routeId, date: j.date, seats: j.seats, bookingMode: j.mode, scheduleId: j.schId || undefined
      }).catch(() => null));
    });
    jobs.push.apply(jobs, relJobs);
    /* 5 Oct 2026: releases land BEFORE the new hold. Sent side by side, a
       swap at the party cap (6 picked, one tapped off, another tapped on)
       reached the server as 7 held seats and was refused - live logs 26 Sep
       to 4 Oct. */
    const relDone = Promise.all(relJobs);

    Object.keys(mine).forEach(k => {
      const j = mine[k];
      /* Oct 2026 redesign: a tapped seat reads "holding…" until the SERVER
         grants the hold — selected is never shown as secured before that. */
      const btns = j.seats.map(s => document.querySelector('#view-seats .seat[data-id="' + s + '"]')).filter(Boolean);
      btns.forEach(b => { if (!b.dataset.held) { b.classList.add('holding'); b.setAttribute('aria-busy', 'true'); } });
      jobs.push(
        relDone.then(() => shgApi.post('/lock.php', { action: 'hold', routeCode: j.routeId, date: j.date, seats: j.seats, bookingMode: j.mode, scheduleId: j.schId || undefined }))
          .then(d => {
            if (d && d.expiresAt) this._accept(d);
            this._retry = 0;
            btns.forEach(b => { b.classList.remove('holding', 'hold-wait'); b.removeAttribute('aria-busy'); b.dataset.held = '1'; });
          })
          .catch(err => this._refused(j, err, btns))
      );
    });

    if (!jobs.length) return;
    this._inflight = true;
    Promise.all(jobs).then(() => { this._inflight = false; });
  },

  /* Hold granted — adopt the SERVER's clock, never our own estimate. */
  _accept(d) {
    const exp = seatHoldExpiryMs(d);
    if (!isFinite(exp)) return;
    this.serverExpiry = exp;
    (DB.locks || []).forEach(l => { if (l.sid === SID) l.expires = exp; });
    persist('locks');
  },

  /* Hold refused — somebody else reached those seats first. Take them
     back out of the selection and repaint from the database's truth.
     An error carrying no `failed` list is a network blip, not a
     conflict, so the selection is left alone. */
  _refused(job, err, btns) {
    const failed = (err && err.data && err.data.failed) || [];
    if (!failed.length && err && err.data && err.data.rule) {
      /* A rule refusal (party cap): say the server's words and take back the
         seats it would not hold - never "you are offline". */
      (btns || []).forEach(b => {
        b.classList.remove('holding', 'hold-wait'); b.removeAttribute('aria-busy');
        if (b.dataset.held) return;
        const ix = (Flow.seats || []).indexOf(b.dataset.id);
        if (ix >= 0) Flow.seats.splice(ix, 1);
        b.classList.remove('sel');
      });
      DB.locks = (DB.locks || []).filter(l => !(l.sid === SID && l.routeId === job.routeId && l.date === job.date
        && (btns || []).some(b => !b.dataset.held && b.dataset.id === l.seat)));
      persist('locks');
      toast('⚠️ ' + (err.message || ''));
      if (typeof updateSeatSummary === 'function') updateSeatSummary();
      return;
    }
    if (!failed.length) {
      /* No conflict list = the server was not reached. The seat stays
         selected but visibly NOT held; retry a few times, then say so. */
      this._retry = (this._retry || 0) + 1;
      (btns || []).forEach(b => b.classList.add('hold-wait'));
      if (this._retry <= 3) setTimeout(() => this.schedule(), 2000 * this._retry);
      else toast(t('tHoldOffline'));
      return;
    }
    (btns || []).forEach(b => { b.classList.remove('holding', 'hold-wait'); b.removeAttribute('aria-busy'); });

    failed.forEach(seat => {
      const ix = (Flow.seats || []).indexOf(seat);
      if (ix >= 0) Flow.seats.splice(ix, 1);
      DB.locks = (DB.locks || []).filter(
        l => !(l.sid === SID && l.routeId === job.routeId && l.date === job.date && l.seat === seat)
      );
      const b = document.querySelector('#view-seats .seat[data-id="' + seat + '"]');
      if (b) { b.classList.remove('sel'); b.disabled = true; }
    });
    persist('locks');

    toast('⚠️ ' + tf('tSeatTaken', { s: seatLabelJoin(failed, Flow.route && Flow.route.type, job.mode || Flow.bookingType) }));

    SeatSrv.invalidate(job.routeId, job.date);
    SeatSrv.load(job.routeId, job.date, true).then(() => {
      if ((location.hash || '') === '#/seats' && typeof renderSeats === 'function') renderSeats(true);
      if (typeof updateSeatSummary === 'function') updateSeatSummary();
    });
  },

  releaseAll() {
    this.serverExpiry = 0;
    shgApi.post('/lock.php', { action: 'releaseAll' }).catch(() => null);
  }
};

/* When does the hold the server just granted end, in THIS phone's clock?
   (8 Oct 2026) expiresIn (seconds) is relative, so neither the phone's time
   zone nor a wrong phone clock can shift it. An older server sends only
   expiresAt — a wall-clock in APP_TIMEZONE (IST, no offset) — which used to
   be read in the phone's own zone: a Nepal phone lost 15 minutes, a Gulf
   phone gained 2 hours. Read it as +05:30 unless it carries its own offset.
   Pure (tests/seatmap-premium-test.php lifts it). */
function seatHoldExpiryMs(d, now) {
  now = now || Date.now();
  const secs = Number(d && d.expiresIn);
  if (secs > 0) return now + secs * 1000;
  const s = String((d && d.expiresAt) || '').trim().replace(' ', 'T');
  if (!s) return NaN;
  return Date.parse(/(?:[zZ]|[+-]\d\d:?\d\d)$/.test(s) ? s : s + '+05:30');
}
/* Which moment the hold countdown runs to (pure). mineExp = expiries of
   this visitor's still-live mirror rows; serverExp = the server's last grant
   (0 = none); hasSel = berths are still picked on screen or in a finished
   leg. Once the server's expiry has passed, activeLocks() has dropped the
   rows — the old code then returned 0 and the "hold expired" branch never
   ran (D5-01). With a selection still showing, the PAST server expiry is
   returned so the pill reaches its expiry branch exactly once. */
function holdExpiryPick(mineExp, serverExp, hasSel) {
  if (mineExp && mineExp.length) return serverExp || Math.min.apply(null, mineExp);
  return (serverExp > 0 && hasSel) ? serverExp : 0;
}

function lockSeat(routeId, date, seat) {
  const mode = (typeof Flow !== 'undefined' && Flow.bookingType) ? Flow.bookingType : null;
  DB.locks.push({ routeId: routeId, date: date, seat: seat, sid: SID, mode: mode, schId: (typeof Flow !== 'undefined' && Flow.scheduleId) ? (parseInt(Flow.scheduleId, 10) || 0) : 0, expires: Date.now() + CONFIG.booking.seatHoldMinutes * 60000 });
  persist('locks');
  SeatLock.schedule();
}
function unlockSeat(routeId, date, seat) {
  /* Release under the mode the hold was TAKEN in, not the current one. */
  const row = DB.locks.find(l => l.sid === SID && l.routeId === routeId && l.date === date && l.seat === seat);
  const mode = row && row.mode ? row.mode : ((typeof Flow !== 'undefined' && Flow.bookingType) ? Flow.bookingType : null);
  DB.locks = DB.locks.filter(l => !(l.sid === SID && l.routeId === routeId && l.date === date && l.seat === seat));
  persist('locks');
  /* Nothing of ours is held any more: forget the old server expiry, so the
     next tap cannot be measured against a hold that has already ended. */
  if (!DB.locks.some(l => l.sid === SID)) SeatLock.serverExpiry = 0;
  SeatLock._rel.push({ routeId: routeId, date: date, seat: seat, mode: mode, schId: (typeof Flow !== 'undefined' && Flow.scheduleId) ? (parseInt(Flow.scheduleId, 10) || 0) : 0 });
  SeatLock.schedule();
}
function releaseMyLocks() {
  if (!(DB.locks || []).some(l => l.sid === SID)) { SeatLock.serverExpiry = 0; return; }
  DB.locks = DB.locks.filter(l => l.sid !== SID);
  persist('locks');
  SeatLock.releaseAll();
}
function myHoldExpiry() {
  const mine = activeLocks().filter(l => l.sid === SID).map(l => l.expires);
  /* The server's clock wins whenever we have one: it is what actually
     governs whether the seat is still ours. */
  const hasSel = !!((Flow.seats || []).length || (Flow.legs || []).some(l => l && l.seats && l.seats.length));
  return holdExpiryPick(mine, SeatLock.serverExpiry, hasSel);
}

/* ================================================================
   LIVE SEAT MAP

   Section 8: a seat another customer buys while this map is open must
   go red without a manual refresh. SeatSrv already caches the server
   snapshot; nothing ever re-fetched it, so an open map could sit on
   20-second-old truth indefinitely.

   Polls only while the seat map is actually the visible view AND the
   tab is in the foreground — a backgrounded phone must not keep waking
   the radio, and a hidden tab has nothing to repaint. Repainting is
   conditional on the snapshot having genuinely CHANGED (SeatSrv.load
   resolves true only then), so a quiet bus costs one small request and
   zero DOM work.
================================================================ */
/* 16 Nov 2026 (P2-3e): a 14 px ring in the top-right corner while a background
   refresh is on the way - syncBookings (07-checkout.js), the seat polls (SeatPoll
   below, the SmartBook seat sheet). An in-flight counter: the ring stays while
   any of them is still asking. Never in the way (no clicks, hidden from screen
   readers); polish.css draws it, still under reduced motion, and shows it only
   when a refresh takes longer than a blink. */
const SHGSync = {
  n: 0,
  begin() { this.n++; this._paint(); },
  end() { this.n = Math.max(0, this.n - 1); this._paint(); },
  _paint() {
    let el = document.getElementById('shgSync');
    if (!el) {
      if (!this.n || !document.body) return;
      el = document.createElement('span');
      el.id = 'shgSync'; el.className = 'shg-sync'; el.setAttribute('aria-hidden', 'true');
      document.body.appendChild(el);
      /* paint it hidden first: otherwise the very first refresh skips the 0.4 s delay and blinks. After the next frame,
         not by asking for its size - that made the phone lay out a whole ticket at once (tk3, 17 Dec 2026). */
      requestAnimationFrame(() => requestAnimationFrame(() => this._paint()));
      return;
    }
    el.classList.toggle('on', this.n > 0);
  }
};
window.SHGSync = SHGSync;

const SeatPoll = {
  EVERY_MS: 8000,
  /* While the live stream is connected the poll is only a safety net. */
  SLOW_MS: 30000,
  _t: null,
  _ctx: null,
  _es: null,

  start(routeId, date) {
    this.stop();
    if (!routeId || !date) return;
    this._ctx = { routeId: routeId, date: date };
    this._t = setInterval(() => this._tick(), this.EVERY_MS);
    this._listen();
  },

  stop() { clearInterval(this._t); this._t = null; this._ctx = null; this._closeStream(); },

  /* Live seat events (24 Sep 2026): when the office switches seat_events_on,
     the server pushes "seats" the second a booking or hold lands on this
     departure and the map refreshes at once — customer, counter and office
     agree within about a second. Off, or on a browser without EventSource,
     the 8 s poll carries on exactly as before. */
  _listen() {
    if (!this._ctx || this._es || document.hidden) return;
    if (!window.EventSource || !seatEventsOn()) return;
    const c = this._ctx;
    const sid = SeatSrv._sid();
    const qs = 'routeCode=' + encodeURIComponent(c.routeId) + '&date=' + encodeURIComponent(c.date)
             + (sid ? '&scheduleId=' + encodeURIComponent(sid) : '');
    let es;
    try { es = new EventSource('/api/seat-events.php?' + qs); } catch (e) { return; }
    this._es = es;
    es.addEventListener('seats', () => this._tick());
    es.addEventListener('bye', () => { /* the server ended its turn; the browser reconnects */ });
    es.onopen = () => {
      clearInterval(this._t);
      this._t = setInterval(() => this._tick(), this.SLOW_MS);
    };
    es.onerror = () => {
      if (es.readyState === 2) {               // CLOSED for good (404 = switched off, 429)
        this._closeStream();
        if (this._ctx) { clearInterval(this._t); this._t = setInterval(() => this._tick(), this.EVERY_MS); }
      }
    };
  },

  _closeStream() {
    if (this._es) { try { this._es.close(); } catch (e) { /* already closed */ } this._es = null; }
  },

  _tick() {
    if (!this._ctx) return this.stop();
    if (document.hidden) return;                       // asleep in a background tab
    if ((location.hash || '') !== '#/seats') return this.stop();

    const c = this._ctx;
    /* Poll the snapshot of the mode being SHOWN (4 Sep 2026). Private labels
       (L1..L18) used to be compared against the sharing bucket (L1..L36), so
       a private picker got "just booked by another customer" for the wrong
       berth and its own bucket never refreshed inside the 20 s TTL. */
    const mode = (typeof Flow !== 'undefined' && Flow.bookingType) ? Flow.bookingType : undefined;
    SHGSync.begin();
    const ask = SeatSrv.load(c.routeId, c.date, true, mode);
    ask.then(() => SHGSync.end(), () => SHGSync.end());
    ask.then(changed => {
      if (!changed) return;
      /* Somebody else's booking landed. Repaint, and if it took a seat
         this visitor had selected, say so rather than silently dropping
         it from their basket. */
      const snap = SeatSrv.snap(c.routeId, c.date, mode) || SeatSrv.snap(c.routeId, c.date);
      /* 8 Oct 2026: a berth whose hold lapsed and that ANOTHER visitor now
         holds (snap.locked never lists this visitor's own holds) left the
         basket too — it used to stay ticked, disabled and priced (D5-M2).
         An office out-of-service block gets its own words (D5-M4). */
      const off = snap ? (snap.outOfService || []) : [];
      const pick = (s) => snap && (snap.booked.indexOf(s) >= 0 || (snap.locked || []).indexOf(s) >= 0 || snap.blocked.indexOf(s) >= 0);
      const gone = snap ? (Flow.seats || []).filter(s => pick(s) && off.indexOf(s) < 0) : [];
      const closed = snap ? (Flow.seats || []).filter(s => off.indexOf(s) >= 0) : [];
      const coach = Flow.route && Flow.route.type;

      if (gone.length || closed.length) {
        gone.concat(closed).forEach(s => { const ix = Flow.seats.indexOf(s); if (ix >= 0) Flow.seats.splice(ix, 1); });
        if (gone.length) toast('⚠️ ' + tf('tSeatGone', { s: seatLabelJoin(gone, coach, mode) }));
        else toast('⚠️ ' + tf('tSeatOff', { s: seatLabelJoin(closed, coach, mode) }));
      }
      if (typeof renderSeats === 'function') renderSeats(true);
    });
  }
};
document.addEventListener('visibilitychange', () => {
  /* Coming back to the tab, refresh at once rather than waiting out the
     interval — the map on screen is exactly as old as the time away. A
     hidden tab drops its live stream (a phone in a pocket must not hold a
     server worker) and picks it up again on return. */
  if (document.hidden) { SeatPoll._closeStream(); return; }
  if (SeatPoll._ctx) { SeatPoll._tick(); SeatPoll._listen(); }
});

/** Has the office switched on live seat events? (public setting, shipped in SHG_BOOT) */
function seatEventsOn() {
  try {
    const v = window.SHG_BOOT && window.SHG_BOOT.settings && window.SHG_BOOT.settings.seat_events_on;
    return v === true || v === 1 || v === '1';
  } catch (e) { return false; }
}

/* ================================================================
   LIVE TICKET STATUS (17 Sep 2026)

   A passenger staring at "Waiting for verification" saw nothing when
   staff approved the payment: the only server re-read was the router's
   syncBookings on a hash change, so the screen moved only after they
   navigated away and back. Modelled on SeatPoll: polls /api/track.php
   (via syncBookings, PNR + phone) every 20 s — well inside track.php's
   40/60 s rate limit — ONLY while a PENDING ticket is the visible view
   (#/ticket/<id>) and the tab is in the foreground; repaints only when
   something actually changed; stops itself the moment the status leaves
   'pending', the hash moves, or the ticket is gone. Started/stopped by
   renderStatus (07-checkout.js), which knows the status it just drew.
================================================================ */
const TicketPoll = {
  EVERY_MS: 20000,
  _t: null,
  _id: '',

  start(id) {
    if (!id) return this.stop();
    if (this._id === id && (this._t || document.hidden)) return;   // already watching (or paused for) this ticket
    this.stop();
    this._id = id;
    if (document.hidden) return;                                   // no timer while hidden — resume() arms it
    this._t = setInterval(() => this._tick(), this.EVERY_MS);
  },

  stop() { clearInterval(this._t); this._t = null; this._id = ''; },

  /* A hidden tab has NO timer at all (not merely skipped ticks): the radio
     sleeps; coming back arms it again and asks at once. */
  pause() { clearInterval(this._t); this._t = null; },
  resume() {
    if (!this._id || this._t) return;
    this._t = setInterval(() => this._tick(), this.EVERY_MS);
    this._tick();
  },

  _tick() {
    const id = this._id;
    if (!id) return this.stop();
    if ((location.hash || '') !== '#/ticket/' + id) return this.stop();   // view left
    if (document.hidden) return;                                          // belt and braces (pause() already cleared the timer)
    const b = (DB.bookings || []).find(x => x && x.id === id);
    if (!b || b.status !== 'pending' || typeof syncBookings !== 'function') return this.stop();
    syncBookings([id]).then((changed) => {
      if ((location.hash || '') !== '#/ticket/' + id) return this.stop();
      if (!changed) return;
      /* Staff moved it (approved / rejected / cancelled): redraw — the
         confirmed render brings its own confetti + auto-PNG — and let
         renderStatus decide whether there is still anything to watch. */
      if (typeof renderStatus === 'function') renderStatus(id);
      const nb = (DB.bookings || []).find(x => x && x.id === id);
      if (!nb || nb.status !== 'pending') this.stop();
    }).catch(() => {});
  }
};
window.addEventListener('hashchange', () => {
  /* router() runs first (registered above) and re-arms the poll when the
     new hash is still this pending ticket; anything else stops it. */
  if (TicketPoll._id && (location.hash || '') !== '#/ticket/' + TicketPoll._id) TicketPoll.stop();
});
document.addEventListener('visibilitychange', () => {
  if (document.hidden) TicketPoll.pause(); else TicketPoll.resume();
});

/* ================================================================
   MY TRIPS, LIVE (16 Nov 2026, P2-3a)

   #/my synced once on open, so an office cancellation, approval or new
   pickup showed only after the passenger navigated away and back. While
   My Trips is the visible view and the tab is in front, the next few
   UPCOMING tickets (pending / confirmed, soonest first, at most 4) are
   re-read every 60 s through syncBookings - silent, read-only, and far
   inside track.php's 40 / 60 s limit even for phones sharing one carrier
   address. The list is redrawn only when something really changed. Any
   other view, or a hidden tab, has no timer at all.
================================================================ */
const MyPoll = {
  EVERY_MS: 60000,
  MAX: 4,
  _t: null,

  onMy(h) { h = h || location.hash || ''; return h === '#/my' || h.indexOf('#/my?') === 0; },
  start() {
    if (this._t || document.hidden || !this.onMy()) return;
    this._t = setInterval(() => this._tick(), this.EVERY_MS);
  },
  stop() { clearInterval(this._t); this._t = null; },

  ids() {
    const now = Date.now();
    const dep = (b) => (typeof depTimestamp === 'function') ? depTimestamp(b) : 0;
    return (DB.bookings || [])
      .filter(b => b && typeof b.id === 'string' && b.id.indexOf('SHG-') === 0
        && (b.status === 'pending' || b.status === 'confirmed') && dep(b) > now)
      .sort((a, b) => dep(a) - dep(b))
      .slice(0, this.MAX)
      .map(b => b.id);
  },

  _at: 0,
  _tick() {
    if (!this.onMy()) return this.stop();
    if (document.hidden || typeof syncBookings !== 'function') return;
    if (Date.now() - this._at < 15000) return;   // flicking between tabs is not a reason to ask again
    const ids = this.ids();
    if (!ids.length) return;
    this._at = Date.now();
    const h = location.hash;
    syncBookings(ids).then((changed) => {
      if (changed && location.hash === h && typeof renderMyBookings === 'function') renderMyBookings();
    }).catch(() => {});
  }
};
window.addEventListener('hashchange', () => { if (MyPoll._t && !MyPoll.onMy()) MyPoll.stop(); });
document.addEventListener('visibilitychange', () => {
  if (document.hidden) { MyPoll.stop(); return; }
  if (MyPoll.onMy()) { MyPoll.start(); MyPoll._tick(); }   // back on the tab: ask at once
});
let holdInt = null;
function startHoldTicker() {
  clearInterval(holdInt);
  holdInt = setInterval(function () { if (!document.hidden) updateHoldPills(); }, 1000);
  updateHoldPills();
}
function updateHoldPills() {
  const pills = $$('.hold-pill');
  const bar = $('#seatHoldBar');
  const exp = myHoldExpiry();
  if (!exp) {
    pills.forEach(p => p.classList.add('hide'));
    if (bar) bar.hidden = true;
    const cd0 = $('#payCountdown'); if (cd0 && cd0.textContent) cd0.textContent = '';
    return;
  }
  const ms = exp - Date.now();
  if (ms <= 0) { seatHoldLapsed(); return; }
  const mm = String(Math.floor(ms / 60000)).padStart(2, '0');
  const ss = String(Math.floor(ms / 1000) % 60).padStart(2, '0');
  pills.forEach(p => { p.classList.remove('hide'); p.innerHTML = '⏳ ' + tf('holdMsg', { t: mm + ':' + ss }); });
  /* The phone's fixed Continue bar carries the same countdown (D5-02): the
     pill sits under a 72-berth map there. Outside the aria-live recap, so a
     screen reader is not read a number every second — it gets one polite
     toast at 5:00 and at 1:00 instead. Amber under 5 min, red under 1. */
  if (bar) {
    bar.hidden = false;
    bar.textContent = '⏳ ' + tf('holdMsg', { t: mm + ':' + ss });
    bar.classList.toggle('warn', ms < 5 * 60000);
    bar.classList.toggle('crit', ms < 60000);
  }
  const hv = location.hash || '';
  if (hv === '#/seats' || hv === '#/checkout') {
    const mark = (ms < 60000 ? '1|' : ms < 5 * 60000 ? '5|' : '') + exp;
    if (mark.charAt(1) === '|' && SeatLock._warned !== mark) {
      SeatLock._warned = mark;
      toast('⏳ ' + tf('tHoldWarn', { t: mm + ':' + ss }));
    }
  }
  const cd = $('#payCountdown');
  /* At a staff counter the sale confirms the moment it is submitted — there
     is no payment to "complete". The same countdown is still the seat hold,
     so say that instead of a deadline the desk cannot act on (6 Sep 2026). */
  const staffHold = !!(window.SHG_BOOT && window.SHG_BOOT.staff && window.SHG_BOOT.staff.canSell);
  if (cd) cd.textContent = staffHold ? '⏱️ Seat hold ' + mm + ':' + ss + ' · confirm the sale before it lapses'
                                     : '⏱️ Complete payment within ' + mm + ':' + ss;
}
/* The hold ran out (8 Oct 2026, D5-01). Runs ONCE per lapse: the server
   expiry is cleared first, so the next tick reads 0. The release goes out
   directly — releaseMyLocks() returns early once activeLocks() has dropped
   the rows, which is exactly when this runs. On the checkout the passenger
   goes back to the SAME bus's seat map (not the home page), so the trip,
   the date and the typed details are still there (D4-12 item 4). */
function seatHoldLapsed() {
  SeatLock.serverExpiry = 0;
  SeatLock._warned = '';
  DB.locks = (DB.locks || []).filter(l => l.sid !== SID);
  persist('locks');
  SeatLock.releaseAll();
  $$('.hold-pill').forEach(p => p.classList.add('hide'));
  const bar = $('#seatHoldBar'); if (bar) bar.hidden = true;
  const cd = $('#payCountdown'); if (cd) cd.textContent = '';
  const h = location.hash || '#/';
  if (h === '#/checkout') {
    toast(t('tHoldExp'));
    const l0 = Flow.legs[0];
    if (l0) {
      Flow.route = routeById(l0.routeId) || Flow.route;
      Flow.scheduleId = l0.sid || 0;
      Flow.fareOverride = l0.fareOverride || 0;
      if (l0.bookingType) Flow.bookingType = l0.bookingType;
    }
    Flow.seats = []; Flow.legs = []; Flow.legIndex = 0;
    location.hash = Flow.route ? '#/seats' : '#/';
  } else if (h === '#/seats') {
    toast(t('tHoldExp'));
    Flow.seats = [];
    if (typeof renderSeats === 'function') renderSeats(true);
  } else {
    Flow.seats = [];
  }
}
/* Cross-tab sync: another tab booking / locking seats updates us live. */
if (store.local && !store.remote) {
  window.addEventListener('storage', async (e) => {
    if (!e.key || e.key.indexOf('shg:') !== 0) return;
    const k = e.key.slice(4);
    if (['routes', 'bookings', 'settings', 'messages', 'locks', 'waitlist',
         'users', 'commissions', 'payoutRequests', 'auditLog', 'commissionRules',
         'delays', 'tripExpenses', 'notifications'].indexOf(k) < 0) return;
    DB[k] = await store.get(e.key, DB[k]);
    if (k === 'notifications' && typeof updateNotifBadge === 'function') updateNotifBadge();
    const h = location.hash || '#/';
    if (h === '#/seats' && (k === 'bookings' || k === 'locks')) renderSeats(true);
    if (h === '#/results' && (k === 'bookings' || k === 'locks' || k === 'routes')) renderResults(true);
    /* #/admin and #/shg-ctrl now redirect to /admin/ — no client-side
       agent/admin panels on the customer surface (§2 purge, shg-v56). */
  });
}

/* ================================================================
   [JS] 6x. WHATSAPP SHEET + DIGITAL VISITING CARD (17 Sep 2026)
   The green FAB opens a chooser instead of one hardcoded chat: "book on
   WhatsApp" (message pre-filled from the search card), the director and
   every office printed on the visiting card (India + Nepal). The FAB keeps
   its wa.me href as the no-JS fallback. The search card's own WhatsApp
   button uses the same composer. The visiting-card section shares the card
   picture itself through the OS share sheet (WhatsApp gets the image) or a
   wa.me text link where files cannot be shared.
================================================================ */
(function () {
  function officeNum() {
    var settings = (window.SHG_BOOT && window.SHG_BOOT.settings) || {};
    var n = String(settings.whatsapp_booking_number || settings.company_whatsapp || settings.company_phone || '').replace(/\D/g, '').replace(/^00/, '');
    if (n.length === 10) n = '91' + n;
    return /^[1-9]\d{7,14}$/.test(n) ? n : '';
  }
  function val(id) { var el = document.getElementById(id); return el && typeof el.value === 'string' ? el.value.trim() : ''; }
  function contactPhone() {
    var raw = val('waReqPhone').replace(/[०-९]/g, function (d) { return String(d.charCodeAt(0) - 0x0966); });
    if (!/^[+\d\s().-]+$/.test(raw)) return '';
    var number = raw.replace(/\D/g, '').replace(/^00/, '');
    var country = val('waReqCountry');
    if (number.length === 10) number = country + number;
    return /^(?:91[6-9]\d{9}|9779[678]\d{8})$/.test(number) && number.indexOf(country) === 0 ? '+' + number : '';
  }
  /* 25 Nov 2026 (wx1-c2, owner: "naam, phone ra kati jana - tyati bhaye pugyos"): the short
     WhatsApp booking. Date and pickup sit folded in #waReqJourney (<details>) and are sent
     only when the person opened or changed them - a default they never saw is not their
     answer. Switch wa_short_booking_on (SHG_BOOT.settings, default ON) off = both required again. */
  function shortOn() {
    var s = (window.SHG_BOOT && window.SHG_BOOT.settings) || {}, v = s.wa_short_booking_on;
    return !(v === false || v === 0 || v === '0');
  }
  function journeyUsed() {
    var j = document.getElementById('waReqJourney');
    // an older cached page still shows the fields open (a <div>): what it shows is sent
    return !shortOn() || !j || j.tagName !== 'DETAILS' || !!j.open || (j.dataset && j.dataset.touched === '1');
  }
  /* 25 Nov 2026 (wx1): Rupaidiha -> Gujarat boards at one of the Nepal-side pickups. The names
     and times come from the page's own data - the SmartBook quote (q.pickups), else the public
     timetable's Nepal -> India boarding rows; with neither, the two names WITHOUT a time (never
     a typed time). Sent only when the journey section was used (journeyUsed()). */
  var NP_PICK_NAMES = ['Nepalgunj Office · Puspalal Chowk', 'Rupaidiha border parking'];
  var npPickTT = null, npPickAsked = false;
  function npPickList() {
    try {
      var q = window.SmartBook && typeof window.SmartBook.quote === 'function' ? window.SmartBook.quote() : null;
      if (q && Array.isArray(q.pickups) && q.pickups.length > 1) {
        return q.pickups.filter(function (p) { return p && p.name; }).map(function (p) { return { name: String(p.name), time: String(p.time || '').slice(0, 5) }; });
      }
    } catch (e) {}
    return npPickTT || NP_PICK_NAMES.map(function (n) { return { name: n, time: '' }; });
  }
  function npPickLoad() {
    if (npPickAsked || typeof shgTimetableGet !== 'function' || typeof isNepalPoint !== 'function') return;
    npPickAsked = true;
    shgTimetableGet('').then(function (d) {
      var data = (d && d.routes) ? d : (d && d.data) || {}, seen = Object.create(null), out = [];
      (data.routes || []).forEach(function (r) {
        if (!r || !isNepalPoint(r.from) || isNepalPoint(r.to)) return;
        (r.boarding || []).forEach(function (b) {
          var nm = String((b && b.name) || '').trim(), k = nm.toLowerCase();
          if (nm && !seen[k]) { seen[k] = true; out.push({ name: nm, time: String((b && b.time) || '').slice(0, 5) }); }
        });
      });
      if (out.length > 1) { npPickTT = out; npPickDraw(); }
    }).catch(function () { /* offline: the two names stay */ });
  }
  function npPickDraw() {
    var j = document.getElementById('waReqJourney'), pt = document.getElementById('waReqPoint');
    if (!j || !pt) return;
    var row = document.getElementById('waReqNpPickRow');
    if (!row) {
      row = document.createElement('label');
      row.className = 'wa-req-field'; row.id = 'waReqNpPickRow'; row.htmlFor = 'waReqNpPick';
      row.innerHTML = '<span></span><select id="waReqNpPick"></select>';
      var after = pt.closest('label') || pt;
      after.parentNode.insertBefore(row, after.nextSibling);
    }
    var lg = typeof LANG !== 'undefined' ? LANG : 'ne';
    row.querySelector('span').textContent = lg === 'en' ? 'Pickup in Nepal' : lg === 'hi' ? 'नेपाल में चढ़ने की जगह · Pickup in Nepal' : 'नेपालमा चढ्ने ठाउँ · Pickup in Nepal';
    var sel = document.getElementById('waReqNpPick'), keep = sel.value;
    sel.textContent = '';
    npPickList().forEach(function (p) {
      var tm = p.time && /^\d{1,2}:\d{2}$/.test(p.time) && typeof fmt12h === 'function' ? fmt12h(p.time) : '';
      var o = document.createElement('option');
      o.value = o.textContent = p.name + (tm ? ' (' + tm + ')' : '');
      sel.appendChild(o);
    });
    if (keep && Array.from(sel.options).some(function (o) { return o.value === keep; })) sel.value = keep;
    row.hidden = val('waReqDirection') !== 'toIndia';
    if (!row.hidden) npPickLoad();
  }
  function npPick() { var r = document.getElementById('waReqNpPickRow'); return r && !r.hidden ? val('waReqNpPick') : ''; }
  function composeBooking() {
    var lines = ['S Hari Global website request', reqType === 'booking' ? 'Book a ticket' : reqType === 'correction' ? 'Correct my ticket' : 'Help request',
      'Name: ' + val('waReqName'), 'Mobile: ' + contactPhone()];
    if (reqType === 'booking' && !journeyUsed()) {
      lines.push(val('waReqPax') + ' seats');
    } else if (reqType === 'booking') {
      var back = val('waReqDirection') === 'toIndia';
      lines.push('Date: ' + val('waReqDate'), 'Direction: ' + val('waReqDirection'),
        'Boarding: ' + (back ? (npPick() || 'Rupaidiha') : val('waReqPoint')), 'Drop: ' + (back ? val('waReqPoint') : 'Rupaidiha'), val('waReqPax') + ' seats');
    } else if (reqType === 'correction') lines.push('PNR: ' + val('waReqPnr').toUpperCase());
    if (val('waReqNote')) lines.push((reqType === 'correction' ? 'Requested correction: ' : 'Note: ') + val('waReqNote'));
    return lines.join('\n');
  }
  function waUrl(num, text) { return 'https://wa.me/' + num + '?text=' + encodeURIComponent(text); }
  var sheet = document.getElementById('waSheet');
  var lastFocus = null;
  function openSheet() {
    if (!sheet) return false;
    lastFocus = document.activeElement;
    var bk = document.getElementById('waBookLink');
    if (bk) bk.href = officeNum() ? waUrl(officeNum(), '') : '#';
    fillReq();
    sheet.hidden = false;
    document.body.classList.add('wa-open');
    try { sheet.querySelector('.wa-sheet-x').focus({ preventScroll: true }); } catch (e) {}
    return true;
  }
  function closeSheet() {
    if (!sheet) return;
    sheet.hidden = true; document.body.classList.remove('wa-open');
    if (lastFocus && lastFocus.focus) lastFocus.focus({ preventScroll: true });
  }
  var fab = document.getElementById('waFab');
  if (fab && sheet) fab.addEventListener('click', function (e) { if (openSheet()) e.preventDefault(); });
  if (sheet) {
    sheet.addEventListener('click', function (e) {
      var tgt = e.target;
      if (tgt.closest('#waSheetBg') || tgt.closest('#waSheetClose')) { closeSheet(); return; }
      if (!e.defaultPrevented && (tgt.closest('a.wa-row') || tgt.closest('.wa-pin'))) setTimeout(closeSheet, 150);
    });
    document.addEventListener('keydown', function (e) {
      if (sheet.hidden) return;
      if (e.key === 'Escape') { e.preventDefault(); closeSheet(); }
      if (e.key !== 'Tab') return;
      var focusable = Array.from(sheet.querySelectorAll('button:not([disabled]),a[href],input,select,textarea')).filter(function (el) { return el.getClientRects().length; });
      var first = focusable[0], last = focusable[focusable.length - 1];
      if (e.shiftKey && document.activeElement === first) { e.preventDefault(); last.focus(); }
      else if (!e.shiftKey && document.activeElement === last) { e.preventDefault(); first.focus(); }
    });
  }
  /* One-tap request (owner, 19 Sep 2026): the server's WhatsApp sender delivers it
     to the office (api/wa-request.php); the wa.me row below stays as the fallback. */
  var req = document.getElementById('waReq');
  var reqType = 'booking';
  function tripInfo() {
    var back = false, town = '';
    try { back = document.getElementById('dirBack').classList.contains('on'); } catch (e) {}
    try { var ps = document.getElementById('pointSel'); town = (ps && ps.selectedIndex >= 0 && ps.options[ps.selectedIndex]) ? ps.options[ps.selectedIndex].text.trim() : ''; } catch (e) {}
    return { back: back, date: val('dateInput'), point: town };
  }
  function setReqType(tp) {
    reqType = ['help', 'correction'].indexOf(tp) >= 0 ? tp : 'booking';
    if (!req) return;
    req.querySelectorAll('[data-wareq]').forEach(function (b) {
      var active = b.getAttribute('data-wareq') === reqType;
      b.classList.toggle('on', active); b.setAttribute('aria-pressed', String(active));
    });
    document.getElementById('waReqJourney').hidden = reqType !== 'booking';
    if (!shortOn()) document.getElementById('waReqJourney').open = true;
    document.getElementById('waReqPaxRow').hidden = reqType !== 'booking';
    document.getElementById('waReqPnrRow').hidden = reqType !== 'correction';
    var label = document.getElementById('waReqNoteLabel');
    label.setAttribute('data-i18n', reqType === 'correction' ? 'waReqFixNote' : reqType === 'help' ? 'waReqHelpPh' : 'waReqNotePh');
    label.textContent = t(label.getAttribute('data-i18n'));
    botRefresh();
    say('', false);
  }
  /* 15 Oct 2026 (2E-button): "Book on WhatsApp" now opens a chat with the
     BOOKING BOT (the Meta number the webhook answers) with the request
     already typed, in a line the bot sells from as it stands: a booking
     word, the count beside a seat word, the ISO date, the stop and the way
     ("ticket 2 seat Surat 2026-10-20 to nepal"). It asks only the name, then
     shows the fare and books on a yes - the same sale and records as the
     site. Sending the request to the office stays, as the second button. */
  var BOT_TXT = {
    en: ['💬 Book on WhatsApp now', 'The booking assistant answers at once — ticket right in the chat'],
    hi: ['💬 WhatsApp पर अभी बुक करें', 'बुकिंग सहायक तुरंत जवाब देगा — टिकट चैट में ही'],
    ne: ['💬 WhatsApp मा अहिले बुक गर्नुहोस्', 'बुकिङ सहायकले तुरुन्तै जवाफ दिन्छ — टिकट च्याटमै'],
    gu: ['💬 WhatsApp પર હમણાં બુક કરો', 'બુકિંગ સહાયક તરત જવાબ આપશે — ટિકિટ ચેટમાં જ']
  };
  function botNum() {
    var n = '';
    try { n = String(fact('support.whatsapp', '') || ''); } catch (e) {}
    if (!n) n = String((window.SHG_BOOT && window.SHG_BOOT.waHi) || '');
    n = n.replace(/\D/g, '').replace(/^00/, '');
    if (n.length === 10) n = '91' + n;
    return /^[1-9]\d{7,14}$/.test(n) ? n : '';
  }
  function botLine() {
    var back = val('waReqDirection') === 'toIndia';
    var pax = Math.max(1, parseInt(val('waReqPax'), 10) || 1);
    // wx1-c2: the short booking sends only the count; the bot asks the rest.
    if (!journeyUsed()) return 'ticket ' + pax + ' seat';
    // The picker shows "Surat — 1:00 PM": the stop is the part before the time.
    var town = val('waReqPoint').split(/\s+[—–-]\s+/)[0].trim();
    // Coming back the bus is boarded at the border; the Gujarat town is the drop.
    return ('ticket ' + pax + ' seat ' + (back ? 'rupaidiha' : town) + ' ' + val('waReqDate') + ' ' + (back ? 'to india' : 'to nepal')).replace(/\s+/g, ' ');
  }
  var botA = null;
  function botRefresh() {
    var go = document.getElementById('waReqGo');
    if (!go) return;
    var num = botNum();
    if (!botA && num) {
      botA = document.createElement('a');
      botA.id = 'waReqBot';
      botA.className = 'wa-req-go';
      botA.target = '_blank';
      botA.rel = 'noopener';
      botA.href = 'https://wa.me/' + num;
      botA.style.cssText = 'display:flex;flex-direction:column;align-items:center;justify-content:center;gap:2px;padding:8px 12px;text-align:center;text-decoration:none;min-width:0';
      botA.innerHTML = '<b style="font-size:15px"></b><small style="font-size:11.5px;font-weight:700;opacity:.9;overflow-wrap:anywhere"></small>';
      go.parentNode.insertBefore(botA, go);
      botA.addEventListener('click', function (e) {
        var date = document.getElementById('waReqDate');
        if (shortOn()) {
          // wx1-c2: optional - only a typed date that is out of range is refused
          if (journeyUsed() && date.value && !date.checkValidity()) { e.preventDefault(); say(t('waReqDateError'), true); date.focus(); return; }
        } else {
          if (!date.value || !date.checkValidity()) { e.preventDefault(); say(t('waReqDateError'), true); date.focus(); return; }
          if (!val('waReqPoint')) { e.preventDefault(); say(t('waReqPointError'), true); return; }
        }
        var n = botNum();
        if (!n) { e.preventDefault(); say(t('waReqUnavailable'), true); return; }
        this.href = waUrl(n, botLine());
      });
    }
    var booking = reqType === 'booking' && !!botA;
    if (botA) {
      var lang = (typeof LANG !== 'undefined' && BOT_TXT[LANG]) ? LANG : 'en';
      botA.querySelector('b').textContent = BOT_TXT[lang][0];
      botA.querySelector('small').textContent = BOT_TXT[lang][1];
      botA.hidden = !booking;
      botA.style.display = booking ? 'flex' : 'none';
    }
    // The office request steps back to a plain second button while the bot leads.
    if (booking) {
      go.style.background = 'var(--card,#fff)'; go.style.color = 'var(--ink)'; go.style.border = '1.5px solid #85bfa0';
      go.style.boxShadow = 'none'; go.style.fontSize = '13px'; go.style.minHeight = '44px';
    } else {
      go.removeAttribute('style');
    }
  }
  function say(text, bad) {
    var msg = document.getElementById('waReqMsg');
    if (msg) { msg.textContent = text; msg.classList.toggle('bad', !!bad); msg.hidden = !text; }
  }
  function pointLabel() {
    var label = document.getElementById('waReqPointLabel');
    var key = val('waReqDirection') === 'toIndia' ? 'sDrop' : 'sBoard';
    label.setAttribute('data-i18n', key); label.textContent = t(key);
    npPickDraw();
  }
  function fillReq() {
    if (!req) return;
    var tr = tripInfo(), date = document.getElementById('waReqDate'), sourceDate = document.getElementById('dateInput');
    date.min = sourceDate && sourceDate.min || todayISO();
    date.max = sourceDate && sourceDate.max || '';
    if (!date.value || date.value < date.min) date.value = tr.date || date.min;
    if (!req.dataset.tripFilled) {
      document.getElementById('waReqDirection').value = tr.back ? 'toIndia' : 'toNepal';
      var point = document.getElementById('waReqPoint'), source = document.getElementById('pointSel');
      var towns = source ? Array.from(source.options).filter(function (o) { return o.value && !o.disabled; }).map(function (o) { return o.text.trim(); }) : [];
      if (!towns.length && typeof CONFIG !== 'undefined') towns = CONFIG.mainPoints.india;
      point.textContent = '';
      towns.forEach(function (town) { var o = document.createElement('option'); o.value = town; o.textContent = town; point.appendChild(o); });
      if (towns.indexOf(tr.point) >= 0) point.value = tr.point;
      req.dataset.tripFilled = '1';
      var pax = document.getElementById('waReqPax');
      var cap = typeof CONFIG !== 'undefined' ? CONFIG.booking.maxSeats : 6;
      pax.textContent = '';
      for (var i = 1; i <= cap; i++) { var option = document.createElement('option'); option.value = String(i); option.textContent = String(i); pax.appendChild(option); }
    }
    pointLabel();
    var n = document.getElementById('waReqName'), p = document.getElementById('waReqPhone');
    var me = (typeof USER !== 'undefined' && USER) ? USER : null;
    if (n && !n.value) n.value = val('qtName') || (me && me.name) || '';
    if (p && !p.value) {
      p.value = val('qtPhone') || (me && me.phone) || '';
      var digits = p.value.replace(/\D/g, '').replace(/^00/, '');
      if ((digits.length === 13 && digits.indexOf('977') === 0) || (me && me.country === 'NP')) document.getElementById('waReqCountry').value = '977';
    }
    botRefresh();
    say('', false);
  }
  function validateRequest() {
    req.querySelectorAll('[aria-invalid]').forEach(function (el) { el.removeAttribute('aria-invalid'); });
    function fail(id, key) {
      say(t(key), true); var el = document.getElementById(id); el.setAttribute('aria-invalid', 'true'); el.focus(); return false;
    }
    if (val('waReqName').length < 2) return fail('waReqName', 'waReqNeed');
    if (!contactPhone()) return fail('waReqPhone', 'waReqPhoneError');
    if (reqType === 'booking') {
      var date = document.getElementById('waReqDate');
      if (shortOn()) {
        // wx1-c2: name + phone + passengers are enough; a typed date must still be in range
        if (journeyUsed() && date.value && !date.checkValidity()) return fail('waReqDate', 'waReqDateError');
      } else {
        if (!date.value || !date.checkValidity()) return fail('waReqDate', 'waReqDateError');
        if (!val('waReqPoint')) return fail('waReqPoint', 'waReqPointError');
      }
    }
    if (reqType === 'correction' && !/^[A-Z0-9-]{5,40}$/i.test(val('waReqPnr'))) return fail('waReqPnr', 'waReqPnrError');
    if (reqType !== 'booking' && !val('waReqNote')) return fail('waReqNote', reqType === 'correction' ? 'waReqFixNote' : 'waReqNeedNote');
    return true;
  }
  if (req) {
    req.addEventListener('click', function (e) { var b = e.target.closest('[data-wareq]'); if (b) setReqType(b.getAttribute('data-wareq')); });
    document.getElementById('waReqDirection').addEventListener('change', pointLabel);
    // wx1-c2: a change inside the folded date / pickup marks it as the person's own answer
    var waJourney = document.getElementById('waReqJourney');
    if (waJourney) waJourney.addEventListener('change', function () { waJourney.dataset.touched = '1'; });
    /* 5 Oct 2026: the wa.me "Continue in WhatsApp" row is gone (owner: only the
       API button) — kept guarded in case an old cached page still has it. */
    var waBookLink = document.getElementById('waBookLink');
    if (waBookLink) waBookLink.addEventListener('click', function (e) {
      if (!validateRequest()) { e.preventDefault(); return; }
      if (!officeNum()) { e.preventDefault(); say(t('waReqUnavailable'), true); return; }
      this.href = waUrl(officeNum(), composeBooking());
    });
    req.addEventListener('submit', function (e) {
      e.preventDefault();
      var go = document.getElementById('waReqGo');
      if ((go && go.disabled) || !validateRequest()) return;
      var note = val('waReqNote');
      if (reqType === 'correction') note = 'Correct my ticket. PNR: ' + val('waReqPnr').toUpperCase() + '\n' + note;
      // wx1: Rupaidiha -> Gujarat - the Nepal pickup the person chose, only when the journey section was used
      if (reqType === 'booking' && journeyUsed() && val('waReqDirection') === 'toIndia' && npPick()) note = 'Pickup: ' + npPick() + (note ? '\n' + note : '');
      var body = { type: reqType === 'booking' ? 'booking' : 'help', name: val('waReqName'), phone: contactPhone(), note: note.slice(0, 300) };
      if (reqType === 'booking') { body.direction = journeyUsed() ? (val('waReqDirection') === 'toIndia' ? 'back' : 'go') : ''; body.date = journeyUsed() ? val('waReqDate') : ''; body.point = journeyUsed() ? val('waReqPoint') : ''; body.pax = val('waReqPax') || '1'; }
      var label = go ? go.textContent : '';
      if (go) { go.disabled = true; go.textContent = t('waReqBusy'); }
      shgApi.post('/wa-request.php', body).then(function (d) {
        var ok = !!(d && (d.sent || d.ticket));
        say(ok ? t('waReqSent') + (d.ticket ? ' · ' + String(d.ticket).replace(/[^A-Z0-9-]/gi, '') : '') : t('waReqFail'), !ok);
      }).catch(function (err) {
        say((err && err.status !== 422 && err.message) || t('waReqNeed'), true);
      }).then(function () { if (go) { go.disabled = false; go.textContent = label; } });
    });
  }
  var sb = document.getElementById('waBookBtn');
  if (sb) sb.addEventListener('click', function () {
    if (req) {
      delete req.dataset.tripFilled;
      document.getElementById('waReqDate').value = val('dateInput');
    }
    if (!req || !openSheet()) return;
    setReqType('booking');
    var n = document.getElementById('waReqName');
    if (n && !n.value) { try { n.focus({ preventScroll: true }); } catch (e) {} }
  });
  document.querySelectorAll('[data-wa-open]').forEach(function (button) {
    button.addEventListener('click', function () {
      setReqType(button.getAttribute('data-wa-open')); openSheet();
      document.getElementById('waReqName').focus({ preventScroll: true });
    });
  });
  /* The ticket's "✏️ Request correction" (8 Oct 2026, D6-11): this same sheet
     on its correction tab with the PNR already filled in. Still only a
     message to the office — nothing is changed automatically. */
  window.shgOpenWaReq = function (tp, pnr) {
    if (!req || !openSheet()) return false;
    setReqType(tp);
    var pi = document.getElementById('waReqPnr');
    if (pi && pnr) pi.value = String(pnr).toUpperCase();
    var f = document.getElementById(pnr ? 'waReqNote' : 'waReqName');
    if (f) { try { f.focus({ preventScroll: true }); } catch (e) {} }
    return true;
  };

  /* Digital visiting card — share the picture. */
  document.addEventListener('click', function (e) {
    var b = e.target.closest('[data-vc-share]'); if (!b) return;
    var lang = b.getAttribute('data-vc-share') === 'ne' ? 'ne' : 'en';
    var file = '/assets/img/card-' + lang + '.jpg';
    var url = location.origin + file;
    /* 9 Oct 2026: the card's text from the site facts - every listed office
       and the Nepal office people, the numbers Admin holds (never a typed copy). */
    var F = window.FACTS || {};
    var offs = (F.offices || []).filter(function (o) { return o && o.phone && o.status === 'open'; });
    var inOffs = offs.filter(function (o) { return o.country !== 'NP'; }).map(function (o) { return o.name + ' ' + o.phone; });
    var npNums = offs.filter(function (o) { return o.country === 'NP'; }).map(function (o) { return o.phone; });
    ((window.SHG_BOOT && window.SHG_BOOT.npTeam) || []).forEach(function (p) {
      if (p && p.key !== 'ceo' && p.country === 'NP' && p.phone && npNums.indexOf(p.phone) < 0) npNums.push(p.phone);
    });
    var site = String(fact('brand.web', '') || location.host).replace(/^https?:\/\//, '');
    var text = '🚌 ' + String(fact('brand.name', CONFIG.company.name)) + ' — India ⇄ Nepal bus\n'
      + (inOffs.length ? '📞 ' + inOffs.join(' · ') + '\n' : '📞 ' + CONFIG.phone + '\n')
      + (npNums.length ? '🇳🇵 Nepal: ' + npNums.join(' · ') + '\n' : '')
      + '🌐 https://' + site + '\n' + url;
    var fallback = function () { window.open('https://wa.me/?text=' + encodeURIComponent(text), '_blank', 'noopener'); };
    if (navigator.share && navigator.canShare) {
      fetch(file).then(function (r) { return r.blob(); }).then(function (blob) {
        var f = new File([blob], 'S-Hari-Global-card-' + lang + '.jpg', { type: 'image/jpeg' });
        if (navigator.canShare({ files: [f] })) return navigator.share({ files: [f], text: text, title: 'S Hari Global — visiting card' });
        return navigator.share({ text: text, url: url });
      }).catch(function (err) { if (!err || err.name !== 'AbortError') fallback(); });
    } else {
      fallback();
    }
  });
})();

/* Public "Book this bus" link (Bus Routine page, 31 Oct 2026):
   /?from=Surat&to=Rupaidiha&date=YYYY-MM-DD fills the search and runs it,
   so the passenger lands straight on that day's one bus. Staff sessions are
   handled by 14-counter.js (same params), so this stays out of their way. */
(function () {
  try { if (window.SHG_BOOT && window.SHG_BOOT.staff) return; } catch (e) {}
  var p = new URLSearchParams(location.search);
  var want = { from: p.get('from') || '', to: p.get('to') || '', date: p.get('date') || '' };
  if (!want.from || !want.to || !/^\d{4}-\d{2}-\d{2}$/.test(want.date)) return;
  /* pro1 (24 Dec 2026): the one-tap card reads this day and direction itself (43-onetap.js, OT_Q); running the hidden old
     search only bounced the passenger back to the home page. The address is cleaned so a reload starts fresh. */
  if (document.documentElement.classList.contains('ot-cust-on')) {
    window.OT_Q = window.OT_Q || location.search;
    try { history.replaceState(null, '', location.pathname + location.hash); } catch (e) {}
    return;
  }
  function pick(sel, v) {
    if (!sel) return false;
    var k = townKeyJS(v);
    for (var i = 0; i < sel.options.length; i++) {
      var o = sel.options[i];
      if (o.value === v || townKeyJS(o.value) === k || townKeyJS(o.textContent || '') === k) {
        sel.value = o.value;
        try { sel.dispatchEvent(new Event('change', { bubbles: true })); } catch (e) {}
        return true;
      }
    }
    return false;
  }
  var tries = 0;
  var timer = setInterval(function () {
    tries++;
    var fs = document.getElementById('fromSel'), ts = document.getElementById('toSel');
    var di = document.getElementById('dateInput'), form = document.getElementById('searchForm');
    if (!fs || !ts || !di || !form || fs.options.length === 0) { if (tries > 40) clearInterval(timer); return; }
    clearInterval(timer);
    var ok = pick(fs, want.from);
    ok = pick(ts, want.to) && ok;
    di.value = want.date;
    try { di.dispatchEvent(new Event('change', { bubbles: true })); } catch (e) {}
    try { history.replaceState(null, '', location.pathname + location.hash); } catch (e) {}
    // A short pause lets the picker finish repainting from the changes above
    // (the first load was submitting before it settled).
    if (ok) { setTimeout(function () { try { form.dispatchEvent(new Event('submit', { bubbles: true, cancelable: true })); } catch (e) {} }, 800); }
  }, 250);
})();
