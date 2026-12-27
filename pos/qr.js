/* pos/qr.js - a QR code with no internet and no library (sf1, 27 Dec 2026): bytes, error level M, versions 1-10 (213 bytes).
   ShgQr(text) -> { n, get(x, y) }; ShgQr.svg(text) -> an <svg> for the screen and the slip. */
(function () {
  'use strict';
  var EC = [0, 10, 16, 26, 18, 24, 16, 18, 22, 22, 26], BL = [0, [[1, 16]], [[1, 28]], [[1, 44]], [[2, 32]], [[2, 43]], [[4, 27]], [[4, 31]], [[2, 38], [2, 39]], [[3, 36], [2, 37]], [[4, 43], [1, 44]]];
  var AL = [0, [], [6, 18], [6, 22], [6, 26], [6, 30], [6, 34], [6, 22, 38], [6, 24, 42], [6, 26, 46], [6, 28, 50]];
  var E = new Uint8Array(512), L = new Uint8Array(256);
  for (var i = 0, x = 1; i < 255; i++) { E[i] = E[i + 255] = x; L[x] = i; x <<= 1; if (x & 256) x ^= 285; }
  function mul(a, b) { return a && b ? E[L[a] + L[b]] : 0; }
  function ecc(d, n) {
    var g = [1], r = d.concat(Array(n).fill(0)), i, j;
    for (i = 0; i < n; i++) { var t = g.concat(0); for (j = 0; j < g.length; j++) t[j + 1] ^= mul(g[j], E[i]); g = t; }
    for (i = 0; i < d.length; i++) { var c = r[i]; if (c) for (j = 0; j < g.length; j++) r[i + j] ^= mul(g[j], c); }
    return r.slice(d.length);
  }
  function bch(v, poly, n) { var r = v << n, top = 31 - Math.clz32(poly); while (r && 31 - Math.clz32(r) >= top) r ^= poly << (31 - Math.clz32(r) - top); return v << n | r; }
  function make(text) {
    var b = Array.from(new TextEncoder().encode(text)), v = 1, cap;
    for (; v <= 10; v++) { cap = BL[v].reduce(function (a, x) { return a + x[0] * x[1]; }, 0); if (b.length + (v < 10 ? 2 : 3) <= cap) break; }
    if (v > 10) throw new Error('QR: too long');
    var bits = [], put = function (x, n) { while (n--) bits.push(x >> n & 1); };
    put(4, 4); put(b.length, v < 10 ? 8 : 16); b.forEach(function (x) { put(x, 8); }); put(0, Math.min(4, cap * 8 - bits.length)); while (bits.length % 8) bits.push(0);
    var d = []; for (i = 0; i < bits.length; i += 8) d.push(parseInt(bits.slice(i, i + 8).join(''), 2)); for (i = 0; d.length < cap; i++) d.push(i % 2 ? 17 : 236);
    var D = [], C = [], at = 0; BL[v].forEach(function (g) { for (var k = 0; k < g[0]; k++) { var p = d.slice(at, at += g[1]); D.push(p); C.push(ecc(p, EC[v])); } });
    var out = [], k; for (i = 0; i < 60; i++) for (k = 0; k < D.length; k++) if (i < D[k].length) out.push(D[k][i]); for (i = 0; i < EC[v]; i++) for (k = 0; k < C.length; k++) out.push(C[k][i]);
    var n = 17 + 4 * v, m = [], fix = []; for (i = 0; i < n; i++) { m.push(new Uint8Array(n)); fix.push(new Uint8Array(n)); }
    var set = function (x, y, c) { if (x >= 0 && y >= 0 && x < n && y < n) { m[y][x] = c ? 1 : 0; fix[y][x] = 1; } };
    for (i = 0; i < n; i++) { set(6, i, i % 2 === 0); set(i, 6, i % 2 === 0); }
    [[3, 3], [n - 4, 3], [3, n - 4]].forEach(function (p) { for (var y = -4; y < 5; y++) for (var x = -4; x < 5; x++) { var r = Math.max(Math.abs(x), Math.abs(y)); set(p[0] + x, p[1] + y, r !== 2 && r !== 4); } });
    AL[v].forEach(function (y) { AL[v].forEach(function (x) { if ((x === 6 && (y === 6 || y === n - 7)) || (y === 6 && x === n - 7)) return; for (var a = -2; a < 3; a++) for (var c = -2; c < 3; c++) set(x + c, y + a, Math.max(Math.abs(a), Math.abs(c)) !== 1); }); });
    var form = function (mask) { var f = bch(mask, 1335, 10) ^ 21522, q; for (q = 0; q < 15; q++) { var c = f >> q & 1; if (q < 6) set(8, q, c); else if (q < 8) set(8, q + 1, c); else if (q === 8) set(7, 8, c); else set(14 - q, 8, c); if (q < 8) set(n - 1 - q, 8, c); else set(8, n - 15 + q, c); } set(8, n - 8, 1); };
    form(0);
    if (v > 6) { var w = bch(v, 7973, 12); for (i = 0; i < 18; i++) { set(n - 11 + i % 3, i / 3 | 0, w >> i & 1); set(i / 3 | 0, n - 11 + i % 3, w >> i & 1); } }
    var pos = 0; for (var r = n - 1; r > 0; r -= 2) { if (r === 6) r = 5; for (i = 0; i < n; i++) for (k = 0; k < 2; k++) { var X = r - k, Y = (r + 1 & 2) ? i : n - 1 - i; if (!fix[Y][X]) { m[Y][X] = pos < out.length * 8 ? out[pos >> 3] >> (7 - (pos & 7)) & 1 : 0; pos++; } } }
    var M = [function (x, y) { return (x + y) % 2; }, function (x, y) { return y % 2; }, function (x) { return x % 3; }, function (x, y) { return (x + y) % 3; }, function (x, y) { return ((x / 3 | 0) + (y / 2 | 0)) % 2; }, function (x, y) { return x * y % 2 + x * y % 3; }, function (x, y) { return (x * y % 2 + x * y % 3) % 2; }, function (x, y) { return ((x + y) % 2 + x * y % 3) % 2; }];
    var flip = function (q) { for (var y = 0; y < n; y++) for (var x = 0; x < n; x++) if (!fix[y][x] && !M[q](x, y)) m[y][x] ^= 1; };
    var bad = function () { var s = 0, dark = 0, y, x; for (y = 0; y < n; y++) for (var h = 0; h < 2; h++) { var run = 0, was = -1, row = ''; for (x = 0; x < n; x++) { var c = h ? m[x][y] : m[y][x]; row += c; if (c === was) { run++; if (run === 5) s += 3; else if (run > 5) s++; } else { was = c; run = 1; } } var z = -1; while ((z = row.indexOf('1011101', z + 1)) >= 0) if (row.slice(z - 4, z) === '0000' || row.slice(z + 7, z + 11) === '0000') s += 40; }
      for (y = 0; y < n; y++) for (x = 0; x < n; x++) { dark += m[y][x]; if (x && y && m[y][x] === m[y - 1][x] && m[y][x] === m[y][x - 1] && m[y][x] === m[y - 1][x - 1]) s += 3; } return s + 10 * Math.floor(Math.abs(dark * 20 / (n * n) - 10)); };
    var best = 0, low = 1e9; for (k = 0; k < 8; k++) { flip(k); form(k); var sc = bad(); flip(k); if (sc < low) { low = sc; best = k; } }
    flip(best); form(best);
    return { n: n, get: function (x, y) { return m[y][x]; } };
  }
  make.svg = function (text, cls) {
    var q = make(text), n = q.n + 8, p = ''; for (var y = 0; y < q.n; y++) for (var x = 0; x < q.n; x++) if (q.get(x, y)) p += 'M' + (x + 4) + ' ' + (y + 4) + 'h1v1h-1z';
    return '<svg class="' + (cls || 'qr') + '" xmlns="http://www.w3.org/2000/svg" viewBox="0 0 ' + n + ' ' + n + '" shape-rendering="crispEdges"><path fill="#fff" d="M0 0h' + n + 'v' + n + 'H0z"/><path d="' + p + '"/></svg>';
  };
  window.ShgQr = make;
})();
