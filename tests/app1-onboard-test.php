<?php
/**
 * =====================================================================
 *  app1-onboard-test.php — first-open welcome sheet + Gujarati pick
 *  (1 Dec 2026, app1 A1).
 *
 *  Static: switch reads (onboard_on, lang_gu_pick_on), the script tag,
 *  the ob* words in en / hi / ne / gu, the gu -> English fallback, the
 *  saved-gu restore, PaxMemory key + format, the staff / Manage gates.
 *  HTTP: the home page with each switch off and on (the LOCAL server,
 *  default http://localhost:8991). Settings touched are put back.
 *
 *     php -c .claude/php-dev.ini tests/app1-onboard-test.php [base-url]
 * =====================================================================
 */
declare(strict_types=1);
if (PHP_SAPI !== 'cli') { http_response_code(403); exit('CLI only.'); }

require_once dirname(__DIR__) . '/includes/bootstrap.php';

$BASE = rtrim($argv[1] ?? 'http://localhost:8991', '/');
$ROOT = dirname(__DIR__);

$PASS = 0; $FAIL = 0;
function check(string $l, bool $ok, string $extra = ''): void {
    global $PASS, $FAIL;
    if ($ok) { $PASS++; echo "  \033[32mPASS\033[0m  $l" . ($extra !== '' ? " — $extra" : '') . "\n"; }
    else     { $FAIL++; echo "  \033[31mFAIL\033[0m  $l" . ($extra !== '' ? " — $extra" : '') . "\n"; }
}
function section(string $s): void { echo "-- $s --\n"; }

$KEYS  = ['onboard_on', 'lang_gu_pick_on'];
$saved = [];
foreach ($KEYS as $k) {
    $saved[$k] = Database::fetch('SELECT svalue, stype, sgroup, is_public FROM settings WHERE skey = :k', ['k' => $k]);
}
$restore = static function () use ($KEYS, &$saved): void {
    foreach ($KEYS as $k) {
        $r = $saved[$k];
        if ($r === null) {
            Database::run('DELETE FROM settings WHERE skey = :k', ['k' => $k]);
        } else {
            Database::run('UPDATE settings SET svalue = :v, stype = :t, sgroup = :g, is_public = :p WHERE skey = :k',
                ['v' => $r['svalue'], 't' => $r['stype'], 'g' => $r['sgroup'], 'p' => $r['is_public'], 'k' => $k]);
        }
    }
    Settings::flush();
};
register_shutdown_function($restore);
function setS(string $k, bool $on): void {
    Database::run('UPDATE settings SET svalue = :v WHERE skey = :k', ['v' => $on ? '1' : '0', 'k' => $k]);
    Settings::flush();
}

$js   = (string) file_get_contents($ROOT . '/assets/js/25-onboard.js');
$i18n = (string) file_get_contents($ROOT . '/assets/js/04-i18n.js');
$prem = (string) file_get_contents($ROOT . '/assets/js/19-premium.js');
$tpl  = (string) file_get_contents($ROOT . '/app.template.html');
$set  = (string) file_get_contents($ROOT . '/includes/settings.php');
$sql  = (string) file_get_contents($ROOT . '/database/upgrade-2026-12-01-app1-onboard.sql');

section('migration + settings rows');
check('migration inserts both switches OFF with INSERT IGNORE',
    str_contains($sql, 'INSERT IGNORE INTO settings') && preg_match("/'onboard_on',\s*'0'/", $sql) === 1 && preg_match("/'lang_gu_pick_on',\s*'0'/", $sql) === 1);
check('rows exist locally (migration applied)', $saved['onboard_on'] !== null && $saved['lang_gu_pick_on'] !== null);

section('switch reads');
check('settings.php reads both with getBool(k, false)',
    str_contains($set, "['onboard_on', 'lang_gu_pick_on']") && str_contains($set, 'self::getBool($k, false)'));
check('the sheet never covers a visitor who has started to use the page', str_contains($js, '!eligible() || inUse())') && str_contains($js, "['pointerdown', 'keydown', 'input']")
    && !str_contains((string) preg_replace('~/\*.*?\*/~s', '', substr($js, (int) strpos($js, 'function inUse'), 420)), 'activeElement'));   // the page focuses the name box itself
check('25-onboard.js returns at once unless onboard_on', preg_match('/var onv = S\.onboard_on;\s*if \(!\(onv === true/', $js) === 1);
check('19-premium.js gates Gujarati on lang_gu_pick_on', str_contains($prem, 's.lang_gu_pick_on') && str_contains($prem, "GU_PICK ? ['en', 'hi', 'ne', 'gu'] : ['en', 'hi', 'ne']"));

setS('onboard_on', false); setS('lang_gu_pick_on', false);
$pub = Settings::publicSettings();
check('OFF: neither key in the public feed', !array_key_exists('onboard_on', $pub) && !array_key_exists('lang_gu_pick_on', $pub));
setS('onboard_on', true); setS('lang_gu_pick_on', true);
$pub = Settings::publicSettings();
check('ON: both keys true in the public feed', ($pub['onboard_on'] ?? null) === true && ($pub['lang_gu_pick_on'] ?? null) === true);
setS('onboard_on', false); setS('lang_gu_pick_on', false);

section('script tag');
/* other agents add their own tags next to it - order + stamp is what matters */
$pHome = strpos($tpl, '<script defer src="/assets/js/24-homeinfo.js?v=');
$pOb   = strpos($tpl, '<script defer src="/assets/js/25-onboard.js?v=');
$pSb   = strpos($tpl, '<script defer src="/assets/js/27-smartbook.js?v=');
preg_match('#24-homeinfo\.js\?v=([0-9a-z]+)"#', $tpl, $m1);
preg_match('#25-onboard\.js\?v=([0-9a-z]+)"#', $tpl, $m2);
check('25-onboard.js tag after 24-homeinfo.js, before 27-smartbook.js, same stamp',
    $pHome !== false && $pOb !== false && $pSb !== false && $pHome < $pOb && $pOb < $pSb && ($m1[1] ?? 'a') === ($m2[1] ?? 'b'));

section('i18n words');
$obKeys = ['obAria', 'obWelcome', 'obStep', 'obSkip', 'obNext', 'obBack', 'obClose', 'obTitle1', 'obSub1', 'obTitle2', 'obSub2',
           'obName', 'obMobile', 'obCountry', 'obErrName', 'obErrIn', 'obErrNp', 'obDoneT', 'obDoneS', 'obDoneSkip'];
$node = trim((string) shell_exec('node --version 2>&1'));
if (preg_match('/^v\d+/', $node) === 1) {
    $tmp = tempnam(sys_get_temp_dir(), 'app1ob') . '.js';
    $script = "const fs=require('fs'),vm=require('vm');const src=fs.readFileSync(" . json_encode($ROOT . '/assets/js/04-i18n.js') . ",'utf8');"
        . "const store={};const ctx={localStorage:{getItem:k=>store[k]===undefined?null:store[k],setItem:(k,v)=>{store[k]=String(v);}},navigator:{languages:['en']},"
        . "document:{documentElement:{},addEventListener(){} ,querySelectorAll(){return [];}},window:{},console};ctx.window=ctx;"
        . "const pre='var \$\$=()=>[];';"
        . "const run=(saved)=>{const c=Object.assign({},ctx);const st={};if(saved)st['shg:lang']=saved;c.localStorage={getItem:k=>st[k]===undefined?null:st[k],setItem:(k,v)=>{st[k]=String(v);}};vm.createContext(c);"
        . "vm.runInContext(pre+src+';globalThis.__o={I18N:I18N,LANG:LANG,t:t};',c);return c.__o;};"
        . "const a=run(null),g=run('gu');const keys=" . json_encode($obKeys) . ";"
        . "const out={};['en','hi','ne','gu'].forEach(l=>{out[l]=keys.filter(k=>!(k in a.I18N[l])||!String(a.I18N[l][k]).trim());});"
        . "out.guOwn=keys.filter(k=>a.I18N.gu[k]===a.I18N.en[k]);out.guLang=g.LANG;out.guFallback=g.t('navHome');out.enHome=a.I18N.en.navHome;"
        . "out.guMissing=g.t('zzNoSuchKeyApp1');out.guDone=g.t('obDoneT');out.neDone=a.I18N.ne.obDoneT;"
        . "process.stdout.write(JSON.stringify(out));";
    file_put_contents($tmp, $script);
    $res = json_decode((string) shell_exec('node ' . escapeshellarg($tmp) . ' 2>&1'), true);
    @unlink($tmp);
    if (!is_array($res)) {
        check('04-i18n.js evaluates in node', false);
    } else {
        foreach (['en', 'hi', 'ne', 'gu'] as $l) {
            check("all " . count($obKeys) . " ob* keys in $l", $res[$l] === [], $res[$l] ? 'missing ' . implode(',', $res[$l]) : '');
        }
        check('gu ob* words are Gujarati, not copies of English', $res['guOwn'] === [], $res['guOwn'] ? implode(',', $res['guOwn']) : '');
        check('saved shg:lang=gu is restored on the next open', $res['guLang'] === 'gu', (string) $res['guLang']);
        check('gu missing key falls back to English', $res['guFallback'] === $res['enHome'], (string) $res['guFallback']);
        check('unknown key still returns the key', $res['guMissing'] === 'zzNoSuchKeyApp1');
        check('Step 3 title: ne "तयार!", gu "તૈયાર!"', $res['neDone'] === 'तयार!' && $res['guDone'] === 'તૈયાર!');
    }
} else {
    foreach ($obKeys as $k) {
        if (substr_count($i18n, $k . ':') < 4) { check("key $k in 4 tables", false); }
    }
    check('node missing - text scan of ob* keys only', true);
}
$i18nCheck = (string) shell_exec('node ' . escapeshellarg($ROOT . '/tests/i18n-check.js') . ' 2>&1');
check('tests/i18n-check.js: en / hi / ne key sets equal', str_contains($i18nCheck, 'OK'));

section('behaviour in 25-onboard.js');
check('waits for shg:boot-done / data-booted / 3.5 s', str_contains($js, "'shg:boot-done'") && str_contains($js, "dataset.booted === '1'") && str_contains($js, 'setTimeout(go, 3500)'));
check('gates: Manage door, staff, signed-in, ?nob=1, done flag',
    str_contains($js, "B.door === 'staff' || B.staff") && str_contains($js, 'if (B.user) return false') && str_contains($js, '(nob|counter)=1') && str_contains($js, "lsGet(DONE_KEY) === 'done'"));
check('language through setLang() (04-i18n.js, the header picker\'s setter)', str_contains($js, 'setLang(l)'));
check('four native names', str_contains($js, "'नेपाली'") && str_contains($js, "'हिन्दी'") && str_contains($js, "'English'") && str_contains($js, "'ગુજરાતી'"));
check('PaxMemory key + format (people[], phone, idType, idNum, at)',
    str_contains($js, "PAX_KEY = 'shg:pax'") && preg_match('/people: \[\{ name: name, age: \'\', gender: \'\' \}\],\s*phone: ph, email: \'\', idType: \'\', idNum: \'\'/', $js) === 1);
check('never overwrites a real booking\'s PaxMemory', str_contains($js, 'if (!paxRec()) {'));
check('India 6-9, Nepal 97/98, 10 digits', str_contains($js, '/^9[78]\d{8}$/') && str_contains($js, '/^[6-9]\d{9}$/'));
check('dialog a11y: role, aria-modal, Esc, Tab trap', str_contains($js, "'role', 'dialog'") && str_contains($js, "'aria-modal', 'true'") && str_contains($js, "e.key === 'Escape'") && str_contains($js, "e.key !== 'Tab'"));
check('reduced motion respected', str_contains($js, 'prefers-reduced-motion:reduce') && str_contains($js, 'html[data-motion="reduced"] #shgOb'));
check('check animation uses transform/opacity only', preg_match('/@keyframes ob\w+\{[^}]*(width|height|left|top|stroke)[^}]*\}/', $js) === 0);
check('no edits needed in 07-checkout.js (reads shg:pax there)', str_contains((string) file_get_contents($ROOT . '/assets/js/07-checkout.js'), "KEY: 'shg:pax'"));

section('B3: saved pax pre-fills checkout + home card');
$co = (string) file_get_contents($ROOT . '/assets/js/07-checkout.js');
$sb = (string) file_get_contents($ROOT . '/assets/js/27-smartbook.js');
$rt = (string) file_get_contents($ROOT . '/assets/js/05-router.js');
check('onboarding saves country NP / IN in the record', str_contains($js, "country: cc === '977' ? 'NP' : 'IN', src: 'onboard'"));
check('checkout: country from rec.country, untouched picker + same number only',
    str_contains($co, "ccSel.dataset.trusted !== '1' && (rec.country === 'NP' || rec.country === 'IN')")
    && str_contains($co, "=== digits(rec.phone || '')) {") && str_contains($co, "ccSel.value = rec.country === 'NP' ? '977' : '91';"));
check('checkout: applyPaxMemory still skips desk sales', str_contains($co, 'if (isCounterSale() || !rec || !host || !rows.length) return;'));
check('PaxMemory.remember keeps the number\'s country', str_contains($co, "country: c.cc === '977' ? 'NP' : (c.cc === '91' ? 'IN' : ''),"));
check('SmartBook: paxSeed never on staff faces / over typed boxes',
    str_contains($sb, 'if (STAFF || DESK || digits(o.phone) || String(o.name || \'\').trim()) return false;')
    && str_contains($sb, "localStorage.getItem('shg:pax')") && str_contains($sb, "if (r.country === 'NP' || r.country === 'IN') o.cc = r.country;"));
check('SmartBook: boot seeds from shg:pax + listens for shg:onboarded',
    str_contains($sb, 'paxSeed(saved);') && str_contains($sb, "window.addEventListener('shg:onboarded'"));
check('Quick Ticket card: pre-fill only with no account + both boxes empty',
    str_contains($rt, "if (!me) {") && str_contains($rt, "!n0.value.trim() && !p0.value.trim()") && str_contains($rt, 'qtPresetCountry(px.country)'));

section('HTTP home page');
$get = static function (string $url): array {
    $ctx = stream_context_create(['http' => ['timeout' => 20, 'ignore_errors' => true, 'header' => "User-Agent: app1-onboard-test\r\n"]]);
    $body = @file_get_contents($url, false, $ctx);
    $code = 0;
    foreach (($http_response_header ?? []) as $h) { if (preg_match('#^HTTP/\S+\s+(\d{3})#', $h, $m)) { $code = (int) $m[1]; } }
    return [$code, (string) $body];
};
setS('onboard_on', false); setS('lang_gu_pick_on', false);
[$c0, $b0] = $get($BASE . '/');
check('OFF: home renders 200', $c0 === 200, "HTTP $c0");
/* speed1 (1 Dec 2026): the page names a script by its content - /assets/m/<hash>-25-onboard.js (includes/assetpipe.php) */
check('OFF: script tag served', preg_match('~(/assets/js/|/assets/m/[0-9a-f]{10}-)25-onboard\.js\?v=~', $b0) === 1);
check('OFF: no onboard_on / lang_gu_pick_on in SHG_BOOT', !str_contains($b0, '"onboard_on"') && !str_contains($b0, '"lang_gu_pick_on"'));
setS('onboard_on', true); setS('lang_gu_pick_on', true);
[$c1, $b1] = $get($BASE . '/');
check('ON: home renders 200', $c1 === 200, "HTTP $c1");
check('ON: SHG_BOOT carries onboard_on:true + lang_gu_pick_on:true', str_contains($b1, '"onboard_on":true') && str_contains($b1, '"lang_gu_pick_on":true'));
[$cj, $bj] = $get($BASE . '/assets/js/25-onboard.js');
check('25-onboard.js served', $cj === 200 && str_contains($bj, 'shgOnboardOpen'), "HTTP $cj");
setS('onboard_on', false); setS('lang_gu_pick_on', false);

$restore();
echo "\n" . ($FAIL === 0 ? "\033[32mALL PASS\033[0m" : "\033[31mFAILED: $FAIL\033[0m") . " — $PASS passed, $FAIL failed\n";
exit($FAIL === 0 ? 0 : 1);
