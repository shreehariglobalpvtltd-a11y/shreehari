// node critical-css.js <home url> <out css> - the styles the FIRST screen of the home page needs (includes/firstpaint.php).
// Run again whenever a home stylesheet changes; until then the server sees the mismatch and loads the page the old way.
// Opens the page with its scripts blocked (the moment before they run), at four widths and three languages, and keeps
// every rule that matches something in the sections that reach the first screen. All other sections are hidden until
// the full stylesheets are in.
const { spawn } = require('child_process'), fs = require('fs'), os = require('os'), path = require('path');
const [, , U, OUT] = process.argv, sl = ms => new Promise(r => setTimeout(r, ms));
const CHROME = process.env.CHROME || (process.platform === 'win32' ? 'C:/Program Files/Google/Chrome/Application/chrome.exe' : 'google-chrome');
const inPage = function (H) {
  const R = window.__fp = window.__fp || { keep: new Set(), rules: new Map() };
  const name = e => e.id ? '#' + e.id : e.tagName.toLowerCase() + (typeof e.className === 'string' && e.className.trim() ? '.' + e.className.trim().split(/\s+/)[0] : '');
  const onScreen = e => { for (const r of e.getClientRects()) if (r.width && r.height && r.top < H && r.bottom > 0) return true; return false; };
  const skip = e => /^(SCRIPT|STYLE|NOSCRIPT|TEMPLATE|LINK)$/.test(e.tagName);
  const kept = [document.documentElement, document.body], home = document.getElementById('view-home'), main = home.parentElement;
  const R0 = n => { for (const e of n.children) { if (skip(e)) continue; if (e === main || e === home) { kept.push(e); R.keep.add(name(e)); R0(e); continue; }
    if (/^(search-anchor|quick-ticket|rtBox|nextTripBox|offerRibbon|noticeBar|sjCust)$/.test(e.id) /* the booking card, and what is shown only on some days: never hidden by the copy */ || onScreen(e) || [...e.querySelectorAll('*')].some(onScreen)) { R.keep.add(name(e)); kept.push(e, ...e.querySelectorAll('*')); } } };
  R0(document.body);
  const els = kept.filter(e => !skip(e));
  const hit = s => { const t = s.replace(/::?(before|after|placeholder|marker|selection|backdrop|-webkit-[\w-]+|-moz-[\w-]+|details-content|first-letter|first-line|file-selector-button)(\([^)]*\))?/g, '') ;
    if (/:(hover|active|focus|focus-visible|focus-within|target)\b/.test(t)) return false;
    try { return els.some(e => e.matches(t.trim() || '*')); } catch (x) { return false; } };
  const split = s => { const o = []; let d = 0, c = ''; for (const ch of s) { if (ch === '(' || ch === '[') d++; if (ch === ')' || ch === ']') d--; if (ch === ',' && !d) { o.push(c); c = ''; } else c += ch; } o.push(c); return o.map(x => x.trim()); };
  /* `background: var(--x); background-image: none` reads back from the browser with empty values: take the words of the file */
  const own = (r, href) => { const c = r.style.cssText; if (!/: *(!important)?;/.test(c)) return c;
    for (const m of (window.__src[href] || '').matchAll(/([^{}]+)\{([^{}]*)\}/g)) { if (!/var\(/.test(m[2])) continue; const t = new CSSStyleSheet(); try { t.replaceSync(m[1] + '{' + m[2] + '}'); } catch (e) { continue; }
      const q = t.cssRules[0]; if (q && q.selectorText === r.selectorText && q.style.cssText === c) return m[2].trim().replace(/\s+/g, ' ').replace(/;?$/, ';'); }
    throw new Error('no source for ' + r.selectorText); };
  let n = 0;
  const walk = (rules, wrap, base) => { for (const r of rules) { n++;
    if (r instanceof CSSStyleRule) { const ok = split(r.selectorText).filter(hit); if (ok.length) { const k = R.rules.get(n) || { sel: new Set(), wrap, body: own(r, base).replace(/url\((["']?)(?!data:|\/|#|https?:)([^"')]+)\1\)/g, (m, q, u) => 'url("' + new URL(u, base).pathname + new URL(u, base).search + '")') }; ok.forEach(s => k.sel.add(s)); R.rules.set(n, k); } }
    else if (r instanceof CSSMediaRule) { if (!/print/.test(r.conditionText)) walk(r.cssRules, [...wrap, '@media ' + r.conditionText], base); else n += r.cssRules.length; }
    else if (r instanceof CSSSupportsRule) { if (CSS.supports(r.conditionText)) walk(r.cssRules, [...wrap, '@supports ' + r.conditionText], base); }
    else if (r instanceof CSSKeyframesRule) R.rules.set(n, { kf: r.name, body: r.cssText, wrap });
    else if (!(r instanceof CSSFontFaceRule)) R.rules.set(n, { raw: 1, body: r.cssText, wrap }); } };
  for (const s of document.styleSheets) if (s.href) walk(s.cssRules, [], s.href);
  return R.rules.size;
};
const dump = () => { const R = window.__fp, a = [...R.rules.entries()].sort((x, y) => x[0] - y[0]).map(x => x[1]); const d = document.documentElement;
  return JSON.stringify({ keep: [...R.keep], rules: a.map(r => ({ ...r, sel: r.sel ? [...r.sel] : null })), attrs: { palette: d.getAttribute('data-palette') || '', ui: d.getAttribute('data-ui') || '', theme: d.getAttribute('data-theme') || '', display: d.getAttribute('data-display') || '' } }); };
(async () => {
  const dir = fs.mkdtempSync(path.join(os.tmpdir(), 'fpc-')), port = 9700 + Math.floor(Math.random() * 100);
  const c = spawn(CHROME, ['--headless=new', '--no-sandbox', '--remote-debugging-port=' + port, '--user-data-dir=' + dir, 'about:blank'], { stdio: 'ignore' });
  let t; for (let i = 0; i < 60 && !t; i++) { await sl(300); try { t = (await (await fetch('http://127.0.0.1:' + port + '/json')).json()).find(x => x.type === 'page'); } catch (e) {} }
  const ws = new WebSocket(t.webSocketDebuggerUrl); await new Promise(r => ws.onopen = r); let id = 0; const w = {};
  ws.onmessage = m => { const d = JSON.parse(m.data); if (d.id && w[d.id]) w[d.id](d.result || d.error); };
  const S = (method, params = {}) => new Promise(r => { const i = ++id; w[i] = r; ws.send(JSON.stringify({ id: i, method, params })); });
  const E = async x => { const r = await S('Runtime.evaluate', { expression: x, returnByValue: true, awaitPromise: true }); if (r.exceptionDetails) throw new Error(JSON.stringify(r.exceptionDetails).slice(0, 400)); return r.result.value; };
  await S('Page.enable'); await S('Network.enable'); await S('Network.setBlockedURLs', { urls: ['*.js*'] });
  const size = (W, H) => S('Emulation.setDeviceMetricsOverride', { width: W, height: H, deviceScaleFactor: 1, mobile: W < 700 });
  await size(412, 915); await S('Page.navigate', { url: U }); await sl(1500);
  /* hf1: the ticket card's frame is set while the page is parsed (inline script). With scripts blocked its 6 s safety
     fallback (load + 6 s, no card script) hides it again - put the parse-time state back after that, so the copy is of
     the first screen people really get (the card on top), not of the no-script fallback */
  const pre = await E("JSON.stringify({ c: document.documentElement.className, q: (document.getElementById('quickTicket') || {}).className || '', h: !!(document.getElementById('otCard') || {}).hidden })");
  await sl(8000);
  await E(`(function (p) { var d = document, q = d.getElementById('quickTicket'), c = d.getElementById('otCard'); d.documentElement.className = p.c; if (q) q.className = p.q; if (c) c.hidden = p.h; })(${pre});0`);
  await E("document.getElementById('appSplash')&&document.getElementById('appSplash').remove()");
  /* the top card is in the first frame (firstpaint.php runs this one script early) */
  await E("document.documentElement.classList.add('ot-cust-on');0"); await E(fs.readFileSync(path.join(__dirname, '../../assets/js/41-sajilo.js'), 'utf8') + ';0'); await sl(400);
  await E("(async()=>{window.__src={};for(const s of document.styleSheets)if(s.href)__src[s.href]=(await (await fetch(s.href)).text()).replace(/\\/\\*[^]*?\\*\\//g,'')})()");
  for (const [W, H] of [[360, 780], [412, 915], [768, 1024], [1280, 800]]) { await size(W, H); for (const l of ['ne', 'hi', 'en']) { await E(`document.documentElement.lang='${l}'`); await sl(250); await E(`(${inPage})(${H})`); } }
  /* tk2: the first frame of a link to My Bookings / a ticket (shgGoDraw in app.template.html) */
  const bk = JSON.stringify([{ id: 'SHG-2026-00001', date: '2026-12-20', createdAt: 1, boarding: 'Surat @16:00', drop: 'Rupaidiha', contact: { phone: '9800000001' } }]), me = JSON.stringify({ phone: '9800000001' });
  await E("document.documentElement.classList.add('go-wait');0");
  for (const [b, u, h] of [['[]', '', '#/my'], [bk, '', '#/my'], [bk, me, '#/my'], ['[]', '', '#/ticket/SHG-2026-00001'], [bk, '', '#/ticket/SHG-2026-00001']]) {
    await E(`localStorage.setItem('shg:bookings',${JSON.stringify(b)});${u ? `localStorage.setItem('shg:user',${JSON.stringify(u)})` : "localStorage.removeItem('shg:user')"};0`);
    for (const l of ['ne', 'hi', 'en']) { if (await E(`document.documentElement.lang='${l}';shgGoDraw('${h}')`) !== true) throw new Error('shgGoDraw drew nothing: ' + h + ' ' + l);
      for (const [W, H] of [[360, 780], [412, 915], [768, 1024], [1280, 800]]) { await size(W, H); await sl(120); await E(`(${inPage})(${H})`); } } }
  const r = JSON.parse(await E(`(${dump})()`)); c.kill(); await sl(400); try { fs.rmSync(dir, { recursive: true, force: true }); } catch (e) {}
  const used = r.rules.filter(x => x.sel).map(x => x.body).join(' ');
  let css = '', open = []; const same = (a, b) => a.length === b.length && a.every((x, i) => x === b[i]);
  for (const x of r.rules) { if (x.kf && !new RegExp('(^|[\\s,:])' + x.kf + '($|[\\s,;])').test(used)) continue;
    if (!same(open, x.wrap)) { css += '}'.repeat(open.length) + x.wrap.map(v => v + '{').join(''); open = x.wrap; }
    css += (x.sel ? x.sel.join(',') + '{' + x.body + '}' : x.body) + '\n'; }
  css += '}'.repeat(open.length);
  const ids = r.keep.filter(k => k !== '#view-home'), not = ids.map(k => `:not(${k})`).join(''), hide = ['body', 'main', '#view-home'].map(p => `html.fp-wait ${p}>*:not(#view-home):not(main)${not}`).join(',');
  css = css.replace(/\n\s+/g, '\n') + '\n' + hide + '{display:none!important}\n';
  fs.writeFileSync(OUT, '/* made by tests/speed/critical-css.js - do not edit. ' + 'sig:' + (process.env.SIG || '') + ' attrs:' + JSON.stringify(r.attrs) + ' */\n' + css);
  console.log('kept sections:', r.keep.join(' ')); console.log('attrs', JSON.stringify(r.attrs), 'rules', r.rules.length, 'bytes', css.length, 'gzip', require('zlib').gzipSync(css).length);
})();
