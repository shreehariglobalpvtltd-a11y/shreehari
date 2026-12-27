/* ticket-live.js - keeps the "where is the bus" card of ticket/view.php true (tl1, 27 Dec 2026; includes/ticketpage.php).
   The server has already painted it. From the travel day on it asks /api/whereis.php (the ticket's TRACK key) every 20 s for
   the position, and once a minute - or when the coach has moved on - this page's own part=bus for what only the server
   knows: the crew's marks and the name of the place. Only while somebody looks. No GPS = the timetable, and it says so. */
(function () {
  'use strict';
  var box = document.getElementById('tw'); if (!box) return;
  var W; try { W = JSON.parse(box.getAttribute('data-w')); } catch (e) { return; }
  if (!W || !W.q) return;                                                     // tracking paused or over: the server said so
  var FRESH = 330, EVERY = 20000, SLOW = 120000, NAMES = 60000, EARLY = 43200;               // FRESH = EtaAlerts::FIX_MAX_AGE_SEC + 30
  var TT = 'समयतालिका अनुसार · by timetable, not GPS';
  var DN = ['आइत', 'सोम', 'मंगल', 'बुध', 'बिहि', 'शुक्र', 'शनि'], MN = ['Jan', 'Feb', 'Mar', 'Apr', 'May', 'Jun', 'Jul', 'Aug', 'Sep', 'Oct', 'Nov', 'Dec'];
  var skew = Math.round(Date.now() / 1000) - W.now, okAt = Date.now(), fails = 0, timer = 0, busy = false, over = false, partAt = 0, was = {};
  var dep0 = W.dep - W.delay * 60, arr0 = W.arr ? W.arr - W.delay * 60 : 0;   // without the office's delay, which can change
  var S = { state: W.state, sure: W.sure, delay: W.delay, live: W.live, fix: W.fixAt ? { at: W.fixAt, place: W.place, lat: W.lat, lng: W.lng } : null, plan: W.plan, stops: null, next: W.next, own: '' };

  function now() { return Math.round(Date.now() / 1000) - skew; }             // the server's clock
  function ist(s) { return new Date(s * 1000 + 19800000); }                   // every clock here is India time
  function two(n) { return (n < 10 ? '0' : '') + n; }
  function hm(s) { var d = ist(s); return two(d.getUTCHours()) + ':' + two(d.getUTCMinutes()); }
  function dayOf(s) { var d = ist(s); return d.getUTCDate() + ' ' + MN[d.getUTCMonth()] + ', ' + DN[d.getUTCDay()]; }
  function span(m) { m = Math.max(0, Math.round(m)); if (m < 60) return m + ' मिनेट'; var h = Math.floor(m / 60); m = m % 60; return h >= 48 ? Math.floor(h / 24) + ' दिन' : h + ' घण्टा' + (m && h < 10 ? ' ' + m + ' मिनेट' : ''); }
  function put(k, text) {
    var n = box.querySelector('[data-t="' + k + '"]'); if (!n || was[k] === text) return false;
    was[k] = text; n.hidden = !text; if (text && n.textContent !== text) { n.textContent = text; return true; }
    return false;
  }
  function km(a, b, c, d) { var r = Math.PI / 180, x = (d - b) * r * Math.cos((a + c) / 2 * r), y = (c - a) * r; return 6371 * Math.sqrt(x * x + y * y); }

  /* TripNow's rule (includes/tripnow.php) on what is known now */
  function stateNow() {
    var n = now(), dep = dep0 + S.delay * 60, arr = arr0 ? arr0 + S.delay * 60 : 0;
    if (S.state === 'cancelled' || (S.state === 'arrived' && S.sure)) return S.state;
    if (n > dep + 172800) return 'arrived';
    if (arr && n > arr + 1800 && !S.live) return 'arrived';
    if (S.state === 'arrived') return S.live ? 'road' : 'arrived';
    return S.state === 'road' || n >= dep ? 'road' : 'wait';
  }

  function paint() {
    var n = now(), dep = dep0 + S.delay * 60;
    if (S.live && S.fix && n - S.fix.at > FRESH) S.live = false;              // this phone, or the bus, went silent
    var st = stateNow(), f = S.fix, plan = S.plan, next = S.next, tone = 'tt', tag, big, sub, small = st === 'wait' && !S.live && dayOf(dep) !== dayOf(n);
    if (S.stops && !f && (!plan || Date.now() - partAt > 3 * NAMES)) {         // no GPS and no fresh word from the server: the timetable goes on by itself
      plan = ''; var nx = null;
      S.stops.forEach(function (x) { if (x.ts <= n) plan = x.name; else if (!nx) nx = x; });
      next = nx ? { name: nx.name, time: hm(nx.ts), eta: null } : null;
    }
    if (!S.live && next && next.eta != null) next = { name: next.name, time: next.time, eta: null };
    var pl = f && f.place || '', by = pl.indexOf(' – ') > 0 ? ' को बीचमा' : ' नजिक';
    if (st === 'cancelled') { tone = 'bad'; tag = '🚫 रद्द · Cancelled'; big = 'यो बस रद्द भएको छ'; sub = 'यो बस चल्दैन, कार्यालयमा फोन गर्नुहोस् · This bus is cancelled, please call the office.'; }
    else if (st === 'arrived') {
      tone = 'done'; tag = S.sure ? '🏁 यात्रा सकियो · Arrived' : '🏁 यात्रा सकियो · Journey over';
      big = ((W.end ? W.end + ' ' : '') + (S.sure ? 'पुग्यो' : 'पुगिसकेको हुनुपर्छ')); sub = S.sure ? 'The bus has arrived.' : 'Should have arrived · ' + TT;
    } else if (S.live) {
      tone = 'live'; tag = 'अहिले GPS बाट · LIVE'; big = pl ? pl + by : 'बस नक्सामा देखिन्छ';
      sub = st === 'wait' ? 'बस अझै छुटेको छैन, ' + hm(dep) + ' मा छुट्छ · Not left yet, leaves ' + hm(dep) : 'The bus is near here now';
    } else if (f && st === 'road') {
      tone = 'old'; tag = '⏸ पुरानो GPS · Not live'; big = pl ? pl + by + ' देखिएको थियो' : 'पहिलेको ठाउँ नक्सामा छ';
      sub = span((n - f.at) / 60) + ' अघि (' + hm(f.at) + (dayOf(f.at) === dayOf(n) ? '' : ', ' + dayOf(f.at)) + ') · Last seen then, not live.' + (plan ? ' अहिले ' + plan + ' पुगेको हुनुपर्छ, ' + TT + '.' : '');
    } else if (st === 'wait') {
      tag = '🕐 छुट्न बाँकी · Not left yet'; big = (W.city ? W.city + ' बाट ' : '') + hm(dep) + ' मा छुट्छ';
      sub = dayOf(dep) + (dep > n ? ' · ' + span((dep - n) / 60) + ' बाँकी' : '') + ' · Leaves then';
    } else {
      tag = '📋 ' + TT; big = plan ? plan + ' पुगेको हुनुपर्छ' : 'बस बाटोमा छ';
      sub = 'बसको GPS आएको छैन, यो समयतालिकाको अनुमान हो · No GPS from the bus; this is what the timetable says.';
    }
    var lead = was.tone !== undefined && (was.tone !== tone || (was.big !== undefined && was.big !== big)); was.tone = tone;
    box.className = 'card tw ' + tone + (small ? ' small' : '') + (lead ? ' new' : '');
    put('tag', tag); put('big', big); put('sub', sub);
    put('late', S.delay > 0 && st !== 'arrived' && st !== 'cancelled' ? '⏰ ' + span(S.delay) + ' ढिला · late' : '');
    put('next', next && st === 'road' ? 'अब · Next: ' + next.name + (next.eta != null ? ' · लगभग ' + span(next.eta) : next.time ? ' · ' + next.time + ' (तालिका · timetable)' : '') : '');
    put('own', S.live ? S.own : '');
    var off = fails > 0 && Date.now() - okAt > 45000;
    put('ck', (off ? '📡 इन्टरनेट छैन वा ढिलो छ · No fresh answer. ' : '') + 'हेरिएको · Checked ' + hm(Math.round(okAt / 1000) - skew) + ' (भारतको समय · India time)');
  }

  /* one answer of WhereIs::status(). It does not know the crew's marks and its order of stops is the office's list, so the state
     and the names stay with named(). @return true = ask for the names now */
  function take(d) {
    var n = now(), tl = d.timeline || [], old = S.fix, was0 = S.live, here = !!d.live && d.lat != null, moved = false;
    S.delay = Math.max(0, d.delayMin || 0);
    if (d.depTs) dep0 = d.depTs;
    S.live = here || (S.live && !!old && n - old.at <= FRESH);                 // named() may know a fresh place that is off the usual road
    if (d.state === 'cancelled') S.state = 'cancelled';
    else if (d.tripStatus === 'arrived') { S.state = 'arrived'; S.sure = true; }
    else if (d.tripStatus === 'departed' && S.state === 'wait') S.state = 'road';
    if (tl.length) {
      S.stops = tl.filter(function (x) { return x.ts; }).map(function (x) { return { name: x.name, ts: x.ts + S.delay * 60 }; }).sort(function (x, y) { return x.ts - y.ts; });
    }
    S.own = '';
    if (here) {
      var gap = old && old.lat != null ? km(old.lat, old.lng, d.lat, d.lng) : 1e6, keep = gap < 8;   // still beside the named place
      moved = gap > 2;
      S.fix = { at: n - Math.max(0, d.fixAge || 0), place: keep ? old.place : '', lat: keep ? old.lat : d.lat, lng: keep ? old.lng : d.lng };
      if (!keep) S.next = null;
      if (d.passed) S.own = '⚠ बस तपाईंको चढ्ने ठाउँ काटिसक्यो, कार्यालयमा फोन गर्नुहोस् · The bus has passed your stop, call the office.';
      else if (d.onBoard && d.dropEtaMin != null) S.own = '🏁 ' + d.drop + ' पुग्न लगभग ' + span(d.dropEtaMin) + ' · to your stop';
      else if (d.etaMin != null && !d.notLeft) S.own = '📍 तपाईंको ठाउँ ' + d.stop + ' आइपुग्न लगभग ' + span(d.etaMin) + ' · to your pickup';
    } else if (!S.live && d.lastKnown && d.lastAtIso) {
      var t = Math.round(Date.parse(d.lastAtIso) / 1000);
      if (!old || t > old.at + 60) { S.fix = { at: t, place: '', lat: d.lastLat, lng: d.lastLng }; moved = true; }
    }
    return moved || was0 !== S.live;
  }
  /* the server's own card again (TicketPage::part) */
  function named(d) {
    if (d.state === 'cancelled') { S.state = 'cancelled'; return; }
    if (d.state === 'changed') { over = true; return; }
    S.state = d.state; S.sure = d.sure; S.delay = d.delay; S.live = d.live; S.plan = d.plan; S.next = d.next;
    W.end = d.end; dep0 = d.dep - d.delay * 60; arr0 = d.arr ? d.arr - d.delay * 60 : 0;
    if (d.fixAt) S.fix = { at: d.fixAt, place: d.place, lat: d.lat, lng: d.lng };
  }

  function due() { return now() >= Math.min(W.from, dep0 - EARLY); }          // before the travel day there is nothing to ask
  function rest() { return S.state === 'cancelled' || (S.state === 'arrived' && S.sure); }
  function plus(ms) { clearTimeout(timer); if (!over && !document.hidden) timer = setTimeout(ask, ms); }
  function pace() { return fails ? Math.min(SLOW, EVERY * Math.pow(2, fails)) * (0.85 + Math.random() * 0.3) : S.state === 'arrived' || !due() ? SLOW : EVERY; }
  function ask() {
    if (busy || over || document.hidden) return;
    if (!due() || rest()) { paint(); if (!rest()) plus(60000); return; }
    busy = true;
    var ctl = window.AbortController ? new AbortController() : null, kill = setTimeout(function () { if (ctl) ctl.abort(); }, 12000);
    var opt = { cache: 'no-store', credentials: 'omit', signal: ctl ? ctl.signal : undefined };
    fetch('/api/whereis.php?' + W.q, opt).then(function (r) {
      if (r.status === 404) { over = true; return null; }
      return r.json();
    }).then(function (j) {
      if (over) { end(); return; }
      if (!j || !j.ok || !j.data) throw new Error('bad');
      var at = Date.parse(j.data.updatedAt); if (at) skew = Math.round((Date.now() - at) / 1000);
      okAt = Date.now(); fails = 0;
      if (take(j.data) || Date.now() - partAt >= NAMES) {
        partAt = Date.now();
        return fetch('/ticket/view.php?part=bus&' + W.q, opt).then(function (r) { return r.json(); }).then(function (p) { if (p && p.ok && p.data) named(p.data); if (over) end('यो टिकट बदलिएको छ, पेज फेरि खोल्नुहोस् · This ticket has changed, open the page again.'); else paint(); }, paint);
      }
      paint();
    }).catch(function () { fails++; paint(); }).then(function () { clearTimeout(kill); busy = false; plus(pace()); });
  }
  /* the link was paused by the office, or the journey is over */
  function end(why) {
    S.live = false; S.fix = null; S.own = ''; paint();
    var go = box.querySelector('[data-t="go"]'); if (go) go.hidden = true;
    put('off', why || '⏸ लाइभ ठाउँ अहिले हेर्न मिल्दैन, कार्यालयमा फोन गर्नुहोस् · Live tracking is paused or has ended, please call the office.');
  }
  document.addEventListener('visibilitychange', function () { if (document.hidden) clearTimeout(timer); else { paint(); plus(Date.now() - okAt > EVERY ? 0 : 1500); } });
  setInterval(function () { if (!document.hidden) paint(); }, 30000);         // the countdown and the age go on without a network
  if (window.fetch) plus(1500);
})();
