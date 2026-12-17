// node tests/speed/make-sounds.js <path to ffmpeg>
// Makes assets/audio/ui-*.mp3 from the site's own tones: 19-premium.js (both sound packs), 30-hyperos.js (ticket ready),
// 43-onetap.js (bell, beep), 38-voice.js, 42-cphome.js and the pay sheet's "paid" chime (includes/paysheet.php, copied below) run on a silent OfflineAudioContext in Chrome, then ffmpeg packs the result.
// Run it again only after one of those tones is changed. Needs Chrome; nothing is played and no page of the site is opened.
const { spawn, execFileSync } = require('child_process'), fs = require('fs'), os = require('os'), path = require('path'), http = require('http');
const ff = process.argv[2], root = path.join(__dirname, '..', '..'), sl = ms => new Promise(r => setTimeout(r, ms));
if (!ff) { console.error('give the path to ffmpeg'); process.exit(1); }
const read = f => fs.readFileSync(path.join(root, f), 'utf8');
const cut = (src, from, to) => { const a = src.indexOf(from), b = src.indexOf(to, a); if (a < 0 || b < 0) throw new Error('not found: ' + from); return src.slice(a, b); };
const premium = read('assets/js/19-premium.js'), hyper = read('assets/js/30-hyperos.js'), one = read('assets/js/43-onetap.js');
const feel = (pack, kind) => `localStorage.setItem('shg:soundpack','${pack}');localStorage.removeItem('shg:sound');${premium};SHGFeel.play('${kind}',true)`;
const tones = name => `const w=window,actx0=1;let actx=null;const ring=()=>false;${cut(one, '  function bell(t0) {', '  function mantraPlay() {')};${cut(one, '  function beep() {', '  function again() {')};${name}`;
const SOUNDS = {};
for (const p of ['pixel', 'classic']) for (const k of ['success', 'ticket', 'notify', 'error']) SOUNDS[p + '-' + k] = [feel(p, k), 2.2];
SOUNDS.magic = [`${hyper};hyperOS.initAudio();hyperOS.playAiTicketMagic()`, 1.7];
SOUNDS.swap = [`${hyper};hyperOS.initAudio();hyperOS.playRouteSwap()`, 0.4];
SOUNDS.remind = [`const A=window.AudioContext;let ac=null;${cut(read('assets/js/38-voice.js'), '      ac = ac || new A();', '    } catch (e) {}')}`, 0.7];
SOUNDS['paid-home'] = [`const C=window.AudioContext;${cut(read('assets/js/42-cphome.js'), 'var c = new C();', '      setTimeout(').replace(/if \(c\.state[^}]*\}/, '')}`, 0.8];
SOUNDS.bell = [tones('bell(0)'), 3.4];
SOUNDS.beep = [tones('beep()'), 0.5];
SOUNDS.paid = ["const c=new AudioContext();[[880,0],[1318.5,.11]].forEach(f=>{const o=c.createOscillator(),g=c.createGain();o.frequency.value=f[0];g.gain.setValueAtTime(.0001,f[1]);g.gain.exponentialRampToValueAtTime(.16,f[1]+.02);g.gain.exponentialRampToValueAtTime(.0001,f[1]+.16);o.connect(g);g.connect(c.destination);o.start(f[1]);o.stop(f[1]+.17)})", 0.29];
const find = () => [process.env.CHROME, 'C:/Program Files/Google/Chrome/Application/chrome.exe', '/usr/bin/google-chrome'].find(p => p && fs.existsSync(p));
(async () => {
  const srv = http.createServer((q, r) => { r.setHeader('Content-Type', 'text/html'); r.end('<!doctype html><body></body>'); }); await new Promise(r => srv.listen(0, '127.0.0.1', r));
  const port = 9500 + Math.floor(Math.random() * 90), dir = fs.mkdtempSync(path.join(os.tmpdir(), 'shg-snd-'));
  const c = spawn(find(), ['--headless=new', '--mute-audio', '--remote-debugging-port=' + port, '--user-data-dir=' + dir, 'about:blank'], { stdio: 'ignore' });
  let t; for (let i = 0; i < 120 && !t; i++) { await sl(250); try { t = (await (await fetch('http://127.0.0.1:' + port + '/json')).json()).find(x => x.type === 'page'); } catch (e) {} }
  const ws = new WebSocket(t.webSocketDebuggerUrl); await new Promise(r => ws.onopen = r); let id = 0; const w = {};
  const S = (m, p = {}) => new Promise(r => { const i = ++id; w[i] = r; ws.send(JSON.stringify({ id: i, method: m, params: p })); });
  ws.onmessage = m => { const d = JSON.parse(m.data); if (w[d.id]) w[d.id](d.result); };
  let bad = 0;
  for (const [name, [code, len]] of Object.entries(SOUNDS)) {
    await S('Page.navigate', { url: 'http://127.0.0.1:' + srv.address().port + '/' + name }); await sl(700);
    const r = await S('Runtime.evaluate', { awaitPromise: true, returnByValue: true, expression: `(async()=>{const O=new OfflineAudioContext(1,44100*${len},44100);window.AudioContext=window.webkitAudioContext=function(){return O};{${code}};const f=(await O.startRendering()).getChannelData(0),v=new Int16Array(f.length);let top=0;for(let i=0;i<f.length;i++){top=Math.max(top,Math.abs(f[i]));v[i]=Math.max(-1,Math.min(1,f[i]))*32767}let b='',u=new Uint8Array(v.buffer);for(let i=0;i<u.length;i+=8192)b+=String.fromCharCode.apply(null,u.subarray(i,i+8192));return JSON.stringify({top,b:btoa(b)})})()` });
    if (r.exceptionDetails) { bad++; console.log(name, 'FAILED', r.exceptionDetails.exception.description); continue; }
    const o = JSON.parse(r.result.value), raw = path.join(dir, name + '.raw'), out = path.join(root, 'assets/audio/ui-' + name + '.mp3');
    if (o.top < 0.01 || o.top > 1) { bad++; console.log(name, 'bad level', o.top); continue; }
    fs.writeFileSync(raw, Buffer.from(o.b, 'base64'));
    execFileSync(ff, ['-y', '-loglevel', 'error', '-f', 's16le', '-ar', '44100', '-ac', '1', '-i', raw, '-af', 'areverse,silenceremove=start_periods=1:start_threshold=-66dB,areverse', '-map_metadata', '-1', '-b:a', '48k', out]);
    console.log(name.padEnd(16), 'level', o.top.toFixed(3), fs.statSync(out).size, 'bytes');
  }
  c.kill(); srv.close(); await sl(400); process.exit(bad ? 1 : 0);
})();
