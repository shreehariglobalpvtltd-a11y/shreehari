/* assets/vcard/vcard.js — vc1 (4 Dec 2026): S Hari visiting cards, 10 templates, canvas → PNG.
 * Page: admin/visiting-cards.php (window.SHG_VC). Card = 1050×600 px (3.5×2 in at 300 dpi).
 * FRONT: logo, the person (photo, name, designation, code), mobile, WhatsApp, office, website + WhatsApp QR.
 * BACK : S Hari office numbers + the four buses' numbers + website QR + address. */
(function () {
  'use strict';
  var B = window.SHG_VC;
  if (!B) { return; }
  var W = 1050, H = 600;
  var FL = '"FX Latin", Poppins, "Segoe UI", Arial, sans-serif';
  var FD = '"FX Deva", "Noto Sans Devanagari", "Nirmala UI", ' + FL;
  var FS = '"VC Cinzel", Cinzel, Georgia, "Times New Roman", serif';
  var CO = B.company || {};
  var $ = function (id) { return document.getElementById(id); };

  /* ---------------- loaders ---------------- */
  var fontsReady = (document.fonts && document.fonts.load) ? Promise.all([
    document.fonts.load('700 40px "FX Latin"'), document.fonts.load('600 24px "FX Latin"'), document.fonts.load('400 20px "FX Latin"'),
    document.fonts.load('700 30px "FX Deva"'), document.fonts.load('700 40px "VC Cinzel"')
  ]).catch(function () {}) : Promise.resolve();
  var imgCache = {};
  function loadImg(url) {
    if (!url) { return Promise.resolve(null); }
    if (!imgCache[url]) {
      imgCache[url] = new Promise(function (res) {
        var im = new Image();
        im.onload = function () { res(im); };
        im.onerror = function () { res(null); };
        im.src = url;
      });
    }
    return imgCache[url];
  }
  var qrCache = {};
  function loadQr(text) {
    if (!text) { return Promise.resolve(null); }
    if (!qrCache[text]) {
      qrCache[text] = fetch(location.pathname + '?qr=' + encodeURIComponent(text), { credentials: 'same-origin' })
        .then(function (r) { return r.json(); })
        .then(function (j) { return j && j.ok ? j.m : null; })
        .catch(function () { delete qrCache[text]; return null; });
    }
    return qrCache[text];
  }

  /* ---------------- drawing helpers ---------------- */
  function rr(c, x, y, w, h, r) {
    r = Math.min(r, w / 2, h / 2);
    c.beginPath();
    c.moveTo(x + r, y); c.lineTo(x + w - r, y); c.quadraticCurveTo(x + w, y, x + w, y + r);
    c.lineTo(x + w, y + h - r); c.quadraticCurveTo(x + w, y + h, x + w - r, y + h);
    c.lineTo(x + r, y + h); c.quadraticCurveTo(x, y + h, x, y + h - r);
    c.lineTo(x, y + r); c.quadraticCurveTo(x, y, x + r, y); c.closePath();
  }
  function font(c, w, s, f) { c.font = w + ' ' + s + 'px ' + (f || FL); }
  /** Text that shrinks to fit maxW (down to min px), then ends in "…". Returns the width drawn. */
  function txt(c, t, x, y, maxW, size, weight, color, fam, align, min) {
    t = String(t == null ? '' : t);
    if (!t) { return 0; }
    min = min || Math.round(size * 0.62);
    var s = size;
    font(c, weight, s, fam);
    while (s > min && c.measureText(t).width > maxW) { s -= 1; font(c, weight, s, fam); }
    if (c.measureText(t).width > maxW) {
      while (t.length > 1 && c.measureText(t + '…').width > maxW) { t = t.slice(0, -1); }
      t += '…';
    }
    c.fillStyle = color;
    c.textAlign = align || 'left';
    c.textBaseline = 'alphabetic';
    c.fillText(t, x, y);
    return c.measureText(t).width;
  }
  function hasDeva(t) { return /[ऀ-ॿ]/.test(t || ''); }
  function initials(n) {
    var p = String(n || '?').replace(/\([^)]*\)/g, ' ').replace(/[^\p{L}\s]/gu, ' ').trim().split(/\s+/);
    return ((p[0] || '?').charAt(0) + (p.length > 1 ? p[p.length - 1].charAt(0) : '')).toUpperCase();
  }
  function photoCircle(c, d, cx, cy, r, ring, ring2, fallBg, fallInk) {
    c.save();
    if (ring2) { c.beginPath(); c.arc(cx, cy, r + 14, 0, Math.PI * 2); c.fillStyle = ring2; c.fill(); }
    c.beginPath(); c.arc(cx, cy, r + 7, 0, Math.PI * 2); c.fillStyle = ring; c.fill();
    c.beginPath(); c.arc(cx, cy, r, 0, Math.PI * 2); c.closePath(); c.clip();
    drawPhoto(c, d, cx - r, cy - r, r * 2, r * 2, fallBg, fallInk);
    c.restore();
  }
  function photoRect(c, d, x, y, w, h, rad, ring, fallBg, fallInk) {
    c.save();
    rr(c, x - 6, y - 6, w + 12, h + 12, rad + 4); c.fillStyle = ring; c.fill();
    rr(c, x, y, w, h, rad); c.clip();
    drawPhoto(c, d, x, y, w, h, fallBg, fallInk);
    c.restore();
  }
  function drawPhoto(c, d, x, y, w, h, fallBg, fallInk) {
    var im = d.photoImg;
    if (im) {
      var z = d.zoom || 1;
      var sc = Math.max(w / im.width, h / im.height) * z;
      var iw = im.width * sc, ih = im.height * sc;
      c.drawImage(im, x + (w - iw) / 2, y + (h - ih) * 0.35, iw, ih);   // faces sit in the top third
    } else {
      c.fillStyle = fallBg; c.fillRect(x, y, w, h);
      txt(c, initials(d.name), x + w / 2, y + h / 2 + Math.min(w, h) * 0.14, w * 0.8, Math.round(Math.min(w, h) * 0.38), '700', fallInk, FL, 'center');
    }
  }
  function qr(c, rows, x, y, size, fg, bg, pad) {
    pad = pad == null ? 10 : pad;
    rr(c, x - pad, y - pad, size + pad * 2, size + pad * 2, 12); c.fillStyle = bg; c.fill();
    if (!rows) { return; }
    var n = rows.length, m = size / n;
    c.fillStyle = fg;
    for (var i = 0; i < n; i++) {
      for (var j = 0; j < n; j++) {
        if (rows[i].charAt(j) === '1') { c.fillRect(x + j * m, y + i * m, m + 0.4, m + 0.4); }
      }
    }
  }
  /* small line icons inside a filled circle */
  function icon(c, kind, cx, cy, r, bg, fg) {
    c.save();
    c.beginPath(); c.arc(cx, cy, r, 0, Math.PI * 2); c.fillStyle = bg; c.fill();
    c.strokeStyle = fg; c.fillStyle = fg; c.lineWidth = Math.max(2, r * 0.13); c.lineCap = 'round'; c.lineJoin = 'round';
    var s = r * 0.55;
    if (kind === 'phone') {
      rr(c, cx - s * 0.5, cy - s * 0.9, s, s * 1.8, s * 0.2); c.stroke();
      c.beginPath(); c.moveTo(cx - s * 0.15, cy + s * 0.62); c.lineTo(cx + s * 0.15, cy + s * 0.62); c.stroke();
    } else if (kind === 'wa') {
      c.beginPath(); c.arc(cx, cy - s * 0.05, s * 0.85, 0.75 * Math.PI, 2.6 * Math.PI); c.stroke();
      c.beginPath(); c.moveTo(cx - s * 0.62, cy + s * 0.52); c.lineTo(cx - s * 0.9, cy + s * 0.95); c.lineTo(cx - s * 0.25, cy + s * 0.78); c.stroke();
      c.beginPath(); c.arc(cx - s * 0.3, cy - s * 0.05, s * 0.1, 0, Math.PI * 2); c.arc(cx, cy - s * 0.05, s * 0.1, 0, Math.PI * 2); c.fill();
      c.beginPath(); c.arc(cx + s * 0.3, cy - s * 0.05, s * 0.1, 0, Math.PI * 2); c.fill();
    } else if (kind === 'web') {
      c.beginPath(); c.arc(cx, cy, s * 0.9, 0, Math.PI * 2); c.stroke();
      c.beginPath(); c.ellipse(cx, cy, s * 0.4, s * 0.9, 0, 0, Math.PI * 2); c.stroke();
      c.beginPath(); c.moveTo(cx - s * 0.9, cy); c.lineTo(cx + s * 0.9, cy); c.stroke();
    } else if (kind === 'pin') {
      c.beginPath(); c.arc(cx, cy - s * 0.25, s * 0.6, Math.PI * 0.85, Math.PI * 2.15); c.lineTo(cx, cy + s * 0.95); c.closePath(); c.stroke();
      c.beginPath(); c.arc(cx, cy - s * 0.25, s * 0.2, 0, Math.PI * 2); c.fill();
    } else if (kind === 'bus') {
      rr(c, cx - s * 0.75, cy - s * 0.8, s * 1.5, s * 1.35, s * 0.25); c.stroke();
      c.beginPath(); c.moveTo(cx - s * 0.75, cy + s * 0.05); c.lineTo(cx + s * 0.75, cy + s * 0.05); c.stroke();
      c.beginPath(); c.arc(cx - s * 0.42, cy + s * 0.78, s * 0.16, 0, Math.PI * 2); c.arc(cx + s * 0.42, cy + s * 0.78, s * 0.16, 0, Math.PI * 2); c.fill();
    }
    c.restore();
  }
  function chip(c, t, x, y, h, bg, fg, size, align) {
    font(c, '700', size, FL);
    var w = c.measureText(t).width + h * 0.9;
    var x0 = align === 'right' ? x - w : (align === 'center' ? x - w / 2 : x);
    rr(c, x0, y, w, h, h / 2); c.fillStyle = bg; c.fill();
    c.fillStyle = fg; c.textAlign = 'center'; c.textBaseline = 'middle';
    c.fillText(t, x0 + w / 2, y + h / 2 + 1);
    c.textBaseline = 'alphabetic';
    return w;
  }
  function logo(c, d, x, y, h, plate) {
    var im = plate === 'dark' ? d.logoW : d.logo;
    if (plate === 'white') {
      var w0 = im ? h * im.width / im.height : h * 1.9;
      rr(c, x - 10, y - 8, w0 + 20, h + 16, 12); c.fillStyle = '#ffffff'; c.fill();
      im = d.logo;
    }
    if (!im) { return h * 1.9; }
    var w = h * im.width / im.height;
    c.drawImage(im, x, y, w, h);
    return w;
  }
  function lin(c, x0, y0, x1, y1, stops) {
    var g = c.createLinearGradient(x0, y0, x1, y1);
    stops.forEach(function (s, i) { g.addColorStop(i / (stops.length - 1), s); });
    return g;
  }

  /* ---------------- the ten templates ---------------- */
  /* p = palette: ink (main text), sub (second text), acc (accent), ic (icon circle), icInk, chipBg, chipInk,
     ring (photo ring), ring2, qrFg, qrBg, dark (true = white logo/text on dark), back: same keys for the back. */
  var T = {
    /* kyc1 (4 Dec 2026): the KYC card - ONLY photo, name and number on the person's side (owner's words) */
    simple: { ne: 'सजिलो KYC कार्ड', en: 'Simple KYC card', lay: 'simple',
      p: { ink: '#0f2557', sub: '#475569', acc: '#ea580c', ic: '#0f2557', icInk: '#fff', chipBg: '#16a34a', chipInk: '#fff', ring: '#0f2557', qrFg: '#0f2557', qrBg: '#fff', head: '#fff', headSub: '#fed7aa', fb: '#dbeafe', fi: '#0f2557' },
      bk: { ink: '#0f172a', sub: '#475569', acc: '#ea580c', chipBg: '#0f2557', chipInk: '#fff', qrFg: '#0f2557', qrBg: '#fff', head: true },
      bg: function (c, side) {
        var hh = side === 'back' ? 150 : 132;
        c.fillStyle = '#ffffff'; c.fillRect(0, 0, W, H);
        c.fillStyle = lin(c, 0, 0, W, 0, ['#0b1d48', '#1e40af']); c.fillRect(0, 0, W, hh);
        c.fillStyle = '#ea580c'; c.fillRect(0, hh, W, 7); c.fillRect(0, H - 14, W, 14);
      } },
    royal: { ne: 'रोयल नेभी', en: 'Royal Navy', lay: 'left',
      p: { ink: '#0f2557', sub: '#475569', acc: '#ea580c', ic: '#0f2557', icInk: '#fff', chipBg: '#ea580c', chipInk: '#fff', ring: '#fff', ring2: '#ea580c', qrFg: '#0f2557', qrBg: '#fff', panelInk: '#fff', fb: '#1e3a8a', fi: '#fff' },
      bk: { ink: '#fff', sub: '#cbd5e1', acc: '#fb923c', chipBg: '#ea580c', chipInk: '#fff', qrFg: '#0f2557', qrBg: '#fff', dark: true },
      bg: function (c, side) {
        if (side === 'back') {
          c.fillStyle = lin(c, 0, 0, W, H, ['#0b1d48', '#13307a']); c.fillRect(0, 0, W, H);
          c.strokeStyle = 'rgba(251,146,60,.55)'; c.lineWidth = 3;
          c.beginPath(); c.moveTo(0, 588); c.bezierCurveTo(300, 566, 700, 606, W, 578); c.stroke();
          return;
        }
        c.fillStyle = '#ffffff'; c.fillRect(0, 0, W, H);
        c.fillStyle = lin(c, 0, 0, 0, H, ['#0b1d48', '#173a8f']);
        c.beginPath(); c.moveTo(0, 0); c.lineTo(370, 0); c.bezierCurveTo(430, 180, 340, 420, 410, H); c.lineTo(0, H); c.closePath(); c.fill();
        c.strokeStyle = '#ea580c'; c.lineWidth = 7;
        c.beginPath(); c.moveTo(382, 0); c.bezierCurveTo(442, 180, 352, 420, 422, H); c.stroke();
        c.fillStyle = '#ea580c'; c.fillRect(W - 300, H - 10, 300, 10);
      } },
    sunrise: { ne: 'सूर्योदय', en: 'Sunrise', lay: 'left',
      p: { ink: '#fff', sub: '#ffedd5', acc: '#fde68a', ic: 'rgba(255,255,255,.22)', icInk: '#fff', chipBg: '#fff', chipInk: '#c2410c', ring: '#fff', ring2: 'rgba(255,255,255,.35)', qrFg: '#9a3412', qrBg: '#fff', panelInk: '#fff', fb: '#fdba74', fi: '#7c2d12', dark: true },
      bk: { ink: '#7c2d12', sub: '#57534e', acc: '#ea580c', chipBg: '#ea580c', chipInk: '#fff', qrFg: '#7c2d12', qrBg: '#fff7ed' },
      bg: function (c, side) {
        if (side === 'back') {
          c.fillStyle = '#fffaf5'; c.fillRect(0, 0, W, H);
          c.fillStyle = lin(c, 0, 0, W, 0, ['#f97316', '#e11d48']); c.fillRect(0, 0, W, 16); c.fillRect(0, H - 16, W, 16);
          c.globalAlpha = 0.08; c.fillStyle = '#f97316'; c.beginPath(); c.arc(W - 60, H + 40, 300, 0, Math.PI * 2); c.fill(); c.globalAlpha = 1;
          return;
        }
        c.fillStyle = lin(c, 0, 0, W, H, ['#f59e0b', '#f97316', '#e11d48']); c.fillRect(0, 0, W, H);
        c.globalAlpha = 0.14; c.fillStyle = '#fff';
        for (var i = 0; i < 5; i++) { c.beginPath(); c.arc(200, 270, 190 + i * 70, 0, Math.PI * 2); c.lineWidth = 2; c.strokeStyle = '#fff'; c.stroke(); }
        c.globalAlpha = 1;
      } },
    minimal: { ne: 'सादा सेतो', en: 'Minimal White', lay: 'right',
      p: { ink: '#111827', sub: '#6b7280', acc: '#ea580c', ic: '#f3f4f6', icInk: '#0f2557', chipBg: '#0f2557', chipInk: '#fff', ring: '#e5e7eb', qrFg: '#111827', qrBg: '#fff', fb: '#e5e7eb', fi: '#0f2557' },
      bk: { ink: '#111827', sub: '#6b7280', acc: '#ea580c', chipBg: '#111827', chipInk: '#fff', qrFg: '#111827', qrBg: '#fff' },
      bg: function (c) {
        c.fillStyle = '#ffffff'; c.fillRect(0, 0, W, H);
        c.strokeStyle = '#0f2557'; c.lineWidth = 2; c.strokeRect(22, 22, W - 44, H - 44);
        c.fillStyle = '#ea580c'; c.fillRect(22, H - 30, 180, 8);
      } },
    gold: { ne: 'गोल्ड लक्जरी', en: 'Gold Luxe', lay: 'left', serifName: true,
      p: { ink: '#f5e6b8', sub: '#d6d3d1', acc: '#d4af37', ic: '#d4af37', icInk: '#111', chipBg: '#d4af37', chipInk: '#111', ring: '#d4af37', ring2: '#3f3a2a', qrFg: '#111', qrBg: '#f5e6b8', panelInk: '#f5e6b8', fb: '#292524', fi: '#d4af37', dark: true },
      bk: { ink: '#f5e6b8', sub: '#d6d3d1', acc: '#d4af37', chipBg: '#d4af37', chipInk: '#111', qrFg: '#111', qrBg: '#f5e6b8', dark: true },
      bg: function (c) {
        c.fillStyle = lin(c, 0, 0, W, H, ['#0a0a0a', '#1c1917', '#0a0a0a']); c.fillRect(0, 0, W, H);
        c.strokeStyle = '#d4af37'; c.lineWidth = 3; c.strokeRect(18, 18, W - 36, H - 36);
        c.lineWidth = 1; c.strokeRect(28, 28, W - 56, H - 56);
        [[28, 28], [W - 28, 28], [28, H - 28], [W - 28, H - 28]].forEach(function (p) {
          c.save(); c.translate(p[0], p[1]); c.rotate(Math.PI / 4); c.fillStyle = '#d4af37'; c.fillRect(-7, -7, 14, 14); c.restore();
        });
      } },
    himalaya: { ne: 'हिमालय', en: 'Himalaya', lay: 'right',
      p: { ink: '#0c2d5e', sub: '#475569', acc: '#0284c7', ic: '#0c2d5e', icInk: '#fff', chipBg: '#0284c7', chipInk: '#fff', ring: '#fff', qrFg: '#0c2d5e', qrBg: '#fff', fb: '#bae6fd', fi: '#0c2d5e' },
      bk: { ink: '#0c2d5e', sub: '#475569', acc: '#0284c7', chipBg: '#0c2d5e', chipInk: '#fff', qrFg: '#0c2d5e', qrBg: '#fff' },
      bg: function (c) {
        c.fillStyle = lin(c, 0, 0, 0, H, ['#dbeafe', '#f8fafc', '#ffffff']); c.fillRect(0, 0, W, H);
        function range(pts, col, a) {
          c.globalAlpha = a; c.fillStyle = col; c.beginPath(); c.moveTo(0, H);
          pts.forEach(function (p) { c.lineTo(p[0], p[1]); }); c.lineTo(W, H); c.closePath(); c.fill(); c.globalAlpha = 1;
        }
        range([[0, 520], [120, 440], [210, 490], [330, 400], [450, 480], [560, 420], [700, 500], [820, 430], [940, 490], [W, 450]], '#93c5fd', 0.45);
        range([[0, 560], [160, 500], [260, 545], [400, 480], [520, 550], [660, 495], [800, 560], [930, 515], [W, 550]], '#1e3a8a', 0.18);
      } },
    corporate: { ne: 'कर्पोरेट', en: 'Corporate', lay: 'top',
      p: { ink: '#0f172a', sub: '#475569', acc: '#ea580c', ic: '#0f2557', icInk: '#fff', chipBg: '#ea580c', chipInk: '#fff', ring: '#fff', ring2: '#0f2557', qrFg: '#0f2557', qrBg: '#fff', head: '#fff', headSub: '#fed7aa', fb: '#dbeafe', fi: '#0f2557' },
      bk: { ink: '#0f172a', sub: '#475569', acc: '#ea580c', chipBg: '#0f2557', chipInk: '#fff', qrFg: '#0f2557', qrBg: '#fff', head: true },
      bg: function (c, side) {
        c.fillStyle = '#ffffff'; c.fillRect(0, 0, W, H);
        c.fillStyle = lin(c, 0, 0, W, 0, ['#0b1d48', '#1e40af']); c.fillRect(0, 0, W, side === 'back' ? 150 : 160);
        c.fillStyle = '#ea580c'; c.fillRect(0, side === 'back' ? 150 : 160, W, 6); c.fillRect(0, H - 14, W, 14);
      } },
    emerald: { ne: 'पन्ना हरियो', en: 'Emerald', lay: 'left',
      p: { ink: '#064e3b', sub: '#4b5563', acc: '#059669', ic: '#065f46', icInk: '#fff', chipBg: '#fbbf24', chipInk: '#064e3b', ring: '#fff', ring2: '#fbbf24', qrFg: '#064e3b', qrBg: '#fff', panelInk: '#fff', fb: '#a7f3d0', fi: '#064e3b' },
      bk: { ink: '#fff', sub: '#d1fae5', acc: '#fbbf24', chipBg: '#fbbf24', chipInk: '#064e3b', qrFg: '#064e3b', qrBg: '#fff', dark: true },
      bg: function (c, side) {
        c.fillStyle = lin(c, 0, 0, W, H, ['#064e3b', '#047857']); c.fillRect(0, 0, W, H);
        if (side === 'back') {
          c.globalAlpha = 0.08; c.fillStyle = '#fff';
          for (var i = 0; i < 12; i++) { c.beginPath(); c.arc(80 * i, 600, 120, 0, Math.PI * 2); c.fill(); }
          c.globalAlpha = 1; return;
        }
        rr(c, 405, 26, W - 431, H - 52, 22); c.fillStyle = '#ffffff'; c.fill();
        c.fillStyle = '#fbbf24'; c.fillRect(405, H - 40, W - 431, 6);
      } },
    nepal: { ne: 'नेपाल रातो', en: 'Nepal Crimson', lay: 'top',
      p: { ink: '#1e293b', sub: '#475569', acc: '#b91c1c', ic: '#1e3a8a', icInk: '#fff', chipBg: '#1e3a8a', chipInk: '#fff', ring: '#fff', ring2: '#b91c1c', qrFg: '#7f1d1d', qrBg: '#fff', head: '#fff', headSub: '#fecaca', fb: '#fee2e2', fi: '#b91c1c' },
      bk: { ink: '#1e293b', sub: '#475569', acc: '#b91c1c', chipBg: '#b91c1c', chipInk: '#fff', qrFg: '#7f1d1d', qrBg: '#fff', head: true },
      bg: function (c, side) {
        var hh = side === 'back' ? 150 : 160;
        c.fillStyle = '#fffdfb'; c.fillRect(0, 0, W, H);
        c.fillStyle = '#1e3a8a';
        c.beginPath(); c.moveTo(0, 0); c.lineTo(W, 0); c.lineTo(W, hh - 10); c.lineTo(0, hh + 14); c.closePath(); c.fill();
        c.fillStyle = lin(c, 0, 0, W, 0, ['#991b1b', '#dc2626']);
        c.beginPath(); c.moveTo(0, 0); c.lineTo(W, 0); c.lineTo(W, hh - 22); c.lineTo(0, hh); c.closePath(); c.fill();
        c.fillStyle = '#1e3a8a'; c.fillRect(0, H - 10, W, 10);
        c.fillStyle = '#dc2626'; c.fillRect(0, H - 18, W, 8);
      } },
    ribbon: { ne: 'रिबन', en: 'Ribbon', lay: 'left',
      p: { ink: '#0f2557', sub: '#475569', acc: '#ea580c', ic: '#ea580c', icInk: '#fff', chipBg: '#0f2557', chipInk: '#fff', ring: '#ea580c', ring2: '#0f2557', qrFg: '#0f2557', qrBg: '#fff', panelInk: '#0f2557', fb: '#ffedd5', fi: '#ea580c' },
      bk: { ink: '#0f2557', sub: '#475569', acc: '#ea580c', chipBg: '#ea580c', chipInk: '#fff', qrFg: '#0f2557', qrBg: '#fff' },
      bg: function (c, side) {
        c.fillStyle = '#ffffff'; c.fillRect(0, 0, W, H);
        function band(x0, y0, x1, y1, w, col) {
          c.strokeStyle = col; c.lineWidth = w; c.lineCap = 'butt';
          c.beginPath(); c.moveTo(x0, y0); c.lineTo(x1, y1); c.stroke();
        }
        if (side === 'back') {
          band(W - 120, -20, W + 20, 120, 40, '#0f2557'); band(W - 190, -20, W + 20, 190, 16, '#ea580c');
          band(-20, H - 110, 110, H + 20, 40, '#0f2557'); band(-20, H - 170, 170, H + 20, 16, '#ea580c');
          return;
        }
        band(W - 150, -20, W + 20, 150, 46, '#0f2557'); band(W - 230, -20, W + 20, 230, 18, '#ea580c');
        band(-20, H - 150, 150, H + 20, 46, '#0f2557'); band(-20, H - 230, 230, H + 20, 18, '#ea580c');
      } },
    night: { ne: 'रात्रि ग्लो', en: 'Night Glow', lay: 'right',
      p: { ink: '#fff', sub: '#c7d2fe', acc: '#fb923c', ic: 'rgba(255,255,255,.14)', icInk: '#fdba74', chipBg: '#fb923c', chipInk: '#1e1b4b', ring: 'rgba(255,255,255,.85)', qrFg: '#1e1b4b', qrBg: '#fff', fb: '#312e81', fi: '#fdba74', dark: true },
      bk: { ink: '#fff', sub: '#c7d2fe', acc: '#fb923c', chipBg: '#fb923c', chipInk: '#1e1b4b', qrFg: '#1e1b4b', qrBg: '#fff', dark: true },
      bg: function (c) {
        c.fillStyle = lin(c, 0, 0, W, H, ['#0f172a', '#1e1b4b', '#312e81']); c.fillRect(0, 0, W, H);
        function glow(x, y, r, col) {
          var g = c.createRadialGradient(x, y, 0, x, y, r);
          g.addColorStop(0, col); g.addColorStop(1, 'rgba(0,0,0,0)');
          c.fillStyle = g; c.fillRect(x - r, y - r, r * 2, r * 2);
        }
        glow(W - 80, 80, 320, 'rgba(251,146,60,.35)'); glow(120, H - 40, 300, 'rgba(59,130,246,.35)');
      } }
  };
  var ORDER = (B.tpls && B.tpls.length) ? B.tpls : Object.keys(T);

  /* ---------------- the front ---------------- */
  function rows(d) {
    var r = [];
    if (d.phone) { r.push(['phone', d.phone]); }
    if (d.wa) { r.push(['wa', prettyWa(d.wa)]); }
    if (d.office) { r.push(['pin', d.office]); }
    if (d.web) { r.push(['web', d.web]); }
    return r;
  }
  function prettyWa(w) {
    var s = String(w).replace(/\D/g, '');
    var m = s.match(/^(91|977)(\d{5})(\d{5})$/);
    return m ? '+' + m[1] + ' ' + m[2] + ' ' + m[3] : '+' + s;
  }
  function drawRows(c, d, p, x, y, step, maxW, size) {
    rows(d).forEach(function (r, i) {
      var yy = y + i * step;
      icon(c, r[0], x + 18, yy - size * 0.36, 19, p.ic, p.icInk);
      txt(c, r[1], x + 48, yy, maxW - 48, size, r[0] === 'phone' || r[0] === 'wa' ? '600' : '500', p.ink, hasDeva(r[1]) ? FD : FL);
    });
  }
  function qrBlock(c, d, p, x, y, size) {
    qr(c, d.waQr, x, y, size, p.qrFg, p.qrBg, 10);
    txt(c, d.wa ? 'Scan · WhatsApp' : 'Scan · Website', x + size / 2, y + size + 40, size + 40, 17, '600', p.sub, FL, 'center');
  }
  function brandLine(c, d, p, x, y, maxW, dark) {
    var lw = logo(c, d, x, y, 62, dark ? 'dark' : '');
    txt(c, CO.name || 'S HARI GLOBAL', x + lw + 16, y + 40, maxW - lw - 16, 34, '700', p.ink, FS);
    txt(c, d.tagline, x + lw + 18, y + 66, maxW - lw - 18, 17, '500', p.sub, hasDeva(d.tagline) ? FD : FL);
  }
  function nameBlock(c, d, p, x, y, maxW, serif) {
    txt(c, d.name, x, y, maxW, 50, '700', p.ink, hasDeva(d.name) ? FD : (serif ? FS : FL), 'left', 28);
    txt(c, d.designation, x, y + 40, maxW, 25, '600', p.acc, hasDeva(d.designation) ? FD : FL);
  }
  function front(c, t, d) {
    var p = t.p;
    t.bg(c, 'front');
    if (t.lay === 'simple') {
      var lw0 = logo(c, d, 44, 30, 70, 'white');
      txt(c, CO.name || 'S HARI GLOBAL', 44 + lw0 + 30, 78, 600, 40, '700', p.head, FS);
      txt(c, d.tagline, 44 + lw0 + 32, 108, 600, 18, '500', p.headSub, hasDeva(d.tagline) ? FD : FL);
      photoRect(c, d, 70, 178, 268, 330, 22, p.ring, p.fb, p.fi);
      var nx = 392, nw = W - nx - 50;
      txt(c, d.name, nx, 270, nw, 58, '800', p.ink, hasDeva(d.name) ? FD : FL, 'left', 30);
      c.fillStyle = p.acc; c.fillRect(nx, 298, 110, 6);
      var num = d.phone || (d.wa ? prettyWa(d.wa) : '');
      if (num) {
        icon(c, 'phone', nx + 30, 372, 30, p.ic, p.icInk);
        txt(c, num, nx + 76, 388, nw - 76, 44, '800', p.ink, FL, 'left', 26);
      }
      if (d.kyc === 'verified') { chip(c, '✓ KYC Verified', nx, 440, 50, p.chipBg, p.chipInk, 22); }
      return;
    }
    if (t.lay === 'left') {
      photoCircle(c, d, 200, 255, 138, p.ring, p.ring2, p.fb, p.fi);
      if (d.code) { chip(c, d.code, 200, 432, 46, p.chipBg, p.chipInk, 22, 'center'); }
      txt(c, 'Agent / Staff ID', 200, 512, 300, 16, '500', p.panelInk || p.sub, FL, 'center');
      var x = 450, right = 1010;
      brandLine(c, d, p, x, 34, right - x, !!p.dark);
      c.fillStyle = p.acc; c.fillRect(x, 124, 90, 4);
      nameBlock(c, d, p, x, 192, right - x, t.serifName);
      drawRows(c, d, p, x, 306, 54, 830 - x, 24);
      qrBlock(c, d, p, 850, 318, 150);
      return;
    }
    if (t.lay === 'right') {
      var xr = 64, rr0 = 750;
      brandLine(c, d, p, xr, 44, rr0 - xr, !!p.dark);
      c.fillStyle = p.acc; c.fillRect(xr, 136, 90, 4);
      nameBlock(c, d, p, xr, 204, rr0 - xr, false);
      if (d.code) { chip(c, d.code, xr, 268, 42, p.chipBg, p.chipInk, 20); }
      drawRows(c, d, p, xr, 372, 50, rr0 - xr, 23);
      photoRect(c, d, 795, 46, 200, 238, 20, p.ring, p.fb, p.fi);
      qrBlock(c, d, p, 825, 322, 140);
      return;
    }
    /* top band */
    var lw = logo(c, d, 44, 40, 78, 'white');
    txt(c, CO.name || 'S HARI GLOBAL', 44 + lw + 30, 92, 560, 42, '700', p.head || '#fff', FS);
    txt(c, d.tagline, 44 + lw + 32, 124, 560, 18, '500', p.headSub || '#e2e8f0', hasDeva(d.tagline) ? FD : FL);
    if (d.code) { chip(c, d.code, 1010, 56, 46, p.chipBg, p.chipInk, 21, 'right'); }
    photoCircle(c, d, 165, 340, 112, p.ring, p.ring2, p.fb, p.fi);
    nameBlock(c, d, p, 320, 236, 520, false);
    drawRows(c, d, p, 320, 340, 50, 820 - 320, 23);
    qrBlock(c, d, p, 855, 236, 140);
  }

  /* ---------------- the back ---------------- */
  function back(c, t, d) {
    var p = t.bk;
    t.bg(c, 'back');
    var headY = 34;
    var lw = logo(c, d, 50, headY, 80, p.dark ? 'dark' : (p.head ? 'white' : ''));
    var hc = p.head ? '#fff' : p.ink;
    txt(c, CO.name || 'S HARI GLOBAL', 50 + lw + 26, headY + 46, 600, 44, '700', hc, FS);
    txt(c, (CO.legal || '') + (CO.service ? ' · ' + CO.service : ''), 50 + lw + 28, headY + 76, 620, 17, '500', p.head ? '#e2e8f0' : p.sub, FL);
    var offs = (CO.offices || []).slice(0, 4);
    var buses = d.buses ? (CO.buses || []).slice(0, 4) : [];
    var top = 205;
    if (buses.length) {
      txt(c, 'कार्यालय · Office', 50, top, 380, 21, '700', p.acc, FD);
      offs.forEach(function (o, i) {
        var y = top + 34 + i * 62;
        txt(c, o.label, 50, y, 380, 15, '500', p.sub, FL);
        txt(c, o.phone, 50, y + 26, 380, 25, '700', p.ink, FL);
      });
      txt(c, 'हाम्रा बसहरू · Our buses', 455, top, 380, 21, '700', p.acc, FD);
      buses.forEach(function (b, i) {
        var y = top + 34 + i * 62;
        var cw = chip(c, b.code, 455, y - 18, 28, p.chipBg, p.chipInk, 14);
        txt(c, b.name, 455 + cw + 10, y, 380 - cw - 10, 17, '600', p.ink, FL);
        txt(c, b.phone, 455, y + 33, 380, 23, '700', p.ink, FL);
      });
    } else {
      txt(c, 'कार्यालय · Office', 50, top, 780, 21, '700', p.acc, FD);
      offs.forEach(function (o, i) {
        var x = 50 + (i % 2) * 400, y = top + 50 + Math.floor(i / 2) * 100;
        txt(c, o.label, x, y, 380, 17, '500', p.sub, FL);
        txt(c, o.phone, x, y + 34, 380, 32, '700', p.ink, FL);
      });
    }
    qr(c, d.webQr, 870, 214, 130, p.qrFg, p.qrBg, 10);
    txt(c, 'Book online', 935, 386, 170, 17, '600', p.sub, FL, 'center');
    txt(c, d.web || CO.web, 935, 410, 190, 18, '700', p.ink, FL, 'center');
    c.fillStyle = p.acc; c.globalAlpha = 0.6; c.fillRect(50, 492, W - 100, 2); c.globalAlpha = 1;
    txt(c, CO.address || '', W / 2, 526, W - 100, 16, '500', p.sub, FL, 'center');
    txt(c, [d.web || CO.web, CO.email].filter(Boolean).join('  ·  '), W / 2, 556, W - 100, 17, '600', p.ink, FL, 'center');
  }

  /* ---------------- card data ---------------- */
  var LOGO = '/assets/img/logo-mark-tm.png', LOGOW = '/assets/img/logo-mark-tmw.png';
  function autoTpl(p) { return p.kyc === 'verified' ? 'simple' : (p.np ? 'nepal' : (p.agent ? 'royal' : 'corporate')); }
  function defaults(p) {
    return {
      name: p.name || '', designation: p.designation || '', code: p.code || '', phone: p.phone || '',
      wa: p.wa || '', office: p.office || (p.np ? 'Nepal office' : 'Head office · Mehsana, Gujarat'),
      web: CO.web || 'shreehariglobal.in', tagline: CO.tagline || 'Your Trusted Travel Partner'
    };
  }
  function cardData(p, edit) {
    var d = defaults(p), k;
    edit = edit || {};
    for (k in d) { if (Object.prototype.hasOwnProperty.call(edit, k) && edit[k] !== '' && edit[k] != null) { d[k] = String(edit[k]); } }
    d.zoom = edit.zoom ? Number(edit.zoom) : 1;
    d.buses = edit.buses === 0 || edit.buses === '0' ? 0 : 1;
    d.kyc = p.kyc || 'none';
    var waTxt = d.wa ? 'https://wa.me/' + String(d.wa).replace(/\D/g, '') : (CO.webUrl || '');
    var webUrl = d.web ? 'https://' + String(d.web).replace(/^https?:\/\//, '') : (CO.webUrl || '');
    return Promise.all([fontsReady, loadImg(p.photo), loadImg(LOGO), loadImg(LOGOW), loadQr(waTxt), loadQr(webUrl)]).then(function (a) {
      d.photoImg = a[1]; d.logo = a[2]; d.logoW = a[3] || a[2]; d.waQr = a[4]; d.webQr = a[5];
      return d;
    });
  }
  function paint(canvas, tplKey, d, side, scale) {
    var t = T[tplKey] || T.royal;
    var c = canvas.getContext('2d');
    scale = scale || canvas.width / W;
    c.setTransform(scale, 0, 0, scale, 0, 0);
    c.clearRect(0, 0, W, H);
    try { (side === 'back' ? back : front)(c, t, d); } catch (err) { if (window.console) { console.error('vcard draw', err); } }
    c.setTransform(1, 0, 0, 1, 0, 0);
  }
  function fileName(d, part) {
    var n = String(d.name || 'card').replace(/[^A-Za-z0-9ऀ-ॿ]+/g, '-').replace(/^-+|-+$/g, '') || 'card';
    return 'SHari-VisitingCard-' + n + (d.code ? '-' + String(d.code).replace(/[^A-Za-z0-9-]+/g, '') : '') + '-' + part + '.png';
  }
  function download(canvas, name) {
    return new Promise(function (res) {
      canvas.toBlob(function (b) {
        if (!b) { res(false); return; }
        var a = document.createElement('a');
        a.href = URL.createObjectURL(b); a.download = name;
        document.body.appendChild(a); a.click();
        setTimeout(function () { URL.revokeObjectURL(a.href); a.remove(); }, 1500);
        res(true);
      }, 'image/png');
    });
  }
  function both(tplKey, d) {
    var cv = document.createElement('canvas');
    cv.width = W; cv.height = H * 2 + 40;
    var c = cv.getContext('2d');
    c.fillStyle = '#ffffff'; c.fillRect(0, 0, cv.width, cv.height);
    var f = document.createElement('canvas'); f.width = W; f.height = H; paint(f, tplKey, d, 'front');
    var b = document.createElement('canvas'); b.width = W; b.height = H; paint(b, tplKey, d, 'back');
    c.drawImage(f, 0, 0); c.drawImage(b, 0, H + 40);
    return cv;
  }

  /* ---------------- the table ---------------- */
  var people = B.people || [];
  var byId = {};
  people.forEach(function (p) { byId[p.id] = p; });
  var body = $('vcBody');
  function esc(s) { return String(s == null ? '' : s).replace(/[&<>"']/g, function (ch) { return { '&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;', "'": '&#39;' }[ch]; }); }
  function tplOf(p) { return T[p.tpl] ? p.tpl : autoTpl(p); }
  function tplName(k) { var t = T[k]; return t ? (ORDER.indexOf(k) + 1) + '. ' + t.ne + ' · ' + t.en : k; }
  var thumbObs = 'IntersectionObserver' in window ? new IntersectionObserver(function (ents) {
    ents.forEach(function (en) { if (en.isIntersecting) { thumbObs.unobserve(en.target); drawThumb(en.target); } });
  }, { rootMargin: '200px' }) : null;
  function drawThumb(cv) {
    var p = byId[cv.getAttribute('data-id')];
    if (!p) { return; }
    cardData(p, p.edit).then(function (d) { paint(cv, tplOf(p), d, 'front'); });
  }
  var KYC_PILL = { verified: ['vc-k-ok', '✅ भयो · Verified'], submitted: ['vc-k-wait', '⏳ पेस · Submitted'], rejected: ['vc-k-no', '✗ फर्काइयो · Rejected'], none: ['vc-k-none', '— बाँकी · Not done'] };
  function kycCell(p) { var k = KYC_PILL[p.kyc] || KYC_PILL.none; return '<span class="vc-kyc ' + k[0] + '">' + k[1] + '</span>'; }
  function kycBtns(p) {
    var h = '';
    if (B.office || p.id === B.me) { h += '<button type="button" class="vc-btn vc-b6" data-act="photo">📷 ' + (p.photo ? 'फोटो बदल्ने · Photo' : 'फोटो राख्ने · Add photo') + '</button>'; }
    if (B.canKyc && p.kyc !== 'verified') {
      h += p.photo ? '<button type="button" class="vc-btn vc-b5" data-act="kyc">✅ KYC Approve</button>'
                   : '<button type="button" class="vc-btn vc-b3" data-act="kyc" disabled title="पहिले फोटो · Photo first">✅ KYC (पहिले फोटो)</button>';
    }
    return h;
  }
  function counts() {
    var n = [people.length, 0, 0, 0];
    people.forEach(function (p) { if (p.kyc !== 'verified') { n[1]++; } else { n[3]++; } if (!p.photo) { n[2]++; } });
    n.forEach(function (v, i) { var el = $('vcN' + i); if (el) { el.textContent = '(' + v + ')'; } });
  }
  var filt = '';
  function shown(p) { return !filt || (filt === 'kyc' && p.kyc !== 'verified') || (filt === 'nophoto' && !p.photo) || (filt === 'ok' && p.kyc === 'verified'); }
  function applyFilter() {
    var s = q ? q.value.trim().toLowerCase() : '';
    Array.prototype.forEach.call(body.querySelectorAll('tr[data-id]'), function (tr) {
      var p = byId[tr.getAttribute('data-id')];
      tr.style.display = p && shown(p) && (!s || tr.getAttribute('data-q').indexOf(s) >= 0) ? '' : 'none';
    });
  }
  function renderTable() {
    if (!body) { return; }
    counts();
    body.innerHTML = people.map(function (p) {
      var ph = p.photo ? '<img class="vc-ph" src="' + esc(p.photo) + '" alt="" loading="lazy">' : '<span class="vc-ph">' + esc(initials(p.name)) + '</span>';
      return '<tr data-id="' + p.id + '" data-q="' + esc((p.name + ' ' + p.code + ' ' + p.phone + ' ' + p.role).toLowerCase()) + '">' +
        '<td><div style="display:flex;gap:10px;align-items:center">' + ph + '<div><div class="vc-nm">' + esc(p.name) + '</div><div class="vc-rl">' + esc(p.designation || p.role) + '</div></div></div></td>' +
        '<td class="vc-hide-sm">' + (p.code ? '<span class="vc-code">' + esc(p.code) + '</span>' : '—') + '</td>' +
        '<td class="vc-hide-sm">' + esc(p.phone || '—') + '</td>' +
        '<td>' + kycCell(p) + '</td>' +
        '<td><canvas class="vc-thumb" width="240" height="137" data-id="' + p.id + '" title="' + esc(tplName(tplOf(p))) + '"></canvas>' +
        '<div class="vc-rl" style="margin-top:3px">' + esc(tplName(tplOf(p))) + (p.tpl ? ' ✓' : '') + '</div></td>' +
        '<td><div style="display:flex;flex-wrap:wrap;gap:6px">' +
        '<button type="button" class="vc-btn vc-b1" data-act="edit">खोल्नुहोस् · Edit</button>' +
        '<button type="button" class="vc-btn vc-b2" data-act="png">⬇ PNG</button>' + kycBtns(p) + '</div></td></tr>';
    }).join('');
    Array.prototype.forEach.call(body.querySelectorAll('canvas.vc-thumb'), function (cv) {
      if (thumbObs) { thumbObs.observe(cv); } else { drawThumb(cv); }
    });
    applyFilter();
  }
  /* kyc1: photo upload + KYC approve, straight from the row */
  function post(fd) {
    return fetch(location.pathname, { method: 'POST', body: fd, credentials: 'same-origin', headers: { 'X-CSRF-Token': B.csrf, 'Accept': 'application/json' } })
      .then(function (r) { return r.json().catch(function () { return { ok: false, error: 'HTTP ' + r.status }; }); })
      .catch(function () { return { ok: false, error: 'नेट छैन · No connection' }; });
  }
  var photoIn = $('vcPhotoIn'), photoFor = null;
  if (photoIn) {
    photoIn.addEventListener('change', function () {
      var p = photoFor, f = photoIn.files && photoIn.files[0];
      photoIn.value = '';
      if (!p || !f) { return; }
      var fd = new FormData(); fd.append('action', 'photo'); fd.append('id', String(p.id)); fd.append('photo', f);
      var tr = body.querySelector('tr[data-id="' + p.id + '"]'); if (tr) { tr.style.opacity = '.5'; }
      post(fd).then(function (j) {
        if (tr) { tr.style.opacity = ''; }
        if (!j.ok) { alert('✗ ' + (j.error || 'Photo failed')); return; }
        p.photo = j.photo; delete imgCache[j.photo];
        renderTable();
        if (cur && cur.id === p.id) { redraw(true); }
      });
    });
  }
  function approve(p, btn) {
    if (!confirm(p.name + ' — KYC Approve गर्ने? · Approve KYC?')) { return; }
    btn.disabled = true;
    var fd = new FormData(); fd.append('action', 'kyc'); fd.append('id', String(p.id)); fd.append('kyc', 'verified');
    post(fd).then(function (j) {
      btn.disabled = false;
      if (!j.ok) { alert('✗ ' + (j.error || 'KYC failed')); return; }
      p.kyc = 'verified';
      renderTable();
      openEditor(p, true);
    });
  }
  if (body) {
    body.addEventListener('click', function (ev) {
      var tr = ev.target.closest('tr[data-id]');
      if (!tr) { return; }
      var p = byId[tr.getAttribute('data-id')];
      var act = ev.target.closest('[data-act]');
      if (!p) { return; }
      if ((act && act.getAttribute('data-act') === 'edit') || ev.target.classList.contains('vc-thumb')) { openEditor(p); return; }
      if (act && act.getAttribute('data-act') === 'photo' && photoIn) { photoFor = p; photoIn.click(); return; }
      if (act && act.getAttribute('data-act') === 'kyc') { approve(p, act); return; }
      if (act && act.getAttribute('data-act') === 'png') {
        act.disabled = true;
        cardData(p, p.edit).then(function (d) { return download(both(tplOf(p), d), fileName(d, 'front-back')); })
          .then(function () { act.disabled = false; });
      }
    });
  }
  var q = $('vcQ');
  if (q) { q.addEventListener('input', applyFilter); }
  var fbox = $('vcFilt');
  if (fbox) {
    fbox.addEventListener('click', function (ev) {
      var b = ev.target.closest('.vc-fb'); if (!b) { return; }
      filt = b.getAttribute('data-f') || '';
      Array.prototype.forEach.call(fbox.querySelectorAll('.vc-fb'), function (x) { x.classList.toggle('on', x === b); });
      applyFilter();
    });
  }

  /* ---------------- the editor ---------------- */
  var ed = $('vcEd'), cur = null, curTpl = 'royal', curEdit = {}, curD = null, seq = 0;
  var F = ['name', 'designation', 'code', 'phone', 'wa', 'office', 'web', 'tagline'];
  var tplBox = $('vcTpls');
  function msg(t, ok) { var m = $('vcMsg'); m.textContent = t; m.style.color = ok === false ? '#b91c1c' : '#15803d'; }
  function readForm() {
    var e = {}, def = defaults(cur);
    F.forEach(function (k) {
      var el = $('vf_' + k);
      var v = el ? el.value.trim() : '';
      if (v !== '' && v !== String(def[k] || '')) { e[k] = v; }
    });
    var z = Number($('vf_zoom').value);
    if (z > 1.001) { e.zoom = Math.round(z * 100) / 100; }
    if (!$('vf_buses').checked) { e.buses = 0; }
    return e;
  }
  function fillForm() {
    var def = defaults(cur);
    F.forEach(function (k) {
      var el = $('vf_' + k);
      if (!el) { return; }
      el.value = curEdit[k] != null && curEdit[k] !== '' ? curEdit[k] : (def[k] || '');
      el.disabled = !B.office && (k === 'name' || k === 'code' || k === 'designation');
    });
    $('vf_zoom').value = curEdit.zoom || 1;
    $('vf_buses').checked = !(curEdit.buses === 0 || curEdit.buses === '0');
  }
  function buildTpls() {
    tplBox.innerHTML = ORDER.map(function (k, i) {
      return '<button type="button" class="vc-tpl" data-tpl="' + k + '" aria-pressed="false"><canvas width="263" height="150"></canvas>' + (i + 1) + '. ' + esc(T[k].ne) + '<br>' + esc(T[k].en) + '</button>';
    }).join('');
  }
  function markTpl() {
    Array.prototype.forEach.call(tplBox.querySelectorAll('.vc-tpl'), function (b) {
      var on = b.getAttribute('data-tpl') === curTpl;
      b.classList.toggle('on', on); b.setAttribute('aria-pressed', on ? 'true' : 'false');
    });
  }
  function redraw(withThumbs) {
    var my = ++seq;
    curEdit = readForm();
    return cardData(cur, curEdit).then(function (d) {
      if (my !== seq) { return; }
      curD = d;
      paint($('vcFront'), curTpl, d, 'front');
      paint($('vcBack'), curTpl, d, 'back');
      if (withThumbs) {
        Array.prototype.forEach.call(tplBox.querySelectorAll('.vc-tpl'), function (b) {
          paint(b.querySelector('canvas'), b.getAttribute('data-tpl'), d, 'front');
        });
      }
    });
  }
  function openEditor(p, justApproved) {
    cur = p; curTpl = justApproved ? 'simple' : tplOf(p); curEdit = JSON.parse(JSON.stringify(p.edit || {}));
    var rd = $('vcReady'); if (rd) { rd.classList.toggle('on', !!justApproved); }
    var dl = $('vcDlBoth'); if (dl) { dl.classList.toggle('vc-pulse', !!justApproved); }
    if (Array.isArray(curEdit)) { curEdit = {}; }
    $('vcEdName').textContent = '🪪 ' + p.name + (p.code ? ' · ' + p.code : '');
    fillForm(); markTpl(); msg('');
    ed.classList.add('on');
    redraw(true);
    ed.scrollIntoView({ behavior: 'smooth', block: 'start' });
  }
  if (ed) {
    buildTpls();
    tplBox.addEventListener('click', function (ev) {
      var b = ev.target.closest('.vc-tpl');
      if (!b) { return; }
      curTpl = b.getAttribute('data-tpl'); markTpl(); redraw(false);
      msg('डिजाइन ' + tplName(curTpl) + ' — सेभ थिच्नुहोस् · press Save to keep it');
    });
    var tm = null;
    F.concat(['zoom', 'buses']).forEach(function (k) {
      var el = $('vf_' + k);
      if (!el) { return; }
      el.addEventListener(k === 'buses' ? 'change' : 'input', function () {
        clearTimeout(tm); tm = setTimeout(function () { redraw(k !== 'zoom' && k !== 'buses'); }, k === 'zoom' ? 30 : 350);
      });
    });
    $('vcClose').addEventListener('click', function () { ed.classList.remove('on'); cur = null; });
    $('vcReset').addEventListener('click', function () {
      curEdit = {}; F.forEach(function (k) { $('vf_' + k).value = ''; });
      $('vf_zoom').value = 1; $('vf_buses').checked = true;
      fillForm(); redraw(true); msg('सुरुको जानकारी · Back to the record — Save to keep');
    });
    $('vcDlFront').addEventListener('click', function () { if (curD) { download($('vcFront'), fileName(curD, 'front')); } });
    $('vcDlBack').addEventListener('click', function () { if (curD) { download($('vcBack'), fileName(curD, 'back')); } });
    $('vcDlBoth').addEventListener('click', function () { if (curD) { download(both(curTpl, curD), fileName(curD, 'front-back')); } });
    $('vcSave').addEventListener('click', function () {
      if (!cur) { return; }
      var btn = this; btn.disabled = true;
      var e = readForm();
      var fd = new FormData();
      fd.append('id', String(cur.id)); fd.append('tpl', curTpl); fd.append('data', JSON.stringify(e));
      fetch(location.pathname, { method: 'POST', body: fd, credentials: 'same-origin', headers: { 'X-CSRF-Token': B.csrf, 'Accept': 'application/json' } })
        .then(function (r) { return r.json().catch(function () { return { ok: false, error: 'HTTP ' + r.status }; }); })
        .then(function (j) {
          btn.disabled = false;
          if (!j.ok) { msg('✗ ' + (j.error || 'Save failed'), false); return; }
          cur.tpl = j.tpl; cur.edit = j.data || {}; curEdit = JSON.parse(JSON.stringify(cur.edit));
          msg('✓ सेभ भयो · Saved — ' + tplName(j.tpl));
          var tr = body && body.querySelector('tr[data-id="' + cur.id + '"]');
          if (tr) {
            var cv = tr.querySelector('canvas.vc-thumb'); if (cv) { drawThumb(cv); }
            var lab = tr.querySelector('.vc-thumb + .vc-rl'); if (lab) { lab.textContent = tplName(j.tpl) + ' ✓'; }
          }
        })
        .catch(function () { btn.disabled = false; msg('✗ नेट छैन · No connection', false); });
    });
  }

  renderTable();
  if (!B.office && people.length === 1) { openEditor(people[0]); }
  var want = (location.search.match(/[?&]id=(\d+)/) || [])[1];
  if (want && byId[want]) { openEditor(byId[want]); }
  window.SHGVCard = { T: T, paint: paint, cardData: cardData, both: both };
})();
