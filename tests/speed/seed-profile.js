// node seed-profile.js <page of the test copy> <store.json from flow.js> <profile folder> - a Chrome profile that has nothing but a kept ticket
const { spawn } = require('child_process'), fs = require('fs'); const [, , U, STORE, DIR] = process.argv, sl = ms => new Promise(r => setTimeout(r, ms));
if (!/^http:\/\/(127\.0\.0\.1|localhost)[:/]/.test(U)) { console.error('local copies only'); process.exit(1); }
(async () => {
  const port = 9800 + Math.floor(Math.random() * 90), c = spawn(process.env.CHROME || 'google-chrome', ['--headless=new', '--no-sandbox', '--remote-debugging-port=' + port, '--user-data-dir=' + DIR, 'about:blank'], { stdio: 'ignore' });
  let t; for (let i = 0; i < 60 && !t; i++) { await sl(300); try { t = (await (await fetch('http://127.0.0.1:' + port + '/json')).json()).find(x => x.type === 'page'); } catch (e) {} }
  const ws = new WebSocket(t.webSocketDebuggerUrl); await new Promise(r => ws.onopen = r); let id = 0; const w = {}; ws.onmessage = m => { const d = JSON.parse(m.data); if (w[d.id]) w[d.id](d.result); };
  const S = (method, params = {}) => new Promise(r => { const i = ++id; w[i] = r; ws.send(JSON.stringify({ id: i, method, params })); });
  await S('Page.enable'); await S('Page.navigate', { url: new URL('/robots.txt', U).href }); await sl(1500);
  const r = await S('Runtime.evaluate', { returnByValue: true, expression: `(o=>{for(const k in o)localStorage.setItem(k,o[k]);return location.origin+' '+localStorage.getItem('shg:bookings').length})(${fs.readFileSync(STORE, 'utf8')})` });
  console.log('RESULT seeded', r.result.value); await sl(1500); await S('Browser.close'); await sl(800); process.exit(0);
})();
