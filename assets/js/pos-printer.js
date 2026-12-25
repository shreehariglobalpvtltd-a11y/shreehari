/* assets/js/pos-printer.js — the ticket printer of THIS device (pos1, 25 Dec 2026).
 *
 * Owner: "thermal printer ticket ko lagi setup garna milne, Nepal ra India ko
 * alag, login jastai portal anusar farak."
 *
 * A printer belongs to the desk's computer or phone, not to the account, so
 * the choice is kept on the device (localStorage), one profile per
 * side (IN / NP) and portal (agent / office):   shg:printer:v1 = { "NP:agent": {...}, ... }
 * Nothing is sent to the server and no ticket fact changes — only the paper
 * width, the letter size and whether the print dialog opens by itself.
 */
(function (w) {
  'use strict';
  var KEY = 'shg:printer:v1';
  var DEF = { paper: 80, size: 'm', auto: 1, close: 0, copies: 1 };
  /* body = what the print head really covers, in mm: about 72 of an 80 mm roll, 48 of a 58 mm roll */
  var PAPER = { 80: { page: '80mm', body: 72, qr: '34mm' }, 58: { page: '58mm', body: 48, qr: '28mm' } };
  var SIZE = { s: 0.9, m: 1, l: 1.12 };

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
      copies: Math.min(3, Math.max(1, parseInt(p.copies, 10) || 1))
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
  /* Fit the open slip to the saved paper, then print (if the desk wants that). */
  function apply(doc, profile, opts) {
    opts = opts || {};
    var p = get(profile), g = PAPER[p.paper], z = SIZE[p.size];
    var st = doc.createElement('style');
    st.textContent = '@page{size:' + g.page + ' auto;margin:' + (p.paper === 58 ? '0 2mm 3mm' : '3mm') + '}' +
      'body{width:' + (g.body / z).toFixed(2) + 'mm;zoom:' + z + '}' + '.qr{width:' + g.qr + ';height:' + g.qr + '}' +
      (p.paper === 58 ? '.seat b{font-size:22px}.pnr{font-size:16px}.logo{max-width:28mm;max-height:16mm}' : '');
    doc.head.appendChild(st);
    doc.documentElement.setAttribute('data-paper', String(p.paper));
    if (opts.print === false || !p.auto) return p;
    var left = p.copies;
    function one() {
      left--;
      try { w.print(); } catch (e) {}
      if (left > 0) w.setTimeout(one, 400);
      else if (p.close) w.setTimeout(function () { try { w.close(); } catch (e) {} }, 400);
    }
    w.setTimeout(one, 250);
    return p;
  }
  w.ShgPrinter = { get: get, set: set, has: has, apply: apply, DEF: DEF };
})(window);
