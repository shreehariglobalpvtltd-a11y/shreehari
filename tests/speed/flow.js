// node flow.js <home url> [cpu slowdown=4] [png prefix] - walks the booking screens and lists the freezes of each step.
// It books one unpaid test seat (step "pay sheet"): for a local / test copy only, it refuses any other address.
const { spawn } = require('child_process'), fs = require('fs'), os = require('os'), path = require('path');
const [, , U, TH = '4', PNG = ''] = process.argv, sl = ms => new Promise(r => setTimeout(r, ms));
if (!/^http:\/\/(127\.0\.0\.1|localhost)[:/]/.test(U)) { console.error('local copies only'); process.exit(1); }
const CHROME = process.env.CHROME || (process.platform === 'win32' ? 'C:/Program Files/Google/Chrome/Application/chrome.exe' : 'google-chrome');
(async () => {
  const dir = fs.mkdtempSync(path.join(os.tmpdir(), 'flow-')), port = 9100 + Math.floor(Math.random() * 90);
  const c = spawn(CHROME, ['--headless=new', '--no-sandbox', '--remote-debugging-port=' + port, '--user-data-dir=' + dir, 'about:blank'], { stdio: 'ignore' });
  let t; for (let i = 0; i < 60 && !t; i++) { await sl(300); try { t = (await (await fetch('http://127.0.0.1:' + port + '/json')).json()).find(x => x.type === 'page'); } catch (e) {} }
  const ws = new WebSocket(t.webSocketDebuggerUrl); await new Promise(r => ws.onopen = r); let id = 0; const w = {}, err = [];
  ws.onmessage = m => { const d = JSON.parse(m.data); if (d.id && w[d.id]) w[d.id](d.result || d.error); if (d.method === 'Runtime.exceptionThrown') err.push((d.params.exceptionDetails.exception?.description || '?').slice(0, 200)); };
  const S = (method, params = {}) => new Promise(r => { const i = ++id; w[i] = r; ws.send(JSON.stringify({ id: i, method, params })); });
  const E = async x => { const r = await S('Runtime.evaluate', { expression: x, returnByValue: true, awaitPromise: true }); return r.exceptionDetails ? 'ERR ' + (r.exceptionDetails.exception?.description || '').slice(0, 160) : r.result.value; };
  await S('Page.enable'); await S('Runtime.enable'); await S('Emulation.setDeviceMetricsOverride', { width: 412, height: 823, deviceScaleFactor: 1, mobile: true });
  await S('Page.addScriptToEvaluateOnNewDocument', { source: "try{localStorage.setItem('shg:onboard','done');localStorage.setItem('shg:boot1','1')}catch(e){};window.__t=[];new PerformanceObserver(l=>l.getEntries().forEach(e=>__t.push([Math.round(e.startTime),Math.round(e.duration)]))).observe({type:'longtask',buffered:true});window.__cls=0;new PerformanceObserver(l=>l.getEntries().forEach(e=>{if(!e.hadRecentInput)__cls+=e.value})).observe({type:'layout-shift',buffered:true})" });
  await S('Emulation.setCPUThrottlingRate', { rate: +TH });
  const step = async (name, expr, ms = 3500) => {
    if (expr) await E('__t.length=0;__cls=0;window.__s=performance.now();0'); const r = expr ? await E(expr) : ''; await sl(ms * Math.max(1, +TH / 3));
    const o = JSON.parse(await E("JSON.stringify({t:__t,c:__cls,s:Math.round(window.__s||0),h:location.hash,v:(document.querySelector('.view.active')||{}).id})"));
    const l = o.t.map(x => x[1]);
    console.log('RESULT flow', name.padEnd(16), 'freeze total', String(l.reduce((a, x) => a + x - 50, 0)).padStart(5), 'longest', String(Math.max(0, ...l)).padStart(4), 'count', String(l.length).padStart(2), 'jump', o.c.toFixed(3), '|', o.v, o.h, typeof r === 'string' ? r.slice(0, 120) : '', '|', o.t.map(x => '+' + (x[0] - o.s) + ':' + x[1]).slice(0, 8).join(' '));
    if (PNG) { const s = await S('Page.captureScreenshot', { format: 'png' }); fs.writeFileSync(PNG + '-' + name.replace(/\W+/g, '_') + '.png', Buffer.from(s.data, 'base64')); } };
  const d = new Date(Date.now() + 19800000 + 2 * 864e5).toISOString().slice(0, 10);
  const tap = (sel, nth = 0) => `(()=>{const a=[...document.querySelectorAll(${JSON.stringify(sel)})].filter(e=>e.getClientRects().length&&!e.disabled)[${nth}];if(!a)return 'NOT FOUND ${sel.replace(/['"`\\]/g, '')}';a.scrollIntoView({block:'center',behavior:'instant'});a.click();return 'tapped '+(a.innerText||a.id).trim().replace(/\\s+/g,' ').slice(0,40)})()`;
  const type = (sel, v) => `(()=>{const i=document.querySelector('${sel}');if(!i)return 'NOT FOUND ${sel}';i.focus();i.value='${v}';i.dispatchEvent(new Event('input',{bubbles:true}));i.dispatchEvent(new Event('change',{bubbles:true}));return 'typed ${v}'})()`;
  const txt = (root, re) => `(()=>{const a=[...document.querySelectorAll('${root} button')].find(e=>e.getClientRects().length&&${re}.test(e.innerText));if(!a)return 'NOT FOUND ${root} ${String(re).replace(/\\/g, '')}';a.scrollIntoView({block:'center',behavior:'instant'});a.click();return 'tapped '+a.innerText.trim().replace(/\\s+/g,' ').slice(0,40)})()`;
  await S('Page.navigate', { url: U }); for (let i = 0; i < 80; i++) { await sl(1000); if (await E("!!document.getElementById('otMore')&&!!window.SmartBook&&!!document.getElementById('sbOnline')") === true) break; } await sl(5000 * Math.max(1, +TH / 3));
  await step('home idle', '', 3000);
  await step('search: card', tap('#sjCust button'), 3500);
  await step('name', type('#otName', 'Sita Sharma'), 2500);
  await step('mobile', type('#otPhone', '9800000001'), 3000);
  await step('other way', tap('#quick-ticket .ot-chip--swap'), 4000);
  await step('own seat', tap('#otMore'), 4500);
  await step('seat: name', type('#sbName', 'Sita Sharma'), 1500);
  await step('seat: mobile', type('#sbPhone', '9800000001'), 2500);
  await step('seat map', txt('#smartBook', /सिट छान्ने|Pick|Choose/), 4500);
  await step('pick a seat', `(()=>{const a=[...document.querySelectorAll('button')].find(e=>e.getClientRects().length&&e.innerText.trim()==='C5'&&!e.disabled);if(!a)return 'NOT FOUND C5';a.click();return 'tapped C5'})()`, 3000);
  await step('seat done', `(()=>{const a=[...document.querySelectorAll('button')].filter(e=>e.getClientRects().length&&/^(भयो|Done|हो गया)/.test(e.innerText.trim())).pop();if(!a)return 'NOT FOUND done';a.click();return 'tapped done'})()`, 2500);
  await step('book online', tap('#sbOnline'), 7000);
  for (let i = 0; i < 20 && await E("location.pathname") === '/'; i++) await sl(500);
  await sl(4000);
  const pay = await E("location.href"), pnr = (String(pay).match(/pnr=([^&]+)/) || [])[1] || '';
  console.log('RESULT flow after booking:', String(pay).replace(/k=[^&]+/, 'k=...'), 'pnr', pnr);
  if (PNG) { const x = await S('Page.captureScreenshot', { format: 'png' }); fs.writeFileSync(PNG + '-pay_page.png', Buffer.from(x.data, 'base64')); fs.writeFileSync(PNG + '-pay.txt', String(pay)); }
  const open = async (name, url) => { await S('Page.navigate', { url: 'about:blank' }); await S('Page.navigate', { url }); await step(name, '', 9000); };
  await open('pay page', pay);
  await open('ticket page', U + '#/ticket/' + pnr);
  if (PNG) { const b = await E("localStorage.getItem('shg:bookings')"); fs.writeFileSync(PNG + '-store.json', JSON.stringify({ 'shg:bookings': b || '[]', 'shg:onboard': 'done', 'shg:boot1': '1' })); }
  await step('my tickets', "location.hash='#/my';0", 4500);
  await step('back home', "location.hash='#/';0", 4000);
  console.log('RESULT flow errors', JSON.stringify(err.slice(0, 5)));
  c.kill(); await sl(400); try { fs.rmSync(dir, { recursive: true, force: true }); } catch (e) {} process.exit(0);
})();
