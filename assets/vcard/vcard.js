/* assets/vcard/vcard.js — vc1 (4 Dec 2026): S Hari visiting cards, 10 templates, canvas → PNG.
 * Page: admin/visiting-cards.php (window.SHG_VC). Card = 1050×600 px (3.5×2 in at 300 dpi).
 * FRONT: logo, the person (photo, name, designation, code), mobile, WhatsApp, office, website + WhatsApp QR.
 * BACK : S Hari office numbers + the four buses' numbers + website QR + address.
 * vc2 (4 Dec 2026): two colours for any design (colour engine below), photo edit (move / rotate / light),
 * name font + size, show/hide front lines, editable back (8 offices, 4 buses), 6 new light designs.
 * vc5 (owner 4 Dec 2026, late - rules for EVERY card): front = ONE number, the person's WhatsApp, big;
 * the WhatsApp QR big; the name big. Back = website QR, the 4 buses (a little smaller), 6 office lines
 * with the CEO's. Export 2100x1200 (600 dpi, above Full HD) PNG / JPG + a print-ready 3.5x2 in PDF. */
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

  /* ---------------- vc2: colour engine ----------------
   * Every template keeps its own colours. When a card has c1 (main) / c2 (second) colour, every colour the
   * template paints is moved to the new hue - its LIGHTNESS stays, so white text on dark stays readable.
   * Each template names its main colour (cm) and second colour (ca); greys and white never change. */
  function parseCol(s) {
    s = String(s).trim();
    var m;
    if (s.charAt(0) === '#') {
      var h = s.slice(1);
      if (h.length === 3) { h = h.replace(/./g, '$&$&'); }
      if (h.length !== 6) { return null; }
      return { r: parseInt(h.substr(0, 2), 16), g: parseInt(h.substr(2, 2), 16), b: parseInt(h.substr(4, 2), 16), a: 1 };
    }
    m = s.match(/^rgba?\(([^)]+)\)$/i);
    if (m) { var q = m[1].split(','); return { r: +q[0], g: +q[1], b: +q[2], a: q[3] != null ? +q[3] : 1 }; }
    return null;
  }
  function toHsl(c) {
    var r = c.r / 255, g = c.g / 255, b = c.b / 255, mx = Math.max(r, g, b), mn = Math.min(r, g, b);
    var l = (mx + mn) / 2, h = 0, s = 0, dd = mx - mn;
    if (dd) {
      s = l > 0.5 ? dd / (2 - mx - mn) : dd / (mx + mn);
      h = mx === r ? (g - b) / dd + (g < b ? 6 : 0) : (mx === g ? (b - r) / dd + 2 : (r - g) / dd + 4);
      h *= 60;
    }
    return { h: h, s: s, l: l };
  }
  function fromHsl(h, s, l, a) {
    h = (((h % 360) + 360) % 360) / 360;
    var q = l < 0.5 ? l * (1 + s) : l + s - l * s, p = 2 * l - q;
    function f(t) {
      if (t < 0) { t += 1; } if (t > 1) { t -= 1; }
      if (t < 1 / 6) { return p + (q - p) * 6 * t; }
      if (t < 1 / 2) { return q; }
      if (t < 2 / 3) { return p + (q - p) * (2 / 3 - t) * 6; }
      return p;
    }
    var rgb = [f(h + 1 / 3), f(h), f(h - 1 / 3)].map(function (v) { return Math.round(v * 255); });
    if (a < 1) { return 'rgba(' + rgb.join(',') + ',' + a + ')'; }
    return '#' + rgb.map(function (v) { return ('0' + v.toString(16)).slice(-2); }).join('');
  }
  function hueDist(a, b) { var x = Math.abs(a - b) % 360; return x > 180 ? 360 - x : x; }
  function clamp(v, lo, hi) { return v < lo ? lo : (v > hi ? hi : v); }
  var CMAP = null;
  function buildMap(t, c1, c2) {
    if (!c1 && !c2) { return null; }
    var o = { m: null, a: null, hm: t.cm ? toHsl(parseCol(t.cm)) : null, ha: t.ca ? toHsl(parseCol(t.ca)) : null, tint: !!t.tint };
    if (c1 && o.hm && parseCol(c1)) { o.m = toHsl(parseCol(c1)); }
    if (c2 && o.ha && parseCol(c2)) { o.a = toHsl(parseCol(c2)); }
    return o.m || o.a ? o : null;
  }
  function mapCol(s) {
    if (!CMAP || typeof s !== 'string') { return s; }
    var c = parseCol(s);
    if (!c) { return s; }
    var x = toHsl(c);
    if (x.s < 0.25 || x.l < 0.05 || x.l > 0.97) {
      if (CMAP.tint && CMAP.m && x.l < 0.3) { return fromHsl(CMAP.m.h, Math.min(0.6, CMAP.m.s), Math.max(x.l, 0.08), c.a); }
      return s;
    }
    var dm = CMAP.hm && !CMAP.tint ? hueDist(x.h, CMAP.hm.h) : 999, da = CMAP.ha ? hueDist(x.h, CMAP.ha.h) : 999;
    if (Math.min(dm, da) > 60) { return s; }
    var fam = dm <= da ? 'm' : 'a', u = CMAP[fam], ref = fam === 'm' ? CMAP.hm : CMAP.ha;
    if (!u) { return s; }
    /* vc3: the SECOND colour also follows the chosen lightness (coral, rose gold, sky look like themselves),
       but only for mid-tone paint and kept within 0.25-0.72, so white text on it stays readable */
    var l = x.l;
    if (fam === 'a' && l > 0.25 && l < 0.75) { l = clamp(l + (u.l - ref.l), 0.25, 0.72); }
    return fromHsl(x.h + (u.h - ref.h), clamp(x.s + (u.s - ref.s), 0, 1), l, c.a);
  }
  /** The 2D context with every fill / stroke / gradient colour passed through mapCol. */
  function wrapCtx(c) {
    if (!CMAP || typeof Proxy === 'undefined') { return c; }
    return new Proxy(c, {
      get: function (t, k) {
        var v = t[k];
        if (k === 'createLinearGradient' || k === 'createRadialGradient') {
          return function () {
            var g = v.apply(t, arguments);
            return { __g: g, addColorStop: function (o, col) { g.addColorStop(o, mapCol(col)); } };
          };
        }
        return typeof v === 'function' ? v.bind(t) : v;
      },
      set: function (t, k, v) {
        if (k === 'fillStyle' || k === 'strokeStyle') { v = v && v.__g ? v.__g : mapCol(v); }
        t[k] = v;
        return true;
      }
    });
  }

  /* ---------------- vc2: photo edit (rotate, brightness, contrast, colour) ---------------- */
  var phCache = {}, phN = 0;
  function photoSrc(d) {
    var im = d.photoImg;
    if (!im) { return null; }
    var rot = d.rot || 0, br = d.br || 1, ct = d.ct || 1, sa = d.sat == null ? 1 : d.sat;
    if (!rot && br === 1 && ct === 1 && sa === 1) { return im; }
    var key = im.src + '|' + rot + '|' + br + '|' + ct + '|' + sa;
    if (phCache[key]) { return phCache[key]; }
    if (++phN > 12) { phCache = {}; phN = 1; }
    var sc = Math.min(1, 900 / Math.max(im.width, im.height));
    var w = Math.round(im.width * sc), h = Math.round(im.height * sc);
    var sw = rot % 180 ? h : w, sh = rot % 180 ? w : h;
    var cv = document.createElement('canvas');
    cv.width = sw; cv.height = sh;
    var x = cv.getContext('2d');
    x.translate(sw / 2, sh / 2); x.rotate(rot * Math.PI / 180); x.drawImage(im, -w / 2, -h / 2, w, h);
    x.setTransform(1, 0, 0, 1, 0, 0);
    if (br !== 1 || ct !== 1 || sa !== 1) {
      try {
        var id = x.getImageData(0, 0, sw, sh), p = id.data;
        for (var i = 0; i < p.length; i += 4) {
          var r = p[i], g = p[i + 1], b = p[i + 2], L = 0.299 * r + 0.587 * g + 0.114 * b;
          r = L + (r - L) * sa; g = L + (g - L) * sa; b = L + (b - L) * sa;
          p[i] = ((r - 128) * ct + 128) * br; p[i + 1] = ((g - 128) * ct + 128) * br; p[i + 2] = ((b - 128) * ct + 128) * br;
        }
        x.putImageData(id, 0, 0);
      } catch (err) { /* a photo from another site cannot be read back - keep it as it is */ }
    }
    phCache[key] = cv;
    return cv;
  }
  function hid(d, k) { return !!(d.hide && d.hide.indexOf(k) >= 0); }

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
  function shadow(c, blur, dy, a) {
    c.shadowColor = blur ? 'rgba(15,23,42,' + a + ')' : 'rgba(0,0,0,0)';
    c.shadowBlur = blur || 0; c.shadowOffsetX = 0; c.shadowOffsetY = blur ? dy : 0;
  }
  /* ---------------- vc4: patterns ("tara mast banaunu parxa") - faint, in the design's own accent colour ---------------- */
  var PATTERNS = [['', 'सादा', 'Plain'], ['dhaka', 'ढाका', 'Dhaka'], ['dots', 'थोप्ला', 'Dots'], ['lines', 'धर्का', 'Lines'], ['waves', 'छाल', 'Waves'], ['hills', 'डाँडा', 'Hills']];
  function pattern(c, d, t, side, boost) {
    var k = d.pt;
    if (!k) { return; }
    var p = side === 'back' ? t.bk : t.p, x, y, i;
    c.save();
    var al = (p.dark ? 0.14 : 0.09) * (boost || 1);
    c.globalAlpha = al;
    c.fillStyle = p.acc; c.strokeStyle = p.acc; c.lineWidth = 2;
    if (k === 'dots') {
      for (y = 14, i = 0; y < H; y += 26, i++) { for (x = 14 + (i % 2) * 13; x < W; x += 26) { c.beginPath(); c.arc(x, y, 2.4, 0, Math.PI * 2); c.fill(); } }
    } else if (k === 'lines') {
      for (x = -H; x < W; x += 22) { c.beginPath(); c.moveTo(x, 0); c.lineTo(x + H, H); c.stroke(); }
    } else if (k === 'waves') {
      for (y = 18; y < H + 20; y += 32) {
        c.beginPath();
        for (x = 0; x <= W; x += 8) { var yy = y + Math.sin(x / 36) * 7; if (x) { c.lineTo(x, yy); } else { c.moveTo(x, yy); } }
        c.stroke();
      }
    } else if (k === 'hills') {
      [[H - 150, 0.5, 90], [H - 95, 1, 60]].forEach(function (h) {
        c.globalAlpha = Math.min(1, al * h[1] * 1.6);
        c.beginPath(); c.moveTo(0, H);
        for (x = 0; x <= W; x += 15) { c.lineTo(x, h[0] + Math.sin(x / h[2]) * 26 + Math.sin(x / 23) * 6); }
        c.lineTo(W, H); c.closePath(); c.fill();
      });
    } else if (k === 'dhaka') {
      /* Nepali Dhaka: a lattice of diamonds, a solid diamond inside, small triangles between */
      var st = 56;
      for (y = 0, i = 0; y < H + st; y += st / 2, i++) {
        for (x = (i % 2) * st / 2; x < W + st; x += st) {
          c.beginPath(); c.moveTo(x, y - 24); c.lineTo(x + 24, y); c.lineTo(x, y + 24); c.lineTo(x - 24, y); c.closePath(); c.stroke();
          c.beginPath(); c.moveTo(x, y - 9); c.lineTo(x + 9, y); c.lineTo(x, y + 9); c.lineTo(x - 9, y); c.closePath(); c.fill();
          c.beginPath(); c.arc(x + st / 2, y, 2.6, 0, Math.PI * 2); c.fill();
        }
      }
    }
    c.restore();
  }
  function photoCircle(c, d, cx, cy, r, ring, ring2, fallBg, fallInk) {
    c.save();
    shadow(c, 26, 10, 0.28);   // vc4: a soft shadow lifts the photo off the card
    if (ring2) { c.beginPath(); c.arc(cx, cy, r + 14, 0, Math.PI * 2); c.fillStyle = ring2; c.fill(); shadow(c, 0); }
    c.beginPath(); c.arc(cx, cy, r + 7, 0, Math.PI * 2); c.fillStyle = ring; c.fill();
    shadow(c, 0);
    c.beginPath(); c.arc(cx, cy, r, 0, Math.PI * 2); c.closePath(); c.clip();
    drawPhoto(c, d, cx - r, cy - r, r * 2, r * 2, fallBg, fallInk);
    c.restore();
  }
  function photoRect(c, d, x, y, w, h, rad, ring, fallBg, fallInk) {
    c.save();
    shadow(c, 26, 10, 0.28);
    rr(c, x - 6, y - 6, w + 12, h + 12, rad + 4); c.fillStyle = ring; c.fill();
    shadow(c, 0);
    rr(c, x, y, w, h, rad); c.clip();
    drawPhoto(c, d, x, y, w, h, fallBg, fallInk);
    c.restore();
  }
  function drawPhoto(c, d, x, y, w, h, fallBg, fallInk) {
    var im = photoSrc(d);
    if (im) {
      var z = d.zoom || 1;
      var sc = Math.max(w / im.width, h / im.height) * z;
      var iw = im.width * sc, ih = im.height * sc;
      c.fillStyle = fallBg; c.fillRect(x, y, w, h);
      var ox = x + (w - iw) / 2 + (d.px || 0) * Math.max((iw - w) / 2, w * 0.25);
      var oy = y + (h - ih) * 0.35 + (d.py || 0) * Math.max((ih - h) / 2, h * 0.25);   // faces sit in the top third
      c.drawImage(im, ox, oy, iw, ih);
    } else {
      c.fillStyle = fallBg; c.fillRect(x, y, w, h);
      txt(c, initials(d.name), x + w / 2, y + h / 2 + Math.min(w, h) * 0.14, w * 0.8, Math.round(Math.min(w, h) * 0.38), '700', fallInk, FL, 'center');
    }
  }
  function qr(c, rows, x, y, size, fg, bg, pad) {
    pad = pad == null ? 10 : pad;
    shadow(c, 16, 5, 0.18);
    rr(c, x - pad, y - pad, size + pad * 2, size + pad * 2, 12); c.fillStyle = bg; c.fill();
    shadow(c, 0);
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
    simple: { ne: 'सजिलो KYC कार्ड', en: 'Simple KYC card', lay: 'simple', cm: '#0f2557', ca: '#ea580c',
      p: { ink: '#0f2557', sub: '#475569', acc: '#ea580c', ic: '#0f2557', icInk: '#fff', chipBg: '#16a34a', chipInk: '#fff', ring: '#0f2557', qrFg: '#0f2557', qrBg: '#fff', head: '#fff', headSub: '#fed7aa', fb: '#dbeafe', fi: '#0f2557' },
      bk: { ink: '#0f172a', sub: '#475569', acc: '#ea580c', chipBg: '#0f2557', chipInk: '#fff', qrFg: '#0f2557', qrBg: '#fff', head: true },
      bg: function (c, side) {
        var hh = side === 'back' ? 150 : 132;
        c.fillStyle = '#ffffff'; c.fillRect(0, 0, W, H);
        c.fillStyle = lin(c, 0, 0, W, 0, ['#0b1d48', '#1e40af']); c.fillRect(0, 0, W, hh);
        c.fillStyle = '#ea580c'; c.fillRect(0, hh, W, 7); c.fillRect(0, H - 14, W, 14);
      } },
    royal: { ne: 'रोयल नेभी', en: 'Royal Navy', lay: 'left', cm: '#0f2557', ca: '#ea580c',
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
    sunrise: { ne: 'सूर्योदय', en: 'Sunrise', lay: 'left', cm: '#f97316',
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
    minimal: { ne: 'सादा सेतो', en: 'Minimal White', lay: 'right', cm: '#0f2557', ca: '#ea580c',
      p: { ink: '#111827', sub: '#6b7280', acc: '#ea580c', ic: '#f3f4f6', icInk: '#0f2557', chipBg: '#0f2557', chipInk: '#fff', ring: '#e5e7eb', qrFg: '#111827', qrBg: '#fff', fb: '#e5e7eb', fi: '#0f2557' },
      bk: { ink: '#111827', sub: '#6b7280', acc: '#ea580c', chipBg: '#111827', chipInk: '#fff', qrFg: '#111827', qrBg: '#fff' },
      bg: function (c) {
        c.fillStyle = '#ffffff'; c.fillRect(0, 0, W, H);
        c.strokeStyle = '#0f2557'; c.lineWidth = 2; c.strokeRect(22, 22, W - 44, H - 44);
        c.fillStyle = '#ea580c'; c.fillRect(22, H - 30, 180, 8);
      } },
    gold: { ne: 'गोल्ड लक्जरी', en: 'Gold Luxe', lay: 'left', cm: '#1c1917', ca: '#d4af37', tint: true, serifName: true,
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
    himalaya: { ne: 'हिमालय', en: 'Himalaya', lay: 'right', cm: '#0c2d5e',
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
    corporate: { ne: 'कर्पोरेट', en: 'Corporate', lay: 'top', cm: '#0f2557', ca: '#ea580c',
      p: { ink: '#0f172a', sub: '#475569', acc: '#ea580c', ic: '#0f2557', icInk: '#fff', chipBg: '#ea580c', chipInk: '#fff', ring: '#fff', ring2: '#0f2557', qrFg: '#0f2557', qrBg: '#fff', head: '#fff', headSub: '#fed7aa', fb: '#dbeafe', fi: '#0f2557' },
      bk: { ink: '#0f172a', sub: '#475569', acc: '#ea580c', chipBg: '#0f2557', chipInk: '#fff', qrFg: '#0f2557', qrBg: '#fff', head: true },
      bg: function (c, side) {
        c.fillStyle = '#ffffff'; c.fillRect(0, 0, W, H);
        c.fillStyle = lin(c, 0, 0, W, 0, ['#0b1d48', '#1e40af']); c.fillRect(0, 0, W, side === 'back' ? 150 : 160);
        c.fillStyle = '#ea580c'; c.fillRect(0, side === 'back' ? 150 : 160, W, 6); c.fillRect(0, H - 14, W, 14);
      } },
    emerald: { ne: 'पन्ना हरियो', en: 'Emerald', lay: 'left', cm: '#065f46', ca: '#fbbf24',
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
    nepal: { ne: 'नेपाल रातो', en: 'Nepal Crimson', lay: 'top', cm: '#b91c1c', ca: '#1e3a8a',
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
    ribbon: { ne: 'रिबन', en: 'Ribbon', lay: 'left', cm: '#0f2557', ca: '#ea580c',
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
    night: { ne: 'रात्रि ग्लो', en: 'Night Glow', lay: 'right', cm: '#312e81', ca: '#fb923c',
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
      } },
    /* ---- vc2 (owner 4 Dec 2026: "light color ma hunu parxa") - six LIGHT designs ---- */
    sky: { ne: 'आकाश', en: 'Sky', lay: 'left', cm: '#1e40af', ca: '#f97316',
      p: { ink: '#0c1f4d', sub: '#475569', acc: '#f97316', ic: '#1e40af', icInk: '#fff', chipBg: '#1e40af', chipInk: '#fff', ring: '#fff', ring2: '#93c5fd', qrFg: '#0c1f4d', qrBg: '#fff', panelInk: '#1e3a8a', fb: '#bfdbfe', fi: '#1e40af' },
      bk: { ink: '#0c1f4d', sub: '#475569', acc: '#f97316', chipBg: '#1e40af', chipInk: '#fff', qrFg: '#0c1f4d', qrBg: '#fff' },
      bg: function (c, side) {
        c.fillStyle = lin(c, 0, 0, 0, H, ['#dbeafe', '#eff6ff', '#ffffff']); c.fillRect(0, 0, W, H);
        function cloud(x, y, s) {
          c.beginPath(); c.arc(x, y, 34 * s, 0, Math.PI * 2); c.arc(x + 40 * s, y - 16 * s, 44 * s, 0, Math.PI * 2);
          c.arc(x + 88 * s, y, 32 * s, 0, Math.PI * 2); c.rect(x, y - 4 * s, 88 * s, 36 * s); c.fill();
        }
        c.fillStyle = 'rgba(255,255,255,.85)';
        if (side === 'back') { cloud(700, 70, 0.9); cloud(40, H - 40, 1.1); }
        else {
          cloud(820, 560, 1.2); cloud(360, 70, 0.6);
          rr(c, 40, 40, 320, H - 80, 34); c.fillStyle = 'rgba(255,255,255,.7)'; c.fill();
        }
        c.fillStyle = lin(c, 0, 0, W, 0, ['#1e40af', '#3b82f6']); c.fillRect(0, H - 12, W, 12);
        c.fillStyle = '#f97316'; c.fillRect(0, H - 18, 380, 6);
      } },
    pearl: { ne: 'मोती सेतो', en: 'Pearl', lay: 'right', cm: '#0f2557', ca: '#c2410c',
      p: { ink: '#0f172a', sub: '#57534e', acc: '#c2410c', ic: '#0f2557', icInk: '#fff', chipBg: '#0f2557', chipInk: '#fff', ring: '#fde7d4', qrFg: '#0f2557', qrBg: '#fff', fb: '#fde7d4', fi: '#c2410c' },
      bk: { ink: '#0f172a', sub: '#57534e', acc: '#c2410c', chipBg: '#0f2557', chipInk: '#fff', qrFg: '#0f2557', qrBg: '#fff' },
      bg: function (c, side) {
        c.fillStyle = lin(c, 0, 0, W, H, ['#ffffff', '#fffaf5', '#fdf2f8']); c.fillRect(0, 0, W, H);
        c.globalAlpha = 0.55;
        c.fillStyle = lin(c, 0, H, W, H - 120, ['#fed7aa', '#fbcfe8']);
        c.beginPath(); c.moveTo(0, H); c.lineTo(0, H - 46); c.bezierCurveTo(300, H - 110, 640, H - 10, W, H - 90); c.lineTo(W, H); c.closePath(); c.fill();
        c.globalAlpha = 1;
        c.strokeStyle = '#c2410c'; c.lineWidth = 2;
        c.beginPath(); c.moveTo(0, H - 58); c.bezierCurveTo(300, H - 122, 640, H - 22, W, H - 102); c.stroke();
        if (side !== 'back') { c.fillStyle = '#0f2557'; c.fillRect(0, 0, W, 8); }
      } },
    mint: { ne: 'पुदिना', en: 'Mint', lay: 'left', cm: '#0f766e', ca: '#f59e0b',
      p: { ink: '#134e4a', sub: '#475569', acc: '#0d9488', ic: '#0f766e', icInk: '#fff', chipBg: '#f59e0b', chipInk: '#134e4a', ring: '#fff', ring2: '#14b8a6', qrFg: '#134e4a', qrBg: '#fff', panelInk: '#0f766e', fb: '#99f6e4', fi: '#134e4a' },
      bk: { ink: '#134e4a', sub: '#475569', acc: '#0d9488', chipBg: '#0f766e', chipInk: '#fff', qrFg: '#134e4a', qrBg: '#fff' },
      bg: function (c, side) {
        c.fillStyle = lin(c, 0, 0, W, H, ['#f0fdfa', '#ffffff']); c.fillRect(0, 0, W, H);
        c.fillStyle = '#ccfbf1';
        if (side === 'back') { c.beginPath(); c.arc(W + 40, -40, 260, 0, Math.PI * 2); c.fill(); }
        else { c.beginPath(); c.arc(200, 270, 250, 0, Math.PI * 2); c.fill(); }
        c.strokeStyle = '#14b8a6'; c.lineWidth = 3;
        c.beginPath(); c.arc(W, H, 150, Math.PI, Math.PI * 1.5); c.stroke();
        c.beginPath(); c.arc(W, H, 120, Math.PI, Math.PI * 1.5); c.stroke();
        c.fillStyle = '#f59e0b'; c.fillRect(0, H - 8, W, 8);
      } },
    peach: { ne: 'आरु', en: 'Peach', lay: 'right', cm: '#ea580c', ca: '#0f2557',
      p: { ink: '#431407', sub: '#57534e', acc: '#ea580c', ic: '#ea580c', icInk: '#fff', chipBg: '#0f2557', chipInk: '#fff', ring: '#fff', qrFg: '#431407', qrBg: '#fff', fb: '#fed7aa', fi: '#9a3412' },
      bk: { ink: '#431407', sub: '#57534e', acc: '#ea580c', chipBg: '#0f2557', chipInk: '#fff', qrFg: '#431407', qrBg: '#fff' },
      bg: function (c) {
        c.fillStyle = lin(c, 0, 0, 0, H, ['#fff7ed', '#ffffff']); c.fillRect(0, 0, W, H);
        c.globalAlpha = 0.5; c.fillStyle = '#fed7aa'; c.beginPath(); c.arc(W - 40, 30, 230, 0, Math.PI * 2); c.fill();
        c.globalAlpha = 0.3; c.fillStyle = '#fdba74'; c.beginPath(); c.arc(70, H + 20, 170, 0, Math.PI * 2); c.fill();
        c.globalAlpha = 1;
        c.fillStyle = '#0f2557'; c.fillRect(0, H - 8, W, 8);
      } },
    lavender: { ne: 'ल्याभेन्डर', en: 'Lavender', lay: 'top', cm: '#6d28d9', ca: '#db2777',
      p: { ink: '#2e1065', sub: '#57534e', acc: '#7c3aed', ic: '#6d28d9', icInk: '#fff', chipBg: '#db2777', chipInk: '#fff', ring: '#fff', ring2: '#c4b5fd', qrFg: '#2e1065', qrBg: '#fff', head: '#2e1065', headSub: '#7c3aed', fb: '#ede9fe', fi: '#6d28d9' },
      bk: { ink: '#2e1065', sub: '#57534e', acc: '#7c3aed', chipBg: '#6d28d9', chipInk: '#fff', qrFg: '#2e1065', qrBg: '#fff' },
      bg: function (c, side) {
        var hh = side === 'back' ? 150 : 160;
        c.fillStyle = '#ffffff'; c.fillRect(0, 0, W, H);
        c.fillStyle = lin(c, 0, 0, W, 0, ['#ede9fe', '#fce7f3']); c.fillRect(0, 0, W, hh);
        c.strokeStyle = '#7c3aed'; c.lineWidth = 3;
        c.beginPath(); c.moveTo(0, hh); c.bezierCurveTo(300, hh + 18, 700, hh - 18, W, hh); c.stroke();
        c.fillStyle = '#db2777'; c.fillRect(0, H - 10, W, 10);
      } },
    champagne: { ne: 'शैम्पेन सुनौलो', en: 'Champagne', lay: 'left', serifName: true, cm: '#b45309',
      p: { ink: '#422006', sub: '#57534e', acc: '#b45309', ic: '#b45309', icInk: '#fff', chipBg: '#b45309', chipInk: '#fff', ring: '#d4a24c', ring2: '#fef3c7', qrFg: '#422006', qrBg: '#fff', panelInk: '#92400e', fb: '#fde68a', fi: '#92400e' },
      bk: { ink: '#422006', sub: '#57534e', acc: '#b45309', chipBg: '#b45309', chipInk: '#fff', qrFg: '#422006', qrBg: '#fff' },
      bg: function (c) {
        c.fillStyle = lin(c, 0, 0, W, H, ['#fffbeb', '#fef3c7', '#fffbeb']); c.fillRect(0, 0, W, H);
        c.strokeStyle = '#d4a24c'; c.lineWidth = 3; c.strokeRect(18, 18, W - 36, H - 36);
        c.lineWidth = 1; c.strokeRect(28, 28, W - 56, H - 56);
        [[28, 28], [W - 28, 28], [28, H - 28], [W - 28, H - 28]].forEach(function (q) {
          c.save(); c.translate(q[0], q[1]); c.rotate(Math.PI / 4); c.fillStyle = '#b45309'; c.fillRect(-6, -6, 12, 12); c.restore();
        });
      } }
  };
  var ORDER = (B.tpls && B.tpls.length) ? B.tpls : Object.keys(T);

  /* ---------------- the front ---------------- */
  /* vc5: the front carries ONE number (the WhatsApp one, drawn big by numBlock); the office is the only
     other line, and it may be hidden. Mobile / website rows are gone from the front. */
  function rows(d) {
    var r = [];
    if (d.office && !hid(d, 'office')) { r.push(['pin', d.office]); }
    return r;
  }
  function waNum(d) { return d.wa ? prettyWa(d.wa) : (d.phone || ''); }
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
  /* vc5: the ONE number on the front - the person's WhatsApp - big, with the WhatsApp mark */
  function numBlock(c, d, p, x, y, maxW, size) {
    var num = waNum(d);
    if (!num) { return; }
    var r = Math.round(size * 0.62);
    icon(c, d.wa ? 'wa' : 'phone', x + r, y - size * 0.34, r, p.ic, p.icInk);
    txt(c, num, x + r * 2 + 14, y, maxW - r * 2 - 14, size, '800', p.ink, FL, 'left', Math.round(size * 0.7));
  }
  /* vc5: the WhatsApp QR is on every card, big - it cannot be hidden */
  function qrBlock(c, d, p, x, y, size) {
    qr(c, d.waQr, x, y, size, p.qrFg, p.qrBg, 12);
    txt(c, d.wa ? 'Scan · WhatsApp' : 'Scan · Website', x + size / 2, y + size + 40, size + 40, 21, '700', p.sub, FL, 'center');
  }
  function brandLine(c, d, p, x, y, maxW, dark) {
    var lw = logo(c, d, x, y, 62, dark ? 'dark' : '');
    txt(c, CO.name || 'S HARI GLOBAL', x + lw + 16, y + 40, maxW - lw - 16, 34, '700', p.ink, FS);
    txt(c, d.tagline, x + lw + 18, y + 66, maxW - lw - 18, 17, '500', p.sub, hasDeva(d.tagline) ? FD : FL);
  }
  function isSerif(d, t) { return d.nf === 'serif' || (d.nf !== 'sans' && !!t.serifName); }
  function nameBlock(c, d, p, x, y, maxW, serif) {
    var ns = d.ns || 1;
    txt(c, d.name, x, y, maxW, Math.round(62 * ns), '800', p.ink, hasDeva(d.name) ? FD : (serif ? FS : FL), 'left', Math.round(32 * ns));
    if (!hid(d, 'desig')) { txt(c, d.designation, x, y + 44, maxW, 25, '600', p.acc, hasDeva(d.designation) ? FD : FL); }
  }
  function front(c, t, d) {
    var p = t.p;
    t.bg(c, 'front');
    pattern(c, d, t, 'front');
    if (t.lay === 'simple') {
      var lw0 = logo(c, d, 44, 30, 70, 'white');
      txt(c, CO.name || 'S HARI GLOBAL', 44 + lw0 + 30, 78, 600, 40, '700', p.head, FS);
      txt(c, d.tagline, 44 + lw0 + 32, 108, 600, 18, '500', p.headSub, hasDeva(d.tagline) ? FD : FL);
      photoRect(c, d, 56, 176, 236, 300, 22, p.ring, p.fb, p.fi);
      var nx = 322, nw = 770 - nx;
      txt(c, d.name, nx, 258, nw, Math.round(60 * (d.ns || 1)), '800', p.ink, hasDeva(d.name) ? FD : (d.nf === 'serif' ? FS : FL), 'left', 30);
      c.fillStyle = p.acc; c.fillRect(nx, 286, 110, 6);
      numBlock(c, d, p, nx, 368, nw, 46);
      if (d.kyc === 'verified') { chip(c, '✓ KYC Verified', nx, 418, 50, p.chipBg, p.chipInk, 22); }
      qrBlock(c, d, p, 792, 178, 210);
      return;
    }
    if (t.lay === 'left') {
      photoCircle(c, d, 200, 255, 138, p.ring, p.ring2, p.fb, p.fi);
      if (d.code && !hid(d, 'code')) {
        chip(c, d.code, 200, 432, 46, p.chipBg, p.chipInk, 22, 'center');
        txt(c, 'Agent / Staff ID', 200, 512, 300, 16, '500', p.panelInk || p.sub, FL, 'center');
      }
      var x = 450, right = 1010;
      brandLine(c, d, p, x, 34, right - x, !!p.dark);
      c.fillStyle = p.acc; c.fillRect(x, 124, 90, 4);
      nameBlock(c, d, p, x, 196, right - x, isSerif(d, t));
      numBlock(c, d, p, x, 306, right - x, 44);
      drawRows(c, d, p, x, 384, 54, 760 - x, 21);
      qrBlock(c, d, p, 802, 334, 196);
      return;
    }
    if (t.lay === 'right') {
      var xr = 64, rr0 = 760;
      brandLine(c, d, p, xr, 44, rr0 - xr, !!p.dark);
      c.fillStyle = p.acc; c.fillRect(xr, 136, 90, 4);
      nameBlock(c, d, p, xr, 212, rr0 - xr, isSerif(d, t));
      if (d.code && !hid(d, 'code')) { chip(c, d.code, xr, 276, 42, p.chipBg, p.chipInk, 20); }
      numBlock(c, d, p, xr, 392, rr0 - xr, 46);
      drawRows(c, d, p, xr, 466, 50, rr0 - xr, 21);
      photoRect(c, d, 806, 36, 188, 214, 20, p.ring, p.fb, p.fi);
      qrBlock(c, d, p, 800, 300, 200);
      return;
    }
    /* top band */
    var lw = logo(c, d, 44, 40, 78, 'white');
    txt(c, CO.name || 'S HARI GLOBAL', 44 + lw + 30, 92, 560, 42, '700', p.head || '#fff', FS);
    txt(c, d.tagline, 44 + lw + 32, 124, 560, 18, '500', p.headSub || '#e2e8f0', hasDeva(d.tagline) ? FD : FL);
    if (d.code && !hid(d, 'code')) { chip(c, d.code, 1010, 56, 46, p.chipBg, p.chipInk, 21, 'right'); }
    photoCircle(c, d, 160, 362, 116, p.ring, p.ring2, p.fb, p.fi);
    nameBlock(c, d, p, 310, 282, 450, isSerif(d, t));
    numBlock(c, d, p, 310, 394, 450, 44);
    drawRows(c, d, p, 310, 462, 50, 450, 21);
    qrBlock(c, d, p, 788, 210, 228);
  }

  /* ---------------- the back ---------------- */
  function back(c, t, d) {
    var p = t.bk;
    t.bg(c, 'back');
    pattern(c, d, t, 'back');
    /* vc4: a big faint logo behind the back side */
    var wm = p.dark ? d.logoW : d.logo;
    if (wm) { var wh = 230, ww = wh * wm.width / wm.height; c.save(); c.globalAlpha = p.dark ? 0.07 : 0.05; c.drawImage(wm, W - ww - 30, H - wh - 70, ww, wh); c.restore(); }
    var headY = 34;
    var lw = logo(c, d, 50, headY, 80, p.dark ? 'dark' : (p.head ? 'white' : ''));
    var hc = p.head ? '#fff' : p.ink;
    txt(c, CO.name || 'S HARI GLOBAL', 50 + lw + 26, headY + 46, 600, 44, '700', hc, FS);
    txt(c, (d.legal || '') + (CO.service ? ' · ' + CO.service : ''), 50 + lw + 28, headY + 76, 620, 17, '500', p.head ? '#e2e8f0' : p.sub, FL);
    var offs = (d.offs || []).slice(0, 6);   // vc5: six office lines, the CEO's one of them
    var buses = (d.bus || []).slice(0, 4);   // vc5: the 4 buses are on every card
    var top = 196;
    /* vc5: six office lines in two columns of three (one column when there are 3 or fewer) */
    function offLines(x0, colW, step, lab, num) {
      var per = offs.length > 3 ? Math.ceil(offs.length / 2) : 3;
      offs.forEach(function (o, i) {
        var col = Math.floor(i / per), row = i % per;
        var x = x0 + col * (colW + 18), y = top + 36 + row * step;
        txt(c, o.label, x, y, colW, lab, '600', p.sub, hasDeva(o.label) ? FD : FL);
        txt(c, o.phone, x, y + num + 4, colW, num, '800', p.ink, FL);
      });
    }
    if (buses.length) {
      txt(c, 'कार्यालय · Offices', 50, top, 470, 21, '700', p.acc, FD);
      offLines(50, 226, 80, 16, 24);
      var bx = 556, bw = 270;
      /* vc5: the buses a little smaller than the offices */
      txt(c, 'हाम्रा बसहरू · Our buses', bx, top, bw, 19, '700', p.acc, FD);
      buses.forEach(function (b, i) {
        var y = top + 34 + i * 60;
        var cw = b.code ? chip(c, b.code, bx, y - 16, 24, p.chipBg, p.chipInk, 12) : -10;
        txt(c, b.name, bx + cw + 8, y, bw - cw - 8, 14, '600', p.sub, hasDeva(b.name) ? FD : FL);
        txt(c, b.phone, bx, y + 26, bw, 19, '700', p.ink, FL);
      });
    } else {
      txt(c, 'कार्यालय · Offices', 50, top, 780, 21, '700', p.acc, FD);
      offLines(50, 380, 80, 17, 28);
    }
    /* vc5: the website QR on every back */
    qr(c, d.webQr, 862, 200, 150, p.qrFg, p.qrBg, 10);
    txt(c, 'Website · Book online', 937, 396, 190, 16, '600', p.sub, FL, 'center');
    txt(c, d.web || CO.web, 937, 422, 200, 19, '800', p.ink, FL, 'center');
    c.fillStyle = p.acc; c.globalAlpha = 0.6; c.fillRect(50, 492, W - 100, 2); c.globalAlpha = 1;
    /* sig1 (5 Dec 2026, owner): the director's signature bottom-right, the address + web lines move left of it */
    var cx = W / 2, cw = W - 100;
    if (d.sign) {
      var sh = 56, sw = Math.min(210, sh * d.sign.width / d.sign.height), sx = W - 60 - 210;
      c.drawImage(d.sign, sx + (210 - sw) / 2, 500, sw, sh);
      c.fillStyle = p.sub; c.globalAlpha = 0.7; c.fillRect(sx, 560, 210, 1.5); c.globalAlpha = 1;
      txt(c, CO.signName || 'Authorised signatory', sx + 105, 580, 230, 13, '600', p.sub, FL, 'center');
      cx = (50 + sx - 20) / 2; cw = sx - 70;
    }
    txt(c, d.addr || '', cx, 526, cw, 16, '500', p.sub, hasDeva(d.addr) ? FD : FL, 'center');
    txt(c, [d.web || CO.web, d.email].filter(Boolean).join('  ·  '), cx, 556, cw, 17, '600', p.ink, FL, 'center');
  }

  /* ---------------- card data ---------------- */
  var LOGO = '/assets/img/logo-mark-tm.png', LOGOW = '/assets/img/logo-mark-tmw.png';
  /* vc2: owner wants LIGHT cards - an agent with no saved design starts on Himalaya (light) */
  function autoTpl(p) { return p.kyc === 'verified' ? 'simple' : (p.np ? 'nepal' : (p.agent ? 'himalaya' : 'corporate')); }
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
    d.buses = 1;   // vc5: the 4 buses are on every card
    ['px', 'py', 'br', 'ct', 'sat', 'ns', 'rot'].forEach(function (k) { if (edit[k] != null && edit[k] !== '' && !isNaN(edit[k])) { d[k] = Number(edit[k]); } });
    ['c1', 'c2', 'nf', 'pt'].forEach(function (k) { if (typeof edit[k] === 'string' && edit[k]) { d[k] = edit[k]; } });
    d.hide = Array.isArray(edit.hide) ? edit.hide.filter(function (k) { return ['office', 'code', 'desig'].indexOf(k) >= 0; }) : [];
    d.offs = Array.isArray(edit.offs) ? edit.offs : (CO.offices || []);
    d.bus = Array.isArray(edit.bus) ? edit.bus : (CO.buses || []);
    d.legal = edit.legal || CO.legal || '';
    d.addr = edit.addr || CO.address || '';
    d.email = edit.email || CO.email || '';
    d.kyc = p.kyc || 'none';
    var waTxt = d.wa ? 'https://wa.me/' + String(d.wa).replace(/\D/g, '') : (CO.webUrl || '');
    var webUrl = d.web ? 'https://' + String(d.web).replace(/^https?:\/\//, '') : (CO.webUrl || '');
    return Promise.all([fontsReady, loadImg(p.photo), loadImg(LOGO), loadImg(LOGOW), loadQr(waTxt), loadQr(webUrl), loadImg(CO.sign || '')]).then(function (a) {
      d.photoImg = a[1]; d.logo = a[2]; d.logoW = a[3] || a[2]; d.waQr = a[4]; d.webQr = a[5]; d.sign = a[6];
      return d;
    });
  }
  function paint(canvas, tplKey, d, side, scale) {
    var t = T[tplKey] || T.royal;
    var c = canvas.getContext('2d');
    scale = scale || canvas.width / W;
    c.setTransform(scale, 0, 0, scale, 0, 0);
    c.clearRect(0, 0, W, H);
    CMAP = buildMap(t, d.c1, d.c2);
    try { (side === 'back' ? back : front)(wrapCtx(c), t, d); } catch (err) { if (window.console) { console.error('vcard draw', err); } }
    CMAP = null;
    c.setTransform(1, 0, 0, 1, 0, 0);
  }
  /* vc5: downloads at 2x = 2100x1200 px (600 dpi on a 3.5x2 inch card, above Full HD) */
  var EX = 2;
  function fileName(d, part, ext) {
    var n = String(d.name || 'card').replace(/[^A-Za-z0-9ऀ-ॿ]+/g, '-').replace(/^-+|-+$/g, '') || 'card';
    return 'SHari-VisitingCard-' + n + (d.code ? '-' + String(d.code).replace(/[^A-Za-z0-9-]+/g, '') : '') + '-' + part + '.' + (ext || 'png');
  }
  function saveBlob(b, name) {
    var a = document.createElement('a');
    a.href = URL.createObjectURL(b); a.download = name;
    document.body.appendChild(a); a.click();
    setTimeout(function () { URL.revokeObjectURL(a.href); a.remove(); }, 1500);
  }
  function hiRes(tplKey, d, side) {
    var cv = document.createElement('canvas');
    cv.width = W * EX; cv.height = H * EX;
    var c = cv.getContext('2d');
    c.fillStyle = '#ffffff'; c.fillRect(0, 0, cv.width, cv.height);   // JPG / PDF have no see-through corners
    var f = document.createElement('canvas'); f.width = cv.width; f.height = cv.height;
    paint(f, tplKey, d, side);
    c.drawImage(f, 0, 0);
    return cv;
  }
  function download(canvas, name, jpg) {
    return new Promise(function (res) {
      canvas.toBlob(function (b) {
        if (!b) { res(false); return; }
        saveBlob(b, name); res(true);
      }, jpg ? 'image/jpeg' : 'image/png', jpg ? 0.95 : undefined);
    });
  }
  function both(tplKey, d) {
    var gap = 40 * EX;
    var cv = document.createElement('canvas');
    cv.width = W * EX; cv.height = H * EX * 2 + gap;
    var c = cv.getContext('2d');
    c.fillStyle = '#ffffff'; c.fillRect(0, 0, cv.width, cv.height);
    c.drawImage(hiRes(tplKey, d, 'front'), 0, 0); c.drawImage(hiRes(tplKey, d, 'back'), 0, H * EX + gap);
    return cv;
  }
  /* vc5: a print-ready PDF - page 1 front, page 2 back, each exactly 3.5 x 2 inch (252 x 144 pt),
     the card as a 600 dpi JPEG. Written by hand: a PDF is a few text objects + the JPEG bytes. */
  function jpegBytes(cv) {
    return new Promise(function (res) {
      cv.toBlob(function (b) {
        if (!b) { res(null); return; }
        b.arrayBuffer().then(function (ab) { res({ bytes: new Uint8Array(ab), w: cv.width, h: cv.height }); }, function () { res(null); });
      }, 'image/jpeg', 0.95);
    });
  }
  function makePdf(imgs) {
    var enc = new TextEncoder(), chunks = [], pos = 0, xref = [];
    function put(x) { var b = typeof x === 'string' ? enc.encode(x) : x; chunks.push(b); pos += b.length; }
    function obj(n, body) { xref[n] = pos; put(n + ' 0 obj\n' + body + '\nendobj\n'); }
    put('%PDF-1.4\n%âãÏÓ\n');
    var kids = imgs.map(function (im, i) { return (3 + i * 3) + ' 0 R'; });
    obj(1, '<< /Type /Catalog /Pages 2 0 R >>');
    obj(2, '<< /Type /Pages /Kids [' + kids.join(' ') + '] /Count ' + imgs.length + ' >>');
    imgs.forEach(function (im, i) {
      var pg = 3 + i * 3, ct = pg + 1, ix = pg + 2, cs = 'q 252 0 0 144 0 0 cm /Im' + i + ' Do Q';
      obj(pg, '<< /Type /Page /Parent 2 0 R /MediaBox [0 0 252 144] /TrimBox [0 0 252 144] /Resources << /XObject << /Im' + i + ' ' + ix + ' 0 R >> >> /Contents ' + ct + ' 0 R >>');
      obj(ct, '<< /Length ' + cs.length + ' >>\nstream\n' + cs + '\nendstream');
      xref[ix] = pos;
      put(ix + ' 0 obj\n<< /Type /XObject /Subtype /Image /Width ' + im.w + ' /Height ' + im.h + ' /ColorSpace /DeviceRGB /BitsPerComponent 8 /Filter /DCTDecode /Length ' + im.bytes.length + ' >>\nstream\n');
      put(im.bytes); put('\nendstream\nendobj\n');
    });
    var info = 3 + imgs.length * 3;
    obj(info, '<< /Title (S Hari Global - visiting card) /Creator (S Hari Global) >>');
    var start = pos, x = 'xref\n0 ' + (info + 1) + '\n0000000000 65535 f \n';
    for (var k = 1; k <= info; k++) { x += ('0000000000' + xref[k]).slice(-10) + ' 00000 n \n'; }
    put(x);
    put('trailer\n<< /Size ' + (info + 1) + ' /Root 1 0 R /Info ' + info + ' 0 R >>\nstartxref\n' + start + '\n%%EOF\n');
    return new Blob(chunks, { type: 'application/pdf' });
  }
  function pdf(tplKey, d) {
    return Promise.all([jpegBytes(hiRes(tplKey, d, 'front')), jpegBytes(hiRes(tplKey, d, 'back'))]).then(function (a) {
      if (!a[0] || !a[1]) { return false; }
      saveBlob(makePdf(a), fileName(d, 'print', 'pdf'));
      return true;
    });
  }
  window.SHG_VC_PDF = makePdf;   // tests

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
        '<button type="button" class="vc-btn vc-b2" data-act="png">⬇ PNG</button>' +
        '<button type="button" class="vc-btn vc-b1" data-act="pdf" title="छाप्न तयार PDF · print-ready PDF">🖨 PDF</button>' + kycBtns(p) + '</div></td></tr>';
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
      if (act && (act.getAttribute('data-act') === 'png' || act.getAttribute('data-act') === 'pdf')) {
        var isPdf = act.getAttribute('data-act') === 'pdf';
        act.disabled = true;
        cardData(p, p.edit).then(function (d) { return isPdf ? pdf(tplOf(p), d) : download(both(tplOf(p), d), fileName(d, 'front-back')); })
          .then(function () { act.disabled = false; });
      }
    });
  }
  var q = $('vcQ');
  if (q) { q.addEventListener('input', applyFilter); }

  /* ---------------- vc5: everyone's cards in ONE zip ("sab banayera") ----------------
     A plain stored ZIP (JPG is already compressed), built in the browser - nothing new on the server. */
  var CRC = (function () {
    var t = [], c, n, k;
    for (n = 0; n < 256; n++) { c = n; for (k = 0; k < 8; k++) { c = c & 1 ? 0xEDB88320 ^ (c >>> 1) : c >>> 1; } t[n] = c >>> 0; }
    return t;
  })();
  function crc32(u8) { var c = 0xFFFFFFFF; for (var i = 0; i < u8.length; i++) { c = CRC[(c ^ u8[i]) & 0xFF] ^ (c >>> 8); } return (c ^ 0xFFFFFFFF) >>> 0; }
  function zipBlob(files) {
    var parts = [], cen = [], off = 0, now = new Date();
    var tm = (now.getHours() << 11) | (now.getMinutes() << 5) | (now.getSeconds() >> 1);
    var dt = ((now.getFullYear() - 1980) << 9) | ((now.getMonth() + 1) << 5) | now.getDate();
    files.forEach(function (f) {
      var nm = new TextEncoder().encode(f.name), crc = crc32(f.data), sz = f.data.length;
      var h = new DataView(new ArrayBuffer(30));
      h.setUint32(0, 0x04034b50, true); h.setUint16(4, 20, true); h.setUint16(6, 0x0800, true); h.setUint16(8, 0, true);
      h.setUint16(10, tm, true); h.setUint16(12, dt, true); h.setUint32(14, crc, true); h.setUint32(18, sz, true); h.setUint32(22, sz, true);
      h.setUint16(26, nm.length, true); h.setUint16(28, 0, true);
      parts.push(h, nm, f.data);
      var e = new DataView(new ArrayBuffer(46));
      e.setUint32(0, 0x02014b50, true); e.setUint16(4, 20, true); e.setUint16(6, 20, true); e.setUint16(8, 0x0800, true); e.setUint16(10, 0, true);
      e.setUint16(12, tm, true); e.setUint16(14, dt, true); e.setUint32(16, crc, true); e.setUint32(20, sz, true); e.setUint32(24, sz, true);
      e.setUint16(28, nm.length, true); e.setUint32(42, off, true);
      cen.push(e, nm);
      off += 30 + nm.length + sz;
    });
    var cs = 0;
    cen.forEach(function (x) { cs += x.byteLength; });
    var end = new DataView(new ArrayBuffer(22));
    end.setUint32(0, 0x06054b50, true); end.setUint16(8, files.length, true); end.setUint16(10, files.length, true);
    end.setUint32(12, cs, true); end.setUint32(16, off, true);
    return new Blob(parts.concat(cen, [end]), { type: 'application/zip' });
  }
  function pngBytes(cv) {
    return new Promise(function (res) {
      cv.toBlob(function (b) { if (!b) { res(null); return; } b.arrayBuffer().then(function (ab) { res(new Uint8Array(ab)); }); }, 'image/jpeg', 0.95);   // 2100 px wide, press quality, ~5x smaller than PNG
    });
  }
  var allBtn = $('vcAll');
  if (allBtn) {
    allBtn.addEventListener('click', function () {
      var list = people.filter(function (p) { var tr = body && body.querySelector('tr[data-id="' + p.id + '"]'); return !tr || tr.style.display !== 'none'; });
      if (!list.length || !confirm(list.length + ' जनाको कार्ड (अगाडि + पछाडि) एउटै ZIP मा बनाउने? · Make ' + list.length + ' cards in one ZIP?')) { return; }
      var label = allBtn.textContent, files = [], seen = {}, i = 0;
      allBtn.disabled = true;
      (function next() {
        if (i >= list.length) {
          var a = document.createElement('a');
          a.href = URL.createObjectURL(zipBlob(files));
          a.download = 'SHari-VisitingCards-' + new Date().toISOString().slice(0, 10) + '.zip';
          document.body.appendChild(a); a.click();
          setTimeout(function () { URL.revokeObjectURL(a.href); a.remove(); }, 4000);
          allBtn.disabled = false; allBtn.textContent = label;
          return;
        }
        var p = list[i++];
        allBtn.textContent = '⏳ ' + i + ' / ' + list.length;
        cardData(p, p.edit).then(function (d) { return pngBytes(both(tplOf(p), d)).then(function (u8) { return [d, u8]; }); })
          .then(function (r) {
            if (r[1]) {
              var nm = fileName(r[0], 'front-back', 'jpg');
              if (seen[nm]) { nm = nm.replace(/\.jpg$/, '-' + p.id + '.jpg'); }
              seen[nm] = 1;
              files.push({ name: nm, data: r[1] });
            }
          })
          .catch(function () {})
          .then(function () { setTimeout(next, 0); });
      })();
    });
  }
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
  var NUMS = [['zoom', 1], ['px', 0], ['py', 0], ['br', 1], ['ct', 1], ['sat', 1], ['ns', 1]];
  var col = { c1: '', c2: '' }, rot = 0, pt = '';
  var tplBox = $('vcTpls');
  function qsa(sel, root) { return Array.prototype.slice.call((root || document).querySelectorAll(sel)); }
  function msg(t, ok) { var m = $('vcMsg'); m.textContent = t; m.style.color = ok === false ? '#b91c1c' : '#15803d'; }

  /* vc2: the colour swatches */
  /* vc3 (owner 4 Dec 2026: "color haru ekdam ramro top 10 visiting card bata"): the ten colour pairs the best
     business cards use - each = main colour + second colour, with a name. Swatches = the same family of shades. */
  var MAIN = ['#0b2545', '#1d4ed8', '#0c4a6e', '#065f46', '#0f766e', '#800020', '#4c1d95', '#1f2937', '#111111', '#7c2d12', '#334155'];
  var SECOND = ['#c9a227', '#d4af37', '#f97316', '#ff6b5b', '#14b8a6', '#38bdf8', '#b76e79', '#eab308', '#c0c0c0', '#16a34a', '#db2777'];
  var PAIRS = [['मूल', 'Original', '', ''],
    ['नेभी + सुन', 'Navy & Gold', '#0b2545', '#c9a227'],
    ['कालो + सुन', 'Black & Gold', '#111111', '#d4af37'],
    ['नीलो + सुन्तला', 'Royal & Orange', '#1d4ed8', '#f97316'],
    ['पन्ना + सुन', 'Emerald & Gold', '#065f46', '#d4af37'],
    ['बर्गन्डी + सुन', 'Burgundy & Gold', '#800020', '#c9a227'],
    ['टिल + कोरल', 'Teal & Coral', '#0f766e', '#ff6b5b'],
    ['चारकोल + टिल', 'Charcoal & Teal', '#1f2937', '#14b8a6'],
    ['बैजनी + सुन', 'Royal Purple & Gold', '#4c1d95', '#eab308'],
    ['मध्यरात + आकाश', 'Midnight & Sky', '#0c4a6e', '#38bdf8'],
    ['स्लेट + रोज गोल्ड', 'Slate & Rose gold', '#334155', '#b76e79']];
  function buildColours() {
    var sw = function (k, list) {
      return '<button type="button" class="vc-dot vc-dot-org" data-c="" data-k="' + k + '" title="मूल रङ · Original">orig</button>' +
        list.map(function (h) { return '<button type="button" class="vc-dot" data-c="' + h + '" data-k="' + k + '" style="background:' + h + '" title="' + h + '"></button>'; }).join('') +
        '<label class="vc-pick" title="आफ्नै रङ · Any colour"><input type="color" data-k="' + k + '" value="' + list[0] + '" aria-label="Any colour"></label>';
    };
    if ($('vcSw1')) { $('vcSw1').innerHTML = sw('c1', MAIN); }
    if ($('vcSw2')) { $('vcSw2').innerHTML = sw('c2', SECOND); }
    if ($('vcPats')) {
      $('vcPats').innerHTML = PATTERNS.map(function (q) {
        return '<button type="button" class="vc-pat" data-pt="' + q[0] + '"><canvas width="96" height="56"></canvas>' + esc(q[1]) + '<small>' + esc(q[2]) + '</small></button>';
      }).join('');
    }
    if ($('vcPairs')) {
      $('vcPairs').innerHTML = PAIRS.map(function (q, i) {
        var chip = q[2] ? '<span class="vc-pc"><i style="background:' + q[2] + '"></i><i style="background:' + q[3] + '"></i></span>'
                        : '<span class="vc-pc"><i class="vc-dot-org"></i></span>';
        return '<button type="button" class="vc-pair" data-pair="' + i + '">' + chip + '<span class="vc-pn">' + (i ? i + '. ' : '') + esc(q[0]) + '<small>' + esc(q[1]) + '</small></span></button>';
      }).join('');
    }
  }
  function markPats() {
    qsa('.vc-pat').forEach(function (b) {
      b.classList.toggle('on', b.getAttribute('data-pt') === pt);
      var cv = b.querySelector('canvas'), x = cv.getContext('2d'), t = T[curTpl] || T.royal;
      x.setTransform(0.3, 0, 0, 0.3, 0, b.getAttribute('data-pt') === 'hills' ? 56 - H * 0.3 : 0);   // a zoomed corner (hills: the bottom one)
      x.fillStyle = t.p.dark ? '#1e293b' : '#ffffff'; x.fillRect(0, 0, W, H);
      CMAP = buildMap(t, col.c1, col.c2);
      var keep = t.p.dark;
      pattern(wrapCtx(x), { pt: b.getAttribute('data-pt') }, { p: { acc: t.p.acc, dark: keep }, bk: t.bk }, 'front', 7);
      CMAP = null;
      x.setTransform(1, 0, 0, 1, 0, 0);
    });
  }
  function markColours() {
    markPats();
    qsa('.vc-dot').forEach(function (b) { b.classList.toggle('on', (col[b.getAttribute('data-k')] || '') === b.getAttribute('data-c')); });
    qsa('.vc-pair').forEach(function (b) { var q = PAIRS[+b.getAttribute('data-pair')]; b.classList.toggle('on', q[2] === col.c1 && q[3] === col.c2); });
    var t = T[curTpl] || {};
    var note = $('vcColNote');
    if (note) {
      note.textContent = t.ca ? 'रङ सबै डिजाइनमा माथि देखिन्छ — मन परेको छानेर 💾 सेभ गर्नुहोस् · The colours show on every design above; pick one and Save.'
        : 'यो डिजाइनमा एउटै रङ छ — "मुख्य रङ" ले बदल्छ · This design has one colour: use Main colour.';
    }
  }

  /* vc2: the back-side rows (8 offices, 4 buses) */
  function buildBack() {
    var o = '', b = '', i;
    for (i = 0; i < 6; i++) {
      o += '<div class="vc-bkrow"><input type="text" id="vo_l' + i + '" maxlength="40" placeholder="' + (i + 1) + '. नाम · Label" aria-label="Office ' + (i + 1) + ' label">' +
        '<input type="tel" id="vo_p' + i + '" maxlength="30" placeholder="नम्बर · Number" aria-label="Office ' + (i + 1) + ' number"></div>';
    }
    for (i = 0; i < 4; i++) {
      b += '<div class="vc-bkrow b3"><input type="text" id="vb_c' + i + '" maxlength="12" placeholder="कोड" aria-label="Bus ' + (i + 1) + ' code">' +
        '<input type="text" id="vb_n' + i + '" maxlength="40" placeholder="बसको नाम · Bus name" aria-label="Bus ' + (i + 1) + ' name">' +
        '<input type="tel" id="vb_p' + i + '" maxlength="30" placeholder="नम्बर · Number" aria-label="Bus ' + (i + 1) + ' number"></div>';
    }
    if ($('vcOffs')) { $('vcOffs').innerHTML = o; }
    if ($('vcBus')) { $('vcBus').innerHTML = b; }
  }
  function normOffs(a) { return (a || []).map(function (r) { return { label: String(r.label || '').trim(), phone: String(r.phone || '').trim() }; }).filter(function (r) { return r.label || r.phone; }); }
  function normBus(a) { return (a || []).map(function (r) { return { code: String(r.code || '').trim(), name: String(r.name || '').trim(), phone: String(r.phone || '').trim() }; }).filter(function (r) { return r.code || r.name || r.phone; }); }
  function readBack() {
    var offs = [], bus = [], i;
    for (i = 0; i < 6; i++) { offs.push({ label: $('vo_l' + i).value, phone: $('vo_p' + i).value }); }
    for (i = 0; i < 4; i++) { bus.push({ code: $('vb_c' + i).value, name: $('vb_n' + i).value, phone: $('vb_p' + i).value }); }
    return { offs: normOffs(offs), bus: normBus(bus), legal: $('vf_legal').value.trim(), addr: $('vf_addr').value.trim(), email: $('vf_email').value.trim() };
  }
  function fillBack(src) {
    var offs = normOffs(Array.isArray(src.offs) ? src.offs : CO.offices), bus = normBus(Array.isArray(src.bus) ? src.bus : CO.buses), i;
    for (i = 0; i < 6; i++) { $('vo_l' + i).value = offs[i] ? offs[i].label : ''; $('vo_p' + i).value = offs[i] ? offs[i].phone : ''; }
    for (i = 0; i < 4; i++) { $('vb_c' + i).value = bus[i] ? bus[i].code : ''; $('vb_n' + i).value = bus[i] ? bus[i].name : ''; $('vb_p' + i).value = bus[i] ? bus[i].phone : ''; }
    $('vf_legal').value = src.legal || CO.legal || '';
    $('vf_addr').value = src.addr || CO.address || '';
    $('vf_email').value = src.email || CO.email || '';
  }

  function readForm() {
    var e = {}, def = defaults(cur);
    F.forEach(function (k) {
      var el = $('vf_' + k);
      var v = el ? el.value.trim() : '';
      if (v !== '' && v !== String(def[k] || '')) { e[k] = v; }
    });
    NUMS.forEach(function (q) {
      var el = $('vf_' + q[0]);
      var v = el ? Number(el.value) : q[1];
      if (Math.abs(v - q[1]) > 0.001) { e[q[0]] = Math.round(v * 100) / 100; }
    });
    if (rot) { e.rot = rot; }
    if (col.c1) { e.c1 = col.c1; }
    if (col.c2) { e.c2 = col.c2; }
    if (pt) { e.pt = pt; }
    var nf = $('vf_nf') ? $('vf_nf').value : '';
    if (nf) { e.nf = nf; }
    var hide = qsa('[data-show]').filter(function (cb) { return !cb.checked; }).map(function (cb) { return cb.getAttribute('data-show'); });
    if (hide.length) { e.hide = hide; }
    if (B.office && $('vo_l0')) {
      var bk = readBack();
      if (JSON.stringify(bk.offs) !== JSON.stringify(normOffs(CO.offices))) { e.offs = bk.offs; }
      if (JSON.stringify(bk.bus) !== JSON.stringify(normBus(CO.buses))) { e.bus = bk.bus; }
      if (bk.legal && bk.legal !== (CO.legal || '')) { e.legal = bk.legal; }
      if (bk.addr && bk.addr !== (CO.address || '')) { e.addr = bk.addr; }
      if (bk.email && bk.email !== (CO.email || '')) { e.email = bk.email; }
    }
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
    NUMS.forEach(function (q) { var el = $('vf_' + q[0]); if (el) { el.value = curEdit[q[0]] != null ? curEdit[q[0]] : q[1]; } });
    rot = [90, 180, 270].indexOf(Number(curEdit.rot)) >= 0 ? Number(curEdit.rot) : 0;
    col = { c1: curEdit.c1 || '', c2: curEdit.c2 || '' };
    pt = typeof curEdit.pt === 'string' ? curEdit.pt : '';
    if ($('vf_nf')) { $('vf_nf').value = curEdit.nf || ''; }
    var hide = Array.isArray(curEdit.hide) ? curEdit.hide : [];
    qsa('[data-show]').forEach(function (cb) { cb.checked = hide.indexOf(cb.getAttribute('data-show')) < 0; });
    if ($('vo_l0')) { fillBack(curEdit); }
    markColours();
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
    markColours();
  }
  function redraw(withThumbs) {
    var my = ++seq;
    curEdit = readForm();
    return cardData(cur, curEdit).then(function (d) {
      if (my !== seq) { return; }
      curD = d;
      paint($('vcFront'), curTpl, d, 'front');
      paint($('vcBack'), curTpl, d, 'back');
      $('vcFront').classList.toggle('vc-drag', !!d.photoImg);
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
    var pb = $('vcPhotoBtn'); if (pb) { pb.hidden = !(B.office || p.id === B.me); }
    fillForm(); markTpl(); msg('');
    ed.classList.add('on');
    redraw(true);
    ed.scrollIntoView({ behavior: 'smooth', block: 'start' });
  }
  if (ed) {
    buildTpls();
    buildColours();
    buildBack();
    if (!B.office) { var bl = $('vcBkLock'), bb = $('vcBkBox'); if (bl) { bl.hidden = false; } if (bb) { bb.hidden = true; } }
    if (B.canCo && $('vcCoSave')) { $('vcCoSave').hidden = false; }
    tplBox.addEventListener('click', function (ev) {
      var b = ev.target.closest('.vc-tpl');
      if (!b) { return; }
      curTpl = b.getAttribute('data-tpl'); markTpl(); redraw(false);
      msg('डिजाइन ' + tplName(curTpl) + ' — सेभ थिच्नुहोस् · press Save to keep it');
    });
    /* tabs */
    var form = $('vcForm');
    qsa('.vc-tab', form).forEach(function (tb) {
      tb.addEventListener('click', function () {
        var k = tb.getAttribute('data-tab');
        qsa('.vc-tab', form).forEach(function (x) { var on = x === tb; x.classList.toggle('on', on); x.setAttribute('aria-selected', on ? 'true' : 'false'); });
        qsa('.vc-pane', form).forEach(function (x) { x.classList.toggle('on', x.getAttribute('data-pane') === k); });
      });
    });
    /* every input: sliders redraw fast (front + back), text waits a little and redraws the design tiles too */
    var tm = null;
    function changed(ev) {
      var el = ev.target;
      if (!el || !el.matches || !el.matches('input,select') || el.type === 'color' || el.type === 'file') { return; }
      var slide = el.type === 'range' && ev.type === 'input';
      clearTimeout(tm);
      tm = setTimeout(function () { redraw(!slide); }, slide ? 30 : 300);
    }
    form.addEventListener('input', changed);
    form.addEventListener('change', changed);
    /* colours */
    form.addEventListener('click', function (ev) {
      var dot = ev.target.closest('.vc-dot');
      if (dot) { col[dot.getAttribute('data-k')] = dot.getAttribute('data-c'); markColours(); redraw(true); return; }
      var pb = ev.target.closest('.vc-pat');
      if (pb) { pt = pb.getAttribute('data-pt'); markPats(); redraw(true); return; }
      var pr = ev.target.closest('.vc-pair');
      if (pr) { var q = PAIRS[+pr.getAttribute('data-pair')]; col.c1 = q[2]; col.c2 = q[3]; markColours(); redraw(true); msg(q[2] ? '🎨 ' + q[0] + ' · ' + q[1] + ' — 💾 सेभ थिच्नुहोस् · press Save' : ''); }
    });
    qsa('input[type=color]', form).forEach(function (inp) {
      var t2 = null;
      inp.addEventListener('input', function () {
        col[inp.getAttribute('data-k')] = inp.value.toLowerCase(); markColours();
        clearTimeout(t2); t2 = setTimeout(function () { redraw(false); }, 40);
      });
      inp.addEventListener('change', function () { redraw(true); });
    });
    /* photo */
    if ($('vcPhotoBtn')) { $('vcPhotoBtn').addEventListener('click', function () { if (cur && photoIn) { photoFor = cur; photoIn.click(); } }); }
    if ($('vcRot')) { $('vcRot').addEventListener('click', function () { rot = (rot + 90) % 360; redraw(true); }); }
    if ($('vcPhReset')) {
      $('vcPhReset').addEventListener('click', function () {
        rot = 0;
        [['zoom', 1], ['px', 0], ['py', 0], ['br', 1], ['ct', 1], ['sat', 1]].forEach(function (q) { $('vf_' + q[0]).value = q[1]; });
        redraw(true);
      });
    }
    /* drag the photo on the front card (mouse / pen; phones use the sliders) */
    var frontCv = $('vcFront'), drag = null;
    frontCv.addEventListener('pointerdown', function (ev) {
      if (ev.pointerType === 'touch' || !curD || !curD.photoImg) { return; }
      drag = { x: ev.clientX, y: ev.clientY, px: Number($('vf_px').value), py: Number($('vf_py').value), k: W / frontCv.clientWidth };
      frontCv.setPointerCapture(ev.pointerId);
      ev.preventDefault();
    });
    frontCv.addEventListener('pointermove', function (ev) {
      if (!drag) { return; }
      $('vf_px').value = clamp(drag.px + (ev.clientX - drag.x) * drag.k / 160, -1, 1);
      $('vf_py').value = clamp(drag.py + (ev.clientY - drag.y) * drag.k / 160, -1, 1);
      clearTimeout(tm); tm = setTimeout(function () { redraw(false); }, 16);
    });
    function endDrag() { if (drag) { drag = null; redraw(true); } }
    frontCv.addEventListener('pointerup', endDrag);
    frontCv.addEventListener('pointercancel', endDrag);
    /* back side */
    if ($('vcBkReset')) { $('vcBkReset').addEventListener('click', function () { fillBack({}); redraw(true); msg('पछाडि सबैको जस्तै · Back side = the company one — Save to keep'); }); }
    if ($('vcCoSave')) {
      $('vcCoSave').addEventListener('click', function () {
        if (!confirm('यो पछाडिको भाग (अफिस, बस, ठेगाना) सबै कार्डमा राख्ने? · Use this back side on EVERY card?')) { return; }
        var btn = this; btn.disabled = true;
        var bk = readBack();
        var fd = new FormData(); fd.append('action', 'company'); fd.append('data', JSON.stringify(bk));
        post(fd).then(function (j) {
          btn.disabled = false;
          if (!j.ok) { msg('✗ ' + (j.error || 'Save failed'), false); return; }
          var A = CO.auto || {}, nb = j.back || {};
          CO.offices = Array.isArray(nb.offs) ? nb.offs : (A.offices || []);
          CO.buses = Array.isArray(nb.bus) ? nb.bus : (A.buses || []);
          CO.legal = nb.legal || A.legal || ''; CO.address = nb.addr || A.address || ''; CO.email = nb.email || A.email || '';
          ['offs', 'bus', 'legal', 'addr', 'email'].forEach(function (k) { delete curEdit[k]; });
          renderTable(); redraw(true);
          msg('✓ सबै कार्डको पछाडि बदलियो · Back side saved for everyone');
        });
      });
    }
    $('vcClose').addEventListener('click', function () { ed.classList.remove('on'); cur = null; });
    $('vcReset').addEventListener('click', function () {
      curEdit = {}; F.forEach(function (k) { $('vf_' + k).value = ''; });
      fillForm(); redraw(true); msg('सुरुको जानकारी · Back to the record — Save to keep');
    });
    $('vcDlFront').addEventListener('click', function () { if (curD) { download(hiRes(curTpl, curD, 'front'), fileName(curD, 'front')); } });
    $('vcDlBack').addEventListener('click', function () { if (curD) { download(hiRes(curTpl, curD, 'back'), fileName(curD, 'back')); } });
    $('vcDlBoth').addEventListener('click', function () { if (curD) { download(both(curTpl, curD), fileName(curD, 'front-back')); } });
    $('vcDlJpg').addEventListener('click', function () { if (curD) { download(both(curTpl, curD), fileName(curD, 'front-back', 'jpg'), true); } });
    $('vcDlPdf').addEventListener('click', function () { if (curD) { pdf(curTpl, curD); } });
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
