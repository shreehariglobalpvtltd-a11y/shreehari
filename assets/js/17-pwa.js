/* =====================================================================
 *  17-pwa.js — the PWA layer + the new passenger features (13 Sep 2026)
 *
 *  Loads last (defer), depends on the globals the earlier files define
 *  ($, t, tf, esc, toast, openModal, routeById, isNepalPoint, depTimestamp,
 *  inr, digits, shgApi, Flow, SrvCatalog, LANG, CONFIG, DB) and exposes:
 *
 *    window.SHGInstall  — the install bottom sheet (Android prompt + iOS steps)
 *    window.SHGPush     — Web Push subscribe / unsubscribe + the ticket card
 *    window.SHGBorder   — Border Crossing Prep card (India → Nepal tickets)
 *    window.SHGSplit    — group booking split-pay (per-friend UPI links)
 *    window.OccChart    — 7-day seat-fill chart on the results board
 *
 *  Every entry point is guarded: a failure inside any of these must never
 *  take the booking flow down. Nothing here touches fares, seats or holds.
 * ===================================================================== */
(function () {
  'use strict';

  var BOOT = window.SHG_BOOT || {};
  var T  = function (k) { return (typeof t === 'function') ? t(k) : k; };
  var TF = function (k, v) { return (typeof tf === 'function') ? tf(k, v) : k; };
  var E  = function (s) { return (typeof esc === 'function') ? esc(s) : String(s == null ? '' : s); };
  var q  = function (s, r) { return (r || document).querySelector(s); };
  var say = function (m) { try { if (typeof toast === 'function') toast(m); } catch (e) {} };
  var beacon = function (n, p) { try { if (typeof window.shgBeacon === 'function') window.shgBeacon(n, p); } catch (e) {} };
  var lsGet = function (k) { try { return localStorage.getItem(k); } catch (e) { return null; } };
  var lsSet = function (k, v) { try { localStorage.setItem(k, v); } catch (e) {} };
  var lsDel = function (k) { try { localStorage.removeItem(k); } catch (e) {} };
  var settings = function () { return (BOOT && BOOT.settings) || {}; };
  var lang = function () { return (typeof LANG !== 'undefined' && LANG) ? LANG : 'ne'; };
  /* 19 Nov 2026: the Android apps (TWA, com.shreehariglobal.travel / .manage) open the site with
     referrer android-app://… (and the travel app with ?utm_source=android_app). Remember it for the
     tab so later pages never offer "install the app" inside the app itself. */
  var isTwa = function () {
    try {
      if (String(document.referrer || '').indexOf('android-app://') === 0 || /[?&]utm_source=android_app(&|$)/.test(location.search)) {
        sessionStorage.setItem('shg:twa', '1');
      }
      return sessionStorage.getItem('shg:twa') === '1';
    } catch (e) { return false; }
  };
  var isStandalone = function () {
    try { return isTwa() || (window.matchMedia && window.matchMedia('(display-mode: standalone)').matches) || window.navigator.standalone === true; }
    catch (e) { return false; }
  };
  var ua = navigator.userAgent || '';
  var isIOS = /iPhone|iPad|iPod/i.test(ua) && !window.MSStream;
  var isIOSSafari = isIOS && /Safari/i.test(ua) && !/CriOS|FxiOS|EdgiOS|OPiOS/i.test(ua);
  /* app1 (1 Dec 2026, A4) - switch install_guide_v2_on (default OFF = everything below as before):
     the Add-to-Home-Screen guide in EVERY iOS browser, not only Safari. Safari and Chrome on
     iOS 16.4+ have Share -> "Add to Home Screen": a 3-step picture guide. Edge, Firefox, in-app
     browsers and an older Chrome: "Safari मा खोल्नुहोस्" + a copy-link button. An iPad that
     asks for the desktop site says "Macintosh" with touch points - still an iPad. */
  var guideV2 = function () { var v = settings().install_guide_v2_on; return v === true || v === 1 || v === '1'; };
  var isIOSAny = isIOS || (/Macintosh/i.test(ua) && (navigator.maxTouchPoints || 0) > 1);
  var iosVer = (function () { var m = /OS (\d+)_(\d+)/.exec(ua); return m ? (+m[1]) + (+m[2]) / 100 : 0; })();
  var iosKind = function () {
    if (!isIOSAny) return '';
    if (/FBAN|FBAV|Instagram|Line\/|GSA\/|Snapchat|MicroMessenger/i.test(ua)) return 'other';   // in-app browsers: no Add to Home Screen
    if (/CriOS/i.test(ua)) return (!iosVer || iosVer >= 16.04) ? 'chrome' : 'other';
    if (/FxiOS|EdgiOS|OPiOS/i.test(ua)) return 'other';
    return /Safari/i.test(ua) ? 'safari' : 'other';
  };
  // May this iPhone / iPad be shown the iOS install steps? (v2: any iOS browser; off: Safari only, as before)
  var iosCan = function () { return guideV2() ? (isIOSAny && !isStandalone()) : isIOSSafari; };
  var isDesktop = function () {
    try {
      return !/Android|iPhone|iPad|iPod|Mobile|Silk|Kindle|Tablet/i.test(ua) && !isIOSAny
        && !!(window.matchMedia && window.matchMedia('(min-width: 900px)').matches);
    } catch (e) { return false; }
  };

  /* ================================================================
     1. INSTALL SHEET
     Android/desktop Chrome fire `beforeinstallprompt`; we hold the event
     and show our own bottom sheet (benefits in the passenger's language,
     44px targets). iOS has no prompt at all — Safari gets a two-step
     "Share → Add to Home Screen" sheet instead. Dismissed = quiet for
     30 days; installed = never again.
  ================================================================ */
  /* 31 Oct 2026 (owner: "home page ma ticket booking matra"): a customer's
     FIRST visit never gets the sheet now - not even after 25 s. A customer
     sees it only (a) a few seconds after a completed booking, on the ticket
     screen, or (b) on a later visit (a new browser session), on the home or
     My trips screen. A visit is counted once per session, so a reload is not
     a "later visit". Signed-in staff (SHG_BOOT.staff: counter, agent, office)
     keep the old timing. The menu's Install button (SHGInstall.show) works
     any time for everyone. */
  /* 16 Nov 2026 (P2-1d): a passenger who said no TWICE is never offered again
     by itself - 'shg:installDismissN' counts the refusals ("Not now", a tap
     outside the sheet, "Continue in browser", a declined browser prompt).
     The iOS sheet's "Got it" is not a refusal (the steps were read). The
     menu's Install item (P2-1h, #pwaInstallMenu) still opens it on request. */
  var SHGInstall = (function () {
    var DKEY = 'shg:installDismiss', VKEY = 'shg:visits', BKEY = 'shg:installBooked', NKEY = 'shg:installDismissN';
    var deferred = null, shown = false, afterBookingTimer = 0;
    var visits = parseInt(lsGet(VKEY) || '0', 10) || 0;
    var newSession = true;
    try { newSession = !sessionStorage.getItem('shg:visitSeen'); sessionStorage.setItem('shg:visitSeen', '1'); } catch (e) {}
    if (newSession) { visits += 1; lsSet(VKEY, String(visits)); }
    var isStaff = function () { try { return !!(window.SHG_BOOT && window.SHG_BOOT.staff); } catch (e) { return false; } };
    var onStaffDoor = function () { try { return !!(window.SHG_BOOT && window.SHG_BOOT.door === 'staff'); } catch (e) { return false; } };
    var booked = function () { return !!lsGet(BKEY); };
    // May the sheet open by itself on the home screen right now?
    var eligible = function () { return isStaff() || visits >= 2 || booked(); };

    function quiet() {
      if (isStandalone()) return true;
      if (onStaffDoor()) return true;   // 13 Nov 2026: the customer app is never offered from the staff door
      try {   // Settings -> Website buttons: the automatic pop-up is off (the menu's Install still works)
        var sw = (window.SHG_BOOT && window.SHG_BOOT.settings) || {};
        if (sw.btn_install_popup_on === false || sw.btn_install_popup_on === 0 || sw.btn_install_popup_on === '0') return true;
      } catch (e) {}
      if (refusals() >= 2) return true;   // P2-1d: said no twice - never again by itself
      var at = +(lsGet(DKEY) || 0);
      return at && (Date.now() - at) < 30 * 86400000;
    }
    function refusals() { return parseInt(lsGet(NKEY) || '0', 10) || 0; }
    // A refusal: quiet for 30 days and counted (P2-1d).
    function refused() { lsSet(DKEY, String(Date.now())); lsSet(NKEY, String(refusals() + 1)); }
    function dismiss() { refused(); hide(); }
    // The iOS "Got it": the steps were read - quiet for 30 days, not counted.
    function gotIt() { lsSet(DKEY, String(Date.now())); hide(); }
    function hide() {
      var s = q('#pwaSheet'), b = q('#pwaBackdrop');
      if (s) { s.classList.remove('open'); setTimeout(function () { if (s.parentNode) s.parentNode.removeChild(s); }, 320); }
      if (b) { b.classList.remove('open'); setTimeout(function () { if (b.parentNode) b.parentNode.removeChild(b); }, 320); }
    }
    function sheet(inner) {
      if (q('#pwaSheet')) return;
      var bd = document.createElement('div'); bd.className = 'pwa-backdrop'; bd.id = 'pwaBackdrop';
      var s = document.createElement('div'); s.className = 'pwa-sheet'; s.id = 'pwaSheet';
      s.setAttribute('role', 'dialog'); s.setAttribute('aria-modal', 'true'); s.setAttribute('aria-label', T('pwaInstallT'));
      s.innerHTML = '<div class="pwa-grab" aria-hidden="true"></div>' + inner;
      document.body.appendChild(bd); document.body.appendChild(s);
      requestAnimationFrame(function () { bd.classList.add('open'); s.classList.add('open'); });
      bd.addEventListener('click', dismiss);
      var ios = !deferred;
      var no = q('#pwaInstallNo'); if (no) no.addEventListener('click', ios ? gotIt : dismiss);
      shown = true;
      beacon('install_prompt', { source: deferred ? 'android' : 'ios' });
    }
    function head() {
      return '<div class="pwa-head"><img src="/assets/img/icon-192.png?v=20261226a" alt="" width="52" height="52">'
        + '<div><b>' + E(T('pwaInstallT')) + '</b><small>' + E(T('pwaInstallP')) + '</small></div></div>';
    }
    // force = the passenger asked (menu Install, the iOS alerts card): no quiet rule applies.
    function showAndroid(force) {
      if (!deferred || (!force && quiet()) || shown) return;
      sheet(head()
        + '<ul class="pwa-benefits"><li>⚡ ' + E(T('pwaB1')) + '</li><li>🎫 ' + E(T('pwaB2')) + '</li><li>🔔 ' + E(T('pwaB3')) + '</li></ul>'
        + '<div class="pwa-actions"><button type="button" class="btn btn-orange" id="pwaInstallGo">📱 ' + E(T('pwaInstallBtn')) + '</button>'
        + '<button type="button" class="btn btn-ghost" id="pwaInstallNo">' + E(T('pwaLater')) + '</button></div>');
      var go = q('#pwaInstallGo');
      if (go) go.addEventListener('click', function () {
        var p = deferred; deferred = null; hide(); menuSync();
        if (!p) return;
        try {
          p.prompt();
          if (p.userChoice) p.userChoice.then(function (c) {
            beacon('install_prompt', { ok: !!(c && c.outcome === 'accepted') });
            if (!c || c.outcome !== 'accepted') refused();
          }).catch(function () {});
        } catch (e) {}
      });
    }
    function showIOS(force) {
      if (!iosCan() || (!force && quiet()) || shown) return;
      if (guideV2()) { showIOS2(); return; }
      sheet(head()
        + '<ol class="pwa-steps"><li><span class="pwa-ico">' + shareIcon() + '</span>' + E(T('pwaIos1')) + '</li>'
        + '<li><span class="pwa-ico">➕</span>' + E(T('pwaIos2')) + '</li>'
        + '<li><span class="pwa-ico">✅</span>' + E(T('pwaIos3')) + '</li></ol>'
        + '<div class="pwa-actions"><button type="button" class="btn btn-blue" id="pwaInstallNo">' + E(T('pwaGotIt')) + '</button></div>');
    }
    /* app1 (A4): the v2 guide - three small phone pictures drawn here (inline SVG, no image files) */
    var GW = {
      ne: { s1s: 'तलको Share ⬆ थिच्नुहोस् · Tap Share at the bottom', s1c: 'माथि ठेगाना बारको Share ⬆ थिच्नुहोस् · Tap Share in the address bar',
            s2: '"Add to Home Screen" ➕ छान्नुहोस् · Choose "Add to Home Screen"', s2n: 'नदेखिए सूची तल सार्नुहोस् · scroll the list if you do not see it',
            s3: 'माथि दायाँ "Add" थिच्नुहोस् · Tap "Add" at the top right',
            oT: 'Safari मा खोल्नुहोस् · Open in Safari', oP: 'यो ब्राउजरबाट एप राख्न मिल्दैन। लिंक कपी गरेर Safari मा खोल्नुहोस्, अनि Share ⬆ → "Add to Home Screen"। · This browser cannot add the app. Copy the link, open it in Safari, then Share → "Add to Home Screen".',
            copy: '📋 लिंक कपी गर्नुहोस् · Copy link', copied: '✅ लिंक कपी भयो - Safari मा टाँस्नुहोस् · Link copied - paste it in Safari',
            qrT: 'फोनमा खोल्नुहोस् · Open on your phone', qrP: 'फोनको क्यामेराले QR स्क्यान गर्नुहोस् · Scan the QR with your phone camera' },
      hi: { s1s: 'नीचे Share ⬆ दबाएँ · Tap Share at the bottom', s1c: 'ऊपर एड्रेस बार में Share ⬆ दबाएँ · Tap Share in the address bar',
            s2: '"Add to Home Screen" ➕ चुनें · Choose "Add to Home Screen"', s2n: 'न दिखे तो सूची नीचे खिसकाएँ · scroll the list if you do not see it',
            s3: 'ऊपर दाएँ "Add" दबाएँ · Tap "Add" at the top right',
            oT: 'Safari में खोलें · Open in Safari', oP: 'इस ब्राउज़र से ऐप नहीं जुड़ता। लिंक कॉपी करके Safari में खोलें, फिर Share ⬆ → "Add to Home Screen"। · This browser cannot add the app. Copy the link, open it in Safari, then Share → "Add to Home Screen".',
            copy: '📋 लिंक कॉपी करें · Copy link', copied: '✅ लिंक कॉपी हुआ - Safari में पेस्ट करें · Link copied - paste it in Safari',
            qrT: 'फ़ोन में खोलें · Open on your phone', qrP: 'फ़ोन के कैमरे से QR स्कैन करें · Scan the QR with your phone camera' },
      en: { s1s: 'Tap Share ⬆ at the bottom', s1c: 'Tap Share ⬆ in the address bar', s2: 'Choose "Add to Home Screen" ➕', s2n: 'scroll the list if you do not see it',
            s3: 'Tap "Add" at the top right', oT: 'Open in Safari',
            oP: 'This browser cannot add the app. Copy the link, open it in Safari, then Share ⬆ → "Add to Home Screen".',
            copy: '📋 Copy link', copied: '✅ Link copied - paste it in Safari', qrT: 'Open on your phone', qrP: 'Scan the QR with your phone camera' }
    };
    function gw(k) { var x = GW[lang()] || GW.ne; return x[k] || GW.ne[k] || ''; }
    function guideCss() {
      if (q('#pwaGuideCss')) return;
      var st = document.createElement('style'); st.id = 'pwaGuideCss';
      st.textContent = '.pwa-guide{margin:0 0 12px;padding:0;list-style:none;display:grid;grid-template-columns:repeat(3,minmax(0,1fr));gap:8px;counter-reset:pg}'
        + '.pwa-guide li{counter-increment:pg;display:flex;flex-direction:column;align-items:center;gap:6px;padding:8px 6px 10px;border-radius:12px;background:var(--bg,#F4F6F9);border:1px solid var(--line,#DCE3EE);font-size:12.5px;line-height:1.3;text-align:center;min-width:0;overflow-wrap:anywhere}'
        + '.pwa-guide li::before{content:counter(pg);display:grid;place-items:center;width:22px;height:22px;border-radius:50%;background:var(--royal,#0054A8);color:#fff;font-weight:700;font-size:12px}'
        + '.pwa-guide svg{width:64px;height:auto;color:var(--ink,#16233C)}.pwa-guide small{display:block;color:var(--muted,#5B6474);font-size:11.5px}'
        + '.pwa-other{margin:0 0 12px;padding:12px;border-radius:12px;background:var(--bg,#F4F6F9);border:1px solid var(--line,#DCE3EE);font-size:13.5px;line-height:1.45}'
        + '.pwa-other b{display:block;font-size:15px;margin:0 0 4px}'
        + '@media (max-width:340px){.pwa-guide{grid-template-columns:1fr}.pwa-guide li{flex-direction:row;text-align:left}}';
      document.head.appendChild(st);
    }
    // a phone outline + what the step shows inside; HOT = the thing to tap
    function phone(inner) {
      return '<svg viewBox="0 0 64 100" aria-hidden="true"><rect x="3" y="2" width="58" height="96" rx="10" fill="none" stroke="currentColor" stroke-width="2.5"/>'
        + '<rect x="24" y="6" width="16" height="3" rx="1.5" fill="currentColor" opacity=".35"/>' + inner + '</svg>';
    }
    var HOT = '#E8731A';
    function shareGlyph(x, y) {   // the iOS share square with an arrow, centred on x,y
      return '<g fill="none" stroke="#fff" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round"><path d="M' + (x - 2.5) + ' ' + (y - 1) + 'h-3v7.5h11v-7.5h-3"/><path d="M' + x + ' ' + (y + 2.5) + 'v-9m-3 3l3-3 3 3"/></g>';
    }
    function pic1(chrome) {
      return chrome
        ? phone('<rect x="8" y="13" width="48" height="12" rx="4" fill="currentColor" opacity=".12"/><circle cx="48" cy="19" r="8" fill="' + HOT + '"/>' + shareGlyph(48, 19)
          + '<rect x="10" y="32" width="44" height="5" rx="2" fill="currentColor" opacity=".18"/><rect x="10" y="41" width="34" height="5" rx="2" fill="currentColor" opacity=".18"/>')
        : phone('<rect x="10" y="16" width="44" height="5" rx="2" fill="currentColor" opacity=".18"/><rect x="10" y="25" width="34" height="5" rx="2" fill="currentColor" opacity=".18"/>'
          + '<rect x="6" y="80" width="52" height="14" rx="4" fill="currentColor" opacity=".12"/><circle cx="32" cy="87" r="8" fill="' + HOT + '"/>' + shareGlyph(32, 87));
    }
    function pic2() {
      return phone('<rect x="7" y="38" width="50" height="56" rx="6" fill="currentColor" opacity=".10"/>'
        + '<rect x="11" y="44" width="42" height="10" rx="3" fill="currentColor" opacity=".18"/>'
        + '<rect x="11" y="58" width="42" height="12" rx="3" fill="' + HOT + '"/>'
        + '<rect x="15" y="60.5" width="7" height="7" rx="1.5" fill="none" stroke="#fff" stroke-width="1.5"/><path d="M18.5 62v4m-2-2h4" stroke="#fff" stroke-width="1.5" stroke-linecap="round"/>'
        + '<rect x="25" y="62.5" width="24" height="3" rx="1.5" fill="#fff"/>'
        + '<rect x="11" y="74" width="42" height="10" rx="3" fill="currentColor" opacity=".18"/>');
    }
    function pic3() {
      return phone('<rect x="8" y="14" width="13" height="4" rx="2" fill="currentColor" opacity=".3"/>'
        + '<rect x="38" y="11" width="20" height="11" rx="4" fill="' + HOT + '"/><text x="48" y="19.5" text-anchor="middle" font-size="7.5" font-weight="700" fill="#fff" font-family="system-ui,sans-serif">Add</text>'
        + '<rect x="22" y="32" width="20" height="20" rx="5" fill="#0054A8"/><text x="32" y="45.5" text-anchor="middle" font-size="8" font-weight="800" fill="#fff" font-family="system-ui,sans-serif">SH</text>'
        + '<rect x="14" y="58" width="36" height="4" rx="2" fill="currentColor" opacity=".25"/>');
    }
    function copyLink() {
      var v = location.origin + '/';
      var ok = function () { say(gw('copied')); var c = q('#pwaCopyLink'); if (c) c.textContent = gw('copied'); };
      try {
        if (navigator.clipboard && navigator.clipboard.writeText) { navigator.clipboard.writeText(v).then(ok).catch(function () { window.prompt('Link', v); }); return; }
      } catch (e) {}
      window.prompt('Link', v);
    }
    function showIOS2() {
      guideCss();
      var kind = iosKind();
      if (kind === 'other') {
        sheet(head()
          + '<div class="pwa-other"><b>🧭 ' + E(gw('oT')) + '</b>' + E(gw('oP')) + '</div>'
          + '<div class="pwa-actions"><button type="button" class="btn btn-orange" id="pwaCopyLink">' + E(gw('copy')) + '</button>'
          + '<button type="button" class="btn btn-ghost" id="pwaInstallNo">' + E(T('pwaGotIt')) + '</button></div>');
        var cb = q('#pwaCopyLink'); if (cb) cb.addEventListener('click', copyLink);
        beacon('install_prompt', { source: 'ios-other' });
        return;
      }
      var chrome = kind === 'chrome';
      sheet(head()
        + '<ol class="pwa-guide" aria-label="' + E(T('pwaInstallT')) + '">'
        + '<li>' + pic1(chrome) + '<span>' + E(gw(chrome ? 's1c' : 's1s')) + '</span></li>'
        + '<li>' + pic2() + '<span>' + E(gw('s2')) + '<small>' + E(gw('s2n')) + '</small></span></li>'
        + '<li>' + pic3() + '<span>' + E(gw('s3')) + '</span></li></ol>'
        + '<div class="pwa-actions"><button type="button" class="btn btn-blue" id="pwaInstallNo">' + E(T('pwaGotIt')) + '</button></div>');
    }
    /* app1 (A4): a computer gets a small "open on your phone" card in the footer (#pwaPhoneQr) - a QR of
       this site from the project's own QR helper (makeQR, 02-config.js). Never in the installed app,
       never on the staff door. */
    function phoneQr() {
      try {
        var box = q('#pwaPhoneQr');
        if (!box || !guideV2() || !isDesktop() || isStandalone() || onStaffDoor() || typeof makeQR !== 'function') return;
        makeQR(location.origin + '/', 132).then(function (src) {
          if (!src) return;
          box.innerHTML = '<img src="' + E(src) + '" width="104" height="104" alt="QR ' + E(location.host) + '">'
            + '<span><b>📱 ' + E(gw('qrT')) + '</b><small>' + E(gw('qrP')) + '</small><code>' + E(location.host) + '</code></span>';
          box.hidden = false;
        }).catch(function () {});
      } catch (e) {}
    }
    function shareIcon() {
      return '<svg viewBox="0 0 24 24" width="20" height="20" aria-hidden="true"><path fill="currentColor" d="M12 3l4 4h-3v8h-2V7H8l4-4zm-7 9h2v7h10v-7h2v9H5v-9z"/></svg>';
    }
    var showAny = function () { if (deferred) showAndroid(); else showIOS(); };
    // Not on top of the checkout: the automatic sheet waits for the home / My trips screen.
    var laterHome = function () {
      if (quiet() || shown) return;
      var h = location.hash || '#/';
      /* app1226: '#/' is the booking form - the sheet never opens over a form in use or a ticket just made (afterBooking has its own turn) */
      var otc = q('#otCard');
      var full = document.documentElement.classList.contains('ot-full') && q('#smartBook');   // the seat form, opened from the card
      if ((otc && otc.offsetParent && (window.SHG_IN_USE || otc.classList.contains('is-done'))) || (window.SHG_IN_USE && full && full.offsetParent) || q('#shgOb') || q('#shgPerm')) { setTimeout(laterHome, 20000); return; }
      if (h === '#/' || h === '#/my') showAny(); else setTimeout(laterHome, 15000);
    };
    window.addEventListener('beforeinstallprompt', function (e) {
      e.preventDefault(); deferred = e;
      menuSync();   // P2-1h: the menu's Install item works from now on, quiet or not
      if (quiet()) return;
      /* 20 Sep 2026 (brief P5): 25 s on the first visit, 6 s after that.
         31 Oct 2026: a customer's first visit waits for a booking instead
         (afterBooking below) - only staff keep the 25 s first-visit timer. */
      if (visits >= 2 || booked()) setTimeout(laterHome, 6000);
      else if (isStaff()) setTimeout(laterHome, 25000);
      else setTimeout(invite, 1500);   // 13 Nov 2026: a customer's first visit - the small strip, never the sheet
    });
    /* 13 Nov 2026 (owner: "install invitation on first visit with Continue in
       browser"): a customer's FIRST visit gets one small strip at the top of
       the home screen (over the brand bar, never over the booking card or
       the Book buttons at the bottom) - "Install" and "Continue in browser". It is not a
       dialog: nothing is covered or locked, the booking card stays usable
       under it, and it leaves by itself the moment the passenger touches the
       booking card or opens another screen. "Continue in browser" is
       remembered for 30 days like the sheet's "Not now". Never for staff,
       never on the staff door (S Hari Manage is a different app), never when
       installed, and only where the browser can actually install (Android /
       desktop prompt, or iOS Safari's Add to Home Screen steps). */
    function inviteGone() { var n = q('#pwaInvite'); if (n && n.parentNode) n.parentNode.removeChild(n); }
    function invite() {
      if (isStaff() || onStaffDoor() || quiet() || shown || q('#pwaInvite')) return;
      if (!deferred && !iosCan()) return;
      var h = location.hash || '#/';
      if (h !== '#/' && h !== '#') return;
      if (!q('#pwaInviteCss')) {
        var st = document.createElement('style'); st.id = 'pwaInviteCss';
        st.textContent = '#pwaInvite{position:fixed;left:8px;right:8px;top:calc(6px + env(safe-area-inset-top,0px));z-index:120;display:flex;align-items:center;gap:10px;'
          + 'padding:8px 10px;border-radius:14px;background:var(--surface,#fff);color:var(--ink,#16233C);border:1px solid var(--line-strong,#D5DCE8);box-shadow:0 6px 24px rgba(11,18,32,.18);font-size:14px;line-height:1.25;max-width:560px;margin:0 auto}'
          + '#pwaInvite img{border-radius:9px;flex:none}#pwaInvite b{flex:1;min-width:0;font-weight:600}'
          + '#pwaInvite button{min-height:44px;padding:0 12px;border-radius:10px;border:0;font:inherit;font-weight:600;cursor:pointer}'
          + '#pwaInviteGo{background:var(--royal,#0054A8);color:var(--on-royal,#fff)}#pwaInviteNo{background:transparent;color:var(--royal,#0054A8)}'
          + '#pwaInvite button:focus-visible{outline:2px solid var(--focus,#0054A8);outline-offset:2px}'
          + '@media (max-width:380px){#pwaInvite{flex-wrap:wrap}#pwaInvite b{flex-basis:calc(100% - 46px)}#pwaInvite button{flex:1}}';
        document.head.appendChild(st);
      }
      var n = document.createElement('div'); n.id = 'pwaInvite'; n.setAttribute('role', 'region'); n.setAttribute('aria-label', T('pwaInstallT'));
      n.innerHTML = '<img src="/assets/img/icon-192.png?v=20261226a" alt="" width="36" height="36"><b>' + E(T('pwaInstallT')) + '</b>'
        + '<button type="button" id="pwaInviteGo">' + E(T('pwaInstallBtn')) + '</button>'
        + '<button type="button" id="pwaInviteNo">' + E(T('pwaContinue')) + '</button>';
      document.body.appendChild(n);
      shown = true;   // the automatic sheet does not follow in the same visit
      beacon('install_prompt', { source: deferred ? 'android-strip' : 'ios-strip' });
      q('#pwaInviteNo').addEventListener('click', function () { refused(); inviteGone(); });
      q('#pwaInviteGo').addEventListener('click', function () {
        inviteGone();
        var p = deferred;
        if (!p) { shown = false; showIOS(true); return; }   // iOS: the Add to Home Screen steps (asked for)
        deferred = null; menuSync();
        try {
          p.prompt();   // the browser's own prompt, straight from this tap
          if (p.userChoice) p.userChoice.then(function (c) {
            beacon('install_prompt', { ok: !!(c && c.outcome === 'accepted') });
            if (!c || c.outcome !== 'accepted') refused();
          }).catch(function () {});
        } catch (e) {}
      });
      // Out of the way the moment a booking starts or another screen opens.
      [q('#smartBook'), q('#quick-ticket')].forEach(function (sb) {   // app1226: the one-tap card lives in #quick-ticket
        if (!sb) return;
        sb.addEventListener('input', inviteGone, { once: true }); sb.addEventListener('pointerdown', inviteGone, { once: true });
      });
      window.addEventListener('hashchange', function () { var x = location.hash || '#/'; if (x !== '#/' && x !== '#') inviteGone(); });
    }
    window.addEventListener('appinstalled', function () {
      lsDel(DKEY); lsDel(NKEY); hide(); say('✅ ' + T('pwaDone'));
      deferred = null; menuSync(true);
      beacon('install_prompt', { ok: true, source: 'installed' });
    });
    /* P2-1h (16 Nov 2026): the mobile menu's "Install app" item (#pwaInstallMenu,
       hidden in the markup). Shown only while this browser can really install
       (a held Android / desktop prompt, or iOS Safari's Add to Home Screen) and
       the app is not already open as an app; never on the staff door. A tap
       opens the sheet even after "Not now" - the passenger asked for it. */
    function menuSync(gone) {
      var m = q('#pwaInstallMenu'); if (!m) return;
      m.hidden = !!gone || onStaffDoor() || isStandalone() || !(deferred || (iosCan() && !isStandalone()));
    }
    function menuWire() {
      var m = q('#pwaInstallMenu'); if (!m || m.getAttribute('data-wired')) return;
      m.setAttribute('data-wired', '1');
      m.addEventListener('click', function (e) {
        e.preventDefault();   // href="#" must not send the passenger to the home screen
        var mm = q('#mobileMenu'), hb = q('#hamburger');
        if (mm) mm.classList.remove('open');
        if (hb) { hb.classList.remove('open'); hb.setAttribute('aria-expanded', 'false'); }
        api.show();
      });
      menuSync();
    }
    // iOS: a later visit (or staff after 25 s) — never on a customer's first paint.
    if (iosCan() && !isStandalone() && !quiet() && eligible()) {
      setTimeout(laterHome, (visits >= 2 || booked()) ? 6000 : 25000);
    } else if (iosCan() && !isStandalone() && !quiet()) {
      setTimeout(invite, 2500);   // 13 Nov 2026: iOS first visit - the small strip
    }
    /* After a completed booking: remember it (so the next visit may offer the
       sheet too) and, ~8 s after the ticket screen opens, offer it once - the
       passenger has their ticket, and "ticket offline on your phone" is the
       pitch. Never on a counter/agent sale: that screen belongs to a staff
       member selling to someone else. */
    function afterBooking() {
      if (isStaff()) return;
      lsSet(BKEY, String(Date.now()));
      if (afterBookingTimer || shown || quiet()) return;
      afterBookingTimer = setTimeout(function () {
        afterBookingTimer = 0;
        var h = location.hash || '#/';
        if (quiet() || shown) return;
        // 31 Oct 2026 (review): SmartBook's ticket sits on #/?ticket=<PNR> (27-smartbook showTicket).
        if (h.indexOf('#/ticket/') === 0 || h.indexOf('#/?ticket=') === 0 || h === '#/' || h === '#/my') showAny();
        else setTimeout(laterHome, 15000);
      }, 8000);
    }
    // A sale this browser just made lands on #/ticket/<PNR> with SHG_JUST_BOOKED set (07-checkout, 05-router).
    function watchTicket() {
      try {
        var h = location.hash || '';
        if (h.indexOf('#/ticket/') !== 0) return;
        var jb = window.SHG_JUST_BOOKED;
        var pnr = decodeURIComponent(h.slice(9).split(/[?&]/)[0] || '');
        if (jb && jb.pnr && String(jb.pnr) === pnr && (Date.now() - (+jb.at || 0)) < 10 * 60000) afterBooking();
      } catch (e) {}
    }
    window.addEventListener('hashchange', watchTicket);
    watchTicket();
    var api = {
      available: function () { return !!deferred || (iosCan() && !isStandalone()); },
      // Asked for (menu, alerts card): opens even inside the quiet period (P2-1h).
      show: function () { if (deferred) { shown = false; showAndroid(true); } else if (iosCan() && !isStandalone()) { shown = false; showIOS(true); } else say(T('pwaNotNow')); },
      afterBooking: afterBooking,
      hide: hide,
      /* app1 (A4): which install path this device gets ('android' | 'safari' | 'chrome' | 'other' | 'desktop' | '') */
      kind: function () { return deferred ? 'android' : (iosCan() ? (guideV2() ? iosKind() : 'safari') : (guideV2() && isDesktop() ? 'desktop' : '')); }
    };
    menuWire();
    phoneQr();
    return api;
  })();
  window.SHGInstall = SHGInstall;

  /* ================================================================
     2. WEB PUSH — subscribe this phone for delay alerts + reminders.
  ================================================================ */
  function b64uToBytes(s) {
    var pad = '='.repeat((4 - s.length % 4) % 4);
    var raw = atob((s + pad).replace(/-/g, '+').replace(/_/g, '/'));
    var out = new Uint8Array(raw.length);
    for (var i = 0; i < raw.length; i++) out[i] = raw.charCodeAt(i);
    return out;
  }
  var SHGPush = {
    KEY: 'shg:push',
    supported: function () {
      return 'serviceWorker' in navigator && 'PushManager' in window && 'Notification' in window
        && !!(BOOT.push && BOOT.push.on && BOOT.push.key) && location.protocol.indexOf('http') === 0;
    },
    reg: function () { return navigator.serviceWorker.ready; },
    current: function () { return this.reg().then(function (r) { return r.pushManager.getSubscription(); }); },
    state: function () {
      if (!this.supported()) return Promise.resolve('unsupported');
      if (Notification.permission === 'denied') return Promise.resolve('denied');
      return this.current().then(function (s) { return s ? 'on' : 'off'; }).catch(function () { return 'off'; });
    },
    remember: function (pnr) {
      var m = {}; try { m = JSON.parse(lsGet(this.KEY) || '{}'); } catch (e) {}
      m.on = true; m.at = Date.now(); m.pnrs = m.pnrs || [];
      if (pnr && m.pnrs.indexOf(pnr) < 0) m.pnrs.push(pnr);
      lsSet(this.KEY, JSON.stringify(m));
    },
    known: function (pnr) { try { var m = JSON.parse(lsGet(this.KEY) || '{}'); return !!(m.pnrs && m.pnrs.indexOf(pnr) >= 0); } catch (e) { return false; } },
    subscribe: function (pnr, k) {
      var self = this;
      if (!self.supported()) return Promise.reject(new Error('unsupported'));
      return Notification.requestPermission().then(function (perm) {
        if (perm !== 'granted') { var e = new Error('denied'); e.code = 'denied'; throw e; }
        return self.reg();
      }).then(function (reg) {
        return reg.pushManager.getSubscription().then(function (s) {
          return s || reg.pushManager.subscribe({ userVisibleOnly: true, applicationServerKey: b64uToBytes(BOOT.push.key) });
        });
      }).then(function (sub) {
        var body = { action: 'subscribe', subscription: sub.toJSON(), lang: lang() };
        if (pnr) body.pnr = pnr;
        if (k) body.k = k;
        return shgApi.post('/push.php', body).then(function () { self.remember(pnr); return sub; });
      });
    },
    unsubscribe: function () {
      var self = this;
      return self.current().then(function (sub) {
        if (!sub) return false;
        return shgApi.post('/push.php', { action: 'unsubscribe', endpoint: sub.endpoint }).catch(function () {})
          .then(function () { return sub.unsubscribe(); })
          .then(function () { lsDel(self.KEY); return true; });
      });
    },
    test: function () {
      return this.current().then(function (sub) {
        if (!sub) throw new Error('off');
        return shgApi.post('/push.php', { action: 'test', endpoint: sub.endpoint });
      });
    },
    /* Silent: permission already granted + subscription exists → make sure
       THIS ticket is tied to it (a passenger who allowed alerts on an earlier
       ticket should get this trip's delay too). */
    autoSync: function (b) {
      var self = this;
      if (!b || !b.id || !self.supported() || Notification.permission !== 'granted' || self.known(b.id)) return;
      self.current().then(function (sub) {
        if (!sub) return;
        return shgApi.post('/push.php', { action: 'subscribe', subscription: sub.toJSON(), pnr: b.id, lang: lang() })
          .then(function () { self.remember(b.id); });
      }).catch(function () {});
    },
    /* The card on the ticket screen. Rendered as HTML, then wire() binds. */
    card: function (b) {
      if (!b || (b.status !== 'confirmed' && b.status !== 'pending')) return '';
      // Server push off (no VAPID key): say nothing rather than blame the phone.
      if (!(BOOT.push && BOOT.push.on && BOOT.push.key)) return '';
      // iPhone Safari exposes no Notification until the app is installed: show the install hint.
      if (!('Notification' in window) && !(isIOS && !isStandalone())) return '';
      var now = Date.now();
      var dep = (typeof depTimestamp === 'function') ? depTimestamp(b) : 0;
      if (dep && dep < now - 6 * 3600000) return '';     // the trip is over
      return '<div class="push-card" id="pushCard" data-pnr="' + E(b.id) + '">'
        + '<div class="push-ico" aria-hidden="true">🔔</div>'
        + '<div class="push-txt"><b>' + E(T('pushT')) + '</b><small id="pushSub">' + E(T('pushP')) + '</small></div>'
        + '<div class="push-act"><button type="button" class="btn btn-blue btn-sm" id="pushBtn">' + E(T('pushOn')) + '</button></div>'
        + '</div>';
    },
    /* root (optional): the box the card was drawn in - the SmartBook ticket
       (27-smartbook.js, P2-2c) draws its own copy next to the classic view's. */
    wire: function (b, root) {
      var self = this, R = root || document, card = q('#pushCard', R); if (!card) return;
      var btn = q('#pushBtn', R), sub = q('#pushSub', R);
      var paint = function (st) {
        card.setAttribute('data-state', st);
        if (st === 'unsupported') {
          if (isIOS && !isStandalone()) { sub.textContent = T('pushIosHint'); btn.textContent = T('pwaInstallBtn'); btn.onclick = function () { SHGInstall.show(); }; }
          else { sub.textContent = T('pushUnsupported'); btn.style.display = 'none'; }
          return;
        }
        if (st === 'denied') { sub.textContent = T('pushDenied'); btn.style.display = 'none'; return; }
        if (st === 'on') {
          sub.textContent = T('pushOnDone'); btn.textContent = T('pushTest'); btn.className = 'btn btn-ghost btn-sm';
          btn.onclick = function () {
            btn.disabled = true;
            self.test().then(function (r) { say(r && r.sent ? '✅ ' + T('pushTestSent') : '⚠️ ' + ((r && r.error) || T('pushTestFail'))); })
              .catch(function (e) { say('⚠️ ' + (e && e.message || T('pushTestFail'))); })
              .then(function () { btn.disabled = false; });
          };
          var off = q('#pushOffBtn', R);
          if (!off) {
            off = document.createElement('button'); off.type = 'button'; off.id = 'pushOffBtn'; off.className = 'btn btn-ghost btn-sm';
            off.textContent = T('pushOff'); btn.parentNode.appendChild(off);
            off.onclick = function () { self.unsubscribe().then(function () { off.remove(); paint('off'); say(T('pushOffDone')); }).catch(function () {}); };
          }
          return;
        }
        sub.textContent = T('pushP'); btn.textContent = T('pushOn'); btn.className = 'btn btn-blue btn-sm'; btn.style.display = '';
        btn.onclick = function () {
          btn.disabled = true; btn.textContent = '…';
          self.subscribe(b.id).then(function () { say('✅ ' + T('pushOnDone')); paint('on'); })
            .catch(function (e) {
              if (e && e.code === 'denied') paint('denied');
              else { say('⚠️ ' + ((e && e.message) || T('pushTestFail'))); paint('off'); }
            })
            .then(function () { btn.disabled = false; });
        };
      };
      self.state().then(paint);
      if ('Notification' in window && Notification.permission === 'granted') self.autoSync(b);
    }
  };
  window.SHGPush = SHGPush;

  // The worker asks the page to open a ticket after a notification tap.
  if ('serviceWorker' in navigator) {
    navigator.serviceWorker.addEventListener('message', function (e) {
      var d = e && e.data || {};
      if (d.type === 'shg-open' && typeof d.url === 'string') {
        try { var u = new URL(d.url, location.href); if (u.origin === location.origin) location.href = u.href; } catch (err) {}
      }
    });
  }

  /* ================================================================
     3. BORDER CROSSING PREP — auto-opens 24 h before an India → Nepal
     departure (border_card_hours setting), stays until the trip ends.
  ================================================================ */
  var SHGBorder = {
    hours: function () { var h = parseInt(settings().border_card_hours, 10); return (h > 0 && h < 240) ? h : 24; },
    route: function (b) { return (typeof routeById === 'function' && routeById(b.routeId)) || {}; },
    toNepal: function (b) {
      var r = this.route(b);
      if (typeof isNepalPoint === 'function' && r.to && isNepalPoint(r.to)) return true;
      return /rupaidiha|nepalgunj|jamunaha/i.test(String(b.drop || '') + ' ' + String(r.to || ''));
    },
    phase: function (b) {
      var dep = (typeof depTimestamp === 'function') ? depTimestamp(b) : 0;
      if (!dep) return { show: false };
      var hrs = (dep - Date.now()) / 3600000;
      if (hrs < -40) return { show: false };                        // arrived long ago
      return { show: true, open: hrs <= this.hours(), hrs: hrs };
    },
    checklist: function (b) {
      var items = (typeof CONFIG !== 'undefined' && CONFIG.booking && CONFIG.booking.checklist) || [];
      var stored = {}; try { stored = JSON.parse(lsGet('bc:chk:' + b.id) || '{}'); } catch (e) {}
      return items.map(function (it, i) {
        return '<li><label><input type="checkbox" data-bc="' + i + '"' + (stored[i] ? ' checked' : '') + '><span' + (stored[i] ? ' class="done"' : '') + '>' + E(it) + '</span></label></li>';
      }).join('');
    },
    card: function (b) {
      if (!b || b.status !== 'confirmed' || !this.toNepal(b)) return '';
      var ph = this.phase(b); if (!ph.show) return '';
      var peg = (typeof CONFIG !== 'undefined' && CONFIG.nprPerInr) || 1.6;
      var when = ph.hrs > 0 ? TF('bcIn', { h: Math.max(1, Math.round(ph.hrs)) }) : T('bcSoon');
      var office = (typeof S === 'function' && S().phone) || '+91 91048 01507';
      return '<details class="border-card" id="borderCard" data-pnr="' + E(b.id) + '"' + (ph.open ? ' open' : '') + '>'
        + '<summary><span class="bc-ico">🛂</span><span class="bc-ttl"><b>' + E(T('bcT')) + '</b><small>' + E(T('bcSub')) + ' · ' + E(when) + '</small></span><span class="bc-chev" aria-hidden="true">⌄</span></summary>'
        + '<div class="bc-body">'
        + '<section><h4>📄 ' + E(T('bcDocsT')) + '</h4><ul class="bc-list"><li>🇮🇳 ' + E(T('bcDocIn')) + '</li><li>🇳🇵 ' + E(T('bcDocNp')) + '</li><li>👶 ' + E(T('bcDocKid')) + '</li><li>✅ ' + E(T('bcNoVisa')) + '</li></ul></section>'
        + '<section><h4>🧳 ' + E(T('bcChkT')) + '</h4><ul class="bc-check" id="bcCheck">' + this.checklist(b) + '</ul></section>'
        + '<section><h4>💱 ' + E(T('bcMoneyT')) + '</h4><div class="bc-fx" id="bcFx"><b>' + E(T('bcPeg').replace('{npr}', Number(peg).toFixed(2)).replace('1.60', Number(peg).toFixed(2))) + '</b><small id="bcFxLive">' + E(T('bcFxChecking')) + '</small></div><p class="bc-warn">⚠️ ' + E(T('bcNotes')) + '</p></section>'
        + '<section><h4>🛃 ' + E(T('bcCustomsT')) + '</h4><ul class="bc-list"><li>' + E(T('bcCustoms1')) + '</li><li>' + E(T('bcCustoms2')) + '</li></ul></section>'
        + '<section><h4>🚌 ' + E(T('bcCrossT')) + '</h4><ul class="bc-list"><li>' + E(T('bcCross1')) + '</li><li>' + E(T('bcCross2')) + '</li></ul></section>'
        + '<section><h4>🆘 ' + E(T('bcSosT')) + '</h4><p>' + E(T('bcSos')) + ' · <a href="tel:' + E((typeof digits === 'function') ? digits(office) : office) + '">' + E(office) + '</a></p></section>'
        + '<div class="bc-actions"><button type="button" class="btn btn-blue btn-sm" id="bcPrint">🖨️ ' + E(T('bcPrint')) + '</button>'
        + '<a class="btn btn-ghost btn-sm" href="/navigate.html">🗺️ ' + E(T('bcMap')) + '</a>'
        + '<a class="btn btn-wa btn-sm" id="bcShare" target="_blank" rel="noopener" href="#">💬 ' + E(T('bcShare')) + '</a></div>'
        + '</div></details>';
    },
    wire: function (b) {
      var card = q('#borderCard'); if (!card) return;
      var self = this;
      card.querySelectorAll('input[data-bc]').forEach(function (cb) {
        cb.addEventListener('change', function () {
          var s = {}; try { s = JSON.parse(lsGet('bc:chk:' + b.id) || '{}'); } catch (e) {}
          if (cb.checked) s[cb.getAttribute('data-bc')] = true; else delete s[cb.getAttribute('data-bc')];
          lsSet('bc:chk:' + b.id, JSON.stringify(s));
          var sp = cb.nextElementSibling; if (sp) sp.classList.toggle('done', cb.checked);
        });
      });
      var pr = q('#bcPrint');
      if (pr) pr.addEventListener('click', function () {
        card.open = true;
        document.body.classList.add('print-border');
        var done = function () { document.body.classList.remove('print-border'); window.removeEventListener('afterprint', done); };
        window.addEventListener('afterprint', done);
        setTimeout(function () { try { window.print(); } catch (e) {} setTimeout(done, 1500); }, 60);
      });
      var sh = q('#bcShare');
      if (sh) {
        var r = self.route(b);
        var txt = '🛂 ' + T('bcT') + ' — ' + b.id + '\n' + (r.from || '') + ' → ' + (r.to || '') + ' · ' + (b.date || '') + '\n'
          + '• ' + T('bcDocIn') + '\n• ' + T('bcDocNp') + '\n• ' + T('bcNotes') + '\n• ' + T('bcCross1') + '\n' + location.origin + '/#/ticket/' + b.id;
        sh.href = 'https://wa.me/?text=' + encodeURIComponent(txt);
      }
      self.liveRate();
      /* tk3: the check-list stands under the ticket now - the 🛂 chip in My Bookings still opens ON it. Three times: the parts
         above get their real height when they come near. */
      if (this.goTo === b.id && Date.now() - this.goAt < 5000) {
        card.open = true;
        var show = function () { var c = q('#borderCard'); if (c) c.scrollIntoView({ block: 'start', behavior: 'instant' }); };
        setTimeout(show, 60); setTimeout(show, 450); setTimeout(show, 1100);
      }
    },
    /* INR→NPR is a fixed peg (1.60); the live check only confirms it. Best
       effort, 5 s cap, and the card is complete without it. */
    liveRate: function () {
      var el = q('#bcFxLive'); if (!el || !window.fetch || !navigator.onLine) { if (el) el.textContent = ''; return; }
      var ctl = (typeof AbortController === 'function') ? new AbortController() : null;
      var tm = ctl ? setTimeout(function () { ctl.abort(); }, 5000) : null;
      fetch('https://open.er-api.com/v6/latest/INR', { signal: ctl ? ctl.signal : undefined, mode: 'cors' })
        .then(function (r) { return r.ok ? r.json() : null; })
        .then(function (j) {
          var npr = j && j.rates && Number(j.rates.NPR);
          el.textContent = (npr && npr > 1 && npr < 3) ? TF('bcLive', { r: npr.toFixed(3) }) : '';
        })
        .catch(function () { el.textContent = ''; })
        .then(function () { if (tm) clearTimeout(tm); });
    },
    badge: function (b) {
      if (!b || b.status !== 'confirmed' || !this.toNepal(b)) return '';
      var ph = this.phase(b);
      return (ph.show && ph.open) ? '<a class="chip bc-badge" data-bcgo="' + E(b.id) + '" href="#/ticket/' + E(b.id) + '">🛂 ' + E(T('bcBadge')) + '</a>' : '';
    }
  };
  window.SHGBorder = SHGBorder;
  document.addEventListener('click', function (e) {
    var a = e.target && e.target.closest ? e.target.closest('[data-bcgo]') : null;
    if (a) { SHGBorder.goTo = a.getAttribute('data-bcgo'); SHGBorder.goAt = Date.now(); }
  });

  /* ================================================================
     4. SPLIT-PAY — a pending online booking for 2+ passengers can be
     paid by each friend through their own UPI link. One ticket, one
     total; the office confirms once the full fare has arrived.
  ================================================================ */
  var SHGSplit = {
    enabled: function () { var v = settings().split_pay_enabled; return !(v === false || v === 0 || v === '0'); },
    eligible: function (b) {
      if (!b || b.status !== 'pending' || !this.enabled()) return false;
      if (b.codFlag || (b.payment && b.payment.method === 'cod')) return false;
      return ((b.seats || []).length > 1) && (b.total || 0) > 0;
    },
    button: function (b) {
      return this.eligible(b) ? '<button type="button" class="btn btn-ghost" id="splitBtn" data-pnr="' + E(b.id) + '">🤝 ' + E(T('spBtn')) + '</button>' : '';
    },
    wire: function (b) {
      var self = this, btn = q('#splitBtn'); if (!btn) return;
      btn.addEventListener('click', function () { self.open(b); });
    },
    open: function (b) {
      var self = this;
      if (typeof openModal !== 'function') return;
      openModal('<h3 class="m-title">🤝 ' + E(T('spT')) + '</h3><p class="m-sub" id="spSub">' + E(T('spLoading')) + '</p><div id="spBody" class="sp-body"></div>'
        + '<div class="m-actions"><button type="button" class="btn btn-ghost" id="spRefresh">🔄 ' + E(T('spRefresh')) + '</button><button type="button" class="btn btn-blue" id="spClose">' + E(T('spOk')) + '</button></div>');
      var close = q('#spClose'); if (close) close.onclick = function () { closeModal(); };
      var rf = q('#spRefresh'); if (rf) rf.onclick = function () { self.load(b); };
      self.load(b);
    },
    load: function (b) {
      var self = this, body = q('#spBody'), sub = q('#spSub'); if (!body) return;
      shgApi.post('/split-pay.php', { action: 'plan', pnr: b.id, phone: (b.contact && b.contact.phone) || '' })
        .then(function (d) {
          var n = (d.shares || []).length, done = (d.shares || []).filter(function (s) { return s.status !== 'open'; }).length;
          if (sub) sub.textContent = TF('spP', { n: n, a: (typeof inr === 'function') ? inr(d.perHead) : '₹' + d.perHead });
          body.innerHTML = '<div class="sp-progress"><i style="width:' + (n ? Math.round(done * 100 / n) : 0) + '%"></i></div>'
            + '<small class="sp-count">' + E(TF('spProgress', { done: done, n: n })) + '</small>'
            + (d.shares || []).map(function (s) {
                var amt = (typeof inr === 'function') ? inr(s.amount) : '₹' + s.amount;
                var msg = TF('spMsg', { pnr: b.id, a: amt, link: s.link });
                var st = s.status === 'open'
                  ? '<span class="sp-st open">' + E(T('spOpen')) + '</span>'
                  : '<span class="sp-st done">✓ ' + E(TF('spClaimed', { name: s.payerName || '—' })) + (s.utr ? ' · ' + E(s.utr) : '') + '</span>';
                return '<div class="sp-row"><div class="sp-main"><b>' + E(TF('spShare', { n: s.n })) + '</b><span class="sp-amt">' + E(amt) + '</span>' + st + '</div>'
                  + '<div class="sp-btns"><a class="btn btn-wa btn-sm" target="_blank" rel="noopener" href="https://wa.me/?text=' + encodeURIComponent(msg) + '">💬 ' + E(T('spWa')) + '</a>'
                  + '<button type="button" class="btn btn-ghost btn-sm" data-copy="' + E(s.link) + '">📋 ' + E(T('spCopy')) + '</button></div></div>';
              }).join('')
            + '<p class="sp-note">ℹ️ ' + E(T('spNote')) + '</p>';
          body.querySelectorAll('[data-copy]').forEach(function (bt) {
            bt.addEventListener('click', function () {
              var v = bt.getAttribute('data-copy');
              var ok = function () { say('✅ ' + T('spCopied')); };
              if (navigator.clipboard && navigator.clipboard.writeText) navigator.clipboard.writeText(v).then(ok).catch(function () { window.prompt('Link', v); });
              else window.prompt('Link', v);
            });
          });
        })
        .catch(function (e) {
          if (sub) sub.textContent = '';
          body.innerHTML = '<p class="sp-note">⚠️ ' + E((e && e.message) || 'Could not load') + '</p>';
        });
    }
  };
  window.SHGSplit = SHGSplit;

  /* ================================================================
     5. OCCUPANCY CHART — seat fill for the next 7 days of a direction.
     Pure CSS bars (no chart library): green < 50 %, amber 50–80 %,
     red > 80 %. Tapping a day re-runs the search for that date.
  ================================================================ */
  var OccChart = {
    _cache: {},
    render: function (host, from, to, date) {
      if (!host || !from || !to) return;
      var self = this, key = from + '|' + to;
      var hit = self._cache[key];
      var paintNow = function (d) { self.paint(host, d, date); };
      if (hit && (Date.now() - hit.at) < 120000) { paintNow(hit.data); return; }
      host.innerHTML = '<div class="occ-card occ-loading"><small>' + E(T('occLoad')) + '</small></div>';
      var start = (typeof todayISO === 'function') ? todayISO() : new Date().toISOString().slice(0, 10);
      shgApi.get('/occupancy.php?from=' + encodeURIComponent(from) + '&to=' + encodeURIComponent(to) + '&start=' + encodeURIComponent(start) + '&days=7')
        .then(function (d) { self._cache[key] = { at: Date.now(), data: d }; paintNow(d); })
        .catch(function () { host.innerHTML = ''; });
    },
    paint: function (host, d, selected) {
      var days = (d && d.days) || [];
      if (!days.length) { host.innerHTML = ''; return; }
      var loc = lang() === 'hi' ? 'hi-IN' : (lang() === 'ne' ? 'ne-NP' : 'en-IN');
      var bars = days.map(function (x) {
        var dt = new Date(x.date + 'T00:00:00');
        var wd = '', dn = '';
        try { wd = dt.toLocaleDateString(loc, { weekday: 'short' }); dn = dt.toLocaleDateString(loc, { day: 'numeric' }); } catch (e) { wd = x.date.slice(5); }
        var cls = x.off ? 'off' : (x.soldOut ? 'full' : (x.pct >= 80 ? 'high' : (x.pct >= 50 ? 'mid' : 'low')));
        var lbl = x.off ? T('occOff') : (x.soldOut ? T('occFull') : x.pct + '%');
        var h = x.off ? 6 : Math.max(6, Math.min(100, x.soldOut ? 100 : x.pct));
        return '<button type="button" class="occ-bar ' + cls + (x.date === selected ? ' on' : '') + '" data-iso="' + E(x.date) + '"' + (x.off || x.soldOut ? ' disabled' : '') + ' aria-label="' + E(x.date + ' ' + lbl) + '">'
          + '<span class="occ-day">' + E(wd) + '</span><span class="occ-num">' + E(dn) + '</span><span class="occ-meter"><i style="width:' + h + '%"></i></span><span class="occ-pct">' + E(lbl) + '</span></button>';
      }).join('');
      /* No .reveal here: observeReveals() has already run by the time this
         async card lands, so a reveal class would leave it at opacity 0. */
      host.innerHTML = '<div class="occ-card"><div class="occ-head"><b>📊 ' + E(T('occT')) + '</b><small>' + E(T('occP')) + '</small></div>'
        + '<div class="occ-bars">' + bars + '</div>'
        + '<div class="occ-legend"><span class="low">' + E(T('occLow')) + '</span><span class="mid">' + E(T('occMid')) + '</span><span class="high">' + E(T('occHigh')) + '</span></div></div>';
      host.querySelectorAll('.occ-bar:not([disabled])').forEach(function (bt) {
        bt.addEventListener('click', function () {
          var iso = bt.getAttribute('data-iso');
          if (!iso || typeof Flow === 'undefined') return;
          Flow.date = iso;
          var di = q('#dateInput'); if (di) di.value = iso;
          if (typeof markDateChip === 'function') { try { markDateChip(); } catch (e) {} }
          host.querySelectorAll('.occ-bar').forEach(function (o) { o.classList.toggle('on', o === bt); });
          if (typeof SrvCatalog !== 'undefined' && typeof renderResults === 'function') {
            SrvCatalog.load(d.from, d.to, iso).then(function () { if (location.hash === '#/results') renderResults(true); });
            renderResults(true);
          }
          beacon('search', { date_offset: iso, source: 'occupancy' });
        });
      });
    }
  };
  window.OccChart = OccChart;

  /* 22 Oct 2026: the route guide (SHGRoute) lived in the old #/nav map's sheet,
     which is gone - SHARI NAV (/navigate.html) draws the S Hari route and stops. */

  /* A #/ticket/ link can paint before this file has run (fast cache): paint
     that ticket once more so the border card and alerts card appear. */
  try {
    var h0 = location.hash || '';
    if (h0.indexOf('#/ticket/') === 0 && q('#ticketCard') && !q('#pushCard') && !q('#borderCard') && typeof renderStatus === 'function') {
      renderStatus(decodeURIComponent(h0.split('/')[2] || ''));
    }
  } catch (e) {}
})();

/* =====================================================================
 *  ContactDial (24 Sep 2026) — the office one tap away on every screen.
 *  Call · WhatsApp · Sahayak chat · "call me back" (an enquiry the office
 *  sees in its inbox). Numbers come from SHG_BOOT.contact, so the desk can
 *  change them in Settings without a deploy. Every hook is optional: a
 *  page without the markup simply has no dial.
 * ===================================================================== */
(function ContactDial() {
  var fab = document.getElementById('ctFab'), sheet = document.getElementById('ctSheet');
  if (!fab || !sheet) return;
  var boot = window.SHG_BOOT || {}, contact = boot.contact || {};
  /* Integration 24 Sep 2026: one contact button, never two. The dial is
     OFF until Admin -> Settings contact_dial_on; ON, it replaces the
     WhatsApp FAB (the dial carries WhatsApp too) in the same spot. */
  var on = (boot.settings || {}).contact_dial_on;
  if (!(on === true || on === 1 || on === '1')) return;
  fab.hidden = false;
  var waFab = document.getElementById('waFab'); if (waFab) waFab.hidden = true;
  /* sj0 (2 Dec 2026): the WhatsApp help row goes to the Director (fact ceo.wa) first. */
  var ceoWa = ''; try { ceoWa = String((typeof fact === 'function' && fact('ceo.wa', '')) || ''); } catch (e) { ceoWa = ''; }
  var phone = String(contact.phone || '').trim(), wa = String(ceoWa || contact.wa || '').replace(/\D/g, '');
  try { if (typeof t === 'function') fab.setAttribute('aria-label', t('ctFabLbl')); } catch (e) {}
  var callA = document.getElementById('ctCall'), waA = document.getElementById('ctWa');
  if (callA) { if (phone) callA.href = 'tel:' + phone.replace(/[^0-9+]/g, ''); else callA.hidden = true; }
  if (waA) {
    if (wa) {
      var hello = (typeof t === 'function') ? t('ctWaHello') : 'Namaste, S Hari Global. ';
      waA.href = 'https://wa.me/' + wa + '?text=' + encodeURIComponent(hello);
    } else { waA.hidden = true; }
  }
  function open() {
    sheet.hidden = false; fab.setAttribute('aria-expanded', 'true');
    var f = document.getElementById('ctCbForm'); if (f) f.hidden = true;
    /* through the one haptics switch (19-premium.js), never a raw buzz */
    try { if (window.SHGFeel) window.SHGFeel.buzz('tap'); } catch (e) {}
    var x = document.getElementById('ctClose'); if (x) x.focus();
  }
  function close() { sheet.hidden = true; fab.setAttribute('aria-expanded', 'false'); fab.focus(); }
  fab.addEventListener('click', function () { sheet.hidden ? open() : close(); });
  var closeBtn = document.getElementById('ctClose'); if (closeBtn) closeBtn.addEventListener('click', close);
  sheet.addEventListener('click', function (e) { if (e.target === sheet) close(); });
  document.addEventListener('keydown', function (e) { if (e.key === 'Escape' && !sheet.hidden) close(); });

  var chat = document.getElementById('ctChat');
  if (chat) chat.addEventListener('click', function () {
    close();
    var ai = document.getElementById('aiFab'); if (ai) ai.click();
  });

  var cbOpen = document.getElementById('ctCbOpen'), form = document.getElementById('ctCbForm');
  if (cbOpen && form) {
    cbOpen.addEventListener('click', function () {
      form.hidden = !form.hidden;
      if (!form.hidden) {
        var u = boot.user || {};
        var n = document.getElementById('ctCbName'), p = document.getElementById('ctCbPhone');
        if (n && !n.value && u.name) n.value = u.name;
        if (p && !p.value && u.phone) p.value = u.phone;
        (n && !n.value ? n : p).focus();
      }
    });
    form.addEventListener('submit', function (e) {
      e.preventDefault();
      var msg = document.getElementById('ctCbMsg'), btn = document.getElementById('ctCbSend');
      var name = (document.getElementById('ctCbName').value || '').trim();
      var ph = (document.getElementById('ctCbPhone').value || '').replace(/\D/g, '');
      if (name.length < 2 || ph.length < 10) { msg.className = 'ct-note bad'; msg.textContent = (typeof t === 'function') ? t('ctCbNeed') : 'Enter your name and mobile number.'; return; }
      btn.disabled = true; msg.className = 'ct-note'; msg.textContent = '…';
      var body = { name: name, phone: ph, source: 'callback', note: 'Call me back · ' + (location.hash || '#/'), seats: 1 };
      var send = (typeof shgApi !== 'undefined' && shgApi.post)
        ? shgApi.post('/enquiry.php', body)
        : fetch('/api/enquiry.php', { method: 'POST', headers: { 'Content-Type': 'application/json' }, body: JSON.stringify(body) }).then(function (r) { return r.json(); }).then(function (j) { if (!j.ok) throw new Error(j.error || ''); return j; });
      send.then(function (d) {
        msg.className = 'ct-note ok'; msg.textContent = (typeof t === 'function') ? t('ctCbOk') : 'Done — the office will call you back.';
        /* 5 Oct 2026 — a call-me-back is a Help Desk ticket too: show its number */
        var tk = d && (d.ticket || (d.data && d.data.ticket));
        if (tk && tk.ref) msg.textContent += ' · ' + String(tk.ref).replace(/[^A-Z0-9-]/gi, '');
        try { if (typeof toast === 'function') toast('✅ ' + msg.textContent); } catch (e2) {}
        setTimeout(close, tk && tk.ref ? 5200 : 2200);
      }).catch(function () {
        msg.className = 'ct-note bad'; msg.textContent = (typeof t === 'function') ? t('ctCbFail') : 'Could not send — please call the office.';
      }).then(function () { btn.disabled = false; });
    });
  }
})();
