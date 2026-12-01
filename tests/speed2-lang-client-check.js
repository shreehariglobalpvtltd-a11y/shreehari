/* =====================================================================
 *  speed2 (owner 1 Dec 2026) — one language per phone: the phone side.
 *
 *  Run BY tests/speed2-lang-split-test.php, which first writes the files
 *  the server would send (full.js, variant-ne/hi/en.js, pack-hi/ne.js, made
 *  from the real assets/js/04-i18n.js by includes/assetpipe.php):
 *
 *      node tests/speed2-lang-client-check.js <dir with those files>
 *
 *  Started on its own (no directory) it has nothing to check and says so.
 *
 *  1. The split is exact: for every saved language and every page file,
 *     the page file + the pack(s) give the same I18N as the whole file,
 *     key by key - and before the packs English, Gujarati and the page's
 *     own language are already complete.
 *  2. The behaviour of 04-i18n.js with a file that has a stub: late
 *     translation, the cookie for the server, setLang() that waits for the
 *     words (the last tap wins, a failed fetch changes nothing), no fetch
 *     of its own (the welcome sheet asks), and nothing new at all with the
 *     whole file.
 * ===================================================================== */
'use strict';
const fs = require('fs'), path = require('path'), vm = require('vm');
const dir = process.argv[2];
if (!dir || !fs.existsSync(path.join(dir, 'full.js'))) {
  console.log('  speed2-lang-client-check.js: run through tests/speed2-lang-split-test.php (it makes the files this reads)');
  process.exit(0);
}
let PASS = 0, FAIL = 0;
function check(label, ok, extra) {
  if (ok) { PASS++; console.log('  PASS  ' + label); }
  else { FAIL++; console.log('  FAIL  ' + label + (extra ? ' — ' + extra : '')); }
}
const PACK = { hi: '/assets/m/0000000000-04-i18n.pack-hi.js?v=0000000000', ne: '/assets/m/0000000000-04-i18n.pack-ne.js?v=0000000000' };

/* A page: just enough of a browser for 04-i18n.js. */
function page(opt) {
  opt = opt || {};
  const store = opt.saved ? { 'shg:lang': opt.saved } : {};
  const w = {
    scripts: [], events: [], toasts: [], timers: [], routed: 0, cookieWrites: [], scrolls: [], focusout: [], active: null, y: 0,
    els: ['navHome', 'navBook', 'navMy'].map(k => ({ key: k, innerHTML: 'AS-SENT-' + k, getAttribute(a) { return a === 'data-i18n' ? this.key : null; }, setAttribute() {}, classList: { toggle() {} } })),
  };
  let cookie = opt.cookie || '';
  const sb = {
    SHG_ASSET_URLS: opt.noPackUrls ? {} : { '/assets/js/04-i18n.pack-hi.js': PACK.hi, '/assets/js/04-i18n.pack-ne.js': PACK.ne },
    addEventListener() {}, dispatchEvent(e) { w.events.push(e.type); return true; },
    get pageYOffset() { return w.y; }, scrollTo(x, y) { w.scrolls.push(y); },
    CustomEvent: function (type, init) { this.type = type; this.detail = init && init.detail; },
    localStorage: { getItem: k => (k in store ? store[k] : null), setItem: (k, v) => { store[k] = String(v); } },
    navigator: { languages: opt.languages || ['en-IN'], language: (opt.languages || ['en-IN'])[0] },
    document: {
      documentElement: { lang: '' }, readyState: 'complete',
      addEventListener(type, fn) { if (type === 'focusout') w.focusout.push(fn); },
      removeEventListener(type, fn) { if (type === 'focusout') w.focusout = w.focusout.filter(f => f !== fn); },
      get activeElement() { return w.active; },
      get cookie() { return cookie; },
      set cookie(v) { w.cookieWrites.push(v); const m = /^shg_lang=(\w+)/.exec(v); if (m) cookie = 'shg_lang=' + m[1]; },
      createElement() { const s = { remove() { s.removed = true; } }; return s; },
      head: { appendChild(s) { w.scripts.push(s); } },
    },
    location: { hash: opt.hash || '#/', protocol: 'https:' }, console,
    setTimeout(fn, ms) { const id = ++w.tid; w.timers.push({ id, fn, ms: ms || 0 }); return id; },
    clearTimeout(id) { w.timers = w.timers.filter(t => t.id !== id); },
    $$: sel => (sel === '[data-i18n]' ? w.els : []), $: () => null,
    toast(m) { w.toasts.push(m); },
    router() { w.routed++; },
  };
  sb.window = sb; sb.globalThis = sb; sb.self = sb;
  const ctx = vm.createContext(sb);
  w.ctx = ctx; w.store = store; w.tid = 0;
  w.run = file => vm.runInContext(fs.readFileSync(path.join(dir, file), 'utf8'), ctx, { filename: file });
  w.js = code => vm.runInContext(code, ctx);
  w.cookie = () => cookie;
  /* the network: deliver every script that is waiting (ok) or fail it */
  w.deliver = async ok => {
    const list = w.scripts.splice(0);
    for (const s of list) {
      if (ok === false) { if (s.onerror) s.onerror(); continue; }
      if (ok === 'empty') { if (s.onload) s.onload(); continue; }   // the file came but is not the pack (an old generator's file, a broken one)
      const l = s.src === PACK.hi ? 'hi' : s.src === PACK.ne ? 'ne' : null;
      if (l) w.run('pack-' + l + '.js');
      if (s.onload) s.onload();
    }
    await new Promise(r => setImmediate(r)); await new Promise(r => setImmediate(r));
  };
  /* time passes: every timer due within `ms` runs (default 2 s - the 15 s give-up and the 8 s retry do not) */
  w.idle = async ms => {
    const due = w.timers.filter(t => t.ms <= (ms || 2000)); w.timers = w.timers.filter(t => !due.includes(t));
    due.forEach(t => { try { t.fn(); } catch (e) {} });
    await new Promise(r => setImmediate(r)); await new Promise(r => setImmediate(r));
  };
  w.blur = async () => { w.active = null; w.focusout.slice().forEach(fn => { try { fn(); } catch (e) {} }); await w.idle(); };
  w.dump = () => JSON.parse(w.js('JSON.stringify({en:I18N.en,hi:I18N.hi,ne:I18N.ne,gu:I18N.gu,LANG:LANG})'));
  return w;
}

(async () => {
  console.log('-- A. the split gives the same dictionaries --');
  let bad = [];
  for (const saved of [null, 'ne', 'hi', 'en', 'gu']) {
    const A = page({ saved }); A.run('full.js'); const want = A.dump();
    for (const v of ['ne', 'hi', 'en']) {
      const stubs = { ne: ['hi'], hi: ['ne'], en: ['hi', 'ne'] }[v];
      const B = page({ saved }); B.run('variant-' + v + '.js');
      const tag = 'saved=' + saved + ' page=' + v + ' ';
      if (Object.keys(B.js('window.SHG_I18N_STUB') || {}).sort().join() !== stubs.join()) bad.push(tag + 'stub marker');
      const before = B.dump();
      if (before.LANG !== want.LANG) bad.push(tag + 'LANG ' + before.LANG + ' != ' + want.LANG);
      for (const l of ['en', 'gu'].concat(['hi', 'ne'].filter(x => !stubs.includes(x)))) {
        if (JSON.stringify(before[l]) !== JSON.stringify(want[l])) bad.push(tag + l + ' incomplete before the packs');
      }
      for (const l of stubs) { if (Object.keys(before[l]).length * 10 > Object.keys(want[l]).length) bad.push(tag + l + ' is not a stub'); }
      for (const l of stubs) B.run('pack-' + l + '.js');
      const after = B.dump();
      for (const l of ['en', 'hi', 'ne', 'gu']) {
        const ka = Object.keys(after[l]).sort(), kw = Object.keys(want[l]).sort();
        if (ka.join('\u0001') !== kw.join('\u0001')) { bad.push(tag + l + ' keys ' + ka.length + ' != ' + kw.length); continue; }
        for (const k of kw) if (after[l][k] !== want[l][k]) { bad.push(tag + l + '.' + k + ' differs'); break; }
      }
      if (Object.keys(B.js('window.SHG_I18N_STUB') || {}).length) bad.push(tag + 'stub marker not cleared');
    }
  }
  check('5 saved languages x 3 page files: page file + packs == the whole file, key by key', bad.length === 0, bad.slice(0, 4).join(' | '));
  const size = f => fs.statSync(path.join(dir, f)).size;
  check('the Nepali and Hindi page files are at least 30% smaller than the whole file, the English one 60%',
    size('variant-ne.js') < 0.7 * size('full.js') && size('variant-hi.js') < 0.7 * size('full.js') && size('variant-en.js') < 0.4 * size('full.js'),
    [size('full.js'), size('variant-ne.js'), size('variant-hi.js'), size('variant-en.js')].join(' / '));

  console.log('-- B. a Nepali page on a phone that speaks Nepali (the usual case) --');
  let p = page({}); p.run('variant-ne.js');
  check('language ne, translated at once, nothing fetched', p.js('LANG') === 'ne' && p.scripts.length === 0 && p.els[0].innerHTML === p.js('I18N.ne.navHome'));
  check('the cookie tells the server: shg_lang=ne, one year, Lax, Secure', p.cookie() === 'shg_lang=ne' && /max-age=31536000/.test(p.cookieWrites[0]) && /SameSite=Lax/.test(p.cookieWrites[0]) && /Secure/.test(p.cookieWrites[0]) && /path=\//.test(p.cookieWrites[0]));
  p.js('applyStaticLang()');
  check('…and it is not written again while it is right', p.cookieWrites.length === 1);
  await p.idle();
  check('the third language is never fetched by this file on its own (nothing saved)', p.scripts.length === 0 && p.timers.length === 0);
  /* the welcome sheet (25-onboard.js open()) asks for the missing words while its question is on the screen */
  p.js("Object.keys(window.SHG_I18N_STUB).forEach(function (l) { shgLangLoad(l).catch(function () {}); });");
  check('the welcome sheet asks for them', p.scripts.length === 1 && p.scripts[0].src === PACK.hi);
  p.js("shgLangLoad('hi'); shgLangLoad('hi');");
  check('…asking again while they are on the way is one request', p.scripts.length === 1);
  await p.deliver();
  check('…they fill the dictionary and nothing on the page changes', Object.keys(p.js('I18N.hi')).length > 1000 && p.js('LANG') === 'ne' && p.events.length === 0 && p.routed === 0);
  p.js("setLang('hi')");
  check('…so the tap on Hindi answers at once', p.js('LANG') === 'hi' && p.scripts.length === 0);

  p = page({ saved: 'ne' }); p.run('variant-ne.js'); await p.idle();
  check('…nor with a saved choice', p.scripts.length === 0);

  console.log('-- C. the server guessed wrong: a Hindi phone was sent the Nepali page --');
  p = page({ saved: 'hi', cookie: 'shg_lang=ne' }); p.run('variant-ne.js');
  check('language is hi; the words are asked for at once', p.js('LANG') === 'hi' && p.scripts.length === 1 && p.scripts[0].src === PACK.hi);
  check('until they come the page text stays as it was sent (no English flash over first-paint text)', p.els.every(e => e.innerHTML.indexOf('AS-SENT-') === 0));
  check('the cookie already says hi (the next page comes right)', p.cookie() === 'shg_lang=hi');
  p.js('applyStaticLang(); applyStaticLang();');
  check('more translation passes while waiting do not ask twice', p.scripts.length === 1);
  await p.deliver();
  check('the words arrived: the page is in Hindi', p.els[0].innerHTML === p.js('I18N.hi.navHome') && p.js('I18N.hi.navHome') !== p.js('I18N.en.navHome'));
  check('before init() finished only the static text is redrawn (no router), and the event is sent once', p.routed === 0 && p.events.join() === 'shg:lang-ready');

  p = page({ saved: 'hi' }); p.run('variant-ne.js'); p.js('var Splash = { dataReady: true };');
  await p.deliver();
  check('after init() finished the open view is drawn again (router), once', p.routed === 1 && p.events.length === 1);
  p = page({ saved: 'hi', hash: '#/checkout' }); p.run('variant-ne.js'); p.js('var Splash = { dataReady: true };');
  await p.deliver();
  check('…but never over a half-filled checkout', p.routed === 0 && p.els[0].innerHTML === p.js('I18N.hi.navHome'));
  p = page({ saved: 'hi' }); p.run('variant-ne.js');
  await p.deliver(false);
  check('the fetch failed (offline): nothing breaks, the page stays as sent, a later pass asks again', p.js('LANG') === 'hi' && p.scripts.length === 0 && p.els[0].innerHTML.indexOf('AS-SENT-') === 0);
  p.js('applyStaticLang()');
  check('…asked again', p.scripts.length === 1);

  console.log('-- D. the language buttons --');
  p = page({ saved: 'ne' }); p.run('variant-ne.js'); p.js('var Splash = { dataReady: true };');
  p.js("setLang('hi')");
  check('tap Hindi on a Nepali page: the page keeps Nepali while the words load', p.js('LANG') === 'ne' && p.scripts.length === 1 && p.store['shg:lang'] === 'ne');
  await p.deliver();
  check('…then switches: language, saved choice, cookie, redraw, event', p.js('LANG') === 'hi' && p.store['shg:lang'] === 'hi' && p.cookie() === 'shg_lang=hi' && p.routed === 1 && p.events.join() === 'shg:lang-ready' && p.els[0].innerHTML === p.js('I18N.hi.navHome'));
  p.js("setLang('en')");
  check('a language that is on the phone switches at once (English)', p.js('LANG') === 'en' && p.scripts.length === 0 && p.routed === 2);
  p.js("setLang('gu')");
  check('Gujarati too (English plus its own words)', p.js('LANG') === 'gu' && p.scripts.length === 0);

  p = page({ saved: 'ne' }); p.run('variant-ne.js');
  p.js("setLang('hi'); setLang('en');");
  await p.deliver();
  check('two taps: the LAST language wins when the first one arrives late', p.js('LANG') === 'en' && p.store['shg:lang'] === 'en');
  await p.idle();
  check('…and no "loading" note for the language that was dropped', p.toasts.length === 0);

  p = page({ saved: 'ne' }); p.run('variant-ne.js');
  p.js("setLang('hi')");
  await p.idle();                                   // 0.7 s passed, the words are not here yet
  check('a slow network: one note that the language is loading', p.toasts.length === 1 && /Loading the language/.test(p.toasts[0]) && p.js('LANG') === 'ne');
  await p.deliver();
  check('…then the switch', p.js('LANG') === 'hi' && p.toasts.length === 1);
  p = page({ saved: 'ne' }); p.run('variant-ne.js');
  p.js("setLang('hi')");
  await p.deliver(); await p.idle();                // the words came first
  check('a fast network: no note at all', p.toasts.length === 0 && p.js('LANG') === 'hi');

  p = page({ saved: 'ne' }); p.run('variant-ne.js');
  p.js("setLang('hi')"); await p.deliver(false);
  check('no network: a toast, the language and the saved choice do not move', p.js('LANG') === 'ne' && p.store['shg:lang'] === 'ne' && p.toasts.length === 1);
  p.js("setLang('hi')");
  check('…and the next tap tries again', p.scripts.length === 1);
  await p.deliver();
  check('…and works', p.js('LANG') === 'hi');

  p = page({ saved: 'ne' }); p.run('variant-ne.js');
  p.js("setLang('hi')"); const tag = p.scripts[0]; await p.deliver('empty');
  check('a file that loads but does not bring the words is a failure, not an endless loop', p.js('LANG') === 'ne' && p.toasts.length === 1 && tag.removed === true && p.scripts.length === 0);

  p = page({ saved: 'ne', noPackUrls: true }); p.run('variant-ne.js');
  p.js("setLang('hi')"); await p.deliver();
  check('a page without the pack addresses: a toast, never a broken language', p.js('LANG') === 'ne' && p.toasts.length === 1);

  console.log('-- D2. words that arrive late must not disturb the passenger --');
  p = page({ saved: 'ne' }); p.run('variant-ne.js'); p.js('var Splash = { dataReady: true };');
  p.y = 640;
  p.js("setLang('hi')"); await p.deliver();
  check('the page stays where it was scrolled (router() goes to the top)', p.js('LANG') === 'hi' && p.scrolls.join() === '640', p.scrolls.join());
  p = page({ saved: 'hi' }); p.run('variant-ne.js'); p.js('var Splash = { dataReady: true };');
  p.active = { tagName: 'INPUT' };
  await p.deliver();
  check('somebody is typing when the words arrive: nothing is redrawn yet', p.routed === 0 && p.events.length === 0 && p.els[0].innerHTML.indexOf('AS-SENT-') === 0);
  await p.blur();
  check('…the redraw comes when the box is left', p.routed === 1 && p.events.length === 1 && p.els[0].innerHTML === p.js('I18N.hi.navHome'));
  p = page({ saved: 'ne' }); p.run('variant-ne.js'); p.js('var Splash = { dataReady: true };');
  p.js("setLang('hi')"); p.active = { tagName: 'TEXTAREA' };
  await p.deliver();
  check('a tapped language waits for the typing finger too', p.js('LANG') === 'ne');
  await p.blur();
  check('…and switches after it', p.js('LANG') === 'hi');

  p = page({ saved: 'ne' }); p.run('variant-ne.js');
  p.js("setLang('hi')");
  await p.idle(16000);                              // neither loaded nor failed for 15 s
  check('a request that hangs is given up after 15 s (a toast, the language does not move)', p.js('LANG') === 'ne' && p.toasts.some(t => /Internet is needed/.test(t)) && p.scripts[0].removed === true);
  p.scripts.length = 0;
  p.js("setLang('hi')");
  check('…and the next tap starts a fresh request', p.scripts.length === 1);
  await p.deliver();
  check('…that works', p.js('LANG') === 'hi');

  p = page({ saved: 'hi' }); p.run('variant-ne.js');
  await p.deliver(false);
  check('a failed fetch at the start is asked again by itself, once, 8 s later', p.scripts.length === 0 && p.timers.some(t => t.ms === 8000));
  await p.idle(9000);
  check('…asked', p.scripts.length === 1);
  await p.deliver(false); await p.idle(9000);
  check('…and not a third time on its own', p.scripts.length === 0);

  p = page({ saved: 'ne' }); p.run('variant-ne.js');
  p.js("setLang('en')");
  check('every switch tells the listeners (shg:lang-ready), also one that needed no fetch', p.events.join() === 'shg:lang-ready');

  console.log('-- E. the whole file (switch off / the cut refused) --');
  p = page({ saved: 'hi' }); p.run('full.js'); await p.idle();
  check('nothing new happens: no marker, nothing fetched, Hindi at once', p.js('typeof window.SHG_I18N_STUB') === 'undefined' && p.scripts.length === 0 && p.js('LANG') === 'hi' && p.els[0].innerHTML === p.js('I18N.hi.navHome'));
  p.js("setLang('ne')");
  check('the buttons switch at once, as before', p.js('LANG') === 'ne' && p.scripts.length === 0 && p.cookie() === 'shg_lang=ne');

  console.log('\n  ' + PASS + ' passed, ' + FAIL + ' failed\n');
  process.exit(FAIL ? 1 : 0);
})().catch(e => { console.error(e); process.exit(1); });
