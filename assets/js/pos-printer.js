/* assets/js/pos-printer.js — the ticket printer of THIS device (pos1, 25 Dec 2026).
 *
 * Owner: "thermal printer ticket ko lagi setup garna milne, Nepal ra India ko
 * alag, login jastai portal anusar farak."
 *
 * A printer belongs to the desk's computer or phone, not to the account, so
 * the choice is kept on the device (localStorage), one profile per
 * side (IN / NP) and portal (agent / office):   shg:printer:v1 = { "NP:agent": {...}, ... }
 * Nothing is sent to the server and no ticket fact changes.
 *
 * portal1 (25 Dec 2026, owner: "POS jasto sidhai print"): `via` says HOW it prints.
 *   dialog  the browser's print (as before; silent in the Windows counter app)
 *   usb     straight to a USB printer (WebUSB)
 *   serial  straight to a Bluetooth / COM printer (Web Serial)
 *   rawbt   Android: handed to the RawBT app
 * The last three draw the slip at the printer's own 203 dpi (8 dots a mm, black or
 * white only) and send it as ESC/POS, so नेपाली prints the same on every printer.
 */
(function (w) {
  'use strict';
  var KEY = 'shg:printer:v1';
  var DEF = { v: 2, paper: 80, size: 'm', auto: 1, close: 0, copies: 1, via: 'dialog', dark: 1, baud: 115200 };
  /* body = what the print head really covers, in mm: about 72 of an 80 mm roll, 48 of a 58 mm roll */
  var PAPER = { 80: { page: '80mm', body: 72, qr: 24, dots: 576 }, 58: { page: '58mm', body: 48, qr: 21, dots: 384 } };
  var SIZE = { s: 0.88, m: 1, l: 1.12, x: 1.25 };
  /* bp1 (27 Dec 2026, owner: "print sano ra fikka"): how thick each letter is burned. Only letters get the
     extra line around them - a QR or the logo made fatter would not scan / would fill up. */
  var INK = [0, 0.3, 0.45];
  function inkCss(p) { return INK[p.dark] ? 'body{-webkit-text-stroke:' + INK[p.dark] + 'px #000}.inv{-webkit-text-stroke:0}' : ''; }
  var BAUD = [9600, 19200, 38400, 115200];
  var VIA = ['dialog', 'usb', 'serial', 'rawbt'];

  function all() {
    try { var o = JSON.parse(w.localStorage.getItem(KEY) || '{}'); return o && typeof o === 'object' ? o : {}; }
    catch (e) { return {}; }
  }
  function clean(p) {
    p = p || {};
    return {
      paper: +p.paper === 58 ? 58 : 80,
      size: SIZE[p.size] ? p.size : 'm',
      auto: p.auto === 0 || p.auto === false ? 0 : 1,
      close: p.close ? 1 : 0,
      copies: Math.min(3, Math.max(1, parseInt(p.copies, 10) || 1)),
      via: VIA.indexOf(p.via) > 0 ? p.via : 'dialog',
      v: 2,
      dark: p.v === 2 ? Math.min(2, Math.max(0, parseInt(p.dark, 10) || 0)) : +p.dark ? 2 : 1,   /* saved before bp1: "normal" was too thin */
      baud: BAUD.indexOf(+p.baud) >= 0 ? +p.baud : 115200
    };
  }
  function get(profile) {
    var o = all()[profile];
    return clean(o || DEF);
  }
  function has(profile) { return !!all()[profile]; }
  function set(profile, p) {
    var o = all(); o[profile] = clean(p);
    try { w.localStorage.setItem(KEY, JSON.stringify(o)); return true; } catch (e) { return false; }
  }
  function can(via) {
    var n = w.navigator;
    return via === 'usb' ? !!n.usb : via === 'serial' ? !!n.serial : via === 'rawbt' ? /Android/i.test(n.userAgent) : true;
  }

  /* ---------- the slip as dots ---------- */

  /* A QR whose every square is a whole number of dots: no soft edges, scans at once.
     The server draws 4 px a square (QrCode::dataUri(..., 4, 2)). */
  function sharpQr(doc, p) {
    var max = PAPER[p.paper].qr * 8, z = SIZE[p.size] * PAPER[p.paper].body / 72;
    Array.prototype.forEach.call(doc.querySelectorAll('img.qr'), function (im) {
      var n = im.naturalWidth / 4;
      if (!n || n !== Math.round(n)) return;
      var mm = n * Math.max(3, Math.floor(max / n)) / 8 / z;   /* whole dots, three at least: a phone still reads it */
      im.style.width = im.style.height = mm + 'mm';
    });
  }
  /* pe1 (28 Dec 2026): the slip is laid out for 72 mm. On a smaller roll, or with letters too big for a long word, the whole slip is
     drawn smaller until nothing passes the edge - before, the right side was cut off ("Sur" for Surat). */
  function fits(doc, p) {
    var mm = PAPER[p.paper].dots / 8, z = SIZE[p.size] * mm / 72, b = doc.body, was = b.getAttribute('style'), n;
    for (n = 0; n < 9; n++) {
      b.style.setProperty('zoom', '1', 'important'); b.style.setProperty('width', (mm / z) + 'mm', 'important'); b.style.setProperty('margin', '0', 'important'); b.style.setProperty('padding', '0', 'important');
      if (b.scrollWidth <= b.clientWidth + 1) break;
      z *= 0.94;
    }
    if (was === null) b.removeAttribute('style'); else b.setAttribute('style', was);
    return z;
  }
  function raster(doc, p) {
    var dots = PAPER[p.paper].dots, z = fits(doc, p), mm = dots / 8, cssW = mm * 96 / 25.4;
    var tall = Math.ceil(doc.body.scrollHeight * 1.35 + 160), scale = dots / cssW;
    var body = doc.body.cloneNode(true);
    Array.prototype.forEach.call(body.querySelectorAll('script,.np'), function (x) { x.parentNode.removeChild(x); });
    var css = Array.prototype.map.call(doc.querySelectorAll('style'), function (s) { return s.textContent; }).join('\n') +
      '\nbody{margin:0!important;padding:0!important;box-shadow:none!important;background:#fff!important;width:' + (mm / z) + 'mm!important;zoom:' + z + '}' + inkCss({ dark: Math.min(2, +p.dark || 0) });
    var st = doc.createElement('style'); st.textContent = css;
    body.insertBefore(st, body.firstChild);
    var xml = new w.XMLSerializer().serializeToString(body);
    var H = Math.ceil(tall * scale);
    var svg = '<svg xmlns="http://www.w3.org/2000/svg" width="' + dots + '" height="' + H + '" viewBox="0 0 ' + cssW + ' ' + (H / scale) + '">' +
      '<foreignObject x="0" y="0" width="' + cssW + '" height="' + (H / scale) + '">' + xml + '</foreignObject></svg>';
    return new Promise(function (ok, no) {
      var im = new w.Image();
      im.onerror = function () { no(new Error('draw')); };
      im.onload = function () {
        try {
          var c = doc.createElement('canvas'); c.width = dots; c.height = H;
          var x = c.getContext('2d', { willReadFrequently: true });
          x.fillStyle = '#fff'; x.fillRect(0, 0, dots, H); x.drawImage(im, 0, 0);
          var px = x.getImageData(0, 0, dots, H).data, row = dots / 8, bits = new Uint8Array(row * H), last = -1, cut = +p.dark ? 225 : 195;   /* thin नेपाली strokes stay whole */
          for (var y = 0, i = 0; y < H; y++) for (var q = 0; q < dots; q++, i += 4) {
            if (px[i] * 0.3 + px[i + 1] * 0.59 + px[i + 2] * 0.11 < cut) { bits[y * row + (q >> 3)] |= 128 >> (q & 7); last = y; }
          }
          if (last < 0) return no(new Error('blank'));
          ok({ w: dots, h: last + 1, row: row, bits: bits.subarray(0, (last + 1) * row) });
        } catch (e) { no(e); }
      };
      im.src = 'data:image/svg+xml;charset=utf-8,' + encodeURIComponent(svg);
    });
  }
  /* ESC @ · GS v 0 in bands · feed · partial cut (a printer with no cutter ignores it) */
  function escpos(r, copies) {
    var out = [], n = 0, BAND = 128;
    function add(a) { a = a instanceof Uint8Array ? a : new Uint8Array(a); out.push(a); n += a.length; }
    for (var c = 0; c < copies; c++) {
      add([27, 64]);
      for (var y = 0; y < r.h; y += BAND) {
        var h = Math.min(BAND, r.h - y);
        add([29, 118, 48, 0, r.row & 255, r.row >> 8, h & 255, h >> 8]);
        add(r.bits.subarray(y * r.row, (y + h) * r.row));
      }
      add([27, 100, 3, 29, 86, 66, 0]);
    }
    var all8 = new Uint8Array(n), at = 0;
    out.forEach(function (a) { all8.set(a, at); at += a.length; });
    return all8;
  }

  /* ---------- the printer ---------- */

  function fail(code) { var e = new Error(code); e.code = code; return e; }
  function usbOut(dev) {
    var hit = null;
    dev.configurations.forEach(function (cf) {
      cf.interfaces.forEach(function (it) {
        it.alternates.forEach(function (al) {
          if (hit || al.interfaceClass !== 7) return;
          al.endpoints.forEach(function (ep) {
            if (!hit && ep.direction === 'out' && ep.type === 'bulk') hit = { cf: cf.configurationValue, it: it.interfaceNumber, al: al.alternateSetting, ep: ep.endpointNumber };
          });
        });
      });
    });
    return hit;
  }
  /* sent.n = bytes the printer took: 0 means nothing is on paper, so another way is safe */
  async function toUsb(data, sent) {
    var list = (await w.navigator.usb.getDevices()).filter(usbOut), dev = list[0];
    if (!dev) throw fail('pair');
    var t = usbOut(dev);
    try {
      await dev.open();
      if (!dev.configuration || dev.configuration.configurationValue !== t.cf) await dev.selectConfiguration(t.cf);
      await dev.claimInterface(t.it);
      if (t.al) await dev.selectAlternateInterface(t.it, t.al);
    } catch (e) { try { await dev.close(); } catch (e2) {} throw fail('busy'); }
    try {
      for (var i = 0; i < data.length; i += 8192) {
        var r = await dev.transferOut(t.ep, data.slice(i, i + 8192));
        if (r.status !== 'ok') throw fail('send');
        sent.n += r.bytesWritten;
      }
    } finally {
      try { await dev.releaseInterface(t.it); } catch (e) {}
      try { await dev.close(); } catch (e) {}
    }
  }
  async function toSerial(data, sent, baud) {
    var port = (await w.navigator.serial.getPorts())[0];
    if (!port) throw fail('pair');
    try { await port.open({ baudRate: baud, bufferSize: 16384 }); } catch (e) { throw fail('busy'); }
    var wr = port.writable.getWriter();
    try {
      for (var i = 0; i < data.length; i += 2048) { await wr.ready; await wr.write(data.slice(i, i + 2048)); sent.n += 2048; }
      await wr.close();
    } finally {
      try { wr.releaseLock(); } catch (e) {}
      try { await port.close(); } catch (e) {}
    }
  }
  function toRawbt(data, sent) {
    var s = '';
    for (var i = 0; i < data.length; i += 8192) s += String.fromCharCode.apply(null, data.subarray(i, i + 8192));
    sent.n = data.length;
    w.location.href = 'rawbt:base64,' + w.btoa(s);
  }
  /* Ask the browser for the printer once; it remembers. Needs a tap. */
  async function pair(via) {
    if (!can(via)) throw fail('nosupport');
    if (via === 'usb') {
      var d = await w.navigator.usb.requestDevice({ filters: [{ classCode: 7 }] });
      /* one printer a device: forget the old one, or the first in the list would win */
      (await w.navigator.usb.getDevices()).forEach(function (o) { if (o !== d && o.forget) o.forget(); });
      return d.productName || 'USB';
    }
    if (via === 'serial') {
      var p = await w.navigator.serial.requestPort();
      (await w.navigator.serial.getPorts()).forEach(function (o) { if (o !== p && o.forget) o.forget(); });
      return 'Bluetooth / COM';
    }
    return '';
  }
  /* pos2: ready ESC/POS bytes straight to this device's printer (the /pos/ page) */
  function send(data, p, sent) {
    if (!can(p.via)) return Promise.reject(fail('nosupport'));
    if (p.via === 'usb') return toUsb(data, sent);
    if (p.via === 'serial') return toSerial(data, sent, p.baud);
    return Promise.resolve(toRawbt(data, sent));
  }
  async function direct(doc, p, sent) {
    if (!can(p.via)) throw fail('nosupport');
    /* RawBT gets one slip: three would be too big for Android to hand over */
    var data = escpos(await raster(doc, p), p.via === 'rawbt' ? 1 : p.copies);
    if (p.via === 'usb') return toUsb(data, sent);
    if (p.via === 'serial') return toSerial(data, sent, p.baud);
    return toRawbt(data, sent);
  }

  var SAY = {
    pair: 'प्रिन्टर जोडिएको छैन · Printer not connected — Printer setup',
    busy: 'प्रिन्टर खुलेन · Could not open the printer. Windows मा "Windows app" तरिका प्रयोग गर्नुहोस्',
    nosupport: 'यो browser मा मिल्दैन · Not supported in this browser',
    half: 'प्रिन्ट बीचमा रोकियो · Stopped half way. कागज हेर्नुहोस्, अनि फेरि थिच्नुहोस्'
  };

  /* Fit the open slip to the saved paper, then print (if the desk wants that). */
  function apply(doc, profile, opts) {
    opts = opts || {};
    var p = get(profile), g = PAPER[p.paper], z = SIZE[p.size];
    var st = doc.createElement('style');
    /* no page margin: a driver's "80 mm" page is already only the 72 mm the head covers, and a margin on top
       made the browser shrink the whole slip */
    st.textContent = '@page{margin:0}' +
      'body{width:' + (g.body / z).toFixed(2) + 'mm;zoom:' + z + '}@media print{body{margin:0 auto}}' + '.qr{width:' + g.qr + 'mm;height:' + g.qr + 'mm}' +
      inkCss(p) +
      '.np{text-align:center;margin:0 0 6px}@media print{.np{display:none!important}}' +
      (p.paper === 58 ? 'body{font-size:13px}h1{font-size:15px}.nm,.bus{font-size:19px}.when b{font-size:18px}.seat{min-width:18mm}.seat b{font-size:28px}.seat.many b{font-size:19px}.rt{font-size:15px}.pnr,.no{font-size:17px}.tot td,.big{font-size:18px}.logo{max-width:14mm}' : '');
    doc.head.appendChild(st);
    doc.documentElement.setAttribute('data-paper', String(p.paper));
    sharpQr(doc, p);

    var bar = doc.createElement('div'), say = doc.createElement('div'), btn = doc.createElement('button'), busy = false;
    bar.className = 'np';
    btn.type = 'button';
    btn.textContent = '🖨️ प्रिन्ट · Print';
    btn.style.cssText = 'min-height:46px;padding:0 22px;border:0;border-radius:10px;background:#1A3A6A;color:#fff;font:700 15px sans-serif;cursor:pointer';
    say.style.cssText = 'margin-top:6px;font-weight:700';
    say.setAttribute('role', 'status');
    bar.appendChild(btn); bar.appendChild(say);
    doc.body.insertBefore(bar, doc.body.firstChild);

    function done() { if (p.close) w.setTimeout(function () { try { w.close(); } catch (e) {} }, 600); }
    function dialog() {
      var left = p.copies;
      (function one() {
        left--;
        try { w.print(); } catch (e) {}
        if (left > 0) w.setTimeout(one, 400); else done();
      })();
    }
    function run() {
      if (p.via === 'dialog') return dialog();
      if (busy) return;
      busy = true; btn.disabled = true; say.textContent = 'प्रिन्ट हुँदैछ… · Printing…';
      var sent = { n: 0 };
      direct(doc, p, sent).then(function () {
        say.textContent = p.via === 'rawbt' ? 'RawBT मा पठाइयो · Sent to RawBT' : '✅ प्रिन्टरमा पठाइयो · Sent to the printer';
        if (p.via !== 'rawbt') done();
      }, function (e) {
        if (sent.n > 0) { say.textContent = '⚠️ ' + SAY.half; return; }
        say.textContent = '⚠️ ' + (SAY[e && e.code] || SAY.busy);
        /* nothing reached the printer: the ordinary print window, so the passenger still gets a slip */
        w.setTimeout(dialog, 300);
      }).then(function () { busy = false; btn.disabled = false; });
    }
    btn.addEventListener('click', run);
    if (opts.print === false || !p.auto) return p;
    w.setTimeout(run, 250);
    return p;
  }
  w.ShgPrinter = { get: get, set: set, has: has, can: can, pair: pair, apply: apply, raster: raster, escpos: escpos, send: send, SAY: SAY, DEF: DEF };
})(window);
