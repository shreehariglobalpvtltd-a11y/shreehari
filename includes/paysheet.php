<?php
/**
 * =====================================================================
 *  includes/paysheet.php — PaySheet: the live, animated pay experience
 *  (pg1, 30 Nov 2026; owner: "Zepto / Amazon Pay / BHIM / Blinkit jasto
 *  payment lai flop khane animation, fast, efficient").
 *
 *  One bottom sheet, four moments - the same on the website and in the
 *  Android app (the S Hari Travel app is the same page in a TWA):
 *
 *   wait  : a breathing coin with three pulse rings and an orbiting spark,
 *           the amount, a countdown, a 4-step timeline (request → you pay
 *           → bank confirms → ticket). The page asks api/paylive.php every
 *           2.5 s (5 s while the office checks a UTR) and AT ONCE when the
 *           customer comes back from the UPI app (visibilitychange).
 *   done  : the ring is drawn, the tick is drawn, a light confetti burst
 *           (canvas, ~1.3 s), a short vibration and chime; then the ticket.
 *   held  : (pg2) the bank has the money but the booking could not take it
 *           - "do not pay again, the office contacts you", no retry.
 *   fail  : a short shake, the reason, "try again".
 *
 *  pg2 (30 Nov 2026, owner: "Zepto / Amazon haru vanda ramro"):
 *   - comes back from the UPI app → "Checking…" at once; still pending 90 s
 *     later → the other UPI apps + Show QR ("Try another app");
 *   - an app that did not open (noApp) → the QR and the other apps at once;
 *   - no internet → a small chip, checks again by itself when it is back;
 *     a stale page (419) reloads itself, 429 backs off, one request at a
 *     time, the page's listeners are added once;
 *   - the countdown is the time this QR / hold really has; at 0 the QR is
 *     taken away ("get a new QR") while the page still listens;
 *   - a real modal: focus moves in and back, the page behind is inert,
 *     Escape / Android back close it, 44 px close button in the language;
 *     screen readers hear the state, not every tick of the clock;
 *   - the language and the currency (₹ / रू) are read at every call;
 *   - success: a 2-tone chime (≤ 300 ms, only after a tap on the page,
 *     never with reduced motion or a hidden page), the ticket in ≤ 2.5 s.
 *   - (pg2 review) money wins: a success / held always replaces a fail
 *     sheet, a fail never replaces them; a QR that could not be fetched
 *     while the sheet waits is only a note (warn) - the sheet keeps asking;
 *     a timed-out QR is never shown again (not by "Show QR", not by "did
 *     not open", not after coming back from the app).
 *
 *  UPI apps open DIRECTLY (Android intent with the app's package: GPay,
 *  PhonePe, Paytm, BHIM - any other UPI app through the plain upi:// link;
 *  iOS through each app's own scheme). A new app = one line in APPS.
 *
 *  Pure CSS + vanilla JS, transform/opacity only (GPU), nothing to
 *  download, prefers-reduced-motion honoured. Nothing here confirms a
 *  payment: it only shows what the server says.
 *
 *  Use: echo PaySheet::css(), PaySheet::markup(); … echo PaySheet::js();
 *  then window.PaySheet.open / poll / success / held / fail in the page.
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
html.ps-open{overflow:hidden}
html.ps-open .ps-hero:after{animation-play-state:paused}
.ps-sheet{position:relative;width:min(560px,100%);max-height:94vh;overflow:auto;background:var(--panel,#fff);color:var(--text,#122445);border-radius:28px 28px 0 0;padding:14px 18px calc(18px + env(safe-area-inset-bottom));transform:translateY(60px);transition:transform .42s cubic-bezier(.2,.9,.22,1.12);box-shadow:0 -24px 70px rgba(0,0,0,.28)}
.ps-ov.on .ps-sheet{transform:none}
.ps-grab{width:44px;height:5px;border-radius:5px;background:var(--line,#e0e8f2);margin:0 auto 8px}
@media (min-width:720px){.ps-ov{align-items:center}.ps-sheet{border-radius:28px}}
.ps-x{position:absolute;top:8px;right:10px;width:44px;height:44px;border:0;border-radius:50%;background:var(--chip,#f3f7fc);color:var(--muted,#637491);font-size:22px;cursor:pointer}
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
.ps-ok .ps-orb,.ps-bad .ps-orb,.ps-held .ps-orb{display:none}
.ps-ok .ps-check{display:block}
.ps-ok .ps-check circle{animation:ps-draw .5s ease-out forwards}
.ps-ok .ps-check path{animation:ps-draw .32s .42s ease-out forwards}
.ps-ok .ps-sheet{background:linear-gradient(180deg,rgba(11,158,113,.16),rgba(11,158,113,0) 46%),var(--panel,#fff)}
.ps-ok .ps-amt{color:#0b9e71}
@keyframes ps-draw{to{stroke-dashoffset:0}}
.ps-cross{display:none;width:96px;height:96px;margin:6px auto 8px;border-radius:50%;background:rgba(205,65,84,.12);color:#cd4154;font-size:52px;line-height:96px;text-align:center;font-weight:900}
.ps-bad .ps-cross,.ps-held .ps-cross{display:block}
.ps-held .ps-cross{background:rgba(240,181,74,.2);color:#8a5200;font-size:40px}
.ps-held .ps-sheet{background:linear-gradient(180deg,rgba(240,181,74,.18),rgba(240,181,74,0) 46%),var(--panel,#fff)}
.ps-bad .ps-sheet{animation:ps-shake .46s}
@keyframes ps-shake{20%{transform:translateX(-9px)}40%{transform:translateX(9px)}60%{transform:translateX(-5px)}80%{transform:translateX(5px)}}
.ps-title{text-align:center;font-size:20px;font-weight:800;margin:0;line-height:1.25;outline:0}
.ps-amt{text-align:center;font-size:36px;font-weight:900;letter-spacing:-.01em;margin:2px 0 0;font-variant-numeric:tabular-nums}
.ps-sub{text-align:center;color:var(--muted,#637491);font-size:14px;margin:4px 0 0}
.ps-clock{text-align:center;color:var(--muted,#637491);font-size:13px;font-variant-numeric:tabular-nums;margin:2px 0 0;min-height:18px}
.ps-tag{display:table;margin:8px auto 0;background:#fff4e5;color:#7a4b00;border:1px solid #f0c27a;border-radius:999px;padding:2px 10px;font-size:11px;font-weight:800}
.ps-net{display:table;margin:8px auto 0;background:#fdecee;color:#8a1c2b;border:1px solid #f3b8c0;border-radius:999px;padding:3px 12px;font-size:12px;font-weight:800}
.ps-tag[hidden],.ps-net[hidden],.ps-more[hidden],.ps-trust[hidden],.ps-apps[hidden]{display:none}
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
.ps-more{display:flex;flex-wrap:wrap;gap:8px;justify-content:center;margin:12px 0 0}
.ps-more b{flex:1 0 100%;text-align:center;font-size:12px;color:var(--muted,#637491);text-transform:uppercase;letter-spacing:.05em}
.ps-more button{min-height:44px;padding:0 14px;border-radius:999px;border:1px solid var(--line,#e0e8f2);background:var(--chip,#f3f7fc);color:var(--text,#122445);font:inherit;font-weight:800;font-size:13px;cursor:pointer}
.ps-act{display:grid;gap:8px;margin:14px 0 0}
.ps-act button,.ps-act a{display:flex;align-items:center;justify-content:center;gap:6px;min-height:50px;border:0;border-radius:14px;font:inherit;font-weight:800;text-decoration:none;cursor:pointer;background:var(--chip,#f3f7fc);color:var(--text,#122445);border:1px solid var(--line,#e0e8f2);transition:transform .12s}
.ps-act .pri{background:var(--grad,linear-gradient(120deg,#216af8,#0d47c6));color:#fff;border:0}
.ps-ok .ps-act .pri{background:linear-gradient(120deg,#12b886,#0b9e71)}
.ps-act button:active,.ps-act a:active{transform:scale(.97)}
.ps-act [hidden]{display:none}
.ps-trust{margin:12px 0 0;text-align:center;font-size:11.5px;font-weight:700;color:var(--muted,#637491);line-height:1.4}
.ps-sr{position:absolute;width:1px;height:1px;overflow:hidden;clip:rect(0 0 0 0);white-space:nowrap;margin:0}
.ps-apps{display:grid;grid-template-columns:repeat(4,1fr);gap:8px;margin:12px 0 0}
.ps-apps a{position:relative;display:flex;flex-direction:column;align-items:center;justify-content:center;gap:5px;min-height:70px;border-radius:16px;background:var(--chip,#f3f7fc);border:1px solid var(--line,#e0e8f2);color:var(--text,#122445);text-decoration:none;font-size:12px;font-weight:800;transition:transform .12s,box-shadow .2s}
.ps-apps a:active{transform:scale(.93)}
.ps-apps a:hover{box-shadow:0 6px 18px rgba(21,52,105,.12)}
.ps-apps a span{width:32px;height:32px;border-radius:10px;display:grid;place-items:center;color:#fff;font-weight:900;font-size:13px;letter-spacing:-.02em}
.ps-apps a.last{box-shadow:0 0 0 3px #f0b54a}
.ps-apps.busy a{pointer-events:none;opacity:.6;cursor:progress}
.ps-apps a .ps-last{position:absolute;top:-9px;left:50%;transform:translateX(-50%);white-space:nowrap;background:#f0b54a;color:#3d2600;border-radius:99px;padding:1px 7px;font-size:9.5px;font-weight:900;width:auto;height:auto;letter-spacing:0}
.ps-hero{position:relative;overflow:hidden;border:0!important;background:linear-gradient(135deg,#0d47c6,#216af8 55%,#3a8bff)!important;color:#fff}
.ps-hero:after{content:"";position:absolute;inset:-40% -20% auto auto;width:220px;height:220px;border-radius:50%;background:radial-gradient(circle,rgba(255,255,255,.22),transparent 70%);animation:ps-float 6s ease-in-out infinite;pointer-events:none}
@keyframes ps-float{0%,100%{transform:translate(0,0)}50%{transform:translate(-30px,24px)}}
.ps-hero .ps-h{display:flex;gap:12px;align-items:center}
.ps-hero .ps-bolt{flex:0 0 44px;height:44px;border-radius:14px;background:rgba(255,255,255,.18);display:grid;place-items:center;font-size:24px}
.ps-hero b{display:block;font-size:17px}.ps-hero small{display:block;font-size:12.5px;color:#fff}
.ps-hero .ps-apps a{background:rgba(255,255,255,.96);border:0;color:#122445}
.ps-hero .ps-act button,.ps-hero .ps-act a{background:rgba(4,22,70,.38);color:#fff;border:1px solid rgba(255,255,255,.45)}
.ps-hero .ps-act .pri{background:#fff;color:#0d47c6;border:0}
.ps-hero .ps-act button[aria-busy="true"]{opacity:.7;cursor:progress}
.ps-hero .ps-err{position:relative;z-index:1;color:#fff;background:rgba(0,0,0,.34);border-radius:10px;padding:7px 10px;font-weight:700;font-size:13px;margin:8px 0 0}
.ps-hero .ps-err:empty{display:none}
.ps-hero .ps-trust{position:relative;z-index:1;color:#fff;margin:10px 0 0}
canvas.ps-confetti{position:fixed;inset:0;width:100%;height:100%;pointer-events:none;z-index:90}
@media (prefers-reduced-motion:reduce){.ps-orb i,.ps-orb b,.ps-orb .core,.ps-steps li.now:before,.ps-hero:after,.ps-bad .ps-sheet,.ps-qr.on{animation:none}.ps-ok .ps-check circle,.ps-ok .ps-check path{animation-duration:.01s;animation-delay:0s}.ps-sheet,.ps-ov,.ps-apps a,.ps-act button,.ps-act a{transition:none}}
</style>
CSS;
    }

    /** The one sheet (hidden until opened). */
    public static function markup(): string
    {
        return <<<'HTML'
<div class="ps-ov" id="psOv" role="dialog" aria-modal="true" aria-labelledby="psTitle" aria-describedby="psSub">
 <div class="ps-sheet">
  <div class="ps-grab" aria-hidden="true"></div>
  <button type="button" class="ps-x" id="psClose" aria-label="Close">×</button>
  <div class="ps-orb" aria-hidden="true"><i></i><i></i><i></i><b></b><div class="core" id="psCoin">₹</div></div>
  <svg class="ps-check" viewBox="0 0 120 120" aria-hidden="true"><circle cx="60" cy="60" r="52"/><path d="M36 62l16 16 32-36"/></svg>
  <div class="ps-cross" id="psCross" aria-hidden="true">!</div>
  <p class="ps-title" id="psTitle" tabindex="-1"></p>
  <p class="ps-amt" id="psAmt" aria-hidden="true"></p>
  <p class="ps-sub" id="psSub"></p>
  <p class="ps-clock" id="psClock" aria-hidden="true"></p>
  <span class="ps-net" id="psNet" hidden></span>
  <span class="ps-tag" id="psTag" hidden></span>
  <img class="ps-qr" id="psQr" alt="UPI QR">
  <div class="ps-more" id="psMore" hidden></div>
  <ol class="ps-steps" id="psSteps"></ol>
  <div class="ps-act">
   <button type="button" class="pri" id="psPri" hidden></button>
   <button type="button" id="psSec" hidden></button>
  </div>
  <p class="ps-trust" id="psTrust" hidden></p>
  <p class="ps-sr" id="psLive" role="status" aria-live="polite"></p>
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
      ok: 'भुक्तानी सफल', okSub: 'टिकट खुल्दैछ…', bankOk: 'बैंकबाट पैसा प्राप्त भयो', bankOkSub: 'टिकट पक्का हुँदैछ…', fail: 'भुक्तानी भएन', failSub: 'पैसा काटिएको देखिए नआत्तिनुहोस् — बैंकले पुष्टि गरे हामी आफैँ भेट्छौं, नत्र अफिसमा फोन गर्नुहोस्।',
      held: 'बैंकमा पैसा पुग्यो — फेरि नतिर्नुहोस्', heldSub: 'बुकिङमा केही फेरिएकाले अफिसले तपाईंलाई सम्पर्क गर्छ (टिकट वा फिर्ता)।', call: 'अफिसमा फोन',
      s1: 'अनुरोध पठाइयो', s2: 'तपाईंले तिर्नुहुन्छ', s3: 'बैंकले पक्का गर्छ', s4: 'टिकट तयार', v2: 'भुक्तानी विवरण पठाइयो', v3: 'जाँच हुँदैछ',
      again: 'फेरि UPI एप खोल्नुहोस्', showQr: 'QR देखाउनुहोस्', hideQr: 'QR लुकाउनुहोस्', other: 'अर्को तरिका', ticket: 'टिकट खोल्नुहोस्', retry: 'फेरि प्रयास', close: 'बन्द', left: 'बाँकी समय', uat: 'UAT TEST — असली पैसा होइन', over: 'समय सकियो',
      checking: 'जाँच्दैछौं…', another: 'अर्को एप', noApp: '{app} खुलेन — अर्को एप छान्नुहोस् वा QR स्क्यान गर्नुहोस्', net: 'नेट छैन — जडान फर्किएपछि आफैँ जाँच्छ', slow: 'जडान कमजोर — जाँच जारी छ',
      lost: 'यो पेज पुरानो भयो — फेरि खोल्नुहोस्', refresh: 'फेरि खोल्नुहोस्', qrOver: 'यो QR को समय सकियो — नयाँ QR लिनुहोस्। पैसा काटिएको भए हामी आफैँ भेट्छौं।', newQr: 'नयाँ QR',
      trust: '🔒 ICICI Bank · सुरक्षित भुक्तानी · पैसा सिधै कम्पनीको खातामा', min: 'मिनेट' },
    hi: { wait: 'बैंक की पुष्टि का इंतज़ार', waitSub: 'UPI ऐप में भुगतान करें — यहाँ अपने आप पक्का होगा', verify: 'भुगतान की जाँच हो रही है', verifySub: 'बैंक / ऑफिस पक्का कर रहा है — आप पेज छोड़ सकते हैं',
      ok: 'भुगतान सफल', okSub: 'टिकट खुल रहा है…', bankOk: 'बैंक से पैसा मिल गया', bankOkSub: 'टिकट पक्का हो रहा है…', fail: 'भुगतान नहीं हुआ', failSub: 'पैसा कटा दिखे तो घबराएँ नहीं — बैंक पुष्टि करे तो हम खुद ढूँढ लेंगे, नहीं तो ऑफिस को फ़ोन करें।',
      held: 'बैंक में पैसा पहुँच गया — दोबारा भुगतान न करें', heldSub: 'बुकिंग में कुछ बदला है, ऑफिस आपसे संपर्क करेगा (टिकट या वापसी)।', call: 'ऑफिस को फ़ोन',
      s1: 'अनुरोध भेजा', s2: 'आप भुगतान करें', s3: 'बैंक पक्का करे', s4: 'टिकट तैयार', v2: 'भुगतान विवरण भेजा', v3: 'जाँच जारी',
      again: 'UPI ऐप फिर खोलें', showQr: 'QR दिखाएँ', hideQr: 'QR छिपाएँ', other: 'दूसरा तरीका', ticket: 'टिकट खोलें', retry: 'फिर कोशिश', close: 'बंद', left: 'बचा समय', uat: 'UAT TEST — असली पैसा नहीं', over: 'समय खत्म',
      checking: 'जाँच कर रहे हैं…', another: 'दूसरा ऐप', noApp: '{app} नहीं खुला — दूसरा ऐप चुनें या QR स्कैन करें', net: 'नेट नहीं — कनेक्शन लौटते ही अपने आप जाँचेगा', slow: 'कनेक्शन कमज़ोर — जाँच जारी है',
      lost: 'यह पेज पुराना हो गया — फिर खोलें', refresh: 'फिर खोलें', qrOver: 'इस QR का समय खत्म — नया QR लें। पैसा कटा हो तो हम खुद ढूँढ लेंगे।', newQr: 'नया QR',
      trust: '🔒 ICICI Bank · सुरक्षित भुगतान · पैसा सीधे कंपनी के खाते में', min: 'मिनट' },
    en: { wait: 'Waiting for the bank', waitSub: 'Pay in your UPI app — it confirms here by itself', verify: 'Checking your payment', verifySub: 'The bank / office is confirming it — you may leave this page',
      ok: 'Payment successful', okSub: 'Opening your ticket…', bankOk: 'Money received from the bank', bankOkSub: 'Confirming your ticket…', fail: 'Payment did not go through', failSub: 'If money seems taken, do not worry — once the bank confirms it we find it ourselves; otherwise call our office.',
      held: 'The bank has your money — do not pay again', heldSub: 'Something on the booking changed — our office contacts you (ticket or refund).', call: 'Call the office',
      s1: 'Request sent', s2: 'You pay', s3: 'Bank confirms', s4: 'Ticket ready', v2: 'Payment details sent', v3: 'Being checked',
      again: 'Open the UPI app again', showQr: 'Show QR', hideQr: 'Hide QR', other: 'Another way', ticket: 'Open ticket', retry: 'Try again', close: 'Close', left: 'Time left', uat: 'UAT TEST — not real money', over: 'Time over',
      checking: 'Checking…', another: 'Try another app', noApp: '{app} did not open — choose another app or scan the QR', net: 'No internet — checks again by itself when it is back', slow: 'Weak connection — still checking',
      lost: 'This page is out of date — open it again', refresh: 'Refresh', qrOver: 'This QR timed out — get a new one. If money was taken, we still find it.', newQr: 'New QR',
      trust: '🔒 ICICI Bank · Secure payment · money goes straight to the company account', min: 'min' }
  };
  /* UPI apps that open directly. key: [label, colour, mark, android package, iOS scheme] */
  var APPS = {
    gpay:    ['GPay',    '#1a73e8', 'G',  'com.google.android.apps.nbu.paisa.user', 'gpay://upi/pay?'],
    phonepe: ['PhonePe', '#5f259f', 'Pe', 'com.phonepe.app',                        'phonepe://pay?'],
    paytm:   ['Paytm',   '#00b9f1', 'Pt', 'net.one97.paytm',                        'paytmmp://pay?'],
    bhim:    ['BHIM',    '#f47920', 'B',  'in.org.npci.upiapp',                     'upi://pay?']
  };
  /* pg2: the language is read at every call (the page's own ने / हि / EN buttons set <html lang>) */
  function lang() {
    var l = (document.documentElement.getAttribute('lang') || '').slice(0, 2);
    if (T[l]) return l;
    try { l = localStorage.getItem('shg:lang') || ''; } catch (e) {}
    return T[l] ? l : 'en';
  }
  function t(k) { var l = lang(); return (T[l] && T[l][k]) || T.en[k] || k; }
  function $(id) { return document.getElementById(id); }
  var ov = $('psOv'), html = document.documentElement, timer = null, clockEnd = 0, lastMin = -1, done = false, cur = {}, mode = '';
  var pollTimer = null, polling = false, inflight = false, P = null, started = 0, netBad = 0, checking = false, moreTimer = null, wasHidden = false;
  var lastFocus = null, pushed = false, onCloseFn = null, gestured = false, doneKind = '';
  var reduce = window.matchMedia && matchMedia('(prefers-reduced-motion: reduce)').matches;
  var android = /Android/i.test(navigator.userAgent), ios = /iPhone|iPad|iPod/i.test(navigator.userAgent);
  var touch = android || ios;
  if (ov && ov.parentNode !== document.body) document.body.appendChild(ov);   /* the page behind can be made inert */

  function money(n, c) { var s = (c || cur.cur) === 'NPR' ? 'रू ' : '₹'; try { return s + Number(n).toLocaleString('en-IN', { maximumFractionDigits: 2 }); } catch (e) { return s + n; } }
  function say(s) { var l = $('psLive'); l.textContent = ''; setTimeout(function () { l.textContent = s; }, 60); }
  function steps(list, now) {
    var ol = $('psSteps'); ol.innerHTML = '';
    list.forEach(function (k, i) { var li = document.createElement('li'); li.textContent = t(k); li.className = i < now ? 'done' : (i === now ? 'now' : ''); ol.appendChild(li); });
  }
  function btn(el, label, fn) { if (!label) { el.hidden = true; el.onclick = null; return; } el.hidden = false; el.textContent = label; el.onclick = fn; }
  function clock(sec, onEnd) {
    clearInterval(timer); clockEnd = sec > 0 ? Date.now() + sec * 1000 : 0; lastMin = -1;
    var c = $('psClock'); c.textContent = '';
    if (!clockEnd) return;
    var tick = function () {
      var s = Math.max(0, Math.round((clockEnd - Date.now()) / 1000)), m = Math.ceil(s / 60);
      c.textContent = s > 0 ? t('left') + ' ' + Math.floor(s / 60) + ':' + ('0' + s % 60).slice(-2) : t('over');
      if (s > 0 && lastMin !== -1 && m !== lastMin) say(t('left') + ' ' + m + ' ' + t('min'));
      lastMin = m;
      if (s <= 0) { clearInterval(timer); say(t('over')); if (onEnd) onEnd(); }
    };
    tick(); timer = setInterval(tick, 1000);
  }
  function inert(on) {
    Array.prototype.forEach.call(document.body.children, function (el) {
      if (el === ov || el.tagName === 'SCRIPT' || el.tagName === 'CANVAS') return;
      if (on) el.setAttribute('inert', ''); else el.removeAttribute('inert');
    });
  }
  function show(cls) {
    var was = ov.className.indexOf(' on') >= 0;
    ov.className = 'ps-ov on' + (cls ? ' ' + cls : ''); html.classList.add('ps-open');
    var x = $('psClose'); x.setAttribute('aria-label', t('close')); x.onclick = function () { close(); };
    $('psNet').hidden = navigator.onLine !== false; $('psNet').textContent = t('net');
    if (!was) {
      lastFocus = document.activeElement; inert(true);
      try { if (!pushed) { history.pushState({ ps: 1 }, ''); pushed = true; } } catch (e) {}
      setTimeout(function () { try { $('psTitle').focus({ preventScroll: true }); } catch (e) {} }, 40);
    }
  }
  function close(fromBack) {
    if (ov.className.indexOf(' on') < 0) return;
    ov.className = 'ps-ov'; html.classList.remove('ps-open'); inert(false); clearTimeout(moreTimer);
    var back = pushed && !fromBack;
    if (pushed) { pushed = false; if (back) { try { history.back(); } catch (e) {} } }
    try { if (lastFocus && lastFocus.focus) lastFocus.focus(); } catch (e) {}
    var f = onCloseFn; onCloseFn = null; if (f) setTimeout(f, back ? 150 : 0);   /* after our own history entry is gone */
  }
  function go(href) { pushed = false; try { location.replace(href); } catch (e) { location.href = href; } }
  function tag(on) { var g = $('psTag'); g.hidden = !on; g.textContent = t('uat'); }
  function trust(o) { var p = $('psTrust'); p.hidden = !o.trust; p.textContent = o.trust ? t('trust') + (typeof o.trust === 'string' ? ' · ' + o.trust : '') : ''; }
  function count(el, to) {
    if (reduce || !(to > 0)) { el.textContent = money(to); return; }
    var s = performance.now(), d = 650;
    (function f(n) { var p = Math.max(0, Math.min(1, (n - s) / d)), e = 1 - Math.pow(1 - p, 3); el.textContent = money(Math.round(to * e)); if (p < 1) requestAnimationFrame(f); })(s);
  }
  function more(why) {
    var box = $('psMore'); if (done || mode !== 'wait' || !cur.apps || cur.expired) return;
    box.innerHTML = ''; var h = document.createElement('b'); h.textContent = t('another'); box.appendChild(h);
    cur.apps.forEach(function (k) { if (!APPS[k] || k === cur.app) return; var b = document.createElement('button'); b.type = 'button'; b.textContent = APPS[k][0]; b.onclick = function () { if (cur.onApp) cur.onApp(k); }; box.appendChild(b); });
    if (cur.qr && !cur.expired) { var q = document.createElement('button'); q.type = 'button'; q.textContent = t('showQr'); q.onclick = function () { if (!cur.expired) $('psQr').className = 'ps-qr on'; }; box.appendChild(q); }
    box.hidden = false; if (why) say(why);
  }

  /** Build the open-this-app link from a upi://pay?… string (Android: back to this page with &upi=<app> if the app is missing). */
  function appLink(upi, app, fb) {
    var q = upi.slice(upi.indexOf('?') + 1), a = APPS[app];
    fb = fb || 'upi';   /* pay1: 'mupi' = a manual app button's way back (never starts Instant UPI) */
    if (!a) return upi;
    if (android) {
      var u = location.href.split('#')[0].replace(new RegExp('([?&])' + fb + '=[^&]*(&|$)'), function (m, x, y) { return y ? x : ''; });
      return 'intent://pay?' + q + '#Intent;scheme=upi;package=' + a[3] + ';S.browser_fallback_url=' + encodeURIComponent(u + (u.indexOf('?') < 0 ? '?' : '&') + fb + '=' + app) + ';end';
    }
    if (ios) return a[4] + q;
    return upi;
  }

  function confetti() {
    if (reduce) return;
    var c = document.createElement('canvas'); c.className = 'ps-confetti'; document.body.appendChild(c);
    var x = c.getContext('2d'), w = c.width = innerWidth * (window.devicePixelRatio || 1), h = c.height = innerHeight * (window.devicePixelRatio || 1);
    var col = ['#0b9e71', '#216af8', '#f0b54a', '#ff6b6b', '#8b5cf6', '#12b886'], P2 = [];
    for (var i = 0; i < 110; i++) P2.push({ x: w / 2, y: h * 0.42, vx: (Math.random() - .5) * w * .028, vy: -(Math.random() * h * .03 + h * .008), g: h * .0009, s: (Math.random() * 7 + 4) * (window.devicePixelRatio || 1), r: Math.random() * 6, vr: (Math.random() - .5) * .4, c: col[i % col.length] });
    var t0 = performance.now();
    (function f(n) {
      var k = (n - t0) / 1400; x.clearRect(0, 0, w, h);
      P2.forEach(function (p) { p.vy += p.g; p.x += p.vx; p.y += p.vy; p.r += p.vr; x.save(); x.globalAlpha = Math.max(0, 1 - k); x.translate(p.x, p.y); x.rotate(p.r); x.fillStyle = p.c; x.fillRect(-p.s / 2, -p.s / 4, p.s, p.s / 2); x.restore(); });
      if (k < 1) requestAnimationFrame(f); else c.remove();
    })(t0);
  }
  /* pg2: two soft tones (≤ 300 ms) - only after the customer touched the page, never with reduced motion or a hidden page */
  function chime() {
    if (reduce || document.hidden || !(gestured || (navigator.userActivation && navigator.userActivation.hasBeenActive))) return;
    try {
      /* tk5: the same two tones from a file - opening the phone's sound engine held the page; an Apple browser keeps the engine */
      if (!/^Apple/.test(navigator.vendor || '')) { var f = new Audio('/assets/audio/ui-paid.mp3').play(); if (f && f.catch) f.catch(function () {}); return; }
      var A = window.AudioContext || window.webkitAudioContext; if (!A) return;
      var c = new A(), n = c.currentTime;
      [[880, 0], [1318.5, .11]].forEach(function (f) {
        var o = c.createOscillator(), g = c.createGain(); o.type = 'sine'; o.frequency.value = f[0];
        g.gain.setValueAtTime(.0001, n + f[1]); g.gain.exponentialRampToValueAtTime(.16, n + f[1] + .02); g.gain.exponentialRampToValueAtTime(.0001, n + f[1] + .16);
        o.connect(g); g.connect(c.destination); o.start(n + f[1]); o.stop(n + f[1] + .17);
      });
      setTimeout(function () { try { c.close(); } catch (e) {} }, 600);
    } catch (e) {}
  }
  ['pointerdown', 'keydown', 'touchstart'].forEach(function (ev) { window.addEventListener(ev, function () { gestured = true; }, { capture: true, passive: true }); });

  /* ---- polling: one question at a time; the page's listeners are added ONCE ---- */
  function net(on, k) { var n = $('psNet'); n.hidden = !on; if (on) n.textContent = t(k || 'net'); }
  function later(ms) { clearTimeout(pollTimer); if (polling) pollTimer = setTimeout(ask, ms); }
  function trouble(code) {
    if (code === 419) {                               /* the session ran out: the keyed URL opens it again */
      var last = 0; try { last = +sessionStorage.getItem('shg:ps419') || 0; sessionStorage.setItem('shg:ps419', String(Date.now())); } catch (e) {}
      if (Date.now() - last > 30000 && !document.hidden) { location.reload(); return; }
    }
    if (code === 419 || code === 404) {
      polling = false; $('psSub').textContent = t('lost');
      btn($('psPri'), t('refresh'), function () { location.reload(); }); return;
    }
    if (code === 429) { later(30000); return; }
    netBad++; if (netBad >= 2) net(true, navigator.onLine === false ? 'net' : 'slow');
    later(8000);
  }
  function ask() {
    clearTimeout(pollTimer);
    if (inflight || !polling || !P) return;
    if (navigator.onLine === false) { net(true, 'net'); return; }      /* 'online' asks again */
    inflight = true;
    var c = P;
    fetch('/api/paylive.php', { method: 'POST', credentials: 'same-origin', headers: { 'Content-Type': 'application/json', 'X-CSRF-Token': c.csrf },
      body: JSON.stringify({ action: 'status', pnr: c.pnr, k: c.k || '', ref: c.ref || '' }) })
      .then(function (r) { return r.json().then(null, function () { return { ok: false, code: r.status }; }); })
      .then(function (j) {
        inflight = false;
        if (!polling) return;
        if (c !== P) { later(800); return; }               /* a newer poll() took over mid-flight */
        if (!j || !j.ok) { trouble(j ? +j.code || 0 : 0); return; }
        var d = j.data; netBad = 0; net(false);
        if (checking) { checking = false; if (!done && mode === 'wait') $('psSub').textContent = cur.expired ? t('qrOver') : (cur.sub || t('waitSub')); }
        if (c.onTick) c.onTick(d);
        if (c.confirmedOnly ? d.status === 'confirmed' : (d.paid || d.status === 'confirmed')) { polling = false; if (c.onPaid) c.onPaid(d); return; }
        if (d.held && c.onHeld) { polling = false; c.onHeld(d); return; }
        if (d.status === 'expired' || d.status === 'cancelled' || d.status === 'rejected') { polling = false; if (c.onOver) c.onOver(d); return; }
        var age = Date.now() - started, base = c.fast ? 2500 : 5000;
        later(age > 180000 ? base * 3 : (age > 60000 ? base * 2 : base));
      }, function () { inflight = false; if (!polling) return; if (c === P) trouble(0); else later(800); });
  }
  document.addEventListener('visibilitychange', function () {
    if (document.hidden) { wasHidden = true; return; }
    if (!polling) return;
    if (wasHidden && mode === 'wait' && !done && ov.className.indexOf(' on') >= 0) {
      /* back from the UPI app: say so and ask at once; still pending 90 s later -> the other apps */
      checking = true; $('psSub').textContent = t('checking');
      if (!moreTimer && !cur.expired) moreTimer = setTimeout(function () { more(t('another')); }, 90000);
    }
    wasHidden = false; ask();
  });
  window.addEventListener('focus', function () { if (polling) ask(); });
  window.addEventListener('offline', function () { net(true, 'net'); });
  window.addEventListener('online', function () { net(false); netBad = 0; if (polling) ask(); });
  window.addEventListener('popstate', function () { if (pushed) { pushed = false; close(true); } });
  document.addEventListener('keydown', function (e) { if ((e.key === 'Escape' || e.key === 'Esc') && ov.className.indexOf(' on') >= 0) close(); });

  var api = {
    t: t, apps: APPS, appLink: appLink, touch: touch, close: function () { close(); }, money: money,
    isOpen: function () { return ov.className.indexOf(' on') >= 0; },
    /** The QR's real time left changed (the hold was kept, or the bank closed it: 0). */
    retime: function (sec) { if (done || mode !== 'wait' || cur.expired) return; if (sec > 0) clock(sec, cur.onEnd); else if (cur.onEnd) cur.onEnd(); },
    /** mode: 'wait' (UPI app / QR) | 'verify' (office / bank checking a sent UTR).
        o: {amount, cur, seconds, uat, qr, showQr, again(), renew(), sub, trust, apps[], app, onApp(k), onClose()} */
    open: function (m, o) {
      o = o || {}; done = false; doneKind = ''; mode = m === 'verify' ? 'verify' : 'wait'; cur = o; clearTimeout(moreTimer); moreTimer = null;
      show(''); onCloseFn = o.onClose || null;
      $('psCoin').textContent = o.cur === 'NPR' ? 'रू' : '₹';
      $('psTitle').textContent = t(mode);
      $('psSub').textContent = o.sub || t(mode + 'Sub');
      count($('psAmt'), o.amount || 0);
      tag(!!o.uat); trust(o); $('psMore').hidden = true;
      var q = $('psQr'); q.className = 'ps-qr'; if (o.qr) { q.src = o.qr; if (o.showQr) q.className = 'ps-qr on'; }
      o.onEnd = function () {
        if (done || mode !== 'wait' || !o.qr || cur !== o) return; /* this QR is over: take it away for good, the page keeps listening */
        o.expired = true; clearTimeout(moreTimer); moreTimer = null; checking = false;
        q.className = 'ps-qr'; $('psSub').textContent = t('qrOver'); $('psMore').hidden = true; clearInterval(timer); $('psClock').textContent = t('over');
        btn($('psPri'), o.renew ? t('newQr') : '', o.renew); btn($('psSec'), '', null);
      };
      clock(o.seconds || 0, o.onEnd);
      steps(mode === 'verify' ? ['s1', 'v2', 'v3', 's4'] : ['s1', 's2', 's3', 's4'], mode === 'verify' ? 2 : 1);
      btn($('psPri'), o.again ? t('again') : '', o.again);
      btn($('psSec'), o.qr ? t(o.showQr ? 'hideQr' : 'showQr') : (o.other ? t('other') : ''), function () {
        if (o.qr) { var on = q.className.indexOf(' on') < 0; q.className = on ? 'ps-qr on' : 'ps-qr'; this.textContent = t(on ? 'hideQr' : 'showQr'); }
        else if (o.other) { o.other(); }
      });
      say(t(mode) + '. ' + money(o.amount || 0) + '. ' + (o.sub || t(mode + 'Sub')));
    },
    /** An app the customer picked did not open: the QR and the other apps at once. */
    noApp: function (name) {
      if (done || mode !== 'wait' || cur.expired) return;
      if (cur.qr) $('psQr').className = 'ps-qr on';
      var s = t('noApp').replace('{app}', name || 'UPI'); $('psSub').textContent = s; more(s);
    },
    /** The money is in: draw the tick, confetti, buzz, chime - then the ticket (≤ 2.5 s). bankOnly = received, ticket not yet confirmed. */
    success: function (o) {
      if (done && doneKind !== 'fail') return; /* money wins over an earlier "did not go through" */
      done = true; doneKind = 'ok'; o = o || {}; clearTimeout(moreTimer); show('ps-ok'); clearInterval(timer); $('psClock').textContent = '';
      onCloseFn = null; $('psQr').className = 'ps-qr'; $('psMore').hidden = true; net(false);
      if (o.cur) cur.cur = o.cur;
      $('psTitle').textContent = t(o.bankOnly ? 'bankOk' : 'ok');
      $('psSub').textContent = o.sub || t(o.bankOnly ? 'bankOkSub' : 'okSub');
      if (o.amount) { if ($('psAmt').textContent === '') count($('psAmt'), o.amount); else $('psAmt').textContent = money(o.amount); }
      tag(!!o.uat); trust(o);
      steps(['s1', 's2', 's3', 's4'], o.bankOnly ? 3 : 4);
      btn($('psPri'), o.href ? t('ticket') : '', function () { if (o.href) go(o.href); });
      btn($('psSec'), o.uat || (o.bankOnly && o.stay) ? t('close') : '', function () { close(); });
      say($('psTitle').textContent + '. ' + (o.amount ? money(o.amount) + '. ' : '') + $('psSub').textContent);
      try { navigator.vibrate && navigator.vibrate([18, 40, 26]); } catch (e) {}
      chime();
      setTimeout(confetti, reduce ? 0 : 300);
      if (o.href && !o.stay) setTimeout(function () { go(o.href); }, 2000);
    },
    /** pg2: paid at the bank, the booking could not take it - no retry, the office settles it. */
    held: function (o) {
      o = o || {}; if (doneKind === 'ok') return;
      done = true; doneKind = 'held'; polling = false; clearTimeout(moreTimer); show('ps-held'); clearInterval(timer); $('psClock').textContent = '';
      onCloseFn = null; $('psQr').className = 'ps-qr'; $('psMore').hidden = true; $('psCross').textContent = o.cur === 'NPR' ? 'रू' : '₹';
      $('psTitle').textContent = t('held'); $('psSub').textContent = o.sub || t('heldSub');
      if (o.amount) $('psAmt').textContent = money(o.amount, o.cur); else $('psAmt').textContent = '';
      $('psSteps').innerHTML = ''; tag(!!o.uat); trust(o);
      btn($('psPri'), o.tel ? t('call') : '', function () { location.href = 'tel:' + o.tel; });
      btn($('psSec'), t('close'), function () { close(); });
      say(t('held') + '. ' + $('psSub').textContent);
    },
    fail: function (o) {
      o = o || {}; if (doneKind === 'ok' || doneKind === 'held') return; /* never "did not go through" over money */
      done = true; doneKind = 'fail'; clearTimeout(moreTimer); show('ps-bad'); clearInterval(timer); $('psClock').textContent = '';
      onCloseFn = null; $('psQr').className = 'ps-qr'; $('psMore').hidden = true; $('psCross').textContent = '!';
      $('psTitle').textContent = o.title || t('fail');
      $('psSub').textContent = o.sub || t('failSub');
      $('psAmt').textContent = ''; $('psSteps').innerHTML = ''; tag(!!o.uat);
      btn($('psPri'), o.retry ? t('retry') : '', o.retry);
      btn($('psSec'), t('close'), function () { close(); });
      say($('psTitle').textContent + '. ' + $('psSub').textContent);
      try { navigator.vibrate && navigator.vibrate(60); } catch (e) {}
    },
    /** pg2 review: a side problem while the sheet waits (a new QR could not be fetched): say it, offer
        the retry, keep asking - never a "did not go through" over money that may be on its way. */
    warn: function (msg, retry) {
      if (doneKind === 'ok' || doneKind === 'held') return;
      if (doneKind === 'fail') { $('psSub').textContent = msg; btn($('psPri'), retry ? t('retry') : '', retry); say(msg); return; }
      if (!this.isOpen()) return;
      $('psSub').textContent = msg; btn($('psPri'), retry ? t('retry') : '', retry); say(msg);
      if (polling) ask();
    },
    /** Ask api/paylive.php until the money is in. o: {pnr, k, csrf, ref, fast, confirmedOnly, onPaid(d), onHeld(d), onOver(d), onTick(d)} */
    poll: function (o) {
      P = o; started = Date.now(); netBad = 0; polling = true;
      if (!inflight) later(o.fast ? 1500 : 3000);
    },
    now: function () { ask(); },
    stop: function () { polling = false; clearTimeout(pollTimer); }
  };
  window.PaySheet = api;
})();
</script>
JS;
    }
}
