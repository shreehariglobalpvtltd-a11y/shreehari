<?php
/**
 * b.php - the ticket link (st1, 28 Dec 2026, owner: "link pathaune, naam ra number matra halera ticket katne, Facebook WhatsApp jata pani khulne").
 *
 *     https://www.shreehariglobal.in/b            the company's link
 *     https://www.shreehariglobal.in/b/MSA        a counter's link: its town is the pickup, the ticket is counted as "link:msa"
 *     https://www.shreehariglobal.in/b/SHG-0008   an agent's own link: the ticket is credited to that agent
 *
 * Name and mobile; the day, the pickup and the number of people are filled in and may be changed. To India the passenger says where to get
 * down (it decides the fare); the berth is chosen by us, or tapped on the bus map (ls1, 31 Dec 2026). It sells through the same public door
 * as the home page's card (POST /api/quick-ticket.php customer_plan / customer_sell), so its fares, limits, cut-off, advance rule and
 * mobile code are the same ones. Nothing is sold here and nothing is stored here. No name or number is ever read from the address.
 */
declare(strict_types=1);
defined('SHG_APP') || define('SHG_APP', true);
require_once __DIR__ . '/includes/bootstrap.php';
foreach (['fare', 'seats', 'boarding', 'counterdesk', 'agentwallet', 'quickticket', 'rundays'] as $f) {
    require_once INCLUDE_PATH . '/' . $f . '.php';
}
Security::requireRateLimit('book_link', Security::clientIp(), 120, 300);
$e = static fn($v): string => Security::e((string) $v);
$raw = $_GET['c'] ?? '';
if (preg_match('#^/b/([A-Za-z0-9-]{2,16})/?$#', (string) parse_url((string) ($_SERVER['REQUEST_URI'] ?? ''), PHP_URL_PATH), $m) === 1) {
    $raw = $m[1];
}
$raw = strtoupper(Security::clean(is_scalar($raw) ? (string) $raw : '', 16));
require_once INCLUDE_PATH . '/salecode.php';
if (!SaleCode::ok($raw, $_GET['s'] ?? null)) { $raw = ''; }      // qc1: a QR whose seal does not fit is the office's
$who = ''; $town = ''; $agent = ''; $tel = ''; $src = 'link:web'; $nepal = false;
try {
    $d = $raw !== '' ? CounterDesk::get($raw) : null;
    if ($d !== null && (int) $d['is_active'] === 1) {
        $who   = (string) $d['name'];
        $town  = trim((string) (preg_split('/\s+[\x{2014}\x{2013}-]\s+/u', $who)[0] ?? ''));
        $tel   = trim((string) (explode('/', (string) ($d['phone'] ?? ''))[0]));
        $src   = 'link:' . strtolower((string) $d['code']);
        $nepal = CounterDesk::side((string) $d['code']) === 'nepal';
    } elseif ($raw !== '' && ($id = AgentWallet::resolveAgentCodeFromString($raw)) !== null && $id > 0) {
        $agent = AgentWallet::agentCodeLabel((int) $id) ?: '';
        $src   = $agent !== '' ? 'link:' . strtolower($agent) : $src;
    }
} catch (Throwable $x) {
    Logger::warning('book link: code not read', ['e' => $x->getMessage()]);
}
/* the next days the bus runs; the plan (server) decides again at every tap */
$days = [];
foreach (RunDays::days(todayISO(), 16) as $day => $r) {
    if ($r['runs'] && $r['open'] && count($days) < 7) {
        $days[] = $day;
    }
}
$boot = ['town' => $town, 'agent' => $agent, 'src' => $src, 'dir' => $nepal ? 'toIndia' : 'toNepal', 'cc' => $nepal ? 'NP' : 'IN', 'days' => $days, 'today' => todayISO(), 'csrf' => Security::csrfToken(), 'hi' => preg_replace('/\D/', '', (string) Settings::chatWhatsApp())];
$self = appUrl('b' . ($raw !== '' && ($who !== '' || $agent !== '') ? '/' . ($agent !== '' ? $agent : $raw) : ''));
$say  = 'भारत ⇄ नेपाल स्लिपर बस। नाम र मोबाइल नम्बर हाल्नुहोस्, सिट तुरुन्तै। ' . RunDays::say('ne');
header('Cache-Control: no-store, private');
header('X-Robots-Tag: noindex');
?><!doctype html>
<html lang="ne"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width,initial-scale=1,viewport-fit=cover"><meta name="theme-color" content="#0A2A5E">
<title>टिकट काट्नुहोस् · S Hari Global</title><meta name="description" content="<?= $e($say) ?>">
<meta property="og:type" content="website"><meta property="og:site_name" content="S Hari Global"><meta property="og:url" content="<?= $e($self) ?>"><meta property="og:title" content="🎫 बसको टिकट काट्नुहोस्<?= $who !== '' ? ' · ' . $e($town) : '' ?> · S Hari Global"><meta property="og:description" content="<?= $e($say) ?>"><meta property="og:image" content="<?= $e(appUrl('assets/img/og-shg.png')) ?>"><meta property="og:image:width" content="1200"><meta property="og:image:height" content="630">
<link rel="icon" href="/pos/icon-192.png">
<style>
*{box-sizing:border-box}[hidden]{display:none!important}body{margin:0;background:#EEF2F8;color:#101A2C;font:17px/1.45 Poppins,"Noto Sans Devanagari","Nirmala UI",system-ui,sans-serif}
header{background:linear-gradient(100deg,#0A2A5E,#123F86);color:#fff;display:flex;gap:12px;align-items:center;padding:13px 16px;border-bottom:4px solid #DD5F06}header img{width:48px;height:48px;border-radius:50%;background:#fff}header b{display:block;font-size:19px}header span{opacity:.88;font-size:14px}
main{max-width:560px;margin:0 auto;padding:14px 14px 120px}section{background:#fff;border:1px solid #D5DCE8;border-radius:18px;padding:15px;margin:0 0 12px}h2{margin:0 0 10px;font-size:17px}
label{display:block;margin:0 0 11px;font-weight:700;font-size:14.5px;color:#4A566E}input,select,button{font:inherit}input,select{display:block;width:100%;min-height:54px;border:1.5px solid #B9C5D8;border-radius:13px;padding:8px 13px;font-size:19px;background:#fff;color:#101A2C;margin-top:3px}input:focus,select:focus,button:focus-visible,a:focus-visible{outline:3px solid #0A2A5E55;border-color:#0A2A5E}
.s{display:flex;gap:8px;flex-wrap:wrap}.s button{flex:1 1 0;min-height:52px;border:1.5px solid #B9C5D8;border-radius:13px;background:#fff;color:#101A2C;font-weight:700;white-space:nowrap;padding:0 10px}.s button[aria-pressed=true]{background:#0A2A5E;color:#fff;border-color:#0A2A5E}.d button{flex:1 0 74px}
.sum{display:flex;justify-content:space-between;gap:10px;align-items:flex-end}.sum b{font-size:25px;color:#0A2A5E}.sum small,.hint{color:#4A566E;font-weight:500;font-size:14px}.hint{margin:8px 0 0}
.go{position:fixed;left:0;right:0;bottom:0;background:#fff;border-top:1px solid #D5DCE8;padding:10px 14px calc(10px + env(safe-area-inset-bottom))}.go button,.b{display:block;width:100%;max-width:532px;margin:0 auto;min-height:62px;border:0;border-radius:16px;background:#C24F00;color:#fff;font-size:20px;font-weight:800;text-align:center;text-decoration:none;padding:15px 12px}.go button:disabled{opacity:.55}.b{margin:10px 0 0;font-size:18px;min-height:56px}.b.g{background:#0B7A3B}.b.w{background:#fff;color:#0A2A5E;border:1.5px solid #0A2A5E}
.m{border-radius:13px;padding:12px 14px;font-weight:700;background:#FBE3E1;color:#9E1C14;margin:0 0 12px}.ok{text-align:center}.ok .n{font-size:30px;font-weight:900;color:#0A2A5E}.ok .seat{font-size:46px;font-weight:900;line-height:1.1}.ok p{margin:6px 0}.ok img{max-width:100%;border:1px solid #D5DCE8;border-radius:12px;margin-top:10px}
.pick{display:flex;gap:10px;align-items:center;justify-content:space-between}.pick b{font-size:18px}.pick button,.x{min-height:48px;border:1.5px solid #0A2A5E;border-radius:13px;background:#fff;color:#0A2A5E;font-weight:800;padding:0 14px}
#map .s{margin:12px 0 0}.bus{margin:12px 0 0;border:1.5px solid #B9C5D8;border-radius:16px;padding:10px 6px;background:#F6F8FC}.bus p{margin:0 0 8px;text-align:center;color:#4A566E;font-size:14px;font-weight:700}.row{display:flex;justify-content:center;gap:4px;margin:0 0 6px}.row i{flex:0 0 14px}
.row button{flex:0 1 52px;min-width:0;min-height:50px;border:1.5px solid #0B7A3B;border-radius:10px;background:#fff;color:#0B5A2C;font-weight:800;font-size:15px;padding:0}.row button[aria-pressed=true]{background:#0A2A5E;border-color:#0A2A5E;color:#fff}.row button:disabled{background:#DDE3ED;border-color:#DDE3ED;color:#5B6B87;font-weight:600}.row button.women:disabled{background:#FBE0EC;border-color:#E9A9C6;color:#8A1F55}
.key{display:flex;flex-wrap:wrap;gap:6px 14px;margin:10px 0 0;font-size:14px;color:#4A566E}.key span::before{content:"";display:inline-block;width:14px;height:14px;border-radius:4px;margin-right:6px;vertical-align:-2px;border:1.5px solid #0B7A3B;background:#fff}.key .t::before{background:#DDE3ED;border-color:#DDE3ED}.key .f::before{background:#FBE0EC;border-color:#E9A9C6}.key .y::before{background:#0A2A5E;border-color:#0A2A5E}
@media(prefers-reduced-motion:no-preference){.ok{animation:u .25s ease-out}@keyframes u{from{transform:translateY(14px);opacity:.3}}}
</style></head><body>
<header><img src="/pos/icon-192.png" alt=""><div><b>S Hari Global</b><span><?= $who !== '' ? $e($who) : 'भारत ⇄ नेपाल स्लिपर बस' ?></span></div></header>
<main><div id="m" class="m" role="alert" hidden></div>
<form id="f" autocomplete="on" novalidate>
  <section><h2>🎫 नाम र नम्बर हाल्नुहोस्</h2>
    <label>नाम · Name<input id="name" maxlength="60" autocomplete="name" enterkeyhint="next"></label>
    <label>मोबाइल (WhatsApp) · Mobile<input id="phone" inputmode="tel" maxlength="16" autocomplete="tel" enterkeyhint="go"></label>
    <div class="s" id="cc"><button type="button" data-v="IN">🇮🇳 +91</button><button type="button" data-v="NP">🇳🇵 +977</button></div></section>
  <section><div class="s" id="dir"><button type="button" data-v="toNepal">→ नेपाल</button><button type="button" data-v="toIndia">→ भारत · India</button></div>
    <div class="s d" id="days" style="margin:10px 0 12px"></div>
    <label>चढ्ने ठाउँ · Pickup<select id="stop"></select></label>
    <label id="dropB" hidden>ओर्लने ठाउँ · Get down at<select id="drop"></select></label>
    <label style="margin-bottom:4px">कति जना · People</label><div class="s" id="num"></div></section>
  <section><div class="pick"><div aria-live="polite">💺 <b id="seatT">सिट हामी मिलाउँछौँ</b><br><small class="hint" id="seatS">We choose a good berth</small></div><button type="button" id="seatB" aria-expanded="false" aria-controls="map">सिट छान्ने</button></div>
    <div id="map" hidden></div></section>
  <section aria-live="polite"><div class="sum"><div id="trip"><small>बस हेर्दैछु… · Loading</small></div><b id="fare"></b></div>
    <div id="advB" hidden><label style="margin:12px 0 6px">अहिले कति तिर्ने? · Pay now<input id="adv" inputmode="numeric" maxlength="6" autocomplete="off"></label><div class="s" id="advS"></div></div><p class="hint" id="rule"></p></section>
</form>
<section id="done" class="ok" hidden></section>
<p style="text-align:center"><a href="/route-map.php" style="color:#0A2A5E;font-weight:700">🗺️ बस चढ्ने ठाउँ आउने बाटो · Map</a></p>
<?php if ($tel !== ''): ?><p style="text-align:center"><a href="tel:<?= $e(preg_replace('/[^\d+]/', '', $tel)) ?>" style="color:#0A2A5E;font-weight:700">📞 <?= $e($town . ' ' . $tel) ?></a></p><?php endif; ?></main>
<div class="go" id="go"><button type="button" id="send" disabled>टिकट काट्ने</button></div>
<script>
(function () {
  'use strict';
  var B = <?= json_encode($boot, JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT | JSON_UNESCAPED_UNICODE) ?>, $ = function (i) { return document.getElementById(i); };
  var S = { dir: B.dir, date: '', n: 1, cc: B.cc, stop: B.town, own: true, more: '', adv: null, full: false, drop: '', g: '', pick: [], sid: 0, deck: 0, open: false }, M = null, mapTurn = 0, P = null, turn = 0, busy = false, W = ['आइत', 'सोम', 'मंगल', 'बुध', 'बिही', 'शुक्र', 'शनि'];
  var esc = function (s) { return String(s == null ? '' : s).replace(/[&<>"']/g, function (c) { return '&#' + c.charCodeAt(0) + ';'; }); }, rs = function (v) { return '₹' + Math.round(+v || 0).toLocaleString('en-IN'); };
  function post(o, again) {
    return fetch('/api/quick-ticket.php', { method: 'POST', credentials: 'same-origin', cache: 'no-store', headers: { 'Content-Type': 'application/json', 'X-CSRF-Token': B.csrf }, body: JSON.stringify(o) }).then(function (r) {
      if ((r.status === 419 || r.status === 403) && !again) return fetch('/api/csrf.php', { credentials: 'same-origin', cache: 'no-store' }).then(function (x) { return x.json(); }).then(function (x) { B.csrf = (x.data && x.data.csrf) || B.csrf; return post(o, true); });
      return r.json().then(function (j) { j.http = r.status; return j; });
    });
  }
  function err(t) { $('m').innerHTML = t || ''; $('m').hidden = !t; if (t) $('m').scrollIntoView({ block: 'center' }); }
  function seg(i, v) { [].forEach.call($(i).children, function (b) { b.setAttribute('aria-pressed', b.dataset.v === String(v)); }); }
  /* the smallest advance of this sale (0 = no advance here: paid at the counter or on boarding), and what the passenger chose: any sum up to the fare */
  function low() { return P && P.advance && +P.advance.min > 0 && S.cc !== 'NP' && P.direction !== 'toIndia' && P.fare && +P.fare.total > +P.advance.min ? +P.advance.min : 0; }
  function adv() { var m = low(); return !m ? 0 : S.full ? +P.fare.total : Math.min(+P.fare.total, S.adv === null ? m : S.adv); }
  function chips() {
    var m = low(), t = m ? +P.fare.total : 0, l = m ? [m, 1000, Math.round(t / 2)].filter(function (v, i, x) { return v >= m && v < t && x.indexOf(v) === i; }).sort(function (a, b) { return a - b; }) : []; $('advB').hidden = !m; if (!m) return;
    if (document.activeElement !== $('adv')) $('adv').value = adv(); var now = adv(); $('advS').innerHTML = l.map(function (v) { return '<button type="button" data-v="' + v + '" aria-pressed="' + (!S.full && v === now) + '">' + rs(v) + '</button>'; }).join('') + '<button type="button" data-v="full" aria-pressed="' + (now >= t) + '">पूरा ' + rs(t) + '</button>';
  }
  function draw() {
    seg('dir', S.dir); seg('days', P ? P.date : S.date); seg('num', S.n); seg('cc', S.cc); var a = adv(), m = low(), b = $('send'); chips();
    $('trip').innerHTML = P ? '<b style="font-size:18px">' + esc(P.from + ' → ' + P.to) + '</b><br><small>' + esc(P.dateLabel) + ' · ' + esc(P.boardingName) + ' ' + esc(P.boardingTime || P.depTime) + (P.dropName ? ' → ' + esc(P.dropName) : '') + '</small>' + (S.far && P.direction === 'toNepal' ? '<br><b style="font-size:15px;color:#9E1C14">' + esc(S.far) + ' बाट ' + at() + ' आएर बस चढ्नुहोस् · Come to ' + at() + ' to board</b>' : '') : '';
    var ask = P && (P.drops || []).length && !P.drop; $('fare').textContent = P && P.fare && !ask ? rs(P.fare.total) : ''; $('rule').textContent = !P ? '' : ask ? 'ओर्लने ठाउँ छान्नुहोस्, अनि भाडा देखिन्छ · Choose where to get down to see the fare' : m && a < m ? '⚠️ कम्तीमा ' + rs(m) + ' · At least ' + rs(m) : m && a >= P.fare.total ? 'पूरा भाडा अहिले · The whole fare now' : a ? 'अहिले ' + rs(a) + ', बाँकी ' + rs(P.fare.total - a) + ' बस चढ्दा वा त्यसअघि अनलाइन · The rest on boarding, or online before. ' + ((P.advance && P.advance.note) || '') : 'पैसा बस चढ्दा वा काउन्टरमा तिर्नुहोस् · Pay at the counter or when you board';
    seats(); $('stop').disabled = $('drop').disabled = busy; b.disabled = busy || !P || S.drop !== (P.drop || ''); b.textContent = busy ? 'एकछिन…' : a ? 'सिट राख्ने · ' + rs(a) + ' तिर्ने' : 'टिकट काट्ने · Get ticket';
  }
  /* ---- the berth: ours, or the passenger's own taps ---- */
  function names() { return S.pick.map(function (i) { return M && M.seats[i] ? M.seats[i].l : i; }).join(', '); }
  function seats() {
    var n = S.pick.length, t = $('seatT'), s = $('seatS'); $('seatB').disabled = busy || !P; $('seatB').setAttribute('aria-expanded', S.open); $('seatB').textContent = S.open ? (n === S.n ? 'भयो · Done' : 'बन्द गर्ने') : n ? 'फेर्ने · Change' : 'सिट छान्ने';
    t.textContent = n ? 'तपाईंको सिट: ' + names() : 'सिट हामी मिलाउँछौँ'; s.textContent = n && n < S.n ? 'अझै ' + (S.n - n) + ' वटा छान्नुहोस् · Choose ' + (S.n - n) + ' more' : n ? 'You chose this' : 'We choose a good berth'; $('map').hidden = !S.open; if (!S.open) return;
    if (!M) { $('map').innerHTML = '<p class="hint">सिट हेर्दैछु… · Loading</p>'; return; }
    var d = M.decks[S.deck] || M.decks[0], cell = function (i) { var x = M.seats[i] || { l: i, s: 'taken' }, on = S.pick.indexOf(i) >= 0, ok = x.s === 'free' || on; return '<button type="button" data-seat="' + esc(i) + '" class="' + (x.s === 'women' ? 'women' : '') + '" aria-pressed="' + on + '"' + (ok ? '' : ' disabled') + ' aria-label="' + esc(x.l) + (on ? ', छानेको' : ok ? ', खाली' : x.s === 'women' ? ', महिलाको' : x.s === 'men' ? ', पुरुषको' : ', बिक्यो') + '">' + esc(x.l) + '</button>'; };
    var at = document.activeElement && document.activeElement.dataset ? document.activeElement.dataset : {}, f = at.seat ? '[data-seat="' + at.seat + '"]' : at.v && document.activeElement.parentNode.id ? '#' + document.activeElement.parentNode.id + ' [data-v="' + at.v + '"]' : '';
    $('map').innerHTML = (S.n === 1 ? '<div class="s" id="gen"><button type="button" data-v="Male" aria-pressed="' + (S.g === 'Male') + '">पुरुष · Man</button><button type="button" data-v="Female" aria-pressed="' + (S.g === 'Female') + '">महिला · Woman</button></div>' : '')
      + (M.decks.length > 1 ? '<div class="s" id="deck">' + M.decks.map(function (x, i) { return '<button type="button" data-v="' + i + '" aria-pressed="' + (i === S.deck) + '">' + esc({ L: 'तल · Lower', U: 'माथि · Upper' }[x.key] || x.label) + '</button>'; }).join('') + '</div>' : '')
      + '<div class="bus"><p>⬆️ बसको अगाडि · Front</p>' + d.rows.map(function (r) { return '<div class="row">' + r.left.map(cell).join('') + '<i></i>' + r.right.map(cell).join('') + '</div>'; }).join('') + '</div>'
      + '<div class="key"><span>खाली · Free</span><span class="y">तपाईंको · Yours</span><span class="t">मिल्दैन · Not free</span><span class="f">महिलाको · Women</span></div>'
      + (S.n === 1 && !S.g ? '<p class="hint">पुरुष वा महिला छान्नुभयो भने अरू सिट पनि खुल्न सक्छ · Choose man or woman to see more berths</p>' : '') + (S.pick.length ? '<button type="button" class="x" id="auto" style="margin-top:10px;width:100%">सिट हामीलाई मिलाउन दिने · Let us choose</button>' : '');
    if (f && (f = $('map').querySelector(f))) f.focus();
  }
  function map() {
    if (!P || !S.open) return; var me = ++mapTurn, sid = P.scheduleId;
    post({ action: 'customer_seats', scheduleId: sid, seats: S.n, gender: S.g }).then(function (r) {
      if (me !== mapTurn || !P || P.scheduleId !== sid) return; if (!r.ok) { S.open = false; S.pick = []; draw(); return err(esc(r.error || r.message || 'सिट देखाउन सकिएन · No seat map')); }
      M = r.data; S.sid = sid; var ok = function (i) { return M.seats[i] && M.seats[i].s === 'free'; }, lost = S.pick.filter(function (i) { return !ok(i); }).map(function (i) { return M.seats[i] ? M.seats[i].l : i; }).join(', '); S.pick = S.pick.filter(ok); if (S.deck >= M.decks.length) S.deck = 0; draw(); if (lost) err('सिट ' + esc(lost) + ' अब मिल्दैन, अर्को छान्नुहोस्। टिकट काटिएको छैन · Berth ' + esc(lost) + ' is not free now, choose another. Nothing was sold');
    }, function () { if (me === mapTurn) { S.open = false; draw(); err('नेट छैन, फेरि थिच्नुहोस् · No network'); } });
  }
  function unpick() { S.pick = []; M = null; S.sid = 0; mapTurn++; }
  function at() { return esc((/chiloda/i.test(P.boardingName) ? 'Ahmedabad, ' : '') + P.boardingName); }
  function plan(keep) {
    var me = ++turn; if (!keep) P = null; draw();
    return post({ action: 'customer_plan', direction: S.dir, date: S.date, boarding: S.stop, drop: S.drop, seats: S.n, agentCode: B.agent, gender: S.n === 1 ? S.g : '' }).then(function (r) {
      if (me !== turn) return; if (!r.ok) { P = null; draw(); return err(esc(r.error || r.message || 'बस भेटिएन · No bus')); }
      /* the counter's town is no pickup of this bus now: never another town without a word - the bus is met at Ahmedabad */
      if (S.own && S.stop && r.data.matchedDesk === false && r.data.direction === 'toNepal') { S.own = false; S.far = B.town; S.stop = 'S Hari Parking'; return plan(keep); }
      if (!keep) err(''); P = r.data; S.dir = P.direction; var h = '', now = String(P.boarding || '').split(' @ ')[0];
      (P.stops || []).forEach(function (s) { h += '<option value="' + esc(s.name) + '"' + (s.name === now ? ' selected' : s.ahead === false ? ' disabled' : '') + '>' + esc(s.short || s.name) + (s.time ? ' · ' + esc(s.time) : '') + (s.ahead === false ? ' (गइसक्यो)' : '') + '</option>'; }); $('stop').innerHTML = h; S.stop = now;
      var dl = P.drops || []; $('dropB').hidden = !dl.length; S.drop = P.drop || ''; $('drop').innerHTML = '<option value="">— छान्नुहोस् · Choose —</option>' + dl.map(function (s) { return '<option value="' + esc(s.name) + '"' + (s.name === S.drop ? ' selected' : '') + '>' + esc(s.short || s.name) + '</option>'; }).join('');
      /* another bus: the berths tapped on the last one mean nothing here */
      if (S.sid && S.sid !== P.scheduleId) unpick(); days(); draw(); if (S.open) map();
    }, function () { if (me === turn) { P = null; draw(); err('नेट छैन, फेरि थिच्नुहोस् · No network'); } });
  }
  function days() { var l = B.days.slice(); if (P && l.indexOf(P.date) < 0) l.unshift(P.date); $('days').innerHTML = l.map(function (d) { var x = new Date(d + 'T12:00'); return '<button type="button" data-v="' + d + '">' + (d === B.today ? 'आज' : (x - new Date(B.today + 'T12:00')) === 864e5 ? 'भोलि' : W[x.getDay()] + ' ' + x.getDate()) + '</button>'; }).join(''); }
  function link(u) { if (!u) return ''; try { var x = new URL(u, location.href); return /^https?:$/.test(x.protocol) ? x.href : ''; } catch (e) { return ''; } }
  function done(x, went) {
    var paid = x.status === 'confirmed', pay = x.customer && x.customer.pay && x.customer.pay.url ? link(x.customer.pay.url) : ''; $('f').hidden = $('go').hidden = true; $('done').hidden = false; err('');
    if (!paid && pay) { $('done').innerHTML = '<p class="n">⏳ सिट राखियो</p><div class="seat">' + esc((x.seatLabels || []).join(', ')) + '</div><p><b>' + esc(x.pnr) + '</b></p><p>' + (x.expiresIn > 0 ? Math.floor(x.expiresIn / 60) + ' मिनेटभित्र तिर्नुहोस्, नत्र सिट छुट्छ · Pay in time to keep the seat' : 'पैसा तिरेपछि टिकट पक्का हुन्छ') + '</p><a class="b" href="' + esc(pay) + '">💳 ' + rs(x.advance && x.advance.now ? x.advance.now : x.total) + ' तिर्ने · Pay now</a>'; scrollTo(0, 0); return setTimeout(function () { location.href = pay; }, 1800); }
    $('done').innerHTML = '<p class="n">' + (paid ? '✅ टिकट बन्यो' : '⏳ सिट राखियो') + '</p><p>' + esc(x.name) + ' · ' + (S.cc === 'NP' ? '+977 ' : '+91 ') + esc(x.phone) + '</p><div class="seat">' + esc((x.seatLabels || []).join(', ')) + '</div><p><b>' + esc(x.pnr) + '</b></p><p>' + esc(x.route) + '<br>' + esc(x.dateLabel) + ' · ' + esc(x.boardingName) + ' ' + esc(x.boardingTime) + (went ? ' → ' + esc(went) : '') + '</p><p><b>' + rs(x.total) + '</b> ' + (x.isCod ? 'काउन्टरमा वा बस चढ्दा तिर्नुहोस् · Pay at the counter or on boarding' : '') + '</p>'
      + (x.ticketPage ? '<a class="b" href="' + esc(link(x.ticketPage)) + '">🎫 टिकट खोल्ने · Open ticket</a>' : '') + (x.familyLink ? '<a class="b w" href="https://wa.me/?text=' + encodeURIComponent('मेरो बस यहाँ हेर्नुहोस् · Follow my bus: ' + x.familyLink) + '" target="_blank" rel="noopener">👨‍👩‍👧 परिवारलाई पठाउने · Family</a>' : '')
      + (B.hi.length > 9 && !(x.whatsapp && x.whatsapp.sent) ? '<a class="b g" href="https://wa.me/' + B.hi + '?text=' + encodeURIComponent('Hi ' + x.pnr) + '" target="_blank" rel="noopener">💬 WhatsApp मा टिकट लिने</a>' : '') + '<button type="button" class="b w" id="more">➕ अर्को यात्रु</button>'; scrollTo(0, 0);
    $('more').onclick = function () { $('name').value = $('phone').value = ''; S.more = ''; S.adv = null; S.full = false; unpick(); S.open = false; S.g = ''; $('done').hidden = true; $('f').hidden = $('go').hidden = false; plan(); };
  }
  function sell() {
    if (busy || !P || S.drop !== (P.drop || '')) return; var nm = $('name').value.trim(), ph = $('phone').value.replace(/\D/g, ''); if (ph.length === 13 && ph.slice(0, 3) === '977') ph = ph.slice(3); if (ph.length === 12 && ph.slice(0, 2) === '91') ph = ph.slice(2); if (ph.length === 11 && ph[0] === '0') ph = ph.slice(1);
    if (nm.length < 2) { err('नाम लेख्नुहोस् · Enter your name'); return $('name').focus(); } if (ph.length !== 10) { err('मोबाइल नम्बर १० अंकको लेख्नुहोस् · 10-digit mobile'); return $('phone').focus(); }
    if ((P.drops || []).length && !P.drop) { err('ओर्लने ठाउँ छान्नुहोस् · Choose where to get down'); return $('drop').focus(); }
    if (S.pick.length && S.pick.length !== S.n) { S.open = true; err('अझै ' + (S.n - S.pick.length) + ' वटा सिट छान्नुहोस् · Choose ' + (S.n - S.pick.length) + ' more'); return draw(); }
    if (low() && adv() < low()) { err('कम्तीमा ' + rs(low()) + ' तिर्नुहोस् · Pay at least ' + rs(low())); return $('adv').focus(); }
    err(''); busy = true; draw(); var a = adv(), o = { action: 'customer_sell', name: nm, phone: ph, country: S.cc, seats: S.n, direction: P.direction, date: P.date, boarding: S.stop, prefer: P.seats || [], forOther: true, agentCode: B.agent, ad: { src: B.src }, expect: { date: P.date, direction: P.direction, boardingCode: P.boardingCode, seats: P.seatCount, total: P.fare ? P.fare.total : 0, drop: P.drop || '' } }; if (P.drop) o.drop = P.drop; if (S.n === 1 && S.g) o.gender = S.g; var went = P.dropName || ''; if (S.pick.length) o.pick = { scheduleId: S.sid, seats: S.pick }; if (a) o.advance = String(a); if (S.more) o.more = S.more;
    post(o).then(function (r) {
      busy = false; if (r.ok && r.data) return done(r.data, went); var f = r.fields || {};
      if (f.code === 'plan_changed' && f.plan) { var old = P; P = f.plan; if (P.advance === undefined) P.advance = old.advance; S.drop = P.drop || ''; $('drop').value = S.drop;
        var same = P.date === old.date && P.boardingCode === old.boardingCode && (P.drop || '') === (old.drop || '') && P.fare.total === old.fare.total;
        if (S.pick.length && same) { if (S.sid !== P.scheduleId) unpick(); S.open = true; draw(); err('टिकट काटिएको छैन, सिट फेरि हेर्नुहोस् · Nothing was sold, look at the berths again'); return map(); }
        if (S.pick.length && S.sid !== P.scheduleId) unpick(); draw(); if (S.open) map(); return err('विवरण बदलियो, टिकट काटिएको छैन। अब भाडा ' + rs(P.fare.total) + ' — तल हेरेर फेरि थिच्नुहोस् · Details changed, nothing was sold. The fare is now ' + rs(P.fare.total) + ', check and tap again'); }
      /* the first tap did sell and its answer was lost: open that ticket. One more only by its own button */
      if (f.code === 'yours' && f.pnr) {
        draw(); var c = f.customer || {}, wait = f.status !== 'confirmed', u = link((wait ? c.pay && c.pay.url : c.ticketPage) || ''); $('send').disabled = true;
        err('तपाईंको टिकट पहिल्यै बनेको छ: ' + esc(f.pnr) + (u ? '<a class="b" href="' + esc(u) + '">' + (wait ? '💳 पैसा तिर्ने · Pay' : '🎫 टिकट खोल्ने · Open ticket') + '</a>' : '') + '<button type="button" class="b w" id="one">➕ अर्को टिकट पनि चाहियो · One more</button>');
        $('one').onclick = function () { S.more = f.pnr; err(''); draw(); sell(); }; return;
      }
      if (f.need_otp || r.http === 428) { draw(); return err('WhatsApp code चाहिन्छ — <a href="/">यहाँबाट काट्नुहोस् · Book here</a>'); }
      draw(); err(esc(r.error || r.message || 'टिकट बनेन · Not issued')); S.more = ''; if (r.http === 409) plan(true);
    }, function () { busy = false; draw(); err('नेट छैन — फेरि थिच्नुहोस् · No network, tap again'); });
  }
  $('seatB').onclick = function () { if (busy || !P) return; S.open = !S.open; if (S.open) { err(''); map(); } draw(); };
  $('map').addEventListener('click', function (e) {
    var b = e.target.closest('button'); if (!b || busy) return; var i = b.dataset.seat, k;
    if (b.id === 'auto') { S.pick = []; S.open = false; return draw(); }
    if (i) { k = S.pick.indexOf(i); if (k >= 0) S.pick.splice(k, 1); else { if (S.pick.length >= S.n) S.pick.shift(); S.pick.push(i); } err(''); draw(); }
  });
  document.addEventListener('click', function (e) {
    var b = e.target.closest('button[data-v]'); if (!b || busy) return; var p = b.parentNode.id, v = b.dataset.v;
    if (p === 'advS') { S.full = v === 'full'; S.adv = S.full ? null : +v; $('adv').value = S.full ? P.fare.total : v; return draw(); }
    if (p === 'deck') { S.deck = +v; return draw(); } if (p === 'gen') { S.g = S.g === v ? '' : v; draw(); return map(); }
    if (p === 'cc') { S.cc = v; return draw(); } if (p === 'dir') { S.dir = v; S.own = v === B.dir; S.far = ''; S.stop = S.own ? B.town : ''; S.drop = ''; } if (p === 'days') { S.date = v; if (S.far) { S.own = true; S.far = ''; S.stop = B.town; } } if (p === 'num') { S.n = +v; unpick(); } plan();
  });
  $('stop').onchange = function () { S.own = false; S.far = ''; S.stop = this.value; plan(); }; $('drop').onchange = function () { err(''); S.drop = this.value; plan(true); }; $('send').onclick = sell; $('f').onsubmit = function (e) { e.preventDefault(); sell(); };
  /* a number with its country in front picks the country at once, so the button already says how it is paid */
  $('phone').oninput = function () { var v = this.value.replace(/\D/g, ''), c = v.length === 13 && v.slice(0, 3) === '977' ? 'NP' : v.length === 12 && v.slice(0, 2) === '91' ? 'IN' : ''; if (c && c !== S.cc) { S.cc = c; draw(); } }; $('phone').onchange = $('phone').oninput;
  $('phone').onkeydown = function (e) { if (e.key === 'Enter') { e.preventDefault(); sell(); } }; $('name').onkeydown = function (e) { if (e.key === 'Enter') { e.preventDefault(); $('phone').focus(); } };
  $('adv').oninput = function () { var v = this.value.replace(/\D/g, ''); this.value = v; S.full = false; S.adv = +v || 0; draw(); }; $('adv').onblur = function () { draw(); };
  $('num').innerHTML = [1, 2, 3, 4, 5, 6].map(function (n) { return '<button type="button" data-v="' + n + '">' + n + '</button>'; }).join(''); days(); plan();
})();
</script></body></html>
