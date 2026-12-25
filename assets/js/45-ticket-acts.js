/* tkt (22 Dec 2026): the ticket buttons of every staff "ticket ready" screen.
   Links come from includes/ticketactions.php (TicketActions::links). SHGTicketActs.row(links)
   draws the row for the JS cards (one-tap, Sajilo, SmartBook); PHP pages print the same markup.
   Share = the phone's own share sheet; no share sheet = copy, no clipboard = a box to copy from.
   Nothing here needs the WhatsApp API. */
(function (w, d) {
  'use strict';
  function el(tag, cls, text, at) {
    var e = d.createElement(tag), k;
    e.className = cls; e.textContent = text;
    for (k in at) e.setAttribute(k, at[k]);
    return e;
  }
  function row(l) {
    if (!l || !l.pnr) return null;
    var r = d.createElement('div'), nw = function (href) { return { href: href, target: '_blank', rel: 'noopener' }; };
    r.className = 'tka-row tka-row--big';
    r.setAttribute('role', 'group'); r.setAttribute('aria-label', 'Ticket ' + l.pnr);
    [el('a', 'tka tka--main', '🖨️ प्रिन्ट · Print A4', nw(l.print)),
      el('a', 'tka', '🧾 80 mm', nw(l.p80)),
      el('a', 'tka', '📄 PDF', { href: l.pdf, download: '' }),
      el('a', 'tka', '🖼️ PNG', { href: l.png, download: 'SHG-Ticket-' + l.pnr + '.png' }),
      el('button', 'tka', '📤 सेयर · Share', { type: 'button', 'data-tka': 'share', 'data-url': l.share, 'data-text': l.text }),
      el('a', 'tka tka--wa', '💬 WhatsApp', nw(l.wa)),
      l.sms ? el('a', 'tka tka--sms', '✉️ SMS', { href: l.sms }) : null,
      el('button', 'tka', '🔗 लिङ्क कपी · Copy link', { type: 'button', 'data-tka': 'copy', 'data-url': l.share }),
      el('a', 'tka', '👁 हेर्नुहोस् · View', nw(l.view))
    ].forEach(function (x) { if (x) r.appendChild(x); });
    return r;
  }
  function said(b, msg) {
    if (!b._t) b._t = b.textContent;
    b.textContent = msg; clearTimeout(b._r);
    b._r = setTimeout(function () { b.textContent = b._t; }, 2200);
  }
  function copy(b, url) {
    var ask = function () { w.prompt('टिकट लिङ्क · Ticket link', url); };
    if (w.navigator.clipboard && w.navigator.clipboard.writeText) {
      w.navigator.clipboard.writeText(url).then(function () { said(b, '✓ कपी भयो · Copied'); }, ask);
    } else ask();
  }
  d.addEventListener('click', function (e) {
    var b = e.target && e.target.closest ? e.target.closest('[data-tka]') : null;
    if (!b) return;
    var url = b.getAttribute('data-url') || '';
    if (b.getAttribute('data-tka') === 'share' && w.navigator.share) {
      /* the text already ends with the link: a separate url would print it twice in WhatsApp */
      w.navigator.share({ text: b.getAttribute('data-text') || url }).catch(function (x) {
        if (x && x.name !== 'AbortError') copy(b, url);
      });
      return;
    }
    copy(b, url);
  });
  /* One key per sale (includes/saleonce.php). It stays until a ticket really came back, so a tap
     after a lost answer returns the FIRST ticket; another passenger or date gets a new key. */
  /* tix1: kept for this tab, so a page reloaded in the middle of a slow sale still asks with the SAME key.
     Only the key and a hash of who it was for - no name or number is stored. */
  var sale = null, SK = 'shg_sale';
  function hash(s) { var h = 5381, i = s.length; while (i) h = (h * 33) ^ s.charCodeAt(--i); return (h >>> 0).toString(36) + s.length; }
  function keep(v) { sale = v; try { if (v) w.sessionStorage.setItem(SK, JSON.stringify(v)); else w.sessionStorage.removeItem(SK); } catch (e) { /* private mode: this page only */ } }
  try { sale = JSON.parse(w.sessionStorage.getItem(SK) || 'null'); if (!sale || !sale.sig || !sale.key || !(Date.now() - sale.at < 9e5)) sale = null; } catch (e) { sale = null; }
  function saleKey(b) {
    var sig = hash([b.name, b.phone, b.date, b.direction].join('|')), i, a, k = '';
    if (!sale || sale.sig !== sig) {
      if (w.crypto && w.crypto.getRandomValues) {
        a = new Uint8Array(16); w.crypto.getRandomValues(a);
        for (i = 0; i < 16; i++) k += ('0' + a[i].toString(16)).slice(-2);
      } else k = 'q' + Date.now().toString(36) + Math.random().toString(36).slice(2) + '0000000000';
      keep({ sig: sig, key: k, at: Date.now() });
    }
    return sale.key;
  }
  /* true = the desk wants one more ticket for the same passenger: tap / send again with a new key */
  function saleDone(j) {
    var c = (j && j.fields) || {}, x = c.first || {};
    if (j && j.ok) {
      keep(null);
      if (j.data && j.data.replayed) w.alert('यो टिकट पहिल्यै बनेको हो, फेरि काटिएको छैन।\nAlready issued — no second ticket was made.\nPNR ' + (j.data.pnr || '') +
        /* tix2: a name corrected between the two taps is not on it - show what is printed */
        ((j.data.people || []).length > 1 ? '\n' + j.data.people.map(function (p) { return p.name; }).join(', ') + '\nनाम फरक भए टिकट खोलेर सच्याउनुहोस् · Wrong name? Open the booking and correct it.' : ''));
    } else if (c.code === 'key_used') keep(null);
    else if (c.code === 'already_sold') {
      if (w.confirm((j.error || '') + '\n' + [(x.seatLabels || x.seats || []).join(', '), x.boardingName, x.totalLabel].filter(Boolean).join(' · ') +
        '\n\nअर्को नयाँ टिकट पनि काट्ने? · Issue ANOTHER ticket as well?')) { keep(null); return true; }
    } else if (c.code === 'sale_busy' && +c.age >= 60) {   /* tix1: the server died half way - a person looks, then sells afresh */
      if (w.confirm((j.error || '') + '\n\n"टिकट खोज्नुहोस्" मा हेर्नुभयो, टिकट छैन? नयाँ काट्ने? · Checked Find ticket and it is NOT there? Issue a new one?')) { keep(null); return true; }
    }
    return false;
  }
  w.SHGTicketActs = { row: row, saleKey: saleKey, saleDone: saleDone };
})(window, document);
