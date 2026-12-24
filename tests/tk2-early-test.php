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
console.log(JSON.stringify({ my: run('#/my', []), list: run('#/my', [A, B]), mine: run('#/my', [A, B], { phone: '919800000001' }), forOther: run('#/my', [A, Object.assign({ acct: '919800000001' }, B)], { phone: '919800000001' }), bad: run('#/my', [X]), tk: run('#/ticket/SHG-2026-00002', [A, B]), none: run('#/ticket/SHG-2026-00009', [A], null, 'hi'), odd: run('#/ticket/SHG-"><b>', [A]), broken: run('#/my', '{{'), gu: run('#/my', [], null, 'gu'), other: run('#/terms', []) }));
JS;
$tmp = tempnam(sys_get_temp_dir(), 'tk2') . '.js'; file_put_contents($tmp, $h); $o = json_decode((string) shell_exec('node ' . escapeshellarg($tmp) . ' 2>&1'), true); @unlink($tmp);
check('the drawing runs', is_array($o));
$o = is_array($o) ? $o : []; $t = static fn(string $k): string => (string) ($o[$k][1] ?? '');
check('no ticket kept: the same words the real page says', str_contains($t('my'), $w['ne']['myNone']) && str_contains($t('my'), $w['ne']['myTrackP']));
check('kept tickets, newest first', ($p = strpos($t('list'), 'SHG-2026-00002')) !== false && $p < strpos($t('list'), 'SHG-2026-00001'));
$renderer = (string) file_get_contents($root . '/assets/js/08-signin.js');
check('signed in: only this phone\'s tickets, by the renderer\'s own rule', str_contains($renderer, 'digits(b.contact && b.contact.phone) === me || b.acct === me') && str_contains($t('mine'), 'SHG-2026-00001') && !str_contains($t('mine'), 'SHG-2026-00002'));
check('signed in: a ticket bought here for somebody else is in the list', str_contains($t('forOther'), 'SHG-2026-00001') && str_contains($t('forOther'), 'SHG-2026-00002'));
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
/* tk5 (17 Dec 2026): opening the engine holds the page whenever it runs, so a booking never opens it. The real script runs
   here with a stand-in browser that counts engines opened and files played. */
$node = trim((string) shell_exec(PHP_OS_FAMILY === 'Windows' ? 'where node 2>NUL' : 'command -v node 2>/dev/null'));
$run = static function (string $vendor, string $steps, string $sound = '', string $extra = '') use ($node, $root): array {
    $js = "const fs=require('fs'),vm=require('vm');let ac=0,files=[],made=[],on={};const par=()=>({setValueAtTime(){},exponentialRampToValueAtTime(){},linearRampToValueAtTime(){},value:0});"
        . "const nd=()=>({connect(){},start(){},stop(){},gain:par(),frequency:par(),Q:par(),type:''});"
        . "function AC(){ac++;return{state:'running',currentTime:0,sampleRate:8000,destination:{},createGain:nd,createOscillator:nd,createBiquadFilter:nd,createConvolver:nd,createBufferSource:nd,createBuffer:()=>({getChannelData:()=>new Float32Array(9)}),resume(){}}}"
        . "function Audio(u){made.push(u);this.play=()=>{files.push(u.split('/').pop());return Promise.reject(new Error('no tap yet'))}}"
        . "const ls={" . ($sound === '' ? '' : "'shg:sound':'" . $sound . "'") . "};let now=1000;const add=(e,f)=>{(on[e]=on[e]||[]).push(f)};"
        . "const el=()=>({getAttribute:()=>null,setAttribute(){},appendChild(){},querySelector:()=>null,classList:{contains:()=>false}});"
        . "const doc={documentElement:el(),hidden:false,readyState:'loading',addEventListener:add,querySelector:()=>null,getElementById:()=>null,createElement:el,querySelectorAll:()=>[]};"
        . "const w={document:doc,navigator:{vendor:" . json_encode($vendor) . "},location:{hash:''},localStorage:{getItem:k=>k in ls?ls[k]:null,setItem:(k,v)=>{ls[k]=v}},performance:{now:()=>now+=100},setTimeout:f=>{f();return 1},requestIdleCallback:f=>{f();return 1},clearTimeout(){},AudioContext:AC,Audio,addEventListener:add,matchMedia:()=>({matches:false})};w.window=w;"
        . "const c=vm.createContext(w);vm.runInContext(fs.readFileSync(" . json_encode($root . '/assets/js/19-premium.js') . ",'utf8'),c);" . $extra . "const F=w.SHGFeel,tap=()=>(on.pointerdown||[]).forEach(f=>f({pointerType:'touch',target:null}));"
        . $steps . ";setTimeout(()=>console.log(JSON.stringify({ac,files,made:made.length})),20)";
    $tmp = tempnam(sys_get_temp_dir(), 'snd') . '.js'; file_put_contents($tmp, $js);
    $out = (string) shell_exec('node ' . escapeshellarg($tmp) . ' 2>&1'); @unlink($tmp);
    return json_decode(trim($out), true) ?: ['ac' => -1, 'files' => [$out], 'made' => -1];
};
if ($node === '') { check('node is here to run the sound script', false); }
else {
    $book = "tap();['tap','select','deselect','nav','sheetOpen','sheetClose','error','notify','success','ticket'].forEach(k=>F.fire(k));tap()";
    $a = $run('Google Inc.', $book);
    check('a whole booking opens no sound engine; refused, notice, done and ticket ring from files, the ticks stay silent', $a['ac'] === 0
        && $a['files'] === ['ui-pixel-error.mp3', 'ui-pixel-notify.mp3', 'ui-pixel-success.mp3', 'ui-pixel-ticket.mp3'], json_encode($a));
    $b = $run('Google Inc.', $book, '0');
    check('Sound off: no engine, no file played or fetched', $b === ['ac' => 0, 'files' => [], 'made' => 0], json_encode($b));
    $d = $run('Google Inc.', "F.setSound(true);F.play('tap')");
    check('Sound switched on in the menu: the engine opens once and the ticks come back', $d['ac'] === 1 && $d['files'] === [], json_encode($d));
    $e = $run('Google Inc.', "F.setPack('classic')");
    $g = $run('Google Inc.', "F.setPack('classic');F.setSound(false);F.setSound(true)");
    check('picking a sound pack plays its sample, one engine for all', $e['ac'] === 1 && $g['ac'] === 1, json_encode([$e, $g]));
    /* 30-hyperos.js and the one-tap bell / beep run for real too */
    $hy = "vm.runInContext(fs.readFileSync(" . json_encode($root . '/assets/js/30-hyperos.js') . ",'utf8'),c);const O=w.hyperOS;";
    $ot = "const one=fs.readFileSync(" . json_encode($root . '/assets/js/43-onetap.js') . ",'utf8').replace(/\\r/g,'');const cut=(a,b)=>one.slice(one.indexOf(a),one.indexOf(b));"
        . "vm.runInContext('var w=window,actx=null,mAudio=null,mUnlocked=false;function store(){return null}'+cut('  function mantraOn()','  function mantraStop()')+cut('  function beep() {','  function again() {'),c);";
    $h1 = $run('Google Inc.', 'O.playRouteSwap();O.playAiTicketMagic();O.playTouchTick()', '', $hy);
    check('the direction swap and the ticket sweep open no engine, both ring from files', $h1['ac'] === 0 && $h1['files'] === ['ui-swap.mp3', 'ui-magic.mp3'], json_encode($h1));
    $h2 = $run('Apple Computer, Inc.', 'O.playRouteSwap();O.playAiTicketMagic()', '', $hy);
    check('... an iPhone keeps its own tones there', $h2['ac'] === 1 && $h2['files'] === [], json_encode($h2));
    $o1 = $run('Google Inc.', 'w.mantraUnlock();w.mantraPlay();w.beep()', '', $ot);
    check('one-tap Book and its ticket open no engine: bell, mantra, beep', $o1['ac'] === 0 && array_values(array_unique($o1['files'])) === ['mantra-vishnu.mp3', 'ui-bell.mp3', 'ui-beep.mp3'], json_encode($o1));
    $o2 = $run('Apple Computer, Inc.', 'w.mantraUnlock();w.mantraPlay();w.beep()', '', $ot);
    check('... an iPhone opens its engine in the Book tap, once', $o2['ac'] === 1 && array_values(array_unique($o2['files'])) === ['mantra-vishnu.mp3'], json_encode($o2));
    $br = $run('Google Inc.', "F.clip('x');const P=w.Audio;w.Audio=function(u){P.call(this,u);this.error={code:4}};F.clip('y');F.clip('y')");
    check('a sound file that failed to load is asked for again', $br['made'] === 3, json_encode($br));
    $f = $run('Apple Computer, Inc.', $book);
    check('an iPhone keeps its engine (opened by the tap, once) and plays no file', $f['ac'] === 1 && $f['files'] === [], json_encode($f));
}
foreach (['pixel-success', 'pixel-ticket', 'pixel-notify', 'pixel-error', 'classic-success', 'classic-ticket', 'classic-notify', 'classic-error', 'magic', 'swap', 'bell', 'beep', 'paid-home', 'remind'] as $snd) {
    $mp = $root . '/assets/audio/ui-' . $snd . '.mp3'; $head = is_file($mp) ? (string) file_get_contents($mp, false, null, 0, 3) : '';
    if (!($head === 'ID3' || str_starts_with($head, "\xFF")) || filesize($mp) > 20000) { check('sound file ui-' . $snd . '.mp3 is a small MP3', false); }
}
$one = (string) file_get_contents($root . '/assets/js/43-onetap.js');
check('one-tap Book: the bell is only fetched in the tap; the engine is for Apple browsers', str_contains($one, "if (!APPLE) ringEl('bell');") && str_contains($one, "if (ring('bell')) return true;") && str_contains($one, "if (ring('beep')) return;"));
check('the reminder and the home-page "paid" chime open no engine either', str_contains((string) file_get_contents($root . '/assets/js/38-voice.js'), "SHGFeel.clip('remind')")
    && str_contains((string) file_get_contents($root . '/assets/js/42-cphome.js'), "SHGFeel.clip('paid-home')"));
/* tk6 (18 Dec 2026): the ticket card's signs are found before the ticket arrives. The real warm-up code runs here. */
$one6 = str_replace("\r", '', (string) file_get_contents($root . '/assets/js/43-onetap.js'));
$cut6 = static function (string $a, string $b) use ($one6): string { $x = strpos($one6, $a); $y = $x === false ? false : strpos($one6, $b, $x); return ($x === false || $y === false) ? '' : substr($one6, $x, $y - $x); };
$warm6 = $cut6('  var WARM = [', '  /* mg3-p4:');
$card6 = $cut6('  function hiBox(', '  function paxKeep(') . $cut6('  function paintDlAuto(', '  function saveTicket(') . $cut6('  function extras(x)', '  var actx = null;');
$signs = static function (string $t): array { preg_match_all('/[\x{2190}-\x{21FF}\x{2300}-\x{23FF}\x{2600}-\x{27BF}\x{2B00}-\x{2BFF}\x{1F300}-\x{1FAFF}]/u', $t, $m); return array_values(array_unique($m[0])); };
$missing = array_values(array_diff($signs($card6), $signs($warm6)));
check('every sign the ticket card can draw is laid out ahead (card, pickup / pay, staff QR box, save line, mantra)', $warm6 !== '' && $card6 !== '' && $missing === [], implode(' ', $missing));
if ($node !== '') {
    $js6 = "const vm=require('vm');let idleQ=[],made=0,inBox=0,removed=0,on={};"
        . "const mk=t=>({tagName:t,kids:[],style:{},setAttribute(k,v){this[k]=v},appendChild(c){this.kids.push(c);if(this.box)inBox++;return c},addEventListener(){},get offsetHeight(){return 1},get parentNode(){return this.box?{removeChild(){removed++}}:null}});"
        . "const d={createElement:t=>{made++;return mk(t)},createTextNode:x=>({text:x})};const root=mk('div');root.addEventListener=(e,f,o)=>{on[e]=f};"
        . "root.appendChild=function(c){c.box=1;return c};const w={requestIdleCallback:f=>{idleQ.push(f);return 1}},s={res:null};"
        . "function add(el,k){(Array.isArray(k)?k:[k]).forEach(c=>c&&el.appendChild(c));return el}"
        . "function h(t,a,k){const e=d.createElement(t);for(const x in a)if(a[x]!=null)e.setAttribute(x,a[x]);add(e,k);return e}"
        . "vm.runInNewContext(" . json_encode($warm6) . "+';this.go=warmGlyphs',Object.assign(this,{w,d,root,s,h,add}));"
        . "const r={listens:Object.keys(on).sort().join(),before:made};on.pointerdown&&on.pointerdown();r.inTouch=made-r.before;r.queued=idleQ.length;"
        . "let n=0;while(idleQ.length&&n<50){idleQ.shift()();n++}r.steps=n;r.removed=removed;on.focusin&&on.focusin();r.again=idleQ.length;console.log(JSON.stringify(r))";
    $tmp6 = tempnam(sys_get_temp_dir(), 'tk6') . '.js'; file_put_contents($tmp6, $js6);
    $o6 = json_decode(trim((string) shell_exec('node ' . escapeshellarg($tmp6) . ' 2>&1')), true); @unlink($tmp6);
    $o6 = is_array($o6) ? $o6 : [];
    check('the first touch or focus on the card starts it, and nothing is drawn inside the touch itself', ($o6['listens'] ?? '') === 'focusin,pointerdown' && ($o6['inTouch'] ?? -1) <= 1 && ($o6['queued'] ?? 0) === 1, json_encode($o6));
    check('... then one piece per idle moment, the box taken away at the end, and only once per page', ($o6['steps'] ?? 0) >= 10 && ($o6['removed'] ?? 0) === 1 && ($o6['again'] ?? -1) === 0, json_encode($o6));
}
/* ot7 (19 Dec 2026): the own-seat form's words are shaped off screen while the page is quiet */
$wf7 = $cut6('  function warmForm()', '  if (C.cust && more) {');
check('ot7: the form words are warmed in idle moments, never inside a tap, and the box goes away', $wf7 !== ''
    && str_contains($wf7, "idle(step, { timeout: 6000 });") && str_contains($wf7, "box.parentNode.removeChild(box)")
    && str_contains($wf7, "visibility:hidden;pointer-events:none") && str_contains($wf7, "hc.contains('ot-full')")
    && !str_contains($wf7, 'innerHTML') && str_contains($one6, "if (d.readyState === 'complete') warmSoon(); else w.addEventListener('load', warmSoon);")
    && str_contains($wf7, 'void p.offsetHeight;') && str_contains($wf7, 'cs = w.getComputedStyle(todo[i][0]);') && str_contains($wf7, "';font-family:' + cs.fontFamily")
    && str_contains($one6, "  if (C.cust && more) {\n    var warmSoon"));
check('the own-seat form comes to its place at once', str_contains((string) file_get_contents($root . '/assets/js/43-onetap.js'), "more.scrollIntoView({ behavior: 'instant', block: 'start' })"));
echo "\n  tk2-early: $ok passed, $bad failed\n";
exit($bad ? 1 : 0);
