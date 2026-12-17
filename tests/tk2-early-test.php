<?php
/** tk2 (17 Dec 2026): My Bookings and a kept ticket are drawn at once (shgGoDraw, app.template.html). No database. */
declare(strict_types=1);
$root = dirname(__DIR__); $ok = 0; $bad = 0;
function check(string $w, bool $c, string $x = ''): void { global $ok, $bad; $c ? $ok++ : $bad++; echo ($c ? '  PASS  ' : '  FAIL  ') . $w . (!$c && $x !== '' ? ' - ' . $x : '') . "\n"; }
$idx = (string) file_get_contents($root . '/index.php'); $tpl = (string) file_get_contents($root . '/app.template.html');
preg_match('~function shg_first_paint_strings\(.*?\n\}\n~s', str_replace("\r", '', $idx), $f);
$fn = str_replace('__DIR__', var_export($root, true), $f[0] ?? ''); $tmp = tempnam(sys_get_temp_dir(), 'tk2');
file_put_contents($tmp, "<?php\n" . $fn); require $tmp; @unlink($tmp);
preg_match("~\\\$shgGoKeys\s*=\s*\[(.*?)\];~", $idx, $k); preg_match_all("~'(\w+)'~", $k[1] ?? '', $keys); $keys = $keys[1];
$w = shg_first_paint_strings($keys, true);
check('every word is there in Nepali, Hindi and English', count($keys) === 14 && !array_filter(['ne', 'hi', 'en'], static fn($l) => count($w[$l] ?? []) !== 14), json_encode(array_map('count', $w)));
check('the other callers get no English (the page already has it)', !isset(shg_first_paint_strings(['spTitle'])['en']));
check('one place for the words in the template, none left for the visitor', substr_count($tpl, '/*GO_WORDS*/null') === 1 && str_contains($idx, "str_replace('/*GO_WORDS*/null'"));
preg_match('~window\.shgGoDraw = function \(hash\) \{.*?\n\};~s', str_replace("\r", '', $tpl), $g);
$js = str_replace('/*GO_WORDS*/null', json_encode($w, JSON_UNESCAPED_UNICODE | JSON_HEX_TAG | JSON_HEX_AMP), $g[0] ?? '');
$h = <<<'JS'
const ls = {}, box = { innerHTML: '' }; global.window = {}; global.localStorage = { getItem: k => k in ls ? ls[k] : null };
global.document = { documentElement: { lang: 'ne' }, getElementById: () => box };
JS;
$h .= "\n" . $js . "\n" . <<<'JS'
const run = (hash, b, u, lang) => { box.innerHTML = ''; document.documentElement.lang = lang || 'ne'; ls['shg:bookings'] = typeof b === 'string' ? b : JSON.stringify(b); ls['shg:user'] = JSON.stringify(u || null); const r = window.shgGoDraw(hash); return [r, box.innerHTML, document.documentElement.goDrawn]; };
const A = { status: 'confirmed', id: 'SHG-2026-00001', date: '2026-12-20', createdAt: 1, boarding: 'Surat · Kamrej [21.2, 72.9]', drop: 'Rupaidiha', contact: { phone: '+91 98000-00001' } };
const B = { status: 'cancelled', id: 'SHG-2026-00002', date: '2026-12-21', createdAt: 2, boarding: 'Vapi @16:00', drop: 'Rupaidiha', contact: { phone: '919800000002' } };
const X = { id: '<img src=x onerror=1>', date: '2026-12-21', createdAt: 3, boarding: '<script>1</script>', drop: '"><b>', contact: {} };
console.log(JSON.stringify({ my: run('#/my', []), list: run('#/my', [A, B]), mine: run('#/my', [A, B], { phone: '919800000001' }), bad: run('#/my', [X]), tk: run('#/ticket/SHG-2026-00002', [A, B]), none: run('#/ticket/SHG-2026-00009', [A], null, 'hi'), odd: run('#/ticket/SHG-"><b>', [A]), broken: run('#/my', '{{'), gu: run('#/my', [], null, 'gu'), other: run('#/terms', []) }));
JS;
$tmp = tempnam(sys_get_temp_dir(), 'tk2') . '.js'; file_put_contents($tmp, $h); $o = json_decode((string) shell_exec('node ' . escapeshellarg($tmp) . ' 2>&1'), true); @unlink($tmp);
check('the drawing runs', is_array($o));
$o = is_array($o) ? $o : []; $t = static fn(string $k): string => (string) ($o[$k][1] ?? '');
check('no ticket kept: the same words the real page says', str_contains($t('my'), $w['ne']['myNone']) && str_contains($t('my'), $w['ne']['myTrackP']));
check('kept tickets, newest first', ($p = strpos($t('list'), 'SHG-2026-00002')) !== false && $p < strpos($t('list'), 'SHG-2026-00001'));
$renderer = (string) file_get_contents($root . '/assets/js/08-signin.js');
check('signed in: only this phone\'s tickets, by the renderer\'s own rule', str_contains($renderer, 'digits(b.contact && b.contact.phone) === uPhone') && str_contains($t('mine'), 'SHG-2026-00001') && !str_contains($t('mine'), 'SHG-2026-00002'));
check('a ticket link: its own number, stops and time', str_contains($t('tk'), 'SHG-2026-00002') && str_contains($t('tk'), 'Vapi <em>→</em> Rupaidiha') && str_contains($t('tk'), '16:00') && !str_contains($t('tk'), 'SHG-2026-00001'));
check('a ticket this phone does not have: "not found" in the chosen language', str_contains($t('none'), $w['hi']['stNotFoundT']) && str_contains($t('none'), 'SHG-2026-00009'));
check('a cancelled ticket says so, a confirmed one too', str_contains($t('tk'), $w['ne']['stCancT']) && str_contains($t('mine'), $w['ne']['stConfT']));
check('only a kept ticket stays past 15 s; "not found" and an empty list give way to the home page', ($o['tk'][2] ?? 0) === true && ($o['mine'][2] ?? 0) === true && ($o['none'][2] ?? 1) === false && ($o['my'][2] ?? 1) === false);
check('nothing kept on the phone can run as code', !preg_match('~<(img|script)~', $t('bad')) && substr_count($t('bad'), '&#62;') >= 4 && str_contains($t('bad'), '&#60;'));
check('an odd link or another page: the plain loading shape', array_slice($o['odd'] ?? [], 0, 2) === [false, ''] && array_slice($o['other'] ?? [], 0, 2) === [false, '']);
check('a broken copy on the phone does not stop the page', ($o['broken'][0] ?? false) === true);
check('a language without its own words gets English', str_contains($t('gu'), $w['en']['myTitle']));
$v = (string) file_get_contents($root . '/assets/js/39-voice-remind.js');
check('the read-aloud question waits for a kept ticket and a touch', str_contains($v, 'if (!TRACK && !ready()) return;') && str_contains($v, "['pointerdown', 'scroll', 'keydown']"));
check('a lost stylesheet is asked for once more, then the copied styles stay', str_contains((string) file_get_contents($root . '/includes/firstpaint.php'), 'if (!lost && crit.parentNode)'));
/* tk3 (17 Dec 2026): shorter freezes */
$co = (string) file_get_contents($root . '/assets/js/07-checkout.js'); $i18 = (string) file_get_contents($root . '/assets/js/04-i18n.js');
check('words already on the page are not written again', str_contains($i18, 's !== k && el.innerHTML !== s'));
$draw = substr($co, (int) strpos($co, '  body.innerHTML = `'));
check('the ticket stands before the border check-list, which is there once', ($c = strpos($draw, 'id="ticketCard"')) !== false && $c < strpos($draw, '${borderCard') && substr_count($draw, '${borderCard') === 1);
check('the download note waits until the ticket is on screen', !preg_match('~persist\(.bookings.\);\s*toast\(t\(.autoDlToast~', $co) && str_contains($co, "toast(t('autoDlToast')); try { downloadTicketImage(b);"));
check('lower parts of a ticket are laid out late on screen only, never in print', str_contains((string) file_get_contents($root . '/assets/css/views.css'), '@media screen{#statusBody .border-card,'));
$bo = (string) file_get_contents($root . '/assets/js/17-pwa.js'); $ini = (string) file_get_contents($root . '/assets/js/13-admin-routes.js');
check('the border chip still opens on the check-list', str_contains($bo, 'data-bcgo=') && str_contains($bo, "closest('[data-bcgo]')") && str_contains($bo, 'this.goTo === b.id'));
check('from the words to markReady() the start routine is one piece', preg_match('~\n  applyLang\(\);.*?Splash\.markReady\(\);~s', $ini, $one) === 1 && !str_contains($one[0], 'await'));
/* tk4 (17 Dec 2026): the sound engine never holds a tap */
$pr = (string) file_get_contents($root . '/assets/js/19-premium.js');
check('the sound engine is built in an idle moment, and only while Sound is on', str_contains($pr, "if (!read(LS_SOUND)) return;\n      var build") && str_contains($pr, 'requestIdleCallback(build'));
check('a tap sound never builds the engine itself', (bool) preg_match("~if \\(!V\\[kind\\] \\|\\| !read\\(LS_SOUND\\)\\) return;\\s*if \\(kind === 'tap' && !ac && ctx\\._soon\\) return;~", $pr));
check('the own-seat form comes to its place at once', str_contains((string) file_get_contents($root . '/assets/js/43-onetap.js'), "more.scrollIntoView({ behavior: 'instant', block: 'start' })"));
echo "\n  tk2-early: $ok passed, $bad failed\n";
exit($bad ? 1 : 0);
