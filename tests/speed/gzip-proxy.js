// node gzip-proxy.js <listen> <target port> - php -S never compresses; nginx on the server does. For speed runs only.
const http = require('http'), zlib = require('zlib');
const [, , L, T] = process.argv;
http.createServer((q, s) => {
  const r = http.request({ host: '127.0.0.1', port: +T, path: q.url, method: q.method, headers: { ...q.headers, 'accept-encoding': 'identity' } }, a => {
    const h = { ...a.headers }, zip = /text|javascript|json|svg|manifest/.test(h['content-type'] || '') && /gzip/.test(q.headers['accept-encoding'] || '');
    if (zip) { delete h['content-length']; h['content-encoding'] = 'gzip'; }
    s.writeHead(a.statusCode, h);
    (zip ? a.pipe(zlib.createGzip({ level: 6 })) : a).pipe(s);
  });
  r.on('error', () => { s.writeHead(502); s.end(); });
  q.pipe(r);
}).listen(+L, '127.0.0.1');
