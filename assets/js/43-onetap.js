/* =====================================================================
 * ot1 (owner 4 Dec 2026) - एक क्लिक टिकट · ONE-TAP TICKET, the same card
 * on every selling desk (admin, counter, agent). ES5, no dependencies.
 *
 *   नाम + मोबाइल  ->  api/quick-ticket.php {action:'bot'}  (TicketBot::suggest:
 *   history, ♂/♀ from the name (NameGuess), next catchable bus, pickup, the
 *   safest free seat, fare)  ->  ONE button  ->  {action:'sell'} (QuickTicket::
 *   sell -> BookingService::create, every rule as before)  ->  the ticket
 *   prints out of the slot with an animation.
 *
 * Everything the AI picked is a chip the desk MAY tap to change (⇄ route,
 * today / tomorrow, ♂/♀, 👥 − +), never a field it has to fill.
 * Config: window.OT_CFG from admin/_onetap.php.
 * ===================================================================== */
(function (w, d) {
  'use strict';
  var C = w.OT_CFG, root = d.getElementById('otCard');
  /* ot1c: the customer home (app.template.html #otCard inside #quickTicket) - the SAME card in customer
     mode: customer_plan / customer_sell, the app's own COD-OTP sheet, booking list and ticket screen
     (05-router.js shgOneTapCust / shgQtAdopt). No desk, agent or discount. */
  if (!C && root && typeof w.shgOneTapCust === 'function' && w.shgOneTapCust()) {
    var BU = (w.SHG_BOOT && w.SHG_BOOT.user) || {};
    C = { cust: true, me: BU, cc: '', agents: [], disc: 0, dir: '', cur: 'INR', rate: 1 };
    root.hidden = false;
    var qsec = d.getElementById('quickTicket'), qwrap = d.getElementById('quick-ticket'), sbk = d.getElementById('smartBook');
    if (qsec) qsec.classList.add('ot-cust');
    d.documentElement.classList.add('ot-cust-on');
    /* the card takes SmartBook's place on the home; SmartBook (own seat, ID, many travellers) is one tap away */
    if (qwrap && sbk && sbk.parentNode) {
      sbk.parentNode.insertBefore(qwrap, sbk);
      if (!d.getElementById('otMore')) {
        var mb = d.createElement('button');
        mb.type = 'button'; mb.className = 'ot-more ot-more--cust'; mb.id = 'otMore'; mb.setAttribute('aria-expanded', 'false');
        mb.appendChild(d.createTextNode('🪑 सिट आफैँ छान्नुहोस् · Choose my own seat '));
        var ms = d.createElement('small'); ms.textContent = '(सिट-म्याप · धेरै यात्री)'; mb.appendChild(ms);
        sbk.parentNode.insertBefore(mb, sbk);
      }
    }
  }
  if (!C || !root || root.getAttribute('data-ready')) return;
  root.setAttribute('data-ready', '1');

  var API = '/api/quick-ticket.php';
  /* mg3-p4: asked at each use - the in-app Motion switch (html[data-motion=reduced]) can change any time */
  function RMf() {
    try {
      if (d.documentElement.getAttribute('data-motion') === 'reduced') return true;
      return !!(w.matchMedia && w.matchMedia('(prefers-reduced-motion: reduce)').matches);
    } catch (e) { return false; }
  }

  function store(k, v) {
    try {
      if (v === undefined) return w.localStorage.getItem('ot_' + k);
      w.localStorage.setItem('ot_' + k, v);
    } catch (e) { /* private mode */ }
    return null;
  }
  function h(tag, attrs, kids) {
    var had = typeof tag !== 'string', el = had ? tag : d.createElement(tag), k;   // an element that is already in the page keeps its attributes and value
    if (attrs) for (k in attrs) if (attrs.hasOwnProperty(k) && attrs[k] !== null && attrs[k] !== undefined && attrs[k] !== false) {
      if (k === 'text') el.textContent = attrs[k];
      else if (k === 'on') { var ev; for (ev in attrs.on) if (attrs.on.hasOwnProperty(ev)) el.addEventListener(ev, attrs.on[ev]); }
      else if (!had) el.setAttribute(k, attrs[k] === true ? '' : attrs[k]);
    }
    add(el, kids);
    return el;
  }
  function add(el, kids) {
    if (kids === null || kids === undefined || kids === false) return el;
    if (Object.prototype.toString.call(kids) !== '[object Array]') kids = [kids];
    for (var i = 0; i < kids.length; i++) {
      var c = kids[i];
      if (c === null || c === undefined || c === false || c === '') continue;
      if (Object.prototype.toString.call(c) === '[object Array]') add(el, c);
      else el.appendChild(typeof c === 'object' ? c : d.createTextNode(String(c)));
    }
    return el;
  }
  function money(v) {
    v = Math.round(+v || 0);
    var s = String(v), x = s.length > 3 ? s.slice(0, -3).replace(/\B(?=(\d{2})+(?!\d))/g, ',') + ',' + s.slice(-3) : s;
    return '₹' + x;
  }
  /* a Nepal window (OT_CFG.cur NPR) sees रू first, ₹ beside it */
  function cash(v) {
    if (C.cur !== 'NPR' || !(+C.rate > 0)) return money(v);
    return money(Math.round((+v || 0) * C.rate)).replace('₹', 'रू ') + ' (' + money(v) + ')';
  }
  function t12(hm) {
    var m = /^(\d{1,2}):(\d{2})/.exec(String(hm || ''));
    if (!m) return '';
    var H = +m[1], ap = H < 12 ? 'AM' : 'PM';
    return ((H % 12) || 12) + ':' + m[2] + ' ' + ap;
  }
  function ist(add) {
    var n = new Date(Date.now() + (330 + new Date().getTimezoneOffset()) * 60000 + (add || 0) * 86400000);
    return n.getFullYear() + '-' + ('0' + (n.getMonth() + 1)).slice(-2) + '-' + ('0' + n.getDate()).slice(-2);
  }
  function digits(v) { return String(v || '').replace(/\D/g, ''); }
  /* tix1 (24 Dec 2026): how far a buyer gets on this card (api/events.php "card": a step and one fixed word, never a name,
     number or PNR). The office's funnel only knew the old search screens, so it was empty for the card that sells. */
  var told = {};
  function track(step, why, every) {
    if (!C.cust || typeof w.shgBeacon !== 'function' || (!every && told[step + why])) return;
    told[step + why] = 1;
    try { w.shgBeacon('card', { step: step, reason: why || '', direction: s.plan ? s.plan.direction : s.dir }); } catch (e) { /* counting never stops a sale */ }
  }
  /* tix1: a person to talk to, wherever the card can not sell */
  function office(msg) {
    var c = (w.SHG_BOOT && w.SHG_BOOT.contact) || {}, tl = String(c.phone || '').replace(/[^\d+]/g, ''), wa = digits(c.wa);
    if (!C.cust || (!tl && !wa)) return null;
    if (wa.length === 10) wa = '91' + wa;
    return h('div', { 'class': 'ot-row' }, [
      tl ? h('a', { 'class': 'ot-chip', href: 'tel:' + tl, style: 'text-decoration:none' }, '📞 अफिस · Call') : null,
      wa ? h('a', { 'class': 'ot-chip', href: 'https://wa.me/' + wa + '?text=' + encodeURIComponent(msg || 'Namaste, bus ticket'), target: '_blank', rel: 'noopener', style: 'text-decoration:none' }, '💬 WhatsApp') : null
    ]);
  }
  /* tix1: the public seat limit is the office's setting, not a fixed 6 */
  function maxSeats() { return C.cust ? Math.max(1, +(((w.SHG_BOOT || {}).settings || {}).max_seats_per_booking) || 6) : Math.max(1, +C.max || 6); }
  /* pro1 (24 Dec 2026): a mobile as people paste it - +91 98765 43210, 0091..., 919876543210, 977 98..., 098... - becomes
     its ten digits and its country. It used to keep the FIRST ten digits, so a pasted 919876543210 sold the ticket to
     9198765432, somebody else's phone. While a number that starts with 91 / 977 is still being typed its digits stay. */
  function tel(v) {
    var x = digits(v).replace(/^0+/, ''), cc = '';
    /* tix1: a pasted Gulf / Malaysia number (+971 50 123 4567) was cut to ten digits - a stranger's Indian mobile. Refused whole. */
    if (/^\s*(\+|00)/.test(String(v || '')) ? x.length > 5 && !/^(91|977)/.test(x) : x.length > 11 && !/^(91|977)/.test(x)) return { d: '', cc: '', foreign: true };
    if (x.length > 10) {
      if (x.slice(0, 3) === '977') { if (x.length >= 13) { cc = 'NP'; x = x.slice(3, 13); } }
      else if (x.slice(0, 2) === '91') { if (x.length >= 12) { cc = 'IN'; x = x.slice(2, 12); } }
      else x = x.slice(0, 10);
    }
    return { d: x, cc: cc };
  }

  /* ---------------- state ---------------- */
  var q = (function () { try { return new URLSearchParams(w.OT_Q || w.location.search); } catch (e) { return null; } })();   // OT_Q: the address as the page opened (05-router.js clears it)
  /* pro1: "book this day" links - /?from=&to=&date= (routine), /?dir=&town=&date= (route pages, ads) - used to fill the
     hidden old form only; this card kept its own day and direction, and one tap sold the wrong bus. */
  function lastDay() { var n = C.days || ((w.SHG_BOOT || {}).settings || {}).booking_horizon_days; return ist(Math.max(1, +n || 30)); }   // the last day on sale
  var land = (function () {
    var g = function (k) { return C.cust && q ? String(q.get(k) || '').trim().toLowerCase() : ''; }, o = { dir: '', date: '', town: '' };
    var way = g('dir'), np = /^(rupaidiha|nepalgunj|kohalpur|nepal)/;
    if (/^(back|return|toindia|nepal|np)$/.test(way)) o.dir = 'toIndia';
    else if (/^(go|going|tonepal|india|in)$/.test(way)) o.dir = 'toNepal';
    else if (g('from') && g('to')) o.dir = np.test(g('from')) ? 'toIndia' : np.test(g('to')) ? 'toNepal' : '';
    if (/^\d{4}-\d{2}-\d{2}$/.test(g('date')) && g('date') >= ist(0) && g('date') <= lastDay()) o.date = g('date');
    if (o.dir === 'toNepal' && way) o.town = String(q.get('town') || '').trim().slice(0, 60);
    return o;
  }());
  var s = {
    name: q && q.get('cname') ? String(q.get('cname')).slice(0, 80) : (C.cust && C.me && C.me.name ? String(C.me.name).slice(0, 80) : ''),
    phone: q && q.get('cphone') ? tel(q.get('cphone')).d.slice(0, 10) : (C.cust && C.me && C.me.phone ? digits(C.me.phone).slice(-10) : ''),
    board: land.town, pickOpen: false,   // 📍 '' = the AI's pickup; a tapped stop is sent as "boarding"
    /* pro1: a desk never starts from the last passenger's country or agent - every walk-in would inherit them */
    cc: (C.cust && store('cc')) || C.cc || 'IN', ccTouched: false,
    agent: C.own || C.company || '', pay: '',
    gender: null, gTouched: false, seats: 1, dir: land.dir || C.dir || '',
    date: q && /^\d{4}-\d{2}-\d{2}$/.test(q.get('sbdate') || '') && q.get('sbdate') >= ist(0) ? q.get('sbdate') : land.date,   // Nepal counter "book this bus" (?sbdate=)
    data: null, plan: null, loading: false, err: '', seq: 0, busy: false,
    disc: 0, discOpen: !!(q && q.get('disc') === '1'), res: null   // ?disc=1 (the "ticket with discount" tiles) opens the box
  };
  /* mg3-p4: the customer card starts from the onboarding's / last ticket's shg:pax (PaxMemory, 07-checkout.js)
     while its own Name and Mobile are BOTH empty - as SmartBook's paxSeed (27-smartbook.js). Never on a desk. */
  function paxSeed() {
    if (!C.cust || s.name.trim() || digits(s.phone)) return false;
    var r = null;
    try { r = JSON.parse(w.localStorage.getItem('shg:pax') || 'null'); } catch (e) { r = null; }
    var p0 = r && Object.prototype.toString.call(r.people) === '[object Array]' && r.people[0];
    if (!p0 || !digits(r.phone)) return false;
    s.name = String(p0.name || '').slice(0, 80);
    s.phone = digits(r.phone).slice(-10);
    if (r.country === 'NP' || r.country === 'IN') s.cc = r.country;
    return true;
  }
  paxSeed();

  /* ---------------- ob1 (owner 5 Dec 2026): where the phone is ----------------
     "Nepal bata kholexi Nepal -> India, India bata kholexi India -> Nepal, najik ko thau".
     1) the phone's time zone sets the direction (Asia/Kathmandu -> toIndia, Asia/Kolkata -> toNepal)
        and a Nepal phone starts on +977; 2) the GPS (already allowed, or asked on the first tap in
        the card) is sent as "near": the server then takes the direction of the nearest pickup and
        the nearest stop itself; 3) no GPS -> the stop that earned the most (server). Customer only. */
  s.near = ''; s.dirAuto = false; s.geoBusy = false; s.geoAsked = false; s.geoDenied = false;
  function tzZone() { try { return String(Intl.DateTimeFormat().resolvedOptions().timeZone || ''); } catch (e) { return ''; } }
  if (C.cust) {
    var tz0 = tzZone(), tzNp = /Kathmandu|Katmandu/.test(tz0), tzIn = /Kolkata|Calcutta/.test(tz0);
    if (!s.dir && !s.date && (tzNp || tzIn)) { s.dir = tzNp ? 'toIndia' : 'toNepal'; s.dirAuto = true; }
    if (tzNp && !store('cc') && !digits(s.phone)) s.cc = 'NP';
    try { var g0 = w.sessionStorage.getItem('ot_near'); if (g0 && /^-?\d{1,2}\.\d+,-?\d{1,3}\.\d+$/.test(g0)) s.near = g0; } catch (e) { /* private mode */ }
  }
  function geoOk() { return !!(C.cust && w.navigator.geolocation && w.isSecureContext !== false); }
  function geoGo(byTap) {
    if (!geoOk() || s.geoBusy) return;
    s.geoBusy = true; s.geoAsked = true;
    if (byTap) paintAi();
    try {
      w.navigator.geolocation.getCurrentPosition(function (pos) {
        s.geoBusy = false; s.geoDenied = false;
        var v = pos.coords.latitude.toFixed(4) + ',' + pos.coords.longitude.toFixed(4);
        try { w.sessionStorage.setItem('ot_near', v); } catch (e) { /* private mode */ }
        if (v === s.near && !byTap) return;
        s.near = v;
        if (!s.board && !s.busy && !s.res) ask(0); else paintAi();
      }, function () { s.geoBusy = false; s.geoDenied = true; paintAi(); },
      { enableHighAccuracy: false, timeout: 10000, maximumAge: 600000 });
    } catch (e) { s.geoBusy = false; }
  }
  /* already allowed -> silently now; never asked -> on the first tap inside the card (a prompt
     on page load is refused by most people and some browsers) */
  function geoAuto() {
    if (!geoOk()) return;
    try {
      if (w.navigator.permissions && w.navigator.permissions.query) {
        w.navigator.permissions.query({ name: 'geolocation' }).then(function (st) {
          if (st.state === 'granted') geoGo(false);
          else if (st.state === 'denied') s.geoDenied = true;
        }, function () { /* no Permissions API for geolocation */ });
      }
    } catch (e) { /* old browser */ }
  }
  function geoFirstTap() { if (geoOk() && !s.geoAsked && !s.geoDenied && !s.near && !s.board) geoGo(false); }

  /* ---------------- network ---------------- */
  function post(body, again) {
    if (C.cust) {   // the app's own client (CSRF, session, errors with .fields / .data)
      return shgApi.post('/quick-ticket.php', body).then(function (data) {
        return { status: 200, j: { ok: true, data: data } };
      }, function (e) {
        return { status: (e && e.status) || 0, err: e, j: { ok: false, error: (e && e.message) || 'नेट छैन · No network', fields: e && e.fields, data: e && e.data } };
      });
    }
    /* tix1: a stalled line left the desk on "टिकट छापिँदै…" for ever; reloading and typing again could cut a second ticket.
       Now it gives up, says so, and the next tap carries the same sale key (one ticket). */
    var ctl = w.AbortController ? new AbortController() : null, tmo = ctl ? setTimeout(function () { ctl.abort(); }, body.action === 'sell' ? 30000 : 12000) : 0;
    return fetch(API, {
      method: 'POST', credentials: 'same-origin', signal: ctl ? ctl.signal : undefined,
      headers: { 'Content-Type': 'application/json', 'X-CSRF-Token': C.csrf || '' },
      body: JSON.stringify(body)
    }).then(function (r) {
      if (tmo) clearTimeout(tmo);
      if (r.status === 419 && !again) {   /* pro1: the page is older than the login's form key - the live key, then once more (a 419 is refused before any work) */
        return fetch('/api/csrf.php', { credentials: 'same-origin' }).then(function (c) { return c.json(); }).then(function (c) {
          if (c && c.data && c.data.csrf) C.csrf = c.data.csrf;
          return post(body, true);
        });
      }
      return r.json().then(function (j) { return { status: r.status, j: j || {} }; }, function () { return { status: r.status, j: { ok: false, error: 'Server error (' + r.status + ')' } }; });
    });
  }

  var tmr = 0;
  function ask(delay) {
    clearTimeout(tmr);
    tmr = setTimeout(think, delay === undefined ? 450 : delay);
  }
  var asked = null, askedAt = 0, closeTmr = 0;
  /* tix1: the plan on the screen answers THIS day / direction / pickup / number of people. After a tap on भोलि or + the old
     plan stays drawn until the new one comes; selling it then cut a ticket for the wrong day or for one person too few. */
  function tripKey() { return [s.dir, s.date, s.board, s.seats].join('|'); }
  function stale() { return !!s.plan && (s.planKey !== tripKey() || (!C.cust && digits(s.phone).length === 10 && s.planPhone !== digits(s.phone))); }   /* desk: Enter right after the last digit must not beat "this number already has a ticket" */
  function think() {
    var my = ++s.seq, myKey = tripKey(), nowQ = { dir: s.dir, date: s.date, pickup: s.board, seats: s.seats, gender: s.gTouched ? s.gender : '' }, kq;
    if (asked) for (kq in nowQ) if (nowQ[kq] !== asked[kq]) track('change', kq);
    asked = nowQ; askedAt = Date.now();
    s.loading = true; s.err = ''; paintAi();
    var ph = digits(s.phone);
    post({
      action: C.cust ? 'customer_plan' : 'bot', lang: 'ne',
      name: s.name.trim(), phone: ph.length >= 8 && ph.length <= 10 ? ph : '', country: C.cust || s.ccTouched ? s.cc : '',   // pro1: a desk's untouched +91 is not a choice - the number's own earlier tickets decide
      seats: s.seats, gender: s.gTouched ? (s.gender || '') : '',
      direction: s.dir, date: s.date, boarding: s.board, agentCode: C.cust ? '' : s.agent,
      near: C.cust && !s.board ? s.near : '', dirAuto: C.cust && s.dirAuto && !!s.near
    }).then(function (x) {
      if (my !== s.seq) return;
      s.loading = false;
      var j = x.j;
      if (C.cust && j.ok && j.data) j.data = { plan: j.data, fields: j.data.fields || {}, prefill: j.data.prefill || {}, duplicate: null };
      /* a link's own date with no bus on sale (closed, cancelled): the next bus once, and the date chip shows which day that is */
      if ((!j.ok || !j.data) && land.date && s.date === land.date) { land.date = ''; s.date = ''; return ask(0); }
      if (!j.ok || !j.data) { s.data = null; s.plan = null; s.err = j.error || 'AI ले बस भेटेन · No bus found'; return paintAi(); }
      s.data = j.data; s.plan = j.data.plan || null; s.planKey = myKey; s.planPhone = ph;
      if (!s.plan) s.err = j.data.planError || 'अहिले बेच्न मिल्ने बस छैन · No bus on sale right now';
      if (s.plan) land.date = '';
      track('seen', s.plan ? '' : 'noplan');
      watchClose();
      var f = j.data.fields || {};
      if (!s.gTouched) s.gender = f.gender && f.gender.value ? f.gender.value : null;
      /* a known number brings its name (the desk; a signed-in passenger their own) */
      if (!s.name.trim() && f.name && f.name.source === 'history' && f.name.value && el.name) { s.name = el.name.value = String(f.name.value); paintGo(); }
      if (!s.ccTouched && f.country && f.country.source === 'history' && (f.country.value === 'NP' || f.country.value === 'IN') && f.country.value !== s.cc) {
        s.cc = f.country.value; paintCc();
      } else if (!C.cust && !s.ccTouched && !(f.country && f.country.source === 'history') && s.cc !== (C.cc || 'IN')) {
        s.cc = C.cc || 'IN'; paintCc();   // pro1: the number changed to one nobody knows: back to this desk's own country
      }
      paintAi();
    }, function () {
      if (my !== s.seq) return;
      s.loading = false; s.err = 'नेट छैन · No network'; if (stale()) s.plan = null; paintAi(); paintGo();
    });
  }

  /* tix1: today's sale ends while the page is open (or the phone was in a pocket) - the card asks again by itself */
  function watchClose() {
    clearTimeout(closeTmr);
    var c = s.plan && s.plan.clockSoon, ms = c && +c.closesAt ? +c.closesAt * 1000 - Date.now() + 1500 : 0;
    if (ms > 0 && ms < 43200000) closeTmr = setTimeout(function () { if (!s.busy && !s.res) ask(0); }, ms);
  }
  d.addEventListener('visibilitychange', function () {
    if (d.visibilityState === 'visible' && C.cust && askedAt && !s.busy && !s.res && !s.loading && Date.now() - askedAt > 600000) ask(0);
  });

  /* ---------------- the card ---------------- */
  var el = {};
  function build() {
    /* hf1 (20 Dec 2026): the customer home already has the card's head (logo + title) in the page, painted in the first frame.
       Keep that same element in its place (not even moved): a rebuilt title would count as a new, later largest paint (LCP). */
    var head0 = root.firstElementChild && root.firstElementChild.className === 'ot-head' ? root.firstElementChild : null;
    /* pro1 (24 Dec 2026): so are the name and mobile fields - the SAME elements stay (never moved), with what was typed
       before this script arrived and the cursor in them. */
    var body0 = C.cust && head0 && head0.nextElementSibling && head0.nextElementSibling.className === 'ot-body' && d.getElementById('otName') && d.getElementById('otPhone') ? head0.nextElementSibling : null;
    while (root.lastChild && root.lastChild !== (body0 || head0)) root.removeChild(root.lastChild);
    var agentRow = null;
    if (C.cust) {
      agentRow = null;
    } else if (C.own) {
      agentRow = h('div', { 'class': 'ot-agent ot-agent--own' }, ['🔒 ', h('b', { text: C.own }), ' · ', C.ownName || '']);
    } else if (!C.counter || (C.agents && C.agents.length)) {
      el.agSel = h('select', { id: 'otAgent', 'aria-label': 'एजेन्ट · Agent', on: { change: function () { s.agent = el.agSel.value; paintGo(); } } });
      var seen = {};
      add(el.agSel, h('option', { value: C.company, text: '🏢 कम्पनी · Company (' + C.company + ')' }));
      seen[C.company] = 1;
      for (var i = 0; i < (C.agents || []).length; i++) {
        var a = C.agents[i];
        if (seen[a.code]) continue; seen[a.code] = 1;
        add(el.agSel, h('option', { value: a.code, text: a.code + ' · ' + a.name + (a.city ? ' · ' + a.city : '') }));
      }
      if (!seen[s.agent]) s.agent = C.company;
      el.agSel.value = s.agent;
      agentRow = h('label', { 'class': 'ot-agent', 'for': 'otAgent' }, [h('span', { text: '👤 एजेन्ट · Agent' }), el.agSel]);
    }

    if (body0) {
      var n0 = d.getElementById('otName'), p0 = d.getElementById('otPhone'), cc0 = root.getAttribute('data-cc0');
      if (n0.value.trim()) s.name = n0.value.slice(0, 80); else n0.value = s.name;
      if (p0.value) { var t0 = tel(p0.value); s.phone = t0.d.slice(0, 10); if (t0.cc && !cc0) cc0 = t0.cc; }
      if (p0.value !== s.phone) p0.value = s.phone;
      if (cc0 === 'NP' || cc0 === 'IN') { s.cc = cc0; s.ccTouched = true; store('cc', cc0); }
    }
    el.name = h(body0 ? d.getElementById('otName') : 'input', { id: 'otName', 'class': 'ot-in', autocomplete: C.cust ? 'name' : 'off', autocapitalize: 'words', maxlength: '80', placeholder: 'जस्तै: Sita Sharma', enterkeyhint: 'next', value: s.name,
      on: { focus: geoFirstTap, input: function () { track('typed', ''); s.name = el.name.value; if (!s.gTouched) ask(); paintGo(); }, keydown: function (e) { if (e.key === 'Enter') { e.preventDefault(); el.phone.focus(); } } } });
    el.cc = body0 ? body0.querySelector('.ot-cc') : h('div', { 'class': 'ot-cc', role: 'group', 'aria-label': 'देश कोड · Country code' }, [
      h('button', { type: 'button', 'data-cc': 'IN', on: { click: function () { setCc('IN'); } } }, '🇮🇳 +91'),
      h('button', { type: 'button', 'data-cc': 'NP', on: { click: function () { setCc('NP'); } } }, '🇳🇵 +977')
    ]);
    el.phone = h(body0 ? d.getElementById('otPhone') : 'input', { id: 'otPhone', 'class': 'ot-in', type: 'tel', inputmode: 'numeric', autocomplete: C.cust ? 'tel-national' : 'off', maxlength: '18', placeholder: '98XXXXXXXX', enterkeyhint: 'go', value: s.phone,
      on: { focus: geoFirstTap, input: function () {
        var t = tel(el.phone.value);
        if (el.phone.value !== t.d) el.phone.value = t.d;
        s.phone = t.d;
        if (t.cc && t.cc !== s.cc) { s.cc = t.cc; s.ccTouched = true; paintCc(); }
        if (s.phone.length === 10 || s.phone.length === 0) ask(250); paintGo();
        s.foreign = !!t.foreign;
        if (t.foreign) showErr('🌍 यो नम्बर भारत / नेपालको होइन — +91 वा +977 को नम्बर राख्नुहोस्' + (C.cust ? '' : ', वा खाली छोडेर टिकट सेयर गर्नुहोस्') + ' · Only an Indian or Nepali mobile');
        else if (el.err.textContent.indexOf('🌍') > -1) showErr('');
      },
            keydown: function (e) { if (e.key === 'Enter') { e.preventDefault(); sell(); } } } });

    if (body0) {
      el.cc.children[0].addEventListener('click', function () { setCc('IN'); });
      el.cc.children[1].addEventListener('click', function () { setCc('NP'); });
    }
    el.ai = body0 ? body0.querySelector('.ot-ai') : h('div', { 'class': 'ot-ai', 'aria-live': 'polite' });
    el.disc = body0 ? body0.querySelector('.ot-disc') : h('div', { 'class': 'ot-disc' });
    if (body0) { el.other = h('div', { 'class': 'ot-other', role: 'status', hidden: true }); el.disc.parentNode.insertBefore(el.other, el.disc); }
    el.err = h('p', { 'class': 'ot-err', role: 'alert', hidden: true });
    /* adv1 (owner 19-20 Dec 2026): "pay only 100+ now, the seat is held" - the amount box (customer, India only) */
    el.adv = h('div', { 'class': 'ot-adv', hidden: true });
    /* tix2: the other people's names (46-pals.js), only with 2+ people. Outside .ot-ai, which is emptied on every plan */
    el.pals = w.SHGPals ? w.SHGPals({ box: 'ot-pals', chip: 'ot-chip', input: 'ot-in' }) : null;
    /* pro1: how the passenger paid at the desk. The card booked every sale as the default (Cash) without saying so: a UPI /
       eSewa sale then stood in the agent's cash due and the counter's drawer looked short. */
    el.pay = C.cust ? null : h('div', { 'class': 'ot-row ot-pay', role: 'group', 'aria-label': 'पैसा कसरी लिनुभयो? · Paid by' });
    el.go = h('button', { type: 'button', 'class': 'ot-go', id: 'otGo', on: { click: sell } });
    el.done = h('div', { 'class': 'ot-done', hidden: true, 'aria-live': 'polite' });

    add(root, [
      head0 ? null : h('div', { 'class': 'ot-head' }, [
        /* tc1: the company logo leads the card, in its own colours */
        h('span', { 'class': 'ot-logo', 'aria-hidden': 'true' }, [h('img', { src: '/assets/img/logo-mark-96h.webp', alt: '', width: '62', height: '32', decoding: 'async' })]),
        h('div', { 'class': 'ot-head-t' }, [
          h('h2', { 'class': 'ot-title' }, ['🎫 टिकट काट्नुहोस् ', h('small', { text: 'One-tap ticket' })]),
          h('p', { 'class': 'ot-sub' }, ['नाम र मोबाइल मात्र — बाँकी ', h('b', { text: 'S Hari AI' }), ' आफैँ मिलाउँछ: बस · सिट · ♂/♀ · भाडा'])
        ])
      ]),
      body0 ? null : h('div', { 'class': 'ot-body' }, [
        h('div', { 'class': 'ot-form' }, [
          agentRow,
          h('label', { 'class': 'ot-l', 'for': 'otName' }, ['👤 यात्रीको नाम ', h('small', { text: '· Name' })]),
          el.name,
          h('label', { 'class': 'ot-l', 'for': 'otPhone' }, ['📱 मोबाइल ', h('small', { text: '· WhatsApp ticket' })]),
          h('div', { 'class': 'ot-tel' }, [el.cc, el.phone]),
          (el.other = h('div', { 'class': 'ot-other', role: 'status', hidden: true })),
          el.disc
        ]),
        el.ai
      ]),
      el.pals ? el.pals.el : null,
      el.adv,
      el.pay,
      el.err,
      el.go,
      (el.rule = C.cust ? h('div', { id: 'otRule', style: 'margin:10px 2px 0;font-size:12px;line-height:1.5;color:#475569;min-height:72px' }) : null),   /* pro1: room kept, so it never moves the page */
      el.done
    ]);
    paintCc(); paintPay(); paintDisc(); paintAi(); paintGo();
  }

  /* app1226: the page knows the card is in use - no reload, install sheet or permission card over it (13-, 17-, 25-*.js, template) */
  ['pointerdown', 'input'].forEach(function (k) { root.addEventListener(k, function (e) { if (e.isTrusted !== false) w.SHG_IN_USE = true; }, true); });

  var PAYS = [['cash', '💵 नगद · Cash'], ['upi', '📲 UPI'], ['esewa', '🟢 eSewa']];
  /* app1226: a desk shows only the money it may take (admin/counter-desks.php) - UPI at a cash-only Nepal window was refused after the tap */
  if (C.pays && C.pays.length) PAYS = PAYS.filter(function (x) { return C.pays.indexOf(x[0]) > -1; });
  function payNow() {
    var v = s.pay || C.pay || 'cash';
    return C.pays && C.pays.length && C.pays.indexOf(v) < 0 ? C.pays[0] : v;
  }
  function payName() { for (var i = 0; i < PAYS.length; i++) if (PAYS[i][0] === payNow()) return PAYS[i][1]; return '🏦 Bank'; }
  function paintPay() {
    if (!el.pay) return;
    el.pay.textContent = '';
    PAYS.forEach(function (x) {
      var on = payNow() === x[0], b = chip(x[1], function () { s.pay = x[0]; paintPay(); paintDisc(); paintGo(); }, on ? 'is-on' : '');
      b.setAttribute('aria-pressed', on ? 'true' : 'false');
      add(el.pay, b);
    });
  }
  /* the agent this sale goes to, in words on the button (nothing for a login that sells on its own code) */
  function agentName() {
    if (C.cust || C.own || !el.agSel) return '';
    return s.agent && s.agent !== C.company ? ' · 👤 ' + s.agent : ' · 🏢 कम्पनी';
  }

  function setCc(v) { s.cc = v; s.ccTouched = true; if (C.cust) store('cc', v); paintCc(); ask(150); }
  function paintCc() {
    if (!el.cc) return;
    var b = el.cc.children;
    for (var i = 0; i < b.length; i++) {
      var on = b[i].getAttribute('data-cc') === s.cc;
      b[i].className = on ? 'on' : '';
      b[i].setAttribute('aria-pressed', on ? 'true' : 'false');
    }
  }

  function chip(label, onTap, extra) {
    return h('button', { type: 'button', 'class': 'ot-chip' + (extra ? ' ' + extra : ''), on: { click: onTap } }, label);
  }

  /* the AI's live ticket stub */
  var last = null, shownOnce = false;   // mg3-p4: what the stub showed last (fare, seats, pickup) - a change flashes once
  function paintAi() {
    var box = el.ai;
    if (!box) return;
    var p = s.plan;
    /* p2e: the card keeps its height while the next plan is fetched - it used to fold up and push the page down again */
    if (box.style) box.style.minHeight = s.loading && !p && box.firstChild ? box.offsetHeight + 'px' : '';
    box.textContent = '';
    if (s.loading && !p) {
      add(box, h('div', { 'class': 'ot-stub is-think' }, [h('p', { 'class': 'ot-think' }, ['🤖 S Hari AI सोच्दै छ', h('span', { 'class': 'ot-dots' }, [h('i'), h('i'), h('i')])]), h('div', { 'class': 'ot-skel' }), h('div', { 'class': 'ot-skel ot-skel--s' })]));
      paintGo();
      return;
    }
    if (!p) {
      add(box, h('div', { 'class': 'ot-stub is-bad' }, [h('p', { text: '⚠️ ' + (s.err || 'AI ले बस भेटेन') }), chip('🔄 फेरि हेर्नुहोस् · Retry', function () { ask(0); }),
        s.seats > 1 ? chip('👥 − ' + (s.seats - 1) + ' जना', function () { s.seats--; ask(0); }) : null]));   /* tix1: a party that does not fit can be made smaller here */
      /* never a dead end: another day, the next bus or the other direction */
      add(box, h('div', { 'class': 'ot-row' }, [
        s.date ? chip('🚌 अर्को बस · Next bus', function () { s.date = ''; s.board = ''; ask(0); }) : null,
        chip('आज · Today', function () { s.date = ist(0); ask(0); }, s.date === ist(0) ? 'is-on' : ''),
        chip('भोलि · Tmrw', function () { s.date = ist(1); ask(0); }, s.date === ist(1) ? 'is-on' : ''),
        dayChip({ date: s.date || ist(0), dateLabel: s.date }, ist(0), ist(1)),
        chip('⇄', function () { s.dir = s.dir === 'toIndia' ? 'toNepal' : 'toIndia'; s.dirAuto = false; s.date = ''; s.board = ''; ask(0); }, 'ot-chip--swap')
      ]));
      add(box, office('Namaste, ' + s.seats + ' seat'));
      paintGo();
      return;
    }
    var today = ist(0), tom = ist(1), fare = p.fare || {}, f = (s.data && s.data.fields) || {};
    var g = s.gender, gAuto = !s.gTouched && f.gender && f.gender.source && f.gender.source !== 'input' && g;
    var seatsTxt = (p.seatLabels || p.seats || []).join(', ') || '—';

    var gChip = chip(g === 'Female' ? '♀ महिला' : g === 'Male' ? '♂ पुरुष' : '⚧ ♂/♀ ?', function () {
      s.gTouched = true; s.gender = s.gender === 'Male' ? 'Female' : 'Male'; ask(0);
    }, 'ot-chip--g' + (g === 'Female' ? ' is-f' : g === 'Male' ? ' is-m' : ' is-q'));
    gChip.setAttribute('title', 'ट्याप गरेर बदल्नुहोस् · Tap to change');

    var dup = s.data && s.data.duplicate;
    add(box, h('div', { 'class': 'ot-stub' + (s.loading ? ' is-busy' : '') }, [
      h('div', { 'class': 'ot-stub-top' }, [
        h('span', { 'class': 'ot-badge', text: '🤖 AI ले छान्यो · AI pick' }),
        s.loading ? h('span', { 'class': 'ot-dots', 'aria-hidden': 'true' }, [h('i'), h('i'), h('i')]) : null
      ]),
      h('div', { 'class': 'ot-route' }, [
        h('b', { text: p.from }), h('span', { 'class': 'ot-arrow', 'aria-hidden': 'true', text: '→' }), h('b', { text: p.to }),
        chip('⇄', function () { s.dir = p.direction === 'toNepal' ? 'toIndia' : 'toNepal'; s.dirAuto = false; s.date = ''; s.board = ''; s.pickOpen = false; ask(0); }, 'ot-chip--swap')
      ]),
      h('div', { 'class': 'ot-row' }, [
        chip('आज · Today', function () { s.date = today; ask(0); }, p.date === today ? 'is-on' : ''),
        chip('भोलि · Tmrw', function () { s.date = tom; ask(0); }, p.date === tom ? 'is-on' : ''),
        dayChip(p, today, tom)
      ]),
      h('div', { 'class': 'ot-facts' }, [
        h('div', { 'class': 'ot-fact' }, [h('small', { text: '🕐 ' + (p.dateLabel ? String(p.dateLabel).replace(/,? \d{4}$/, '') : 'छुट्ने') }), h('b', { text: t12(p.boardingTime || p.depTime) })]),
        pickFact(p),
        h('div', { 'class': 'ot-fact ot-fact--seat' }, [h('small', { text: '💺 सिट · Seat' }), h('b', { text: seatsTxt })])
      ]),
      s.pickOpen ? pickList(p) : null,
      h('div', { 'class': 'ot-row ot-row--pick' }, [
        gChip,
        h('span', { 'class': 'ot-step', role: 'group', 'aria-label': 'यात्री · Passengers' }, [
          chip('−', function () { s.cap = false; if (s.seats > 1) { s.seats--; ask(0); } }, 'ot-chip--n'),
          h('b', { text: '👥 ' + s.seats }),
          chip('+', function () { if (s.seats < maxSeats()) { s.seats++; paintAi(); ask(300); } else { s.cap = true; paintAi(); } }, 'ot-chip--n')
        ])
      ]),
      s.cap ? h('div', { 'class': 'ot-note', text: '👥 एक पटकमा ' + maxSeats() + ' जनासम्म। धेरै जना भए ' + (C.cust ? 'अफिसले एकै ठाउँ मिलाइदिन्छ' : 'पूरा फारम खोल्नुहोस्') + ' · Up to ' + maxSeats() + ' in one ticket' }) : null,
      s.cap ? office('Namaste, ' + (maxSeats() + 1) + '+ seats, ' + p.dateLabel) : null,
      dayNotes(p),
      gAuto ? h('p', { 'class': 'ot-why', text: '🤖 नामबाट ' + (g === 'Female' ? '♀ महिला' : '♂ पुरुष') + ' अनुमान — गलत भए ट्याप गर्नुहोस्' }) : null,
      !g && s.seats === 1 && s.name.trim().length > 1 ? h('p', { 'class': 'ot-why', text: '🤖 नामबाट थाहा भएन — सुरक्षित (एक्लो) सिट दियो; ♂/♀ ट्याप गर्न सक्नुहुन्छ' }) : null,
      h('div', { 'class': 'ot-fare' }, [h('small', { text: 'जम्मा · Total' }), h('b', { text: cash(fare.total) })]),
      knownLine(p),
      dup && dup.pnr ? h('p', { 'class': 'ot-dup', text: '⚠️ यो नम्बरमा त्यो दिन पहिले नै टिकट छ: ' + dup.pnr + (dup.seats && dup.seats.length ? ' (' + (dup.seatLabels || dup.seats).join(', ') + ')' : '') }) : null
    ]));
    flashChanges(box, p, seatsTxt);
    paintDisc();
    paintGo();
  }
  /* tix1: why this day and not today, and until when today sells. The server always sent it; the card kept quiet and a buyer
     who wanted today's bus was shown tomorrow's without a word. */
  function dayNotes(p) {
    var o = [], n = p.clockNote, f = p.fullNote, c = p.clockSoon;
    if (n && !s.date) o.push('ℹ️ आजको टिकट ' + t12(n.at) + ' मा बन्द भयो — यो ' + p.dateLabel + ' को बस हो · Today closed, this is the next bus');
    if (f && f.date !== p.date && !s.date) o.push('ℹ️ ' + f.dateLabel + (f.party ? ' को बसमा ' + s.seats + ' जनाको सिट पुगेन' : ' को बस भरियो') + ' — यो ' + p.dateLabel + ' को बस हो · ' + (f.party ? 'Not enough seats for your group that day' : 'That bus is full'));
    if (!n && !f && !s.date && p.date !== ist(0)) o.push('📅 यो टिकट आजको होइन, ' + p.dateLabel + ' को हो · This ticket is not for today');
    if (c && c.at && p.date === ist(0)) o.push('⏰ आजको टिकट ' + t12(c.at) + (/Kathmandu/.test(c.tz || '') ? ' (नेपाल समय)' : '') + ' सम्म मात्र · On sale until then');
    if (!C.cust && p.departed) o.push('⚠️ यो बस यहाँबाट गइसक्यो — चढिसकेको यात्रुको मात्र काट्नुहोस् · Already left: only for a passenger on board');
    return o.length ? o.map(function (x) { return h('div', { 'class': 'ot-note', text: x }); }) : null;
  }
  /* pro1: any other day - the phone's own calendar behind the chip (today and tomorrow were the only days the card sold) */
  function dayChip(p, today, tom) {
    var other = p.date !== today && p.date !== tom, inp;
    var max = lastDay();
    inp = h('input', { type: 'date', 'class': 'ot-day-in', min: today, max: max, value: p.date, 'aria-label': 'अर्को मिति · Other date',
      on: { change: function () { if (/^\d{4}-\d{2}-\d{2}$/.test(inp.value) && inp.value >= today && inp.value !== s.date) { s.date = inp.value; ask(0); } },
            click: function () { try { if (inp.showPicker) inp.showPicker(); } catch (e) { /* the browser opens it itself */ } } } });
    return h('label', { 'class': 'ot-chip ot-chip--day' + (other ? ' is-on' : '') }, [other ? '📅 ' + p.dateLabel : '📅 अर्को दिन · Other', inp]);
  }
  /* tk1: a number the company already knows - the desk sees who it is before the tap
     (name, ♂/♀, usual pickup were filled from those tickets; this ticket is saved to the same record) */
  function knownLine(p) {
    var k = (s.data && s.data.profile) || (p && p.personal);   // desk "bot" answer: profile (TicketBot::suggest)
    if (C.cust || !k || !(+k.trips > 0) || digits(s.phone).length !== 10) return null;
    var lt = /^(\d{4})-(\d{2})-(\d{2})/.exec(String(k.lastTrip || ''));
    return h('p', { 'class': 'ot-known' }, ['✅ चिनिएको ग्राहक', k.name ? [' · ', h('b', { text: String(k.name) })] : null,
      ' · ' + (+k.trips) + ' यात्रा', lt ? ' · पछिल्लो ' + lt[3] + '/' + lt[2] + '/' + lt[1] : '', h('small', { text: ' — विवरण आफैँ भरियो' })]);
  }
  function flashChanges(box, p, seatsTxt) {
    var now = { fare: String((p.fare || {}).total || ''), seats: seatsTxt, board: String(p.boardingName || '') };
    var calm = RMf(), stub = box.querySelector('.ot-stub');
    if (!shownOnce) { shownOnce = true; if (!calm && stub) stub.classList.add('ot-pop-in'); }
    else if (!calm && last) {
      var map = [['fare', '.ot-fare b'], ['seats', '.ot-fact--seat b'], ['board', '.ot-fact--w > b']];
      for (var i = 0; i < map.length; i++) {
        if (last[map[i][0]] === now[map[i][0]]) continue;
        var v = box.querySelector(map[i][1]);
        if (v) v.classList.add('ot-chg');
      }
    }
    last = now;
  }

  /* 📍 pickup: the AI picks it (history, the desk's usual stop, the next stop still ahead of the bus);
     one tap opens every stop still ahead, a second tap chooses - "🤖 AI" returns to the automatic one */
  function stopsAhead(p) {
    var o = [], a = p.stops || [];
    for (var i = 0; i < a.length; i++) if (a[i] && a[i].ahead !== false) o.push(a[i]);
    /* in the order the bus calls (times past midnight come last) */
    var mins = function (x) { var m = /^(\d{1,2}):(\d{2})/.exec(String(x && x.time || '')); return m ? (+m[1]) * 60 + (+m[2]) : 9999; };
    var t0 = mins({ time: p.depTime || (o[0] && o[0].time) });
    if (t0 !== 9999) o.sort(function (x, y) { var a1 = mins(x), b1 = mins(y); return (a1 === 9999 ? 9e3 : (a1 - t0 + 1440) % 1440) - (b1 === 9999 ? 9e3 : (b1 - t0 + 1440) % 1440); });
    return o;
  }
  function pickFact(p) {
    var many = stopsAhead(p).length > 1;
    var kids = [h('small', { text: '📍 चढ्ने ठाउँ' + (many ? (s.pickOpen ? ' ▴' : ' ▾ बदल्न ट्याप') : '') }), h('b', { text: p.boardingName || '' }),
      h('small', { 'class': 'ot-src', text: pickSrc(p) })];
    if (!many) return h('div', { 'class': 'ot-fact ot-fact--w' }, kids);
    return h('button', { type: 'button', 'class': 'ot-fact ot-fact--w ot-fact--tap', 'aria-expanded': s.pickOpen ? 'true' : 'false',
      on: { click: function () { s.pickOpen = !s.pickOpen; paintAi(); } } }, kids);
  }
  /* ob1: why this pickup - nearest to the phone / the most-booked stop / the AI's default */
  function pickSrc(p) {
    if (s.board) return '✋ तपाईंले छान्नुभयो';
    if (p.pickWhy === 'near') return '📍 तपाईंको नजिक' + (p.nearKm !== null && p.nearKm !== undefined ? ' · ' + (p.nearKm < 1 ? '<1' : Math.round(p.nearKm)) + ' km' : '');
    if (p.pickWhy === 'popular') return '⭐ धेरै यात्रीको रोजाइ · AI';
    return '🤖 AI ले छान्यो';
  }
  function pickList(p) {
    var cur = String(p.boarding || '').split(' @ ')[0], box = h('div', { 'class': 'ot-picks', role: 'group', 'aria-label': 'चढ्ने ठाउँ छान्नुहोस् · Choose the pickup' });
    add(box, chip('🤖 AI', function () { s.board = ''; s.pickOpen = false; ask(0); }, !s.board ? 'is-on' : ''));
    if (geoOk() && !s.geoDenied) add(box, chip(s.geoBusy ? '📍 खोज्दै…' : '📍 मेरो नजिक · Near me', function () { s.board = ''; s.pickOpen = false; geoGo(true); }, 'ot-chip--near'));
    var a = stopsAhead(p);
    for (var i = 0; i < a.length; i++) {
      (function (o) {
        add(box, chip((o.short || o.name) + (o.time ? ' · ' + t12(o.time) : ''), function () { s.board = o.name; s.pickOpen = false; ask(0); }, o.name === cur ? 'is-on' : ''));
      }(a[i]));
    }
    return box;
  }

  function discMax() {
    var tot = s.plan && s.plan.fare ? +s.plan.fare.total || 0 : 0;
    return Math.floor(tot * (+C.disc || 0) / 100);
  }
  function discNow() { return Math.max(0, Math.min(s.disc, discMax())); }
  function paintDisc() {
    var box = el.disc;
    if (!box) return;
    box.textContent = '';
    if (!(+C.disc > 0)) return;
    if (C.discAgent && el.pay && payNow() !== 'cash') {   // the server refuses an agent's discount on anything but cash
      if (s.disc || s.discOpen) add(box, h('small', { 'class': 'ot-disc-l', text: 'छुट Cash बिक्रीमा मात्र मिल्छ · Discount: cash sales only' }));
      s.disc = 0; s.discOpen = false;
      return;
    }
    if (!s.discOpen) {
      add(box, chip('🏷️ छुट दिनु छ? · Discount', function () { s.discOpen = true; paintDisc(); if (el.discIn) el.discIn.focus(); }, 'ot-chip--disc'));
      return;
    }
    el.discIn = h('input', { id: 'otDisc', 'class': 'ot-in ot-in--disc', type: 'number', inputmode: 'numeric', min: '0', step: '1', placeholder: '₹ 0', value: s.disc ? String(s.disc) : '',
      on: { input: function () { s.disc = Math.max(0, Math.floor(+el.discIn.value || 0)); paintGo(); discLine(); } } });
    el.discLine = h('small', { 'class': 'ot-disc-l' });
    var qc = h('div', { 'class': 'ot-row' });
    [50, 100, 200].forEach(function (v) {
      if (v <= discMax() || !discMax()) add(qc, chip('₹' + v, function () { s.disc = v; el.discIn.value = String(v); paintGo(); discLine(); }));
    });
    add(qc, chip('✕', function () { s.disc = 0; s.discOpen = false; paintDisc(); paintGo(); }));
    add(box, [h('label', { 'class': 'ot-l', 'for': 'otDisc' }, ['🏷️ छुट ', h('small', { text: '· Discount ₹ (max ' + (+C.disc) + '%' + (C.discAgent ? ', Cash, तपाईंको कमिसनबाट' : '') + ')' })]), el.discIn, qc, el.discLine]);
    discLine();
  }
  function discLine() {
    if (!el.discLine) return;
    var tot = s.plan && s.plan.fare ? +s.plan.fare.total || 0 : 0, c = discNow();
    el.discLine.textContent = c ? 'छुट ' + cash(c) + ' → तिर्ने ' + cash(tot - c) + (s.disc > c ? '  (max ' + money(discMax()) + ')' : '') : '';
  }

  function ready() {
    var nm = s.name.trim().length >= 2, ph = digits(s.phone);
    return { ok: nm && (ph.length === 10 || (ph.length === 0 && !C.cust)) && !!s.plan && !s.busy && !stale(), nm: nm, ph: ph };
  }
  /* ---------------- adv1: pay an advance now (₹min .. the fare), the rest at boarding or online ---------------- */
  function advOk() {
    var p = s.plan, a = p && p.advance;
    return !!(C.cust && a && +a.min > 0 && s.cc !== 'NP' && C.cur !== 'NPR' && p.direction !== 'toIndia'
      && p.fare && (+p.fare.total || 0) > +a.min);
  }
  /* hf1: before the first plan the box already stands (switch from the page, html.ot-adv-on) - no jump when the plan comes */
  function advPre() {
    return !!(C.cust && !s.plan && d.documentElement.classList.contains('ot-adv-on') && s.cc !== 'NP' && C.cur !== 'NPR' && s.dir !== 'toIndia');
  }
  function advNow() {
    var tot = s.plan && s.plan.fare ? (+s.plan.fare.total || 0) : 0, v = Math.floor(+s.adv || 0);
    if (s.advFull) return tot;   /* adv1 review: "Full" follows the fare when the seats or the day change */
    return Math.min(tot, v);
  }
  /* ---------------- app1226 (owner 26 Dec 2026): the desk takes a part now, the bus crew / office collects the rest ---------------- */
  function dkOn() { return !!(!C.cust && C.deskAdv && +C.deskAdv.min > 0 && s.plan && s.plan.fare && payable() > +C.deskAdv.min); }
  function payable() { return s.plan && s.plan.fare ? (+s.plan.fare.total || 0) - discNow() : 0; }
  function npr() { return C.cur === 'NPR' && +C.rate > 0; }
  /* what the clerk typed, in rupees: a Nepal window types रू */
  function dkNow() { var v = +s.part || 0; return npr() ? Math.round(v / C.rate * 100) / 100 : v; }
  function dkErr() {
    if (!dkOn() || !s.partOn) return '';
    if (dkNow() < +C.deskAdv.min) return 'कति लिनुभयो लेख्नुहोस् — कम्तीमा ' + cash(C.deskAdv.min) + ' · Type the advance taken';
    if (dkNow() >= payable()) return 'यो पूरा भाडा हो — "पूरा लिएँ" थिच्नुहोस् · That is the full fare';
    return '';
  }
  function dkSet(v) { s.part = v; if (el.dkIn) el.dkIn.value = v ? String(v) : ''; paintDesk(); paintGo(); }
  function paintDesk() {
    var on = dkOn();
    el.adv.hidden = !on;
    if (!on) return;
    el.adv.classList.add('ot-adv--desk');
    if (!el.dkSeg) {
      el.dkFull = h('button', { type: 'button', on: { click: function () { s.partOn = false; paintDesk(); paintGo(); } } }, ['✅ पूरा लिएँ', h('small', { text: 'Full fare' })]);
      el.dkPart = h('button', { type: 'button', on: { click: function () {
        s.partOn = true; if (!(+s.part > 0)) dkSet(npr() ? Math.round(500 * C.rate) : Math.max(500, +C.deskAdv.min)); paintDesk(); paintGo();
        try { el.dkIn.focus(); el.dkIn.select(); } catch (e) { /* hidden */ } } } }, ['💵 अग्रिम मात्र', h('small', { text: 'Advance only' })]);
      el.dkSeg = h('div', { 'class': 'ot-dk-seg', role: 'group', 'aria-label': 'पूरा कि अग्रिम? · Full or advance' }, [el.dkFull, el.dkPart]);
      el.dkIn = h('input', { id: 'otPart', 'class': 'ot-in ot-adv-in', type: 'tel', inputmode: 'numeric', maxlength: '6', autocomplete: 'off', 'aria-label': 'कति लिनुभयो · Advance taken',
        on: { input: function () { el.dkIn.value = digits(el.dkIn.value).slice(0, 6); s.part = +el.dkIn.value || 0; paintDesk(); paintGo(); },
              keydown: function (e) { if (e.key === 'Enter') { e.preventDefault(); sell(); } } } });
      el.advLeft = h('div', { 'class': 'ot-adv-left', role: 'status' });
      el.dkBox = h('div', { 'class': 'ot-dk-box', hidden: true }, [
        h('div', { 'class': 'ot-adv-row' }, [h('span', { 'class': 'ot-adv-cur', 'aria-hidden': 'true', text: npr() ? 'रू' : '₹' }), el.dkIn,
          h('div', { 'class': 'ot-dk-q' }, [500, 1000].map(function (v) { v = npr() ? Math.round(v * C.rate) : v; return chip(String(v), function () { dkSet(v); }); }))]),
        el.advLeft
      ]);
      add(el.adv, [el.dkSeg, el.dkBox]);
    }
    el.dkFull.setAttribute('aria-pressed', s.partOn ? 'false' : 'true');
    el.dkPart.setAttribute('aria-pressed', s.partOn ? 'true' : 'false');
    el.dkBox.hidden = !s.partOn;
    if (!s.partOn) return;
    var bad = dkErr();
    el.dkIn.setAttribute('aria-invalid', bad ? 'true' : 'false');
    el.advLeft.textContent = bad ? '⚠️ ' + bad : 'बाँकी ' + cash(payable() - dkNow()) + ' — बस चढ्दा उठाउने · Collect at boarding';
  }
  function paintAdv() {
    if (!el.adv) return;
    if (!C.cust) { paintDesk(); return; }
    var on = advOk(), pre = !on && advPre();
    el.adv.hidden = !on && !pre;
    if (!on && !pre) return;
    var bs = ((w.SHG_BOOT || {}).settings) || {};
    var a = on ? s.plan.advance : { min: +bs.advance_pay_min || 100, note: '' }, tot = on ? (+s.plan.fare.total || 0) : 0;
    if (!el.advIn) {
      if (!(+s.adv > 0)) s.adv = +a.min;
      el.advIn = h('input', { id: 'otAdv', 'class': 'ot-in ot-adv-in', type: 'tel', inputmode: 'numeric', maxlength: '6', autocomplete: 'off',
        on: { input: function () { el.advIn.value = digits(el.advIn.value).slice(0, 6); s.adv = +el.advIn.value || 0; s.advFull = false; paintAdv(); paintGo(); },
              keydown: function (e) { if (e.key === 'Enter') { e.preventDefault(); sell(); } } } });
      el.advIn.value = String(s.adv);
      el.advLeft = h('div', { 'class': 'ot-adv-left' });   /* a div: views.css hides every p inside .qt-banner */
      add(el.adv, [
        h('label', { 'class': 'ot-l', 'for': 'otAdv' }, ['💵 अहिले कति तिर्ने? ', h('small', { text: '· Pay now (min ' + money(a.min) + ')' })]),
        h('div', { 'class': 'ot-adv-row' }, [h('span', { 'class': 'ot-adv-cur', 'aria-hidden': 'true', text: '₹' }), el.advIn,
          h('button', { type: 'button', 'class': 'ot-adv-full', on: { click: function () { if (!s.plan || !s.plan.fare) return; s.adv = +s.plan.fare.total || 0; s.advFull = true; el.advIn.value = String(s.adv); paintAdv(); paintGo(); } } }, 'पूरा · Full')]),
        el.advLeft,
        h('div', { 'class': 'ot-adv-note', text: a.note || 'अग्रिम रकम फिर्ता हुँदैन · Advance is non-refundable' })
      ]);
    }
    if (pre) { el.advLeft.textContent = '⏳ …'; return; }
    var now = advNow(), left = Math.max(0, tot - now);
    el.advIn.setAttribute('aria-invalid', now < +a.min ? 'true' : 'false');
    el.advLeft.textContent = now < +a.min ? '⚠️ कम्तीमा ' + money(a.min) + ' · At least ' + money(a.min)
      : (left > 0 ? '✅ सिट राखिन्छ · बाँकी ' + money(left) + ' बस चढ्दा वा online · Balance at boarding or online' : '✅ पूरा भाडा · Full fare');
  }

  function paintGo() {
    paintOther();
    if (!el.go) return;
    if (el.pals) el.pals.sync(s.seats);
    paintAdv();
    var r = ready(), tot = s.plan && s.plan.fare ? (+s.plan.fare.total || 0) - discNow() : 0;
    /* mg3-p4: no dead ⚡ - the button only locks while a sale is running; not ready = greyed but tappable,
       and the tap shows what is missing (sell() returns before any request) */
    el.go.disabled = !!s.busy;
    el.go.setAttribute('aria-disabled', r.ok ? 'false' : 'true');
    el.go.classList.toggle('is-wait', !r.ok);
    el.go.classList.toggle('is-busy', s.busy);
    if (r.nm && el.name) el.name.removeAttribute('aria-invalid');
    if (r.ph.length === 10 && el.phone) el.phone.removeAttribute('aria-invalid');
    if (el.rule && s.plan && s.plan.policy) el.rule.textContent = '↩️ रद्द गर्दा · ' + s.plan.policy;
    el.go.textContent = '';
    if (s.busy) { add(el.go, ['🖨️ टिकट छापिँदै…', h('small', { text: 'Issuing ticket' })]); return; }
    if (!r.nm) { add(el.go, ['✍️ नाम लेख्नुहोस्', h('small', { text: 'Type the passenger name' })]); return; }
    if ((r.ph.length || C.cust) && r.ph.length !== 10) { add(el.go, ['📱 १० अंकको मोबाइल', h('small', { text: '10-digit mobile' })]); return; }
    if (stale()) { add(el.go, ['⏳ मिलाउँदै… एकछिन', h('small', { text: 'Checking the bus for your change' })]); return; }
    if (advOk()) {
      add(el.go, ['⚡ ' + money(advNow()) + ' तिरेर सिट राख्नुहोस्', h('small', { text: 'Pay ' + money(advNow()) + ' by UPI — the seat is held' })]);
      return;
    }
    if (dkOn() && s.partOn && !dkErr()) {
      add(el.go, ['⚡ ' + cash(dkNow()) + ' लिएर टिकट काट्नुहोस्', h('small', { text: payName() + ' · बाँकी ' + cash(tot - dkNow()) + ' बस चढ्दा' + agentName() })]);
      return;
    }
    add(el.go, ['⚡ ' + (!C.cust && s.plan && s.plan.date !== ist(0) ? s.plan.dateLabel + ' को टिकट' : 'टिकट काट्नुहोस्') + (tot ? ' · ' + cash(tot) : ''), h('small', { text: C.cust ? 'One tap — ticket on this phone' : payName() + agentName() + (r.ph.length ? '' : ' · नम्बर बिना, छापेर दिनुहोस्') })]);
  }

  function showErr(m, kids) {
    el.err.textContent = m ? '⚠️ ' + m : '';
    if (m && kids) add(el.err, kids);
    el.err.hidden = !m;
  }
  /* tix1: what is different on the new plan, in words - "details changed" left the buyer to find it */
  function changed(a, b) {
    var o = [], fa = a && a.fare ? +a.fare.total || 0 : 0, fb = b.fare ? +b.fare.total || 0 : 0;
    if (!a) return '';
    if (a.date !== b.date) o.push('📅 ' + a.dateLabel + ' → ' + b.dateLabel);
    if (a.boardingName !== b.boardingName) o.push('📍 ' + (a.boardingName || '') + ' → ' + (b.boardingName || ''));
    if (fa !== fb) o.push('💰 ' + cash(fa) + ' → ' + cash(fb));
    return o.length ? o.join(' · ') + ' — ' : '';
  }

  /* ---------------- the ONE button ---------------- */
  function shake(x) {
    if (!x || RMf()) return;
    x.classList.remove('ot-shake');
    void x.offsetWidth;   // restart the animation on a second tap
    x.classList.add('ot-shake');
    var off = function () { x.classList.remove('ot-shake'); x.removeEventListener('animationend', off); };
    x.addEventListener('animationend', off);
    setTimeout(off, 600);
  }
  /* pro1 (24 Dec 2026): signed in, another number typed = a ticket for a relative. Say where it goes. */
  function forOther() {
    var me = C.cust && C.me && C.me.phone ? digits(C.me.phone).slice(-10) : '', p = digits(s.phone);
    return me.length === 10 && p.length === 10 && p !== me;
  }
  function paintOther() {
    if (!el.other) return;
    var o = forOther();
    el.other.hidden = !o;
    if (o) el.other.textContent = '👤 अरूको लागि: टिकट ' + digits(s.phone) + ' मा जान्छ, तपाईंको "मेरो टिकट" मा पनि रहन्छ · The ticket goes to this number and stays in your My Tickets';
  }
  /* app1226: the pay page where ICICI confirms the money by itself; '' = the old QR + UTR card */
  function payUrl(x) {
    var u = C.cust && x && x.instant && x.status !== 'confirmed' && x.customer && x.customer.pay ? String(x.customer.pay.url || '') : '';
    return /^\/(?!\/)/.test(u) ? u : '';
  }
  function sell() {
    if (s.busy) return;   // one sale at a time
    var r = ready();
    if (!r.ok) {   // mg3-p4: never a request while a field (or the AI's plan) is missing
      var miss = null;
      if (!r.nm) { miss = el.name; el.name.setAttribute('aria-invalid', 'true'); }
      else if ((r.ph.length || C.cust) && r.ph.length !== 10) { miss = el.phone; el.phone.setAttribute('aria-invalid', 'true'); }
      if (miss) { try { miss.focus(); } catch (e) { /* hidden */ } }
      shake(miss || el.go);
      if (!RMf() && typeof w.shgHaptic === 'function') { try { w.shgHaptic('error'); } catch (e) { /* no buzz */ } }
      if ((!s.plan || stale()) && !s.loading) ask(0);
      return;
    }
    el.name.removeAttribute('aria-invalid'); el.phone.removeAttribute('aria-invalid');
    if (advOk() && advNow() < +s.plan.advance.min) {   /* adv1: below the smallest advance - say so, no request */
      if (el.advIn) { el.advIn.setAttribute('aria-invalid', 'true'); try { el.advIn.focus(); } catch (e) { /* hidden */ } }
      shake(el.advIn || el.go);
      showErr('कम्तीमा ' + money(s.plan.advance.min) + ' तिर्नुहोस् · Pay at least ' + money(s.plan.advance.min));
      return;
    }
    if (dkErr()) { shake(el.dkIn || el.go); showErr(dkErr()); if (el.dkIn) el.dkIn.focus(); return; }
    if (!C.cust && !s.agent && !C.own && !C.counter) { showErr('एजेन्ट छान्नुहोस् · Select the agent'); if (el.agSel) el.agSel.focus(); return; }
    var p = s.plan, dc = discNow(), data = s.data || {};
    mantraUnlock();   // ob1: iPhone/Safari only lets sound start from inside a tap
    s.busy = true; showErr(''); paintGo(); track('tap', '', true);
    var body = {
      action: C.cust ? 'customer_sell' : 'sell',
      name: s.name.trim(), phone: r.ph, country: s.cc,
      gender: s.gender || '', seats: p.seatCount || s.seats,
      direction: p.direction, date: p.date, boarding: String(p.boarding || '').split(' @ ')[0],
      prefer: p.seats || [],
      expect: { date: p.date, direction: p.direction, boardingCode: p.boardingCode, seats: p.seatCount, total: p.fare ? p.fare.total : 0 }
    };
    if (forOther() && el.other && !el.other.hidden) body.forOther = true;   /* pro1: the ticket goes to the number typed, not to the account's */
    var pn = el.pals ? el.pals.list(body.seats) : null;
    if (pn) body.passengers = pn;   /* tix2: by person, never by berth - a retry on other berths keeps them right */
    if (C.cust) {   /* tix1: which ad / link brought the buyer (the seat-map checkout already sent it), and "one more ticket" */
      try { if (w.ShgAds) body.ad = w.ShgAds.forBooking(); } catch (e) { /* direct visit */ }
      if (s.more) body.more = s.more;   /* the ticket they were shown: a lost answer can not make a third one */
    }
    if (advOk()) body.advance = String(advNow());   /* adv1: the server keeps it only inside the owner's rules */
    if (!C.cust) {
      body.agentCode = C.own || s.agent; body.pay = payNow();
      body.discountType = dc > 0 ? 'flat' : ''; body.discountValue = dc > 0 ? dc : 0;
      if (dkOn() && s.partOn) body.advance = String(dkNow());
      body.bot = data.prefill || null;
      if (w.SHGTicketActs) body.idem = w.SHGTicketActs.saleKey(body);   /* tkt: same sale tapped again = the same ticket */
    }
    post(body).then(function (x) {
      s.busy = false;
      if (!C.cust && w.SHGTicketActs && w.SHGTicketActs.saleDone(x.j)) {
        if (el.pals && x.j.fields && x.j.fields.first) el.pals.drop(x.j.fields.first.people);   /* tix2: not on two tickets */
        sell(); return;
      }
      var j = x.j;
      if (j.ok && j.data) {
        s.res = j.data; s.more = '';
        track(j.data.status && j.data.status !== 'confirmed' ? 'held' : 'ticket', '', true);
        if (C.cust) { try { if (w.ShgAds) w.ShgAds.booked(j.data.pnr, j.data.total); } catch (e) { /* no tag */ } }
        if (C.cust && typeof w.shgQtAdopt === 'function') w.shgQtAdopt(j.data, r.ph);
        done();
        /* app1226: straight to the bank's page (amount filled in, the ticket opens by itself). Back returns to the held card. */
        if (payUrl(j.data)) w.location.href = payUrl(j.data);
        return;
      }
      /* the app's WhatsApp-code sheet (cod_otp_on), then the same tap again */
      if (C.cust && x.err && w.ShgCodOtp && w.ShgCodOtp.handle(x.err, function () { sell(); })) { paintGo(); return; }
      if (j.fields && j.fields.code === 'plan_changed' && j.fields.plan) {
        var was = s.plan;
        s.plan = j.fields.plan; s.planKey = tripKey(); s.planPhone = digits(s.phone);
        if (was && was.advance && s.plan.advance === undefined) s.plan.advance = was.advance;   /* tix1: an older server's plan came without it, and the next tap became a pay-on-bus sale */
        if (was && !s.plan.policy) s.plan.policy = was.policy;
        paintAi(); track('fail', 'changed', true);
        showErr(changed(was, s.plan) + 'बसको विवरण बदलियो — हेरेर फेरि थिच्नुहोस् · Details changed, check and tap again');
        return;
      }
      /* tix1: the first tap did sell, its answer was lost on a weak net - open that ticket, never a dead end */
      if (C.cust && j.fields && j.fields.code === 'yours' && j.fields.pnr) {
        var unpaid = j.fields.status !== 'confirmed';
        if (j.fields.customer && typeof w.shgQtAdopt === 'function') w.shgQtAdopt({ pnr: j.fields.pnr, customer: j.fields.customer, date: p.date }, r.ph);
        paintGo(); track('yours', '', true);
        showErr('तपाईंको टिकट पहिल्यै बनेको छ · PNR ' + j.fields.pnr + (unpaid ? ' — पैसा तिर्न बाँकी' : ''), h('div', { 'class': 'ot-row' }, [
          h('a', { 'class': 'ot-act ot-act--main', href: '#/ticket/' + encodeURIComponent(j.fields.pnr) }, unpaid ? '💳 खोलेर पैसा तिर्नुहोस् · Pay' : '🎫 टिकट खोल्नुहोस् · Open'),
          chip('➕ अर्को टिकट चाहियो · One more', function () { s.more = j.fields.pnr; if (el.pals) el.pals.drop((j.fields.customer || {}).passengers); sell(); })
        ]));
        return;
      }
      track('fail', (j.fields && (j.fields.reason || j.fields.code)) || (x.status ? 'http_' + x.status : 'net'), true);
      paintGo();
      showErr(j.error || 'टिकट बनेन · Ticket not issued');
      if (x.status === 409) ask(0);
    }, function () {
      s.busy = false; paintGo(); track('fail', 'net', true);
      showErr(C.cust ? 'नेट छैन — फेरि थिच्नुहोस् · No network, tap again' : 'नेट ढिलो छ — फेरि थिच्नुहोस्, एउटै टिकट बन्छ · Slow network: tap again, it stays one ticket',
        C.cust ? null : h('div', { 'class': 'ot-row' }, [h('a', { 'class': 'ot-chip', href: '/admin/ticket-find.php', style: 'text-decoration:none' }, '🔎 टिकट खोज्नुहोस् · Find ticket')]));
    });
  }

  /* hi2 (12 Dec 2026, owner: "hi lekhe chalchha"): while paid WhatsApp is blocked (Meta 131042),
     the customer's own "hi" to our number opens the free 24 h window and the ticket comes by
     itself (includes/waqueue.php). Customer on own phone: one green button. Desk / agent: a QR
     the customer scans with their phone, plus the same link. Only when the ticket did not go. */
  function hiBox(x, wa) {
    var n = String(((window.SHG_BOOT || {}).waHi) || '').replace(/\D/g, '');
    if (wa.sent || n.length < 10 || !x.pnr) return null;
    var link = 'https://wa.me/' + n + '?text=' + encodeURIComponent('Hi ' + x.pnr);
    if (C.cust) {
      return h('a', { 'class': 'ot-act ot-act--wa ot-hi', href: link, target: '_blank', rel: 'noopener' },
        ['💬 WhatsApp मा टिकट लिनुहोस् — "hi" पठाउनुहोस्', h('small', { text: 'थिच्नुहोस्, अनि Send — टिकट केही सेकेन्डमा आउँछ (निःशुल्क)' })]);
    }
    return h('div', { 'class': 'ot-hi', style: 'display:flex;gap:12px;align-items:center;margin:10px 0;padding:10px 12px;border:1px solid var(--line,#ddd);border-radius:12px;background:var(--card,#fff)' }, [
      h('img', { src: '/qr/?scale=5&data=' + encodeURIComponent(link), width: '132', height: '132', alt: 'WhatsApp QR', style: 'flex:none;background:#fff;border-radius:8px' }),
      h('div', { style: 'font-size:13px;line-height:1.45' }, [
        h('b', { text: '📲 यात्रुको फोनले स्क्यान → "hi" → टिकट' }),
        h('div', { text: 'यात्रुले यो QR स्क्यान गरेर "hi" पठाए टिकट WhatsApp मा आफैं आउँछ (निःशुल्क)। Customer scans, sends "hi", ticket arrives.' }),
        h('a', { href: link, target: '_blank', rel: 'noopener', style: 'font-weight:700', text: 'wa.me/' + n })
      ])
    ]);
  }

  /* tix1 (24 Dec 2026): how long the unpaid seat stays, in the open. It was released after 15-30 minutes without a word and
     the QR stayed on the screen, so a slow payer paid for a seat that was gone. At zero the office's own record is asked
     (a payment on its way keeps the seat); only then the pay buttons go away. */
  var holdTmr = 0;
  function holdBox(x) {
    clearInterval(holdTmr);
    if (!C.cust || x.status === 'confirmed' || !(+x.expiresIn > 0)) return null;
    var end = Date.now() + x.expiresIn * 1000, box = h('div', { 'class': 'ot-note ot-hold', role: 'status' }), asking = false, nextAsk = 0;
    function payBtns(on) { var p = el.done.querySelectorAll('.ot-xc--pay, .ot-act--main'), i; for (i = 0; i < p.length; i++) if (!box.contains(p[i])) p[i].style.display = on ? '' : 'none'; }
    function over(msg, kids) { clearInterval(holdTmr); box.className = 'ot-note ot-hold is-over'; box.textContent = msg; add(box, kids); }
    function check() {
      if (asking || Date.now() < nextAsk) return;
      asking = true;
      shgApi.post('/paylive.php', { action: 'status', pnr: x.pnr }).then(function (r) {
        asking = false;
        if (s.res !== x) return;
        if (r.paid || r.status === 'confirmed') return over('✅ पैसा पुग्यो, टिकट पक्का भयो · Paid, ticket confirmed', h('a', { 'class': 'ot-act ot-act--main', href: '#/ticket/' + encodeURIComponent(x.pnr) }, '🎫 टिकट खोल्नुहोस् · Open'));
        if (r.proof || r.held) return over('⏳ पैसाको विवरण पुग्यो, अफिसले जाँच्दैछ — फेरि नतिर्नुहोस् · Payment received, being checked. Do not pay again');
        if (r.status === 'pending' && +r.expiresIn > 5) { end = Date.now() + r.expiresIn * 1000; payBtns(true); return tick(); }
        payBtns(false);
        track('fail', 'hold_over');
        over('⌛ समय सकियो, सिट छाडियो — अब यो QR मा नतिर्नुहोस् · Time is over, the seat was released. Do not pay on this QR', [
          h('button', { type: 'button', 'class': 'ot-act ot-act--main', on: { click: rehold } }, '🔁 फेरि सिट राख्नुहोस् · Hold a seat again'),
          h('div', { text: 'पैसा तिरिसक्नुभयो? अफिसलाई भन्नुहोस् · Already paid? Tell the office' }), office('Namaste, ' + x.pnr + ' — paid')
        ]);
      }, function () {
        asking = false; nextAsk = Date.now() + 15000;   /* the 1 s clock asked again every second */
        if (s.res !== x) return;
        payBtns(false);
        box.textContent = 'नेट छैन, सिट अझै छ कि छैन थाहा भएन। अहिले नतिर्नुहोस् · No network: do not pay until this is checked ';
        add(box, h('button', { type: 'button', 'class': 'ot-chip', on: { click: function () { nextAsk = 0; check(); } } }, '🔄 फेरि जाँच्नुहोस् · Check again'));
      });
    }
    function tick() {
      if (s.res !== x) { clearInterval(holdTmr); return; }
      var left = Math.round((end - Date.now()) / 1000);
      if (left <= 0) { check(); return; }
      box.textContent = '⏳ सिट तपाईंको लागि ' + Math.floor(left / 60) + ':' + ('0' + left % 60).slice(-2) + ' मिनेट राखिएको छ — त्यसअघि तिरेर UTR पठाउनुहोस् · Held for you until then';
    }
    tick();
    holdTmr = setInterval(tick, 1000);
    return box;
  }
  /* the same passenger, a fresh plan */
  function rehold() {
    var nm = s.name, ph = s.phone, cc = s.cc, n = s.seats, pl = el.pals ? el.pals.get() : null;
    again();
    s.name = el.name.value = nm; s.phone = el.phone.value = ph; s.cc = cc; s.seats = n;
    if (pl) el.pals.set(pl);
    paintCc(); ask(0); paintGo();
  }

  /* tix2: who the ticket names. "Ram (2)" = nobody typed that name; the desk's link opens the booking on its name box, a
     buyer is given the office's buttons. Only on a confirmed ticket (an unpaid seat: paying comes first). Divs, never p. */
  function peopleBox(x, held) {
    var a = x.people || [], blank = false, rows, ask;
    if (held || a.length < 2) return null;
    rows = a.map(function (p, i) {
      if (p.filler) blank = true;
      return h('div', { text: (w.SHGPals ? w.SHGPals.ne(i + 1) : i + 1) + '. ' + p.name + (p.seat ? ' · ' + p.seat : '') });
    });
    if (blank && C.cust) {
      ask = office('Namaste, ' + (x.pnr || '') + ' — साथीको नाम');
      if (ask) ask = [h('div', { style: 'margin-top:8px', text: '✏️ साथीको नाम थप्न अफिसलाई भन्नुहोस् · Ask the office to add names' }), ask];
    } else if (blank && x.adminUrl) {
      ask = h('a', { 'class': 'ot-act', style: 'margin-top:8px', href: x.adminUrl + '#qe-name' }, '✏️ साथीको नाम थप्नुहोस् · Add names');
    }
    return h('div', { 'class': 'ot-ppl' }, [rows, ask]);
  }

  /* ---------------- the ticket comes out ---------------- */
  function done() {
    var x = s.res, wa = x.whatsapp || {}, g = s.gender;
    var held = !!(C.cust && x.status && x.status !== 'confirmed');   /* pro1: the seat is only held until the money is checked - never "Ticket issued" */
    root.classList.add('is-done');
    el.done.hidden = false;
    el.done.textContent = '';
    var burst = h('div', { 'class': 'ot-burst', 'aria-hidden': 'true' });
    if (!RMf()) {
      var cols = ['#F07C1F', '#1a44c8', '#16a34a', '#facc15', '#e11d48', '#0ea5e9'];
      for (var i = 0; i < 18; i++) {
        var a = (i / 18) * Math.PI * 2, r = 90 + (i % 3) * 40;
        add(burst, h('i', { style: '--x:' + Math.round(Math.cos(a) * r) + 'px;--y:' + Math.round(Math.sin(a) * r - 40) + 'px;--c:' + cols[i % cols.length] + ';--d:' + (i % 4) * 40 + 'ms' }));
      }
    }
    var seats = (x.seatLabels || x.seats || []).join(', ');
    var tk = h('div', { 'class': 'ot-tk' }, [
      h('div', { 'class': 'ot-tk-band' }, [h('b', { text: 'S HARI GLOBAL' }), h('span', { text: '🎫 TICKET' })]),
      h('div', { 'class': 'ot-tk-main' }, [
        h('div', { 'class': 'ot-tk-pnr' }, [h('small', { text: 'PNR' }), h('b', { text: x.pnr || '' })]),
        h('div', { 'class': 'ot-tk-seat' }, [h('small', { text: '💺 सिट' }), h('b', { text: seats })]),
        h('div', { 'class': 'ot-tk-name' }, [h('b', { text: x.name || '' }), g ? h('span', { 'class': g === 'Female' ? 'is-f' : 'is-m', text: g === 'Female' ? ' ♀' : ' ♂' }) : null, x.phone ? h('small', { text: ' · ' + (s.cc === 'NP' ? '+977 ' : '+91 ') + String(x.phone).slice(-10) }) : null]),
        h('div', { 'class': 'ot-tk-route', text: x.route || '' }),
        h('div', { 'class': 'ot-tk-meta' }, [
          h('span', { text: '📅 ' + (x.dateLabel || '') }),
          h('span', { text: '🕐 ' + t12(x.boardingTime || x.depTime) }),
          h('span', { text: '📍 ' + (x.boardingName || '') })
        ])
      ]),
      h('div', { 'class': 'ot-tk-cut', 'aria-hidden': 'true' }),
      h('div', { 'class': 'ot-tk-foot' }, [h('span', { 'class': 'ot-tk-bars', 'aria-hidden': 'true' }), h('span', { 'class': 'ot-stamp' + (x.status && x.status !== 'confirmed' ? ' is-wait' : ''), text: x.status && x.status !== 'confirmed' ? (x.advance && +x.advance.now > 0 ? '⏳ अग्रिम ' + money(x.advance.now) + ' बाँकी' : '⏳ पैसा बाँकी') : '✓ CONFIRMED' }), h('b', { text: C.cur === 'NPR' ? cash(x.total) : (x.totalLabel || money(x.total)) })])
    ]);
    var canDl = !!x.imageUrl;
    el.steps = h('div', { 'class': 'ot-steps', 'aria-hidden': 'true' }, [
      h('span', { 'class': 'ot-st' + (held ? ' is-warn' : ' is-ok'), text: held ? '⏳ सिट राखियो' : '🖨️ टिकट बन्यो' }),
      held ? h('span', { 'class': 'ot-st', text: payUrl(x) ? '💳 पैसा बाँकी' : '💳 पैसा + UTR बाँकी' }) : x.phone ? h('span', { 'class': 'ot-st' + (wa.sent ? ' is-ok' : ' is-warn'), text: wa.sent ? '📲 WhatsApp गयो' : '📲 WhatsApp बाँकी' }) : null,
      canDl ? (el.stDl = h('span', { 'class': 'ot-st', text: '⬇️ सेभ' })) : null
    ]);
    el.dl = canDl ? h('p', { 'class': 'ot-dl', role: 'status' }) : null;
    el.real = canDl ? h('div', { 'class': 'ot-real', hidden: true }) : null;
    var dlBtn = canDl ? h('button', { type: 'button', 'class': 'ot-act ot-act--dl', on: { click: function () { saveTicket(false); } } }, '⬇️ टिकट सेभ · Download') : null;
    var dlAuto = canDl && C.autodl !== false ? (el.dlAuto = h('button', { type: 'button', 'class': 'ot-dl-auto', on: { click: function () {
      store('autodl', autoDl() ? '0' : '1'); paintDlAuto();
    } } })) : null;
    var shared = !!(w.SHGTicketActs && x.acts);
    var tkHash = '#/ticket/' + encodeURIComponent(x.pnr || '');
    var acts = C.cust ? h('div', { 'class': 'ot-acts' }, [
      h('a', { 'class': 'ot-act ot-act--main', href: held && payUrl(x) ? payUrl(x) : tkHash }, x.status && x.status !== 'confirmed' ? (payUrl(x) ? '⚡ ' + money(x.advance && +x.advance.now > 0 ? x.advance.now : x.total) + ' तिर्नुहोस् · Pay now' : '💳 पैसा तिर्नुहोस् / UTR पठाउनुहोस् · Pay now') : '🎫 मेरो टिकट खोल्नुहोस् · Open my ticket'),
      dlBtn,
      x.pdfUrl ? h('a', { 'class': 'ot-act', href: x.pdfUrl, target: '_blank', rel: 'noopener' }, '📄 PDF') : null
    ]) : h('div', { 'class': 'ot-acts' }, [
      dlBtn,
      /* tkt: with the shared row above (45-ticket-acts.js: print A4 / 80 mm / PDF / PNG / share / copy) these three would repeat it */
      !shared && x.viewUrl ? h('a', { 'class': 'ot-act', href: x.viewUrl, target: '_blank', rel: 'noopener' }, '🎫 टिकट हेर्नुहोस्') : null,
      !shared && x.printUrl ? h('a', { 'class': 'ot-act', href: x.printUrl, target: '_blank', rel: 'noopener' }, '🖨️ Print') : null,
      !shared && !wa.sent && wa.link ? h('a', { 'class': 'ot-act ot-act--wa', href: wa.link, target: '_blank', rel: 'noopener' }, '📲 WhatsApp पठाउनुहोस्') : null,
      x.adminUrl ? h('a', { 'class': 'ot-act', href: x.adminUrl }, '✏️ हेर्ने / बदल्ने') : null
    ]);
    add(el.done, [
      held ? h('p', { 'class': 'ot-ok is-wait', text: '⏳ सिट राखियो — अब पैसा तिर्नुहोस् · Seat held, pay now' }) : h('p', { 'class': 'ot-ok', text: '✅ टिकट जारी भयो · Ticket issued' + (x.elapsedMs ? ' (' + (Math.round(x.elapsedMs / 100) / 10) + 's)' : '') }),
      holdBox(x),
      !C.cust && x.advance && +x.advance.balance > 0 ? h('p', { 'class': 'ot-dk-due', role: 'status' }, ['💵 अग्रिम ' + cash(x.advance.paid) + ' लिइयो', h('b', { text: 'बाँकी ' + cash(x.advance.balance) + ' बस चढ्दा उठाउने' }), h('small', { text: 'Balance to collect at boarding' })]) : null,
      el.steps,
      h('div', { 'class': 'ot-slot' }, [h('div', { 'class': 'ot-slot-mouth', 'aria-hidden': 'true' }), h('div', { 'class': 'ot-slot-paper' }, tk), burst]),
      peopleBox(x, held),
      extras(x),
      el.dl, el.real,
      h('p', { 'class': 'ot-wa' + (wa.sent ? ' is-ok' : ''), text: C.cust
        ? held && payUrl(x) ? 'तिर्नेबित्तिकै बैंकले आफैँ जाँच्छ र टिकट खुल्छ · The bank confirms by itself and your ticket opens'
        : held ? 'पैसा तिरेपछि UTR नम्बर पठाउनुहोस् — अफिसले जाँचेपछि टिकट पक्का हुन्छ · Pay, send the UTR, then the ticket is confirmed'
        : (wa.sent ? '✅ टिकट WhatsApp मा पठाइयो · Sent on WhatsApp' : '🎫 टिकट तल खोल्नुहोस् वा सेभ गरेर राख्नुहोस्' + (hiBox(x, wa) ? ' — WhatsApp मा चाहिए "hi" बटन थिच्नुहोस्' : '') + ' · Open or save your ticket below')
        : x.phone ? (wa.sent ? '✅ WhatsApp मा पठाइयो · Sent on WhatsApp' : '⚠️ WhatsApp आफैँ गएन — यात्रुलाई QR स्क्यान गराउनुहोस् वा तलको बटन थिच्नुहोस् · not sent automatically') : '🖨️ नम्बर छैन — टिकट छापेर दिनुहोस्' }),
      held ? null : hiBox(x, wa),
      C.cust && x.undoMin > 0 ? h('p', { 'class': 'ot-why', style: 'text-align:center', text: '↩️ गल्ती भयो? ' + x.undoMin + ' मिनेटभित्र टिकट खोलेर निःशुल्क रद्द गर्न सकिन्छ' }) : null,
      !C.cust && w.SHGTicketActs ? w.SHGTicketActs.row(x.acts) : null,
      acts,
      dlAuto,
      mantraToggle(),
      (el.again = h('button', { type: 'button', 'class': 'ot-go ot-go--again', on: { click: again } }, ['➕ अर्को टिकट', h('small', { text: 'Next passenger' })]))
    ]);
    paintDlAuto();
    /* tk1: the real ticket picture saves itself to the phone / computer once the print animation is over */
    if (canDl) {
      if (autoDl()) { setDl('wait'); clearTimeout(dlTmr); dlTmr = setTimeout(function () { saveTicket(true); }, 250); }   /* tc1: no print animation to wait for any more */
      else setDl('off');
    }
    /* a desk with a keyboard: Enter starts the next passenger */
    if (!C.cust && !('ontouchstart' in w)) { try { el.again.focus({ preventScroll: true }); } catch (e) { /* old browser */ } }
    try { if (!RMf() && w.navigator.vibrate) w.navigator.vibrate([30, 40, 60]); } catch (e) { /* no vibration */ }
    if (!mantraPlay()) beep();
    if (C.cust) paxKeep(x);
    var top = root.getBoundingClientRect().top + (w.pageYOffset || 0) - 70;
    try { w.scrollTo({ top: Math.max(0, top), behavior: RMf() ? 'auto' : 'smooth' }); } catch (e) { w.scrollTo(0, Math.max(0, top)); }
  }
  /* tk6 (18 Dec 2026): the first time a phone draws an emoji (📅 🕐 📍 💺 …) at a given size and weight it has to find
     the font for it. The ticket card brings about twenty at once, and that search was most of the hold when the ticket
     arrived (4x slowed CPU: the card's first layout 175 ms, 65-90 ms once warmed). So once the passenger is on the form,
     the same signs in the card's own classes are laid out off screen, one small piece (of eleven) per idle moment, the first one too. Nothing is shown,
     nothing is fetched, and the pieces are removed again. */
  /* [tag, class, text or children, style] - the card's own shapes and signs, no data */
  var WARM = [
    [['p', 'ot-ok', '✅']],
    [['div', 'ot-steps', [['span', 'ot-st', '🖨️📲⬇️']]]],
    [['div', 'ot-tk', [['div', 'ot-tk-band', [['b', '', 'S'], ['span', '', '🎫']]], ['div', 'ot-tk-main', [['div', 'ot-tk-pnr', [['small', '', 'P'], ['b', '', '0']]], ['div', 'ot-tk-seat', [['small', '', '💺'], ['b', '', '0']]]]]]]],
    [['div', 'ot-tk', [['div', 'ot-tk-main', [['div', 'ot-tk-name', [['b', '', 'A'], ['span', 'is-f', '♀'], ['span', 'is-m', '♂'], ['small', '', '·']]], ['div', 'ot-tk-route', '→']]]]]],
    [['div', 'ot-tk', [['div', 'ot-tk-main', [['div', 'ot-tk-meta', [['span', '', '📅'], ['span', '', '🕐'], ['span', '', '📍']]]]], ['div', 'ot-tk-foot', [['span', 'ot-stamp', '✓⏳'], ['b', '', '₹']]]]]],
    [['div', 'ot-x', [['div', 'ot-xc', [['div', 'ot-xh', '📍💳⚡💵'], ['b', 'ot-xn', '·']]]]]],
    [['div', 'ot-x', [['div', 'ot-xc', [['a', 'ot-xa', '🧭📲'], ['small', 'ot-xs', '📱']]]]]],
    [['p', 'ot-wa', '✅⚠️🎫🖨️'], ['p', 'ot-why', '↩️'], ['p', 'ot-dl', '⏳⬇️✅⚠️⌛🔁🔄']],
    [['div', 'ot-hi', [['div', '', [['b', '', '📲→']], 'font-size:13px;line-height:1.45']]]],
    [['a', 'ot-act ot-act--wa ot-hi', '💬—'], ['div', 'ot-acts', [['a', 'ot-act ot-act--main', '💳🎫'], ['button', 'ot-act ot-act--dl', '⬇️']]]],
    [['div', 'ot-acts', [['a', 'ot-act', '📄🖨️✏️📲']]], ['button', 'ot-dl-auto', '⬇️'], ['button', 'ot-mantra', '🔔🔇'], ['button', 'ot-go ot-go--again', '➕']]
  ];
  function warmEl(n) { return h(n[0], { 'class': n[1] || null, style: n[3] || null }, typeof n[2] === 'string' ? [d.createTextNode(n[2])] : n[2].map(warmEl)); }
  var warmed = false;
  function warmGlyphs() {
    if (warmed || !root) return;
    warmed = true;
    var box = h('div', { 'class': 'ot-done', 'aria-hidden': 'true', style: 'position:absolute;left:-9999px;top:0;width:360px;visibility:hidden;pointer-events:none' });
    root.appendChild(box);
    var i = 0, idle = w.requestIdleCallback || function (f) { return setTimeout(f, 80); };
    function step() {
      if (i >= WARM.length || s.res) { if (box.parentNode) box.parentNode.removeChild(box); return; }
      var p = h('div', {}, WARM[i++].map(warmEl)); box.appendChild(p);
      void p.offsetHeight;                              /* laid out now, inside this idle moment */
      idle(step, { timeout: 4000 });
    }
    idle(step, { timeout: 4000 });                      /* never inside the touch itself */
  }
  if (root && root.addEventListener) {   /* the first touch on the card, or a field of it taking focus */
    root.addEventListener('pointerdown', function () { warmGlyphs(); }, { passive: true, capture: true });
    root.addEventListener('focusin', function () { warmGlyphs(); });
  }

  /* mg3-p4: the first ticket on this phone leaves the name + mobile for the next visit (PaxMemory's
     shg:pax record) - only when there is none yet, never over a real booking's or the onboarding's record */
  function paxKeep(x) {
    try {
      if (w.localStorage.getItem('shg:pax')) return;
      var nm = String(x.name || s.name || '').trim(), ph = digits(s.phone).slice(-10);
      if (!nm || ph.length !== 10) return;
      w.localStorage.setItem('shg:pax', JSON.stringify({
        people: [{ name: nm, age: '', gender: '' }], phone: ph, email: '', idType: '', idNum: '',
        country: s.cc === 'NP' ? 'NP' : 'IN', src: 'onetap', at: Date.now()
      }));
    } catch (e) { /* private mode */ }
  }

  /* ---------------- tk1: the ticket saves itself ---------------- */
  var dlTmr = 0;
  function autoDl() { return C.autodl !== false && store('autodl') !== '0'; }
  function paintDlAuto() {
    if (!el.dlAuto) return;
    var on = autoDl();
    el.dlAuto.textContent = on ? '⬇️ आफैँ सेभ: ON — बन्द गर्न ट्याप · Auto-save on' : '⬇️ आफैँ सेभ: OFF — खोल्न ट्याप · Auto-save off';
    el.dlAuto.setAttribute('aria-pressed', on ? 'true' : 'false');
  }
  function setDl(st) {
    if (!el.dl) return;
    var m = { wait: '⏳ टिकटको फोटो तयार हुँदैछ…', busy: '⬇️ टिकट सेभ हुँदैछ… · Saving', ok: '✅ टिकट सेभ भयो — Downloads / Gallery मा हेर्नुहोस्',
      fail: '⚠️ आफैँ सेभ भएन — तलको "टिकट सेभ" थिच्नुहोस्', off: '' };
    el.dl.textContent = m[st] || '';
    el.dl.className = 'ot-dl is-' + st;
    el.dl.hidden = !m[st];
    if (el.stDl) {
      el.stDl.className = 'ot-st' + (st === 'wait' || st === 'off' ? '' : ' is-late') + (st === 'ok' ? ' is-ok' : st === 'fail' ? ' is-warn' : st === 'busy' || st === 'wait' ? ' is-run' : '');
      el.stDl.textContent = st === 'ok' ? '⬇️ सेभ भयो' : '⬇️ सेभ';
    }
  }
  /* the keyed link on THIS host (the staff door and the customer site serve the same file) */
  function sameHost(u) {
    try { var a = new w.URL(String(u), w.location.href); return a.pathname + a.search; } catch (e) { return String(u); }
  }
  function saveTicket(auto) {
    var x = s.res;
    if (!x || !x.imageUrl) return;
    clearTimeout(dlTmr);
    var u = sameHost(x.imageUrl), file = 'SHG-Ticket-' + String(x.pnr || 'ticket').replace(/[^A-Za-z0-9_-]/g, '') + '.png';
    var plain = function () {   // the browser's own download (the link answers "attachment")
      if (auto) { setDl('fail'); return; }
      try { w.location.href = u; setDl('ok'); } catch (e) { setDl('fail'); }
    };
    if (!w.fetch || !w.URL || !w.URL.createObjectURL) { plain(); return; }
    setDl('busy');
    w.fetch(u, { credentials: 'same-origin' }).then(function (r) {
      if (!r.ok || !/^image\/png/i.test(r.headers.get('content-type') || '')) throw new Error('no ticket');
      return r.blob();
    }).then(function (b) {
      if (s.res !== x) return;   // the desk already moved to the next passenger
      var url = w.URL.createObjectURL(b);
      var a = h('a', { href: url, download: file, style: 'display:none' });
      d.body.appendChild(a);
      a.click();
      setTimeout(function () { try { d.body.removeChild(a); } catch (e) { /* gone */ } }, 1000);
      setDl('ok');
      /* the real ticket, as the passenger gets it */
      if (el.real && !el.real.firstChild) {
        var img = h('img', { src: url, alt: 'टिकट ' + (x.pnr || ''), decoding: 'async' });
        add(el.real, x.viewUrl ? h('a', { href: sameHost(x.viewUrl), target: '_blank', rel: 'noopener', title: 'ठूलो हेर्नुहोस् · Open' }, img) : img);
        el.real.hidden = false;
      }
    }).then(null, function () { plain(); });
  }

  /* ---------------- ob1: the ticket's two QR codes ----------------
     📍 where to board (Google Maps directions to the pickup's pin) and, for a passenger who has
     not paid yet, 💳 the company's bank UPI QR with the amount. On a phone the UPI button opens
     GPay / PhonePe / BHIM / Paytm directly (Android: the upi:// chooser; iPhone: each app's own
     link). A Nepal ticket pays by Fonepay QR on the ticket screen (Nepal sale = Fonepay only). */
  function qrInto(box, text, size) {
    if (typeof w.makeQR !== 'function') { box.hidden = true; return; }
    try {
      w.makeQR(text, size || 220).then(function (url) {
        if (!url) { box.hidden = true; return; }
        box.textContent = '';
        add(box, h('img', { src: url, alt: 'QR', width: String(size || 220), height: String(size || 220), decoding: 'async' }));
      }, function () { box.hidden = true; });
    } catch (e) { box.hidden = true; }
  }
  function isAndroid() { return /Android/i.test(w.navigator.userAgent || ''); }
  function isIos() { return /iPhone|iPad|iPod/i.test(w.navigator.userAgent || '') || (/Macintosh/.test(w.navigator.userAgent || '') && w.navigator.maxTouchPoints > 1); }
  function extras(x) {
    var cells = [], lat = x.boardingLat, lng = x.boardingLng;
    if (lat !== null && lat !== undefined && lng !== null && lng !== undefined) {
      var mapU = 'https://www.google.com/maps/dir/?api=1&destination=' + (+lat) + ',' + (+lng);
      var q1 = h('div', { 'class': 'ot-qr', 'aria-hidden': 'true' }, h('i', { 'class': 'ot-qr-wait' }));
      cells.push(h('div', { 'class': 'ot-xc' }, [
        h('div', { 'class': 'ot-xh', text: '📍 चढ्ने ठाउँ · Pickup' }), q1,
        h('b', { 'class': 'ot-xn', text: (x.boardingName || '') + (x.boardingTime ? ' · ' + t12(x.boardingTime) : '') }),
        h('a', { 'class': 'ot-xa', href: mapU, target: '_blank', rel: 'noopener' }, '🧭 बाटो हेर्नुहोस् · Directions')
      ]));
      qrInto(q1, mapU, 200);
    }
    var pay = x.payment || {}, unpaid = !!(x.isCod || (x.status && x.status !== 'confirmed')), tot = +x.total || 0;
    var adv = x.advance && +x.advance.now > 0 ? x.advance : null;   /* adv1: the QR asks for the advance only */
    if (adv) tot = +adv.now;
    var np = s.cc === 'NP' || x.direction === 'toIndia';
    /* app1226: with Instant UPI the green button below is the one way - a second QR with no bank reference is money nobody can match */
    if (C.cust && unpaid && tot > 0 && !payUrl(x)) {
      if (!np && pay.upiLink && /^upi:\/\/pay\?/i.test(pay.upiLink)) {
        var q2 = h('div', { 'class': 'ot-qr', 'aria-hidden': 'true' }, h('i', { 'class': 'ot-qr-wait' }));
        var qs = pay.upiLink.replace(/^upi:\/\/pay\?/i, ''), btns = [];
        if (isAndroid()) {
          btns.push(h('a', { 'class': 'ot-xa ot-xa--pay', href: pay.upiLink }, '📲 UPI app मा तिर्नुहोस् · GPay / PhonePe / BHIM'));
        } else if (isIos()) {
          btns.push(h('a', { 'class': 'ot-xa ot-xa--pay', href: 'tez://upi/pay?' + qs }, 'GPay'));
          btns.push(h('a', { 'class': 'ot-xa ot-xa--pay', href: 'phonepe://pay?' + qs }, 'PhonePe'));
          btns.push(h('a', { 'class': 'ot-xa ot-xa--pay', href: 'paytmmp://pay?' + qs }, 'Paytm'));
          btns.push(h('a', { 'class': 'ot-xa ot-xa--pay', href: pay.upiLink }, 'BHIM / UPI'));
        }
        cells.push(h('div', { 'class': 'ot-xc ot-xc--pay' }, [
          h('div', { 'class': 'ot-xh', text: '💳 ' + money(tot) + ' · बैंक UPI QR' }), q2,
          h('small', { 'class': 'ot-xn', text: (pay.upiName || 'S Hari Global') + (pay.upiId ? ' · ' + pay.upiId : '') }),
          adv ? h('small', { 'class': 'ot-xs ot-adv-x', text: 'अग्रिम ' + money(adv.now) + ' · बाँकी ' + money(adv.balance) + ' बस चढ्दा वा online · ' + (adv.note || '') }) : null,
          btns.length ? h('div', { 'class': 'ot-xbtns' }, btns) : h('small', { 'class': 'ot-xs', text: '📱 फोनको कुनै पनि UPI app ले स्क्यान गर्नुहोस्' }),
          h('small', { 'class': 'ot-xs', text: x.isCod ? 'अहिले तिर्नु वैकल्पिक — बसमा पनि तिर्न सकिन्छ · Optional now, or pay at boarding' : 'तिरेपछि UTR पठाउनुहोस् — अफिसले जाँचेर टिकट पक्का गर्छ · Send the UTR after paying' }),
          /* pro1: the money can only be matched with its UTR, and this box had no place for it */
          h('a', { 'class': 'ot-xa', href: (x.customer && x.customer.pay && x.customer.pay.url) || '#/ticket/' + encodeURIComponent(x.pnr || '') }, '✅ पैसा तिरेँ — UTR पठाउने · I have paid')
        ]));
        qrInto(q2, pay.upiLink, 200);
      } else if (np) {
        cells.push(h('div', { 'class': 'ot-xc ot-xc--pay' }, [
          h('div', { 'class': 'ot-xh', text: '💳 Fonepay QR · ' + cash(tot) }),
          h('small', { 'class': 'ot-xs', text: 'टिकट खोलेर Fonepay QR स्क्यान गर्नुहोस् · Open the ticket to pay by Fonepay' }),
          h('a', { 'class': 'ot-xa ot-xa--pay', href: '#/ticket/' + encodeURIComponent(x.pnr || '') }, '💳 Fonepay बाट तिर्नुहोस्')
        ]));
      }
    }
    return cells.length ? h('div', { 'class': 'ot-x' + (cells.length > 1 ? ' ot-x--2' : '') }, cells) : null;
  }

  /* ---------------- ob1: a mantra on every ticket ----------------
     "har ek ticket ma mantra" - ॐ नमो भगवते वासुदेवाय (assets/audio/mantra-vishnu.mp3; replace the
     file with any recording, e.g. ElevenLabs, same name) after a soft temple bell. 🔇 on the done
     card turns it off on this phone (localStorage ot_mantra=0); the app's reduced-motion /
     a silent tab never blocks the ticket. window.SHG_MANTRA_URL may point to another file. */
  var mAudio = null, mUnlocked = false;
  function mantraOn() { return store('mantra') !== '0' && w.SHG_MANTRA_OFF !== true; }
  function mantraEl() {
    if (mAudio) return mAudio;
    try {
      mAudio = new w.Audio(w.SHG_MANTRA_URL || '/assets/audio/mantra-vishnu.mp3');
      mAudio.preload = 'auto';
    } catch (e) { mAudio = null; }
    return mAudio;
  }
  /* tk5 (17 Dec 2026): the bell and the beep from small files (assets/audio/ui-*.mp3) - building an AudioContext held the
     page for up to a second right at the Book tap. An Apple browser keeps its own tones: there a file may only
     start inside a tap. true = the file answers. */
  var APPLE = /^Apple/.test(w.navigator.vendor || ''), rings = {};
  function ringEl(name) {
    if (!rings[name] || rings[name].error) { rings[name] = new w.Audio('/assets/audio/ui-' + name + '.mp3'); rings[name].preload = 'auto'; }
    return rings[name];
  }
  function ring(name) {
    if (APPLE) return false;
    try {
      var a = ringEl(name);
      if (a.currentTime) a.currentTime = 0;
      var p = a.play();
      if (p && p.then) p.then(null, function () { /* blocked or no net: the ticket is there anyway */ });
    } catch (e) { /* no audio */ }
    return true;
  }
  function mantraUnlock() {
    if (!mantraOn() || mUnlocked) return;
    var a = mantraEl();
    if (!a) return;
    try {
      if (!APPLE) ringEl('bell');   /* fetched now, rings with the ticket */
      else {
        actx = actx || new (w.AudioContext || w.webkitAudioContext)();
        if (actx.state === 'suspended' && actx.resume) actx.resume();
      }
    } catch (e) { /* no Web Audio */ }
    try {
      a.muted = true;
      var pr = a.play();
      var back = function () { try { a.pause(); a.currentTime = 0; } catch (e) { /* not ready */ } a.muted = false; mUnlocked = true; };
      if (pr && pr.then) pr.then(back, function () { a.muted = false; }); else back();
    } catch (e) { a.muted = false; }
  }
  function bell(t0) {
    if (ring('bell')) return true;
    try {
      actx = actx || new (w.AudioContext || w.webkitAudioContext)();
      var base = 528, parts = [[1, 0.22, 3.2], [2.76, 0.09, 1.6], [5.4, 0.05, 0.9], [8.93, 0.025, 0.5]];
      parts.forEach(function (pp) {
        var o = actx.createOscillator(), g = actx.createGain(), t = actx.currentTime + (t0 || 0);
        o.type = 'sine'; o.frequency.value = base * pp[0];
        g.gain.setValueAtTime(0.0001, t);
        g.gain.exponentialRampToValueAtTime(pp[1], t + 0.01);
        g.gain.exponentialRampToValueAtTime(0.0001, t + pp[2]);
        o.connect(g); g.connect(actx.destination); o.start(t); o.stop(t + pp[2] + 0.05);
      });
      return true;
    } catch (e) { return false; }
  }
  function mantraPlay() {
    if (!mantraOn()) return false;
    var a = mantraEl();
    bell(0);
    if (!a) return true;
    try {
      a.muted = false; a.volume = 1; a.currentTime = 0;
      setTimeout(function () {
        try { var pr = a.play(); if (pr && pr.then) pr.then(null, function () { /* blocked: the bell already rang */ }); } catch (e) { /* no audio */ }
      }, 900);
    } catch (e) { /* no audio */ }
    return true;
  }
  function mantraStop() { if (mAudio) { try { mAudio.pause(); mAudio.currentTime = 0; } catch (e) { /* not ready */ } } }
  function mantraToggle() {
    var b = h('button', { type: 'button', 'class': 'ot-mantra', 'aria-pressed': mantraOn() ? 'true' : 'false' });
    var paint = function () {
      b.textContent = mantraOn() ? '🔔 ॐ मन्त्र: ON — बन्द गर्न ट्याप' : '🔇 ॐ मन्त्र: OFF — सुन्न ट्याप';
      b.setAttribute('aria-pressed', mantraOn() ? 'true' : 'false');
    };
    b.addEventListener('click', function () {
      if (mantraOn()) { store('mantra', '0'); mantraStop(); }
      else { store('mantra', '1'); mantraUnlock(); mantraPlay(); }
      paint();
    });
    paint();
    return b;
  }

  var actx = null;
  function beep() {
    if (ring('beep')) return;
    try {
      actx = actx || new (w.AudioContext || w.webkitAudioContext)();
      [660, 990].forEach(function (f, i) {
        var o = actx.createOscillator(), gn = actx.createGain(), t0 = actx.currentTime + i * 0.12;
        o.type = 'sine'; o.frequency.value = f;
        gn.gain.setValueAtTime(0.0001, t0);
        gn.gain.exponentialRampToValueAtTime(0.18, t0 + 0.02);
        gn.gain.exponentialRampToValueAtTime(0.0001, t0 + 0.22);
        o.connect(gn); gn.connect(actx.destination); o.start(t0); o.stop(t0 + 0.24);
      });
    } catch (e) { /* no sound */ }
  }

  function again() {
    clearTimeout(dlTmr); clearInterval(holdTmr);
    mantraStop();
    s.more = ''; s.cap = false;
    s.res = null; s.name = ''; s.phone = ''; s.board = ''; s.pickOpen = false; s.gender = null; s.gTouched = false; s.seats = 1; s.disc = 0; s.discOpen = false;
    s.pay = ''; s.err = ''; s.part = 0; s.partOn = false;
    if (el.pals) el.pals.clear();
    if (!C.cust) { s.cc = C.cc || 'IN'; s.ccTouched = false; if (!C.own) { s.agent = C.company || ''; if (el.agSel) el.agSel.value = s.agent; } }   /* pro1: the next passenger starts clean */
    s.adv = 0; s.advFull = false; if (el.adv) { el.adv.textContent = ''; el.advIn = null; el.advLeft = null; el.dkSeg = null; el.dkIn = null; }   /* adv1 review: the next ticket starts at the minimum */
    root.classList.remove('is-done'); w.SHG_IN_USE = false;
    el.done.hidden = true; el.done.textContent = '';
    el.name.value = ''; el.phone.value = '';
    showErr(''); paintCc(); paintPay(); paintDisc(); ask(0); paintGo();
    el.name.focus();
  }

  /* ---------------- ⚙️ the full SmartBook form, one tap away ---------------- */
  var more = d.getElementById('otMore');
  if (more) {
    more.addEventListener('click', function () {
      if (C.full) { w.location.href = C.full; return; }   /* nf1: on the staff Home the full form is the ticket page */
      var on = !d.documentElement.classList.contains('ot-full');
      d.documentElement.classList.toggle('ot-full', on);
      if (d.documentElement.classList.contains('ot-on')) d.documentElement.classList.toggle('ot-sfull', on);   /* ot7: the staff desk's page fold (onetap.css) - kept off ot-full so a customer's tap restyles only the card and the form */
      more.setAttribute('aria-expanded', on ? 'true' : 'false');
      if (on && C.cust) [['otName', 'sbName'], ['otPhone', 'sbPhone']].forEach(function (p) {   /* app1226: what was typed goes along, it was asked for twice */
        var a = d.getElementById(p[0]), b = d.getElementById(p[1]);
        if (a && b && a.value && !b.value) {
          var fcc = d.getElementById('sbCc');   /* a mobile never goes without its country: the ticket would go to a stranger */
          if (p[0] === 'otPhone' && fcc && fcc.value !== s.cc) { fcc.value = s.cc; var ce = d.createEvent('Event'); ce.initEvent('change', true, true); fcc.dispatchEvent(ce); }
          b.value = a.value; ['input', 'change'].forEach(function (k) { var ev = d.createEvent('Event'); ev.initEvent(k, true, true); b.dispatchEvent(ev); }); }
      });
      more.firstChild.nodeValue = on ? '⚡ एक क्लिक टिकटमा फर्कनुहोस् · Back to one-tap ' : (C.cust ? '🪑 सिट आफैँ छान्नुहोस् · Choose my own seat ' : '⚙️ पूरा फारम · Full form ');
      if (on && more.nextElementSibling) {
        /* tk4: at once, in the same frame as the form - the card above it is gone, a slow glide only showed the jump */
        try { more.scrollIntoView({ behavior: 'instant', block: 'start' }); } catch (e) { /* old browser */ }
      }
    });
  }

  /* nf1: Home's "⚙️ पूरा फारम" lands here as smartbook.php#otfull - open the full form at once, as a tap would */
  if (more && !C.full && !C.cust && w.location.hash === '#otfull') { more.click(); }

  /* ot7 (19 Dec 2026): "Choose my own seat" held a slow phone for a moment because the form's words were being shaped
     for the first time (a Chrome trace: 165 ms of its 200 ms in text shaping, 4x slowed CPU). Once the page is quiet, the
     same words are laid out off screen in the same fonts, twelve per idle moment, and taken away again. Nothing is shown,
     sent or fetched; the form itself is untouched. */
  function warmForm() {
    var sb = d.getElementById('smartBook'), hc = d.documentElement.classList;
    if (!sb || !w.getComputedStyle || hc.contains('ot-full')) return;
    var todo = [], all = sb.getElementsByTagName('*'), k, el, t, n;
    for (k = 0; k < all.length; k++) {
      el = all[k]; t = '';
      for (n = el.firstChild; n; n = n.nextSibling) if (n.nodeType === 3) t += n.nodeValue;
      if (el.placeholder) t += ' ' + el.placeholder;
      t = t.replace(/\s+/g, ' ').replace(/^ | $/g, '');
      if (t) todo.push([el, t.slice(0, 160)]);
    }
    if (!todo.length) return;
    var box = h('div', { 'aria-hidden': 'true', style: 'position:absolute;left:-9999px;top:0;width:360px;visibility:hidden;pointer-events:none' });
    d.body.appendChild(box);
    var i = 0, idle = w.requestIdleCallback || function (f) { return setTimeout(f, 80); };
    function step() {
      if (i >= todo.length || hc.contains('ot-full')) { if (box.parentNode) box.parentNode.removeChild(box); return; }
      var p = h('div', {}), stop = i + 12, cs;
      for (; i < todo.length && i < stop; i++) {
        cs = w.getComputedStyle(todo[i][0]);
        p.appendChild(h('span', { style: 'display:block;font-style:' + cs.fontStyle + ';font-weight:' + cs.fontWeight + ';font-size:' + cs.fontSize + ';font-family:' + cs.fontFamily + ';text-transform:' + cs.textTransform }, [d.createTextNode(todo[i][1])]));
      }
      box.appendChild(p);
      void p.offsetHeight;                              /* laid out now, inside this idle moment */
      idle(step, { timeout: 6000 });
    }
    idle(step, { timeout: 6000 });
  }
  if (C.cust && more) {
    var warmSoon = function () { setTimeout(function () { (w.requestIdleCallback || setTimeout)(warmForm, { timeout: 8000 }); }, 2500); };
    if (d.readyState === 'complete') warmSoon(); else w.addEventListener('load', warmSoon);
  }

  /* ---------------- mg3-p4: the customer home's Sajilo rows land on this card ---------------- */
  if (C.cust) {
    /* the onboarding saved name + mobile after the card was drawn: fill it while still empty */
    w.addEventListener('shg:onboarded', function () {
      if (s.busy || s.res || !paxSeed()) return;
      if (el.name) el.name.value = s.name;
      if (el.phone) el.phone.value = s.phone;
      paintCc(); paintGo(); ask(0);
    });
    /* the bus row's direction / date (41-sajilo.js "सिट हेर्नुहोस्"): a new plan; the old one can not be sold meanwhile */
    w.shgOneTapSet = function (o) {
      o = o || {};
      if (s.busy) return false;
      if (s.res) again();   /* pro1: a day chosen under a finished ticket starts the next one */
      if (o.name && o.phone) {   /* "book again" / "return ticket": the same passenger */
        var t = tel(o.phone);
        s.name = String(o.name).slice(0, 80); s.phone = t.d.slice(0, 10);
        if (o.cc === 'NP' || o.cc === 'IN') { s.cc = o.cc; paintCc(); }
        el.name.value = s.name; el.phone.value = s.phone;
        if (el.pals) el.pals.clear();
      }
      var dt = /^\d{4}-\d{2}-\d{2}$/.test(o.date || '') && o.date >= ist(0) ? o.date : '';
      if (o.dir === 'toNepal' || o.dir === 'toIndia') { s.dir = o.dir; s.date = dt; }
      else if (dt) s.date = dt;
      s.board = ''; s.pickOpen = false; s.plan = null; s.data = null; s.loading = true; s.err = '';
      paintAi();
      ask(0);
      return true;
    };
    /* scroll to the card, one orange ring, the cursor in the first empty box (or on ⚡) */
    w.shgOneTapLand = function (dir, date, who) {
      /* "Choose my own seat" (html.ot-full) hides this card: false keeps 41-sajilo's SmartBook path */
      var hc = d.documentElement.classList;
      if (!hc.contains('ot-cust-on') || hc.contains('ot-full') || root.hidden) return false;
      who = who || {};
      if (dir || date || who.name) { if (!w.shgOneTapSet({ dir: dir, date: date, name: who.name, phone: who.phone, cc: who.cc })) return false; }
      var calm = RMf(), top = root.getBoundingClientRect().top + (w.pageYOffset || 0) - 70;
      try { w.scrollTo({ top: Math.max(0, top), behavior: calm ? 'auto' : 'smooth' }); } catch (e) { w.scrollTo(0, Math.max(0, top)); }
      if (!s.res) {
        var r = ready(), f = !r.nm ? el.name : r.ph.length !== 10 ? el.phone : el.go;
        try { f.focus({ preventScroll: true }); } catch (e) { try { f.focus(); } catch (e2) { /* hidden */ } }
      }
      if (!calm) {
        root.classList.remove('ot-land');
        void root.offsetWidth;
        root.classList.add('ot-land');
        setTimeout(function () { root.classList.remove('ot-land'); }, 900);
      }
      return true;
    };
    /* the three steps on the Sajilo home read as this card: name, mobile, one tap (41-sajilo.js) */
    if (w.SHGSajilo && typeof w.SHGSajilo.add === 'function') {
      w.SHGSajilo.add({
        ne: { c_o1: 'नाम · Name', c_o2: 'मोबाइल · Mobile', c_o3: '⚡ एक ट्याप · One tap' },
        hi: { c_o1: 'नाम · Name', c_o2: 'मोबाइल · Mobile', c_o3: '⚡ एक टैप · One tap' },
        en: { c_o1: 'Name', c_o2: 'Mobile', c_o3: '⚡ One tap' }
      });
      if (typeof w.shgSjCust === 'function') { try { w.shgSjCust(); } catch (e) { /* the Sajilo home redraws itself later */ } }
    }
  }

  /* pro1: the desk's F2 key (admin/smartbook.php) - the next passenger on this card. Never while a sale is running. */
  if (!C.cust) w.shgOneTapNext = function () { if (s.busy || !el.name || !el.name.offsetParent) return false; again(); return true; };

  build();
  if (C.cust) el.done.addEventListener('click', function (e) {   /* tix1: the pay buttons, counted */
    var b = e.target.closest ? e.target.closest('.ot-xa--pay, .ot-act--main') : null;
    if (b && s.res && s.res.status !== 'confirmed') track('pay', b.className.indexOf('ot-xa') === 0 ? 'app' : 'ticket');
  });
  ask(0);
  geoAuto();
  /* p2: after the first paint - focus() forces a layout, and the page is still being built here */
  if (!('ontouchstart' in w)) (w.requestAnimationFrame ? w.requestAnimationFrame.bind(w) : setTimeout)(function () { if (d.activeElement && d.activeElement !== d.body) return; try { el.name.focus({ preventScroll: true }); } catch (e) { el.name.focus(); } });
}(window, document));
