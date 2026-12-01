/* =====================================================================
 *  24b-busline.js — "तपाईंको बस · Your bus" on the app ticket (app1, 1 Dec 2026, A4)
 *
 *  The coach of the ticket's outbound trip, when the office shows it on the
 *  website with a bus phone (Admin -> Buses: show_public + public_phone).
 *  The server sends b.busLine (includes/helpers.php shg_customer_bus_line)
 *  only while switch ticket_bus_line_on is ON; no bus assigned = null =
 *  nothing drawn. 07-checkout.js renderStatus() calls SHGBusLine.html(b).
 *  Switch OFF (SHG_BOOT.settings.ticket_bus_line_on) = '' = the ticket as before.
 * ===================================================================== */
(function () {
  'use strict';
  function on() {
    try { var v = ((window.SHG_BOOT && SHG_BOOT.settings) || {}).ticket_bus_line_on; return v === true || v === 1 || v === '1'; }
    catch (e) { return false; }
  }
  function E(s) { return String(s == null ? '' : s).replace(/[&<>"']/g, function (c) { return { '&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;', "'": '&#39;' }[c]; }); }
  /* the ticket is paper in both themes (the gold card): the tile look of .tk2-tile, fixed colours */
  var CSS = '.tk-busline{display:flex;flex-wrap:wrap;align-items:center;gap:8px 10px;margin:10px 0 0;padding:10px 12px;border-radius:14px;'
    + 'background:linear-gradient(rgba(255,255,255,.92),rgba(255,250,236,.92));border:1px solid rgba(201,162,39,.5);color:#1A1A2E}'
    + '.tk-busline .tx{flex:1 1 180px;min-width:0}.tk-busline small{display:block;font-size:12px;color:#5E5238}'
    + '.tk-busline b{display:block;font-size:15px;line-height:1.3;overflow-wrap:anywhere}'
    + '.tk-busline .acts{display:flex;gap:8px;flex:1 1 200px}'
    + '.tk-busline .acts a{flex:1;display:inline-flex;align-items:center;justify-content:center;gap:6px;min-height:44px;padding:0 12px;border-radius:10px;font-weight:600;text-decoration:none;font-size:14px}'
    + '.tk-busline .wa{background:#11703F;color:#fff}.tk-busline .call{background:var(--royal,#0054A8);color:#fff}'
    + '.tk-busline a:focus-visible{outline:2px solid var(--focus,#0054A8);outline-offset:2px}';
  function css() {
    if (document.getElementById('tkBusLineCss')) return;
    var st = document.createElement('style'); st.id = 'tkBusLineCss'; st.textContent = CSS; document.head.appendChild(st);
  }
  function label(x) { return (String(x.code || '').trim() + ' ' + String(x.name || '').trim()).trim(); }
  var SHGBusLine = {
    on: on,
    /* b = the app booking (bookingFromServer). '' unless the switch is on, the server named a public
       bus with a valid number, and the ticket is live (not cancelled / expired / trip cancelled). */
    html: function (b) {
      try {
        if (!on() || !b || !b.busLine) return '';
        if (['confirmed', 'pending', 'completed'].indexOf(String(b.status || '')) < 0) return '';
        if (b.tripStatus === 'cancelled') return '';
        var x = b.busLine, tel = String(x.tel || '').replace(/\D/g, ''), wa = String(x.wa || '').replace(/\D/g, '');
        if (!/^[1-9]\d{9,14}$/.test(tel) || !x.name) return '';
        if (!/^[1-9]\d{9,14}$/.test(wa)) wa = tel;
        var nm = label(x), greet = 'Namaste ' + nm + ' bus staff, ticket ' + (b.id || '');
        css();
        return '<div class="tk-busline" id="tkBusLine" data-bus="' + E(x.code || '') + '">'
          + '<span class="tx"><small>🚌 तपाईंको बस · Your bus</small><b>' + E(nm) + '</b>' + (x.number ? '<small>' + E(x.number) + '</small>' : '') + '</span>'
          + '<span class="acts"><a class="wa" href="https://wa.me/' + E(wa) + '?text=' + E(encodeURIComponent(greet)) + '" target="_blank" rel="noopener" aria-label="WhatsApp ' + E(nm) + '">💬 WhatsApp</a>'
          + '<a class="call" href="tel:+' + E(tel) + '" aria-label="Call ' + E(nm) + '">📞 कल · Call</a></span></div>';
      } catch (e) { return ''; }
    }
  };
  window.SHGBusLine = SHGBusLine;
})();
