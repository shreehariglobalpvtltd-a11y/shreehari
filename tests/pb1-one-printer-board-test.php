<?php
/**
 * pb1-one-printer-board-test.php (1 Jan 2027, owner: "euta matra thermal printer ... counter wise alag alag color le fill,
 * cash ho ki online number kai tala"). Reads files only: one printer on the POS setup page, the ticket's paper in the sale's
 * own answer, and a sold berth filled with its counter's colour with the money word under its number.
 */
declare(strict_types=1);
if (PHP_SAPI !== 'cli') { http_response_code(403); exit('CLI only.'); }
require_once dirname(__DIR__) . '/includes/bootstrap.php';
if (!str_contains(DB_NAME, 'test')) { exit("Refusing to run: not a test database.\n"); }
$pass = 0; $fail = 0;
function check(string $l, bool $ok): void { global $pass, $fail; $ok ? $pass++ : $fail++; echo '  ' . ($ok ? 'PASS' : 'FAIL') . "  $l\n"; }
$src = static fn(string $f): string => (string) file_get_contents(dirname(__DIR__) . '/' . $f);
[$pos, $board, $css, $rep] = array_map($src, ['pos/pos.js', 'pos/board.js', 'pos/pos.css', 'api/pos-report.php']);

echo "one printer\n";
check('no list of three and no "make it the main one" any more', !str_contains($pos, '/3)') && !str_contains($pos, 'मुख्य बनाउने'));
check('a printer kept beside the chosen one by an older version is let go', str_contains($pos, "if (p.now) for (const x of p.saved || []) if (x.id !== p.now) await W.call('drop'"));
check('another printer takes the place of the old one, only once it really is the chosen one', preg_match("/if \(now\.now === id\) \{ for \(const x of now\.saved \|\| \[\]\) if \(x\.id !== id\) await W\.call\('drop'/", $pos) === 1);
check('a failed choice leaves the old printer', strpos($pos, "try { await W.call('choose', { id }); }") < strpos($pos, 'if (now.now === id)'));
check('the list opens only with no printer, on "change", or after a search', str_contains($pos, 'open = !cur || prnPick || !!found') && str_contains($pos, 'data-pchg'));

echo "the paper comes with the answer\n";
check('every counter sale asks for its slip in the same answer', str_contains($pos, "slip: only && q[0] && !far(q[0].cc) ? 1 : 0"));
check('and prints that one, with no second question', str_contains($pos, 'printTicket(b, slips.get(b.id))') && str_contains($pos, 'if (x.slip && !cfg.auto) slips.set(b.id, x.slip)'));

check('a counter with its own printer prints its own tickets there, whatever "print where" says', str_contains($pos, '!(W && prnHere && cc === cfg.code)') && substr_count($pos, "cfg.out === 'desk'") === 1);

echo "the board\n";
check('one colour for a counter, everywhere', str_contains($board, 'window.ShgDeskHue = ') && str_contains($board, 'const DH = window.ShgDeskHue') && str_contains($pos, 'window.ShgDeskHue(x.dc)'));
check('the counters we have keep a colour of their own', preg_match('/FIX = \{ MSA: 1, AMD: 2, SRT: 3, BRD: 4, RJT: 5, GDH: 6, HMT: 7, EMB: 8, NPJ: 9, NPJD: 10, RPD: 11, KHL: 12 \}/', $board) === 1);
check('unpaid is said before cash and online', preg_match("/const how = p => p\.due > 0 \? \['d', 'बाँकी'\]/u", $board) === 1);
check('the berth carries the counter code and the money word', str_contains($board, "esc(p.dc || (p.by === 'online' ? 'WEB' : ''))") && str_contains($board, '<small class="py \' + k[0]'));
check('a sold berth is filled', str_contains($css, '.bt.sold::after{background:var(--h)'));
check('by counter first, by pickup place on a press, and it is remembered', str_contains($board, "tint: 'desk'") && str_contains($board, "localStorage.setItem('sbTint', B.tint)"));
check('the report row names its counter code', str_contains($rep, "'dc' => (string) \$code"));
foreach (['pos/pos.js', 'pos/board.js', 'pos/pos.css'] as $f) { check("$f has one kind of line ending", substr_count($src($f), "\r") === 0); }

echo "\n$pass passed, $fail failed\n";
exit($fail > 0 ? 1 : 0);
