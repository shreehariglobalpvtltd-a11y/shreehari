<?php
/**
 * =====================================================================
 *  includes/paysheet.php — PaySheet: the live, animated pay experience
 *  (pg1, 30 Nov 2026; owner: "Zepto / Amazon Pay / BHIM / Blinkit jasto
 *  payment lai flop khane animation, fast, efficient").
 *
 *  One bottom sheet, three moments - the same on the website and in the
 *  Android app (the S Hari Travel app is the same page in a TWA):
 *
 *   wait  : a breathing coin with three pulse rings and an orbiting spark,
 *           the amount, a countdown, a 4-step timeline (request → you pay
 *           → bank confirms → ticket). The page asks api/paylive.php every
 *           2.5 s (5 s while the office checks a UTR) and AT ONCE when the
 *           customer comes back from the UPI app (visibilitychange).
 *   done  : the ring is drawn, the tick is drawn, a light confetti burst
 *           (canvas, ~1.3 s), a short vibration; then the ticket opens.
 *   fail  : a short shake, the reason, "try again".
 *
 *  UPI apps open DIRECTLY (Android intent with the app's package: GPay,
 *  PhonePe, Paytm, BHIM - any other UPI app through the plain upi:// link;
 *  iOS through each app's own scheme). A new app = one line in APPS.
 *
 *  Pure CSS + ~6 KB of vanilla JS, transform/opacity only (GPU), nothing
 *  to download, prefers-reduced-motion honoured. Nothing here confirms a
 *  payment: it only shows what the server says.
 *
 *  Use: echo PaySheet::css(), PaySheet::markup(); … echo PaySheet::js();
 *  then window.PaySheet.open / poll / success / fail in the page.
 * =====================================================================
 */
declare(strict_types=1);

if (!defined('SHG_APP')) {
    http_response_code(403);
    exit('Forbidden');
}

final class PaySheet
{
    private function __construct() {}

    public static function css(): string
    {
        return <<<'CSS'
<style id="ps-css">
.ps-ov{position:fixed;inset:0;z-index:80;display:flex;align-items:flex-end;justify-content:center;background:rgba(6,14,32,.5);-webkit-backdrop-filter:blur(6px);backdrop-filter:blur(6px);opacity:0;visibility:hidden;transition:opacity .22s ease,visibility 0s .22s}
.ps-ov.on{opacity:1;visibility:visible;transition:opacity .22s ease}
.ps-sheet{position:relative;width:min(560px,100%);max-height:94vh;overflow:auto;background:var(--panel,#fff);color:var(--text,#122445);border-radius:28px 28px 0 0;padding:14px 18px calc(18px + env(safe-area-inset-bottom));transform:translateY(60px);transition:transform .42s cubic-bezier(.2,.9,.22,1.12);box-shadow:0 -24px 70px rgba(0,0,0,.28)}
.ps-ov.on .ps-sheet{transform:none}
.ps-grab{width:44px;height:5px;border-radius:5px;background:var(--line,#e0e8f2);margin:0 auto 8px}
@media (min-width:720px){.ps-ov{align-items:center}.ps-sheet{border-radius:28px}}
.ps-x{position:absolute;top:10px;right:12px;width:40px;height:40px;border:0;border-radius:50%;background:var(--chip,#f3f7fc);color:var(--muted,#637491);font-size:20px;cursor:pointer}
.ps-orb{position:relative;width:136px;height:136px;margin:6px auto 10px}
.ps-orb .core{position:absolute;inset:28px;border-radius:50%;background:var(--grad,linear-gradient(120deg,#216af8,#0d47c6));display:grid;place-items:center;color:#fff;font-weight:900;font-size:30px;box-shadow:0 12px 34px rgba(24,91,237,.38);animation:ps-breathe 1.8s ease-in-out infinite}
.ps-orb i{position:absolute;inset:28px;border-radius:50%;border:2px solid rgba(33,106,248,.55);animation:ps-ring 2.1s cubic-bezier(.2,.6,.3,1) infinite}
.ps-orb i:nth-child(2){animation-delay:.7s}.ps-orb i:nth-child(3){animation-delay:1.4s}
.ps-orb b{position:absolute;inset:8px;border-radius:50%;animation:ps-spin 1.3s linear infinite}
.ps-orb b:after{content:"";position:absolute;top:-5px;left:50%;width:11px;height:11px;margin-left:-5.5px;border-radius:50%;background:#f0b54a;box-shadow:0 0 14px #f0b54a,0 0 4px #fff}
@keyframes ps-ring{0%{transform:scale(1);opacity:.9}100%{transform:scale(1.95);opacity:0}}
@keyframes ps-breathe{0%,100%{transform:scale(1)}50%{transform:scale(1.07)}}
@keyframes ps-spin{to{transform:rotate(360deg)}}
.ps-check{display:none;width:124px;height:124px;margin:4px auto 8px}
.ps-check circle{stroke:#0b9e71;stroke-width:5;fill:none;stroke-dasharray:340;stroke-dashoffset:340;transform:rotate(-90deg);transform-origin:50% 50%}
.ps-check path{stroke:#0b9e71;stroke-width:8;fill:none;stroke-linecap:round;stroke-linejoin:round;stroke-dasharray:90;stroke-dashoffset:90}
.ps-ok .ps-orb,.ps-bad .ps-orb{display:none}
.ps-ok .ps-check{display:block}
.ps-ok .ps-check circle{animation:ps-draw .5s ease-out forwards}
.ps-ok .ps-check path{animation:ps-draw .32s .42s ease-out forwards}
.ps-ok .ps-sheet{background:linear-gradient(180deg,rgba(11,158,113,.16),var(--panel,#fff) 46%)}
.ps-ok .ps-amt{color:#0b9e71}
@keyframes ps-draw{to{stroke-dashoffset:0}}
.ps-cross{display:none;width:96px;height:96px;margin:6px auto 8px;border-radius:50%;background:rgba(205,65,84,.12);color:#cd4154;font-size:52px;line-height:96px;text-align:center;font-weight:900}
.ps-bad .ps-cross{display:block}
.ps-bad .ps-sheet{animation:ps-shake .46s}
@keyframes ps-shake{20%{transform:translateX(-9px)}40%{transform:translateX(9px)}60%{transform:translateX(-5px)}80%{transform:translateX(5px)}}
.ps-title{text-align:center;font-size:20px;font-weight:800;margin:0;line-height:1.25}
.ps-amt{text-align:center;font-size:36px;font-weight:900;letter-spacing:-.01em;margin:2px 0 0;font-variant-numeric:tabular-nums}
.ps-sub{text-align:center;color:var(--muted,#637491);font-size:14px;margin:4px 0 0}
.ps-clock{text-align:center;color:var(--muted,#637491);font-size:13px;font-variant-numeric:tabular-nums;margin:2px 0 0;min-height:18px}
.ps-tag{display:table;margin:8px auto 0;background:#fff4e5;color:#7a4b00;border:1px solid #f0c27a;border-radius:999px;padding:2px 10px;font-size:11px;font-weight:800}
.ps-tag[hidden]{display:none}
.ps-steps{list-style:none;margin:14px auto 2px;padding:0;display:grid;gap:9px;max-width:360px}
.ps-steps li{display:flex;align-items:center;gap:10px;font-size:14px;color:var(--muted,#637491);transition:color .3s}
.ps-steps li:before{content:"";flex:0 0 22px;height:22px;border-radius:50%;border:2px solid var(--line,#e0e8f2);box-sizing:border-box;transition:background .3s,border-color .3s}
.ps-steps li.done{color:var(--text,#122445)}
.ps-steps li.done:before{border-color:#0b9e71;background:#0b9e71 url("data:image/svg+xml,%3Csvg xmlns='http://www.w3.org/2000/svg' viewBox='0 0 16 16'%3E%3Cpath d='M3.5 8.5l3 3 6-7' stroke='%23fff' stroke-width='2.4' fill='none' stroke-linecap='round' stroke-linejoin='round'/%3E%3C/svg%3E") center/14px no-repeat}
.ps-steps li.now{color:var(--text,#122445);font-weight:700}
.ps-steps li.now:before{border-color:#216af8;border-top-color:transparent;animation:ps-spin .8s linear infinite}
.ps-qr{display:none;margin:12px auto 0;width:min(232px,68vw);height:auto;border-radius:16px;background:#fff;padding:8px;border:1px solid var(--line,#e0e8f2)}
.ps-qr.on{display:block;animation:ps-pop .3s ease-out}
@keyframes ps-pop{from{transform:scale(.9);opacity:0}to{transform:none;opacity:1}}
.ps-act{display:grid;gap:8px;margin:14px 0 0}
.ps-act button,.ps-act a{display:flex;align-items:center;justify-content:center;min-height:50px;border:0;border-radius:14px;font:inherit;font-weight:800;text-decoration:none;cursor:pointer;background:var(--chip,#f3f7fc);color:var(--text,#122445);border:1px solid var(--line,#e0e8f2);transition:transform .12s}
.ps-act .pri{background:var(--grad,linear-gradient(120deg,#216af8,#0d47c6));color:#fff;border:0}
.ps-ok .ps-act .pri{background:linear-gradient(120deg,#12b886,#0b9e71)}
.ps-act button:active,.ps-act a:active{transform:scale(.97)}
.ps-act [hidden]{display:none}
.ps-apps{display:grid;grid-template-columns:repeat(4,1fr);gap:8px;margin:12px 0 0}
.ps-apps a{display:flex;flex-direction:column;align-items:center;justify-content:center;gap:5px;min-height:70px;border-radius:16px;background:var(--chip,#f3f7fc);border:1px solid var(--line,#e0e8f2);color:var(--text,#122445);text-decoration:none;font-size:12px;font-weight:800;transition:transform .12s,box-shadow .2s}
.ps-apps a:active{transform:scale(.93)}
.ps-apps a:hover{box-shadow:0 6px 18px rgba(21,52,105,.12)}
.ps-apps a span{width:32px;height:32px;border-radius:10px;display:grid;place-items:center;color:#fff;font-weight:900;font-size:13px;letter-spacing:-.02em}
.ps-hero{position:relative;overflow:hidden;border:0!important;background:linear-gradient(135deg,#0d47c6,#216af8 55%,#3a8bff)!important;color:#fff}
.ps-hero:after{content:"";position:absolute;inset:-40% -20% auto auto;width:220px;height:220px;border-radius:50%;background:radial-gradient(circle,rgba(255,255,255,.22),transparent 70%);animation:ps-float 6s ease-in-out infinite;pointer-events:none}
@keyframes ps-float{0%,100%{transform:translate(0,0)}50%{transform:translate(-30px,24px)}}
.ps-hero .ps-h{display:flex;gap:12px;align-items:center}
.ps-hero .ps-bolt{flex:0 0 44px;height:44px;border-radius:14px;background:rgba(255,255,255,.18);display:grid;place-items:center;font-size:24px}
.ps-hero b{display:block;font-size:17px}.ps-hero small{display:block;opacity:.85;font-size:12.5px}
.ps-hero .ps-apps a{background:rgba(255,255,255,.96);border:0;color:#122445}
.ps-hero .ps-act .pri{background:#fff;color:#0d47c6}
.ps-hero .ps-act button,.ps-hero .ps-act a{background:rgba(255,255,255,.14);color:#fff;border:1px solid rgba(255,255,255,.35)}
.ps-hero .ps-act .pri{background:#fff;color:#0d47c6;border:0}
.ps-hero .ps-err{color:#ffd7dc;font-weight:700;font-size:13px;min-height:16px;margin:8px 0 0}
canvas.ps-confetti{position:fixed;inset:0;width:100%;height:100%;pointer-events:none;z-index:90}
@media (prefers-reduced-motion:reduce){.ps-orb i,.ps-orb b,.ps-orb .core,.ps-steps li.now:before,.ps-hero:after{animation:none}.ps-ok .ps-check circle,.ps-ok .ps-check path{animation-duration:.01s;animation-delay:0s}.ps-sheet,.ps-ov{transition:none}}
</style>
CSS;
    }

    /** The one sheet (hidden until opened). */
    public static function markup(): string
    {
        return <<<'HTML'
<div class="ps-ov" id="psOv" role="dialog" aria-modal="true" aria-labelledby="psTitle" aria-live="polite">
 <div class="ps-sheet">
  <div class="ps-grab" aria-hidden="true"></div>
  <button type="button" class="ps-x" id="psClose" aria-label="Close">×</button>
  <div class="ps-orb" aria-hidden="true"><i></i><i></i><i></i><b></b><div class="core">₹</div></div>
  <svg class="ps-check" viewBox="0 0 120 120" aria-hidden="true"><circle cx="60" cy="60" r="52"/><path d="M36 62l16 16 32-36"/></svg>
  <div class="ps-cross" aria-hidden="true">!</div>
  <p class="ps-title" id="psTitle"></p>
  <p class="ps-amt" id="psAmt"></p>
  <p class="ps-sub" id="psSub"></p>
  <p class="ps-clock" id="psClock"></p>
  <span class="ps-tag" id="psTag" hidden></span>
  <img class="ps-qr" id="psQr" alt="UPI QR">
  <ol class="ps-steps" id="psSteps"></ol>
  <div class="ps-act">
   <button type="button" class="pri" id="psPri" hidden></button>
   <button type="button" id="psSec" hidden></button>
  </div>
 </div>
</div>
HTML;
    }

    public static function js(): string
    {
        return <<<'JS'
<script id="ps-js">
(function () {
  'use strict';
  var T = {
    ne: { wait: 'बैंकको पुष्टि पर्खँदै', waitSub: 'UPI एपमा तिर्नुहोस् — यहाँ आफैँ पक्का हुन्छ', verify: 'भुक्तानी जाँच हुँदैछ', verifySub: 'बैंक / अफिसले पक्का गर्दैछ — पेज छोड्न सक्नुहुन्छ',
      ok: 'भुक्तानी सफल', okSub: 'टिकट खुल्दैछ…', bankOk: 'बैंकबाट पैसा प्राप्त भयो', bankOkSub: 'टिकट पक्का हुँदैछ…', fail: 'भुक्तानी भएन', failSub: 'पैसा काटिएको भए चिन्ता नगर्नुहोस् — बैंकले फिर्ता गर्छ वा अफिसमा सम्पर्क गर्नुहोस्।',
      s1: 'अनुरोध पठाइयो', s2: 'तपाईंले तिर्नुहुन्छ', s3: 'बैंकले पक्का गर्छ', s4: 'टिकट तयार', v2: 'भुक्तानी विवरण पठाइयो', v3: 'जाँच हुँदैछ',
      again: 'फेरि UPI एप खोल्नुहोस्', showQr: 'QR देखाउनुहोस्', hideQr: 'QR लुकाउनुहोस्', other: 'अर्को तरिका', ticket: 'टिकट खोल्नुहोस्', retry: 'फेरि प्रयास', close: 'बन्द', left: 'बाँकी समय', uat: 'UAT TEST — असली पैसा होइन', over: 'समय सकियो' },
    hi: { wait: 'बैंक की पुष्टि का इंतज़ार', waitSub: 'UPI ऐप में भुगतान करें — यहाँ अपने आप पक्का होगा', verify: 'भुगतान की जाँच हो रही है', verifySub: 'बैंक / ऑफिस पक्का कर रहा है — आप पेज छोड़ सकते हैं',
      ok: 'भुगतान सफल', okSub: 'टिकट खुल रहा है…', bankOk: 'बैंक से पैसा मिल गया', bankOkSub: 'टिकट पक्का हो रहा है…', fail: 'भुगतान नहीं हुआ', failSub: 'पैसा कटा हो तो चिंता न करें — बैंक लौटाएगा या ऑफिस से संपर्क करें।',
      s1: 'अनुरोध भेजा', s2: 'आप भुगतान करें', s3: 'बैंक पक्का करे', s4: 'टिकट तैयार', v2: 'भुगतान विवरण भेजा', v3: 'जाँच जारी',
      again: 'UPI ऐप फिर खोलें', showQr: 'QR दिखाएँ', hideQr: 'QR छिपाएँ', other: 'दूसरा तरीका', ticket: 'टिकट खोलें', retry: 'फिर कोशिश', close: 'बंद', left: 'बचा समय', uat: 'UAT TEST — असली पैसा नहीं', over: 'समय खत्म' },
    en: { wait: 'Waiting for the bank', waitSub: 'Pay in your UPI app — it confirms here by itself', verify: 'Checking your payment', verifySub: 'The bank / office is confirming it — you may leave this page',
      ok: 'Payment successful', okSub: 'Opening your ticket…', bankOk: 'Money received from the bank', bankOkSub: 'Confirming your ticket…', fail: 'Payment did not go through', failSub: 'If money was taken, it comes back from the bank, or call our office.',
      s1: 'Request sent', s2: 'You pay', s3: 'Bank confirms', s4: 'Ticket ready', v2: 'Payment details sent', v3: 'Being checked',
      again: 'Open the UPI app again', showQr: 'Show QR', hideQr: 'Hide QR', other: 'Another way', ticket: 'Open ticket', retry: 'Try again', close: 'Close', left: 'Time left', uat: 'UAT TEST — not real money', over: 'Time over' }
  };
  /* UPI apps that open directly. key: [label, colour, mark, android package, iOS scheme] */
  var APPS = {
    gpay:    ['GPay',    '#1a73e8', 'G',  'com.google.android.apps.nbu.paisa.user', 'gpay://upi/pay?'],
    phonepe: ['PhonePe', '#5f259f', 'Pe', 'com.phonepe.app',                        'phonepe://pay?'],
    paytm:   ['Paytm',   '#00b9f1', 'Pt', 'net.one97.paytm',                        'paytmmp://pay?'],
    bhim:    ['BHIM',    '#f47920', 'B',  'in.org.npci.upiapp',                     'upi://pay?']
  };
  var lang = 'ne';
  try { lang = localStorage.getItem('shg:lang') || 'ne'; } catch (e) {}
  if (!T[lang]) lang = 'en';
  function t(k) { return (T[lang] && T[lang][k]) || T.en[k] || k; }
  function $(id) { return document.getElementById(id); }
  var ov = $('psOv'), timer = null, clockEnd = 0, pollTimer = null, polling = false, cfg = null, done = false;
  var reduce = window.matchMedia && matchMedia('(prefers-reduced-motion: reduce)').matches;
  var android = /Android/i.test(navigator.userAgent), ios = /iPhone|iPad|iPod/i.test(navigator.userAgent);
  var touch = android || ios;

  function money(n) { try { return '₹' + Number(n).toLocaleString('en-IN', { maximumFractionDigits: 2 }); } catch (e) { return '₹' + n; } }
  function steps(list, now) {
    var ol = $('psSteps'); ol.innerHTML = '';
    list.forEach(function (k, i) { var li = document.createElement('li'); li.textContent = t(k); li.className = i < now ? 'done' : (i === now ? 'now' : ''); ol.appendChild(li); });
  }
  function btn(el, label, fn) { if (!label) { el.hidden = true; el.onclick = null; return; } el.hidden = false; el.textContent = label; el.onclick = fn; }
  function clock(sec) {
    clearInterval(timer); clockEnd = sec > 0 ? Date.now() + sec * 1000 : 0;
    var c = $('psClock'); c.textContent = '';
    if (!clockEnd) return;
    var tick = function () { var s = Math.max(0, Math.round((clockEnd - Date.now()) / 1000)); c.textContent = s > 0 ? t('left') + ' ' + Math.floor(s / 60) + ':' + ('0' + s % 60).slice(-2) : t('over'); if (s <= 0) clearInterval(timer); };
    tick(); timer = setInterval(tick, 1000);
  }
  function show(cls) { ov.className = 'ps-ov on' + (cls ? ' ' + cls : ''); document.documentElement.style.overflow = 'hidden'; }
  function close() { ov.className = 'ps-ov'; document.documentElement.style.overflow = ''; }
  function tag(on) { var g = $('psTag'); g.hidden = !on; g.textContent = t('uat'); }
  function count(el, to) {
    if (reduce || !(to > 0)) { el.textContent = money(to); return; }
    var s = performance.now(), d = 650;
    (function f(n) { var p = Math.min(1, (n - s) / d), e = 1 - Math.pow(1 - p, 3); el.textContent = money(Math.round(to * e)); if (p < 1) requestAnimationFrame(f); })(s);
  }

  /** Build the open-this-app link from a upi://pay?… string. */
  function appLink(upi, app) {
    var q = upi.slice(upi.indexOf('?') + 1), a = APPS[app];
    if (!a) return upi;
    if (android) return 'intent://pay?' + q + '#Intent;scheme=upi;package=' + a[3] + ';S.browser_fallback_url=' + encodeURIComponent(location.href.split('#')[0] + '#upi') + ';end';
    if (ios) return a[4] + q;
    return upi;
  }

  function confetti() {
    if (reduce) return;
    var c = document.createElement('canvas'); c.className = 'ps-confetti'; document.body.appendChild(c);
    var x = c.getContext('2d'), w = c.width = innerWidth * (window.devicePixelRatio || 1), h = c.height = innerHeight * (window.devicePixelRatio || 1);
    var col = ['#0b9e71', '#216af8', '#f0b54a', '#ff6b6b', '#8b5cf6', '#12b886'], P = [];
    for (var i = 0; i < 110; i++) P.push({ x: w / 2, y: h * 0.42, vx: (Math.random() - .5) * w * .028, vy: -(Math.random() * h * .03 + h * .008), g: h * .0009, s: (Math.random() * 7 + 4) * (window.devicePixelRatio || 1), r: Math.random() * 6, vr: (Math.random() - .5) * .4, c: col[i % col.length] });
    var t0 = performance.now();
    (function f(n) {
      var k = (n - t0) / 1400; x.clearRect(0, 0, w, h);
      P.forEach(function (p) { p.vy += p.g; p.x += p.vx; p.y += p.vy; p.r += p.vr; x.save(); x.globalAlpha = Math.max(0, 1 - k); x.translate(p.x, p.y); x.rotate(p.r); x.fillStyle = p.c; x.fillRect(-p.s / 2, -p.s / 4, p.s, p.s / 2); x.restore(); });
      if (k < 1) requestAnimationFrame(f); else c.remove();
    })(t0);
  }

  var api = {
    t: t, apps: APPS, appLink: appLink, touch: touch, close: close,
    /** mode: 'wait' (UPI app / QR) | 'verify' (office / bank checking a sent UTR) */
    open: function (mode, o) {
      o = o || {}; done = false; show('');
      $('psTitle').textContent = t(mode === 'verify' ? 'verify' : 'wait');
      $('psSub').textContent = o.sub || t(mode === 'verify' ? 'verifySub' : 'waitSub');
      count($('psAmt'), o.amount || 0);
      tag(!!o.uat); clock(o.seconds || 0);
      var q = $('psQr'); q.className = 'ps-qr'; if (o.qr) { q.src = o.qr; if (o.showQr) q.className = 'ps-qr on'; }
      steps(mode === 'verify' ? ['s1', 'v2', 'v3', 's4'] : ['s1', 's2', 's3', 's4'], mode === 'verify' ? 2 : 1);
      btn($('psPri'), o.again ? t('again') : '', o.again);
      btn($('psSec'), o.qr ? t(o.showQr ? 'hideQr' : 'showQr') : (o.other ? t('other') : ''), function () {
        if (o.qr) { var on = q.className.indexOf(' on') < 0; q.className = on ? 'ps-qr on' : 'ps-qr'; this.textContent = t(on ? 'hideQr' : 'showQr'); }
        else if (o.other) { o.other(); }
      });
      $('psClose').onclick = function () { close(); if (o.onClose) o.onClose(); };
    },
    /** The money is in: draw the tick, confetti, buzz - then go(). bankOnly = received, ticket not yet confirmed. */
    success: function (o) {
      if (done) return; done = true; o = o || {}; show('ps-ok'); clearInterval(timer); $('psClock').textContent = '';
      $('psQr').className = 'ps-qr';
      $('psTitle').textContent = t(o.bankOnly ? 'bankOk' : 'ok');
      $('psSub').textContent = o.sub || t(o.bankOnly ? 'bankOkSub' : 'okSub');
      if (o.amount) { if ($('psAmt').textContent === '') count($('psAmt'), o.amount); else $('psAmt').textContent = money(o.amount); }
      tag(!!o.uat);
      steps(['s1', 's2', 's3', 's4'], o.bankOnly ? 3 : 4);
      btn($('psPri'), o.href ? t('ticket') : '', function () { if (o.href) location.href = o.href; });
      btn($('psSec'), o.uat ? t('close') : '', close);
      try { navigator.vibrate && navigator.vibrate([18, 40, 26]); } catch (e) {}
      setTimeout(confetti, reduce ? 0 : 380);
      if (o.href && !o.stay) setTimeout(function () { location.href = o.href; }, 2300);
    },
    fail: function (o) {
      o = o || {}; done = true; show('ps-bad'); clearInterval(timer); $('psClock').textContent = '';
      $('psQr').className = 'ps-qr';
      $('psTitle').textContent = o.title || t('fail');
      $('psSub').textContent = o.sub || t('failSub');
      $('psAmt').textContent = ''; $('psSteps').innerHTML = ''; tag(!!o.uat);
      btn($('psPri'), o.retry ? t('retry') : '', o.retry);
      btn($('psSec'), t('close'), function () { close(); });
      try { navigator.vibrate && navigator.vibrate(60); } catch (e) {}
    },
    /** Ask api/paylive.php until the money is in. o: {pnr, k, csrf, fast, onPaid(d), onOver(d), onTick(d)} */
    poll: function (o) {
      cfg = o; if (polling) return; polling = true;
      var started = Date.now(), inflight = false;
      var go = function () {
        clearTimeout(pollTimer);
        if (inflight || !polling) return;          /* one question at a time, however many focus events */
        inflight = true;
        fetch('/api/paylive.php', { method: 'POST', credentials: 'same-origin', headers: { 'Content-Type': 'application/json', 'X-CSRF-Token': cfg.csrf },
          body: JSON.stringify({ action: 'status', pnr: cfg.pnr, k: cfg.k || '' }) })
          .then(function (r) { inflight = false; return r.json(); })
          .then(function (j) {
            var d = j && j.ok ? j.data : null;
            if (d && cfg.onTick) cfg.onTick(d);
            if (d && (cfg.confirmedOnly ? d.status === 'confirmed' : (d.paid || d.status === 'confirmed'))) { polling = false; if (cfg.onPaid) cfg.onPaid(d); return; }
            if (d && (d.status === 'expired' || d.status === 'cancelled' || d.status === 'rejected')) { polling = false; if (cfg.onOver) cfg.onOver(d); return; }
            var age = Date.now() - started, base = cfg.fast ? 2500 : 5000;
            pollTimer = setTimeout(go, age > 180000 ? base * 3 : (age > 60000 ? base * 2 : base));
          })
          .catch(function () { inflight = false; pollTimer = setTimeout(go, 8000); });
      };
      api.now = go;
      document.addEventListener('visibilitychange', function () { if (!document.hidden && polling) go(); });
      window.addEventListener('focus', function () { if (polling) go(); });
      pollTimer = setTimeout(go, cfg.fast ? 1500 : 3000);
    },
    stop: function () { polling = false; clearTimeout(pollTimer); }
  };
  window.PaySheet = api;
})();
</script>
JS;
    }
}
