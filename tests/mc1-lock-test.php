<?php
/**
 * =====================================================================
 *  mc1-lock-test.php — the remembered-phone lock screen on the staff door
 *  (admin/login.php, step 'start' with QuickUnlock::rememberedDevice()),
 *  3 Dec 2026 (mc1). Owner's screenshot: a 4-digit PIN showed 6 dots (2 stayed
 *  empty) and four recovery links cluttered the phone.
 *
 *    - the lock screen's PIN form carries the PIN's own length
 *      (data-len = QuickUnlock::pinLen: 4 / 6, 0 = not known), like the code
 *      door's PIN forms already did;
 *    - the keypad draws exactly that many dots and opens by itself when full;
 *      an unknown length draws a dot per digit typed (at least 4, no dimmed
 *      spare dots), keeps the OK key and still opens by itself at 6 — run in
 *      node against the page's own script (text checks when node is missing);
 *    - the four recovery items sit inside ONE collapsed
 *      <details class="lk-more"> (a 48px outline button "PIN बिर्सनुभयो? · अर्को
 *      तरिका" with an inline key SVG), each item byte for byte as before
 *      (compared with the page at MC1_BASE, default 6f802beb = the live
 *      release before mc1), the "Password or another account" URL unchanged;
 *    - the help links after it stay hidden on the lock screen; the classic,
 *      gold and pixel looks style the new button (gold: colours only).
 *
 *  Each page is drawn in its own PHP process (--child) with a signed device
 *  cookie for a throwaway account (zzmc1-lock*, deleted before and after,
 *  with their audit rows); settings are changed inside that process only.
 *
 *     php -c .claude/php-dev.ini tests/mc1-lock-test.php
 * =====================================================================
 */
declare(strict_types=1);
if (PHP_SAPI !== 'cli') { http_response_code(403); exit('CLI only.'); }

/* ---- child mode: draw admin/login.php once ---------------------------------
   argv: --child <base64 json {file, get, cookie, settings}> */
if (($argv[1] ?? '') === '--child') {
    $cfg = json_decode((string) base64_decode((string) ($argv[2] ?? '')), true) ?: [];
    $_SERVER['HTTP_HOST']      = 'localhost';
    $_SERVER['REMOTE_ADDR']    = '203.0.113.94';
    $_SERVER['REQUEST_METHOD'] = 'GET';
    $_SERVER['REQUEST_URI']    = '/admin/login.php';
    $_SERVER['SCRIPT_NAME']    = '/admin/login.php';
    $_GET    = (array) ($cfg['get'] ?? []);
    $_POST   = [];
    $_COOKIE = (array) ($cfg['cookie'] ?? []);
    require_once dirname(__DIR__) . '/includes/bootstrap.php';
    $_SESSION = [];
    $_SESSION[CSRF_TOKEN_NAME] = 'mc1-fixed-csrf-token';
    // the switches this screen needs, for THIS process only (the shared settings rows are never written)
    Settings::get('company_name');
    $rc = new ReflectionClass(Settings::class);
    $cp = $rc->getProperty('cache');
    $cache = (array) $cp->getValue();
    $dp = $rc->hasProperty('decoded') ? $rc->getProperty('decoded') : null;
    $dec = $dp !== null ? (array) $dp->getValue() : [];
    foreach ((array) ($cfg['settings'] ?? []) as $k => $vt) {
        $cache[(string) $k] = ['value' => (string) $vt[0], 'type' => (string) $vt[1], 'public' => false];
        unset($dec[(string) $k]);
    }
    $cp->setValue(null, $cache);
    if ($dp !== null) {
        $dp->setValue(null, $dec);
    }
    // admin/login.php defines SHG_APP itself; bootstrap already did (and turns warnings into exceptions)
    $prev = null;
    $prev = set_error_handler(static function (int $sev, string $msg, string $f = '', int $l = 0) use (&$prev): bool {
        if (str_contains($msg, 'SHG_APP') && str_contains($msg, 'already defined')) {
            return true;
        }
        return is_callable($prev) ? (bool) $prev($sev, $msg, $f, $l) : false;
    });
    require (string) $cfg['file'];
    exit(0);
}

$ROOT = dirname(__DIR__);
require_once $ROOT . '/includes/bootstrap.php';
require_once INCLUDE_PATH . '/quickunlock.php';

$PASS = 0; $FAIL = 0; $SKIP = 0;
function check(string $l, bool $ok, string $extra = ''): void {
    global $PASS, $FAIL;
    if ($ok) { $PASS++; echo "  \033[32mPASS\033[0m  $l" . ($extra !== '' ? " — $extra" : '') . "\n"; }
    else     { $FAIL++; echo "  \033[31mFAIL\033[0m  $l" . ($extra !== '' ? " — $extra" : '') . "\n"; }
}
function skip(string $l): void { global $SKIP; $SKIP++; echo "  SKIP  $l\n"; }
function section(string $s): void { echo "-- $s\n"; }

/** Draw admin/login.php (or a base copy) in a child process; returns the page. */
function draw(string $file, array $get, array $cookie, string $theme = 'classic'): string {
    $cfg = ['file' => $file, 'get' => $get, 'cookie' => $cookie, 'settings' => [
        'quick_unlock_on'     => ['1', 'bool'],
        'login_one_door_on'   => ['1', 'bool'],
        'login_code_first_on' => ['1', 'bool'],   // with ?classic=1: the remembered phone keeps THIS lock screen (as with password-free on)
        'login_theme'         => [$theme, 'string'],
    ]];
    $ini = php_ini_loaded_file();
    $cmd = escapeshellarg(PHP_BINARY) . ($ini ? ' -c ' . escapeshellarg($ini) : '') . ' ' . escapeshellarg(__FILE__)
         . ' --child ' . escapeshellarg(base64_encode((string) json_encode($cfg)));
    $p = proc_open($cmd, [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes);
    if (!is_resource($p)) {
        return '';
    }
    $out = (string) stream_get_contents($pipes[1]);
    $err = (string) stream_get_contents($pipes[2]);
    fclose($pipes[1]); fclose($pipes[2]); proc_close($p);
    return $out . $err;
}
/** A signed "this phone remembers account #id" cookie, exactly as QuickUnlock::rememberDevice() sets it. */
function deviceCookie(int $id): array {
    $payload = $id . '.' . (time() + 3600);
    $sig = (string) (new ReflectionMethod(QuickUnlock::class, 'deviceSig'))->invoke(null, $payload);
    return [QuickUnlock::DEVICE_COOKIE => $payload . '.' . $sig];
}
function squash(string $html): string {
    return trim((string) preg_replace('/>\s+</', '><', (string) preg_replace('/\s+/', ' ', $html)));
}
/** [summary inner HTML, list inner HTML] of the lk-more box, or null. */
function lkMore(string $page): ?array {
    return preg_match('~<details class="lk-more">\s*<summary>(.*?)</summary>\s*<div class="links">(.*?)</div>\s*</details>~s', $page, $m) === 1
        ? [$m[1], $m[2]] : null;
}
/** The pin form's opening tag on the lock screen. */
function pinTag(string $page): string {
    return preg_match('~<form method="post" action="/admin/login\.php" data-qk-form="pin"[^>]*>~', $page, $m) === 1 ? $m[0] : '';
}
/** The keypad script (the one that wires every PIN form). */
function keypadJs(string $page): string {
    preg_match_all('~<script>(.*?)</script>~s', $page, $m);
    foreach ($m[1] as $js) {
        if (str_contains($js, 'form[data-qk-form="pin"]') && str_contains($js, 'function draw()')) {
            return $js;
        }
    }
    return '';
}
/** The main (classic) <style> block: the first one in <head>. */
function mainCss(string $page): string {
    return preg_match('~<style>(.*?)</style>~s', $page, $m) === 1 ? $m[1] : '';
}

echo "\n=== mc1: remembered-phone lock screen (PIN dots + one recovery button) ===\n\n";

if (!QuickUnlock::ready()) {
    echo "  SKIP  quick unlock columns missing (run the quick-unlock migration first)\n";
    exit(0);
}

/* ---- throwaway accounts ---------------------------------------------------- */
const MC1_PW = 'mc1-Lock-pw-73q';
$users = [
    'zzmc1-lock4'   => '9000077401',   // 4-digit PIN + security question (all four recovery items)
    'zzmc1-lock6'   => '9000077402',   // 6-digit PIN + pattern (the PIN form starts hidden)
    'zzmc1-lockold' => '9000077403',   // PIN of unknown length (pin_len NULL, an older PIN)
    'zzmc1-lockpw'  => '9000077404',   // no PIN / pattern: WhatsApp / password on the lock screen
];
$ids = [];
$cleanup = static function () use ($users): void {
    foreach (array_keys($users) as $u) {
        $id = (int) Database::scalar('SELECT id FROM admins WHERE username = :u', ['u' => $u], 0);
        if ($id > 0) {
            Database::run("DELETE FROM audit_logs WHERE entity_type = 'admin' AND entity_id = :i AND action LIKE 'admin.unlock.%'", ['i' => (string) $id]);
            Database::run('DELETE FROM admins WHERE id = :i', ['i' => $id]);
        }
    }
};
$cleanup();
register_shutdown_function($cleanup);

foreach ($users as $u => $phone) {
    $clash = (int) Database::scalar('SELECT COUNT(*) FROM admins WHERE phone = :p AND username <> :u', ['p' => $phone, 'u' => $u], 0);
    if ($clash > 0) {
        check("test mobile $phone is free on this database", false, 'another account uses it');
        exit(1);
    }
    $ids[$u] = (int) Database::insert('admins', [
        'username' => $u, 'password_hash' => Security::hashPassword(MC1_PW), 'full_name' => 'ZZTEST mc1 ' . $u,
        'phone' => $phone, 'role' => 'agent', 'is_active' => 1, 'must_change_pw' => 0,
    ]);
}
QuickUnlock::set($ids['zzmc1-lock4'], 'pin', '4826');
QuickUnlock::set($ids['zzmc1-lock6'], 'pin', '482619');
QuickUnlock::set($ids['zzmc1-lock6'], 'pattern', '0-1-2-5');
QuickUnlock::set($ids['zzmc1-lockold'], 'pin', '4826');
if (QuickUnlock::pinLenReady()) {
    Database::run('UPDATE admins SET pin_len = NULL WHERE id = :i', ['i' => $ids['zzmc1-lockold']]);
}
$secOk = false;
if (QuickUnlock::secReady()) {
    QuickUnlock::secSet($ids['zzmc1-lock4'], QuickUnlock::SEC_QUESTIONS['school'], 'Shree Hari School');
    $secOk = QuickUnlock::secQuestion($ids['zzmc1-lock4']) !== '';
}

$CUR = $ROOT . '/admin/login.php';
$GET = ['classic' => '1'];

/* ---- 1. a 4-digit PIN: the form says 4 ---------------------------------------- */
section('4-digit PIN (zzmc1-lock4)');
$page = draw($CUR, $GET, deviceCookie($ids['zzmc1-lock4']));
$ok = str_contains($page, '</html>') && str_contains($page, 'id="lkClock"') && str_contains($page, 'data-qk-form="pin"');
check('the remembered-phone lock screen draws', $ok, $ok ? '' : substr(trim(strip_tags($page)), 0, 200));
if (!$ok) {
    echo "\n  $PASS passed, $FAIL failed\n";
    exit(1);
}
check('<body> is the lock look', preg_match('/<body class="[^"]*\block\b/', $page) === 1);
if (QuickUnlock::pinLenReady()) {
    check('pin_len stored as 4 by QuickUnlock::set', QuickUnlock::pinLen($ids['zzmc1-lock4']) === 4);
    $tag = pinTag($page);
    check('the PIN form carries data-len="4" (was: no length, so 6 dots)', str_contains($tag, ' data-len="4"'), $tag);
    check('data-len sits right after data-qk-form, like the code door\'s forms', str_contains($tag, 'data-qk-form="pin" data-len="4"'));
    check('the PIN form is shown (no pattern on this account)', !str_contains($tag, ' hidden'));
} else {
    skip('admins.pin_len missing on this database: data-len checks');
}

/* ---- 2. the recovery items: one collapsed <details class="lk-more"> ----------- */
section('recovery items behind one button');
$more = lkMore($page);
$markup = (string) preg_replace('~<style[^>]*>.*?</style>~s', '', $page);
check('one <details class="lk-more"> on the page', $more !== null && substr_count($markup, '<details class="lk-more"') === 1);
check('it starts collapsed (no open attribute)', str_contains($page, '<details class="lk-more">') && !preg_match('/<details class="lk-more"[^>]*\bopen\b/', $page));
[$sum, $list] = $more ?? ['', ''];
check('summary reads "PIN बिर्सनुभयो? · अर्को तरिका"', trim(strip_tags($sum)) === 'PIN बिर्सनुभयो? · अर्को तरिका', trim(strip_tags($sum)));
check('summary icon is an inline stroke SVG (no emoji)', str_contains($sum, '<svg') && str_contains($sum, 'stroke="currentColor"') && str_contains($sum, 'aria-hidden="true"')
    && preg_match('/[\x{1F300}-\x{1FAFF}\x{2600}-\x{27BF}]/u', strip_tags($sum)) === 0);
$forgotForm = preg_match('~<form method="post" action="/admin/login\.php" class="lk-forgot">.*?</form>~s', $list, $fm) === 1 ? $fm[0] : '';
check('item 1: the WhatsApp "Forgot PIN" form (.lk-forgot) is inside', $forgotForm !== '');
check('item 1 keeps its CSRF field and next=quick-unlock.php',
    str_contains($forgotForm, 'name="' . CSRF_TOKEN_NAME . '" value="mc1-fixed-csrf-token"') && str_contains($forgotForm, '<input type="hidden" name="next" value="quick-unlock.php">')
    && preg_match('/name="mode" value="lock_(hi|code)"/', $forgotForm) === 1);
if ($secOk) {
    check('item 2: the security-question link to /admin/recover.php is inside', str_contains($list, '<a href="/admin/recover.php">'));
} else {
    skip('security question columns missing: item 2 (recover.php) not drawn');
}
$otherUrl = '/admin/login.php?step=start&amp;classic=1&amp;other=1';
check('item 3: "Password or another account" inside, URL unchanged (' . $otherUrl . ')',
    str_contains($list, '<a href="' . $otherUrl . '">🔑 पासवर्ड / अर्को खाता · Password or another account</a>'));
check('item 4: "Not you? Forget this phone" inside, same link and inline style',
    str_contains($list, '<a href="/admin/login.php?forget=1&amp;other=1" style="color:#8A1F1F;font-weight:600">तपाईं होइन? यो फोनबाट हटाउने · Not you? Forget this phone</a>'));
$items = substr_count($list, '<form ') + substr_count($list, '<a ');
check('the list holds exactly the ' . ($secOk ? 4 : 3) . ' items', $items === ($secOk ? 4 : 3), "$items items");
check('none of them is also outside the box (each appears once on the page)',
    substr_count($page, 'class="lk-forgot"') === 1 && substr_count($page, 'forget=1&amp;other=1') === 1
    && substr_count($page, 'Password or another account') === 1 && substr_count($page, 'href="/admin/recover.php"') === ($secOk ? 1 : 0));
// the help links that follow stay hidden on the lock screen: they are a later sibling of the box
$after = (string) strstr($page, '</details>');
check('the help links block follows the box as a sibling (hidden by body.lock .lk-more~.links)',
    preg_match('~^</details>\s*<div class="links">~', $after) === 1);

/* ---- 3. the same items as before, byte for byte (the release before mc1) ------ */
section('items unchanged against the base page');
$BASE = trim((string) getenv('MC1_BASE')) ?: '6f802beb';
$src = (string) @shell_exec('git -C ' . escapeshellarg($ROOT) . ' show ' . escapeshellarg($BASE . ':admin/login.php') . ' 2>' . (PHP_OS_FAMILY === 'Windows' ? 'NUL' : '/dev/null'));
if (!str_contains($src, 'Auth::oneDoorOn()')) {
    skip("git base $BASE:admin/login.php not readable (set MC1_BASE=<rev>)");
} else {
    $baseFile = rtrim(sys_get_temp_dir(), '/\\') . DIRECTORY_SEPARATOR . 'mc1-base-login-' . getmypid() . '.php';
    file_put_contents($baseFile, str_replace('dirname(__DIR__)', var_export($ROOT, true), $src));
    $basePage = draw($baseFile, $GET, deviceCookie($ids['zzmc1-lock4']));
    @unlink($baseFile);
    $baseList = '';
    if (preg_match_all('~<div class="links">(.*?)</div>~s', $basePage, $bm) > 0) {
        foreach ($bm[1] as $chunk) {
            if (str_contains($chunk, 'forget=1&amp;other=1')) {
                $baseList = $chunk;
                break;
            }
        }
    }
    check("base ($BASE) lock screen draws its recovery links", $baseList !== '');
    check("the four items are byte for byte the base's (whitespace aside)", $baseList !== '' && squash($baseList) === squash($list),
        squash($baseList) === squash($list) ? strlen(squash($list)) . ' bytes' : 'base: ' . substr(squash($baseList), 0, 120));
    if (QuickUnlock::pinLenReady()) {
        check("base ($BASE) had no data-len on this form (the bug)", !str_contains(pinTag($basePage), 'data-len='));
    }
}

/* ---- 4. CSS: the button, the rows, the hidden help links ---------------------- */
section('styles (main block)');
$css = mainCss($page);
check('main style block found', $css !== '' && !str_contains($css, ':root.lt-gold'));
check('summary: a 48px outline button, no browser marker',
    preg_match('/\.lk-more summary\{[^}]*display:flex[^}]*min-height:48px[^}]*border:1\.5px solid[^}]*list-style:none/', $css) === 1
    && str_contains($css, '.lk-more summary::-webkit-details-marker{display:none}'));
check('opened list: stacked rows of at least 48px', preg_match('/\.lk-more \.links a,\.lk-more \.links \.lk-forgot button\{[^}]*display:flex[^}]*width:100%[^}]*min-height:48px/', $css) === 1
    && str_contains($css, '.lk-more .links>*{width:100%;margin:0}') && str_contains($css, '.lk-more .links>*+*{border-top:1px solid'));
check('lock: the help links after the box stay hidden (as .links~.links did)', str_contains($css, 'body.lock .lk-more~.links{display:none}') && str_contains($css, 'body.lock .links~.links{display:none}'));
check('lock: the forget link keeps its pink (the a[href*="forget"] rule still matches inside .links)',
    str_contains($css, 'body.lock .links a[href*="forget"]{color:#FF9AA5 !important') && str_contains($list, '<a href="/admin/login.php?forget=1'));
check('lock: light text on the dark background, readable rows', str_contains($css, 'body.lock .lk-more summary{border-color:rgba(154,191,255,.55);color:#E8F0FB')
    && str_contains($css, 'body.lock .lk-more .links a,body.lock .lk-more .lk-forgot button{font-size:14px}'));

/* ---- 5. the keypad script ------------------------------------------------------ */
section('keypad dots');
$js = keypadJs($page);
check('keypad script found', $js !== '');
check('draw() no longer loops to the fixed max() (len||6) nor dims spare dots',
    !preg_match('/function draw\(\)\{[^}]*i<max\(\)/', $js) && !str_contains($js, 'opacity:.35'));
check('draw(): exactly len dots, else Math.max(4, digits typed)', str_contains($js, 'b=len||Math.max(4,n)'));
check('OK key: hidden only when the length is known', str_contains($js, "okb.style.visibility=len?'hidden':''"));
check('the most digits stays 6 (an unknown length still opens by itself at 6)', str_contains($js, 'function max(){return len||6;}')
    && str_contains($js, 'if(inp.value.length===max())send();'));

$node = trim((string) @shell_exec('node --version 2>&1'));
if ($js === '' || preg_match('/^v\d+/', $node) !== 1) {
    skip('node not found: the keypad is checked by text only');
} else {
    $harness = 'const SRC=' . json_encode($js) . ";\n" . <<<'JS'
function run(len, seq) {
  const timers = [], handlers = {};
  let submitted = 0;
  const okb = {style: {}};
  const keys = {hidden: true, querySelector: s => s === '[data-k="ok"]' ? okb : null, addEventListener: (t, fn) => { handlers[t] = fn; }};
  const dots = {hidden: true, innerHTML: '', classList: {add() {}, remove() {}}};
  const inp = {value: '', type: 'password', removeAttribute() {}};
  const parts = {'input[name="qk_val"]': inp, '.lk-dots': dots, '.lk-keys': keys, 'label': {hidden: false}, 'button.btn': {hidden: false}};
  const form = {hidden: false, getAttribute: a => a === 'data-len' ? len : null, querySelector: s => parts[s] || null, submit() { submitted++; }};
  const doc = {getElementById: () => null, querySelector: () => null, querySelectorAll: s => s === 'form[data-qk-form="pin"]' ? [form] : [],
               addEventListener() {}, body: {classList: {add() {}}}};
  new Function('document', 'window', 'navigator', 'setTimeout', 'setInterval', SRC)(doc, {addEventListener() {}}, {}, fn => { timers.push(fn); }, () => 0);
  const n = re => (dots.innerHTML.match(re) || []).length;
  const out = {start: n(/<i/g), ok: okb.style.visibility !== 'hidden', dim: /opacity/.test(dots.innerHTML), steps: []};
  for (const k of seq) {
    handlers.click({target: {closest: () => ({getAttribute: () => k})}});
    timers.splice(0).forEach(f => f());
    out.steps.push({k, dots: n(/<i/g), on: n(/class="on"/g), sent: submitted});
  }
  out.dim = out.dim || /opacity/.test(dots.innerHTML);
  return out;
}
console.log(JSON.stringify({
  four:  run('4', ['1', '2', '3', '4']),
  six:   run('6', ['1', '2', '3', '4', '5', '6']),
  unk4:  run('0', ['1', '2', '3', '4', '5', 'x', 'ok']),
  unk6:  run('0', ['1', '2', '3', '4', '5', '6']),
  unk3:  run('0', ['1', '2', '3', 'ok']),
  none:  run(null, ['1'])
}));
JS;
    $tmp = rtrim(sys_get_temp_dir(), '/\\') . DIRECTORY_SEPARATOR . 'mc1-keypad-' . getmypid() . '.js';
    file_put_contents($tmp, $harness);
    $raw = (string) shell_exec('node ' . escapeshellarg($tmp) . ' 2>&1');
    @unlink($tmp);
    $r = json_decode(trim($raw), true);
    check('the keypad script runs in node', is_array($r), is_array($r) ? '' : substr($raw, 0, 200));
    if (is_array($r)) {
        $st = static fn(array $run, int $i, string $k): int => (int) ($run['steps'][$i][$k] ?? -1);
        $f = $r['four'];
        check('4-digit PIN: 4 dots from the start, no OK key', $f['start'] === 4 && $f['ok'] === false, "start={$f['start']}");
        check('4-digit PIN: 3 typed = 4 dots, 3 filled, not sent', $st($f, 2, 'dots') === 4 && $st($f, 2, 'on') === 3 && $st($f, 2, 'sent') === 0);
        check('4-digit PIN: the 4th digit opens it by itself', $st($f, 3, 'sent') === 1);
        $s = $r['six'];
        check('6-digit PIN: 6 dots, opens by itself at 6 (not before)', $s['start'] === 6 && $st($s, 4, 'sent') === 0 && $st($s, 5, 'sent') === 1);
        $u = $r['unk4'];
        check('unknown length: 4 dots to start, OK key shown, no dimmed dots', $u['start'] === 4 && $u['ok'] === true && $u['dim'] === false, "start={$u['start']}");
        check('unknown length: 4 typed = 4 dots all filled, waits for OK', $st($u, 3, 'dots') === 4 && $st($u, 3, 'on') === 4 && $st($u, 3, 'sent') === 0);
        check('unknown length: a 5th digit adds a 5th dot', $st($u, 4, 'dots') === 5 && $st($u, 4, 'on') === 5);
        check('unknown length: delete takes the dot away again (back to 4)', $st($u, 5, 'dots') === 4 && $st($u, 5, 'on') === 4);
        check('unknown length: OK sends 4 digits', $st($u, 6, 'sent') === 1);
        $u6 = $r['unk6'];
        check('unknown length: the 6th digit = 6 dots and opens by itself', $st($u6, 5, 'dots') === 6 && $st($u6, 5, 'sent') === 1 && $st($u6, 4, 'sent') === 0);
        check('unknown length: OK with 3 digits does nothing (a PIN is 4+)', $st($r['unk3'], 3, 'sent') === 0 && $st($r['unk3'], 3, 'dots') === 4);
        check('no data-len at all = unknown length (4 dots, OK shown)', $r['none']['start'] === 4 && $r['none']['ok'] === true);
    }
}

/* ---- 6. the other accounts ------------------------------------------------------ */
section('6-digit PIN + pattern, PIN of unknown length, no PIN');
if (QuickUnlock::pinLenReady()) {
    $p6 = draw($CUR, $GET, deviceCookie($ids['zzmc1-lock6']));
    check('6-digit PIN + pattern: data-len="6" and the PIN form starts hidden (pattern first)',
        str_contains(pinTag($p6), 'data-qk-form="pin" data-len="6" hidden'), pinTag($p6));
    check('6-digit PIN + pattern: the recovery button is there too', lkMore($p6) !== null && str_contains($p6, 'data-qk-form="pattern"'));
    $pOld = draw($CUR, $GET, deviceCookie($ids['zzmc1-lockold']));
    check('PIN of unknown length (pin_len NULL): data-len="0" (the keypad grows from 4 dots + OK)', str_contains(pinTag($pOld), 'data-qk-form="pin" data-len="0"'), pinTag($pOld));
} else {
    skip('admins.pin_len missing: 6-digit / unknown-length forms');
}
$pPw = draw($CUR, $GET, deviceCookie($ids['zzmc1-lockpw']));
$mPw = lkMore($pPw);
check('no PIN / pattern: the lock screen draws without a PIN form', str_contains($pPw, 'id="lkClock"') && pinTag($pPw) === '');
check('no PIN / pattern: the box still holds "Password or another account" + "Forget this phone" (and no PIN recovery)',
    $mPw !== null && str_contains($mPw[1], $otherUrl) && str_contains($mPw[1], 'forget=1&amp;other=1')
    && !str_contains($mPw[1], 'lk-forgot') && !str_contains($mPw[1], 'recover.php'));

/* ---- 7. gold and pixel looks ---------------------------------------------------- */
section('gold + pixel looks');
$pg = draw($CUR, $GET, deviceCookie($ids['zzmc1-lock4']), 'gold');
$gold = preg_match('~<style id="lt-gold">(.*?)</style>~s', $pg, $gm) === 1 ? $gm[1] : '';
check('gold: the button and rows take the gold colours', str_contains($gold, ':root.lt-gold body.lock .lk-more summary{border-color:rgba(226,182,80,.75);color:#E2B650}')
    && str_contains($gold, ':root.lt-gold body.lock .lk-more .links,:root.lt-gold body.lock .lk-more .links>*+*{border-color:'));
$goldNew = (string) preg_replace('~/\*.*?\*/~s', '', implode("\n", preg_grep('/lk-more/', explode("\n", $gold)) ?: []));
check('gold: the new rules are colours only (no size / gap / layout)', $goldNew !== ''
    && preg_match('/(?<![-\w])(width|height|min-height|padding[-\w]*|margin[-\w]*|font-size|font|display|gap|grid[-\w]*|flex[-\w]*|line-height)\s*:/i', $goldNew) === 0);
check('gold: same markup as classic (only the look block and class differ)',
    squash((string) preg_replace('~<style id="lt-gold">.*?</style>~s', '', str_replace('<html lang="ne" class="lt-gold">', '<html lang="ne">', $pg))) === squash($page));
$pp = draw($CUR, $GET, deviceCookie($ids['zzmc1-lock4']), 'pixel');
$pix = preg_match('~<style id="lt-pixel">(.*?)</style>~s', $pp, $pm) === 1 ? $pm[1] : '';
check('pixel: the button is a dark pill with the pixel blue icon', str_contains($pix, 'body.px.lock .lk-more summary{background:#1B1B20;border-color:#2C2D33;color:#E6E8EF}')
    && str_contains($pix, 'body.px.lock .lk-more summary svg{color:#A8C7FA}') && preg_match('/<body class="px lock\b/', $pp) === 1);

echo "\n  $PASS passed, $FAIL failed" . ($SKIP > 0 ? ", $SKIP skipped" : '') . "\n";
exit($FAIL === 0 ? 0 : 1);
