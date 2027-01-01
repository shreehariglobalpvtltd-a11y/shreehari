<?php
/**
 * tl1-pos-ui-test.php (27 Dec 2026) - the POS board's buttons, sheets and ticket check (pos/act.js), as far as they can be read
 * without a browser: every file is listed and versioned, server text cannot reach the page unescaped, and what act.js asks for is
 * what api/pos-act.php answers. Reads files only; the database guard is here because every test of this folder has it.
 */
declare(strict_types=1);
if (PHP_SAPI !== 'cli') { http_response_code(403); exit('CLI only.'); }
require_once dirname(__DIR__) . '/includes/bootstrap.php';
if (!str_contains(DB_NAME, 'test')) { exit("Refusing to run: not a test database.\n"); }
$pass = 0; $fail = 0;
function check(string $l, bool $ok, mixed $x = ''): void { global $pass, $fail; $ok ? $pass++ : $fail++; echo '  ' . ($ok ? 'PASS' : 'FAIL') . "  $l" . (!$ok && $x !== '' && $x !== [] ? ' - ' . (is_string($x) ? $x : json_encode($x, 256 | 64)) : '') . "\n"; }
$root = dirname(__DIR__);
$src  = static fn(string $f): string => (string) file_get_contents($root . '/' . $f);
$all  = static function (string $re, string $s, int $g = 1): array { preg_match_all($re, $s, $m); return array_values(array_unique($m[$g] ?? [])); };
[$act, $css, $html, $pos, $board, $sw, $api, $rule] = array_map($src, ['pos/act.js', 'pos/act.css', 'pos/index.html', 'pos/pos.js', 'pos/board.js', 'pos/sw.js', 'api/pos-act.php', 'includes/posact.php']);

echo "files and versions\n";
$page = $all('~(?:src|href)="(/(?:pos|assets)/[^"]+\.(?:js|css)\?v=\w+)"~', $html);
$kept = $all("~'(/[^']+)'~", (string) substr($sw, (int) strpos($sw, 'var FILES'), (int) strpos($sw, '];') - (int) strpos($sw, 'var FILES')));
check('every script and style of the page is kept for a time without internet, with the same ?v=', $page !== [] && array_diff($page, $kept) === [], array_values(array_diff($page, $kept)));
check('and the worker keeps no file or version the page does not ask for', array_diff(array_filter($kept, static fn(string $f): bool => str_contains($f, '?v=')), $page) === []);
check('every kept file is there (one missing file and the worker never installs)', array_filter($kept, static fn(string $f): bool => !is_file($root . (string) strtok($f, '?'))) === []);
check('act.js and act.css are among them', preg_grep('~^/pos/act\.js\?v=~', $page) !== [] && preg_grep('~^/pos/act\.css\?v=~', $page) !== []);
$v = static fn(string $f): int => preg_match('~/pos/' . preg_quote($f, '~') . '\?v=(\d+)~', $html, $m) === 1 ? (int) $m[1] : 0;
check('versions are above the live ones (worker 9, pos.js 8, board.js 1, pos.css 6)', preg_match("/var V = 'pos-(\d+)'/", $sw, $m) === 1 && (int) $m[1] > 9 && $v('pos.js') > 8 && $v('board.js') > 1 && $v('pos.css') > 6);
check('act.js is loaded before pos.js, which starts it', strpos($html, '/pos/act.js') < strpos($html, '/pos/pos.js') && strpos($html, '/pos/act.js') !== false);
check('no address outside this site', $all('~(?:src|href|import)\s*=?\s*[\'"(](https?://[^\'")]+)~', $act . $html . $css) === []);
check('the reader for browsers without BarcodeDetector is on this site', str_contains($act, "'/assets/agentpro/vendor/jsQR.js'") && is_file($root . '/assets/agentpro/vendor/jsQR.js'));
foreach (['pos/act.js', 'pos/board.js', 'pos/pos.js', 'pos/sw.js', 'pos/index.html', 'pos/act.css'] as $f) { $s = $src($f); $n = substr_count($s, "\n"); $r = substr_count($s, "\r\n"); if ($r !== 0 && $r !== $n) { check("$f has one kind of line ending", false, "$r of $n"); } }

echo "hooks\n";
check('pos.js starts it, and lives without it (an app that has not packed the file)', str_contains($pos, 'if (window.ShgAct) P.act = window.ShgAct(P)'));
check('a finished sale is told to it', str_contains($pos, "new CustomEvent('shg:sold'") && str_contains($act, "addEventListener('shg:sold'"));
check('the board calls it with and without a passenger', str_contains($board, 'P.act && P.act.card(null)') && str_contains($board, 'if (P.act) P.act.card(p)'));
check('a move prints the new paper by itself and asks no second question', preg_match('/async function moveTo.*?\n  }\n/s', str_replace("\r\n", "\n", $board), $mv) === 1 && str_contains($mv[0], 'P.printNew(p.pnr, p.dc, r.data.slip') && !str_contains($mv[0], 'printPnr') && substr_count($mv[0], 'P.ask(') === 1);
$movePhp = $src('api/pos-move.php'); check('one seat move on the server: the board\'s door calls PosAct::move and nothing of its own', str_contains($movePhp, 'PosAct::move(') && !str_contains($movePhp, 'transferSeat') && substr_count($rule, 'Seats::transferSeat(') === 1);
check('moving stays api/pos-move.php', !str_contains($act, "action: 'move'") && str_contains($board, '/api/pos-move.php'));

echo "text from the server\n";
check('one place writes HTML, and it takes nothing but h`..`', substr_count($act, 'innerHTML') === 1 && str_contains($act, 'const put = (e, x) => { if (!(x instanceof Html)) throw') && preg_match('/insertAdjacentHTML|outerHTML\s*=|document\.write|createContextualFragment|\beval\(|new Function/', $act) === 0);
check('h`..` escapes with the page\'s esc()', str_contains($act, ': esc(v);') && preg_match('/const \{ \$, esc,/', $act) === 1);
check('HTML is made in h`..` only', substr_count($act, 'new Html(') === 1 && str_contains($act, 'const h = (t, ...v) => new Html('));
$asks = $all('/P\.ask\(([^\n]*)/', $act);
check('questions use it too', count($asks) >= 2 && array_filter($asks, static fn(string $l): bool => preg_match('/, h`[^`]*(?:`[^`]*)*`\.s, \[/', $l) !== 1) === [], $asks);
check('a link from the server is opened only as http(s), a photo only from /admin/', str_contains($act, 'web = u => /^https?:') && str_contains($act, '/^\/admin\/') && str_contains($act, "window.open(u, '_blank', 'noopener')"));

echo "what it asks is what the server answers\n";
$sent = $all("/action: '(\w+)'/", $act); $sent[] = 'photo';
$door = $all("/case '(\w+)':/", $api);
check('every action exists: ' . implode(', ', array_unique($sent)), str_contains($act, "f.append('action', 'photo')") && array_diff($sent, $door) === [], array_values(array_diff($sent, $door)));
$can = array_values(array_diff($all('/\bcan\.(\w+)/', $act), []));
check('every button has its own can{} on the server: ' . implode(', ', $can), count($can) >= 6 && array_filter($can, static fn(string $k): bool => preg_match("/'can' => \[.*?'" . $k . "'\s*=>/s", $rule) !== 1) === []);
foreach (['share' => ['url', 'text', 'wa'], 'party' => ['pax', 'name', 'seat', 'label', 'on', 'sid'], 'check' => ['tone', 'title', 'lines', 'pnr', 'due', 'canBoard', 'needs'], 'quote' => ['refund', 'pct', 'request', 'text']] as $what => $keys) {
    $gone = array_values(array_filter($keys, static fn(string $k): bool => !str_contains($rule, "'$k' =>")));
    check("$what: the names are the server's", $gone === [], $gone);
}
check('no amount is ever sent', preg_match("/action: 'pay', pnr: c\.pnr, mode, ref:[^}]*}/", $act, $m) === 1 && preg_match('/amount|total|due/', $m[0]) === 0);
check('the four ways to pay are the server\'s', array_diff($all("/\['(cash|upi|esewa|bank)',/", $act), $all("/'(cash|upi|esewa|bank)' => \[/", $rule)) === [] && count($all("/\['(cash|upi|esewa|bank)',/", $act)) === 4);
check('an empty choice of seats is never sent (to the server it means the whole ticket)', substr_count($act, 'many && !pick.size') >= 3);

echo "what is said and how it is used\n";
check('no fix: it says it goes by the timetable', str_contains($act, 'समयतालिका अनुसार · by timetable, not GPS') && str_contains($act, 'Last seen, not live'));
check('an "arrived" that is only the clock\'s says so on the chip, and gives way to live GPS in the strip', str_contains($board, "t.sure ? '🏁 पुग्यो' : '🏁 समयतालिका अनुसार पुगिसक्यो'") && str_contains($act, "(st === 'arrived' && (B.d.trip.sure || !w.live || since >= 5))"));
check('the refund that was shown is sent with the cancel', str_contains($act, 'expect: q.refund'));
check('of several codes in the picture the ticket\'s own is taken', str_contains($act, 'l.find(x => TICKET.test(x)) || l[0]') && preg_match('~const TICKET = /(.+)/i;~', $act, $m) === 1 && preg_match('/' . $m[1] . '/i', 'SHG123-AB2K7Q') === 1 && preg_match('/' . $m[1] . '/i', 'SHG-TICKET|SHG-2026-00705|x') === 1 && preg_match('/' . $m[1] . '/i', 'https://www.shreehariglobal.in/ticket/view.php?code=ABCDEFGHJK') === 0);
check('the bus is asked at most once a minute', str_contains($act, 'Date.now() - x.at > 60000'));
check('"Boarded" at the door only when the server says canBoard', preg_match_all('/d\.canBoard [!=]== true/', $act) === 2 && substr_count($act, "bt('zboard'") === 1);
check('the camera is stopped on close, on hide and when it comes too late', preg_match('/function unscan\(\) \{ stopCam\(\)/', $act) === 1 && str_contains($act, 'if (document.hidden) stopCam()') && str_contains($act, 'if (dead()) { s.getTracks().forEach(t => t.stop())'));
check('a new driver link warns that the old ones stop', str_contains($act, 'पुराना सबै लिङ्क बन्द हुन्छन्') && str_contains($act, 'Every old link of this bus stops'));
check('F9 cannot sell under a sheet, Esc leaves', str_contains($act, "if (/^F[2349]\$/.test(e.key)) { e.preventDefault(); e.stopPropagation(); return; }") && str_contains($act, 'else if (B.move && P.page() ==='));
check('a photo is made small before it is sent', str_contains($act, '1600 / Math.max(im.width, im.height)') && str_contains($act, "'image/jpeg'"));
$low = array_filter(array_map('intval', $all('/\.btn[^{}]*\{[^}]*min-height:(\d+)px/', $css)), static fn(int $h): bool => $h < 44);
check('no button is made lower than 44 px', $low === [], $low);

$node = trim((string) shell_exec((DIRECTORY_SEPARATOR === '\\' ? 'where node 2>NUL' : 'command -v node 2>/dev/null')));
if ($node !== '') {
    foreach (['act', 'board', 'link', 'pos', 'sw'] as $f) { exec('node --check ' . escapeshellarg("$root/pos/$f.js") . ' 2>&1', $o, $rc); check("node --check pos/$f.js", $rc === 0, implode(' ', array_slice($o, 0, 3))); $o = []; }
    $run = tempnam(sys_get_temp_dir(), 'tl1') . '.js'; file_put_contents($run, <<<'JS'
/* the real board.js moves a passenger, the real printNew of pos.js prints; only the page, the net and the printer are pretended */
const fs = require('fs'), root = process.argv[2], src = f => fs.readFileSync(root + '/pos/' + f, 'utf8').replace(/\r\n/g, '\n'), out = {};
const mk = () => { const h = {}; return { h, classList: { add() {}, remove() {}, toggle() {}, contains: () => false }, dataset: {}, style: {}, value: '', innerHTML: '', textContent: '', hidden: false, addEventListener: (k, f) => { h[k] = f; }, querySelector: () => null, append() {}, focus() {} }; };
const els = {}, $ = id => els[id] = els[id] || mk();
global.window = {}; global.document = { querySelectorAll: () => [], hidden: true, addEventListener() {} }; global.matchMedia = () => ({ matches: false }); global.setInterval = () => 0;
eval(src('board.js'));
const cut = (a, b) => { const s = src('pos.js'), i = s.indexOf(a); return s.slice(i, s.indexOf(b, i)); };
async function world(answers, page) {
  const w = { posts: [], said: [], printed: [], store: { 'tk:SHG-1': 'C5 old', 'tk:bill1': 'C5 old' } }, slip = t => '<div class="pnr">' + t + '</div>';
  const bills = [{ id: 'bill1', pnr: 'SHG-1' }], cfg = { out: 'here' }, far = () => false, DB = { get: async k => k in w.store ? { html: w.store[k] } : null, put: async d => { if (d.id.startsWith('tk:')) w.store[d.id] = d.html; } };
  const print = async h => { w.printed.push(h); }, say = m => { w.said.push(m); }, day = () => '2027-01-01', notPrinted = e => say('NOT PRINTED ' + e.message), L = {};
  global.DOMParser = class { parseFromString(t) { return { querySelectorAll: () => [], documentElement: { outerHTML: t } }; } };
  global.fetch = async () => ({ ok: page.ok, status: page.status, text: async () => page.text || '' });
  const { ticketHtml, printPnr, printNew, forget } = eval('(() => {' + cut('  async function ticketHtml(', '  async function printTicket(') + cut('  async function forget(', '\n\n  /* ---------- selling') + '; return { ticketHtml, printPnr, printNew, forget }; })()');
  const seats = { L15: { l: 'C5', s: 'booked', p: 7, g: 'M', u: '' }, L31: { l: 'D5', s: 'open', g: '', u: '' } };
  const api = async (u, b) => { if (!b) return { ok: true, data: { date: '2027-01-01', dir: 'toNepal', sid: 9, stops: [], buses: [{ sid: 9 }], seats, pax: [{ id: 7, name: 'Ram', pnr: 'SHG-1', sn: 'L15', seat: 'C5', dc: '', by: 'counter', pay: '', ok: true, desk: '', stop: '', drop: '' }], decks: [], places: [], desks: [], sum: { n: 1, on: 0, due: 0 }, trip: { state: 'wait', dep: '2027-01-01T13:00:00', sure: true } } };
    w.posts.push(b); const a = answers.shift(); if (a === 'lost') throw new TypeError('net'); return a === 'ok' ? { ok: true, data: { slip: slip('D5 new'), already: w.posts.length > 1 }, msg: '' } : a === 'noslip' ? { ok: true, data: { slip: '' }, msg: '' } : { ok: false, msg: a }; };
  const P = { $, esc: String, cash: String, nice: String, clock: String, day, api, say, ask: async () => 1, fx() {}, sleep: async () => {}, DB, live: () => ({ net: true, staff: {} }), page: () => 'seat', st: {}, setup: () => ({}), pinned() {}, dropAsk() {}, ownQ: () => '', ownOk: () => false, soldHere: () => new Set(), bedOf: () => null, wished: () => new Set(), printNew, printPnr, forget };
  const B = window.ShgBoard(P); await B.load(); const tap = d => $('p-seat').h.click({ target: { closest: () => ({ dataset: d }) } });
  tap({ mv: 7 }); tap({ s: 'L31' }); for (let i = 0; i < 60; i++) await new Promise(r => setImmediate(r));
  return { posts: w.posts.length, printed: w.printed.join('|'), said: w.said.join(' | '), kept: w.store, again: await ticketHtml('SHG-1', 'SHG-1').catch(e => 'ERR'), bill: await ticketHtml('SHG-1', 'bill1').catch(e => 'ERR') };
}
(async () => {
  const dead = { ok: false, status: 500 };
  out.fine = await world(['ok'], dead); out.lost = await world(['lost', 'ok'], dead); out.gone = await world(['lost', 'lost'], dead); out.noslip = await world(['noslip'], dead); out.no = await world(['sold'], dead);
  console.log(JSON.stringify(out));
})();
JS);
    exec('node ' . escapeshellarg($run) . ' ' . escapeshellarg($root) . ' 2>&1', $o, $rc); @unlink($run); @unlink(substr($run, 0, -3)); $g = json_decode((string) end($o), true) ?: []; $why = $g !== [] ? $g : array_slice($o, 0, 8);
    $new = static fn(array $w): bool => $w['printed'] === '<!doctype html><div class="pnr">D5 new</div>' && !str_contains(implode(' ', $w['kept']), 'C5') && str_contains($w['again'], 'D5 new') && $w['bill'] === 'ERR';
    check('moved: the server\'s new paper is printed with the ticket page down, the old one can never print again', $rc === 0 && $new($g['fine'] ?? ['printed' => '']) && $g['fine']['posts'] === 1, $why);
    check('the answer was lost: asked once more, then the new paper', $new($g['lost'] ?? ['printed' => '']) && $g['lost']['posts'] === 2, $g['lost'] ?? $why);
    check('no answer twice: it says the seat may have moved, prints nothing and trusts no kept paper', ($g['gone']['posts'] ?? 0) === 2 && $g['gone']['printed'] === '' && !str_contains(implode(' ', $g['gone']['kept']), 'C5') && str_contains($g['gone']['said'], 'may have moved'), $g['gone'] ?? $why);
    check('moved but no paper came: "not printed", never the kept one', ($g['noslip']['printed'] ?? 'x') === '' && str_contains($g['noslip']['said'], 'NOT PRINTED') && !str_contains(implode(' ', $g['noslip']['kept']), 'C5'), $g['noslip'] ?? $why);
    check('refused: said, nothing printed, the kept paper stays', ($g['no']['printed'] ?? 'x') === '' && str_contains($g['no']['said'], 'sold') && $g['no']['kept']['tk:SHG-1'] === 'C5 old', $g['no'] ?? $why);
} else { echo "  (no node here: the scripts were not parsed)\n"; }
echo "\n$pass passed, $fail failed\n";
exit($fail > 0 ? 1 : 0);
