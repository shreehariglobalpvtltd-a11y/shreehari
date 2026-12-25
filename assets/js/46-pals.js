/* tix2: names of the other people on one ticket - optional, folded, one box each.
   Used by 43-onetap.js, 42-sajilo-quick.js, admin/quick-ticket.php. The names stay in the page's memory only. */
(function (w, d) {
  'use strict';
  function mk(tag, cls, text, css) { var e = d.createElement(tag); if (cls) e.className = cls; if (text) e.textContent = text; if (css) e.style.cssText = css; return e; }
  function tidy(v) { return String(v || '').replace(/\s+/g, ' ').replace(/^ | $/g, ''); }
  function ne(n) { return String(n).replace(/\d/g, function (c) { return '०१२३४५६७८९'.charAt(+c); }); }
  w.SHGPals = function (o) {
    o = o || {};
    var names = [], n = 1, inputs = [], open = false;   /* names[i] = person i + 1; names[0] is never used (the buyer) */
    /* divs, never a paragraph: views.css hides every paragraph of the customer home's banner on a phone */
    var box = mk('div', o.box || '', '', o.box ? '' : 'margin:10px 0'), list = mk('div'),
      chip = mk('button', o.chip || '', '', 'max-width:100%;min-height:44px;white-space:normal;overflow-wrap:anywhere'),
      hint = mk('div', '', 'थाहा नभए खाली छोड्नुहोस् · Leave empty if you do not know', 'font-size:13px;opacity:.8;margin:6px 2px 0');
    chip.type = 'button';
    list.appendChild(hint); box.appendChild(chip); box.appendChild(list);
    function paint() {
      var got = [], i;
      for (i = 1; i < n; i++) if (tidy(names[i])) got.push(tidy(names[i]));
      /* the names themselves, not a count: one left from the passenger before is seen */
      chip.textContent = got.length ? '👥 ' + got.join(', ') + ' (' + got.length + '/' + (n - 1) + ')' : '👥 साथीको नाम (ऐच्छिक) · Add names';
      chip.setAttribute('aria-expanded', open ? 'true' : 'false');
      box.style.display = n > 1 ? '' : 'none'; list.style.display = open ? '' : 'none';
    }
    function one(i) {
      var lab = mk('label', '', '', 'display:block;margin:8px 0 0'), inp = mk('input', o.input || '', '', 'width:100%;box-sizing:border-box');
      lab.appendChild(mk('span', '', ne(i + 1) + '. साथीको नाम · Name ' + (i + 1), 'display:block;font-weight:700;margin:0 0 4px'));
      inp.type = 'text'; inp.maxLength = 80; inp.autocomplete = 'off'; inp.setAttribute('autocapitalize', 'words'); inp.setAttribute('enterkeyhint', 'next');
      inp.value = names[i] || '';
      inp.addEventListener('input', function () { names[i] = inp.value; paint(); });
      inp.addEventListener('keydown', function (e) { if (e.key !== 'Enter') return; e.preventDefault(); if (inputs[i]) inputs[i].focus(); else inp.blur(); });   /* never the sale */
      lab.appendChild(inp); list.insertBefore(lab, hint); inputs.push(inp);
    }
    function sync(k) {
      n = Math.max(1, Math.floor(+k) || 1);
      if (open) {
        while (inputs.length > n - 1) list.removeChild(inputs.pop().parentNode);
        while (inputs.length < n - 1) one(inputs.length + 1);
      }
      paint();
    }
    function fill() { for (var i = 0; i < inputs.length; i++) inputs[i].value = names[i + 1] || ''; paint(); }
    chip.addEventListener('click', function () { open = !open; sync(n); if (open && inputs[0]) inputs[0].focus(); });
    paint();
    return {
      el: box, sync: sync,
      /* one row per person for the sale, or null when nothing was typed */
      list: function (k) { var out = [], any = false, i, v; for (i = 0; i < k; i++) { v = i ? tidy(names[i]) : ''; if (v) any = true; out.push({ name: v }); } return any ? out : null; },
      get: function () { return names.slice(); },
      set: function (a) { names = (a || []).slice(); fill(); },
      clear: function () { names = []; open = false; fill(); },
      /* people already on another ticket of the same buyer are not printed twice */
      drop: function (a) { var have = {}, i; for (i = 0; i < (a || []).length; i++) have[tidy(a[i] && a[i].name).toLowerCase()] = 1; for (i = 1; i < names.length; i++) if (have[tidy(names[i]).toLowerCase()]) names[i] = ''; fill(); }
    };
  };
  w.SHGPals.ne = ne;
})(window, document);
