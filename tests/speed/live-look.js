// node live-look.js <url> <png> - what a fresh Chrome on this machine gets from a page: requests, errors, paint, a picture
const { spawn } = require('child_process'), fs = require('fs'); const [, , U, OUT] = process.argv; const sl = ms => new Promise(r => setTimeout(r, ms));
(async () => {
  const c = spawn('google-chrome', ['--headless=new', '--no-sandbox', '--remote-debugging-port=9555', '--user-data-dir=/tmp/ll', 'about:blank'], { stdio: 'ignore' });
  let t; for (let i = 0; i < 60 && !t; i++) { await sl(300); try { t = (await (await fetch('http://127.0.0.1:9555/json')).json()).find(x => x.type === 'page'); } catch (e) {} }
  const ws = new WebSocket(t.webSocketDebuggerUrl); await new Promise(r => ws.onopen = r); let id = 0; const w = {}, rq = {}, ev = [], t0 = Date.now();
  ws.onmessage = m => { const d = JSON.parse(m.data), p = d.params; if (d.id) return w[d.id] && w[d.id](d.result || d.error);
    if (d.method === 'Network.requestWillBeSent') rq[p.requestId] = { u: p.request.url, s: Date.now() - t0 };
    if (d.method === 'Network.responseReceived' && rq[p.requestId]) rq[p.requestId].c = p.response.status + ' ' + p.response.protocol;
    if (d.method === 'Network.loadingFinished' && rq[p.requestId]) rq[p.requestId].f = Date.now() - t0;
    if (d.method === 'Network.loadingFailed' && rq[p.requestId]) rq[p.requestId].x = p.errorText;
    if (d.method === 'Runtime.exceptionThrown') ev.push(p.exceptionDetails.exception?.description?.slice(0, 160)); };
  const S = (m, p = {}) => new Promise(r => { const i = ++id; w[i] = r; ws.send(JSON.stringify({ id: i, method: m, params: p })); });
  await S('Network.enable'); await S('Page.enable'); await S('Runtime.enable'); await S('Emulation.setDeviceMetricsOverride', { width: 412, height: 823, deviceScaleFactor: 1, mobile: true });
  S('Page.navigate', { url: U }); await sl(25000);
  const v = Object.values(rq);
  console.log('RESULT look', v.length, 'requests; not finished:', v.filter(x => !x.f && !x.x).length, 'failed:', v.filter(x => x.x).length);
  v.filter(x => x.x || !x.f || x.f - x.s > 4000 || !/^(200|204|30)/.test(x.c || '')).slice(0, 25).forEach(x => console.log('RESULT   slow/odd', x.s, x.f || '-', x.c || '-', x.x || '', x.u.slice(0, 90)));
  const e = await Promise.race([S('Runtime.evaluate', { returnByValue: true, expression: 'JSON.stringify({rs:document.readyState,paint:performance.getEntriesByType("paint").map(p=>p.name+" "+Math.round(p.startTime)),title:document.title,text:document.body?document.body.innerText.slice(0,160):""})' }), sl(5000)]);
  console.log('RESULT page', e?.result?.value || 'no answer'); console.log('RESULT errors', JSON.stringify(ev.slice(0, 6)));
  const s = await Promise.race([S('Page.captureScreenshot', { format: 'png' }), sl(8000)]); if (s?.data) fs.writeFileSync(OUT, Buffer.from(s.data, 'base64')); console.log('RESULT picture', s?.data ? 'ok' : 'none');
  c.kill(); process.exit(0);
})();
